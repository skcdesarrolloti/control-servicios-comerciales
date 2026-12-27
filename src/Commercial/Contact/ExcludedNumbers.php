<?php

declare(strict_types=1);

namespace SCM\Commercial\Contact;

use SCM\Core\Database;

/**
 * Consultas del Registro de Números Excluidos (RNE) de la CRC. El panel no se conecta con la CRC: una persona descarga aquí los
 * celulares o correos por consultar, los consulta en el portal de la CRC (consulta masiva por archivo, hasta 10.000) y carga
 * los que aparecieron en el registro. Los demás de ese mismo grupo quedan libres por unos días (ContactPolicy).
 *
 * Tabla wp_scm_rne_checks: solo se agregan filas y vale la última de cada dato. Quien aparece excluido lo sigue estando hasta
 * que otra consulta diga lo contrario; quien estaba libre hay que volver a consultarlo cuando se vence.
 */
final class ExcludedNumbers
{
  public const MAX = 10000;
  private const PENDING = 'pendiente';
  private const FREE = 'libre';
  private const LISTED = 'excluido';

  private string $table;
  private bool $ready = false;
  /** @var array<string,array{0:string,1:int}>|null dato => [resultado, fecha] */
  private ?array $last = null;

  public function __construct(private Database $db)
  {
    $this->table = $db->table('scm_rne_checks');
  }

  public static function key(string $destination): string
  {
    return str_contains($destination, '@') ? ContactRestrictions::email($destination) : ContactRestrictions::phone($destination);
  }

  /** '' si se le puede escribir; 'excluido' si está en el registro; 'sin_consulta' si nunca se consultó o ya se venció. */
  public function problem(string $destination, int $now, int $days): string
  {
    [$result, $at] = $this->last()[self::key($destination)] ?? ['', 0];
    if ($result === self::LISTED) return 'excluido';
    return $result === self::FREE && $at >= $now - $days * 86400 ? '' : 'sin_consulta';
  }

  /**
   * Guarda el grupo que se va a consultar y devuelve su número y los datos.
   * @param list<string> $destinations
   * @return array{lote:int,datos:list<string>}
   */
  public function open(array $destinations, string $actor, int $now): array
  {
    $data = array_slice(array_values(array_unique(array_filter(array_map([self::class, 'key'], $destinations)))), 0, self::MAX);
    if ($data === []) throw new \InvalidArgumentException('No hay datos por consultar.');
    $this->ensureTable();
    $batch = (int) $this->db->getVar("SELECT COALESCE(MAX(`lote`), 0) FROM `{$this->table}`") + 1;
    $this->insert($batch, array_fill_keys($data, self::PENDING), '', $actor, $now);
    return ['lote' => $batch, 'datos' => $data];
  }

  /**
   * Resultado de un grupo: los que aparecieron en el registro (el texto o el archivo que dio la CRC, en cualquier formato).
   * @return array{consultados:int,excluidos:int,message:string}
   */
  public function close(int $batch, string $listed, string $reference, string $actor, int $now): array
  {
    if ($actor === '') throw new \InvalidArgumentException('No se sabe quién eres: vuelve a entrar al panel.');
    $this->ensureTable();
    $rows = $this->db->getResults("SELECT `dato`, `resultado`, `fecha` FROM `{$this->table}` WHERE `lote` = ?", [$batch]);
    $data = array_column(array_filter($rows, static fn(array $row): bool => $row['resultado'] === self::PENDING), 'dato');
    if ($data === []) throw new \InvalidArgumentException('Ese número de consulta no existe. Descarga primero los datos por consultar.');
    if (count($rows) > count($data)) throw new \InvalidArgumentException('Ese grupo ya tiene su resultado.');
    if ((int) $rows[0]['fecha'] < $now - 7 * 86400) throw new \InvalidArgumentException('Ese grupo se descargó hace más de una semana. Descárgalo y consúltalo de nuevo.');
    $reference = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($reference))), 0, 80, 'UTF-8');
    if (mb_strlen($reference, 'UTF-8') < 3) throw new \InvalidArgumentException('Escribe el número del trámite de la CRC o dónde quedó el soporte.');
    preg_match_all('/[^\s,;"\'<>|]+@[^\s,;"\'<>|]+|\d[\d ().-]{5,}\d/u', $listed, $found);
    $marked = array_values(array_unique(array_filter(array_map([self::class, 'key'], $found[0]))));
    // Las fechas y los números de fila del archivo no son teléfonos.
    $marked = array_values(array_filter($marked, static fn(string $value): bool => str_contains($value, '@') || strlen($value) === 10 || in_array($value, $data, true)));
    $unknown = array_diff($marked, $data);
    // Un archivo de otra consulta dejaría libre a quien no se consultó.
    if ($unknown !== []) throw new \InvalidArgumentException('El resultado trae ' . count($unknown) . ' datos que no son de este grupo. Revisa que sea el archivo correcto y que solo traiga los que están en el registro.');
    $results = [];
    foreach ($data as $value) $results[(string) $value] = in_array((string) $value, $marked, true) ? self::LISTED : self::FREE;
    $this->insert($batch, $results, $reference, $actor, $now);
    return ['consultados' => count($data), 'excluidos' => count($marked), 'message' => 'Consulta guardada: ' . count($data) . ' revisados, ' . count($marked) . ' en el registro.'];
  }

  /** @return array<string,array{0:string,1:int}> */
  private function last(): array
  {
    if ($this->last !== null) return $this->last;
    $this->ensureTable();
    $this->last = [];
    foreach ($this->db->getResults("SELECT `dato`, `resultado`, `fecha` FROM `{$this->table}` WHERE `resultado` <> ? ORDER BY `id` ASC", [self::PENDING]) as $row) $this->last[(string) $row['dato']] = [(string) $row['resultado'], (int) $row['fecha']];
    return $this->last;
  }

  /** @param array<int|string,string> $results dato => resultado */
  private function insert(int $batch, array $results, string $reference, string $actor, int $now): void
  {
    $pdo = $this->db->pdo();
    $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
      foreach (array_chunk($results, 500, true) as $chunk) {
        $args = [];
        foreach ($chunk as $value => $result) array_push($args, $batch, (string) $value, $result, $reference, $actor, $now);
        $pdo->prepare("INSERT INTO `{$this->table}` (`lote`, `dato`, `resultado`, `referencia`, `id_empleado`, `fecha`) VALUES " . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?)')))->execute($args);
      }
      if ($owns) $pdo->commit();
    } catch (\Throwable $exception) {
      if ($owns) $pdo->rollBack();
      throw $exception;
    }
    $this->last = null;
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (`id` {$key}, `lote` BIGINT NOT NULL, `dato` VARCHAR(190) NOT NULL, `resultado` VARCHAR(12) NOT NULL, `referencia` VARCHAR(80) NOT NULL DEFAULT '', `id_empleado` VARCHAR(40) NOT NULL DEFAULT '', `fecha` BIGINT NOT NULL DEFAULT 0"
      . ($mysql ? ', KEY `lote` (`lote`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ')'));
    $this->ready = true;
  }
}
