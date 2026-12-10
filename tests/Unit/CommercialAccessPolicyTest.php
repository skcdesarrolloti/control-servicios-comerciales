<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialDashboardView;

final class CommercialAccessPolicyTest extends TestCase
{
  private array $previousSession;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_user_cargo' => '9'];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  private function policy(array $definition): CommercialAccessPolicy
  {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (funcion TEXT, valor TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_cargos (_ID INTEGER, nombre_cargo TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_cargos VALUES (9, 'Consultor de Arriendo')");
    $statement = $pdo->prepare('INSERT INTO wp_jet_cct_confi_sistema VALUES (?, ?)');
    $statement->execute([Settings::FUNCTION_KEY, json_encode([
      'commercial_permissions' => ['9' => $definition],
      'commercial_admin_cargos' => ['13'],
    ], JSON_THROW_ON_ERROR)]);
    $db = new Database($pdo);
    return new CommercialAccessPolicy(new Settings($db), $db, ['13']);
  }

  public function testAllPropertiesAndAllTasksAreOnlyForWhoSeesTheWholeTeam(): void
  {
    // Sin alcance de equipo: ni Todos los inmuebles (aunque esté marcado) ni Todas las tareas.
    $own = $this->policy(['views' => ['inmuebles', 'abiertos', 'postergados', 'cerrados'], 'subviews' => ['inmuebles' => ['publicos', 'todos', 'mis_inmuebles']], 'scope_all' => ['abiertos', 'postergados']]);
    self::assertFalse($own->canSubview('inmuebles', 'todos'));
    self::assertTrue($own->canSubview('inmuebles', 'publicos'));
    self::assertFalse($own->canView('todas'), 'Ve Abiertas y Postergadas del equipo, pero Cerradas solo las suyas.');
    self::assertFalse($own->canSeeAll('todas'));
    try {
      $own->resolveNavigation('inmuebles', ['property_subtab' => 'todos']);
      self::fail('El servidor no abre Todos los inmuebles sin el alcance de equipo.');
    } catch (\RuntimeException $exception) {
      self::assertStringContainsString('subpestaña', $exception->getMessage());
    }

    $team = $this->policy(['views' => ['inmuebles', 'abiertos', 'postergados', 'cerrados'], 'subviews' => ['inmuebles' => ['publicos', 'todos']], 'scope_all' => ['inmuebles', 'abiertos', 'postergados', 'cerrados']]);
    self::assertTrue($team->canSubview('inmuebles', 'todos'));
    self::assertTrue($team->canView('todas'));
    self::assertTrue($team->canSeeAll('todas'), 'Todas las tareas es del equipo: no se limita al funcionario.');
    self::assertNotContains('todas', CommercialAccessPolicy::defaultViews(), 'No se marca en Permisos.');
    $saved = $this->policy(['views' => ['todas'], 'actions' => []]);
    self::assertFalse($saved->canView('todas'), 'Marcarla a mano no la da.');

    $menu = CommercialDashboardView::renderTabs(['inmuebles', 'abiertos', 'postergados', 'cerrados', 'todas'], 'abiertos', [], ['todas' => 1234, 'inmuebles.todos' => 2878], '', [], $team);
    self::assertStringContainsString('?tab=todas"', html_entity_decode($menu));
    self::assertMatchesRegularExpression('/Todas las tareas<\/span>\s*<\/span>\s*<span[^>]*>1,234<\/span>/', $menu);
    self::assertStringContainsString('property_subtab=todos', html_entity_decode($menu));
    $ownMenu = CommercialDashboardView::renderTabs(['inmuebles', 'abiertos', 'postergados', 'cerrados'], 'abiertos', [], [], '', [], $own);
    self::assertStringNotContainsString('tab=todas', html_entity_decode($ownMenu));
    self::assertStringNotContainsString('property_subtab=todos', html_entity_decode($ownMenu));
  }

  public function testDisabledPropertiesAndMyTasksAreDenied(): void
  {
    $policy = $this->policy(['views' => ['inicio', 'notificaciones'], 'actions' => []]);
    self::assertTrue($policy->canView('inicio'));
    self::assertFalse($policy->canView('inmuebles'));
    self::assertFalse($policy->canView('mis_tickets'));
    self::assertFalse($policy->canSubview('inmuebles', 'publicos'));
    self::assertFalse($policy->canAct('ver_ticket'));
  }

  public function testParentPermissionIsRequiredEvenWhenSubviewIsSelected(): void
  {
    $policy = $this->policy(['views' => [], 'subviews' => ['inmuebles' => ['publicos']]]);
    $this->expectException(\RuntimeException::class);
    $policy->resolveNavigation('inmuebles', ['property_subtab' => 'publicos']);
  }

  public function testDefaultNavigationUsesAnAllowedSubview(): void
  {
    $policy = $this->policy([
      'views' => ['inmuebles', 'calendario'],
      'subviews' => ['inmuebles' => ['pendientes'], 'calendario' => ['team']],
    ]);
    self::assertSame('pendientes', $policy->resolveNavigation('inmuebles', [])['property_subtab']);
    self::assertSame('team', $policy->resolveNavigation('calendario', [])['subtab']);
    self::assertFalse($policy->canSubview('inmuebles', 'publicos'));
    $this->expectException(\RuntimeException::class);
    $policy->resolveNavigation('inmuebles', ['subtab' => 'publicos']);
  }

  public function testUncheckingEverySubviewDeniesTheParent(): void
  {
    $policy = $this->policy(['views' => ['inmuebles'], 'subviews' => ['inmuebles' => ['']]]);
    self::assertFalse($policy->canView('inmuebles'));
  }

  public function testExistingPermissionsInheritSubviewsAndAdminsRetainFullAccess(): void
  {
    $policy = $this->policy(['views' => ['inmuebles'], 'actions' => []]);
    self::assertTrue($policy->canSubview('inmuebles', 'publicos'));
    self::assertFalse($policy->canView('calendario'));
    $_SESSION['scm_user_cargo'] = '13';
    self::assertTrue($policy->canView('mis_tickets'));
    self::assertTrue($policy->canSubview('calendario', 'due'));
    self::assertFalse($policy->canView('unknown'));
  }

  public function testMenusHideDeniedSubviewsAndTaskTopicLinks(): void
  {
    $policy = $this->policy([
      'views' => ['inmuebles', 'calendario', 'mis_tickets'],
      'subviews' => ['inmuebles' => ['pendientes'], 'calendario' => ['team']],
    ]);
    $html = CommercialDashboardView::renderTabs(
      ['inmuebles', 'calendario', 'mis_tickets'], 'inmuebles', [], [], '',
      [['topic' => 'Captación', 'total' => 1, 'statuses' => []]], $policy
    );
    self::assertStringContainsString('property_subtab=pendientes', $html);
    self::assertStringNotContainsString('property_subtab=publicos', $html);
    self::assertStringContainsString('subtab=team', $html);
    self::assertStringNotContainsString('subtab=mine', $html);
    self::assertStringNotContainsString('data-commercial-tab="abiertos"', $html);
  }

  public function testHeaderCargoIsResolvedFromCargoCatalog(): void
  {
    $_SESSION['scm_user_rol'] = 'Servicio al cliente';
    self::assertSame('Consultor de Arriendo', $this->policy([])->userCargoName());
  }

  public function testPropertiesPageHidesDeniedTabsAndSummaryLinks(): void
  {
    $policy = $this->policy(['views' => ['inmuebles'], 'subviews' => ['inmuebles' => ['pendientes']]]);
    $html = CommercialDashboardView::renderPropertiesPage(
      ['rows' => [], 'total' => 0, 'pagination' => []], ['property_subtab' => 'pendientes'], [], $policy, ''
    );
    self::assertStringContainsString('property_subtab=pendientes', $html);
    self::assertStringNotContainsString('property_subtab=publicos', $html);
    self::assertStringNotContainsString('property_subtab=mis_inmuebles', $html);
    self::assertStringNotContainsString('data-commercial-property-subtab="publicos"', $html);
  }

  public function testTaskMenuIsHiddenWhenEveryTaskViewIsDenied(): void
  {
    $policy = $this->policy(['views' => ['inicio']]);
    $html = CommercialDashboardView::renderTabs(['inicio'], 'inicio', [], [], '', [], $policy);
    self::assertStringNotContainsString('data-commercial-menu-section="tareas"', $html);
  }

  public function testViewGroupsListEveryViewOnceInMenuOrder(): void
  {
    $grouped = array_merge(...array_values(CommercialAccessPolicy::VIEW_GROUPS));
    self::assertSame(count($grouped), count(array_unique($grouped)));
    // Las derivadas (Todas las tareas) no se marcan en Permisos: salen del alcance de sus pestañas de origen.
    self::assertEqualsCanonicalizing(array_keys(CommercialAccessPolicy::VIEWS), array_merge($grouped, array_keys(CommercialAccessPolicy::DERIVED_VIEWS)));
    self::assertSame([], array_intersect($grouped, array_keys(CommercialAccessPolicy::DERIVED_VIEWS)));
  }

  public function testScopeIsPersonalUntilTheCargoIsGivenTheWholeTeam(): void
  {
    $policy = $this->policy(['views' => ['abiertos', 'cerrados', 'mis_tickets', 'avisos']]);
    self::assertFalse($policy->canSeeAll('abiertos'));
    self::assertFalse($policy->canSeeAllTasks());

    $policy = $this->policy([
      'views' => ['abiertos', 'cerrados', 'mis_tickets', 'avisos'],
      'scope' => ['abiertos' => 'all', 'cerrados' => 'own', 'mis_tickets' => 'all', 'precaptacion' => 'all'],
    ]);
    self::assertTrue($policy->canSeeAll('abiertos'));
    self::assertFalse($policy->canSeeAll('cerrados'));
    self::assertFalse($policy->canSeeAll('avisos'));
    self::assertFalse($policy->canSeeAll('mis_tickets'), 'Mis tareas siempre es personal.');
    self::assertFalse($policy->canSeeAll('precaptacion'), 'Sin la pestaña no hay alcance de equipo.');
    self::assertTrue($policy->canSeeAllTasks());
    self::assertSame(['precaptacion', 'abiertos'], $policy->permissions()['9']['scope_all']);
  }

  public function testAdministratorsSeeTheWholeTeamEverywhere(): void
  {
    $_SESSION = ['scm_user_cargo' => '13'];
    $policy = $this->policy(['views' => []]);
    self::assertTrue($policy->canSeeAll('abiertos'));
    self::assertTrue($policy->canSeeAll('notificaciones'));
    self::assertTrue($policy->canSeeAllTasks());
  }

  public function testEveryScopedViewIsAPanelView(): void
  {
    self::assertSame([], array_diff(array_keys(CommercialAccessPolicy::SCOPED_VIEWS), array_keys(CommercialAccessPolicy::VIEWS)));
    self::assertArrayNotHasKey('mis_tickets', CommercialAccessPolicy::SCOPED_VIEWS);
  }

  public function testCargosSavedBeforeTheSplitKeepWhatTheyCouldDo(): void
  {
    $policy = $this->policy(['views' => ['abiertos', 'calendario', 'inmuebles'], 'actions' => ['ver_ticket', 'ingresar_inmueble']]);
    foreach (['tarea_agendar', 'tarea_analisis', 'tarea_exportar', 'inmueble_multimedia', 'destacados_gestionar'] as $action) {
      self::assertTrue($policy->canAct($action), $action . ' se hereda de lo que ya podía hacer.');
    }

    $policy = $this->policy(['views' => ['inicio'], 'actions' => []]);
    foreach (['tarea_agendar', 'tarea_analisis', 'tarea_exportar', 'inmueble_multimedia', 'destacados_gestionar'] as $action) {
      self::assertFalse($policy->canAct($action), $action . ' no se concede sin la acción o la vista de origen.');
    }
  }

  public function testSavedChoicesAreNotInheritedAgain(): void
  {
    $policy = $this->policy([
      'views' => ['abiertos', 'calendario', 'inmuebles'],
      'actions' => ['ver_ticket', 'ingresar_inmueble'],
      'actions_known' => array_keys(CommercialAccessPolicy::ACTIONS),
    ]);
    self::assertTrue($policy->canAct('ver_ticket'));
    foreach (['tarea_agendar', 'tarea_analisis', 'tarea_exportar', 'inmueble_multimedia', 'destacados_gestionar'] as $action) {
      self::assertFalse($policy->canAct($action), $action . ' desmarcada al guardar queda negada.');
    }
  }

  public function testSavingMarksTheWholeCatalogAsDecided(): void
  {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id INTEGER, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT)');
    $db = new Database($pdo);
    $policy = new CommercialAccessPolicy(new Settings($db), $db, ['13']);
    $_SESSION = ['scm_user_cargo' => '13'];
    $policy->save(['9' => ['configured' => '1', 'views' => ['abiertos', 'calendario'], 'actions' => ['ver_ticket']]], ['13']);
    $saved = $policy->permissions()['9'];
    self::assertSame(['ver_ticket'], $saved['actions'], 'Lo desmarcado al guardar no se hereda.');
    self::assertSame(array_keys(CommercialAccessPolicy::ACTIONS), $saved['actions_known']);
  }

  public function testPublishingToYouTubeIsOnlyForAdminsAndManagementForNow(): void
  {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (funcion TEXT, valor TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_cargos (_ID INTEGER, nombre_cargo TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_cargos VALUES (9, 'Consultor de Arriendo'), (15, 'Gerente Comercial'), (13, 'TI')");
    $marked = ['views' => ['inmuebles'], 'actions' => ['videos_publicar_youtube', 'videos_editar']];
    $pdo->prepare('INSERT INTO wp_jet_cct_confi_sistema VALUES (?, ?)')->execute([Settings::FUNCTION_KEY, json_encode([
      'commercial_permissions' => ['9' => $marked, '15' => ['views' => ['inmuebles'], 'actions' => []]],
      'commercial_admin_cargos' => ['13'],
    ], JSON_THROW_ON_ERROR)]);
    $db = new Database($pdo);
    $can = static function (string $cargo, string $action) use ($db): bool {
      $_SESSION = ['scm_user_cargo' => $cargo];
      return (new CommercialAccessPolicy(new Settings($db), $db, ['13']))->canAct($action);
    };
    self::assertContains('videos_publicar_youtube', CommercialAccessPolicy::MANAGEMENT_ONLY_ACTIONS);
    self::assertFalse($can('9', 'videos_publicar_youtube'), 'Marcado a un consultor/a, por ahora no publica.');
    self::assertTrue($can('9', 'videos_editar'), 'Las demás acciones marcadas siguen igual.');
    self::assertTrue($can('15', 'videos_publicar_youtube'), 'Gerencia publica aunque no esté marcado.');
    self::assertTrue($can('13', 'videos_publicar_youtube'), 'Acceso total publica.');
  }

  public function testReportCargosAreMarkedInPermissionsAndKeepTheSharedRow(): void
  {
    $pdo = new PDO('sqlite::memory:');
    $pdo->sqliteCreateFunction('CONCAT', static fn(...$parts): string => implode('', array_map('strval', $parts)));
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_cargos (_ID INTEGER, nombre_cargo TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_cargos VALUES (9, 'Consultor de Arriendo'), (10, 'Consultor de Venta'), (13, 'TI')");
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (id_empleado TEXT, id_cargo TEXT, activo TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_funcionarios VALUES ('901', '9', 'Si'), ('902', '10', 'Si'), ('903', '13', 'Si')");
    // 17 no tiene funcionarios activos: no sale en Permisos y se conserva.
    $pdo->exec("INSERT INTO wp_jet_cct_confi_sistema (funcion, valor, cct_status) VALUES ('calendario_reportes_comerciales_cargos', '[13,17]', 'publish')");
    $db = new Database($pdo);
    $_SESSION = ['scm_user_cargo' => '13'];
    $policy = new CommercialAccessPolicy(new Settings($db), $db, ['13']);
    $html = (string) (new \ReflectionMethod(CommercialDashboardView::class, 'renderPermissions'))->invoke(null, $policy, []);
    self::assertSame(3, substr_count($html, 'name="report_cargos[]"'), 'Una casilla por cargo, en Acciones.');
    self::assertMatchesRegularExpression('/name="report_cargos\[\]" value="13" checked/', $html);
    self::assertDoesNotMatchRegularExpression('/name="report_cargos\[\]" value="9" checked/', $html);
    self::assertStringContainsString('name="report_cargos_form"', $html);

    $policy->saveReportCargoIds(['9', '10', '99']);
    self::assertSame(['17', '9', '10'], $policy->reportCargoIds(), 'Se marcan 9 y 10, se quita 13, se conserva 17 y se ignora un cargo que no está en el formulario.');
    self::assertSame(1, (int) $db->getVar("SELECT COUNT(*) FROM wp_jet_cct_confi_sistema WHERE funcion = 'calendario_reportes_comerciales_cargos'"), 'Actualiza la fila compartida, no crea otra.');

    $_SESSION = ['scm_user_cargo' => '9'];
    $this->expectException(\RuntimeException::class);
    $policy->saveReportCargoIds([]);
  }

  public function testEveryActionIsInThePermissionsModal(): void
  {
    $groups = (new \ReflectionClassConstant(CommercialDashboardView::class, 'PERMISSION_ACTION_GROUPS'))->getValue();
    self::assertSame([], array_diff(array_keys(CommercialAccessPolicy::ACTIONS), array_merge(...array_values($groups))));
  }

  public function testTaskWithoutTheNewActionsHidesAnalysisSchedulingAndExport(): void
  {
    $ticket = ['_ID' => 5, 'id_ticket' => '5', 'asunto' => 'Prueba', 'estado_comercial' => 'Nuevo', 'tema_ayuda' => 'Arriendo'];
    $allowed = $this->policy(['views' => ['abiertos', 'calendario'], 'actions' => ['ver_ticket']]);
    $html = \SCM\Views\CommercialTicketModalView::render(['ticket' => $ticket, 'timeline' => [], 'analyses' => [['id' => 1, 'resumen' => 'R']]], $allowed, []);
    self::assertStringContainsString('data-commercial-calendar-schedule', $html);
    self::assertStringContainsString('Generar Resumen Ejecutivo con IA', $html);
    self::assertStringContainsString('data-commercial-delete-analysis', $html);

    $denied = $this->policy(['views' => ['abiertos', 'calendario'], 'actions' => ['ver_ticket'], 'actions_known' => array_keys(CommercialAccessPolicy::ACTIONS)]);
    $html = \SCM\Views\CommercialTicketModalView::render(['ticket' => $ticket, 'timeline' => [], 'analyses' => [['id' => 1, 'resumen' => 'R']]], $denied, []);
    self::assertStringContainsString('data-commercial-calendar-agenda', $html, 'Ver agenda sigue con la pestaña Calendario.');
    self::assertStringNotContainsString('data-commercial-calendar-schedule', $html);
    self::assertStringNotContainsString('Generar Resumen Ejecutivo con IA', $html);
    self::assertStringNotContainsString('data-commercial-delete-analysis', $html);
    self::assertStringContainsString('data-commercial-open-analysis', $html, 'Los análisis guardados se siguen viendo.');

    $table = CommercialDashboardView::renderTickets('abiertos', [], [], [], [], [], $denied, 'http://x');
    self::assertStringNotContainsString('btn-export-csv', $table);
    self::assertStringNotContainsString('btn-export-report', $table);
    self::assertStringContainsString('btn-export-csv', CommercialDashboardView::renderTickets('abiertos', [], [], [], [], [], $allowed, 'http://x'));
  }

  public function testHighlightButtonsOnTheCardNeedThePermission(): void
  {
    $public = ['_ID' => 1, 'codigo' => '100', 'estado' => 'Publico', 'finca_raiz_gold' => 'Si'];
    $with = CommercialDashboardView::renderPropertyCards([$public], $this->policy(['views' => ['inmuebles'], 'actions' => ['destacados_gestionar']]));
    $without = CommercialDashboardView::renderPropertyCards([$public], $this->policy(['views' => ['inmuebles'], 'actions' => [], 'actions_known' => array_keys(CommercialAccessPolicy::ACTIONS)]));
    self::assertStringNotContainsString('data-commercial-highlight-open="100"', $with, 'Ya destacado: sale Liberar, no Destacar.');
    self::assertStringContainsString('data-commercial-release-highlight="100"', $with);
    $plain = CommercialDashboardView::renderPropertyCards([['finca_raiz_gold' => 'No', 'codigo' => '101', '_ID' => 2] + $public], $this->policy(['views' => ['inmuebles'], 'actions' => ['destacados_gestionar']]));
    self::assertStringContainsString('data-commercial-highlight-open="101"', $plain, 'Sin destacar: sale Destacar.');
    self::assertStringNotContainsString('data-commercial-release-highlight', $plain, 'Sin destacar no hay nada que liberar.');
    self::assertStringNotContainsString('data-commercial-highlight-open', $without);
    self::assertStringNotContainsString('data-commercial-release-highlight', $without);
    self::assertStringContainsString('Finca Raiz Gold', $without, 'Los portales activos se siguen mostrando.');

    $rented = CommercialDashboardView::renderPropertyCards([['estado' => 'Arrendado'] + $public], $this->policy(['views' => ['inmuebles'], 'actions' => ['destacados_gestionar']]));
    self::assertStringNotContainsString('data-commercial-highlight-open', $rented, 'Solo se destaca un inmueble público.');
    self::assertStringContainsString('data-commercial-release-highlight', $rented, 'Lo que quedó destacado se puede liberar.');
  }

  public function testPermissionsModalWarnsWhenTaskListsCannotBeOpened(): void
  {
    $render = function (array $actions): string {
      $policy = $this->policy(['views' => ['abiertos'], 'actions' => $actions]);
      $pdo = (new \ReflectionProperty(CommercialAccessPolicy::class, 'db'))->getValue($policy)->pdo();
      $pdo->sqliteCreateFunction('CONCAT', static fn(...$parts): string => implode('', array_map('strval', $parts)));
      $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (id_empleado TEXT, id_cargo TEXT, activo TEXT)');
      $pdo->exec("INSERT INTO wp_jet_cct_funcionarios VALUES ('901', '9', 'Si')");
      $method = new \ReflectionMethod(CommercialDashboardView::class, 'renderPermissions');
      return (string) $method->invoke(null, $policy, []);
    };
    self::assertMatchesRegularExpression('/data-perm-ticket-warning data-task-views="[^"]*"(?! hidden)>/', $render([]));
    self::assertMatchesRegularExpression('/data-perm-ticket-warning data-task-views="[^"]*" hidden>/', $render(['ver_ticket']));
    // Con acceso total las pestañas y las acciones llevan la nota y el JS las muestra todas marcadas y bloqueadas.
    $html = $render([]);
    self::assertStringContainsString('data-perm-action-groups', $html);
    self::assertSame(2, substr_count($html, 'data-perm-admin-note'));
    $script = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/commercial-dashboard.js');
    self::assertStringContainsString('function setAdminLook(cargoPanel, on)', $script);
    self::assertStringContainsString('data-perm-saved', $script);
  }

  public function testBudgetResultsIsOnlyForManagementOrWhoIsGivenIt(): void
  {
    // Con Reportes comerciales pero sin subpestañas guardadas recibe las demás, no Presupuesto y resultado.
    $reports = $this->policy(['views' => ['reportes_comerciales']]);
    self::assertTrue($reports->canSubview('reportes_comerciales', 'mis_reportes'));
    self::assertFalse($reports->canSubview('reportes_comerciales', 'presupuesto_resultado'));
    // Subpestañas guardadas antes de que existiera: tampoco.
    $saved = $this->policy(['views' => ['reportes_comerciales'], 'subviews' => ['reportes_comerciales' => ['mis_reportes', 'reportes_consolidado']]]);
    self::assertFalse($saved->canSubview('reportes_comerciales', 'presupuesto_resultado'));
    // Marcada en Permisos, sí.
    $marked = $this->policy(['views' => ['reportes_comerciales'], 'subviews' => ['reportes_comerciales' => ['mis_reportes', 'presupuesto_resultado']]]);
    self::assertTrue($marked->canSubview('reportes_comerciales', 'presupuesto_resultado'));
    // Gerencia (cargos con acceso total) siempre.
    $_SESSION = ['scm_user_cargo' => '13'];
    self::assertTrue($reports->canSubview('reportes_comerciales', 'presupuesto_resultado'));
    self::assertArrayHasKey('reportes_comerciales.presupuesto_resultado', CommercialAccessPolicy::SCOPES);
    // El formulario de Permisos la muestra sin marcar a un cargo sin configurar: guardar no se la da.
    self::assertNotContains('presupuesto_resultado', CommercialAccessPolicy::defaultSubviews('reportes_comerciales'));
    $view = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Views/CommercialDashboardView.php');
    self::assertStringContainsString("?? CommercialAccessPolicy::defaultSubviews(\$viewKey)", $view);
  }
}
