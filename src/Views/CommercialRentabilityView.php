<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Tools\RentabilityCalculator;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Herramientas › Inteligencia inmobiliaria (?tab=calculadora_rentabilidad): rango de rentabilidad (desde, hasta) y
 * gestión; lista los inmuebles públicos que lo cumplen y, aparte, los que no tienen avalúo catastral. El popup del Inicio
 * (`popup`) muestra los sin avalúo de la persona o, con «rentabilidad_equipo», de todo el equipo por consultor/a.
 * Cálculo en RentabilityCalculator; estilo de Inmuebles (CommercialDashboardView::renderPropertiesPage).
 */
final class CommercialRentabilityView
{
  private const INPUT = 'w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-on-surface text-xs focus:bg-surface-container-lowest focus:border-primary focus:ring-1 focus:ring-primary transition-all';
  private const GESTION_TONE = ['arriendo' => 'bg-primary/10 text-primary', 'venta' => 'bg-secondary-container text-on-surface', 'arriendo_venta' => 'bg-surface-container text-on-surface'];

  /**
   * @param array<string,mixed> $input
   * @return array<string,mixed>
   */
  public static function context(CommercialAccessPolicy $policy, Database $db, ?Settings $settings, array $input): array
  {
    $filters = [
      'desde' => is_scalar($input['renta_desde'] ?? null) ? trim((string) $input['renta_desde']) : '',
      'hasta' => is_scalar($input['renta_hasta'] ?? null) ? trim((string) $input['renta_hasta']) : '',
      'gestion' => is_scalar($input['gestion'] ?? null) ? trim((string) $input['gestion']) : '',
    ];
    $service = new RentabilityCalculator($db, $settings);
    $failed = false;
    try {
      // Sin rango ni gestión no se lista nada: la tabla sale al filtrar.
      $listing = self::isFiltered($filters) ? $service->listing($filters) : ['rows' => [], 'total' => 0, 'limited' => false, 'sin_calculo' => 0, 'config' => RentabilityCalculator::settingsFrom($settings)];
      $missing = $service->missingAppraisal(RentabilityCalculator::scopeFor($policy));
    } catch (\Throwable $error) {
      // Sin datos por un error no es lo mismo que "no hay": la vista lo dice en vez de mostrar listas vacías.
      error_log('[commercial-rentabilidad] ' . $error->getMessage());
      $failed = true;
      $listing = ['rows' => [], 'total' => 0, 'limited' => false, 'sin_calculo' => 0, 'config' => RentabilityCalculator::settingsFrom($settings)];
      $missing = ['rows' => [], 'total' => 0, 'people' => [], 'team' => false];
    }
    return ['filters' => $filters, 'listing' => $listing, 'missing' => $missing, 'error' => $failed, 'can_update' => $policy->canAct('inmueble_actualizar')];
  }

  /** ¿Escribió un rango o eligió la gestión? Sin eso, Oportunidades de renta no lista nada. @param array<string,string> $filters */
  public static function isFiltered(array $filters): bool
  {
    return ($filters['desde'] ?? '') !== '' || ($filters['hasta'] ?? '') !== '' || ($filters['gestion'] ?? '') !== '';
  }

  /** Pestañas de Inteligencia inmobiliaria => [título, ícono, descripción]. */
  public const SECTIONS = [
    'calculadora_rentabilidad' => ['Oportunidades de renta', 'percent', 'Cuánto rinde cada inmueble público frente a su avalúo catastral', 'Rentabilidad frente al avalúo', 'Busca los inmuebles públicos por rango de renta (arriendo) o de diferencia del precio frente al avalúo (venta), de mayor a menor.', 'Buscar oportunidades'],
    'mapa_barrios' => ['Mapa de cobertura', 'view_in_ar', 'Dónde están los inmuebles públicos y arrendados, barrio por barrio, en 3D', 'Presencia por barrio', 'Mira en el mapa de Cartagena dónde están los inmuebles en arriendo, venta y arrendados, y en qué barrios no hay presencia.', 'Ver el mapa'],
  ];

