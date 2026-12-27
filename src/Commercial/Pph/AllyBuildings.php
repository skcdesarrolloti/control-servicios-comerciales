<?php

declare(strict_types=1);

namespace SCM\Commercial\Pph;

use SCM\Commercial\Tools\PropertyMapService;
use SCM\Core\Database;

/**
 * Club PPH › Conjuntos por ubicar: en qué barrio del directorio queda cada propiedad horizontal que los aliados escribieron
 * con barrios distintos (Parque Heredia sale casi siempre como Ternera). Lo decide una persona y dice cómo lo comprobó;
 * nunca se asigna por parecido ni se cambia la ficha de ningún aliado.
 *
 * Cada decisión es una fila nueva de wp_scm_pph_buildings y vale la última de cada nombre; deshacer también es una fila.
 * Reportes la lee (ClubPphFicha.php) para contar los aliados por barrio: un cambio de columnas va en los dos.
 */
final class AllyBuildings
{
  public const ACTION = 'pph_conjuntos';
  public const PLACED = 'ubicar';
  public const REVERTED = 'revertir';
  public const SOURCES = ['administracion' => 'Lo confirmó la administración del conjunto', 'direccion' => 'Por su dirección', 'inmueble' => 'Por un inmueble nuestro en ese conjunto', 'equipo' => 'Lo confirmó quien lo visita'];
  public const REASONS = ['otro_barrio' => 'Su nombre es el de otro barrio', 'varios_barrios' => 'Está escrito con varios barrios', 'fuera_directorio' => 'Ese barrio no está en el directorio'];

  private string $table;
  private bool $ready = false;
  /** @var array<string,array{id:int,barrio:string}>|null */
  private ?array $directory = null;

  public function __construct(private Database $db)
  {
    $this->table = $db->table('scm_pph_buildings');
  }

  /** @return array<string,array{id:int,barrio:string}> nombre normalizado => barrio del directorio, también con sus nombres equivalentes. */
  private function directory(): array
  {
    if ($this->directory !== null) return $this->directory;
    $exact = $also = [];
    foreach ($this->db->getResults('SELECT `_ID`, TRIM(`barrio`) AS barrio FROM `' . $this->db->table('jet_cct_barrios') . "` WHERE TRIM(COALESCE(`barrio`, '')) <> '' ORDER BY `_ID`") as $row) {
      $key = PropertyMapService::normalize((string) $row['barrio']);
      if ($key === '' || isset($exact[$key])) continue;
      $exact[$key] = ['id' => (int) $row['_ID'], 'barrio' => (string) $row['barrio']];
      if (isset(PropertyMapService::ALIASES[$key])) $also[PropertyMapService::ALIASES[$key]] ??= $exact[$key];
    }
    foreach (PropertyMapService::ALIASES as $name => $official) if (isset($exact[$official])) $also[$name] ??= $exact[$official];
    return $this->directory = $exact + $also;
  }

  /** @return array<int,string> id => barrio, para elegir. */
  public function neighborhoods(): array
  {
    $out = array_column($this->directory(), 'barrio', 'id');
    natcasesort($out);
    return $out;
  }

  /**
   * @return array{pendientes:list<array<string,mixed>>,ubicados:list<array<string,mixed>>,conjuntos:int,barrios:array<int,string>}
   */
  public function view(): array
  {
    $directory = $this->directory();
    $groups = [];
    foreach ($this->db->getResults('SELECT `cargo`, `nombre_copropiedad`, `barrio_copropiedad` FROM `' . $this->db->table('jet_cct_club_pph') . "` WHERE COALESCE(`cct_status`, '') <> 'trash' ORDER BY `_ID`") as $row) {
      $key = PropertyMapService::normalize((string) $row['nombre_copropiedad']);
      if ($key === '' || !ClubPphService::worksInBuilding((string) $row['cargo'])) continue;
      $written = trim((string) $row['barrio_copropiedad']);
      $place = $directory[PropertyMapService::normalize($written)] ?? null;
      $groups[$key] ??= ['clave' => $key, 'nombre' => trim((string) $row['nombre_copropiedad']), 'aliados' => 0, 'barrios' => [], 'ids' => [], 'fuera' => false];
      $groups[$key]['aliados']++;
      $label = $place['barrio'] ?? ($written !== '' ? $written : 'Sin barrio');
      $groups[$key]['barrios'][$label] = ($groups[$key]['barrios'][$label] ?? 0) + 1;
      if ($place === null) $groups[$key]['fuera'] = true;
      else $groups[$key]['ids'][$place['id']] = true;
    }
    $active = $this->active();
    $pending = $placed = [];
    foreach ($groups as $key => $group) {
      $decision = $active[$key] ?? null;
      $other = $this->namedAfter((string) $key, array_keys($group['ids']));
      $reason = $other !== null ? 'otro_barrio' : (count($group['barrios']) > 1 ? 'varios_barrios' : ($group['fuera'] ? 'fuera_directorio' : ''));
      $item = ['clave' => (string) $key, 'nombre' => $group['nombre'], 'aliados' => $group['aliados'], 'barrios' => $group['barrios'], 'sugerido' => $other];
      if ($decision !== null) $placed[] = $item + ['barrio' => $decision['barrio'], 'fuente' => self::SOURCES[$decision['fuente']] ?? '', 'motivo' => $decision['motivo'], 'quien' => $decision['quien'], 'fecha' => $decision['fecha']];
      elseif ($reason !== '') $pending[] = $item + ['razon' => $reason];
    }
    $order = array_flip(array_keys(self::REASONS));
    usort($pending, static fn(array $a, array $b): int => [$order[$a['razon']], $a['sugerido']['barrio'] ?? '', -$a['aliados'], $a['nombre']] <=> [$order[$b['razon']], $b['sugerido']['barrio'] ?? '', -$b['aliados'], $b['nombre']]);
    return ['pendientes' => $pending, 'ubicados' => $placed, 'conjuntos' => count($groups), 'barrios' => $this->neighborhoods()];
  }

