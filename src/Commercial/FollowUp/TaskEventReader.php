<?php

declare(strict_types=1);

namespace SCM\Commercial\FollowUp;

use SCM\Commercial\Calls\PublicTaskConversation;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\Reports\CommercialReasonsReport;
use SCM\Commercial\Studies\CommercialStudiesService;
use SCM\Core\Database;
use SCM\Support\SchemaInspector;

/**
 * Lee de las tablas del panel lo que ha pasado en cada tarea de arriendo o de venta (contactos, respuestas, cotizaciones, citas,
 * estudios, postergaciones) y lo entrega como eventos para FollowUpEngine. No escribe nada ni guarda copias: la gestión
 * vale por su registro original.
 *
 * Un contacto es lo que un funcionario le escribe al cliente desde la tarea o una gestión registrada (ContactLog). Las
 * notas internas, los mensajes automáticos y abrir la tarea no cuentan. Mismas reglas que reportes/backend
 * DemandaArriendo::tipoHistorial, para que las cifras de Reportes y las alertas coincidan.
 */
final class TaskEventReader
{
  private const CHUNK = 400;
  /** Lo que se escribe en el primer minuto es la bienvenida automática de la tarea, no un contacto. */
  private const WELCOME_SECONDS = 60;
  /** Columnas del historial que apuntan a otro registro: esa actividad se lee de su propia tabla. */
  private const LINKED = ['id_cotizacion_comercial', 'id_estudio_aseguradora', 'id_evento', 'id_hoja_cierre'];

  private SchemaInspector $schema;

  public function __construct(private Database $db, ?SchemaInspector $schema = null)
  {
    $this->schema = $schema ?? new SchemaInspector($db);
  }

  /**
   * Tareas de arriendo y de venta (compradores) creadas desde $since que siguen abiertas o postergadas. Captación, recaptación
   * y avalúo no entran.
   * @return array<int,array<string,mixed>> por número de tarea
   */
  public function openTasks(int $since = 0): array
  {
    $closed = CommercialStatusCatalog::CLOSED;
    $rows = $this->db->getResults(
      'SELECT `_ID`, `fecha`, `tema_ayuda`, `estado`, `estado_comercial`, `id_empleado`, `nombre_empleado`, `correo_empleado`, `celular_empleado`, `solicitante`, `asunto`'
      . ' FROM `' . $this->db->table('jet_cct_tickets') . "` WHERE `fecha` >= ? AND (LOWER(COALESCE(`tema_ayuda`, '')) LIKE '%arriendo%' OR LOWER(COALESCE(`tema_ayuda`, '')) LIKE '%venta%') AND COALESCE(`estado_comercial`, '') NOT IN ("
      . implode(',', array_fill(0, count($closed), '?')) . ') ORDER BY `_ID` ASC',
      array_merge([$since], $closed)
    );
    $out = [];
    foreach ($rows as $row) {
      if (in_array(CommercialReasonsReport::group((string) $row['tema_ayuda']), ['arriendo', 'arriendo_venta', 'venta'], true)
        && !CommercialStatusCatalog::isClosed((string) $row['estado_comercial'], (string) $row['estado'])) {
        $out[(int) $row['_ID']] = $row;
      }
    }
    return $out;
  }

  /**
   * Lo que necesita el motor de una fila de tarea.
   * @param array<string,mixed> $row
   * @return array{creada:int,empleado:string,cerrada:bool,postergada:bool,linea:string}
   */
  public static function state(array $row): array
  {
    $commercial = (string) ($row['estado_comercial'] ?? '');
    $general = (string) ($row['estado'] ?? '');
    $employee = trim((string) ($row['id_empleado'] ?? ''));
    return [
      'creada' => (int) ($row['fecha'] ?? 0),
      'empleado' => $employee === '0' ? '' : $employee,
      'cerrada' => CommercialStatusCatalog::isClosed($commercial, $general),
      'postergada' => CommercialStatusCatalog::isPostponed($commercial, $general),
      'linea' => FollowUpPolicy::lineOf((string) ($row['tema_ayuda'] ?? '')),
    ];
  }

