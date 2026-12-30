<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Strategy\StrategicPlanRepository;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Api\CommercialActionRouter;
use SCM\Views\CommercialToolsView;
use Tests\Fixtures\StrategicPlanDatabase;

require_once dirname(__DIR__) . '/Fixtures/StrategicPlanDatabase.php';

/** Plan estratégico por años, cambios rápidos de estado y copia de objetivos a otro año. */
final class CommercialStrategicPlanYearsTest extends TestCase
{
  private array $previousSession = [];
  private Database $db;
  private Settings $settings;
  /** @var array<string,int> */
  private array $ids;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    $this->db = StrategicPlanDatabase::create();
    $this->settings = StrategicPlanDatabase::settings($this->db);
    $this->ids = StrategicPlanDatabase::seed($this->db);
    StrategicPlanDatabase::login('13', '101');
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  private function plan(): StrategicPlanRepository
  {
    return new StrategicPlanRepository($this->db);
  }

  /** Un objetivo de 2025 con una meta y una tarea, para comparar con los de 2026 de la semilla. @return array{objetivo:int,meta:int,tarea:int} */
  private function seed2025(): array
  {
    $plan = $this->plan();
    $objective = $plan->save('objetivos', 0, ['nombre_objetivo' => 'Plan 2025', 'perspectiva' => 'Gestión Comercial', 'periodo_tipo' => 'Semestral', 'periodo_parte' => 'S2', 'anio' => '2025'], '101');
    $goal = $plan->save('metas', 0, ['nombre_meta' => 'Meta 2025', 'id_objetivo' => (string) $objective, 'valor_meta' => '10', 'valor_actual' => '5', 'fecha_limite' => '2025-12-31', 'estado' => 'En Proceso'], '101');
    $task = $plan->save('tareas', 0, ['nombre_tarea' => 'Tarea 2025', 'id_meta' => [(string) $goal], 'responsable' => ['Funcionario de prueba'], 'estado' => 'Pendiente'], '101');
    return ['objetivo' => $objective, 'meta' => $goal, 'tarea' => $task];
  }

  public function testYearComesFromThePeriodAndTheChainUpToTheObjective(): void
  {
    self::assertSame(2026, StrategicPlanRepository::yearOfPeriod('2026'));
    self::assertSame(2025, StrategicPlanRepository::yearOfPeriod('S1 2025'));
    self::assertSame(2027, StrategicPlanRepository::yearOfPeriod('Marzo 2027'));
    self::assertSame(2024, StrategicPlanRepository::yearOfPeriod('', '2024-05-01 10:00:00'), 'Sin año en el periodo, el de su creación.');
    self::assertSame(0, StrategicPlanRepository::yearOfPeriod('Q1'));
    self::assertSame('T3', StrategicPlanRepository::periodPart('Trimestral', 'T3 2026'));
    self::assertSame('', StrategicPlanRepository::periodPart('Anual', '2026'));
    self::assertSame('S1 2026', StrategicPlanRepository::periodValue('Semestral', 'S1', 2026));
    self::assertSame('2026', StrategicPlanRepository::periodValue('Anual', 'S1', 2026));

    $old = $this->seed2025();
    $plan = $this->plan();
    self::assertSame('S2 2025', $this->db->getVar('SELECT periodo_valor FROM wp_jet_cct_objetivos WHERE _ID = ' . $old['objetivo']));
    self::assertSame([2025], $plan->yearsOf('tareas', $old['tarea']));
    self::assertSame([2026], $plan->yearsOf('campanas', $this->ids['campana']));

    // Cada lista se filtra por el año; sin año, todo el plan.
    self::assertSame([$old['objetivo']], array_column($plan->list('objetivos', ['anio' => '2025'], ''), 'id'));
    self::assertCount(2, $plan->list('objetivos', ['anio' => 2026], ''));
    self::assertCount(3, $plan->list('objetivos', [], ''));
    self::assertSame([$old['meta']], array_column($plan->list('metas', ['anio' => '2025'], ''), 'id'));
    self::assertSame([$old['tarea']], array_column($plan->list('mis_tareas', ['anio' => '2025'], 'Funcionario de prueba'), 'id'));
    self::assertSame([$this->ids['tarea']], array_column($plan->list('mis_tareas', ['anio' => '2026'], 'Funcionario de prueba'), 'id'));
    self::assertSame([], $plan->list('campanas', ['anio' => '2025'], ''));
    $objective = $plan->list('objetivos', ['anio' => '2025'], '')[0];
    self::assertSame([2025, 'S2', 50], [$objective['anio'], $objective['periodo_parte'], $objective['avance']]);
    $gestiones = $plan->list('gestiones', ['anio' => '2025'], '');
    self::assertSame(['Gestión de Mercadeo' => 0, 'Gestión Comercial' => 1], array_column($gestiones, 'objetivos_total', 'nombre'), 'La gestión cuenta solo sus objetivos del año.');

    $summary = $plan->summary('Funcionario de prueba', (int) strtotime('2026-03-15 10:00:00'), 2025);
    self::assertSame([1, 1, 1, 1, 0, 1], [$summary['objetivos'], $summary['metas'], $summary['metas_vencidas'], $summary['tareas'], $summary['campanas'], $summary['mis_pendientes']]);
    self::assertSame(2, $plan->summary('Funcionario de prueba', null, 2026)['objetivos']);

    $years = $plan->years((int) strtotime('2026-03-15 10:00:00'));
    self::assertSame([['anio' => 2025, 'objetivos' => 1], ['anio' => 2026, 'objetivos' => 2], ['anio' => 2027, 'objetivos' => 0]], $years, 'Incluye el año en curso y el siguiente.');

    // Metas vencidas: fecha límite pasada y sin realizar.
    self::assertSame([$this->ids['meta']], array_column($plan->list('metas', ['anio' => '2026', 'vencidas' => '1'], '', (int) strtotime('2026-03-15 10:00:00')), 'id'));
  }

