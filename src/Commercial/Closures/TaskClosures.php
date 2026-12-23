<?php

declare(strict_types=1);

namespace SCM\Commercial\Closures;

use SCM\Commercial\Calls\CommercialCallsService;
use SCM\Commercial\Calls\PublicTaskConversation;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\CommercialTaskReasons;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Commercial\CompetitorAgencies;
use SCM\Commercial\FollowUp\ContactLog;
use SCM\Commercial\FollowUp\TaskEventReader;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Studies\CommercialStudiesService;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\ColombiaBusinessCalendar;

/**
 * Cierre y postergación de las tareas de arriendo y de venta con sus datos internos: qué pasó, por qué, quién lo dice y con
 * qué soporte (tabla wp_scm_task_closures, una fila por cada cierre o postergación). Lo guardado no se borra; solo cambia la
 * fecha de retoma si se corrige, y la fila conserva su id. El cliente no recibe nada de esto: a él le llega la observación.
 *
 * En una venta a la que todavía no le aplica el formulario (ClosureCatalog::appliesTo) también queda su fila, con lo que la
 * persona ya registró y sin resultado: así Reportes cuenta cada cierre y cada postergación una sola vez.
 *
 * Decir que el cliente arrendó o compró por fuera exige un soporte. Sin él se puede cerrar, pero queda «por confirmar».
 */
final class TaskClosures
{
  public const CHANNELS = ['WhatsApp', 'Llamada', 'Correo', 'Presencial'];
  /** Quién dice el motivo. */
  public const SOURCES = ['cliente' => 'Lo dijo el cliente', 'consultor' => 'Es lo que creemos'];
  public const NO_PROOF = 'ninguno';
  public const ATTACHED = 'adjunto';
  public const TO_CONFIRM = 'pendiente';
  private const MIN_TEXT = 10;
  /** Sin haber hablado con el cliente no hay una retoma acordada: es un reintento, y no puede esconder la tarea mucho tiempo. */
  public const RETRY_DAYS = 5;

  private string $table;
  private bool $ready = false;

  /** @param bool $asksProof Si a quien opera se le pide con qué se sabe lo que dijo el cliente (ModuleActivation::PROOFS). */
  public function __construct(private Database $db, private Settings $settings, private bool $asksProof = false)
  {
    $this->table = $db->table('scm_task_closures');
  }

