<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Commercial\Calendar\CalendarCategoryPanels;
use SCM\Commercial\Calendar\CalendarStore;
use SCM\Commercial\Calendar\CalendarReportCategories;
use SCM\Commercial\Calendar\CalendarTransportZones;
use SCM\Commercial\Medios\MedioCatalog;
use SCM\Commercial\Medios\MedioResolver;
use SCM\Commercial\Promotion\Analytics\TrackerAnalyticsConfig;
use SCM\Commercial\Promotion\Analytics\TrackerRollup;
use SCM\Commercial\Promotion\Analytics\TrackerSchema;
use SCM\Commercial\Promotion\Pop\PopConfig;
use SCM\Commercial\Strategy\StrategicPlanRepository;
use SCM\Commercial\Tools\CleaningSettings;
use SCM\Commercial\Tools\UtmCatalog;
use SCM\Commercial\Promotion\Analytics\TrackerRollupBusy;
use SCM\Commercial\Promotion\Analytics\VisitorHasher;
use SCM\Commercial\Promotion\Pop\PopFiles;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\SchemaInspector;

/**
 * Menú "Configuración" del panel comercial: lee y guarda cada sección configurable.
 * Los valores que también usan otras aplicaciones (SLA de tareas, plazos y valores de avisos,
 * cupos de destacados, calculadora de aseo) se guardan en su fila de `jet_cct_confi_sistema` para mantener una sola fuente.
 * Lo propio del panel (plazos de actualización, catálogo del Generador UTM, Analítica web, Material POP) va en Settings.
 * La lista única de Medios vive en su propia tabla (scm_medios, MedioCatalog): la sección "medios" la administra y, al
 * cambiarla, sincroniza el glosario "Medio de llamada" de JetEngine. Los catálogos del Plan estratégico (sección "plan")
 * son las mismas tablas CCT que usa el plugin Gestor Estratégico de WordPress.
 *
 * Solo se configura lo que el negocio cambia (datos, plazos, valores, destinatarios). Lo técnico va fijo en el código y
 * no se agrega aquí: nombres e idioma de plantillas de WhatsApp, canales de los avisos (siempre activos) e interruptores
 * de puesta en marcha.
 */
final class CommercialSettingsService
{
  public const PROPERTY_UPDATE_SETTING = 'commercial_property_update_limits';

  /** Plazos por defecto (días) para alerta y vencimiento de la actualización de inmuebles publicados. */
  public const PROPERTY_UPDATE_DEFAULTS = [
    'arriendo' => ['alerta' => 80, 'vencido' => 90],
    'venta' => ['alerta' => 110, 'vencido' => 120],
    'arriendo_venta' => ['alerta' => 100, 'vencido' => 110],
  ];

  /** Filas de `jet_cct_confi_sistema` del módulo de avisos: [etiqueta, valor por defecto, mínimo, máximo]. */
  public const SIGN_KEYS = [
    'dia-retoque-arriendo' => ['Días para retocar aviso de arriendo', 45, 1, 365],
    'dia-retoque-venta' => ['Días para retocar aviso de venta', 60, 1, 365],
    'dia-retoque-arriendo-venta' => ['Días para retocar aviso de arriendo y venta', 70, 1, 365],
    'dias-atraso-aviso-nuevo' => ['Días para instalar un aviso nuevo', 5, 1, 90],
    'valor_aviso' => ['Valor pagado por aviso instalado', 0, 0, 100000000],
    'valor_transporte' => ['Valor de transporte por aviso', 0, 0, 100000000],
    'factor_prestacional' => ['Factor prestacional', 0, 0, 100],
  ];

  public const SECTIONS = ['notificaciones_internas', 'calendario', 'transporte_zonas', 'tiempos', 'motivos', 'seguimiento', 'encuestas', 'activacion', 'cotizaciones', 'estudios', 'mandatos', 'plantillas_mandato', 'club_pph', 'avisos', 'actualizaciones', 'precio_m2', 'destacados', 'ubicaciones', 'video', 'aseo', 'rentabilidad', 'utm', 'medios', 'analitica', 'permisos_publicidad', 'plan', 'material_pop', 'banner_revista'];

  /**
   * Secciones que el equipo de Promoción cambia cada mes: se editan en su subpestaña del menú Promoción (no en
   * Configuración) con su permiso de acción; los administradores también. sección => [subpestaña, acción].
   */
  public const PROMOTION_SECTIONS = ['video' => ['videos_inmuebles', 'videos_editar'], 'banner_revista' => ['banner_revista', 'banner_editar']];

  /** Operaciones de la sección "medios" (todas guardan, salvo preview, que solo cuenta). */
  public const MEDIOS_OPS = ['add', 'rename', 'toggle', 'merge', 'aliases', 'alias_raw', 'rewrite_raw', 'preview', 'equivalence'];

  private Database $db;
  private Settings $settings;
  private CommercialAccessPolicy $policy;
  private SchemaInspector $schema;
  /** @var array<string,mixed> */
  private array $config;
  /** @var array<string,mixed> Datos extra de la última operación (conteos de la sección Medios). */
  private array $lastResult = [];

  /** @param array<string,mixed> $config */
  public function __construct(Database $db, Settings $settings, CommercialAccessPolicy $policy, array $config)
  {
    $this->db = $db;
    $this->settings = $settings;
    $this->policy = $policy;
    $this->schema = new SchemaInspector($db);
    $this->config = $config;
  }

