<?php

declare(strict_types=1);

namespace SCM\Commercial\Locations;

use SCM\Commercial\Tools\PropertyMapService;
use SCM\Core\Database;

/**
 * Barrios oficiales de MIDAS (Alcaldía de Cartagena, los del Mapa de cobertura) que faltan en el catálogo de barrios
 * (Configuración › Ubicaciones, `wp_jet_cct_barrios`). Cada uno se crea como en Ubicaciones (LocationCatalogService):
 * Cartagena con su departamento y país, las coordenadas de un punto dentro del barrio en el mapa, y la ruta y el código
 * postal del barrio del catálogo más cercano si está a menos de {@see NEAR_KM} km (si no, quedan vacíos para asignarlos).
 * El código de Ciencuadras es el de Cartagena que llevan los demás ({@see CIENCUADRAS_CARTAGENA}); el de Fincaraíz se
 * homologa en portales-sucasa (Barrios › Fincaraíz), que busca el UUID con la llave de Fincaraíz.
 */
final class MidasNeighborhoodImport
{
  public const NEAR_KM = 1.0;
  public const CIENCUADRAS_CARTAGENA = '327';
  /** Tildes que MIDAS no escribe, por palabra. */
  private const ACCENTS = [
    'Jose' => 'José', 'Galan' => 'Galán', 'Junin' => 'Junín', 'Paraiso' => 'Paraíso', 'Republica' => 'República', 'Baru' => 'Barú',
    'Cesar' => 'César', 'Florez' => 'Flórez', 'Henequen' => 'Henequén', 'Jerusalen' => 'Jerusalén', 'Americas' => 'Américas',
    'Colombiaton' => 'Colombiatón',
  ];

  private PropertyMapService $map;

  public function __construct(private Database $db, ?PropertyMapService $map = null, private ?string $geojsonPath = null)
  {
    $this->map = $map ?? new PropertyMapService($db, $geojsonPath);
  }

  /**
   * Lo que se crearía: un barrio por cada territorio de MIDAS sin nombre (ni equivalencia) en el catálogo.
   * @return list<array{codigo:string,barrio:string,localidad:string,tipo:string,latitud:string,longitud:string,ruta_asignada:string,codigo_postal:string,vecino:string,km:float}>
   */
  public function plan(): array
  {
    $catalog = $this->db->getResults('SELECT * FROM `' . $this->db->table('jet_cct_barrios') . "` WHERE TRIM(COALESCE(`barrio`, '')) <> ''");
    $routes = array_map(static fn(array $row): string => trim((string) $row['ruta']), $this->db->getResults('SELECT `ruta` FROM `' . $this->db->table('jet_cct_rutas') . '`'));
    $covered = [];
    $neighbors = [];
    foreach ($catalog as $row) {
      $code = $this->map->byName((string) $row['barrio']);
      if ($code !== '') $covered[$code] = true;
      [$y, $x] = PropertyMapService::coordinates($row['latitud'] ?? '', $row['longitud'] ?? '');
      // Vecinos para la ruta y el código postal: solo los que caen dentro de algún barrio de Cartagena.
      if ($y !== null && $x !== null && $this->map->locate($y, $x) !== '') $neighbors[] = [$y, $x, $row];
    }
    $raw = @file_get_contents($this->geojsonPath ?? PropertyMapService::path());
    $geo = is_string($raw) ? json_decode($raw, true) : null;
    $out = [];
    foreach (is_array($geo) ? (array) ($geo['features'] ?? []) : [] as $feature) {
      $props = (array) ($feature['properties'] ?? []);
      $code = (string) ($props['codigo'] ?? '');
      if ($code === '' || isset($covered[$code])) continue;
      $point = $this->inside($code, (array) ($feature['geometry'] ?? []));
      if ($point === null) continue;
      [$lat, $lng] = $point;
      $best = null;
      $distance = INF;
      foreach ($neighbors as [$y, $x, $row]) {
        $km = hypot(($y - $lat) * 110.6, ($x - $lng) * 109.4);
        if ($km < $distance) { $distance = $km; $best = $row; }
      }
      $near = $best !== null && $distance <= self::NEAR_KM;
      $route = $near ? trim((string) ($best['ruta_asignada'] ?? '')) : '';
      $postal = $near ? (string) preg_replace('/\D/', '', (string) ($best['codigo_postal'] ?? '')) : '';
      $out[] = [
        'codigo' => $code,
        'barrio' => self::displayName((string) ($props['nombre'] ?? '')),
        'localidad' => (string) ($props['localidad'] ?? ''),
        'tipo' => (string) ($props['tipo'] ?? ''),
        'latitud' => number_format($lat, 7, '.', ''),
        'longitud' => number_format($lng, 7, '.', ''),
        'ruta_asignada' => in_array($route, $routes, true) ? $route : '',
        'codigo_postal' => strlen($postal) >= 6 && strlen($postal) <= 10 ? $postal : '',
        'vecino' => $best !== null ? trim((string) $best['barrio']) : '',
        'km' => $best !== null ? round($distance, 2) : 0.0,
      ];
    }
    usort($out, static fn(array $a, array $b): int => [$a['localidad'], $a['tipo'], $a['barrio']] <=> [$b['localidad'], $b['tipo'], $b['barrio']]);
    return $out;
  }

