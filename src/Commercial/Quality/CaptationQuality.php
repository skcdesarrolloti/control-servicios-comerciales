<?php

declare(strict_types=1);

namespace SCM\Commercial\Quality;

use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\PriceReview\CommercialPriceReview;
use SCM\Commercial\PropertyData\PropertyTypeData;
use SCM\Commercial\Tools\MarketStatsService;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Calidad con la que entra cada captación nueva (SKC 3.1.6): cinco criterios que se comprueban con lo que había al publicarla por
 * primera vez, no con la ficha de hoy. Captación responde por tres y Mercadeo por dos; en un inmueble de arriendo y venta, cada
 * operación por aparte. No frena publicar ni cambia comisiones.
 *
 * wp_scm_captation_entries guarda esa foto una sola vez y wp_scm_captation_quality cada evaluación: las dos solo agregan filas y vale
 * la última. Los criterios (resources/captaciones/calidad.json) y las columnas tienen copia en Reportes (backend/CaptacionCalidad.php),
 * que es el único que cuenta el indicador del mes.
 */
final class CaptationQuality
{
  public const SUBVIEW = 'calidad_captacion';
  /** área => su permiso */
  public const ACTIONS = ['captacion' => 'calidad_captacion', 'mercadeo' => 'calidad_mercadeo'];
  public const AREAS = ['captacion' => 'Captación', 'mercadeo' => 'Mercadeo'];
  public const GROUPS = ['captacion' => 'Falta Captación', 'mercadeo' => 'Falta Mercadeo', 'aprobadas' => 'Aprobadas', 'no_aprobadas' => 'No aprobadas', 'todas' => 'Todas'];
  public const RESULTS = ['si' => 'Cumple', 'no' => 'No cumple', 'pendiente' => 'Pendiente'];
  public const LINES = ['arriendo' => 'Arriendo', 'venta' => 'Venta'];
  public const PRICE_STATES = ['dentro' => 'dentro del rango', 'fuera' => 'fuera del rango', 'autorizado' => 'fuera del rango, autorizado con su soporte', 'sin_base' => 'sin con qué compararlo'];
  public const PROOF = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
  public const MIN_NOTE = 10;
  public const MAX_NOTE = 500;
  private const MAX_ROWS = 100;
  /** Lo que se guarda de la ficha al entrar. */
  private const KEPT = ['tipo_inmueble', 'tipo_negocio', 'destinacion', 'barrio', 'ciudad', 'estrato', 'precio_arriendo', 'precio_venta', 'precio_admin', 'area_construida', 'area_privada', 'area_terreno', 'habitaciones', 'banos', 'amoblado', 'pertenece_copropiedad', 'id_contrato_mandato'];

  /** @var array<string,mixed>|null */
  private static ?array $rules = null;
  private bool $ready = false;

  public function __construct(private Database $db) {}

  public static function enabled(Settings $settings, string $employee): bool
  {
    return ModuleActivation::includes($employee, ModuleActivation::scope($settings, ModuleActivation::CAPTATION_QUALITY));
  }

  /** @return array{version:int,desde:string,minimo:int,criterios:array<string,array{nombre:string,puntos:int,area:string,comprobar:string}>} */
  public static function rules(): array
  {
    return self::$rules ??= json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/resources/captaciones/calidad.json'), true, 16, JSON_THROW_ON_ERROR);
  }

  /** @return list<string> Las operaciones que se ofrecen. */
  public static function lines(string $offer): array
  {
    $offer = mb_strtolower($offer, 'UTF-8');
    return array_values(array_filter(array_keys(self::LINES), static fn(string $line): bool => str_contains($offer, $line)));
  }

  // ------------------------------------------------------------ La foto de entrada