  /**
   * @param array<int,array<string,mixed>> $tasks
   * @return array<int,list<array<string,mixed>>>
   */
  public function events(array $tasks): array
  {
    $out = array_fill_keys(array_keys($tasks), []);
    foreach (array_chunk(array_keys($tasks), self::CHUNK) as $ids) {
      foreach ([$this->history($ids, $tasks), $this->notes($ids), $this->quotes($ids), $this->appointments($ids), $this->studies($ids)] as $events) {
        foreach ($events as [$task, $event]) {
          if (isset($out[$task]) && $event['ts'] > 0) $out[$task][] = $event;
        }
      }
    }
    return $out;
  }

  /**
   * @param list<int> $ids
   * @param list<string> $columns
   * @return list<array<string,mixed>>
   */
  private function rows(string $table, array $columns, array $ids): array
  {
    $name = $this->db->table($table);
    if (!$this->schema->tableExists($name)) {
      return [];
    }
    return $this->db->getResults(
      'SELECT ' . implode(', ', $columns) . " FROM `{$name}` WHERE `id_ticket` IN (" . implode(',', array_fill(0, count($ids), '?')) . ')',
      array_map('strval', $ids)
    );
  }

  /**
   * @param list<int> $ids
   * @param array<int,array<string,mixed>> $tasks
   * @return list<array{0:int,1:array<string,mixed>}>
   */
  private function history(array $ids, array $tasks): array
  {
    $table = $this->db->table('jet_cct_historial_del_ticket');
    $linked = array_values(array_filter(self::LINKED, fn(string $column): bool => $this->schema->columnExists($table, $column)));
    $columns = array_merge(['`_ID`', '`id_ticket`', '`fecha`', '`nombre`', '`id_empleado`', 'SUBSTR(`respuesta`, 1, 400) AS `texto`'], array_map(static fn(string $column): string => "`{$column}`", $linked));
    $out = [];
    foreach ($this->rows('jet_cct_historial_del_ticket', $columns, $ids) as $row) {
      $task = (int) $row['id_ticket'];
      $at = (int) $row['fecha'];
      $id = 'h' . $row['_ID'];
      $text = (string) $row['texto'];
      $change = self::statusChange($text, $id, $at);
      if ($change !== null) {
        $out[] = [$task, $change];
        continue;
      }
      if (array_filter($linked, static fn(string $column): bool => !in_array(trim((string) $row[$column]), ['', '0'], true)) !== []) {
        continue;
      }
      $employee = strtolower(trim((string) $row['id_empleado']));
      if ($employee === PublicTaskConversation::CLIENT_MARK) {
        $out[] = [$task, ['tipo' => 'respuesta', 'ts' => $at, 'id' => $id]];
        continue;
      }
      $automatic = $employee === '' || $employee === '0' || mb_strtolower(trim((string) $row['nombre'])) === 'sistema'
        || $at - (int) ($tasks[$task]['fecha'] ?? 0) <= self::WELCOME_SECONDS
        || str_starts_with($text, 'Responsable comercial actualizado de "');
      if (!$automatic) {
        $out[] = [$task, ['tipo' => 'intento', 'ts' => $at, 'id' => $id]];
      }
    }
    return $out;
  }

