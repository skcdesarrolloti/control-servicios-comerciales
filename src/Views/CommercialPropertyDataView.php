<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\PropertyData\LandState;
use SCM\Commercial\PropertyData\PropertyTypeData;
use SCM\Core\Auth;
use SCM\Core\Database;

/**
 * Inmuebles › Lotes y datos por completar (PropertyTypeData): qué terreno corresponde al precio de cada lote y qué le falta a cada
 * inmueble según su tipo. Trae la lista, la ventana de un inmueble y el bloque del formulario del inmueble. Estilo de Inmuebles.
 */
final class CommercialPropertyDataView
{
  private const INPUT = 'w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all';
  private const PRIMARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer whitespace-nowrap';
  private const SECONDARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold border border-outline-variant/30 transition-all cursor-pointer whitespace-nowrap';
  private const PATTERN = '[0-9]{1,3}(\.[0-9]{3})+(,[0-9]{1,2})?|[0-9]+([.,][0-9]{1,2})?';
  private const HELP = [
    'terreno' => 'Lotes, casas lote y fincas públicos. Gestión Financiera solo usa el terreno cuando está validado con su documento.',
    'datos' => 'A cada inmueble se le pide lo que corresponde a su tipo. «No» y cero son respuestas; lo vacío es lo que falta.',
    'completos' => 'Tienen todo lo que se pide para su tipo.',
    'todos' => 'Todos los inmuebles públicos, con lo que tienen y lo que les falta.',
  ];

