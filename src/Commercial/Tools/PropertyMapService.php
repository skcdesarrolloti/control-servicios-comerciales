<?php

declare(strict_types=1);

namespace SCM\Commercial\Tools;

use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Core\Auth;
use SCM\Core\Database;

/**
 * Herramientas › Inteligencia inmobiliaria › Mapa de cobertura: los inmuebles de la empresa en los barrios de Cartagena.
 *
 *  - Públicos (estado Público/Publicado) según su gestión: arriendo, venta o arriendo o venta.
 *  - Arrendados: los que tienen su último contrato de arrendamiento entregado (Entregado o Por recibir, en
 *    wp_jet_cct_contratos_arrendamiento), aunque el inmueble siga marcado Público. Uno solo en venta con contrato
 *    vigente sigue en venta (se vende arrendado).
 *
 * Cada inmueble va al barrio que contiene sus coordenadas (latitud y longitud del inmueble) y, si no las tiene, al barrio
 * con el mismo nombre (ALIASES para los nombres que el formulario escribe distinto). Los polígonos son los barrios y
 * territorios oficiales 2025 de MIDAS (Alcaldía de Cartagena: barrios, centros poblados y desarrollos urbanísticos) con
 * sus viviendas, hogares y personas del Censo DANE 2018 (public/assets/data/cartagena-barrios.geojson, generado con
 * tools/build-cartagena-territorios.cjs). El mapa lo dibuja commercial-property-map.js; aquí no van direcciones ni datos
 * del contrato salvo su canon y su fecha de terminación.
 */
final class PropertyMapService
{
  /** Categorías del mapa, en el orden de la leyenda, con su color (el mismo en la vista y en el mapa). */
  public const CATEGORIES = [
    'arriendo' => ['label' => 'Arriendo · públicos', 'color' => '#1E3C76'],
    'arrendado' => ['label' => 'Arriendo · arrendados', 'color' => '#D9674E'],
    'venta' => ['label' => 'Venta', 'color' => '#C9A227'],
    'arriendo_venta' => ['label' => 'Arriendo o venta', 'color' => '#2E8B6A'],
  ];
  /** Estados del último contrato de arrendamiento con el inmueble arrendado hoy. */
  public const ACTIVE_LEASE_STATES = ['Entregado', 'Por recibir'];
  public const GEOJSON_URL = '/assets/data/cartagena-barrios.geojson';
  /** Nombre del barrio en el inmueble (normalizado) => nombre del polígono, cuando no coinciden. */
  private const ALIASES = [
    'bosque' => 'el bosque',
    'centro historico' => 'centro',
    'ciudad amurallada' => 'centro',
    'libano' => 'republica del libano',
    'barrio espana' => 'espana',
    'el rubi' => 'rubi',
    'el espinal' => 'espinal',
    'juan 23' => 'juan xxiii',
    'bicentenario' => 'ciudad bicentenario',
    'simon bolivar' => 'urbanizacion simon bolivar',
    'castillo grande' => 'castillogrande',
    'boca grande' => 'bocagrande',
    'isla de baru' => 'baru',
    // El catálogo los escribe de otra forma o son sectores de un barrio de MIDAS (por dónde caen sus coordenadas).
    'villa fany' => 'villa fanny',
    'veinte de julio' => 'veinte de julio sur',
    'olaya' => 'olaya herrera comuna 5',
    'once de noviembre' => 'olaya herrera comuna 5',
    'villa olimpica' => 'olaya herrera comuna 5',
    'la magdalena' => 'olaya herrera comuna 6',
    'zarabanda' => 'olaya herrera comuna 6',
  ];

  /** Nombres que el equipo ubicó en el mapa de demanda (ZoneEquivalences). @var array<string,string>|null */
  private ?array $approved = null;
  /** Nombre normalizado del polígono => su código. @var array<string,string>|null */
  private ?array $codes = null;
  /** @var list<array{codigo:string,nombre:string,localidad:string,bbox:array{0:float,1:float,2:float,3:float},rings:list<list<list<array{0:float,1:float}>>>}>|null */
  private ?array $neighborhoods = null;

