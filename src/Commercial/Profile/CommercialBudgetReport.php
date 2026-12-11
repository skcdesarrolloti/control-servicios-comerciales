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

  /** @return array{year:int,month:int,activities:array<int,array<string,mixed>>} */
  public function build(string $employeeId, int $year, int $month): array
  {
    // Sin id, Reportes devolvería los presupuestos de todos los funcionarios.
    if (trim($employeeId) === '') {
      return ['year' => $year, 'month' => $month, 'activities' => []];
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
    $responses = $requests ? ($this->fetch)($requests) : [];

    $execution = [];
    $detail = [];
    foreach ($owners as $index => $key) {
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
    return ['year' => $year, 'month' => $month, 'activities' => $activities];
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
