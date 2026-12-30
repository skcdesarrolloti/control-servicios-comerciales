<?php

declare(strict_types=1);

namespace SCM\Commercial\Medios;

use SCM\Commercial\Attribution\AttributionInput;
use SCM\Commercial\CommercialTaskTools;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Qué aliado del Club PPH recomendó cada caso (wp_scm_task_referrals). El medio «Referido» no dice quién fue: aquí lo anota
 * quien atiende, con soporte, y lo confirma otra persona. Nunca se deduce por el nombre, el teléfono, el barrio ni por quién
 * invitó a quién al Club.
 *
 * Solo se agregan filas y vale la última de cada tarea. Reportes la lee (ReferidosVerificados): un cambio de columnas, de
 * estados o de ACTORS va en los dos. ACTORS es la numeración 5.2 de Gestión Financiera (market_actors.php).
 */
final class TaskReferrals
{
  public const ACTION = 'referido_verificar';
  public const STATES = ['registrado' => 'Por verificar', 'verificado' => 'Verificado', 'conflicto' => 'En conflicto', 'quitado' => 'Quitado'];
  public const ACTORS = [1 => 'Interesado en compra o arriendo', 2 => 'Futuro propietario', 3 => 'Usuario voluntario', 4 => 'Propietario activo', 5 => 'Arrendatario activo', 6 => 'Codeudor activo', 7 => 'Copropiedad activa',
    8 => 'Expropietario', 9 => 'Exarrendatario', 10 => 'Excodeudor', 11 => 'Excopropiedad', 12 => 'Nuevo propietario', 13 => 'Nuevo arrendatario', 14 => 'Nuevo codeudor', 15 => 'Nueva copropiedad', 16 => 'Portero', 17 => 'Asesor frecuente', 18 => 'Captador externo'];
  private const TOPICS = ['arriendo', 'venta', 'arriendo o venta', 'captacion', 'recaptacion'];

  private string $table;
  private string $club;
  private bool $ready = false;

  public function __construct(private Database $db)
  {
    $this->table = $db->table('scm_task_referrals');
    $this->club = $db->table('jet_cct_club_pph');
  }

  public static function enabled(Settings $settings, string $actor): bool
  {
    return ModuleActivation::includes($actor, ModuleActivation::scope($settings, ModuleActivation::REFERRALS));
  }

