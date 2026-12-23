<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\FollowUp\FollowUpEngine;
use SCM\Commercial\FollowUp\FollowUpIncidents;
use SCM\Commercial\FollowUp\FollowUpPolicy;
use SCM\Commercial\FollowUp\FollowUpRunner;
use SCM\Commercial\FollowUp\FollowUpTrial;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Actividades comerciales › Alertas de seguimiento (todo el equipo) y Mi portafolio › Mis alertas (?tab=seguimiento):
 * tareas de arriendo que se están atrasando, con su control, cuánto llevan y su límite. Quien solo ve lo suyo, o entra
 * desde Mi portafolio, ve solo las de sus tareas. Supervisión (`seguimiento_supervisar`) las marca como revisadas o como
 * falsa alarma (commercial-follow-up.js).
 */
final class CommercialFollowUpView
{
  private const TONES = [1 => 'bg-primary-container text-on-surface', 2 => 'bg-error-container text-on-error-container', 3 => 'bg-error text-white'];
  private const ICONS = ['' => 'notifications_active', '1' => 'schedule', '2' => 'timer_off', '3' => 'escalator_warning', 'anteriores' => 'history'];

  /** @param array<string,mixed> $input */
  public static function page(array $input, Database $db, Settings $settings, CommercialAccessPolicy $policy, string $baseUrl, ?int $now = null, ?string $only = null): string
  {
    $only ??= FollowUpTrial::scope($settings);
    $now ??= time();
    $team = $policy->seesTeam('seguimiento', $input);
    $portfolio = (string) ($input['portafolio'] ?? '') === '1';
    $rules = FollowUpPolicy::from($settings);
    $failed = false;
    // Durante la prueba solo se muestran las alertas de esa persona, también a quien ve todo el equipo.
    $scope = $team ? ($only !== '' ? $only : null) : (FollowUpTrial::includes(Auth::employeeId(), $only) ? trim(Auth::employeeId()) : '');
    try {
      $listing = (new FollowUpIncidents($db))->listing($input, $scope, $rules->since());
    } catch (\Throwable $error) {
      // Un error no es lo mismo que «no hay alertas»: la vista lo dice.
      error_log('[seguimiento:listado] ' . $error->getMessage());
      $failed = true;
      $listing = ['rows' => [], 'total' => 0, 'counts' => [], 'employees' => [], 'filters' => FollowUpIncidents::filters($input), 'page' => 1, 'pages' => 1];
    }
    $f = $listing['filters'];
    $e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $base = ['tab' => 'seguimiento'] + ($portfolio ? ['portafolio' => '1'] : []);
    $current = array_filter(['sg_nivel' => $f['nivel'], 'sg_control' => $f['control'], 'sg_empleado' => $f['empleado'], 'sg_q' => $f['q']], static fn(string $value): bool => $value !== '');
    $url = static fn(array $params): string => rtrim($baseUrl, '/') . '/index.php?' . http_build_query($base + $params);
    $number = static fn(int $value): string => number_format($value, 0, ',', '.');
    $canOpen = $policy->canAct('ver_ticket');
    $canDecide = $team && $policy->canAct('seguimiento_supervisar');
    $canHelp = $policy->canAct('tarea_analisis');
    $me = trim(Auth::employeeId());
    $field = 'w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface outline-none focus:border-primary';
    $label = 'block text-[11px] font-semibold text-secondary mb-1';
    ob_start();
?>
    <section class="w-full px-margin py-6 space-y-6" data-commercial-follow-up>
      <div class="flex items-start gap-4 bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs">
        <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">notifications_active</span></div>
        <div>
          <div class="flex items-center gap-2.5 flex-wrap">
            <h1 class="text-xl sm:text-2xl font-bold text-on-surface"><?php echo $team ? 'Alertas de seguimiento' : 'Mis alertas'; ?></h1>
            <span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface"><?php echo $e($number((int) ($listing['counts'][''] ?? 0))); ?> pendientes</span>
          </div>
          <p class="text-sm text-secondary mt-1 max-w-3xl"><?php echo $team
            ? 'Tareas de arriendo y de venta que necesitan atención: sin primer contacto, sin cotización o propuesta, sin seguimiento o sin avance. Cada negocio tiene sus tiempos y cuentan solo en horario laboral.'
            : 'Tus tareas de arriendo por atender. Si ya llamaste o escribiste por fuera del panel, abre la tarea y usa Registrar gestión.'; ?></p>
        </div>
      </div>

      <?php if ($only === ModuleActivation::OFF): ?>
        <div class="flex items-start gap-3 p-4 rounded-2xl bg-tertiary-fixed/40 border border-tertiary-fixed text-sm text-on-surface" role="note" data-follow-up-off><span class="material-symbols-outlined text-[20px]" aria-hidden="true">notifications_off</span><p><strong>Apagadas.</strong> No se está revisando ninguna tarea ni se envían avisos.</p></div>
      <?php elseif ($only !== ''): ?>
        <div class="flex items-start gap-3 p-4 rounded-2xl bg-tertiary-fixed/40 border border-tertiary-fixed text-sm text-on-surface" role="note" data-follow-up-trial><span class="material-symbols-outlined text-[20px]" aria-hidden="true">science</span><p><strong>En prueba.</strong> Por ahora solo se revisan las tareas de una persona del equipo y solo ella recibe los avisos.</p></div>
      <?php endif; ?>

      <nav class="bg-surface-container-lowest p-space-sm rounded-2xl shadow-sm flex flex-wrap items-center gap-2" aria-label="Alertas por estado">
        <?php foreach (['' => 'Todas', '1' => FollowUpEngine::LEVELS[1], '2' => 'Vencidas', '3' => 'En supervisión', 'anteriores' => 'Atrasos anteriores'] as $level => $text): ?>
          <?php $level = (string) $level; $active = $f['nivel'] === $level; ?>
          <a href="<?php echo $e($url(array_merge($current, ['sg_nivel' => $level]))); ?>" data-commercial-filter-link <?php echo $active ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $active ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
            <span class="material-symbols-outlined text-[16px]" aria-hidden="true"><?php echo self::ICONS[$level]; ?></span>
            <span><?php echo $e($text); ?></span>
            <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo $e($number((int) ($listing['counts'][$level] ?? 0))); ?></span>
          </a>
        <?php endforeach; ?>
      </nav>

      <form method="get" action="<?php echo $e(rtrim($baseUrl, '/') . '/index.php'); ?>" data-commercial-filter-form class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs" aria-label="Filtros de alertas">
        <input type="hidden" name="tab" value="seguimiento">
        <?php if ($portfolio): ?><input type="hidden" name="portafolio" value="1"><?php endif; ?>
        <?php if ($f['nivel'] !== ''): ?><input type="hidden" name="sg_nivel" value="<?php echo $e($f['nivel']); ?>"><?php endif; ?>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
          <label><span class="<?php echo $label; ?>">Buscar</span><input type="search" name="sg_q" value="<?php echo $e($f['q']); ?>" placeholder="Número de tarea o cliente" class="<?php echo $field; ?>"></label>
          <label><span class="<?php echo $label; ?>">Qué falta</span><select name="sg_control" class="<?php echo $field; ?>"><option value="">Todo</option>
            <?php foreach (FollowUpPolicy::RULES as $key => [$title]): ?><option value="<?php echo $e($key); ?>"<?php echo $f['control'] === $key ? ' selected' : ''; ?>><?php echo $e($title); ?></option><?php endforeach; ?>
          </select></label>
          <?php if ($team): ?>
          <label><span class="<?php echo $label; ?>">Consultor/a</span><select name="sg_empleado" class="<?php echo $field; ?>"><option value="">Todo el equipo</option>
            <?php foreach ($listing['employees'] as $id => $name): ?><option value="<?php echo $e($id); ?>"<?php echo $f['empleado'] === (string) $id ? ' selected' : ''; ?>><?php echo $e($name); ?></option><?php endforeach; ?>
          </select></label>
          <?php endif; ?>
          <div class="flex items-end gap-2">
            <button type="submit" class="flex-1 inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white text-sm font-semibold hover:bg-primary/90 transition-colors cursor-pointer"><span class="material-symbols-outlined text-[17px]" aria-hidden="true">filter_list</span>Filtrar</button>
            <a href="<?php echo $e($url([])); ?>" data-commercial-filter-link class="w-10 h-10 inline-flex items-center justify-center rounded-xl bg-surface-container-low border border-outline-variant/40 text-on-surface hover:bg-surface-container transition-colors" data-scm-tip="Limpiar filtros" aria-label="Limpiar filtros"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">restart_alt</span></a>
          </div>
        </div>
      </form>

      <?php if ($listing['rows'] === []): ?>
        <div class="bg-surface-container-lowest rounded-3xl border border-surface-container p-12 text-center space-y-3">
          <div class="w-16 h-16 rounded-2xl bg-surface-container text-secondary flex items-center justify-center mx-auto"><span class="material-symbols-outlined text-[32px]" aria-hidden="true"><?php echo $failed ? 'error' : 'task_alt'; ?></span></div>
          <h3 class="text-base font-bold text-on-surface"><?php echo $failed ? 'No se pudieron cargar las alertas' : ($rules->since() === 0 ? 'Las alertas aún no se han activado' : 'No hay alertas pendientes'); ?></h3>
          <p class="text-xs text-secondary max-w-md mx-auto"><?php echo $failed ? 'Recarga la página en un momento. Si sigue igual, avisa a sistemas.' : ($rules->since() === 0 ? 'Empiezan cuando se programa la revisión automática en el servidor.' : ($current === [] ? 'Todas las tareas de arriendo van a tiempo.' : 'Cambia el estado o limpia los filtros para ver otras.')); ?></p>
        </div>
      <?php else: ?>
        <div class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs overflow-hidden"><div class="overflow-x-auto">
          <table class="w-full text-xs text-left text-on-surface">
            <thead class="bg-surface-container-low"><tr class="text-[11px] uppercase tracking-wider text-secondary">
              <th class="py-3 px-4 font-semibold">Tarea</th><th class="py-3 px-4 font-semibold">Qué falta</th><th class="py-3 px-4 font-semibold">Límite</th>
              <?php if ($team): ?><th class="py-3 px-4 font-semibold">Consultor/a</th><?php endif; ?>
              <?php if ($canDecide || $canHelp): ?><th class="py-3 px-4 font-semibold" aria-label="Acciones"></th><?php endif; ?>
            </tr></thead>
            <tbody class="divide-y divide-surface-container">
              <?php foreach ($listing['rows'] as $row): ?>
                <?php $task = (int) $row['id_tarea']; $level = (int) $row['nivel']; $line = FollowUpPolicy::lineOf((string) ($row['tema_ayuda'] ?? '')); $rule = isset(FollowUpPolicy::RULES[$row['regla']]) ? FollowUpPolicy::rule((string) $row['regla'], $line) : [$row['regla'], '', '']; ?>
                <tr class="hover:bg-surface-container-low/60 transition-colors" data-follow-up-row="<?php echo (int) $row['id']; ?>">
                  <td class="py-3 px-4 align-top min-w-[170px]">
                    <?php if ($canOpen): ?><button type="button" class="font-semibold text-primary hover:underline cursor-pointer" data-commercial-open-case="<?php echo $task; ?>">#<?php echo $task; ?></button><?php else: ?><strong>#<?php echo $task; ?></strong><?php endif; ?>
                    <span class="block font-medium"><?php echo $e(trim((string) $row['solicitante']) ?: 'Sin nombre'); ?></span>
                    <span class="block text-[11px] text-secondary"><?php echo $e(FollowUpPolicy::LINES[$line] . ' · ' . $row['estado_comercial']); ?></span>
                  </td>
                  <td class="py-3 px-4 align-top min-w-[260px]">
                    <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold <?php echo self::TONES[$level] ?? self::TONES[1]; ?>"><?php echo $e(FollowUpEngine::LEVELS[$level] ?? ''); ?></span>
                    <span class="block font-medium mt-1"><?php echo $e(isset(FollowUpPolicy::RULES[$row['regla']]) ? FollowUpRunner::reason(['linea' => $line] + $row, $rules, $now) : $rule[0]); ?></span>
                    <span class="block text-[11px] text-secondary"><?php echo $e($rule[2]); ?></span>
                    <?php if ((string) $row['decision'] !== ''): ?><span class="block text-[11px] text-secondary mt-1"><strong>Revisada:</strong> <?php echo $e($row['decision_nota']); ?></span><?php endif; ?>
                  </td>
                  <td class="py-3 px-4 align-top whitespace-nowrap"><?php echo (int) $row['limite'] > 0 ? $e(FollowUpRunner::moment((int) $row['limite'], $now)) : '—'; ?></td>
                  <?php if ($team): ?><td class="py-3 px-4 align-top whitespace-nowrap"><?php echo $e(trim((string) $row['nombre_empleado']) ?: 'Sin asignar'); ?></td><?php endif; ?>
                  <?php if ($canDecide || $canHelp): ?><td class="py-3 px-4 align-top"><div class="flex flex-wrap items-center justify-end gap-2">
                    <?php if ($canHelp): ?>
                    <button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface text-xs font-semibold transition-all cursor-pointer" data-follow-up-help="<?php echo (int) $row['id']; ?>" data-follow-up-task="<?php echo $task; ?>" data-scm-tip="Ayuda de la IA" data-scm-tip-detail="Resume qué ha pasado y sugiere qué hacer. No envía nada."><span class="material-symbols-outlined text-[15px] text-primary" aria-hidden="true">auto_awesome</span>¿Qué hago?</button>
                    <?php endif; ?>
                    <?php if ($canDecide && (string) $row['id_empleado'] !== $me): ?>
                    <button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-primary text-white hover:bg-primary/90 text-xs font-semibold transition-all cursor-pointer" data-follow-up-decide="<?php echo (int) $row['id']; ?>" data-follow-up-task="<?php echo $task; ?>"><span class="material-symbols-outlined text-[15px]" aria-hidden="true">fact_check</span>Revisar</button>
                    <?php endif; ?>
                  </div></td><?php endif; ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div></div>
        <?php if ($listing['pages'] > 1): ?>
          <nav class="flex items-center justify-center gap-2" aria-label="Páginas de alertas">
            <?php foreach ([[$listing['page'] - 1, 'Anterior'], [$listing['page'] + 1, 'Siguiente']] as [$target, $text]): ?>
              <?php if ($target >= 1 && $target <= $listing['pages']): ?><a href="<?php echo $e($url($current + ['sg_page' => $target])); ?>" data-commercial-filter-link class="px-4 py-2 rounded-xl bg-surface-container hover:bg-surface-container-high text-on-surface text-xs font-semibold"><?php echo $text; ?></a><?php endif; ?>
            <?php endforeach; ?>
            <span class="text-xs text-secondary font-medium">Página <?php echo (int) $listing['page']; ?> de <?php echo (int) $listing['pages']; ?></span>
          </nav>
        <?php endif; ?>
      <?php endif; ?>
    </section>
<?php
    return (string) ob_get_clean();
  }
}
