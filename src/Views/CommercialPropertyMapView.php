<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Tools\PropertyMapService;
use SCM\Core\Database;

/**
 * Herramientas › Inteligencia inmobiliaria › Mapa de cobertura (?tab=mapa_barrios): los inmuebles públicos (arriendo, venta,
 * arriendo o venta) y los arrendados por contrato en los barrios de Cartagena, en un mapa 3D con una columna por barrio
 * (commercial-property-map.js, MapLibre GL con el mapa base de OpenFreeMap). Datos en PropertyMapService; estilo de
 * Inmuebles (CommercialDashboardView::renderPropertiesPage) y las pestañas de la sección en CommercialRentabilityView::tabs.
 */
final class CommercialPropertyMapView
{
  private const INPUT = 'w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-on-surface text-xs focus:bg-surface-container-lowest focus:border-primary focus:ring-1 focus:ring-primary transition-all';

  /** @return array<string,mixed> */
  public static function context(CommercialAccessPolicy $policy, Database $db, ?\SCM\Core\Settings $settings = null): array
  {
    try {
      $data = (new PropertyMapService($db))->data();
      $failed = false;
    } catch (\Throwable $error) {
      error_log('[commercial-mapa-barrios] ' . $error->getMessage());
      $data = ['rows' => [], 'totals' => array_fill_keys(array_keys(PropertyMapService::CATEGORIES), 0), 'sin_ubicacion' => 0, 'fuera' => 0, 'people' => []];
      $failed = true;
    }
    // Ubicar y Barrio (Mapa de cobertura): con «Actualizar inmueble»; sin Inmuebles de todo el equipo, solo los suyos.
    $canLocate = \SCM\Commercial\Tools\PropertyLocationService::allowed($policy);
    $catalog = [];
    if ($canLocate && $data['sin_ubicacion'] > 0) {
      try {
        $catalog = (new \SCM\Commercial\Tools\PropertyLocationService($db))->catalog();
      } catch (\Throwable $error) {
        error_log('[commercial-mapa-barrios] catálogo de barrios: ' . $error->getMessage());
      }
    }
    return ['data' => $data, 'error' => $failed, 'stats' => \SCM\Commercial\Tools\RentabilityCalculator::mapSettings($settings), 'can_locate' => $canLocate, 'locate_all' => $policy->canSeeAll('inmuebles'), 'barrios' => $catalog];
  }

