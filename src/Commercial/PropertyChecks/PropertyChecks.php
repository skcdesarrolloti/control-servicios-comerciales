<?php

declare(strict_types=1);

namespace SCM\Commercial\PropertyChecks;

use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Commercial\PropertyData\PropertyTypeData;
use SCM\Commercial\Tools\MarketStatsService;

/**
 * Lo que no cuadra en los datos de un inmueble (SKC 3.1.6 v3). Una sola regla: la usa el formulario mientras se llena, el guardado y
 * la publicación, así que la pantalla y el servidor nunca dicen cosas distintas.
 *
 *   corregir  el dato es imposible o se contradice: no se publica así
 *   revisar   es raro, pero puede ser cierto: quien publica lo confirma y dice por qué
 *
 * Nunca cambia un dato, no rechaza por falta de información (eso lo hace el formulario) y no compara con el mercado: eso es de la
 * revisión del valor por m² (CommercialPriceReview).
 */
final class PropertyChecks
{
  public const FIX = 'corregir';
  public const CONFIRM = 'revisar';

  /** @var array<string,mixed>|null */
  private static ?array $rules = null;
  /** @var list<array{codigo:string,nivel:string,campos:list<string>,texto:string,ayuda:string,valor:string,fragmento:string}> */
  private array $found = [];

  /** @return array<string,mixed> */
  public static function rules(): array
  {
    return self::$rules ??= json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/resources/inmuebles/revision-formulario.json'), true, 32, JSON_THROW_ON_ERROR);
  }

  /**
   * Los datos del formulario, o los guardados (savedValues), con un solo nombre y ya leídos como números.
   * @param array<string,mixed> $input
   * @return array<string,mixed>
   */
  public static function read(array $input): array
  {
    $data = CommercialPropertyEntryService::derived($input);
    foreach (CommercialPropertyEntryService::definition()['fields'] as $field) if (!CommercialPropertyEntryService::visible($field, $data)) $data[$field['name']] = '';
    $text = static function (string $key) use ($data): string {
      $value = $data[$key] ?? '';
      if (is_array($value)) $value = $value === [] ? '' : reset($value);
      return is_scalar($value) ? trim((string) $value) : '';
    };
    $list = static fn(string $key): array => array_values(array_filter(array_map(static fn($item): string => is_scalar($item) ? trim((string) $item) : '', (array) ($data[$key] ?? [])), static fn(string $item): bool => $item !== ''));
    $number = static fn(string $key): float => MarketStatsService::number($text($key));
    $money = static fn(string $key): float => (float) preg_replace('/\D+/', '', (string) preg_replace('/^(\d+)[.,]\d{1,2}$/', '$1', $text($key)));
    return [
      'tipo' => trim((string) ($data['tipo_inmueble_1'] ?? '')), 'oferta' => mb_strtolower((string) ($data['tipo_oferta_1'] ?? ''), 'UTF-8'), 'destinacion' => trim((string) ($data['destinacion_1'] ?? '')),
      'rph' => $text('pertenece_regimen') === 'Si', 'construida' => $number('area_construida'), 'privada' => $number('area_privada'), 'terreno' => $number('area_terreno'),
      'arriendo' => $money('precio_arriendo'), 'venta' => $money('precio_venta'), 'admin' => $money('precio_administracion'), 'iva' => $text('responsable_iva') === 'Si',
      'incluida' => is_scalar($input['dt_administracion_incluida'] ?? null) ? (string) $input['dt_administracion_incluida'] : '',
      'estrato' => $text('estrato'), 'habitaciones' => $text('habitaciones'), 'banos' => $text('banos'), 'parqueadero' => $text('tiene_parqueadero'), 'parqueaderos' => $text('parqueaderos'),
      'vigilancia' => $text('tiene_vigilancia'), 'deposito' => $text('tiene_deposito'), 'amoblado' => $text('amoblado'), 'antiguedad' => $text('antiguedad_inmueble'), 'ano' => (int) $text('ano_construccion'), 'avaluo' => $money('avaluo_catastral'),
      'matricula' => $text('matricula_inmobiliaria'), 'barrio' => $text('barrio'), 'ciudad' => $text('ciudad'), 'direccion' => $text('direccion_fisica'), 'latitud' => $text('latitud'), 'longitud' => $text('longitud'),
      'ascensor' => is_scalar($input['dt_ascensor'] ?? null) ? (string) $input['dt_ascensor'] : '', 'acceso_carga' => is_scalar($input['dt_acceso_carga'] ?? null) ? (string) $input['dt_acceso_carga'] : '',
      'caracteristicas' => array_merge($list('interiores'), $list('exteriores'), $list('zonas_sociales')),
      'titulo' => PropertyTextReader::clean($text('titulo')), 'descripcion' => PropertyTextReader::clean($text('descripcion')),
    ];
  }

