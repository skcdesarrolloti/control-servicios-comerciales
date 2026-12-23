<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Avisos a propietarios (docs/avisos-a-propietarios.md): muestra qué informes quedarían por aprobar ahora. No guarda ni envía nada.
// Los prepara bin/follow-up-worker.php, que ya está en el cron; salen cuando Mercadeo los aprueba en el panel.
//
//   php bin/owner-notices.php            como está en Configuración › Seguimiento y calidad › Activación
//   php bin/owner-notices.php --todos    como saldría para todo el equipo

use SCM\Commercial\OwnerNotices\OwnerNoticeMessenger;
use SCM\Commercial\OwnerNotices\OwnerNotices;

$options = getopt('', ['todos']);
try {
  $notices = new OwnerNotices(\SCM\Core\App::db(), \SCM\Core\App::settings(), only: isset($options['todos']) ? '' : null);
  $groups = $notices->due(time());
  foreach ($groups as $properties) {
    foreach ($properties as $index => $row) {
      echo sprintf("%s #%-7s vence %s  %s\n", $index === 0 ? '-' : ' ', $row['codigo'], date('Y-m-d', (int) $row['vence']), OwnerNoticeMessenger::name($row));
    }
  }
  echo PHP_EOL . count($groups) . ' mensajes para ' . array_sum(array_map('count', $groups)) . ' inmuebles. No se guardó ni se envió nada.' . PHP_EOL;
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
