<?php

declare(strict_types=1);

namespace SCM\Commercial\Pph;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Core\Auth;
use SCM\Core\Database;

/**
 * Historial de puntos, Premios otorgados y Fondo PPH del Club PPH (antes las páginas de WordPress
 * mi-cuenta/historial-de-puntos-pph, mi-cuenta/recompensas-pph y mi-cuenta/fondo-pph del menú menu-pph). Mismos filtros y
 * columnas que esas tablas de JetEngine. Son subpestañas de club_pph (CommercialAccessPolicy::SUBVIEWS) y respetan su
 * alcance: quien no ve todo el equipo, y Mis Club PPH (?portafolio=1), solo ve los movimientos de sus aliados (por la
 * tarjeta de los aliados con su id_empleado exacto).
 */
final class ClubPphRecordsService
{
  public const PER_PAGE = 25;
  public const TIPOS = ['Cliente', 'Inmueble', 'Referido', 'Aviso'];
  public const ACTORES = ['Aliado', 'Fundador'];
  /** Cuenta de cobro firmada de un aporte de aliado al fondo (la misma ruta que enlaza la página de WordPress). */
  public const FUND_DOCUMENT = 'https://sucasainmobiliaria.com.co/wp-content/uploads/pph_docs_firmados/cuenta_cobro_firmada_%s_%d.pdf';

  /** subpestaña => [tabla, columna de la tarjeta, columna del nombre] */
  private const SOURCES = [
    'historial' => ['jet_cct_historial_puntos_pph', 'tarjeta_pph', 'nombre'],
    'premios' => ['jet_cct_recompensas_pph', 'tarjeta_bienvenida', 'nombre'],
    'fondo' => ['jet_cct_fondo_pph', 'tarjeta_pph', 'nombre_aliado'],
  ];

  public function __construct(private Database $db, private CommercialAccessPolicy $policy)
  {
  }

  public static function handles(string $subview): bool
  {
    return isset(self::SOURCES[$subview]);
  }

  /**
   * @param array<string,mixed> $input
   * @return array{section:string,rows:list<array<string,mixed>>,total:int,sum:float,acumulado:?float,page:int,per_page:int,filters:array<string,string>,estados:array<string,int>,mine:bool,team:bool,can_task:bool}
   */
  public function listing(string $section, array $input): array
  {
    if (!isset(self::SOURCES[$section])) throw new \InvalidArgumentException('Sección del Club PPH no válida.');
    if (!$this->policy->canSubview(ClubPphService::VIEW, $section)) throw new \RuntimeException('No tienes permiso para ver esta sección del Club PPH.');
    [$table, $card, $name] = self::SOURCES[$section];
    $table = $this->db->table($table);
    $team = $this->policy->canSeeAll(ClubPphService::VIEW);
    $mine = (string) ($input['portafolio'] ?? '') === '1' || !$team;
    $clean = static fn(string $key): string => mb_substr(trim((string) ($input[$key] ?? '')), 0, 120);
    $date = static fn(string $key): string => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $clean($key)) === 1 ? $clean($key) : '';
    $filters = [
      'q' => $clean('pp_q'),
      'empleado' => $mine ? '' : $clean('pp_empleado'),
      'desde' => $date('pp_desde'),
      'hasta' => $date('pp_hasta'),
      'tipo' => $section === 'historial' && in_array($clean('pp_tipo'), self::TIPOS, true) ? $clean('pp_tipo') : '',
      'efectivo' => $section === 'historial' && in_array($clean('pp_efectivo'), ['Si', 'No'], true) ? $clean('pp_efectivo') : '',
      'inmueble' => $section === 'historial' ? preg_replace('/\D+/', '', $clean('pp_inmueble')) ?? '' : '',
      'tarea' => $section === 'historial' ? preg_replace('/\D+/', '', $clean('pp_tarea')) ?? '' : '',
      'actor' => $section === 'fondo' && in_array($clean('pp_actor'), self::ACTORES, true) ? $clean('pp_actor') : '',
    ];
    $employee = $mine ? trim(Auth::employeeId()) : ($filters['empleado'] !== '' ? $filters['empleado'] : null);
    $where = ['1=1'];
    $args = [];
    if ($employee !== null) {
      $where[] = 'TRIM(`' . $card . "`) <> '' AND TRIM(`" . $card . '`) IN (SELECT TRIM(`tarjeta_bienvenida`) FROM `' . $this->db->table('jet_cct_club_pph') . '` WHERE TRIM(`id_empleado`) = ?)';
      $args[] = $employee !== '' ? $employee : '__nadie__';
    }
    if ($filters['q'] !== '') {
      $where[] = '(`' . $name . '` LIKE ? OR `' . $card . '` LIKE ?' . ($section === 'premios' ? ' OR `producto` LIKE ?' : '') . ')';
      array_push($args, '%' . $filters['q'] . '%', '%' . $filters['q'] . '%');
      if ($section === 'premios') $args[] = '%' . $filters['q'] . '%';
    }
    if ($filters['desde'] !== '') {
      $where[] = '(`fecha` + 0) >= ?';
      $args[] = (string) strtotime($filters['desde'] . ' 00:00:00');
    }
    if ($filters['hasta'] !== '') {
      $where[] = '(`fecha` + 0) <= ?';
      $args[] = (string) strtotime($filters['hasta'] . ' 23:59:59');
    }
    foreach (['efectivo' => 'efectivo', 'inmueble' => 'id_inmueble', 'tarea' => 'id_ticket'] as $key => $column) {
      if ($filters[$key] !== '') {
        $where[] = 'TRIM(`' . $column . '`) = ?';
        $args[] = $filters[$key];
      }
    }
    // Las pastillas (tipo de punto o protagonista) cuentan con los demás filtros, sin el suyo.
    $pill = ['historial' => ['tipo', 'tipo_punto', self::TIPOS], 'fondo' => ['actor', 'actor', self::ACTORES]][$section] ?? null;
    $base = implode(' AND ', $where);
    $counts = ['' => (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $table . '` WHERE ' . $base, $args)];
    if ($pill !== null) {
      foreach ($pill[2] as $value) {
        $counts[$value] = (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $table . '` WHERE ' . $base . ' AND TRIM(`' . $pill[1] . '`) = ?', [...$args, $value]);
      }
      if ($filters[$pill[0]] !== '') {
        $where[] = 'TRIM(`' . $pill[1] . '`) = ?';
        $args[] = $filters[$pill[0]];
      }
    }
    $sql = implode(' AND ', $where);
    $page = max(1, (int) ($input['pp_pag'] ?? 1));
    $amount = $section === 'premios' ? 'puntos' : 'cantidad';
    $total = (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $table . '` WHERE ' . $sql, $args);
    $sum = (float) $this->db->getVar('SELECT COALESCE(SUM(REPLACE(`' . $amount . "`, ',', '.') + 0), 0) FROM `" . $table . '` WHERE ' . $sql, $args);
    $rows = $this->db->getResults('SELECT * FROM `' . $table . '` WHERE ' . $sql . ' ORDER BY (`fecha` + 0) DESC, `_ID` DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $args);
    return [
      'section' => $section, 'rows' => array_map(fn(array $row): array => $this->row($section, $row), $rows), 'total' => $total, 'sum' => $sum,
      'acumulado' => $section === 'fondo' && !$mine ? $this->accumulated() : null, 'page' => $page, 'per_page' => self::PER_PAGE,
      'filters' => $filters, 'estados' => $counts, 'mine' => $mine, 'team' => $team, 'can_task' => $this->policy->canAct('ver_ticket'),
    ];
  }

