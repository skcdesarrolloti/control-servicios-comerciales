<?php

declare(strict_types=1);

namespace SCM\Commercial\Reports;

use SCM\Commercial\Closures\ClosureCatalog;
use SCM\Commercial\Closures\ReasonCategories;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\CommercialTaskReasons;
use SCM\Commercial\CommercialTaskTools;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Reportes › Motivos de cierre: por qué se cierran, se desisten y se postergan las tareas comerciales y por qué se
 * rechazan o desisten los estudios de aseguradora, para saber en qué mejorar. Cuenta los motivos elegidos de las listas
 * de CommercialTaskReasons (motivo_cierre con su fecha_cierre, motivo_postergacion; motivo_rechazo y razon_desistido del
 * estudio), separados por negocio (arriendo, venta…), resultado y funcionario.
 *
 * Los cierres se cuentan por la fecha en que se cerraron (fecha_cierre; las tareas cerradas antes de que existiera, por su
 * última actividad). Las postergadas son las que siguen postergadas hoy. Los estudios, por su última modificación.
 * Las consultas solo agrupan; los filtros de negocio, funcionario y resultado se aplican después, sobre esos grupos.
 */
final class CommercialReasonsReport
{
  /** Negocio de la tarea según su tema. */
  public const GROUPS = ['arriendo' => 'Arriendo', 'venta' => 'Venta', 'arriendo_venta' => 'Arriendo o venta', 'otros' => 'Captación y otros'];

  private Database $db;
  /** @var array<string,bool> */
  private array $columns = [];

  /** @param Settings $settings La configuración de este panel (App::settings): las categorías elegidas en Motivos y listas. */
  public function __construct(Database $db, private Settings $settings)
  {
    $this->db = $db;
  }

  /** Negocio (clave de GROUPS) de un tema de tarea. */
  public static function group(string $topic): string
  {
    $key = CommercialTaskTools::topicKey($topic);
    $rent = str_contains($key, 'arriendo');
    $sale = str_contains($key, 'venta');
    return $rent && $sale ? 'arriendo_venta' : ($rent ? 'arriendo' : ($sale ? 'venta' : 'otros'));
  }

