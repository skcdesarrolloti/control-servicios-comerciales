<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialPropertyEntryView;
use Tests\Fixtures\CommercialPropertyEntryDatabase;

require_once dirname(__DIR__) . '/Fixtures/CommercialPropertyEntryDatabase.php';
require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';

/** Copropiedad (propiedad horizontal) y referencia catastral repetida en Ingresar inmueble. */
final class CommercialPropertyBuildingTest extends TestCase
{
  private Database $db;
  private CommercialPropertyEntryService $entry;
  private array $previous;

  protected function setUp(): void
  {
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_user_id'=>1,'scm_employee_id'=>'101','scm_user_cargo'=>'9','scm_user'=>'Funcionario de prueba'];
    $this->db = CommercialPropertyEntryDatabase::create();
    $policy = new CommercialAccessPolicy(new Settings($this->db, false, 'control_servicios_comerciales_config'), $this->db, ['11']);
    $this->entry = new CommercialPropertyEntryService($this->db, $policy);
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  /** @return array<string,string> */
  private function building(array $changes = []): array
  {
    return $changes + ['copropiedad'=>'Conjunto Mirador de Manga','nit'=>'901.222.333-1','administrador'=>'Luis Pardo','contacto'=>'300 555 1212','correo'=>'Admin@Mirador.test'];
  }

  /** @return array<string,string> */
  private function property(array $changes = []): array
  {
    return $changes + ['request_id'=>str_repeat('c',32),'modo_ingreso'=>'nuevo','tipo_captacion'=>'Nueva','id_propietario'=>'10','titulo'=>'Apartamento de prueba','descripcion'=>'Descripción','tipo_oferta'=>'117','tipo_inmueble'=>'104','destinacion'=>'121','pertenece_regimen'=>'Si','area_construida'=>'80','area_privada'=>'75','area_terreno'=>'80','tiene_parqueadero'=>'No','tiene_deposito'=>'No','tiene_vigilancia'=>'Si','habitaciones'=>'2','banos'=>'2','piso'=>'5','precio_arriendo'=>'1500000','precio_administracion'=>'300000','antiguedad_inmueble'=>'1 a 8 años','ano_construccion'=>'2020','avaluo_catastral'=>'100000000','referencia_catastral'=>'CAT-999','estrato'=>'4','procedencia'=>'Internet','amoblado'=>'No','desea_aviso'=>'Si','pais'=>'Colombia','departamento'=>'Antioquia','ciudad'=>'Medellín','barrio'=>'El Poblado','direccion_completa'=>'Calle 10 #20-30','punto_referencia'=>'Frente al parque','direccion_fisica'=>'Calle 10 #20-30','tiene_rnt'=>'No','horario-mudanza-inicio-1'=>'08:00','horario-mudanza-final-1'=>'12:00','horario-mudanza-inicio-2_copy'=>'14:00','horario-mudanza-final-2'=>'17:00'];
  }

  public function testSearchAndRegisterWithoutDuplicates(): void
  {
    $buildings = $this->entry->buildings();
    self::assertSame('5', $buildings->search(100, 'torres')[0]['id']);
    self::assertSame('5', $buildings->search(100, '900555123')[0]['id'], 'El NIT se encuentra aunque esté guardado con puntos.');

    $result = $buildings->register(100, $this->building());
    self::assertTrue($result['created']);
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_copropiedades WHERE _ID=?', [$result['building']['id']]);
    self::assertSame(['Conjunto Mirador de Manga','901222333-1','Luis Pardo','3005551212','admin@mirador.test','101'], [$row['copropiedad'],$row['nit'],$row['administrador'],$row['contacto'],$row['correo'],$row['cct_author_id']]);

    // El mismo NIT (con otro formato o sin dígito de verificación) o el mismo nombre no se duplican.
    self::assertFalse($buildings->register(100, $this->building(['nit'=>'901222333', 'copropiedad'=>'Otro nombre']))['created']);
    self::assertSame('5', $buildings->register(100, $this->building(['nit'=>'800111222', 'copropiedad'=>'edificio torres del mar']))['building']['id']);
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_copropiedades'));
  }

  public function testRegisterNeedsTheBasicDataAndTheTask(): void
  {
    $buildings = $this->entry->buildings();
    foreach ([['copropiedad'=>''], ['nit'=>'12'], ['correo'=>'mal'], ['contacto'=>'123'], ['tipo_cuenta'=>'Otra']] as $change) {
      try { $buildings->register(100, $this->building($change)); self::fail('Se aceptó ' . json_encode($change)); } catch (\InvalidArgumentException $exception) {}
    }
    // Desde el inmueble basta el nombre y el NIT.
    $only = $buildings->register(100, ['copropiedad'=>'Edificio Solo Nombre', 'nit'=>'900111222']);
    self::assertTrue($only['created']);
    self::assertSame('Edificio Solo Nombre', $only['building']['nombre']);
    $html = CommercialPropertyEntryView::render($this->entry, 100);
    self::assertStringContainsString('data-building-field="nit"', $html);
    self::assertStringNotContainsString('data-building-field="administrador"', $html);
    $this->expectException(CommercialSignAccessDenied::class);
    $buildings->search(200, 'torres');
  }

  public function testHorizontalPropertyLinksTheBuildingOnlyIfChosen(): void
  {
    self::assertSame('', $this->entry->validate(100, $this->property())['id_copropiedad'], 'La copropiedad es opcional: sin sus datos el inmueble se guarda igual.');
    try { $this->entry->validate(100, $this->property(['id_copropiedad'=>'999'])); self::fail('Se aceptó una copropiedad que no existe.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('copropiedad', $exception->getMessage()); }
    $data = $this->entry->validate(100, $this->property(['id_copropiedad'=>'5']));
    self::assertSame('5', $data['id_copropiedad']);
    self::assertSame('Edificio Torres del Mar', $data['nombre_del_conjunto'], 'El conjunto sale de la copropiedad si está vacío.');
    self::assertSame('', $this->entry->validate(100, $this->property(['pertenece_regimen'=>'No', 'id_copropiedad'=>'5']))['id_copropiedad'], 'Sin propiedad horizontal no se enlaza copropiedad.');

    $result = $this->entry->save(100, $this->property(['id_copropiedad'=>'5', 'modo_ingreso'=>'adelantado', 'codigo_adelantado'=>'800']));
    self::assertSame('5', (string) $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=? AND meta_key='id_copropiedad'", [$result['id_inmueble']]));
    self::assertSame('5', (string) $this->db->getVar('SELECT id_copropiedad FROM wp_jet_cct_inmuebles WHERE codigo=?', [(string) $result['id_inmueble']]));
    self::assertSame(5, $this->entry->draftBuilding((int) $result['id_inmueble']));
  }

  public function testTheNextPropertyOfTheBuildingReusesItsSocialAreasAndSchedules(): void
  {
    $empty = $this->entry->buildingProfile(100, 5);
    self::assertSame(CommercialPropertyEntryService::DEFAULT_SCHEDULES, $empty['values'], 'Sin datos de la copropiedad se proponen los horarios habituales.');
    self::assertStringContainsString('horarios habituales', $empty['message']);
    $saved = $this->entry->save(100, $this->property(['id_copropiedad'=>'5', 'modo_ingreso'=>'adelantado', 'codigo_adelantado'=>'800', 'zonas_sociales'=>['Piscina','Gimnasio'], 'horario-mudanza-inicio-1'=>'07:00', 'horario-gym-inicio'=>'06:00', 'horario-gym-final'=>'21:00']));
    $building = $this->db->getRow('SELECT * FROM wp_jet_cct_copropiedades WHERE _ID=5');
    self::assertSame(['07:00','12:00','06:00','21:00',null], [$building['horario_mudanza_inicio_1'], $building['horario_mudanza_final_1'], $building['horario_gym_inicio'], $building['horario_gym_final'], $building['horario_piscina_inicio']], 'Los horarios llenados quedan en la copropiedad; los vacíos no.');
    $profile = $this->entry->buildingProfile(100, 5);
    self::assertSame('inmueble #' . $saved['id_inmueble'], $profile['source']);
    self::assertSame(['Piscina','Gimnasio'], $profile['values']['zonas_sociales']);
    self::assertSame(['07:00','12:00','06:00','21:00','09:00'], [$profile['values']['horario-mudanza-inicio-1'], $profile['values']['horario-mudanza-final-1'], $profile['values']['horario-gym-inicio'], $profile['values']['horario-gym-final'], $profile['values']['horario-piscina-inicio']]);
    self::assertStringContainsString('guardados en Edificio Torres del Mar', $profile['message']);
    $self = $this->entry->buildingProfile(100, 5, (int) $saved['id_inmueble'])['values'];
    self::assertArrayNotHasKey('zonas_sociales', $self, 'El inmueble que se está completando no se propone a sí mismo.');
    self::assertSame('06:00', $self['horario-gym-inicio'], 'Los horarios vienen de la copropiedad.');

    // Lo guardado en la copropiedad manda sobre el último inmueble.
    $this->db->update('wp_jet_cct_copropiedades', ['horario_gym_inicio'=>'04:30'], ['_ID'=>5]);
    self::assertSame('04:30', $this->entry->buildingProfile(100, 5)['values']['horario-gym-inicio']);

    // Inmuebles anteriores sin id_copropiedad: se reconocen por el nombre del conjunto.
    $this->db->insert('wp_postmeta', ['post_id'=>900,'meta_key'=>'nombre-conjuto','meta_value'=>'Conjunto Mirador de Manga']);
    $this->db->insert('wp_postmeta', ['post_id'=>900,'meta_key'=>'zonas-sociales','meta_value'=>serialize(['Piscina'])]);
    $mirador = $this->entry->buildings()->register(100, $this->building());
    self::assertSame(['Piscina'], $this->entry->buildingProfile(100, (int) $mirador['building']['id'])['values']['zonas_sociales']);
  }

  public function testRepeatedCadastralReferenceIsReported(): void
  {
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo'=>'700','referencia_catastral'=>'01-02-0345-0006-000','estado'=>'Publicado','direccion'=>'Cra 1 #2-3','barrio'=>'Manga']);
    $matches = $this->entry->cadastralMatches(100, '0102 0345.0006 000');
    self::assertSame('700', $matches[0]['codigo']);
    self::assertSame(['Publicado','Cra 1 #2-3','Manga'], [$matches[0]['estado'], $matches[0]['direccion'], $matches[0]['barrio']]);
    self::assertSame([], $this->entry->cadastralMatches(100, '01-02-0345-0006-000', 700), 'El mismo inmueble no cuenta.');
    self::assertSame([], $this->entry->cadastralMatches(100, '123'));
  }

  public function testFormShowsTheBuildingPickerAndTheCadastralWarning(): void
  {
    $html = CommercialPropertyEntryView::render($this->entry, 100);
    self::assertStringContainsString('data-building-block hidden', $html);
    self::assertStringContainsString('name="id_copropiedad"', $html);
    self::assertStringContainsString('Registrar copropiedad nueva', $html);
    self::assertStringContainsString('data-cadastral-warning', $html);
  }
}
