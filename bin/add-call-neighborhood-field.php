<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Barrio de la llamada en el CCT "cct_llamadas" (campo sin pestaña): el que se escoge al registrarla, o el del inmueble si
// pregunta por un código. Sin esta columna el barrio solo llegaba a la tarea si se creaba enseguida; con "Crear más tarde"
// se perdía. Mientras no exista, el panel sigue funcionando igual (CommercialCallsRepository solo escribe columnas que existen).
// Ver docs/cct-agregar-columnas.md.
//
// Uso: php bin/add-call-neighborhood-field.php            (solo muestra lo que haría)
//      php bin/add-call-neighborhood-field.php --aplicar  (crea el campo; respalda antes en storage/data/cct-backups/)

use SCM\Support\CctFieldInstaller;

$apply = in_array('--aplicar', $argv, true);

try {
  $result = (new CctFieldInstaller(\SCM\Core\App::db(), dirname(__DIR__) . '/storage/data/cct-backups'))->run('cct_llamadas', [CctFieldInstaller::NO_TAB => [
    'barrio' => ['Barrio', 'text'],
  ]], $apply);
  echo implode("\n", $result['lines']), "\n";
  if (!$apply) {
    echo "\nSolo se mostró el plan. Para hacerlo: php bin/add-call-neighborhood-field.php --aplicar\n";
  }
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
