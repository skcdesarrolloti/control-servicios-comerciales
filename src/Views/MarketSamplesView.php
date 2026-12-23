<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\MarketSamples\MarketSamples;
use SCM\Commercial\MarketSamples\SampleRules;
use SCM\Commercial\PriceReview\CommercialPriceReview;

/**
 * Lectura de las muestras del valor por m² (2.4D, en prueba: ModuleActivation::MARKET): en Precios atípicos, qué muestras
 * propias se comparan directamente y por qué las demás no; y el panel de muestras de otras inmobiliarias, que comparten
 * Precios atípicos y la Calculadora de mercado (commercial-market-samples.js lo pide y lo pinta).
 */
final class MarketSamplesView
{
  private const INPUT = 'mt-1.5 w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs font-normal focus:bg-white focus:border-primary transition-all';
  private const BUTTON = 'inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-surface-container-low text-on-surface hover:bg-surface-container border border-outline-variant/40 text-xs font-semibold transition-all cursor-pointer';
  private const PRIMARY = 'inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold transition-all cursor-pointer';

  private static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  /** @param list<array{tone:string,text:string}> $notices */
  public static function notices(array $notices): string
  {
    $out = '';
    foreach ($notices as $notice) {
      $alert = $notice['tone'] === 'alert';
      $out .= '<li class="flex items-start gap-2 rounded-xl px-3 py-2 text-xs text-on-surface ' . ($alert ? 'bg-secondary-container' : 'bg-surface-container-low') . '"><span class="material-symbols-outlined text-[18px] ' . ($alert ? '' : 'text-primary') . '" aria-hidden="true">' . ($alert ? 'warning' : 'info') . '</span><span>' . self::e($notice['text']) . '</span></li>';
    }
    return $out === '' ? '' : '<ul class="space-y-1.5" data-sample-notices>' . $out . '</ul>';
  }

  /** Si la muestra se compara directamente o por qué no. @param list<string> $reasons */
  public static function result(array $reasons): string
  {
    return $reasons === []
      ? '<span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-primary/10 text-primary whitespace-nowrap" data-sample-pass>Se compara</span>'
      : '<span class="text-secondary">' . self::e(implode(' · ', $reasons)) . '</span>';
  }

  /** Canon, administración y lo que se paga al mes, por separado y antes de impuestos. @param array<string,mixed> $check @param array<string,mixed> $mode */
  public static function rent(array $check, array $mode): string
  {
    $area = (float) ($check['area'] ?? 0);
    $box = static fn(string $title, string $value, string $note): string => '<div class="bg-surface-container-low rounded-xl px-3 py-2"><span class="block text-[11px] text-secondary">' . self::e($title) . '</span><strong class="block text-sm text-on-surface">' . self::e($value) . '</strong><span class="block text-[11px] text-secondary">' . self::e($note) . '</span></div>';
    $fee = self::fee($mode);
    $total = $fee === null ? null : (float) $mode['precio'] + $fee;
    return '<div class="grid grid-cols-1 sm:grid-cols-3 gap-2" data-sample-rent>'
      . $box('Canon, antes de impuestos', CommercialPriceReview::money((float) $mode['precio']), CommercialPriceReview::money((float) $mode['m2']) . '/m²')
      . $box('Administración', $fee === null ? 'Sin dato' : CommercialPriceReview::money($fee), $fee === null ? 'Falta registrarla' : 'Aparte del canon')
      . $box('Ocupación al mes', $total === null ? 'Sin dato' : CommercialPriceReview::money($total), $total === null || $area <= 0 ? 'Canon más administración' : CommercialPriceReview::money($total / $area) . '/m² · canon más administración')
      . '</div>';
  }

  /** Celdas de administración y ocupación de una muestra propia. @param array<string,mixed> $item */
  public static function rentCells(array $item): string
  {
    $fee = self::fee($item);
    $total = $fee === null ? null : (float) $item['precio'] + $fee;
    $cell = static fn(string $value, string $note = ''): string => '<td class="px-3 py-2 text-right whitespace-nowrap">' . self::e($value) . ($note !== '' ? '<span class="block text-[11px] text-secondary">' . self::e($note) . '</span>' : '') . '</td>';
    return $cell($fee === null ? 'Sin dato' : CommercialPriceReview::money($fee)) . $cell($total === null ? 'Sin dato' : CommercialPriceReview::money($total), $total === null || (float) $item['area'] <= 0 ? '' : CommercialPriceReview::money($total / (float) $item['area']) . '/m²');
  }

