<?php

declare(strict_types=1);

namespace SCM\Commercial\Promotion\Social\Sync;

use SCM\Core\Database;

/**
 * Registro de los videos que el panel publica en YouTube (estudio de video o video ya hecho), para Reportes › Videos en
 * YouTube: cuántos se suben cada día y quién los sube. Una fila por video, escrita al cerrar la publicación
 * (YouTubeUploadService::finish); la tabla se crea sola la primera vez.
 */
final class YouTubePublicationLog
{
  public const ORIGINS = ['estudio' => 'Creado en el estudio', 'subido' => 'Video ya hecho'];

  private bool $ready = false;

  public function __construct(private Database $db)
  {
  }

  private function table(): string
  {
    return $this->db->table('scm_youtube_publicaciones');
  }

  private function install(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $this->table() . "` (id {$key}, video_id VARCHAR(20) NOT NULL, url VARCHAR(120) NOT NULL, codigo_inmueble VARCHAR(20) NOT NULL, titulo VARCHAR(120) NOT NULL, id_empleado VARCHAR(40) NOT NULL, origen VARCHAR(10) NOT NULL, fecha VARCHAR(19) NOT NULL"
      . ($mysql ? ', UNIQUE KEY scm_youtube_pub_video (video_id), KEY scm_youtube_pub_fecha (fecha), KEY scm_youtube_pub_empleado (id_empleado)) DEFAULT CHARSET=utf8mb4' : ', UNIQUE (video_id))'));
    $this->ready = true;
  }

  /** Guarda un video publicado (si ya estaba, no lo repite: un reintento de finish no cuenta dos veces). */
  public function record(string $videoId, string $url, int $code, string $title, string $employee, string $origin, ?string $now = null): void
  {
    $this->install();
    if ((int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->table() . '` WHERE `video_id` = ?', [$videoId]) > 0) return;
    $this->db->insert($this->table(), [
      'video_id' => mb_substr($videoId, 0, 20), 'url' => mb_substr($url, 0, 120), 'codigo_inmueble' => (string) $code,
      'titulo' => mb_substr($title, 0, 120), 'id_empleado' => mb_substr($employee, 0, 40),
      'origen' => isset(self::ORIGINS[$origin]) ? $origin : 'estudio',
      'fecha' => $now ?? (new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota')))->format('Y-m-d H:i:s'),
    ]);
  }

  /**
   * Videos entre dos fechas (inclusive), de todos o de un funcionario: por día (con quién subió cuántos), por funcionario
   * y la lista, del más reciente al más antiguo.
   * @return array{from:string,to:string,total:int,days:int,people:int,by_day:list<array{fecha:string,total:int,por:list<array{id:string,nombre:string,total:int}>}>,by_employee:list<array{id:string,nombre:string,total:int}>,items:list<array<string,string>>,employees:list<array{id:string,nombre:string}>}
   */
  public function report(string $from, string $to, string $employee = ''): array
  {
    $this->install();
    $where = '`fecha` >= ? AND `fecha` <= ?';
    $args = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($employee !== '') {
      $where .= ' AND `id_empleado` = ?';
      $args[] = $employee;
    }
    $rows = array_map(static fn($row): array => (array) $row, $this->db->getResults('SELECT `video_id`, `url`, `codigo_inmueble`, `titulo`, `id_empleado`, `origen`, `fecha` FROM `' . $this->table() . "` WHERE {$where} ORDER BY `fecha` DESC, `id` DESC", $args));
    $allIds = array_map(static fn($row): string => trim((string) ((array) $row)['id_empleado']), $this->db->getResults('SELECT DISTINCT `id_empleado` FROM `' . $this->table() . '`'));
    $names = $this->names(array_values(array_unique(array_merge($allIds, array_column($rows, 'id_empleado')))));
    $name = static fn(string $id): string => ($names[$id] ?? '') !== '' ? $names[$id] : ($id !== '' ? 'Funcionario ' . $id : 'Sin funcionario');

    // De quien más subió a quien menos; con el mismo número, por nombre.
    $order = static fn(array $a, array $b): int => $b['total'] <=> $a['total'] ?: strcmp($a['nombre'], $b['nombre']);
    $byDay = [];
    $byEmployee = [];
    $items = [];
    foreach ($rows as $row) {
      $id = trim((string) $row['id_empleado']);
      $day = substr((string) $row['fecha'], 0, 10);
      $byDay[$day][$id] = ($byDay[$day][$id] ?? 0) + 1;
      $byEmployee[$id] = ($byEmployee[$id] ?? 0) + 1;
      $items[] = ['fecha' => (string) $row['fecha'], 'codigo' => (string) $row['codigo_inmueble'], 'titulo' => (string) $row['titulo'], 'url' => (string) $row['url'],
        'id_empleado' => $id, 'funcionario' => $name($id), 'origen' => self::ORIGINS[(string) $row['origen']] ?? (string) $row['origen']];
    }
    $days = [];
    foreach ($byDay as $day => $counts) {
      $por = [];
      foreach ($counts as $id => $total) $por[] = ['id' => (string) $id, 'nombre' => $name((string) $id), 'total' => $total];
      usort($por, $order);
      $days[] = ['fecha' => (string) $day, 'total' => array_sum($counts), 'por' => $por];
    }
    $people = [];
    foreach ($byEmployee as $id => $total) $people[] = ['id' => (string) $id, 'nombre' => $name((string) $id), 'total' => $total];
    usort($people, $order);
    $employees = array_map(static fn(string $id): array => ['id' => $id, 'nombre' => $name($id)], array_values(array_filter($allIds, static fn(string $id): bool => $id !== '')));
    usort($employees, static fn(array $a, array $b): int => strcmp($a['nombre'], $b['nombre']));
    return ['from' => $from, 'to' => $to, 'total' => count($rows), 'days' => count($days), 'people' => count($people), 'by_day' => $days, 'by_employee' => $people, 'items' => $items, 'employees' => $employees];
  }

  /** @param list<string> $ids @return array<string,string> */
  private function names(array $ids): array
  {
    $ids = array_values(array_filter($ids, static fn(string $id): bool => $id !== ''));
    if ($ids === []) return [];
    $out = [];
    foreach ($this->db->getResults('SELECT `id_empleado`, `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE `id_empleado` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $row) {
      $row = (array) $row;
      $out[trim((string) $row['id_empleado'])] = trim((string) $row['nombre']);
    }
    return $out;
  }
}
