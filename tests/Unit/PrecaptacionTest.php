<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Core\Csrf;
use SCM\Core\Settings;
use SCM\Precaptacion\DatabaseAdapter;
use SCM\Precaptacion\FormView;
use SCM\Precaptacion\ManagementHistory;
use SCM\Precaptacion\Module;
use SCM\Precaptacion\LegacyPanel;
use SCM\Precaptacion\Repository;
use SCM\Precaptacion\Workflow;
use Tests\Fixtures\PrecaptacionDatabase;

require_once dirname(__DIR__) . '/Fixtures/PrecaptacionDatabase.php';

final class PrecaptacionTest extends TestCase
{
  private $db;
  private Repository $repository;
  private array $previousSession;

  protected function setUp(): void
  {
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://example.test');
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in'=>true,'scm_user_id'=>1,'scm_employee_id'=>'101','scm_user_cargo'=>'9','scm_user'=>'Funcionario de prueba'];
    $this->db = PrecaptacionDatabase::create();
    Module::init($this->db, new Settings($this->db), new Csrf('fixture-secret'), []);
    $this->repository = new Repository($this->db);
  }

  protected function tearDown(): void { $_SESSION = $this->previousSession; Module::rollback(); }

  public function testAgencyNamesAreReusedIgnoringCaseSpacesAndAccents(): void
  {
    $first = $this->repository->createCatalog('inmobiliaria', ['inmobiliaria'=>'Águila   Inmobiliaria']);
    $second = $this->repository->createCatalog('inmobiliaria', ['inmobiliaria'=>'  AGUILA inmobiliaria ']);
    self::assertFalse($first['existing']);
    self::assertTrue($second['existing']);
    self::assertSame($first['option']['id'], $second['option']['id']);
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmobiliarias'));
  }

  public function testNeighborhoodDeduplicationIncludesCountryAndCity(): void
  {
    $data = ['barrio'=>' el  poblado ','pais'=>'Colombia','ciudad'=>'medellin','latitud'=>'6.2','longitud'=>'-75.5','codigo_postal'=>'050021'];
    self::assertTrue($this->repository->createCatalog('barrio', $data)['existing']);
    $data['ciudad'] = 'Otra ciudad';
    self::assertFalse($this->repository->createCatalog('barrio', $data)['existing']);
  }

  public function testInvalidCoordinatesDoNotInsertNeighborhoods(): void
  {
    try {
      $this->repository->createCatalog('barrio', ['barrio'=>'Nuevo','pais'=>'Colombia','ciudad'=>'Medellín','latitud'=>'200','longitud'=>'-75','codigo_postal'=>'050021']);
      self::fail('No se rechazaron las coordenadas inválidas.');
    } catch (\InvalidArgumentException $exception) {
      self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_barrios'));
      self::assertFalse($this->db->pdo()->inTransaction());
    }
  }

  public function testPrecaptacionIdentityAndRouteComeFromTheServer(): void
  {
    $data = $this->repository->validate(['origen'=>'Recorrido','tipo_inmueble'=>'Casa','categoria'=>'Arriendo','celular'=>'3001234567','barrio'=>'El Poblado','id_empleado'=>'202','creador'=>'Otro','bandera'=>'Si']);
    $id = $this->repository->create($data, ['https://example.test/evidence.png']);
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = ?', [$id]);
    self::assertSame('101', $row['id_empleado']);
    self::assertSame('Funcionario de prueba', $row['creador']);
    self::assertSame('No', $row['contactado']);
    self::assertSame('No', $row['bandera']);
    self::assertSame('Ruta 1', $row['ruta']);
  }

  public function testAgencyConditionRequiresAtLeastOneAgency(): void
  {
    $this->expectException(\InvalidArgumentException::class);
    $this->repository->validate(['origen'=>'Recorrido','tipo_inmueble'=>'Casa','categoria'=>'Venta','celular'=>'3001234567','promocionado_por'=>['Inmmobiliaria'],'competencia'=>['  ']]);
  }

  public function testTypedAgenciesReuseTheCatalogOrAreCreatedOnSaveLikeTheSignForm(): void
  {
    $data = $this->repository->validate(['origen'=>'Recorrido','tipo_inmueble'=>'Casa','categoria'=>'Venta','celular'=>'3001234567','barrio'=>'El Poblado','punto_referencia'=>'Frente al parque',
      'promocionado_por'=>['Inmmobiliaria'],'competencia'=>['  inmobiliaria DE prueba ','Águila Inmobiliaria','AGUILA   inmobiliaria']]);
    self::assertSame(serialize(['Inmobiliaria de prueba','Águila Inmobiliaria']), $data['competencia'], 'Mismo formato guardado y sin repetir.');
    self::assertSame(['Águila Inmobiliaria'], $data['nuevas_inmobiliarias']);
    $id = $this->repository->create($data, ['https://example.test/evidence.png']);
    self::assertSame(serialize(['Inmobiliaria de prueba','Águila Inmobiliaria']), $this->db->getVar('SELECT competencia FROM wp_jet_cct_precaptaciones WHERE _ID = ?', [$id]));
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmobiliarias WHERE inmobiliaria = ?', ['Águila Inmobiliaria']));
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmobiliarias'));
    $data = $this->repository->validate(['origen'=>'Recorrido','tipo_inmueble'=>'Casa','categoria'=>'Venta','celular'=>'3007654321','promocionado_por'=>['Directo'],'competencia'=>['Otra']]);
    self::assertSame(serialize([]), $data['competencia'], 'Sin inmobiliaria en Promocionado por no se guarda competencia.');
    self::assertSame([], $data['nuevas_inmobiliarias']);
  }

  public function testRecaptacionCannotBeSubmittedAsOrigin(): void
  {
    $this->expectException(\InvalidArgumentException::class);
    $this->repository->validate(['origen'=>'Recaptación','tipo_inmueble'=>'Casa','categoria'=>'Venta','celular'=>'3001234567']);
  }

  public function testOtherEmployeesRecordsCannotBeModified(): void
  {
    $this->expectException(\RuntimeException::class);
    Module::authorizeRecord(['id_empleado'=>'202']);
  }

  public function testOriginalPanelIsScopedToTheCurrentEmployee(): void
  {
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    self::assertStringContainsString('Contacto de prueba', $html);
    self::assertStringNotContainsString('Registro de otro funcionario', $html);
    self::assertStringContainsString('precaptacion-api.php', $html);
    self::assertStringContainsString('data-precaptaciones-precap-form', $html);
  }

  public function testMyPrecaptacionesMatchTheEmployeeIdAsTextAndFallBackToTheAuthor(): void
  {
    // Identificaciones con ceros a la izquierda no deben convertirse a número.
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID'=>3,'id_empleado'=>'0303','nombre'=>'Consultora con cero','activo'=>'Si','id_cargo'=>'9']);
    $this->db->insert('wp_jet_cct_precaptaciones', ['_ID'=>30,'id_empleado'=>'0303','origen'=>'Recorrido','contacto'=>'Precaptación con cero','contactado'=>'No','fecha'=>(string) time()]);
    // Un proceso que quedó sin responsable se le muestra a quien la registró.
    $this->db->insert('wp_jet_cct_precaptaciones', ['_ID'=>31,'id_empleado'=>'','cct_author_id'=>'0303','origen'=>'Recorrido','contacto'=>'Registrada sin funcionario','contactado'=>'No','fecha'=>(string) time()]);
    $this->db->insert(Module::workflow()->table(), ['precaptacion_id'=>31,'responsible_id'=>'','status'=>'por_llamar','cycle'=>1,'attempts'=>0,'unanswered'=>0,'updated_at'=>date('Y-m-d H:i:s')]);
    $_SESSION['scm_employee_id'] = '0303';
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    self::assertStringContainsString('text-on-surface">Mis precaptaciones</h1>', $html);
    self::assertStringContainsString('Precaptación con cero', $html);
    self::assertStringContainsString('Registrada sin funcionario', $html);
    self::assertStringNotContainsString('Contacto de prueba', $html);
    self::assertSame('0303', Module::workflow()->responsible(['_ID'=>31,'id_empleado'=>'','cct_author_id'=>'0303']));
    $_SESSION['scm_employee_id'] = '';
    self::assertStringNotContainsString('Contacto de prueba', LegacyPanel::render_shortcode(['modo'=>'mis']), 'Si no se sabe quién es, no ve nada.');
  }

