<?php

declare(strict_types=1);

namespace SCM\Commercial\Strategy;

use SCM\Commercial\Profile\BudgetReportCache;
use SCM\Commercial\Profile\CommercialBudgetReport;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Metas del Plan estratégico vinculadas a una actividad del presupuesto de Reportes (Precaptaciones, Captaciones,
 * Número de negocios…). El vínculo va en la configuración del panel (no en jet_cct_metas, que comparte el plugin
 * «Gestor Estratégico»); con él, el valor de la meta es el presupuesto de toda la empresa en el periodo del objetivo
 * (el año, el semestre, el trimestre o el mes) y el valor actual, lo ejecutado en esos meses. Las cifras salen de la
 * API de Reportes con CommercialBudgetReport, las mismas de Reportes › Informes › Presupuesto y resultado (y con su
 * misma caché), y se escriben en la meta para que el plugin también las vea. Su estado también lo calcula el sistema
 * (stateFor): Realizado al llegar al 100 %, En Proceso con algo ejecutado y Sin realizar sin nada. Las metas sin
 * vincular (manuales o que no mide Reportes) y las tareas siguen con el estado que les pongan.
 */
final class StrategicPlanBudget
{
  /** Clave en Settings: _ID de la meta => {actividad, tipo_valor}. */
  public const SETTING = 'plan_estrategico_presupuesto';
  private const VALUE_TYPES = ['cantidad', 'valor'];
  private const ZONE = 'America/Bogota';

  /** @var \Closure():CommercialBudgetReport */
  private \Closure $report;
  private ?CommercialBudgetReport $instance = null;

  /** @param (\Closure():CommercialBudgetReport)|null $report */
  public function __construct(private Settings $settings, private StrategicPlanRepository $plan, private Database $db, ?\Closure $report = null, private ?BudgetReportCache $cache = null)
  {
    $this->report = $report ?? static fn(): CommercialBudgetReport => CommercialBudgetReport::remote();
    $this->cache ??= BudgetReportCache::default();
  }

  // ── Vínculos ─────────────────────────────────────────────────────────────

  /** @return array<int,array{actividad:string,tipo_valor:string}> */
  public function links(): array
  {
    $stored = $this->settings->get(self::SETTING, []);
    $out = [];
    foreach (is_array($stored) ? $stored : [] as $goal => $link) {
      $activity = is_array($link) ? trim((string) ($link['actividad'] ?? '')) : '';
      $type = is_array($link) ? (string) ($link['tipo_valor'] ?? '') : '';
      if ((int) $goal > 0 && $activity !== '' && in_array($type, self::VALUE_TYPES, true)) {
        $out[(int) $goal] = ['actividad' => $activity, 'tipo_valor' => $type];
      }
    }
    return $out;
  }

  /** @return array{actividad:string,tipo_valor:string}|null */
  public function link(int $goal): ?array
  {
    return $this->links()[$goal] ?? null;
  }

  /**
   * Vincula la meta con una actividad («Precaptaciones|cantidad»); vacío la desvincula. Devuelve si cambió.
   */
  public function setLink(int $goal, string $value, int $by = 0): bool
  {
    $links = $this->links();
    $before = $links[$goal] ?? null;
    $value = trim($value);
    if ($value === '') {
      unset($links[$goal]);
    } else {
      [$activity, $type] = array_pad(explode('|', $value, 2), 2, 'cantidad');
      $activity = trim($activity);
      if ($activity === '' || mb_strlen($activity) > 200 || !in_array($type, self::VALUE_TYPES, true)) {
        throw new \InvalidArgumentException('Elige una actividad del presupuesto válida.');
      }
      $links[$goal] = ['actividad' => $activity, 'tipo_valor' => $type];
    }
    if (($links[$goal] ?? null) === $before) {
      return false;
    }
    $this->store($links, $by);
    return true;
  }

  /** Al copiar un objetivo a otro año, sus metas nuevas quedan con la misma actividad. @param array<int,int> $pairs meta original => meta nueva */
  public function copyLinks(array $pairs, int $by = 0): int
  {
    $links = $this->links();
    $copied = 0;
    foreach ($pairs as $from => $to) {
      if (isset($links[(int) $from])) {
        $links[(int) $to] = $links[(int) $from];
        $copied++;
      }
    }
    if ($copied > 0) $this->store($links, $by);
    return $copied;
  }

