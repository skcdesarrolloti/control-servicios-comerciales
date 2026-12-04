<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialOwnerRequests;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Commercial\CommercialPropertyUnpublishService;

/**
 * Inmuebles › Solicitudes del propietario: lo que los propietarios piden desde su menú (actualización, cambio de precio,
 * publicar de nuevo, retirar de la promoción). Cada solicitud se atiende con la acción del inmueble (la misma de su
 * tarjeta), que la cierra sola, o se cierra con una respuesta para el propietario. Estilo de Inmuebles.
 */
final class CommercialOwnerRequestsView
{
  private const INPUT = 'w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all';
  private const BUTTON = 'inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-surface-container-low text-on-surface hover:bg-surface-container border border-outline-variant/40 text-xs font-semibold transition-all cursor-pointer whitespace-nowrap';

  /**
   * @param array{rows:list<array<string,mixed>>,counts:array{pendientes:int,atendidas:int},estado:string} $listing
   * @param array<string,mixed> $filters
   */
  public static function render(array $listing, array $filters, ?CommercialAccessPolicy $policy, string $baseUrl): string
  {
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $state = $listing['estado'];
    $type = trim((string) ($filters['tipo_solicitud'] ?? ''));
    $search = trim((string) ($filters['busqueda'] ?? ''));
    $url = static fn(array $params): string => rtrim($baseUrl, '/') . '/index.php?' . http_build_query(array_filter(['tab' => 'inmuebles', 'property_subtab' => 'solicitudes_propietario'] + $params, static fn($value): bool => $value !== '' && $value !== null));
    $can = static fn(string $action): bool => !$policy instanceof CommercialAccessPolicy || $policy->canAct($action);
    ob_start(); ?>
    <div data-commercial-owner-requests class="space-y-4">
      <nav class="flex flex-wrap items-center gap-2" aria-label="Estado de las solicitudes">
        <?php foreach (['pendientes' => 'Pendientes', 'atendidas' => 'Atendidas'] as $key => $label): $active = $state === $key; ?>
          <a href="<?php echo $e($url(['estado_solicitud' => $key === 'pendientes' ? '' : $key, 'tipo_solicitud' => $type, 'busqueda' => $search])); ?>" data-commercial-filter-link <?php echo $active ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $active ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
            <span><?php echo $e($label); ?></span>
            <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo $e(number_format($listing['counts'][$key])); ?></span>
          </a>
        <?php endforeach; ?>
      </nav>

      <form method="GET" action="<?php echo $e(rtrim($baseUrl, '/') . '/index.php'); ?>" data-commercial-properties-filter-form class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs">
        <input type="hidden" name="tab" value="inmuebles"><input type="hidden" name="property_subtab" value="solicitudes_propietario">
        <?php if ($state === 'atendidas'): ?><input type="hidden" name="estado_solicitud" value="atendidas"><?php endif; ?>
        <div class="grid grid-cols-1 md:grid-cols-[2fr_1fr_auto] gap-3 items-center">
          <div class="relative">
            <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-secondary text-[18px]" aria-hidden="true">search</span>
            <input type="search" name="busqueda" value="<?php echo $e($search); ?>" placeholder="Buscar por código, propietario o mensaje…" aria-label="Buscar" class="<?php echo self::INPUT; ?> pl-9">
          </div>
          <select name="tipo_solicitud" aria-label="Tipo de solicitud" class="<?php echo self::INPUT; ?>">
            <option value="">Todos los tipos</option>
            <?php foreach (CommercialOwnerRequests::TYPES as $key => $label): ?><option value="<?php echo $e($key); ?>"<?php echo $type === $key ? ' selected' : ''; ?>><?php echo $e($label); ?></option><?php endforeach; ?>
          </select>
          <div class="flex items-center gap-2">
            <button type="submit" class="flex-1 inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_list</span><span>Filtrar</span></button>
            <a href="<?php echo $e($url([])); ?>" data-commercial-tab="inmuebles" class="px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary text-xs font-semibold transition-all cursor-pointer border border-outline-variant/30" data-scm-tip="Limpiar filtros"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">restart_alt</span></a>
          </div>
        </div>
      </form>

      <?php if ($listing['rows'] === []): ?>
        <div class="bg-surface-container-lowest p-10 rounded-2xl border border-surface-container shadow-xs text-center space-y-2">
          <span class="material-symbols-outlined text-[40px] text-secondary" aria-hidden="true">mark_email_read</span>
          <p class="text-sm font-semibold text-on-surface"><?php echo $state === 'pendientes' ? 'No hay solicitudes pendientes.' : 'Todavía no hay solicitudes atendidas.'; ?></p>
          <p class="text-xs text-secondary">Aquí llegan las solicitudes que los propietarios hacen desde su menú de propietario.</p>
        </div>
      <?php else: ?>
        <div class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs overflow-x-auto">
          <table class="w-full text-xs">
            <thead class="bg-surface-container-low text-secondary uppercase tracking-wide text-[11px]">
              <tr>
                <th scope="col" class="text-left px-4 py-3">Solicitud</th>
                <th scope="col" class="text-left px-4 py-3">Inmueble</th>
                <th scope="col" class="text-left px-4 py-3">Propietario</th>
                <th scope="col" class="text-left px-4 py-3">Qué pide</th>
                <th scope="col" class="text-left px-4 py-3">Consultor/a</th>
                <th scope="col" class="text-left px-4 py-3"><?php echo $state === 'pendientes' ? 'Atender' : 'Estado'; ?></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-surface-container">
              <?php foreach ($listing['rows'] as $row):
                $id = (int) $row['_ID'];
                $code = trim((string) ($row['id_inmueble'] ?? ''));
                $kind = CommercialOwnerRequests::type($row);
                $propertyState = trim((string) ($row['inmueble_estado'] ?? ''));
                $published = in_array($propertyState, CommercialPropertiesRepository::STATUSES_PUBLIC, true);
                $draft = in_array($propertyState, CommercialPropertiesRepository::STATUSES_PENDING, true);
                $date = is_numeric($row['fecha'] ?? null) && (int) $row['fecha'] > 0 ? date('Y-m-d', (int) $row['fecha']) : substr((string) ($row['cct_created'] ?? ''), 0, 10);
                $price = trim((string) ($row['precio_solicitado'] ?? ''));
              ?>
              <tr class="align-top">
                <td class="px-4 py-3 whitespace-nowrap"><b class="text-on-surface">#<?php echo $e($id); ?></b><span class="block text-secondary"><?php echo $e($date); ?></span></td>
                <td class="px-4 py-3">
                  <button type="button" class="font-semibold text-primary hover:underline cursor-pointer" data-commercial-property-detail="<?php echo $e($code); ?>" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información y las fotos del inmueble.">#<?php echo $e($code); ?></button>
                  <span class="block text-secondary"><?php echo $e(trim((string) ($row['inmueble_direccion'] ?? '')) ?: trim((string) ($row['inmueble_barrio'] ?? ''))); ?></span>
                  <span class="inline-block mt-1 px-2 py-0.5 rounded-full bg-surface-container text-on-surface text-[11px] font-semibold"><?php echo $e($propertyState !== '' ? $propertyState : 'Sin estado'); ?></span>
                </td>
                <td class="px-4 py-3 text-on-surface"><?php echo $e(trim((string) ($row['propietario_nombre'] ?? '')) ?: 'Sin nombre'); ?></td>
                <td class="px-4 py-3 max-w-[340px]">
                  <span class="inline-block px-2 py-0.5 rounded-full bg-primary/10 text-primary text-[11px] font-bold"><?php echo $e(CommercialOwnerRequests::TYPES[$kind]); ?></span>
                  <?php if ($price !== ''): ?><span class="block mt-1 font-semibold text-on-surface">Precio pedido: <?php echo $e(is_numeric($price) ? '$ ' . number_format((float) $price, 0, ',', '.') : $price); ?></span><?php endif; ?>
                  <p class="mt-1 text-on-surface whitespace-pre-line"><?php echo $e(trim((string) ($row['mensaje'] ?? ''))); ?></p>
                  <?php if (trim((string) ($row['respuesta'] ?? '')) !== ''): ?><p class="mt-1 text-secondary"><b>Respuesta:</b> <?php echo $e(trim((string) $row['respuesta'])); ?></p><?php endif; ?>
                </td>
                <td class="px-4 py-3 text-on-surface"><?php echo $e(trim((string) ($row['consultor_nombre'] ?? '')) ?: 'Sin asignar'); ?></td>
                <td class="px-4 py-3">
                  <?php if ($state === 'pendientes'): ?>
                    <div class="flex flex-wrap gap-1.5">
                      <?php if (in_array($kind, ['actualizacion', 'precio'], true) && $published && $can('inmueble_actualizar')): ?>
                        <button type="button" class="<?php echo self::BUTTON; ?>" data-commercial-property-operation="actualizar" data-property-code="<?php echo $e($code); ?>" data-scm-tip="Actualizar inmueble" data-scm-tip-detail="Haz el cambio que pide el propietario. Al guardar, la solicitud queda atendida."><span class="material-symbols-outlined text-[15px]" aria-hidden="true">edit_note</span>Actualizar</button>
                      <?php elseif (in_array($kind, ['actualizacion', 'precio'], true) && $draft && $can('inmueble_editar')): ?>
                        <button type="button" class="<?php echo self::BUTTON; ?>" data-commercial-property-operation="editar" data-property-code="<?php echo $e($code); ?>" data-scm-tip="Editar inmueble" data-scm-tip-detail="El inmueble está en borrador: corrígelo y luego cierra la solicitud con una respuesta."><span class="material-symbols-outlined text-[15px]" aria-hidden="true">edit</span>Editar</button>
                      <?php elseif ($kind === 'publicar' && ($draft || \SCM\Commercial\CommercialPropertyEntryService::isRepublishState($propertyState)) && $can('inmueble_publicar')): ?>
                        <button type="button" class="<?php echo self::BUTTON; ?>" data-commercial-property-operation="publicar" data-property-code="<?php echo $e($code); ?>" data-scm-tip="Publicar inmueble" data-scm-tip-detail="Revisa la información y publícalo. Al publicarlo, la solicitud queda atendida."><span class="material-symbols-outlined text-[15px]" aria-hidden="true">public</span>Publicar</button>
                      <?php elseif ($kind === 'retirar' && in_array($propertyState, CommercialPropertyUnpublishService::PUBLISHED, true) && $can('inmueble_despublicar')): ?>
                        <button type="button" class="<?php echo self::BUTTON; ?>" data-commercial-property-unpublish="<?php echo $e($code); ?>" data-scm-tip="Despublicar" data-scm-tip-detail="Quita el inmueble del portal con su estado y motivo. Al despublicarlo, la solicitud queda atendida."><span class="material-symbols-outlined text-[15px]" aria-hidden="true">unpublished</span>Despublicar</button>
                      <?php endif; ?>
                      <button type="button" class="<?php echo self::BUTTON; ?>" data-commercial-owner-request-close="<?php echo $e($id); ?>" data-request-label="<?php echo $e(CommercialOwnerRequests::TYPES[$kind] . ' · inmueble #' . $code); ?>" data-scm-tip="Responder y cerrar" data-scm-tip-detail="Si ya estaba hecho o no procede: escribe la respuesta y le llega al propietario por correo."><span class="material-symbols-outlined text-[15px]" aria-hidden="true">reply</span>Responder</button>
                    </div>
                  <?php else: ?>
                    <span class="inline-block px-2 py-0.5 rounded-full bg-surface-container text-on-surface text-[11px] font-semibold"><?php echo $e(trim((string) ($row['estado'] ?? ''))); ?></span>
                    <?php if (is_numeric($row['fecha_actualizacion'] ?? null) && (int) $row['fecha_actualizacion'] > 0): ?><span class="block text-secondary mt-1"><?php echo $e(date('Y-m-d', (int) $row['fecha_actualizacion'])); ?></span><?php endif; ?>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

      <dialog data-commercial-owner-request-dialog class="rounded-3xl p-0 w-[min(520px,92vw)] border border-surface-container shadow-xl backdrop:bg-inverse-surface/40">
        <form method="dialog" class="p-6 space-y-4" data-commercial-owner-request-form>
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined" aria-hidden="true">reply</span></div>
            <div><h2 class="text-base font-bold text-on-surface">Responder y cerrar la solicitud</h2><p class="text-xs text-secondary" data-commercial-owner-request-label></p></div>
          </div>
          <label class="block text-xs font-bold text-on-surface">Respuesta para el propietario *
            <textarea name="respuesta" rows="4" maxlength="2000" required class="mt-1.5 <?php echo self::INPUT; ?>" placeholder="Por ejemplo: el precio ya estaba actualizado en la página."></textarea>
          </label>
          <p class="text-xs text-secondary">Le llega por correo y la solicitud queda cerrada. Si vas a hacer el cambio, mejor usa el botón de la acción: al guardar se cierra sola.</p>
          <p class="text-xs text-error" data-commercial-owner-request-error hidden></p>
          <div class="flex justify-end gap-2">
            <button type="button" value="cancel" data-commercial-owner-request-cancel class="px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold border border-outline-variant/30 cursor-pointer">Cancelar</button>
            <button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">send</span>Enviar y cerrar</button>
          </div>
        </form>
      </dialog>
    </div>
    <?php return (string) ob_get_clean();
  }
}