  public function testFormPreservesFieldsAndConditionalCatalogControls(): void
  {
    $html = FormView::render($this->repository);
    self::assertStringContainsString('value="Club PPH"', $html);
    self::assertStringNotContainsString('value="Recaptación"', $html);
    self::assertStringContainsString('data-precap-conditional="id_pph" hidden', $html);
    self::assertStringNotContainsString('data-precap-catalog="inmobiliaria"', $html, 'La inmobiliaria nueva se escribe en el campo, como en Añadir aviso.');
    self::assertMatchesRegularExpression('/<select id="precap-competencia" name="competencia\[\]" multiple size="4" data-allow-create required>/', $html);
    self::assertMatchesRegularExpression('/<select id="precap-promocionado_por" name="promocionado_por\[\]" multiple/', $html);
    self::assertStringContainsString('<legend><span>1</span> Inmueble</legend>', $html, 'Secciones numeradas como Añadir aviso.');
    self::assertStringContainsString('class="precap-chip"><input type="radio" name="categoria" value="Arriendo"', $html, 'Opciones cortas como burbujas.');
    self::assertStringContainsString('name="codigo_postal"', $html);
    self::assertStringContainsString('data-precap-location-add="pais"', $html);
    self::assertStringContainsString('data-precap-location-add="ciudad"', $html);
    self::assertStringContainsString('data-precap-catalog-status="barrio"', $html);
    self::assertStringContainsString('data-precap-contact-other', $html);
    self::assertStringContainsString('País / indicativo', $html);
    self::assertStringContainsString('Este es el indicativo para mensajes por SMS o WS.', $html);
    self::assertStringContainsString('name="competencia[]"', $html);
  }

  public function testCustomContactTypeIsAcceptedAsText(): void
  {
    $data = $this->repository->validate(['origen'=>'Recorrido','tipo_inmueble'=>'Casa','categoria'=>'Arriendo','celular'=>'3001234567','tipo_contacto'=>'Administrador delegado']);
    self::assertSame('Administrador delegado', $data['tipo_contacto']);
  }

  public function testCatalogLookupFindsExistingNeighborhoodLive(): void
  {
    $match = $this->repository->catalogLookup('barrio', ['barrio'=>' el poblado ', 'pais'=>'Colombia', 'ciudad'=>'Medellin']);
    self::assertTrue($match['exists']);
    self::assertSame('El Poblado', $match['option']['value']);
    self::assertFalse($this->repository->catalogLookup('barrio', ['barrio'=>'Barrio nuevo', 'pais'=>'Colombia', 'ciudad'=>'Medellín'])['exists']);
  }

  public function testMetricsCountScopedPendingAndConvertedRecords(): void
  {
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    self::assertMatchesRegularExpression('/precap-metric--total.*?<strong>1<\/strong>/s', $html);
    $_SESSION['scm_user_cargo'] = '13';
    $html = LegacyPanel::render_shortcode(['modo'=>'control']);
    self::assertMatchesRegularExpression('/precap-metric--pending.*?<strong>2<\/strong>/s', $html);
    $this->db->update('wp_jet_cct_precaptaciones', ['id_ticket_asignado'=>'10','razones'=>'Ticket creado'], ['_ID'=>1]);
    $html = LegacyPanel::render_shortcode(['modo'=>'control']);
    self::assertMatchesRegularExpression('/precap-metric--pending.*?<strong>1<\/strong>/s', $html);
    self::assertMatchesRegularExpression('/precap-metric--conversion.*?<strong>50\.0%<\/strong>/s', $html);
    self::assertMatchesRegularExpression('/Tarea creada\s*<\/option>/', $html);
  }

  public function testHistoricalNoAnswerIsSeparateFromUncalledAndContacted(): void
  {
    $this->db->update('wp_jet_cct_precaptaciones', ['observaciones'=>'No contestó','contactado'=>'No'], ['_ID'=>1]);
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    self::assertStringContainsString('precap-contact-badge--no_contesto', $html);
    self::assertStringContainsString('name="precaptaciones_estado_contacto"', $html);
    $this->db->update('wp_jet_cct_precaptaciones', ['observaciones'=>'','resultado'=>'Hablamos con el propietario','contactado'=>'Si'], ['_ID'=>1]);
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    self::assertStringContainsString('precap-contact-badge--contactado', $html);
    self::assertMatchesRegularExpression('/precap-metric--pending.*?<strong>0<\/strong>/s', $html);
  }

  public function testNormalizationLeavesEmptyChoicesCanonicalAndNoPendingCounts(): void
  {
    $this->db->update('wp_jet_cct_precaptaciones', ['competencia'=>serialize(['']),'promocionado_por'=>'Directo'], ['_ID'=>1]);
    $table = 'wp_jet_cct_precaptaciones';
    $normalize = new \ReflectionMethod(LegacyPanel::class, 'normalize_serialized_choice_values');
    foreach (['promocionado_por','competencia'] as $column) {
      $result = $normalize->invoke(null, $table, $column, $column);
      self::assertSame('', $result['error']);
      self::assertSame(1, $result['updated']);
      self::assertSame(0, $result['remaining']);
      self::assertSame(0, $normalize->invoke(null, $table, $column, $column)['updated']);
    }
    self::assertSame('a:0:{}', $this->db->getVar('SELECT competencia FROM wp_jet_cct_precaptaciones WHERE _ID = 1'));
  }

  public function testContactClassificationMatchesSqlAndLatestManagementOverridesOldNotes(): void
  {
    $classify = new \ReflectionMethod(LegacyPanel::class, 'contact_state');
    $expression = new \ReflectionMethod(LegacyPanel::class, 'contact_state_expression');
    $table = 'wp_jet_cct_precaptaciones';
    foreach ([
      ['No', '', '', '', '', 'por_llamar'],
      ['No', '', '', 'No contestó', '', 'no_contesto'],
      ['Si', 'Hablamos con el propietario', 'En proceso', 'No contestó', '', 'contactado'],
      ['Si', 'Antes no contestó; hoy confirmó', 'En proceso', 'No contestó', '', 'contactado'],
      ['Si', 'Solicita otra llamada', 'En proceso', '', 'Seguir llamando', 'seguimiento'],
      ['No', 'No contestó', 'En proceso', '', 'Seguir llamando', 'no_contesto'],
      ['No', 'Pendiente de validar', 'En proceso', '', 'No', 'seguimiento'],
    ] as [$contacted, $result, $reason, $notes, $merit, $expected]) {
      $data = ['contactado'=>$contacted,'resultado'=>$result,'razones'=>$reason,'observaciones'=>$notes,'merece_ticket'=>$merit];
      $this->db->update($table, $data, ['_ID'=>1]);
      $row = $this->db->getRow("SELECT * FROM {$table} WHERE _ID = 1");
      self::assertSame($expected, $classify->invoke(null, $table, $row)[0]);
      self::assertSame($expected, $this->db->getVar('SELECT (' . $expression->invoke(null, $table) . ") FROM {$table} WHERE _ID = 1"));
    }
  }

  public function testFollowingUpWithoutARealTaskKeepsDetailsAndEditingAvailable(): void
  {
    $this->db->update('wp_jet_cct_precaptaciones', ['id_ticket_asignado'=>'0','merece_ticket'=>'No','resultado'=>'Pendiente de validar','contactado'=>'No'], ['_ID'=>1]);
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    self::assertStringContainsString('precap-contact-badge--seguimiento', $html);
    self::assertStringContainsString('data-precaptaciones-modal-open="precaptaciones-detalle-modal-1"', $html);
    self::assertStringContainsString('data-precaptaciones-modal-open="precaptaciones-precap-modal-1"', $html);
    self::assertStringContainsString('name="resultado_contacto" value="contactado" required', $html);
    self::assertFalse(LegacyPanel::row_has_ticket('wp_jet_cct_precaptaciones', ['id_ticket_asignado'=>'0']));
    self::assertTrue(LegacyPanel::row_has_ticket('wp_jet_cct_precaptaciones', ['id_ticket_asignado'=>'0','tiene_ticket'=>'Si']));
    $this->db->update('wp_jet_cct_precaptaciones', ['id_ticket_asignado'=>'123'], ['_ID'=>1]);
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    self::assertStringNotContainsString('data-precaptaciones-modal-open="precaptaciones-precap-modal-1"', $html);
    self::assertStringContainsString('data-precaptaciones-modal-open="precaptaciones-detalle-modal-1"', $html);
  }