  /**
   * @param array{rows:list<array<string,mixed>>,total:int,counts:array<string,int>,grupo:string,campos:array<string,int>} $listing
   * @param array<string,mixed> $filters @param list<array{id:string,name:string}> $people
   */
  public static function render(array $listing, array $filters, string $baseUrl, array $people = []): string
  {
    $e = self::escaper();
    $text = static fn(string $key): string => trim((string) ($filters[$key] ?? ''));
    $group = $listing['grupo'];
    $kept = ['tipo_dato' => $text('tipo_dato'), 'busqueda' => $text('busqueda'), 'id_funcionario' => $text('id_funcionario')];
    $names = array_column($people, 'name', 'id');
    $url = static fn(array $params): string => rtrim($baseUrl, '/') . '/index.php?' . http_build_query(array_filter(['tab' => 'inmuebles', 'property_subtab' => PropertyTypeData::SUBVIEW] + $params, static fn($value): bool => $value !== ''));
    $labels = ['terreno' => 'Terreno', 'barrio' => 'Barrio', 'estrato' => 'Estrato', 'destinacion' => 'Destinación', 'precio_arriendo' => 'Canon', 'precio_venta' => 'Precio de venta', 'area_construida' => 'Área construida', 'area_privada' => 'Área privada por revisar']
      + PropertyTypeData::rules()['ficha'] + array_column(array_map(static fn(string $key, array $rule): array => [$key, $rule['nombre']], array_keys(PropertyTypeData::rules()['campos']), PropertyTypeData::rules()['campos']), 1, 0);
    ob_start(); ?>
    <div data-commercial-property-data class="space-y-4">
      <nav class="flex flex-wrap items-center gap-2" aria-label="Qué falta">
        <?php foreach (PropertyTypeData::GROUPS as $key => $label): $active = $group === $key; ?>
          <a href="<?php echo $e($url(['grupo_dato' => $key] + $kept)); ?>" data-commercial-filter-link <?php echo $active ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $active ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
            <span><?php echo $e($label); ?></span>
            <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo $e(number_format($listing['counts'][$key], 0, ',', '.')); ?></span>
          </a>
        <?php endforeach; ?>
      </nav>
      <form method="GET" action="<?php echo $e(rtrim($baseUrl, '/') . '/index.php'); ?>" data-commercial-properties-filter-form class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs">
        <input type="hidden" name="tab" value="inmuebles"><input type="hidden" name="property_subtab" value="<?php echo PropertyTypeData::SUBVIEW; ?>"><input type="hidden" name="grupo_dato" value="<?php echo $e($group); ?>">
        <div class="flex flex-wrap gap-3 items-center">
          <div class="relative flex-1 min-w-[200px]">
            <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-secondary text-[18px]" aria-hidden="true">search</span>
            <input type="search" name="busqueda" value="<?php echo $e($kept['busqueda']); ?>" placeholder="Código o barrio…" aria-label="Buscar" class="<?php echo self::INPUT; ?> pl-9">
          </div>
          <div class="flex-1 min-w-[150px]"><select name="tipo_dato" aria-label="Tipo de inmueble" class="<?php echo self::INPUT; ?>"><option value="">Todos los tipos</option><?php foreach (array_keys(PropertyTypeData::rules()['tipos']) as $type): if ($group === 'terreno' && !PropertyTypeData::hasLand($type)) continue; ?><option value="<?php echo $e($type); ?>"<?php echo $kept['tipo_dato'] === $type ? ' selected' : ''; ?>><?php echo $e($type); ?></option><?php endforeach; ?></select></div>
          <?php if ($group === 'datos'): ?>
          <div class="flex-1 min-w-[170px]"><select name="campo_dato" aria-label="Dato que falta" class="<?php echo self::INPUT; ?>"><option value="">Cualquier dato</option><?php foreach ($listing['campos'] as $field => $count): ?><option value="<?php echo $e($field); ?>"<?php echo $text('campo_dato') === $field ? ' selected' : ''; ?>><?php echo $e(($labels[$field] ?? $field) . ' (' . $count . ')'); ?></option><?php endforeach; ?></select></div>
          <?php endif; ?>
          <?php if ($people !== []): ?>
          <div class="flex-1 min-w-[150px]"><select name="id_funcionario" aria-label="Consultor/a" class="<?php echo self::INPUT; ?>"><option value="">Todo el equipo</option><?php foreach ($people as $option): ?><option value="<?php echo $e($option['id']); ?>"<?php echo $kept['id_funcionario'] === (string) $option['id'] ? ' selected' : ''; ?>><?php echo $e($option['name']); ?></option><?php endforeach; ?></select></div>
          <?php endif; ?>
          <div class="flex items-center gap-2">
            <button type="submit" class="inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_list</span><span>Filtrar</span></button>
            <a href="<?php echo $e($url(['grupo_dato' => $group])); ?>" data-commercial-filter-link class="px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary text-xs font-semibold transition-all cursor-pointer border border-outline-variant/30" data-scm-tip="Limpiar filtros"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">restart_alt</span></a>
          </div>
        </div>
      </form>
      <p class="text-xs text-secondary px-1"><?php echo $e(self::HELP[$group]); ?><?php if ($listing['total'] > count($listing['rows'])): ?> Se muestran <?php echo count($listing['rows']); ?> de <?php echo $e(number_format($listing['total'], 0, ',', '.')); ?>: usa los filtros para ver los demás.<?php endif; ?></p>
      <?php if ($listing['rows'] === []): ?>
        <div class="bg-surface-container-lowest p-10 rounded-2xl border border-surface-container shadow-xs text-center space-y-2">
          <span class="material-symbols-outlined text-[40px] text-secondary" aria-hidden="true">square_foot</span>
          <p class="text-sm font-semibold text-on-surface"><?php echo $group === 'terreno' ? 'No hay terrenos por validar.' : 'No hay inmuebles aquí.'; ?></p>
        </div>
      <?php else: ?>
        <div class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs overflow-x-auto">
          <table class="w-full text-xs">
            <thead class="bg-surface-container-low text-secondary uppercase tracking-wide text-[11px]"><tr>
              <?php foreach (array_merge(['Inmueble'], $group === 'terreno' ? ['Área de la ficha', 'Precio', 'Terreno'] : ['Falta', 'Ya tiene'], ['Consultor/a', 'Qué hacer']) as $title): ?><th scope="col" class="text-left px-4 py-3"><?php echo $e($title); ?></th><?php endforeach; ?>
            </tr></thead>
            <tbody class="divide-y divide-surface-container"><?php foreach ($listing['rows'] as $row) echo self::row($row, $group, $names, $e); ?></tbody>
          </table>
        </div>
      <?php endif; ?>
      <dialog data-property-data-dialog aria-labelledby="scm-property-data-title" class="m-auto rounded-3xl p-0 w-[min(620px,94vw)] max-h-[92vh] overflow-y-auto border border-surface-container shadow-xl backdrop:bg-inverse-surface/40"></dialog>
    </div>
    <?php return (string) ob_get_clean();
  }

  /** El conteo de la entrada del menú, solo si la ve. @return array<string,int> */
  public static function menuCount(CommercialAccessPolicy $policy, Database $db): array
  {
    if (!$policy->canSubview('inmuebles', PropertyTypeData::SUBVIEW)) return [];
    $count = (new PropertyTypeData($db))->pendingCount(Auth::employeeId(), $policy->canSeeAll('inmuebles'));
    return $count === null ? [] : ['inmuebles.' . PropertyTypeData::SUBVIEW => $count];
  }

