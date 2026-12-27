<?php

declare(strict_types=1);

namespace SCM\Commercial\PropertyData;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Tools\MarketStatsService;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\PropertyIdentity;

/**
 * Los datos que la ficha no guarda y que cambian según el tipo de inmueble (SKC 3.1.9.5): qué terreno corresponde al precio de
 * un lote (wp_scm_property_land) y frente, altura, entrada de camiones, ascensor y administración incluida
 * (wp_scm_property_type_data). Lo demás sigue en su campo de siempre: aquí no se repite.
 *
 * Las dos tablas solo agregan filas y vale la última: así queda qué decía antes, quién lo cambió y cuándo. Solo avisa: no frena
 * publicar ni retira inmuebles. Reportes las lee (backend/DatosPorTipo.php): un cambio de columnas va en los dos.
 */
final class PropertyTypeData
{
  public const ACTION = 'terreno_validar';
  public const SUBVIEW = 'datos_tipo';
  public const GROUPS = ['terreno' => 'Terreno por validar', 'datos' => 'Faltan datos', 'completos' => 'Completos', 'todos' => 'Todos'];
  /** Con qué se sabe la medida. Lo que solo dijo alguien no alcanza para validarla. */
  public const SOURCES = ['escritura' => 'Escritura', 'certificado_tradicion' => 'Certificado de tradición y libertad', 'catastro' => 'Predial o catastro', 'plano' => 'Plano o levantamiento', 'propietario' => 'Lo dijo el propietario'];
  private const NOT_PROOF = ['', 'propietario'];
  public const MAX_NOTE = 300;
  private const MAX_AREA = 100000000;
  private const MAX_ROWS = 100;

  /** @var array<string,mixed>|null */
  private static ?array $rules = null;
  private bool $ready = false;

  public function __construct(private Database $db) {}

  public static function enabled(Settings $settings, string $employee): bool
  {
    return ModuleActivation::includes($employee, ModuleActivation::scope($settings, ModuleActivation::PROPERTY_DATA));
  }

  /** @return array<string,mixed> */
  public static function rules(): array
  {
    return self::$rules ??= json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/resources/inmuebles/datos-por-tipo.json'), true, 32, JSON_THROW_ON_ERROR);
  }

  /** Lo que se pregunta aparte para ese tipo. @return array<string,array<string,mixed>> campo => su regla */
  public static function fields(string $type, bool $rent, bool $fee): array
  {
    $asked = (array) (self::rules()['tipos'][trim($type)] ?? []);
    if ($rent && $fee) $asked[] = 'administracion_incluida';
    return array_filter(self::rules()['campos'], static fn(string $field): bool => in_array($field, $asked, true), ARRAY_FILTER_USE_KEY);
  }

  public static function hasLand(string $type): bool
  {
    return in_array('terreno', (array) (self::rules()['tipos'][trim($type)] ?? []), true);
  }

  // ------------------------------------------------------------ Lectura

  /** Las líneas que ofrece y su precio. @param array<string,mixed> $property @return array<string,float> */
  public static function prices(array $property): array
  {
    $offer = mb_strtolower((string) ($property['tipo_negocio'] ?? ''), 'UTF-8');
    $out = [];
    if (str_contains($offer, 'arriendo')) $out['arriendo'] = self::money($property['precio_arriendo'] ?? '');
    if (str_contains($offer, 'venta')) $out['venta'] = self::money($property['precio_venta'] ?? '');
    return $out;
  }

  /** @param list<string> $codes @return array<string,list<array<string,mixed>>> código => filas, de la más vieja a la más nueva */
  public function landRows(array $codes = []): array
  {
    $this->install();
    $out = [];
    foreach ($this->rows($this->land(), $codes) as $row) $out[(string) $row['codigo']][] = $row;
    return $out;
  }

  /** @param list<string> $codes @return array<string,array<string,array<string,mixed>>> código => campo => su última fila */
  public function values(array $codes = []): array
  {
    $this->install();
    $out = [];
    foreach ($this->rows($this->data(), $codes) as $row) $out[(string) $row['codigo']][(string) $row['campo']] = $row;
    return $out;
  }

