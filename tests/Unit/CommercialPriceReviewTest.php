<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\PriceReview\CommercialPriceReview;
use SCM\Commercial\PriceReview\PricePerMeter;
use SCM\Commercial\PriceReview\PriceReviewRepository;
use SCM\Commercial\PriceReview\PriceReviewRequired;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\StaffPanelLink;
use SCM\Views\CommercialPriceReviewView;

/** Revisión del valor por m² antes de publicar (Inmuebles › Precios atípicos). */
final class CommercialPriceReviewTest extends TestCase
{
  private Database $db;
  private Settings $settings;
  private array $previous;
  /** @var list<array{to:mixed,subject:string,html:string}> */
  private array $mails = [];
  /** @var list<array{phone:string,template:string,components:list<array<string,mixed>>}> */
  private array $whatsapps = [];

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $_SESSION = ['scm_user_id' => 1, 'scm_employee_id' => '5'];
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_barrios(_ID INTEGER PRIMARY KEY, barrio TEXT, ruta_asignada TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_barrios(barrio, ruta_asignada) VALUES ('Manga','8'),('Crespo','8'),('Bocagrande','1')");
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles(_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, codigo TEXT, barrio TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, destinacion TEXT, estrato TEXT, estado TEXT, precio_venta TEXT, precio_arriendo TEXT, area_construida TEXT, area_privada TEXT, area_terreno TEXT, habitaciones TEXT, edad TEXT, parqueadero TEXT, deposito TEXT, vigilancia TEXT, pertenece_copropiedad TEXT, amoblado TEXT, id_funcionario TEXT, funcionario TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios(_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT DEFAULT "Si")');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)');
    $this->db = new Database($pdo);
    $this->settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    foreach ([[1, '5', 'Laura Consultora', '3001112233'], [2, '8', 'Pedro Publicador', '3004445566'], [3, '9', 'Gina Gerente', '3007778899']] as [$id, $employee, $name, $phone]) {
      $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => $id, 'id_empleado' => $employee, 'nombre' => $name, 'correo' => strtolower(strtok($name, ' ')) . '@example.test', 'celular' => $phone]);
    }
    // Apartamentos en venta en Manga a ~$5.000.000/m² (uno atípico del mercado que no debe mover el promedio).
    foreach ([['A1', 500000000, 100], ['A2', 520000000, 100], ['A3', 480000000, 100], ['A4', 2000000000, 100]] as [$code, $price, $area]) {
      $this->property($code, ['barrio' => 'Manga', 'precio_venta' => (string) $price, 'area_privada' => (string) $area, 'area_construida' => (string) ($area + 20), 'estado' => 'Publico']);
    }
    // Casas en arriendo: una sola en Manga; en su ruta (8), dos más en Crespo.
    $this->property('C1', ['barrio' => 'Manga', 'tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Arriendo', 'precio_arriendo' => '2000000', 'area_construida' => '100', 'estado' => 'En cierre']);
    // Fuera del mercado: no son muestras (solo públicos o en cierre).
    foreach (['Arrendado', 'Vendido', 'Ocupado', 'En borrador', 'Retirado'] as $index => $state) {
      $this->property('X' . $index, ['barrio' => 'Manga', 'tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Arriendo', 'precio_arriendo' => '2000000', 'area_construida' => '100', 'estado' => $state]);
    }
    $this->property('C2', ['barrio' => 'Crespo', 'tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Arriendo', 'precio_arriendo' => '2100000', 'area_construida' => '100', 'estado' => 'Publico']);
    $this->property('C3', ['barrio' => 'Crespo', 'tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Arriendo', 'precio_arriendo' => '1900000', 'area_construida' => '100', 'estado' => 'Publico']);
    (new CommercialInternalNotifications($this->db, $this->settings))->save([CommercialPriceReview::EVENT => ['9']]);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previous;
  }

  /** @param array<string,string> $data */
  private function property(string $code, array $data): void
  {
    $this->db->insert('wp_jet_cct_inmuebles', $data + ['cct_status' => 'publish', 'codigo' => $code, 'tipo_inmueble' => 'Apartamento', 'tipo_negocio' => 'Venta', 'estado' => 'En borrador', 'id_funcionario' => '5', 'funcionario' => 'Laura Consultora']);
  }

  private function service(): CommercialPriceReview
  {
    return new CommercialPriceReview($this->db, $this->settings,
      function ($to, string $subject, string $html): void { $this->mails[] = compact('to', 'subject', 'html'); },
      function (string $phone, string $template, array $components): void { $this->whatsapps[] = compact('phone', 'template', 'components'); });
  }

  /** @return array<string,mixed> */
  private function employee(string $id): array
  {
    return $this->db->getRow('SELECT * FROM wp_jet_cct_funcionarios WHERE id_empleado = ?', [$id]) ?? [];
  }

  public function testStatisticsMatchTheMarketCalculator(): void
  {
    $stats = PricePerMeter::stats([4, 1, 3, 2]);
    self::assertSame([4, 2.5, 2.5], [$stats['n'], $stats['mean'], $stats['median']]);
    self::assertEqualsWithDelta(1.118, $stats['std'], 0.001);
    [$kept, $out] = PricePerMeter::withoutOutliers([['m2' => 10.0], ['m2' => 11.0], ['m2' => 9.0], ['m2' => 50.0]]);
    self::assertSame([[['m2' => 10.0], ['m2' => 11.0], ['m2' => 9.0]], [['m2' => 50.0]]], [$kept, $out]);
    self::assertSame(['Venta' => 300.0, 'Arriendo' => 2.0], PricePerMeter::prices(['tipo_negocio' => 'Arriendo/Venta', 'precio_venta' => '300', 'precio_arriendo' => '2']));
    self::assertSame(['Arriendo' => 2.0], PricePerMeter::prices(['tipo_negocio' => 'Arriendo', 'precio_venta' => '300', 'precio_arriendo' => '2']));
    self::assertSame([450000000.0, 2800000.5], [PricePerMeter::money('450.000.000'), PricePerMeter::money('2.800.000,50')]);
    self::assertEqualsWithDelta(20.0, PricePerMeter::variation(6.0, 5.0), 0.0001);
  }

  public function testInHorizontalPropertyThePrivateAreaIsUsedAndAtypicalPricesAreFlagged(): void
  {
    $this->property('900', ['barrio' => 'Manga', 'precio_venta' => '600000000', 'area_privada' => '100', 'area_construida' => '130', 'pertenece_copropiedad' => 'a:1:{i:0;s:2:"Si";}']);
    $check = $this->service()->evaluate($this->db->getRow("SELECT * FROM wp_jet_cct_inmuebles WHERE codigo = '900'") ?? [], '900');
    self::assertSame([true, 'Área privada', 100.0], [$check['rph'], $check['area_label'], $check['area']]);
    $mode = $check['modes'][0];
    self::assertSame(3, $mode['stats']['n'], 'Sin la muestra atípica del mercado (A4) ni el inmueble mismo.');
    self::assertSame(1, $mode['excluded']);
    self::assertEqualsWithDelta(5000000.0, $mode['stats']['mean'], 0.01);
    self::assertSame([20.0, true, true], [$mode['variation'], $mode['atypical'], $check['atypical']], '$6.000.000/m² frente a $5.000.000/m²: +20 %, pasa el 15 %.');

    $this->settings->set(CommercialPriceReview::SETTING, ['variacion' => 25, 'muestras' => 3]);
    self::assertFalse($this->service()->evaluate($this->db->getRow("SELECT * FROM wp_jet_cct_inmuebles WHERE codigo = '900'") ?? [], '900')['atypical'], 'Con 25 % de margen queda dentro del rango.');
  }

  public function testWithFewSamplesInTheNeighborhoodItComparesWithTheRouteAndWithoutSamplesItDoesNotBlock(): void
  {
    $check = $this->service()->evaluate(['tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Arriendo', 'barrio' => 'Manga', 'precio_arriendo' => '3000000', 'area_construida' => '100'], '901');
    self::assertSame('la ruta 8 (pocas en Manga)', $check['modes'][0]['scope']);
    self::assertSame(3, $check['modes'][0]['stats']['n']);
    self::assertSame(['C1', 'C2', 'C3'], (function (array $codes): array { sort($codes); return $codes; })(array_map('strval', array_column($check['modes'][0]['items'], 'codigo'))), 'Solo públicos o en cierre: arrendados, vendidos, ocupados y borradores no cuentan.');
    self::assertTrue($check['atypical']);

    $none = $this->service()->evaluate(['tipo_inmueble' => 'Bodega', 'tipo_negocio' => 'Venta', 'barrio' => 'Bocagrande', 'precio_venta' => '900000000', 'area_construida' => '500'], '902');
    self::assertSame([false, false], [$none['checked'], $none['atypical']]);
    self::assertStringContainsString('se publica sin revisión', $none['reason']);
    self::assertSame('Escribe el área privada para revisar el valor por m².', $this->service()->evaluate(['tipo_inmueble' => 'Apartamento', 'precio_venta' => '1', 'pertenece_copropiedad' => 'Si'])['reason']);
  }

  public function testTheFormCheckUsesWhatIsTypedAndHidesTheSamples(): void
  {
    $this->property('903', ['barrio' => 'Manga', 'precio_venta' => '500000000', 'area_privada' => '100']);
    $check = $this->service()->evaluateForm(903, ['tipo_inmueble' => '104', 'tipo_oferta' => '119', 'barrio' => 'Manga', 'precio_venta' => '700.000.000', 'area_privada' => '100', 'pertenece_regimen' => ['Si']]);
    self::assertTrue($check['atypical']);
    self::assertSame(40.0, $check['modes'][0]['variation']);
    self::assertEqualsCanonicalizing(['modo', 'precio', 'm2', 'enough', 'variation', 'atypical', 'scope', 'sector'], array_keys($check['modes'][0]), 'Quien publica recibe el m² del inmueble, el del sector y la variación; las muestras no.');
    self::assertEqualsWithDelta(5000000.0, $check['modes'][0]['sector'], 0.01);
    self::assertSame('Venta: $ 7.000.000/m² frente a $ 5.000.000/m² del sector, +40 %', $check['summary']);
    self::assertContains(['label' => 'Propiedad horizontal', 'value' => 'Sí'], $check['features']);
    self::assertContains(['label' => 'Área usada', 'value' => '100,00 m²'], $check['features']);
  }

  public function testABlockedPropertyWaitsForTheDecisionAndEachDecisionNotifiesTheConsultant(): void
  {
    $this->property('904', ['barrio' => 'Manga', 'precio_venta' => '700000000', 'area_privada' => '100']);
    $service = $this->service();
    $id = 0;
    try { $service->guardPublish(904, $this->employee('8')); self::fail('Dejó publicar un precio atípico.'); }
    catch (PriceReviewRequired $exception) {
      $id = $exception->reviewId;
      self::assertStringContainsString('Venta: $ 7.000.000/m² frente a $ 5.000.000/m² del sector, +40 %', $exception->getMessage());
      self::assertStringNotContainsString('muestras', $exception->getMessage(), 'El mensaje a quien publica no trae las muestras.');
    }
    $review = $service->repository()->find($id);
    self::assertSame(['904', '5', '8', PriceReviewRepository::PENDING, 40.0], [$review['codigo'], $review['id_consultor'], $review['id_publicador'], $review['estado'], (float) $review['variacion']]);
    self::assertSame(['gina@example.test'], $this->mails[0]['to'], 'El detalle con el promedio y las muestras, solo a gerencia.');
    self::assertStringContainsString('promedio', $this->mails[0]['html']);
    self::assertSame(['laura@example.test', 'pedro@example.test'], $this->mails[1]['to']);
    self::assertStringContainsString('$ 7.000.000/m² frente a $ 5.000.000/m² del sector, +40 %', $this->mails[1]['html']);
    self::assertStringNotContainsString('promedio', $this->mails[1]['html'], 'Al consultor/a y a quien publicó: solo valor por m² y variación.');
    self::assertStringNotContainsString('muestras', $this->mails[1]['html']);
    self::assertSame(CommercialPriceReview::TEMPLATE_REQUEST, $this->whatsapps[0]['template']);
    self::assertSame('+573007778899', $this->whatsapps[0]['phone']);
    $values = array_column($this->whatsapps[0]['components'][0]['parameters'], 'text');
    self::assertSame(['Gina', '904', 'Pedro Publicador'], [$values[0], $values[1], $values[3]]);
    self::assertStringStartsWith('Laura Consultora', $values[4]);
    self::assertSame(['destination' => StaffPanelLink::PRICE_REVIEWS, 'employee' => '9', 'record' => $id], StaffPanelLink::verify($this->whatsapps[0]['components'][1]['parameters'][0]['text']));

    $manager = $this->employee('9');
    try { $service->resolve($id, 'reunion', 'Revisar con el avalúo.', '', $manager); self::fail('Citó sin fecha.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('fecha', $exception->getMessage()); }
    try { $service->resolve($id, 'actualizar', ' ', '', $manager); self::fail('Decidió sin comentario.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('actualizar', $exception->getMessage()); }

    $this->whatsapps = [];
    $service->resolve($id, 'reunion', 'Revisar con el avalúo.', date('Y-m-d', strtotime('+1 day')) . 'T10:00', $manager);
    self::assertSame(PriceReviewRepository::PENDING, $service->repository()->find($id)['estado'], 'La reunión deja la revisión pendiente.');
    self::assertEqualsCanonicalizing(['+573001112233', '+573004445566'], array_column($this->whatsapps, 'phone'), 'El consultor/a y quien publicó reciben la decisión.');
    self::assertStringContainsString('Reunión el', $this->whatsapps[0]['components'][0]['parameters'][2]['text']);

    $service->resolve($id, 'actualizar', 'El área privada parece mal escrita.', '', $manager);
    try { $service->guardPublish(904, $this->employee('8')); self::fail('Publicó lo que se envió a actualizar.'); }
    catch (PriceReviewRequired $exception) { self::assertStringContainsString('lo envió a actualizar', $exception->getMessage()); }
    try { $service->resolve($id, 'autorizar', 'Ya está bien.', '', $manager); self::fail('Resolvió dos veces.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('ya fue resuelta', $exception->getMessage()); }

    // Corrigen el área: queda dentro del rango, se publica y la revisión queda Corregida.
    $this->db->update('wp_jet_cct_inmuebles', ['area_privada' => '140'], ['codigo' => '904']);
    self::assertFalse($service->guardPublish(904, $this->employee('8'))['atypical']);
    $service->markPublished(904, 'Pedro Publicador');
    self::assertSame(PriceReviewRepository::FIXED, $service->repository()->find($id)['estado']);
  }

  public function testRecalculatingUsesTheCurrentDataAndSamplesAndClosesItWhenItIsBackInRange(): void
  {
    $this->property('905', ['barrio' => 'Manga', 'precio_venta' => '700000000', 'area_privada' => '100']);
    $service = $this->service();
    try { $service->guardPublish(905, $this->employee('8')); self::fail('Dejó publicar un precio atípico.'); }
    catch (PriceReviewRequired $exception) { $id = $exception->reviewId; }
    $manager = $this->employee('9');
    $sent = count($this->mails) + count($this->whatsapps);
    // Sigue fuera del rango: se actualizan sus valores y queda pendiente, con la nota en el historial.
    $this->db->update('wp_jet_cct_inmuebles', ['precio_venta' => '650000000'], ['codigo' => '905']);
    $result = $service->recalculate($id, $manager);
    self::assertSame(PriceReviewRepository::PENDING, $result['estado']);
    $review = $service->repository()->find($id);
    self::assertSame(30.0, (float) $review['variacion']);
    self::assertStringContainsString('+30 %', (string) $review['resumen']);
    self::assertStringContainsString('sigue fuera del rango', (string) $review['historial']);
    self::assertStringContainsString('Las muestras son las mismas.', $result['message']);
    // Una muestra que sale del mercado, otra que entra y otra que cambia de precio: queda dicho cuál y por qué.
    $this->db->update('wp_jet_cct_inmuebles', ['estado' => 'Arrendado'], ['codigo' => 'A1']);
    $this->db->update('wp_jet_cct_inmuebles', ['precio_venta' => '490000000'], ['codigo' => 'A3']);
    $this->property('A5', ['barrio' => 'Manga', 'precio_venta' => '500000000', 'area_privada' => '100', 'estado' => 'En cierre']);
    $result = $service->recalculate($id, $manager);
    self::assertStringContainsString('1 salió, 1 entró y 1 cambió de valor', $result['message']);
    $changes = json_decode((string) $service->repository()->find($id)['historial'], true);
    $changes = end($changes)['muestras'][0];
    self::assertSame([4, 4], [$changes['antes'], $changes['ahora']]);
    self::assertSame([['A1', 'ahora está Arrendado']], array_map(static fn(array $i): array => [$i['codigo'], $i['motivo']], $changes['salieron']));
    self::assertSame(['A5'], array_column($changes['entraron'], 'codigo'));
    self::assertEquals([['A3', 4800000, 4900000]], array_map(static fn(array $i): array => [$i['codigo'], $i['m2_antes'], $i['m2']], $changes['cambiaron']));
    // Se ve en el historial, solo a quien puede ver las muestras.
    $listing = $service->listing([], null);
    $_SESSION['scm_user_cargo'] = '11';
    $html = CommercialPriceReviewView::render($listing, [], new CommercialAccessPolicy($this->settings, $this->db, ['11']), 'http://x');
    self::assertStringContainsString('#A1 (ahora está Arrendado)', $html);
    self::assertStringContainsString('#A3 (de $ 4.800.000/m² a $ 4.900.000/m²)', $html);
    $_SESSION['scm_user_cargo'] = '9';
    self::assertStringNotContainsString('data-price-review-samples', CommercialPriceReviewView::render($listing, [], new CommercialAccessPolicy($this->settings, $this->db, ['11']), 'http://x'));
    // Ya dentro del rango: pasa a Corregidos sin publicarse, y el inmueble se publica normal.
    $this->db->update('wp_jet_cct_inmuebles', ['precio_venta' => '520000000'], ['codigo' => '905']);
    $result = $service->recalculate($id, $manager);
    self::assertSame(PriceReviewRepository::FIXED, $result['estado']);
    self::assertStringContainsString('dentro del rango', $result['message']);
    self::assertSame('', trim((string) $service->repository()->find($id)['publicado']));
    self::assertFalse($service->guardPublish(905, $this->employee('8'))['atypical']);
    self::assertSame($sent, count($this->mails) + count($this->whatsapps), 'Recalcular no envía avisos.');
    try { $service->recalculate($id, $manager); self::fail('Recalculó una revisión cerrada.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('ya está cerrada', $exception->getMessage()); }
  }

  public function testManagementSendsASampleToBeUpdatedToItsOwnConsultant(): void
  {
    foreach (['7001' => 300000000, '7002' => 310000000, '7003' => 290000000] as $code => $price) {
      $this->property((string) $code, ['barrio' => 'Bocagrande', 'precio_venta' => (string) $price, 'area_construida' => '100', 'estado' => 'Publico', 'id_funcionario' => '8']);
    }
    $this->property('7010', ['barrio' => 'Bocagrande', 'precio_venta' => '600000000', 'area_construida' => '100']);
    $service = $this->service();
    try { $service->guardPublish(7010, $this->employee('5')); self::fail('Dejó publicar un precio atípico.'); }
    catch (PriceReviewRequired $exception) { $id = $exception->reviewId; }
    $this->mails = []; $this->whatsapps = [];
    try { $service->requestSampleUpdate($id, '9999', 'Revisa el precio.', $this->employee('9')); self::fail('Envió un inmueble que no es muestra.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('no está en las muestras', $exception->getMessage()); }

    $result = $service->requestSampleUpdate($id, '7001', 'Confirma el precio con el propietario.', $this->employee('9'));
    self::assertStringContainsString('Pedro Publicador', $result['message']);
    self::assertSame(['pedro@example.test'], array_values((array) $this->mails[0]['to']), 'Al consultor/a de la muestra, no al del inmueble revisado.');
    self::assertStringContainsString('Confirma el precio con el propietario.', $this->mails[0]['html']);
    self::assertSame(['+573004445566'], array_column($this->whatsapps, 'phone'));
    self::assertSame(CommercialPriceReview::TEMPLATE_ANSWER, $this->whatsapps[0]['template']);
    $values = array_column($this->whatsapps[0]['components'][0]['parameters'], 'text');
    self::assertSame(['Pedro', '7001'], [$values[0], $values[1]]);
    self::assertSame('Actualizar el precio o el área: Venta $ 300.000.000 con 100,00 m²: $ 3.000.000/m² frente a $ 3.000.000/m² del sector (0 %)', $values[2]);
    self::assertSame(['destination' => StaffPanelLink::PROPERTY_TO_UPDATE, 'employee' => '8', 'record' => 7001], StaffPanelLink::verify($this->whatsapps[0]['components'][1]['parameters'][0]['text']), 'El botón abre ese inmueble en Mis inmuebles.');

    $policy = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    $_SESSION['scm_user_cargo'] = '11';
    $html = CommercialPriceReviewView::render($service->listing(['pa_id' => $id], null), [], $policy, 'http://x');
    self::assertStringContainsString('data-review-sample="7001"', $html);
    self::assertMatchesRegularExpression('#Enviado el \d\d/\d\d</span>\s*<button[^>]*data-review-sample="7001"#', $html, 'La muestra queda marcada como enviada.');
    self::assertStringContainsString('style="display:none" data-price-review-meeting', $html, 'La fecha de la reunión no se ve hasta elegir Citar.');
  }

  public function testFurnishedPropertiesAreComparedOnlyWithFurnishedOnesAndViceVersa(): void
  {
    // Casas en arriendo en Bocagrande: sin amoblar a ~$20.000/m² y amobladas a ~$35.000/m² (serializado como en JetEngine).
    foreach (['8001' => [2000000, 'a:1:{i:0;s:2:"No";}'], '8002' => [2100000, 'No'], '8003' => [1900000, ''], '8011' => [3500000, 'a:1:{i:0;s:2:"Si";}'], '8012' => [3600000, 'Si'], '8013' => [3400000, 'a:1:{i:0;s:2:"Si";}']] as $code => [$price, $furnished]) {
      $this->property((string) $code, ['barrio' => 'Bocagrande', 'tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Arriendo', 'precio_arriendo' => (string) $price, 'area_construida' => '100', 'estado' => 'Publico', 'amoblado' => $furnished]);
    }
    $base = ['tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Arriendo', 'barrio' => 'Bocagrande', 'precio_arriendo' => '3500000', 'area_construida' => '100'];
    $furnished = $this->service()->evaluate($base + ['amoblado' => 'a:1:{i:0;s:2:"Si";}'], '8100');
    self::assertSame(['8011', '8012', '8013'], $this->codes($furnished), 'Amoblado solo con amoblados.');
    self::assertFalse($furnished['atypical'], 'A $35.000/m² está en el precio de los amoblados.');
    self::assertSame('Bocagrande · amoblados', $furnished['modes'][0]['scope']);
    $plain = $this->service()->evaluate($base + ['amoblado' => 'No'], '8100');
    self::assertSame(['8001', '8002', '8003'], $this->codes($plain), 'Sin amoblar (o sin dato) solo con los que no lo están.');
    self::assertTrue($plain['atypical'], 'El mismo canon sin amoblar es +75 % frente a los sin amoblar.');
    // En el formulario cuenta lo que se marca.
    $form = $this->service()->evaluateForm(0, $base + ['amoblado' => ['Si']]);
    self::assertFalse($form['atypical']);
    self::assertContains(['label' => 'Amoblado', 'value' => 'Sí'], $form['features']);
  }

  /** @param array<string,mixed> $check @return list<string> */
  private function codes(array $check): array
  {
    $codes = array_map('strval', array_column($check['modes'][0]['items'], 'codigo'));
    sort($codes);
    return $codes;
  }

  public function testListingIsScopedToTheConsultantOrThePublisher(): void
  {
    $this->property('905', ['barrio' => 'Manga', 'precio_venta' => '700000000', 'area_privada' => '100', 'id_funcionario' => '5']);
    try { $this->service()->guardPublish(905, $this->employee('8')); } catch (PriceReviewRequired) {}
    self::assertCount(1, $this->service()->listing([], null)['rows']);
    self::assertCount(1, $this->service()->listing([], '5')['rows'], 'El consultor/a del inmueble.');
    self::assertCount(1, $this->service()->listing([], '8')['rows'], 'Quien intentó publicarlo.');
    self::assertSame([], $this->service()->listing([], '9')['rows']);
    self::assertSame([], $this->service()->listing([], '')['rows'], 'Si no se sabe quién es, nada.');
    self::assertSame(1, $this->service()->pendingCount('5'));
  }

  public function testMyPropertiesShowTheDraftsWithAnOpenReview(): void
  {
    $this->property('905', ['barrio' => 'Manga', 'precio_venta' => '700000000', 'area_privada' => '100', 'id_funcionario' => '5']);
    $this->property('906', ['barrio' => 'Manga', 'precio_venta' => '500000000', 'area_privada' => '100', 'id_funcionario' => '5']);
    try { $this->service()->guardPublish(905, $this->employee('5')); self::fail('Debía quedar en revisión.'); } catch (PriceReviewRequired) {}
    $reviews = new PriceReviewRepository($this->db);
    $open = $reviews->openLatest(['905', '906']);
    self::assertSame(['905'], array_map('strval', array_keys($open)), 'Solo el que quedó en revisión.');
    self::assertSame(PriceReviewRepository::PENDING, $open['905']['estado']);

    $properties = new \SCM\Commercial\CommercialPropertiesRepository($this->db);
    self::assertSame(1, $properties->myAtypicalCount(['property_subtab' => 'mis_inmuebles'], false), 'La píldora Precio atípico de Mis inmuebles.');
    $_SESSION['scm_employee_id'] = '8';
    self::assertSame(0, $properties->myAtypicalCount(['property_subtab' => 'mis_inmuebles'], false), 'Solo los de la persona.');
    $_SESSION['scm_employee_id'] = '5';

    // Enviado a actualizar sigue abierto; autorizado ya no.
    $reviews->update((int) $open['905']['id'], ['estado' => PriceReviewRepository::RETURNED, 'respuesta' => 'Revisa el área privada', 'nombre_revisor' => 'Gina Gerente', 'revisado' => '2026-12-10 09:00:00']);
    $card = \SCM\Views\CommercialDashboardView::renderPropertyCards([['_ID' => 1, 'codigo' => '905', 'estado' => 'En borrador', 'tipo_inmueble' => 'Apartamento', 'precio_atipico' => [
      'id' => (int) $open['905']['id'], 'estado' => PriceReviewRepository::RETURNED, 'variacion' => 40.0, 'creado' => '2026-12-09 10:00:00', 'revisado' => '2026-12-10 09:00:00',
      'revisor' => 'Gina Gerente', 'respuesta' => 'Revisa el área privada', 'reunion' => '',
    ]]]);
    self::assertStringContainsString('Precio atípico', $card);
    self::assertStringContainsString('Gerencia lo envió a actualizar el 2026-12-10 (Gina Gerente)', $card);
    self::assertStringContainsString('Revisa el área privada', $card);
    self::assertSame(['905'], array_map('strval', array_keys($reviews->openLatest(['905']))));
    $reviews->update((int) $open['905']['id'], ['estado' => PriceReviewRepository::APPROVED]);
    self::assertSame([], $reviews->openLatest(['905']));
    self::assertSame(0, $properties->myAtypicalCount(['property_subtab' => 'mis_inmuebles'], false));
  }

  public function testOnlyManagementDecidesAndSeesTheSamples(): void
  {
    self::assertArrayHasKey('precios_atipicos', CommercialAccessPolicy::SUBVIEWS['inmuebles']);
    self::assertArrayHasKey('inmueble_precio_atipico', CommercialAccessPolicy::ACTIONS);
    self::assertContains('inmueble_precio_atipico', CommercialAccessPolicy::OPT_IN_ACTIONS, 'Un cargo sin configurar no decide.');
    self::assertArrayHasKey(CommercialPriceReview::EVENT, CommercialInternalNotifications::CATALOG['inmuebles']['items']);

    $this->property('906', ['barrio' => 'Manga', 'precio_venta' => '700000000', 'area_privada' => '100']);
    try { $this->service()->guardPublish(906, $this->employee('8')); } catch (PriceReviewRequired) {}
    $listing = $this->service()->listing([], null);
    // Consultor/a sin configurar: edita inmuebles, pero no decide ni ve las muestras (acciones que hay que marcar).
    $_SESSION['scm_user_cargo'] = '9';
    $policy = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    self::assertSame([true, false, false], [$policy->canAct('inmueble_editar'), $policy->canAct('inmueble_precio_atipico'), $policy->canAct('mercado_vista_completa')]);
    $consultant = CommercialPriceReviewView::render($listing, [], $policy, 'http://x');
    self::assertStringNotContainsString('data-price-review-decision', $consultant);
    self::assertStringNotContainsString('data-price-review-recalculate', $consultant, 'Solo gerencia recalcula.');
    self::assertStringNotContainsString('data-commercial-property-detail="A1"', $consultant, 'Sin permiso, no ve el listado de muestras.');
    self::assertStringContainsString('data-commercial-property-operation="editar"', $consultant);
    self::assertStringContainsString('+40 %', $consultant);
    self::assertStringContainsString('$ 7.000.000', $consultant);
    self::assertStringContainsString('Valor m² del sector', $consultant);
    foreach (['Promedio m² del mercado', 'Mediana', 'Rango habitual', 'Muestras'] as $hidden) self::assertStringNotContainsString($hidden, $consultant);

    $_SESSION['scm_user_cargo'] = '11';
    $manager = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    self::assertSame([true, null], [$manager->canAct('inmueble_precio_atipico'), CommercialPriceReview::scopeFor($manager)]);
    $html = CommercialPriceReviewView::render($this->service()->listing(['pa_id' => $listing['rows'][0]['id']], null), [], $manager, 'http://x');
    foreach (['autorizar', 'actualizar', 'reunion'] as $decision) self::assertStringContainsString('data-price-review-decision="' . $decision . '"', $html);
    self::assertStringContainsString('data-price-review-recalculate', $html);
    self::assertStringContainsString('data-commercial-property-detail="A1"', $html);
    self::assertStringContainsString('Promedio m² del mercado', $html);
    self::assertStringContainsString('data-price-review-selected', $html, 'El enlace del aviso abre esa revisión.');
    self::assertDoesNotMatchRegularExpression('/(?<![a-z])slate-/', $html, 'Tokens del panel, no slate-*.');
  }

  public function testSettingsAreValidated(): void
  {
    self::assertSame(['variacion' => 15.0, 'muestras' => 3], CommercialPriceReview::settingsFrom($this->settings));
    CommercialPriceReview::saveSettings($this->settings, ['variacion' => '12,5', 'muestras' => '4'], 1);
    self::assertSame(['variacion' => 12.5, 'muestras' => 4], CommercialPriceReview::settingsFrom($this->settings));
    $this->expectException(\InvalidArgumentException::class);
    CommercialPriceReview::saveSettings($this->settings, ['variacion' => '0', 'muestras' => '4'], 1);
  }
}