  /**
   * @param string $section Con 'medios' se agrega el detalle de la lista (uso en registros, valores sin reconocer e
   *   historial), que es más costoso y solo hace falta al abrir esa sección.
   * @return array<string,mixed>
   */
  public function load(string $section = ''): array
  {
    if (isset(self::PROMOTION_SECTIONS[$section]) && !$this->policy->canManage()) {
      return [$section => $this->promotionSection($section)];
    }
    $this->authorize();
    $calendar = new CommercialCalendarService($this->db, $this->settings, $this->policy, $this->config);
    $sla = new CommercialSlaService($this->db);

    $topics = [];
    foreach (CommercialTicketsRepository::COMMERCIAL_TOPICS as $topic) {
      $topics[] = ['topic' => $topic] + $sla->ruleFor($topic);
    }

    $signs = [];
    foreach (self::SIGN_KEYS as $key => [$label, $default, $min, $max]) {
      $value = $this->systemValue($key);
      $signs[] = ['key' => $key, 'label' => $label, 'value' => is_numeric($value) ? $value + 0 : $default, 'min' => $min, 'max' => $max];
    }

    $highlights = [];
    foreach (CommercialPropertiesRepository::PORTALS as $key => $portal) {
      $value = $this->systemValue($key);
      $highlights[] = ['key' => $key, 'label' => (string) $portal['label'], 'value' => is_numeric($value) ? max(0, (int) $value) : 0];
    }

    return [
      'calendario' => [
        'category_ids' => $calendar->categoryIds(),
        'categories' => $this->calendarCategoriesWithPanel($calendar->categoryIds()),
        'employees' => $section === 'calendario' ? (new CommercialInternalNotifications($this->db, $this->settings))->employees() : [],
        'cita_category_id' => $calendar->citaCategoryId(),
        'cargo_ids' => $calendar->calendarCargos(),
        'cargo_options' => $this->policy->cargoOptions(),
      ],
      // Zonas lejanas del reporte comercial (moto, zona industrial): barrios de Ubicaciones y su valor por trayecto.
      'transporte_zonas' => ['zones' => CalendarTransportZones::all($this->settings), 'base' => (int) $this->systemValue('valor_transporte')]
        + ($section === 'transporte_zonas' ? ['barrios' => CalendarTransportZones::barrioOptions($this->db)] : []),
      'notificaciones_internas' => $section === 'notificaciones_internas' ? $this->internalNotifications() : [],
      'tiempos' => ['topics' => $topics],
      // Motivos de cierre, de desistimiento, de postergación y de rechazo de estudio (CommercialTaskReasons).
      'motivos' => ['lists' => $reasons = CommercialTaskReasons::read($this->settings), 'titles' => CommercialTaskReasons::LISTS, 'categorias' => \SCM\Commercial\Closures\ReasonCategories::view($this->settings, $reasons)],
      // Alertas de seguimiento de arriendo y de venta: plazos en minutos de horario laboral y el horario (FollowUpPolicy).
      'seguimiento' => \SCM\Commercial\FollowUp\FollowUpPolicy::from($this->settings)->view(),
      // Encuestas de atención: apagada, en prueba con una persona o activa (SCM\Surveys, igual en el panel inmobiliario).
      'encuestas' => $section === 'encuestas' ? \SCM\Surveys\SurveySettings::load($this->db, \SCM\Commercial\Quality\QualitySurvey::PANEL)->view($this->db) : [],
      // Alertas de seguimiento, avisos a propietarios y controles de captación: apagados, en prueba o activos (ModuleActivation).
      'activacion' => $section === 'activacion' ? ModuleActivation::view($this->db, $this->settings, time()) : [],
      // Qué prueba vale como autorización, cada cuánto se le escribe a una persona y quién responde por sus datos (ContactPolicy).
      'permisos_publicidad' => $section === 'permisos_publicidad' ? \SCM\Commercial\Contact\ContactPolicy::from($this->settings) + ['catalogo' => \SCM\Commercial\Contact\ContactPolicy::PROOFS, 'limites' => \SCM\Commercial\Contact\ContactPolicy::LIMITS, 'funcionarios' => (new CommercialInternalNotifications($this->db, $this->settings))->employees()] : [],
      'cotizaciones' => \SCM\Commercial\Quotes\CommercialQuotesService::settingsFrom($this->settings),
      'estudios' => $section === 'estudios' ? \SCM\Commercial\Studies\CommercialStudiesService::settingsView($this->settings, new \SCM\Commercial\Studies\CommercialStudiesRepository($this->db)) : [],
      'respuestas' => $section === 'respuestas' ? $this->replyGuideSettings() : [],
      // Contratos de mandato: en Configuración, el enlace al editor y el historial; el editor (plantillas-mandato.php)
      // pide 'plantillas_mandato', que lee el texto vigente de eSignatures.
      'mandatos' => $section === 'mandatos' ? $this->mandateTemplates()->summary() : [],
      'plantillas_mandato' => $section === 'plantillas_mandato' ? $this->mandateTemplates()->load() : [],
      'club_pph' => $section === 'club_pph' ? (new \SCM\Commercial\Pph\ClubPphPointsConfig($this->db))->load() : [],
      'avisos' => ['values' => $signs] + ($section === 'avisos' ? ['per_sign' => CommercialSignService::perSignEmployees($this->db), 'employees' => (new CommercialInternalNotifications($this->db, $this->settings))->employees()] : []),
      'actualizaciones' => ['limits' => self::propertyUpdateLimits($this->settings), 'revision' => \SCM\Commercial\OwnerNotices\OwnerReportReviews::days($this->settings)],
      // Revisión del valor por m² al publicar (CommercialPriceReview): variación máxima y muestras mínimas.
      'precio_m2' => \SCM\Commercial\PriceReview\CommercialPriceReview::settingsFrom($this->settings),
      'destacados' => ['portals' => $highlights],
      // Inmuebles › Ubicaciones: barrios, rutas, ciudades, departamentos y países (antes Gestor de ubicaciones de WordPress).
      'ubicaciones' => $section === 'ubicaciones' ? (new \SCM\Commercial\Locations\LocationCatalogService($this->db))->load() : [],
      // Videos de inmuebles (grupo Promoción): diseño de la portada e imágenes de cierre (general y por tipo).
      'video' => $section === 'video' ? $this->promotionSection('video') : [],
      'aseo' => $this->cleaningSettings(),
      // Inteligencia inmobiliaria: avalúo catastral frente al valor comercial y factor de ajuste del canon.
      'rentabilidad' => \SCM\Commercial\Tools\RentabilityCalculator::settingsFrom($this->settings) + \SCM\Commercial\Tools\RentabilityCalculator::mapSettings($this->settings),
      // Solo las listas de medios, fuentes y campañas del Generador UTM.
      'utm' => UtmCatalog::read($this->settings),
      'medios' => $this->mediosSettings($section === 'medios'),
      'analitica' => $this->analyticsSettings($section === 'analitica'),
      // Catálogos del Plan estratégico con su uso: solo al abrir esa sección.
      'plan' => $section === 'plan' ? (new StrategicPlanRepository($this->db))->catalogSettings() : [],
      'material_pop' => $section === 'material_pop' ? $this->popSettings() : [],
      'banner_revista' => $section === 'banner_revista' ? $this->promotionSection('banner_revista') : [],
    ];
  }

  /**
   * Solo la sección Medios con su detalle (lo mismo que load('medios')['medios']).
   * @return array<string,mixed>
   */
  public function loadMedios(): array
  {
    $this->authorize();
    return $this->mediosSettings(true);
  }

  /** @return array<string,mixed> */
  public function lastResult(): array
  {
    return $this->lastResult;
  }

  private function medios(): MedioCatalog
  {
    return new MedioCatalog($this->db, $this->settings, trim(Auth::employeeId()));
  }

