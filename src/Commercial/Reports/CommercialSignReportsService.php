<?php

declare(strict_types=1);

namespace SCM\Commercial\Reports;

use SCM\Core\Database;

/**
 * Reportes de avisos (wp_jet_cct_reportes_avisos): los crea cada retoque con aviso pegado de quien cobra por aviso
 * (CommercialSignService). Lógica traída del plugin reportes-avisos (includes/class-reportes-system.php), con cuenta de
 * cobro como los reportes comerciales:
 * - el funcionario elige los suyos sin exportar y crea su cuenta de cobro (PDF y Excel); quedan exportados;
 * - quien paga marca pagadas las cuentas (y sus reportes) o, para los exportados antes de las cuentas, los reportes con
 *   el nombre de quien autoriza, que va en el Excel (shortcode reporte_admin).
 * Las cuentas van en wp_jet_cct_cuentas_cobro con el prefijo CCO-AV-: empieza por CCO- para que el panel inmobiliario no
 * las tome, y CommercialReportsService las excluye porque sus números son de esta tabla y no de reportes_comerciales.
 * Lo de una persona se filtra por su id_empleado exacto; sin saber quién es no se muestra nada.
 */
final class CommercialSignReportsService
{
  public const OWN_STATES = ['no_exportados', 'exportados', 'pagados'];
  public const TEAM_STATES = ['sin_exportar', 'no_pagados', 'pagados'];
  public const PER_PAGE = 40;
  public const ACCOUNT_PREFIX = 'CCO-AV-';

  public function __construct(private Database $db) {}

  private function table(): string
  {
    return '`' . $this->db->table('jet_cct_reportes_avisos') . '`';
  }

  /** Condición SQL de cada estado ('Si'/'No'; vacío cuenta como No). */
  private static function stateWhere(string $state): string
  {
    $exported = "LOWER(TRIM(COALESCE(exportado, ''))) = 'si'";
    $paid = "LOWER(TRIM(COALESCE(fue_pagado, ''))) = 'si'";
    return match ($state) {
      'no_exportados', 'sin_exportar' => "NOT ($exported) AND NOT ($paid)",
      'exportados', 'no_pagados' => "$exported AND NOT ($paid)",
      default => $paid,
    };
  }