  public function testObjectiveFormRequiresYearAndPartOfTheYear(): void
  {
    $plan = $this->plan();
    $base = ['nombre_objetivo' => 'X', 'perspectiva' => 'Gestión Comercial'];
    foreach ([[['anio' => ''], 'Elige el año del objetivo.'], [['anio' => '2026', 'periodo_tipo' => 'Trimestral'], 'Elige el trimestre del objetivo.'], [['anio' => '2026', 'periodo_tipo' => 'Mensual', 'periodo_parte' => 'S1'], 'Elige el mes del objetivo.']] as [$input, $message]) {
      try {
        $plan->save('objetivos', 0, $base + $input, '101');
        self::fail('Debía rechazar: ' . $message);
      } catch (\InvalidArgumentException $exception) {
        self::assertSame($message, $exception->getMessage());
      }
    }
    $id = $plan->save('objetivos', 0, $base + ['anio' => '2027', 'periodo_tipo' => 'Mensual', 'periodo_parte' => 'Marzo'], '101');
    self::assertSame('Marzo 2027', $this->db->getVar('SELECT periodo_valor FROM wp_jet_cct_objetivos WHERE _ID = ' . $id));
    // Sin el campo anio (como el plugin) se guarda el periodo tal cual.
    $legacy = $plan->save('objetivos', 0, $base + ['periodo_tipo' => 'Anual', 'periodo_valor' => '2024'], '101');
    self::assertSame('2024', $this->db->getVar('SELECT periodo_valor FROM wp_jet_cct_objetivos WHERE _ID = ' . $legacy));
  }

