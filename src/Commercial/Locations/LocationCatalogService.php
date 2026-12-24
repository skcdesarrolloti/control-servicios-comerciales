<?php

declare(strict_types=1);

namespace SCM\Commercial\Locations;

use PDO;
use SCM\Commercial\Routes\RouteChanges;
use SCM\Core\Database;

/**
 * Configuración › Inmuebles › Ubicaciones: barrios, rutas, ciudades, departamentos y países.
 *
 * Reemplaza el "Gestor de ubicaciones" de WordPress (snippet WPCode 88227, página mi-cuenta/gestor-ubicaciones) sobre
 * las mismas tablas: wp_jet_cct_barrios, wp_jet_cct_rutas, wp_jet_cct_ciudades, wp_jet_cct_departamentos y
 * wp_jet_cct_paises. Los catálogos se enlazan por nombre (el barrio guarda el texto de su ciudad, departamento, país y
 * ruta), así que cambiar un nombre lo cambia también donde se usa dentro de los catálogos, y no se borra una ciudad,
 * departamento o país que todavía se usa. Los IDs de portales (Fincaraíz, Ciencuadras) se conservan tal cual.
 * Un cambio de ruta queda en el historial del editor de rutas (RouteChanges), pero aquí no cambia la de los inmuebles.
 */
final class LocationCatalogService
{
  public const TYPES = ['barrios', 'rutas', 'ciudades', 'departamentos', 'paises'];

  /** @var array<string,list<string>> */
  private array $columns = [];
  private RouteChanges $changes;
  private string $batch = '';

  public function __construct(private Database $db)
  {
    $this->changes = new RouteChanges($db);
  }

  /** @return array<string,mixed> */
  public function load(): array
  {
    if (!$this->ready()) {
      return ['ready' => false];
    }
    $barrios = $this->rows('barrios', 'barrio');
    $usage = $this->propertyUsage();
    $byRoute = [];
    foreach ($barrios as $row) {
      $route = trim((string) ($row['ruta_asignada'] ?? ''));
      if ($route !== '') $byRoute[$route][] = ['id' => (int) $row['_ID'], 'nombre' => (string) $row['barrio']];
    }
    $cityUse = $deptUse = $countryUse = [];
    foreach ($barrios as $row) {
      $cityUse[self::key((string) $row['ciudad'], (string) $row['pais'])] = ($cityUse[self::key((string) $row['ciudad'], (string) $row['pais'])] ?? 0) + 1;
    }
    $ciudades = $this->rows('ciudades', 'ciudad');
    $departamentos = $this->rows('departamentos', 'departamento');
    foreach ($ciudades as $row) {
      $k = self::key((string) $row['departamento'], (string) $row['pais']);
      $deptUse[$k] = ($deptUse[$k] ?? 0) + 1;
    }
    foreach ([$barrios, $ciudades, $departamentos] as $list) {
      foreach ($list as $row) {
        $k = self::normalize((string) ($row['pais'] ?? ''));
        if ($k !== '') $countryUse[$k] = ($countryUse[$k] ?? 0) + 1;
      }
    }

    return [
      'ready' => true,
      'barrios' => array_map(static fn(array $row): array => [
        'id' => (int) $row['_ID'],
        'barrio' => (string) $row['barrio'],
        'ciudad' => (string) ($row['ciudad'] ?? ''),
        'departamento' => (string) ($row['departamento'] ?? ''),
        'pais' => (string) ($row['pais'] ?? ''),
        'ruta_asignada' => trim((string) ($row['ruta_asignada'] ?? '')),
        'latitud' => (string) ($row['latitud'] ?? ''),
        'longitud' => (string) ($row['longitud'] ?? ''),
        'codigo_postal' => (string) ($row['codigo_postal'] ?? ''),
        'inmuebles' => $usage[self::normalize((string) $row['barrio'])] ?? 0,
      ], $barrios),
      'rutas' => array_map(static fn(array $row): array => [
        'id' => (int) $row['_ID'],
        'ruta' => (string) $row['ruta'],
        'barrios' => $byRoute[trim((string) $row['ruta'])] ?? [],
      ], $this->sortRoutes($this->rows('rutas', 'ruta'))),
      'ciudades' => array_map(static fn(array $row): array => [
        'id' => (int) $row['_ID'], 'ciudad' => (string) $row['ciudad'], 'departamento' => (string) ($row['departamento'] ?? ''), 'pais' => (string) ($row['pais'] ?? ''),
        'usos' => $cityUse[self::key((string) $row['ciudad'], (string) ($row['pais'] ?? ''))] ?? 0,
      ], $ciudades),
      'departamentos' => array_map(static fn(array $row): array => [
        'id' => (int) $row['_ID'], 'departamento' => (string) $row['departamento'], 'pais' => (string) ($row['pais'] ?? ''),
        'usos' => $deptUse[self::key((string) $row['departamento'], (string) ($row['pais'] ?? ''))] ?? 0,
      ], $departamentos),
      'paises' => array_map(static fn(array $row): array => [
        'id' => (int) $row['_ID'], 'pais' => (string) $row['pais'], 'codigo' => (string) ($row['codigo'] ?? ''),
        'usos' => $countryUse[self::normalize((string) $row['pais'])] ?? 0,
      ], $this->rows('paises', 'pais')),
    ];
  }