  public function __construct(private Database $db, private ?string $geojsonPath = null) {}

  public static function path(): string
  {
    return dirname(__DIR__, 3) . '/public' . self::GEOJSON_URL;
  }

  /**
   * Inmuebles del mapa con su categoría y su barrio, y los conteos de la leyenda. Claves cortas para que el JSON de la
   * página pese poco: c código, t tipo, k categoría, b barrio escrito, n código del polígono ('' fuera de los barrios),
   * y/x latitud y longitud (null sin coordenadas), e id_funcionario y f su nombre actual, m es de la persona, p precio, h contrato hasta, o
   * también publicado, d destinación, r2 y v2 valor por m² de arriendo y de venta (null sin área o sin precio), cn canon
   * (del contrato en lo arrendado) para el canon promedio por barrio.
   * @return array{rows:list<array<string,mixed>>,totals:array<string,int>,sin_ubicacion:int,fuera:int,people:list<array{id:string,nombre:string,activo:bool}>}
   */
  public function data(): array
  {
    $mine = trim(Auth::employeeId());
    $leases = $this->activeLeases();
    $rows = [];
    foreach ($this->publicRows() as $row) $rows[trim((string) ($row['codigo'] ?? ''))] = $row;
    foreach ($this->rowsByCode(array_values(array_diff(array_keys($leases), array_keys($rows)))) as $row) $rows[trim((string) ($row['codigo'] ?? ''))] = $row;
    // El nombre guardado en el inmueble queda viejo al trasladarlo: la persona es su id_funcionario, con su nombre actual.
    $staff = $this->staff(array_map(static fn(array $row): string => trim((string) ($row['id_funcionario'] ?? '')), array_values($rows)));
    $out = [];
    $totals = array_fill_keys(array_keys(self::CATEGORIES), 0);
    $unlocated = 0;
    $outside = 0;
    foreach ($rows as $code => $row) {
      // Las claves numéricas del arreglo vuelven como enteros: el código va siempre como texto.
      $code = (string) $code;
      if ($code === '') continue;
      $business = RentabilityCalculator::business((string) ($row['tipo_negocio'] ?? ''));
      $public = in_array(trim((string) ($row['estado'] ?? '')), CommercialPropertiesRepository::STATUSES_PUBLIC, true);
      $leased = isset($leases[$code]) && ($business !== 'venta' || !$public);
      $category = $leased ? 'arrendado' : ($public ? $business : '');
      if ($category === '') continue;
      [$lat, $lng] = self::coordinates($row['latitud'] ?? '', $row['longitud'] ?? '');
      $neighborhood = $lat !== null && $lng !== null ? $this->locate($lat, $lng) : '';
      // Sin coordenadas, o con ellas justo fuera del polígono (en el borde o en el agua), cuenta el nombre del barrio.
      if ($neighborhood === '') $neighborhood = $this->byName((string) ($row['barrio'] ?? ''));
      if ($lat === null && $neighborhood === '') {
        $unlocated++;
      } elseif ($neighborhood === '') {
        $outside++;
      }
      $rent = MarketStatsService::number($row['precio_arriendo'] ?? '');
      $sale = MarketStatsService::number($row['precio_venta'] ?? '');
      $price = match (true) {
        $category === 'arrendado' => '',
        $category === 'venta' => $sale > 0 ? RentabilityCalculator::money($sale) : '',
        $category === 'arriendo' => $rent > 0 ? RentabilityCalculator::money($rent) . ' / mes' : '',
        default => trim(($rent > 0 ? RentabilityCalculator::money($rent) . ' / mes' : '') . ($rent > 0 && $sale > 0 ? ' · ' : '') . ($sale > 0 ? RentabilityCalculator::money($sale) : '')),
      };
      // Valor por m² (área como la Calculadora de mercado: en propiedad horizontal, la privada). Lo arrendado, con el canon
      // de su contrato; arriendo o venta cuenta en arriendo y en venta.
      $area = MarketStatsService::area($row);
      $rentPrice = $category === 'arrendado' ? (($leases[$code]['canon'] ?? 0.0) > 0 ? $leases[$code]['canon'] : $rent) : ($category === 'venta' ? 0.0 : $rent);
      $salePrice = in_array($category, ['venta', 'arriendo_venta'], true) ? $sale : 0.0;
      $totals[$category]++;
      $out[] = [
        'c' => $code,
        't' => trim((string) ($row['tipo_inmueble'] ?? '')),
        'k' => $category,
        'b' => trim((string) ($row['barrio'] ?? '')),
        'n' => $neighborhood,
        'y' => $lat,
        'x' => $lng,
        'e' => trim((string) ($row['id_funcionario'] ?? '')),
        'f' => $staff[trim((string) ($row['id_funcionario'] ?? ''))]['nombre'] ?? trim((string) ($row['funcionario'] ?? '')),
        'm' => $mine !== '' && trim((string) ($row['id_funcionario'] ?? '')) === $mine,
        'p' => $price,
        'h' => $leased ? $leases[$code]['fin'] : 0,
        'o' => $leased && $public,
        'd' => trim((string) ($row['destinacion'] ?? '')),
        'r2' => $area > 0 && $rentPrice > 0 ? (int) round($rentPrice / $area) : null,
        'v2' => $area > 0 && $salePrice > 0 ? (int) round($salePrice / $area) : null,
        // Canon (arriendo público: el publicado; arrendado: el del contrato) para el canon promedio por barrio.
        'cn' => $rentPrice > 0 ? (int) round($rentPrice) : null,
      ];
    }
    usort($out, static fn(array $a, array $b): int => (int) $a['c'] <=> (int) $b['c']);
    // Una opción por persona (su id_funcionario) para el filtro Consultor/a, con su nombre actual.
    $people = [];
    foreach ($out as $item) {
      if ($item['e'] === '' || isset($people[$item['e']])) continue;
      $people[$item['e']] = ['id' => $item['e'], 'nombre' => $item['f'] !== '' ? $item['f'] : 'Funcionario ' . $item['e'], 'activo' => $staff[$item['e']]['activo'] ?? true];
    }
    $people = array_values($people);
    usort($people, static fn(array $a, array $b): int => strnatcasecmp($a['nombre'], $b['nombre']));
    return ['rows' => $out, 'totals' => $totals, 'sin_ubicacion' => $unlocated, 'fuera' => $outside, 'people' => $people];
  }

