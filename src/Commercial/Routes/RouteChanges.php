<?php

declare(strict_types=1);

namespace SCM\Commercial\Routes;

use SCM\Commercial\Calendar\CalendarTransportZones;
use SCM\Commercial\Tools\PropertyMapService;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Los cambios de las rutas de avisos, con su motivo y su historial (wp_scm_route_changes). Cada guardado es un lote que se
 * puede revisar antes y deshacer después; deshacer agrega filas, nunca borra las que había. La primera vez se anota cómo
 * estaban los barrios (tipo «inicial»): de ahí hacia atrás no se sabe desde cuándo tenían esa ruta.
 *
 * Al cambiar la ruta de un barrio pasan con él sus inmuebles que iban por la ruta de antes. Los que van por otra se dejan,
 * salvo que la persona lo pida. Los avisos ya registrados (jet_cct_retoques) guardan la ruta de ese día y no se tocan.
 */
final class RouteChanges
{
  public const MAX = 300;
  private const FIELDS = ['lote', 'tipo', 'id_barrio', 'barrio', 'id_ruta_antes', 'ruta_antes', 'id_ruta', 'ruta', 'datos', 'motivo', 'origen', 'deshace', 'id_empleado', 'fecha'];

  private string $table;
  private bool $ready = false;
  private RouteCatalog $catalog;

  public function __construct(private Database $db, ?RouteCatalog $catalog = null)
  {
    $this->table = $db->table('scm_route_changes');
    $this->catalog = $catalog ?? new RouteCatalog($db);
  }

  /**
   * Qué pasaría: por barrio, cuántos inmuebles y avisos cambian de ruta y cuáles van hoy por otra. No escribe nada.
   * @param array<string,mixed> $input cambios [{id, antes, ruta}] y otras
   * @return array{cambios:list<array<string,mixed>>,rutas:list<array<string,mixed>>,inmuebles:int,avisos:int,otras:int}
   */
  public function preview(array $input): array
  {
    [$plan, $neighborhoods, $properties] = $this->plan($input, false);
    $routes = [];
    foreach ($this->catalog->routes() as $route) $routes[$route['id']] = ['id' => $route['id'], 'nombre' => $route['nombre'], 'color' => $route['color'], 'antes' => 0, 'despues' => 0, 'barrios_antes' => 0, 'barrios_despues' => 0];
    $ids = array_column($routes, 'id', 'nombre');
    $target = $moved = [];
    foreach ($plan as $change) {
      $target[$change['id']] = $change['ruta'];
      foreach ($change['mueve'] as $codes) foreach ($codes as $code) $moved[$code] = $change['ruta'];
    }
    foreach ($neighborhoods as $row) {
      if (isset($routes[$row['ruta']])) $routes[$row['ruta']]['barrios_antes']++;
      $after = $target[$row['id']] ?? $row['ruta'];
      if (isset($routes[$after])) $routes[$after]['barrios_despues']++;
    }
    foreach ($properties as $list) foreach ($list as $property) {
      if (!$property['aviso']) continue;
      $before = (int) ($ids[$property['ruta']] ?? 0);
      if (isset($routes[$before])) $routes[$before]['antes']++;
      $after = $moved[$property['codigo']] ?? $before;
      if (isset($routes[$after])) $routes[$after]['despues']++;
    }
    return ['cambios' => array_map(static fn(array $change): array => array_diff_key($change, ['mueve' => 1]), $plan),
      'rutas' => array_values(array_filter($routes, static fn(array $route): bool => $route['antes'] !== $route['despues'] || $route['barrios_antes'] !== $route['barrios_despues'])),
      'inmuebles' => array_sum(array_column($plan, 'inmuebles')), 'avisos' => array_sum(array_column($plan, 'avisos')), 'otras' => array_sum(array_map(static fn(array $change): int => count($change['otras']), $plan))];
  }