  /**
   * @param array<string,mixed> $data read()
   * @param array{antes?:array<string,mixed>,iguales?:list<array{codigo:string,motivo:string,estado:string}>,punto?:array{fuera:bool,km:float,barrio:string},barrios?:list<string>} $context
   * @return list<array{codigo:string,nivel:string,campos:list<string>,texto:string,ayuda:string,valor:string,fragmento:string}>
   */
  public static function evaluate(array $data, array $context = []): array
  {
    $check = new self();
    $check->areas($data, $context['antes'] ?? []);
    $check->prices($data, $context['antes'] ?? []);
    $check->details($data);
    $check->identity($data, $context);
    $check->features($data);
    $check->text($data, $context['barrios'] ?? []);
    return $check->found;
  }

  /** El área con la que se calcula el valor por m². @param array<string,mixed> $data @return array{0:float,1:string,2:string} valor, campo y nombre */
  public static function usedArea(array $data): array
  {
    if (PropertyTypeData::hasLand((string) $data['tipo'])) return [$data['terreno'], 'area_terreno', 'Área del terreno'];
    if ($data['rph'] && $data['privada'] > 0) return [$data['privada'], 'area_privada', 'Área privada'];
    return [$data['construida'], 'area_construida', 'Área construida'];
  }

  /**
   * Lo que se va a publicar, para leerlo antes de seguir: área usada, valor por m², precio en letras y qué suma el arriendo.
   * @param array<string,mixed> $data
   * @return list<array{titulo:string,texto:string}>
   */
  public static function summary(array $data): array
  {
    [$area, , $name] = self::usedArea($data);
    // En una finca el precio se compara con el sector por lo construido (MarketStatsService::area): se dice ese mismo valor.
    if ($data['tipo'] === 'Finca' && !($data['rph'] && $data['privada'] > 0)) [$area, $name] = [$data['construida'], 'Área construida'];
    $out = [];
    $money = static fn(float $value): string => '$ ' . number_format($value, 0, ',', '.');
    foreach (['arriendo' => 'Arriendo', 'venta' => 'Venta'] as $line => $label) {
      if ($data[$line] <= 0) continue;
      $out[] = ['titulo' => $label . ': ' . $money($data[$line]), 'texto' => ucfirst(MoneyWords::pesos($data[$line])) . ($line === 'arriendo' ? ' al mes' : '') . ($area > 0 ? '. ' . $money($data[$line] / $area) . ' por m² (' . mb_strtolower($name, 'UTF-8') . ': ' . PropertyTypeData::measure($area) . ' m²)' : '') . '.'];
    }
    if ($data['arriendo'] > 0 && ($data['admin'] > 0 || $data['iva'])) {
      $included = $data['incluida'] === 'Si' && $data['admin'] > 0 && $data['admin'] < $data['arriendo'];
      $base = $included ? $data['arriendo'] - $data['admin'] : $data['arriendo'];
      $tax = $data['iva'] ? round($base * 0.19) : 0.0;
      $parts = ['canon ' . $money($base)];
      if ($data['admin'] > 0) $parts[] = 'administración ' . $money($data['admin']);
      if ($tax > 0) $parts[] = 'IVA ' . $money($tax);
      $out[] = ['titulo' => 'Paga al mes: ' . $money($base + $data['admin'] + $tax), 'texto' => ucfirst(implode(' + ', $parts)) . '.' . ($included ? ' La administración ya venía dentro del canon: no se suma dos veces.' : '') . ($tax > 0 ? ' El IVA es sobre el canon, si el arriendo lo causa.' : '')];
    }
    return $out;
  }

