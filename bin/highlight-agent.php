<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Agente de destacados (SCM\Commercial\CommercialHighlightsAgent, docs/destacados-agente.md): cancela solas las solicitudes
// de inmuebles que ya no están públicos o que no están publicados en ese portal, quita la marca de los destacados que ya terminaron en el portal y llena con IA los
// cupos libres de cada persona con sus propios inmuebles.
//
//   php bin/highlight-agent.php                    muestra lo que haría (no cancela, no pide ni avisa; sí consulta la IA)
//   php bin/highlight-agent.php --sin-ia           igual, sin consultar la IA (solo el orden calculado)
//   php bin/highlight-agent.php --solo-cancelar    solo cancela las solicitudes de inmuebles que ya no están públicos
//   php bin/highlight-agent.php --solo-vencer      solo quita la marca de los destacados que ya terminaron
//   php bin/highlight-agent.php --aplicar          lo hace de verdad
//
// Cron de lunes a viernes a las 7:30 a. m. hora Colombia (12:30 UTC):
//   30 12 * * 1-5 /usr/bin/php /home/u350704768/public_html/dashboard-comercial/bin/highlight-agent.php --aplicar

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialHighlights;
use SCM\Commercial\CommercialHighlightsAgent;
use SCM\Commercial\MiniMaxChat;

$apply = in_array('--aplicar', $argv, true);
$useAi = !in_array('--sin-ia', $argv, true);
$onlyCancel = in_array('--solo-cancelar', $argv, true);
$onlyExpire = in_array('--solo-vencer', $argv, true);
$printExpired = static function (array $rows, bool $apply): void {
  echo ($apply ? 'Vencidos ' : 'Se vencerían '), count($rows), " destacados que ya cumplieron su tiempo en el portal.\n";
  foreach ($rows as $row) {
    echo "  #{$row['codigo']} {$row['label']} · terminó el ", \SCM\Commercial\CommercialHighlightPeriod::day($row['hasta']), " · {$row['estado_inmueble']}\n";
  }
};

try {
  $db = \SCM\Core\App::db();
  $settings = \SCM\Core\App::settings();
  $config = $scmConfig ?? [];
  $highlights = new CommercialHighlights($db, $settings);

  if ($onlyCancel) {
    $cancelled = $highlights->cancelNonPublic(!$apply);
    echo ($apply ? 'Canceladas ' : 'Se cancelarían '), count($cancelled), " solicitudes de inmuebles que ya no están públicos.\n";
    foreach ($cancelled as $row) {
      echo "  #{$row['codigo']} {$row['label']} · {$row['estado_inmueble']} · {$row['solicitado_por_nombre']} (solicitud {$row['id']})\n";
    }
    exit(0);
  }

  if ($onlyExpire) {
    $printExpired($highlights->expireFinished(!$apply), $apply);
    exit(0);
  }

  $policy = new CommercialAccessPolicy($settings, $db, is_array($config['dashboard_admin_cargos'] ?? null) ? $config['dashboard_admin_cargos'] : ['11', '12', '13', '14']);
  $chat = MiniMaxChat::fromConfig($config);
  if ($useAi && !$chat->isConfigured()) {
    echo "La IA no está configurada (MINIMAX_API_KEY en el .env): se elige con el orden calculado.\n";
  }
  $agent = new CommercialHighlightsAgent(
    $db,
    $highlights,
    $useAi && $chat->isConfigured() ? $chat->complete(...) : null,
    static fn(string $cargo): bool => $policy->cargoCanAct($cargo, 'destacados_administrar'),
    $settings
  );
  $result = $agent->run($apply, $useAi);

  echo ($apply ? 'Canceladas ' : 'Se cancelarían '), count($result['cancelled']), " solicitudes que ya no se pueden activar.\n";
  foreach ($result['cancelled'] as $row) {
    echo "  #{$row['codigo']} {$row['label']} · {$row['estado_inmueble']} · {$row['solicitado_por_nombre']}\n";
  }
  $printExpired($result['expired'], $apply);
  $total = 0;
  foreach ($result['people'] as $person) {
    $slots = implode(', ', array_map(static fn(string $portal, int $count): string => \SCM\Commercial\CommercialPropertiesRepository::PORTALS[$portal]['label'] . ': ' . $count, array_keys($person['slots']), $person['slots']));
    echo "\n{$person['nombre']} ({$person['id']})" . ($slots !== '' ? " · cupos libres: {$slots}" : '') . "\n";
    if ($person['skipped'] !== '') {
      echo "  No se toca: {$person['skipped']}\n";
      continue;
    }
    if ($person['ai'] !== '' && $person['ai'] !== 'ok') {
      echo "  {$person['ai']}\n";
    }
    foreach ($person['picks'] as $pick) {
      $state = isset($pick['error']) ? ' ✗ ' . $pick['error'] : (isset($pick['request_id']) ? ' ✓ solicitud ' . $pick['request_id'] : '');
      echo "  #{$pick['codigo']} {$pick['lugar']} → {$pick['portal_label']} · {$pick['razon']} [{$pick['fuente']}, {$pick['puntaje']} pts] {$pick['por_que']}{$state}\n";
      $total += isset($pick['error']) ? 0 : 1;
    }
  }
  echo "\n", $apply ? "Solicitudes creadas: {$total}.\n" : "Solicitudes que crearía: {$total}. Para hacerlo: php bin/highlight-agent.php --aplicar\n";
} catch (\Throwable $error) {
  fwrite(STDERR, 'Error: ' . $error->getMessage() . "\n");
  exit(1);
}
