<?php

declare(strict_types=1);

namespace SCM\Commercial\Medios;

use SCM\Core\Database;

/**
 * Qué dice cada medio de verdad: el origen (dónde nos conoció el cliente) y el canal (por dónde entró el contacto). El
 * medio mezcla las dos cosas («WhatsApp» es un canal, «Finca Raíz» un origen), así que cada uno tiene su equivalencia.
 *
 * Nunca cambia los registros: el medio guardado queda igual y esto solo dice cómo leerlo. La lista inicial sale de
 * resources/medios/equivalencias.json (matriz de los 52 medios; copia igual en Reportes: medios_equivalencias.json). Lo que
 * se corrige en Configuración › Promoción › Medios se agrega a wp_scm_medio_equivalences: cada cambio es una fila nueva y
 * vale la última, así que se puede volver atrás.
 */
final class MedioEquivalences
{
  public const DECISIONS = ['conservar' => 'Conservar', 'homologar' => 'Homologado', 'historico' => 'Histórico', 'por_validar' => 'Por validar', 'corregido' => 'Corregido'];

  private string $table;
  private bool $ready = false;
  /** @var array<string,array{origen:string,canal:string,nota:string,quien:string,fecha:int}>|null */
  private ?array $changes = null;

  public function __construct(private Database $db)
  {
    $this->table = $db->table('scm_medio_equivalences');
  }

  /** @return array{version:int,canales:array<string,string>,familias:array<string,string>,origenes:array<string,array{0:string,1:string}>,medios:array<string,array{0:?string,1:?string,2:string,3:string}>} */
  public static function definition(): array
  {
    static $definition;
    return $definition ??= json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/resources/medios/equivalencias.json'), true, 16, JSON_THROW_ON_ERROR);
  }

  /** @return array<string,string> */
  public static function channels(): array
  {
    return self::definition()['canales'];
  }

  /** @return array<string,string> código => nombre */
  public static function origins(): array
  {
    return array_map(static fn(array $origin): string => $origin[0], self::definition()['origenes']);
  }

  /**
   * Lo que significa un medio (con su nombre de la lista). $aliases: los de ese medio; si se renombró o se unió, su nombre
   * anterior quedó ahí y conserva lo que significaba.
   * @param list<string> $aliases
   * @return array{origen:string,canal:string,decision:string,nota:string}
   */
  public function of(string $medio, array $aliases = []): array
  {
    $keys = array_values(array_unique(array_map(MedioResolver::key(...), [$medio, ...$aliases])));
    foreach ($keys as $key) if (($change = $this->changes()[$key] ?? null) !== null) return ['origen' => $change['origen'], 'canal' => $change['canal'], 'decision' => 'corregido', 'nota' => $change['nota']];
    static $seed = null;
    if ($seed === null) {
      $seed = [];
      foreach (self::definition()['medios'] as $name => $row) $seed[MedioResolver::key((string) $name)] = $row;
    }
    $row = null;
    foreach ($keys as $key) $row ??= $seed[$key] ?? null;
    return ['origen' => (string) ($row[0] ?? ''), 'canal' => (string) ($row[1] ?? ''), 'decision' => (string) ($row[2] ?? 'por_validar'), 'nota' => (string) ($row[3] ?? '')];
  }

  /** Corrige lo que significa un medio. Vacío = no lo dice. @param list<string> $aliases @return bool Si hubo cambio. */
  public function save(string $medio, string $origin, string $channel, string $note, string $employee, int $now, array $aliases = []): bool
  {
    $medio = trim($medio);
    if ($medio === '') throw new \InvalidArgumentException('Elige el medio.');
    if ($origin !== '' && !isset(self::origins()[$origin])) throw new \InvalidArgumentException('Elige un origen de la lista.');
    if ($channel !== '' && !isset(self::channels()[$channel])) throw new \InvalidArgumentException('Elige un canal de la lista.');
    $current = $this->of($medio, $aliases);
    if ($current['origen'] === $origin && $current['canal'] === $channel) return false;
    $note = mb_substr(trim(strip_tags($note)), 0, 300, 'UTF-8');
    if (mb_strlen($note, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe por qué se cambia.');
    $this->ensureTable();
    $this->db->insert($this->table, ['clave' => MedioResolver::key($medio), 'medio' => $medio, 'origen' => $origin, 'canal' => $channel, 'nota' => $note, 'id_empleado' => $employee, 'fecha' => $now]);
    $this->changes = null;
    return true;
  }

  /** @return array<string,array{origen:string,canal:string,nota:string,quien:string,fecha:int}> Lo último que se corrigió de cada medio. */
  private function changes(): array
  {
    if ($this->changes !== null) return $this->changes;
    $this->changes = [];
    try {
      $rows = $this->db->getResults("SELECT clave, origen, canal, nota, id_empleado, fecha FROM `{$this->table}` ORDER BY id ASC");
    } catch (\Throwable) {
      return $this->changes; // Sin correcciones todavía: la tabla se crea con la primera.
    }
    foreach ($rows as $row) {
      $this->changes[(string) $row['clave']] = ['origen' => (string) $row['origen'], 'canal' => (string) $row['canal'], 'nota' => (string) $row['nota'], 'quien' => (string) $row['id_empleado'], 'fecha' => (int) $row['fecha']];
    }
    return $this->changes;
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id {$key}, clave VARCHAR(120) NOT NULL, medio VARCHAR(120) NOT NULL, origen VARCHAR(40) NOT NULL DEFAULT '', canal VARCHAR(40) NOT NULL DEFAULT '',"
      . " nota VARCHAR(300) NOT NULL DEFAULT '', id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL" . ($mysql ? ', KEY scm_medio_equivalences_key (clave, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
  }
}
