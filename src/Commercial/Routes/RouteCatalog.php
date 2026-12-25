<?php

declare(strict_types=1);

namespace SCM\Commercial\Routes;

use SCM\Commercial\Signs\SignState;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Tools\PropertyMapService;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Mapa de cobertura › Analizar por › Rutas: qué barrios lleva cada ruta de avisos, con su color, su responsable y lo que
 * falta revisar (barrios sin ruta, repetidos o mal ubicados, e inmuebles que van por otra ruta). Solo lee; los cambios y su
 * historial están en RouteChanges.
 *
 * La ruta de un barrio es wp_jet_cct_barrios.ruta_asignada (el nombre de wp_jet_cct_rutas) y la de un inmueble su propia
 * columna ruta: son dos cosas, porque un inmueble puede ir por otra ruta. Nunca se asigna sola.
 */
final class RouteCatalog
{
  public const ACTION = 'rutas_editar';
  /** Un color fijo por ruta, según su _ID: filtrar o reordenar no la repinta. El número siempre acompaña al color. */
  public const COLORS = ['#2a78d6', '#e87ba4', '#1baf7a', '#eda100', '#4a3aa7', '#eb6834', '#008300', '#17a2b8', '#e34948', '#8a6d3b', '#6b7a99', '#a3338f'];
  public const PROPOSALS = '/resources/rutas/propuestas.json';
  /** Cartagena con sus islas y corregimientos: latitud y longitud, mínimas y máximas. */
  private const CARTAGENA = [9.95, 10.80, -75.90, -75.20];
  /** Desde aquí (km) el punto del catálogo ya no puede ser el de su barrio. */
  private const FAR_KM = 2.0;

  /** @var array<string,list<string>> */
  private array $columns = [];

  public function __construct(private Database $db, private ?PropertyMapService $map = null) {}

  /** ¿A esta persona le salen las rutas en el mapa? */
  public static function enabled(CommercialAccessPolicy $policy, Settings $settings, string $employee): bool
  {
    return $policy->canSubview('herramientas', 'mapa_barrios') && ModuleActivation::includes($employee, ModuleActivation::scope($settings, ModuleActivation::ROUTES));
  }

  public static function canEdit(CommercialAccessPolicy $policy, Settings $settings, string $employee): bool
  {
    return self::enabled($policy, $settings, $employee) && $policy->canAct(self::ACTION);
  }

  /** «Ruta 4»; si en el catálogo ya se llama «Ruta 4», no se repite. */
  public static function label(string $name): string
  {
    return $name === '' ? 'sin ruta' : (preg_match('/^ruta\b/iu', $name) === 1 ? $name : 'Ruta ' . $name);
  }

  public static function color(int $id): string
  {
    return self::COLORS[max(0, $id - 1) % count(self::COLORS)];
  }

  /**
   * Lo que pinta el mapa: las rutas, los barrios de cada polígono y los que no tienen polígono, por su nombre.
   * @return array{rutas:list<array<string,mixed>>,poligonos:array<string,list<array{0:int,1:string,2:int}>>,zonas:array<string,int>,sin_ruta:int,avisos:array<string,array{0:int,1:string,2:int,3:int}>}
   */
  public function forMap(): array
  {
    $routes = $this->routes();
    $polygons = $zones = [];
    $without = 0;
    $outside = (new RouteChanges($this->db, $this))->outside();
    foreach ($this->neighborhoods($routes) as $row) {
      if ($row['ruta'] === 0 && !isset($outside[$row['id']])) $without++;
      if ($row['poligono'] !== '') $polygons[$row['poligono']][] = [$row['id'], $row['nombre'], $row['ruta']];
      elseif ($row['ruta'] > 0) $zones[PropertyMapService::normalize($row['nombre'])] = $row['ruta'];
    }
    return ['rutas' => $routes, 'poligonos' => $polygons, 'zonas' => $zones, 'sin_ruta' => $without, 'avisos' => $this->signs($routes)];
  }

