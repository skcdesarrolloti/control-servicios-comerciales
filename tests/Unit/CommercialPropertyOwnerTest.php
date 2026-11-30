<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Commercial\CommercialPropertyOwnerService;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialPropertyEntryView;
use Tests\Fixtures\CommercialPropertyEntryDatabase;

require_once dirname(__DIR__) . '/Fixtures/CommercialPropertyEntryDatabase.php';
require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';

/** Propietario de Ingresar inmueble: buscarlo o registrarlo como el formulario "Añadir propietario". */
final class CommercialPropertyOwnerTest extends TestCase
{
  private Database $db;
  private CommercialPropertyEntryService $entry;
  private CommercialPropertyOwnerService $owners;
  private array $previous;
  /** @var list<array{to:string,subject:string,html:string,options:array<string,mixed>}> */
  private array $mails = [];

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_user_id'=>1,'scm_employee_id'=>'101','scm_user_cargo'=>'9','scm_user'=>'Funcionario de prueba'];
    $this->db = CommercialPropertyEntryDatabase::create();
    $policy = new CommercialAccessPolicy(new Settings($this->db, false, 'control_servicios_comerciales_config'), $this->db, ['11']);
    $this->entry = new CommercialPropertyEntryService($this->db, $policy);
    $this->owners = new CommercialPropertyOwnerService($this->db, $this->entry, function (string $to, string $subject, string $html, array $options): void { $this->mails[] = compact('to', 'subject', 'html', 'options'); });
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  /** @return array<string,string> */
  private function owner(array $changes = []): array
  {
    return $changes + ['tipo_persona'=>'Natural','nombre'=>'Ana Pérez','tipo_documento'=>'Cédula de ciudadanía','documento'=>'1.017.555.444','expedicion'=>'Medellín',
      'indicativo'=>'+57','celular'=>'300 123 4567','correo'=>'Ana@Example.test','direccion'=>'Calle 1 #2-3','departamento'=>'Antioquia','ciudad'=>'Medellín','sexo'=>'Femenino','cumpleanos'=>'1990-05-20'];
  }

  public function testSearchFindsOwnersByNameOrDocumentDigits(): void
  {
    self::assertSame([], $this->owners->search(100, 'Pr'), 'Con menos de 3 caracteres no se busca.');
    self::assertSame('10', $this->owners->search(100, 'propietario')[0]['id']);
    $this->db->update('wp_jet_cct_propietarios', ['documento'=>'123.456'], ['_ID'=>10]);
    self::assertSame('10', $this->owners->search(100, '123456')[0]['id'], 'El documento se encuentra aunque esté guardado con puntos.');
  }

  public function testRegisterSavesTheOwnerLikeTheWordpressHook(): void
  {
    $result = $this->owners->register(100, $this->owner());
    self::assertTrue($result['created']);
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_propietarios WHERE _ID=?', [$result['owner']['id']]);
    self::assertSame('1017555444', $row['documento'], 'Sin puntos.');
    self::assertSame('3001234567', $row['celular']);
    self::assertSame('ana@example.test', $row['correo']);
    self::assertSame('Colombia', $row['pais'], 'El país sale del indicativo, como el campo oculto del formulario.');
    self::assertSame('No aplica', $row['nombre_juridico']);
    self::assertSame((string) strtotime('1990-05-20'), $row['cumpleanos'], 'Cumpleaños como marca de tiempo.');
    self::assertSame('101', $row['cct_author_id'], 'cct_author_id con el id_empleado real.');
    self::assertSame('3', $row['sucursal']);
    self::assertSame('publish', $row['cct_status']);

    // Correo de bienvenida del hook, encolado al propietario, con el acceso a su menú de propietario (usuario y contraseña: su documento).
    self::assertCount(1, $this->mails);
    [$mail] = $this->mails;
    self::assertSame('ana@example.test', $mail['to']);
    self::assertSame('Le damos la bienvenida, Ana Pérez', $mail['subject']);
    self::assertSame('propietario_bienvenida:' . $result['owner']['id'], $mail['options']['dedupe_key']);
    self::assertStringContainsString('registrado como <b>PROPIETARIO</b>', $mail['html']);
    self::assertStringContainsString('SKC SuCasa Inmobiliaria', $mail['html']);
    self::assertStringContainsString('Su consultor/a asignado es', $mail['html']);
    self::assertStringContainsString('Construimos confianza, protegemos su patrimonio.', $mail['html']);
    self::assertStringContainsString('Ver revista', $mail['html']);
    self::assertStringContainsString('menú de propietario', $mail['html']);
    self::assertStringContainsString('<b>Usuario:</b> 1017555444 y como <b>Contraseña:</b> 1017555444', $mail['html']);
    self::assertStringContainsString('href="' . CommercialPropertyOwnerService::OWNER_PORTAL . '"', $mail['html']);
    self::assertStringContainsString('Entrar a mi menú de propietario', $mail['html']);

    // El mismo documento (con otro formato) no se duplica: se devuelve la ficha existente.
    $again = $this->owners->register(100, $this->owner(['documento'=>'1017555444', 'nombre'=>'Otro nombre']));
    self::assertFalse($again['created']);
    self::assertCount(1, $this->mails, 'Un propietario que ya estaba registrado no recibe otra bienvenida.');
    self::assertSame($result['owner']['id'], $again['owner']['id']);
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_propietarios WHERE documento='1017555444'"));
    self::assertSame('Ana Pérez', $this->db->getVar('SELECT nombre FROM wp_jet_cct_propietarios WHERE _ID=?', [$result['owner']['id']]), 'La ficha existente no se sobrescribe.');

    // Y el inmueble se puede guardar con el propietario recién registrado.
    self::assertSame($result['owner']['id'], $this->entry->validate(100, ['modo_ingreso'=>'nuevo', 'id_propietario'=>$result['owner']['id']] + $this->baseProperty())['id_propietario']);
  }

