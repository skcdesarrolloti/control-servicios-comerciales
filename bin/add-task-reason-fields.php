<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Motivos elegidos de una lista (CommercialTaskReasons), cada uno en su columna para las estadísticas (campos sin pestaña):
// - CCT "tickets": motivo_cierre (al cerrar o desistir) con fecha_cierre (cuándo se cerró, para contar por periodo en
//   Reportes › Motivos de cierre) y motivo_postergacion (al postergar).
// - CCT "estudios_aseguradoras": motivo_rechazo (estudio rechazado por la aseguradora).
// Mientras no existan, el panel pide el motivo igual y lo deja en el historial de la tarea, pero no en la columna.
// Ver docs/cct-agregar-columnas.md.
//
// Uso: php bin/add-task-reason-fields.php            (solo muestra lo que haría)
//      php bin/add-task-reason-fields.php --aplicar  (crea los campos; respalda antes en storage/data/cct-backups/)

use SCM\Support\CctFieldInstaller;

$apply = in_array('--aplicar', $argv, true);

try {
  $installer = new CctFieldInstaller(\SCM\Core\App::db(), dirname(__DIR__) . '/storage/data/cct-backups');
  $tickets = $installer->run('tickets', [CctFieldInstaller::NO_TAB => [
    'motivo_cierre' => ['Motivo del cierre de la tarea', 'text'],
    'fecha_cierre' => ['Fecha del cierre de la tarea', 'fecha'],
    'motivo_postergacion' => ['Motivo de la postergación de la tarea', 'text'],
  ]], $apply);
  echo implode("\n", $tickets['lines']), "\n";
  $studies = $installer->run('estudios_aseguradoras', [CctFieldInstaller::NO_TAB => [
    'motivo_rechazo' => ['Motivo del rechazo del estudio', 'text'],
  ]], $apply);
  echo implode("\n", $studies['lines']), "\n";
  if (!$apply) {
    echo "\nSolo se mostró el plan. Para hacerlo: php bin/add-task-reason-fields.php --aplicar\n";
  }
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
