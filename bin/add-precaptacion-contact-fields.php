<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Quién contactó y quién creó la tarea en el CCT "precaptaciones", para reportes (quien contacta puede no ser quien
// registró la precaptación): contactado_por, fecha_contactado, tarea_creada_por y fecha_tarea_creada (fechas como
// timestamp, igual que fecha). Van en la pestaña donde está "contactado" (o sin pestaña si el CCT no tiene). El panel los
// llena desde Workflow (JET_FIELDS) y, al existir, completa lo que ya tenía guardado. Ver docs/cct-agregar-columnas.md.
//
// Uso: php bin/add-precaptacion-contact-fields.php            (solo muestra lo que haría)
//      php bin/add-precaptacion-contact-fields.php --aplicar  (crea los campos; respalda antes en storage/data/cct-backups/)

use SCM\Support\CctFieldInstaller;

$apply = in_array('--aplicar', $argv, true);
$db = \SCM\Core\App::db();
$slug = 'precaptaciones';

try {
  // Pestaña del campo "contactado": los nuevos quedan junto a él.
  $raw = $db->getVar("SELECT `meta_fields` FROM `{$db->table('jet_post_types')}` WHERE `status` = 'content-type' AND `slug` = ? LIMIT 1", [$slug]);
  $definition = is_string($raw) ? @unserialize($raw, ['allowed_classes' => false]) : null;
  if (!is_array($definition)) throw new RuntimeException("No se encontró el CCT {$slug}.");
  $tab = CctFieldInstaller::NO_TAB;
  $current = CctFieldInstaller::NO_TAB;
  foreach ($definition as $field) {
    if (($field['object_type'] ?? '') === 'accordion') { $current = (string) ($field['name'] ?? ''); continue; }
    if (($field['name'] ?? '') === 'contactado') { $tab = $current; break; }
  }
  echo 'Pestaña: ' . ($tab === CctFieldInstaller::NO_TAB ? '(sin pestaña)' : $tab) . "\n";

  $result = (new CctFieldInstaller($db, dirname(__DIR__) . '/storage/data/cct-backups'))->run($slug, [$tab => [
    'contactado_por' => ['Contactado por (id del funcionario que logró el primer contacto)', 'text'],
    'fecha_contactado' => ['Fecha del primer contacto', 'fecha'],
    'tarea_creada_por' => ['Tarea creada por (id del funcionario)', 'text'],
    'fecha_tarea_creada' => ['Fecha en que se creó la tarea', 'fecha'],
  ]], $apply);
  echo implode("\n", $result['lines']), "\n";
  if ($apply) {
    // Lo que el panel ya sabía (scm_precaptacion_proceso) pasa de una vez a los campos nuevos.
    $workflow = new \SCM\Precaptacion\Workflow($db, new \SCM\Precaptacion\ManagementHistory($db));
    echo 'Precaptaciones completadas con lo ya guardado: ' . $workflow->syncJetFields() . "\n";
  } else {
    echo "\nSolo se mostró el plan. Para hacerlo: php bin/add-precaptacion-contact-fields.php --aplicar\n";
  }
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
