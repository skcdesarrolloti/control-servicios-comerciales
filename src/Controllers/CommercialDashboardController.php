<?php

declare(strict_types=1);

namespace SCM\Controllers;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialCalendarService;
use SCM\Commercial\CommercialNotificationsService;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Core\Csrf;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialDashboardView;

final class CommercialDashboardController
{
  private Database $db;
  private Settings $settings;
  private Csrf $csrf;
  /** @var array<string,mixed> */
  private array $config;

  /** @param array<string,mixed> $config */
  public function __construct(Database $db, Settings $settings, Csrf $csrf, array $config)
  {
    $this->db = $db;
    $this->settings = $settings;
    $this->csrf = $csrf;
    $this->config = $config;
  }

  /** @param array<string,mixed> $input */
  public function render(array $input): string
  {
    // Las postergadas cuya fecha para retomar llegó vuelven a Nuevo (respaldo del cron bin/resume-postponed-tasks.php).
    (new \SCM\Commercial\CommercialPostponedResumer($this->db, $this->settings))->runThrottled();
    $repository = new CommercialTicketsRepository($this->db);
    $adminCargos = is_array($this->config['dashboard_admin_cargos'] ?? null) ? $this->config['dashboard_admin_cargos'] : ['11', '12', '13', '14'];
    $defaultCommercialEmployeeCargos = is_array($this->config['commercial_employee_cargos'] ?? null) ? $this->config['commercial_employee_cargos'] : ['1', '6', '9', '10', '11', '12', '13', '14', '17'];
    $commercialEmployeeCargos = $this->configuredCargoIds('commercial_employee_cargos', $defaultCommercialEmployeeCargos);
    $policy = new CommercialAccessPolicy($this->settings, $this->db, $adminCargos);
    // El Inicio muestra el popup de pendientes de Precaptación, que se arma con el mismo módulo del listado.
    if ($policy->canView('precaptacion') && !\SCM\Precaptacion\Module::ready()) {
      \SCM\Precaptacion\Module::init($this->db, $this->settings, $this->csrf, $this->config);
    }

    $visibleViews = array_values(array_filter(array_keys(CommercialAccessPolicy::VIEWS), static fn(string $view): bool => $policy->canView($view)));
    $input = CommercialAccessPolicy::normalizeToolTab($input);
    $requested = trim((string) ($input['tab'] ?? 'inicio'));
    $bucket = in_array($requested, $visibleViews, true) ? $requested : ($visibleViews[0] ?? 'sin_acceso');
    $subviewDenied = false;
    try {
      $input = $policy->resolveNavigation($bucket, $input);
    } catch (\RuntimeException $exception) {
      $subviewDenied = true;
    }
    if ($subviewDenied || $visibleViews === [] || (isset($input['tab']) && $requested !== '' && !in_array($requested, $visibleViews, true))) {
      http_response_code(403);
      return CommercialDashboardView::render([
        'bucket' => 'sin_acceso', 'policy' => $policy, 'visible_views' => $visibleViews,
        'base_url' => (string) SCM_BASE_URL,
        'runtime' => ['ajaxUrl' => rtrim((string) SCM_BASE_URL, '/') . '/api.php', 'nonce' => $this->csrf->token('commercial_nonce'), 'initialTab' => 'scm-panel-sin_acceso'],
      ]);
    }
    $ticketEmployees = $repository->ticketEmployees($commercialEmployeeCargos);
    $filters = $this->ticketFilters($input);
    $filters['tab'] = $bucket;
    $currentEmployeeFilter = $repository->currentEmployeeTicketFilter($commercialEmployeeCargos);
    // Cada pestaña filtra por el funcionario actual salvo que el cargo vea todo el equipo en ella.
    $employeeFilterLocked = !$policy->seesTeam($bucket, $filters);
    if ($employeeFilterLocked) {
      $filters['id_empleado'] = $currentEmployeeFilter;
    }
    $navigation = $repository->scopedNavigation($bucket, $filters, $currentEmployeeFilter, $policy);
    $tabCounts = $navigation['tabs'];
    $result = in_array($bucket, ['actualizaciones', 'avisos', 'calendario', 'inmuebles', 'notificaciones', 'llamadas', 'cotizaciones', 'estudios', 'mandatos', 'cierres', 'club_pph', 'precaptacion', 'anadir_aviso', 'herramientas', 'promocion', 'reportes_comerciales', 'seguimiento', 'captaciones_revisar', 'por_calificar', 'calidad'], true) ? ['rows' => [], 'counts' => $repository->statusCounts($filters), 'pagination' => []] : $repository->search($bucket === 'inicio' ? 'abiertos' : $bucket, $filters);
    $homeDashboard = $repository->homeDashboard($navigation['home'], $policy);
    $canSeeAll = $policy->canSeeAll('inmuebles');
    $propertiesRepository = new CommercialPropertiesRepository($this->db);
    $tabCounts += $policy->canView('inmuebles') ? $propertiesRepository->menuCounts($canSeeAll) : [];
    $tabCounts += \SCM\Views\CommercialOwnerNoticesView::menuCount($policy, $this->db, $this->settings);
    $tabCounts += \SCM\Views\CommercialSaleReviewsView::menuCount($policy, $this->db);
    $tabCounts += \SCM\Views\CommercialPropertyDataView::menuCount($policy, $this->db);
    $tabCounts += \SCM\Views\CaptationQualityView::menuCount($policy, $this->db);
    $tabCounts += \SCM\Views\CommercialSignControlView::menuCount($policy, $this->db, $this->settings);
    $tabCounts += \SCM\Views\Promotion\HighlightsAdminView::seesTeam($policy) ? (new \SCM\Commercial\CommercialHighlightsAdmin($this->db))->menuCounts() : [];
    $propertyFilters = $this->propertyFilters($input, !$canSeeAll);
    $ownerRequests = $bucket === 'inmuebles' && $propertyFilters['property_subtab'] === 'solicitudes_propietario';
    $priceReviews = $bucket === 'inmuebles' && $propertyFilters['property_subtab'] === 'precios_atipicos';
    $ownerNotices = $bucket === 'inmuebles' && $propertyFilters['property_subtab'] === 'avisos_propietario';
    $saleReviews = $bucket === 'inmuebles' && $propertyFilters['property_subtab'] === 'ventas_revisar';
    $propertyData = $bucket === 'inmuebles' && $propertyFilters['property_subtab'] === 'datos_tipo';
    $captationQuality = $bucket === 'inmuebles' && $propertyFilters['property_subtab'] === 'calidad_captacion';
    $propertyResult = $bucket === 'inmuebles' && !$ownerRequests && !$priceReviews && !$ownerNotices && !$saleReviews && !$propertyData && !$captationQuality
      ? $propertiesRepository->search($propertyFilters, $canSeeAll, (int) ($propertyFilters['page'] ?? 1), 24)
      : ['rows' => [], 'total' => 0, 'pagination' => []];
    $propertyOptions = $propertiesRepository->filterOptions();
    if ($bucket === 'inmuebles' && $propertyFilters['property_subtab'] === 'mis_solicitudes') {
      // Conteos de la barra de destacados para quien ve la administración del equipo.
      $propertyOptions['highlight_counts'] = \SCM\Commercial\CommercialHighlightsAdmin::teamCounts($this->db, $policy);
    }
    if ($propertyData) {
      $propertyOptions['property_data'] = (new \SCM\Commercial\PropertyData\PropertyTypeData($this->db))->listing($propertyFilters, \SCM\Core\Auth::employeeId(), $canSeeAll);
      $propertyResult['total'] = $propertyOptions['property_data']['total'];
    }
    if ($captationQuality) {
      $propertyOptions['captation_quality'] = (new \SCM\Commercial\Quality\CaptationQuality($this->db))->listing($propertyFilters, \SCM\Core\Auth::employeeId(), $canSeeAll);
      $propertyResult['total'] = $propertyOptions['captation_quality']['total'];
    }
    if ($ownerRequests) {
      // Solicitudes del propietario: su propio listado, no la búsqueda de inmuebles.
      $propertyOptions['owner_requests'] = (new \SCM\Commercial\CommercialOwnerRequests($this->db))->listing($propertyFilters, $canSeeAll);
      $propertyResult['total'] = (int) ($propertyOptions['owner_requests']['counts']['pendientes'] ?? 0);
    }
    if ($ownerNotices) {
      // Avisos a propietarios: los avisos y los inmuebles por vencer, no la búsqueda de inmuebles.
      $propertyOptions['owner_notices'] = (new \SCM\Commercial\OwnerNotices\OwnerNotices($this->db, $this->settings))->listing($propertyFilters, \SCM\Core\Auth::employeeId(), $canSeeAll, time(), $policy->canAct(\SCM\Commercial\OwnerNotices\OwnerNotices::APPROVE));
      $propertyResult['total'] = \SCM\Views\CommercialOwnerNoticesView::pending($propertyOptions['owner_notices'], $policy->canAct(\SCM\Commercial\OwnerNotices\OwnerNotices::APPROVE));
    }
    if ($saleReviews) {
      // Ventas por revisar: lo que quedó como Vendido, no la búsqueda de inmuebles.
      $propertyOptions['sale_reviews'] = (new \SCM\Commercial\Sales\SaleReviews($this->db))->listing($propertyFilters, \SCM\Core\Auth::employeeId(), $canSeeAll, time());
      $propertyOptions['sale_agencies'] = \SCM\Commercial\CompetitorAgencies::names($this->db);
      $propertyResult['total'] = $propertyOptions['sale_reviews']['counts']['por_revisar'];
    }
    if ($priceReviews) {
      // Precios atípicos por m²: las revisiones del valor por m², no la búsqueda de inmuebles.
      $propertyOptions['price_reviews'] = (new \SCM\Commercial\PriceReview\CommercialPriceReview($this->db, $this->settings))->listing($propertyFilters, \SCM\Commercial\PriceReview\CommercialPriceReview::scopeFor($policy));
      $propertyResult['total'] = (int) ($propertyOptions['price_reviews']['counts']['pendiente'] ?? 0);
    }
    $subtab = trim((string) ($input['subtab'] ?? 'mine'));
    if (!in_array($subtab, ['mine', 'team', 'due'], true)) {
      $subtab = 'mine';
    }
    $calendarService = new CommercialCalendarService($this->db, $this->settings, $policy, $this->config);
    $calendar = $calendarService->panelConfig($subtab);
    $isNonAdmin = !$policy->canSeeAll('inicio');
    $recentTickets = $repository->latestCreatedTickets($isNonAdmin, $currentEmployeeFilter, 12);
    $recentCount = count($recentTickets);
    $topicHierarchy = $repository->topicStatusHierarchy($navigation['topics']);

    $panelId = $bucket === 'calendario' ? 'scm-panel-actividades-administrativas' : 'scm-panel-' . $bucket;
    $runtime = [
      'ajaxUrl' => rtrim((string) SCM_BASE_URL, '/') . '/api.php',
      'nonce' => $this->csrf->token('commercial_nonce'),
      'initialTab' => $panelId,
      'actions' => CommercialCalendarService::runtimeActions(),
      // Botón «Subir video a YouTube» junto al campo Video del inmueble (el servidor vuelve a validar el permiso).
      'youtubePublish' => $policy->canAct('videos_publicar_youtube'),
      'calendarCategoryIds' => $calendarService->categoryIds(),
      'config' => array_merge($calendar['config'], [
        'commercial_statuses' => CommercialStatusCatalog::all(),
      ]),
    ];

    return CommercialDashboardView::render([
      'bucket' => $bucket,
      'subtab' => $subtab,
      'filters' => $filters,
      'result' => $result,
      'home_dashboard' => $homeDashboard,
      'tab_counts' => $tabCounts,
      'policy' => $policy,
      'notifications_service' => $bucket === 'notificaciones' ? (new CommercialNotificationsService($this->db, $policy))->withContacts($policy->canAct(\SCM\Commercial\Contact\ContactRestrictions::ACTION) && \SCM\Commercial\Contact\ContactRestrictions::enabled($this->settings, \SCM\Core\Auth::employeeId())) : null,
      'campaigns_html' => $bucket === 'notificaciones' ? \SCM\Views\Campaigns\CampaignsView::page((string) ($input['notif_sub'] ?? ''), $input, $policy, $this->db, $this->settings, (string) SCM_BASE_URL) : '',
      'sign_service' => $bucket === 'anadir_aviso' ? new \SCM\Commercial\CommercialSignService($this->db, $policy, $this->config) : null,
      'tools_service' => $bucket === 'herramientas' ? new \SCM\Commercial\CommercialOwnerPreapprovalService($this->db, $policy) : null,
      'quotes_html' => $bucket === 'cotizaciones' ? \SCM\Views\CommercialQuotesView::page($input, new \SCM\Commercial\Quotes\CommercialQuotesService(new \SCM\Commercial\Quotes\CommercialQuotesRepository($this->db), $this->settings, $policy), $policy) : '',
      'studies_html' => $bucket === 'estudios' ? \SCM\Views\CommercialStudiesView::page($input, new \SCM\Commercial\Studies\CommercialStudiesService(new \SCM\Commercial\Studies\CommercialStudiesRepository($this->db), $this->settings, $policy), $policy) : '',
      'follow_up_html' => $bucket === 'seguimiento' ? \SCM\Views\CommercialFollowUpView::page($input, $this->db, $this->settings, $policy, (string) SCM_BASE_URL) : '',
      'captation_html' => $bucket === 'captaciones_revisar' ? \SCM\Views\CommercialCaptationReviewView::page($input, $this->db, $this->settings, $policy, (string) SCM_BASE_URL) : '',
      'qualification_html' => $bucket === 'por_calificar' ? \SCM\Views\CommercialQualificationView::page($input, $this->db, $this->settings, $policy, (string) SCM_BASE_URL) : '',
      'show_score' => $this->ratesMe(),
      'quality_html' => $bucket === 'calidad' ? \SCM\Views\CommercialQualityView::page($input, $this->db, $policy, (string) SCM_BASE_URL) : '',
      'closings_html' => $bucket === 'cierres' ? \SCM\Views\CommercialClosingSheetsView::page($input, new \SCM\Commercial\Mandates\ClosingSheetsListing($this->db, $policy)) : '',
      'pph_html' => $bucket === 'club_pph' ? \SCM\Views\CommercialClubPphView::page($input, new \SCM\Commercial\Pph\ClubPphService($this->db, $policy, $this->settings)) : '',
      'mandates_html' => $bucket === 'mandatos' ? \SCM\Views\CommercialMandatesView::page($input, new \SCM\Commercial\Mandates\CommercialMandatesService($this->db, $policy)) : '',
      // Avisos › Avisos registrados y Mis avisos (?tab=avisos&vista=registro): el listado de lo registrado, no el control.
      'sign_registry_html' => $bucket === 'avisos' && \SCM\Views\CommercialSignRegistryView::requested($input) ? \SCM\Views\CommercialSignRegistryView::page($input, $this->db, $policy, (string) SCM_BASE_URL)
        // Avisos por resolver (?vista=resolver), si a la persona ya le sale.
        : ($bucket === 'avisos' && \SCM\Views\CommercialSignControlView::requested($input, $policy, $this->settings) ? \SCM\Views\CommercialSignControlView::page($input, $this->db, $this->settings, $policy, (string) SCM_BASE_URL) : ''),
      'calls_html' => $bucket === 'llamadas' ? \SCM\Views\CommercialCallsView::page($input, new \SCM\Commercial\Calls\CommercialCallsService($this->db, $this->settings, $policy, $this->config), $policy) : '',
      'report_sub' => $bucket === 'reportes_comerciales' ? (string) ($input['reporte_sub'] ?? '') : '',
      'tools_view' => $bucket === 'herramientas' ? (string) ($input['herramienta'] ?? '') : '',
      'tools_context' => $bucket === 'herramientas' ? \SCM\Views\CommercialToolsView::context((string) ($input['herramienta'] ?? ''), $policy, $this->db, $this->settings, $input) : [],
      'promotion_sub' => $bucket === 'promocion' ? (string) ($input['promocion_sub'] ?? '') : '',
      'promotion_html' => $bucket === 'promocion' ? \SCM\Views\Promotion\PromotionView::page($input, $policy, $this->db, $this->settings, (string) SCM_BASE_URL, null, null, false) : '',
      'visible_views' => $visibleViews,
      'ticket_employees' => $ticketEmployees,
      'commercial_employee_cargos' => $commercialEmployeeCargos,
      'employee_filter_locked' => $employeeFilterLocked,
      'personal_task_scope' => $bucket === 'mis_tickets',
      'filter_options' => $repository->filterOptions(),
      'calendar_employees' => $calendar['employees'],
      'topic_hierarchy' => $topicHierarchy,
      'recent_tickets' => $recentTickets,
      'recent_count' => $recentCount,
      'property_result' => $propertyResult,
      'property_filters' => $propertyFilters,
      'property_options' => $propertyOptions,
      'runtime' => $runtime,
      'base_url' => (string) SCM_BASE_URL,
    ]);
  }

