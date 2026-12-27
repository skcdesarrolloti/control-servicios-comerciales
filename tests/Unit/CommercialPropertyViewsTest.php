<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Views\CommercialDashboardView;
use Tests\Fixtures\CommercialNotificationsFixture;

/** Cada subpestaña de Inmuebles es una vista propia, no la misma pantalla con otro filtro. */
final class CommercialPropertyViewsTest extends TestCase
{
  private const TITLES = [
    'publicos' => 'Inmuebles públicos',
    'pendientes' => 'Pendientes por publicar',
    'negocio_desistido' => 'Negocio desistido',
    'adelantados' => 'Códigos adelantados',
    'solicitudes_propietario' => 'Solicitudes del propietario',
    'avisos_propietario' => 'Avisos a propietarios',
    'ventas_revisar' => 'Ventas por revisar',
    'datos_tipo' => 'Lotes y datos por completar',
    'calidad_captacion' => 'Calidad de la captación',
    'precios_atipicos' => 'Precios atípicos por m²',
    'no_publicos' => 'Inmuebles no públicos',
    'todos' => 'Todos los inmuebles',
    'destacados' => 'Inmuebles destacados',
    'mis_solicitudes' => 'Mis solicitudes de destacado',
    'mis_inmuebles' => 'Mis inmuebles',
  ];

  private array $previousSession;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialNotificationsFixture.php';
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  private function page(string $subtab, $policy, int $total = 2): string
  {
    $options = ['funcionarios' => [['id' => '900', 'name' => 'Ana Pérez']]];
    return CommercialDashboardView::renderPropertiesPage(['rows' => [], 'total' => $total, 'pagination' => []], ['property_subtab' => $subtab], $options, $policy, 'http://x');
  }

  public function testEveryPolicySubviewIsAView(): void
  {
    self::assertSame(array_keys(CommercialAccessPolicy::SUBVIEWS['inmuebles']), array_keys(self::TITLES));
  }

  public function testEachViewShowsOnlyItsOwnTitleAndCount(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    foreach (self::TITLES as $subtab => $title) {
      $html = $this->page($subtab, $policy);
      self::assertStringContainsString('data-commercial-property-view="' . $subtab . '"', $html);
      self::assertMatchesRegularExpression('#<h1[^>]*>' . preg_quote($title, '#') . '</h1>#u', $html);
      self::assertStringNotContainsString('Gestión de Portafolio', $html);
      self::assertStringNotContainsString('Total inventario', $html, 'Sin tarjetas globales.');
      self::assertStringNotContainsString('data-commercial-property-subtab=', $html, 'Sin la fila de pestañas: se navega desde el menú.');
      self::assertStringNotContainsString('Sub-pestaña actual', $html);
    }
    self::assertStringContainsString('2 inmuebles', $this->page('mis_inmuebles', $policy));
    self::assertStringNotContainsString(' inmuebles' . "\n", $this->page('mis_solicitudes', $policy), 'Solicitudes no cuenta inmuebles.');
  }

  public function testMyPropertiesHasNoEmployeeFilter(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    self::assertStringContainsString('name="id_funcionario"', $this->page('publicos', $policy));
    self::assertStringNotContainsString('name="id_funcionario"', $this->page('mis_inmuebles', $policy));
  }

  public function testWithoutTeamScopeTheEmployeeFilterShowsOnlyWhereEveryPropertyIsListed(): void
  {
    [, $policy] = CommercialNotificationsFixture::make();
    self::assertFalse($policy->canSeeAll('inmuebles'));
    foreach (['publicos', 'pendientes', 'no_publicos'] as $subtab) {
      self::assertStringContainsString('name="id_funcionario"', $this->page($subtab, $policy), $subtab);
    }
    foreach (['negocio_desistido', 'adelantados', 'destacados', 'todos', 'mis_inmuebles'] as $subtab) {
      self::assertStringNotContainsString('name="id_funcionario"', $this->page($subtab, $policy), $subtab);
    }
  }

  public function testAnEmployeeInTheUrlDoesNotEmptyMyProperties(): void
  {
    [$db] = CommercialNotificationsFixture::make(true);
    $where = new \ReflectionMethod(CommercialPropertiesRepository::class, 'buildWhereClauses');
    $repository = new CommercialPropertiesRepository($db);

    [, $mine] = $where->invoke($repository, ['property_subtab' => 'mis_inmuebles', 'id_funcionario' => '900'], true);
    [, $public] = $where->invoke($repository, ['property_subtab' => 'publicos', 'id_funcionario' => '900'], true);

    self::assertNotContains('900', $mine);
    self::assertContains('900', $public);
  }

  public function testFeaturedViewOnlyOffersPortalFilters(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    $featured = $this->page('destacados', $policy);
    self::assertStringContainsString('Destacado en: todos los portales', $featured);
    self::assertStringNotContainsString('value="no_destacados"', $featured);
    self::assertStringContainsString('value="no_destacados"', $this->page('publicos', $policy));
  }

  public function testHighlightFiltersOfferEveryProductAndPendingRequests(): void
  {
    [$db, $policy] = CommercialNotificationsFixture::make(true);
    $featured = $this->page('destacados', $policy);
    foreach (CommercialPropertiesRepository::PORTALS as $key => $portal) {
      self::assertStringContainsString('value="producto_' . $key . '"', $featured);
    }
    self::assertStringContainsString('value="solicitud_pendiente"', $featured);

    $where = new \ReflectionMethod(CommercialPropertiesRepository::class, 'buildWhereClauses');
    $repository = new CommercialPropertiesRepository($db);
    [$gold] = $where->invoke($repository, ['property_subtab' => 'publicos', 'destacado' => 'producto_finca_raiz_gold'], true);
    self::assertContains("i.`finca_raiz_gold` = 'Si'", $gold);
    [$pending] = $where->invoke($repository, ['property_subtab' => 'publicos', 'destacado' => 'solicitud_pendiente'], true);
    self::assertNotEmpty(array_filter($pending, static fn(string $clause): bool => str_contains($clause, 'skc_destacado_solicitudes')));
    [$base] = $where->invoke($repository, ['property_subtab' => 'publicos'], true);
    [$unknown] = $where->invoke($repository, ['property_subtab' => 'publicos', 'destacado' => 'producto_`x'], true);
    self::assertSame($base, $unknown, 'Un producto que no existe no llega al SQL.');
  }