  /** @param array<int,array{actividad:string,tipo_valor:string}> $links */
  private function store(array $links, int $by): void
  {
    ksort($links);
    $this->settings->set(self::SETTING, array_map(static fn(array $link): array => $link, $links), $by);
  }

  // ── Cifras de Reportes ───────────────────────────────────────────────────

  /**
   * Actividades con presupuesto de la empresa en el año, para elegir en la meta.
   * @return list<array{valor:string,actividad:string,tipo_valor:string,nombre:string,meta_anual:float}>
   */
  public function activities(int $year, bool $refresh = false): array
  {
    $out = [];
    $names = [];
    $activities = $this->team($year, $refresh)['activities'];
    foreach ($activities as $activity) {
      $names[(string) $activity['name']][] = true;
    }
    foreach ($activities as $activity) {
      $name = (string) $activity['name'];
      $type = !empty($activity['is_money']) ? 'valor' : 'cantidad';
      $out[] = [
        'valor' => $name . '|' . $type,
        'actividad' => $name,
        'tipo_valor' => $type,
        // Si la actividad tiene meta en cantidad y en valor, se distinguen.
        'nombre' => $name . ($type === 'valor' ? ' (en valor $)' : (count($names[$name]) > 1 ? ' (en cantidad)' : '')),
        'meta_anual' => (float) ($activity['year']['target'] ?? 0),
      ];
    }
    usort($out, static fn(array $a, array $b): int => strcasecmp($a['nombre'], $b['nombre']));
    return $out;
  }

  /**
   * Toda la empresa en el año, como Presupuesto y resultado (misma clave de caché: empresa|año|mes de corte).
   * @return array{activities:list<array<string,mixed>>,cutoff:int,cached_at?:int}
   */
  private function team(int $year, bool $refresh): array
  {
    $cutoff = self::cutoff($year);
    // Un año futuro no tiene ejecución, pero sí presupuesto: se piden sus 12 meses.
    $month = $cutoff > 0 ? $cutoff : 12;
    $data = $this->cache->remember('empresa|' . $year . '|' . $month, $refresh, fn(): array => $this->report()->buildTeam($year, $month));
    return ['activities' => array_values(array_filter((array) ($data['activities'] ?? []), 'is_array')), 'cutoff' => $cutoff] + (isset($data['cached_at']) ? ['cached_at' => (int) $data['cached_at']] : []);
  }

  private function report(): CommercialBudgetReport
  {
    return $this->instance ??= ($this->report)();
  }

  /** Último mes con ejecución del año: 12 si ya pasó, el mes en curso si es este año y 0 si es futuro. */
  public static function cutoff(int $year, ?int $now = null): int
  {
    $today = (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new \DateTimeZone(self::ZONE));
    $current = (int) $today->format('Y');
    return $year < $current ? 12 : ($year === $current ? (int) $today->format('n') : 0);
  }

  /** Meses que cubre el periodo del objetivo (Anual: los 12; S2: julio a diciembre; T1: enero a marzo; Marzo: 3). @return list<int> */
  public static function periodMonths(string $type, string $part): array
  {
    if ($type === 'Semestral' && in_array($part, ['S1', 'S2'], true)) {
      $start = $part === 'S1' ? 1 : 7;
      return range($start, $start + 5);
    }
    if ($type === 'Trimestral' && preg_match('/^T([1-4])$/', $part, $match) === 1) {
      $start = ((int) $match[1] - 1) * 3 + 1;
      return range($start, $start + 2);
    }
    if ($type === 'Mensual') {
      $index = array_search($part, StrategicPlanRepository::PERIOD_PARTS['Mensual'], true);
      if ($index !== false) return [(int) $index + 1];
    }
    return range(1, 12);
  }

  /**
   * Meta y ejecutado de una actividad en los meses del periodo, sin contar los meses sin ejecución (después del corte).
   * La oferta (inventario) no se suma: se toma la meta del último mes con meta y lo ejecutado en el último mes con corte.
   * @param array<string,mixed> $activity actividad de buildTeam/build @param list<int> $months
   * @return array{target:float,done:float,pct:?float}
   */
  public static function figures(array $activity, array $months, int $cutoff): array
  {
    $targets = (array) ($activity['targets'] ?? []);
    $byMonth = (array) ($activity['months'] ?? []);
    $doneOf = static fn(int $m): float => $m <= $cutoff && is_array($byMonth[$m] ?? null) ? (float) ($byMonth[$m]['done'] ?? 0) : 0.0;
    $target = 0.0;
    $done = 0.0;
    if (!empty($activity['stock'])) {
      foreach ($months as $m) {
        if ((float) ($targets[$m] ?? 0) > 0) $target = (float) $targets[$m];
        if ($m <= $cutoff) $done = $doneOf($m);
      }
    } else {
      foreach ($months as $m) {
        $target += (float) ($targets[$m] ?? 0);
        $done += $doneOf($m);
      }
    }
    return ['target' => $target, 'done' => $done, 'pct' => $target > 0 ? round($done * 100 / $target, 1) : null];
  }

