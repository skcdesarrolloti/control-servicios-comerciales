<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Reports\CommercialManualReport;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialDashboardView;

final class CommercialManualReportTest extends TestCase
{
  private Database $db;
  private array $previousSession;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE wp_jet_cct_reportes_comerciales (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, fecha INTEGER, tipo_reporte TEXT, observacion TEXT, valor INTEGER, funcionario TEXT, id_empleado TEXT, id_ticket TEXT, id_inmueble TEXT, exportado TEXT, fue_pagado TEXT, fecha_realizado INTEGER)');
    $pdo->exec('CREATE TABLE wp_jet_cct_historial_del_inmueble (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, inmuebles_cotizados TEXT, id_empleado TEXT, id_inmueble TEXT, fecha INTEGER, tipo_reporte TEXT, observacion TEXT, funcionario TEXT, id_ticket TEXT, id_inmueble_data TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, activo TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_tickets (_ID INTEGER PRIMARY KEY)');
    $pdo->exec('CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT)');
    $this->db = new Database($pdo);
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => 1, 'id_empleado' => '2001', 'nombre' => 'Kelly Roqueme', 'activo' => 'Si']);
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => 2, 'id_empleado' => '2002', 'nombre' => 'Retirado', 'activo' => 'No']);
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion' => 'valor_transporte', 'valor' => '4000']);
    $this->db->insert('wp_jet_cct_tickets', ['_ID' => 11593]);
    $this->db->insert('wp_posts', ['ID' => 101517, 'post_type' => 'inmuebles', 'post_status' => 'publish']);
    $this->db->insert('wp_jet_cct_reportes_comerciales', ['tipo_reporte' => 'Captacion', 'valor' => 60000, 'id_empleado' => '2001', 'exportado' => 'No', 'fue_pagado' => 'No']);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  /** Cargo 9 con Consolidado y Mis reportes; las acciones dadas. @param list<string> $actions */
  private function policy(array $actions, array $subviews = ['mis_reportes', 'reportes_consolidado']): CommercialAccessPolicy
  {
    $_SESSION = ['scm_user_cargo' => '9'];
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (funcion TEXT, valor TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_cargos (_ID INTEGER, nombre_cargo TEXT)');
    $statement = $pdo->prepare('INSERT INTO wp_jet_cct_confi_sistema VALUES (?, ?)');
    $statement->execute([Settings::FUNCTION_KEY, json_encode([
      'commercial_permissions' => ['9' => ['views' => ['reportes_comerciales'], 'subviews' => ['reportes_comerciales' => $subviews], 'actions' => $actions]],
      'commercial_admin_cargos' => ['13'],
    ], JSON_THROW_ON_ERROR)]);
    $db = new Database($pdo);
    return new CommercialAccessPolicy(new Settings($db), $db, ['13']);
  }

  /** @return array<string,string> */
  private function input(array $overrides = []): array
  {
    return $overrides + ['id_empleado' => '2001', 'tipo_reporte' => 'Visita', 'fecha' => date('Y-m-d', strtotime('-2 days')), 'valor' => '8.000', 'id_inmueble' => '101517', 'id_ticket' => '11593', 'observacion' => 'Visita al apto con el cliente, pidió cotizar'];
  }

  public function testOptionsListActiveStaffTypesAndTransport(): void
  {
    $options = (new CommercialManualReport($this->db))->options(null);
    self::assertSame([['id' => '2001', 'nombre' => 'Kelly Roqueme']], $options['employees'], 'Solo funcionarios activos.');
    self::assertSame(['Visita', 'Llaves', 'Aviso', 'Otras actividades', 'Captacion'], $options['types']);
    self::assertSame(4000, $options['base']);
  }

  public function testCreatesTheReportForTheEmployeeWithTheCreatorMark(): void
  {
    $result = (new CommercialManualReport($this->db))->create($this->input(), '1007', 'Admin Uno');
    self::assertSame(['valor' => 8000, 'funcionario' => 'Kelly Roqueme'], ['valor' => $result['valor'], 'funcionario' => $result['funcionario']]);
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_reportes_comerciales WHERE _ID = ?', [$result['id']]);
    self::assertSame(['2001', 'Kelly Roqueme', '1007', 'No', 'No', '101517', '11593', 'Visita'], [$row['id_empleado'], $row['funcionario'], $row['cct_author_id'], $row['exportado'], $row['fue_pagado'], $row['id_inmueble'], $row['id_ticket'], $row['tipo_reporte']]);
    self::assertSame('Visita al apto con el cliente, pidió cotizar', (string) $row['observacion'], 'Sin la marca «Reporte manual de»: quién lo creó queda en cct_author_id.');
    self::assertSame(date('Y-m-d', strtotime('-2 days')), date('Y-m-d', (int) $row['fecha']), 'La fecha es la de la actividad.');
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble = ?', ['101517']));
  }

  public function testOtherActivitiesDoNotNeedAProperty(): void
  {
    $result = (new CommercialManualReport($this->db))->create($this->input(['tipo_reporte' => 'Otras actividades', 'id_inmueble' => '', 'id_ticket' => '']), '1007', 'Admin Uno');
    self::assertGreaterThan(0, $result['id']);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble'));
  }

  /** @return array<string,array{0:array<string,string>,1:string}> */
  public static function invalidInputs(): array
  {
    return [
      'funcionario inactivo' => [['id_empleado' => '2002'], 'funcionario'],
      'tipo inventado' => [['tipo_reporte' => 'Bono'], 'tipo de reporte'],
      'fecha futura' => [['fecha' => date('Y-m-d', strtotime('+1 day'))], 'futura'],
      'sin valor' => [['valor' => '0'], 'valor'],
      'solo realizado' => [['observacion' => 'Realizado'], 'Cuenta qué se hizo'],
      'visita sin inmueble' => [['id_inmueble' => ''], 'código del inmueble'],
      'llaves sin inmueble' => [['tipo_reporte' => 'Llaves', 'id_inmueble' => ''], 'reporte de llaves'],
      'inmueble inexistente' => [['id_inmueble' => '999'], 'inmueble 999'],
      'tarea inexistente' => [['id_ticket' => '5'], 'tarea #5'],
    ];
  }

  /** @dataProvider invalidInputs */
  #[\PHPUnit\Framework\Attributes\DataProvider('invalidInputs')]
  public function testRejectsInvalidReports(array $overrides, string $message): void
  {
    try {
      (new CommercialManualReport($this->db))->create($this->input($overrides), '1007', 'Admin Uno');
      self::fail('Debió rechazarse.');
    } catch (\DomainException $error) {
      self::assertStringContainsString($message, $error->getMessage());
    }
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_reportes_comerciales'), 'Nada inválido se guarda.');
  }

  public function testManualReportPermissionIsOptInAndShowsTheButton(): void
  {
    self::assertContains('reportes_crear_manual', CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertArrayHasKey('reportes_crear_manual', CommercialAccessPolicy::ACTIONS);
    $with = $this->policy(['reportes_crear_manual']);
    self::assertTrue($with->canAct('reportes_crear_manual'));
    self::assertStringContainsString('data-report-manual', CommercialDashboardView::renderReportsPage('reportes_consolidado', $with));
    self::assertStringNotContainsString('data-report-manual', CommercialDashboardView::renderReportsPage('mis_reportes', $with), 'Solo en el Consolidado.');
    $without = $this->policy([]);
    self::assertFalse($without->canAct('reportes_crear_manual'), 'Es opcional: no llega sin marcarlo.');
    self::assertStringNotContainsString('data-report-manual', CommercialDashboardView::renderReportsPage('reportes_consolidado', $without));
  }

  public function testReportsMenuGroupsEverySubviewAndKeepsMyReportsApart(): void
  {
    $grouped = array_merge(CommercialDashboardView::REPORT_STANDALONE, ...array_map(static fn(array $group): array => $group[3], array_values(CommercialDashboardView::REPORT_GROUPS)));
    self::assertEqualsCanonicalizing(array_keys(CommercialAccessPolicy::SUBVIEWS['reportes_comerciales']), $grouped, 'Cada subpestaña va suelta o en un solo grupo.');
    self::assertSame('Reportes e informes', CommercialAccessPolicy::VIEWS['reportes_comerciales']);
    self::assertSame(['mis_reportes', 'mis_reportes_avisos'], CommercialDashboardView::REPORT_STANDALONE, 'Los dos «Mis» van sueltos.');
    self::assertSame('', CommercialDashboardView::reportGroupOf('mis_reportes_avisos'));
    self::assertSame('avisos', CommercialDashboardView::reportGroupOf('reportes_avisos'));
    // Reportes comerciales y Reportes de avisos son una sola entrada: Cuentas de cobro es pestaña de la página.
    self::assertTrue(CommercialDashboardView::reportGroupIsDirect('comerciales', ['reportes_consolidado', 'cuentas_cobro']));
    self::assertTrue(CommercialDashboardView::reportGroupIsDirect('avisos', ['reportes_avisos']));
    self::assertFalse(CommercialDashboardView::reportGroupIsDirect('informes', ['presupuesto_resultado', 'videos_youtube']));
    self::assertSame('comisiones', CommercialDashboardView::reportGroupOf('comisiones_arriendo'), 'Comisiones de arriendo va sola, no en Informes.');
    self::assertTrue(CommercialDashboardView::reportGroupIsDirect('comisiones', ['comisiones_arriendo']));
    $policy = $this->policy([]);
    self::assertSame(['mis_reportes'], CommercialDashboardView::allowedStandaloneReports($policy));
    self::assertSame(['comerciales' => ['reportes_consolidado']], CommercialDashboardView::allowedReportGroups($policy), 'Solo los grupos con algo permitido.');
  }

  public function testReportPageShowsTheGroupSiblingsAsTabs(): void
  {
    $policy = $this->policy([], ['mis_reportes', 'reportes_consolidado', 'cuentas_cobro']);
    $html = CommercialDashboardView::renderReportsPage('reportes_consolidado', $policy, '/panel/');
    self::assertStringContainsString('data-report-group-tabs', $html);
    self::assertStringContainsString('Reportes comerciales', $html);
    self::assertStringContainsString('tab=cuentas_cobro', $html);
    self::assertStringContainsString('aria-current="page"', $html);
    self::assertStringNotContainsString('tab=mis_reportes', $html, 'Mis reportes no es pestaña del grupo.');
    self::assertStringNotContainsString('data-report-group-tabs', CommercialDashboardView::renderReportsPage('mis_reportes', $policy, '/panel/'), 'Mis reportes va sin pestañas.');
  }

  public function testMobileMenuUsesTheDesktopSections(): void
  {
    $policy = $this->policy([], ['mis_reportes', 'reportes_consolidado', 'cuentas_cobro']);
    $sections = CommercialDashboardView::mobileNavSections(['inicio', 'reportes_comerciales'], '/panel/', $policy, []);
    self::assertSame(['top', 'reportes_comerciales'], array_keys($sections), 'Solo las secciones con algo que abrir.');
    $labels = array_column($sections['reportes_comerciales'][2], 'label');
    self::assertSame(['Mis reportes', 'Reportes comerciales'], $labels, 'Mis reportes suelto y Reportes comerciales como una sola entrada.');
    self::assertStringContainsString('tab=reportes_consolidado', $sections['reportes_comerciales'][2][1]['href']);
    self::assertSame('reportes_comerciales', CommercialDashboardView::mobileSectionOf('reportes_comerciales'));
    self::assertSame('actividades', CommercialDashboardView::mobileSectionOf('cotizaciones'));
  }
}