  /**
   * Configuración › Medios: la lista y, con $detail, cuántos registros usa cada medio, los valores sin reconocer y el
   * historial.
   * @return array<string,mixed>
   */
  private function mediosSettings(bool $detail): array
  {
    $catalog = $this->medios();
    $out = [
      'ready' => $catalog->ready(),
      'direct' => MedioResolver::DIRECT,
      'tables' => MedioCatalog::TABLE_LABELS,
      'medios' => $catalog->all(),
    ];
    if (!$detail) {
      return $out;
    }
    try {
      $values = $catalog->recordValues();
      $out['usage'] = $catalog->usage($values);
      $out['unresolved'] = $catalog->unresolved();
    } catch (\Throwable $exception) {
      error_log('[medios] ' . $exception->getMessage());
      $out['usage'] = [];
      $out['unresolved'] = ['records' => [], 'variants' => [], 'visits' => []];
      $out['error'] = 'No se pudieron contar los registros por medio.';
    }
    $out['history'] = $catalog->history(12);
    // Qué origen y qué canal dice cada medio; no cambia los registros (MedioEquivalences).
    $equivalences = new \SCM\Commercial\Medios\MedioEquivalences($this->db);
    $out['equivalencias'] = [];
    foreach ($out['medios'] as $medio) $out['equivalencias'][$medio['nombre']] = $equivalences->of($medio['nombre'], $medio['aliases']);
    $out['origenes'] = \SCM\Commercial\Medios\MedioEquivalences::origins();
    $out['canales'] = \SCM\Commercial\Medios\MedioEquivalences::channels();
    $out['decisiones'] = \SCM\Commercial\Medios\MedioEquivalences::DECISIONS;
    // ¿La analítica web ya clasificó las visitas con la versión vigente de la lista?
    $out['analytics_pending'] = false;
    if (TrackerSchema::isReady($this->settings)) {
      $out['analytics_pending'] = TrackerRollup::state($this->db)['medios_rev'] !== $catalog->revision();
    }
    return $out;
  }

  /**
   * Operaciones de Configuración › Medios. Cada una valida en el servidor y va en una transacción con su historial.
   * @param array<string,mixed> $data op y sus datos (id, nombre, target, value, aliases, active).
   */
  private function saveMedios(array $data): string
  {
    $op = is_string($data['op'] ?? null) ? $data['op'] : '';
    if (!in_array($op, self::MEDIOS_OPS, true)) {
      throw new \InvalidArgumentException('Operación de medios no válida.');
    }
    $catalog = $this->medios();
    $id = (int) ($data['id'] ?? 0);
    $target = (int) ($data['target'] ?? 0);
    $text = static fn(string $key): string => is_scalar($data[$key] ?? null) ? (string) $data[$key] : '';
    $analytics = ' La analítica web lo aplica en la siguiente corrida de la tarea programada (unos minutos).';
    $sum = static fn(array $counts): int => (int) array_sum($counts);
    switch ($op) {
      case 'preview':
        $counts = $catalog->preview($text('value'));
        $this->lastResult = ['preview' => $counts, 'total' => $sum($counts)];
        return '';
      case 'add':
        $added = $catalog->add($text('nombre'));
        $this->lastResult = $added;
        return 'Medio "' . $added['nombre'] . '" agregado. Ya aparece en el glosario de los formularios y en el Generador UTM.';
      case 'rename':
        $counts = $catalog->rename($id, $text('nombre'));
        $this->lastResult = ['records' => $counts];
        return 'Medio renombrado: ' . $sum($counts) . ' registros quedaron con el nombre nuevo y el anterior queda como alias.' . $analytics;
      case 'toggle':
        $active = !empty($data['active']) && $data['active'] !== 'false';
        $catalog->setActive($id, $active);
        return $active ? 'Medio activado: vuelve a ofrecerse en los formularios y en el Generador UTM.' : 'Medio desactivado: ya no se ofrece, pero sus registros y visitas se siguen reconociendo.';
      case 'merge':
        $counts = $catalog->merge($id, $target);
        $this->lastResult = ['records' => $counts];
        return 'Medios unidos: ' . $sum($counts) . ' registros pasaron al medio de destino.' . $analytics;
      case 'aliases':
        $aliases = $catalog->setAliases($id, is_array($data['aliases'] ?? null) ? array_values(array_map('strval', array_filter($data['aliases'], 'is_scalar'))) : $text('aliases'));
        $this->lastResult = ['aliases' => $aliases];
        return 'Alias guardados (' . count($aliases) . ').' . $analytics;
      case 'equivalence':
        $medio = $catalog->canonical($text('nombre'));
        $saved = (new \SCM\Commercial\Medios\MedioEquivalences($this->db))->save($medio, $text('origen'), $text('canal'), $text('nota'), trim(Auth::employeeId()), time(), array_column($catalog->all(), 'aliases', 'nombre')[$medio] ?? []);
        return $saved ? 'Origen y canal de «' . $medio . '» guardados. Los registros no cambian: solo cómo se cuentan en los informes.' : 'No hubo cambios.';
      case 'alias_raw':
        $catalog->aliasRaw($text('value'), $target);
        return 'Valor agregado como alias; los registros no cambian.' . $analytics;
      case 'rewrite_raw':
        $counts = $catalog->rewriteRaw($text('value'), $target);
        $this->lastResult = ['records' => $counts];
        return $sum($counts) . ' registros reescritos con el medio elegido (quedan en el historial y se pueden revertir).' . $analytics;
      default:
        throw new \InvalidArgumentException('Operación de medios no válida.');
    }
  }

  /**
   * Configuración › Analítica web y el estado de los resúmenes (solo lectura).
   * @return array<string,mixed>
   */
  private function analyticsSettings(bool $withCampaigns = false): array
  {
    $config = TrackerAnalyticsConfig::read($this->settings);
    try {
      $status = TrackerRollup::readStatus($this->db, $this->settings);
    } catch (\Throwable) {
      // Sin la tabla del tracker (o sin acceso a ella) la sección se puede editar igual.
      $status = TrackerRollup::state($this->db) + ['pending' => null, 'schema_ready' => false];
    }
    $campaigns = [];
    if ($withCampaigns) {
      try {
        $names = array_keys(TrackerSchema::PSEUDO_CAMPAIGNS);
        $campaigns = $this->db->getResults('SELECT `camp_slug` AS slug, SUM(`hits`) AS hits FROM `' . TrackerSchema::daily($this->db) . '` WHERE `camp_slug` NOT IN (' . implode(', ', array_fill(0, count($names), '?')) . ') GROUP BY `camp_slug` ORDER BY `camp_slug`', $names);
      } catch (\Throwable) {
        // Sin resúmenes todavía no hay nada que unificar.
      }
    }
    return $config + ['max_retention_days' => TrackerAnalyticsConfig::MAX_RETENTION_DAYS, 'status' => $status, 'campaigns' => $campaigns];
  }

