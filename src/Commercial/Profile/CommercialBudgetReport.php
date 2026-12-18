<?php

declare(strict_types=1);

namespace SCM\Commercial\Profile;

/**
 * Menú del usuario › Mis presupuestos: metas y ejecución del funcionario de la sesión, con las mismas cifras del
 * Reporte funcionario de Reportes (las metas y la ejecución salen de su API; el panel no replica esa lógica).
 *
 * Copia de control-servicios-inmobiliarios/src/Modules/Metrics/EmployeeBudgetReport.php (build, groupBudget,
 * executionRequests, activity, fetchAll): mantener ambas iguales. Lo comercial, tomado del Reporte funcionario
 * (reportes/frontend/src/config/actividadesFuncionario.js y dashboardUtils.js):
 * - no se muestran las actividades retiradas (llamadas recibidas en Arriendo y en Venta);
 * - «Numero de miembros vinculados» se muestra con su nombre actual (al Fondo PPH);
 * - las llamadas recibidas y las tareas asignadas traen el desglose del mes por medio (ejecucion/mensual con
 *   incluir_detalle, como ComparativoLlamadasPorMedio y ComparativoTareasPorMedio).
 */
final class CommercialBudgetReport
{
  private const API_URL = 'https://sucasainmobiliaria.com.co/reportesgerenciales/index.php';
  private const TIMEOUT_SECONDS = 25;
  // Lecturas simultáneas a la API de Reportes. Su frontend usa dos, pero medido el 2026-12-11 la API responde igual con
  // seis y ocho a la vez (sin fallas nuevas): con seis, toda la empresa o un funcionario baja de ~6 s a ~2,5 s.
  // (El panel inmobiliario, EmployeeBudgetReport, sigue con dos.)
  private const CONCURRENCY = 6;
  private const RETIRED = ['numero de llamadas recibidas en arriendo', 'numero de llamadas recibidas en venta'];
  private const LEGACY_MEMBERS = 'numero de miembros vinculados';
  /**
   * Áreas comerciales de Reportes (areas/list): Arrendamientos, Ventas, Captación y actualización, Promoción y colocación.
   * Las demás (Cartera, Contractual, Financiera…) tienen metas en Reportes pero no son del panel comercial y su
   * ejecución no la calcula Reportes («Tipo no configurado»): salían en rojo «Reportes no entregó toda la ejecución».
   */
  private const COMMERCIAL_AREAS = [1, 2, 3, 4];
  /** Nombre de cada área comercial si la fila de presupuesto no lo trae; las actividades se agrupan en este orden. */
  private const AREA_NAMES = [1 => 'Arrendamientos', 2 => 'Ventas', 3 => 'Captación y actualización', 4 => 'Promoción y colocación'];
  /** Campo de cada registro (ejecucion/mensual con incluir_detalle) que dice si es de Arriendo o de Venta. */
  private const SPLIT_FIELDS = ['captaciones' => 'categoria', 'precaptaciones' => 'categoria', 'tareas asignadas en colocacion' => 'tema_ayuda'];
  /** Actividades que Reportes sí separa con el parámetro `area` (medido el 2026-12-18). */
  private const AREA_PARAM_TYPES = ['numero de negocios'];
  /** Metas en % (p. ej. «Efectividad de precaptación» = publicados ÷ precaptaciones): no se suman como actividad. */
  private const PERCENT_TYPES = ['efectividad de precaptacion'];
  private const MEMBERS = 'Numero de Miembros Vinculados al Fondo PPH';

  /**
   * Indicadores de cumplimiento del mes del Reporte funcionario (SNAPSHOT_OPTIONS de
   * reportes/frontend/src/config/ejecucionTipos.js), leídos de la ruta `historial` al cierre del mes como
   * cargarSnapshotMensual (pages/Dashboard.jsx) y calculados como getCifrasIndicador (EjecucionMensual.jsx).
   * `reportes` es el nombre del indicador en Reportes (para INDICADORES_EXCLUIDOS_POR_FUNCIONARIO);
   * `hidden_cargos`, los cargos que no lo ven (cargo 4 y 7 no usan estos indicadores; el 6 no ve actualizaciones).
   */
  private const INDICATORS = [
    'tareas' => ['name' => 'Cumplimiento de tareas', 'reportes' => 'Cumplimiento casos', 'tipo' => 'tickets', 'done_label' => 'Cumplen', 'hidden_cargos' => [4, 7]],
    'inmuebles' => ['name' => 'Cumplimiento de inmuebles', 'reportes' => 'Cumplimiento actualizaciones', 'tipo' => 'actualizaciones', 'done_label' => 'Al día', 'hidden_cargos' => [4, 6, 7]],
    'avisos_nuevos' => ['name' => 'Cumplimiento de avisos nuevos', 'reportes' => 'Cumplimiento avisos nuevos', 'tipo' => 'avisos', 'done_label' => 'Colocados', 'hidden_cargos' => [4, 7]],
    'avisos_retoques' => ['name' => 'Cumplimiento de avisos de retoque', 'reportes' => 'Cumplimiento avisos retoques', 'tipo' => 'avisos', 'done_label' => 'Al día', 'hidden_cargos' => [4, 7]],
  ];

  /**
   * El cargo 1 (Asistente de Captación y Actualización de Inmuebles) suma lo del 6 (Asistente de Promoción y
   * Colocación). Copia de CARGOS_SUMADOS (reportes/frontend/src/config/ejecucionTipos.js).
   */
  private const SUMMED_CARGOS = [1 => [6]];
  /** Temas de las tareas de cada cargo (getTemasAyudaTicketsByCargo de Reportes, sin la suma). */
  private const CARGO_TICKET_TOPICS = [1 => ['Captacion'], 6 => ['Arriendo', 'Venta']];

  /**
   * Indicadores que Reportes no muestra a cada funcionario (copia de INDICADORES_EXCLUIDOS_POR_FUNCIONARIO en
   * reportes/frontend/src/config/actividadesFuncionarioExclusiones.js: mantener ambas iguales).
   */
  private const ALL_INDICATORS = ['Cumplimiento casos', 'Cumplimiento avisos nuevos', 'Cumplimiento avisos retoques', 'Cumplimiento actualizaciones'];
  private const EXCLUDED_INDICATORS = [
    '1' => self::ALL_INDICATORS, '3' => ['Cumplimiento avisos retoques'], '4' => self::ALL_INDICATORS,
    '5' => ['Cumplimiento avisos retoques'], '6' => self::ALL_INDICATORS, '7' => self::ALL_INDICATORS,
    '8' => self::ALL_INDICATORS, '11' => self::ALL_INDICATORS, '89' => self::ALL_INDICATORS,
    '1223' => self::ALL_INDICATORS, '1225' => self::ALL_INDICATORS, '1343' => self::ALL_INDICATORS,
    '1508' => ['Cumplimiento avisos retoques'], '2038' => self::ALL_INDICATORS, '2448' => self::ALL_INDICATORS,
    '2532' => self::ALL_INDICATORS, '2672' => self::ALL_INDICATORS, '2706' => self::ALL_INDICATORS,
    '2799' => self::ALL_INDICATORS, '2837' => ['Cumplimiento avisos retoques'], '2871' => self::ALL_INDICATORS,
    '2922' => self::ALL_INDICATORS, '2997' => ['Cumplimiento avisos retoques'], '2998' => self::ALL_INDICATORS,
    '2999' => self::ALL_INDICATORS,
  ];

