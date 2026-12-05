<?php

declare(strict_types=1);

namespace SCM\Commercial\Calendar;

use SCM\Support\EmailTemplate;
use SCM\Support\PublicTaskAccess;
use SCM\Support\SharedNotificationsBridge;
use SCM\Support\StaffTaskLink;

/**
 * Correos y recordatorios del calendario, siempre por shared-notifications. Lógica traída de
 * calendario/backend/helpers/email.php: conserva proyecto y `dedupe_key` para poder cancelar lo que la otra app dejó programado.
 * Todos los avisos están siempre activos (no se configuran).
 */
class CalendarMailer
{
  // El panel comercial firma sus avisos del calendario con su propio código (no calendario-actividades), para distinguirlos.
  private const PROJECT = SharedNotificationsBridge::PROJECT_CODE;
  private const ORANGE_LINK = 'color:#1E3C76;font-weight:bold;';

  private CalendarStore $store;
  private SharedNotificationsBridge $bridge;
  /** @var array<string,mixed> */
  private array $config;

  /** @param array<string,mixed> $config */
  public function __construct(CalendarStore $store, array $config, ?SharedNotificationsBridge $bridge = null)
  {
    $this->store = $store;
    $this->config = $config;
    $this->bridge = $bridge ?? new SharedNotificationsBridge($store->database());
  }

  /** @param array<string,mixed> $event */
  public function newEvent(array $event, int $eventId): void
  {
    $employee = $this->store->employee((string) $event['id_empleado']);
    if ($employee === null) {
      return;
    }
    $this->sendEmail($this->withExtras((string) ($employee['correo'] ?? ''), $event), 'Nuevo evento #' . $eventId . ' de ' . $this->categoryName($event) . ' agregado', 'Nuevo evento agendado',
      $this->paragraph('Hola <strong>' . self::e((string) ($employee['nombre'] ?? '')) . '</strong>, se te agendó el siguiente evento:') . $this->staffDetails($event, $eventId, null),
      'nuevo-evento-email', 'calendario:nuevo-evento:' . $eventId, ['id_evento' => $eventId, 'id_empleado' => $event['id_empleado'], 'creado_por' => $event['creado_por'] ?? null]);
  }

  /** @param array<int,array<string,mixed>> $events Eventos de un mismo funcionario. */
  public function bulkEvents(string $employeeId, array $events): void
  {
    $employee = $this->store->employee($employeeId);
    if ($employee === null || $events === []) {
      return;
    }
    $list = '<ul style="padding-left:20px;color:#404041;">';
    foreach ($events as $event) {
      $list .= '<li style="margin-bottom:5px;">' . (isset($event['id']) ? 'Evento #' . self::e((string) $event['id']) . ': ' : '') . '<strong>' . self::e(self::humanDate((string) $event['fecha_inicio'])) . '</strong> a ' . self::e(self::humanTime((string) $event['fecha_fin'])) . '</li>';
    }
    $list .= '</ul>';
    $ids = array_values(array_filter(array_column($events, 'id')));
    $this->sendEmail($this->withExtras((string) ($employee['correo'] ?? ''), $events[0]), 'Se han creado ' . count($events) . ' eventos de ' . $this->categoryName($events[0]), 'Eventos agendados',
      $this->paragraph('Hola <strong>' . self::e((string) ($employee['nombre'] ?? '')) . '</strong>, se agendaron ' . count($events) . ' fechas de <strong>' . self::e((string) $events[0]['titulo']) . '</strong>:') . $list
        . $this->staffDetails($events[0], 0, null, false),
      'eventos-masivos-email', 'calendario:eventos-masivos:' . $employeeId . ':' . md5(implode(',', $ids)), ['id_empleado' => $employeeId, 'id_eventos' => $ids, 'cantidad' => count($events)]);
  }

  /** @param array<string,mixed> $event */
  public function eventCompleted(array $event, int $eventId): void
  {
    $employee = $this->store->employee((string) $event['id_empleado']);
    if ($employee === null) {
      return;
    }
    $this->sendEmail([(string) ($employee['correo'] ?? '')], 'Evento #' . $eventId . ' de ' . $this->categoryName($event) . ' finalizado', 'Evento finalizado',
      $this->paragraph('Hola <strong>' . self::e((string) ($employee['nombre'] ?? '')) . '</strong>, el evento <strong>#' . $eventId . '</strong> quedó marcado como realizado.')
        . $this->staffDetails($event, $eventId, (string) $event['id_empleado']),
      'evento-realizado-email', 'calendario:evento-realizado:' . $eventId, ['id_evento' => $eventId, 'id_empleado' => $event['id_empleado']]);
  }

