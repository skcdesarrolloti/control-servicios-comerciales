<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Auth;
use SCM\Core\Database;

final class CommercialPropertiesRepository
{
  public const STATUSES_PUBLIC = [
    'Publico',
    'Publicado',
  ];

  public const STATUSES_PENDING = [
    'En borrador',
    'Borrador',
    'Por publicar',
    'Pendiente por publicar',
    'Pendiente',
  ];

  public const STATUSES_NON_PUBLIC = [
    'Arrendado',
    'Vendido',
    'Desistido',
    'Ocupado',
    'En cierre',
    'Vetado',
    'No publicar',
    'En proceso de cierre',
  ];

  /** Un inmueble destacado en cualquier portal: la misma condición para la vista y para su conteo. */
  private const FEATURED_SQL = "(i.`destacado` = 'Si' OR i.`promocion_premium` = 'Si' OR i.`mercado_libre_destacado` = 'Si' OR i.`ciencuadras_destacado` = 'Si' OR i.`ciencuadras_ascendido` = 'Si' OR i.`finca_raiz_silver` = 'Si' OR i.`finca_raiz_gold` = 'Si' OR i.`finca_raiz_black` = 'Si' OR i.`proppit_promocionado` = 'Si')";

  public const PORTALS = [
    'mercado_libre_destacados' => [
      'label' => 'Mercado Libre',
      'property_column' => 'mercado_libre_destacado',
      'history_column' => 'mercado_libre_destacados',
    ],
    'proppit_promocionados' => [
      'label' => 'Proppit · Superdestacado',
      'property_column' => 'proppit_promocionado',
      'history_column' => 'proppit_promocionados',
    ],
    'ciencuadras_ascendidos' => [
      'label' => 'Ciencuadras · Ascendido',
      'property_column' => 'ciencuadras_ascendido',
      'history_column' => 'ciencuadras_ascendidos',
    ],
    'ciencuadras_destacados' => [
      'label' => 'Ciencuadras · Destacado',
      'property_column' => 'ciencuadras_destacado',
      'history_column' => 'ciencuadras_destacados',
    ],
    'finca_raiz_silver' => [
      'label' => 'Finca Raíz · Asciende tu anuncio',
      'property_column' => 'finca_raiz_silver',
      'history_column' => 'finca_raiz_silver',
    ],
    'finca_raiz_gold' => [
      'label' => 'Finca Raíz · Destacado Gold',
      'property_column' => 'finca_raiz_gold',
      'history_column' => 'finca_raiz_gold',
    ],
    'finca_raiz_black' => [
      'label' => 'Finca Raíz · Destacado Black',
      'property_column' => 'finca_raiz_black',
      'history_column' => 'finca_raiz_black',
    ],
  ];

  /**
   * Estudio de aseguradora cuyo negocio se desistió con este inmueble (CommercialStudiesService::desist, igual que el
   * ClosingSheetDesist del panel inmobiliario): contrato desistido o, si fue cambio de inmueble, estudio que volvió a
   * esperar respuesta con su razón. Un estudio desistido antes de aprobarse no cuenta: ese inmueble no cambió.
   */
  private const DESISTED_STUDY_SQL = "LOWER(TRIM(COALESCE(e.`estado_contrato`, ''))) = 'desistido'"
    . " OR (TRIM(COALESCE(e.`estado`, '')) <> 'Desistido' AND TRIM(COALESCE(e.`razon_desistido`, '')) <> '')";

  /**
   * Código adelantado: código reservado (desde la tarea o con el formulario de WordPress) que sigue en borrador sin la
   * información del inmueble (sin tipo de inmueble, como CommercialPropertyEntryService::isEntered). Al completarlo deja
   * de serlo y queda como un borrador más.
   */
  public const ADVANCE_SQL = "(TRIM(COALESCE(i.`estado`, '')) IN ('En borrador', 'Codigo adelantado', 'Código adelantado') AND TRIM(COALESCE(i.`tipo_inmueble`, '')) = '')";

  /** Píldora de Mis inmuebles y Todos los inmuebles para los códigos adelantados (no es un estado del inmueble). */
  public const ADVANCE_STATE = 'Adelantados';

  /**
   * Píldora de Mis inmuebles y Todos los inmuebles para los borradores con precio por m² atípico en revisión o enviados
   * a actualizar (no es un estado del inmueble: siguen también en En borrador).
   */
  public const ATYPICAL_STATE = 'Precio atípico';

  /** Opciones de "Ordenar por" en los listados de inmuebles; '' es el orden de siempre (destacados primero). */
  public const SORTS = [
    '' => 'Destacados primero',
    'recientes' => 'Más recientes',
    'actualizado_desc' => 'Más actualizados primero',
    'vencidos' => 'Vencidos primero',
    'codigo_desc' => 'Código: mayor a menor',
    'codigo_asc' => 'Código: menor a mayor',
    'precio_asc' => 'Precio: menor a mayor',
    'precio_desc' => 'Precio: mayor a menor',
  ];

  /**
   * Negocio desistido: inmuebles que volvieron a borrador porque se desistió el negocio de su estudio y siguen sin
   * publicarse (al publicarlos salen de la lista).
   */
  private function desistedSql(): string
  {
    $studies = $this->db->table('jet_cct_estudios_aseguradoras');
    $pending = implode(',', array_map(static fn(string $state): string => "'" . str_replace("'", "''", $state) . "'", self::STATUSES_PENDING));
    return "(TRIM(i.`estado`) IN ({$pending}) AND EXISTS (SELECT 1 FROM `{$studies}` e WHERE TRIM(CAST(e.`id_inmueble` AS CHAR)) = TRIM(CAST(i.`codigo` AS CHAR)) AND (" . self::DESISTED_STUDY_SQL . ')))';
  }

  /**
   * Si el inmueble está en Negocio desistido (volvió a borrador porque se desistió el negocio de su estudio y no se ha
   * publicado): esos borradores también se despublican (Arrendado, Vendido, Desistido…) si el propietario ya no sigue.
   */
  public function isDesistedDraft(string $code): bool
  {
    $code = trim($code);
    if (!ctype_digit($code)) return false;
    try {
      return (bool) $this->db->getVar('SELECT 1 FROM `' . $this->db->table('jet_cct_inmuebles') . '` i WHERE TRIM(CAST(i.`codigo` AS CHAR)) = ? AND ' . $this->desistedSql() . ' LIMIT 1', [$code]);
    } catch (\Throwable $error) {
      error_log('[commercial-properties] No se pudo revisar si el #' . $code . ' es negocio desistido: ' . $error->getMessage());
      return false;
    }
  }

  /** Vistas con inmuebles públicos: en ellas aplica el plazo de actualización (filtro y estado). */
  public const UPDATE_VIEWS = ['publicos', 'destacados', 'todos', 'mis_inmuebles'];

  private Database $db;
  /** @var array<string,array{alerta:int,vencido:int}>|null */
  private ?array $updateLimitsCache = null;
  /** @var array<string,string>|null */
  private ?array $amenitiesMapCache = null;

  public function __construct(Database $db)
  {
    $this->db = $db;
  }

