<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Routes\RouteCatalog;
use SCM\Commercial\Tools\DemandMap;
use SCM\Commercial\Tools\PropertyMapService;
use SCM\Commercial\Tools\ZoneEquivalences;
use SCM\Core\Auth;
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

  /** @param array<string,mixed> $input Filtros del mapa de demanda en la dirección. @return array<string,mixed> */
  public static function context(CommercialAccessPolicy $policy, Database $db, ?\SCM\Core\Settings $settings = null, array $input = []): array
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
    return ['data' => $data, 'error' => $failed, 'stats' => \SCM\Commercial\Tools\RentabilityCalculator::mapSettings($settings), 'can_locate' => $canLocate, 'locate_all' => $policy->canSeeAll('inmuebles'), 'barrios' => $catalog,
      'rutas' => $settings !== null && RouteCatalog::enabled($policy, $settings, Auth::employeeId()) ? self::routes($db, $input) + ['editar' => $policy->canAct(RouteCatalog::ACTION)] : null,
      'demanda' => $settings !== null && DemandMap::enabled($policy, $settings, Auth::employeeId()) ? self::demand($policy, $input) : null];
  }

  /** Las rutas para el mapa; ?analizar=rutas lo abre pintado así. @param array<string,mixed> $input @return array<string,mixed> */
  private static function routes(Database $db, array $input): array
  {
    try {
      return (new RouteCatalog($db))->forMap() + ['abrir' => (string) ($input['analizar'] ?? '') === 'rutas'];
    } catch (\Throwable $error) {
      error_log('[rutas] ' . $error->getMessage());
      return ['rutas' => [], 'poligonos' => [], 'zonas' => [], 'avisos' => [], 'sin_ruta' => 0, 'abrir' => false];
    }
  }

  /**
   * Lo que necesita el modo Demanda. El enlace de Gestión Financiera trae line, year, month, month_to y geoRange: si vienen,
   * el mapa abre en ese modo y en ese corte (el componente revisa cada uno).
   * @param array<string,mixed> $input @return array<string,mixed>
   */
  private static function demand(CommercialAccessPolicy $policy, array $input): array
  {
    $filters = [];
    foreach (['line', 'year', 'month', 'month_to', 'geoRange'] as $key) if (is_scalar($input[$key] ?? null)) $filters[$key] = mb_substr((string) $input[$key], 0, 12);
    $year = (int) date('Y');
    return ['filtros' => $filters === [] ? new \stdClass() : $filters, 'anios' => range($year, max(DemandMap::FIRST_YEAR, $year - 4)), 'homologar' => $policy->canAct(ZoneEquivalences::ACTION), 'decisiones' => ZoneEquivalences::DECISIONS, 'fuentes' => ZoneEquivalences::SOURCES,
      'abrir' => (string) ($input['analizar'] ?? '') === 'demanda' || isset($filters['geoRange']), 'equipo' => $policy->canSeeAll('abiertos')];
  }

  private static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  private static function guideButton(): string
  {
    return '<button type="button" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface border border-outline-variant/40 text-xs font-semibold transition-all cursor-pointer" data-property-map-guide-open data-scm-tip="Guía del mapa" data-scm-tip-detail="Cómo leer los colores, usar los filtros, las marcas de clase y la estrategia por barrio.">'
      . '<span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">menu_book</span>Guía</button>';
  }

  /**
   * Guía del Mapa de cobertura: popup con una pestaña por tema (lo básico, filtros, el panel, marcas de clase, estrategia
   * y los inmuebles sin ubicación). Los valores de la muestra y de la estrategia salen de Configuración.
   * @param array<string,mixed> $stats
   */
  private static function guide(array $stats, bool $canLocate, bool $demand = false, ?array $routes = null): string
  {
    $e = static fn($value): string => self::e($value);
    $percent = static fn($value): string => str_replace('.', ',', (string) (0 + (float) $value)) . ' %';
    $dot = static fn(string $color): string => '<span class="inline-block w-2.5 h-2.5 rounded-full align-middle mr-1" style="background:' . $color . '" aria-hidden="true"></span>';
    $swatch = static fn(string $color): string => '<span class="inline-block w-3 h-3 rounded align-middle mr-1" style="background:' . $color . '" aria-hidden="true"></span>';
    $item = static fn(string $title, string $body): string => '<li class="p-3 rounded-xl bg-surface-container-low border border-surface-container space-y-1"><p class="text-xs font-bold text-on-surface">' . $title . '</p><p class="text-xs text-secondary leading-relaxed">' . $body . '</p></li>';
    $categories = PropertyMapService::CATEGORIES;
    $tabs = [
      'basico' => ['Lo básico', 'map', [
        $item('Los puntos son los inmuebles', $dot($categories['arriendo']['color']) . 'arriendo públicos, ' . $dot($categories['arrendado']['color']) . 'arrendados (con contrato vigente), ' . $dot($categories['venta']['color']) . 'venta y ' . $dot($categories['arriendo_venta']['color']) . 'arriendo o venta. Las píldoras de arriba prenden o apagan cada grupo y dicen cuántos hay. Un punto más claro es aproximado: el inmueble no tiene coordenadas y va en el centro de su barrio.'),
        $item('El color de los barrios', $swatch('#52B788') . 'verde: tiene inmuebles (más oscuro, más inmuebles). ' . $swatch('#EBA28F') . 'rojo: sin presencia con los filtros elegidos. Los barrios fuera de los filtros casi no se ven. La leyenda del mapa (abajo a la izquierda) lo recuerda.'),
        $item('Pasar el mouse y tocar', 'Al pasar por un barrio ves cuántos inmuebles tiene de cada grupo. Al tocarlo se abre su detalle a la derecha. Si tocas un barrio que no está entre los elegidos, se quitan los filtros de Barrios, Localidad y Presencia y se abre ese barrio. Al tocar un punto ves el inmueble y su botón <strong>Ver ficha</strong>.'),
        $item('Botones del mapa', '<strong>Ver en 3D</strong> levanta una columna por barrio: su altura es el número de inmuebles y cada color, un grupo. <strong>Girar</strong> rota el mapa en 3D. <strong>Limpiar</strong> quita todos los filtros y vuelve a la vista de entrada. Con la rueda del mouse acercas, y con + y − de la esquina también.'),
      ]],
      'filtros' => ['Filtros', 'filter_alt', [
        $item('Barrios y Tipo de inmueble', 'Escribe y elige uno o varios (salen como burbujas). Con un solo barrio se abre su detalle; con varios, el mapa se acerca a ellos.'),
        $item('Localidad', 'Deja solo los barrios de una localidad (o los corregimientos y lo que queda fuera de Cartagena).'),
        $item('Consultor/a', 'Los inmuebles de una persona, por su número de funcionario (aunque el inmueble tenga guardado un nombre viejo). Los que ya no trabajan dicen «(inactivo)».'),
        $item('Presencia', '<strong>Con presencia</strong> deja solo los barrios con inmuebles; <strong>Barrios sin presencia</strong> muestra en rojo dónde no hay ninguno y los lista por localidad, para saber dónde captar.'),
        $item('Analizar por y Población', 'Cambia el color de los barrios por su clase (cantidad, valor por m² o canon promedio) o por su estrategia. Población elige si se miran los <strong>arriendo públicos</strong> o los <strong>arrendados</strong>. Ver las pestañas Marcas de clase y Estrategia.'),
      ]],
      'panel' => ['El panel', 'view_sidebar', [
        $item('Resumen', 'Lo de todos los inmuebles con los filtros: cuántos barrios no tienen presencia, <strong>Precio por m² y canon</strong> (toca cada grupo para abrirlo: promedio, mediana, desviación y coeficiente; los atípicos se dejan fuera), cuántos hay por tipo de inmueble y por destinación (toca cada uno para ver su valor por m² y su canon) y los barrios con más inmuebles.'),
        $item('Qué tan cierta es la cifra', 'La <strong>desviación</strong> dice cuánto se alejan los valores del promedio y el <strong>coeficiente de variación</strong> es esa desviación frente al promedio. Hasta 15 %: <strong>Precisa</strong> (los valores se parecen y el promedio es confiable); hasta 30 %: <strong>Aceptable</strong>; más de 30 %: <strong>Dispersa</strong> (valores muy distintos: el promedio dice poco). Con un solo inmueble no se calculan.'),
        $item('Detalle del barrio', 'Cuántos hay de cada grupo, cuántos de nuestros inmuebles en arriendo están arrendados (arriendo o venta cuenta como disponible; no es la ocupación del barrio) y la <strong>Estadística del barrio</strong>: viviendas del censo DANE 2018, la muestra mínima y dos tarjetas, <strong>Arriendo · públicos</strong> y <strong>Arriendo · arrendados</strong>, con su cantidad, valor por m² y canon promedio, y en qué clase cae cada dato. Abajo, los inmuebles de cada grupo en acordeones: tócalos para abrir la lista y su ficha.'),
        $item('Representativo o «Faltan N»', 'Un barrio es representativo cuando tiene al menos su muestra mínima de inmuebles. Si no, dice cuántos le faltan: sus promedios sirven como indicio, no como conclusión.'),
      ]],
      'clases' => ['Marcas de clase', 'bar_chart', [
        $item('Para qué sirven', 'Agrupan los barrios en clases (de menor a mayor) para comparar: dónde hay más inmuebles, dónde el m² o el canon es más alto. Elige en <strong>Analizar por</strong> la medida y en <strong>Población</strong> públicos o arrendados.'),
        $item('Muestra mínima', 'Solo entran los barrios con suficientes inmuebles frente a sus viviendas (DANE 2018), con ' . $e($stats['confianza'] ?? 90) . ' % de confianza y ' . $e($percent($stats['error'] ?? 20)) . ' de error. Por ejemplo, Pie de la Popa (2.085 viviendas) pide 17 al 90 % y 20 %. Los que no la alcanzan salen en gris.'),
        $item('Regla de Sturges', 'El número de clases es k = 1 + 3,322 · log₁₀ n (n = barrios que entran). El rango se parte en clases del mismo ancho y la <strong>marca de clase</strong> es el punto medio de cada una: el valor que representa a sus barrios.'),
        $item('Dónde se ve', 'En el mapa cada barrio toma el color de su clase (más oscuro, más alto) y la leyenda dice el rango y la marca. En el panel sale la tabla de frecuencias (f, %, acumulada) y los barrios de cada clase.'),
      ]],
      'estrategia' => ['Estrategia', 'flag', [
        $item($swatch('#D9674E') . 'Revisar precios', 'El valor por m² publicado está una clase o más por encima del que pagan los arrendados: ajustar precios.'),
        $item($swatch('#2E8B6A') . 'Captar más', 'Está arrendado el ' . $e($percent($stats['ocupacion_alta'] ?? 60)) . ' o más de lo nuestro en arriendo: se arrienda mucho y hay poca oferta.'),
        $item($swatch('#C9A227') . 'Impulsar promoción', 'Está arrendado menos del ' . $e($percent($stats['ocupacion_baja'] ?? 30)) . ' y hay oferta publicada: reforzar la promoción.'),
        $item($swatch('#7D88A6') . 'Sostener', 'Oferta y salida en equilibrio.'),
        $item($swatch('#9B7FD1') . 'Explorar', 'No hay inmuebles en arriendo: zona por abrir.'),
        $item('Cómo leerla', 'Elige <strong>Analizar por › Estrategia por barrio</strong>. Los barrios marcados con «·» aún no alcanzan su muestra: tómalos como indicio. Sigue los filtros: con solo Venta dice que el diagnóstico está pendiente, porque todavía no hay ventas cerradas suficientes. La confianza, el error y los porcentajes de arrendados se cambian en Configuración › Herramientas › Inteligencia inmobiliaria.'),
      ]],
      'demanda' => ['Demanda', 'person_search', [
        $item('Qué muestra', 'Elige <strong>Analizar por › Demanda</strong>. Pinta en qué barrios buscan los clientes: cada búsqueda cuenta una vez, aunque tenga varias tareas o haya preguntado por varios anuncios. En 3D, la altura es el número de búsquedas.'),
        $item('De dónde sale el barrio', 'Primero lo que dijo el cliente; si no lo dijo, el barrio que nombra el texto de la tarea; si tampoco, el del anuncio por el que preguntó. Los dos últimos son pistas: falta confirmarlos con el cliente.'),
        $item('Los rangos', 'Cada barrio se pinta según su parte de las búsquedas con una sola zona. Los que aceptan varios barrios van aparte y no se suman.'),
        $item('Sin coincidencia', 'Son zonas que no se pueden dibujar: otro municipio, una zona muy amplia o un nombre que no está en el mapa. Cuentan en el total. Con el permiso, <strong>Decir dónde queda</strong> las ubica para todos, con su motivo; en <strong>Zonas revisadas</strong> se puede revertir.'),
        $item('Inmuebles de hoy', 'La ficha del barrio dice cuántos inmuebles publicados hay hoy. No se restan de las búsquedas: son fechas distintas.'),
      ]],
      'rutas' => ['Rutas', 'route', [
        $item('Qué muestra', 'Elige <strong>Analizar por › Rutas de avisos</strong>. Cada barrio toma el color de su ruta, con su número. En gris, los que no tienen ruta. Con el filtro <strong>Ruta</strong> ves solo una.'),
        $item('Cómo va cada ruta', 'La tabla de abajo compara las rutas por sus <strong>avisos</strong> (al día, por vencer, vencidos y sin colocar), <strong>precios</strong>, <strong>inmuebles</strong> por negocio, tipo o destinación' . ($demand ? ' y <strong>demanda</strong>' : '') . '. Sigue los filtros de arriba. Toca el título de una columna para ordenar.'),
        $item('Pintar el mapa por', 'Está junto al mapa. Elige una cifra y el mapa toma su color: más oscuro, más alto. La leyenda dice cuánto es cada color. En gris van las rutas con menos de 5 inmuebles, muy pocos para un promedio.'),
        $item('Una sola ruta', 'Tócala en la lista, en la tabla o en el filtro <strong>Ruta</strong>. El panel dice sus cifras y qué avisos hay que atender, primero los más vencidos.'),
        $item('Barrios que no se dibujan', 'El mapa oficial no tiene algunos, como Turbaco. En el editor salen con un punto y en la lista.'),
        $item('Editar rutas', !empty($routes['editar']) ? 'Elige una ruta y toca los barrios que van en ella. Nada cambia hasta que revisas qué inmuebles y avisos se mueven, escribes el motivo y guardas. En <strong>Historial</strong> se puede deshacer.' : 'Las cambia quien tiene el permiso, con su motivo.'),
        $item('Inmuebles que van por otra ruta', 'La ruta del barrio y la del inmueble son dos datos. Al cambiar la del barrio pasan los que la seguían; los que van por otra se quedan, salvo que lo pidas.'),
      ]],
      'ubicacion' => ['Sin ubicación', 'add_location_alt', [
        $item('Por qué salen abajo', 'Son inmuebles sin coordenadas cuyo barrio no coincide con ninguno de los barrios oficiales del mapa (otro municipio, una zona general o un sector con otro nombre). No salen en el mapa ni cuentan en ningún barrio.'),
        $item('Barrio', 'Elige el barrio del catálogo (ya viene elegido el que tiene el inmueble). Se guardan su barrio, ciudad, ruta, latitud, longitud y código postal, en el inmueble y en la web; queda en el centro del barrio.'),
        $item('Ubicar', 'Para el punto exacto: toca <strong>Ubicar</strong>, acerca el mapa y toca donde está el inmueble; luego <strong>Guardar aquí</strong> (u <strong>Otro punto</strong>).'),
        $item('Quién puede', ($canLocate ? 'Tú puedes hacerlo. ' : '') . 'Hace falta «Actualizar inmueble»; quien no ve todo el equipo, solo con sus inmuebles. Cada cambio queda en el historial del inmueble.'),
      ]],
    ];
    $nav = ''; $panes = ''; $first = true;
    if (!$demand) unset($tabs['demanda']);
    if ($routes === null) unset($tabs['rutas']);
    foreach ($tabs as $key => [$label, $icon, $items]) {
      $nav .= '<button type="button" role="tab" aria-selected="' . ($first ? 'true' : 'false') . '" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold cursor-pointer transition-colors ' . ($first ? 'bg-inverse-surface text-on-secondary' : 'bg-surface-container text-on-surface hover:bg-surface-container-high') . '" data-property-map-guide-tab="' . $key . '"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">' . $icon . '</span>' . $e($label) . '</button>';
      $panes .= '<ul class="space-y-2"' . ($first ? '' : ' hidden') . ' data-property-map-guide-pane="' . $key . '">' . implode('', $items) . '</ul>';
      $first = false;
    }
    return '<div class="fixed inset-0 z-[70] hidden items-center justify-center p-3 sm:p-6 bg-inverse-surface/55 backdrop-blur-sm" data-property-map-guide role="dialog" aria-modal="true" aria-labelledby="property-map-guide-title">'
      . '<div class="bg-surface-container-lowest w-full max-w-2xl max-h-[90vh] rounded-3xl shadow-2xl border border-surface-container flex flex-col overflow-hidden" role="document">'
      . '<header class="px-6 pt-5 pb-4 flex items-start justify-between gap-4 border-b border-surface-container"><div class="flex items-start gap-3"><span class="w-11 h-11 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[22px]" aria-hidden="true">menu_book</span></span>'
      . '<div><span class="block text-[11px] uppercase tracking-wider font-semibold text-secondary">Inteligencia inmobiliaria</span><h2 class="text-lg font-bold text-on-surface leading-tight" id="property-map-guide-title">Guía del Mapa de cobertura</h2><p class="text-xs text-secondary mt-0.5">Cómo leer el mapa y usarlo para decidir dónde captar, promocionar o ajustar precios.</p></div></div>'
      . '<button type="button" class="w-9 h-9 rounded-full bg-surface-container hover:bg-surface-container-high text-secondary hover:text-on-surface flex items-center justify-center shrink-0 transition-colors cursor-pointer" data-property-map-guide-close aria-label="Cerrar guía"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span></button></header>'
      . '<nav class="px-6 pt-3 flex flex-wrap gap-2" role="tablist" aria-label="Temas de la guía">' . $nav . '</nav>'
      . '<div class="flex-1 min-h-0 overflow-y-auto px-6 py-4">' . $panes . '</div>'
      . '<footer class="px-6 py-3 border-t border-surface-container flex justify-end"><button type="button" class="px-4 py-2 rounded-xl bg-primary text-white text-xs font-semibold hover:bg-primary/90 cursor-pointer" data-property-map-guide-close>Entendido</button></footer>'
      . '</div></div>';
  }

  /** @param array<string,mixed> $context */
  public static function render(array $context, string $baseUrl): string
  {
    $data = is_array($context['data'] ?? null) ? $context['data'] : ['rows' => [], 'totals' => [], 'sin_ubicacion' => 0, 'fuera' => 0, 'people' => []];
    $e = static fn($value): string => self::e($value);
    $total = count($data['rows']);
    $canLocate = !empty($context['can_locate']);
    $unlocated = array_values(array_filter($data['rows'], static fn(array $row): bool => $row['y'] === null && $row['n'] === ''));
    $demand = is_array($context['demanda'] ?? null) ? $context['demanda'] : null;
    $routes = is_array($context['rutas'] ?? null) && $context['rutas']['rutas'] !== [] ? $context['rutas'] : null;
    $payload = [
      'demanda' => $demand,
      'rutas' => $routes === null ? null : ['poligonos' => (object) $routes['poligonos'], 'zonas' => (object) $routes['zonas'], 'avisos' => (object) ($routes['avisos'] ?? [])] + $routes,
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
    $destinations = array_values(array_unique(array_filter(array_column($data['rows'], 'd'), static fn($value): bool => $value !== '')));
    natcasesort($destinations);
    $people = is_array($data['people'] ?? null) ? $data['people'] : [];
    ob_start(); ?>
    <section class="w-full px-margin py-6 space-y-6" data-commercial-tool="mapa_barrios" data-commercial-property-map>
      <?php echo CommercialRentabilityView::header('mapa_barrios', $baseUrl, $total, 'Dónde están los inmuebles de la empresa en Cartagena: los públicos en <strong class="text-on-surface">arriendo</strong>, <strong class="text-on-surface">venta</strong> y <strong class="text-on-surface">arriendo o venta</strong>, y los <strong class="text-on-surface">arrendados</strong> según su contrato vigente. En 3D, la altura de cada columna es el número de inmuebles del barrio.', '', '', self::guideButton()); ?>
      <?php echo self::guide(is_array($context['stats'] ?? null) ? $context['stats'] : \SCM\Commercial\Tools\RentabilityCalculator::mapSettings(null), $canLocate, is_array($context['demanda'] ?? null), $routes); ?>

      <?php if (!empty($context['error'])): ?>
        <div class="bg-error-container/40 p-10 rounded-2xl border border-error/20 shadow-xs text-center space-y-2" data-property-map-error role="alert">
          <span class="material-symbols-outlined text-[40px] text-error" aria-hidden="true">error</span>
          <p class="text-sm font-semibold text-on-surface">No se pudieron cargar los inmuebles del mapa.</p>
          <p class="text-xs text-secondary">Vuelve a intentarlo en un momento; si sigue, avisa a soporte (el detalle quedó en el registro del servidor).</p>
        </div>
      <?php else: ?>
        <div class="bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs space-y-5" aria-label="Filtros del mapa">
          <p class="text-xs text-on-surface rounded-xl bg-surface-container-low p-3" data-property-map-demand-note hidden>Estás viendo dónde buscan los clientes, no los inmuebles. Para volver a ellos, elige otra opción en <strong>Analizar por</strong>.</p>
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
            <?php if ($routes !== null): ?>
            <label class="block text-xs font-bold text-on-surface">Ruta
              <select class="mt-1.5 <?php echo self::INPUT; ?>" data-property-map-route>
                <option value="">Todas las rutas</option>
                <?php foreach ($routes['rutas'] as $route): ?><option value="<?php echo (int) $route['id']; ?>"><?php echo $e(RouteCatalog::label($route['nombre'])); ?></option><?php endforeach; ?>
                <option value="sin">Barrios sin ruta</option>
              </select>
            </label>
            <label class="block text-xs font-bold text-on-surface">Destinación
              <select class="mt-1.5 <?php echo self::INPUT; ?>" data-property-map-destination>
                <option value="">Todas las destinaciones</option>
                <?php foreach ($destinations as $destination): ?><option value="<?php echo $e($destination); ?>"><?php echo $e($destination); ?></option><?php endforeach; ?>
              </select>
            </label>
            <?php endif; ?>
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
                <?php if ($routes !== null): ?><option value="rutas"<?php echo $routes['abrir'] ? ' selected' : ''; ?>>Rutas de avisos</option><?php endif; ?>
                <?php if ($demand !== null): ?><option value="demanda"<?php echo $demand['abrir'] ? ' selected' : ''; ?>>Demanda · búsquedas únicas</option><?php endif; ?>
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

        <?php if ($demand !== null): ?>
          <div class="space-y-4" data-property-map-demand hidden>
            <div class="flex flex-wrap items-start justify-between gap-3">
              <p class="text-xs text-secondary max-w-3xl"><strong class="text-on-surface">Dónde buscan los clientes.</strong> Cada búsqueda cuenta una vez, aunque tenga varias tareas o anuncios. <?php echo $demand['equipo'] ? 'Son las de toda la empresa' : 'Son solo las de tus tareas'; ?>, con la misma cuenta de Reportes y Gestión Financiera.</p>
              <?php if ($demand['homologar']): ?><button type="button" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface border border-outline-variant/40 text-xs font-semibold cursor-pointer" data-demand-map-history><span class="material-symbols-outlined text-[16px]" aria-hidden="true">history</span>Zonas revisadas</button><?php endif; ?>
            </div>
            <div data-demand-map-stage></div>
          </div>
        <?php endif; ?>
        <?php if ($routes !== null && !empty($routes['editar'])): ?>
          <div class="space-y-4" data-property-map-routes-editor hidden></div>
        <?php endif; ?>
        <div class="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_360px] gap-6" data-property-map-cover>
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

        <?php if ($routes !== null): ?><div data-property-map-routes-compare hidden></div><?php endif; ?>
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