  /** Los lotes que van en el conjunto de otro, según la última fila de cada uno. @param array<string,list<array<string,mixed>>> $land @return array<string,string> código => el que los lleva */
  public static function sets(array $land): array
  {
    $out = [];
    foreach ($land as $code => $rows) {
      $latest = [];
      foreach ($rows as $row) $latest[(string) $row['operacion']] = $row;
      foreach ($latest as $row) if ((string) $row['alcance'] === 'conjunto') foreach (self::codes((string) $row['codigos']) as $other) if ($other !== (string) $code) $out[$other] = (string) $code;
    }
    return $out;
  }

  /**
   * Cómo va un inmueble: su terreno y lo que le falta según su tipo.
   * @param array<string,mixed> $property Fila de jet_cct_inmuebles, con piso
   * @param list<array<string,mixed>> $land @param array<string,array<string,mixed>> $values
   * @return array{terreno:?array<string,mixed>,falta:array<string,string>,datos:array<string,string>}
   */
  public static function status(array $property, array $land, array $values, string $inSetOf = ''): array
  {
    $type = trim((string) ($property['tipo_inmueble'] ?? ''));
    $prices = self::prices($property);
    $asked = (array) (self::rules()['tipos'][$type] ?? []);
    $home = !str_contains(mb_strtolower((string) ($property['destinacion'] ?? ''), 'UTF-8'), 'comerci');
    $missing = $data = [];
    $state = null;
    if (in_array('terreno', $asked, true)) {
      $state = LandState::resolve(MarketStatsService::number($property['area_terreno'] ?? '') ?: null, $prices, $land, $inSetOf);
      // Con porciones distintas y las dos comprobadas no falta nada, aunque la superficie común siga sin validar.
      $pending = array_filter($state['lineas'], static fn(array $line): bool => !in_array($line['estado'], ['validado', 'en_conjunto'], true));
      if ($pending !== []) $missing['terreno'] = LandState::STATES[$state['estado'] === 'distinto_por_operacion' ? reset($pending)['estado'] : $state['estado']];
    }
    foreach (['barrio' => 'Barrio', 'estrato' => 'Estrato', 'destinacion' => 'Destinación'] as $field => $label) if (trim((string) ($property[$field] ?? '')) === '') $missing[$field] = $label;
    foreach ($prices as $line => $price) if ($price <= 0) $missing['precio_' . $line] = $line === 'arriendo' ? 'Canon' : 'Precio de venta';
    foreach (self::rules()['ficha'] as $field => $label) {
      if (!in_array($field, $asked, true) || (!$home && in_array($field, self::rules()['solo_vivienda'], true) && $type !== 'Hotel')) continue;
      $raw = trim((string) ($property[$field] ?? ''));
      // «No» y 0 son respuestas; vacío no.
      if ($raw === '' || $raw === 'a:0:{}') $missing[$field] = $label;
    }
    foreach (self::fields($type, isset($prices['arriendo']), self::money($property['precio_admin'] ?? '') > 0) as $field => $rule) {
      $row = $values[$field] ?? null;
      $value = $row === null ? '' : (string) $row['valor'];
      if ($value === '' && self::marked($property, $field)) $value = 'Si';
      if ($value === '') $missing[$field] = (string) $rule['nombre'];
      else $data[$field] = self::label($rule, $value, (string) ($row['motivo'] ?? ''));
    }
    $built = MarketStatsService::number($property['area_construida'] ?? '');
    if ($type !== 'Lote' && $built <= 0) $missing['area_construida'] = 'Área construida';
    if ($type !== 'Lote' && $built > 0 && MarketStatsService::number($property['area_privada'] ?? '') > $built) $missing['area_privada'] = 'El área privada es mayor que la construida';
    return ['terreno' => $state, 'falta' => $missing, 'datos' => $data];
  }

