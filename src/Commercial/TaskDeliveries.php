<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Commercial\Calls\CommercialCallsRepository;
use SCM\Core\Database;
use SCM\Support\SharedNotificationsBridge;

/**
 * Avisos enviados de una tarea: lo que el panel encoló en shared-notifications al crearla, al responder, postergar,
 * cerrar… y al enviar sus cotizaciones y estudios. Se reconocen por la clave de cada envío (dedupe_key):
 * llamadas:tarea:{id}:…, cotizaciones:{id}:… y estudios:{id}:… Así quien la gestiona sabe si al cliente y al
 * consultor/a les salió el correo y el WhatsApp, o si falló y por qué.
 *
 * "Enviado" quiere decir que el proveedor (el servidor de correo o Meta) lo recibió para entregarlo; la cola no sabe si
 * la persona lo abrió.
 */
final class TaskDeliveries
{
  public const TABLE = 'skc_notification_queue';
  private const LIMIT = 300;

  private const TASK_EVENTS = [
    'asignado' => 'Tarea creada', 'admin' => 'Tarea creada', 'solicitante' => 'Tarea creada', 'whatsapp' => 'Tarea creada',
    'funcionario' => 'Respuesta al cliente', 'cliente' => 'Respuesta del cliente', 'postergada' => 'Tarea postergada',
    'cerrada' => 'Tarea cerrada', 'reabierta' => 'Tarea activada', 'seguimiento' => 'Seguimiento registrado',
    'retomar' => 'Tarea retomada', 'traslado' => 'Tarea trasladada',
  ];

  private const STUDY_EVENTS = [
    'creado' => 'creado', 'respuesta' => 'respuesta de la aseguradora', 'aprobado' => 'aprobado', 'propietario' => 'aviso al propietario', 'desistido' => 'negocio desistido',
  ];

  private Database $db;

  public function __construct(Database $db)
  {
    $this->db = $db;
  }

  /**
   * @param array<string,mixed> $task Fila de la tarea (para reconocer al cliente y al consultor/a).
   * @param list<int> $quotes Cotizaciones de la tarea.
   * @param list<int> $studies Estudios de la tarea.
   * @return array{groups:list<array{label:string,fecha:string,items:list<array<string,mixed>>}>,counts:array{sent:int,pending:int,failed:int},available:bool}
   */
  public function forTask(int $id, array $task, array $quotes = [], array $studies = []): array
  {
    $empty = ['groups' => [], 'counts' => ['sent' => 0, 'pending' => 0, 'failed' => 0], 'available' => false];
    if ($id <= 0) {
      return $empty;
    }
    $likes = ['llamadas:tarea:' . $id . ':%'];
    foreach (array_unique(array_filter(array_map('intval', $quotes))) as $quote) {
      $likes[] = 'cotizaciones:' . $quote . ':%';
    }
    foreach (array_unique(array_filter(array_map('intval', $studies))) as $study) {
      $likes[] = 'estudios:' . $study . ':%';
    }
    try {
      $rows = $this->db->getResults(
        'SELECT `id`, `channel`, `destination`, `destination_name`, `payload_json`, `status`, `attempts`, `max_attempts`, `scheduled_at`, `sent_at`, `last_error`, `created_at`, `dedupe_key`'
        . ' FROM `' . self::TABLE . '` WHERE `project_code` IN (?, ?) AND (' . implode(' OR ', array_fill(0, count($likes), '`dedupe_key` LIKE ?')) . ')'
        . ' ORDER BY `id` DESC LIMIT ' . self::LIMIT,
        array_merge([SharedNotificationsBridge::PROJECT_CODE, SharedNotificationsBridge::PREVIOUS_PROJECT_CODE], $likes)
      );
    } catch (\Throwable $exception) {
      error_log('[tareas:avisos-enviados] ' . $exception->getMessage());
      return $empty;
    }
    $people = self::people($task);
    $groups = [];
    $counts = $empty['counts'];
    foreach ($rows as $row) {
      [$key, $label] = self::event((string) ($row['dedupe_key'] ?? ''), $id);
      $item = self::item($row, $people);
      $counts[$item['tono']]++;
      if (!isset($groups[$key])) {
        $groups[$key] = ['label' => $label, 'fecha' => (string) ($row['created_at'] ?? ''), 'items' => []];
      }
      // Lo más antiguo del grupo es cuándo ocurrió; dentro del grupo, primero el cliente.
      $groups[$key]['fecha'] = min($groups[$key]['fecha'], (string) ($row['created_at'] ?? ''));
      $groups[$key]['items'][] = $item;
    }
    foreach ($groups as &$group) {
      usort($group['items'], static fn(array $a, array $b): int => [$a['orden'], $a['canal']] <=> [$b['orden'], $b['canal']]);
    }
    unset($group);
    $groups = array_values($groups);
    usort($groups, static fn(array $a, array $b): int => strcmp($b['fecha'], $a['fecha']));
    return ['groups' => $groups, 'counts' => $counts, 'available' => true];
  }

