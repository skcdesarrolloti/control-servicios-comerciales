<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Sales\SaleReviews;
use SCM\Core\Auth;
use SCM\Core\Database;

/** Inmuebles › Ventas por revisar (SaleReviews): qué ventas fueron nuestras, cuáles de otros y cuáles faltan por confirmar. Estilo de Inmuebles. */
final class CommercialSaleReviewsView
{
  private const INPUT = 'w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all';
  private const PRIMARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer whitespace-nowrap';
  private const SECONDARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold border border-outline-variant/30 transition-all cursor-pointer whitespace-nowrap';
  private const HELP = [
    'por_revisar' => 'Dicen Vendido, pero falta saber quién vendió o falta el soporte. Mientras tanto no se cuentan como ventas nuestras confirmadas.',
    'nuestras' => 'Están registradas, cuentan en las metas y tienen su soporte.',
    'externas' => 'Las vendió el propietario u otra inmobiliaria. No cuentan en las metas.',
    'descartadas' => 'Ventas que se anularon y casos en que no hubo venta.',
  ];

  /**
   * @param array{rows:list<array<string,mixed>>,counts:array<string,int>,grupo:string} $listing
   * @param array<string,mixed> $filters
   * @param list<array{id:string,name:string}> $people Funcionarios para el filtro; vacío sin alcance de equipo.
   * @param list<string> $agencies
   */
  public static function render(array $listing, array $filters, ?CommercialAccessPolicy $policy, string $baseUrl, array $people = [], array $agencies = []): string
  {
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $group = $listing['grupo'];
    $search = trim((string) ($filters['busqueda'] ?? ''));
    $person = trim((string) ($filters['id_funcionario'] ?? ''));
    $names = array_column($people, 'name', 'id');
    $url = static fn(array $params): string => rtrim($baseUrl, '/') . '/index.php?' . http_build_query(array_filter(['tab' => 'inmuebles', 'property_subtab' => 'ventas_revisar'] + $params, static fn($value): bool => $value !== ''));
    $can = !$policy instanceof CommercialAccessPolicy || $policy->canAct(SaleReviews::ACTION);
    ob_start(); ?>
    <div data-commercial-sale-reviews class="space-y-4">
      <nav class="flex flex-wrap items-center gap-2" aria-label="Clase de venta">
        <?php foreach (SaleReviews::GROUPS as $key => $label): $active = $group === $key; ?>
          <a href="<?php echo $e($url(['grupo_venta' => $key, 'busqueda' => $search, 'id_funcionario' => $person])); ?>" data-commercial-filter-link <?php echo $active ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $active ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
            <span><?php echo $e($label); ?></span>
            <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo $e(number_format($listing['counts'][$key])); ?></span>
          </a>
        <?php endforeach; ?>
      </nav>
      <form method="GET" action="<?php echo $e(rtrim($baseUrl, '/') . '/index.php'); ?>" data-commercial-properties-filter-form class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs">
        <input type="hidden" name="tab" value="inmuebles"><input type="hidden" name="property_subtab" value="ventas_revisar"><input type="hidden" name="grupo_venta" value="<?php echo $e($group); ?>">
        <div class="grid grid-cols-1 <?php echo $people !== [] ? 'md:grid-cols-[2fr_1fr_auto]' : 'md:grid-cols-[1fr_auto]'; ?> gap-3 items-center">
          <div class="relative">
            <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-secondary text-[18px]" aria-hidden="true">search</span>
            <input type="search" name="busqueda" value="<?php echo $e($search); ?>" placeholder="Buscar por código, tarea o barrio…" aria-label="Buscar" class="<?php echo self::INPUT; ?> pl-9">
          </div>
          <?php if ($people !== []): ?>
          <select name="id_funcionario" aria-label="Consultor/a" class="<?php echo self::INPUT; ?>"><option value="">Todo el equipo</option><?php foreach ($people as $option): ?><option value="<?php echo $e($option['id']); ?>"<?php echo $person === (string) $option['id'] ? ' selected' : ''; ?>><?php echo $e($option['name']); ?></option><?php endforeach; ?></select>
          <?php endif; ?>
          <div class="flex items-center gap-2">
            <button type="submit" class="flex-1 inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_list</span><span>Filtrar</span></button>
            <a href="<?php echo $e($url(['grupo_venta' => $group])); ?>" data-commercial-filter-link class="px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary text-xs font-semibold transition-all cursor-pointer border border-outline-variant/30" data-scm-tip="Limpiar filtros"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">restart_alt</span></a>
          </div>
        </div>
      </form>
      <p class="text-xs text-secondary px-1"><?php echo $e(self::HELP[$group]); ?> Se revisa lo del último año.</p>
      <?php if ($listing['rows'] === []): ?>
        <div class="bg-surface-container-lowest p-10 rounded-2xl border border-surface-container shadow-xs text-center space-y-2">
          <span class="material-symbols-outlined text-[40px] text-secondary" aria-hidden="true">real_estate_agent</span>
          <p class="text-sm font-semibold text-on-surface"><?php echo $group === 'por_revisar' ? 'No hay ventas por revisar.' : 'No hay ventas aquí.'; ?></p>
        </div>
      <?php else: ?>
        <div class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs overflow-x-auto">
          <table class="w-full text-xs">
            <thead class="bg-surface-container-low text-secondary uppercase tracking-wide text-[11px]"><tr>
              <?php foreach (['Inmueble', 'Fecha', 'Valor', $group === 'por_revisar' ? 'Qué falta' : 'Qué se sabe', 'Consultor/a', 'Qué hacer'] as $title): ?><th scope="col" class="text-left px-4 py-3"><?php echo $e($title); ?></th><?php endforeach; ?>
            </tr></thead>
            <tbody class="divide-y divide-surface-container"><?php foreach ($listing['rows'] as $row) echo self::row($row, $can, $names, $e); ?></tbody>
          </table>
        </div>
      <?php endif; ?>
      <?php if ($can) echo self::dialog($agencies, $e); ?>
    </div>
    <?php return (string) ob_get_clean();
  }

