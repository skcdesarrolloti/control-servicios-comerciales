<?php

declare(strict_types=1);

namespace SCM\Commercial\Captation;

use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Traslado de una captación con aceptación: la tarea pasa de una vez a la lista de quien la recibe (si no, no podría
 * verla), pero la responsabilidad sigue siendo de quien la entregó hasta que el otro la acepte. Si no la acepta, la
 * devuelve con el motivo. Sin respuesta, sale en Captaciones por revisar.
 */
final class CaptationHandoff
{
  public const PENDING = 'pendiente';

  private string $only;

  /** @param string|null $only A quién aplica; null lo toma de Configuración. */
  public function __construct(private Database $db, ?string $only = null)
  {
    $this->only = $only ?? CaptationTrial::scope(new Settings($db));
  }

  private function table(): string
  {
    return CaptationTables::name($this->db, CaptationTables::HANDOFFS);
  }

  /**
   * Registra el traslado. Un traslado nuevo deja sin efecto el que estuviera por aceptar.
   * @param array<string,mixed> $before La tarea como estaba antes.
   * @return bool Si quien la recibe tiene que aceptarla.
   */
  public function start(array $before, string $to, string $toName, string $reason, string $author, int $now): bool
  {
    $id = (int) ($before['_ID'] ?? 0);
    if ($id <= 0 || !CaptationTrial::isCaptation($before)) {
      return false;
    }
    $this->db->update($this->table(), ['estado' => 'anulado', 'respondido' => $now], ['id_tarea' => $id, 'estado' => self::PENDING]);
    if (!CaptationTrial::includes($to, $this->only) || trim($to) === trim($author)) {
      return false;
    }
    $this->db->insert($this->table(), ['id_tarea' => $id, 'de' => trim((string) ($before['id_empleado'] ?? '')), 'de_nombre' => mb_substr(trim((string) ($before['nombre_empleado'] ?? $before['empleado'] ?? '')), 0, 180),
      'para' => trim($to), 'para_nombre' => mb_substr($toName, 0, 180), 'motivo' => mb_substr(trim(strip_tags($reason)), 0, 500), 'autor' => $author, 'fecha' => $now]);
    return true;
  }

  /** El traslado por aceptar de esa tarea. @return array<string,mixed>|null */
  public function pending(int $task): ?array
  {
    return $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE `id_tarea` = ? AND `estado` = ? ORDER BY `id` DESC LIMIT 1", [$task, self::PENDING]);
  }

  /** @return array<int,array<string,mixed>> tarea => traslado por aceptar */
  public function allPending(): array
  {
    $out = [];
    foreach ($this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `estado` = ? ORDER BY `id`", [self::PENDING]) as $row) $out[(int) $row['id_tarea']] = $row;
    return $out;
  }

  /**
   * Quien recibió la tarea la acepta o la devuelve. Al devolverla, el controlador la traslada de vuelta.
   * @return array<string,mixed> El traslado respondido.
   */
  public function answer(int $task, string $employee, bool $accept, string $note, int $now): array
  {
    $row = $this->pending($task);
    if ($row === null) {
      throw new \InvalidArgumentException('Este traslado ya no está por aceptar. Actualiza la ventana.');
    }
    if (trim($employee) === '' || trim($employee) !== (string) $row['para']) {
      throw new \InvalidArgumentException('Solo quien recibió la tarea puede aceptarla o devolverla.');
    }
    $note = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($note))), 0, 500);
    if (!$accept && mb_strlen($note) < 5) {
      throw new \InvalidArgumentException('Escribe por qué la devuelves.');
    }
    if (!$accept && in_array((string) $row['de'], ['', '0'], true)) {
      throw new \InvalidArgumentException('La tarea no tenía responsable antes. Trasládala a otra persona.');
    }
    $this->db->update($this->table(), ['estado' => $accept ? 'aceptado' : 'devuelto', 'respondido' => $now, 'nota' => $note], ['id' => (int) $row['id']]);
    return $row;
  }

  /** Si al devolverla no se pudo trasladar de vuelta, sigue por aceptar. */
  public function undo(int $id): void
  {
    $this->db->update($this->table(), ['estado' => self::PENDING, 'respondido' => 0, 'nota' => ''], ['id' => $id]);
  }
}