  /**
   * @param array<string,mixed> $data op: save | delete | unassign; tipo; id; fields.
   * @return string Mensaje de confirmación.
   */
  public function apply(array $data, string $employeeId): string
  {
    if (!$this->ready()) throw new \RuntimeException('Las tablas de ubicaciones no existen en esta base.');
    $op = (string) ($data['op'] ?? '');
    $type = (string) ($data['tipo'] ?? '');
    $this->changes->prepare();
    $this->batch = RouteChanges::newBatch();
    if ($op === 'unassign') {
      return $this->unassign((int) ($data['id'] ?? 0), $employeeId);
    }
    if (!in_array($type, self::TYPES, true)) throw new \InvalidArgumentException('Elige qué catálogo cambiar.');
    $id = (int) ($data['id'] ?? 0);
    $fields = is_array($data['fields'] ?? null) ? $data['fields'] : [];
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $message = match ($op) {
        'save' => match ($type) {
          'barrios' => $this->saveBarrio($id, $fields, $employeeId),
          'rutas' => $this->saveRuta($id, $fields, $employeeId),
          'ciudades' => $this->saveCiudad($id, $fields, $employeeId),
          'departamentos' => $this->saveDepartamento($id, $fields, $employeeId),
          'paises' => $this->savePais($id, $fields, $employeeId),
        },
        'delete' => $this->delete($type, $id, !empty($data['confirm']), $employeeId),
        default => throw new \InvalidArgumentException('Acción no válida.'),
      };
      $pdo->commit();
      return $message;
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
  }

