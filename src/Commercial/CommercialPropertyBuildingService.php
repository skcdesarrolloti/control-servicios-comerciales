<?php

declare(strict_types=1);

namespace SCM\Commercial;

use PDO;
use SCM\Core\Auth;
use SCM\Core\Database;

/**
 * Copropiedad del inmueble en Ingresar inmueble (cuando pertenece a propiedad horizontal): se busca por nombre o NIT,
 * como en el mandato y la hoja de cierre, o se registra con los datos básicos de la hoja de cierre (nombre, NIT,
 * administrador, correo y celular; la cuenta bancaria es opcional) en `wp_jet_cct_copropiedades`. Nunca se duplica:
 * el mismo NIT o el mismo nombre devuelven la copropiedad existente.
 */
final class CommercialPropertyBuildingService
{
  /** @var array<string,list<string>> */
  private array $columns = [];

  public function __construct(private Database $db, private CommercialPropertyEntryService $entry) {}

  /** @return list<array{id:string,nombre:string,nit:string,administrador:string,contacto:string,correo:string,label:string}> */
  public function search(int $taskId, string $query): array
  {
    $this->entry->task($taskId);
    $query = trim(mb_substr($query, 0, 80));
    if (mb_strlen($query, 'UTF-8') < 3) return [];
    $like = '%' . $query . '%';
    $sql = 'SELECT * FROM `' . $this->db->table('jet_cct_copropiedades') . '` WHERE copropiedad LIKE ? OR nit LIKE ?';
    $params = [$like, $like];
    $digits = (string) preg_replace('/\D/', '', $query);
    if (strlen($digits) >= 4) { $sql .= ' OR REPLACE(REPLACE(REPLACE(nit, \'.\', \'\'), \'-\', \'\'), \' \', \'\') LIKE ?'; $params[] = '%' . $digits . '%'; }
    return array_map([self::class, 'summary'], $this->db->getResults($sql . ' ORDER BY copropiedad ASC LIMIT 15', $params));
  }