  /** @param list<string> $fields */
  private function add(string $code, string $level, array $fields, string $text, string $help, string $value, string $quote = ''): void
  {
    $this->found[] = ['codigo' => $code, 'nivel' => $level, 'campos' => $fields, 'texto' => $text, 'ayuda' => $help, 'valor' => $value, 'fragmento' => $quote];
  }

  /** @param array<string,mixed> $data @param array<string,mixed> $before */
  private function areas(array $data, array $before): void
  {
    $m2 = static fn(float $value): string => PropertyTypeData::measure($value) . ' m²';
    [$area, $field, $name] = self::usedArea($data);
    $range = self::rules()['rangos'][$data['tipo']]['area'] ?? null;
    if ($area > 0 && $range !== null && ($area < $range[0] || $area > $range[1])) {
      $this->add('area_rara', self::CONFIRM, [$field], $name . ' de ' . $m2($area) . ': es raro para ' . self::article($data['tipo']) . '.', $area < $range[0] ? 'Revisa si está en hectáreas, si falta un cero o si el punto quedó como decimal.' : 'Revisa si sobra un cero o si faltó la coma decimal.', $m2($area));
    }
    if ($data['tipo'] !== 'Lote' && $data['construida'] > 0 && $data['privada'] > $data['construida']) {
      $this->add('privada_mayor', self::CONFIRM, ['area_privada', 'area_construida'], 'El área privada (' . $m2($data['privada']) . ') es mayor que la construida (' . $m2($data['construida']) . ').', 'Si el valor por m² se calcula con la medida equivocada, el inmueble parece más barato o más caro. Mira la escritura.', $m2($data['privada']) . ' / ' . $m2($data['construida']));
    }
    foreach (['construida' => ['area_construida', 'construida'], 'privada' => ['area_privada', 'privada'], 'terreno' => ['area_terreno', 'de terreno']] as $key => [$name, $label]) {
      $old = (float) ($before[$key] ?? 0);
      if ($old <= 0 || $data[$key] <= 0) continue;
      if (self::jump($old, $data[$key], (float) self::rules()['cambio_area'])) $this->add('cambio_area_' . $key, self::CONFIRM, [$name], 'El área ' . $label . ' pasa de ' . $m2($old) . ' a ' . $m2($data[$key]) . '.', 'Es un cambio grande: revisa los ceros y la coma.', $m2($old) . ' > ' . $m2($data[$key]));
    }
  }