  public function testQuickStatusAndCopyToAnotherYear(): void
  {
    $plan = $this->plan();
    self::assertSame('Cerrar 30 arriendos', $plan->setStatus('metas', $this->ids['meta'], 'Realizado', '30', '101'));
    $goal = $this->db->getRow('SELECT estado, valor_actual, valor_meta, cct_author_id FROM wp_jet_cct_metas WHERE _ID = ' . $this->ids['meta']);
    self::assertSame(['Realizado', '30', '30', '101'], [$goal['estado'], $goal['valor_actual'], $goal['valor_meta'], $goal['cct_author_id']]);
    $plan->setStatus('tareas', $this->ids['tarea2'], 'Completado', null, '101');
    self::assertSame('Completado', $this->db->getVar('SELECT estado FROM wp_jet_cct_tareas WHERE _ID = ' . $this->ids['tarea2']));
    foreach ([['tareas', 'Realizado'], ['objetivos', 'Realizado']] as [$table, $state]) {
      try {
        $plan->setStatus($table, $this->ids['tarea'], $state, null, '101');
        self::fail('Estado inválido aceptado.');
      } catch (\InvalidArgumentException) {
        self::assertTrue(true);
      }
    }

    $copy = $this->plan()->copyObjective($this->ids['objetivo'], 2027, '202');
    self::assertSame(2, $copy['metas']);
    $objective = $this->db->getRow('SELECT * FROM wp_jet_cct_objetivos WHERE _ID = ' . $copy['id']);
    self::assertSame(['Aumentar cierres de arriendo', '2027', 'Gestión Comercial', '202'], [$objective['nombre_objetivo'], $objective['periodo_valor'], $objective['perspectiva'], $objective['cct_author_id']]);
    $goals = $this->db->getResults('SELECT * FROM wp_jet_cct_metas WHERE id_objetivo = ' . $copy['id'] . ' ORDER BY _ID');
    self::assertSame(['Cerrar 30 arriendos', 'Estudios presentados'], array_column($goals, 'nombre_meta'));
    self::assertSame(['0', '0'], array_column($goals, 'valor_actual'));
    self::assertSame(['Sin realizar', 'Sin realizar'], array_column($goals, 'estado'));
    self::assertSame(['2027-02-28', '2027-12-31'], array_map(static fn(array $goal): string => StrategicPlanRepository::dateOf((int) $goal['fecha_limite']), $goals), 'La fecha límite se corre al año nuevo.');
    self::assertSame([], $this->plan()->list('tareas', ['anio' => '2027'], ''), 'Las tareas no se copian.');
    $this->expectExceptionMessage('El objetivo ya es de 2026. Elige otro año.');
    $this->plan()->copyObjective($this->ids['objetivo'], 2026, '202');
  }

  public function testViewOpensOnTheCurrentYearWithClickableIndicators(): void
  {
    $policy = new CommercialAccessPolicy($this->settings, $this->db, ['13']);
    $html = CommercialToolsView::render('plan_estrategico', null, '', CommercialToolsView::context('plan_estrategico', $policy, $this->db, $this->settings));
    $year = StrategicPlanRepository::currentYear();
    self::assertStringContainsString('data-plan-year-current="' . $year . '"', $html);
    self::assertStringContainsString('data-plan-year="' . $year . '" aria-pressed="true"', $html);
    self::assertStringContainsString('data-plan-year="' . ($year + 1) . '"', $html, 'Siempre se puede planear el año siguiente.');
    foreach (['mis_tareas', 'objetivos', 'metas', 'metas_vencidas', 'tareas', 'campanas'] as $open) {
      self::assertStringContainsString('data-plan-open="' . $open . '"', $html);
    }
    self::assertStringContainsString('data-plan-goal-dialog', $html);
    self::assertStringContainsString('data-plan-copy-dialog', $html);
  }

  /** @return array{status:int,json:array<string,mixed>,state:array<string,mixed>} */
  private static function endpoint(string $cargo, string $employee, string $name, string $action, array $input = []): array
  {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/Fixtures/strategy-endpoint.php') . ' '
      . implode(' ', array_map('escapeshellarg', [$cargo, $employee, $name, $action, base64_encode(json_encode($input, JSON_THROW_ON_ERROR))]));
    $lines = preg_split('/\R/', trim((string) shell_exec($command))) ?: [];
    $status = (int) array_pop($lines);
    $state = json_decode((string) array_pop($lines), true) ?: [];
    return ['status' => $status, 'json' => json_decode(implode("\n", $lines), true) ?: [], 'state' => $state];
  }