  /**
   * Guarda la ruta de uno o varios barrios.
   * @param array<string,mixed> $input Lo mismo de preview() y el motivo.
   */
  public function saveRoutes(array $input, string $employee, int $now): string
  {
    $reason = self::reason($input);
    return $this->batch($employee, $now, $reason, function (callable $write) use ($input): string {
      [$plan] = $this->plan($input, true);
      foreach ($plan as $change) {
        if ($change['antes'] !== $change['ruta']) $this->setRoute($change['id'], $change['ruta_nombre']);
        foreach ($change['mueve'] as $codes) $this->moveProperties($codes, $change['ruta_nombre']);
        $write(['tipo' => 'ruta', 'id_barrio' => $change['id'], 'barrio' => $change['nombre'], 'id_ruta_antes' => $change['antes'], 'ruta_antes' => $change['antes_nombre'], 'id_ruta' => $change['ruta'], 'ruta' => $change['ruta_nombre'], 'datos' => ['inmuebles' => (object) $change['mueve']]]);
      }
      $total = array_sum(array_column($plan, 'inmuebles'));
      return count($plan) === 1 ? $plan[0]['nombre'] . ($plan[0]['ruta'] > 0 ? ' queda en la ' . RouteCatalog::label($plan[0]['ruta_nombre']) : ' queda sin ruta') . self::with($total) : 'Se cambiaron ' . count($plan) . ' barrios' . self::with($total);
    });
  }

  private static function with(int $properties): string
  {
    return $properties === 0 ? '.' : ', con ' . $properties . ($properties === 1 ? ' inmueble.' : ' inmuebles.');
  }

  /** Quién responde por una ruta; vacío la deja sin responsable. @param array<string,mixed> $input ruta, persona y motivo */
  public function saveResponsible(array $input, string $employee, int $now): string
  {
    $route = $this->route((int) ($input['ruta'] ?? 0));
    $person = trim(is_scalar($input['persona'] ?? null) ? (string) $input['persona'] : '');
    $name = '';
    if ($person !== '') {
      $row = $this->db->getRow('SELECT nombre FROM `' . $this->db->table('jet_cct_funcionarios') . "` WHERE TRIM(id_empleado) = ? AND activo = 'Si' LIMIT 1", [$person]);
      if ($row === null) throw new \InvalidArgumentException('Elige un funcionario activo.');
      $name = trim((string) $row['nombre']);
    }
    $reason = self::reason($input);
    $current = $this->responsibles()[$route['id']] ?? '';
    if ($current === $person) throw new \InvalidArgumentException($person === '' ? 'Esa ruta ya está sin responsable.' : $name . ' ya es responsable de esa ruta.');
    return $this->batch($employee, $now, $reason, function (callable $write) use ($route, $person, $name, $current): string {
      $write(['tipo' => 'responsable', 'id_ruta_antes' => $route['id'], 'ruta_antes' => $route['nombre'], 'id_ruta' => $route['id'], 'ruta' => $route['nombre'], 'datos' => ['antes' => $current, 'despues' => $person, 'nombre' => $name]]);
      return $person === '' ? 'La ' . RouteCatalog::label($route['nombre']) . ' queda sin responsable.' : $name . ' queda como responsable de la ' . RouteCatalog::label($route['nombre']) . '.';
    });
  }

  /** Corrige el punto del barrio en el catálogo. No mueve sus inmuebles. @param array<string,mixed> $input id, lat, lng y motivo */
  public function saveLocation(array $input, string $employee, int $now): string
  {
    $id = (int) ($input['id'] ?? 0);
    [$lat, $lng] = PropertyMapService::coordinates($input['lat'] ?? '', $input['lng'] ?? '');
    if ($lat === null || $lng === null) throw new \InvalidArgumentException('Toca en el mapa dónde queda el barrio.');
    return $this->batch($employee, $now, self::reason($input), function (callable $write) use ($id, $lat, $lng): string {
      $row = $this->barrio($id, true);
      $after = [number_format($lat, 6, '.', ''), number_format($lng, 6, '.', '')];
      $this->db->update($this->db->table('jet_cct_barrios'), ['latitud' => $after[0], 'longitud' => $after[1], 'cct_modified' => date('Y-m-d H:i:s')], ['_ID' => $id]);
      $write(['tipo' => 'ubicacion', 'id_barrio' => $id, 'barrio' => (string) $row['barrio'], 'datos' => ['antes' => [(string) ($row['latitud'] ?? ''), (string) ($row['longitud'] ?? '')], 'despues' => $after]]);
      return 'Se corrigió la ubicación de ' . $row['barrio'] . '.';
    });
  }

