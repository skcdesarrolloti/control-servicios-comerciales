<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;

/**
 * Pone al día el nombre del consultor/a guardado en cada inmueble con el del funcionario de su id_funcionario
 * (wp_jet_cct_funcionarios), como lo deja «Transferir inmueble» (CommercialPropertyTransfer): el campo `funcionario` del
 * CCT y las metas del post `empleado`, `email-empleado` y `celular-empleado`. Los traslados hechos antes en WordPress
 * cambiaban el id pero dejaban el nombre anterior. No cambia de quién es ningún inmueble (el id) ni su fecha.
 * Lo usa bin/sync-property-staff-names.php: vista previa, aplicar con respaldo y revertir desde el respaldo.
 */
final class PropertyStaffNameSync
{
  /** Meta del post => columna de wp_jet_cct_funcionarios. */
  private const POST_META = ['empleado' => 'nombre', 'email-empleado' => 'correo', 'celular-empleado' => 'celular'];

  /** @var array<string,string> Inmuebles de funcionarios inactivos que plan() dejó quietos (código => id_funcionario): van con «Transferir». */
  public array $inactive = [];

  public function __construct(private Database $db) {}

  /**
   * Cambios pendientes: un registro por inmueble con lo que hay y lo que debe quedar.
   * @return list<array{id:int,codigo:string,id_funcionario:string,cct:array<string,array{0:string,1:string}>,meta:array<string,array{0:string,1:string}>}>
   */
  public function plan(): array
  {
    $staff = [];
    foreach ($this->db->getResults('SELECT TRIM(CAST(`id_empleado` AS CHAR)) AS id, TRIM(COALESCE(`nombre`, \'\')) AS nombre, TRIM(COALESCE(`correo`, \'\')) AS correo, TRIM(COALESCE(`celular`, \'\')) AS celular, TRIM(COALESCE(`activo`, \'\')) AS activo FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(COALESCE(`id_empleado`, \'\')) <> \'\'') as $row) {
      if ((string) $row['nombre'] !== '') $staff[(string) $row['id']] = $row;
    }
    $properties = $this->db->getResults('SELECT `_ID`, TRIM(CAST(`codigo` AS CHAR)) AS codigo, TRIM(COALESCE(`id_funcionario`, \'\')) AS id_funcionario, `funcionario` FROM `' . $this->db->table('jet_cct_inmuebles') . '` ORDER BY `_ID`');
    $codes = array_values(array_filter(array_map(static fn(array $row): string => (string) $row['codigo'], $properties), 'ctype_digit'));
    $metas = $this->metas($codes);
    $plan = [];
    $this->inactive = [];
    foreach ($properties as $property) {
      $employee = $staff[(string) $property['id_funcionario']] ?? null;
      if ($employee === null) continue;
      // De un funcionario retirado no se pone su nombre (saldría en la página web): se trasladan a alguien activo.
      if ((string) $employee['activo'] === 'No') {
        $this->inactive[(string) $property['codigo']] = (string) $property['id_funcionario'];
        continue;
      }
      $code = (string) $property['codigo'];
      $change = ['id' => (int) $property['_ID'], 'codigo' => $code, 'id_funcionario' => (string) $property['id_funcionario'], 'cct' => [], 'meta' => []];
      $current = (string) ($property['funcionario'] ?? '');
      if (trim($current) !== $employee['nombre']) $change['cct']['funcionario'] = [$current, (string) $employee['nombre']];
      if (ctype_digit($code) && isset($metas[(int) $code])) {
        foreach (self::POST_META as $key => $column) {
          $value = (string) $employee[$column];
          // Solo lo que el post ya tiene y el funcionario trae: no se inventan metas ni se borran datos.
          if ($value === '' || !array_key_exists($key, $metas[(int) $code])) continue;
          if (trim($metas[(int) $code][$key]) !== $value) $change['meta'][$key] = [$metas[(int) $code][$key], $value];
        }
      }
      if ($change['cct'] !== [] || $change['meta'] !== []) $plan[] = $change;
    }
    return $plan;
  }

  /**
   * Aplica el plan en una transacción después de escribir el respaldo (JSON con lo que había). Devuelve la ruta del
   * respaldo y cuántos inmuebles cambiaron.
   * @return array{respaldo:string,inmuebles:int}
   */
  public function apply(string $backupDir): array
  {
    $plan = $this->plan();
    if ($plan === []) return ['respaldo' => '', 'inmuebles' => 0];
    if (!is_dir($backupDir) && !mkdir($backupDir, 0750, true) && !is_dir($backupDir)) throw new \RuntimeException('No se pudo crear la carpeta del respaldo: ' . $backupDir);
    $file = rtrim($backupDir, '/\\') . '/inmuebles-nombre-funcionario-' . date('Y-m-d-His') . '.json';
    if (file_put_contents($file, json_encode(['creado' => date('c'), 'cambios' => $plan], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
      throw new \RuntimeException('No se pudo escribir el respaldo: ' . $file);
    }
    $this->write($plan, 1);
    return ['respaldo' => $file, 'inmuebles' => count($plan)];
  }

  /** Deja lo que había según un respaldo de apply(). Devuelve cuántos inmuebles volvieron. */
  public function revert(string $file): int
  {
    $json = json_decode((string) @file_get_contents($file), true);
    if (!is_array($json) || !is_array($json['cambios'] ?? null)) throw new \InvalidArgumentException('El respaldo no se pudo leer: ' . $file);
    $this->write($json['cambios'], 0);
    return count($json['cambios']);
  }

  /**
   * @param list<array<string,mixed>> $plan
   * @param int $side 1 = lo nuevo, 0 = lo que había
   */
  private function write(array $plan, int $side): void
  {
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      foreach ($plan as $change) {
        foreach ((array) $change['cct'] as $column => $values) {
          $this->db->update($this->db->table('jet_cct_inmuebles'), [(string) $column => (string) $values[$side]], ['_ID' => (int) $change['id']]);
        }
        foreach ((array) $change['meta'] as $key => $values) {
          $this->db->update($this->db->table('postmeta'), ['meta_value' => (string) $values[$side]], ['post_id' => (int) $change['codigo'], 'meta_key' => (string) $key]);
        }
      }
      $pdo->commit();
    } catch (\Throwable $error) {
      $pdo->rollBack();
      throw $error;
    }
  }

  /**
   * Metas del post de cada código (la primera de cada clave).
   * @param list<string> $codes
   * @return array<int,array<string,string>>
   */
  private function metas(array $codes): array
  {
    $out = [];
    foreach (array_chunk($codes, 500) as $chunk) {
      $sql = 'SELECT `post_id`, `meta_key`, `meta_value` FROM `' . $this->db->table('postmeta') . '` WHERE `meta_key` IN (' . implode(',', array_fill(0, count(self::POST_META), '?')) . ') AND `post_id` IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY `meta_id`';
      foreach ($this->db->getResults($sql, array_merge(array_keys(self::POST_META), array_map('intval', $chunk))) as $meta) {
        $out[(int) $meta['post_id']][(string) $meta['meta_key']] ??= (string) $meta['meta_value'];
      }
    }
    return $out;
  }
}
