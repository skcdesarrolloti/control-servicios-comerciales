<?php

declare(strict_types=1);

// Solicitudes nuevas del menú del propietario (actores/propietario). El menú guarda la solicitud en el CCT
// solicitudes_actualizacion y avisa aquí para que el panel mande los avisos con sus reglas (CommercialOwnerRequestNotifier):
//   POST owner-requests-api.php   cabecera X-Owner-Requests-Token: <OWNER_REQUESTS_TOKEN>   cuerpo id=<_ID de la solicitud>
// Responde {"success":true,"data":{"correo":1,"whatsapp":1}}. Repetir la llamada no duplica avisos (dedupe de la cola).
define('SCM_NO_SESSION', true);
ob_start();
require_once dirname(__DIR__) . '/bootstrap/app.php';
ob_end_clean();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$reply = static function (int $status, array $body): never {
  http_response_code($status);
  echo json_encode($body, JSON_UNESCAPED_UNICODE);
  exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
  $reply(405, ['success' => false, 'data' => ['message' => 'Usa POST.']]);
}
$expected = trim((string) ($scmConfig['owner_requests_token'] ?? ''));
$given = trim((string) ($_SERVER['HTTP_X_OWNER_REQUESTS_TOKEN'] ?? ''));
if ($expected === '' || $given === '' || !hash_equals($expected, $given)) {
  $reply(401, ['success' => false, 'data' => ['message' => 'Token inválido.']]);
}
$input = $_POST;
if ($input === []) {
  $json = json_decode((string) file_get_contents('php://input'), true);
  $input = is_array($json) ? $json : [];
}
$id = (int) filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'default' => 0]]);
if ($id <= 0) {
  $reply(422, ['success' => false, 'data' => ['message' => 'Falta el número de la solicitud.']]);
}
try {
  $reply(200, ['success' => true, 'data' => (new \SCM\Commercial\CommercialOwnerRequestNotifier($scmDb, $scmSettings))->created($id)]);
} catch (\InvalidArgumentException $exception) {
  $reply(404, ['success' => false, 'data' => ['message' => $exception->getMessage()]]);
} catch (\Throwable $exception) {
  error_log('[solicitudes-propietario:api] ' . $exception->getMessage());
  $reply(500, ['success' => false, 'data' => ['message' => 'No se pudieron enviar los avisos.']]);
}
