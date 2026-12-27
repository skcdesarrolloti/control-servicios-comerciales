<?php

declare(strict_types=1);

namespace SCM\Commercial\Contact;

use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\FollowUp\FollowUpTrial;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\ColombiaBusinessCalendar;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;

/**
 * Solicitudes de datos personales (Ley 1581 de 2012): que se eliminen, que se corrijan o que se diga qué datos hay. Son gratis,
 * llevan radicado, responsable, plazo, decisión y respuesta. El panel no borra ni cambia ningún dato: lo hace una persona según
 * lo que se decida, y aquí queda lo que se respondió.
 *
 * Plazos de la ley, en días hábiles desde el día siguiente al recibo: consultas 10 (y 5 más de prórroga, artículo 14); reclamos,
 * que son eliminar o corregir, 15 (y 8 más, artículo 15). La prórroga se le informa a la persona antes de que se venza.
 *
 * Tabla wp_scm_data_requests: solo se agregan filas (abrir, prorroga, responder).
 */
final class DataRequests
{
  public const EVENT = 'datos_solicitud';
  /** tipo => [nombre, días hábiles, días de prórroga] */
  public const TYPES = [
    'supresion' => ['Eliminar sus datos', 15, 8],
    'rectificacion' => ['Corregir sus datos', 15, 8],
    'consulta' => ['Saber qué datos tenemos', 10, 5],
  ];
  public const DECISIONS = ['procede' => 'Se hizo lo que pidió', 'parcial' => 'Se hizo una parte', 'no_procede' => 'No procede'];
  /** Desde cuántos días hábiles antes se recuerda. */
  private const WARN_DAYS = 3;
  private const DIGEST = 'commercial_data_requests_digest';

  private string $table;
  private bool $ready = false;
  /** @var callable(string|list<string>,string,string,array<string,mixed>):void */
  private $enqueue;

  /** @param (callable(string|list<string>,string,string,array<string,mixed>):void)|null $enqueue */
  public function __construct(private Database $db, private Settings $settings, ?callable $enqueue = null)
  {
    $this->table = $db->table('scm_data_requests');
    $this->enqueue = $enqueue ?? [new EmailQueue($db), 'enqueue'];
  }

