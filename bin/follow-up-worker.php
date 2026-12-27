<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Alertas de seguimiento de las tareas de arriendo y venta, y recuperación comercial (intervenciones a Reportes).
// Alertas de seguimiento de las tareas de arriendo: si el cliente aún no recibe su primer contacto, su cotización o su
// seguimiento, avisa al consultor/a y, si sigue igual, a supervisión (docs/alertas-de-seguimiento.md).
//
//   php bin/follow-up-worker.php --simular [--desde=AAAA-MM-DD]   muestra las alertas; no guarda ni envía nada
//   php bin/follow-up-worker.php --probar=ID_EMPLEADO --tarea=N   envía de verdad los dos avisos, solo a esa persona
//   php bin/follow-up-worker.php                                  revisa, guarda y avisa
//
// Las alertas, los avisos a propietarios y los de captación se apagan, se prueban con una persona o se activan para todos en
// Configuración › Seguimiento y calidad › Activación (ModuleActivation).
//
// La primera corrida real fija desde cuándo se avisa: los atrasos anteriores se guardan, pero no se envían.
// Cron cada 5 minutos:
//   */5 * * * * /usr/bin/php /home/u350704768/public_html/dashboard-comercial/bin/follow-up-worker.php

use SCM\Commercial\FollowUp\FollowUpEngine;
use SCM\Commercial\FollowUp\FollowUpRunner;
use SCM\Commercial\FollowUp\FollowUpTrial;
use SCM\Commercial\ModuleActivation;