  /** Un barrio sin ruta que la empresa no atiende: deja de salir como pendiente. @param array<string,mixed> $input id, fuera y motivo */
  public function saveCoverage(array $input, string $employee, int $now): string
  {
    $id = (int) ($input['id'] ?? 0);
    $out = filter_var($input['fuera'] ?? false, FILTER_VALIDATE_BOOLEAN);
    return $this->batch($employee, $now, self::reason($input), function (callable $write) use ($id, $out): string {
      $row = $this->barrio($id, true);
      if ($out && trim((string) ($row['ruta_asignada'] ?? '')) !== '') throw new \InvalidArgumentException($row['barrio'] . ' tiene ruta: quítasela primero.');
      if (isset($this->outside()[$id]) === $out) throw new \InvalidArgumentException($out ? $row['barrio'] . ' ya está fuera de cobertura.' : $row['barrio'] . ' ya está en cobertura.');
      $write(['tipo' => 'cobertura', 'id_barrio' => $id, 'barrio' => (string) $row['barrio'], 'datos' => ['antes' => !$out, 'fuera' => $out]]);
      return $row['barrio'] . ($out ? ' queda fuera de cobertura: ya no sale como pendiente.' : ' vuelve a salir entre los barrios sin ruta.');
    });
  }

  /**
   * Une dos registros del mismo barrio: queda uno y los inmuebles del otro toman su nombre y su ruta. Los avisos, las tareas y
   * las llamadas de antes conservan lo que decían.
   * @param array<string,mixed> $input queda, sobra y motivo
   */
  public function saveMerge(array $input, ?Settings $settings, string $employee, int $now): string
  {
    [$keepId, $dropId] = [(int) ($input['queda'] ?? 0), (int) ($input['sobra'] ?? 0)];
    if ($keepId === $dropId) throw new \InvalidArgumentException('Elige dos barrios distintos.');
    return $this->batch($employee, $now, self::reason($input), function (callable $write) use ($keepId, $dropId, $settings): string {
      [$keep, $drop] = [$this->barrio($keepId, true), $this->barrio($dropId, true)];
      $city = static fn(array $row): string => RouteCatalog::inCartagena((string) ($row['ciudad'] ?? '')) ? 'cartagena' : PropertyMapService::normalize((string) $row['ciudad']);
      if ($city($keep) !== $city($drop)) throw new \InvalidArgumentException('Son de ciudades distintas: no son el mismo barrio.');
      foreach (CalendarTransportZones::all($settings) as $zone) if (in_array($dropId, $zone['barrios'], true)) throw new \InvalidArgumentException($drop['barrio'] . ' está en la zona de transporte «' . $zone['nombre'] . '»: cámbialo primero en Configuración › Actividades comerciales.');
      $neighborhoods = $this->catalog->neighborhoods();
      $own = $this->catalog->propertiesByNeighborhood($neighborhoods)[$dropId] ?? [];
      $route = trim((string) ($keep['ruta_asignada'] ?? ''));
      $before = [];
      foreach ($own as $property) $before[$property['ruta']][] = $property['codigo'];
      foreach ($before as $codes) {
        $this->moveProperties($codes, $route !== '' ? $route : null, (string) $keep['barrio']);
      }
      // Lo que el registro que sobra sabe y el otro no (portales, código postal) no se pierde.
      $fill = [];
      foreach ($drop as $column => $value) if (!str_starts_with((string) $column, 'cct_') && !in_array($column, ['_ID', 'barrio', 'ruta_asignada', 'latitud', 'longitud'], true) && trim((string) $value) !== '' && trim((string) ($keep[$column] ?? '')) === '') $fill[$column] = $value;
      if ($fill !== []) $this->db->update($this->db->table('jet_cct_barrios'), $fill, ['_ID' => $keepId]);
      $this->db->delete($this->db->table('jet_cct_barrios'), ['_ID' => $dropId]);
      $write(['tipo' => 'union', 'id_barrio' => $keepId, 'barrio' => (string) $keep['barrio'], 'ruta' => $route, 'ruta_antes' => trim((string) ($drop['ruta_asignada'] ?? '')), 'datos' => ['registro' => $drop, 'completo' => array_keys($fill), 'inmuebles' => (object) $before]]);
      return $drop['barrio'] . ' (registro ' . $dropId . ') quedó unido a ' . $keep['barrio'] . ' (registro ' . $keepId . ')' . self::with(count($own));
    });
  }

