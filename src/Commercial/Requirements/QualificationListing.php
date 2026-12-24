<?php

declare(strict_types=1);

namespace SCM\Commercial\Requirements;

use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Core\Database;
use SCM\Support\SchemaInspector;

/**
 * Búsquedas por calificar: las tareas abiertas de arriendo y de venta, si ya se sabe lo necesario de lo que busca el cliente,
 * qué falta, desde cuándo y qué sigue. Se calcula al momento: al llenar la ficha, la tarea cambia de grupo sola.
 */
final class QualificationListing
{
  public const VIEW = 'por_calificar';
  public const PER_PAGE = 50;
  /** Grupo => nombre. */
  public const GROUPS = [Qualification::PENDING => 'Por calificar', Qualification::QUALIFIED => 'Calificadas', Qualification::EXCEPTION => 'Con excepción'];
  private const COLUMNS = ['_ID', 'fecha', 'tema_ayuda', 'estado', 'estado_comercial', 'id_empleado', 'nombre_empleado', 'solicitante', 'id_inmueble', 'id_llamada', 'tipo_inmueble', 'destinacion', 'barrio', 'barrios_pedidos',
    'presupuesto', 'presupuesto_minimo', 'incluye_administracion', 'proposito', 'fecha_recordatorio', 'fecha_cita'];

  public function __construct(private Database $db)
  {
  }

  /** @param string|null $employee null: todo el equipo; '' no ve nada. @return list<array<string,mixed>> */
  private function tasks(?string $employee): array
  {
    if ($employee === '') return [];
    $table = $this->db->table('jet_cct_tickets');
    $schema = new SchemaInspector($this->db);
    $columns = array_values(array_filter([...self::COLUMNS, CommercialTicketsRepository::RESUME_COLUMN], static fn(string $column): bool => $schema->columnExists($table, $column)));
    $closed = CommercialStatusCatalog::CLOSED;
    $sql = 'SELECT `' . implode('`, `', $columns) . "` FROM `{$table}` WHERE (`tema_ayuda` LIKE 'Arriendo%' OR `tema_ayuda` LIKE 'Venta%') AND COALESCE(`estado`, '') <> 'Cerrado' AND COALESCE(`estado_comercial`, '') NOT IN (" . implode(',', array_fill(0, count($closed), '?')) . ')';
    $args = $closed;
    if ($employee !== null) { $sql .= ' AND `id_empleado` = ?'; $args[] = $employee; }
    return array_values(array_filter($this->db->getResults($sql, $args), ClientRequirements::applies(...)));
  }

  /**
   * Lo que se guardó de cada tarea, en orden. @param list<int> $ids @return array<int,list<array<string,mixed>>>
   */
  private function group(string $sql, array $ids, string $key): array
  {
    $out = [];
    foreach (array_chunk(array_values(array_unique($ids)), 400) as $chunk) {
      foreach ($this->db->getResults(str_replace('{ids}', implode(',', array_fill(0, count($chunk), '?')), $sql), $chunk) as $row) $out[(int) $row[$key]][] = $row;
    }
    return $out;
  }

  /** La cita más próxima de cada tarea. @param list<int> $ids @return array<int,int> */
  private function appointments(array $ids, int $now): array
  {
    $out = [];
    try {
      foreach ($this->group('SELECT `id_ticket`, `fecha_inicio`, `estado` FROM `calendario_actividades` WHERE `id_ticket` IN ({ids})', $ids, 'id_ticket') as $task => $rows) {
        foreach ($rows as $row) {
          $at = date_create_immutable((string) $row['fecha_inicio'], new \DateTimeZone('America/Bogota'));
          // «No» es una cita sin hacer; «Si» ya se hizo y las demás se cancelaron.
          if ($at === false || $at->getTimestamp() < $now || strcasecmp(trim((string) $row['estado']), 'No') !== 0) continue;
          $out[$task] = min($out[$task] ?? PHP_INT_MAX, $at->getTimestamp());
        }
      }
    } catch (\Throwable $error) {
      error_log('[calificacion:citas] ' . $error->getMessage());
    }
    return $out;
  }

  /** Lo que sigue: la cita, la fecha para retomarla o el recordatorio más cercano. @param array<string,mixed> $task @return array{0:string,1:int}|null */
  private static function next(array $task, ?int $appointment, int $today): ?array
  {
    $dates = [];
    if ($appointment !== null) $dates['Cita'] = $appointment;
    foreach (['Retomarla' => CommercialTicketsRepository::RESUME_COLUMN, 'Recordatorio' => 'fecha_recordatorio'] as $name => $column) {
      $at = (int) ($task[$column] ?? 0);
      if ($at >= $today) $dates[$name] = $at;
    }
    if ($dates === []) return null;
    asort($dates);
    return [(string) array_key_first($dates), (int) reset($dates)];
  }