  /**
   * @param array<string,mixed> $data
   * @return string Mensaje de confirmación.
   */
  public function save(string $section, array $data): string
  {
    if (isset(self::PROMOTION_SECTIONS[$section])) {
      $this->authorizePromotion($section, true);
      return $section === 'video' ? $this->videoService()->saveClosings($data, Auth::userId()) : $this->saveBannerSection($data);
    }
    $this->authorize();
    switch ($section) {
      case 'calendario':
        return $this->saveCalendar($data);
      case 'transporte_zonas':
        $zones = CalendarTransportZones::save($this->settings, array_values(array_filter((array) ($data['zones'] ?? []), 'is_array')), Auth::userId(), array_column(CalendarTransportZones::barrioOptions($this->db), 'id'));
        $this->lastResult = ['zones' => $zones];
        return 'Zonas lejanas guardadas (' . count($zones) . ').';
      case 'notificaciones_internas':
        (new CommercialInternalNotifications($this->db, $this->settings))->save((array) ($data['events'] ?? []), isset($data['channels']) ? (array) $data['channels'] : null);
        return 'Notificaciones internas guardadas.';
      case 'tiempos':
        return $this->saveSla($data);
      case 'motivos':
        CommercialTaskReasons::save($this->settings, is_array($data['lists'] ?? null) ? $data['lists'] : [], Auth::userId());
        if (is_array($data['categorias'] ?? null)) \SCM\Commercial\Closures\ReasonCategories::save($this->settings, $data['categorias'], Auth::userId());
        return 'Motivos guardados.';
      case 'seguimiento':
        \SCM\Commercial\FollowUp\FollowUpPolicy::save($this->settings, is_array($data['plazos'] ?? null) ? $data['plazos'] : [], is_array($data['horario'] ?? null) ? $data['horario'] : [], Auth::userId(), is_array($data['plazos_venta'] ?? null) ? $data['plazos_venta'] : null, isset($data['captacion_horas']) ? (int) $data['captacion_horas'] : null);
        return 'Alertas de seguimiento guardadas.';
      case 'encuestas':
        $survey = \SCM\Surveys\SurveySettings::save($this->db, \SCM\Commercial\Quality\QualitySurvey::PANEL, $data, trim(Auth::employeeId()), time());
        return ['apagada' => 'Encuesta apagada: no se le envía a nadie.', 'prueba' => 'Encuesta en prueba, solo con el funcionario elegido.', 'activa' => 'Encuesta activa para todos, desde ahora.'][$survey->mode()];
      case 'activacion':
        return ModuleActivation::save($this->db, $this->settings, $data, trim(Auth::employeeId()), Auth::userId(), time());
      case 'permisos_publicidad':
        return \SCM\Commercial\Contact\ContactPolicy::save($this->settings, $data, Auth::userId());
      case 'cotizaciones':
        \SCM\Commercial\Quotes\CommercialQuotesService::saveSettings($this->settings, $data, Auth::userId());
        return 'Textos de las cotizaciones guardados.';
      case 'estudios':
        \SCM\Commercial\Studies\CommercialStudiesService::saveSettings($this->settings, new \SCM\Commercial\Studies\CommercialStudiesRepository($this->db), $data, Auth::userId());
        return 'Responsable de las entregas guardado.';
      case 'respuestas':
        return $this->saveReplyGuides($data);
      case 'mandatos':
      case 'plantillas_mandato':
        return $this->saveMandateTemplate($data);
      case 'club_pph':
        // Misma fila de wp_jet_cct_puntos_pph que usaba la página mi-cuenta/configuracion-pph de WordPress.
        return (new \SCM\Commercial\Pph\ClubPphPointsConfig($this->db))->save(is_array($data['values'] ?? null) ? $data['values'] : []);
      case 'avisos':
        return $this->saveSigns($data);
      case 'actualizaciones':
        return $this->savePropertyUpdates($data);
      case 'precio_m2':
        return \SCM\Commercial\PriceReview\CommercialPriceReview::saveSettings($this->settings, $data, Auth::userId());
      case 'destacados':
        return $this->saveHighlights($data);
      case 'ubicaciones':
        return (new \SCM\Commercial\Locations\LocationCatalogService($this->db))->apply($data, trim(Auth::employeeId()));
      case 'rentabilidad':
        return \SCM\Commercial\Tools\RentabilityCalculator::saveSettings($this->settings, $data, Auth::userId());
      case 'aseo':
        // Mismas filas que la calculadora de aseo del panel inmobiliario y el plugin de WordPress.
        (new CleaningSettings($this->db))->save($data, trim(Auth::employeeId()));
        return 'Configuración de la calculadora de aseo guardada.';
      case 'utm':
        UtmCatalog::save($this->settings, $data, Auth::userId());
        return 'Campañas del generador UTM guardadas.';
      case 'medios':
        return $this->saveMedios($data);
      case 'plan':
        return $this->savePlanCatalogs($data);
      case 'material_pop':
        if (($data['op'] ?? '') === 'rotate_token') {
          // El token completo sale solo en esta respuesta; luego únicamente se ven sus últimos 4 caracteres.
          $this->lastResult = ['token' => PopConfig::rotateToken($this->settings, Auth::userId())];
          return 'Token nuevo generado. Cópialo ahora: no se vuelve a mostrar y el anterior dejó de funcionar.';
        }
        PopConfig::save($this->settings, $data, Auth::userId());
        return 'Configuración de Material POP guardada.';
      case 'analitica':
        if (($data['op'] ?? '') === 'merge_campaign') {
          return $this->mergeCampaign((string) ($data['from'] ?? ''), (string) ($data['to'] ?? ''));
        }
        $before = TrackerAnalyticsConfig::read($this->settings);
        $saved = TrackerAnalyticsConfig::save($this->settings, $data, Auth::userId());
        if ($saved['internal_ips'] !== $before['internal_ips'] || $saved['own_domains'] !== $before['own_domains']) {
          return 'Configuración de la analítica web guardada. Los cambios de IPs internas y de dominios propios se aplican a las visitas nuevas; para recalcular meses anteriores, pide a sistemas que recalculen desde una fecha.';
        }
        return 'Configuración de la analítica web guardada.';
    }
    throw new \InvalidArgumentException('Sección de configuración no válida.');
  }

  /** Editor de las plantillas del contrato de mandato en eSignatures (Configuración › Contratos de mandato). */
  private function mandateTemplates(): \SCM\Commercial\Mandates\MandateTemplateEditor
  {
    return new \SCM\Commercial\Mandates\MandateTemplateEditor(\SCM\Commercial\Mandates\MandateSignature::fromConfig($this->config));
  }

  /**
   * Contratos de mandato: vista previa, cargar una versión del historial o guardar el texto en eSignatures.
   * @param array<string,mixed> $data
   */
  private function saveMandateTemplate(array $data): string
  {
    $action = (string) ($data['accion'] ?? '');
    if ($action === 'vista_previa') {
      $type = (string) ($data['tipo'] ?? '');
      if (!isset(\SCM\Commercial\Mandates\MandateSignature::TEMPLATES[$type])) {
        throw new \InvalidArgumentException('Elige la plantilla.');
      }
      $this->lastResult = ['html' => \SCM\Commercial\Mandates\MandateTemplateEditor::preview($type, (string) ($data['markdown'] ?? ''))];
      return 'Vista previa lista.';
    }
    if ($action === 'version') {
      $this->lastResult = ['markdown' => $this->mandateTemplates()->version((string) ($data['id'] ?? ''))];
      return 'Versión cargada en el editor. Revísala y guarda para volver a ella.';
    }
    return $this->mandateTemplates()->save($data, Auth::employeeId(), Auth::user());
  }