  /**
   * @param array{negocio?:string,funcionario?:string,resultado?:string} $filters
   * @return array<string,mixed>
   */
  public function report(string $from, string $to, array $filters = []): array
  {
    $zone = new \DateTimeZone('America/Bogota');
    $start = (new \DateTimeImmutable($from . ' 00:00:00', $zone))->getTimestamp();
    $end = (new \DateTimeImmutable($to . ' 23:59:59', $zone))->getTimestamp();
    $group = isset(self::GROUPS[$filters['negocio'] ?? '']) ? (string) $filters['negocio'] : '';
    $employee = trim((string) ($filters['funcionario'] ?? ''));
    $result = in_array($filters['resultado'] ?? '', CommercialStatusCatalog::CLOSED, true) ? (string) $filters['resultado'] : '';
    $keep = static fn(array $row): bool => ($group === '' || $row['grupo'] === $group) && ($employee === '' || $row['empleado'] === $employee);

    $closed = $this->closedGroups($start, $end);
    $employees = array_values(array_unique(array_column($closed, 'empleado')));
    $closed = array_values(array_filter($closed, static fn(array $row): bool => $keep($row) && ($result === '' || $row['resultado'] === $result)));
    $postponed = array_values(array_filter($this->postponedGroups(), $keep));
    $studies = $group === '' || $group === 'arriendo' ? array_values(array_filter($this->studyGroups($from, $to), static fn(array $row): bool => $employee === '' || $row['empleado'] === $employee)) : [];

    $desisted = array_values(array_filter($closed, static fn(array $row): bool => $row['resultado'] === CommercialTaskReasons::DESISTED));
    $others = array_values(array_filter($closed, static fn(array $row): bool => $row['resultado'] !== CommercialTaskReasons::DESISTED));
    $total = array_sum(array_column($closed, 'total'));
    $withReason = array_sum(array_column(array_filter($closed, static fn(array $row): bool => $row['motivo'] !== ''), 'total'));
    $chosen = ReasonCategories::chosen($this->settings);
    $lists = ['desistimiento' => self::byReason($desisted), 'cierre' => self::byReason($others, true), 'postergacion' => self::byReason($postponed)];
    $categories = [];
    foreach ($lists as $list => $items) {
      foreach ($items as $index => $item) $lists[$list][$index]['categoria'] = ReasonCategories::labels($list)[ReasonCategories::of($list, $item['motivo'], $chosen)];
      $categories[$list] = self::byCategory($lists[$list]);
    }
    $names = $this->employeeNames(array_values(array_unique(array_merge($employees, array_column($studies, 'empleado'), array_column($postponed, 'empleado')))));

    return [
      'from' => $from, 'to' => $to, 'negocio' => $group, 'funcionario' => $employee, 'resultado' => $result,
      'ready' => $this->hasColumn('jet_cct_tickets', 'motivo_cierre'),
      'resumen' => [
        'cerradas' => $total,
        'desistidas' => array_sum(array_column($desisted, 'total')),
        'con_motivo' => $withReason,
        'sin_motivo' => $total - $withReason,
        'postergadas' => array_sum(array_column($postponed, 'total')),
      ],
      'desistimiento' => $lists['desistimiento'],
      'cierre' => $lists['cierre'],
      'categorias' => $categories,
      'resultados' => self::byResult($closed),
      'funcionarios' => self::byEmployee($closed, $names),
      'postergacion' => $lists['postergacion'],
      'estudios' => [
        'rechazo' => self::byReason(array_values(array_filter($studies, static fn(array $row): bool => $row['tipo'] === 'rechazo'))),
        'desistimiento' => self::byReason(array_values(array_filter($studies, static fn(array $row): bool => $row['tipo'] === 'desistimiento'))),
      ],
      'arriendo' => $group === '' || $group === 'arriendo' ? $this->outcomes($start, $end, $employee, ClosureCatalog::RENT) : null,
      'venta' => $group === '' || $group === 'venta' ? $this->outcomes($start, $end, $employee, ClosureCatalog::SALE) : null,
      'grupos' => self::GROUPS,
      'results' => CommercialStatusCatalog::CLOSED,
      'employees' => array_map(static fn(string $id): array => ['id' => $id, 'nombre' => $names[$id] ?? ('Funcionario ' . $id)], self::sortedByName($employees, $names)),
    ];
  }

  /** Qué pasó con los clientes de arriendo o de venta (TaskClosures); null si aún no hay cierres con ese dato. @return array<string,mixed>|null */
  private function outcomes(int $start, int $end, string $employee, string $kind): ?array
  {
    try {
      return (new \SCM\Commercial\Closures\TaskClosures($this->db, $this->settings))->summary($start, $end, $employee, $kind);
    } catch (\Throwable $exception) {
      error_log('[motivos-cierre:clientes] ' . $exception->getMessage());
      return null;
    }
  }