  /** @param array<string,mixed> $row @param array<string,string> $names @param \Closure(mixed):string $e */
  private static function row(array $row, string $group, array $names, \Closure $e): string
  {
    $land = $row['terreno'];
    ob_start(); ?>
    <tr class="align-top">
      <td class="px-4 py-3">
        <button type="button" class="font-semibold text-primary hover:underline cursor-pointer" data-commercial-property-detail="<?php echo $e($row['codigo']); ?>" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información y las fotos del inmueble.">#<?php echo $e($row['codigo']); ?></button>
        <span class="block text-on-surface"><?php echo $e(implode(' · ', array_filter([$row['tipo'], $row['barrio']]))); ?></span><span class="block text-secondary"><?php echo $e($row['negocio']); ?></span>
      </td>
      <?php if ($group === 'terreno'): ?>
      <td class="px-4 py-3 whitespace-nowrap text-on-surface"><?php echo $e($row['area'] > 0 ? PropertyTypeData::measure($row['area']) . ' m²' : 'Sin dato'); ?></td>
      <td class="px-4 py-3 whitespace-nowrap space-y-1"><?php foreach ($row['precios'] as $line => $price): ?><p class="text-on-surface"><?php echo $e(LandState::LINES[$line] . ': ' . ($price > 0 ? '$ ' . number_format($price, 0, ',', '.') : 'sin precio')); ?><?php if ($price > 0 && $row['area'] > 0): ?><span class="block text-secondary"><?php echo $e('$ ' . number_format($price / $row['area'], 0, ',', '.')); ?> por m² de la ficha</span><?php endif; ?></p><?php endforeach; ?></td>
      <td class="px-4 py-3 max-w-[260px] space-y-1"><?php echo self::landSummary($land, $row['conjunto_de'], $e); ?></td>
      <?php else: ?>
      <td class="px-4 py-3 max-w-[320px]"><div class="flex flex-wrap gap-1"><?php foreach ($row['falta'] as $field => $label): ?><span class="px-2 py-0.5 rounded-full bg-surface-container text-on-surface"><?php echo $e($field === 'terreno' ? 'Terreno' : $label); ?></span><?php endforeach; ?><?php if ($row['falta'] === []): ?><span class="text-secondary">Nada</span><?php endif; ?></div></td>
      <td class="px-4 py-3 max-w-[260px] text-secondary"><?php echo $land !== null && !isset($row['falta']['terreno']) ? '<div class="space-y-1 mb-1">' . self::landSummary($land, $row['conjunto_de'], $e) . '</div>' : ''; ?><?php echo $e($row['datos'] !== [] ? implode(' · ', $row['datos']) : ($land !== null && !isset($row['falta']['terreno']) ? '' : '—')); ?></td>
      <?php endif; ?>
      <td class="px-4 py-3 text-on-surface"><?php echo $e($names[$row['id_funcionario']] ?? ($names === [] ? 'Tú' : 'Sin consultor/a')); ?></td>
      <td class="px-4 py-3"><?php if ($group === 'terreno' || $land !== null || PropertyTypeData::fields($row['tipo'], isset($row['precios']['arriendo']), true) !== []): ?><button type="button" class="<?php echo $group === 'terreno' || $group === 'datos' ? self::PRIMARY : self::SECONDARY; ?>" data-property-data="<?php echo $e($row['codigo']); ?>"><span class="material-symbols-outlined text-[16px]" aria-hidden="true"><?php echo $land !== null ? 'square_foot' : 'edit_note'; ?></span><?php echo $land !== null ? 'Terreno y datos' : 'Completar'; ?></button><?php endif; ?></td>
    </tr>
    <?php return (string) ob_get_clean();
  }