  /** El conteo de la entrada del menú, solo si la ve. @return array<string,int> */
  public static function menuCount(CommercialAccessPolicy $policy, Database $db): array
  {
    if (!$policy->canSubview('inmuebles', 'ventas_revisar')) return [];
    $count = (new SaleReviews($db))->pendingCount(Auth::employeeId(), $policy->canSeeAll('inmuebles'), time());
    return $count === null ? [] : ['inmuebles.ventas_revisar' => $count];
  }

  /** @param array<string,mixed> $row @param array<string,string> $names @param \Closure(mixed):string $e */
  private static function row(array $row, bool $can, array $names, \Closure $e): string
  {
    $review = is_array($row['revision']) ? $row['revision'] : [];
    $proof = trim((string) ($review['soporte'] ?? ''));
    ob_start(); ?>
    <tr class="align-top">
      <td class="px-4 py-3">
        <?php if ($row['codigo'] !== ''): ?><button type="button" class="font-semibold text-primary hover:underline cursor-pointer" data-commercial-property-detail="<?php echo $e($row['codigo']); ?>" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información y las fotos del inmueble.">#<?php echo $e($row['codigo']); ?></button><?php endif; ?>
        <span class="block text-on-surface"><?php echo $e($row['titulo']); ?></span>
        <?php if ((int) $row['id_tarea'] > 0): ?><button type="button" class="block text-primary hover:underline cursor-pointer" data-commercial-open-case="<?php echo (int) $row['id_tarea']; ?>">Tarea #<?php echo (int) $row['id_tarea']; ?></button><?php endif; ?>
      </td>
      <td class="px-4 py-3 whitespace-nowrap text-on-surface"><?php echo $e((int) $row['fecha'] > 0 ? date('d/m/Y', (int) $row['fecha']) : 'Sin fecha'); ?></td>
      <td class="px-4 py-3 whitespace-nowrap text-on-surface"><?php echo $e((int) $row['valor'] > 0 ? '$ ' . number_format((int) $row['valor'], 0, ',', '.') : '—'); ?></td>
      <td class="px-4 py-3 max-w-[340px] space-y-1">
        <?php if ($row['grupo'] === 'por_revisar'): foreach ($row['problemas'] as $problem): ?><p class="text-on-surface"><?php echo $e($problem); ?></p><?php endforeach; endif; ?>
        <?php if (($review['clase'] ?? '') === SaleReviews::EXTERNAL): ?><p class="text-on-surface font-semibold"><?php echo $e((SaleReviews::SELLERS[$review['vendedor']] ?? 'Por fuera') . (($review['inmobiliaria'] ?? '') !== '' ? ': ' . $review['inmobiliaria'] : '')); ?></p><?php endif; ?>
        <?php if (($review['clase'] ?? '') === SaleReviews::VOID): ?><p class="text-on-surface font-semibold">Venta anulada</p><?php elseif (($review['clase'] ?? '') === SaleReviews::NOT_SOLD): ?><p class="text-on-surface font-semibold">No hubo venta</p><?php endif; ?>
        <?php if (trim((string) ($review['nota'] ?? '')) !== ''): ?><p class="text-secondary whitespace-pre-line"><?php echo $e($review['nota']); ?></p><?php endif; ?>
        <?php if ($proof !== ''): ?><p class="text-secondary">Soporte: <?php echo preg_match('#^https?://#', $proof) === 1 ? '<a class="text-primary hover:underline" target="_blank" rel="noopener" href="' . $e($proof) . '">ver archivo</a>' : $e($proof); ?></p><?php endif; ?>
      </td>
      <td class="px-4 py-3 text-on-surface"><?php echo $e($names[$row['id_empleado']] ?? ($names === [] ? 'Tú' : 'Sin consultor/a')); ?></td>
      <td class="px-4 py-3"><?php if ($can): ?><button type="button" class="<?php echo $row['grupo'] === 'por_revisar' ? self::PRIMARY : self::SECONDARY; ?>" data-sale-review="<?php echo $e($row['clave']); ?>" data-registered="<?php echo (int) $row['id_venta'] > 0 ? '1' : '0'; ?>" data-code="<?php echo $e($row['codigo']); ?>" data-label="<?php echo $e(($row['codigo'] !== '' ? '#' . $row['codigo'] . ' · ' : '') . $row['titulo'] . ((int) $row['id_tarea'] > 0 ? ' · tarea #' . (int) $row['id_tarea'] : '')); ?>"><span class="material-symbols-outlined text-[16px]" aria-hidden="true"><?php echo $row['grupo'] === 'por_revisar' ? 'fact_check' : 'edit'; ?></span><?php echo $row['grupo'] === 'por_revisar' ? 'Revisar' : 'Corregir'; ?></button><?php else: ?><span class="text-secondary">Lo hace quien tenga el permiso</span><?php endif; ?></td>
    </tr>
    <?php return (string) ob_get_clean();
  }