  /**
   * @param array<string,mixed> $input tipo, registros o dato, recibida, fuente, referencia, detalle, token
   * @return array{radicado:string,message:string}
   * @throws \InvalidArgumentException Con lo que falta.
   */
  public function open(array $input, string $actor, int $now): array
  {
    $text = ContactRestrictions::reader($input);
    if ($actor === '') throw new \InvalidArgumentException('No se sabe quién eres: vuelve a entrar al panel.');
    $token = $text('token', 40);
    if (preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) throw new \InvalidArgumentException('Vuelve a abrir la ventana.');
    $this->ensureTable();
    $same = $this->db->getVar("SELECT `radicado` FROM `{$this->table}` WHERE `token` = ? LIMIT 1", [$token]);
    if ($same !== null) return ['radicado' => (string) $same, 'message' => 'Ya estaba guardada con el radicado ' . $same . '.'];
    $type = $text('tipo', 20);
    if (!isset(self::TYPES[$type])) throw new \InvalidArgumentException('Elige qué pidió la persona.');
    [$name, $data, $refs] = (new ContactRestrictions($this->db))->person($input, $text('dato', 120));
    $day = $text('recibida', 10);
    $received = $day === '' ? self::day($now) : \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE));
    if ($received === false || ($day !== '' && $received->format('Y-m-d') !== $day) || $received->getTimestamp() > $now || $received->getTimestamp() < $now - 366 * 86400) throw new \InvalidArgumentException('Escribe qué día la recibimos. No puede ser una fecha futura.');
    $source = $text('fuente', 20);
    if (!isset(ContactRestrictions::SOURCES[$source]) || $source === 'rebote') throw new \InvalidArgumentException('Elige cómo la recibimos.');
    $detail = $text('detalle', 300);
    if (mb_strlen($detail, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe qué pidió, con sus palabras.');
    $id = $this->insert(['token' => $token, 'accion' => 'abrir', 'tipo' => $type, 'recibida' => $received->getTimestamp(), 'vence' => self::due($received, self::TYPES[$type][1]), 'fuente' => $source, 'referencia' => $text('referencia', 80), 'detalle' => $detail,
      'nombre' => $name, 'celulares' => implode(',', $data['celulares']), 'correos' => implode(',', $data['correos']), 'documentos' => implode(',', $data['documentos']), 'registros' => implode(',', $refs), 'id_empleado' => $actor, 'fecha' => $now]);
    // El radicado sale del número de la fila: no se repite aunque dos personas registren a la vez.
    $number = 'DP-' . date('Y', $now) . '-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
    $this->db->update($this->table, ['radicado' => $number], ['id' => $id]);
    $row = $this->db->getRow("SELECT * FROM `{$this->table}` WHERE `id` = ?", [$id]) ?? [];
    $this->notify('Solicitud de datos personales ' . $number, '<p>Llegó una solicitud para <b>' . mb_strtolower(self::TYPES[$type][0], 'UTF-8') . '</b>, con el radicado <b>' . $number . '</b>.</p><p>Se responde a más tardar el <b>' . self::show((int) $row['vence']) . '</b>.</p>', $number, $now);
    return ['radicado' => $number, 'message' => 'Solicitud guardada con el radicado ' . $number . '. Se responde a más tardar el ' . self::show((int) $row['vence']) . '.'];
  }

  /** @param array<string,mixed> $input id, motivo */
  public function extend(array $input, string $actor, int $now): string
  {
    $text = ContactRestrictions::reader($input);
    $item = $this->pending((int) $text('id', 12), $actor);
    if ($item['prorroga'] !== null) throw new \InvalidArgumentException('Ya tuvo su prórroga: la ley permite una sola.');
    if ((int) $item['vence'] < self::day($now)->getTimestamp()) throw new \InvalidArgumentException('El plazo ya se venció: no se puede prorrogar. Respóndela cuanto antes.');
    $reason = $text('motivo', 300);
    if (mb_strlen($reason, 'UTF-8') < 10) throw new \InvalidArgumentException('Escribe el motivo de la demora, como se le informó a la persona.');
    if ($text('informada', 2) !== '1') throw new \InvalidArgumentException('Antes de prorrogar hay que informarle a la persona el motivo y la nueva fecha.');
    $due = self::due((new \DateTimeImmutable('@' . (int) $item['vence']))->setTimezone(new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE)), self::TYPES[$item['tipo']][2]);
    $this->insert(['token' => bin2hex(random_bytes(16)), 'accion' => 'prorroga', 'id_solicitud' => (int) $item['id'], 'radicado' => (string) $item['radicado'], 'tipo' => (string) $item['tipo'], 'vence' => $due, 'detalle' => $reason, 'id_empleado' => $actor, 'fecha' => $now]);
    return 'Prórroga guardada: se responde a más tardar el ' . self::show($due) . '.';
  }

  /** @param array<string,mixed> $input id, decision, respuesta, medio, referencia */
  public function answer(array $input, string $actor, int $now): string
  {
    $text = ContactRestrictions::reader($input);
    $item = $this->pending((int) $text('id', 12), $actor);
    $decision = $text('decision', 20);
    if (!isset(self::DECISIONS[$decision])) throw new \InvalidArgumentException('Elige qué se decidió.');
    $answer = $text('respuesta', 300);
    if (mb_strlen($answer, 'UTF-8') < 10) throw new \InvalidArgumentException('Escribe qué se le respondió' . ($decision === 'procede' ? '.' : ' y por qué no se hizo todo.'));
    $medium = $text('medio', 20);
    if (!isset(ContactRestrictions::SOURCES[$medium]) || in_array($medium, ['rebote', 'tarea'], true)) throw new \InvalidArgumentException('Elige por dónde se le respondió.');
    $reference = $text('referencia', 80);
    if (mb_strlen($reference, 'UTF-8') < 3) throw new \InvalidArgumentException('Escribe dónde quedó la prueba de la respuesta.');
    $this->insert(['token' => bin2hex(random_bytes(16)), 'accion' => 'responder', 'id_solicitud' => (int) $item['id'], 'radicado' => (string) $item['radicado'], 'tipo' => (string) $item['tipo'], 'decision' => $decision, 'fuente' => $medium, 'referencia' => $reference, 'detalle' => $answer, 'id_empleado' => $actor, 'fecha' => $now]);
    return 'Respuesta guardada. El radicado ' . $item['radicado'] . ' queda cerrado.';
  }

  /** @return array<string,mixed> */
  private function pending(int $id, string $actor): array
  {
    if ($actor === '') throw new \InvalidArgumentException('No se sabe quién eres: vuelve a entrar al panel.');
    foreach ($this->all() as $item) if ((int) $item['id'] === $id && $item['respuesta'] === null) return $item;
    throw new \InvalidArgumentException('Esa solicitud ya se respondió.');
  }

  /** @return array{abiertas:int,filas:list<array<string,mixed>>} Primero las que se vencen antes; al final, las respondidas. */
  public function listing(string $q, int $now): array
  {
    $q = mb_strtolower(trim($q), 'UTF-8');
    $digits = (string) preg_replace('/\D+/', '', $q);
    $names = [];
    $who = function (string $id) use (&$names): string {
      return $names[$id] ??= trim((string) $this->db->getVar('SELECT `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [$id])) ?: 'Funcionario';
    };
    $today = self::day($now)->getTimestamp();
    $open = $closed = [];
    $count = 0;
    foreach ($this->all() as $item) {
      if ($item['respuesta'] === null) $count++;
      if ($q !== '' && !str_contains(mb_strtolower($item['radicado'] . ' ' . $item['nombre'] . ' ' . $item['correos'], 'UTF-8'), $q) && ($digits === '' || !str_contains($item['celulares'] . ' ' . $item['documentos'], $digits))) continue;
      $answer = $item['respuesta'];
      $row = ['id' => (int) $item['id'], 'radicado' => (string) $item['radicado'], 'tipo' => self::TYPES[$item['tipo']][0], 'nombre' => (string) $item['nombre'], 'datos' => implode(' · ', array_filter([str_replace(',', ', ', (string) $item['celulares']), str_replace(',', ', ', (string) $item['correos']), str_replace(',', ', ', (string) $item['documentos'])])),
        'detalle' => (string) $item['detalle'], 'recibida' => self::show((int) $item['recibida']), 'vence' => self::show((int) $item['vence']), 'quien' => $who((string) $item['id_empleado']), 'prorrogada' => $item['prorroga'] !== null,
        'estado' => $answer !== null ? 'respondida' : ((int) $item['vence'] < $today ? 'vencida' : (self::left($now, (int) $item['vence']) <= self::WARN_DAYS ? 'por_vencer' : 'en_plazo')),
        'respuesta' => $answer === null ? '' : self::DECISIONS[$answer['decision']] . '. ' . $answer['detalle'] . ' (' . self::show((int) $answer['fecha']) . ', ' . $who((string) $answer['id_empleado']) . ', ' . $answer['referencia'] . ')', 'orden' => (int) $item['vence']];
      if ($answer === null) $open[] = $row;
      else $closed[] = $row;
    }
    usort($open, static fn(array $a, array $b): int => $a['orden'] <=> $b['orden']);
    return ['abiertas' => $count, 'filas' => [...$open, ...array_slice(array_reverse($closed), 0, 100)]];
  }

  /** Recuerda una vez al día las que se vencen pronto o ya se vencieron. @return int correos */
  public function remind(int $now): int
  {
    if (ModuleActivation::scope($this->settings, ModuleActivation::CONTACT) === ModuleActivation::OFF) return 0;
    $day = date('Y-m-d', $now);
    if ($this->settings->get(self::DIGEST, '') === $day) return 0;
    $due = array_values(array_filter($this->all(), static fn(array $item): bool => $item['respuesta'] === null && self::left($now, (int) $item['vence']) <= self::WARN_DAYS));
    if ($due === []) return 0;
    $rows = implode('', array_map(static fn(array $item): string => '<li><b>' . $item['radicado'] . '</b> · ' . self::TYPES[$item['tipo']][0] . ' · ' . ((int) $item['vence'] < self::day($now)->getTimestamp() ? 'se venció el ' : 'se vence el ') . self::show((int) $item['vence']) . '</li>', $due));
    if (!$this->notify(count($due) === 1 ? 'Una solicitud de datos por responder' : count($due) . ' solicitudes de datos por responder', '<p>Hay que responderlas antes de que se venzan:</p><ul>' . $rows . '</ul>', 'recordatorio:' . $day, $now)) return 0;
    $this->settings->set(self::DIGEST, $day, 0, true);
    return 1;
  }

  /** Al responsable y a los marcados, en un solo correo. Sin los datos de la persona: se ven en el panel. */
  private function notify(string $subject, string $body, string $key, int $now): bool
  {
    try {
      $trial = FollowUpTrial::supervisors($this->db, ModuleActivation::scope($this->settings, ModuleActivation::CONTACT));
      $owner = ContactPolicy::from($this->settings)['responsable'];
      $to = $trial !== null ? array_column($trial, 'correo') : [
        $owner === '' ? '' : (string) $this->db->getVar('SELECT `correo` FROM `' . $this->db->table('jet_cct_funcionarios') . "` WHERE TRIM(`id_empleado`) = ? AND `activo` = 'Si' LIMIT 1", [$owner]),
        ...(new CommercialInternalNotifications($this->db, $this->settings))->emails(self::EVENT)];
      $to = array_values(array_unique(array_filter(array_map(static fn($mail): string => trim((string) $mail), $to))));
      if ($to === []) return false;
      $url = defined('SCM_BASE_URL') ? rtrim((string) constant('SCM_BASE_URL'), '/') . '/?tab=bajas&bj_estado=datos' : '';
      ($this->enqueue)($to, ($trial !== null ? 'PRUEBA · ' : '') . $subject, str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render('Protección de datos', $body . ($url !== '' ? '<p><a href="' . $url . '">Verla en el panel</a></p>' : ''))),
        ['source_module' => 'datos-personales', 'provider' => 'email_smtp', 'dedupe_key' => 'datos:' . $key]);
      return true;
    } catch (\Throwable $exception) {
      error_log('[datos-personales] ' . $exception->getMessage());
      return false;
    }
  }

  private static function day(int $at): \DateTimeImmutable
  {
    return (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE))->setTime(0, 0);
  }

  private static function due(\DateTimeImmutable $from, int $days): int
  {
    return (int) ColombiaBusinessCalendar::addBusinessDays($from, $days)?->setTime(0, 0)->getTimestamp();
  }

  /** Días hábiles que quedan; negativo si ya se venció. */
  private static function left(int $now, int $due): int
  {
    $today = self::day($now);
    return $due < $today->getTimestamp() ? -1 : ColombiaBusinessCalendar::elapsedDays($today, (new \DateTimeImmutable('@' . $due))->setTimezone(new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE)));
  }

  private static function show(int $at): string
  {
    return self::day($at)->format('d/m/Y');
  }

  /** @return list<array<string,mixed>> Cada solicitud con su vencimiento vigente, su prórroga y su respuesta. */
  private function all(): array
  {
    $this->ensureTable();
    $items = [];
    foreach ($this->db->getResults("SELECT * FROM `{$this->table}` ORDER BY `id` ASC") as $row) {
      if ($row['accion'] === 'abrir') $items[(int) $row['id']] = $row + ['prorroga' => null, 'respuesta' => null];
      elseif (isset($items[(int) $row['id_solicitud']])) {
        $id = (int) $row['id_solicitud'];
        if ($row['accion'] === 'prorroga') {
          $items[$id]['prorroga'] = $row;
          $items[$id]['vence'] = $row['vence'];
        } else $items[$id]['respuesta'] = $row;
      }
    }
    return array_values($items);
  }

  /** @param array<string,mixed> $row */
  private function insert(array $row): int
  {
    $this->ensureTable();
    $this->db->insert($this->table, $row + ['token' => '', 'accion' => '', 'id_solicitud' => 0, 'radicado' => '', 'tipo' => '', 'recibida' => 0, 'vence' => 0, 'decision' => '', 'fuente' => '', 'referencia' => '', 'detalle' => '', 'nombre' => '', 'celulares' => '', 'correos' => '', 'documentos' => '', 'registros' => '', 'id_empleado' => '', 'fecha' => 0]);
    return (int) $this->db->lastInsertId();
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (`id` {$key}, `token` VARCHAR(40) NOT NULL, `accion` VARCHAR(12) NOT NULL, `id_solicitud` BIGINT NOT NULL DEFAULT 0, `radicado` VARCHAR(20) NOT NULL DEFAULT '', `tipo` VARCHAR(20) NOT NULL DEFAULT '', `recibida` BIGINT NOT NULL DEFAULT 0, `vence` BIGINT NOT NULL DEFAULT 0,"
      . " `decision` VARCHAR(20) NOT NULL DEFAULT '', `fuente` VARCHAR(20) NOT NULL DEFAULT '', `referencia` VARCHAR(80) NOT NULL DEFAULT '', `detalle` VARCHAR(300) NOT NULL DEFAULT '', `nombre` VARCHAR(150) NOT NULL DEFAULT '', `celulares` TEXT NOT NULL, `correos` TEXT NOT NULL, `documentos` TEXT NOT NULL, `registros` TEXT NOT NULL,"
      . " `id_empleado` VARCHAR(40) NOT NULL DEFAULT '', `fecha` BIGINT NOT NULL DEFAULT 0, UNIQUE (`token`)" . ($mysql ? ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ')'));
    $this->ready = true;
  }
}
