<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;

/**
 * Promoción › Destacados en portales: la administración de destacados que estaba en el panel de portales. Copia de
 * portales-sucasa backend/app/Services/WordPressHighlightService.php (index, pendingRequests, quotas, updateQuotas) y
 * WordPressHighlightAdminService.php (history, premium, togglePremium, reports, addReport): mantener ambas iguales.
 * Activar una solicitud y liberar están en CommercialHighlights, que también avisa. Diferencia con portales: el límite
 * general 0 significa "sin límite general" (como en Configuración › Inmuebles › Cupos de destacados).
 */
final class CommercialHighlightsAdmin
{
  public const TABS = [
    'pendientes' => ['Por activar', 'pending_actions'],
    'activos' => ['Activos', 'star'],
    'cupos' => ['Cupos por persona', 'group'],
    'historial' => ['Historial', 'history'],
    'premium' => ['Premium', 'workspace_premium'],
  ];
  /** Cargos con cupos de destacados (los mismos de portales-sucasa QUOTA_CARGO_IDS). */
  public const QUOTA_CARGO_IDS = ['13', '14', '12', '11', '1', '6', '9', '10', '17'];
  public const REPORT_TYPES = ['Promoción premium', 'Visita', 'Otras actividades', 'Retoque'];
  public const PAGE_SIZE = 25;
  /** Por activar va por portal, para activarlos seguidos: primero Finca Raíz, que pierde lo que no se usa. */
  private const PENDING_ORDER = "CASE WHEN s.`portal` LIKE 'finca_raiz%' THEN 0 ELSE 1 END, s.`portal`";
  private const YES = ['Si', 'Sí', 'si', 'sí', 'SI', '1', 'true'];

  public function __construct(private Database $db, private ?CommercialHighlights $highlights = null)
  {
    $this->highlights ??= new CommercialHighlights($db);
  }

  /**
   * Filtros de la vista (?dp_tab=…&dp_portal=…). Solo se aceptan valores conocidos.
   * @param array<string,mixed> $input
   * @return array{tab:string,portal:string,funcionario:string,q:string,desde:string,hasta:string,premium:string,page:int}
   */
  public static function filters(array $input): array
  {
    $tab = (string) ($input['dp_tab'] ?? '');
    $portal = (string) ($input['dp_portal'] ?? '');
    $date = static fn(string $value): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
    return [
      'tab' => isset(self::TABS[$tab]) ? $tab : 'pendientes',
      'portal' => isset(CommercialPropertiesRepository::PORTALS[$portal]) ? $portal : '',
      'funcionario' => preg_replace('/[^0-9A-Za-z_-]/', '', (string) ($input['dp_funcionario'] ?? '')) ?? '',
      'q' => mb_substr(trim((string) ($input['dp_q'] ?? '')), 0, 80),
      'desde' => $date(trim((string) ($input['dp_desde'] ?? ''))),
      'hasta' => $date(trim((string) ($input['dp_hasta'] ?? ''))),
      'premium' => in_array($input['dp_premium'] ?? '', ['premium', 'estandar'], true) ? (string) $input['dp_premium'] : '',
      'page' => max(1, (int) ($input['dp_pag'] ?? 1)),
    ];
  }

  /** Conteos de las píldoras de la vista, sin filtros. Si una tabla falta, su conteo queda en 0. @return array<string,int> */
  public function counts(): array
  {
    $counts = array_fill_keys(array_keys(self::TABS), 0);
    $blank = self::filters([]);
    foreach (['pendientes' => fn() => $this->pendingQuery($blank), 'activos' => fn() => $this->activeQuery($blank), 'historial' => fn() => $this->historyQuery($blank), 'premium' => fn() => $this->premiumQuery($blank)] as $tab => $query) {
      try {
        [$from, $args] = $query();
        $counts[$tab] = (int) $this->db->getVar('SELECT COUNT(*) ' . $from, $args);
      } catch (\Throwable) {
        $counts[$tab] = 0;
      }
    }
    try {
      [$from, $args] = $this->employeesQuery('');
      $counts['cupos'] = (int) $this->db->getVar('SELECT COUNT(*) ' . $from, $args);
    } catch (\Throwable) {
      $counts['cupos'] = 0;
    }
    return $counts;
  }

  /** Conteos de la barra de destacados (HighlightsAdminView::sections); vacío para quien no ve la administración. @return array<string,int> */
  public static function teamCounts(Database $db, CommercialAccessPolicy $policy): array
  {
    return $policy->canView('promocion') && $policy->canSubview('promocion', 'destacados_portales') ? (new self($db))->counts() : [];
  }

  /** Personas con cupos, para el filtro por funcionario. @return array<string,string> id_empleado => nombre */
  public function employees(): array
  {
    try {
      [$from, $args] = $this->employeesQuery('');
      $out = [];
      foreach ($this->db->getResults('SELECT f.`id_empleado`, f.`nombre` ' . $from . ' ORDER BY f.`nombre`', $args) as $row) {
        $id = trim((string) ($row['id_empleado'] ?? ''));
        if ($id !== '') {
          $out[$id] = trim((string) ($row['nombre'] ?? '')) ?: $id;
        }
      }
      return $out;
    } catch (\Throwable) {
      return [];
    }
  }

