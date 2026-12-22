<?php

declare(strict_types=1);

namespace SCM\Commercial\Reports;

use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Comisión por primer arriendo: cuando un inmueble se arrienda por primera vez, su captador (`id_funcionario` del inmueble)
 * cobra un porcentaje del canon más la administración del contrato (wp_jet_cct_contratos_arrendamiento).
 *
 * - Primera vez: el contrato no tiene antes otro contrato del mismo inmueble que no sea desistido.
 * - Solo cuentan los contratos entregados desde START (más los de EARLIER_CONTRACTS), para no volver a pagar lo que ya se pagó a mano.
 * - El consultor/a la cobra desde Mis reportes: se crea un reporte comercial (tipo Captacion, con `id_contrato`) con el valor
 *   que calcula el sistema y sigue el flujo normal de cuentas de cobro.
 * - Un inmueble no se ofrece si ya tiene un reporte de arriendo o entrega (los que se hacían a mano) o si un administrador lo
 *   marcó como ya pagado (Settings: `comisiones_arriendo_pagadas`, por código de inmueble).
 */
final class CommercialRentCommissionService
{
  /** Porcentaje fijo del canon + administración. */
  public const PERCENT = 2;
  /** Fecha de entrega desde la que se cuenta (decidida el 2026-12-02 para no pagar dos veces lo anterior). */
  public const START = '2026-12-02';
  /**
   * Contratos entregados antes de START que sí se cobran por aquí, por su `_ID`: revisados uno a uno, sin reporte de arriendo
   * anterior. Las demás reglas (primer contrato, sin reporte ni marca de ya pagado) les aplican igual.
   * - 802: contrato 863, inmueble 151187, entregado el 2026-11-24 (pedido el 2026-12-22).
   */
  public const EARLIER_CONTRACTS = [802];
  public const SETTINGS_KEY = 'comisiones_arriendo_pagadas';
  public const OBSERVATION = 'Captación por inmueble arrendado por primera vez';
  public const REPORT_TYPE = 'Captacion';
  public const STATES = ['por_cobrar', 'cobrados', 'ya_pagados'];

  private Database $db;
  private Settings $settings;

  public function __construct(Database $db, Settings $settings)
  {
    $this->db = $db;
    $this->settings = $settings;
  }

  /** Valor en pesos de un texto como "1.004.185", "2066811", "No aplica" o "1.500.000,50". */
  public static function amount(mixed $value): int
  {
    $text = preg_replace('/,\d{1,2}\s*$/', '', trim((string) $value)) ?? '';
    $digits = preg_replace('/\D/', '', $text) ?? '';
    return $digits === '' ? 0 : (int) $digits;
  }

  public static function commission(int $base): int
  {
    return (int) round($base * self::PERCENT / 100);
  }

  /** @return array<string,array{fecha:string,por:string,nota:string}> Marcas de "ya pagado" por código de inmueble. */
  public function marks(): array
  {
    $marks = $this->settings->get(self::SETTINGS_KEY, []);
    return is_array($marks) ? array_filter($marks, 'is_array') : [];
  }

  /** @return list<string> Códigos de inmueble escritos separados por comas, espacios o líneas. */
  public static function parseCodes(string $raw): array
  {
    preg_match_all('/[A-Za-z0-9-]+/', $raw, $matches);
    return array_values(array_unique(array_filter(array_map('trim', $matches[0]), static fn(string $code): bool => $code !== '' && strlen($code) <= 20)));
  }

  /**
   * Marca inmuebles cuya comisión ya se pagó (fuera del panel o antes): ya no se ofrecen para cobrar.
   * @param list<string> $codes @param array{id_empleado:string,nombre:string} $actor
   */
  public function markPaid(array $codes, string $note, array $actor): int
  {
    $codes = array_values(array_filter($codes, static fn(string $code): bool => $code !== ''));
    if ($codes === []) {
      throw new \DomainException('Escribe al menos un código de inmueble.');
    }
    $note = trim((string) preg_replace('/\s+/u', ' ', $note));
    if (mb_strlen($note) > 300) {
      throw new \DomainException('La nota no puede pasar de 300 caracteres.');
    }
    $marks = $this->marks();
    $added = 0;
    foreach ($codes as $code) {
      if (!isset($marks[$code])) {
        $added++;
      }
      $marks[$code] = ['fecha' => date('Y-m-d H:i:s'), 'por' => $actor['nombre'] !== '' ? $actor['nombre'] : $actor['id_empleado'], 'nota' => $note];
    }
    $this->settings->set(self::SETTINGS_KEY, $marks);
    return $added;
  }