  public function testResponseDateUsesCctModifiedAndPreservesRegistrationDate(): void
  {
    $registered = $this->db->getVar('SELECT fecha FROM wp_jet_cct_precaptaciones WHERE _ID = 1');
    $this->db->update('wp_jet_cct_precaptaciones', ['cct_modified'=>'2026-10-07 10:15:00'], ['_ID'=>1]);
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    self::assertStringContainsString('07/10/2026 10:15', $html);
    self::assertStringContainsString('class="precap-date-group"', $html);
    self::assertStringContainsString('Última respuesta', $html);
    self::assertStringContainsString('Fecha de registro', $html);
    self::assertSame($registered, $this->db->getVar('SELECT fecha FROM wp_jet_cct_precaptaciones WHERE _ID = 1'));
  }

  public function testExplicitOutcomeOverridesTextAndHistoryPreservesEveryAttempt(): void
  {
    $history = Module::history();
    $next = (new \DateTimeImmutable('+1 day'))->format('Y-m-d\TH:i');
    foreach (['no_contesto','contactado'] as $outcome) {
      $data = $history->validate(['resultado_contacto'=>$outcome,'merece_ticket'=>'Seguir llamando','proximo_contacto'=>$next]);
      $history->record(1, $data, ['resultado'=>'Antes no contestó','razones'=>'No contestó']);
    }
    self::assertCount(2, $history->entries(1));
    self::assertSame('seguimiento', $history->latest(1)['state']);
    self::assertSame('101', $history->latest(1)['employee_id']);
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = 1');
    $classify = new \ReflectionMethod(LegacyPanel::class, 'contact_state');
    self::assertSame('seguimiento', $classify->invoke(null, 'wp_jet_cct_precaptaciones', $row)[0]);
    $expression = new \ReflectionMethod(LegacyPanel::class, 'contact_state_expression');
    self::assertSame('seguimiento', $this->db->getVar('SELECT (' . $expression->invoke(null, 'wp_jet_cct_precaptaciones') . ') FROM wp_jet_cct_precaptaciones WHERE _ID = 1'));
    self::assertStringContainsString('Historial de gestiones', LegacyPanel::render_shortcode(['modo'=>'mis']));
  }

  public function testFollowUpRequiresAFutureScheduledCall(): void
  {
    foreach (['', '2020-01-01T10:00', '2026-02-30T10:00'] as $date) {
      try {
        Module::history()->validate(['resultado_contacto'=>'contactado','merece_ticket'=>'Seguir llamando','proximo_contacto'=>$date]);
        self::fail('Aceptó una próxima llamada inválida.');
      } catch (\InvalidArgumentException $exception) { self::assertNotEmpty($exception->getMessage()); }
    }
  }

  public function testNextCallMessageSaysWhatIsWrongWithTheDate(): void
  {
    $now = new \DateTimeImmutable('2026-12-22 08:00');
    self::assertSame('2026-12-23 10:00:00', ManagementHistory::nextCall('2026-12-23T10:00', $now));
    foreach (['0206-12-23T10:00' => 'Revisa el año de la próxima llamada: quedó 23/12/0206 y estamos en 2026', '2062-12-23T10:00' => 'Revisa el año',
      '2026-12-22T07:30' => 'quedó para el 22/12/2026 a las 7:30 a. m., que ya pasó', '2026-02-30T10:00' => 'no es válida'] as $date => $message) {
      try {
        ManagementHistory::nextCall($date, $now);
        self::fail('Aceptó ' . $date);
      } catch (\InvalidArgumentException $exception) { self::assertStringContainsString($message, $exception->getMessage()); }
    }
    // Si ya no se sigue llamando, una fecha vieja que venga en el formulario no impide guardar.
    self::assertNull(Module::history()->validate(['resultado_contacto'=>'contactado','merece_ticket'=>'No','proximo_contacto'=>'2020-01-01T10:00'])['next_contact_at']);
  }

  public function testExpiredFormIsRenewedOnlyForTheSamePerson(): void
  {
    self::assertTrue(Module::sameEmployee((string) $_SESSION['scm_employee_id']));
    self::assertFalse(Module::sameEmployee('otro'));
    self::assertFalse(Module::sameEmployee(''));
  }

  public function testTaskFromPrecaptacionNotifiesLikeCallsAfterCommit(): void
  {
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    $this->db->update('wp_jet_cct_funcionarios', ['celular'=>'3000000202'], ['id_empleado'=>'202']);
    $this->db->update('wp_jet_cct_funcionarios', ['celular'=>'3000000101'], ['id_empleado'=>'101']);
    (new \SCM\Commercial\CommercialInternalNotifications($this->db, new Settings($this->db)))->save(['precaptacion_tarea_creada'=>['101']]);
    $log = new \stdClass();
    $log->mail = [];
    $log->whatsapp = [];
    Module::useNotifier(new \SCM\Commercial\Calls\CommercialCallsNotifier($this->db, new Settings($this->db),
      static function ($to, string $subject) use ($log): void { $log->mail[] = [$to, $subject]; },
      static function (string $phone, string $template) use ($log): void { $log->whatsapp[] = [$phone, $template]; }));
    $this->db->insert('wp_jet_cct_tickets', ['_ID'=>77,'id_empleado'=>'202','nombre_empleado'=>'Segundo consultor','correo_empleado'=>'other@example.test','celular_empleado'=>'3000000202',
      'solicitante'=>'Contacto de prueba','correo_solicitante'=>'contacto@example.test','celular_solicitante'=>'3001234567','tema_ayuda'=>'Captacion','medio'=>'Recorrido','asunto'=>'Visita','sucursal'=>'Principal']);
    try {
      $this->db->pdo()->beginTransaction();
      Module::deferTask(77);
      Module::rollback();
      self::assertSame([], $log->mail, 'Si la tarea no se guarda, no se avisa.');

      $this->db->pdo()->beginTransaction();
      Module::deferTask(77);
      Module::commit();
      self::assertSame(['other@example.test', ['test@example.test'], 'contacto@example.test'], array_column($log->mail, 0), 'Asignado, copia de Notificaciones internas y cliente; sin correos fijos.');
      self::assertSame([['+573000000202', 'scm_tarea_comercial_asignada_v1'], ['+573000000101', 'scm_tarea_comercial_asignada_v1'], ['+573001234567', 'scm_tarea_comercial_registrada_v1']], $log->whatsapp);
    } finally {
      Module::useNotifier(null);
    }
  }

  public function testCannotCreateATaskFromAnUnansweredCall(): void
  {
    $this->expectException(\InvalidArgumentException::class);
    Module::history()->validate(['resultado_contacto'=>'no_contesto','merece_ticket'=>'Si']);
  }

  private function callInput(string $outcome = 'no_contesto'): array
  {
    return ['tipo_gestion'=>'llamada','resultado_contacto'=>$outcome,'merece_ticket'=>'Seguir llamando','resultado'=>'Gestión de prueba',
      'proximo_contacto'=>(new \DateTimeImmutable('+1 day'))->format('Y-m-d\TH:i')];
  }

  public function testThreeRealUnansweredCallsCloseTheRecordAndReopeningKeepsHistory(): void
  {
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = 1');
    $workflow = Module::workflow();
    foreach ([1,2,3] as $attempt) {
      $data = $workflow->apply($row, $this->callInput());
      self::assertSame($attempt, (int) $workflow->get(1)['unanswered']);
      self::assertSame($attempt === 3 ? 'cerrada' : 'no_contesto', $data['state']);
    }
    self::assertNull(Module::history()->latest(1)['next_contact_at']);
    self::assertSame('Sin contacto: 3 intentos agotados', $workflow->get(1)['closure_reason']);
    self::assertSame(0, $workflow->summary('101')['pendientes']);
    try { $workflow->apply($row, $this->callInput()); self::fail('Permitió un cuarto intento sin reapertura.'); }
    catch (\InvalidArgumentException $exception) { self::assertNotEmpty($exception->getMessage()); }
    $workflow->administrative($row, 'reabrir', 'Nuevo teléfono confirmado');
    self::assertSame(2, (int) $workflow->get(1)['cycle']);
    self::assertSame(0, (int) $workflow->get(1)['unanswered']);
    self::assertCount(4, Module::history()->entries(1));
  }