  /** También en las cerradas: hay que poder conciliar lo que ya terminó. @param array<string,mixed> $task */
  public static function applies(array $task): bool
  {
    return in_array(CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task)), self::TOPICS, true);
  }

  /** Aliados por número, tarjeta o nombre. @return list<array{id:int,texto:string}> */
  public function search(string $text): array
  {
    $text = trim(mb_substr(strip_tags($text), 0, 60, 'UTF-8'));
    if (ctype_digit($text)) $where = ['(`_ID` = ? OR `tarjeta_bienvenida` = ?)', [(int) $text, $text]];
    elseif (mb_strlen($text, 'UTF-8') >= 3) $where = ['`nombre` LIKE ?', ['%' . addcslashes($text, '%_\\') . '%']];
    else return [];
    return array_map(static fn(array $row): array => ['id' => (int) $row['_ID'], 'texto' => self::ally($row)],
      $this->db->getResults("SELECT `_ID`, `nombre`, `cargo`, `nombre_copropiedad` FROM `{$this->club}` WHERE {$where[0]} ORDER BY `nombre` LIMIT 20", $where[1]));
  }

  /** @param array<string,mixed> $task @return array<string,mixed> */
  public function view(array $task, string $employee, bool $canVerify): array
  {
    $rows = $this->rows((int) $task['_ID']);
    $last = $rows !== [] ? $rows[count($rows) - 1] : null;
    $current = $last !== null && $last['estado'] !== 'quitado' ? $last : null;
    // El aliado que ya tenía la tarea es solo una pista: hay que confirmar que él la recomendó.
    $hint = $current === null && (int) ($task['id_pph'] ?? 0) > 0 ? $this->db->getRow("SELECT `_ID`, `nombre`, `cargo`, `nombre_copropiedad` FROM `{$this->club}` WHERE `_ID` = ?", [(int) $task['id_pph']]) : null;
    return [
      'actual' => $current === null ? null : $this->line($current) + ['revision' => (int) $current['id'], 'estado' => $current['estado']],
      'pista' => $hint ? ['id' => (int) $hint['_ID'], 'texto' => self::ally($hint)] : null,
      'verificar' => $canVerify && $current !== null && $current['estado'] !== 'verificado' && $employee !== $this->author($rows),
      'papeles' => self::ACTORS, 'soportes' => TaskOrigin::PROOFS, 'maximo' => $this->created($task),
      'historial' => array_map(fn(array $row): array => $this->line($row), array_reverse($rows)),
    ];
  }

  /**
   * Anota o corrige quién recomendó. Todo cambio vuelve a quedar por verificar.
   * @param array<string,mixed> $task @param array<string,mixed> $input @return string La nota interna.
   */
  public function save(array $task, array $input, string $employee, int $now): string
  {
    if (!self::applies($task)) throw new \InvalidArgumentException('Esto se anota en tareas de arriendo, venta o captación.');
    $ally = (int) AttributionInput::text($input, 'aliado', 12);
    $row = $ally > 0 ? $this->db->getRow("SELECT `_ID`, `nombre`, `cargo`, `nombre_copropiedad` FROM `{$this->club}` WHERE `_ID` = ?", [$ally]) : null;
    if (!$row) throw new \InvalidArgumentException('Elige al aliado de la lista. Si no está en el Club PPH, primero hay que registrarlo.');
    $actor = (int) AttributionInput::text($input, 'actor', 2);
    if (!isset(self::ACTORS[$actor])) throw new \InvalidArgumentException('Elige qué relación tenía con SuCasa cuando recomendó.');
    $day = AttributionInput::day($input, 'recomendado');
    if ($day === '' || $day > $this->created($task)) throw new \InvalidArgumentException('Escribe qué día lo recomendó. No puede ser después de la fecha de la tarea.');
    $proof = AttributionInput::choice($input, 'soporte', TaskOrigin::PROOFS, 'Elige cómo lo sabemos.');
    $note = AttributionInput::text($input, 'nota', 300);
    if (mb_strlen($note, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe dónde se ve o quién lo dijo.');
    $this->add($task, $input, ['id_pph' => $ally, 'actor' => $actor, 'recomendado' => $day, 'soporte' => $proof, 'nota' => $note, 'estado' => 'registrado'], $employee, $now);
    return 'Recomendado por el aliado #' . $ally . ' (' . self::ACTORS[$actor] . '). Queda por verificar.';
  }

  /** Verificar, dejar en conflicto o quitar. @param array<string,mixed> $task @param array<string,mixed> $input */
  public function review(array $task, array $input, string $employee, int $now): string
  {
    $rows = $this->rows((int) $task['_ID']);
    $last = $rows !== [] ? $rows[count($rows) - 1] : null;
    if ($last === null || $last['estado'] === 'quitado') throw new \InvalidArgumentException('Esta tarea no tiene un aliado anotado.');
    $state = AttributionInput::text($input, 'estado', 12);
    if (!in_array($state, ['verificado', 'conflicto', 'quitado'], true)) throw new \InvalidArgumentException('Elige qué encontraste.');
    if ($state === $last['estado']) throw new \InvalidArgumentException('Ya estaba así.');
    if ($employee === '' || $employee === $this->author($rows)) throw new \InvalidArgumentException('Lo verifica una persona distinta de quien lo anotó.');
    $note = AttributionInput::text($input, 'nota', 300);
    if (mb_strlen($note, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe qué revisaste.');
    $this->add($task, $input, ['id_pph' => (int) $last['id_pph'], 'actor' => (int) $last['actor'], 'recomendado' => $last['recomendado'], 'soporte' => $last['soporte'], 'nota' => $note, 'estado' => $state], $employee, $now);
    return 'Aliado #' . (int) $last['id_pph'] . ': ' . mb_strtolower(self::STATES[$state], 'UTF-8') . '. ' . $note;
  }

  /** Lo que falta por verificar, de lo más viejo a lo más nuevo. @return list<array<string,mixed>> */
  public function pending(): array
  {
    $this->prepare();
    return $this->db->getResults("SELECT r.id_ticket, r.id_pph, r.actor, r.recomendado, r.estado, r.nota, r.fecha FROM `{$this->table}` r INNER JOIN (SELECT id_ticket, MAX(id) ultima FROM `{$this->table}` GROUP BY id_ticket) u ON u.ultima = r.id WHERE r.estado IN ('registrado', 'conflicto') ORDER BY r.id LIMIT 300");
  }

  /** @param array<string,mixed> $task @param array<string,mixed> $input @param array<string,mixed> $data */
  private function add(array $task, array $input, array $data, string $employee, int $now): void
  {
    $rows = $this->rows((int) $task['_ID']);
    // Dos personas a la vez: la segunda ve lo que hizo la primera antes de cambiarlo.
    if ((int) AttributionInput::text($input, 'revision', 12) !== ($rows !== [] && end($rows)['estado'] !== 'quitado' ? (int) end($rows)['id'] : 0)) throw new \InvalidArgumentException('Otra persona cambió esto. Vuelve a abrirlo.');
    $this->db->insert($this->table, ['id_ticket' => (int) $task['_ID']] + $data + ['id_empleado' => $employee, 'fecha' => $now]);
  }

  /** Quien anotó al aliado que vale hoy. @param list<array<string,mixed>> $rows */
  private function author(array $rows): string
  {
    foreach (array_reverse($rows) as $row) if ($row['estado'] === 'registrado') return (string) $row['id_empleado'];
    return '';
  }

  /** @param array<string,mixed> $row @return array<string,mixed> */
  private function line(array $row): array
  {
    $ally = $this->db->getRow("SELECT `_ID`, `nombre`, `cargo`, `nombre_copropiedad` FROM `{$this->club}` WHERE `_ID` = ?", [(int) $row['id_pph']]);
    return ['aliado' => (int) $row['id_pph'], 'texto' => $ally ? self::ally($ally) : 'Aliado #' . (int) $row['id_pph'], 'actor' => (int) $row['actor'], 'papel' => self::ACTORS[(int) $row['actor']] ?? '', 'recomendado' => (string) $row['recomendado'],
      'soporte' => (string) $row['soporte'], 'nota' => (string) $row['nota'], 'situacion' => self::STATES[(string) $row['estado']] ?? '', 'fecha' => date('d/m/Y H:i', (int) $row['fecha']),
      'quien' => trim((string) $this->db->getVar('SELECT nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE id_empleado = ? LIMIT 1', [(string) $row['id_empleado']])) ?: 'Funcionario'];
  }

  /** @param array<string,mixed> $row */
  private static function ally(array $row): string
  {
    return implode(' · ', array_filter(['#' . (int) $row['_ID'], trim((string) $row['nombre']), trim((string) ($row['cargo'] ?? '')), trim((string) ($row['nombre_copropiedad'] ?? ''))]));
  }

  /** @param array<string,mixed> $task */
  private function created(array $task): string
  {
    $value = $task['fecha'] ?? '';
    return (new \DateTimeImmutable('@' . (is_numeric($value) && (int) $value > 86400 ? (int) $value : time())))->setTimezone(new \DateTimeZone('America/Bogota'))->format('Y-m-d');
  }

  /** @return list<array<string,mixed>> */
  private function rows(int $ticket): array
  {
    $this->prepare();
    return $this->db->getResults("SELECT * FROM `{$this->table}` WHERE id_ticket = ? ORDER BY id", [$ticket]);
  }

  private function prepare(): void
  {
    if ($this->ready) return;
    AttributionInput::table($this->db, $this->table, "id_ticket BIGINT NOT NULL, id_pph BIGINT NOT NULL, actor TINYINT NOT NULL, recomendado CHAR(10) NOT NULL, soporte VARCHAR(20) NOT NULL, nota VARCHAR(300) NOT NULL DEFAULT '', estado VARCHAR(12) NOT NULL, id_empleado VARCHAR(40) NOT NULL, fecha BIGINT NOT NULL",
      'KEY scm_task_referrals_task (id_ticket, id)');
    $this->ready = true;
  }
}