  /** @param list<string> $agencies @param \Closure(mixed):string $e */
  private static function dialog(array $agencies, \Closure $e): string
  {
    $label = 'block text-xs font-bold text-on-surface';
    ob_start(); ?>
      <dialog data-sale-review-dialog aria-labelledby="scm-sale-review-title" class="m-auto rounded-3xl p-0 w-[min(560px,94vw)] max-h-[92vh] overflow-y-auto border border-surface-container shadow-xl backdrop:bg-inverse-surface/40">
        <form method="dialog" class="p-6 space-y-4" data-sale-review-form>
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined" aria-hidden="true">real_estate_agent</span></div>
            <div class="min-w-0 flex-1"><h2 id="scm-sale-review-title" class="text-base font-bold text-on-surface">¿Qué pasó con esta venta?</h2><p class="text-xs text-secondary" data-sale-review-label></p></div>
            <button type="button" data-sale-review-cancel class="w-8 h-8 rounded-xl hover:bg-surface-container text-secondary flex items-center justify-center cursor-pointer" aria-label="Cerrar" data-scm-tip="Cerrar"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span></button>
          </div>
          <label class="<?php echo $label; ?>">Respuesta *
            <select name="decision" class="mt-1.5 <?php echo self::INPUT; ?>">
              <option value="">Elige…</option>
              <option value="propia" data-for="0">La vendimos nosotros: registrarla</option>
              <option value="soporte" data-for="1">Es nuestra: agregar el soporte</option>
              <option value="externa" data-for="0">La vendió otra persona</option>
              <option value="no_vendido" data-for="0">No se vendió</option>
              <option value="anular" data-for="1">Anular la venta</option>
              <option value="pendiente">Todavía no se sabe</option>
            </select>
          </label>
          <div class="space-y-3" data-sale-part="registrar" hidden>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
              <label class="<?php echo $label; ?>">Inmueble vendido *<input type="text" name="codigo" inputmode="numeric" maxlength="20" class="mt-1.5 <?php echo self::INPUT; ?>"></label>
              <label class="<?php echo $label; ?>">Valor de la venta *<input type="text" name="valor" inputmode="numeric" maxlength="20" placeholder="$ 0" class="mt-1.5 <?php echo self::INPUT; ?>"></label>
              <label class="<?php echo $label; ?>">Fecha de la venta *<input type="date" name="fecha" max="<?php echo $e(date('Y-m-d')); ?>" class="mt-1.5 <?php echo self::INPUT; ?>"></label>
            </div>
            <label class="flex items-start gap-2 text-xs text-on-surface"><input type="checkbox" name="confirmar_registro" value="1" class="mt-0.5"><span>Confirmo que la vendimos nosotros. Cuenta en las metas del responsable de la tarea o, si no hay tarea, del consultor/a del inmueble.</span></label>
          </div>
          <div class="space-y-3" data-sale-part="soporte" hidden>
            <label class="<?php echo $label; ?>">Promesa o escritura <span class="font-normal text-secondary">(PDF o foto)</span><input type="file" name="archivo" accept="application/pdf,image/jpeg,image/png" class="mt-1.5 <?php echo self::INPUT; ?>"></label>
            <label class="<?php echo $label; ?>">O escribe su número y notaría<input type="text" name="soporte" maxlength="200" placeholder="Por ejemplo: escritura 1234, Notaría Tercera" class="mt-1.5 <?php echo self::INPUT; ?>"></label>
          </div>
          <div class="space-y-3" data-sale-part="externa" hidden>
            <label class="<?php echo $label; ?>">¿Quién la vendió? *<select name="vendedor" class="mt-1.5 <?php echo self::INPUT; ?>"><option value="">Elige…</option><?php foreach (SaleReviews::SELLERS as $key => $text): ?><option value="<?php echo $e($key); ?>"><?php echo $e($text); ?></option><?php endforeach; ?></select></label>
            <div data-sale-agency hidden><label class="<?php echo $label; ?>" for="scm-sale-agency">¿Con qué inmobiliaria? <span class="font-normal text-secondary">(si se sabe)</span></label><select id="scm-sale-agency" name="inmobiliaria" multiple data-allow-create data-max="1" data-close-on-pick data-placeholder="Busca o escribe la inmobiliaria…" class="mt-1.5 <?php echo self::INPUT; ?>"><?php foreach ($agencies as $name): ?><option value="<?php echo $e($name); ?>"><?php echo $e($name); ?></option><?php endforeach; ?></select></div>
          </div>
          <div data-sale-part="anular" hidden><label class="flex items-start gap-2 text-xs text-on-surface"><input type="checkbox" name="confirmar_anular" value="1" class="mt-0.5"><span>Confirmo que la venta deja de contar en las metas. Queda guardada con quién la anuló y por qué.</span></label></div>
          <label class="<?php echo $label; ?>"><span data-sale-note-label>Nota</span><textarea name="nota" rows="3" maxlength="<?php echo SaleReviews::MAX_NOTE; ?>" class="mt-1.5 <?php echo self::INPUT; ?>"></textarea></label>
          <p class="text-xs text-secondary">Esto no cambia el estado de la tarea ni el del inmueble.</p>
          <p class="text-xs text-error" role="alert" data-sale-review-error hidden></p>
          <div class="flex justify-end gap-2">
            <button type="button" data-sale-review-cancel class="<?php echo self::SECONDARY; ?> !px-4 !py-2">Cancelar</button>
            <button type="submit" class="<?php echo self::PRIMARY; ?> !px-4 !py-2"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">save</span>Guardar</button>
          </div>
        </form>
      </dialog>
    <?php return (string) ob_get_clean();
  }
}