  public function unmark(string $code): bool
  {
    $marks = $this->marks();
    if (!isset($marks[$code])) {
      return false;
    }
    unset($marks[$code]);
    $this->settings->set(self::SETTINGS_KEY, $marks);
    return true;
  }

  /**
   * Primeros arriendos entregados desde START con su estado:
   * por_cobrar (nadie lo ha cobrado), cobrados (tiene su reporte del panel) o ya_pagados (marcado o con reporte anterior).
   * @return list<array<string,mixed>>
   */
  public function contracts(string $employeeId = ''): array
  {
    $contracts = $this->db->table('jet_cct_contratos_arrendamiento');
    $properties = $this->db->table('jet_cct_inmuebles');
    $sql = "SELECT c.`_ID`, c.`id_inmueble`, c.`fecha`, c.`fecha_entrega`, c.`valor_canon`, c.`valor_administracion`, c.`arrendatario`, c.`direccion`, c.`id_ticket_cliente`,
                   i.`id_funcionario`, i.`funcionario`, i.`id_ticket` AS ticket_inmueble, i.`precio_arriendo`, i.`precio_admin`, i.`tipo_inmueble`, i.`barrio`
              FROM `{$contracts}` c
              LEFT JOIN `{$properties}` i ON i.`_ID` = (SELECT MAX(x.`_ID`) FROM `{$properties}` x WHERE x.`codigo` = c.`id_inmueble`)
             WHERE c.`estado` IN ('Entregado', 'Por recibir', 'Recibido')
               AND TRIM(COALESCE(c.`id_inmueble`, '')) <> ''
               AND (c.`fecha` >= ? OR c.`fecha_entrega` >= ? OR c.`_ID` IN (" . implode(',', self::EARLIER_CONTRACTS) . "))
               AND NOT EXISTS (SELECT 1 FROM `{$contracts}` p WHERE p.`id_inmueble` = c.`id_inmueble` AND p.`_ID` < c.`_ID` AND COALESCE(p.`estado`, '') <> 'Desistido')";
    $start = (int) strtotime(self::START . ' 00:00:00');
    $args = [$start, $start];
    if ($employeeId !== '') {
      $sql .= " AND TRIM(COALESCE(i.`id_funcionario`, '')) = ?";
      $args[] = $employeeId;
    }
    $rows = $this->db->getResults($sql . ' ORDER BY c.`_ID` DESC', $args);
    if ($rows === []) {
      return [];
    }
    $reports = $this->reportsFor(array_values(array_unique(array_map(static fn(array $row): string => trim((string) $row['id_inmueble']), $rows))));
    $marks = $this->marks();
    $items = [];
    foreach ($rows as $row) {
      $code = trim((string) $row['id_inmueble']);
      $canon = self::amount($row['valor_canon'] ?? '');
      $admin = self::amount($row['valor_administracion'] ?? '');
      if ($canon === 0) {
        // Contrato sin canon escrito: el precio publicado del inmueble.
        $canon = self::amount($row['precio_arriendo'] ?? '');
        $admin = self::amount($row['precio_admin'] ?? '');
      }
      // Fecha de entrega; si no está escrita, la del contrato.
      $delivered = (int) $row['fecha_entrega'] > 0 ? (int) $row['fecha_entrega'] : (int) $row['fecha'];
      if ($delivered < $start && !in_array((int) $row['_ID'], self::EARLIER_CONTRACTS, true)) {
        continue;
      }
      $item = [
        'contrato' => (int) $row['_ID'],
        'id_inmueble' => $code,
        'inmueble' => trim(implode(' · ', array_filter([trim((string) ($row['tipo_inmueble'] ?? '')), trim((string) ($row['barrio'] ?? ''))]))),
        'entregado' => date('Y-m-d', $delivered),
        'id_empleado' => trim((string) ($row['id_funcionario'] ?? '')),
        'funcionario' => trim((string) ($row['funcionario'] ?? '')),
        'id_ticket' => self::ticket($row),
        'canon' => $canon,
        'administracion' => $admin,
        'base' => $canon + $admin,
        'valor' => self::commission($canon + $admin),
        'estado' => 'por_cobrar',
        'reporte' => 0,
        'motivo' => '',
      ];
      $own = null;
      $legacy = null;
      foreach ($reports[$code] ?? [] as $report) {
        if ((int) $report['id_contrato'] === $item['contrato'] && str_starts_with((string) $report['observacion'], self::OBSERVATION)) {
          $own = $report;
        } elseif ($legacy === null) {
          $legacy = $report;
        }
      }
      if ($own !== null) {
        $item['estado'] = 'cobrados';
        $item['reporte'] = (int) $own['_ID'];
        $item['motivo'] = CommercialReportsService::isYes($own['fue_pagado']) ? 'Pagado' : (CommercialReportsService::isYes($own['exportado']) ? 'En cuenta de cobro' : 'Sin exportar');
      } elseif (isset($marks[$code])) {
        $item['estado'] = 'ya_pagados';
        $item['motivo'] = 'Marcado por ' . $marks[$code]['por'] . ($marks[$code]['nota'] !== '' ? ': ' . $marks[$code]['nota'] : '');
      } elseif ($legacy !== null) {
        $item['estado'] = 'ya_pagados';
        $item['reporte'] = (int) $legacy['_ID'];
        $item['motivo'] = 'Ya tiene el reporte #' . (int) $legacy['_ID'] . ' (' . trim((string) $legacy['tipo_reporte']) . ')';
      } elseif ($item['id_empleado'] === '' || $item['valor'] <= 0) {
        $item['motivo'] = $item['id_empleado'] === '' ? 'El inmueble no tiene captador asignado.' : 'El contrato no tiene canon.';
      }
      $items[] = $item;
    }
    return $items;
  }