  /** @param array<string,mixed> $f */
  private function saveBarrio(int $id, array $f, string $employee): string
  {
    $current = $id ? $this->find('barrios', $id) : null;
    $name = self::text($f['barrio'] ?? '');
    if (mb_strlen($name) < 2 || mb_strlen($name) > 80) throw new \InvalidArgumentException('Escribe el nombre del barrio (entre 2 y 80 caracteres).');
    $cityId = (int) ($f['ciudad_id'] ?? 0);
    $city = $cityId ? $this->find('ciudades', $cityId) : null;
    if (!$city) throw new \InvalidArgumentException('Elige la ciudad del barrio.');
    foreach ($this->rows('barrios', 'barrio') as $row) {
      if ((int) $row['_ID'] !== $id && self::key((string) $row['barrio'], (string) $row['ciudad']) === self::key($name, (string) $city['ciudad'])) {
        throw new \InvalidArgumentException('El barrio ' . $row['barrio'] . ' ya existe en ' . $city['ciudad'] . '.');
      }
    }
    $route = self::text($f['ruta_asignada'] ?? '');
    if ($route !== '' && !in_array($route, array_map(static fn(array $r): string => trim((string) $r['ruta']), $this->rows('rutas', 'ruta')), true)) {
      throw new \InvalidArgumentException('Elige una ruta de la lista.');
    }
    $values = [];
    foreach (['latitud' => 90, 'longitud' => 180] as $field => $limit) {
      $value = str_replace(',', '.', self::text($f[$field] ?? ''));
      if ($value !== '' && (!is_numeric($value) || abs((float) $value) > $limit)) throw new \InvalidArgumentException('Revisa la ' . $field . ': debe ser un número como 10.4236 o -75.5478.');
      $values[$field] = $value;
    }
    $postal = (string) preg_replace('/\D/', '', self::text($f['codigo_postal'] ?? ''));
    if ($postal !== '' && (strlen($postal) < 5 || strlen($postal) > 10)) throw new \InvalidArgumentException('Revisa el código postal (entre 5 y 10 dígitos).');
    $row = ['barrio' => $name, 'ciudad' => (string) $city['ciudad'], 'departamento' => (string) ($city['departamento'] ?? ''), 'pais' => (string) ($city['pais'] ?? ''),
      'ruta_asignada' => $route, 'latitud' => $values['latitud'], 'longitud' => $values['longitud'], 'codigo_postal' => $postal];
    $this->write('barrios', $current, $row, $employee);
    $this->routeChanged($current ? $id : (int) $this->db->lastInsertId(), $name, (string) ($current['ruta_asignada'] ?? ''), $route, $employee);
    return $current ? 'Barrio ' . $name . ' actualizado.' : 'Barrio ' . $name . ' creado.';
  }

  /** @param array<string,mixed> $f */
  private function saveRuta(int $id, array $f, string $employee): string
  {
    $current = $id ? $this->find('rutas', $id) : null;
    $name = self::text($f['ruta'] ?? '');
    if ($name === '' || mb_strlen($name) > 40) throw new \InvalidArgumentException('Escribe el nombre de la ruta.');
    foreach ($this->rows('rutas', 'ruta') as $row) {
      if ((int) $row['_ID'] !== $id && self::normalize((string) $row['ruta']) === self::normalize($name)) throw new \InvalidArgumentException('La ruta ' . $row['ruta'] . ' ya existe.');
    }
    $old = $current ? trim((string) $current['ruta']) : '';
    $this->write('rutas', $current, ['ruta' => $name], $employee);
    $table = $this->db->table('jet_cct_barrios');
    if ($old !== '' && $old !== $name) {
      $this->db->pdo()->prepare('UPDATE `' . $table . '` SET ruta_asignada = ? WHERE TRIM(ruta_asignada) = ?')->execute([$name, $old]);
    }
    // Barrios de la ruta: los marcados quedan en ella; los que estaban y se desmarcaron quedan sin ruta.
    if (is_array($f['barrios'] ?? null)) {
      $ids = array_values(array_unique(array_filter(array_map('intval', $f['barrios']))));
      foreach ($this->rows('barrios', 'barrio') as $row) {
        $in = in_array((int) $row['_ID'], $ids, true);
        $was = trim((string) $row['ruta_asignada']) === $name;
        if ($in === $was) continue;
        $this->db->update($table, ['ruta_asignada' => $in ? $name : '', 'cct_modified' => date('Y-m-d H:i:s')], ['_ID' => (int) $row['_ID']]);
        $this->routeChanged((int) $row['_ID'], (string) $row['barrio'], (string) $row['ruta_asignada'], $in ? $name : '', $employee);
      }
    }
    return $current ? 'Ruta ' . $name . ' actualizada.' : 'Ruta ' . $name . ' creada.';
  }

