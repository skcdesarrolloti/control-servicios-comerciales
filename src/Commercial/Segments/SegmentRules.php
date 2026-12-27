<?php

declare(strict_types=1);

namespace SCM\Commercial\Segments;

use SCM\Core\Database;

/**
 * Las reglas de segmento que comparte el equipo: a quién se quiere encontrar, nunca quiénes son (SKC Red 03, punto 2).
 *
 * Tabla wp_scm_segments: cada cambio es una fila nueva con su versión y vale la última; archivar también es una fila. No guarda
 * personas ni resultados: cada consulta se calcula en Reportes en ese momento. Una regla pausada no se consulta, una copia vieja no
 * se guarda ni se consulta, y ninguna programa envíos.
 */
final class SegmentRules
{
  public const ACTION = 'segmentos_gestionar';
  public const STATES = ['borrador' => 'Borrador', 'pausado' => 'Pausado', 'archivado' => 'Archivado'];
  /** Lo que puede llevar una regla: los mismos nombres que pide Reportes, que es quien la valida. */
  public const KEYS = ['segmentos', 'barrios', 'rutas', 'edificio', 'relacion', 'linea', 'tipos', 'destinaciones', 'estratos', 'area_min', 'area_max', 'valor_de', 'valor_min', 'valor_max', 'recencia', 'historial', 'periodo', 'finalidad', 'canal'];
  private const NAMES = ['barrios' => 'Barrio', 'rutas' => 'Ruta', 'edificio' => 'Conjunto', 'relacion' => 'Por', 'linea' => 'Negocio', 'tipos' => 'Tipo', 'destinaciones' => 'Uso', 'estratos' => 'Estrato', 'recencia' => 'Llamada o tarea', 'historial' => 'Historial', 'canal' => 'Tiene'];

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db)
  {
    $this->table = $db->table('scm_segments');
  }

  /** @return array<int,array<string,mixed>> id del segmento => su versión vigente, sin los archivados; el último cambio primero */
  public function all(): array
  {
    $this->ensureTable();
    $out = [];
    foreach ($this->db->getResults("SELECT * FROM `{$this->table}` ORDER BY `id`") as $row) {
      $id = (int) $row['segmento'] ?: (int) $row['id'];
      unset($out[$id]);
      $rule = json_decode((string) $row['regla'], true);
      if ($row['estado'] !== 'archivado') $out[$id] = ['id' => $id, 'version' => (int) $row['version'], 'nombre' => (string) $row['nombre'], 'regla' => is_array($rule) ? $rule : [], 'descripcion' => (string) $row['descripcion'], 'catalogo' => (int) $row['catalogo'], 'estado' => (string) $row['estado'], 'motivo' => (string) $row['motivo'], 'propietario' => (string) $row['propietario'], 'cambio' => (string) $row['id_empleado'], 'fecha' => (int) $row['fecha']];
    }
    return array_reverse($out, true);
  }

  /** La versión vigente, si es la que la persona tiene en pantalla. @return array<string,mixed> */
  public function current(int $id, int $version): array
  {
    $segment = $this->all()[$id] ?? throw new \InvalidArgumentException('Ese segmento ya no existe.');
    if ($segment['version'] !== $version) throw new \InvalidArgumentException('Alguien cambió este segmento mientras lo tenías abierto. Actualiza la página y revisa la versión nueva.');
    return $segment;
  }

  /** La regla de un segmento, si se puede consultar ahora. @return array{0:array<string,string>,1:int} regla y versión del catálogo */
  public function runnable(int $id, int $version): array
  {
    $segment = $this->current($id, $version);
    if ($segment['estado'] !== 'borrador') throw new \InvalidArgumentException('Este segmento está pausado. Para consultarlo, reactívalo.');
    return [$segment['regla'], $segment['catalogo']];
  }

  /** Lo que llega del formulario, sin campos vacíos ni desconocidos. Reportes dice si sirve. @param array<string,mixed> $input @return array<string,string> */
  public static function rule(array $input): array
  {
    $out = [];
    foreach (self::KEYS as $key) {
      $value = is_scalar($input[$key] ?? null) ? mb_substr(trim(strip_tags((string) $input[$key])), 0, 600, 'UTF-8') : '';
      if (in_array($key, ['area_min', 'area_max', 'valor_min', 'valor_max'], true)) $value = (string) preg_replace('/[\s.$]+/', '', $value);
      if ($value !== '') $out[$key] = $value;
    }
    if (!isset($out['valor_min']) && !isset($out['valor_max'])) unset($out['valor_de']);
    return $out;
  }

  /**
   * Crea un segmento o guarda una versión nueva. La regla ya la revisó Reportes.
   * @param array<string,mixed> $input id, version, nombre y token @param array<string,string> $rule
   * @param array<string,mixed> $catalog SegmentSource::catalog()
   */
  public function save(array $input, array $rule, array $catalog, string $actor, bool $admin, int $now): string
  {
    if ($actor === '') throw new \InvalidArgumentException('No se sabe quién eres: vuelve a entrar al panel.');
    $token = is_string($input['token'] ?? null) ? $input['token'] : '';
    if (preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) throw new \InvalidArgumentException('Vuelve a abrir la ventana.');
    $this->ensureTable();
    if ($this->db->getVar("SELECT 1 FROM `{$this->table}` WHERE `token` = ? LIMIT 1", [$token]) !== null) return 'Ya estaba guardado.';
    $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_scalar($input['nombre'] ?? null) ? (string) $input['nombre'] : ''))), 0, 80, 'UTF-8');
    if (mb_strlen($name, 'UTF-8') < 3) throw new \InvalidArgumentException('Ponle un nombre al segmento.');
    $id = (int) ($input['id'] ?? 0);
    $before = $id > 0 ? $this->current($id, (int) ($input['version'] ?? 0)) : null;
    if ($before !== null) self::own($before, $actor, $admin);
    foreach ($this->all() as $other) if ($other['id'] !== $id && mb_strtolower($other['nombre'], 'UTF-8') === mb_strtolower($name, 'UTF-8')) throw new \InvalidArgumentException('Ya hay un segmento con ese nombre.');
    $this->insert(['token' => $token, 'segmento' => $id, 'version' => ($before['version'] ?? 0) + 1, 'nombre' => $name, 'regla' => (string) json_encode((object) $rule, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'descripcion' => self::describe($rule, $catalog), 'catalogo' => (int) $catalog['version'],
      'estado' => $before['estado'] ?? 'borrador', 'propietario' => $before['propietario'] ?? $actor, 'id_empleado' => $actor, 'fecha' => $now]);
    return $before === null ? 'Segmento guardado.' : 'Guardado como versión ' . ($before['version'] + 1) . '.';
  }

  /** Pausar, reactivar o archivar. Todo queda en el historial. */
  public function state(int $id, int $version, string $state, string $reason, string $actor, bool $admin, int $now): string
  {
    if ($actor === '') throw new \InvalidArgumentException('No se sabe quién eres: vuelve a entrar al panel.');
    if (!isset(self::STATES[$state])) throw new \InvalidArgumentException('Estado no válido.');
    $segment = $this->current($id, $version);
    self::own($segment, $actor, $admin);
    if ($segment['estado'] === $state) return 'Ya estaba así.';
    $reason = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($reason))), 0, 300, 'UTF-8');
    if ($state !== 'borrador' && mb_strlen($reason, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe el motivo en pocas palabras.');
    $this->insert(['token' => bin2hex(random_bytes(16)), 'segmento' => $id, 'version' => $version + 1, 'nombre' => $segment['nombre'], 'regla' => (string) json_encode((object) $segment['regla'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'descripcion' => $segment['descripcion'], 'catalogo' => $segment['catalogo'],
      'estado' => $state, 'motivo' => $reason, 'propietario' => $segment['propietario'], 'id_empleado' => $actor, 'fecha' => $now]);
    return ['borrador' => 'Segmento reactivado.', 'pausado' => 'Segmento pausado: no se consulta hasta reactivarlo.', 'archivado' => 'Segmento archivado. Su historial se conserva.'][$state];
  }

  /** @param array<string,mixed> $segment */
  private static function own(array $segment, string $actor, bool $admin): void
  {
    if (!$admin && $segment['propietario'] !== $actor) throw new \InvalidArgumentException('Solo lo cambia quien lo creó o un administrador. Puedes crear una copia.');
  }

  /** La regla en palabras: «Propietarios activos o expropietarios · Barrio: Manga · Canon desde $ 3.000.000». @param array<string,string> $rule @param array<string,mixed> $catalog */
  public static function describe(array $rule, array $catalog): string
  {
    $names = array_column($catalog['segmentos'], 'nombre', 'numero');
    $groups = array_map(static fn(string $n): string => (string) ($names[(int) $n] ?? 'Grupo ' . $n), explode(',', $rule['segmentos'] ?? ''));
    $label = static function (string $key, string $value) use ($catalog): string {
      return (string) (array_column((array) ($catalog['opciones'][$key] ?? []), 'nombre', 'valor')[$value] ?? $value);
    };
    $parts = [implode(', ', $groups)];
    foreach (self::NAMES as $key => $title) if (isset($rule[$key])) $parts[] = $title . ': ' . ($key === 'edificio' ? $rule[$key] : implode(', ', array_map(static fn(string $value): string => $label($key, trim($value)), explode(',', $rule[$key]))));
    $number = static fn(string $value): string => number_format((float) $value, 0, ',', '.');
    foreach (['area' => ['Área', '', ' m²'], 'valor' => [$label('valor_de', $rule['valor_de'] ?? ''), '$ ', '']] as $key => [$title, $before, $after]) {
      $range = (isset($rule[$key . '_min']) ? ' desde ' . $before . $number($rule[$key . '_min']) . $after : '') . (isset($rule[$key . '_max']) ? ' menos de ' . $before . $number($rule[$key . '_max']) . $after : '');
      if ($range !== '') $parts[] = $title . $range;
    }
    if (array_intersect(explode(',', $rule['segmentos'] ?? ''), ['12', '13', '14']) !== []) $parts[] = 'Nuevos: ' . mb_strtolower($label('periodo', $rule['periodo'] ?? 'anio'), 'UTF-8');
    return mb_substr(implode(' · ', $parts), 0, 1500, 'UTF-8');
  }

  /** @param array<string,mixed> $row */
  private function insert(array $row): void
  {
    $this->db->insert($this->table, $row + ['motivo' => '']);
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (`id` {$key}, `token` VARCHAR(40) NOT NULL, `segmento` BIGINT NOT NULL DEFAULT 0, `version` INT NOT NULL DEFAULT 1, `nombre` VARCHAR(80) NOT NULL, `regla` TEXT NOT NULL, `descripcion` TEXT NOT NULL,"
      . " `catalogo` INT NOT NULL DEFAULT 1, `estado` VARCHAR(12) NOT NULL DEFAULT 'borrador', `motivo` VARCHAR(300) NOT NULL DEFAULT '', `propietario` VARCHAR(40) NOT NULL DEFAULT '', `id_empleado` VARCHAR(40) NOT NULL DEFAULT '', `fecha` BIGINT NOT NULL DEFAULT 0, UNIQUE (`token`)"
      . ($mysql ? ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ')'));
    $this->ready = true;
  }
}