  /** @return array{id:string,nombre:string,nit:string,administrador:string,contacto:string,correo:string,label:string}|null */
  public function find(int $id): ?array
  {
    if ($id <= 0) return null;
    $row = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_copropiedades') . '` WHERE `_ID` = ? LIMIT 1', [$id]);
    return $row ? self::summary($row) : null;
  }

  /**
   * @param array<string,mixed> $input
   * @return array{building:array{id:string,nombre:string,nit:string,administrador:string,contacto:string,correo:string,label:string},created:bool,message:string}
   */
  public function register(int $taskId, array $input): array
  {
    $this->entry->task($taskId);
    $v = static fn(string $key): string => trim(strip_tags((string) (is_scalar($input[$key] ?? null) ? $input[$key] : '')));
    $data = [
      'copropiedad'=>(string) preg_replace('/\s+/u', ' ', $v('copropiedad')), 'nit'=>(string) preg_replace('/[\s.,]+/', '', $v('nit')),
      'administrador'=>$v('administrador'), 'correo'=>mb_strtolower($v('correo')), 'contacto'=>(string) preg_replace('/\D/', '', $v('contacto')),
      'tipo_cuenta'=>$v('tipo_cuenta'), 'numero_cuenta'=>(string) preg_replace('/\D/', '', $v('numero_cuenta')), 'banco'=>$v('banco'),
      'direccion'=>$v('direccion'), 'barrio'=>$v('barrio'),
    ];
    // Desde el inmueble solo se piden el nombre y el NIT; lo demás es opcional y se completa en Copropiedades.
    $labels = ['copropiedad'=>'el nombre de la copropiedad', 'nit'=>'el NIT'];
    foreach ($labels as $key => $label) if ($data[$key] === '') throw new \InvalidArgumentException('Escribe ' . $label . ' de la copropiedad.');
    foreach ($data as $key => $value) if (mb_strlen($value) > 255) throw new \InvalidArgumentException('Revisa los datos de la copropiedad: hay un campo demasiado largo.');
    if (mb_strlen($data['copropiedad']) < 3) throw new \InvalidArgumentException('Escribe el nombre de la copropiedad.');
    if (strlen((string) preg_replace('/\D/', '', $data['nit'])) < 6) throw new \InvalidArgumentException('Revisa el NIT de la copropiedad.');
    if ($data['correo'] !== '' && !filter_var($data['correo'], FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Escribe un correo válido de la copropiedad.');
    if ($data['contacto'] !== '' && (strlen($data['contacto']) < 7 || strlen($data['contacto']) > 15)) throw new \InvalidArgumentException('Escribe un celular válido de la copropiedad.');
    if ($data['tipo_cuenta'] !== '' && !in_array($data['tipo_cuenta'], ['Ahorros', 'Corriente'], true)) throw new \InvalidArgumentException('Elige el tipo de cuenta de la copropiedad.');

    $existing = $this->duplicate($data['nit'], $data['copropiedad']);
    if ($existing !== null) return ['building'=>$existing, 'created'=>false, 'message'=>'La copropiedad ' . $existing['nombre'] . ' ya estaba registrada: quedó seleccionada.'];

    $employee = $this->db->getRow('SELECT id_empleado FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE `_ID` = ?', [Auth::userId()]);
    if (!$employee || trim((string) $employee['id_empleado']) === '') throw new \RuntimeException('No se pudo identificar al funcionario.');
    $now = date('Y-m-d H:i:s');
    $row = ['cct_status'=>'publish', 'cct_author_id'=>(string) $employee['id_empleado'], 'cct_created'=>$now, 'cct_modified'=>$now, 'indicativo'=>'57'] + array_filter($data, static fn(string $value): bool => $value !== '');
    $this->db->insert($this->db->table('jet_cct_copropiedades'), array_intersect_key($row, array_flip($this->columns('jet_cct_copropiedades'))));
    $building = $this->find((int) $this->db->lastInsertId());
    if ($building === null) throw new \RuntimeException('No se pudo registrar la copropiedad.');
    return ['building'=>$building, 'created'=>true, 'message'=>'Copropiedad ' . $building['nombre'] . ' registrada y seleccionada.'];
  }

  /** Misma copropiedad: el mismo NIT (sin puntos ni dígito de verificación) o el mismo nombre (sin tildes ni mayúsculas). */
  private function duplicate(string $nit, string $name): ?array
  {
    $wanted = CommercialPropertyOwnerService::normalizeDocument($nit);
    $digits = (string) preg_replace('/\D/', '', $wanted);
    $table = $this->db->table('jet_cct_copropiedades');
    if (strlen($digits) >= 6) {
      foreach ($this->db->getResults('SELECT * FROM `' . $table . '` WHERE REPLACE(REPLACE(REPLACE(nit, \'.\', \'\'), \'-\', \'\'), \' \', \'\') LIKE ? ORDER BY `_ID`', ['%' . substr($digits, 0, 9) . '%']) as $row) {
        if (substr((string) preg_replace('/\D/', '', CommercialPropertyOwnerService::normalizeDocument((string) $row['nit'])), 0, 9) === substr($digits, 0, 9)) return self::summary($row);
      }
    }
    $key = CommercialPropertyNeighborhoodService::normalize($name);
    foreach ($this->db->getResults('SELECT * FROM `' . $table . '` WHERE copropiedad LIKE ? ORDER BY `_ID`', ['%' . mb_substr(trim($name), 0, 40) . '%']) as $row) {
      if (CommercialPropertyNeighborhoodService::normalize((string) $row['copropiedad']) === $key) return self::summary($row);
    }
    return null;
  }

  /** @param array<string,mixed> $row @return array{id:string,nombre:string,nit:string,administrador:string,contacto:string,correo:string,label:string} */
  private static function summary(array $row): array
  {
    $s = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
    return ['id'=>$s('_ID'), 'nombre'=>$s('copropiedad'), 'nit'=>$s('nit'), 'administrador'=>$s('administrador'), 'contacto'=>$s('contacto'), 'correo'=>$s('correo'),
      'label'=>$s('copropiedad') . ($s('nit') !== '' ? ' · NIT ' . $s('nit') : '')];
  }

  /** @return list<string> */
  private function columns(string $name): array
  {
    if (!isset($this->columns[$name])) {
      $table = $this->db->table($name);
      $this->columns[$name] = array_map('strval', $this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? array_column($this->db->getResults('PRAGMA table_info(`' . $table . '`)'), 'name')
        : $this->db->getCol('SHOW COLUMNS FROM `' . $table . '`'));
    }
    return $this->columns[$name];
  }
}