  /** El evento no se hizo (el cliente canceló): aviso al responsable con el motivo. @param array<string,mixed> $event */
  public function eventCancelled(array $event, int $eventId, string $reason): void
  {
    $employee = $this->store->employee((string) $event['id_empleado']);
    if ($employee === null) {
      return;
    }
    $this->sendEmail([(string) ($employee['correo'] ?? '')], 'Evento #' . $eventId . ' de ' . $this->categoryName($event) . ' cancelado', 'Evento cancelado',
      $this->paragraph('Hola <strong>' . self::e((string) ($employee['nombre'] ?? '')) . '</strong>, el evento <strong>#' . $eventId . '</strong> quedó cancelado: no se realizó y no cuenta como pendiente.')
        . $this->paragraph('<strong>Motivo:</strong> ' . nl2br(self::e($reason)))
        . $this->staffDetails($event, $eventId, (string) $event['id_empleado']),
      'evento-cancelado-email', 'calendario:evento-cancelado:' . $eventId, ['id_evento' => $eventId, 'id_empleado' => $event['id_empleado']]);
  }

  /** @param array<string,mixed> $event */
  public function eventMoved(array $event, int $eventId): void
  {
    $employee = $this->store->employee((string) $event['id_empleado']);
    if ($employee === null) {
      return;
    }
    $this->sendEmail([(string) ($employee['correo'] ?? '')], 'Evento #' . $eventId . ' de ' . $this->categoryName($event) . ' trasladado', 'Evento trasladado',
      $this->paragraph('Hola <strong>' . self::e((string) ($employee['nombre'] ?? '')) . '</strong>, el evento quedó con esta nueva fecha:') . $this->staffDetails($event, $eventId, (string) $event['id_empleado']),
      'evento-trasladado-email', 'calendario:evento-trasladado:' . $eventId, ['id_evento' => $eventId, 'id_empleado' => $event['id_empleado']]);
  }

  /** @param array<string,mixed> $event */
  public function requesterAppointment(array $event, bool $moved): void
  {
    $pk = (int) ($event['id_ticket'] ?? 0);
    $ticket = $pk > 0 ? $this->store->ticket($pk) : null;
    if ($ticket === null || trim((string) ($ticket['correo_solicitante'] ?? '')) === '') {
      return;
    }
    $employee = $this->store->employee((string) $event['id_empleado']) ?? [];
    // Con tiempo de transporte el evento empieza a la hora de salida: al cliente se le da la hora de la cita.
    $event['fecha_inicio'] = CalendarStore::appointmentStart($event);
    // Al cliente no le llega la dirección del inmueble: solo el barrio u oficina elegido para él.
    $event['ubicacion'] = CalendarStore::clientPlace($event);
    $intro = 'Apreciado/a <strong>' . self::e((string) ($ticket['solicitante'] ?? '')) . '</strong>, nuestro funcionario <strong>' . self::e((string) ($employee['nombre'] ?? '')) . '</strong> '
      . ($moved ? 'reprogramó su cita.' : 'le ha agendado una cita.');
    // El cliente siempre va a la vista pública de su tarea (tarea.php), nunca a la página de tickets anterior.
    $body = $this->paragraph($intro) . $this->eventDetails($event)
      . $this->paragraph('<a style="' . self::ORANGE_LINK . '" href="' . self::e(PublicTaskAccess::url($pk)) . '">Ver el detalle de su tarea</a>');
    $this->sendEmail([(string) $ticket['correo_solicitante']], ($moved ? 'Evento reprogramado de ' : 'Tienes evento programado de ') . $this->categoryName($event), $moved ? 'Cita reprogramada' : 'Cita agendada', $body,
      $moved ? 'cita-trasladada-solicitante-email' : 'cita-solicitante-email',
      'calendario:' . ($moved ? 'cita-trasladada-solicitante:' : 'cita-solicitante:') . $pk . ':' . (string) $event['fecha_inicio'], ['id_ticket' => $pk, 'id_empleado' => $event['id_empleado']]);
  }

