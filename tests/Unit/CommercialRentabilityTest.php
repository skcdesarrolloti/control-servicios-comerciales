<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Tools\RentabilityCalculator;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialRentabilityView;
use SCM\Views\CommercialToolsView;

/** Herramientas › Inteligencia inmobiliaria y popup de inmuebles sin avalúo catastral. */
final class CommercialRentabilityTest extends TestCase
{
  private Database $db;
  private Settings $settings;
  private array $previous;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_user_id' => 1, 'scm_employee_id' => '5', 'scm_user_cargo' => '9'];
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles(_ID INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, barrio TEXT, direccion TEXT, estado TEXT, id_funcionario TEXT, funcionario TEXT, precio_arriendo TEXT, precio_venta TEXT, fecha_actualizacion TEXT, fecha_publicacion TEXT, cct_modified TEXT)');
    // Como en producción: el avalúo no está en el CCT sino en la meta avaluo-catastral del post (post_id = código).
    $pdo->exec('CREATE TABLE wp_postmeta(meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)');
    $this->db = new Database($pdo);
    $this->settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    foreach ([
      // El ejemplo del libro: arriendo con avalúo de $129.200.000 y canon de $1.100.000.
      ['101', 'Apartamento', 'Arriendo', 'Manga', 'Publico', '5', 'Laura Consultora', '129.200.000', '1.100.000', ''],
      // Venta del libro: ofertado en $180.000.000.
      ['102', 'Casa', 'Venta', 'Crespo', 'Publico', '8', 'Pedro Consultor', '129200000', '', '180000000'],
      // Arriendo o venta: el valor comercial es el precio ofertado.
      ['103', 'Local', 'Arriendo/Venta', 'Centro', 'Publico', '5', 'Laura Consultora', '100000000', '1000000', '200000000'],
      ['104', 'Apartamento', 'Arriendo', 'Manga', 'Publico', '5', 'Laura Consultora', '', '1500000', ''],
      ['105', 'Casa', 'Venta', 'Crespo', 'Publicado', '8', 'Pedro Consultor', '0', '', '300000000'],
      // No públicos: no entran en nada.
      ['106', 'Casa', 'Arriendo', 'Manga', 'Arrendado', '5', 'Laura Consultora', '', '2000000', ''],
      ['107', 'Casa', 'Arriendo', 'Manga', 'En borrador', '8', 'Pedro Consultor', '', '2000000', ''],
    ] as [$code, $type, $business, $barrio, $state, $employee, $name, $cadastral, $rent, $sale]) {
      $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => $code, 'tipo_inmueble' => $type, 'tipo_negocio' => $business, 'barrio' => $barrio, 'direccion' => 'Calle ' . $code, 'estado' => $state, 'id_funcionario' => $employee, 'funcionario' => $name, 'precio_arriendo' => $rent, 'precio_venta' => $sale]);
      if ($cadastral !== '') $this->db->insert('wp_postmeta', ['post_id' => (int) $code, 'meta_key' => RentabilityCalculator::APPRAISAL_META, 'meta_value' => $cadastral]);
    }
    // Fechas: 101 actualizado con «Actualizar inmueble» y con fecha de avalúo; 104 solo publicado.
    $this->db->update('wp_jet_cct_inmuebles', ['fecha_actualizacion' => (string) mktime(10, 0, 0, 11, 20, 2026), 'fecha_publicacion' => (string) mktime(10, 0, 0, 1, 5, 2026), 'cct_modified' => '2026-12-01 10:00:00'], ['codigo' => '101']);
    $this->db->update('wp_jet_cct_inmuebles', ['fecha_publicacion' => '', 'cct_modified' => '2026-10-03 09:00:00'], ['codigo' => '104']);
    $this->db->insert('wp_postmeta', ['post_id' => 101, 'meta_key' => RentabilityCalculator::APPRAISAL_DATE_META, 'meta_value' => '2026-02-15']);
    $this->db->insert('wp_postmeta', ['post_id' => 101, 'meta_key' => \SCM\Commercial\CommercialPropertyEntryService::PRICE_CHANGED_META, 'meta_value' => (string) mktime(9, 0, 0, 12, 2, 2026)]);
    $this->db->insert('wp_postmeta', ['post_id' => 101, 'meta_key' => \SCM\Commercial\CommercialPropertyEntryService::APPRAISAL_CHANGED_META, 'meta_value' => (string) mktime(9, 0, 0, 3, 1, 2026)]);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previous;
  }

  public function testFormulasMatchTheWorkbook(): void
  {
    $rent = RentabilityCalculator::compute(['tipo_negocio' => 'Arriendo', 'avaluo_catastral' => '129200000', 'precio_arriendo' => '1100000'], RentabilityCalculator::DEFAULTS);
    self::assertSame('arriendo', $rent['gestion']);
    self::assertEqualsWithDelta(161500000, $rent['valor_comercial'], 0.01);
    self::assertEqualsWithDelta(13200000, $rent['renta_anual'], 0.01);
    self::assertEqualsWithDelta(0.081733746, $rent['renta_bruta'], 1e-8);
    self::assertEqualsWithDelta(990000, $rent['canon_ajustado'], 0.01);
    self::assertEqualsWithDelta(11880000, $rent['renta_ajustada_anual'], 0.01);
    self::assertEqualsWithDelta(0.073560372, $rent['renta_ajustada'], 1e-8);
    self::assertSame($rent['renta_ajustada'], $rent['rentabilidad']);
    self::assertNull($rent['diferencia']);
    self::assertSame(['8,17 %', '7,36 %'], [RentabilityCalculator::percent($rent['renta_bruta']), RentabilityCalculator::percent($rent['renta_ajustada'])]);

    $sale = RentabilityCalculator::compute(['tipo_negocio' => 'Venta', 'avaluo_catastral' => '129200000', 'precio_venta' => '180000000'], RentabilityCalculator::DEFAULTS);
    self::assertEqualsWithDelta(0.393188854, $sale['diferencia'], 1e-8);
    self::assertSame('39,32 %', RentabilityCalculator::percent($sale['rentabilidad']));
    self::assertNull($sale['renta_bruta']);

    // Arriendo o venta: sin inferencia; la renta va sobre el precio ofertado.
    $both = RentabilityCalculator::compute(['tipo_negocio' => 'Arriendo y Venta', 'avaluo_catastral' => '100000000', 'precio_arriendo' => '1000000', 'precio_venta' => '200000000'], RentabilityCalculator::DEFAULTS);
    self::assertSame('arriendo_venta', $both['gestion']);
    self::assertEqualsWithDelta(200000000, $both['valor_comercial'], 0.01);
    self::assertEqualsWithDelta(0.054, $both['renta_ajustada'], 1e-9);
    self::assertEqualsWithDelta(1.0, $both['diferencia'], 1e-9);

    // Sin avalúo no hay renta de arriendo ni diferencia.
    self::assertNull(RentabilityCalculator::compute(['tipo_negocio' => 'Arriendo', 'avaluo_catastral' => '', 'precio_arriendo' => '1000000'], RentabilityCalculator::DEFAULTS)['rentabilidad']);
    // Con otros porcentajes de Configuración.
    $custom = RentabilityCalculator::compute(['tipo_negocio' => 'Arriendo', 'avaluo_catastral' => '100000000', 'precio_arriendo' => '1000000'], ['inferencia' => 100.0, 'descuento' => 0.0]);
    self::assertEqualsWithDelta(0.12, $custom['renta_ajustada'], 1e-9);
    self::assertSame([7.5, null, -2.0], [RentabilityCalculator::percentInput('7,5 %'), RentabilityCalculator::percentInput(''), RentabilityCalculator::percentInput('-2')]);
  }

  public function testListingFiltersByRangeAndBusiness(): void
  {
    $this->db->insert('wp_postmeta', ['post_id' => 101, 'meta_key' => RentabilityCalculator::APPRAISAL_META, 'meta_value' => '']);
    $this->db->insert('wp_postmeta', ['post_id' => 104, 'meta_key' => 'cedula-catastral', 'meta_value' => '999']);
    $service = new RentabilityCalculator($this->db, $this->settings);
    self::assertSame(['102', '101', '103'], array_column($service->listing([])['rows'], 'codigo'), 'Públicos con datos, de mayor a menor.');
    self::assertSame(['101', '103'], array_column($service->listing(['desde' => '5', 'hasta' => '8'])['rows'], 'codigo'));
    self::assertSame(['101'], array_column($service->listing(['desde' => '7', 'hasta' => '7,5', 'gestion' => 'arriendo'])['rows'], 'codigo'));
    self::assertSame(['103'], array_column($service->listing(['gestion' => 'arriendo_venta'])['rows'], 'codigo'));
    // El rango al revés se ordena; en venta se compara la diferencia frente al avalúo.
    self::assertSame(['102'], array_column($service->listing(['desde' => '40', 'hasta' => '30', 'gestion' => 'venta'])['rows'], 'codigo'));
    $sales = $service->listing(['gestion' => 'venta']);
    self::assertSame(1, $sales['sin_calculo'], 'La venta sin avalúo no se puede calcular.');
    self::assertSame([], $service->listing(['desde' => '50'])['rows']);
    // Fecha de actualización (la de «Actualizar inmueble» antes que la edición) y fecha del avalúo.
    $first = $service->listing(['gestion' => 'arriendo'])['rows'][0];
    self::assertSame(['101', '20/11/2026', '15/02/2026', '02/12/2026', '01/03/2026'], [$first['codigo'], date('d/m/Y', $first['actualizado']), date('d/m/Y', $first['fecha_avaluo']), date('d/m/Y', $first['cambio_precio']), date('d/m/Y', $first['cambio_avaluo'])]);
  }

  public function testMissingAppraisalIsPersonalOrTeam(): void
  {
    $service = new RentabilityCalculator($this->db, $this->settings);
    $mine = $service->missingAppraisal('5');
    self::assertSame([['104'], false], [array_column($mine['rows'], 'codigo'), $mine['team']]);
    $team = $service->missingAppraisal(null);
    self::assertSame(['104', '105'], array_column($team['rows'], 'codigo'));
    self::assertSame([['id' => '5', 'nombre' => 'Laura Consultora', 'total' => 1], ['id' => '8', 'nombre' => 'Pedro Consultor', 'total' => 1]], $team['people']);
    // Si no se sabe quién es la persona, nada.
    self::assertSame(0, $service->missingAppraisal('')['total']);
  }

  public function testPermissionsAndScope(): void
  {
    self::assertArrayHasKey('calculadora_rentabilidad', CommercialAccessPolicy::SUBVIEWS['herramientas']);
    self::assertArrayHasKey(RentabilityCalculator::TEAM_ACTION, CommercialAccessPolicy::ACTIONS);
    self::assertContains(RentabilityCalculator::TEAM_ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertSame('calculadora_rentabilidad', CommercialAccessPolicy::normalizeToolTab(['tab' => 'calculadora_rentabilidad'])['herramienta']);

    $consultant = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    self::assertTrue($consultant->canSubview('herramientas', 'calculadora_rentabilidad'));
    self::assertFalse($consultant->canAct(RentabilityCalculator::TEAM_ACTION));
    self::assertSame('5', RentabilityCalculator::scopeFor($consultant));

    $_SESSION['scm_user_cargo'] = '11';
    $manager = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    self::assertNull(RentabilityCalculator::scopeFor($manager));

    // Un cargo con sus herramientas ya guardadas no recibe la nueva hasta que se marque.
    $_SESSION['scm_user_cargo'] = '9';
    $this->settings->set('commercial_permissions', ['9' => ['views' => ['herramientas'], 'subviews' => ['herramientas' => ['calculadora_mercado']], 'actions' => []]], 1);
    $this->settings->refresh();
    self::assertFalse((new CommercialAccessPolicy($this->settings, $this->db, ['11']))->canSubview('herramientas', 'calculadora_rentabilidad'));
  }

  public function testViewAndHomePopup(): void
  {
    $consultant = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    $html = CommercialToolsView::render('calculadora_rentabilidad', null, 'https://panel.test', CommercialToolsView::context('calculadora_rentabilidad', $consultant, $this->db, $this->settings, ['renta_desde' => '7', 'renta_hasta' => '8', 'gestion' => 'arriendo']));
    self::assertStringContainsString('data-commercial-tool="calculadora_rentabilidad"', $html);
    // Sin avalúo: un botón que abre el mismo popup del Inicio, sin abrirse solo.
    self::assertStringContainsString('data-commercial-open-advisory="avaluo_catastral"', $html);
    self::assertStringContainsString('data-commercial-advisory-modal="avaluo_catastral" data-auto-open="0"', $html);
    self::assertStringNotContainsString('Ver Oportunidades de renta', $html);
    // Sin rango ni gestión no se lista nada.
    $start = CommercialToolsView::render('calculadora_rentabilidad', null, 'https://panel.test', CommercialToolsView::context('calculadora_rentabilidad', $consultant, $this->db, $this->settings, []));
    self::assertStringContainsString('data-rentability-start', $start);
    self::assertStringNotContainsString('data-rentability-row=', $start);
    self::assertStringNotContainsString('data-rentability-total', $start);
    // Encabezado: la sección y, debajo, la pestaña abierta con su descripción y el conteo.
    self::assertStringContainsString('data-intelligence-back', $html);
    self::assertStringContainsString('tab=inteligencia_inmobiliaria', $html);
    self::assertMatchesRegularExpression('/data-intelligence-section="calculadora_rentabilidad".*<h1[^>]*>Oportunidades de renta<\/h1><span[^>]*data-rentability-total>1 inmueble</', $html);
    self::assertStringNotContainsString('tab=mapa_barrios', $html, 'No lleva la pestaña del mapa: se entra desde Inteligencia inmobiliaria.');
    self::assertStringContainsString('Cómo se calcula', $html);
    self::assertStringContainsString('data-rentability-row="101"', $html);
    self::assertStringNotContainsString('data-rentability-row="103"', $html);
    self::assertStringContainsString('value="7"', $html);
    self::assertStringContainsString('<option value="arriendo" selected>', $html);
    self::assertStringContainsString('7,36 %', $html);
    self::assertStringContainsString('$ 161.500.000', $html);
    // El código abre la ficha del inmueble y se ve cuándo se actualizó y la fecha del avalúo.
    self::assertStringContainsString('data-commercial-property-detail="101"', $html);
    self::assertStringContainsString('data-commercial-property-detail="104"', $html);
    self::assertStringContainsString('20/11/2026', $html);
    self::assertStringContainsString('Fecha del avalúo: 15/02/2026', $html);
    self::assertStringContainsString('Cambio de precio: <span class="text-on-surface">02/12/2026</span>', $html);
    self::assertStringContainsString('Cambio de avalúo: <span class="text-on-surface">01/03/2026</span>', $html);
    self::assertStringContainsString('sin registro', $html, 'Sin cambio registrado (antes de que el panel lo guardara).');
    self::assertStringContainsString('03/10/2026', $html, 'Sin actualización ni publicación, la última edición.');
    // Sin avalúo: solo los suyos y sin columna de consultor/a.
    self::assertStringContainsString('data-rentability-missing-row="104"', $html);
    self::assertStringNotContainsString('data-rentability-missing-row="105"', $html);
    self::assertStringNotContainsString('data-rentability-people', $html);
    // La fila abre la ficha y «Actualizar inmueble» aquí mismo (el consultor sin permiso de actualizar solo ve la ficha).
    self::assertStringNotContainsString('property_subtab=', $html);
    self::assertStringContainsString('data-commercial-property-detail="104" aria-label="Ficha del inmueble #104"', $html);
    self::assertSame($consultant->canAct('inmueble_actualizar'), str_contains($html, 'data-commercial-property-operation="actualizar" data-property-code="104"'));

    $team = (new RentabilityCalculator($this->db))->missingAppraisal(null);
    $popup = CommercialRentabilityView::popup($team, 'https://panel.test', true);
    self::assertStringContainsString('data-commercial-advisory-modal="avaluo_catastral" data-auto-open="1"', $popup);
    self::assertStringContainsString('Total global del equipo', $popup);
    self::assertStringContainsString('data-rentability-people', $popup);
    self::assertStringContainsString('Pedro Consultor', $popup);
    self::assertStringContainsString('tab=calculadora_rentabilidad', $popup);
    // El popup nombra la pestaña a la que lleva.
    self::assertStringContainsString('Oportunidades de renta · Total global del equipo', $popup);
    self::assertStringContainsString('<span>Ver Oportunidades de renta</span>', $popup);
    // Ver la ficha y actualizar desde el popup, sin ir a Inmuebles.
    self::assertStringContainsString('data-commercial-property-operation="actualizar" data-property-code="105"', $popup);
    self::assertStringContainsString('data-commercial-property-detail="105" aria-label="Ficha del inmueble #105"', $popup);
    self::assertStringNotContainsString('arrow_forward</span></a></td>', $popup);
    self::assertSame('', CommercialRentabilityView::popup(['rows' => [], 'total' => 0, 'people' => [], 'team' => false], 'https://panel.test'), 'Sin pendientes no hay popup.');
    // Sin permiso de actualizar, solo la ficha.
    self::assertStringNotContainsString('data-commercial-property-operation', CommercialRentabilityView::popup($team, 'https://panel.test', false));
  }

  public function testAFailedQueryIsShownAsAnError(): void
  {
    $this->db->pdo()->exec('DROP TABLE wp_postmeta');
    $policy = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    $html = CommercialRentabilityView::render(CommercialRentabilityView::context($policy, $this->db, $this->settings, []), 'https://panel.test');
    self::assertStringContainsString('data-rentability-error', $html);
    self::assertStringNotContainsString('Todos los inmuebles públicos tienen su avalúo catastral', $html);
    self::assertStringNotContainsString('data-rentability-missing', $html);
  }

  public function testSettingsAreValidated(): void
  {
    self::assertSame(RentabilityCalculator::DEFAULTS, RentabilityCalculator::settingsFrom($this->settings));
    self::assertSame('Inteligencia inmobiliaria guardada.', RentabilityCalculator::saveSettings($this->settings, ['inferencia' => '75,5', 'descuento' => '12'], 1));
    self::assertSame(['inferencia' => 75.5, 'descuento' => 12.0], RentabilityCalculator::settingsFrom($this->settings));
    $this->expectException(\InvalidArgumentException::class);
    RentabilityCalculator::saveSettings($this->settings, ['inferencia' => '0', 'descuento' => '10'], 1);
  }
}
