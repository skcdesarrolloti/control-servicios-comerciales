<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Tools\PropertyMapService;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialPropertyMapView;
use SCM\Views\CommercialRentabilityView;
use SCM\Views\CommercialToolsView;

/** Herramientas › Inteligencia inmobiliaria › Mapa de barrios 3D. */
final class CommercialPropertyMapTest extends TestCase
{
  /** Códigos de los territorios MIDAS 2025 en public/assets/data/cartagena-barrios.geojson. */
  private const BOCAGRANDE = 'b14';
  private const CRESPO = 'b11';
  private const EL_BOSQUE = 'b1';

  private Database $db;
  private Settings $settings;
  private array $previous;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_user_id' => 1, 'scm_employee_id' => '5', 'scm_user_cargo' => '9'];
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles(_ID INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, barrio TEXT, ciudad TEXT, ruta TEXT, latitud TEXT, longitud TEXT, estado TEXT, id_funcionario TEXT, funcionario TEXT, precio_arriendo TEXT, precio_venta TEXT, destinacion TEXT, area_construida TEXT, area_privada TEXT, area_terreno TEXT, pertenece_copropiedad TEXT, cct_modified TEXT)');
    $pdo->exec('CREATE TABLE wp_postmeta(meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_historial_del_inmueble(_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, id_empleado TEXT, id_inmueble TEXT, fecha INTEGER, tipo_reporte TEXT, observacion TEXT, funcionario TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_contratos_arrendamiento(_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_inmueble TEXT, estado TEXT, fin_contrato INTEGER, valor_canon TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios(_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_empleado TEXT, nombre TEXT, activo TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)');
    // Catálogo de barrios (Configuración › Ubicaciones): Mompox con las coordenadas en grados; Manga sin coordenadas.
    $pdo->exec('CREATE TABLE wp_jet_cct_barrios(_ID INTEGER PRIMARY KEY AUTOINCREMENT, barrio TEXT, ciudad TEXT, departamento TEXT, pais TEXT, ruta_asignada TEXT, latitud TEXT, longitud TEXT, codigo_postal TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_barrios(barrio, ciudad, departamento, pais, ruta_asignada, latitud, longitud, codigo_postal) VALUES ('La Plazuela', 'Cartagena', 'Bolivar', 'Colombia', '9', '10.3890811', '-75.4781153', '130027'), ('Mompox', '', '', '', '', '9.239° N', '-74.425° O', '132560'), ('Manga', 'Cartagena', 'Bolivar', 'Colombia', '4', '', '', '130001')");
    $this->db = new Database($pdo);
    $this->settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    foreach ([
      // Arriendo público con coordenadas en Bocagrande (de la persona).
      ['201', 'Apartamento', 'Arriendo', 'Bocagrande', '10.4001421', '-75.5568492', 'Publico', '5', '2500000', ''],
      // Venta sin coordenadas: por el nombre «Bosque» (alias de El Bosque).
      ['202', 'Casa', 'Venta', 'Bosque', '', '', 'Publicado', '8', '', '350000000'],
      // Arrendado por contrato entregado, con las coordenadas al revés y coma decimal.
      ['203', 'Apartamento', 'Arriendo', 'Crespo', '-75,5176391', '10,4464534', 'Arrendado', '8', '1800000', ''],
      // Su último contrato ya se recibió: ni público ni arrendado, no sale.
      ['204', 'Casa', 'Arriendo', 'Manga', '', '', 'Arrendado', '8', '', ''],
      // Arriendo o venta publicado con contrato entregado: arrendado y también publicado.
      ['205', 'Local', 'Arriendo/Venta', 'Manga', '', '', 'Publico', '5', '3000000', '500000000'],
      // Solo venta con contrato entregado: se vende arrendado, sigue en venta.
      ['206', 'Apartamento', 'Venta', 'Crespo', '10.4464534', '-75.5176391', 'Publico', '8', '', '420000000'],
      // Turbaco: fuera de los barrios de Cartagena.
      ['207', 'Casa', 'Arriendo', 'Turbaco', '10.33', '-75.41', 'Publico', '8', '1200000', ''],
      // Sin coordenadas y con un barrio que no está en el mapa.
      ['208', 'Casa', 'Arriendo', 'Barrio Inventado', '', '', 'Publico', '8', '900000', ''],
      ['209', 'Casa', 'Arriendo', 'Manga', '10.41', '-75.53', 'En borrador', '8', '', ''],
    ] as [$code, $type, $business, $barrio, $lat, $lng, $state, $employee, $rent, $sale]) {
      $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => $code, 'tipo_inmueble' => $type, 'tipo_negocio' => $business, 'barrio' => $barrio, 'latitud' => $lat, 'longitud' => $lng, 'estado' => $state, 'id_funcionario' => $employee, 'funcionario' => $employee === '5' ? 'Laura Consultora' : 'Pedro Consultor', 'precio_arriendo' => $rent, 'precio_venta' => $sale]);
    }
    // Áreas y destinación para el valor por m²: 201 en propiedad horizontal (área privada), 202 casa (construida), 203
    // apartamento sin área privada (construida); 205 sin área.
    $this->db->update('wp_jet_cct_inmuebles', ['destinacion' => 'Vivienda', 'area_privada' => '50', 'area_construida' => '60', 'pertenece_copropiedad' => 'a:1:{i:0;s:2:"Si";}'], ['codigo' => '201']);
    $this->db->update('wp_jet_cct_inmuebles', ['destinacion' => 'Vivienda', 'area_construida' => '140'], ['codigo' => '202']);
    $this->db->update('wp_jet_cct_inmuebles', ['destinacion' => 'Vivienda', 'area_construida' => '100'], ['codigo' => '203']);
    $this->db->update('wp_jet_cct_inmuebles', ['destinacion' => 'Comercio'], ['codigo' => '205']);
    // Nombres actuales: el inmueble 206 guarda el nombre de antes de un traslado; Pedro ya no está activo.
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '5', 'nombre' => 'Laura Consultora Pérez', 'activo' => 'Si']);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '8', 'nombre' => 'Pedro Consultor', 'activo' => 'No']);
    $this->db->update('wp_jet_cct_inmuebles', ['funcionario' => 'Nombre De Antes'], ['codigo' => '206']);
    foreach ([['203', 'Entregado', mktime(0, 0, 0, 6, 30, 2027)], ['204', 'Entregado', 0], ['204', 'Recibido', 0], ['205', 'Por recibir', 0], ['206', 'Entregado', 0]] as [$code, $state, $end]) {
      $this->db->insert('wp_jet_cct_contratos_arrendamiento', ['id_inmueble' => $code, 'estado' => $state, 'fin_contrato' => $end, 'valor_canon' => $code === '203' ? '2.000.000' : '']);
    }
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previous;
  }

  public function testCategoriesFollowTheContractsAndNeighborhoods(): void
  {
    $data = (new PropertyMapService($this->db))->data();
    $rows = array_column($data['rows'], null, 'c');
    self::assertSame(['201', '202', '203', '205', '206', '207', '208'], array_column($data['rows'], 'c'), 'El código va como texto.');
    self::assertSame(['arriendo' => 3, 'arrendado' => 2, 'venta' => 2, 'arriendo_venta' => 0], $data['totals']);
    self::assertSame(['arriendo', self::BOCAGRANDE, true, '$ 2.500.000 / mes'], [$rows['201']['k'], $rows['201']['n'], $rows['201']['m'], $rows['201']['p']]);
    self::assertSame(['venta', self::EL_BOSQUE, null], [$rows['202']['k'], $rows['202']['n'], $rows['202']['y']], 'Sin coordenadas, por el nombre.');
    self::assertSame(['arrendado', self::CRESPO, 10.446453, mktime(0, 0, 0, 6, 30, 2027), '', false], [$rows['203']['k'], $rows['203']['n'], $rows['203']['y'], $rows['203']['h'], $rows['203']['p'], $rows['203']['o']], 'Arrendado sin precio; coordenadas corregidas.');
    self::assertSame(['arrendado', true], [$rows['205']['k'], $rows['205']['o']]);
    self::assertSame('venta', $rows['206']['k']);
    self::assertSame('', $rows['207']['n']);
    self::assertSame([1, 1], [$data['fuera'], $data['sin_ubicacion']]);
    self::assertFalse($rows['203']['m']);
    // Una persona por id_funcionario con su nombre actual, aunque el inmueble guarde otro.
    self::assertSame(['8', 'Pedro Consultor'], [$rows['206']['e'], $rows['206']['f']]);
    self::assertSame('Laura Consultora Pérez', $rows['201']['f']);
    self::assertSame([['id' => '5', 'nombre' => 'Laura Consultora Pérez', 'activo' => true], ['id' => '8', 'nombre' => 'Pedro Consultor', 'activo' => false]], $data['people']);
    // Valor por m²: el arriendo público con su canon; lo arrendado con el canon del contrato ($ 2.000.000, no el del
    // inmueble); la venta con su precio. Sin área, null.
    self::assertSame([50000, null, 'Vivienda'], [$rows['201']['r2'], $rows['201']['v2'], $rows['201']['d']]);
    self::assertSame([null, 2500000], [$rows['202']['r2'], $rows['202']['v2']]);
    self::assertSame([20000, null], [$rows['203']['r2'], $rows['203']['v2']]);
    self::assertSame([2500000, null, 2000000], [$rows['201']['cn'], $rows['202']['cn'], $rows['203']['cn']], 'Canon: el publicado o el del contrato.');
    self::assertSame([null, null, 'Comercio'], [$rows['205']['r2'], $rows['205']['v2'], $rows['205']['d']]);
  }

  public function testTerritoriesAndSampleSize(): void
  {
    // Territorios de MIDAS con las viviendas DANE 2018 sumadas por manzana, como la infografía por barrio de MIDAS.
    $geo = json_decode((string) file_get_contents(PropertyMapService::path()), true);
    $popa = array_values(array_filter($geo['features'], static fn(array $f): bool => $f['properties']['nombre'] === 'Pie de la Popa'))[0]['properties'];
    self::assertSame(['Barrio', 2085, 'Localidad Histórica y del Caribe Norte'], [$popa['tipo'], $popa['viviendas'], $popa['localidad']]);
    self::assertContains('Serena del Mar', array_map(static fn(array $f): string => $f['properties']['nombre'], $geo['features']));
    // Muestra mínima (población finita, p = q = 0,5): Pie de la Popa pide 17 al 90 % y 20 %; 92 al 95 % y 10 %.
    self::assertSame(17, \SCM\Commercial\Tools\RentabilityCalculator::sampleSize(2085, 1.6449, 20));
    self::assertSame(92, \SCM\Commercial\Tools\RentabilityCalculator::sampleSize(2085, 1.96, 10));
    self::assertSame(0, \SCM\Commercial\Tools\RentabilityCalculator::sampleSize(0, 1.96, 10));
    // Configuración: 90 % y 20 % de entrada; se guardan con lo demás de Inteligencia inmobiliaria.
    self::assertSame(['confianza' => 90, 'error' => 20.0, 'ocupacion_alta' => 60.0, 'ocupacion_baja' => 30.0, 'z' => 1.6449], \SCM\Commercial\Tools\RentabilityCalculator::mapSettings($this->settings));
    \SCM\Commercial\Tools\RentabilityCalculator::saveSettings($this->settings, ['inferencia' => '80', 'descuento' => '10', 'confianza' => '95', 'error' => '15', 'ocupacion_alta' => '70', 'ocupacion_baja' => '25'], 1);
    self::assertSame(['confianza' => 95, 'error' => 15.0, 'ocupacion_alta' => 70.0, 'ocupacion_baja' => 25.0, 'z' => 1.96], \SCM\Commercial\Tools\RentabilityCalculator::mapSettings($this->settings));
    self::assertSame(['inferencia' => 80.0, 'descuento' => 10.0], \SCM\Commercial\Tools\RentabilityCalculator::settingsFrom($this->settings));
    // La vista los manda al mapa con el canon de cada inmueble en arriendo (del contrato en lo arrendado).
    $html = CommercialPropertyMapView::render(CommercialPropertyMapView::context(new CommercialAccessPolicy($this->settings, $this->db, ['11']), $this->db, $this->settings), 'https://panel.test');
    self::assertStringContainsString('"stats":{"confianza":95,"error":15', $html);
    // Guía del mapa: botón en el encabezado y popup con un tema por pestaña, con los valores de Configuración.
    self::assertStringContainsString('data-property-map-guide-open', $html);
    self::assertSame(6, substr_count($html, 'data-property-map-guide-tab="'));
    self::assertStringContainsString('con 95 % de confianza y 15 % de error', $html);
    self::assertStringContainsString('La ocupación es de 70 % o más', $html);
    self::assertStringContainsString('data-property-map-metric', $html);
    self::assertStringContainsString('<option value="estrategia">Estrategia por barrio</option>', $html);
    try {
      \SCM\Commercial\Tools\RentabilityCalculator::saveSettings($this->settings, ['inferencia' => '80', 'descuento' => '10', 'ocupacion_alta' => '30', 'ocupacion_baja' => '40'], 1);
      self::fail('Aceptó una ocupación baja mayor que la alta.');
    } catch (\InvalidArgumentException $error) {
      self::assertStringContainsString('ocupación baja', $error->getMessage());
    }
    $this->expectException(\InvalidArgumentException::class);
    \SCM\Commercial\Tools\RentabilityCalculator::saveSettings($this->settings, ['inferencia' => '80', 'descuento' => '10', 'confianza' => '70'], 1);
  }

  public function testCoordinatesAndNames(): void
  {
    self::assertSame([10.4, -75.55], PropertyMapService::coordinates('10.4', '-75.55'));
    self::assertSame([10.4, -75.55], PropertyMapService::coordinates('-75,55', '10,4'));
    self::assertSame([null, null], PropertyMapService::coordinates('0', '0'));
    self::assertSame([null, null], PropertyMapService::coordinates('', '-75.5'));
    // En grados con su punto cardinal (O = oeste), como algunos barrios del catálogo.
    self::assertSame([9.239, -74.425], PropertyMapService::coordinates('9.239° N', '-74.425° O'));
    self::assertSame([9.239, -74.425], PropertyMapService::coordinates('9.239 N', '74.425 W'));
    $service = new PropertyMapService($this->db);
    self::assertSame(self::BOCAGRANDE, $service->byName('  BOCAGRANDE '));
    self::assertSame(self::EL_BOSQUE, $service->byName('Bosque'));
    self::assertSame('', $service->byName('Turbaco'));
    self::assertSame('', $service->locate(10.33, -75.41));
  }

  public function testViewTabsAndPermissions(): void
  {
    self::assertArrayHasKey('mapa_barrios', CommercialAccessPolicy::SUBVIEWS['herramientas']);
    self::assertSame(['tab' => 'herramientas', 'herramienta' => 'mapa_barrios'], array_intersect_key(CommercialAccessPolicy::normalizeToolTab(['tab' => 'mapa_barrios']), ['tab' => 1, 'herramienta' => 1]));
    $consultant = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    self::assertSame(['calculadora_rentabilidad', 'mapa_barrios'], CommercialRentabilityView::sections($consultant));
    // Inteligencia inmobiliaria: una página de entrada (como Añadir aviso) con una tarjeta por herramienta.
    self::assertSame('inteligencia_inmobiliaria', CommercialAccessPolicy::normalizeToolTab(['tab' => 'inteligencia_inmobiliaria'])['herramienta']);
    self::assertSame('inteligencia_inmobiliaria', $consultant->resolveNavigation('herramientas', ['herramienta' => 'inteligencia_inmobiliaria'])['herramienta']);
    $hub = CommercialToolsView::render('inteligencia_inmobiliaria', null, 'https://panel.test', CommercialToolsView::context('inteligencia_inmobiliaria', $consultant, $this->db, $this->settings));
    self::assertStringContainsString('data-intelligence-hub', $hub);
    self::assertSame(2, substr_count($hub, 'class="csg-choice"'));
    self::assertStringContainsString('<strong>Oportunidades de renta</strong>', $hub);
    self::assertStringContainsString('<strong>Mapa de cobertura</strong>', $hub);
    $html = CommercialToolsView::render('mapa_barrios', null, 'https://panel.test', CommercialToolsView::context('mapa_barrios', $consultant, $this->db, $this->settings));
    self::assertStringContainsString('data-commercial-tool="mapa_barrios" data-commercial-property-map', $html);
    self::assertStringContainsString('data-property-map-data', $html);
    self::assertStringContainsString('/assets/data/cartagena-barrios.geojson?v=', $html);
    self::assertStringContainsString('data-property-map-count="arrendado">2<', $html);
    // Las dos pestañas de la sección, la del mapa activa.
    self::assertStringContainsString('data-intelligence-back', $html);
    self::assertStringNotContainsString('tab=calculadora_rentabilidad', $html, 'No lleva la pestaña de Oportunidades de renta.');
    // Filtros: barrios y tipo en burbujas (select múltiple), localidad, consultor/a y presencia; arranca en 2D.
    self::assertStringContainsString('<select multiple', $html);
    self::assertStringContainsString('data-property-map-barrios', $html);
    self::assertStringContainsString('<option value="Casa" data-detail="3 inmuebles">Casa</option>', $html);
    self::assertStringContainsString('<option value="e:5">Laura Consultora Pérez</option>', $html);
    self::assertStringContainsString('<option value="e:8">Pedro Consultor (inactivo)</option>', $html);
    self::assertStringNotContainsString('Nombre De Antes', $html);
    self::assertStringContainsString('<option value="sin">Barrios sin presencia</option>', $html);
    self::assertStringContainsString('data-property-map-pitch aria-pressed="false"', $html);
    self::assertMatchesRegularExpression('/data-intelligence-section="mapa_barrios".*<h1[^>]*>Mapa de cobertura<\/h1><span[^>]*>7 inmuebles</', $html);
    // Sin ubicación: se listan con su ficha.
    self::assertStringContainsString('data-commercial-property-detail="208"', $html);
    self::assertStringNotContainsString('<script>', $html);
    self::assertStringNotContainsString('Calle', $html, 'El mapa no lleva direcciones.');

    // Un cargo guardado antes del mapa lo recibe si tenía la rentabilidad, y no si no la tenía.
    $this->settings->set('commercial_permissions', [
      '9' => ['views' => ['herramientas'], 'subviews' => ['herramientas' => ['calculadora_rentabilidad']], 'actions' => []],
      '7' => ['views' => ['herramientas'], 'subviews' => ['herramientas' => ['calculadora_mercado']], 'actions' => []],
      '6' => ['views' => ['herramientas'], 'subviews' => ['herramientas' => ['calculadora_rentabilidad']], 'actions' => [], 'subviews_known' => ['herramientas.mapa_barrios']],
    ], 1);
    $this->settings->refresh();
    self::assertTrue((new CommercialAccessPolicy($this->settings, $this->db, ['11']))->canSubview('herramientas', 'mapa_barrios'));
    $_SESSION['scm_user_cargo'] = '7';
    $other = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    self::assertFalse($other->canSubview('herramientas', 'mapa_barrios'));
    self::assertSame([], CommercialRentabilityView::sections($other));
    self::assertFalse($other->canSubview('herramientas', 'inteligencia_inmobiliaria'), 'Sin ninguna de sus herramientas no entra a Inteligencia inmobiliaria.');
    // Guardado después: se respeta que no lo marcaron.
    $_SESSION['scm_user_cargo'] = '6';
    $saved = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    self::assertFalse($saved->canSubview('herramientas', 'mapa_barrios'));
    // La página de entrada solo muestra la tarjeta de lo que ve el cargo; sin ninguna, no se puede abrir.
    self::assertTrue($saved->canSubview('herramientas', 'inteligencia_inmobiliaria'));
    $hub = CommercialToolsView::render('inteligencia_inmobiliaria', null, 'https://panel.test', CommercialToolsView::context('inteligencia_inmobiliaria', $saved, $this->db, $this->settings));
    self::assertStringContainsString('data-intelligence-open="calculadora_rentabilidad"', $hub);
    self::assertStringNotContainsString('data-intelligence-open="mapa_barrios"', $hub);
    self::assertSame('', CommercialToolsView::render('mapa_barrios', null, 'https://panel.test', CommercialToolsView::context('mapa_barrios', $saved, $this->db, $this->settings)), 'Sin la pestaña, no se envían los inmuebles.');
  }

  public function testLocateAPropertyWithoutCoordinates(): void
  {
    $service = new \SCM\Commercial\Tools\PropertyLocationService($this->db);
    // Pedro (8) ubica su inmueble 208 en Bocagrande: coordenadas en el CCT y en el post, y queda en el historial.
    $result = $service->save('208', '10.4001421', '-75.5568492', '8', false);
    self::assertSame(['208', self::BOCAGRANDE, 'Bocagrande'], [$result['codigo'], $result['barrio'], $result['nombre_barrio']]);
    self::assertSame(['10.400142', '-75.556849'], array_values($this->db->getRow("SELECT latitud, longitud FROM wp_jet_cct_inmuebles WHERE codigo = '208'") ?? []));
    self::assertSame('10.400142', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id = 208 AND meta_key = 'latitud'"));
    $history = $this->db->getRow('SELECT * FROM wp_jet_cct_historial_del_inmueble');
    self::assertSame(['Ubicación', '8', '208'], [$history['tipo_reporte'], $history['cct_author_id'], $history['id_inmueble']]);
    self::assertStringContainsString('barrio Bocagrande', (string) $history['observacion']);
    // Ya no está sin ubicación en el mapa.
    $rows = array_column((new PropertyMapService($this->db))->data()['rows'], null, 'c');
    self::assertSame(self::BOCAGRANDE, $rows['208']['n']);
    // Sin Inmuebles de todo el equipo, solo los suyos; con todo el equipo, cualquiera.
    try {
      $service->save('201', '10.40', '-75.55', '8', false);
      self::fail('Ubicó un inmueble de otra persona.');
    } catch (\DomainException $error) {
      self::assertStringContainsString('tus inmuebles', $error->getMessage());
    }
    self::assertSame('201', $service->save('201', '10.40', '-75.55', '8', true)['codigo']);
    $this->expectException(\InvalidArgumentException::class);
    $service->save('202', '4.6', '-74.08', '8', true);
  }

  public function testChooseTheNeighborhoodFromTheCatalog(): void
  {
    $service = new \SCM\Commercial\Tools\PropertyLocationService($this->db);
    $catalog = array_column($service->catalog(), null, 'barrio');
    self::assertSame(['La Plazuela', 'Manga', 'Mompox'], array_keys($catalog));
    self::assertSame(['Cartagena', '9', '130027', true], [$catalog['La Plazuela']['ciudad'], $catalog['La Plazuela']['ruta'], $catalog['La Plazuela']['postal'], $catalog['La Plazuela']['ubicado']]);
    self::assertTrue($catalog['Mompox']['ubicado'], 'Las coordenadas en grados también sirven.');
    self::assertFalse($catalog['Manga']['ubicado']);
    // Pedro (8) le pone a su 208 el barrio La Plazuela: barrio, ciudad, ruta y coordenadas en el CCT; en el post también
    // departamento, país y código postal; y la novedad en el historial.
    $result = $service->assignNeighborhood('208', $catalog['La Plazuela']['id'], '8', false);
    self::assertSame(['208', 10.389081, -75.478115, 'La Plazuela', '9'], [$result['codigo'], $result['latitud'], $result['longitud'], $result['barrio_catalogo'], $result['ruta']]);
    self::assertSame(['La Plazuela', 'Cartagena', '9', '10.389081', '-75.478115'], array_values($this->db->getRow("SELECT barrio, ciudad, ruta, latitud, longitud FROM wp_jet_cct_inmuebles WHERE codigo = '208'") ?? []));
    $meta = array_column($this->db->getResults('SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id = 208'), 'meta_value', 'meta_key');
    self::assertSame(['barrio' => 'La Plazuela', 'ciudad' => 'Cartagena', 'departamento' => 'Bolivar', 'pais' => 'Colombia', 'ruta' => '9', 'latitud' => '10.389081', 'longitud' => '-75.478115', 'codigo-postal' => '130027'], $meta);
    $history = $this->db->getRow('SELECT * FROM wp_jet_cct_historial_del_inmueble');
    self::assertSame(['Ubicación', '8', '208'], [$history['tipo_reporte'], $history['cct_author_id'], $history['id_inmueble']]);
    self::assertStringContainsString('La Plazuela (antes Barrio Inventado) · Cartagena · ruta 9 · código postal 130027', (string) $history['observacion']);
    $rows = array_column((new PropertyMapService($this->db))->data()['rows'], null, 'c');
    self::assertSame(10.389081, $rows['208']['y'], 'Ya tiene ubicación en el mapa.');
    // Un barrio sin coordenadas en el catálogo: toma el barrio y la ruta, no las coordenadas; el mapa lo ubica por el nombre.
    $manga = $service->assignNeighborhood('208', $catalog['Manga']['id'], '8', false);
    self::assertSame([null, (new PropertyMapService($this->db))->byName('Manga')], [$manga['latitud'], $manga['barrio']]);
    self::assertSame(['Manga', '4', '10.389081'], array_values($this->db->getRow("SELECT barrio, ruta, latitud FROM wp_jet_cct_inmuebles WHERE codigo = '208'") ?? []));
    // Solo los suyos sin Inmuebles de todo el equipo, y un barrio del catálogo.
    try {
      $service->assignNeighborhood('201', $catalog['Manga']['id'], '8', false);
      self::fail('Cambió el barrio de un inmueble de otra persona.');
    } catch (\DomainException $error) {
      self::assertStringContainsString('tus inmuebles', $error->getMessage());
    }
    $this->expectException(\InvalidArgumentException::class);
    $service->assignNeighborhood('208', 999, '8', true);
  }

  public function testOnlyWhoCanUpdatePropertiesLocatesThem(): void
  {
    // El consultor sin «Actualizar inmueble» (opcional) ve la lista sin el botón; el administrador, con él.
    $consultant = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    self::assertFalse(\SCM\Commercial\Tools\PropertyLocationService::allowed($consultant));
    $html = CommercialPropertyMapView::render(CommercialPropertyMapView::context($consultant, $this->db), 'https://panel.test');
    self::assertStringContainsString('data-property-map-unlocated-item="208"', $html);
    self::assertStringNotContainsString('data-property-map-locate', $html);
    self::assertStringNotContainsString('data-property-map-assign', $html, 'Ni el catálogo de barrios.');
    $_SESSION['scm_user_cargo'] = '11';
    $admin = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    self::assertTrue(\SCM\Commercial\Tools\PropertyLocationService::allowed($admin));
    $adminHtml = CommercialPropertyMapView::render(CommercialPropertyMapView::context($admin, $this->db), 'https://panel.test');
    self::assertStringContainsString('data-property-map-locate="208"', $adminHtml);
    // Y el botón Barrio con el catálogo (ciudad, ruta y código postal de cada uno).
    self::assertStringContainsString('data-property-map-assign="208" data-barrio="Barrio Inventado"', $adminHtml);
    self::assertMatchesRegularExpression('/<option value="\d+" data-name="La Plazuela" data-ciudad="Cartagena" data-ruta="9" data-postal="130027" data-ubicado="1">La Plazuela · Cartagena<\/option>/', $adminHtml);
  }

  public function testAFailedQueryIsShownAsAnError(): void
  {
    $this->db->pdo()->exec('DROP TABLE wp_jet_cct_contratos_arrendamiento');
    $html = CommercialPropertyMapView::render(CommercialPropertyMapView::context(new CommercialAccessPolicy($this->settings, $this->db, ['11']), $this->db), 'https://panel.test');
    self::assertStringContainsString('data-property-map-error', $html);
    self::assertStringNotContainsString('data-property-map-data', $html);
  }
}
