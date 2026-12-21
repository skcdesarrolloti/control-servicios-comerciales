<?php

declare(strict_types=1);

namespace SCM\Commercial\FollowUp;

use SCM\Commercial\Calls\PublicTaskConversation;
use SCM\Commercial\CommercialTaskTools;
use SCM\Core\Database;
use SCM\Support\ColombiaBusinessCalendar;

/**
 * Recuperación comercial (tema 4 del expediente): cuando una tarea de arriendo o de venta ya se venció en las alertas de
 * seguimiento y otra persona (supervisión, no el responsable) hace algo con el cliente, eso es una intervención de
 * recuperación. El panel la envía a Reportes (POST reportes/tickets/intervenciones/registrar), que la verifica con el mismo
 * registro de la tarea y la cuenta en la recuperación del 7 %: en arriendo, en los eventos de la búsqueda; en venta, en
 * recuperacion_mensual.
 *
 * Qué cuenta (la primera de cada alerta vencida, entre su límite y el momento en que se resolvió):
 *   - una respuesta al cliente desde la tarea (historial) → mensaje; un traslado a otro consultor/a → reasignación;
 *   - una gestión registrada (nota): llamada o mensaje según el canal;
 *   - un seguimiento → seguimiento; una cotización → propuesta.
 * Lo del propio responsable no cuenta: es su trabajo normal. Un aviso, una alerta o una simulación tampoco.
 *
 * Se guardan en wp_scm_recovery_interventions (una fila por id_evento) y bin/follow-up-worker.php las envía; si Reportes no
 * responde, se reintentan. El id_evento es el del registro de la acción: repetir el envío devuelve el que ya existía.
 */
