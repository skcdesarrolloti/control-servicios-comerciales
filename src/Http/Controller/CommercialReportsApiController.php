<?php

declare(strict_types=1);

namespace SCM\Http\Controller;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Profile\BudgetReportCache;
use SCM\Commercial\Profile\CommercialBudgetReport;
use SCM\Commercial\Profile\StaffProfileRepository;
use SCM\Commercial\Reports\CommercialBillingDocument;
use SCM\Commercial\Reports\CommercialBillingNotifier;
use SCM\Commercial\Reports\CommercialManualReport;
use SCM\Commercial\Reports\CommercialRentCommissionService;
use SCM\Commercial\Reports\CommercialReportsService;
use SCM\Commercial\Reports\CommercialSignReportsService;
use SCM\Core\Auth;
use SCM\Core\Csrf;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Response\JsonResponse;

/** Pestaña Reportes comerciales: cada endpoint valida el nonce, su subpestaña y, si aplica, la acción sensible. */
final class CommercialReportsApiController
{
  private const VIEW = 'reportes_comerciales';

  private Database $db;
  private CommercialAccessPolicy $policy;
  private CommercialReportsService $service;
  private Settings $settings;
  private Csrf $csrf;

  /** @var \Closure():CommercialBudgetReport */
  private \Closure $budgets;
  private BudgetReportCache $budgetCache;

  /**
   * @param array<string,mixed> $config
   * @param (\Closure():CommercialBudgetReport)|null $budgets
   */
  public function __construct(Database $db, Settings $settings, Csrf $csrf, array $config, ?\Closure $budgets = null, ?BudgetReportCache $budgetCache = null)
  {
    $this->budgets = $budgets ?? static fn(): CommercialBudgetReport => CommercialBudgetReport::remote();
    $this->budgetCache = $budgetCache ?? BudgetReportCache::default();
    $this->db = $db;
    $this->csrf = $csrf;
    $this->settings = $settings;
    $adminCargos = is_array($config['dashboard_admin_cargos'] ?? null) ? $config['dashboard_admin_cargos'] : ['11', '12', '13', '14'];
    $this->policy = new CommercialAccessPolicy($settings, $db, $adminCargos);
    $this->service = new CommercialReportsService($db);
  }

  private function require(array $input, string $subview, string $action = ''): void
  {
    if (!$this->csrf->verify('commercial_nonce', (string) ($input['nonce'] ?? ''), false)) {
      JsonResponse::error('Verificación de seguridad fallida.', 403);
    }
    if (!$this->policy->canSubview(self::VIEW, $subview) || ($action !== '' && !$this->policy->canAct($action))) {
      JsonResponse::error('No tienes permiso para esta acción de reportes comerciales.', 403);
    }
  }

  /** El `id_empleado` real de la sesión; vacío si no se sabe quién es. */
  private function me(): string
  {
    $id = trim(Auth::employeeId());
    if ($id !== '' || Auth::userId() <= 0) {
      return $id;
    }
    return trim((string) $this->db->getVar('SELECT `id_empleado` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE `_ID` = ? LIMIT 1', [Auth::userId()]));
  }

  /** @param array<string,mixed> $input @param array<int,string> $keys @return array<string,string> */
  private static function filters(array $input, array $keys): array
  {
    $out = [];
    foreach ($keys as $key) {
      $out[$key] = is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';
    }
    return $out;
  }