  /** El ascensor o la entrada de camiones marcados en las características son una respuesta; no marcarlos no quiere decir que no haya. @param array<string,mixed> $property */
  private static function marked(array $property, string $field): bool
  {
    $pattern = ['ascensor' => '/ascensor/i', 'acceso_carga' => '/acceso para (camiones|tractomulas)/i'][$field] ?? null;
    return $pattern !== null && preg_match($pattern, ($property['interiores'] ?? '') . ' ' . ($property['exteriores'] ?? '') . ' ' . ($property['zonas_sociales'] ?? '')) === 1;
  }

  /** @param array<string,mixed> $rule */
  public static function label(array $rule, string $value, string $reason = ''): string
  {
    if ($value === 'no_aplica') return $rule['nombre'] . ': no aplica' . ($reason !== '' ? ' (' . $reason . ')' : '');
    return $rule['nombre'] . ': ' . ($rule['tipo'] === 'medida' ? self::measure((float) $value) . ' m' : ($value === 'Si' ? 'Sí' : 'No'));
  }

  public static function measure(float $value): string
  {
    return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
  }

  /**
   * Inmuebles públicos con lo que les falta. Sin alcance de equipo, solo los de esa persona.
   * @param array<string,mixed> $filters grupo_dato, tipo_dato, campo_dato, busqueda, id_funcionario
   * @return array{rows:list<array<string,mixed>>,total:int,counts:array<string,int>,grupo:string,campos:array<string,int>}
   */
  public function listing(array $filters, string $employee, bool $team): array
  {
    $text = static fn(string $key): string => mb_substr(trim(strip_tags(is_scalar($filters[$key] ?? null) ? (string) $filters[$key] : '')), 0, 80);
    $group = isset(self::GROUPS[$text('grupo_dato')]) ? $text('grupo_dato') : 'terreno';
    $counts = array_fill_keys(array_keys(self::GROUPS), 0);
    $person = $team ? $text('id_funcionario') : trim($employee);
    if (!$team && $person === '') return ['rows' => [], 'total' => 0, 'counts' => $counts, 'grupo' => $group, 'campos' => []];
    $needle = mb_strtolower(ltrim($text('busqueda'), '#'), 'UTF-8');
    $land = $this->landRows();
    $values = $this->values();
    $sets = self::sets($land);
    $rows = $fields = [];
    foreach ($this->properties() as $property) {
      $code = (string) $property['codigo'];
      if ($person !== '' && trim((string) $property['id_funcionario']) !== $person) continue;
      if ($text('tipo_dato') !== '' && trim((string) $property['tipo_inmueble']) !== $text('tipo_dato')) continue;
      if ($needle !== '' && $code !== $needle && !str_contains(mb_strtolower($property['barrio'] . ' ' . $property['tipo_inmueble'], 'UTF-8'), $needle)) continue;
      $status = self::status($property, $land[$code] ?? [], $values[$code] ?? [], $sets[$code] ?? '');
      $in = ['terreno' => isset($status['falta']['terreno']), 'datos' => array_diff_key($status['falta'], ['terreno' => true]) !== [], 'completos' => $status['falta'] === [], 'todos' => true];
      foreach ($in as $key => $inside) if ($inside) $counts[$key]++;
      if ($group === 'datos') foreach (array_diff_key($status['falta'], ['terreno' => true]) as $field => $label) $fields[$field] = ($fields[$field] ?? 0) + 1;
      if (!$in[$group] || ($group === 'datos' && $text('campo_dato') !== '' && !isset($status['falta'][$text('campo_dato')]))) continue;
      $rows[] = $status + ['codigo' => $code, 'tipo' => trim((string) $property['tipo_inmueble']), 'barrio' => trim((string) $property['barrio']), 'negocio' => trim((string) $property['tipo_negocio']), 'area' => MarketStatsService::number($property['area_terreno'] ?? ''),
        'precios' => self::prices($property), 'id_funcionario' => trim((string) $property['id_funcionario']), 'conjunto_de' => $sets[$code] ?? ''];
    }
    // Primero los lotes sin área; después, por código.
    usort($rows, static fn(array $a, array $b): int => [($a['terreno']['estado'] ?? '') !== 'sin_superficie', (int) $a['codigo']] <=> [($b['terreno']['estado'] ?? '') !== 'sin_superficie', (int) $b['codigo']]);
    arsort($fields);
    return ['rows' => array_slice($rows, 0, self::MAX_ROWS), 'total' => count($rows), 'counts' => $counts, 'grupo' => $group, 'campos' => $fields];
  }