  /**
   * Estado de una meta vinculada según sus cifras: Realizado al llegar a la meta (100 %), En Proceso con algo ejecutado y
   * Sin realizar sin nada. Sigue a las cifras: si Reportes corrige lo ejecutado por debajo de la meta, vuelve a En Proceso.
   * @param array{target:float,done:float,pct:?float} $figures
   */
  public static function stateFor(array $figures): string
  {
    if ($figures['target'] > 0 && $figures['done'] >= $figures['target']) return 'Realizado';
    return $figures['done'] > 0 ? 'En Proceso' : 'Sin realizar';
  }

  /** @param list<array<string,mixed>> $activities @param array{actividad:string,tipo_valor:string} $link @return array<string,mixed>|null */
  private static function pick(array $activities, array $link): ?array
  {
    foreach ($activities as $activity) {
      if (self::fold((string) ($activity['name'] ?? '')) === self::fold($link['actividad']) && (!empty($activity['is_money']) ? 'valor' : 'cantidad') === $link['tipo_valor']) {
        return $activity;
      }
    }
    return null;
  }

  /** Año y meses del periodo del objetivo de la meta. @return array{year:int,months:list<int>,period:string}|null */
  private function goalPeriod(int $goal): ?array
  {
    $row = $this->plan->find('metas', $goal);
    $objective = $row !== null ? $this->plan->find('objetivos', (int) ($row['id_objetivo'] ?? 0)) : null;
    if ($objective === null) return null;
    $value = trim((string) ($objective['periodo_valor'] ?? ''));
    $type = trim((string) ($objective['periodo_tipo'] ?? ''));
    $year = StrategicPlanRepository::yearOfPeriod($value, (string) ($objective['cct_created'] ?? ''));
    if ($year <= 0) return null;
    $part = StrategicPlanRepository::periodPart($type, $value);
    return ['year' => $year, 'months' => self::periodMonths($type, $part), 'period' => trim(($part !== '' ? $part . ' ' : '') . $year)];
  }

  /**
   * Trae de Reportes las cifras de las metas vinculadas del año y las escribe (valor_meta y valor_actual) en las que
   * cambiaron. Si una actividad ya no tiene presupuesto ese año, la meta queda como estaba y se informa.
   * @param list<int> $only solo estas metas (al guardar una)
   * @return array{vinculadas:int,actualizadas:int,sin_presupuesto:list<string>,consultado:int}
   */
  public function sync(int $year, string $author, bool $refresh = false, array $only = [], ?int $now = null): array
  {
    $result = ['vinculadas' => 0, 'actualizadas' => 0, 'sin_presupuesto' => [], 'consultado' => 0];
    $goals = [];
    foreach ($this->links() as $goal => $link) {
      if ($only !== [] && !in_array($goal, $only, true)) continue;
      $period = $this->goalPeriod($goal);
      if ($period !== null && $period['year'] === $year) $goals[$goal] = [$link, $period];
    }
    if ($goals === []) return $result;
    $team = $this->team($year, $refresh);
    $result['consultado'] = (int) ($team['cached_at'] ?? time());
    foreach ($goals as $goal => [$link, $period]) {
      $result['vinculadas']++;
      $activity = self::pick($team['activities'], $link);
      if ($activity === null) {
        $result['sin_presupuesto'][] = $link['actividad'];
        continue;
      }
      $figures = self::figures($activity, $period['months'], self::cutoff($year, $now));
      if ($this->plan->setGoalValues($goal, self::number($figures['target']), self::number($figures['done']), $author, $now, self::stateFor($figures))) {
        $result['actualizadas']++;
      }
    }
    $result['sin_presupuesto'] = array_values(array_unique($result['sin_presupuesto']));
    return $result;
  }

