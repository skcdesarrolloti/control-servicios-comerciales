<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Nombre del consultor/a de cada inmueble al día con su id_funcionario (SCM\Commercial\PropertyStaffNameSync): el campo
// `funcionario` del CCT de inmuebles y las metas del post empleado, email-empleado y celular-empleado, como los deja
// «Transferir inmueble». No cambia de quién es ningún inmueble.
//
// Uso: php bin/sync-property-staff-names.php                     (solo muestra lo que haría)
//      php bin/sync-property-staff-names.php --aplicar           (lo hace; antes escribe el respaldo en docs/respaldos/)
//      php bin/sync-property-staff-names.php --revertir=ARCHIVO  (deja lo que había según ese respaldo)

use SCM\Commercial\PropertyStaffNameSync;

$sync = new PropertyStaffNameSync(\SCM\Core\App::db());
$revert = '';
foreach ($argv as $argument) {
  if (str_starts_with($argument, '--revertir=')) $revert = substr($argument, 11);
}

try {
  if ($revert !== '') {
    echo 'Revertidos ', $sync->revert($revert), " inmuebles.\n";
    exit(0);
  }
  if (in_array('--aplicar', $argv, true)) {
    $result = $sync->apply(dirname(__DIR__) . '/docs/respaldos');
    echo $result['inmuebles'] === 0 ? "No había nada por corregir.\n" : 'Corregidos ' . $result['inmuebles'] . " inmuebles. Respaldo: {$result['respaldo']}\n";
    exit(0);
  }
  $plan = $sync->plan();
  $fields = [];
  foreach ($plan as $change) {
    foreach (array_merge(array_keys($change['cct']), array_keys($change['meta'])) as $field) $fields[$field] = ($fields[$field] ?? 0) + 1;
  }
  echo count($plan), " inmuebles por corregir.\n";
  foreach ($fields as $field => $count) echo "  {$field}: {$count}\n";
  foreach (array_slice($plan, 0, 15) as $change) {
    $name = $change['cct']['funcionario'] ?? $change['meta']['empleado'] ?? null;
    echo "  #{$change['codigo']} (id {$change['id_funcionario']})", $name ? ": «{$name[0]}» → «{$name[1]}»" : '', "\n";
  }
  if ($sync->inactive !== []) echo "\n", count($sync->inactive), " inmuebles de funcionarios inactivos no se tocan: trasládalos a alguien activo con «Transferir inmueble».\n";
  echo "\nSolo se mostró el plan. Para hacerlo: php bin/sync-property-staff-names.php --aplicar\n";
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
