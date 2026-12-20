<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Motivos de cierre de precaptación (Configuración › Actividades comerciales › Motivos): el formulario «Editar resultado» ya
// no tiene la lista aparte «Razones»; el motivo de cierre es el que queda como razón y el que leen los informes. Este script
// agrega a la lista ya guardada los motivos de CommercialTaskReasons::DEFAULTS['precaptacion'] que le falten (los de la
// antigua lista «Razones», con su texto de siempre), antes de «Otro». No quita ni cambia los que ya están.
//
// Uso: php bin/add-precaptacion-reasons.php            (solo muestra lo que haría)
//      php bin/add-precaptacion-reasons.php --aplicar  (los agrega)

use SCM\Commercial\CommercialTaskReasons;

$apply = in_array('--aplicar', $argv, true);

try {
  $settings = \SCM\Core\App::settings();
  $lists = CommercialTaskReasons::read($settings);
  [$lists['precaptacion'], $added] = CommercialTaskReasons::withMissing($lists['precaptacion'], CommercialTaskReasons::DEFAULTS['precaptacion']);
  if ($added === []) {
    echo "La lista de motivos de precaptación ya tiene todos los motivos.\n";
    exit(0);
  }
  echo "Motivos que faltan:\n  - " . implode("\n  - ", $added) . "\n";
  if (!$apply) {
    echo "\nSolo se mostró el plan. Para agregarlos: php bin/add-precaptacion-reasons.php --aplicar\n";
    exit(0);
  }
  CommercialTaskReasons::save($settings, $lists, 0);
  echo "\nListo: se agregaron " . count($added) . " motivos.\n";
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
