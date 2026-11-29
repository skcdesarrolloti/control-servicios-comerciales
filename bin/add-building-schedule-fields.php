<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Horarios de la copropiedad en el CCT "copropiedades": mudanza (franjas 1 y 2 y sábado), zonas sociales, gimnasio,
// piscina y canchas, como texto HH:MM. Ingresar inmueble los trae al elegir la copropiedad y los guarda al registrar el
// inmueble (CommercialPropertyEntryService::BUILDING_SCHEDULES). Mientras no existan, los horarios salen del último
// inmueble de la copropiedad o de los habituales. Ver docs/cct-agregar-columnas.md.
//
// Uso: php bin/add-building-schedule-fields.php                       (solo muestra lo que haría, campos sin pestaña)
//      php bin/add-building-schedule-fields.php "Nombre de pestaña"    (en esa pestaña del CCT)
//      ... --aplicar                                                   (crea los campos; respalda antes en storage/data/cct-backups/)

use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Support\CctFieldInstaller;

$apply = in_array('--aplicar', $argv, true);
$tab = array_values(array_filter(array_slice($argv, 1), static fn(string $arg): bool => $arg !== '--aplicar'))[0] ?? CctFieldInstaller::NO_TAB;

$titles = [
  'horario_mudanza_inicio_1' => 'Mudanza: inicio franja 1', 'horario_mudanza_final_1' => 'Mudanza: final franja 1',
  'horario_mudanza_inicio_2' => 'Mudanza: inicio franja 2', 'horario_mudanza_final_2' => 'Mudanza: final franja 2',
  'horario_mudanza_inicio_sabado' => 'Mudanza: inicio sábado', 'horario_mudanza_final_sabado' => 'Mudanza: final sábado',
  'horario_zonas_inicio' => 'Zonas sociales: inicio', 'horario_zonas_final' => 'Zonas sociales: final',
  'horario_gym_inicio' => 'Gimnasio: inicio', 'horario_gym_final' => 'Gimnasio: final',
  'horario_piscina_inicio' => 'Piscina: inicio', 'horario_piscina_final' => 'Piscina: final',
  'horario_canchas_inicio' => 'Canchas: inicio', 'horario_canchas_final' => 'Canchas: final',
];
$fields = [];
foreach (CommercialPropertyEntryService::BUILDING_SCHEDULES as $column) $fields[$column] = [$titles[$column] ?? $column, 'text'];

try {
  $result = (new CctFieldInstaller(\SCM\Core\App::db(), dirname(__DIR__) . '/storage/data/cct-backups'))->run('copropiedades', [$tab => $fields], $apply);
  echo implode("\n", $result['lines']), "\n";
  if (!$apply) {
    echo "\nSolo se mostró el plan. Para hacerlo: php bin/add-building-schedule-fields.php" . ($tab !== '' ? ' "' . $tab . '"' : '') . " --aplicar\n";
  }
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