  /** Cuántos terrenos hay por validar, para el menú. */
  public function pendingCount(string $employee, bool $team): ?int
  {
    try {
      return $this->listing([], $employee, $team)['counts']['terreno'];
    } catch (\Throwable $error) {
      error_log('[datos-por-tipo] ' . $error->getMessage());
      return null;
    }
  }

  /** Lo que necesita la ventana de un inmueble. @return array<string,mixed> */
  public function detail(string $code, string $employee, bool $team): array
  {
    $property = $this->property($code, $employee, $team);
    $code = (string) $property['codigo'];
    $land = $this->landRows();
    return self::status($property, $land[$code] ?? [], $values = $this->values([$code])[$code] ?? [], $set = self::sets($land)[$code] ?? '')
      + ['inmueble' => $property, 'precios' => self::prices($property), 'filas' => $land[$code] ?? [], 'valores' => $values, 'conjunto_de' => $set, 'version' => $this->version($code), 'area' => MarketStatsService::number($property['area_terreno'] ?? '')];
  }

  // ------------------------------------------------------------ Guardar

  /**
   * Desde la ventana de la lista: el terreno (dicho o validado) y los datos del tipo.
   * @param array<string,mixed> $input
   * @return array{message:string}
   */
  public function save(string $code, array $input, string $employee, bool $team, bool $canValidate, int $now): array
  {
    if (trim($employee) === '') throw new CommercialSignAccessDenied('No se pudo identificar al funcionario.');
    $property = $this->property($code, $employee, $team);
    $code = (string) $property['codigo'];
    $prices = self::prices($property);
    if ((string) ($input['version'] ?? '') !== $this->version($code)) throw new \InvalidArgumentException('Alguien cambió estos datos mientras los tenías abiertos. Ciérralos y ábrelos otra vez.');
    $validate = ($input['validar'] ?? '') === '1';
    if ($validate && !$canValidate) throw new CommercialSignAccessDenied('No tienes permiso para validar el terreno.');
    $type = trim((string) $property['tipo_inmueble']);
    $area = MarketStatsService::number($property['area_terreno'] ?? '') ?: null;
    $land = self::hasLand($type) ? $this->readLand($input, $code, $area, $prices, $validate) : null;
    $values = self::read($input, self::fields($type, isset($prices['arriendo']), self::money($property['precio_admin'] ?? '') > 0));
    $changed = $this->store($code, $land, $values, LandState::fingerprint($area, $prices), $employee, 'lista', $now);
    if ($changed === []) return ['message' => 'No hubo cambios en el #' . $code . '.'];
    return ['message' => '#' . $code . ': ' . ($validate && isset($changed['terreno']) ? 'terreno validado.' : 'datos guardados.')];
  }

