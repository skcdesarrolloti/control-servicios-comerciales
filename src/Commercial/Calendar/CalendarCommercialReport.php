<?php

declare(strict_types=1);

namespace SCM\Commercial\Calendar;

use SCM\Commercial\CommercialTaskTools;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\ColombiaBusinessCalendar;
use SCM\Support\SchemaInspector;

/**
 * Reporte comercial que se llena al cerrar un evento. Lógica traída de calendario/backend/models/ReporteComercial.php:
 * quién lo llena sale de la fila compartida `calendario_reportes_comerciales_cargos`.
 */
final class CalendarCommercialReport
{
  public const CARGOS_SETTING = 'calendario_reportes_comerciales_cargos';
  private const TRANSPORT_SETTING = 'valor_transporte';
  private const VISIT_CATEGORIES = [3, 40];
  /** Tipos de reporte. Visita, Llaves y Aviso son sobre un inmueble: para cobrar transporte piden cuál. */
  public const TYPES = ['Visita', 'Llaves', 'Aviso', 'Otras actividades'];
  public const PROPERTY_TYPES = ['Visita', 'Llaves', 'Aviso'];

  private Database $db;
  private ?Settings $settings;

  public function __construct(Database $db, ?Settings $settings = null)
  {
    $this->db = $db;
    $this->settings = $settings;
  }