  /**
   * @param list<int> $ids
   * @return list<array{0:int,1:array<string,mixed>}>
   */
  private function notes(array $ids): array
  {
    $out = [];
    foreach ($this->rows('jet_cct_notas_ticket', ['`_ID`', '`id_ticket`', '`fecha`', 'SUBSTR(`observacion`, 1, 400) AS `texto`'], $ids) as $row) {
      $text = html_entity_decode(strip_tags((string) $row['texto']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
      foreach (self::noteEvents($text, 'n' . $row['_ID'], (int) $row['fecha']) as $event) {
        $out[] = [(int) $row['id_ticket'], $event];
      }
    }
    return $out;
  }

  /**
   * De las notas internas solo cuentan los cambios de estado, las gestiones registradas y que el cliente volvió a escribir.
   * @return list<array<string,mixed>>
   */
  public static function noteEvents(string $text, string $id, int $at): array
  {
    $change = self::statusChange($text, $id, $at);
    if ($change !== null) {
      return [$change];
    }
    $contact = ContactLog::parse($text);
    if ($contact !== null) {
      $events = [['tipo' => $contact['sin_oferta'] ? 'sin_oferta' : 'intento', 'ts' => $at, 'id' => $id]];
      if ($contact['respondio']) $events[] = ['tipo' => 'respuesta', 'ts' => $at, 'id' => $id . 'r'];
      return $events;
    }
    return str_starts_with($text, 'El cliente volvió a contactarse por ') ? [['tipo' => 'respuesta', 'ts' => $at, 'id' => $id]] : [];
  }

  /**
   * Postergación o reactivación que dejó escrita el panel.
   * @return array{tipo:string,ts:int,id:string}|null
   */
  private static function statusChange(string $text, string $id, int $at): ?array
  {
    if (preg_match('/Estado comercial actualizado de "([^"]*)" a "([^"]*)"/u', $text, $match) === 1) {
      $from = CommercialStatusCatalog::isPostponed($match[1]);
      $to = CommercialStatusCatalog::isPostponed($match[2]);
      return $from === $to ? null : ['tipo' => $to ? 'postergacion' : 'reactivacion', 'ts' => $at, 'id' => $id];
    }
    return preg_match('/^La tarea volvió a "[^"]*" \(antes "/u', $text) === 1 ? ['tipo' => 'reactivacion', 'ts' => $at, 'id' => $id] : null;
  }

  /**
   * @param list<int> $ids
   * @return list<array{0:int,1:array<string,mixed>}>
   */
  private function quotes(array $ids): array
  {
    return array_map(
      static fn(array $row): array => [(int) $row['id_ticket'], ['tipo' => 'cotizacion', 'ts' => (int) $row['fecha'], 'id' => 'c' . $row['_ID']]],
      $this->rows('jet_cct_cotizacion_inmuebles', ['`_ID`', '`id_ticket`', '`fecha`'], $ids)
    );
  }

  /**
   * @param list<int> $ids
   * @return list<array{0:int,1:array<string,mixed>}>
   */
  private function appointments(array $ids): array
  {
    if (!$this->schema->tableExists('calendario_actividades')) {
      return [];
    }
    $zone = new \DateTimeZone('America/Bogota');
    $local = static fn(mixed $value): int => ($date = date_create_immutable((string) $value, $zone)) === false ? 0 : $date->getTimestamp();
    $out = [];
    // creado_en es TIMESTAMP: UNIX_TIMESTAMP da la hora real sin importar la zona del servidor. Las demás son hora local.
    $rows = $this->db->getResults(
      'SELECT `id`, `id_ticket`, `fecha_fin`, `estado`, UNIX_TIMESTAMP(`creado_en`) AS `creada` FROM `calendario_actividades` WHERE `id_ticket` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
      $ids
    );
    foreach ($rows as $row) {
      $state = trim((string) $row['estado']);
      if (str_starts_with(mb_strtolower($state), 'cancel')) {
        continue;
      }
      $task = (int) $row['id_ticket'];
      $end = $local($row['fecha_fin']);
      $out[] = [$task, ['tipo' => 'cita', 'ts' => (int) $row['creada'], 'id' => 'e' . $row['id'], 'hasta' => $end]];
      if ($state === 'Si') {
        $out[] = [$task, ['tipo' => 'visita', 'ts' => $end, 'id' => 'e' . $row['id'] . 'v']];
      }
    }
    return $out;
  }

  /**
   * @param list<int> $ids
   * @return list<array{0:int,1:array<string,mixed>}>
   */
  private function studies(array $ids): array
  {
    $out = [];
    foreach ($this->rows('jet_cct_estudios_aseguradoras', ['`_ID`', '`id_ticket`', '`fecha`', '`estado`', '`fecha_respuesta`'], $ids) as $row) {
      $task = (int) $row['id_ticket'];
      $out[] = [$task, ['tipo' => 'estudio', 'ts' => (int) $row['fecha'], 'id' => 's' . $row['_ID']]];
      $state = trim((string) $row['estado']);
      if ($state !== '' && $state !== CommercialStudiesService::WAITING) {
        // Sin fecha de respuesta (registros viejos) la decisión se toma con la del estudio.
        $out[] = [$task, ['tipo' => 'decision', 'ts' => max((int) $row['fecha'], (int) $row['fecha_respuesta']), 'id' => 's' . $row['_ID'] . 'd',
          'resultado' => in_array($state, [CommercialStudiesService::APPROVED, 'Entregado'], true) ? 'aprobado' : 'otro']];
      }
    }
    return $out;
  }
}
