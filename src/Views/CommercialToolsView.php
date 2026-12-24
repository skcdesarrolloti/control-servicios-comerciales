<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\MarketSamples\MarketSamples;
use SCM\Commercial\CommercialNetIncomeSimulator;
use SCM\Commercial\CommercialOwnerPreapprovalService;
use SCM\Commercial\Medios\MedioCatalog;
use SCM\Commercial\Medios\MedioSeed;
use SCM\Commercial\Tools\CleaningCalculator;
use SCM\Commercial\Tools\CleaningSettings;
use SCM\Commercial\Tools\UtmCatalog;
use SCM\Commercial\Tools\UtmLinkBuilder;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Herramientas del panel comercial: simulador de ingreso neto del propietario con su crédito preaprobado (y PDF para el
 * propietario), calculadora de ganancia ocasional, las calculadoras de mercado y de aseo del panel inmobiliario
 * (commercial-calculators.js; el servidor filtra inmuebles, calcula el aseo y genera sus PDF) y el Generador UTM de
 * dashboard-marketing (commercial-utm.js) y el Plan estratégico (StrategicPlanView). Los cálculos en pantalla se hacen en el navegador
 * (commercial-tools.js); el servidor busca contratos, recalcula y genera el PDF (CommercialOwnerPreapprovalPdf).
 */
final class CommercialToolsView
{
  public const DISCLAIMER = 'Valores de referencia sujetos a las políticas de crédito y a los términos y condiciones de SKC SuCasa Inmobiliaria. No constituyen una aprobación ni un compromiso de desembolso: el crédito queda sujeto a estudio, verificación y aprobación.';
  /** UVT vigente por defecto en la calculadora de ganancia ocasional; el consultor la puede cambiar. */
  public const UVT = 52374;
  /** Íconos de las necesidades que resuelve el crédito preaprobado (CommercialOwnerPreapprovalService::USES). */
  private const USE_ICONS = ['servicios' => 'water_drop', 'administracion' => 'apartment', 'reparaciones' => 'construction', 'otros' => 'payments'];

  /** Grados de dificultad de la calculadora de aseo: nombre y criterio (guía del plugin original). */
  private const CLEANING_LEVELS = [
    0 => ['Muy bajo', 'Limpieza de mantenimiento, superficies lisas.'],
    1 => ['Bajo', 'Polvo y uso normal, poca acumulación.'],
    2 => ['Medio', 'Suciedad moderada, niños, grasa de cocina.'],
    3 => ['Medio alto', 'Acumulación visible en cocina y baños.'],
    4 => ['Alto', 'Suciedad fuerte o post-obra · requiere visita técnica.'],
    5 => ['Muy alto', 'Abandono prolongado; insumos ×1,5 · requiere visita técnica.'],
    6 => ['Extremo', 'Riesgo biológico; insumos ×1,5 · requiere visita y acta.'],
  ];

  /**
   * Datos que necesitan las calculadoras de mercado y aseo según el permiso del cargo, y para el Generador UTM las campañas
   * del catálogo y los medios activos de la lista única (nombre y slug); el Plan estratégico, sus opciones e indicadores.
   * @return array{market_admin:bool,market_samples:bool,cleaning_internal:bool,cleaning_config:array<string,mixed>,utm_catalog:array<string,mixed>,utm_medios:list<array{label:string,value:string}>,plan:array<string,mixed>,rentability:array<string,mixed>,property_map:array<string,mixed>,intelligence:list<string>}
   */
  /** @param array<string,mixed> $input Filtros de la petición (Inteligencia inmobiliaria). */
  public static function context(string $tool, CommercialAccessPolicy $policy, Database $db, ?Settings $settings = null, array $input = []): array
  {
    return [
      'rentability' => $tool === 'calculadora_rentabilidad' && $policy->canSubview('herramientas', 'calculadora_rentabilidad') ? CommercialRentabilityView::context($policy, $db, $settings, $input) : [],
      'market_admin' => $policy->canAct('mercado_vista_completa'),
      // Muestras de otras inmobiliarias, en prueba (Configuración › Seguimiento y calidad › Activación).
      'market_samples' => $tool === 'calculadora_mercado' && $settings instanceof Settings && MarketSamples::enabledFor($settings, Auth::employeeId()),
      'cleaning_internal' => $policy->canAct('aseo_vista_interna'),
      'cleaning_config' => $tool === 'calculadora_aseo' ? (new CleaningSettings($db))->read() : [],
      'utm_catalog' => $tool === 'generador_utm' && $settings instanceof Settings ? UtmCatalog::withCampaigns($db, $settings) : [],
      'utm_medios' => $tool === 'generador_utm' && $settings instanceof Settings ? (new MedioCatalog($db, $settings))->utmOptions() : [],
      'intelligence' => $tool === 'inteligencia_inmobiliaria' ? CommercialRentabilityView::sections($policy) : [],
      'property_map' => $tool === 'mapa_barrios' && $policy->canSubview('herramientas', 'mapa_barrios') ? CommercialPropertyMapView::context($policy, $db, $settings, $input) : [],
      'plan' => $tool === 'plan_estrategico' && $policy->canSubview('herramientas', 'plan_estrategico') ? StrategicPlanView::context($policy, $db) : [],
    ];
  }

  /** @param array{market_admin?:bool,market_samples?:bool,cleaning_internal?:bool,cleaning_config?:array<string,mixed>,utm_catalog?:array<string,mixed>,utm_medios?:list<array{label:string,value:string}>,plan?:array<string,mixed>,rentability?:array<string,mixed>,property_map?:array<string,mixed>,intelligence?:list<string>} $context */
  public static function render(string $tool, ?CommercialOwnerPreapprovalService $service, string $baseUrl, array $context = []): string
  {
    if ($tool === 'ganancia_ocasional') return self::occasionalGain();
    if ($tool === 'calculadora_mercado') return self::market(!empty($context['market_admin']), !empty($context['market_samples']));
    if ($tool === 'calculadora_aseo') return self::cleaning(!empty($context['cleaning_internal']), $context['cleaning_config'] ?? []);
    if ($tool === 'generador_utm') return self::utm($context['utm_catalog'] ?? [], $context['utm_medios'] ?? []);
    if ($tool === 'plan_estrategico') return StrategicPlanView::render($context['plan'] ?? [], $baseUrl);
    // Inteligencia inmobiliaria: página de entrada con una tarjeta por herramienta (sin ninguna, no se dibuja).
    if ($tool === 'inteligencia_inmobiliaria') return ($context['intelligence'] ?? []) === [] ? '' : CommercialRentabilityView::hub($context['intelligence'], $baseUrl);
    if ($tool === 'calculadora_rentabilidad') return CommercialRentabilityView::render($context['rentability'] ?? [], $baseUrl);
    // Sin la pestaña no hay contexto: no se dibuja nada ni se envían los inmuebles.
    if ($tool === 'mapa_barrios') return ($context['property_map'] ?? []) === [] ? '' : CommercialPropertyMapView::render($context['property_map'], $baseUrl);
    return $service instanceof CommercialOwnerPreapprovalService ? self::netIncome($service) : '';
  }