  /**
   * Los inmuebles publicados que llevan aviso, con la ruta por la que va cada uno (la suya, no la de su barrio; 0 = sin ruta) y
   * cómo está su aviso. Estado: ok, alerta, vencido, nuevo (por colocar, a tiempo), atrasado (por colocar, ya pasó el plazo) o
   * sin_fecha (colocado, pero no se sabe cuándo).
   * @param list<array<string,mixed>> $routes
   * @return array<string,array{0:int,1:string,2:int,3:int}> código => ruta, estado, días que lleva, plazo en días
   */
  public function signs(array $routes, ?int $now = null): array
  {
    $columns = $this->columnsOf('jet_cct_inmuebles');
    if (!in_array('desea_aviso', $columns, true)) return [];
    $ids = array_column($routes, 'id', 'nombre');
    $limits = SignState::limits($this->db);
    $wanted = array_intersect(['codigo', 'ruta', 'estado', 'tipo_negocio', 'desea_aviso', 'presenta_aviso', 'fecha_retoque', 'fecha_aviso', 'fecha_captacion', 'cct_created'], $columns);
    $out = [];
    foreach ($this->db->getResults('SELECT `' . implode('`, `', $wanted) . '` FROM `' . $this->db->table('jet_cct_inmuebles') . "` WHERE LOWER(TRIM(COALESCE(desea_aviso, ''))) LIKE '%si%'") as $row) {
      $code = trim((string) $row['codigo']);
      if ($code === '' || !self::published($row)) continue;
      $sign = SignState::evaluate($row, $limits, $now ?? time());
      $state = match (true) {
        !$sign['colocado'] => $sign['status'] === 'ok' ? 'nuevo' : 'atrasado',
        $sign['sin_fecha'] => 'sin_fecha',
        default => ['retoque_vencido' => 'vencido', 'retoque_alerta' => 'alerta'][$sign['status']] ?? 'ok',
      };
      $out[$code] = [(int) ($ids[trim((string) ($row['ruta'] ?? ''))] ?? 0), $state, $sign['days'], $sign['max']];
    }
    return $out;
  }

  /** @param array<string,mixed> $row */
  private static function published(array $row): bool
  {
    return in_array(mb_strtolower(trim((string) ($row['estado'] ?? '')), 'UTF-8'), ['publico', 'publicado', 'público'], true);
  }

  /**
   * Lo que necesita el editor.
   * @return array<string,mixed>
   */
  public function forEditor(): array
  {
    $routes = $this->routes();
    $neighborhoods = $this->neighborhoods($routes);
    $names = array_column($routes, 'nombre', 'id');
    $outside = (new RouteChanges($this->db, $this))->outside();
    $counts = array_fill_keys(array_column($neighborhoods, 'id'), ['inmuebles' => 0, 'publicados' => 0, 'avisos' => 0, 'otras' => []]);
    // Por la ruta de cada inmueble, como en Revisar y guardar y en Avisos en fachada: la de su barrio puede ser otra.
    $signs = [];
    foreach ($this->propertiesByNeighborhood($neighborhoods) as $id => $properties) {
      foreach ($properties as $property) {
        $counts[$id]['inmuebles']++;
        if (!$property['publicado']) continue;
        $counts[$id]['publicados']++;
        if ($property['aviso']) {
          $counts[$id]['avisos']++;
          $signs[$property['ruta']] = ($signs[$property['ruta']] ?? 0) + 1;
        }
        $counts[$id]['otras'][] = [$property['codigo'], $property['ruta']];
      }
    }
    foreach ($neighborhoods as $key => $row) {
      $own = $names[$row['ruta']] ?? '';
      $count = $counts[$row['id']];
      $count['otras'] = $own === '' ? [] : array_values(array_filter($count['otras'], static fn(array $item): bool => $item[1] !== '' && $item[1] !== $own));
      $neighborhoods[$key] += $count + ['fuera' => isset($outside[$row['id']])];
    }
    foreach ($routes as $key => $route) $routes[$key]['avisos'] = $signs[$route['nombre']] ?? 0;
    return ['rutas' => $routes, 'barrios' => array_values($neighborhoods), 'sugerencias' => (object) $this->suggestions($neighborhoods, $names),
      'repetidos' => self::repeated($neighborhoods), 'ubicaciones' => $this->locations($neighborhoods), 'personas' => $this->people()];
  }

