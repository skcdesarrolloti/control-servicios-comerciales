<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\CommercialSettingsService;
use SCM\Commercial\PropertyUpdateState;
use SCM\Commercial\Quotes\CommercialQuotesNotifier;
use SCM\Commercial\Quotes\CommercialQuotesRepository;
use SCM\Commercial\Quotes\CommercialQuotesService;
use SCM\Commercial\Quotes\QuoteComparison;
use SCM\Commercial\Quotes\QuotePdf;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Api\CommercialActionRouter;
use SCM\Http\Controller\PublicQuotePageController;
use SCM\Support\CctFieldInstaller;
use SCM\Support\FileRateLimiter;
use SCM\Support\PublicQuoteAccess;
use SCM\Support\StaffPanelLink;
use SCM\Views\CommercialDashboardView;
use SCM\Views\CommercialQuotesView;
use SCM\Views\PublicQuoteView;
use Tests\Fixtures\CommercialQuotesDatabase;

final class CommercialQuotesTest extends TestCase
{
  private Database $db;
  private array $previousSession;
  /** @var list<array{to:mixed,subject:string,options:array<string,mixed>,html:string}> */
  private array $emails = [];
  /** @var list<array{phone:string,template:string,components:array<int,mixed>}> */
  private array $whatsapps = [];
  private string $pdfDir = '';
  /** HTML que recibió el generador de PDF; null = Chromium no responde. */
  private ?string $pdfHtml = '';
  private bool $pdfFails = false;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialQuotesDatabase.php';
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->db = CommercialQuotesDatabase::create();
    $this->login('101', '9');
    $this->pdfDir = sys_get_temp_dir() . '/scm-quotes-test-' . bin2hex(random_bytes(4));
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
    foreach (glob($this->pdfDir . '/*') ?: [] as $file) {
      @unlink($file);
    }
    @rmdir($this->pdfDir);
  }

  /** Número de la cotización de un enlace firmado de PDF (…/cotizacion.php?c=<ref>&formato=pdf); 0 si no es válido. */
  private static function linkedQuote(string $url): int
  {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    return str_starts_with($url, 'https://panel.test/public/cotizacion.php?c=') && ($query['formato'] ?? '') === 'pdf' ? PublicQuoteAccess::verify((string) ($query['c'] ?? '')) : 0;
  }

  private function pdfs(): QuotePdf
  {
    return new QuotePdf($this->pdfDir, function (string $html, string $title, array $options): ?string {
      $this->pdfHtml = $html;
      self::assertStringEndsWith('quote-document.css', $options['stylesheets'][0]);
      return $this->pdfFails ? null : '%PDF-1.4 cotización de prueba';
    });
  }

  private function login(string $employee, string $cargo): void
  {
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => (int) $employee, 'scm_employee_id' => $employee, 'scm_user_cargo' => $cargo, 'scm_user' => 'Prueba'];
  }

  private function service(): CommercialQuotesService
  {
    $settings = new Settings($this->db);
    $notifier = new CommercialQuotesNotifier($this->db, $settings,
      function ($to, string $subject, string $html, array $options): void { $this->emails[] = ['to' => $to, 'subject' => $subject, 'options' => $options, 'html' => $html]; },
      function (string $phone, string $template, array $components, array $options): void { $this->whatsapps[] = ['phone' => $phone, 'template' => $template, 'components' => $components]; }
    );
    return new CommercialQuotesService(new CommercialQuotesRepository($this->db), $settings, CommercialQuotesDatabase::policy($this->db), $notifier, $this->pdfs());
  }

  /** @param array<string,mixed> $override */
  private function create(array $override = [], int $task = 700): array
  {
    return $this->service()->create($task, $override + ['tipo' => 'Arriendo', 'cliente' => 'Laura Cliente', 'email' => 'laura@example.test', 'celular' => '3001234567', 'inmuebles' => ['501', '502', '508']]);
  }

  // ── Registro en permisos, router, configuración y avisos ──

  public function testRegisteredInPermissionsRouterSettingsAndInternalNotifications(): void
  {
    self::assertArrayHasKey('cotizaciones', CommercialAccessPolicy::VIEWS);
    self::assertContains('cotizaciones', CommercialAccessPolicy::VIEW_GROUPS['Actividades comerciales']);
    self::assertArrayHasKey('cotizaciones', CommercialAccessPolicy::SCOPED_VIEWS);
    self::assertArrayHasKey('cotizacion_crear', CommercialAccessPolicy::ACTIONS);
    $groups = (new \ReflectionClassConstant(CommercialDashboardView::class, 'PERMISSION_ACTION_GROUPS'))->getValue();
    self::assertContains('cotizacion_crear', array_merge(...array_values($groups)));
    foreach (['commercial_quote_form' => 'form', 'commercial_quote_properties' => 'properties', 'commercial_quote_create' => 'create', 'commercial_quotes_list' => 'list', 'commercial_quote_view' => 'view'] as $action => $method) {
      self::assertSame($method, CommercialActionRouter::QUOTE_ACTIONS[$action]);
    }
    self::assertContains('cotizaciones', CommercialSettingsService::SECTIONS);
    self::assertContains(CommercialQuotesNotifier::EVENT, CommercialInternalNotifications::events());
  }

  // ── Cálculo ─────────────────────────────────────────

  public function testComparisonMarksBestValuesAndAdvantages(): void
  {
    $rows = $this->db->getResults("SELECT * FROM wp_jet_cct_inmuebles WHERE codigo IN ('501','502') ORDER BY codigo");
    $items = array_map(static fn(array $row): array => QuoteComparison::normalize($row, 'Arriendo'), $rows);
    self::assertSame(2500000.0, $items[0]['precio']);
    self::assertSame(80.0, $items[0]['area']);
    self::assertSame(['Balcón', 'Cocina integral'], $items[0]['features']['interiores']);

    $comparison = QuoteComparison::compare($items, 'Arriendo');
    $byKey = array_column($comparison['rows'], null, 'key');
    self::assertSame([0], $byKey['precio']['best'], 'El canon más bajo es el 501.');
    self::assertSame([1], $byKey['area']['best'], 'La mayor área es la del 502.');
    self::assertSame([1], $byKey['m2']['best'], '3.200.000 / 140 m² sale mejor que 2.500.000 / 80 m².');
    self::assertSame([1], $byKey['habitaciones']['best']);
    self::assertSame([0], $byKey['mensual']['best'], 'Con la administración el 501 sigue siendo más barato (2.800.000).');
    self::assertSame([], $byKey['admin']['best'], 'Solo uno tiene administración: no hay contra quién comparar.');
    self::assertSame([], $byKey['estrato']['best'], 'El estrato se muestra pero no gana.');
    self::assertContains('El canon más bajo ($ 2.500.000)', $comparison['advantages'][0]);
    self::assertContains('Es el único con Balcón y Piscina', $comparison['advantages'][0]);
    self::assertContains('La mayor área (140 m²)', $comparison['advantages'][1]);
    self::assertContains('Es el único con Patio', $comparison['advantages'][1]);
    $interior = $comparison['features'][0];
    self::assertSame('interiores', $interior['group']);
    $patio = array_values(array_filter($interior['items'], static fn(array $item): bool => $item['name'] === 'Patio'))[0];
    self::assertSame([false, true], $patio['has']);
  }

  public function testSinglePropertyHasNoAdvantagesAndTiesHaveNoWinner(): void
  {
    $one = QuoteComparison::compare([QuoteComparison::normalize(['codigo' => '1', 'precio_arriendo' => '1000000', 'area_construida' => '50'], 'Arriendo')], 'Arriendo');
    self::assertSame([[]], $one['advantages']);
    $tie = QuoteComparison::compare([
      QuoteComparison::normalize(['codigo' => '1', 'precio_venta' => '100000000', 'habitaciones' => '2'], 'Venta'),
      QuoteComparison::normalize(['codigo' => '2', 'precio_venta' => '100000000', 'habitaciones' => '3'], 'Venta'),
    ], 'Venta');
    $byKey = array_column($tie['rows'], null, 'key');
    self::assertSame([], $byKey['precio']['best']);
    self::assertSame([1], $byKey['habitaciones']['best']);
    self::assertArrayNotHasKey('mensual', $byKey, 'El pago mensual solo aplica al arriendo.');
  }

  public function testUpdateStateUsesConfiguredLimitsByBusinessType(): void
  {
    $limits = ['arriendo' => ['alerta' => 80, 'vencido' => 90], 'venta' => ['alerta' => 110, 'vencido' => 120], 'arriendo_venta' => ['alerta' => 100, 'vencido' => 110]];
    $now = 1_800_000_000;
    self::assertSame('vencido', PropertyUpdateState::evaluate(['tipo_negocio' => 'Arriendo', 'fecha_actualizacion' => $now - 95 * 86400], $limits, $now)['status']);
    self::assertSame('ok', PropertyUpdateState::evaluate(['tipo_negocio' => 'Venta', 'fecha_actualizacion' => $now - 95 * 86400], $limits, $now)['status']);
    self::assertSame('alerta', PropertyUpdateState::evaluate(['tipo_negocio' => 'Arriendo y venta', 'fecha_actualizacion' => $now - 105 * 86400], $limits, $now)['status']);
    self::assertSame('vencido', PropertyUpdateState::evaluate(['tipo_negocio' => 'Arriendo', 'fecha_actualizacion' => '', 'fecha_publicacion' => date('Y-m-d', $now - 91 * 86400)], $limits, $now)['status'], 'Sin actualización cuenta desde la publicación.');
    // Actualizar abre el formulario interno del panel, no mi-cuenta/actualizar-inmueble de WordPress.
    self::assertSame(rtrim((string) SCM_BASE_URL, '/') . '/index.php?actualizar_inmueble=503', PropertyUpdateState::updateUrl(['codigo' => '503', 'id_funcionario' => '101']));
    self::assertSame('', PropertyUpdateState::updateUrl(['codigo' => '']));
  }

  public function testUpdateControlRowsOpenTheInternalForms(): void
  {
    $rows = [['codigo' => '58738', 'gestion' => 'Venta', 'estado' => 'OK', 'dias' => 96, 'max' => 120, 'detalle' => []]];
    $html = \SCM\Views\CommercialDashboardView::renderPropertyUpdateRows($rows, true, true, true);
    self::assertStringContainsString('data-commercial-property-operation="actualizar" data-property-code="58738"', $html);
    self::assertStringContainsString('data-commercial-property-unpublish="58738"', $html);
    self::assertStringNotContainsString('mi-cuenta/', $html);
    // Ficha abre la ficha completa del inmueble (la de Inmuebles), no el resumen aparte.
    self::assertStringContainsString('data-commercial-property-detail="58738" data-property-origin="actualizaciones"', $html);
    self::assertStringNotContainsString('data-commercial-property-info', $html);
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/CommercialApiController.php');
    self::assertStringContainsString("in_array(\$origin, ['actualizaciones', 'avisos'], true) && \$this->policy->canSeeAll(\$origin)", $source, 'Desde Actualizaciones, cualquier inmueble solo si ve todo el equipo.');
    // Los filtros quedan en la dirección para que Actualizar y Despublicar no los pierdan.
    $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/commercial-dashboard.js');
    self::assertMatchesRegularExpression('/function loadPropertyUpdates\(\) \{.*?syncControlFiltersUrl\(form\);/s', $js);
    $limited = \SCM\Views\CommercialDashboardView::renderPropertyUpdateRows($rows, false, false, false);
    self::assertStringNotContainsString('data-commercial-property-operation', $limited, 'Sin permiso de actualizar no sale el botón.');
    self::assertStringNotContainsString('data-commercial-property-unpublish', $limited, 'Sin permiso de despublicar no sale el botón.');
  }

  public function testCodesReadEveryStoredFormat(): void
  {
    self::assertSame(['152469', '81187'], CommercialQuotesRepository::codes(serialize(['152469', '81187'])));
    self::assertSame(['1', '2'], CommercialQuotesRepository::codes('["1","2"]'));
    self::assertSame(['7', '8'], CommercialQuotesRepository::codes('7, 8'));
    self::assertSame([], CommercialQuotesRepository::codes(''));
  }

  // ── Buscador ────────────────────────────────────────

  public function testSearchShowsOnlyPublicPropertiesAndBlocksExpiredOnes(): void
  {
    $result = $this->service()->searchProperties(['tipo' => 'Arriendo']);
    $codes = array_column($result['items'], 'codigo');
    sort($codes);
    self::assertSame(['501', '502', '503', '508'], $codes, 'Ni el arrendado ni el de venta salen en una cotización de arriendo.');
    $byCode = array_column($result['items'], null, 'codigo');
    self::assertFalse($byCode['503']['quotable']);
    self::assertTrue($byCode['501']['quotable']);
    self::assertSame('https://img.example.test/9001.jpg', str_replace('http://', 'https://', $byCode['501']['foto']));
    self::assertSame(1, $result['vencidos']);

    $hidden = $this->service()->searchProperties(['tipo' => 'Arriendo', 'ocultar_vencidos' => '1']);
    self::assertNotContains('503', array_column($hidden['items'], 'codigo'));
    $cheap = $this->service()->searchProperties(['tipo' => 'Arriendo', 'precio_max' => '$ 3.000.000']);
    self::assertSame(['508', '501'], array_column($cheap['items'], 'codigo'));
    $rooms = $this->service()->searchProperties(['tipo' => 'Arriendo', 'habitaciones' => '4']);
    self::assertSame(['502'], array_column($rooms['items'], 'codigo'));

    // "Arriendo o venta" del buscador manda sobre el tipo de cotización, y el precio se compara con el de ese negocio.
    $sales = $this->service()->searchProperties(['tipo' => 'Arriendo', 'negocio' => 'Venta']);
    self::assertSame(['505'], array_column($sales['items'], 'codigo'));
    self::assertSame('Venta', $sales['items'][0]['precio_tipo']);
    // La permuta solo filtra en venta: en arriendo se ignora aunque llegue.
    $this->db->update('wp_jet_cct_inmuebles', ['acepta_permuta' => 'No'], ['codigo' => '505']);
    self::assertSame([], $this->service()->searchProperties(['tipo' => 'Venta', 'acepta_permuta' => 'Si'])['items']);
    self::assertCount(4, $this->service()->searchProperties(['tipo' => 'Arriendo', 'acepta_permuta' => 'Si'])['items']);
    // Turístico y piso salen del post del inmueble (wp_postmeta, post_id = código).
    $this->db->insert('wp_postmeta', ['post_id' => 501, 'meta_key' => 'tiene-rnt', 'meta_value' => 'Si']);
    $this->db->insert('wp_postmeta', ['post_id' => 502, 'meta_key' => 'tiene-rnt', 'meta_value' => 'No']);
    $this->db->insert('wp_postmeta', ['post_id' => 502, 'meta_key' => 'piso', 'meta_value' => '7']);
    self::assertSame(['501'], array_column($this->service()->searchProperties(['tipo' => 'Arriendo', 'turistico' => 'Si'])['items'], 'codigo'));
    $notTourist = array_column($this->service()->searchProperties(['tipo' => 'Arriendo', 'turistico' => 'No'])['items'], 'codigo');
    sort($notTourist);
    self::assertSame(['502', '503', '508'], $notTourist, 'Sin el dato cuenta como no turístico.');
    self::assertSame(['502'], array_column($this->service()->searchProperties(['tipo' => 'Arriendo', 'piso_min' => '5'])['items'], 'codigo'));
  }

  public function testSearchAndCreateRequireTheAction(): void
  {
    $this->login('707', '7');
    $this->expectException(\RuntimeException::class);
    $this->service()->searchProperties([]);
  }

  public function testOnlyRentOrSaleTasksCanBeQuoted(): void
  {
    $this->db->update('wp_jet_cct_tickets', ['tema_ayuda' => 'Captación'], ['_ID' => 700]);
    try {
      $this->service()->formData(700);
      self::fail('Una tarea de captación no se cotiza.');
    } catch (\RuntimeException $exception) {
      self::assertStringContainsString('Cotizar inmuebles no aplica', $exception->getMessage());
    }
    $this->expectException(\RuntimeException::class);
    $this->create();
  }

  // ── Crear ───────────────────────────────────────────

  public function testCreateSavesQuoteOneHistoryPerPropertyAndNotifiesTheClient(): void
  {
    $result = $this->create();
    $quote = $this->db->getRow('SELECT * FROM wp_jet_cct_cotizacion_inmuebles WHERE _ID = ?', [$result['id']]);
    self::assertSame(serialize(['501', '502', '508']), $quote['inmuebles'], 'Serializado como lo guardaba JetEngine: lo leen las otras apps.');
    self::assertSame('', $quote['inmueble_consultado'], 'La tarea no tiene inmueble consultado.');
    self::assertSame('101', $quote['cct_author_id']);
    self::assertSame('101', $quote['id_empleado']);
    self::assertSame('700', $quote['id_ticket']);
    self::assertSame('Arriendo', $quote['tipo']);
    self::assertSame('55', $quote['id_cliente']);
    self::assertSame(PublicQuoteAccess::verify(substr((string) $quote['url_cotizacion'], strpos((string) $quote['url_cotizacion'], '?c=') + 3)), $result['id'], 'El enlace firmado queda guardado en la cotización.');
    self::assertSame($quote['url_cotizacion'] . '&formato=pdf', $quote['url_pdf']);
    self::assertStringStartsWith('https://panel.test/public/cotizacion.php?c=', $quote['url_cotizacion']);

    $history = $this->db->getResults('SELECT * FROM wp_jet_cct_historial_del_inmueble ORDER BY _ID');
    self::assertCount(3, $history, 'Un registro por inmueble, no uno con todos.');
    self::assertSame(['501', '502', '508'], array_column($history, 'id_inmueble'));
    self::assertSame(serialize(['501']), $history[0]['inmuebles_cotizados']);
    self::assertSame('Cotizacion', $history[0]['tipo_reporte']);
    self::assertSame('101', $history[0]['cct_author_id']);
    self::assertStringNotContainsString('Laura', $history[0]['observacion'], 'El historial del inmueble lo puede ver el propietario: sin datos del cliente.');

    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 700');
    self::assertSame((string) $result['id'], $task['id_cotizacion_comercial']);
    self::assertSame('Mostrando', $task['estado_comercial']);
    self::assertSame('Pendiente', $task['estado_administrativo'], 'Nunca se toca el estado administrativo.');
    $taskHistory = $this->db->getRow('SELECT * FROM wp_jet_cct_historial_del_ticket WHERE id_cotizacion_comercial = ?', [(string) $result['id']]);
    self::assertStringContainsString('/cotizacion.php?c=' . $result['id'] . '.', $taskHistory['respuesta']);
    self::assertSame('SI', $taskHistory['fue_editada']);

    self::assertSame(['correo' => true, 'whatsapp' => true], $result['enviado']);
    self::assertSame(['Si', 'Si'], [$quote['envio_correo'], $quote['envio_whatsapp']], 'Queda guardado por dónde salió.');
    self::assertTrue($result['pdf']);
    self::assertStringContainsString('con el PDF', $result['message']);
    self::assertSame('laura@example.test', $this->emails[0]['to']);
    self::assertSame(['101@example.test'], $this->emails[1]['to'], 'Quien la hizo recibe la copia; sin correos fijos.');
    $pdf = $this->pdfDir . '/cotizacion-' . $result['id'] . '.pdf';
    self::assertSame('%PDF-1.4 cotización de prueba', file_get_contents($pdf), 'El PDF queda guardado para el adjunto y la descarga.');
    self::assertSame([['path' => $pdf, 'name' => 'cotizacion-inmuebles-' . $result['id'] . '.pdf']], $this->emails[0]['options']['payload']['attachments'], 'El correo del cliente lleva el PDF adjunto.');
    self::assertSame('101@example.test', $this->emails[0]['options']['payload']['reply_to'], 'Si responde el correo, le llega al asesor.');
    self::assertSame($this->emails[0]['options']['payload']['attachments'], $this->emails[1]['options']['payload']['attachments']);
    self::assertSame('+573001234567', $this->whatsapps[0]['phone']);
    self::assertSame(CommercialQuotesNotifier::TEMPLATE, $this->whatsapps[0]['template']);
    $components = array_column($this->whatsapps[0]['components'], null, 'type');
    $document = $components['header']['parameters'][0];
    self::assertSame('document', $document['type'], 'El WhatsApp lleva el PDF como documento.');
    self::assertSame($result['id'], self::linkedQuote($document['document']['link']), 'Enlace firmado del PDF de esta cotización.');
    self::assertStringEndsWith('&formato=pdf', $document['document']['link']);
    self::assertSame('cotizacion-inmuebles-' . $result['id'] . '.pdf', $document['document']['filename']);
    self::assertSame(['Laura Cliente', (string) $result['id'], '3 inmuebles en arriendo', 'Consultora Uno · Correo: 101@example.test · Celular: 3000000101'], array_column($components['body']['parameters'], 'text'));
    self::assertSame($result['id'], PublicQuoteAccess::verify($components['button']['parameters'][0]['text']));
  }

  public function testWithoutChromiumTheQuoteIsStillSentWithTheLink(): void
  {
    $this->pdfFails = true;
    $result = $this->create();
    self::assertFalse($result['pdf']);
    self::assertSame(['correo' => true, 'whatsapp' => true], $result['enviado']);
    self::assertStringContainsString('El PDF no se pudo generar ahora', $result['message']);
    self::assertArrayNotHasKey('attachments', $this->emails[0]['options']['payload'], 'Sin PDF el correo sale con el enlace.');
    $components = array_column($this->whatsapps[0]['components'], null, 'type');
    self::assertSame($result['id'], self::linkedQuote($components['header']['parameters'][0]['document']['link']), 'Meta pide el PDF a cotizacion.php, que lo intenta generar de nuevo.');

    $this->pdfFails = false;
    $path = $this->service()->pdfPath($result['id']);
    self::assertSame($this->pdfDir . '/cotizacion-' . $result['id'] . '.pdf', $path, 'Se genera cuando se pide.');
    $this->pdfHtml = null;
    self::assertSame($path, $this->service()->pdfPath($result['id']));
    self::assertNull($this->pdfHtml, 'Ya guardado y al día, no se vuelve a generar.');

    // Si un inmueble cambia, el PDF se rehace para que coincida con la vista en línea.
    $this->db->update('wp_jet_cct_inmuebles', ['area_construida' => '141'], ['codigo' => '502']);
    self::assertSame($path, $this->service()->pdfPath($result['id']));
    self::assertStringContainsString('141 m²', (string) $this->pdfHtml, 'Se generó de nuevo con el área actual.');
    self::assertStringNotContainsString('140 m²', (string) $this->pdfHtml);

    // Si Chromium no responde, se entrega el anterior antes que nada.
    $this->db->update('wp_jet_cct_inmuebles', ['area_construida' => '150'], ['codigo' => '502']);
    $this->pdfFails = true;
    self::assertSame($path, $this->service()->pdfPath($result['id']));
  }

  public function testPdfHasEveryPropertyTheComparisonAndNoPrivateData(): void
  {
    $this->db->update('wp_jet_cct_inmuebles', ['fecha_actualizacion' => (string) time()], ['codigo' => '503']);
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => '506', 'estado' => 'Publico', 'tipo_negocio' => 'Arriendo', 'tipo_inmueble' => 'Casa', 'barrio' => 'Pie de la Popa', 'ciudad' => 'Cartagena', 'precio_arriendo' => '1.900.000', 'area_construida' => '90', 'fecha_actualizacion' => (string) time(), 'direccion' => 'Calle secreta 506', 'propietario' => 'Propietario reservado']);
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => '507', 'estado' => 'Publico', 'tipo_negocio' => 'Arriendo', 'tipo_inmueble' => 'Apartamento', 'barrio' => 'Getsemaní', 'ciudad' => 'Cartagena', 'precio_arriendo' => '2.100.000', 'area_construida' => '65', 'fecha_actualizacion' => (string) time()]);
    $result = $this->create(['inmuebles' => ['501', '502', '503', '506', '507'], 'observaciones' => 'Podemos visitar el sábado.']);
    $html = (string) $this->pdfHtml;
    foreach (['501', '502', '503', '506', '507'] as $code) {
      self::assertStringContainsString('Código ' . $code, $html);
    }
    self::assertStringContainsString('Laura Cliente', $html);
    self::assertStringContainsString('Cotización de inmuebles #' . $result['id'], $html);
    self::assertStringContainsString('Sus ventajas frente a las otras opciones', $html);
    self::assertSame(2, substr_count($html, '<th>Ubicación</th>'), 'Cinco inmuebles: la comparación va en dos tablas (4 + 1) para que quepa en la hoja.');
    self::assertStringContainsString('Opción 5', $html);
    self::assertStringContainsString('https://img.example.test/9001.jpg', $html, 'Las fotos van en https.');
    self::assertStringContainsString('Podemos visitar el sábado.', $html);
    self::assertStringContainsString('paga <strong>un 20 % más IVA</strong> sobre el valor del canon', $html, 'Lo que va entre ** sale en negrita.');
    self::assertStringContainsString('<strong>El contrato es por un mínimo de 12 meses.</strong>', $html);
    self::assertStringContainsString('/cotizacion.php?c=' . $result['id'] . '.', $html, 'Lleva el enlace a la vista en línea.');
    self::assertStringContainsString('Construimos confianza, protegemos su patrimonio.', $html);
    self::assertStringNotContainsString('Calle secreta', $html, 'La dirección exacta no va en el PDF.');
    self::assertStringNotContainsString('Propietario reservado', $html);
  }

  public function testPublicLinkServesTheStoredPdf(): void
  {
    if (!defined('SCM_UPLOAD_PATH')) define('SCM_UPLOAD_PATH', sys_get_temp_dir() . '/scm-quotes-uploads-' . bin2hex(random_bytes(4)));
    $result = $this->create();
    $stored = (new QuotePdf(SCM_UPLOAD_PATH . '/cotizaciones'))->path($result['id']);
    @mkdir(dirname($stored), 0777, true);
    file_put_contents($stored, '%PDF-1.4 guardado');
    file_put_contents($stored . '.huella', QuotePdf::fingerprint((array) $this->service()->publicData($result['id'])));
    $limits = sys_get_temp_dir() . '/scm-quotes-limits-' . bin2hex(random_bytes(4));
    $controller = new PublicQuotePageController($this->db, new Settings($this->db), new FileRateLimiter($limits));
    ob_start();
    $controller->handle(['c' => PublicQuoteAccess::reference($result['id']), 'formato' => 'pdf'], 'GET', '127.0.0.1');
    $body = (string) ob_get_clean();
    @unlink($stored);
    @unlink($stored . '.huella');
    array_map('unlink', glob($limits . '/*') ?: []);
    @rmdir($limits);
    self::assertSame('%PDF-1.4 guardado', $body);
  }

  public function testLinkFieldsGoInTheComplementariosTab(): void
  {
    // Definición real de cotizacion_inmuebles (JetEngine): los campos nuevos quedan dentro de Complementarios.
    $definition = [
      ['name' => 'datos_generales_tab', 'object_type' => 'accordion'],
      ['name' => 'tipo', 'object_type' => 'field', 'isNested' => true],
      ['name' => 'complementarios_tab', 'object_type' => 'accordion'],
      ['name' => 'id_ticket', 'object_type' => 'field', 'isNested' => true],
      ['name' => 'url_cotizacion', 'object_type' => 'field', 'isNested' => true],
      ['name' => 'url_pdf', 'object_type' => 'field', 'isNested' => true],
    ];
    $organized = CctFieldInstaller::organize($definition, ['complementarios_tab' => ['url_cotizacion', 'url_pdf']]);
    self::assertSame(array_column($definition, 'name'), array_column($organized, 'name'), 'Ya están en su pestaña: no se mueve nada.');
    self::assertSame(['text', 'text DEFAULT NULL', []], CctFieldInstaller::TYPES['text']);
  }

  public function testCreateRejectsExpiredNonPublicAndEmptySelections(): void
  {
    foreach ([[['inmuebles' => ['501', '503']], 'actualización vencida'], [['inmuebles' => ['504']], 'no está público'], [['inmuebles' => []], 'al menos un inmueble'], [['inmuebles' => ['999']], 'No encontramos'], [['tipo' => ''], 'arriendo o de venta'], [['email' => '', 'celular' => ''], 'correo o el celular']] as [$override, $message]) {
      try {
        $this->create($override);
        self::fail('Debió rechazar: ' . $message);
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString($message, $exception->getMessage());
      }
    }
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_cotizacion_inmuebles'));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble'));
  }

  public function testBlockedChannelIsNotUsed(): void
  {
    $this->db->insert('wp_jet_cct_clientes', ['nombre' => 'Laura Cliente', 'celular' => '3001234567', 'bloqueo_whatsapp' => '1', 'bloqueo_email' => '0']);
    $result = $this->create();
    self::assertSame(['correo' => true, 'whatsapp' => false], $result['enviado']);
    self::assertSame(['envio_correo' => 'Si', 'envio_whatsapp' => 'No'], $this->db->getRow('SELECT envio_correo, envio_whatsapp FROM wp_jet_cct_cotizacion_inmuebles WHERE _ID = ?', [$result['id']]));
    self::assertSame([], $this->whatsapps);
  }

  // ── Listado y alcance ───────────────────────────────

  public function testListingScopeMineAndTeam(): void
  {
    $own = $this->create();
    $this->login('202', '9');
    $other = $this->create([], 701);

    $mine = $this->service()->listing([]);
    self::assertSame([$other['id']], array_column($mine['rows'], 'id'), 'El cargo que no ve al equipo solo ve las suyas.');
    self::assertFalse($mine['team']);

    $this->login('303', '13');
    self::assertCount(2, $this->service()->listing([])['rows']);
    $portfolio = $this->service()->listing(['portafolio' => '1']);
    self::assertSame([], $portfolio['rows'], 'Mis cotizaciones del administrador: solo las suyas, aunque vea todo el equipo.');
    self::assertTrue($portfolio['mine']);
    self::assertSame([$own['id']], array_column($this->service()->listing(['cq_q' => '501', 'cq_empleado' => '101'])['rows'], 'id'));

    $_SESSION['scm_employee_id'] = '';
    $this->login('', '9');
    self::assertSame([], $this->service()->listing([])['rows'], 'Si no se sabe quién es, no se muestra nada.');
  }

  public function testViewUrlOnlyForOwnTeamOrTheTask(): void
  {
    $quote = $this->create();
    $this->login('202', '9');
    try {
      $this->service()->viewUrl($quote['id']);
      self::fail('No debe abrir la cotización de otra persona.');
    } catch (\RuntimeException $exception) {
      self::assertStringContainsString('permiso', $exception->getMessage());
    }
    self::assertStringContainsString('cotizacion.php?c=', $this->service()->viewUrl($quote['id'], 700), 'Desde la tarea ya validada sí.');
    $this->login('303', '13');
    self::assertStringContainsString('cotizacion.php?c=', $this->service()->viewUrl($quote['id']));
  }

  // ── Enlace público y vistas ─────────────────────────

  public function testPublicLinkIsSignedAndExpires(): void
  {
    $reference = PublicQuoteAccess::reference(42);
    self::assertSame(42, PublicQuoteAccess::verify($reference));
    self::assertSame(0, PublicQuoteAccess::verify(str_replace('42.', '43.', $reference)));
    self::assertSame(0, PublicQuoteAccess::verify(PublicQuoteAccess::reference(42, time() - 10)));
    self::assertSame(0, PublicQuoteAccess::verify('42'));
  }

  public function testPublicPageShowsPhotosComparisonAndNotesWithoutPrivateData(): void
  {
    $quote = $this->create(['observaciones' => 'Podemos visitar el sábado.']);
    $data = $this->service()->publicData($quote['id']);
    self::assertNotNull($data);
    self::assertSame(['https://img.example.test/9002.jpg'], array_values(array_diff(array_map(static fn(string $url): string => str_replace('http://', 'https://', $url), $data['inmuebles'][0]['fotos']), ['https://img.example.test/9001.jpg'])));
    self::assertSame(CommercialQuotesService::DEFAULT_RENT_NOTE, $data['notas'][0]);
    $html = PublicQuoteView::render($data, '/q.css', 'https://logo.test/l.png', '', PublicQuoteAccess::pdfUrl($quote['id']));
    self::assertStringContainsString('Comparación de los inmuebles', $html);
    self::assertStringContainsString('Descargar en PDF', $html);
    self::assertStringContainsString('&amp;formato=pdf', $html);
    self::assertStringContainsString('https://img.example.test/9001.jpg', $html, 'Las fotos http se muestran en https.');
    self::assertStringContainsString('Sus ventajas frente a las otras opciones', $html);
    self::assertStringContainsString('Podemos visitar el sábado.', $html);
    self::assertStringContainsString('wa.me/573000000101', $html);
    self::assertStringContainsString('Construimos confianza, protegemos su patrimonio.', $html);
    self::assertStringNotContainsString('Calle secreta', $html, 'La dirección exacta no es pública.');
    self::assertStringNotContainsString('Propietario reservado', $html);

    self::assertStringContainsString('no es válido', PublicQuoteView::render(null, '/q.css', '', 'Este enlace no es válido.'));
  }

  public function testSettingsAreEditableAndCanBeEmptied(): void
  {
    $settings = new Settings($this->db);
    CommercialQuotesService::saveSettings($settings, ['notas' => "Nota <b>uno</b>", 'nota_arriendo' => ''], 1);
    self::assertSame(['notas' => 'Nota uno', 'nota_arriendo' => ''], CommercialQuotesService::settingsFrom(new Settings($this->db)));
    $quote = $this->create();
    self::assertSame(['Nota uno'], $this->service()->publicData($quote['id'])['notas']);
  }

  public function testTaskFormAndResultsRender(): void
  {
    $data = $this->service()->formData(700);
    self::assertSame('Arriendo', $data['tipo']);
    self::assertSame('Laura Cliente', $data['cliente']);
    $form = CommercialQuotesView::taskForm($data);
    self::assertStringContainsString('data-cqt-task', $form);
    self::assertStringContainsString('data-commercial-return-case="700"', $form);
    $results = CommercialQuotesView::propertyResults($this->service()->searchProperties(['tipo' => 'Arriendo']));
    self::assertStringContainsString('Ir a actualizar', $results);
    self::assertSame(3, substr_count($results, 'data-cqt-toggle'), 'Solo los que se pueden cotizar tienen botón Agregar.');
    // "Ver ficha" abre la ficha completa del panel (la de Inmuebles), no el portal en otra pestaña.
    $withTask = CommercialQuotesView::propertyResults($this->service()->searchProperties(['tipo' => 'Arriendo']), 700);
    self::assertStringContainsString('data-commercial-property-detail="501" data-property-origin="cotizacion" data-ticket-pk="700">Ver ficha</button>', $withTask);
    self::assertStringNotContainsString('Ver ficha</a>', $withTask);

    // La ficha toma el nombre del propietario de su tabla cuando el inmueble lo trae vacío (solo con id_propietario).
    $this->db->insert('wp_jet_cct_propietarios', ['_ID' => 77, 'nombre' => 'Rosa Propietaria', 'documento' => '123']);
    $this->db->update('wp_jet_cct_inmuebles', ['propietario' => '', 'id_propietario' => '77'], ['codigo' => '502']);
    $detail = (new \SCM\Commercial\CommercialPropertiesRepository($this->db))->propertyDetail('502', false);
    self::assertSame('Rosa Propietaria', $detail['propietario']);
    self::assertSame('123', $detail['propietario_documento']);
    self::assertArrayNotHasKey('propietario_nombre_tabla', $detail);
    self::assertArrayNotHasKey('user_quotas', $detail, 'Sin la vista Inmuebles no se consultan destacados ni cupos.');
    self::assertSame('Propietario reservado', (new \SCM\Commercial\CommercialPropertiesRepository($this->db))->propertyDetail('501', false)['propietario'], 'Si el inmueble trae el nombre, se respeta.');

    $this->create();
    $again = CommercialQuotesView::taskForm($this->service()->formData(700));
    self::assertStringContainsString('Cotizaciones de esta tarea', $again);
    $listing = CommercialQuotesView::page([], $this->service(), CommercialQuotesDatabase::policy($this->db));
    self::assertStringContainsString('Cotizaciones de inmuebles', $listing);
    self::assertStringContainsString('data-cqt-view=', $listing);
  }

  // ── Mínimo de inmuebles y autorización de gerencia ──

  private function markManagers(): void
  {
    (new Settings($this->db))->set(CommercialInternalNotifications::SETTING, [CommercialQuotesNotifier::AUTH_EVENT => ['303']], 1);
  }

  /** @return array<string,mixed> Solicitud de 101 en la tarea 700 con dos inmuebles. */
  private function requestTwo(): array
  {
    return $this->create(['inmuebles' => ['501', '502'], 'motivo_autorizacion' => 'El cliente solo quiere comparar estos dos.']);
  }

  public function testAuthorizationIsRegisteredInPermissionsRouterAndNotifications(): void
  {
    self::assertSame(3, CommercialQuotesService::MIN_PROPERTIES);
    self::assertArrayHasKey(CommercialQuotesService::AUTHORIZE_ACTION, CommercialAccessPolicy::ACTIONS);
    self::assertContains(CommercialQuotesService::AUTHORIZE_ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS, 'Solo la tiene quien se marque (gerencia).');
    $groups = (new \ReflectionClassConstant(CommercialDashboardView::class, 'PERMISSION_ACTION_GROUPS'))->getValue();
    self::assertContains(CommercialQuotesService::AUTHORIZE_ACTION, $groups['Cotizaciones']);
    foreach (['commercial_quote_similar' => 'similar', 'commercial_quote_authorizations' => 'authorizations', 'commercial_quote_authorize' => 'authorize'] as $action => $method) {
      self::assertSame($method, CommercialActionRouter::QUOTE_ACTIONS[$action]);
    }
    self::assertContains(CommercialQuotesNotifier::AUTH_EVENT, CommercialInternalNotifications::events());
    self::assertSame(['correo', 'whatsapp'], CommercialInternalNotifications::offered(CommercialQuotesNotifier::AUTH_EVENT));
    self::assertSame(['tab' => 'cotizaciones', 'ca_estado' => 'pendiente'], StaffPanelLink::DESTINATIONS[StaffPanelLink::QUOTES_TO_AUTHORIZE]);
  }

  public function testFewerThanThreeNeedsAReasonAndOnlyCreatesARequest(): void
  {
    $this->markManagers();
    try {
      $this->create(['inmuebles' => ['501', '502']]);
      self::fail('Con menos de 3 inmuebles se pide el motivo.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('requiere autorización de gerencia', $exception->getMessage());
    }
    $result = $this->requestTwo();
    self::assertTrue($result['pendiente']);
    self::assertSame(1, $result['notificados']);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_cotizacion_inmuebles'), 'No se crea la cotización: el portal y los reportes leen esa tabla.');
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble'));
    $request = $this->db->getRow('SELECT * FROM wp_scm_quote_authorizations WHERE id = ?', [$result['solicitud']]);
    self::assertSame('pendiente', $request['estado']);
    self::assertSame('101', $request['id_empleado']);
    self::assertSame('501,502', $request['inmuebles']);

    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 700');
    self::assertSame('Nuevo', $task['estado_comercial'], 'Sigue igual hasta que se envíe la cotización.');
    self::assertNotEmpty($task['fecha_actualizacion']);
    self::assertNotEmpty($task['cct_modified'], 'Marca las dos fechas de la tarea.');
    $note = (string) $this->db->getVar("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '700' ORDER BY _ID DESC LIMIT 1");
    self::assertStringContainsString('Solicitó autorización a gerencia (#' . $result['solicitud'] . ')', $note);
    self::assertStringContainsString('El cliente solo quiere comparar estos dos.', $note);

    // Nada al cliente: solo el aviso a gerencia (los marcados en Notificaciones internas).
    self::assertCount(1, $this->emails);
    self::assertSame(['303@example.test'], $this->emails[0]['to']);
    self::assertStringContainsString('Autorizar cotización con 2 inmuebles en arriendo', $this->emails[0]['subject']);
    self::assertCount(1, $this->whatsapps);
    self::assertSame('+573000000303', $this->whatsapps[0]['phone']);
    self::assertSame(CommercialQuotesNotifier::TEMPLATE_AUTH_REQUESTED, $this->whatsapps[0]['template']);
    $components = array_column($this->whatsapps[0]['components'], null, 'type');
    self::assertSame(['Coordinación', '700', '2 inmuebles en arriendo (501, 502)', 'Laura Cliente', 'El cliente solo quiere comparar estos dos.', 'Consultora Uno · Correo: 101@example.test · Celular: 3000000101'], array_column($components['body']['parameters'], 'text'));
    self::assertSame(['destination' => StaffPanelLink::QUOTES_TO_AUTHORIZE, 'employee' => '303', 'record' => $result['solicitud']], StaffPanelLink::verify($components['button']['parameters'][0]['text']), 'Enlace firmado de la persona a esa solicitud.');
    self::assertStringContainsString('/index.php?tab=cotizaciones&amp;ca_estado=pendiente&amp;ca_id=' . $result['solicitud'] . '"', $this->emails[0]['html'], 'El correo también abre esa solicitud.');

    try {
      $this->requestTwo();
      self::fail('Una tarea no tiene dos solicitudes pendientes.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('ya tiene una solicitud de autorización pendiente', $exception->getMessage());
    }
  }

  public function testManagerAuthorizesAndTheQuoteGoesOutInTheConsultantsName(): void
  {
    $this->markManagers();
    $request = $this->requestTwo();
    try {
      $this->service()->answerAuthorization($request['solicitud'], ['decision' => 'autorizar']);
      self::fail('El consultor/a no se autoriza a sí mismo.');
    } catch (\RuntimeException $exception) {
      self::assertStringContainsString('No tienes permiso', $exception->getMessage());
    }
    $this->emails = $this->whatsapps = [];
    $this->login('303', '13');
    $answer = $this->service()->answerAuthorization($request['solicitud'], ['decision' => 'autorizar', 'respuesta' => 'Adelante.']);
    self::assertSame('autorizada', $answer['estado']);
    $quote = $this->db->getRow('SELECT * FROM wp_jet_cct_cotizacion_inmuebles WHERE _ID = ?', [$answer['id_cotizacion']]);
    self::assertSame(serialize(['501', '502']), $quote['inmuebles']);
    self::assertSame('101', $quote['id_empleado'], 'A nombre de quien la pidió.');
    self::assertSame('101', $quote['cct_author_id']);
    self::assertSame('Mostrando', $this->db->getVar('SELECT estado_comercial FROM wp_jet_cct_tickets WHERE _ID = 700'));
    $row = $this->db->getRow('SELECT * FROM wp_scm_quote_authorizations WHERE id = ?', [$request['solicitud']]);
    self::assertSame('autorizada', $row['estado']);
    self::assertSame('303', $row['revisado_por']);
    self::assertSame($answer['id_cotizacion'], (int) $row['id_cotizacion']);
    $notes = implode("\n", $this->db->getCol("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '700'"));
    self::assertStringContainsString('autorizada por Coordinación', $notes);

    self::assertSame('laura@example.test', $this->emails[0]['to'], 'La cotización le llega al cliente.');
    $answered = array_values(array_filter($this->whatsapps, static fn(array $message): bool => $message['template'] === CommercialQuotesNotifier::TEMPLATE_AUTH_ANSWERED));
    self::assertCount(1, $answered);
    self::assertSame('+573000000101', $answered[0]['phone'], 'Quien la pidió recibe la respuesta por WhatsApp.');
    $components = array_column($answered[0]['components'], null, 'type');
    self::assertStringStartsWith('Autorizada: se envió la cotización #' . $answer['id_cotizacion'], $components['body']['parameters'][3]['text']);
    self::assertSame(['id' => 700, 'employee' => '101'], array_intersect_key((array) \SCM\Support\StaffTaskLink::verify($components['button']['parameters'][0]['text']), ['id' => 1, 'employee' => 1]));
    $mail = array_values(array_filter($this->emails, static fn(array $email): bool => str_contains($email['subject'], 'autorizada')));
    self::assertSame(['101@example.test'], $mail[0]['to'], 'Quien respondió no se copia a sí mismo.');

    try {
      $this->service()->answerAuthorization($request['solicitud'], ['decision' => 'rechazar', 'respuesta' => 'Ya no aplica para esta tarea.']);
      self::fail('Una solicitud respondida no se responde otra vez.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('ya está autorizada', $exception->getMessage());
    }
  }

  public function testRejectionNeedsAReasonAndAPropertyThatChangedBlocksTheAuthorization(): void
  {
    $request = $this->requestTwo();
    $this->login('303', '13');
    try {
      $this->service()->answerAuthorization($request['solicitud'], ['decision' => 'rechazar', 'respuesta' => 'No']);
      self::fail('Rechazar pide el motivo.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('por qué la rechazas', $exception->getMessage());
    }
    // Si un inmueble dejó de estar público mientras gerencia respondía, no se envía.
    $this->db->update('wp_jet_cct_inmuebles', ['estado' => 'Arrendado'], ['codigo' => '502']);
    try {
      $this->service()->answerAuthorization($request['solicitud'], ['decision' => 'autorizar']);
      self::fail('No se autoriza con un inmueble que ya no está público.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('No se puede autorizar: El inmueble 502 no está público', $exception->getMessage());
    }
    self::assertSame('pendiente', $this->db->getVar('SELECT estado FROM wp_scm_quote_authorizations WHERE id = ?', [$request['solicitud']]));
    $answer = $this->service()->answerAuthorization($request['solicitud'], ['decision' => 'rechazar', 'respuesta' => 'Agrega al menos un similar.']);
    self::assertSame('rechazada', $answer['estado']);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_cotizacion_inmuebles'));
    self::assertStringContainsString('rechazó la solicitud de autorización', (string) $this->db->getVar("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '700' ORDER BY _ID DESC LIMIT 1"));
    $rejected = array_values(array_filter($this->whatsapps, static fn(array $message): bool => $message['template'] === CommercialQuotesNotifier::TEMPLATE_AUTH_ANSWERED));
    self::assertSame('Agrega al menos un similar.', array_column(array_column($rejected[0]['components'], null, 'type')['body']['parameters'], 'text')[4]);
  }

  public function testWhoCanAuthorizeSendsDirectlyWithAReasonAndAFullQuoteCancelsThePendingRequest(): void
  {
    $request = $this->requestTwo();
    // Una cotización completa en la misma tarea reemplaza la solicitud pendiente.
    $full = $this->create();
    self::assertFalse($full['pendiente']);
    self::assertSame('anulada', $this->db->getVar('SELECT estado FROM wp_scm_quote_authorizations WHERE id = ?', [$request['solicitud']]));

    $this->login('303', '13');
    try {
      $this->create(['inmuebles' => ['501']]);
      self::fail('Gerencia también deja el motivo.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('escribe el motivo', $exception->getMessage());
    }
    $direct = $this->create(['inmuebles' => ['501'], 'motivo_autorizacion' => 'Cliente de confianza, solo este.']);
    self::assertFalse($direct['pendiente']);
    self::assertGreaterThan(0, $direct['id']);
    self::assertStringContainsString('autorizada por Coordinación. Motivo: Cliente de confianza, solo este.', implode("\n", $this->db->getCol("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '700'")));
  }

  public function testConsultedPropertyGoesFirstMarkedInTheViewAndPdf(): void
  {
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble' => '502'], ['_ID' => 700]);
    $result = $this->create();
    $quote = $this->db->getRow('SELECT * FROM wp_jet_cct_cotizacion_inmuebles WHERE _ID = ?', [$result['id']]);
    self::assertSame(serialize(['502', '501', '508']), $quote['inmuebles'], 'El consultado va de primero.');
    self::assertSame('502', $quote['inmueble_consultado']);
    $data = $this->service()->publicData($result['id']);
    self::assertSame([true, false, false], array_column($data['inmuebles'], 'consultado'));
    self::assertSame(1, substr_count(PublicQuoteView::render($data, '/q.css', '', ''), 'El inmueble por el que consultó'));
    self::assertSame(1, substr_count((string) $this->pdfHtml, 'El inmueble por el que consultó'));
  }

  public function testSimilarPropertiesShareTypeCityAndPriceRangeSameNeighborhoodFirst(): void
  {
    self::assertSame(['base' => null, 'items' => []], $this->service()->similarProperties(700, 'Arriendo'), 'Sin inmueble consultado no hay sugerencias.');
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble' => '501'], ['_ID' => 700]);
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => '509', 'estado' => 'Publico', 'tipo_negocio' => 'Arriendo', 'tipo_inmueble' => 'Apartamento', 'barrio' => 'Crespo', 'ciudad' => 'Cartagena', 'precio_arriendo' => '2.450.000', 'fecha_actualizacion' => (string) time()]);
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => '510', 'estado' => 'Publico', 'tipo_negocio' => 'Arriendo', 'tipo_inmueble' => 'Apartamento', 'barrio' => 'Manga', 'ciudad' => 'Cartagena', 'precio_arriendo' => '3.100.000', 'fecha_actualizacion' => (string) time()]);
    $result = $this->service()->similarProperties(700, 'Arriendo');
    self::assertSame('501', $result['base']['codigo']);
    self::assertTrue($result['base']['quotable']);
    // 508 (Manga, 2.700.000) antes que 509 (Crespo, más cerca de precio); 502 es casa, 503 vencido y 510 pasa del 20 %.
    self::assertSame(['508', '509'], array_column($result['items'], 'codigo'));
    $html = CommercialQuotesView::similar($result, 700);
    self::assertStringContainsString('El cliente preguntó por el #501', $html);
    self::assertSame(1, substr_count($html, 'Consultado por el cliente'));
    self::assertSame(1, substr_count($html, 'Mismo barrio'));

    $form = CommercialQuotesView::taskForm($this->service()->formData(700));
    self::assertStringContainsString('data-consultado="501"', $form);
    self::assertStringContainsString('data-min="3"', $form);
    self::assertStringContainsString('data-cqt-similar', $form);
    self::assertStringContainsString('name="motivo_autorizacion"', $form);
  }

  public function testAuthorizationListingScopeAndButtons(): void
  {
    $request = $this->requestTwo();
    $this->login('202', '9');
    self::assertSame([], $this->service()->authorizationListing([])['rows'], 'Otro consultor/a no ve las solicitudes ajenas.');
    self::assertStringNotContainsString('Autorizaciones de gerencia', CommercialQuotesView::page([], $this->service(), CommercialQuotesDatabase::policy($this->db)), 'Sin solicitudes ni permiso no sale el bloque.');

    $this->login('101', '9');
    $own = CommercialQuotesView::page([], $this->service(), CommercialQuotesDatabase::policy($this->db));
    self::assertStringContainsString('Autorizaciones de gerencia', $own);
    self::assertStringContainsString('Esperando a gerencia', $own);
    self::assertStringNotContainsString('data-cqt-authorize', $own);

    $this->login('303', '13');
    $listing = $this->service()->authorizationListing([]);
    self::assertSame([$request['solicitud']], array_column($listing['rows'], 'id'));
    self::assertSame(1, $listing['counts']['pendiente']);
    $page = CommercialQuotesView::page(['ca_estado' => 'pendiente'], $this->service(), CommercialQuotesDatabase::policy($this->db));
    self::assertStringContainsString('data-cqt-authorize="' . $request['solicitud'] . '" data-decision="autorizar"', $page);
    self::assertStringContainsString('data-cqt-authorize="' . $request['solicitud'] . '" data-decision="rechazar"', $page);
    self::assertSame([], $this->service()->authorizationListing(['portafolio' => '1'])['rows'], 'Mis cotizaciones de gerencia: solo las suyas.');

    // Desde el aviso (ca_id) la solicitud sale resaltada; ya respondida, se abre su estado con el aviso.
    self::assertStringContainsString('<tr class="is-target" data-cqt-auth-target>', CommercialQuotesView::page(['ca_id' => (string) $request['solicitud']], $this->service(), CommercialQuotesDatabase::policy($this->db)));
    $this->service()->answerAuthorization($request['solicitud'], ['decision' => 'rechazar', 'respuesta' => 'Agrega al menos un similar.']);
    $answered = $this->service()->authorizationListing(['ca_id' => (string) $request['solicitud'], 'ca_estado' => 'pendiente']);
    self::assertSame('rechazada', $answered['estado']);
    self::assertSame('La solicitud #' . $request['solicitud'] . ' ya está rechazada por Coordinación: no hay nada pendiente.', $answered['aviso']);
    $this->login('202', '9');
    self::assertSame(0, $this->service()->authorizationListing(['ca_id' => (string) $request['solicitud']])['objetivo'], 'Una solicitud ajena no se abre.');
  }

  public function testPanelLinkToOneRequestIsSignedWithItsNumber(): void
  {
    $reference = StaffPanelLink::reference(StaffPanelLink::QUOTES_TO_AUTHORIZE, '303', null, 12);
    self::assertStringStartsWith('cotizaciones_por_autorizar-12.', $reference);
    self::assertSame(['destination' => StaffPanelLink::QUOTES_TO_AUTHORIZE, 'employee' => '303', 'record' => 12], StaffPanelLink::verify($reference));
    self::assertNull(StaffPanelLink::verify(str_replace('-12.', '-13.', $reference)), 'Cambiar el número rompe la firma.');
    self::assertSame(['destination' => StaffPanelLink::QUOTES_TO_AUTHORIZE, 'employee' => '303'], StaffPanelLink::verify(StaffPanelLink::reference(StaffPanelLink::QUOTES_TO_AUTHORIZE, '303')), 'Sin número, la lista.');
    self::assertSame('https://panel.test/public/index.php?tab=cotizaciones&ca_estado=pendiente&ca_id=12', StaffPanelLink::openUrl(StaffPanelLink::QUOTES_TO_AUTHORIZE, 12));
    $this->expectException(\InvalidArgumentException::class);
    StaffPanelLink::reference('destacados_pendientes', '303', null, 5);
  }
}
