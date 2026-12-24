<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Requirements\ClientRequirements;
use SCM\Commercial\Requirements\Qualification;
use SCM\Commercial\Requirements\QualificationListing;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Actividades comerciales › Búsquedas por calificar y Mi portafolio › Mis búsquedas por calificar (QualificationListing), y
 * el aviso de lo que falta en la ventana de la tarea. La ficha la abre commercial-client-requirements.js. Estilo de Inmuebles.
 */
final class CommercialQualificationView
{
  private const INPUT = 'w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface outline-none focus:border-primary';
  private const PRIMARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer whitespace-nowrap';
  private const SECONDARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold border border-outline-variant/30 transition-all cursor-pointer whitespace-nowrap';

  private static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  /** @param array<string,mixed> $input */
  public static function page(array $input, Database $db, Settings $settings, CommercialAccessPolicy $policy, string $baseUrl, ?int $now = null): string
  {
    $scope = ModuleActivation::scope($settings, ModuleActivation::QUALIFICATION);
    $team = $policy->seesTeam(QualificationListing::VIEW, $input);
    $failed = false;
    try {
      $listing = (new QualificationListing($db))->listing($input, $team ? null : trim(Auth::employeeId()), $now ?? time());
    } catch (\Throwable $error) {
      error_log('[calificacion:listado] ' . $error->getMessage());
      $failed = true;
      $listing = ['rows' => [], 'counts' => [], 'total' => 0, 'filters' => ['estado' => Qualification::PENDING, 'dato' => '', 'empleado' => '', 'q' => ''], 'employees' => [], 'fields' => [], 'page' => 1, 'pages' => 1];
    }
    $f = $listing['filters'];
    $base = ['tab' => QualificationListing::VIEW] + ((string) ($input['portafolio'] ?? '') === '1' ? ['portafolio' => '1'] : []);
    $current = array_filter(['ca_estado' => $f['estado'], 'ca_dato' => $f['dato'], 'ca_empleado' => $f['empleado'], 'ca_q' => $f['q']], static fn(string $value): bool => $value !== '');
    $url = static fn(array $params): string => rtrim($baseUrl, '/') . '/index.php?' . http_build_query($base + array_filter($params, static fn($value): bool => $value !== ''));
    $names = array_combine(array_keys($listing['fields']), ClientRequirements::labels(array_keys($listing['fields'])));
    if ($f['dato'] !== '' && !isset($names[$f['dato']])) $names[$f['dato']] = ClientRequirements::labels([$f['dato']])[0];
    ob_start();
?>
    <section class="w-full px-margin py-6 space-y-6" data-commercial-qualification>
      <div class="flex items-start gap-4 bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs">
        <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">fact_check</span></div>
        <div>
          <div class="flex items-center gap-2.5 flex-wrap">
            <h1 class="text-xl sm:text-2xl font-bold text-on-surface"><?php echo $team ? 'Búsquedas por calificar' : 'Mis búsquedas por calificar'; ?></h1>
            <span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface"><?php echo self::e(number_format((int) ($listing['counts'][Qualification::PENDING] ?? 0), 0, ',', '.')); ?> por calificar</span>
          </div>
          <p class="text-sm text-secondary mt-1 max-w-3xl">Clientes de arriendo y de compra de los que falta saber algo para buscarles bien. Se completa en la ficha del cliente y la tarea sigue igual: esto no la frena.</p>
        </div>
      </div>

      <?php if ($scope !== ''): ?>
        <div class="flex items-start gap-3 p-4 rounded-2xl bg-tertiary-fixed/40 border border-tertiary-fixed text-sm text-on-surface" role="note" data-qualification-trial><span class="material-symbols-outlined text-[20px]" aria-hidden="true"><?php echo $scope === ModuleActivation::OFF ? 'notifications_off' : 'science'; ?></span><p><?php echo $scope === ModuleActivation::OFF ? '<strong>Apagada.</strong> La lista es real, pero en las tareas no sale lo que falta.' : '<strong>En prueba.</strong> La lista es real, pero lo que falta solo le sale en las tareas a una persona del equipo.'; ?></p></div>
      <?php endif; ?>

      <nav class="bg-surface-container-lowest p-space-sm rounded-2xl shadow-sm flex flex-wrap items-center gap-2" aria-label="Estado de la calificación">
        <?php foreach (QualificationListing::GROUPS as $group => $name): $active = $f['estado'] === $group; ?>
          <a href="<?php echo self::e($url(['ca_estado' => $group, 'ca_dato' => ''] + $current)); ?>" data-commercial-filter-link <?php echo $active ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $active ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
            <span><?php echo self::e($name); ?></span>
            <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo self::e(number_format((int) ($listing['counts'][$group] ?? 0), 0, ',', '.')); ?></span>
          </a>
        <?php endforeach; ?>
      </nav>

      <form method="get" action="<?php echo self::e(rtrim($baseUrl, '/') . '/index.php'); ?>" data-commercial-filter-form class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs" aria-label="Filtros">
        <?php foreach ($base + ['ca_estado' => $f['estado']] as $name => $value): ?><input type="hidden" name="<?php echo self::e($name); ?>" value="<?php echo self::e($value); ?>"><?php endforeach; ?>
        <div class="flex flex-col md:flex-row gap-3 md:items-center">
          <input type="search" name="ca_q" value="<?php echo self::e($f['q']); ?>" placeholder="Número de tarea o cliente" aria-label="Buscar" class="<?php echo self::INPUT; ?>">
          <?php if ($names !== []): ?>
          <select name="ca_dato" aria-label="Qué falta" class="<?php echo self::INPUT; ?>"><option value="">Cualquier dato que falte</option>
            <?php foreach ($names as $key => $name): ?><option value="<?php echo self::e($key); ?>"<?php echo $f['dato'] === (string) $key ? ' selected' : ''; ?>>Falta: <?php echo self::e($name . ' (' . (int) ($listing['fields'][$key] ?? 0) . ')'); ?></option><?php endforeach; ?>
          </select>
          <?php endif; ?>
          <?php if ($listing['employees'] !== []): ?>
          <select name="ca_empleado" aria-label="Consultor/a" class="<?php echo self::INPUT; ?>"><option value="">Todo el equipo</option>
            <?php foreach ($listing['employees'] as $id => $name): ?><option value="<?php echo self::e($id); ?>"<?php echo $f['empleado'] === (string) $id ? ' selected' : ''; ?>><?php echo self::e($name); ?></option><?php endforeach; ?>
          </select>
          <?php endif; ?>
          <div class="flex items-center gap-2">
            <button type="submit" class="<?php echo self::PRIMARY; ?> !px-4 !py-2"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_list</span>Filtrar</button>
            <a href="<?php echo self::e($url([])); ?>" data-commercial-filter-link class="<?php echo self::SECONDARY; ?> !py-2" data-scm-tip="Limpiar filtros"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">restart_alt</span></a>
          </div>
        </div>
      </form>

      <?php if ($failed): ?>
        <div class="bg-error-container text-on-error-container p-6 rounded-2xl text-sm" role="alert">No se pudo leer la lista. Intenta de nuevo en unos minutos.</div>
      <?php elseif ($listing['rows'] === []): ?>
        <div class="bg-surface-container-lowest p-10 rounded-2xl border border-surface-container shadow-xs text-center space-y-2">
          <span class="material-symbols-outlined text-[40px] text-secondary" aria-hidden="true">task_alt</span>
          <p class="text-sm font-semibold text-on-surface">No hay búsquedas aquí.</p>
        </div>
      <?php else: ?>
        <div class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs overflow-x-auto">
          <table class="w-full text-xs">
            <thead class="bg-surface-container-low text-secondary uppercase tracking-wide text-[11px]"><tr><?php foreach (['Tarea', $f['estado'] === Qualification::QUALIFIED ? 'Calificación' : 'Qué falta', 'Desde', 'Qué sigue', 'Consultor/a', 'Acciones'] as $title): ?><th scope="col" class="text-left px-4 py-3"><?php echo self::e($title); ?></th><?php endforeach; ?></tr></thead>
            <tbody class="divide-y divide-surface-container"><?php foreach ($listing['rows'] as $item) echo self::row($item, $policy->canAct(ClientRequirements::ACTION) && $policy->canAct('ver_ticket'), $policy->canAct('ver_ticket')); ?></tbody>
          </table>
        </div>
        <?php if ($listing['pages'] > 1): ?>
          <nav class="flex items-center justify-between text-xs text-secondary" aria-label="Páginas"><span>Página <?php echo $listing['page']; ?> de <?php echo $listing['pages']; ?> · <?php echo $listing['total']; ?> en total</span><span class="flex gap-2">
            <?php if ($listing['page'] > 1): ?><a class="<?php echo self::SECONDARY; ?>" data-commercial-filter-link href="<?php echo self::e($url($current + ['ca_page' => (string) ($listing['page'] - 1)])); ?>">Anterior</a><?php endif; ?>
            <?php if ($listing['page'] < $listing['pages']): ?><a class="<?php echo self::SECONDARY; ?>" data-commercial-filter-link href="<?php echo self::e($url($current + ['ca_page' => (string) ($listing['page'] + 1)])); ?>">Siguiente</a><?php endif; ?>
          </span></nav>
        <?php endif; ?>
      <?php endif; ?>
    </section>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,mixed> $item */
  private static function row(array $item, bool $canFill, bool $canOpen): string
  {
    $task = $item['fila'];
    $id = (int) $item['tarea'];
    $missing = '';
    foreach (ClientRequirements::labels($item['pendientes']) as $name) $missing .= '<span class="inline-block mr-1 mb-1 px-2 py-0.5 rounded-full bg-primary/10 text-primary text-[11px] font-bold">' . self::e($name) . '</span>';
    if ($missing === '') $missing = '<span class="inline-block px-2 py-0.5 rounded-full bg-surface-container text-on-surface text-[11px] font-bold">' . ($item['completa'] ? 'Ficha completa' : 'Tiene lo necesario') . '</span>';
    if ($item['excepcion'] !== null) $missing .= '<span class="block text-secondary">' . self::e($item['excepcion']['motivo']) . '</span>';
    $buttons = $canFill ? '<button type="button" class="' . self::PRIMARY . '" data-commercial-requirements="' . $id . '"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">assignment_ind</span>' . ($item['pendientes'] === [] ? 'Ver ficha' : 'Llenar ficha') . '</button>' : '';
    if ($canOpen) $buttons .= '<button type="button" class="' . self::SECONDARY . '" data-commercial-open-case="' . $id . '"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">open_in_full</span>Abrir tarea</button>';
    $since = $item['desde'] > 0 ? self::e(date('d/m/Y', (int) $item['desde'])) . '<span class="block text-secondary">' . ($item['dias'] === 0 ? 'Hoy' : $item['dias'] . ($item['dias'] === 1 ? ' día' : ' días')) . '</span>' : '—';
    $next = $item['sigue'] !== null ? self::e($item['sigue'][0]) . '<span class="block text-secondary">' . self::e(date('d/m/Y', $item['sigue'][1])) . '</span>' : '<span class="text-error font-semibold">Sin próximo paso</span>';
    return '<tr class="align-top" data-qualification-row="' . $id . '"><td class="px-4 py-3"><b class="text-on-surface">#' . $id . '</b><span class="block text-on-surface">' . self::e(trim((string) $task['solicitante']) ?: 'Sin nombre') . '</span><span class="block text-secondary">' . self::e($task['tema_ayuda']) . ' · ' . self::e(trim((string) $task['estado_comercial']) ?: 'Sin estado') . '</span></td>'
      . '<td class="px-4 py-3 max-w-[340px]">' . $missing . '</td><td class="px-4 py-3 whitespace-nowrap text-on-surface">' . $since . '</td><td class="px-4 py-3 whitespace-nowrap text-on-surface">' . $next . '</td><td class="px-4 py-3 text-on-surface">' . self::e(trim((string) $task['nombre_empleado']) ?: 'Sin asignar') . '</td>'
      . '<td class="px-4 py-3"><div class="flex flex-col items-stretch gap-1.5">' . $buttons . '</div></td></tr>';
  }

  /** En la ventana de la tarea: qué falta para calificarla. @param array<string,mixed>|null $status ClientRequirements::status() */
  public static function notice(?array $status): string
  {
    if ($status === null || $status['estado'] !== Qualification::PENDING) return '';
    return '<p class="flex items-start gap-2 text-xs sm:text-sm text-on-surface mt-2 px-3 py-2 rounded-xl bg-primary/10" data-purpose="qualification"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">fact_check</span><span><strong>Por calificar.</strong> Falta saber: ' . self::e(mb_strtolower(implode(', ', $status['faltan']), 'UTF-8')) . '. Lo que dice el cliente se llena en Ficha del cliente' . (in_array('Próximo paso con fecha', $status['faltan'], true) ? '; el próximo paso es una cita, la próxima llamada, un recordatorio o la fecha para retomarla' : '') . '.</span></p>';
  }
}
