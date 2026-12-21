<?php

declare(strict_types=1);

namespace SCM\Commercial\Quality;

use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\Closures\ClosureCatalog;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\FollowUp\FollowUpTrial;
use SCM\Core\Database;
use SCM\Support\PublicSurveyAccess;

/**
 * Encuesta al cliente cuando se posterga o se cierra (también al desistir) una tarea de arriendo: él cuenta su versión sin que
 * el consultor/a la vea ni la pueda cambiar, y lo que no coincide con lo que se registró pasa a revisión de gerencia.
 *
 * Lo que dijo el consultor/a queda congelado al capturarla. La envía el cron (bin/follow-up-worker.php) en horario laboral,
 * como mucho una por tarea y tipo cada 7 días, y vence a los 7 días. No responder es «sin respuesta», nunca satisfacción.
 *
 * Adaptado de Calidad.php (paquete de ingeniería del 21 de diciembre de 2026).
 */
final class QualitySurvey
{
  public const PENDING = 'pendiente';
  public const SENDING = 'procesando';
  public const SENT = 'enviada';
  public const ANSWERED = 'respondida';
  public const SKIPPED = 'omitida';

  public const VALID_SECONDS = 7 * 86400;
  /** Se espera un rato antes de enviarla: no llega junto con el aviso del cierre y da tiempo de corregir un error. */
  public const DELAY = 600;
  public const MAX_COMMENT = 500;
  private const BATCH = 50;

  private const YES_NO = ['si' => 'Sí', 'no' => 'No', 'na' => 'No aplica o no lo recuerdo'];
  public const OUTCOMES = [
    'skc' => 'Arrendé con SKC SuCasa', 'directo' => 'Arrendé directamente con el propietario', 'otra' => 'Arrendé con otra inmobiliaria', 'externo' => 'Arrendé por otro medio',
    'busca' => 'Sigo buscando', 'pausa' => 'Aplacé la búsqueda', 'desiste' => 'Dejé de buscar', 'desconocido' => 'Prefiero no responder',
  ];
  public const REASONS = [
    'precio' => 'El precio o las condiciones económicas', 'inventario' => 'La ubicación o las características de los inmuebles', 'requisitos' => 'Los documentos o los requisitos',
    'servicio' => 'La atención o el seguimiento', 'personal' => 'Una decisión personal o un cambio de fecha', 'propietario' => 'Una decisión del propietario', 'otro' => 'Otro motivo', 'desconocido' => 'Prefiero no responder',
  ];
  public const INFLUENCE = ['positiva' => 'A favor', 'neutral' => 'No influyó', 'negativa' => 'En contra', 'na' => 'No sé o prefiero no responder'];
  /** Conclusión de quien revisa. */
  public const FINDINGS = ['corroborada' => 'Sí hubo una falla nuestra', 'descartada' => 'No hubo falla', 'inconclusa' => 'No se puede saber'];

