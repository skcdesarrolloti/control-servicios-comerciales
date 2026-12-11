<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Tarea de los inmuebles ingresados antes: el ingreso viejo la guardaba solo en el metadato del post del inmueble
// (wp_postmeta, post_id = código, meta_key "id-ticket"); hoy también va en la columna id_ticket de jet_cct_inmuebles.
// Este script copia el metadato a la columna en los inmuebles que la tienen vacía (o en 0), solo si la tarea existe.
// Nunca cambia un id_ticket ya lleno: si el metadato dice otra tarea, lo lista como diferencia para revisarlo a mano.
//
// Uso: php bin/backfill-property-task-link.php            (solo muestra lo que haría)
//      php bin/backfill-property-task-link.php --aplicar  (lo hace; respalda antes en storage/data/cct-backups/)

$apply = in_array('--aplicar', $argv, true);
$db = \SCM\Core\App::db();
$properties = $db->table('jet_cct_inmuebles');
$meta = $db->table('postmeta');
$tickets = $db->table('jet_cct_tickets');

try {
  // El último metadato de cada inmueble (si quedó repetido, el más reciente).
  $rows = $db->getResults(
    "SELECT i.`_ID` AS id, i.`codigo` AS code, TRIM(COALESCE(CAST(i.`id_ticket` AS CHAR), '')) AS current, TRIM(pm.`meta_value`) AS task
       FROM `{$properties}` i
       JOIN `{$meta}` pm ON pm.`post_id` = i.`codigo` AND pm.`meta_key` = 'id-ticket'
      WHERE pm.`meta_id` = (SELECT MAX(m2.`meta_id`) FROM `{$meta}` m2 WHERE m2.`post_id` = i.`codigo` AND m2.`meta_key` = 'id-ticket')
        AND TRIM(COALESCE(pm.`meta_value`, '')) NOT IN ('', '0')
      ORDER BY i.`codigo`"
  );

  $fill = []; $missing = []; $invalid = []; $different = []; $same = 0;
  $existing = array_flip(array_map('strval', $db->getCol("SELECT `_ID` FROM `{$tickets}`")));
  foreach ($rows as $row) {
    $task = (string) $row['task'];
    $current = (string) $row['current'];
    if (!ctype_digit($task)) { $invalid[] = $row; continue; }
    if ($current !== '' && $current !== '0') {
      if ((int) $current === (int) $task) $same++; else $different[] = $row;
      continue;
    }
    if (!isset($existing[(string) (int) $task])) { $missing[] = $row; continue; }
    $fill[] = $row;
  }

  echo 'Inmuebles con tarea en el metadato "id-ticket": ' . count($rows) . "\n";
  echo '  ya tenían la misma tarea en id_ticket: ' . $same . "\n";
  echo '  por llenar: ' . count($fill) . "\n";
  echo '  con otra tarea ya en id_ticket (no se tocan): ' . count($different) . "\n";
  echo '  la tarea del metadato no existe (no se tocan): ' . count($missing) . "\n";
  echo '  el metadato no es un número de tarea (no se tocan): ' . count($invalid) . "\n";
  foreach (['Con otra tarea en id_ticket' => $different, 'Tarea inexistente' => $missing, 'Metadato no numérico' => $invalid] as $title => $list) {
    if ($list === []) continue;
    echo "\n{$title}:\n";
    foreach ($list as $row) echo "  inmueble {$row['code']}: id_ticket=" . ($row['current'] === '' ? '(vacío)' : $row['current']) . ", metadato={$row['task']}\n";
  }

  if (!$apply) {
    if ($fill !== []) {
      echo "\nPrimeros por llenar:\n";
      foreach (array_slice($fill, 0, 20) as $row) echo "  inmueble {$row['code']} → tarea #{$row['task']}\n";
    }
    echo "\nSolo se mostró el plan. Para hacerlo: php bin/backfill-property-task-link.php --aplicar\n";
    exit(0);
  }
  if ($fill === []) { echo "\nNo hay nada por llenar.\n"; exit(0); }

  $dir = dirname(__DIR__) . '/storage/data/cct-backups';
  if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException("No se pudo crear {$dir}.");
  $backup = $dir . '/inmuebles-id_ticket-' . gmdate('Ymd-His') . '.json';
  $saved = array_map(static fn(array $row): array => ['_ID' => (int) $row['id'], 'codigo' => (string) $row['code'], 'id_ticket_antes' => (string) $row['current'], 'id_ticket_nuevo' => (int) $row['task']], $fill);
  if (file_put_contents($backup, json_encode($saved, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) throw new RuntimeException("No se pudo escribir el respaldo {$backup}.");
  echo "\nRespaldo: {$backup}\n";

  $pdo = $db->pdo();
  $pdo->beginTransaction();
  try {
    $done = 0;
    foreach ($fill as $row) {
      $done += $db->update($properties, ['id_ticket' => (int) $row['task']], ['_ID' => (int) $row['id']]);
    }
    $pdo->commit();
  } catch (Throwable $error) {
    $pdo->rollBack();
    throw $error;
  }
  echo "Inmuebles vinculados a su tarea: {$done}\n";
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