  /**
   * Search properties with pagination, filtering, subtab scoping, and photo batch-resolving.
   *
   * @param array<string,mixed> $filters
   * @return array{
   *   rows: array<int,array<string,mixed>>,
   *   total: int,
   *   status_counts: array<string,int>,
   *   featured_count: int,
   *   pagination: array{page:int,per_page:int,total_pages:int,total_items:int,from:int,to:int}
   * }
   */
  public function search(array $filters, bool $canSeeAll = true, int $page = 1, int $perPage = 24): array
  {
    $table = $this->db->table('jet_cct_inmuebles');
    $funcionarios = $this->db->table('jet_cct_funcionarios');

    $page = max(1, $page);
    $perPage = max(1, min(100, $perPage));
    $offset = ($page - 1) * $perPage;

    [$where, $args] = $this->buildWhereClauses($filters, $canSeeAll);

    $whereSql = $where !== [] ? ('WHERE ' . implode(' AND ', $where)) : '';
    $statusCounts = in_array($filters['property_subtab'] ?? '', ['mis_inmuebles', 'todos'], true) ? $this->myStatusCounts($filters, $canSeeAll) : [];
    $featuredCount = $statusCounts !== [] ? $this->myFeaturedCount($filters, $canSeeAll) : 0;
    $atypicalCount = $statusCounts !== [] ? $this->myAtypicalCount($filters, $canSeeAll) : 0;

    // Total count
    $totalSql = "SELECT COUNT(*) FROM `{$table}` i {$whereSql}";
    $total = (int) $this->db->getVar($totalSql, $args);

    if ($total === 0) {
      return [
        'rows' => [],
        'total' => 0,
        'status_counts' => $statusCounts,
        'featured_count' => $featuredCount,
        'atypical_count' => $atypicalCount,
        'pagination' => [
          'page' => $page,
          'per_page' => $perPage,
          'total_pages' => 0,
          'total_items' => 0,
          'from' => 0,
          'to' => 0,
        ],
      ];
    }

    $totalPages = (int) ceil($total / $perPage);
    if ($page > $totalPages) {
      $page = $totalPages;
      $offset = ($page - 1) * $perPage;
    }

    // Códigos adelantados: los más recientes primero (no tienen destacados ni precio).
    $advanceOrder = ($filters['property_subtab'] ?? '') === 'adelantados' && trim((string) ($filters['orden'] ?? '')) === '';
    // Negocio desistido: el motivo y la fecha del último negocio desistido de cada inmueble.
    $desisted = '';
    if (($filters['property_subtab'] ?? '') === 'negocio_desistido') {
      $last = 'FROM `' . $this->db->table('jet_cct_estudios_aseguradoras') . '` e WHERE TRIM(CAST(e.`id_inmueble` AS CHAR)) = TRIM(CAST(i.`codigo` AS CHAR)) AND (' . self::DESISTED_STUDY_SQL . ') ORDER BY e.`_ID` DESC LIMIT 1';
      $desisted = "(SELECT e.`razon_desistido` {$last}) AS negocio_desistido_motivo, (SELECT e.`_ID` {$last}) AS negocio_desistido_estudio, (SELECT e.`cct_modified` {$last}) AS negocio_desistido_fecha,";
    }
    $sql = "SELECT i.*, {$desisted}
                   COALESCE(NULLIF(TRIM(f.`nombre`), ''), i.`funcionario`) AS funcionario_nombre,
                   f.`celular` AS funcionario_celular,
                   f.`correo` AS funcionario_correo
              FROM `{$table}` i
         LEFT JOIN `{$funcionarios}` f 
                ON (TRIM(COALESCE(i.`id_funcionario`, '')) <> '' AND TRIM(f.`id_empleado`) = TRIM(i.`id_funcionario`))
             {$whereSql}
          ORDER BY " . self::orderSql($advanceOrder ? ['orden' => 'codigo_desc'] + $filters : $filters, $this->updateLimits()) . "
             LIMIT {$perPage} OFFSET {$offset}";

    $rows = $this->db->getResults($sql, $args);

    // Batch resolve cover photos
    $rows = $this->attachPhotoUrls($rows);
    $rows = $this->attachRentData($rows);
    $rows = $this->attachAdvanceInfo($rows);
    $rows = $this->attachLeaseContracts($rows);
    $rows = $this->attachPriceReviews($rows);
    $rows = $this->attachUpdateState($rows);

    $from = $offset + 1;
    $to = min($total, $offset + count($rows));

    return [
      'rows' => $rows,
      'total' => $total,
      'status_counts' => $statusCounts,
      'featured_count' => $featuredCount,
      'atypical_count' => $atypicalCount,
      'pagination' => [
        'page' => $page,
        'per_page' => $perPage,
        'total_pages' => $totalPages,
        'total_items' => $total,
        'from' => $from,
        'to' => $to,
      ],
    ];
  }

