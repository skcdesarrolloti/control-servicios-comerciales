<?php

declare(strict_types=1);

ob_start();
require_once dirname(__DIR__) . '/bootstrap/app.php';
ob_end_clean();

header('Content-Type: application/json; charset=UTF-8');
set_time_limit(60);
ini_set('memory_limit', '256M');

$respondError = static function (string $message, int $status): void {
  while (ob_get_level() > 0) {
    ob_end_clean();
  }

  http_response_code($status);
  echo json_encode(
    ['success' => false, 'data' => ['message' => $message]],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
  );
  exit;
};

if (!\SCM\Core\Auth::isLoggedIn()) {
  $respondError('Tu sesión se cerró. Entra de nuevo para continuar: lo que escribiste sigue aquí.', 401);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  $respondError('Método no permitido.', 405);
}

$action = sanitize_key((string) ($_POST['action'] ?? ''));
$controller = new \SCM\Http\Controller\CommercialApiController($scmDb, $scmSettings, $scmCsrf, $scmConfig);
$router = new \SCM\Http\Api\CommercialActionRouter(
  $controller,
  static fn(): \SCM\Http\Controller\PromotionApiController => new \SCM\Http\Controller\PromotionApiController($scmDb, $scmSettings, $scmCsrf, $scmConfig),
  static fn(): \SCM\Http\Controller\StrategicPlanApiController => new \SCM\Http\Controller\StrategicPlanApiController($scmDb, $scmSettings, $scmCsrf, $scmConfig),
  static fn(): \SCM\Http\Controller\CampaignApiController => new \SCM\Http\Controller\CampaignApiController($scmDb, $scmSettings, $scmCsrf, $scmConfig),
  static fn(): \SCM\Http\Controller\CommercialReportsApiController => new \SCM\Http\Controller\CommercialReportsApiController($scmDb, $scmSettings, $scmCsrf, $scmConfig),
  static fn(): \SCM\Http\Controller\CommercialCallsApiController => new \SCM\Http\Controller\CommercialCallsApiController($scmDb, $scmSettings, $scmCsrf, $scmConfig),
  static fn(): \SCM\Http\Controller\CommercialQuotesApiController => new \SCM\Http\Controller\CommercialQuotesApiController($scmDb, $scmSettings, $scmCsrf, $scmConfig),
  static fn(): \SCM\Http\Controller\CommercialStudiesApiController => new \SCM\Http\Controller\CommercialStudiesApiController($scmDb, $scmSettings, $scmCsrf, $scmConfig),
  static fn(): \SCM\Http\Controller\CommercialMandatesApiController => new \SCM\Http\Controller\CommercialMandatesApiController($scmDb, $scmSettings, $scmCsrf, $scmConfig),
  static fn(): \SCM\Http\Controller\CommercialPphApiController => new \SCM\Http\Controller\CommercialPphApiController($scmDb, $scmSettings, $scmCsrf, $scmConfig),
  static fn(): \SCM\Http\Controller\CommercialProfileApiController => new \SCM\Http\Controller\CommercialProfileApiController($scmDb, $scmCsrf)
);

session_write_close();
ob_start();

try {
  if (!$router->dispatch($action, $_POST)) {
    $respondError('Acción desconocida.', 400);
  }
} catch (\Throwable $exception) {
  $requestId = bin2hex(random_bytes(8));
  error_log(sprintf(
    '[api:%s] %s in %s:%d',
    $requestId,
    $exception->getMessage(),
    $exception->getFile(),
    $exception->getLine()
  ));
  $respondError('Error interno. Referencia: ' . $requestId, 500);
}