  /** Habitaciones, estrato, parqueadero y advertencia del área de una muestra propia. @param array<string,mixed> $item */
  public static function details(array $item): string
  {
    if (!array_key_exists('estrato', $item)) return '';
    $parts = [];
    if (($item['habitaciones'] ?? '') !== '' && $item['habitaciones'] !== '0') $parts[] = $item['habitaciones'] . ' hab.';
    $parts[] = $item['estrato'] !== '' ? 'estrato ' . $item['estrato'] : 'estrato sin dato';
    $parts[] = ['Si' => 'con parqueadero', 'No' => 'sin parqueadero'][$item['parqueadero'] ?? ''] ?? 'parqueadero sin dato';
    if (!empty($item['sin_privada'])) $parts[] = 'sin área privada: usa la construida';
    return '<span class="block text-[11px] text-secondary font-normal">' . self::e(implode(' · ', $parts)) . '</span>';
  }

  /** El bloque que se abre para ver o buscar muestras de fuera. @param array<string,string|int> $data origen y con qué se compara */
  public static function shell(array $data): string
  {
    $attributes = '';
    foreach ($data as $name => $value) $attributes .= ' data-' . $name . '="' . self::e($value) . '"';
    return '<details class="rounded-2xl border border-outline-variant/40 bg-surface-container-lowest" data-market-samples' . $attributes . '>'
      . '<summary class="cursor-pointer px-4 py-3 text-xs font-semibold text-primary">Muestras de otras inmobiliarias</summary>'
      . '<div class="px-4 pb-4 space-y-3" data-market-samples-body aria-live="polite"><p class="text-xs text-secondary">Cargando…</p></div></details>';
  }

  /** @param array{contexto:array<string,mixed>,pasan:list<array<string,mixed>>,no_pasan:list<array<string,mixed>>,stats:array<string,float|int>,fuentes:array<string,array<string,mixed>>,enlaces:list<array{nombre:string,url:string,nota:string}>} $data */
  public static function panel(array $data): string
  {
    $context = $data['contexto'];
    $area = (float) $context['area'];
    $what = $context['tipo'] . ' en ' . mb_strtolower((string) $context['modo']) . ' · ' . $context['barrio'] . ($area > 0 ? ' · de ' . SampleRules::area($area * SampleRules::AREA_MIN) . ' a ' . SampleRules::area($area * SampleRules::AREA_MAX) : '');
    $rent = $context['modo'] === 'Arriendo';
    $count = count($data['pasan']);
    ob_start(); ?>
    <div class="flex flex-wrap items-center justify-between gap-2">
      <p class="text-xs text-secondary"><b class="text-on-surface"><?php echo self::e($what); ?></b><br>Son precios de anuncios, no de contratos. No entran al promedio ni cambian la revisión.</p>
      <div class="flex flex-wrap gap-2">
        <?php if ($data['fuentes'] !== []): ?><button type="button" class="<?php echo self::PRIMARY; ?>" data-market-samples-search><span class="material-symbols-outlined text-[16px]" aria-hidden="true">travel_explore</span>Buscar más muestras</button><?php endif; ?>
        <button type="button" class="<?php echo self::BUTTON; ?>" data-market-samples-open="add"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">add_link</span>Agregar a mano</button>
      </div>
    </div>
    <p class="text-xs text-on-surface" role="status" data-market-samples-message hidden></p>
    <?php if ($count > 0): $stats = $data['stats']; ?>
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
        <?php foreach ([['Muestras que se comparan', (string) $count, $count < 3 ? 'Muy pocas para concluir' : 'Sin contar las repetidas'], ['Mediana m²', CommercialPriceReview::money((float) $stats['median']), 'Promedio ' . CommercialPriceReview::money((float) $stats['mean'])], ['Este inmueble', (float) $context['m2'] > 0 ? CommercialPriceReview::money((float) $context['m2']) : '—', (float) $context['m2'] > 0 && (float) $stats['median'] > 0 ? CommercialPriceReview::signed(((float) $context['m2'] / (float) $stats['median'] - 1) * 100) . ' frente a la mediana' : 'La calculadora no compara un inmueble']] as [$title, $value, $note]): ?>
          <div class="bg-surface-container-low rounded-xl px-3 py-2"><span class="block text-[11px] text-secondary"><?php echo self::e($title); ?></span><strong class="block text-sm text-on-surface"><?php echo self::e($value); ?></strong><span class="block text-[11px] text-secondary"><?php echo self::e($note); ?></span></div>
        <?php endforeach; ?>
      </div>
      <?php echo self::table($data['pasan'], $rent, false); ?>
    <?php else: ?>
      <div class="rounded-2xl border border-surface-container p-6 text-center space-y-1"><span class="material-symbols-outlined text-[32px] text-secondary" aria-hidden="true">search_off</span><p class="text-sm font-semibold text-on-surface">Ninguna muestra de fuera se puede comparar todavía</p><p class="text-xs text-secondary"><?php echo $data['no_pasan'] !== [] ? 'Hay avisos en el barrio, pero no cumplen. Abajo dice por qué.' : ($data['fuentes'] !== [] ? 'Busca más muestras o agrega una que hayas visto.' : 'Para este tipo o barrio no hay fuentes que se puedan leer.'); ?></p></div>
    <?php endif; ?>
    <?php if ($data['no_pasan'] !== []): ?>
      <details><summary class="cursor-pointer text-xs font-semibold text-secondary">Avisos del barrio que no se comparan (<?php echo count($data['no_pasan']); ?>)</summary><div class="mt-2"><?php echo self::table($data['no_pasan'], $rent, true); ?></div></details>
    <?php endif; ?>
    <?php if ($data['fuentes'] !== []): ?>
      <div><h5 class="text-[11px] font-bold text-secondary">Fuentes que se leen solas</h5><ul class="mt-1 flex flex-wrap gap-1.5">
        <?php foreach ($data['fuentes'] as $source): $failed = $source['error'] !== ''; ?>
          <li class="px-2.5 py-1 rounded-full text-[11px] <?php echo $failed ? 'bg-error-container text-on-error-container' : 'bg-surface-container text-on-surface'; ?>"><b><?php echo self::e($source['nombre']); ?></b> · <?php echo self::e($failed ? $source['error'] . ' el ' . date('d/m', (int) $source['fecha']) : ((int) $source['fecha'] > 0 ? $source['leidos'] . ' avisos el ' . date('d/m', (int) $source['fecha']) : 'sin leer')); ?></li>
        <?php endforeach; ?>
      </ul></div>
    <?php endif; ?>
    <?php if ($data['enlaces'] !== []): ?>
      <div><h5 class="text-[11px] font-bold text-secondary">Portales para mirar</h5><ul class="mt-1 space-y-1 text-xs">
        <?php foreach ($data['enlaces'] as $link): ?><li><a class="font-semibold text-primary hover:underline" href="<?php echo self::e($link['url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo self::e($link['nombre']); ?></a> <span class="text-secondary"><?php echo self::e($link['nota']); ?></span></li><?php endforeach; ?>
      </ul></div>
    <?php endif; ?>
    <?php echo self::dialogs($context, $rent);
    return (string) ob_get_clean();
  }

