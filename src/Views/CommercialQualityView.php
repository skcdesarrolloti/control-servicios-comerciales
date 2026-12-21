<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\FollowUp\FollowUpTrial;
use SCM\Commercial\Quality\QualitySurvey;
use SCM\Core\Auth;
use SCM\Core\Database;

/**
 * Actividades comerciales › Encuestas de calidad (?tab=calidad), para gerencia y gerencia comercial: lo que respondió el
 * cliente al lado de lo que registró el consultor/a, y la conclusión de quien revisa (commercial-follow-up.js). El
 * consultor/a responsable nunca ve la respuesta de su cliente.
 */
final class CommercialQualityView
{
  private const PILLS = ['por_revisar' => ['Por revisar', 'rate_review'], 'respondidas' => ['Respondidas', 'mark_chat_read'], 'sin_respuesta' => ['Sin respuesta', 'hourglass_empty'], 'todas' => ['Todas', 'select_all']];
  private const LABELS = ['resultado' => 'Cómo va su búsqueda', 'pausa' => 'Acordó la pausa', 'motivo' => 'Qué influyó más', 'respuesta' => 'Respondimos a tiempo', 'opciones' => 'Opciones acordes', 'seguimiento' => 'Estuvimos pendientes', 'influencia' => 'Cómo influyó la atención'];

