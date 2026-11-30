<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\Profile\CommercialBudgetReport;
use SCM\Commercial\Profile\StaffProfileRepository;
use SCM\Core\Database;
use SCM\Http\Api\CommercialActionRouter;
use SCM\Views\CommercialDashboardView;

/** Menú del usuario: Mi perfil, Mis políticas, Mis funciones y Mis presupuestos (solo lo de la persona). */
final class CommercialMySpaceTest extends TestCase
{
  private Database $db;
  private StaffProfileRepository $profiles;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->sqliteCreateFunction('FIND_IN_SET', static fn($needle, $haystack): int => (int) array_search((string) $needle, explode(',', (string) $haystack), true) + (in_array((string) $needle, explode(',', (string) $haystack), true) ? 1 : 0));
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, documento TEXT, id_cargo TEXT, id_sucursal TEXT, pass_others_apss TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_cargos (_ID INTEGER PRIMARY KEY, nombre_cargo TEXT, id_area TEXT, cargos_a_cargo TEXT, mision_cargo TEXT, funcion_principal TEXT, kpis TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_areas_organizacion (_ID INTEGER PRIMARY KEY, nombre TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_sucursales (_ID INTEGER PRIMARY KEY, nombre TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_politicas (_ID INTEGER PRIMARY KEY, titulo TEXT, politica TEXT, id_cargo TEXT, codigo TEXT, version TEXT, estado TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funciones (_ID INTEGER PRIMARY KEY, funcion TEXT, frecuencia TEXT, id_cargo TEXT)');
    $this->db = new Database($pdo);
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => 1, 'id_empleado' => '100', 'nombre' => 'Ana Pérez', 'correo' => 'ana@x.co', 'celular' => '3001234567', 'id_cargo' => '1', 'id_sucursal' => '2', 'pass_others_apss' => 'secreto']);
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => 2, 'id_empleado' => '200', 'nombre' => 'Luis', 'id_cargo' => '6']);
    $this->db->insert('wp_jet_cct_cargos', ['_ID' => 1, 'nombre_cargo' => 'Consultor/a comercial', 'id_area' => '4', 'cargos_a_cargo' => '6', 'mision_cargo' => '<p>Captar inmuebles</p>', 'kpis' => 'Captaciones']);
    $this->db->insert('wp_jet_cct_cargos', ['_ID' => 6, 'nombre_cargo' => 'Asistente', 'id_area' => '4']);
    $this->db->insert('wp_jet_cct_areas_organizacion', ['_ID' => 4, 'nombre' => 'Comercial']);
    $this->db->insert('wp_jet_cct_sucursales', ['_ID' => 2, 'nombre' => 'Bucaramanga']);
    $this->db->insert('wp_jet_cct_politicas', ['_ID' => 10, 'titulo' => 'Atención al cliente', 'politica' => "Responder el mismo día.\n\n<script>x</script>", 'id_cargo' => '1, 6', 'codigo' => 'POL-COM-001', 'version' => '2', 'estado' => 'Vigente']);
    $this->db->insert('wp_jet_cct_politicas', ['_ID' => 11, 'titulo' => 'Borrador', 'politica' => 'x', 'id_cargo' => '1', 'estado' => 'Borrador']);
    $this->db->insert('wp_jet_cct_politicas', ['_ID' => 12, 'titulo' => 'Solo asistentes', 'politica' => '<p>Hola <script>alert(1)</script><strong>ya</strong></p>', 'id_cargo' => '6', 'estado' => 'Vigente']);
    $this->db->insert('wp_jet_cct_funciones', ['_ID' => 20, 'funcion' => 'Captar inmuebles', 'frecuencia' => 'Diaria', 'id_cargo' => '1']);
    $this->db->insert('wp_jet_cct_funciones', ['_ID' => 21, 'funcion' => 'Archivar', 'frecuencia' => 'Semanal', 'id_cargo' => '6']);
    $this->profiles = new StaffProfileRepository($this->db);
  }

  public function testProfileShowsOwnDataCargoProfileAndTeamWithoutCredentials(): void
  {
    $profile = $this->profiles->profile('100');
    self::assertNotNull($profile);
    self::assertSame('Ana Pérez', $profile['funcionario']['nombre']);
    self::assertSame(['Correo', 'Celular', 'Sucursal'], array_column($profile['datos'], 'label'));
    self::assertSame('Bucaramanga', $profile['datos'][2]['value']);
    self::assertSame(['Comercial'], $profile['areas']);
    self::assertSame('Consultor/a comercial', $profile['cargos'][0]['nombre']);
    self::assertSame(['Misión', 'KPIs'], array_column($profile['cargos'][0]['perfil'], 'label'), 'Solo los campos del perfil con texto.');
    self::assertSame('Captar inmuebles', $profile['cargos'][0]['perfil'][0]['text'], 'El perfil sale como texto, sin HTML.');
    self::assertSame(['Asistente'], array_column($profile['equipo'], 'nombre'));
    self::assertStringNotContainsString('secreto', (string) json_encode($profile));
    self::assertNull($this->profiles->profile(''), 'Sin id de empleado no se muestra nada.');
    self::assertNull($this->profiles->profile('999'));
  }

  public function testPoliciesAndFunctionsAreOnlyThoseOfOwnCargo(): void
  {
    $policies = $this->profiles->policies('100');
    self::assertSame([10], array_column($policies, '_ID'), 'Ni borradores ni las de otro cargo (tampoco las de los cargos a cargo).');
    self::assertSame('', $policies[0]['leida']);
    self::assertSame('2', $policies[0]['version']);
    self::assertArrayNotHasKey('politica', $policies[0]);
    self::assertSame(['Captar inmuebles'], array_column($this->profiles->functions('100'), 'funcion'));
    self::assertSame([], $this->profiles->policies(''));
    self::assertSame([], $this->profiles->functions(''));
  }

  public function testPolicyDetailIsSanitizedAndForeignPoliciesAreHidden(): void
  {
    $policy = $this->profiles->policy(10, '100');
    self::assertNotNull($policy);
    self::assertStringStartsWith('<p>Responder el mismo día.</p>', $policy['html']);
    self::assertStringNotContainsString('<script>', $policy['html'], 'El texto plano se escapa.');
    self::assertNull($this->profiles->policy(12, '100'), 'Política de otro cargo.');
    self::assertNull($this->profiles->policy(11, '100'), 'Borrador.');
    $foreign = $this->profiles->policy(12, '200');
    self::assertNotNull($foreign);
    self::assertSame('<p>Hola <strong>ya</strong></p>', $foreign['html']);
  }

  public function testConfirmReadIsPerVersionIdempotentAndOnlyForOwnPolicies(): void
  {
    $first = $this->profiles->confirmRead(10, '100', 'Ana Pérez');
    self::assertSame($first, $this->profiles->confirmRead(10, '100', 'Ana Pérez'), 'Repetir no duplica.');
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_gpo_politica_lecturas'));
    self::assertSame(['2', '100'], array_values(array_map('strval', $this->db->getRow('SELECT version, id_empleado FROM wp_gpo_politica_lecturas') ?? [])));
    self::assertSame($first, $this->profiles->policies('100')[0]['leida']);
    $this->db->update('wp_jet_cct_politicas', ['version' => '3'], ['_ID' => 10]);
    self::assertSame('', $this->profiles->policies('100')[0]['leida'], 'Una versión nueva pide confirmar otra vez.');
    $this->expectException(\DomainException::class);
    $this->profiles->confirmRead(12, '100', 'Ana Pérez');
  }

  public function testBudgetUsesReportesFiguresForTheSessionEmployeeOnly(): void
  {
    $calls = [];
    $fetch = static function (array $requests) use (&$calls): array {
      $out = [];
      foreach ($requests as $index => $request) {
        $calls[] = $request;
        $out[$index] = match ($request['route']) {
          'presupuestos/list' => ['success' => true, 'presupuestos' => [
            ['tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => 1, 'value' => 4],
            ['tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 6],
            ['tipo_presupuesto' => 'Numero de llamadas recibidas en Arriendo', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 10],
            ['tipo_presupuesto' => 'Numero de llamadas recibidas en Captacion', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 10],
            ['tipo_presupuesto' => 'Numero de miembros vinculados', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 2],
          ]],
          'ejecucion/funcionario-mensual' => ['success' => true, 'items' => [['month' => 1, 'ejecutado' => 4], ['month' => 2, 'ejecutado' => 3]]],
          'ejecucion/mensual' => ['success' => true, 'items' => [['month' => 2, 'detalle' => [['month' => 2, 'medio' => 'whatsapp'], ['month' => 2, 'medio' => 'WhatsApp'], ['month' => 2, 'medio' => 'Llamada'], ['month' => 1, 'medio' => 'Llamada']]]]],
          default => null,
        };
      }
      return $out;
    };
    $report = (new CommercialBudgetReport(\Closure::fromCallable($fetch)))->build('100', 2026, 2);
    $byName = array_column($report['activities'], null, 'name');
    self::assertSame(['Captaciones', 'Numero de llamadas recibidas en Captacion', 'Numero de Miembros Vinculados al Fondo PPH'], array_keys($byName), 'Sin las actividades retiradas y con el nombre actual de miembros vinculados.');
    self::assertSame(['target' => 6.0, 'done' => 3.0, 'pct' => 50.0], $byName['Captaciones']['month']);
    self::assertSame(['target' => 10.0, 'done' => 7.0, 'pct' => 70.0], $byName['Captaciones']['accumulated']);
    self::assertSame([['name' => 'Whatsapp', 'total' => 2], ['name' => 'Llamada', 'total' => 1]], $byName['Numero de llamadas recibidas en Captacion']['by_medium']);
    self::assertArrayNotHasKey('by_medium', $byName['Captaciones']);
    self::assertSame(['100'], array_values(array_unique(array_column($calls, 'id_empleado'))), 'Siempre con el id de la persona.');

    $calls = [];
    self::assertSame([], (new CommercialBudgetReport(\Closure::fromCallable($fetch)))->build('', 2026, 2)['activities']);
    self::assertSame([], $calls, 'Sin id no se consulta Reportes (devolvería a todos).');
  }

  public function testUserMenuEntriesAndEndpoints(): void
  {
    self::assertSame(['perfil', 'politicas', 'funciones', 'presupuestos'], array_column(CommercialDashboardView::USER_MENU, 0));
    foreach (CommercialDashboardView::USER_MENU as $entry) {
      self::assertNotSame('', $entry[1], 'Cada entrada lleva ícono.');
      self::assertNotSame('', $entry[3], 'Cada entrada lleva descripción.');
    }
    self::assertSame(['Mis tareas', 'Mi calendario', 'Mis reportes'], array_column(CommercialDashboardView::userQuickLinks(['mis_tickets', 'calendario', 'reportes_comerciales'], null), 'label'));
    self::assertSame([], CommercialDashboardView::userQuickLinks(['inicio'], null));
    self::assertSame(['profile', 'policies', 'policy', 'policyConfirm', 'functions', 'budget'], array_values(CommercialActionRouter::PROFILE_ACTIONS));
    $view = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Views/CommercialDashboardView.php');
    self::assertStringContainsString('commercial-my-space.js', $view);
    self::assertStringContainsString('id="commercial-user-menu"', $view);
  }
}
