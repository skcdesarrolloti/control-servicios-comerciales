<?php

declare(strict_types=1);

namespace SCM\Commercial\OwnerNotices;

use SCM\Core\Database;

/**
 * Aprobación de Mercadeo antes de escribirle al propietario (tabla wp_scm_owner_approvals): una fila por propietario,
 * inmueble y vencimiento, con la versión del informe que se aprueba. Si el informe cambia, sube la versión y hay que
 * aprobarla de nuevo; al propietario le llega la que se aprobó. Reglas en OwnerNotices; Reportes lee la tabla
 * (backend: PromocionInmueble).
 */
final class OwnerReportApprovals
{
  public const TABLE = 'scm_owner_approvals';
  public const PENDING = 'pendiente';
  public const APPROVED = 'aprobado';
  public const RETURNED = 'devuelto';
  public const SENT = 'enviado';
  public const VOID = 'anulado';
  /** Las que todavía no terminan. */
  private const OPEN = [self::PENDING, self::APPROVED, self::RETURNED];

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db, private int $trial)
  {
    $this->table = $db->table(self::TABLE);
  }

  /** @return list<array<string,mixed>> */
  public function open(): array
  {
    return $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE prueba = ? AND estado IN (?, ?, ?) ORDER BY vence, id", [$this->trial, ...self::OPEN]);
  }

  /** @return array<string,mixed>|null */
  public function find(int $id): ?array
  {
    return $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE id = ? AND prueba = ?", [$id, $this->trial]);
  }

  /** @param array<string,mixed> $property Fila de OwnerNotices::properties. @return array<string,mixed>|null */
  public function of(array $property): ?array
  {
    return $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE id_propietario = ? AND codigo = ? AND base = ? AND prueba = ?", [$property['id_propietario'], $property['codigo'], $property['base'], $this->trial]);
  }

  /**
   * Las del mismo mensaje: un propietario con varios inmuebles del mismo consultor/a recibe uno solo, y se aprueba completo.
   * @param array<string,mixed> $row
   * @return list<array<string,mixed>>
   */
  public function batch(array $row): array
  {
    return $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE id_propietario = ? AND id_empleado = ? AND prueba = ? AND estado = ? ORDER BY id", [$row['id_propietario'], $row['id_empleado'], $this->trial, $row['estado']]);
  }

  /**
   * Deja un informe por aprobar; si ya estaba (devuelto o anulado), con una versión nueva.
   * @param array<string,mixed> $property @param array<string,mixed>|null $report
   */
  public function request(array $property, ?array $report, string $by, int $now): void
  {
    $data = ['vence' => $property['vence'], 'id_empleado' => $property['id_funcionario'], 'estado' => self::PENDING, 'informe' => self::encode($report), 'huella' => OwnerReport::fingerprint($report, $property),
      'motivo' => '', 'pedido_por' => $by, 'pedido' => $now, 'decidido_por' => '', 'decidido' => 0];
    $row = $this->of($property);
    if ($row !== null) {
      $version = (int) $row['version'] + 1;
      $this->db->update($this->table, $data + ['version' => $version, 'historial' => self::log($row, 'pedido', $by, $now, $version)], ['id' => (int) $row['id']]);
      return;
    }
    try {
      $this->db->insert($this->table, $data + ['codigo' => $property['codigo'], 'id_propietario' => $property['id_propietario'], 'base' => $property['base'], 'prueba' => $this->trial, 'version' => 1, 'historial' => self::log([], 'pedido', $by, $now, 1)]);
    } catch (\PDOException $exception) {
      // Otra corrida lo pidió al mismo tiempo: vale la primera.
      if (!in_array((string) $exception->getCode(), ['23000', '19'], true)) throw $exception;
    }
  }

  /**
   * El informe ya no dice lo mismo: versión nueva, y si estaba aprobada vuelve a quedar por aprobar.
   * @param array<string,mixed> $row @param array<string,mixed>|null $report
   */
  public function renew(array $row, ?array $report, string $fingerprint, int $now): void
  {
    $version = (int) $row['version'] + 1;
    $this->db->update($this->table, ['estado' => self::PENDING, 'version' => $version, 'informe' => self::encode($report), 'huella' => $fingerprint, 'decidido_por' => '', 'decidido' => 0,
      'historial' => self::log($row, 'cambio', '', $now, $version)], ['id' => (int) $row['id'], 'version' => (int) $row['version']]);
  }

  /** @param array<string,mixed> $row @return bool false si otra persona ya decidió. */
  public function decide(array $row, string $state, string $by, string $reason, int $now): bool
  {
    return $this->db->update($this->table, ['estado' => $state, 'motivo' => $reason, 'decidido_por' => $by, 'decidido' => $now, 'historial' => self::log($row, $state, $by, $now, (int) $row['version'], $reason)],
      ['id' => (int) $row['id'], 'estado' => self::PENDING, 'version' => (int) $row['version']]) === 1;
  }

  /** @param array<string,mixed> $row */
  public function void(array $row, string $reason, int $now): void
  {
    $this->db->update($this->table, ['estado' => self::VOID, 'motivo' => $reason, 'historial' => self::log($row, self::VOID, '', $now, (int) $row['version'], $reason)], ['id' => (int) $row['id'], 'estado' => $row['estado']]);
  }

  /** @param list<int> $ids */
  public function sent(array $ids, int $group, int $now): void
  {
    foreach ($ids as $id) $this->db->update($this->table, ['estado' => self::SENT, 'grupo' => $group, 'enviado' => $now], ['id' => $id]);
  }

  /** Quién aprobó cada aviso: «grupo|codigo» => id_empleado. @return array<string,string> */
  public function approvers(): array
  {
    $out = [];
    foreach ($this->db->getResults("SELECT grupo, codigo, decidido_por FROM `{$this->table()}` WHERE prueba = ? AND estado = ?", [$this->trial, self::SENT]) as $row) $out[$row['grupo'] . '|' . $row['codigo']] = (string) $row['decidido_por'];
    return $out;
  }

  public function count(): int
  {
    return (int) $this->db->getVar("SELECT COUNT(*) FROM `{$this->table()}` WHERE prueba = ? AND estado = ?", [$this->trial, self::PENDING]);
  }

  /** @param array<string,mixed>|null $report */
  private static function encode(?array $report): string
  {
    return $report === null ? '' : (string) json_encode($report, JSON_UNESCAPED_UNICODE);
  }

  /** Lo que ha pasado con la aprobación, para saber quién aprobó qué versión. @param array<string,mixed> $row */
  private static function log(array $row, string $what, string $by, int $now, int $version, string $reason = ''): string
  {
    $past = json_decode((string) ($row['historial'] ?? ''), true);
    $past = is_array($past) ? array_slice($past, -29) : [];
    $past[] = array_filter(['fecha' => $now, 'que' => $what, 'version' => $version, 'por' => $by, 'motivo' => $reason], static fn($value): bool => $value !== '');
    return (string) json_encode($past, JSON_UNESCAPED_UNICODE);
  }

  private function table(): string
  {
    if ($this->ready) return $this->table;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id {$key}, codigo VARCHAR(20) NOT NULL, id_propietario VARCHAR(40) NOT NULL, base BIGINT NOT NULL, vence BIGINT NOT NULL, id_empleado VARCHAR(40) NOT NULL DEFAULT '', prueba TINYINT NOT NULL DEFAULT 0,"
      . " version INT NOT NULL DEFAULT 1, huella CHAR(40) NOT NULL DEFAULT '', informe MEDIUMTEXT NULL, estado VARCHAR(20) NOT NULL DEFAULT 'pendiente', motivo VARCHAR(600) NOT NULL DEFAULT '', pedido_por VARCHAR(40) NOT NULL DEFAULT '', pedido BIGINT NOT NULL DEFAULT 0,"
      . " decidido_por VARCHAR(40) NOT NULL DEFAULT '', decidido BIGINT NOT NULL DEFAULT 0, grupo BIGINT NOT NULL DEFAULT 0, enviado BIGINT NOT NULL DEFAULT 0, historial TEXT NULL,"
      . ' UNIQUE ' . ($mysql ? 'KEY scm_owner_approvals_cycle ' : '') . '(id_propietario, codigo, base, prueba)'
      . ($mysql ? ', KEY scm_owner_approvals_state (prueba, estado)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
    return $this->table;
  }
}