  /**
   * Devuelve un lote a como estaba. Si algo de ese lote cambió después, no se deshace a medias: dice qué.
   * @param array<string,mixed> $input lote y motivo
   */
  public function undo(array $input, string $employee, int $now): string
  {
    $batch = is_scalar($input['lote'] ?? null) ? (string) $input['lote'] : '';
    if (preg_match('/^[a-f0-9]{12}$/D', $batch) !== 1) throw new \InvalidArgumentException('Elige qué cambio deshacer.');
    return $this->batch($employee, $now, self::reason($input), function (callable $write) use ($batch): string {
      $rows = $this->db->getResults("SELECT * FROM `{$this->table}` WHERE lote = ? ORDER BY id DESC" . $this->lock(), [$batch]);
      if ($rows === [] || (string) $rows[0]['tipo'] === 'inicial') throw new \InvalidArgumentException('Ese cambio ya no existe.');
      if ((string) $rows[0]['deshace'] !== '') throw new \InvalidArgumentException('Eso ya fue una vuelta atrás. Haz el cambio de nuevo.');
      if ($this->db->getVar("SELECT 1 FROM `{$this->table}` WHERE deshace = ? LIMIT 1", [$batch]) !== null) throw new \InvalidArgumentException('Ese cambio ya se deshizo.');
      foreach ($rows as $row) $this->undoRow($row, $batch, $write);
      return count($rows) === 1 ? 'Se deshizo el cambio.' : 'Se deshicieron los ' . count($rows) . ' cambios de ese guardado.';
    });
  }

  /** @param array<string,mixed> $row */
  private function undoRow(array $row, string $batch, callable $write): void
  {
    $data = json_decode((string) $row['datos'], true) ?: [];
    $id = (int) $row['id_barrio'];
    $later = static fn(string $what): \InvalidArgumentException => new \InvalidArgumentException($what . ' cambió después: no se puede deshacer. Corrígelo a mano.');
    $back = ['tipo' => $row['tipo'], 'id_barrio' => $id, 'barrio' => $row['barrio'], 'id_ruta_antes' => $row['id_ruta'], 'ruta_antes' => $row['ruta'], 'id_ruta' => $row['id_ruta_antes'], 'ruta' => $row['ruta_antes'], 'deshace' => $batch];
    if ($row['tipo'] === 'responsable') {
      if (($this->responsibles()[(int) $row['id_ruta']] ?? '') !== (string) $data['despues']) throw $later('El responsable de la ' . RouteCatalog::label((string) $row['ruta']));
      $write($back + ['datos' => ['antes' => $data['despues'], 'despues' => $data['antes']]]);
      return;
    }
    $barrio = $this->barrio($id, true);
    if ($row['tipo'] === 'cobertura') {
      if (isset($this->outside()[$id]) !== (bool) $data['fuera'] || trim((string) ($barrio['ruta_asignada'] ?? '')) !== '') throw $later((string) $row['barrio']);
      $write($back + ['datos' => ['antes' => $data['fuera'], 'fuera' => $data['antes']]]);
      return;
    }
    if ($row['tipo'] === 'ubicacion') {
      if ([(string) $barrio['latitud'], (string) $barrio['longitud']] !== $data['despues']) throw $later((string) $row['barrio']);
      $this->db->update($this->db->table('jet_cct_barrios'), ['latitud' => $data['antes'][0], 'longitud' => $data['antes'][1], 'cct_modified' => date('Y-m-d H:i:s')], ['_ID' => $id]);
      $write($back + ['datos' => ['antes' => $data['despues'], 'despues' => $data['antes']]]);
      return;
    }
    if (trim((string) ($barrio['ruta_asignada'] ?? '')) !== (string) $row['ruta']) throw $later('La ruta de ' . $row['barrio']);
    $moved = is_array($data['inmuebles'] ?? null) ? $data['inmuebles'] : [];
    if ($row['tipo'] === 'union') {
      $record = $data['registro'];
      if ($this->db->getVar('SELECT 1 FROM `' . $this->db->table('jet_cct_barrios') . '` WHERE _ID = ?', [(int) $record['_ID']]) !== null) throw $later((string) $record['barrio']);
      $this->db->insert($this->db->table('jet_cct_barrios'), array_intersect_key($record, array_flip($this->catalog->columnsOf('jet_cct_barrios'))));
      if ($data['completo'] !== []) $this->db->update($this->db->table('jet_cct_barrios'), array_fill_keys($data['completo'], ''), ['_ID' => $id]);
      foreach ($moved as $route => $codes) $this->moveProperties($this->stillOn($codes, (string) $row['ruta'], (string) $barrio['barrio']), (string) $route, (string) $record['barrio']);
      $write($back + ['datos' => ['separado' => (int) $record['_ID'], 'inmuebles' => (object) $moved]]);
      return;
    }
    if ((string) $row['ruta_antes'] !== (string) $row['ruta']) $this->setRoute($id, (string) $row['ruta_antes']);
    $restored = [];
    foreach ($moved as $route => $codes) {
      $codes = $this->stillOn($codes, (string) $row['ruta'], null);
      $this->moveProperties($codes, (string) $route);
      if ($codes !== []) $restored[(string) $row['ruta']] = [...($restored[(string) $row['ruta']] ?? []), ...$codes];
    }
    $write($back + ['datos' => ['inmuebles' => (object) $restored]]);
  }

