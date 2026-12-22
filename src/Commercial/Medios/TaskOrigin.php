<?php

declare(strict_types=1);

namespace SCM\Commercial\Medios;

use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\CommercialTaskTools;
use SCM\Commercial\TaskTouch;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Origen (dónde nos conoció) y canal (por dónde entró) de una tarea. Se deducen de su medio con MedioEquivalences; si el
 * cliente dijo otra cosa o el medio no lo dice, aquí se corrigen con su soporte y su motivo.
 *
 * El medio de la tarea no se toca: lo heredan estudio, cierre y contrato, y las estadísticas cuentan por él. Cada
 * corrección es una fila nueva de wp_scm_task_origins y vale la última; Reportes la lee de ahí (MediosOrigen).
 */
final class TaskOrigin
{
  public const ACTION = 'origen_corregir';
  public const PROOFS = ['cliente' => 'Lo dijo el cliente', 'mensaje' => 'Se ve en el mensaje o el formulario', 'portal' => 'Lo confirma el portal', 'otro' => 'Otro soporte'];
  /** Temas donde importa cómo llegó la persona: quien busca y quien ofrece su inmueble. */
  private const TOPICS = ['arriendo', 'venta', 'arriendo o venta', 'captacion', 'recaptacion'];

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db, private Settings $settings)
  {
    $this->table = $db->table('scm_task_origins');
  }

  /** @param array<string,mixed> $task */
  public static function applies(array $task): bool
  {
    return in_array(CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task)), self::TOPICS, true)
      && !CommercialStatusCatalog::isClosed(trim((string) ($task['estado_comercial'] ?? '')), trim((string) ($task['estado'] ?? '')));
  }

  /** @param array<string,mixed> $task @return array<string,mixed> */
  public function view(array $task): array
  {
    self::assertApplies($task);
    $catalog = new MedioCatalog($this->db, $this->settings);
    $medio = $catalog->canonical((string) ($task['medio'] ?? ''));
    $base = (new MedioEquivalences($this->db))->of($medio, array_column($catalog->all(), 'aliases', 'nombre')[$medio] ?? []);
    $rows = $this->rows((int) $task['_ID']);
    $last = $rows !== [] ? $rows[count($rows) - 1] : null;
    $names = [];
    foreach (array_unique(array_column($rows, 'id_empleado')) as $id) {
      $names[(string) $id] = trim((string) $this->db->getVar('SELECT nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE id_empleado = ? LIMIT 1', [(string) $id])) ?: 'Funcionario';
    }
    return [
      'medio' => $medio, 'nota' => $base['nota'],
      'origen' => $last !== null ? (string) $last['origen'] : $base['origen'], 'canal' => $last !== null ? (string) $last['canal'] : $base['canal'],
      'corregido' => $last !== null, 'origenes' => MedioEquivalences::origins(), 'canales' => MedioEquivalences::channels(), 'soportes' => self::PROOFS,
      'historial' => array_map(static fn(array $row): array => [
        'fecha' => date('d/m/Y H:i', (int) $row['fecha']), 'quien' => $names[(string) $row['id_empleado']] ?? 'Funcionario', 'texto' => self::text((string) $row['origen'], (string) $row['canal']),
        'soporte' => self::PROOFS[(string) $row['soporte']] ?? '', 'motivo' => (string) $row['motivo'],
      ], array_reverse($rows)),
    ];
  }

  /**
   * @param array<string,mixed> $task @param array<string,mixed> $input origen, canal, soporte y motivo
   * @return string Lo que quedó, para la nota interna; vacío si no hubo cambio.
   */
  public function save(array $task, array $input, string $employee, int $now): string
  {
    self::assertApplies($task);
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim(strip_tags((string) $input[$key])) : '';
    [$origin, $channel, $proof, $reason] = [$text('origen'), $text('canal'), $text('soporte'), mb_substr($text('motivo'), 0, 500, 'UTF-8')];
    if ($origin !== '' && !isset(MedioEquivalences::origins()[$origin])) throw new \InvalidArgumentException('Elige un origen de la lista.');
    if ($channel !== '' && !isset(MedioEquivalences::channels()[$channel])) throw new \InvalidArgumentException('Elige un canal de la lista.');
    $current = $this->view($task);
    if ($current['origen'] === $origin && $current['canal'] === $channel) return '';
    if (!isset(self::PROOFS[$proof])) throw new \InvalidArgumentException('Elige cómo lo sabemos.');
    if (mb_strlen($reason, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe el motivo del cambio.');
    $this->ensureTable();
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $this->db->insert($this->table, ['id_ticket' => (int) $task['_ID'], 'medio' => (string) ($task['medio'] ?? ''), 'origen' => $origin, 'canal' => $channel, 'soporte' => $proof, 'motivo' => $reason, 'id_empleado' => $employee, 'fecha' => $now]);
      $this->db->update($this->db->table('jet_cct_tickets'), TaskTouch::stamp($now), ['_ID' => (int) $task['_ID']]);
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
    return 'Origen y canal corregidos: ' . self::text($origin, $channel) . '. ' . self::PROOFS[$proof] . '. Motivo: ' . $reason;
  }

  private static function text(string $origin, string $channel): string
  {
    return 'origen ' . (MedioEquivalences::origins()[$origin] ?? 'por confirmar') . ', canal ' . (MedioEquivalences::channels()[$channel] ?? 'por confirmar');
  }

  /** @param array<string,mixed> $task */
  private static function assertApplies(array $task): void
  {
    if (!self::applies($task)) throw new \InvalidArgumentException('El origen se corrige en tareas abiertas de arriendo, venta o captación.');
  }

  /** @return list<array<string,mixed>> */
  private function rows(int $ticket): array
  {
    $this->ensureTable();
    return $this->db->getResults("SELECT id, origen, canal, soporte, motivo, id_empleado, fecha FROM `{$this->table}` WHERE id_ticket = ? ORDER BY id ASC", [$ticket]);
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id {$key}, id_ticket BIGINT NOT NULL, medio VARCHAR(120) NOT NULL DEFAULT '', origen VARCHAR(40) NOT NULL DEFAULT '', canal VARCHAR(40) NOT NULL DEFAULT '',"
      . " soporte VARCHAR(20) NOT NULL DEFAULT '', motivo VARCHAR(500) NOT NULL DEFAULT '', id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL"
      . ($mysql ? ', KEY scm_task_origins_task (id_ticket, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
  }
}