  /** @param array<string,mixed> $f */
  private function saveCiudad(int $id, array $f, string $employee): string
  {
    $current = $id ? $this->find('ciudades', $id) : null;
    $name = self::text($f['ciudad'] ?? '');
    if (mb_strlen($name) < 2 || mb_strlen($name) > 80) throw new \InvalidArgumentException('Escribe el nombre de la ciudad.');
    $dept = (int) ($f['departamento_id'] ?? 0) ? $this->find('departamentos', (int) $f['departamento_id']) : null;
    if (!$dept) throw new \InvalidArgumentException('Elige el departamento de la ciudad.');
    $country = (string) ($dept['pais'] ?? '');
    foreach ($this->rows('ciudades', 'ciudad') as $row) {
      if ((int) $row['_ID'] !== $id && self::key((string) $row['ciudad'], (string) $row['pais']) === self::key($name, $country)) throw new \InvalidArgumentException('La ciudad ' . $row['ciudad'] . ' ya existe en ' . $country . '.');
    }
    $this->write('ciudades', $current, ['ciudad' => $name, 'departamento' => (string) $dept['departamento'], 'pais' => $country], $employee);
    if ($current) {
      // Los barrios guardan el nombre de su ciudad: siguen a la ciudad renombrada o movida de departamento.
      $this->cascade('barrios', ['ciudad' => (string) $current['ciudad'], 'pais' => (string) $current['pais']], ['ciudad' => $name, 'departamento' => (string) $dept['departamento'], 'pais' => $country]);
    }
    return $current ? 'Ciudad ' . $name . ' actualizada.' : 'Ciudad ' . $name . ' creada.';
  }

  /** @param array<string,mixed> $f */
  private function saveDepartamento(int $id, array $f, string $employee): string
  {
    $current = $id ? $this->find('departamentos', $id) : null;
    $name = self::text($f['departamento'] ?? '');
    if (mb_strlen($name) < 2 || mb_strlen($name) > 80) throw new \InvalidArgumentException('Escribe el nombre del departamento.');
    $country = (int) ($f['pais_id'] ?? 0) ? $this->find('paises', (int) $f['pais_id']) : null;
    if (!$country) throw new \InvalidArgumentException('Elige el país del departamento.');
    foreach ($this->rows('departamentos', 'departamento') as $row) {
      if ((int) $row['_ID'] !== $id && self::key((string) $row['departamento'], (string) $row['pais']) === self::key($name, (string) $country['pais'])) throw new \InvalidArgumentException('El departamento ' . $row['departamento'] . ' ya existe en ' . $country['pais'] . '.');
    }
    $this->write('departamentos', $current, ['departamento' => $name, 'pais' => (string) $country['pais']], $employee);
    if ($current) {
      $from = ['departamento' => (string) $current['departamento'], 'pais' => (string) $current['pais']];
      $to = ['departamento' => $name, 'pais' => (string) $country['pais']];
      $this->cascade('ciudades', $from, $to);
      $this->cascade('barrios', $from, $to);
    }
    return $current ? 'Departamento ' . $name . ' actualizado.' : 'Departamento ' . $name . ' creado.';
  }

  /** @param array<string,mixed> $f */
  private function savePais(int $id, array $f, string $employee): string
  {
    $current = $id ? $this->find('paises', $id) : null;
    $name = self::text($f['pais'] ?? '');
    if (mb_strlen($name) < 2 || mb_strlen($name) > 80) throw new \InvalidArgumentException('Escribe el nombre del país.');
    $code = self::text($f['codigo'] ?? '');
    if ($code !== '' && !preg_match('/^\+?\d{1,4}$/', $code)) throw new \InvalidArgumentException('El código telefónico es solo el indicativo, por ejemplo +57.');
    foreach ($this->rows('paises', 'pais') as $row) {
      if ((int) $row['_ID'] !== $id && self::normalize((string) $row['pais']) === self::normalize($name)) throw new \InvalidArgumentException('El país ' . $row['pais'] . ' ya existe.');
    }
    $this->write('paises', $current, ['pais' => $name, 'codigo' => $code], $employee);
    if ($current && (string) $current['pais'] !== $name) {
      foreach (['departamentos', 'ciudades', 'barrios'] as $table) $this->cascade($table, ['pais' => (string) $current['pais']], ['pais' => $name]);
    }
    return $current ? 'País ' . $name . ' actualizado.' : 'País ' . $name . ' creado.';
  }