  /** @param array<string,mixed>|null $land @param \Closure(mixed):string $e */
  private static function landSummary(?array $land, string $inSetOf, \Closure $e): string
  {
    if ($land === null) return '';
    $out = '<p class="font-semibold text-on-surface">' . $e(LandState::STATES[$land['estado']] . ($land['estado'] === 'en_conjunto' ? ': el #' . $inSetOf : '')) . '</p>';
    foreach (array_unique(array_map(static function (string $line, array $data) use ($land): string {
      if ($data['fila'] === null) return '';
      $row = $data['fila'];
      return ($land['estado'] === 'distinto_por_operacion' ? LandState::LINES[$line] . ': ' : '') . LandState::SCOPES[$data['alcance']] . ($data['ofrecida'] !== null ? ', ' . PropertyTypeData::measure($data['ofrecida']) . ' m²' : '')
        . ((string) $row['codigos'] !== '' ? ' (con ' . str_replace(',', ', ', (string) $row['codigos']) . ')' : '') . ($data['base'] === 'por_m2' ? '. Precio por m²' : '')
        . '. ' . ((string) $row['estado'] === 'validado' ? 'Validado' : 'Dicho') . ' el ' . date('d/m/Y', (int) $row['fecha']) . (isset(PropertyTypeData::SOURCES[$row['fuente']]) ? ', ' . mb_strtolower(PropertyTypeData::SOURCES[$row['fuente']], 'UTF-8') : '');
    }, array_keys($land['lineas']), $land['lineas'])) as $text) if ($text !== '') $out .= '<p class="text-secondary">' . $e($text) . '</p>';
    return $out;
  }

  /** La ventana de un inmueble. @param array<string,mixed> $detail PropertyTypeData::detail */
  public static function form(array $detail, bool $canValidate): string
  {
    $e = self::escaper();
    $property = $detail['inmueble'];
    $type = trim((string) $property['tipo_inmueble']);
    $prices = $detail['precios'];
    $land = $detail['terreno'];
    $label = 'block text-xs font-bold text-on-surface';
    $lines = [];
    foreach ($land['lineas'] ?? [] as $line => $data) $lines[$line] = ['alcance' => $data['fila'] !== null ? $data['alcance'] : '', 'base' => $data['fila'] !== null ? $data['base'] : '', 'ofrecida' => $data['ofrecida'], 'total' => $data['total'], 'codigos' => str_replace(',', ', ', (string) ($data['fila']['codigos'] ?? '')), 'fuente' => (string) ($data['fila']['fuente'] ?? ''), 'nota' => (string) ($data['fila']['nota'] ?? '')];
    $first = $lines === [] ? [] : reset($lines);
    ob_start(); ?>
    <form method="dialog" class="p-6 space-y-4" data-property-data-form data-lines="<?php echo $e((string) json_encode($lines)); ?>" data-prices="<?php echo $e((string) json_encode($prices)); ?>">
      <input type="hidden" name="codigo" value="<?php echo $e($property['codigo']); ?>"><input type="hidden" name="version" value="<?php echo $e($detail['version']); ?>">
      <div class="flex items-start gap-3">
        <div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined" aria-hidden="true">square_foot</span></div>
        <div class="min-w-0 flex-1"><h2 id="scm-property-data-title" class="text-base font-bold text-on-surface">#<?php echo $e($property['codigo'] . ' · ' . $type); ?></h2><p class="text-xs text-secondary"><?php echo $e(implode(' · ', array_filter([trim((string) $property['barrio']), ...array_map(static fn(string $line, float $price): string => LandState::LINES[$line] . ' $ ' . number_format($price, 0, ',', '.'), array_keys($prices), $prices)]))); ?></p></div>
        <button type="button" data-property-data-cancel class="w-8 h-8 rounded-xl hover:bg-surface-container text-secondary flex items-center justify-center cursor-pointer" aria-label="Cerrar" data-scm-tip="Cerrar"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span></button>
      </div>
      <?php if ($land !== null): ?>
      <section class="space-y-3 rounded-2xl border border-surface-container p-4" data-pd-root aria-label="Terreno">
        <h3 class="text-sm font-bold text-on-surface">¿Qué terreno corresponde al precio?</h3>
        <div class="text-xs"><?php echo self::landSummary($land, (string) $detail['conjunto_de'], $e); ?></div>
        <?php if (count($prices) > 1): ?>
        <label class="<?php echo $label; ?>">Esta medida es para<select name="operacion" class="mt-1.5 <?php echo self::INPUT; ?>"><option value="">Arriendo y venta: se ofrece lo mismo</option><option value="arriendo">Solo el arriendo</option><option value="venta">Solo la venta</option></select></label>
        <?php endif; ?>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <label class="<?php echo $label; ?>">Área total de este lote (m²)<input type="text" inputmode="decimal" name="total" maxlength="20" pattern="<?php echo $e(self::PATTERN); ?>" value="<?php echo $e(self::number($first['total'] ?? null ?: ($detail['area'] > 0 ? $detail['area'] : null))); ?>" class="mt-1.5 <?php echo self::INPUT; ?>"><span class="block mt-1 font-normal text-secondary"><?php echo $e($detail['area'] > 0 ? 'La ficha dice ' . PropertyTypeData::measure($detail['area']) . ' m².' : 'La ficha no la tiene.'); ?></span></label>
          <?php echo self::landInputs($first, $label, $e); ?>
          <label class="<?php echo $label; ?>">¿Con qué se sabe la medida?<select name="dt_fuente" class="mt-1.5 <?php echo self::INPUT; ?>"><option value="">Elige…</option><?php foreach (PropertyTypeData::SOURCES as $key => $text): ?><option value="<?php echo $e($key); ?>"<?php echo ($first['fuente'] ?? '') === $key ? ' selected' : ''; ?>><?php echo $e($text); ?></option><?php endforeach; ?></select></label>
        </div>
        <label class="<?php echo $label; ?>">Nota<input type="text" name="dt_nota" maxlength="<?php echo PropertyTypeData::MAX_NOTE; ?>" value="<?php echo $e($first['nota'] ?? ''); ?>" placeholder="Por ejemplo: escritura 1234, o qué parte del lote es" class="mt-1.5 <?php echo self::INPUT; ?>"></label>
        <p class="text-xs text-secondary" data-pd-hint role="status"></p>
        <?php if ($canValidate): ?><label class="flex items-start gap-2 text-xs text-on-surface"><input type="checkbox" name="validar" value="1" class="mt-0.5"><span>Comprobé en el documento la medida y a qué corresponde el precio. Desde ahora Gestión Financiera la usa.</span></label>
        <?php else: ?><p class="text-xs text-secondary">Queda por validar: lo revisa quien tiene ese permiso.</p><?php endif; ?>
      </section>
      <?php endif; ?>
      <?php $fields = PropertyTypeData::fields($type, isset($prices['arriendo']), (float) preg_replace('/\D+/', '', (string) $property['precio_admin']) > 0); if ($fields !== []): ?>
      <section class="grid grid-cols-1 sm:grid-cols-2 gap-3 rounded-2xl border border-surface-container p-4" aria-label="Datos del tipo de inmueble"><h3 class="sm:col-span-2 text-sm font-bold text-on-surface">Datos de <?php echo $e(mb_strtolower($type, 'UTF-8')); ?></h3><?php foreach ($fields as $field => $rule) echo self::field($field, $rule, $detail['valores'][$field] ?? [], $label, $e); ?></section>
      <?php endif; ?>
      <?php $rest = array_diff_key($detail['falta'], ['terreno' => true], $fields); if ($rest !== []): ?><p class="text-xs text-secondary">También falta en la ficha: <?php echo $e(implode(', ', $rest)); ?>. Se completa al actualizar el inmueble.</p><?php endif; ?>
      <p class="text-xs text-error" role="alert" data-property-data-error hidden></p>
      <div class="flex justify-end gap-2">
        <button type="button" data-property-data-cancel class="<?php echo self::SECONDARY; ?> !px-4 !py-2">Cancelar</button>
        <button type="submit" class="<?php echo self::PRIMARY; ?> !px-4 !py-2"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">save</span>Guardar</button>
      </div>
    </form>
    <?php return (string) ob_get_clean();
  }