  /**
   * El historial, del más nuevo al más viejo.
   * @return list<array<string,mixed>>
   */
  public function history(int $limit = 60): array
  {
    if (!$this->exists()) return [];
    $rows = $this->db->getResults("SELECT * FROM `{$this->table}` WHERE tipo <> 'inicial' ORDER BY id DESC LIMIT " . max(1, $limit * 40));
    $names = [];
    foreach ($this->db->getResults('SELECT id_empleado, nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '`') as $person) $names[trim((string) $person['id_empleado'])] = trim((string) $person['nombre']);
    $undone = array_flip(array_filter(array_column($rows, 'deshace')));
    $out = [];
    foreach ($rows as $row) {
      $batch = (string) $row['lote'];
      $out[$batch] ??= ['lote' => $batch, 'fecha' => date('d/m/Y H:i', (int) $row['fecha']), 'quien' => $names[(string) $row['id_empleado']] ?? 'Funcionario', 'motivo' => (string) $row['motivo'], 'lineas' => [], 'inmuebles' => 0, 'deshecho' => isset($undone[$batch]), 'vuelta' => (string) $row['deshace'] !== ''];
      $data = json_decode((string) $row['datos'], true) ?: [];
      $out[$batch]['inmuebles'] += array_sum(array_map('count', is_array($data['inmuebles'] ?? null) ? $data['inmuebles'] : []));
      array_unshift($out[$batch]['lineas'], self::line($row, $data, $names));
    }
    return array_slice(array_values($out), 0, $limit);
  }

  /** @param array<string,mixed> $row @param array<string,mixed> $data @param array<string,string> $names */
  private static function line(array $row, array $data, array $names): string
  {
    $route = RouteCatalog::label(...);
    return match ((string) $row['tipo']) {
      'responsable' => $route((string) $row['ruta']) . ': responsable ' . (($data['despues'] ?? '') === '' ? 'ninguno' : ($names[$data['despues']] ?? 'Funcionario ' . $data['despues'])),
      'ubicacion' => $row['barrio'] . ': se corrigió su ubicación',
      'cobertura' => $row['barrio'] . (!empty($data['fuera']) ? ': fuera de cobertura' : ': en cobertura'),
      'union' => isset($data['separado']) ? $row['barrio'] . ': se separó el registro ' . $data['separado'] : $row['barrio'] . ': se le unió ' . ($data['registro']['barrio'] ?? '') . ' (registro ' . ($data['registro']['_ID'] ?? '') . ')',
      default => (string) $row['ruta_antes'] === (string) $row['ruta'] ? $row['barrio'] . ': sus inmuebles pasan a la ' . $route((string) $row['ruta']) : $row['barrio'] . ': de ' . $route((string) $row['ruta_antes']) . ' a ' . $route((string) $row['ruta']),
    };
  }

  /** Responsable vigente de cada ruta. @return array<int,string> id de ruta => id_empleado */
  public function responsibles(): array
  {
    $out = [];
    foreach ($this->rowsOf('responsable') as $row) $out[(int) $row['id_ruta']] = (string) ((json_decode((string) $row['datos'], true) ?: [])['despues'] ?? '');
    return array_filter($out, static fn(string $id): bool => $id !== '');
  }

  /** Barrios fuera de cobertura. Ponerles ruta los devuelve. @return array<int,true> */
  public function outside(): array
  {
    $out = [];
    foreach ($this->rowsOf('cobertura', 'ruta') as $row) {
      if ($row['tipo'] === 'cobertura' && !empty((json_decode((string) $row['datos'], true) ?: [])['fuera'])) $out[(int) $row['id_barrio']] = true;
      elseif ($row['tipo'] === 'cobertura' || (int) $row['id_ruta'] > 0) unset($out[(int) $row['id_barrio']]);
    }
    return $out;
  }

  /**
   * Para los cambios que se hacen en otra pantalla (Ubicaciones, ingreso de un barrio): deja lista la tabla antes de abrir la
   * transacción, porque crearla la cerraría.
   */
  public function prepare(): void
  {
    $this->ensureTable();
  }

  /** Anota un cambio de ruta hecho en otra pantalla, donde los inmuebles no cambian. Va en la transacción de quien llama. */
  public function record(int $barrioId, string $name, string $before, string $after, string $origin, string $employee, int $now, string $batch = ''): void
  {
    if (trim($before) === trim($after) || !$this->exists()) return;
    $ids = array_column($this->catalog->routes(), 'id', 'nombre');
    $this->write(['lote' => $batch !== '' ? $batch : self::newBatch(), 'tipo' => 'ruta', 'id_barrio' => $barrioId, 'barrio' => $name, 'id_ruta_antes' => $ids[trim($before)] ?? 0, 'ruta_antes' => trim($before), 'id_ruta' => $ids[trim($after)] ?? 0, 'ruta' => trim($after),
      'datos' => ['inmuebles' => new \stdClass()], 'motivo' => $origin === 'ubicaciones' ? 'Cambio en Configuración › Ubicaciones' : 'Barrio nuevo', 'origen' => $origin, 'id_empleado' => $employee, 'fecha' => $now]);
  }

  public static function newBatch(): string
  {
    return bin2hex(random_bytes(6));
  }

  /**
   * Revisa lo pedido contra lo que hay ahora.
   * @param array<string,mixed> $input
   * @return array{0:list<array<string,mixed>>,1:array<int,array<string,mixed>>,2:array<int,list<array<string,mixed>>>}
   */
  private function plan(array $input, bool $lock): array
  {
    $sent = is_array($input['cambios'] ?? null) ? array_values($input['cambios']) : [];
    if ($sent === []) throw new \InvalidArgumentException('No hay cambios para guardar.');
    if (count($sent) > self::MAX) throw new \InvalidArgumentException('Son demasiados barrios a la vez: guarda por partes.');
    $others = filter_var($input['otras'] ?? false, FILTER_VALIDATE_BOOLEAN);
    // Un solo inmueble, desde Avisos por resolver: los demás del barrio no se tocan.
    $only = trim(is_scalar($input['solo'] ?? null) ? (string) $input['solo'] : '');
    if ($lock && $this->lock() !== '') $this->db->getResults('SELECT _ID FROM `' . $this->db->table('jet_cct_barrios') . '`' . $this->lock());
    $routes = $this->catalog->routes();
    $names = array_column($routes, 'nombre', 'id');
    $neighborhoods = $this->catalog->neighborhoods($routes);
    $properties = $this->catalog->propertiesByNeighborhood($neighborhoods);
    $plan = [];
    foreach ($sent as $change) {
      if (!is_array($change)) throw new \InvalidArgumentException('No se entendió uno de los cambios.');
      [$id, $before, $after] = [(int) ($change['id'] ?? 0), (int) ($change['antes'] ?? 0), (int) ($change['ruta'] ?? 0)];
      $row = $neighborhoods[$id] ?? null;
      if ($row === null || isset($plan[$id])) throw new \InvalidArgumentException($row === null ? 'Uno de los barrios ya no existe. Vuelve a abrir el editor.' : $row['nombre'] . ' está dos veces.');
      if ($after !== 0 && !isset($names[$after])) throw new \InvalidArgumentException('Elige una ruta que exista para ' . $row['nombre'] . '.');
      if ($row['ruta'] !== $before) throw new \InvalidArgumentException('Otra persona cambió la ruta de ' . $row['nombre'] . ' mientras editabas. Vuelve a abrir el editor.');
      if ($before === $after && ($after === 0 || !$others)) throw new \InvalidArgumentException($row['nombre'] . ' ya tiene esa ruta.');
      [$old, $new] = [$names[$before] ?? '', $names[$after] ?? ''];
      $move = $other = [];
      $signs = 0;
      foreach ($properties[$id] ?? [] as $property) {
        if ($only !== '' && $property['codigo'] !== $only) continue;
        $follows = $property['ruta'] === '' || $property['ruta'] === $old;
        if (!$follows && $property['publicado'] && $property['ruta'] !== $new) $other[] = ['codigo' => $property['codigo'], 'ruta' => $property['ruta']];
        // Sin ruta nueva no hay a dónde pasarlos: conservan la suya.
        if ($new === '' || $property['ruta'] === $new || !($follows || ($others && $property['publicado']))) continue;
        $move[$property['ruta']][] = $property['codigo'];
        if ($property['aviso']) $signs++;
      }
      if ($only !== '' && ($before !== $after || $move === [])) throw new \InvalidArgumentException('El #' . $only . ' ya cambió. Actualiza la página.');
      $plan[$id] = ['id' => $id, 'nombre' => $row['nombre'], 'antes' => $before, 'antes_nombre' => $old, 'ruta' => $after, 'ruta_nombre' => $new, 'inmuebles' => array_sum(array_map('count', $move)), 'avisos' => $signs, 'otras' => $other, 'mueve' => $move];
    }
    return [array_values($plan), $neighborhoods, $properties];
  }

  private function setRoute(int $id, string $route): void
  {
    $this->db->update($this->db->table('jet_cct_barrios'), ['ruta_asignada' => $route, 'cct_modified' => date('Y-m-d H:i:s')], ['_ID' => $id]);
  }

  /**
   * Cambia la ruta (y el nombre del barrio, al unir) en el inmueble y en su ficha web. No toca cct_modified: no es una
   * actualización del inmueble.
   * @param list<string> $codes
   */
  private function moveProperties(array $codes, ?string $route, ?string $neighborhood = null): void
  {
    $set = array_filter(['ruta' => $route, 'barrio' => $neighborhood], static fn(?string $value): bool => $value !== null);
    if ($set === []) return;
    foreach (array_chunk(array_map('strval', $codes), 300) as $chunk) {
      $in = implode(',', array_fill(0, count($chunk), '?'));
      foreach ($set as $column => $value) {
        $this->db->pdo()->prepare('UPDATE `' . $this->db->table('jet_cct_inmuebles') . "` SET `{$column}` = ? WHERE codigo IN ({$in})")->execute([$value, ...$chunk]);
        $this->db->pdo()->prepare('UPDATE `' . $this->db->table('postmeta') . "` SET meta_value = ? WHERE meta_key = ? AND post_id IN ({$in})")->execute([$value, $column, ...$chunk]);
      }
    }
  }