  private static function e($value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  /** Encabezado común sin fondo: etiqueta, título y descripción. */
  private static function hero(string $icon, string $title, string $text, string $aside = ''): string
  {
    return '<header class="ctl-hero"><div class="ctl-hero__text"><span class="ctl-eyebrow"><span class="material-symbols-outlined" aria-hidden="true">' . self::e($icon) . '</span>Herramientas</span><h1>' . self::e($title) . '</h1><p>' . $text . '</p>' . $aside . '</div></header>';
  }

  /** Campo de dinero con su unidad visible (/ mes, 12 meses) y, si aplica, la aclaración debajo. */
  private static function moneyField(string $field, string $label, string $unit, string $note = '', string $attribute = 'data-pre-field', string $class = ''): string
  {
    return '<label class="ctl-field' . ($class !== '' ? ' ' . $class : '') . '"><span class="ctl-label">' . self::e($label) . '</span><span class="ctl-input"><input ' . $attribute . '="' . self::e($field) . '" data-tool-money inputmode="numeric" autocomplete="off" placeholder="$0">' . ($unit !== '' ? '<em>' . self::e($unit) . '</em>' : '') . '</span>'
      . ($note !== '' ? '<small class="ctl-note">' . self::e($note) . '</small>' : '') . '</label>';
  }

  private static function selectField(string $field, string $label, string $options, string $row = ''): string
  {
    return '<label class="ctl-field"' . ($row !== '' ? ' data-pre-sim-row="' . self::e($row) . '"' : '') . '><span class="ctl-label">' . self::e($label) . '</span><span class="ctl-input"><select data-pre-sim="' . self::e($field) . '">' . $options . '</select></span></label>';
  }

  private static function switchField(string $field, string $label, bool $checked = false, string $row = ''): string
  {
    return '<label class="ctl-switch"' . ($row !== '' ? ' data-pre-sim-row="' . self::e($row) . '"' : '') . '><input type="checkbox" data-pre-sim="' . self::e($field) . '"' . ($checked ? ' checked' : '') . '><span aria-hidden="true"></span>' . self::e($label) . '</label>';
  }

  private static function netIncome(CommercialOwnerPreapprovalService $service): string
  {
    $settings = $service->settings();
    $rates = $service->rates();
    $credit = $service->creditRate();
    $creditRate = CommercialOwnerPreapprovalService::percent($credit['monthly']) . ' mensual';
    $creditNote = ($credit['capped'] ? 'Tope de usura: ' : 'Equivale a ' . CommercialOwnerPreapprovalService::percent($credit['annual']) . ' E.A.; usura ') . CommercialOwnerPreapprovalService::percent($credit['usury_annual']) . ' E.A. · actualizada el ' . date('d/m/Y', (int) strtotime($credit['updated_at']));
    $months = (int) $settings['income_months'];
    $e = static fn($value): string => self::e($value);
    $rateText = rtrim(rtrim(number_format((float) $rates['comision'], 4, ',', ''), '0'), ',');
    $modalities = '';
    $modalityLabels = ['defecto' => 'Con aseguradora (El Libertador, Sura, Zurich…)', 'berkley' => 'Póliza Berkley', 'mundial' => 'Póliza Seguros Mundial'];
    foreach (array_keys(CommercialNetIncomeSimulator::MODALITIES) as $key) $modalities .= '<option value="' . $e($key) . '">' . $e($modalityLabels[$key]) . '</option>';
    $insurers = '';
    foreach (array_keys($rates['aseguradoras']) as $name) $insurers .= '<option value="' . $e($name) . '">' . $e($name) . '</option>';
    $installments = '';
    for ($i = 1; $i <= 12; $i++) $installments .= '<option value="' . $i . '">' . ($i === 1 ? '1 pago (contado)' : $i . ' cuotas') . '</option>';
    $durations = '';
    foreach ([6, 12, 18, 24, 36, 48, 60] as $value) $durations .= '<option value="' . $value . '"' . ($value === 12 ? ' selected' : '') . '>' . $value . ' meses</option>';
    ob_start(); ?>
    <section class="ctl" data-commercial-tool="simulador_ingreso_neto" data-min-months="<?php echo CommercialOwnerPreapprovalService::MIN_CONTRACT_MONTHS; ?>" data-min-deduction="<?php echo $e((string) $settings['no_mandate_deduction']); ?>" data-income-months="<?php echo $months; ?>" data-term-margin="<?php echo (int) $settings['term_margin_months']; ?>" data-credit-rate="<?php echo $e($creditRate); ?>" data-rates="<?php echo $e(json_encode($rates, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)); ?>">
      <?php echo self::hero('savings', 'Simulador de ingreso neto del propietario', 'Calcula cuánto le queda al propietario cada mes después de la comisión, la garantía y los seguros, con las tarifas vigentes de SuCasa. Con ese ingreso accede a un <strong>crédito preaprobado</strong> para ponerse al día con servicios públicos, administración o reparaciones.'); ?>
      <div class="ctl-layout">
        <div class="ctl-main">
          <section class="ctl-card">
            <div class="ctl-card__head"><span class="ctl-step">1</span><div><h2>Propietario</h2><p>Si ya tiene contratos con SuCasa, búscalo por cédula o NIT y se cargan sus inmuebles. Si aún no está registrado, escribe sus datos y simula sus inmuebles.</p></div></div>
            <div class="ctl-segment" role="group" aria-label="Tipo de propietario">
              <button type="button" data-pre-mode="registrado" aria-pressed="true"><span class="material-symbols-outlined" aria-hidden="true">person_search</span>Registrado en SuCasa</button>
              <button type="button" data-pre-mode="manual" aria-pressed="false"><span class="material-symbols-outlined" aria-hidden="true">person_add</span>Aún no registrado</button>
            </div>
            <div class="ctl-search" data-pre-search>
              <label class="ctl-field"><span class="ctl-label">Cédula o NIT del propietario</span><span class="ctl-input"><input data-pre-document inputmode="numeric" maxlength="24" autocomplete="off" placeholder="Ej. 1143415938"></span></label>
              <button type="button" class="ctl-secondary" data-pre-search-button><span class="material-symbols-outlined" aria-hidden="true">search</span>Buscar</button>
            </div>
            <p class="ctl-status" data-pre-status role="status" aria-live="polite"></p>
            <div class="ctl-grid ctl-owner">
              <label class="ctl-field"><span class="ctl-label">Nombre completo <b class="ctl-required" aria-hidden="true">*</b></span><span class="ctl-input"><input data-pre-owner="name" maxlength="120" autocomplete="off" required placeholder="Nombre del propietario"></span></label>
              <label class="ctl-field"><span class="ctl-label">Cédula o NIT <b class="ctl-required" aria-hidden="true">*</b></span><span class="ctl-input"><input data-pre-owner="document" maxlength="24" autocomplete="off" required placeholder="Documento"></span></label>
              <label class="ctl-field"><span class="ctl-label">Celular <b class="ctl-required" aria-hidden="true">*</b></span><span class="ctl-input"><input data-pre-owner="phone" maxlength="20" inputmode="tel" autocomplete="off" required placeholder="Ej. 3145106244"></span></label>
              <label class="ctl-field"><span class="ctl-label">Correo <b class="ctl-required" aria-hidden="true">*</b></span><span class="ctl-input"><input type="email" data-pre-owner="email" maxlength="120" inputmode="email" autocomplete="off" required placeholder="correo@ejemplo.com"></span></label>
            </div>
            <p class="ctl-alert" data-pre-credits hidden></p>
          </section>

          <section class="ctl-card">
            <div class="ctl-card__head"><span class="ctl-step">2</span><div><h2>Ingreso neto por inmueble</h2><p>Simula cada inmueble con las tarifas de SuCasa (comisión sobre canon + administración con IVA, garantía con una aseguradora o con póliza Berkley o Seguros Mundial, y seguro de servicios públicos). Los contratos de un propietario registrado llegan con su canon, la comisión de su mandato y sus coberturas. La póliza se descuenta solo en los meses de sus cuotas (1 pago en el mes 1, 2 cuotas en los meses 1 y 2…) y el ingreso neto mensual es el promedio de 12 meses.</p></div></div>
            <div class="ctl-sources" data-pre-sources>
              <div class="ctl-empty" data-pre-empty><span class="material-symbols-outlined" aria-hidden="true">home_work</span><p>Busca al propietario para cargar sus contratos vigentes, o agrega un inmueble para simularlo.</p></div>
            </div>
            <button type="button" class="ctl-add" data-pre-add><span class="material-symbols-outlined" aria-hidden="true">add</span>Agregar inmueble</button>
          </section>

          <section class="ctl-card">
            <div class="ctl-card__head"><span class="ctl-step">3</span><div><h2>Lo que puede resolver con su crédito preaprobado</h2><p>Pregúntale al propietario si tiene algo pendiente con su inmueble. Si dice que sí, escribe cuánto necesita: así ve que su crédito lo cubre sin sacar dinero de su bolsillo, y aparece en el PDF.</p></div></div>
            <p class="ctl-question">¿El propietario necesita ponerse al día con servicios públicos, administración, reparaciones u otro gasto del inmueble?</p>
            <div class="ctl-segment" role="group" aria-label="El propietario necesita algo">
              <button type="button" data-pre-needs="si" aria-pressed="false"><span class="material-symbols-outlined" aria-hidden="true">check_circle</span>Sí, necesita</button>
              <button type="button" data-pre-needs="no" aria-pressed="true"><span class="material-symbols-outlined" aria-hidden="true">block</span>No por ahora</button>
            </div>
            <div data-pre-needs-panel hidden>
            <div class="ctl-uses">
              <?php foreach (CommercialOwnerPreapprovalService::USES as $key => [$label, $text]): ?>
              <label class="ctl-use">
                <span class="ctl-use__icon material-symbols-outlined" aria-hidden="true"><?php echo $e(self::USE_ICONS[$key]); ?></span>
                <span class="ctl-use__text"><strong><?php echo $e($label); ?></strong><small><?php echo $e($text); ?></small></span>
                <span class="ctl-input"><input data-pre-use="<?php echo $e($key); ?>" data-tool-money inputmode="numeric" autocomplete="off" placeholder="$0" aria-label="<?php echo $e($label); ?>"></span>
              </label>
              <?php endforeach; ?>
            </div>
            <p class="ctl-uses__summary" data-pre-uses-summary data-state="empty">Escribe cuánto necesita para cada cosa y muéstrale que su crédito preaprobado lo cubre.</p>
            </div>
            <label class="ctl-field ctl-notes"><span class="ctl-label">Observaciones para el propietario</span><textarea data-pre-notes rows="3" maxlength="600" placeholder="Opcional. Ej.: el crédito se descuenta en cuotas de su canon mensual."></textarea></label>
          </section>
        </div>

        <aside class="ctl-summary" aria-live="polite">
          <div class="ctl-summary__top">
            <span class="ctl-summary__label">Ingreso neto mensual del propietario</span>
            <strong class="ctl-summary__amount" data-pre-net>$0</strong>
            <span class="ctl-summary__formula" data-pre-formula>Canon $0 − descuentos $0 / mes</span>
          </div>
          <div class="ctl-credit">
            <span class="ctl-credit__label"><span class="material-symbols-outlined" aria-hidden="true">verified</span>Crédito preaprobado hasta</span>
            <strong class="ctl-credit__amount" data-pre-total>$0</strong>
            <span class="ctl-credit__formula">Para servicios, administración y reparaciones.</span>
          </div>
          <dl class="ctl-summary__rows">
            <div><dt>Inmuebles</dt><dd data-pre-count>0</dd></div>
            <div><dt>Canon mensual</dt><dd data-pre-gross>$0</dd></div>
            <div><dt>Descuentos promedio / mes</dt><dd data-pre-deductions>$0</dd></div>
            <div><dt>Plazo máximo estimado</dt><dd data-pre-term>Según vigencia</dd></div>
            <div class="ctl-summary__rate"><dt>Tasa de interés estimada<small><?php echo $e($creditNote); ?></small></dt><dd data-pre-rate><?php echo $e($creditRate); ?></dd></div>
          </dl>
          <p class="ctl-error" data-pre-error role="alert" hidden></p>
          <button type="button" class="ctl-primary" data-pre-pdf><span class="material-symbols-outlined" aria-hidden="true">preview</span>Ver PDF para el propietario</button>
          <button type="button" class="ctl-secondary ctl-wide" data-pre-copy><span class="material-symbols-outlined" aria-hidden="true">content_copy</span><span data-pre-copy-label>Copiar mensaje para WhatsApp</span></button>
          <p class="ctl-fineprint"><?php echo $e(self::DISCLAIMER); ?></p>
        </aside>
      </div>

      <dialog class="ctl-dialog ctl-dialog--pdf" data-pre-viewer aria-labelledby="pre-viewer-title">
        <header><h2 id="pre-viewer-title"><span class="material-symbols-outlined" aria-hidden="true">picture_as_pdf</span>Vista previa del PDF</h2><button type="button" class="ctl-icon" data-pre-viewer-close aria-label="Cerrar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></header>
        <iframe class="ctl-pdf-frame" data-pre-viewer-frame title="Vista previa del PDF para el propietario"></iframe>
        <footer><button type="button" class="ctl-secondary" data-pre-viewer-close>Cerrar</button><button type="button" class="ctl-primary" data-pre-download><span class="material-symbols-outlined" aria-hidden="true">download</span>Descargar PDF</button></footer>
      </dialog>

      <template data-pre-source-template>
        <article class="ctl-source" data-pre-source>
          <header class="ctl-source__head">
            <div><strong data-pre-source-title>Inmueble</strong><span data-pre-source-meta></span></div>
            <button type="button" class="ctl-icon" data-pre-remove aria-label="Quitar inmueble" title="Quitar inmueble"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>
          </header>
          <div class="ctl-source__body">
            <div class="ctl-grid">
              <?php echo self::moneyField('canon', 'Canon mensual', '/ mes'); ?>
              <label class="ctl-field"><span class="ctl-label">Duración del contrato</span><span class="ctl-input"><select data-pre-field="duracion"><?php echo $durations; ?></select></span><small class="ctl-note">Define el plazo máximo del crédito. Mínimo <?php echo CommercialOwnerPreapprovalService::MIN_CONTRACT_MONTHS; ?> meses.</small></label>
            </div>
            <div class="ctl-grid">
              <?php echo self::moneyField('administracion', 'Administración', '/ mes', 'La comisión y la garantía se calculan sobre canon + administración.', 'data-pre-sim'); ?>
              <label class="ctl-field"><span class="ctl-label">Tasa de comisión</span><span class="ctl-input"><input data-pre-sim="tasa" inputmode="decimal" maxlength="8" autocomplete="off" value="<?php echo $e($rateText); ?>"><em>% + IVA</em></span></label>
              <?php echo self::selectField('modalidad', 'Tipo de garantía', $modalities); ?>
              <?php echo self::selectField('aseguradora', 'Aseguradora', $insurers, 'defecto'); ?>
              <div class="ctl-switches ctl-full">
                <?php echo self::switchField('garantia', 'Aplicar garantía inmobiliaria', true, 'defecto'); ?>
                <?php echo self::switchField('servicios', 'Incluir seguro de servicios públicos'); ?>
                <?php echo self::switchField('iva', 'El canon lleva IVA'); ?>
              </div>
              <?php echo str_replace('<label class="ctl-field"', '<label class="ctl-field" data-pre-sim-row="valor"', self::moneyField('valor', 'Valor asegurado de servicios', '', '', 'data-pre-sim')); ?>
              <?php echo self::selectField('cuotas', 'Forma de pago del seguro', $installments, 'cuotas'); ?>
              <p class="ctl-note ctl-full ctl-rates" data-pre-sim-rates></p>
            </div>
            <div class="ctl-grid">
              <?php echo self::moneyField('otros', 'Otros descuentos', '/ mes'); ?>
            </div>
            <dl class="ctl-breakdown" data-pre-breakdown></dl>
            <p class="ctl-note ctl-rates" data-pre-source-policy hidden></p>
            <p class="ctl-alert" data-pre-source-warning hidden></p>
            <details class="ctl-months" data-pre-months hidden open>
              <summary><span class="material-symbols-outlined" aria-hidden="true">calendar_month</span>Lo que recibe mes a mes</summary>
              <div data-pre-months-table></div>
            </details>
          </div>
          <footer class="ctl-source__foot">
            <span>Ingreso neto mensual<small data-pre-source-detail></small></span>
            <strong data-pre-source-net>$0</strong>
          </footer>
        </article>
      </template>
    </section>
    <?php return (string) ob_get_clean();
  }

  private static function occasionalGain(): string
  {
    $uvt = self::UVT;
    $money = static fn(float $value): string => '$' . number_format($value, 0, ',', '.');
    $field = static fn(string $id, string $label, string $control, string $note = '', bool $full = false): string => '<label class="ctl-field' . ($full ? ' ctl-full' : '') . '" for="' . $id . '"><span class="ctl-label">' . self::e($label) . '</span>' . $control . ($note !== '' ? '<small class="ctl-note">' . $note . '</small>' : '') . '</label>';
    $moneyInput = static fn(string $id, string $placeholder = '$0'): string => '<span class="ctl-input"><input id="' . $id . '" data-go-field="' . $id . '" data-tool-money inputmode="numeric" autocomplete="off" placeholder="' . self::e($placeholder) . '"></span>';
    $switch = static fn(string $id, string $label): string => '<label class="ctl-switch"><input type="checkbox" data-go-field="' . $id . '"><span aria-hidden="true"></span>' . self::e($label) . '</label>';
    ob_start(); ?>
    <section class="ctl" data-commercial-tool="ganancia_ocasional">
      <?php echo self::hero('calculate', 'Calculadora de ganancia ocasional', 'Estima el impuesto por la venta de un inmueble en Colombia: ganancia ocasional (15 %) si fue activo fijo por 2 años o más, o renta ordinaria si no. <strong>Herramienta informativa: debe validarla el contador del vendedor.</strong>', '<button type="button" class="ctl-ghost" data-go-guide><span class="material-symbols-outlined" aria-hidden="true">menu_book</span>Ver definiciones y guía</button>'); ?>
      <div class="ctl-layout">
        <div class="ctl-main">
          <section class="ctl-card">
            <div class="ctl-card__head"><span class="ctl-step">1</span><div><h2>Vendedor y posesión</h2><p>La fecha de compra y la de venta definen si el inmueble se tuvo 2 años o más.</p></div></div>
            <div class="ctl-grid">
              <?php echo $field('go-tipo', 'Tipo de contribuyente', '<span class="ctl-input"><select id="go-tipo" data-go-field="tipo"><option value="pn" selected>Persona natural</option><option value="pj">Persona jurídica</option></select></span>'); ?>
              <?php echo $field('go-uvt', 'Valor UVT (año vigente)', '<span class="ctl-input"><input id="go-uvt" data-go-field="uvt" data-tool-money inputmode="numeric" value="' . self::e($money($uvt)) . '"></span>', 'Actualízala cada año según la resolución de la DIAN.'); ?>
              <?php echo $field('go-compra', 'Fecha de compra', '<span class="ctl-input"><input id="go-compra" type="date" data-go-field="compra"></span>'); ?>
              <?php echo $field('go-venta', 'Fecha de venta', '<span class="ctl-input"><input id="go-venta" type="date" data-go-field="venta"></span>'); ?>
            </div>
          </section>
          <section class="ctl-card">
            <div class="ctl-card__head"><span class="ctl-step">2</span><div><h2>Valores de la operación</h2><p>Utilidad = precio de venta − (costo de adquisición + mejoras + valorizaciones) − gastos de venta.</p></div></div>
            <div class="ctl-grid">
              <?php echo $field('precioVenta', 'Precio de venta', $moneyInput('precioVenta', 'Ej. $500.000.000'), '', true); ?>
              <?php echo $field('costoAdq', 'Costo de adquisición', $moneyInput('costoAdq', 'Valor de compra')); ?>
              <?php echo $field('mejoras', 'Mejoras / construcciones', $moneyInput('mejoras')); ?>
              <?php echo $field('valorizaciones', 'Contribuciones por valorización', $moneyInput('valorizaciones')); ?>
              <?php echo $field('gastosVenta', 'Gastos de venta', $moneyInput('gastosVenta'), 'Notaría, registro, comisión y otros comprobables.'); ?>
            </div>
          </section>
          <section class="ctl-card">
            <div class="ctl-card__head"><span class="ctl-step">3</span><div><h2>Condiciones del inmueble</h2><p>Definen si es ganancia ocasional o renta ordinaria, y si aplica la exención de vivienda.</p></div></div>
            <div class="ctl-switches">
              <?php echo $switch('giro', 'Hace parte del giro ordinario o inventario (constructora, compraventa habitual)'); ?>
              <?php echo $switch('vivienda', 'Es la vivienda de habitación del vendedor'); ?>
              <?php echo $switch('exencion', 'Cumple los requisitos de la exención del art. 311-1 E.T.'); ?>
              <small class="ctl-note">Exención: posesión de 2 años o más, depósito del total de la venta en cuenta AFC/AVC o abono a crédito hipotecario, y destinación a vivienda. Exime hasta 5.000 UVT de la utilidad.</small>
            </div>
            <div class="ctl-grid" data-go-rent hidden>
              <?php echo $field('go-tasa', 'Tasa estimada de renta', '<span class="ctl-input"><input id="go-tasa" type="number" min="0" max="99" step="0.1" value="0" data-go-field="tasa"><em>%</em></span>', '<span data-go-rate-help>PN: escribe la tasa efectiva estimada.</span>'); ?>
            </div>
          </section>
        </div>

        <aside class="ctl-summary" aria-live="polite">
          <div class="ctl-summary__top">
            <span class="ctl-summary__label">Impuesto estimado</span>
            <strong class="ctl-summary__amount" data-go-out="impuesto">$0</strong>
            <span class="ctl-badge" data-go-out="clasificacion">Escribe el precio de venta</span>
          </div>
          <dl class="ctl-summary__rows">
            <div><dt>Años de posesión</dt><dd data-go-out="anios">—</dd></div>
            <div><dt>Utilidad (venta − costos)</dt><dd data-go-out="utilidad">—</dd></div>
            <div data-go-row="exencion"><dt>Exención vivienda</dt><dd data-go-out="exencion">—</dd></div>
            <div data-go-row="gravable"><dt>Ganancia ocasional gravable</dt><dd data-go-out="gravable">—</dd></div>
            <div data-go-row="renta" hidden><dt>Base renta ordinaria</dt><dd data-go-out="renta">—</dd></div>
            <div><dt>Tarifa aplicada</dt><dd data-go-out="tarifa">—</dd></div>
          </dl>
          <p class="ctl-alert" data-go-out="alerta" hidden></p>
          <button type="button" class="ctl-secondary ctl-wide" data-go-reset><span class="material-symbols-outlined" aria-hidden="true">restart_alt</span>Limpiar</button>
          <p class="ctl-fineprint">Cálculo orientativo. Valídalo con el contador del vendedor.</p>
        </aside>
      </div>

      <dialog class="ctl-dialog" data-go-dialog aria-labelledby="go-guide-title">
        <header><h2 id="go-guide-title"><span class="material-symbols-outlined" aria-hidden="true">menu_book</span>Guía y definiciones · Ganancia ocasional</h2><button type="button" class="ctl-icon" data-go-close aria-label="Cerrar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></header>
        <div class="ctl-dialog__body">
          <h3>1. ¿Qué es la ganancia ocasional?</h3>
          <p>Es un ingreso <strong>extraordinario (no habitual)</strong>, generado, entre otros casos, por la venta de activos fijos poseídos por 2 años o más (E.T. arts. 300 y 311).</p>
          <h3>2. Requisitos para que sea ganancia ocasional</h3>
          <ul><li>El inmueble fue del contribuyente durante 2 años o más.</li><li>Es <strong>activo fijo</strong> (no inventario ni giro ordinario).</li></ul>
          <p>Si se cumplen ambos, la utilidad es ganancia ocasional; si no, es renta ordinaria.</p>
          <h3>3. Cálculo</h3>
          <table><tbody>
            <tr><th>Fórmula</th><td>Ganancia ocasional = precio de venta − costo fiscal − gastos de venta</td></tr>
            <tr><th>Costo fiscal</th><td>Adquisición + mejoras + valorizaciones (− depreciaciones, si las hubo)</td></tr>
            <tr><th>Ejemplo</th><td>Venta $500.000.000 − (compra $300.000.000 + mejoras $20.000.000) − gastos $10.000.000 = <strong>$170.000.000</strong></td></tr>
          </tbody></table>
          <h3>4. Tarifa (art. 314 E.T., Ley 2277 de 2022)</h3>
          <table><tbody><tr><th>Persona natural</th><td>15 %</td></tr><tr><th>Persona jurídica</th><td>15 % (salvo regímenes especiales)</td></tr></tbody></table>
          <h3>5. ¿Ganancia ocasional o renta?</h3>
          <table><tbody><tr><th>Poseído 2 años o más</th><td>Ganancia ocasional (15 %)</td></tr><tr><th>Poseído menos de 2 años</th><td>Renta ordinaria</td></tr><tr><th>Hace parte del giro habitual</th><td>Renta ordinaria</td></tr></tbody></table>
          <h3>6. Exención de vivienda (art. 311-1 E.T.)</h3>
          <ul><li>Hasta <strong>5.000 UVT</strong> de la utilidad (<span data-go-cap><?php echo self::e($money(5000 * $uvt)); ?></span> con la UVT de la calculadora).</li><li>Debe ser la vivienda de habitación del vendedor.</li><li>El total de la venta se deposita en cuenta AFC/AVC o se abona a un crédito hipotecario, con destino a vivienda.</li></ul>
          <h3>Soporte normativo</h3>
          <ul class="ctl-small"><li>UVT: resolución anual de la DIAN (actualízala en la calculadora).</li><li>Tarifa de ganancia ocasional 15 % (arts. 313 y 314 E.T., Ley 2277 de 2022).</li><li>Exención de vivienda 5.000 UVT (art. 311-1 E.T., Decreto 1625 de 2016).</li></ul>
        </div>
        <footer><button type="button" class="ctl-secondary" data-go-close>Cerrar</button></footer>
      </dialog>
    </section>
    <?php return (string) ob_get_clean();
  }

  /** Calculadora de mercado: los filtros se llenan con los valores reales de la tabla de inmuebles (commercial-calculators.js). */
  private static function market(bool $admin, bool $samples = false): string
  {
    $select = static fn(string $name, string $first = 'Todos', string $options = ''): string => '<span class="ctl-input"><select name="' . $name . '" data-market-field="' . $name . '"><option value="">' . self::e($first) . '</option>' . $options . '</select></span>';
    $field = static fn(string $label, string $control): string => '<label class="ctl-field"><span class="ctl-label">' . self::e($label) . '</span>' . $control . '</label>';
    $rooms = '';
    for ($i = 1; $i <= 30; $i++) $rooms .= '<option value="' . $i . '">' . $i . '</option>';
    $yesNo = '<option value="Si">Sí</option><option value="No">No</option>';
    $badge = $admin ? '<span class="ctl-pill"><span class="material-symbols-outlined" aria-hidden="true">lock_open</span>Vista completa de estadística</span>' : '';

    return '<section class="ctl" data-commercial-tool="calculadora_mercado">'
      . self::hero('query_stats', 'Calculadora de mercado', 'Precio por m² de venta y de arriendo según los inmuebles registrados. Filtra por zona y características para comparar.', $badge)
      . '<form class="ctl-card ctl-stack" data-market-form autocomplete="off">'
      . '<div class="ctl-card__head"><span class="ctl-step"><span class="material-symbols-outlined" aria-hidden="true">filter_alt</span></span><div><h2>Filtros</h2><p data-market-options-status>Cargando opciones…</p></div></div>'
      . '<div class="ctl-grid ctl-grid--4">'
      . '<div class="ctl-field">' . $field('Ruta', $select('ruta', 'Todas las rutas')) . '<p class="ctl-route" data-market-route-info hidden></p></div>'
      . $field('Barrio', $select('barrio'))
      . $field('Estrato', $select('estrato'))
      . $field('Tipo de inmueble', $select('tipo_inmueble'))
      . $field('Categoría', $select('categoria', 'Venta y arriendo', '<option value="Venta">Venta</option><option value="Arriendo">Arriendo</option>'))
      . $field('Destinación', $select('destinacion'))
      . $field('Habitaciones', $select('habitaciones', 'Todas', $rooms))
      . $field('Edad máxima (años)', '<span class="ctl-input"><input type="text" inputmode="numeric" name="edad" placeholder="Ej: 5"></span>')
      . $field('Parqueadero', $select('parqueadero', '—', $yesNo))
      . $field('Depósito', $select('deposito', '—', $yesNo))
      . $field('Vigilancia', $select('vigilancia', '—', $yesNo))
      . '</div>'
      . '<fieldset class="ctl-checks"><legend class="ctl-label">Estado del inmueble</legend><div data-market-states></div></fieldset>'
      . '<div class="ctl-actions"><button class="ctl-primary" type="submit" data-market-submit><span class="material-symbols-outlined" aria-hidden="true">query_stats</span>Generar estadística</button>'
      . '<button class="ctl-ghost" type="reset" data-market-clear>Limpiar filtros</button>'
      . '<span class="ctl-status" role="status" data-market-status></span></div>'
      . '</form>'
      . '<div class="ctl-results" data-market-results></div>'
      . '<div data-market-table></div>'
      . ($admin && $samples ? MarketSamplesView::shell(['origen' => 'calculadora']) : '')
      . '</section>';
  }

  /** @param array<string,mixed> $config CleaningSettings::read */
  private static function cleaning(bool $internal, array $config): string
  {
    $percent = static fn(float $value): string => rtrim(rtrim(number_format($value * 100, 2, ',', '.'), '0'), ',') . ' %';
    $field = static fn(string $label, string $control, string $class = ''): string => '<label class="ctl-field' . ($class !== '' ? ' ' . $class : '') . '"><span class="ctl-label">' . self::e($label) . '</span>' . $control . '</label>';
    $jornadas = '';
    foreach (CleaningCalculator::JORNADAS as $name => $rate) $jornadas .= '<option value="' . self::e($name) . '">' . self::e($name) . ($rate > 0 ? ' (+' . $percent($rate) . ')' : '') . '</option>';
    $distances = '';
    foreach ((array) ($config['transporte'] ?? []) as $row) $distances .= '<option value="' . self::e((string) $row['rango']) . '">' . self::e((string) $row['rango']) . ' km</option>';
    $levels = '';
    $guide = '';
    foreach (self::CLEANING_LEVELS as $level => [$name, $detail]) {
      $levels .= '<option value="' . $level . '"' . ($level === 2 ? ' selected' : '') . '>' . $level . ' · ' . self::e($name) . ' (+' . $percent(CleaningCalculator::DIFICULTAD[$level]) . ')</option>';
      $guide .= '<tr><th scope="row">' . $level . ' · ' . self::e($name) . '</th><td>+' . $percent(CleaningCalculator::DIFICULTAD[$level]) . '</td><td>' . self::e($detail) . '</td></tr>';
    }
    $workers = '';
    foreach (CleaningCalculator::WORKERS as $key => $label) $workers .= '<option value="' . $key . '">' . self::e($label) . '</option>';
    $pdf = static fn(string $mode, string $icon, string $label): string => '<button type="button" class="ctl-secondary" data-cleaning-pdf="' . $mode . '" disabled><span class="material-symbols-outlined" aria-hidden="true">' . $icon . '</span>' . $label . '</button>';
    $badge = $internal ? '<span class="ctl-pill"><span class="material-symbols-outlined" aria-hidden="true">lock_open</span>Vista interna: costos y utilidades</span>' : '';

    return '<section class="ctl" data-commercial-tool="calculadora_aseo">'
      . self::hero('cleaning_services', 'Calculadora de aseo', 'Cotiza el servicio de aseo por m², jornada, distancia y dificultad. Las tarifas y márgenes se ajustan en <strong>Configuración › Calculadora de aseo</strong>.', $badge)
      . '<div class="ctl-layout ctl-layout--even">'
      . '<form class="ctl-card ctl-stack" data-cleaning-form autocomplete="off">'
      . '<div class="ctl-card__head"><span class="ctl-step">1</span><div><h2>Datos del servicio</h2><p>El cliente y la dirección solo salen en el PDF.</p></div></div>'
      . '<div class="ctl-grid">'
      . $field('Metros cuadrados', '<span class="ctl-input"><input type="text" inputmode="decimal" name="m2" value="60" required><em>m²</em></span>')
      . $field('Jornada', '<span class="ctl-input"><select name="jornada">' . $jornadas . '</select></span>')
      . $field('Distancia', '<span class="ctl-input"><select name="distancia">' . $distances . '</select></span>')
      . $field('Grado de dificultad', '<span class="ctl-input"><select name="dificultad" data-cleaning-level>' . $levels . '</select></span>')
      . $field('Tipo de trabajador', '<span class="ctl-input"><select name="trabajador">' . $workers . '</select></span>', 'ctl-full')
      . $field('Cliente (opcional)', '<span class="ctl-input"><input type="text" name="cliente" maxlength="120" placeholder="Nombre del cliente"></span>')
      . $field('Inmueble / dirección (opcional)', '<span class="ctl-input"><input type="text" name="direccion" maxlength="160" placeholder="Dirección del servicio"></span>')
      . '</div>'
      . '<p class="ctl-alert" data-cleaning-protocol role="alert" hidden><strong>Protocolo de seguridad:</strong> los grados 4, 5 y 6 requieren visita técnica previa o registro fotográfico detallado antes de confirmar el servicio.</p>'
      . '<details class="ctl-details"><summary>Guía de grados de dificultad</summary><table class="ctl-table"><tbody>' . $guide . '</tbody></table></details>'
      . '<div class="ctl-actions"><button class="ctl-primary" type="submit" data-cleaning-submit><span class="material-symbols-outlined" aria-hidden="true">calculate</span>Calcular costo</button>'
      . '<span class="ctl-status" role="status" data-cleaning-status></span></div>'
      . '</form>'
      . '<section class="ctl-card ctl-stack">'
      . '<div class="ctl-card__head ctl-card__head--split"><div><h2>Resultado</h2><p>Calcula para habilitar los PDF.</p></div>'
      . '<div class="ctl-actions">' . $pdf('cliente', 'picture_as_pdf', 'PDF cliente')
      . ($internal ? $pdf('inmobiliaria', 'analytics', 'PDF inmobiliaria') . $pdf('funcionario', 'badge', 'PDF funcionario') : '')
      . '</div></div>'
      . '<div data-cleaning-result><div class="ctl-empty"><span class="material-symbols-outlined" aria-hidden="true">receipt_long</span><p>Ingresa los datos y calcula para ver el valor del servicio.</p></div></div>'
      . '</section></div></section>';
  }

  /**
   * Generador UTM (copia de dashboard-marketing views/utm.php con el diseño de las herramientas). El enlace se arma en
   * el navegador (commercial-utm.js, mismo algoritmo que UtmLinkBuilder); las campañas del tracker se piden al abrir.
   * Un solo selector "Medio" con la lista única de Medios: llena utm_source y utm_medium con el mismo slug, para que la
   * analítica (que resuelve el medio por fuente y luego por medio UTM) cuente siempre en el mismo medio.
   * @param array<string,mixed> $catalog UtmCatalog::read
   * @param list<array{label:string,value:string}> $medios MedioCatalog::utmOptions (sin la base: los de MedioSeed)
   */
  private static function utm(array $catalog, array $medios = []): string
  {
    $catalog = $catalog + UtmCatalog::defaults();
    if ($medios === []) {
      $medios = array_map(static fn(array $row): array => ['label' => $row['nombre'], 'value' => $row['slug']], MedioSeed::rows());
    }
    $options = '';
    foreach ($medios as $row) {
      if ((string) ($row['value'] ?? '') === '') continue;
      $options .= '<option value="' . self::e($row['value']) . '">' . self::e((string) ($row['label'] ?? $row['value'])) . '</option>';
    }
    $select = '<div class="ctl-field" data-utm-combo="medio">'
      . '<label class="ctl-label" for="ctl-utm-medio">Medio <b class="ctl-required" aria-hidden="true">*</b></label>'
      . '<span class="ctl-input"><select id="ctl-utm-medio" name="medio" data-utm-field="medio" required><option value="">Selecciona el medio</option>' . $options . '</select></span>'
      . '<small class="ctl-note">La lista de medios es la misma de los registros; se ajusta en <strong>Configuración › Medios</strong>.</small>'
      . '<small class="ctl-note" data-utm-preview="medio"></small></div>';
    $text = static fn(string $field, string $label, string $placeholder, string $extra = ''): string => '<label class="ctl-field"><span class="ctl-label">' . $label . '</span>'
      . '<span class="ctl-input"><input type="text" name="' . $field . '" data-utm-field="' . $field . '" maxlength="' . UtmLinkBuilder::MAX_LENGTH . '" placeholder="' . self::e($placeholder) . '"' . $extra . '></span>'
      . '<small class="ctl-note" data-utm-preview="' . $field . '"></small></label>';
    $chips = '';
    foreach ((array) ($catalog['campanas'] ?? []) as $row) {
      if (!is_array($row) || (string) ($row['value'] ?? '') === '') continue;
      $chips .= '<button type="button" class="ctl-chip" data-utm-pick="' . self::e($row['value']) . '" title="' . self::e($row['value']) . '">' . self::e((string) ($row['label'] ?? $row['value'])) . '</button>';
    }
    $datalist = '';
    foreach ((array) ($catalog['campanas'] ?? []) as $row) {
      if (is_array($row) && (string) ($row['value'] ?? '') !== '') $datalist .= '<option value="' . self::e($row['value']) . '">' . self::e((string) ($row['label'] ?? '')) . '</option>';
    }

    return '<section class="ctl" data-commercial-tool="generador_utm">'
      . self::hero('link', 'Generador UTM', 'Crea enlaces de campaña con medio y nombre para saber de dónde llegan las visitas. Las campañas del equipo se ajustan en <strong>Configuración › Generador UTM</strong> y los medios en <strong>Configuración › Medios</strong>.')
      . '<div class="ctl-layout ctl-layout--even">'
      . '<form class="ctl-card ctl-stack" data-utm-form autocomplete="off" novalidate>'
      . '<div class="ctl-card__head"><span class="ctl-step">1</span><div><h2>Datos del enlace</h2><p>Los valores se escriben en minúsculas, sin tildes ni espacios, para que el tracker no parta una campaña en variantes. El medio va en utm_source y utm_medium con el mismo valor; las campañas que ya registró el tracker se envían tal cual, para sumar a lo que ya tienen.</p></div></div>'
      . '<label class="ctl-field"><span class="ctl-label">URL de destino <b class="ctl-required" aria-hidden="true">*</b></span><span class="ctl-input"><input type="text" inputmode="url" name="url" data-utm-field="url" maxlength="' . UtmLinkBuilder::MAX_URL_LENGTH . '" placeholder="https://sucasainmobiliaria.com.co/..." required></span>'
      . '<small class="ctl-note">Si la URL ya trae parámetros o un #ancla, se conservan.</small></label>'
      . '<div class="ctl-grid">'
      . '<div class="ctl-full">' . $select . '</div>'
      . '<div class="ctl-full">' . $text('campaign', 'Campaña <b class="ctl-required" aria-hidden="true">*</b>', 'feria_vivienda', ' list="ctl-utm-campaigns" required') . '</div>'
      . $text('content', 'Contenido <small>(opcional, utm_content)</small>', 'banner_superior')
      . $text('term', 'Término <small>(opcional, utm_term)</small>', 'apartamento_arriendo')
      . '</div>'
      . '<datalist id="ctl-utm-campaigns" data-utm-campaign-list>' . $datalist . '</datalist>'
      . '<div class="ctl-actions"><button class="ctl-primary" type="submit" data-utm-generate><span class="material-symbols-outlined" aria-hidden="true">link</span>Generar y copiar</button>'
      . '<button class="ctl-ghost" type="reset" data-utm-reset>Limpiar</button>'
      . '<span class="ctl-status" role="status" aria-live="polite" data-utm-status></span></div>'
      . '</form>'
      . '<div class="ctl-stack">'
      . '<section class="ctl-card ctl-stack">'
      . '<div class="ctl-card__head ctl-card__head--split"><div><h2>Enlace generado</h2><p>Cópialo y úsalo en la pieza o el mensaje.</p></div>'
      . '<div class="ctl-actions"><button type="button" class="ctl-secondary" data-utm-copy disabled><span class="material-symbols-outlined" aria-hidden="true">content_copy</span>Copiar</button></div></div>'
      . '<textarea class="ctl-utm-result" data-utm-result readonly rows="4" placeholder="El enlace aparecerá aquí." aria-label="Enlace generado"></textarea>'
      . '<dl class="ctl-breakdown" data-utm-parts></dl>'
      . '</section>'
      . '<section class="ctl-card ctl-stack">'
      . '<div class="ctl-card__head"><span class="ctl-step"><span class="material-symbols-outlined" aria-hidden="true">campaign</span></span><div><h2>Campañas</h2><p>Toca una para usarla. Las del catálogo las define un administrador; las del tracker son las que ya han traído visitas y se envían con su nombre exacto, para que las nuevas visitas sumen a la misma campaña.</p></div></div>'
      . '<div><p class="ctl-subtitle">Catálogo</p><div class="ctl-chips" data-utm-catalog-campaigns>' . ($chips !== '' ? $chips : '<p class="ctl-note">Aún no hay campañas en el catálogo.</p>') . '</div></div>'
      . '<div><p class="ctl-subtitle">Registradas en el tracker</p><p class="ctl-note" data-utm-tracker-status>Cargando campañas del tracker…</p><div class="ctl-chips" data-utm-tracker-campaigns></div></div>'
      . '</section>'
      . '</div></div></section>';
  }
}