  /** @return list<array{motivo:string,resultado:string,grupo:string,empleado:string,total:int}> Tareas cerradas en el periodo, agrupadas. */
  private function closedGroups(int $start, int $end): array
  {
    $table = $this->db->table('jet_cct_tickets');
    $reason = $this->hasColumn('jet_cct_tickets', 'motivo_cierre') ? "TRIM(COALESCE(t.`motivo_cierre`, ''))" : "''";
    $touched = "(COALESCE(t.`fecha_actualizacion`, 0) + 0)";
    $date = $this->hasColumn('jet_cct_tickets', CommercialTaskReasons::CLOSED_AT)
      ? "(CASE WHEN COALESCE(t.`" . CommercialTaskReasons::CLOSED_AT . "`, 0) + 0 > 0 THEN t.`" . CommercialTaskReasons::CLOSED_AT . "` + 0 ELSE {$touched} END)"
      : $touched;
    [$topicIn, $topics] = self::in(CommercialTicketsRepository::COMMERCIAL_TOPICS);
    [$statusIn, $statuses] = self::in(CommercialStatusCatalog::CLOSED);
    $rows = $this->db->getResults(
      "SELECT {$reason} AS motivo, TRIM(t.`estado_comercial`) AS resultado, TRIM(t.`tema_ayuda`) AS tema, TRIM(CAST(t.`id_empleado` AS CHAR)) AS empleado, COUNT(*) AS total
         FROM `{$table}` t
        WHERE t.`tema_ayuda` IN ({$topicIn}) AND TRIM(t.`estado_comercial`) IN ({$statusIn}) AND {$date} BETWEEN (? + 0) AND (? + 0)
        GROUP BY motivo, resultado, tema, empleado",
      array_merge($topics, $statuses, [$start, $end])
    );
    return self::grouped($rows, static fn(array $row): array => ['resultado' => trim((string) ($row['resultado'] ?? ''))]);
  }

  /** @return list<array{motivo:string,grupo:string,empleado:string,total:int}> Tareas postergadas hoy, por motivo. */
  private function postponedGroups(): array
  {
    if (!$this->hasColumn('jet_cct_tickets', 'motivo_postergacion')) {
      return [];
    }
    [$topicIn, $topics] = self::in(CommercialTicketsRepository::COMMERCIAL_TOPICS);
    [$statusIn, $statuses] = self::in(CommercialStatusCatalog::POSTPONED);
    $rows = $this->db->getResults(
      "SELECT TRIM(COALESCE(t.`motivo_postergacion`, '')) AS motivo, TRIM(t.`tema_ayuda`) AS tema, TRIM(CAST(t.`id_empleado` AS CHAR)) AS empleado, COUNT(*) AS total
         FROM `" . $this->db->table('jet_cct_tickets') . "` t
        WHERE t.`tema_ayuda` IN ({$topicIn}) AND TRIM(t.`estado_comercial`) IN ({$statusIn})
        GROUP BY motivo, tema, empleado",
      array_merge($topics, $statuses)
    );
    return self::grouped($rows);
  }

  /**
   * Estudios rechazados (motivo_rechazo) y desistidos (razon_desistido sin la observación que va después de « · ») cuya
   * última modificación cae en el periodo. Son siempre de arriendo.
   * @return list<array{tipo:string,motivo:string,empleado:string,total:int}>
   */
  private function studyGroups(string $from, string $to): array
  {
    $name = 'jet_cct_estudios_aseguradoras';
    if (!$this->hasColumn($name, 'razon_desistido')) {
      return [];
    }
    $rejected = $this->hasColumn($name, 'motivo_rechazo') ? "TRIM(COALESCE(e.`motivo_rechazo`, ''))" : "''";
    $rows = $this->db->getResults(
      "SELECT TRIM(e.`estado`) AS estado, TRIM(COALESCE(e.`estado_contrato`, '')) AS contrato, {$rejected} AS rechazo, TRIM(COALESCE(e.`razon_desistido`, '')) AS desistido,
              TRIM(CAST(e.`id_empleado` AS CHAR)) AS empleado, COUNT(*) AS total
         FROM `" . $this->db->table($name) . "` e
        WHERE e.`cct_modified` BETWEEN ? AND ? AND (TRIM(e.`estado`) IN ('Rechazado', 'Desistido') OR LOWER(TRIM(COALESCE(e.`estado_contrato`, ''))) = 'desistido')
        GROUP BY estado, contrato, rechazo, desistido, empleado",
      [$from . ' 00:00:00', $to . ' 23:59:59']
    );
    $out = [];
    foreach ($rows as $row) {
      $rejection = (string) ($row['estado'] ?? '') === 'Rechazado';
      $reason = $rejection ? (string) ($row['rechazo'] ?? '') : trim(explode(' · ', (string) ($row['desistido'] ?? ''), 2)[0]);
      $out[] = ['tipo' => $rejection ? 'rechazo' : 'desistimiento', 'motivo' => $reason, 'grupo' => 'arriendo', 'empleado' => (string) ($row['empleado'] ?? ''), 'total' => (int) ($row['total'] ?? 0)];
    }
    return $out;
  }

