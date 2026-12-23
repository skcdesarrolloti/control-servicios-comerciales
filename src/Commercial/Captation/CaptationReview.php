<?php

declare(strict_types=1);

namespace SCM\Commercial\Captation;

use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\CommercialSlaService;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Commercial\FollowUp\FollowUpPolicy;
use SCM\Commercial\FollowUp\FollowUpRunner;
use SCM\Commercial\FollowUp\FollowUpTrial;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\TaskTouch;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\ColombiaBusinessCalendar;

/**
 * Captaciones por revisar: tareas de captación con algo que no cuadra o que se está quedando quieto. Cada cosa se calcula al
 * momento con los datos de la tarea, así que se quita sola cuando se corrige; nada se corrige solo.
 *
 * El aviso sale desde bin/follow-up-worker.php: primero al responsable y, si pasa el plazo sin resolverse, a los marcados en
 * Notificaciones internas. Una cita sin cumplir va a los dos de una vez. Lo que ya estaba antes de activarlo solo se ve en
 * la lista: no avisa. En prueba (CaptationTrial), solo avisa de las tareas de esa persona y solo a ella.
 */
final class CaptationReview
{
  public const VIEW = 'captaciones_revisar';
  public const ACTION = 'captacion_revisar';
  public const EVENT = 'captacion_por_revisar';
  /** Desde cuándo se revisan las tareas ya cerradas; las abiertas entran todas. */
  public const SINCE = '2026-01-01';
  public const DEFAULT_HOURS = 16;
  /** Desde cuándo se avisa y a quién aplicaba. */
  public const SETTING = 'commercial_captation_review';
  public const PER_PAGE = 50;
  private const DAY = 86400;

  /** Regla => [título, qué significa, qué hacer]. */
  public const RULES = [
    'sin_inmueble' => ['Captada sin inmueble', 'Se cerró como Captado o Recaptado y no se sabe con qué inmueble.', 'Liga el inmueble con su código.'],
    'publicada_sin_cerrar' => ['Publicada, pero no figura captada', 'El inmueble se publicó y la tarea quedó con otro resultado.', 'Liga el inmueble y ciérrala como captada, o indica por qué no corresponde.'],
    'estado_contradictorio' => ['Estados que no coinciden', 'La tarea está cerrada con un estado comercial abierto, o al revés.', 'Actívala o ciérrala con el resultado que corresponde.'],
    'sin_original' => ['Repetida o trasladada sin la otra tarea', 'Se cerró como Duplicado o Trasladado y no dice cuál es la otra tarea.', 'Escribe el número de la otra tarea.'],
    'traslado_por_aceptar' => ['Traslado sin aceptar', 'Quien la recibió todavía no la ha aceptado.', 'Acéptala o devuélvela desde la ventana de la tarea.'],
    'cita_sin_cumplir' => ['Cita sin cumplir', 'La cita ya pasó y no se marcó como realizada.', 'Marca la cita como realizada o prográmala de nuevo con el propietario.'],
    'retoma_vencida' => ['Pasó la fecha para retomarla', 'Está postergada y la fecha ya pasó.', 'Retómala o ponle una fecha nueva.'],
    'sin_fecha_retomar' => ['Postergada sin fecha', 'Nadie sabe cuándo hay que retomarla.', 'Ponle fecha para retomarla.'],
    'sin_proximo_paso' => ['Sin próximo paso', 'Está abierta, sin movimiento y sin una cita por venir.', 'Contacta al propietario y agenda lo que sigue.'],
  ];
  /** Avisan a supervisión de una vez. */
  private const URGENT = ['cita_sin_cumplir'];

  private CaptationClosing $closing;
  /** A quién aplica (CaptationTrial::scope). */
  private string $only;
  /** @var \Closure(int,array<string,mixed>,array<string,mixed>,?list<array<string,mixed>>):void */
  private \Closure $notify;