  /**
   * Otro barrio del directorio cuyo nombre completo, de dos palabras o más, está en el del conjunto. Solo es una pista para
   * revisarlo: con una palabra («Manga», «Centro») saldría cualquier edificio.
   * @param list<int> $registered barrios anotados en sus fichas
   * @return array{id:int,barrio:string}|null
   */
  private function namedAfter(string $building, array $registered): ?array
  {
    foreach ($this->directory() as $key => $place) {
      if (!str_contains((string) $key, ' ') || !str_contains(' ' . $building . ' ', ' ' . $key . ' ')) continue;
      return $registered === [$place['id']] ? null : $place;
    }
    return null;
  }

  /**
   * @param array<string,mixed> $input decision, claves (JSON), id_barrio, fuente y motivo
   * @return string Lo que quedó.
   */
  public function save(array $input, string $employee, int $now): string
  {
    $text = static fn(string $key, int $max): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_scalar($input[$key] ?? null) ? (string) $input[$key] : ''))), 0, $max, 'UTF-8');
    $decision = $text('decision', 20);
    if (!in_array($decision, [self::PLACED, self::REVERTED], true)) throw new \InvalidArgumentException('Elige qué hacer con el conjunto.');
    $sent = json_decode(is_string($input['claves'] ?? null) ? $input['claves'] : '', true);
    $keys = array_values(array_unique(array_filter(array_map(static fn($key): string => is_scalar($key) ? PropertyMapService::normalize((string) $key) : '', is_array($sent) ? $sent : []))));
    if ($keys === []) throw new \InvalidArgumentException('Marca al menos un conjunto.');
    if (count($keys) > 100) throw new \InvalidArgumentException('Marca máximo 100 conjuntos a la vez.');
    $view = $this->view();
    $known = array_column(array_merge($view['pendientes'], $view['ubicados']), 'nombre', 'clave');
    foreach ($keys as $key) if (!isset($known[$key])) throw new \InvalidArgumentException('Uno de los conjuntos ya no está en la lista. Actualiza la página.');
    $reason = $text('motivo', 300);
    if (mb_strlen($reason, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe el motivo en pocas palabras.');
    $place = $source = '';
    $id = 0;
    if ($decision === self::PLACED) {
      $id = (int) $text('id_barrio', 12);
      $place = $view['barrios'][$id] ?? '';
      if ($place === '') throw new \InvalidArgumentException('Elige el barrio.');
      $source = $text('fuente', 20);
      if (!isset(self::SOURCES[$source])) throw new \InvalidArgumentException('Elige cómo lo comprobaste.');
    } else {
      $active = $this->active();
      foreach ($keys as $key) if (!isset($active[$key])) throw new \InvalidArgumentException('Ese conjunto no tiene un barrio que quitar.');
    }
    // MySQL cierra la transacción al crear la tabla: view() ya la dejó lista.
    $pdo = $this->db->pdo();
    $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
      foreach ($keys as $key) {
        $this->db->insert($this->table, ['clave' => mb_substr($key, 0, 190), 'nombre' => mb_substr((string) $known[$key], 0, 190), 'decision' => $decision, 'id_barrio' => $id, 'fuente' => $source, 'motivo' => $reason, 'id_empleado' => $employee, 'fecha' => $now]);
      }
      if ($owns) $pdo->commit();
    } catch (\Throwable $exception) {
      if ($owns) $pdo->rollBack();
      throw $exception;
    }
    $what = count($keys) === 1 ? '«' . $known[$keys[0]] . '»' : count($keys) . ' conjuntos';
    return $decision === self::PLACED ? $what . (count($keys) === 1 ? ' cuenta' : ' cuentan') . ' desde ahora en ' . $place . '.' : $what . (count($keys) === 1 ? ' vuelve' : ' vuelven') . ' a quedar por ubicar.';
  }

  /** La decisión vigente de cada nombre. @return array<string,array{barrio:string,fuente:string,motivo:string,quien:string,fecha:string}> */
  private function active(): array
  {
    $this->ensureTable();
    $names = $this->neighborhoods();
    $people = $out = [];
    foreach ($this->db->getResults("SELECT clave, decision, id_barrio, fuente, motivo, id_empleado, fecha FROM `{$this->table}` ORDER BY id") as $row) {
      unset($out[(string) $row['clave']]);
      if ((string) $row['decision'] !== self::PLACED) continue;
      $id = (string) $row['id_empleado'];
      $people[$id] ??= trim((string) $this->db->getVar('SELECT nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(id_empleado) = ? LIMIT 1', [$id])) ?: 'Funcionario';
      $out[(string) $row['clave']] = ['barrio' => $names[(int) $row['id_barrio']] ?? 'Un barrio que ya no está en el directorio', 'fuente' => (string) $row['fuente'], 'motivo' => (string) $row['motivo'], 'quien' => $people[$id], 'fecha' => date('d/m/Y', (int) $row['fecha'])];
    }
    return $out;
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id {$key}, clave VARCHAR(190) NOT NULL, nombre VARCHAR(190) NOT NULL, decision VARCHAR(20) NOT NULL, id_barrio BIGINT NOT NULL DEFAULT 0,"
      . " fuente VARCHAR(20) NOT NULL DEFAULT '', motivo VARCHAR(300) NOT NULL, id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL" . ($mysql ? ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
  }
}