  /**
   * Lo que se escribió en el formulario del inmueble. Nunca valida el terreno: solo lo deja dicho.
   * @param array<string,mixed> $input @param array<string,mixed> $data Lo ya validado del formulario
   * @return array{terreno:?array<string,mixed>,valores:array<string,array{0:string,1:string}>}|null null si el formulario no los trae
   */
  public function fromForm(array $input, array $data, string $code): ?array
  {
    if (($input['dt_presente'] ?? '') !== '1') return null;
    $type = trim((string) ($data['tipo_inmueble_1'] ?? ''));
    $prices = self::prices(['tipo_negocio' => $data['tipo_oferta_1'] ?? '', 'precio_arriendo' => $data['precio_arriendo'] ?? '', 'precio_venta' => $data['precio_venta'] ?? '']);
    $area = self::hasLand($type) ? (MarketStatsService::number($data['area_terreno'] ?? '') ?: null) : null;
    // Aquí nada frena guardar: lo que quedó a medias se anota como pendiente. Lo que se contradice sí se avisa.
    $blank = static fn(string $key): bool => trim(is_scalar($input[$key] ?? null) ? (string) $input[$key] : '') === '';
    if (in_array($input['dt_alcance'] ?? '', ['fraccion', 'conjunto'], true) && ($blank('dt_ofrecida') || ($input['dt_alcance'] === 'conjunto' && $blank('dt_codigos')))) $input['dt_alcance'] = 'por_confirmar';
    foreach (array_keys(self::rules()['campos']) as $field) {
      if ((($input['dt_na_' . $field] ?? '') === '1' || ($input['dt_' . $field] ?? '') === 'no_aplica') && $blank('dt_motivo_' . $field)) unset($input['dt_' . $field], $input['dt_na_' . $field]);
    }
    $land = null;
    if (self::hasLand($type) && is_string($input['dt_alcance'] ?? null) && $input['dt_alcance'] !== '') {
      $land = $this->readLand(['total' => $area ?? '', 'operacion' => ''] + $input, $code, $area, $prices, false);
    }
    return ['terreno' => $land, 'valores' => self::read($input, self::fields($type, isset($prices['arriendo']), self::money($data['precio_administracion'] ?? '') > 0)), 'huella' => LandState::fingerprint($area, $prices)];
  }

  /** @param array<string,mixed> $read Lo que devolvió fromForm */
  public function recordForm(string $code, array $read, string $employee, int $now): void
  {
    $land = $read['terreno'];
    if ($land !== null) {
      // El formulario no baja de validado a dicho cuando repite lo mismo; si cambia el precio o el área, deja de valer solo.
      $rows = $this->landRows([$code])[$code] ?? [];
      $last = $rows === [] ? null : $rows[count($rows) - 1];
      if ($last !== null && [(string) $last['alcance'], (string) $last['base'], round((float) $last['ofrecida'], 2)] === [$land['alcance'], $land['base'], round((float) $land['ofrecida'], 2)]) $land = null;
    }
    $this->store($code, $land, $read['valores'], (string) $read['huella'], $employee, 'formulario', $now);
  }