  /**
   * Las rutas en orden, con su color y su responsable.
   * @return list<array{id:int,nombre:string,color:string,responsable:array{id:string,nombre:string,activo:bool}|null}>
   */
  public function routes(): array
  {
    if ($this->columnsOf('jet_cct_rutas') === []) return [];
    $rows = $this->db->getResults('SELECT _ID, ruta FROM `' . $this->db->table('jet_cct_rutas') . "` WHERE TRIM(COALESCE(ruta, '')) <> ''");
    usort($rows, static fn(array $a, array $b): int => strnatcasecmp((string) $a['ruta'], (string) $b['ruta']));
    $owners = (new RouteChanges($this->db, $this))->responsibles();
    $people = [];
    if ($owners !== []) foreach ($this->db->getResults('SELECT id_empleado, nombre, activo FROM `' . $this->db->table('jet_cct_funcionarios') . '`') as $row) $people[trim((string) $row['id_empleado'])] = $row;
    return array_map(static function (array $row) use ($owners, $people): array {
      $owner = $owners[(int) $row['_ID']] ?? '';
      return ['id' => (int) $row['_ID'], 'nombre' => trim((string) $row['ruta']), 'color' => self::color((int) $row['_ID']),
        'responsable' => $owner === '' ? null : ['id' => $owner, 'nombre' => trim((string) ($people[$owner]['nombre'] ?? '')) ?: 'Funcionario ' . $owner, 'activo' => (string) ($people[$owner]['activo'] ?? 'No') === 'Si']];
    }, $rows);
  }

  /**
   * Los barrios del catálogo con su ruta (0 = sin ruta), su polígono ('' si el mapa oficial no lo dibuja) y su punto.
   * @param list<array<string,mixed>>|null $routes
   * @return array<int,array{id:int,nombre:string,ciudad:string,ruta:int,poligono:string,lat:?float,lng:?float}>
   */
  public function neighborhoods(?array $routes = null, bool $polygons = true): array
  {
    if ($this->columnsOf('jet_cct_barrios') === []) return [];
    $ids = array_column($routes ?? $this->routes(), 'id', 'nombre');
    // Leer los dibujos del mapa es lo que más tarda: quien no los usa los deja por fuera.
    $map = $polygons ? ($this->map ??= new PropertyMapService($this->db)) : null;
    $out = [];
    foreach ($this->db->getResults('SELECT _ID, barrio, ciudad, ruta_asignada, latitud, longitud FROM `' . $this->db->table('jet_cct_barrios') . "` WHERE TRIM(COALESCE(barrio, '')) <> ''") as $row) {
      $name = trim((string) $row['barrio']);
      $city = trim((string) ($row['ciudad'] ?? ''));
      [$lat, $lng] = PropertyMapService::coordinates($row['latitud'] ?? '', $row['longitud'] ?? '');
      $out[(int) $row['_ID']] = ['id' => (int) $row['_ID'], 'nombre' => $name, 'ciudad' => $city, 'ruta' => (int) ($ids[trim((string) ($row['ruta_asignada'] ?? ''))] ?? 0),
        'poligono' => $map !== null && self::inCartagena($city) ? $map->byName($name) : '', 'lat' => $lat, 'lng' => $lng];
    }
    uasort($out, static fn(array $a, array $b): int => strcmp(PropertyMapService::normalize($a['nombre']), PropertyMapService::normalize($b['nombre'])) ?: $a['id'] <=> $b['id']);
    return $out;
  }

