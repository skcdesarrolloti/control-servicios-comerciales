<?php

declare(strict_types=1);

namespace SCM\Commercial\OwnerNotices;

use SCM\Commercial\CommercialOwnerRequests;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Commercial\CommercialSettingsService;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\PropertyUpdateState;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Avisos a propietarios: cuando la actualización de un inmueble público está por vencer, se le pregunta al propietario si
 * sigue disponible y con las mismas condiciones, y queda registrado qué respondió y en qué terminó.
 *
 *  - Mercadeo aprueba cada mensaje antes de que salga (OwnerReportApprovals): ni la revisión automática ni «Avisar» le
 *    escriben al propietario; dejan el informe por aprobar. Al aprobarlo sale enseguida, y le llega la versión aprobada.
 *  - Días después de que salió, el inmueble queda por revisar (OwnerReportReviews).
 *  - Automático, desde bin/follow-up-worker.php en horario laboral: al entrar en alerta (plazos de Configuración › Inmuebles ›
 *    Actualizaciones). Los ya vencidos no salen solos: se avisan a mano desde Inmuebles › Avisos a propietarios.
 *  - Uno por propietario, inmueble y vencimiento (llave única de la tabla). Los inmuebles del mismo propietario y
 *    consultor/a van en un solo mensaje, y no se le escribe más de una vez cada MIN_DAYS días.
 *  - La respuesta no actualiza ni retira el inmueble: crea la solicitud del propietario, que el consultor/a atiende como
 *    las demás. El ciclo se cierra solo cuando el inmueble se actualiza (renovado) o deja de estar público (retirado).
 *
 * Se activa en Configuración › Seguimiento y calidad › Activación (ModuleActivation). En prueba, los automáticos son solo de
 * los inmuebles de esa persona y todos los mensajes, también los que se envían a mano, le llegan a ella y no al propietario.
 * Apagado no sale ningún mensaje, pero los avisos ya enviados se siguen viendo y el propietario todavía puede responderlos.
 * Reportes lee la tabla (backend: PromocionInmueble).
 */
final class OwnerNotices
{
  public const ACTION = 'propietario_avisar';
  /** Aprobar los informes y hacer su revisión: Mercadeo. */
  public const APPROVE = 'propietario_aprobar';
  public const TABLE = 'scm_owner_notices';
  /** Respuesta => [lo que ve el propietario, cómo queda en el panel, tipo de solicitud que crea]. */
  public const ANSWERS = [
    'igual' => ['Sigue disponible y todo está igual', 'Sigue disponible, todo igual', 'actualizacion'],
    'cambios' => ['Sigue disponible, pero algo cambió', 'Sigue disponible, con cambios', 'actualizacion'],
    'precio' => ['Quiero revisar el precio con un especialista', 'Quiere revisar el precio', 'precio'],
    'arrendado' => ['Ya se arrendó o se vendió', 'Ya se arrendó o se vendió', 'retirar'],
    'suspender' => ['Quiero suspender la promoción por un tiempo', 'Quiere suspender la promoción', 'retirar'],
    'retirar' => ['Ya no está disponible por otra razón', 'Ya no está disponible', 'retirar'],
    'llamar' => ['Prefiero que me llamen', 'Pide que lo llamen', 'actualizacion'],
  ];
  /** Con quién se arrendó o se vendió. */
  public const HOW = ['directo' => 'Directamente, sin inmobiliaria', 'otra' => 'Con otra inmobiliaria', 'skc' => 'Con SKC SuCasa'];
  public const RATINGS = [5 => 'Excelente', 4 => 'Buena', 3 => 'Regular', 2 => 'Deficiente', 1 => 'Muy deficiente'];
  /** Hasta esta nota se avisa para recuperar al propietario. */
  public const LOW_RATING = 2;
  public const EVENT_UNHAPPY = 'propietario_inconforme';
  public const GROUPS = ['por_aprobar' => 'Por aprobar', 'por_revisar' => 'Por revisar', 'respondieron' => 'Respondieron', 'por_llamar' => 'Por llamar', 'esperando' => 'Esperando respuesta', 'sin_avisar' => 'Sin avisar', 'terminados' => 'Terminados'];
  /** Días sin respuesta para enviarle un recordatorio. */
  public const REMIND_DAYS = 3;
  /** Días sin respuesta para que pase a Por llamar. */
  public const WAIT_DAYS = 6;
  /** A un mismo propietario, un mensaje automático cada tantos días. */
  public const MIN_DAYS = 3;
  public const INTEREST_DAYS = 90;
  public const MAX_DETAIL = 600;
  /** Los terminados se ven este tiempo. */
  private const HISTORY_DAYS = 90;

  private string $table;
  /** Persona de la prueba; '' si está activo o apagado. */
  private string $only;
  private bool $off;
  private bool $ready = false;
  /** @var array<string,array{alerta:int,vencido:int}> */
  private array $limits;
  private OwnerNoticeMessenger $messenger;
  /** @var callable(list<int>):void */
  private $requested;
  private ?OwnerReportBuilder $reports = null;
  private OwnerReportApprovals $approvals;
  private OwnerReportReviews $reviews;
  private OwnerReportNotifier $notifier;
  /** @var (callable(array<string,mixed>):void)|null */
  private $unhappy = null;

  /** @param (callable(list<int>):void)|null $requested Avisa al consultor/a de las solicitudes que creó la respuesta. */
  public function __construct(private Database $db, Settings $settings, ?OwnerNoticeMessenger $messenger = null, ?callable $requested = null, ?string $only = null, ?OwnerReportNotifier $notifier = null)
  {
    $only ??= ModuleActivation::scope($settings, ModuleActivation::OWNERS);
    $this->off = $only === ModuleActivation::OFF;
    $this->only = $this->off ? '' : $only;
    $this->table = $db->table(self::TABLE);
    $this->limits = CommercialSettingsService::propertyUpdateLimits($settings);
    $this->messenger = $messenger ?? new OwnerNoticeMessenger($db);
    $this->approvals = new OwnerReportApprovals($db, $this->trialFlag());
    $this->reviews = new OwnerReportReviews($db, $this->trialFlag(), OwnerReportReviews::days($settings));
    $this->notifier = $notifier ?? new OwnerReportNotifier($db, $settings);
    $this->requested = $requested ?? static fn(array $ids): array => (new \SCM\Commercial\CommercialOwnerRequestNotifier($db, $settings))->createdTogether($ids);
  }

  /**
   * Con el informe de promoción en cada aviso. Sin esto (listados, conteos, pruebas) no se consulta Reportes.
   * @param (callable(array<string,mixed>):void)|null $unhappy Avisa que un propietario calificó mal la gestión.
   */
  public function withReports(OwnerReportBuilder $reports, ?callable $unhappy = null): self
  {
    $this->reports = $reports;
    $this->unhappy = $unhappy ?? $this->unhappy;
    return $this;
  }

  /** @param callable(array<string,mixed>):void $unhappy */
  public function onUnhappy(callable $unhappy): self
  {
    $this->unhappy = $unhappy;
    return $this;
  }

  public function isTrial(): bool
  {
    return $this->only !== '';
  }

  public function isOff(): bool
  {
    return $this->off;
  }

  /** Nombre de quien recibe los mensajes durante la prueba. */
  public function trialName(): string
  {
    return trim((string) ($this->employee($this->only)['nombre'] ?? '')) ?: 'la persona de la prueba';
  }

  // ---------------------------------------------------------------- Envío

  /**
   * Revisión automática: cierra los ciclos que terminaron, deja por aprobar los inmuebles que entraron en alerta, envía lo
   * aprobado que no alcanzó a salir, les recuerda a los que no han respondido y crea las revisiones. Sin las cifras de
   * Reportes no se prepara ni sale ningún informe: se intenta en la próxima corrida.
   * @return array{por_aprobar:int,mensajes:int,recordatorios:int,revisiones:int}
   */
  public function run(int $now): array
  {
    $this->settle($now);
    $this->tidy($now);
    // Lo ya enviado se revisa aunque los avisos se hayan apagado.
    $out = ['por_aprobar' => 0, 'mensajes' => 0, 'recordatorios' => 0, 'revisiones' => 0];
    try {
      $out['revisiones'] = $this->reviews->create($this->table, $this->approvals->approvers(), $now);
    } catch (\Throwable $exception) {
      // Sin saber si el mensaje salió no se crea ninguna: se intenta en la próxima corrida.
      error_log('[avisos-propietario:revisiones] ' . $exception->getMessage());
    }
    if (!$this->off) {
      $open = $this->approvals->open();
      $known = array_fill_keys(array_map(static fn(array $row): string => self::cycle($row), $open), true);
      $due = array_filter(array_merge(...$this->due($now)), static fn(array $row): bool => !isset($known[self::cycle($row)]));
      $approved = array_filter($open, static fn(array $row): bool => $row['estado'] === OwnerReportApprovals::APPROVED);
      try {
        if ($due !== [] || $approved !== []) $this->reports?->ready($now);
        foreach ($due as $row) $out['por_aprobar'] += (int) $this->prepare($row, $now);
        $out['mensajes'] = $this->dispatch($approved, $now);
      } catch (\Throwable $exception) {
        error_log('[avisos-propietario] No se prepara nada sin las cifras: ' . $exception->getMessage());
      }
      $out['recordatorios'] = $this->remind($now);
    }
    $this->digest($now);
    return $out;
  }