  /**
   * @param array<string,mixed> $input @param array<string,float> $prices
   * @return array<string,mixed>|null null = no se dijo nada del terreno
   */
  private function readLand(array $input, string $code, ?float $area, array $prices, bool $validate): ?array
  {
    $text = static fn(string $key): string => mb_substr(trim(strip_tags(is_scalar($input[$key] ?? null) ? (string) $input[$key] : '')), 0, self::MAX_NOTE, 'UTF-8');
    $scope = $text('dt_alcance');
    if ($scope === '') {
      if ($validate) throw new \InvalidArgumentException('Di a qué parte del lote corresponde el precio.');
      return null;
    }
    if (!isset(LandState::SCOPES[$scope])) throw new \InvalidArgumentException('Elige a qué parte del lote corresponde el precio.');
    $base = $text('dt_base') ?: 'por_confirmar';
    if (!isset(LandState::BASES[$base])) throw new \InvalidArgumentException('Elige cómo está puesto el precio.');
    $line = $text('operacion');
    if ($line !== '' && (!isset($prices[$line]) || count($prices) < 2)) throw new \InvalidArgumentException('Elige para qué precio es esta medida.');
    $total = self::area($text('total'), 'el área total del lote');
    $offered = self::area($text('dt_ofrecida'), 'el área que se ofrece');
    $codes = [];
    if ($scope === 'total') {
      if ($total === null && $validate) throw new \InvalidArgumentException('Escribe el área total del lote.');
      $offered = $total;
    } elseif ($scope === 'fraccion') {
      if ($offered === null) throw new \InvalidArgumentException('Escribe cuántos m² se ofrecen.');
      if ($total === null) throw new \InvalidArgumentException('Escribe también el área total del lote.');
      if ($offered > $total) throw new \InvalidArgumentException('Lo que se ofrece (' . self::measure($offered) . ' m²) no puede ser más que el lote (' . self::measure($total) . ' m²).');
    } elseif ($scope === 'conjunto') {
      $codes = array_values(array_diff(self::codes($text('dt_codigos')), [$code]));
      if ($codes === []) throw new \InvalidArgumentException('Escribe los códigos de los otros lotes que van en el mismo precio.');
      foreach ($codes as $other) {
        $row = PropertyIdentity::find($this->db, $other, '`codigo`, `tipo_inmueble`');
        if ($row === null || trim((string) $row['codigo']) !== $other) throw new \InvalidArgumentException('No existe el inmueble #' . $other . '.');
        if (!self::hasLand((string) $row['tipo_inmueble'])) throw new \InvalidArgumentException('El #' . $other . ' no es un lote.');
      }
      if ($offered === null) throw new \InvalidArgumentException('Escribe cuántos m² suman todos los lotes.');
      if ($total !== null && $offered < $total) throw new \InvalidArgumentException('Lo que suman los lotes no puede ser menos que este lote (' . self::measure($total) . ' m²).');
    } else {
      $offered = null;
    }
    $source = $text('dt_fuente');
    if ($source !== '' && !isset(self::SOURCES[$source])) throw new \InvalidArgumentException('Elige con qué se sabe la medida.');
    if ($validate) {
      if ($scope === 'por_confirmar' || $base === 'por_confirmar') throw new \InvalidArgumentException('Para validarlo hay que saber qué parte se ofrece y cómo está puesto el precio.');
      if (in_array($source, self::NOT_PROOF, true)) throw new \InvalidArgumentException('Para validarlo elige el documento donde está la medida.');
      foreach ($line === '' ? $prices : [$line => $prices[$line]] as $price) if ($price <= 0) throw new \InvalidArgumentException('Este inmueble no tiene precio: complétalo antes de validar el terreno.');
    }
    return ['operacion' => $line, 'total' => $total, 'ofrecida' => $offered, 'alcance' => $scope, 'codigos' => implode(',', $codes), 'base' => $base, 'fuente' => $source, 'nota' => $text('dt_nota'), 'estado' => $validate ? 'validado' : 'declarado'];
  }

  /**
   * @param array<string,mixed> $input @param array<string,array<string,mixed>> $fields
   * @return array<string,array{0:string,1:string}> campo => [valor, motivo]
   */
  private static function read(array $input, array $fields): array
  {
    $out = [];
    foreach ($fields as $field => $rule) {
      $skip = ($input['dt_na_' . $field] ?? '') === '1';
      if (!$skip && !is_scalar($input['dt_' . $field] ?? null)) continue;
      $value = $skip ? 'no_aplica' : trim((string) $input['dt_' . $field]);
      $reason = '';
      if ($value === 'no_aplica') {
        $reason = mb_substr(trim(strip_tags(is_scalar($input['dt_motivo_' . $field] ?? null) ? (string) $input['dt_motivo_' . $field] : '')), 0, 200, 'UTF-8');
        if (mb_strlen($reason) < 4) throw new \InvalidArgumentException('Di por qué no aplica: ' . $rule['nombre'] . '.');
      } elseif ($value !== '' && $rule['tipo'] === 'si_no') {
        if (!in_array($value, ['Si', 'No'], true)) throw new \InvalidArgumentException('Elige Sí o No en ' . $rule['nombre'] . '.');
      } elseif ($value !== '') {
        $number = self::decimal($value);
        if ($number === null || $number <= 0 || $number > (float) $rule['max']) throw new \InvalidArgumentException('Escribe en metros un número válido en ' . $rule['nombre'] . '.');
        $value = rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
      }
      $out[$field] = [$value, $reason];
    }
    return $out;
  }

