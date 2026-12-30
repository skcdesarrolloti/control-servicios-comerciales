<?php

declare(strict_types=1);

// Pestaña Llamadas dentro del panel real, con base SQLite aislada. Servir el repositorio en 127.0.0.1:8774
// y ejecutar tools/check-commercial-calls.cjs. ?as=101 entra como consultor; sin parámetro, como administrador.
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/tests/bootstrap.php';
require dirname(__DIR__, 2) . '/src/Core/Helpers.php';
require __DIR__ . '/CommercialCallsDatabase.php';
define('SCM_BASE_URL', 'http://127.0.0.1:8774/public');
define('SCM_VERSION', 'test');
define('SCM_PUBLIC_PATH', dirname(__DIR__, 2) . '/public');
define('SCM_APP_SECRET', str_repeat('x', 40));
define('SCM_UPLOAD_PATH', sys_get_temp_dir() . '/scm-calls-uploads');
define('SCM_UPLOAD_MAX_BYTES', 10485760);

session_start();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
  $employee = in_array($_GET['as'] ?? '', ['101', '202'], true) ? (string) $_GET['as'] : '303';
  $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => (int) $employee, 'scm_employee_id' => $employee, 'scm_user_cargo' => $employee === '303' ? '13' : '9', 'scm_user' => 'Prueba', 'db' => $_SESSION['db'] ?? bin2hex(random_bytes(6))];
}
$db = Tests\Fixtures\CommercialCallsDatabase::create('sqlite:' . sys_get_temp_dir() . '/scm-calls-' . $_SESSION['db'] . '.sqlite');
$db->pdo()->exec('CREATE TABLE IF NOT EXISTS wp_jet_cct_barrios (_ID INTEGER PRIMARY KEY, barrio TEXT UNIQUE)');
$db->pdo()->exec("INSERT OR IGNORE INTO wp_jet_cct_barrios (barrio) VALUES ('Belén'), ('El Poblado'), ('Laureles')");
$db->pdo()->exec(Tests\Fixtures\CommercialCallsDatabase::NEIGHBORHOODS);
// Sugerir barrios (?ventana_tarea=902): pide Belén y hay dos barrios cercanos con inmuebles que cumplen.
if (isset($_GET['tab']) && $_GET['tab'] === 'seguimiento' && (int) $db->getVar("SELECT COUNT(*) FROM wp_jet_cct_inmuebles WHERE codigo = '90001'") === 0) {
  foreach (['ciudad', 'ruta_asignada', 'latitud', 'longitud'] as $column) $db->pdo()->exec("ALTER TABLE wp_jet_cct_barrios ADD COLUMN $column TEXT");
  foreach ([['Belén', '10.4100', '-75.5350'], ['El Poblado', '10.4170', '-75.5350'], ['Laureles', '10.4100', '-75.5170']] as [$place, $lat, $lng]) $db->update('wp_jet_cct_barrios', ['ciudad' => 'Cartagena', 'latitud' => $lat, 'longitud' => $lng], ['barrio' => $place]);
  foreach ([['90001', 'El Poblado', '1700000'], ['90002', 'El Poblado', '1900000'], ['90003', 'Laureles', '1500000']] as [$code, $place, $rent]) {
    $db->insert('wp_jet_cct_inmuebles', ['codigo' => $code, 'tipo_inmueble' => 'Apartamento', 'tipo_negocio' => 'Arriendo', 'destinacion' => 'Vivienda', 'precio_arriendo' => $rent, 'barrio' => $place, 'ciudad' => 'Cartagena', 'estado' => 'Publicado', 'cct_modified' => date('Y-m-d H:i:s')]);
  }
}
// Captaciones por revisar (?tab=captaciones_revisar): columnas y tablas que solo usa esa vista.
if (($_GET['tab'] ?? '') === 'captaciones_revisar' && (int) $db->getVar("SELECT COUNT(*) FROM pragma_table_info('wp_jet_cct_inmuebles') WHERE name = 'tipo_captacion'") === 0) {
  foreach (['tipo_captacion', 'fecha_publicacion', 'fecha_captacion', 'id_ticket'] as $column) $db->pdo()->exec("ALTER TABLE wp_jet_cct_inmuebles ADD COLUMN $column TEXT");
  foreach (['id_inmueble_data', 'fecha_retomar'] as $column) $db->pdo()->exec("ALTER TABLE wp_jet_cct_tickets ADD COLUMN $column TEXT");
  $db->pdo()->exec('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
  $db->pdo()->exec('CREATE TABLE wp_jet_cct_recaptaciones (_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_inmueble TEXT, id_ticket TEXT)');
  $db->pdo()->exec('CREATE TABLE calendario_actividades (id INTEGER PRIMARY KEY, id_ticket INTEGER, fecha_fin TEXT, estado TEXT)');
}
// Función MySQL que usa la configuración de permisos del panel.
$db->pdo()->sqliteCreateFunction('CONCAT', static fn(...$parts): string => implode('', array_map('strval', $parts)));
if ((int) $db->getVar("SELECT COUNT(*) FROM pragma_table_info('wp_jet_cct_tickets') WHERE name = 'fecha_actualizacion'") === 0) {
  $db->pdo()->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN fecha_actualizacion INTEGER');
}
// information_schema de MySQL, que el panel consulta para saber qué tablas y columnas existen.
$db->pdo()->exec("ATTACH ':memory:' AS information_schema");
$db->pdo()->sqliteCreateFunction('DATABASE', static fn(): string => 'panel');
$db->pdo()->exec('CREATE TABLE IF NOT EXISTS wp_jet_cct_notas_ticket (_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_ticket TEXT, id_empleado TEXT, fecha INTEGER, nombre TEXT, observacion TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT)');
$db->pdo()->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
$db->pdo()->exec('CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT)');
$db->pdo()->exec("INSERT INTO information_schema.TABLES SELECT 'panel', name FROM main.sqlite_master WHERE type = 'table'");
$db->pdo()->exec("INSERT INTO information_schema.COLUMNS SELECT 'panel', t.name, c.name FROM main.sqlite_master t, pragma_table_info(t.name) c WHERE t.type = 'table'");
$settings = new SCM\Core\Settings($db);
// Por qué no lleva tarea (?descartes=1): activo para todos (tools/check-call-discards.cjs).
if (isset($_GET['descartes'])) $settings->set(SCM\Commercial\ModuleActivation::SETTING, [SCM\Commercial\ModuleActivation::DISCARDS => ['modo' => 'activa', 'prueba' => '1']]);
$csrf = new SCM\Core\Csrf(str_repeat('x', 40));
$_SESSION['scm_csrf']['commercial_nonce'] = 'fixture';
SCM\Core\App::init($db, new SCM\Core\Auth($db), $csrf, $settings);
$config = ['dashboard_admin_cargos' => ['13'], 'commercial_employee_cargos' => ['9', '13']];

if (isset($_GET['enlace_tarea'])) {
  echo SCM\Support\PublicTaskAccess::reference((int) $_GET['enlace_tarea']);
  exit;
}
if (isset($_GET['e'])) {
  // Encuesta pública real (public/encuesta.php). ?e=prueba crea una y abre su enlace firmado.
  session_write_close();
  $db->pdo()->exec(Tests\Fixtures\CommercialCallsDatabase::SURVEYS);
  if ($_GET['e'] === 'prueba') {
    $db->insert('wp_scm_surveys', ['panel' => 'comercial', 'momento' => 'cierre', 'id_registro' => 901, 'numero' => '901', 'audiencia' => 'cliente', 'id_empleado' => '101', 'fecha' => time() - 900, 'estado' => 'enviada', 'interno' => json_encode(['resultado' => 'otra', 'motivo' => 'precio', 'pausa' => '', 'texto' => 'Arrendó con otra inmobiliaria · Recibió una mejor oferta económica', 'alertas' => 1]), 'enviada_en' => time() - 60, 'vence' => time() + 86400]);
    header('Location: ?e=' . SCM\Surveys\SurveyAccess::reference((int) $db->lastInsertId(), time() + 86400));
    exit;
  }
  (new SCM\Surveys\SurveyPage($db, 'comercial', new SCM\Support\FileRateLimiter(sys_get_temp_dir() . '/scm-calls-limits-' . getmypid()), static function (array $survey): void {}, SCM_BASE_URL . '/assets/css/public-survey.css', ''))->handle($_GET, $_POST, (string) $_SERVER['REQUEST_METHOD'], '127.0.0.1');
  exit;
}
if (isset($_GET['t'])) {
  // Vista pública real (public/tarea.php) sobre la base de prueba.
  session_write_close();
  $limiter = new SCM\Support\FileRateLimiter(sys_get_temp_dir() . '/scm-calls-limits-' . getmypid());
  (new SCM\Http\Controller\PublicTaskPageController($db, $settings, $limiter, 'http://127.0.0.1:8774/tests/Fixtures/commercial-calls.php'))->handle($_GET, $_POST, (string) $_SERVER['REQUEST_METHOD'], '127.0.0.1', $_FILES, (int) ($_SERVER['CONTENT_LENGTH'] ?? 0));
  exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  session_write_close();
  $calls = static fn(): SCM\Http\Controller\CommercialCallsApiController => new SCM\Http\Controller\CommercialCallsApiController($db, $settings, $csrf, $config);
  (new SCM\Http\Api\CommercialActionRouter(new SCM\Http\Controller\CommercialApiController($db, $settings, $csrf, $config), null, null, null, null, $calls))->dispatch((string) ($_POST['action'] ?? ''), $_POST);
  exit;
}
$policy = new SCM\Commercial\CommercialAccessPolicy($settings, $db, ['13']);
// ?ventana_tarea=ID: la ventana real de la tarea, para probar Registrar gestión.
if (isset($_GET['ventana_tarea'])) {
  $task = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [(int) $_GET['ventana_tarea']]);
  // Captación: ?captacion=1 muestra lo que se pide de más al cerrar y al postergar, y un traslado por aceptar.
  $captation = isset($_GET['captacion']) ? ['captation' => [], 'handoff' => ['para' => trim(SCM\Core\Auth::employeeId()), 'para_nombre' => 'Yo', 'de_nombre' => 'Consultor Dos', 'motivo' => 'Cambio de zona']] : [];
  echo SCM\Views\CommercialTicketModalView::render(['ticket' => $task, 'timeline' => []] + $captation, $policy, []);
  exit;
}
// ?tab=seguimiento: Alertas de seguimiento con tres tareas atrasadas (tools/check-commercial-follow-up.cjs).
$followUp = ($_GET['tab'] ?? '') === 'seguimiento';
$quality = ($_GET['tab'] ?? '') === 'calidad';
// ?tab=captaciones_revisar: Captaciones por revisar (tools/check-commercial-captation.cjs). Con abierta=1, la 911 sin cerrar.
$captations = ($_GET['tab'] ?? '') === 'captaciones_revisar';
if ($captations && isset($_GET['abierta'])) $db->update('wp_jet_cct_tickets', ['estado' => 'En proceso', 'estado_comercial' => 'Contactado'], ['_ID' => 911]);
if ($captations && (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_tickets WHERE _ID = 911') === 0) {
  foreach ([[911, 'Captado', 'Cerrado', 'Marta Prueba'], [912, 'Duplicado', 'Cerrado', 'Luis Prueba'], [913, 'Contactado', 'Cerrado', 'Ana Prueba']] as [$id, $commercial, $general, $client]) {
    $db->insert('wp_jet_cct_tickets', ['_ID' => $id, 'fecha' => time() - 5 * 86400, 'fecha_actualizacion' => time() - 2 * 86400, 'tema_ayuda' => 'Captacion', 'estado' => $general, 'estado_comercial' => $commercial, 'solicitante' => $client, 'id_empleado' => '202', 'nombre_empleado' => 'Consultor Dos']);
  }
  $db->insert('wp_jet_cct_inmuebles', ['codigo' => '95001', 'estado' => 'Publico', 'tipo_captacion' => 'Nueva', 'fecha_publicacion' => time() - 3 * 86400]);
  $db->insert('wp_jet_cct_historial_del_ticket', ['id_ticket' => '911', 'respuesta' => 'Su inmueble código <b>95001</b> ha sido publicado en nuestra página web.']);
}
if ($quality) $db->pdo()->exec(Tests\Fixtures\CommercialCallsDatabase::SURVEYS);
if ($followUp) {
  $db->pdo()->exec("CREATE TABLE IF NOT EXISTS wp_scm_followup_incidents (id INTEGER PRIMARY KEY, id_tarea INTEGER, regla TEXT, ciclo TEXT, id_empleado TEXT, nivel INTEGER, estado TEXT, inicio INTEGER, limite INTEGER, abierta_en INTEGER, actualizada_en INTEGER, resuelta_en INTEGER DEFAULT 0, evidencia TEXT DEFAULT '', politica INTEGER, decision TEXT DEFAULT '', decision_nota TEXT DEFAULT '', decision_por TEXT DEFAULT '', decision_en INTEGER DEFAULT 0, UNIQUE (id_tarea, regla, ciclo))");
  // Tarea de venta con inmueble, sin alerta: para probar las ofertas de compra (?ventana_tarea=904).
  if ((int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_tickets WHERE _ID = 904') === 0) {
    $db->insert('wp_jet_cct_tickets', ['_ID' => 904, 'fecha' => time() - 86400, 'tema_ayuda' => 'Venta', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo', 'solicitante' => 'Nora Prueba', 'id_empleado' => '101', 'nombre_empleado' => 'Consultora Uno', 'id_inmueble' => '90001']);
  }
  if ((int) $db->getVar('SELECT COUNT(*) FROM wp_scm_followup_incidents') === 0) {
    $settings->set(SCM\Commercial\FollowUp\FollowUpPolicy::SETTING, ['desde' => time() - 30 * 86400]);
    foreach ([[901, 'gestion', 3, 'Laura Prueba', '101', 'Consultora Uno'], [902, 'cotizacion', 2, 'Pedro Prueba', '202', 'Consultor Dos'], [903, 'seguimiento', 1, 'Marta Prueba', '101', 'Consultora Uno']] as [$id, $rule, $level, $client, $owner, $name]) {
      $db->insert('wp_jet_cct_tickets', ['_ID' => $id, 'fecha' => time() - 3 * 86400, 'tema_ayuda' => 'Arriendo', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo', 'solicitante' => $client, 'id_empleado' => $owner, 'nombre_empleado' => $name, 'tipo_inmueble' => 'Apartamento', 'destinacion' => 'Vivienda', 'barrio' => 'Belén', 'barrios_pedidos' => 'Belén', 'presupuesto' => '2000000', 'incluye_administracion' => 'Si']);
      $db->insert('wp_scm_followup_incidents', ['id_tarea' => $id, 'regla' => $rule, 'ciclo' => 'creacion', 'id_empleado' => $owner, 'nivel' => $level, 'estado' => 'abierta', 'inicio' => time() - 3 * 86400, 'limite' => time() - 2 * 86400, 'abierta_en' => time(), 'actualizada_en' => time(), 'politica' => 1]);
    }
  }
}
$html = SCM\Views\CommercialDashboardView::render([
  'bucket' => $followUp ? 'seguimiento' : ($quality ? 'calidad' : ($captations ? 'captaciones_revisar' : 'llamadas')),
  'captation_html' => $captations ? SCM\Views\CommercialCaptationReviewView::page($_GET, $db, $settings, $policy, SCM_BASE_URL) : '',
  'quality_html' => $quality ? SCM\Views\CommercialQualityView::page($_GET, $db, $policy, SCM_BASE_URL) : '',
  'follow_up_html' => $followUp ? SCM\Views\CommercialFollowUpView::page($_GET, $db, $settings, $policy, SCM_BASE_URL, null, '') : '',
  'policy' => $policy,
  'visible_views' => array_values(array_filter(array_keys(SCM\Commercial\CommercialAccessPolicy::VIEWS), static fn(string $view): bool => $view === 'llamadas' || $policy->canManage())),
  'calls_html' => SCM\Views\CommercialCallsView::page($_GET, new SCM\Commercial\Calls\CommercialCallsService($db, $settings, $policy, $config), $policy),
  'base_url' => SCM_BASE_URL,
  'runtime' => ['ajaxUrl' => SCM_BASE_URL . '/api.php', 'nonce' => 'fixture', 'initialTab' => 'scm-panel-llamadas', 'actions' => SCM\Commercial\CommercialCalendarService::runtimeActions(), 'config' => []],
]);
$self = 'http://127.0.0.1:8774/tests/Fixtures/commercial-calls.php';
echo str_replace(str_replace('/', '\\/', SCM_BASE_URL . '/api.php'), str_replace('/', '\\/', $self), $html);
