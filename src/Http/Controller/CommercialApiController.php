<?php

declare(strict_types=1);

namespace SCM\Http\Controller;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialHighlights;
use SCM\Commercial\CommercialNotificationsService;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\CommercialTaskAnalysisRepository;
use SCM\Commercial\CommercialTaskAssistant;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Core\Auth;
use SCM\Core\Csrf;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Response\JsonResponse;
use SCM\Modules\ServiciosInmobiliarios\SeguimientoService;
use SCM\Support\EmailQueue;
use SCM\Support\SchemaInspector;
use SCM\Support\StoredFileService;
use SCM\Views\CommercialDashboardView;
use SCM\Views\CommercialNotificationsView;
use SCM\Views\CommercialTicketModalView;

final class CommercialApiController
{
  /**
   * El flujo heredado del panel inmobiliario (SeguimientoService) manda sus propios correos con la página de tickets
   * anterior, y con la lista vacía avisa a todos. En el panel comercial no manda ninguno: el cliente recibe solo los
   * avisos de CommercialCallsNotifier, con la vista pública de su tarea.
   */
  private const NO_LEGACY_EMAILS = ['none'];

  private Database $db;
  private CommercialTicketsRepository $tickets;
  private CommercialTaskAnalysisRepository $analyses;
  private CommercialAccessPolicy $policy;
  private Settings $settings;
  private Csrf $csrf;
  private SeguimientoService $workflow;
  private string $baseUrl;
  /** @var array<string,mixed> */
  private array $config;
  /** @var array<int,string> */
  private array $commercialCargos;

  /** @param array<string,mixed> $config */
  public function __construct(Database $db, Settings $settings, Csrf $csrf, array $config)
  {
    $this->db = $db;
    $this->tickets = new CommercialTicketsRepository($db);
    $this->analyses = new CommercialTaskAnalysisRepository($db);
    $this->settings = $settings;
    $this->csrf = $csrf;
    $adminCargos = is_array($config['dashboard_admin_cargos'] ?? null) ? $config['dashboard_admin_cargos'] : ['11', '12', '13', '14'];
    $defaultCommercialCargos = is_array($config['commercial_employee_cargos'] ?? null) ? $config['commercial_employee_cargos'] : ['1', '6', '9', '10', '11', '12', '13', '14', '17'];
    $this->commercialCargos = $this->configuredCargoIds('commercial_employee_cargos', $defaultCommercialCargos);
    $this->policy = new CommercialAccessPolicy($settings, $db, $adminCargos);
    $this->workflow = new SeguimientoService($db, new SchemaInspector($db));
    $this->workflow->setQueue(new EmailQueue($db));
    $this->baseUrl = rtrim((string) SCM_BASE_URL, '/');
    $this->config = $config;
  }

