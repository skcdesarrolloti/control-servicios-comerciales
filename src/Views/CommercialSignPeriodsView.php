<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\Routes\RouteCatalog;
use SCM\Commercial\Signs\SignPeriods;

/** Popup «Historial del aviso»: cuándo estuvo puesto el aviso de un inmueble, por qué ruta iba y cuántos días lleva (SignPeriods). */
final class CommercialSignPeriodsView
{
  /** @param array{listo:bool,dias:int,fiable:bool,tramos:list<array<string,mixed>>} $history */
  public static function render(array $history, int $now): string
  {
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (!$history['listo']) return '<p class="text-sm text-secondary">El historial todavía no se ha armado. Se arma solo en la próxima revisión, que corre cada 15 minutos.</p>';
    if ($history['tramos'] === []) return '<p class="text-sm text-secondary">No hay registro de que este inmueble haya tenido aviso.</p>';
    $day = static fn($time): string => date('d/m/Y', (int) $time);
    $days = static fn(int $count): string => number_format($count, 0, ',', '.') . ($count === 1 ? ' día' : ' días');
    ob_start(); ?>
    <div class="text-left space-y-4" data-sign-history-box>
      <p class="rounded-2xl bg-surface-container-low px-4 py-3 text-sm text-on-surface"><strong><?php echo $e($days($history['dias'])); ?></strong> puesto en total<?php echo $history['fiable'] ? '.' : ', al menos: hay fechas que no se saben.'; ?></p>
      <ol class="divide-y divide-surface-container">
        <?php foreach (array_reverse($history['tramos']) as $row): $open = (int) $row['hasta'] === 0; $length = (int) floor(((int) $row['hasta'] ?: $now) / 86400) - (int) floor((int) $row['desde'] / 86400); ?>
          <li class="py-3 flex items-start gap-3 text-xs">
            <span class="mt-0.5 material-symbols-outlined text-[18px] <?php echo $open ? 'text-primary' : 'text-secondary'; ?>" aria-hidden="true"><?php echo $open ? 'signpost' : ($row['fin'] === 'suspendido' ? 'pause_circle' : ($row['fin'] === 'cambio' ? 'alt_route' : 'cancel')); ?></span>
            <div class="min-w-0 space-y-0.5">
              <p class="font-bold text-on-surface"><?php echo $e(((int) $row['desde_fiable'] === 1 ? 'Desde el ' : 'Ya estaba el ') . $day($row['desde'])); ?><?php echo $open ? ' · sigue puesto' : $e(((int) $row['hasta_fiable'] === 1 ? ' hasta el ' : ' · se vio por última vez el ') . $day($row['hasta'])); ?></p>
              <p class="text-secondary"><?php echo $e(implode(' · ', array_filter([SignPeriods::STARTS[$row['inicio']] ?? '', $open ? '' : trim((SignPeriods::ENDS[$row['fin']] ?? '') . ($row['detalle'] !== '' ? ': ' . $row['detalle'] : '')), $days(max(0, $length))]))); ?></p>
              <p class="text-secondary"><?php echo $e(implode(' · ', array_filter([$row['barrio'], $row['ruta'] !== '' ? RouteCatalog::label($row['ruta']) : 'Sin ruta', $row['ruta_barrio'] !== '' && $row['ruta_barrio'] !== $row['ruta'] ? 'su barrio es de la ' . RouteCatalog::label($row['ruta_barrio']) : '']))); ?></p>
            </div>
          </li>
        <?php endforeach; ?>
      </ol>
      <p class="text-[11px] text-secondary">Un retoque no reinicia la cuenta. Si cambia de ruta, cada tramo guarda la que tenía entonces.</p>
    </div>
    <?php return (string) ob_get_clean();
  }

  /** El botón que lo abre, donde ya sale el inmueble. */
  public static function button(string $code): string
  {
    $safe = htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<button type="button" class="inline-flex items-center gap-1 text-[11px] font-semibold text-secondary hover:text-primary hover:underline cursor-pointer" data-sign-history="' . $safe . '"><span class="material-symbols-outlined text-[14px]" aria-hidden="true">history</span>Historial del aviso</button>';
  }
}