  /** Latitud y longitud válidas en la región (con coma decimal o invertidas, se corrigen); null si no hay. @return array{0:?float,1:?float} */
  public static function coordinates(mixed $lat, mixed $lng): array
  {
    // También en grados con su punto cardinal, como trae el catálogo de barrios algunos («9.239° N», «-74.425° O»).
    $parse = static function (mixed $value): ?float {
      $raw = str_replace(',', '.', trim((string) $value));
      if (preg_match('/^(-?\d+(?:\.\d+)?)\s*°?\s*([NSEOW])$/iu', $raw, $match) === 1) {
        $number = (float) $match[1];
        return in_array(strtoupper($match[2]), ['S', 'O', 'W'], true) ? -abs($number) : abs($number);
      }
      return $raw !== '' && is_numeric($raw) ? (float) $raw : null;
    };
    $y = $parse($lat);
    $x = $parse($lng);
    if ($y === null || $x === null) return [null, null];
    if ($y < -70 && $x > 0) [$y, $x] = [$x, $y];
    // Caribe colombiano: lo que cae lejos es un error de digitación y no se pinta.
    if ($y < 8.0 || $y > 12.5 || $x < -77.5 || $x > -73.5) return [null, null];
    return [round($y, 6), round($x, 6)];
  }

  /** Código del barrio que contiene el punto ('' si ninguno). */
  public function locate(float $lat, float $lng): string
  {
    foreach ($this->neighborhoods() as $neighborhood) {
      [$minX, $minY, $maxX, $maxY] = $neighborhood['bbox'];
      if ($lng < $minX || $lng > $maxX || $lat < $minY || $lat > $maxY) continue;
      foreach ($neighborhood['rings'] as $polygon) {
        if (!self::inRing($lng, $lat, $polygon[0])) continue;
        $hole = false;
        foreach (array_slice($polygon, 1) as $inner) {
          if (self::inRing($lng, $lat, $inner)) $hole = true;
        }
        if (!$hole) return $neighborhood['codigo'];
      }
    }
    return '';
  }