  /** @param array<string,mixed> $data @param array<string,mixed> $before */
  private function prices(array $data, array $before): void
  {
    $money = static fn(float $value): string => '$ ' . number_format($value, 0, ',', '.');
    $rent = $data['arriendo'];
    $sale = $data['venta'];
    $limits = self::rules()['rangos'][$data['tipo']] ?? null;
    if ($rent > 0 && $sale > 0 && $rent >= $sale) {
      $this->add('precios_invertidos', self::FIX, ['precio_arriendo', 'precio_venta'], 'El arriendo (' . $money($rent) . ') no puede ser igual o mayor que la venta (' . $money($sale) . ').', 'Puede que estén al revés o que se copiara el mismo valor en los dos.', $money($rent) . ' / ' . $money($sale));
    } else {
      foreach (['arriendo' => ['precio_arriendo', 'arriendo', $rent], 'venta' => ['precio_venta', 'venta', $sale]] as $line => [$field, $label, $price]) {
        if ($price <= 0 || $limits === null) continue;
        [$low, $high] = $limits[$line];
        if ($price >= $low && $price <= $high) continue;
        $help = $line === 'arriendo' && $price > $high ? 'Parece un precio de venta, o sobra un cero.' : ($line === 'venta' && $price < $low ? 'Parece un arriendo, o faltan ceros.' : ($price < $low ? 'Revisa si faltan ceros.' : 'Revisa si sobra un cero.'));
        $this->add('precio_raro_' . $line, self::CONFIRM, [$field], 'El precio de ' . $label . ' (' . $money($price) . ') es raro para ' . self::article($data['tipo']) . '.', $help, $money($price));
      }
      [$few, $many] = self::rules()['venta_entre_canon'];
      if ($rent > 0 && $sale > 0 && ($sale / $rent < $few || $sale / $rent > $many)) $this->add('mixto_no_cuadra', self::CONFIRM, ['precio_arriendo', 'precio_venta'], 'La venta (' . $money($sale) . ') es ' . number_format($sale / $rent, 0, ',', '.') . ' veces el arriendo (' . $money($rent) . ').', 'Lo normal es entre 100 y 400 veces. Revisa los ceros de los dos precios.', $money($rent) . ' / ' . $money($sale));
    }
    foreach (['arriendo' => ['precio_arriendo', 'El arriendo'], 'venta' => ['precio_venta', 'La venta']] as $line => [$field, $label]) {
      $old = (float) ($before[$line] ?? 0);
      if ($old > 0 && $data[$line] > 0 && self::jump($old, $data[$line], (float) self::rules()['cambio_precio'])) $this->add('cambio_precio_' . $line, self::CONFIRM, [$field], $label . ' pasa de ' . $money($old) . ' a ' . $money($data[$line]) . '.', 'Es un cambio grande: revisa los ceros.', $money($old) . ' > ' . $money($data[$line]));
    }
    if ($rent > 0 && $data['admin'] >= $rent) $this->add('admin_mayor', self::CONFIRM, ['precio_administracion'], 'La administración (' . $money($data['admin']) . ') es igual o mayor que el arriendo (' . $money($rent) . ').', 'Revisa que no estén al revés ni con un cero de más.', $money($data['admin']) . ' / ' . $money($rent));
    if ($data['avaluo'] > 0 && $sale > 0 && $data['avaluo'] >= $sale) $this->add('avaluo_mayor', self::CONFIRM, ['avaluo_catastral', 'precio_venta'], 'El avalúo catastral (' . $money($data['avaluo']) . ') es igual o mayor que el precio de venta (' . $money($sale) . ').', 'El avalúo es el del predial, no el precio que se pide.', $money($data['avaluo']) . ' / ' . $money($sale));
  }

