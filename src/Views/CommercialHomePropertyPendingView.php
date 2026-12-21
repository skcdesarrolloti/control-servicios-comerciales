<?php

declare(strict_types=1);

namespace SCM\Views;

/**
 * Popups del Inicio con los pendientes de Inmuebles (CommercialHomePropertyPending): uno por subpestaña, en la misma cola
 * de avisos que los de tareas, cupos y avalúo (commercial-dashboard.js los abre uno tras otro).
 */
final class CommercialHomePropertyPendingView
{
  /** Subpestaña => ícono, título, texto y encabezado de la columna de detalle. */
  private const POPUPS = [
    'pendientes' => ['pending_actions', 'Pendientes por publicar', 'Inmuebles que todavía no salen al portal. Publícalos o, si ya no van, sácalos de la lista.', 'Estado'],
    'negocio_desistido' => ['undo', 'Negocio desistido', 'Volvieron a borrador porque se desistió el negocio. Publícalos de nuevo o despublícalos si el propietario ya no sigue.', 'Motivo'],
    'solicitudes_propietario' => ['contact_mail', 'Solicitudes del propietario', 'Los propietarios esperan respuesta a lo que pidieron desde su menú.', 'Solicitud'],
    'precios_atipicos' => ['price_check', 'Precios atípicos por m²', 'No se publicaron porque su valor por m² se sale del rango y siguen por revisar.', 'Diferencia'],
  ];

  /** @param array<string,array<string,mixed>> $pending */
  public static function render(array $pending, string $baseUrl): string
  {
    $html = '';
    foreach (self::POPUPS as $key => $popup) {
      if ((int) ($pending[$key]['total'] ?? 0) > 0) $html .= self::popup($key, $popup, $pending[$key], $baseUrl);
    }
    return $html;
  }