  /** @param \Closure(array<int,array<string,scalar>>):array<int,?array> $fetch */
  public function __construct(private \Closure $fetch)
  {
  }

  public static function remote(): self
  {
    return new self(static fn(array $requests): array => self::fetchAll($requests));
  }

  /** Años futuros que se pueden consultar: en Reportes ya hay presupuestos cargados hasta 2030. */
  public const FUTURE_YEARS = 4;

  /**
   * Año y mes de corte pedidos, sin pasar del mes en curso (Bogotá). Los años siguientes (hasta FUTURE_YEARS) se pueden
   * elegir para ver su presupuesto: no tienen ejecución todavía.
   * @param array<string,mixed> $input
   * @return array{year:int,month:int,current_year:int,current_month:int,last_year:int}
   */
  public static function period(array $input, ?\DateTimeImmutable $now = null): array
  {
    $now ??= new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota'));
    $currentYear = (int) $now->format('Y');
    $currentMonth = (int) $now->format('n');
    $lastYear = $currentYear + self::FUTURE_YEARS;
    $year = (int) ($input['year'] ?? 0);
    $year = $year >= 2020 && $year <= $lastYear ? $year : $currentYear;
    $maxMonth = $year === $currentYear ? $currentMonth : 12;
    $month = (int) ($input['month'] ?? 0);
    $month = $month >= 1 && $month <= $maxMonth ? $month : $maxMonth;
    return ['year' => $year, 'month' => $month, 'current_year' => $currentYear, 'current_month' => $currentMonth, 'last_year' => $lastYear];
  }

  /** Último mes ya corrido del periodo: 0 en un año futuro (no hay ejecución, fotos ni inventario que leer). */
  private static function elapsedMonth(int $year, int $month, ?\DateTimeImmutable $now): int
  {
    $now ??= new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota'));
    $currentYear = (int) $now->format('Y');
    if ($year > $currentYear) {
      return 0;
    }
    return $year === $currentYear ? min($month, (int) $now->format('n')) : $month;
  }

  /** Presupuestos del año (de una persona, o de todos sin id). @return array<int,array<string,mixed>> */
  private function budgetRows(int $year, string $employeeId = ''): array
  {
    $request = ['route' => 'presupuestos/list', 'year' => $year] + ($employeeId !== '' ? ['id_empleado' => $employeeId] : []);
    $budget = ($this->fetch)([$request])[0] ?? null;
    if (!is_array($budget) || empty($budget['success'])) {
      throw new \RuntimeException('Reportes no entregó los presupuestos. Intenta de nuevo en unos minutos.');
    }
    return array_values(array_filter((array) ($budget['presupuestos'] ?? []), 'is_array'));
  }

  /** Funcionarios con alguna meta vigente en el año (filtro de Presupuesto y resultado). @return list<string> */
  public function employeeIds(int $year): array
  {
    $ids = [];
    foreach ($this->budgetRows($year) as $row) {
      $id = trim((string) ($row['id_empleado'] ?? ''));
      $type = self::typeName((string) ($row['tipo_presupuesto'] ?? ''));
      if ($id !== '' && ctype_digit($id) && $type !== '' && !self::isRetired($type) && self::isCommercialActivity($row) && (float) ($row['value'] ?? 0) > 0) {
        $ids[$id] = true;
      }
    }
    $ids = array_map('strval', array_keys($ids));
    sort($ids, SORT_NATURAL);
    return $ids;
  }

  /**
   * Toda la empresa, como «Toda la empresa» del Dashboard de Reportes: las metas de todos los funcionarios sumadas por
   * actividad y la ejecución general de cada actividad (ejecucion/mensual sin funcionario). La oferta, como en la
   * persona, es el inventario al cierre de cada mes (ejecucion/snapshot-mes): ejecucion/mensual trae solo lo publicado
   * en el mes. Los indicadores de cumplimiento suman las fotos de `historial` de todos los funcionarios.
   * @return array{year:int,month:int,activities:array<int,array<string,mixed>>,indicators:list<array<string,mixed>>}
   */
  public function buildTeam(int $year, int $month, ?\DateTimeImmutable $now = null): array
  {
    $groups = self::groupBudget($this->budgetRows($year));
    $elapsed = self::elapsedMonth($year, $month, $now);
    $requests = [];
    $owners = [];
    $splitIndex = [];
    foreach ($groups as $key => $group) {
      $stockRequests = self::isStock($group) ? self::executionRequests($group, '', $year, $elapsed) : [];
      foreach ($stockRequests ?: (self::isStock($group) ? [] : [['route' => 'ejecucion/mensual', 'year' => $year, 'tipo' => self::executionType($group), 'tipo_valor' => $group['value_type']]]) as $request) {
        $requests[] = $request;
        $owners[] = $key;
      }
      foreach (self::splitRequests($group, '', $year, $elapsed) as $slot => $request) {
        $splitIndex[$key][$slot] = count($requests);
        $requests[] = $request;
        $owners[] = null;
      }
    }
    $indicators = $elapsed > 0 ? array_keys(self::INDICATORS) : [];
    $historyIndex = [];
    foreach (self::historyRequests($indicators, '', $year, $elapsed, [], $now) as $slot => $request) {
      $historyIndex[$slot] = count($requests);
      $requests[] = $request;
      $owners[] = null;
    }
    $pendingIndex = count($requests);
    $requests[] = self::pendingRequest($year, '');
    $owners[] = null;
    $responses = ($this->fetch)($requests);
    $execution = [];
    foreach ($owners as $index => $key) {
      if ($key !== null) {
        $execution[$key][] = ['request' => $requests[$index], 'response' => $responses[$index] ?? null];
      }
    }
    $activities = [];
    foreach ($groups as $key => $group) {
      $activity = self::activity($group, $execution[$key] ?? [], $month);
      if (self::byMedium($group)) {
        $activity['by_medium'] = self::mediumBreakdown($execution[$key][0]['response'] ?? null, $month);
      }
      $activity['available'] = $elapsed === 0 || $activity['available'];
      $activity['by_area'] = self::areaSplit($group, $activity, self::pick($responses, $splitIndex[$key] ?? []), '', $month, $elapsed);
      $activities[] = $activity;
    }
    $history = [];
    foreach ($historyIndex as $slot => $index) {
      $history[$slot] = $responses[$index] ?? null;
    }
    return ['year' => $year, 'month' => $month, 'activities' => $activities, 'indicators' => self::indicators($indicators, $history, $year, $elapsed, true), 'pending_deliveries' => self::pendingDeliveries($responses[$pendingIndex] ?? null, true)];
  }