  /** @param array<string,mixed> $input @return array<string,mixed> */
  private function propertyFilters(array $input, bool $isNonAdmin): array
  {
    $clean = static fn(string $key): string => trim((string) ($input[$key] ?? ''));
    $subtab = $clean('property_subtab');
    if ($subtab === '' && isset($input['subtab'])) {
      $subtab = $clean('subtab');
    }
    if (!in_array($subtab, ['publicos', 'pendientes', 'negocio_desistido', 'adelantados', 'solicitudes_propietario', 'avisos_propietario', 'ventas_revisar', 'datos_tipo', 'calidad_captacion', 'precios_atipicos', 'no_publicos', 'todos', 'destacados', 'mis_solicitudes', 'mis_inmuebles'], true)) {
      $subtab = $isNonAdmin ? 'mis_inmuebles' : 'publicos';
    }

    return [
      'property_subtab' => $subtab,
      'busqueda' => $clean('busqueda'),
      'tipo_inmueble' => $clean('tipo_inmueble'),
      'tipo_negocio' => $clean('tipo_negocio'),
      'ciudad' => $clean('ciudad'),
      'barrio' => $clean('barrio'),
      'destinacion' => $clean('destinacion'),
      'destacado' => $clean('destacado'),
      'video' => in_array($clean('video'), ['con_video', 'sin_video'], true) ? $clean('video') : '',
      'actualizacion' => isset(\SCM\Commercial\PropertyUpdateState::FILTERS[$clean('actualizacion')]) ? $clean('actualizacion') : '',
      'estado' => $clean('estado'),
      'id_funcionario' => $clean('id_funcionario'),
      'estado_solicitud' => $clean('estado_solicitud'),
      'tipo_solicitud' => $clean('tipo_solicitud'),
      'estado_revision' => $clean('estado_revision'),
      'grupo_aviso' => $clean('grupo_aviso'),
      'grupo_venta' => $clean('grupo_venta'),
      'grupo_dato' => $clean('grupo_dato'),
      'tipo_dato' => $clean('tipo_dato'),
      'campo_dato' => $clean('campo_dato'),
      'pa_id' => max(0, (int) ($input['pa_id'] ?? 0)),
      'portal' => array_key_exists($clean('portal'), \SCM\Commercial\CommercialPropertiesRepository::PORTALS) ? $clean('portal') : '',
      'orden' => array_key_exists($clean('orden'), \SCM\Commercial\CommercialPropertiesRepository::SORTS) ? $clean('orden') : '',
      'page' => max(1, (int) ($input['page'] ?? 1)),
      'per_page' => 24,
    ] + \SCM\Commercial\PropertySearchFilters::clean($input);
  }