  /**
   * Los inmuebles de cada barrio. Se cruzan por el nombre escrito en el inmueble: primero el idéntico (Líbano y Libano son dos
   * registros), después sin tildes ni mayúsculas y, si hay varios, el de su ciudad.
   * @param array<int,array<string,mixed>> $neighborhoods
   * @return array<int,list<array{codigo:string,ruta:string,publicado:bool,aviso:bool}>>
   */
  public function propertiesByNeighborhood(array $neighborhoods): array
  {
    $columns = $this->columnsOf('jet_cct_inmuebles');
    if (!in_array('barrio', $columns, true) || !in_array('ruta', $columns, true)) return [];
    $exact = $similar = [];
    foreach ($neighborhoods as $row) {
      $exact[mb_strtolower($row['nombre'], 'UTF-8')][] = $row['id'];
      $similar[PropertyMapService::normalize($row['nombre'])][] = $row['id'];
    }
    $wanted = array_intersect(['codigo', 'barrio', 'ciudad', 'ruta', 'estado', 'desea_aviso'], $columns);
    $out = [];
    foreach ($this->db->getResults('SELECT `' . implode('`, `', $wanted) . '` FROM `' . $this->db->table('jet_cct_inmuebles') . "` WHERE TRIM(COALESCE(barrio, '')) <> ''") as $row) {
      $name = trim((string) $row['barrio']);
      $code = trim((string) $row['codigo']);
      $ids = $exact[mb_strtolower($name, 'UTF-8')] ?? $similar[PropertyMapService::normalize($name)] ?? [];
      if ($ids === [] || $code === '') continue;
      $city = PropertyMapService::normalize((string) ($row['ciudad'] ?? ''));
      $id = $ids[0];
      if (count($ids) > 1 && $city !== '') foreach ($ids as $candidate) if (PropertyMapService::normalize($neighborhoods[$candidate]['ciudad']) === $city) { $id = $candidate; break; }
      $public = self::published($row);
      // El mismo conteo de Avisos en fachada: publicados que llevan aviso.
      $out[$id][] = ['codigo' => $code, 'ruta' => trim((string) ($row['ruta'] ?? '')), 'publicado' => $public, 'aviso' => $public && str_contains(mb_strtolower((string) ($row['desea_aviso'] ?? ''), 'UTF-8'), 'si')];
    }
    return $out;
  }

  /**
   * Para cada barrio sin ruta, la que propuso gerencia y la del barrio con ruta más cercano según el catálogo.
   * @param array<int,array<string,mixed>> $neighborhoods
   * @param array<int,string> $names id de ruta => nombre
   * @return array<int,array<string,mixed>>
   */
  private function suggestions(array $neighborhoods, array $names): array
  {
    $file = self::proposals();
    $ids = array_flip($names);
    $proposed = [];
    foreach ($file['propuestas'] as $row) $proposed[PropertyMapService::normalize($row['barrio'])] = $row;
    $bad = array_column($this->locations($neighborhoods), 'id');
    $anchors = array_filter($neighborhoods, static fn(array $row): bool => $row['ruta'] > 0 && $row['lat'] !== null && !in_array($row['id'], $bad, true) && !in_array($names[$row['ruta']], $file['sin_incorporar'], true));
    $out = [];
    foreach ($neighborhoods as $row) {
      if ($row['ruta'] > 0 || $row['fuera']) continue;
      $own = $proposed[PropertyMapService::normalize($row['nombre'])] ?? null;
      $item = ['gerencia' => $own !== null && $own['ruta'] !== '' ? (int) ($ids[$own['ruta']] ?? 0) : 0, 'nota' => $own['nota'] ?? '', 'criterio' => $own['criterio'] ?? '', 'cerca' => 0, 'cerca_de' => '', 'km' => null];
      if ($row['lat'] !== null && !in_array($row['id'], $bad, true)) {
        foreach ($anchors as $anchor) {
          $km = self::km($row['lat'], $row['lng'], $anchor['lat'], $anchor['lng']);
          if ($item['km'] === null || $km < $item['km']) $item = ['cerca' => $anchor['ruta'], 'cerca_de' => $anchor['nombre'], 'km' => $km] + $item;
        }
        if ($item['km'] !== null) $item['km'] = round($item['km'], 1);
      }
      $out[$row['id']] = $item;
    }
    return $out;
  }

  /**
   * Barrios escritos dos veces en la misma ciudad (seguros) y los que gerencia pidió confirmar.
   * @param array<int,array<string,mixed>> $neighborhoods
   * @return list<array{ids:list<int>,seguro:bool}>
   */
  private static function repeated(array $neighborhoods): array
  {
    $groups = $names = $out = [];
    foreach ($neighborhoods as $row) {
      $key = PropertyMapService::normalize($row['nombre']);
      $groups[$key . '|' . (self::inCartagena($row['ciudad']) ? 'cartagena' : PropertyMapService::normalize($row['ciudad']))][] = $row['id'];
      $names[$key] ??= $row['id'];
    }
    foreach ($groups as $ids) if (count($ids) > 1) $out[] = ['ids' => $ids, 'seguro' => true];
    foreach (self::proposals()['mismo_barrio'] as [$one, $two]) {
      $pair = [$names[PropertyMapService::normalize($one)] ?? 0, $names[PropertyMapService::normalize($two)] ?? 0];
      if (!in_array(0, $pair, true)) $out[] = ['ids' => $pair, 'seguro' => false];
    }
    return $out;
  }