  /**
   * @param list<int> $cargoIds cargos de la persona (deciden qué indicadores de cumplimiento ve y los temas de sus tareas)
   * @return array{year:int,month:int,activities:array<int,array<string,mixed>>,indicators:list<array<string,mixed>>}
   */
  public function build(string $employeeId, int $year, int $month, array $cargoIds = [], ?\DateTimeImmutable $now = null): array
  {
    // Sin id, Reportes devolvería los presupuestos de todos los funcionarios.
    if (trim($employeeId) === '') {
      return ['year' => $year, 'month' => $month, 'activities' => [], 'indicators' => [], 'pending_deliveries' => null];
    }
    $groups = self::groupBudget($this->budgetRows($year, $employeeId));
    $elapsed = self::elapsedMonth($year, $month, $now);

    $requests = [];
    $owners = [];
    $splitIndex = [];
    foreach ($groups as $key => $group) {
      foreach (self::executionRequests($group, $employeeId, $year, $elapsed) as $request) {
        $requests[] = $request;
        $owners[] = $key;
      }
      foreach (self::splitRequests($group, $employeeId, $year, $elapsed) as $slot => $request) {
        $splitIndex[$key][$slot] = count($requests);
        $requests[] = $request;
        $owners[] = null;
      }
    }
    // Los indicadores de cumplimiento van en la misma tanda de lecturas: una por tipo y por mes.
    $indicators = $elapsed > 0 ? self::indicatorKeys($employeeId, $cargoIds) : [];
    $historyIndex = [];
    foreach (self::historyRequests($indicators, $employeeId, $year, $elapsed, $cargoIds, $now) as $slot => $request) {
      $historyIndex[$slot] = count($requests);
      $requests[] = $request;
      $owners[] = null;
    }
    $pendingIndex = count($requests);
    $requests[] = self::pendingRequest($year, $employeeId);
    $owners[] = null;
    $responses = ($this->fetch)($requests);

    $execution = [];
    $detail = [];
    foreach ($owners as $index => $key) {
      if ($key === null) {
        continue;
      }
      if (!empty($requests[$index]['incluir_detalle'])) {
        $detail[$key] = $responses[$index] ?? null;
        continue;
      }
      $execution[$key][] = ['request' => $requests[$index], 'response' => $responses[$index] ?? null];
    }

    $activities = [];
    foreach ($groups as $key => $group) {
      $activity = self::activity($group, $execution[$key] ?? [], $month);
      if (self::byMedium($group)) {
        $activity['by_medium'] = self::mediumBreakdown($detail[$key] ?? null, $month);
      }
      $activity['available'] = $elapsed === 0 || $activity['available'];
      $activity['by_area'] = self::areaSplit($group, $activity, self::pick($responses, $splitIndex[$key] ?? []), $employeeId, $month, $elapsed);
      $activities[] = $activity;
    }
    $history = [];
    foreach ($historyIndex as $slot => $index) {
      $history[$slot] = $responses[$index] ?? null;
    }
    return ['year' => $year, 'month' => $month, 'activities' => $activities, 'indicators' => self::indicators($indicators, $history, $year, $elapsed), 'pending_deliveries' => self::pendingDeliveries($responses[$pendingIndex] ?? null, false)];
  }

  /** @param array<int,?array> $responses @param array<string,int> $slots @return array<string,?array> */
  private static function pick(array $responses, array $slots): array
  {
    $out = [];
    foreach ($slots as $slot => $index) {
      $out[$slot] = $responses[$index] ?? null;
    }
    return $out;
  }

  /**
   * Lecturas para separar por área la ejecución de una actividad con metas en varias áreas. Reportes da la misma
   * ejecución con o sin área en casi todas, así que se separa con el dato de cada registro (SPLIT_FIELDS: la categoría
   * Arriendo/Venta de captaciones y precaptaciones, el tema de las tareas); si no lo trae, se pide por área (`area`), que
   * solo vale si las áreas suman lo ejecutado (Número de negocios). Oferta y Club PPH no se pueden separar.
   * @return array<string,array<string,scalar>> «detalle» o el nombre de cada área
   */
  private static function splitRequests(array $group, string $employeeId, int $year, int $elapsed): array
  {
    if (count($group['areas']) < 2 || self::isStock($group) || $elapsed === 0) {
      return [];
    }
    $base = ['route' => 'ejecucion/mensual', 'year' => $year, 'tipo' => self::executionType($group), 'tipo_valor' => $group['value_type']] + ($employeeId !== '' ? ['id_empleado' => $employeeId] : []);
    if (self::splitField($group) !== null) {
      return $group['value_type'] === 'valor' ? [] : ['detalle' => $base + ['incluir_detalle' => 1]];
    }
    if (!in_array(self::fold($group['type']), self::AREA_PARAM_TYPES, true)) {
      return [];
    }
    // Con `area=Arrendamientos` Reportes devuelve el total: se piden las demás y la primera es el resto.
    $out = [];
    foreach (array_slice($group['areas'], 1) as $area) {
      $out[$area['name']] = $base + ['area' => $area['name']];
    }
    return $out;
  }

  private static function splitField(array $group): ?string
  {
    return self::SPLIT_FIELDS[self::fold($group['type'])] ?? null;
  }

