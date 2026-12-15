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

  /**
   * Año y mes de corte pedidos, sin pasar del mes en curso (Bogotá).
   * @param array<string,mixed> $input
   * @return array{year:int,month:int,current_year:int,current_month:int}
   */
  public static function period(array $input, ?\DateTimeImmutable $now = null): array
  {
    $now ??= new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota'));
    $currentYear = (int) $now->format('Y');
    $currentMonth = (int) $now->format('n');
    $year = (int) ($input['year'] ?? 0);
    $year = $year >= 2020 && $year <= $currentYear ? $year : $currentYear;
    $maxMonth = $year === $currentYear ? $currentMonth : 12;
    $month = (int) ($input['month'] ?? 0);
    $month = $month >= 1 && $month <= $maxMonth ? $month : $maxMonth;
    return ['year' => $year, 'month' => $month, 'current_year' => $currentYear, 'current_month' => $currentMonth];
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
      if ($id !== '' && ctype_digit($id) && $type !== '' && !self::isRetired($type) && (float) ($row['value'] ?? 0) > 0) {
        $ids[$id] = true;
      }
    }
    $ids = array_map('strval', array_keys($ids));
    sort($ids, SORT_NATURAL);
    return $ids;
  }

  /**
   * Toda la empresa, como «Toda la empresa» del Dashboard de Reportes: las metas de todos los funcionarios sumadas por
   * actividad y la ejecución general de cada actividad (ejecucion/mensual sin funcionario).
   * @return array{year:int,month:int,activities:array<int,array<string,mixed>>}
   */
  public function buildTeam(int $year, int $month): array
  {
    $groups = self::groupBudget($this->budgetRows($year));
    $requests = [];
    $keys = [];
    foreach ($groups as $key => $group) {
      $requests[] = ['route' => 'ejecucion/mensual', 'year' => $year, 'tipo' => self::executionType($group), 'tipo_valor' => $group['value_type']];
      $keys[] = $key;
    }
    $responses = $requests ? ($this->fetch)($requests) : [];
    $activities = [];
    foreach ($keys as $index => $key) {
      $group = $groups[$key];
      $response = $responses[$index] ?? null;
      $activity = self::activity($group, [['request' => $requests[$index], 'response' => $response]], $month);
      if (self::byMedium($group)) {
        $activity['by_medium'] = self::mediumBreakdown($response, $month);
      }
      $activities[] = $activity;
    }
    return ['year' => $year, 'month' => $month, 'activities' => $activities];
  }

  /**
   * @param list<int> $cargoIds cargos de la persona (deciden qué indicadores de cumplimiento ve y los temas de sus tareas)
   * @return array{year:int,month:int,activities:array<int,array<string,mixed>>,indicators:list<array<string,mixed>>}
   */
  public function build(string $employeeId, int $year, int $month, array $cargoIds = [], ?\DateTimeImmutable $now = null): array
  {
    // Sin id, Reportes devolvería los presupuestos de todos los funcionarios.
    if (trim($employeeId) === '') {
      return ['year' => $year, 'month' => $month, 'activities' => [], 'indicators' => []];
    }
    $groups = self::groupBudget($this->budgetRows($year, $employeeId));

    $requests = [];
    $owners = [];
    foreach ($groups as $key => $group) {
      foreach (self::executionRequests($group, $employeeId, $year, $month) as $request) {
        $requests[] = $request;
        $owners[] = $key;
      }
    }
    // Los indicadores de cumplimiento van en la misma tanda de lecturas.
    $indicators = self::indicatorKeys($employeeId, $cargoIds);
    $historyRequests = self::historyRequests($indicators, $employeeId, $year, $month, $cargoIds, $now);
    $historyIndex = [];
    foreach ($historyRequests as $tipo => $request) {
      $historyIndex[$tipo] = count($requests);
      $requests[] = $request;
      $owners[] = null;
    }
    $responses = $requests ? ($this->fetch)($requests) : [];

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
      $activities[] = $activity;
    }
    $history = [];
    foreach ($historyIndex as $tipo => $index) {
      $history[$tipo] = $responses[$index] ?? null;
    }
    return ['year' => $year, 'month' => $month, 'activities' => $activities, 'indicators' => self::indicators($indicators, $history)];
  }

  /** Indicadores que ve la persona según sus cargos y las exclusiones de Reportes. @param list<int> $cargoIds @return list<string> */
  private static function indicatorKeys(string $employeeId, array $cargoIds): array
  {
    // Reportes decide por el cargo principal del funcionario (el primero de id_cargo).
    $cargo = (int) ($cargoIds[0] ?? 0);
    $excluded = self::EXCLUDED_INDICATORS[trim($employeeId)] ?? [];
    $keys = [];
    foreach (self::INDICATORS as $key => $indicator) {
      if (!in_array($cargo, $indicator['hidden_cargos'], true) && !in_array($indicator['reportes'], $excluded, true)) {
        $keys[] = $key;
      }
    }
    return $keys;
  }

  /**
   * Una lectura de `historial` por tipo, a la fecha de cierre del mes (hoy si el mes no ha terminado).
   * @param list<string> $keys @param list<int> $cargoIds @return array<string,array<string,scalar>>
   */
  private static function historyRequests(array $keys, string $employeeId, int $year, int $month, array $cargoIds, ?\DateTimeImmutable $now): array
  {
    $zone = new \DateTimeZone('America/Bogota');
    $now ??= new \DateTimeImmutable('now', $zone);
    $end = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), $zone))->modify('last day of this month');
    $date = ($end > $now ? $now : $end)->format('Y-m-d');
    $requests = [];
    foreach ($keys as $key) {
      $tipo = self::INDICATORS[$key]['tipo'];
      $request = ['route' => 'historial', 'tipo' => $tipo, 'fecha_ref' => $date, 'fallback_forward' => 1, 'id_empleado' => $employeeId];
      // Temas de las tareas por cargo, como getTemasAyudaTicketsByCargo (dashboardUtils.js).
      if ($tipo === 'tickets') {
        $temas = in_array(6, $cargoIds, true) ? ['Arriendo', 'Venta'] : (in_array(1, $cargoIds, true) ? ['Captacion'] : []);
        if (count($temas) === 1) {
          $request['tema'] = $temas[0];
        } elseif ($temas !== []) {
          $request['temas'] = implode(',', $temas);
        }
      }
      $requests[$tipo] = $request;
    }
    return $requests;
  }

  /**
   * @param list<string> $keys @param array<string,?array> $history
   * @return list<array{key:string,name:string,done_label:string,total:int,done:int,pct:?float,available:bool}>
   */
  private static function indicators(array $keys, array $history): array
  {
    $out = [];
    foreach ($keys as $key) {
      $indicator = self::INDICATORS[$key];
      $response = $history[$indicator['tipo']] ?? null;
      $available = is_array($response) && !empty($response['success']);
      $row = $available && is_array($response['data'][0] ?? null) ? $response['data'][0] : [];
      [$total, $done] = match ($key) {
        'tareas' => [(int) ($row['total'] ?? 0), (int) ($row['cumple'] ?? 0)],
        'inmuebles' => [(int) ($row['total'] ?? 0), (int) ($row['al_dia'] ?? 0)],
        'avisos_nuevos' => [(int) ($row['total_deseados'] ?? 0), (int) ($row['total_colocados'] ?? 0)],
        default => [(int) ($row['retoques']['total'] ?? 0), (int) ($row['retoques']['ok'] ?? 0)],
      };
      $out[] = [
        'key' => $key,
        'name' => $indicator['name'],
        'done_label' => $indicator['done_label'],
        'total' => $total,
        'done' => $done,
        'pct' => $total > 0 ? round($done * 100 / $total, 1) : null,
        'available' => $available,
      ];
    }
    return $out;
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
      if ($type === '' || self::isRetired($type) || $month < 1 || $month > 12 || $value <= 0) {
        continue;
      }
      $valueType = strtolower(trim((string) ($row['tipo_valor'] ?? ''))) === 'valor' ? 'valor' : 'cantidad';
      $key = $type . '|' . $valueType;
      $groups[$key] ??= ['type' => $type, 'value_type' => $valueType, 'targets' => array_fill(1, 12, 0.0)];
      $groups[$key]['targets'][$month] += $value;
    }
    return $groups;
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
    $base = ['year' => $year, 'tipo' => self::executionType($group), 'tipo_valor' => $group['value_type'], 'id_empleado' => $employeeId];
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
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS, CURLOPT_CONNECTTIMEOUT => 5]);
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
}
