<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Inmuebles publicados con el aviso puesto y sin fecha: la busca en el registro de avisos y en la ficha web (SignDates). Con la
// fecha, Avisos en fachada, el mapa y Reportes dicen si el aviso ya se venció. Solo llena lo que está vacío.
//
// Uso: php bin/completar-fechas-avisos.php            (solo muestra lo que haría)
//      php bin/completar-fechas-avisos.php --aplicar  (guarda las fechas)

use SCM\Commercial\Signs\SignDates;

try {
  $dates = new SignDates(\SCM\Core\App::db());
  $missing = $dates->missing();
  $found = array_filter($missing, static fn(array $row): bool => $row['fechas'] !== []);
  foreach ($found as $code => $row) echo '#' . str_pad((string) $code, 8) . date('d/m/Y', max($row['fechas'])) . '  ' . $row['origen'] . "\n";
  echo "\nAvisos puestos sin fecha: " . count($missing) . '. Con fecha encontrada: ' . count($found) . '. Sin ningún registro: ' . (count($missing) - count($found)) . ".\n";
  if (in_array('--aplicar', $argv, true)) echo 'Listo: ' . $dates->complete() . " inmuebles quedaron con su fecha.\n";
  else echo "Solo se mostró. Para guardarlas: php bin/completar-fechas-avisos.php --aplicar\n";
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