  /** @param array<string,mixed> $input @return array<string,mixed> */
  private function ticketFilters(array $input): array
  {
    $clean = static fn(string $key): string => trim((string) ($input[$key] ?? ''));
    return [
      'estado' => $clean('estado'),
      'mis_bucket' => $clean('mis_bucket'),
      'portafolio' => $clean('portafolio'),
      'busqueda' => $clean('busqueda'),
      'id_empleado' => $clean('id_empleado'),
      'ticket_id' => $clean('ticket_id'),
      'solicitante' => $clean('solicitante'),
      'celular' => $clean('celular'),
      'correo' => $clean('correo'),
      'inmueble' => $clean('inmueble'),
      'barrio' => $clean('barrio'),
      'medio' => $clean('medio'),
      'prioridad' => $clean('prioridad'),
      'tema' => $clean('tema'),
      'seguimiento' => $clean('seguimiento'),
      'encargado_seguimiento' => $clean('encargado_seguimiento'),
      'fecha_seguimiento_desde' => $clean('fecha_seguimiento_desde'),
      'fecha_seguimiento_hasta' => $clean('fecha_seguimiento_hasta'),
      'sin_actualizar' => $clean('sin_actualizar'),
      'estado_administrativo' => $clean('estado_administrativo'),
      'codigo' => $clean('codigo'),
      'gestion' => $clean('gestion'),
      'tipo' => $clean('tipo'),
      'ruta' => $clean('ruta'),
      'estado_actualizacion' => $clean('estado_actualizacion'),
      'estado_aviso' => $clean('estado_aviso'),
      'fecha_desde' => $clean('fecha_desde'),
      'fecha_hasta' => $clean('fecha_hasta'),
      'sla_filter' => $clean('sla_filter'),
      'orden' => $clean('orden'),
      'page' => max(1, (int) ($input['page'] ?? 1)),
      'per_page' => 24,
    ];
  }

  /** @param array<int,string|int> $defaults @return array<int,string> */
  private function configuredCargoIds(string $key, array $defaults): array
  {
    $raw = $this->settings->get($key, null);
    $source = is_array($raw) && $raw !== [] ? $raw : $defaults;
    return array_values(array_unique(array_filter(array_map(
      static fn($id): string => trim((string) $id),
      $source
    ), static fn(string $id): bool => $id !== '')));
  }

  /** Si a quien entra ya lo están calificando con la encuesta de atención (sale Mi calificación en su menú). */
  private function ratesMe(): bool
  {
    try {
      return \SCM\Surveys\SurveySettings::rates($this->db, \SCM\Core\Auth::employeeId());
    } catch (\Throwable $exception) {
      error_log('[encuesta:mi-calificacion] ' . $exception->getMessage());
      return false;
    }
  }
}