  /** La tarea de captación del inmueble o, si no la tiene, la del cliente que lo arrendó. @param array<string,mixed> $row */
  private static function ticket(array $row): string
  {
    foreach (['ticket_inmueble', 'id_ticket_cliente'] as $key) {
      $value = trim((string) ($row[$key] ?? ''));
      if ($value !== '' && ctype_digit($value) && (int) $value > 0) {
        return $value;
      }
    }
    return '';
  }

  /**
   * Reportes que ya pagaron el arriendo de esos inmuebles: los del panel y los que se hacían a mano
   * (tipo Entregado, o Captacion que dice arrendado/entregado, como "Captación por inmueble arrendado" o "INMUEBLE ENTREGADO").
   * @param list<string> $codes @return array<string,list<array<string,mixed>>>
   */
  private function reportsFor(array $codes): array
  {
    $out = [];
    foreach (array_chunk($codes, 300) as $chunk) {
      $marks = implode(',', array_fill(0, count($chunk), '?'));
      $rows = $this->db->getResults('SELECT `_ID`, `id_inmueble`, `id_contrato`, `tipo_reporte`, `observacion`, `exportado`, `fue_pagado` FROM `' . $this->db->table('jet_cct_reportes_comerciales') . "`
         WHERE TRIM(`id_inmueble`) IN ({$marks})
           AND (`tipo_reporte` = 'Entregado' OR (`tipo_reporte` = 'Captacion' AND (LOWER(`observacion`) LIKE '%arrendad%' OR LOWER(`observacion`) LIKE '%entregad%')))
         ORDER BY `_ID` DESC", $chunk);
      foreach ($rows as $row) {
        $out[trim((string) $row['id_inmueble'])][] = $row;
      }
    }
    return $out;
  }

  /** @return array{items:list<array<string,mixed>>,counts:array<string,int>,summary:array{count:int,total:int}} */
  public function listing(string $state, string $employeeId = '', array $filters = []): array
  {
    $state = in_array($state, self::STATES, true) ? $state : 'por_cobrar';
    $counts = array_fill_keys(self::STATES, 0);
    $items = [];
    $code = trim((string) ($filters['inmueble'] ?? ''));
    $employee = trim((string) ($filters['funcionario'] ?? ''));
    foreach ($this->contracts($employeeId) as $item) {
      $counts[$item['estado']]++;
      if ($item['estado'] === $state && ($code === '' || str_contains($item['id_inmueble'], $code)) && ($employee === '' || $employee === $item['id_empleado'])) {
        $items[] = $item;
      }
    }
    return ['items' => $items, 'counts' => $counts, 'summary' => CommercialReportsService::summarize($items)];
  }

  /**
   * El captador cobra la comisión de un contrato: se crea su reporte comercial sin exportar, con el valor del sistema.
   * @return array{id:int,valor:int,id_inmueble:string}
   */
  public function charge(string $employeeId, int $contractId, string $employeeName): array
  {
    if ($employeeId === '') {
      throw new \DomainException('Tu usuario no tiene un id de empleado asociado.');
    }
    // Un cobro a la vez: dos clics seguidos no deben crear dos reportes del mismo contrato.
    $locked = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($locked && (int) $this->db->getVar('SELECT GET_LOCK(?, 10)', ['scm_comision_arriendo']) !== 1) {
      throw new \DomainException('Hay otro cobro en curso. Intenta de nuevo en unos segundos.');
    }
    try {
      return $this->chargeUnlocked($employeeId, $contractId, $employeeName);
    } finally {
      if ($locked) {
        $this->db->getVar('SELECT RELEASE_LOCK(?)', ['scm_comision_arriendo']);
      }
    }
  }

  /** @return array{id:int,valor:int,id_inmueble:string} */
  private function chargeUnlocked(string $employeeId, int $contractId, string $employeeName): array
  {
    $item = null;
    foreach ($this->contracts($employeeId) as $candidate) {
      if ($candidate['contrato'] === $contractId) {
        $item = $candidate;
        break;
      }
    }
    if ($item === null) {
      throw new \DomainException('Este arriendo no está en tu lista para cobrar. Recarga la página.');
    }
    if ($item['estado'] !== 'por_cobrar') {
      throw new \DomainException('La comisión de este inmueble ya se cobró o está marcada como pagada.');
    }
    if ($item['valor'] <= 0) {
      throw new \DomainException('El contrato no tiene canon para calcular la comisión. Avísale a gerencia.');
    }
    $now = date('Y-m-d H:i:s');
    $observation = self::OBSERVATION . ' · Contrato #' . $item['contrato'] . ' · ' . self::PERCENT . ' % de $' . number_format($item['base'], 0, ',', '.')
      . ' (canon $' . number_format($item['canon'], 0, ',', '.') . ($item['administracion'] > 0 ? ' + administración $' . number_format($item['administracion'], 0, ',', '.') : '') . ')';
    $this->db->insert($this->db->table('jet_cct_reportes_comerciales'), [
      'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $now, 'cct_modified' => $now,
      'id_inmueble' => $item['id_inmueble'], 'fecha' => time(), 'tipo_reporte' => self::REPORT_TYPE, 'observacion' => $observation,
      'valor' => $item['valor'], 'funcionario' => $employeeName !== '' ? $employeeName : $item['funcionario'], 'id_empleado' => $employeeId,
      'id_ticket' => $item['id_ticket'], 'id_contrato' => (string) $item['contrato'], 'fue_pagado' => 'No', 'exportado' => 'No', 'fecha_realizado' => time(),
    ]);
    return ['id' => (int) $this->db->lastInsertId(), 'valor' => $item['valor'], 'id_inmueble' => $item['id_inmueble']];
  }
}