  /**
   * Crea los barrios del plan con LocationCatalogService (sus mismas validaciones) y antes escribe el respaldo con los
   * creados, para deshacerlo con {@see revert()}.
   * @return array{creados:int,respaldo:string}
   */
  public function apply(string $backupDir, string $employeeId): array
  {
    $plan = $this->plan();
    if ($plan === []) return ['creados' => 0, 'respaldo' => ''];
    $city = $this->db->getRow('SELECT `_ID` FROM `' . $this->db->table('jet_cct_ciudades') . "` WHERE LOWER(TRIM(`ciudad`)) = 'cartagena' ORDER BY `_ID` LIMIT 1");
    if (!is_array($city)) throw new \RuntimeException('No está la ciudad Cartagena en el catálogo de ciudades.');
    $table = $this->db->table('jet_cct_barrios');
    $hasCiencuadras = $this->hasColumn('jet_cct_barrios', 'ciencuadras_locality_id');
    $service = new LocationCatalogService($this->db);
    $created = [];
    foreach ($plan as $item) {
      $service->apply(['op' => 'save', 'tipo' => 'barrios', 'id' => 0, 'fields' => [
        'barrio' => $item['barrio'], 'ciudad_id' => (int) $city['_ID'], 'ruta_asignada' => $item['ruta_asignada'],
        'latitud' => $item['latitud'], 'longitud' => $item['longitud'], 'codigo_postal' => $item['codigo_postal'],
      ]], $employeeId);
      $id = (int) $this->db->getVar('SELECT MAX(`_ID`) FROM `' . $table . '` WHERE `barrio` = ?', [$item['barrio']]);
      if ($hasCiencuadras && $id > 0) $this->db->update($table, ['ciencuadras_locality_id' => self::CIENCUADRAS_CARTAGENA], ['_ID' => $id]);
      $created[] = ['_ID' => $id] + $item;
    }
    if (!is_dir($backupDir) && !mkdir($backupDir, 0775, true) && !is_dir($backupDir)) throw new \RuntimeException('No se pudo crear ' . $backupDir);
    $file = rtrim($backupDir, '/\\') . '/barrios-midas-agregados-' . date('Y-m-d-His') . '.json';
    file_put_contents($file, (string) json_encode(['creados' => $created], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return ['creados' => count($created), 'respaldo' => $file];
  }

  /** Quita los barrios que creó {@see apply()} según su respaldo (solo si siguen con el mismo nombre). */
  public function revert(string $file): int
  {
    $raw = @file_get_contents($file);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data) || !is_array($data['creados'] ?? null)) throw new \InvalidArgumentException('No se pudo leer el respaldo ' . $file);
    $removed = 0;
    foreach ($data['creados'] as $item) {
      $removed += $this->db->delete($this->db->table('jet_cct_barrios'), ['_ID' => (int) $item['_ID'], 'barrio' => (string) $item['barrio']]);
    }
    return $removed;
  }