  private function delete(string $type, int $id, bool $confirmed, string $employee): string
  {
    $row = $this->find($type, $id);
    if (!$row) throw new \InvalidArgumentException('Ese registro ya no existe.');
    if (!$confirmed) throw new \InvalidArgumentException('Confirma que quieres eliminarlo.');
    $label = (string) ($row[match ($type) { 'barrios' => 'barrio', 'rutas' => 'ruta', 'ciudades' => 'ciudad', 'departamentos' => 'departamento', default => 'pais' }] ?? '');
    $used = match ($type) {
      'ciudades' => $this->count('barrios', ['ciudad' => (string) $row['ciudad'], 'pais' => (string) $row['pais']]),
      'departamentos' => $this->count('ciudades', ['departamento' => (string) $row['departamento'], 'pais' => (string) $row['pais']]) + $this->count('barrios', ['departamento' => (string) $row['departamento'], 'pais' => (string) $row['pais']]),
      'paises' => $this->count('departamentos', ['pais' => (string) $row['pais']]) + $this->count('ciudades', ['pais' => (string) $row['pais']]) + $this->count('barrios', ['pais' => (string) $row['pais']]),
      default => 0,
    };
    if ($used > 0) {
      throw new \InvalidArgumentException($label . ' todavía se usa en ' . $used . ' registro(s)' . ' de ubicaciones: cámbialos primero.');
    }
    if ($type === 'rutas') {
      // Sus barrios quedan sin ruta (como al quitarlos uno a uno).
      foreach ($this->rows('barrios', 'barrio') as $barrio) if (trim((string) $barrio['ruta_asignada']) === trim($label)) $this->routeChanged((int) $barrio['_ID'], (string) $barrio['barrio'], $label, '', $employee);
      $this->db->pdo()->prepare('UPDATE `' . $this->db->table('jet_cct_barrios') . "` SET ruta_asignada = '' WHERE TRIM(ruta_asignada) = ?")->execute([trim($label)]);
    }
    $this->db->delete($this->db->table('jet_cct_' . $type), ['_ID' => $id]);
    return $label . ' eliminado.';
  }

  private function routeChanged(int $barrioId, string $name, string $before, string $after, string $employee): void
  {
    $this->changes->record($barrioId, $name, $before, $after, 'ubicaciones', $employee, time(), $this->batch);
  }

  private function unassign(int $barrioId, string $employee): string
  {
    $row = $this->find('barrios', $barrioId);
    if (!$row) throw new \InvalidArgumentException('Ese barrio ya no existe.');
    $this->db->update($this->db->table('jet_cct_barrios'), ['ruta_asignada' => '', 'cct_modified' => date('Y-m-d H:i:s')], ['_ID' => $barrioId]);
    $this->routeChanged($barrioId, (string) $row['barrio'], (string) $row['ruta_asignada'], '', $employee);
    return $row['barrio'] . ' quedó sin ruta.';
  }

  /**
   * @param array<string,mixed>|null $current
   * @param array<string,string> $row
   */
  private function write(string $type, ?array $current, array $row, string $employee): void
  {
    $table = $this->db->table('jet_cct_' . $type);
    $now = date('Y-m-d H:i:s');
    $row['cct_modified'] = $now;
    if ($current) {
      $this->db->update($table, $this->only($type, $row), ['_ID' => (int) $current['_ID']]);
      return;
    }
    // cct_author_id guarda el id_empleado real del funcionario (no el _ID de la sesión).
    $this->db->insert($table, $this->only($type, $row + ['cct_status' => 'publish', 'cct_author_id' => $employee, 'cct_created' => $now]));
  }