  /** @param array{0:string,1:string,2:string,3:string} $popup @param array<string,mixed> $data */
  private static function popup(string $key, array $popup, array $data, string $baseUrl): string
  {
    [$icon, $title, $text, $column] = $popup;
    $e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $team = !empty($data['team']);
    // Pendientes por publicar muestra los de todos: sin alcance de equipo, el enlace abre solo los de la persona.
    $query = ['tab' => 'inmuebles', 'property_subtab' => $key] + ($key === 'pendientes' && !$team ? ['id_funcionario' => $data['employee']] : []);
    $url = rtrim($baseUrl, '/') . '/index.php?' . http_build_query($query);
    $id = 'inmuebles_' . $key;
    ob_start(); ?>
    <div class="fixed inset-0 z-50 items-center justify-center p-4 sm:p-6 bg-[#061D49]/50 backdrop-blur-md commercial-modal commercial-advisory-modal" id="commercial-advisory-modal-<?php echo $id; ?>" role="dialog" aria-modal="true" aria-labelledby="commercial-advisory-title-<?php echo $id; ?>" aria-hidden="true" data-commercial-advisory-modal="<?php echo $id; ?>" data-auto-open="1">
      <div class="bg-surface-container-lowest w-full max-w-4xl max-h-[94vh] rounded-3xl shadow-modal border border-surface-container overflow-hidden flex flex-col relative" role="document">
        <header class="flex items-start justify-between gap-4 p-6 border-b border-surface-container bg-surface-container-lowest">
          <div class="flex items-start gap-4">
            <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true"><?php echo $icon; ?></span></div>
            <div>
              <p class="text-[11px] font-semibold uppercase tracking-wider text-secondary">Inmuebles · <?php echo $team ? 'Total global del equipo' : 'Mis inmuebles'; ?></p>
              <div class="flex items-center gap-2.5 flex-wrap"><h2 id="commercial-advisory-title-<?php echo $id; ?>" class="text-xl font-bold text-on-surface"><?php echo $e($title); ?></h2><span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-error-container text-on-error-container"><?php echo $e(number_format((int) $data['total'], 0, ',', '.')); ?></span></div>
              <p class="text-sm text-secondary mt-1"><?php echo $e($text); ?></p>
            </div>
          </div>
          <button type="button" class="w-9 h-9 rounded-full bg-surface-container-low text-secondary flex items-center justify-center shrink-0" data-commercial-close-advisory aria-label="Cerrar <?php echo $e($title); ?>"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span></button>
        </header>
        <div class="p-6 space-y-4 overflow-y-auto min-h-0">
          <?php if ($team && $data['people'] !== []): ?>
            <section class="rounded-2xl border border-surface-container overflow-hidden" data-home-pending-people>
              <h3 class="px-4 py-3 text-sm font-semibold text-on-surface bg-surface-container-low">Por consultor/a</h3>
              <ul class="flex flex-wrap gap-2 p-4">
                <?php foreach ($data['people'] as $person): ?>
                  <li class="flex items-center gap-2 px-3 py-1.5 rounded-xl bg-surface-container text-xs text-on-surface"><span class="font-semibold"><?php echo $e($person['nombre']); ?></span><span class="px-2 py-0.5 rounded-full bg-inverse-surface text-on-secondary text-[11px] font-bold"><?php echo (int) $person['total']; ?></span></li>
                <?php endforeach; ?>
              </ul>
            </section>
          <?php endif; ?>
          <div class="rounded-2xl border border-surface-container overflow-hidden">
            <div class="overflow-x-auto max-h-[420px] overflow-y-auto">
              <table class="w-full text-xs">
                <thead class="bg-surface-container-low text-secondary sticky top-0"><tr><th class="text-left px-4 py-2.5 font-semibold">Inmueble</th><th class="text-left px-3 py-2.5 font-semibold"><?php echo $e($column); ?></th><?php if ($team): ?><th class="text-left px-3 py-2.5 font-semibold">Consultor/a</th><?php endif; ?><th class="text-right px-4 py-2.5 font-semibold">Ficha</th></tr></thead>
                <tbody>
                  <?php foreach ($data['rows'] as $row): ?>
                    <tr class="border-t border-surface-container" data-home-pending-row="<?php echo $e($row['codigo']); ?>">
                      <td class="px-4 py-2.5"><b class="text-on-surface">#<?php echo $e($row['codigo']); ?></b> <span class="text-secondary"><?php echo $e($row['inmueble']); ?></span></td>
                      <td class="px-3 py-2.5"><?php echo $e($row['detalle']); ?></td>
                      <?php if ($team): ?><td class="px-3 py-2.5"><?php echo $e($row['funcionario']); ?></td><?php endif; ?>
                      <td class="px-4 py-2.5"><div class="flex justify-end"><button type="button" class="inline-flex items-center justify-center w-8 h-8 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary border border-outline-variant/40 cursor-pointer" data-commercial-property-detail="<?php echo $e($row['codigo']); ?>" aria-label="Ficha del inmueble #<?php echo $e($row['codigo']); ?>" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información y las fotos del inmueble sin salir de aquí."><span class="material-symbols-outlined text-[18px]" aria-hidden="true">visibility</span></button></div></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
        <div class="p-4 bg-surface-container-low border-t border-surface-container flex items-center justify-end gap-3">
          <button type="button" class="px-4 py-2 rounded-xl text-xs font-semibold text-secondary hover:text-on-surface hover:bg-surface-container transition-colors cursor-pointer" data-commercial-close-advisory>Más tarde</button>
          <a href="<?php echo $e($url); ?>" data-commercial-filter-link class="px-5 py-2 rounded-xl text-xs font-bold text-white bg-primary hover:bg-primary/90 transition-all shadow-sm flex items-center gap-1.5 cursor-pointer"><span>Gestionar</span><span class="material-symbols-outlined text-[16px]" aria-hidden="true">arrow_forward</span></a>
        </div>
      </div>
    </div>
    <?php return (string) ob_get_clean();
  }
}