  /**
   * Soportes que se pueden elegir: lo que el cliente escribió en esta tarea y las gestiones registradas en que respondió.
   * @return array<string,string> clave (h12, n34) => texto
   */
  public function proofs(int $task): array
  {
    $zone = new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE);
    $when = static fn(int $at): string => (new \DateTimeImmutable('@' . $at))->setTimezone($zone)->format('d/m/Y g:i a');
    $short = static fn(string $text): string => mb_strimwidth(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 0, 70, '…');
    $items = [];
    foreach ($this->db->getResults('SELECT `_ID`, `fecha`, `respuesta` FROM `' . $this->db->table('jet_cct_historial_del_ticket') . '` WHERE `id_ticket` = ? AND LOWER(TRIM(`id_empleado`)) = ? ORDER BY `fecha` DESC LIMIT 8', [(string) $task, PublicTaskConversation::CLIENT_MARK]) as $row) {
      $items['h' . $row['_ID']] = [(int) $row['fecha'], 'Mensaje del cliente, ' . $when((int) $row['fecha']) . ': ' . $short((string) $row['respuesta'])];
    }
    foreach ($this->db->getResults('SELECT `_ID`, `fecha`, `observacion` FROM `' . $this->db->table('jet_cct_notas_ticket') . "` WHERE `id_ticket` = ? AND `observacion` LIKE 'Gesti%n registrada:%' ORDER BY `fecha` DESC LIMIT 15", [(string) $task]) as $row) {
      $text = html_entity_decode((string) $row['observacion'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
      if (ContactLog::parse($text)['respondio'] ?? false) $items['n' . $row['_ID']] = [(int) $row['fecha'], 'Gestión registrada, ' . $when((int) $row['fecha']) . ': ' . $short(substr($text, strlen('Gestión registrada: ')))];
    }
    uasort($items, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
    return array_map(static fn(array $item): string => $item[1], array_slice($items, 0, 10, true));
  }

  /**
   * Revisa el formulario de cierre de una tarea de arriendo o de venta y devuelve lo que se va a guardar. No escribe la tarea.
   * @param array<string,mixed> $task
   * @param array<string,mixed> $input
   * @param bool $hasFiles Si la persona adjuntó archivos.
   * @return array{estado:string,motivo:string,inmobiliaria:string,nota:string,silencio:bool,fila:array<string,mixed>}
   * @throws \InvalidArgumentException Con lo que falta.
   */
  public function prepareClose(array $task, array $input, bool $hasFiles, string $author, int $userId): array
  {
    $id = (int) ($task['_ID'] ?? 0);
    if (CommercialStatusCatalog::isClosed((string) ($task['estado_comercial'] ?? ''), (string) ($task['estado'] ?? ''))) {
      throw new \InvalidArgumentException('Esta tarea ya está cerrada. Actualiza la ventana.');
    }
    $text = static fn(string $key, int $max = 300): string => is_scalar($input[$key] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags(stripslashes((string) $input[$key])))), 0, $max) : '';
    $kind = ClosureCatalog::kind($task);
    $sale = $kind === ClosureCatalog::SALE;
    $results = ClosureCatalog::results($kind);
    $result = $text('resultado');
    if (!isset($results[$result])) {
      throw new \InvalidArgumentException($sale && $result === 'R01' ? 'Si compró con nosotros, usa «Marcar inmueble vendido»: así la venta cuenta en las metas.' : 'Elige qué pasó con el cliente.');
    }
    [$label, $status, , $reason] = $results[$result];
    $row = ['accion' => 'cierre', 'resultado' => $result, 'motivo_fuente' => '', 'revision' => ''];
    $note = ['Qué pasó: ' . $label];

    if (in_array($result, ClosureCatalog::LINKED, true)) {
      $other = (int) preg_replace('/\D+/', '', $text('tarea_relacionada'));
      if ($other <= 0 || $other === $id || $this->db->getVar('SELECT 1 FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$other]) === null) {
        throw new \InvalidArgumentException('Escribe el número de la otra tarea (debe existir y no ser esta).');
      }
      $row['tarea_relacionada'] = $other;
      $note[] = 'tarea #' . $other;
    }
    if (in_array($result, ['R01', 'R07'], true)) {
      $study = $this->study($id, $result === 'R01' ? [CommercialStudiesService::APPROVED, 'Entregado'] : [CommercialStudiesService::REJECTED]);
      if ($study === 0) {
        throw new \InvalidArgumentException($result === 'R01'
          ? 'Esta tarea no tiene un estudio aprobado: sin él no se puede cerrar como arrendada con nosotros.'
          : 'Esta tarea no tiene un estudio rechazado. Registra primero la respuesta de la aseguradora.');
      }
      $row['soporte_tipo'] = 'estudio';
      $row['soporte_id'] = (string) $study;
    }
    if ($result === 'R06') {
      $attempts = $this->attempts($task);
      if ($attempts === 0) {
        throw new \InvalidArgumentException('No hay ningún intento de contacto en esta tarea. Usa Registrar gestión para anotar cuándo lo llamaste o le escribiste.');
      }
      $row['intentos'] = $attempts;
      $note[] = $attempts . ($attempts === 1 ? ' intento de contacto' : ' intentos de contacto');
    }
    if ($result === 'R08') {
      $missing = $text('por_confirmar');
      if (mb_strlen($missing) < self::MIN_TEXT) {
        throw new \InvalidArgumentException('Escribe qué intentaste averiguar y qué falta por confirmar.');
      }
      $row['detalle'] = $missing;
      $row['revision'] = self::TO_CONFIRM;
      $note[] = 'por confirmar: ' . $missing;
    }

    $agency = '';
    if (in_array($result, ClosureCatalog::WITH_REASON, true)) {
      $configured = CommercialTaskReasons::desistOptions($this->settings, $this->db);
      $offered = array_merge(...array_values(ClosureCatalog::reasonGroups($configured, [], CommercialTaskReasons::options($this->settings, 'cierre'), $kind)));
      $reason = $text('motivo_cierre', CommercialTaskReasons::MAX_LABEL);
      if (!in_array($reason, $offered, true)) {
        throw new \InvalidArgumentException('Elige el motivo principal.');
      }
      $typed = CommercialTaskReasons::isOther($reason) ? $text('motivo_otro') : '';
      if ($typed !== '' && ClosureCatalog::reasonCode($typed) === ClosureCatalog::UNKNOWN) {
        throw new \InvalidArgumentException('Elige «' . ClosureCatalog::UNKNOWN_LABEL . '» en la lista de motivos.');
      }
      if ($reason === ClosureCatalog::UNKNOWN_LABEL) {
        // Nadie dijo el motivo: en vez de la fuente queda qué se intentó averiguar.
        $row['detalle'] = $text('motivo_detalle');
        if (mb_strlen($row['detalle']) < self::MIN_TEXT) {
          throw new \InvalidArgumentException('Escribe qué intentaste para saber el motivo.');
        }
      } else {
        $source = $text('motivo_fuente');
        if (!isset(self::SOURCES[$source])) {
          throw new \InvalidArgumentException('Indica si ese motivo lo dijo el cliente o es lo que creemos.');
        }
        $row['motivo_fuente'] = $source;
      }
    }
    // Ya no sigue buscando y dice que lo dijo el cliente: con qué se sabe.
    if ($this->asksProof && $result === 'R05' && $row['motivo_fuente'] === 'cliente') {
      $proof = $this->proof($id, $text('soporte_motivo', 30), $hasFiles);
      $row = $proof + $row;
      if ($proof['soporte_tipo'] === self::NO_PROOF) {
        $row['revision'] = self::TO_CONFIRM;
        $note[] = 'sin soporte: queda por confirmar';
      }
    }
    if (in_array($result, ClosureCatalog::EXTERNAL, true)) {
      $channel = $text('canal_confirmacion');
      if (!in_array($channel, self::CHANNELS, true)) {
        throw new \InvalidArgumentException('Elige por dónde confirmó el cliente que ya ' . ($sale ? 'compró.' : 'arrendó.'));
      }
      $row += ['canal' => $channel] + $this->proof($id, $text('soporte', 30), $hasFiles);
      if ($row['soporte_tipo'] === self::NO_PROOF) {
        $row['revision'] = self::TO_CONFIRM;
        $note[] = 'sin soporte: queda por confirmar';
      }
      $offeredByUs = $text('ofrecido');
      $row['ofrecido'] = in_array($offeredByUs, ['si', 'no'], true) ? $offeredByUs : 'desconocido';
      $row['barrio_final'] = $text('barrio_final', 120);
      $rent = CommercialCallsService::amount($text('canon_final', 30));
      // En venta es el precio que pagó. Si no se sabe queda vacío, nunca en cero.
      $row['canon_final'] = $rent === '' || $rent === '0' ? null : (int) $rent;
    }

    // Ya con todo validado: lo escrito en «Otro» y la inmobiliaria nueva quedan en sus listas.
    if (in_array($result, ClosureCatalog::WITH_REASON, true)) {
      $reason = CommercialTaskReasons::resolveOther($this->settings, 'desistimiento', $reason, $text('motivo_otro'), $offered, $userId);
      $second = $text('motivo_secundario', CommercialTaskReasons::MAX_LABEL);
      if ($second !== '' && (!in_array($second, $offered, true) || CommercialTaskReasons::isOther($second) || $second === ClosureCatalog::UNKNOWN_LABEL || $second === $reason)) {
        throw new \InvalidArgumentException('Elige otro motivo de la lista, distinto del principal, o déjalo vacío.');
      }
      $row['motivo_secundario'] = $second;
      $note[] = 'motivo: ' . $reason . ' (' . ($row['motivo_fuente'] !== '' ? mb_strtolower(self::SOURCES[$row['motivo_fuente']]) : 'se intentó: ' . $row['detalle']) . ')' . ($second !== '' ? ' · también influyó: ' . $second : '');
    }
    if ($result === 'R03') {
      $agency = CompetitorAgencies::resolve($this->db, $input['inmobiliaria'] ?? '', $author);
      $note[] = 'inmobiliaria: ' . ($agency !== '' ? $agency : 'no la dijo');
    }
    $quiet = $text('no_contactar') === '1';
    if ($quiet) {
      $note[] = 'pidió que no lo contacten más';
    }
    // Arrendar con nosotros o seguir en otra tarea no tiene motivo de pérdida.
    $code = $result === 'R01' || in_array($result, ClosureCatalog::LINKED, true) ? '' : ClosureCatalog::reasonCode($reason);
    $row += ['motivo' => $reason, 'motivo_codigo' => $code, 'no_contactar' => $quiet ? 1 : 0, 'token' => $text('token', 40)];
    return ['estado' => $status, 'motivo' => $reason, 'inmobiliaria' => $agency, 'nota' => implode(' · ', $note) . '.', 'silencio' => $quiet, 'fila' => $row];
  }

  /** Si esta persona ya usa los soportes: en prueba, solo una; activos, todo el equipo. */
  public static function asksProof(Settings $settings, string $actor): bool
  {
    return ModuleActivation::includes($actor, ModuleActivation::scope($settings, ModuleActivation::PROOFS));
  }

  /** El soporte elegido, revisado. @return array{soporte_tipo:string,soporte_id:string} */
  private function proof(int $task, string $proof, bool $hasFiles): array
  {
    if ($proof === self::ATTACHED && !$hasFiles) {
      throw new \InvalidArgumentException('Adjunta la captura o el archivo con que lo confirmó, o elige otro soporte.');
    }
    if (in_array($proof, [self::ATTACHED, self::NO_PROOF], true)) {
      return ['soporte_tipo' => $proof, 'soporte_id' => ''];
    }
    if (!isset($this->proofs($task)[$proof])) {
      throw new \InvalidArgumentException('Elige el soporte: un mensaje del cliente, una gestión de esta tarea o un archivo adjunto.');
    }
    return ['soporte_tipo' => $proof[0] === 'h' ? 'mensaje' : 'gestion', 'soporte_id' => substr($proof, 1)];
  }

  /**
   * Fila de un cierre o una postergación de venta hecho con el formulario de siempre: solo lo que ya se registra.
   * @return array<string,mixed>
   */
  public static function plain(string $action, string $reason, int $resume = 0): array
  {
    $pause = $action === 'postergacion';
    return ['accion' => $action, 'resultado' => '', 'motivo' => $reason, 'motivo_codigo' => $pause ? ClosureCatalog::pauseCode($reason) : ClosureCatalog::reasonCode($reason), 'fecha_retomar' => $pause ? $resume : 0];
  }

  /** Se corrigió la fecha de retoma de una tarea ya postergada: es la misma postergación, con su id, en otra versión. */
  public function correctResume(int $task, int $resume, int $now): void
  {
    $this->ensureTable();
    $row = $this->db->getRow("SELECT `id`, `accion`, `version` FROM `{$this->table}` WHERE `id_tarea` = ? ORDER BY `id` DESC LIMIT 1", [$task]);
    if ($row === null || $row['accion'] !== 'postergacion') return;
    $this->db->update($this->table, ['fecha_retomar' => $resume, 'version' => (int) $row['version'] + 1, 'editado' => $now], ['id' => (int) $row['id']]);
  }

  /**
   * Lo que se pide de más al postergar una tarea de arriendo o de venta. Hay tres clases de retoma: la que se acordó con el
   * cliente (con su soporte), la pausa nuestra (con su motivo y quién la hizo) y el reintento, si no se ha podido hablar con él.
   * @param array<string,mixed> $input
   * @return array{nota:string,fila:array<string,mixed>}
   */
  public function preparePause(array $input, string $reason, int $resume, int $task, bool $hasFiles, int $now): array
  {
    $text = static fn(string $key, int $max = 300): string => is_scalar($input[$key] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags(stripslashes((string) $input[$key])))), 0, $max) : '';
    $agreed = $text('pausa_acordada');
    if (!isset(ClosureCatalog::PAUSE_AGREED[$agreed])) {
      throw new \InvalidArgumentException('Indica si la pausa se habló con el cliente.');
    }
    $proof = ['soporte_tipo' => '', 'soporte_id' => ''];
    if ($this->asksProof && $agreed === 'si') {
      $proof = $this->proof($task, $text('soporte_pausa', 30), $hasFiles);
    }
    if ($this->asksProof && $agreed === 'desconocido' && $resume > (int) ColombiaBusinessCalendar::addBusinessDays($now, self::RETRY_DAYS)?->setTime(23, 59)->getTimestamp()) {
      throw new \InvalidArgumentException('Si no has podido hablar con el cliente es un reintento: elige una fecha dentro de los próximos ' . self::RETRY_DAYS . ' días hábiles.');
    }
    $next = $text('proxima_accion', 200);
    if (mb_strlen($next) < 5) {
      throw new \InvalidArgumentException('Escribe qué vas a hacer cuando retomes la tarea.');
    }
    return [
      'nota' => 'Pausa: ' . mb_strtolower(ClosureCatalog::PAUSE_AGREED[$agreed]) . ($proof['soporte_tipo'] === self::NO_PROOF ? ' (sin soporte)' : '') . ' · al retomar: ' . $next . '.',
      'fila' => ['accion' => 'postergacion', 'resultado' => '', 'motivo' => $reason, 'motivo_codigo' => ClosureCatalog::pauseCode($reason), 'motivo_fuente' => '', 'pausa_acordada' => $agreed, ...$proof,
        'proxima_accion' => $next, 'fecha_retomar' => $resume, 'revision' => '', 'token' => $text('token', 40)],
    ];
  }

  /** Si ese formulario ya se guardó (doble clic, reintento). */
  public function alreadySaved(int $task, mixed $token): bool
  {
    $token = is_scalar($token) ? trim((string) $token) : '';
    if (preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) {
      return false;
    }
    $this->ensureTable();
    return $this->db->getVar("SELECT 1 FROM `{$this->table}` WHERE `id_tarea` = ? AND `token` = ? LIMIT 1", [$task, $token]) !== null;
  }

  /**
   * Guarda la fila del cierre o la postergación.
   * @param array<string,mixed> $task La tarea como estaba antes.
   * @param array<string,mixed> $row
   */
  public function record(array $task, array $row, string $author, int $now, string $agency = ''): void
  {
    $this->ensureTable();
    $token = (string) ($row['token'] ?? '');
    unset($row['token']);
    $this->db->insert($this->table, $row + [
      'id_tarea' => (int) $task['_ID'], 'tema' => trim((string) ($task['tema_ayuda'] ?? '')), 'id_empleado' => trim((string) ($task['id_empleado'] ?? '')), 'autor' => $author,
      'estado_previo' => trim((string) ($task['estado_comercial'] ?? '')), 'inmobiliaria' => $agency, 'fecha' => $now,
      // Sin token del formulario (cierres desde el estudio) se usa uno propio: la clave única no admite repetidos.
      'token' => preg_match('/^[a-f0-9]{32}$/D', $token) === 1 ? $token : bin2hex(random_bytes(16)),
    ]);
    // La encuesta al cliente la decide el sistema, no quien cierra. Si falla, el cierre queda igual.
    try {
      (new \SCM\Commercial\Quality\QualitySurvey($this->db))->capture($task, $row, $now);
    } catch (\Throwable $exception) {
      error_log('[encuesta:captura] ' . $exception->getMessage());
    }
  }

  /**
   * Cierre hecho desde el estudio de aseguradora (rechazado o desistido). Un fallo aquí no deshace la respuesta del estudio.
   * @param array<string,mixed> $task
   */
  public function recordFromStudy(array $task, bool $rejected, string $reason, int $study, string $author, int $now, string $agency = ''): void
  {
    if (!ClosureCatalog::applies($task)) {
      return;
    }
    try {
      $this->record($task, [
        'accion' => 'cierre', 'resultado' => $rejected ? 'R07' : 'R05', 'motivo' => $reason, 'motivo_codigo' => ClosureCatalog::reasonCode($reason),
        'motivo_fuente' => $rejected ? 'aseguradora' : 'consultor', 'soporte_tipo' => 'estudio', 'soporte_id' => (string) $study, 'revision' => '',
      ], $author, $now, $agency);
    } catch (\Throwable $exception) {
      error_log('[cierres:estudio] ' . $exception->getMessage());
    }
  }

  /** Cuántas veces seguidas se ha postergado sin que haya avanzado (contando la de ahora). @param array<string,mixed> $task */
  public function pausesInARow(array $task): int
  {
    $id = (int) $task['_ID'];
    $events = (new TaskEventReader($this->db))->events([$id => $task])[$id];
    usort($events, static fn(array $a, array $b): int => [$a['ts'], $a['id']] <=> [$b['ts'], $b['id']]);
    $count = 0;
    foreach ($events as $event) {
      if (in_array($event['tipo'], ['respuesta', 'cita', 'visita', 'estudio', 'decision', 'cotizacion'], true)) $count = 0;
      if ($event['tipo'] === 'postergacion') $count++;
    }
    return $count;
  }

  /**
   * Para Reportes › Motivos de cierre: qué pasó con los clientes de arriendo (o de venta, con el formulario) entre dos momentos y cuántos quedan por confirmar.
   * Las tareas repetidas o que siguen en otra van aparte: no son pérdidas. Cuenta el último cierre de cada tarea.
   * @return array{resultados:list<array{codigo:string,nombre:string,total:int,porcentaje:int}>,total:int,aparte:int,por_confirmar:list<array{tarea:int,nombre:string,detalle:string,fecha:int}>}
   */
  public function summary(int $from, int $to, string $employee = '', string $kind = ClosureCatalog::RENT): array
  {
    $this->ensureTable();
    $topics = self::topics($kind);
    $args = array_merge([$from, $to], $topics);
    $who = ' AND c.`tema` IN (' . implode(',', array_fill(0, count($topics), '?')) . ") AND c.`resultado` <> ''";
    if ($employee !== '') {
      $who .= ' AND c.`id_empleado` = ?';
      $args[] = $employee;
    }
    $rows = $this->db->getResults(
      "SELECT c.`id_tarea`, c.`resultado`, c.`revision`, c.`detalle`, c.`fecha` FROM `{$this->table}` c INNER JOIN (SELECT MAX(`id`) AS `id` FROM `{$this->table}` WHERE `accion` = 'cierre' GROUP BY `id_tarea`) u ON u.`id` = c.`id`"
      . " WHERE c.`fecha` BETWEEN ? AND ?{$who} ORDER BY c.`fecha` DESC",
      $args
    );
    $counts = [];
    $pending = [];
    $aside = 0;
    foreach ($rows as $row) {
      $code = (string) $row['resultado'];
      if (in_array($code, ClosureCatalog::LINKED, true)) {
        $aside++;
        continue;
      }
      $counts[$code] = ($counts[$code] ?? 0) + 1;
      if ($row['revision'] === self::TO_CONFIRM && count($pending) < 100) {
        $pending[] = ['tarea' => (int) $row['id_tarea'], 'nombre' => ClosureCatalog::resultLabel($code, $kind), 'detalle' => (string) $row['detalle'] !== '' ? (string) $row['detalle'] : 'Sin soporte de que el cliente lo confirmó.', 'fecha' => (int) $row['fecha']];
      }
    }
    // Las que se cerraron solas al entregar el inmueble (acta de entrega del panel inmobiliario) o con Marcar inmueble vendido no
    // pasan por el formulario. En venta solo se suman si ya hay cierres con él: antes no habría con qué compararlas.
    if ($kind === ClosureCatalog::RENT || $counts !== []) $counts['R01'] = ($counts['R01'] ?? 0) + $this->wonAlone($from, $to, $employee, $kind);
    $counts = array_filter($counts);
    arsort($counts);
    $total = array_sum($counts);
    $list = [];
    foreach ($counts as $code => $count) {
      $list[] = ['codigo' => (string) $code, 'nombre' => ClosureCatalog::resultLabel((string) $code, $kind), 'total' => $count, 'porcentaje' => (int) round($count * 100 / $total)];
    }
    return ['resultados' => $list, 'total' => $total, 'aparte' => $aside, 'por_confirmar' => $pending];
  }

  /** @return list<string> Temas de tarea de ese negocio. */
  private static function topics(string $kind): array
  {
    return array_values(array_filter(CommercialTicketsRepository::COMMERCIAL_TOPICS, static fn(string $topic): bool => ClosureCatalog::kind(['tema_ayuda' => $topic]) === $kind));
  }

  /** Tareas que quedaron Entregado (o Vendido, con su venta registrada) sin cerrarse con el formulario: el cliente hizo el negocio con nosotros. */
  private function wonAlone(int $from, int $to, string $employee, string $kind): int
  {
    $topics = self::topics($kind);
    $args = array_merge($topics, [$kind === ClosureCatalog::SALE ? 'Vendido' : 'Entregado', $from, $to]);
    $who = '';
    if ($employee !== '') {
      $who = ' AND TRIM(CAST(t.`id_empleado` AS CHAR)) = ?';
      $args[] = $employee;
    }
    return (int) $this->db->getVar(
      'SELECT COUNT(*) FROM `' . $this->db->table('jet_cct_tickets') . '` t WHERE t.`tema_ayuda` IN (' . implode(',', array_fill(0, count($topics), '?')) . ")"
      . " AND TRIM(t.`estado_comercial`) = ? AND (COALESCE(t.`fecha_actualizacion`, 0) + 0) BETWEEN (? + 0) AND (? + 0){$who}"
      // Que la tarea diga Vendido no prueba que la venta sea nuestra (SaleReviews).
      . ($kind === ClosureCatalog::SALE ? ' AND EXISTS (SELECT 1 FROM `' . $this->db->table('jet_cct_inmuebles_vendidos') . '` v WHERE CAST(v.`id__ticket` AS DECIMAL(20)) = t.`_ID`)' : '')
      . " AND NOT EXISTS (SELECT 1 FROM `{$this->table}` c WHERE c.`id_tarea` = t.`_ID` AND c.`accion` = 'cierre')",
      $args
    );
  }

  /** @param list<string> $states */
  private function study(int $task, array $states): int
  {
    $marks = implode(',', array_fill(0, count($states), '?'));
    return (int) $this->db->getVar('SELECT `_ID` FROM `' . $this->db->table('jet_cct_estudios_aseguradoras') . "` WHERE `id_ticket` = ? AND TRIM(`estado`) IN ({$marks}) ORDER BY `_ID` DESC LIMIT 1", array_merge([(string) $task], $states));
  }

  /** @param array<string,mixed> $task */
  private function attempts(array $task): int
  {
    $id = (int) $task['_ID'];
    return count(array_filter((new TaskEventReader($this->db))->events([$id => $task])[$id], static fn(array $event): bool => $event['tipo'] === 'intento'));
  }

  private function ensureTable(): void
  {
    if ($this->ready) {
      return;
    }
    if ($this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
      $this->db->pdo()->exec(
        "CREATE TABLE IF NOT EXISTS `{$this->table}` (
          `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          `token` CHAR(32) NOT NULL,
          `id_tarea` BIGINT UNSIGNED NOT NULL,
          `accion` VARCHAR(15) NOT NULL,
          `resultado` VARCHAR(3) NOT NULL DEFAULT '',
          `motivo` VARCHAR(120) NOT NULL DEFAULT '',
          `motivo_codigo` VARCHAR(3) NOT NULL DEFAULT '',
          `motivo_secundario` VARCHAR(120) NOT NULL DEFAULT '',
          `motivo_fuente` VARCHAR(15) NOT NULL DEFAULT '',
          `canal` VARCHAR(20) NOT NULL DEFAULT '',
          `soporte_tipo` VARCHAR(15) NOT NULL DEFAULT '',
          `soporte_id` VARCHAR(20) NOT NULL DEFAULT '',
          `inmobiliaria` VARCHAR(180) NOT NULL DEFAULT '',
          `ofrecido` VARCHAR(12) NOT NULL DEFAULT '',
          `barrio_final` VARCHAR(120) NOT NULL DEFAULT '',
          `canon_final` BIGINT NULL,
          `tarea_relacionada` BIGINT UNSIGNED NOT NULL DEFAULT 0,
          `intentos` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
          `pausa_acordada` VARCHAR(12) NOT NULL DEFAULT '',
          `proxima_accion` VARCHAR(200) NOT NULL DEFAULT '',
          `fecha_retomar` BIGINT NOT NULL DEFAULT 0,
          `no_contactar` TINYINT(1) NOT NULL DEFAULT 0,
          `detalle` VARCHAR(300) NOT NULL DEFAULT '',
          `revision` VARCHAR(15) NOT NULL DEFAULT '',
          `tema` VARCHAR(60) NOT NULL DEFAULT '',
          `id_empleado` VARCHAR(40) NOT NULL DEFAULT '',
          `autor` VARCHAR(40) NOT NULL DEFAULT '',
          `estado_previo` VARCHAR(60) NOT NULL DEFAULT '',
          `fecha` BIGINT NOT NULL,
          `version` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
          `editado` BIGINT NOT NULL DEFAULT 0,
          PRIMARY KEY (`id`),
          UNIQUE KEY `tarea_token` (`id_tarea`, `token`),
          KEY `accion_fecha` (`accion`, `fecha`),
          KEY `revision` (`revision`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
      );
    }
    $this->addColumns();
    $this->ready = true;
  }

  /** Las que llegaron después de crear la tabla (fases 10 y 15). */
  private function addColumns(): void
  {
    try {
      $this->db->getVar("SELECT `motivo_secundario` FROM `{$this->table}` LIMIT 1");
      return;
    } catch (\PDOException) {
      // Faltan: se agregan abajo.
    }
    foreach (['version' => 'SMALLINT NOT NULL DEFAULT 1', 'editado' => 'BIGINT NOT NULL DEFAULT 0', 'motivo_secundario' => "VARCHAR(120) NOT NULL DEFAULT ''"] as $column => $type) {
      try {
        $this->db->pdo()->exec("ALTER TABLE `{$this->table}` ADD COLUMN {$column} {$type}");
      } catch (\PDOException $exception) {
        // Otra petición la agregó al mismo tiempo.
        if (!str_contains(strtolower($exception->getMessage()), 'duplicate column')) throw $exception;
      }
    }
  }
}