  /**
   * Configuración › Material POP: categorías con cuántos productos las usan y la API. Quién recibe la alerta de stock bajo
   * se elige en Notificaciones internas.
   * @return array<string,mixed>
   */
  private function popSettings(): array
  {
    $config = PopConfig::read($this->settings);
    $usage = [];
    $products = $this->db->table('marketing_inventory_products');
    try {
      foreach ($this->db->getResults("SELECT type, COUNT(*) AS total FROM `{$products}` WHERE type IS NOT NULL AND type <> '' GROUP BY type") as $row) {
        $usage[mb_strtolower((string) $row['type'], 'UTF-8')] = ['name' => (string) $row['type'], 'total' => (int) $row['total']];
      }
    } catch (\Throwable) {
      // Sin las tablas del inventario la sección se puede editar igual.
    }
    $listed = array_map(static fn(string $item): string => mb_strtolower($item, 'UTF-8'), $config['categories']);
    $categories = [];
    foreach (PopConfig::categories(array_merge($config['categories'], array_column($usage, 'name'))) as $name) {
      $key = mb_strtolower($name, 'UTF-8');
      $categories[] = ['name' => $name, 'products' => $usage[$key]['total'] ?? 0, 'listed' => in_array($key, $listed, true)];
    }
    $base = rtrim((string) ($this->config['base_url'] ?? (defined('SCM_BASE_URL') ? constant('SCM_BASE_URL') : '')), '/');
    return $config + [
      'api_url' => $base . '/inventory-api.php',
      'category_usage' => $categories,
    ];
  }

  /** Configuración › Respuestas guía: las de la categoría Comercial y los estados para elegir. @return array<string,mixed> */
  private function replyGuideSettings(): array
  {
    $guides = new CommercialReplyGuides($this->db);
    return ['ready' => $guides->ready(), 'rows' => $guides->all(), 'estados' => CommercialStatusCatalog::all()];
  }

  /** La lista completa de respuestas guía comerciales; eliminar exige confirm_delete. @param array<string,mixed> $data */
  private function saveReplyGuides(array $data): string
  {
    // cct_author_id lleva el id_empleado real de quien edita.
    $author = trim(Auth::employeeId()) !== '' ? trim(Auth::employeeId()) : (string) Auth::userId();
    $totals = (new CommercialReplyGuides($this->db))->save(array_values(array_filter((array) ($data['rows'] ?? []), 'is_array')), !empty($data['confirm_delete']), $author);
    $this->lastResult = $totals;
    $parts = [];
    foreach (['added' => 'agregadas', 'updated' => 'actualizadas', 'deleted' => 'eliminadas'] as $key => $label) {
      if ($totals[$key] > 0) $parts[] = $totals[$key] . ' ' . $label;
    }
    return 'Respuestas guía guardadas' . ($parts !== [] ? ': ' . implode(', ', $parts) : ' (sin cambios)') . '.';
  }

  /** Configuración › Plan estratégico: los catálogos completos; eliminar exige confirm_delete. @param array<string,mixed> $data */
  private function savePlanCatalogs(array $data): string
  {
    $author = trim(Auth::employeeId()) !== '' ? trim(Auth::employeeId()) : (string) Auth::userId();
    $totals = (new StrategicPlanRepository($this->db))->saveCatalogs($data, $author);
    $this->lastResult = $totals;
    $parts = [];
    foreach (['added' => 'agregados', 'updated' => 'actualizados', 'deleted' => 'eliminados'] as $key => $label) {
      if ($totals[$key] > 0) $parts[] = $totals[$key] . ' ' . $label;
    }
    return 'Catálogos del plan estratégico guardados' . ($parts !== [] ? ': ' . implode(', ', $parts) : ' (sin cambios)') . '.'
      . ($totals['renamed'] > 0 ? ' ' . $totals['renamed'] . ' registros del plan tomaron el nombre nuevo.' : '');
  }

  /**
   * Plazos de actualización por tipo de negocio, con los valores por defecto si no hay configuración.
   *
   * @return array<string,array{alerta:int,vencido:int}>
   */
  public static function propertyUpdateLimits(?Settings $settings): array
  {
    $stored = [];
    try {
      $raw = $settings ? $settings->get(self::PROPERTY_UPDATE_SETTING, []) : [];
      $stored = is_array($raw) ? $raw : [];
    } catch (\Throwable) {
      $stored = [];
    }
    $limits = [];
    foreach (self::PROPERTY_UPDATE_DEFAULTS as $type => $default) {
      $row = is_array($stored[$type] ?? null) ? $stored[$type] : [];
      $due = max(1, (int) ($row['vencido'] ?? $default['vencido']));
      $warning = max(0, min($due, (int) ($row['alerta'] ?? $default['alerta'])));
      $limits[$type] = ['alerta' => $warning, 'vencido' => $due];
    }
    return $limits;
  }

  /**
   * Variables (los porcentajes en %, como se escriben) y tablas de la calculadora de aseo.
   * @return array{globals:list<array{key:string,label:string,percent:bool,value:float}>,insumos:array<int,mixed>,transporte:array<int,mixed>,tramos:array<int,mixed>}
   */
  private function cleaningSettings(): array
  {
    $config = (new CleaningSettings($this->db))->read();
    $globals = [];
    foreach (CleaningSettings::GLOBALS as $key => [$label, , $percent]) {
      $value = (float) ($config[$key] ?? 0);
      $globals[] = ['key' => $key, 'label' => $label, 'percent' => $percent, 'value' => $percent ? round($value * 100, 4) : $value];
    }
    return ['globals' => $globals, 'insumos' => $config['insumos'], 'transporte' => $config['transporte'], 'tramos' => $config['tramos']];
  }

  /**
   * Cada categoría con su panel (comercial, inmobiliario o ambos). Sin valor guardado, una categoría que el panel comercial
   * no ofrecía se muestra como del inmobiliario y las demás como de los dos.
   * @param array<int,string> $enabled
   * @return array<int,array<string,mixed>>
   */
  private function calendarCategoriesWithPanel(array $enabled): array
  {
    $panels = CalendarCategoryPanels::load($this->db);
    $settings = $this->settings;
    return array_map(static function (array $row) use ($panels, $enabled, $settings): array {
      $id = (string) ($row['id'] ?? '');
      $row['panel'] = $panels[$id] ?? ($enabled === [] || in_array($id, $enabled, true) ? 'ambos' : 'inmobiliario');
      $row['cobro'] = CalendarReportCategories::mode($settings, (int) $id, (string) ($row['nombre'] ?? ''));
      return $row;
    }, $this->calendarCategories());
  }

  /** @return array<int,array<string,mixed>> Vacío si la tabla de categorías no está disponible. */
  private function calendarCategories(): array
  {
    try {
      return (new CalendarStore($this->db))->categoriesWithUsage();
    } catch (\Throwable $exception) {
      error_log('[commercial-calendar] categorías: ' . $exception->getMessage());
      return [];
    }
  }