  /**
   * Presupuesto y resultado (gerencia): metas y ejecución de toda la empresa (`empleado` vacío) o de un funcionario, con
   * las cifras de la API de Reportes (CommercialBudgetReport). Cada persona ve las suyas en Mis ejecuciones y
   * presupuestos; aquí entra solo quien tiene la subpestaña.
   * @param array<string,mixed> $input
   */
  public function budgetResults(array $input): never
  {
    $this->require($input, 'presupuesto_resultado');
    $period = CommercialBudgetReport::period($input);
    $employee = is_scalar($input['empleado'] ?? null) ? trim((string) $input['empleado']) : '';
    if ($employee !== '' && !ctype_digit($employee)) {
      JsonResponse::error('El funcionario no es válido.', 422);
    }
    $refresh = (string) ($input['refresh'] ?? '') === '1';
    $year = $period['year'];
    $month = $period['month'];
    try {
      $report = ($this->budgets)();
      $ids = (array) ($this->budgetCache->remember('empleados|' . $year, $refresh, static fn(): array => ['ids' => $report->employeeIds($year)])['ids'] ?? []);
      $key = ($employee === '' ? 'empresa' : 'funcionario|' . $employee) . '|' . $year . '|' . $month;
      $data = $this->budgetCache->remember($key, $refresh, fn(): array => $employee === '' ? $report->buildTeam($year, $month) : $report->build($employee, $year, $month, (new StaffProfileRepository($this->db))->cargoScope($employee)['own']));
    } catch (\RuntimeException $exception) {
      error_log('[presupuesto-resultado] ' . $exception->getMessage());
      JsonResponse::error($exception->getMessage(), 502);
    }
    JsonResponse::success($data + $period + ['empleado' => $employee, 'me' => $this->me(), 'employees' => $this->employeeNames(array_values(array_map('strval', $ids)))]);
  }

  /**
   * «Ver detalles» de una actividad en Presupuesto y resultado: sus registros y desgloses, de toda la empresa
   * (`empleado` vacío) o de un funcionario. Solo quien tiene la subpestaña.
   * @param array<string,mixed> $input
   */
  public function budgetResultsDetail(array $input): never
  {
    $this->require($input, 'presupuesto_resultado');
    $period = CommercialBudgetReport::period($input);
    $employee = is_scalar($input['empleado'] ?? null) ? trim((string) $input['empleado']) : '';
    if ($employee !== '' && !ctype_digit($employee)) {
      JsonResponse::error('El funcionario no es válido.', 422);
    }
    try {
      $data = ($this->budgets)()->detail(CommercialBudgetReport::detailType($input), (string) ($input['tipo_valor'] ?? ''), $employee, $period['year'], $period['month']);
    } catch (\DomainException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      error_log('[presupuesto-resultado] ' . $exception->getMessage());
      JsonResponse::error($exception->getMessage(), 502);
    }
    JsonResponse::success($data + ['empleado' => $employee]);
  }