  /** Lo acumulado en el fondo (fondo_pph de la configuración de puntos), como lo mostraba la página de WordPress. */
  private function accumulated(): ?float
  {
    try {
      $value = $this->db->getVar('SELECT `fondo_pph` FROM `' . $this->db->table('jet_cct_puntos_pph') . '` ORDER BY `_ID` ASC LIMIT 1');
    } catch (\Throwable) {
      return null;
    }
    $value = str_replace(',', '.', trim((string) $value));
    return is_numeric($value) ? (float) $value : null;
  }

  /** @param array<string,mixed> $row @return array<string,mixed> */
  private function row(string $section, array $row): array
  {
    $text = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
    $number = static fn(string $key): float => is_numeric(str_replace(',', '.', $text($key))) ? (float) str_replace(',', '.', $text($key)) : 0.0;
    $raw = $text('fecha');
    $stamp = ctype_digit($raw) ? (int) $raw : (int) strtotime($raw);
    $out = ['id' => (int) ($row['_ID'] ?? 0), 'fecha' => $stamp > 0 ? date('d/m/Y', $stamp) : ''];
    if ($section === 'historial') {
      return $out + [
        'nombre' => $text('nombre'), 'tarjeta' => $text('tarjeta_pph'), 'tipo' => $text('tipo_punto'), 'cantidad' => $number('cantidad'),
        'efectivo' => $text('efectivo') === 'Si', 'inmueble' => preg_replace('/\D+/', '', $text('id_inmueble')) ?? '', 'tarea' => (int) $text('id_ticket'),
      ];
    }
    if ($section === 'premios') {
      return $out + ['nombre' => $text('nombre'), 'tarjeta' => $text('tarjeta_bienvenida'), 'premio' => $text('producto'), 'cantidad' => (int) $number('cantidad'), 'puntos' => $number('puntos')];
    }
    $name = $text('nombre_aliado');
    $actor = $text('actor');
    return $out + [
      'actor' => $actor, 'cantidad' => $number('cantidad'), 'tarjeta' => $text('tarjeta_pph'), 'nombre' => $name,
      'documento' => $actor === 'Aliado' && $name !== '' ? sprintf(self::FUND_DOCUMENT, rawurlencode($name), (int) ($row['_ID'] ?? 0)) : '',
    ];
  }

  public static function number(float $value): string
  {
    return number_format($value, fmod($value, 1.0) === 0.0 ? 0 : 2, ',', '.');
  }
}
