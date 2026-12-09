<?php

declare(strict_types=1);

namespace SCM\Commercial\Quotes;

use SCM\Core\Database;

/**
 * Solicitudes de autorización de cotizaciones con menos de CommercialQuotesService::MIN_PROPERTIES inmuebles
 * (scm_quote_authorizations, tabla propia del panel). La cotización no se guarda en jet_cct_cotizacion_inmuebles hasta
 * que gerencia la autoriza: esa tabla la leen el portal del cliente, los reportes y los otros paneles, y una pendiente
 * no debe aparecer ahí. `datos` guarda lo que llenó el consultor/a (cliente, tipo, inmuebles, observaciones).
 */
final class QuoteAuthorizationRepository
{
  public const PENDING = 'pendiente';
  public const APPROVED = 'autorizada';
  public const REJECTED = 'rechazada';
  /** La tarea recibió una cotización completa (3 o más) antes de que gerencia respondiera. */
  public const CANCELLED = 'anulada';
  public const STATES = [self::PENDING => 'Pendiente', self::APPROVED => 'Autorizada', self::REJECTED => 'Rechazada', self::CANCELLED => 'Anulada'];

  private bool $ready = false;

  public function __construct(private Database $db) {}

  private function table(): string
  {
    return $this->db->table('scm_quote_authorizations');
  }

  private function install(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';
    $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $this->table() . "` (id {$key}, id_ticket BIGINT NOT NULL, id_empleado VARCHAR(40) NOT NULL, nombre_empleado VARCHAR(160) NOT NULL DEFAULT '',"
      . " cliente VARCHAR(160) NOT NULL DEFAULT '', tipo VARCHAR(20) NOT NULL DEFAULT '', inmuebles VARCHAR(500) NOT NULL DEFAULT '', consultado VARCHAR(40) NOT NULL DEFAULT '',"
      . " motivo TEXT NOT NULL, datos {$text} NOT NULL, estado VARCHAR(20) NOT NULL DEFAULT 'pendiente', id_cotizacion BIGINT NOT NULL DEFAULT 0,"
      . " revisado_por VARCHAR(40) NOT NULL DEFAULT '', nombre_revisor VARCHAR(160) NOT NULL DEFAULT '', respuesta TEXT, creado VARCHAR(19) NOT NULL, revisado VARCHAR(19) NOT NULL DEFAULT ''"
      . ($mysql ? ', KEY scm_quote_auth_state (estado), KEY scm_quote_auth_ticket (id_ticket), KEY scm_quote_auth_employee (id_empleado)) DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
  }

  /** @param array<string,mixed> $data @return int Número de la solicitud. */
  public function insert(array $data): int
  {
    $this->install();
    $this->db->insert($this->table(), $data + ['creado' => date('Y-m-d H:i:s'), 'estado' => self::PENDING]);
    return (int) $this->db->lastInsertId();
  }

  /** @return array<string,mixed>|null */
  public function find(int $id): ?array
  {
    if ($id <= 0) return null;
    $this->install();
    return $this->db->getRow('SELECT * FROM `' . $this->table() . '` WHERE id = ? LIMIT 1', [$id]);
  }

  /** @param array<string,mixed> $data */
  public function update(int $id, array $data): void
  {
    $this->install();
    $this->db->update($this->table(), $data, ['id' => $id]);
  }

  /**
   * Pasa de pendiente al estado dado solo si sigue pendiente: si dos personas responden a la vez, gana la primera.
   * @param array<string,mixed> $data
   */
  public function resolve(int $id, string $state, array $data): bool
  {
    $this->install();
    $sets = ['estado = ?'];
    $args = [$state];
    foreach ($data as $column => $value) {
      $sets[] = '`' . $column . '` = ?';
      $args[] = $value;
    }
    $args[] = $id;
    $args[] = self::PENDING;
    $statement = $this->db->pdo()->prepare('UPDATE `' . $this->table() . '` SET ' . implode(', ', $sets) . ' WHERE id = ? AND estado = ?');
    $statement->execute($args);
    return $statement->rowCount() > 0;
  }

  /** @return list<array<string,mixed>> Solicitudes de una tarea, la más reciente primero. */
  public function forTask(int $ticketId): array
  {
    if ($ticketId <= 0) return [];
    $this->install();
    return $this->db->getResults('SELECT * FROM `' . $this->table() . '` WHERE id_ticket = ? ORDER BY id DESC LIMIT 20', [$ticketId]);
  }

  /**
   * Listado: $scope null = de todo el equipo; id_empleado = solo las de esa persona. Las resueltas, de los últimos $days días.
   * @return list<array<string,mixed>>
   */
  public function search(string $state, ?string $scope, int $days = 30): array
  {
    $this->install();
    $where = ['estado = ?'];
    $args = [$state];
    if ($scope !== null) {
      $where[] = 'id_empleado = ?';
      $args[] = $scope;
    }
    if ($state !== self::PENDING) {
      $where[] = 'creado >= ?';
      $args[] = date('Y-m-d H:i:s', time() - $days * 86400);
    }
    return $this->db->getResults('SELECT * FROM `' . $this->table() . '` WHERE ' . implode(' AND ', $where) . ' ORDER BY id ' . ($state === self::PENDING ? 'ASC' : 'DESC') . ' LIMIT 100', $args);
  }

  /** @return array<string,int> estado => cantidad (resueltas de los últimos $days días). */
  public function counts(?string $scope, int $days = 30): array
  {
    $this->install();
    $where = ['(estado = ? OR creado >= ?)'];
    $args = [self::PENDING, date('Y-m-d H:i:s', time() - $days * 86400)];
    if ($scope !== null) {
      $where[] = 'id_empleado = ?';
      $args[] = $scope;
    }
    $out = array_fill_keys(array_keys(self::STATES), 0);
    foreach ($this->db->getResults('SELECT estado, COUNT(*) AS total FROM `' . $this->table() . '` WHERE ' . implode(' AND ', $where) . ' GROUP BY estado', $args) as $row) {
      $out[(string) $row['estado']] = (int) $row['total'];
    }
    return $out;
  }
}