  /** @param array<string,mixed> $input */
  public static function page(array $input, Database $db, CommercialAccessPolicy $policy, string $baseUrl, ?int $now = null, string $only = FollowUpTrial::EMPLOYEE): string
  {
    $now ??= time();
    $failed = false;
    try {
      $listing = (new QualitySurvey($db))->listing($input, trim(Auth::employeeId()), $now, $only);
    } catch (\Throwable $error) {
      error_log('[calidad:listado] ' . $error->getMessage());
      $failed = true;
      $listing = ['rows' => [], 'counts' => [], 'employees' => [], 'filters' => ['estado' => 'por_revisar', 'empleado' => '']];
    }
    $f = $listing['filters'];
    $counts = $listing['counts'];
    $e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $url = static fn(array $params): string => rtrim($baseUrl, '/') . '/index.php?' . http_build_query(['tab' => 'calidad'] + array_filter($params, static fn(string $value): bool => $value !== ''));
    $answered = (int) ($counts['respondidas'] ?? 0);
    $total = (int) ($counts['todas'] ?? 0);
    $canOpen = $policy->canAct('ver_ticket');
    ob_start();
?>
    <section class="w-full px-margin py-6 space-y-6" data-commercial-quality>
      <div class="flex items-start gap-4 bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs">
        <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">reviews</span></div>
        <div>
          <div class="flex items-center gap-2.5 flex-wrap"><h1 class="text-xl sm:text-2xl font-bold text-on-surface">Encuestas de calidad</h1>
            <span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface"><?php echo (int) ($counts['por_revisar'] ?? 0); ?> por revisar</span></div>
          <p class="text-sm text-secondary mt-1 max-w-3xl">Lo que cuenta el cliente cuando se posterga o se cierra su tarea de arriendo, al lado de lo que se registró. Una diferencia no prueba una falla: revísala antes de concluir.</p>
          <p class="text-sm text-on-surface mt-2"><strong><?php echo $answered; ?></strong> de <strong><?php echo $total; ?></strong> clientes respondieron<?php echo $total > 0 ? ' (' . (int) round($answered * 100 / $total) . ' %)' : ''; ?><?php echo $answered > 0 ? ' · <strong>' . (int) $counts['en_contra'] . '</strong> dijeron que nuestra atención influyó en contra' : ''; ?>.</p>
        </div>
      </div>
      <?php if ($only !== ''): ?>
        <div class="flex items-start gap-3 p-4 rounded-2xl bg-tertiary-fixed/40 border border-tertiary-fixed text-sm text-on-surface" role="note"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">science</span><p><strong>En prueba.</strong> Solo se les envía a los clientes de las tareas de una persona del equipo.</p></div>
      <?php endif; ?>

      <div class="bg-surface-container-lowest p-space-sm rounded-2xl shadow-sm flex flex-wrap items-center gap-2">
        <nav class="flex flex-wrap items-center gap-2" aria-label="Encuestas por estado">
          <?php foreach (self::PILLS as $key => [$text, $icon]): $active = $f['estado'] === $key; ?>
            <a href="<?php echo $e($url(['ca_estado' => $key, 'ca_empleado' => $f['empleado']])); ?>" data-commercial-filter-link <?php echo $active ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $active ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
              <span class="material-symbols-outlined text-[16px]" aria-hidden="true"><?php echo $icon; ?></span><span><?php echo $text; ?></span>
              <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo (int) ($counts[$key] ?? 0); ?></span>
            </a>
          <?php endforeach; ?>
        </nav>
        <form method="get" action="<?php echo $e(rtrim($baseUrl, '/') . '/index.php'); ?>" data-commercial-filter-form class="flex items-center gap-2 lg:ml-auto">
          <input type="hidden" name="tab" value="calidad"><input type="hidden" name="ca_estado" value="<?php echo $e($f['estado']); ?>">
          <select name="ca_empleado" aria-label="Consultor/a" class="px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface"><option value="">Todo el equipo</option>
            <?php foreach ($listing['employees'] as $id => $name): ?><option value="<?php echo $e($id); ?>"<?php echo $f['empleado'] === (string) $id ? ' selected' : ''; ?>><?php echo $e($name); ?></option><?php endforeach; ?>
          </select>
          <button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white text-sm font-semibold hover:bg-primary/90 cursor-pointer"><span class="material-symbols-outlined text-[17px]" aria-hidden="true">filter_list</span>Filtrar</button>
        </form>
      </div>

      <?php if ($listing['rows'] === []): ?>
        <div class="bg-surface-container-lowest rounded-3xl border border-surface-container p-12 text-center space-y-3">
          <div class="w-16 h-16 rounded-2xl bg-surface-container text-secondary flex items-center justify-center mx-auto"><span class="material-symbols-outlined text-[32px]" aria-hidden="true"><?php echo $failed ? 'error' : 'reviews'; ?></span></div>
          <h3 class="text-base font-bold text-on-surface"><?php echo $failed ? 'No se pudieron cargar las encuestas' : 'No hay encuestas aquí'; ?></h3>
          <p class="text-xs text-secondary max-w-md mx-auto"><?php echo $failed ? 'Recarga la página en un momento. Si sigue igual, avisa a sistemas.' : 'Aparecen cuando el cliente responde. Se le envían al postergar o cerrar su tarea de arriendo.'; ?></p>
        </div>
      <?php endif; ?>
      <div class="space-y-4">
        <?php foreach ($listing['rows'] as $row): $task = (int) $row['id_tarea']; $done = $row['estado'] === QualitySurvey::ANSWERED; ?>
          <article class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs p-5 space-y-4" data-quality-row="<?php echo (int) $row['id']; ?>">
            <div class="flex flex-wrap items-start justify-between gap-3">
              <div>
                <div class="flex flex-wrap items-center gap-2">
                  <?php if ($canOpen): ?><button type="button" class="font-semibold text-primary hover:underline cursor-pointer" data-commercial-open-case="<?php echo $task; ?>">Tarea #<?php echo $task; ?></button><?php else: ?><strong>Tarea #<?php echo $task; ?></strong><?php endif; ?>
                  <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-surface-container text-on-surface"><?php echo $row['accion'] === 'postergacion' ? 'Postergada' : 'Cerrada'; ?></span>
                  <?php if (!$done): ?><span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-tertiary-fixed text-on-surface"><?php echo $row['vencida'] ? 'Venció sin respuesta' : 'Esperando respuesta'; ?></span><?php endif; ?>
                  <?php if ((int) ($row['interno']['alertas'] ?? 0) > 0): ?><span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-error-container text-on-error-container">Tuvo <?php echo (int) $row['interno']['alertas']; ?> <?php echo (int) $row['interno']['alertas'] === 1 ? 'alerta vencida' : 'alertas vencidas'; ?></span><?php endif; ?>
                </div>
                <p class="text-sm text-on-surface mt-1"><?php echo $e(trim((string) $row['solicitante']) ?: 'Sin nombre'); ?> <span class="text-secondary">· a cargo de <?php echo $e(trim((string) $row['consultor']) ?: 'sin asignar'); ?></span></p>
              </div>
              <?php if ($done && (string) $row['conclusion'] === ''): ?>
                <button type="button" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold cursor-pointer" data-quality-review="<?php echo (int) $row['id']; ?>" data-quality-task="<?php echo $task; ?>"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">rate_review</span>Revisar</button>
              <?php endif; ?>
            </div>
            <div class="rounded-xl bg-surface-container-low p-3 text-sm"><span class="block text-[11px] font-semibold text-secondary">Lo que se registró en la tarea</span><?php echo $e($row['interno']['texto'] ?? ''); ?></div>
            <?php if ($done): ?>
              <dl class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 text-sm">
                <?php foreach (QualitySurvey::questions((string) $row['accion']) as $key => [, $options]): $value = (string) ($row['respuesta'][$key] ?? ''); $differs = ($row['contraste'][$key] ?? '') === 'difiere' || $value === 'no' || $value === 'negativa' || ($key === 'motivo' && $value === 'servicio'); ?>
                  <div class="rounded-xl p-3 border <?php echo $differs ? 'bg-error-container/40 border-error-container' : 'border-surface-container'; ?>"><dt class="text-[11px] font-semibold text-secondary"><?php echo self::LABELS[$key]; ?></dt><dd class="font-medium text-on-surface"><?php echo $e($options[$value] ?? '—'); ?></dd>
                    <?php if (($row['contraste'][$key] ?? '') === 'difiere'): ?><span class="text-[11px] font-semibold text-error">No coincide con lo registrado</span><?php endif; ?></div>
                <?php endforeach; ?>
              </dl>
              <?php if ((string) $row['comentario'] !== ''): ?><blockquote class="border-l-4 border-primary/40 pl-3 text-sm text-on-surface"><?php echo nl2br($e($row['comentario'])); ?></blockquote><?php endif; ?>
              <?php if ((string) $row['conclusion'] !== ''): ?><p class="text-sm"><strong><?php echo $e(QualitySurvey::FINDINGS[(string) $row['conclusion']] ?? ''); ?>:</strong> <?php echo $e($row['conclusion_nota']); ?></p><?php endif; ?>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
<?php
    return (string) ob_get_clean();
  }
}
