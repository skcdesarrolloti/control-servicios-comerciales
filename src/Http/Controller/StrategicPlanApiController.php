<?php

declare(strict_types=1);

namespace SCM\Http\Controller;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Profile\BudgetReportCache;
use SCM\Commercial\Profile\CommercialBudgetReport;
use SCM\Commercial\Strategy\StrategicPlanBudget;
use SCM\Commercial\Strategy\StrategicPlanRepository;
use SCM\Core\Auth;
use SCM\Core\Csrf;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Response\JsonResponse;

/**
 * Endpoints de Herramientas › Plan estratégico (CommercialActionRouter::STRATEGY_ACTIONS). Todos validan el nonce y la
 * subpestaña; crear, editar y eliminar exigen plan_estrategico_editar. Registrar un avance o un resultado lo puede hacer
 * también quien figura como responsable de la tarea o la campaña. El plan no tiene datos reservados: lo que se lista lo
 * puede ver cualquiera con la subpestaña. El plan es por años: cada petición trae el año que se está viendo (anio) y
 * los indicadores que devuelve son de ese año.
 */
final class StrategicPlanApiController
{
  private Csrf $csrf;
  private CommercialAccessPolicy $policy;
  private StrategicPlanRepository $plan;
  private StrategicPlanBudget $budget;

  /**
   * @param array<string,mixed> $config
   * @param (\Closure():CommercialBudgetReport)|null $budgets API de Reportes (las pruebas pasan una de prueba)
   */
  public function __construct(Database $db, Settings $settings, Csrf $csrf, array $config, ?\Closure $budgets = null, ?BudgetReportCache $budgetCache = null)
  {
    $this->csrf = $csrf;
    $adminCargos = is_array($config['dashboard_admin_cargos'] ?? null) ? $config['dashboard_admin_cargos'] : ['11', '12', '13', '14'];
    $this->policy = new CommercialAccessPolicy($settings, $db, $adminCargos);
    $this->plan = new StrategicPlanRepository($db);
    $this->budget = new StrategicPlanBudget($settings, $this->plan, $db, $budgets, $budgetCache);
  }

