<?php

declare(strict_types=1);

namespace SCM\Commercial\Recovery;

use SCM\Commercial\Calls\PublicTaskConversation;
use SCM\Commercial\Closures\ClosureCatalog;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\CommercialTaskTools;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\ColombiaBusinessCalendar;

/**
 * Recuperaciones de Mercadeo: en una tarea de arriendo o de venta que se perdió o se postergó, quien intervino con el cliente
 * lo deja anotado con su soporte (una gestión registrada, un mensaje o una cotización suya en esa tarea).
 *
 * Aquí solo se guarda qué se hizo. Si la búsqueda se reactivó, si terminó en contrato o venta y cuánto ingresó lo comprueba
 * **solo Reportes** (backend/RecuperacionMercadeo.php): un cambio de columnas o de valores va en los dos.
 *
 * Tabla wp_scm_marketing_recoveries: solo se agregan filas. «Quitar» es otra fila con su motivo. Las filas «alcance» dicen
 * desde cuándo está activo para todo el equipo: antes no se puede asegurar que esté todo lo que se hizo.
 */
final class MarketingRecoveries
{
  public const ACTION = 'recuperacion_registrar';
  private const ENTRY = 'registro';
  private const REMOVAL = 'anulacion';
  private const SCOPE = 'alcance';
  private const MIN_REASON = 5;
  private const CONTACT = 'Gestión registrada: ';

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db)
  {
    $this->table = $db->table('scm_marketing_recoveries');
  }

  /** Si a esta persona ya le sale: en prueba, solo a una; activo, a los cargos con el permiso. */
  public static function enabled(Settings $settings, string $actor): bool
  {
    return ModuleActivation::includes($actor, ModuleActivation::scope($settings, ModuleActivation::RECOVERY));
  }

  /** Crea la tabla si falta. Se llama antes de abrir una transacción: en MySQL crear una tabla la cierra. */
  public function prepare(): self
  {
    $this->ensureTable();
    return $this;
  }

  /** Deja escrito desde cuándo el registro es de todo el equipo, en prueba o apagado. */
  public function mark(string $mode, string $actor, int $now): void
  {
    $this->ensureTable();
    $this->add(['accion' => self::SCOPE, 'alcance' => $mode, 'id_empleado' => $actor, 'fecha' => $now, 'creado_en' => $now]);
  }

  /**
   * Si a esa persona le sale el botón: la tarea sigue perdida o postergada, o ya se reactivó y le queda algo por anotar o por ver.
   * @param array<string,mixed> $task
   */
  public function applies(array $task, string $actor): bool
  {
    $loss = $this->loss($task);
    if ($loss === null) return false;
    return $this->reopened($task, $loss) === null || $this->proofs($task, $loss, $actor) !== [] || $this->rows((int) $task['_ID']) !== [];
  }

  /** @param array<string,mixed> $task @return array<string,mixed> */
  public function view(array $task, string $actor): array
  {
    $loss = $this->loss($task) ?? throw new \InvalidArgumentException('Solo se recupera una tarea de arriendo o de venta que se perdió o se postergó.');
    $names = [];
    $rows = $this->rows((int) $task['_ID']);
    $removed = array_column(array_filter($rows, static fn(array $row): bool => $row['accion'] === self::REMOVAL), null, 'id_anula');
    $name = function (string $id) use (&$names): string {
      return $names[$id] ??= trim((string) $this->db->getVar('SELECT `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [$id])) ?: 'Funcionario ' . $id;
    };
    $saved = [];
    foreach (array_reverse($rows) as $row) {
      if ($row['accion'] !== self::ENTRY) continue;
      $gone = $removed[$row['id']] ?? null;
      $saved[] = ['id' => (int) $row['id'], 'texto' => self::label((string) $row['gestion']), 'fecha' => self::when((int) $row['fecha']), 'quien' => $name((string) $row['id_empleado']),
        'quitar' => $gone === null && (string) $row['id_empleado'] === $actor, 'quitada' => $gone === null ? '' : $name((string) $gone['id_empleado']) . ': ' . $gone['motivo']];
    }
    return [
      'perdida' => ($loss['accion'] === 'postergacion' ? 'Se postergó' : 'Se cerró') . ' el ' . self::when((int) $loss['fecha']) . ((string) $loss['motivo'] !== '' ? ': ' . $loss['motivo'] : ''),
      'responsable' => (string) $loss['id_empleado'] === $actor,
      'soportes' => array_map(static fn(array $item): string => $item['texto'], $this->proofs($task, $loss, $actor)),
      'registradas' => $saved,
    ];
  }

  /**
   * @param array<string,mixed> $task @param array<string,mixed> $input soporte, o quitar y motivo
   * @return string Lo que quedó, para la nota interna.
   * @throws \InvalidArgumentException Con lo que falta.
   */
  public function save(array $task, array $input, string $actor, int $now): string
  {
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $input[$key]))), 0, 300, 'UTF-8') : '';
    $id = (int) $task['_ID'];
    if ($actor === '') throw new \InvalidArgumentException('No se sabe quién eres: vuelve a entrar al panel.');
    $loss = $this->loss($task) ?? throw new \InvalidArgumentException('Solo se recupera una tarea de arriendo o de venta que se perdió o se postergó.');
    if ($text('quitar') !== '') {
      $row = array_values(array_filter($this->rows($id), static fn(array $item): bool => (int) $item['id'] === (int) $text('quitar') && $item['accion'] === self::ENTRY))[0] ?? null;
      if ($row === null || (string) $row['id_empleado'] !== $actor || $this->removed((int) $row['id'])) throw new \InvalidArgumentException('Esa intervención no es tuya o ya se había quitado.');
      if (mb_strlen($text('motivo'), 'UTF-8') < self::MIN_REASON) throw new \InvalidArgumentException('Escribe por qué la quitas.');
      $this->add(['accion' => self::REMOVAL, 'id_tarea' => $id, 'id_anula' => (int) $row['id'], 'motivo' => $text('motivo'), 'id_empleado' => $actor, 'fecha' => $now, 'creado_en' => $now]);
      return 'Intervención de Mercadeo quitada: ' . $text('motivo');
    }
    if ((string) $loss['id_empleado'] === $actor) throw new \InvalidArgumentException('Eres el responsable de esta tarea: retomarla es tu trabajo normal y no cuenta como recuperación de Mercadeo.');
    $proof = $this->proofs($task, $loss, $actor)[$text('soporte')] ?? null;
    if ($proof === null) throw new \InvalidArgumentException('Elige qué hiciste con el cliente. Si no está en la lista, primero usa Registrar gestión.');
    $this->add(['accion' => self::ENTRY, 'id_tarea' => $id, 'id_cierre' => (int) $loss['id'], 'gestion' => $proof['gestion'], 'evidencia_tipo' => $proof['tipo'], 'evidencia_id' => (string) $proof['id'],
      'id_empleado' => $actor, 'fecha' => $proof['fecha'], 'creado_en' => $now]);
    return 'Intervención de Mercadeo registrada: ' . mb_strtolower(self::label($proof['gestion']), 'UTF-8') . ' del ' . self::when($proof['fecha']) . '.';
  }

  /**
   * Lo que esta persona hizo en la tarea después de perderse, antes de que se reactivara, y todavía no está anotado.
   * @param array<string,mixed> $task @param array<string,mixed> $loss
   * @return array<string,array{tipo:string,id:int,fecha:int,gestion:string,texto:string}>
   */
  private function proofs(array $task, array $loss, string $actor): array
  {
    if ($actor === '' || strtolower($actor) === PublicTaskConversation::CLIENT_MARK || (string) $loss['id_empleado'] === $actor) return [];
    $id = (int) $task['_ID'];
    $since = (int) $loss['fecha'];
    $until = $this->reopened($task, $loss) ?? PHP_INT_MAX;
    $items = [];
    $add = static function (string $key, string $type, array $row, string $kind, string $text) use (&$items, $since, $until): void {
      $at = (int) $row['fecha'] > 1000000000 ? (int) $row['fecha'] : (int) strtotime((string) ($row['cct_created'] ?? ''));
      if ($at < $since || $at > $until) return;
      $items[$key . $row['_ID']] = ['tipo' => $type, 'id' => (int) $row['_ID'], 'fecha' => $at, 'gestion' => $kind, 'texto' => self::when($at) . ' · ' . mb_strimwidth($text, 0, 90, '…')];
    };
    $plain = static fn(mixed $value): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    foreach ($this->own('jet_cct_notas_ticket', 'observacion', $id, $actor) as $row) {
      $text = $plain($row['texto']);
      if (str_starts_with($text, self::CONTACT)) $add('n', 'nota', $row, str_starts_with($text, self::CONTACT . 'Llamada') ? 'llamada' : 'mensaje', substr($text, strlen(self::CONTACT)));
    }
    foreach ($this->own('jet_cct_historial_del_ticket', 'respuesta', $id, $actor) as $row) {
      $text = $plain($row['texto']);
      // Los cambios de estado, los traslados y las cotizaciones también dejan una línea: no son un mensaje al cliente.
      if ($text === '' || str_contains($text, 'Estado comercial actualizado de "') || str_starts_with($text, 'Responsable comercial actualizado') || str_starts_with($text, 'La tarea volvió a ') || (int) ($row['id_cotizacion_comercial'] ?? 0) > 0) continue;
      $add('h', 'historial', $row, 'mensaje', 'Mensaje: ' . $text);
    }
    foreach ($this->own('jet_cct_cotizacion_inmuebles', "''", $id, $actor) as $row) $add('c', 'cotizacion', $row, 'propuesta', 'Cotización #' . $row['_ID']);
    foreach ($this->rows($id) as $row) {
      if ($row['accion'] === self::ENTRY && !$this->removed((int) $row['id'])) unset($items[$row['evidencia_tipo'][0] . $row['evidencia_id']]);
    }
    uasort($items, static fn(array $a, array $b): int => $b['fecha'] <=> $a['fecha']);
    return array_slice($items, 0, 15, true);
  }

  /** La última vez que se perdió o se postergó, si no terminó con nosotros. @param array<string,mixed> $task @return array<string,mixed>|null */
  private function loss(array $task): ?array
  {
    if (!in_array(CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task)), ['arriendo', 'venta', 'arriendo o venta'], true)) return null;
    try {
      $rows = $this->db->getResults('SELECT `id`, `accion`, `resultado`, `motivo`, `id_empleado`, `fecha` FROM `' . $this->db->table('scm_task_closures') . "` WHERE `id_tarea` = ? AND `accion` IN ('cierre', 'postergacion') ORDER BY `fecha` DESC, `id` DESC LIMIT 20", [(int) $task['_ID']]);
    } catch (\PDOException) {
      return null;
    }
    foreach ($rows as $row) {
      if ($row['accion'] === 'postergacion' || !in_array((string) $row['resultado'], ['R01', ...ClosureCatalog::LINKED], true)) return $row;
    }
    return null;
  }

  /**
   * Cuándo volvió a estar abierta después de perderse; null si sigue perdida o postergada.
   * @param array<string,mixed> $task @param array<string,mixed> $loss
   */
  private function reopened(array $task, array $loss): ?int
  {
    if (!CommercialStatusCatalog::isOpen((string) ($task['estado_comercial'] ?? ''), (string) ($task['estado'] ?? '')) && !in_array(trim((string) ($task['estado_comercial'] ?? '')), ['Entregado', 'Vendido'], true)) return null;
    $times = [];
    foreach (['jet_cct_notas_ticket' => 'observacion', 'jet_cct_historial_del_ticket' => 'respuesta'] as $table => $column) {
      try {
        $rows = $this->db->getResults("SELECT `fecha`, SUBSTR(`{$column}`, 1, 400) AS `texto` FROM `" . $this->db->table($table) . "` WHERE `id_ticket` = ? AND (`fecha` + 0) >= (? + 0) AND (`{$column}` LIKE '%Estado comercial actualizado de %' OR `{$column}` LIKE 'La tarea volvi%')", [(string) $task['_ID'], (int) $loss['fecha']]);
      } catch (\PDOException) {
        continue;
      }
      foreach ($rows as $row) {
        $text = html_entity_decode((string) $row['texto'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('/(?:Estado comercial actualizado de "[^"]*" a|^La tarea volvió a) "([^"]*)"/u', $text, $match) === 1 && CommercialStatusCatalog::isOpen($match[1])) $times[] = (int) $row['fecha'];
      }
    }
    return $times !== [] ? min($times) : (int) $loss['fecha'];
  }

  private static function label(string $kind): string
  {
    return ['llamada' => 'Llamada', 'mensaje' => 'Mensaje o contacto', 'propuesta' => 'Cotización'][$kind] ?? 'Gestión';
  }

  private static function when(int $at): string
  {
    return (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE))->format('d/m/Y g:i a');
  }

  /** @return list<array<string,mixed>> */
  private function own(string $table, string $column, int $task, string $actor): array
  {
    $text = $column === "''" ? "''" : "SUBSTR(`{$column}`, 1, 400)";
    $quote = $table === 'jet_cct_historial_del_ticket' ? ', `id_cotizacion_comercial`' : '';
    $sql = static fn(string $extra): string => "SELECT `_ID`, `fecha`, `cct_created`, {$text} AS `texto`{$extra} FROM `%s` WHERE `id_ticket` = ? AND TRIM(CAST(`id_empleado` AS CHAR)) = ? ORDER BY `_ID` DESC LIMIT 60";
    foreach (array_unique([$quote, '']) as $extra) {
      try {
        return $this->db->getResults(sprintf($sql($extra), $this->db->table($table)), [(string) $task, $actor]);
      } catch (\PDOException) {
        continue;
      }
    }
    return [];
  }

  private function removed(int $entry): bool
  {
    return $this->db->getVar("SELECT 1 FROM `{$this->table}` WHERE `accion` = ? AND `id_anula` = ? LIMIT 1", [self::REMOVAL, $entry]) !== null;
  }

  /** @return list<array<string,mixed>> */
  private function rows(int $task): array
  {
    $this->ensureTable();
    return $this->db->getResults("SELECT * FROM `{$this->table}` WHERE `id_tarea` = ? ORDER BY `id` ASC", [$task]);
  }

  /** @param array<string,mixed> $row */
  private function add(array $row): void
  {
    $this->db->insert($this->table, $row + ['accion' => '', 'alcance' => '', 'id_tarea' => 0, 'id_cierre' => 0, 'gestion' => '', 'evidencia_tipo' => '', 'evidencia_id' => '', 'id_anula' => 0, 'motivo' => '', 'id_empleado' => '', 'fecha' => 0, 'creado_en' => 0]);
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (`id` {$key}, `accion` VARCHAR(12) NOT NULL, `alcance` VARCHAR(12) NOT NULL DEFAULT '', `id_tarea` BIGINT NOT NULL DEFAULT 0, `id_cierre` BIGINT NOT NULL DEFAULT 0,"
      . " `gestion` VARCHAR(20) NOT NULL DEFAULT '', `evidencia_tipo` VARCHAR(20) NOT NULL DEFAULT '', `evidencia_id` VARCHAR(40) NOT NULL DEFAULT '', `id_anula` BIGINT NOT NULL DEFAULT 0, `motivo` VARCHAR(300) NOT NULL DEFAULT '',"
      . " `id_empleado` VARCHAR(40) NOT NULL DEFAULT '', `fecha` BIGINT NOT NULL DEFAULT 0, `creado_en` BIGINT NOT NULL DEFAULT 0"
      . ($mysql ? ', KEY `tarea` (`id_tarea`, `id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ')'));
    $this->ready = true;
  }
}
