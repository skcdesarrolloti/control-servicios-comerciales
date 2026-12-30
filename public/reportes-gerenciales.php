<?php

declare(strict_types=1);

/**
 * Reportes gerenciales: firma el enlace con el funcionario de la sesión en el momento del clic y redirige al tablero.
 * Reportes muestra lo que ve su cargo (Configuración › Visibilidad por cargo, allá). Requiere el permiso
 * `reportes_gerenciales` del panel, el mismo que muestra el enlace en el menú.
 */
require_once dirname(__DIR__) . '/bootstrap/app.php';

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Core\Auth;
use SCM\Support\ReportesGerencialesLink;
use SCM\Views\CommercialDashboardView;

if (!Auth::isLoggedIn()) {
  header('Location: ' . SCM_BASE_URL . '/login.php');
  exit;
}

$adminCargos = is_array($scmConfig['dashboard_admin_cargos'] ?? null) ? $scmConfig['dashboard_admin_cargos'] : ['11', '12', '13', '14'];
$policy = new CommercialAccessPolicy($scmSettings, $scmDb, $adminCargos);
if (!CommercialDashboardView::canSeeManagementReports($policy)) {
  http_response_code(403);
  header('Content-Type: text/plain; charset=utf-8');
  exit('Su cargo no tiene permiso para abrir los Reportes gerenciales.');
}

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
// Plan estratégico llega con el año y la actividad de la meta; el menú, sin nada (el año en curso).
header('Location: ' . ReportesGerencialesLink::signed(CommercialDashboardView::managementReportsUrl(null, $_GET['anio'] ?? '', $_GET['actividad'] ?? ''), Auth::employeeId()));
exit;
