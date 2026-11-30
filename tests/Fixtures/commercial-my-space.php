<?php

declare(strict_types=1);

// Menú del usuario (Mi perfil, Mis políticas, Mis funciones, Mis presupuestos) con base SQLite aislada y Reportes
// simulado. Servir el repositorio en 127.0.0.1:8769 y abrir /tests/Fixtures/commercial-my-space.php.
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/tests/bootstrap.php';
require dirname(__DIR__, 2) . '/src/Core/Helpers.php';
require __DIR__ . '/CommercialNotificationsFixture.php';
define('SCM_BASE_URL', 'http://127.0.0.1:8769/public');
define('SCM_VERSION', 'test');
define('SCM_PUBLIC_PATH', dirname(__DIR__, 2) . '/public');

[$db] = Tests\Fixtures\CommercialNotificationsFixture::make(false);
$pdo = $db->pdo();
$pdo->sqliteCreateFunction('FIND_IN_SET', static fn($needle, $haystack): int => in_array((string) $needle, explode(',', (string) $haystack), true) ? 1 : 0);
foreach (['id_area', 'cargos_a_cargo', 'mision_cargo', 'kpis'] as $column) {
  $pdo->exec("ALTER TABLE wp_jet_cct_cargos ADD COLUMN `{$column}` TEXT");
}
$pdo->exec('DELETE FROM wp_jet_cct_cargos WHERE _ID = 9');
$pdo->exec('CREATE TABLE wp_jet_cct_politicas (_ID INTEGER PRIMARY KEY, titulo TEXT, politica TEXT, id_cargo TEXT, codigo TEXT, version TEXT, estado TEXT)');
$pdo->exec('CREATE TABLE wp_jet_cct_funciones (_ID INTEGER PRIMARY KEY, funcion TEXT, frecuencia TEXT, id_cargo TEXT)');
$db->insert('wp_jet_cct_cargos', ['_ID' => 9, 'nombre_cargo' => 'Consultor/a comercial', 'mision_cargo' => 'Captar y promocionar inmuebles.', 'kpis' => "Captaciones del mes\nLlamadas atendidas"]);
$db->insert('wp_jet_cct_politicas', ['_ID' => 1, 'titulo' => 'Atención al cliente', 'politica' => '<p>Responder <strong>el mismo día</strong>.</p><ul><li>Saludo</li><li>Seguimiento</li></ul>', 'id_cargo' => '9', 'codigo' => 'POL-COM-001', 'version' => '1', 'estado' => 'Vigente']);
$db->insert('wp_jet_cct_politicas', ['_ID' => 2, 'titulo' => 'Uso del vehículo', 'politica' => 'Texto plano.', 'id_cargo' => '9', 'codigo' => 'POL-COM-002', 'version' => '1', 'estado' => 'Vigente']);
$db->insert('wp_jet_cct_funciones', ['_ID' => 1, 'funcion' => 'Atender llamadas de captación', 'frecuencia' => 'Diaria', 'id_cargo' => '9']);
$db->insert('wp_jet_cct_funciones', ['_ID' => 2, 'funcion' => 'Reportar captaciones', 'frecuencia' => 'Semanal', 'id_cargo' => '9']);

$csrf = new SCM\Core\Csrf(str_repeat('x', 40));
$_SESSION['scm_csrf']['commercial_nonce'] = 'fixture';
$settings = new SCM\Core\Settings($db, false, 'control_servicios_comerciales_config');
SCM\Core\App::init($db, new SCM\Core\Auth($db), $csrf, $settings);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $budgets = static fn(): SCM\Commercial\Profile\CommercialBudgetReport => new SCM\Commercial\Profile\CommercialBudgetReport(static function (array $requests): array {
    return array_map(static fn(array $request): ?array => match ($request['route']) {
      'presupuestos/list' => ['success' => true, 'presupuestos' => [['tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => (int) $request['year'] === 2026 ? 11 : 1, 'value' => 8], ['tipo_presupuesto' => 'Numero de llamadas recibidas en Captacion', 'tipo_valor' => 'cantidad', 'month' => 11, 'value' => 20]]],
      'ejecucion/funcionario-mensual' => ['success' => true, 'items' => [['month' => 11, 'ejecutado' => 6]]],
      'ejecucion/mensual' => ['success' => true, 'items' => [['month' => 11, 'detalle' => [['month' => 11, 'medio' => 'WhatsApp'], ['month' => 11, 'medio' => 'Llamada']]]]],
      default => null,
    }, $requests);
  });
  $config = ['dashboard_admin_cargos' => ['11']];
  (new SCM\Http\Api\CommercialActionRouter(new SCM\Http\Controller\CommercialApiController($db, $settings, $csrf, $config), null, null, null, null, null, null, null, null, null,
    static fn() => new SCM\Http\Controller\CommercialProfileApiController($db, $csrf, null, $budgets)))->dispatch((string) ($_POST['action'] ?? ''), $_POST);
  exit;
}
$policy = new SCM\Commercial\CommercialAccessPolicy($settings, $db, ['11']);
$html = SCM\Views\CommercialDashboardView::render([
  'bucket' => 'inicio', 'subtab' => 'mine', 'policy' => $policy, 'visible_views' => ['inicio', 'mis_tickets', 'calendario'], 'base_url' => SCM_BASE_URL,
  'runtime' => ['ajaxUrl' => SCM_BASE_URL . '/api.php', 'nonce' => 'fixture', 'actions' => [], 'calendarCategoryIds' => [], 'config' => []],
]);
$self = 'http://127.0.0.1:8769/tests/Fixtures/commercial-my-space.php';
echo str_replace(str_replace('/', '\\/', SCM_BASE_URL . '/api.php'), str_replace('/', '\\/', $self), $html);
