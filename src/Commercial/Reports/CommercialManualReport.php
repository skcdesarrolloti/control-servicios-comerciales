<?php

declare(strict_types=1);

namespace SCM\Commercial\Reports;

use SCM\Commercial\Calendar\CalendarCommercialReport;
use SCM\Commercial\Calendar\CalendarTransportZones;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Reporte comercial creado a mano desde Consolidado de reportes (permiso `reportes_crear_manual`): para lo que no pasó por
 * el calendario (un evento que no se agendó, un transporte olvidado). Queda en Sin exportar del funcionario, igual que los
 * del calendario, con la marca de quién lo creó. Las mismas reglas del cierre de evento: decir qué se hizo y, en visitas,
 * el inmueble.
 */
final class CommercialManualReport
{
  public const DEFAULT_TYPES = CalendarCommercialReport::TYPES;
  public const MAX_VALUE = 1000000;

  private Database $db;

  public function __construct(Database $db)
  {
    $this->db = $db;
  }

  /**
   * Lo que necesita el popup: funcionarios activos, tipos de reporte, el transporte normal y las zonas lejanas.
   * @return array{employees:list<array{id:string,nombre:string}>,types:list<string>,base:int,zonas:list<array{id:string,nombre:string,valor:int}>,today:string}
   */
  public function options(?Settings $settings): array
  {
    return [
      'employees' => $this->employees(),
      'types' => $this->types(),
      'base' => $this->transportValue(),
      'zonas' => array_map(static fn(array $zone): array => ['id' => $zone['id'], 'nombre' => $zone['nombre'], 'valor' => $zone['valor']], CalendarTransportZones::all($settings)),
      'today' => date('Y-m-d'),
    ];
  }

  /**
   * @param array<string,mixed> $input
   * @return array{id:int,valor:int,funcionario:string}
   */
  public function create(array $input, string $creatorId, string $creatorName): array
  {
    $creatorId = trim($creatorId);
    if ($creatorId === '') {
      throw new \DomainException('No se pudo identificar quién crea el reporte.');
    }
    $employeeId = trim((string) ($input['id_empleado'] ?? ''));
    $employee = null;
    foreach ($this->employees() as $row) {
      if ($row['id'] === $employeeId) {
        $employee = $row;
      }
    }
    if ($employee === null) {
      throw new \DomainException('Elige el funcionario del reporte.');
    }
    $type = trim((string) ($input['tipo_reporte'] ?? ''));
    if (!in_array($type, $this->types(), true)) {
      throw new \DomainException('Elige un tipo de reporte de la lista.');
    }
    $day = trim((string) ($input['fecha'] ?? ''));
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
    if ($date === false || $date->format('Y-m-d') !== $day) {
      throw new \DomainException('Indica la fecha de la actividad.');
    }
    if ($day > date('Y-m-d')) {
      throw new \DomainException('La fecha de la actividad no puede ser futura.');
    }
    $value = CommercialReportsService::money($input['valor'] ?? '');
    if ($value < 1 || $value > self::MAX_VALUE) {
      throw new \DomainException('El valor debe estar entre $1 y $' . number_format(self::MAX_VALUE, 0, ',', '.') . '.');
    }
    $observation = preg_replace('/\s+/u', ' ', trim((string) ($input['observacion'] ?? ''))) ?? '';
    if (!CalendarCommercialReport::describesActivity($observation)) {
      throw new \DomainException('Cuenta qué se hizo en la actividad (al menos ' . CalendarCommercialReport::MIN_RESULT . ' caracteres, no solo "Realizado").');
    }
    if (mb_strlen($observation) > 1000) {
      throw new \DomainException('Lo que se hizo admite hasta 1.000 caracteres.');
    }
    $property = preg_replace('/[^\d]/', '', (string) ($input['id_inmueble'] ?? '')) ?? '';
    if ($property === '' && in_array($type, CalendarCommercialReport::PROPERTY_TYPES, true)) {
      throw new \DomainException('En un reporte de ' . mb_strtolower($type, 'UTF-8') . ' indica el código del inmueble.');
    }
    if ($property !== '' && !$this->propertyExists((int) $property)) {
      throw new \DomainException('No se encontró el inmueble ' . $property . '.');
    }
    $ticket = preg_replace('/[^\d]/', '', (string) ($input['id_ticket'] ?? '')) ?? '';
    if ($ticket !== '' && !$this->ticketExists((int) $ticket)) {
      throw new \DomainException('No se encontró la tarea #' . $ticket . '.');
    }

    $now = date('Y-m-d H:i:s');
    // Mediodía del día elegido: la fecha del reporte es la de la actividad, no la de hoy.
    $ts = $date->setTime(12, 0)->getTimestamp();
    $creator = trim($creatorName) !== '' ? trim($creatorName) : $creatorId;
    $this->db->insert($this->db->table('jet_cct_reportes_comerciales'), [
      'cct_status' => 'publish', 'cct_author_id' => $creatorId, 'cct_created' => $now, 'cct_modified' => $now,
      'id_inmueble' => $property, 'fecha' => $ts, 'tipo_reporte' => $type, 'observacion' => $observation . ' · Reporte manual de ' . $creator,
      'valor' => $value, 'funcionario' => $employee['nombre'], 'id_empleado' => $employee['id'], 'id_ticket' => $ticket,
      'fue_pagado' => 'No', 'exportado' => 'No', 'fecha_realizado' => $ts,
    ]);
    $id = (int) $this->db->lastInsertId();
    if ($property !== '') {
      // Como al cerrar un evento: la actividad queda en el historial del inmueble.
      try {
        $this->db->insert($this->db->table('jet_cct_historial_del_inmueble'), [
          'cct_status' => 'publish', 'cct_author_id' => $creatorId, 'cct_created' => $now, 'cct_modified' => $now, 'inmuebles_cotizados' => '',
          'id_empleado' => $employee['id'], 'id_inmueble' => $property, 'fecha' => $ts, 'tipo_reporte' => $type, 'observacion' => $observation,
          'funcionario' => $employee['nombre'], 'id_ticket' => $ticket, 'id_inmueble_data' => '',
        ]);
      } catch (\Throwable $error) {
        error_log('[commercial-reports:manual-historial] ' . $error->getMessage());
      }
    }
    return ['id' => $id, 'valor' => $value, 'funcionario' => $employee['nombre']];
  }