  /**
   * Evento al que pertenece un envío: su grupo y su nombre.
   * @return array{0:string,1:string}
   */
  public static function event(string $key, int $taskId): array
  {
    $parts = explode(':', $key);
    if ($parts[0] === 'llamadas') {
      $kind = $parts[3] ?? '';
      if (in_array($kind, ['asignado', 'admin', 'solicitante', 'whatsapp'], true)) {
        return ['tarea:creada', self::TASK_EVENTS[$kind]];
      }
      // Cada respuesta, postergación, cierre… es su propio grupo (lleva su huella o fecha en el quinto segmento).
      return ['tarea:' . $kind . ':' . ($parts[4] ?? ''), self::TASK_EVENTS[$kind] ?? 'Movimiento de la tarea'];
    }
    if ($parts[0] === 'cotizaciones') {
      return ['cotizacion:' . ($parts[1] ?? ''), 'Cotización #' . ($parts[1] ?? '') . ' enviada'];
    }
    if ($parts[0] === 'estudios') {
      $kind = $parts[2] ?? '';
      // El cliente y el equipo de un mismo paso del estudio van juntos.
      $step = $kind === 'respuesta' ? $kind . ':' . ($parts[3] ?? '') : $kind;
      return ['estudio:' . ($parts[1] ?? '') . ':' . $step, 'Estudio #' . ($parts[1] ?? '') . ' · ' . (self::STUDY_EVENTS[$kind] ?? $kind)];
    }
    return ['otro:' . $key, 'Aviso de la tarea #' . $taskId];
  }

  /**
   * @param array<string,mixed> $task
   * @return array{client_email:string,client_phone:string,client_alt:string,client:string,staff_email:string,staff_phone:string,staff:string}
   */
  private static function people(array $task): array
  {
    $phone = static fn($value): string => substr(CommercialCallsRepository::digits((string) $value), -10);
    return [
      'client_email' => mb_strtolower(trim((string) ($task['correo_solicitante'] ?? ''))),
      'client_phone' => $phone(trim((string) ($task['celular_wsp'] ?? '')) ?: ($task['celular_solicitante'] ?? '')),
      'client_alt' => $phone($task['celular_solicitante'] ?? ''),
      'client' => trim((string) ($task['solicitante'] ?? '')),
      'staff_email' => mb_strtolower(trim((string) ($task['correo_empleado'] ?? ''))),
      'staff_phone' => $phone($task['celular_empleado'] ?? ''),
      'staff' => trim((string) ($task['nombre_empleado'] ?? '')),
    ];
  }

  /**
   * @param array<string,mixed> $row
   * @param array<string,string> $people
   * @return array<string,mixed>
   */
  private static function item(array $row, array $people): array
  {
    $channel = (string) ($row['channel'] ?? '');
    $destination = trim((string) ($row['destination'] ?? ''));
    $email = $channel === 'email';
    $key = $email ? mb_strtolower($destination) : substr(CommercialCallsRepository::digits($destination), -10);
    $copies = 0;
    if ($email) {
      $payload = json_decode((string) ($row['payload_json'] ?? ''), true);
      $copies = is_array($payload) && is_array($payload['cc'] ?? null) ? count($payload['cc']) : 0;
    }
    if ($key !== '' && ($key === $people['client_email'] || $key === $people['client_phone'] || $key === $people['client_alt'])) {
      [$who, $order] = ['Cliente' . ($people['client'] !== '' ? ' · ' . $people['client'] : ''), 0];
    } elseif ($key !== '' && ($key === $people['staff_email'] || $key === $people['staff_phone'])) {
      [$who, $order] = ['Consultor/a · ' . ($people['staff'] !== '' ? $people['staff'] : $destination), 1];
    } else {
      $name = trim((string) ($row['destination_name'] ?? ''));
      [$who, $order] = ['Equipo · ' . ($name !== '' ? $name : $destination), 2];
    }
    if ($copies > 0) {
      $who .= ' y ' . $copies . ($copies === 1 ? ' copia' : ' copias');
    }
    return [
      'id' => (int) ($row['id'] ?? 0), 'quien' => $who, 'orden' => $order, 'canal' => $email ? 'Correo' : ($channel === 'whatsapp' ? 'WhatsApp' : ($channel === 'sms' ? 'SMS' : $channel)),
      'destino' => $destination,
    ] + self::status($row);
  }

  /**
   * @param array<string,mixed> $row
   * @return array{estado:string,tono:string,detalle:string}
   */
  public static function status(array $row): array
  {
    $status = (string) ($row['status'] ?? '');
    $error = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($row['last_error'] ?? ''))) ?? '');
    $error = mb_strimwidth($error, 0, 220, '…', 'UTF-8');
    $when = static fn($value): string => ($ts = strtotime((string) $value)) ? date('d/m/Y g:i a', $ts) : '';
    switch ($status) {
      case 'sent':
        return ['estado' => 'Enviado', 'tono' => 'sent', 'detalle' => $when($row['sent_at'] ?? '')];
      case 'failed':
        return ['estado' => 'No se pudo enviar', 'tono' => 'failed', 'detalle' => $error !== '' ? $error : 'Se agotaron los intentos.'];
      case 'cancelled':
        return ['estado' => 'Cancelado', 'tono' => 'failed', 'detalle' => $error];
      case 'processing':
        return ['estado' => 'Enviando', 'tono' => 'pending', 'detalle' => ''];
      default:
        if ((int) ($row['attempts'] ?? 0) > 0) {
          return ['estado' => 'Reintentando', 'tono' => 'pending', 'detalle' => $error];
        }
        $scheduled = strtotime((string) ($row['scheduled_at'] ?? '')) ?: 0;
        return $scheduled > time() + 60
          ? ['estado' => 'Programado', 'tono' => 'pending', 'detalle' => 'Sale el ' . $when($row['scheduled_at'])]
          : ['estado' => 'En cola', 'tono' => 'pending', 'detalle' => 'Sale en unos minutos.'];
    }
  }
}
