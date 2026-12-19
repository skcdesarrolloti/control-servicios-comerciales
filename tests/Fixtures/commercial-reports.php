<?php

declare(strict_types=1);

// Reportes comerciales con base SQLite aislada; se recrea en cada petición. Servir el repositorio en 127.0.0.1:8769.
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/tests/bootstrap.php';
require dirname(__DIR__, 2) . '/src/Core/Helpers.php';
require __DIR__ . '/CommercialNotificationsFixture.php';
define('SCM_BASE_URL', 'http://127.0.0.1:8769/public');
define('SCM_VERSION', 'test');
define('SCM_PUBLIC_PATH', dirname(__DIR__, 2) . '/public');

[$db] = Tests\Fixtures\CommercialNotificationsFixture::make(true);
$pdo = $db->pdo();
$pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static fn($value = null): int => $value === null ? time() : (int) strtotime((string) $value));
$pdo->sqliteCreateFunction('FROM_UNIXTIME', static fn($value): string => date('Y-m-d H:i:s', (int) $value));
$pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
$pdo->sqliteCreateFunction('CURDATE', static fn(): string => date('Y-m-d'));
$pdo->sqliteCreateFunction('CONCAT', static fn(...$parts): string => implode('', array_map('strval', $parts)));
$pdo->sqliteCreateFunction('IF', static fn($condition, $yes, $no) => $condition ? $yes : $no);
foreach (['cct_status', 'cct_author_id', 'cct_created', 'cct_modified', 'departamento'] as $column) {
  $pdo->exec("ALTER TABLE wp_jet_cct_confi_sistema ADD COLUMN `{$column}` TEXT");
}
$pdo->exec('CREATE TABLE wp_jet_cct_reportes_comerciales (_ID INTEGER PRIMARY KEY, fecha INTEGER, tipo_reporte TEXT, observacion TEXT, valor INTEGER, funcionario TEXT, id_empleado TEXT, id_ticket TEXT, id_inmueble TEXT, exportado TEXT, fue_pagado TEXT, cct_modified TEXT)');
$db->insert('wp_jet_cct_confi_sistema', ['funcion' => 'valor_transporte', 'valor' => '4000']);
$pdo->exec('CREATE TABLE wp_jet_cct_cuentas_cobro (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, numero_cuenta TEXT, id_empleado TEXT, fecha_creacion TEXT, fecha_inicio TEXT, fecha_fin TEXT, total_servicio TEXT, total_transporte TEXT, total_general TEXT, cantidad_reportes TEXT, archivo_pdf TEXT, reportes_incluidos TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, fue_pagada TEXT)');
foreach (['documento', 'correo_dian'] as $column) {
  try { $pdo->exec("ALTER TABLE wp_jet_cct_funcionarios ADD COLUMN `{$column}` TEXT"); } catch (\PDOException) { /* ya existe en el fixture base */ }
}
foreach ([[1, '999', 8000, 'No', 'No'], [2, '999', 4000, 'No', 'No'], [3, '900', 8000, 'No', 'No'], [4, '999', 8000, 'Si', 'No'], [5, '999', 4000, 'Si', 'Si']] as [$id, $employee, $value, $exported, $paid]) {
  $db->insert('wp_jet_cct_reportes_comerciales', ['_ID' => $id, 'fecha' => strtotime('2026-10-0' . $id . ' 12:00:00'), 'tipo_reporte' => 'Visita', 'observacion' => 'Visita <b>realizada</b>', 'valor' => $value, 'funcionario' => $employee === '999' ? 'Administrador' : 'Ana Pérez', 'id_empleado' => $employee, 'id_ticket' => '7', 'id_inmueble' => '4501', 'exportado' => $exported, 'fue_pagado' => $paid]);
}
$db->insert('wp_jet_cct_cuentas_cobro', ['_ID' => 30, 'numero_cuenta' => 'CC-000030', 'id_empleado' => '999', 'fecha_creacion' => '2026-09-01 10:00:00', 'fecha_inicio' => '2026-08-01', 'fecha_fin' => '2026-08-31', 'total_general' => '99000', 'cantidad_reportes' => '1', 'reportes_incluidos' => '["1"]', 'fue_pagada' => 'No pagada']);
$db->insert('wp_jet_cct_cuentas_cobro', ['_ID' => 31, 'numero_cuenta' => 'CCO-000031', 'id_empleado' => '999', 'fecha_creacion' => '2026-10-10 10:00:00', 'fecha_inicio' => '2026-10-04', 'fecha_fin' => '2026-10-04', 'total_general' => '8000', 'cantidad_reportes' => '1', 'reportes_incluidos' => '["4"]', 'fue_pagada' => 'No pagada']);

