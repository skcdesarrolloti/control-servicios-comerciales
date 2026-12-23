<?php

declare(strict_types=1);

namespace SCM\Commercial\Calls;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * De dónde salió la respuesta a «¿Es comisionista?» de cada llamada: la leyó la IA, la dijo el cliente o alguien la comprobó.
 *
 * La llamada guarda el valor (`comisionista`: Si, No o Por confirmar) y wp_scm_broker_marks guarda cada respuesta con su
 * fuente, su fecha y quién la puso; vale la última. Es de esa llamada: nunca pasa a otras del mismo celular, no se deduce por
 * cuántas veces llama y no bloquea nada. Lo comprobado solo se cambia comprobándolo otra vez.
 * Reportes lee la tabla (backend: LlamadasVinculadas).
 */
final class BrokerMarks
{
  public const ACTION = 'comisionista_verificar';
  public const TABLE = 'scm_broker_marks';
  /** La IA lo leyó en lo que dijo el cliente y nadie lo revisó. */
  public const AUTOMATIC = 'automatico';
  /** El cliente lo dijo. */
  public const DECLARED = 'declaracion';
  /** Alguien del equipo lo comprobó. */
  public const VERIFIED = 'verificacion';
  /** No se sabe: «Por confirmar». */
  public const UNKNOWN = 'sin_respuesta';
  /** Cómo se sabe => [texto, fuente]. */
  public const PROOFS = [
    'cliente' => ['Lo dijo el cliente', self::DECLARED],
    'mensaje' => ['Comprobado: lo dice en un mensaje o correo', self::VERIFIED],
    'perfil' => ['Comprobado: su perfil o su página lo muestra', self::VERIFIED],
    'convenio' => ['Comprobado: tiene un convenio con nosotros', self::VERIFIED],
    'otro' => ['Comprobado de otra forma', self::VERIFIED],
  ];
  /** Lo que ve quien atiende a un comisionista. */
  public const ADVICE = 'Comparte solo la ficha pública y acompaña la visita. No des datos del propietario, la dirección exacta ni documentos.';
  public const MAX_NOTE = 400;

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db)
  {
    $this->table = $db->table(self::TABLE);
  }

  /** Si a esta persona ya le salen el aviso y la corrección: en prueba, solo a una; activo, a todo el equipo. */
  public static function enabled(Settings $settings, string $employee): bool
  {
    return ModuleActivation::includes($employee, ModuleActivation::scope($settings, ModuleActivation::BROKERS));
  }

  public static function canCorrect(CommercialAccessPolicy $policy, Settings $settings, string $employee): bool
  {
    return $policy->canAct(self::ACTION) && self::enabled($settings, $employee);
  }

  /** Crea la tabla. Se llama antes de abrir la transacción: en MySQL, crear una tabla la cerraría. */
  public function prepare(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id {$key}, id_llamada BIGINT NOT NULL, valor VARCHAR(20) NOT NULL DEFAULT '', fuente VARCHAR(20) NOT NULL DEFAULT '',"
      . " soporte VARCHAR(20) NOT NULL DEFAULT '', nota VARCHAR(" . self::MAX_NOTE . ") NOT NULL DEFAULT '', id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL"
      . ($mysql ? ', KEY scm_broker_marks_call (id_llamada, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
  }

  /** La respuesta con que se registró la llamada. $read: lo que puso la IA y la persona no tocó. */
  public function registered(int $callId, string $value, string $read, string $employee, int $now): void
  {
    if (!in_array($value, ['Si', 'No', CommercialCallsService::UNCONFIRMED], true)) return;
    $source = $value === CommercialCallsService::UNCONFIRMED ? self::UNKNOWN : ($read === $value ? self::AUTOMATIC : self::DECLARED);
    $this->add($callId, $value, $source, '', '', $employee, $now);
  }

  /**
   * Lo que se corrige al editar la llamada: el valor nuevo de `comisionista`, o null si no se pidió cambiarlo.
   * @param array<string,mixed> $call
   * @param array<string,mixed> $input marca, marca_soporte y marca_nota
   */
  public function correct(array $call, array $input, string $employee, int $now): ?string
  {
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim(strip_tags((string) $input[$key])) : '';
    [$value, $proof, $note] = [$text('marca'), $text('marca_soporte'), mb_substr($text('marca_nota'), 0, self::MAX_NOTE, 'UTF-8')];
    if ($value === '') return null;
    if (!isset(CommercialCallsService::CLIENT_TOPICS[trim((string) ($call['tema_ayuda'] ?? ''))])) throw new \InvalidArgumentException('Solo aplica a quien busca en arriendo o venta.');
    if (!in_array($value, ['Si', 'No', CommercialCallsService::UNCONFIRMED], true)) throw new \InvalidArgumentException('Elige si es comisionista.');
    if ($value !== CommercialCallsService::UNCONFIRMED && !isset(self::PROOFS[$proof])) throw new \InvalidArgumentException('Elige cómo se sabe si es comisionista.');
    $source = $value === CommercialCallsService::UNCONFIRMED ? self::UNKNOWN : self::PROOFS[$proof][1];
    $id = (int) $call['_ID'];
    $last = $this->last([$id])[$id] ?? null;
    if ($last !== null && $last['fuente'] === self::VERIFIED && $source !== self::VERIFIED && $value !== $last['valor']) {
      throw new \InvalidArgumentException('Ya está comprobado (' . $last['valor'] . '). Para cambiarlo hace falta otra comprobación.');
    }
    if (($source === self::VERIFIED || $source === self::UNKNOWN) && mb_strlen($note, 'UTF-8') < 5) throw new \InvalidArgumentException($source === self::VERIFIED ? 'Escribe qué comprobaste.' : 'Escribe por qué queda por confirmar.');
    $this->add($id, $value, $source, $source === self::UNKNOWN ? '' : $proof, $note, $employee, $now);
    return $value;
  }

  /**
   * La última respuesta de cada llamada. Vacío si la tabla aún no existe.
   * @param list<int> $ids
   * @return array<int,array<string,mixed>>
   */
  public function last(array $ids): array
  {
    $out = [];
    foreach ($this->rows($ids) as $row) $out[(int) $row['id_llamada']] = $row;
    return $out;
  }

  /**
   * Cómo se muestra lo que se sabe de una llamada.
   * @param array<string,mixed> $call @param array<string,mixed>|null $mark last()
   * @return array{valor:string,fuente:string,texto:string}
   */
  public static function describe(array $call, ?array $mark): array
  {
    $value = trim((string) ($call['comisionista'] ?? ''));
    // Lo de antes: un Si lo marcó alguien; un No puede ser el que ponía solo el formulario y no prueba que se haya preguntado.
    $source = $mark !== null && $mark['valor'] === $value ? (string) $mark['fuente'] : ($value === 'Si' ? self::DECLARED : ($value === 'No' ? self::AUTOMATIC : self::UNKNOWN));
    $known = [self::VERIFIED => 'comprobado', self::DECLARED => 'lo dijo el cliente', self::AUTOMATIC => 'sin confirmar'][$source] ?? '';
    return ['valor' => $value, 'fuente' => $source, 'texto' => ($value === '' ? 'No se preguntó' : ($value === 'Si' ? 'Sí' : $value)) . ($known !== '' ? ' · ' . $known : '')];
  }

  /**
   * El aviso para quien atiende la tarea, si alguna de sus llamadas dice que es comisionista; '' si no.
   * @param array<string,mixed> $task
   */
  public function noticeFor(array $task): string
  {
    $id = (int) ($task['_ID'] ?? 0);
    if ($id <= 0 || !isset(CommercialCallsService::CLIENT_TOPICS[trim((string) ($task['tema_ayuda'] ?? ''))])) return '';
    $calls = $this->db->getResults('SELECT `_ID`, `comisionista` FROM `' . $this->db->table('jet_cct_cct_llamadas') . '` WHERE (`id_ticket` = ? OR `_ID` = ?) AND `comisionista` IN (?, ?) ORDER BY `_ID`', [(string) $id, (int) ($task['id_llamada'] ?? 0), 'Si', 'No']);
    if (!in_array('Si', array_column($calls, 'comisionista'), true)) return '';
    $marks = $this->last(array_map(static fn(array $call): int => (int) $call['_ID'], $calls));
    // Manda lo comprobado; si no, lo que dijo el cliente; lo que solo leyó la IA va de último.
    $sources = [];
    foreach ($calls as $call) $sources[self::describe($call, $marks[(int) $call['_ID']] ?? null)['fuente']] = (string) $call['comisionista'];
    foreach ([self::VERIFIED => 'comprobado', self::DECLARED => 'lo dijo el cliente', self::AUTOMATIC => 'sin confirmar'] as $source => $text) {
      if (isset($sources[$source])) return $sources[$source] === 'Si' ? $text : '';
    }
    return '';
  }

  private function add(int $callId, string $value, string $source, string $proof, string $note, string $employee, int $now): void
  {
    $this->db->insert($this->table, ['id_llamada' => $callId, 'valor' => $value, 'fuente' => $source, 'soporte' => $proof, 'nota' => $note, 'id_empleado' => $employee, 'fecha' => $now]);
  }

  /** @param list<int> $ids @return list<array<string,mixed>> */
  private function rows(array $ids): array
  {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    if ($ids === []) return [];
    $this->prepare();
    return $this->db->getResults("SELECT id_llamada, valor, fuente, soporte, nota, id_empleado, fecha FROM `{$this->table}` WHERE id_llamada IN (" . implode(',', $ids) . ') ORDER BY id');
  }
}