  /** @param array<string,mixed> $input lista (mis_tareas, objetivos, metas, tareas, campanas), anio y filtros en `filters` (JSON). */
  public function list(array $input): never
  {
    $this->guard($input);
    $type = self::scalar($input['lista'] ?? '');
    $filters = self::json($input['filters'] ?? '');
    $filters['anio'] = $input['anio'] ?? ($filters['anio'] ?? '');
    try {
      $rows = $this->plan->list($type, $filters, Auth::user());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    JsonResponse::success(['lista' => $type, 'rows' => $this->withBudget($type, $rows), 'summary' => $this->summary($input), 'anios' => $this->plan->years()]);
  }

  /**
   * Metas: con qué actividad del presupuesto van (y su periodo). Tareas: si alguna de sus metas va vinculada, para
   * ofrecer el presupuesto de sus responsables.
   * @param list<array<string,mixed>> $rows @return list<array<string,mixed>>
   */
  private function withBudget(string $type, array $rows): array
  {
    if ($type === 'metas') {
      $links = $this->budget->describe(array_map(static fn(array $row): int => (int) $row['id'], $rows));
      foreach ($rows as &$row) $row['presupuesto'] = $links[(int) $row['id']] ?? null;
      unset($row);
    } elseif ($type === 'tareas' || $type === 'mis_tareas') {
      $links = $this->budget->links();
      foreach ($rows as &$row) {
        $row['presupuesto'] = array_filter((array) ($row['id_meta'] ?? []), static fn($goal): bool => isset($links[(int) $goal])) !== [];
      }
      unset($row);
    }
    return $rows;
  }

  /** @param array<string,mixed> $input tipo, id y los campos en `data` (JSON). */
  public function save(array $input): never
  {
    $this->guard($input);
    $this->requireEdit();
    $type = self::scalar($input['tipo'] ?? '');
    $id = (int) ($input['id'] ?? 0);
    try {
      $data = self::json($input['data'] ?? '');
      $id = $this->plan->save($type, $id, $data, $this->author());
      $message = $type === 'metas' && array_key_exists('presupuesto', $data) ? $this->linkGoal($id, self::scalar($data['presupuesto'])) : 'Guardado.';
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    JsonResponse::success(['id' => $id, 'message' => $message, 'options' => $this->plan->options(), 'summary' => $this->summary($input)]);
  }

  /** @param array<string,mixed> $input tipo e id. */
  public function delete(array $input): never
  {
    $this->guard($input);
    $this->requireEdit();
    $type = self::scalar($input['tipo'] ?? '');
    $id = (int) ($input['id'] ?? 0);
    try {
      $name = $this->plan->delete($type, $id, $this->author());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    // El plan no tiene historial propio: queda en el log del servidor quién eliminó qué.
    error_log(sprintf('[plan-estrategico] %s eliminó %s #%d «%s»', $this->author(), $type, $id, $name));
    if ($type === 'metas') $this->budget->setLink($id, '', Auth::userId());
    JsonResponse::success(['message' => 'Eliminado: ' . $name . '.', 'options' => $this->plan->options(), 'summary' => $this->summary($input)]);
  }

  /** @param array<string,mixed> $input id de la tarea, descripcion y finalizar (1/0). */
  public function progress(array $input): never
  {
    $this->guard($input);
    $id = (int) ($input['id'] ?? 0);
    $this->requireOwnerOrEdit('tareas', $id, 'Solo los responsables de la tarea o quien edita el plan pueden registrar avances.');
    $finish = in_array(self::scalar($input['finalizar'] ?? ''), ['1', 'true', 'Si'], true);
    try {
      $this->plan->addProgress($id, self::scalar($input['descripcion'] ?? ''), $finish, Auth::user(), $this->author());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    JsonResponse::success(['message' => $finish ? 'Avance registrado y tarea completada.' : 'Avance registrado.', 'summary' => $this->summary($input)]);
  }

  /** @param array<string,mixed> $input id de la campaña y descripcion. */
  public function result(array $input): never
  {
    $this->guard($input);
    $id = (int) ($input['id'] ?? 0);
    $this->requireOwnerOrEdit('campanas', $id, 'Solo los responsables de la campaña o quien edita el plan pueden registrar resultados.');
    try {
      $this->plan->addResult($id, self::scalar($input['descripcion'] ?? ''), Auth::user(), $this->author());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    JsonResponse::success(['message' => 'Resultado registrado.', 'summary' => $this->summary($input)]);
  }

  /**
   * Cambio rápido de estado de una meta o tarea (y del valor actual de una meta). Lo hace quien edita el plan; el estado
   * de una tarea, también sus responsables (como sus avances).
   * @param array<string,mixed> $input tipo (metas, tareas), id, estado y valor_actual (opcional, metas).
   */
  public function status(array $input): never
  {
    $this->guard($input);
    $type = self::scalar($input['tipo'] ?? '');
    $id = (int) ($input['id'] ?? 0);
    if ($type === 'tareas') $this->requireOwnerOrEdit('tareas', $id, 'Solo los responsables de la tarea o quien edita el plan pueden cambiar su estado.');
    else $this->requireEdit();
    if ($type === 'metas' && $this->budget->link($id) !== null) {
      JsonResponse::error('Esta meta va vinculada al presupuesto de Reportes: su avance y su estado los calcula el sistema.', 422);
    }
    $value = array_key_exists('valor_actual', $input) ? self::scalar($input['valor_actual']) : null;
    try {
      $name = $this->plan->setStatus($type, $id, self::scalar($input['estado'] ?? ''), $value, $this->author());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    JsonResponse::success(['message' => 'Actualizado: ' . $name . '.', 'summary' => $this->summary($input)]);
  }

  /** Copia un objetivo y sus metas a otro año. @param array<string,mixed> $input id del objetivo y anio_destino. */
  public function copy(array $input): never
  {
    $this->guard($input);
    $this->requireEdit();
    $year = (int) self::scalar($input['anio_destino'] ?? '');
    try {
      $copy = $this->plan->copyObjective((int) ($input['id'] ?? 0), $year, $this->author());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    $goals = $copy['metas'] === 1 ? '1 meta' : $copy['metas'] . ' metas';
    // Las metas copiadas siguen con su actividad del presupuesto (toman las cifras del año nuevo al abrirlo).
    $this->budget->copyLinks($copy['pares'], Auth::userId());
    JsonResponse::success([
      'id' => $copy['id'],
      'message' => 'Objetivo copiado a ' . $year . ' con ' . $goals . ' (en 0 y sin realizar).',
      'options' => $this->plan->options(),
      'anios' => $this->plan->years(),
      'summary' => $this->summary($input),
    ]);
  }

  /**
   * Vincula (o desvincula) la meta con una actividad del presupuesto y, si queda vinculada, trae ya sus cifras.
   * Si Reportes no responde, el vínculo queda y las cifras llegan en la próxima consulta.
   */
  private function linkGoal(int $id, string $value): string
  {
    $this->budget->setLink($id, $value, Auth::userId());
    if ($value === '') return 'Guardado.';
    $year = (int) ($this->plan->yearsOf('metas', $id)[0] ?? 0);
    try {
      $sync = $this->budget->sync($year ?: StrategicPlanRepository::currentYear(), $this->author(), false, [$id]);
    } catch (\RuntimeException $exception) {
      error_log('[plan-estrategico] presupuesto: ' . $exception->getMessage());
      return 'Guardado. No se pudieron traer las cifras de Reportes; se actualizarán en la próxima consulta.';
    }
    return $sync['sin_presupuesto'] !== [] ? 'Guardado. «' . $sync['sin_presupuesto'][0] . '» no tiene presupuesto en ese año: la meta queda con sus valores.' : 'Guardado con las cifras del presupuesto.';
  }

  /**
   * Actividades del presupuesto de la empresa en el año, para vincular una meta. Solo quien edita el plan.
   * @param array<string,mixed> $input anio y refresh (1 vuelve a consultar Reportes).
   */
  public function budgetActivities(array $input): never
  {
    $this->guard($input);
    $this->requireEdit();
    $year = (int) self::scalar($input['anio'] ?? '') ?: StrategicPlanRepository::currentYear();
    try {
      $activities = $this->budget->activities($year, self::scalar($input['refresh'] ?? '') === '1');
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 502);
    }
    JsonResponse::success(['anio' => $year, 'actividades' => $activities]);
  }

  /**
   * Trae de Reportes las cifras de las metas vinculadas del año (al abrir el año, o con «Actualizar con Reportes»).
   * Las cifras no dependen de quién lo pide; volver a consultar Reportes (refresh) es solo para quien edita.
   * @param array<string,mixed> $input anio y refresh.
   */
  public function budgetSync(array $input): never
  {
    $this->guard($input);
    $refresh = self::scalar($input['refresh'] ?? '') === '1';
    if ($refresh) $this->requireEdit();
    $year = (int) self::scalar($input['anio'] ?? '') ?: StrategicPlanRepository::currentYear();
    try {
      $sync = $this->budget->sync($year, $this->author(), $refresh);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 502);
    }
    JsonResponse::success($sync + ['summary' => $this->summary($input)]);
  }

  /**
   * Presupuesto personal de los responsables de una tarea en las actividades de sus metas. Quien tiene Presupuesto y
   * resultado ve a todos; un responsable sin ese permiso, solo el suyo (como Mis ejecuciones y presupuestos).
   * @param array<string,mixed> $input id de la tarea.
   */
  public function budgetPeople(array $input): never
  {
    $this->guard($input);
    $id = (int) ($input['id'] ?? 0);
    $all = $this->policy->canSubview('reportes_comerciales', 'presupuesto_resultado');
    if (!$all && !$this->plan->isResponsible('tareas', $id, Auth::user())) {
      JsonResponse::error('Solo los responsables de la tarea o quien ve Presupuesto y resultado pueden ver este presupuesto.', 403);
    }
    try {
      $groups = $this->budget->people($id, $all ? null : [Auth::user()], self::scalar($input['refresh'] ?? '') === '1');
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 502);
    }
    JsonResponse::success(['grupos' => $groups, 'todos' => $all]);
  }

  /** Indicadores del año que se está viendo. @param array<string,mixed> $input @return array<string,int> */
  private function summary(array $input): array
  {
    return $this->plan->summary(Auth::user(), null, (int) self::scalar($input['anio'] ?? ''));
  }

  /** @param array<string,mixed> $input */
  private function guard(array $input): void
  {
    if (!$this->csrf->verify('commercial_nonce', (string) ($input['nonce'] ?? ''), false)) {
      JsonResponse::error('Verificación de seguridad fallida.', 403);
    }
    if (!$this->policy->canSubview('herramientas', 'plan_estrategico')) {
      JsonResponse::error('No tienes permiso para entrar al Plan estratégico.', 403);
    }
  }

  private function requireEdit(): void
  {
    if (!$this->policy->canAct('plan_estrategico_editar')) {
      JsonResponse::error('No tienes permiso para crear, editar ni eliminar en el Plan estratégico.', 403);
    }
  }

  private function requireOwnerOrEdit(string $table, int $id, string $message): void
  {
    if ($this->policy->canAct('plan_estrategico_editar')) return;
    if (!$this->plan->isResponsible($table, $id, Auth::user())) {
      JsonResponse::error($message, 403);
    }
  }

  /** cct_author_id: el id_empleado real del funcionario (AGENTS.md); sin él, el _ID de la sesión. */
  private function author(): string
  {
    $employee = trim(Auth::employeeId());
    return $employee !== '' ? $employee : (string) Auth::userId();
  }

  private static function scalar(mixed $value): string
  {
    return is_scalar($value) ? trim((string) $value) : '';
  }

  /** @return array<string,mixed> */
  private static function json(mixed $value): array
  {
    if (is_array($value)) return $value;
    $decoded = json_decode(self::scalar($value), true);
    return is_array($decoded) ? $decoded : [];
  }
}