  /** @param array<string,mixed> $data */
  private function details(array $data): void
  {
    $home = in_array($data['tipo'], ['Apartamento', 'Apartaestudio', 'Casa', 'Casa lote'], true) && !str_starts_with(mb_strtolower($data['destinacion'], 'UTF-8'), 'comerci');
    if ($home && $data['estrato'] !== '' && mb_strtolower($data['destinacion'], 'UTF-8') === 'vivienda' && mb_strtolower($data['estrato'], 'UTF-8') === 'comercial') $this->add('estrato_uso', self::CONFIRM, ['estrato', 'destinacion'], 'Es vivienda y el estrato dice Comercial.', 'La vivienda lleva estrato de 1 a 6. Mira un recibo de servicios.', 'Vivienda / Comercial');
    foreach (['habitaciones' => 'Habitaciones', 'banos' => 'Baños', 'parqueaderos' => 'Parqueaderos'] as $field => $label) {
      if ($data[$field] === '') continue;
      if (preg_match('/^\d+$/', $data[$field]) !== 1) $this->add('entero_' . $field, self::FIX, [$field], $label . ' debe ser un número entero.', 'Escribe solo la cantidad.', $data[$field]);
    }
    if ($home && $data['habitaciones'] !== '' && (int) $data['habitaciones'] === 0 && $data['tipo'] !== 'Apartaestudio') $this->add('sin_habitaciones', self::CONFIRM, ['habitaciones'], 'Dice que no tiene habitaciones.', 'Si no lo sabes, pregúntalo antes de publicar.', '0');
    if ($home && $data['banos'] !== '' && (int) $data['banos'] === 0) $this->add('sin_banos', self::CONFIRM, ['banos'], 'Dice que no tiene baños.', 'Si no lo sabes, pregúntalo antes de publicar.', '0');
    foreach (['habitaciones' => 15, 'banos' => 15] as $field => $most) if ($home && (int) $data[$field] > $most) $this->add('muchos_' . $field, self::CONFIRM, [$field], ($field === 'banos' ? 'Tiene ' . $data[$field] . ' baños.' : 'Tiene ' . $data[$field] . ' habitaciones.'), 'Es mucho para una vivienda: revisa el número.', $data[$field]);
    if ($data['parqueadero'] === 'Si' && $data['parqueaderos'] !== '' && (int) $data['parqueaderos'] === 0) $this->add('parqueadero_cero', self::FIX, ['parqueaderos', 'tiene_parqueadero'], 'Dice que tiene parqueadero y la cantidad es 0.', 'Escribe cuántos tiene o marca que no tiene.', '0');
    if ($data['ano'] > 0 && preg_match_all('/\d+/', $data['antiguedad'], $found) >= 1) {
      $years = (int) date('Y') - $data['ano'];
      $from = (int) $found[0][0];
      $to = isset($found[0][1]) ? (int) $found[0][1] : (preg_match('/m[aá]s|mayor/iu', $data['antiguedad']) === 1 ? 500 : $from);
      if (preg_match('/menos|menor/iu', $data['antiguedad']) === 1) [$from, $to] = [0, $from];
      if ($years < $from - 1 || $years > $to + 1) $this->add('antiguedad', self::CONFIRM, ['antiguedad_inmueble', 'ano_construccion'], 'Es de ' . $data['ano'] . ' (' . $years . ' años) y la antigüedad dice «' . $data['antiguedad'] . '».', 'Las dos salen de la misma fecha: corrige la que esté mal.', $data['ano'] . ' / ' . $data['antiguedad']);
    }
  }

  /** @param array<string,mixed> $data @param array<string,mixed> $context */
  private function identity(array $data, array $context): void
  {
    foreach ($context['iguales'] ?? [] as $same) $this->add('repetido_' . $same['motivo'], self::CONFIRM, [$same['motivo'] === 'matricula' ? 'matricula_inmobiliaria' : 'direccion_fisica'],
      ($same['motivo'] === 'matricula' ? 'La matrícula ya está en el #' : 'La dirección ya está en el #') . $same['codigo'] . ($same['estado'] !== '' ? ' (' . $same['estado'] . ')' : '') . '.', 'Si es el mismo inmueble, usa ese código. Si es otra unidad del mismo edificio, dilo aquí.', $same['codigo']);
    $point = $context['punto'] ?? null;
    if ($point === null) return;
    if ($point['fuera']) $this->add('punto_invalido', self::FIX, ['latitud', 'longitud'], 'El punto del mapa no está en la región.', 'Copia otra vez las coordenadas del mapa: la latitud empieza por 10 y la longitud por -75.', $data['latitud'] . ', ' . $data['longitud']);
    elseif ($point['km'] > (float) self::rules()['lejos_km']) $this->add('punto_lejos', self::CONFIRM, ['latitud', 'longitud', 'barrio'], 'El punto del mapa queda a ' . number_format($point['km'], 1, ',', '.') . ' km de ' . $data['barrio'] . ($point['barrio'] !== '' ? ', en ' . $point['barrio'] : '') . '.', 'Corrige el barrio o el punto: los clientes lo buscan en el mapa.', $data['latitud'] . ', ' . $data['longitud'] . ' / ' . $data['barrio']);
  }

