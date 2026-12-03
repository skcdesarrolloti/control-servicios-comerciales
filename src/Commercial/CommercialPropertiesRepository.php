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
      'label' => 'Proppit',
      'property_column' => 'proppit_promocionado',
      'history_column' => 'proppit_promocionados',
    ],
    'ciencuadras_ascendidos' => [
      'label' => 'Ciencuadras Ascendido',
      'property_column' => 'ciencuadras_ascendido',
      'history_column' => 'ciencuadras_ascendidos',
    ],
    'ciencuadras_destacados' => [
      'label' => 'Ciencuadras Destacado',
      'property_column' => 'ciencuadras_destacado',
      'history_column' => 'ciencuadras_destacados',
    ],
    'finca_raiz_silver' => [
      'label' => 'Finca Raiz Silver',
      'property_column' => 'finca_raiz_silver',
      'history_column' => 'finca_raiz_silver',
    ],
    'finca_raiz_gold' => [
      'label' => 'Finca Raiz Gold',
      'property_column' => 'finca_raiz_gold',
      'history_column' => 'finca_raiz_gold',
    ],
    'finca_raiz_black' => [
      'label' => 'Finca Raiz Black',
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

  /** Opciones de "Ordenar por" en los listados de inmuebles; '' es el orden de siempre (destacados primero). */
  public const SORTS = [
    '' => 'Destacados primero',
    'recientes' => 'Más recientes',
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

  private Database $db;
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

    // Total count
    $totalSql = "SELECT COUNT(*) FROM `{$table}` i {$whereSql}";
    $total = (int) $this->db->getVar($totalSql, $args);

    if ($total === 0) {
      return [
        'rows' => [],
        'total' => 0,
        'status_counts' => $statusCounts,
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
          ORDER BY " . self::orderSql($filters) . "
             LIMIT {$perPage} OFFSET {$offset}";

    $rows = $this->db->getResults($sql, $args);

    // Batch resolve cover photos
    $rows = $this->attachPhotoUrls($rows);
    $rows = $this->attachAdminIncluded($rows);

    $from = $offset + 1;
    $to = min($total, $offset + count($rows));

    return [
      'rows' => $rows,
      'total' => $total,
      'status_counts' => $statusCounts,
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
      "SELECT TRIM(COALESCE(i.`estado`, '')) AS estado, COUNT(*) AS total FROM `{$table}` i"
      . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '')
      . " GROUP BY TRIM(COALESCE(i.`estado`, ''))",
      $args
    );
    $counts = array_column($rows, 'total', 'estado');
    $known = array_flip(array_merge(self::STATUSES_PUBLIC, self::STATUSES_PENDING, self::STATUSES_NON_PUBLIC));
    uksort($counts, static fn($a, $b): int => [$known[$a] ?? PHP_INT_MAX, (string) $a] <=> [$known[$b] ?? PHP_INT_MAX, (string) $b]);
    return array_map('intval', $counts);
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
    $publicIn = implode(',', array_fill(0, count(self::STATUSES_PUBLIC), '?'));
    $pendingIn = implode(',', array_fill(0, count(self::STATUSES_PENDING), '?'));
    $nonPublicIn = implode(',', array_fill(0, count(self::STATUSES_NON_PUBLIC), '?'));
    $args = array_merge(self::STATUSES_PUBLIC, self::STATUSES_PENDING, self::STATUSES_NON_PUBLIC, $canSeeAll ? [] : $myArgs, $myArgs);

    try {
      $row = $this->db->getRow(
        "SELECT SUM(CASE WHEN TRIM(i.`estado`) IN ({$publicIn}) THEN 1 ELSE 0 END) AS publicos,
                SUM(CASE WHEN TRIM(i.`estado`) IN ({$pendingIn}) THEN 1 ELSE 0 END) AS pendientes,
                SUM(CASE WHEN TRIM(i.`estado`) IN ({$nonPublicIn}) THEN 1 ELSE 0 END) AS no_publicos,
                SUM(CASE WHEN {$featured} THEN 1 ELSE 0 END) AS destacados,
                SUM(CASE WHEN {$myWhere} THEN 1 ELSE 0 END) AS mis_inmuebles,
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
    try {
      return $requests + ['inmuebles.negocio_desistido' => (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('jet_cct_inmuebles') . '` i WHERE ' . implode(' AND ', $where), $args)];
    } catch (\Throwable $error) {
      error_log('[commercial-properties] No se pudo contar Negocio desistido: ' . $error->getMessage());
      return $requests;
    }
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

    $isNumeric = is_numeric($identifier);
    $where = $isNumeric ? '(i.`_ID` = ? OR i.`codigo` = ?)' : 'i.`codigo` = ?';
    $args = $isNumeric ? [(int) $identifier, (string) $identifier] : [(string) $identifier];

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
             WHERE {$where}
             LIMIT 1";

    $property = $this->db->getRow($sql, $args);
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
    $property = $this->attachAdminIncluded([$property])[0];
    $property = $this->attachRegistryMeta($property);
    $property['foto_portada_url'] = $coverUrl;
    $property['galeria_urls'] = $galleryUrls;
    $property['amenities_map'] = $this->amenitiesIconMap();
    if (!$withHighlights) {
      return $property;
    }
    $property['active_portals'] = $this->getActivePortalKeys($property);
    $property['highlight_history'] = $this->getPropertyHighlightHistory($propertyCode);
    $employeeId = trim(Auth::employeeId());
    if ($employeeId === '' && Auth::userId() > 0) {
      $funcionarios = $this->db->table('jet_cct_funcionarios');
      $emp = $this->db->getVar("SELECT TRIM(COALESCE(`id_empleado`, '')) FROM `{$funcionarios}` WHERE `_ID` = ? LIMIT 1", [Auth::userId()]);
      $employeeId = trim((string) $emp);
    }
    $property['user_quotas'] = $this->getUserQuotas($employeeId);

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

  /**
   * "Administración incluida" está en el post del inmueble (meta administracion-incluida, post_id = código), no en
   * jet_cct_inmuebles: se trae en una sola consulta para todas las filas (texto de WhatsApp de la tarjeta y la ficha).
   * Si no se puede leer, las filas quedan como estaban.
   * @param array<int,array<string,mixed>> $rows
   * @return array<int,array<string,mixed>>
   */
  private function attachAdminIncluded(array $rows): array
  {
    $codes = [];
    foreach ($rows as $row) {
      $code = trim((string) ($row['codigo'] ?? ''));
      if ($code !== '' && ctype_digit($code)) {
        $codes[$code] = (int) $code;
      }
    }
    if ($codes === []) {
      return $rows;
    }
    try {
      $postmeta = $this->db->table('postmeta');
      $in = implode(',', array_fill(0, count($codes), '?'));
      $meta = [];
      foreach ($this->db->getResults("SELECT `post_id`, `meta_value` FROM `{$postmeta}` WHERE `meta_key` = 'administracion-incluida' AND `post_id` IN ({$in})", array_values($codes)) as $item) {
        $meta[(string) (int) ($item['post_id'] ?? 0)] = (string) ($item['meta_value'] ?? '');
      }
    } catch (\Throwable $error) {
      error_log('[commercial-properties] No se pudo leer administración incluida: ' . $error->getMessage());
      return $rows;
    }
    foreach ($rows as &$row) {
      $code = trim((string) ($row['codigo'] ?? ''));
      if (isset($meta[$code])) {
        $row['administracion_incluida'] = $meta[$code];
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
      }
    }

    $estado = trim((string) ($filters['estado'] ?? ''));
    if ($estado !== '') {
      $where[] = 'TRIM(i.`estado`) = ?';
      $args[] = $estado;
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
   * venta. Los inmuebles sin precio van al final en los dos sentidos.
   *
   * @param array<string,mixed> $filters
   */
  public static function orderSql(array $filters): string
  {
    $sort = trim((string) ($filters['orden'] ?? ''));
    switch ($sort) {
      case 'recientes':
        $published = "TRIM(COALESCE(i.`fecha_publicacion`, ''))";
        $date = "(CASE WHEN {$published} REGEXP '^[0-9]{9,}$' THEN {$published} + 0"
          . " WHEN {$published} REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}' THEN COALESCE(UNIX_TIMESTAMP({$published}), 0)"
          . " ELSE COALESCE(UNIX_TIMESTAMP(i.`cct_created`), 0) END)";
        return "{$date} DESC, i.`_ID` DESC";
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
   * Count pending highlight requests.
   */
  public function countPendingRequests(): int
  {
    $table = $this->db->table('skc_destacado_solicitudes');
    try {
      return (int) $this->db->getVar("SELECT COUNT(*) FROM `{$table}` WHERE estado = 'pendiente'");
    } catch (\Throwable $e) {
      return 0;
    }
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
   * Pending highlight requests joined with property info.
   *
   * @return array<int,array<string,mixed>>
   */
  public function getPendingRequests(int $limit = 100): array
  {
    $requestsTable = $this->db->table('skc_destacado_solicitudes');
    $inmueblesTable = $this->db->table('jet_cct_inmuebles');
    $sql = "SELECT s.*, i.`tipo_inmueble`, i.`tipo_negocio`, i.`ciudad`, i.`barrio`, i.`direccion`, i.`estado` AS inmueble_estado, i.`foto_portada`
              FROM `{$requestsTable}` s
         LEFT JOIN `{$inmueblesTable}` i ON i.`codigo` = s.`codigo_inmueble`
             WHERE s.`estado` = 'pendiente'
          ORDER BY s.`requested_at` ASC, s.`id` ASC
             LIMIT {$limit}";
    return $this->db->getResults($sql);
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
         LEFT JOIN `{$inmueblesTable}` i ON (i.`codigo` = s.`codigo_inmueble` OR CAST(i.`_ID` AS CHAR) = s.`codigo_inmueble`)
             WHERE s.`solicitado_por_id` = ?
          ORDER BY s.`requested_at` DESC
             LIMIT {$limit}";
    $rows = $this->db->getResults($sql, [$employeeId]);
    return $this->attachPhotoUrls($rows);
  }

  /**
   * Cancel/delete a pending highlight request.
   *
   * @return array{ok:bool,message:string}
   */
  public function cancelHighlightRequest(int $requestId, string $employeeId): array
  {
    if ($requestId <= 0) {
      return ['ok' => false, 'message' => 'ID de solicitud no válido.'];
    }
    $table = $this->db->table('skc_destacado_solicitudes');
    $req = $this->db->getRow("SELECT * FROM `{$table}` WHERE id = ? LIMIT 1", [$requestId]);
    if (!$req) {
      return ['ok' => false, 'message' => 'Solicitud no encontrada.'];
    }
    if ($req['estado'] !== 'pendiente') {
      return ['ok' => false, 'message' => 'Solo se pueden cancelar solicitudes pendientes.'];
    }
    if ($employeeId !== '' && trim((string) ($req['solicitado_por_id'] ?? '')) !== $employeeId) {
      return ['ok' => false, 'message' => 'No tienes permiso para cancelar esta solicitud.'];
    }
    $this->db->query("DELETE FROM `{$table}` WHERE id = ?", [$requestId]);
    return ['ok' => true, 'message' => 'Solicitud cancelada correctamente.'];
  }

  /**
   * Quotas allocated vs used vs pending for a specific employee.
   *
   * @return array<string,array{label:string,assigned:int,used:int,pending:int,available:int}>
   */
  public function getUserQuotas(string $employeeId): array
  {
    $empty = [];
    foreach (self::PORTALS as $k => $info) {
      $empty[$k] = ['label' => $info['label'], 'assigned' => 0, 'used' => 0, 'pending' => 0, 'available' => 0];
    }
    if ($employeeId === '') {
      return $empty;
    }

    $funcTable = $this->db->table('jet_cct_funcionarios');
    $inmTable = $this->db->table('jet_cct_inmuebles');
    $reqTable = $this->db->table('skc_destacado_solicitudes');
    $cols = implode(', ', array_keys(self::PORTALS));
    $row = $this->db->getRow("SELECT {$cols} FROM `{$funcTable}` WHERE id_empleado = ? LIMIT 1", [$employeeId]);
    if (!$row) {
      return $empty;
    }

    $res = [];
    foreach (self::PORTALS as $portalKey => $pInfo) {
      $assigned = max(0, (int) ($row[$portalKey] ?? 0));
      $pCol = $pInfo['property_column'];
      $used = (int) $this->db->getVar("SELECT COUNT(*) FROM `{$inmTable}` WHERE TRIM(id_funcionario) = ? AND `{$pCol}` = 'Si' AND estado = 'Publico'", [$employeeId]);
      $pending = (int) $this->db->getVar("SELECT COUNT(*) FROM `{$reqTable}` WHERE solicitado_por_id = ? AND portal = ? AND estado = 'pendiente'", [$employeeId, $portalKey]);
      $available = max(0, $assigned - $used - $pending);
      $res[$portalKey] = [
        'label' => $pInfo['label'],
        'assigned' => $assigned,
        'used' => $used,
        'pending' => $pending,
        'available' => $available,
      ];
    }
    return $res;
  }

  /**
   * All active officials and their quota columns, plus totals and configured limits.
   *
   * @return array<string,mixed>
   */
  public function getAllQuotasSummary(): array
  {
    $funcTable = $this->db->table('jet_cct_funcionarios');
    $cols = implode(', ', array_keys(self::PORTALS));
    $sql = "SELECT _ID, id_empleado, nombre, rol, gestion, activo, {$cols}
              FROM `{$funcTable}`
             WHERE activo = 'Si' AND id_empleado IS NOT NULL AND TRIM(id_empleado) <> ''
          ORDER BY nombre ASC";
    $quotas = $this->db->getResults($sql);

    $totals = array_fill_keys(array_keys(self::PORTALS), 0);
    foreach ($quotas as $emp) {
      foreach (array_keys(self::PORTALS) as $k) {
        $totals[$k] += (int) ($emp[$k] ?? 0);
      }
    }

    $limits = array_fill_keys(array_keys(self::PORTALS), 0);
    try {
      $confTable = $this->db->table('jet_cct_confi_sistema');
      $keys = array_keys(self::PORTALS);
      $placeholders = implode(',', array_fill(0, count($keys), '?'));
      $rows = $this->db->getResults("SELECT funcion, valor FROM `{$confTable}` WHERE funcion IN ({$placeholders})", $keys);
      foreach ($rows as $r) {
        $k = (string) ($r['funcion'] ?? '');
        if (array_key_exists($k, $limits)) {
          $limits[$k] = max(0, (int) ($r['valor'] ?? 0));
        }
      }
    } catch (\Throwable) {
      // Fallback
    }

    return [
      'quotas' => $quotas,
      'totals' => $totals,
      'limits' => $limits,
      'grand_total' => array_sum($totals),
      'grand_limit' => array_sum($limits),
    ];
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
    return $this->db->getResults("SELECT * FROM `{$reqTable}` WHERE codigo_inmueble = ? AND estado = 'pendiente' ORDER BY requested_at DESC", [$code]);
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
   * Request property highlight in a portal.
   *
   * @return array{ok:bool,message:string}
   */
  public function requestHighlight(string $code, string $portal, string $reason, string $oportunidad, string $negociable, string $employeeId, string $employeeName): array
  {
    if (!isset(self::PORTALS[$portal])) {
      return ['ok' => false, 'message' => 'Portal no válido.'];
    }
    if ($code === '' || $reason === '') {
      return ['ok' => false, 'message' => 'Complete el inmueble, portal y motivo.'];
    }

    $inmTable = $this->db->table('jet_cct_inmuebles');
    $reqTable = $this->db->table('skc_destacado_solicitudes');

    $pCol = self::PORTALS[$portal]['property_column'];
    $prop = $this->db->getRow("SELECT _ID, codigo, estado, `{$pCol}` FROM `{$inmTable}` WHERE codigo = ? OR _ID = ? LIMIT 1", [$code, is_numeric($code) ? (int) $code : 0]);
    if (!$prop) {
      return ['ok' => false, 'message' => 'Inmueble no encontrado.'];
    }
    if (trim((string) ($prop[$pCol] ?? '')) === 'Si') {
      return ['ok' => false, 'message' => 'El inmueble ya se encuentra destacado en ' . self::PORTALS[$portal]['label'] . '.'];
    }

    $active = $this->db->getVar("SELECT COUNT(*) FROM `{$reqTable}` WHERE codigo_inmueble = ? AND portal = ? AND estado = 'pendiente'", [$code, $portal]);
    if ((int) $active > 0) {
      return ['ok' => false, 'message' => 'Ya existe una solicitud pendiente para este portal.'];
    }

    if ($employeeId === '') {
      $employeeId = trim(Auth::employeeId());
      if ($employeeId === '' && Auth::userId() > 0) {
        $funcionarios = $this->db->table('jet_cct_funcionarios');
        $emp = $this->db->getVar("SELECT TRIM(COALESCE(`id_empleado`, '')) FROM `{$funcionarios}` WHERE `_ID` = ? LIMIT 1", [Auth::userId()]);
        $employeeId = trim((string) $emp);
      }
    }

    $quotas = $this->getUserQuotas($employeeId);
    $avail = (int) ($quotas[$portal]['available'] ?? 0);
    if ($avail <= 0) {
      return ['ok' => false, 'message' => 'No cuentas con cupos disponibles en ' . self::PORTALS[$portal]['label'] . '.'];
    }

    $now = date('Y-m-d H:i:s');
    $this->db->query("INSERT INTO `{$reqTable}` (codigo_inmueble, inmueble_id, portal, razon, oportunidad, negociable, estado, solicitado_por_id, solicitado_por_nombre, quota_consumida, requested_at)
      VALUES (?, ?, ?, ?, ?, ?, 'pendiente', ?, ?, 'No', ?)", [
      (string) ($prop['codigo'] ?: $prop['_ID']),
      (int) $prop['_ID'],
      $portal,
      $reason,
      $oportunidad === 'Si' ? 'Si' : 'No',
      $negociable === 'Si' ? 'Si' : 'No',
      $employeeId,
      $employeeName,
      $now,
    ]);

    $this->db->query("UPDATE `{$inmTable}` SET marcado_destacado = 'Si', fecha_destacado = ? WHERE _ID = ?", [time(), $prop['_ID']]);

    return ['ok' => true, 'message' => 'Solicitud de destacado para ' . self::PORTALS[$portal]['label'] . ' enviada con éxito.'];
  }

  /**
   * Complete/approve a highlight request.
   *
   * @return array{ok:bool,message:string}
   */
  public function completeHighlightRequest(int $requestId, string $employeeId, string $employeeName): array
  {
    $reqTable = $this->db->table('skc_destacado_solicitudes');
    $inmTable = $this->db->table('jet_cct_inmuebles');
    $histTable = $this->db->table('jet_cct_inmuebles_destacados');
    $opsHistTable = $this->db->table('jet_cct_historial_del_inmueble');

    $req = $this->db->getRow("SELECT * FROM `{$reqTable}` WHERE id = ? AND estado = 'pendiente' LIMIT 1", [$requestId]);
    if (!$req) {
      return ['ok' => false, 'message' => 'La solicitud no existe o ya no está pendiente.'];
    }

    $portal = (string) ($req['portal'] ?? '');
    if (!isset(self::PORTALS[$portal])) {
      return ['ok' => false, 'message' => 'Portal inválido.'];
    }
    $portalInfo = self::PORTALS[$portal];
    $code = (string) $req['codigo_inmueble'];

    $prop = $this->db->getRow("SELECT _ID, codigo FROM `{$inmTable}` WHERE codigo = ? OR _ID = ? LIMIT 1", [$code, is_numeric($code) ? (int) $code : 0]);
    if (!$prop) {
      return ['ok' => false, 'message' => 'Inmueble asociado no encontrado.'];
    }

    $now = time();
    $propId = (int) $prop['_ID'];
    $propCode = (string) ($prop['codigo'] ?: $prop['_ID']);

    // Update request
    $this->db->query("UPDATE `{$reqTable}` SET estado = 'destacado', completado_por_id = ?, completado_por_nombre = ?, completed_at = NOW() WHERE id = ?", [
      $employeeId,
      $employeeName,
      $requestId,
    ]);

    // Update property
    $this->db->query("UPDATE `{$inmTable}` SET fecha_destacado = ?, oportunidad = ?, negociable = ?, destacado = 'Si', `{$portalInfo['property_column']}` = 'Si' WHERE _ID = ?", [
      $now,
      (string) ($req['oportunidad'] ?? 'No'),
      (string) ($req['negociable'] ?? 'No'),
      $propId,
    ]);

    // Check if remaining pending requests
    $remPending = (int) $this->db->getVar("SELECT COUNT(*) FROM `{$reqTable}` WHERE codigo_inmueble = ? AND estado = 'pendiente'", [$propCode]);
    if ($remPending === 0) {
      $this->db->query("UPDATE `{$inmTable}` SET marcado_destacado = 'No' WHERE _ID = ?", [$propId]);
    }

    // Insert history in wp_jet_cct_inmuebles_destacados
    $veces = (int) $this->db->getVar("SELECT MAX(CAST(veces_destacado AS UNSIGNED)) FROM `{$histTable}` WHERE id_inmueble = ?", [$propCode]) + 1;
    $this->db->query("INSERT INTO `{$histTable}` (fecha, id_inmueble, id_empleado, empleado, cct_author_id, cct_created, observacion_destacado, veces_destacado, oportunidad, negociable, `{$portalInfo['history_column']}`)
      VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, 'Si')", [
      $now,
      $propCode,
      (string) ($req['solicitado_por_id'] ?? $employeeId),
      (string) ($req['solicitado_por_nombre'] ?? $employeeName),
      (int) ($employeeId ?: 1),
      (string) ($req['razon'] ?? 'Destacado'),
      $veces,
      (string) ($req['oportunidad'] ?? 'No'),
      (string) ($req['negociable'] ?? 'No'),
    ]);

    // Insert into operational history
    $this->db->query("INSERT INTO `{$opsHistTable}` (fecha, id_inmueble, id_empleado, funcionario, tipo_reporte, observacion, cct_author_id, cct_created, cct_modified)
      VALUES (?, ?, ?, ?, 'Destacado', ?, ?, NOW(), NOW())", [
      $now,
      $propCode,
      $employeeId,
      $employeeName,
      'Se activó el destacado en ' . $portalInfo['label'] . '. Razón: ' . ($req['razon'] ?? 'Aprobado'),
      (int) ($employeeId ?: 1),
    ]);

    return ['ok' => true, 'message' => 'Solicitud completada y destacado activado en ' . $portalInfo['label'] . '.'];
  }

  /**
   * Release highlight for a property and portal.
   *
   * @return array{ok:bool,message:string}
   */
  public function releaseHighlight(string $code, string $portal, string $employeeId, string $employeeName): array
  {
    $inmTable = $this->db->table('jet_cct_inmuebles');
    $opsHistTable = $this->db->table('jet_cct_historial_del_inmueble');

    $prop = $this->db->getRow("SELECT * FROM `{$inmTable}` WHERE codigo = ? OR _ID = ? LIMIT 1", [$code, is_numeric($code) ? (int) $code : 0]);
    if (!$prop) {
      return ['ok' => false, 'message' => 'Inmueble no encontrado.'];
    }

    $activePortals = $this->getActivePortalKeys($prop);
    if ($portal === '' && count($activePortals) === 1) {
      $portal = (string) $activePortals[0]['key'];
    }

    if ($portal === 'all' || $portal === 'todos') {
      $propId = (int) $prop['_ID'];
      $propCode = (string) ($prop['codigo'] ?: $prop['_ID']);
      $updates = [];
      foreach (self::PORTALS as $pInfo) {
        $updates[] = "`{$pInfo['property_column']}` = 'No'";
      }
      $updatesSql = implode(', ', $updates);
      $this->db->query("UPDATE `{$inmTable}` SET {$updatesSql}, destacado = 'No', marcado_destacado = 'No', fecha_destacado = NULL WHERE _ID = ?", [$propId]);

      $now = time();
      $this->db->query("INSERT INTO `{$opsHistTable}` (fecha, id_inmueble, id_empleado, funcionario, tipo_reporte, observacion, cct_author_id, cct_created, cct_modified)
        VALUES (?, ?, ?, ?, 'Destacado', ?, ?, NOW(), NOW())", [
        $now,
        $propCode,
        $employeeId,
        $employeeName,
        'Se liberaron todos los cupos de destacados del inmueble.',
        (int) ($employeeId ?: 1),
      ]);
      return ['ok' => true, 'message' => 'Se han liberado todos los cupos de destacados del inmueble.'];
    }

    if (!isset(self::PORTALS[$portal])) {
      return ['ok' => false, 'message' => 'Portal no válido.'];
    }
    $portalInfo = self::PORTALS[$portal];
    $propId = (int) $prop['_ID'];
    $propCode = (string) ($prop['codigo'] ?: $prop['_ID']);

    // Check if other portals remain active
    $remaining = false;
    foreach (self::PORTALS as $k => $info) {
      if ($k !== $portal && self::isAffirmative($prop[$info['property_column']] ?? '')) {
        $remaining = true;
        break;
      }
    }

    $reqTable = $this->db->table('skc_destacado_solicitudes');
    $hasPending = (int) $this->db->getVar("SELECT COUNT(*) FROM `{$reqTable}` WHERE codigo_inmueble = ? AND estado = 'pendiente'", [$propCode]) > 0;

    $now = time();
    $this->db->query("UPDATE `{$inmTable}` SET `{$portalInfo['property_column']}` = 'No', destacado = ?, marcado_destacado = ?, fecha_destacado = ? WHERE _ID = ?", [
      $remaining ? 'Si' : 'No',
      ($remaining || $hasPending) ? 'Si' : 'No',
      ($remaining || $hasPending) ? ($prop['fecha_destacado'] ?? $now) : null,
      $propId,
    ]);

    // Insert into operational history
    $this->db->query("INSERT INTO `{$opsHistTable}` (fecha, id_inmueble, id_empleado, funcionario, tipo_reporte, observacion, cct_author_id, cct_created, cct_modified)
      VALUES (?, ?, ?, ?, 'Destacado', ?, ?, NOW(), NOW())", [
      $now,
      $propCode,
      $employeeId,
      $employeeName,
      'Se liberó el cupo de destacado de ' . $portalInfo['label'] . ($remaining ? '. Los demás portales permanecen activos.' : '.'),
      (int) ($employeeId ?: 1),
    ]);

    return ['ok' => true, 'message' => 'Cupo de ' . $portalInfo['label'] . ' liberado correctamente.'];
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
   * esa persona.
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
    $prop = $this->db->getRow("SELECT `_ID`, `codigo`, `estado`, `id_funcionario` FROM `{$inmTable}` WHERE `codigo` = ? OR `_ID` = ? LIMIT 1", [$code, ctype_digit($code) ? (int) $code : 0]);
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

  /**
   * Toggle Promoción Premium for property and sync with WordPress post meta.
   *
   * @return array{ok:bool,message:string}
   */
  public function togglePremium(string $code, string $value, string $employeeId, string $employeeName): array
  {
    $value = $value === 'Si' ? 'Si' : 'No';
    $inmTable = $this->db->table('jet_cct_inmuebles');
    $postmetaTable = $this->db->table('postmeta');
    $opsHistTable = $this->db->table('jet_cct_historial_del_inmueble');

    $prop = $this->db->getRow("SELECT _ID, codigo, estado, estrato, promocion_premium FROM `{$inmTable}` WHERE codigo = ? OR _ID = ? LIMIT 1", [$code, is_numeric($code) ? (int) $code : 0]);
    if (!$prop) {
      return ['ok' => false, 'message' => 'Inmueble no encontrado.'];
    }

    $propId = (int) $prop['_ID'];
    $propCode = (string) ($prop['codigo'] ?: $prop['_ID']);

    $this->db->query("UPDATE `{$inmTable}` SET promocion_premium = ? WHERE _ID = ?", [$value, $propId]);

    // Sync with WordPress postmeta
    if (is_numeric($propCode)) {
      $postId = (int) $propCode;
      $metaId = (int) $this->db->getVar("SELECT meta_id FROM `{$postmetaTable}` WHERE post_id = ? AND meta_key = 'inmueble-premium' LIMIT 1", [$postId]);
      if ($metaId > 0) {
        $this->db->query("UPDATE `{$postmetaTable}` SET meta_value = ? WHERE meta_id = ?", [$value, $metaId]);
      } else {
        $this->db->query("INSERT INTO `{$postmetaTable}` (post_id, meta_key, meta_value) VALUES (?, 'inmueble-premium', ?)", [$postId, $value]);
      }
    }

    // Insert into operational history
    $obs = $value === 'Si' ? 'El inmueble fue marcado para Promoción Premium.' : 'El inmueble fue retirado de Promoción Premium.';
    $this->db->query("INSERT INTO `{$opsHistTable}` (fecha, id_inmueble, id_empleado, funcionario, tipo_reporte, observacion, cct_author_id, cct_created, cct_modified)
      VALUES (?, ?, ?, ?, 'Promoción premium', ?, ?, NOW(), NOW())", [
      time(),
      $propCode,
      $employeeId,
      $employeeName,
      $obs,
      (int) ($employeeId ?: 1),
    ]);

    return [
      'ok' => true,
      'is_premium' => $value === 'Si',
      'message' => $value === 'Si' ? 'Inmueble marcado como Promoción Premium.' : 'Inmueble retirado de Promoción Premium.',
    ];
  }
}