  /**
   * Al publicar un inmueble por primera vez. Si algo falla, el inmueble queda publicado igual. Se guarda siempre, aunque el módulo
   * esté en prueba: lo que no se guarde ese día no se puede reconstruir después.
   * @param array<string,mixed> $property Fila de jet_cct_inmuebles al publicar, con el piso de la ficha web
   * @param array<string,mixed> $price Lo que devolvió CommercialPriceReview::guardPublish
   * @param array{tipo_captacion:string,ticket:int,video:bool,editor:string} $extra
   */
  public function recordEntry(array $property, array $price, array $extra, int $now): bool
  {
    try {
      $this->install();
      $code = trim((string) $property['codigo']);
      $lines = self::lines((string) ($property['tipo_negocio'] ?? ''));
      if ($code === '' || $lines === []) return false;
      if ($this->db->getVar('SELECT 1 FROM `' . $this->entries() . '` WHERE `clave` = ?', [$code . ':' . $now])) return false;
      $data = new PropertyTypeData($this->db);
      $status = PropertyTypeData::status($property + ['piso' => ''], $data->landRows([$code])[$code] ?? [], $data->values([$code])[$code] ?? []);
      $photos = count(array_filter(preg_split('/\D+/', (string) (is_scalar($property['galeria'] ?? null) ? $property['galeria'] : '')) ?: []));
      return $this->db->insert($this->entries(), ['codigo' => $code, 'operaciones' => implode(',', $lines), 'tipo_captacion' => mb_substr($extra['tipo_captacion'], 0, 30), 'id_consultor' => trim((string) ($property['id_funcionario'] ?? '')),
        'id_editor' => $extra['editor'], 'id_ticket' => $extra['ticket'], 'version' => (int) self::rules()['version'], 'fecha' => $now, 'clave' => $code . ':' . $now,
        'ficha' => json_encode(array_map(static fn(mixed $value): string => is_scalar($value) ? trim((string) $value) : '', array_intersect_key($property, array_flip(self::KEPT))), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'hallado' => json_encode(['falta' => array_values($status['falta']), 'precio' => self::price($price), 'fotos' => $photos, 'video' => $extra['video'], 'descripcion' => mb_strlen(trim(strip_tags((string) ($property['descripcion'] ?? ''))), 'UTF-8')], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    } catch (\Throwable $error) {
      error_log('[captacion:calidad] ' . $error->getMessage());
      return false;
    }
  }

  /** @param array<string,mixed> $check @return array<string,array{estado:string,variacion:?float,m2:float,parecidos:int,ruta:bool}> por operación */
  private static function price(array $check): array
  {
    $out = [];
    foreach ($check['modes'] ?? [] as $mode) {
      $out[mb_strtolower((string) $mode['modo'], 'UTF-8')] = ['estado' => empty($mode['enough']) ? 'sin_base' : (empty($mode['atypical']) ? 'dentro' : 'autorizado'),
        'variacion' => empty($mode['enough']) ? null : (float) $mode['variation'], 'm2' => round((float) $mode['m2'], 2), 'parecidos' => (int) ($mode['stats']['n'] ?? 0), 'ruta' => CommercialPriceReview::byRoute($mode)];
    }
    return $out;
  }

  // ------------------------------------------------------------ Resultado

  /**
   * Cómo va una operación. Un pendiente no deja aprobar aunque los demás sumen el mínimo.
   * @param array<string,string> $results criterio => si | no | pendiente
   * @return array{puntos:int,pendientes:list<string>,aprobada:bool,completa:bool}
   */
  public static function score(array $results): array
  {
    $points = 0;
    $pending = [];
    foreach (self::rules()['criterios'] as $key => $rule) {
      $result = $results[$key] ?? 'pendiente';
      if ($result === 'si') $points += (int) $rule['puntos'];
      elseif ($result !== 'no') $pending[] = $key;
    }
    return ['puntos' => $points, 'pendientes' => $pending, 'completa' => $pending === [], 'aprobada' => $pending === [] && $points >= (int) self::rules()['minimo']];
  }

  /** @param list<int> $entries @return array<int,array<string,array<string,array<string,mixed>>>> entrada => operación => criterio => su última fila */
  private function evaluations(array $entries): array
  {
    $out = [];
    foreach (array_chunk($entries, 500) as $chunk) {
      foreach ($this->db->getResults('SELECT * FROM `' . $this->quality() . '` WHERE `entrada_id` IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY `id`', $chunk) as $row) $out[(int) $row['entrada_id']][(string) $row['operacion']][(string) $row['criterio']] = $row;
    }
    return $out;
  }

  /**
   * Las captaciones nuevas, una fila por operación. Sin alcance de equipo, solo las de esa persona.
   * @param array<string,mixed> $filters grupo_dato, campo_dato (mes AAAA-MM), busqueda, id_funcionario
   * @return array{rows:list<array<string,mixed>>,total:int,counts:array<string,int>,grupo:string,meses:list<string>}
   */
  public function listing(array $filters, string $employee, bool $team): array
  {
    $text = static fn(string $key): string => mb_substr(trim(strip_tags(is_scalar($filters[$key] ?? null) ? (string) $filters[$key] : '')), 0, 80);
    $group = isset(self::GROUPS[$text('grupo_dato')]) ? $text('grupo_dato') : 'captacion';
    $counts = array_fill_keys(array_keys(self::GROUPS), 0);
    $person = $team ? $text('id_funcionario') : trim($employee);
    if (!$team && $person === '') return ['rows' => [], 'total' => 0, 'counts' => $counts, 'grupo' => $group, 'meses' => []];
    $this->install();
    $needle = mb_strtolower(ltrim($text('busqueda'), '#'), 'UTF-8');
    $entries = $this->db->getResults('SELECT * FROM `' . $this->entries() . '` WHERE `tipo_captacion` = ? ORDER BY `fecha` DESC, `id` DESC', ['Nueva']);
    $evaluations = $this->evaluations(array_map(static fn(array $row): int => (int) $row['id'], $entries));
    $rows = $months = [];
    foreach ($entries as $entry) {
      if ($person !== '' && (string) $entry['id_consultor'] !== $person) continue;
      $month = date('Y-m', (int) $entry['fecha']);
      $months[$month] = true;
      $sheet = (array) json_decode((string) $entry['ficha'], true);
      if (preg_match('/^\d{4}-\d{2}$/', $text('campo_dato')) === 1 && $month !== $text('campo_dato')) continue;
      if ($needle !== '' && (string) $entry['codigo'] !== $needle && !str_contains(mb_strtolower(($sheet['barrio'] ?? '') . ' ' . ($sheet['tipo_inmueble'] ?? ''), 'UTF-8'), $needle)) continue;
      foreach (explode(',', (string) $entry['operaciones']) as $line) {
        $saved = $evaluations[(int) $entry['id']][$line] ?? [];
        $results = array_map(static fn(array $row): string => (string) $row['resultado'], $saved);
        $score = self::score($results);
        $areas = array_unique(array_map(static fn(string $key): string => self::rules()['criterios'][$key]['area'], $score['pendientes']));
        $in = ['captacion' => in_array('captacion', $areas, true), 'mercadeo' => in_array('mercadeo', $areas, true), 'aprobadas' => $score['aprobada'], 'no_aprobadas' => $score['completa'] && !$score['aprobada'], 'todas' => true];
        foreach ($in as $key => $inside) if ($inside) $counts[$key]++;
        if ($in[$group]) $rows[] = ['id' => (int) $entry['id'], 'codigo' => (string) $entry['codigo'], 'operacion' => $line, 'fecha' => (int) $entry['fecha'], 'tipo' => (string) ($sheet['tipo_inmueble'] ?? ''), 'barrio' => (string) ($sheet['barrio'] ?? ''),
          'id_consultor' => (string) $entry['id_consultor'], 'resultados' => $results] + $score;
      }
    }
    return ['rows' => array_slice($rows, 0, self::MAX_ROWS), 'total' => count($rows), 'counts' => $counts, 'grupo' => $group, 'meses' => array_keys($months)];
  }

  /** Cuántas esperan a esa persona según su área, para el menú. @param list<string> $areas */
  public function pendingCount(string $employee, bool $team, array $areas): ?int
  {
    try {
      $counts = $this->listing([], $employee, $team)['counts'];
      return count($areas) === 1 ? $counts[$areas[0]] : max($counts['captacion'], $counts['mercadeo']);
    } catch (\Throwable $error) {
      error_log('[captacion:calidad] ' . $error->getMessage());
      return null;
    }
  }

  /** Lo que necesita la ventana. @return array<string,mixed> */
  public function detail(int $id, string $line, string $employee, bool $team): array
  {
    $entry = $this->entry($id, $line, $employee, $team);
    $saved = $this->evaluations([$id])[$id][$line] ?? [];
    return ['entrada' => $entry, 'operacion' => $line, 'ficha' => (array) json_decode((string) $entry['ficha'], true), 'hallado' => (array) json_decode((string) $entry['hallado'], true), 'evaluacion' => $saved, 'version' => $this->version($id, $line)]
      + self::score(array_map(static fn(array $row): string => (string) $row['resultado'], $saved));
  }

  /**
   * Guarda lo que cambió. Cada quien evalúa solo lo de su área.
   * @param array<string,mixed> $input resultado_{criterio}, evidencia_{criterio}
   * @param list<string> $areas Las que puede evaluar
   * @param callable(string):string $store Guarda el archivo de un criterio, si lo subieron; devuelve su dirección o ''
   * @return array{message:string}
   */
  public function save(int $id, string $line, array $input, array $areas, string $employee, string $name, bool $team, callable $store, int $now): array
  {
    if (trim($employee) === '') throw new CommercialSignAccessDenied('No se pudo identificar al funcionario.');
    $entry = $this->entry($id, $line, $employee, $team);
    if ((string) ($input['version'] ?? '') !== $this->version($id, $line)) throw new \InvalidArgumentException('Alguien la evaluó mientras la tenías abierta. Ciérrala y ábrela otra vez.');
    $saved = $this->evaluations([$id])[$id][$line] ?? [];
    $price = ((array) json_decode((string) $entry['hallado'], true))['precio'][$line]['estado'] ?? 'sin_base';
    $changes = [];
    foreach (self::rules()['criterios'] as $key => $rule) {
      $result = is_string($input['resultado_' . $key] ?? null) ? $input['resultado_' . $key] : '';
      if ($result === '') continue;
      if (!in_array($rule['area'], $areas, true)) throw new CommercialSignAccessDenied($rule['nombre'] . ' lo evalúa ' . self::AREAS[$rule['area']] . '.');
      if (!isset(self::RESULTS[$result])) throw new \InvalidArgumentException('Elige si cumple: ' . $rule['nombre'] . '.');
      $note = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_scalar($input['evidencia_' . $key] ?? null) ? (string) $input['evidencia_' . $key] : ''))), 0, self::MAX_NOTE, 'UTF-8');
      $before = $saved[$key] ?? null;
      $file = $store($key);
      if ($file === '' && $before !== null && [(string) $before['resultado'], (string) $before['evidencia']] === [$result, $note]) continue;
      if ($result === 'pendiente' && $before === null && $note === '') continue;
      if ($result !== 'pendiente' && mb_strlen($note, 'UTF-8') < self::MIN_NOTE) throw new \InvalidArgumentException('Escribe cómo se comprobó: ' . $rule['nombre'] . '.');
      $proof = $file !== '' ? $file : (string) ($before['soporte'] ?? '');
      if ($key === 'precio' && $result === 'si' && in_array($price, ['sin_base', 'fuera'], true) && $proof === '') throw new \InvalidArgumentException('Este precio entró ' . self::PRICE_STATES[$price] . ': para decir que está sustentado, sube el soporte.');
      $changes[$key] = ['resultado' => $result, 'evidencia' => $note, 'soporte' => mb_substr($proof, 0, 500)];
    }
    if ($changes === []) return ['message' => 'No hubo cambios en el #' . $entry['codigo'] . '.'];
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      foreach ($changes as $key => $change) $this->db->insert($this->quality(), $change + ['entrada_id' => $id, 'codigo' => (string) $entry['codigo'], 'operacion' => $line, 'criterio' => $key, 'version' => (int) self::rules()['version'], 'id_empleado' => trim($employee), 'nombre' => mb_substr($name, 0, 160, 'UTF-8'), 'fecha' => $now]);
      $pdo->commit();
    } catch (\Throwable $error) {
      $pdo->rollBack();
      throw $error;
    }
    $score = $this->detail($id, $line, $employee, $team);
    return ['message' => '#' . $entry['codigo'] . ': ' . ($score['completa'] ? $score['puntos'] . ' puntos, ' . ($score['aprobada'] ? 'aprobada.' : 'no aprobada.') : 'guardado. ' . (count($score['pendientes']) === 1 ? 'Falta 1 criterio.' : 'Faltan ' . count($score['pendientes']) . ' criterios.'))];
  }

  // ------------------------------------------------------------ Utilidades

  /** @return array<string,mixed> */
  private function entry(int $id, string $line, string $employee, bool $team): array
  {
    $this->install();
    $entry = $this->db->getRow('SELECT * FROM `' . $this->entries() . '` WHERE `id` = ?', [$id]);
    if ($entry === null || !in_array($line, explode(',', (string) $entry['operaciones']), true)) throw new \InvalidArgumentException('No se encontró esa captación.');
    if (!$team && (trim($employee) === '' || (string) $entry['id_consultor'] !== trim($employee))) throw new CommercialSignAccessDenied('Solo puedes ver tus captaciones.');
    return $entry;
  }

  private function version(int $id, string $line): string
  {
    return (string) (int) $this->db->getVar('SELECT MAX(`id`) FROM `' . $this->quality() . '` WHERE `entrada_id` = ? AND `operacion` = ?', [$id, $line]);
  }

  /** Un precio o un área de la ficha, para mostrarlos. */
  public static function number(mixed $value): float
  {
    return MarketStatsService::number($value);
  }

  private function entries(): string
  {
    return $this->db->table('scm_captation_entries');
  }

  private function quality(): string
  {
    return $this->db->table('scm_captation_quality');
  }

  /** Crea las tablas. Se llama antes de abrir una transacción: en MySQL un CREATE TABLE confirma lo que esté abierto. */
  public function install(): void
  {
    if ($this->ready) return;
    $pdo = $this->db->pdo();
    $mysql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    if (!$mysql || (int) $this->db->getVar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (?, ?)', [$this->entries(), $this->quality()]) < 2) {
      if ($mysql && $pdo->inTransaction()) throw new \LogicException('Las tablas de calidad se crean antes de abrir la transacción.');
      $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
      $end = $mysql ? ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')';
      $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $this->entries() . "` (`id` {$key}, `codigo` VARCHAR(20) NOT NULL, `operaciones` VARCHAR(20) NOT NULL, `tipo_captacion` VARCHAR(30) NOT NULL DEFAULT '', `id_consultor` VARCHAR(40) NOT NULL DEFAULT '', `id_editor` VARCHAR(40) NOT NULL DEFAULT '',"
        . ' `id_ticket` BIGINT NOT NULL DEFAULT 0, `version` INT NOT NULL DEFAULT 1, `ficha` TEXT NOT NULL, `hallado` TEXT NOT NULL, `clave` VARCHAR(40) NOT NULL UNIQUE, `fecha` BIGINT NOT NULL DEFAULT 0' . ($mysql ? ', KEY scm_captation_entries_code (codigo), KEY scm_captation_entries_date (fecha)' : '') . $end);
      $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $this->quality() . "` (`id` {$key}, `entrada_id` BIGINT NOT NULL, `codigo` VARCHAR(20) NOT NULL, `operacion` VARCHAR(10) NOT NULL, `criterio` VARCHAR(20) NOT NULL, `resultado` VARCHAR(10) NOT NULL, `evidencia` TEXT NOT NULL,"
        . " `soporte` VARCHAR(500) NOT NULL DEFAULT '', `version` INT NOT NULL DEFAULT 1, `id_empleado` VARCHAR(40) NOT NULL DEFAULT '', `nombre` VARCHAR(160) NOT NULL DEFAULT '', `fecha` BIGINT NOT NULL DEFAULT 0" . ($mysql ? ', KEY scm_captation_quality_entry (entrada_id, id)' : '') . $end);
    }
    $this->ready = true;
  }
}