  /**
   * @param array<string,mixed> $event
   * @param array<string,mixed> $report
   * @param array<string,string>|null $property
   */
  public function commercialReport(array $event, array $report, ?array $property): void
  {
    $eventId = (string) $event['id'];
    $detail = $property !== null ? trim('#' . ($property['codigo'] !== '' ? $property['codigo'] : $property['id']) . ' - ' . $property['titulo'] . ' - ' . $property['direccion']) : 'Sin inmueble asociado';
    $employee = $this->store->employee((string) $event['id_empleado']) ?? [];
    $lines = $this->row('Tipo', (string) $report['tipo_reporte']) . $this->row('Inmueble', $detail) . '<p style="margin:10px 0;"><strong>Resultado:</strong><br>' . nl2br(self::e((string) $report['observacion'])) . '</p>';
    if (trim((string) ($employee['correo'] ?? '')) !== '') {
      $this->sendEmail([(string) $employee['correo']], 'Reporte comercial #' . (string) ($report['_ID'] ?? '') . ' registrado desde el evento #' . $eventId, 'Reporte comercial registrado',
        $this->paragraph('Hola <strong>' . self::e((string) ($employee['nombre'] ?? '')) . '</strong>, se registró tu reporte del evento <strong>#' . self::e($eventId) . '</strong>.') . $lines . $this->row('Valor', '$' . number_format((int) $report['valor'], 0, ',', '.')),
        'reportes-comerciales-email', 'reporte-comercial:evento:' . $eventId . ':funcionario', []);
    }
    $owner = trim((string) ($property['correo_propietario'] ?? ''));
    if (filter_var($owner, FILTER_VALIDATE_EMAIL)) {
      $name = trim((string) ($property['propietario'] ?? ''));
      $this->sendEmail([$owner], 'Reporte de actividad de su inmueble', 'Actividad comercial de su inmueble',
        $this->paragraph('Apreciado/a <strong>' . self::e($name !== '' ? $name : 'Propietario/a') . '</strong>, se registró una actividad comercial relacionada con su inmueble.') . $lines,
        'reportes-comerciales-email', 'reporte-comercial:evento:' . $eventId . ':propietario', []);
    }
  }

  /** Programa el aviso del recordatorio en la cola; devuelve el id o null si no se pudo. @param array<string,mixed> $item */
  public function scheduleReminder(array $item): ?int
  {
    $at = trim((string) ($item['recordatorio_at'] ?? ''));
    $employeeId = trim((string) ($item['id_empleado'] ?? ''));
    $id = trim((string) ($item['id'] ?? ''));
    $queue = $this->bridge->queue();
    $employee = $this->store->employee($employeeId);
    if ($at === '' || $id === '' || $queue === null || $employee === null) {
      return null;
    }
    $channel = CalendarStore::reminderChannel((string) ($item['recordatorio_canal'] ?? 'email'));
    $meta = is_array($item['meta'] ?? null) ? $item['meta'] : [];
    $minutes = max(0, min(1440, (int) ($meta['aviso_minutos_antes'] ?? 0)));
    $zone = new \DateTimeZone('America/Bogota');
    $scheduled = (new \DateTimeImmutable($at, $zone))->modify('-' . $minutes . ' minutes')->setTimezone(new \DateTimeZone('UTC'))->format('c');
    $title = trim((string) ($item['titulo'] ?? 'Recordatorio'));
    $when = self::humanDate($at);
    $location = trim((string) ($item['ubicacion'] ?? ''));
    $text = 'Recordatorio: ' . $title . "\nFecha: " . $when . ($location !== '' ? "\nUbicación: " . $location : '');
    $dedupe = self::reminderKey($item, $channel);
    $options = [
      'project_code' => self::PROJECT, 'source_module' => 'recordatorio-calendario-' . $channel, 'created_by' => CalendarStore::ORIGIN, 'scheduled_at' => $scheduled, 'dedupe_key' => $dedupe, 'priority' => 150,
      'meta' => ['item_id' => $id, 'tipo_item' => 'recordatorio', 'id_empleado' => $employeeId, 'origen_app' => $item['origen_app'] ?? CalendarStore::ORIGIN, 'source_table' => CalendarStore::REMINDERS, 'aviso_minutos_antes' => $minutes],
    ];
    try {
      $queue->cancelByDedupeKey($dedupe, 'Cancelado por un recordatorio de calendario mas reciente.');
      if ($channel === 'email') {
        if (trim((string) ($employee['correo'] ?? '')) === '') {
          return null;
        }
        $ids = $queue->enqueueEmail([(string) $employee['correo']], 'Recordatorio de calendario: ' . $title, EmailTemplate::render('Recordatorio', $this->paragraph(nl2br(self::e($text)))), $options + ['provider' => 'email_smtp']);
        return isset($ids[0]) ? (int) $ids[0] : null;
      }
      $phone = trim((string) ($employee['celular'] ?? ''));
      if ($phone === '') {
        return null;
      }
      if ($channel === 'sms') {
        return $queue->enqueueSms($phone, $text, $options + ['provider' => 'sms_onurix']);
      }
      $template = trim((string) ($this->config['reminder_template'] ?? '')) ?: 'recordatorio_calendario';
      $language = trim((string) ($this->config['reminder_template_lang'] ?? '')) ?: 'es_CO';
      return $queue->enqueueWhatsAppOfficialTemplate($phone, $template, [[
        'type' => 'body',
        'parameters' => [
          ['type' => 'text', 'text' => (string) ($employee['nombre'] ?? 'Funcionario')],
          ['type' => 'text', 'text' => $title . ' • recordatorio' . ($location !== '' ? ' • ' . $location : '')],
          ['type' => 'text', 'text' => $when],
        ],
      ]], $options + ['provider' => 'whatsapp_official', 'template_language' => $language, 'payload' => ['text_fallback' => $text]]);
    } catch (\Throwable $exception) {
      error_log('[commercial-calendar] recordatorio ' . $id . ': ' . $exception->getMessage());
      return null;
    }
  }