$db->insert('wp_jet_cct_cuentas_cobro', ['_ID' => 32, 'numero_cuenta' => 'CCO-000032', 'id_empleado' => '999', 'fecha_creacion' => '2026-10-20 10:00:00', 'fecha_inicio' => '2026-10-04', 'fecha_fin' => '2026-10-04', 'total_general' => '4000', 'cantidad_reportes' => '1', 'reportes_incluidos' => '["5"]', 'fue_pagada' => 'Pagada']);

// Comisión por primer arriendo: un contrato entregado hoy del inmueble R-500, captado por el administrador (999).
foreach (['wp_jet_cct_contratos_arrendamiento' => ['fecha', 'fecha_entrega', 'id_inmueble', 'valor_canon', 'valor_administracion', 'arrendatario', 'direccion', 'id_ticket_cliente'], 'wp_jet_cct_inmuebles' => ['codigo', 'funcionario', 'id_ticket', 'precio_arriendo', 'precio_admin', 'tipo_inmueble', 'barrio'], 'wp_jet_cct_reportes_comerciales' => ['cct_status', 'cct_author_id', 'cct_created', 'id_contrato', 'fecha_realizado']] as $table => $columns) {
  foreach ($columns as $column) {
    try { $pdo->exec("ALTER TABLE {$table} ADD COLUMN `{$column}` TEXT"); } catch (\PDOException) { /* ya existe en el fixture base */ }
  }
}
$db->insert('wp_jet_cct_inmuebles', ['_ID' => 60, 'codigo' => 'R-500', 'id_funcionario' => '999', 'funcionario' => 'Administrador', 'id_ticket' => '7', 'tipo_inmueble' => 'Apartamento', 'barrio' => 'Manga']);
$db->insert('wp_jet_cct_inmuebles', ['_ID' => 61, 'codigo' => 'R-501', 'id_funcionario' => '900', 'funcionario' => 'Ana Pérez', 'tipo_inmueble' => 'Casa', 'barrio' => 'Crespo']);
$db->insert('wp_jet_cct_contratos_arrendamiento', ['_ID' => 50, 'estado' => 'Entregado', 'fecha' => (string) time(), 'fecha_entrega' => (string) time(), 'id_inmueble' => 'R-500', 'valor_canon' => '1.600.000', 'valor_administracion' => '400.000']);
$db->insert('wp_jet_cct_contratos_arrendamiento', ['_ID' => 51, 'estado' => 'Entregado', 'fecha' => (string) time(), 'fecha_entrega' => (string) time(), 'id_inmueble' => 'R-501', 'valor_canon' => '1.000.000', 'valor_administracion' => 'No aplica']);