  /** Alcance, parte ofrecida, códigos del conjunto y cómo está puesto el precio. @param array<string,mixed> $values @param \Closure(mixed):string $e */
  private static function landInputs(array $values, string $label, \Closure $e, string $input = self::INPUT . ' mt-1.5', string $help = 'block mt-1 font-normal text-secondary'): string
  {
    $select = static function (string $name, string $title, array $options, string $chosen) use ($label, $e, $input): string {
      $html = '<label class="' . $label . '">' . $e($title) . '<select name="' . $name . '" class="' . $input . '"><option value="">Elige…</option>';
      foreach ($options as $key => $text) $html .= '<option value="' . $e($key) . '"' . ($chosen === $key ? ' selected' : '') . '>' . $e($text) . '</option>';
      return $html . '</select></label>';
    };
    return $select('dt_alcance', '¿A qué parte corresponde el precio?', LandState::SCOPES, (string) ($values['alcance'] ?? ''))
      . '<div data-pd-offered hidden><label class="' . $label . '"><span data-pd-offered-label>Área que se ofrece (m²)</span><input type="text" inputmode="decimal" name="dt_ofrecida" maxlength="20" pattern="' . $e(self::PATTERN) . '" value="' . $e(self::number($values['ofrecida'] ?? null)) . '" class="' . $input . '"></label></div>'
      . '<div data-pd-codes hidden><label class="' . $label . '">Códigos de los otros lotes<input type="text" name="dt_codigos" maxlength="200" value="' . $e($values['codigos'] ?? '') . '" placeholder="67123, 67143" class="' . $input . '"><span class="' . $help . '">El precio queda en este inmueble; a los demás no se les repite.</span></label></div>'
      . $select('dt_base', '¿Cómo está puesto el precio?', LandState::BASES, (string) ($values['base'] ?? ''));
  }

