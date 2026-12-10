<?php

declare(strict_types=1);

// Menú del usuario (Mi perfil, Mis políticas, Mis funciones, Mis ejecuciones y presupuestos) con base SQLite aislada y
// Reportes simulado. Servir el repositorio en 127.0.0.1:8769 y abrir /tests/Fixtures/commercial-my-space.php;
// con ?gerencia=1 entra el administrador a Reportes › Presupuesto y resultado.
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/tests/bootstrap.php';
require dirname(__DIR__, 2) . '/src/Core/Helpers.php';
require __DIR__ . '/CommercialNotificationsFixture.php';
define('SCM_BASE_URL', 'http://127.0.0.1:8769/public');
define('SCM_VERSION', 'test');
define('SCM_PUBLIC_PATH', dirname(__DIR__, 2) . '/public');

$gerencia = ($_GET['gerencia'] ?? '') === '1';
[$db] = Tests\Fixtures\CommercialNotificationsFixture::make($gerencia);
$pdo = $db->pdo();
$pdo->sqliteCreateFunction('FIND_IN_SET', static fn($needle, $haystack): int => in_array((string) $needle, explode(',', (string) $haystack), true) ? 1 : 0);
// Con ?gerencia=1 se dibuja también el modal de Permisos, que usa CONCAT de MySQL.
$pdo->sqliteCreateFunction('CONCAT', static fn(...$parts): string => implode('', array_map('strval', $parts)));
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
  // Metas de todo el año por funcionario; la ejecución varía por mes para que se vean los colores.
  $rows = static function (string $id): array {
    $out = [];
    foreach (['Captaciones' => ['cantidad', 8], 'Numero de llamadas recibidas en Captacion' => ['cantidad', 20], 'Oferta inmobiliaria' => ['cantidad', 50], 'Valor de arriendos captados' => ['valor', 12000000]] as $type => [$valueType, $value]) {
      for ($m = 1; $m <= 12; $m++) {
        $out[] = ['id_empleado' => $id, 'tipo_presupuesto' => $type, 'tipo_valor' => $valueType, 'month' => $m, 'value' => $id === '901' ? $value / 2 : $value];
      }
    }
    return $out;
  };
  $items = static fn(float $scale): array => array_map(static fn(int $m): array => ['month' => $m, 'ejecutado' => round((($m * 7) % 11 + 3) * $scale), 'detalle' => $m === 11 ? [['month' => 11, 'medio' => 'WhatsApp'], ['month' => 11, 'medio' => 'Llamada']] : []], range(1, 11));
  $budgets = static fn(): SCM\Commercial\Profile\CommercialBudgetReport => new SCM\Commercial\Profile\CommercialBudgetReport(static function (array $requests) use ($rows, $items): array {
    return array_map(static function (array $request) use ($rows, $items): ?array {
      $type = (string) ($request['tipo'] ?? '');
      $scale = str_contains($type, 'Valor') ? 1000000 : (str_contains($type, 'llamadas') ? 2 : 1);
      return match ($request['route']) {
        'presupuestos/list' => ['success' => true, 'presupuestos' => isset($request['id_empleado']) ? $rows((string) $request['id_empleado']) : array_merge($rows('900'), $rows('901'))],
        'ejecucion/funcionario-mensual' => ['success' => true, 'items' => $items($scale)],
        'ejecucion/snapshot-mes' => ['success' => true, 'ejecutado' => 40 + (int) $request['mes']],
        'ejecucion/mensual' => ['success' => true, 'items' => str_contains($type, 'Oferta') ? array_map(static fn(int $m): array => ['month' => $m, 'ejecutado' => 80 + $m], range(1, 11)) : $items($scale * 2)],
        default => null,
      };
    }, $requests);
  });
  $config = ['dashboard_admin_cargos' => ['11']];
  $cache = new SCM\Commercial\Profile\BudgetReportCache(sys_get_temp_dir() . '/scm-fixture-presupuestos', 60);
  (new SCM\Http\Api\CommercialActionRouter(new SCM\Http\Controller\CommercialApiController($db, $settings, $csrf, $config), null, null, null,
    static fn() => new SCM\Http\Controller\CommercialReportsApiController($db, $settings, $csrf, $config, $budgets, $cache), null, null, null, null, null,
    static fn() => new SCM\Http\Controller\CommercialProfileApiController($db, $csrf, null, $budgets)))->dispatch((string) ($_POST['action'] ?? ''), $_POST);
  exit;
}
$policy = new SCM\Commercial\CommercialAccessPolicy($settings, $db, ['11']);
$html = SCM\Views\CommercialDashboardView::render([
  'bucket' => $gerencia ? 'reportes_comerciales' : 'inicio', 'subtab' => 'mine', 'report_sub' => 'presupuesto_resultado', 'policy' => $policy,
  'visible_views' => $gerencia ? ['inicio', 'mis_tickets', 'calendario', 'reportes_comerciales'] : ['inicio', 'mis_tickets', 'calendario'], 'base_url' => SCM_BASE_URL,
  'runtime' => ['ajaxUrl' => SCM_BASE_URL . '/api.php', 'nonce' => 'fixture', 'actions' => [], 'calendarCategoryIds' => [], 'config' => []],
]);
$self = 'http://127.0.0.1:8769/tests/Fixtures/commercial-my-space.php' . ($gerencia ? '?gerencia=1' : '');
echo str_replace(str_replace('/', '\\/', SCM_BASE_URL . '/api.php'), str_replace('/', '\\/', $self), $html);
