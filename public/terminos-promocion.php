<?php

declare(strict_types=1);

// PDF público de términos y condiciones de publicación (PromotionTermsPdf): lo descarga Meta para el WhatsApp de
// "Inmueble publicado" y lo abre el propietario. Se genera la primera vez y queda guardado.
require_once dirname(__DIR__) . '/bootstrap/app.php';

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$pdf = \SCM\Commercial\PromotionTermsPdf::fromRuntime();
$path = $pdf?->ensure();
if ($path === null) {
  // Sin el PDF, la misma información en la página de la web.
  header('Location: ' . \SCM\Commercial\PromotionTermsPdf::PAGE_URL, true, 302);
  exit;
}
http_response_code(200);
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . \SCM\Commercial\PromotionTermsPdf::FILENAME . '"');
header('Content-Length: ' . (string) filesize($path));
header('Cache-Control: public, max-age=3600');
header('X-Content-Type-Options: nosniff');
if ($method !== 'HEAD') readfile($path);