  public function testVideoFilterFindsPropertiesWithoutYouTubeLink(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    $page = $this->page('publicos', $policy);
    self::assertStringContainsString('name="video"', $page);
    self::assertStringContainsString('value="sin_video"', $page);

    // Con enlace en la columna, en el postmeta (formulario de Multimedia o estudio de video) o en ninguno.
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles (codigo TEXT, video TEXT)');
    $pdo->exec('CREATE TABLE wp_postmeta (post_id TEXT, meta_key TEXT, meta_value TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_inmuebles VALUES ('1', 'https://youtube.com/shorts/a'), ('2', ''), ('3', NULL), ('4', ' ')");
    $pdo->exec("INSERT INTO wp_postmeta VALUES ('2', 'video_del_inmueble', 'https://youtube.com/shorts/b'), ('4', 'video_del_inmueble', ''), ('3', 'otro', 'x')");
    $db = new \SCM\Core\Database($pdo);
    $where = new \ReflectionMethod(CommercialPropertiesRepository::class, 'buildWhereClauses');
    $codes = function (string $video) use ($db, $where): array {
      [$clauses] = $where->invoke(new CommercialPropertiesRepository($db), ['property_subtab' => 'todos', 'video' => $video], true);
      $clause = array_values(array_filter($clauses, static fn(string $c): bool => str_contains($c, 'video_del_inmueble')));
      self::assertCount(1, $clause);
      return array_column($db->getResults('SELECT i.codigo FROM wp_jet_cct_inmuebles i WHERE ' . $clause[0] . ' ORDER BY i.codigo'), 'codigo');
    };
    self::assertSame(['3', '4'], $codes('sin_video'));
    self::assertSame(['1', '2'], $codes('con_video'));
  }

  public function testMyRequestsShowQuotasAndFilterByStateAndPortal(): void
  {
    $quotas = ['finca_raiz_gold' => ['label' => 'Finca Raíz · Destacado Gold', 'assigned' => 3, 'used' => 1, 'pending' => 1, 'available' => 1]];
    $requests = [
      ['id' => 1, 'codigo_inmueble' => '10', 'inmueble_id' => 10, 'portal' => 'finca_raiz_gold', 'estado' => 'pendiente'],
      ['id' => 2, 'codigo_inmueble' => '11', 'inmueble_id' => 11, 'portal' => 'proppit_promocionados', 'estado' => 'destacado'],
    ];
    $render = static fn(array $filters): string => CommercialDashboardView::renderUserHighlightRequests(['user_quotas' => $quotas, 'user_requests' => $requests], 'http://x', null, $filters);
    $all = $render([]);
    self::assertMatchesRegularExpression('#Tus cupos: <strong>3</strong>.*Asignados: <strong>2</strong>.*Sin asignar: <strong>1</strong>#s', $all);
    self::assertStringContainsString('data-highlight-request-states', $all);
    self::assertSame(2, substr_count($all, 'data-commercial-property-detail='));
    $pending = $render(['estado_solicitud' => 'pendiente']);
    self::assertSame(1, substr_count($pending, 'data-commercial-property-detail='));
    self::assertStringContainsString('data-commercial-property-detail="10"', $pending);
    $proppit = $render(['portal' => 'proppit_promocionados']);
    self::assertStringContainsString('data-commercial-property-detail="11"', $proppit);
    self::assertStringNotContainsString('data-commercial-property-detail="10"', $proppit);
    $gone = CommercialDashboardView::renderUserHighlightRequests(['user_quotas' => [], 'user_requests' => [['id' => 3, 'codigo_inmueble' => '68317', 'portal' => 'mercado_libre_destacados', 'estado' => 'destacado']]], 'http://x');
    self::assertStringContainsString('Inmueble no encontrado en el inventario', $gone);
    self::assertStringNotContainsString('data-commercial-property-detail=', $gone, 'Sin el inmueble no hay ficha que abrir.');
    self::assertStringContainsString('>Por activar</span>', $all);
    self::assertStringContainsString('No hay solicitudes con estos filtros.', $render(['portal' => 'finca_raiz_gold', 'estado_solicitud' => 'destacado']));
  }

  public function testHomeRemindsUnusedQuotasEveryVisit(): void
  {
    $quotas = [
      'finca_raiz_gold' => ['label' => 'Finca Raíz · Destacado Gold', 'assigned' => 3, 'used' => 1, 'pending' => 0, 'available' => 2],
      'proppit_promocionados' => ['label' => 'Proppit', 'assigned' => 1, 'used' => 1, 'pending' => 0, 'available' => 0],
    ];
    $html = CommercialDashboardView::renderHighlightQuotaReminder($quotas, 'http://x');
    self::assertStringContainsString('data-commercial-advisory-modal="highlight_quotas" data-auto-open="1"', $html, 'Se abre solo en cada visita a Inicio.');
    self::assertStringContainsString('Tienes cupos sin asignar', $html);
    self::assertStringContainsString('2 de 3 sin asignar', $html);
    self::assertStringNotContainsString('Proppit', $html, 'Solo lista los portales con cupos libres.');
    self::assertStringContainsString('destacado=no_destacados', html_entity_decode($html));
    $quotas['finca_raiz_gold']['available'] = 0;
    $used = CommercialDashboardView::renderHighlightQuotaReminder($quotas, 'http://x');
    self::assertStringContainsString('data-auto-open="0"', $used, 'Sin cupos libres no se abre solo, pero se puede abrir con su botón.');
    self::assertStringContainsString('Ya asignaste todos tus cupos', $used);
    $none = array_map(static fn(array $q): array => ['assigned' => 0, 'used' => 0, 'available' => 0] + $q, $quotas);
    self::assertStringContainsString('No tienes cupos de destacados asignados', CommercialDashboardView::renderHighlightQuotaReminder($none, 'http://x'));
    self::assertSame('', CommercialDashboardView::renderHighlightQuotaReminder([], 'http://x'), 'Sin permiso de destacar no hay aviso.');
  }

  public function testPortalLinkOnlyBelongsToThePublicView(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    self::assertStringContainsString('Ver Portal Web', $this->page('publicos', $policy));
    self::assertStringNotContainsString('Ver Portal Web', $this->page('mis_inmuebles', $policy));
  }

  public function testMyPropertiesHaveAFeaturedPill(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    $result = ['rows' => [], 'total' => 3, 'pagination' => [], 'status_counts' => ['Publico' => 2, 'Vendido' => 1], 'featured_count' => 1];
    $html = CommercialDashboardView::renderPropertiesPage($result, ['property_subtab' => 'mis_inmuebles'], [], $policy, 'http://x');
    self::assertMatchesRegularExpression('/href="[^"]*property_subtab=mis_inmuebles[^"]*destacado=destacados[^"]*"[^>]*data-commercial-property-featured/', $html);
    self::assertMatchesRegularExpression('/data-commercial-property-featured\s+class[^>]*>\s*<span[^>]*>star<\/span>\s*<span>Destacados<\/span>\s*<span[^>]*>1<\/span>/', $html);
    $featured = CommercialDashboardView::renderPropertiesPage($result, ['property_subtab' => 'mis_inmuebles', 'destacado' => 'destacados'], [], $policy, 'http://x');
    self::assertStringContainsString('data-commercial-property-featured aria-current="true"', $featured, 'Con el filtro de destacados se marca su píldora.');
    self::assertDoesNotMatchRegularExpression('/aria-current="true" class[^>]*>\s*<span>Todos<\/span>/', $featured, 'Y no la de Todos.');
  }

  public function testMobileMenuListsTheViewsTheCargoCanOpen(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    $html = CommercialDashboardView::renderTabs(['inicio', 'inmuebles'], 'inicio', [], [], 'http://x', [], $policy);
    $mobile = substr($html, (int) strpos($html, 'data-commercial-dropdown-menu="mobile"'));
    foreach (array_diff_key(self::TITLES, ['mis_inmuebles' => true, 'datos_tipo' => true, 'calidad_captacion' => true]) as $title) {
      self::assertStringContainsString('>' . $title . '</span>', $mobile);
    }
    self::assertStringNotContainsString('datos_tipo', $html, 'En prueba no sale en el menú de los demás.');
    self::assertSame(1, substr_count($mobile, 'property_subtab=mis_inmuebles"'), 'Mis inmuebles sale una vez, en Mi portafolio.');
    self::assertMatchesRegularExpression('#property_subtab=mis_inmuebles&amp;destacado=destacados">\s*<span[^>]*>star</span>\s*<span[^>]*>Mis destacados</span>#', $mobile, 'Mi portafolio lleva a Mis inmuebles con el filtro de destacados.');

    $_SESSION['scm_user_cargo'] = '9';
    $_SESSION['scm_employee_id'] = '900';
    $own = CommercialDashboardView::renderTabs(['inicio', 'inmuebles'], 'inicio', [], [], 'http://x', [], $policy);
    self::assertStringContainsString('>Mis inmuebles destacados</span>', substr($own, (int) strpos($own, 'data-commercial-dropdown-menu="mobile"')));
    self::assertSame(1, substr_count(substr($own, 0, (int) strpos($own, 'data-commercial-dropdown-menu="mobile"')), 'Mis inmuebles destacados</span>'), 'Sin todo el equipo no se repite: la vista Destacados ya es la personal.');
  }

  /** Inventario de dos funcionarios: 999 (administrador de la sesión) y 900 (consultora). */
  private function inventory(): array
  {
    [$db, $policy] = CommercialNotificationsFixture::make(true);
    $pdo = $db->pdo();
    foreach (['estado', 'codigo', 'tipo_inmueble', 'promocion_premium', 'destacado', 'mercado_libre_destacado', 'ciencuadras_destacado', 'ciencuadras_ascendido', 'finca_raiz_silver', 'finca_raiz_gold', 'finca_raiz_black', 'proppit_promocionado'] as $column) {
      $pdo->exec("ALTER TABLE wp_jet_cct_inmuebles ADD COLUMN `{$column}` TEXT");
    }
    $pdo->exec("DELETE FROM wp_jet_cct_inmuebles");
    foreach ([['999', 'Publico', 'No'], ['999', 'En borrador', 'No'], ['999', 'Arrendado', 'Si'], ['900', 'Publico', 'Si'], ['900', 'Publico', 'No'], ['900', 'En borrador', 'No'], ['900', 'Arrendado', 'No']] as [$employee, $status, $featured]) {
      $db->insert('wp_jet_cct_inmuebles', ['id_funcionario' => $employee, 'estado' => $status, 'destacado' => $featured, 'tipo_inmueble' => 'Casa']);
    }
    $pdo->exec('CREATE TABLE wp_skc_destacado_solicitudes (solicitado_por_id TEXT, estado TEXT)');
    $db->insert('wp_skc_destacado_solicitudes', ['solicitado_por_id' => '999', 'estado' => 'pendiente']);
    $db->insert('wp_skc_destacado_solicitudes', ['solicitado_por_id' => '999', 'estado' => 'destacado']);
    $db->insert('wp_skc_destacado_solicitudes', ['solicitado_por_id' => '900', 'estado' => 'pendiente']);
    return [$db, $policy];
  }

  public function testEveryMenuCountIsWhatItsViewOpens(): void
  {
    [$db] = $this->inventory();
    $repository = new CommercialPropertiesRepository($db);
    $where = new \ReflectionMethod(CommercialPropertiesRepository::class, 'buildWhereClauses');
    $viewTotal = static function (string $subtab, bool $canSeeAll) use ($db, $repository, $where): int {
      [$clauses, $args] = $where->invoke($repository, ['property_subtab' => $subtab], $canSeeAll);
      return (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles i' . ($clauses !== [] ? ' WHERE ' . implode(' AND ', $clauses) : ''), $args);
    };

    foreach ([['13', '999', true], ['9', '900', false]] as [$cargo, $employee, $canSeeAll]) {
      $_SESSION['scm_user_cargo'] = $cargo;
      $_SESSION['scm_employee_id'] = $employee;
      $counts = $repository->menuCounts($canSeeAll);
      foreach (['publicos', 'pendientes', 'adelantados', 'no_publicos', 'destacados', 'mis_inmuebles', 'todos'] as $subtab) {
        self::assertSame($viewTotal($subtab, $canSeeAll), $counts["inmuebles.{$subtab}"], "{$subtab} para el empleado {$employee}");
      }
    }
  }

  public function testMenuCountsRespectTheScopeOfTheCargo(): void
  {
    [$db] = $this->inventory();
    $repository = new CommercialPropertiesRepository($db);

    $admin = $repository->menuCounts(true);
    self::assertSame([3, 2, 2, 2, 3, 1], [$admin['inmuebles.publicos'], $admin['inmuebles.pendientes'], $admin['inmuebles.no_publicos'], $admin['inmuebles.destacados'], $admin['inmuebles.mis_inmuebles'], $admin['inmuebles.mis_solicitudes']]);

    $_SESSION['scm_employee_id'] = '900';
    $own = $repository->menuCounts(false);
    self::assertSame(1, $own['inmuebles.destacados'], 'Sin alcance de equipo solo cuenta sus destacados.');
    self::assertSame(4, $own['inmuebles.mis_inmuebles']);
    self::assertSame(3, $own['inmuebles.publicos'], 'Públicos es todo el inventario para cualquier cargo.');
  }

  public function testMenuShowsTheCountsOfEachView(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    $counts = ['inmuebles.publicos' => 1940, 'inmuebles.pendientes' => 39, 'inmuebles.no_publicos' => 1896, 'inmuebles.destacados' => 107, 'inmuebles.mis_solicitudes' => 5, 'inmuebles.mis_inmuebles' => 2, 'inmuebles.mis_destacados' => 7];
    $html = CommercialDashboardView::renderTabs(array_keys(CommercialAccessPolicy::VIEWS), 'inicio', [], $counts, 'http://x', [], $policy);
    $menu = substr($html, (int) strpos($html, 'data-commercial-dropdown-menu="inmuebles"'));
    foreach (['1,940', '39', '1,896', '107', '5', '2'] as $count) {
      self::assertStringContainsString('font-semibold">' . $count . '</span>', $menu);
    }
    self::assertStringNotContainsString('>Portal</span>', $menu);
    self::assertMatchesRegularExpression('#data-commercial-my-featured[^>]*destacado=destacados[^>]*>.*?Mis inmuebles destacados</span>\s*</span>\s*<span[^>]*>7</span>#su', $menu, 'Con todo el equipo, Mis inmuebles destacados va aparte con su conteo.');
    $portfolio = substr($html, (int) strpos($html, 'data-commercial-menu-section="portafolio"'), 3000);
    self::assertMatchesRegularExpression('#Mis inmuebles</span>\s*</span>\s*<span[^>]*>2</span>#u', $portfolio);
  }

  public function testMenuKeepsWorkingWhenTheCountsCannotBeCalculated(): void
  {
    [$db, $policy] = CommercialNotificationsFixture::make(true);
    // Precios atípicos vive en su propia tabla del panel: su conteo sale aunque la de inmuebles falle.
    self::assertSame(['inmuebles.precios_atipicos' => 0], @(new CommercialPropertiesRepository($db))->menuCounts(true), 'La tabla no tiene las columnas: no debe tumbar el panel.');

    $html = CommercialDashboardView::renderTabs(array_keys(CommercialAccessPolicy::VIEWS), 'inicio', [], [], 'http://x', [], $policy);
    self::assertStringContainsString('>Portal</span>', $html);
  }

  public function testMyStatusCountsAreOnlyMineFromPublicToClosed(): void
  {
    [$db] = $this->inventory();
    $db->insert('wp_jet_cct_inmuebles', ['id_funcionario' => '999', 'estado' => 'Publico', 'destacado' => 'No']);
    $db->insert('wp_jet_cct_inmuebles', ['id_funcionario' => '999', 'estado' => ' Vendido ', 'destacado' => 'No']);
    $repository = new CommercialPropertiesRepository($db);
    $expected = ['Publico' => 2, 'En borrador' => 1, 'Arrendado' => 1, 'Vendido' => 1];

    self::assertSame($expected, $repository->myStatusCounts([], true));
    self::assertSame($expected, $repository->myStatusCounts([], false), 'Es de la persona para cualquier cargo.');
    self::assertSame($expected, $repository->myStatusCounts(['estado' => 'Arrendado'], true), 'El estado elegido no cambia los conteos de las pestañas.');
  }

  public function testAdvanceCodesHaveTheirOwnViewAndTabInMyProperties(): void
  {
    [$db] = $this->inventory();
    // Códigos adelantados: en borrador y sin la información del inmueble (sin tipo). Uno de la sesión (999) y uno de 900.
    $db->insert('wp_jet_cct_inmuebles', ['id_funcionario' => '999', 'estado' => 'En borrador', 'destacado' => 'No', 'codigo' => '501', 'tipo_inmueble' => '']);
    $db->insert('wp_jet_cct_inmuebles', ['id_funcionario' => '900', 'estado' => 'En borrador', 'destacado' => 'No', 'codigo' => '502']);
    $repository = new CommercialPropertiesRepository($db);

    self::assertSame(2, $repository->menuCounts(true)['inmuebles.adelantados']);
    self::assertSame(1, $repository->menuCounts(false)['inmuebles.adelantados'], 'Sin alcance de equipo, solo los suyos.');
    $where = new \ReflectionMethod(CommercialPropertiesRepository::class, 'buildWhereClauses');
    $codes = static function (array $filters, bool $canSeeAll) use ($db, $repository, $where): array {
      [$clauses, $args] = $where->invoke($repository, $filters, $canSeeAll);
      return array_map('strval', $db->getCol('SELECT i.codigo FROM wp_jet_cct_inmuebles i WHERE ' . implode(' AND ', $clauses) . ' ORDER BY i.codigo', $args));
    };
    self::assertSame(['501', '502'], $codes(['property_subtab' => 'adelantados'], true));
    self::assertSame(['501'], $codes(['property_subtab' => 'adelantados'], false));

    // Mis inmuebles: su propia pestaña, sin repetirlos en En borrador.
    self::assertSame(['Publico' => 1, 'En borrador' => 1, 'Adelantados' => 1, 'Arrendado' => 1], $repository->myStatusCounts([], true));
    self::assertSame(['501'], $codes(['property_subtab' => 'mis_inmuebles', 'estado' => 'Adelantados'], true));
    self::assertCount(1, $codes(['property_subtab' => 'mis_inmuebles', 'estado' => 'En borrador'], true));
    self::assertNotContains('501', $codes(['property_subtab' => 'mis_inmuebles', 'estado' => 'En borrador'], true));
  }

  public function testAdvanceCodeCardOffersToContinueTheEntryTheSignAndToDiscardIt(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    $row = ['_ID' => 7, 'codigo' => '501', 'estado' => 'En borrador', 'tipo_inmueble' => '', 'id_ticket' => '44', 'id_funcionario' => '999', 'cct_created' => '2026-12-01 10:00:00', 'aviso_nuevo' => 0];
    $card = CommercialDashboardView::renderPropertyCards([$row], $policy, 'adelantados');
    self::assertStringContainsString('data-commercial-advance-note', $card);
    self::assertStringContainsString('data-commercial-property-advance="property" data-ticket-pk="44"', $card);
    self::assertStringContainsString('data-commercial-property-advance="sign" data-ticket-pk="44"', $card);
    self::assertStringContainsString('data-commercial-property-discard="501"', $card);
    self::assertStringNotContainsString('data-commercial-property-operation="publicar"', $card, 'Sin su información no se publica.');

    $signed = CommercialDashboardView::renderPropertyCards([['aviso_nuevo' => 9] + $row], $policy, 'adelantados');
    self::assertStringNotContainsString('data-commercial-property-advance="sign"', $signed, 'Una tarea lleva un solo aviso nuevo.');
    self::assertStringContainsString('Aviso nuevo registrado', $signed);

    $entered = CommercialDashboardView::renderPropertyCards([['tipo_inmueble' => 'Casa'] + $row], $policy, 'pendientes');
    self::assertStringContainsString('data-commercial-property-discard="501" data-property-entered="1"', $entered, 'Con su información se elimina como inmueble.');
    self::assertStringNotContainsString('data-commercial-advance-note', $entered);
    foreach ([['fecha_publicacion' => '2026-10-01'], ['negocio_desistido_estudio' => 3], ['estado' => 'Publico'], ['estado' => 'Por publicar']] as $change) {
      self::assertStringNotContainsString('data-commercial-property-discard', CommercialDashboardView::renderPropertyCards([$change + ['tipo_inmueble' => 'Casa'] + $row], $policy, 'pendientes'), json_encode($change));
    }
    self::assertContains('inmueble_eliminar', CommercialAccessPolicy::OPT_IN_ACTIONS);
  }

  public function testHomeOpensOnePopupPerPendingPropertyList(): void
  {
    [$db, $policy] = $this->inventory();
    $db->pdo()->exec('ALTER TABLE wp_jet_cct_inmuebles ADD COLUMN barrio TEXT');
    $columns = array_column($db->getResults('PRAGMA table_info(wp_jet_cct_inmuebles)'), 'name');
    if (!in_array('funcionario', $columns, true)) $db->pdo()->exec('ALTER TABLE wp_jet_cct_inmuebles ADD COLUMN funcionario TEXT');
    $reviews = new \SCM\Commercial\PriceReview\PriceReviewRepository($db);
    $reviews->insert(['codigo' => '777', 'tipo' => 'Casa', 'nombre_consultor' => 'Ana', 'variacion' => 22.5, 'datos' => '{}']);

    // Sin las tablas de estudios ni de solicitudes, los otros dos popups salen igual.
    $pending = @(new \SCM\Commercial\CommercialHomePropertyPending($db, $policy))->all();
    self::assertSame(['pendientes', 'precios_atipicos'], array_keys($pending));
    self::assertSame((new CommercialPropertiesRepository($db))->menuCounts(true)['inmuebles.pendientes'], $pending['pendientes']['total'], 'El mismo número del menú.');
    self::assertTrue($pending['pendientes']['team']);
    self::assertCount(1, (new CommercialPropertiesRepository($db))->homePending('pendientes', false), 'Sin alcance de equipo, solo los suyos.');

    $html = \SCM\Views\CommercialHomePropertyPendingView::render($pending, 'http://x');
    self::assertStringContainsString('data-commercial-advisory-modal="inmuebles_pendientes" data-auto-open="1"', $html);
    self::assertStringContainsString('property_subtab=precios_atipicos', $html);
    self::assertStringContainsString('data-commercial-property-detail="777"', $html);
    self::assertStringNotContainsString('inmuebles_negocio_desistido', $html, 'Sin pendientes no hay popup.');
    $mine = \SCM\Views\CommercialHomePropertyPendingView::render(['pendientes' => ['team' => false, 'employee' => '900'] + $pending['pendientes']], 'http://x');
    self::assertStringContainsString('property_subtab=pendientes&amp;id_funcionario=900', $mine);
    self::assertStringNotContainsString('data-home-pending-people', $mine);
  }

  public function testMyPropertiesAreSeparatedByStatus(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    $counts = ['Publico' => 1, 'En cierre' => 1];
    $page = static fn(array $filters): string => CommercialDashboardView::renderPropertiesPage(['rows' => [], 'total' => 2, 'status_counts' => $counts, 'pagination' => []], ['property_subtab' => 'mis_inmuebles'] + $filters, [], $policy, 'http://x');

    $all = $page([]);
    self::assertStringContainsString('data-commercial-property-states', $all);
    foreach (['Todos', 'Público', 'En cierre'] as $label) {
      self::assertStringContainsString('<span>' . $label . '</span>', $all);
    }
    self::assertStringContainsString('estado=En+cierre', html_entity_decode($all));
    self::assertMatchesRegularExpression('#aria-current="true"[^>]*>\s*<span>Todos</span>#u', $all);
    self::assertStringNotContainsString('type="hidden" name="estado"', $all);
    $states = substr($all, (int) strpos($all, 'data-commercial-property-states'), 1500);
    self::assertStringNotContainsString('data-commercial-tab', $states, 'setActiveTab pisaría el aria-current de las pestañas de estado.');

    $closing = $page(['estado' => 'En cierre']);
    self::assertMatchesRegularExpression('#aria-current="true"[^>]*>\s*<span>En cierre</span>#u', $closing);
    self::assertStringContainsString('type="hidden" name="estado" value="En cierre"', $closing, 'Filtrar no pierde la pestaña de estado.');
  }

  public function testOnlyMyPropertiesAreSeparatedByStatus(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    $html = CommercialDashboardView::renderPropertiesPage(['rows' => [], 'total' => 2, 'status_counts' => ['Publico' => 2], 'pagination' => []], ['property_subtab' => 'publicos'], [], $policy, 'http://x');
    self::assertStringNotContainsString('data-commercial-property-states', $html);
    self::assertStringNotContainsString('data-commercial-property-states', $this->page('mis_inmuebles', $policy), 'Sin inmuebles no hay pestañas vacías.');
  }

  public function testMenuHasNoLinkToAViewThatDoesNotExist(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    $html = CommercialDashboardView::renderTabs(array_keys(CommercialAccessPolicy::VIEWS), 'inicio', [], [], 'http://x', [], $policy);
    preg_match_all('/property_subtab=([a-z_]+)/', $html, $links);
    self::assertSame([], array_values(array_diff(array_unique($links[1]), array_keys(CommercialAccessPolicy::SUBVIEWS['inmuebles']))));
  }

  /** El filtro y el orden (SQL) dicen lo mismo que PropertyUpdateState::evaluate, la regla de Actualizaciones y cotizaciones. */
  public function testUpdateFilterAndSortFollowTheSameRuleAsTheUpdatesControl(): void
  {
    $pdo = new \PDO('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static fn($value = null): ?int => $value === null ? null : (int) strtotime((string) $value));
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY, codigo TEXT, estado TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, fecha_actualizacion INTEGER, fecha_publicacion INTEGER, cct_modified TEXT, cct_created TEXT)');
    $db = new \SCM\Core\Database($pdo);
    $limits = \SCM\Commercial\CommercialSettingsService::propertyUpdateLimits(null);
    $day = 86400; $now = time();
    $id = 0;
    foreach (['Arriendo' => 'arriendo', 'Venta' => 'venta', 'Arriendo/Venta' => 'arriendo_venta'] as $type => $key) {
      foreach ([0, $limits[$key]['alerta'] - 1, $limits[$key]['alerta'], $limits[$key]['vencido'] - 1, $limits[$key]['vencido'], $limits[$key]['vencido'] + 40] as $days) {
        $db->insert('wp_jet_cct_inmuebles', ['_ID' => ++$id, 'codigo' => (string) $id, 'estado' => 'Publico', 'tipo_inmueble' => 'Casa', 'tipo_negocio' => $type, 'fecha_actualizacion' => $now - $days * $day - 60]);
      }
    }
    // Sin fecha de actualización cuenta la de publicación y, si tampoco, la del registro; sin ninguna, 0 días.
    $db->insert('wp_jet_cct_inmuebles', ['_ID' => 50, 'codigo' => '50', 'estado' => 'Publico', 'tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Arriendo', 'fecha_actualizacion' => 0, 'fecha_publicacion' => $now - 900 * $day]);
    $db->insert('wp_jet_cct_inmuebles', ['_ID' => 51, 'codigo' => '51', 'estado' => 'Publico', 'tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Arriendo', 'cct_modified' => date('Y-m-d H:i:s', $now - 5 * $day)]);
    $db->insert('wp_jet_cct_inmuebles', ['_ID' => 52, 'codigo' => '52', 'estado' => 'Publico', 'tipo_inmueble' => 'Casa', 'tipo_negocio' => null]);
    $db->insert('wp_jet_cct_inmuebles', ['_ID' => 60, 'codigo' => '60', 'estado' => 'Arrendado', 'tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Arriendo', 'fecha_actualizacion' => $now - 2000 * $day]);

    $repository = new CommercialPropertiesRepository($db);
    $build = new \ReflectionMethod($repository, 'buildWhereClauses');
    $rows = $db->getResults('SELECT * FROM wp_jet_cct_inmuebles');
    $seen = [];
    foreach (array_keys(\SCM\Commercial\PropertyUpdateState::FILTERS) as $status) {
      [$where, $args] = $build->invoke($repository, ['property_subtab' => 'todos', 'actualizacion' => $status], true);
      $found = array_map('intval', $db->getCol('SELECT i._ID FROM wp_jet_cct_inmuebles i WHERE ' . implode(' AND ', $where) . ' ORDER BY i._ID', $args));
      $expected = array_values(array_map(static fn(array $row): int => (int) $row['_ID'], array_filter($rows, static fn(array $row): bool => $row['estado'] === 'Publico' && \SCM\Commercial\PropertyUpdateState::evaluate($row, $limits)['status'] === $status)));
      self::assertNotSame([], $found);
      self::assertSame($expected, $found, $status);
      $seen = array_merge($seen, $found);
    }
    self::assertCount(count($rows) - 1, $seen, 'Cada público cae en un solo estado y el arrendado en ninguno.');

    [$base] = $build->invoke($repository, ['property_subtab' => 'publicos'], true);
    self::assertSame($base, $build->invoke($repository, ['property_subtab' => 'publicos', 'actualizacion' => "x' OR 1=1"], true)[0], 'Un estado que no existe no llega al SQL.');

    $order = static fn(string $sort): array => array_map('intval', $db->getCol('SELECT i._ID FROM wp_jet_cct_inmuebles i ORDER BY ' . CommercialPropertiesRepository::orderSql(['orden' => $sort], $limits)));
    $due = $order('vencidos');
    self::assertSame(50, $due[0], 'Primero el más vencido.');
    self::assertSame([52, 60], array_slice($due, -2), 'Al final el que no tiene fecha y el que no es público.');
    $margin = [];
    foreach ($rows as $row) $margin[(int) $row['_ID']] = (static fn(array $state): int => $state['max'] - $state['days'])(\SCM\Commercial\PropertyUpdateState::evaluate($row, $limits));
    $sorted = array_map(static fn(int $key): int => $margin[$key], array_slice($due, 0, -2));
    $check = $sorted; sort($check);
    self::assertSame($check, $sorted, 'Del más pasado de su plazo al que más le falta.');
    self::assertSame(52, $order('actualizado_desc')[count($rows) - 1]);
    self::assertSame(60, $order('actualizado_desc')[count($rows) - 2]);
  }

  public function testCardsShowTheLastUpdateAndItsState(): void
  {
    [$db, $policy] = CommercialNotificationsFixture::make(true);
    $attach = new \ReflectionMethod(CommercialPropertiesRepository::class, 'attachUpdateState');
    $card = static fn(array $row): string => CommercialDashboardView::renderPropertyCards($attach->invoke(new CommercialPropertiesRepository($db), [$row + ['_ID' => 1, 'codigo' => '900', 'tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Arriendo']]), $policy);
    $limit = \SCM\Commercial\CommercialSettingsService::propertyUpdateLimits(null)['arriendo'];
    $ago = static fn(int $days): int => time() - $days * 86400 - 60;

    $late = $card(['estado' => 'Publico', 'fecha_actualizacion' => $ago($limit['vencido'] + 12)]);
    self::assertStringContainsString('Vencido hace 12 días', $late);
    self::assertStringContainsString('Última actualización <b class="text-on-surface">' . date('Y-m-d', $ago($limit['vencido'] + 12)), $late);
    self::assertStringContainsString('Vence en 1 día<', $card(['estado' => 'Publico', 'fecha_actualizacion' => $ago($limit['vencido'] - 1)]));
    self::assertStringContainsString('Al día', $card(['estado' => 'Publico', 'fecha_actualizacion' => $ago(1)]));
    self::assertStringContainsString('Publicado, sin actualizar desde', $card(['estado' => 'Publico', 'fecha_publicacion' => $ago(1)]));
    $rented = $card(['estado' => 'Arrendado', 'fecha_actualizacion' => $ago(900)]);
    self::assertStringContainsString('Última actualización', $rented);
    self::assertStringNotContainsString('Vencido', $rented, 'El plazo solo aplica a los públicos.');
    self::assertStringNotContainsString('data-commercial-property-updated', $card(['estado' => 'Publico']));
  }

  public function testUpdateFilterShowsWhereThereArePublicProperties(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    foreach (['publicos', 'destacados', 'todos', 'mis_inmuebles'] as $subtab) self::assertStringContainsString('name="actualizacion"', $this->page($subtab, $policy), $subtab);
    foreach (['pendientes', 'no_publicos', 'negocio_desistido', 'adelantados'] as $subtab) self::assertStringNotContainsString('name="actualizacion"', $this->page($subtab, $policy), $subtab);
    $html = CommercialDashboardView::renderPropertiesPage(['rows' => [], 'total' => 2, 'pagination' => []], ['property_subtab' => 'mis_inmuebles', 'actualizacion' => 'vencido'], [], $policy, 'http://x');
    self::assertStringContainsString('<option value="vencido" selected>', $html);
  }

  public function testEveryViewOffersSortingAndKeepsTheChosenOne(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    foreach (['publicos', 'mis_inmuebles'] as $subtab) {
      $html = $this->page($subtab, $policy);
      self::assertStringContainsString('name="orden"', $html);
      foreach (\SCM\Commercial\CommercialPropertiesRepository::SORTS as $label) {
        self::assertStringContainsString(esc_html('Ordenar: ' . $label), $html);
      }
    }
    $html = CommercialDashboardView::renderPropertiesPage(['rows' => [], 'total' => 2, 'pagination' => []], ['property_subtab' => 'publicos', 'orden' => 'precio_asc'], [], $policy, 'http://x');
    self::assertMatchesRegularExpression('/<option value="precio_asc" selected>/', $html);
  }

  public function testEveryCardButtonExplainsWhatItDoes(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    $row = ['_ID' => 1, 'codigo' => '84016', 'estado' => 'Publico', 'tipo_negocio' => 'Arriendo', 'id_funcionario' => '900', 'funcionario_nombre' => 'Ana Pérez'];
    $html = CommercialDashboardView::renderPropertiesPage(['rows' => [$row], 'total' => 1, 'pagination' => []], ['property_subtab' => 'publicos'], [], $policy, 'http://x');
    preg_match('/Pie de Tarjeta.*?<\/article>/s', $html, $footer);
    self::assertNotEmpty($footer);
    preg_match_all('/<button\b[^>]*>/', $footer[0], $buttons);
    self::assertGreaterThan(1, count($buttons[0]));
    foreach ($buttons[0] as $button) {
      self::assertMatchesRegularExpression('/data-scm-tip="[^"]+" data-scm-tip-detail="[^"]+"/', $button);
      self::assertStringNotContainsString(' title=', $button, 'Sin title: el del navegador saldría encima del tooltip.');
    }
  }
  public function testAllPropertiesShowsEveryStatusAndFiltersByOne(): void
  {
    [$db] = $this->inventory();
    $repository = new CommercialPropertiesRepository($db);
    $all = $repository->myStatusCounts(['property_subtab' => 'todos'], true);
    self::assertSame((int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles'), array_sum($all), 'Todos los inmuebles cuenta todo el inventario.');
    self::assertSame('Publico', array_key_first($all), 'Lo público va primero.');
    self::assertSame($all, $repository->myStatusCounts(['property_subtab' => 'todos', 'estado' => 'Arrendado'], true));

    [, $policy] = CommercialNotificationsFixture::make(true);
    $html = CommercialDashboardView::renderPropertiesPage(['rows' => [], 'total' => 3, 'status_counts' => ['Publico' => 2, 'Arrendado' => 1], 'pagination' => []], ['property_subtab' => 'todos', 'estado' => 'Arrendado'], [], $policy, 'http://x');
    self::assertStringContainsString('data-commercial-property-states', $html);
    self::assertStringContainsString('property_subtab=todos', html_entity_decode($html));
    self::assertStringContainsString('type="hidden" name="estado" value="Arrendado"', $html);
    self::assertStringContainsString('name="id_funcionario"', $html, 'Todo el equipo: se puede filtrar por funcionario.');
  }

  public function testCardShowsTheFullPriceWithoutTheBreakdown(): void
  {
    [, $policy] = CommercialNotificationsFixture::make(true);
    $card = static function (array $row) use ($policy): string {
      $row += ['_ID' => 1, 'codigo' => '84016', 'estado' => 'Publico', 'id_funcionario' => '900', 'funcionario_nombre' => 'Ana Pérez'];
      $html = CommercialDashboardView::renderPropertiesPage(['rows' => [$row], 'total' => 1, 'pagination' => []], ['property_subtab' => 'publicos'], [], $policy, 'http://x');
      preg_match('/Precios robustamente formateados.*?Fila de Características/s', $html, $prices);
      return $prices[0] ?? '';
    };
    $rent = $card(['tipo_negocio' => 'Arriendo', 'precio_arriendo' => '1500000', 'precio_admin' => '200000']);
    self::assertStringContainsString('$ 1.700.000', $rent, 'Arriendo: canon + administración.');
    self::assertStringNotContainsString('Admin', $rent, 'El desglose queda en la ficha.');
    self::assertStringContainsString('$ 1.700.000', $card(['tipo_negocio' => 'Arriendo', 'precio_arriendo' => '1500000', 'precio_admin' => '200000', 'administracion_incluida' => 'Si']), 'La administración ya no se marca incluida: siempre se suma.');
    $sale = $card(['tipo_negocio' => 'Venta', 'precio_venta' => '280000000', 'precio_admin' => '100000']);
    self::assertStringContainsString('$ 280.000.000', $sale);
    self::assertStringNotContainsString('Admin', $sale, 'En venta no se suma ni se muestra la administración.');
  }

  public function testSheetShowsRegistryDataAndLandUse(): void
  {
    $sheet = CommercialDashboardView::renderPropertyDetailModalContent(['codigo' => '84016', 'matricula_inmobiliaria' => '370-123456', 'referencia_catastral' => '010203040506', 'uso_suelo_url' => 'https://x.test/uso.pdf'], false);
    foreach (['Matrícula inmobiliaria:', '370-123456', 'Referencia catastral:', '010203040506', 'Uso del suelo:', 'https://x.test/uso.pdf'] as $text) {
      self::assertStringContainsString($text, $sheet);
    }
    $empty = CommercialDashboardView::renderPropertyDetailModalContent(['codigo' => '84016'], false);
    self::assertStringContainsString('Uso del suelo:', $empty);
    self::assertStringNotContainsString('Ver PDF', $empty);
  }

  public function testSheetShowsThePhysicalAddress(): void
  {
    $sheet = CommercialDashboardView::renderPropertyDetailModalContent(['codigo' => '84016', 'direccion' => 'Cerca al parque', 'direccion_fisica' => 'Calle 10 # 20-30 Apto 501'], false);
    self::assertMatchesRegularExpression('#Dirección física:</span>\s*<strong[^>]*>Calle 10 \# 20-30 Apto 501</strong>#u', $sheet);
    self::assertStringContainsString('Cerca al parque', $sheet);

    $fallback = CommercialDashboardView::renderPropertyDetailModalContent(['codigo' => '84016', 'direccion_completa' => 'Carrera 5 # 8-12'], false);
    self::assertMatchesRegularExpression('#Dirección:</span>\s*<strong[^>]*>Carrera 5 \# 8-12</strong>#u', $fallback, 'Sin dirección, toma la dirección completa.');
    self::assertMatchesRegularExpression('#Dirección física:</span>\s*<strong[^>]*>-</strong>#u', $fallback);
  }
  public function testSheetShowsTheMonthlyTotalAndKeepsTheVideoFolded(): void
  {
    $sheet = CommercialDashboardView::renderPropertyDetailModalContent(['codigo' => '84016', 'tipo_negocio' => 'Arriendo', 'precio_arriendo' => '950000', 'precio_admin' => '250000', 'video' => 'https://youtu.be/abc123'], false);
    self::assertMatchesRegularExpression('#Total arriendo mensual \(canon \+ administración\):</span>\s*<strong[^>]*>\$ 1\.200\.000</strong>#u', $sheet);
    self::assertMatchesRegularExpression('#<details class="[^"]*" data-commercial-property-video>#', $sheet, 'El video va en acordeón cerrado.');
    self::assertStringNotContainsString('data-commercial-property-video open', $sheet);

    $included = CommercialDashboardView::renderPropertyDetailModalContent(['codigo' => '84016', 'precio_arriendo' => '950000', 'precio_admin' => '250000', 'administracion_incluida' => 'Si'], false);
    self::assertMatchesRegularExpression('#Total arriendo mensual \(canon \+ administración\):</span>\s*<strong[^>]*>\$ 1\.200\.000</strong>#u', $included, 'Un post viejo marcado "incluida" ya no cambia el desglose.');
    self::assertStringNotContainsString('Incluida en el canon', $included);
    self::assertStringContainsString('$ 250.000', $included);
    self::assertStringNotContainsString('Total arriendo', CommercialDashboardView::renderPropertyDetailModalContent(['codigo' => '1', 'precio_venta' => '280000000'], false), 'En venta no hay total mensual.');
  }
}
