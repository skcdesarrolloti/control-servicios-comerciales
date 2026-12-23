<?php

declare(strict_types=1);

namespace SCM\Commercial\OwnerNotices;

use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * La revisión que el informe le promete al propietario (tabla wp_scm_owner_reviews): días después de que el mensaje salió de
 * verdad, Mercadeo mira cómo va el inmueble y anota qué se hizo. Una por inmueble y vencimiento, aunque el mensaje se
 * reintente. No es una tarea de cliente (no entra en Todas las tareas ni en sus cifras) y no le escribe al propietario.
 *
 * Se cancela si el inmueble deja de estar público, cambia de propietario o él pide no recibir más avisos; si sale otro informe
 * del mismo inmueble, la anterior queda sustituida. Que el inmueble se actualice no la cancela: es justo lo que se revisa.
 */
final class OwnerReportReviews
{
  public const TABLE = 'scm_owner_reviews';
  /** Configuración › Inmuebles › Actualizaciones. */
  public const SETTING = 'commercial_owner_review_days';
  public const DEFAULT_DAYS = 15;
  public const MAX_DAYS = 90;
  public const PENDING = 'pendiente';
  public const DONE = 'hecha';
  public const CANCELLED = 'cancelada';
  public const REPLACED = 'sustituida';
  public const RESULTS = [
    'bien' => 'Va bien: se deja como está',
    'anuncio' => 'Se mejora el anuncio (fotos, video o texto)',
    'visibilidad' => 'Se le da más visibilidad en los portales',
    'precio' => 'Se revisa el precio con el propietario',
    'otro' => 'Otra cosa',
  ];
  /** Un aviso más viejo que esto ya no crea su revisión. */
  private const LOOK_BACK = 30;

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db, private int $trial, private int $days)
  {
    $this->table = $db->table(self::TABLE);
  }

  public static function days(?Settings $settings): int
  {
    try {
      $stored = $settings?->get(self::SETTING, 0);
    } catch (\Throwable) {
      $stored = 0;
    }
    $days = is_numeric($stored) ? (int) $stored : 0;
    return $days >= 1 && $days <= self::MAX_DAYS ? $days : self::DEFAULT_DAYS;
  }

  /**
   * Crea las de los informes que ya salieron. Cuenta desde que el correo o el WhatsApp salió de la cola, no desde que se
   * aprobó o se intentó: un mensaje que falló no crea ninguna.
   * @param string $notices Tabla de avisos. @param array<string,string> $approvers OwnerReportApprovals::approvers
   */
  public function create(string $notices, array $approvers, int $now): int
  {
    $known = array_fill_keys(array_map('intval', $this->db->getCol("SELECT id_aviso FROM `{$this->table()}` WHERE prueba = ?", [$this->trial])), true);
    $rows = array_filter($this->db->getResults("SELECT id, grupo, codigo, id_propietario, id_empleado, base, correo, whatsapp FROM `{$notices}` WHERE prueba = ? AND enviado > ? AND baja = 0 AND cierre <> 'retirado' AND COALESCE(informe, '') <> ''", [$this->trial, $now - self::LOOK_BACK * 86400]),
      static fn(array $row): bool => !isset($known[(int) $row['id']]));
    if ($rows === []) return 0;
    $deliveries = OwnerNoticeMessenger::deliveries($this->db, array_map(static fn(array $row): int => (int) $row['grupo'], array_values($rows)));
    $created = 0;
    foreach ($rows as $row) {
      // Cuándo salió el primero de los dos mensajes.
      $times = array_filter(array_column($deliveries[(int) $row['grupo']] ?? [], 'salio'));
      if ($times === []) continue;
      $sent = min($times);
      try {
        $this->db->insert($this->table, ['id_aviso' => (int) $row['id'], 'codigo' => $row['codigo'], 'id_propietario' => $row['id_propietario'], 'base' => $row['base'], 'prueba' => $this->trial, 'id_empleado' => $row['id_empleado'],
          'responsable' => $approvers[$row['grupo'] . '|' . $row['codigo']] ?? '', 'enviado' => $sent, 'vence' => $sent + $this->days * 86400, 'estado' => self::PENDING, 'creada' => $now]);
      } catch (\PDOException $exception) {
        if (!in_array((string) $exception->getCode(), ['23000', '19'], true)) throw $exception;
        continue;
      }
      $created++;
      // La nueva manda: la que quedaba de un informe anterior ya no se hace.
      foreach ($this->db->getCol("SELECT id FROM `{$this->table}` WHERE codigo = ? AND prueba = ? AND estado = ? AND id_aviso < ?", [$row['codigo'], $this->trial, self::PENDING, (int) $row['id']]) as $id) {
        $this->db->update($this->table, ['estado' => self::REPLACED, 'motivo' => 'Se envió un informe más reciente', 'cerrada' => $now], ['id' => (int) $id, 'estado' => self::PENDING]);
      }
    }
    return $created;
  }

  /** @return list<array<string,mixed>> */
  public function pending(): array
  {
    return $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE prueba = ? AND estado = ? ORDER BY vence, id", [$this->trial, self::PENDING]);
  }

  /** @return array<string,mixed>|null */
  public function find(int $id): ?array
  {
    return $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE id = ? AND prueba = ?", [$id, $this->trial]);
  }

  public function cancel(int $id, string $reason, int $now): void
  {
    $this->db->update($this->table(), ['estado' => self::CANCELLED, 'motivo' => mb_substr($reason, 0, 200, 'UTF-8'), 'cerrada' => $now], ['id' => $id, 'estado' => self::PENDING]);
  }

  /** @return bool false si otra persona ya la hizo. */
  public function finish(int $id, string $result, string $note, string $by, int $now): bool
  {
    return $this->db->update($this->table(), ['estado' => self::DONE, 'resultado' => $result, 'nota' => $note, 'hecha_por' => $by, 'cerrada' => $now], ['id' => $id, 'estado' => self::PENDING]) === 1;
  }

  public function dueCount(int $now): int
  {
    return (int) $this->db->getVar("SELECT COUNT(*) FROM `{$this->table()}` WHERE prueba = ? AND estado = ? AND vence <= ?", [$this->trial, self::PENDING, $now]);
  }

  /** La revisión de cada aviso, para el listado. @param list<int> $notices @return array<int,array<string,mixed>> */
  public function of(array $notices): array
  {
    $out = [];
    foreach (array_chunk($notices, 200) as $chunk) {
      foreach ($this->db->getResults("SELECT * FROM `{$this->table()}` WHERE id_aviso IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $row) $out[(int) $row['id_aviso']] = $row;
    }
    return $out;
  }

  private function table(): string
  {
    if ($this->ready) return $this->table;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id {$key}, id_aviso BIGINT NOT NULL, codigo VARCHAR(20) NOT NULL, id_propietario VARCHAR(40) NOT NULL, base BIGINT NOT NULL, prueba TINYINT NOT NULL DEFAULT 0, id_empleado VARCHAR(40) NOT NULL DEFAULT '',"
      . " responsable VARCHAR(40) NOT NULL DEFAULT '', enviado BIGINT NOT NULL, vence BIGINT NOT NULL, estado VARCHAR(20) NOT NULL DEFAULT 'pendiente', motivo VARCHAR(200) NOT NULL DEFAULT '', resultado VARCHAR(20) NOT NULL DEFAULT '', nota VARCHAR(600) NOT NULL DEFAULT '',"
      . " hecha_por VARCHAR(40) NOT NULL DEFAULT '', cerrada BIGINT NOT NULL DEFAULT 0, creada BIGINT NOT NULL DEFAULT 0,"
      . ' UNIQUE ' . ($mysql ? 'KEY scm_owner_reviews_cycle ' : '') . '(codigo, base, prueba)'
      . ($mysql ? ', KEY scm_owner_reviews_state (prueba, estado, vence), KEY scm_owner_reviews_notice (id_aviso)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
    return $this->table;
  }
}