  /**
   * La actividad de cada área: su meta y, si se pudo separar, su ejecución. Un mes cuyo detalle no cuadra con lo
   * ejecutado queda sin ejecución por área (nunca se reparte a ojo). Un registro de «Arriendo/Venta» cuenta en las dos.
   * @param array<string,?array> $split @param array<string,mixed> $activity
   * @return list<array<string,mixed>>
   */
  private static function areaSplit(array $group, array $activity, array $split, string $employeeId, int $month, int $elapsed): array
  {
    if (count($group['areas']) < 2) {
      return [];
    }
    $total = [];
    for ($m = 1; $m <= $month; $m++) {
      $total[$m] = (float) ($activity['months'][$m]['done'] ?? 0);
    }
    $done = [];
    foreach ($group['areas'] as $area) {
      $done[$area['name']] = array_fill(1, 12, null);
    }
    if (isset($split['detalle']) && is_array($split['detalle']['items'] ?? null)) {
      $field = (string) self::splitField($group);
      $rows = [];
      foreach ($split['detalle']['items'] as $item) {
        foreach (is_array($item) ? (array) ($item['detalle'] ?? []) : [] as $row) {
          $m = is_array($row) ? (int) ($row['month'] ?? $item['month'] ?? 0) : 0;
          if ($m >= 1 && $m <= $elapsed) {
            $rows[$m][] = $row;
          }
        }
      }
      for ($m = 1; $m <= $elapsed; $m++) {
        $list = $rows[$m] ?? [];
        if ($employeeId !== '' && count($list) !== (int) round($total[$m])) {
          $list = array_values(array_filter($list, static fn(array $row): bool => trim((string) ($row['id_empleado'] ?? '')) === $employeeId));
        }
        if (count($list) !== (int) round($total[$m])) {
          continue;
        }
        foreach (array_keys($done) as $name) {
          $done[$name][$m] = 0.0;
        }
        foreach ($list as $row) {
          foreach (self::areasOf((string) ($row[$field] ?? '')) as $name) {
            if (isset($done[$name])) {
              $done[$name][$m] += 1.0;
            }
          }
        }
      }
    } elseif ($split !== []) {
      $byArea = [];
      foreach ($split as $name => $response) {
        foreach (is_array($response) ? (array) ($response['items'] ?? []) : [] as $item) {
          $m = is_array($item) ? (int) ($item['month'] ?? 0) : 0;
          if ($m >= 1 && $m <= 12) {
            $byArea[$name][$m] = (float) ($item['ejecutado'] ?? 0);
          }
        }
      }
      $names = array_keys($done);
      $first = array_shift($names);
      for ($m = 1; $m <= $elapsed; $m++) {
        $others = array_map(static fn(string $name): ?float => $byArea[$name][$m] ?? null, $names);
        $rest = $total[$m] - array_sum($others);
        if (in_array(null, $others, true) || $rest < -0.5) {
          continue;
        }
        $done[$first][$m] = max(0.0, $rest);
        foreach ($names as $i => $name) {
          $done[$name][$m] = $others[$i];
        }
      }
    }
    $splittable = (self::splitField($group) !== null && $group['value_type'] !== 'valor') || in_array(self::fold($group['type']), self::AREA_PARAM_TYPES, true);
    $out = [];
    foreach ($group['areas'] as $area) {
      $series = $done[$area['name']];
      // En un año futuro no hay ejecución: queda «separada» si la actividad se puede separar.
      $separated = $elapsed === 0 ? $splittable : !in_array(null, array_slice($series, 0, $elapsed, true), true);
      $months = [];
      $accTarget = 0.0;
      $accDone = 0.0;
      $stock = self::isStock($group);
      for ($m = 1; $m <= $month; $m++) {
        $accTarget = $stock ? $area['targets'][$m] : $accTarget + $area['targets'][$m];
        $accDone = $stock ? (float) ($series[$m] ?? 0) : $accDone + (float) ($series[$m] ?? 0);
        $months[$m] = $series[$m] === null && $m <= $elapsed ? ['target' => $area['targets'][$m], 'done' => null, 'pct' => null] : self::figures($area['targets'][$m], (float) ($series[$m] ?? 0));
      }
      $withTarget = array_filter($area['targets'], static fn(float $value): bool => $value > 0);
      $yearTarget = $stock ? ($withTarget !== [] ? (float) end($withTarget) : 0.0) : (float) array_sum($area['targets']);
      $out[] = [
        'name' => $area['name'],
        'separated' => $separated,
        'month' => $months[$month],
        'months' => $months,
        'accumulated' => $separated || $elapsed === 0 ? self::figures($accTarget, $accDone) : ['target' => $accTarget, 'done' => null, 'pct' => null],
        'year' => $separated || $elapsed === 0 ? self::figures($yearTarget, $accDone) : ['target' => $yearTarget, 'done' => null, 'pct' => null],
        'targets' => $area['targets'],
      ];
    }
    return $out;
  }

  /** Áreas de un registro según su categoría o tema («Arriendo/Venta» va a las dos). @return list<string> */
  private static function areasOf(string $value): array
  {
    $value = self::fold($value);
    $out = [];
    if (str_contains($value, 'arrend') || str_contains($value, 'arriendo')) {
      $out[] = self::AREA_NAMES[1];
    }
    if (str_contains($value, 'venta')) {
      $out[] = self::AREA_NAMES[2];
    }
    return $out;
  }

  /**
   * Cargos con que se decide qué ve la persona: su cargo principal (el primero de id_cargo, como Reportes) y los que
   * suma (copia de CARGOS_SUMADOS en reportes/frontend/src/config/ejecucionTipos.js: mantener ambas iguales).
   * @param list<int> $cargoIds @return list<int>
   */
  public static function effectiveCargos(array $cargoIds): array
  {
    $cargo = (int) ($cargoIds[0] ?? 0);
    return $cargo > 0 ? array_merge([$cargo], self::SUMMED_CARGOS[$cargo] ?? []) : [];
  }

  /** Indicadores que ve la persona según sus cargos y las exclusiones de Reportes. @param list<int> $cargoIds @return list<string> */
  private static function indicatorKeys(string $employeeId, array $cargoIds): array
  {
    // Con cargos sumados se ve lo que vea cualquiera de ellos.
    $cargos = self::effectiveCargos($cargoIds) ?: [0];
    $excluded = self::EXCLUDED_INDICATORS[trim($employeeId)] ?? [];
    $keys = [];
    foreach (self::INDICATORS as $key => $indicator) {
      if (array_diff($cargos, $indicator['hidden_cargos']) !== [] && !in_array($indicator['reportes'], $excluded, true)) {
        $keys[] = $key;
      }
    }
    return $keys;
  }

