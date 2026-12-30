<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Campos de Registrar llamada (campos sin pestaña). Ver docs/cct-agregar-columnas.md.
// - cct_llamadas.barrio: el que se escoge al registrarla, o el del inmueble si pregunta por un código. Sin la columna el
//   barrio solo llegaba a la tarea si se creaba enseguida; con "Crear más tarde" se perdía.
// - cct_llamadas.proposito y tickets.proposito: para qué quiere el inmueble quien busca en arriendo o venta (lista
//   «Propósito del cliente» de Configuración › Motivos), para contar qué tipo de cliente trae cada medio.
// - barrios_pedidos (llamada y tarea): los barrios que pidió o acepta quien busca en arriendo o venta, separados por coma.
//   El del inmueble consultado va solo en barrio, porque es el del anuncio y no una preferencia del cliente.
// - presupuesto_minimo e incluye_administracion (llamada y tarea): el rango que dio el cliente; el máximo es presupuesto.
// - modalidad_oferta (llamada y tarea): para qué ofrece el inmueble el propietario en una captación (Arriendo, Venta o
//   Arriendo o venta). Antes solo quedaba escrito en la descripción.
// - tiene_presupuesto (llamada y tarea): Si o No. Antes el No solo quedaba escrito en la descripción y Reportes no podía
//   distinguirlo de un dato que falta.
// - busca_como_anuncio (llamada y tarea): si quien pregunta por un código busca ese mismo tipo y barrio (Si, No o No sabe).
// Mientras no existan, el panel sigue funcionando: CommercialCallsRepository solo escribe las columnas que existen.
//
// Uso: php bin/add-call-fields.php            (solo muestra lo que haría)
//      php bin/add-call-fields.php --aplicar  (crea los campos; respalda antes en storage/data/cct-backups/)

use SCM\Support\CctFieldInstaller;

$apply = in_array('--aplicar', $argv, true);

try {
  $installer = new CctFieldInstaller(\SCM\Core\App::db(), dirname(__DIR__) . '/storage/data/cct-backups');
  foreach ([
    'cct_llamadas' => ['barrio' => ['Barrio', 'text'], 'proposito' => ['Propósito del cliente', 'text'], 'barrios_pedidos' => ['Barrios que pide el cliente', 'text'], 'presupuesto_minimo' => ['Presupuesto mínimo', 'text'], 'incluye_administracion' => ['El presupuesto incluye administración', 'text'], 'tiene_presupuesto' => ['¿Cuenta con presupuesto?', 'text'], 'busca_como_anuncio' => ['¿Busca lo mismo del anuncio?', 'text'], 'modalidad_oferta' => ['Para qué ofrece el inmueble', 'text']],
    'tickets' => ['proposito' => ['Propósito del cliente', 'text'], 'barrios_pedidos' => ['Barrios que pide el cliente', 'text'], 'presupuesto_minimo' => ['Presupuesto mínimo', 'text'], 'incluye_administracion' => ['El presupuesto incluye administración', 'text'], 'tiene_presupuesto' => ['¿Cuenta con presupuesto?', 'text'], 'busca_como_anuncio' => ['¿Busca lo mismo del anuncio?', 'text'], 'modalidad_oferta' => ['Para qué ofrece el inmueble', 'text']],
  ] as $slug => $fields) {
    echo implode("\n", $installer->run($slug, [CctFieldInstaller::NO_TAB => $fields], $apply)['lines']), "\n";
  }
  if (!$apply) {
    echo "\nSolo se mostró el plan. Para hacerlo: php bin/add-call-fields.php --aplicar\n";
  }
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