  /** @param array<string,mixed> $data */
  private function features(array $data): void
  {
    $names = ['parqueadero' => ['tiene_parqueadero', 'parqueadero'], 'vigilancia' => ['tiene_vigilancia', 'vigilancia'], 'deposito' => ['tiene_deposito', 'depósito'], 'ascensor' => ['dt_ascensor', 'ascensor'], 'acceso_carga' => ['dt_acceso_carga', 'entrada para camiones']];
    foreach (self::rules()['caracteristicas'] as $key => $features) {
      $marked = array_values(array_intersect($data['caracteristicas'], $features));
      if ($data[$key] !== 'No' || $marked === []) continue;
      $this->add('caracteristica_' . $key, self::CONFIRM, [$names[$key][0]], 'Dice que no tiene ' . $names[$key][1] . ' y en Características está marcado «' . $marked[0] . '».', 'Corrige el que esté mal. Lo que es del edificio y no del inmueble, dilo aquí.', $marked[0]);
    }
  }

  /** @param array<string,mixed> $data @param list<string> $barrios Nombres de los otros barrios de la ciudad */
  private function text(array $data, array $barrios): void
  {
    $text = trim($data['titulo'] . '. ' . $data['descripcion'], '. ');
    if ($text === '') return;
    $where = static fn(string $quote): array => $quote !== '' && str_contains($data['titulo'], $quote) ? ['titulo'] : ['descripcion'];
    $say = function (string $code, string $quote, string $text, string $help) use ($where): void { $this->add($code, self::CONFIRM, $where($quote), $text, $help, $quote, $quote); };
    $fix = 'Corrige el texto o el dato: el cliente ve los dos.';

    $rent = str_contains($data['oferta'], 'arriendo');
    $sale = str_contains($data['oferta'], 'venta');
    if ($data['oferta'] !== '') {
      if (!$sale && ($quote = PropertyTextReader::find($text, '/\b(se vende|en venta|para la venta|vendo)\b/')) !== '') $say('texto_negocio', $quote, 'El texto dice «' . $quote . '» y el inmueble es solo para arriendo.', $fix);
      if (!$rent && ($quote = PropertyTextReader::find($text, '/\b(se arrienda|se alquila|en alquiler|arriendo hermos[oa]|para arrendar)\b/')) !== '') $say('texto_negocio', $quote, 'El texto dice «' . $quote . '» y el inmueble es solo para venta.', $fix);
    }
    $areas = PropertyTextReader::areas($text);
    $known = array_filter([$data['construida'], $data['privada'], $data['terreno']]);
    $matches = static fn(float $value, array $list, float $slack): bool => array_filter($list, static fn(float $item): bool => abs($item - $value) <= max(1.0, $item * $slack)) !== [];
    if ($areas !== [] && $known !== [] && array_filter($areas, static fn(array $area): bool => $matches($area['valor'], $known, 0.02)) === []) {
      // Con una sola medida grande se sabe de qué habla; las chicas suelen ser de un cuarto o una terraza.
      $largest = array_reduce($areas, static fn(?array $most, array $area): array => $most === null || $area['valor'] > $most['valor'] ? $area : $most);
      if ($largest['valor'] > max($known) * 0.5) $say('texto_area', $largest['texto'], 'El texto dice «' . $largest['texto'] . '» y la ficha, ' . PropertyTypeData::measure(max($known)) . ' m².', $fix);
    }
    $prices = array_filter([$data['arriendo'], $data['venta'], $data['admin'], $data['arriendo'] + $data['admin'], round($data['arriendo'] * 1.19), round($data['arriendo'] * 1.19) + $data['admin']]);
    foreach (PropertyTextReader::amounts($text) as $amount) {
      if ($amount['valor'] < 100000 || $prices === [] || $matches($amount['valor'], $prices, 0.01)) continue;
      $say('texto_precio', $amount['texto'], 'El texto dice «' . $amount['texto'] . '» y no es ninguno de los precios de la ficha.', $fix);
      break;
    }
    foreach (['habitaciones' => ['habitaciones', 'habitaciones?|alcobas?|dormitorios?|recamaras?', 'habitaciones'], 'banos' => ['banos', 'banos?', 'baños']] as $key => [$field, $words, $label]) {
      if ($data[$field] === '' || preg_match('/^\d+$/', $data[$field]) !== 1) continue;
      $counts = PropertyTextReader::counts($text, $words);
      $most = array_reduce($counts, static fn(?array $most, array $count): array => $most === null || $count['valor'] > $most['valor'] ? $count : $most);
      if ($most === null || $most['valor'] < 2) continue;
      $said = (int) $data[$field];
      // «3 habitaciones + servicio» puede ser 4 en la ficha, y en una casa con varios apartamentos las cuentas se reparten: si la
      // ficha dice más, solo se pregunta cuando el texto habla de una sola cuenta.
      $extra = PropertyTextReader::find($text, '/\b(servicio|social|auxiliar|y medio|visitas?)\b/') !== '' ? 1 : 0;
      $split = count($counts) > 1 || PropertyTextReader::find($text, '/\b(cada un[oa]|segund[oa] (piso|planta|nivel|vivienda)|(apartamento|apto|piso) \d|primer piso|adicional(es)?|apartamentos|apartaestudios?)\b/') !== '';
      if ($most['valor'] > $said || (!$split && $said > $most['valor'] + $extra)) $say('texto_' . $key, $most['texto'], 'El texto dice «' . $most['texto'] . '» y la ficha, ' . $data[$field] . ' ' . $label . '.', $fix);
    }
    if ($data['amoblado'] === 'Si' && ($quote = PropertyTextReader::find($text, '/\b(sin amoblar|no amoblad[oa]|sin muebles)\b/')) !== '') $say('texto_amoblado', $quote, 'El texto dice «' . $quote . '» y la ficha, que es amoblado.', $fix);
    if ($data['amoblado'] === 'No' && PropertyTextReader::find($text, '/\b(sin amoblar|no amoblad[oa]|semi ?amoblad[oa]|amoblad[oa] o sin|opcion|posibilidad)\b/') === '' && ($quote = PropertyTextReader::find($text, '/\b(totalmente amoblad[oa]|amoblad[oa])\b/')) !== '') $say('texto_amoblado', $quote, 'El texto dice «' . $quote . '» y la ficha, que no es amoblado.', $fix);
    if ($data['parqueadero'] === 'Si' && ($quote = PropertyTextReader::find($text, '/\b(sin parqueadero|no (tiene|cuenta con) parqueadero)\b/')) !== '') $say('texto_parqueadero', $quote, 'El texto dice «' . $quote . '» y la ficha, que sí tiene.', $fix);
    // En el título: la descripción nombra barrios vecinos con razón.
    $title = ' ' . \SCM\Commercial\Tools\PropertyMapService::normalize($data['titulo']) . ' ';
    $own = \SCM\Commercial\Tools\PropertyMapService::normalize($data['barrio']);
    if ($data['titulo'] !== '' && $own !== '' && !str_contains($title, ' ' . $own . ' ')) {
      foreach ($barrios as $name) {
        $key = \SCM\Commercial\Tools\PropertyMapService::normalize($name);
        if (strlen($key) < 5 || $key === $own || str_contains($own, $key) || str_contains($key, $own) || !str_contains($title, ' ' . $key . ' ')) continue;
        $this->add('titulo_barrio', self::CONFIRM, ['titulo', 'barrio'], 'El título dice «' . $name . '» y el barrio es ' . $data['barrio'] . '.', $fix, $name, $name);
        break;
      }
    }
  }

  private static function jump(float $old, float $new, float $times): bool
  {
    return $new >= $old * $times || $new <= $old / $times;
  }

  /** «un apartamento», «una casa». */
  private static function article(string $type): string
  {
    $type = mb_strtolower(trim($type), 'UTF-8');
    return (preg_match('/^(casa|bodega|oficina|finca|habitaci|clínica|cabaña|parcela|suite)/u', $type) === 1 ? 'una ' : 'un ') . $type;
  }
}