  /**
   * Videos en YouTube: los que el panel publicó en el canal entre dos fechas (por defecto, el mes en curso), por día y por
   * funcionario (YouTubePublicationLog). Solo quien tiene la subpestaña.
   * @param array<string,mixed> $input
   */
  public function youtubeVideos(array $input): never
  {
    $this->require($input, 'videos_youtube');
    $filters = self::filters($input, ['desde', 'hasta', 'funcionario']);
    $today = (new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota')))->format('Y-m-d');
    $valid = static fn(string $date): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    $from = $valid($filters['desde']) ? $filters['desde'] : substr($today, 0, 8) . '01';
    $to = $valid($filters['hasta']) ? $filters['hasta'] : $today;
    if ($from > $to) [$from, $to] = [$to, $from];
    $employee = ctype_digit($filters['funcionario']) ? $filters['funcionario'] : '';
    try {
      JsonResponse::success((new \SCM\Commercial\Promotion\Social\Sync\YouTubePublicationLog($this->db))->report($from, $to, $employee) + ['funcionario' => $employee]);
    } catch (\PDOException $exception) {
      error_log('[youtube-publicaciones] ' . $exception->getMessage());
      JsonResponse::error('No se pudo leer el registro de videos.', 500);
    }
  }

  /**
   * Motivos de cierre y desistimiento (CommercialReasonsReport): por qué se cierran, desisten y postergan las tareas de
   * todo el equipo entre dos fechas (por defecto, desde el 1 de enero), por negocio, resultado y funcionario. Solo quien
   * tiene la subpestaña.
   * @param array<string,mixed> $input
   */
  public function reasonsReport(array $input): never
  {
    $this->require($input, 'motivos_cierre');
    $filters = self::filters($input, ['desde', 'hasta', 'negocio', 'funcionario', 'resultado']);
    $today = (new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota')))->format('Y-m-d');
    $valid = static fn(string $date): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    $from = $valid($filters['desde']) ? $filters['desde'] : substr($today, 0, 4) . '-01-01';
    $to = $valid($filters['hasta']) ? $filters['hasta'] : $today;
    if ($from > $to) [$from, $to] = [$to, $from];
    try {
      JsonResponse::success((new \SCM\Commercial\Reports\CommercialReasonsReport($this->db, $this->settings))->report($from, $to, [
        'negocio' => $filters['negocio'], 'funcionario' => ctype_digit($filters['funcionario']) ? $filters['funcionario'] : '', 'resultado' => $filters['resultado'],
      ]));
    } catch (\PDOException $exception) {
      error_log('[motivos-cierre] ' . $exception->getMessage());
      JsonResponse::error('No se pudieron leer los motivos de cierre.', 500);
    }
  }

  /** @param list<string> $ids @return list<array{id:string,nombre:string}> */
  private function employeeNames(array $ids): array
  {
    if ($ids === []) {
      return [];
    }
    $rows = $this->db->getResults(
      'SELECT `id_empleado`, `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE `id_empleado` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
      $ids
    );
    $names = [];
    foreach ($rows as $row) {
      $row = (array) $row;
      $names[trim((string) ($row['id_empleado'] ?? ''))] = trim((string) ($row['nombre'] ?? ''));
    }
    $out = [];
    foreach ($ids as $id) {
      $out[] = ['id' => $id, 'nombre' => ($names[$id] ?? '') !== '' ? $names[$id] : 'Funcionario ' . $id];
    }
    usort($out, static fn(array $a, array $b): int => strcasecmp($a['nombre'], $b['nombre']));
    return $out;
  }

  /** @param array<string,mixed> $input */
  public function own(array $input): never
  {
    $this->require($input, 'mis_reportes');
    $me = $this->me();
    $data = $this->service->ownReports($me, (string) ($input['state'] ?? ''), self::filters($input, ['consecutivo', 'tipo', 'ticket', 'inmueble', 'desde', 'hasta']));
    $rent = [];
    try {
      $rent = $me !== '' ? $this->rent()->listing('por_cobrar', $me)['items'] : [];
    } catch (\Throwable $exception) {
      error_log('[commercial-reports:arriendos] ' . $exception->getMessage());
    }
    $data['counts']['arriendos'] = count($rent);
    JsonResponse::success($data + [
      'accounts' => $me !== '' ? $this->service->accounts([], $me)['items'] : [],
      'arriendos' => $rent,
      'rent_percent' => CommercialRentCommissionService::PERCENT,
    ] + $this->links());
  }

  private function rent(): CommercialRentCommissionService
  {
    return new CommercialRentCommissionService($this->db, $this->settings);
  }

  /** El captador cobra la comisión de un primer arriendo: se crea su reporte con el valor del sistema. @param array<string,mixed> $input */
  public function rentCharge(array $input): never
  {
    $this->require($input, 'mis_reportes');
    $this->guard(function () use ($input): void {
      $me = $this->me();
      $result = $this->rent()->charge($me, (int) ($input['contrato'] ?? 0), $this->service->employee($me)['nombre']);
      JsonResponse::success($result + ['message' => 'Reporte #' . $result['id'] . ' creado por $' . number_format($result['valor'], 0, ',', '.') . ' (inmueble ' . $result['id_inmueble'] . '). Ya puedes incluirlo en tu cuenta de cobro.']);
    });
  }

  /** Primeros arriendos de todo el equipo: por cobrar, cobrados y ya pagados. @param array<string,mixed> $input */
  public function rentList(array $input): never
  {
    $this->require($input, 'comisiones_arriendo');
    $service = $this->rent();
    $data = $service->listing((string) ($input['state'] ?? ''), '', self::filters($input, ['inmueble', 'funcionario']));
    $employees = [];
    foreach ($service->contracts() as $item) {
      if ($item['id_empleado'] !== '') {
        $employees[$item['id_empleado']] = $item['funcionario'] !== '' ? $item['funcionario'] : $item['id_empleado'];
      }
    }
    asort($employees);
    $marks = [];
    foreach ($service->marks() as $code => $mark) {
      $marks[] = ['codigo' => (string) $code] + $mark;
    }
    JsonResponse::success($data + [
      'employees' => array_map(static fn($id, $name): array => ['id' => (string) $id, 'nombre' => (string) $name], array_keys($employees), $employees),
      'marks' => array_reverse($marks),
      'can_mark' => $this->policy->canAct('reportes_pagar'),
      'percent' => CommercialRentCommissionService::PERCENT,
      'start' => CommercialRentCommissionService::START,
    ] + $this->links());
  }

  /** Marca inmuebles cuya comisión ya se pagó: dejan de ofrecerse para cobrar. @param array<string,mixed> $input */
  public function rentMark(array $input): never
  {
    $this->require($input, 'comisiones_arriendo', 'reportes_pagar');
    if (($input['confirm'] ?? '') !== '1') {
      JsonResponse::error('Confirma que la comisión de esos inmuebles ya se pagó.', 422);
    }
    $this->guard(function () use ($input): void {
      $me = $this->me();
      $codes = CommercialRentCommissionService::parseCodes(is_string($input['codigos'] ?? null) ? $input['codigos'] : '');
      $name = $this->service->employee($me)['nombre'];
      $this->rent()->markPaid($codes, is_string($input['nota'] ?? null) ? $input['nota'] : '', ['id_empleado' => $me, 'nombre' => $name !== '' ? $name : Auth::user()]);
      JsonResponse::success(['message' => count($codes) === 1 ? 'Inmueble ' . $codes[0] . ' marcado como ya pagado.' : count($codes) . ' inmuebles marcados como ya pagados.']);
    });
  }

  /** Quita la marca de ya pagado: el inmueble vuelve a ofrecerse si cumple la regla. @param array<string,mixed> $input */
  public function rentUnmark(array $input): never
  {
    $this->require($input, 'comisiones_arriendo', 'reportes_pagar');
    $code = is_string($input['codigo'] ?? null) ? trim($input['codigo']) : '';
    $this->guard(function () use ($code): void {
      if (!$this->rent()->unmark($code)) {
        throw new \DomainException('Ese inmueble no estaba marcado.');
      }
      JsonResponse::success(['message' => 'Se quitó la marca del inmueble ' . $code . '.']);
    });
  }

  /** @param array<string,mixed> $input */
  public function accountCreate(array $input): never
  {
    $this->require($input, 'mis_reportes');
    $this->guard(function () use ($input): void {
      $result = $this->service->createAccount($this->me(), CommercialReportsService::parseIds($input['ids'] ?? ''));
      $this->notifyAccount(CommercialBillingNotifier::EVENT_COMMERCIAL, $this->service->account($result['id']));
      JsonResponse::success($result + ['message' => 'Cuenta de cobro ' . $result['numero'] . ' creada.' . ($result['fuera_plazo'] ? ' Quedó marcada fuera de plazo.' : '')]);
    });
  }

  /** @param array<string,mixed> $input */
  public function consolidated(array $input): never
  {
    $this->require($input, 'reportes_consolidado');
    $data = $this->service->consolidated((string) ($input['state'] ?? ''), self::filters($input, ['consecutivo', 'tipo', 'ticket', 'inmueble', 'funcionario', 'desde', 'hasta']), (int) ($input['page'] ?? 1));
    JsonResponse::success($data + ['can_pay' => $this->policy->canAct('reportes_pagar'), 'can_edit' => $this->policy->canAct('reportes_editar_valor'), 'can_create' => $this->policy->canAct('reportes_crear_manual')] + $this->links());
  }

  /** Si el cargo puede abrir la tarea y la ficha del inmueble desde la tabla (el servidor las vuelve a validar al abrir). @return array{can_task:bool,can_property:bool} */
  private function links(): array
  {
    return ['can_task' => $this->policy->canAct('ver_ticket'), 'can_property' => $this->policy->canView('inmuebles')];
  }

  /** Marca pagados todos los pendientes de pago que cumplen los filtros, no solo la página visible. @param array<string,mixed> $input */
  public function payAll(array $input): never
  {
    $this->require($input, 'reportes_consolidado', 'reportes_pagar');
    if (($input['confirm'] ?? '') !== '1') {
      JsonResponse::error('Confirma que quieres marcar todos los reportes como pagados.', 422);
    }
    $result = $this->service->markFilteredPaid(self::filters($input, ['consecutivo', 'tipo', 'ticket', 'inmueble', 'funcionario', 'desde', 'hasta']));
    $message = $result['updated'] === 0 ? 'No había reportes pendientes de pago con esos filtros.' : ($result['updated'] === 1 ? 'Reporte marcado como pagado.' : $result['updated'] . ' reportes marcados como pagados.');
    JsonResponse::success($result + ['message' => $message . ($result['total'] > 0 ? ' Total: $' . number_format($result['total'], 0, ',', '.') . '.' : '') . $this->closedAccountsText()]);
  }

  /** Lo que se agrega al mensaje cuando el pago dejó cuentas de cobro pagadas del todo. */
  private function closedAccountsText(): string
  {
    $closed = $this->service->closedAccounts();
    return $closed === 0 ? '' : ($closed === 1 ? ' Su cuenta de cobro quedó pagada.' : ' ' . $closed . ' cuentas de cobro quedaron pagadas.');
  }

  /** @param array<string,mixed> $input */
  public function payReports(array $input): never
  {
    $this->require($input, 'reportes_consolidado', 'reportes_pagar');
    $updated = $this->service->markReportsPaid(CommercialReportsService::parseIds($input['ids'] ?? ''));
    JsonResponse::success(['updated' => $updated, 'message' => ($updated === 1 ? 'Reporte marcado como pagado.' : $updated . ' reportes marcados como pagados.') . $this->closedAccountsText()]);
  }

  /** @param array<string,mixed> $input */
  public function value(array $input): never
  {
    $this->require($input, 'reportes_consolidado', 'reportes_editar_valor');
    $this->guard(function () use ($input): void {
      $value = CommercialReportsService::money($input['valor'] ?? '');
      $this->service->updateValue((int) ($input['id'] ?? 0), $value);
      JsonResponse::success(['valor' => $value, 'message' => 'Valor actualizado.']);
    });
  }

  /** Lo que pide el popup Crear reporte manual (funcionarios, tipos y valores de transporte). @param array<string,mixed> $input */
  public function manualOptions(array $input): never
  {
    $this->require($input, 'reportes_consolidado', 'reportes_crear_manual');
    $this->guard(function (): void {
      JsonResponse::success((new CommercialManualReport($this->db))->options($this->settings));
    });
  }

  /** Crea un reporte manual para un funcionario; queda en Sin exportar con la marca de quién lo creó. @param array<string,mixed> $input */
  public function manualCreate(array $input): never
  {
    $this->require($input, 'reportes_consolidado', 'reportes_crear_manual');
    $this->guard(function () use ($input): void {
      $me = $this->me();
      $result = (new CommercialManualReport($this->db))->create($input, $me, $this->service->employee($me)['nombre']);
      JsonResponse::success($result + ['message' => 'Reporte #' . $result['id'] . ' creado para ' . $result['funcionario'] . ' por $' . number_format($result['valor'], 0, ',', '.') . '. Quedó en Sin exportar.']);
    });
  }

  /** @param array<string,mixed> $input */
  public function accounts(array $input): never
  {
    $this->require($input, 'cuentas_cobro');
    JsonResponse::success($this->service->accounts(self::filters($input, ['numero', 'funcionario', 'desde', 'hasta', 'estado'])) + ['can_pay' => $this->policy->canAct('reportes_pagar')]);
  }

  /** @param array<string,mixed> $input */
  public function payAccounts(array $input): never
  {
    $this->require($input, 'cuentas_cobro', 'reportes_pagar');
    $result = $this->service->markAccountsPaid(CommercialReportsService::parseIds($input['ids'] ?? ''));
    JsonResponse::success($result + ['message' => 'Cuentas pagadas: ' . $result['accounts'] . '. Reportes actualizados: ' . $result['reports'] . '.']);
  }

  /** @param array<string,mixed> $input */
  public function account(array $input): never
  {
    JsonResponse::success(['account' => $this->visibleAccount($input)] + $this->links());
  }

  /** @param array<string,mixed> $input */
  public function accountPdf(array $input): never
  {
    $account = $this->visibleAccount($input);
    try {
      $bytes = CommercialBillingDocument::pdf($account, $this->service->employee((string) $account['id_empleado']));
    } catch (\Throwable $exception) {
      error_log('[commercial-reports:pdf] ' . $exception->getMessage());
      JsonResponse::error('No se pudo generar el PDF de la cuenta de cobro.', 500);
    }
    $this->download($bytes, 'application/pdf', 'cuenta_cobro_' . $account['numero'] . '.pdf');
  }

  /** @param array<string,mixed> $input */
  public function accountExcel(array $input): never
  {
    $account = $this->visibleAccount($input);
    $this->download(CommercialBillingDocument::excel($account, $this->service->employee((string) $account['id_empleado'])), 'application/vnd.ms-excel; charset=UTF-8', 'cuenta_cobro_' . $account['numero'] . '.xls');
  }

  /** Mis reportes de avisos (plugin reportes-avisos, shortcode reporte_empleado) y mis cuentas de cobro de avisos. @param array<string,mixed> $input */
  public function signsOwn(array $input): never
  {
    $this->require($input, 'mis_reportes_avisos');
    $me = $this->me();
    $signs = new CommercialSignReportsService($this->db);
    $data = $signs->own($me, (string) ($input['state'] ?? ''), self::filters($input, ['inmueble', 'desde', 'hasta']));
    $accounts = $me !== '' ? $signs->accounts([], $me)['items'] : [];
    $data['counts']['cuentas'] = count($accounts);
    JsonResponse::success($data + ['accounts' => $accounts]);
  }

  /** Crea la cuenta de cobro con los reportes de avisos elegidos; quedan exportados (pendientes de pago). @param array<string,mixed> $input */
  public function signsAccountCreate(array $input): never
  {
    $this->require($input, 'mis_reportes_avisos');
    $this->guard(function () use ($input): void {
      $signs = new CommercialSignReportsService($this->db);
      $result = $signs->createAccount($this->me(), CommercialReportsService::parseIds($input['ids'] ?? ''));
      $this->notifyAccount(CommercialBillingNotifier::EVENT_SIGNS, $signs->account($result['id']));
      JsonResponse::success($result + ['message' => 'Cuenta de cobro ' . $result['numero'] . ' creada por $' . number_format($result['summary']['total'], 0, ',', '.') . '.']);
    });
  }

  /** Cuentas de cobro de avisos de todo el equipo (en Reportes de avisos). @param array<string,mixed> $input */
  public function signsAccounts(array $input): never
  {
    $this->require($input, 'reportes_avisos');
    $signs = new CommercialSignReportsService($this->db);
    $data = $signs->accounts(self::filters($input, ['numero', 'funcionario', 'desde', 'hasta', 'estado']));
    JsonResponse::success($data + ['can_pay' => $this->policy->canAct('avisos_pagar'), 'employees' => $signs->employees()]);
  }

  /** Marca pagadas cuentas de cobro de avisos y todos sus reportes. @param array<string,mixed> $input */
  public function signsPayAccounts(array $input): never
  {
    $this->require($input, 'reportes_avisos', 'avisos_pagar');
    $this->guard(function () use ($input): void {
      $result = (new CommercialSignReportsService($this->db))->payAccounts(CommercialReportsService::parseIds($input['ids'] ?? ''));
      JsonResponse::success($result + ['message' => 'Cuentas pagadas: ' . $result['accounts'] . '. Reportes actualizados: ' . $result['reports'] . '.']);
    });
  }

  /** @param array<string,mixed> $input */
  public function signsAccount(array $input): never
  {
    JsonResponse::success(['account' => $this->visibleSignAccount($input)]);
  }

  /** @param array<string,mixed> $input */
  public function signsAccountPdf(array $input): never
  {
    $account = $this->visibleSignAccount($input);
    try {
      $bytes = CommercialBillingDocument::pdf($account, $this->service->employee((string) $account['id_empleado']), CommercialBillingDocument::SIGN_CONCEPT);
    } catch (\Throwable $exception) {
      error_log('[commercial-reports:avisos-pdf] ' . $exception->getMessage());
      JsonResponse::error('No se pudo generar el PDF de la cuenta de cobro.', 500);
    }
    $this->download($bytes, 'application/pdf', 'cuenta_cobro_' . $account['numero'] . '.pdf');
  }

  /** @param array<string,mixed> $input */
  public function signsAccountExcel(array $input): never
  {
    $account = $this->visibleSignAccount($input);
    $this->download(CommercialBillingDocument::excel($account, $this->service->employee((string) $account['id_empleado'])), 'application/vnd.ms-excel; charset=UTF-8', 'cuenta_cobro_' . $account['numero'] . '.xls');
  }

  /** Reportes de avisos de todo el equipo (shortcode reporte_admin). @param array<string,mixed> $input */
  public function signsTeam(array $input): never
  {
    $this->require($input, 'reportes_avisos');
    $data = (new CommercialSignReportsService($this->db))->team((string) ($input['state'] ?? ''), self::filters($input, ['funcionario', 'inmueble', 'desde', 'hasta']), (int) ($input['page'] ?? 1));
    JsonResponse::success($data + ['can_pay' => $this->policy->canAct('avisos_pagar'), 'can_delete' => $this->policy->canAct('avisos_eliminar')]);
  }

  /** Marca pagados los reportes exportados elegidos y entrega su Excel con quien autorizó el pago. @param array<string,mixed> $input */
  public function signsPay(array $input): never
  {
    $this->require($input, 'reportes_avisos', 'avisos_pagar');
    $authorized = trim((string) preg_replace('/\s+/u', ' ', is_string($input['autorizado'] ?? null) ? $input['autorizado'] : ''));
    if ($authorized === '' || mb_strlen($authorized) > 120) {
      JsonResponse::error('Escribe el nombre de quien autoriza el pago.', 422);
    }
    try {
      $items = (new CommercialSignReportsService($this->db))->pay(CommercialReportsService::parseIds($input['ids'] ?? ''));
    } catch (\DomainException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    $range = self::range($items);
    $this->download(CommercialSignReportsService::excel($items, 'PAGO DE REPORTES DE AVISOS · ' . $range[0] . ' a ' . $range[1] . ' · Autorizado por ' . $authorized, $authorized), 'application/vnd.ms-excel; charset=UTF-8', 'pago_reportes_avisos_' . $range[0] . '_a_' . $range[1] . '.xls');
  }

  /** Elimina reportes de avisos no pagados, con motivo y constancia en el historial del inmueble. @param array<string,mixed> $input */
  public function signsDelete(array $input): never
  {
    $this->require($input, 'reportes_avisos', 'avisos_eliminar');
    if (($input['confirm'] ?? '') !== '1') {
      JsonResponse::error('Confirma que quieres eliminar los reportes.', 422);
    }
    $me = $this->me();
    $name = $me !== '' ? trim((string) $this->db->getVar('SELECT nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(id_empleado) = ? LIMIT 1', [$me])) : '';
    $this->guard(function () use ($input, $me, $name): void {
      $deleted = (new CommercialSignReportsService($this->db))->delete(CommercialReportsService::parseIds($input['ids'] ?? ''), is_string($input['motivo'] ?? null) ? $input['motivo'] : '', ['id_empleado' => $me, 'nombre' => $name !== '' ? $name : Auth::user()]);
      JsonResponse::success(['deleted' => $deleted, 'message' => $deleted === 1 ? 'Reporte de aviso eliminado.' : $deleted . ' reportes de avisos eliminados.']);
    });
  }

  /** Evidencia del aviso de un reporte: su dueño desde Mis reportes de avisos o quien ve Reportes de avisos. @param array<string,mixed> $input */
  public function signsEvidence(array $input): never
  {
    if (!$this->csrf->verify('commercial_nonce', (string) ($input['nonce'] ?? ''), false)) {
      JsonResponse::error('Verificación de seguridad fallida.', 403);
    }
    $data = (new CommercialSignReportsService($this->db))->evidence((int) ($input['id'] ?? 0));
    if ($data === null) {
      JsonResponse::error('Reporte de aviso no encontrado.', 404);
    }
    $own = $this->me() !== '' && $data['reporte']['id_empleado'] === $this->me() && $this->policy->canSubview(self::VIEW, 'mis_reportes_avisos');
    if (!$own && !$this->policy->canSubview(self::VIEW, 'reportes_avisos')) {
      JsonResponse::error('No tienes permiso para ver este aviso.', 403);
    }
    if (is_array($data['aviso'] ?? null)) $data['aviso']['publico'] = \SCM\Support\PublicSignAccess::url((int) $data['aviso']['id']);
    JsonResponse::success($data);
  }

  /** @param list<array<string,mixed>> $items @return array{0:string,1:string} Primera y última fecha (Y-m-d). */
  private static function range(array $items): array
  {
    $dates = array_values(array_filter(array_map(static fn(array $item): int => (int) $item['fecha'], $items)));
    if ($dates === []) return [date('Y-m-d'), date('Y-m-d')];
    return [date('Y-m-d', min($dates)), date('Y-m-d', max($dates))];
  }

  /** La cuenta la ve su dueño desde Mis reportes o quien tiene la subpestaña Cuentas de cobro. @param array<string,mixed> $input @return array<string,mixed> */
  private function visibleAccount(array $input): array
  {
    if (!$this->csrf->verify('commercial_nonce', (string) ($input['nonce'] ?? ''), false)) {
      JsonResponse::error('Verificación de seguridad fallida.', 403);
    }
    $account = $this->service->account((int) ($input['id'] ?? 0));
    if ($account === null) {
      JsonResponse::error('Cuenta de cobro no encontrada.', 404);
    }
    $own = $this->me() !== '' && $account['id_empleado'] === $this->me() && $this->policy->canSubview(self::VIEW, 'mis_reportes');
    if (!$own && !$this->policy->canSubview(self::VIEW, 'cuentas_cobro')) {
      JsonResponse::error('No tienes permiso para ver esta cuenta de cobro.', 403);
    }
    return $account;
  }

  /** La cuenta de avisos la ve su dueño desde Mis reportes de avisos o quien ve Reportes de avisos. @param array<string,mixed> $input @return array<string,mixed> */
  private function visibleSignAccount(array $input): array
  {
    if (!$this->csrf->verify('commercial_nonce', (string) ($input['nonce'] ?? ''), false)) {
      JsonResponse::error('Verificación de seguridad fallida.', 403);
    }
    $account = (new CommercialSignReportsService($this->db))->account((int) ($input['id'] ?? 0));
    if ($account === null) {
      JsonResponse::error('Cuenta de cobro no encontrada.', 404);
    }
    $own = $this->me() !== '' && $account['id_empleado'] === $this->me() && $this->policy->canSubview(self::VIEW, 'mis_reportes_avisos');
    if (!$own && !$this->policy->canSubview(self::VIEW, 'reportes_avisos')) {
      JsonResponse::error('No tienes permiso para ver esta cuenta de cobro.', 403);
    }
    return $account;
  }

  /**
   * Avisa a los marcados del evento (CommercialBillingNotifier). La cuenta ya quedó creada: si el aviso falla, se registra
   * y no se reporta como error. @param array<string,mixed>|null $account
   */
  private function notifyAccount(string $event, ?array $account): void
  {
    if ($account === null) {
      return;
    }
    try {
      (new CommercialBillingNotifier($this->db, $this->settings))->created($event, $account);
    } catch (\Throwable $exception) {
      error_log('[commercial-reports:aviso-cuenta] ' . $exception->getMessage());
    }
  }

  private function download(string $bytes, string $type, string $name): never
  {
    while (ob_get_level() > 0) {
      ob_end_clean();
    }
    header('Content-Type: ' . $type);
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '', $name) . '"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
  }

  private function guard(callable $work): never
  {
    try {
      $work();
    } catch (\DomainException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\Throwable $exception) {
      error_log('[commercial-reports] ' . $exception->getMessage());
      JsonResponse::error('No se pudo completar la operación.', 500);
    }
    exit;
  }
}
