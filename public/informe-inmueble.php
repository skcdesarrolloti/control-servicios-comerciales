<?php

declare(strict_types=1);

// PDF del informe de promoción de un inmueble para el equipo: ?codigo=N. Con sesión, la subpestaña Avisos a propietarios y
// solo de los inmuebles de la persona (o de todos, con Inmuebles del equipo). El propietario lo baja de confirmar-inmueble.php.
require_once dirname(__DIR__) . '/bootstrap/app.php';

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\OwnerNotices\OwnerNotices;
use SCM\Commercial\OwnerNotices\OwnerReportBuilder;

\SCM\Core\Auth::requireLogin(SCM_BASE_URL . '/login.php');
$adminCargos = is_array($scmConfig['dashboard_admin_cargos'] ?? null) ? $scmConfig['dashboard_admin_cargos'] : ['11', '12', '13', '14'];
$policy = new CommercialAccessPolicy($scmSettings, $scmDb, $adminCargos);
$employee = trim(\SCM\Core\Auth::employeeId());
if ($employee === '' || !$policy->canSubview('inmuebles', 'avisos_propietario')) {
  http_response_code(403);
  exit('No tienes permiso para ver este informe.');
}
$code = is_string($_GET['codigo'] ?? null) ? $_GET['codigo'] : '';
$notices = (new OwnerNotices($scmDb, $scmSettings))->withReports(OwnerReportBuilder::remote($scmDb, $scmSettings));
session_write_close();
try {
  $data = $notices->preview($code, $employee, $policy->canSeeAll('inmuebles') || $policy->canAct(OwnerNotices::APPROVE), time());
  $bytes = \SCM\Views\OwnerReportView::pdf($data['titulo'], $data['precio'], $data['informe'], $data['consultor']);
} catch (\SCM\Commercial\CommercialSignAccessDenied | \InvalidArgumentException $exception) {
  http_response_code($exception instanceof \InvalidArgumentException ? 422 : 403);
  exit($exception->getMessage());
}
if ($bytes === null) {
  http_response_code(503);
  exit('No se pudo preparar el PDF. Intenta de nuevo en unos minutos.');
}
\SCM\Http\Controller\PublicOwnerNoticePageController::download($bytes, $code);