  /** @param array<string,mixed> $item */
  public function cancelReminder(array $item, string $reason): void
  {
    $queue = $this->bridge->queue();
    if ($queue === null) {
      return;
    }
    try {
      $queue->cancelByDedupeKey(self::reminderKey($item, CalendarStore::reminderChannel((string) ($item['recordatorio_canal'] ?? ($item['canal'] ?? 'email')))), $reason);
    } catch (\Throwable $exception) {
      error_log('[commercial-calendar] cancelar recordatorio: ' . $exception->getMessage());
    }
  }

  /** @param array<string,mixed> $item */
  private static function reminderKey(array $item, string $channel): string
  {
    return 'calendario:' . CalendarStore::REMINDERS . ':' . trim((string) ($item['id'] ?? '')) . ':recordatorio:' . $channel;
  }

  /**
   * @param array<int,string> $destinations
   * @param array<string,mixed> $meta
   */
  protected function sendEmail(array $destinations, string $subject, string $title, string $body, string $module, string $dedupe, array $meta): void
  {
    ['to' => $to, 'cc' => $cc] = self::addressing($destinations);
    $queue = $this->bridge->queue();
    if ($to === null || $queue === null) {
      return;
    }
    try {
      $queue->cancelByDedupeKey($dedupe, 'Cancelado por una notificacion mas reciente del calendario.');
      $queue->enqueueEmail([$to], $subject, EmailTemplate::render($title, $body), [
        'project_code' => self::PROJECT, 'source_module' => $module, 'created_by' => CalendarStore::ORIGIN, 'provider' => 'email_smtp', 'dedupe_key' => $dedupe, 'meta' => $meta + ['cc' => $cc],
        'payload' => ['cc' => $cc],
      ]);
    } catch (\Throwable $exception) {
      error_log('[commercial-calendar] correo ' . $module . ': ' . $exception->getMessage());
    }
  }

  /**
   * Un solo correo por aviso: el primero (el responsable del evento) como destinatario y los demás en copia (CC), sin
   * repetir ni correos inválidos. Igual que control-servicios-inmobiliarios/src/Modules/Calendar/CalendarMailer::addressing.
   * @param array<int,string> $destinations
   * @return array{to:?string,cc:array<int,string>}
   */
  public static function addressing(array $destinations): array
  {
    $unique = [];
    foreach ($destinations as $mail) {
      $mail = trim((string) $mail);
      if (filter_var($mail, FILTER_VALIDATE_EMAIL) && !isset($unique[strtolower($mail)])) {
        $unique[strtolower($mail)] = $mail;
      }
    }
    $list = array_values($unique);
    return ['to' => $list[0] ?? null, 'cc' => array_slice($list, 1)];
  }