  /** De esos inmuebles, los que siguen como los dejó el cambio. @param list<string> $codes @return list<string> */
  private function stillOn(array $codes, string $route, ?string $neighborhood): array
  {
    $out = [];
    foreach (array_chunk(array_map('strval', $codes), 300) as $chunk) {
      foreach ($this->db->getResults('SELECT codigo, ruta, barrio FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $row) {
        if (($route === '' || trim((string) $row['ruta']) === $route) && ($neighborhood === null || trim((string) $row['barrio']) === $neighborhood)) $out[] = trim((string) $row['codigo']);
      }
    }
    return array_values(array_unique($out));
  }

  /** @return array{id:int,nombre:string} */
  private function route(int $id): array
  {
    foreach ($this->catalog->routes() as $route) if ($route['id'] === $id) return $route;
    throw new \InvalidArgumentException('Elige una ruta que exista.');
  }

  /** @return array<string,mixed> */
  private function barrio(int $id, bool $lock): array
  {
    $row = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_barrios') . '` WHERE _ID = ?' . ($lock ? $this->lock() : ''), [$id]);
    if ($row === null) throw new \InvalidArgumentException('Ese barrio ya no existe. Vuelve a abrir el editor.');
    return $row;
  }

  /** @param array<string,mixed> $input */
  private static function reason(array $input): string
  {
    $reason = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_scalar($input['motivo'] ?? null) ? (string) $input['motivo'] : ''))), 0, 300, 'UTF-8');
    if (mb_strlen($reason, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe el motivo en pocas palabras.');
    return $reason;
  }

  /** Todo o nada, con el mismo lote. @param callable(callable):string $work */
  private function batch(string $employee, int $now, string $reason, callable $work): string
  {
    if (trim($employee) === '') throw new \InvalidArgumentException('No se sabe quién hace el cambio: vuelve a entrar.');
    $this->ensureTable();
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $batch = self::newBatch();
      $message = $work(fn(array $row) => $this->write($row + ['lote' => $batch, 'motivo' => $reason, 'origen' => 'mapa', 'id_empleado' => $employee, 'fecha' => $now]));
      $pdo->commit();
      return $message;
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
  }

  /** @param array<string,mixed> $row */
  private function write(array $row): void
  {
    $row['datos'] = json_encode($row['datos'] ?? new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    $row += ['id_barrio' => 0, 'barrio' => '', 'id_ruta_antes' => 0, 'ruta_antes' => '', 'id_ruta' => 0, 'ruta' => '', 'deshace' => ''];
    $this->db->insert($this->table, array_intersect_key($row, array_flip(self::FIELDS)));
  }

  /** @return list<array<string,mixed>> */
  private function rowsOf(string ...$types): array
  {
    if (!$this->exists()) return [];
    return $this->db->getResults("SELECT tipo, id_barrio, id_ruta, datos FROM `{$this->table}` WHERE tipo IN (" . implode(',', array_fill(0, count($types), '?')) . ') ORDER BY id', $types);
  }

  private function lock(): string
  {
    return $this->db->pdo()->inTransaction() && $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
  }

  /** Si ya hay historial. Leer nunca crea la tabla. */
  private function exists(): bool
  {
    if ($this->ready) return true;
    try {
      $this->db->getVar("SELECT 1 FROM `{$this->table}` LIMIT 1");
      return $this->ready = true;
    } catch (\Throwable) {
      return false;
    }
  }

  private function ensureTable(): void
  {
    if ($this->exists()) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id {$key}, lote VARCHAR(12) NOT NULL, tipo VARCHAR(20) NOT NULL, id_barrio BIGINT NOT NULL DEFAULT 0, barrio VARCHAR(120) NOT NULL DEFAULT '',"
      . " id_ruta_antes BIGINT NOT NULL DEFAULT 0, ruta_antes VARCHAR(60) NOT NULL DEFAULT '', id_ruta BIGINT NOT NULL DEFAULT 0, ruta VARCHAR(60) NOT NULL DEFAULT '', datos " . ($mysql ? 'LONGTEXT' : 'TEXT') . ' NOT NULL,'
      . " motivo VARCHAR(300) NOT NULL DEFAULT '', origen VARCHAR(20) NOT NULL DEFAULT '', deshace VARCHAR(12) NOT NULL DEFAULT '', id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL"
      . ($mysql ? ', KEY lote (lote), KEY tipo (tipo, id_barrio), KEY deshace (deshace)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
    // Cómo estaban las rutas cuando empezó el historial.
    $names = array_column($this->catalog->routes(), 'nombre', 'id');
    $batch = self::newBatch();
    foreach ($this->catalog->neighborhoods() as $row) {
      if ($row['ruta'] > 0) $this->write(['lote' => $batch, 'tipo' => 'inicial', 'id_barrio' => $row['id'], 'barrio' => $row['nombre'], 'id_ruta' => $row['ruta'], 'ruta' => $names[$row['ruta']], 'motivo' => 'Así estaba al empezar el historial', 'fecha' => time()]);
    }
  }
}
