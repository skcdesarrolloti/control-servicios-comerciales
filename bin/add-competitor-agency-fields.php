<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Con qué inmobiliaria se hizo el negocio cuando se pierde con otra (SCM\Commercial\CompetitorAgencies), campo sin pestaña
// inmobiliaria_competencia en:
// - CCT "tickets": al cerrar, desistir o postergar la tarea con un motivo que lo dice («Vendió con otra inmobiliaria»…).
// - CCT "despublicaciones": al despublicar un inmueble como Arrendado o Vendido.
// - CCT "estudios_aseguradoras": al responder un estudio como desistido o desistir su negocio con un motivo así.
// Mientras no existan, el panel la pide igual y la deja en la nota interna de la tarea o en el historial del inmueble.
// Ver docs/cct-agregar-columnas.md.
//
// Uso: php bin/add-competitor-agency-fields.php            (solo muestra lo que haría)
//      php bin/add-competitor-agency-fields.php --aplicar  (crea los campos; respalda antes en storage/data/cct-backups/)

use SCM\Commercial\CompetitorAgencies;
use SCM\Support\CctFieldInstaller;

$apply = in_array('--aplicar', $argv, true);

try {
  $installer = new CctFieldInstaller(\SCM\Core\App::db(), dirname(__DIR__) . '/storage/data/cct-backups');
  foreach (['tickets' => 'Inmobiliaria con la que se hizo el negocio (motivo de cierre o postergación)', 'despublicaciones' => 'Inmobiliaria con la que se arrendó o vendió', 'estudios_aseguradoras' => 'Inmobiliaria con la que se hizo el negocio (estudio desistido)'] as $slug => $title) {
    $result = $installer->run($slug, [CctFieldInstaller::NO_TAB => [CompetitorAgencies::COLUMN => [$title, 'text']]], $apply);
    echo implode("\n", $result['lines']), "\n";
  }
  if (!$apply) {
    echo "\nSolo se mostró el plan. Para hacerlo: php bin/add-competitor-agency-fields.php --aplicar\n";
  }
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