  /** Funcionarios activos con su `id_empleado` real, por nombre. @return list<array{id:string,nombre:string}> */
  private function employees(): array
  {
    $table = $this->db->table('jet_cct_funcionarios');
    try {
      $rows = $this->db->getResults('SELECT `id_empleado`, `nombre` FROM `' . $table . "` WHERE `activo` = 'Si'");
    } catch (\Throwable) {
      $rows = $this->db->getResults('SELECT `id_empleado`, `nombre` FROM `' . $table . '`');
    }
    $out = [];
    foreach ($rows as $row) {
      $id = trim((string) ($row['id_empleado'] ?? ''));
      $name = trim((string) ($row['nombre'] ?? ''));
      if ($id !== '' && $name !== '') {
        $out[$id] = ['id' => $id, 'nombre' => $name];
      }
    }
    usort($out, static fn(array $a, array $b): int => strcasecmp($a['nombre'], $b['nombre']));
    return $out;
  }

  /** Visita y Otras actividades, más los tipos que ya usan los reportes (Captacion…). @return list<string> */
  private function types(): array
  {
    $types = self::DEFAULT_TYPES;
    try {
      foreach ($this->db->getResults('SELECT DISTINCT TRIM(`tipo_reporte`) AS tipo FROM `' . $this->db->table('jet_cct_reportes_comerciales') . "` WHERE TRIM(COALESCE(`tipo_reporte`, '')) <> '' LIMIT 30") as $row) {
        $types[] = (string) $row['tipo'];
      }
    } catch (\Throwable) {
    }
    return array_values(array_unique($types));
  }

  private function transportValue(): int
  {
    try {
      return max(0, (int) $this->db->getVar('SELECT `valor` FROM `' . $this->db->table('jet_cct_confi_sistema') . "` WHERE `funcion` = 'valor_transporte' ORDER BY `_ID` DESC LIMIT 1"));
    } catch (\Throwable) {
      return 0;
    }
  }

  private function propertyExists(int $id): bool
  {
    return $id > 0 && $this->db->getVar('SELECT `ID` FROM `' . $this->db->table('posts') . "` WHERE `ID` = ? AND `post_type` = 'inmuebles' AND `post_status` <> 'trash' LIMIT 1", [$id]) !== null;
  }

  private function ticketExists(int $id): bool
  {
    return $id > 0 && $this->db->getVar('SELECT `_ID` FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$id]) !== null;
  }
}