  /**
   * Solicitudes por activar: pendientes cuyo portal aún no está activo en el inmueble, por portal y de la más antigua a la
   * más nueva. publicado: si el inmueble está en ese portal (null si no se sabe); anuncio: su enlace, si el portal lo informa.
   * @param array<string,mixed> $filters
   * @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int}
   */
  public function pending(array $filters): array
  {
    [$from, $args] = $this->pendingQuery($filters);
    $listings = new CommercialPortalListings($this->db);
    return $this->page('SELECT s.*, i.`tipo_inmueble`, i.`tipo_negocio`, i.`ciudad`, i.`barrio`, i.`direccion`, i.`estado` AS inmueble_estado, i.`funcionario` ' . $from, 'ORDER BY ' . self::PENDING_ORDER . ', s.`requested_at` ASC, s.`id` ASC', $from, $args, (int) $filters['page'], static function (array $row) use ($listings): array {
      $row['portal_label'] = (string) (CommercialPropertiesRepository::PORTALS[(string) ($row['portal'] ?? '')]['label'] ?? $row['portal'] ?? '');
      $row['razon_label'] = CommercialHighlights::REASONS[(string) ($row['razon'] ?? '')] ?? (string) ($row['razon'] ?? '');
      $row['publicado'] = $listings->isPublished((string) ($row['codigo_inmueble'] ?? ''), (string) ($row['portal'] ?? ''));
      $row['anuncio'] = $listings->url((string) ($row['codigo_inmueble'] ?? ''), (string) ($row['portal'] ?? ''));
      return $row;
    });
  }

  /**
   * Por activar de cada portal: cuántas, la más antigua y, en los que pierden lo que no se usa (Finca Raíz), hasta cuándo.
   * @return array<string,array{label:string,total:int,desde:string,se_pierde:?int}>
   */
  public function pendingSummary(?int $now = null): array
  {
    [$from, $args] = $this->pendingQuery(self::filters([]));
    $rows = array_column($this->db->getResults('SELECT s.`portal`, COUNT(*) AS total, MIN(s.`requested_at`) AS desde ' . $from . ' GROUP BY s.`portal`', $args), null, 'portal');
    $out = [];
    foreach (array_keys(CommercialPortalListings::SLUGS) as $portal) {
      if (isset($rows[$portal])) {
        $since = strtotime((string) ($rows[$portal]['desde'] ?? ''));
        $out[$portal] = ['label' => (string) CommercialPropertiesRepository::PORTALS[$portal]['label'], 'total' => (int) $rows[$portal]['total'], 'desde' => $since !== false ? date('d/m/Y', $since) : '', 'se_pierde' => str_starts_with($portal, 'finca_raiz_') ? CommercialHighlightPeriod::renewal($portal, $now ?? time()) : null];
      }
    }
    uksort($out, static fn(string $a, string $b): int => [$out[$a]['se_pierde'] === null, $out[$a]['label']] <=> [$out[$b]['se_pierde'] === null, $out[$b]['label']]);
    return $out;
  }

  /**
   * Liberados aquí que siguen destacados en el portal: hay que quitarlos allá y confirmarlo para que vuelva el cupo.
   * @return list<array<string,mixed>>
   */
  public function toRemove(): array
  {
    $inmuebles = $this->db->table('jet_cct_inmuebles');
    return array_map(static function (array $row): array {
      $row['portal_label'] = (string) (CommercialPropertiesRepository::PORTALS[(string) $row['portal']]['label'] ?? $row['portal']);
      return $row;
    }, $this->db->getResults('SELECT s.*, i.`tipo_inmueble`, i.`tipo_negocio`, i.`ciudad`, i.`barrio`, i.`direccion`, i.`estado` AS inmueble_estado FROM `' . $this->db->table('skc_destacado_solicitudes') . "` s LEFT JOIN `{$inmuebles}` i ON " . CommercialHighlights::onePropertySql($inmuebles)
      . ' WHERE s.`estado` = ? AND ' . CommercialHighlights::publicSql() . ' ORDER BY s.`requested_at`, s.`id`', [CommercialHighlights::TO_REMOVE]));
  }

  /** Conteos del menú: por activar y activos de todo el equipo. @return array<string,int> */
  public function menuCounts(): array
  {
    $out = [];
    foreach (['destacados.por_activar' => fn() => $this->pendingQuery(self::filters([])), 'destacados.activos' => fn() => $this->activeQuery(self::filters([]))] as $key => $query) {
      try {
        [$from, $args] = $query();
        $out[$key] = (int) $this->db->getVar('SELECT COUNT(*) ' . $from, $args);
      } catch (\Throwable) {
        // Sin sus tablas, el menú sale sin ese conteo.
      }
    }
    return $out;
  }