  public function __construct(private Database $db, private Settings $settings, ?string $only = null, ?\Closure $notify = null)
  {
    $this->only = $only ?? CaptationTrial::scope($settings);
    $this->closing = new CaptationClosing($db);
    $this->notify = $notify ?? function (int $id, array $task, array $notice, ?array $supervisors): void {
      $notifier = new CommercialCallsNotifier($this->db, $this->settings);
      if ($notice['nivel'] < 3) $notifier->followUpAlert($id, $task, $notice);
      else $notifier->followUpEscalated($id, $task, $notice, $supervisors, self::EVENT);
    };
  }

  /** Horas hábiles para resolver antes de avisar a supervisión (Configuración › Alertas de seguimiento). */
  public static function hours(Settings $settings): int
  {
    $stored = $settings->get(FollowUpPolicy::SETTING, []);
    $hours = is_array($stored) ? (int) ($stored['captacion_horas'] ?? 0) : 0;
    return $hours > 0 ? $hours : self::DEFAULT_HOURS;
  }

  /**
   * Tareas de captación que se revisan. @param string|null $employee null: todo el equipo; '' no ve nada.
   * @return array<int,array<string,mixed>>
   */
  private function tasks(?string $employee, int $only = 0): array
  {
    if ($employee === '') return [];
    $table = $this->db->table('jet_cct_tickets');
    $columns = ['_ID', 'fecha', 'fecha_actualizacion', 'cct_modified', 'cct_created', 'tema_ayuda', 'estado', 'estado_comercial', 'id_empleado', 'nombre_empleado', 'solicitante', 'asunto', 'id_inmueble_data'];
    $resume = (new CommercialTicketsRepository($this->db))->hasResumeColumn();
    if ($resume) $columns[] = CommercialTicketsRepository::RESUME_COLUMN;
    $closed = CommercialStatusCatalog::CLOSED;
    $sql = 'SELECT `' . implode('`, `', $columns) . "` FROM `{$table}` WHERE (`tema_ayuda` LIKE 'Capta%' OR `tema_ayuda` LIKE 'Recapta%') AND (`fecha` >= ? OR (COALESCE(`estado`, '') <> 'Cerrado' AND COALESCE(`estado_comercial`, '') NOT IN (" . implode(',', array_fill(0, count($closed), '?')) . ')))';
    $args = array_merge([self::since()], $closed);
    if ($employee !== null) { $sql .= ' AND `id_empleado` = ?'; $args[] = $employee; }
    if ($only > 0) { $sql .= ' AND `_ID` = ?'; $args[] = $only; }
    $out = [];
    foreach ($this->db->getResults($sql, $args) as $row) {
      if (CaptationTrial::isCaptation($row)) $out[(int) $row['_ID']] = $row + ['scm_con_fecha' => $resume];
    }
    return $out;
  }