  /**
   * @param list<array<string,mixed>> $rows
   * @param (callable(array<string,mixed>):array<string,mixed>)|null $extra
   * @return list<array<string,mixed>>
   */
  private static function grouped(array $rows, ?callable $extra = null): array
  {
    return array_map(static fn(array $row): array => [
      'motivo' => trim((string) ($row['motivo'] ?? '')), 'grupo' => self::group((string) ($row['tema'] ?? '')),
      'empleado' => trim((string) ($row['empleado'] ?? '')), 'total' => (int) ($row['total'] ?? 0),
    ] + ($extra !== null ? $extra($row) : []), $rows);
  }

  /**
   * Motivos de más a menos frecuente (sin los vacíos), con su total, su parte del total y cuántos de cada negocio.
   * @param list<array<string,mixed>> $rows
   * @return list<array{motivo:string,total:int,porcentaje:int,grupos:array<string,int>,resultados?:array<string,int>}>
   */
  private static function byReason(array $rows, bool $results = false): array
  {
    $out = [];
    foreach ($rows as $row) {
      $reason = (string) $row['motivo'];
      if ($reason === '') {
        continue;
      }
      $key = mb_strtolower($reason, 'UTF-8');
      $item = $out[$key] ?? ['motivo' => $reason, 'total' => 0, 'porcentaje' => 0, 'grupos' => array_fill_keys(array_keys(self::GROUPS), 0), 'resultados' => []];
      $total = (int) $row['total'];
      $item['total'] += $total;
      $item['grupos'][(string) $row['grupo']] = ($item['grupos'][(string) $row['grupo']] ?? 0) + $total;
      if ($results) {
        $item['resultados'][(string) $row['resultado']] = ($item['resultados'][(string) $row['resultado']] ?? 0) + $total;
      }
      $out[$key] = $item;
    }
    $sum = array_sum(array_column($out, 'total'));
    $list = [];
    foreach ($out as $item) {
      $item['porcentaje'] = $sum > 0 ? (int) round($item['total'] * 100 / $sum) : 0;
      arsort($item['resultados']);
      if (!$results) {
        unset($item['resultados']);
      }
      $list[] = $item;
    }
    usort($list, static fn(array $a, array $b): int => [$b['total'], $a['motivo']] <=> [$a['total'], $b['motivo']]);
    return $list;
  }

  /**
   * Los motivos sumados por categoría, de más a menos frecuente.
   * @param list<array<string,mixed>> $items byReason con su categoria
   * @return list<array{categoria:string,total:int,porcentaje:int}>
   */
  private static function byCategory(array $items): array
  {
    $totals = [];
    foreach ($items as $item) $totals[$item['categoria']] = ($totals[$item['categoria']] ?? 0) + (int) $item['total'];
    arsort($totals);
    $sum = array_sum($totals);
    $out = [];
    foreach ($totals as $category => $total) $out[] = ['categoria' => (string) $category, 'total' => $total, 'porcentaje' => $sum > 0 ? (int) round($total * 100 / $sum) : 0];
    return $out;
  }

  /**
   * Cada resultado de cierre con cuántas tareas tuvieron motivo y cuántas no.
   * @param list<array<string,mixed>> $rows
   * @return list<array{resultado:string,total:int,con_motivo:int,sin_motivo:int}>
   */
  private static function byResult(array $rows): array
  {
    $out = [];
    foreach ($rows as $row) {
      $result = (string) $row['resultado'];
      $item = $out[$result] ?? ['resultado' => $result, 'total' => 0, 'con_motivo' => 0, 'sin_motivo' => 0];
      $item['total'] += (int) $row['total'];
      if ((string) $row['motivo'] !== '') {
        $item['con_motivo'] += (int) $row['total'];
      } else {
        $item['sin_motivo'] += (int) $row['total'];
      }
      $out[$result] = $item;
    }
    $list = array_values($out);
    usort($list, static fn(array $a, array $b): int => [$b['total'], $a['resultado']] <=> [$a['total'], $b['resultado']]);
    return $list;
  }