  /** @param list<array<string,mixed>> $rows */
  private static function table(array $rows, bool $rent, bool $reasons): string
  {
    $head = ['Aviso', 'Barrio', 'Área', $rent ? 'Canon' : 'Precio'];
    if ($rent) array_push($head, 'Administración', 'Ocupación al mes');
    $head[] = 'Valor m²';
    if ($reasons) $head[] = 'Por qué no';
    $html = '<div class="overflow-x-auto rounded-xl border border-surface-container"><table class="w-full text-xs"><thead class="bg-surface-container-low text-secondary text-[11px]"><tr>';
    foreach ($head as $title) $html .= '<th scope="col" class="px-3 py-2 ' . (in_array($title, ['Aviso', 'Barrio', 'Por qué no'], true) ? 'text-left' : 'text-right') . '">' . self::e($title) . '</th>';
    $html .= '<th scope="col" class="px-3 py-2"><span class="sr-only">Acciones</span></th></tr></thead><tbody class="divide-y divide-surface-container">';
    foreach ($rows as $row) {
      $notes = array_filter([(string) $row['habitaciones'] !== '' && (string) $row['habitaciones'] !== '0' ? $row['habitaciones'] . ' hab.' : '', ['Si' => 'amoblado', 'No' => 'sin amoblar'][$row['amoblado']] ?? '', ($row['origen'] === MarketSamples::MANUAL ? 'a mano, ' : 'visto ') . date('d/m/Y', (int) $row['visto'])]);
      $html .= '<tr><td class="px-3 py-2"><a class="font-semibold text-primary hover:underline" href="' . self::e($row['enlace']) . '" target="_blank" rel="noopener noreferrer">' . self::e($row['fuente_nombre']) . '</a><span class="block text-[11px] text-secondary">' . self::e(implode(' · ', $notes)) . '</span></td>'
        . '<td class="px-3 py-2">' . self::e($row['barrio']) . '</td><td class="px-3 py-2 text-right whitespace-nowrap">' . self::e(SampleRules::area((float) $row['area'])) . '</td><td class="px-3 py-2 text-right whitespace-nowrap">' . self::e(CommercialPriceReview::money((float) $row['precio'])) . '</td>'
        . ($rent ? self::rentCells($row) : '') . '<td class="px-3 py-2 text-right font-semibold whitespace-nowrap">' . self::e(CommercialPriceReview::money((float) $row['m2'])) . '</td>'
        . ($reasons ? '<td class="px-3 py-2">' . self::result($row['motivos']) . '</td>' : '')
        . '<td class="px-3 py-2 text-right"><button type="button" class="inline-flex p-1.5 rounded-lg text-secondary hover:bg-surface-container cursor-pointer" data-market-samples-open="remove" data-sample-id="' . self::e($row['id']) . '" data-sample-label="' . self::e($row['fuente_nombre'] . ' · ' . SampleRules::area((float) $row['area']) . ' · ' . CommercialPriceReview::money((float) $row['precio'])) . '" data-scm-tip="Quitar" data-scm-tip-detail="El aviso no sirve para comparar. Queda guardado quién lo quitó y por qué."><span class="material-symbols-outlined text-[16px]" aria-hidden="true">delete</span></button></td></tr>';
    }
    return $html . '</tbody></table></div>';
  }

