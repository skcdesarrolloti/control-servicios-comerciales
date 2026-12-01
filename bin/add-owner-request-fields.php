<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Solicitudes del propietario en el CCT "solicitudes_actualizacion" (campos sin pestaña): el tipo (actualizacion,
// precio, publicar, retirar), el precio que pide, la respuesta al cerrarla y quién la atendió. Las crea el menú del
// propietario (actores/propietario) y las atiende el panel (CommercialOwnerRequests). Mientras no existan, toda
// solicitud cuenta como actualización. Ver docs/cct-agregar-columnas.md.
//
// Uso: php bin/add-owner-request-fields.php            (solo muestra lo que haría)
//      php bin/add-owner-request-fields.php --aplicar  (crea los campos; respalda antes en storage/data/cct-backups/)

use SCM\Support\CctFieldInstaller;

$apply = in_array('--aplicar', $argv, true);

try {
  $result = (new CctFieldInstaller(\SCM\Core\App::db(), dirname(__DIR__) . '/storage/data/cct-backups'))->run('solicitudes_actualizacion', [CctFieldInstaller::NO_TAB => [
    'tipo_solicitud' => ['Tipo de solicitud (actualizacion, precio, publicar, retirar)', 'text'],
    'precio_solicitado' => ['Precio que pide el propietario', 'text'],
    'respuesta' => ['Respuesta al propietario', 'textarea'],
    'id_empleado_atendio' => ['Funcionario que atendió la solicitud', 'text'],
  ]], $apply);
  echo implode("\n", $result['lines']), "\n";
  if (!$apply) {
    echo "\nSolo se mostró el plan. Para hacerlo: php bin/add-owner-request-fields.php --aplicar\n";
  }
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