  /** @param array<string,mixed> $rule @param array<string,mixed> $saved @param \Closure(mixed):string $e */
  private static function field(string $field, array $rule, array $saved, string $label, \Closure $e, string $input = self::INPUT . ' mt-1.5', string $help = 'block mt-1 font-normal text-secondary'): string
  {
    $value = (string) ($saved['valor'] ?? '');
    $skip = $value === 'no_aplica';
    $html = '<div data-pd-field="' . $e($field) . '"><label class="' . $label . '">' . $e($rule['nombre'] . ($rule['tipo'] === 'medida' ? ' (m)' : ''));
    if ($rule['tipo'] === 'medida') $html .= '<input type="text" inputmode="decimal" name="dt_' . $field . '" maxlength="12" pattern="' . $e(self::PATTERN) . '" value="' . $e($skip ? '' : self::number($value === '' ? null : (float) $value)) . '" class="' . $input . '">';
    else {
      $html .= '<select name="dt_' . $field . '" class="' . $input . '"><option value="">Sin dato</option>';
      foreach (['Si' => 'Sí', 'No' => 'No', 'no_aplica' => 'No aplica'] as $key => $text) $html .= '<option value="' . $key . '"' . ($value === $key ? ' selected' : '') . '>' . $text . '</option>';
      $html .= '</select>';
    }
    $html .= '<span class="' . $help . '">' . $e($rule['ayuda']) . '</span></label>';
    if ($rule['tipo'] === 'medida') $html .= '<label class="flex items-center gap-2 mt-1.5 text-xs text-secondary"><input type="checkbox" name="dt_na_' . $field . '" value="1"' . ($skip ? ' checked' : '') . ' style="width:auto;min-height:0;margin:0 6px 0 0"><span>No aplica</span></label>';
    return $html . '<input type="text" name="dt_motivo_' . $field . '" maxlength="200" value="' . $e($saved['motivo'] ?? '') . '" placeholder="¿Por qué no aplica?" aria-label="' . $e('Por qué no aplica: ' . $rule['nombre']) . '" data-pd-reason class="' . $input . '" hidden></div>';
  }

  /**
   * El bloque del formulario del inmueble: van todos los datos y commercial-property-data.js muestra los del tipo elegido. Nada es
   * obligatorio.
   * @param array<string,mixed> $land LandState::resolve o [] @param array<string,array<string,mixed>> $values
   */
  public static function entryBlock(array $land, array $values): string
  {
    $e = self::escaper();
    $row = $land['fila'] ?? null;
    $saved = is_array($row) ? ['alcance' => $land['alcance'], 'base' => $land['base'], 'ofrecida' => $land['ofrecida'], 'codigos' => str_replace(',', ', ', (string) $row['codigos'])] : [];
    $rules = PropertyTypeData::rules();
    $html = '<details class="cpe-section" open hidden data-pd-entry data-pd-types="' . $e((string) json_encode($rules['tipos'])) . '"><summary>Datos según el tipo de inmueble</summary><input type="hidden" name="dt_presente" value="1" disabled>'
      . '<p class="csg-help">No frenan guardar ni publicar. Si no sabes alguno, déjalo vacío: queda como pendiente.</p>'
      . '<div class="csg-grid" data-pd-root data-pd-land hidden>' . self::landInputs($saved, '', $e, '', 'csg-help') . '<p class="csg-help csg-full" data-pd-hint role="status"></p></div><div class="csg-grid" data-pd-fields>';
    foreach ($rules['campos'] as $field => $rule) $html .= self::field($field, $rule, $values[$field] ?? [], '', $e, '', 'csg-help');
    return $html . '</div></details>';
  }

  private static function number(?float $value): string
  {
    return $value === null || $value <= 0 ? '' : PropertyTypeData::measure($value);
  }

  /** @return \Closure(mixed):string */
  private static function escaper(): \Closure
  {
    return static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }
}