  /**
   * Una lectura de `historial` por tipo y por mes, del 1 al de corte, a la fecha de cierre de cada mes (hoy si el
   * mes no ha terminado). Reportes guarda una foto diaria, así que el cierre de cada mes es su cumplimiento.
   * @param list<string> $keys @param list<int> $cargoIds @return array<string,array<string,scalar>> clave «tipo|mes»
   */
  private static function historyRequests(array $keys, string $employeeId, int $year, int $month, array $cargoIds, ?\DateTimeImmutable $now): array
  {
    $zone = new \DateTimeZone('America/Bogota');
    $now ??= new \DateTimeImmutable('now', $zone);
    $requests = [];
    foreach ($keys as $key) {
      $tipo = self::INDICATORS[$key]['tipo'];
      for ($m = 1; $m <= $month; $m++) {
        $end = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $m), $zone))->modify('last day of this month');
        $request = ['route' => 'historial', 'tipo' => $tipo, 'fecha_ref' => ($end > $now ? $now : $end)->format('Y-m-d'), 'fallback_forward' => 1] + ($employeeId !== '' ? ['id_empleado' => $employeeId] : []);
        if ($tipo === 'tickets') {
          $temas = self::ticketTopics($cargoIds);
          if (count($temas) === 1) {
            $request['tema'] = $temas[0];
          } elseif ($temas !== []) {
            $request['temas'] = implode(',', $temas);
          }
        }
        $requests[$tipo . '|' . $m] = $request;
      }
    }
    return $requests;
  }

  /** Temas de las tareas según los cargos (con los sumados), como getTemasAyudaTicketsByCargo (dashboardUtils.js). @param list<int> $cargoIds @return list<string> */
  private static function ticketTopics(array $cargoIds): array
  {
    $topics = [];
    foreach (self::effectiveCargos($cargoIds) as $cargo) {
      $topics = array_merge($topics, self::CARGO_TICKET_TOPICS[$cargo] ?? []);
    }
    return array_values(array_unique($topics));
  }

  /**
   * Cifras de un mes: total, cumplidos y el desglose por estado, como las tarjetas del Reporte funcionario
   * (renderSnapshotCardsByTipo en EjecucionMensual.jsx). Las tareas en Reportes solo cumplen o incumplen (no tienen
   * alerta); los avisos nuevos pendientes se separan en a tiempo y atrasados cuando Reportes los trae.
   * @param array<string,mixed> $row @return array{total:int,done:int,pct:?float,breakdown:list<array{label:string,value:int,tone:string}>}
   */
  private static function indicatorFigures(string $key, array $row): array
  {
    $int = static fn(mixed $value): int => (int) (is_numeric($value) ? $value : 0);
    $retoques = is_array($row['retoques'] ?? null) ? $row['retoques'] : [];
    switch ($key) {
      case 'tareas':
        $total = $int($row['total'] ?? 0);
        $done = $int($row['cumple'] ?? 0);
        $breakdown = [['Cumplen', $done, 'ok'], ['Incumplen', $int($row['incumple'] ?? $total - $done), 'bad']];
        break;
      case 'inmuebles':
        $total = $int($row['total'] ?? 0);
        $done = $int($row['al_dia'] ?? 0);
        $breakdown = [['Al día', $done, 'ok'], ['En alerta', $int($row['alerta'] ?? 0), 'warn'], ['Vencidos', $int($row['vencido'] ?? 0), 'bad']];
        break;
      case 'avisos_nuevos':
        $total = $int($row['total_deseados'] ?? 0);
        $done = $int($row['total_colocados'] ?? 0);
        $pending = $int($row['total_pendientes'] ?? $row['nuevos'] ?? $total - $done);
        $states = is_array($row['nuevos_estados'] ?? null) ? $row['nuevos_estados'] : [];
        $breakdown = [['Colocados', $done, 'ok']];
        if ($states !== [] && $int($states['total'] ?? -1) === $pending) {
          $breakdown[] = ['Pendientes a tiempo', $int($states['a_tiempo'] ?? 0), 'warn'];
          $breakdown[] = ['Pendientes atrasados', $int($states['atrasado'] ?? 0), 'bad'];
        } else {
          $breakdown[] = ['Pendientes', $pending, 'bad'];
        }
        break;
      default:
        $total = $int($retoques['total'] ?? 0);
        $done = $int($retoques['ok'] ?? 0);
        $breakdown = [['Al día', $done, 'ok'], ['En alerta', $int($retoques['alerta'] ?? 0), 'warn'], ['Vencidos', $int($retoques['vencido'] ?? 0), 'bad']];
    }
    return [
      'total' => $total,
      'done' => $done,
      'pct' => $total > 0 ? round($done * 100 / $total, 1) : null,
      'breakdown' => array_map(static fn(array $item): array => ['label' => $item[0], 'value' => $item[1], 'tone' => $item[2]], $breakdown),
    ];
  }

  /**
   * Cada indicador con su mes de corte (y desglose), cada mes del año y lo acumulado: la suma de los cumplidos de
   * cada cierre de mes frente a la suma de sus totales. No tienen meta propia: la meta es el 100 % de lo que hay.
   * Un mes anterior sin foto propia (Reportes devolvió la de un mes posterior) queda sin datos para no contarlo dos veces.
   * Toda la empresa suma las fotos de todos los funcionarios.
   * @param list<string> $keys @param array<string,?array> $history clave «tipo|mes»
   * @return list<array<string,mixed>>
   */
  private static function indicators(array $keys, array $history, int $year, int $month, bool $team = false): array
  {
    $out = [];
    foreach ($keys as $key) {
      $indicator = self::INDICATORS[$key];
      $months = [];
      $sumTotal = 0;
      $sumDone = 0;
      $available = true;
      $current = ['total' => 0, 'done' => 0, 'pct' => null, 'breakdown' => []];
      for ($m = 1; $m <= $month; $m++) {
        $response = $history[$indicator['tipo'] . '|' . $m] ?? null;
        if (!is_array($response) || empty($response['success'])) {
          if ($m === $month) {
            $available = false;
          }
          $months[$m] = null;
          continue;
        }
        $row = $team ? self::teamRow((array) ($response['data'] ?? [])) : (is_array($response['data'][0] ?? null) ? $response['data'][0] : []);
        $snapshot = (string) ($team ? ($response['fecha_snapshot_ref'] ?? '') : ($row['fecha_snapshot'] ?? $response['fecha_snapshot_ref'] ?? ''));
        // Un mes no toma la foto de otro: con fallback_forward Reportes devuelve la siguiente que tenga, y un año sin
        // fotos (2024) repetía la de 2025. Solo el mes en curso puede quedarse con la de un día anterior.
        $snapshotMonth = substr($snapshot, 0, 7);
        $target = sprintf('%04d-%02d', $year, $m);
        if ($snapshot !== '' && ($snapshotMonth > $target || ($m < $month && $snapshotMonth !== $target))) {
          $months[$m] = null;
          continue;
        }
        $figures = self::indicatorFigures($key, $row);
        $months[$m] = ['total' => $figures['total'], 'done' => $figures['done'], 'pct' => $figures['pct']];
        $sumTotal += $figures['total'];
        $sumDone += $figures['done'];
        if ($m === $month) {
          $current = $figures;
        }
      }
      $accumulated = ['total' => $sumTotal, 'done' => $sumDone, 'pct' => $sumTotal > 0 ? round($sumDone * 100 / $sumTotal, 1) : null];
      $out[] = [
        'key' => $key,
        'name' => $indicator['name'],
        'done_label' => $indicator['done_label'],
        'total' => $current['total'],
        'done' => $current['done'],
        'pct' => $current['pct'],
        'breakdown' => $current['breakdown'],
        'available' => $available,
        'months' => $months,
        'accumulated' => $accumulated,
      ];
    }
    return $out;
  }

  /**
   * Suma de las fotos de todos los funcionarios de un indicador: cada cifra (y las de retoques y estados de los nuevos)
   * se suma. Se cuentan todos: las exclusiones de Reportes (EXCLUDED_INDICATORS) solo deciden qué ve cada persona en su
   * reporte; quienes tienen avisos de retoque (Jocabeth, Gloria, Kellys…) están excluidos y sin ellos el total era cero.
   * @param array<mixed> $rows @return array<string,mixed>
   */
  private static function teamRow(array $rows): array
  {
    $sum = static function (array $into, array $row) use (&$sum): array {
      foreach ($row as $field => $value) {
        if (is_array($value)) {
          $into[$field] = $sum(is_array($into[$field] ?? null) ? $into[$field] : [], $value);
        } elseif (is_numeric($value) && !in_array($field, ['id_empleado', 'porcentaje_cumple'], true)) {
          $into[$field] = ($into[$field] ?? 0) + (float) $value;
        }
      }
      return $into;
    };
    $total = [];
    foreach ($rows as $row) {
      if (is_array($row)) {
        $total = $sum($total, $row);
      }
    }
    return $total;
  }

  /**
   * Pendientes por entregar: estudios a la aseguradora aprobados cuyo contrato falta entregar, acumulados (como
   * PendientesEntregaStatus del Reporte funcionario, con reportes/estudios-aseguradoras e include_acumulado). Sin
   * funcionario es el global de la empresa.
   * @return array<string,scalar>
   */
  private static function pendingRequest(int $year, string $employeeId): array
  {
    return ['route' => 'reportes/estudios-aseguradoras', 'year' => $year, 'include_acumulado' => 1] + ($employeeId !== '' ? ['id_empleado' => $employeeId] : []);
  }

  /** @return array{available:bool,total:int,value:float,rows:list<array<string,mixed>>} */
  private static function pendingDeliveries(?array $response, bool $team): array
  {
    $block = is_array($response) ? ($response['pendientes_entrega_acumulado'] ?? null) : null;
    if (!is_array($block) || !is_array($block['detalle'] ?? null)) {
      return ['available' => false, 'total' => 0, 'value' => 0.0, 'rows' => []];
    }
    $rows = [];
    foreach ($block['detalle'] as $row) {
      if (!is_array($row)) {
        continue;
      }
      $rows[] = [
        'solicitud' => trim((string) ($row['num_solicitud'] ?? '')),
        'cliente' => trim((string) ($row['cliente'] ?? '')),
        'aseguradora' => trim((string) ($row['aseguradora'] ?? '')),
        'funcionario' => $team ? trim((string) ($row['funcionario'] ?? '')) : '',
        'fecha' => substr(trim((string) ($row['fecha_ref'] ?? '')), 0, 10),
        'dias' => (int) ($row['dias'] ?? 0),
        'estado' => trim((string) ($row['estado_contrato'] ?? '')),
        'tarea' => trim((string) ($row['ticket_entrega'] ?? '')),
        'valor' => (float) ($row['valor'] ?? 0),
      ];
    }
    usort($rows, static fn(array $a, array $b): int => $b['dias'] <=> $a['dias']);
    return ['available' => true, 'total' => count($rows), 'value' => array_sum(array_column($rows, 'valor')), 'rows' => $rows];
  }

  /** Actividad pedida en «Ver detalles». @param array<string,mixed> $input */
  public static function detailType(array $input): string
  {
    $type = is_scalar($input['tipo'] ?? null) ? trim((string) $input['tipo']) : '';
    if ($type === '' || mb_strlen($type) > 120) {
      throw new \DomainException('Elige una actividad para ver su detalle.');
    }
    return $type;
  }

  /** Campos por los que se puede desglosar el detalle de una actividad, en este orden. */
  private const DIMENSIONS = [
    'tipo_inmueble' => 'Tipo de inmueble', 'destinacion' => 'Destinación', 'categoria' => 'Categoría',
    'tipo_captacion' => 'Tipo de captación', 'estado' => 'Estado', 'estado_contrato' => 'Estado del contrato',
    'aseguradora' => 'Aseguradora', 'estrato' => 'Estrato', 'barrio' => 'Barrio', 'ruta' => 'Ruta', 'medio' => 'Medio',
    'origen' => 'Origen', 'procedencia' => 'Procedencia', 'tema_ayuda' => 'Tema', 'departamento' => 'Departamento',
    'prioridad' => 'Prioridad', 'tipo_aviso' => 'Tipo de aviso', 'uso' => 'Uso', 'tipo_llamada' => 'Tipo de llamada',
    'merece_ticket' => '¿Merece tarea?', 'pertenece_fondo' => 'Pertenece al fondo', 'sucursal' => 'Sucursal',
    'funcionario' => 'Funcionario',
  ];
  /** Datos de cada registro que se muestran en la lista (nunca el teléfono del cliente). */
  private const RECORD_FIELDS = [
    'fecha' => ['fecha_evento', 'fecha_entrega', 'fecha_ref'], 'inmueble' => ['id_inmueble', 'inmueble'],
    'referencia' => ['num_solicitud', 'contrato', 'id_ticket'], 'cliente' => ['cliente', 'arrendatario', 'nombre'],
    'direccion' => ['direccion_inmueble'], 'observacion' => ['observacion'],
  ];
  private const MONEY_FIELDS = ['valor', 'total_valor'];

  /**
   * Detalle de una actividad para «Ver detalles»: los registros con que Reportes la cuenta (ejecucion/mensual con
   * incluir_detalle) y por qué campos se pueden desglosar (tipo de inmueble, destinación, barrio, medio…).
   * Solo se entregan los registros que cuadran con lo ejecutado de cada mes: en algunas actividades Reportes devuelve
   * filas de todo el equipo aunque se pida un funcionario; entonces se toman las suyas por `id_empleado` y, si aun así
   * no cuadran, ese mes queda sin detalle (nunca se muestran registros de otros como si fueran de la persona).
   * @param string $employeeId vacío = toda la empresa
   * @return array<string,mixed>
   */
  public function detail(string $type, string $valueType, string $employeeId, int $year, int $month): array
  {
    $group = ['type' => self::typeName($type), 'value_type' => $valueType === 'valor' ? 'valor' : 'cantidad', 'targets' => []];
    $money = $group['value_type'] === 'valor';
    $base = ['year' => $year, 'tipo' => self::executionType($group), 'tipo_valor' => $group['value_type']];
    $out = ['name' => $group['type'], 'is_money' => $money, 'year' => $year, 'month' => $month, 'available' => false, 'months' => [], 'dimensions' => [], 'records' => [], 'unmatched' => []];
    if (self::isStock($group) || self::isRetired($group['type'])) {
      $out['message'] = 'Esta actividad es un inventario al cierre de cada mes: Reportes no la entrega registro por registro.';
      return $out;
    }
    $person = $employeeId !== '' ? ['id_empleado' => $employeeId] : [];
    $requests = [$base + $person + ['route' => 'ejecucion/mensual', 'incluir_detalle' => 1]];
    if ($person !== []) {
      $requests[] = $base + $person + ['route' => 'ejecucion/funcionario-mensual'];
    }
    $responses = ($this->fetch)($requests);
    $detail = $responses[0] ?? null;
    if (!is_array($detail) || !is_array($detail['items'] ?? null)) {
      $out['message'] = 'Reportes no entregó el detalle. Intenta de nuevo en unos minutos.';
      return $out;
    }
    // Lo ejecutado de cada mes con que se compara el detalle.
    $done = array_fill(1, 12, 0.0);
    foreach ((array) (($person !== [] ? ($responses[1]['items'] ?? null) : $detail['items']) ?? []) as $item) {
      $m = is_array($item) ? (int) ($item['month'] ?? 0) : 0;
      if ($m >= 1 && $m <= 12) {
        $done[$m] += (float) ($item['ejecutado'] ?? 0);
      }
    }
    $byMonth = [];
    foreach ($detail['items'] as $item) {
      foreach (is_array($item) ? (array) ($item['detalle'] ?? []) : [] as $row) {
        $m = is_array($row) ? (int) ($row['month'] ?? $item['month'] ?? 0) : 0;
        if ($m >= 1 && $m <= $month) {
          $byMonth[$m][] = $row;
        }
      }
    }
    $measure = static function (array $rows) use ($money): float {
      if (!$money) {
        return (float) count($rows);
      }
      $sum = 0.0;
      foreach ($rows as $row) {
        foreach (self::MONEY_FIELDS as $field) {
          if (isset($row[$field]) && is_numeric($row[$field])) {
            $sum += (float) $row[$field];
            break;
          }
        }
      }
      return $sum;
    };
    // Los conteos deben ser exactos; en pesos se tolera el redondeo.
    $same = static fn(float $a, float $b): bool => abs($a - $b) <= ($money ? max(1.0, abs($b) * 0.001) : 0.5);
    $records = [];
    $anyRows = false;
    for ($m = 1; $m <= $month; $m++) {
      $rows = $byMonth[$m] ?? [];
      $anyRows = $anyRows || $rows !== [];
      if (!$same($measure($rows), $done[$m]) && $person !== []) {
        $rows = array_values(array_filter($rows, static fn(array $row): bool => trim((string) ($row['id_empleado'] ?? '')) === $employeeId));
      }
      if (!$same($measure($rows), $done[$m])) {
        if ($done[$m] > 0 || $rows !== []) {
          $out['unmatched'][] = $m;
        }
        continue;
      }
      foreach ($rows as $row) {
        $records[] = self::record($row, $m, $money, $person === []);
      }
    }
    if (!$anyRows && array_sum($done) > 0) {
      $out['message'] = 'Reportes no tiene el detalle registro por registro de esta actividad.';
      return $out;
    }
    $dimensions = [];
    foreach (self::DIMENSIONS as $field => $label) {
      if ($field === 'funcionario' && $person !== []) {
        continue;
      }
      foreach ($records as $record) {
        if (($record['dims'][$field] ?? '') !== '') {
          $dimensions[] = ['key' => $field, 'label' => $label];
          break;
        }
      }
    }
    $out['available'] = true;
    $out['dimensions'] = $dimensions;
    $out['records'] = $records;
    return $out;
  }

  /** @param array<string,mixed> $row @return array<string,mixed> */
  private static function record(array $row, int $month, bool $money, bool $team): array
  {
    $dims = [];
    foreach (array_keys(self::DIMENSIONS) as $field) {
      if (($field === 'funcionario' && !$team) || !array_key_exists($field, $row)) {
        continue;
      }
      $value = trim((string) $row[$field]);
      if ($field === 'medio' && $value !== '') {
        $value = mb_convert_case(mb_strtolower($value, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
      }
      $dims[$field] = $value;
    }
    $record = ['month' => $month, 'dims' => $dims, 'value' => null];
    foreach (self::RECORD_FIELDS as $key => $fields) {
      $record[$key] = '';
      foreach ($fields as $field) {
        $value = trim((string) ($row[$field] ?? ''));
        if ($value !== '') {
          $record[$key] = $key === 'fecha' ? substr($value, 0, 10) : $value;
          break;
        }
      }
    }
    foreach (self::MONEY_FIELDS as $field) {
      if (isset($row[$field]) && is_numeric($row[$field])) {
        $record['value'] = (float) $row[$field];
        break;
      }
    }
    if (!$money && $record['value'] === null && isset($row['valor_canon']) && is_numeric($row['valor_canon'])) {
      $record['value'] = (float) $row['valor_canon'];
    }
    return $record;
  }

  private static function fold(string $value): string
  {
    $value = mb_strtolower(trim($value), 'UTF-8');
    return strtr($value, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
  }

  /** Nombre con que se muestra y se consulta el tipo (el antiguo de miembros vinculados pasa al actual). */
  public static function typeName(string $type): string
  {
    return str_starts_with(self::fold($type), self::LEGACY_MEMBERS) ? self::MEMBERS : trim($type);
  }

  public static function isRetired(string $type): bool
  {
    return in_array(self::fold($type), self::RETIRED, true);
  }

  /** Meta de un área comercial y que se mide como cantidad o valor (no en %). */
  public static function isCommercialActivity(array $row): bool
  {
    $area = (int) ($row['id_area'] ?? 0);
    if ($area > 0 && !in_array($area, self::COMMERCIAL_AREAS, true)) {
      return false;
    }
    $type = self::fold((string) ($row['tipo_presupuesto'] ?? ''));
    foreach (self::PERCENT_TYPES as $percent) {
      if (str_starts_with($type, $percent)) {
        return false;
      }
    }
    return true;
  }

  /** Llamadas recibidas y tareas asignadas: se desglosan por medio. */
  private static function byMedium(array $group): bool
  {
    $type = self::fold($group['type']);
    return $group['value_type'] !== 'valor' && (str_starts_with($type, 'numero de llamadas recibidas en') || str_starts_with($type, 'tareas asignadas en'));
  }

  /** @param array<int,array<string,mixed>> $rows @return array<string,array<string,mixed>> */
  private static function groupBudget(array $rows): array
  {
    $groups = [];
    foreach ($rows as $row) {
      $type = self::typeName((string) ($row['tipo_presupuesto'] ?? ''));
      $month = (int) ($row['month'] ?? 0);
      $value = (float) ($row['value'] ?? 0);
      if ($type === '' || self::isRetired($type) || !self::isCommercialActivity($row) || $month < 1 || $month > 12 || $value <= 0) {
        continue;
      }
      $valueType = strtolower(trim((string) ($row['tipo_valor'] ?? ''))) === 'valor' ? 'valor' : 'cantidad';
      $key = $type . '|' . $valueType;
      $groups[$key] ??= ['type' => $type, 'value_type' => $valueType, 'targets' => array_fill(1, 12, 0.0), 'areas' => []];
      $groups[$key]['targets'][$month] += $value;
      $area = self::area($row);
      $groups[$key]['areas'][$area['order']] ??= ['name' => $area['name'], 'target' => 0.0, 'targets' => array_fill(1, 12, 0.0)];
      $groups[$key]['areas'][$area['order']]['target'] += $value;
      $groups[$key]['areas'][$area['order']]['targets'][$month] += $value;
    }
    // Reportes da la misma ejecución con o sin área (solo separa la meta): una actividad con metas en varias áreas
    // (Captaciones en Arrendamientos y Ventas) es una sola fila, en el grupo de sus áreas, con la meta de cada una.
    foreach ($groups as &$group) {
      ksort($group['areas']);
      $group['area_order'] = array_keys($group['areas']);
      $group['areas'] = array_values($group['areas']);
      $names = array_column($group['areas'], 'name');
      $group['area'] = count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' y ' . end($names) : (string) $names[0];
    }
    unset($group);
    // Por área (en el orden de Reportes) y, dentro de cada una, por nombre.
    uasort($groups, static fn(array $a, array $b): int => [$a['area_order'], self::fold($a['type']), $a['value_type']] <=> [$b['area_order'], self::fold($b['type']), $b['value_type']]);
    return $groups;
  }

  /** Área comercial de una meta: nombre y orden. @param array<string,mixed> $row @return array{name:string,order:int} */
  private static function area(array $row): array
  {
    $id = (int) ($row['id_area'] ?? 0);
    $name = trim((string) ($row['area'] ?? ''));
    if ($id <= 0 && $name !== '') {
      foreach (self::AREA_NAMES as $areaId => $areaName) {
        if (self::fold($areaName) === self::fold($name)) {
          $id = $areaId;
        }
      }
    }
    $order = array_search($id, self::COMMERCIAL_AREAS, true);
    return ['name' => self::AREA_NAMES[$id] ?? ($name !== '' ? $name : 'Otras actividades'), 'order' => $order === false ? 99 : (int) $order];
  }

  /** La oferta en cantidad es un inventario: se lee al cierre de cada mes, no se suma. */
  private static function isStock(array $group): bool
  {
    return self::fold($group['type']) === 'oferta inmobiliaria' && $group['value_type'] !== 'valor';
  }

  /** Tipo con que se consulta la ejecución (Desocupaciones se pide en números o en valores). */
  private static function executionType(array $group): string
  {
    if ($group['type'] === 'Desocupaciones del Mes') {
      return $group['value_type'] === 'valor' ? 'Desocupaciones del Mes en Valores' : 'Desocupaciones del Mes en Numeros';
    }
    return $group['type'];
  }

  /** @return array<int,array<string,scalar>> */
  private static function executionRequests(array $group, string $employeeId, int $year, int $month): array
  {
    $base = ['year' => $year, 'tipo' => self::executionType($group), 'tipo_valor' => $group['value_type']] + ($employeeId !== '' ? ['id_empleado' => $employeeId] : []);
    $requests = [];
    if (!self::isStock($group)) {
      $requests[] = $base + ['route' => 'ejecucion/funcionario-mensual'];
    } else {
      for ($m = 1; $m <= $month; $m++) {
        $requests[] = $base + ['route' => 'ejecucion/snapshot-mes', 'mes' => $m];
      }
    }
    if (self::byMedium($group)) {
      $requests[] = $base + ['route' => 'ejecucion/mensual', 'incluir_detalle' => 1];
    }
    return $requests;
  }

  /** Conteo del mes por medio, de mayor a menor. @return list<array{name:string,total:int}>|null null si Reportes no respondió */
  private static function mediumBreakdown(?array $response, int $month): ?array
  {
    if (!is_array($response) || !isset($response['items']) || !is_array($response['items'])) {
      return null;
    }
    $counts = [];
    foreach ($response['items'] as $item) {
      if (!is_array($item)) {
        continue;
      }
      foreach ((array) ($item['detalle'] ?? []) as $row) {
        if (!is_array($row) || (int) ($row['month'] ?? $item['month'] ?? 0) !== $month) {
          continue;
        }
        $medium = trim((string) ($row['medio'] ?? $row['canal'] ?? ''));
        $medium = $medium !== '' ? mb_convert_case(mb_strtolower($medium, 'UTF-8'), MB_CASE_TITLE, 'UTF-8') : 'Sin medio';
        $counts[$medium] = ($counts[$medium] ?? 0) + 1;
      }
    }
    arsort($counts);
    $out = [];
    foreach ($counts as $name => $total) {
      $out[] = ['name' => (string) $name, 'total' => (int) $total];
    }
    return $out;
  }

  /** @param array<int,array{request:array,response:?array}> $results */
  private static function activity(array $group, array $results, int $month): array
  {
    $stock = self::isStock($group);
    $done = array_fill(1, 12, 0.0);
    $available = $results !== [];
    foreach ($results as $result) {
      $response = $result['response'];
      if (!is_array($response) || (empty($response['success']) && !isset($response['ejecutado']))) {
        $available = false;
        continue;
      }
      if ($stock && isset($result['request']['mes'])) {
        $done[(int) $result['request']['mes']] = (float) ($response['ejecutado'] ?? 0);
        continue;
      }
      foreach ((array) ($response['items'] ?? []) as $item) {
        $itemMonth = is_array($item) ? (int) ($item['month'] ?? 0) : 0;
        if ($itemMonth >= 1 && $itemMonth <= 12) {
          // La oferta de toda la empresa llega por mes como inventario: se toma, no se suma.
          $done[$itemMonth] = ($stock ? 0.0 : $done[$itemMonth]) + (float) ($item['ejecutado'] ?? 0);
        }
      }
    }

    $months = [];
    $accumulatedTarget = 0.0;
    $accumulatedDone = 0.0;
    for ($m = 1; $m <= $month; $m++) {
      $accumulatedTarget = $stock ? $group['targets'][$m] : $accumulatedTarget + $group['targets'][$m];
      $accumulatedDone = $stock ? $done[$m] : $accumulatedDone + $done[$m];
      $months[$m] = self::figures($group['targets'][$m], $done[$m]);
    }

    // Meta del año completo: la suma de los 12 meses; en la oferta, la del último mes con meta (es un inventario).
    $yearTarget = array_sum($group['targets']);
    if ($stock) {
      $withTarget = array_filter($group['targets'], static fn(float $value): bool => $value > 0);
      $yearTarget = $withTarget !== [] ? (float) end($withTarget) : 0.0;
    }

    return [
      'name' => $group['type'],
      'area' => $group['area'] ?? 'Otras actividades',
      // Meta del año de cada área; en la oferta (inventario), la del último mes con meta.
      'areas' => array_map(static function (array $area) use ($stock): array {
        $withTarget = array_filter($area['targets'], static fn(float $value): bool => $value > 0);
        return ['name' => $area['name'], 'target' => $stock ? ($withTarget !== [] ? (float) end($withTarget) : 0.0) : $area['target']];
      }, $group['areas'] ?? []),
      'is_money' => $group['value_type'] === 'valor',
      'stock' => $stock,
      'available' => $available,
      'month' => $months[$month],
      'accumulated' => self::figures($accumulatedTarget, $accumulatedDone),
      'year' => self::figures((float) $yearTarget, $accumulatedDone),
      'months' => $months,
      'targets' => $group['targets'],
    ];
  }

  /** @return array{target:float,done:float,pct:?float} */
  private static function figures(float $target, float $done): array
  {
    return ['target' => $target, 'done' => $done, 'pct' => $target > 0 ? round($done * 100 / $target, 1) : null];
  }

  /**
   * @param array<int,array<string,scalar>> $requests
   * @return array<int,?array>
   */
  private static function fetchAll(array $requests): array
  {
    $responses = [];
    foreach (array_chunk($requests, self::CONCURRENCY, true) as $chunk) {
      $multi = curl_multi_init();
      $handles = [];
      foreach ($chunk as $index => $params) {
        $handle = curl_init(self::API_URL . '?' . http_build_query($params));
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_HTTPHEADER => self::apiHeaders()]);
        curl_multi_add_handle($multi, $handle);
        $handles[$index] = $handle;
      }
      do {
        $status = curl_multi_exec($multi, $running);
        if ($running) {
          curl_multi_select($multi, 1.0);
        }
      } while ($running && $status === CURLM_OK);
      foreach ($handles as $index => $handle) {
        $ok = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE) === 200;
        $decoded = $ok ? json_decode((string) curl_multi_getcontent($handle), true) : null;
        $responses[$index] = is_array($decoded) ? $decoded : null;
        curl_multi_remove_handle($multi, $handle);
        curl_close($handle);
      }
      curl_multi_close($multi);
    }
    return $responses;
  }

  /**
   * Token de la API de Reportes gerenciales (REPORTES_API_TOKEN en .env): es un solo token, el mismo de REPORTES_API_TOKEN
   * en el config.php de Reportes y de reportes_token en cartera. Sin token, el pedido sale como antes.
   * @return array<int,string>
   */
  private static function apiHeaders(): array
  {
    $token = trim((string) (getenv('REPORTES_API_TOKEN') ?: ($_ENV['REPORTES_API_TOKEN'] ?? '')));
    return $token !== '' ? ['X-Reportes-Token: ' . $token, 'X-Reportes-Cliente: panel comercial'] : [];
  }
}