  /**
   * Crea, edita y elimina categorías. Primero valida todo para no dejar cambios a medias. Una categoría con eventos no se
   * borra: en la otra app eliminarla borraba también sus eventos.
   * @param array<int,mixed> $rows
   * @param array<int,string> $deleted
   * @param array<int,string> $enabled
   * @param array<int,string> $available
   * @return array{0:array<int,string>,1:array<int,string>} Marcadas y disponibles, ya con las nuevas.
   */
  private function saveCategories(array $rows, array $deleted, array $enabled, array $available): array
  {
    $store = new CalendarStore($this->db);
    foreach ($deleted as $id) {
      $category = $store->category((int) $id);
      if ($category !== null && $store->categoryEventCount((int) $id) > 0) {
        throw new \InvalidArgumentException('La categoría "' . (string) $category['nombre'] . '" tiene eventos y no se puede eliminar.');
      }
    }
    $clean = [];
    $names = [];
    // "Notificar a" solo guarda IDs de funcionarios que existen; un ID desconocido no recibiría el correo.
    $known = array_fill_keys(array_map('strval', $this->db->getCol('SELECT `id_empleado` FROM `' . $this->db->table('jet_cct_funcionarios') . "` WHERE `id_empleado` IS NOT NULL AND `id_empleado` <> ''")), true);
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $id = (int) ($row['id'] ?? 0);
      $name = preg_replace('/\s+/u', ' ', trim((string) ($row['nombre'] ?? ''))) ?? '';
      $color = trim((string) ($row['color'] ?? ''));
      if ($name === '' || mb_strlen($name) > 100) {
        throw new \InvalidArgumentException('Cada categoría necesita un nombre de hasta 100 caracteres.');
      }
      if (preg_match('/^#[0-9a-fA-F]{6}$/', $color) !== 1) {
        throw new \InvalidArgumentException('El color de "' . $name . '" no es válido.');
      }
      $key = mb_strtolower($name);
      if (isset($names[$key]) || $store->categoryNameTaken($name, $id)) {
        throw new \InvalidArgumentException('Ya existe una categoría llamada "' . $name . '".');
      }
      $names[$key] = true;
      $notify = null;
      if (is_array($row['notificar'] ?? null)) {
        $notify = array_values(array_unique(array_filter(array_map(static fn($employee): string => trim((string) $employee), $row['notificar']), static fn(string $employee): bool => isset($known[$employee]))));
      }
      // El panel manda: comercial o ambos se usan en el calendario comercial. Sin panel (llamadas anteriores), la casilla.
      $panel = CalendarCategoryPanels::clean($row['panel'] ?? null, !empty($row['comercial']) ? 'ambos' : 'inmobiliario');
      // Cobra transporte (reporte comercial al finalizar): solo del panel comercial; sin el campo, no se toca.
      $charge = array_key_exists('cobro', $row) ? (string) $row['cobro'] : null;
      if ($charge !== null && !in_array($charge, CalendarReportCategories::MODES, true)) {
        throw new \InvalidArgumentException('Elige si "' . $name . '" cobra transporte: No, Sí o Sí, con inmueble.');
      }
      $clean[] = ['id' => $id, 'nombre' => $name, 'color' => $color, 'descripcion' => array_key_exists('descripcion', $row) ? trim((string) $row['descripcion']) : null, 'comercial' => $panel !== 'inmobiliario', 'panel' => $panel, 'notificar' => $notify, 'cobro' => $charge];
    }
    $panels = CalendarCategoryPanels::load($this->db);
    $charges = [];
    foreach ($clean as $row) {
      if ($row['id'] > 0) {
        $store->updateCategory($row['id'], $row['nombre'], $row['color'], $row['descripcion'], $row['notificar']);
        $panels[(string) $row['id']] = $row['panel'];
        if ($row['cobro'] !== null) {
          $charges[$row['id']] = $row['cobro'];
        }
        $enabled = $row['comercial'] ? array_values(array_unique(array_merge($enabled, [(string) $row['id']]))) : array_values(array_diff($enabled, [(string) $row['id']]));
        continue;
      }
      $id = (string) $store->insertCategory($row['nombre'], $row['color'], $row['descripcion'] ?? '', $row['notificar'] ?? []);
      $available[] = $id;
      if ($row['cobro'] !== null) {
        $charges[(int) $id] = $row['cobro'];
      }
      $panels[$id] = $row['panel'];
      if ($row['comercial']) {
        $enabled[] = $id;
      }
    }
    foreach ($deleted as $id) {
      $store->deleteCategory((int) $id);
      unset($panels[(string) $id]);
    }
    if ($charges !== []) {
      CalendarReportCategories::save($this->settings, $charges, Auth::userId());
    }
    if ($clean !== [] || $deleted !== []) {
      // Fila compartida con el panel inmobiliario: allá solo se ofrecen las de inmobiliario y ambos.
      $this->saveSystemValue(CalendarCategoryPanels::SETTING, (string) json_encode((object) $panels));
    }
    return [array_values(array_diff($enabled, $deleted)), array_values(array_diff($available, $deleted))];
  }

  /** @param array<string,mixed> $data */
  private function saveCalendar(array $data): string
  {
    $cargoIds = $this->ids($data['cargo_ids'] ?? []);
    if ($cargoIds === []) {
      throw new \InvalidArgumentException('Selecciona al menos un cargo para el calendario comercial.');
    }
    $categoryIds = $this->ids($data['category_ids'] ?? []);
    $available = $this->ids($data['available_category_ids'] ?? []);
    $calendar = new CommercialCalendarService($this->db, $this->settings, $this->policy, $this->config);
    if (is_array($data['categories'] ?? null) || is_array($data['deleted_category_ids'] ?? null)) {
      [$categoryIds, $available] = $this->saveCategories(is_array($data['categories'] ?? null) ? $data['categories'] : [], $this->ids($data['deleted_category_ids'] ?? []), $categoryIds, $available);
    }
    if (array_key_exists('cita_category_id', $data)) {
      $this->settings->set(CommercialCalendarService::CITA_CATEGORY_SETTING, (int) $data['cita_category_id'], Auth::userId());
    }
    if ($categoryIds !== [] || $available !== []) {
      $calendar->saveCategoryIds($categoryIds, $available);
    }
    $this->settings->set(CommercialCalendarService::CARGOS_SETTING, $cargoIds, Auth::userId());
    $this->settings->refresh();
    return 'Configuración del calendario comercial guardada.';
  }

  /** @param array<string,mixed> $data */
  private function saveSla(array $data): string
  {
    $rules = is_array($data['topics'] ?? null) ? $data['topics'] : [];
    $sla = new CommercialSlaService($this->db);
    $raw = $this->systemValue(CommercialSlaService::CONFIG_KEY);
    $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    $stored = is_array($decoded) && is_array($decoded['topics'] ?? null) ? $decoded['topics'] : [];
    if ($stored === []) {
      // Primera vez: se parte de las reglas vigentes para no perder los temas que usan otras áreas.
      foreach (array_keys(CommercialSlaService::defaultConfig()['topics']) as $topic) {
        $stored[$topic] = $sla->ruleFor($topic);
      }
    }

    foreach (CommercialTicketsRepository::COMMERCIAL_TOPICS as $topic) {
      $rule = is_array($rules[$topic] ?? null) ? $rules[$topic] : null;
      if ($rule === null) {
        continue;
      }
      $due = (int) ($rule['overdue_after'] ?? 0);
      $warning = (int) ($rule['warning_from'] ?? 0);
      if ($due < 1 || $due > 120 || $warning < 0 || $warning > $due) {
        throw new \InvalidArgumentException('Revisa los días de "' . $topic . '": el vencimiento va de 1 a 120 días y la alerta no puede superarlo.');
      }
      // El tema se guarda en todas sus variantes (con y sin tilde) para que el cálculo use la nueva regla.
      $updated = false;
      foreach (array_keys($stored) as $existing) {
        if ($sla->topicKey((string) $existing) === $sla->topicKey($topic)) {
          $stored[$existing] = ['warning_from' => $warning, 'overdue_after' => $due];
          $updated = true;
        }
      }
      if (!$updated) {
        $stored[$topic] = ['warning_from' => $warning, 'overdue_after' => $due];
      }
    }

    $this->saveSystemValue(CommercialSlaService::CONFIG_KEY, (string) json_encode(['version' => 1, 'topics' => $stored], JSON_UNESCAPED_UNICODE));
    return 'Tiempos de atención de tareas guardados.';
  }

  /** @param array<string,mixed> $data */
  private function saveSigns(array $data): string
  {
    // Quién cobra cada retoque a "Valor pagado por aviso"; a los demás el retoque no les genera reporte de pago.
    if (is_array($data['per_sign'] ?? null)) {
      $active = array_column((new CommercialInternalNotifications($this->db, $this->settings))->employees(), 'id');
      $ids = array_values(array_unique(array_filter(array_map(static fn($id): string => trim((string) $id), $data['per_sign']), static fn(string $id): bool => $id !== '')));
      foreach ($ids as $id) {
        if (!in_array($id, $active, true)) {
          throw new \InvalidArgumentException('Uno de los funcionarios que cobran por aviso ya no está activo. Recarga la configuración.');
        }
      }
      $this->saveSystemValue(CommercialSignService::PER_SIGN_SETTING, implode(',', $ids));
    }
    $values = is_array($data['values'] ?? null) ? $data['values'] : [];
    $clean = [];
    foreach (self::SIGN_KEYS as $key => [$label, , $min, $max]) {
      if (!array_key_exists($key, $values)) {
        continue;
      }
      $raw = str_replace(',', '.', trim((string) $values[$key]));
      if (!is_numeric($raw) || (float) $raw < $min || (float) $raw > $max) {
        throw new \InvalidArgumentException('"' . $label . '" debe estar entre ' . $min . ' y ' . $max . '.');
      }
      $clean[$key] = $key === 'factor_prestacional' ? (string) round((float) $raw, 4) : (string) (int) round((float) $raw);
    }
    foreach ($clean as $key => $value) {
      $this->saveSystemValue($key, $value);
    }
    return 'Plazos y valores de avisos guardados.';
  }

  /** @return array{catalog:array<string,mixed>,employees:list<array<string,string>>,events:array<string,list<string>>} */
  private function internalNotifications(): array
  {
    $internal = new CommercialInternalNotifications($this->db, $this->settings);
    return ['catalog' => CommercialInternalNotifications::CATALOG, 'employees' => $internal->employees(), 'events' => $internal->settings(), 'channels' => $internal->channels()];
  }

  private function savePropertyUpdates(array $data): string
  {
    $limits = is_array($data['limits'] ?? null) ? $data['limits'] : [];
    $clean = [];
    $labels = ['arriendo' => 'Arriendo', 'venta' => 'Venta', 'arriendo_venta' => 'Arriendo y venta'];
    foreach (self::PROPERTY_UPDATE_DEFAULTS as $type => $default) {
      $row = is_array($limits[$type] ?? null) ? $limits[$type] : $default;
      $due = (int) ($row['vencido'] ?? 0);
      $warning = (int) ($row['alerta'] ?? 0);
      if ($due < 1 || $due > 730 || $warning < 0 || $warning > $due) {
        throw new \InvalidArgumentException('Revisa los días de ' . $labels[$type] . ': el vencimiento va de 1 a 730 días y la alerta no puede superarlo.');
      }
      $clean[$type] = ['alerta' => $warning, 'vencido' => $due];
    }
    $review = $data['revision'] ?? null;
    $max = \SCM\Commercial\OwnerNotices\OwnerReportReviews::MAX_DAYS;
    if ($review !== null && (!is_numeric($review) || (int) $review < 1 || (int) $review > $max)) throw new \InvalidArgumentException('Los días para revisar el inmueble después del informe van de 1 a ' . $max . '.');
    $this->settings->set(self::PROPERTY_UPDATE_SETTING, $clean, Auth::userId());
    if ($review !== null) $this->settings->set(\SCM\Commercial\OwnerNotices\OwnerReportReviews::SETTING, (int) $review, Auth::userId());
    $this->settings->refresh();
    return 'Plazos de actualización de inmuebles guardados.';
  }

  /** @param array<string,mixed> $data */
  private function saveHighlights(array $data): string
  {
    $values = is_array($data['portals'] ?? null) ? $data['portals'] : [];
    foreach (array_keys(CommercialPropertiesRepository::PORTALS) as $key) {
      if (!array_key_exists($key, $values)) {
        continue;
      }
      $value = (int) $values[$key];
      if ($value < 0 || $value > 10000) {
        throw new \InvalidArgumentException('Los cupos de destacados deben estar entre 0 y 10000.');
      }
      $this->saveSystemValue($key, (string) $value);
    }
    return 'Cupos de destacados guardados.';
  }

  /** Imagen del video (marco de la portada o cierre, Configuración › Promoción › Videos de inmuebles): se guarda al subirla y queda al pulsar Guardar. */
  public function storeVideoClosing(): string
  {
    $this->authorizePromotion('video', true);
    return CommercialPropertyVideoService::storeUpload(\SCM\Support\StoredFileService::fromRuntime());
  }

  private function videoService(): CommercialPropertyVideoService
  {
    return new CommercialPropertyVideoService($this->db, $this->settings);
  }

  /** Guarda la imagen subida como banner: la reduce el almacenamiento del panel y queda con enlace firmado. */
  public function saveBannerUpload(PopFiles $files): string
  {
    $this->authorizePromotion('banner_revista', true);
    $urls = $files->store('banner_image', 1);
    if ($urls === []) {
      throw new \InvalidArgumentException('Elige la imagen del banner.');
    }
    $this->saveBanner($urls[0]);
    return $urls[0];
  }

  /**
   * Imagen del acta de hasta pronto: se sube al elegirla y queda en uso al pulsar Guardar (fila `acta_hasta_pronto`). La
   * usa el panel inmobiliario en los correos del acta de recibo al arrendatario y al propietario.
   */
  public function storeFarewellUpload(PopFiles $files): string
  {
    $this->authorizePromotion('banner_revista', true);
    $urls = $files->store('hasta_pronto_image', 1);
    if ($urls === []) {
      throw new \InvalidArgumentException('Elige la imagen del acta de hasta pronto.');
    }
    return $urls[0];
  }

  /** La misma fila `banner` que usaba dashboard-marketing; `imagen` guarda la misma dirección, como allá. */
  private function saveBanner(string $url): void
  {
    $this->saveSystemValue('banner', $url);
    $table = $this->db->table('jet_cct_confi_sistema');
    $image = $this->existingColumns($table, ['imagen' => $url]);
    if ($image !== []) {
      $this->db->update($table, $image, ['funcion' => 'banner']);
    }
  }

  private function mergeCampaign(string $from, string $to): string
  {
    $secret = defined('SCM_APP_SECRET') ? (string) constant('SCM_APP_SECRET') : '';
    try {
      $result = (new TrackerRollup($this->db, $this->settings, new VisitorHasher($secret)))->mergeCampaign($from, $to);
    } catch (TrackerRollupBusy) {
      throw new \InvalidArgumentException('Los resúmenes se están actualizando. Intenta de nuevo en unos minutos.');
    }
    return number_format($result['updated'], 0, ',', '.') . ' visitas pasaron de "' . $result['from'] . '" a "' . $result['to'] . '".';
  }

  /**
   * Datos de Promoción › Videos de inmuebles o Banner y revista, para su subpestaña y para Configuración.
   * @return array<string,mixed>
   */
  public function promotionSection(string $section): array
  {
    $this->authorizePromotion($section, false);
    if ($section === 'video') {
      $video = $this->videoService();
      return $video->closings() + ['portada' => $video->cover(), 'types' => $video->types()];
    }
    return ['banner' => (string) $this->systemValue('banner'), 'link_revista' => (string) $this->systemValue('link_revista'), 'acta_hasta_pronto' => (string) $this->systemValue('acta_hasta_pronto')];
  }

  /** Puede guardar la sección de Promoción: administradores, o quien entra a su subpestaña y tiene su acción. */
  public function canEditPromotion(string $section): bool
  {
    [$sub, $action] = self::PROMOTION_SECTIONS[$section] ?? ['', ''];
    if ($sub === '') return false;
    return $this->policy->canManage() || ($this->policy->canView('promocion') && $this->policy->canSubview('promocion', $sub) && $this->policy->canAct($action));
  }

  private function authorizePromotion(string $section, bool $write): void
  {
    [$sub] = self::PROMOTION_SECTIONS[$section] ?? [''];
    $allowed = $write ? $this->canEditPromotion($section) : ($sub !== '' && ($this->policy->canManage() || ($this->policy->canView('promocion') && $this->policy->canSubview('promocion', $sub))));
    if (!$allowed) {
      throw new \RuntimeException($write ? 'No tienes permiso para cambiar este diseño de Promoción.' : 'No tienes permiso para entrar a esta sección de Promoción.');
    }
  }

  /** @param array<string,mixed> $data */
  private function saveBannerSection(array $data): string
  {
    foreach (['banner_url' => 'La imagen del banner', 'link_revista' => 'El link de la revista', 'acta_hasta_pronto' => 'La imagen del acta de hasta pronto'] as $key => $label) {
      $url = trim((string) ($data[$key] ?? ''));
      if ($url !== '' && (filter_var($url, FILTER_VALIDATE_URL) === false || !str_starts_with(strtolower($url), 'https://'))) {
        throw new \InvalidArgumentException($label . ' debe ser una dirección https válida.');
      }
    }
    if (trim((string) ($data['banner_url'] ?? '')) !== '') {
      $this->saveBanner(trim((string) $data['banner_url']));
    }
    $this->saveSystemValue('link_revista', trim((string) ($data['link_revista'] ?? '')));
    if (array_key_exists('acta_hasta_pronto', $data)) {
      $this->saveSystemValue('acta_hasta_pronto', trim((string) $data['acta_hasta_pronto']));
    }
    return 'Banner, link de la revista y acta de hasta pronto guardados.';
  }

  private function authorize(): void
  {
    if (!$this->policy->canManage()) {
      throw new \RuntimeException('No tienes permiso para cambiar la configuración del panel comercial.');
    }
  }

  /** @return string|null */
  private function systemValue(string $key)
  {
    $table = $this->db->table('jet_cct_confi_sistema');
    $value = $this->db->getVar("SELECT `valor` FROM `{$table}` WHERE `funcion` = ? ORDER BY `_ID` DESC LIMIT 1", [$key]);
    return $value === null ? null : (string) $value;
  }

  /** Actualiza la fila más reciente de la función o la crea; registra al funcionario que hizo el cambio. */
  private function saveSystemValue(string $key, string $value): void
  {
    $table = $this->db->table('jet_cct_confi_sistema');
    $now = date('Y-m-d H:i:s');
    $author = trim(Auth::employeeId()) !== '' ? trim(Auth::employeeId()) : (string) Auth::userId();
    $id = (int) ($this->db->getVar("SELECT `_ID` FROM `{$table}` WHERE `funcion` = ? ORDER BY `_ID` DESC LIMIT 1", [$key]) ?? 0);
    $data = $this->existingColumns($table, ['valor' => $value, 'cct_modified' => $now, 'cct_author_id' => $author]);
    if ($id > 0) {
      $this->db->update($table, $data, ['_ID' => $id]);
      return;
    }
    $this->db->insert($table, $this->existingColumns($table, [
      'funcion' => $key,
      'valor' => $value,
      'cct_status' => 'publish',
      'cct_created' => $now,
      'cct_modified' => $now,
      'cct_author_id' => $author,
    ]));
  }

  /** @param array<string,mixed> $data @return array<string,mixed> */
  private function existingColumns(string $table, array $data): array
  {
    return array_filter($data, fn(string $column): bool => in_array($column, ['funcion', 'valor'], true) || $this->schema->columnExists($table, $column), ARRAY_FILTER_USE_KEY);
  }

  /** @param mixed $raw @return array<int,string> */
  private function ids($raw): array
  {
    if (is_string($raw)) {
      $decoded = json_decode($raw, true);
      $raw = is_array($decoded) ? $decoded : explode(',', $raw);
    }
    if (!is_array($raw)) {
      return [];
    }
    return array_values(array_unique(array_filter(array_map(
      static fn($id): string => preg_replace('/[^0-9]/', '', (string) $id) ?? '',
      $raw
    ), static fn(string $id): bool => $id !== '')));
  }
}