  private static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  /** @param array<string,mixed> $context */
  public static function render(array $context, string $baseUrl): string
  {
    $data = is_array($context['data'] ?? null) ? $context['data'] : ['rows' => [], 'totals' => [], 'sin_ubicacion' => 0, 'fuera' => 0, 'people' => []];
    $e = static fn($value): string => self::e($value);
    $total = count($data['rows']);
    $canLocate = !empty($context['can_locate']);
    $unlocated = array_values(array_filter($data['rows'], static fn(array $row): bool => $row['y'] === null && $row['n'] === ''));
    $payload = [
      'rows' => $data['rows'],
      'categories' => PropertyMapService::CATEGORIES,
      // Muestra mínima por barrio (confianza y error) y umbrales de ocupación de la estrategia (Configuración).
      'stats' => is_array($context['stats'] ?? null) ? $context['stats'] : \SCM\Commercial\Tools\RentabilityCalculator::mapSettings(null),
      'geojson' => rtrim($baseUrl, '/') . PropertyMapService::GEOJSON_URL . '?v=' . (is_file(PropertyMapService::path()) ? substr(hash_file('sha256', PropertyMapService::path()) ?: '', 0, 12) : '1'),
    ];
    // Opciones de los filtros: tipos de inmueble con su conteo y una persona por id_funcionario, con su nombre actual
    // (el nombre guardado en el inmueble queda viejo al trasladarlo).
    $types = [];
    foreach ($data['rows'] as $row) {
      if ($row['t'] !== '') $types[$row['t']] = ($types[$row['t']] ?? 0) + 1;
    }
    arsort($types);
    $people = is_array($data['people'] ?? null) ? $data['people'] : [];
    ob_start(); ?>
    <section class="w-full px-margin py-6 space-y-6" data-commercial-tool="mapa_barrios" data-commercial-property-map>
      <?php echo CommercialRentabilityView::header('mapa_barrios', $baseUrl, $total, 'Dónde están los inmuebles de la empresa en Cartagena: los públicos en <strong class="text-on-surface">arriendo</strong>, <strong class="text-on-surface">venta</strong> y <strong class="text-on-surface">arriendo o venta</strong>, y los <strong class="text-on-surface">arrendados</strong> según su contrato vigente. En 3D, la altura de cada columna es el número de inmuebles del barrio.'); ?>

      <?php if (!empty($context['error'])): ?>
        <div class="bg-error-container/40 p-10 rounded-2xl border border-error/20 shadow-xs text-center space-y-2" data-property-map-error role="alert">
          <span class="material-symbols-outlined text-[40px] text-error" aria-hidden="true">error</span>
          <p class="text-sm font-semibold text-on-surface">No se pudieron cargar los inmuebles del mapa.</p>
          <p class="text-xs text-secondary">Vuelve a intentarlo en un momento; si sigue, avisa a soporte (el detalle quedó en el registro del servidor).</p>
        </div>
      <?php else: ?>
        <div class="bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs space-y-5" aria-label="Filtros del mapa">
          <div class="flex flex-wrap gap-2" role="group" aria-label="Qué inmuebles se ven">
            <?php foreach (PropertyMapService::CATEGORIES as $key => $category): ?>
              <button type="button" class="inline-flex items-center gap-2 px-3 py-1.5 rounded-full text-xs font-semibold bg-surface-container text-on-surface border border-transparent transition-all cursor-pointer aria-pressed:bg-inverse-surface aria-pressed:text-on-secondary" aria-pressed="true" data-property-map-category="<?php echo $e($key); ?>" data-scm-tip="<?php echo $e($category['label']); ?>" data-scm-tip-detail="Mostrar u ocultar estos inmuebles en el mapa.">
                <span class="w-2.5 h-2.5 rounded-full shrink-0 ring-2 ring-white/90" style="background: <?php echo $e($category['color']); ?>" aria-hidden="true"></span>
                <span><?php echo $e($category['label']); ?></span>
                <span class="px-2 py-0.5 rounded-full bg-surface-container-lowest/80 text-on-surface text-[11px] font-bold" data-property-map-count="<?php echo $e($key); ?>"><?php echo $e(number_format((int) ($data['totals'][$key] ?? 0), 0, ',', '.')); ?></span>
              </button>
            <?php endforeach; ?>
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-x-4 gap-y-4 items-start">
            <label class="block text-xs font-bold text-on-surface">Barrios
              <select multiple class="mt-1.5 <?php echo self::INPUT; ?>" data-property-map-barrios data-placeholder="Todos los barrios: busca uno o varios" aria-label="Barrios"></select>
            </label>
            <label class="block text-xs font-bold text-on-surface">Tipo de inmueble
              <select multiple class="mt-1.5 <?php echo self::INPUT; ?>" data-property-map-types data-placeholder="Todos los tipos" aria-label="Tipo de inmueble">
                <?php foreach ($types as $type => $count): ?><option value="<?php echo $e($type); ?>" data-detail="<?php echo $e(number_format($count, 0, ',', '.') . ($count === 1 ? ' inmueble' : ' inmuebles')); ?>"><?php echo $e($type); ?></option><?php endforeach; ?>
              </select>
            </label>
            <label class="block text-xs font-bold text-on-surface">Localidad
              <select class="mt-1.5 <?php echo self::INPUT; ?>" data-property-map-localidad>
                <option value="">Todas las localidades</option>
              </select>
            </label>
            <label class="block text-xs font-bold text-on-surface">Consultor/a
              <select class="mt-1.5 <?php echo self::INPUT; ?>" data-property-map-owner>
                <option value="">Toda la empresa</option>
                <option value="mine">Solo los míos</option>
                <?php foreach ($people as $person): ?><option value="<?php echo $e('e:' . $person['id']); ?>"><?php echo $e($person['nombre'] . ($person['activo'] ? '' : ' (inactivo)')); ?></option><?php endforeach; ?>
              </select>
            </label>
            <label class="block text-xs font-bold text-on-surface">Presencia
              <select class="mt-1.5 <?php echo self::INPUT; ?>" data-property-map-presence>
                <option value="">Todos los barrios</option>
                <option value="con">Barrios con inmuebles</option>
                <option value="sin">Barrios sin presencia</option>
              </select>
            </label>
            <label class="block text-xs font-bold text-on-surface">Analizar por
              <select class="mt-1.5 <?php echo self::INPUT; ?>" data-property-map-metric data-scm-tip="Analizar por" data-scm-tip-detail="Pinta cada barrio según su clase (regla de Sturges, con su marca de clase) o su estrategia.">
                <option value="">Inmuebles (columnas)</option>
                <option value="cantidad">Cantidad de inmuebles</option>
                <option value="m2">Valor por m² promedio</option>
                <option value="canon">Canon promedio</option>
                <option value="estrategia">Estrategia por barrio</option>
              </select>
            </label>
            <label class="block text-xs font-bold text-on-surface">Población
              <select class="mt-1.5 <?php echo self::INPUT; ?> disabled:opacity-50" data-property-map-population disabled>
                <option value="pub">Arriendo · públicos</option>
                <option value="arr">Arriendo · arrendados</option>
              </select>
            </label>
            <div class="flex items-center gap-2 self-end xl:justify-end">
              <button type="button" class="inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer" data-property-map-pitch aria-pressed="false"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">3d_rotation</span><span data-property-map-pitch-label>Ver en 3D</span></button>
              <button type="button" class="px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary text-xs font-semibold transition-all cursor-pointer border border-outline-variant/30 aria-pressed:bg-inverse-surface aria-pressed:text-on-secondary" data-property-map-rotate aria-pressed="false" aria-label="Girar el mapa" data-scm-tip="Girar" data-scm-tip-detail="Pasa a 3D y da vueltas despacio alrededor de la ciudad. Vuelve a tocarlo para detenerlo."><span class="material-symbols-outlined text-[16px]" aria-hidden="true">autorenew</span></button>
              <button type="button" class="px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary text-xs font-semibold transition-all cursor-pointer border border-outline-variant/30" data-property-map-reset aria-label="Limpiar filtros" data-scm-tip="Limpiar filtros" data-scm-tip-detail="Quita todos los filtros y vuelve a mostrar toda Cartagena en 2D."><span class="material-symbols-outlined text-[16px]" aria-hidden="true">restart_alt</span></button>
            </div>
          </div>
        </div>

        <div class="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_360px] gap-6">
          <div class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs overflow-hidden relative">
            <div class="h-[460px] sm:h-[620px] w-full bg-surface-container-low" data-property-map-canvas role="region" aria-label="Mapa de los barrios de Cartagena"></div>
            <div class="absolute inset-0 flex flex-col items-center justify-center gap-2 bg-surface-container-lowest/85 text-center p-6" data-property-map-loading>
              <span class="material-symbols-outlined text-[36px] text-primary animate-spin" aria-hidden="true">progress_activity</span>
              <p class="text-sm font-semibold text-on-surface">Cargando el mapa de Cartagena…</p>
            </div>
            <div class="absolute bottom-10 left-3 hidden max-w-[320px] px-3 py-2.5 rounded-2xl bg-surface-container-lowest/95 border border-surface-container shadow-lg text-[11px] text-on-surface z-10" data-property-map-legend aria-live="polite"></div>
            <div class="absolute top-3 left-3 right-16 hidden items-center justify-between gap-3 px-4 py-2.5 rounded-2xl bg-inverse-surface text-on-secondary text-xs font-semibold shadow-lg z-10" data-property-map-placing role="status" aria-live="polite">
              <span class="flex items-center gap-2"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">add_location_alt</span><span data-property-map-placing-text></span></span>
              <button type="button" class="px-3 py-1 rounded-lg bg-white/15 hover:bg-white/25 cursor-pointer" data-property-map-place-cancel>Cancelar</button>
            </div>
            <div class="absolute inset-0 hidden flex-col items-center justify-center gap-2 bg-surface-container-lowest/95 text-center p-6" data-property-map-failed role="alert">
              <span class="material-symbols-outlined text-[40px] text-error" aria-hidden="true">map</span>
              <p class="text-sm font-semibold text-on-surface">No se pudo cargar el mapa.</p>
              <p class="text-xs text-secondary max-w-sm">Revisa la conexión a internet y vuelve a abrir la pestaña. El resumen por barrio de la derecha sigue disponible.</p>
            </div>
          </div>
          <aside class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs p-6 space-y-4 xl:max-h-[620px] xl:overflow-y-auto" data-property-map-panel aria-live="polite">
            <p class="text-xs text-secondary">Cargando el resumen por barrio…</p>
          </aside>
        </div>

        <?php if ($unlocated !== [] || (int) $data['fuera'] > 0): ?>
          <div class="bg-surface-container-lowest p-6 rounded-2xl border border-surface-container shadow-xs text-xs text-secondary space-y-3" data-property-map-unlocated>
            <?php if ((int) $data['fuera'] > 0): ?><p><span class="font-semibold text-on-surface"><?php echo $e(number_format((int) $data['fuera'], 0, ',', '.')); ?></span> <?php echo (int) $data['fuera'] === 1 ? 'inmueble queda' : 'inmuebles quedan'; ?> fuera de los barrios de Cartagena (Turbaco, Serena del Mar, Arjona…): salen en el mapa con su punto y una columna por zona.</p><?php endif; ?>
            <?php if ($unlocated !== []): ?>
<?php $catalog = $canLocate && is_array($context['barrios'] ?? null) ? $context['barrios'] : []; ?>
              <p data-property-map-unlocated-text><span class="font-semibold text-on-surface" data-property-map-unlocated-count><?php echo $e(number_format(count($unlocated), 0, ',', '.')); ?></span> sin ubicación (no tienen coordenadas y su barrio no está en el mapa).<?php echo $canLocate ? ($catalog !== [] ? ' Toca <strong class="text-on-surface">Barrio</strong> para elegirlo del catálogo (toma su ruta, coordenadas y código postal) o <strong class="text-on-surface">Ubicar</strong> para marcar el punto exacto en el mapa.' : ' Toca <strong class="text-on-surface">Ubicar</strong> y luego el punto del inmueble en el mapa.') : ''; ?></p>
              <div class="flex flex-wrap gap-2">
                <?php foreach ($unlocated as $row): $mayLocate = $canLocate && (!empty($context['locate_all']) || !empty($row['m'])); ?>
                  <span class="inline-flex items-center rounded-full bg-surface-container text-on-surface text-[11px] font-semibold overflow-hidden" data-property-map-unlocated-item="<?php echo $e($row['c']); ?>">
                    <button type="button" class="px-2.5 py-1 hover:bg-surface-container-high cursor-pointer" data-commercial-property-detail="<?php echo $e($row['c']); ?>" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información del inmueble.">#<?php echo $e($row['c']); ?><span data-property-map-unlocated-name><?php echo $row['b'] !== '' ? ' · ' . $e($row['b']) : ''; ?></span></button>
                    <?php if ($mayLocate && $catalog !== []): ?><button type="button" class="inline-flex items-center gap-1 px-2.5 py-1 bg-secondary-container text-on-surface hover:bg-surface-container-high border-l border-surface-container-high cursor-pointer" data-property-map-assign="<?php echo $e($row['c']); ?>" data-barrio="<?php echo $e($row['b']); ?>" data-scm-tip="Barrio" data-scm-tip-detail="Elige el barrio del catálogo: el inmueble toma su ruta, sus coordenadas y su código postal."><span class="material-symbols-outlined text-[14px]" aria-hidden="true">location_city</span>Barrio</button><?php endif; ?>
                    <?php if ($mayLocate): ?><button type="button" class="inline-flex items-center gap-1 px-2.5 py-1 bg-primary text-white hover:bg-primary/90 cursor-pointer" data-property-map-locate="<?php echo $e($row['c']); ?>" data-scm-tip="Ubicar" data-scm-tip-detail="Toca el punto del inmueble en el mapa para guardar su ubicación."><span class="material-symbols-outlined text-[14px]" aria-hidden="true">add_location_alt</span>Ubicar</button><?php endif; ?>
                  </span>
                <?php endforeach; ?>
              </div>
              <?php if ($catalog !== []): ?>
                <p class="hidden px-3 py-2 rounded-xl bg-primary/10 text-on-surface text-xs font-semibold" data-property-map-assign-status role="status" aria-live="polite"></p>
                <div class="hidden rounded-2xl border border-surface-container bg-surface-container-low p-4 space-y-3 max-w-2xl" data-property-map-assign-panel role="dialog" aria-label="Barrio del inmueble">
                  <div class="flex items-start gap-3">
                    <span class="scm-head-icon w-9 h-9 rounded-xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">location_city</span></span>
                    <div class="min-w-0">
                      <p class="text-sm font-bold text-on-surface">Barrio del inmueble <span data-property-map-assign-code></span></p>
                      <p class="text-[11px] text-secondary">Del catálogo de barrios (Configuración › Ubicaciones). Se guardan en el inmueble y en la web su barrio, ciudad, ruta, latitud, longitud y código postal; la ubicación queda en el centro del barrio y la novedad en su historial.</p>
                    </div>
                  </div>
                  <label class="block space-y-1"><span class="text-[11px] font-bold text-on-surface">Barrio</span>
                    <select class="w-full rounded-xl bg-surface-container-lowest border border-outline-variant/40 px-3 py-2 text-xs text-on-surface" data-property-map-assign-select>
                      <option value="">Elige el barrio…</option>
                      <?php foreach ($catalog as $item): ?>
                        <option value="<?php echo (int) $item['id']; ?>" data-name="<?php echo $e($item['barrio']); ?>" data-ciudad="<?php echo $e($item['ciudad']); ?>" data-ruta="<?php echo $e($item['ruta']); ?>" data-postal="<?php echo $e($item['postal']); ?>" data-ubicado="<?php echo $item['ubicado'] ? '1' : '0'; ?>"><?php echo $e($item['barrio']); ?><?php echo $item['ciudad'] !== '' ? ' · ' . $e($item['ciudad']) : ''; ?></option>
                      <?php endforeach; ?>
                    </select>
                  </label>
                  <p class="text-[11px] text-secondary" data-property-map-assign-meta></p>
                  <div class="flex flex-wrap gap-2 justify-end">
                    <button type="button" class="px-4 py-2 rounded-xl bg-surface-container-lowest border border-outline-variant/40 text-xs font-semibold text-on-surface hover:bg-surface-container cursor-pointer" data-property-map-assign-cancel>Cancelar</button>
                    <button type="button" class="inline-flex items-center gap-1 px-4 py-2 rounded-xl bg-primary text-white text-xs font-semibold hover:bg-primary/90 cursor-pointer disabled:opacity-50" data-property-map-assign-save><span class="material-symbols-outlined text-[16px]" aria-hidden="true">save</span>Guardar barrio</button>
                  </div>
                </div>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        <?php endif; ?>
        <p class="text-[11px] text-secondary px-1">Barrios, centros poblados y desarrollos urbanísticos 2025: MIDAS, Alcaldía de Cartagena (Secretaría de Planeación). Viviendas, hogares y personas: DANE, Censo 2018, como la infografía por barrio de MIDAS. Mapa base: OpenFreeMap © OpenStreetMap.</p>
        <script type="application/json" data-property-map-data><?php echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?></script>
      <?php endif; ?>
    </section>
    <?php return (string) ob_get_clean();
  }
}