  private static function zone(): \DateTimeZone
  {
    return new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE);
  }

  private static function since(): int
  {
    return (new \DateTimeImmutable(self::SINCE, self::zone()))->getTimestamp();
  }

  /**
   * Lo que hay por revisar en esas tareas, sin guardar nada.
   * @param array<int,array<string,mixed>> $tasks
   * @return list<array{tarea:int,regla:string,ciclo:string,desde:int,detalle:string,codigo:string,fila:array<string,mixed>}>
   */
  private function evaluate(array $tasks, int $now): array
  {
    $ids = array_keys($tasks);
    $linked = $this->closing->linked($ids);
    $said = $this->publishedInMessages(array_values(array_filter($ids, static fn(int $id): bool => !isset($linked[$id]))));
    $related = $this->closing->relatedTasks($ids);
    $handoffs = (new CaptationHandoff($this->db, $this->only))->allPending();
    $open = array_filter($tasks, static fn(array $task): bool => CommercialStatusCatalog::isOpen((string) $task['estado_comercial'], (string) $task['estado']));
    $events = $this->appointments(array_keys($open));
    $sla = new CommercialSlaService($this->db);
    $out = [];
    foreach ($tasks as $id => $task) {
      $commercial = trim((string) $task['estado_comercial']);
      $general = trim((string) $task['estado']);
      $closed = CommercialStatusCatalog::isClosed($commercial, $general);
      $created = (int) $task['fecha'];
      $last = max((int) $task['fecha_actualizacion'], (int) strtotime((string) $task['cct_modified']), $created);
      $add = static function (string $rule, int $since, string $detail = '', string $cycle = '', string $code = '') use (&$out, $id, $task): void {
        $out[] = ['tarea' => $id, 'regla' => $rule, 'ciclo' => $cycle, 'desde' => $since, 'detalle' => $detail, 'codigo' => $code, 'fila' => $task];
      };
      $codes = array_map('strval', array_keys($linked[$id] ?? []));
      $captured = isset(CaptationClosing::WITH_PROPERTY[$commercial]);
      $repeated = in_array($commercial, CaptationClosing::LINKED, true);
      if ($captured && $codes === []) {
        $hint = $said[$id] ?? '';
        $add('sin_inmueble', $last, $hint !== '' ? 'El mensaje al propietario menciona el inmueble #' . $hint : '', '', $hint);
      }
      $published = '';
      if (!$captured && !$repeated) {
        foreach ($linked[$id] ?? [] as $code => $property) {
          if (CaptationClosing::published($property) && (int) $property['fecha_publicacion'] >= $created - self::DAY) { $published = (string) $code; break; }
        }
        $published = $published !== '' ? $published : ($said[$id] ?? '');
        if ($published !== '') $add('publicada_sin_cerrar', $last, 'Inmueble #' . $published . ' · la tarea está en ' . ($commercial !== '' ? $commercial : 'sin estado'), '', $published);
      }
      // Una sola alerta por contradicción: si ya se sabe que se publicó, no se repite como estados que no coinciden.
      if ($published === '' && ($general === 'Cerrado') !== in_array($commercial, CommercialStatusCatalog::CLOSED, true)) {
        $add('estado_contradictorio', $last, 'Estado ' . ($general !== '' ? $general : 'vacío') . ' y estado comercial ' . ($commercial !== '' ? $commercial : 'vacío'));
      }
      if ($repeated && !isset($related[$id])) $add('sin_original', $last, 'Cerrada como ' . $commercial);
      if ($closed) continue;
      if (isset($handoffs[$id])) {
        $h = $handoffs[$id];
        $add('traslado_por_aceptar', (int) $h['fecha'], 'La recibió ' . $h['para_nombre'] . ($h['de_nombre'] !== '' ? '. Mientras tanto responde ' . $h['de_nombre'] : ''), (string) $h['id']);
      }
      if (CommercialStatusCatalog::isPostponed($commercial, $general)) {
        $resume = (int) ($task[CommercialTicketsRepository::RESUME_COLUMN] ?? 0);
        // La retoma automática corre a las 7:00 a. m. del día hábil: solo cuenta como vencida si pasó de largo.
        if ($resume > 0 && $this->businessDaysSince($resume, $now) > 1) $add('retoma_vencida', $resume, 'Era para el ' . self::date($resume), (string) $resume);
        if ($resume <= 0 && $task['scm_con_fecha']) $add('sin_fecha_retomar', $last);
        continue;
      }
      $upcoming = false;
      foreach ($events[$id] ?? [] as $event) {
        if ($event['fin'] >= $now) $upcoming = true;
        elseif ($event['estado'] === 'No' && $this->businessDaysSince($event['fin'], $now) >= 1) $add('cita_sin_cumplir', $event['fin'], 'Era el ' . self::date($event['fin']), (string) $event['id']);
      }
      if (!$upcoming && ColombiaBusinessCalendar::elapsedDays($last, $now) > (int) $sla->ruleFor((string) $task['tema_ayuda'])['overdue_after']) {
        $add('sin_proximo_paso', $last, 'Último movimiento: ' . self::date($last), (string) $last);
      }
    }
    return $out;
  }

  private static function date(int $at): string
  {
    return (new \DateTimeImmutable('@' . $at))->setTimezone(self::zone())->format('d/m/Y');
  }

  private function businessDaysSince(int $from, int $now): int
  {
    $day = (new \DateTimeImmutable('@' . $from))->setTimezone(self::zone())->setTime(0, 0);
    $today = (new \DateTimeImmutable('@' . $now))->setTimezone(self::zone())->setTime(0, 0);
    $count = 0;
    while ($day < $today && $count < 5) {
      $day = $day->modify('+1 day');
      if (ColombiaBusinessCalendar::isBusinessDay($day)) $count++;
    }
    return $count;
  }

  /**
   * El código que el panel le escribió al propietario al publicar («Su inmueble código 91371 ha sido publicado»), si es el
   * único que menciona y ese inmueble existe. Es una pista para quien revisa: no liga nada.
   * @param list<int> $tasks
   * @return array<int,string>
   */
  private function publishedInMessages(array $tasks): array
  {
    $found = [];
    foreach (array_chunk($tasks, 400) as $ids) {
      $rows = $this->db->getResults('SELECT `id_ticket`, `respuesta` FROM `' . $this->db->table('jet_cct_historial_del_ticket') . '` WHERE `id_ticket` IN (' . implode(',', array_fill(0, count($ids), '?')) . ") AND `respuesta` LIKE '%ha sido publicado%'", array_map('strval', $ids));
      foreach ($rows as $row) {
        $text = (string) preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string) $row['respuesta'], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (preg_match_all('/inmueble\s+c[oó]digo\s*#?\s*(\d{4,8})\s*,?\s*ha sido publicado/iu', $text, $match) > 0) foreach ($match[1] as $code) $found[(int) $row['id_ticket']][$code] = true;
      }
    }
    $out = [];
    foreach ($found as $task => $codes) {
      $code = (string) array_key_first($codes);
      if (count($codes) === 1 && $this->closing->property($code) !== null) $out[$task] = $code;
    }
    return $out;
  }

  /** @param list<int> $tasks @return array<int,list<array{id:int,fin:int,estado:string}>> */
  private function appointments(array $tasks): array
  {
    $out = [];
    foreach (array_chunk($tasks, 400) as $ids) {
      $rows = $this->db->getResults('SELECT `id`, `id_ticket`, `fecha_fin`, `estado` FROM `calendario_actividades` WHERE `id_ticket` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
      foreach ($rows as $row) {
        $end = date_create_immutable((string) $row['fecha_fin'], self::zone());
        $state = trim((string) $row['estado']);
        if ($end !== false && !str_starts_with(mb_strtolower($state), 'cancel')) $out[(int) $row['id_ticket']][] = ['id' => (int) $row['id'], 'fin' => $end->getTimestamp(), 'estado' => $state];
      }
    }
    return $out;
  }

  /** @param array{tarea:int,regla:string,ciclo:string} $item */
  private static function key(array $item): string
  {
    return $item['tarea'] . '|' . $item['regla'] . '|' . $item['ciclo'];
  }

  /**
   * El listado de la vista.
   * @param array<string,mixed> $input cr_regla, cr_empleado, cr_q, cr_page
   * @param string|null $employee null: todo el equipo
   * @return array{rows:list<array<string,mixed>>,counts:array<string,int>,total:int,filters:array{regla:string,empleado:string,q:string},employees:array<string,string>,page:int,pages:int}
   */
  public function listing(array $input, ?string $employee, int $now): array
  {
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? mb_substr(trim((string) $input[$key]), 0, 80) : '';
    $filters = ['regla' => isset(self::RULES[$text('cr_regla')]) ? $text('cr_regla') : '', 'empleado' => $text('cr_empleado'), 'q' => $text('cr_q')];
    $hidden = [];
    foreach ($this->db->getResults('SELECT `id_tarea`, `regla`, `ciclo` FROM `' . CaptationTables::name($this->db, CaptationTables::REVIEWS) . "` WHERE `estado` = 'descartada'") as $row) $hidden[$row['id_tarea'] . '|' . $row['regla'] . '|' . $row['ciclo']] = true;
    $items = array_filter($this->evaluate($this->tasks($employee), $now), static fn(array $item): bool => !isset($hidden[self::key($item)]));
    $employees = [];
    foreach ($employee === null ? $items : [] as $item) {
      $who = trim((string) $item['fila']['id_empleado']);
      if ($who !== '' && $who !== '0') $employees[$who] = trim((string) $item['fila']['nombre_empleado']) ?: 'Funcionario ' . $who;
    }
    asort($employees);
    $needle = mb_strtolower(ltrim($filters['q'], '#'), 'UTF-8');
    $items = array_filter($items, static fn(array $item): bool => ($employee !== null || $filters['empleado'] === '' || (string) $item['fila']['id_empleado'] === $filters['empleado'])
      && ($needle === '' || (string) $item['tarea'] === $needle || $item['codigo'] === $needle || str_contains(mb_strtolower((string) $item['fila']['solicitante'], 'UTF-8'), $needle)));
    $counts = ['' => count($items)] + array_fill_keys(array_keys(self::RULES), 0);
    foreach ($items as $item) $counts[$item['regla']]++;
    if ($filters['regla'] !== '') $items = array_filter($items, static fn(array $item): bool => $item['regla'] === $filters['regla']);
    $order = array_flip(array_keys(self::RULES));
    usort($items, static fn(array $a, array $b): int => [$order[$a['regla']], $b['desde'], $b['tarea']] <=> [$order[$b['regla']], $a['desde'], $a['tarea']]);
    $total = count($items);
    $pages = max(1, (int) ceil($total / self::PER_PAGE));
    $page = min($pages, max(1, (int) $text('cr_page')));
    return ['rows' => array_slice($items, ($page - 1) * self::PER_PAGE, self::PER_PAGE), 'counts' => $counts, 'total' => $total, 'filters' => $filters, 'employees' => $employees, 'page' => $page, 'pages' => $pages];
  }

  /**
   * Una cosa por revisar de esa tarea, si sigue pendiente y la persona puede verla.
   * @param list<string> $rules
   * @return array<string,mixed>
   */
  private function item(int $task, array $rules, string $cycle, ?string $employee, int $now): array
  {
    foreach ($this->evaluate($this->tasks($employee, $task), $now) as $item) {
      if (in_array($item['regla'], $rules, true) && $item['ciclo'] === $cycle) return $item;
    }
    throw new \InvalidArgumentException('Esto ya no está por revisar. Actualiza la lista.');
  }

  /**
   * Liga el inmueble a la tarea. Si la tarea no figuraba como captada, además la deja cerrada como Captado o Recaptado,
   * según el inmueble: es lo mismo que hace el panel al publicarlo. Para eso la persona debe poder cerrar tareas.
   * @return array{message:string,nota:string}
   */
  public function link(int $task, string $code, bool $canClose, string $author, ?string $employee, int $now): array
  {
    $item = $this->item($task, $canClose ? ['sin_inmueble', 'publicada_sin_cerrar'] : ['sin_inmueble'], '', $employee, $now);
    $row = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$task]) ?? [];
    $property = $this->closing->checkProperty($code, $task);
    $before = trim((string) $row['estado_comercial']);
    $status = isset(CaptationClosing::WITH_PROPERTY[$before]) && $this->closing->kind($property, $task) === '' ? $before : $this->closing->resultFor($property, $task);
    $change = $status !== $before || trim((string) $row['estado']) !== 'Cerrado';
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      if ($change) $this->db->update($this->db->table('jet_cct_tickets'), ['estado' => 'Cerrado', 'estado_comercial' => $status] + TaskTouch::stamp($now), ['_ID' => $task]);
      $this->closing->record($row, ['estado' => $status, 'inmueble' => $property, 'tipo' => CaptationClosing::WITH_PROPERTY[$status], 'tarea_relacionada' => 0, 'nota' => ''], $author, $now);
      $pdo->commit();
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $exception;
    }
    $note = 'Inmueble #' . $property['codigo'] . ' ligado a la tarea desde Captaciones por revisar' . ($change ? '. Estado comercial actualizado de "' . ($before ?: 'Sin estado') . '" a "' . $status . '"' : '');
    return ['message' => 'Inmueble #' . $property['codigo'] . ' ligado a la tarea #' . $item['tarea'] . ($change ? ', que quedó como ' . $status : '') . '.', 'nota' => $note . '.'];
  }

  /** Cuál es la otra tarea de un duplicado o un traslado. @return array{message:string,nota:string} */
  public function setOriginal(int $task, mixed $other, string $author, ?string $employee, int $now): array
  {
    $item = $this->item($task, ['sin_original'], '', $employee, $now);
    $status = trim((string) $item['fila']['estado_comercial']);
    $id = $this->closing->otherTask($task, $other, $status === 'Duplicado');
    $this->closing->record($item['fila'], ['estado' => $status, 'inmueble' => null, 'tipo' => '', 'tarea_relacionada' => $id, 'nota' => ''], $author, $now);
    return ['message' => 'Guardado: la tarea #' . $task . ' queda relacionada con la #' . $id . '.', 'nota' => ($status === 'Duplicado' ? 'Es la misma captación de la tarea #' : 'Sigue en la tarea #') . $id . '.'];
  }

  /**
   * Quitarla de la lista porque no hay nada que corregir, con el porqué. Nadie lo hace con sus propias tareas.
   * @return array{message:string,nota:string}
   */
  public function dismiss(int $task, string $rule, string $cycle, string $note, string $author, ?string $employee, int $now): array
  {
    $item = $this->item($task, [$rule], $cycle, $employee, $now);
    $note = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($note))), 0, 500);
    if (mb_strlen($note) < 5) throw new \InvalidArgumentException('Escribe por qué no hay nada que corregir.');
    if ($author === '' || $author === trim((string) $item['fila']['id_empleado'])) throw new \InvalidArgumentException('Lo decide otra persona, no el responsable de la tarea.');
    $this->store($item, ['estado' => 'descartada', 'resuelta' => $now, 'nota' => $note, 'decidio' => $author], $now);
    return ['message' => 'Listo: ya no sale en la lista.', 'nota' => 'Captaciones por revisar › ' . self::RULES[$rule][0] . ': no hay nada que corregir. ' . $note];
  }

  /** @param array<string,mixed> $item @param array<string,mixed> $data */
  private function store(array $item, array $data, int $now): void
  {
    $table = CaptationTables::name($this->db, CaptationTables::REVIEWS);
    $where = ['id_tarea' => $item['tarea'], 'regla' => $item['regla'], 'ciclo' => $item['ciclo']];
    $id = $this->db->getVar("SELECT `id` FROM `{$table}` WHERE `id_tarea` = ? AND `regla` = ? AND `ciclo` = ? LIMIT 1", array_values($where));
    if ($id !== null) $this->db->update($table, $data, ['id' => (int) $id]);
    else $this->db->insert($table, $where + $data + ['id_empleado' => trim((string) $item['fila']['id_empleado']), 'detectada' => $now]);
  }

  /**
   * Avisa lo nuevo y lo que pasó su plazo. La primera corrida solo apunta lo que ya había, sin avisar.
   * @return array{revisadas:int,avisos:int,resueltas:int}
   */
  public function run(int $now): array
  {
    if ($this->only === ModuleActivation::OFF) return ['revisadas' => 0, 'avisos' => 0, 'resueltas' => 0];
    $first = $this->start($now);
    $clock = FollowUpPolicy::from($this->settings)->clock();
    $limit = self::hours($this->settings) * 60;
    $table = CaptationTables::name($this->db, CaptationTables::REVIEWS);
    $saved = [];
    foreach ($this->db->getResults("SELECT * FROM `{$table}`") as $row) $saved[$row['id_tarea'] . '|' . $row['regla'] . '|' . $row['ciclo']] = $row;
    $supervisors = FollowUpTrial::supervisors($this->db, $this->only);
    $items = $this->evaluate($this->tasks($this->only === '' ? null : $this->only), $now);
    $sent = 0;
    $current = [];
    foreach ($items as $item) {
      $key = self::key($item);
      $current[$key] = true;
      $row = $saved[$key] ?? null;
      if ($row !== null && $row['estado'] === 'descartada') continue;
      if ($first) {
        if ($row === null) $this->store($item, ['estado' => 'anterior'], $now);
        continue;
      }
      if ($row !== null && $row['estado'] === 'anterior') continue;
      $new = $row === null || $row['estado'] !== 'abierta';
      $due = $new ? $clock->addMinutes($now, $limit) : (int) $row['limite'];
      $level = $new ? 0 : (int) $row['nivel'];
      $assigned = !in_array(trim((string) $item['fila']['id_empleado']), ['', '0'], true);
      if ($level < 2 && $assigned) { $sent += $this->send($item, 2, $due, null, $now); $level = 2; }
      if ($level < 3 && (!$assigned || $now >= $due || in_array($item['regla'], self::URGENT, true))) { $sent += $this->send($item, 3, $due, $supervisors, $now); $level = 3; }
      if ($new || $level !== (int) $row['nivel']) {
        $this->store($item, ['estado' => 'abierta', 'nivel' => $level, 'limite' => $due, 'resuelta' => 0, 'id_empleado' => trim((string) $item['fila']['id_empleado'])] + ($new ? ['detectada' => $now] : []), $now);
      }
    }
    $resolved = 0;
    foreach ($saved as $key => $row) {
      if (in_array($row['estado'], ['abierta', 'anterior'], true) && !isset($current[$key]) && CaptationTrial::includes((string) $row['id_empleado'], $this->only)) {
        $this->db->update($table, ['estado' => 'resuelta', 'resuelta' => $now], ['id' => (int) $row['id']]);
        $resolved++;
      }
    }
    return ['revisadas' => count($items), 'avisos' => $sent, 'resueltas' => $resolved];
  }

  /** @param array<string,mixed> $item @param list<array<string,mixed>>|null $supervisors */
  private function send(array $item, int $level, int $due, ?array $supervisors, int $now): int
  {
    try {
      $task = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$item['tarea']]) ?? $item['fila'];
      [$title, , $action] = self::RULES[$item['regla']];
      ($this->notify)($item['tarea'], $task, ['nivel' => $level, 'motivo' => $title . ($item['detalle'] !== '' ? ': ' . $item['detalle'] : ''), 'limite' => FollowUpRunner::moment($due, $now), 'accion' => $action,
        'clave' => 'captacion.' . $item['regla'] . '.' . ($item['ciclo'] !== '' ? $item['ciclo'] : $item['desde']) . '.' . $level], $supervisors);
      return 1;
    } catch (\Throwable $exception) {
      error_log('[captacion:aviso] Tarea #' . $item['tarea'] . ': ' . $exception->getMessage());
      return 0;
    }
  }

  /** Si es la primera corrida (o cambió a quién aplica): lo que ya había no avisa. */
  private function start(int $now): bool
  {
    $stored = $this->settings->get(self::SETTING, []);
    $stored = is_array($stored) ? $stored : [];
    if ((int) ($stored['desde'] ?? 0) > 0 && (string) ($stored['solo'] ?? '') === $this->only) return false;
    $this->settings->set(self::SETTING, ['desde' => $now, 'solo' => $this->only], 0, true);
    $this->settings->refresh();
    return true;
  }
}
