<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\PropertyData\LandState;
use SCM\Commercial\PropertyData\PropertyTypeData;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Api\CommercialActionRouter;
use SCM\Views\CommercialPropertyDataView;
use SCM\Views\CommercialPropertyEntryView;
use Tests\Fixtures\CommercialNotificationsFixture;
use Tests\Fixtures\CommercialPropertyEntryDatabase;

/** Terreno ofrecido de los lotes y datos por tipo de inmueble (SKC 3.1.9.5): reglas, permisos, formulario y lista. */
final class PropertyTypeDataTest extends TestCase
{
  private Database $db;
  private PropertyTypeData $data;
  private array $previous;
  private int $now = 1798390000;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    foreach (['/../src/Core/Helpers.php', '/Fixtures/CommercialPropertyEntryDatabase.php', '/Fixtures/CommercialNotificationsFixture.php'] as $file) require_once dirname(__DIR__) . $file;
    $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY, codigo TEXT, estado TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, destinacion TEXT, barrio TEXT, estrato TEXT, precio_arriendo TEXT, precio_venta TEXT, precio_admin TEXT, area_construida TEXT, area_privada TEXT, area_terreno TEXT, banos TEXT, habitaciones TEXT, parqueadero TEXT, amoblado TEXT, interiores TEXT, exteriores TEXT, zonas_sociales TEXT, id_funcionario TEXT)');
    $pdo->exec('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
    $this->db = new Database($pdo);
    $this->data = new PropertyTypeData($this->db);
    $this->property('84367', ['area_terreno' => '864', 'precio_venta' => '1500000000']);
    $this->property('93013', ['area_terreno' => '000', 'precio_venta' => '155000000']);
    $this->property('152732', ['tipo_negocio' => 'Arriendo/Venta', 'area_terreno' => '4100', 'precio_venta' => '7585000000', 'precio_arriendo' => '116788500', 'id_funcionario' => '9']);
    $this->property('67123', ['area_terreno' => '3225', 'precio_venta' => '14883699465']);
    $this->property('67143', ['area_terreno' => '2192', 'precio_venta' => '10116300535']);
    $this->property('70001', ['tipo_inmueble' => 'Apartamento', 'tipo_negocio' => 'Arriendo', 'destinacion' => 'Vivienda', 'precio_arriendo' => '2500000', 'precio_admin' => '300000', 'area_construida' => '80', 'banos' => '2', 'habitaciones' => '3', 'parqueadero' => 'a:1:{i:0;s:2:"No";}', 'amoblado' => 'No']);
    $this->property('70002', ['tipo_inmueble' => 'Bodega', 'tipo_negocio' => 'Arriendo', 'precio_arriendo' => '9000000', 'area_construida' => '500', 'banos' => '0', 'parqueadero' => 'Si', 'estado' => 'Publico']);
    $this->property('70003', ['tipo_inmueble' => 'Local', 'estado' => 'Arrendado']);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previous;
  }

  private function property(string $code, array $values): void
  {
    $this->db->insert('wp_jet_cct_inmuebles', $values + ['codigo' => $code, 'estado' => 'Publico', 'tipo_inmueble' => 'Lote', 'tipo_negocio' => 'Venta', 'destinacion' => 'Comercio', 'barrio' => 'Bosque', 'estrato' => '3', 'id_funcionario' => '5']);
  }

  private function save(string $code, array $input, bool $validate = false, string $employee = '5', bool $team = true, bool $can = true): string
  {
    return $this->data->save($code, $input + ['version' => $this->data->detail($code, $employee, $team)['version'], 'validar' => $validate ? '1' : ''], $employee, $team, $can, $this->now)['message'];
  }

  private function rejected(callable $operation): string
  {
    try {
      $operation();
    } catch (\InvalidArgumentException | CommercialSignAccessDenied $error) {
      return $error->getMessage();
    }
    self::fail('Debía rechazarlo.');
  }

  public function testTheRuleMeetsTheCasesItSharesWithReportes(): void
  {
    $cases = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/inmuebles/terreno-casos.json'), true)['casos'];
    self::assertGreaterThan(10, count($cases));
    foreach ($cases as $case) {
      $result = LandState::resolve((float) $case['ficha'] ?: null, $case['precios'], $case['filas'], $case['conjunto_de'] ?? '');
      $expected = $case['espera'];
      self::assertSame([$expected['estado'], $expected['validado']], [$result['estado'], $result['validado']], $case['nombre']);
      self::assertEquals($expected['ofrecida'], $result['ofrecida'], $case['nombre']);
      foreach (['arriendo', 'venta'] as $line) if (isset($expected[$line])) self::assertEquals($expected[$line], $result['lineas'][$line]['ofrecida'], $case['nombre']);
    }
  }

  public function testMeasuresAreReadAsTheyAreWrittenHere(): void
  {
    foreach (['1.875' => 1875.0, '1.875,50' => 1875.5, '492,14' => 492.14, '492.14' => 492.14, '10.380.357 m²' => 10380357.0, '20' => 20.0] as $text => $value) self::assertSame($value, PropertyTypeData::decimal((string) $text), (string) $text);
    foreach (['', 'abc', '1.2.3', '12,345,678', '-5'] as $text) self::assertNull(PropertyTypeData::decimal($text), $text);
  }

  public function testALotIsValidatedOnlyWithItsScopePriceAndDocument(): void
  {
    $base = ['total' => '864', 'dt_alcance' => 'total', 'dt_base' => 'total_ofrecido', 'dt_fuente' => 'escritura'];
    self::assertStringContainsString('elige el documento', $this->rejected(fn() => $this->save('84367', ['dt_fuente' => 'propietario'] + $base, true)));
    self::assertStringContainsString('qué parte', $this->rejected(fn() => $this->save('84367', ['dt_alcance' => 'por_confirmar'] + $base, true)));
    self::assertStringContainsString('área total', $this->rejected(fn() => $this->save('93013', ['total' => '0'] + $base, true)));
    self::assertStringContainsString('permiso', $this->rejected(fn() => $this->save('84367', $base, true, '5', true, false)));
    self::assertSame('sin_declarar', $this->data->detail('84367', '5', true)['terreno']['estado'], 'La ficha sola nunca se da por ofrecida.');

    self::assertSame('#84367: datos guardados.', $this->save('84367', $base));
    self::assertSame('por_validar', $this->data->detail('84367', '5', true)['terreno']['estado']);
    self::assertSame('#84367: terreno validado.', $this->save('84367', $base, true));
    $land = $this->data->detail('84367', '5', true)['terreno'];
    self::assertSame([true, 864.0, 'total'], [$land['validado'], $land['ofrecida'], $land['alcance']]);
    self::assertSame('No hubo cambios en el #84367.', $this->save('84367', $base, true), 'Repetir no agrega filas.');
    self::assertSame(2, count($this->data->landRows(['84367'])['84367']), 'Queda lo que decía antes.');

    $this->db->update('wp_jet_cct_inmuebles', ['precio_venta' => '1400000000'], ['codigo' => '84367']);
    self::assertSame('cambio', $this->data->detail('84367', '5', true)['terreno']['estado'], 'Con otro precio hay que validarlo otra vez.');
  }

  public function testAFractionNeverExceedsTheLotAndASetNamesTheOthers(): void
  {
    $fraction = ['total' => '864', 'dt_alcance' => 'fraccion', 'dt_ofrecida' => '900', 'dt_base' => 'total_ofrecido'];
    self::assertStringContainsString('no puede ser más', $this->rejected(fn() => $this->save('84367', $fraction)));
    self::assertStringContainsString('cuántos m²', $this->rejected(fn() => $this->save('84367', ['dt_ofrecida' => ''] + $fraction)));
    $set = ['total' => '3225', 'dt_alcance' => 'conjunto', 'dt_ofrecida' => '5.417', 'dt_codigos' => '67143', 'dt_base' => 'total_ofrecido', 'dt_fuente' => 'escritura'];
    self::assertStringContainsString('otros lotes', $this->rejected(fn() => $this->save('67123', ['dt_codigos' => '67123'] + $set)));
    self::assertStringContainsString('No existe', $this->rejected(fn() => $this->save('67123', ['dt_codigos' => '99999'] + $set)));
    self::assertStringContainsString('no es un lote', $this->rejected(fn() => $this->save('67123', ['dt_codigos' => '70001'] + $set)));
    $this->save('67123', $set, true);
    self::assertSame(5417.0, $this->data->detail('67123', '5', true)['terreno']['ofrecida']);
    $other = $this->data->detail('67143', '5', true);
    self::assertSame(['en_conjunto', null, '67123'], [$other['terreno']['estado'], $other['terreno']['ofrecida'], $other['conjunto_de']], 'El total no se repite en el otro lote.');
    self::assertArrayNotHasKey('terreno', $other['falta']);
  }

  public function testAMixedLotMayOfferDifferentPortions(): void
  {
    $common = ['operacion' => '', 'total' => '4100', 'dt_alcance' => 'total', 'dt_base' => 'total_ofrecido', 'dt_fuente' => 'plano'];
    $this->save('152732', $common, true);
    self::assertTrue($this->data->detail('152732', '5', true)['terreno']['validado']);
    $this->save('152732', ['operacion' => 'arriendo', 'dt_alcance' => 'fraccion', 'dt_ofrecida' => '2050'] + $common, true);
    $land = $this->data->detail('152732', '5', true)['terreno'];
    self::assertSame(['distinto_por_operacion', false, null, 2050.0, 4100.0], [$land['estado'], $land['validado'], $land['ofrecida'], $land['lineas']['arriendo']['ofrecida'], $land['lineas']['venta']['ofrecida']]);
    self::assertArrayNotHasKey('terreno', $this->data->detail('152732', '5', true)['falta'], 'Las dos partes están comprobadas: ya no está pendiente.');
    self::assertStringContainsString('para qué precio', $this->rejected(fn() => $this->save('84367', ['operacion' => 'arriendo'] + $common)));
  }

  public function testEachTypeAsksForItsOwnDataAndNoIsAnAnswer(): void
  {
    self::assertSame(['frente_m'], array_keys(PropertyTypeData::fields('Lote', false, false)));
    self::assertSame(['frente_m', 'altura_m', 'acceso_carga'], array_keys(PropertyTypeData::fields('Bodega', true, false)));
    self::assertSame(['ascensor', 'administracion_incluida'], array_keys(PropertyTypeData::fields('Apartamento', true, true)));
    self::assertSame([], PropertyTypeData::fields('Casa', true, false));

    self::assertSame(['Piso', 'Ascensor', 'Administración incluida'], array_values($this->data->detail('70001', '5', true)['falta']), 'Sin parqueadero es una respuesta.');
    $this->db->insert('wp_postmeta', ['post_id' => 70001, 'meta_key' => 'piso', 'meta_value' => '4']);
    $this->save('70001', ['dt_ascensor' => 'No', 'dt_administracion_incluida' => 'Si']);
    $detail = $this->data->detail('70001', '5', true);
    self::assertSame([[], ['ascensor' => 'Ascensor: No', 'administracion_incluida' => 'Administración incluida: Sí']], [$detail['falta'], $detail['datos']]);
    $this->db->update('wp_jet_cct_inmuebles', ['interiores' => '["Ascensor Privado"]', 'banos' => ''], ['codigo' => '70001']);
    self::assertSame(['Baños'], array_values($this->data->detail('70001', '5', true)['falta']));

    $this->db->update('wp_jet_cct_inmuebles', ['interiores' => '["Acceso para camiones"]'], ['codigo' => '70002']);
    self::assertSame('Entrada para camiones: Sí', $this->data->detail('70002', '5', true)['datos']['acceso_carga'], 'Ya está en las características: no se pregunta otra vez.');
    $this->save('70002', ['dt_frente_m' => '12,5', 'dt_altura_m' => '8', 'dt_na_acceso_carga' => '1', 'dt_motivo_acceso_carga' => 'Queda en una calle peatonal']);
    self::assertSame(['Frente: 12,5 m', 'Altura libre: 8 m', 'Entrada para camiones: no aplica (Queda en una calle peatonal)'], array_values($this->data->detail('70002', '5', true)['datos']));
    self::assertStringContainsString('por qué no aplica', $this->rejected(fn() => $this->save('70002', ['dt_na_frente_m' => '1'])));
    self::assertStringContainsString('número válido', $this->rejected(fn() => $this->save('70002', ['dt_altura_m' => '500'])));
    $this->save('70002', ['dt_altura_m' => '']);
    self::assertSame(['Altura libre'], array_values($this->data->detail('70002', '5', true)['falta']), 'Un dato borrado vuelve a faltar.');
  }

  public function testTheListGroupsFiltersAndRespectsWhoLooks(): void
  {
    $all = $this->data->listing([], '5', true);
    self::assertSame(['terreno' => 5, 'datos' => 7, 'completos' => 0, 'todos' => 7], $all['counts']);
    self::assertSame('93013', $all['rows'][0]['codigo'], 'Primero el que no tiene área.');
    self::assertSame(['152732'], array_column($this->data->listing([], '9', false)['rows'], 'codigo'), 'Sin alcance de equipo, solo los suyos.');
    self::assertSame(0, $this->data->listing([], '', false)['total']);
    self::assertSame(['70002'], array_column($this->data->listing(['grupo_dato' => 'datos', 'campo_dato' => 'altura_m'], '5', true)['rows'], 'codigo'));
    self::assertSame(['84367'], array_column($this->data->listing(['busqueda' => '#84367'], '5', true)['rows'], 'codigo'));
    self::assertNotContains('70003', array_column($this->data->listing(['grupo_dato' => 'todos'], '5', true)['rows'], 'codigo'), 'Un arrendado no se pide completar.');
    self::assertStringContainsString('tus inmuebles', $this->rejected(fn() => $this->data->detail('84367', '9', false)));
    self::assertStringContainsString('mientras los tenías abiertos', $this->rejected(fn() => $this->data->save('84367', ['version' => 'vieja'], '5', true, true, $this->now)));
  }

  public function testTheListAndItsWindowEscapeAndUseThePanelStyle(): void
  {
    $this->db->update('wp_jet_cct_inmuebles', ['barrio' => 'Bosque <b>'], ['codigo' => '84367']);
    $html = CommercialPropertyDataView::render($this->data->listing([], '5', true), [], 'http://x', [['id' => '5', 'name' => 'Ana']]);
    self::assertStringContainsString('data-property-data="84367"', $html);
    self::assertStringContainsString('Bosque &lt;b&gt;', $html);
    self::assertStringContainsString('$ 1.850.000 por m² de la ficha', $html);
    self::assertDoesNotMatchRegularExpression('/-slate-\d/', $html);
    $form = CommercialPropertyDataView::form($this->data->detail('152732', '5', true), true);
    self::assertStringContainsString('name="operacion"', $form);
    self::assertStringContainsString('name="validar"', $form);
    self::assertStringContainsString('value="4.100"', $form);
    self::assertStringNotContainsString('name="validar"', CommercialPropertyDataView::form($this->data->detail('84367', '5', true), false));
    self::assertStringNotContainsString('name="operacion"', CommercialPropertyDataView::form($this->data->detail('84367', '5', true), false));
  }

  public function testTheFileShowsTheLandArea(): void
  {
    $file = static fn(array $row): string => preg_replace('/\s+/', ' ', strip_tags(\SCM\Views\CommercialDashboardView::renderPropertyDetailModalContent($row + ['codigo' => '1'], false)));
    self::assertStringContainsString('Área de terreno: 492,14 m²', $file(['tipo_inmueble' => 'Lote', 'area_terreno' => '492.14']));
    self::assertStringContainsString('Área de terreno: -', $file(['tipo_inmueble' => 'Lote', 'area_terreno' => '000']));
    self::assertStringNotContainsString('Área de terreno', $file(['tipo_inmueble' => 'Apartamento', 'area_terreno' => '']));
  }

  public function testItStartsInTrialAndIsOptIn(): void
  {
    self::assertContains(PropertyTypeData::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertContains(PropertyTypeData::SUBVIEW, CommercialAccessPolicy::OPT_IN_SUBVIEWS['inmuebles']);
    [$db, $policy] = CommercialNotificationsFixture::make(true);
    self::assertFalse($policy->canSubview('inmuebles', PropertyTypeData::SUBVIEW), 'En prueba no le sale ni a los administradores.');
    $_SESSION['scm_employee_id'] = ModuleActivation::DEFAULT_EMPLOYEE;
    self::assertTrue($policy->canSubview('inmuebles', PropertyTypeData::SUBVIEW));
    $route = new \ReflectionMethod(CommercialActionRouter::class, 'controllerMethod');
    self::assertSame(['propertyDataForm', 'propertyDataSave'], [$route->invoke(null, 'commercial_property_data_form'), $route->invoke(null, 'commercial_property_data_save')]);
    foreach ([\SCM\Controllers\CommercialDashboardController::class, \SCM\Http\Controller\CommercialApiController::class] as $class) {
      $filters = (new \ReflectionMethod($class, 'propertyFilters'))->invoke((new \ReflectionClass($class))->newInstanceWithoutConstructor(), ['property_subtab' => 'datos_tipo', 'grupo_dato' => 'datos', 'tipo_dato' => 'Bodega', 'campo_dato' => 'altura_m'], false);
      self::assertSame(['datos_tipo', 'datos', 'Bodega', 'altura_m'], [$filters['property_subtab'], $filters['grupo_dato'], $filters['tipo_dato'], $filters['campo_dato']]);
    }
  }

  public function testThePropertyFormSavesWhatItSaysWithoutBlocking(): void
  {
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $_SESSION = ['scm_user_id' => 1, 'scm_employee_id' => '101', 'scm_user_cargo' => '9', 'scm_user' => 'Funcionario de prueba'];
    $db = CommercialPropertyEntryDatabase::create();
    $policy = new CommercialAccessPolicy(new Settings($db, false, 'control_servicios_comerciales_config'), $db, ['11']);
    $service = static fn(bool $enabled): CommercialPropertyEntryService => new CommercialPropertyEntryService($db, $policy, ['datos_tipo' => $enabled]);
    self::assertStringNotContainsString('data-pd-entry', CommercialPropertyEntryView::render($service(false), 100), 'A los demás no les cambia nada.');
    self::assertStringContainsString('data-pd-entry', CommercialPropertyEntryView::render($service(true), 100));

    $input = ['request_id' => str_repeat('c', 32), 'modo_ingreso' => 'nuevo', 'tipo_captacion' => 'Nueva', 'id_propietario' => '10', 'titulo' => 'Lote de prueba', 'descripcion' => 'Lote', 'tipo_oferta' => '119', 'tipo_inmueble' => '113', 'destinacion' => '121', 'pertenece_regimen' => 'No', 'area_construida' => '0', 'area_terreno' => '500', 'precio_venta' => '150000000', 'acepta_permuta' => 'No', 'antiguedad_inmueble' => '1 a 8 años', 'ano_construccion' => '2020', 'avaluo_catastral' => '100000000', 'referencia_catastral' => 'CAT123', 'estrato' => '3', 'procedencia' => 'Internet', 'amoblado' => 'No', 'desea_aviso' => 'Si', 'pais' => 'Colombia', 'departamento' => 'Antioquia', 'ciudad' => 'Medellín', 'barrio' => 'El Poblado', 'ruta' => '1', 'direccion_completa' => 'Calle 10', 'punto_referencia' => 'Parque', 'direccion_fisica' => 'Calle 10', 'tiene_rnt' => 'No'];
    $code = (string) $service(true)->save(100, $input + ['dt_presente' => '1', 'dt_alcance' => 'fraccion', 'dt_ofrecida' => '', 'dt_base' => 'total_ofrecido', 'dt_frente_m' => '14', 'dt_na_altura_m' => '1'])['id_inmueble'];
    $data = new PropertyTypeData($db);
    $row = $data->landRows([$code])[$code][0];
    self::assertSame(['por_confirmar', 'declarado', 'formulario', '101', '500|-|150000000'], [$row['alcance'], $row['estado'], $row['origen'], $row['id_empleado'], $row['huella']], 'Lo que quedó a medias no frena: queda pendiente.');
    self::assertSame(['14'], array_column($data->values([$code])[$code], 'valor'), 'La altura no es de un lote.');
    [$land, $values] = $service(true)->typeDataSaved((int) $code);
    self::assertSame(['por_validar', '14'], [$land['estado'], $values['frente_m']['valor']]);
    self::assertSame([[], []], $service(false)->typeDataSaved((int) $code));
  }
}