  /** Pestañas de Inteligencia inmobiliaria que ve el cargo. @return list<string> */
  public static function sections(?CommercialAccessPolicy $policy): array
  {
    return array_values(array_filter(array_keys(self::SECTIONS), static fn(string $key): bool => !$policy instanceof CommercialAccessPolicy || $policy->canSubview('herramientas', $key)));
  }

  /**
   * Página de entrada de Inteligencia inmobiliaria (?tab=inteligencia_inmobiliaria), con el diseño de Añadir aviso: una
   * tarjeta por herramienta que el cargo puede abrir (Oportunidades de renta y Mapa de cobertura).
   * @param list<string> $sections
   */
  public static function hub(array $sections, string $baseUrl): string
  {
    $cards = '';
    foreach ($sections as $key) {
      if (!isset(self::SECTIONS[$key])) continue;
      [$label, $icon, , $tag, $text, $action] = self::SECTIONS[$key];
      $cards .= '<a class="csg-choice" href="' . self::e(rtrim($baseUrl, '/') . '/index.php?tab=' . $key) . '" data-commercial-tab="herramientas" data-intelligence-open="' . self::e($key) . '">'
        . '<span class="csg-choice-icon material-symbols-outlined" aria-hidden="true">' . self::e($icon) . '</span>'
        . '<span class="csg-choice-tag">' . self::e($tag) . '</span><strong>' . self::e($label) . '</strong><span>' . self::e($text) . '</span>'
        . '<span class="csg-choice-action">' . self::e($action) . ' <span class="material-symbols-outlined" aria-hidden="true">arrow_forward</span></span></a>';
    }
    return '<section class="csg" data-commercial-tool="inteligencia_inmobiliaria" data-intelligence-hub>'
      . '<div class="csg-heading"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">insights</span></span><div><span class="csg-eyebrow">Herramientas</span><h1>Inteligencia inmobiliaria</h1><p>Análisis del inventario de la empresa: cuánto rinde cada inmueble y dónde están, barrio por barrio. Elige qué quieres ver.</p></div></div>'
      . ($cards !== '' ? '<div class="csg-choices">' . $cards . '</div>' : '<p>Tu cargo no tiene ninguna herramienta de Inteligencia inmobiliaria.</p>')
      . '</section>';
  }

  /** Botón para volver a la página de entrada de Inteligencia inmobiliaria desde una de sus herramientas. */
  public static function backButton(string $baseUrl): string
  {
    return '<a href="' . self::e(rtrim($baseUrl, '/') . '/index.php?tab=inteligencia_inmobiliaria') . '" data-commercial-tab="herramientas" data-intelligence-back class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface border border-outline-variant/40 text-xs font-semibold transition-all"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">arrow_back</span>Volver a Inteligencia inmobiliaria</a>';
  }

  /**
   * Encabezado de cada herramienta de Inteligencia inmobiliaria: el botón Volver (a la página de entrada) y la tarjeta
   * con su ícono, título, conteo, descripción, lo que traiga ($extra) y, a la derecha, $aside.
   */
  public static function header(string $active, string $baseUrl, ?int $count, string $description, string $extra = '', string $countAttr = '', string $aside = ''): string
  {
    [$label, $icon] = self::SECTIONS[$active] ?? ['', 'insights'];
    return '<div>' . self::backButton($baseUrl) . '</div>'
      . '<div class="bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-sm" data-intelligence-header data-intelligence-section="' . self::e($active) . '">'
      . '<div class="flex items-start justify-between gap-4 flex-wrap"><div class="flex items-start gap-4 min-w-0 flex-1"><div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">' . self::e($icon) . '</span></div>'
      . '<div class="min-w-0"><p class="text-[11px] font-semibold uppercase tracking-wider text-secondary">Inteligencia inmobiliaria</p><div class="flex items-center gap-2.5 flex-wrap"><h1 class="text-xl font-bold text-on-surface">' . self::e($label) . '</h1>' . ($count === null ? '' : '<span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface"' . ($countAttr !== '' ? ' ' . $countAttr : '') . '>' . self::e(number_format($count, 0, ',', '.') . ($count === 1 ? ' inmueble' : ' inmuebles')) . '</span>') . '</div>'
      . '<p class="text-sm text-secondary mt-1">' . $description . '</p></div></div>' . ($aside !== '' ? '<div class="shrink-0">' . $aside . '</div>' : '') . '</div>'
      . $extra . '</div>';
  }

