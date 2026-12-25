<?php

declare(strict_types=1);

namespace SCM\Commercial\Signs;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Routes\RouteCatalog;
use SCM\Commercial\Routes\RouteChanges;
use SCM\Commercial\Tools\PropertyMapService;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Avisos en fachada › Avisos por resolver: una fila por inmueble publicado que lleva aviso y tiene algo pendiente, con todos sus
 * motivos juntos. La lista se calcula siempre con lo que hay hoy; la tabla wp_scm_sign_incidents guarda desde cuándo se
 * detectó cada motivo y cómo terminó, para no avisar dos veces lo mismo. Reportes la va a leer.
 *
 * El estado del aviso sale de SignState, la misma regla de Avisos en fachada. Lo de la ruta es del catálogo, no de la persona:
 * va aparte. Que una ruta no tenga responsable se dice una vez por ruta, no en cada inmueble.
 */
final class SignControl
{
  public const TABLE = 'scm_sign_incidents';
  /** motivo => [grupo, título, qué hacer]. En orden de urgencia. */
  public const REASONS = [
    'atrasado' => ['colocar', 'Sin colocar, atrasado', 'Pon el aviso y regístralo'],
    'vencido' => ['vencidos', 'Retoque vencido', 'Haz el retoque y regístralo'],
    'nuevo' => ['colocar', 'Sin colocar', 'Pon el aviso y regístralo'],
    'alerta' => ['por_vencer', 'Por vencer', 'Programa el retoque'],
    'sin_fecha' => ['sin_fecha', 'No se sabe desde cuándo está puesto', 'Revísalo y registra un retoque'],
    'sin_barrio' => ['ruta', 'Su barrio no está en el catálogo', 'Corrige el barrio del inmueble'],
    'barrio_sin_ruta' => ['ruta', 'Su barrio no tiene ruta', 'Asigna la ruta del barrio'],
    'sin_ruta' => ['ruta', 'El inmueble no tiene ruta', 'Pásalo a la ruta de su barrio'],
    'otra_ruta' => ['ruta', 'Va por otra ruta', 'Pásalo a la ruta de su barrio o di por qué va por otra'],
  ];
  public const GROUPS = ['todos' => 'Todos', 'vencidos' => 'Vencidos', 'colocar' => 'Sin colocar', 'por_vencer' => 'Por vencer', 'sin_fecha' => 'Sin fecha', 'ruta' => 'Ruta por corregir', 'definir' => 'Falta saber si llevan aviso', 'aceptados' => 'Van por otra ruta a propósito'];
  /** Lo que todavía está a tiempo no es un pendiente guardado: sale en la lista, pero no se avisa como atraso. */
  private const ON_TIME = ['alerta', 'nuevo'];
  public const MAX_NOTE = 300;

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db)
  {
    $this->table = $db->table(self::TABLE);
  }

  public static function enabled(?CommercialAccessPolicy $policy, Settings $settings, string $employee): bool
  {
    return ($policy === null || $policy->canView('avisos')) && ModuleActivation::includes($employee, ModuleActivation::scope($settings, ModuleActivation::SIGNS));
  }

  // ------------------------------------------------------------ Lista

  /**
   * Todos los inmuebles publicados que llevan aviso y tienen algo pendiente, y los que no dicen si llevan.
   * @return array{filas:list<array<string,mixed>>,avisos:int,rutas:list<array<string,mixed>>}
   */
  public function cases(int $now): array
  {
    $catalog = new RouteCatalog($this->db);
    $routes = $catalog->routes();
    $byName = array_column($routes, null, 'nombre');
    $byId = array_column($routes, null, 'id');
    $neighborhoods = $catalog->neighborhoods($routes, false);
    $home = [];
    foreach ($catalog->propertiesByNeighborhood($neighborhoods) as $id => $list) foreach ($list as $property) $home[$property['codigo']] = $id;
    $outside = (new RouteChanges($this->db, $catalog))->outside();
    $limits = SignState::limits($this->db);
    $saved = $this->saved();
    $rows = [];
    $signs = 0;
    foreach ($this->db->getResults('SELECT codigo, tipo_inmueble, tipo_negocio, barrio, direccion, ruta, id_funcionario, funcionario, desea_aviso, presenta_aviso, fecha_retoque, fecha_aviso, fecha_captacion, cct_created FROM `' . $this->db->table('jet_cct_inmuebles') . "` WHERE LOWER(TRIM(COALESCE(estado, ''))) IN ('publico', 'publicado')") as $row) {
      $code = trim((string) $row['codigo']);
      if ($code === '') continue;
      $wants = mb_strtolower(trim((string) $row['desea_aviso']), 'UTF-8');
      $item = ['codigo' => $code, 'tipo' => trim((string) $row['tipo_inmueble']), 'negocio' => trim((string) $row['tipo_negocio']), 'barrio' => trim((string) $row['barrio']), 'ruta' => trim((string) $row['ruta']),
        'id_funcionario' => trim((string) $row['id_funcionario']), 'funcionario' => trim((string) $row['funcionario']), 'motivos' => [], 'aceptado' => null, 'definir' => $wants === ''];
      if (!str_contains($wants, 'si')) {
        if ($item['definir']) $rows[] = $item;
        continue;
      }
      $signs++;
      $barrio = $neighborhoods[$home[$code] ?? 0] ?? null;
      $expected = $barrio !== null ? ($byId[$barrio['ruta']]['nombre'] ?? '') : '';
      $item['ruta_barrio'] = $expected;
      $item['barrio_catalogo'] = $barrio !== null ? ['id' => $barrio['id'], 'ruta' => $barrio['ruta']] : null;
      $item['responsable'] = $byName[$item['ruta']]['responsable'] ?? null;
      foreach ($this->reasons($row, $item, $barrio !== null, isset($outside[$home[$code] ?? 0]), $expected, $limits, $now) as $key => [$text, $cycle, $order]) {
        $record = $saved[$code . '|' . $key . '|' . $cycle] ?? null;
        $reason = ['motivo' => $key, 'texto' => $text, 'ciclo' => $cycle, 'orden' => $order, 'detectada' => $record !== null && $record['estado'] !== 'resuelta' ? (int) $record['detectada'] : 0];
        if ($record !== null && $record['estado'] === 'aceptada') $item['aceptado'] = $reason + ['nota' => (string) $record['nota'], 'quien' => (string) $record['id_empleado'], 'cuando' => (int) $record['resuelta']];
        else $item['motivos'][] = $reason;
      }
      if ($item['motivos'] !== [] || $item['aceptado'] !== null) $rows[] = $item;
    }
    $urgency = array_flip(array_keys(self::REASONS));
    $rank = static fn(array $item): array => $item['motivos'] === [] ? [99, 0, (int) $item['codigo']] : [$urgency[$item['motivos'][0]['motivo']], -$item['motivos'][0]['orden'], (int) $item['codigo']];
    usort($rows, static fn(array $a, array $b): int => $rank($a) <=> $rank($b));
    return ['filas' => $rows, 'avisos' => $signs, 'rutas' => $routes];
  }

  /**
   * @param array<string,mixed> $row @param array<string,mixed> $item @param array<string,int> $limits
   * @return array<string,array{0:string,1:string,2:int}> motivo => texto, ciclo (cambia cuando es otra vez distinta) y días
   */
  private function reasons(array $row, array $item, bool $known, bool $outside, string $expected, array $limits, int $now): array
  {
    $out = [];
    $days = static fn(int $count): string => $count === 1 ? '1 día' : $count . ' días';
    $sign = SignState::evaluate($row, $limits, $now);
    $late = $sign['days'] - $sign['max'];
    // El ciclo es el día desde el que corre el plazo: con otro retoque empieza uno nuevo.
    $cycle = $sign['desde'] > 0 ? date('Y-m-d', $sign['desde']) : '';
    if (!$sign['colocado']) {
      if ($sign['status'] === 'ok') $out['nuevo'] = ['Sin colocar: le quedan ' . $days($sign['max'] - $sign['days']), $cycle, $sign['days']];
      else $out['atrasado'] = ['Sin colocar, con ' . $days($late) . ' de atraso', $cycle, $late];
    } elseif ($sign['sin_fecha']) {
      $out['sin_fecha'] = ['Está puesto, pero no se sabe desde cuándo', '', 0];
    } elseif ($sign['status'] === 'retoque_vencido') {
      $out['vencido'] = [$late === 0 ? 'El retoque vence hoy' : 'Retoque vencido hace ' . $days($late), $cycle, $late];
    } elseif ($sign['status'] === 'retoque_alerta') {
      $out['alerta'] = ['El retoque vence en ' . $days(-$late), $cycle, $late];
    }
    $label = static fn(string $name): string => RouteCatalog::label($name);
    if (!$known) $out['sin_barrio'] = [$item['barrio'] === '' ? 'No tiene barrio' : 'Su barrio «' . $item['barrio'] . '» no está en el catálogo', PropertyMapService::normalize($item['barrio']), 0];
    elseif ($expected === '' && $outside) return $out; // Un barrio que se dejó fuera de cobertura no espera ruta.
    elseif ($expected === '') $out['barrio_sin_ruta'] = [$item['barrio'] . ' no tiene ruta' . ($item['ruta'] !== '' ? '; el inmueble va por la ' . $label($item['ruta']) : ''), PropertyMapService::normalize($item['barrio']), 0];
    elseif ($item['ruta'] === '') $out['sin_ruta'] = ['No tiene ruta; la de su barrio es la ' . $label($expected), $expected, 0];
    elseif ($item['ruta'] !== $expected) $out['otra_ruta'] = ['Va por la ' . $label($item['ruta']) . ' y su barrio es de la ' . $label($expected), $item['ruta'] . '>' . $expected, 0];
    return $out;
  }

  /**
   * @param array<string,mixed> $filters grupo_aviso, busqueda, av_ruta, id_funcionario
   * @param string $person '' = todo el equipo; un id_empleado = solo los inmuebles de esa persona
   * @return array{rows:list<array<string,mixed>>,total:int,counts:array<string,int>,grupo:string,avisos:int,rutas:list<array<string,mixed>>}
   */
  public function listing(array $filters, bool $team, string $person, int $now): array
  {
    $text = static fn(string $key): string => mb_substr(trim(strip_tags(is_scalar($filters[$key] ?? null) ? (string) $filters[$key] : '')), 0, 80);
    $group = isset(self::GROUPS[$text('grupo_aviso')]) ? $text('grupo_aviso') : 'todos';
    $counts = array_fill_keys(array_keys(self::GROUPS), 0);
    $person = $team ? $text('id_funcionario') : trim($person);
    if (!$team && $person === '') return ['rows' => [], 'total' => 0, 'counts' => $counts, 'grupo' => $group, 'avisos' => 0, 'rutas' => []];
    $cases = $this->cases($now);
    $search = PropertyMapService::normalize($text('busqueda'));
    $route = $text('av_ruta');
    $rows = [];
    foreach ($cases['filas'] as $item) {
      if ($person !== '' && $item['id_funcionario'] !== $person) continue;
      if ($route !== '' && $item['ruta'] !== ($route === 'sin' ? '' : $route)) continue;
      if ($search !== '' && !str_contains(PropertyMapService::normalize($item['codigo'] . ' ' . $item['barrio'] . ' ' . $item['tipo']), $search)) continue;
      $own = self::groupsOf($item);
      foreach ($own as $key) $counts[$key]++;
      if (in_array($group, $own, true)) $rows[] = $item;
    }
    return ['rows' => array_slice($rows, 0, 300), 'total' => count($rows), 'counts' => $counts, 'grupo' => $group, 'avisos' => $cases['avisos'], 'rutas' => $cases['rutas']];
  }

  /** @param array<string,mixed> $item @return list<string> */
  private static function groupsOf(array $item): array
  {
    if ($item['definir']) return ['definir'];
    $out = array_map(static fn(array $reason): string => self::REASONS[$reason['motivo']][0], $item['motivos']);
    if ($out !== []) $out[] = 'todos';
    if ($item['aceptado'] !== null) $out[] = 'aceptados';
    return array_values(array_unique($out));
  }

  /** Cuántos inmuebles tienen algo atrasado o por corregir, de lo último que revisó el proceso; null si todavía no ha corrido. */
  public function pendingCount(bool $team, string $person): ?int
  {
    if (!$team && trim($person) === '') return null;
    try {
      if (!$this->exists()) return null;
      return (int) $this->db->getVar("SELECT COUNT(DISTINCT codigo) FROM `{$this->table}` WHERE estado = 'abierta'" . ($team ? '' : ' AND id_funcionario = ?'), $team ? [] : [trim($person)]);
    } catch (\Throwable $error) {
      error_log('[avisos-control] ' . $error->getMessage());
      return null;
    }
  }

  // ------------------------------------------------------------ Historial

  /**
   * Guarda lo nuevo y cierra lo que ya no está: corregida, o retirada si el inmueble dejó de publicarse o de llevar aviso.
   * @return array{abiertas:int,nuevas:int,cerradas:int}
   */
  public function sync(int $now): array
  {
    $this->ensureTable();
    $cases = $this->cases($now);
    $saved = $this->saved();
    $current = $wearing = [];
    $new = 0;
    foreach ($cases['filas'] as $item) {
      foreach (array_merge($item['motivos'], $item['aceptado'] !== null ? [$item['aceptado']] : []) as $reason) {
        if (in_array($reason['motivo'], self::ON_TIME, true)) continue;
        $key = $item['codigo'] . '|' . $reason['motivo'] . '|' . $reason['ciclo'];
        $current[$key] = true;
        $data = ['ruta' => $item['ruta'], 'id_funcionario' => $item['id_funcionario']];
        $record = $saved[$key] ?? null;
        if ($record === null) {
          $this->db->insert($this->table, ['codigo' => $item['codigo'], 'motivo' => $reason['motivo'], 'ciclo' => $reason['ciclo'], 'estado' => 'abierta', 'detectada' => $now] + $data);
          $new++;
        } elseif ($record['estado'] === 'resuelta') {
          $this->db->update($this->table, ['estado' => 'abierta', 'detectada' => $now, 'resuelta' => 0, 'cierre' => ''] + $data, ['id' => (int) $record['id']]);
          $new++;
        } elseif ([(string) $record['ruta'], (string) $record['id_funcionario']] !== [$data['ruta'], $data['id_funcionario']]) {
          $this->db->update($this->table, $data, ['id' => (int) $record['id']]);
        }
      }
    }
    $closed = 0;
    foreach ($saved as $key => $record) {
      if ($record['estado'] === 'resuelta' || isset($current[$key])) continue;
      $wearing = $wearing !== [] ? $wearing : $this->wearing();
      $this->db->update($this->table, ['estado' => 'resuelta', 'resuelta' => $now, 'cierre' => isset($wearing[(string) $record['codigo']]) ? 'corregida' : 'retirada'], ['id' => (int) $record['id']]);
      $closed++;
    }
    return ['abiertas' => count($current), 'nuevas' => $new, 'cerradas' => $closed];
  }

  /** Decir que un inmueble va por otra ruta a propósito, o volver a revisarlo. Si la ruta cambia, vuelve a salir. */
  public function accept(string $code, bool $accept, string $note, string $employee, int $now): string
  {
    $note = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($note))), 0, self::MAX_NOTE, 'UTF-8');
    $item = null;
    foreach ($this->cases($now)['filas'] as $row) if ($row['codigo'] === trim($code)) $item = $row;
    $reason = $accept ? (array_column($item['motivos'] ?? [], null, 'motivo')['otra_ruta'] ?? null) : ($item['aceptado'] ?? null);
    if ($item === null || $reason === null) throw new \InvalidArgumentException('Este inmueble ya cambió. Actualiza la página.');
    if ($accept && mb_strlen($note, 'UTF-8') < 8) throw new \InvalidArgumentException('Escribe por qué va por otra ruta.');
    $this->ensureTable();
    $record = $this->saved()[$item['codigo'] . '|otra_ruta|' . $reason['ciclo']] ?? null;
    $data = ['estado' => $accept ? 'aceptada' : 'abierta', 'nota' => $note, 'id_empleado' => trim($employee), 'resuelta' => $accept ? $now : 0, 'cierre' => ''];
    if ($record !== null) $this->db->update($this->table, $data, ['id' => (int) $record['id']]);
    else $this->db->insert($this->table, ['codigo' => $item['codigo'], 'motivo' => 'otra_ruta', 'ciclo' => $reason['ciclo'], 'ruta' => $item['ruta'], 'id_funcionario' => $item['id_funcionario'], 'detectada' => $now] + $data);
    return $accept ? 'Guardado. El #' . $item['codigo'] . ' sigue por la ' . RouteCatalog::label($item['ruta']) . ' y ya no sale como pendiente.' : 'El #' . $item['codigo'] . ' vuelve a salir por revisar.';
  }

  /** @return array<string,array<string,mixed>> código|motivo|ciclo => fila */
  private function saved(): array
  {
    if (!$this->exists()) return [];
    $out = [];
    foreach ($this->db->getResults("SELECT * FROM `{$this->table}`") as $row) $out[$row['codigo'] . '|' . $row['motivo'] . '|' . $row['ciclo']] = $row;
    return $out;
  }

  /** Los que hoy están publicados y llevan aviso. @return array<string,true> */
  private function wearing(): array
  {
    $codes = $this->db->getCol('SELECT codigo FROM `' . $this->db->table('jet_cct_inmuebles') . "` WHERE LOWER(TRIM(COALESCE(estado, ''))) IN ('publico', 'publicado') AND LOWER(TRIM(COALESCE(desea_aviso, ''))) LIKE '%si%'");
    return array_fill_keys(array_map(static fn($code): string => trim((string) $code), $codes), true);
  }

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
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id " . ($mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT')
      . ", codigo VARCHAR(20) NOT NULL, motivo VARCHAR(20) NOT NULL, ciclo VARCHAR(140) NOT NULL DEFAULT '', estado VARCHAR(12) NOT NULL, ruta VARCHAR(60) NOT NULL DEFAULT '', id_funcionario VARCHAR(40) NOT NULL DEFAULT '',"
      . " detectada BIGINT NOT NULL, resuelta BIGINT NOT NULL DEFAULT 0, cierre VARCHAR(12) NOT NULL DEFAULT '', nota VARCHAR(300) NOT NULL DEFAULT '', id_empleado VARCHAR(40) NOT NULL DEFAULT ''"
      . ($mysql ? ', UNIQUE KEY caso (codigo, motivo, ciclo), KEY estado (estado, id_funcionario)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ', UNIQUE (codigo, motivo, ciclo))'));
    $this->ready = true;
  }
}
