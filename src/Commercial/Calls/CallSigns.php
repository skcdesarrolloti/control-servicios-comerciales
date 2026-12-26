<?php

declare(strict_types=1);

namespace SCM\Commercial\Calls;

use SCM\Commercial\Medios\MedioCatalog;
use SCM\Commercial\Medios\MedioEquivalences;
use SCM\Commercial\Medios\MedioResolver;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Signs\SignPeriods;
use SCM\Commercial\Tools\RentabilityCalculator;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Qué aviso en fachada vio quien llamó, cuando el medio de la llamada es un aviso (wp_scm_call_signs). Es aparte del inmueble
 * por el que pregunta: puede ver el aviso de uno y terminar en otro. Nunca se deduce por el barrio ni por ese inmueble; lo dice
 * la persona, y si no se sabe queda pendiente con el porqué, aunque la llamada no tenga tarea.
 *
 * Se guarda el tramo del aviso que estaba puesto ese día (SignPeriods), con su ruta y su barrio de entonces: un traslado posterior
 * no lo cambia. Cada respuesta es una fila nueva y vale la última. No cambia el medio de la llamada. Reportes la va a leer.
 */
final class CallSigns
{
  public const TABLE = 'scm_call_signs';
  /** Se sabe cuál y estaba puesto ese día. */
  public const CONFIRMED = 'confirmado';
  /** Se dijo cuál, pero el registro no dice que ese día estuviera puesto. */
  public const UNCHECKED = 'por_comprobar';
  /** No se sabe cuál. */
  public const PENDING = 'pendiente';
  /** El medio se corrigió y ya no es un aviso. */
  public const VOID = 'anulado';
  public const REASONS = ['falta_preguntar' => 'Falta preguntarle', 'sin_codigo' => 'Lo vio, pero no sabe el código', 'no_recuerda' => 'No recuerda dónde lo vio', 'varios' => 'Vio varios y no sabe por cuál llamó'];
  public const CLASSES = ['fachada' => 'Aviso en fachada', 'senuelo' => 'Aviso señuelo'];

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db, private Settings $settings)
  {
    $this->table = $db->table(self::TABLE);
  }

  /** Si a esta persona ya se le pregunta. */
  public static function enabled(Settings $settings, string $employee): bool
  {
    return ModuleActivation::includes($employee, ModuleActivation::scope($settings, ModuleActivation::SIGN_ORIGIN));
  }

  /** Los medios que son un aviso: nombre => fachada o senuelo. @return array<string,string> */
  public function medios(): array
  {
    $equivalences = new MedioEquivalences($this->db);
    $out = [];
    foreach ((new MedioCatalog($this->db, $this->settings))->all() as $medio) {
      $name = (string) $medio['nombre'];
      if ($equivalences->of($name, $medio['aliases'])['origen'] === 'aviso') $out[$name] = str_contains(MedioResolver::key($name), 'senuelo') ? 'senuelo' : 'fachada';
    }
    return $out;
  }

  /** Crea la tabla. Se llama antes de abrir la transacción: en MySQL, crear una tabla la cerraría. */
  public function prepare(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id " . ($mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT')
      . ", id_llamada BIGINT NOT NULL, clase VARCHAR(10) NOT NULL DEFAULT '', estado VARCHAR(15) NOT NULL, codigo VARCHAR(20) NOT NULL DEFAULT '', motivo VARCHAR(20) NOT NULL DEFAULT '', id_tramo BIGINT NOT NULL DEFAULT 0, ciclo BIGINT NOT NULL DEFAULT 0,"
      . " ruta VARCHAR(60) NOT NULL DEFAULT '', ruta_barrio VARCHAR(60) NOT NULL DEFAULT '', barrio VARCHAR(120) NOT NULL DEFAULT '', negocio VARCHAR(20) NOT NULL DEFAULT '', ocurrido BIGINT NOT NULL DEFAULT 0, id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL"
      . ($mysql ? ', KEY llamada (id_llamada, id), KEY codigo (codigo)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
  }

  /**
   * Guarda qué aviso vio, si la llamada llegó por un aviso.
   * @param array<string,mixed> $call Como queda la llamada: medio y fecha.
   * @param array<string,mixed> $input aviso_codigo (uno, también como lista) y aviso_pendiente
   * @param bool $new En una llamada nueva hay que responder; al editar, solo si se tocó.
   */
  public function save(int $callId, array $call, array $input, string $employee, int $now, bool $new): void
  {
    $class = $this->medios()[trim((string) ($call['medio'] ?? ''))] ?? '';
    $last = $new ? null : ($this->last([$callId])[$callId] ?? null);
    if ($class === '') {
      if ($last !== null && $last['estado'] !== self::VOID) $this->add($callId, ['estado' => self::VOID], $employee, $now);
      return;
    }
    $code = is_array($input['aviso_codigo'] ?? null) ? reset($input['aviso_codigo']) : ($input['aviso_codigo'] ?? '');
    $code = preg_replace('/\D+/', '', is_scalar($code) ? (string) $code : '') ?? '';
    $reason = is_scalar($input['aviso_pendiente'] ?? null) ? trim((string) $input['aviso_pendiente']) : '';
    if ($code === '' && $reason === '') {
      if ($new) throw new \InvalidArgumentException('Di qué aviso vio o por qué no se sabe.');
      return;
    }
    $row = ['clase' => $class, 'ocurrido' => (int) ($call['fecha'] ?? 0)];
    if ($code !== '') {
      $row += $this->read($code, (int) ($call['fecha'] ?? 0) ?: $now)['datos'];
    } else {
      if (!isset(self::REASONS[$reason])) throw new \InvalidArgumentException('Elige por qué no se sabe qué aviso vio.');
      $row += ['estado' => self::PENDING, 'motivo' => $reason];
    }
    if ($last !== null && [$last['estado'], $last['codigo'], $last['motivo'], $last['clase']] === [$row['estado'], $row['codigo'] ?? '', $row['motivo'] ?? '', $class]) return;
    $this->add($callId, $row, $employee, $now);
  }

  /**
   * Qué se sabe de ese aviso en esa fecha.
   * @return array{datos:array<string,mixed>,texto:string,seguro:bool}
   */
  public function read(string $code, int $time): array
  {
    $code = ltrim(preg_replace('/\D+/', '', $code) ?? '', '0');
    $property = $code === '' ? null : $this->db->getRow('SELECT codigo, tipo_inmueble, tipo_negocio, barrio, ruta FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE CAST(codigo AS CHAR) = ? ORDER BY _ID DESC LIMIT 1', [$code]);
    if ($property === null) throw new \InvalidArgumentException('No encontramos el inmueble ' . ($code !== '' ? '#' . $code : 'de ese aviso') . '. Revisa el código.');
    $found = (new SignPeriods($this->db))->at($code, $time);
    $part = $found['estado'] === 'puesto' ? $found['tramo'] : null;
    $label = '#' . $code . ', ' . implode(' en ', array_filter([trim((string) $property['tipo_inmueble']) ?: 'inmueble', trim((string) $property['barrio'])]));
    $text = match ($found['estado']) {
      'puesto' => 'El aviso del ' . $label . ' estaba puesto ese día' . ($found['inicio'] !== null && (int) $found['inicio']['desde_fiable'] === 1 ? ', desde el ' . CommercialCallsService::dateLabel($found['inicio']['desde']) : '') . '.',
      'quitado' => 'Según el registro, el aviso del ' . $label . ' no estaba puesto ese día. Se guarda, pero queda por comprobar.',
      default => 'No hay registro de que el ' . $label . ' tuviera aviso ese día. Se guarda, pero queda por comprobar.',
    };
    return ['texto' => $text, 'seguro' => $part !== null, 'datos' => ['estado' => $part !== null ? self::CONFIRMED : self::UNCHECKED, 'codigo' => $code, 'id_tramo' => (int) ($part['id'] ?? 0), 'ciclo' => (int) ($part['ciclo'] ?? 0),
      'ruta' => (string) ($part['ruta'] ?? ''), 'ruta_barrio' => (string) ($part['ruta_barrio'] ?? ''), 'barrio' => (string) ($part['barrio'] ?? trim((string) $property['barrio'])), 'negocio' => (string) ($part['negocio'] ?? RentabilityCalculator::business((string) $property['tipo_negocio']))]];
  }

  /**
   * Lo último que se sabe de cada llamada; vacío si la tabla aún no existe.
   * @param list<int> $ids @return array<int,array<string,mixed>>
   */
  public function last(array $ids): array
  {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    if ($ids === [] || !$this->exists()) return [];
    $out = [];
    foreach ($this->db->getResults("SELECT * FROM `{$this->table}` WHERE id_llamada IN (" . implode(',', $ids) . ') ORDER BY id') as $row) $out[(int) $row['id_llamada']] = $row;
    return $out;
  }

  /** @param array<string,mixed>|null $mark last() @return array{estado:string,codigo:string,texto:string} */
  public static function describe(?array $mark): array
  {
    $state = $mark === null || $mark['estado'] === self::VOID ? '' : (string) $mark['estado'];
    $code = $state === self::CONFIRMED || $state === self::UNCHECKED ? (string) ($mark['codigo'] ?? '') : '';
    return ['estado' => $state, 'codigo' => $code, 'texto' => match ($state) {
      self::CONFIRMED => 'Vio el aviso del #' . $code,
      self::UNCHECKED => 'Vio el aviso del #' . $code . ' · por comprobar',
      self::PENDING => 'No se sabe qué aviso vio: ' . mb_strtolower(self::REASONS[(string) ($mark['motivo'] ?? '')] ?? 'falta preguntarle', 'UTF-8'),
      default => 'Falta anotar qué aviso vio',
    }];
  }

  /**
   * Condición para el listado de llamadas. $wanted: con (se sabe cuál) o falta.
   * @return array{0:string,1:list<string>}
   */
  public function filter(string $wanted): array
  {
    $medios = array_map('strval', array_keys($this->medios()));
    if ($medios === []) return ['1 = 0', []];
    $sql = '`medio` IN (' . implode(',', array_fill(0, count($medios), '?')) . ')';
    if (!$this->exists()) return [$wanted === 'con' ? '1 = 0' : $sql, $wanted === 'con' ? [] : $medios];
    // Solo se comparan números: los textos de estas tablas tienen otra codificación.
    $known = "SELECT s.id_llamada FROM `{$this->table}` s WHERE s.id IN (SELECT MAX(id) FROM `{$this->table}` GROUP BY id_llamada) AND s.estado IN ('" . self::CONFIRMED . "', '" . self::UNCHECKED . "')";
    return [$sql . ' AND `_ID` ' . ($wanted === 'con' ? 'IN' : 'NOT IN') . ' (' . $known . ')', $medios];
  }

  /** @param array<string,mixed> $row */
  private function add(int $callId, array $row, string $employee, int $now): void
  {
    $this->db->insert($this->table, $row + ['id_llamada' => $callId, 'id_empleado' => trim($employee), 'fecha' => $now]);
  }

  private function exists(): bool
  {
    if ($this->ready) return true;
    try {
      $this->db->getVar("SELECT 1 FROM `{$this->table}` LIMIT 1");
      return $this->ready = true;
    } catch (\Throwable) {
      return false;
    }
  }
}