// Motivos de cierre y desistimiento: tareas cerradas este mes (arriendo, venta y una captación), una postergada y dos
// estudios (uno rechazado y un negocio desistido).
$pdo->exec('CREATE TABLE wp_jet_cct_tickets (_ID INTEGER PRIMARY KEY, tema_ayuda TEXT, estado TEXT, estado_comercial TEXT, id_empleado TEXT, motivo_cierre TEXT, motivo_postergacion TEXT, fecha_actualizacion TEXT, fecha_cierre INTEGER)');
foreach ([['Arriendo', 'Desistido', '900', 'Encontró otro inmueble'], ['Arriendo', 'Desistido', '900', 'Se cansó de esperar'], ['Venta', 'Desistido', '901', 'Encontró otro inmueble'], ['Venta', 'Finalizado', '901', 'Negocio realizado'], ['Captacion', 'Duplicado', '900', 'Tarea duplicada'], ['Arriendo', 'Finalizado', '900', '']] as $index => [$topic, $status, $employee, $reason]) {
  $db->insert('wp_jet_cct_tickets', ['_ID' => 700 + $index, 'tema_ayuda' => $topic, 'estado' => 'Cerrado', 'estado_comercial' => $status, 'id_empleado' => $employee, 'motivo_cierre' => $reason, 'fecha_actualizacion' => (string) time(), 'fecha_cierre' => $reason !== '' ? time() : null]);
}
$db->insert('wp_jet_cct_tickets', ['_ID' => 720, 'tema_ayuda' => 'Venta', 'estado' => 'Postergado', 'estado_comercial' => 'Postergado', 'id_empleado' => '901', 'motivo_postergacion' => 'Esperando documentos del cliente', 'fecha_actualizacion' => (string) time()]);
$pdo->exec('CREATE TABLE wp_jet_cct_estudios_aseguradoras (_ID INTEGER PRIMARY KEY, estado TEXT, estado_contrato TEXT, motivo_rechazo TEXT, razon_desistido TEXT, id_empleado TEXT, cct_modified TEXT)');
$db->insert('wp_jet_cct_estudios_aseguradoras', ['_ID' => 1, 'estado' => 'Rechazado', 'motivo_rechazo' => 'Codeudor no aprobado', 'id_empleado' => '900', 'cct_modified' => date('Y-m-d H:i:s')]);
$db->insert('wp_jet_cct_estudios_aseguradoras', ['_ID' => 2, 'estado' => 'Aprobado', 'estado_contrato' => 'Desistido', 'razon_desistido' => 'Encontró problemas en el inmueble · Humedad', 'id_empleado' => '900', 'cct_modified' => date('Y-m-d H:i:s')]);

$settings = new SCM\Core\Settings($db, false, 'control_servicios_comerciales_config');
$csrf = new SCM\Core\Csrf(str_repeat('x', 40));
$_SESSION['scm_csrf']['commercial_nonce'] = 'fixture';
SCM\Core\App::init($db, new SCM\Core\Auth($db), $csrf, $settings);
$config = ['dashboard_admin_cargos' => ['11'], 'calendar_allowed_cargos' => ['9', '11']];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $api = new SCM\Http\Controller\CommercialApiController($db, $settings, $csrf, $config);
  (new SCM\Http\Api\CommercialActionRouter($api, null, null, null, static fn() => new SCM\Http\Controller\CommercialReportsApiController($db, $settings, $csrf, $config)))->dispatch((string) ($_POST['action'] ?? ''), $_POST);
  exit;
}
$policy = new SCM\Commercial\CommercialAccessPolicy($settings, $db, ['11']);
$calendar = (new SCM\Commercial\CommercialCalendarService($db, $settings, $policy, $config))->panelConfig('mine');
$sub = (string) ($_GET['sub'] ?? 'mis_reportes');
$html = SCM\Views\CommercialDashboardView::render([
  'bucket' => 'reportes_comerciales', 'report_sub' => $sub, 'subtab' => 'mine', 'policy' => $policy,
  'visible_views' => ['inicio', 'calendario', 'reportes_comerciales'],
  'calendar_employees' => $calendar['employees'], 'base_url' => SCM_BASE_URL,
  'runtime' => ['ajaxUrl' => SCM_BASE_URL . '/api.php', 'nonce' => 'fixture', 'initialTab' => 'scm-panel-reportes_comerciales', 'actions' => [], 'calendarCategoryIds' => [], 'config' => $calendar['config']],
]);
$self = 'http://127.0.0.1:8769/tests/Fixtures/commercial-reports.php';
echo str_replace(str_replace('/', '\\/', SCM_BASE_URL . '/api.php'), str_replace('/', '\\/', $self), $html);