  /** @param array<string,string> $where @param array<string,string> $set */
  private function cascade(string $type, array $where, array $set): void
  {
    $set = $this->only($type, $set);
    $where = $this->only($type, $where);
    if (!$set || !$where || $set === $where) return;
    $sql = 'UPDATE `' . $this->db->table('jet_cct_' . $type) . '` SET ' . implode(', ', array_map(static fn(string $c): string => '`' . $c . '` = ?', array_keys($set)))
      . ' WHERE ' . implode(' AND ', array_map(static fn(string $c): string => "COALESCE(`$c`, '') = ?", array_keys($where)));
    $this->db->pdo()->prepare($sql)->execute([...array_values($set), ...array_values($where)]);
  }

  /** @param array<string,string> $where */
  private function count(string $type, array $where): int
  {
    $where = $this->only($type, $where);
    if (!$where) return 0;
    return (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('jet_cct_' . $type) . '` WHERE ' . implode(' AND ', array_map(static fn(string $c): string => "COALESCE(`$c`, '') = ?", array_keys($where))), array_values($where));
  }

  /** @return array<string,mixed>|null */
  private function find(string $type, int $id): ?array
  {
    return $id > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_' . $type) . '` WHERE _ID = ?', [$id]) : null;
  }

  /** @return list<array<string,mixed>> */
  private function rows(string $type, string $order): array
  {
    $rows = $this->db->getResults('SELECT * FROM `' . $this->db->table('jet_cct_' . $type) . '`');
    usort($rows, static fn(array $a, array $b): int => strcmp(self::normalize((string) ($a[$order] ?? '')), self::normalize((string) ($b[$order] ?? ''))));
    return $rows;
  }

  /** Rutas en orden numérico (1, 2, … 10) cuando su nombre es un número. @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
  private function sortRoutes(array $rows): array
  {
    usort($rows, static fn(array $a, array $b): int => strnatcasecmp((string) $a['ruta'], (string) $b['ruta']));
    return $rows;
  }

  /** Cuántos inmuebles usan cada barrio (por nombre), para avisar antes de cambiarlo o eliminarlo. @return array<string,int> */
  private function propertyUsage(): array
  {
    if (!in_array('barrio', $this->columnsOf('jet_cct_inmuebles'), true)) return [];
    $out = [];
    foreach ($this->db->getResults('SELECT barrio, COUNT(*) AS total FROM `' . $this->db->table('jet_cct_inmuebles') . "` WHERE COALESCE(barrio, '') <> '' GROUP BY barrio") as $row) {
      $k = self::normalize((string) $row['barrio']);
      $out[$k] = ($out[$k] ?? 0) + (int) $row['total'];
    }
    return $out;
  }

  /** @param array<string,string> $row @return array<string,string> */
  private function only(string $type, array $row): array
  {
    return array_intersect_key($row, array_flip($this->columnsOf('jet_cct_' . $type)));
  }

  private function ready(): bool
  {
    foreach (self::TYPES as $type) if (!$this->columnsOf('jet_cct_' . $type)) return false;
    return true;
  }

  /** @return list<string> */
  private function columnsOf(string $name): array
  {
    if (!isset($this->columns[$name])) {
      $table = $this->db->table($name);
      try {
        $this->columns[$name] = array_map('strval', $this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
          ? array_column($this->db->getResults('PRAGMA table_info(`' . $table . '`)'), 'name')
          : $this->db->getCol('SHOW COLUMNS FROM `' . $table . '`'));
      } catch (\Throwable) {
        $this->columns[$name] = [];
      }
    }
    return $this->columns[$name];
  }

  private static function text(mixed $value): string
  {
    return trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_scalar($value) ? (string) $value : '')));
  }

  private static function key(string $name, string $parent): string
  {
    return self::normalize($name) . '|' . self::normalize($parent);
  }

  /** Mismo nombre aunque cambien tildes, mayúsculas o espacios. */
  private static function normalize(string $name): string
  {
    $name = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    return strtr($name, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
  }
}