  private static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  /** Código del inmueble que abre su ficha en el panel (el mismo popup de Inmuebles). */
  private static function propertyButton(string $code): string
  {
    return '<button type="button" class="font-bold text-primary hover:underline cursor-pointer" data-commercial-property-detail="' . self::e($code) . '" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información y las fotos del inmueble.">#' . self::e($code) . '</button>';
  }

  /**
   * Última actualización del inmueble, cuándo cambió el precio y el avalúo catastral (desde que el panel lo registra) y
   * la fecha del avalúo que escribió el consultor/a.
   * @param array<string,mixed> $row
   */
  private static function updatedCell(array $row, bool $appraisal = true): string
  {
    $day = static fn(mixed $time): string => (int) $time > 0 ? date('d/m/Y', (int) $time) : '';
    $line = static fn(string $label, string $date, string $attr): string => '<span class="block text-[11px] text-secondary whitespace-nowrap" ' . $attr . '>' . self::e($label) . ': <span class="text-on-surface">' . self::e($date !== '' ? $date : 'sin registro') . '</span></span>';
    $updated = $day($row['actualizado'] ?? 0);
    $html = '<span class="block font-semibold text-on-surface whitespace-nowrap">' . ($updated !== '' ? self::e($updated) : '—') . '</span>';
    $html .= $line('Cambio de precio', $day($row['cambio_precio'] ?? 0), 'data-rentability-price-changed');
    if ($appraisal) {
      $html .= $line('Cambio de avalúo', $day($row['cambio_avaluo'] ?? 0), 'data-rentability-appraisal-changed');
      $document = $day($row['fecha_avaluo'] ?? 0);
      if ($document !== '') $html .= '<span class="block text-[11px] text-secondary whitespace-nowrap">Fecha del avalúo: ' . self::e($document) . '</span>';
    }
    return $html;
  }

  /** @param array<string,mixed> $context */
  public static function render(array $context, string $baseUrl): string
  {
    $filters = is_array($context['filters'] ?? null) ? $context['filters'] : ['desde' => '', 'hasta' => '', 'gestion' => ''];
    $listing = is_array($context['listing'] ?? null) ? $context['listing'] : ['rows' => [], 'total' => 0, 'limited' => false, 'sin_calculo' => 0, 'config' => RentabilityCalculator::DEFAULTS];
    $missing = is_array($context['missing'] ?? null) ? $context['missing'] : ['rows' => [], 'total' => 0, 'people' => [], 'team' => false];
    $config = $listing['config'];
    $e = static fn($value): string => self::e($value);
    $percent = static fn(float $value): string => rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',') . ' %';
    $index = rtrim($baseUrl, '/') . '/index.php';
    $filtered = $filters['desde'] !== '' || $filters['hasta'] !== '' || $filters['gestion'] !== '';
    ob_start(); ?>
    <section class="w-full px-margin py-6 space-y-6" data-commercial-tool="calculadora_rentabilidad" data-commercial-rentability>
      <?php ob_start(); ?>
        <details class="mt-4 rounded-2xl bg-surface-container-low border border-surface-container p-4 text-xs text-secondary">
          <summary class="cursor-pointer font-semibold text-on-surface">Cómo se calcula</summary>
          <ul class="mt-2 space-y-1.5 list-disc pl-5">
            <li><strong class="text-on-surface">Arriendo:</strong> valor comercial = avalúo catastral ÷ <?php echo $e($percent($config['inferencia'])); ?>. Renta bruta = canon × 12 ÷ valor comercial. Renta ajustada = canon × (1 − <?php echo $e($percent($config['descuento'])); ?>) × 12 ÷ valor comercial.</li>
            <li><strong class="text-on-surface">Venta:</strong> diferencia = precio ofertado ÷ avalúo catastral − 1.</li>
            <li><strong class="text-on-surface">Arriendo o venta:</strong> no se infiere el valor comercial: es el precio de venta ofertado. La renta se calcula sobre él y también se muestra la diferencia frente al avalúo.</li>
            <li>Los porcentajes se cambian en Configuración › Herramientas.</li>
          </ul>
        </details>
      <?php $howTo = (string) ob_get_clean(); ?>
      <?php echo self::header('calculadora_rentabilidad', $baseUrl, $filtered ? (int) $listing['total'] : null, 'Cuánto rinde cada inmueble público frente a su avalúo catastral. Escribe el rango en porcentaje y la gestión: en arriendo se compara la <strong class="text-on-surface">renta ajustada</strong>; en venta, la <strong class="text-on-surface">diferencia del precio frente al avalúo</strong>.', $howTo, 'data-rentability-total', empty($context['error']) ? self::missingButton($missing) : ''); ?>