  /** Nombre del barrio con ese código ('' si no está). */
  public function name(string $code): string
  {
    foreach ($this->neighborhoods() as $neighborhood) {
      if ($neighborhood['codigo'] === $code) return $neighborhood['nombre'];
    }
    return '';
  }

  /** Código del barrio con ese nombre (sin tildes ni mayúsculas, por su alias o por lo que aprobó el equipo); '' si no hay. */
  public function byName(string $name): string
  {
    $key = self::normalize($name);
    if ($key === '') return '';
    $this->approved ??= ZoneEquivalences::approved($this->db);
    if (isset($this->approved[$key]) && $this->name($this->approved[$key]) !== '') return $this->approved[$key];
    $key = self::ALIASES[$key] ?? $key;
    if ($this->codes === null) {
      $this->codes = [];
      foreach ($this->neighborhoods() as $neighborhood) $this->codes[self::normalize($neighborhood['nombre'])] ??= $neighborhood['codigo'];
    }
    return $this->codes[$key] ?? '';
  }

  /** Kilómetros desde el punto hasta el recuadro del barrio; 0 si cae dentro. */
  public function distance(string $code, float $lat, float $lng): float
  {
    foreach ($this->neighborhoods() as $neighborhood) {
      if ($neighborhood['codigo'] !== $code) continue;
      [$minX, $minY, $maxX, $maxY] = $neighborhood['bbox'];
      return hypot(max($minX - $lng, 0, $lng - $maxX) * 111.32 * cos(deg2rad($lat)), max($minY - $lat, 0, $lat - $maxY) * 110.57);
    }
    return INF;
  }

