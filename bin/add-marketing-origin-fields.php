<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Origen de Mercadeo de las tareas de captación (SCM\Commercial\Marketing\MarketingOrigin), campos sin pestaña del CCT
// "tickets": mercadeo_origen (Si/No), mercadeo_ficha (número del plan, 001 a 014), mercadeo_campana (campaña del Generador
// UTM) y mercadeo_gestor (id_empleado de quien lo consiguió en Mercadeo). Mientras no existan, el panel no deja marcarlo.
// Ver docs/origen-de-mercadeo.md y docs/cct-agregar-columnas.md.
//
// Uso: php bin/add-marketing-origin-fields.php            (solo muestra lo que haría)
//      php bin/add-marketing-origin-fields.php --aplicar  (crea los campos; respalda antes en storage/data/cct-backups/)

use SCM\Support\CctFieldInstaller;

$apply = in_array('--aplicar', $argv, true);

try {
  $installer = new CctFieldInstaller(\SCM\Core\App::db(), dirname(__DIR__) . '/storage/data/cct-backups');
  $tickets = $installer->run('tickets', [CctFieldInstaller::NO_TAB => [
    'mercadeo_origen' => ['Viene de Mercadeo (Si/No)', 'text'],
    'mercadeo_ficha' => ['Número del plan de Mercadeo', 'text'],
    'mercadeo_campana' => ['Campaña de Mercadeo', 'text'],
    'mercadeo_gestor' => ['Persona de Mercadeo (id_empleado)', 'text'],
  ]], $apply);
  echo implode("\n", $tickets['lines']), "\n";
  if (!$apply) {
    echo "\nSolo se mostró el plan. Para hacerlo: php bin/add-marketing-origin-fields.php --aplicar\n";
  }
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