  /** Resultado del cierre => lo que se compara. Un rechazo de la aseguradora o no lograr contacto no dicen qué decidió el cliente. */
  private const RESULT_MAP = ['R01' => 'skc', 'R02' => 'directo', 'R03' => 'otra', 'R04' => 'externo', 'R05' => 'desiste'];

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db)
  {
    $this->table = $db->table('scm_quality_surveys');
  }

  /** Familia del motivo, para compararla con la respuesta del cliente. */
  public static function family(string $code): string
  {
    $category = ClosureCatalog::REASONS[$code][0] ?? '';
    if ($code === 'M13') return 'inventario';
    return match ($category) {
      'inventario', 'precio', 'requisitos', 'personal' => $category,
      'atencion' => 'servicio',
      'inmueble' => 'propietario',
      default => $code === ClosureCatalog::OTHER ? 'otro' : 'desconocido',
    };
  }

  /**
   * Deja lista la encuesta de un cierre o una postergación que ya se guardó. No se encuesta por tareas repetidas o que siguen
   * en otra, ni a quien pidió que no lo contacten; el consultor/a no elige a quién.
   * @param array<string,mixed> $task La tarea como estaba antes.
   * @param array<string,mixed> $closure Fila de TaskClosures.
   */
  public function capture(array $task, array $closure, int $now, string $only = FollowUpTrial::EMPLOYEE): bool
  {
    $employee = trim((string) ($task['id_empleado'] ?? ''));
    if (!ClosureCatalog::applies($task) || (int) ($closure['no_contactar'] ?? 0) === 1 || in_array($closure['resultado'] ?? '', ClosureCatalog::LINKED, true) || !FollowUpTrial::includes($employee, $only)) {
      return false;
    }
    $this->ensureTable();
    $pause = $closure['accion'] === 'postergacion';
    $internal = [
      'resultado' => $pause ? 'pausa' : (self::RESULT_MAP[(string) $closure['resultado']] ?? 'desconocido'),
      'motivo' => $pause ? 'desconocido' : self::family((string) ($closure['motivo_codigo'] ?? '')),
      'pausa' => $pause ? (string) ($closure['pausa_acordada'] ?? 'desconocido') : '',
      'texto' => trim(($pause ? 'Postergada' : (ClosureCatalog::RESULTS[(string) $closure['resultado']][0] ?? '')) . ((string) ($closure['motivo'] ?? '') !== '' ? ' · ' . $closure['motivo'] : '')),
      'alertas' => $this->lateAlerts((int) $task['_ID']),
    ];
    $this->db->insert($this->table, ['id_tarea' => (int) $task['_ID'], 'accion' => (string) $closure['accion'], 'id_empleado' => $employee, 'fecha' => $now, 'estado' => self::PENDING, 'interno' => json_encode($internal, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    return true;
  }

  /**
   * Envía las que están listas. Antes de cada una vuelve a mirar la tarea: si se reabrió o volvió de la pausa, no se envía.
   * @return int Cuántas se enviaron.
   */
  public function dispatch(CommercialCallsNotifier $notifier, int $now, string $only = FollowUpTrial::EMPLOYEE): int
  {
    $this->ensureTable();
    $sent = 0;
    foreach ($this->db->getResults("SELECT * FROM `{$this->table}` WHERE `estado` = ? AND `fecha` <= ? ORDER BY `fecha` ASC, `id` ASC LIMIT " . self::BATCH, [self::PENDING, $now - self::DELAY]) as $row) {
      $id = (int) $row['id'];
      $task = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [(int) $row['id_tarea']]);
      // Se toma antes de enviar: si el proceso se corta a mitad, no se envía dos veces.
      if ($this->db->update($this->table, ['estado' => self::SENDING], ['id' => $id, 'estado' => self::PENDING]) !== 1) {
        continue;
      }
      $ok = false;
      if ($task !== null && $now - (int) $row['fecha'] < self::VALID_SECONDS && FollowUpTrial::includes((string) $row['id_empleado'], $only) && $this->stillApplies($task, (string) $row['accion']) && !$this->recentlySurveyed($row, $now)) {
        try {
          $ok = $notifier->surveyInvitation((int) $row['id_tarea'], $task, PublicSurveyAccess::reference($id, $now + self::VALID_SECONDS), $id);
        } catch (\Throwable $exception) {
          error_log('[encuesta:envio] Encuesta ' . $id . ': ' . $exception->getMessage());
        }
      }
      $this->db->update($this->table, $ok ? ['estado' => self::SENT, 'enviada_en' => $now, 'vence' => $now + self::VALID_SECONDS] : ['estado' => self::SKIPPED], ['id' => $id]);
      $sent += $ok ? 1 : 0;
    }
    return $sent;
  }

  /** @param array<string,mixed> $task */
  private function stillApplies(array $task, string $action): bool
  {
    $commercial = (string) ($task['estado_comercial'] ?? '');
    $general = (string) ($task['estado'] ?? '');
    return $action === 'postergacion' ? CommercialStatusCatalog::isPostponed($commercial, $general) : CommercialStatusCatalog::isClosed($commercial, $general);
  }

  /** @param array<string,mixed> $row */
  private function recentlySurveyed(array $row, int $now): bool
  {
    return $this->db->getVar("SELECT 1 FROM `{$this->table}` WHERE `id_tarea` = ? AND `accion` = ? AND `id` <> ? AND `estado` IN (?, ?) AND `enviada_en` >= ? LIMIT 1",
      [(int) $row['id_tarea'], (string) $row['accion'], (int) $row['id'], self::SENT, self::ANSWERED, $now - self::VALID_SECONDS]) !== null;
  }

  private function lateAlerts(int $task): int
  {
    try {
      return (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('scm_followup_incidents') . "` WHERE `id_tarea` = ? AND `nivel` >= 2 AND `estado` <> 'falsa_alarma'", [$task]);
    } catch (\Throwable) {
      // Si las alertas nunca han corrido, su tabla no existe.
      return 0;
    }
  }

  /** @return array<string,mixed>|null La encuesta si el enlace sirve y sigue sin responder. */
  public function open(int $id, int $now): ?array
  {
    $this->ensureTable();
    $row = $id > 0 ? $this->db->getRow("SELECT * FROM `{$this->table}` WHERE `id` = ? LIMIT 1", [$id]) : null;
    return $row !== null && $row['estado'] === self::SENT && (int) $row['vence'] > $now ? $row : null;
  }

  public function isAnswered(int $id): bool
  {
    $this->ensureTable();
    return $id > 0 && $this->db->getVar("SELECT `estado` FROM `{$this->table}` WHERE `id` = ? LIMIT 1", [$id]) === self::ANSWERED;
  }

  /**
   * Preguntas de una encuesta: clave => [pregunta, opciones]. Los motivos salen en un orden distinto en cada una, para que el
   * primero no gane solo por estar arriba.
   * @return array<string,array{0:string,1:array<string,string>}>
   */
  public static function questions(string $action, int $seed = 0): array
  {
    $last = array_intersect_key(self::REASONS, ['otro' => 1, 'desconocido' => 1]);
    $reasons = array_diff_key(self::REASONS, $last);
    $turn = $seed % count($reasons);
    $reasons = array_slice($reasons, $turn, null, true) + array_slice($reasons, 0, $turn, true) + $last;
    return ['resultado' => ['¿Cómo va su búsqueda de inmueble?', self::OUTCOMES]]
      + ($action === 'postergacion' ? ['pausa' => ['¿Acordó con nosotros retomar la búsqueda más adelante?', self::YES_NO]] : [])
      + [
        'motivo' => ['¿Qué influyó más en su decisión?', $reasons],
        'respuesta' => ['¿Le respondimos a tiempo?', self::YES_NO],
        'opciones' => ['¿Le ofrecimos inmuebles acordes con lo que pidió?', self::YES_NO],
        'seguimiento' => ['¿Estuvimos pendientes de usted después de enviarle opciones?', self::YES_NO],
        'influencia' => ['¿Cómo influyó nuestra atención en su decisión?', self::INFLUENCE],
      ];
  }

  /**
   * Guarda la respuesta del cliente (una sola vez, no se edita) y la compara con lo que se registró.
   * @param array<string,mixed> $input
   * @return array{guardada:bool,revisar:bool,tarea:int,empleado:string}
   * @throws \InvalidArgumentException Con la pregunta que falta.
   */
  public function answer(int $id, array $input, int $now): array
  {
    $row = $this->open($id, $now);
    if ($row === null) {
      return ['guardada' => false, 'revisar' => false, 'tarea' => 0, 'empleado' => ''];
    }
    $answers = [];
    foreach (self::questions((string) $row['accion'], $id) as $key => [$question, $options]) {
      $value = $input[$key] ?? null;
      if (!is_string($value) || !isset($options[$value])) {
        throw new \InvalidArgumentException('Falta responder: ' . $question);
      }
      $answers[$key] = $value;
    }
    $comment = is_string($input['comentario'] ?? null) ? mb_substr(trim(strip_tags($input['comentario'])), 0, self::MAX_COMMENT) : '';
    $internal = self::decode($row['interno']);
    $contrast = [];
    foreach (['resultado', 'motivo', 'pausa'] as $key) {
      if (!isset($answers[$key])) continue;
      $ours = (string) ($internal[$key] ?? 'desconocido');
      $contrast[$key] = in_array($answers[$key], ['desconocido', 'na'], true) || in_array($ours, ['desconocido', ''], true) ? 'sin_base' : ($answers[$key] === $ours ? 'coincide' : 'difiere');
    }
    $review = in_array('difiere', $contrast, true) || $answers['influencia'] === 'negativa' || $answers['motivo'] === 'servicio'
      || in_array('no', [$answers['respuesta'], $answers['opciones'], $answers['seguimiento'], $answers['pausa'] ?? 'na'], true)
      || ($row['accion'] === 'cierre' && $answers['resultado'] === 'busca') || (int) ($internal['alertas'] ?? 0) > 0;
    $saved = $this->db->update($this->table, [
      'estado' => self::ANSWERED, 'respuesta' => json_encode($answers, JSON_THROW_ON_ERROR), 'comentario' => $comment, 'contraste' => json_encode($contrast, JSON_THROW_ON_ERROR), 'revisar' => $review ? 1 : 0, 'respondida_en' => $now,
    ], ['id' => $id, 'estado' => self::SENT]) === 1;
    return ['guardada' => $saved, 'revisar' => $saved && $review, 'tarea' => (int) $row['id_tarea'], 'empleado' => (string) $row['id_empleado']];
  }

  /**
   * Encuestas para gerencia. El responsable de la tarea nunca ve la respuesta de su cliente, aunque tenga el permiso, salvo
   * durante la prueba, en que la misma persona hace los dos papeles.
   * @param array<string,mixed> $input
   * @return array{rows:list<array<string,mixed>>,counts:array<string,int>,employees:array<int|string,string>,filters:array{estado:string,empleado:string}}
   */
  public function listing(array $input, string $me, int $now, string $only = FollowUpTrial::EMPLOYEE): array
  {
    $this->ensureTable();
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? mb_substr(trim((string) $input[$key]), 0, 40) : '';
    $filters = ['estado' => in_array($text('ca_estado'), ['respondidas', 'sin_respuesta', 'todas'], true) ? $text('ca_estado') : 'por_revisar', 'empleado' => $text('ca_empleado')];
    if ($me === '') {
      return ['rows' => [], 'counts' => [], 'employees' => [], 'filters' => $filters];
    }
    $rows = $this->db->getResults(
      "SELECT s.*, t.`solicitante` FROM `{$this->table}` s LEFT JOIN `" . $this->db->table('jet_cct_tickets') . '` t ON t.`_ID` = s.`id_tarea`'
      . " WHERE s.`estado` IN (?, ?) ORDER BY COALESCE(NULLIF(s.`respondida_en`, 0), s.`enviada_en`) DESC, s.`id` DESC LIMIT 1000",
      [self::SENT, self::ANSWERED]
    );
    $names = [];
    foreach ($this->db->getResults('SELECT `id_empleado`, `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '`') as $person) {
      $names[trim((string) $person['id_empleado'])] = trim((string) $person['nombre']);
    }
    $counts = ['por_revisar' => 0, 'respondidas' => 0, 'sin_respuesta' => 0, 'todas' => 0, 'en_contra' => 0];
    $employees = [];
    $out = [];
    foreach ($rows as $row) {
      $owner = trim((string) $row['id_empleado']);
      if ($owner === $me && $only === '') continue;
      $row['consultor'] = $names[$owner] ?? '';
      if ($owner !== '') $employees[$owner] = $row['consultor'] ?: 'Funcionario ' . $owner;
      if ($filters['empleado'] !== '' && $owner !== $filters['empleado']) continue;
      $row['interno'] = self::decode($row['interno']);
      $row['respuesta'] = self::decode($row['respuesta']);
      $row['contraste'] = self::decode($row['contraste']);
      $row['vencida'] = $row['estado'] === self::SENT && (int) $row['vence'] <= $now;
      $answered = $row['estado'] === self::ANSWERED;
      $is = ['por_revisar' => $answered && (int) $row['revisar'] === 1 && (string) $row['conclusion'] === '', 'respondidas' => $answered, 'sin_respuesta' => !$answered, 'todas' => true];
      foreach ($is as $key => $yes) $counts[$key] += $yes ? 1 : 0;
      if (($row['respuesta']['influencia'] ?? '') === 'negativa') $counts['en_contra']++;
      if ($is[$filters['estado']]) $out[] = $row;
    }
    asort($employees);
    return ['rows' => array_slice($out, 0, 200), 'counts' => $counts, 'employees' => $employees, 'filters' => $filters];
  }

  /** Conclusión de quien revisa: una sola vez y nunca el responsable de la tarea (salvo durante la prueba). */
  public function review(int $id, string $finding, string $note, string $reviewer, int $now, string $only = FollowUpTrial::EMPLOYEE): void
  {
    $this->ensureTable();
    if (!isset(self::FINDINGS[$finding])) {
      throw new \InvalidArgumentException('Elige la conclusión.');
    }
    $note = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($note))), 0, 600);
    if (mb_strlen($note) < 5) {
      throw new \InvalidArgumentException('Escribe qué encontraste y qué se va a hacer.');
    }
    $row = $this->db->getRow("SELECT `estado`, `id_empleado`, `conclusion` FROM `{$this->table}` WHERE `id` = ? LIMIT 1", [$id]);
    if ($row === null || $row['estado'] !== self::ANSWERED || (string) $row['conclusion'] !== '') {
      throw new \InvalidArgumentException('Esta encuesta ya fue revisada o no tiene respuesta. Actualiza la página.');
    }
    if ($reviewer === '' || ($only === '' && $reviewer === trim((string) $row['id_empleado']))) {
      throw new \InvalidArgumentException('La revisión la hace otra persona, no el responsable de la tarea.');
    }
    $this->db->update($this->table, ['conclusion' => $finding, 'conclusion_nota' => $note, 'conclusion_por' => $reviewer, 'conclusion_en' => $now], ['id' => $id]);
  }

  /** @return array<string,mixed> */
  private static function decode(mixed $json): array
  {
    $value = json_decode((string) $json, true);
    return is_array($value) ? $value : [];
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
          `id_tarea` BIGINT UNSIGNED NOT NULL,
          `accion` VARCHAR(15) NOT NULL,
          `id_empleado` VARCHAR(40) NOT NULL DEFAULT '',
          `fecha` BIGINT NOT NULL,
          `estado` VARCHAR(15) NOT NULL,
          `interno` TEXT NOT NULL,
          `enviada_en` BIGINT NOT NULL DEFAULT 0,
          `vence` BIGINT NOT NULL DEFAULT 0,
          `respondida_en` BIGINT NOT NULL DEFAULT 0,
          `respuesta` TEXT NULL,
          `comentario` VARCHAR(600) NOT NULL DEFAULT '',
          `contraste` TEXT NULL,
          `revisar` TINYINT(1) NOT NULL DEFAULT 0,
          `conclusion` VARCHAR(15) NOT NULL DEFAULT '',
          `conclusion_nota` VARCHAR(600) NOT NULL DEFAULT '',
          `conclusion_por` VARCHAR(40) NOT NULL DEFAULT '',
          `conclusion_en` BIGINT NOT NULL DEFAULT 0,
          PRIMARY KEY (`id`),
          KEY `estado_fecha` (`estado`, `fecha`),
          KEY `tarea_accion` (`id_tarea`, `accion`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci"
      );
    }
    $this->ready = true;
  }
}