final class RecoveryInterventions
{
  public const PENDING = 'pendiente';
  public const SENT = 'enviada';
  public const REJECTED = 'rechazada';
  public const API_URL = 'https://sucasainmobiliaria.com.co/reportesgerenciales/index.php';
  public const ROUTE = 'reportes/tickets/intervenciones/registrar';
  private const MAX_TRIES = 8;
  private const BATCH = 40;
  private const REASSIGN = 'Responsable comercial actualizado de "';
  private const CONTACT = 'Gestión registrada: ';

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db)
  {
    $this->table = $db->table('scm_recovery_interventions');
  }

  /** Guarda las intervenciones nuevas de las alertas vencidas. @return int Cuántas nuevas. */
  public function collect(int $now, string $only = FollowUpTrial::EMPLOYEE): int
  {
    $this->ensureTable();
    $incidents = $this->db->getResults(
      'SELECT i.`id`, i.`id_tarea`, i.`id_empleado`, i.`limite`, i.`resuelta_en`, t.`tema_ayuda` FROM `' . $this->db->table('scm_followup_incidents') . '` i'
      . ' INNER JOIN `' . $this->db->table('jet_cct_tickets') . '` t ON t.`_ID` = i.`id_tarea` WHERE i.`nivel` >= 2 AND i.`limite` > 0'
    );
    $new = 0;
    foreach ($incidents as $incident) {
      if (!in_array(CommercialTaskTools::topicKey((string) $incident['tema_ayuda']), ['arriendo', 'venta'], true) || !FollowUpTrial::includes((string) $incident['id_empleado'], $only)) {
        continue;
      }
      $end = (int) $incident['resuelta_en'] > 0 ? (int) $incident['resuelta_en'] : $now;
      $action = $this->firstAction((int) $incident['id_tarea'], trim((string) $incident['id_empleado']), (int) $incident['limite'], $end);
      if ($action === null) continue;
      $event = 'scm-' . $action['evidencia'] . '-' . $action['id'];
      if ($this->db->getVar("SELECT 1 FROM `{$this->table}` WHERE `id_evento` = ? LIMIT 1", [$event]) !== null) continue;
      $this->db->insert($this->table, ['id_evento' => $event, 'id_tarea' => (int) $incident['id_tarea'], 'id_incidente' => (int) $incident['id'], 'actor' => $action['actor'],
        'accion' => $action['accion'], 'evidencia_tipo' => $action['evidencia'], 'evidencia_id' => (string) $action['id'], 'fecha' => $action['ts'], 'estado' => self::PENDING,
        'verificada' => 0, 'intentos' => 0, 'respuesta' => '', 'creada_en' => $now, 'enviada_en' => 0]);
      $new++;
    }
    return $new;
  }

  /**
   * Envía a Reportes las pendientes. Sin el token (REPORTES_API_TOKEN) no envía nada: quedan pendientes.
   * @param callable(array<string,mixed>):array{0:int,1:array<string,mixed>}|null $post Recibe el cuerpo; devuelve [código HTTP, respuesta].
   * @return array{enviadas:int,rechazadas:int}
   */
  public function send(?callable $post, int $now): array
  {
    $this->ensureTable();
    $post ??= self::httpPost();
    $out = ['enviadas' => 0, 'rechazadas' => 0];
    if ($post === null) {
      return $out;
    }
    $rows = $this->db->getResults("SELECT * FROM `{$this->table}` WHERE `estado` = ? AND `intentos` < ? ORDER BY `fecha` ASC LIMIT " . self::BATCH, [self::PENDING, self::MAX_TRIES]);
    foreach ($rows as $row) {
      try {
        [$status, $body] = $post(self::payload($row));
      } catch (\Throwable $exception) {
        [$status, $body] = [0, ['message' => $exception->getMessage()]];
      }
      $message = mb_substr((string) ($body['message'] ?? ''), 0, 250);
      if (in_array($status, [200, 201], true)) {
        $this->db->update($this->table, ['estado' => self::SENT, 'verificada' => !empty($body['verificada']) || !empty($body['intervencion']['verificada']) ? 1 : 0, 'enviada_en' => $now, 'respuesta' => $message], ['id' => (int) $row['id']]);
        $out['enviadas']++;
      } elseif (in_array($status, [404, 409, 422], true)) {
        $errors = is_array($body['errores'] ?? null) ? ' ' . implode(' ', array_map('strval', $body['errores'])) : '';
        $this->db->update($this->table, ['estado' => self::REJECTED, 'respuesta' => mb_substr($message . $errors, 0, 250)], ['id' => (int) $row['id']]);
        $out['rechazadas']++;
      } else {
        $this->db->update($this->table, ['intentos' => (int) $row['intentos'] + 1, 'respuesta' => $message !== '' ? $message : 'Reportes no respondió (' . $status . ').'], ['id' => (int) $row['id']]);
      }
    }
    return $out;
  }

  /** Lo que se envía: solo IDs, fechas y tipos, sin textos ni datos del cliente. @param array<string,mixed> $row @return array<string,mixed> */
  public static function payload(array $row): array
  {
    $date = (new \DateTimeImmutable('@' . (int) $row['fecha']))->setTimezone(new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE));
    return [
      'id_evento' => (string) $row['id_evento'], 'id_tarea' => (int) $row['id_tarea'], 'fecha' => $date->format('Y-m-d\TH:i:sP'),
      'actor' => ['tipo' => 'supervisor', 'id_empleado' => (string) $row['actor']], 'accion' => (string) $row['accion'],
      'evidencia' => ['tipo' => (string) $row['evidencia_tipo'], 'id' => (string) $row['evidencia_id']],
    ];
  }

  /**
   * La primera acción de otra persona en la tarea dentro de esa ventana.
   * @return array{evidencia:string,id:int,ts:int,actor:string,accion:string}|null
   */
  private function firstAction(int $task, string $owner, int $from, int $to): ?array
  {
    $found = [];
    $staff = static fn(string $actor): bool => $actor !== '' && $actor !== '0' && $actor !== $owner && strtolower($actor) !== PublicTaskConversation::CLIENT_MARK;
    foreach ($this->rows('jet_cct_historial_del_ticket', ['`_ID`', '`fecha`', '`cct_created`', '`id_empleado`', '`nombre`', 'SUBSTR(`respuesta`, 1, 80) AS `texto`'], $task) as $row) {
      $text = (string) $row['texto'];
      if (!$staff(trim((string) $row['id_empleado'])) || mb_strtolower(trim((string) $row['nombre'])) === 'sistema' || preg_match('/^(Estado comercial actualizado|La tarea volvió a )/u', $text) === 1) continue;
      $found[] = ['historial', $row, trim((string) $row['id_empleado']), str_starts_with($text, self::REASSIGN) ? 'reasignacion' : 'mensaje'];
    }
    foreach ($this->rows('jet_cct_notas_ticket', ['`_ID`', '`fecha`', '`cct_created`', '`id_empleado`', 'SUBSTR(`observacion`, 1, 80) AS `texto`'], $task) as $row) {
      $text = html_entity_decode(strip_tags((string) $row['texto']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
      if (!$staff(trim((string) $row['id_empleado'])) || !str_starts_with($text, self::CONTACT)) continue;
      $found[] = ['nota', $row, trim((string) $row['id_empleado']), str_starts_with($text, self::CONTACT . 'Llamada') ? 'llamada' : 'mensaje'];
    }
    foreach ($this->rows('jet_cct_seguimiento_ticket', ['`_ID`', '`fecha`', '`cct_created`', '`id_coordinador`'], $task) as $row) {
      if ($staff(trim((string) $row['id_coordinador']))) $found[] = ['seguimiento', $row, trim((string) $row['id_coordinador']), 'seguimiento'];
    }
    foreach ($this->rows('jet_cct_cotizacion_inmuebles', ['`_ID`', '`fecha`', '`cct_created`', '`id_empleado`'], $task) as $row) {
      if ($staff(trim((string) $row['id_empleado']))) $found[] = ['cotizacion', $row, trim((string) $row['id_empleado']), 'propuesta'];
    }
    $best = null;
    foreach ($found as [$type, $row, $actor, $action]) {
      $at = self::timestamp($row);
      if ($at < $from || $at > $to || ($best !== null && $at >= $best['ts'])) continue;
      $best = ['evidencia' => $type, 'id' => (int) $row['_ID'], 'ts' => $at, 'actor' => $actor, 'accion' => $action];
    }
    return $best;
  }

  /** @param array<string,mixed> $row */
  private static function timestamp(array $row): int
  {
    $value = trim((string) ($row['fecha'] ?? ''));
    if (ctype_digit($value) && (int) $value > 1000000000) return (int) $value;
    $created = trim((string) ($row['cct_created'] ?? ''));
    $parsed = $created !== '' ? date_create_immutable($created, new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE)) : false;
    return $parsed === false ? 0 : $parsed->getTimestamp();
  }

  /** @param list<string> $columns @return list<array<string,mixed>> */
  private function rows(string $table, array $columns, int $task): array
  {
    try {
      return $this->db->getResults('SELECT ' . implode(', ', $columns) . ' FROM `' . $this->db->table($table) . '` WHERE `id_ticket` = ?', [(string) $task]);
    } catch (\Throwable) {
      return [];
    }
  }

  /** Envío real con el token de la API de Reportes; null si no está configurado. */
  private static function httpPost(): ?callable
  {
    $token = trim((string) (getenv('REPORTES_API_TOKEN') ?: ($_ENV['REPORTES_API_TOKEN'] ?? '')));
    if ($token === '' || !function_exists('curl_init')) {
      return null;
    }
    return static function (array $body) use ($token): array {
      $handle = curl_init(self::API_URL . '?' . http_build_query(['route' => self::ROUTE]));
      curl_setopt_array($handle, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_POSTFIELDS => (string) json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Reportes-Token: ' . $token, 'X-Reportes-Cliente: panel comercial']]);
      $raw = curl_exec($handle);
      $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
      curl_close($handle);
      $decoded = is_string($raw) ? json_decode($raw, true) : null;
      return [$status, is_array($decoded) ? $decoded : []];
    };
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    // En las pruebas (SQLite) la tabla la crea la base de prueba.
    if ($this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
      $this->db->pdo()->exec(
        "CREATE TABLE IF NOT EXISTS `{$this->table}` (
          `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          `id_evento` VARCHAR(80) NOT NULL,
          `id_tarea` BIGINT UNSIGNED NOT NULL,
          `id_incidente` BIGINT UNSIGNED NOT NULL DEFAULT 0,
          `actor` VARCHAR(40) NOT NULL DEFAULT '',
          `accion` VARCHAR(20) NOT NULL DEFAULT '',
          `evidencia_tipo` VARCHAR(20) NOT NULL DEFAULT '',
          `evidencia_id` VARCHAR(40) NOT NULL DEFAULT '',
          `fecha` BIGINT NOT NULL DEFAULT 0,
          `estado` VARCHAR(20) NOT NULL DEFAULT 'pendiente',
          `verificada` TINYINT UNSIGNED NOT NULL DEFAULT 0,
          `intentos` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
          `respuesta` VARCHAR(255) NOT NULL DEFAULT '',
          `creada_en` BIGINT NOT NULL DEFAULT 0,
          `enviada_en` BIGINT NOT NULL DEFAULT 0,
          PRIMARY KEY (`id`),
          UNIQUE KEY `evento` (`id_evento`),
          KEY `estado` (`estado`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
      );
    }
    $this->ready = true;
  }
}