$options = getopt('', ['simular', 'desde:', 'probar:', 'tarea:']);
try {
  $runner = new FollowUpRunner(\SCM\Core\App::db(), \SCM\Core\App::settings());
  $now = time();
  if (isset($options['simular'])) {
    $from = isset($options['desde']) ? strtotime((string) $options['desde'] . ' 00:00:00') : $now - 7 * 86400;
    if ($from === false) {
      throw new InvalidArgumentException('La fecha va como AAAA-MM-DD.');
    }
    $rows = $runner->simulate($from, $now);
    foreach ($rows as $row) {
      echo sprintf("#%-7d %-10s %-28s %-12s %s\n", $row['tarea'], FollowUpEngine::LEVELS[$row['nivel']], mb_substr($row['responsable'], 0, 28), $row['avisa'], $row['motivo']);
    }
    echo PHP_EOL . 'Simulación con las tareas creadas desde ' . date('Y-m-d', $from) . ': ' . count($rows) . ' alertas. No se guardó ni se envió nada.' . PHP_EOL;
    exit(0);
  }
  if (isset($options['probar'])) {
    $name = $runner->sendTest((int) ($options['tarea'] ?? 0), trim((string) $options['probar']), $now);
    echo 'Se enviaron a la cola los dos avisos de prueba (correo y WhatsApp) para ' . $name . '. No le llegan a nadie más.' . PHP_EOL;
    exit(0);
  }
  $lock = fopen(sys_get_temp_dir() . '/scm-follow-up-' . md5(__DIR__) . '.lock', 'c');
  if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo 'Ya hay una revisión en curso.' . PHP_EOL;
    exit(0);
  }
  $result = $runner->run($now);
  // Encuestas de las tareas que se postergaron o se cerraron (QualitySurvey), también solo en horario laboral.
  $surveys = $result['abierto'] ? (new \SCM\Commercial\Quality\QualitySurvey(\SCM\Core\App::db()))->dispatch(new \SCM\Commercial\Calls\CommercialCallsNotifier(\SCM\Core\App::db(), \SCM\Core\App::settings()), $now) : 0;
  // Informes a propietarios de los inmuebles que entraron en alerta: quedan por aprobar y, aprobados, salen (OwnerNotices). Si fallan, lo demás sigue.
  $owners = ['por_aprobar' => 0, 'mensajes' => 0, 'recordatorios' => 0, 'revisiones' => 0];
  if ($result['abierto']) {
    try {
      $owners = (new \SCM\Commercial\OwnerNotices\OwnerNotices(\SCM\Core\App::db(), \SCM\Core\App::settings()))
        ->withReports(\SCM\Commercial\OwnerNotices\OwnerReportBuilder::remote(\SCM\Core\App::db(), \SCM\Core\App::settings()))->run($now);
    } catch (Throwable $error) {
      error_log('[avisos-propietario] ' . $error->getMessage());
    }
  }
  // Captaciones por revisar (CaptationReview). Si falla, lo demás sigue.
  $captations = ['avisos' => 0];
  if ($result['abierto']) {
    try {
      $captations = (new \SCM\Commercial\Captation\CaptationReview(\SCM\Core\App::db(), \SCM\Core\App::settings()))->run($now);
    } catch (Throwable $error) {
      error_log('[captacion] ' . $error->getMessage());
    }
  }
  // Desde cuándo está puesto cada aviso y cuándo se quitó (SignPeriods). Va antes, y aunque lo demás esté apagado: lo que no se anota se pierde.
  if ((int) date('i', $now) % 15 < 5) {
    try {
      (new \SCM\Commercial\Signs\SignPeriods(\SCM\Core\App::db()))->sync($now);
    } catch (Throwable $error) {
      error_log('[avisos-historial] ' . $error->getMessage());
    }
  }
  // Avisos en fachada por resolver: qué es nuevo, qué se corrigió y los dos correos del día (SignControlNotifier).
  $signs = ['nuevas' => 0, 'cerradas' => 0, 'correos' => 0];
  if ($result['abierto'] && (int) date('i', $now) % 15 < 5) {
    try {
      $signs = (new \SCM\Commercial\Signs\SignControlNotifier(\SCM\Core\App::db(), \SCM\Core\App::settings()))->run($now);
    } catch (Throwable $error) {
      error_log('[avisos-control] ' . $error->getMessage());
    }
  }
  // Publicidad en espera: a quien se dio de baja, retiró su permiso o quedó excluido ya no le sale, y nada sale fuera del horario
  // de ley. Va siempre, también de noche. Y las solicitudes de datos que se vencen pronto (DataRequests).
  $held = 0;
  try {
    $database = \SCM\Core\App::db();
    $held = (new \SCM\Commercial\Contact\ContactRestrictions($database))->sweepQueue() + (new \SCM\Commercial\Contact\SendingGate($database, \SCM\Core\App::settings()))->sweep($now);
    \SCM\Commercial\Campaigns\CampaignEngine::holdOutsideHours($database, new DateTimeImmutable('@' . $now));
    if ($result['abierto']) (new \SCM\Commercial\Contact\DataRequests($database, \SCM\Core\App::settings()))->remind($now);
  } catch (Throwable $error) {
    error_log('[publicidad] ' . $error->getMessage());
  }
  // Una vez por hora: desde cuándo está calificada cada búsqueda y qué contactos traen la referencia de una campaña.
  $qualified = $campaigns = 0;
  if ((int) date('i', $now) < 5) {
    try {
      if (ModuleActivation::scope(\SCM\Core\App::settings(), ModuleActivation::QUALIFICATION) !== ModuleActivation::OFF) $qualified = (new \SCM\Commercial\Requirements\QualificationListing(\SCM\Core\App::db()))->record($now);
      if (ModuleActivation::scope(\SCM\Core\App::settings(), ModuleActivation::CAMPAIGNS) !== ModuleActivation::OFF) $campaigns = (new \SCM\Commercial\Attribution\CampaignEvents(\SCM\Core\App::db()))->detect($now);
    } catch (Throwable $error) {
      error_log('[calificacion-campanas] ' . $error->getMessage());
    }
  }
  // Recuperación comercial: lo que supervisión hizo en una tarea vencida va a Reportes (RecoveryInterventions).
  $recovered = ['enviadas' => 0, 'rechazadas' => 0];
  if ($result['abierto']) {
    $recovery = new \SCM\Commercial\FollowUp\RecoveryInterventions(\SCM\Core\App::db());
    $recovery->collect($now, FollowUpTrial::scope(\SCM\Core\App::settings()));
    $recovered = $recovery->send(null, $now);
  }
  // La ayuda de la IA se prepara después de avisar: si falla, los avisos ya salieron.
  if ($result['abierto'] && FollowUpTrial::scope(\SCM\Core\App::settings()) !== ModuleActivation::OFF) {
    $assistant = new \SCM\Commercial\FollowUp\FollowUpAssistant(\SCM\Core\App::db(), \SCM\Commercial\MiniMaxChat::fromConfig($scmConfig ?? []));
    $assistant->prepare(\SCM\Commercial\FollowUp\FollowUpPolicy::from(\SCM\Core\App::settings()), $now);
  }
  $modes = implode(' · ', array_map(static fn(string $module): string => ModuleActivation::MODULES[$module][0] . ' ' . ModuleActivation::describe(\SCM\Core\App::settings(), $module), array_keys(ModuleActivation::MODULES)));
  echo '[' . date('Y-m-d H:i') . '] ' . $modes . '. ' . ($held > 0 ? "Mensajes de publicidad detenidos: {$held}. " : '') . ($qualified + $campaigns > 0 ? "Búsquedas calificadas: {$qualified} · contactos de campañas: {$campaigns}. " : '') . ($result['abierto'] ? "Tareas revisadas: {$result['tareas']} · avisos: {$result['avisos']} · alertas cerradas: {$result['cerradas']} · encuestas enviadas: {$surveys} · informes a propietarios por aprobar: {$owners['por_aprobar']}, enviados: {$owners['mensajes']}, recordatorios: {$owners['recordatorios']}, por revisar después: {$owners['revisiones']} · avisos de captación: {$captations['avisos']} · avisos en fachada por resolver: {$signs['nuevas']} nuevos, {$signs['cerradas']} resueltos, {$signs['correos']} correos · intervenciones enviadas a Reportes: {$recovered['enviadas']}" : 'Fuera del horario laboral.') . PHP_EOL;
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
