<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\Calls\CommercialCallsService;
use SCM\Commercial\Calls\CommercialCallsSmartFill;
use SCM\Commercial\Calls\PublicTaskConversation;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Support\PublicTaskAccess;
use SCM\Support\StaffTaskLink;
use SCM\Views\PublicTaskView;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Api\CommercialActionRouter;
use SCM\Views\CommercialCallsView;
use Tests\Fixtures\CommercialCallsDatabase;

final class CommercialCallsTest extends TestCase
{
  private Database $db;
  private array $previousSession;
  /** @var list<string> */
  private array $tempFiles = [];

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->db = CommercialCallsDatabase::create();
    $this->login('101', '9');
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
    CommercialCallsSmartFill::$allowLocalFiles = false;
    foreach ($this->tempFiles as $path) @unlink($path);
  }

  private function login(string $employee, string $cargo): void
  {
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => (int) $employee, 'scm_employee_id' => $employee, 'scm_user_cargo' => $cargo, 'scm_user' => 'Prueba'];
  }

  private function service(?CommercialCallsNotifier $notifier = null): CommercialCallsService
  {
    return new CommercialCallsService($this->db, new Settings($this->db), CommercialCallsDatabase::policy($this->db), [], $notifier ?? new CommercialCallsNotifier($this->db, new Settings($this->db), static function (): void {}));
  }

  private function row(int $id): array
  {
    return $this->db->getRow('SELECT * FROM wp_jet_cct_cct_llamadas WHERE _ID = ?', [$id]) ?? [];
  }

  private function create(array $override = []): int
  {
    return $this->service()->save(CommercialCallsDatabase::validInput($override))['id'];
  }

  private function taskInput(int $id, array $override = []): array
  {
    return $override + ['id' => (string) $id, 'solicitante' => 'Laura Prueba', 'correo_solicitante' => 'laura@example.test', 'celular_solicitante' => '3001234567', 'prioridad' => 'Prioridad comercial', 'tema_ayuda' => 'Arriendo', 'asunto' => 'Busca arriendo', 'descripcion' => 'Detalle', 'tiene_presupuesto' => 'Si', 'presupuesto' => '1.000.000', 'incluye_administracion' => 'No sabe', 'tipo_inmueble' => 'Apartamento', 'destinacion' => 'Vivienda', 'barrio' => 'Laureles', 'proposito' => 'Para vivir', 'uso' => 'Habitar', 'factores' => ['Espacio']];
  }

  public function testRegisteredInPermissionsAndRouter(): void
  {
    self::assertArrayHasKey('llamadas', CommercialAccessPolicy::VIEWS);
    self::assertContains('llamadas', CommercialAccessPolicy::VIEW_GROUPS['Actividades comerciales']);
    self::assertArrayHasKey('llamadas', CommercialAccessPolicy::SCOPED_VIEWS);
    foreach (['llamadas_crear', 'llamadas_editar', 'llamadas_tarea'] as $action) {
      self::assertArrayHasKey($action, CommercialAccessPolicy::ACTIONS);
    }
    self::assertSame('save', CommercialActionRouter::CALL_ACTIONS['commercial_calls_save']);
  }

  public function testCreateSavesMedioAndAuthorAsEmployeeId(): void
  {
    $call = $this->row($this->create());
    self::assertSame('Referido', $call['medio']);
    self::assertSame('101', $call['cct_author_id']);
    self::assertSame('3001234567', $call['celular']);
    self::assertSame('1', $call['sucursal']);
  }

  public function testCreateRequiresMedio(): void
  {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('medio');
    $this->create(['medio' => '']);
  }

  public function testEditFixesMedioOnlyWithoutTaskAndNeverTheDate(): void
  {
    $id = $this->create();
    $before = $this->row($id);
    $form = CommercialCallsView::form($this->service()->formData(['id' => (string) $id]), $this->service()->options());
    self::assertStringContainsString('<select name="medio"', $form, 'Sin tarea, el medio se puede corregir.');
    $this->service()->save(CommercialCallsDatabase::validInput(['id' => (string) $id, 'medio' => 'Aviso', 'fecha' => '2020-01-01', 'cliente' => 'Laura Editada']));
    $after = $this->row($id);
    self::assertSame('Aviso', $after['medio']);
    self::assertSame($before['fecha'], $after['fecha']);
    self::assertSame('Laura Editada', $after['cliente']);
    $this->service()->createTask($this->taskInput($id));
    $form = CommercialCallsView::form($this->service()->formData(['id' => (string) $id]), $this->service()->options());
    self::assertStringNotContainsString('<select name="medio"', $form, 'Con tarea, el medio queda fijo.');
    self::assertStringNotContainsString('<select name="merece_ticket"', $form);
    $this->service()->save(CommercialCallsDatabase::validInput(['id' => (string) $id, 'medio' => 'Referido', 'merece_ticket' => 'No']));
    self::assertSame('Aviso', $this->row($id)['medio']);
    self::assertSame('Si', $this->row($id)['merece_ticket']);
  }

  public function testFixingMedioAwayFromClubPphDropsThePartner(): void
  {
    $id = $this->create(['medio' => 'Club PPH', 'tarjeta_pph' => 'TAR-1', 'merece_ticket' => 'No']);
    self::assertSame('1', $this->row($id)['id_pph']);
    $this->service()->save(CommercialCallsDatabase::validInput(['id' => (string) $id, 'medio' => 'Club PPH', 'merece_ticket' => 'No']));
    self::assertSame('1', $this->row($id)['id_pph'], 'Sin cambiar el medio, conserva su aliado.');
    $this->service()->save(CommercialCallsDatabase::validInput(['id' => (string) $id, 'medio' => 'Aviso', 'merece_ticket' => 'No']));
    $row = $this->row($id);
    self::assertSame('Aviso', $row['medio']);
    self::assertSame('', $row['id_pph']);
    self::assertSame('', $row['tarjeta_pph']);
    try {
      $this->service()->save(CommercialCallsDatabase::validInput(['id' => (string) $id, 'medio' => 'Club PPH', 'merece_ticket' => 'No']));
      self::fail('Pasar a Club PPH pide la tarjeta del aliado.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('tarjeta', $exception->getMessage());
    }
  }

  public function testEditOnlyChangesPersonalData(): void
  {
    $id = $this->create(['tema_ayuda' => 'Arriendo', 'presupuesto' => '1.000.000', 'descripcion' => 'Original']);
    $before = $this->row($id);
    $result = $this->service()->save(CommercialCallsDatabase::validInput(['id' => (string) $id, 'tema_ayuda' => 'Venta', 'presupuesto' => '9', 'descripcion' => 'Cambio', 'merece_ticket' => 'No', 'id_empleado' => '202', 'comisionista' => 'Si', 'cliente' => 'Nombre Corregido', 'email' => 'nuevo@example.test', 'usuario_wsp' => 'nuevo']));
    $after = $this->row($id);
    foreach (['tema_ayuda', 'presupuesto', 'descripcion', 'id_empleado', 'comisionista', 'medio'] as $field) {
      self::assertSame($before[$field], $after[$field], $field);
    }
    self::assertSame('No', $after['merece_ticket'], 'Sin tarea, si merece o no tarea se corrige.');
    self::assertSame('Nombre Corregido', $after['cliente']);
    self::assertSame('nuevo@example.test', $after['email']);
    self::assertSame('nuevo', $after['usuario_wsp']);
    self::assertSame('list', $result['next'], 'Corregir datos personales no abre la tarea.');
  }

  public function testOldCallCanFixContactWithoutMissingEmailCountryOrPartner(): void
  {
    $this->db->insert('wp_jet_cct_cct_llamadas', ['_ID' => 60, 'id_empleado' => '101', 'cct_author_id' => '101', 'cliente' => 'Vieja', 'celular' => '3001110000', 'medio' => 'Club PPH', 'email' => '', 'indicativo' => '']);
    $this->service()->save(['id' => '60', 'cliente' => 'Vieja Corregida', 'celular' => '3001110000', 'email' => '', 'indicativo' => '']);
    self::assertSame('Vieja Corregida', $this->row(60)['cliente']);
  }

  public function testFieldsDependOnTopicAndAmountsAreDigits(): void
  {
    $rent = $this->row($this->create(['tema_ayuda' => 'Arriendo', 'presupuesto' => '1.500.000', 'precio' => '9.000', 'id_inmueble' => '45']));
    self::assertSame('1500000', $rent['presupuesto']);
    self::assertSame('', $rent['precio']);
    self::assertSame('45', $rent['id_inmueble']);
    $listing = $this->row($this->create(['tema_ayuda' => 'Captacion', 'oferta' => 'Venta', 'celular' => '3003334444', 'presupuesto' => '1.000', 'precio' => '250.000.000', 'id_inmueble' => '45']));
    self::assertSame('', $listing['precio']);
    self::assertSame('', $listing['presupuesto']);
    self::assertSame('', $listing['id_inmueble']);
    self::assertSame('1.500.000', CommercialCallsService::money('1500000.00'));
    self::assertSame('1.500', CommercialCallsService::money('1.500'));
  }

  public function testMotivesStopBeforeDeliveryAndSkipUpdate(): void
  {
    $values = ['Avaluo', 'Actualizacion', 'Captacion', 'Arriendo', 'Venta', 'Entrega de inmuebles', 'Mantenimiento', 'Retoque'];
    $this->db->update('wp_jet_post_types', ['meta_fields' => serialize(array_map(static fn(string $value): array => ['value' => $value, 'label' => $value, 'is_checked' => false], $values))], ['id' => 816]);
    self::assertSame(['Avaluo', 'Captacion', 'Arriendo', 'Venta'], $this->service()->options()['temas']);
    foreach (['Actualizacion', 'Entrega de inmuebles', 'Retoque'] as $removed) {
      try {
        $this->create(['tema_ayuda' => $removed, 'celular' => '3002220000']);
        self::fail('No debía aceptar ' . $removed);
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString('motivo', $exception->getMessage());
      }
    }
    $this->db->insert('wp_jet_cct_cct_llamadas', ['_ID' => 70, 'id_empleado' => '101', 'cct_author_id' => '101', 'cliente' => 'Antigua', 'celular' => '3002221111', 'medio' => 'Aviso', 'merece_ticket' => 'Si', 'tema_ayuda' => 'Actualizacion']);
    $service = $this->service();
    self::assertStringContainsString('value="Actualizacion" selected', CommercialCallsView::taskForm($service->taskData(70), $service->options()));
  }

  public function testGroupsCommissionAgentsAndLaterClients(): void
  {
    $agent = $this->create(['comisionista' => 'Si', 'celular' => '3001000001']);
    $later = $this->create(['cliente_inmediato' => 'No', 'mes_inmueble' => 'Febrero', 'celular' => '3001000002']);
    $service = $this->service();
    $counts = $service->listing([])['counts'];
    self::assertSame(1, $counts['comisionistas']);
    self::assertSame(1, $counts['mas_adelante']);
    self::assertSame([$agent], array_column($service->listing(['ll_comisionista' => 'Si'])['rows'], 'id'));
    self::assertSame([$later], array_column($service->listing(['ll_inmediato' => 'No', 'll_mes' => 'Febrero'])['rows'], 'id'));
    $html = CommercialCallsView::results($service->listing([]), $service, CommercialCallsDatabase::policy($this->db));
    self::assertStringContainsString('Para Febrero', $html);
    self::assertStringContainsString('>Comisionista<', $html);
  }

  public function testClientTypeOnlyAppliesToRentAndSale(): void
  {
    $row = $this->row($this->create(['tema_ayuda' => 'Captacion', 'oferta' => 'Venta', 'celular' => '3001000003', 'comisionista' => '', 'cliente_inmediato' => '', 'mes_inmueble' => 'Febrero']));
    self::assertSame(['', '', ''], [$row['comisionista'], $row['cliente_inmediato'], $row['mes_inmueble']]);
    self::assertSame('Venta', $row['modalidad_oferta'], 'Para qué ofrece el inmueble va en su columna.');
    $this->expectExceptionMessage('si el cliente es inmediato');
    $this->create(['tema_ayuda' => 'Venta', 'celular' => '3001000004', 'cliente_inmediato' => '']);
  }

  public function testCallFormShowsClientTypeOnlyForRentAndSale(): void
  {
    $service = $this->service();
    $html = CommercialCallsView::form($service->formData([]), $service->options());
    self::assertStringContainsString('<div data-ccl-topic-field="cliente" data-ccl-linked-hide hidden><h3>Tipo de cliente</h3>', $html);
    self::assertStringContainsString('<div data-ccl-topic-field="detalle"><label class="ccl-field "><span>Uso', $html);
    self::assertStringContainsString('<div data-ccl-topic-field="detalle"><fieldset class="ccl-checks" data-ccl-factors><legend>Factores importantes <em aria-hidden="true">*</em>', $html);
    self::assertStringNotContainsString('name="precio"', $html);
    self::assertStringContainsString('<select data-ccl-other name="uso" required>', $html, 'Uso: de la lista, con «Otro».');
    self::assertStringContainsString('<div data-ccl-other-box="factores" hidden>', $html);
    self::assertStringContainsString('<select data-ccl-needed="oferta" name="tiene_codigo">', $html);
    self::assertStringContainsString('<select data-ccl-needed="oferta" name="tiene_presupuesto">', $html);
    self::assertStringContainsString('<div data-ccl-topic-field="captacion" hidden><label class="ccl-field "><span>¿Para qué ofrece el inmueble?', $html);
    // Tipo de cliente va debajo de la solicitud, para no confundirlo con el motivo.
    self::assertGreaterThan((int) strpos($html, 'Factores importantes'), (int) strpos($html, 'Tipo de cliente'));
  }

  public function testListingTaskBringsAndCorrectsWhatTheOwnerOffers(): void
  {
    $id = $this->create(['tema_ayuda' => 'Captacion', 'oferta' => 'Arriendo o venta', 'celular' => '3001000009', 'descripcion' => 'Ofrece su inmueble para arrendar o vender: casa en Manga.', 'merece_ticket' => 'No']);
    $service = $this->service();
    self::assertStringContainsString('value="Arriendo o venta" selected', CommercialCallsView::taskForm($service->taskData($id), $service->options()));
    $result = $service->createTask($this->taskInput($id, ['tema_ayuda' => 'Captacion', 'oferta' => 'Venta', 'descripcion' => 'Ofrece su inmueble para arrendar o vender: casa en Manga.']));
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$result['id']]) ?? [];
    self::assertSame('Ofrece su inmueble para vender: casa en Manga.', $task['descripcion']);
    $this->expectExceptionMessage('Selecciona para qué ofrece el inmueble.');
    $service->createTask($this->taskInput($this->create(['tema_ayuda' => 'Captacion', 'oferta' => 'Venta', 'celular' => '3001000010', 'merece_ticket' => 'No']), ['tema_ayuda' => 'Captacion']));
  }

  public function testListingCallAsksWhatTheOwnerOffers(): void
  {
    $row = $this->row($this->create(['tema_ayuda' => 'Captacion', 'oferta' => 'Arriendo', 'celular' => '3001000006', 'descripcion' => 'Apartamento en Laureles.']));
    self::assertSame('Ofrece su inmueble para arrendar. Apartamento en Laureles.', $row['descripcion']);
    $same = $this->row($this->create(['tema_ayuda' => 'Captacion', 'oferta' => 'Arriendo o venta', 'celular' => '3001000007', 'descripcion' => 'Ofrece su inmueble para arrendar o vender: casa.']));
    self::assertSame('Ofrece su inmueble para arrendar o vender: casa.', $same['descripcion']);
    $this->expectExceptionMessage('Selecciona para qué ofrece el inmueble.');
    $this->create(['tema_ayuda' => 'Captacion', 'celular' => '3001000008']);
  }

  public function testListingCallKeepsOnlyTypeDestinationAndNeighborhood(): void
  {
    $row = $this->row($this->create(['tema_ayuda' => 'Captacion', 'oferta' => 'Venta', 'celular' => '3001000005', 'destinacion' => 'Vivienda', 'uso' => 'Renta', 'factores_importantes' => ['Vista'], 'precio' => '250.000.000']));
    self::assertSame(['Vivienda', '', '', ''], [$row['destinacion'], $row['uso'], $row['factores_importantes'], $row['precio']]);
  }

  public function testOldCallWithoutMedioCanBeCompleted(): void
  {
    $this->db->insert('wp_jet_cct_cct_llamadas', ['_ID' => 50, 'id_empleado' => '101', 'cct_author_id' => '101', 'cliente' => 'Antigua', 'celular' => '3005556666', 'medio' => '', 'merece_ticket' => '']);
    $this->service()->save(['id' => '50', 'cliente' => 'Antigua', 'celular' => '3005556666', 'medio' => 'Aviso', 'email' => '', 'indicativo' => '']);
    self::assertSame('Aviso', $this->row(50)['medio']);
    self::assertSame('', $this->row(50)['merece_ticket'], 'Sin elegir, una antigua sin definir sigue igual.');
  }

  public function testClubPphRequiresActiveUniqueCardAndStoresPartner(): void
  {
    foreach (['' => 'tarjeta', 'NO-EXISTE' => 'No encontramos', 'TAR-2' => 'inactivo', 'TAR-3' => 'varios'] as $card => $message) {
      try {
        $this->create(['medio' => 'Club PPH', 'tarjeta_pph' => (string) $card]);
        self::fail('Debía rechazar la tarjeta ' . $card);
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString($message, $exception->getMessage());
      }
    }
    $call = $this->row($this->create(['medio' => 'Club PPH', 'tarjeta_pph' => ' tar-1 ']));
    self::assertSame('1', $call['id_pph']);
    self::assertSame('TAR-1', $call['tarjeta_pph']);
    self::assertSame('Aliada Uno', $call['nombre_pph']);
  }

  public function testNewRequestKeepsOwnMedioAndContactHistoryGroupsThem(): void
  {
    $first = $this->create();
    $this->db->update('wp_jet_cct_cct_llamadas', ['cct_created' => '2020-01-01 00:00:00'], ['_ID' => $first]);
    $second = $this->create(['medio' => 'Aviso', 'tema_ayuda' => 'Venta', 'celular' => '+57 300 123 4567']);
    self::assertNotSame($first, $second);
    self::assertSame('Referido', $this->row($first)['medio']);
    self::assertSame('Aviso', $this->row($second)['medio']);
    $history = $this->service()->history(['celular' => '3001234567']);
    self::assertCount(2, $history['items']);
    self::assertEqualsCanonicalizing(['Referido', 'Aviso'], array_column($history['items'], 'medio'));
  }

  public function testRepeatFormBringsContactButNotMedio(): void
  {
    $id = $this->create();
    $data = $this->service()->formData(['desde_llamada' => (string) $id]);
    self::assertSame('repeat', $data['mode']);
    self::assertSame('Laura Prueba', $data['call']['cliente']);
    self::assertArrayNotHasKey('medio', $data['call']);
  }

  public function testRepeatRequestAlwaysDeservesTaskAndAsksForThePropertyCodeFirst(): void
  {
    $service = $this->service();
    $id = $this->create();
    $repeat = CommercialCallsView::form($service->formData(['desde_llamada' => (string) $id]), $service->options());
    self::assertStringNotContainsString('¿Merece tarea?', $repeat);
    self::assertStringContainsString('<input type="hidden" name="merece_ticket" value="Si">', $repeat);
    // Si la persona nunca mereció tarea, la nueva solicitud vuelve a preguntar.
    $neverDeserved = $this->create(['merece_ticket' => 'No', 'celular' => '3005550000', 'medio' => 'Aviso']);
    $asks = CommercialCallsView::form($service->formData(['desde_llamada' => (string) $neverDeserved]), $service->options());
    self::assertStringContainsString('¿Merece tarea?', $asks);
    self::assertStringNotContainsString('name="merece_ticket" value="Si"', $asks);
    $new = CommercialCallsView::form($service->formData([]), $service->options());
    self::assertStringContainsString('¿Merece tarea?', $new);
    self::assertLessThan(strpos($new, 'name="tipo_inmueble"'), strpos($new, 'name="tiene_codigo"'), 'Primero se pregunta por el código.');
    self::assertStringContainsString('data-ccl-property-code', $new);
  }

  public function testPropertyCodeBringsTypeAndDestinationButNeverTheBudget(): void
  {
    $result = $this->service()->property('84016', 'Arriendo');
    self::assertSame(['tipo_inmueble' => 'Apartamento', 'destinacion' => 'Vivienda', 'barrio' => 'Laureles'], $result['campos'], 'El uso que no está en su lista se deja para llenarlo a mano y el presupuesto es del cliente.');
    self::assertStringContainsString('Laureles', $result['resumen']);
    self::assertArrayNotHasKey('presupuesto', $this->service()->property('84016', 'Venta')['campos']);
    self::assertSame('property', CommercialActionRouter::CALL_ACTIONS['commercial_calls_property']);
    $this->expectException(\InvalidArgumentException::class);
    $this->service()->property('99999', 'Arriendo');
  }

  public function testDoubleClickDoesNotDuplicate(): void
  {
    $this->create();
    $this->expectException(\InvalidArgumentException::class);
    $this->create();
  }

  public function testTaskInheritsMedioAndPartnerAndCannotRepeat(): void
  {
    $id = $this->create(['medio' => 'Club PPH', 'tarjeta_pph' => 'TAR-1']);
    $result = $this->service()->createTask($this->taskInput($id, ['medio' => 'Aviso', 'id_pph' => '999']));
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$result['id']]);
    self::assertSame('Club PPH', $task['medio']);
    self::assertSame('1', $task['id_pph']);
    self::assertSame('TAR-1', $task['tarjeta_pph']);
    self::assertSame('Aliada Uno', $task['nombre_pph']);
    self::assertSame('No', $task['bandera'], 'Sin sumar todavía: así lo reconoce el proceso de puntos.');
    self::assertSame('Nuevo', $task['estado_comercial']);
    self::assertSame('101', $task['cct_author_id']);
    self::assertSame((string) $id, $task['id_llamada']);
    self::assertSame((string) $result['id'], $this->row($id)['id_ticket']);
    $this->expectException(\InvalidArgumentException::class);
    $this->service()->createTask($this->taskInput($id));
  }

  public function testACallWithoutTaskCanGetOneAndThenDeservesIt(): void
  {
    $id = $this->create(['merece_ticket' => 'No']);
    $html = CommercialCallsView::results($this->service()->listing([]), $this->service(), CommercialCallsDatabase::policy($this->db));
    self::assertStringNotContainsString('data-ccl-task="' . $id . '"', $html, 'Marcada que no merece tarea, no ofrece crearla.');
    self::assertStringContainsString('No merece tarea', $html);
    self::assertSame([], $this->service()->pendingTasks($id)['items']);
    $history = CommercialCallsView::history($this->service()->history(['id' => (string) $id]), CommercialCallsDatabase::policy($this->db));
    self::assertStringNotContainsString('data-ccl-task="' . $id . '"', $history);
    $this->db->update('wp_jet_cct_cct_llamadas', ['merece_ticket' => ''], ['_ID' => $id]);
    $html = CommercialCallsView::results($this->service()->listing([]), $this->service(), CommercialCallsDatabase::policy($this->db));
    self::assertStringContainsString('data-ccl-task="' . $id . '"', $html, 'Sin definir (registros antiguos) sí se puede crear.');
    $task = $this->service()->createTask($this->taskInput($id));
    self::assertGreaterThan(0, $task['id']);
    self::assertSame('Si', $this->row($id)['merece_ticket'], 'Al crearla queda que la merecía.');
    $clients = (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_clientes');
    self::assertSame(1, $clients, 'Al crearla se registra el cliente de arriendo.');
    self::assertNotSame('', $this->row($id)['id_cliente']);
    $again = $this->create(['merece_ticket' => 'No', 'medio' => 'Aviso', 'misma_tarea' => CommercialCallsService::NEW_REQUEST]);
    $this->service()->createTask($this->taskInput($again));
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_clientes'), 'La misma persona no se duplica como cliente.');
    $this->expectExceptionMessage('ya tiene la tarea');
    $this->service()->createTask($this->taskInput($id));
  }

  public function testEditingACallWithoutTaskChangesWhetherItDeservesOne(): void
  {
    $id = $this->create(['merece_ticket' => 'No']);
    $form = CommercialCallsView::form($this->service()->formData(['id' => (string) $id]), $this->service()->options());
    self::assertStringContainsString('<select name="merece_ticket"', $form);
    $same = $this->service()->save(CommercialCallsDatabase::validInput(['id' => (string) $id, 'merece_ticket' => 'No']));
    self::assertSame('list', $same['next']);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_clientes'));
    $marked = $this->service()->save(CommercialCallsDatabase::validInput(['id' => (string) $id, 'merece_ticket' => 'Si']));
    self::assertSame('task', $marked['next'], 'Al pasar a que sí, se abre su tarea.');
    self::assertSame('Si', $this->row($id)['merece_ticket']);
    self::assertNotSame('', $this->row($id)['id_cliente'], 'Como al registrarla, queda el cliente de arriendo.');
    $back = $this->service()->save(CommercialCallsDatabase::validInput(['id' => (string) $id, 'merece_ticket' => 'No']));
    self::assertSame('list', $back['next']);
    self::assertSame('No', $this->row($id)['merece_ticket'], 'Sin tarea también se devuelve a que no.');
  }

  public function testDeletingACallNeedsPermissionAndNoTask(): void
  {
    $first = $this->create(['merece_ticket' => 'No']);
    $wrong = $this->create(['merece_ticket' => 'No', 'medio' => 'Aviso']);
    self::assertStringNotContainsString('data-ccl-delete', CommercialCallsView::history($this->service()->history(['id' => (string) $wrong]), CommercialCallsDatabase::policy($this->db)));
    try {
      $this->service()->delete(['id' => (string) $wrong]);
      self::fail('Sin el permiso no se borra.');
    } catch (\RuntimeException $exception) {
      self::assertStringContainsString('permiso', $exception->getMessage());
    }
    $this->login('101', '13');
    $history = CommercialCallsView::history($this->service()->history(['id' => (string) $wrong]), CommercialCallsDatabase::policy($this->db));
    self::assertStringContainsString('data-ccl-delete="' . $wrong . '"', $history);
    self::assertStringContainsString('data-ccl-edit="' . $wrong . '"', $history, 'Desde el historial también se edita.');
    $result = $this->service()->delete(['id' => (string) $wrong]);
    self::assertSame([], $this->row($wrong));
    self::assertSame($first, $result['history'], 'Sigue el historial con la otra solicitud.');
    $this->service()->save(CommercialCallsDatabase::validInput(['id' => (string) $first, 'merece_ticket' => 'Si']));
    $this->service()->createTask($this->taskInput($first));
    self::assertStringNotContainsString('data-ccl-delete', CommercialCallsView::history($this->service()->history(['id' => (string) $first]), CommercialCallsDatabase::policy($this->db)));
    $this->expectExceptionMessage('ya tiene la tarea');
    $this->service()->delete(['id' => (string) $first]);
  }

  public function testCallWhoseTaskWasDeletedCanBeDeleted(): void
  {
    $this->login('101', '13');
    $id = $this->create();
    $task = (int) $this->service()->createTask($this->taskInput($id))['id'];
    $this->db->pdo()->exec('DELETE FROM wp_jet_cct_tickets WHERE _ID = ' . $task);
    $policy = CommercialCallsDatabase::policy($this->db);
    $history = CommercialCallsView::history($this->service()->history(['id' => (string) $id]), $policy);
    self::assertStringContainsString('Eliminada', $history, 'La tarea que ya no existe se marca como eliminada.');
    self::assertStringNotContainsString('data-commercial-open-case="' . $task . '"', $history, 'No se ofrece abrir una tarea que no existe.');
    self::assertStringContainsString('data-ccl-delete="' . $id . '"', $history, 'Con la tarea eliminada, la llamada se puede borrar.');
    $this->service()->delete(['id' => (string) $id]);
    self::assertSame([], $this->row($id));
  }

  public function testSaveOffersTaskOnlyWhenItDeservesOne(): void
  {
    self::assertSame('task', $this->service()->save(CommercialCallsDatabase::validInput())['next']);
    self::assertSame('list', $this->service()->save(CommercialCallsDatabase::validInput(['merece_ticket' => 'No', 'celular' => '3007777777']))['next']);
  }

  public function testCreatesClientForArriendoVentaOnly(): void
  {
    $id = $this->create();
    $client = $this->db->getRow('SELECT * FROM wp_jet_cct_clientes');
    self::assertSame('Cliente para arriendo', $client['tipo_cliente']);
    self::assertSame((string) $client['_ID'], $this->row($id)['id_cliente']);
    $this->create(['tema_ayuda' => 'Captacion', 'oferta' => 'Venta', 'celular' => '3008888888']);
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_clientes'));
  }

  public function testScopeOwnSeesOnlyAssignedOrRegistered(): void
  {
    $mine = $this->create();
    $this->login('202', '9');
    $other = $this->create(['id_empleado' => '202', 'celular' => '3002223333']);
    $registeredForFirst = $this->create(['id_empleado' => '101', 'celular' => '3004445555']);
    $rows = $this->service()->listing([]);
    self::assertEqualsCanonicalizing([$other, $registeredForFirst], array_column($rows['rows'], 'id'));
    try {
      $this->service()->formData(['id' => (string) $mine]);
      self::fail('No debía abrir una llamada ajena.');
    } catch (\RuntimeException $exception) {
      self::assertStringContainsString('otro funcionario', $exception->getMessage());
    }
  }

  public function testUnknownPersonSeesNothing(): void
  {
    $this->create();
    $this->login('', '9');
    $_SESSION['scm_user_id'] = 0;
    self::assertSame([], $this->service()->listing([])['rows']);
  }

  public function testTeamScopeSeesEverythingButNeedsActions(): void
  {
    $id = $this->create();
    $this->login('404', '6');
    self::assertCount(1, $this->service()->listing([])['rows']);
    self::assertFalse($this->service()->listing([])['rows'][0]['editable']);
    $this->expectException(\RuntimeException::class);
    $this->service()->save(CommercialCallsDatabase::validInput(['id' => (string) $id]));
  }

  public function testHistoryHidesDetailsOfOtherAdvisors(): void
  {
    $this->create(['descripcion' => 'Detalle reservado', 'cliente' => 'Nombre reservado']);
    $this->login('202', '9');
    $history = $this->service()->history(['celular' => '3001234567']);
    self::assertSame(1, count($history['items']));
    self::assertSame('Referido', $history['items'][0]['medio']);
    self::assertSame('', $history['items'][0]['descripcion']);
    self::assertSame([], $history['contact']);
    $html = CommercialCallsView::history($history, CommercialCallsDatabase::policy($this->db));
    self::assertStringNotContainsString('reservado', $html);
    self::assertStringNotContainsString('data-ccl-task=', $html, 'La solicitud de otro consultor/a no se le crea tarea desde el historial.');
  }

  public function testHistoryCreatesTaskForEachRequestWithoutOne(): void
  {
    $first = $this->create();
    $second = $this->create(['medio' => 'Aviso']);
    $service = $this->service();
    $service->createTask($this->taskInput($second));
    $html = CommercialCallsView::history($service->history(['id' => (string) $first]), CommercialCallsDatabase::policy($this->db));
    self::assertStringContainsString('data-ccl-task="' . $first . '">Crear tarea</button>', $html);
    self::assertStringNotContainsString('data-ccl-task="' . $second . '"', $html);
  }

  public function testCreateTaskAsksWhichRequestOnlyWhenSeveralLackOne(): void
  {
    $this->create(['merece_ticket' => 'No', 'medio' => 'Instagram']);
    $first = $this->create(['tema_ayuda' => 'Venta']);
    $second = $this->create(['medio' => 'Aviso']);
    $service = $this->service();
    $listing = CommercialCallsView::results($service->listing([]), $service, CommercialCallsDatabase::policy($this->db));
    self::assertStringContainsString('data-ccl-task="' . $second . '" data-ccl-pick>Crear tarea', $listing);
    self::assertSame([$second, $first], array_column($service->pendingTasks($second)['items'], 'id'));
    $html = CommercialCallsView::taskChooser($service->pendingTasks($second)['items'], 'Laura');
    self::assertStringContainsString('¿De qué solicitud es la tarea?', $html);
    self::assertStringContainsString('data-ccl-task="' . $first . '">Crear tarea de esta solicitud', $html);
    $service->createTask($this->taskInput($first));
    self::assertSame([$second], array_column($service->pendingTasks($second)['items'], 'id'), 'Con una sola sin tarea se abre directo.');
  }

  public function testHistoryIncludesTasksWithoutCall(): void
  {
    $this->db->insert('wp_jet_cct_tickets', ['_ID' => 77, 'celular_solicitante' => '573001234567', 'tema_ayuda' => 'Venta', 'medio' => 'Portal cliente', 'estado_comercial' => 'Nuevo', 'fecha' => time()]);
    $this->db->insert('wp_jet_cct_tickets', ['_ID' => 78, 'celular_solicitante' => '3001234567', 'tema_ayuda' => 'Plomería', 'medio' => 'Otro', 'fecha' => time()]);
    $history = $this->service()->history(['celular' => '3001234567']);
    self::assertSame([77], array_column($history['items'], 'id'));
    self::assertSame('Tarea sin llamada', $history['items'][0]['tipo']);
  }

  public function testFilters(): void
  {
    $this->create();
    $partner = $this->create(['medio' => 'Club PPH', 'tarjeta_pph' => 'TAR-1', 'celular' => '3006667777', 'cliente' => 'Otra Persona']);
    $service = $this->service();
    self::assertSame([$partner], array_column($service->listing(['ll_tarjeta' => 'TAR-1'])['rows'], 'id'));
    self::assertSame([$partner], array_column($service->listing(['ll_medio' => 'Club PPH'])['rows'], 'id'));
    self::assertSame([$partner], array_column($service->listing(['ll_q' => 'Otra'])['rows'], 'id'));
    self::assertSame(2, $service->listing([])['counts']['pendientes']);
    self::assertSame(1, $service->listing([])['counts']['pph']);
    self::assertSame([], $service->listing(['ll_hasta' => '2020-01-01'])['rows']);
  }

  public function testEditFormLocksMedioAndNewFormRequiresIt(): void
  {
    $service = $this->service();
    $id = $this->create();
    $service->createTask($this->taskInput($id));
    $html = CommercialCallsView::form($service->formData(['id' => (string) $id]), $service->options());
    self::assertStringContainsString('Medio: Referido', $html);
    self::assertStringNotContainsString('name="medio"', $html);
    self::assertStringNotContainsString('name="tema_ayuda"', $html);
    self::assertStringNotContainsString('name="id_empleado"', $html);
    self::assertStringContainsString('data-ccl-repeat', $html);
    $new = CommercialCallsView::form($service->formData([]), $service->options());
    self::assertStringContainsString('name="medio"', $new);
    self::assertStringContainsString('data-ccl-pph hidden', $new);
    self::assertStringNotContainsString('name="observacion"', $new);
    self::assertSame('', (string) ($this->row($this->create(['observacion' => 'Interesado', 'celular' => '3009990000']))['observacion'] ?? ''));
  }

  public function testPageEscapesValuesAndShowsFilters(): void
  {
    $this->db->insert('wp_jet_cct_cct_llamadas', ['id_empleado' => '101', 'cct_author_id' => '101', 'cliente' => '<script>x</script>', 'celular' => '3001112222', 'medio' => 'Aviso', 'fecha' => time()]);
    $html = CommercialCallsView::page([], $this->service(), CommercialCallsDatabase::policy($this->db));
    self::assertStringNotContainsString('<script>x', $html);
    self::assertStringContainsString('&lt;script&gt;', $html);
    self::assertStringContainsString('data-ccl-filters', $html);
    self::assertStringContainsString('data-ccl-new', $html);
  }

  /** @return array{0:CommercialCallsNotifier,1:object} */
  private function recorder(array $settings = []): array
  {
    $log = new \stdClass();
    $log->mail = [];
    $log->whatsapp = [];
    if ($settings !== []) {
      (new Settings($this->db))->set(CommercialCallsNotifier::SETTING, $settings, 1);
    }
    $notifier = new CommercialCallsNotifier($this->db, new Settings($this->db),
      static function ($to, string $subject, string $html) use ($log): void { $log->mail[] = [$to, $subject, $html]; },
      static function (string $phone, string $template, array $components) use ($log): void { $log->whatsapp[] = [$phone, $template, $components]; });
    return [$notifier, $log];
  }

  private function taskFromCall(?CommercialCallsNotifier $notifier = null): int
  {
    return $this->service($notifier)->createTask($this->taskInput($this->create()))['id'];
  }

  private function setInternal(string $event, array $ids): void
  {
    $internal = new CommercialInternalNotifications($this->db, new Settings($this->db));
    $internal->save([$event => $ids]);
  }

  public function testWhatsappIsOnByDefaultAndClientGetsSignedLink(): void
  {
    [$notifier, $log] = $this->recorder();
    $this->taskFromCall($notifier);
    self::assertSame(['scm_tarea_comercial_asignada_v1', 'scm_tarea_comercial_registrada_v1'], array_column($log->whatsapp, 1), 'El WhatsApp siempre está activo.');
    // Una configuración anterior que apagaba canales o cambiaba plantillas ya no se tiene en cuenta: todo es fijo.
    [$notifier, $log] = $this->recorder(['whatsapp_asignado' => false, 'whatsapp_solicitante' => false, 'asignado' => false, 'plantilla_asignada' => 'otra_v9', 'idioma' => 'en_US']);
    $this->service($notifier)->createTask($this->taskInput($this->create(['celular' => '3007770000'])));
    self::assertSame(['scm_tarea_comercial_asignada_v1', 'scm_tarea_comercial_registrada_v1'], array_column($log->whatsapp, 1));
    self::assertContains('101@example.test', array_column($log->mail, 0));
    $assigned = array_values(array_filter($log->mail, static fn(array $mail): bool => $mail[0] === '101@example.test'))[0];
    self::assertStringContainsString('tarea.php?t=', $assigned[2], 'El aviso de tarea nueva lleva el botón a la vista pública.');
    $client =array_values(array_filter($log->mail, static fn(array $mail): bool => $mail[0] === 'laura@example.test'))[0];
    self::assertStringContainsString('tarea.php?t=', $client[2]);

    [$notifier, $log] = $this->recorder();
    $id = $this->service($notifier)->createTask($this->taskInput($this->create(['celular' => '3005551212']), ['celular_solicitante' => '3005551212']))['id'];
    self::assertSame(['+573000000101', '+573005551212'], [$this->phoneOf($log->whatsapp[0]), $this->phoneOf($log->whatsapp[1])]);
    self::assertSame('scm_tarea_comercial_asignada_v1', $log->whatsapp[0][1]);
    self::assertSame('scm_tarea_comercial_registrada_v1', $log->whatsapp[1][1]);
    self::assertSame($id, PublicTaskAccess::verify(end($log->whatsapp[1][2])['parameters'][0]['text']));
  }

  private function phoneOf(array $whatsapp): string
  {
    return $whatsapp[0];
  }

  public function testClientWhatsappHeaderUsesTheAssigneeCard(): void
  {
    $this->db->update('wp_jet_cct_funcionarios', ['ficha' => 'https://panel.test/public/file.php?n=ficha.jpg&s=abc'], ['id_empleado' => '101']);
    [$notifier, $log] = $this->recorder();
    $this->taskFromCall($notifier);
    $client = array_values(array_filter($log->whatsapp, static fn(array $item): bool => $item[1] === 'scm_tarea_comercial_registrada_v1'))[0];
    self::assertSame(['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['link' => 'https://panel.test/public/file.php?n=ficha.jpg&s=abc']]]], $client[2][0]);
    $staff = array_values(array_filter($log->whatsapp, static fn(array $item): bool => $item[1] === 'scm_tarea_comercial_asignada_v1'))[0];
    self::assertSame('body', $staff[2][0]['type'], 'La plantilla del funcionario no lleva imagen.');
    self::assertSame(['Consultora Uno', '1', 'Laura Prueba', 'Arriendo', 'Referido', 'Consultora Uno · Correo: 101@example.test · Celular: 3000000101'], array_column($staff[2][0]['parameters'], 'text'), 'Nombre, correo y celular del responsable.');
  }

  public function testClientWhatsappHeaderFallsBackWhenNoCard(): void
  {
    [$notifier, $log] = $this->recorder();
    $this->taskFromCall($notifier);
    $client = array_values(array_filter($log->whatsapp, static fn(array $item): bool => $item[1] === 'scm_tarea_comercial_registrada_v1'))[0];
    self::assertSame('header', $client[2][0]['type']);
    self::assertSame(['Laura Prueba', '1', 'Arriendo', 'Consultora Uno · Correo: 101@example.test · Celular: 3000000101'], array_column($client[2][1]['parameters'], 'text'), 'Nombre, correo y celular de quien atiende.');
    self::assertNotSame('', $client[2][0]['parameters'][0]['image']['link'], 'Sin ficha va una imagen de respaldo.');
  }

  public function testStaffCardsSaveRemoveAndPermissions(): void
  {
    self::assertSame('Fichas de funcionarios', CommercialAccessPolicy::SUBVIEWS['promocion']['fichas_funcionarios']);
    self::assertContains('fichas_gestionar', CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertSame('staffCardSave', CommercialActionRouter::PROMOTION_ACTIONS['commercial_staff_card_save']);
    $files = new class extends \SCM\Commercial\Promotion\Pop\PopFiles {
      public function count(string $field): int { return 1; }
      public function store(string $field, int $max): array { return ['https://panel.test/public/file.php?n=nueva.jpg&s=1']; }
    };
    $service = new \SCM\Commercial\Promotion\StaffCardService($this->db, $files);
    self::assertTrue($service->available());
    $service->save('101');
    self::assertSame('https://panel.test/public/file.php?n=nueva.jpg&s=1', $service->cardOf('101'));
    $service->remove('101');
    self::assertSame('', $service->cardOf('101'));
    $this->db->update('wp_jet_cct_funcionarios', ['activo' => 'No'], ['id_empleado' => '202']);
    $this->expectException(\InvalidArgumentException::class);
    $service->save('202');
  }

  public function testStaffCardsViewHidesManagementWithoutPermission(): void
  {
    $this->db->update('wp_jet_cct_funcionarios', ['ficha' => 'https://panel.test/f.jpg'], ['id_empleado' => '101']);
    $html = \SCM\Views\Promotion\StaffCardsView::render(\SCM\Views\Promotion\StaffCardsView::context(CommercialCallsDatabase::policy($this->db), $this->db), 'https://panel.test/public');
    self::assertStringContainsString('Ficha de Consultora Uno', $html);
    self::assertStringNotContainsString('data-staff-card-form', $html, 'El cargo 9 no tiene fichas_gestionar.');
    $this->login('303', '13');
    $html = \SCM\Views\Promotion\StaffCardsView::render(\SCM\Views\Promotion\StaffCardsView::context(CommercialCallsDatabase::policy($this->db), $this->db), 'https://panel.test/public');
    self::assertStringContainsString('data-staff-card-form', $html);
    self::assertStringContainsString('data-staff-card-remove="101"', $html);
  }

  public function testClientBlockedChannelsAreRespected(): void
  {
    $this->db->insert('wp_jet_cct_clientes', ['nombre' => 'Laura', 'celular' => '3001234567', 'bloqueo_whatsapp' => '1', 'bloqueo_email' => '1']);
    [$notifier, $log] = $this->recorder();
    $this->taskFromCall($notifier);
    self::assertSame(['+573000000101'], array_column($log->whatsapp, 0), 'Al cliente que bloqueó WhatsApp no le llega; al funcionario sí.');
    self::assertSame([], array_values(array_filter($log->mail, static fn(array $mail): bool => $mail[0] === 'laura@example.test')));
  }

  public function testPublicLinkRejectsTamperingAndExpiry(): void
  {
    $reference = PublicTaskAccess::reference(7);
    self::assertSame(7, PublicTaskAccess::verify($reference));
    self::assertSame(0, PublicTaskAccess::verify('8' . substr($reference, 1)));
    self::assertSame(0, PublicTaskAccess::verify(PublicTaskAccess::reference(7, time() - 10)));
    self::assertSame(0, PublicTaskAccess::verify('7'));
  }

  public function testStaffLinkIsSignedPerEmployeeAndExpires(): void
  {
    $reference = StaffTaskLink::reference(7, '101');
    self::assertSame(['id' => 7, 'employee' => '101'], StaffTaskLink::verify($reference));
    self::assertNull(StaffTaskLink::verify(str_replace('.101.', '.202.', $reference)), 'Otro funcionario no sirve con la misma firma.');
    self::assertNull(StaffTaskLink::verify('8' . substr($reference, 1)));
    self::assertNull(StaffTaskLink::verify(StaffTaskLink::reference(7, '101', time() - 10)));
    self::assertNull(StaffTaskLink::verify(PublicTaskAccess::reference(7)), 'El enlace del cliente no inicia sesión.');
    self::assertSame('7', StaffTaskLink::reference(7, ''), 'Sin funcionario queda el número de la tarea.');
    self::assertSame('https://panel.test/public/index.php?tab=abiertos&ticket_id=7&abrir_tarea=7', StaffTaskLink::url(7));
    self::assertSame('https://panel.test/public/index.php?tab=abiertos&ticket_id=7&abrir_tarea=7', StaffTaskLink::nextUrl('tab=abiertos&ticket_id=7&abrir_tarea=7&x=1'));
    foreach (['https://otro.test/', '//otro.test', 'tab=../../x&ticket_id=' . $reference, 'abrir_tarea=1 OR 1'] as $bad) {
      self::assertSame('https://panel.test/public/index.php', StaffTaskLink::nextUrl($bad), 'El login solo vuelve a una pestaña o tarea del panel: ' . $bad);
    }
  }

  public function testStaffLinkLogsInTheEmployeeAndOpensTheTask(): void
  {
    $auth = new \SCM\Core\Auth($this->db);
    $open = 'https://panel.test/public/index.php?tab=abiertos&ticket_id=7&abrir_tarea=7';
    self::assertNull(StaffTaskLink::redirectFor($auth, ['tab' => 'abiertos', 'ticket_id' => '7']), 'Un número de tarea es solo un filtro.');
    self::assertSame($open, StaffTaskLink::redirectFor($auth, ['ticket_id' => StaffTaskLink::reference(7, '202')]), 'Con sesión abre la tarea sin cambiar de usuario.');
    self::assertSame('101', $_SESSION['scm_employee_id']);
    $_SESSION = [];
    self::assertStringEndsWith('&enlace=vencido', (string) @StaffTaskLink::redirectFor($auth, ['ticket_id' => StaffTaskLink::reference(7, '202', time() - 10)]), 'Vencido pasa por el login y lo dice.');
    // El último carácter siempre cambia: con un '0' fijo, una de cada 16 firmas quedaba igual y la prueba fallaba al azar.
    $signed = StaffTaskLink::reference(7, '202');
    $forged = substr($signed, 0, -1) . (str_ends_with($signed, '0') ? '1' : '0');
    self::assertStringEndsWith('&enlace=firma', (string) @StaffTaskLink::redirectFor($auth, ['ticket_id' => $forged]), 'Una firma que no coincide se explica.');
    self::assertStringContainsString('APP_SECRET', StaffTaskLink::failureMessage('firma'));
    self::assertSame('', StaffTaskLink::failureMessage('<script>'));
    self::assertSame([], $_SESSION);
    $this->db->update('wp_jet_cct_funcionarios', ['activo' => 'No'], ['id_empleado' => '404']);
    self::assertStringEndsWith('&enlace=funcionario', (string) @StaffTaskLink::redirectFor($auth, ['ticket_id' => StaffTaskLink::reference(7, '404')]), 'Un funcionario inactivo no entra.');
    self::assertSame($open, @StaffTaskLink::redirectFor($auth, ['ticket_id' => StaffTaskLink::reference(7, '202')]));
    self::assertSame('202', $_SESSION['scm_employee_id'], 'Inicia la sesión de quien recibió el enlace.');
  }

  public function testReassignedTaskNotifiesNewOwnerWithOwnLink(): void
  {
    [$notifier, $log] = $this->recorder();
    $id = $this->taskFromCall($notifier);
    [$notifier, $log] = $this->recorder();
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$id]);
    $notifier->taskReassigned($id, array_merge($task, ['id_empleado' => '202', 'nombre_empleado' => 'Consultor Dos', 'correo_empleado' => '202@example.test', 'celular_empleado' => '3000000202']), 'Consultora Uno', 'Vacaciones', 'Coordinación');
    self::assertSame('202@example.test', $log->mail[0][0]);
    self::assertStringContainsString('Vacaciones', $log->mail[0][2]);
    self::assertStringNotContainsString('sucasainmobiliaria.com.co/ticket/', $log->mail[0][2], 'Nada de la página de tickets anterior.');
    preg_match('#ticket_id=([0-9.]+202\.[a-f0-9]{64})#', $log->mail[0][2], $own);
    self::assertSame(['id' => $id, 'employee' => '202'], StaffTaskLink::verify($own[1] ?? ''));
    self::assertSame(['+573000000202', 'pqr_trasladada_funcionario_v1'], [$log->whatsapp[0][0], $log->whatsapp[0][1]]);
    self::assertSame(['Consultor Dos', 'Tarea #' . $id, 'Arriendo', 'Consultora Uno'], array_column($log->whatsapp[0][2][0]['parameters'], 'text'));
    $suffix = end($log->whatsapp[0][2])['parameters'][0]['text'];
    self::assertStringStartsWith('public/index.php?tab=abiertos&ticket_id=', $suffix, 'El botón compartido lleva la ruta del panel, sin el dominio fijo de la plantilla.');
    self::assertSame('202', StaffTaskLink::verify(substr($suffix, strlen('public/index.php?tab=abiertos&ticket_id=')))['employee'] ?? '');

    // Al cliente: contacto del nuevo consultor/a, su ficha de encabezado y la vista pública, sin el motivo interno.
    $client = array_values(array_filter($log->mail, static fn(array $mail): bool => $mail[0] === 'laura@example.test'))[0];
    self::assertStringContainsString('Consultor Dos · Correo: 202@example.test · Celular: 3000000202', $client[2]);
    self::assertStringContainsString('tarea.php?t=' . $id . '.', $client[2]);
    self::assertStringNotContainsString('Vacaciones', $client[2], 'El motivo del traslado es interno.');
    self::assertStringNotContainsString('ticket_id=', $client[2], 'Nunca el enlace del panel.');
    self::assertSame(['+573000000202', '+573001234567'], array_column($log->whatsapp, 0));
    $whatsapp = $log->whatsapp[1];
    self::assertSame('scm_tarea_comercial_trasladada_cliente_v1', $whatsapp[1]);
    self::assertSame('header', $whatsapp[2][0]['type'], 'Lleva la ficha del nuevo consultor/a.');
    self::assertSame(['Laura Prueba', (string) $id, 'Arriendo', 'Consultor Dos · Correo: 202@example.test · Celular: 3000000202'], array_column($whatsapp[2][1]['parameters'], 'text'));
    self::assertSame($id, PublicTaskAccess::verify(end($whatsapp[2])['parameters'][0]['text']));

    $this->db->update('wp_jet_cct_funcionarios', ['ficha' => 'https://panel.test/public/file.php?n=ficha-202.jpg&s=abc'], ['id_empleado' => '202']);
    $this->db->insert('wp_jet_cct_clientes', ['nombre' => 'Laura', 'celular' => '3001234567', 'bloqueo_email' => '1']);
    [$notifier, $log] = $this->recorder();
    $notifier->taskReassigned($id, array_merge($task, ['id_empleado' => '202', 'nombre_empleado' => 'Consultor Dos', 'correo_empleado' => '202@example.test', 'celular_empleado' => '3000000202']), 'Consultora Uno', 'Vacaciones', 'Coordinación');
    self::assertSame(['202@example.test'], array_column($log->mail, 0), 'Quien bloqueó el correo no lo recibe.');
    self::assertSame('https://panel.test/public/file.php?n=ficha-202.jpg&s=abc', $log->whatsapp[1][2][0]['parameters'][0]['image']['link'], 'La ficha es la del nuevo consultor/a.');
  }

  public function testNoLinkPointsToTheOldTicketPage(): void
  {
    // La página de tickets de WordPress (sucasainmobiliaria.com.co/ticket/) ya no existe.
    $root = dirname(__DIR__, 2);
    $legacy = [];
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
      $content = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
      // Tampoco los formularios de WordPress (mi-cuenta/…: actualizar, despublicar, órdenes, precaptación…): van por el panel.
      if (str_contains($content, 'sucasainmobiliaria.com.co/ticket/') || preg_match('#(com\.co|[\'"])/mi-cuenta/#', $content) === 1) {
        $legacy[] = $file->getFilename();
      }
    }
    foreach (array_merge(glob($root . '/public/*.php') ?: [], glob($root . '/public/assets/js/*.js') ?: [], glob($root . '/resources/*.json') ?: [], [$root . '/config/app.php', $root . '/.env.example']) as $file) {
      if (is_file($file) && (str_contains((string) file_get_contents($file), 'sucasainmobiliaria.com.co/ticket/') || str_contains((string) file_get_contents($file), 'sucasainmobiliaria.com.co/mi-cuenta/'))) {
        $legacy[] = basename($file);
      }
    }
    self::assertSame([], $legacy);
    self::assertSame('https://panel.test/public/index.php?tab=abiertos&abrir_tarea=', StaffTaskLink::openBase());
  }

  public function testSharedTemplateButtonKeepsOnlyThePathAfterTheDomain(): void
  {
    self::assertSame('dashboard-comercial/public/tarea.php?t=1.2.abc', \SCM\Support\SharedButtonUrl::suffix('https://sucasainmobiliaria.com.co/dashboard-comercial/public/tarea.php?t=1.2.abc'));
    self::assertSame('control-servicios-inmobiliarios/public/?scm_case=9', \SCM\Support\SharedButtonUrl::suffix('https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public/?scm_case=9'));
    self::assertSame('public/index.php?tab=abiertos', \SCM\Support\SharedButtonUrl::suffix('https://panel.test/public/index.php?tab=abiertos'));
  }

  public function testAppointmentWhatsappUsesSharedTemplatesWithTaskLinks(): void
  {
    $this->uploadConstants();
    $id = $this->taskFromCall();
    // SchemaInspector consulta information_schema (MySQL): aquí se simula sobre SQLite.
    $pdo = $this->db->pdo();
    $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
    $pdo->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
    $pdo->exec('CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT)');
    $pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'main');
    foreach (['wp_jet_cct_tickets', 'wp_jet_cct_funcionarios'] as $table) {
      $pdo->prepare('INSERT INTO information_schema.TABLES VALUES (?, ?)')->execute(['main', $table]);
      foreach ($pdo->query("PRAGMA table_info('{$table}')")->fetchAll(\PDO::FETCH_ASSOC) as $column) {
        $pdo->prepare('INSERT INTO information_schema.COLUMNS VALUES (?, ?, ?)')->execute(['main', $table, $column['name']]);
      }
    }
    $sent = [];
    $notifier = new \SCM\Commercial\CommercialCalendarNotifier($this->db, null, static function (string $phone, string $name, string $message, array $meta) use (&$sent): bool {
      $sent[] = $meta;
      return true;
    });
    $result = $notifier->notify([['es_cita' => 'si', 'id_ticket' => (string) $id, 'id_empleado' => '101', 'categoria' => 'Visita', 'fecha_inicio' => '2026-11-25 10:00:00', 'fecha_fin' => '2026-11-25 11:00:00', 'ubicacion' => 'Cra 1 # 2-3']]);
    self::assertSame(2, $result['queued']);
    self::assertSame([\SCM\Commercial\CommercialCalendarNotifier::TEMPLATE_EMPLOYEE, \SCM\Commercial\CommercialCalendarNotifier::TEMPLATE_REQUESTER], array_column($sent, 'template_name'));
    self::assertSame(['scm_cita_funcionario_v1', 'scm_cita_solicitante_v1'], array_column($sent, 'template_name'));
    self::assertSame('Tarea #' . $id, $sent[0]['template_components'][0]['parameters'][2]['text'], 'La referencia va en una sola variable.');
    $staff = $sent[0]['template_components'][1]['parameters'][0]['text'];
    $client = $sent[1]['template_components'][1]['parameters'][0]['text'];
    self::assertSame('101', StaffTaskLink::verify(substr($staff, strlen('public/index.php?tab=abiertos&ticket_id=')))['employee'] ?? '', 'El funcionario entra con su enlace individual.');
    self::assertStringStartsWith('public/tarea.php?t=', $client);
    self::assertSame($id, PublicTaskAccess::verify(substr($client, strlen('public/tarea.php?t='))), 'El cliente va a la vista pública de su tarea.');

    // Con 30 minutos de transporte el evento empieza a las 10:00 (salida): el cliente recibe la hora de la cita.
    $sent = [];
    $notifier->notify([['es_cita' => 'si', 'id_ticket' => (string) $id, 'id_empleado' => '101', 'categoria' => 'Visita', 'fecha_inicio' => '2026-11-25 10:00:00', 'fecha_fin' => '2026-11-25 11:00:00', 'transporte_minutos' => 30]]);
    self::assertSame('10:30 a. m. a 11:00 a. m. (salida 10:00 a. m.)', $sent[0]['template_components'][0]['parameters'][4]['text']);
    self::assertSame('10:30 a. m. a 11:00 a. m.', $sent[1]['template_components'][0]['parameters'][4]['text']);

    // El cliente recibe solo el barrio elegido; la dirección del inmueble es para el funcionario.
    $sent = [];
    $notifier->notify([['es_cita' => 'si', 'id_ticket' => (string) $id, 'id_empleado' => '101', 'categoria' => 'Visita', 'fecha_inicio' => '2026-11-26 10:00:00', 'fecha_fin' => '2026-11-26 11:00:00', 'ubicacion' => 'Cra 1 # 2-3, torre 2 apto 301', 'lugar_cliente' => 'Manga']]);
    self::assertSame('Cra 1 # 2-3, torre 2 apto 301', $sent[0]['template_components'][0]['parameters'][5]['text']);
    self::assertSame('Manga', $sent[1]['template_components'][0]['parameters'][5]['text'], 'Al cliente no le llega la dirección.');
  }

  public function testClientReplyReachesAssigneeCopiesAndTaskHistory(): void
  {
    [$notifier, $log] = $this->recorder();
    $id = $this->taskFromCall($notifier);
    $this->setInternal('llamada_respuesta_cliente', ['303', '101']);
    $log->mail = [];
    $log->whatsapp = [];
    [$notifier, $log] = $this->recorder();
    $conversation = new PublicTaskConversation($this->db, $notifier);
    $conversation->clientReply($id, "Quisiera <b>visitar</b>\r\nel sábado");
    self::assertSame('101@example.test', $log->mail[0][0], 'El responsable recibe su propio correo.');
    self::assertSame(['303@example.test'], $log->mail[1][0], 'La copia va aparte, sin repetir al responsable.');
    self::assertStringContainsString('visitar', $log->mail[0][2]);
    preg_match('#ticket_id=([0-9.]+101\.[a-f0-9]{64})#', $log->mail[0][2], $own);
    self::assertSame(['id' => $id, 'employee' => '101'], StaffTaskLink::verify($own[1] ?? ''), 'El responsable recibe el enlace que inicia su sesión.');
    self::assertStringContainsString('abrir_tarea=' . $id, html_entity_decode($log->mail[1][2]), 'La copia solo abre la tarea, sin sesión.');
    self::assertDoesNotMatchRegularExpression('#ticket_id=[0-9]+\.[0-9]{10}\.#', $log->mail[1][2]);
    $buttons = array_map(static fn(array $message): string => end($message[2])['parameters'][0]['text'], $log->whatsapp);
    self::assertSame([$id, $id], array_map(static fn(string $ref): int => StaffTaskLink::verify($ref)['id'] ?? 0, $buttons), 'Cada WhatsApp lleva el enlace de su destinatario.');
    self::assertSame(['101', '303'], array_map(static fn(string $ref): string => StaffTaskLink::verify($ref)['employee'] ?? '', $buttons));
    $history = $this->db->getRow('SELECT * FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = ?', [$id]);
    self::assertSame('cliente', $history['id_empleado']);
    self::assertSame("Quisiera visitar\nel sábado", $history['respuesta']);
    $conversation->clientReply($id, "Quisiera <b>visitar</b>\r\nel sábado");
    self::assertCount(1, $conversation->messages($id), 'Un doble envío no se repite.');
    self::assertCount(2, $log->mail, 'Solo los dos correos del primer envío.');
  }

  public function testClientCannotReplyToClosedOrEmpty(): void
  {
    [$notifier] = $this->recorder();
    $id = $this->taskFromCall($notifier);
    $conversation = new PublicTaskConversation($this->db, $notifier);
    foreach (['   ', str_repeat('a', 2001)] as $bad) {
      try {
        $conversation->clientReply($id, $bad);
        self::fail('Debía rechazar el mensaje.');
      } catch (\InvalidArgumentException) {
        self::assertSame([], $conversation->messages($id));
      }
    }
    $closed = CommercialStatusCatalog::statusesForBucket('cerrados')[0];
    $this->db->update('wp_jet_cct_tickets', ['estado_comercial' => $closed], ['_ID' => $id]);
    $this->expectException(\InvalidArgumentException::class);
    $conversation->clientReply($id, 'Hola');
  }

  private function uploadConstants(): void
  {
    foreach (['SCM_UPLOAD_PATH' => sys_get_temp_dir() . '/scm-public-task-tests', 'SCM_UPLOAD_MAX_BYTES' => 10485760] as $key => $value) {
      if (!defined($key)) define($key, $value);
    }
  }

  /** @return array<string,string> Para PublicTaskView::render. */
  private static function assets(): array
  {
    return ['css' => 'a.css', 'js' => 'a.js', 'logo' => 'logo.png', 'favicon' => 'https://panel.test/favicon.png'];
  }

  public function testPublicViewShowsTaskHistoryWithAttachmentsEscaped(): void
  {
    $this->uploadConstants();
    [$notifier] = $this->recorder();
    $id = $this->taskFromCall($notifier);
    $conversation = new PublicTaskConversation($this->db, $notifier);
    $this->db->update('wp_jet_cct_tickets', ['descripcion' => 'Dato interno reservado'], ['_ID' => $id]);
    $storage = \SCM\Support\StoredFileService::fromRuntime();
    $photo = $storage->urlFor('aaaaaaaaaaaaaaaaaaaaaaaa_1.jpg');
    $pdf = $storage->urlFor('bbbbbbbbbbbbbbbbbbbbbbbb_1.pdf');
    // Lo que el panel guarda al responder: texto con HTML, foto y PDF firmados.
    $this->db->insert('wp_jet_cct_historial_del_ticket', ['id_ticket' => (string) $id, 'fecha' => time(), 'nombre' => 'Consultora Uno', 'id_empleado' => '101', 'cct_status' => 'publish',
      'respuesta' => '<p>Te espero <script>alert(1)</script> el lunes</p>', 'imagen' => serialize([$photo, 'https://otro.test/x.jpg']), 'archivos' => serialize([['nombre_archivo' => 'Ficha.pdf', 'archivo' => $pdf]])]);
    $this->db->insert('wp_jet_cct_historial_del_ticket', ['id_ticket' => (string) $id, 'fecha' => time(), 'nombre' => 'Consultora Uno', 'id_empleado' => '101', 'cct_status' => 'trash', 'respuesta' => 'Respuesta borrada']);
    $conversation->clientReply($id, 'Puedo el lunes');
    $task = $conversation->task($id);
    $history = \SCM\Commercial\Calls\PublicTaskData::history($this->db, $task);
    self::assertSame([false, true], array_column($history, 'external'), 'La respuesta del cliente se marca como suya; la borrada no aparece.');
    self::assertSame([$photo], $history[0]['images'], 'Solo adjuntos firmados o de la empresa.');
    $html = PublicTaskView::render(\SCM\Commercial\Calls\PublicTaskData::fromTicket($task), $history, 'tarea.php?t=x', self::assets());
    self::assertStringContainsString('<link rel="icon" href="https://panel.test/favicon.png"', $html);
    self::assertStringContainsString('Historial de la tarea', $html);
    self::assertStringContainsString('Te espero', $html);
    self::assertStringContainsString('Puedo el lunes', $html);
    self::assertStringContainsString('data-title="Ficha.pdf"', $html);
    self::assertStringNotContainsString('<script>', $html);
    self::assertStringNotContainsString('Respuesta borrada', $html);
    self::assertStringNotContainsString('Dato interno reservado', $html, 'La descripción la escribe el consultor/a: no se publica.');
    self::assertStringNotContainsString('laura@example.test', $html, 'Nunca los datos de contacto del cliente.');
    self::assertStringContainsString('Su consultor/a asignado', $html);
    self::assertStringContainsString('enctype="multipart/form-data"', $html);
    self::assertStringContainsString('name="imagenes[]"', $html);
    self::assertStringContainsString('name="archivos[]"', $html);
    // WhatsApp directo a su consultor/a, con la tarea en el mensaje, y un botón a lo más reciente (la última entrada).
    self::assertStringContainsString('href="https://wa.me/573000000101?text=Hola%20Consultora%20Uno%2C%20le%20escribo%20por%20mi%20tarea%20%23' . $id . '%20', $html);
    self::assertStringContainsString('<a href="#ptk-ultima" class="ptk-ghost ptk-jump">Ver última actualización</a>', $html);
    self::assertSame(1, substr_count($html, 'id="ptk-ultima"'));
    self::assertMatchesRegularExpression('/<li class="ptk-entry is-external is-latest" id="ptk-ultima">.*?Puedo el lunes/s', $html, 'Lo más reciente es la última entrada.');
    $single = PublicTaskView::render(\SCM\Commercial\Calls\PublicTaskData::fromTicket($task), [$history[0]], 'x', self::assets());
    self::assertStringNotContainsString('ptk-jump', $single, 'Con una sola entrada no hace falta el botón.');
    $this->db->update('wp_jet_cct_tickets', ['estado_comercial' => CommercialStatusCatalog::statusesForBucket('cerrados')[0]], ['_ID' => $id]);
    $closed = PublicTaskView::render(\SCM\Commercial\Calls\PublicTaskData::fromTicket($conversation->task($id)), [], 'x', self::assets(), '', false, '', false);
    self::assertStringNotContainsString('name="mensaje"', $closed);
    self::assertStringContainsString('ya terminó', $closed);
  }

  public function testFollowUpIsInternalAndNeverReachesTheClient(): void
  {
    [$notifier, $log] = $this->recorder();
    $id = $this->taskFromCall($notifier);
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$id]);
    [$notifier, $log] = $this->recorder();
    $notifier->followUpRegistered($id, $task, '¿Qué pasó con la visita?', 'Coordinación', '303');
    self::assertNotContains('laura@example.test', array_merge(...array_map(static fn(array $mail): array => (array) $mail[0], $log->mail)), 'El cliente no recibe el seguimiento.');
    self::assertNotContains('+573001234567', array_column($log->whatsapp, 0));
    self::assertFalse(method_exists($notifier, 'clientUpdate'));
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/CommercialApiController.php');
    self::assertDoesNotMatchRegularExpression('/function followUp\(.*?clientNotice.*?function postpone/s', $source, 'Registrar seguimiento no avisa al cliente.');
  }

  public function testOfficerReplyNotifiesClientWithContactLine(): void
  {
    [$notifier, $log] = $this->recorder();
    $id = $this->taskFromCall($notifier);
    $conversation = new PublicTaskConversation($this->db, $notifier);
    $log->whatsapp = [];
    $conversation->officerReply($id, 'Te espero el lunes', 'Consultora Uno', '101');
    self::assertSame('scm_tarea_comercial_respuesta_funcionario_v1', $log->whatsapp[0][1]);
    self::assertSame(['Laura Prueba', (string) $id, 'Consultora Uno · Correo: 101@example.test · Celular: 3000000101'], array_column($log->whatsapp[0][2][0]['parameters'], 'text'), 'Nombre, correo y celular de quien responde.');
  }

  public function testClientAttachmentsAreValidated(): void
  {
    $pdf = (string) tempnam(sys_get_temp_dir(), 'ptk');
    file_put_contents($pdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    $group = static fn(array $names, int $error = UPLOAD_ERR_OK): array => ['name' => $names, 'error' => array_fill(0, count($names), $error), 'size' => array_fill(0, count($names), 100), 'tmp_name' => array_fill(0, count($names), $pdf)];
    self::assertSame(['imagenes' => 0, 'archivos' => 2], PublicTaskConversation::validateFiles(['archivos' => $group(['a.pdf', 'b.pdf'])], false));
    self::assertSame(['imagenes' => 0, 'archivos' => 0], PublicTaskConversation::validateFiles(['imagenes' => $group([''], UPLOAD_ERR_NO_FILE)], false), 'Un campo vacío no cuenta.');
    $cases = [
      'máximo 3' => ['archivos' => $group(['a.pdf', 'b.pdf', 'c.pdf', 'd.pdf'])],
      'formato PDF' => ['archivos' => $group(['a.exe'])],
      'Usa fotos' => ['imagenes' => $group(['foto.jpg'])],
      'No se pudo cargar' => ['archivos' => $group(['a.pdf'], UPLOAD_ERR_INI_SIZE)],
    ];
    foreach ($cases as $message => $files) {
      try {
        PublicTaskConversation::validateFiles($files, false);
        self::fail('Debía rechazar: ' . $message);
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString($message, $exception->getMessage());
      }
    }
    try {
      PublicTaskConversation::validateFiles(['archivos' => $group(['a.pdf'])]);
      self::fail('Sin subida real no se acepta el archivo.');
    } catch (\InvalidArgumentException) {
      self::addToAssertionCount(1);
    } finally {
      @unlink($pdf);
    }
  }

  public function testInternalNotificationsKeepOnlyKnownEventsAndActiveStaff(): void
  {
    $this->db->update('wp_jet_cct_funcionarios', ['activo' => 'No'], ['id_empleado' => '202']);
    $internal = new CommercialInternalNotifications($this->db, new Settings($this->db));
    $internal->save(['llamada_tarea_creada' => ['303', '202', '303', 'x'], 'evento_inventado' => ['101']]);
    self::assertSame(['llamada_tarea_creada' => ['303', '202']], $internal->settings());
    self::assertSame(['303@example.test'], $internal->emails('llamada_tarea_creada'), 'Un funcionario inactivo no recibe.');
    self::assertSame([], $internal->emails('precaptacion_creada'));
    $internal->save(['llamada_tarea_creada' => ['303']], ['llamada_tarea_creada' => ['correo' => false, 'whatsapp' => true], 'cotizacion_creada' => ['whatsapp' => true]]);
    self::assertSame([], $internal->emails('llamada_tarea_creada'), 'Con el correo apagado, las copias no llegan por correo.');
    self::assertCount(1, $internal->recipients('llamada_tarea_creada', 'whatsapp'));
    self::assertSame(['correo' => false], $internal->channels()['cotizacion_creada'], 'Solo se guardan los canales que ofrece el aviso.');
  }

  public function testNotifierUsesConfiguredRecipients(): void
  {
    $sent = [];
    $queue = static function ($to, string $subject) use (&$sent): void { $sent[] = [$to, $subject]; };
    (new Settings($this->db))->set(CommercialCallsNotifier::SETTING, ['asignado' => true, 'solicitante' => false, 'administradores' => true, 'admin_emails' => ['jefe@example.test']], 1);
    $id = $this->create();
    $this->service(new CommercialCallsNotifier($this->db, new Settings($this->db), $queue))->createTask($this->taskInput($id));
    self::assertSame(['101@example.test', ['jefe@example.test'], 'laura@example.test'], array_column($sent, 0), 'La lista anterior sigue activa hasta marcar funcionarios; el correo al cliente ya no se apaga.');
    $this->setInternal('llamada_tarea_creada', ['303']);
    $sent = [];
    $id = $this->create(['celular' => '3001010101', 'tema_ayuda' => 'Venta']);
    $this->service(new CommercialCallsNotifier($this->db, new Settings($this->db), $queue))->createTask($this->taskInput($id, ['tema_ayuda' => 'Venta']));
    self::assertSame(['303@example.test'], $sent[1][0]);
    self::assertStringNotContainsString('ticket', strtolower($sent[0][1]));
  }

  public function testBudgetIsAskedFirstAndANoLeavesTheNoteInTheDescription(): void
  {
    $none = $this->row($this->create(['tema_ayuda' => 'Arriendo', 'tiene_presupuesto' => 'No', 'presupuesto' => '2.000.000', 'descripcion' => 'Busca en Laureles']));
    self::assertSame('', $none['presupuesto'], 'Sin presupuesto no se guarda valor.');
    self::assertSame("Busca en Laureles
" . CommercialCallsService::NO_BUDGET_NOTE, $none['descripcion']);
    $with = $this->row($this->create(['tema_ayuda' => 'Venta', 'celular' => '3009998888', 'tiene_presupuesto' => 'Si', 'presupuesto' => '350.000.000']));
    self::assertSame('350000000', $with['presupuesto']);
    try {
      $this->create(['tema_ayuda' => 'Arriendo', 'celular' => '3007776666', 'tiene_presupuesto' => 'Si', 'presupuesto' => '']);
      self::fail('Con Sí se exige el valor.');
    } catch (\InvalidArgumentException $exception) {
      self::assertSame('Escribe el presupuesto del cliente.', $exception->getMessage());
    }
    $this->expectExceptionMessage('Indica si el cliente cuenta con presupuesto.');
    $this->create(['tema_ayuda' => 'Arriendo', 'celular' => '3005554444', 'tiene_presupuesto' => '', 'presupuesto' => '']);
  }

  public function testSmartFillTakesSpokenEmailAndPhoneAndFixesTheClientType(): void
  {
    $result = $this->service()->smartFill('Laura Gómez busca arriendo, celular 300 123 45 67, correo laura punto gomez arroba gmail punto com, no tiene presupuesto', new \SCM\Commercial\MiniMaxChat(''));
    self::assertSame('3001234567', $result['campos']['celular']);
    self::assertSame('laura.gomez@gmail.com', $result['campos']['email'], 'El correo dictado se arma con sus puntos.');
    self::assertSame('57', $result['campos']['indicativo']);
    self::assertSame(['comisionista' => 'Por confirmar', 'cliente_inmediato' => 'Por confirmar', 'merece_ticket' => 'Si'], array_intersect_key($result['campos'], CommercialCallsSmartFill::FIXED));
    self::assertFalse($result['ia']);
    self::assertStringContainsString('MINIMAX_API_KEY', $result['aviso']);
    self::assertSame('smartFill', CommercialActionRouter::CALL_ACTIONS['commercial_calls_smart_fill']);
  }

  public function testSmartFillOnlyKeepsValuesFromTheFormLists(): void
  {
    $options = $this->service()->options();
    $fields = CommercialCallsSmartFill::validate([
      'cliente' => 'laura GÓMEZ', 'celular' => '+57 300 123 4567', 'email' => 'Laura@Gmail.com', 'tema_ayuda' => 'arriendo',
      'tipo_inmueble' => 'apartamento', 'destinacion' => 'Oficinas en la luna', 'presupuesto' => '2.500.000', 'id_inmueble' => 'código 84016',
      'tiene_presupuesto' => '', 'descripcion' => 'Busca apartamento ${solicitante} en Laureles 가치.',
    ], $options);
    self::assertSame('Laura Gómez', $fields['cliente']);
    self::assertSame('3001234567', $fields['celular']);
    self::assertSame('laura@gmail.com', $fields['email']);
    self::assertSame('Arriendo', $fields['tema_ayuda']);
    self::assertSame('Apartamento', $fields['tipo_inmueble']);
    self::assertArrayNotHasKey('destinacion', $fields, 'Lo que no está en la lista se deja vacío.');
    self::assertSame('2500000', $fields['presupuesto']);
    self::assertSame('84016', $fields['id_inmueble']);
    self::assertSame('Busca apartamento en Laureles.', $fields['descripcion']);
    self::assertSame(['tiene_presupuesto' => 'No'], array_intersect_key(CommercialCallsSmartFill::validate(['tiene_presupuesto' => 'no'], $options), ['tiene_presupuesto' => 1]));
  }

  public function testCallKeepsTheHourItWasMadeAndShowsItInTheListAndHistory(): void
  {
    $yesterday = (new \DateTimeImmutable('yesterday', new \DateTimeZone('America/Bogota')))->format('Y-m-d');
    $id = $this->create(['fecha' => $yesterday, 'hora' => '08:45']);
    $moment = (new \DateTimeImmutable('@' . $this->row($id)['fecha']))->setTimezone(new \DateTimeZone('America/Bogota'));
    self::assertSame($yesterday . ' 08:45', $moment->format('Y-m-d H:i'));
    self::assertSame('8:45 a. m.', CommercialCallsService::timeLabel($this->row($id)['fecha']));
    self::assertSame('8:45 a. m.', $this->service()->listing([])['rows'][0]['hora']);
    self::assertSame('8:45 a. m.', $this->service()->history(['id' => (string) $id])['items'][0]['hora']);
    $noon = (new \DateTimeImmutable($yesterday . ' 12:00:00', new \DateTimeZone('America/Bogota')))->getTimestamp();
    self::assertSame('', CommercialCallsService::timeLabel($noon), 'El mediodía exacto de las llamadas antiguas sin hora no se muestra.');
    self::assertStringContainsString('name="hora"', CommercialCallsView::form($this->service()->formData([]), $this->service()->options()));
    try {
      $this->create(['celular' => '3005556677', 'hora' => '7:5']);
      self::fail('La hora mal escrita se rechaza.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('hora de la llamada', $exception->getMessage());
    }
    $later = (new \DateTimeImmutable('now +2 hours', new \DateTimeZone('America/Bogota')));
    if ($later->format('Y-m-d') === (new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota')))->format('Y-m-d')) {
      $this->expectExceptionMessage('La hora de la llamada no puede ser futura.');
      $this->create(['celular' => '3005556688', 'hora' => $later->format('H:i')]);
    }
  }

  public function testRentSaleAndListingRequireTypeDestinationAndNeighborhood(): void
  {
    foreach ([['tipo_inmueble' => ''], ['destinacion' => ''], ['barrio' => '']] as $index => $missing) {
      try {
        $this->create($missing + ['celular' => '30011100' . $index . '0']);
        self::fail('Falta ' . key($missing));
      } catch (\InvalidArgumentException $exception) {
        self::assertMatchesRegularExpression('/tipo de inmueble|destinación|barrio/', $exception->getMessage());
      }
    }
    $listing = $this->create(['tema_ayuda' => 'Captacion', 'oferta' => 'Venta', 'celular' => '3001110099', 'proposito' => '', 'comisionista' => '', 'cliente_inmediato' => '']);
    self::assertSame('', $this->row($listing)['proposito'], 'Quien ofrece su inmueble no lleva propósito.');
    $id = $this->create(['celular' => '3001110077']);
    try {
      $this->service()->createTask($this->taskInput($id, ['celular_solicitante' => '3001110077', 'tipo_inmueble' => '']));
      self::fail('La tarea también exige el tipo.');
    } catch (\InvalidArgumentException $exception) {
      self::assertSame('Selecciona el tipo de inmueble y la destinación.', $exception->getMessage());
    }
    $html = CommercialCallsView::form($this->service()->formData([]), $this->service()->options());
    self::assertStringContainsString('<select data-ccl-needed name="tipo_inmueble">', $html);
    self::assertStringContainsString('<input data-ccl-needed type="text" name="barrio"', $html);
  }

  public function testRentAndSaleRequireCodeAnswerUseAndFactorsAndOtherAddsToTheirLists(): void
  {
    $cases = [
      [['tiene_codigo' => ''], 'Selecciona si pregunta por un inmueble con código.'],
      [['tiene_codigo' => 'Si', 'id_inmueble' => ''], 'Escribe el código del inmueble por el que pregunta.'],
      [['uso' => ''], 'Elige el uso del inmueble.'],
      [['factores_importantes' => []], 'Marca al menos un factor importante.'],
      [['tiene_presupuesto' => '', 'presupuesto' => ''], 'Indica si el cliente cuenta con presupuesto.'],
    ];
    foreach ($cases as $index => [$override, $message]) {
      try {
        $this->create($override + ['celular' => '30022200' . $index . '0']);
        self::fail($message);
      } catch (\InvalidArgumentException $exception) {
        self::assertSame($message, $exception->getMessage());
      }
    }
    $id = $this->create(['uso' => 'Otro', 'uso_otro' => 'Casa de descanso', 'factores_importantes' => ['Espacio', 'Otro'], 'factores_otro' => 'Parqueadero']);
    self::assertSame(['Casa de descanso', 'Espacio, Parqueadero'], [$this->row($id)['uso'], $this->row($id)['factores_importantes']]);
    $options = $this->service()->options();
    self::assertContains('Casa de descanso', $options['usos']);
    self::assertContains('Parqueadero', $options['factores']);
    $task = $this->service()->createTask($this->taskInput($id, ['uso' => 'Casa de descanso', 'factores' => ['Espacio', 'Parqueadero']]));
    self::assertSame(['Casa de descanso', 'Espacio, Parqueadero'], array_values($this->db->getRow('SELECT uso, factores FROM wp_jet_cct_tickets WHERE _ID = ?', [$task['id']]) ?? []));
    // Captación (y avalúo) no llevan uso ni factores aunque lleguen.
    $listing = $this->create(['celular' => '3002220099', 'tema_ayuda' => 'Captacion', 'oferta' => 'Venta', 'uso' => 'Habitar', 'factores_importantes' => ['Espacio']]);
    self::assertSame(['', ''], [$this->row($listing)['uso'], $this->row($listing)['factores_importantes']]);
  }

  public function testPurposeIsAskedForRentAndSaleAndOtherAddsToTheList(): void
  {
    try {
      $this->create(['proposito' => '']);
      self::fail('Sin propósito no se guarda.');
    } catch (\InvalidArgumentException $exception) {
      self::assertSame('Elige para qué quiere el cliente el inmueble.', $exception->getMessage());
    }
    $id = $this->create(['proposito' => 'Otro', 'proposito_otro' => '  bodega para su EMPRESA ']);
    self::assertSame('Bodega para su empresa', $this->row($id)['proposito']);
    self::assertContains('Bodega para su empresa', $this->service()->options()['propositos'], 'Lo escrito queda en la lista.');
    self::assertSame('Otro', array_slice($this->service()->options()['propositos'], -1)[0], '«Otro» sigue de último.');
    $task = $this->service()->createTask($this->taskInput($id, ['proposito' => 'Bodega para su empresa']));
    self::assertSame('Bodega para su empresa', $this->db->getVar('SELECT proposito FROM wp_jet_cct_tickets WHERE _ID = ?', [$task['id']]));
    self::assertStringContainsString('name="proposito"', CommercialCallsView::taskForm($this->service()->taskData($this->create(['celular' => '3005550000', 'proposito' => 'Para vivir'])), $this->service()->options()));
    self::assertArrayHasKey('proposito', \SCM\Commercial\CommercialTaskReasons::LISTS, 'Se edita en Configuración › Motivos.');
  }

  public function testClientWhoReturnsWithTheSameInterestIsLinkedToTheOpenTaskWithoutANewOne(): void
  {
    // En producción la tarea tiene fecha_actualizacion (TaskTouch); la base de prueba de llamadas no la trae.
    $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN fecha_actualizacion TEXT');
    $first = $this->create(['medio' => 'Finca Raíz']);
    $task = $this->service()->createTask($this->taskInput($first))['id'];
    $this->db->update('wp_jet_cct_tickets', ['cct_modified' => '2026-01-01 00:00:00', 'fecha_actualizacion' => '1'], ['_ID' => $task]);
    try {
      $this->create(['medio' => 'Proppit']);
      self::fail('Con tarea abierta se pregunta qué es.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('tiene la tarea #' . $task . ' abierta', $exception->getMessage());
    }
    self::assertSame([$task], array_column($this->service()->openTaskChoices('3001234567'), 'id'));
    $saved = $this->service()->save(CommercialCallsDatabase::validInput(['medio' => 'Proppit', 'misma_tarea' => (string) $task, 'tipo_inmueble' => '', 'proposito' => '', 'descripcion' => '']));
    self::assertSame('list', $saved['next'], 'No abre el formulario de tarea.');
    self::assertStringContainsString('tarea #' . $task, $saved['message']);
    $linked = $this->row($saved['id']);
    self::assertSame([(string) $task, 'Proppit', 'Apartamento', 'Si'], [$linked['id_ticket'], $linked['medio'], $linked['tipo_inmueble'], $linked['merece_ticket']], 'Su medio propio; la solicitud, de la tarea.');
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_tickets'), 'No se creó otra tarea.');
    self::assertNotSame('2026-01-01 00:00:00', $this->db->getVar('SELECT cct_modified FROM wp_jet_cct_tickets WHERE _ID = ?', [$task]), 'La tarea marca actividad.');
    self::assertGreaterThan(1, (int) $this->db->getVar('SELECT fecha_actualizacion FROM wp_jet_cct_tickets WHERE _ID = ?', [$task]), 'Las dos fechas (TaskTouch).');
    $rows = $this->service()->history(['id' => (string) $first])['items'];
    self::assertSame([true, false], array_column($rows, 'ligada'), 'El historial distingue la llamada ligada de la que creó la tarea.');
    $html = CommercialCallsView::history($this->service()->history(['id' => (string) $first]), CommercialCallsDatabase::policy($this->db));
    self::assertStringContainsString('Mismo interés', $html);
    self::assertTrue($this->service()->formData(['id' => (string) $saved['id']])['can_correct'], 'Su medio se puede corregir: la tarea no lo heredó.');
    $taskMedio = fn(): string => (string) $this->db->getVar('SELECT medio FROM wp_jet_cct_tickets WHERE _ID = ?', [$task]);
    self::assertSame('Finca Raíz', $taskMedio(), 'Ligar la llamada no cambia el medio de la tarea.');
    $this->service()->save(['id' => (string) $saved['id'], 'cliente' => 'Laura Prueba', 'email' => 'laura@example.test', 'celular' => '3001234567', 'indicativo' => '57', 'medio' => 'Aviso']);
    self::assertSame('Aviso', $this->row($saved['id'])['medio'], 'Se corrige el medio de la llamada ligada…');
    self::assertSame('Finca Raíz', $taskMedio(), '…y la tarea sigue con el medio de la llamada que la creó.');
    // Una solicitud diferente crea su tarea; y con la tarea cerrada ya no se pregunta.
    $different = $this->service()->save(CommercialCallsDatabase::validInput(['medio' => 'Aviso', 'misma_tarea' => CommercialCallsService::NEW_REQUEST, 'tema_ayuda' => 'Venta']));
    self::assertSame('task', $different['next']);
    $this->db->update('wp_jet_cct_tickets', ['estado_comercial' => \SCM\Commercial\CommercialStatusCatalog::CLOSED[0]], ['_ID' => $task]);
    self::assertSame([], $this->service()->openTaskChoices('3001234567'));
    // La ligada se puede borrar sin tocar la tarea.
    $this->db->update('wp_jet_cct_confi_sistema', ['valor' => str_replace('"llamadas_tarea"', '"llamadas_tarea","llamadas_eliminar"', (string) $this->db->getVar('SELECT valor FROM wp_jet_cct_confi_sistema'))], ['funcion' => Settings::FUNCTION_KEY]);
    $this->service()->delete(['id' => (string) $saved['id']]);
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_tickets'));
  }

  public function testNeighborhoodStaysOnTheCallForATaskCreatedLater(): void
  {
    $id = $this->create(['barrio' => 'Laureles']);
    self::assertSame('Laureles', $this->row($id)['barrio']);
    self::assertSame('Laureles', $this->service()->taskData($id)['call']['barrio'], 'Con "Crear más tarde" el barrio ya no se pierde.');
  }

  public function testSmartFillDropsContactDataTheAiDidNotHearOrThatBelongsToStaff(): void
  {
    $chat = static fn(): string => '{"cliente": "Laura Gómez Pérez", "celular": "3109998877", "email": "laura.gomez@gmail.com", "tema_ayuda": "Arriendo"}';
    $result = $this->service()->smartFill('Hola, me llamo Laura Gómez, busco arriendo. Mi cel 300 000 0101 y también 312 444 5566, correo laura punto gomez arroba gmial punto con', $chat);
    self::assertSame('Laura Gómez', $result['campos']['cliente'], 'El apellido que no se dijo se quita.');
    self::assertSame('3124445566', $result['campos']['celular'], 'El celular inventado se descarta y se salta el de un funcionario (3000000101).');
    self::assertSame('laura.gomez@gmail.com', $result['campos']['email'], 'El proveedor mal dictado se corrige.');
    self::assertContains('Celular: 3124445566', $result['verificar']);

    $staff = static fn(): string => '{"cliente": "Kellys Roqueme", "email": "101@example.test"}';
    $result = $this->service()->smartFill('Le escribe Kellys Roqueme de SKC, el cliente pregunta por arriendo, correo 101@example.test', $staff);
    $this->db->update('wp_jet_cct_funcionarios', ['nombre' => 'Kellys Roqueme Camacho'], ['id_empleado' => '101']);
    $result2 = $this->service()->smartFill('Le escribe Kellys Roqueme de SKC, el cliente pregunta por arriendo, correo 101@example.test', $staff);
    self::assertArrayNotHasKey('email', $result['campos'], 'El correo de un funcionario no es del cliente.');
    self::assertArrayNotHasKey('cliente', $result2['campos'], 'El nombre de un funcionario no es del cliente.');
  }

  public function testSmartFillReadsTheClientTypeOnlyWhenTheClientSaysIt(): void
  {
    $chat = static fn(): string => '{"tema_ayuda": "Arriendo", "comisionista": "Sí", "cliente_inmediato": "no", "mes_inmueble": "febrero"}';
    $result = $this->service()->smartFill('Soy comisionista, busco arriendo para un cliente mío para febrero, cel 3001112233', $chat);
    self::assertSame(['Si', 'No', 'Febrero'], [$result['campos']['comisionista'], $result['campos']['cliente_inmediato'], $result['campos']['mes_inmueble']]);
    $quiet = $this->service()->smartFill('Busca arriendo de apartamento, cel 3001112233', static fn(): string => '{"tema_ayuda": "Arriendo"}');
    self::assertSame(['Por confirmar', 'Por confirmar'], [$quiet['campos']['comisionista'], $quiet['campos']['cliente_inmediato']], 'Lo que no dijo no se supone.');
    $own = $this->service()->smartFill('Busco arriendo para mi familia, cel 3001112233', static fn(): string => '{"tema_ayuda": "Arriendo", "comisionista": "no"}');
    self::assertSame('No', $own['campos']['comisionista'], 'Si lo dijo, queda en No.');
    $now = $this->service()->smartFill('Necesito arriendo ya mismo, cel 3001112233', static fn(): string => '{"tema_ayuda": "Arriendo", "cliente_inmediato": "Sí"}');
    self::assertSame('Si', $now['campos']['cliente_inmediato']);
    $row = $this->row($this->create(['cliente_inmediato' => 'Por confirmar', 'mes_inmueble' => '', 'celular' => '3001000077']));
    self::assertSame(['Por confirmar', ''], [$row['cliente_inmediato'], $row['mes_inmueble']], 'Por confirmar se puede guardar y no pide el mes.');
    $unknown = $this->create(['comisionista' => 'Por confirmar', 'celular' => '3001000078']);
    $listing = $this->service()->listing(['ll_comisionista' => 'Por confirmar']);
    self::assertSame([$unknown], array_column($listing['rows'], 'id'));
    self::assertFalse($listing['rows'][0]['comisionista'], 'Por confirmar no se muestra como comisionista.');
  }

  public function testSmartFillCleansNamesAndEmails(): void
  {
    self::assertSame('Ana María Ruiz', CommercialCallsSmartFill::cleanName('Sra. ANA MARÍA RUIZ 🏡'));
    self::assertSame('', CommercialCallsSmartFill::cleanName('Cliente'));
    self::assertSame('', CommercialCallsSmartFill::cleanName('ana@correo.com'));
    self::assertSame('ana@hotmail.com', CommercialCallsSmartFill::normalizeEmail(' Ana@Hotmial.co '));
    self::assertSame('pedro@empresa.com.co', CommercialCallsSmartFill::normalizeEmail('pedro@empresa.com.co'), 'Un dominio .co propio no se toca.');
    self::assertSame('jose@gmail.com', CommercialCallsSmartFill::normalizeEmail('josé@gmail.com'));
    self::assertSame('', CommercialCallsSmartFill::normalizeEmail('sin correo'));
    self::assertSame('Juan Camilo De La Hoz', CommercialCallsSmartFill::spokenName('buenas, mi nombre es juan camilo de la hoz y busco casa'));
    self::assertSame(['email' => 'laura-gomez@hotmail.com'], CommercialCallsSmartFill::rules('laura guion gomez arroba hot mail punto com'));
  }

  /** Arma $_FILES['capturas'] con archivos temporales (las pruebas no suben por HTTP). @param list<string> $contents */
  private function shots(array $contents, array $sizes = []): array
  {
    CommercialCallsSmartFill::$allowLocalFiles = true;
    $files = ['name' => [], 'type' => [], 'tmp_name' => [], 'error' => [], 'size' => []];
    foreach ($contents as $index => $content) {
      $path = tempnam(sys_get_temp_dir(), 'ccl');
      file_put_contents($path, $content);
      $this->tempFiles[] = $path;
      $files['name'][] = 'captura-' . $index . '.png';
      $files['type'][] = 'image/png';
      $files['tmp_name'][] = $path;
      $files['error'][] = UPLOAD_ERR_OK;
      $files['size'][] = $sizes[$index] ?? strlen($content);
    }
    return $files;
  }

  private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

  public function testSmartFillReadsChatScreenshotsAsImagePartsAndAppliesTheRulesToTheTranscription(): void
  {
    $calls = [];
    $chat = function (array $messages, int $maxTokens) use (&$calls): string {
      $calls[] = [$messages, $maxTokens];
      return '{"cliente": "ana ruiz", "tema_ayuda": "Captacion", "precio": "450.000.000", "presupuesto": "3.000.000", "transcripcion": "Hola soy Ana Ruiz, mi correo es ana.ruiz@correo.com y mi cel 310 555 12 34, quiero vender mi casa"}';
    };
    try {
      $result = $this->service()->smartFill('', $chat, $this->shots([base64_decode(self::PNG), base64_decode(self::PNG)]));
    } finally {
      CommercialCallsSmartFill::$allowLocalFiles = false;
    }
    [$messages, $maxTokens] = $calls[0];
    $parts = $messages[1]['content'];
    self::assertIsArray($parts, 'Con capturas el mensaje va por partes.');
    self::assertSame('text', $parts[0]['type']);
    self::assertStringContainsString('burbujas de la izquierda', $parts[0]['text']);
    self::assertStringContainsString('transcripcion', $parts[0]['text']);
    self::assertStringContainsString('"tema_ayuda":', $parts[0]['text'], 'Las listas del formulario siguen en el prompt.');
    self::assertCount(3, $parts);
    self::assertSame('image_url', $parts[1]['type']);
    self::assertSame('data:image/png;base64,' . self::PNG, $parts[1]['image_url']['url']);
    self::assertSame(1400, $maxTokens);
    self::assertTrue($result['ia']);
    self::assertSame('', $result['aviso']);
    self::assertSame('ana.ruiz@correo.com', $result['campos']['email'], 'El correo sale de la transcripción por reglas.');
    self::assertSame('3105551234', $result['campos']['celular']);
    self::assertSame('Ana Ruiz', $result['campos']['cliente']);
    self::assertSame('450000000', $result['campos']['precio']);
    self::assertArrayNotHasKey('presupuesto', $result['campos'], 'Quien ofrece su inmueble no tiene presupuesto.');
    self::assertArrayNotHasKey('transcripcion', $result['campos']);
    self::assertSame('Si', $result['campos']['merece_ticket']);
  }

  public function testSmartFillWithoutScreenshotsKeepsTheTextPrompt(): void
  {
    $calls = [];
    $chat = function (array $messages, int $maxTokens) use (&$calls): string {
      $calls[] = [$messages, $maxTokens];
      return '{"tema_ayuda": "Arriendo"}';
    };
    $result = $this->service()->smartFill('Laura busca arriendo, celular 300 123 45 67', $chat);
    self::assertIsString($calls[0][0][1]['content']);
    self::assertStringStartsWith('Del texto, devuelve JSON con estas llaves: cliente (nombre completo', $calls[0][0][1]['content']);
    self::assertStringEndsWith('Texto: Laura busca arriendo, celular 300 123 45 67', $calls[0][0][1]['content']);
    self::assertSame(900, $calls[0][1]);
    self::assertSame(['Arriendo', '3001234567'], [$result['campos']['tema_ayuda'], $result['campos']['celular']]);
    $this->expectExceptionMessage('o pega una captura del chat');
    $this->service()->smartFill('corto', $chat);
  }

  public function testSmartFillScreenshotFailureKeepsTheRulesAndNeverEchoesTheError(): void
  {
    $chat = static function (): string { throw new \RuntimeException('HTTP 500 con datos privados'); };
    try {
      $result = $this->service()->smartFill('cel 300 123 45 67', $chat, $this->shots([base64_decode(self::PNG)]));
      $offline = $this->service()->smartFill('', new \SCM\Commercial\MiniMaxChat(''), $this->shots([base64_decode(self::PNG)]));
      $garbage = $this->service()->smartFill('', static fn(): string => 'no pude leer', $this->shots([base64_decode(self::PNG)]));
    } finally {
      CommercialCallsSmartFill::$allowLocalFiles = false;
    }
    self::assertFalse($result['ia']);
    self::assertSame(CommercialCallsSmartFill::IMAGE_FAILED, $result['aviso']);
    self::assertStringNotContainsString('privados', json_encode($result) ?: '');
    self::assertSame('3001234567', $result['campos']['celular'], 'Lo que sacaron las reglas del texto se conserva.');
    self::assertStringContainsString('MINIMAX_API_KEY', $offline['aviso']);
    self::assertStringContainsString(CommercialCallsSmartFill::IMAGE_FAILED, $offline['aviso']);
    self::assertSame(CommercialCallsSmartFill::IMAGE_FAILED, $garbage['aviso'], 'Una respuesta sin JSON cuenta como captura no leída.');
  }

  public function testSmartFillValidatesTheScreenshots(): void
  {
    $png = base64_decode(self::PNG);
    $cases = [
      'Adjunta máximo 3 capturas.' => $this->shots([$png, $png, $png, $png]),
      'Las capturas deben ser imágenes JPG, PNG o WebP.' => $this->shots(['no es una imagen']),
      'Las capturas deben ser imágenes JPG, PNG o WebP. ' => $this->shots(["GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x00\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;"]),
      'Una captura pesa demasiado: máximo 4 MB cada una.' => $this->shots([$png], [5 * 1024 * 1024]),
    ];
    $never = static function (): string { throw new \LogicException('No debe llamarse a la IA.'); };
    try {
      foreach ($cases as $message => $files) {
        try {
          $this->service()->smartFill('', $never, $files);
          self::fail('Se aceptó: ' . $message);
        } catch (\InvalidArgumentException $exception) {
          self::assertSame(trim($message), $exception->getMessage());
        }
      }
      $notUploaded = $this->shots([$png]);
      CommercialCallsSmartFill::$allowLocalFiles = false;
      $this->expectExceptionMessage('No se pudo recibir una de las capturas.');
      $this->service()->smartFill('', $never, $notUploaded);
    } finally {
      CommercialCallsSmartFill::$allowLocalFiles = false;
    }
  }

  public function testSmartFillBoxAcceptsScreenshots(): void
  {
    $service = $this->service();
    $html = CommercialCallsView::form($service->formData([]), $service->options());
    self::assertStringContainsString('<input type="file" accept="image/jpeg,image/png,image/webp" multiple data-ccl-smart-files', $html);
    self::assertStringContainsString('data-ccl-smart-thumbs', $html);
    self::assertStringContainsString('hasta 3 imágenes', $html);
  }

  public function testTaskStoresThePropertyNeighborhoodOrTheChosenOne(): void
  {
    $withCode = $this->create(['tema_ayuda' => 'Arriendo', 'id_inmueble' => '84016', 'barrio' => 'Otro barrio']);
    self::assertSame('Laureles', $this->service()->taskData($withCode, 'Otro barrio')['call']['barrio'], 'Con inmueble manda su barrio.');
    $task = $this->service()->createTask($this->taskInput($withCode, ['id_inmueble' => '84016', 'barrio' => 'Otro barrio']));
    $row = $this->db->getRow('SELECT barrio, direccion, inmueble FROM wp_jet_cct_tickets WHERE _ID = ?', [$task['id']]);
    self::assertSame(['barrio' => 'Laureles', 'direccion' => 'Cra 76 # 33-10', 'inmueble' => '84016'], $row);

    $free = $this->create(['tema_ayuda' => 'Arriendo', 'celular' => '3011112222', 'barrio' => 'El Poblado']);
    self::assertSame('El Poblado', $this->service()->taskData($free, 'El Poblado')['call']['barrio'], 'Sin inmueble se usa el escogido.');
    $task = $this->service()->createTask($this->taskInput($free, ['celular_solicitante' => '3011112222', 'barrio' => 'El Poblado']));
    self::assertSame('El Poblado', $this->db->getRow('SELECT barrio FROM wp_jet_cct_tickets WHERE _ID = ?', [$task['id']])['barrio']);
    self::assertStringContainsString('list="ccl-barrios"', CommercialCallsView::form($this->service()->formData([]), $this->service()->options()));
  }

  public function testBudgetRangeAndAdministrationFee(): void
  {
    $call = $this->create(['presupuesto' => '2.500.000', 'presupuesto_minimo' => '1.500.000', 'incluye_administracion' => 'Si']);
    self::assertSame(['2500000', '1500000', 'Si'], [$this->row($call)['presupuesto'], $this->row($call)['presupuesto_minimo'], $this->row($call)['incluye_administracion']]);
    self::assertSame('Entre $1.500.000 y $2.500.000, con administración incluida', CommercialCallsService::budgetLabel($this->row($call)));
    $task = $this->service()->createTask($this->taskInput($call, ['presupuesto' => '2.500.000', 'presupuesto_minimo' => '1.800.000', 'incluye_administracion' => 'No']));
    self::assertSame(['presupuesto_minimo' => '1800000', 'incluye_administracion' => 'No'], $this->db->getRow('SELECT presupuesto_minimo, incluye_administracion FROM wp_jet_cct_tickets WHERE _ID = ?', [$task['id']]));
    // En venta no se pregunta la administración; sin presupuesto no queda nada.
    $sale = $this->create(['celular' => '3011110001', 'tema_ayuda' => 'Venta', 'presupuesto' => '350.000.000', 'incluye_administracion' => 'Si']);
    self::assertSame('', $this->row($sale)['incluye_administracion']);
    self::assertSame('Hasta $350.000.000', CommercialCallsService::budgetLabel($this->row($sale)));
    self::assertSame('', $this->row($this->create(['celular' => '3011110002', 'tiene_presupuesto' => 'No', 'presupuesto_minimo' => '900.000']))['presupuesto_minimo']);
    self::assertSame(['presupuesto' => '2500000', 'presupuesto_minimo' => '1500000', 'incluye_administracion' => 'Si'], CommercialCallsSmartFill::validate(['presupuesto' => '2500000', 'presupuesto_minimo' => '1500000', 'incluye_administracion' => 'sí'], $this->service()->options()));
    foreach ([['presupuesto_minimo' => '3.000.000', 'celular' => '3011110003'], ['incluye_administracion' => '', 'celular' => '3011110004']] as $wrong) {
      try {
        $this->create($wrong + ['presupuesto' => '2.500.000']);
        self::fail('Debe rechazarse.');
      } catch (\InvalidArgumentException $exception) {
        self::assertMatchesRegularExpression('/mínimo|administración/', $exception->getMessage());
      }
    }
  }

  public function testTheBudgetAnswerAndWhetherTheAdMatchesAreSavedAsData(): void
  {
    $no = $this->create(['tiene_presupuesto' => 'No', 'presupuesto' => '']);
    self::assertSame('No', $this->row($no)['tiene_presupuesto']);
    $task = $this->service()->createTask($this->taskInput($no, ['tiene_presupuesto' => 'No', 'presupuesto' => '']));
    self::assertSame('No', $this->db->getVar('SELECT tiene_presupuesto FROM wp_jet_cct_tickets WHERE _ID = ?', [$task['id']]));
    self::assertSame('Si', $this->row($this->create(['celular' => '3012220001', 'presupuesto' => '1.500.000']))['tiene_presupuesto']);
    self::assertSame('', $this->row($this->create(['celular' => '3012220002', 'tema_ayuda' => 'Captacion', 'oferta' => 'Venta']))['tiene_presupuesto'], 'En captación no se pregunta.');

    // Con código se guarda lo que diga el cliente; sin código no aplica y sin respuesta queda vacío.
    $ad = $this->create(['celular' => '3012220003', 'tiene_codigo' => 'Si', 'id_inmueble' => '84016', 'busca_como_anuncio' => 'Si']);
    self::assertSame(['Si', 'Laureles'], [$this->row($ad)['busca_como_anuncio'], $this->row($ad)['barrios_pedidos']], 'El barrio del anuncio ya es uno que pide.');
    self::assertSame([], $this->service()->taskData($ad)['otros_barrios'], 'Y no sale repetido entre los otros.');
    $task = $this->service()->createTask($this->taskInput($ad, ['celular_solicitante' => '3012220003', 'id_inmueble' => '84016']));
    self::assertSame('Si', $this->db->getVar('SELECT busca_como_anuncio FROM wp_jet_cct_tickets WHERE _ID = ?', [$task['id']]), 'La tarea hereda la respuesta.');
    self::assertSame('', $this->row($this->create(['celular' => '3012220004', 'busca_como_anuncio' => 'Si']))['busca_como_anuncio']);
    self::assertSame('', $this->row($this->create(['celular' => '3012220005', 'tiene_codigo' => 'Si', 'id_inmueble' => '84016']))['busca_como_anuncio']);
    self::assertStringContainsString('name="busca_como_anuncio"', CommercialCallsView::form($this->service()->formData([]), $this->service()->options()));
    $this->expectExceptionMessage('busca ese mismo tipo y barrio');
    $this->create(['celular' => '3012220006', 'tiene_codigo' => 'Si', 'id_inmueble' => '84016', 'busca_como_anuncio' => 'Quizás']);
  }

  public function testClientCanAcceptOtherNeighborhoodsInTheCallAndInTheTask(): void
  {
    $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_barrios (_ID INTEGER PRIMARY KEY, barrio TEXT)');
    foreach (['Belén', 'El Poblado', 'Laureles'] as $name) $this->db->insert('wp_jet_cct_barrios', ['barrio' => $name]);

    // Sin código: el barrio de la solicitud y los otros, sin repetir.
    $free = $this->create(['barrio' => 'Laureles', 'otros_barrios' => ['belen', 'Belén', 'Laureles']]);
    self::assertSame('Laureles, Belén', $this->row($free)['barrios_pedidos']);
    self::assertSame('Laureles', $this->row($free)['barrio']);
    self::assertSame(['Belén'], $this->service()->taskData($free)['otros_barrios'], 'El formulario de la tarea trae los otros ya marcados.');

    // Con código: el barrio del inmueble es el del anuncio y no cuenta como pedido.
    $withCode = $this->create(['celular' => '3011112222', 'tiene_codigo' => 'Si', 'id_inmueble' => '84016', 'otros_barrios' => ['El Poblado']]);
    self::assertSame(['Laureles', 'El Poblado'], [$this->row($withCode)['barrio'], $this->row($withCode)['barrios_pedidos']]);
    $task = $this->service()->createTask($this->taskInput($withCode, ['celular_solicitante' => '3011112222', 'id_inmueble' => '84016', 'otros_barrios' => ['El Poblado', 'Belén']]));
    self::assertSame('El Poblado, Belén', $this->db->getVar('SELECT barrios_pedidos FROM wp_jet_cct_tickets WHERE _ID = ?', [$task['id']]));
    $adOnly = $this->create(['celular' => '3011113333', 'tiene_codigo' => 'Si', 'id_inmueble' => '84016']);
    self::assertSame('', (string) $this->row($adOnly)['barrios_pedidos'], 'Sin otra preferencia no se inventa una.');

    // «Sin preferencia» reemplaza a los demás; captación no lleva barrios pedidos.
    $any = $this->create(['celular' => '3011114444', 'tiene_codigo' => 'Si', 'id_inmueble' => '84016', 'otros_barrios' => ['Belén', 'Sin preferencia']]);
    self::assertSame('Sin preferencia', $this->row($any)['barrios_pedidos']);
    $listing = $this->create(['celular' => '3011115555', 'tema_ayuda' => 'Captacion', 'oferta' => 'Venta', 'otros_barrios' => ['Belén']]);
    self::assertSame('', (string) $this->row($listing)['barrios_pedidos']);

    $form = CommercialCallsView::form($this->service()->formData([]), $this->service()->options());
    self::assertStringContainsString('name="otros_barrios[]" multiple', $form);
    self::assertStringContainsString('<option value="Belén" selected>', CommercialCallsView::taskForm($this->service()->taskData($this->create(['celular' => '3011116666', 'otros_barrios' => ['Belén']])), $this->service()->options()));
    self::assertSame(['Belén'], CommercialCallsSmartFill::validate(['barrio' => 'Laureles', 'otros_barrios' => ['belen', 'Laureles', 'Marte']], $this->service()->options())['otros_barrios']);

    $this->expectExceptionMessage('no está en la lista');
    $this->create(['celular' => '3011117777', 'otros_barrios' => ['Marte']]);
  }

  public function testListingShowsOneRowPerPersonWithItsRequestCount(): void
  {
    $first = $this->create(['medio' => 'Referido']);
    $latest = $this->create(['medio' => 'Aviso', 'celular' => '+57 300-123-4567', 'tema_ayuda' => 'Venta']);
    $other = $this->create(['celular' => '3109998877', 'cliente' => 'Otra Persona', 'medio' => 'Aviso']);
    $listing = $this->service()->listing([]);
    self::assertSame([$other, $latest], array_column($listing['rows'], 'id'), 'Cada persona una vez, con su solicitud más reciente.');
    self::assertSame([1, 2], array_column($listing['rows'], 'solicitudes'));
    self::assertSame(2, $listing['counts']['total'], 'Los conteos son de personas.');
    $filtered = $this->service()->listing(['ll_medio' => 'Referido']);
    self::assertSame([$first], array_column($filtered['rows'], 'id'), 'Con filtro se muestra la solicitud de la persona que lo cumple.');
    self::assertStringContainsString('2 solicitudes', CommercialCallsView::results($listing, $this->service(), CommercialCallsDatabase::policy($this->db)));
  }

  public function testCreateTaskCanReassignAndTheCallFollows(): void
  {
    $id = $this->create(['id_empleado' => '101']);
    self::assertStringContainsString('name="id_empleado"', CommercialCallsView::taskForm($this->service()->taskData($id), $this->service()->options()), 'Crear tarea deja elegir el responsable.');
    self::assertStringContainsString('data-ccl-auto-desc="0">Busca apartamento</textarea>', CommercialCallsView::taskForm($this->service()->taskData($id), $this->service()->options()), 'Con descripción de la llamada se respeta.');
    $blank = $this->create(['celular' => '3014445555', 'descripcion' => '']);
    self::assertStringContainsString('data-ccl-auto-desc="1"></textarea>', CommercialCallsView::taskForm($this->service()->taskData($blank), $this->service()->options()), 'Sin descripción, el resumen se arma solo.');
    $task = $this->service()->createTask($this->taskInput($id, ['id_empleado' => '202']));
    self::assertSame('202', $this->db->getRow('SELECT id_empleado FROM wp_jet_cct_tickets WHERE _ID = ?', [$task['id']])['id_empleado']);
    self::assertSame('202', $this->row($id)['id_empleado'], 'La llamada queda con el nuevo responsable.');

    $inactive = $this->create(['celular' => '3012223333']);
    $this->db->update('wp_jet_cct_funcionarios', ['activo' => 'No'], ['id_empleado' => '404']);
    $this->expectExceptionMessage('Elige en Asignar a un funcionario activo para la tarea.');
    $this->service()->createTask($this->taskInput($inactive, ['celular_solicitante' => '3012223333', 'id_empleado' => '404']));
  }
}
