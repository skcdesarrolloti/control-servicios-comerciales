<?php

declare(strict_types=1);

namespace SCM\Commercial\Signs;

use SCM\Core\Database;

/**
 * Avisos registrados (jet_cct_retoques): cada aviso nuevo o retoque que el equipo registró, con sus filtros, para
 * Actividades comerciales › Registros › Avisos (todo el equipo) y Mi portafolio › Mis avisos. Es el registro de lo que
 * se hizo; el control de lo que falta (retoques vencidos, nuevos sin colocar) sigue en Avisos en fachada.
 *
 * Alcance: $person null = todo el equipo; un id_empleado = solo los que esa persona registró (exacto por id_empleado);
 * '' = no se sabe quién es, nada.
 */
final class CommercialSignRegistry
{
  public const TYPES = ['Nuevo' => 'Avisos nuevos', 'Retoque' => 'Retoques'];
  public const PER_PAGE = 30;

  public function __construct(private Database $db) {}

  /**
   * Filtros de la vista (los de la dirección, saneados).
   * @param array<string,mixed> $input
   * @return array{tipo:string,pego:string,codigo:string,barrio:string,ruta:string,empleado:string,desde:string,hasta:string,q:string,page:int}
   */
  public static function filters(array $input): array
  {
    $text = static fn(string $key): string => mb_substr(trim(strip_tags(is_scalar($input[$key] ?? null) ? (string) $input[$key] : '')), 0, 120);
    $date = static fn(string $key): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $text($key)) === 1 ? $text($key) : '';
    $tipo = $text('av_tipo');
    $pego = $text('av_pego');
    return [
      'tipo' => isset(self::TYPES[$tipo]) ? $tipo : '',
      'pego' => in_array($pego, ['Si', 'No'], true) ? $pego : '',
      'codigo' => preg_replace('/\D+/', '', $text('av_codigo')) ?? '',
      'barrio' => $text('av_barrio'),
      'ruta' => $text('av_ruta'),
      'empleado' => $text('av_empleado'),
      'desde' => $date('av_desde'),
      'hasta' => $date('av_hasta'),
      'q' => $text('av_q'),
      'page' => max(1, (int) ($input['av_page'] ?? 1)),
    ];
  }

  /**
   * @param array<string,mixed> $input
   * @return array{rows:list<array<string,mixed>>,total:int,counts:array<string,int>,page:int,pages:int,per_page:int,filters:array<string,mixed>}
   */
  public function listing(array $input, ?string $person): array
  {
    $filters = self::filters($input);
    if ($person !== null) $filters['empleado'] = '';
    [$where, $args] = $this->where($filters, $person, true);
    $table = $this->db->table('jet_cct_retoques');
    $total = (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $table . '` r WHERE ' . implode(' AND ', $where), $args);
    $pages = max(1, (int) ceil($total / self::PER_PAGE));
    $page = min($filters['page'], $pages);
    $rows = $total > 0 ? $this->db->getResults('SELECT r.* FROM `' . $table . '` r WHERE ' . implode(' AND ', $where) . ' ORDER BY r.`_ID` DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $args) : [];
    // Las píldoras cuentan con los mismos filtros salvo el tipo.
    [$countWhere, $countArgs] = $this->where($filters, $person, false);
    $counts = array_fill_keys(array_keys(self::TYPES), 0);
    foreach ($this->db->getResults('SELECT TRIM(r.`tipo_aviso`) AS tipo, COUNT(*) AS n FROM `' . $table . '` r WHERE ' . implode(' AND ', $countWhere) . ' GROUP BY TRIM(r.`tipo_aviso`)', $countArgs) as $count) {
      if (isset($counts[(string) $count['tipo']])) $counts[(string) $count['tipo']] = (int) $count['n'];
    }
    return [
      'rows' => array_map([self::class, 'row'], $rows), 'total' => $total, 'counts' => $counts,
      'page' => $page, 'pages' => $pages, 'per_page' => self::PER_PAGE, 'filters' => ['page' => $page] + $filters,
    ];
  }

  /**
   * El aviso, si está en el alcance de la persona (para «Ver aviso»).
   * @return array<string,mixed>|null
   */
  public function find(int $id, ?string $person): ?array
  {
    if ($id <= 0 || ($person !== null && trim($person) === '')) return null;
    $sql = 'SELECT * FROM `' . $this->db->table('jet_cct_retoques') . '` WHERE `_ID` = ?';
    $args = [$id];
    if ($person !== null) {
      $sql .= ' AND TRIM(CAST(`id_empleado` AS CHAR)) = ?';
      $args[] = trim($person);
    }
    return $this->db->getRow($sql . ' LIMIT 1', $args);
  }

  /** @return array<string,string> id_empleado => nombre de quienes han registrado avisos, por nombre. */
  public function employees(): array
  {
    // Sin JOIN ni CAST entre tablas: en producción sus collations no se mezclan (MAX/COALESCE fallaba con «Illegal mix
    // of collations»). El nombre del funcionario, si existe, se toma en PHP; si no, el creador que quedó en el aviso.
    $rows = $this->db->getResults('SELECT TRIM(`id_empleado`) AS id, MAX(TRIM(`creador`)) AS creador FROM `' . $this->db->table('jet_cct_retoques')
      . "` WHERE TRIM(COALESCE(`id_empleado`, '')) <> '' GROUP BY TRIM(`id_empleado`)");
    $names = [];
    foreach ($this->db->getResults('SELECT TRIM(`id_empleado`) AS id, TRIM(`nombre`) AS nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '`') as $employee) {
      if ((string) $employee['nombre'] !== '') $names[(string) $employee['id']] = (string) $employee['nombre'];
    }
    $out = [];
    foreach ($rows as $row) {
      $id = (string) $row['id'];
      $out[$id] = $names[$id] ?? ((string) $row['creador'] !== '' ? (string) $row['creador'] : 'Funcionario #' . $id);
    }
    asort($out, SORT_NATURAL | SORT_FLAG_CASE);
    return $out;
  }

  /** @return list<string> Barrios con avisos registrados, para el filtro. */
  public function neighborhoods(): array
  {
    return array_values(array_filter(array_map('strval', $this->db->getCol('SELECT DISTINCT TRIM(`barrio`) AS b FROM `' . $this->db->table('jet_cct_retoques') . "` WHERE TRIM(COALESCE(`barrio`, '')) <> '' ORDER BY b"))));
  }

  /**
   * @param array<string,mixed> $filters
   * @return array{0:list<string>,1:list<mixed>}
   */
  private function where(array $filters, ?string $person, bool $withType): array
  {
    $where = ['1 = 1'];
    $args = [];
    if ($person !== null) {
      // Lo de la persona, exacto por su id_empleado; si no se sabe quién es, nada.
      if (trim($person) === '') return [['1 = 0'], []];
      $where[] = 'TRIM(CAST(r.`id_empleado` AS CHAR)) = ?';
      $args[] = trim($person);
    } elseif ($filters['empleado'] !== '') {
      $where[] = 'TRIM(CAST(r.`id_empleado` AS CHAR)) = ?';
      $args[] = $filters['empleado'];
    }
    if ($withType && $filters['tipo'] !== '') {
      $where[] = 'TRIM(r.`tipo_aviso`) = ?';
      $args[] = $filters['tipo'];
    }
    if ($filters['pego'] !== '') {
      $where[] = 'TRIM(r.`pego_aviso`) = ?';
      $args[] = $filters['pego'];
    }
    if ($filters['codigo'] !== '') {
      $where[] = 'TRIM(CAST(r.`id_inmueble` AS CHAR)) = ?';
      $args[] = $filters['codigo'];
    }
    if ($filters['barrio'] !== '') {
      $where[] = 'TRIM(r.`barrio`) = ?';
      $args[] = $filters['barrio'];
    }
    if ($filters['ruta'] !== '') {
      $where[] = 'r.`ruta` LIKE ?';
      $args[] = '%' . $filters['ruta'] . '%';
    }
    if ($filters['desde'] !== '') {
      $where[] = '(r.`fecha` + 0) >= (? + 0)';
      $args[] = (int) strtotime($filters['desde'] . ' 00:00:00');
    }
    if ($filters['hasta'] !== '') {
      $where[] = '(r.`fecha` + 0) <= (? + 0)';
      $args[] = (int) strtotime($filters['hasta'] . ' 23:59:59');
    }
    if ($filters['q'] !== '') {
      $where[] = '(r.`punto_referencia` LIKE ? OR r.`creador` LIKE ? OR r.`razon` LIKE ? OR CAST(r.`id_ticket` AS CHAR) = ? OR CAST(r.`_ID` AS CHAR) = ?)';
      array_push($args, '%' . $filters['q'] . '%', '%' . $filters['q'] . '%', '%' . $filters['q'] . '%', $filters['q'], $filters['q']);
    }
    return [$where, $args];
  }

  /** @param array<string,mixed> $sign @return array<string,mixed> */
  private static function row(array $sign): array
  {
    $text = static fn(string $key): string => trim((string) ($sign[$key] ?? ''));
    $fecha = (int) ($sign['fecha'] ?? 0);
    $photos = array_filter(array_map('trim', explode(',', $text('fotos'))), static fn(string $url): bool => filter_var($url, FILTER_VALIDATE_URL) !== false);
    return [
      'id' => (int) ($sign['_ID'] ?? 0), 'tipo' => $text('tipo_aviso'), 'fecha' => $fecha > 0 ? date('Y-m-d H:i', $fecha) : '',
      'inmueble' => $text('id_inmueble'), 'tarea' => (int) preg_replace('/\D+/', '', $text('id_ticket')), 'barrio' => $text('barrio'), 'ruta' => $text('ruta'),
      'punto_referencia' => $text('punto_referencia'), 'tipo_inmueble' => $text('tipo_inmueble'), 'categoria' => $text('categoria'),
      'pego' => $text('pego_aviso'), 'razon' => $text('razon'), 'creador' => $text('creador'), 'id_empleado' => $text('id_empleado'), 'fotos' => count($photos),
    ];
  }
}