  /**
   * @param array<string,mixed>|null $land @param array<string,array{0:string,1:string}> $values
   * @return array<string,bool> Lo que cambió
   */
  private function store(string $code, ?array $land, array $values, string $fingerprint, string $employee, string $origin, int $now): array
  {
    $changed = [];
    $common = ['codigo' => $code, 'origen' => $origin, 'id_empleado' => $employee, 'fecha' => $now];
    if ($land !== null) {
      $rows = array_values(array_filter($this->landRows([$code])[$code] ?? [], static fn(array $row): bool => (string) $row['operacion'] === $land['operacion']));
      $last = $rows === [] ? null : $rows[count($rows) - 1];
      $same = $last !== null && (string) $last['huella'] === $fingerprint;
      foreach ($land as $field => $value) $same = $same && (is_float($value) || $value === null ? round((float) $last[$field], 2) === round((float) $value, 2) : (string) $last[$field] === $value);
      if (!$same) {
        $this->db->insert($this->land(), $land + $common + ['huella' => $fingerprint]);
        $changed['terreno'] = true;
      }
    }
    $before = $values === [] ? [] : ($this->values([$code])[$code] ?? []);
    foreach ($values as $field => [$value, $reason]) {
      if ([(string) ($before[$field]['valor'] ?? ''), (string) ($before[$field]['motivo'] ?? '')] === [$value, $reason]) continue;
      $this->db->insert($this->data(), $common + ['campo' => $field, 'valor' => $value, 'motivo' => $reason]);
      $changed[$field] = true;
    }
    return $changed;
  }

  // ------------------------------------------------------------ Utilidades