  /** @param array<string,mixed> $row */
  private static function cycle(array $row): string
  {
    return $row['id_propietario'] . '|' . $row['codigo'] . '|' . $row['base'];
  }

  /** @param array<string,mixed> $row */
  private function prepare(array $row, int $now): bool
  {
    try {
      $this->approvals->request($row, $this->reports?->build((string) $row['codigo'], $now), '', $now);
      return true;
    } catch (\Throwable $exception) {
      error_log('[avisos-propietario:informe] #' . $row['codigo'] . ' ' . $exception->getMessage());
      return false;
    }
  }

  /** Lo aprobado que no alcanzó a salir (la cola no respondía). @param array<array<string,mixed>> $approved */
  private function dispatch(array $approved, int $now): int
  {
    $sent = 0;
    $batches = [];
    foreach ($approved as $row) $batches[$row['id_propietario'] . '|' . $row['id_empleado']] ??= $row;
    foreach ($batches as $row) {
      try {
        $batch = $this->refresh($row, $now);
        // Si algún informe cambió después de aprobarlo, el mensaje vuelve completo a Por aprobar.
        if ($batch['cambio']) {
          foreach ($this->approvals->batch($row) as $other) $this->approvals->renew($other, self::report($other), (string) $other['huella'], $now);
          continue;
        }
        if ($batch['items'] === []) continue;
        $this->deliver($batch['items'], $now);
        $sent++;
      } catch (\Throwable $exception) {
        error_log('[avisos-propietario] ' . $exception->getMessage());
      }
    }
    return $sent;
  }

  /** Un correo al día a quien aprueba, si hay algo por aprobar o por revisar. */
  private function digest(int $now): void
  {
    try {
      $names = fn(array $rows): array => $rows === [] ? [] : $this->properties($this->in(count($rows)), array_column($rows, 'codigo'), false);
      $approve = array_values(array_filter($this->off ? [] : $this->approvals->open(), static fn(array $row): bool => $row['estado'] === OwnerReportApprovals::PENDING));
      $review = array_values(array_filter($this->reviews->pending(), static fn(array $row): bool => (int) $row['vence'] <= $now));
      if ($approve === [] && $review === []) return;
      $data = $names(array_merge($approve, $review));
      $with = static fn(array $row): array => $row + ($data[$row['codigo']] ?? []);
      $this->notifier->digest(array_map($with, $approve), array_map($with, $review), $this->isTrial() ? $this->employee($this->only) : null, $now);
    } catch (\Throwable $exception) {
      error_log('[avisos-propietario:resumen] ' . $exception->getMessage());
    }
  }

  // ---------------------------------------------------------- Aprobación

  /**
   * Anula lo que ya no hay que enviar y cancela las revisiones que perdieron sentido: el inmueble se actualizó, salió de
   * promoción, cambió de propietario o él pidió no recibir más avisos.
   */
  private function tidy(int $now): void
  {
    $open = $this->approvals->open();
    $reviews = $this->reviews->pending();
    if ($open === [] && $reviews === []) return;
    $data = [];
    foreach (array_chunk(array_values(array_unique(array_map('strval', array_merge(array_column($open, 'codigo'), array_column($reviews, 'codigo'))))), 300) as $chunk) $data += $this->properties($this->in(count($chunk)), $chunk) + $this->properties($this->in(count($chunk)), $chunk, false);
    $rules = $this->rules();
    foreach ($open as $row) {
      $property = $data[$row['codigo']] ?? null;
      $reason = $this->gone($row, $property) ?: ($property['base'] > (int) $row['base'] || $property['estado_plazo'] === 'ok' ? 'El inmueble ya está al día' : $this->blocked($property, $rules));
      if ($reason !== '') $this->approvals->void($row, $reason, $now);
    }
    foreach ($reviews as $row) {
      $property = $data[$row['codigo']] ?? null;
      $reason = $this->gone($row, $property) ?: (isset($rules['baja'][(string) $row['id_propietario']]) || (!self::allows((array) $property, 'email') && !self::allows((array) $property, 'whatsapp')) ? 'El propietario pidió no recibir más avisos' : '');
      if ($reason !== '') $this->reviews->cancel((int) $row['id'], $reason, $now);
    }
  }

  /** Por qué el inmueble ya no se promociona para ese propietario; '' si sigue igual. @param array<string,mixed> $row @param array<string,mixed>|null $property */
  private function gone(array $row, ?array $property): string
  {
    if ($property === null) return 'El inmueble ya no tiene ficha';
    if (!in_array(trim((string) $property['estado']), CommercialPropertiesRepository::STATUSES_PUBLIC, true)) return 'El inmueble ya no está público (' . (trim((string) $property['estado']) ?: 'sin estado') . ')';
    return $property['id_propietario'] !== (string) $row['id_propietario'] ? 'El inmueble cambió de propietario' : '';
  }

  /** @return array{avisado:array<string,true>,solicitud:array<string,true>,baja:array<string,true>} */
  private function rules(): array
  {
    return ['avisado' => $this->notified(), 'solicitud' => $this->requestedCodes(), 'baja' => $this->optedOut()];
  }

  /**
   * Por qué no se le puede escribir a ese propietario; '' si se puede.
   * @param array<string,mixed> $row @param array{avisado:array<string,true>,solicitud:array<string,true>,baja:array<string,true>} $rules
   */
  private function blocked(array $row, array $rules): string
  {
    return match (true) {
      isset($rules['avisado'][self::cycle($row)]) => 'Al propietario ya se le avisó por este vencimiento. Si no respondió, llámalo y registra lo que diga.',
      isset($rules['solicitud'][(string) $row['codigo']]) => 'El propietario ya tiene una solicitud pendiente de este inmueble: atiéndela en Solicitudes del propietario.',
      isset($rules['baja'][(string) $row['id_propietario']]) => 'El propietario pidió no recibir estos avisos: llámalo.',
      !$this->reachable($row) => 'El propietario no tiene un correo ni un celular al que se le pueda escribir. Revisa su ficha.',
      default => '',
    };
  }

  /**
   * El mensaje completo (los inmuebles del mismo propietario y consultor/a en ese estado) con el informe de hoy: lo que
   * cambió queda con una versión nueva y lo que ya no se puede enviar se anula.
   * @param array<string,mixed> $row Una de sus filas.
   * @return array{items:list<array<string,mixed>>,cambio:bool,huella:string} items: el inmueble con su «aprobacion».
   */
  private function refresh(array $row, int $now): array
  {
    $this->tidy($now);
    $this->ready($now);
    $rows = $this->approvals->batch($row);
    $data = $rows === [] ? [] : $this->properties($this->in(count($rows)), array_column($rows, 'codigo'));
    $items = [];
    $changed = false;
    foreach ($rows as $approval) {
      $property = $data[$approval['codigo']] ?? null;
      if ($property === null) continue;
      $report = $this->reports?->build((string) $approval['codigo'], $now);
      $fingerprint = OwnerReport::fingerprint($report, $property);
      if ($fingerprint !== $approval['huella']) {
        $this->approvals->renew($approval, $report, $fingerprint, $now);
        $approval = $this->approvals->find((int) $approval['id']) ?? $approval;
        $changed = true;
      }
      $items[] = ['informe' => self::report($approval), 'aprobacion' => $approval] + $property;
    }
    return ['items' => $items, 'cambio' => $changed, 'huella' => sha1(implode('|', array_map(static fn(array $item): string => $item['aprobacion']['id'] . ':' . $item['aprobacion']['huella'], $items)))];
  }

