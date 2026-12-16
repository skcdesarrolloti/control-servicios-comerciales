<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Barrios oficiales de MIDAS (los del Mapa de cobertura) que faltan en el catálogo de barrios (Configuración › Ubicaciones):
// SCM\Commercial\Locations\MidasNeighborhoodImport. Cartagena, coordenadas dentro del barrio, ruta y código postal del
// vecino del catálogo a menos de 1 km y el código de Ciencuadras de Cartagena; Fincaraíz se homologa en portales-sucasa.
//
// Uso: php bin/add-midas-barrios.php                         (solo muestra lo que haría)
//      php bin/add-midas-barrios.php --aplicar [--empleado=ID] (los crea; antes escribe el respaldo en docs/respaldos/)
//      php bin/add-midas-barrios.php --revertir=ARCHIVO        (quita los que creó según ese respaldo)

use SCM\Commercial\Locations\MidasNeighborhoodImport;

$import = new MidasNeighborhoodImport(\SCM\Core\App::db());
$revert = '';
$employee = '1';
foreach ($argv as $argument) {
  if (str_starts_with($argument, '--revertir=')) $revert = substr($argument, 11);
  if (str_starts_with($argument, '--empleado=')) $employee = substr($argument, 11);
}

try {
  if ($revert !== '') {
    echo 'Quitados ', $import->revert($revert), " barrios.\n";
    exit(0);
  }
  if (in_array('--aplicar', $argv, true)) {
    $result = $import->apply(dirname(__DIR__) . '/docs/respaldos', $employee);
    echo $result['creados'] === 0 ? "No falta ningún barrio.\n" : 'Creados ' . $result['creados'] . " barrios. Respaldo: {$result['respaldo']}\n";
    exit(0);
  }
  $plan = $import->plan();
  echo count($plan), " barrios por agregar.\n";
  foreach ($plan as $item) {
    printf("  %-45s %-40s ruta %-3s postal %-7s %s, %s  (vecino %s a %.1f km)\n", $item['barrio'], $item['localidad'] . ' · ' . $item['tipo'], $item['ruta_asignada'] ?: '—', $item['codigo_postal'] ?: '—', $item['latitud'], $item['longitud'], $item['vecino'], $item['km']);
  }
} catch (\Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