  /**
   * @param array<string,mixed> $input ca_estado, ca_dato, ca_empleado, ca_q, ca_page
   * @return array{rows:list<array<string,mixed>>,counts:array<string,int>,total:int,filters:array{estado:string,dato:string,empleado:string,q:string},employees:array<string,string>,fields:array<string,int>,page:int,pages:int}
   */
  public function listing(array $input, ?string $employee, int $now): array
  {
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? mb_substr(trim((string) $input[$key]), 0, 80) : '';
    $filters = ['estado' => isset(self::GROUPS[$text('ca_estado')]) ? $text('ca_estado') : Qualification::PENDING, 'dato' => $text('ca_dato'), 'empleado' => $text('ca_empleado'), 'q' => $text('ca_q')];
    $tasks = $this->tasks($employee);
    $ids = array_map(static fn(array $task): int => (int) $task['_ID'], $tasks);
    (new ClientRequirements($this->db))->prepare();
    $saved = $this->group('SELECT id_ticket, campo, estado, valor, id_empleado, fecha FROM `' . $this->db->table('scm_client_requirements') . '` WHERE id_ticket IN ({ids}) ORDER BY id', $ids, 'id_ticket');
    $calls = $this->group('SELECT `_ID`, `fecha`, `cliente_inmediato`, `mes_inmueble` FROM `' . $this->db->table('jet_cct_cct_llamadas') . '` WHERE `_ID` IN ({ids})',
      array_values(array_filter(array_map(static fn(array $task): int => (int) ($task['id_llamada'] ?? 0), $tasks))), '_ID');
    $needle = mb_strtolower(ltrim($filters['q'], '#'), 'UTF-8');
    $employees = $items = [];
    foreach ($tasks as $task) {
      $id = (int) $task['_ID'];
      $who = trim((string) $task['id_empleado']);
      if ($employee === null && $who !== '' && $who !== '0') $employees[$who] = trim((string) $task['nombre_empleado']) ?: 'Funcionario ' . $who;
      if ($employee === null && $filters['empleado'] !== '' && $who !== $filters['empleado']) continue;
      if ($needle !== '' && (string) $id !== $needle && !str_contains(mb_strtolower((string) $task['solicitante'], 'UTF-8'), $needle)) continue;
      $items[] = ['tarea' => $id, 'fila' => $task] + ClientRequirements::qualification($task, $saved[$id] ?? [], $calls[(int) ($task['id_llamada'] ?? 0)][0] ?? null, $now);
    }
    asort($employees);
    $counts = array_fill_keys(array_keys(self::GROUPS), 0);
    $fields = [];
    foreach ($items as $item) {
      $counts[$item['estado']]++;
      foreach ($item['estado'] === $filters['estado'] ? $item['pendientes'] : [] as $key) $fields[$key] = ($fields[$key] ?? 0) + 1;
    }
    arsort($fields);
    $items = array_values(array_filter($items, static fn(array $item): bool => $item['estado'] === $filters['estado'] && ($filters['dato'] === '' || in_array($filters['dato'], $item['pendientes'], true))));
    // Primero lo que lleva más tiempo pendiente; entre las que empezaron a contar el mismo día, la más nueva.
    usort($items, static fn(array $a, array $b): int => [$a['desde'], $b['tarea']] <=> [$b['desde'], $a['tarea']]);
    $total = count($items);
    $pages = max(1, (int) ceil($total / self::PER_PAGE));
    $page = min($pages, max(1, (int) $text('ca_page')));
    $rows = array_slice($items, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
    $appointments = $this->appointments(array_column($rows, 'tarea'), $now);
    $today = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('America/Bogota'))->setTime(0, 0)->getTimestamp();
    foreach ($rows as &$row) $row += ['sigue' => self::next($row['fila'], $appointments[$row['tarea']] ?? null, $today), 'dias' => $row['desde'] > 0 ? max(0, intdiv($today - $row['desde'], 86400)) : 0];
    unset($row);
    return ['rows' => $rows, 'counts' => $counts, 'total' => $total, 'filters' => $filters, 'employees' => $employees, 'fields' => $fields, 'page' => $page, 'pages' => $pages];
  }
}