  public function testStatusAndCopyEndpointsCheckPermissions(): void
  {
    self::assertSame('status', CommercialActionRouter::STRATEGY_ACTIONS['commercial_plan_status']);
    self::assertSame('copy', CommercialActionRouter::STRATEGY_ACTIONS['commercial_plan_copy']);
    // El responsable de la tarea cambia su estado sin poder editar el plan; otro funcionario no.
    $own = self::endpoint('9', '101', 'Funcionario de prueba', 'commercial_plan_status', ['tipo' => 'tareas', 'id' => 1, 'estado' => 'En Proceso', 'anio' => '2026']);
    self::assertSame(200, $own['status']);
    self::assertSame('En Proceso', $own['state']['tareas'][0]['estado']);
    self::assertSame(2, $own['json']['data']['summary']['objetivos']);
    self::assertSame(403, self::endpoint('9', '202', 'Segundo consultor', 'commercial_plan_status', ['tipo' => 'tareas', 'id' => 1, 'estado' => 'Completado'])['status']);
    // Las metas y la copia exigen plan_estrategico_editar.
    self::assertSame(403, self::endpoint('9', '101', 'Funcionario de prueba', 'commercial_plan_status', ['tipo' => 'metas', 'id' => 1, 'estado' => 'Realizado'])['status']);
    self::assertSame(403, self::endpoint('9', '101', 'Funcionario de prueba', 'commercial_plan_copy', ['id' => 1, 'anio_destino' => '2027'])['status']);
    $copy = self::endpoint('7', '202', 'Segundo consultor', 'commercial_plan_copy', ['id' => 1, 'anio_destino' => '2027', 'anio' => '2027']);
    self::assertSame(200, $copy['status']);
    self::assertSame(4, $copy['state']['metas']);
    self::assertSame([1, 2], [$copy['json']['data']['summary']['objetivos'], $copy['json']['data']['summary']['metas']]);
    self::assertContains(['anio' => 2027, 'objetivos' => 1], $copy['json']['data']['anios']);
    // La lista devuelve los años y filtra por el del selector.
    $list = self::endpoint('9', '101', 'Funcionario de prueba', 'commercial_plan_list', ['lista' => 'objetivos', 'anio' => '2030']);
    self::assertSame([200, []], [$list['status'], $list['json']['data']['rows']]);
    self::assertArrayHasKey('anios', $list['json']['data']);
  }
  public function testManagementsAreCreatedEditedAndDeletedFromThePlan(): void
  {
    $plan = $this->plan();
    $id = $plan->save('gestiones', 0, ['nombre' => 'Gestión Financiera', 'definicion' => 'Rentabilidad', 'alcance' => 'Toda la empresa'], '101');
    $names = array_column($plan->list('gestiones', [], ''), 'alcance', 'nombre');
    self::assertSame('Toda la empresa', $names['Gestión Financiera'] ?? null);

    // Renombrar la gestión en uso la cambia también en sus objetivos.
    $used = array_values(array_filter($plan->list('gestiones', [], ''), static fn(array $row): bool => $row['nombre'] === 'Gestión Comercial'))[0];
    $plan->save('gestiones', (int) $used['id'], ['nombre' => 'Gestión Comercial y Ventas', 'definicion' => '', 'alcance' => ''], '101');
    self::assertSame('Gestión Comercial y Ventas', $plan->find('objetivos', $this->ids['objetivo'])['perspectiva'] ?? null);

    self::assertSame('Gestión Financiera', $plan->delete('gestiones', $id, '101'));
    self::assertNotContains('Gestión Financiera', array_column($plan->list('gestiones', [], ''), 'nombre'));
    try {
      $plan->save('gestiones', 0, ['nombre' => 'gestión comercial y ventas'], '101');
      self::fail('No debe repetir el nombre.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('repetido', $exception->getMessage());
    }
    $this->expectExceptionMessage('lo usan');
    $plan->delete('gestiones', (int) $used['id'], '101');
  }

  public function testManagementReportsLinkOpensInANewTabWithPermission(): void
  {
    self::assertSame('https://reportes-gerenciales-skc.netlify.app/dashboard/informe-anual?anio=2026&actividad=Precaptaciones', \SCM\Views\CommercialDashboardView::managementReportsUrl(strtotime('2026-12-15 12:00:00')));
    $url = \SCM\Views\CommercialDashboardView::managementReportsUrl(strtotime('2026-12-15 12:00:00'), '2027', 'Captaciones');
    self::assertStringEndsWith('?anio=2027&actividad=Captaciones', $url, 'El plan estratégico pide su año y su actividad.');
    self::assertStringEndsWith('?anio=2026&actividad=Precaptaciones', \SCM\Views\CommercialDashboardView::managementReportsUrl(strtotime('2026-12-15 12:00:00'), ['x'], ['y']));
    self::assertContains('reportes_gerenciales', CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertFalse(\SCM\Views\CommercialDashboardView::canSeeManagementReports(null));
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Views/CommercialDashboardView.php');
    self::assertMatchesRegularExpression('/data-report-external="reportes_gerenciales" href="<\?php echo esc_url\(self::managementReportsEntryUrl\(\)\); \?>" target="_blank" rel="noopener noreferrer"/', $source);
  }
}