  /**
   * Inmuebles públicos con algún destacado activo, con sus portales y de quién es cada cupo.
   * @param array<string,mixed> $filters
   * @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int}
   */
  public function active(array $filters): array
  {
    [$from, $args] = $this->activeQuery($filters);
    $columns = implode(', ', array_map(static fn(array $info): string => 'i.`' . $info['property_column'] . '`', CommercialPropertiesRepository::PORTALS));
    $result = $this->page("SELECT i.`_ID`, i.`codigo`, i.`tipo_inmueble`, i.`tipo_negocio`, i.`ciudad`, i.`barrio`, i.`direccion`, i.`funcionario`, i.`id_funcionario`, i.`fecha_destacado`, i.`destacado`, {$columns} " . $from, 'ORDER BY i.`fecha_destacado` DESC, i.`_ID` DESC', $from, $args, (int) $filters['page']);
    $codes = array_values(array_filter(array_map(static fn(array $row): string => trim((string) ($row['codigo'] ?? '')), $result['rows'])));
    $history = [];
    if ($codes !== []) {
      try {
        foreach ($this->db->getResults('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles_destacados') . '` WHERE `id_inmueble` IN (' . implode(',', array_fill(0, count($codes), '?')) . ') ORDER BY `_ID` DESC', $codes) as $row) {
          $history[(string) $row['id_inmueble']][] = $row;
        }
      } catch (\Throwable) {
        $history = [];
      }
    }
    foreach ($result['rows'] as $index => $row) {
      $code = trim((string) ($row['codigo'] ?? ''));
      $rows = $history[$code] ?? [];
      $portals = [];
      foreach (CommercialPropertiesRepository::PORTALS as $key => $info) {
        if (!CommercialPropertiesRepository::isAffirmative($row[$info['property_column']] ?? '')) {
          continue;
        }
        $holder = '';
        $since = (int) ($row['fecha_destacado'] ?? 0);
        foreach ($rows as $entry) {
          if (CommercialPropertiesRepository::isAffirmative($entry[$info['history_column']] ?? '')) {
            $holder = trim((string) ($entry['empleado'] ?? ''));
            $since = (int) ($entry['fecha'] ?? 0) ?: $since;
            break;
          }
        }
        $portals[] = ['key' => $key, 'label' => (string) $info['label'], 'holder' => $holder !== '' ? $holder : trim((string) ($row['funcionario'] ?? '')), 'hasta' => $since > 0 ? CommercialHighlightPeriod::expiresAt($key, $since) : null];
      }
      $latest = $rows[0] ?? [];
      $result['rows'][$index]['portals'] = $portals;
      $result['rows'][$index]['razon'] = trim((string) ($latest['observacion_destacado'] ?? ''));
      $result['rows'][$index]['veces'] = (int) ($latest['veces_destacado'] ?? 0);
    }
    return $result;
  }

  /**
   * Cupos por persona y resumen por portal (límite general, asignados, en uso, pendientes y sin repartir).
   * @param array<string,mixed> $filters
   * @return array{employees:list<array<string,mixed>>,portals:array<string,array<string,mixed>>}
   */
  public function quotaBoard(array $filters): array
  {
    [$from, $args] = $this->employeesQuery((string) $filters['q']);
    $keys = array_keys(CommercialPropertiesRepository::PORTALS);
    $people = $this->db->getResults('SELECT f.`_ID`, f.`id_empleado`, f.`nombre`, f.`rol`, f.`gestion`, ' . implode(', ', array_map(static fn(string $key): string => "f.`{$key}`", $keys)) . ' ' . $from
      . " ORDER BY CASE WHEN f.`rol` = 'Servicio al cliente' THEN 0 ELSE 1 END, f.`nombre`", $args);
    [$used, $pending] = $this->usage();
    $limits = $this->highlights->limits();
    [$allFrom, $allArgs] = $this->employeesQuery('');
    $assignedTotals = $availableTotals = $overTotals = array_fill_keys($keys, 0);
    foreach ($this->db->getResults('SELECT f.`id_empleado`, ' . implode(', ', array_map(static fn(string $key): string => "f.`{$key}`", $keys)) . ' ' . $allFrom, $allArgs) as $row) {
      $rowId = trim((string) ($row['id_empleado'] ?? ''));
      foreach ($keys as $key) {
        $rowAssigned = max(0, (int) ($row[$key] ?? 0));
        $rowInUse = (int) ($used[$key][$rowId] ?? 0) + (int) ($pending[$key][$rowId] ?? 0);
        $assignedTotals[$key] += $rowAssigned;
        $availableTotals[$key] += max(0, $rowAssigned - $rowInUse);
        $overTotals[$key] += max(0, $rowInUse - $rowAssigned);
      }
    }
    $employees = [];
    foreach ($people as $person) {
      $id = trim((string) ($person['id_empleado'] ?? ''));
      $portals = [];
      $totals = ['assigned' => 0, 'used' => 0, 'pending' => 0, 'available' => 0];
      foreach (CommercialPropertiesRepository::PORTALS as $key => $info) {
        $assigned = max(0, (int) ($person[$key] ?? 0));
        $u = (int) ($used[$key][$id] ?? 0);
        $p = (int) ($pending[$key][$id] ?? 0);
        $portals[$key] = ['label' => (string) $info['label'], 'assigned' => $assigned, 'used' => $u, 'pending' => $p, 'available' => max(0, $assigned - $u - $p), 'over' => max(0, $u + $p - $assigned)];
        foreach (['assigned', 'used', 'pending', 'available'] as $field) {
          $totals[$field] += $portals[$key][$field];
        }
      }
      $employees[] = ['id_empleado' => $id, 'nombre' => trim((string) ($person['nombre'] ?? '')), 'rol' => trim((string) ($person['rol'] ?? '')), 'gestion' => trim((string) ($person['gestion'] ?? '')), 'portals' => $portals, 'totals' => $totals];
    }
    $summary = [];
    $free = $this->highlights->portalFree();
    foreach (CommercialPropertiesRepository::PORTALS as $key => $info) {
      $summary[$key] = [
        'portal_free' => $free[$key] ?? null,
        'label' => (string) $info['label'],
        'limit' => (int) ($limits[$key] ?? 0),
        'assigned' => $assignedTotals[$key],
        'used' => array_sum($used[$key] ?? []),
        'pending' => array_sum($pending[$key] ?? []),
        'unassigned' => ($limits[$key] ?? 0) > 0 ? max(0, (int) $limits[$key] - $assignedTotals[$key]) : null,
        'available' => $availableTotals[$key],
        'over' => $overTotals[$key],
      ];
    }
    return ['employees' => $employees, 'portals' => $summary];
  }

  /**
   * Cambia los cupos de una persona. Con límite general, la suma de cupos asignados del portal no puede pasarlo.
   * @param array<string,mixed> $values portal => cupos
   */
  public function updateQuotas(string $employeeId, array $values): string
  {
    $employeeId = trim($employeeId);
    [$from, $args] = $this->employeesQuery('');
    $keys = array_keys(CommercialPropertiesRepository::PORTALS);
    $person = $employeeId !== '' ? $this->db->getRow('SELECT f.`_ID`, f.`nombre`, ' . implode(', ', array_map(static fn(string $key): string => "f.`{$key}`", $keys)) . ' ' . $from . ' AND TRIM(f.`id_empleado`) = ? LIMIT 1', array_merge($args, [$employeeId])) : null;
    if ($person === null) {
      throw new \InvalidArgumentException('No se encontró la persona activa con cupos de destacados.');
    }
    $limits = $this->highlights->limits();
    $board = $this->quotaBoard(['q' => '']);
    $update = [];
    foreach (CommercialPropertiesRepository::PORTALS as $key => $info) {
      if (!array_key_exists($key, $values)) {
        continue;
      }
      $raw = trim((string) $values[$key]);
      if ($raw === '' || !ctype_digit($raw) || (int) $raw > 10000) {
        throw new \InvalidArgumentException('Los cupos de ' . $info['label'] . ' deben ser un número entre 0 y 10000.');
      }
      $value = (int) $raw;
      $projected = $board['portals'][$key]['assigned'] - max(0, (int) ($person[$key] ?? 0)) + $value;
      if (($limits[$key] ?? 0) > 0 && $projected > $limits[$key]) {
        throw new \InvalidArgumentException($info['label'] . ' pasa el límite general: quedarían ' . $projected . ' de ' . $limits[$key] . ' cupos asignados.');
      }
      $update[$key] = $value;
    }
    if ($update === []) {
      throw new \InvalidArgumentException('No hay cupos para guardar.');
    }
    $this->db->update($this->db->table('jet_cct_funcionarios'), $update, ['_ID' => (int) $person['_ID']]);
    return 'Cupos de ' . (trim((string) ($person['nombre'] ?? '')) ?: 'la persona') . ' guardados.';
  }

  /**
   * Historial de destacados (wp_jet_cct_inmuebles_destacados), del más reciente al más antiguo.
   * @param array<string,mixed> $filters
   * @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int}
   */
  public function history(array $filters): array
  {
    [$from, $args] = $this->historyQuery($filters);
    return $this->page('SELECT d.*, i.`tipo_inmueble`, i.`tipo_negocio`, i.`ciudad`, i.`barrio`, i.`estado` AS inmueble_estado ' . $from, 'ORDER BY d.`fecha` DESC, d.`_ID` DESC', $from, $args, (int) $filters['page'], static function (array $row): array {
      $row['portals'] = [];
      foreach (CommercialPropertiesRepository::PORTALS as $info) {
        if (CommercialPropertiesRepository::isAffirmative($row[$info['history_column']] ?? '')) {
          $row['portals'][] = (string) $info['label'];
        }
      }
      return $row;
    });
  }

  /**
   * Inmuebles públicos de estratos 4, 5 y 6 que pueden ser Premium, con su estado y cuántos reportes tienen.
   * @param array<string,mixed> $filters
   * @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int}
   */
  public function premium(array $filters): array
  {
    [$from, $args] = $this->premiumQuery($filters);
    $result = $this->page('SELECT i.`_ID`, i.`codigo`, i.`tipo_inmueble`, i.`tipo_negocio`, i.`ciudad`, i.`barrio`, i.`estrato`, i.`promocion_premium`, i.`funcionario` ' . $from, 'ORDER BY i.`_ID` DESC', $from, $args, (int) $filters['page']);
    $codes = array_values(array_filter(array_map(static fn(array $row): string => trim((string) ($row['codigo'] ?? '')), $result['rows'])));
    $counts = [];
    if ($codes !== []) {
      try {
        foreach ($this->db->getResults('SELECT `id_inmueble`, COUNT(*) AS total FROM `' . $this->db->table('jet_cct_reportes_comerciales') . '` WHERE `id_inmueble` IN (' . implode(',', array_fill(0, count($codes), '?')) . ') GROUP BY `id_inmueble`', $codes) as $row) {
          $counts[(string) $row['id_inmueble']] = (int) $row['total'];
        }
      } catch (\Throwable) {
        $counts = [];
      }
    }
    foreach ($result['rows'] as $index => $row) {
      $result['rows'][$index]['es_premium'] = CommercialPropertiesRepository::isAffirmative($row['promocion_premium'] ?? '');
      $result['rows'][$index]['reportes'] = $counts[trim((string) ($row['codigo'] ?? ''))] ?? 0;
    }
    return $result;
  }

  /** Marca o retira Premium: el inmueble y su publicación en la web (meta inmueble-premium), con historial. */
  public function togglePremium(string $code, bool $enabled, string $actorId, string $actorName): string
  {
    $property = $this->property($code);
    if ($property === null || trim((string) ($property['estado'] ?? '')) !== 'Publico') {
      throw new \InvalidArgumentException('No se encontró un inmueble público con ese código.');
    }
    if ($enabled && !in_array(trim((string) ($property['estrato'] ?? '')), ['4', '5', '6'], true)) {
      throw new \InvalidArgumentException('Solo los inmuebles públicos de estratos 4, 5 y 6 pueden ser Premium.');
    }
    $propCode = trim((string) ($property['codigo'] ?? ''));
    if (!ctype_digit($propCode)) {
      throw new \InvalidArgumentException('El inmueble no tiene un código válido para actualizar la web.');
    }
    try {
      $post = (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('posts') . "` WHERE `ID` = ? AND `post_type` = 'inmuebles'", [(int) $propCode]);
    } catch (\Throwable) {
      $post = 0;
    }
    if ($post === 0) {
      throw new \InvalidArgumentException('No se encontró la publicación del inmueble en la web.');
    }
    $value = $enabled ? 'Si' : 'No';
    $meta = $this->db->table('postmeta');
    $pdo = $this->db->pdo();
    $own = !$pdo->inTransaction();
    if ($own) {
      $pdo->beginTransaction();
    }
    try {
      $this->db->update($this->db->table('jet_cct_inmuebles'), ['promocion_premium' => $value], ['_ID' => (int) $property['_ID']]);
      $metaId = (int) $this->db->getVar("SELECT `meta_id` FROM `{$meta}` WHERE `post_id` = ? AND `meta_key` = 'inmueble-premium' ORDER BY `meta_id` LIMIT 1", [(int) $propCode]);
      if ($metaId > 0) {
        $this->db->update($meta, ['meta_value' => $value], ['meta_id' => $metaId]);
      } else {
        $this->db->insert($meta, ['post_id' => (int) $propCode, 'meta_key' => 'inmueble-premium', 'meta_value' => $value]);
      }
      $this->propertyHistory($propCode, $actorId, $actorName, 'Promoción premium', $enabled ? 'El inmueble fue marcado para promoción premium.' : 'El inmueble fue retirado de la promoción premium.', time());
      if ($own) {
        $pdo->commit();
      }
    } catch (\Throwable $error) {
      if ($own) {
        $pdo->rollBack();
      }
      throw $error;
    }
    return $enabled ? 'Inmueble #' . $propCode . ' marcado como Premium.' : 'Inmueble #' . $propCode . ' retirado de Premium.';
  }

  /**
   * Reportes de actividad de un inmueble Premium (wp_jet_cct_reportes_comerciales), los 100 más recientes.
   * @return array{codigo:string,es_premium:bool,rows:list<array<string,mixed>>,visitas:int,tipos:list<string>}
   */
  public function reports(string $code): array
  {
    $property = $this->property($code);
    if ($property === null) {
      throw new \InvalidArgumentException('No se encontró el inmueble.');
    }
    $propCode = trim((string) ($property['codigo'] ?? '')) ?: (string) $property['_ID'];
    $rows = [];
    try {
      $rows = $this->db->getResults('SELECT `_ID`, `fecha`, `tipo_reporte`, `observacion`, `funcionario`, `cct_created` FROM `' . $this->db->table('jet_cct_reportes_comerciales') . '` WHERE `id_inmueble` = ? ORDER BY `cct_created` DESC, `_ID` DESC LIMIT 100', [$propCode]);
    } catch (\Throwable) {
      $rows = [];
    }
    $rows = array_map(static function (array $row): array {
      $date = is_numeric($row['fecha'] ?? null) ? date('Y-m-d', (int) $row['fecha']) : substr((string) ($row['fecha'] ?? ''), 0, 10);
      return ['id' => (int) ($row['_ID'] ?? 0), 'fecha' => $date, 'tipo' => (string) ($row['tipo_reporte'] ?? ''), 'observacion' => (string) ($row['observacion'] ?? ''), 'funcionario' => (string) ($row['funcionario'] ?? '')];
    }, $rows);
    return [
      'codigo' => $propCode,
      'es_premium' => CommercialPropertiesRepository::isAffirmative($property['promocion_premium'] ?? ''),
      'rows' => $rows,
      'visitas' => count(array_filter($rows, static fn(array $row): bool => mb_strtolower(trim($row['tipo'])) === 'visita')),
      'tipos' => self::REPORT_TYPES,
    ];
  }

  /** Registra un reporte de actividad de un inmueble Premium público y lo deja en el historial del inmueble. */
  public function addReport(string $code, string $type, string $observation, string $date, string $actorId, string $actorName): string
  {
    if (!in_array($type, self::REPORT_TYPES, true)) {
      throw new \InvalidArgumentException('Elige un tipo de reporte válido.');
    }
    $observation = trim($observation);
    $length = mb_strlen($observation);
    if ($length < 10 || $length > 3000) {
      throw new \InvalidArgumentException('La observación debe tener entre 10 y 3.000 caracteres.');
    }
    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if ($day === false || $day->format('Y-m-d') !== $date) {
      throw new \InvalidArgumentException('Elige una fecha válida.');
    }
    $property = $this->property($code);
    if ($property === null || trim((string) ($property['estado'] ?? '')) !== 'Publico' || !CommercialPropertiesRepository::isAffirmative($property['promocion_premium'] ?? '')) {
      throw new \InvalidArgumentException('Solo se registran reportes de un inmueble Premium público.');
    }
    $propCode = trim((string) ($property['codigo'] ?? '')) ?: (string) $property['_ID'];
    $timestamp = $day->setTime(12, 0)->getTimestamp();
    $this->db->insert($this->db->table('jet_cct_reportes_comerciales'), [
      'cct_status' => 'publish',
      'id_inmueble' => $propCode,
      'fecha' => $timestamp,
      'tipo_reporte' => $type,
      'observacion' => $observation,
      'valor' => 0,
      'funcionario' => $actorName,
      'id_empleado' => $actorId,
      'cct_author_id' => $actorId,
      'cct_created' => date('Y-m-d H:i:s'),
    ]);
    $this->propertyHistory($propCode, $actorId, $actorName, $type, $observation, $timestamp);
    return 'Reporte registrado y agregado al historial del inmueble #' . $propCode . '.';
  }

  // ── Consultas ───────────────────────────────────────────────────────────

  /** @param array<string,mixed> $filters @return array{0:string,1:list<mixed>} */
  private function pendingQuery(array $filters): array
  {
    $inactive = [];
    foreach (CommercialPropertiesRepository::PORTALS as $key => $info) {
      $inactive[] = "(s.`portal` = '{$key}' AND COALESCE(i.`{$info['property_column']}`, 'No') <> 'Si')";
    }
    // Las de inmuebles que ya no están públicos no se pueden activar: se cancelan solas (CommercialHighlights::cancelNonPublic).
    $where = ["s.`estado` = 'pendiente'", '(' . implode(' OR ', $inactive) . ')', CommercialHighlights::publicSql()];
    $args = [];
    if ($filters['portal'] !== '') {
      $where[] = 's.`portal` = ?';
      $args[] = $filters['portal'];
    }
    if ($filters['funcionario'] !== '') {
      $where[] = 'TRIM(s.`solicitado_por_id`) = ?';
      $args[] = $filters['funcionario'];
    }
    if ($filters['q'] !== '') {
      $where[] = '(s.`codigo_inmueble` LIKE ? OR s.`solicitado_por_nombre` LIKE ? OR i.`barrio` LIKE ? OR i.`ciudad` LIKE ? OR i.`tipo_inmueble` LIKE ?)';
      array_push($args, ...array_fill(0, 5, '%' . $filters['q'] . '%'));
    }
    return ['FROM `' . $this->db->table('skc_destacado_solicitudes') . '` s LEFT JOIN `' . $this->db->table('jet_cct_inmuebles') . '` i ON ' . CommercialHighlights::onePropertySql($this->db->table('jet_cct_inmuebles')) . ' WHERE ' . implode(' AND ', $where), $args];
  }

  /** @param array<string,mixed> $filters @return array{0:string,1:list<mixed>} */
  private function activeQuery(array $filters): array
  {
    $any = ["i.`destacado` = 'Si'"];
    foreach (CommercialPropertiesRepository::PORTALS as $info) {
      $any[] = "i.`{$info['property_column']}` = 'Si'";
    }
    $where = ["TRIM(i.`estado`) = 'Publico'", '(' . implode(' OR ', $any) . ')'];
    $args = [];
    if ($filters['portal'] !== '') {
      $where[] = 'i.`' . CommercialPropertiesRepository::PORTALS[$filters['portal']]['property_column'] . "` = 'Si'";
    }
    if ($filters['funcionario'] !== '') {
      $where[] = 'TRIM(i.`id_funcionario`) = ?';
      $args[] = $filters['funcionario'];
    }
    if ($filters['q'] !== '') {
      $where[] = '(i.`codigo` LIKE ? OR i.`barrio` LIKE ? OR i.`ciudad` LIKE ? OR i.`tipo_inmueble` LIKE ? OR i.`funcionario` LIKE ?)';
      array_push($args, ...array_fill(0, 5, '%' . $filters['q'] . '%'));
    }
    return ['FROM `' . $this->db->table('jet_cct_inmuebles') . '` i WHERE ' . implode(' AND ', $where), $args];
  }

  /** @param array<string,mixed> $filters @return array{0:string,1:list<mixed>} */
  private function historyQuery(array $filters): array
  {
    $any = [];
    foreach (CommercialPropertiesRepository::PORTALS as $info) {
      $any[] = "d.`{$info['history_column']}` = 'Si'";
    }
    $where = ['(' . implode(' OR ', $any) . ')'];
    $args = [];
    if ($filters['portal'] !== '') {
      $where[] = 'd.`' . CommercialPropertiesRepository::PORTALS[$filters['portal']]['history_column'] . "` = 'Si'";
    }
    if ($filters['funcionario'] !== '') {
      $where[] = 'TRIM(d.`id_empleado`) = ?';
      $args[] = $filters['funcionario'];
    }
    if ($filters['q'] !== '') {
      $where[] = '(d.`id_inmueble` LIKE ? OR d.`empleado` LIKE ? OR i.`barrio` LIKE ? OR i.`ciudad` LIKE ?)';
      array_push($args, ...array_fill(0, 4, '%' . $filters['q'] . '%'));
    }
    if ($filters['desde'] !== '') {
      $where[] = 'd.`fecha` >= ?';
      $args[] = (int) strtotime($filters['desde'] . ' 00:00:00');
    }
    if ($filters['hasta'] !== '') {
      $where[] = 'd.`fecha` <= ?';
      $args[] = (int) strtotime($filters['hasta'] . ' 23:59:59');
    }
    return ['FROM `' . $this->db->table('jet_cct_inmuebles_destacados') . '` d LEFT JOIN `' . $this->db->table('jet_cct_inmuebles') . '` i ON i.`codigo` = d.`id_inmueble` WHERE ' . implode(' AND ', $where), $args];
  }

  /** @param array<string,mixed> $filters @return array{0:string,1:list<mixed>} */
  private function premiumQuery(array $filters): array
  {
    $where = ["TRIM(i.`estado`) = 'Publico'", "TRIM(i.`estrato`) IN ('4', '5', '6')"];
    $args = [];
    $yes = implode(', ', array_map(static fn(string $value): string => "'{$value}'", self::YES));
    if ($filters['premium'] === 'premium') {
      $where[] = "TRIM(COALESCE(i.`promocion_premium`, '')) IN ({$yes})";
    } elseif ($filters['premium'] === 'estandar') {
      $where[] = "TRIM(COALESCE(i.`promocion_premium`, '')) NOT IN ({$yes})";
    }
    if ($filters['q'] !== '') {
      $where[] = '(i.`codigo` LIKE ? OR i.`barrio` LIKE ? OR i.`ciudad` LIKE ? OR i.`funcionario` LIKE ?)';
      array_push($args, ...array_fill(0, 4, '%' . $filters['q'] . '%'));
    }
    return ['FROM `' . $this->db->table('jet_cct_inmuebles') . '` i WHERE ' . implode(' AND ', $where), $args];
  }

  /** @return array{0:string,1:list<mixed>} */
  private function employeesQuery(string $search): array
  {
    $where = ["f.`activo` = 'Si'", 'TRIM(f.`id_cargo`) IN (' . implode(',', array_fill(0, count(self::QUOTA_CARGO_IDS), '?')) . ')'];
    $args = self::QUOTA_CARGO_IDS;
    if ($search !== '') {
      $where[] = '(f.`nombre` LIKE ? OR f.`id_empleado` LIKE ? OR f.`rol` LIKE ? OR f.`gestion` LIKE ?)';
      array_push($args, ...array_fill(0, 4, '%' . $search . '%'));
    }
    return ['FROM `' . $this->db->table('jet_cct_funcionarios') . '` f WHERE ' . implode(' AND ', $where), $args];
  }

  /**
   * Usados (por quien tiene el cupo) y pendientes (por quien pidió) de cada portal, para todas las personas a la vez.
   * @return array{0:array<string,array<string,int>>,1:array<string,array<string,int>>}
   */
  private function usage(): array
  {
    $inmuebles = $this->db->table('jet_cct_inmuebles');
    $history = $this->db->table('jet_cct_inmuebles_destacados');
    $requests = $this->db->table('skc_destacado_solicitudes');
    $used = $pending = [];
    foreach (CommercialPropertiesRepository::PORTALS as $key => $info) {
      $used[$key] = $pending[$key] = [];
      $start = CommercialHighlightPeriod::start($key, time());
      try {
        // Con cupos por mes cuenta lo activado desde la renovación, aunque ya haya terminado (CommercialHighlights::usedBy).
        $rows = $start !== null ? $this->db->getResults("SELECT TRIM(`id_empleado`) AS holder, COUNT(*) AS total FROM `{$history}` WHERE `{$info['history_column']}` = 'Si' AND `fecha` >= ? GROUP BY TRIM(`id_empleado`)", [$start]) : $this->db->getResults(
          "SELECT COALESCE(NULLIF(TRIM(d.`id_empleado`), ''), NULLIF(TRIM(i.`id_funcionario`), '')) AS holder, COUNT(DISTINCT i.`codigo`) AS total FROM `{$inmuebles}` i
             LEFT JOIN (SELECT `id_inmueble`, MAX(`_ID`) AS latest_id FROM `{$history}` WHERE `{$info['history_column']}` = 'Si' GROUP BY `id_inmueble`) m ON m.`id_inmueble` = i.`codigo`
             LEFT JOIN `{$history}` d ON d.`_ID` = m.latest_id
            WHERE TRIM(i.`estado`) = 'Publico' AND i.`{$info['property_column']}` = 'Si'
            GROUP BY COALESCE(NULLIF(TRIM(d.`id_empleado`), ''), NULLIF(TRIM(i.`id_funcionario`), ''))"
        );
      } catch (\Throwable) {
        $rows = $this->db->getResults("SELECT TRIM(`id_funcionario`) AS holder, COUNT(DISTINCT `codigo`) AS total FROM `{$inmuebles}` WHERE TRIM(`estado`) = 'Publico' AND `{$info['property_column']}` = 'Si' GROUP BY TRIM(`id_funcionario`)");
      }
      foreach ($rows as $row) {
        $used[$key][(string) ($row['holder'] ?? '')] = (int) $row['total'];
      }
      foreach ($this->db->getResults("SELECT TRIM(s.`solicitado_por_id`) AS holder, COUNT(*) AS total FROM `{$requests}` s LEFT JOIN `{$inmuebles}` i ON " . CommercialHighlights::onePropertySql($inmuebles) . "
          WHERE s.`portal` = ? AND s.`estado` = 'pendiente' AND COALESCE(i.`{$info['property_column']}`, 'No') <> 'Si' AND " . CommercialHighlights::publicSql() . ' GROUP BY TRIM(s.`solicitado_por_id`)', [$key]) as $row) {
        $pending[$key][(string) ($row['holder'] ?? '')] = (int) $row['total'];
      }
    }
    // Lo liberado que sigue en el portal todavía usa el cupo (CommercialHighlights::usedBy).
    foreach ($this->toRemove() as $row) {
      $holder = trim((string) $row['solicitado_por_id']);
      $used[(string) $row['portal']][$holder] = ($used[(string) $row['portal']][$holder] ?? 0) + 1;
    }
    return [$used, $pending];
  }

  /**
   * Una página de resultados (los enteros de LIMIT van escritos: con preparaciones emuladas irían entre comillas).
   * @param list<mixed> $args
   * @param (callable(array<string,mixed>):array<string,mixed>)|null $map
   * @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int}
   */
  private function page(string $select, string $order, string $from, array $args, int $page, ?callable $map = null): array
  {
    $total = (int) $this->db->getVar('SELECT COUNT(*) ' . $from, $args);
    $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
    $page = min(max(1, $page), $pages);
    $rows = $total > 0 ? $this->db->getResults($select . ' ' . $order . ' LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . (($page - 1) * self::PAGE_SIZE), $args) : [];
    return ['rows' => $map !== null ? array_map($map, $rows) : $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
  }

  /** @return array<string,mixed>|null */
  private function property(string $code): ?array
  {
    $code = trim($code);
    if ($code === '') {
      return null;
    }
    return $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE `codigo` = ? OR `_ID` = ? LIMIT 1', [$code, ctype_digit($code) ? (int) $code : 0]);
  }

  private function propertyHistory(string $code, string $employeeId, string $employeeName, string $type, string $observation, int $timestamp): void
  {
    $now = date('Y-m-d H:i:s');
    $this->db->insert($this->db->table('jet_cct_historial_del_inmueble'), [
      'fecha' => $timestamp,
      'id_inmueble' => $code,
      'id_empleado' => $employeeId,
      'funcionario' => $employeeName,
      'tipo_reporte' => $type,
      'observacion' => $observation,
      'cct_author_id' => $employeeId,
      'cct_created' => $now,
      'cct_modified' => $now,
    ]);
  }
}
