<?php

declare(strict_types=1);

// Solicitudes nuevas del menú del propietario (actores/propietario). El menú guarda la solicitud en el CCT
// solicitudes_actualizacion y avisa aquí para que el panel mande los avisos con sus reglas (CommercialOwnerRequestNotifier):
//   POST owner-requests-api.php   cuerpo id=<_ID de la solicitud>
// Sin token (son apps del mismo ecosistema). Para que no se pueda abusar: solo avisa solicitudes pendientes creadas en
// los últimos 2 días, y cada una una sola vez (marca en storage/data/owner-requests-notified); repetir no manda nada.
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
  $row = $scmDb->getRow('SELECT `estado`, `fecha`, `cct_created` FROM `' . $scmDb->table(\SCM\Commercial\CommercialOwnerRequests::TABLE) . '` WHERE `_ID` = ?', [$id]);
  $created = $row ? max((int) ($row['fecha'] ?? 0), (int) strtotime((string) ($row['cct_created'] ?? ''))) : 0;
  if (!$row || trim((string) $row['estado']) !== \SCM\Commercial\CommercialOwnerRequests::PENDING || $created < time() - 2 * 86400) {
    $reply(404, ['success' => false, 'data' => ['message' => 'No hay una solicitud nueva con ese número.']]);
  }
  $dir = SCM_STORAGE_PATH . '/data/owner-requests-notified';
  if (!is_dir($dir)) @mkdir($dir, 0775, true);
  $marker = @fopen($dir . '/' . $id, 'x'); // Solo la primera llamada la crea.
  if ($marker === false) {
    $reply(200, ['success' => true, 'data' => ['correo' => 0, 'whatsapp' => 0, 'ya_avisada' => true]]);
  }
  fclose($marker);
  $reply(200, ['success' => true, 'data' => (new \SCM\Commercial\CommercialOwnerRequestNotifier($scmDb, $scmSettings))->created($id)]);
} catch (\Throwable $exception) {
  error_log('[solicitudes-propietario:api] ' . $exception->getMessage());
  $reply(500, ['success' => false, 'data' => ['message' => 'No se pudieron enviar los avisos.']]);
}