  /** @param array<string,mixed> $context */
  private static function dialogs(array $context, bool $rent): string
  {
    $field = static fn(string $label, string $control): string => '<label class="block text-xs font-bold text-on-surface">' . self::e($label) . $control . '</label>';
    $input = static fn(string $name, string $extra = ''): string => '<input name="' . $name . '" class="' . self::INPUT . '" autocomplete="off" ' . $extra . '>';
    $dialog = static fn(string $name, string $icon, string $title, string $help, string $body, string $submit): string => '<dialog class="rounded-3xl p-0 w-[min(540px,92vw)] border border-surface-container shadow-xl backdrop:bg-inverse-surface/40" data-market-samples-dialog="' . $name . '"><form method="dialog" class="p-6 space-y-4 text-left" data-market-samples-form="' . $name . '">'
      . '<div class="flex items-start gap-3"><div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined" aria-hidden="true">' . $icon . '</span></div><div><h2 class="text-base font-bold text-on-surface">' . self::e($title) . '</h2><p class="text-xs text-secondary" data-market-samples-label>' . self::e($help) . '</p></div></div>'
      . $body . '<p class="text-xs text-error" role="alert" data-market-samples-error hidden></p><div class="flex justify-end gap-2"><button type="button" class="' . self::BUTTON . '" data-market-samples-cancel>Cancelar</button><button type="submit" class="' . self::PRIMARY . '">' . self::e($submit) . '</button></div></form></dialog>';
    $grid = '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">'
      . $field('Barrio que dice el aviso *', $input('barrio', 'required maxlength="160" value="' . self::e($context['barrio']) . '"')) . $field('Área en m² *', $input('area', 'required inputmode="decimal" placeholder="Ej: 76,71"'))
      . $field(($rent ? 'Canon' : 'Precio') . ' *', $input('precio', 'required inputmode="numeric" placeholder="Ej: ' . ($rent ? '2.000.000' : '180.000.000') . '"')) . ($rent ? $field('Administración (vacío si no la dice)', $input('administracion', 'inputmode="numeric"')) : '')
      . $field('Habitaciones', $input('habitaciones', 'inputmode="numeric" maxlength="3"')) . $field('¿Amoblado?', '<select name="amoblado" class="' . self::INPUT . '"><option value="">No lo dice</option><option value="Si">Sí</option><option value="No">No</option></select>') . '</div>';
    return $dialog('add', 'add_link', 'Agregar una muestra a mano', $context['tipo'] . ' en ' . mb_strtolower((string) $context['modo']) . '. Escribe lo que dice el aviso; lo que no diga, déjalo vacío.', $field('Enlace del aviso *', $input('enlace', 'type="url" required maxlength="500" placeholder="https://…"')) . $grid, 'Agregar')
      . $dialog('remove', 'delete', 'Quitar esta muestra', '', '<input type="hidden" name="muestra">' . $field('¿Por qué se quita? *', '<textarea name="motivo" rows="3" maxlength="300" required class="' . self::INPUT . '" placeholder="Por ejemplo: el área del aviso está mal."></textarea>'), 'Quitar');
  }

  /** @param array<string,mixed> $row */
  private static function fee(array $row): ?float
  {
    return is_numeric($row['administracion'] ?? null) ? (float) $row['administracion'] : null;
  }
}
