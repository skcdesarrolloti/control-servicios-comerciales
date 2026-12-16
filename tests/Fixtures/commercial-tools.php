<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/tests/bootstrap.php';
require dirname(__DIR__, 2) . '/src/Core/Helpers.php';
require __DIR__ . '/CommercialOwnerContractsDatabase.php';
define('SCM_BASE_URL', 'http://127.0.0.1:8771/public');
define('SCM_PUBLIC_PATH', dirname(__DIR__, 2) . '/public');
define('SCM_VERSION', 'fixture');
define('SCM_APP_SECRET', str_repeat('x', 40));
session_name('commercial_tools_fixture');
session_start();
$_SESSION += ['scm_user_id'=>1,'scm_employee_id'=>'101','scm_user_cargo'=>'9','scm_user'=>'Funcionario de prueba','scm_logged_in'=>true];
$_SESSION['scm_csrf']['commercial_nonce'] = 'fixture';
// ?cargo=8 entra con un cargo que tiene sus herramientas guardadas sin el Generador UTM.
if (isset($_GET['cargo'])) $_SESSION['scm_user_cargo'] = preg_replace('/\D/', '', (string) $_GET['cargo']);
$db = Tests\Fixtures\CommercialOwnerContractsDatabase::create('sqlite:' . dirname(__DIR__, 2) . '/output/commercial-tools.sqlite');
$settings = new SCM\Core\Settings($db, false, 'control_servicios_comerciales_config');
// Tracker de dashboard-marketing (solo lectura) y catálogo del Generador UTM con una campaña.
$db->pdo()->exec('CREATE TABLE IF NOT EXISTS wp_jet_cct_tracker_logs (_ID INTEGER PRIMARY KEY AUTOINCREMENT, camp_slug TEXT, utm_source TEXT, utm_medium TEXT, ip_address TEXT)');
$db->pdo()->exec('CREATE TABLE IF NOT EXISTS wp_jet_cct_tracker_camps (_ID INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT, nombre TEXT)');
if (!$db->getVar('SELECT _ID FROM wp_jet_cct_tracker_logs LIMIT 1')) {
  foreach ([['feria_vivienda', 'instagram', 'whatsapp'], ['Revista Esencia', 'Directo', 'Navegador'], ['Revista Esencia', 'Revista Impresa', 'Volante'], ['general', 'Google', 'cpc']] as [$camp, $source, $medium]) $db->insert('wp_jet_cct_tracker_logs', ['camp_slug'=>$camp,'utm_source'=>$source,'utm_medium'=>$medium,'ip_address'=>'10.0.0.1']);
  $db->insert('wp_jet_cct_tracker_camps', ['slug'=>'feria_vivienda','nombre'=>'Feria de vivienda']);
}
if ($settings->get(SCM\Commercial\Tools\UtmCatalog::SETTING, null) === null) {
  SCM\Commercial\Tools\UtmCatalog::save($settings, ['campanas'=>[['label'=>'Revista Esencia junio','value'=>'esencia-inmobiliaria-edicion-junio-2026']]] + SCM\Commercial\Tools\UtmCatalog::defaults(), 1);
  // ?cargo=7: Inteligencia inmobiliaria con «Actualizar inmueble» (el popup y la herramienta ofrecen Actualizar).
  $settings->set('commercial_permissions', ['8'=>['views'=>['herramientas'],'subviews'=>['herramientas'=>['simulador_ingreso_neto','ganancia_ocasional','calculadora_mercado','calculadora_aseo']],'actions'=>[]],'7'=>['views'=>['herramientas','inmuebles'],'subviews'=>['herramientas'=>['calculadora_rentabilidad','mapa_barrios']],'actions'=>['inmueble_actualizar','ver_ticket']]]);
}
// Inteligencia inmobiliaria: inmuebles públicos con y sin avalúo catastral (sin propietario: no entran al simulador).
$inmuebleColumns = array_column($db->getResults('PRAGMA table_info(wp_jet_cct_inmuebles)'), 'name');
foreach (['tipo_inmueble', 'barrio', 'id_funcionario', 'funcionario', 'precio_venta', 'fecha_actualizacion', 'fecha_publicacion', 'cct_modified', 'latitud', 'longitud', 'destinacion', 'area_construida', 'area_privada', 'area_terreno', 'pertenece_copropiedad'] as $column) {
  if (!in_array($column, $inmuebleColumns, true)) $db->pdo()->exec('ALTER TABLE wp_jet_cct_inmuebles ADD COLUMN ' . $column . ' TEXT');
}
// El avalúo va en la meta avaluo-catastral del post del inmueble, como en producción.
$db->pdo()->exec('CREATE TABLE IF NOT EXISTS wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
if (!$db->getVar("SELECT _ID FROM wp_jet_cct_inmuebles WHERE codigo = '960'")) {
  foreach ([['960', 'Arriendo', '129200000', '1100000', '', '101'], ['961', 'Venta', '129200000', '', '180000000', '102'], ['962', 'Arriendo', '', '2000000', '', '101'], ['963', 'Venta', '', '', '250000000', '102']] as [$code, $business, $cadastral, $rent, $sale, $employee]) {
    $db->insert('wp_jet_cct_inmuebles', ['codigo' => $code, 'direccion' => 'Calle ' . $code, 'estado' => 'Publico', 'tipo_negocio' => $business, 'tipo_inmueble' => 'Apartamento', 'barrio' => 'Manga', 'precio_arriendo' => $rent, 'precio_venta' => $sale, 'id_funcionario' => $employee, 'funcionario' => $employee === '101' ? 'Funcionario de prueba' : 'Otra Consultora', 'fecha_actualizacion' => (string) mktime(10, 0, 0, 11, 20, 2026)]);
    if ($cadastral !== '') $db->insert('wp_postmeta', ['post_id' => (int) $code, 'meta_key' => SCM\Commercial\Tools\RentabilityCalculator::APPRAISAL_META, 'meta_value' => $cadastral]);
  }
  // Mapa de barrios: 961 con coordenadas en Bocagrande; los demás, por el nombre del barrio (Manga).
  $db->update('wp_jet_cct_inmuebles', ['latitud' => '10.4001421', 'longitud' => '-75.5568492', 'barrio' => 'Bocagrande'], ['codigo' => '961']);
  // Mapa de cobertura › Ubicar: un arrendado de la persona sin coordenadas y con un barrio que no está en el mapa.
  $db->insert('wp_jet_cct_inmuebles', ['codigo' => '964', 'direccion' => 'Calle 964', 'estado' => 'Arrendado', 'tipo_negocio' => 'Arriendo', 'tipo_inmueble' => 'Casa', 'barrio' => 'Barrio Inventado', 'precio_arriendo' => '1500000', 'id_funcionario' => '101', 'funcionario' => 'Funcionario de prueba']);
  // Mapa de cobertura › Barrio: otro sin ubicación cuyo barrio está en el catálogo (La Plazuela, con ruta y coordenadas).
  $db->insert('wp_jet_cct_inmuebles', ['codigo' => '965', 'direccion' => 'Calle 965', 'estado' => 'Arrendado', 'tipo_negocio' => 'Arriendo', 'tipo_inmueble' => 'Apartamento', 'barrio' => 'La Plazuela', 'precio_arriendo' => '1300000', 'id_funcionario' => '101', 'funcionario' => 'Funcionario de prueba']);
  $db->insert('wp_jet_cct_contratos_arrendamiento', ['contrato' => 'C-964', 'inmueble' => '964', 'id_inmueble' => '964', 'estado' => 'Entregado', 'valor_canon' => '1500000']);
  $db->insert('wp_jet_cct_contratos_arrendamiento', ['contrato' => 'C-965', 'inmueble' => '965', 'id_inmueble' => '965', 'estado' => 'Entregado', 'valor_canon' => '1300000']);
  // Valor por m² y destinación (960: $ 1.100.000 en 55 m² = $ 20.000 por m²).
  foreach (['960' => ['Vivienda', '55'], '961' => ['Vivienda', '90'], '962' => ['Comercio', '100'], '963' => ['Vivienda', '120']] as $code => [$use, $area]) $db->update('wp_jet_cct_inmuebles', ['destinacion' => $use, 'area_construida' => $area], ['codigo' => (string) $code]);
}
$db->pdo()->exec('CREATE TABLE IF NOT EXISTS wp_jet_cct_barrios (_ID INTEGER PRIMARY KEY AUTOINCREMENT, barrio TEXT, ciudad TEXT, departamento TEXT, pais TEXT, ruta_asignada TEXT, latitud TEXT, longitud TEXT, codigo_postal TEXT)');
// El catálogo de barrios ya viene con El Poblado (PrecaptacionDatabase); se suman dos de Cartagena.
if (!$db->getVar("SELECT COUNT(*) FROM wp_jet_cct_barrios WHERE barrio = 'La Plazuela'")) {
  $db->pdo()->exec("INSERT INTO wp_jet_cct_barrios (barrio, ciudad, pais, ruta_asignada, latitud, longitud, codigo_postal) VALUES ('La Plazuela', 'Cartagena', 'Colombia', '9', '10.3890811', '-75.4781153', '130027'), ('Manga', 'Cartagena', 'Colombia', '4', '10.4123', '-75.5345', '130001')");
}
$db->pdo()->exec('CREATE TABLE IF NOT EXISTS wp_jet_cct_historial_del_inmueble (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, id_empleado TEXT, id_inmueble TEXT, fecha INTEGER, tipo_reporte TEXT, observacion TEXT, funcionario TEXT)');
$csrf = new SCM\Core\Csrf(str_repeat('x', 40));
SCM\Core\App::init($db, new SCM\Core\Auth($db), $csrf, $settings);
$policy = new SCM\Commercial\CommercialAccessPolicy($settings, $db, ['11']);
$config = ['base_url'=>SCM_BASE_URL,'dashboard_admin_cargos'=>['11']];
$service = new SCM\Commercial\CommercialOwnerPreapprovalService($db, $policy);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  header('Content-Type: application/json');
  if (($_POST['action'] ?? '') === 'commercial_tickets_filter') {
    SCM\Http\Response\JsonResponse::success(['html'=>SCM\Views\CommercialToolsView::render($tool = (string) (SCM\Commercial\CommercialAccessPolicy::normalizeToolTab($_POST)['herramienta'] ?? ''), $service, SCM_BASE_URL, SCM\Views\CommercialToolsView::context($tool, $policy, $db, $settings, $_POST)),'tab'=>'herramientas']);
  }
  try {
    $controller = new SCM\Http\Controller\CommercialApiController($db, $settings, $csrf, $config);
    (new SCM\Http\Api\CommercialActionRouter($controller))->dispatch((string) ($_POST['action'] ?? ''), $_POST);
  } catch (Throwable $exception) { http_response_code(500); echo json_encode(['success'=>false,'data'=>['message'=>$exception->getMessage()]]); }
  exit;
}
$tool = (string) (SCM\Commercial\CommercialAccessPolicy::normalizeToolTab($_GET + ['tab'=>'simulador_ingreso_neto'])['herramienta'] ?? '');
echo SCM\Views\CommercialDashboardView::render([
  'bucket'=>'herramientas','policy'=>$policy,'visible_views'=>['herramientas'],'tools_service'=>$service,'tools_view'=>$tool,'tools_context'=>SCM\Views\CommercialToolsView::context($tool, $policy, $db, $settings, $_GET),'base_url'=>SCM_BASE_URL,
  'runtime'=>['ajaxUrl'=>'http://127.0.0.1:8771/tests/Fixtures/commercial-tools.php','nonce'=>'fixture','initialTab'=>'scm-panel-herramientas'],
]);
