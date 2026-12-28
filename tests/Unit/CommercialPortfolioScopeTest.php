<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Core\Database;
use SCM\Views\CommercialDashboardView;
use Tests\Fixtures\CommercialNotificationsFixture;

/** Mis tareas y Mi portafolio: lo de la persona es de la persona, también para quien ve todo el equipo. */
final class CommercialPortfolioScopeTest extends TestCase
{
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

  /** @return array{0:Database,1:CommercialAccessPolicy} administrador 999 con 3 tareas abiertas y 1 cerrada, y 5 ajenas */
  private function adminWithTasks(): array
  {
    [$db, $policy] = CommercialNotificationsFixture::make(true);
    $pdo = $db->pdo();
    $pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static fn($value = null): int => $value === null ? time() : (int) strtotime((string) $value));
    $table = 'wp_jet_cct_tickets';
    $pdo->exec("CREATE TABLE `{$table}` (_ID INTEGER PRIMARY KEY, id_ticket TEXT, estado TEXT, estado_comercial TEXT, estado_administrativo TEXT, asunto TEXT, descripcion TEXT,
      solicitante TEXT, correo_solicitante TEXT, celular_solicitante TEXT, id_empleado TEXT, nombre_empleado TEXT, correo_empleado TEXT, celular_empleado TEXT,
      inmueble TEXT, id_inmueble TEXT, direccion TEXT, barrio TEXT, tipo_inmueble TEXT, medio TEXT, prioridad TEXT, tema_ayuda TEXT, tuvo_seguimiento TEXT,
      fecha_seguimiento INTEGER, fecha INTEGER, fecha_actualizacion INTEGER, cct_created TEXT, cct_modified TEXT)");
    $pdo->prepare('INSERT INTO information_schema.TABLES VALUES (?,?)')->execute(['fixture', $table]);
    foreach ($pdo->query("PRAGMA table_info(`{$table}`)")->fetchAll(PDO::FETCH_ASSOC) as $column) {
      $pdo->prepare('INSERT INTO information_schema.COLUMNS VALUES (?,?,?)')->execute(['fixture', $table, $column['name']]);
    }
    $add = static function (string $employee, string $status, string $general) use ($db, $table): void {
      $now = date('Y-m-d H:i:s');
      $db->insert($table, ['estado' => $general, 'estado_comercial' => $status, 'id_empleado' => $employee, 'asunto' => 'Tarea', 'tema_ayuda' => 'Venta', 'fecha' => time(), 'cct_created' => $now, 'cct_modified' => $now]);
    };
    foreach ([1, 2, 3] as $_) {
      $add('999', 'Nuevo', 'Nuevo');
    }
    $add('999', 'Ganado', 'Cerrado');
    foreach ([1, 2, 3, 4, 5] as $_) {
      $add('900', 'Nuevo', 'Nuevo');
    }
    return [$db, $policy];
  }

  /**
   * Inmuebles que parecen del administrador 999 (_ID 3) sin serlo: uno de otra persona cuyo id_empleado es 3 (igual al
   * _ID del administrador) y otro reasignado que conserva su nombre en `funcionario`.
   * @return array{0:Database,1:CommercialAccessPolicy}
   */
  private function adminWithLookalikeProperties(): array
  {
    [$db, $policy] = CommercialNotificationsFixture::make(true);
    $pdo = $db->pdo();
    $pdo->exec("INSERT INTO wp_jet_cct_funcionarios VALUES (4,'3','Tercera persona','Consultora','9','3000000000','tercera@example.test','Si')");
    foreach (['funcionario', 'estado', 'codigo', 'tipo_negocio', 'tipo_inmueble', 'barrio', 'direccion', 'ciudad', 'ruta', 'destinacion', 'fecha_actualizacion', 'fecha_publicacion', 'cct_created', 'cct_modified', 'desea_aviso', 'presenta_aviso', 'fecha_retoque', 'fecha_aviso', 'fecha_captacion'] as $column) {
      $pdo->exec("ALTER TABLE wp_jet_cct_inmuebles ADD COLUMN `{$column}` TEXT");
      $pdo->prepare('INSERT INTO information_schema.COLUMNS VALUES (?,?,?)')->execute(['fixture', 'wp_jet_cct_inmuebles', $column]);
    }
    $pdo->exec('DELETE FROM wp_jet_cct_inmuebles');
    $old = date('Y-m-d', strtotime('-300 days'));
    foreach ([['999', 'Administrador', 'PROPIO'], ['3', 'Tercera persona', 'COLISION'], ['900', 'Administrador', 'REASIGNADO'], ['900', 'Ana Pérez', 'AJENO']] as [$employee, $name, $code]) {
      $db->insert('wp_jet_cct_inmuebles', ['id_funcionario' => $employee, 'funcionario' => $name, 'codigo' => $code, 'estado' => 'Publico', 'tipo_negocio' => 'Arriendo', 'barrio' => 'Manga', 'desea_aviso' => 'Si', 'presenta_aviso' => 'Si', 'fecha_actualizacion' => $old, 'fecha_retoque' => $old, 'fecha_aviso' => $old, 'cct_created' => $old]);
    }
    return [$db, $policy];
  }

  /** @param array<int,array<string,mixed>> $rows @return array<int,string> */
  private function codes(array $rows): array
  {
    $codes = array_map(static fn(array $row): string => (string) ($row['codigo'] ?? ''), $rows);
    sort($codes);
    return $codes;
  }

  public function testPersonalUpdatesAndSignsOnlyBringWhatIsAssignedToThePerson(): void
  {
    [$db] = $this->adminWithLookalikeProperties();
    $repository = new CommercialTicketsRepository($db);
    $filters = ['id_empleado' => '999', 'estado_actualizacion' => 'Pendientes', 'estado_aviso' => 'Pendientes'];

    self::assertSame(['PROPIO'], $this->codes($repository->propertyUpdateControl($filters, false)['rows']));
    self::assertSame(['PROPIO'], $this->codes($repository->signControl('maintenance', $filters, false)['rows']));
  }

  public function testChoosingAnEmployeeInTheTeamViewsIsAsExactAsThePersonalView(): void
  {
    [$db] = $this->adminWithLookalikeProperties();
    $repository = new CommercialTicketsRepository($db);

    self::assertSame(['PROPIO'], $this->codes($repository->propertyUpdateControl(['id_empleado' => '999'], true)['rows']));
    self::assertSame(['AJENO', 'COLISION', 'PROPIO', 'REASIGNADO'], $this->codes($repository->propertyUpdateControl([], true)['rows']), 'Sin elegir funcionario, el equipo completo.');
  }

  public function testPersonalControlsShowNothingWhenThePersonCannotBeIdentified(): void
  {
    [$db] = $this->adminWithLookalikeProperties();
    $_SESSION = ['scm_user_cargo' => '9'];
    $repository = new CommercialTicketsRepository($db);

    self::assertSame([], $repository->propertyUpdateControl([], false)['rows'], 'Sin saber quién es, nunca se muestra todo.');
    self::assertSame([], $repository->signControl('maintenance', [], false)['rows']);
  }

  public function testTheSessionInternalIdIsNeverUsedAsTheEmployee(): void
  {
    [$db] = $this->adminWithLookalikeProperties();
    $_SESSION = ['scm_user_id' => 3, 'scm_user' => 'Otro nombre', 'scm_user_cargo' => '11'];
    self::assertSame('999', (new CommercialTicketsRepository($db))->currentEmployeeTicketFilter());
  }

  public function testMyTasksArePersonalEvenForAdministrators(): void
  {
    [, $policy] = $this->adminWithTasks();
    self::assertTrue($policy->canManage());
    self::assertFalse($policy->canSeeAll('mis_tickets'));
    self::assertFalse($policy->seesTeam('mis_tickets', []), 'Sin el alcance de equipo, el panel fija el filtro al funcionario actual.');
    self::assertTrue($policy->canSeeAll('abiertos'), 'El administrador sigue viendo todo el equipo en las demás pestañas.');
  }

  public function testTheMenuNumberIsWhatThePersonFindsWhenEntering(): void
  {
    [$db, $policy] = $this->adminWithTasks();
    $repository = new CommercialTicketsRepository($db);
    $filters = ['tab' => 'mis_tickets', 'id_empleado' => '999'];

    $navigation = $repository->scopedNavigation('mis_tickets', $filters, '999', $policy);
    $result = $repository->search('mis_tickets', $filters);

    self::assertSame(3, $navigation['tabs']['mis_tickets']);
    self::assertSame(3, $result['pagination']['total']);
    self::assertSame(['999'], array_values(array_unique(array_column($result['rows'], 'id_empleado'))));
    self::assertSame(8, $navigation['tabs']['abiertos'], 'Tareas abiertas conserva el total del equipo.');
  }

  public function testTheStatusFunnelFiltersMyTasksToo(): void
  {
    [$db] = $this->adminWithTasks();
    $db->update('wp_jet_cct_tickets', ['estado_comercial' => 'Contactado'], ['_ID' => 1]);
    $repository = new CommercialTicketsRepository($db);
    $mine = ['tab' => 'mis_tickets', 'id_empleado' => '999'];

    $contacted = $repository->search('mis_tickets', $mine + ['estado' => 'Contactado']);
    self::assertSame([1], array_map('intval', array_column($contacted['rows'], '_ID')), 'La píldora del embudo filtra Mis tareas.');
    self::assertSame(1, $contacted['pagination']['total']);
    self::assertSame(3, $contacted['bucket_total'], '«Todos» conserva el total de la etapa.');
    self::assertSame(2, $repository->search('mis_tickets', $mine + ['estado' => 'Nuevo'])['pagination']['total']);
    self::assertSame(1, $repository->search('abiertos', ['id_empleado' => '999', 'estado' => 'Contactado'])['pagination']['total']);
    self::assertSame(3, $repository->search('mis_tickets', $mine + ['estado' => 'Ganado'])['pagination']['total'], 'Un estado de otra etapa no filtra.');
  }

  public function testTasksCanBeFilteredByHelpTopicInEveryTab(): void
  {
    [$db] = $this->adminWithTasks();
    $db->update('wp_jet_cct_tickets', ['tema_ayuda' => 'Arriendo', 'estado_comercial' => 'Contactado'], ['_ID' => 1]);
    $db->update('wp_jet_cct_tickets', ['tema_ayuda' => 'Arriendo'], ['_ID' => 2]);
    $repository = new CommercialTicketsRepository($db);
    $mine = ['tab' => 'mis_tickets', 'id_empleado' => '999', 'tema' => 'Arriendo'];

    $result = $repository->search('mis_tickets', $mine);
    self::assertEqualsCanonicalizing([1, 2], array_map('intval', array_column($result['rows'], '_ID')));
    self::assertSame(2, $result['bucket_total'], '«Todos» cuenta solo el tema elegido.');
    self::assertSame(1, $result['counts']['Contactado'] ?? 0, 'Las píldoras cuentan solo el tema elegido.');
    self::assertSame(1, $result['counts']['Nuevo'] ?? 0);
    self::assertSame(1, $repository->search('mis_tickets', $mine + ['estado' => 'Contactado'])['pagination']['total'], 'Tema y estado se combinan.');
    self::assertSame(2, $repository->search('abiertos', ['tema' => 'Arriendo'])['pagination']['total']);

    $form = (string) (new \ReflectionMethod(CommercialDashboardView::class, 'renderFiltersSection'))
      ->invoke(null, 'mis_tickets', ['tema' => 'Arriendo', 'estado' => 'Contactado'], [], $repository->filterOptions(), '/panel', true, 'abiertos');
    self::assertStringContainsString('name="tema"', $form, 'Mis tareas también filtra por tema.');
    self::assertMatchesRegularExpression('/<option value="Arriendo"\s*selected/', $form, 'Al filtrar se conserva el tema.');
    self::assertStringContainsString('Filtros Activos: 1', $form, 'El tema cuenta como filtro activo.');
    self::assertStringContainsString('name="estado" value="Contactado"', $form);
  }

  public function testTaskListsCanBeSortedByCreationOrActivity(): void
  {
    [$db] = $this->adminWithTasks();
    // Tareas 5 a 9 (abiertas de 900): creada hace 5, 1, 4, 2 y 3 días; última actividad hace 1, 5, 2, 4 y 3 días.
    foreach ([5 => [5, 1], 6 => [1, 5], 7 => [4, 2], 8 => [2, 4], 9 => [3, 3]] as $id => [$created, $activity]) {
      $db->update('wp_jet_cct_tickets', ['fecha' => strtotime("-{$created} days"), 'fecha_actualizacion' => strtotime("-{$activity} days")], ['_ID' => $id]);
    }
    $repository = new CommercialTicketsRepository($db);
    $ids = static fn(string $order): array => array_map('intval', array_column($repository->search('abiertos', ['id_empleado' => '900', 'orden' => $order])['rows'], '_ID'));

    self::assertSame([5, 7, 9, 8, 6], $ids('antiguas'));
    self::assertSame([6, 8, 9, 7, 5], $ids('recientes'));
    self::assertSame([6, 8, 9, 7, 5], $ids('sin_actividad'), 'Primero las que llevan más tiempo sin actividad.');
    self::assertSame([5, 7, 9, 8, 6], $ids('actividad'));
    self::assertSame(CommercialTicketsRepository::sortKey(['orden' => 'DROP TABLE']), '', 'Un orden desconocido queda en el de siempre.');
    self::assertCount(5, $ids('DROP TABLE'));

    $form = new \ReflectionMethod(CommercialDashboardView::class, 'renderTicketSortForm');
    $open = (string) $form->invoke(null, 'abiertos', ['id_empleado' => '900', 'orden' => 'antiguas', 'page' => 3], '/panel', 'abiertos');
    self::assertStringContainsString('<option value="antiguas" selected', $open);
    self::assertStringContainsString('<option value="">Más urgentes primero</option>', $open, 'En abiertas, por defecto el semáforo.');
    self::assertStringContainsString('name="id_empleado" value="900"', $open, 'Conserva los filtros activos.');
    self::assertStringNotContainsString('name="page"', $open, 'Al ordenar vuelve a la primera página.');
    self::assertStringNotContainsString('value="retomar"', $open);
    $postponed = (string) $form->invoke(null, 'postergados', [], '/panel', 'postergados');
    self::assertMatchesRegularExpression('/<option value="" selected="selected">Actividad más reciente<\/option>/', $postponed, 'En las demás, por defecto la actividad más reciente.');
    self::assertStringContainsString('value="retomar"', $postponed, 'Postergadas se pueden ordenar por fecha para retomar.');
  }

  public function testPortfolioOnlyNarrowsTheScope(): void
  {
    [, $policy] = $this->adminWithTasks();
    self::assertTrue($policy->seesTeam('actualizaciones', []));
    self::assertFalse($policy->seesTeam('actualizaciones', ['portafolio' => '1']));
    self::assertTrue($policy->seesTeam('actualizaciones', ['portafolio' => '0']));

    $_SESSION['scm_user_cargo'] = '9';
    self::assertFalse($policy->seesTeam('actualizaciones', []));
    self::assertFalse($policy->seesTeam('actualizaciones', ['portafolio' => '0']), 'El parámetro no da alcance de equipo.');
  }

  public function testPortfolioCountsDoNotReplaceTheTeamCountsOfTheMenu(): void
  {
    [$db, $policy] = $this->adminWithTasks();
    $repository = new CommercialTicketsRepository($db);
    $navigation = $repository->scopedNavigation('actualizaciones', ['tab' => 'actualizaciones', 'portafolio' => '1', 'id_empleado' => '999'], '999', $policy);
    self::assertSame(8, $navigation['tabs']['abiertos']);
  }

  public function testMenuGroupsThePersonalEntriesInMyPortfolio(): void
  {
    [, $policy] = $this->adminWithTasks();
    $views = array_keys(CommercialAccessPolicy::VIEWS);
    $html = CommercialDashboardView::renderTabs($views, 'inicio', [], ['mis_tickets' => 3], 'http://x', [], $policy);

    self::assertStringContainsString('data-commercial-menu-section="portafolio"', $html);
    self::assertStringContainsString('Mi portafolio', $html);
    foreach (['Mis tareas', 'Mis inmuebles', 'Inmuebles por vencer', 'Avisos pendientes', 'Mis precaptaciones'] as $label) {
      self::assertStringContainsString($label, $html);
    }
    foreach (['tab=actualizaciones&amp;portafolio=1', 'tab=avisos&amp;portafolio=1', 'tab=precaptacion&amp;subtab=mias', 'tab=inmuebles&amp;property_subtab=mis_inmuebles'] as $url) {
      self::assertStringContainsString($url, htmlspecialchars(html_entity_decode($html)));
    }
    self::assertStringNotContainsString('<span>Mis Tareas</span>', $html, 'Mis tareas ya no se repite en Gestión de tareas.');
  }

  public function testUpdatesAndSignsGoUnderPendingAndOpenOnlyWhatIsPending(): void
  {
    [, $policy] = $this->adminWithTasks();
    $html = CommercialDashboardView::renderTabs(array_keys(CommercialAccessPolicy::VIEWS), 'inicio', [], [], 'http://x', [], $policy);
    $menu = substr($html, (int) strpos($html, 'data-commercial-menu-section="portafolio"'), 11000);

    self::assertSame(1, substr_count($menu, 'data-commercial-portfolio-heading'));
    $positions = array_map(static fn(string $text): int => (int) strpos($menu, $text), ['Mis precaptaciones', '>Pendientes<', 'Mis alertas', 'Inmuebles por vencer', 'Avisos pendientes']);
    $sorted = $positions;
    sort($sorted);
    self::assertSame($sorted, $positions, 'Mis precaptaciones queda fuera del subtítulo Pendientes.');

    $decoded = html_entity_decode($html);
    self::assertStringContainsString('tab=actualizaciones&portafolio=1&estado_actualizacion=Pendientes', $decoded);
    self::assertStringContainsString('tab=avisos&portafolio=1&estado_aviso=Pendientes', $decoded);
  }

  public function testPendingHeadingFollowsWhatTheCargoCanOpen(): void
  {
    [, $policy] = $this->adminWithTasks();
    $onlySigns = CommercialDashboardView::renderTabs(['avisos'], 'inicio', [], [], 'http://x', [], $policy);
    self::assertStringContainsString('data-commercial-portfolio-heading>Pendientes<', $onlySigns);
    $onlyTasks = CommercialDashboardView::renderTabs(['mis_tickets'], 'inicio', [], [], 'http://x', [], $policy);
    self::assertStringNotContainsString('data-commercial-portfolio-heading', $onlyTasks);
  }

  public function testPendingFilterKeepsWhatNeedsActionOnly(): void
  {
    $matches = new \ReflectionMethod(CommercialTicketsRepository::class, 'matchesControlState');
    foreach (['Vencido' => true, 'Alerta' => true, 'Atrasado' => true, 'OK' => false, 'A Tiempo' => false] as $label => $expected) {
      self::assertSame($expected, $matches->invoke(null, 'Pendientes', $label), $label);
    }
    self::assertTrue($matches->invoke(null, '', 'OK'), 'Sin filtro entra todo.');
    self::assertFalse($matches->invoke(null, 'Vencido', 'Alerta'), 'Los estados exactos siguen igual.');
  }

  public function testPendingOptionIsSelectedInBothControlPages(): void
  {
    [, $policy] = $this->adminWithTasks();
    $updates = CommercialDashboardView::renderPropertyUpdatesPage(['portafolio' => '1', 'estado_actualizacion' => 'Pendientes'], [], [], $policy);
    self::assertMatchesRegularExpression('#value="Pendientes"[^>]*selected#', $updates);
    $signs = CommercialDashboardView::renderSignsPage(['portafolio' => '1', 'estado_aviso' => 'Pendientes'], [], [], $policy);
    self::assertMatchesRegularExpression('#value="Pendientes"[^>]*selected#', $signs);
    self::assertStringContainsString('data-mode="maintenance"', $signs);
  }

  public function testTitlesSayWhetherTheScreenIsTheTeamOrThePerson(): void
  {
    [, $policy] = $this->adminWithTasks();
    $views = array_keys(CommercialAccessPolicy::VIEWS);
    $menu = CommercialDashboardView::renderTabs($views, 'inicio', [], [], 'http://x', [], $policy);
    self::assertStringContainsString('<span>Actualizaciones del equipo</span></div>', $menu);
    self::assertStringContainsString('<span>Avisos en fachada del equipo</span></div>', $menu);
    $mobile = substr($menu, (int) strpos($menu, 'data-commercial-dropdown-menu="mobile"'));
    self::assertStringContainsString('>Actualizaciones del equipo</span>', $mobile);
    self::assertStringContainsString('>Avisos en fachada del equipo</span>', $mobile);

    $h1 = static fn(string $html): string => preg_match('#<h1[^>]*>([^<]+)#u', $html, $match) ? $match[1] : '';
    self::assertSame('Actualizaciones del equipo', $h1(CommercialDashboardView::renderPropertyUpdatesPage([], [], [], $policy)));
    self::assertSame('Avisos en fachada del equipo', $h1(CommercialDashboardView::renderSignsPage([], [], [], $policy)));
    self::assertSame('Inmuebles por vencer', $h1(CommercialDashboardView::renderPropertyUpdatesPage(['portafolio' => '1'], [], [], $policy)));
    self::assertSame('Avisos pendientes', $h1(CommercialDashboardView::renderSignsPage(['portafolio' => '1'], [], [], $policy)));

    $onPortfolio = CommercialDashboardView::renderTabs($views, 'actualizaciones', ['portafolio' => '1'], [], 'http://x', [], $policy);
    self::assertMatchesRegularExpression('#aria-label="Abrir navegación comercial">.*?<span>Inmuebles por vencer</span>#su', $onPortfolio, 'El botón móvil dice dónde está la persona.');
  }

  public function testACargoThatOnlySeesItsOwnDoesNotReadTeamTitles(): void
  {
    [, $policy] = $this->adminWithTasks();
    $_SESSION['scm_user_cargo'] = '9';
    $menu = CommercialDashboardView::renderTabs(['actualizaciones', 'avisos'], 'inicio', [], [], 'http://x', [], $policy);
    self::assertStringContainsString('<span>Actualizaciones de inmuebles</span></div>', $menu);
    self::assertStringContainsString('<span>Avisos en fachada</span></div>', $menu);
    self::assertStringNotContainsString('del equipo', $menu);
  }

  public function testRecordsAreNotRepeatedForACargoThatOnlySeesItsOwn(): void
  {
    [, $policy] = $this->adminWithTasks();
    $views = ['cotizaciones', 'estudios', 'mandatos', 'cierres', 'anadir_aviso'];
    $team = CommercialDashboardView::renderTabs($views, 'inicio', [], [], 'http://x', [], $policy);
    self::assertStringContainsString('<span>Registros</span></div>', $team, 'Quien ve todo el equipo conserva Registros.');
    self::assertStringContainsString('<span>Hojas de cierre</span>', $team);

    $_SESSION['scm_user_cargo'] = '9';
    $own = CommercialDashboardView::renderTabs($views, 'inicio', [], [], 'http://x', [], $policy);
    self::assertStringContainsString('Mis cotizaciones', $own);
    self::assertStringNotContainsString('<span>Registros</span></div>', $own, 'Registros abriría lo mismo que Mi portafolio.');
    self::assertStringNotContainsString('<span>Hojas de cierre</span>', $own);
    self::assertStringNotContainsString('href="http://x/index.php?tab=cotizaciones"', $own, 'Tampoco en el menú móvil.');
    self::assertStringContainsString('Añadir aviso', $own);
  }

  public function testMenuOnlyOffersThePortfolioEntriesTheCargoCanOpen(): void
  {
    [, $policy] = $this->adminWithTasks();
    $html = CommercialDashboardView::renderTabs(['inicio', 'mis_tickets'], 'inicio', [], [], 'http://x', [], $policy);
    self::assertStringContainsString('Mis tareas', $html);
    self::assertStringNotContainsString('Inmuebles por vencer', $html);
    self::assertStringNotContainsString('Mis precaptaciones', $html);
    self::assertStringNotContainsString('data-commercial-menu-section="tareas"', $html);
  }

  public function testMyTasksPageNeverShowsTheTeamAudit(): void
  {
    [, $policy] = $this->adminWithTasks();
    $sla = ['atrasados' => 2, 'porcentaje_cumplimiento' => 50];
    $home = ['sla_summary' => ['atrasados' => 163], 'overdue_advisors' => [['id' => '900', 'name' => 'Otra persona', 'count' => 9]]];

    $mine = CommercialDashboardView::renderTickets('mis_tickets', ['sla_summary' => $sla, 'effective_bucket' => 'abiertos'], [], [], [], [], $policy, 'http://x', $home);
    self::assertStringContainsString('Ver mis atrasadas (2)', $mine);
    self::assertStringContainsString('tab=mis_tickets&amp;sla_filter=atrasado', htmlspecialchars(html_entity_decode($mine)));
    self::assertStringNotContainsString('btn-open-drawer', $mine);
    self::assertStringNotContainsString('Otra persona', $mine);

    $postponed = CommercialDashboardView::renderTickets('mis_tickets', ['effective_bucket' => 'postergados'], [], [], [], [], $policy, 'http://x', $home);
    self::assertStringNotContainsString('(163)', $postponed, 'Sin indicadores propios no se usan los del equipo.');

    $team = CommercialDashboardView::renderTickets('abiertos', ['sla_summary' => $sla], [], [], [], [], $policy, 'http://x', $home);
    self::assertStringContainsString('btn-open-drawer', $team);
  }

  public function testMyTasksOffersAllMyTasksInAnyStatus(): void
  {
    [, $policy] = $this->adminWithTasks();
    $counts = ['abiertos' => 16, 'postergados' => 6, 'cerrados' => 1321, 'mis_tickets' => 1343];
    $all = CommercialDashboardView::renderTickets('mis_tickets', ['effective_bucket' => 'mis_tickets', 'bucket_counts' => $counts], [], [], [], [], $policy, 'http://x');
    self::assertMatchesRegularExpression('#mis_bucket=todas[^>]*bg-inverse-surface[^>]*>\s*<span>Todas</span>\s*<span[^>]*>1,343</span>#u', html_entity_decode($all));
    self::assertStringContainsString('name="mis_bucket" value="mis_tickets"', $all, 'Filtrar no pierde la pestaña Todas.');

    $open = CommercialDashboardView::renderTickets('mis_tickets', ['effective_bucket' => 'abiertos', 'bucket_counts' => $counts], [], [], [], [], $policy, 'http://x');
    self::assertMatchesRegularExpression('#mis_bucket=abiertos[^>]*bg-inverse-surface#u', html_entity_decode($open), 'Abiertas sigue siendo la de entrada.');

    $bucket = new \ReflectionMethod(CommercialTicketsRepository::class, 'effectiveTicketBucket');
    $repository = (new \ReflectionClass(CommercialTicketsRepository::class))->newInstanceWithoutConstructor();
    self::assertSame('mis_tickets', $bucket->invoke($repository, 'mis_tickets', ['mis_bucket' => 'todas']));
    self::assertSame('mis_tickets', $bucket->invoke($repository, 'mis_tickets', ['mis_bucket' => 'mis_tickets']));
    self::assertSame('abiertos', $bucket->invoke($repository, 'mis_tickets', []));
  }

  public function testPortfolioUpdatesAndSignsHideTheTeamControls(): void
  {
    [, $policy] = $this->adminWithTasks();
    foreach (['renderPropertyUpdatesPage' => 'Inmuebles por vencer', 'renderSignsPage' => 'Avisos pendientes'] as $method => $title) {
      $mine = CommercialDashboardView::$method(['portafolio' => '1'], [['id' => '900', 'name' => 'Ana']], [], $policy);
      self::assertStringContainsString($title, $mine);
      self::assertStringContainsString('name="portafolio" value="1"', $mine, 'El filtro de la pantalla conserva el alcance personal.');
      self::assertStringNotContainsString('name="id_empleado"', $mine);

      $team = CommercialDashboardView::$method([], [['id' => '900', 'name' => 'Ana']], [], $policy);
      self::assertStringNotContainsString($title, $team);
      self::assertStringNotContainsString('name="portafolio"', $team);
    }
  }

  public function testMyPrecaptacionesAskThePanelForThePersonalMode(): void
  {
    self::assertStringContainsString('portafolio=1', CommercialDashboardView::renderPrecaptacion('http://x', ['portafolio' => '1']));
    self::assertStringNotContainsString('portafolio', CommercialDashboardView::renderPrecaptacion('http://x', []));
  }

  /** Antes, una tarea vencida salía «0 / 30 días · OK» en Todas las tareas y en Mis tareas › Todas. */
  public function testAllTasksShowTheSameTermAsOpenTasksAndCanBeFilteredByIt(): void
  {
    [$db] = $this->adminWithTasks();
    $old = strtotime('-400 days');
    $late = ['fecha' => $old, 'fecha_actualizacion' => $old, 'cct_created' => date('Y-m-d H:i:s', $old), 'cct_modified' => date('Y-m-d H:i:s', $old)];
    $db->update('wp_jet_cct_tickets', $late, ['_ID' => 1]);
    $db->update('wp_jet_cct_tickets', $late + ['estado' => 'Cerrado'], ['_ID' => 2]);
    $db->update('wp_jet_cct_tickets', $late + ['estado_administrativo' => 'Postergado'], ['_ID' => 5]);
    $repository = new CommercialTicketsRepository($db);
    $status = static fn(array $result): array => array_column($result['rows'], 'scm_sla_status', '_ID');

    $open = $repository->search('abiertos')['rows'];
    $all = $repository->search('todas');
    $term = static fn(array $rows): array => array_intersect_key(array_column($rows, null, '_ID')[1], array_flip(['scm_sla_status', 'scm_attention_days', 'scm_sla_due_days']));
    self::assertSame('atrasado', $status($all)[1]);
    self::assertSame($term($open), $term($all['rows']), 'El mismo plazo que en Abiertas.');
    self::assertSame(['cerrado', 'cerrado', 'postergado'], [$status($all)[2], $status($all)[4], $status($all)[5]], 'Lo que cerró o postergó el estado general o el administrativo no sale vencido.');
    self::assertArrayNotHasKey('sla_summary', $all);

    $mine = ['id_empleado' => '999', 'mis_bucket' => 'todas'];
    self::assertSame('atrasado', $status($repository->search('mis_tickets', $mine))[1]);
    self::assertSame([1 => 'atrasado'], $status($repository->search('mis_tickets', $mine + ['sla_filter' => 'atrasado'])));
    self::assertSame([1 => 'atrasado'], $status($repository->search('todas', ['sla_filter' => 'atrasado'])));
    $onTime = $repository->search('todas', ['sla_filter' => 'al_dia']);
    self::assertSame(['al_dia'], array_values(array_unique($status($onTime))));
    self::assertSame(count($onTime['rows']), $onTime['pagination']['total']);
  }
}
