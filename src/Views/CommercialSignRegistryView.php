<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Signs\CommercialSignRegistry;
use SCM\Core\Auth;
use SCM\Core\Database;

/**
 * Actividades comerciales › Registros › Avisos (todo el equipo) y Mi portafolio › Mis avisos: los avisos nuevos y
 * retoques registrados (CommercialSignRegistry), con filtros y «Ver aviso» en su ventana (fotos, ubicación y página
 * pública; commercial-reports.js). Va en la pestaña Avisos en fachada (?tab=avisos&vista=registro), con su permiso y su
 * alcance: quien solo ve lo suyo, o entra desde Mi portafolio (?portafolio=1), ve solo los que registró.
 */
final class CommercialSignRegistryView
{
  public const MODE = 'registro';

  /** Si la dirección pide el listado de avisos registrados en vez del control de Avisos en fachada. @param array<string,mixed> $input */
  public static function requested(array $input): bool
  {
    return (string) ($input['vista'] ?? '') === self::MODE;
  }

  /** @param array<string,mixed> $input */
  public static function page(array $input, Database $db, ?CommercialAccessPolicy $policy, string $baseUrl): string
  {
    $team = !$policy instanceof CommercialAccessPolicy || $policy->seesTeam('avisos', $input);
    // Mi portafolio (?portafolio=1) se conserva en los enlaces; seesTeam ya lo deja en lo de la persona.
    $portfolio = (string) ($input['portafolio'] ?? '') === '1';
    $mine = !$team;
    $registry = new CommercialSignRegistry($db);
    // Cada consulta por separado: si falla la de un filtro (funcionarios, barrios), el listado sale igual.
    try {
      $listing = $registry->listing($input, $team ? null : trim(Auth::employeeId()));
    } catch (\Throwable $error) {
      error_log('[avisos:registro] ' . $error->getMessage());
      $listing = ['rows' => [], 'total' => 0, 'counts' => array_fill_keys(array_keys(CommercialSignRegistry::TYPES), 0), 'page' => 1, 'pages' => 1, 'per_page' => CommercialSignRegistry::PER_PAGE, 'filters' => CommercialSignRegistry::filters($input)];
    }
    try {
      $employees = $team ? $registry->employees() : [];
    } catch (\Throwable $error) {
      error_log('[avisos:registro] funcionarios: ' . $error->getMessage());
      $employees = [];
    }
    try {
      $barrios = $registry->neighborhoods();
    } catch (\Throwable $error) {
      error_log('[avisos:registro] barrios: ' . $error->getMessage());
      $barrios = [];
    }
    $canTask = !$policy instanceof CommercialAccessPolicy || $policy->canAct('ver_ticket');
    $f = $listing['filters'];
    // Historial del aviso: cuándo estuvo puesto (SignPeriods), para quien ya le sale.
    try {
      $history = \SCM\Commercial\Calls\CallSigns::enabled(new \SCM\Core\Settings($db), Auth::employeeId());
    } catch (\Throwable) {
      $history = false;
    }
    $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $base = ['tab' => 'avisos', 'vista' => self::MODE] + ($portfolio ? ['portafolio' => '1'] : []);
    $current = array_filter([
      'av_tipo' => $f['tipo'], 'av_pego' => $f['pego'], 'av_codigo' => $f['codigo'], 'av_barrio' => $f['barrio'], 'av_ruta' => $f['ruta'],
      'av_empleado' => $f['empleado'], 'av_desde' => $f['desde'], 'av_hasta' => $f['hasta'], 'av_q' => $f['q'],
    ], static fn($value): bool => $value !== '');
    $url = static fn(array $params): string => rtrim($baseUrl, '/') . '/index.php?' . http_build_query($base + $params);
    $title = $mine ? 'Mis avisos' : 'Avisos';
    $field = 'w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface outline-none focus:border-primary';
    $label = 'block text-[11px] font-semibold text-secondary mb-1';

    ob_start();
?>
    <section class="w-full px-margin py-6 space-y-6" data-commercial-sign-registry>
      <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs">
        <div class="flex items-start gap-4">
          <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0">
            <span class="material-symbols-outlined text-[28px]" aria-hidden="true">signpost</span>
          </div>
          <div>
            <div class="flex items-center gap-2.5 flex-wrap">
              <h1 class="text-xl sm:text-2xl font-bold text-on-surface"><?php echo $e($title); ?></h1>
              <span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface"><?php echo $e(number_format((int) $listing['total'], 0, ',', '.')); ?> avisos</span>
            </div>
            <p class="text-sm text-secondary mt-1 max-w-3xl"><?php echo $e($mine
              ? 'Los avisos nuevos y retoques que has registrado. Abre cada uno para ver sus fotos, la ubicación y su página pública.'
              : 'Los avisos nuevos y retoques que registró el equipo. Abre cada uno para ver sus fotos, la ubicación y su página pública.'); ?></p>
          </div>
        </div>
        <a href="<?php echo $e(rtrim($baseUrl, '/') . '/index.php?' . http_build_query(['tab' => 'avisos'] + ($portfolio ? ['portafolio' => '1', 'estado_aviso' => 'Pendientes'] : []))); ?>" data-commercial-filter-link class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold transition-all self-start lg:self-center shrink-0">
          <span class="material-symbols-outlined text-[17px]" aria-hidden="true">pending_actions</span>
          <span><?php echo $e($portfolio ? 'Avisos pendientes' : 'Control de retoques y nuevos'); ?></span>
        </a>
      </div>

      <nav class="bg-surface-container-lowest p-space-sm rounded-2xl shadow-sm flex flex-wrap items-center gap-2" aria-label="Avisos por tipo">
        <?php foreach (['' => 'Todos'] + CommercialSignRegistry::TYPES as $type => $typeLabel): ?>
          <?php $type = (string) $type; $active = $f['tipo'] === $type; $count = $type === '' ? array_sum($listing['counts']) : (int) ($listing['counts'][$type] ?? 0); ?>
          <a href="<?php echo $e($url(array_merge($current, ['av_tipo' => $type]))); ?>" data-commercial-filter-link <?php echo $active ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $active ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
            <span class="material-symbols-outlined text-[16px]" aria-hidden="true"><?php echo $type === 'Nuevo' ? 'add_photo_alternate' : ($type === 'Retoque' ? 'format_paint' : 'signpost'); ?></span>
            <span><?php echo $e($typeLabel); ?></span>
            <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo $e(number_format($count, 0, ',', '.')); ?></span>
          </a>
        <?php endforeach; ?>
      </nav>

      <form method="get" action="<?php echo $e(rtrim($baseUrl, '/') . '/index.php'); ?>" data-commercial-filter-form class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs space-y-4" aria-label="Filtros de avisos">
        <input type="hidden" name="tab" value="avisos">
        <input type="hidden" name="vista" value="<?php echo $e(self::MODE); ?>">
        <?php if ($portfolio): ?><input type="hidden" name="portafolio" value="1"><?php endif; ?>
        <?php if ($f['tipo'] !== ''): ?><input type="hidden" name="av_tipo" value="<?php echo $e($f['tipo']); ?>"><?php endif; ?>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-8 gap-3">
          <label class="sm:col-span-2"><span class="<?php echo $label; ?>">Buscar</span><input type="search" name="av_q" value="<?php echo $e($f['q']); ?>" placeholder="Aviso, tarea, punto de referencia, funcionario…" class="<?php echo $field; ?>"></label>
          <label><span class="<?php echo $label; ?>">Código del inmueble</span><input type="text" inputmode="numeric" name="av_codigo" value="<?php echo $e($f['codigo']); ?>" placeholder="Ej: 90480" class="<?php echo $field; ?>"></label>
          <label><span class="<?php echo $label; ?>">¿Pegó el aviso?</span><select name="av_pego" class="<?php echo $field; ?>"><option value="">Todos</option><option value="Si"<?php echo $f['pego'] === 'Si' ? ' selected' : ''; ?>>Sí</option><option value="No"<?php echo $f['pego'] === 'No' ? ' selected' : ''; ?>>No</option></select></label>
          <label><span class="<?php echo $label; ?>">Barrio</span><select name="av_barrio" class="<?php echo $field; ?>"><option value="">Todos</option>
            <?php foreach ($barrios as $barrio): ?><option value="<?php echo $e($barrio); ?>"<?php echo $f['barrio'] === $barrio ? ' selected' : ''; ?>><?php echo $e($barrio); ?></option><?php endforeach; ?>
          </select></label>
          <label><span class="<?php echo $label; ?>">Ruta</span><input type="text" name="av_ruta" value="<?php echo $e($f['ruta']); ?>" placeholder="Ruta" class="<?php echo $field; ?>"></label>
          <label><span class="<?php echo $label; ?>">Desde</span><input type="date" name="av_desde" value="<?php echo $e($f['desde']); ?>" class="<?php echo $field; ?>"></label>
          <label><span class="<?php echo $label; ?>">Hasta</span><input type="date" name="av_hasta" value="<?php echo $e($f['hasta']); ?>" class="<?php echo $field; ?>"></label>
          <?php if ($employees !== [] && !$mine): ?>
          <label class="sm:col-span-2"><span class="<?php echo $label; ?>">Funcionario</span><select name="av_empleado" class="<?php echo $field; ?>"><option value="">Todo el equipo</option>
            <?php foreach ($employees as $id => $name): ?><option value="<?php echo $e((string) $id); ?>"<?php echo $f['empleado'] === (string) $id ? ' selected' : ''; ?>><?php echo $e($name); ?></option><?php endforeach; ?>
          </select></label>
          <?php endif; ?>
          <div class="flex items-end gap-2 sm:col-span-2">
            <button type="submit" class="flex-1 inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white text-sm font-semibold hover:bg-primary/90 transition-colors cursor-pointer"><span class="material-symbols-outlined text-[17px]" aria-hidden="true">filter_list</span>Filtrar</button>
            <a href="<?php echo $e($url([])); ?>" data-commercial-filter-link class="w-10 h-10 inline-flex items-center justify-center rounded-xl bg-surface-container-low border border-outline-variant/40 text-on-surface hover:bg-surface-container transition-colors" data-scm-tip="Limpiar filtros" aria-label="Limpiar filtros"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">restart_alt</span></a>
          </div>
        </div>
      </form>

      <?php if ($listing['rows'] === []): ?>
        <div class="bg-surface-container-lowest rounded-3xl border border-surface-container p-12 text-center space-y-3">
          <div class="w-16 h-16 rounded-2xl bg-surface-container text-secondary flex items-center justify-center mx-auto"><span class="material-symbols-outlined text-[32px]" aria-hidden="true">signpost</span></div>
          <h3 class="text-base font-bold text-on-surface">No hay avisos con estos filtros</h3>
          <p class="text-xs text-secondary max-w-md mx-auto">Cambia el tipo o limpia los filtros para ver otros avisos.</p>
        </div>
      <?php else: ?>
        <div class="space-y-3">
          <div class="text-xs text-secondary font-medium px-1">Mostrando <strong><?php echo count($listing['rows']); ?></strong> de <strong><?php echo $e(number_format((int) $listing['total'], 0, ',', '.')); ?></strong> avisos</div>
          <div class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs overflow-hidden">
            <div class="overflow-x-auto">
              <table class="w-full text-xs text-left text-on-surface">
                <thead class="bg-surface-container-low">
                  <tr class="text-[11px] uppercase tracking-wider text-secondary">
                    <th class="py-3 px-4 font-semibold whitespace-nowrap">Aviso</th>
                    <th class="py-3 px-4 font-semibold whitespace-nowrap">Inmueble</th>
                    <th class="py-3 px-4 font-semibold whitespace-nowrap">Tarea</th>
                    <th class="py-3 px-4 font-semibold whitespace-nowrap">Ubicación</th>
                    <th class="py-3 px-4 font-semibold whitespace-nowrap">¿Pegó el aviso?</th>
                    <?php if (!$mine): ?><th class="py-3 px-4 font-semibold whitespace-nowrap">Funcionario</th><?php endif; ?>
                    <th class="py-3 px-4 font-semibold whitespace-nowrap"><span class="sr-only">Acciones</span></th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-surface-container">
                  <?php foreach ($listing['rows'] as $row): ?>
                    <tr class="hover:bg-surface-container-low/60 transition-colors" data-commercial-sign-registry-row="<?php echo (int) $row['id']; ?>">
                      <td class="py-3 px-4 align-middle whitespace-nowrap">
                        <strong class="font-semibold text-primary">#<?php echo (int) $row['id']; ?></strong>
                        <span class="ml-1.5 px-2 py-0.5 rounded-full text-[11px] font-semibold <?php echo $row['tipo'] === 'Nuevo' ? 'bg-primary-container text-on-surface' : 'bg-surface-container text-on-surface'; ?>"><?php echo $e($row['tipo'] !== '' ? $row['tipo'] : 'Aviso'); ?></span>
                        <span class="block text-[11px] text-secondary mt-0.5"><?php echo $e($row['fecha']); ?></span>
                      </td>
                      <td class="py-3 px-4 align-middle whitespace-nowrap">
                        <?php if ($row['inmueble'] !== ''): ?>
                          <button type="button" class="inline-flex items-center gap-1 font-semibold text-primary hover:underline cursor-pointer" data-commercial-property-detail="<?php echo $e($row['inmueble']); ?>" data-scm-tip="Ficha" data-scm-tip-detail="Ver la ficha del inmueble."><span class="material-symbols-outlined text-[15px]" aria-hidden="true">home</span>#<?php echo $e($row['inmueble']); ?></button>
                        <?php else: ?><span class="text-secondary">—</span><?php endif; ?>
                        <span class="block text-[11px] text-secondary"><?php echo $e(implode(' · ', array_filter([$row['tipo_inmueble'], $row['categoria']]))); ?></span>
                        <?php if ($history && $row['inmueble'] !== '') echo CommercialSignPeriodsView::button($row['inmueble']); ?>
                      </td>
                      <td class="py-3 px-4 align-middle whitespace-nowrap">
                        <?php if ($row['tarea'] > 0 && $canTask): ?>
                          <button type="button" class="font-semibold text-primary hover:underline cursor-pointer" data-commercial-open-case="<?php echo (int) $row['tarea']; ?>">#<?php echo (int) $row['tarea']; ?></button>
                        <?php elseif ($row['tarea'] > 0): ?>#<?php echo (int) $row['tarea']; ?>
                        <?php else: ?><span class="text-secondary">Sin tarea</span><?php endif; ?>
                      </td>
                      <td class="py-3 px-4 align-middle min-w-[200px]">
                        <span class="block font-medium"><?php echo $e($row['barrio'] !== '' ? $row['barrio'] : 'Sin barrio'); ?><?php echo $row['ruta'] !== '' ? ' · ' . $e($row['ruta']) : ''; ?></span>
                        <?php if ($row['punto_referencia'] !== ''): ?><span class="block text-[11px] text-secondary"><?php echo $e($row['punto_referencia']); ?></span><?php endif; ?>
                      </td>
                      <td class="py-3 px-4 align-middle min-w-[140px]">
                        <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold <?php echo $row['pego'] === 'Si' ? 'bg-emerald-100 text-emerald-800' : 'bg-error-container text-on-error-container'; ?>"><?php echo $e($row['pego'] === 'Si' ? 'Sí' : ($row['pego'] === 'No' ? 'No' : 'Sin dato')); ?></span>
                        <?php if ($row['razon'] !== ''): ?><span class="block text-[11px] text-secondary mt-0.5"><?php echo $e($row['razon']); ?></span><?php endif; ?>
                      </td>
                      <?php if (!$mine): ?><td class="py-3 px-4 align-middle whitespace-nowrap"><?php echo $e($row['creador'] !== '' ? $row['creador'] : 'Sin funcionario'); ?></td><?php endif; ?>
                      <td class="py-3 px-4 align-middle whitespace-nowrap text-right">
                        <button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-primary text-white hover:bg-primary/90 text-xs font-semibold transition-all cursor-pointer" data-commercial-registry-sign="<?php echo (int) $row['id']; ?>" data-portafolio="<?php echo $mine ? '1' : ''; ?>" data-scm-tip="Ver aviso" data-scm-tip-detail="Fotos, ubicación y página pública del aviso.">
                          <span class="material-symbols-outlined text-[15px]" aria-hidden="true">photo_library</span>Ver aviso<?php echo $row['fotos'] > 0 ? ' (' . (int) $row['fotos'] . ')' : ''; ?>
                        </button>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
          <?php if ($listing['pages'] > 1): ?>
            <?php $page = (int) $listing['page']; ?>
            <nav class="flex items-center justify-center gap-2 pt-1" aria-label="Páginas de avisos">
              <?php if ($page > 1): ?><a href="<?php echo $e($url($current + ['av_page' => $page - 1])); ?>" data-commercial-filter-link class="px-4 py-2 rounded-xl bg-surface-container hover:bg-surface-container-high text-on-surface text-xs font-semibold">Anterior</a><?php endif; ?>
              <span class="text-xs text-secondary font-medium">Página <?php echo $page; ?> de <?php echo (int) $listing['pages']; ?></span>
              <?php if ($page < $listing['pages']): ?><a href="<?php echo $e($url($current + ['av_page' => $page + 1])); ?>" data-commercial-filter-link class="px-4 py-2 rounded-xl bg-surface-container hover:bg-surface-container-high text-on-surface text-xs font-semibold">Siguiente</a><?php endif; ?>
            </nav>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </section>
<?php
    return (string) ob_get_clean();
  }
}
