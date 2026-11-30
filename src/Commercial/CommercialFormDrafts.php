<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;

/**
 * Autoguardado de formularios en la base (scm_form_drafts): lo que la persona lleva escrito en el ingreso del inmueble
 * o en el contrato de mandato se recupera en cualquier equipo hasta que lo guarde de verdad. Una fila por formulario,
 * registro (clave: tarea, código o mandato) y funcionario; cada uno solo lee y borra los suyos. Los archivos (fotos,
 * PDF) no van aquí. Los borradores de más de DAYS días se borran solos.
 */
final class CommercialFormDrafts
{
  public const FORMS = ['inmueble', 'mandato'];
  public const DAYS = 30;
  public const MAX_BYTES = 524288;

  private bool $ready = false;

  public function __construct(private Database $db) {}

  private function table(): string
  {
    return $this->db->table('scm_form_drafts');
  }

  private function install(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';
    $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $this->table() . "` (id {$key}, formulario VARCHAR(40) NOT NULL, clave VARCHAR(120) NOT NULL, id_empleado VARCHAR(40) NOT NULL, datos {$text} NOT NULL, updated_at VARCHAR(19) NOT NULL"
      . ($mysql ? ', UNIQUE KEY scm_form_drafts_owner (formulario, clave, id_empleado), KEY scm_form_drafts_updated (updated_at)) DEFAULT CHARSET=utf8mb4' : ', UNIQUE (formulario, clave, id_empleado))'));
    $this->ready = true;
  }

  /** @return array{0:string,1:string,2:string} */
  private static function checked(string $form, string $key, string $employee): array
  {
    if (!in_array($form, self::FORMS, true)) throw new \InvalidArgumentException('Formulario de borrador inválido.');
    if (preg_match('/^[A-Za-z0-9:_-]{1,120}$/D', $key) !== 1) throw new \InvalidArgumentException('Clave de borrador inválida.');
    $employee = trim($employee);
    if ($employee === '') throw new \RuntimeException('No se pudo identificar al funcionario para guardar el borrador.');
    return [$form, $key, $employee];
  }

  /** @return array{datos:array<string,mixed>,updated_at:string}|null */
  public function load(string $form, string $key, string $employee): ?array
  {
    [$form, $key, $employee] = self::checked($form, $key, $employee);
    $this->install();
    $row = $this->db->getRow('SELECT datos, updated_at FROM `' . $this->table() . '` WHERE formulario = ? AND clave = ? AND id_empleado = ? LIMIT 1', [$form, $key, $employee]);
    if (!$row || (string) $row['updated_at'] < date('Y-m-d H:i:s', time() - self::DAYS * 86400)) return null;
    $data = json_decode((string) $row['datos'], true);
    return is_array($data) ? ['datos' => $data, 'updated_at' => (string) $row['updated_at']] : null;
  }

  /** @param array<string,mixed> $data @return string Fecha y hora del guardado. */
  public function save(string $form, string $key, string $employee, array $data): string
  {
    [$form, $key, $employee] = self::checked($form, $key, $employee);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (strlen($json) > self::MAX_BYTES) throw new \InvalidArgumentException('El borrador es demasiado grande para guardarlo.');
    $this->install();
    $now = date('Y-m-d H:i:s');
    $where = ['formulario' => $form, 'clave' => $key, 'id_empleado' => $employee];
    $id = $this->db->getVar('SELECT id FROM `' . $this->table() . '` WHERE formulario = ? AND clave = ? AND id_empleado = ? LIMIT 1', [$form, $key, $employee]);
    if ($id !== null) $this->db->update($this->table(), ['datos' => $json, 'updated_at' => $now], ['id' => (int) $id]);
    else $this->db->insert($this->table(), $where + ['datos' => $json, 'updated_at' => $now]);
    // De vez en cuando se limpian los viejos (no hace falta en cada guardado).
    if (random_int(1, 50) === 1) $this->purge();
    return $now;
  }

  public function delete(string $form, string $key, string $employee): void
  {
    [$form, $key, $employee] = self::checked($form, $key, $employee);
    $this->install();
    $this->db->delete($this->table(), ['formulario' => $form, 'clave' => $key, 'id_empleado' => $employee]);
  }

  /** Borra los borradores de más de DAYS días. @return int Filas borradas. */
  public function purge(): int
  {
    $this->install();
    $statement = $this->db->pdo()->prepare('DELETE FROM `' . $this->table() . '` WHERE updated_at < ?');
    $statement->execute([date('Y-m-d H:i:s', time() - self::DAYS * 86400)]);
    return $statement->rowCount();
  }
}
