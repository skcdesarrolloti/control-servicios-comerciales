<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\Captation\CaptationClosing;
use SCM\Commercial\Captation\CaptationReview;
use SCM\Commercial\Captation\CaptationTrial;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Actividades comerciales › Captaciones por revisar y Mi portafolio › Mis captaciones por revisar (CaptationReview), y las
 * partes de la ventana de la tarea que son solo de captación: con qué inmueble o tarea se cierra, qué se hará al retomarla
 * y aceptar un traslado. commercial-captation.js las atiende. Estilo de Inmuebles.
 */
final class CommercialCaptationReviewView
{
  private const INPUT = 'w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface outline-none focus:border-primary';
  private const PRIMARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer whitespace-nowrap';
  private const SECONDARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold border border-outline-variant/30 transition-all cursor-pointer whitespace-nowrap';
  private const FIELD = 'w-full text-xs sm:text-sm rounded-xl border border-surface-container focus:border-[#1E3C76] p-2.5 outline-none bg-white font-medium text-on-surface';

  private static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  /** @param array<string,mixed> $input */
  public static function page(array $input, Database $db, Settings $settings, CommercialAccessPolicy $policy, string $baseUrl, ?int $now = null, ?string $only = null): string
  {
    $only ??= CaptationTrial::scope($settings);
    $team = $policy->seesTeam(CaptationReview::VIEW, $input);
    $portfolio = (string) ($input['portafolio'] ?? '') === '1';
    $me = trim(Auth::employeeId());
    $failed = false;
    try {
      $listing = (new CaptationReview($db, $settings))->listing($input, $team ? null : $me, $now ?? time());
    } catch (\Throwable $error) {
      error_log('[captacion:listado] ' . $error->getMessage());
      $failed = true;
      $listing = ['rows' => [], 'counts' => [], 'total' => 0, 'filters' => ['regla' => '', 'empleado' => '', 'q' => ''], 'employees' => [], 'page' => 1, 'pages' => 1];
    }
    $f = $listing['filters'];
    $base = ['tab' => CaptationReview::VIEW] + ($portfolio ? ['portafolio' => '1'] : []);
    $current = array_filter(['cr_regla' => $f['regla'], 'cr_empleado' => $f['empleado'], 'cr_q' => $f['q']], static fn(string $value): bool => $value !== '');
    $url = static fn(array $params): string => rtrim($baseUrl, '/') . '/index.php?' . http_build_query($base + array_filter($params, static fn($value): bool => $value !== ''));
    $canAct = $policy->canAct(CaptationReview::ACTION);
    ob_start();
?>
    <section class="w-full px-margin py-6 space-y-6" data-commercial-captation-review>
      <div class="flex items-start gap-4 bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs">
        <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">rule</span></div>
        <div>
          <div class="flex items-center gap-2.5 flex-wrap">
            <h1 class="text-xl sm:text-2xl font-bold text-on-surface"><?php echo $team ? 'Captaciones por revisar' : 'Mis captaciones por revisar'; ?></h1>
            <span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface"><?php echo self::e(number_format((int) ($listing['counts'][''] ?? 0), 0, ',', '.')); ?> pendientes</span>
          </div>
          <p class="text-sm text-secondary mt-1 max-w-3xl">Tareas de captación con algo que no cuadra o que se está quedando quieto. Cada una sale sola de la lista cuando se corrige.</p>
        </div>
      </div>

      <?php if ($only === ModuleActivation::OFF): ?>
        <div class="flex items-start gap-3 p-4 rounded-2xl bg-tertiary-fixed/40 border border-tertiary-fixed text-sm text-on-surface" role="note" data-captation-off><span class="material-symbols-outlined text-[20px]" aria-hidden="true">notifications_off</span><p><strong>Avisos apagados.</strong> La lista es real y se puede corregir, pero no se avisa a nadie y las tareas se cierran como antes.</p></div>
      <?php elseif ($only !== ''): ?>
        <div class="flex items-start gap-3 p-4 rounded-2xl bg-tertiary-fixed/40 border border-tertiary-fixed text-sm text-on-surface" role="note" data-captation-trial><span class="material-symbols-outlined text-[20px]" aria-hidden="true">science</span><p><strong>En prueba.</strong> La lista es real, pero los avisos y las reglas nuevas para cerrar, postergar y trasladar solo aplican a una persona del equipo.</p></div>
      <?php endif; ?>

      <nav class="bg-surface-container-lowest p-space-sm rounded-2xl shadow-sm flex flex-wrap items-center gap-2" aria-label="Qué hay por revisar">
        <?php foreach (['' => ['Todas']] + CaptationReview::RULES as $rule => $texts): $rule = (string) $rule; $count = (int) ($listing['counts'][$rule] ?? 0); $active = $f['regla'] === $rule; if ($rule !== '' && $count === 0 && !$active) continue; ?>
          <a href="<?php echo self::e($url(['cr_regla' => $rule] + $current)); ?>" data-commercial-filter-link <?php echo $active ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $active ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
            <span><?php echo self::e($texts[0]); ?></span>
            <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo self::e(number_format($count, 0, ',', '.')); ?></span>
          </a>
        <?php endforeach; ?>
      </nav>

      <form method="get" action="<?php echo self::e(rtrim($baseUrl, '/') . '/index.php'); ?>" data-commercial-filter-form class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs" aria-label="Filtros">
        <?php foreach ($base + ($f['regla'] !== '' ? ['cr_regla' => $f['regla']] : []) as $name => $value): ?><input type="hidden" name="<?php echo self::e($name); ?>" value="<?php echo self::e($value); ?>"><?php endforeach; ?>
        <div class="grid grid-cols-1 <?php echo $listing['employees'] !== [] ? 'md:grid-cols-[2fr_1fr_auto]' : 'md:grid-cols-[1fr_auto]'; ?> gap-3 items-center">
          <input type="search" name="cr_q" value="<?php echo self::e($f['q']); ?>" placeholder="Número de tarea, propietario o código de inmueble" aria-label="Buscar" class="<?php echo self::INPUT; ?>">
          <?php if ($listing['employees'] !== []): ?>
          <select name="cr_empleado" aria-label="Consultor/a" class="<?php echo self::INPUT; ?>"><option value="">Todo el equipo</option>
            <?php foreach ($listing['employees'] as $id => $name): ?><option value="<?php echo self::e($id); ?>"<?php echo $f['empleado'] === (string) $id ? ' selected' : ''; ?>><?php echo self::e($name); ?></option><?php endforeach; ?>
          </select>
          <?php endif; ?>
          <div class="flex items-center gap-2">
            <button type="submit" class="<?php echo self::PRIMARY; ?> !px-4 !py-2"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_list</span>Filtrar</button>
            <a href="<?php echo self::e($url([])); ?>" data-commercial-filter-link class="<?php echo self::SECONDARY; ?> !py-2" data-scm-tip="Limpiar filtros"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">restart_alt</span></a>
          </div>
        </div>
      </form>

      <?php if ($f['regla'] !== ''): ?><p class="text-xs text-secondary px-1"><?php echo self::e(CaptationReview::RULES[$f['regla']][1] . ' ' . CaptationReview::RULES[$f['regla']][2]); ?></p><?php endif; ?>
      <?php if ($failed): ?>
        <div class="bg-error-container text-on-error-container p-6 rounded-2xl text-sm" role="alert">No se pudo leer la lista. Intenta de nuevo en unos minutos.</div>
      <?php elseif ($listing['rows'] === []): ?>
        <div class="bg-surface-container-lowest p-10 rounded-2xl border border-surface-container shadow-xs text-center space-y-2">
          <span class="material-symbols-outlined text-[40px] text-secondary" aria-hidden="true">task_alt</span>
          <p class="text-sm font-semibold text-on-surface">No hay captaciones por revisar aquí.</p>
        </div>
      <?php else: ?>
        <div class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs overflow-x-auto">
          <table class="w-full text-xs">
            <thead class="bg-surface-container-low text-secondary uppercase tracking-wide text-[11px]"><tr><?php foreach (['Tarea', 'Qué pasa', 'Desde', 'Consultor/a', 'Qué hacer'] as $title): ?><th scope="col" class="text-left px-4 py-3"><?php echo self::e($title); ?></th><?php endforeach; ?></tr></thead>
            <tbody class="divide-y divide-surface-container"><?php foreach ($listing['rows'] as $item) echo self::row($item, $canAct, $policy->canAct('ver_ticket'), $policy->canAct('cerrar'), $me); ?></tbody>
          </table>
        </div>
        <?php if ($listing['pages'] > 1): ?>
          <nav class="flex items-center justify-between text-xs text-secondary" aria-label="Páginas"><span>Página <?php echo $listing['page']; ?> de <?php echo $listing['pages']; ?> · <?php echo $listing['total']; ?> en total</span><span class="flex gap-2">
            <?php if ($listing['page'] > 1): ?><a class="<?php echo self::SECONDARY; ?>" data-commercial-filter-link href="<?php echo self::e($url($current + ['cr_page' => (string) ($listing['page'] - 1)])); ?>">Anterior</a><?php endif; ?>
            <?php if ($listing['page'] < $listing['pages']): ?><a class="<?php echo self::SECONDARY; ?>" data-commercial-filter-link href="<?php echo self::e($url($current + ['cr_page' => (string) ($listing['page'] + 1)])); ?>">Siguiente</a><?php endif; ?>
          </span></nav>
        <?php endif; ?>
      <?php endif; ?>
      <?php if ($canAct) echo self::dialog(); ?>
    </section>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,mixed> $item */
  private static function row(array $item, bool $canAct, bool $canOpen, bool $canClose, string $me): string
  {
    $task = $item['fila'];
    $id = (int) $item['tarea'];
    [$title, , $action] = CaptationReview::RULES[$item['regla']];
    $owner = trim((string) $task['id_empleado']);
    $button = static fn(string $kind, string $class, string $icon, string $text): string => '<button type="button" class="' . $class . '" data-captation-action="' . $kind . '" data-task="' . $id . '" data-rule="' . self::e($item['regla']) . '" data-cycle="' . self::e($item['ciclo'])
      . '" data-code="' . self::e($item['codigo']) . '" data-status="' . self::e($task['estado_comercial']) . '"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">' . $icon . '</span>' . $text . '</button>';
    $buttons = '';
    if ($canAct) {
      if ($item['regla'] === 'sin_inmueble' || ($item['regla'] === 'publicada_sin_cerrar' && $canClose)) $buttons .= $button('ligar', self::PRIMARY, 'link', 'Ligar inmueble');
      if ($item['regla'] === 'sin_original') $buttons .= $button('original', self::PRIMARY, 'tag', 'Indicar la otra tarea');
    }
    if ($canOpen) $buttons .= '<button type="button" class="' . ($buttons === '' ? self::PRIMARY : self::SECONDARY) . '" data-commercial-open-case="' . $id . '"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">open_in_full</span>Abrir tarea</button>';
    if ($canAct && $me !== '' && $me !== $owner) $buttons .= $button('descartar', self::SECONDARY, 'done', 'No hay que corregir');
    return '<tr class="align-top" data-captation-row="' . $id . '"><td class="px-4 py-3"><b class="text-on-surface">#' . $id . '</b><span class="block text-on-surface">' . self::e(trim((string) $task['solicitante']) ?: 'Sin nombre') . '</span><span class="block text-secondary">' . self::e($task['tema_ayuda']) . ' · ' . self::e(trim((string) $task['estado_comercial']) ?: 'Sin estado') . '</span></td>'
      . '<td class="px-4 py-3 max-w-[340px]"><span class="inline-block px-2 py-0.5 rounded-full bg-primary/10 text-primary text-[11px] font-bold">' . self::e($title) . '</span>' . ($item['detalle'] !== '' ? '<span class="block mt-1 text-on-surface">' . self::e($item['detalle']) . '</span>' : '') . '<span class="block mt-1 text-secondary">' . self::e($action) . '</span></td>'
      . '<td class="px-4 py-3 whitespace-nowrap text-on-surface">' . self::e(date('d/m/Y', (int) $item['desde'])) . '</td><td class="px-4 py-3 text-on-surface">' . self::e(trim((string) $task['nombre_empleado']) ?: 'Sin asignar') . '</td>'
      . '<td class="px-4 py-3"><div class="flex flex-col items-stretch gap-1.5">' . $buttons . '</div></td></tr>';
  }

  private static function dialog(): string
  {
    ob_start();
?>
      <dialog data-captation-dialog aria-labelledby="scm-captation-title" class="m-auto rounded-3xl p-0 w-[min(520px,92vw)] max-h-[92vh] overflow-y-auto border border-surface-container shadow-xl backdrop:bg-inverse-surface/40">
        <form method="dialog" class="p-6 space-y-4" data-captation-form>
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined" aria-hidden="true">rule</span></div>
            <div><h2 id="scm-captation-title" class="text-base font-bold text-on-surface" data-captation-title></h2><p class="text-xs text-secondary" data-captation-help></p></div>
          </div>
          <div data-captation-part="ligar"><label class="block text-xs font-bold text-on-surface">Código del inmueble *<input type="text" name="codigo" inputmode="numeric" maxlength="10" autocomplete="off" class="mt-1.5 <?php echo self::INPUT; ?>" placeholder="Por ejemplo: 152289"></label></div>
          <div data-captation-part="original"><label class="block text-xs font-bold text-on-surface">Número de la otra tarea *<input type="text" name="tarea_relacionada" inputmode="numeric" maxlength="10" autocomplete="off" class="mt-1.5 <?php echo self::INPUT; ?>" placeholder="Por ejemplo: 8398"></label></div>
          <div data-captation-part="descartar"><label class="block text-xs font-bold text-on-surface">¿Por qué no hay nada que corregir? *<textarea name="nota" rows="3" maxlength="500" class="mt-1.5 <?php echo self::INPUT; ?>" placeholder="Queda como nota interna en la tarea"></textarea></label></div>
          <p class="text-xs text-error" role="alert" data-captation-error hidden></p>
          <div class="flex justify-end gap-2">
            <button type="button" data-captation-cancel class="<?php echo self::SECONDARY; ?> !px-4 !py-2">Cancelar</button>
            <button type="submit" class="<?php echo self::PRIMARY; ?> !px-4 !py-2"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">save</span><span data-captation-submit>Guardar</span></button>
          </div>
        </form>
      </dialog>
<?php
    return (string) ob_get_clean();
  }

  // ── Ventana de la tarea ──────────────────────────────

  /** Cerrar tarea: con qué inmueble o con qué otra tarea, según el resultado elegido. @param list<string> $codes Inmuebles ya ligados. */
  public static function closeFields(array $codes): string
  {
    $with = implode(' ', array_keys(CaptationClosing::WITH_PROPERTY));
    $linked = implode(' ', CaptationClosing::LINKED);
    return '<div class="space-y-1" data-captation-for="' . $with . '" hidden><label class="block text-xs font-semibold text-on-surface">Código del inmueble captado <em class="text-rose-600">*</em><input type="text" name="codigo_inmueble" inputmode="numeric" maxlength="10" autocomplete="off" disabled value="' . self::e($codes[0] ?? '') . '" placeholder="Ej.: 152289" class="mt-1 ' . self::FIELD . '"></label>'
      . '<p class="text-[11px] text-secondary">Debe estar publicado. Captado es para inmuebles nuevos y Recaptado para los que ya habían estado con nosotros: la meta solo cuenta los nuevos.</p></div>'
      . '<div class="space-y-1" data-captation-for="' . $linked . '" hidden><label class="block text-xs font-semibold text-on-surface">Número de la otra tarea <em class="text-rose-600">*</em><input type="text" name="tarea_relacionada" inputmode="numeric" maxlength="10" autocomplete="off" disabled placeholder="Ej.: 8398" class="mt-1 ' . self::FIELD . '"></label>'
      . '<p class="text-[11px] text-secondary">En Duplicado, la captación original. En Trasladado, la tarea donde sigue.</p></div>';
  }

  /** Postergar: qué se hará al retomarla. */
  public static function pauseField(): string
  {
    return '<label class="block space-y-1"><span class="block text-xs font-semibold text-on-surface">¿Qué vas a hacer cuando la retomes? <em class="text-rose-600">*</em></span>'
      . '<input type="text" name="proxima_accion" required minlength="' . CaptationClosing::MIN_NEXT . '" maxlength="200" autocomplete="off" placeholder="Ej.: llamarlo para saber si ya desocuparon" class="' . self::FIELD . '"><span class="block text-[11px] text-secondary">Es interno: el propietario no lo ve.</span></label>';
  }

  /** Traslado por aceptar: quien la recibió decide; a los demás solo se les dice. @param array<string,mixed> $handoff */
  public static function handoffBanner(int $task, array $handoff, string $me): string
  {
    $from = trim((string) $handoff['de_nombre']) ?: 'nadie';
    $html = '<div class="bg-white rounded-2xl p-5 border border-surface-container/80 shadow-card space-y-3" data-captation-handoff="' . $task . '"><div class="flex items-start gap-2"><span class="material-symbols-outlined text-[20px] text-[#1E3C76]" aria-hidden="true">move_down</span><div class="text-xs text-on-surface space-y-1">';
    if ($me === '' || $me !== (string) $handoff['para']) {
      return $html . '<p><strong>Traslado por aceptar.</strong> ' . self::e($handoff['para_nombre']) . ' todavía no la ha aceptado. Mientras tanto responde ' . self::e($from) . '.</p></div></div></div>';
    }
    return $html . '<p class="text-sm font-bold text-[#061D49]">Te trasladaron esta captación. ¿La aceptas?</p><p>La tenía ' . self::e($from) . ', que sigue respondiendo por ella hasta que la aceptes.</p>' . (trim((string) $handoff['motivo']) !== '' ? '<p><strong>Motivo:</strong> ' . self::e($handoff['motivo']) . '</p>' : '') . '</div></div>'
      . '<input type="text" maxlength="500" autocomplete="off" aria-label="Por qué la devuelves" placeholder="Si la devuelves, escribe por qué" data-captation-handoff-note class="' . self::FIELD . '">'
      . '<div class="flex flex-wrap items-center justify-end gap-2"><span class="text-xs text-rose-600 mr-auto font-medium" role="alert" data-captation-handoff-error></span>'
      . '<button type="button" class="px-4 py-2 bg-surface-container hover:bg-surface-container-high text-on-surface rounded-xl text-xs font-semibold cursor-pointer" data-captation-handoff-answer="devolver">Devolver</button>'
      . '<button type="button" class="px-5 py-2 bg-[#061D49] hover:bg-[#1E3C76] text-white rounded-xl text-xs font-semibold cursor-pointer" data-captation-handoff-answer="aceptar">Aceptar</button></div></div>';
  }
}