  public static function normalize(string $value): string
  {
    $value = mb_strtolower(trim($value), 'UTF-8');
    $value = strtr($value, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $value));
  }

  /** @param list<array{0:float,1:float}> $ring */
  private static function inRing(float $x, float $y, array $ring): bool
  {
    $inside = false;
    $count = count($ring);
    for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
      [$xi, $yi] = $ring[$i];
      [$xj, $yj] = $ring[$j];
      if (($yi > $y) !== ($yj > $y) && $x < ($xj - $xi) * ($y - $yi) / (($yj - $yi) ?: 1e-12) + $xi) $inside = !$inside;
    }
    return $inside;
  }

  /** @return list<array{codigo:string,nombre:string,localidad:string,bbox:array{0:float,1:float,2:float,3:float},rings:list<list<list<array{0:float,1:float}>>>}> */
  private function neighborhoods(): array
  {
    if ($this->neighborhoods !== null) return $this->neighborhoods;
    $this->neighborhoods = [];
    $raw = @file_get_contents($this->geojsonPath ?? self::path());
    $json = is_string($raw) ? json_decode($raw, true) : null;
    foreach (is_array($json) ? (array) ($json['features'] ?? []) : [] as $feature) {
      $geometry = is_array($feature['geometry'] ?? null) ? $feature['geometry'] : [];
      $polygons = ($geometry['type'] ?? '') === 'MultiPolygon' ? (array) ($geometry['coordinates'] ?? []) : [(array) ($geometry['coordinates'] ?? [])];
      $bbox = [INF, INF, -INF, -INF];
      $rings = [];
      foreach ($polygons as $polygon) {
        $clean = [];
        foreach ((array) $polygon as $ring) {
          $points = [];
          foreach ((array) $ring as $point) {
            if (!is_array($point) || count($point) < 2) continue;
            $points[] = [(float) $point[0], (float) $point[1]];
            $bbox = [min($bbox[0], (float) $point[0]), min($bbox[1], (float) $point[1]), max($bbox[2], (float) $point[0]), max($bbox[3], (float) $point[1])];
          }
          if (count($points) >= 3) $clean[] = $points;
        }
        if ($clean !== []) $rings[] = $clean;
      }
      $code = trim((string) ($feature['properties']['codigo'] ?? ''));
      if ($code === '' || $rings === []) continue;
      $this->neighborhoods[] = ['codigo' => $code, 'nombre' => trim((string) ($feature['properties']['nombre'] ?? '')), 'localidad' => trim((string) ($feature['properties']['localidad'] ?? '')), 'bbox' => $bbox, 'rings' => $rings];
    }
    return $this->neighborhoods;
  }

  /**
   * Inmuebles con el último contrato de arrendamiento entregado: código => fecha de terminación (timestamp, 0 si no hay) y
   * canon del contrato (para su valor por m²).
   * @return array<string,array{fin:int,canon:float}>
   */
  private function activeLeases(): array
  {
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    $sql = 'SELECT TRIM(CAST(c.`id_inmueble` AS CHAR)) AS codigo, TRIM(c.`estado`) AS estado, c.`fin_contrato` AS fin, c.`valor_canon` AS canon FROM `' . $table . '` c'
      . ' WHERE c.`_ID` IN (SELECT MAX(`_ID`) FROM `' . $table . '` GROUP BY TRIM(CAST(`id_inmueble` AS CHAR)))';
    $out = [];
    foreach ($this->db->getResults($sql) as $row) {
      $code = trim((string) $row['codigo']);
      if ($code === '' || !in_array((string) $row['estado'], self::ACTIVE_LEASE_STATES, true)) continue;
      $out[$code] = ['fin' => is_numeric($row['fin'] ?? null) ? (int) $row['fin'] : 0, 'canon' => MarketStatsService::number($row['canon'] ?? '')];
    }
    return $out;
  }

  /**
   * Nombre actual y si está activo de cada id_empleado (wp_jet_cct_funcionarios). Si no se puede leer, queda el nombre
   * guardado en el inmueble.
   * @param list<string> $ids
   * @return array<string,array{nombre:string,activo:bool}>
   */
  private function staff(array $ids): array
  {
    $ids = array_values(array_unique(array_filter($ids, static fn(string $id): bool => $id !== '')));
    $out = [];
    try {
      foreach (array_chunk($ids, 500) as $chunk) {
        $sql = "SELECT TRIM(CAST(`id_empleado` AS CHAR)) AS id, TRIM(COALESCE(`nombre`, '')) AS nombre, TRIM(COALESCE(`activo`, '')) AS activo FROM `" . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(CAST(`id_empleado` AS CHAR)) IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')';
        foreach ($this->db->getResults($sql, $chunk) as $row) {
          if ((string) $row['nombre'] !== '') $out[(string) $row['id']] = ['nombre' => (string) $row['nombre'], 'activo' => (string) $row['activo'] !== 'No'];
        }
      }
    } catch (\Throwable $error) {
      error_log('[commercial-mapa-barrios] funcionarios: ' . $error->getMessage());
    }
    return $out;
  }

  private const COLUMNS = ['codigo', 'tipo_inmueble', 'tipo_negocio', 'destinacion', 'barrio', 'latitud', 'longitud', 'estado', 'id_funcionario', 'funcionario', 'precio_arriendo', 'precio_venta', 'area_construida', 'area_privada', 'area_terreno', 'pertenece_copropiedad'];

  /** @return list<array<string,mixed>> */
  private function publicRows(): array
  {
    $states = CommercialPropertiesRepository::STATUSES_PUBLIC;
    return $this->db->getResults('SELECT `' . implode('`, `', self::COLUMNS) . '` FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE TRIM(COALESCE(`estado`, \'\')) IN (' . implode(',', array_fill(0, count($states), '?')) . ')', $states);
  }

  /** @param list<string> $codes @return list<array<string,mixed>> */
  private function rowsByCode(array $codes): array
  {
    $out = [];
    foreach (array_chunk($codes, 500) as $chunk) {
      $sql = 'SELECT `' . implode('`, `', self::COLUMNS) . '` FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE TRIM(CAST(`codigo` AS CHAR)) IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY `_ID`';
      foreach ($this->db->getResults($sql, $chunk) as $row) $out[] = $row;
    }
    return $out;
  }
}
