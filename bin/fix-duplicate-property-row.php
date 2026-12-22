<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Inmuebles con más de una ficha en jet_cct_inmuebles para el mismo código (107370 tenía dos públicas en diciembre de
// 2026: por eso el panel contaba 949 públicos y Reportes 948). La ficha buena es la que reconoce el inmueble en la web
// (metadato id_inmueble_data del post); las demás son copias que ya nadie actualiza.
//
// Uso: php bin/fix-duplicate-property-row.php                           (lista los códigos repetidos y en qué se diferencian)
//      php bin/fix-duplicate-property-row.php --codigo=107370           (muestra lo que haría con ese código)
//      php bin/fix-duplicate-property-row.php --codigo=107370 --aplicar (lo hace)
//
// Con --aplicar respalda las fichas completas en storage/data/cct-backups/, pasa a la ficha buena las tareas que apuntaban
// a la copia y borra la copia. No toca nada si el metadato falta o no es una de las fichas: eso se revisa a mano.

$apply = in_array('--aplicar', $argv, true);
$code = '';
foreach ($argv as $argument) if (preg_match('/^--codigo=(\d{1,12})$/', (string) $argument, $match)) $code = $match[1];
$db = \SCM\Core\App::db();
$table = $db->table('jet_cct_inmuebles');
$tickets = $db->table('jet_cct_tickets');
$private = '/propiet|arrendat|document|correo|celular|telefono|direccion|ubicacion|latitud|longitud|matricula|catastral/i';

try {
  if ($apply && $code === '') throw new InvalidArgumentException('Con --aplicar indica un solo código: --codigo=107370');
  $codes = $code !== '' ? [$code] : array_map('strval', $db->getCol("SELECT TRIM(CAST(`codigo` AS CHAR)) FROM `{$table}` WHERE TRIM(COALESCE(CAST(`codigo` AS CHAR), '')) NOT IN ('', '0') GROUP BY TRIM(CAST(`codigo` AS CHAR)) HAVING COUNT(*) > 1 ORDER BY 1"));
  echo 'Códigos con varias fichas: ' . ($code !== '' ? 'solo se revisa ' . $code : (string) count($codes)) . "\n";
  foreach ($codes as $current) {
    $rows = $db->getResults("SELECT * FROM `{$table}` WHERE TRIM(CAST(`codigo` AS CHAR)) = ? ORDER BY `_ID`", [$current]);
    if (count($rows) < 2) { echo "\nInmueble {$current}: tiene una sola ficha, no hay nada que corregir.\n"; continue; }
    $good = (int) $db->getVar('SELECT meta_value FROM `' . $db->table('postmeta') . "` WHERE post_id = ? AND meta_key = 'id_inmueble_data' ORDER BY meta_id DESC LIMIT 1", [(int) $current]);
    $ids = array_map(static fn(array $row): int => (int) $row['_ID'], $rows);
    echo "\nInmueble {$current}: fichas " . implode(', ', $ids) . "\n";
    foreach ($rows as $row) echo "  ficha {$row['_ID']}: {$row['estado']}, creada {$row['cct_created']}, última edición {$row['cct_modified']}" . ((int) $row['_ID'] === $good ? '   <- la que usa la web' : '') . "\n";
    if (!in_array($good, $ids, true)) { echo "  El metadato id_inmueble_data no es ninguna de estas fichas: revísalo a mano. No se toca.\n"; continue; }
    $keep = array_values(array_filter($rows, static fn(array $row): bool => (int) $row['_ID'] === $good))[0];
    $extra = array_values(array_filter($rows, static fn(array $row): bool => (int) $row['_ID'] !== $good));
    foreach ($extra as $row) {
      // Lo que la copia tiene y la buena no: se muestra para copiarlo a mano antes de borrar, si hace falta.
      $only = [];
      foreach ($row as $column => $value) if (trim((string) $value) !== '' && trim((string) ($keep[$column] ?? '')) === '') $only[] = $column . (preg_match($private, $column) ? '' : ' = ' . mb_substr((string) $value, 0, 60));
      echo "  Solo está en la ficha {$row['_ID']}: " . ($only === [] ? 'nada' : implode('; ', $only)) . "\n";
      $linked = (int) $db->getVar("SELECT COUNT(*) FROM `{$tickets}` WHERE TRIM(COALESCE(CAST(`id_inmueble_data` AS CHAR), '')) = ?", [(string) $row['_ID']]);
      echo "  Tareas que apuntan a la ficha {$row['_ID']}: {$linked}\n";
    }
    if (!$apply) continue;

    $dir = dirname(__DIR__) . '/storage/data/cct-backups';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException("No se pudo crear {$dir}.");
    $backup = $dir . '/inmueble-' . $current . '-fichas-' . gmdate('Ymd-His') . '.json';
    if (file_put_contents($backup, json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false) throw new RuntimeException("No se pudo escribir el respaldo {$backup}.");
    echo "  Respaldo: {$backup}\n";
    $pdo = $db->pdo();
    $pdo->beginTransaction();
    try {
      foreach ($extra as $row) {
        $db->update($tickets, ['id_inmueble_data' => (string) $good], ['id_inmueble_data' => (string) $row['_ID']]);
        $db->delete($table, ['_ID' => (int) $row['_ID']]);
        echo "  Ficha {$row['_ID']} borrada; queda la {$good}.\n";
      }
      $pdo->commit();
    } catch (Throwable $error) {
      $pdo->rollBack();
      throw $error;
    }
  }
  if (!$apply) echo "\nSolo se mostró el plan. Para corregir uno: php bin/fix-duplicate-property-row.php --codigo=CÓDIGO --aplicar\n";
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
