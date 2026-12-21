<?php

declare(strict_types=1);

namespace SCM\Commercial\FollowUp;

use SCM\Core\Database;

/**
 * Alertas de seguimiento guardadas: una por tarea, control y ciclo (clave única), con el nivel más alto que alcanzó. Repetir
 * la revisión, recibir dos veces el mismo dato o trasladar la tarea no crea otra ni la reinicia.
 */
final class FollowUpIncidents
{
  public const OPEN = 'abierta';
  public const RESOLVED = 'resuelta';
  public const FALSE_ALARM = 'falsa_alarma';

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db)
  {
    $this->table = $db->table('scm_followup_incidents');
  }

  /**
   * Pone al día las alertas de una tarea con lo que dice el motor y devuelve las que subieron de nivel (las que hay que
   * avisar), con el nivel que tenían antes.
   * @param array<string,array<string,mixed>> $controls
   * @return list<array{regla:string,nivel:int,antes:int,inicio:int,limite:int}>
   */
  public function sync(int $task, string $employee, array $controls, int $now, int $version): array
  {
    $this->ensureTable();
    $existing = [];
    foreach ($this->db->getResults("SELECT * FROM `{$this->table}` WHERE `id_tarea` = ?", [$task]) as $row) {
      $existing[$row['regla'] . '|' . $row['ciclo']] = $row;
    }
    $raised = [];
    foreach ($controls as $control) {
      $key = $control['regla'] . '|' . $control['ciclo'];
      $row = $existing[$key] ?? null;
      unset($existing[$key]);
      $before = (int) ($row['nivel'] ?? 0);
      if ($control['estado'] === 'activo' && $control['nivel'] > $before && ($row === null || $row['estado'] === self::OPEN)) {
        $data = ['nivel' => $control['nivel'], 'id_empleado' => $employee, 'limite' => $control['limite'], 'actualizada_en' => $now];
        if ($row === null) {
          $this->db->insert($this->table, $data + ['id_tarea' => $task, 'regla' => $control['regla'], 'ciclo' => $control['ciclo'], 'estado' => self::OPEN,
            'inicio' => $control['inicio'], 'abierta_en' => $now, 'politica' => $version]);
        } else {
          $this->db->update($this->table, $data, ['id' => (int) $row['id']]);
        }
        $raised[] = ['regla' => (string) $control['regla'], 'nivel' => (int) $control['nivel'], 'antes' => $before, 'inicio' => (int) $control['inicio'], 'limite' => (int) $control['limite']];
      } elseif ($row !== null && $row['estado'] === self::OPEN) {
        if ($control['cumplido_en'] > 0) {
          // Una acción tardía resuelve la alerta y conserva cuándo se hizo de verdad.
          $this->resolve((int) $row['id'], (int) $control['cumplido_en'], (string) $control['evidencia'], $now);
        } elseif ((string) $row['id_empleado'] !== $employee) {
          // Trasladada: la alerta sigue con el nuevo responsable, sin reiniciar el plazo.
          $this->db->update($this->table, ['id_empleado' => $employee, 'actualizada_en' => $now], ['id' => (int) $row['id']]);
        }
      }
    }
    // Un ciclo que ya no está (hubo un avance nuevo, la tarea ya tiene responsable) queda resuelto.
    foreach ($existing as $row) {
      if ($row['estado'] === self::OPEN) $this->resolve((int) $row['id'], $now, '', $now);
    }
    return $raised;
  }

  /**
   * Cierra las alertas de las tareas que ya no están abiertas.
   * @param list<int> $openTasks
   */
  public function closeMissing(array $openTasks, int $now): int
  {
    $this->ensureTable();
    $open = array_flip($openTasks);
    $closed = 0;
    foreach ($this->db->getResults("SELECT `id`, `id_tarea` FROM `{$this->table}` WHERE `estado` = ?", [self::OPEN]) as $row) {
      if (!isset($open[(int) $row['id_tarea']])) {
        $this->resolve((int) $row['id'], $now, 'cierre', $now);
        $closed++;
      }
    }
    return $closed;
  }

  private function resolve(int $id, int $at, string $evidence, int $now): void
  {
    $this->db->update($this->table, ['estado' => self::RESOLVED, 'resuelta_en' => $at, 'evidencia' => mb_substr($evidence, 0, 40), 'actualizada_en' => $now], ['id' => $id]);
  }

  private function ensureTable(): void
  {
    if ($this->ready) {
      return;
    }
    // En las pruebas (SQLite) la tabla la crea la base de prueba.
    if ($this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
      $this->db->pdo()->exec(
        "CREATE TABLE IF NOT EXISTS `{$this->table}` (
          `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          `id_tarea` BIGINT UNSIGNED NOT NULL,
          `regla` VARCHAR(20) NOT NULL,
          `ciclo` VARCHAR(40) NOT NULL,
          `id_empleado` VARCHAR(40) NOT NULL DEFAULT '',
          `nivel` TINYINT UNSIGNED NOT NULL,
          `estado` VARCHAR(20) NOT NULL,
          `inicio` BIGINT NOT NULL,
          `limite` BIGINT NOT NULL DEFAULT 0,
          `abierta_en` BIGINT NOT NULL,
          `actualizada_en` BIGINT NOT NULL,
          `resuelta_en` BIGINT NOT NULL DEFAULT 0,
          `evidencia` VARCHAR(40) NOT NULL DEFAULT '',
          `politica` INT UNSIGNED NOT NULL DEFAULT 1,
          `decision` VARCHAR(30) NOT NULL DEFAULT '',
          `decision_nota` VARCHAR(600) NOT NULL DEFAULT '',
          `decision_por` VARCHAR(40) NOT NULL DEFAULT '',
          `decision_en` BIGINT NOT NULL DEFAULT 0,
          PRIMARY KEY (`id`),
          UNIQUE KEY `tarea_regla_ciclo` (`id_tarea`, `regla`, `ciclo`),
          KEY `estado_nivel` (`estado`, `nivel`),
          KEY `empleado_estado` (`id_empleado`, `estado`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
      );
    }
    $this->ready = true;
  }
}