  /** «1.875», «1.875,5» y «1875.5»: tres cifras después del punto son miles, como se escribe aquí. */
  public static function decimal(string $text): ?float
  {
    $text = preg_replace('/\s|m²|m2$/u', '', trim($text)) ?? '';
    if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $text) === 1) $text = str_replace(['.', ','], ['', '.'], $text);
    elseif (preg_match('/^\d+([.,]\d{1,2})?$/', $text) === 1) $text = str_replace(',', '.', $text);
    else return null;
    return round((float) $text, 2);
  }

  private static function area(string $text, string $what): ?float
  {
    if ($text === '' || preg_match('/^0+([.,]0+)?$/', $text) === 1) return null;
    $value = self::decimal($text);
    if ($value === null || $value <= 0 || $value > self::MAX_AREA) throw new \InvalidArgumentException('Revisa ' . $what . ': escribe solo el número en m², por ejemplo 1.875,50.');
    return $value;
  }

  private static function money(mixed $value): float
  {
    // Igual que Reportes (OfertaCobertura::numero): «1500000.00» es un decimal y «1.500.000», miles.
    $text = trim(is_scalar($value) ? (string) $value : '');
    if (preg_match('/^\d+[.,]\d{1,2}$/', $text) === 1) $text = (string) preg_replace('/[.,]\d{1,2}$/', '', $text);
    return (float) preg_replace('/\D+/', '', $text);
  }

  /** @return list<string> */
  private static function codes(string $text): array
  {
    preg_match_all('/\d{3,10}/', $text, $found);
    return array_slice(array_values(array_unique($found[0])), 0, 12);
  }

  private function version(string $code): string
  {
    $land = (int) $this->db->getVar('SELECT MAX(`id`) FROM `' . $this->land() . '` WHERE `codigo` = ?', [$code]);
    return $land . '-' . (int) $this->db->getVar('SELECT MAX(`id`) FROM `' . $this->data() . '` WHERE `codigo` = ?', [$code]);
  }

  /** @return array<string,mixed> */
  private function property(string $code, string $employee, bool $team): array
  {
    $this->install();
    $row = PropertyIdentity::find($this->db, $code);
    if ($row === null || trim((string) $row['codigo']) !== trim($code)) throw new \InvalidArgumentException('No se encontró el inmueble #' . trim($code) . '.');
    if (!$team && (trim($employee) === '' || trim((string) $row['id_funcionario']) !== trim($employee))) throw new CommercialSignAccessDenied('Solo puedes completar tus inmuebles.');
    $row['codigo'] = trim((string) $row['codigo']);
    return $row + ['piso' => $this->floors([$row['codigo']])[$row['codigo']] ?? ''];
  }

  /** @return list<array<string,mixed>> Los públicos, una fila por código. */
  private function properties(): array
  {
    $out = [];
    foreach ($this->db->getResults('SELECT `_ID`, TRIM(CAST(`codigo` AS CHAR)) AS codigo, tipo_inmueble, tipo_negocio, destinacion, barrio, estrato, precio_arriendo, precio_venta, precio_admin, area_construida, area_privada, area_terreno, banos, habitaciones, parqueadero, amoblado, interiores, exteriores, zonas_sociales, id_funcionario FROM `'
      . $this->db->table('jet_cct_inmuebles') . "` WHERE TRIM(estado) IN ('Publico', 'Público', 'Publicado') AND TRIM(COALESCE(codigo, '')) <> '' ORDER BY `_ID`") as $row) $out[(string) $row['codigo']] = $row;
    $floors = $this->floors(array_map('strval', array_keys($out)));
    return array_values(array_map(static fn(array $row): array => $row + ['piso' => $floors[(string) $row['codigo']] ?? ''], $out));
  }

  /** El piso solo está en la ficha web. @param list<string> $codes @return array<string,string> */
  private function floors(array $codes): array
  {
    $out = [];
    foreach (array_chunk($codes, 500) as $chunk) {
      foreach ($this->db->getResults('SELECT post_id, meta_value FROM `' . $this->db->table('postmeta') . "` WHERE meta_key = 'piso' AND post_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')', array_map('intval', $chunk)) as $row) $out[(string) $row['post_id']] = trim((string) $row['meta_value']);
    }
    return $out;
  }

  /** @param list<string> $codes @return list<array<string,mixed>> */
  private function rows(string $table, array $codes): array
  {
    return $this->db->getResults("SELECT * FROM `{$table}`" . ($codes === [] ? '' : ' WHERE `codigo` IN (' . implode(',', array_fill(0, count($codes), '?')) . ')') . ' ORDER BY `id`', $codes);
  }

  private function land(): string
  {
    return $this->db->table('scm_property_land');
  }

  private function data(): string
  {
    return $this->db->table('scm_property_type_data');
  }

  /** Crea las tablas. Se llama antes de abrir una transacción: en MySQL un CREATE TABLE confirma lo que esté abierto. */
  public function install(): void
  {
    if ($this->ready) return;
    $pdo = $this->db->pdo();
    $mysql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql && $pdo->inTransaction()) return;
    if (!$mysql || (int) $this->db->getVar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (?, ?)', [$this->land(), $this->data()]) < 2) {
      $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
      $end = static fn(string $index): string => $mysql ? ", KEY {$index} (codigo, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" : ')';
      $common = "`codigo` VARCHAR(20) NOT NULL, `origen` VARCHAR(12) NOT NULL DEFAULT '', `id_empleado` VARCHAR(40) NOT NULL DEFAULT '', `fecha` BIGINT NOT NULL DEFAULT 0";
      $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $this->land() . "` (`id` {$key}, {$common}, `operacion` VARCHAR(10) NOT NULL DEFAULT '', `total` DECIMAL(14,2) NULL, `ofrecida` DECIMAL(14,2) NULL, `alcance` VARCHAR(16) NOT NULL, `codigos` VARCHAR(200) NOT NULL DEFAULT '',"
        . " `base` VARCHAR(16) NOT NULL, `fuente` VARCHAR(24) NOT NULL DEFAULT '', `nota` VARCHAR(300) NOT NULL DEFAULT '', `estado` VARCHAR(12) NOT NULL, `huella` VARCHAR(80) NOT NULL DEFAULT ''" . $end('scm_property_land_code'));
      $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $this->data() . "` (`id` {$key}, {$common}, `campo` VARCHAR(30) NOT NULL, `valor` VARCHAR(40) NOT NULL DEFAULT '', `motivo` VARCHAR(200) NOT NULL DEFAULT ''" . $end('scm_property_type_data_code'));
    }
    $this->ready = true;
  }
}