  /** @param array<string,mixed> $input */
  public function filterTickets(array $input): never
  {
    $this->verify($input);
    $input = CommercialAccessPolicy::normalizeToolTab($input);
    $bucket = trim((string) ($input['tab'] ?? 'inicio'));
    try {
      $input = $this->policy->resolveNavigation($bucket, $input);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 403, [
        'page_denied' => true, 'html' => CommercialDashboardView::renderAccessDenied($this->baseUrl),
      ]);
    }
    if (!array_key_exists($bucket, CommercialAccessPolicy::VIEWS) || !$this->policy->canView($bucket)) {
      JsonResponse::error('No tienes permiso para entrar a esta página.', 403, [
        'page_denied' => true, 'html' => CommercialDashboardView::renderAccessDenied($this->baseUrl),
      ]);
    }
    $filters = $this->ticketFilters($input);
    $filters['tab'] = $bucket;
    $filters = $this->scopeTicketFilters($filters);
    $ticketEmployees = $this->tickets->ticketEmployees($this->commercialCargos);
    $visibleViews = array_values(array_filter(array_keys(CommercialAccessPolicy::VIEWS), fn(string $view): bool => $this->policy->canView($view)));
    $currentEmployeeFilter = $this->tickets->currentEmployeeTicketFilter($this->commercialCargos);
    $navigation = $this->tickets->scopedNavigation($bucket, $filters, $currentEmployeeFilter, $this->policy);
    $tabCounts = $navigation['tabs'];
    $tabCounts += $this->policy->canView('inmuebles') ? (new CommercialPropertiesRepository($this->db))->menuCounts($this->policy->canSeeAll('inmuebles')) : [];
    $tabCounts += \SCM\Views\CommercialOwnerNoticesView::menuCount($this->policy, $this->db, $this->settings);
    $tabCounts += \SCM\Views\CommercialSaleReviewsView::menuCount($this->policy, $this->db);
    $tabCounts += \SCM\Views\CommercialPropertyDataView::menuCount($this->policy, $this->db);
    $tabCounts += \SCM\Views\CaptationQualityView::menuCount($this->policy, $this->db);
    $tabCounts += \SCM\Views\CommercialSignControlView::menuCount($this->policy, $this->db, $this->settings);
    $tabCounts += \SCM\Views\Promotion\HighlightsAdminView::seesTeam($this->policy) ? (new \SCM\Commercial\CommercialHighlightsAdmin($this->db))->menuCounts() : [];
    $html = '';
    if ($bucket === 'anadir_aviso') {
      $html = \SCM\Views\CommercialSignView::render(new \SCM\Commercial\CommercialSignService($this->db, $this->policy, $this->config), $this->policy);
    } elseif ($bucket === 'herramientas') {
      $tool = (string) ($input['herramienta'] ?? '');
      $preapproval = $this->preapprovalService();
      if (!in_array($tool, ['ganancia_ocasional', 'calculadora_mercado', 'calculadora_aseo', 'calculadora_rentabilidad', 'mapa_barrios', 'inteligencia_inmobiliaria', 'generador_utm', 'plan_estrategico'], true) && $this->policy->canSubview('herramientas', 'simulador_ingreso_neto')) $preapproval->syncUsury();
      $html = \SCM\Views\CommercialToolsView::render($tool, $preapproval,$this->baseUrl, \SCM\Views\CommercialToolsView::context($tool, $this->policy, $this->db, $this->settings, $input));
    } elseif ($bucket === 'reportes_comerciales') {
      $html = CommercialDashboardView::renderReportsPage((string) ($input['reporte_sub'] ?? ''), $this->policy, $this->baseUrl);
    } elseif ($bucket === 'promocion') {
      $html = \SCM\Views\Promotion\PromotionView::page($input, $this->policy, $this->db, $this->settings, $this->baseUrl);
    } elseif ($bucket === 'llamadas') {
      $html = \SCM\Views\CommercialCallsView::page($input, new \SCM\Commercial\Calls\CommercialCallsService($this->db, $this->settings, $this->policy, $this->config), $this->policy);
    } elseif ($bucket === 'cotizaciones') {
      $html = \SCM\Views\CommercialQuotesView::page($input, new \SCM\Commercial\Quotes\CommercialQuotesService(new \SCM\Commercial\Quotes\CommercialQuotesRepository($this->db), $this->settings, $this->policy), $this->policy);
    } elseif ($bucket === 'estudios') {
      $html = \SCM\Views\CommercialStudiesView::page($input, new \SCM\Commercial\Studies\CommercialStudiesService(new \SCM\Commercial\Studies\CommercialStudiesRepository($this->db), $this->settings, $this->policy), $this->policy);
    } elseif ($bucket === 'seguimiento') {
      $html = \SCM\Views\CommercialFollowUpView::page($input, $this->db, $this->settings, $this->policy, $this->baseUrl);
    } elseif ($bucket === 'captaciones_revisar') {
      $html = \SCM\Views\CommercialCaptationReviewView::page($input, $this->db, $this->settings, $this->policy, $this->baseUrl);
    } elseif ($bucket === 'por_calificar') {
      $html = \SCM\Views\CommercialQualificationView::page($input, $this->db, $this->settings, $this->policy, $this->baseUrl);
    } elseif ($bucket === 'calidad') {
      $html = \SCM\Views\CommercialQualityView::page($input, $this->db, $this->policy, $this->baseUrl);
    } elseif ($bucket === 'cierres') {
      $html = \SCM\Views\CommercialClosingSheetsView::page($input, new \SCM\Commercial\Mandates\ClosingSheetsListing($this->db, $this->policy));
    } elseif ($bucket === 'club_pph') {
      $html = \SCM\Views\CommercialClubPphView::page($input, new \SCM\Commercial\Pph\ClubPphService($this->db, $this->policy, $this->settings));
    } elseif ($bucket === 'mandatos') {
      $html = \SCM\Views\CommercialMandatesView::page($input, new \SCM\Commercial\Mandates\CommercialMandatesService($this->db, $this->policy));
    } elseif ($bucket === 'precaptacion') {
      $html = CommercialDashboardView::renderPrecaptacion($this->baseUrl, $input);
    } elseif ($bucket === 'inicio') {
      // El popup de pendientes de Precaptación se arma con el módulo del listado (igual que CommercialDashboardController).
      if ($this->policy->canView('precaptacion') && !\SCM\Precaptacion\Module::ready()) {
        \SCM\Precaptacion\Module::init($this->db, $this->settings, $this->csrf, $this->config);
      }
      $result = $this->tickets->search('abiertos', $filters);
      $html = CommercialDashboardView::renderHome(
        $this->tickets->homeDashboard($navigation['home'], $this->policy),
        $filters,
        $this->policy,
        $this->baseUrl,
        $ticketEmployees,
        $this->tickets->filterOptions(),
        $result,
        $tabCounts
      );
    } elseif ($bucket === 'actualizaciones') {
      $html = CommercialDashboardView::renderPropertyUpdatesPage(
        $filters,
        $ticketEmployees,
        $this->tickets->filterOptions(),
        $this->policy
      );
    } elseif ($bucket === 'avisos' && \SCM\Views\CommercialSignRegistryView::requested($input)) {
      $html = \SCM\Views\CommercialSignRegistryView::page($input, $this->db, $this->policy, $this->baseUrl);
    } elseif ($bucket === 'avisos' && \SCM\Views\CommercialSignControlView::requested($input, $this->policy, $this->settings)) {
      $html = \SCM\Views\CommercialSignControlView::page($input, $this->db, $this->settings, $this->policy, $this->baseUrl);
    } elseif ($bucket === 'avisos') {
      $html = CommercialDashboardView::renderSignsPage(
        $filters,
        $ticketEmployees,
        $this->tickets->filterOptions(),
        $this->policy
      );
    } elseif ($bucket === 'calendario') {
      $subtab = trim((string) ($input['subtab'] ?? 'mine'));
      $calendar = $this->calendarService()->panelConfig($subtab);
      $html = CommercialDashboardView::renderCalendarPage(array_merge($this->config, $calendar['config']), $calendar['employees'], $subtab, $this->policy, $this->baseUrl);
    } elseif ($bucket === 'notificaciones') {
      $html = \SCM\Views\Campaigns\CampaignsView::page((string) ($input['notif_sub'] ?? ''), $input, $this->policy, $this->db, $this->settings, $this->baseUrl);
      if ($html === '') {
        $html = CommercialNotificationsView::render((new CommercialNotificationsService($this->db, $this->policy))->withContacts($this->managesContacts()), $this->policy);
      }
    } elseif ($bucket === 'inmuebles') {
      $propertiesRepo = new CommercialPropertiesRepository($this->db);
      $canSeeAll = $this->policy->canSeeAll('inmuebles');
      $propFilters = $this->propertyFilters($input, !$canSeeAll);
      $ownerRequests = $propFilters['property_subtab'] === 'solicitudes_propietario';
      $propOptions = $propertiesRepo->filterOptions();
      if ($propFilters['property_subtab'] === 'mis_solicitudes') {
        $propOptions['highlight_counts'] = \SCM\Commercial\CommercialHighlightsAdmin::teamCounts($this->db, $this->policy);
      }
      if ($ownerRequests) {
        // Solicitudes del propietario: su propio listado, no la búsqueda de inmuebles.
        $propOptions['owner_requests'] = (new \SCM\Commercial\CommercialOwnerRequests($this->db))->listing($propFilters, $canSeeAll);
        $propResult = ['rows' => [], 'total' => (int) ($propOptions['owner_requests']['counts']['pendientes'] ?? 0), 'pagination' => []];
      } elseif ($propFilters['property_subtab'] === 'avisos_propietario') {
        $propOptions['owner_notices'] = (new \SCM\Commercial\OwnerNotices\OwnerNotices($this->db, $this->settings))->listing($propFilters, \SCM\Core\Auth::employeeId(), $canSeeAll, time(), $this->policy->canAct(\SCM\Commercial\OwnerNotices\OwnerNotices::APPROVE));
        $propResult = ['rows' => [], 'total' => \SCM\Views\CommercialOwnerNoticesView::pending($propOptions['owner_notices'], $this->policy->canAct(\SCM\Commercial\OwnerNotices\OwnerNotices::APPROVE)), 'pagination' => []];
      } elseif ($propFilters['property_subtab'] === 'ventas_revisar') {
        $propOptions['sale_reviews'] = (new \SCM\Commercial\Sales\SaleReviews($this->db))->listing($propFilters, \SCM\Core\Auth::employeeId(), $canSeeAll, time());
        $propOptions['sale_agencies'] = \SCM\Commercial\CompetitorAgencies::names($this->db);
        $propResult = ['rows' => [], 'total' => $propOptions['sale_reviews']['counts']['por_revisar'], 'pagination' => []];
      } elseif ($propFilters['property_subtab'] === 'calidad_captacion') {
        $propOptions['captation_quality'] = (new \SCM\Commercial\Quality\CaptationQuality($this->db))->listing($propFilters, \SCM\Core\Auth::employeeId(), $canSeeAll);
        $propResult = ['rows' => [], 'total' => $propOptions['captation_quality']['total'], 'pagination' => []];
      } elseif ($propFilters['property_subtab'] === 'datos_tipo') {
        $propOptions['property_data'] = (new \SCM\Commercial\PropertyData\PropertyTypeData($this->db))->listing($propFilters, \SCM\Core\Auth::employeeId(), $canSeeAll);
        $propResult = ['rows' => [], 'total' => $propOptions['property_data']['total'], 'pagination' => []];
      } elseif ($propFilters['property_subtab'] === 'precios_atipicos') {
        $propOptions['price_reviews'] = (new \SCM\Commercial\PriceReview\CommercialPriceReview($this->db, $this->settings))->listing($propFilters, \SCM\Commercial\PriceReview\CommercialPriceReview::scopeFor($this->policy));
        $propResult = ['rows' => [], 'total' => (int) ($propOptions['price_reviews']['counts']['pendiente'] ?? 0), 'pagination' => []];
      } else {
        $propResult = $propertiesRepo->search($propFilters, $canSeeAll, (int) ($propFilters['page'] ?? 1), 24);
      }
      $html = CommercialDashboardView::renderPropertiesPage(
        $propResult,
        $propFilters,
        $propOptions,
        $this->policy,
        $this->baseUrl
      );
    } else {
      $result = $this->tickets->search($bucket, $filters);
      $html = CommercialDashboardView::renderTickets(
        $bucket,
        $result,
        $filters,
        $ticketEmployees,
        $this->tickets->filterOptions(),
        $tabCounts,
        $this->policy,
        $this->baseUrl
      );
    }
    $topicHierarchy = $this->tickets->topicStatusHierarchy($navigation['topics']);
    JsonResponse::success([
      'html' => $html,
      'tabs_html' => CommercialDashboardView::renderTabs($visibleViews, $bucket === 'promocion' && ($input['promocion_sub'] ?? '') === 'destacados_portales' && in_array('inmuebles', $visibleViews, true) ? 'inmuebles' : $bucket, $filters + ['herramienta' => (string) ($input['herramienta'] ?? '')], $tabCounts, $this->baseUrl, $topicHierarchy, $this->policy),
      'tab' => $bucket,
    ]);
  }

  /** @param array<string,mixed> $input */
  public function calendarDue(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canSubview('calendario', 'due')) {
      JsonResponse::error('No tienes permiso para consultar los vencimientos comerciales.', 403);
    }
    $from = trim((string) ($input['fecha_inicio'] ?? ''));
    $to = trim((string) ($input['fecha_fin'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
      JsonResponse::error('El rango de fechas del calendario no es válido.', 422);
    }
    JsonResponse::success($this->calendarService()->dueCalendar($from, $to, trim((string) ($input['id_empleado'] ?? ''))));
  }

  /** @param array<string,mixed> $input */
  public function calendarCitaNotify(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canView('calendario')) {
      JsonResponse::error('No tienes permiso para usar el calendario comercial.', 403);
    }
    $appointments = json_decode((string) ($input['appointments'] ?? '[]'), true);
    try {
      $result = (new \SCM\Commercial\CommercialCalendarNotifier($this->db))->notify(is_array($appointments) ? $appointments : []);
    } catch (\Throwable $exception) {
      error_log('control-servicios-comerciales: error preparando WhatsApp de cita: ' . $exception->getMessage());
      $result = ['message' => 'Evento creado, pero no se pudo preparar WhatsApp.', 'queued' => 0, 'skipped' => 0, 'errors' => ['Error preparando WhatsApp: ' . $exception->getMessage()]];
    }
    JsonResponse::success($result);
  }

  /** @param array<string,mixed> $input */
  public function settingsLoad(array $input): never
  {
    $this->verify($input);
    try {
      // section=medios agrega el detalle de la lista (uso, valores sin reconocer, historial).
      JsonResponse::success(['settings' => $this->settingsService()->load(trim((string) ($input['section'] ?? '')))]);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    }
  }

  /** Borrador del ingreso del inmueble o del mandato (CommercialFormDrafts): cada funcionario solo los suyos. @param array<string,mixed> $input */
  public function formDraftLoad(array $input): never { $this->formDraft($input, 'load'); }
  /** @param array<string,mixed> $input */
  public function formDraftSave(array $input): never { $this->formDraft($input, 'save'); }
  /** @param array<string,mixed> $input */
  public function formDraftDelete(array $input): never { $this->formDraft($input, 'delete'); }

  /** @param array<string,mixed> $input */
  private function formDraft(array $input, string $operation): never
  {
    $this->verify($input);
    $employee = trim(Auth::employeeId());
    if ($employee === '' && Auth::userId() > 0) {
      $employee = trim((string) $this->db->getVar('SELECT id_empleado FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE _ID = ? LIMIT 1', [Auth::userId()]));
    }
    $form = is_string($input['formulario'] ?? null) ? $input['formulario'] : '';
    $key = is_string($input['clave'] ?? null) ? $input['clave'] : '';
    $drafts = new \SCM\Commercial\CommercialFormDrafts($this->db);
    try {
      if ($operation === 'load') JsonResponse::success(['borrador' => $drafts->load($form, $key, $employee)]);
      if ($operation === 'delete') { $drafts->delete($form, $key, $employee); JsonResponse::success(['message' => 'Borrador descartado.']); }
      $data = json_decode(is_string($input['datos'] ?? null) ? $input['datos'] : '', true);
      if (!is_array($data)) JsonResponse::error('Borrador inválido.', 422);
      JsonResponse::success(['updated_at' => $drafts->save($form, $key, $employee, $data)]);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    }
  }

  /** @param array<string,mixed> $input */
  public function settingsSave(array $input): never
  {
    $this->verify($input);
    $payload = json_decode((string) ($input['payload'] ?? '{}'), true);
    $section = trim((string) ($input['section'] ?? ''));
    try {
      $service = $this->settingsService();
      $message = $service->save($section, is_array($payload) ? $payload : []);
      // "Medios" es una lista que se administra en el mismo popup: se devuelve su detalle actualizado y los conteos.
      // Una vista previa (conteos antes de confirmar) no cambia nada: no se recarga la configuración.
      $preview = ($section === 'medios' && is_array($payload) && ($payload['op'] ?? '') === 'preview')
        || (in_array($section, ['mandatos', 'plantillas_mandato'], true) && is_array($payload) && in_array($payload['accion'] ?? '', ['vista_previa', 'version'], true));
      JsonResponse::success(['message' => $message, 'result' => $service->lastResult(), 'settings' => $preview ? [] : $this->settingsService()->load($section)]);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    }
  }

  /** Configuración › Banner y revista: la imagen llega en banner_image. @param array<string,mixed> $input */
  public function settingsBanner(array $input): never
  {
    $this->verify($input);
    try {
      JsonResponse::success(['message' => 'Banner guardado.', 'url' => $this->settingsService()->saveBannerUpload(new \SCM\Commercial\Promotion\Pop\PopFiles())]);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    }
  }

  /** Promoción › Banner y revista: la imagen del acta de hasta pronto llega en hasta_pronto_image. @param array<string,mixed> $input */
  public function settingsFarewell(array $input): never
  {
    $this->verify($input);
    try {
      JsonResponse::success(['message' => 'Imagen subida.', 'url' => $this->settingsService()->storeFarewellUpload(new \SCM\Commercial\Promotion\Pop\PopFiles())]);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    }
  }

  /** Configuración › Inmuebles › Videos de inmuebles: la imagen de cierre llega en closing_image. @param array<string,mixed> $input */
  public function settingsVideoClosing(array $input): never
  {
    $this->verify($input);
    try {
      JsonResponse::success(['message' => 'Imagen subida. Pulsa Guardar para usarla en los videos.', 'url' => $this->settingsService()->storeVideoClosing()]);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    }
  }

  private function settingsService(): \SCM\Commercial\CommercialSettingsService
  {
    return new \SCM\Commercial\CommercialSettingsService($this->db, $this->settings, $this->policy, $this->config);
  }

  private function calendarService(): \SCM\Commercial\CommercialCalendarService
  {
    return new \SCM\Commercial\CommercialCalendarService($this->db, $this->settings, $this->policy, $this->config);
  }

  /** @param array<string,mixed> $input */
  public function ticketDetail(array $input): never
  {
    $this->verify($input);
    $this->authorize('ver_ticket', 'No tienes permiso para ver esta tarea.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    try {
      $detail = $this->tickets->detail($ticketPk);
    } catch (\InvalidArgumentException | \RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 404);
    }
    try {
      $detail['analyses'] = $this->analyses->listForTicket($ticketPk);
    } catch (\Throwable $exception) {
      error_log('[commercial-analysis:list] ' . $exception->getMessage());
      $detail['analyses'] = [];
    }
    // Ventana de guías de la tarea: la consulta quien ve la tarea; usar y editar dependen de sus permisos.
    $detail['reply_guides'] = [];
    try {
      $detail['reply_guides'] = (new \SCM\Commercial\CommercialReplyGuides($this->db))->forStatus((string) ($detail['ticket']['estado_comercial'] ?? ''));
    } catch (\Throwable $exception) {
      error_log('[tareas:respuestas-guia] ' . $exception->getMessage());
    }
    // Motivos de cierre y de postergación (Configuración › Seguimiento y calidad › Motivos).
    $detail['reasons'] = ['desistimiento' => \SCM\Commercial\CommercialTaskReasons::desistOptions($this->settings, $this->db)] + \SCM\Commercial\CommercialTaskReasons::read($this->settings);
    $detail['reason_categories'] = \SCM\Commercial\Closures\ReasonCategories::chosen($this->settings);
    // Cierre de arriendo y de venta: a quién le sale el formulario y los mensajes y gestiones que sirven de soporte (TaskClosures).
    $detail['closure_form'] = \SCM\Commercial\Closures\ClosureCatalog::appliesTo($detail['ticket'], \SCM\Core\Auth::employeeId(), $this->settings);
    if ($this->policy->canAct('cerrar') && $detail['closure_form']) {
      try {
        $detail['proofs'] = (new \SCM\Commercial\Closures\TaskClosures($this->db, $this->settings))->proofs($ticketPk);
        $detail['asks_proof'] = \SCM\Commercial\Closures\TaskClosures::asksProof($this->settings, \SCM\Core\Auth::employeeId());
      } catch (\Throwable $exception) {
        error_log('[cierres:soportes] ' . $exception->getMessage());
      }
    }
    // Captación: traslado por aceptar y, a quien ya le aplican las reglas nuevas, con qué se cierra (CaptationTrial).
    if (\SCM\Commercial\Captation\CaptationTrial::isCaptation($detail['ticket'])) {
      try {
        $detail['handoff'] = (new \SCM\Commercial\Captation\CaptationHandoff($this->db))->pending($ticketPk);
        if (\SCM\Commercial\Captation\CaptationTrial::applies($detail['ticket'], \SCM\Core\Auth::employeeId(), \SCM\Commercial\Captation\CaptationTrial::scope($this->settings))) {
          $detail['captation'] = array_map('strval', array_keys((new \SCM\Commercial\Captation\CaptationClosing($this->db))->linked([$ticketPk])[$ticketPk] ?? []));
        }
      } catch (\Throwable $exception) {
        error_log('[captacion:ventana] ' . $exception->getMessage());
      }
    }
    // Catálogo de inmobiliarias (el de Añadir aviso y precaptación) para los motivos que preguntan con cuál se hizo el negocio.
    $detail['agencies'] = \SCM\Commercial\CompetitorAgencies::names($this->db);
    // Marcar inmueble vendido: en tareas de venta abiertas, con el permiso de cerrar; el inmueble de la tarea y los cotizados.
    if ($this->policy->canAct('cerrar') && \SCM\Commercial\CommercialPropertySaleService::appliesTo($detail['ticket'])) {
      try {
        $detail['sale'] = (new \SCM\Commercial\CommercialPropertySaleService($this->db, $this->settings))->candidates($detail['ticket']);
        $detail['sale_proof'] = \SCM\Commercial\ModuleActivation::includes(\SCM\Core\Auth::employeeId(), \SCM\Commercial\ModuleActivation::scope($this->settings, \SCM\Commercial\ModuleActivation::SALES));
      } catch (\Throwable $exception) {
        error_log('[tareas:venta] ' . $exception->getMessage());
      }
    }
    // Si quien busca es comisionista, qué se le puede compartir (en prueba: ModuleActivation::BROKERS).
    if (\SCM\Commercial\Calls\BrokerMarks::enabled($this->settings, \SCM\Core\Auth::employeeId())) {
      try {
        $detail['broker_notice'] = (new \SCM\Commercial\Calls\BrokerMarks($this->db))->noticeFor($detail['ticket']);
      } catch (\Throwable $exception) {
        error_log('[tareas:comisionista] ' . $exception->getMessage());
      }
    }
    // Qué falta saber del cliente para calificar la búsqueda (en prueba: ModuleActivation::QUALIFICATION).
    if ($this->policy->canAct(\SCM\Commercial\Requirements\ClientRequirements::ACTION) && $this->qualifies()) {
      try {
        $detail['qualification'] = (new \SCM\Commercial\Requirements\ClientRequirements($this->db))->status($detail['ticket'], time());
      } catch (\Throwable $exception) {
        error_log('[tareas:calificacion] ' . $exception->getMessage());
      }
    }
    // Tarea perdida o postergada: Mercadeo anota qué hizo para recuperar al cliente (en prueba: ModuleActivation::RECOVERY).
    if ($this->policy->canAct(\SCM\Commercial\Recovery\MarketingRecoveries::ACTION) && \SCM\Commercial\Recovery\MarketingRecoveries::enabled($this->settings, \SCM\Core\Auth::employeeId())) {
      $detail['recovery'] = (new \SCM\Commercial\Recovery\MarketingRecoveries($this->db))->applies($detail['ticket'], trim(\SCM\Core\Auth::employeeId()));
    }
    // Qué aliado recomendó el caso (en prueba: ModuleActivation::REFERRALS).
    $detail['referrals'] = \SCM\Commercial\Medios\TaskReferrals::enabled($this->settings, \SCM\Core\Auth::employeeId());
    // Listas de "Editar datos" (temas y prioridades de Llamadas), solo para quien puede editar.
    if ($this->policy->canAct('tarea_editar_datos')) {
      try {
        $detail['edit_options'] = $this->tickets->taskEditOptions();
      } catch (\Throwable $exception) {
        error_log('[tareas:editar-datos] ' . $exception->getMessage());
      }
    }
    // Gestión operativa en orden: Estudio de aseguradora sale si la tarea tiene cotización (o ya tiene estudios), Contrato
    // de mandato si tiene un estudio aprobado (o ya tiene mandatos) y Hoja de cierre si ya tiene mandato.
    $progress = $this->taskProgress($ticketPk, $detail['ticket']);
    $detail['quotes_count'] = count($progress['quotes']);
    $detail['studies_count'] = count($progress['studies']);
    $detail['studies_approved'] = count(array_filter($progress['studies'], static fn(array $study): bool => self::approvedStudy($study)));
    $detail['mandates_count'] = count($progress['mandates']);
    $detail['closing_mandate'] = $progress['closing'];
    $detail['closing_flow'] = self::closingFlow($ticketPk, $progress, $detail['studies_approved']);
    $detail['deliveries'] = $this->deliveries($ticketPk, $detail['ticket'], $progress);
    // Una tarea lleva un solo aviso nuevo: si ya lo tiene, el botón «Aviso nuevo» pasa a «Ver aviso».
    try {
      $detail['new_sign'] = (int) ((new \SCM\Commercial\CommercialSignService($this->db, $this->policy, $this->config))->taskSign($detail['ticket'])['id'] ?? 0);
    } catch (\Throwable $exception) {
      error_log('[tareas:aviso-nuevo] ' . $exception->getMessage());
    }
    // Código adelantado en borrador vinculado (también los de WordPress, que no tienen fila CCT): "Completar inmueble #código".
    try {
      $detail['draft_code'] = (new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->config))->linkedDraftCode($detail['ticket']);
    } catch (\Throwable $exception) {
      error_log('[tareas:codigo-adelantado] ' . $exception->getMessage());
    }
    JsonResponse::success([
      'html' => CommercialTicketModalView::render(
        $detail,
        $this->policy,
        $this->tickets->activeEmployeesByCargos($this->commercialCargos)
      ),
    ]);
  }
  /**
   * Avisos enviados de la tarea (correo y WhatsApp al cliente, al consultor/a y al equipo), con su estado en la cola.
   * @param array<string,mixed> $ticket
   * @param array{quotes:list<array<string,mixed>>,studies:list<array<string,mixed>>} $progress
   * @return array<string,mixed>
   */
  private function deliveries(int $ticketPk, array $ticket, array $progress): array
  {
    return (new \SCM\Commercial\TaskDeliveries($this->db))->forTask(
      $ticketPk,
      $ticket,
      array_map(static fn(array $row): int => (int) ($row['_ID'] ?? 0), $progress['quotes']),
      array_map(static fn(array $row): int => (int) ($row['_ID'] ?? 0), $progress['studies'])
    );
  }

  /** Solo la tarjeta de Avisos enviados, para actualizarla sin recargar la tarea. @param array<string,mixed> $input */
  public function ticketDeliveries(array $input): never
  {
    $this->verify($input);
    $this->authorize('ver_ticket', 'No tienes permiso para ver esta tarea.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    try {
      $ticket = $this->tickets->detail($ticketPk)['ticket'];
    } catch (\InvalidArgumentException | \RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 404);
    }
    $deliveries = $this->deliveries($ticketPk, $ticket, $this->taskProgress($ticketPk, $ticket));
    JsonResponse::success(['html' => CommercialTicketModalView::deliveriesCard($ticketPk, $deliveries, true)]);
  }

  /**
   * Cotizaciones, estudios de aseguradora y mandatos de la tarea (con la hoja de cierre del más reciente): los usan los
   * botones de Gestión operativa y el asistente. Los mandatos solo si el cargo los puede abrir; la hoja, si puede verla.
   * @param array<string,mixed> $ticket
   * @return array{quotes:list<array<string,mixed>>,studies:list<array<string,mixed>>,mandates:list<array<string,mixed>>,closing:?array<string,mixed>}
   */
  private function taskProgress(int $ticketPk, array $ticket): array
  {
    $progress = ['quotes' => [], 'studies' => [], 'mandates' => [], 'closing' => null];
    try {
      $progress['quotes'] = (new \SCM\Commercial\Quotes\CommercialQuotesRepository($this->db))->forTask($ticketPk);
    } catch (\Throwable $exception) {
      error_log('[tareas:cotizaciones] ' . $exception->getMessage());
    }
    try {
      $progress['studies'] = (new \SCM\Commercial\Studies\CommercialStudiesRepository($this->db))->forTask($ticketPk);
    } catch (\Throwable $exception) {
      error_log('[tareas:estudios] ' . $exception->getMessage());
    }
    try {
      $mandates = new \SCM\Commercial\Mandates\CommercialMandatesService($this->db, $this->policy);
      if ($this->policy->canView('mandatos')) {
        $studies = $progress['studies'];
        $rows = $mandates->repository()->forTask($ticketPk, array_map(static fn(array $study): int => (int) $study['_ID'], $studies), \SCM\Commercial\Mandates\CommercialMandatesRepository::taskProperty($ticket, $studies), (string) ($ticket['cct_created'] ?? ''));
        $progress['mandates'] = array_values(array_filter($rows, static fn(array $row): bool => $mandates->canOpen($row)));
        // Hoja de cierre: la del mandato más reciente.
        if ($mandates->canClosing() && $progress['mandates'] !== []) {
          $first = $progress['mandates'][0];
          $progress['closing'] = ['id' => (int) $first['_ID'], 'hoja' => $mandates->repository()->closing($first), 'total' => count($progress['mandates'])];
        }
      }
    } catch (\Throwable $exception) {
      error_log('[tareas:mandatos] ' . $exception->getMessage());
    }
    return $progress;
  }

  /**
   * Botón Cierre del negocio de Gestión operativa: sale cuando la tarea tiene un estudio de aseguradora (o su mandato),
   * se habilita con el estudio aprobado (o si ya hay mandato) y cuenta sus etapas: estudio aprobado, mandato creado, hoja
   * de cierre aprobada y firmado. null si no sale.
   * @param array{quotes:list<array<string,mixed>>,studies:list<array<string,mixed>>,mandates:list<array<string,mixed>>,closing:?array<string,mixed>} $progress
   * @return array{enabled:bool,done:int,total:int,next:string}|null
   */
  public static function closingFlow(int $ticketPk, array $progress, int $approvedStudies): ?array
  {
    // El mandato de esta tarea: creado desde ella o sus estudios, o uno sin firmar de su inmueble (no uno firmado de
    // otro negocio del mismo inmueble), como CommercialMandatesApiController::taskMandate.
    $studyIds = array_map(static fn(array $study): int => (int) ($study['_ID'] ?? 0), $progress['studies']);
    $mandate = null;
    foreach ($progress['mandates'] as $row) {
      // Con el negocio desistido, su mandato ya no cuenta: la tarea vuelve a cotizar o a otro estudio.
      if (\SCM\Commercial\Mandates\CommercialMandatesRepository::desisted($row)) {
        continue;
      }
      $own = trim((string) ($row['id_ticket'] ?? '')) === (string) $ticketPk || in_array((int) ($row['id_estudio_aseguradora'] ?? 0), $studyIds, true);
      if ($own || trim((string) ($row['estado'] ?? '')) !== 'Firmado') {
        $mandate = $row;
        break;
      }
    }
    $sameAsClosing = $mandate !== null && (int) ($progress['closing']['id'] ?? 0) === (int) $mandate['_ID'];
    // Sale desde que la tarea tiene un estudio de aseguradora (o su mandato), en el tema que sea: antes no aporta nada.
    if ($progress['studies'] === [] && $mandate === null) {
      return null;
    }
    $closing = $sameAsClosing ? (string) ($progress['closing']['hoja']['estado'] ?? '') : '';
    $stages = [
      [$approvedStudies > 0 || $mandate !== null, 'falta el estudio aprobado'],
      [$mandate !== null, 'crear el contrato de mandato'],
      [in_array($closing, \SCM\Commercial\Mandates\CommercialMandatesService::CLOSING_APPROVED, true), 'hoja de cierre aprobada'],
      [$mandate !== null && trim((string) ($mandate['estado'] ?? '')) === 'Firmado', 'firma digital del mandato'],
    ];
    $done = 0;
    $next = 'Negocio cerrado: mandato firmado.';
    foreach ($stages as [$ok, $label]) {
      if (!$ok) {
        $next = 'sigue ' . $label . '.';
        break;
      }
      $done++;
    }
    return ['enabled' => $approvedStudies > 0 || $mandate !== null, 'done' => $done, 'total' => count($stages), 'next' => $next];
  }

  /** Estudio aprobado que sigue en curso (no desistido): habilita el contrato de mandato. @param array<string,mixed> $study */
  private static function approvedStudy(array $study): bool
  {
    return trim((string) ($study['estado'] ?? '')) === 'Aprobado' && mb_strtolower(trim((string) ($study['estado_contrato'] ?? '')), 'UTF-8') !== 'desistido';
  }


  /**
   * Crea o edita una respuesta guía comercial desde la ventana de guías de la tarea y devuelve las tarjetas actualizadas.
   * @param array<string,mixed> $input
   */
  public function replyGuideSave(array $input): never
  {
    $this->verify($input);
    $guides = $this->replyGuidesForEditor();
    try {
      $id = $guides->saveOne([
        'id' => $input['id'] ?? 0,
        'estado' => $input['estado'] ?? '',
        'situacion' => $input['situacion'] ?? '',
        'respuesta' => $input['respuesta'] ?? '',
      ], \SCM\Core\Auth::employeeId());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 409);
    }
    $this->replyGuidesResponse($guides, $input, (int) ($input['id'] ?? 0) > 0 ? 'Respuesta guía actualizada.' : 'Respuesta guía creada.', $id);
  }

  /**
   * Elimina una respuesta guía comercial (la ventana pide confirmarlo) y deja constancia en el log del servidor.
   * @param array<string,mixed> $input
   */
  public function replyGuideDelete(array $input): never
  {
    $this->verify($input);
    $guides = $this->replyGuidesForEditor();
    $id = (int) ($input['id'] ?? 0);
    try {
      $situation = $guides->delete($id);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 409);
    }
    error_log('[tareas:respuestas-guia] Eliminada #' . $id . ' "' . $situation . '" por el funcionario ' . \SCM\Core\Auth::employeeId());
    $this->replyGuidesResponse($guides, $input, 'Respuesta guía eliminada.', 0);
  }

  /**
   * Edita una respuesta, seguimiento o nota de la cronología de la tarea (CommercialTimelineEditor): su autor o un
   * administrador, hasta MAX_EDITS veces y sin reenviarla al cliente.
   * @param array<string,mixed> $input
   */
  public function timelineEdit(array $input): never
  {
    $this->verify($input);
    [$editor, $ticketPk] = $this->timelineEditor($input);
    try {
      $result = $editor->edit($ticketPk, (string) ($input['tipo'] ?? ''), (int) ($input['id'] ?? 0), (string) ($input['texto'] ?? ''), (string) \SCM\Core\Auth::employeeId(), $this->policy->canManage());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 409);
    }
    JsonResponse::success(['message' => $result['message'], 'refresh' => true]);
  }

  /**
   * Elimina una entrada de la cronología (la ventana pide confirmarlo) y deja una nota interna de constancia.
   * @param array<string,mixed> $input
   */
  public function timelineDelete(array $input): never
  {
    $this->verify($input);
    [$editor, $ticketPk] = $this->timelineEditor($input);
    $type = (string) ($input['tipo'] ?? '');
    $id = (int) ($input['id'] ?? 0);
    try {
      $message = $editor->delete($ticketPk, $type, $id, (string) \SCM\Core\Auth::employeeId(), $this->policy->canManage(), \SCM\Core\Auth::user());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 409);
    }
    error_log('[tareas:historial] Eliminada ' . $type . ' #' . $id . ' de la tarea #' . $ticketPk . ' por el funcionario ' . \SCM\Core\Auth::employeeId());
    JsonResponse::success(['message' => $message, 'refresh' => true]);
  }

  /**
   * @param array<string,mixed> $input
   * @return array{0:\SCM\Commercial\CommercialTimelineEditor,1:int}
   */
  private function timelineEditor(array $input): array
  {
    $this->authorize('ver_ticket', 'No tienes permiso para ver esta tarea.');
    $this->authorize('historial_editar', 'No tienes permiso para editar el historial de las tareas.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    return [new \SCM\Commercial\CommercialTimelineEditor($this->db), $ticketPk];
  }

  private function replyGuidesForEditor(): \SCM\Commercial\CommercialReplyGuides
  {
    $this->authorize('ver_ticket', 'No tienes permiso para ver las guías.');
    $this->authorize('respuestas_guia_editar', 'No tienes permiso para editar las respuestas guía.');
    return new \SCM\Commercial\CommercialReplyGuides($this->db);
  }

  /** @param array<string,mixed> $input */
  private function replyGuidesResponse(\SCM\Commercial\CommercialReplyGuides $guides, array $input, string $message, int $id): never
  {
    $rows = $guides->forStatus((string) ($input['estado_actual'] ?? ''));
    JsonResponse::success([
      'message' => $message,
      'id' => $id,
      'html' => CommercialTicketModalView::guideCards($rows, $this->policy->canAct('responder'), true),
    ]);
  }

  /** @param array<string,mixed> $input */
  public function analyzeTicket(array $input): never
  {
    $this->verify($input);
    $this->authorize('ver_ticket', 'No tienes permiso para analizar esta tarea.');
    $this->authorize('tarea_analisis', 'No tienes permiso para generar análisis de las tareas.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    try {
      $detail = $this->tickets->detail($ticketPk);
      $todayAnalysis = $this->analyses->todayForTicket($ticketPk);
      if (is_array($todayAnalysis)) {
        JsonResponse::success([
          'analysis' => $todayAnalysis,
          'analyses' => $this->analyses->listForTicket($ticketPk),
          'reused' => true,
          'message' => 'Esta tarea ya tenía un análisis guardado hoy.',
        ]);
      }
      if ($this->analyses->countForTicket($ticketPk) >= 3) {
        JsonResponse::error('Esta tarea ya tiene 3 análisis guardados. Elimina uno anterior para generar otro.', 422);
      }
      $assistant = CommercialTaskAssistant::using(\SCM\Commercial\MiniMaxChat::fromConfig($this->config));
      if (!$assistant->isConfigured()) {
        JsonResponse::error('Configura MINIMAX_API_KEY en el .env para usar el asistente.', 422);
      }
      // La IA puede tardar hasta MINIMAX_TIMEOUT (con su reintento): que PHP no corte antes (api.php fija 60 s).
      @set_time_limit(120);
      // El asistente ve la gestión operativa de la tarea, pero solo lo que el cargo puede ver en el panel.
      $progress = $this->taskProgress($ticketPk, $detail['ticket']);
      $detail['gestion'] = [
        'cotizaciones' => $this->policy->canView('cotizaciones') ? $progress['quotes'] : [],
        'estudios' => $this->policy->canView('estudios') ? $progress['studies'] : [],
        'mandatos' => $progress['mandates'],
        'hoja_cierre' => $progress['closing']['hoja'] ?? null,
        'ocultos' => array_values(array_filter([
          $this->policy->canView('cotizaciones') ? '' : 'cotizaciones',
          $this->policy->canView('estudios') ? '' : 'estudios de aseguradora',
          $this->policy->canView('mandatos') ? '' : 'contratos de mandato',
        ])),
      ];
      $analysis = $this->analyses->save($detail['ticket'], $assistant->analyze($detail));
      JsonResponse::success([
        'analysis' => $analysis,
        'analyses' => $this->analyses->listForTicket($ticketPk),
        'reused' => false,
        'message' => 'Análisis guardado.',
      ]);
    } catch (\InvalidArgumentException | \RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /** @param array<string,mixed> $input */
  public function deleteAnalysis(array $input): never
  {
    $this->verify($input);
    $this->authorize('ver_ticket', 'No tienes permiso para eliminar análisis de esta tarea.');
    $this->authorize('tarea_analisis', 'No tienes permiso para eliminar análisis de las tareas.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $analysisId = (int) ($input['analysis_id'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    if (!$this->analyses->delete($ticketPk, $analysisId)) {
      JsonResponse::error('No se pudo eliminar el análisis seleccionado.', 404);
    }
    JsonResponse::success([
      'message' => 'Análisis eliminado.',
      'analyses' => $this->analyses->listForTicket($ticketPk),
    ]);
  }

  /** @param array<string,mixed> $input */
  public function changeStatus(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canAct('cambiar_estado')) {
      JsonResponse::error('No tienes permiso para cambiar estados comerciales.', 403);
    }
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    // Solo entre estados activos: cerrar pide su motivo (y avisa al cliente) y postergar su fecha, cada uno en su formulario.
    $status = trim((string) ($input['estado'] ?? ''));
    if (!in_array($status, CommercialStatusCatalog::OPEN, true)) {
      JsonResponse::error('Aquí solo se elige un estado activo. Para postergar o cerrar la tarea usa su botón: pide la fecha o el motivo.', 422);
    }
    try {
      $this->tickets->changeStatus($ticketPk, $status);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    JsonResponse::success(['message' => 'El estado comercial fue actualizado.']);
  }

  /** @param array<string,mixed> $input */
  public function reassign(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canAct('reasignar')) {
      JsonResponse::error('No tienes permiso para trasladar tareas.', 403);
    }
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    JsonResponse::success([
      'message' => $this->transferTask($ticketPk, trim((string) ($input['id_empleado'] ?? '')), trim((string) ($input['observacion'] ?? ''))),
      'refresh' => true,
    ]);
  }

  /**
   * Editar datos de la tarea: asunto, descripción, tema, prioridad y datos del cliente (tarea_editar_datos; ContactSync los lleva a la llamada y a la ficha del cliente). Si cambia el responsable es un
   * traslado (reasignar, con motivo) y avisa igual que Trasladar: al nuevo consultor/a y al cliente.
   * @param array<string,mixed> $input
   */
  public function editTicketData(array $input): never
  {
    $this->verify($input);
    $this->authorize('ver_ticket', 'No tienes permiso para ver esta tarea.');
    $this->authorize('tarea_editar_datos', 'No tienes permiso para editar los datos de la tarea.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $current = $this->db->getRow('SELECT `id_empleado` FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$ticketPk]);
    if (!is_array($current)) {
      JsonResponse::error('La tarea comercial no existe.', 404);
    }
    $newEmployeeId = trim((string) ($input['id_empleado'] ?? ''));
    $transfer = $newEmployeeId !== '' && $newEmployeeId !== trim((string) ($current['id_empleado'] ?? ''));
    $observacion = trim((string) ($input['observacion'] ?? ''));
    // Se valida todo antes de guardar, para no dejar la edición a medias.
    if ($transfer && !$this->policy->canAct('reasignar')) {
      JsonResponse::error('No tienes permiso para cambiar el responsable de la tarea (Trasladar tareas).', 403);
    }
    if ($transfer && $observacion === '') {
      JsonResponse::error('Escribe el motivo del cambio de responsable: queda en el historial y le llega al nuevo responsable (al cliente no).', 422);
    }
    try {
      $changes = $this->tickets->updateTaskData($ticketPk, $input, $this->tickets->taskEditOptions());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    $messages = $changes !== [] ? ['Datos de la tarea actualizados.'] : [];
    if ($transfer) {
      $messages[] = $this->transferTask($ticketPk, $newEmployeeId, $observacion);
    }
    JsonResponse::success([
      'message' => $messages !== [] ? implode(' ', $messages) : 'No hubo cambios en los datos de la tarea.',
      'changes' => $changes,
      'refresh' => true,
    ]);
  }

  /** Traslada la tarea y avisa al nuevo responsable (y al cliente). Devuelve el mensaje para la persona. */
  private function transferTask(int $ticketPk, string $newEmployeeId, string $observacion, bool $askAccept = true): string
  {
    if ($observacion === '') {
      JsonResponse::error('Escribe el motivo del traslado: queda en el historial y le llega al nuevo responsable (al cliente no).', 422);
    }

    try {
      $reassignData = $this->tickets->reassign($ticketPk, $newEmployeeId, $this->commercialCargos, $observacion);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }

    $ticket = $reassignData['ticket'];
    $target = $reassignData['target'];
    $previousName = $reassignData['previous_name'];

    $userName = \SCM\Core\Auth::user();
    if ($userName === '') {
      $userId = \SCM\Core\Auth::userId();
      $userName = $userId > 0 ? ('Usuario #' . $userId) : 'Sistema';
    }

    $newEmpNombre = (string) ($target['nombre'] ?? '');
    $newEmpCelular = (string) ($target['celular'] ?? '');
    // Aviso del panel comercial, siempre por correo y WhatsApp: enlace individual del nuevo responsable que abre la tarea.
    try {
      (new \SCM\Commercial\Calls\CommercialCallsNotifier($this->db, $this->settings))->taskReassigned($ticketPk, array_merge($ticket, [
        'id_empleado' => (string) ($target['id'] ?? $newEmployeeId),
        'nombre_empleado' => $newEmpNombre,
        'correo_empleado' => (string) ($target['correo'] ?? ''),
        'celular_empleado' => (string) ($target['celular'] ?? ''),
      ]), $previousName, wp_strip_all_tags($observacion), $userName, true, true);
    } catch (\Throwable $exception) {
      error_log('[tareas:traslado] ' . $exception->getMessage());
    }

    // Captación: quien la recibe la acepta o la devuelve (CaptationHandoff).
    $waiting = false;
    if ($askAccept) {
      $this->captationSafely(function () use (&$waiting, $ticketPk, $ticket, $target, $newEmployeeId, $newEmpNombre, $observacion): void {
        $waiting = (new \SCM\Commercial\Captation\CaptationHandoff($this->db))->start(['_ID' => $ticketPk] + $ticket, (string) ($target['id'] ?? $newEmployeeId), $newEmpNombre, wp_strip_all_tags($observacion), trim(\SCM\Core\Auth::employeeId()), time());
      });
    }
    $message = 'Tarea trasladada a ' . ($newEmpNombre ?: 'nuevo responsable') . ($waiting ? ': falta que la acepte.' : '.');
    if (trim($newEmpCelular) !== '') {
      $message .= ' Notificación por WhatsApp encolada.';
    }
    return $message;
  }

  /** Lo propio de captación que va después de una acción ya hecha: si falla, queda en el registro y no la deshace. */
  private function captationSafely(\Closure $work): void
  {
    try {
      $work();
    } catch (\Throwable $exception) {
      error_log('[captacion:registro] ' . $exception->getMessage());
    }
  }

  /**
   * Aceptar o devolver una captación trasladada, desde la ventana de la tarea.
   * @param array<string,mixed> $input
   */
  public function captationHandoff(array $input): never
  {
    $this->verify($input);
    $this->authorize('ver_ticket', 'No tienes permiso para ver esta tarea.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $accept = (string) ($input['decision'] ?? '') === 'aceptar';
    if (!$accept && (string) ($input['decision'] ?? '') !== 'devolver') {
      JsonResponse::error('Elige si la aceptas o la devuelves.', 422);
    }
    $note = stripslashes(is_scalar($input['nota'] ?? null) ? (string) $input['nota'] : '');
    $handoffs = new \SCM\Commercial\Captation\CaptationHandoff($this->db);
    try {
      $row = $handoffs->answer($ticketPk, \SCM\Core\Auth::employeeId(), $accept, $note, time());
      if (!$accept) {
        $active = array_column($this->tickets->activeEmployeesByCargos($this->commercialCargos), 'id');
        if (!in_array((string) $row['de'], array_map('strval', $active), true)) {
          $handoffs->undo((int) $row['id']);
          throw new \InvalidArgumentException(($row['de_nombre'] ?: 'Quien la tenía') . ' ya no puede recibirla. Trasládala a otra persona.');
        }
      }
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    if ($accept) {
      $this->tickets->addInternalNote($ticketPk, 'Traslado aceptado por ' . esc_html(\SCM\Core\Auth::user()) . '.');
      JsonResponse::success(['message' => 'Aceptaste la tarea: desde ahora respondes por ella.']);
    }
    $this->transferTask($ticketPk, (string) $row['de'], 'Devuelta: ' . trim(wp_strip_all_tags($note)), false);
    JsonResponse::success(['message' => 'Devuelta a ' . $row['de_nombre'] . '. Ya le avisamos.']);
  }

  /** Captaciones por revisar: ligar el inmueble a la tarea. @param array<string,mixed> $input */
  public function captationLink(array $input): never
  {
    $this->captationFix($input, fn(\SCM\Commercial\Captation\CaptationReview $review, int $task, string $me, ?string $scope): array => $review->link($task, (string) ($input['codigo'] ?? ''), $this->policy->canAct('cerrar'), $me, $scope, time()));
  }

  /** Captaciones por revisar: cuál es la otra tarea. @param array<string,mixed> $input */
  public function captationOriginal(array $input): never
  {
    $this->captationFix($input, fn(\SCM\Commercial\Captation\CaptationReview $review, int $task, string $me, ?string $scope): array => $review->setOriginal($task, $input['tarea_relacionada'] ?? '', $me, $scope, time()));
  }

  /** Captaciones por revisar: no hay nada que corregir. @param array<string,mixed> $input */
  public function captationDismiss(array $input): never
  {
    $this->captationFix($input, fn(\SCM\Commercial\Captation\CaptationReview $review, int $task, string $me, ?string $scope): array => $review->dismiss($task, (string) ($input['regla'] ?? ''), (string) ($input['ciclo'] ?? ''), stripslashes((string) ($input['nota'] ?? '')), $me, $scope, time()));
  }

  /** @param array<string,mixed> $input @param \Closure(\SCM\Commercial\Captation\CaptationReview,int,string,?string):array{message:string,nota:string} $work */
  private function captationFix(array $input, \Closure $work): never
  {
    $this->verify($input);
    $view = \SCM\Commercial\Captation\CaptationReview::VIEW;
    if (!$this->policy->canView($view) || !$this->policy->canAct(\SCM\Commercial\Captation\CaptationReview::ACTION)) JsonResponse::error('No tienes permiso para corregir captaciones.', 403);
    $me = trim(\SCM\Core\Auth::employeeId());
    if ($me === '') JsonResponse::error('No se pudo identificar al funcionario.', 403);
    $task = (int) ($input['tarea'] ?? 0);
    try {
      $result = $work(new \SCM\Commercial\Captation\CaptationReview($this->db, $this->settings), $task, $me, $this->policy->canSeeAll($view) ? null : $me);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\Throwable $exception) {
      error_log('[captacion:corregir] ' . $exception->getMessage());
      JsonResponse::error('No se pudo guardar. Intenta de nuevo.', 500);
    }
    $this->tickets->addInternalNote($task, esc_html($result['nota']));
    JsonResponse::success(['message' => $result['message']]);
  }

  /** @param array<string,mixed> $input */
  public function savePermissions(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canManage()) {
      JsonResponse::error('No tienes permiso para cambiar esta configuración.', 403);
    }
    $permissions = $input['permissions'] ?? [];
    $adminCargos = $input['admin_cargos'] ?? [];
    $employeeCargoIds = $input['employee_cargo_ids'] ?? [];
    $visibleCargoIds = $this->sanitizeCargoIds(is_array($employeeCargoIds) ? $employeeCargoIds : []);
    if ($visibleCargoIds === []) {
      JsonResponse::error('Selecciona al menos un cargo operativo visible.', 422);
    }
    try {
      $this->policy->save(is_array($permissions) ? $permissions : [], is_array($adminCargos) ? $adminCargos : []);
      if (($input['report_cargos_form'] ?? '') === '1') {
        $this->policy->saveReportCargoIds(is_array($input['report_cargos'] ?? null) ? $input['report_cargos'] : []);
      }
      $this->settings->set('commercial_employee_cargos', $visibleCargoIds, Auth::userId());
      $this->settings->refresh();
    } catch (\InvalidArgumentException | \RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    JsonResponse::success(['message' => 'Permisos y cargos visibles guardados.']);
  }

  /** @param array<string,mixed> $input */
  public function propertyUpdates(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canView('actualizaciones') && !$this->policy->canView('inicio')) {
      JsonResponse::error('No tienes permiso para consultar actualizaciones de inmuebles.', 403);
    }
    $filters = $this->propertyControlFilters($input);
    $canSeeAll = $this->policy->seesTeam('actualizaciones', $input);
    if (!$canSeeAll) {
      $filters['id_empleado'] = $this->tickets->currentEmployeeTicketFilter($this->commercialCargos);
    }
    $result = $this->tickets->propertyUpdateControl($filters, $canSeeAll);
    JsonResponse::success([
      'html' => CommercialDashboardView::renderPropertyUpdateRows($result['rows'], $canSeeAll, $this->policy->canAct('inmueble_actualizar'), $this->policy->canAct('inmueble_despublicar')),
      'total' => (int) ($result['total'] ?? 0),
      'stats' => $result['stats'] ?? [],
    ]);
  }

  /** @param array<string,mixed> $input */
  public function signsControl(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canView('avisos') && !$this->policy->canView('inicio')) {
      JsonResponse::error('No tienes permiso para consultar avisos.', 403);
    }
    $filters = $this->propertyControlFilters($input);
    $canSeeAll = $this->policy->seesTeam('avisos', $input);
    if (!$canSeeAll) {
      $filters['id_empleado'] = $this->tickets->currentEmployeeTicketFilter($this->commercialCargos);
    }
    $mode = sanitize_key((string) ($input['mode'] ?? 'maintenance'));
    $result = $this->tickets->signControl($mode, $filters, $canSeeAll);
    JsonResponse::success([
      'html' => CommercialDashboardView::renderSignControlRows($result['rows'], (string) ($result['mode'] ?? $mode)),
      'total' => (int) ($result['total'] ?? 0),
      'mode' => (string) ($result['mode'] ?? $mode),
    ]);
  }

  /** @param array<string,mixed> $input */
  public function reply(array $input): never
  {
    $this->verify($input);
    $this->authorize('responder', 'No tienes permiso para responder tareas.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $message = trim(wp_kses_post(stripslashes((string) ($input['respuesta'] ?? ''))));
    if ($message === '') {
      JsonResponse::error('La respuesta no puede estar vacía.', 422);
    }
    // Responder solo mueve la tarea entre estados abiertos: postergar y cerrar tienen su propio formulario.
    $newStatus = trim((string) ($input['estado'] ?? '__keep__'));
    if ($newStatus !== '__keep__' && $newStatus !== '' && !in_array($newStatus, CommercialStatusCatalog::OPEN, true)) {
      JsonResponse::error('Desde Responder solo se elige un estado activo. Para postergar o cerrar usa su botón.', 422);
    }
    // Se revisa antes de guardar: sin el permiso no se guarda la respuesta a medias ni se le escribe al cliente.
    if ($newStatus !== '__keep__' && $newStatus !== '' && !$this->policy->canAct('cambiar_estado')) {
      JsonResponse::error('No tienes permiso para cambiar el estado de la tarea. Elige «Mantener estado actual» y envía la respuesta.', 403);
    }
    $result = $this->workflow->saveTicketResponse(
      $ticketPk,
      $message,
      '__keep__',
      false,
      self::NO_LEGACY_EMAILS,
      $this->uploadedImages('evidencia'),
      $this->uploadedDocuments()
    );
    $this->ensureWorkflowSucceeded($result);
    // El cliente siempre recibe la respuesta (correo y WhatsApp) por la conversación pública, con su enlace para responder.
    try {
      $conversation = new \SCM\Commercial\Calls\PublicTaskConversation($this->db, new \SCM\Commercial\Calls\CommercialCallsNotifier($this->db, $this->settings));
      $conversation->officerReply($ticketPk, wp_strip_all_tags($message, true), \SCM\Core\Auth::user(), \SCM\Core\Auth::employeeId());
      $result['message'] = 'Respuesta guardada. Se avisó al cliente.';
    } catch (\Throwable $exception) {
      error_log('[llamadas:respuesta] ' . $exception->getMessage());
      $result['message'] = 'Respuesta guardada, pero no se pudo avisar al cliente.';
    }

    if ($newStatus !== '' && $newStatus !== '__keep__') {
      try {
        $this->tickets->changeStatus($ticketPk, $newStatus);
      } catch (\Throwable $exception) {
        error_log('[tareas:estado] ' . $exception->getMessage());
        $result['message'] .= ' El estado comercial no se pudo cambiar: vuelve a intentarlo.';
      }
    }

    JsonResponse::success(['message' => $result['message'], 'refresh' => true]);
  }

  /** @param array<string,mixed> $input */
  public function addNote(array $input): never
  {
    $this->verify($input);
    $this->authorize('agregar_nota', 'No tienes permiso para agregar notas.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $message = trim(wp_kses_post(stripslashes((string) ($input['observacion'] ?? ''))));
    if ($message === '') {
      JsonResponse::error('La nota no puede estar vacía.', 422);
    }
    $this->workflowResponse(
      $this->workflow->saveNote($ticketPk, $message),
      'Nota guardada.'
    );
  }

  /**
   * Registrar gestión: lo que el consultor/a hizo por fuera del panel (llamó, escribió, atendió) o que no hay oferta
   * compatible. Queda como nota interna y es lo que detiene las alertas de seguimiento (ContactLog, TaskEventReader).
   * @param array<string,mixed> $input
   */
  public function contactLog(array $input): never
  {
    $this->verify($input);
    $this->authorize('responder', 'No tienes permiso para registrar gestiones.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $input = array_map(static fn(mixed $value): mixed => is_string($value) ? stripslashes($value) : $value, $input);
    try {
      $note = ($input['tipo'] ?? '') === 'sin_oferta' ? \SCM\Commercial\FollowUp\ContactLog::noOffer($input) : \SCM\Commercial\FollowUp\ContactLog::contact($input);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    if ($this->taskRow($ticketPk) === []) {
      JsonResponse::error('La tarea ya no existe.', 404);
    }
    $this->tickets->addInternalNote($ticketPk, esc_html($note));
    $this->db->update($this->db->table('jet_cct_tickets'), \SCM\Commercial\TaskTouch::stamp(), ['_ID' => $ticketPk]);
    JsonResponse::success(['message' => 'Gestión registrada.', 'refresh' => true]);
  }

  /**
   * Sugerir barrios: los cercanos con inmuebles que cumplen lo que busca el cliente (NeighborhoodSuggester).
   * @param array<string,mixed> $input
   */
  public function neighborhoods(array $input): never
  {
    [$task, $suggester] = $this->neighborhoodTask($input);
    try {
      JsonResponse::success($suggester->suggest($task, trim(\SCM\Core\Auth::employeeId()), time()));
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /**
   * Lo que respondió el cliente sobre los barrios sugeridos; queda también como gestión registrada.
   * @param array<string,mixed> $input
   */
  public function neighborhoodsAnswer(array $input): never
  {
    [$task, $suggester] = $this->neighborhoodTask($input);
    $input = array_map(static fn(mixed $value): mixed => is_string($value) ? stripslashes($value) : $value, $input);
    try {
      $note = $suggester->answer($task, $input, trim(\SCM\Core\Auth::employeeId()), time());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    $this->tickets->addInternalNote((int) $task['_ID'], esc_html($note));
    JsonResponse::success(['message' => 'Respuestas guardadas.']);
  }

  /**
   * @param array<string,mixed> $input
   * @return array{0:array<string,mixed>,1:\SCM\Commercial\Neighborhoods\NeighborhoodSuggester}
   */
  private function neighborhoodTask(array $input): array
  {
    $this->verify($input);
    $this->authorize('responder', 'No tienes permiso para sugerir barrios al cliente.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $task = $this->taskRow($ticketPk);
    if ($task === []) {
      JsonResponse::error('La tarea ya no existe.', 404);
    }
    return [$task, new \SCM\Commercial\Neighborhoods\NeighborhoodSuggester($this->db, $this->settings)];
  }

  /**
   * Ofertas de compra de una tarea de venta (CommercialPurchaseOffers).
   * @param array<string,mixed> $input
   */
  public function purchaseOffers(array $input): never
  {
    [$task, $offers] = $this->offersTask($input);
    try {
      JsonResponse::success($offers->view($task));
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /** @param array<string,mixed> $input */
  public function purchaseOfferSave(array $input): never
  {
    [$task, $offers] = $this->offersTask($input);
    $input = array_map(static fn(mixed $value): mixed => is_string($value) ? stripslashes($value) : $value, $input);
    try {
      $note = $offers->save($task, $input, trim(\SCM\Core\Auth::employeeId()), time());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    $this->tickets->addInternalNote((int) $task['_ID'], esc_html($note));
    JsonResponse::success(['message' => 'Oferta guardada.']);
  }

  /**
   * @param array<string,mixed> $input
   * @return array{0:array<string,mixed>,1:\SCM\Commercial\CommercialPurchaseOffers}
   */
  private function offersTask(array $input): array
  {
    $this->verify($input);
    $this->authorize('ver_ticket', 'No tienes permiso para ver esta tarea.');
    $this->authorize(\SCM\Commercial\CommercialPurchaseOffers::ACTION, 'No tienes permiso para registrar ofertas de compra.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $task = $this->taskRow($ticketPk);
    if ($task === []) {
      JsonResponse::error('La tarea ya no existe.', 404);
    }
    return [$task, new \SCM\Commercial\CommercialPurchaseOffers($this->db, $this->settings)];
  }

  /**
   * Origen y canal de la tarea (TaskOrigin).
   * @param array<string,mixed> $input
   */
  public function taskOrigin(array $input): never
  {
    [$task, $origin] = $this->originTask($input);
    try {
      JsonResponse::success($origin->view($task) + ['campanas' => $this->campaigns() ? (new \SCM\Commercial\Attribution\CampaignEvents($this->db, $this->settings))->view((int) $task['_ID']) : null]);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /** @param array<string,mixed> $input */
  public function taskOriginSave(array $input): never
  {
    [$task, $origin] = $this->originTask($input);
    $input = array_map(static fn(mixed $value): mixed => is_string($value) ? stripslashes($value) : $value, $input);
    try {
      // Primero la campaña: si algo falta, no queda guardada la mitad.
      $campaign = $this->campaigns() ? (new \SCM\Commercial\Attribution\CampaignEvents($this->db, $this->settings))->save((int) $task['_ID'], $input, trim(\SCM\Core\Auth::employeeId()), time()) : '';
      if ($campaign !== '') {
        $this->db->update($this->db->table('jet_cct_tickets'), \SCM\Commercial\TaskTouch::stamp(time()), ['_ID' => (int) $task['_ID']]);
        $this->tickets->addInternalNote((int) $task['_ID'], esc_html($campaign));
      }
      $note = $origin->save($task, $input, trim(\SCM\Core\Auth::employeeId()), time());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    if ($note !== '') $this->tickets->addInternalNote((int) $task['_ID'], esc_html($note));
    JsonResponse::success(['message' => $note . $campaign !== '' ? 'Origen y canal guardados.' : 'No hubo cambios en el origen ni en el canal.']);
  }

  /**
   * Quién recomendó el caso (TaskReferrals); con «buscar», los aliados que coinciden.
   * @param array<string,mixed> $input
   */
  public function taskReferral(array $input): never
  {
    [$task, $referrals, $canVerify] = $this->referralTask($input);
    if (isset($input['buscar'])) JsonResponse::success(['aliados' => $referrals->search(is_string($input['buscar']) ? stripslashes($input['buscar']) : '')]);
    JsonResponse::success($referrals->view($task, trim(\SCM\Core\Auth::employeeId()), $canVerify));
  }

  /** @param array<string,mixed> $input */
  public function taskReferralSave(array $input): never
  {
    [$task, $referrals, $canVerify] = $this->referralTask($input);
    $input = array_map(static fn(mixed $value): mixed => is_string($value) ? stripslashes($value) : $value, $input);
    $review = trim((string) ($input['estado'] ?? '')) !== '';
    if ($review ? !$canVerify : !$this->policy->canAct(\SCM\Commercial\Medios\TaskOrigin::ACTION)) JsonResponse::error('No tienes permiso para esto.', 403);
    try {
      $note = $referrals->{$review ? 'review' : 'save'}($task, $input, trim(\SCM\Core\Auth::employeeId()), time());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    $this->db->update($this->db->table('jet_cct_tickets'), \SCM\Commercial\TaskTouch::stamp(time()), ['_ID' => (int) $task['_ID']]);
    $this->tickets->addInternalNote((int) $task['_ID'], esc_html($note));
    JsonResponse::success(['message' => $review ? 'Revisión guardada.' : 'Guardado. Queda por verificar.']);
  }

  /**
   * @param array<string,mixed> $input
   * @return array{0:array<string,mixed>,1:\SCM\Commercial\Medios\TaskReferrals,2:bool}
   */
  private function referralTask(array $input): array
  {
    $this->verify($input);
    $this->authorize('ver_ticket', 'No tienes permiso para ver esta tarea.');
    $canVerify = $this->policy->canAct(\SCM\Commercial\Medios\TaskReferrals::ACTION);
    if (!$canVerify) $this->authorize(\SCM\Commercial\Medios\TaskOrigin::ACTION, 'No tienes permiso para anotar quién recomendó.');
    if (!\SCM\Commercial\Medios\TaskReferrals::enabled($this->settings, \SCM\Core\Auth::employeeId())) JsonResponse::error('Quién recomendó todavía no está activo para ti.', 403);
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $task = $this->taskRow($ticketPk);
    if ($task === []) JsonResponse::error('La tarea ya no existe.', 404);
    if (!\SCM\Commercial\Medios\TaskReferrals::applies($task)) JsonResponse::error('Esto se anota en tareas de arriendo, venta o captación.', 422);
    return [$task, new \SCM\Commercial\Medios\TaskReferrals($this->db), $canVerify];
  }

  /** Si esta persona puede anotar la campaña por la que llegó un cliente. */
  private function campaigns(): bool
  {
    return \SCM\Commercial\ModuleActivation::includes(\SCM\Core\Auth::employeeId(), \SCM\Commercial\ModuleActivation::scope($this->settings, \SCM\Commercial\ModuleActivation::CAMPAIGNS));
  }

  /**
   * @param array<string,mixed> $input
   * @return array{0:array<string,mixed>,1:\SCM\Commercial\Medios\TaskOrigin}
   */
  private function originTask(array $input): array
  {
    $this->verify($input);
    $this->authorize('ver_ticket', 'No tienes permiso para ver esta tarea.');
    $this->authorize(\SCM\Commercial\Medios\TaskOrigin::ACTION, 'No tienes permiso para corregir el origen de la tarea.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $task = $this->taskRow($ticketPk);
    if ($task === []) {
      JsonResponse::error('La tarea ya no existe.', 404);
    }
    return [$task, new \SCM\Commercial\Medios\TaskOrigin($this->db, $this->settings)];
  }

  /**
   * Recuperación de Mercadeo de una tarea perdida o postergada (MarketingRecoveries).
   * @param array<string,mixed> $input
   */
  public function taskRecovery(array $input): never
  {
    [$task, $recoveries] = $this->recoveryTask($input);
    try {
      JsonResponse::success($recoveries->view($task, trim(\SCM\Core\Auth::employeeId())));
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /** @param array<string,mixed> $input */
  public function taskRecoverySave(array $input): never
  {
    [$task, $recoveries] = $this->recoveryTask($input);
    $input = array_map(static fn(mixed $value): mixed => is_string($value) ? stripslashes($value) : $value, $input);
    try {
      $note = $recoveries->save($task, $input, trim(\SCM\Core\Auth::employeeId()), time());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    $this->tickets->addInternalNote((int) $task['_ID'], esc_html($note));
    $this->db->update($this->db->table('jet_cct_tickets'), \SCM\Commercial\TaskTouch::stamp(time()), ['_ID' => (int) $task['_ID']]);
    JsonResponse::success(['message' => ($input['quitar'] ?? '') !== '' ? 'Intervención quitada.' : 'Intervención registrada.']);
  }

  /**
   * @param array<string,mixed> $input
   * @return array{0:array<string,mixed>,1:\SCM\Commercial\Recovery\MarketingRecoveries}
   */
  private function recoveryTask(array $input): array
  {
    $this->verify($input);
    $this->authorize('ver_ticket', 'No tienes permiso para ver esta tarea.');
    $this->authorize(\SCM\Commercial\Recovery\MarketingRecoveries::ACTION, 'No tienes permiso para anotar recuperaciones de Mercadeo.');
    if (!\SCM\Commercial\Recovery\MarketingRecoveries::enabled($this->settings, \SCM\Core\Auth::employeeId())) {
      JsonResponse::error('Las recuperaciones de Mercadeo todavía no están activas para ti.', 403);
    }
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $task = $this->taskRow($ticketPk);
    if ($task === []) {
      JsonResponse::error('La tarea ya no existe.', 404);
    }
    return [$task, new \SCM\Commercial\Recovery\MarketingRecoveries($this->db)];
  }

  /**
   * Gestionar contacto: buscar a la persona por un registro («llamadas:55») o por su celular, correo o documento completo.
   * @param array<string,mixed> $input
   */
  public function contactLookup(array $input): never
  {
    $this->contactAnswer($input, fn(\SCM\Commercial\Contact\ContactRestrictions $contacts, array $clean): array => $contacts->lookup((string) ($clean['q'] ?? ''), (string) ($clean['ref'] ?? '')) + [
      'motivos' => \SCM\Commercial\Contact\ContactRestrictions::REASONS + \SCM\Commercial\Contact\ContactBoard::EXTRA, 'pruebas' => \SCM\Commercial\Contact\ContactPolicy::PROOFS, 'hoy' => (new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota')))->format('Y-m-d'), 'canales' => \SCM\Commercial\Contact\ContactRestrictions::CHANNELS, 'finalidades' => \SCM\Commercial\Contact\ContactRestrictions::PURPOSES, 'formatos' => \SCM\Commercial\Contact\ContactPermissions::FORMATS, 'fuentes' => \SCM\Commercial\Contact\ContactRestrictions::SOURCES,
      'pausa' => (new \DateTimeImmutable('+' . \SCM\Commercial\Contact\ContactPolicy::from($this->settings)['dias_pausa'] . ' days', new \DateTimeZone('America/Bogota')))->format('Y-m-d'), 'token' => bin2hex(random_bytes(16)),
    ]);
  }

  /** @param array<string,mixed> $input */
  public function contactSave(array $input): never
  {
    $this->contactAnswer($input, fn(\SCM\Commercial\Contact\ContactRestrictions $contacts, array $clean): array => (new \SCM\Commercial\Contact\ContactBoard($this->db, $this->settings))->save($clean, trim(\SCM\Core\Auth::employeeId()), time()));
  }

  /** @param array<string,mixed> $input */
  public function contactLift(array $input): never
  {
    $this->contactAnswer($input, static fn(\SCM\Commercial\Contact\ContactRestrictions $contacts, array $clean): array => ['message' => $contacts->lift($clean, trim(\SCM\Core\Auth::employeeId()), time())]);
  }

  /** Anular una autorización mal registrada. @param array<string,mixed> $input */
  public function contactVoid(array $input): never
  {
    $this->contactAnswer($input, fn(\SCM\Commercial\Contact\ContactRestrictions $contacts, array $clean): array => ['message' => (new \SCM\Commercial\Contact\ContactPermissions($this->db))->void((int) ($clean['id'] ?? 0), (string) ($clean['detalle'] ?? ''), trim(\SCM\Core\Auth::employeeId()), time())]);
  }

  /** Prorrogar o responder una solicitud de datos personales. @param array<string,mixed> $input */
  public function dataRequestSave(array $input): never
  {
    $this->contactAnswer($input, fn(\SCM\Commercial\Contact\ContactRestrictions $contacts, array $clean): array => ['message' => (new \SCM\Commercial\Contact\ContactBoard($this->db, $this->settings))->handle($clean, trim(\SCM\Core\Auth::employeeId()), time())]);
  }

  /** Bajas y pausas: la lista se ve con su subpestaña, aunque el módulo esté en prueba. @param array<string,mixed> $input */
  public function contactList(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canSubview('notificaciones', 'bajas')) JsonResponse::error('No tienes permiso para ver las bajas y pausas.', 403);
    JsonResponse::success(['html' => \SCM\Views\ContactRestrictionsView::results((new \SCM\Commercial\Contact\ContactBoard($this->db, $this->settings))->listing($input, time()), $this->managesContacts())]);
  }

  private function managesContacts(): bool
  {
    return $this->policy->canAct(\SCM\Commercial\Contact\ContactRestrictions::ACTION) && \SCM\Commercial\Contact\ContactRestrictions::enabled($this->settings, \SCM\Core\Auth::employeeId());
  }

  /** @param array<string,mixed> $input @param callable(\SCM\Commercial\Contact\ContactRestrictions,array<string,mixed>):array<string,mixed> $work */
  private function contactAnswer(array $input, callable $work): never
  {
    $this->verify($input);
    if (!$this->managesContacts()) JsonResponse::error('No tienes permiso para gestionar bajas y pausas.', 403);
    $clean = array_map(static fn(mixed $value): mixed => is_string($value) ? stripslashes($value) : $value, $input);
    try {
      JsonResponse::success($work(new \SCM\Commercial\Contact\ContactRestrictions($this->db), $clean));
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /**
   * Ficha del cliente: lo que busca y qué tan importante es cada dato (ClientRequirements).
   * @param array<string,mixed> $input
   */
  public function clientRequirements(array $input): never
  {
    [$task, $requirements] = $this->requirementsTask($input);
    try {
      $view = $requirements->view($task);
      if (!$this->qualifies()) $view['calificacion'] = null;
      JsonResponse::success($view + ['puede_exceptuar' => $this->policy->canAct(\SCM\Commercial\Requirements\ClientRequirements::EXCEPT)]);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /** Si a esta persona le salen los avisos de calificación. */
  private function qualifies(): bool
  {
    return \SCM\Commercial\ModuleActivation::includes(\SCM\Core\Auth::employeeId(), \SCM\Commercial\ModuleActivation::scope($this->settings, \SCM\Commercial\ModuleActivation::QUALIFICATION));
  }

  /** @param array<string,mixed> $input */
  public function clientRequirementsSave(array $input): never
  {
    [$task, $requirements] = $this->requirementsTask($input);
    $raw = is_string($input['ficha'] ?? null) ? $input['ficha'] : '';
    $card = json_decode($raw, true) ?? json_decode(stripslashes($raw), true);
    $me = trim(\SCM\Core\Auth::employeeId());
    $reason = is_string($input['excepcion'] ?? null) ? trim($input['excepcion']) : '';
    if ($reason !== '' && (!$this->policy->canAct(\SCM\Commercial\Requirements\ClientRequirements::EXCEPT) || !$this->qualifies())) {
      JsonResponse::error('No tienes permiso para calificar una búsqueda a la que le faltan datos.', 403);
    }
    $changes = [];
    $problem = '';
    try {
      $changes = $requirements->save($task, is_array($card) ? $card : [], $me, time());
      $task = $this->taskRow((int) $task['_ID']);
      if (is_scalar($input['necesidad'] ?? null) && ($need = $requirements->relate($task, max(0, (int) $input['necesidad']), $me, time())) !== '') $changes[] = $need;
      if ($reason !== '') $changes[] = 'Calificada con excepción. Faltaba: ' . $requirements->except($task, $reason, $me, time());
    } catch (\InvalidArgumentException $exception) {
      $problem = $exception->getMessage();
    }
    // Lo que alcanzó a guardarse deja su nota aunque la excepción o el vínculo no hayan pasado.
    if ($changes !== []) {
      $this->tickets->addInternalNote((int) $task['_ID'], esc_html("Ficha del cliente actualizada:\n" . implode("\n", $changes)));
    }
    if ($problem !== '') JsonResponse::error($problem, 422);
    if ($this->qualifies()) $requirements->checkQualified($task, time());
    $status = $this->qualifies() ? $requirements->status($task, time()) : null;
    $missing = $status !== null && $status['estado'] === \SCM\Commercial\Requirements\Qualification::PENDING ? ' Para calificarla falta: ' . mb_strtolower(implode(', ', $status['faltan'])) . '.' : '';
    JsonResponse::success(['message' => ($changes !== [] ? 'Ficha del cliente guardada.' : 'No hubo cambios en la ficha.') . $missing, 'changes' => $changes, 'calificacion' => $status]);
  }

  /**
   * @param array<string,mixed> $input
   * @return array{0:array<string,mixed>,1:\SCM\Commercial\Requirements\ClientRequirements}
   */
  private function requirementsTask(array $input): array
  {
    $this->verify($input);
    $this->authorize('ver_ticket', 'No tienes permiso para ver esta tarea.');
    $this->authorize(\SCM\Commercial\Requirements\ClientRequirements::ACTION, 'No tienes permiso para la ficha del cliente.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $task = $this->taskRow($ticketPk);
    if ($task === []) {
      JsonResponse::error('La tarea ya no existe.', 404);
    }
    $glossary = new \SCM\Commercial\Calls\CommercialCallsRepository($this->db);
    $list = static fn(int $id): array => array_map('strval', array_column($glossary->glossary($id), 'value'));
    return [$task, new \SCM\Commercial\Requirements\ClientRequirements($this->db, ['tipos' => $list(783), 'destinaciones' => $list(785), 'barrios' => $this->tickets->neighborhoodOptions()], $this->settings)];
  }

  /**
   * Conclusión de gerencia sobre la encuesta de un cliente. No deja nota en la tarea: el consultor/a no debe ver la respuesta.
   * @param array<string,mixed> $input
   */
  public function qualityReview(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canView('calidad')) {
      JsonResponse::error('No tienes permiso para revisar encuestas.', 403);
    }
    try {
      (new \SCM\Surveys\SurveyEngine($this->db, \SCM\Commercial\Quality\QualitySurvey::PANEL))->review((int) ($input['id'] ?? 0), (string) ($input['decision'] ?? ''), stripslashes((string) ($input['nota'] ?? '')), trim(\SCM\Core\Auth::employeeId()), time());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    JsonResponse::success(['message' => 'Revisión guardada.']);
  }

  /**
   * Ayuda de la IA para una alerta (FollowUpAssistant): quien ve la alerta y puede usar la IA en las tareas.
   * @param array<string,mixed> $input
   */
  public function followUpHelp(array $input): never
  {
    $this->verify($input);
    $this->authorize('tarea_analisis', 'No tienes permiso para usar la IA en las tareas.');
    if (!$this->policy->canView('seguimiento')) {
      JsonResponse::error('No tienes permiso para ver las alertas de seguimiento.', 403);
    }
    $id = (int) ($input['id'] ?? 0);
    $owner = (new \SCM\Commercial\FollowUp\FollowUpIncidents($this->db))->owner($id);
    $me = trim(\SCM\Core\Auth::employeeId());
    if ($owner === null || (!$this->policy->canSeeAll('seguimiento') && ($me === '' || $owner !== $me))) {
      JsonResponse::error('Esta alerta no es de tus tareas.', 403);
    }
    @set_time_limit(120);
    try {
      $assistant = new \SCM\Commercial\FollowUp\FollowUpAssistant($this->db, \SCM\Commercial\MiniMaxChat::fromConfig($this->config));
      JsonResponse::success(['ayuda' => $assistant->help($id, \SCM\Commercial\FollowUp\FollowUpPolicy::from($this->settings), time())]);
    } catch (\InvalidArgumentException | \RuntimeException $exception) {
      if ($exception instanceof \PDOException) { throw $exception; }
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /**
   * Decisión de supervisión sobre una alerta de seguimiento, con su constancia en la tarea.
   * @param array<string,mixed> $input
   */
  public function followUpDecide(array $input): never
  {
    $this->verify($input);
    $this->authorize('seguimiento_supervisar', 'No tienes permiso para revisar alertas de seguimiento.');
    if (!$this->policy->canSeeAll('seguimiento')) {
      JsonResponse::error('Para revisar alertas necesitas ver las de todo el equipo.', 403);
    }
    $decision = (string) ($input['decision'] ?? '');
    $note = stripslashes((string) ($input['nota'] ?? ''));
    try {
      $row = (new \SCM\Commercial\FollowUp\FollowUpIncidents($this->db))->decide((int) ($input['id'] ?? 0), $decision, $note, trim(\SCM\Core\Auth::employeeId()), time());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    $control = \SCM\Commercial\FollowUp\FollowUpPolicy::RULES[$row['regla']][0] ?? $row['regla'];
    $this->tickets->addInternalNote($row['id_tarea'], esc_html('Alerta de seguimiento (' . $control . ') ' . ($decision === 'revisada' ? 'revisada por supervisión' : 'marcada como falsa alarma') . ': ' . trim(wp_strip_all_tags($note, true))));
    JsonResponse::success(['message' => $decision === 'revisada' ? 'Revisión guardada.' : 'Alerta quitada.']);
  }

  /** @param array<string,mixed> $input */
  public function followUp(array $input): never
  {
    $this->verify($input);
    $this->authorize('seguimiento', 'No tienes permiso para registrar seguimientos.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $message = trim(wp_kses_post(stripslashes((string) ($input['observacion'] ?? ''))));
    if ($message === '') {
      JsonResponse::error('El seguimiento no puede estar vacío.', 422);
    }
    $result = $this->workflow->save(
      $ticketPk,
      $message,
      '__keep__',
      '__keep__',
      '__keep__',
      false,
      self::NO_LEGACY_EMAILS,
      $this->uploadedImages('evidencia'),
      $this->uploadedDocuments(),
      '',
      '',
      '',
      false
    );
    $this->ensureWorkflowSucceeded($result);
    // El seguimiento es interno (la revisión de la tarea entre coordinación y consultor/a): el cliente no lo recibe ni lo
    // ve en su enlace. Le llega al responsable (si lo registró otra persona) y a las copias de Notificaciones internas.
    try {
      $task = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$ticketPk]);
      if ($task !== null) {
        (new \SCM\Commercial\Calls\CommercialCallsNotifier($this->db, $this->settings))->followUpRegistered($ticketPk, $task, wp_strip_all_tags($message, true), \SCM\Core\Auth::user(), \SCM\Core\Auth::employeeId());
      }
    } catch (\Throwable $exception) {
      error_log('[tareas:seguimiento-interno] ' . $exception->getMessage());
    }
    JsonResponse::success(['message' => 'Seguimiento guardado.', 'refresh' => true]);
  }

  /** @param array<string,mixed> $input */
  public function postpone(array $input): never
  {
    $this->verify($input);
    $this->authorize('postergar', 'No tienes permiso para postergar tareas.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $message = trim(wp_kses_post(stripslashes((string) ($input['observacion'] ?? ''))));
    if ($message === '') {
      JsonResponse::error('El motivo de postergación es obligatorio.', 422);
    }
    $resume = self::resumeDate((string) ($input['fecha_retomar'] ?? ''));
    if ($resume === null) {
      JsonResponse::error('Elige la fecha para retomar la tarea: desde mañana en adelante.', 422);
    }
    // Arriendo y venta: también se dice si la pausa se habló con el cliente y qué se hará al retomarla (TaskClosures).
    $before = $this->taskRow($ticketPk);
    $closures = \SCM\Commercial\Closures\ClosureCatalog::appliesTo($before, \SCM\Core\Auth::employeeId(), $this->settings) ? new \SCM\Commercial\Closures\TaskClosures($this->db, $this->settings, \SCM\Commercial\Closures\TaskClosures::asksProof($this->settings, \SCM\Core\Auth::employeeId())) : null;
    if ($closures?->alreadySaved($ticketPk, $input['token'] ?? '')) {
      JsonResponse::success(['message' => 'La tarea ya quedó postergada.', 'refresh' => true]);
    }
    $next = '';
    if (\SCM\Commercial\Captation\CaptationTrial::applies($before, \SCM\Core\Auth::employeeId(), \SCM\Commercial\Captation\CaptationTrial::scope($this->settings))) {
      try {
        $next = \SCM\Commercial\Captation\CaptationClosing::nextStep($input['proxima_accion'] ?? '');
      } catch (\InvalidArgumentException $exception) {
        JsonResponse::error($exception->getMessage(), 422);
      }
    }
    $chosen = is_scalar($input['motivo_postergacion'] ?? null) ? trim(stripslashes((string) $input['motivo_postergacion'])) : '';
    $extra = $closures !== null && in_array($chosen, \SCM\Commercial\Closures\ClosureCatalog::pauseOptions(\SCM\Commercial\CommercialTaskReasons::options($this->settings, 'postergacion'), \SCM\Commercial\Closures\ClosureCatalog::kind($before)), true);
    $reason = $extra ? $chosen : $this->taskReason('postergacion', $input['motivo_postergacion'] ?? '');
    $pause = null;
    if ($closures !== null) {
      try {
        $pause = $closures->preparePause($input, $reason, $resume->getTimestamp(), $ticketPk, self::hasUploads(['evidencia', 'documento']), time());
      } catch (\InvalidArgumentException $exception) {
        JsonResponse::error($exception->getMessage(), 422);
      }
    }
    $reason = $this->writtenReason('postergacion', $reason, $input['motivo_otro'] ?? '');
    $agency = $this->competitorAgency($reason, $input['inmobiliaria'] ?? '');
    // El motivo elegido es interno: queda en su columna y en una nota interna (el historial lo ve el cliente).
    $result = $this->workflow->postponeTicket(
      $ticketPk,
      $message,
      self::NO_LEGACY_EMAILS,
      $this->uploadedImages('evidencia'),
      $this->uploadedDocuments(),
      true
    );
    $this->ensureWorkflowSucceeded($result);
    $this->tickets->changeStatus($ticketPk, 'Postergado');
    $this->tickets->setResumeDate($ticketPk, $resume->getTimestamp());
    $this->tickets->setTaskReason($ticketPk, 'postergacion', $reason, $agency);
    $this->reasonNote($ticketPk, 'Motivo de la postergación', self::reasonWithAgency($reason, $agency) . ($pause !== null ? '. ' . rtrim($pause['nota'], '.') : '') . ($next !== '' ? '. Al retomar: ' . rtrim($next, '.') : ''));
    if ($next !== '') {
      $this->captationSafely(fn() => (new \SCM\Commercial\Captation\CaptationClosing($this->db))->recordPause($ticketPk, $next, $resume->getTimestamp(), trim(\SCM\Core\Auth::employeeId()), time()));
    }
    if ($closures !== null) {
      $this->recordClosure($closures, $before, ['motivo' => $reason] + $pause['fila'], $agency);
      $this->warnRepeatedPause($closures, $ticketPk);
    } elseif (\SCM\Commercial\Closures\ClosureCatalog::kind($before) !== '') {
      $this->recordClosure(new \SCM\Commercial\Closures\TaskClosures($this->db, $this->settings), $before, \SCM\Commercial\Closures\TaskClosures::plain('postergacion', $reason, $resume->getTimestamp()), $agency);
    }
    $label = self::longDate($resume);
    $notice = $this->clientNotice($ticketPk, static fn(\SCM\Commercial\Calls\CommercialCallsNotifier $notifier, array $task) => $notifier->taskPostponed($ticketPk, $task, wp_strip_all_tags($message, true), $label, \SCM\Core\Auth::user(), \SCM\Core\Auth::employeeId()));
    $this->staffNotice($ticketPk, \SCM\Commercial\Calls\CommercialCallsNotifier::EVENT_POSTPONED, 'Postergada hasta el ' . $label, self::withReason(self::reasonWithAgency($reason, $agency), $message));
    JsonResponse::success(['message' => 'Tarea postergada hasta el ' . $label . '.' . $notice, 'refresh' => true]);
  }

  /**
   * Pone o cambia la fecha para retomar de una tarea que ya está postergada (las de antes de que Postergar la pidiera
   * quedaron sin fecha y no vuelven solas a Nuevo). No cambia el estado ni avisa al cliente: deja una nota interna.
   * @param array<string,mixed> $input
   */
  public function resumeDateSet(array $input): never
  {
    $this->verify($input);
    $this->authorize('postergar', 'No tienes permiso para postergar tareas.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $task = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$ticketPk]);
    if ($task === null || !CommercialStatusCatalog::isPostponed((string) ($task['estado_comercial'] ?? ''), (string) ($task['estado'] ?? ''))) {
      JsonResponse::error('Solo se pone fecha para retomar a una tarea postergada. Para postergarla, usa Postergar.', 422);
    }
    $resume = self::resumeDate((string) ($input['fecha_retomar'] ?? ''));
    if ($resume === null) {
      JsonResponse::error('Elige la fecha para retomar la tarea: desde mañana en adelante.', 422);
    }
    if (!$this->tickets->hasResumeColumn()) {
      JsonResponse::error('Falta la columna fecha_retomar en la base: php bin/add-task-resume-field.php --aplicar', 500);
    }
    $before = (int) ($task[\SCM\Commercial\CommercialTicketsRepository::RESUME_COLUMN] ?? 0);
    $this->tickets->setResumeDate($ticketPk, $resume->getTimestamp());
    if (\SCM\Commercial\Closures\ClosureCatalog::kind($task) !== '') {
      try {
        (new \SCM\Commercial\Closures\TaskClosures($this->db, $this->settings))->correctResume($ticketPk, $resume->getTimestamp(), time());
      } catch (\Throwable $exception) {
        error_log('[cierres:fecha-retomar] ' . $exception->getMessage());
      }
    }
    $label = self::longDate($resume);
    $zone = new \DateTimeZone(\SCM\Support\ColombiaBusinessCalendar::TIMEZONE);
    $previous = $before > 0 ? 'antes: ' . (new \DateTimeImmutable('@' . $before))->setTimezone($zone)->format('d/m/Y') : 'no tenía fecha';
    $this->workflow->saveNote($ticketPk, 'Fecha para retomar la tarea postergada: ' . $label . ' (' . $previous . '). Ese día vuelve sola a Nuevo. No se avisó al cliente.');
    JsonResponse::success(['message' => 'La tarea vuelve a Nuevo el ' . $label . '.', 'refresh' => true]);
  }

  /** @param array<string,mixed> $input */
  public function activate(array $input): never
  {
    $this->verify($input);
    $this->authorize('activar', 'No tienes permiso para activar tareas.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $message = trim(wp_kses_post(stripslashes((string) ($input['motivo'] ?? ''))));
    $status = trim((string) ($input['estado'] ?? 'Nuevo'));
    if ($message === '' || !in_array($status, CommercialStatusCatalog::OPEN, true)) {
      JsonResponse::error('Selecciona un estado activo e indica el motivo.', 422);
    }
    $result = $this->workflow->activateTicket(
      $ticketPk,
      $message,
      $this->uploadedImages('evidencia'),
      $this->uploadedDocuments(),
      true
    );
    $this->ensureWorkflowSucceeded($result);
    $this->tickets->changeStatus($ticketPk, $status);
    $this->tickets->setResumeDate($ticketPk, null);
    $notice = $this->clientNotice($ticketPk, static fn(\SCM\Commercial\Calls\CommercialCallsNotifier $notifier, array $task) => $notifier->taskReopened($ticketPk, $task, wp_strip_all_tags($message, true), \SCM\Core\Auth::user(), \SCM\Core\Auth::employeeId()));
    $this->staffNotice($ticketPk, \SCM\Commercial\Calls\CommercialCallsNotifier::EVENT_REOPENED, 'Reabierta en ' . $status, $message);
    JsonResponse::success(['message' => (string) ($result['message'] ?? 'Tarea activada.') . $notice, 'refresh' => true]);
  }

  /** @param array<string,mixed> $input */
  public function close(array $input): never
  {
    $this->verify($input);
    $this->authorize('cerrar', 'No tienes permiso para cerrar tareas.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    $message = trim(wp_kses_post(stripslashes((string) ($input['observacion'] ?? ''))));
    $before = $this->taskRow($ticketPk);
    if (\SCM\Commercial\Closures\ClosureCatalog::appliesTo($before, \SCM\Core\Auth::employeeId(), $this->settings)) {
      $this->closeAnswered($ticketPk, $before, $message, $input);
    }
    $status = trim((string) ($input['estado'] ?? 'Finalizado'));
    if ($message === '' || !in_array($status, CommercialStatusCatalog::CLOSED, true)) {
      JsonResponse::error('Selecciona un estado de cierre e indica el motivo.', 422);
    }
    // En una tarea de venta, "Vendido" se registra con Marcar inmueble vendido: así la venta cuenta en las metas.
    if ($status === \SCM\Commercial\CommercialPropertySaleService::SOLD && \SCM\Commercial\CommercialPropertySaleService::appliesTo($this->taskRow($ticketPk))) {
      JsonResponse::error('Para cerrar como Vendido usa «Marcar inmueble vendido»: registra la venta para las metas.', 422);
    }
    // Captación: con qué inmueble se captó o cuál es la otra tarea (CaptationClosing).
    $captation = \SCM\Commercial\Captation\CaptationTrial::applies($before, \SCM\Core\Auth::employeeId(), \SCM\Commercial\Captation\CaptationTrial::scope($this->settings)) ? new \SCM\Commercial\Captation\CaptationClosing($this->db) : null;
    $plan = null;
    if ($captation !== null) {
      try {
        $plan = $captation->prepare($before, $status, $input);
      } catch (\InvalidArgumentException $exception) {
        JsonResponse::error($exception->getMessage(), 422);
      }
    }
    // Desistido (arriendo o venta) se explica con un motivo de desistimiento; los demás cierres, con uno de cierre.
    $list = \SCM\Commercial\CommercialTaskReasons::closureList($status);
    $reason = $list === 'desistimiento' ? $this->desistReason($input['motivo_cierre'] ?? '') : $this->taskReason($list, $input['motivo_cierre'] ?? '');
    $reason = $this->writtenReason($list, $reason, $input['motivo_otro'] ?? '');
    $agency = $this->competitorAgency($reason, $input['inmobiliaria'] ?? '');
    $history = self::withReason(self::reasonWithAgency($reason, $agency), $message);
    $result = $this->workflow->closeTicket($ticketPk, $message, true, $this->uploadedImages('evidencia'), $this->uploadedDocuments());
    $this->ensureWorkflowSucceeded($result);
    $this->tickets->changeStatus($ticketPk, $status);
    $this->tickets->setResumeDate($ticketPk, null);
    $this->tickets->setTaskReason($ticketPk, $list, $reason, $agency);
    $this->reasonNote($ticketPk, $list === 'desistimiento' ? 'Motivo del desistimiento' : 'Motivo del cierre', self::reasonWithAgency($reason, $agency));
    if ($captation !== null) {
      if ($plan['nota'] !== '') $this->reasonNote($ticketPk, 'Captación', $plan['nota']);
      $this->captationSafely(fn() => $captation->record($before, $plan, trim(\SCM\Core\Auth::employeeId()), time()));
    }
    // Venta con el formulario de siempre: también queda su fila, para contar cada cierre una sola vez.
    if (\SCM\Commercial\Closures\ClosureCatalog::kind($before) !== '') {
      $this->recordClosure(new \SCM\Commercial\Closures\TaskClosures($this->db, $this->settings), $before, \SCM\Commercial\Closures\TaskClosures::plain('cierre', $reason), $agency);
    }
    $notice = in_array($status, \SCM\Commercial\Calls\CommercialCallsNotifier::SILENT_CLOSURES, true)
      ? ''
      : $this->clientNotice($ticketPk, static fn(\SCM\Commercial\Calls\CommercialCallsNotifier $notifier, array $task) => $notifier->taskClosed($ticketPk, $task, $status, wp_strip_all_tags($message, true), \SCM\Core\Auth::user(), \SCM\Core\Auth::employeeId()));
    $this->staffNotice($ticketPk, \SCM\Commercial\Calls\CommercialCallsNotifier::EVENT_CLOSED, 'Cerrada como ' . $status, $history);
    JsonResponse::success(['message' => 'Tarea cerrada como ' . $status . '.' . $notice, 'refresh' => true]);
  }

  /**
   * Cierre de una tarea de arriendo o de venta: se dice qué pasó con el cliente y de ahí sale el estado (TaskClosures). El cliente
   * recibe solo la observación, y nada si pidió que no lo contacten.
   * @param array<string,mixed> $task
   * @param array<string,mixed> $input
   */
  private function closeAnswered(int $ticketPk, array $task, string $message, array $input): never
  {
    if ($message === '') {
      JsonResponse::error('Escribe la observación del cierre.', 422);
    }
    $closures = new \SCM\Commercial\Closures\TaskClosures($this->db, $this->settings, \SCM\Commercial\Closures\TaskClosures::asksProof($this->settings, \SCM\Core\Auth::employeeId()));
    if ($closures->alreadySaved($ticketPk, $input['token'] ?? '')) {
      JsonResponse::success(['message' => 'La tarea ya quedó cerrada.', 'refresh' => true]);
    }
    try {
      $plan = $closures->prepareClose($task, $input, self::hasUploads(['evidencia', 'documento']), trim(\SCM\Core\Auth::employeeId()), \SCM\Core\Auth::userId());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
    $status = $plan['estado'];
    $result = $this->workflow->closeTicket($ticketPk, $message, true, $this->uploadedImages('evidencia'), $this->uploadedDocuments());
    $this->ensureWorkflowSucceeded($result);
    $this->tickets->changeStatus($ticketPk, $status);
    $this->tickets->setResumeDate($ticketPk, null);
    $this->tickets->setTaskReason($ticketPk, \SCM\Commercial\CommercialTaskReasons::closureList($status), $plan['motivo'], $plan['inmobiliaria']);
    $this->reasonNote($ticketPk, 'Cierre', rtrim($plan['nota'], '.'));
    $this->recordClosure($closures, $task, $plan['fila'], $plan['inmobiliaria']);
    if ($plan['silencio'] && \SCM\Commercial\Contact\ContactRestrictions::enabled($this->settings, \SCM\Core\Auth::employeeId())) {
      // «No quiere que lo contacten más» vale en todas las listas, no solo en esta tarea.
      try {
        (new \SCM\Commercial\Contact\ContactRestrictions($this->db))->fromTask($task, trim(\SCM\Core\Auth::employeeId()), time());
      } catch (\Throwable $exception) {
        error_log('[bajas:cierre] ' . $exception->getMessage());
      }
    }
    $notice = $plan['silencio'] || in_array($status, \SCM\Commercial\Calls\CommercialCallsNotifier::SILENT_CLOSURES, true)
      ? ''
      : $this->clientNotice($ticketPk, static fn(\SCM\Commercial\Calls\CommercialCallsNotifier $notifier, array $row) => $notifier->taskClosed($ticketPk, $row, $status, wp_strip_all_tags($message, true), \SCM\Core\Auth::user(), \SCM\Core\Auth::employeeId()));
    $this->staffNotice($ticketPk, \SCM\Commercial\Calls\CommercialCallsNotifier::EVENT_CLOSED, 'Cerrada como ' . $status, esc_html($plan['nota']) . ' ' . $message);
    JsonResponse::success(['message' => 'Tarea cerrada como ' . $status . '.' . $notice, 'refresh' => true]);
  }

  /**
   * La tarea ya se cerró o se postergó: si falla la fila de estadísticas se registra el error y no se deshace la acción.
   * @param array<string,mixed> $task
   * @param array<string,mixed> $row
   */
  private function recordClosure(\SCM\Commercial\Closures\TaskClosures $closures, array $task, array $row, string $agency): void
  {
    try {
      $closures->record($task, $row, trim(\SCM\Core\Auth::employeeId()), time(), $agency);
    } catch (\Throwable $exception) {
      error_log('[cierres:registro] ' . $exception->getMessage());
    }
  }

  /** Segunda postergación seguida sin ningún avance: la ve supervisión (los mismos de las alertas de seguimiento). */
  private function warnRepeatedPause(\SCM\Commercial\Closures\TaskClosures $closures, int $ticketPk): void
  {
    try {
      $task = $this->taskRow($ticketPk);
      $times = $closures->pausesInARow($task);
      $scope = \SCM\Commercial\FollowUp\FollowUpTrial::scope($this->settings);
      if ($times >= 2 && \SCM\Commercial\FollowUp\FollowUpTrial::includes((string) ($task['id_empleado'] ?? ''), $scope)) {
        (new \SCM\Commercial\Calls\CommercialCallsNotifier($this->db, $this->settings))->followUpEscalated($ticketPk, $task, [
          'nivel' => 3, 'motivo' => 'Se ha postergado ' . $times . ' veces seguidas sin avance', 'limite' => '', 'accion' => '', 'clave' => 'postergada' . $times . '.' . date('Ymd'),
        ], \SCM\Commercial\FollowUp\FollowUpTrial::supervisors($this->db, $scope));
      }
    } catch (\Throwable $exception) {
      error_log('[cierres:postergaciones] ' . $exception->getMessage());
    }
  }

  /** @param list<string> $fields */
  private static function hasUploads(array $fields): bool
  {
    foreach ($fields as $field) {
      foreach ((array) ($_FILES[$field]['error'] ?? []) as $error) {
        if ((int) $error === UPLOAD_ERR_OK) return true;
      }
    }
    return false;
  }

  /** Formatos del soporte de una venta. */
  private const SALE_PROOF = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

  /**
   * Marcar inmueble vendido desde una tarea de venta (CommercialPropertySaleService): con el permiso de cerrar y sobre
   * una tarea que la persona puede ver. La venta se le acredita al responsable de la tarea.
   * @param array<string,mixed> $input
   */
  public function markSold(array $input): never
  {
    $this->verify($input);
    $this->authorize('cerrar', 'No tienes permiso para cerrar tareas.');
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($ticketPk);
    if ((string) ($input['confirmar'] ?? '') !== '1') {
      JsonResponse::error('Confirma que el inmueble se vendió.', 422);
    }
    try {
      $result = (new \SCM\Commercial\CommercialPropertySaleService($this->db, $this->settings))->markSold($this->taskRow($ticketPk), $input);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 409);
    }
    // El soporte de la venta (cierre de ventas, en prueba). La venta ya quedó: si esto falla, sale en Ventas por revisar.
    if (\SCM\Commercial\ModuleActivation::includes(\SCM\Core\Auth::employeeId(), \SCM\Commercial\ModuleActivation::scope($this->settings, \SCM\Commercial\ModuleActivation::SALES))) {
      try {
        $proof = (string) (StoredFileService::fromRuntime()->storeFiles('soporte_archivo', self::SALE_PROOF, 1, 'Promesa o escritura')[0]['url'] ?? '') ?: mb_substr(trim(strip_tags(is_scalar($input['soporte_venta'] ?? null) ? (string) $input['soporte_venta'] : '')), 0, 200);
        (new \SCM\Commercial\Sales\SaleReviews($this->db))->fromTask($result['venta'], $result['codigo'], $ticketPk, $proof, trim(\SCM\Core\Auth::employeeId()), time());
        if ($proof === '') $result['message'] .= ' Falta su soporte: agrégalo en Inmuebles › Ventas por revisar.';
      } catch (\Throwable $exception) {
        error_log('[venta:soporte] ' . $exception->getMessage());
        $result['message'] .= ' No se pudo guardar el soporte: agrégalo en Inmuebles › Ventas por revisar.';
      }
    }
    JsonResponse::success(['message' => $result['message'], 'refresh' => true]);
  }

  /** @return array<string,mixed> La fila de la tarea, o vacía si no existe. */
  private function taskRow(int $ticketPk): array
  {
    $row = $ticketPk > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$ticketPk]) : null;
    return is_array($row) ? $row : [];
  }

  /** Motivo de la lista (CommercialTaskReasons) o error 422 si falta o no es de la lista. */
  private function taskReason(string $list, mixed $value): string
  {
    try {
      return \SCM\Commercial\CommercialTaskReasons::pick($this->settings, $list, $value);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /** Motivo de desistimiento (Configuración más el glosario «Razón de desistir») o error 422 si falta o no es de la lista. */
  private function desistReason(mixed $value): string
  {
    try {
      return \SCM\Commercial\CommercialTaskReasons::pickDesist($this->settings, $this->db, $value);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /**
   * Con «Otro», el motivo que escribió la persona (limpio y, si es nuevo, agregado a su lista de Configuración); si no,
   * el elegido. Error 422 si falta el texto o pasa de cinco palabras.
   */
  private function writtenReason(string $list, string $reason, mixed $written): string
  {
    $offered = $list === 'desistimiento'
      ? \SCM\Commercial\CommercialTaskReasons::desistOptions($this->settings, $this->db)
      : \SCM\Commercial\CommercialTaskReasons::options($this->settings, $list);
    try {
      return \SCM\Commercial\CommercialTaskReasons::resolveOther($this->settings, $list, $reason, is_scalar($written) ? stripslashes((string) $written) : '', $offered, \SCM\Core\Auth::userId());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /**
   * Con qué inmobiliaria se hizo el negocio, si el motivo lo pregunta (CompetitorAgencies): la del catálogo o, si es
   * nueva, agregada a él. Vacío si no se dijo (es opcional) o si el motivo no la pide. Error 422 si el nombre es muy largo.
   */
  private function competitorAgency(string $reason, mixed $value): string
  {
    if (!\SCM\Commercial\CompetitorAgencies::asked($reason)) {
      return '';
    }
    try {
      return \SCM\Commercial\CompetitorAgencies::resolve($this->db, $value, trim(\SCM\Core\Auth::employeeId()));
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /** «Vendió con otra inmobiliaria (inmobiliaria: X)» para la nota interna y los avisos internos. */
  private static function reasonWithAgency(string $reason, string $agency): string
  {
    return $agency === '' ? $reason : $reason . ' (inmobiliaria: ' . $agency . ')';
  }

  /** "Motivo: X." delante de lo escrito, para los avisos internos (el cliente recibe solo lo escrito). */
  private static function withReason(string $reason, string $message): string
  {
    return 'Motivo: ' . esc_html($reason) . '. ' . $message;
  }

  /**
   * El motivo elegido como nota interna de la tarea (jet_cct_notas_ticket): el equipo lo ve en la cronología y el cliente
   * no, porque el historial (jet_cct_historial_del_ticket) sí sale en su vista pública. Un fallo no deshace la acción.
   */
  private function reasonNote(int $ticketPk, string $label, string $reason): void
  {
    // Directa (no saveNote): no cuenta como un seguimiento más de la tarea.
    try {
      $now = time();
      $stamp = date('Y-m-d H:i:s', $now);
      $employeeId = trim(\SCM\Core\Auth::employeeId());
      $this->db->insert($this->db->table('jet_cct_notas_ticket'), [
        'cct_status' => 'publish', 'id_ticket' => $ticketPk, 'id_empleado' => $employeeId, 'fecha' => $now, 'nombre' => \SCM\Core\Auth::user(),
        'observacion' => $label . ': ' . esc_html($reason) . '.', 'cct_author_id' => $employeeId, 'cct_created' => $stamp, 'cct_modified' => $stamp,
      ]);
    } catch (\Throwable $exception) {
      error_log('[tareas:motivo] ' . $exception->getMessage());
    }
  }

  /** @param array<string,mixed> $input */
  private function notificationService(array $input, bool $sending = false): CommercialNotificationsService
  {
    $this->verify($input);
    if (!$this->policy->canView('notificaciones') || ($sending && !$this->policy->canAct('enviar_notificacion'))) {
      JsonResponse::error('No tienes permiso para usar esta función de Notificaciones.', 403);
    }
    return new CommercialNotificationsService($this->db, $this->policy);
  }

  public function notificationRecipients(array $input): never
  {
    $service = $this->notificationService($input);
    try {
      $result = $service->search(
        (string) ($input['type'] ?? 'propietarios_activos'), mb_substr(trim((string) ($input['q'] ?? '')), 0, 150),
        max(1, (int) ($input['page'] ?? 1)), 20, (string) ($input['contract_status'] ?? ''),
        mb_substr(trim((string) ($input['inmueble_simi'] ?? '')), 0, 50), mb_substr(trim((string) ($input['contract_number'] ?? '')), 0, 50)
      );
      JsonResponse::success($result);
    } catch (\InvalidArgumentException | \RuntimeException $exception) {
      if ($exception instanceof \PDOException) { throw $exception; }
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  public function notificationQueue(array $input): never
  {
    $service = $this->notificationService($input);
    JsonResponse::success($service->notificationQueue($input));
  }

  public function notificationDetail(array $input): never
  {
    $service = $this->notificationService($input);
    $row = $service->notificationDetail((int) ($input['id'] ?? 0));
    if ($row === null) {
      JsonResponse::error('La notificación no está disponible.', 404);
    }
    JsonResponse::success($row);
  }

  public function deleteNotification(array $input): never
  {
    $service = $this->notificationService($input);
    $this->authorize('eliminar_notificacion', 'Solo los administradores pueden eliminar notificaciones.');
    try {
      $service->deleteNotification((int) ($input['id'] ?? 0));
      JsonResponse::success(['message' => 'Notificación eliminada de la cola. Se conserva en el informe de auditoría.']);
    } catch (\RuntimeException $exception) {
      if ($exception instanceof \PDOException) { throw $exception; }
      JsonResponse::error($exception->getMessage(), 409);
    }
  }

  public function notificationReport(array $input): never
  {
    $service = $this->notificationService($input);
    try {
      JsonResponse::success($service->notificationReport($input));
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  private function actorEditor(array $input): \SCM\Commercial\CommercialActorEditor
  {
    $this->notificationService($input);
    $this->authorize('editar_actor', 'No tienes permiso para editar datos de actores.');
    return new \SCM\Commercial\CommercialActorEditor($this->db, $this->policy);
  }

  public function actorDetail(array $input): never
  {
    $editor = $this->actorEditor($input);
    try { JsonResponse::success($editor->detail((string) ($input['type'] ?? ''), (int) ($input['id'] ?? 0))); }
    catch (\RuntimeException $exception) {
      if ($exception instanceof \PDOException) { throw $exception; }
      JsonResponse::error($exception->getMessage(), 404);
    }
  }

  public function actorPreview(array $input): never
  {
    $editor = $this->actorEditor($input);
    try { JsonResponse::success($editor->preview((string) ($input['type'] ?? ''), (int) ($input['id'] ?? 0), $input)); }
    catch (\InvalidArgumentException | \RuntimeException $exception) {
      if ($exception instanceof \PDOException) { throw $exception; }
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  public function actorSave(array $input): never
  {
    $editor = $this->actorEditor($input);
    try { JsonResponse::success($editor->save((string) ($input['token'] ?? ''), (array) ($input['targets'] ?? []))); }
    catch (\InvalidArgumentException | \RuntimeException $exception) {
      if ($exception instanceof \PDOException) { throw $exception; }
      JsonResponse::error($exception->getMessage(), 409);
    }
  }

  public function sendNotifications(array $input): never
  {
    $service = $this->notificationService($input, true);
    try {
      $type = (string) ($input['type'] ?? 'propietarios_activos');
      $ids = (array) ($input['ids'] ?? []);
      if ((string) ($input['all_filtered'] ?? '') === '1') {
        $ids = $service->idsForFilter($type, (string) ($input['q'] ?? ''), 501, (string) ($input['contract_status'] ?? ''), (string) ($input['inmueble_simi'] ?? ''), (string) ($input['contract_number'] ?? ''));
        if (count($ids) > 500) {
          throw new \InvalidArgumentException('Ajusta los filtros a un máximo de 500 contactos.');
        }
        $ids = array_values(array_diff($ids, array_map('intval', (array) ($input['exclude_ids'] ?? []))));
      }
      if (count($ids) > 500) {
        throw new \InvalidArgumentException('Selecciona hasta 500 destinatarios por envío. Ajusta los filtros.');
      }
      $media = [];
      $file = (array) ($_FILES['media'] ?? []);
      if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $media = StoredFileService::fromRuntime()->storeNotificationMedia($file, (string) ($input['media_type'] ?? ''));
      }
      $service->asService(($input['servicio'] ?? '') === '1')->prepareDelivery((string) ($input['request_id'] ?? ''), $media);
      $result = $service->enqueue($type, $ids, (array) ($input['channels'] ?? []), trim((string) ($input['subject'] ?? '')), trim((string) ($input['message'] ?? '')), (string) ($input['whatsapp_template'] ?? ''));
      JsonResponse::success($result + ['message' => sprintf('%d notificaciones en cola; %d sin contacto válido, %d bloqueadas por preferencias y %d con error.', $result['queued'], $result['invalid'], $result['filtered'], $result['failed'])]);
    } catch (\InvalidArgumentException | \RuntimeException $exception) {
      if ($exception instanceof \PDOException) { throw $exception; }
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  public function signLookup(array $input): never
  {
    $this->verify($input);
    try {
      $service = new \SCM\Commercial\CommercialSignService($this->db, $this->policy, $this->config);
      JsonResponse::success($service->lookup((int) ($input['id_ticket'] ?? 0), trim((string) ($input['id_inmueble'] ?? ''))));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  public function signSave(array $input): never
  {
    $this->verify($input);
    try {
      $service = new \SCM\Commercial\CommercialSignService($this->db, $this->policy, $this->config, $this->settings);
      $service->authorize();
      JsonResponse::success($service->save($input, static fn(): array => StoredFileService::fromRuntime()->storeRequiredImages('fotos', 3)));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\PDOException $exception) {
      throw $exception;
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /** «Ver aviso» desde la tarea: quien ve la tarea ve los avisos registrados en ella (solo los de esa tarea). */
  public function taskSignView(array $input): never
  {
    $this->verify($input);
    $this->authorize('ver_ticket', 'No tienes permiso para ver esta tarea.');
    $taskId = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($taskId);
    $task = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$taskId]);
    $sign = is_array($task) ? (new \SCM\Commercial\CommercialSignService($this->db, $this->policy, $this->config))->taskSign($task, (int) ($input['id'] ?? 0)) : null;
    if ($sign === null) JsonResponse::error('No se encontró el aviso de esta tarea.', 404);
    JsonResponse::success(['aviso' => $sign]);
  }

  /**
   * Avisos › Avisos registrados y Mis avisos: «Ver aviso» (fotos, ubicación y página pública). Con el permiso de Avisos en
   * fachada; quien solo ve lo suyo (o entra desde Mi portafolio) abre solo los que registró, por su id_empleado.
   * @param array<string,mixed> $input
   */
  public function signRegistryView(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canView('avisos')) JsonResponse::error('No tienes permiso para ver los avisos.', 403);
    $person = $this->policy->seesTeam('avisos', $input) ? null : trim(\SCM\Core\Auth::employeeId());
    $sign = (new \SCM\Commercial\Signs\CommercialSignRegistry($this->db))->find((int) ($input['id'] ?? 0), $person);
    if ($sign === null) JsonResponse::error('No se encontró el aviso o no es tuyo.', 404);
    JsonResponse::success(['aviso' => (new \SCM\Commercial\CommercialSignService($this->db, $this->policy, $this->config))->signDetail($sign)]);
  }

  public function taskSignForm(array $input): never
  {
    $this->verify($input);
    $this->authorize('ver_ticket', 'No tienes permiso para ver esta tarea.');
    $taskId = (int) ($input['ticket_pk'] ?? 0);
    $this->authorizeTicketScope($taskId);
    try {
      $this->authorizeTaskTool(\SCM\Commercial\CommercialTaskTools::SIGN, $taskId);
      // Código adelantado creado en WordPress (solo el post): se le crea su fila CCT para que el aviso lo encuentre.
      $task = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$taskId]);
      $entry = new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->config);
      // El aviso nuevo va pegado a un código: la tarea debe tener su inmueble o su código adelantado.
      if (!is_array($task) || $entry->linkedCode($task) <= 0) throw new \InvalidArgumentException('Primero ingresa el inmueble o genera su código adelantado con «Ingresar inmueble»: el aviso nuevo se registra con ese código.');
      $entry->ensureDraftRow($task);
      $service = new \SCM\Commercial\CommercialSignService($this->db, $this->policy, $this->config);
      JsonResponse::success(['html'=>'<div class="commercial-entry-shell">' . \SCM\Views\CommercialSignView::render($service, $this->policy, $service->taskContext($taskId)) . '</div>']);
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  private function preapprovalService(): \SCM\Commercial\CommercialOwnerPreapprovalService
  {
    return new \SCM\Commercial\CommercialOwnerPreapprovalService($this->db, $this->policy);
  }

  public function preapprovalLookup(array $input): never
  {
    $this->verify($input);
    try {
      JsonResponse::success($this->preapprovalService()->lookup(trim((string) ($input['document'] ?? ''))));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /** PDF de la simulación de ingreso neto y crédito preaprobado para el propietario, con el diseño de las actas (Chromium). */
  public function preapprovalPdf(array $input): never
  {
    $this->verify($input);
    try {
      $payload = json_decode(is_string($input['payload'] ?? null) ? $input['payload'] : '', true);
      $service = $this->preapprovalService();
      $service->authorize();
      $service->syncUsury();
      $estimate = $service->estimate(is_array($payload) ? $payload : []);
      $bytes = \SCM\Commercial\CommercialOwnerPreapprovalPdf::bytes($estimate, $service->signer());
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      error_log('[commercial-preapproval-pdf] ' . $exception->getMessage());
      JsonResponse::error($exception->getMessage(), 503);
    }
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . \SCM\Commercial\CommercialOwnerPreapprovalPdf::filename($estimate) . '"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
  }

  private function authorizeTool(string $tool, string $message): void
  {
    if (!$this->policy->canSubview('herramientas', $tool)) {
      JsonResponse::error($message, 403);
    }
  }

  /** Calculadora de mercado: rutas, barrios, tipos, destinaciones, estratos y estados reales de la tabla de inmuebles. */
  public function marketOptions(array $input): never
  {
    $this->verify($input);
    $this->authorizeTool('calculadora_mercado', 'No tienes permiso para usar la calculadora de mercado.');
    try {
      JsonResponse::success(['options' => (new \SCM\Commercial\Tools\MarketStatsService($this->db))->options(), 'admin' => $this->policy->canAct('mercado_vista_completa')]);
    } catch (\Throwable $exception) {
      error_log('[commercial-tools-market] ' . $exception->getMessage());
      JsonResponse::error('No se pudieron cargar los filtros de la calculadora de mercado.', 500);
    }
  }

  /** Valores por m²; el listado de inmuebles (códigos y barrios) solo viaja con la vista completa. */
  public function marketAnalyze(array $input): never
  {
    $this->verify($input);
    $this->authorizeTool('calculadora_mercado', 'No tienes permiso para usar la calculadora de mercado.');
    $filters = ['estados' => array_values(array_filter(array_map(static fn($value): string => trim((string) $value), is_array($input['estados'] ?? null) ? $input['estados'] : []), static fn(string $value): bool => $value !== ''))];
    foreach (['ruta', 'barrio', 'estrato', 'tipo_inmueble', 'categoria', 'destinacion', 'habitaciones', 'edad', 'parqueadero', 'deposito', 'vigilancia'] as $key) {
      $filters[$key] = is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';
    }
    if ($filters['estados'] === []) {
      JsonResponse::error('Selecciona al menos un estado del inmueble.', 422);
    }
    $result = ['venta' => [], 'arriendo' => [], 'items' => [], 'without_area' => 0];
    try {
      $result = (new \SCM\Commercial\Tools\MarketStatsService($this->db))->analyze($filters);
    } catch (\Throwable $exception) {
      error_log('[commercial-tools-market] ' . $exception->getMessage());
      JsonResponse::error('No se pudo calcular la estadística de mercado.', 500);
    }
    $admin = $this->policy->canAct('mercado_vista_completa');
    $round = static fn(array $values): array => array_map(static fn(float $value): float => round($value, 2), $values);
    JsonResponse::success([
      'admin' => $admin,
      'venta' => $round($result['venta']),
      'arriendo' => $round($result['arriendo']),
      'without_area' => $result['without_area'],
      'items' => $admin ? array_map(static fn(array $item): array => ['precio' => round($item['precio'], 2), 'area' => round($item['area'], 2), 'm2' => round($item['m2'], 2)] + $item, $result['items']) : [],
    ]);
  }

  /**
   * Generador UTM: fuentes, medios y campañas que ya registró el tracker de dashboard-marketing (solo lectura). No envía
   * datos de visitantes; el catálogo del equipo llega con la vista.
   */
  public function utmOptions(array $input): never
  {
    $this->verify($input);
    $this->authorizeTool('generador_utm', 'No tienes permiso para usar el generador UTM.');
    $options = ['campaigns' => []];
    try {
      $options = (new \SCM\Commercial\Tools\UtmTrackerOptions($this->db))->options();
    } catch (\Throwable $exception) {
      error_log('[commercial-tools-utm] ' . $exception->getMessage());
      JsonResponse::error('No se pudieron cargar las campañas del tracker.', 500);
    }
    JsonResponse::success($options);
  }

  /** @return array<string,string> */
  private function cleaningInput(array $input): array
  {
    $clean = [];
    foreach (['m2', 'jornada', 'distancia', 'dificultad', 'trabajador', 'cliente', 'direccion'] as $key) {
      $clean[$key] = is_scalar($input[$key] ?? null) ? trim(strip_tags((string) $input[$key])) : '';
    }
    return $clean;
  }

  /** Calculadora de aseo: costos, márgenes y utilidades solo viajan con la vista interna. */
  public function cleaningCalculate(array $input): never
  {
    $this->verify($input);
    $this->authorizeTool('calculadora_aseo', 'No tienes permiso para usar la calculadora de aseo.');
    $result = [];
    try {
      $result = \SCM\Commercial\Tools\CleaningCalculator::calculate((new \SCM\Commercial\Tools\CleaningSettings($this->db))->read(), $this->cleaningInput($input));
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\Throwable $exception) {
      error_log('[commercial-tools-cleaning] ' . $exception->getMessage());
      JsonResponse::error('No se pudo calcular el servicio de aseo.', 500);
    }
    $internal = $this->policy->canAct('aseo_vista_interna');
    $public = ['input', 'horas', 'protocolo', 'base', 'iva', 'total', 'cliente'];
    JsonResponse::success(['internal' => $internal, 'result' => $internal ? $result : array_intersect_key($result, array_flip($public))]);
  }

  /** PDF de aseo para el cliente o, con la vista interna, para la inmobiliaria y el funcionario. */
  public function cleaningPdf(array $input): never
  {
    $this->verify($input);
    $this->authorizeTool('calculadora_aseo', 'No tienes permiso para usar la calculadora de aseo.');
    $mode = is_scalar($input['mode'] ?? null) ? trim((string) $input['mode']) : 'cliente';
    if (!isset(\SCM\Commercial\Tools\CleaningQuotePdf::MODES[$mode])) {
      JsonResponse::error('Tipo de PDF no válido.', 422);
    }
    if (in_array($mode, \SCM\Commercial\Tools\CleaningQuotePdf::INTERNAL_MODES, true) && !$this->policy->canAct('aseo_vista_interna')) {
      JsonResponse::error('Tu cargo no tiene permiso para los reportes internos de aseo.', 403);
    }
    $bytes = '';
    try {
      $config = (new \SCM\Commercial\Tools\CleaningSettings($this->db))->read();
      $data = $this->cleaningInput($input);
      $result = \SCM\Commercial\Tools\CleaningCalculator::calculate($config, $data);
      $bytes = \SCM\Commercial\Tools\CleaningQuotePdf::bytes($mode, $result, $config, ['cliente' => $data['cliente'], 'direccion' => $data['direccion']], $this->preapprovalService()->signer());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      error_log('[commercial-tools-cleaning-pdf] ' . $exception->getMessage());
      JsonResponse::error($exception->getMessage(), 503);
    }
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . \SCM\Commercial\Tools\CleaningQuotePdf::filename($mode) . '"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
  }

  /** Configuración de los servicios del formulario de inmueble con su ámbito (editar, actualizar o publicar desde el listado). */
  private function entryConfig(array $input): array
  {
    return $this->config + \SCM\Commercial\CommercialPropertyEntryService::scopeFromInput($input) + ['datos_tipo' => \SCM\Commercial\PropertyData\PropertyTypeData::enabled($this->settings, trim(\SCM\Core\Auth::employeeId())), 'avisos_formulario' => \SCM\Commercial\PropertyChecks\PropertyChecksService::enabled($this->settings, trim(\SCM\Core\Auth::employeeId())), 'excepciones_precio' => \SCM\Commercial\PriceReview\PriceExceptions::enabled($this->settings, trim(\SCM\Core\Auth::employeeId()))];
  }

  private function propertyOperations(\SCM\Commercial\CommercialPropertyEntryService $service): \SCM\Commercial\CommercialPropertyOperationService
  {
    return new \SCM\Commercial\CommercialPropertyOperationService($this->db, $this->settings, $service);
  }

  /**
   * Solicitudes del propietario que la acción deja atendidas, para mostrarlas en su formulario: solo a quien ve Inmuebles ›
   * Solicitudes del propietario y con su alcance (todas o las de sus inmuebles).
   * @return list<array<string,mixed>>
   */
  private function ownerRequestsFor(string $code, string $action): array
  {
    if (!$this->policy->canSubview('inmuebles', 'solicitudes_propietario')) return [];
    return (new \SCM\Commercial\CommercialOwnerRequests($this->db))->pendingFor($code, $action, $this->policy->canSeeAll('inmuebles'));
  }

  /** La respuesta para el propietario escrita en el formulario de la acción; '' si la persona no puede atender esa solicitud. @param array<string,mixed> $input */
  private function ownerRequestAnswer(array $input, string $code, string $action): string
  {
    $answer = \SCM\Commercial\CommercialOwnerRequests::cleanAnswer($input['solicitud_respuesta'] ?? '');
    return $answer !== '' && $this->ownerRequestsFor($code, $action) !== [] ? $answer : '';
  }

  /** Publicar inmueble (listado de Inmuebles): después de guardar los datos y las fotos, exige la portada y publica. */
  public function propertyPublish(array $input): never
  {
    $this->verify($input);
    try {
      $service = new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig($input + ['operacion'=>'publicar']));
      JsonResponse::success($this->propertyOperations($service)->publish((int) ($input['codigo_operacion'] ?? 0), false, $this->ownerRequestAnswer($input, (string) (int) ($input['codigo_operacion'] ?? 0), 'publicar')));
    } catch (\SCM\Commercial\PropertyChecks\PropertyChecksRequired $exception) { JsonResponse::error($exception->getMessage(), 422, ['checks'=>$exception->checks]); }
    catch (\SCM\Commercial\PriceReview\PriceReviewRequired $exception) { JsonResponse::error($exception->getMessage(), 422, ['price_review'=>$exception->details]); }
    catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[inmueble:publicar] ' . $exception->getMessage()); JsonResponse::error('No se pudo publicar el inmueble. Intenta de nuevo.', 500); }
  }

  public function propertyEntryForm(array $input): never
  {
    $this->verify($input);
    try {
      $this->authorizeTaskTool(\SCM\Commercial\CommercialTaskTools::PROPERTY, (int) ($input['ticket_pk'] ?? 0));
      $service = new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig($input));
      $taskId = (int) ($input['ticket_pk'] ?? 0); $scope = $service->scope();
      $operation = $scope['operation'] ?? 'ingresar'; $code = $scope['code'] ?? 0;
      // Desde la tarea, un inmueble en borrador que ya tiene su información se edita (no se vuelve a ingresar).
      if ($scope === [] && $taskId > 0 && ($draft = $service->linkedDraftCode($service->task($taskId))) > 0 && $service->isEntered($draft)) { $operation = 'editar'; $code = $draft; }
      $operations = $operation === 'ingresar' ? null : $this->propertyOperations($service);
      if ($operations) $service->operationProperty($operation, $code, $scope === [] ? $taskId : 0);
      JsonResponse::success(['html'=>\SCM\Views\CommercialPropertyEntryView::render($service, $scope === [] ? $taskId : 0, $operation, $code, $operations, $scope === [] ? [] : $this->ownerRequestsFor((string) $code, $operation))]);
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /** Código adelantado desde la tarea: reserva el código (post + CCT) y lo vincula a la tarea. */
  public function propertyReserveCode(array $input): never
  {
    $this->verify($input);
    try {
      $this->authorizeTaskTool(\SCM\Commercial\CommercialTaskTools::PROPERTY, (int) ($input['ticket_pk'] ?? 0));
      $service = new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig($input));
      JsonResponse::success($service->reserve((int) ($input['ticket_pk'] ?? 0)));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\PDOException $exception) {
      throw $exception;
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  /** Eliminar código adelantado (captación desistida): desde la tarea o desde Inmuebles › Códigos adelantados. */
  public function propertyDiscardCode(array $input): never
  {
    $this->verify($input);
    try {
      $service = new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->config);
      JsonResponse::success($service->discardAdvanceCode((int) ($input['codigo'] ?? 0), is_scalar($input['motivo'] ?? null) ? (string) $input['motivo'] : ''));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  public function propertyEntrySave(array $input): never
  {
    $this->verify($input);
    try {
      $this->authorizeTaskTool(\SCM\Commercial\CommercialTaskTools::PROPERTY, (int) ($input['ticket_pk'] ?? 0));
      $service = new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig($input));
      $document = $_FILES['uso_suelo'] ?? null;
      $store = is_array($document) && (int) ($document['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
        ? static function () use ($document): array {
          $mime = is_file((string) ($document['tmp_name'] ?? '')) ? (new \finfo(FILEINFO_MIME_TYPE))->file($document['tmp_name']) : '';
          if ($mime !== 'application/pdf' || (int) ($document['size'] ?? 0) > 6 * 1024 * 1024) throw new \InvalidArgumentException('El uso del suelo debe ser un PDF de hasta 6 MB.');
          return StoredFileService::fromRuntime()->storeNotificationMedia($document, 'document');
        } : null;
      $operation = is_string($input['operacion'] ?? null) ? $input['operacion'] : 'ingresar';
      if (isset(\SCM\Commercial\CommercialPropertyEntryService::OPERATIONS[$operation])) {
        $evidence = $_FILES['evidencia_imagen'] ?? null;
        $storeEvidence = is_array($evidence) && (int) ($evidence['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
          ? static fn(): array => StoredFileService::fromRuntime()->storeNotificationMedia($evidence, 'image') : null;
        $taskId = (int) ($input['ticket_pk'] ?? 0);
        $code = $taskId > 0 ? (int) ($input['codigo_adelantado'] ?? 0) : (int) ($service->scope()['code'] ?? 0);
        $input['solicitud_respuesta'] = $taskId > 0 ? '' : $this->ownerRequestAnswer($input, (string) $code, $operation);
        if (($checks = $service->checks()) !== null) {
          $service->operationProperty($operation, $code, $taskId);
          $checks->beforeSave($operation, $code, $input, trim(\SCM\Core\Auth::employeeId()), time());
        }
        JsonResponse::success($this->propertyOperations($service)->save($taskId, $operation, $code, $input, $store, $storeEvidence));
      }
      $service->checks()?->install();
      $saved = $service->save((int) ($input['ticket_pk'] ?? 0), $input, $store);
      $service->checks()?->afterEntry((int) $saved['id_inmueble'], $input, trim(\SCM\Core\Auth::employeeId()), time());
      JsonResponse::success($saved);
    } catch (\SCM\Commercial\PropertyChecks\PropertyChecksRequired $exception) {
      JsonResponse::error($exception->getMessage(), 422, ['checks'=>$exception->checks]);
    } catch (\SCM\Commercial\PriceReview\PriceReviewRequired $exception) {
      JsonResponse::error($exception->getMessage(), 422, ['price_review'=>$exception->details]);
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\PDOException $exception) {
      throw $exception;
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  public function propertyNeighborhood(array $input): never
  {
    $this->verify($input);
    try {
      $service = new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig($input));
      JsonResponse::success($service->neighborhoodSuggestions((int) ($input['ticket_pk'] ?? 0), $input));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
  }

  /** Propietario de Ingresar inmueble: buscar por nombre o documento, o registrarlo (mismo permiso y tarea del formulario). */
  public function propertyOwnerSearch(array $input): never { $this->propertyOwnerRequest($input, false); }
  public function propertyOwnerSave(array $input): never { $this->propertyOwnerRequest($input, true); }

  /** Copropiedad del inmueble (propiedad horizontal): buscarla o registrarla con los datos básicos de la hoja de cierre. */
  public function propertyBuildingSearch(array $input): never { $this->propertyBuildingRequest($input, false); }
  public function propertyBuildingSave(array $input): never { $this->propertyBuildingRequest($input, true); }

  private function propertyBuildingRequest(array $input, bool $save): never
  {
    $this->verify($input);
    try {
      $buildings = (new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig($input)))->buildings();
      $taskId = (int) ($input['ticket_pk'] ?? 0);
      JsonResponse::success($save ? $buildings->register($taskId, $input) : ['items'=>$buildings->search($taskId, (string) ($input['q'] ?? ''))]);
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[inmueble:copropiedad] ' . $exception->getMessage()); JsonResponse::error('No se pudo guardar la copropiedad. Intenta de nuevo.', 500); }
  }

  /** Zonas sociales y horarios que ya dejó otro inmueble de la copropiedad (para llenar el formulario). */
  public function propertyBuildingProfile(array $input): never
  {
    $this->verify($input);
    try {
      $service = new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig($input));
      JsonResponse::success($service->buildingProfile((int) ($input['ticket_pk'] ?? 0), (int) ($input['id_copropiedad'] ?? 0), (int) ($input['codigo'] ?? 0)));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
  }

  /** IA de Ingresar inmueble: título y descripción (hasta 5 por tarea) y llenado a partir de lo dictado. */
  public function propertyAiWrite(array $input): never { $this->propertyAiRequest($input, 'write'); }
  public function propertyAiFill(array $input): never { $this->propertyAiRequest($input, 'fill'); }

  private function propertyAiRequest(array $input, string $mode): never
  {
    $this->verify($input);
    @set_time_limit(120);
    try {
      $assistant = new \SCM\Commercial\CommercialPropertyAssistant($this->db, new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig($input)), \SCM\Commercial\MiniMaxChat::fromConfig($this->config));
      $taskId = (int) ($input['ticket_pk'] ?? 0);
      JsonResponse::success($mode === 'write' ? $assistant->write($taskId, $input) : $assistant->fill($taskId, (string) ($input['texto'] ?? ''), $input));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\RuntimeException $exception) { error_log('[inmueble:ia] ' . $exception->getMessage()); JsonResponse::error($exception->getMessage(), 503); }
  }

  /** Referencia catastral repetida: los otros inmuebles que ya la tienen (aviso, no bloquea). */
  public function propertyCadastralCheck(array $input): never
  {
    $this->verify($input);
    try {
      $service = new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig($input));
      JsonResponse::success(['items'=>$service->cadastralMatches((int) ($input['ticket_pk'] ?? 0), (string) ($input['referencia'] ?? ''), (int) ($input['codigo'] ?? 0))]);
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
  }

  /** Barrio nuevo desde Ingresar inmueble (sin duplicar el de la misma ciudad). */
  public function propertyNeighborhoodSave(array $input): never
  {
    $this->verify($input);
    try {
      $service = new \SCM\Commercial\CommercialPropertyNeighborhoodService($this->db, new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig($input)));
      JsonResponse::success($service->register((int) ($input['ticket_pk'] ?? 0), $input));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[inmueble:barrio] ' . $exception->getMessage()); JsonResponse::error('No se pudo registrar el barrio. Intenta de nuevo.', 500); }
  }

  private function propertyOwnerRequest(array $input, bool $save): never
  {
    $this->verify($input);
    try {
      $owners = new \SCM\Commercial\CommercialPropertyOwnerService($this->db, new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig($input)));
      $taskId = (int) ($input['ticket_pk'] ?? 0);
      JsonResponse::success($save ? $owners->register($taskId, $input) : ['items'=>$owners->search($taskId, (string) ($input['q'] ?? ''))]);
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[inmueble:propietario] ' . $exception->getMessage()); JsonResponse::error('No se pudo guardar el propietario. Intenta de nuevo.', 500); }
  }

  public function propertyMediaForm(array $input): never { $this->propertyMediaRequest($input, 'form'); }
  public function propertyMediaDraft(array $input): never { $this->propertyMediaRequest($input, 'draft'); }
  public function propertyMediaUpload(array $input): never { $this->propertyMediaRequest($input, 'upload'); }
  public function propertyMediaSave(array $input): never { $this->propertyMediaRequest($input, 'save'); }
  public function imageCleanupStatus(array $input): never { $this->imageCleanupRequest($input, false); }
  public function imageCleanup(array $input): never { $this->imageCleanupRequest($input, true); }
  public function propertyVideoConfig(array $input): never { $this->propertyVideoRequest($input, 'config'); }
  public function propertyVideoPhoto(array $input): never { $this->propertyVideoRequest($input, 'photo'); }

  /**
   * Estudio de video del inmueble: el navegador arma el MP4. config entrega los datos guardados del inmueble, las
   * imágenes de cierre y el contacto de quien lo crea; photo entrega una foto de la galería del inmueble (mismo origen,
   * para poder grabarla desde el lienzo), solo si pertenece a esa tarea o inmueble.
   */
  private function propertyVideoRequest(array $input, string $operation): never
  {
    $this->verify($input);
    $this->authorize('inmueble_multimedia', 'No tienes permiso para la multimedia del inmueble.');
    try {
      $task = (int) ($input['ticket_pk'] ?? 0); $code = (int) ($input['id_inmueble'] ?? 0);
      $entry = new \SCM\Commercial\CommercialPropertyEntryService($this->db,$this->policy,$this->entryConfig($input));
      $entry->task($task, 'inmueble_multimedia');
      $media = new \SCM\Commercial\CommercialPropertyMediaService($this->db,$this->policy,$this->entryConfig($input));
      if ($operation === 'photo') {
        $id = (int) ($input['attachment'] ?? 0);
        $path = $media->videoPhotoPaths($task,$code,[$id])[$id];
        $info = @getimagesize($path);
        if (!$info || !in_array($info['mime'], ['image/jpeg','image/png','image/webp'], true)) throw new \InvalidArgumentException('La foto seleccionada no es una imagen válida.');
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: ' . $info['mime']); header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=600'); header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
      }
      $video = new \SCM\Commercial\CommercialPropertyVideoService($this->db,$this->settings);
      $property = null;
      try { $property = $media->videoProperty($task,$code); }
      catch (\SCM\Commercial\CommercialSignAccessDenied | \InvalidArgumentException $exception) { $property = null; }
      JsonResponse::success(['property'=>$property,'closing'=>$video->closings(),'cover'=>$video->cover(),'music'=>\SCM\Commercial\CommercialPropertyVideoService::music(SCM_PUBLIC_PATH, SCM_BASE_URL),'contact'=>$video->contact(\SCM\Core\Auth::employeeId()),'catalogs'=>$video->catalogs($entry->options()),'youtube'=>$this->propertyVideoYoutubeInfo($property,$video)]);
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(),403); }
    catch (\PDOException $exception) { throw $exception; }
    catch (\InvalidArgumentException | \RuntimeException $exception) { JsonResponse::error($exception->getMessage(),422); }
  }

  public function propertyVideoYoutubeStart(array $input): never { $this->propertyVideoYoutubeRequest($input, 'start'); }
  public function propertyVideoYoutubeChunk(array $input): never { $this->propertyVideoYoutubeRequest($input, 'chunk'); }
  public function propertyVideoYoutubeFinish(array $input): never { $this->propertyVideoYoutubeRequest($input, 'finish'); }
  public function propertyVideoYoutubeThumbnail(array $input): never { $this->propertyVideoYoutubeRequest($input, 'thumbnail'); }

  private function youtubeApi(): \SCM\Commercial\Promotion\Social\Sync\YouTubeApiService
  {
    \SCM\Commercial\Promotion\Social\Sync\SocialDb::boot($this->db, $this->config);
    return new \SCM\Commercial\Promotion\Social\Sync\YouTubeApiService();
  }

  /**
   * Publicar en YouTube desde el estudio: solo con el permiso videos_publicar_youtube y un inmueble ya guardado. Sin
   * permiso no se envía nada al navegador; con permiso, el estado de la conexión y el título y la descripción sugeridos.
   * @param array<string,mixed>|null $property
   * @return array<string,mixed>|null
   */
  /** Aviso cuando el inmueble ya tiene enlace de video: no se publica otro para no duplicarlo en el canal. */
  private const YOUTUBE_EXISTING_MESSAGE = 'Este inmueble ya tiene su video en YouTube (enlace en «Video del inmueble»): no se publica otro para no duplicarlo en el canal. Si hay que cambiarlo, quita primero ese enlace, guarda y vuelve a abrir.';

  private function propertyVideoYoutubeInfo(?array $property, \SCM\Commercial\CommercialPropertyVideoService $video): ?array
  {
    if (!$this->policy->canAct('videos_publicar_youtube')) return null;
    try { $status = $this->youtubeApi()->uploadStatus(); }
    catch (\Throwable $exception) { $status = ['connected' => false, 'can_upload' => false, 'channel' => '', 'message' => 'No se pudo revisar la conexión con YouTube.']; }
    // Miniaturas que quedaron pendientes de otras publicaciones (se cerró la página antes de que YouTube terminara).
    if ($status['can_upload']) {
      try { (new \SCM\Commercial\Promotion\Social\Sync\YouTubeUploadService($this->youtubeApi(), SCM_STORAGE_PATH . '/cache/youtube-uploads'))->pendingThumbnails(3); }
      catch (\Throwable) {}
    }
    if (!$property) return ['ready' => false, 'message' => 'Guarda primero el inmueble para publicar su video en YouTube.', 'channel' => $status['channel']];
    $url = \SCM\Commercial\CommercialPropertyOperationService::PROPERTY_URL . (int) $property['codigo'];
    $phone = $video->contact(\SCM\Core\Auth::employeeId())['phone'];
    // Con video ya guardado no se publica otro: se duplicaría el del inmueble en el canal.
    $existing = trim((string) ($property['video'] ?? ''));
    if ($existing !== '') $status = ['can_upload' => false, 'message' => self::YOUTUBE_EXISTING_MESSAGE] + $status;
    return ['ready' => $status['can_upload'], 'message' => $status['message'], 'channel' => $status['channel'], 'existing' => (string) ($property['video'] ?? ''),
      'title' => \SCM\Commercial\Promotion\Social\Sync\YouTubeUploadService::title($property),
      'description' => \SCM\Commercial\Promotion\Social\Sync\YouTubeUploadService::description($property, $url, $phone)];
  }

  /**
   * Sube el video del estudio al canal: start abre la subida (con el título y la descripción revisados), chunk pasa cada
   * parte de 4 MB y finish pone la miniatura, las listas y guarda el enlace en el inmueble.
   */
  private function propertyVideoYoutubeRequest(array $input, string $operation): never
  {
    $this->verify($input);
    $this->authorize('inmueble_multimedia', 'No tienes permiso para la multimedia del inmueble.');
    $this->authorize('videos_publicar_youtube', 'No tienes permiso para publicar videos en YouTube.');
    @set_time_limit(280);
    try {
      $task = (int) ($input['ticket_pk'] ?? 0); $code = (int) ($input['id_inmueble'] ?? 0);
      $employee = \SCM\Core\Auth::employeeId();
      if ($employee === '') throw new \SCM\Commercial\CommercialSignAccessDenied('No se pudo identificar al funcionario.');
      $entry = new \SCM\Commercial\CommercialPropertyEntryService($this->db,$this->policy,$this->entryConfig($input));
      $entry->task($task, 'inmueble_multimedia');
      $media = new \SCM\Commercial\CommercialPropertyMediaService($this->db,$this->policy,$this->entryConfig($input));
      $api = $this->youtubeApi();
      $uploads = new \SCM\Commercial\Promotion\Social\Sync\YouTubeUploadService($api, SCM_STORAGE_PATH . '/cache/youtube-uploads');
      if ($operation === 'start') {
        $status = $api->uploadStatus();
        if (!$status['can_upload']) throw new \InvalidArgumentException($status['message']);
        $property = $media->videoProperty($task, $code);
        if (!$property) throw new \InvalidArgumentException('Guarda primero el inmueble para publicar su video en YouTube.');
        if (trim((string) ($property['video'] ?? '')) !== '') throw new \InvalidArgumentException(self::YOUTUBE_EXISTING_MESSAGE);
        $url = \SCM\Commercial\CommercialPropertyOperationService::PROPERTY_URL . (int) $property['codigo'];
        JsonResponse::success($uploads->start((string) ($input['title'] ?? ''), (string) ($input['description'] ?? ''), (int) ($input['size'] ?? 0), (string) ($input['mime'] ?? ''), $employee, (int) $property['codigo'], $url, (string) ($input['origen'] ?? '') === 'subido' ? 'subido' : 'estudio'));
      }
      $token = (string) ($input['token'] ?? '');
      if ($operation === 'chunk') {
        $file = $_FILES['chunk'] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) throw new \InvalidArgumentException('No llegó la parte del video. Intenta de nuevo.');
        $bytes = (string) file_get_contents((string) $file['tmp_name']);
        JsonResponse::success($uploads->chunk($token, $employee, (int) ($input['offset'] ?? -1), $bytes));
      }
      // Portada para la miniatura (JPEG de hasta 2 MB): llega con finish y el servidor la guarda para ponerla cuando
      // YouTube termine de procesar el video, aunque se cierre la página.
      $jpeg = null;
      $image = $_FILES['thumbnail'] ?? null;
      if (is_array($image) && (int) ($image['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $image['tmp_name']) && (int) $image['size'] <= 2 * 1024 * 1024) {
        $info = @getimagesize((string) $image['tmp_name']);
        if ($info && $info['mime'] === 'image/jpeg') $jpeg = (string) file_get_contents((string) $image['tmp_name']);
      }
      if ($operation === 'thumbnail') JsonResponse::success($uploads->thumbnail($token, $employee, $jpeg));
      $property = $media->videoProperty($task, $uploads->code($token, $employee));
      if (!$property) throw new \InvalidArgumentException('No se encontró el inmueble del video.');
      // El enlace se guarda primero: si algo de lo que sigue falla, el inmueble ya lo tiene.
      $media->saveVideoUrl($task, (int) $property['codigo'], $uploads->url($token, $employee));
      $session = $uploads->finish($token, $employee, \SCM\Commercial\Promotion\Social\Sync\YouTubeUploadService::deal((string) $property['negocio']), $jpeg);
      // Reportes › Videos en YouTube: un registro por video (un reintento de finish no lo repite).
      try {
        (new \SCM\Commercial\Promotion\Social\Sync\YouTubePublicationLog($this->db))->record($session['video_id'], $session['url'], (int) $property['codigo'], $session['title'], $employee, $session['origin']);
      } catch (\Throwable $exception) {
        // El video y su enlace ya quedaron: si el registro falla, solo falta en el informe.
        error_log('[youtube-publicaciones] ' . $exception->getMessage());
      }
      JsonResponse::success($session + ['saved' => true]);
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(),403); }
    catch (\PDOException $exception) { throw $exception; }
    catch (\InvalidArgumentException | \RuntimeException | \JsonException $exception) { JsonResponse::error($exception->getMessage(),422); }
  }

  private function imageCleanupRequest(array $input, bool $process): never
  {
    $this->verify($input);
    $this->authorize('inmueble_multimedia', 'No tienes permiso para la multimedia del inmueble.');
    try {
      (new \SCM\Commercial\CommercialPropertyEntryService($this->db,$this->policy,$this->entryConfig($input)))->task((int) ($input['ticket_pk'] ?? 0), 'inmueble_multimedia');
      $service = new \SCM\Commercial\CommercialImageCleanupService($this->config);
      if (!$process) JsonResponse::success(['available'=>$service->available()]);
      foreach (['image_file','mask_file'] as $field) if ((int) ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($_FILES[$field]['tmp_name'] ?? ''))) throw new \InvalidArgumentException('Selecciona la fotografía y pinta la zona que deseas eliminar.');
      JsonResponse::success($service->cleanup($_FILES['image_file']['tmp_name'],$_FILES['mask_file']['tmp_name']));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(),403); }
    catch (\PDOException $exception) { throw $exception; }
    catch (\InvalidArgumentException | \RuntimeException $exception) { JsonResponse::error($exception->getMessage(),422); }
  }

  private function propertyMediaRequest(array $input, string $operation): never
  {
    $this->verify($input);
    $this->authorize('inmueble_multimedia', 'No tienes permiso para la multimedia del inmueble.');
    try {
      $service = new \SCM\Commercial\CommercialPropertyMediaService($this->db, $this->policy, $this->entryConfig($input));
      $task = (int) ($input['ticket_pk'] ?? 0); $code = (int) ($input['id_inmueble'] ?? 0);
      $this->authorizeTaskTool(\SCM\Commercial\CommercialTaskTools::MEDIA, $task);
      $result = match ($operation) {
        'form' => ['html'=>\SCM\Views\CommercialPropertyMediaView::render($service, $task, $code)],
        'draft' => $service->draftContext($task, $code),
        'upload' => $service->upload($task, $code, (array) ($_FILES['file'] ?? [])),
        default => $service->save($task, $code, $input),
      };
      JsonResponse::success($result);
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    } catch (\PDOException $exception) {
      throw $exception;
    } catch (\InvalidArgumentException | \RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    }
  }

  private function verify(array $input): void
  {
    if (!$this->csrf->verify('commercial_nonce', (string) ($input['nonce'] ?? ''), false)) {
      JsonResponse::error('Verificación de seguridad fallida.', 403);
    }
  }

  private function authorize(string $action, string $message): void
  {
    if (!$this->policy->canAct($action)) {
      JsonResponse::error($message, 403);
    }
  }

  /** @param array<string,mixed> $filters @return array<string,mixed> */
  private function scopeTicketFilters(array $filters): array
  {
    if ($this->policy->seesTeam((string) ($filters['tab'] ?? ''), $filters)) {
      return $filters;
    }

    $filters['id_empleado'] = $this->tickets->currentEmployeeTicketFilter($this->commercialCargos);
    return $filters;
  }

  /** Aviso nuevo, Ingresar inmueble y Multimedia solo se abren desde tareas de su tema (CommercialTaskTools). */
  private function authorizeTaskTool(string $tool, int $taskId): void
  {
    if ($taskId <= 0) {
      return;
    }
    $task = $this->db->getRow('SELECT `tema_ayuda` FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$taskId]);
    if (is_array($task) && !\SCM\Commercial\CommercialTaskTools::allowsTask($tool, $task)) {
      throw new \SCM\Commercial\CommercialSignAccessDenied(\SCM\Commercial\CommercialTaskTools::deniedMessage($tool, $task));
    }
  }

  private function authorizeTicketScope(int $ticketPk): void
  {
    if ($this->policy->canSeeAllTasks()) {
      return;
    }

    $employeeFilter = $this->tickets->currentEmployeeTicketFilter($this->commercialCargos);
    if (!$this->tickets->ticketMatchesEmployeeFilter($ticketPk, $employeeFilter)) {
      JsonResponse::error('Esta tarea no está asignada a tu usuario.', 403);
    }
  }

  /**
   * Avisa al cliente con la tarea ya guardada; un fallo del aviso no deshace la acción.
   * @param callable(\SCM\Commercial\Calls\CommercialCallsNotifier,array<string,mixed>):void $send
   */
  private function clientNotice(int $ticketPk, callable $send): string
  {
    try {
      $task = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$ticketPk]);
      if ($task === null) {
        return '';
      }
      $send(new \SCM\Commercial\Calls\CommercialCallsNotifier($this->db, $this->settings), $task);
      return ' Se avisó al cliente.';
    } catch (\Throwable $exception) {
      error_log('[tareas:aviso-cliente] ' . $exception->getMessage());
      return ' No se pudo avisar al cliente.';
    }
  }

  /**
   * Aviso a funcionarios de postergar, cerrar o reabrir (CommercialCallsNotifier::taskMoved): el responsable si lo hizo otra
   * persona y los marcados en el evento de Notificaciones internas. Un fallo no detiene la acción.
   */
  private function staffNotice(int $ticketPk, string $event, string $movement, string $message): void
  {
    try {
      $task = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$ticketPk]);
      if ($task !== null) {
        (new \SCM\Commercial\Calls\CommercialCallsNotifier($this->db, $this->settings))->taskMoved($ticketPk, $task, $event, $movement, wp_strip_all_tags($message, true), \SCM\Core\Auth::user(), \SCM\Core\Auth::employeeId());
      }
    } catch (\Throwable $exception) {
      error_log('[tareas:aviso-funcionarios] ' . $exception->getMessage());
    }
  }

  /** Fecha para retomar una tarea postergada (8:00 a. m. de Colombia): cualquiera desde mañana, sin tope. */
  public static function resumeDate(string $value): ?\DateTimeImmutable
  {
    $zone = new \DateTimeZone(\SCM\Support\ColombiaBusinessCalendar::TIMEZONE);
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value), $zone);
    if ($date === false || $date->format('Y-m-d') !== trim($value)) {
      return null;
    }
    $today = new \DateTimeImmutable('today', $zone);
    if ($date <= $today) {
      return null;
    }
    return $date->setTime(8, 0);
  }

  /** "lunes 30 de noviembre de 2026", para el cliente. */
  public static function longDate(\DateTimeInterface $date): string
  {
    $days = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    $months = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    return $days[(int) $date->format('w')] . ' ' . $date->format('j') . ' de ' . $months[(int) $date->format('n') - 1] . ' de ' . $date->format('Y');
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

  /** @param array<string,mixed> $input @return array<string,mixed> */
  private function propertyControlFilters(array $input): array
  {
    $clean = static fn(string $key): string => trim((string) ($input[$key] ?? ''));
    return [
      'codigo' => $clean('codigo'),
      'gestion' => $clean('gestion'),
      'tipo' => $clean('tipo'),
      'barrio' => $clean('barrio'),
      'ruta' => $clean('ruta'),
      'id_empleado' => $clean('id_empleado'),
      'estado_actualizacion' => $clean('estado_actualizacion'),
      'estado_aviso' => $clean('estado_aviso'),
    ];
  }

  /** @param array<int,string|int> $defaults @return array<int,string> */
  private function configuredCargoIds(string $key, array $defaults): array
  {
    $raw = $this->settings->get($key, null);
    $source = is_array($raw) && $raw !== [] ? $raw : $defaults;
    return $this->sanitizeCargoIds($source);
  }

  /** @param array<int|string,mixed> $ids @return array<int,string> */
  private function sanitizeCargoIds(array $ids): array
  {
    return array_values(array_unique(array_filter(array_map(
      static fn($id): string => trim((string) $id),
      $ids
    ), static fn(string $id): bool => $id !== '')));
  }

  /** @return array<int,string> */
  private function uploadedImages(string $fieldName): array
  {
    return StoredFileService::fromRuntime()->storeImages($fieldName, 10);
  }

  /** @return array<int,array{nombre_archivo:string,archivo:string}> */
  private function uploadedDocuments(): array
  {
    $titles = $_POST['documento_nombre'] ?? [];
    if (!is_array($titles)) {
      $titles = [];
    }

    return StoredFileService::fromRuntime()->storeDocuments('documento', array_values(array_map('strval', $titles)), 10);
  }

  /** @param array<string,string> $result */
  private function ensureWorkflowSucceeded(array $result): void
  {
    if (($result['ok'] ?? '0') !== '1') {
      JsonResponse::error((string) ($result['message'] ?? 'No se pudo completar la acción.'), 422);
    }
  }

  /** @param array<string,string> $result */
  private function workflowResponse(array $result, string $fallback): never
  {
    $this->ensureWorkflowSucceeded($result);
    JsonResponse::success(['message' => (string) ($result['message'] ?? $fallback), 'refresh' => true]);
  }

  /** @param array<string,mixed> $input */
  public function propertyDetail(array $input): never
  {
    $this->verify($input);
    $identifier = trim((string) ($input['codigo'] ?? $input['property_id'] ?? ''));
    if ($identifier === '') {
      JsonResponse::error('Identificador de inmueble inválido.', 400);
    }
    // La tabla de control de la calculadora de mercado también abre la ficha del inmueble.
    $general = $this->policy->canView('inmuebles') || ($this->policy->canSubview('herramientas', 'calculadora_mercado') && $this->policy->canAct('mercado_vista_completa'));
    // Destacados y portales solo para quien tiene la vista Inmuebles: sus acciones la piden en el servidor.
    $highlights = $this->policy->canView('inmuebles');
    $repo = new CommercialPropertiesRepository($this->db);
    $property = $repo->propertyDetail($identifier, $highlights);
    // Actualizaciones y Avisos en fachada abren la misma ficha: quien ve todo el equipo en esa pestaña, cualquier
    // inmueble; los demás, solo los suyos (canOpenPropertyFromContext).
    $origin = (string) ($input['origen'] ?? '');
    $fromControl = in_array($origin, ['actualizaciones', 'avisos'], true) && $this->policy->canSeeAll($origin);
    $full = $general || $fromControl || (is_array($property) && ($this->canOpenPropertyFromStudy($property, (int) ($input['study_id'] ?? 0), (int) ($input['ticket_pk'] ?? 0)) || $this->canOpenPropertyFromContext($property, (int) ($input['ticket_pk'] ?? 0))));
    // También desde el buscador de la cotización ("Ver ficha"), con todos sus datos.
    $fromQuote = !$full && is_array($property) && $this->canOpenPropertyFromQuote($property, $input);
    if (!$full && !$fromQuote) {
      JsonResponse::error('No tienes permiso para consultar inmuebles.', 403);
    }
    if (!is_array($property) || $property === []) {
      JsonResponse::error('Inmueble no encontrado.', 404);
    }
    $html = CommercialDashboardView::renderPropertyDetailModalContent($property, $highlights);
    if (!$highlights) {
      unset($property['active_portals'], $property['user_quotas'], $property['pending_requests'], $property['highlight_history']);
    }
    // `pedido` vuelve para que la ventana compruebe que esta respuesta es la del inmueble que abrió.
    JsonResponse::success([
      'pedido' => $identifier,
      'property' => $property,
      'html' => $html,
    ]);
  }

  /**
   * Desde Estudios / Mis estudios o la ventana de estudios de la tarea: la ficha del inmueble del estudio, si la persona
   * puede abrir ese estudio (el suyo, el de una tarea que ve o cualquiera si ve todo el equipo en Estudios).
   * @param array<string,mixed> $property
   */
  private function canOpenPropertyFromStudy(array $property, int $studyId, int $ticketPk): bool
  {
    if ($studyId <= 0) {
      return false;
    }
    if ($ticketPk > 0) {
      if (!$this->policy->canAct('ver_ticket')) {
        return false;
      }
      $this->authorizeTicketScope($ticketPk);
    }
    $service = new \SCM\Commercial\Studies\CommercialStudiesService(new \SCM\Commercial\Studies\CommercialStudiesRepository($this->db), $this->settings, $this->policy);
    try {
      $study = $service->studyFor($studyId, $ticketPk);
    } catch (\InvalidArgumentException | \RuntimeException) {
      return false;
    }
    $code = trim((string) ($study['id_inmueble'] ?? ''));
    return $code !== '' && $code === trim((string) ($property['codigo'] ?? ''));
  }

  /**
   * Desde el buscador de la cotización de una tarea ("Ver ficha"): quien puede crear cotizaciones ve la ficha de los
   * inmuebles que se pueden cotizar, los mismos que le muestra el buscador.
   * @param array<string,mixed> $property
   * @param array<string,mixed> $input
   */
  private function canOpenPropertyFromQuote(array $property, array $input): bool
  {
    if (($input['origen'] ?? '') !== 'cotizacion' || !$this->policy->canAct(\SCM\Commercial\Quotes\CommercialQuotesService::ACTION) || !$this->policy->canAct('ver_ticket')) {
      return false;
    }
    $ticketPk = (int) ($input['ticket_pk'] ?? 0);
    if ($ticketPk > 0) {
      $this->authorizeTicketScope($ticketPk);
    }
    return \SCM\Commercial\Quotes\CommercialQuotesRepository::isQuotable($property);
  }

  /**
   * Sin la vista Inmuebles, la ficha se abre desde una tarea que la persona ve y que es de ese inmueble,
   * o si el inmueble está a su cargo (avisos y actualizaciones del calendario), por su id_empleado exacto.
   * @param array<string,mixed> $property
   */
  private function canOpenPropertyFromContext(array $property, int $ticketPk): bool
  {
    $code = trim((string) ($property['codigo'] ?? ''));
    $me = trim((string) \SCM\Core\Auth::employeeId());
    if ($me !== '' && trim((string) ($property['id_funcionario'] ?? '')) === $me) {
      return true;
    }
    if ($ticketPk <= 0 || !$this->policy->canAct('ver_ticket')) {
      return false;
    }
    $this->authorizeTicketScope($ticketPk);
    try {
      $ticket = $this->tickets->detail($ticketPk)['ticket'];
    } catch (\InvalidArgumentException | \RuntimeException) {
      return false;
    }
    $data = is_array($ticket['_scm_inmueble_data'] ?? null) ? $ticket['_scm_inmueble_data'] : [];
    if ($data !== [] && trim((string) ($data['_ID'] ?? '')) !== '' && trim((string) ($data['_ID'] ?? '')) === trim((string) ($property['_ID'] ?? ''))) {
      return true;
    }
    return $code !== '' && in_array($code, array_map(static fn($value): string => trim((string) $value), [$ticket['id_inmueble'] ?? '', $ticket['inmueble'] ?? '', $data['codigo'] ?? '']), true);
  }

  /** Destacar y liberar (botones de la tarjeta del inmueble): piden la vista Inmuebles y el permiso destacados_gestionar. */
  private function authorizeHighlights(): void
  {
    if (!$this->policy->canView('inmuebles') || !$this->policy->canAct('destacados_gestionar')) {
      JsonResponse::error('No tienes permiso para gestionar destacados.', 403);
    }
  }

  /** @return array{0:string,1:string} id_empleado y nombre de quien hace la acción */
  private function highlightActor(): array
  {
    return [trim(Auth::employeeId()), trim(Auth::user()) ?: 'Funcionario'];
  }

  /**
   * Popup Destacar: portales del inmueble y cupos de la persona (cuántos tiene, cuántos asignados y cuántos sin asignar).
   * @param array<string,mixed> $input
   */
  public function highlightOptions(array $input): never
  {
    $this->verify($input);
    $this->authorizeHighlights();
    try {
      // can_activate: quien activa los destacados ve también «Destacar ya» (sin pasar por Por activar).
      JsonResponse::ok((new CommercialHighlights($this->db, $this->settings))->options(trim((string) ($input['codigo'] ?? '')), trim(Auth::employeeId())) + ['can_activate' => $this->canAdministerHighlights()]);
    } catch (\InvalidArgumentException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
  }

  /** @param array<string,mixed> $input */
  public function requestHighlight(array $input): never
  {
    $this->verify($input);
    $this->authorizeHighlights();
    [$employeeId, $employeeName] = $this->highlightActor();
    $yes = static fn($value): bool => in_array(strtolower(trim((string) $value)), ['si', 'sí', '1', 'true'], true);
    try {
      $result = (new CommercialHighlights($this->db, $this->settings))->request(
        trim((string) ($input['codigo'] ?? '')),
        trim((string) ($input['portal'] ?? '')),
        trim((string) ($input['razon'] ?? '')),
        $yes($input['oportunidad'] ?? ''),
        $yes($input['negociable'] ?? ''),
        $employeeId,
        $employeeName
      );
    } catch (\InvalidArgumentException | \RuntimeException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
    JsonResponse::ok($result);
  }

  /**
   * Destacar ya: quien activa los destacados (destacados_administrar) ya lo destacó en el portal y lo deja marcado en un
   * paso, con su cupo y sin solicitud por activar.
   * @param array<string,mixed> $input
   */
  public function highlightNow(array $input): never
  {
    $this->verify($input);
    $this->authorizeHighlights();
    $this->authorizeHighlightAdmin();
    [$employeeId, $employeeName] = $this->highlightActor();
    $yes = static fn($value): bool => in_array(strtolower(trim((string) $value)), ['si', 'sí', '1', 'true'], true);
    try {
      $message = (new CommercialHighlights($this->db, $this->settings))->highlightNow(
        trim((string) ($input['codigo'] ?? '')),
        trim((string) ($input['portal'] ?? '')),
        trim((string) ($input['razon'] ?? '')),
        $yes($input['oportunidad'] ?? ''),
        $yes($input['negociable'] ?? ''),
        $employeeId,
        $employeeName
      );
    } catch (\InvalidArgumentException | \RuntimeException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
    JsonResponse::ok(['message' => $message]);
  }

  /** @param array<string,mixed> $input */
  public function cancelHighlightRequest(array $input): never
  {
    $this->verify($input);
    $this->authorizeHighlights();
    [$employeeId, $employeeName] = $this->highlightActor();
    try {
      $message = (new CommercialHighlights($this->db, $this->settings))->cancel((int) ($input['request_id'] ?? 0), $employeeId, $employeeName);
    } catch (\InvalidArgumentException | \RuntimeException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
    JsonResponse::ok(['message' => $message]);
  }

  /** @param array<string,mixed> $input */
  public function releaseHighlight(array $input): never
  {
    $this->verify($input);
    // Libera quien gestiona destacados desde la tarjeta o quien los administra en Inmuebles › Destacados en portales.
    if (!$this->canAdministerHighlights()) {
      $this->authorizeHighlights();
    }
    [$employeeId, $employeeName] = $this->highlightActor();
    try {
      $message = (new CommercialHighlights($this->db, $this->settings))->release(trim((string) ($input['codigo'] ?? '')), trim((string) ($input['portal'] ?? '')), $employeeId, $employeeName, ($input['quitado'] ?? '') === 'Si' && $this->canAdministerHighlights());
    } catch (\InvalidArgumentException | \RuntimeException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
    JsonResponse::ok(['message' => $message]);
  }

  /**
   * Por retirar: ya se quitó del portal (accion = quitado) o se deja destacado (accion = dejar).
   * @param array<string,mixed> $input request_id, accion
   */
  public function confirmHighlightRemoved(array $input): never
  {
    $this->verify($input);
    $this->authorizeHighlightAdmin();
    [$employeeId, $employeeName] = $this->highlightActor();
    try {
      $message = (new CommercialHighlights($this->db, $this->settings))->confirmRemoved((int) ($input['request_id'] ?? 0), ($input['accion'] ?? '') === 'dejar', $employeeId, $employeeName);
    } catch (\InvalidArgumentException | \RuntimeException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
    JsonResponse::ok(['message' => $message]);
  }

  /** Inmuebles › Destacados en portales con el permiso de administrar (activar, cupos, liberar y Premium). */
  private function canAdministerHighlights(): bool
  {
    return $this->policy->canView('promocion') && $this->policy->canSubview('promocion', 'destacados_portales') && $this->policy->canAct('destacados_administrar');
  }

  private function authorizeHighlightAdmin(): void
  {
    if (!$this->canAdministerHighlights()) {
      JsonResponse::error('No tienes permiso para administrar los destacados.', 403);
    }
  }

  /**
   * Marca como destacada una solicitud que el encargado ya activó en el portal.
   * @param array<string,mixed> $input
   */
  public function completeHighlight(array $input): never
  {
    $this->verify($input);
    $this->authorizeHighlightAdmin();
    [$employeeId, $employeeName] = $this->highlightActor();
    try {
      $message = (new CommercialHighlights($this->db, $this->settings))->complete((int) ($input['request_id'] ?? 0), $employeeId, $employeeName);
    } catch (\InvalidArgumentException | \RuntimeException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
    JsonResponse::ok(['message' => $message]);
  }

  /**
   * Inmuebles destacados › Comparar con Proppit: qué está activo en el portal y no aquí, y al revés. No cambia nada.
   * @param array<string,mixed> $input portal, codigos (texto)
   */
  public function compareHighlightPortal(array $input): never
  {
    $this->verify($input);
    $this->authorizeHighlightAdmin();
    try {
      $result = (new CommercialHighlights($this->db, $this->settings))->compareWithPortal(trim((string) ($input['portal'] ?? '')), self::highlightCodes($input));
    } catch (\InvalidArgumentException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
    JsonResponse::ok($result);
  }

  /**
   * Registra los que ya están activos en el portal y aquí no. No avisa a propietarios ni al equipo.
   * @param array<string,mixed> $input portal, codigos (texto)
   */
  public function registerHighlightPortal(array $input): never
  {
    $this->verify($input);
    $this->authorizeHighlightAdmin();
    [, $employeeName] = $this->highlightActor();
    try {
      $result = (new CommercialHighlights($this->db, $this->settings))->registerActive(trim((string) ($input['portal'] ?? '')), self::highlightCodes($input), $employeeName);
    } catch (\InvalidArgumentException | \RuntimeException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
    JsonResponse::ok($result);
  }

  /**
   * Códigos pegados: una lista suelta o el texto copiado de Proppit («85514 · Alquiler · Carrera 9…»), de donde solo salen
   * los códigos y no los precios ni las direcciones.
   * @param array<string,mixed> $input
   * @return list<string>
   */
  private static function highlightCodes(array $input): array
  {
    if (preg_match_all('/(?<![\d.])(\d{1,9})\s*·\s*(?:Alquiler|Venta)/u', (string) ($input['codigos'] ?? ''), $found) > 0) {
      return $found[1];
    }
    return preg_split('/[^0-9]+/', (string) ($input['codigos'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
  }

  /** Agente de destacados que corre el botón de Inmuebles › Destacados en portales (el cron usa bin/highlight-agent.php). */
  private function highlightAgent(): \SCM\Commercial\CommercialHighlightsAgent
  {
    $chat = \SCM\Commercial\MiniMaxChat::fromConfig($this->config);
    $policy = $this->policy;
    return new \SCM\Commercial\CommercialHighlightsAgent(
      $this->db,
      new CommercialHighlights($this->db, $this->settings),
      $chat->isConfigured() ? $chat->complete(...) : null,
      static fn(string $cargo): bool => $policy->cargoCanAct($cargo, 'destacados_administrar'),
      $this->settings
    );
  }

  /**
   * Botón «Llenar cupos libres»: cancela las solicitudes de inmuebles que ya no están públicos, vence los destacados que ya
   * terminaron en el portal y devuelve a quiénes hay
   * que llenarles cupos. Cada persona va después en su propia petición (highlightAgentPerson).
   * @param array<string,mixed> $input
   */
  public function highlightAgentStart(array $input): never
  {
    $this->verify($input);
    $this->authorizeHighlightAdmin();
    try {
      $result = $this->highlightAgent()->start();
    } catch (\Throwable $error) {
      error_log('[commercial-destacados-agente] inicio: ' . $error->getMessage());
      JsonResponse::error('No se pudo revisar los cupos libres. Intenta de nuevo en unos minutos.', 500);
    }
    JsonResponse::ok(['cancelled' => count($result['cancelled']), 'expired' => count($result['expired']), 'people' => array_map(static fn(array $person): array => ['id' => $person['id'], 'nombre' => $person['nombre'], 'cupos' => array_sum($person['slots'])], $result['people'])]);
  }

  /** @param array<string,mixed> $input id_empleado */
  public function highlightAgentPerson(array $input): never
  {
    $this->verify($input);
    $this->authorizeHighlightAdmin();
    try {
      $entry = $this->highlightAgent()->runPerson(trim((string) ($input['id_empleado'] ?? '')));
    } catch (\Throwable $error) {
      error_log('[commercial-destacados-agente] persona: ' . $error->getMessage());
      JsonResponse::error('No se pudieron pedir los destacados de esta persona.', 500);
    }
    if ($entry === null) {
      JsonResponse::error('La persona no tiene cupos de destacados.', 422);
    }
    $created = array_values(array_filter($entry['picks'], static fn(array $pick): bool => (int) ($pick['request_id'] ?? 0) > 0));
    JsonResponse::ok([
      'nombre' => $entry['nombre'],
      'creadas' => count($created),
      'fallidas' => count($entry['picks']) - count($created),
      'omitida' => $entry['skipped'],
      'ia' => $entry['ai'] === 'ok',
    ]);
  }

  /** @param array<string,mixed> $input id_empleado y cupos[portal] */
  public function saveHighlightQuotas(array $input): never
  {
    $this->verify($input);
    $this->authorizeHighlightAdmin();
    $values = is_array($input['cupos'] ?? null) ? $input['cupos'] : [];
    try {
      $message = (new \SCM\Commercial\CommercialHighlightsAdmin($this->db))->updateQuotas(trim((string) ($input['id_empleado'] ?? '')), $values);
    } catch (\InvalidArgumentException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
    JsonResponse::ok(['message' => $message]);
  }

  /** @param array<string,mixed> $input codigo y activo (Si/No) */
  public function toggleHighlightPremium(array $input): never
  {
    $this->verify($input);
    $this->authorizeHighlightAdmin();
    [$employeeId, $employeeName] = $this->highlightActor();
    try {
      $message = (new \SCM\Commercial\CommercialHighlightsAdmin($this->db))->togglePremium(trim((string) ($input['codigo'] ?? '')), ($input['activo'] ?? '') === 'Si', $employeeId, $employeeName);
    } catch (\InvalidArgumentException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
    JsonResponse::ok(['message' => $message]);
  }

  /** Reportes de un inmueble Premium: los ve quien abre la vista; registrar pide el permiso de administrar. @param array<string,mixed> $input */
  public function highlightPremiumReports(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canView('promocion') || !$this->policy->canSubview('promocion', 'destacados_portales')) {
      JsonResponse::error('No tienes acceso a Destacados en portales.', 403);
    }
    try {
      $data = (new \SCM\Commercial\CommercialHighlightsAdmin($this->db))->reports(trim((string) ($input['codigo'] ?? '')));
    } catch (\InvalidArgumentException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
    JsonResponse::ok($data + ['can_add' => $this->canAdministerHighlights()]);
  }

  /** @param array<string,mixed> $input codigo, tipo, observacion, fecha (AAAA-MM-DD) */
  public function addHighlightPremiumReport(array $input): never
  {
    $this->verify($input);
    $this->authorizeHighlightAdmin();
    [$employeeId, $employeeName] = $this->highlightActor();
    try {
      $message = (new \SCM\Commercial\CommercialHighlightsAdmin($this->db))->addReport(trim((string) ($input['codigo'] ?? '')), trim((string) ($input['tipo'] ?? '')), (string) ($input['observacion'] ?? ''), trim((string) ($input['fecha'] ?? '')), $employeeId, $employeeName);
    } catch (\InvalidArgumentException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
    JsonResponse::ok(['message' => $message]);
  }

  /**
   * Cambia el estado del inmueble (CCT y post type). Quien no ve todo el inventario solo cambia sus inmuebles.
   *
   * @param array<string,mixed> $input
   */
  public function propertyChangeStatus(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canView('inmuebles') || !$this->policy->canAct('inmueble_cambiar_estado')) {
      JsonResponse::error('No tienes permiso para cambiar el estado de los inmuebles.', 403);
    }
    $code = trim((string) ($input['codigo'] ?? ''));
    $state = trim((string) ($input['estado'] ?? ''));
    $observation = mb_substr(trim((string) ($input['observacion'] ?? '')), 0, 1000);

    $employeeId = trim(Auth::employeeId());
    $employeeName = trim(Auth::user()) !== '' ? trim(Auth::user()) : 'Funcionario';
    try {
      // Con el permiso, cualquier inmueble (no solo los propios); el consultor/a del inmueble no cambia.
      $res = (new CommercialPropertiesRepository($this->db))->changeStatus($code, $state, $observation, $employeeId, $employeeName);
    } catch (\Throwable $error) {
      error_log('[commercial-properties] No se pudo cambiar el estado del inmueble ' . $code . ': ' . $error->getMessage());
      JsonResponse::error('No se pudo cambiar el estado del inmueble.', 500);
    }
    if (!$res['ok']) {
      JsonResponse::error($res['message'], 422);
    }
    JsonResponse::ok($res);
  }

  /** Despublicar inmueble (listado de Inmuebles): opciones del formulario y despublicación. */
  public function propertyUnpublishForm(array $input): never
  {
    $this->verify($input);
    try {
      $service = new \SCM\Commercial\CommercialPropertyUnpublishService($this->db, $this->policy, $this->settings);
      $property = $service->property((string) ($input['codigo'] ?? ''));
      JsonResponse::success(['codigo'=>(string) $property['codigo'], 'estado'=>(string) ($property['estado'] ?? ''),
        'solicitudes_html'=>\SCM\Views\CommercialOwnerRequestsView::answerBlock($this->ownerRequestsFor((string) $property['codigo'], 'despublicar'), 'despublicar')] + $service->options());
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
  }

  /** Inmuebles › Solicitudes del propietario: cerrar una solicitud con la respuesta para el propietario. @param array<string,mixed> $input */
  public function ownerRequestClose(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canSubview('inmuebles', 'solicitudes_propietario')) JsonResponse::error('No tienes permiso para atender solicitudes de propietarios.', 403);
    try {
      JsonResponse::success((new \SCM\Commercial\CommercialOwnerRequests($this->db))->close((int) ($input['id'] ?? 0), (string) ($input['respuesta'] ?? ''), $this->policy->canSeeAll('inmuebles')));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[solicitudes-propietario] ' . $exception->getMessage()); JsonResponse::error('No se pudo cerrar la solicitud. Intenta de nuevo.', 500); }
  }

  /** Inmuebles › Ventas por revisar: si la venta fue nuestra o de otros, su soporte o su anulación. @param array<string,mixed> $input clave, decision y sus datos */
  public function saleReviewSave(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canSubview('inmuebles', 'ventas_revisar') || !$this->policy->canAct(\SCM\Commercial\Sales\SaleReviews::ACTION)) JsonResponse::error('No tienes permiso para revisar ventas.', 403);
    $employee = trim(\SCM\Core\Auth::employeeId());
    if ($employee === '') JsonResponse::error('No se pudo identificar al funcionario.', 403);
    try {
      $file = (string) (StoredFileService::fromRuntime()->storeFiles('archivo', self::SALE_PROOF, 1, 'Promesa o escritura')[0]['url'] ?? '');
      JsonResponse::success((new \SCM\Commercial\Sales\SaleReviews($this->db))->resolve(trim((string) ($input['clave'] ?? '')), $input, $employee, $this->policy->canSeeAll('inmuebles'), time(), $file));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[ventas:revisar] ' . $exception->getMessage()); JsonResponse::error('No se pudo guardar. Intenta de nuevo.', 500); }
  }

  /** Inmuebles › Lotes y datos por completar: la ventana de un inmueble. @param array<string,mixed> $input codigo */
  public function propertyDataForm(array $input): never
  {
    $this->propertyData($input, fn(\SCM\Commercial\PropertyData\PropertyTypeData $data, string $employee, bool $team): array => ['html' => \SCM\Views\CommercialPropertyDataView::form($data->detail(trim((string) ($input['codigo'] ?? '')), $employee, $team), $this->policy->canAct(\SCM\Commercial\PropertyData\PropertyTypeData::ACTION))]);
  }

  /** @param array<string,mixed> $input codigo, version, validar y los datos dt_* */
  public function propertyDataSave(array $input): never
  {
    $this->propertyData($input, fn(\SCM\Commercial\PropertyData\PropertyTypeData $data, string $employee, bool $team): array => $data->save(trim((string) ($input['codigo'] ?? '')), $input, $employee, $team, $this->policy->canAct(\SCM\Commercial\PropertyData\PropertyTypeData::ACTION), time()));
  }

  /** @param array<string,mixed> $input @param \Closure(\SCM\Commercial\PropertyData\PropertyTypeData,string,bool):array<string,mixed> $operation */
  private function propertyData(array $input, \Closure $operation): never
  {
    $this->verify($input);
    if (!$this->policy->canSubview('inmuebles', \SCM\Commercial\PropertyData\PropertyTypeData::SUBVIEW)) JsonResponse::error('No tienes permiso para completar estos datos.', 403);
    try {
      JsonResponse::success($operation(new \SCM\Commercial\PropertyData\PropertyTypeData($this->db), trim(\SCM\Core\Auth::employeeId()), $this->policy->canSeeAll('inmuebles')));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[datos-por-tipo] ' . $exception->getMessage()); JsonResponse::error('No se pudo guardar. Intenta de nuevo.', 500); }
  }

  /** Inmuebles › Calidad de la captación: la ventana de una captación. @param array<string,mixed> $input id, operacion */
  public function captationQualityForm(array $input): never
  {
    $this->captationQuality($input, fn(\SCM\Commercial\Quality\CaptationQuality $quality, int $id, string $line, string $employee, bool $team): array => ['html' => \SCM\Views\CaptationQualityView::form($quality->detail($id, $line, $employee, $team), \SCM\Views\CaptationQualityView::areas($this->policy))]);
  }

  /** @param array<string,mixed> $input id, operacion, version, resultado_*, evidencia_* y los archivos soporte_* */
  public function captationQualitySave(array $input): never
  {
    $saved = [];
    $store = static function (string $criterion) use (&$saved): string {
      $url = (string) (StoredFileService::fromRuntime()->storeFiles('soporte_' . $criterion, \SCM\Commercial\Quality\CaptationQuality::PROOF, 1, 'Soporte')[0]['url'] ?? '');
      if ($url !== '') $saved[] = $url;
      return $url;
    };
    $this->captationQuality($input, function (\SCM\Commercial\Quality\CaptationQuality $quality, int $id, string $line, string $employee, bool $team) use ($input, $store, &$saved): array {
      try {
        return $quality->save($id, $line, $input, \SCM\Views\CaptationQualityView::areas($this->policy), $employee, trim((string) $this->db->getVar('SELECT nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(id_empleado) = ? LIMIT 1', [$employee])), $team, $store, time());
      } catch (\Throwable $exception) {
        if ($saved !== []) StoredFileService::fromRuntime()->removeImages($saved);
        throw $exception;
      }
    });
  }

  /** @param array<string,mixed> $input @param \Closure(\SCM\Commercial\Quality\CaptationQuality,int,string,string,bool):array<string,mixed> $operation */
  private function captationQuality(array $input, \Closure $operation): never
  {
    $this->verify($input);
    if (!$this->policy->canSubview('inmuebles', \SCM\Commercial\Quality\CaptationQuality::SUBVIEW)) JsonResponse::error('No tienes permiso para ver la calidad de la captación.', 403);
    try {
      JsonResponse::success($operation(new \SCM\Commercial\Quality\CaptationQuality($this->db), (int) ($input['id'] ?? 0), is_string($input['operacion'] ?? null) ? $input['operacion'] : '', trim(\SCM\Core\Auth::employeeId()), $this->policy->canSeeAll('inmuebles')));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[captacion:calidad] ' . $exception->getMessage()); JsonResponse::error('No se pudo guardar. Intenta de nuevo.', 500); }
  }

  /** Inmuebles › Avisos a propietarios: pedir la aprobación del aviso de un inmueble. @param array<string,mixed> $input */
  public function ownerNoticeSend(array $input): never
  {
    $this->ownerNotice($input, static fn(\SCM\Commercial\OwnerNotices\OwnerNotices $notices, string $employee, bool $team): array => $notices->requestApproval(trim((string) ($input['codigo'] ?? '')), $employee, $team, time()));
  }

  /** Inmuebles › Avisos a propietarios: registrar lo que el propietario respondió por teléfono. @param array<string,mixed> $input */
  public function ownerNoticeRegister(array $input): never
  {
    $this->ownerNotice($input, static fn(\SCM\Commercial\OwnerNotices\OwnerNotices $notices, string $employee, bool $team): array => $notices->register((int) ($input['id'] ?? 0), $input, $employee, $team, time()));
  }

  /** Inmuebles › Avisos a propietarios: el informe de promoción, el que se envió o el que saldría hoy. @param array<string,mixed> $input */
  public function ownerNoticeReport(array $input): never
  {
    $this->ownerNotice($input, function (\SCM\Commercial\OwnerNotices\OwnerNotices $notices, string $employee, bool $team) use ($input): array {
      $data = $notices->preview(trim((string) ($input['codigo'] ?? '')), $employee, $team || $this->policy->canAct(\SCM\Commercial\OwnerNotices\OwnerNotices::APPROVE), time());
      return ['titulo' => $data['titulo'], 'precio' => $data['precio'], 'estado' => $data['enviado'] > 0 ? 'Es el que se envió el ' . date('d/m/Y', $data['enviado']) . '.' : 'Es el que saldría hoy. No se ha enviado.', 'html' => \SCM\Views\OwnerReportView::body($data['informe'])];
    }, '');
  }

  /** Avisos a propietarios › Por aprobar: el mensaje completo con sus informes, para aprobarlo o devolverlo. @param array<string,mixed> $input */
  public function ownerReportReview(array $input): never
  {
    $this->ownerNotice($input, static fn(\SCM\Commercial\OwnerNotices\OwnerNotices $notices): array => \SCM\Views\CommercialOwnerNoticesView::approval($notices->review((int) ($input['id'] ?? 0), time())), \SCM\Commercial\OwnerNotices\OwnerNotices::APPROVE);
  }

  /** @param array<string,mixed> $input id, huella */
  public function ownerReportApprove(array $input): never
  {
    $this->ownerNotice($input, static fn(\SCM\Commercial\OwnerNotices\OwnerNotices $notices, string $employee): array => $notices->approve((int) ($input['id'] ?? 0), (string) ($input['huella'] ?? ''), $employee, time()), \SCM\Commercial\OwnerNotices\OwnerNotices::APPROVE);
  }

  /** @param array<string,mixed> $input id, motivo */
  public function ownerReportReturn(array $input): never
  {
    $this->ownerNotice($input, static fn(\SCM\Commercial\OwnerNotices\OwnerNotices $notices, string $employee): array => $notices->giveBack((int) ($input['id'] ?? 0), (string) ($input['motivo'] ?? ''), $employee, time()), \SCM\Commercial\OwnerNotices\OwnerNotices::APPROVE);
  }

  /** Avisos a propietarios › Por revisar: lo que decía el informe frente a lo de hoy. @param array<string,mixed> $input */
  public function ownerReviewOpen(array $input): never
  {
    $this->ownerNotice($input, static fn(\SCM\Commercial\OwnerNotices\OwnerNotices $notices): array => \SCM\Views\CommercialOwnerNoticesView::followUp($notices->followUp((int) ($input['id'] ?? 0), time())), \SCM\Commercial\OwnerNotices\OwnerNotices::APPROVE);
  }

  /** @param array<string,mixed> $input id, resultado, nota */
  public function ownerReviewDone(array $input): never
  {
    $this->ownerNotice($input, static fn(\SCM\Commercial\OwnerNotices\OwnerNotices $notices, string $employee): array => $notices->finishFollowUp((int) ($input['id'] ?? 0), (string) ($input['resultado'] ?? ''), (string) ($input['nota'] ?? ''), $employee, time()), \SCM\Commercial\OwnerNotices\OwnerNotices::APPROVE);
  }

  /**
   * @param array<string,mixed> $input @param \Closure(\SCM\Commercial\OwnerNotices\OwnerNotices,string,bool):array<string,mixed> $work
   * @param string $action Permiso que pide; '' si solo se consulta.
   */
  private function ownerNotice(array $input, \Closure $work, string $action = \SCM\Commercial\OwnerNotices\OwnerNotices::ACTION): never
  {
    $this->verify($input);
    if (!$this->policy->canSubview('inmuebles', 'avisos_propietario') || ($action !== '' && !$this->policy->canAct($action))) JsonResponse::error($action === \SCM\Commercial\OwnerNotices\OwnerNotices::APPROVE ? 'No tienes permiso para aprobar los informes a propietarios.' : 'No tienes permiso para avisar a los propietarios.', 403);
    $employee = trim(\SCM\Core\Auth::employeeId());
    if ($employee === '') JsonResponse::error('No se pudo identificar al funcionario.', 403);
    try {
      JsonResponse::success($work((new \SCM\Commercial\OwnerNotices\OwnerNotices($this->db, $this->settings))->withReports(\SCM\Commercial\OwnerNotices\OwnerReportBuilder::remote($this->db, $this->settings)), $employee, $this->policy->canSeeAll('inmuebles')));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[avisos-propietario] ' . $exception->getMessage()); JsonResponse::error('No se pudo completar. Intenta de nuevo.', 500); }
  }

  /**
   * Publicar inmueble: revisión en vivo del valor por m² con lo que trae el formulario (sin el listado de muestras). Solo
   * para quien puede publicar ese inmueble.
   * @param array<string,mixed> $input
   */
  public function propertyPriceCheck(array $input): never
  {
    $this->verify($input);
    // Publicar o editar (borrador, desde el listado o la tarea): operationProperty valida el permiso de la operación.
    $operation = in_array($input['operacion'] ?? '', ['editar', 'actualizar'], true) ? (string) $input['operacion'] : 'publicar';
    try {
      $code = (int) ($input['codigo_operacion'] ?? 0);
      (new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig(['operacion'=>$operation] + $input)))->operationProperty($operation, $code, $operation === 'editar' ? (int) ($input['ticket_pk'] ?? 0) : 0);
      JsonResponse::success((new \SCM\Commercial\PriceReview\CommercialPriceReview($this->db, $this->settings))->evaluateForm($code, $input, \SCM\Commercial\PriceReview\PriceExceptions::enabled($this->settings, trim(\SCM\Core\Auth::employeeId()))));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[precio-m2] ' . $exception->getMessage()); JsonResponse::error('No se pudo revisar el valor por m². Intenta de nuevo.', 500); }
  }

  /**
   * Formulario del inmueble: qué no cuadra con lo que se ha escrito hasta ahora y cómo quedaría publicado. No guarda nada.
   * @param array<string,mixed> $input
   */
  public function propertyChecks(array $input): never
  {
    $this->verify($input);
    try {
      $service = new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig($input));
      $checks = $service->checks();
      if ($checks === null) JsonResponse::error('Estos avisos no están activos.', 403);
      $taskId = (int) ($input['ticket_pk'] ?? 0);
      $operation = is_string($input['operacion'] ?? null) ? $input['operacion'] : '';
      if (isset(\SCM\Commercial\CommercialPropertyEntryService::OPERATIONS[$operation])) {
        $code = $taskId > 0 ? (int) ($input['codigo_adelantado'] ?? 0) : (int) ($service->scope()['code'] ?? 0);
        $service->operationProperty($operation, $code, $taskId);
      } else {
        $this->authorizeTaskTool(\SCM\Commercial\CommercialTaskTools::PROPERTY, $taskId);
        $operation = 'ingresar';
        $code = $service->linkedDraftCode($service->task($taskId));
      }
      JsonResponse::success($checks->live($operation, $code, $input));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[inmueble:revision] ' . $exception->getMessage()); JsonResponse::error('No se pudieron revisar los datos. Puedes seguir llenando el formulario.', 500); }
  }

  /** Inmuebles › Precios atípicos: autorizar, enviar a actualizar o citar al consultor/a (gerencia). @param array<string,mixed> $input */
  public function priceReviewResolve(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canSubview('inmuebles', 'precios_atipicos') || !$this->policy->canAct('inmueble_precio_atipico')) JsonResponse::error('No tienes permiso para revisar los precios atípicos.', 403);
    try {
      $service = new \SCM\Commercial\PriceReview\CommercialPriceReview($this->db, $this->settings);
      // Al autorizar se publica enseguida, con los avisos de publicación (propietario, consultor/a, Notificaciones internas).
      $publish = function (int $code) use ($input): array {
        $entry = new \SCM\Commercial\CommercialPropertyEntryService($this->db, $this->policy, $this->entryConfig(['operacion'=>'publicar', 'codigo_operacion'=>(string) $code] + $input));
        return $this->propertyOperations($entry)->publish($code, true);
      };
      JsonResponse::success($service->resolve((int) ($input['id'] ?? 0), (string) ($input['decision'] ?? ''), (string) ($input['comentario'] ?? ''), (string) ($input['reunion'] ?? ''), $service->currentEmployee(), $publish, is_string($input['vigencia'] ?? null) ? $input['vigencia'] : ''));
    } catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[precio-m2] ' . $exception->getMessage()); JsonResponse::error('No se pudo guardar la decisión. Intenta de nuevo.', 500); }
  }

  /**
   * Excepciones de precio (en prueba: ModuleActivation::PRICE_EXCEPTIONS): quien publica explica por qué el precio es real y sube el
   * soporte. Solo sobre una revisión suya; la aprueba otra persona en Precios atípicos.
   * @param array<string,mixed> $input
   */
  public function priceExceptionRequest(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canView('inmuebles')) JsonResponse::error('No tienes permiso para esta revisión.', 403);
    $saved = [];
    try {
      $service = new \SCM\Commercial\PriceReview\CommercialPriceReview($this->db, $this->settings);
      $store = static function () use (&$saved): string {
        $saved = array_column(StoredFileService::fromRuntime()->storeFiles('soporte', \SCM\Commercial\PriceReview\PriceExceptions::PROOF, 1, 'Soporte'), 'url');
        if ($saved === []) throw new \InvalidArgumentException('Sube el soporte: el avalúo, una foto, el mensaje del propietario o el documento que lo demuestra.');
        return (string) $saved[0];
      };
      JsonResponse::success($service->requestException((int) ($input['id'] ?? 0), $input, $store, $service->currentEmployee(), time()));
    } catch (\InvalidArgumentException $exception) {
      if ($saved !== []) StoredFileService::fromRuntime()->removeImages($saved);
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\Throwable $exception) {
      if ($saved !== []) StoredFileService::fromRuntime()->removeImages($saved);
      error_log('[precio-m2:excepcion] ' . $exception->getMessage());
      JsonResponse::error('No se pudo pedir la revisión. Intenta de nuevo.', 500);
    }
  }

  /** Precios atípicos › una muestra a actualizar: avisa al consultor/a de ese inmueble (gerencia). */
  public function priceReviewSample(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canSubview('inmuebles', 'precios_atipicos') || !$this->policy->canAct('inmueble_precio_atipico')) JsonResponse::error('No tienes permiso para revisar los precios atípicos.', 403);
    try {
      $service = new \SCM\Commercial\PriceReview\CommercialPriceReview($this->db, $this->settings);
      JsonResponse::success($service->requestSampleUpdate((int) ($input['id'] ?? 0), (string) ($input['muestra'] ?? ''), (string) ($input['comentario'] ?? ''), $service->currentEmployee()));
    } catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[precio-m2] ' . $exception->getMessage()); JsonResponse::error('No se pudo enviar el inmueble a actualizar. Intenta de nuevo.', 500); }
  }

  /**
   * Muestras de otras inmobiliarias (en prueba: ModuleActivation::MARKET), desde una revisión de Precios atípicos (gerencia)
   * o desde la Calculadora de mercado (vista completa): verlas, buscar más, agregar una a mano o quitarla.
   */
  public function marketSamples(array $input): never
  {
    $this->verify($input);
    $review = ($input['origen'] ?? '') === 'revision';
    $allowed = $review
      ? $this->policy->canSubview('inmuebles', 'precios_atipicos') && $this->policy->canAct('inmueble_precio_atipico')
      : $this->policy->canSubview('herramientas', 'calculadora_mercado') && $this->policy->canAct('mercado_vista_completa');
    if (!$allowed || !\SCM\Commercial\MarketSamples\MarketSamples::enabledFor($this->settings, \SCM\Core\Auth::employeeId())) JsonResponse::error('No tienes permiso para ver las muestras de otras inmobiliarias.', 403);
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';
    try {
      $samples = new \SCM\Commercial\MarketSamples\MarketSamples($this->db);
      $context = $review ? $samples->reviewContext((int) $text('id'), $text('modo')) : $samples::openContext($text('tipo'), $text('modo'), $text('barrio'));
      $employee = fn(): array => (new \SCM\Commercial\PriceReview\CommercialPriceReview($this->db, $this->settings))->currentEmployee();
      $operation = $text('operacion');
      if ($operation === 'buscar') {
        // Leer los sitios tarda: no se deja esperando a las demás peticiones de la persona.
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        set_time_limit(90);
      }
      $message = match ($operation) {
        'ver' => '',
        'buscar' => $samples->search($context, time()),
        'agregar' => $samples->add($context, $input, $employee(), time()),
        'quitar' => $samples->remove((int) $text('muestra'), $text('motivo'), $employee(), time()),
        default => throw new \InvalidArgumentException('Acción no válida.'),
      };
      JsonResponse::success(['message' => $message, 'html' => \SCM\Views\MarketSamplesView::panel($samples->panel($context, time()))]);
    } catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[muestras-m2] ' . $exception->getMessage()); JsonResponse::error('No se pudieron cargar las muestras. Intenta de nuevo.', 500); }
  }

  /** Precios atípicos › Recalcular: la revisión con los datos actuales del inmueble y las reglas de hoy (gerencia). */
  public function priceReviewRecalculate(array $input): never
  {
    $this->verify($input);
    if (!$this->policy->canSubview('inmuebles', 'precios_atipicos') || !$this->policy->canAct('inmueble_precio_atipico')) JsonResponse::error('No tienes permiso para revisar los precios atípicos.', 403);
    try {
      $service = new \SCM\Commercial\PriceReview\CommercialPriceReview($this->db, $this->settings);
      JsonResponse::success($service->recalculate((int) ($input['id'] ?? 0), $service->currentEmployee()));
    } catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[precio-m2] ' . $exception->getMessage()); JsonResponse::error('No se pudo recalcular la revisión. Intenta de nuevo.', 500); }
  }

  public function propertyUnpublish(array $input): never
  {
    $this->verify($input);
    try {
      $service = new \SCM\Commercial\CommercialPropertyUnpublishService($this->db, $this->policy, $this->settings);
      $file = $_FILES['evidencia'] ?? null;
      $store = is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
        ? static fn(): array => StoredFileService::fromRuntime()->storeNotificationMedia($file, 'image') : null;
      $input['solicitud_respuesta'] = $this->ownerRequestAnswer($input, trim((string) ($input['codigo'] ?? '')), 'despublicar');
      JsonResponse::success($service->unpublish((string) ($input['codigo'] ?? ''), $input, $store));
    } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) { JsonResponse::error($exception->getMessage(), 403); }
    catch (\InvalidArgumentException $exception) { JsonResponse::error($exception->getMessage(), 422); }
    catch (\Throwable $exception) { error_log('[inmueble:despublicar] ' . $exception->getMessage()); JsonResponse::error('No se pudo despublicar el inmueble. Intenta de nuevo.', 500); }
  }

  /**
   * Las acciones sobre un inmueble desde su tarjeta: vista Inmuebles y el permiso de la acción, sobre cualquier
   * inmueble (no solo los propios). Ninguna cambia el consultor/a del inmueble: eso solo lo hace Transferir.
   */
  private function authorizePropertyAction(string $action, string $code, string $message): void
  {
    if (!$this->policy->canView('inmuebles') || !$this->policy->canAct($action)) {
      JsonResponse::error($message, 403);
    }
  }

  /** @param array<string,mixed> $input */
  public function propertyHistory(array $input): never
  {
    $this->verify($input);
    $code = \SCM\Commercial\CommercialPropertyHistory::cleanCode((string) ($input['codigo'] ?? ''));
    $this->authorizePropertyAction('inmueble_ver_historial', $code, 'No tienes permiso para ver el historial de los inmuebles.');
    $history = new \SCM\Commercial\CommercialPropertyHistory($this->db);
    try {
      $payload = $history->payload($code);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 404);
    }
    JsonResponse::ok(['html' => $history->render($payload), 'pedido' => trim((string) ($input['codigo'] ?? '')), 'codigo' => (string) $payload['property']['codigo']]);
  }

  /** @param array<string,mixed> $input */
  public function propertyHistoryPdf(array $input): never
  {
    $this->verify($input);
    $code = \SCM\Commercial\CommercialPropertyHistory::cleanCode((string) ($input['codigo'] ?? ''));
    $this->authorizePropertyAction('inmueble_ver_historial', $code, 'No tienes permiso para generar este PDF.');
    $history = new \SCM\Commercial\CommercialPropertyHistory($this->db);
    try {
      $payload = $history->payload($code);
      $bytes = $history->pdf($payload);
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 404);
    } catch (\RuntimeException $exception) {
      error_log('[commercial-property-history-pdf] ' . $exception->getMessage());
      JsonResponse::error($exception->getMessage(), 503);
    }
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . \SCM\Commercial\CommercialPropertyHistory::filename($payload) . '"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
  }

  private function propertyTransferService(): \SCM\Commercial\CommercialPropertyTransfer
  {
    return new \SCM\Commercial\CommercialPropertyTransfer($this->db, $this->commercialCargos);
  }

  /** @param array<string,mixed> $input */
  public function propertyTransferOptions(array $input): never
  {
    $this->verify($input);
    $code = trim((string) ($input['codigo'] ?? ''));
    $this->authorizePropertyAction('inmueble_transferir', $code, 'No tienes permiso para transferir inmuebles.');
    JsonResponse::ok(['funcionarios' => $this->propertyTransferService()->employees()]);
  }

  /** @param array<string,mixed> $input */
  public function propertyTransfer(array $input): never
  {
    $this->verify($input);
    $code = trim((string) ($input['codigo'] ?? ''));
    $this->authorizePropertyAction('inmueble_transferir', $code, 'No tienes permiso para transferir inmuebles.');
    $employeeId = trim(Auth::employeeId());
    try {
      $res = $this->propertyTransferService()->transfer($code, trim((string) ($input['id_empleado'] ?? '')), $employeeId);
    } catch (\Throwable $error) {
      error_log('[commercial-property-transfer] No se pudo transferir el inmueble ' . $code . ': ' . $error->getMessage());
      JsonResponse::error('No se pudo transferir el inmueble.', 500);
    }
    if (!$res['ok']) {
      JsonResponse::error($res['message'], 422);
    }
    JsonResponse::ok($res);
  }

  /**
   * Mapa de cobertura › Demanda: búsquedas únicas por barrio, de Reportes (DemandMap). Solo las que la persona puede ver.
   * @param array<string,mixed> $input
   */
  public function demandMap(array $input): never
  {
    $this->demandMapAccess($input);
    $now = time();
    try {
      $params = \SCM\Commercial\Tools\DemandMap::params($input, $now) + \SCM\Commercial\Tools\DemandMap::scope($this->policy, Auth::employeeId());
      // Lo que se queda esperando no bloquea las demás pantallas de la persona.
      if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
      JsonResponse::success(['demanda' => \SCM\Commercial\Tools\DemandMap::remote()->load($params, $now, (string) ($input['nuevo'] ?? '') === '1')]);
    } catch (\InvalidArgumentException $error) {
      JsonResponse::error($error->getMessage(), 422);
    } catch (\RuntimeException $error) {
      JsonResponse::error($error->getMessage(), 502);
    }
  }

  /** @param array<string,mixed> $input Dónde queda una zona que no está en el mapa (ZoneEquivalences). */
  public function zoneSave(array $input): never
  {
    $this->demandMapAccess($input);
    $this->authorize(\SCM\Commercial\Tools\ZoneEquivalences::ACTION, 'No tienes permiso para decir dónde queda una zona.');
    try {
      $message = (new \SCM\Commercial\Tools\ZoneEquivalences($this->db))->save($input, trim(Auth::employeeId()), time());
    } catch (\InvalidArgumentException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
    JsonResponse::success(['message' => $message]);
  }

  /** @param array<string,mixed> $input */
  public function zoneHistory(array $input): never
  {
    $this->demandMapAccess($input);
    $this->authorize(\SCM\Commercial\Tools\ZoneEquivalences::ACTION, 'No tienes permiso para ver las zonas revisadas.');
    JsonResponse::success(['historial' => (new \SCM\Commercial\Tools\ZoneEquivalences($this->db))->history()]);
  }

  /** @param array<string,mixed> $input Mapa de cobertura › Rutas › Editar: barrios, sugerencias y lo que falta revisar. */
  public function routesLoad(array $input): never
  {
    $this->routesAccess($input);
    JsonResponse::success(['editor' => (new \SCM\Commercial\Routes\RouteCatalog($this->db))->forEditor()]);
  }

  /** @param array<string,mixed> $input Qué inmuebles y avisos cambian, antes de guardar. */
  public function routesPreview(array $input): never
  {
    $this->routesAccess($input);
    try {
      JsonResponse::success(['resumen' => (new \SCM\Commercial\Routes\RouteChanges($this->db))->preview(['cambios' => json_decode((string) ($input['cambios'] ?? ''), true)] + $input)]);
    } catch (\InvalidArgumentException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
  }

  /** @param array<string,mixed> $input Un cambio con su motivo; responde con el editor y el mapa como quedaron. */
  public function routesSave(array $input): never
  {
    $this->routesAccess($input);
    $changes = new \SCM\Commercial\Routes\RouteChanges($this->db);
    [$employee, $now] = [trim(Auth::employeeId()), time()];
    try {
      $message = match ((string) ($input['op'] ?? '')) {
        'rutas' => $changes->saveRoutes(['cambios' => json_decode((string) ($input['cambios'] ?? ''), true)] + $input, $employee, $now),
        'responsable' => $changes->saveResponsible($input, $employee, $now),
        'ubicacion' => $changes->saveLocation($input, $employee, $now),
        'cobertura' => $changes->saveCoverage($input, $employee, $now),
        'unir' => $changes->saveMerge($input, $this->settings, $employee, $now),
        'deshacer' => $changes->undo($input, $employee, $now),
        default => throw new \InvalidArgumentException('Elige qué cambiar.'),
      };
    } catch (\InvalidArgumentException $error) {
      JsonResponse::error($error->getMessage(), 422);
    } catch (\Throwable $error) {
      error_log('[rutas] ' . $error->getMessage());
      JsonResponse::error('No se pudo guardar. No cambió nada.', 500);
    }
    $catalog = new \SCM\Commercial\Routes\RouteCatalog($this->db);
    JsonResponse::success(['message' => $message, 'editor' => $catalog->forEditor(), 'mapa' => $catalog->forMap()]);
  }

  /** @param array<string,mixed> $input */
  public function routesHistory(array $input): never
  {
    $this->routesAccess($input);
    JsonResponse::success(['historial' => (new \SCM\Commercial\Routes\RouteChanges($this->db))->history()]);
  }

  /** @param array<string,mixed> $input Avisos por resolver: un inmueble que va por otra ruta a propósito, o volver a revisarlo. */
  public function signControlAccept(array $input): never
  {
    $this->routesAccess($input);
    if (!\SCM\Commercial\Signs\SignControl::enabled($this->policy, $this->settings, Auth::employeeId())) JsonResponse::error('No tienes permiso para ver los avisos por resolver.', 403);
    try {
      JsonResponse::success(['message' => (new \SCM\Commercial\Signs\SignControl($this->db))->accept((string) ($input['codigo'] ?? ''), (string) ($input['aceptar'] ?? '') === '1', (string) ($input['nota'] ?? ''), trim(Auth::employeeId()), time())]);
    } catch (\InvalidArgumentException $error) {
      JsonResponse::error($error->getMessage(), 422);
    }
  }

  /** @param array<string,mixed> $input Cuándo estuvo puesto el aviso de un inmueble. Quien no ve los de todo el equipo, solo los suyos. */
  public function signPeriods(array $input): never
  {
    $this->verify($input);
    $employee = trim(Auth::employeeId());
    if (!$this->policy->canView('avisos') || !\SCM\Commercial\Calls\CallSigns::enabled($this->settings, $employee)) JsonResponse::error('No tienes permiso para ver el historial de los avisos.', 403);
    $code = preg_replace('/\D+/', '', is_scalar($input['codigo'] ?? null) ? (string) $input['codigo'] : '') ?? '';
    if (!$this->policy->canSeeAll('avisos') && ($employee === '' || trim((string) $this->db->getVar('SELECT id_funcionario FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE CAST(codigo AS CHAR) = ? ORDER BY _ID DESC LIMIT 1', [$code])) !== $employee)) JsonResponse::error('Solo puedes ver el historial de tus inmuebles.', 403);
    JsonResponse::success(['html' => \SCM\Views\CommercialSignPeriodsView::render((new \SCM\Commercial\Signs\SignPeriods($this->db))->history($code, time()), time())]);
  }

  /** @param array<string,mixed> $input */
  private function routesAccess(array $input): void
  {
    $this->verify($input);
    if (!\SCM\Commercial\Routes\RouteCatalog::canEdit($this->policy, $this->settings, Auth::employeeId())) JsonResponse::error('No tienes permiso para cambiar las rutas.', 403);
  }

  /** @param array<string,mixed> $input */
  private function demandMapAccess(array $input): void
  {
    $this->verify($input);
    if (!\SCM\Commercial\Tools\DemandMap::enabled($this->policy, $this->settings, Auth::employeeId())) JsonResponse::error('No tienes permiso para ver el mapa de demanda.', 403);
  }

  /**
   * Inteligencia inmobiliaria › Mapa de cobertura › Ubicar: guarda las coordenadas de un inmueble sin ubicación. Pide la
   * pestaña del mapa, Inmuebles y «Actualizar inmueble»; sin Inmuebles de todo el equipo, solo los suyos.
   * @param array<string,mixed> $input
   */
  public function propertyLocationSave(array $input): never
  {
    $this->verify($input);
    if (!\SCM\Commercial\Tools\PropertyLocationService::allowed($this->policy)) {
      JsonResponse::error('No tienes permiso para ubicar inmuebles.', 403);
    }
    try {
      $res = (new \SCM\Commercial\Tools\PropertyLocationService($this->db))->save((string) ($input['codigo'] ?? ''), $input['latitud'] ?? '', $input['longitud'] ?? '', trim(Auth::employeeId()), $this->policy->canSeeAll('inmuebles'));
    } catch (\InvalidArgumentException | \DomainException $error) {
      JsonResponse::error($error->getMessage(), 422);
    } catch (\Throwable $error) {
      error_log('[commercial-mapa-barrios] No se pudo ubicar el inmueble: ' . $error->getMessage());
      JsonResponse::error('No se pudo guardar la ubicación.', 500);
    }
    JsonResponse::ok($res + ['message' => 'Ubicación del inmueble #' . $res['codigo'] . ' guardada' . ($res['nombre_barrio'] !== '' ? ' en ' . $res['nombre_barrio'] : '') . '.']);
  }

  /**
   * Mapa de cobertura › Barrio: el barrio de un inmueble elegido del catálogo (con su ruta, coordenadas y código postal).
   * Los mismos permisos que Ubicar.
   * @param array<string,mixed> $input
   */
  public function propertyNeighborhoodAssign(array $input): never
  {
    $this->verify($input);
    if (!\SCM\Commercial\Tools\PropertyLocationService::allowed($this->policy)) {
      JsonResponse::error('No tienes permiso para cambiar el barrio de los inmuebles.', 403);
    }
    try {
      $res = (new \SCM\Commercial\Tools\PropertyLocationService($this->db))->assignNeighborhood((string) ($input['codigo'] ?? ''), (int) ($input['barrio_id'] ?? 0), trim(Auth::employeeId()), $this->policy->canSeeAll('inmuebles'));
    } catch (\InvalidArgumentException | \DomainException $error) {
      JsonResponse::error($error->getMessage(), 422);
    } catch (\Throwable $error) {
      error_log('[commercial-mapa-barrios] No se pudo guardar el barrio: ' . $error->getMessage());
      JsonResponse::error('No se pudo guardar el barrio.', 500);
    }
    $message = 'Inmueble #' . $res['codigo'] . ' en ' . $res['barrio_catalogo'] . ($res['ruta'] !== '' ? ' (ruta ' . $res['ruta'] . ')' : '') . '.';
    if ($res['latitud'] === null) $message .= ' Ese barrio no tiene coordenadas en el catálogo: márcalo con Ubicar.';
    JsonResponse::ok($res + ['message' => $message]);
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
}