  /**
   * Vínculo de cada meta para pintarla: actividad, periodo y si es dinero. @param list<int> $goals
   * @return array<int,array{actividad:string,tipo_valor:string,periodo:string}>
   */
  public function describe(array $goals): array
  {
    $links = $this->links();
    $out = [];
    foreach ($goals as $goal) {
      if (!isset($links[$goal])) continue;
      $period = $this->goalPeriod($goal);
      $out[$goal] = $links[$goal] + ['periodo' => $period['period'] ?? ''];
    }
    return $out;
  }

  /**
   * Presupuesto personal de los responsables de una tarea en las actividades de sus metas vinculadas, en el periodo de
   * cada meta (como Presupuesto y resultado de un funcionario). $names limita a quiénes (vacío = todos los responsables).
   * @param list<string>|null $names
   * @return list<array{meta:string,actividad:string,tipo_valor:string,periodo:string,personas:list<array{nombre:string,target:float,done:float,pct:?float,sin_presupuesto:bool}>}>
   */
  public function people(int $taskId, ?array $names, bool $refresh = false): array
  {
    $task = $this->plan->find('tareas', $taskId);
    if ($task === null) throw new \InvalidArgumentException('La tarea ya no existe. Recarga la lista.');
    $responsables = StrategicPlanRepository::split((string) ($task['responsable'] ?? ''));
    if ($names !== null) {
      $folded = array_map([self::class, 'fold'], $names);
      $responsables = array_values(array_filter($responsables, static fn(string $name): bool => in_array(self::fold($name), $folded, true)));
    }
    $ids = $this->employeeIds($responsables);
    $links = $this->links();
    $out = [];
    $built = [];
    foreach (array_map('intval', array_filter(array_map('trim', explode(',', (string) ($task['id_meta'] ?? ''))), 'ctype_digit')) as $goal) {
      if (!isset($links[$goal])) continue;
      $period = $this->goalPeriod($goal);
      if ($period === null) continue;
      $year = $period['year'];
      $cutoff = self::cutoff($year);
      $month = $cutoff > 0 ? $cutoff : 12;
      $people = [];
      foreach ($responsables as $name) {
        $id = $ids[self::fold($name)] ?? '';
        $activity = null;
        if ($id !== '') {
          $built[$id . '|' . $year] ??= $this->cache->remember('funcionario|' . $id . '|' . $year . '|' . $month, $refresh, fn(): array => $this->report()->build($id, $year, $month));
          $activity = self::pick(array_values(array_filter((array) ($built[$id . '|' . $year]['activities'] ?? []), 'is_array')), $links[$goal]);
        }
        $figures = $activity !== null ? self::figures($activity, $period['months'], $cutoff) : ['target' => 0.0, 'done' => 0.0, 'pct' => null];
        $people[] = ['nombre' => $name] + $figures + ['sin_presupuesto' => $activity === null || $figures['target'] <= 0];
      }
      $out[] = [
        'meta' => trim((string) ($this->plan->find('metas', $goal)['nombre_meta'] ?? '')),
        'actividad' => $links[$goal]['actividad'],
        'tipo_valor' => $links[$goal]['tipo_valor'],
        'periodo' => $period['period'],
        'personas' => $people,
      ];
    }
    return $out;
  }

  /** id_empleado de cada nombre (el plan guarda los responsables por nombre). @param list<string> $names @return array<string,string> nombre plegado => id */
  private function employeeIds(array $names): array
  {
    if ($names === []) return [];
    $table = $this->db->table('jet_cct_funcionarios');
    $wanted = array_flip(array_map([self::class, 'fold'], $names));
    $out = [];
    foreach ($this->db->getResults("SELECT `nombre`, `id_empleado` FROM `{$table}`") as $row) {
      $key = self::fold((string) ($row['nombre'] ?? ''));
      $id = trim((string) ($row['id_empleado'] ?? ''));
      if (isset($wanted[$key]) && $id !== '' && ctype_digit($id) && !isset($out[$key])) $out[$key] = $id;
    }
    return $out;
  }

  /** Cifra como la guarda la meta: sin decimales de sobra. */
  private static function number(float $value): string
  {
    $text = number_format(round($value, 2), 2, '.', '');
    return rtrim(rtrim($text, '0'), '.');
  }

  private static function fold(string $value): string
  {
    $value = mb_strtolower(trim($value), 'UTF-8');
    return strtr($value, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
  }
}