      <form method="GET" action="<?php echo $e($index); ?>" data-commercial-filter-form class="bg-surface-container-lowest p-6 rounded-2xl border border-surface-container shadow-xs" aria-label="Filtros de rentabilidad">
        <input type="hidden" name="tab" value="calculadora_rentabilidad">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1fr_auto] gap-3 items-end">
          <label class="block text-xs font-bold text-on-surface">Rentabilidad desde (%)
            <input type="text" inputmode="decimal" name="renta_desde" value="<?php echo $e($filters['desde']); ?>" placeholder="Ej. 6" class="mt-1.5 <?php echo self::INPUT; ?>">
          </label>
          <label class="block text-xs font-bold text-on-surface">Rentabilidad hasta (%)
            <input type="text" inputmode="decimal" name="renta_hasta" value="<?php echo $e($filters['hasta']); ?>" placeholder="Ej. 9" class="mt-1.5 <?php echo self::INPUT; ?>">
          </label>
          <label class="block text-xs font-bold text-on-surface">Gestión
            <select name="gestion" class="mt-1.5 <?php echo self::INPUT; ?>">
              <option value="">Todas</option>
              <?php foreach (RentabilityCalculator::GESTIONES as $key => $label): ?><option value="<?php echo $e($key); ?>"<?php echo $filters['gestion'] === $key ? ' selected' : ''; ?>><?php echo $e($label); ?></option><?php endforeach; ?>
            </select>
          </label>
          <div class="flex items-center gap-2">
            <button type="submit" class="flex-1 inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_list</span><span>Filtrar</span></button>
            <a href="<?php echo $e($index . '?tab=calculadora_rentabilidad'); ?>" data-commercial-filter-link class="px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary text-xs font-semibold transition-all cursor-pointer border border-outline-variant/30" aria-label="Limpiar filtros" data-scm-tip="Limpiar filtros"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">restart_alt</span></a>
          </div>
        </div>
      </form>

      <?php if (!empty($context['error'])): ?>
        <div class="bg-error-container/40 p-10 rounded-2xl border border-error/20 shadow-xs text-center space-y-2" data-rentability-error role="alert">
          <span class="material-symbols-outlined text-[40px] text-error" aria-hidden="true">error</span>
          <p class="text-sm font-semibold text-on-surface">No se pudieron calcular los inmuebles.</p>
          <p class="text-xs text-secondary">Vuelve a intentarlo en un momento; si sigue, avisa a soporte (el detalle quedó en el registro del servidor).</p>
        </div>
      <?php elseif (!$filtered): ?>
        <div class="bg-surface-container-lowest p-10 rounded-2xl border border-surface-container shadow-xs text-center space-y-2" data-rentability-start>
          <span class="material-symbols-outlined text-[40px] text-primary" aria-hidden="true">tune</span>
          <p class="text-sm font-semibold text-on-surface">Escribe el rango de rentabilidad o elige la gestión y toca Filtrar.</p>
          <p class="text-xs text-secondary">Por ejemplo, desde 6 % hasta 9 % en arriendo: salen los inmuebles públicos que rinden eso, de mayor a menor.</p>
        </div>
      <?php elseif ($listing['rows'] === []): ?>
        <div class="bg-surface-container-lowest p-10 rounded-2xl border border-surface-container shadow-xs text-center space-y-2" data-rentability-empty>
          <span class="material-symbols-outlined text-[40px] text-secondary" aria-hidden="true">percent</span>
          <p class="text-sm font-semibold text-on-surface">Ningún inmueble público cumple ese rango.</p>
          <p class="text-xs text-secondary">Se calculan los inmuebles públicos con avalúo catastral y canon o precio de venta.</p>
        </div>
      <?php else: ?>
        <div class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs overflow-hidden">
          <div class="overflow-x-auto">
            <table class="w-full text-xs" data-rentability-table>
              <thead class="bg-surface-container-low text-secondary">
                <tr>
                  <th class="text-left px-4 py-3 font-semibold">Inmueble</th>
                  <th class="text-left px-3 py-3 font-semibold">Gestión</th>
                  <th class="text-left px-3 py-3 font-semibold" data-scm-tip="Actualización" data-scm-tip-detail="Última actualización del inmueble, cuándo cambió su precio y su avalúo catastral, y la fecha del avalúo.">Actualización</th>
                  <th class="text-right px-3 py-3 font-semibold">Avalúo catastral</th>
                  <th class="text-right px-3 py-3 font-semibold" data-scm-tip="Valor comercial" data-scm-tip-detail="Avalúo ÷ porcentaje de inferencia; en arriendo o venta, el precio ofertado.">Valor comercial</th>
                  <th class="text-right px-3 py-3 font-semibold">Canon mes</th>
                  <th class="text-right px-3 py-3 font-semibold">Canon ajustado</th>
                  <th class="text-right px-3 py-3 font-semibold">Precio venta</th>
                  <th class="text-right px-3 py-3 font-semibold">% Renta bruta</th>
                  <th class="text-right px-3 py-3 font-semibold">% Renta ajustada</th>
                  <th class="text-right px-4 py-3 font-semibold">Diferencia vs avalúo</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($listing['rows'] as $row): $business = (string) $row['gestion']; ?>
                  <tr class="border-t border-surface-container" data-rentability-row="<?php echo $e($row['codigo']); ?>">
                    <td class="px-4 py-3">
                      <span class="block"><?php echo self::propertyButton((string) $row['codigo']); ?></span>
                      <span class="block text-secondary"><?php echo $e(trim($row['tipo'] . ($row['barrio'] !== '' ? ' · ' . $row['barrio'] : ''), ' ·')); ?></span>
                      <?php if ($row['funcionario'] !== ''): ?><span class="block text-[11px] text-secondary">Consultor/a: <?php echo $e($row['funcionario']); ?></span><?php endif; ?>
                    </td>
                    <td class="px-3 py-3"><span class="px-2.5 py-1 rounded-full text-[11px] font-bold whitespace-nowrap <?php echo $e(self::GESTION_TONE[$business] ?? 'bg-surface-container text-on-surface'); ?>"><?php echo $e(RentabilityCalculator::GESTIONES[$business] ?? $business); ?></span></td>
                    <td class="px-3 py-3" data-rentability-updated><?php echo self::updatedCell($row); ?></td>
                    <td class="px-3 py-3 text-right whitespace-nowrap"><?php echo $e($row['avaluo'] > 0 ? RentabilityCalculator::money((float) $row['avaluo']) : '—'); ?></td>
                    <td class="px-3 py-3 text-right whitespace-nowrap"><?php echo $e($business !== 'venta' && $row['valor_comercial'] > 0 ? RentabilityCalculator::money((float) $row['valor_comercial']) : '—'); ?></td>
                    <td class="px-3 py-3 text-right whitespace-nowrap"><?php echo $e($business !== 'venta' && $row['canon'] > 0 ? RentabilityCalculator::money((float) $row['canon']) : '—'); ?></td>
                    <td class="px-3 py-3 text-right whitespace-nowrap"><?php echo $e($business !== 'venta' && $row['canon'] > 0 ? RentabilityCalculator::money((float) $row['canon_ajustado']) : '—'); ?></td>
                    <td class="px-3 py-3 text-right whitespace-nowrap"><?php echo $e($business !== 'arriendo' && $row['precio_venta'] > 0 ? RentabilityCalculator::money((float) $row['precio_venta']) : '—'); ?></td>
                    <td class="px-3 py-3 text-right whitespace-nowrap"><?php echo $e(RentabilityCalculator::percent($row['renta_bruta'])); ?></td>
                    <td class="px-3 py-3 text-right whitespace-nowrap <?php echo $business !== 'venta' ? 'font-bold text-on-surface' : ''; ?>"><?php echo $e(RentabilityCalculator::percent($row['renta_ajustada'])); ?></td>
                    <td class="px-4 py-3 text-right whitespace-nowrap <?php echo $business === 'venta' ? 'font-bold text-on-surface' : ''; ?>"><?php echo $e(RentabilityCalculator::percent($row['diferencia'])); ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php if (!empty($listing['limited']) || (int) $listing['sin_calculo'] > 0): ?>
            <p class="px-4 py-3 border-t border-surface-container text-[11px] text-secondary">
              <?php if (!empty($listing['limited'])): ?>Se muestran los primeros 500; acota el rango para ver el resto. <?php endif; ?>
              <?php if ((int) $listing['sin_calculo'] > 0): ?><?php echo $e((int) $listing['sin_calculo'] === 1 ? '1 inmueble público de esta gestión no se pudo calcular' : number_format((int) $listing['sin_calculo'], 0, ',', '.') . ' inmuebles públicos de esta gestión no se pudieron calcular'); ?> (sin avalúo catastral, canon o precio).<?php endif; ?>
            </p>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if (empty($context['error'])) echo self::popup($missing, $baseUrl, !empty($context['can_update']), false); ?>
    </section>
    <?php return (string) ob_get_clean();
  }

  /**
   * Botón de la pestaña que abre el popup de los inmuebles sin avalúo catastral (el mismo del Inicio, sin abrirse solo);
   * sin pendientes, solo el aviso de que todos lo tienen.
   * @param array{rows:list<array<string,mixed>>,total:int,people:list<array{id:string,nombre:string,total:int}>,team:bool} $missing
   */
  private static function missingButton(array $missing): string
  {
    if ((int) $missing['total'] === 0) {
      return '<span class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-surface-container-low text-secondary text-xs font-semibold" data-rentability-missing-none><span class="material-symbols-outlined text-[16px] text-primary" aria-hidden="true">task_alt</span>Todos con avalúo catastral</span>';
    }
    return '<button type="button" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface border border-outline-variant/40 text-xs font-semibold transition-all cursor-pointer" data-commercial-open-advisory="avaluo_catastral" data-rentability-missing-open data-scm-tip="Sin avalúo catastral" data-scm-tip-detail="' . self::e($missing['team'] ? 'Inmuebles públicos del equipo' : 'Tus inmuebles públicos') . ' que no salen aquí porque les falta el avalúo. Ábrelos para ver su ficha o actualizarlos.">'
      . '<span class="material-symbols-outlined text-[18px] text-error" aria-hidden="true">assignment_late</span>Sin avalúo catastral'
      . '<span class="px-2 py-0.5 rounded-full bg-error-container text-on-error-container text-[11px] font-bold">' . self::e(number_format((int) $missing['total'], 0, ',', '.')) . '</span></button>';
  }

  /**
   * Resumen por consultor/a (todo el equipo) y tabla de inmuebles: lo mismo en la herramienta y en el popup. Cada fila
   * abre la ficha del inmueble y, con «inmueble_actualizar», el formulario «Actualizar inmueble» en la ventana del panel,
   * sin salir de aquí (commercial-dashboard.js vuelve a abrir el popup al cerrar el formulario).
   * @param array{rows:list<array<string,mixed>>,total:int,people:list<array{id:string,nombre:string,total:int}>,team:bool} $missing
   */
  private static function missingBody(array $missing, bool $canUpdate): string
  {
    $e = static fn($value): string => self::e($value);
    if ($missing['rows'] === []) {
      return '<div class="p-6 rounded-2xl bg-surface-container-low border border-surface-container text-center space-y-1"><span class="material-symbols-outlined text-[32px] text-primary" aria-hidden="true">task_alt</span><p class="text-sm font-semibold text-on-surface">Todos los inmuebles públicos tienen su avalúo catastral.</p></div>';
    }
    ob_start(); ?>
    <?php if ($missing['team'] && $missing['people'] !== []): ?>
      <section class="rounded-2xl border border-surface-container overflow-hidden" data-rentability-people>
        <h3 class="px-4 py-3 text-sm font-semibold text-on-surface bg-surface-container-low">Por consultor/a</h3>
        <ul class="flex flex-wrap gap-2 p-4">
          <?php foreach ($missing['people'] as $person): ?>
            <li class="flex items-center gap-2 px-3 py-1.5 rounded-xl bg-surface-container text-xs text-on-surface"><span class="font-semibold"><?php echo $e($person['nombre']); ?></span><span class="px-2 py-0.5 rounded-full bg-inverse-surface text-on-secondary text-[11px] font-bold"><?php echo (int) $person['total']; ?></span></li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>
    <div class="rounded-2xl border border-surface-container overflow-hidden">
      <div class="overflow-x-auto max-h-[420px] overflow-y-auto">
        <table class="w-full text-xs">
          <thead class="bg-surface-container-low text-secondary sticky top-0"><tr><th class="text-left px-4 py-2.5 font-semibold">Inmueble</th><th class="text-left px-3 py-2.5 font-semibold">Gestión</th><th class="text-left px-3 py-2.5 font-semibold">Actualización</th><?php if ($missing['team']): ?><th class="text-left px-3 py-2.5 font-semibold">Consultor/a</th><?php endif; ?><th class="text-right px-4 py-2.5 font-semibold">Acciones</th></tr></thead>
          <tbody>
            <?php foreach ($missing['rows'] as $row): $code = (string) $row['codigo']; ?>
              <tr class="border-t border-surface-container" data-rentability-missing-row="<?php echo $e($code); ?>">
                <td class="px-4 py-2.5"><?php echo self::propertyButton($code); ?> <span class="text-secondary"><?php echo $e(trim($row['tipo'] . ($row['barrio'] !== '' ? ' · ' . $row['barrio'] : ''), ' ·')); ?></span><?php if ($row['direccion'] !== ''): ?><span class="block text-[11px] text-secondary"><?php echo $e($row['direccion']); ?></span><?php endif; ?></td>
                <td class="px-3 py-2.5"><?php echo $e(RentabilityCalculator::GESTIONES[(string) $row['gestion']] ?? '—'); ?></td>
                <td class="px-3 py-2.5" data-rentability-updated><?php echo self::updatedCell($row, false); ?></td>
                <?php if ($missing['team']): ?><td class="px-3 py-2.5"><?php echo $e($row['funcionario'] !== '' ? $row['funcionario'] : 'Sin consultor/a'); ?></td><?php endif; ?>
                <td class="px-4 py-2.5">
                  <div class="flex items-center justify-end gap-1.5">
                    <button type="button" class="inline-flex items-center justify-center w-8 h-8 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary border border-outline-variant/40 cursor-pointer" data-commercial-property-detail="<?php echo $e($code); ?>" aria-label="Ficha del inmueble #<?php echo $e($code); ?>" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información y las fotos del inmueble sin salir de aquí."><span class="material-symbols-outlined text-[18px]" aria-hidden="true">visibility</span></button>
                    <?php if ($canUpdate): ?>
                      <button type="button" class="inline-flex items-center gap-1 px-3 py-1.5 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs cursor-pointer whitespace-nowrap" data-commercial-property-operation="actualizar" data-property-code="<?php echo $e($code); ?>" data-scm-tip="Actualizar inmueble" data-scm-tip-detail="Abre el formulario del inmueble aquí mismo para poner el avalúo catastral y lo demás al día."><span class="material-symbols-outlined text-[16px]" aria-hidden="true">edit_note</span>Actualizar</button>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php return (string) ob_get_clean();
  }

  /**
   * Popup del Inicio (como el de pendientes de Precaptación): se abre solo al entrar si hay inmuebles sin avalúo. Desde
   * cada fila se ve la ficha y se actualiza el inmueble sin ir a Inmuebles.
   * @param array{rows:list<array<string,mixed>>,total:int,people:list<array{id:string,nombre:string,total:int}>,team:bool} $missing
   */
  public static function popup(array $missing, string $baseUrl, bool $canUpdate = false, bool $autoOpen = true): string
  {
    if ($missing['total'] === 0) return '';
    $e = static fn($value): string => self::e($value);
    $tool = rtrim($baseUrl, '/') . '/index.php?tab=calculadora_rentabilidad';
    ob_start(); ?>
    <div class="fixed inset-0 z-50 items-center justify-center p-4 sm:p-6 bg-[#061D49]/50 backdrop-blur-md commercial-modal commercial-advisory-modal" id="commercial-advisory-modal-avaluo_catastral" role="dialog" aria-modal="true" aria-labelledby="commercial-advisory-title-avaluo_catastral" aria-hidden="true" data-commercial-advisory-modal="avaluo_catastral" data-auto-open="<?php echo $autoOpen ? '1' : '0'; ?>">
      <div class="bg-surface-container-lowest w-full max-w-4xl max-h-[94vh] rounded-3xl shadow-modal border border-surface-container overflow-hidden flex flex-col relative" role="document">
        <header class="flex items-start justify-between gap-4 p-6 border-b border-surface-container bg-surface-container-lowest">
          <div class="flex items-start gap-4">
            <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">assignment_late</span></div>
            <div>
              <p class="text-[11px] font-semibold uppercase tracking-wider text-secondary">Oportunidades de renta · <?php echo $missing['team'] ? 'Total global del equipo' : 'Mis inmuebles'; ?></p>
              <div class="flex items-center gap-2.5 flex-wrap"><h2 id="commercial-advisory-title-avaluo_catastral" class="text-xl font-bold text-on-surface">Inmuebles sin avalúo catastral</h2><span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-error-container text-on-error-container"><?php echo $e(number_format((int) $missing['total'], 0, ',', '.')); ?></span></div>
              <p class="text-sm text-secondary mt-1"><?php echo $missing['team'] ? 'Inmuebles públicos del equipo' : 'Tus inmuebles públicos'; ?> sin avalúo catastral: sin él no salen en Oportunidades de renta. <?php echo $canUpdate ? 'Mira la ficha o ponlo con «Actualizar» desde aquí mismo.' : 'Mira la ficha de cada uno desde aquí mismo.'; ?></p>
            </div>
          </div>
          <button type="button" class="w-9 h-9 rounded-full bg-surface-container-low text-secondary flex items-center justify-center shrink-0" data-commercial-close-advisory aria-label="Cerrar inmuebles sin avalúo"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span></button>
        </header>
        <div class="p-6 space-y-4 overflow-y-auto min-h-0"><?php echo self::missingBody($missing, $canUpdate); ?></div>
        <div class="p-4 bg-surface-container-low border-t border-surface-container flex items-center justify-end gap-3">
          <button type="button" class="px-4 py-2 rounded-xl text-xs font-semibold text-secondary hover:text-on-surface hover:bg-surface-container transition-colors cursor-pointer" data-commercial-close-advisory><?php echo $autoOpen ? 'Más tarde' : 'Cerrar'; ?></button>
          <?php if ($autoOpen): ?><a href="<?php echo $e($tool); ?>" data-commercial-filter-link class="px-5 py-2 rounded-xl text-xs font-bold text-white bg-primary hover:bg-primary/90 transition-all shadow-sm flex items-center gap-1.5 cursor-pointer"><span>Ver Oportunidades de renta</span><span class="material-symbols-outlined text-[16px]" aria-hidden="true">arrow_forward</span></a><?php endif; ?>
        </div>
      </div>
    </div>
    <?php return (string) ob_get_clean();
  }
}