  /**
   * Cada funcionario: tareas cerradas, cuántas desistidas y el motivo de desistimiento que más se le repite.
   * @param list<array<string,mixed>> $rows
   * @param array<string,string> $names
   * @return list<array{id:string,nombre:string,cerradas:int,desistidas:int,porcentaje:int,principal:string}>
   */
  private static function byEmployee(array $rows, array $names): array
  {
    $out = [];
    $reasons = [];
    foreach ($rows as $row) {
      $id = (string) $row['empleado'];
      $total = (int) $row['total'];
      $item = $out[$id] ?? ['id' => $id, 'nombre' => $id === '' ? 'Sin responsable' : ($names[$id] ?? 'Funcionario ' . $id), 'cerradas' => 0, 'desistidas' => 0, 'porcentaje' => 0, 'principal' => ''];
      $item['cerradas'] += $total;
      if ((string) $row['resultado'] === CommercialTaskReasons::DESISTED) {
        $item['desistidas'] += $total;
        $reason = (string) $row['motivo'];
        if ($reason !== '') {
          $reasons[$id][$reason] = ($reasons[$id][$reason] ?? 0) + $total;
        }
      }
      $out[$id] = $item;
    }
    $list = [];
    foreach ($out as $id => $item) {
      $item['porcentaje'] = $item['cerradas'] > 0 ? (int) round($item['desistidas'] * 100 / $item['cerradas']) : 0;
      if (!empty($reasons[$id])) {
        arsort($reasons[$id]);
        $item['principal'] = (string) array_key_first($reasons[$id]);
      }
      $list[] = $item;
    }
    usort($list, static fn(array $a, array $b): int => [$b['cerradas'], $a['nombre']] <=> [$a['cerradas'], $b['nombre']]);
    return $list;
  }

  /** @param list<string> $ids @return array<string,string> id_empleado => nombre */
  private function employeeNames(array $ids): array
  {
    $ids = array_values(array_filter($ids, static fn(string $id): bool => $id !== ''));
    if ($ids === []) {
      return [];
    }
    [$in, $args] = self::in($ids);
    $names = [];
    foreach ($this->db->getResults('SELECT `id_empleado`, `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE `id_empleado` IN (' . $in . ')', $args) as $row) {
      $names[trim((string) ($row['id_empleado'] ?? ''))] = trim((string) ($row['nombre'] ?? ''));
    }
    return $names;
  }

  /** @param list<string> $ids @param array<string,string> $names @return list<string> */
  private static function sortedByName(array $ids, array $names): array
  {
    $ids = array_values(array_filter($ids, static fn(string $id): bool => $id !== ''));
    usort($ids, static fn(string $a, string $b): int => strcasecmp($names[$a] ?? $a, $names[$b] ?? $b));
    return $ids;
  }

  /** @param list<string> $values @return array{0:string,1:list<string>} */
  private static function in(array $values): array
  {
    return [implode(',', array_fill(0, count($values), '?')), $values];
  }

  /** Si la columna existe (consulta de prueba: sirve igual en MySQL que en la base de pruebas). */
  private function hasColumn(string $name, string $column): bool
  {
    $key = $name . '.' . $column;
    if (!isset($this->columns[$key])) {
      try {
        $this->db->getResults('SELECT `' . $column . '` FROM `' . $this->db->table($name) . '` LIMIT 0');
        $this->columns[$key] = true;
      } catch (\Throwable) {
        $this->columns[$key] = false;
      }
    }
    return $this->columns[$key];
  }
}