  public function testLegalPersonNeedsItsRepresentative(): void
  {
    try { $this->owners->register(100, $this->owner(['tipo_persona'=>'Juridica', 'documento'=>'900123456-7'])); self::fail('Se registró una persona jurídica sin representante.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('representante legal', $exception->getMessage()); }
    $result = $this->owners->register(100, $this->owner(['tipo_persona'=>'Juridica', 'documento'=>'900123456-7', 'representante_legal'=>'Luis Gómez', 'documento_legal'=>'71.000.111']));
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_propietarios WHERE _ID=?', [$result['owner']['id']]);
    self::assertSame(['Luis Gómez', '71000111'], [$row['nombre_juridico'], $row['documento_juridico']]);
  }

  public function testInvalidOwnerDataIsRejected(): void
  {
    foreach ([['nombre'=>''], ['tipo_persona'=>'Otra'], ['indicativo'=>'+999'], ['correo'=>'sin-arroba'], ['celular'=>'12'], ['ciudad'=>'Gotham'], ['cumpleanos'=>'2999-01-01']] as $change) {
      try { $this->owners->register(100, $this->owner($change)); self::fail('Se aceptó ' . json_encode($change)); } catch (\InvalidArgumentException $exception) {}
    }
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_propietarios'));
  }

  public function testOnlyWhoCanEnterTheTaskPropertySearchesOrRegisters(): void
  {
    try { $this->owners->search(200, 'propietario'); self::fail('Se buscó desde una tarea ajena.'); } catch (CommercialSignAccessDenied $exception) {}
    $this->expectException(CommercialSignAccessDenied::class);
    $this->owners->register(200, $this->owner());
  }

  public function testFormShowsTheTaskOwnerAndDoesNotLoadEveryOwner(): void
  {
    self::assertSame([], $this->entry->options()['id_propietario']);
    $html = CommercialPropertyEntryView::render($this->entry, 100);
    self::assertStringContainsString('data-owner-picker', $html);
    self::assertStringContainsString('<option value="10" selected>Propietario de prueba · 123456</option>', $html);
    self::assertStringContainsString('Registrar propietario nuevo', $html);
    self::assertStringContainsString('data-owner-field="tipo_persona"', $html);
    // Colombia de primera y elegida de entrada; departamento y ciudad sin el aviso de "OTRO".
    self::assertStringContainsString('data-default="+57"><option value="">Selecciona una opción</option><option value="+57" selected data-pais="Colombia">Colombia</option>', $html);
    self::assertStringNotContainsString('Si no es de Colombia', $html);
  }

  /** @return array<string,string> */
  private function baseProperty(): array
  {
    return ['tipo_captacion'=>'Nueva','titulo'=>'Casa de prueba','descripcion'=>'Descripción del inmueble','tipo_oferta'=>'117','tipo_inmueble'=>'106','destinacion'=>'121','pertenece_regimen'=>'No','area_construida'=>'100','area_terreno'=>'120','tiene_parqueadero'=>'No','tiene_deposito'=>'No','tiene_vigilancia'=>'No','habitaciones'=>'2','banos'=>'1','precio_arriendo'=>'1500000','antiguedad_inmueble'=>'1 a 8 años','ano_construccion'=>'2020','avaluo_catastral'=>'100000000','referencia_catastral'=>'CAT123','estrato'=>'3','procedencia'=>'Internet','amoblado'=>'No','desea_aviso'=>'Si','pais'=>'Colombia','departamento'=>'Antioquia','ciudad'=>'Medellín','barrio'=>'El Poblado','ruta'=>'1','direccion_completa'=>'Calle 10 #20-30','punto_referencia'=>'Frente al parque','direccion_fisica'=>'Calle 10 #20-30','tiene_rnt'=>'No'];
  }
}