  /**
   * Barrios cuyo punto en el catálogo no puede ser el suyo.
   * @param array<int,array<string,mixed>> $neighborhoods
   * @return list<array{id:int,motivo:string}>
   */
  private function locations(array $neighborhoods): array
  {
    $points = $out = [];
    foreach ($neighborhoods as $row) if ($row['lat'] !== null) $points[$row['lat'] . ',' . $row['lng']][] = $row;
    foreach ($neighborhoods as $row) {
      if (!empty($row['fuera'])) continue;
      $reason = '';
      if ($row['lat'] === null) $reason = 'No tiene una ubicación válida.';
      elseif (self::inCartagena($row['ciudad']) && ($row['lat'] < self::CARTAGENA[0] || $row['lat'] > self::CARTAGENA[1] || $row['lng'] < self::CARTAGENA[2] || $row['lng'] > self::CARTAGENA[3])) $reason = 'Su punto queda fuera de Cartagena.';
      elseif ($row['poligono'] !== '' && ($this->map ??= new PropertyMapService($this->db))->distance($row['poligono'], $row['lat'], $row['lng']) > self::FAR_KM) $reason = 'Su punto queda lejos de su barrio en el mapa.';
      else {
        $same = array_filter($points[$row['lat'] . ',' . $row['lng']], static fn(array $other): bool => $other['id'] !== $row['id'] && ($other['poligono'] === '' || $other['poligono'] !== $row['poligono']) && PropertyMapService::normalize($other['nombre']) !== PropertyMapService::normalize($row['nombre']));
        if ($same !== []) $reason = 'Tiene el mismo punto que ' . implode(', ', array_column($same, 'nombre')) . '.';
      }
      if ($reason !== '') $out[] = ['id' => $row['id'], 'motivo' => $reason];
    }
    return $out;
  }

  /** @return list<array{id:string,nombre:string}> Funcionarios activos, para el responsable. */
  private function people(): array
  {
    $out = [];
    foreach ($this->db->getResults('SELECT id_empleado, nombre FROM `' . $this->db->table('jet_cct_funcionarios') . "` WHERE activo = 'Si' ORDER BY nombre") as $row) if (trim((string) $row['id_empleado']) !== '') $out[] = ['id' => trim((string) $row['id_empleado']), 'nombre' => trim((string) $row['nombre'])];
    return $out;
  }

  /** @return array{sin_incorporar:list<string>,mismo_barrio:list<array{0:string,1:string}>,propuestas:list<array{barrio:string,ruta:string,nota:string,criterio:string}>} */
  public static function proposals(): array
  {
    static $file = null;
    if ($file === null) {
      $json = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . self::PROPOSALS), true);
      $file = (is_array($json) ? $json : []) + ['sin_incorporar' => [], 'mismo_barrio' => [], 'propuestas' => []];
    }
    return $file;
  }

  public static function inCartagena(string $city): bool
  {
    $city = PropertyMapService::normalize($city);
    return $city === '' || str_starts_with($city, 'cartagena');
  }

  /** Kilómetros en línea recta. */
  public static function km(float $lat, float $lng, float $lat2, float $lng2): float
  {
    return hypot(($lng - $lng2) * 111.32 * cos(deg2rad(($lat + $lat2) / 2)), ($lat - $lat2) * 110.57);
  }

  /** @return list<string> */
  public function columnsOf(string $name): array
  {
    if (!isset($this->columns[$name])) {
      try {
        $this->columns[$name] = array_map('strval', $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite'
          ? array_column($this->db->getResults('PRAGMA table_info(`' . $this->db->table($name) . '`)'), 'name')
          : $this->db->getCol('SHOW COLUMNS FROM `' . $this->db->table($name) . '`'));
      } catch (\Throwable) {
        $this->columns[$name] = [];
      }
    }
    return $this->columns[$name];
  }
}
