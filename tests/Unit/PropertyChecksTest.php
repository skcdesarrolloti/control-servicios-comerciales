<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\PropertyChecks\MoneyWords;
use SCM\Commercial\PropertyChecks\PropertyChecks;
use SCM\Commercial\PropertyChecks\PropertyChecksRequired;
use SCM\Commercial\PropertyChecks\PropertyChecksService;
use SCM\Commercial\PropertyChecks\PropertyTextReader;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Api\CommercialActionRouter;
use SCM\Views\CommercialPropertyEntryView;
use Tests\Fixtures\CommercialPropertyEntryDatabase;

/** Avisos al llenar el inmueble (SKC 3.1.6 v3): reglas, confirmación, publicación directa y formulario. */
final class PropertyChecksTest extends TestCase
{
  private Database $db;
  private CommercialAccessPolicy $policy;
  private array $previous;
  private int $now = 1798390000;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialPropertyEntryDatabase.php';
    $_SESSION = ['scm_user_id' => 1, 'scm_employee_id' => '101', 'scm_user_cargo' => '9', 'scm_user' => 'Funcionario de prueba'];
    $this->db = CommercialPropertyEntryDatabase::create();
    $this->policy = new CommercialAccessPolicy(new Settings($this->db, false, 'control_servicios_comerciales_config'), $this->db, ['11']);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previous;
  }

  /** Un apartamento que cuadra, con los cambios de cada caso. */
  private function data(array $changes = []): array
  {
    return $changes + ['tipo' => 'Apartamento', 'oferta' => 'venta', 'destinacion' => 'Vivienda', 'rph' => true, 'construida' => 100.0, 'privada' => 90.0, 'terreno' => 0.0, 'arriendo' => 0.0, 'venta' => 450000000.0, 'admin' => 0.0, 'iva' => false, 'incluida' => '', 'estrato' => '5',
      'habitaciones' => '3', 'banos' => '2', 'parqueadero' => 'Si', 'parqueaderos' => '1', 'vigilancia' => 'Si', 'deposito' => 'No', 'amoblado' => 'No', 'antiguedad' => '', 'ano' => 0, 'avaluo' => 200000000.0, 'matricula' => '', 'barrio' => 'Manga', 'ciudad' => 'Cartagena', 'direccion' => '',
      'latitud' => '', 'longitud' => '', 'ascensor' => '', 'acceso_carga' => '', 'caracteristicas' => [], 'titulo' => 'Apartamento en Manga', 'descripcion' => 'Apartamento en venta con 3 habitaciones, 2 baños y 90 m².'];
  }

  /** @return array<string,string> regla => nivel */
  private function found(array $changes = [], array $context = []): array
  {
    return array_column(PropertyChecks::evaluate($this->data($changes), $context), 'nivel', 'codigo');
  }

  public function testAPropertyThatMatchesHasNoNotices(): void
  {
    self::assertSame([], $this->found());
  }

  public function testAreasOutOfScaleAreAskedAndNeverRejected(): void
  {
    self::assertSame(['area_rara' => 'revisar'], $this->found(['tipo' => 'Bodega', 'rph' => false, 'construida' => 1.2, 'privada' => 0.0, 'venta' => 900000000.0, 'habitaciones' => '', 'descripcion' => '']));
    self::assertSame(['privada_mayor' => 'revisar'], $this->found(['privada' => 130.0, 'descripcion' => '']));
    self::assertSame(['cambio_area_privada' => 'revisar'], $this->found([], ['antes' => ['privada' => 900.0]]));
    self::assertSame([], $this->found([], ['antes' => ['privada' => 80.0, 'venta' => 400000000.0]]), 'Un ajuste normal no se pregunta.');
    self::assertSame([], $this->found(['tipo' => 'Lote', 'construida' => 0.0, 'privada' => 0.0, 'terreno' => 864.0, 'habitaciones' => '', 'banos' => '', 'parqueadero' => '', 'parqueaderos' => '', 'descripcion' => '']), 'A un lote no se le pide construcción.');
  }

  public function testPricesInTheWrongFieldOrWithAZeroMoreAreSeen(): void
  {
    self::assertSame(['precios_invertidos' => 'corregir'], $this->found(['oferta' => 'arriendo/venta', 'arriendo' => 450000000.0, 'venta' => 3000000.0, 'avaluo' => 0.0]));
    self::assertSame(['precios_invertidos' => 'corregir'], $this->found(['oferta' => 'arriendo/venta', 'arriendo' => 450000000.0]), 'El mismo valor en los dos.');
    $rent = ['oferta' => 'arriendo', 'venta' => 0.0, 'descripcion' => ''];
    self::assertSame(['precio_raro_arriendo' => 'revisar'], $this->found(['arriendo' => 450000000.0] + $rent));
    self::assertSame(['precio_raro_venta' => 'revisar'], $this->found(['venta' => 3000000.0, 'avaluo' => 0.0]));
    self::assertSame(['mixto_no_cuadra' => 'revisar'], $this->found(['oferta' => 'arriendo/venta', 'arriendo' => 25000000.0]));
    self::assertSame(['cambio_precio_venta' => 'revisar'], $this->found([], ['antes' => ['venta' => 45000000.0]]));
    self::assertSame(['admin_mayor' => 'revisar'], $this->found(['arriendo' => 2000000.0, 'admin' => 3000000.0] + $rent));
    self::assertSame(['avaluo_mayor' => 'revisar'], $this->found(['avaluo' => 450000000.0]));
  }

  public function testCountsAndDatesContradictEachOther(): void
  {
    self::assertSame(['parqueadero_cero' => 'corregir'], $this->found(['parqueaderos' => '0']));
    self::assertSame(['entero_banos' => 'corregir'], $this->found(['banos' => '2.5', 'descripcion' => '']));
    self::assertSame(['antiguedad' => 'revisar'], $this->found(['antiguedad' => '1 a 8 años', 'ano' => (int) date('Y') - 30]));
    self::assertSame([], $this->found(['antiguedad' => '1 a 8 años', 'ano' => (int) date('Y') - 5]));
    self::assertSame(['estrato_uso' => 'revisar'], $this->found(['estrato' => 'Comercial']));
    self::assertSame(['caracteristica_vigilancia' => 'revisar'], $this->found(['vigilancia' => 'No', 'caracteristicas' => ['Porteria / Vigilancia']]));
  }

  public function testThePlaceAndTheOtherPropertiesAreCompared(): void
  {
    self::assertSame(['punto_invalido' => 'corregir'], $this->found([], ['punto' => ['fuera' => true, 'km' => 0.0, 'barrio' => '']]));
    self::assertSame(['punto_lejos' => 'revisar'], $this->found([], ['punto' => ['fuera' => false, 'km' => 7.4, 'barrio' => 'Crespo']]));
    self::assertSame([], $this->found([], ['punto' => ['fuera' => false, 'km' => 0.6, 'barrio' => 'Pie de la Popa']]), 'Al borde del barrio no se molesta.');
    self::assertSame(['repetido_matricula' => 'revisar'], $this->found([], ['iguales' => [['codigo' => '700', 'motivo' => 'matricula', 'estado' => 'Arrendado']]]));
  }

  public function testTheTextIsComparedAndItsFragmentShown(): void
  {
    $notice = static fn(array $changes): array => PropertyChecks::evaluate($changes)[0] ?? [];
    $area = $notice($this->data(['descripcion' => 'Amplio apartamento de 160 mts2 con balcón de 8 m²']));
    self::assertSame(['texto_area', '160 mts2', ['descripcion']], [$area['codigo'], $area['fragmento'], $area['campos']]);
    self::assertSame('$ 295.000.000', $notice($this->data(['descripcion' => 'Área de 90 m². Precio: $ 295.000.000 negociables']))['fragmento']);
    self::assertSame(['texto_negocio' => 'revisar'], $this->found(['descripcion' => 'Se arrienda hermoso apartamento']));
    self::assertSame(['texto_amoblado' => 'revisar'], $this->found(['descripcion' => 'Se entrega totalmente amoblado']));
    self::assertSame([], $this->found(['descripcion' => 'Se entrega sin amoblar, a 200 metros de la playa']), 'Una distancia no es un área.');
    self::assertSame(['texto_habitaciones' => 'revisar'], $this->found(['descripcion' => 'Cuenta con cinco habitaciones']));
    self::assertSame([], $this->found(['habitaciones' => '4', 'descripcion' => 'Tiene 3 habitaciones y cuarto de servicio']), 'La de servicio puede contar.');
    self::assertSame(['titulo_barrio' => 'revisar'], $this->found(['titulo' => 'Apartamento en Bocagrande'], ['barrios' => ['Manga', 'Bocagrande', 'Crespo']]));
    self::assertSame([], $this->found(['descripcion' => 'Cerca de Bocagrande'], ['barrios' => ['Manga', 'Bocagrande']]), 'En la descripción se nombran barrios vecinos con razón.');
    self::assertSame([['valor' => 2, 'texto' => 'dos baños']], PropertyTextReader::counts('Más arriba, dos baños', 'banos?'), 'Las tildes no corren la cita.');
  }

  public function testTheSummaryReadsTheAmountsWithoutAddingTwice(): void
  {
    self::assertSame('ciento cincuenta y cinco millones de pesos', MoneyWords::pesos(155000000));
    self::assertSame('dos millones quinientos mil pesos', MoneyWords::pesos(2500000));
    self::assertSame('veintiún mil cien pesos', MoneyWords::pesos(21100));
    $rent = ['oferta' => 'arriendo', 'venta' => 0.0, 'arriendo' => 9000000.0, 'admin' => 1000000.0, 'iva' => true];
    self::assertStringContainsString('$ 100.000 por m² (área privada: 90 m²)', PropertyChecks::summary($this->data($rent))[0]['texto']);
    self::assertSame('Paga al mes: $ 11.710.000', PropertyChecks::summary($this->data($rent))[1]['titulo']);
    $included = PropertyChecks::summary($this->data(['incluida' => 'Si', 'iva' => false] + $rent))[1];
    self::assertSame('Paga al mes: $ 9.000.000', $included['titulo']);
    self::assertStringContainsString('no se suma dos veces', $included['texto']);
  }

  private function entry(bool $enabled = true): CommercialPropertyEntryService
  {
    return new CommercialPropertyEntryService($this->db, $this->policy, ['avisos_formulario' => $enabled]);
  }

  private function input(array $changes = []): array
  {
    return $changes + ['request_id' => str_repeat('d', 32), 'modo_ingreso' => 'nuevo', 'tipo_captacion' => 'Nueva', 'id_propietario' => '10', 'titulo' => 'Casa de prueba', 'descripcion' => 'Casa para arrendar', 'tipo_oferta' => '117', 'tipo_inmueble' => '106', 'destinacion' => '121', 'pertenece_regimen' => 'No', 'area_construida' => '100', 'area_terreno' => '120', 'tiene_parqueadero' => 'No', 'tiene_deposito' => 'No', 'tiene_vigilancia' => 'No', 'habitaciones' => '2', 'banos' => '1', 'precio_arriendo' => '1.500.000', 'antiguedad_inmueble' => '1 a 8 años', 'ano_construccion' => '2020', 'avaluo_catastral' => '100000000', 'referencia_catastral' => 'CAT123', 'estrato' => '3', 'procedencia' => 'Internet', 'amoblado' => 'No', 'desea_aviso' => 'Si', 'pais' => 'Colombia', 'departamento' => 'Antioquia', 'ciudad' => 'Medellín', 'barrio' => 'El Poblado', 'ruta' => '1', 'direccion_completa' => 'Calle 10', 'punto_referencia' => 'Parque', 'direccion_fisica' => 'Calle 10', 'tiene_rnt' => 'No'];
  }

  private function rows(): array
  {
    return $this->db->getResults('SELECT * FROM wp_scm_property_checks ORDER BY id');
  }

  public function testDraftsAreSavedAndPublishingAsksOnlyOnce(): void
  {
    $checks = $this->entry()->checks();
    $wrong = $this->input(['precio_arriendo' => '150.000.000']);
    $checks->beforeSave('editar', 700, $wrong, '101', $this->now);
    self::assertSame(['0', 'editar'], [(string) $this->rows()[0]['bloqueado'], $this->rows()[0]['operacion']], 'Un borrador se guarda siempre, y queda anotado.');

    try {
      $checks->beforeSave('publicar', 700, $wrong, '101', $this->now);
      self::fail('Debía pedir que se confirme.');
    } catch (PropertyChecksRequired $error) {
      self::assertStringContainsString('no se publicó: hay uno por confirmar', $error->getMessage());
      self::assertSame('precio_raro_arriendo', $error->checks[0]['codigo']);
    }
    self::assertSame('1', (string) $this->rows()[1]['bloqueado'], 'El intento queda aunque no se publique.');
    $value = $error->checks[0]['valor'];
    foreach ([['rv_ok_precio_raro_arriendo' => '1', 'rv_valor_precio_raro_arriendo' => $value], ['rv_ok_precio_raro_arriendo' => '1', 'rv_valor_precio_raro_arriendo' => '$ 1', 'rv_por_precio_raro_arriendo' => 'Está bien']] as $weak) {
      try {
        $checks->beforeSave('publicar', 700, $weak + $wrong, '101', $this->now);
        self::fail('Sin motivo, o con otro valor, no vale.');
      } catch (PropertyChecksRequired) {
      }
    }
    $checks->beforeSave('publicar', 700, ['rv_ok_precio_raro_arriendo' => '1', 'rv_valor_precio_raro_arriendo' => $value, 'rv_por_precio_raro_arriendo' => 'Es una mansión para eventos'] + $wrong, '101', $this->now);
    $checks->beforeSave('actualizar', 700, $wrong, '101', $this->now);
    self::assertSame('0', (string) $this->rows()[5]['bloqueado'], 'Lo ya confirmado no se pregunta otra vez.');
    $this->expectException(PropertyChecksRequired::class);
    $checks->beforeSave('publicar', 700, $this->input(['precio_arriendo' => '190.000.000']), '101', $this->now);
  }

  public function testAContradictionCannotBeConfirmed(): void
  {
    $this->expectException(PropertyChecksRequired::class);
    $this->expectExceptionMessage('un dato por corregir');
    $this->entry()->checks()->beforeSave('publicar', 700, $this->input(['tiene_parqueadero' => 'Si', 'parqueaderos' => '0', 'rv_ok_parqueadero_cero' => '1', 'rv_valor_parqueadero_cero' => '0', 'rv_por_parqueadero_cero' => 'Porque sí']), '101', $this->now);
  }

  public function testANewPropertyIsNotedAndADirectPublicationIsReviewed(): void
  {
    $entry = $this->entry();
    $input = $this->input(['precio_arriendo' => '150.000.000']);
    $code = (int) $entry->save(100, $input)['id_inmueble'];
    $entry->checks()->afterEntry($code, $input, '101', $this->now);
    self::assertSame([(string) $code, 'ingresar', '0'], [$this->rows()[0]['codigo'], $this->rows()[0]['operacion'], (string) $this->rows()[0]['bloqueado']]);
    try {
      $entry->checks()->beforePublish($code, '101', $this->now);
      self::fail('Publicar directo también revisa lo guardado.');
    } catch (PropertyChecksRequired $error) {
      self::assertSame(['precio_raro_arriendo'], array_column($error->checks, 'codigo'));
    }
    $entry->checks()->beforePublish($code, '101', $this->now, true);
    self::assertSame('0', (string) $this->rows()[2]['bloqueado'], 'Gerencia ya autorizó el precio.');
    $live = $entry->checks()->live('publicar', $code, $input);
    self::assertSame([true, 'precio_raro_arriendo', ''], [$live['frena'], $live['avisos'][0]['codigo'], $live['avisos'][0]['confirmado']]);
    self::assertCount(3, $this->rows(), 'Mirar no guarda nada.');
  }

  public function testItStartsInTrialAndTheFormOnlyChangesForThatPerson(): void
  {
    self::assertNull($this->entry(false)->checks());
    self::assertStringNotContainsString('data-checks-list', CommercialPropertyEntryView::render($this->entry(false), 100));
    $html = CommercialPropertyEntryView::render($this->entry(), 100);
    self::assertStringContainsString('data-checks-list', $html);
    self::assertStringContainsString('data-checks-summary', $html);
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    self::assertTrue(PropertyChecksService::enabled($settings, ModuleActivation::DEFAULT_EMPLOYEE));
    self::assertFalse(PropertyChecksService::enabled($settings, '101'));
    self::assertSame('propertyChecks', (new \ReflectionMethod(CommercialActionRouter::class, 'controllerMethod'))->invoke(null, 'commercial_property_checks'));
  }

  public function testEveryTypeHasItsRange(): void
  {
    $types = array_keys(\SCM\Commercial\PropertyData\PropertyTypeData::rules()['tipos']);
    $ranges = PropertyChecks::rules()['rangos'];
    sort($types);
    ksort($ranges);
    self::assertSame($types, array_keys($ranges));
  }
}