  public static function displayName(string $name): string
  {
    $name = trim((string) preg_replace('/\s+-\s+/', ' ', $name));
    return (string) preg_replace_callback('/\p{L}+/u', static fn(array $m): string => self::ACCENTS[$m[0]] ?? $m[0], $name);
  }

  /**
   * Un punto dentro del barrio: el centroide de su polígono más grande o, si cae fuera (forma cóncava), el medio del
   * tramo más ancho de la línea horizontal que pasa por él. @param array<string,mixed> $geometry @return array{0:float,1:float}|null
   */
  private function inside(string $code, array $geometry): ?array
  {
    $polygons = ($geometry['type'] ?? '') === 'MultiPolygon' ? (array) ($geometry['coordinates'] ?? []) : [(array) ($geometry['coordinates'] ?? [])];
    $ring = [];
    $largest = -1.0;
    foreach ($polygons as $polygon) {
      $outer = array_values((array) ($polygon[0] ?? []));
      $area = abs(self::area($outer));
      if (count($outer) >= 3 && $area > $largest) { $largest = $area; $ring = $outer; }
    }
    if ($ring === []) return null;
    [$cx, $cy] = self::centroid($ring);
    if ($this->map->locate($cy, $cx) === $code) return [$cy, $cx];
    $cuts = [];
    $count = count($ring);
    for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
      [$xi, $yi] = [(float) $ring[$i][0], (float) $ring[$i][1]];
      [$xj, $yj] = [(float) $ring[$j][0], (float) $ring[$j][1]];
      if (($yi > $cy) !== ($yj > $cy)) $cuts[] = $xi + ($cy - $yi) * ($xj - $xi) / ($yj - $yi);
    }
    sort($cuts);
    $best = null;
    for ($k = 0; $k + 1 < count($cuts); $k += 2) {
      if ($best === null || $cuts[$k + 1] - $cuts[$k] > $best[1] - $best[0]) $best = [$cuts[$k], $cuts[$k + 1]];
    }
    if ($best !== null && $this->map->locate($cy, ($best[0] + $best[1]) / 2) === $code) return [$cy, ($best[0] + $best[1]) / 2];
    return null;
  }

  /** @param list<mixed> $ring */
  private static function area(array $ring): float
  {
    $sum = 0.0;
    $count = count($ring);
    for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) $sum += (float) $ring[$j][0] * (float) $ring[$i][1] - (float) $ring[$i][0] * (float) $ring[$j][1];
    return $sum / 2;
  }

  /** @param list<mixed> $ring @return array{0:float,1:float} */
  private static function centroid(array $ring): array
  {
    $area = self::area($ring);
    if (abs($area) < 1e-12) {
      return [array_sum(array_map(static fn($p): float => (float) $p[0], $ring)) / count($ring), array_sum(array_map(static fn($p): float => (float) $p[1], $ring)) / count($ring)];
    }
    $cx = 0.0;
    $cy = 0.0;
    $count = count($ring);
    for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
      $f = (float) $ring[$j][0] * (float) $ring[$i][1] - (float) $ring[$i][0] * (float) $ring[$j][1];
      $cx += ((float) $ring[$j][0] + (float) $ring[$i][0]) * $f;
      $cy += ((float) $ring[$j][1] + (float) $ring[$i][1]) * $f;
    }
    return [$cx / (6 * $area), $cy / (6 * $area)];
  }

  private function hasColumn(string $table, string $column): bool
  {
    $statement = $this->db->pdo()->query('SELECT * FROM `' . $this->db->table($table) . '` LIMIT 0');
    if ($statement === false) return false;
    for ($i = 0; $i < $statement->columnCount(); $i++) {
      $meta = $statement->getColumnMeta($i);
      if (is_array($meta) && $meta['name'] === $column) return true;
    }
    return false;
  }
}