  /**
   * Responsable más los funcionarios de "Notificar a" de la categoría (Configuración › Calendario comercial, compartido con
   * el panel administrativo) y los elegidos en el formulario, como en calendario/backend/helpers/email.php.
   * @param array<string,mixed> $event @return array<int,string>
   */
  private function withExtras(string $main, array $event): array
  {
    $emails = [$main];
    $extra = array_merge($this->store->categoryNotifyIds((int) ($event['id_categoria'] ?? 0)), is_array($event['notificar_funcionarios'] ?? null) ? $event['notificar_funcionarios'] : []);
    foreach (array_unique(array_map('strval', $extra)) as $id) {
      $emails[] = (string) ($this->store->employee((string) $id)['correo'] ?? '');
    }
    return $emails;
  }

  /** @param array<string,mixed> $event */
  private function categoryName(array $event): string
  {
    return (string) ($this->store->category((int) ($event['id_categoria'] ?? 0))['nombre'] ?? 'calendario');
  }

  /** @param array<string,mixed> $event */
  private function eventDetails(array $event): string
  {
    $location = trim((string) ($event['ubicacion'] ?? ''));
    return $this->row('Evento', (string) $event['titulo'])
      . $this->row('Inicio', self::humanDate((string) $event['fecha_inicio']))
      . $this->row('Fin', self::humanDate((string) $event['fecha_fin']))
      . ($location !== '' ? $this->row('Lugar', $location) : '');
  }

  /**
   * Detalle del evento para el funcionario: número, categoría, fechas, lugar, descripción y, si el evento es de una tarea,
   * de qué tarea se trata con su enlace. Con $employeeId (correo a una sola persona) el enlace es el individual firmado que
   * inicia su sesión; sin él (correo con copias), el que solo abre la tarea en el panel (AGENTS.md).
   * @param array<string,mixed> $event
   */
  private function staffDetails(array $event, int $eventId, ?string $employeeId, bool $withSchedule = true): string
  {
    $html = ($eventId > 0 ? $this->row('Número', '#' . $eventId) : '') . $this->row('Categoría', $this->categoryName($event))
      . ($withSchedule ? $this->eventDetails($event) : $this->row('Evento', (string) ($event['titulo'] ?? '')));
    $description = trim((string) ($event['descripcion'] ?? ''));
    if ($description !== '') {
      $html .= '<p style="margin:10px 0;"><strong>Descripción:</strong><br>' . nl2br(self::e($description)) . '</p>';
    }
    $pk = (int) ($event['id_ticket'] ?? 0);
    $ticket = $pk > 0 ? $this->store->ticket($pk) : null;
    if ($ticket === null) {
      return $html;
    }
    $topic = trim((string) ($ticket['tema_ayuda'] ?? ''));
    $html .= '<div style="margin:16px 0 0;padding:12px 14px;border-radius:12px;background:#F2F5FA;">'
      . $this->row('Tarea', '#' . $pk . ($topic !== '' ? ' · ' . $topic : ''));
    foreach (['Asunto' => 'asunto', 'Cliente' => 'solicitante', 'Inmueble' => 'inmueble', 'Dirección' => 'direccion'] as $label => $field) {
      $value = trim((string) ($ticket[$field] ?? ''));
      if ($value !== '') {
        $html .= $this->row($label, $value);
      }
    }
    $url = $employeeId !== null && trim($employeeId) !== '' ? StaffTaskLink::url($pk, $employeeId) : StaffTaskLink::openUrl($pk);
    return $html . $this->paragraph('<a style="' . self::ORANGE_LINK . '" href="' . self::e($url) . '">Ver la tarea</a>') . '</div>';
  }

  private function row(string $label, string $value): string
  {
    return '<p style="margin:10px 0;"><strong>' . self::e($label) . ':</strong> ' . self::e($value) . '</p>';
  }

  private function paragraph(string $html): string
  {
    return '<p style="margin:10px 0;">' . $html . '</p>';
  }

  private static function e(string $value): string
  {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
  }

  private static function humanDate(string $date): string
  {
    $ts = strtotime($date);
    return $ts > 0 ? str_replace(['am', 'pm'], ['a. m.', 'p. m.'], date('d/m/Y g:i a', $ts)) : $date;
  }

  private static function humanTime(string $date): string
  {
    $ts = strtotime($date);
    return $ts > 0 ? str_replace(['am', 'pm'], ['a. m.', 'p. m.'], date('g:i a', $ts)) : $date;
  }
}
