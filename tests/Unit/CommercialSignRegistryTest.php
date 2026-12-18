<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Signs\CommercialSignRegistry;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialSignRegistryView;

require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';

/** Actividades comerciales › Registros › Avisos y Mi portafolio › Mis avisos (avisos nuevos y retoques registrados). */
final class CommercialSignRegistryTest extends TestCase
{
  private Database $db;
  private array $previous;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_user_id' => 1, 'scm_employee_id' => '101', 'scm_user_cargo' => '9'];
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_retoques (_ID INTEGER PRIMARY KEY, tipo_aviso TEXT, fecha TEXT, creador TEXT, id_empleado TEXT, id_inmueble TEXT, id_ticket TEXT, barrio TEXT, ruta TEXT, punto_referencia TEXT, tipo_inmueble TEXT, categoria TEXT, pego_aviso TEXT, razon TEXT, fotos TEXT, cct_created TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)');
    $this->db = new Database($pdo);
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => 1, 'id_empleado' => '101', 'nombre' => 'Laura Consultora']);
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => 2, 'id_empleado' => '202', 'nombre' => 'Pedro Avisos']);
    $day = static fn(string $date): string => (string) strtotime($date . ' 10:00:00');
    foreach ([
      [1, 'Nuevo', '101', '900', '55', 'Manga', '8', 'Si', '', '2026-12-01'],
      [2, 'Retoque', '101', '900', '', 'Manga', '8', 'No', 'Arrendado', '2026-12-05'],
      [3, 'Retoque', '202', '901', '', 'Crespo', '3', 'Si', '', '2026-12-10'],
      [4, 'Nuevo', '202', '902', '77', 'Bocagrande', '1', 'Si', '', '2026-12-12'],
    ] as [$id, $type, $employee, $code, $task, $barrio, $ruta, $pego, $razon, $date]) {
      $this->db->insert('wp_jet_cct_retoques', ['_ID' => $id, 'tipo_aviso' => $type, 'fecha' => $day($date), 'creador' => $employee === '101' ? 'Laura Consultora' : 'Pedro Avisos',
        'id_empleado' => $employee, 'id_inmueble' => $code, 'id_ticket' => $task, 'barrio' => $barrio, 'ruta' => $ruta, 'punto_referencia' => 'Frente al parque',
        'tipo_inmueble' => 'Casa', 'categoria' => 'Arriendo', 'pego_aviso' => $pego, 'razon' => $razon, 'fotos' => 'https://panel.test/a.jpg,https://panel.test/b.jpg']);
    }
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previous;
  }

  public function testTeamListingFiltersAndCountsByType(): void
  {
    $registry = new CommercialSignRegistry($this->db);
    $all = $registry->listing([], null);
    self::assertSame(4, $all['total']);
    self::assertSame([4, 3, 2, 1], array_column($all['rows'], 'id'), 'Los más recientes primero.');
    self::assertSame(['Nuevo' => 2, 'Retoque' => 2], $all['counts']);
    self::assertSame(2, $all['rows'][0]['fotos']);

    $retouches = $registry->listing(['av_tipo' => 'Retoque'], null);
    self::assertSame([3, 2], array_column($retouches['rows'], 'id'));
    self::assertSame(['Nuevo' => 2, 'Retoque' => 2], $retouches['counts'], 'Las píldoras cuentan sin el filtro de tipo.');
    self::assertSame([2], array_column($registry->listing(['av_pego' => 'No'], null)['rows'], 'id'));
    self::assertSame([2, 1], array_column($registry->listing(['av_codigo' => '#900'], null)['rows'], 'id'));
    self::assertSame([3], array_column($registry->listing(['av_barrio' => 'Crespo'], null)['rows'], 'id'));
    self::assertSame([4, 3], array_column($registry->listing(['av_empleado' => '202'], null)['rows'], 'id'));
    self::assertSame([3, 2], array_column($registry->listing(['av_desde' => '2026-12-05', 'av_hasta' => '2026-12-10'], null)['rows'], 'id'));
    self::assertSame([4], array_column($registry->listing(['av_q' => '77'], null)['rows'], 'id'), 'Busca por tarea.');
    self::assertSame(['101' => 'Laura Consultora', '202' => 'Pedro Avisos'], $registry->employees());
  }

  public function testPersonalListingIsExactByEmployeeId(): void
  {
    $registry = new CommercialSignRegistry($this->db);
    $mine = $registry->listing(['av_empleado' => '202'], '101');
    self::assertSame([2, 1], array_column($mine['rows'], 'id'), 'Lo suyo, sin poder pedir lo de otro.');
    self::assertSame(['Nuevo' => 1, 'Retoque' => 1], $mine['counts']);
    self::assertSame(0, $registry->listing([], '')['total'], 'Si no se sabe quién es, nada.');
    self::assertNotNull($registry->find(1, '101'));
    self::assertNull($registry->find(3, '101'), 'No abre avisos de otro.');
    self::assertNull($registry->find(1, ''));
    self::assertNotNull($registry->find(3, null));
  }

  public function testViewShowsMineOrTheTeamByScope(): void
  {
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion' => 'control_servicios_comerciales_config', 'valor' => json_encode(['commercial_permissions' => ['9' => ['views' => ['avisos'], 'actions' => ['ver_ticket'], 'scope_all' => ['avisos']]]])]);
    $policy = new CommercialAccessPolicy($settings, $this->db, ['11']);
    self::assertTrue(CommercialSignRegistryView::requested(['vista' => 'registro']));

    $team = CommercialSignRegistryView::page(['tab' => 'avisos', 'vista' => 'registro'], $this->db, $policy, 'https://panel.test/public');
    self::assertStringContainsString('<h1 class="text-xl sm:text-2xl font-bold text-on-surface">Avisos</h1>', $team);
    self::assertStringContainsString('data-commercial-registry-sign="3"', $team);
    self::assertStringContainsString('name="av_empleado"', $team);
    self::assertStringContainsString('data-commercial-open-case="77"', $team);
    self::assertStringContainsString('data-commercial-property-detail="902"', $team);

    $mine = CommercialSignRegistryView::page(['tab' => 'avisos', 'vista' => 'registro', 'portafolio' => '1'], $this->db, $policy, 'https://panel.test/public');
    self::assertStringContainsString('Mis avisos', $mine);
    self::assertStringContainsString('data-commercial-registry-sign="1"', $mine);
    self::assertStringNotContainsString('data-commercial-registry-sign="3"', $mine);
    self::assertStringNotContainsString('name="av_empleado"', $mine);
    self::assertStringContainsString('name="portafolio" value="1"', $mine, 'Filtrar no sale de Mi portafolio.');

    $empty = CommercialSignRegistryView::page(['tab' => 'avisos', 'vista' => 'registro', 'av_codigo' => '123'], $this->db, $policy, 'https://panel.test/public');
    self::assertStringContainsString('No hay avisos con estos filtros', $empty);
  }

  public function testMenuOffersMyAvisosAndTheTeamListingOnlyWithTeamScope(): void
  {
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Views/CommercialDashboardView.php');
    self::assertStringContainsString("'label' => 'Mis avisos'", $source);
    self::assertStringContainsString("in_array('avisos', \$teamRecordViews, true)", $source);
    self::assertStringContainsString("'commercial_sign_registry_view' => 'signRegistryView'", (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Api/CommercialActionRouter.php'));
  }
}
