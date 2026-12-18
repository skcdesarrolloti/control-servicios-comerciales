<?php

declare(strict_types=1);

namespace SCM\Commercial\PriceReview;

use SCM\Core\Database;

/**
 * Revisiones de inmuebles con precio por m² atípico (scm_property_price_reviews, tabla propia del panel). Se crea una al
 * intentar publicar un inmueble cuyo valor por m² se sale del rango; `datos` guarda la foto de la revisión (precios, área,
 * estadística y muestras de cada modo) y `historial` lo que pasó (bloqueos, reunión, decisión), para la trazabilidad.
 */
final class PriceReviewRepository
{
  public const PENDING = 'pendiente';
  public const APPROVED = 'autorizada';
  public const RETURNED = 'devuelta';
  /** Se publicó después dentro del rango (corrigieron el precio o el área): ya no hace falta decidir. */
  public const FIXED = 'corregida';
  public const STATES = [self::PENDING => 'Pendientes', self::RETURNED => 'Enviados a actualizar', self::APPROVED => 'Autorizados', self::FIXED => 'Corregidos'];

  private bool $ready = false;

  public function __construct(private Database $db) {}

  private function table(): string
  {
    return $this->db->table('scm_property_price_reviews');
  }

  private function install(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';
    $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $this->table() . "` (id {$key}, codigo VARCHAR(20) NOT NULL, id_consultor VARCHAR(40) NOT NULL DEFAULT '', nombre_consultor VARCHAR(160) NOT NULL DEFAULT '',"
      . " id_publicador VARCHAR(40) NOT NULL DEFAULT '', nombre_publicador VARCHAR(160) NOT NULL DEFAULT '', tipo VARCHAR(60) NOT NULL DEFAULT '', barrio VARCHAR(160) NOT NULL DEFAULT '',"
      . " resumen VARCHAR(500) NOT NULL DEFAULT '', variacion DECIMAL(10,2) NOT NULL DEFAULT 0, huella VARCHAR(32) NOT NULL DEFAULT '', datos {$text} NOT NULL, historial {$text} NOT NULL,"
      . " estado VARCHAR(20) NOT NULL DEFAULT 'pendiente', intentos INT NOT NULL DEFAULT 1, reunion VARCHAR(19) NOT NULL DEFAULT '', reunion_nota TEXT, revisado_por VARCHAR(40) NOT NULL DEFAULT '',"
      . " nombre_revisor VARCHAR(160) NOT NULL DEFAULT '', respuesta TEXT, creado VARCHAR(19) NOT NULL, revisado VARCHAR(19) NOT NULL DEFAULT '', publicado VARCHAR(19) NOT NULL DEFAULT ''"
      . ($mysql ? ', KEY scm_price_review_state (estado), KEY scm_price_review_code (codigo), KEY scm_price_review_consultant (id_consultor), KEY scm_price_review_publisher (id_publicador)) DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
  }

  /** @param array<string,mixed> $data */
  public function insert(array $data): int
  {
    $this->install();
    $this->db->insert($this->table(), $data + ['creado' => date('Y-m-d H:i:s'), 'estado' => self::PENDING, 'historial' => '[]']);
    return (int) $this->db->lastInsertId();
  }

  /** @return array<string,mixed>|null */
  public function find(int $id): ?array
  {
    if ($id <= 0) return null;
    $this->install();
    return $this->db->getRow('SELECT * FROM `' . $this->table() . '` WHERE id = ? LIMIT 1', [$id]);
  }

  /** Estados de una revisión que sigue abierta: gerencia no ha decidido o la envió a actualizar. */
  public const OPEN = [self::PENDING, self::RETURNED];

  /**
   * La revisión más reciente de cada inmueble, solo si sigue abierta (pendiente o enviada a actualizar), para mostrarla
   * en su tarjeta.
   * @param list<string> $codes
   * @return array<string,array<string,mixed>> codigo => revisión
   */
  public function openLatest(array $codes): array
  {
    $codes = array_values(array_unique(array_filter(array_map(static fn($code): string => trim((string) $code), $codes), static fn(string $code): bool => $code !== '')));
    if ($codes === []) return [];
    $this->install();
    $in = implode(',', array_fill(0, count($codes), '?'));
    $rows = $this->db->getResults('SELECT * FROM `' . $this->table() . '` WHERE id IN (SELECT MAX(id) FROM `' . $this->table() . "` WHERE codigo IN ({$in}) GROUP BY codigo)", $codes);
    $out = [];
    foreach ($rows as $row) {
      if (in_array((string) $row['estado'], self::OPEN, true)) $out[(string) $row['codigo']] = $row;
    }
    return $out;
  }

  /**
   * Condición SQL: la última revisión del inmueble (columna $codeColumn) sigue abierta. Para la píldora «Precio atípico»
   * de Mis inmuebles y Todos los inmuebles.
   */
  public function openSql(string $codeColumn): string
  {
    $this->install();
    $table = $this->table();
    return "EXISTS (SELECT 1 FROM `{$table}` pr WHERE pr.codigo = TRIM(CAST({$codeColumn} AS CHAR)) AND pr.estado IN ('" . self::PENDING . "', '" . self::RETURNED . "')"
      . " AND pr.id = (SELECT MAX(pr2.id) FROM `{$table}` pr2 WHERE pr2.codigo = pr.codigo))";
  }

  /** @return array<string,mixed>|null La revisión más reciente del inmueble. */
  public function latest(string $code): ?array
  {
    $this->install();
    return $this->db->getRow('SELECT * FROM `' . $this->table() . '` WHERE codigo = ? ORDER BY id DESC LIMIT 1', [$code]);
  }

  /** @param array<string,mixed> $data */
  public function update(int $id, array $data): void
  {
    $this->install();
    $this->db->update($this->table(), $data, ['id' => $id]);
  }

  /**
   * Pasa de pendiente al estado dado solo si sigue pendiente: si dos personas deciden a la vez, gana la primera.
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
    array_push($args, $id, self::PENDING);
    $statement = $this->db->pdo()->prepare('UPDATE `' . $this->table() . '` SET ' . implode(', ', $sets) . ' WHERE id = ? AND estado = ?');
    $statement->execute($args);
    return $statement->rowCount() > 0;
  }

  /** @param list<string> $states @return list<array<string,mixed>> Revisiones del inmueble en esos estados. */
  public function forCode(string $code, array $states): array
  {
    if ($states === []) return [];
    $this->install();
    return $this->db->getResults('SELECT * FROM `' . $this->table() . '` WHERE codigo = ? AND estado IN (' . implode(',', array_fill(0, count($states), '?')) . ') ORDER BY id DESC', array_merge([$code], $states));
  }

  /**
   * Listado: $person null = de todo el equipo; id_empleado = las de sus inmuebles o las que intentó publicar.
   * Las resueltas, de los últimos $days días.
   * @return list<array<string,mixed>>
   */
  public function search(string $state, ?string $person, string $search = '', int $days = 90): array
  {
    $this->install();
    [$where, $args] = $this->scope($person);
    $where[] = 'estado = ?';
    $args[] = $state;
    if ($state !== self::PENDING) {
      $where[] = 'creado >= ?';
      $args[] = date('Y-m-d H:i:s', time() - $days * 86400);
    }
    if ($search !== '') {
      $where[] = '(codigo LIKE ? OR barrio LIKE ? OR nombre_consultor LIKE ? OR nombre_publicador LIKE ?)';
      array_push($args, ...array_fill(0, 4, '%' . $search . '%'));
    }
    return $this->db->getResults('SELECT * FROM `' . $this->table() . '` WHERE ' . implode(' AND ', $where) . ' ORDER BY id ' . ($state === self::PENDING ? 'ASC' : 'DESC') . ' LIMIT 100', $args);
  }

  /** @return array<string,int> estado => cantidad (resueltas de los últimos $days días). */
  public function counts(?string $person, int $days = 90): array
  {
    $this->install();
    [$where, $args] = $this->scope($person);
    $where[] = '(estado = ? OR creado >= ?)';
    array_push($args, self::PENDING, date('Y-m-d H:i:s', time() - $days * 86400));
    $out = array_fill_keys(array_keys(self::STATES), 0);
    foreach ($this->db->getResults('SELECT estado, COUNT(*) AS n FROM `' . $this->table() . '` WHERE ' . implode(' AND ', $where) . ' GROUP BY estado', $args) as $row) {
      if (isset($out[(string) $row['estado']])) $out[(string) $row['estado']] = (int) $row['n'];
    }
    return $out;
  }

  /** @return array{0:list<string>,1:list<mixed>} */
  private function scope(?string $person): array
  {
    if ($person === null) return [['1 = 1'], []];
    // Si no se sabe quién es, nada.
    if (trim($person) === '') return [['1 = 0'], []];
    return [['(id_consultor = ? OR id_publicador = ?)'], [$person, $person]];
  }
}