  public function testAdministrativeEditsDoNotConsumeAttemptsAndAnsweredCallsResetTheCounter(): void
  {
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = 1');
    $workflow = Module::workflow();
    $workflow->apply($row, $this->callInput());
    $workflow->apply($row, ['tipo_gestion'=>'administrativa','resultado_contacto'=>'por_llamar','merece_ticket'=>'No','resultado'=>'Actualizó dirección']);
    self::assertSame(1, (int) $workflow->get(1)['attempts']);
    self::assertSame(1, (int) $workflow->get(1)['unanswered']);
    self::assertSame('no_contesto', $workflow->get(1)['status']);
    $workflow->apply($row, $this->callInput('contactado'));
    self::assertSame(0, (int) $workflow->get(1)['unanswered']);
    self::assertSame('seguimiento', $workflow->get(1)['status']);
  }

  public function testAssignmentChangesTheCallersScopeAndHomeTotalsStayPersonal(): void
  {
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = 1');
    Module::workflow()->administrative($row, 'asignar', 'Asignación al consultor', '202');
    self::assertSame(0, Module::workflow()->summary('101')['total']);
    self::assertSame(2, Module::workflow()->summary('202')['total']);
    self::assertSame(2, Module::workflow()->summary()['total']);
    try { Module::authorizeRecord($row); self::fail('El captador accedió a una gestión asignada a otro consultor.'); }
    catch (\RuntimeException $exception) { self::assertNotEmpty($exception->getMessage()); }
    $_SESSION['scm_employee_id'] = '202';
    Module::authorizeRecord($row);
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    self::assertStringContainsString('data-precaptaciones-row-id="1"', $html);
  }

  public function testApprovedOpportunitiesAppearAsPendingTasksAndConvertedRecordsLeaveTheAgenda(): void
  {
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = 1');
    $input = $this->callInput('contactado'); $input['merece_ticket'] = 'Si'; $input['proximo_contacto'] = '';
    Module::workflow()->apply($row, $input);
    self::assertSame(1, Module::workflow()->summary('101')['pendiente_tarea']);
    $this->db->insert('wp_jet_cct_tickets', ['_ID'=>25,'estado_comercial'=>'Captado']);
    Module::workflow()->converted($row, 25);
    self::assertSame(0, Module::workflow()->summary('101')['pendientes']);
    self::assertSame(1, Module::workflow()->summary('101')['convertidas']);
    self::assertSame('Captado', Module::workflow()->task($row)['estado_comercial']);
  }

  public function testDuplicateDetectionRequiresBothPhoneAndAddress(): void
  {
    $this->db->update('wp_jet_cct_precaptaciones', ['direccion'=>'Calle Águila 10','indicativo'=>'57'], ['_ID'=>1]);
    self::assertSame(1, $this->repository->duplicate(['celular'=>'3001234567','direccion'=>' calle aguila   10 ','indicativo'=>'57']));
    self::assertSame(0, $this->repository->duplicate(['celular'=>'3001234567','direccion'=>'Otro inmueble','indicativo'=>'57']));
  }

