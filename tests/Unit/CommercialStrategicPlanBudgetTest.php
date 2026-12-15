<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Profile\BudgetReportCache;
use SCM\Commercial\Strategy\StrategicPlanBudget;
use SCM\Commercial\Strategy\StrategicPlanRepository;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Api\CommercialActionRouter;
use SCM\Views\CommercialToolsView;
use Tests\Fixtures\StrategicPlanDatabase;

require_once dirname(__DIR__) . '/Fixtures/StrategicPlanDatabase.php';

/** Metas del Plan estratégico vinculadas al presupuesto de Reportes (StrategicPlanBudget). */
final class CommercialStrategicPlanBudgetTest extends TestCase
{
  private array $previousSession = [];
  private Database $db;
  private Settings $settings;
  /** @var array<string,int> */
  private array $ids;
  private string $cacheDir;
  private int $calls = 0;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    $this->db = StrategicPlanDatabase::create();
    $this->settings = StrategicPlanDatabase::settings($this->db);
    $this->ids = StrategicPlanDatabase::seed($this->db);
    $this->cacheDir = sys_get_temp_dir() . '/scm-plan-budget-test-' . bin2hex(random_bytes(4));
    StrategicPlanDatabase::login('13', '101');
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
    foreach (glob($this->cacheDir . '/*') ?: [] as $file) @unlink($file);
    @rmdir($this->cacheDir);
  }

  private function plan(): StrategicPlanRepository
  {
    return new StrategicPlanRepository($this->db);
  }

  private function budget(?StrategicPlanRepository $plan = null): StrategicPlanBudget
  {
    return new StrategicPlanBudget($this->settings, $plan ?? $this->plan(), $this->db, StrategicPlanDatabase::budgetReport($this->calls), new BudgetReportCache($this->cacheDir));
  }

  public function testPeriodMonthsAndFiguresOfAnActivity(): void
  {
    self::assertSame(range(1, 12), StrategicPlanBudget::periodMonths('Anual', ''));
    self::assertSame(range(7, 12), StrategicPlanBudget::periodMonths('Semestral', 'S2'));
    self::assertSame([4, 5, 6], StrategicPlanBudget::periodMonths('Trimestral', 'T2'));
    self::assertSame([3], StrategicPlanBudget::periodMonths('Mensual', 'Marzo'));
    self::assertSame(12, StrategicPlanBudget::cutoff(2025, strtotime('2026-12-15 12:00:00')));
    self::assertSame(12, StrategicPlanBudget::cutoff(2026, strtotime('2026-12-15 12:00:00')));
    self::assertSame(3, StrategicPlanBudget::cutoff(2027, strtotime('2027-03-02 12:00:00')));
    self::assertSame(0, StrategicPlanBudget::cutoff(2028, strtotime('2027-03-02 12:00:00')));

    $months = [];
    foreach (range(1, 3) as $m) $months[$m] = ['target' => 10, 'done' => 4 * $m];
    $activity = ['targets' => array_fill(1, 12, 10.0), 'months' => $months];
    // Meta de todo el semestre; ejecutado solo hasta el corte (marzo).
    self::assertSame(['target' => 60.0, 'done' => 24.0, 'pct' => 40.0], StrategicPlanBudget::figures($activity, range(1, 6), 3));
    // La oferta es un inventario: meta del último mes y ejecutado del último mes con corte.
    self::assertSame(['target' => 10.0, 'done' => 12.0, 'pct' => 120.0], StrategicPlanBudget::figures($activity + ['stock' => true], range(1, 6), 3));
  }

  public function testLinkedGoalTakesBudgetAndExecutionFromReportes(): void
  {
    $budget = $this->budget();
    $activities = $budget->activities(2026);
    self::assertSame(['Avisos nuevos', 'Captaciones (en valor $)', 'Precaptaciones'], array_column($activities, 'nombre'));
    self::assertSame('Precaptaciones|cantidad', $activities[2]['valor']);

    self::assertTrue($budget->setLink($this->ids['meta'], 'Precaptaciones|cantidad', 7));
    self::assertFalse($budget->setLink($this->ids['meta'], 'Precaptaciones|cantidad', 7), 'Sin cambios no vuelve a guardar.');
    self::assertSame([$this->ids['meta'] => ['actividad' => 'Precaptaciones', 'tipo_valor' => 'cantidad']], $budget->links());

    // Objetivo anual de 2026: presupuesto de la empresa (15 al mes) y ejecutado (12 al mes) de los 12 meses.
    $sync = $budget->sync(2026, '101', false, [], strtotime('2026-12-15 12:00:00'));
    self::assertSame([1, 1, []], [$sync['vinculadas'], $sync['actualizadas'], $sync['sin_presupuesto']]);
    $goal = $this->plan()->find('metas', $this->ids['meta']);
    self::assertSame(['180', '144', '101', 'En Proceso'], [$goal['valor_meta'], $goal['valor_actual'], $goal['cct_author_id'], $goal['estado']]);
    $again = $this->budget()->sync(2026, '101', false, [], strtotime('2026-12-15 12:00:00'));
    self::assertSame(0, $again['actualizadas'], 'Con las mismas cifras no se toca la meta.');
    self::assertSame(0, $this->calls, 'La segunda vez sale de la caché.');
    self::assertSame(['actividad' => 'Precaptaciones', 'tipo_valor' => 'cantidad', 'periodo' => '2026'], $budget->describe([$this->ids['meta']])[$this->ids['meta']]);

    // Una actividad sin presupuesto ese año deja la meta como estaba.
    $budget->setLink($this->ids['meta2'], 'Club PPH|cantidad', 7);
    $missing = $this->budget()->sync(2026, '101');
    self::assertSame(['Club PPH'], $missing['sin_presupuesto']);
    self::assertSame('950', $this->plan()->find('metas', $this->ids['meta2'])['valor_meta']);

    $this->expectExceptionMessage('Elige una actividad del presupuesto válida.');
    $budget->setLink($this->ids['meta'], 'Precaptaciones|otra', 7);
  }

  public function testSemesterObjectiveAndCopiedGoalsKeepTheActivity(): void
  {
    $plan = $this->plan();
    $objective = $plan->save('objetivos', 0, ['nombre_objetivo' => 'Captar más', 'perspectiva' => 'Gestión Comercial', 'periodo_tipo' => 'Semestral', 'periodo_parte' => 'S2', 'anio' => '2026'], '101');
    $goal = $plan->save('metas', 0, ['nombre_meta' => 'Captaciones en valor', 'id_objetivo' => (string) $objective, 'valor_meta' => '1', 'valor_actual' => '0', 'estado' => 'En Proceso'], '101');
    $budget = $this->budget($plan);
    $budget->setLink($goal, 'Captaciones|valor', 7);
    $budget->sync(2026, '101', false, [$goal], strtotime('2026-12-15 12:00:00'));
    $row = $plan->find('metas', $goal);
    self::assertSame(['6000000', '5400000'], [$row['valor_meta'], $row['valor_actual']], 'Solo julio a diciembre.');

    $copy = $plan->copyObjective($objective, 2027, '101');
    self::assertSame(1, $budget->copyLinks($copy['pares'], 7));
    $newGoal = (int) array_values($copy['pares'])[0];
    self::assertSame(['actividad' => 'Captaciones', 'tipo_valor' => 'valor', 'periodo' => 'S2 2027'], $budget->describe([$newGoal])[$newGoal]);
  }

  public function testLinkedGoalStateFollowsTheFigures(): void
  {
    self::assertSame('Sin realizar', StrategicPlanBudget::stateFor(['target' => 10.0, 'done' => 0.0, 'pct' => 0.0]));
    self::assertSame('En Proceso', StrategicPlanBudget::stateFor(['target' => 10.0, 'done' => 9.99, 'pct' => 99.9]));
    self::assertSame('Realizado', StrategicPlanBudget::stateFor(['target' => 10.0, 'done' => 10.0, 'pct' => 100.0]));
    self::assertSame('En Proceso', StrategicPlanBudget::stateFor(['target' => 0.0, 'done' => 4.0, 'pct' => null]), 'Sin meta no se da por cumplida.');

    // Avisos nuevos: la empresa ejecuta 36 de 24 en el año: la meta pasa sola a Realizado.
    $budget = $this->budget();
    $budget->setLink($this->ids['meta2'], 'Avisos nuevos|cantidad', 7);
    self::assertSame(1, $budget->sync(2026, '101', false, [], strtotime('2026-12-15 12:00:00'))['actualizadas']);
    $goal = $this->plan()->find('metas', $this->ids['meta2']);
    self::assertSame(['24', '36', 'Realizado'], [$goal['valor_meta'], $goal['valor_actual'], $goal['estado']]);

    // Una meta sin vincular sigue con el estado que le pongan.
    self::assertSame('En Proceso', $this->plan()->find('metas', $this->ids['meta'])['estado']);
  }

  public function testResponsiblesSeeTheirOwnBudgetInTheActivity(): void
  {
    $budget = $this->budget();
    $budget->setLink($this->ids['meta'], 'Precaptaciones|cantidad', 7);
    $groups = $budget->people($this->ids['tarea'], null);
    self::assertCount(1, $groups, 'Solo la meta vinculada.');
    self::assertSame(['Cerrar 30 arriendos', 'Precaptaciones', '2026'], [$groups[0]['meta'], $groups[0]['actividad'], $groups[0]['periodo']]);
    self::assertSame([['nombre' => 'Funcionario de prueba', 'target' => 120.0, 'done' => 96.0, 'pct' => 80.0, 'sin_presupuesto' => false]], $groups[0]['personas']);
    self::assertSame([], $budget->people($this->ids['tarea'], ['Segundo consultor'])[0]['personas'], 'Solo los responsables pedidos.');
  }

  public function testEndpointsCheckPermissionsAndSavingLinksTheGoal(): void
  {
    foreach (['commercial_plan_budget_activities' => 'budgetActivities', 'commercial_plan_budget_sync' => 'budgetSync', 'commercial_plan_budget_people' => 'budgetPeople'] as $action => $method) {
      self::assertSame($method, CommercialActionRouter::STRATEGY_ACTIONS[$action]);
    }
    // Vincular es de quien edita el plan.
    self::assertSame(403, self::endpoint('8', '101', 'Funcionario de prueba', 'commercial_plan_budget_activities', ['anio' => '2026'])['status']);
    $activities = self::endpoint('7', '202', 'Segundo consultor', 'commercial_plan_budget_activities', ['anio' => '2026']);
    self::assertSame(200, $activities['status']);
    self::assertSame(['Avisos nuevos|cantidad', 'Captaciones|valor', 'Precaptaciones|cantidad'], array_column($activities['json']['data']['actividades'], 'valor'));
    // Volver a consultar Reportes, también.
    self::assertSame(403, self::endpoint('9', '101', 'Funcionario de prueba', 'commercial_plan_budget_sync', ['anio' => '2026', 'refresh' => '1'])['status']);
    self::assertSame(200, self::endpoint('9', '101', 'Funcionario de prueba', 'commercial_plan_budget_sync', ['anio' => '2026'])['status']);

    $save = self::endpoint('13', '101', 'Funcionario de prueba', 'commercial_plan_save', ['tipo' => 'metas', 'id' => 1, 'anio' => '2026', 'data' => json_encode([
      'nombre_meta' => 'Cerrar 30 arriendos', 'id_objetivo' => '1', 'valor_actual' => '12', 'valor_meta' => '30', 'unidad' => '%', 'fecha_limite' => '2026-02-28', 'estado' => 'En Proceso', 'presupuesto' => 'Precaptaciones|cantidad',
    ])]);
    self::assertSame(200, $save['status']);
    self::assertSame('Guardado con las cifras del presupuesto.', $save['json']['data']['message']);
    // Vinculada, su estado ya no se cambia a mano; sin vincular, sí.
    $links = ['_presupuesto' => ['1' => ['actividad' => 'Precaptaciones', 'tipo_valor' => 'cantidad']]];
    $locked = self::endpoint('13', '101', 'Funcionario de prueba', 'commercial_plan_status', ['tipo' => 'metas', 'id' => 1, 'estado' => 'Realizado'] + $links);
    self::assertSame(422, $locked['status']);
    self::assertStringContainsString('los calcula el sistema', $locked['json']['data']['message']);
    self::assertSame(200, self::endpoint('13', '101', 'Funcionario de prueba', 'commercial_plan_status', ['tipo' => 'metas', 'id' => 2, 'estado' => 'Realizado'] + $links)['status']);

    // El presupuesto de los responsables: el responsable ve el suyo; otro funcionario sin Presupuesto y resultado, no.
    self::assertSame(403, self::endpoint('9', '202', 'Segundo consultor', 'commercial_plan_budget_people', ['id' => 1])['status']);
    $own = self::endpoint('9', '101', 'Funcionario de prueba', 'commercial_plan_budget_people', ['id' => 1]);
    self::assertSame([200, false], [$own['status'], $own['json']['data']['todos']]);
  }

  public function testViewSaysWhichBudgetLinksTheRoleSees(): void
  {
    $admin = CommercialToolsView::context('plan_estrategico', new CommercialAccessPolicy($this->settings, $this->db, ['13']), $this->db, $this->settings);
    self::assertSame(['informe' => true, 'gerenciales' => true, 'personas_todos' => true], $admin['plan']['budget']);
    $html = CommercialToolsView::render('plan_estrategico', null, 'http://panel.test/public', $admin);
    self::assertStringContainsString('data-plan-budget="{&quot;informe&quot;:&quot;http://panel.test/public/index.php?tab=presupuesto_resultado&quot;,&quot;gerenciales&quot;:&quot;https://reportes-gerenciales-skc.netlify.app/dashboard/informe-anual&quot;,&quot;personas_todos&quot;:true}"', $html);
    self::assertStringContainsString('data-plan-budget-sync', $html);
    self::assertStringContainsString('data-plan-people-dialog', $html);

    StrategicPlanDatabase::login('7', '202', 'Segundo consultor');
    $editor = CommercialToolsView::context('plan_estrategico', new CommercialAccessPolicy($this->settings, $this->db, ['13']), $this->db, $this->settings);
    self::assertSame(['informe' => false, 'gerenciales' => false, 'personas_todos' => false], $editor['plan']['budget']);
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
}