  /**
   * Qué exige cada categoría de cita desde una tarea (por nombre, como TASK_CATEGORY_PATTERNS de commercial-calendar-form.js):
   * - Cita con cliente: la visita se reporta sobre un inmueble cotizado, así que la tarea debe tener cotización.
   * - Captación: se cobra y reporta sobre el inmueble de la tarea, que debe estar al menos ingresado (o con código adelantado).
   * - Precaptación en campo: se cobra el transporte sin inmueble.
   */
  public static function taskKind(string $categoryName): string
  {
    $text = strtr(mb_strtolower(trim($categoryName), 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    foreach (['cita con cliente' => 'cita', 'precaptacion' => 'precaptacion', 'captacion' => 'captacion'] as $prefix => $kind) {
      if (strpos($text, $prefix) === 0) {
        return $kind;
      }
    }
    return '';
  }

  /** Motivo por el que no se puede agendar esta categoría en la tarea; null si se puede. */
  public function scheduleBlock(int $ticketId): ?string
  {
    // Arriendo y venta: nada se agenda desde la tarea hasta que tenga cotización (la cita se reporta sobre lo cotizado).
    // Captación y los demás temas se agendan sin requisitos: al finalizar se elige o se busca el inmueble.
    if ($ticketId > 0 && $this->needsQuote($ticketId)) {
      return 'La tarea no tiene cotización. Cotiza los inmuebles antes de agendar: en arriendo y venta la visita se reporta sobre lo cotizado.';
    }
    return null;
  }

  /** Tarea de un tema que se cotiza (arriendo, venta; no captación) y aún no tiene cotización. */
  public function needsQuote(int $ticketId): bool
  {
    if ($ticketId <= 0) {
      return false;
    }
    $task = $this->db->getRow('SELECT `tema_ayuda` FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ?', [$ticketId]);
    return $task !== null && CommercialTaskTools::allowsTask(CommercialTaskTools::QUOTE, $task) && $this->quoteMap($ticketId) === [];
  }

  /**
   * Cargos que llenan el reporte al cerrar (fila compartida con el panel inmobiliario). Se marcan en Permisos › Acciones.
   * @return array<int,string>
   */
  public static function cargoIds(Database $db): array
  {
    $raw = $db->getVar('SELECT `valor` FROM `' . $db->table('jet_cct_confi_sistema') . '` WHERE `funcion` = ? ORDER BY `_ID` DESC LIMIT 1', [self::CARGOS_SETTING]);
    $ids = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($ids) ? array_values(array_unique(array_filter(array_map(static fn($id): string => (string) (int) $id, $ids), static fn(string $id): bool => $id !== '0'))) : [];
  }

  /** Guarda los cargos en la fila compartida (la más reciente, o una nueva). @param array<int,string|int> $ids */
  public static function saveCargoIds(Database $db, array $ids, string $author): void
  {
    $table = $db->table('jet_cct_confi_sistema');
    $value = (string) json_encode(array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0))));
    $now = date('Y-m-d H:i:s');
    $id = (int) ($db->getVar("SELECT `_ID` FROM `{$table}` WHERE `funcion` = ? ORDER BY `_ID` DESC LIMIT 1", [self::CARGOS_SETTING]) ?? 0);
    if ($id > 0) {
      $db->update($table, ['valor' => $value, 'cct_modified' => $now, 'cct_author_id' => $author], ['_ID' => $id]);
      return;
    }
    $db->insert($table, ['funcion' => self::CARGOS_SETTING, 'valor' => $value, 'cct_status' => 'publish', 'cct_created' => $now, 'cct_modified' => $now, 'cct_author_id' => $author]);
  }

  /** Si el cargo del responsable y la categoría del evento obligan a llenar el reporte. */
  public function isRequired(int $eventId): bool
  {
    $event = $this->event($eventId);
    if ($event === null) {
      throw new \RuntimeException('Evento no encontrado.');
    }
    return $this->requires($event);
  }

  /** @return array<string,mixed> */
  public function prepare(int $eventId): array
  {
    $event = $this->event($eventId);
    if ($event === null) {
      throw new \RuntimeException('Evento no encontrado.');
    }
    if (!$this->requires($event)) {
      return ['habilitado' => false];
    }
    $transport = $this->transportValue();
    $ticketId = (int) ($event['id_ticket'] ?? 0);
    return [
      'habilitado' => true,
      'evento' => [
        'id' => (int) $event['id'],
        'titulo' => (string) $event['titulo'],
        'categoria' => (string) $event['categoria'],
        'id_categoria' => (int) $event['id_categoria'],
        'id_ticket' => $ticketId > 0 ? (string) $ticketId : '',
      ],
      'tipo_predeterminado' => self::defaultType($event),
      'tipos_permitidos' => self::TYPES,
      'tipos_con_inmueble' => self::PROPERTY_TYPES,
      'inmueble_obligatorio' => $this->propertyRequired($event),
      'valor_transporte' => $transport,
      'valor_maximo' => $transport * 2,
      // Zonas lejanas (moto, zona industrial): valor por trayecto de Configuración › Transporte por zona.
      'zonas' => array_map(static fn(array $zone): array => ['id' => $zone['id'], 'nombre' => $zone['nombre'], 'valor' => $zone['valor']], CalendarTransportZones::all($this->settings)),
      'inmuebles' => $this->withTasks($this->withZones($this->taskProperties($ticketId))),
      // Los inmuebles elegidos al agendar la cita (se muestran 1 a 3 en una visita) vienen marcados al finalizar.
      'inmuebles_elegidos' => self::scheduledProperties($event),
      'max_inmuebles' => self::MAX_PROPERTIES,
      // Cita y captación de una tarea solo se reportan sobre sus inmuebles: sin buscador.
      'solo_tarea' => $this->taskOnlyIds($event) !== null,
      // Captación: el inmueble suele no estar ingresado aún; sin él se cobra con la dirección visitada.
      'captacion' => $this->isCaptacion($event),
    ];
  }

  /**
   * Tipo que el formulario trae elegido: Visita en las categorías de visita; Llaves o Aviso si la categoría habla solo de
   * eso; si no (o habla de los dos), Otras actividades y la persona elige.
   * @param array<string,mixed> $event
   */
  private static function defaultType(array $event): string
  {
    $name = (string) ($event['categoria'] ?? '');
    if (in_array((int) $event['id_categoria'], self::VISIT_CATEGORIES, true) && self::taskKind($name) !== 'precaptacion') {
      return 'Visita';
    }
    $text = mb_strtolower($name, 'UTF-8');
    $keys = str_contains($text, 'llave');
    $sign = str_contains($text, 'aviso');
    return $keys && !$sign ? 'Llaves' : ($sign && !$keys ? 'Aviso' : 'Otras actividades');
  }

  /** Inmuebles de una tarea (cotizados o ingresados) con su zona lejana; la API valida antes que la tarea se pueda elegir. @return array<int,array<string,string>> */
  public function propertiesOfTask(int $ticketId): array
  {
    return $this->withTasks($this->withZones($this->taskProperties($ticketId)));
  }

  /** @return array<int,array<string,string>> */
  public function searchProperties(int $eventId, string $term): array
  {
    $event = $this->event($eventId);
    if ($event === null) {
      throw new \RuntimeException('Evento no encontrado.');
    }
    if (!$this->requires($event)) {
      throw new \RuntimeException('El reporte comercial no está habilitado para este evento.');
    }
    if ($this->taskOnlyIds($event) !== null) {
      throw new \RuntimeException('Esta actividad solo se reporta sobre los inmuebles de la tarea.');
    }
    $term = trim($term);
    if (mb_strlen($term) < 2) {
      throw new \InvalidArgumentException('Escribe al menos 2 caracteres para buscar.');
    }
    $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
    $where = "(CAST(p.`ID` AS CHAR) LIKE ? ESCAPE '!' OR COALESCE(i.`codigo`, '') LIKE ? ESCAPE '!' OR p.`post_title` LIKE ? ESCAPE '!' OR COALESCE(i.`direccion`, '') LIKE ? ESCAPE '!' OR COALESCE(onm.`meta_value`, '') LIKE ? ESCAPE '!')";
    $rows = $this->properties($where, [$like, $like, $like, $like, $like], 'CASE WHEN CAST(p.`ID` AS CHAR) = ? OR i.`codigo` = ? THEN 0 ELSE 1 END, p.`post_title` ASC', [$term, $term], 20);
    $quotes = $this->quoteMap((int) ($event['id_ticket'] ?? 0));
    return $this->withTasks($this->withZones(array_map(static fn(array $row): array => self::normalizeProperty($row, $quotes[(string) $row['id']] ?? ''), $rows)));
  }

  /** Inmuebles que se pueden reportar de una sola visita. */
  public const MAX_PROPERTIES = 5;

  /**
   * Inmuebles elegidos al agendar la cita desde la tarea (meta del evento).
   * @param array<string,mixed> $event @return list<string>
   */
  private static function scheduledProperties(array $event): array
  {
    $meta = json_decode((string) ($event['meta_json'] ?? ''), true);
    $ids = is_array($meta) && is_array($meta['inmuebles'] ?? null) ? $meta['inmuebles'] : [];
    return array_values(array_unique(array_filter(array_map(static fn($id): string => preg_replace('/[^\d]/', '', (string) $id) ?? '', $ids), static fn(string $id): bool => $id !== '' && (int) $id > 0)));
  }

  /**
   * La tarea de cada inmueble (la captación que lo ingresó: `jet_cct_inmuebles.id_ticket` o el meta `id-ticket` del post),
   * para vincular el evento sin tarea al elegir el inmueble.
   * @param array<int,array<string,string>> $rows @return array<int,array<string,string>>
   */
  private function withTasks(array $rows): array
  {
    $map = $this->propertyTaskMap(array_map(static fn(array $row): string => (string) $row['id'], $rows));
    return array_map(static fn(array $row): array => $row + ['tarea' => $map[(string) $row['id']] ?? ''], $rows);
  }

  /**
   * Tarea comercial (con estado comercial) de cada inmueble, por su `_ID`.
   * @param list<string> $codes @return array<string,string> inmueble => _ID de la tarea
   */
  private function propertyTaskMap(array $codes): array
  {
    $codes = array_values(array_unique(array_filter($codes, static fn(string $code): bool => ctype_digit($code) && (int) $code > 0)));
    if ($codes === []) {
      return [];
    }
    $in = implode(',', array_fill(0, count($codes), '?'));
    $found = [];
    $queries = [
      'SELECT `codigo` AS code, `id_ticket` AS task FROM `' . $this->db->table('jet_cct_inmuebles') . "` WHERE `codigo` IN ({$in}) AND TRIM(COALESCE(`id_ticket`, '')) <> ''",
      'SELECT `post_id` AS code, `meta_value` AS task FROM `' . $this->db->table('postmeta') . "` WHERE `meta_key` = 'id-ticket' AND `post_id` IN ({$in}) AND TRIM(COALESCE(`meta_value`, '')) <> ''",
    ];
    foreach ($queries as $sql) {
      try {
        foreach ($this->db->getResults($sql, $codes) as $row) {
          $task = preg_replace('/[^\d]/', '', (string) ($row['task'] ?? '')) ?? '';
          if ($task !== '' && (int) $task > 0 && !isset($found[(string) $row['code']])) {
            $found[(string) $row['code']] = $task;
          }
        }
      } catch (\Throwable $error) {
        error_log('[commercial-report:tarea-inmueble] ' . $error->getMessage());
      }
    }
    if ($found === []) {
      return [];
    }
    // El valor guardado puede ser el número de la tarea o su _ID: se resuelve a una tarea comercial que exista.
    $values = array_values(array_unique($found));
    $marks = implode(',', array_fill(0, count($values), '?'));
    $tasks = [];
    try {
      foreach ($this->db->getResults('SELECT `_ID`, `id_ticket` FROM `' . $this->db->table('jet_cct_tickets') . "` WHERE (CAST(`_ID` AS CHAR) IN ({$marks}) OR CAST(`id_ticket` AS CHAR) IN ({$marks})) AND TRIM(COALESCE(`estado_comercial`, '')) <> ''", array_merge($values, $values)) as $row) {
        $tasks[(string) $row['_ID']] = (string) $row['_ID'];
        $number = trim((string) ($row['id_ticket'] ?? ''));
        if ($number !== '' && !isset($tasks[$number])) {
          $tasks[$number] = (string) $row['_ID'];
        }
      }
    } catch (\Throwable $error) {
      error_log('[commercial-report:tarea-inmueble] ' . $error->getMessage());
      return [];
    }
    $map = [];
    foreach ($found as $code => $task) {
      if (isset($tasks[$task])) {
        $map[(string) $code] = $tasks[$task];
      }
    }
    return $map;
  }

  /**
   * Cada inmueble con la zona lejana de su barrio (o vacío): el formulario la elige sola y el servidor la exige.
   * @param array<int,array<string,string>> $rows @return array<int,array<string,string>>
   */
  private function withZones(array $rows): array
  {
    $zones = CalendarTransportZones::all($this->settings);
    if ($zones === [] || $rows === []) {
      return array_map(static fn(array $row): array => $row + ['zona' => ''], $rows);
    }
    $barrios = CalendarTransportZones::barrioOptions($this->db);
    return array_map(static fn(array $row): array => $row + ['zona' => CalendarTransportZones::zoneFor($zones, $barrios, $row['barrio'] ?? '', $row['ciudad'] ?? '')], $rows);
  }

  /**
   * Guarda el reporte y cierra el evento en una sola transacción.
   * @param array<string,mixed> $report
   * @return array{creado:bool,evento:array<string,mixed>,reporte:array<string,mixed>,inmueble:array<string,string>|null}
   */
  /** Caracteres mínimos del resultado de todo reporte, se cobre o no transporte (sin contar "Realizado"). */
  public const MIN_RESULT = 15;

  /** El resultado cuenta qué se hizo: quitando "Realizado" y la puntuación, quedan al menos MIN_RESULT caracteres. */
  public static function describesActivity(string $observation): bool
  {
    $rest = preg_replace('/(?<!\pL)realizad[oa]s?(?!\pL)/iu', '', $observation) ?? $observation;
    $rest = trim(preg_replace('/[\s\p{P}]+/u', ' ', $rest) ?? $rest);
    return mb_strlen($rest) >= self::MIN_RESULT;
  }

  public function finish(int $eventId, string $observation, array $report): array
  {
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $event = $this->event($eventId);
      if ($event === null) {
        throw new \RuntimeException('Evento no encontrado.');
      }
      if (!$this->requires($event)) {
        throw new \RuntimeException('El reporte comercial no está habilitado para este evento.');
      }
      $existing = $this->reportFor($eventId);
      if ($existing !== null) {
        if ($event['estado'] !== 'Si') {
          throw new \RuntimeException('El evento ya tiene un reporte comercial y requiere revisión.');
        }
        $pdo->commit();
        return ['creado' => false, 'evento' => $event, 'reporte' => $existing, 'inmueble' => null];
      }
      if ($event['estado'] === 'Si') {
        throw new \RuntimeException('El evento ya fue finalizado.');
      }
      $observation = trim($observation);
      if ($observation === '') {
        throw new \InvalidArgumentException('La observación es requerida.');
      }
      $type = trim((string) ($report['tipo_reporte'] ?? ''));
      if (!in_array($type, self::TYPES, true)) {
        throw new \InvalidArgumentException('El tipo de reporte no es válido.');
      }
      $choice = (string) ($report['transporte'] ?? '');
      // Evento sin tarea: la tarea elegida al finalizar (la API ya validó que es del funcionario) queda en el reporte y en el evento.
      $chosenTask = (int) ($event['id_ticket'] ?? 0) <= 0 ? (int) preg_replace('/[^\d]/', '', (string) ($report['id_ticket'] ?? '')) : 0;

      $propertyIds = self::requestedProperties($report);
      if (count($propertyIds) > self::MAX_PROPERTIES) {
        throw new \InvalidArgumentException('Una visita se reporta con hasta ' . self::MAX_PROPERTIES . ' inmuebles.');
      }
      $propertyId = $propertyIds[0] ?? '';
      $captureAddress = $propertyId === '' && $this->isCaptacion($event) ? trim((string) (preg_replace('/\s+/u', ' ', (string) ($report['direccion_captacion'] ?? '')) ?? '')) : '';
      // El inmueble se pide solo si se cobra transporte: no toda cita se cobra. En captación, si aún no está ingresado,
      // basta la dirección del inmueble visitado (queda en el reporte para quien paga).
      if ($choice !== 'no' && (in_array($type, self::PROPERTY_TYPES, true) || $this->propertyRequired($event)) && $propertyId === '') {
        if (!$this->isCaptacion($event)) {
          throw new \InvalidArgumentException('Debes seleccionar un inmueble.');
        }
        if (mb_strlen($captureAddress) < self::MIN_ADDRESS) {
          throw new \InvalidArgumentException('Selecciona el inmueble o, si aún no está ingresado, escribe la dirección del inmueble visitado.');
        }
      }
      if (mb_strlen($captureAddress) > 200) {
        throw new \InvalidArgumentException('La dirección del inmueble admite hasta 200 caracteres.');
      }
      $allowed = $this->taskOnlyIds($event);
      foreach ($allowed !== null ? $propertyIds : [] as $id) {
        if (!in_array($id, $allowed, true)) {
          throw new \InvalidArgumentException('El inmueble ' . $id . ' no está relacionado con la tarea: elige los cotizados o ingresados en ella.');
        }
      }
      // La tarea elegida no limita el inmueble (se pudo buscar otro), pero da la cotización y queda en el reporte.
      if ($chosenTask > 0) {
        $event['id_ticket'] = $chosenTask;
      }
      $properties = [];
      foreach ($propertyIds as $id) {
        $found = $this->properties('p.`ID` = ?', [(int) $id], 'p.`post_title` ASC', [], 1);
        if ($found === []) {
          throw new \InvalidArgumentException('El inmueble ' . $id . ' no existe.');
        }
        $properties[] = self::normalizeProperty($found[0], '');
      }
      $property = $properties[0] ?? null;
      // Evento sin tarea: si el inmueble es de una tarea (la captación que lo ingresó), el reporte y el evento quedan con ella.
      if ((int) ($event['id_ticket'] ?? 0) <= 0 && $chosenTask <= 0 && $property !== null) {
        $chosenTask = (int) ($this->propertyTaskMap([$property['id']])[$property['id']] ?? 0);
        if ($chosenTask > 0) {
          $event['id_ticket'] = $chosenTask;
        }
      }
      $quoteId = $property !== null ? $this->resolveQuote((int) ($event['id_ticket'] ?? 0), $propertyId, count($propertyIds) === 1 ? trim((string) ($report['id_cotizacion'] ?? '')) : '') : '';
      // Un inmueble de un barrio de zona lejana se cobra con esa zona, no con otra (en una visita a varios, la primera zona).
      $propertyZone = '';
      foreach ($this->withZones($properties) as $row) {
        if (($row['zona'] ?? '') !== '') {
          $propertyZone = $row['zona'];
          break;
        }
      }
      if ($choice === 'zona' && $propertyZone !== '' && trim((string) ($report['zona'] ?? '')) !== $propertyZone) {
        $zone = CalendarTransportZones::find($this->settings, $propertyZone);
        throw new \InvalidArgumentException('El barrio del inmueble está en la zona ' . ($zone['nombre'] ?? '') . ': cóbralo con esa zona.');
      }
      [$value, $zoneNote] = $this->transportCharge($report);
      if ($captureAddress !== '') {
        $zoneNote = ' · Inmueble por captar: ' . $captureAddress . $zoneNote;
      }
      if (count($propertyIds) > 1) {
        $zoneNote = ' · Inmuebles mostrados: #' . implode(', #', $propertyIds) . $zoneNote;
      }
      // Todo reporte cuenta qué se hizo, se cobre o no transporte: no basta "Realizado" (queda en el consolidado y el historial del inmueble).
      if (!self::describesActivity($observation)) {
        throw new \InvalidArgumentException('Cuenta qué se hizo en la actividad (al menos ' . self::MIN_RESULT . ' caracteres, no solo "Realizado").');
      }

      $now = (new \DateTimeImmutable('now', new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE)))->format('Y-m-d H:i:s');
      $ts = time();
      $ticketValue = (int) ($event['id_ticket'] ?? 0) > 0 ? (string) $event['id_ticket'] : '';
      $this->db->insert($this->db->table('jet_cct_reportes_comerciales'), [
        'cct_status' => 'publish', 'id_inmueble' => $property['id'] ?? '', 'fecha' => $ts, 'tipo_reporte' => $type, 'observacion' => $observation . $zoneNote, 'valor' => $value,
        'funcionario' => (string) $event['funcionario'], 'id_empleado' => (string) $event['id_empleado'], 'id_ticket' => $ticketValue, 'id_cotizacion' => $quoteId,
        'cct_author_id' => (string) $event['id_empleado'], 'cct_created' => $now, 'cct_modified' => $now, 'sucursal' => trim((string) ($event['id_sucursal'] ?? '')),
        'fecha_realizado' => $ts, 'fue_pagado' => 'No', 'id_contrato' => $property['id_contrato'] ?? '', 'exportado' => 'No', 'id_evento' => (string) $event['id'],
      ]);
      $reportId = (int) $this->db->lastInsertId();
      // Cada inmueble mostrado queda en su historial.
      foreach ($properties as $row) {
        $this->db->insert($this->db->table('jet_cct_historial_del_inmueble'), [
          'cct_status' => 'publish', 'cct_author_id' => (string) $event['id_empleado'], 'cct_created' => $now, 'cct_modified' => $now, 'inmuebles_cotizados' => '',
          'id_empleado' => (string) $event['id_empleado'], 'id_inmueble' => $row['id'], 'fecha' => $ts, 'tipo_reporte' => $type, 'observacion' => $observation,
          'funcionario' => (string) $event['funcionario'], 'id_ticket' => $ticketValue, 'id_inmueble_data' => '',
        ]);
      }
      $update = $pdo->prepare('UPDATE `' . CalendarStore::EVENTS . "` SET `estado` = 'Si', `observacion` = ?" . ($chosenTask > 0 ? ', `id_ticket` = ?' : '') . " WHERE `id` = ? AND `estado` = 'No'");
      $update->execute($chosenTask > 0 ? [$observation, $chosenTask, $eventId] : [$observation, $eventId]);
      if ($update->rowCount() !== 1) {
        throw new \RuntimeException('El evento cambió mientras se guardaba el reporte.');
      }
      $pdo->commit();
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
    $event['estado'] = 'Si';
    $event['observacion'] = $observation;
    return [
      'creado' => true,
      'evento' => $event,
      'reporte' => ['_ID' => $reportId, 'tipo_reporte' => $type, 'valor' => $value, 'observacion' => $observation, 'id_inmueble' => $propertyId, 'inmuebles' => $propertyIds, 'id_cotizacion' => $quoteId, 'id_evento' => (string) $eventId],
      'inmueble' => $property,
    ];
  }

  /**
   * Lo que se cobra sale de `valor_transporte` (la misma fila del panel inmobiliario) o, en una zona lejana, del valor por
   * trayecto de la zona; el navegador solo elige la opción. La zona queda escrita en la observación del reporte para que
   * quien paga vea de dónde sale el valor.
   * @param array<string,mixed> $report
   * @return array{0:int,1:string} Valor y nota para la observación del reporte.
   */
  private function transportCharge(array $report): array
  {
    $choice = (string) ($report['transporte'] ?? '');
    if ($choice === 'no') {
      return [0, ''];
    }
    if ($choice === 'zona') {
      $zone = CalendarTransportZones::find($this->settings, trim((string) ($report['zona'] ?? '')));
      if ($zone === null) {
        throw new \InvalidArgumentException('Elige la zona lejana: la que llegó ya no está en la configuración.');
      }
      $trip = (string) ($report['trayecto'] ?? '');
      if (!in_array($trip, ['ida', 'ida_vuelta'], true)) {
        throw new \InvalidArgumentException('Indica si en la zona lejana fue un trayecto o ida y vuelta.');
      }
      $value = $trip === 'ida' ? $zone['valor'] : $zone['valor'] * 2;
      return [$value, ' · Transporte zona lejana: ' . $zone['nombre'] . ' (' . ($trip === 'ida' ? 'un trayecto' : 'ida y vuelta') . ', $' . number_format($value, 0, ',', '.') . ')'];
    }
    if (!in_array($choice, ['ida', 'ida_vuelta'], true)) {
      throw new \InvalidArgumentException('Indica si deseas cobrar transporte.');
    }
    $base = $this->transportValue();
    if ($base <= 0) {
      throw new \InvalidArgumentException('El valor de transporte no está configurado.');
    }
    return [$choice === 'ida' ? $base : $base * 2, ''];
  }

  /** @return array<string,mixed>|null */
  private function event(int $eventId): ?array
  {
    return $this->db->getRow(
      'SELECT e.*, c.`nombre` AS categoria, f.`nombre` AS funcionario, f.`id_cargo`, f.`id_sucursal`
         FROM `' . CalendarStore::EVENTS . '` e
         JOIN `' . CalendarStore::CATEGORIES . '` c ON c.`id` = e.`id_categoria`
         JOIN `' . $this->db->table('jet_cct_funcionarios') . '` f ON f.`id_empleado` = e.`id_empleado`
        WHERE e.`id` = ?',
      [$eventId]
    );
  }

  /** Si el evento ya tiene reporte comercial (con lo que se cobró de transporte). */
  public function hasReport(int $eventId): bool
  {
    return $this->reportFor($eventId) !== null;
  }

  /** @return array<string,mixed>|null */
  private function reportFor(int $eventId): ?array
  {
    return $this->db->getRow(
      'SELECT `_ID`, `tipo_reporte`, `valor`, `observacion`, `id_inmueble`, `id_cotizacion`, `id_evento` FROM `' . $this->db->table('jet_cct_reportes_comerciales') . '` WHERE `id_evento` = ? ORDER BY `_ID` ASC LIMIT 1',
      [(string) $eventId]
    );
  }

  /** @param array<string,mixed> $event */
  private function requires(array $event): bool
  {
    return $this->cargoEnabled((int) ($event['id_cargo'] ?? 0)) && $this->categoryMode($event) !== CalendarReportCategories::NO;
  }

  /** Lo que dice Configuración › Calendario (columna Cobra transporte) para la categoría del evento. @param array<string,mixed> $event */
  private function categoryMode(array $event): string
  {
    return CalendarReportCategories::mode($this->settings, (int) $event['id_categoria'], (string) ($event['categoria'] ?? ''));
  }

  /**
   * Inmuebles del reporte: `id_inmuebles` (varios, de una visita) y `id_inmueble`, sin repetir y en orden.
   * @param array<string,mixed> $report @return list<string>
   */
  private static function requestedProperties(array $report): array
  {
    $raw = $report['id_inmuebles'] ?? [];
    $values = is_array($raw) ? $raw : (preg_split('/[\s,;]+/', (string) $raw) ?: []);
    $values[] = $report['id_inmueble'] ?? '';
    $ids = [];
    foreach ($values as $value) {
      $value = trim((string) (is_scalar($value) ? $value : ''));
      if ($value === '') {
        continue;
      }
      if (!ctype_digit($value) || (int) $value <= 0) {
        throw new \InvalidArgumentException('El inmueble seleccionado no existe.');
      }
      $ids[$value] = $value;
    }
    return array_values($ids);
  }

  /** Caracteres mínimos de la dirección del inmueble por captar. */
  public const MIN_ADDRESS = 6;

  /**
   * Evento de captación (por la categoría o por el tema de su tarea): el inmueble puede no estar ingresado todavía.
   * @param array<string,mixed> $event
   */
  private function isCaptacion(array $event): bool
  {
    if (in_array(self::taskKind((string) ($event['categoria'] ?? '')), ['captacion', 'precaptacion'], true)) {
      return true;
    }
    $ticketId = (int) ($event['id_ticket'] ?? 0);
    if ($ticketId <= 0) {
      return false;
    }
    try {
      $theme = (string) ($this->db->getVar('SELECT `tema_ayuda` FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ?', [$ticketId]) ?? '');
    } catch (\Throwable) {
      return false;
    }
    return str_contains(strtr(mb_strtolower($theme, 'UTF-8'), ['á' => 'a', 'ó' => 'o']), 'captacion');
  }

  /** Precaptación en campo se cobra sin inmueble, aunque su categoría esté entre las que lo piden. @param array<string,mixed> $event */
  private function propertyRequired(array $event): bool
  {
    if (self::taskKind((string) ($event['categoria'] ?? '')) === 'precaptacion') {
      return false;
    }
    return $this->categoryMode($event) === CalendarReportCategories::WITH_PROPERTY;
  }

  private function cargoEnabled(int $cargo): bool
  {
    $raw = $this->systemValue(self::CARGOS_SETTING);
    $cargos = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($cargos) && $cargo > 0 && in_array($cargo, array_map('intval', $cargos), true);
  }

  private function transportValue(): int
  {
    $value = filter_var($this->systemValue(self::TRANSPORT_SETTING), FILTER_VALIDATE_INT);
    if ($value === false || $value < 0) {
      throw new \RuntimeException('La configuración valor_transporte es inválida.');
    }
    return (int) $value;
  }

  private function systemValue(string $key): ?string
  {
    $value = $this->db->getVar(
      'SELECT `valor` FROM `' . $this->db->table('jet_cct_confi_sistema') . "` WHERE `funcion` = ? AND `cct_status` = 'publish' ORDER BY `_ID` DESC LIMIT 1",
      [$key]
    );
    return $value === null ? null : (string) $value;
  }

  /**
   * Cita con cliente y captación de una tarea: los únicos inmuebles admitidos son los de la tarea (cotizados o ingresados).
   * null = cualquier inmueble (eventos sin tarea u otras categorías).
   * @param array<string,mixed> $event @return array<int,string>|null
   */
  private function taskOnlyIds(array $event): ?array
  {
    $ticketId = (int) ($event['id_ticket'] ?? 0);
    if ($ticketId <= 0 || !in_array(self::taskKind((string) ($event['categoria'] ?? '')), ['cita', 'captacion'], true)) {
      return null;
    }
    $ids = array_values(array_unique(array_merge($this->taskPropertyIds($ticketId), array_map('strval', array_keys($this->quoteMap($ticketId))))));
    // Sin inmuebles vinculados no se limita: la persona lo busca (si no, quedaba sin lista ni buscador).
    return $ids === [] ? null : $ids;
  }

  /**
   * Inmuebles que se ofrecen al cerrar: los de la tarea (ingresados o con código adelantado) y los cotizados en ella.
   * @return array<int,array<string,string>>
   */
  private function taskProperties(int $ticketId): array
  {
    $map = $this->quoteMap($ticketId);
    $ids = array_values(array_filter(array_unique(array_merge($this->taskPropertyIds($ticketId), array_map('strval', array_keys($map)))), 'ctype_digit'));
    if ($ids === []) {
      return [];
    }
    $rows = $this->properties('p.`ID` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', array_map('intval', $ids), 'p.`post_title` ASC', [], 200);
    return array_map(static fn(array $row): array => self::normalizeProperty($row, $map[(string) $row['id']] ?? ''), $rows);
  }

  /**
   * Códigos de los inmuebles de la tarea, de todas las fuentes que usa la ventana de la tarea:
   *  - el vinculado en la tarea: `id_inmueble`, `inmueble` (pueden traer varios códigos, separados o en lista) e
   *    `id_inmueble_data` (fila de jet_cct_inmuebles), como CommercialTicketsRepository::propertyLookupKeys;
   *  - los ingresados desde ella (jet_cct_inmuebles.id_ticket y el meta `id-ticket` del formulario de WordPress);
   *  - los que ya se trabajaron en ella (historial de la tarea y del inmueble con su número).
   * La tarea se reconoce por su _ID y por su número `id_ticket`. Cada fuente es opcional: si falta su tabla, se omite.
   * @return array<int,string>
   */
  private function taskPropertyIds(int $ticketId): array
  {
    if ($ticketId <= 0) {
      return [];
    }
    $properties = $this->db->table('jet_cct_inmuebles');
    $task = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ?', [$ticketId]) ?? [];
    $keys = array_values(array_unique(array_filter([(string) $ticketId, trim((string) ($task['id_ticket'] ?? ''))], static fn(string $key): bool => $key !== '')));
    $marks = implode(',', array_fill(0, count($keys), '?'));
    $codes = [];
    $rowIds = [];
    foreach (['id_inmueble', 'inmueble', 'id_inmueble_data'] as $column) {
      foreach (preg_split('/[\s,;|\[\]"\']+/', (string) ($task[$column] ?? '')) ?: [] as $value) {
        if (ctype_digit($value) && (int) $value > 0) {
          if ($column === 'id_inmueble_data') {
            $rowIds[] = (int) $value;
          } else {
            $codes[] = $value;
          }
        }
      }
    }
    $safe = function (string $sql, array $args) {
      try {
        return $this->db->getResults($sql, $args);
      } catch (\Throwable $error) {
        error_log('[commercial-report:inmuebles-tarea] ' . $error->getMessage());
        return [];
      }
    };
    // Un número de la tarea que no es un inmueble (post) puede ser la fila interna (_ID) de jet_cct_inmuebles.
    if ($codes !== []) {
      $in = implode(',', array_fill(0, count($codes), '?'));
      $posts = array_map(static fn(array $row): string => (string) $row['ID'], $safe('SELECT `ID` FROM `' . $this->db->table('posts') . "` WHERE `post_type` = 'inmuebles' AND `ID` IN ({$in})", array_map('intval', $codes)));
      $rowIds = array_merge($rowIds, array_map('intval', array_diff($codes, $posts)));
    }
    $rowIds = array_values(array_unique($rowIds));
    if ($rowIds !== []) {
      foreach ($safe('SELECT `codigo` FROM `' . $properties . '` WHERE `_ID` IN (' . implode(',', array_fill(0, count($rowIds), '?')) . ')', $rowIds) as $row) {
        $codes[] = trim((string) ($row['codigo'] ?? ''));
      }
    }
    $sources = [
      'SELECT `codigo` AS code FROM `' . $properties . "` WHERE CAST(`id_ticket` AS CHAR) IN ({$marks})",
      'SELECT `post_id` AS code FROM `' . $this->db->table('postmeta') . "` WHERE `meta_key` = 'id-ticket' AND `meta_value` IN ({$marks})",
      'SELECT `id_inmueble` AS code FROM `' . $this->db->table('jet_cct_historial_del_ticket') . "` WHERE CAST(`id_ticket` AS CHAR) IN ({$marks})",
      'SELECT `id_inmueble` AS code FROM `' . $this->db->table('jet_cct_historial_del_inmueble') . "` WHERE CAST(`id_ticket` AS CHAR) IN ({$marks})",
    ];
    foreach ($sources as $sql) {
      foreach ($safe($sql, $keys) as $row) {
        $codes[] = trim((string) ($row['code'] ?? ''));
      }
    }
    return array_values(array_unique(array_filter($codes, static fn(string $code): bool => ctype_digit($code) && (int) $code > 0)));
  }

  /** @return array<string,string> inmueble => cotización más reciente */
  private function quoteMap(int $ticketId): array
  {
    if ($ticketId <= 0) {
      return [];
    }
    $map = [];
    $rows = $this->db->getResults('SELECT `_ID`, `inmuebles` FROM `' . $this->db->table('jet_cct_cotizacion_inmuebles') . '` WHERE `id_ticket` = ? ORDER BY `_ID` DESC', [$ticketId]);
    foreach ($rows as $row) {
      foreach (self::propertyIds($row['inmuebles'] ?? '') as $id) {
        if (!isset($map[$id])) {
          $map[$id] = (string) $row['_ID'];
        }
      }
    }
    return $map;
  }

  /** @param mixed $value @return array<int,string> */
  private static function propertyIds($value): array
  {
    if (!is_string($value) || trim($value) === '') {
      return [];
    }
    $data = @unserialize($value, ['allowed_classes' => false]);
    if ($data === false && $value !== 'b:0;') {
      $data = json_decode($value, true);
    }
    if (!is_array($data)) {
      $data = preg_split('/[\s,;]+/', trim($value)) ?: [];
    }
    $ids = [];
    array_walk_recursive($data, static function ($id) use (&$ids): void {
      $id = trim((string) $id);
      if ($id !== '' && ctype_digit($id)) {
        $ids[$id] = $id;
      }
    });
    return array_values($ids);
  }

  private function resolveQuote(int $ticketId, string $propertyId, string $requested): string
  {
    $detected = $this->quoteMap($ticketId)[$propertyId] ?? '';
    if ($requested !== '' && ($detected === '' || !hash_equals($detected, $requested))) {
      throw new \InvalidArgumentException('La cotización no corresponde a la tarea y al inmueble seleccionados.');
    }
    return $requested !== '' ? $requested : $detected;
  }

  /**
   * @param array<int,mixed> $args
   * @param array<int,mixed> $orderArgs
   * @return array<int,array<string,mixed>>
   */
  private function properties(string $where, array $args, string $order, array $orderArgs, int $limit): array
  {
    $posts = $this->db->table('posts');
    $meta = $this->db->table('postmeta');
    // Barrio y ciudad del inmueble para su zona lejana (si la tabla tiene esas columnas).
    $location = '';
    $group = '';
    $schema = new SchemaInspector($this->db);
    // El estado se muestra en la lista: un inmueble arrendado o en cualquier otro estado también se reporta (un aviso puesto
    // antes de recibirlo, por ejemplo).
    foreach (['barrio', 'ciudad', 'estado'] as $column) {
      if ($schema->columnExists($this->db->table('jet_cct_inmuebles'), $column)) {
        $location .= ", COALESCE(i.`{$column}`, '') AS {$column}";
        $group .= ", i.`{$column}`";
      }
    }
    return $this->db->getResults(
      "SELECT p.`ID` AS id, p.`post_title` AS titulo, COALESCE(i.`codigo`, CAST(p.`ID` AS CHAR)) AS codigo, COALESCE(i.`direccion`, '') AS direccion,
              COALESCE(i.`id_contrato_arrendamiento`, '') AS id_contrato, COALESCE(oe.`meta_value`, '') AS correo_propietario, COALESCE(onm.`meta_value`, '') AS propietario{$location}
         FROM `{$posts}` p
         LEFT JOIN `" . $this->db->table('jet_cct_inmuebles') . "` i ON i.`codigo` = CAST(p.`ID` AS CHAR)
         LEFT JOIN `{$meta}` oe ON oe.`post_id` = p.`ID` AND oe.`meta_key` = 'email-propietario'
         LEFT JOIN `{$meta}` onm ON onm.`post_id` = p.`ID` AND onm.`meta_key` = 'propietario'
        WHERE p.`post_type` = 'inmuebles' AND p.`post_status` <> 'trash' AND {$where}
        GROUP BY p.`ID`, p.`post_title`, i.`codigo`, i.`direccion`, i.`id_contrato_arrendamiento`, oe.`meta_value`, onm.`meta_value`{$group}
        ORDER BY {$order}
        LIMIT " . $limit,
      array_merge($args, $orderArgs)
    );
  }

  /** @param array<string,mixed> $row @return array<string,string> */
  private static function normalizeProperty(array $row, string $quoteId): array
  {
    return [
      'id' => (string) $row['id'],
      'codigo' => (string) $row['codigo'],
      'titulo' => (string) $row['titulo'],
      'direccion' => (string) $row['direccion'],
      'id_contrato' => (string) ($row['id_contrato'] ?? ''),
      'id_cotizacion' => $quoteId,
      'correo_propietario' => (string) ($row['correo_propietario'] ?? ''),
      'propietario' => (string) ($row['propietario'] ?? ''),
      'barrio' => (string) ($row['barrio'] ?? ''),
      'ciudad' => (string) ($row['ciudad'] ?? ''),
      'estado' => trim((string) ($row['estado'] ?? '')),
    ];
  }
}