  private function ready(int $now): void
  {
    try {
      $this->reports?->ready($now);
    } catch (\RuntimeException $exception) {
      throw new \InvalidArgumentException($exception->getMessage());
    }
  }

  /** La fila por aprobar; explica qué pasó si ya no lo está. @return array<string,mixed> */
  private function awaiting(int $id, int $now): array
  {
    if ($this->off) throw new \InvalidArgumentException('Los avisos a propietarios están apagados en Configuración.');
    $this->ensureTable();
    $this->settle($now);
    $this->tidy($now);
    $row = $this->approvals->find($id);
    if ($row === null) throw new \InvalidArgumentException('No se encontró el informe.');
    if ($row['estado'] === OwnerReportApprovals::PENDING) return $row;
    throw new \InvalidArgumentException(match ($row['estado']) {
      OwnerReportApprovals::VOID => 'Ya no hay que enviarlo. ' . $row['motivo'] . (str_ends_with((string) $row['motivo'], '.') ? '' : '.'),
      OwnerReportApprovals::RETURNED => 'Este informe ya se devolvió.',
      default => 'Este informe ya lo aprobó ' . (trim((string) ($this->employee((string) $row['decidido_por'])['nombre'] ?? '')) ?: 'otra persona') . '.',
    });
  }

  /**
   * Lo que se va a aprobar, con las cifras de este momento.
   * @return array{items:list<array<string,mixed>>,huella:string,propietario:string,canales:list<string>,consultor:string}
   */
  public function review(int $id, int $now): array
  {
    $batch = $this->refresh($this->awaiting($id, $now), $now);
    if ($batch['items'] === []) throw new \InvalidArgumentException('Ya no hay nada que aprobar para este propietario.');
    $first = $batch['items'][0];
    $to = $this->destination($first);
    return ['items' => $batch['items'], 'huella' => $batch['huella'], 'propietario' => trim((string) ($first['propietario_nombre'] ?? '')) ?: 'Sin nombre', 'consultor' => trim((string) ($this->employee($first['id_funcionario'])['nombre'] ?? '')),
      'canales' => array_keys(array_filter(['correo' => $to['correo'] !== '', 'WhatsApp' => \SCM\Commercial\Calls\CommercialCallsNotifier::phone($to['celular'], $to['indicativo'] ?: '57') !== '']))];
  }

  /**
   * Aprueba el mensaje y lo envía. Solo vale para lo que la persona vio: si algo cambió mientras tanto, hay que mirarlo otra vez.
   * @return array{message:string}
   */
  public function approve(int $id, string $fingerprint, string $by, int $now): array
  {
    $batch = $this->refresh($this->awaiting($id, $now), $now);
    if ($batch['items'] === []) throw new \InvalidArgumentException('Ya no hay nada que aprobar para este propietario.');
    if (!hash_equals($batch['huella'], $fingerprint)) throw new \InvalidArgumentException('El informe cambió mientras lo revisabas. Ábrelo de nuevo, mira cómo quedó y apruébalo.');
    foreach ($batch['items'] as $item) {
      if (!$this->approvals->decide($item['aprobacion'], OwnerReportApprovals::APPROVED, $by, '', $now)) throw new \InvalidArgumentException('Otra persona ya respondió este informe.');
    }
    try {
      $sent = $this->deliver($batch['items'], $now);
    } catch (\RuntimeException $exception) {
      error_log('[avisos-propietario:aprobado] ' . $exception->getMessage());
      return ['message' => 'Quedó aprobado, pero no se pudo enviar todavía. Se intenta solo en unos minutos.'];
    }
    $channels = implode(' y ', array_keys(array_filter(['correo' => $sent['correo'], 'WhatsApp' => $sent['whatsapp']])));
    return ['message' => $this->isTrial() ? 'Aprobado. Prueba enviada por ' . $channels . ' a ' . $this->trialName() . '. Al propietario no se le envió nada.' : 'Aprobado y enviado al propietario por ' . $channels . '.'];
  }