  /**
   * @param array<string,string> $filters inmueble, desde, hasta y, en el consolidado, funcionario.
   * @return array{0:list<string>,1:list<mixed>}
   */
  private static function filterWhere(array $filters): array
  {
    $where = []; $params = [];
    if (($filters['funcionario'] ?? '') !== '') { $where[] = 'TRIM(id_empleado) = ?'; $params[] = $filters['funcionario']; }
    if (($filters['inmueble'] ?? '') !== '') { $where[] = 'TRIM(id_inmueble) = ?'; $params[] = ltrim($filters['inmueble'], '#'); }
    foreach (['desde' => '00:00:00', 'hasta' => '23:59:59'] as $key => $time) {
      $day = $filters[$key] ?? '';
      if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) !== 1) continue;
      $stamp = strtotime($day . ' ' . $time);
      if ($stamp === false) continue;
      // Entero de strtotime (no viene del usuario): va en la consulta para comparar como número también en SQLite.
      $where[] = '(fecha + 0) ' . ($key === 'desde' ? '>=' : '<=') . ' ' . (int) $stamp;
    }
    return [$where, $params];
  }

  /** @param array<string,mixed> $row @return array<string,mixed> */
  private static function item(array $row): array
  {
    $observation = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) ($row['observacion'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    return [
      'id' => (int) $row['_ID'], 'fecha' => (int) ($row['fecha'] ?? 0), 'tipo' => trim((string) ($row['tipo_reporte'] ?? '')) ?: 'Retoque',
      'funcionario' => trim((string) ($row['funcionario'] ?? '')), 'id_empleado' => trim((string) ($row['id_empleado'] ?? '')),
      'id_inmueble' => trim((string) ($row['id_inmueble'] ?? '')), 'id_ticket' => trim((string) ($row['id_ticket'] ?? '')), 'id_aviso' => trim((string) ($row['id_aviso'] ?? '')),
      'valor' => CommercialReportsService::money(is_numeric($row['valor'] ?? null) ? (int) round((float) $row['valor']) : ($row['valor'] ?? '')),
      'observacion' => preg_replace('/\s*Ver aviso$/u', '', $observation) ?? $observation,
      'exportado' => CommercialReportsService::isYes($row['exportado'] ?? ''), 'pagado' => CommercialReportsService::isYes($row['fue_pagado'] ?? ''),
    ];
  }

  /**
   * @param list<string> $states
   * @param array{0:list<string>,1:list<mixed>} $base
   * @return array<string,int>
   */
  private function counts(array $states, array $base): array
  {
    $counts = [];
    foreach ($states as $state) {
      $where = array_merge($base[0], [self::stateWhere($state)]);
      $counts[$state] = (int) $this->db->getVar('SELECT COUNT(*) FROM ' . $this->table() . ' WHERE ' . implode(' AND ', $where), $base[1]);
    }
    return $counts;
  }

  /**
   * Mis reportes de avisos.
   * @param array<string,string> $filters
   * @return array{items:list<array<string,mixed>>,counts:array<string,int>,summary:array{count:int,total:int}}
   */
  public function own(string $employeeId, string $state, array $filters = []): array
  {
    $state = in_array($state, self::OWN_STATES, true) ? $state : 'no_exportados';
    $employeeId = trim($employeeId);
    if ($employeeId === '') return ['items' => [], 'counts' => array_fill_keys(self::OWN_STATES, 0), 'summary' => ['count' => 0, 'total' => 0]];
    [$where, $params] = self::filterWhere(['inmueble' => $filters['inmueble'] ?? '', 'desde' => $filters['desde'] ?? '', 'hasta' => $filters['hasta'] ?? '']);
    array_unshift($where, 'TRIM(id_empleado) = ?'); array_unshift($params, $employeeId);
    $rows = $this->db->getResults('SELECT * FROM ' . $this->table() . ' WHERE ' . implode(' AND ', array_merge($where, [self::stateWhere($state)])) . ' ORDER BY (fecha + 0) DESC, _ID DESC', $params);
    $items = array_map([self::class, 'item'], $rows);
    return ['items' => $items, 'counts' => $this->counts(self::OWN_STATES, [$where, $params]), 'summary' => ['count' => count($items), 'total' => array_sum(array_column($items, 'valor'))]];
  }

  /**
   * Reportes de avisos de todo el equipo.
   * @param array<string,string> $filters
   * @return array<string,mixed>
   */
  public function team(string $state, array $filters, int $page): array
  {
    $state = in_array($state, self::TEAM_STATES, true) ? $state : 'no_pagados';
    [$where, $params] = self::filterWhere($filters);
    $all = array_merge($where, [self::stateWhere($state)]);
    $sql = ' FROM ' . $this->table() . ' WHERE ' . implode(' AND ', $all);
    $total = (int) $this->db->getVar('SELECT COUNT(*)' . $sql, $params);
    $sum = (int) round((float) $this->db->getVar('SELECT COALESCE(SUM(valor + 0), 0)' . $sql, $params));
    $pages = max(1, (int) ceil($total / self::PER_PAGE));
    $page = max(1, min($pages, $page));
    $rows = $this->db->getResults('SELECT *' . $sql . ' ORDER BY (fecha + 0) DESC, _ID DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $params);
    return [
      'items' => array_map([self::class, 'item'], $rows), 'counts' => $this->counts(self::TEAM_STATES, [$where, $params]),
      'summary' => ['count' => $total, 'total' => $sum], 'page' => $page, 'pages' => $pages, 'employees' => $this->employees(),
    ];
  }

  /** @return list<array{id:string,nombre:string}> Funcionarios con reportes de avisos, por nombre. */
  public function employees(): array
  {
    $rows = $this->db->getResults('SELECT TRIM(r.id_empleado) AS id, MAX(COALESCE(NULLIF(TRIM(f.nombre), \'\'), TRIM(r.funcionario))) AS nombre FROM ' . $this->table() . ' r LEFT JOIN `' . $this->db->table('jet_cct_funcionarios') . "` f ON TRIM(f.id_empleado) = TRIM(r.id_empleado) WHERE TRIM(COALESCE(r.id_empleado, '')) <> '' GROUP BY TRIM(r.id_empleado) ORDER BY nombre");
    return array_map(static fn(array $row): array => ['id' => (string) $row['id'], 'nombre' => (string) ($row['nombre'] ?: 'Funcionario #' . $row['id'])], $rows);
  }

  /**
   * Evidencia del aviso de un reporte (jet_cct_retoques), para verla en una ventana del panel en vez de la página vieja
   * (mi-cuenta/aviso). null si el reporte no existe; el aviso puede faltar en reportes viejos.
   * @return array{reporte:array<string,mixed>,aviso:array<string,mixed>|null}|null
   */
  public function evidence(int $reportId): ?array
  {
    $row = $reportId > 0 ? $this->db->getRow('SELECT * FROM ' . $this->table() . ' WHERE _ID = ? LIMIT 1', [$reportId]) : null;
    if (!$row) return null;
    $report = self::item($row);
    $sign = $report['id_aviso'] !== '' && ctype_digit($report['id_aviso']) ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_retoques') . '` WHERE _ID = ? LIMIT 1', [(int) $report['id_aviso']]) : null;
    return ['reporte' => $report, 'aviso' => $sign ? self::signItem($sign) : null];
  }

  /**
   * Datos del aviso (jet_cct_retoques) para su ventana «Ver aviso»: Reportes de avisos y la tarea usan la misma.
   * @param array<string,mixed> $sign
   * @return array<string,mixed>
   */
  public static function signItem(array $sign): array
  {
    $photos = array_values(array_filter(array_map('trim', explode(',', (string) ($sign['fotos'] ?? ''))), static fn(string $url): bool => filter_var($url, FILTER_VALIDATE_URL) !== false && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)));
    $text = static fn(string $key): string => trim((string) ($sign[$key] ?? ''));
    return [
      'id' => (int) $sign['_ID'], 'tipo' => $text('tipo_aviso'), 'fecha' => (int) ($sign['fecha'] ?? 0), 'creador' => $text('creador'),
      'id_inmueble' => $text('id_inmueble'), 'barrio' => $text('barrio'), 'ruta' => $text('ruta'), 'punto_referencia' => $text('punto_referencia'),
      'tipo_inmueble' => $text('tipo_inmueble'), 'categoria' => $text('categoria'), 'pego_aviso' => $text('pego_aviso'), 'razon' => $text('razon'), 'fotos' => $photos,
    ];
  }

  /**
   * Marca pagados los reportes exportados elegidos.
   * @param list<int> $ids
   * @return list<array<string,mixed>>
   */
  public function pay(array $ids): array
  {
    $items = $this->mark($ids, 'no_pagados', ['fue_pagado' => 'Si'], '', [], 'Algunos reportes ya se pagaron o no se han exportado. Recarga la lista.');
    $this->closePaidAccounts();
    return $items;
  }

  /**
   * @param list<int> $ids
   * @param array<string,string> $changes
   * @param list<mixed> $ownerParams
   * @return list<array<string,mixed>>
   */
  private function mark(array $ids, string $state, array $changes, string $owner, array $ownerParams, string $conflict): array
  {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    if ($ids === []) throw new \DomainException('Selecciona al menos un reporte.');
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $lock = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
      $where = ['_ID IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', self::stateWhere($state)];
      if ($owner !== '') $where[] = $owner;
      $rows = $this->db->getResults('SELECT * FROM ' . $this->table() . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY (fecha + 0), _ID' . $lock, array_merge($ids, $ownerParams));
      if (count($rows) !== count($ids)) throw new \DomainException($conflict);
      foreach ($ids as $id) $this->db->update($this->db->table('jet_cct_reportes_avisos'), $changes + ['cct_modified' => date('Y-m-d H:i:s')], ['_ID' => $id]);
      $pdo->commit();
      return array_map([self::class, 'item'], $rows);
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $exception;
    }
  }

  // ── Cuentas de cobro de avisos ───────────────────────────────

  private function accountsTable(): string
  {
    return $this->db->table('jet_cct_cuentas_cobro');
  }

  /** @param array<string,mixed> $row @return array<string,mixed> */
  private static function presentAccount(array $row): array
  {
    $created = trim((string) ($row['fecha_creacion'] ?? ''));
    return [
      'id' => (int) ($row['_ID'] ?? 0), 'numero' => trim((string) ($row['numero_cuenta'] ?? '')),
      'id_empleado' => trim((string) ($row['id_empleado'] ?? '')), 'funcionario' => trim((string) ($row['nombre_funcionario'] ?? '')),
      'documento' => trim((string) ($row['documento_funcionario'] ?? '')), 'fecha_creacion' => $created, 'fecha' => substr($created, 0, 10),
      'fecha_inicio' => trim((string) ($row['fecha_inicio'] ?? '')), 'fecha_fin' => trim((string) ($row['fecha_fin'] ?? '')),
      'total' => (int) ($row['total_general'] ?? 0), 'cantidad' => (int) ($row['cantidad_reportes'] ?? 0),
      'pagada' => CommercialReportsService::accountPaid($row), 'fuera_plazo' => false,
      'report_ids' => CommercialReportsService::parseIds($row['reportes_incluidos'] ?? ''),
    ];
  }

  private function accountSelect(): string
  {
    $staff = $this->db->table('jet_cct_funcionarios');
    return "SELECT c.*, f.nombre AS nombre_funcionario, f.documento AS documento_funcionario
              FROM `{$this->accountsTable()}` c
              LEFT JOIN (SELECT TRIM(COALESCE(`id_empleado`, '')) AS emp, MAX(`nombre`) AS nombre, MAX(`documento`) AS documento FROM `{$staff}` GROUP BY TRIM(COALESCE(`id_empleado`, ''))) f
                ON f.emp = TRIM(COALESCE(c.`id_empleado`, ''))
             WHERE c.`numero_cuenta` LIKE ?";
  }

  /**
   * Cuentas de cobro de avisos; con $employeeId, solo las de esa persona.
   * @param array<string,string> $filters numero, funcionario, desde, hasta, estado (pagada|pendiente).
   * @return array{items:list<array<string,mixed>>,counts:array<string,int>,totals:array<string,int>}
   */
  public function accounts(array $filters, string $employeeId = ''): array
  {
    $result = ['items' => [], 'counts' => ['total' => 0, 'pagadas' => 0, 'pendientes' => 0], 'totals' => ['pendiente' => 0, 'pagado' => 0]];
    $sql = $this->accountSelect();
    $args = [self::ACCOUNT_PREFIX . '%'];
    if ($employeeId !== '') { $sql .= " AND TRIM(COALESCE(c.`id_empleado`, '')) = ?"; $args[] = $employeeId; }
    $number = mb_strtolower(trim((string) ($filters['numero'] ?? '')), 'UTF-8');
    $employee = trim((string) ($filters['funcionario'] ?? ''));
    $from = trim((string) ($filters['desde'] ?? ''));
    $to = trim((string) ($filters['hasta'] ?? ''));
    $state = trim((string) ($filters['estado'] ?? ''));
    foreach ($this->db->getResults($sql . ' ORDER BY c.`_ID` DESC', $args) as $row) {
      $account = self::presentAccount($row);
      $result['counts']['total']++;
      $result['counts'][$account['pagada'] ? 'pagadas' : 'pendientes']++;
      $result['totals'][$account['pagada'] ? 'pagado' : 'pendiente'] += $account['total'];
      if (($number !== '' && !str_contains(mb_strtolower($account['numero'], 'UTF-8'), $number))
        || ($employee !== '' && $account['id_empleado'] !== $employee)
        || ($from !== '' && $account['fecha'] < $from) || ($to !== '' && $account['fecha'] > $to)
        || ($state === 'pagada' && !$account['pagada']) || ($state === 'pendiente' && $account['pagada'])) {
        continue;
      }
      $result['items'][] = $account;
    }
    return $result;
  }

  /** @return array<string,mixed>|null Solo cuentas de avisos, con sus reportes. */
  public function account(int $id): ?array
  {
    if ($id <= 0) return null;
    $row = $this->db->getRow($this->accountSelect() . ' AND c.`_ID` = ? LIMIT 1', [self::ACCOUNT_PREFIX . '%', $id]);
    if ($row === null) return null;
    $account = self::presentAccount($row);
    $account['reportes'] = [];
    if ($account['report_ids'] !== []) {
      $marks = implode(',', array_fill(0, count($account['report_ids']), '?'));
      $account['reportes'] = array_map([self::class, 'item'], $this->db->getResults('SELECT * FROM ' . $this->table() . " WHERE _ID IN ({$marks}) ORDER BY (fecha + 0), _ID", $account['report_ids']));
    }
    return $account;
  }

  /**
   * Crea la cuenta con reportes propios sin exportar ni pagar; quedan exportados. La marca se hace primero y exige que
   * cambien todas las filas, así un reporte no puede quedar en dos cuentas.
   * @param list<int> $ids
   * @return array{id:int,numero:string,summary:array{count:int,total:int}}
   */
  public function createAccount(string $employeeId, array $ids): array
  {
    $employeeId = trim($employeeId);
    $ids = CommercialReportsService::cleanIds($ids);
    if ($employeeId === '') throw new \DomainException('No se pudo identificar al funcionario.');
    if ($ids === []) throw new \DomainException('Selecciona al menos un reporte.');
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $claim = $pdo->prepare('UPDATE ' . $this->table() . " SET exportado = 'Si', cct_modified = ? WHERE _ID IN ({$marks}) AND TRIM(id_empleado) = ? AND " . self::stateWhere('no_exportados'));
      $claim->execute(array_merge([date('Y-m-d H:i:s')], $ids, [$employeeId]));
      if ($claim->rowCount() !== count($ids)) throw new \DomainException('Algunos reportes no son tuyos o ya están en una cuenta de cobro. Recarga la lista.');
      $items = array_map([self::class, 'item'], $this->db->getResults('SELECT * FROM ' . $this->table() . " WHERE _ID IN ({$marks})", $ids));
      $total = array_sum(array_column($items, 'valor'));
      $dates = array_values(array_filter(array_column($items, 'fecha')));
      $now = date('Y-m-d H:i:s');
      $this->db->insert($this->accountsTable(), [
        'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $now, 'cct_modified' => $now,
        'numero_cuenta' => self::ACCOUNT_PREFIX, 'id_empleado' => $employeeId, 'fecha_creacion' => $now,
        'fecha_inicio' => date('Y-m-d', $dates !== [] ? min($dates) : time()), 'fecha_fin' => date('Y-m-d', $dates !== [] ? max($dates) : time()),
        'total_servicio' => (string) $total, 'total_transporte' => '0', 'total_general' => (string) $total,
        'cantidad_reportes' => (string) count($items), 'reportes_incluidos' => (string) json_encode(array_map('strval', array_column($items, 'id'))), 'fue_pagada' => 'No pagada',
      ]);
      $accountId = (int) $this->db->lastInsertId();
      $number = self::ACCOUNT_PREFIX . str_pad((string) $accountId, 6, '0', STR_PAD_LEFT);
      $this->db->update($this->accountsTable(), ['numero_cuenta' => $number, 'archivo_pdf' => 'cuenta_cobro_' . $number . '.pdf'], ['_ID' => $accountId]);
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
    return ['id' => $accountId, 'numero' => $number, 'summary' => ['count' => count($items), 'total' => $total]];
  }

  /**
   * Paga cuentas de avisos y sus reportes. Una cuenta comercial o administrativa se ignora aunque llegue su id.
   * @param list<int> $ids
   * @return array{accounts:int,reports:int}
   */
  public function payAccounts(array $ids): array
  {
    $ids = CommercialReportsService::cleanIds($ids);
    $result = ['accounts' => 0, 'reports' => 0];
    if ($ids === []) throw new \DomainException('Selecciona al menos una cuenta.');
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $reportIds = []; $accountIds = [];
      foreach ($this->db->getResults('SELECT _ID, numero_cuenta, reportes_incluidos FROM `' . $this->accountsTable() . "` WHERE _ID IN ({$marks})", $ids) as $row) {
        if (!str_starts_with(trim((string) ($row['numero_cuenta'] ?? '')), self::ACCOUNT_PREFIX)) continue;
        $accountIds[] = (int) $row['_ID'];
        $reportIds = array_merge($reportIds, CommercialReportsService::parseIds($row['reportes_incluidos'] ?? ''));
      }
      if ($accountIds !== []) {
        $statement = $pdo->prepare('UPDATE `' . $this->accountsTable() . "` SET fue_pagada = 'Pagada', cct_modified = ? WHERE _ID IN (" . implode(',', array_fill(0, count($accountIds), '?')) . ") AND COALESCE(fue_pagada, '') <> 'Pagada'");
        $statement->execute(array_merge([date('Y-m-d H:i:s')], $accountIds));
        $result['accounts'] = $statement->rowCount();
      }
      $reportIds = CommercialReportsService::cleanIds($reportIds);
      if ($reportIds !== []) {
        $statement = $pdo->prepare('UPDATE ' . $this->table() . " SET fue_pagado = 'Si', cct_modified = ? WHERE _ID IN (" . implode(',', array_fill(0, count($reportIds), '?')) . ') AND NOT (' . self::stateWhere('pagados') . ')');
        $statement->execute(array_merge([date('Y-m-d H:i:s')], $reportIds));
        $result['reports'] = $statement->rowCount();
      }
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
    return $result;
  }

  /** Una cuenta de avisos cuyos reportes ya se pagaron uno por uno (Pendientes de pago) queda pagada también. */
  private function closePaidAccounts(): void
  {
    foreach ($this->db->getResults('SELECT _ID, reportes_incluidos FROM `' . $this->accountsTable() . "` WHERE numero_cuenta LIKE ? AND COALESCE(fue_pagada, '') <> 'Pagada'", [self::ACCOUNT_PREFIX . '%']) as $row) {
      $reportIds = CommercialReportsService::parseIds($row['reportes_incluidos'] ?? '');
      if ($reportIds === []) continue;
      $unpaid = (int) $this->db->getVar('SELECT COUNT(*) FROM ' . $this->table() . ' WHERE _ID IN (' . implode(',', array_fill(0, count($reportIds), '?')) . ') AND NOT (' . self::stateWhere('pagados') . ')', $reportIds);
      if ($unpaid === 0) $this->db->update($this->accountsTable(), ['fue_pagada' => 'Pagada', 'cct_modified' => date('Y-m-d H:i:s')], ['_ID' => (int) $row['_ID']]);
    }
  }

  /**
   * Elimina reportes de avisos que no se han pagado (los pagados ya se cobraron). Deja constancia en el historial del
   * inmueble con el motivo y quién lo eliminó.
   * @param list<int> $ids
   * @param array{id_empleado:string,nombre:string} $actor
   * @return int Reportes eliminados.
   */
  public function delete(array $ids, string $reason, array $actor): int
  {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
    if ($ids === []) throw new \DomainException('Selecciona al menos un reporte.');
    if ($reason === '' || mb_strlen($reason) > 300) throw new \DomainException('Escribe el motivo para eliminar los reportes.');
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $lock = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
      $rows = $this->db->getResults('SELECT * FROM ' . $this->table() . ' WHERE _ID IN (' . implode(',', array_fill(0, count($ids), '?')) . ") AND NOT (LOWER(TRIM(COALESCE(fue_pagado, ''))) = 'si')" . $lock, $ids);
      if (count($rows) !== count($ids)) throw new \DomainException('Algunos reportes ya se pagaron o ya no existen. Recarga la lista.');
      $now = date('Y-m-d H:i:s');
      foreach ($rows as $row) {
        $item = self::item($row);
        $this->db->delete($this->db->table('jet_cct_reportes_avisos'), ['_ID' => $item['id']]);
        if ($item['id_inmueble'] === '') continue;
        $this->db->insert($this->db->table('jet_cct_historial_del_inmueble'), [
          'cct_status' => 'publish', 'cct_author_id' => $actor['id_empleado'], 'cct_created' => $now, 'cct_modified' => $now,
          'fecha' => time(), 'id_inmueble' => $item['id_inmueble'], 'id_ticket' => $item['id_ticket'], 'id_empleado' => $actor['id_empleado'], 'funcionario' => $actor['nombre'],
          'tipo_reporte' => 'Reporte de aviso eliminado',
          'observacion' => 'Se eliminó el reporte de aviso #' . $item['id'] . ' de ' . ($item['funcionario'] !== '' ? $item['funcionario'] : 'funcionario ' . $item['id_empleado']) . ' por $' . number_format($item['valor'], 0, ',', '.') . '. Motivo: ' . $reason,
        ]);
      }
      $pdo->commit();
      return count($rows);
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $exception;
    }
  }

  /**
   * Excel (HTML que abre Excel, como CommercialBillingDocument::excel) de los reportes exportados o pagados.
   * @param list<array<string,mixed>> $items
   */
  public static function excel(array $items, string $title, string $authorizedBy = ''): string
  {
    $cell = static function (mixed $value): string {
      $text = trim((string) $value);
      if ($text !== '' && preg_match('/^[=+\-@]/', $text) === 1) $text = "'" . $text;
      return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    };
    $headings = ['Consecutivo', 'Funcionario', 'Fecha', 'Tipo', 'Tarea', 'Inmueble', 'Valor'];
    if ($authorizedBy !== '') $headings[] = 'Autorizado por';
    $out = "\xEF\xBB\xBF" . '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>table{border-collapse:collapse}th,td{border:1px solid #b7b7b7;padding:6px}th{background:#f1f4f9}</style></head><body>';
    $out .= '<table><tr><th colspan="' . count($headings) . '">' . $cell($title) . '</th></tr><tr>';
    foreach ($headings as $heading) $out .= '<th>' . $heading . '</th>';
    $out .= '</tr>';
    $total = 0;
    foreach ($items as $item) {
      $total += (int) $item['valor'];
      $values = [$item['id'], $item['funcionario'], $item['fecha'] > 0 ? date('Y-m-d', (int) $item['fecha']) : '', $item['tipo'], $item['id_ticket'], $item['id_inmueble'], '$' . number_format((int) $item['valor'], 0, ',', '.')];
      if ($authorizedBy !== '') $values[] = $authorizedBy;
      $out .= '<tr>';
      foreach ($values as $value) $out .= '<td>' . $cell($value) . '</td>';
      $out .= '</tr>';
    }
    $out .= '<tr><th colspan="5">TOTAL (' . count($items) . ' reportes)</th><th></th><th>$' . number_format($total, 0, ',', '.') . '</th>' . ($authorizedBy !== '' ? '<th></th>' : '') . '</tr>';
    return $out . '</table></body></html>';
  }
}