  public function testHomeRepositoryRespectsAssignmentAdminScopeAndDeniedAccess(): void
  {
    $repository = new \SCM\Commercial\CommercialTicketsRepository($this->db);
    $method = new \ReflectionMethod($repository, 'precaptationsSummary');
    Module::workflow()->administrative($this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = 1'), 'asignar', 'Reparto', '202');
    $summary = $method->invoke($repository, ['id_empleado'=>'202'], Module::policy());
    self::assertSame('personal', $summary['scope']);
    self::assertSame(0, $summary['total'], 'El filtro global no amplía el alcance del consultor.');
    $_SESSION['scm_user_cargo'] = '13';
    $summary = $method->invoke($repository, ['id_empleado'=>'101'], Module::policy());
    self::assertSame('global', $summary['scope']);
    self::assertSame(2, $summary['total']);
    $_SESSION['scm_user_cargo'] = '9';
    $this->db->update('wp_jet_cct_confi_sistema', ['valor'=>json_encode(['commercial_admin_cargos'=>['13'],'commercial_permissions'=>['9'=>['views'=>['inicio'],'actions'=>[]]]], JSON_THROW_ON_ERROR)], ['funcion'=>'control_servicios_config']);
    $settings = new Settings($this->db);
    $policy = new \SCM\Commercial\CommercialAccessPolicy($settings, $this->db, ['13']);
    self::assertFalse($method->invoke($repository, [], $policy)['available']);
  }

  public function testHistoricalResponsesStayPendingWithoutInventedAttempts(): void
  {
    $this->db->update('wp_jet_cct_precaptaciones', ['merece_ticket'=>'Seguir llamando','contactado'=>'Si','resultado'=>'Solicita llamada'], ['_ID'=>1]);
    $summary = Module::workflow()->summary('101');
    self::assertSame(1, $summary['pendientes']);
    self::assertSame(0, $summary['vencidas'], 'Sin una cita guardada no se inventa un vencimiento.');
    $process = Module::workflow()->ensure($this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = 1'));
    self::assertSame('seguimiento', $process['status']);
    self::assertSame(0, $process['attempts']);
    self::assertSame(0, $process['unanswered']);
    $filters = new \ReflectionMethod(LegacyPanel::class, 'read_filters');
    $query = new \ReflectionMethod(LegacyPanel::class, 'query_precaptaciones');
    $result = $query->invoke(null, 'wp_jet_cct_precaptaciones', $filters->invoke(null, ['precaptaciones_pendientes'=>'1']), false, 10, 1);
    self::assertSame($summary['pendientes'], $result['total']);
  }

  public function testUpcomingCallsAndTasklessHistoricalApprovalsMatchHomeFilters(): void
  {
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = 1');
    Module::workflow()->apply($row, $this->callInput('contactado'));
    $this->db->update(Module::history()->table(), ['next_contact_at'=>date('Y-m-d H:i:s', time()+3600)], ['precaptacion_id'=>1]);
    self::assertSame(1, Module::workflow()->summary('101')['por_vencer']);
    $filters = new \ReflectionMethod(LegacyPanel::class, 'read_filters');
    $query = new \ReflectionMethod(LegacyPanel::class, 'query_precaptaciones');
    $result = $query->invoke(null, 'wp_jet_cct_precaptaciones', $filters->invoke(null, ['precaptaciones_agenda'=>'proximas']), false, 10, 1);
    self::assertSame(1, $result['total']);
    $this->db->update('wp_jet_cct_precaptaciones', ['merece_ticket'=>'Si','contactado'=>'Si'], ['_ID'=>2]);
    self::assertSame(1, Module::workflow()->summary('202')['pendiente_tarea']);
    $_SESSION['scm_employee_id'] = '202';
    $result = $query->invoke(null, 'wp_jet_cct_precaptaciones', $filters->invoke(null, ['precaptaciones_estado_contacto'=>'pendiente_tarea']), false, 10, 1);
    self::assertSame(1, $result['total']);
  }

  public function testCallAgendaOnlyIncludesScheduledUntaskedRecordsAndDetectsOverdueCalls(): void
  {
    $history = Module::history();
    $history->record(1, ['outcome'=>'no_contesto','state'=>'no_contesto','merit'=>'Seguir llamando','next_contact_at'=>'2020-01-01 10:00:00'], []);
    $filters = new \ReflectionMethod(LegacyPanel::class, 'read_filters');
    $query = new \ReflectionMethod(LegacyPanel::class, 'query_precaptaciones');
    foreach (['programadas','vencidas'] as $agenda) {
      $result = $query->invoke(null, 'wp_jet_cct_precaptaciones', $filters->invoke(null, ['precaptaciones_agenda'=>$agenda]), false, 10, 1);
      self::assertSame(1, $result['total']);
    }
    $this->db->update('wp_jet_cct_precaptaciones', ['id_ticket_asignado'=>'123'], ['_ID'=>1]);
    $result = $query->invoke(null, 'wp_jet_cct_precaptaciones', $filters->invoke(null, ['precaptaciones_agenda'=>'programadas']), false, 10, 1);
    self::assertSame(0, $result['total']);
  }

  public function testPphNonEffectivePointsRequireAnAnsweredContactAndAreNotRepeated(): void
  {
    foreach ([
      'puntos_pph'=>['cantidad_inmueble_no_efectivo','porcentaje_plata','porcentaje_oro','porcentaje_platino','limite_bronce','limite_plata','limite_oro'],
      'historial_puntos_pph'=>['cct_author_id','fecha','tipo_punto','cantidad','efectivo','id_pph','tarjeta_pph','nombre'],
    ] as $name => $columns) {
      $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_' . $name . ' (_ID INTEGER PRIMARY KEY, ' . implode(',', array_map(static fn(string $field): string => $field . ' TEXT', $columns)) . ')');
    }
    $this->db->insert('wp_jet_cct_puntos_pph', ['cantidad_inmueble_no_efectivo'=>'10','porcentaje_plata'=>'1','porcentaje_oro'=>'1','porcentaje_platino'=>'1','limite_bronce'=>'100','limite_plata'=>'200','limite_oro'=>'300']);
    $request = ['id_precaptacion'=>1,'id_pph'=>1,'id_empleado'=>101,'origen'=>'Club PPH','bandera'=>'No','merece_ticket'=>'No'];
    foreach (['No','Si','Si'] as $contacted) {
      $request['contactado'] = $contacted;
      $request['bandera'] = $this->db->getVar('SELECT bandera FROM wp_jet_cct_precaptaciones WHERE _ID = 1');
      ob_start();
      try { LegacyPanel::handle_resultado_precaptacion($request, null); } finally { ob_end_clean(); }
      self::assertSame($contacted === 'No' ? 0 : 1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_puntos_pph'));
    }
    self::assertSame(10.0, (float) $this->db->getVar('SELECT total_puntos FROM wp_jet_cct_club_pph WHERE _ID = 1'));
  }

  public function testPreparedQueriesHandleQuotedPlaceholdersAndUntrustedNames(): void
  {
    $adapter = new DatabaseAdapter($this->db);
    $sql = $adapter->prepare("SELECT * FROM wp_jet_cct_inmobiliarias WHERE inmobiliaria = '%s'", "x' OR 1=1 --");
    self::assertSame([], $adapter->get_results($sql, 'ARRAY_A'));
  }

  public function testRegistrationDatesBeforeTheCutoffAreRecognisedAsTimestampsOrText(): void
  {
    self::assertTrue(LegacyPanel::registered_before_cutoff((string) strtotime('2025-12-31 23:00:00')));
    self::assertTrue(LegacyPanel::registered_before_cutoff('2024-05-10 10:00:00'));
    self::assertFalse(LegacyPanel::registered_before_cutoff((string) strtotime('2026-01-01 00:00:00')));
    self::assertFalse(LegacyPanel::registered_before_cutoff('2026-03-02'));
    self::assertFalse(LegacyPanel::registered_before_cutoff(''), 'Sin fecha no se da por antigua.');
  }

  public function testPendingSummaryCountsWhatIsLeftToContactAndToDecidePerResponsible(): void
  {
    $old = (string) strtotime('2025-06-01 09:00:00');
    $this->db->insert('wp_jet_cct_precaptaciones', ['_ID'=>40,'id_empleado'=>'101','contacto'=>'Contestó sin decisión','contactado'=>'Si','fecha'=>$old]);
    $this->db->insert('wp_jet_cct_precaptaciones', ['_ID'=>41,'id_empleado'=>'202','contacto'=>'Aprobada','contactado'=>'Si','merece_ticket'=>'Si','fecha'=>(string) time()]);
    $this->db->insert('wp_jet_cct_precaptaciones', ['_ID'=>42,'id_empleado'=>'202','contacto'=>'Con tarea','id_ticket_asignado'=>'9','fecha'=>$old]);
    $mine = LegacyPanel::pending_summary(false);
    self::assertSame(2, $mine['total'], 'Solo las del funcionario 101: la 1 (por llamar) y la 40 (por determinar).');
    self::assertSame(1, $mine['por_llamar']);
    self::assertSame(1, $mine['contactado']);
    self::assertSame(1, $mine['antiguas']);
    $team = LegacyPanel::pending_summary(true);
    self::assertSame(4, $team['total'], 'La que ya tiene tarea no está pendiente.');
    self::assertSame(1, $team['pendiente_tarea']);
    self::assertSame(['Funcionario de prueba', 'Segundo consultor'], array_column($team['people'], 'name'));
    self::assertSame(1, $team['people'][0]['por_determinar']);
    self::assertSame(1, $team['people'][1]['pendiente_tarea']);
  }

  public function testPendingDialogShowsTheCleanupOnlyToAdministrators(): void
  {
    $this->db->insert('wp_jet_cct_precaptaciones', ['_ID'=>40,'id_empleado'=>'101','contacto'=>'Antigua','contactado'=>'No','fecha'=>(string) strtotime('2025-06-01')]);
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    self::assertStringContainsString('data-precap-pending ', $html);
    self::assertStringContainsString('Pendientes de precaptación', $html);
    self::assertStringNotContainsString('data-precap-purge-old', $html);
    $_SESSION['scm_user_cargo'] = '13';
    $html = LegacyPanel::render_shortcode(['modo'=>'control']);
    self::assertStringContainsString('data-precap-purge-old data-count="1"', $html);
    self::assertStringContainsString('Por responsable', $html);
  }

  public function testPurgeClosesOnlyOpenRecordsFromBeforeTheCutoffWithTraceability(): void
  {
    $old = (string) strtotime('2025-06-01 09:00:00');
    $this->db->insert('wp_jet_cct_precaptaciones', ['_ID'=>40,'id_empleado'=>'101','contacto'=>'Antigua por llamar','contactado'=>'No','fecha'=>$old]);
    $this->db->insert('wp_jet_cct_precaptaciones', ['_ID'=>41,'id_empleado'=>'202','contacto'=>'Antigua en seguimiento','merece_ticket'=>'Seguir llamando','fecha'=>'2024-11-20 10:00:00']);
    $this->db->insert('wp_jet_cct_precaptaciones', ['_ID'=>42,'id_empleado'=>'202','contacto'=>'Antigua con tarea','id_ticket_asignado'=>'9','fecha'=>$old]);
    $_SESSION['scm_user_cargo'] = '13';
    $first = LegacyPanel::purge_old(1);
    self::assertSame(['closed'=>1, 'remaining'=>1], $first, 'Va en tandas.');
    self::assertSame(['closed'=>1, 'remaining'=>0], LegacyPanel::purge_old(200));
    foreach ([40, 41] as $id) {
      self::assertSame('cerrada', Module::workflow()->get($id)['status']);
      self::assertSame(Workflow::OLD_REASON, Module::workflow()->get($id)['closure_reason']);
      self::assertSame('cerrar', Module::history()->latest($id)['event_type']);
    }
    self::assertNull(Module::workflow()->get(42), 'La que tiene tarea no se toca.');
    self::assertNull(Module::workflow()->get(1), 'Lo de 2026 sigue abierto.');
    self::assertSame(0, LegacyPanel::pending_summary(true)['antiguas']);
    self::assertSame(['closed'=>0, 'remaining'=>0], LegacyPanel::purge_old(200));
  }

  /** Un retirado de arriendo con una de arriendo, una de venta y una sin definir; consultores 101 y 202 (arriendo) y 404 (venta). */
  private function retiredFixture(): void
  {
    $this->db->insert('wp_jet_cct_cargos', ['_ID'=>10,'nombre_cargo'=>'Consultor de Venta']);
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID'=>3,'id_empleado'=>'303','nombre'=>'Asesor de arriendo retirado 2','activo'=>'Si','id_cargo'=>'9']);
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID'=>4,'id_empleado'=>'404','nombre'=>'Consultora de venta','activo'=>'Si','id_cargo'=>'10']);
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID'=>5,'id_empleado'=>'505','nombre'=>'Venta inactiva','activo'=>'No','id_cargo'=>'10']);
    foreach ([50=>'Arriendo', 51=>'Venta', 52=>'Arriendo o venta'] as $id => $category) {
      $this->db->insert('wp_jet_cct_precaptaciones', ['_ID'=>$id,'id_empleado'=>'303','contacto'=>'De retirado ' . $id,'categoria'=>$category,'contactado'=>'No','fecha'=>(string) time()]);
    }
    $_SESSION['scm_user_cargo'] = '13';
  }

  public function testPendingSummaryListsRetiredStaffAndWhoReceivesTheirRecords(): void
  {
    $this->retiredFixture();
    $summary = LegacyPanel::pending_summary(true);
    self::assertSame(3, $summary['retired_total']);
    self::assertSame('Asesor de arriendo retirado 2', $summary['retired'][0]['name']);
    self::assertSame(['Funcionario de prueba', 'Segundo consultor'], $summary['receivers']['arriendo']);
    self::assertSame(['Consultora de venta'], $summary['receivers']['venta'], 'Los inactivos no reciben.');
    $html = LegacyPanel::render_shortcode(['modo'=>'control']);
    self::assertStringContainsString('data-precap-reassign-retired data-count="3"', $html);
    self::assertStringContainsString('>Retirado</span>', $html);
  }

  public function testRetiredRecordsGoToRentalOrSalesConsultantsWithTheLightestLoad(): void
  {
    $this->retiredFixture();
    self::assertSame(['moved'=>3, 'remaining'=>0, 'skipped'=>0], LegacyPanel::reassign_retired(200));
    self::assertSame('101', Module::workflow()->get(50)['responsible_id'], 'Arriendo, empate de carga: por nombre.');
    self::assertSame('404', Module::workflow()->get(51)['responsible_id'], 'Venta va a venta.');
    self::assertSame('202', Module::workflow()->get(52)['responsible_id'], 'Sin categoría definida: el negocio del retirado, a quien tenga menos.');
    self::assertSame('asignar', Module::history()->latest(52)['event_type']);
    self::assertStringContainsString('retirado', Module::history()->latest(52)['result']);
    self::assertSame(0, LegacyPanel::pending_summary(true)['retired_total']);
  }

  public function testAnyResponsibleCanBeRedistributedAutomaticallyOrToOnePerson(): void
  {
    $this->retiredFixture();
    // Lo de un funcionario activo (202): repartido entre los demás consultores/as, nunca a sí mismo, o todo a una persona.
    $this->db->insert('wp_jet_cct_precaptaciones', ['_ID'=>60,'id_empleado'=>'202','contacto'=>'Arriendo de 202','categoria'=>'Arriendo','contactado'=>'No','fecha'=>(string) time()]);
    $this->db->insert('wp_jet_cct_precaptaciones', ['_ID'=>61,'id_empleado'=>'202','contacto'=>'Contestó','categoria'=>'Venta','contactado'=>'Si','fecha'=>(string) time()]);
    self::assertSame(['moved'=>2, 'remaining'=>0, 'skipped'=>0], LegacyPanel::reassign('202', 'por_contactar'), 'Solo las por contactar: la 2 (sin categoría: el cargo de 202 es de arriendo) y la 60.');
    self::assertSame('101', Module::workflow()->get(2)['responsible_id']);
    self::assertSame('101', Module::workflow()->get(60)['responsible_id'], 'Arriendo a otro consultor de arriendo, no a 202.');
    self::assertNull(Module::workflow()->get(61), 'Por determinar no entraba.');
    self::assertSame(['moved'=>1, 'remaining'=>0, 'skipped'=>0], LegacyPanel::reassign('202', 'por_determinar', '404'));
    self::assertSame('404', Module::workflow()->get(61)['responsible_id']);
    self::assertStringContainsString('Segundo consultor a Consultora de venta', Module::history()->latest(61)['result']);
    try { LegacyPanel::reassign('404', 'todas', '404'); self::fail('Permitió pasarlas a la misma persona.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('otra persona', $exception->getMessage()); }
    try { LegacyPanel::reassign('404', 'todas', '505'); self::fail('Permitió pasarlas a un inactivo.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('activo', $exception->getMessage()); }
    self::assertStringContainsString('data-precap-reassign-form', LegacyPanel::render_shortcode(['modo'=>'control']));
  }

  public function testTaskFromPrecaptacionIsAlsoRecordedAsACall(): void
  {
    $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_cct_llamadas (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, fecha TEXT, id_empleado TEXT, sucursal TEXT, cliente TEXT, celular TEXT, email TEXT, indicativo TEXT, tipo_inmueble TEXT, destinacion TEXT, medio TEXT, tema_ayuda TEXT, barrio TEXT, descripcion TEXT, observacion TEXT, merece_ticket TEXT, id_ticket TEXT, id_pph TEXT, tarjeta_pph TEXT, nombre_pph TEXT, modalidad_oferta TEXT)');
    $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN id_llamada TEXT');
    $this->db->insert('wp_jet_cct_tickets', ['_ID'=>77,'asunto'=>'Captación']);
    $ticket = ['fecha'=>'1765400000','id_empleado'=>'202','sucursal'=>'1','solicitante'=>'Contacto de prueba','celular_solicitante'=>'3001234567','correo_solicitante'=>'',
      'indicativo'=>'57','tipo_inmueble'=>'Casa','destinacion'=>'Arriendo','modalidad_oferta'=>'Arriendo','medio'=>'Por ruta','tema_ayuda'=>'Captacion','descripcion'=>'Ofrece su casa','id_pph'=>0,'tarjeta_pph'=>'','nombre_pph'=>''];
    $register = new \ReflectionMethod(LegacyPanel::class, 'registrar_llamada_de_tarea');
    $callId = $register->invoke(null, 'wp_jet_cct_tickets', 77, $ticket, ['barrio'=>'El Poblado'], 1);
    self::assertGreaterThan(0, $callId);
    $call = $this->db->getRow('SELECT * FROM wp_jet_cct_cct_llamadas WHERE _ID = ?', [$callId]);
    self::assertSame(['Si', '77', 'Por ruta', 'Captacion', '202', '101'], [$call['merece_ticket'], $call['id_ticket'], $call['medio'], $call['tema_ayuda'], $call['id_empleado'], $call['cct_author_id']]);
    self::assertSame('Arriendo', $call['modalidad_oferta']);
    self::assertSame((string) $callId, $this->db->getVar('SELECT id_llamada FROM wp_jet_cct_tickets WHERE _ID = 77'));
  }

  public function testCaptacionTasksMadeFromCallsWithTheSamePhoneConvertThePrecaptacion(): void
  {
    $registered = (int) $this->db->getVar('SELECT fecha FROM wp_jet_cct_precaptaciones WHERE _ID = 1');
    // Antes de la precaptación (no cuenta), de otro tema (no cuenta) y la buena, con el celular escrito con indicativo y espacios.
    $this->db->insert('wp_jet_cct_tickets', ['_ID'=>80,'tema_ayuda'=>'Captacion','celular_solicitante'=>'3001234567','fecha'=>(string) ($registered - 86400)]);
    $this->db->insert('wp_jet_cct_tickets', ['_ID'=>81,'tema_ayuda'=>'Cliente para arriendo','celular_solicitante'=>'3001234567','fecha'=>(string) ($registered + 60)]);
    $this->db->insert('wp_jet_cct_tickets', ['_ID'=>82,'tema_ayuda'=>'Captación','celular_solicitante'=>'+57 300 123 4567','fecha'=>(string) ($registered + 3600)]);
    $matcher = new \SCM\Precaptacion\TaskMatcher($this->db);
    self::assertSame([['precaptacion'=>1, 'task'=>82, 'by'=>'celular']], $matcher->matches());
    $_SESSION['scm_user_cargo'] = '13';
    self::assertSame(1, LegacyPanel::pending_summary(true)['linkable']);
    self::assertSame(1, $matcher->linkTask(82));
    self::assertSame('convertida', Module::workflow()->get(1)['status']);
    self::assertSame(82, (int) Module::workflow()->get(1)['task_id']);
    self::assertSame('82', $this->db->getVar('SELECT id_ticket_asignado FROM wp_jet_cct_precaptaciones WHERE _ID = 1'));
    self::assertSame('vinculada', Module::history()->latest(1)['event_type']);
    self::assertSame([], $matcher->matches(), 'Una tarea y una precaptación se vinculan una sola vez.');
    self::assertSame(['linked'=>0, 'remaining'=>0], (new \SCM\Precaptacion\TaskMatcher($this->db))->linkAll());
  }

  public function testHomePopupShowsThePendingSummaryAndOpensOnEntry(): void
  {
    $_SESSION['scm_user_cargo'] = '13';
    $html = \SCM\Precaptacion\HomeView::render(['available'=>true,'scope'=>'global','pendientes'=>2], 'https://example.test');
    self::assertStringContainsString('data-auto-open="1"', $html);
    self::assertStringContainsString('Pendientes de precaptación', $html);
    self::assertStringContainsString('subtab=listado&amp;precaptaciones_estado_contacto=por_llamar', $html);
    self::assertStringContainsString('data-commercial-close-advisory', $html);
    self::assertStringNotContainsString('data-precap-purge-old', $html, 'Desde el Inicio se depura en Precaptaciones.');
  }

  public function testWhoeverSeesTheWholeTeamCanAnswerAnyPrecaptacionAndTheRestOnlyTheirOwn(): void
  {
    self::assertTrue(Module::canHandle(['_ID'=>1,'id_empleado'=>'101']));
    self::assertFalse(Module::canHandle(['_ID'=>2,'id_empleado'=>'202']));
    self::assertStringNotContainsString('data-precaptaciones-modal-open="precaptaciones-precap-modal-2"', LegacyPanel::render_shortcode(['modo'=>'control']), 'Sin alcance de equipo no ve Editar en lo de otros.');
    $settings = new Settings($this->db);
    $permissions = $settings->get('commercial_permissions', []);
    $permissions['9']['scope_all'] = ['precaptacion'];
    $settings->set('commercial_permissions', $permissions);
    Module::init($this->db, new Settings($this->db), new Csrf('fixture-secret'), []);
    self::assertTrue(Module::canHandle(['_ID'=>2,'id_empleado'=>'202']));
    Module::authorizeRecord(['_ID'=>2,'id_empleado'=>'202']);
    self::assertStringContainsString('data-precaptaciones-modal-open="precaptaciones-precap-modal-2"', LegacyPanel::render_shortcode(['modo'=>'control']));
  }

  public function testTheCallIsRecordedForWhoeverMadeItNotForWhoRegisteredIt(): void
  {
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = 2');
    $_SESSION['scm_employee_id'] = '101';
    Module::workflow()->apply($row, ['tipo_gestion'=>'llamada','resultado_contacto'=>'contactado','merece_ticket'=>'Seguir llamando','resultado'=>'Contestó la dueña',
      'proximo_contacto'=>(new \DateTimeImmutable('+1 day'))->format('Y-m-d\TH:i')]);
    $callers = Module::history()->callers(2);
    self::assertSame('101', $callers['contact']['employee_id']);
    self::assertSame('202', $this->db->getVar('SELECT id_empleado FROM wp_jet_cct_precaptaciones WHERE _ID = 2'), 'El captador no cambia.');
    self::assertSame('101', Module::workflow()->get(2)['contacted_by'], 'Se guarda quién logró el contacto.');
    self::assertNotEmpty(Module::workflow()->get(2)['contacted_at']);
    $_SESSION['scm_employee_id'] = '202';
    Module::workflow()->apply($row, ['tipo_gestion'=>'llamada','resultado_contacto'=>'contactado','merece_ticket'=>'Seguir llamando','resultado'=>'Segunda llamada',
      'proximo_contacto'=>(new \DateTimeImmutable('+2 day'))->format('Y-m-d\TH:i')]);
    self::assertSame('101', Module::workflow()->get(2)['contacted_by'], 'El primer contacto no se reemplaza.');
    Module::workflow()->converted($row, 99);
    self::assertSame('202', Module::workflow()->get(2)['converted_by']);
    $_SESSION['scm_employee_id'] = '101';
    $_SESSION['scm_user_cargo'] = '13';
    $html = LegacyPanel::render_shortcode(['modo'=>'control']);
    self::assertStringContainsString('Contactó: Funcionario de prueba', $html);
    self::assertMatchesRegularExpression('/Contactado por.*?Funcionario de prueba/s', $html);
  }

  public function testExistingContactsAreFilledFromTheCallHistory(): void
  {
    $this->db->insert(Module::workflow()->table(), ['precaptacion_id'=>2,'responsible_id'=>'202','status'=>'seguimiento','cycle'=>1,'attempts'=>2,'unanswered'=>0,'updated_at'=>'2026-03-01 10:00:00']);
    foreach ([['101','no_contesto','2026-03-01 09:00:00'],['0303','contactado','2026-03-02 09:00:00'],['202','contactado','2026-03-03 09:00:00']] as [$who, $outcome, $at]) {
      $this->db->insert(Module::history()->table(), ['precaptacion_id'=>2,'employee_id'=>$who,'outcome'=>$outcome,'state'=>$outcome,'merit'=>'','reason'=>'','result'=>'','recorded_at'=>$at,'event_type'=>'llamada']);
    }
    Module::workflow()->backfillContacts();
    $process = $this->db->getRow('SELECT contacted_by, contacted_at FROM ' . Module::workflow()->table() . ' WHERE precaptacion_id = 2');
    self::assertSame(['contacted_by'=>'0303','contacted_at'=>'2026-03-02 09:00:00'], $process, 'El primer contacto del historial, con el id exacto.');
  }

  public function testTheSameDataIsWrittenToTheJetEngineFieldsWhenTheyExist(): void
  {
    // Antes de crear los campos: queda solo en el proceso.
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = 2');
    Module::workflow()->apply($row, ['tipo_gestion'=>'llamada','resultado_contacto'=>'contactado','merece_ticket'=>'Seguir llamando','resultado'=>'Contestó',
      'proximo_contacto'=>(new \DateTimeImmutable('+1 day'))->format('Y-m-d\TH:i')]);
    foreach (Workflow::JET_FIELDS as $column) $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_precaptaciones ADD COLUMN ' . $column . ' TEXT');
    Module::init($this->db, new Settings($this->db), new Csrf('fixture-secret'), []);
    self::assertSame(1, Module::workflow()->syncJetFields(), 'Lo que ya sabía el proceso se completa en JetEngine.');
    $jet = $this->db->getRow('SELECT contactado_por, fecha_contactado FROM wp_jet_cct_precaptaciones WHERE _ID = 2');
    self::assertSame('101', $jet['contactado_por']);
    self::assertMatchesRegularExpression('/^\d{10}$/', $jet['fecha_contactado'], 'La fecha va como marca de tiempo, igual que fecha.');
    self::assertSame(0, Module::workflow()->syncJetFields());
    Module::workflow()->converted($this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = 2'), 99);
    self::assertSame('101', $this->db->getVar('SELECT tarea_creada_por FROM wp_jet_cct_precaptaciones WHERE _ID = 2'));
    self::assertSame('202', $this->db->getVar('SELECT id_empleado FROM wp_jet_cct_precaptaciones WHERE _ID = 2'), 'El captador no cambia.');
  }

  public function testClosingWithOtherSavesTheWrittenReasonAndAddsItToTheList(): void
  {
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = 1');
    $input = ['tipo_gestion'=>'llamada','resultado_contacto'=>'contactado','merece_ticket'=>'No','resultado'=>'Hablamos con el propietario','motivo_cierre'=>'Otro','motivo_otro'=>''];
    try { Module::workflow()->apply($row, $input); self::fail('Con Otro hay que escribir el motivo.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('escribe cuál es el motivo', $exception->getMessage()); }
    Module::workflow()->apply($row, ['motivo_otro'=>'  ya VENDIÓ   el inmueble. '] + $input);
    self::assertSame('Ya vendió el inmueble', Module::workflow()->get(1)['closure_reason']);
    self::assertContains('Ya vendió el inmueble', \SCM\Precaptacion\Workflow::reasons(), 'Queda para elegirlo la próxima vez.');
    self::assertSame('Otro', \SCM\Precaptacion\Workflow::reasons()[count(\SCM\Precaptacion\Workflow::reasons()) - 1]);
  }
  public function testEditResultAsksInOrderAndHasNoSeparateReasonList(): void
  {
    $this->db->update('wp_jet_cct_precaptaciones', ['id_ticket_asignado'=>'0','razones'=>'No contestó'], ['_ID'=>1]);
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    $form = substr($html, (int) strpos($html, 'id="precaptaciones-precap-modal-1"'));
    $form = substr($form, 0, (int) strpos($form, '</form>'));
    self::assertStringContainsString('¿Qué hiciste?', $form);
    self::assertStringContainsString('name="tipo_gestion" value="llamada" required checked', $form);
    self::assertLessThan(strpos($form, '¿Qué sigue?'), strpos($form, '¿Contestó?'), 'Primero si contestó, después qué sigue.');
    self::assertStringNotContainsString('name="razones"', $form, 'La razón sale del resultado: no hay una lista aparte que lo contradiga.');
    self::assertStringContainsString('data-precap-step="motivo"', $form);
    self::assertStringContainsString('name="resultado" rows="4" required', $form);
    self::assertStringContainsString('scm-head-icon', $form);
    self::assertStringNotContainsString('slate-', $form);
  }

  public function testTheReasonTheReportReadsFollowsTheManagementResult(): void
  {
    $closed = ['state'=>'cerrada','outcome'=>'contactado'];
    self::assertSame('No desea inmobiliaria', Workflow::reasonFor('llamada', $closed, 'No desea inmobiliaria', 'No contestó'));
    self::assertSame('Sin contacto: 3 intentos agotados', Workflow::reasonFor('llamada', ['state'=>'cerrada','outcome'=>'no_contesto'], Workflow::REASONS[0], ''));
    self::assertSame('No contestó', Workflow::reasonFor('llamada', ['state'=>'no_contesto','outcome'=>'no_contesto'], null, 'En proceso'));
    self::assertSame('En proceso', Workflow::reasonFor('llamada', ['state'=>'seguimiento','outcome'=>'contactado'], null, 'No contestó'), 'Contestó: ya no puede decir «No contestó».');
    self::assertSame('En proceso', Workflow::reasonFor('llamada', ['state'=>'pendiente_tarea','outcome'=>'contactado'], null, ''));
    self::assertSame('Arrendado', Workflow::reasonFor('administrativa', ['state'=>'cerrada','outcome'=>'por_llamar'], 'Otro', 'Arrendado'), 'Corregir datos no cambia la razón.');
  }

  public function testOldReasonsAreAddedToTheSavedListBeforeOther(): void
  {
    [$list, $added] = \SCM\Commercial\CommercialTaskReasons::withMissing(['No interesado', 'Visto bueno de gerencia', 'Otro'], ['no desea INMOBILIARIA', 'Ya lo vendieron', 'No interesado', 'Otro']);
    self::assertSame(['no desea INMOBILIARIA', 'Ya lo vendieron'], $added);
    self::assertSame(['No interesado', 'Visto bueno de gerencia', 'no desea INMOBILIARIA', 'Ya lo vendieron', 'Otro'], $list);
    [$same, $none] = \SCM\Commercial\CommercialTaskReasons::withMissing($list, ['Ya lo vendieron', 'Ya lo véndieron']);
    self::assertSame([], $none);
    self::assertSame($list, $same);
    foreach (\SCM\Commercial\CommercialTaskReasons::DEFAULTS['precaptacion'] as $reason) {
      self::assertNotSame(Workflow::REASON_IN_PROGRESS, $reason, 'En proceso no es un motivo de cierre.');
    }
  }
  public function testTheTaskOfYourOwnPrecaptacionStaysYoursAndOnlyTheTeamViewChoosesForOthers(): void
  {
    // Cargo 9 sin alcance de equipo: su precaptación (responsable 101) y la tarea queda a su nombre, sin poder cambiarla.
    self::assertTrue(Module::taskAssigneeLocked(['_ID'=>1,'id_empleado'=>'101']));
    $this->db->update('wp_jet_cct_precaptaciones', ['id_ticket_asignado'=>'0'], ['_ID'=>1]);
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    $form = substr($html, (int) strpos($html, 'id="precaptaciones-precap-modal-1"'));
    $form = substr($form, 0, (int) strpos($form, '</form>'));
    self::assertStringContainsString('<input type="hidden" name="id_empleado_2" value="101">', $form);
    self::assertStringNotContainsString('<select class="precaptaciones__control" name="id_empleado_2">', $form);
    self::assertStringContainsString('La precaptación es tuya', $form);

    $settings = new Settings($this->db);
    $permissions = $settings->get('commercial_permissions', []);
    $permissions['9']['scope_all'] = ['precaptacion'];
    $settings->set('commercial_permissions', $permissions);
    Module::init($this->db, new Settings($this->db), new Csrf('fixture-secret'), []);
    self::assertTrue(Module::taskAssigneeLocked(['_ID'=>1,'id_empleado'=>'101']), 'Con alcance de equipo, la propia también queda a su nombre.');
    self::assertFalse(Module::taskAssigneeLocked(['_ID'=>2,'id_empleado'=>'202']), 'La de otra persona se puede asignar.');
  }
  public function testTransferChangesWhoCallsButTheRecordStaysWithWhoRegisteredIt(): void
  {
    $this->db->update('wp_jet_cct_precaptaciones', ['id_ticket_asignado'=>'0'], ['_ID'=>1]);
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    self::assertStringContainsString('data-precaptaciones-modal-open="precaptaciones-traslado-modal-1"', $html);
    self::assertStringContainsString('name="action" value="precaptaciones_trasladar"', $html);
    self::assertMatchesRegularExpression('/<option value="202">Segundo consultor<\/option>/', $html, 'Se ofrecen los consultores/as que pueden gestionar precaptaciones.');
    self::assertDoesNotMatchRegularExpression('/traslado-modal-1.*<option value="101">/s', substr($html, (int) strpos($html, 'id="precaptaciones-traslado-modal-1"'), 4000), 'No se ofrece a quien ya la llama.');

    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_precaptaciones WHERE _ID = 1');
    foreach ([['202', ''], ['101', 'Es de venta'], ['999', 'Es de venta']] as [$target, $reason]) {
      try { Module::transfer($row, $target, $reason); self::fail('Trasladó sin motivo, a sí mismo o a quien no puede gestionar precaptaciones.'); }
      catch (\InvalidArgumentException $exception) { self::assertNotEmpty($exception->getMessage()); }
    }
    Module::transfer($row, '202', '  Es un inmueble   de venta ');
    self::assertSame('202', Module::workflow()->get(1)['responsible_id'], 'La llama quien la recibió.');
    self::assertSame('101', $this->db->getVar('SELECT id_empleado FROM wp_jet_cct_precaptaciones WHERE _ID = 1'), 'Sigue registrada por quien la ingresó.');
    self::assertSame('Traslado: Es un inmueble de venta', Module::history()->latest(1)['result']);

    // Quien la registró la sigue viendo (sin poder gestionarla) y ya no es un pendiente suyo.
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    self::assertStringContainsString('data-precaptaciones-row-id="1"', $html);
    self::assertStringContainsString('Trasladada · la llama Segundo consultor', $html);
    self::assertStringNotContainsString('data-precaptaciones-modal-open="precaptaciones-precap-modal-1"', $html);
    self::assertStringNotContainsString('precaptaciones-traslado-modal-1', $html);
    self::assertSame([], array_values(array_filter(LegacyPanel::pending_summary(false)['people'], static fn(array $p): bool => $p['id'] === '202')), 'En sus pendientes no aparece lo que llama otra persona.');

    $_SESSION['scm_employee_id'] = '202';
    Module::authorizeRecord($row);
    self::assertStringContainsString('data-precaptaciones-modal-open="precaptaciones-precap-modal-1"', LegacyPanel::render_shortcode(['modo'=>'mis']), 'Quien la recibió la gestiona.');

    Module::workflow()->administrative($row, 'cerrar', 'Duplicada');
    try { Module::transfer($row, '101', 'Volver'); self::fail('Trasladó una cerrada.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('abiertas', $exception->getMessage()); }
  }
  public function testSeeTaskOpensItsWindowInThePanelInsteadOfANewTab(): void
  {
    $this->db->update('wp_jet_cct_precaptaciones', ['id_ticket_asignado'=>'77'], ['_ID'=>1]);
    // El script del panel se imprime una vez por petición: otra prueba pudo imprimirlo ya.
    (new \ReflectionProperty(LegacyPanel::class, 'assets_printed'))->setValue(null, false);
    $html = LegacyPanel::render_shortcode(['modo'=>'mis']);
    self::assertMatchesRegularExpression('/<a class="precaptaciones__ticket-boton" href="[^"]+" data-precap-open-task="77"[^>]*>Ver tarea<\/a>/', $html);
    self::assertDoesNotMatchRegularExpression('/data-precap-open-task="77"[^>]*target="_blank"/', $html);
    self::assertStringNotContainsString('window.open("about:blank"', $html, 'Crear la tarea tampoco abre otra pestaña.');
    self::assertStringContainsString('openTaskInPanel(payload.data.ticket_id)', $html);
  }
}