  /** Devuelve el mensaje sin enviarlo; el consultor/a corrige y lo pide de nuevo. @return array{message:string} */
  public function giveBack(int $id, string $reason, string $by, int $now): array
  {
    $reason = mb_substr(trim(strip_tags($reason)), 0, self::MAX_DETAIL, 'UTF-8');
    if (mb_strlen($reason, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe qué hay que corregir.');
    $row = $this->awaiting($id, $now);
    $returned = [];
    foreach ($this->approvals->batch($row) as $approval) if ($this->approvals->decide($approval, OwnerReportApprovals::RETURNED, $by, $reason, $now)) $returned[] = $approval;
    if ($returned === []) throw new \InvalidArgumentException('Otra persona ya respondió este informe.');
    try {
      $data = $this->properties($this->in(count($returned)), array_column($returned, 'codigo'));
      $this->notifier->returned(array_map(static fn(array $item): array => $item + ($data[$item['codigo']] ?? []), $returned), $reason, $this->employee($this->isTrial() ? $this->only : (string) $row['id_empleado']), (string) ($this->employee($by)['nombre'] ?? ''), $this->isTrial(), $now);
    } catch (\Throwable $exception) {
      error_log('[avisos-propietario:devuelto] ' . $exception->getMessage());
    }
    return ['message' => 'Devuelto. No se le escribió al propietario y le avisamos al consultor/a.'];
  }

  // ------------------------------------------------------------ Revisión

  /**
   * La revisión de un inmueble: lo que se le dijo al propietario frente a lo de hoy.
   * @return array{titulo:string,fila:array<string,mixed>,antes:array<string,mixed>|null,hoy:array<string,mixed>|null,aviso:array<string,mixed>}
   */
  public function followUp(int $id, int $now): array
  {
    $row = $this->pendingReview($id, $now);
    $property = $this->properties($this->in(1), [$row['codigo']], false)[$row['codigo']] ?? [];
    $notice = $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE id = ?", [(int) $row['id_aviso']]) ?? [];
    $today = null;
    try {
      $today = $this->reports?->build((string) $row['codigo'], $now);
    } catch (\Throwable $exception) {
      error_log('[avisos-propietario:revision] ' . $exception->getMessage());
    }
    return ['titulo' => '#' . $row['codigo'] . ' · ' . OwnerNoticeMessenger::name($property), 'fila' => $row, 'antes' => self::report($notice), 'hoy' => $today, 'aviso' => $notice];
  }

  /** @return array{message:string} */
  public function finishFollowUp(int $id, string $result, string $note, string $by, int $now): array
  {
    $row = $this->pendingReview($id, $now);
    if (!isset(OwnerReportReviews::RESULTS[$result])) throw new \InvalidArgumentException('Elige qué se va a hacer.');
    $note = mb_substr(trim(strip_tags($note)), 0, self::MAX_DETAIL, 'UTF-8');
    if ($result === 'otro' && mb_strlen($note, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe qué se va a hacer.');
    if (!$this->reviews->finish($id, $result, $note, $by, $now)) throw new \InvalidArgumentException('Otra persona ya hizo esta revisión.');
    if ((int) $row['prueba'] === 0) $this->log((string) $row['codigo'], 'Revisión después del informe al propietario: ' . mb_strtolower(OwnerReportReviews::RESULTS[$result], 'UTF-8') . '.' . ($note !== '' ? ' ' . $note : ''), trim((string) ($this->employee($by)['nombre'] ?? '')), $by, $now);
    return ['message' => 'Revisión guardada en el historial del inmueble.'];
  }

  /** @return array<string,mixed> */
  private function pendingReview(int $id, int $now): array
  {
    $this->ensureTable();
    $this->tidy($now);
    $row = $this->reviews->find($id);
    if ($row === null) throw new \InvalidArgumentException('No se encontró la revisión.');
    if ($row['estado'] === OwnerReportReviews::PENDING) return $row;
    throw new \InvalidArgumentException($row['estado'] === OwnerReportReviews::DONE ? 'Esta revisión ya se hizo.' : 'Esta revisión se canceló: ' . mb_strtolower((string) $row['motivo'], 'UTF-8') . '.');
  }

  /** Un solo recordatorio a quien no ha respondido, con el mismo enlace y el mismo informe. */
  private function remind(int $now): int
  {
    $groups = [];
    foreach ($this->db->getResults("SELECT * FROM `{$this->table()}` WHERE prueba = ? AND cerrado = 0 AND recordado = 0 AND enviado <= ? AND enviado > ? ORDER BY id", [$this->trialFlag(), $now - self::REMIND_DAYS * 86400, $now - self::WAIT_DAYS * 86400]) as $row) $groups[(int) $row['grupo']][] = $row;
    $sent = 0;
    $stopped = $this->optedOut();
    foreach ($groups as $group => $rows) {
      // Con uno respondido ya nos contestó: no se le insiste por los demás.
      if ((int) $this->db->getVar("SELECT COUNT(*) FROM `{$this->table}` WHERE grupo = ? AND respondido > 0", [$group]) > 0 || isset($stopped[(string) $rows[0]['id_propietario']])) continue;
      $data = $this->properties($this->in(count($rows)), array_column($rows, 'codigo'));
      $properties = [];
      foreach ($rows as $row) if (isset($data[$row['codigo']])) $properties[] = ['vence' => (int) $row['vence'], 'informe' => self::report($row)] + $data[$row['codigo']];
      if ($properties === []) continue;
      // Primero queda anotado: dos corridas a la vez no lo envían dos veces.
      if ($this->db->update($this->table, ['recordado' => $now], ['grupo' => $group, 'recordado' => 0]) === 0) continue;
      try {
        $result = $this->messenger->send($group, $this->withInterest($properties, $now), $this->destination($properties[0]), $this->employee((string) $properties[0]['id_funcionario']), $this->isTrial(), $now, true);
        if ($result['correo'] || $result['whatsapp']) $sent++;
      } catch (\Throwable $exception) {
        error_log('[avisos-propietario:recordatorio] ' . $exception->getMessage());
      }
    }
    return $sent;
  }

  /**
   * Lo que saldría ahora, por mensaje (propietario y consultor/a), sin guardar ni enviar.
   * @return list<list<array<string,mixed>>>
   */
  public function due(int $now): array
  {
    $this->ensureTable();
    if ($this->off) return [];
    $alert = array_filter($this->properties(PropertyUpdateState::stateSql('alerta', $this->limits, $now)), fn(array $row): bool => $row['estado_plazo'] === 'alerta' && ($this->only === '' || $row['id_funcionario'] === $this->only));
    if ($alert === []) return [];
    $done = $this->notified();
    $asked = $this->requestedCodes();
    $stopped = $this->optedOut();
    $recent = [];
    foreach ($this->db->getResults("SELECT DISTINCT id_propietario, id_empleado FROM `{$this->table}` WHERE prueba = ? AND enviado > ?", [$this->trialFlag(), $now - self::MIN_DAYS * 86400]) as $row) {
      $recent[$row['id_propietario'] . '|' . $row['id_empleado']] = true;
    }
    $groups = [];
    foreach ($alert as $row) {
      $key = $row['id_propietario'] . '|' . $row['id_funcionario'];
      if (isset($done[$row['id_propietario'] . '|' . $row['codigo'] . '|' . $row['base']]) || isset($asked[$row['codigo']]) || isset($stopped[$row['id_propietario']]) || isset($recent[$key]) || !$this->reachable($row)) continue;
      $groups[$key][] = $row;
    }
    return array_values($groups);
  }

  /**
   * «Avisar», a mano, de un inmueble por vencer o vencido: queda por aprobar, con las mismas reglas.
   * @return array{message:string}
   */
  public function requestApproval(string $code, string $employee, bool $team, int $now): array
  {
    if ($this->off) throw new \InvalidArgumentException('Los avisos a propietarios están apagados en Configuración.');
    $this->ensureTable();
    $this->settle($now);
    $this->tidy($now);
    $row = $this->properties('TRIM(CAST(i.`codigo` AS CHAR)) = ?', [trim($code)])[trim($code)] ?? null;
    if ($row === null) throw new \InvalidArgumentException('El inmueble #' . $code . ' no está público.');
    $this->assertScope($row['id_funcionario'], $employee, $team);
    if ($row['estado_plazo'] === 'ok') throw new \InvalidArgumentException('El inmueble #' . $code . ' está al día: todavía no hay que confirmarlo.');
    if (($reason = $this->blocked($row, $this->rules())) !== '') throw new \InvalidArgumentException($reason);
    $state = (string) ($this->approvals->of($row)['estado'] ?? '');
    if ($state === OwnerReportApprovals::PENDING) throw new \InvalidArgumentException('Este informe ya está por aprobar.');
    if ($state === OwnerReportApprovals::APPROVED) throw new \InvalidArgumentException('Este informe ya está aprobado y sale en unos minutos.');
    $this->ready($now);
    $this->approvals->request($row, $this->reports?->build((string) $row['codigo'], $now), $employee, $now);
    return ['message' => 'El informe del inmueble #' . $code . ' quedó por aprobar. Cuando lo aprueben le llega al propietario.'];
  }

  /**
   * @param list<array<string,mixed>> $properties Del mismo propietario y consultor/a, con su «informe» aprobado y su «aprobacion».
   * @return array{correo:bool,whatsapp:bool}
   */
  private function deliver(array $properties, int $now): array
  {
    $first = $properties[0];
    $group = 0;
    $saved = [];
    // Primero queda la fila: la llave única impide que dos corridas le escriban dos veces.
    foreach ($properties as $row) {
      try {
        $this->db->insert($this->table, ['informe' => $row['informe'] === null ? '' : (string) json_encode($row['informe'], JSON_UNESCAPED_UNICODE), 'grupo' => $group, 'codigo' => $row['codigo'], 'id_propietario' => $row['id_propietario'], 'base' => $row['base'], 'vence' => $row['vence'],
          'id_empleado' => $row['id_funcionario'], 'prueba' => $this->trialFlag(), 'enviado_por' => $row['aprobacion']['pedido_por'], 'enviado' => $now]);
      } catch (\PDOException $exception) {
        if (!in_array((string) $exception->getCode(), ['23000', '19'], true)) throw $exception;
        continue;
      }
      if ($group === 0) {
        $group = (int) $this->db->lastInsertId();
        $this->db->update($this->table, ['grupo' => $group], ['id' => $group]);
      }
      $saved[] = $row;
    }
    if ($saved === []) throw new \InvalidArgumentException('Al propietario ya se le avisó por este vencimiento.');

    $sent = ['correo' => false, 'whatsapp' => false];
    try {
      $sent = $this->messenger->send($group, $this->withInterest($saved, $now), $this->destination($first), $this->employee($first['id_funcionario']), $this->isTrial(), $now);
    } finally {
      // Si no salió por ningún canal no cuenta como avisado: se intenta en la próxima corrida.
      if (!$sent['correo'] && !$sent['whatsapp']) $this->db->delete($this->table, ['grupo' => $group]);
    }
    if (!$sent['correo'] && !$sent['whatsapp']) throw new \RuntimeException('No se pudo enviar el aviso. Intenta de nuevo en unos minutos.');
    $this->db->update($this->table, ['correo' => (int) $sent['correo'], 'whatsapp' => (int) $sent['whatsapp']], ['grupo' => $group]);
    $this->approvals->sent(array_map(static fn(array $row): int => (int) $row['aprobacion']['id'], $saved), $group, $now);
    return $sent;
  }

  /** El informe que se envió con un aviso. @param array<string,mixed> $row @return array<string,mixed>|null */
  public static function report(array $row): ?array
  {
    $report = json_decode((string) ($row['informe'] ?? ''), true);
    return is_array($report) && ($report['v'] ?? 0) === OwnerReport::VERSION ? $report : null;
  }

  /**
   * El informe de un inmueble para verlo en el panel: el que se envió o, si no se ha avisado, el que saldría hoy.
   * @return array{titulo:string,precio:string,informe:array<string,mixed>,enviado:int,consultor:string}
   */
  public function preview(string $code, string $employee, bool $team, int $now): array
  {
    $this->ensureTable();
    $code = trim($code);
    $row = $this->properties('TRIM(CAST(i.`codigo` AS CHAR)) = ?', [$code], false)[$code] ?? null;
    if ($row === null) throw new \InvalidArgumentException('No se encontró el inmueble #' . $code . '.');
    $this->assertScope($row['id_funcionario'], $employee, $team);
    $notice = $this->db->getRow("SELECT * FROM `{$this->table}` WHERE codigo = ? AND prueba = ? AND base = ? ORDER BY id DESC LIMIT 1", [$code, $this->trialFlag(), $row['base']]);
    $report = $notice !== null ? self::report($notice) : null;
    $sent = $report !== null ? (int) $notice['enviado'] : 0;
    if ($report === null) {
      if ($this->reports === null) throw new \InvalidArgumentException('No se pudo armar el informe.');
      try {
        $report = $this->reports->build($code, $now);
      } catch (\RuntimeException $exception) {
        throw new \InvalidArgumentException($exception->getMessage());
      }
    }
    if ($report === null) throw new \InvalidArgumentException('Reportes todavía no tiene cifras del inmueble #' . $code . '.');
    return ['titulo' => '#' . $code . ' · ' . OwnerNoticeMessenger::name($row), 'precio' => OwnerNoticeMessenger::price($row), 'informe' => $report, 'enviado' => $sent, 'consultor' => $this->consultant($row)];
  }

  /** A quién se le escribe: el propietario por los canales que permite o, en la prueba, esa persona. @param array<string,mixed> $row @return array{nombre:string,correo:string,celular:string,indicativo:string} */
  private function destination(array $row): array
  {
    if ($this->isTrial()) {
      $person = $this->employee($this->only);
      return ['nombre' => trim((string) ($person['nombre'] ?? '')), 'correo' => self::email($person['correo'] ?? ''), 'celular' => trim((string) ($person['celular'] ?? '')), 'indicativo' => '57'];
    }
    return [
      'nombre' => trim((string) ($row['propietario_nombre'] ?? '')),
      'correo' => self::allows($row, 'email') ? self::email($row['propietario_correo'] ?? '') : '',
      'celular' => self::allows($row, 'whatsapp') ? trim((string) ($row['propietario_celular'] ?? '')) : '',
      'indicativo' => (string) preg_replace('/\D+/', '', (string) ($row['indicativo'] ?? '')),
    ];
  }

  /** Ni bloqueó el canal ni dijo en sus preferencias que no quiere avisos por ahí. @param array<string,mixed> $row */
  private static function allows(array $row, string $channel): bool
  {
    return (int) ($row['bloqueo_' . $channel] ?? 0) !== 1 && (string) ($row['permite_aviso_' . $channel] ?? '1') !== '0';
  }

  private static function email(mixed $value): string
  {
    $value = trim((string) $value);
    return filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? $value : '';
  }

  /** @param array<string,mixed> $row */
  private function reachable(array $row): bool
  {
    $to = $this->destination($row);
    return $to['correo'] !== '' || \SCM\Commercial\Calls\CommercialCallsNotifier::phone($to['celular'], $to['indicativo'] ?: '57') !== '';
  }

  // ------------------------------------------------------------ Respuesta

  /**
   * Los inmuebles de un envío, para la página del propietario; [] si no existe.
   * @return list<array<string,mixed>> Con «abierto»: si todavía se puede responder.
   */
  public function open(int $group, int $now): array
  {
    $this->ensureTable();
    $this->settle($now);
    $rows = $this->db->getResults("SELECT * FROM `{$this->table}` WHERE grupo = ? ORDER BY id", [$group]);
    $data = $rows === [] ? [] : $this->properties($this->in(count($rows)), array_column($rows, 'codigo'));
    return array_map(static fn(array $row): array => $row + ($data[$row['codigo']] ?? []) + ['abierto' => (int) $row['respondido'] === 0 && (int) $row['cerrado'] === 0 && isset($data[$row['codigo']])], $rows);
  }

  /**
   * Lo que respondió el propietario desde su enlace, una sola vez por inmueble.
   * @param array<string,mixed> $answers codigo => [respuesta, detalle, precio, como]
   * @param int $rating De 1 a 5 cómo califica la gestión; 0 si no la calificó.
   * @return int Cuántos inmuebles respondió.
   */
  public function answer(int $group, array $answers, bool $stop, int $now, int $rating = 0, string $comment = ''): int
  {
    $rating = isset(self::RATINGS[$rating]) ? $rating : 0;
    $comment = mb_substr(trim(strip_tags($comment)), 0, self::MAX_DETAIL, 'UTF-8');
    $rows = array_filter($this->open($group, $now), static fn(array $row): bool => $row['abierto']);
    $values = [];
    foreach ($rows as $row) {
      $sent = is_array($answers[$row['codigo']] ?? null) ? $answers[$row['codigo']] : [];
      if (trim((string) (is_scalar($sent['respuesta'] ?? null) ? $sent['respuesta'] : '')) === '') continue;
      $values[(int) $row['id']] = self::clean($sent, (string) $row['codigo'], count($rows) > 1);
    }
    if ($values === [] && !$stop && $rating === 0) throw new \InvalidArgumentException('Elija una respuesta antes de enviar.');
    $pdo = $this->db->pdo();
    $requests = [];
    $pdo->beginTransaction();
    try {
      foreach ($rows as $row) {
        $value = $values[(int) $row['id']] ?? null;
        if ($value === null) continue;
        $this->store($row, $value, '', $now);
        if ((int) $row['prueba'] === 1) continue;
        $request = $this->request($row, $value, $now);
        $this->db->update($this->table, ['id_solicitud' => $request], ['id' => (int) $row['id']]);
        $this->history($row, $value, trim((string) ($row['propietario_nombre'] ?? '')), '', $now);
        $requests[] = $request;
      }
      if ($stop) $this->db->update($this->table, ['baja' => $now], ['grupo' => $group]);
      // La nota es de la gestión, no de un inmueble: se guarda una vez por envío y vale la primera.
      $rated = $rating > 0 && $this->db->update($this->table, ['nota' => $rating, 'comentario' => $comment], ['id' => $group, 'nota' => 0]) === 1;
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
    if ($rated && $rating <= self::LOW_RATING && $this->unhappy !== null) {
      try {
        $first = $this->open($group, $now)[0] ?? [];
        ($this->unhappy)(['grupo' => $group, 'nota' => $rating, 'comentario' => $comment, 'prueba' => $this->isTrial() || (int) ($first['prueba'] ?? 0) === 1, 'persona' => $this->employee($this->only), 'fila' => $first]);
      } catch (\Throwable $exception) {
        error_log('[avisos-propietario:calificacion] ' . $exception->getMessage());
      }
    }
    if ($requests !== []) {
      try {
        ($this->requested)($requests);
      } catch (\Throwable $exception) {
        error_log('[avisos-propietario:respuesta] ' . $exception->getMessage());
      }
    }
    return count($values);
  }

  /**
   * El consultor/a registra lo que el propietario le dijo por teléfono o en persona. No crea solicitud: la atiende él mismo.
   * @param array<string,mixed> $input respuesta, detalle, precio
   * @return array{message:string}
   */
  public function register(int $id, array $input, string $employee, bool $team, int $now): array
  {
    $this->ensureTable();
    $this->settle($now);
    $row = $this->db->getRow("SELECT * FROM `{$this->table}` WHERE id = ?", [$id]);
    if ($row === null) throw new \InvalidArgumentException('No se encontró el aviso.');
    $this->assertScope((string) $row['id_empleado'], $employee, $team, (string) $row['codigo']);
    if ((int) $row['cerrado'] > 0) throw new \InvalidArgumentException('Este aviso ya terminó.');
    if ((int) $row['respondido'] > 0) throw new \InvalidArgumentException('El propietario ya había respondido el ' . date('d/m/Y', (int) $row['respondido']) . '.');
    $value = self::clean($input, (string) $row['codigo'], false);
    if ($value['respuesta'] === 'llamar') throw new \InvalidArgumentException('Elige qué dijo el propietario cuando lo contactaste.');
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $this->store($row, $value, $employee, $now);
      if ((int) $row['prueba'] === 0) $this->history($row, $value, trim((string) ($this->employee($employee)['nombre'] ?? '')), $employee, $now);
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
    return ['message' => 'Respuesta registrada. ' . (self::ANSWERS[$value['respuesta']][2] === 'retirar' ? 'Falta despublicar el inmueble.' : 'Falta actualizar el inmueble para que quede al día.')];
  }

  /** @param array<string,mixed> $input @return array{respuesta:string,detalle:string,precio:int,como:string} */
  private static function clean(array $input, string $code, bool $several): array
  {
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim(strip_tags((string) $input[$key])) : '';
    $where = $several ? ' (inmueble #' . $code . ')' : '';
    $answer = $text('respuesta');
    if (!isset(self::ANSWERS[$answer])) throw new \InvalidArgumentException('Elija una respuesta' . $where . '.');
    $detail = mb_substr($text('detalle'), 0, self::MAX_DETAIL, 'UTF-8');
    $price = in_array($answer, ['igual', 'cambios', 'precio'], true) ? (int) preg_replace('/\D+/', '', $text('precio')) : 0;
    if ($price > 0 && ($price < 100000 || $price > 100000000000)) throw new \InvalidArgumentException('Escriba el precio completo en pesos' . $where . '.');
    $how = $answer === 'arrendado' && isset(self::HOW[$text('como')]) ? $text('como') : '';
    // Si marcó que todo está igual pero escribió otro precio, algo cambió.
    if ($price > 0 && $answer === 'igual') $answer = 'cambios';
    if ($answer === 'cambios' && $price === 0 && mb_strlen($detail, 'UTF-8') < 4) throw new \InvalidArgumentException('Cuéntenos qué cambió' . $where . '.');
    return ['respuesta' => $answer, 'detalle' => $detail, 'precio' => $price, 'como' => $how];
  }

  /** @param array<string,mixed> $row @param array{respuesta:string,detalle:string,precio:int,como:string} $value */
  private function store(array $row, array $value, string $by, int $now): void
  {
    // «respondido = 0» en la condición: si dos envíos llegan a la vez, solo vale el primero.
    if ($this->db->update($this->table, $value + ['respondido' => $now, 'respondio_por' => $by], ['id' => (int) $row['id'], 'respondido' => 0]) !== 1) {
      throw new \InvalidArgumentException('Este aviso ya tiene respuesta.');
    }
  }

  /** @param array<string,mixed> $row @param array{respuesta:string,detalle:string,precio:int,como:string} $value */
  private function request(array $row, array $value, int $now): int
  {
    return (new CommercialOwnerRequests($this->db))->create([
      'codigo' => (string) $row['codigo'], 'tipo' => $value['precio'] > 0 ? 'precio' : self::ANSWERS[$value['respuesta']][2], 'precio' => $value['precio'],
      'mensaje' => self::ANSWERS[$value['respuesta']][1] . ($value['como'] !== '' ? ': ' . mb_strtolower(self::HOW[$value['como']], 'UTF-8') : '') . '.' . ($value['detalle'] !== '' ? ' ' . $value['detalle'] : '') . ($value['respuesta'] === 'precio' ? self::comparison($row) : ''),
      'propietario' => trim((string) ($row['propietario_nombre'] ?? '')), 'id_propietario' => (string) $row['id_propietario'], 'id_funcionario' => (string) ($row['id_funcionario'] ?? $row['id_empleado']),
    ], $now);
  }

  /** El análisis comparativo para el consultor/a, si hay con qué comparar. @param array<string,mixed> $row */
  private static function comparison(array $row): string
  {
    $out = '';
    foreach (self::report($row)['precio'] ?? [] as $price) $out .= ' ' . $price['modo'] . ' por m²: $ ' . number_format($price['m2'], 0, ',', '.') . '; promedio de ' . $price['n'] . ' parecidos en ' . $price['zona'] . ': $ ' . number_format($price['promedio'], 0, ',', '.') . ' (' . ($price['variacion'] > 0 ? '+' : '') . $price['variacion'] . ' %).';
    return $out;
  }

  /** @param array<string,mixed> $row @param array{respuesta:string,detalle:string,precio:int,como:string} $value */
  private function history(array $row, array $value, string $name, string $employee, int $now): void
  {
    $this->log((string) $row['codigo'], 'El propietario confirmó los datos' . ($employee !== '' ? ' (lo registró ' . ($name ?: 'el consultor/a') . ')' : '') . ': ' . self::summary($value) . '.', $name, $employee, $now);
  }

  /** Al historial del inmueble. */
  private function log(string $code, string $text, string $name, string $employee, int $now): void
  {
    $date = date('Y-m-d H:i:s', $now);
    $this->db->insert($this->db->table('jet_cct_historial_del_inmueble'), ['cct_status' => 'publish', 'cct_author_id' => $employee !== '' ? $employee : '1', 'cct_created' => $date, 'cct_modified' => $date, 'fecha' => $now,
      'funcionario' => $name, 'id_empleado' => $employee, 'id_inmueble' => $code, 'tipo_reporte' => 'Solicitud', 'observacion' => $text]);
  }

  /** «Sigue disponible, con cambios. Precio pedido: $ 1.700.000. Bajar el canon» @param array<string,mixed> $value */
  public static function summary(array $value): string
  {
    $price = (int) ($value['precio'] ?? 0);
    $how = self::HOW[(string) ($value['como'] ?? '')] ?? '';
    return rtrim(implode('. ', array_filter([(self::ANSWERS[(string) ($value['respuesta'] ?? '')][1] ?? '') . ($how !== '' ? ': ' . mb_strtolower($how, 'UTF-8') : ''), $price > 0 ? 'Precio pedido: $ ' . number_format($price, 0, ',', '.') : '', trim((string) ($value['detalle'] ?? ''))])), '. ');
  }

  // ----------------------------------------------------- Cierre y listado

  /** Cierra los ciclos cuyo inmueble se actualizó después del aviso o ya no está público. */
  public function settle(int $now): void
  {
    $open = $this->db->getResults("SELECT id, codigo, base, enviado FROM `{$this->table()}` WHERE cerrado = 0");
    if ($open === []) return;
    $codes = array_values(array_unique(array_column($open, 'codigo')));
    $data = $states = [];
    foreach (array_chunk($codes, 300) as $chunk) {
      $data += $this->properties($this->in(count($chunk)), $chunk);
      foreach ($this->db->getResults('SELECT TRIM(CAST(i.`codigo` AS CHAR)) AS codigo, i.`estado` FROM `' . $this->db->table('jet_cct_inmuebles') . '` i WHERE ' . $this->in(count($chunk)), $chunk) as $row) $states[$row['codigo']] = trim((string) $row['estado']);
    }
    foreach ($open as $row) {
      $property = $data[$row['codigo']] ?? null;
      if ($property === null) {
        $this->db->update($this->table, ['cierre' => 'retirado', 'cierre_detalle' => mb_substr($states[$row['codigo']] ?? 'Sin ficha', 0, 60), 'cerrado' => $now], ['id' => (int) $row['id'], 'cerrado' => 0]);
      } elseif ($property['base'] > (int) $row['base']) {
        $this->db->update($this->table, ['cierre' => 'renovado', 'cerrado' => max($property['base'], (int) $row['enviado'])], ['id' => (int) $row['id'], 'cerrado' => 0]);
      }
    }
  }

  /**
   * @param array<string,mixed> $filters grupo_aviso, busqueda, id_funcionario
   * @param bool $approver Aprueba los informes: ve los de todos en Por aprobar y Por revisar.
   * @return array{rows:list<array<string,mixed>>,counts:array<string,int>,grupo:string,trial:string,off:bool}
   */
  public function listing(array $filters, string $employee, bool $team, int $now, bool $approver = false): array
  {
    $this->settle($now);
    $this->tidy($now);
    $person = $team ? trim((string) ($filters['id_funcionario'] ?? '')) : trim($employee);
    $search = mb_strtolower(trim((string) ($filters['busqueda'] ?? '')), 'UTF-8');
    $counts = array_fill_keys(array_keys(self::GROUPS), 0);
    $empty = ['rows' => [], 'counts' => $counts, 'grupo' => 'respondieron', 'trial' => $this->isTrial() ? $this->trialName() : '', 'off' => $this->off];
    if (!$team && $person === '') return $empty;

    $due = $this->properties('(' . PropertyUpdateState::stateSql('alerta', $this->limits, $now) . ' OR ' . PropertyUpdateState::stateSql('vencido', $this->limits, $now) . ')');
    $notices = $this->db->getResults("SELECT * FROM `{$this->table}` WHERE prueba = ? AND (cerrado = 0 OR cerrado > ?) ORDER BY vence", [$this->trialFlag(), $now - self::HISTORY_DAYS * 86400]);
    $missing = array_values(array_unique(array_diff(array_map('strval', array_column($notices, 'codigo')), array_map('strval', array_keys($due)))));
    $data = $due;
    foreach (array_chunk($missing, 300) as $chunk) $data += $this->properties($this->in(count($chunk)), $chunk, false);
    $names = [];
    foreach ($this->db->getResults('SELECT TRIM(`id_empleado`) AS id, `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '`') as $row) $names[(string) $row['id']] = trim((string) $row['nombre']);

    $all = $covered = [];
    foreach ($notices as $notice) {
      // Un aviso de prueba o de otro ciclo no quita al inmueble de Sin avisar.
      if ((int) $notice['cerrado'] === 0) $covered[(string) $notice['codigo']] = true;
      $group = match (true) {
        (int) $notice['cerrado'] > 0 => 'terminados',
        (int) $notice['respondido'] > 0 => 'respondieron',
        (int) $notice['enviado'] < $now - self::WAIT_DAYS * 86400 => 'por_llamar',
        default => 'esperando',
      };
      $all[] = $notice + ($data[$notice['codigo']] ?? []) + ['grupo_aviso' => $group];
    }
    $late = array_values(array_filter($this->reviews->pending(), static fn(array $row): bool => (int) $row['vence'] <= $now));
    foreach (array_chunk($late, 200) as $chunk) {
      $reviews = array_column($chunk, null, 'id_aviso');
      $codes = array_column($chunk, 'codigo');
      $data += $this->properties($this->in(count($codes)), $codes, false);
      foreach ($this->db->getResults("SELECT * FROM `{$this->table}` WHERE id IN (" . implode(',', array_fill(0, count($reviews), '?')) . ')', array_keys($reviews)) as $notice) $all[] = $notice + ($data[$notice['codigo']] ?? []) + ['grupo_aviso' => 'por_revisar', 'revision' => $reviews[$notice['id']]];
    }
    $approvals = array_column($this->approvals->open(), null, 'codigo');
    $asked = $this->requestedCodes();
    $stopped = $this->optedOut();
    foreach ($due as $code => $row) {
      if (isset($covered[(string) $code])) continue;
      $approval = $approvals[(string) $code] ?? null;
      if ($approval !== null) {
        $row['aprobacion'] = ['id' => (int) $approval['id'], 'estado' => $approval['estado'], 'motivo' => $approval['motivo'], 'pedido' => (int) $approval['pedido'], 'version' => (int) $approval['version']];
        if ($approval['estado'] === OwnerReportApprovals::PENDING) {
          $all[] = $row + ['id' => 0, 'grupo_aviso' => 'por_aprobar', 'id_empleado' => $row['id_funcionario']];
          continue;
        }
      }
      $all[] = $row + ['id' => 0, 'grupo_aviso' => 'sin_avisar', 'id_empleado' => $row['id_funcionario'],
        'impide' => $this->off ? 'Avisos apagados' : (($approval['estado'] ?? '') === OwnerReportApprovals::APPROVED ? 'Aprobado: sale en unos minutos' : (isset($asked[(string) $code]) ? 'Ya tiene una solicitud pendiente' : (isset($stopped[$row['id_propietario']]) ? 'Pidió no recibir estos avisos' : (!$this->reachable($row) ? 'Sin correo ni celular para escribirle' : ''))))];
    }
    $rows = [];
    foreach ($all as $row) {
      $owner = (string) ($row['id_funcionario'] ?? $row['id_empleado']);
      $everyone = $approver && !$team && in_array($row['grupo_aviso'], ['por_aprobar', 'por_revisar'], true);
      if (!$everyone && $person !== '' && $owner !== $person) continue;
      $row['consultor'] = $names[$owner] ?? 'Sin consultor/a';
      unset($row['informe']);
      // Quien atiende el inmueble no ve cómo lo calificaron, igual que en las encuestas.
      if (!$team) unset($row['nota'], $row['comentario']);
      if ($search !== '' && !str_contains(mb_strtolower($row['codigo'] . ' ' . ($row['propietario_nombre'] ?? '') . ' ' . ($row['barrio'] ?? ''), 'UTF-8'), $search)) continue;
      $counts[$row['grupo_aviso']]++;
      $rows[$row['grupo_aviso']][] = $row;
    }
    $chosen = (string) ($filters['grupo_aviso'] ?? '');
    if (!isset(self::GROUPS[$chosen])) {
      // De entrada, lo primero que tenga algo por hacer.
      $chosen = 'respondieron';
      foreach (array_merge($approver ? ['por_aprobar', 'por_revisar'] : [], ['respondieron', 'por_llamar', 'sin_avisar', 'esperando']) as $key) if ($counts[$key] > 0) { $chosen = $key; break; }
    }
    $rows = $rows[$chosen] ?? [];
    // Sin avisar: primero los que están por vencer y los recién vencidos, que son los que más se recuperan.
    usort($rows, static fn(array $a, array $b): int => match ($chosen) {
      'terminados' => (int) $b['cerrado'] <=> (int) $a['cerrado'],
      'sin_avisar' => (int) $b['vence'] <=> (int) $a['vence'],
      'por_revisar' => (int) $a['revision']['vence'] <=> (int) $b['revision']['vence'],
      default => (int) $a['vence'] <=> (int) $b['vence'],
    });
    $rows = array_slice($rows, 0, 200);
    $reviews = $this->reviews->of(array_values(array_filter(array_map(static fn(array $row): int => (int) $row['id'], $rows))));
    foreach ($rows as &$row) $row['revision'] ??= $reviews[(int) $row['id']] ?? null;
    unset($row);
    return ['rows' => $this->withDelivery($rows), 'counts' => $counts, 'grupo' => $chosen] + $empty;
  }

  /** Lo que espera a la persona (respondieron, hay que llamarlos y, si aprueba, los informes y las revisiones), para el menú; null si no se puede calcular. */
  public function pendingCount(string $employee, bool $team, int $now, bool $approver = false): ?int
  {
    if (!$team && trim($employee) === '') return 0;
    try {
      return ($approver ? ($this->off ? 0 : $this->approvals->count()) + $this->reviews->dueCount($now) : 0) + (int) $this->db->getVar("SELECT COUNT(*) FROM `{$this->table()}` WHERE prueba = ? AND cerrado = 0 AND (respondido > 0 OR enviado < ?)" . ($team ? '' : ' AND id_empleado = ?'),
        array_merge([$this->trialFlag(), $now - self::WAIT_DAYS * 86400], $team ? [] : [trim($employee)]));
    } catch (\Throwable $error) {
      error_log('[avisos-propietario] ' . $error->getMessage());
      return null;
    }
  }

  /** Si cada mensaje salió de la cola. @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
  private function withDelivery(array $rows): array
  {
    $status = [];
    try {
      $status = OwnerNoticeMessenger::deliveries($this->db, array_values(array_filter(array_map(static fn(array $row): int => (int) ($row['grupo'] ?? 0), $rows))));
    } catch (\Throwable) {
      // Sin la cola se muestra «sin confirmar».
    }
    foreach ($rows as &$row) {
      $row['envios'] = [];
      if ((int) $row['id'] === 0) continue;
      foreach (['correo' => 'Correo', 'whatsapp' => 'WhatsApp'] as $channel => $label) {
        if ((int) $row[$channel] === 1) $row['envios'][$label] = match ($status[(int) $row['grupo']][$channel]['estado'] ?? '') { 'sent' => 'enviado', 'failed', 'cancelled' => 'no salió', 'pending', 'processing' => 'por salir', default => 'sin confirmar' };
      }
    }
    unset($row);
    return $rows;
  }

  // ------------------------------------------------------------- Lectura

  /**
   * Inmuebles públicos con su propietario y su plazo, por código (si un código tiene dos fichas, la actualizada más tarde).
   * @param list<mixed> $args
   * @return array<string,array<string,mixed>>
   */
  private function properties(string $where, array $args = [], bool $public = true): array
  {
    $states = CommercialPropertiesRepository::STATUSES_PUBLIC;
    $out = [];
    $rows = $this->db->getResults('SELECT TRIM(CAST(i.`codigo` AS CHAR)) AS codigo, i.`estado`, i.`tipo_inmueble`, i.`tipo_negocio`, i.`barrio`, i.`precio_arriendo`, i.`precio_venta`,
        i.`fecha_actualizacion`, i.`fecha_publicacion`, i.`cct_modified`, i.`cct_created`, TRIM(CAST(i.`id_funcionario` AS CHAR)) AS id_funcionario, TRIM(CAST(i.`id_propietario` AS CHAR)) AS id_propietario,
        p.`nombre` AS propietario_nombre, p.`correo` AS propietario_correo, p.`celular` AS propietario_celular, p.`indicativo`, p.`bloqueo_email`, p.`bloqueo_whatsapp`, p.`permite_aviso_email`, p.`permite_aviso_whatsapp`
      FROM `' . $this->db->table('jet_cct_inmuebles') . '` i LEFT JOIN `' . $this->db->table('jet_cct_propietarios') . '` p ON CAST(p.`_ID` AS CHAR) = TRIM(CAST(i.`id_propietario` AS CHAR))
      WHERE ' . $where . ($public ? ' AND i.`estado` IN (' . implode(',', array_fill(0, count($states), '?')) . ')' : ''), array_merge($args, $public ? $states : []));
    foreach ($rows as $row) {
      $state = PropertyUpdateState::evaluate($row, $this->limits);
      $base = PropertyUpdateState::reference($row)['timestamp'];
      if ($base <= 0 || isset($out[$row['codigo']]) && $out[$row['codigo']]['base'] >= $base) continue;
      $out[$row['codigo']] = ['id_funcionario' => (string) $row['id_funcionario'], 'id_propietario' => (string) $row['id_propietario'], 'base' => $base, 'vence' => $base + $state['max'] * 86400, 'estado_plazo' => $state['status']] + $row;
    }
    return $out;
  }

  private function in(int $count): string
  {
    return 'TRIM(CAST(i.`codigo` AS CHAR)) IN (' . implode(',', array_fill(0, max(1, $count), '?')) . ')';
  }

  /** Ciclos ya avisados: «propietario|codigo|base». @return array<string,true> */
  private function notified(): array
  {
    $out = [];
    foreach ($this->db->getResults("SELECT id_propietario, codigo, base FROM `{$this->table}` WHERE prueba = ?", [$this->trialFlag()]) as $row) $out[$row['id_propietario'] . '|' . $row['codigo'] . '|' . $row['base']] = true;
    return $out;
  }

  /** Inmuebles con una solicitud del propietario sin atender. @return array<string,true> */
  private function requestedCodes(): array
  {
    return array_fill_keys(array_map('strval', $this->db->getCol('SELECT DISTINCT TRIM(CAST(`id_inmueble` AS CHAR)) AS codigo FROM `' . $this->db->table(CommercialOwnerRequests::TABLE) . '` WHERE TRIM(`estado`) = ?', [CommercialOwnerRequests::PENDING])), true);
  }

  /** Propietarios que pidieron no recibir estos avisos. @return array<string,true> */
  private function optedOut(): array
  {
    return array_fill_keys(array_map('strval', $this->db->getCol("SELECT DISTINCT id_propietario FROM `{$this->table}` WHERE prueba = ? AND baja > 0", [$this->trialFlag()])), true);
  }

  /** Personas que preguntaron y cotizaciones de los últimos INTEREST_DAYS días. @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
  private function withInterest(array $rows, int $now): array
  {
    $since = date('Y-m-d H:i:s', $now - self::INTEREST_DAYS * 86400);
    foreach ($rows as &$row) {
      try {
        $people = [];
        foreach ($this->db->getResults('SELECT `_ID`, `celular_solicitante`, `correo_solicitante` FROM `' . $this->db->table('jet_cct_tickets') . "` WHERE TRIM(CAST(`id_inmueble` AS CHAR)) = ? AND `tema_ayuda` IN ('Arriendo', 'Venta') AND COALESCE(`estado_comercial`, '') <> 'Duplicado' AND `cct_created` >= ?", [$row['codigo'], $since]) as $task) {
          $people[substr((string) preg_replace('/\D+/', '', (string) $task['celular_solicitante']), -10) ?: (mb_strtolower(trim((string) $task['correo_solicitante']), 'UTF-8') ?: 'tarea' . $task['_ID'])] = true;
        }
        $row['interesados'] = count($people);
        $row['cotizaciones'] = (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('jet_cct_cotizacion_inmuebles') . '` WHERE `inmuebles` LIKE ? AND `cct_created` >= ?', ['%"' . $row['codigo'] . '"%', $since]);
      } catch (\Throwable $exception) {
        // El aviso sale igual, sin esas cifras.
        error_log('[avisos-propietario:interesados] ' . $exception->getMessage());
      }
    }
    unset($row);
    return $rows;
  }

  /** @return array<string,mixed> */
  private function employee(string $id): array
  {
    return $id === '' ? [] : ($this->db->getRow('SELECT `id_empleado`, `nombre`, `correo`, `celular` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [$id]) ?? []);
  }

  /** Nombre, correo y celular de quien tiene el inmueble. @param array<string,mixed> $row */
  public function consultant(array $row): string
  {
    $person = $this->employee((string) ($row['id_funcionario'] ?? $row['id_empleado'] ?? ''));
    return $person === [] ? '' : \SCM\Commercial\Calls\CommercialCallsNotifier::contactLine(['nombre_empleado' => (string) $person['nombre'], 'correo_empleado' => (string) $person['correo'], 'celular_empleado' => (string) $person['celular']]);
  }

  /** Sin alcance de equipo, solo los inmuebles de la persona (los de hoy, o los que tenía cuando se avisó). */
  private function assertScope(string $owner, string $employee, bool $team, string $code = ''): void
  {
    if ($team) return;
    if ($code !== '') $owner = trim((string) $this->db->getVar('SELECT `id_funcionario` FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE TRIM(CAST(`codigo` AS CHAR)) = ? ORDER BY `_ID` DESC LIMIT 1', [$code])) ?: $owner;
    if (trim($employee) === '' || $owner !== trim($employee)) throw new CommercialSignAccessDenied('Solo puedes avisar a los propietarios de tus inmuebles.');
  }

  private function trialFlag(): int
  {
    return $this->isTrial() ? 1 : 0;
  }

  /** Columnas del informe y la calificación, para la tabla que se creó antes de tenerlas. */
  private function addColumns(): void
  {
    try {
      $this->db->getVar("SELECT informe FROM `{$this->table}` LIMIT 1");
      return;
    } catch (\PDOException) {
      // Faltan: se agregan abajo.
    }
    foreach (['recordado' => 'BIGINT NOT NULL DEFAULT 0', 'nota' => 'TINYINT NOT NULL DEFAULT 0', 'comentario' => "VARCHAR(600) NOT NULL DEFAULT ''", 'como' => "VARCHAR(20) NOT NULL DEFAULT ''", 'informe' => 'MEDIUMTEXT NULL'] as $column => $type) {
      try {
        $this->db->pdo()->exec("ALTER TABLE `{$this->table}` ADD COLUMN {$column} {$type}");
      } catch (\PDOException $exception) {
        // Otra petición la agregó al mismo tiempo.
        if (!str_contains(strtolower($exception->getMessage()), 'duplicate column')) throw $exception;
      }
    }
  }

  private function table(): string
  {
    $this->ensureTable();
    return $this->table;
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id {$key}, grupo BIGINT NOT NULL DEFAULT 0, codigo VARCHAR(20) NOT NULL, id_propietario VARCHAR(40) NOT NULL, base BIGINT NOT NULL, vence BIGINT NOT NULL,"
      . " id_empleado VARCHAR(40) NOT NULL DEFAULT '', prueba TINYINT NOT NULL DEFAULT 0, enviado_por VARCHAR(40) NOT NULL DEFAULT '', enviado BIGINT NOT NULL, correo TINYINT NOT NULL DEFAULT 0, whatsapp TINYINT NOT NULL DEFAULT 0,"
      . " respuesta VARCHAR(20) NOT NULL DEFAULT '', detalle VARCHAR(600) NOT NULL DEFAULT '', precio BIGINT NOT NULL DEFAULT 0, respondido BIGINT NOT NULL DEFAULT 0, respondio_por VARCHAR(40) NOT NULL DEFAULT '', baja BIGINT NOT NULL DEFAULT 0,"
      . " id_solicitud BIGINT NOT NULL DEFAULT 0, recordado BIGINT NOT NULL DEFAULT 0, nota TINYINT NOT NULL DEFAULT 0, comentario VARCHAR(600) NOT NULL DEFAULT '', como VARCHAR(20) NOT NULL DEFAULT '', informe MEDIUMTEXT NULL, cierre VARCHAR(20) NOT NULL DEFAULT '', cierre_detalle VARCHAR(60) NOT NULL DEFAULT '', cerrado BIGINT NOT NULL DEFAULT 0,"
      . ' UNIQUE ' . ($mysql ? 'KEY scm_owner_notices_cycle ' : '') . '(id_propietario, codigo, base, prueba)'
      . ($mysql ? ', KEY scm_owner_notices_group (grupo), KEY scm_owner_notices_open (cerrado)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->addColumns();
    $this->ready = true;
  }
}
