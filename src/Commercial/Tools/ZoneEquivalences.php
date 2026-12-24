<?php

declare(strict_types=1);

namespace SCM\Commercial\Tools;

use SCM\Core\Database;

/**
 * Qué se decidió sobre el nombre de una zona que no está en el mapa oficial: a qué barrio corresponde, si es otro municipio,
 * si abarca varios barrios o si no tiene polígono. Lo decide una persona con su fuente y su motivo; nunca se asigna por
 * parecido y no se cambia ninguna tarea ni ningún inmueble.
 *
 * Cada decisión es una fila nueva de wp_scm_zone_equivalences y vale la última; revertir también es una fila. Reportes la lee
 * (DemandaTerritorio, BarriosMapa) y por ahí llega a Gestión Financiera.
 */
final class ZoneEquivalences
{
  public const ACTION = 'zonas_homologar';
  public const DECISIONS = ['barrio' => 'Es un barrio del mapa', 'otro_municipio' => 'Queda en otro municipio', 'zona_amplia' => 'Abarca varios barrios', 'sin_geometria' => 'Es de Cartagena, pero no está en el mapa'];
  public const REVERTED = 'revertida';
  public const SOURCES = ['ficha' => 'La ubicación del inmueble', 'midas' => 'El mapa de MIDAS', 'catalogo' => 'El catálogo municipal de barrios', 'equipo' => 'Lo confirmó el consultor/a o el cliente'];

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db, private ?PropertyMapService $map = null)
  {
    $this->table = $db->table('scm_zone_equivalences');
  }

  /**
   * @param array<string,mixed> $input nombre, decision, id_poligono, municipio, fuente y motivo
   * @return string Lo que quedó.
   */
  public function save(array $input, string $employee, int $now): string
  {
    $text = static fn(string $key, int $max): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_scalar($input[$key] ?? null) ? (string) $input[$key] : ''))), 0, $max, 'UTF-8');
    [$name, $decision, $polygon, $city, $source, $reason] = [$text('nombre', 80), $text('decision', 20), $text('id_poligono', 20), $text('municipio', 60), $text('fuente', 20), $text('motivo', 300)];
    if (PropertyMapService::normalize($name) === '') throw new \InvalidArgumentException('Falta el nombre de la zona.');
    if ($decision !== self::REVERTED && !isset(self::DECISIONS[$decision])) throw new \InvalidArgumentException('Elige qué es esa zona.');
    $current = $this->active()[PropertyMapService::normalize($name)] ?? null;
    if ($decision === self::REVERTED && $current === null) throw new \InvalidArgumentException('Esa zona no tiene una decisión que revertir.');
    $official = '';
    if ($decision === 'barrio') {
      $official = ($this->map ?? new PropertyMapService($this->db))->name($polygon);
      if ($official === '') throw new \InvalidArgumentException('Elige el barrio del mapa.');
    } else {
      $polygon = '';
    }
    if ($decision === 'otro_municipio' && PropertyMapService::normalize($city) === '') throw new \InvalidArgumentException('Escribe en qué municipio queda.');
    if ($decision !== 'otro_municipio') $city = '';
    if ($decision !== self::REVERTED && !isset(self::SOURCES[$source])) throw new \InvalidArgumentException('Elige cómo lo sabes.');
    if (mb_strlen($reason, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe el motivo en pocas palabras.');
    $this->ensureTable();
    $this->db->insert($this->table, ['nombre' => $name, 'municipio' => $city, 'decision' => $decision, 'id_poligono' => $polygon, 'fuente' => $source, 'motivo' => $reason, 'id_empleado' => $employee, 'fecha' => $now]);
    return match ($decision) {
      'barrio' => '«' . $name . '» cuenta desde ahora en ' . $official . '.',
      'otro_municipio' => '«' . $name . '» queda en ' . $city . ', fuera del mapa de Cartagena.',
      self::REVERTED => '«' . $name . '» vuelve a quedar por revisar.',
      default => '«' . $name . '»: ' . mb_strtolower(self::DECISIONS[$decision], 'UTF-8') . '.',
    };
  }

  /** La decisión vigente de cada nombre. @return array<string,array<string,mixed>> nombre normalizado => fila */
  public function active(): array
  {
    $out = [];
    foreach ($this->rows() as $row) {
      $key = PropertyMapService::normalize((string) $row['nombre']);
      if ((string) $row['decision'] === self::REVERTED) unset($out[$key]);
      else $out[$key] = $row;
    }
    return $out;
  }

  /** Historial para la pantalla, de la más nueva a la más vieja. @return list<array<string,mixed>> */
  public function history(): array
  {
    $rows = $this->rows();
    $names = [];
    foreach (array_unique(array_column($rows, 'id_empleado')) as $id) $names[(string) $id] = trim((string) $this->db->getVar('SELECT nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE id_empleado = ? LIMIT 1', [(string) $id])) ?: 'Funcionario';
    $active = array_column($this->active(), 'id');
    $map = $this->map ?? new PropertyMapService($this->db);
    return array_map(static fn(array $row): array => [
      'nombre' => (string) $row['nombre'], 'vigente' => in_array($row['id'], $active, true),
      'decision' => (string) $row['decision'] === self::REVERTED ? 'Se revirtió' : ((string) $row['decision'] === 'barrio' ? $map->name((string) $row['id_poligono']) : self::DECISIONS[(string) $row['decision']] . ((string) $row['municipio'] !== '' ? ': ' . $row['municipio'] : '')),
      'fuente' => self::SOURCES[(string) $row['fuente']] ?? '', 'motivo' => (string) $row['motivo'], 'quien' => $names[(string) $row['id_empleado']] ?? 'Funcionario', 'fecha' => date('d/m/Y', (int) $row['fecha']),
    ], array_reverse($rows));
  }

  /** Nombre normalizado => código del barrio aprobado, para PropertyMapService. Sin la tabla, ninguno. @return array<string,string> */
  public static function approved(Database $db): array
  {
    try {
      $out = [];
      foreach ($db->getResults('SELECT nombre, decision, id_poligono FROM `' . $db->table('scm_zone_equivalences') . '` ORDER BY id') as $row) {
        $key = PropertyMapService::normalize((string) $row['nombre']);
        if ((string) $row['decision'] === 'barrio') $out[$key] = (string) $row['id_poligono'];
        else unset($out[$key]);
      }
      return $out;
    } catch (\Throwable) {
      return [];
    }
  }

  /** @return list<array<string,mixed>> */
  private function rows(): array
  {
    $this->ensureTable();
    return $this->db->getResults("SELECT id, nombre, municipio, decision, id_poligono, fuente, motivo, id_empleado, fecha FROM `{$this->table}` ORDER BY id");
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id {$key}, nombre VARCHAR(80) NOT NULL, municipio VARCHAR(60) NOT NULL DEFAULT '', decision VARCHAR(20) NOT NULL, id_poligono VARCHAR(20) NOT NULL DEFAULT '',"
      . " fuente VARCHAR(20) NOT NULL DEFAULT '', motivo VARCHAR(300) NOT NULL, id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL" . ($mysql ? ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
  }
}