  /**
   * Mis inmuebles (o Todos los inmuebles) por estado, con los filtros de la vista salvo el propio estado. Va de lo
   * público a lo cerrado, y solo trae los estados que hay.
   *
   * @param array<string,mixed> $filters
   * @return array<string,int>
   */
  public function myStatusCounts(array $filters, bool $canSeeAll): array
  {
    unset($filters['estado']);
    $filters['property_subtab'] = ($filters['property_subtab'] ?? '') === 'todos' ? 'todos' : 'mis_inmuebles';
    [$where, $args] = $this->buildWhereClauses($filters, $canSeeAll);
    $table = $this->db->table('jet_cct_inmuebles');
    $rows = $this->db->getResults(
      // Los códigos adelantados van en su propia píldora (Adelantados), no en En borrador.
      'SELECT CASE WHEN ' . self::ADVANCE_SQL . " THEN '" . self::ADVANCE_STATE . "' ELSE TRIM(COALESCE(i.`estado`, '')) END AS estado, COUNT(*) AS total FROM `{$table}` i"
      . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '')
      . ' GROUP BY CASE WHEN ' . self::ADVANCE_SQL . " THEN '" . self::ADVANCE_STATE . "' ELSE TRIM(COALESCE(i.`estado`, '')) END",
      $args
    );
    $counts = array_column($rows, 'total', 'estado');
    $known = array_flip(array_merge(self::STATUSES_PUBLIC, self::STATUSES_PENDING, [self::ADVANCE_STATE], self::STATUSES_NON_PUBLIC));
    uksort($counts, static fn($a, $b): int => [$known[$a] ?? PHP_INT_MAX, (string) $a] <=> [$known[$b] ?? PHP_INT_MAX, (string) $b]);
    return array_map('intval', $counts);
  }

  /**
   * Píldora Destacados de Mis inmuebles / Todos los inmuebles: cuántos tienen algún destacado activo, con los mismos
   * filtros salvo el estado y el filtro de destacados.
   * @param array<string,mixed> $filters
   */
  public function myFeaturedCount(array $filters, bool $canSeeAll): int
  {
    unset($filters['estado']);
    $filters['destacado'] = 'destacados';
    $filters['property_subtab'] = ($filters['property_subtab'] ?? '') === 'todos' ? 'todos' : 'mis_inmuebles';
    [$where, $args] = $this->buildWhereClauses($filters, $canSeeAll);
    try {
      return (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('jet_cct_inmuebles') . '` i' . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : ''), $args);
    } catch (\Throwable) {
      return 0;
    }
  }

  /**
   * Píldora Precio atípico de Mis inmuebles / Todos los inmuebles: los borradores que no se publicaron porque su precio
   * por m² se sale del rango y siguen en revisión de gerencia o enviados a actualizar (Inmuebles › Precios atípicos).
   * @param array<string,mixed> $filters
   */
  public function myAtypicalCount(array $filters, bool $canSeeAll): int
  {
    $filters['estado'] = self::ATYPICAL_STATE;
    // La píldora abre sin el filtro de la píldora Destacados.
    if (($filters['destacado'] ?? '') === 'destacados') unset($filters['destacado']);
    $filters['property_subtab'] = ($filters['property_subtab'] ?? '') === 'todos' ? 'todos' : 'mis_inmuebles';
    try {
      [$where, $args] = $this->buildWhereClauses($filters, $canSeeAll);
      return (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('jet_cct_inmuebles') . '` i' . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : ''), $args);
    } catch (\Throwable $error) {
      error_log('[commercial-properties] No se pudieron contar los precios atípicos de Mis inmuebles: ' . $error->getMessage());
      return 0;
    }
  }

  /** @return array<string,array{alerta:int,vencido:int}> Plazos de Configuración › Inmuebles › Actualizaciones. */
  private function updateLimits(): array
  {
    if ($this->updateLimitsCache === null) {
      try {
        $settings = \SCM\Core\App::settings();
      } catch (\Throwable) {
        $settings = null;
      }
      $this->updateLimitsCache = CommercialSettingsService::propertyUpdateLimits($settings);
    }
    return $this->updateLimitsCache;
  }

  /**
   * Última actualización de cada inmueble para su tarjeta; en los públicos, además, si está al día, por vencer o vencido
   * (la regla de Actualizaciones y de las cotizaciones).
   * @param array<int,array<string,mixed>> $rows
   * @return array<int,array<string,mixed>>
   */
  private function attachUpdateState(array $rows): array
  {
    foreach ($rows as &$row) {
      $reference = PropertyUpdateState::reference($row);
      if ($reference['timestamp'] <= 0 || self::isAdvanceRow($row)) continue;
      $public = in_array(trim((string) ($row['estado'] ?? '')), self::STATUSES_PUBLIC, true);
      $row['ultima_actualizacion'] = $reference + ['estado' => $public ? PropertyUpdateState::evaluate($row, $this->updateLimits()) : null];
    }
    unset($row);
    return $rows;
  }

  /**
   * Revisión de precio por m² abierta de cada borrador (pendiente en gerencia o enviada a actualizar), para que su
   * tarjeta diga que es atípico y en qué va. Sin la tabla de revisiones, las tarjetas salen igual.
   * @param array<int,array<string,mixed>> $rows
   * @return array<int,array<string,mixed>>
   */
  private function attachPriceReviews(array $rows): array
  {
    $codes = [];
    foreach ($rows as $row) {
      if (in_array(trim((string) ($row['estado'] ?? '')), self::STATUSES_PENDING, true) && !self::isAdvanceRow($row)) {
        $codes[] = trim((string) ($row['codigo'] ?? ''));
      }
    }
    if ($codes === []) {
      return $rows;
    }
    try {
      $reviews = (new \SCM\Commercial\PriceReview\PriceReviewRepository($this->db))->openLatest($codes);
    } catch (\Throwable $error) {
      error_log('[commercial-properties] No se pudieron leer las revisiones de precio por m²: ' . $error->getMessage());
      return $rows;
    }
    foreach ($rows as &$row) {
      $review = $reviews[trim((string) ($row['codigo'] ?? ''))] ?? null;
      if ($review !== null) {
        $row['precio_atipico'] = [
          'id' => (int) $review['id'], 'estado' => (string) $review['estado'], 'variacion' => (float) $review['variacion'],
          'creado' => (string) $review['creado'], 'revisado' => (string) ($review['revisado'] ?? ''), 'revisor' => (string) ($review['nombre_revisor'] ?? ''),
          'respuesta' => trim((string) ($review['respuesta'] ?? '')), 'reunion' => (string) ($review['reunion'] ?? ''),
        ];
      }
    }
    unset($row);
    return $rows;
  }

  /**
   * Conteos del menú Inmuebles, sin filtros: cada número es lo que su vista abre. Son un adorno del menú, así que si no
   * se pueden calcular devuelve [] y el menú sigue funcionando con sus etiquetas.
   *
   * @return array<string,int> claves "inmuebles.<subpestaña>"
   */
  public function menuCounts(bool $canSeeAll): array
  {
    $table = $this->db->table('jet_cct_inmuebles');
    [$myWhere, $myArgs] = $this->buildMyScopeClauses();
    $featured = $canSeeAll ? self::FEATURED_SQL : '(' . self::FEATURED_SQL . " AND {$myWhere})";
    $advance = $canSeeAll ? self::ADVANCE_SQL : '(' . self::ADVANCE_SQL . " AND {$myWhere})";
    $publicIn = implode(',', array_fill(0, count(self::STATUSES_PUBLIC), '?'));
    $pendingIn = implode(',', array_fill(0, count(self::STATUSES_PENDING), '?'));
    $nonPublicIn = implode(',', array_fill(0, count(self::STATUSES_NON_PUBLIC), '?'));
    $args = array_merge(self::STATUSES_PUBLIC, self::STATUSES_PENDING, self::STATUSES_NON_PUBLIC, $canSeeAll ? [] : $myArgs, $myArgs, $canSeeAll ? [] : $myArgs, $myArgs);

    try {
      $row = $this->db->getRow(
        "SELECT SUM(CASE WHEN TRIM(i.`estado`) IN ({$publicIn}) THEN 1 ELSE 0 END) AS publicos,
                SUM(CASE WHEN TRIM(i.`estado`) IN ({$pendingIn}) THEN 1 ELSE 0 END) AS pendientes,
                SUM(CASE WHEN TRIM(i.`estado`) IN ({$nonPublicIn}) THEN 1 ELSE 0 END) AS no_publicos,
                SUM(CASE WHEN {$featured} THEN 1 ELSE 0 END) AS destacados,
                SUM(CASE WHEN {$myWhere} THEN 1 ELSE 0 END) AS mis_inmuebles,
                SUM(CASE WHEN {$advance} THEN 1 ELSE 0 END) AS adelantados,
                SUM(CASE WHEN (" . self::FEATURED_SQL . " AND {$myWhere}) THEN 1 ELSE 0 END) AS mis_destacados,
                COUNT(*) AS todos
           FROM `{$table}` i",
        $args
      );
    } catch (\Throwable $error) {
      error_log('[commercial-properties] No se pudieron contar los inmuebles del menú: ' . $error->getMessage());
      return $this->desistedCount($canSeeAll);
    }

    return [
      'inmuebles.publicos' => (int) ($row['publicos'] ?? 0),
      'inmuebles.pendientes' => (int) ($row['pendientes'] ?? 0),
      'inmuebles.no_publicos' => (int) ($row['no_publicos'] ?? 0),
      'inmuebles.destacados' => (int) ($row['destacados'] ?? 0),
      'inmuebles.mis_solicitudes' => $this->countUserPendingRequests(trim(Auth::employeeId())),
      'inmuebles.mis_inmuebles' => (int) ($row['mis_inmuebles'] ?? 0),
      'inmuebles.adelantados' => (int) ($row['adelantados'] ?? 0),
      // Mis inmuebles destacados (Mis inmuebles con la píldora Destacados): siempre los de la persona.
      'inmuebles.mis_destacados' => (int) ($row['mis_destacados'] ?? 0),
      // Todo el inventario solo lo abre quien ve Inmuebles de todo el equipo (la vista sin ese alcance no muestra nada).
      'inmuebles.todos' => $canSeeAll ? (int) ($row['todos'] ?? 0) : 0,
    ] + $this->desistedCount($canSeeAll);
  }

  /**
   * Conteos de Negocio desistido y Solicitudes del propietario, aparte: sin sus tablas no deben dejar el menú sin los demás.
   * @return array<string,int>
   */
  private function desistedCount(bool $canSeeAll): array
  {
    [$where, $args] = $this->buildWhereClauses(['property_subtab' => 'negocio_desistido'], $canSeeAll);
    $pending = (new CommercialOwnerRequests($this->db))->pendingCount($canSeeAll);
    $requests = $pending === null ? [] : ['inmuebles.solicitudes_propietario' => $pending];
    // Precios atípicos por m²: las pendientes de todo el equipo, o las de sus inmuebles o que intentó publicar.
    try {
      $requests['inmuebles.precios_atipicos'] = (new \SCM\Commercial\PriceReview\PriceReviewRepository($this->db))->counts($canSeeAll ? null : trim(Auth::employeeId()))[\SCM\Commercial\PriceReview\PriceReviewRepository::PENDING];
    } catch (\Throwable $error) {
      error_log('[commercial-properties] No se pudieron contar los precios atípicos: ' . $error->getMessage());
    }
    try {
      return $requests + ['inmuebles.negocio_desistido' => (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('jet_cct_inmuebles') . '` i WHERE ' . implode(' AND ', $where), $args)];
    } catch (\Throwable $error) {
      error_log('[commercial-properties] No se pudo contar Negocio desistido: ' . $error->getMessage());
      return $requests;
    }
  }

  /**
   * Inmuebles de Pendientes por publicar o Negocio desistido para su popup del Inicio, con las mismas condiciones de su
   * vista: los del equipo o, sin ese alcance, solo los de la persona (nada si no se sabe quién es).
   * @return list<array<string,mixed>>
   */
  public function homePending(string $subtab, bool $team): array
  {
    [$where, $args] = $this->buildWhereClauses(['property_subtab' => $subtab], $team);
    if (!$team && $subtab !== 'negocio_desistido') {
      [$myWhere, $myArgs] = $this->buildMyScopeClauses();
      $where[] = "({$myWhere})";
      $args = array_merge($args, $myArgs);
    }
    $reason = $subtab === 'negocio_desistido'
      ? '(SELECT e.`razon_desistido` FROM `' . $this->db->table('jet_cct_estudios_aseguradoras') . '` e WHERE TRIM(CAST(e.`id_inmueble` AS CHAR)) = TRIM(CAST(i.`codigo` AS CHAR)) AND (' . self::DESISTED_STUDY_SQL . ') ORDER BY e.`_ID` DESC LIMIT 1)'
      : "''";
    // El nombre va en subconsulta: un funcionario repetido en su tabla no debe repetir el inmueble.
    $name = 'SELECT f.`nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . "` f WHERE TRIM(COALESCE(i.`id_funcionario`, '')) <> '' AND TRIM(f.`id_empleado`) = TRIM(i.`id_funcionario`) LIMIT 1";
    $rows = $this->db->getResults("SELECT i.`codigo`, i.`tipo_inmueble`, i.`barrio`, i.`estado`, i.`funcionario`, ({$name}) AS funcionario_nombre, {$reason} AS motivo FROM `" . $this->db->table('jet_cct_inmuebles') . '` i WHERE ' . implode(' AND ', $where) . ' ORDER BY i.`_ID` DESC', $args);
    foreach ($rows as &$row) $row['funcionario_nombre'] = trim((string) ($row['funcionario_nombre'] ?? '')) ?: trim((string) ($row['funcionario'] ?? ''));
    unset($row);
    return $rows;
  }

  /**
   * Retrieve distinct filter dropdown options.
   *
   * @return array{
   *   tipos_inmueble: array<int,string>,
   *   tipos_negocio: array<int,string>,
   *   ciudades: array<int,string>,
   *   barrios: array<int,string>,
   *   destinaciones: array<int,string>,
   *   estados_no_publicos: array<int,string>,
   *   funcionarios: array<int,array{id:string,name:string}>
   * }
   */
  public function filterOptions(): array
  {
    $table = $this->db->table('jet_cct_inmuebles');
    $funcionarios = $this->db->table('jet_cct_funcionarios');

    $tiposInmueble = $this->db->getCol("SELECT DISTINCT TRIM(tipo_inmueble) FROM `{$table}` WHERE tipo_inmueble IS NOT NULL AND TRIM(tipo_inmueble) <> '' ORDER BY tipo_inmueble ASC");
    $tiposNegocio = $this->db->getCol("SELECT DISTINCT TRIM(tipo_negocio) FROM `{$table}` WHERE tipo_negocio IS NOT NULL AND TRIM(tipo_negocio) <> '' ORDER BY tipo_negocio ASC");
    $ciudades = $this->db->getCol("SELECT DISTINCT TRIM(ciudad) FROM `{$table}` WHERE ciudad IS NOT NULL AND TRIM(ciudad) <> '' ORDER BY ciudad ASC");
    $barrios = $this->db->getCol("SELECT DISTINCT TRIM(barrio) FROM `{$table}` WHERE barrio IS NOT NULL AND TRIM(barrio) <> '' ORDER BY barrio ASC");
    $destinaciones = $this->db->getCol("SELECT DISTINCT TRIM(destinacion) FROM `{$table}` WHERE destinacion IS NOT NULL AND TRIM(destinacion) <> '' ORDER BY destinacion ASC");

    // Officials with assigned properties
    $funcsSql = "SELECT DISTINCT TRIM(i.`id_funcionario`) AS id, 
                        COALESCE(NULLIF(TRIM(f.`nombre`), ''), NULLIF(TRIM(i.`funcionario`), ''), CONCAT('Funcionario #', i.`id_funcionario`)) AS name
                   FROM `{$table}` i
              LEFT JOIN `{$funcionarios}` f 
                     ON (TRIM(COALESCE(i.`id_funcionario`, '')) <> '' AND TRIM(f.`id_empleado`) = TRIM(i.`id_funcionario`))
                  WHERE i.`id_funcionario` IS NOT NULL AND TRIM(i.`id_funcionario`) <> ''
               ORDER BY name ASC";
    $funcsRows = $this->db->getResults($funcsSql);
    $funcs = [];
    $seen = [];
    foreach ($funcsRows as $fr) {
      $id = trim((string) ($fr['id'] ?? ''));
      $name = trim((string) ($fr['name'] ?? ''));
      if ($id !== '' && !isset($seen[$id])) {
        $seen[$id] = true;
        $funcs[] = ['id' => $id, 'name' => $name];
      }
    }

    return [
      'tipos_inmueble' => array_values(array_filter(array_map('strval', $tiposInmueble))),
      'tipos_negocio' => array_values(array_filter(array_map('strval', $tiposNegocio))),
      'ciudades' => array_values(array_filter(array_map('strval', $ciudades))),
      'barrios' => array_values(array_filter(array_map('strval', $barrios))),
      'destinaciones' => array_values(array_filter(array_map('strval', $destinaciones))),
      'estados_no_publicos' => self::STATUSES_NON_PUBLIC,
    ] + PropertySearchFilters::options($this->db) + [
      'funcionarios' => $funcs,
      'user_quotas' => $this->getUserQuotas(trim(Auth::employeeId())),
      'user_requests' => $this->getUserRequests(trim(Auth::employeeId()), 150),
    ];
  }

  /**
   * Get single property details with resolved gallery image URLs.
   *
   * @param int|string $identifier Can be _ID or codigo
   * @param bool $withHighlights Destacados, historial y cupos: solo para quien tiene la vista Inmuebles.
   * @return array<string,mixed>|null
   */
  public function propertyDetail($identifier, bool $withHighlights = true): ?array
  {
    $table = $this->db->table('jet_cct_inmuebles');
    $funcionarios = $this->db->table('jet_cct_funcionarios');
    $propietarios = $this->db->table('jet_cct_propietarios');

    // Primero cuál es, siempre por su código; después sus datos por la fila.
    $found = \SCM\Support\PropertyIdentity::find($this->db, $identifier, '`_ID`');
    if ($found === null) {
      return null;
    }

    $sql = "SELECT i.*,
                   COALESCE(NULLIF(TRIM(f.`nombre`), ''), i.`funcionario`) AS funcionario_nombre,
                   f.`celular` AS funcionario_celular,
                   f.`correo` AS funcionario_correo,
                   f.`rol` AS funcionario_rol,
                   p.`celular` AS propietario_celular,
                   p.`correo` AS propietario_correo,
                   p.`documento` AS propietario_documento,
                   COALESCE(NULLIF(TRIM(p.`nombre`), ''), NULLIF(TRIM(p.`nombre_juridico`), ''), '') AS propietario_nombre_tabla
              FROM `{$table}` i
         LEFT JOIN `{$funcionarios}` f 
                ON (TRIM(COALESCE(i.`id_funcionario`, '')) <> '' AND TRIM(f.`id_empleado`) = TRIM(i.`id_funcionario`))
         LEFT JOIN `{$propietarios}` p
                ON (TRIM(COALESCE(i.`id_propietario`, '')) <> '' AND CAST(p.`_ID` AS CHAR) = TRIM(i.`id_propietario`))
             WHERE i.`_ID` = ?
             LIMIT 1";

    $property = $this->db->getRow($sql, [(int) $found['_ID']]);
    if (is_array($property) && $property !== []) {
      // Muchos inmuebles traen vacío el nombre del propietario pero sí su id_propietario: se toma de su tabla.
      if (trim((string) ($property['propietario'] ?? '')) === '') {
        $property['propietario'] = (string) ($property['propietario_nombre_tabla'] ?? '');
      }
      unset($property['propietario_nombre_tabla']);
    }
    if (!is_array($property) || $property === []) {
      return null;
    }

    // Resolve gallery and cover photo URLs
    $mediaIds = [];
    $coverId = trim((string) ($property['foto_portada'] ?? ''));
    if ($coverId !== '' && ctype_digit($coverId)) {
      $mediaIds[] = (int) $coverId;
    }

    $galleryRaw = trim((string) ($property['galeria'] ?? ''));
    $galleryIds = [];
    if ($galleryRaw !== '') {
      $rawParts = explode(',', $galleryRaw);
      foreach ($rawParts as $part) {
        $cleanId = trim($part);
        if ($cleanId !== '' && ctype_digit($cleanId)) {
          $galleryIds[] = (int) $cleanId;
          $mediaIds[] = (int) $cleanId;
        }
      }
    }

    $urlMap = [];
    if ($mediaIds !== []) {
      $postsTable = $this->db->table('posts');
      $inClause = implode(',', array_fill(0, count($mediaIds), '?'));
      $postRows = $this->db->getResults("SELECT ID, guid FROM `{$postsTable}` WHERE ID IN ({$inClause})", $mediaIds);
      foreach ($postRows as $pr) {
        $urlMap[(int) $pr['ID']] = (string) $pr['guid'];
      }
    }

    $coverUrl = '';
    if ($coverId !== '' && isset($urlMap[(int) $coverId])) {
      $coverUrl = $urlMap[(int) $coverId];
    } elseif (filter_var($coverId, FILTER_VALIDATE_URL)) {
      $coverUrl = $coverId;
    }

    $galleryUrls = [];
    foreach ($galleryIds as $gid) {
      if (isset($urlMap[$gid])) {
        $galleryUrls[] = $urlMap[$gid];
      }
    }

    if ($coverUrl === '' && !empty($galleryUrls)) {
      $coverUrl = $galleryUrls[0];
    }

    $propertyCode = (string) ($property['codigo'] ?: $property['_ID']);
    $property = $this->attachRentData([$property])[0];
    $property = $this->attachRegistryMeta($property);
    $property['foto_portada_url'] = $coverUrl;
    $property['galeria_urls'] = $galleryUrls;
    $property['amenities_map'] = $this->amenitiesIconMap();
    if (!$withHighlights) {
      return $property;
    }
    $property['active_portals'] = $this->getActivePortalKeys($property);
    $property['highlight_history'] = $this->getPropertyHighlightHistory($propertyCode);
    // La ficha solo muestra los destacados: solicitar y liberar van en los botones de la tarjeta del inmueble.
    $property['pending_requests'] = $this->getPropertyPendingRequests($propertyCode);

    return $property;
  }

  /**
   * Load map of all property amenities/features to their SVG icons from the 4 CCT tables:
   * wp_jet_cct_caract_internas, wp_jet_cct_caract_externas, wp_jet_cct_zonas_sociales, wp_jet_cct_alrededores.
   *
   * @return array<string,string>
   */
  public function amenitiesIconMap(): array
  {
    if ($this->amenitiesMapCache !== null) {
      return $this->amenitiesMapCache;
    }

    $map = [];
    $tables = [
      $this->db->table('jet_cct_caract_internas'),
      $this->db->table('jet_cct_caract_externas'),
      $this->db->table('jet_cct_zonas_sociales'),
      $this->db->table('jet_cct_alrededores'),
    ];

    foreach ($tables as $table) {
      $rows = $this->db->getResults("SELECT `valor`, `etiqueta` FROM `{$table}` WHERE `valor` IS NOT NULL AND TRIM(`valor`) <> ''");
      foreach ($rows as $row) {
        $valor = trim((string) ($row['valor'] ?? ''));
        $etiqueta = stripslashes((string) ($row['etiqueta'] ?? ''));
        if ($valor === '') {
          continue;
        }
        if (preg_match('/<svg[\s\S]*?<\/svg>/i', $etiqueta, $m)) {
          $svg = stripslashes($m[0]);
          // Strip out fixed dimensions and legacy classes so our UI classes apply cleanly
          $svg = preg_replace('/\s*(width|height|class)="[^"]*"/i', '', $svg) ?? $svg;
          $svg = preg_replace('/<svg\b/i', '<svg class="w-4 h-4 shrink-0 inline-block text-primary"', $svg, 1) ?? $svg;
          $map[$valor] = $svg;
          $map[mb_strtolower($valor)] = $svg;
        }
      }
    }

    $this->amenitiesMapCache = $map;
    return $map;
  }

  /**
   * Batch resolve photo URLs for an array of property rows.
   *
   * @param array<int,array<string,mixed>> $rows
   * @return array<int,array<string,mixed>>
   */
  private function attachPhotoUrls(array $rows): array
  {
    if ($rows === []) {
      return [];
    }

    $attachmentIds = [];
    foreach ($rows as $row) {
      $cover = trim((string) ($row['foto_portada'] ?? ''));
      if ($cover !== '' && ctype_digit($cover)) {
        $attachmentIds[(int) $cover] = true;
      }
      $gallery = trim((string) ($row['galeria'] ?? ''));
      if ($gallery !== '') {
        $firstId = trim(explode(',', $gallery)[0] ?? '');
        if ($firstId !== '' && ctype_digit($firstId)) {
          $attachmentIds[(int) $firstId] = true;
        }
      }
    }

    $urlMap = [];
    if (!empty($attachmentIds)) {
      $postsTable = $this->db->table('posts');
      $ids = array_keys($attachmentIds);
      $inClause = implode(',', array_fill(0, count($ids), '?'));
      $posts = $this->db->getResults("SELECT ID, guid FROM `{$postsTable}` WHERE ID IN ({$inClause})", $ids);
      foreach ($posts as $p) {
        $urlMap[(int) $p['ID']] = (string) $p['guid'];
      }
    }

    foreach ($rows as &$row) {
      $cover = trim((string) ($row['foto_portada'] ?? ''));
      $url = '';
      if ($cover !== '' && isset($urlMap[(int) $cover])) {
        $url = $urlMap[(int) $cover];
      } elseif (filter_var($cover, FILTER_VALIDATE_URL)) {
        $url = $cover;
      }

      if ($url === '') {
        $gallery = trim((string) ($row['galeria'] ?? ''));
        if ($gallery !== '') {
          $firstId = trim(explode(',', $gallery)[0] ?? '');
          if ($firstId !== '' && isset($urlMap[(int) $firstId])) {
            $url = $urlMap[(int) $firstId];
          }
        }
      }

      $row['foto_portada_url'] = $url;
    }
    unset($row);

    return $rows;
  }

  /** ¿La fila es un código adelantado? La misma condición de ADVANCE_SQL. @param array<string,mixed> $row */
  public static function isAdvanceRow(array $row): bool
  {
    return CommercialPropertyEntryService::isDraftState((string) ($row['estado'] ?? '')) && trim((string) ($row['tipo_inmueble'] ?? '')) === '';
  }

  /**
   * Último contrato de arrendamiento activo o que lo fue de cada inmueble (`contrato_arriendo`, su _ID; 0 si no tiene):
   * con él, la tarjeta ofrece Mandato de inmueble arrendado (sin tarea ni hoja de cierre). Si no se puede leer, no lo ofrece.
   * @param array<int,array<string,mixed>> $rows
   * @return array<int,array<string,mixed>>
   */
  private function attachLeaseContracts(array $rows): array
  {
    $codes = array_values(array_unique(array_filter(array_map(static fn(array $row): string => trim((string) ($row['codigo'] ?? '')), $rows))));
    if ($codes === []) {
      return $rows;
    }
    $leases = [];
    try {
      $states = \SCM\Commercial\Mandates\CommercialMandatesRepository::LEASE_STATES;
      $sql = 'SELECT TRIM(CAST(`id_inmueble` AS CHAR)) AS codigo, MAX(`_ID`) AS id FROM `' . $this->db->table('jet_cct_contratos_arrendamiento') . '` WHERE TRIM(CAST(`id_inmueble` AS CHAR)) IN ('
        . implode(',', array_fill(0, count($codes), '?')) . ') AND TRIM(`estado`) IN (' . implode(',', array_fill(0, count($states), '?')) . ') GROUP BY TRIM(CAST(`id_inmueble` AS CHAR))';
      foreach ($this->db->getResults($sql, array_merge($codes, $states)) as $lease) {
        $leases[(string) $lease['codigo']] = (int) $lease['id'];
      }
    } catch (\Throwable $error) {
      error_log('[commercial-properties] No se pudieron leer los contratos de arrendamiento: ' . $error->getMessage());
    }
    foreach ($rows as &$row) {
      $row['contrato_arriendo'] = $leases[trim((string) ($row['codigo'] ?? ''))] ?? 0;
    }
    unset($row);
    return $rows;
  }

  /**
   * Códigos adelantados del listado: `es_adelantado` y, si ya se registró, el aviso nuevo del código (`aviso_nuevo`, su _ID
   * en Avisos), para que la tarjeta ofrezca Aviso nuevo solo cuando falta. Sin la tabla de avisos, la tarjeta lo ofrece.
   * @param array<int,array<string,mixed>> $rows
   * @return array<int,array<string,mixed>>
   */
  private function attachAdvanceInfo(array $rows): array
  {
    $codes = [];
    foreach ($rows as &$row) {
      $row['es_adelantado'] = self::isAdvanceRow($row) ? 1 : 0;
      if ($row['es_adelantado'] === 1 && trim((string) ($row['codigo'] ?? '')) !== '') {
        $codes[] = trim((string) $row['codigo']);
      }
    }
    unset($row);
    if ($codes === []) {
      return $rows;
    }
    $signs = [];
    try {
      $in = implode(',', array_fill(0, count($codes), '?'));
      foreach ($this->db->getResults('SELECT TRIM(CAST(`id_inmueble` AS CHAR)) AS codigo, MAX(`_ID`) AS id FROM `' . $this->db->table('jet_cct_retoques') . "` WHERE TRIM(CAST(`id_inmueble` AS CHAR)) IN ({$in}) AND `tipo_aviso` = 'Nuevo' GROUP BY TRIM(CAST(`id_inmueble` AS CHAR))", $codes) as $sign) {
        $signs[(string) $sign['codigo']] = (int) $sign['id'];
      }
    } catch (\Throwable $error) {
      error_log('[commercial-properties] No se pudieron leer los avisos de los códigos adelantados: ' . $error->getMessage());
    }
    foreach ($rows as &$row) {
      if ($row['es_adelantado'] === 1) {
        $row['aviso_nuevo'] = $signs[trim((string) ($row['codigo'] ?? ''))] ?? 0;
      }
    }
    unset($row);
    return $rows;
  }

  /**
   * Datos del canon que están en el post del inmueble (post_id = código), no en jet_cct_inmuebles: por ahora el IVA
   * (`attachRentIva`), en una sola consulta para todas las filas (texto de WhatsApp de la tarjeta y la ficha).
   * @param array<int,array<string,mixed>> $rows
   * @return array<int,array<string,mixed>>
   */
  private function attachRentData(array $rows): array
  {
    $codes = [];
    foreach ($rows as $row) {
      $code = trim((string) ($row['codigo'] ?? ''));
      if ($code !== '' && ctype_digit($code)) {
        $codes[$code] = (int) $code;
      }
    }
    return $codes === [] ? $rows : $this->attachRentIva($rows, $codes);
  }

  /**
   * IVA del canon, como la web (sucasa-inmuebles-premium, Property::financial_amounts): aplica si el post del inmueble
   * tiene la destinación comercial (término 122 de `destinacion`) y su meta `responsable-iva` es "Si". Queda en
   * `iva_canon` ("Si"/"No") para PropertyWhatsAppText::rentAmounts; si no se puede leer, las filas quedan como estaban.
   * @param array<int,array<string,mixed>> $rows
   * @param array<string,int> $codes
   * @return array<int,array<string,mixed>>
   */
  private function attachRentIva(array $rows, array $codes): array
  {
    try {
      $in = implode(',', array_fill(0, count($codes), '?'));
      $postmeta = $this->db->table('postmeta');
      $responsible = [];
      foreach ($this->db->getResults("SELECT `post_id`, `meta_value` FROM `{$postmeta}` WHERE `meta_key` = 'responsable-iva' AND `post_id` IN ({$in})", array_values($codes)) as $item) {
        if (PropertyWhatsAppText::isYes($item['meta_value'] ?? '')) {
          $responsible[(string) (int) ($item['post_id'] ?? 0)] = true;
        }
      }
      $commercial = [];
      if ($responsible !== []) {
        $relations = $this->db->table('term_relationships');
        $taxonomy = $this->db->table('term_taxonomy');
        $args = array_merge([PropertyWhatsAppText::COMMERCIAL_DESTINATION_TERM], array_values($codes));
        foreach ($this->db->getCol("SELECT r.`object_id` FROM `{$relations}` r JOIN `{$taxonomy}` tt ON tt.`term_taxonomy_id` = r.`term_taxonomy_id` WHERE tt.`taxonomy` = 'destinacion' AND tt.`term_id` = ? AND r.`object_id` IN ({$in})", $args) as $id) {
          $commercial[(string) (int) $id] = true;
        }
      }
    } catch (\Throwable $error) {
      error_log('[commercial-properties] No se pudo leer el IVA del canon: ' . $error->getMessage());
      return $rows;
    }
    foreach ($rows as &$row) {
      $code = trim((string) ($row['codigo'] ?? ''));
      if (isset($codes[$code])) {
        $row['iva_canon'] = isset($responsible[$code], $commercial[$code]) ? 'Si' : 'No';
      }
    }
    unset($row);
    return $rows;
  }

  /**
   * Matrícula inmobiliaria, cédula catastral y uso del suelo se guardan en el post del inmueble (metas `matricula`,
   * `cedula-catastral` y `uso-suelo`, como el formulario de ingreso), no en jet_cct_inmuebles. Lo vacío en el CCT se
   * completa con el post; el uso del suelo (URL o id del adjunto) queda en `uso_suelo_url`.
   * @param array<string,mixed> $property
   * @return array<string,mixed>
   */
  private function attachRegistryMeta(array $property): array
  {
    $code = trim((string) ($property['codigo'] ?? ''));
    if ($code === '' || !ctype_digit($code)) {
      return $property;
    }
    try {
      $meta = [];
      foreach ($this->db->getResults('SELECT `meta_key`, `meta_value` FROM `' . $this->db->table('postmeta') . "` WHERE `post_id` = ? AND `meta_key` IN ('matricula', 'cedula-catastral', 'uso-suelo')", [(int) $code]) as $item) {
        $value = trim((string) ($item['meta_value'] ?? ''));
        if ($value !== '') {
          $meta[(string) ($item['meta_key'] ?? '')] = $value;
        }
      }
      foreach (['matricula_inmobiliaria' => 'matricula', 'referencia_catastral' => 'cedula-catastral'] as $column => $key) {
        if (trim((string) ($property[$column] ?? '')) === '' && isset($meta[$key])) {
          $property[$column] = $meta[$key];
        }
      }
      $usage = $meta['uso-suelo'] ?? '';
      if (ctype_digit($usage)) {
        $usage = (string) $this->db->getVar('SELECT `guid` FROM `' . $this->db->table('posts') . '` WHERE `ID` = ? LIMIT 1', [(int) $usage]);
      }
      $property['uso_suelo_url'] = filter_var($usage, FILTER_VALIDATE_URL) ? $usage : '';
    } catch (\Throwable $error) {
      error_log('[commercial-properties] No se pudo leer matrícula/uso del suelo: ' . $error->getMessage());
    }
    return $property;
  }

  /**
   * Build WHERE clauses based on filters, permissions, and subtab.
   *
   * @param array<string,mixed> $filters
   * @return array{0: array<int,string>, 1: array<int,mixed>}
   */
  private function buildWhereClauses(array $filters, bool $canSeeAll, bool $skipSubtab = false): array
  {
    $where = [];
    $args = [];

    $subtab = trim((string) ($filters['property_subtab'] ?? 'publicos'));
    if ($subtab === '') {
      $subtab = 'publicos';
    }

    // Scoping for non-admins
    if (!$canSeeAll) {
      // Non-admins viewing 'mis_inmuebles' are strictly scoped to their properties
      if ($subtab === 'mis_inmuebles') {
        [$myWhere, $myArgs] = $this->buildMyScopeClauses();
        if ($myWhere !== '') {
          $where[] = "({$myWhere})";
          $args = array_merge($args, $myArgs);
        }
      }
    } else {
      // Admins viewing 'mis_inmuebles'
      if ($subtab === 'mis_inmuebles') {
        [$myWhere, $myArgs] = $this->buildMyScopeClauses();
        if ($myWhere !== '') {
          $where[] = "({$myWhere})";
          $args = array_merge($args, $myArgs);
        }
      }
    }

    // Subtab state partition
    if (!$skipSubtab) {
      if ($subtab === 'publicos') {
        $in = implode(',', array_fill(0, count(self::STATUSES_PUBLIC), '?'));
        $where[] = "TRIM(i.`estado`) IN ({$in})";
        $args = array_merge($args, self::STATUSES_PUBLIC);
      } elseif ($subtab === 'pendientes') {
        $in = implode(',', array_fill(0, count(self::STATUSES_PENDING), '?'));
        $where[] = "TRIM(i.`estado`) IN ({$in})";
        $args = array_merge($args, self::STATUSES_PENDING);
      } elseif ($subtab === 'no_publicos') {
        $in = implode(',', array_fill(0, count(self::STATUSES_NON_PUBLIC), '?'));
        $where[] = "TRIM(i.`estado`) IN ({$in})";
        $args = array_merge($args, self::STATUSES_NON_PUBLIC);
      } elseif ($subtab === 'negocio_desistido') {
        $where[] = $this->desistedSql();
        // Sin alcance de equipo, solo los suyos (por su id_empleado); si no se sabe quién es, nada.
        if (!$canSeeAll) {
          [$myWhere, $myArgs] = $this->buildMyScopeClauses();
          $where[] = $myWhere !== '' ? "({$myWhere})" : '1 = 0';
          $args = array_merge($args, $myWhere !== '' ? $myArgs : []);
        }
      } elseif ($subtab === 'adelantados') {
        $where[] = self::ADVANCE_SQL;
        // Sin alcance de equipo, solo los suyos (por su id_empleado); si no se sabe quién es, nada.
        if (!$canSeeAll) {
          [$myWhere, $myArgs] = $this->buildMyScopeClauses();
          $where[] = "({$myWhere})";
          $args = array_merge($args, $myArgs);
        }
      } elseif ($subtab === 'destacados') {
        $where[] = self::FEATURED_SQL;
        if (!$canSeeAll) {
          [$myWhere, $myArgs] = $this->buildMyScopeClauses();
          if ($myWhere !== '') {
            $where[] = "({$myWhere})";
            $args = array_merge($args, $myArgs);
          } else {
            $where[] = "1 = 0";
          }
        }
      }
      // 'todos' (todo el inventario, en cualquier estado; solo con Inmuebles de todo el equipo), 'mis_inmuebles',
      // 'solicitudes' y 'cupos' sin restricción de estado.
      if ($subtab === 'todos' && !$canSeeAll) {
        $where[] = '1 = 0';
      }
    }

    // Free text search
    $search = trim((string) ($filters['busqueda'] ?? ''));
    if ($search !== '') {
      $searchWildcard = '%' . $search . '%';
      $where[] = "(
        i.`codigo` LIKE ? OR
        i.`direccion` LIKE ? OR
        i.`barrio` LIKE ? OR
        i.`ciudad` LIKE ? OR
        i.`propietario` LIKE ? OR
        i.`arrendatario` LIKE ? OR
        i.`copropiedad` LIKE ? OR
        i.`tipo_inmueble` LIKE ? OR
        EXISTS (SELECT 1 FROM `" . $this->db->table('jet_cct_propietarios') . "` po WHERE TRIM(COALESCE(i.`id_propietario`, '')) <> '' AND CAST(po.`_ID` AS CHAR) = TRIM(i.`id_propietario`) AND (po.`nombre` LIKE ? OR po.`nombre_juridico` LIKE ? OR po.`documento` LIKE ?))
      )";
      // El propietario también se busca en su tabla (nombre, razón social o documento): muchos inmuebles no traen el nombre.
      array_push($args, $searchWildcard, $searchWildcard, $searchWildcard);
      $args[] = $searchWildcard;
      $args[] = $searchWildcard;
      $args[] = $searchWildcard;
      $args[] = $searchWildcard;
      $args[] = $searchWildcard;
      $args[] = $searchWildcard;
      $args[] = $searchWildcard;
      $args[] = $searchWildcard;
    }

    // Exact filters
    $tipoInmueble = trim((string) ($filters['tipo_inmueble'] ?? ''));
    if ($tipoInmueble !== '') {
      $where[] = 'TRIM(i.`tipo_inmueble`) = ?';
      $args[] = $tipoInmueble;
    }

    $tipoNegocio = trim((string) ($filters['tipo_negocio'] ?? ''));
    if ($tipoNegocio !== '') {
      $where[] = 'TRIM(i.`tipo_negocio`) = ?';
      $args[] = $tipoNegocio;
    }

    $ciudad = trim((string) ($filters['ciudad'] ?? ''));
    if ($ciudad !== '') {
      $where[] = 'TRIM(i.`ciudad`) = ?';
      $args[] = $ciudad;
    }

    $barrio = trim((string) ($filters['barrio'] ?? ''));
    if ($barrio !== '') {
      $where[] = 'TRIM(i.`barrio`) = ?';
      $args[] = $barrio;
    }

    $destinacion = trim((string) ($filters['destinacion'] ?? ''));
    if ($destinacion !== '') {
      $where[] = 'TRIM(i.`destinacion`) = ?';
      $args[] = $destinacion;
    }

    // Características: precio, m², habitaciones, baños, parqueaderos, estrato, antigüedad, amoblado, permuta…
    $negocio = in_array($tipoNegocio, ['Arriendo', 'Venta'], true) ? $tipoNegocio : '';
    $features = PropertySearchFilters::withoutSwapUnless(PropertySearchFilters::allowsSwap($tipoNegocio), PropertySearchFilters::clean($filters));
    [$featureWhere, $featureArgs] = PropertySearchFilters::sql($features, $negocio, true, $this->db->table('postmeta'));
    array_push($where, ...$featureWhere);
    array_push($args, ...$featureArgs);

    $destacado = trim((string) ($filters['destacado'] ?? ''));
    if ($destacado !== '') {
      if ($destacado === 'destacados' || $destacado === 'Si') {
        $where[] = self::FEATURED_SQL;
      } elseif ($destacado === 'no_destacados' || $destacado === 'No') {
        $where[] = "(COALESCE(i.`destacado`, 'No') <> 'Si' AND COALESCE(i.`promocion_premium`, 'No') <> 'Si' AND COALESCE(i.`mercado_libre_destacado`, 'No') <> 'Si' AND COALESCE(i.`ciencuadras_destacado`, 'No') <> 'Si' AND COALESCE(i.`ciencuadras_ascendido`, 'No') <> 'Si' AND COALESCE(i.`finca_raiz_silver`, 'No') <> 'Si' AND COALESCE(i.`finca_raiz_gold`, 'No') <> 'Si' AND COALESCE(i.`finca_raiz_black`, 'No') <> 'Si' AND COALESCE(i.`proppit_promocionado`, 'No') <> 'Si')";
      } elseif ($destacado === 'premium') {
        $where[] = "i.`promocion_premium` = 'Si'";
      } elseif ($destacado === 'portal_mercado_libre') {
        $where[] = "i.`mercado_libre_destacado` = 'Si'";
      } elseif ($destacado === 'portal_ciencuadras') {
        $where[] = "(i.`ciencuadras_destacado` = 'Si' OR i.`ciencuadras_ascendido` = 'Si')";
      } elseif ($destacado === 'portal_finca_raiz') {
        $where[] = "(i.`finca_raiz_silver` = 'Si' OR i.`finca_raiz_gold` = 'Si' OR i.`finca_raiz_black` = 'Si')";
      } elseif ($destacado === 'portal_proppit') {
        $where[] = "i.`proppit_promocionado` = 'Si'";
      } elseif (str_starts_with($destacado, 'producto_') && isset(self::PORTALS[substr($destacado, 9)])) {
        // Un producto exacto (Finca Raíz · Destacado Gold, Ciencuadras Ascendido…): su columna sale de PORTALS, nunca de la dirección.
        $where[] = 'i.`' . self::PORTALS[substr($destacado, 9)]['property_column'] . "` = 'Si'";
      } elseif ($destacado === 'solicitud_pendiente') {
        $where[] = 'EXISTS (SELECT 1 FROM `' . $this->db->table('skc_destacado_solicitudes') . "` s WHERE s.`codigo_inmueble` = i.`codigo` AND s.`estado` = 'pendiente')";
      }
    }

    // Video de YouTube: el enlace está en la columna video o en el postmeta video_del_inmueble (el que guardan el
    // formulario de Multimedia y la publicación desde el estudio de video).
    $video = trim((string) ($filters['video'] ?? ''));
    if ($video === 'con_video' || $video === 'sin_video') {
      $hasVideo = "(TRIM(COALESCE(i.`video`, '')) <> '' OR EXISTS (SELECT 1 FROM `" . $this->db->table('postmeta') . "` vm WHERE vm.`post_id` = i.`codigo` AND vm.`meta_key` = 'video_del_inmueble' AND TRIM(COALESCE(vm.`meta_value`, '')) <> ''))";
      $where[] = $video === 'con_video' ? $hasVideo : 'NOT ' . $hasVideo;
    }

    // Actualización (vencidos, por vencer, al día): solo aplica a los públicos, que son los que tienen plazo.
    $update = trim((string) ($filters['actualizacion'] ?? ''));
    if (isset(PropertyUpdateState::FILTERS[$update]) && in_array($subtab, self::UPDATE_VIEWS, true)) {
      $where[] = 'TRIM(i.`estado`) IN (' . implode(',', array_fill(0, count(self::STATUSES_PUBLIC), '?')) . ')';
      $args = array_merge($args, self::STATUSES_PUBLIC);
      $where[] = PropertyUpdateState::stateSql($update, $this->updateLimits());
    }

    $estado = trim((string) ($filters['estado'] ?? ''));
    if ($estado === self::ADVANCE_STATE) {
      $where[] = self::ADVANCE_SQL;
    } elseif ($estado === self::ATYPICAL_STATE) {
      // Borradores con su revisión de precio por m² abierta (en gerencia o enviada a actualizar).
      $in = implode(',', array_fill(0, count(self::STATUSES_PENDING), '?'));
      $where[] = "TRIM(i.`estado`) IN ({$in})";
      $args = array_merge($args, self::STATUSES_PENDING);
      $where[] = (new \SCM\Commercial\PriceReview\PriceReviewRepository($this->db))->openSql('i.`codigo`');
    } elseif ($estado !== '') {
      $where[] = 'TRIM(i.`estado`) = ?';
      $args[] = $estado;
      // En borrador (la píldora) no repite los códigos adelantados, que tienen la suya.
      if (CommercialPropertyEntryService::isDraftState($estado)) {
        $where[] = 'NOT ' . self::ADVANCE_SQL;
      }
    }

    $funcionarioId = trim((string) ($filters['id_funcionario'] ?? ''));
    // Mis inmuebles ya es de la persona: un funcionario en la dirección no debe vaciar la vista.
    if ($funcionarioId !== '' && $subtab !== 'mis_inmuebles') {
      $where[] = 'TRIM(i.`id_funcionario`) = ?';
      $args[] = $funcionarioId;
    }

    return [$where, $args];
  }

  /**
   * ORDER BY del listado según "Ordenar por" (filtro `orden`). Cada orden termina en `_ID` para que la paginación sea
   * estable. El precio es el del negocio filtrado; sin negocio, el de arriendo si el inmueble se arrienda y si no el de
   * venta. Los inmuebles sin precio van al final en los dos sentidos. "Vencidos primero" va del que lleva más días
   * pasado de su plazo al que más le falta; los no públicos (sin plazo) y los que no tienen fecha van al final.
   *
   * @param array<string,mixed> $filters
   * @param array<string,array{alerta:int,vencido:int}>|null $updateLimits Plazos de actualización; por defecto, los de fábrica.
   */
  public static function orderSql(array $filters, ?array $updateLimits = null): string
  {
    $sort = trim((string) ($filters['orden'] ?? ''));
    switch ($sort) {
      case 'recientes':
        $published = "TRIM(COALESCE(i.`fecha_publicacion`, ''))";
        $date = "(CASE WHEN {$published} REGEXP '^[0-9]{9,}$' THEN {$published} + 0"
          . " WHEN {$published} REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}' THEN COALESCE(UNIX_TIMESTAMP({$published}), 0)"
          . " ELSE COALESCE(UNIX_TIMESTAMP(i.`cct_created`), 0) END)";
        return "{$date} DESC, i.`_ID` DESC";
      case 'actualizado_desc':
        return PropertyUpdateState::referenceSql() . ' DESC, i.`_ID` DESC';
      case 'vencidos':
        $updated = PropertyUpdateState::referenceSql();
        $public = implode(',', array_map(static fn(string $state): string => "'" . str_replace("'", "''", $state) . "'", self::STATUSES_PUBLIC));
        return "(CASE WHEN TRIM(COALESCE(i.`estado`, '')) IN ({$public}) THEN 0 ELSE 1 END) ASC, (CASE WHEN {$updated} > 0 THEN 0 ELSE 1 END) ASC, ({$updated} + "
          . PropertyUpdateState::limitSql($updateLimits ?? CommercialSettingsService::propertyUpdateLimits(null), 'vencido') . ' * 86400) ASC, i.`_ID` ASC';
      case 'codigo_desc':
        return 'CAST(i.`codigo` AS UNSIGNED) DESC, i.`_ID` DESC';
      case 'codigo_asc':
        return 'CAST(i.`codigo` AS UNSIGNED) ASC, i.`_ID` ASC';
      case 'precio_asc':
      case 'precio_desc':
        $rent = PropertySearchFilters::number('i.`precio_arriendo`');
        $sale = PropertySearchFilters::number('i.`precio_venta`');
        $business = trim((string) ($filters['tipo_negocio'] ?? ''));
        $price = $business === 'Arriendo' ? $rent
          : ($business === 'Venta' ? $sale : "(CASE WHEN i.`tipo_negocio` LIKE '%Arriendo%' AND {$rent} > 0 THEN {$rent} ELSE {$sale} END)");
        $direction = $sort === 'precio_asc' ? 'ASC' : 'DESC';
        return "({$price} <= 0) ASC, {$price} {$direction}, i.`_ID` DESC";
      default:
        return "(CASE WHEN (i.`destacado` = 'Si' OR i.`marcado_destacado` = 'Si' OR i.`promocion_premium` = 'Si') THEN 1 ELSE 0 END) DESC,"
          . ' COALESCE(i.`fecha_destacado`, 0) DESC, i.`_ID` DESC';
    }
  }

  /**
   * Helper to build SQL condition for current user's properties.
   *
   * @return array{0: string, 1: array<int,mixed>}
   */
  private function buildMyScopeClauses(): array
  {
    $userId = Auth::userId();
    $employeeId = trim(Auth::employeeId());

    if ($employeeId === '' && $userId > 0) {
      $funcionarios = $this->db->table('jet_cct_funcionarios');
      $emp = $this->db->getVar("SELECT TRIM(COALESCE(`id_empleado`, '')) FROM `{$funcionarios}` WHERE `_ID` = ? LIMIT 1", [$userId]);
      $employeeId = trim((string) $emp);
    }

    if ($employeeId === '') {
      return ['1 = 0', []];
    }

    return ['TRIM(i.`id_funcionario`) = ?', [$employeeId]];
  }

  /**
   * Helper to check if a DB value is truthy / affirmative.
   */
  public static function isAffirmative(mixed $value): bool
  {
    $normalized = mb_strtolower(trim((string) $value));
    return in_array($normalized, ['1', 'si', 'sí', 'yes', 'true', 'activo', 'activa', 'destacado', 'promocionado'], true);
  }

  /**
   * Return list of active portal keys for a property.
   *
   * @param array<string,mixed> $property
   * @return array<int,array{key:string,label:string}>
   */
  public function getActivePortalKeys(array $property): array
  {
    $active = [];
    foreach (self::PORTALS as $portalKey => $pInfo) {
      if (self::isAffirmative($property[$pInfo['property_column']] ?? null)) {
        $active[] = ['key' => $portalKey, 'label' => $pInfo['label']];
      }
    }
    return $active;
  }

  /**
   * Pending highlight requests count for a specific employee.
   */
  private function countUserPendingRequests(string $employeeId): int
  {
    if ($employeeId === '') {
      return 0;
    }
    $table = $this->db->table('skc_destacado_solicitudes');
    try {
      return (int) $this->db->getVar("SELECT COUNT(*) FROM `{$table}` WHERE solicitado_por_id = ? AND estado = 'pendiente'", [$employeeId]);
    } catch (\Throwable) {
      return 0;
    }
  }

  /**
   * Requests made by a specific employee, joined with property data and resolved photos.
   *
   * @return array<int,array<string,mixed>>
   */
  public function getUserRequests(string $employeeId, int $limit = 150): array
  {
    if ($employeeId === '') {
      return [];
    }
    $requestsTable = $this->db->table('skc_destacado_solicitudes');
    $inmueblesTable = $this->db->table('jet_cct_inmuebles');
    $sql = "SELECT s.*, 
                   i.`_ID` AS inmueble_id, 
                   i.`tipo_inmueble`, 
                   i.`tipo_negocio`, 
                   i.`ciudad`, 
                   i.`barrio`, 
                   i.`direccion`, 
                   i.`estado` AS inmueble_estado,
                   i.`precio_arriendo`,
                   i.`precio_venta`,
                   i.`foto_portada`,
                   i.`galeria`
              FROM `{$requestsTable}` s
         LEFT JOIN `{$inmueblesTable}` i ON i.`_ID` = (SELECT MIN(x.`_ID`) FROM `{$inmueblesTable}` x WHERE x.`codigo` = s.`codigo_inmueble`)
             WHERE s.`solicitado_por_id` = ?
               -- Lo liberado que falta quitar del portal no es una solicitud suya (CommercialHighlights::confirmRemoved).
               AND s.`estado` NOT IN (?, ?)
          ORDER BY s.`requested_at` DESC
             LIMIT {$limit}";
    $rows = $this->db->getResults($sql, [$employeeId, CommercialHighlights::TO_REMOVE, CommercialHighlights::REMOVED]);
    return $this->attachPhotoUrls($rows);
  }

  /**
   * Cupos de destacados de la persona por portal (CommercialHighlights::quotas).
   *
   * @return array<string,array{label:string,assigned:int,used:int,pending:int,available:int,limit:int,portal_in_use:int}>
   */
  public function getUserQuotas(string $employeeId): array
  {
    return (new CommercialHighlights($this->db))->quotas($employeeId);
  }

  /**
   * Active pending requests for a specific property.
   *
   * @return array<int,array<string,mixed>>
   */
  public function getPropertyPendingRequests(string $code): array
  {
    if ($code === '') {
      return [];
    }
    $reqTable = $this->db->table('skc_destacado_solicitudes');
    try {
      return $this->db->getResults("SELECT * FROM `{$reqTable}` WHERE codigo_inmueble = ? AND estado = 'pendiente' ORDER BY requested_at DESC", [$code]);
    } catch (\Throwable) {
      return [];
    }
  }

  /**
   * Property highlight history from wp_jet_cct_inmuebles_destacados.
   *
   * @return array<int,array<string,mixed>>
   */
  public function getPropertyHighlightHistory(string $code): array
  {
    if ($code === '') {
      return [];
    }
    $histTable = $this->db->table('jet_cct_inmuebles_destacados');
    return $this->db->getResults("SELECT * FROM `{$histTable}` WHERE id_inmueble = ? ORDER BY _ID DESC LIMIT 20", [$code]);
  }

  /**
   * Estados que se pueden elegir al cambiar el estado de un inmueble desde el listado: los valores canónicos que usan
   * el CCT y el post type (el sitio web publica solo "Publico").
   */
  public const EDITABLE_STATUSES = [
    'Publico',
    'En borrador',
    'En cierre',
    'En proceso de cierre',
    'Ocupado',
    'Arrendado',
    'Vendido',
    'Desistido',
    'Vetado',
    'No publicar',
  ];

  /**
   * Cambia el estado del inmueble en el CCT (jet_cct_inmuebles.estado) y en el post type (meta "estado" del post cuyo
   * ID es el código), y deja el cambio en el historial del inmueble. Con $ownerEmployeeId solo cambia los inmuebles de
   * esa persona. A Público no se llega por aquí: publicar revisa la portada, el video, los datos y el precio por m²
   * (CommercialPropertyOperationService::publish), también cuando se cae un cierre y vuelve a estar disponible.
   *
   * @return array{ok:bool,message:string,estado?:string,anterior?:string}
   */
  public function changeStatus(string $code, string $state, string $observation, string $employeeId, string $employeeName, ?string $ownerEmployeeId = null): array
  {
    $code = trim($code);
    $state = trim($state);
    $observation = trim($observation);
    if ($code === '') {
      return ['ok' => false, 'message' => 'Inmueble no válido.'];
    }
    if (!in_array($state, self::EDITABLE_STATUSES, true)) {
      return ['ok' => false, 'message' => 'Elige un estado válido.'];
    }

    $inmTable = $this->db->table('jet_cct_inmuebles');
    $prop = \SCM\Support\PropertyIdentity::find($this->db, $code, '`_ID`, `codigo`, `estado`, `id_funcionario`', true);
    if (!is_array($prop) || $prop === []) {
      return ['ok' => false, 'message' => 'Inmueble no encontrado.'];
    }
    if ($ownerEmployeeId !== null && (trim($ownerEmployeeId) === '' || trim((string) ($prop['id_funcionario'] ?? '')) !== trim($ownerEmployeeId))) {
      return ['ok' => false, 'message' => 'Solo puedes cambiar el estado de tus inmuebles.'];
    }

    $previous = trim((string) ($prop['estado'] ?? ''));
    if ($previous === $state) {
      return ['ok' => false, 'message' => 'El inmueble ya está en estado "' . $state . '".'];
    }
    if (in_array($state, self::STATUSES_PUBLIC, true)) {
      return ['ok' => false, 'message' => 'Para dejarlo Público usa «Publicar inmueble»: revisa la portada, el video, los datos y el precio antes de que salga en la web.'];
    }

    $propId = (int) $prop['_ID'];
    $propCode = trim((string) ($prop['codigo'] ?? '')) !== '' ? trim((string) $prop['codigo']) : (string) $propId;
    $now = time();
    $nowSql = date('Y-m-d H:i:s', $now);

    $pdo = $this->db->pdo();
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
      $pdo->beginTransaction();
    }
    try {
      $this->db->update($inmTable, ['estado' => $state, 'cct_modified' => $nowSql], ['_ID' => $propId]);

      // El post type del inmueble: su ID es el código y el sitio web lee el meta "estado".
      if (ctype_digit($propCode)) {
        $postmeta = $this->db->table('postmeta');
        $postId = (int) $propCode;
        $metaId = (int) $this->db->getVar("SELECT `meta_id` FROM `{$postmeta}` WHERE `post_id` = ? AND `meta_key` = 'estado' LIMIT 1", [$postId]);
        if ($metaId > 0) {
          $this->db->update($postmeta, ['meta_value' => $state], ['meta_id' => $metaId]);
        } else {
          $this->db->insert($postmeta, ['post_id' => $postId, 'meta_key' => 'estado', 'meta_value' => $state]);
        }
      }

      $this->db->insert($this->db->table('jet_cct_historial_del_inmueble'), [
        'fecha' => $now,
        'id_inmueble' => $propCode,
        'id_empleado' => $employeeId,
        'funcionario' => $employeeName,
        'tipo_reporte' => 'Cambio de estado',
        'observacion' => 'Cambio de estado del inmueble: "' . ($previous !== '' ? $previous : 'Sin estado') . '" → "' . $state . '".' . ($observation !== '' ? ' Observación: ' . $observation : ''),
        'cct_author_id' => $employeeId,
        'cct_created' => $nowSql,
        'cct_modified' => $nowSql,
      ]);
      if ($ownTransaction) {
        $pdo->commit();
      }
    } catch (\Throwable $error) {
      if ($ownTransaction) {
        $pdo->rollBack();
      }
      throw $error;
    }

    return ['ok' => true, 'message' => 'El inmueble #' . $propCode . ' quedó en estado "' . $state . '".', 'estado' => $state, 'anterior' => $previous];
  }

}
