<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\CommercialPropertyOperationService;
use SCM\Commercial\CommercialSettingsService;
use SCM\Commercial\CommercialTaskTools;
use SCM\Commercial\Studies\CommercialStudiesNotifier;
use SCM\Commercial\Studies\CommercialStudiesRepository;
use SCM\Commercial\Studies\CommercialStudiesService;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Api\CommercialActionRouter;
use SCM\Support\HistoryLinkMap;
use SCM\Support\PublicStudyAccess;
use SCM\Support\ServicesCaseLink;
use SCM\Support\StoredFileService;
use SCM\Views\CommercialDashboardView;
use SCM\Views\CommercialStudiesView;
use SCM\Views\PublicStudyView;
use Tests\Fixtures\CommercialStudiesDatabase;

final class CommercialStudiesTest extends TestCase
{
  private Database $db;
  private array $previousSession;
  /** @var list<array{to:mixed,subject:string,html:string}> */
  private array $emails = [];
  /** @var list<array{phone:string,template:string,components:array<int,mixed>}> */
  private array $whatsapps = [];

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialStudiesDatabase.php';
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->db = CommercialStudiesDatabase::create();
    $this->login('101', '9');
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  private function login(string $employee, string $cargo): void
  {
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => (int) $employee, 'scm_employee_id' => $employee, 'scm_user_cargo' => $cargo, 'scm_user' => 'Prueba'];
  }

  private function service(?\SCM\Commercial\Mandates\MandateSignature $signature = null): CommercialStudiesService
  {
    $settings = new Settings($this->db);
    $notifier = new CommercialStudiesNotifier($this->db, $settings,
      function ($to, string $subject, string $html, array $options): void { $this->emails[] = ['to' => $to, 'subject' => $subject, 'html' => $html]; },
      function (string $phone, string $template, array $components, array $options): void { $this->whatsapps[] = ['phone' => $phone, 'template' => $template, 'components' => $components]; }
    );
    return new CommercialStudiesService(new CommercialStudiesRepository($this->db), $settings, CommercialStudiesDatabase::policy($this->db), $notifier, $signature);
  }

  /** @param array<string,mixed> $override */
  private function create(array $override = [], int $task = 700): array
  {
    return $this->service()->create($task, $override + ['aseguradora' => 'El libertador', 'num_solicitud' => '12548532', 'valor' => '$ 1.500.000', 'cliente' => 'Laura Cliente', 'email' => 'laura@example.test', 'celular' => '3001234567']);
  }

  /** Un archivo como los que guarda StoredFileService (enlace firmado de public/file.php). */
  private static function file(string $name, string $ext = 'pdf'): array
  {
    return ['nombre' => $name, 'url' => 'https://panel.test/public/file.php?n=' . substr(hash('sha256', $name), 0, 24) . '_1700000000.' . $ext . '&s=' . hash('sha256', 'firma' . $name)];
  }

  /** @return array<string,list<array{nombre:string,url:string}>> Los tres documentos de la aprobación. */
  private static function documents(): array
  {
    return ['asegurable' => [self::file('asegurable.pdf')], 'servicios' => [self::file('agua.pdf'), self::file('energia.jpg', 'jpg')], 'arrendatario' => [self::file('cedula.png', 'png')]];
  }

  /**
   * @param array<string,mixed> $override
   * @param array<string,list<array{nombre:string,url:string}>>|null $documents
   */
  private function approve(int $id, array $override = [], ?array $documents = null): array
  {
    (new Settings($this->db))->set(CommercialStudiesService::SETTING, ['responsable_entrega' => '404'], 1);
    return $this->service()->respond($id, 700, $override + [
      'estado' => 'Aprobado', 'id_inmueble' => '9001', 'ubicacion_llaves' => 'Portería', 'persona_llaves' => 'Recepción', 'contacto_llaves' => '321 699 9529',
      'fecha_posible_entrega' => '2026-12-15', 'servicios_publicos' => ['Agua', 'Gas', 'Inventado'],
    ], $documents ?? self::documents());
  }

  /** @return array<string,mixed> */
  private function row(string $table, int $id): array
  {
    return $this->db->getRow('SELECT * FROM wp_' . $table . ' WHERE _ID = ?', [$id]) ?? [];
  }

  // ── Registro en permisos, router, configuración y avisos ──

  public function testRegisteredInPermissionsRouterSettingsMenuAndInternalNotifications(): void
  {
    self::assertArrayHasKey('estudios', CommercialAccessPolicy::VIEWS);
    self::assertContains('estudios', CommercialAccessPolicy::VIEW_GROUPS['Actividades comerciales']);
    self::assertArrayHasKey('estudios', CommercialAccessPolicy::SCOPED_VIEWS);
    $groups = (new \ReflectionClassConstant(CommercialDashboardView::class, 'PERMISSION_ACTION_GROUPS'))->getValue();
    foreach (['estudio_crear', 'estudio_responder', 'estudio_desistir'] as $action) {
      self::assertArrayHasKey($action, CommercialAccessPolicy::ACTIONS);
      self::assertContains($action, array_merge(...array_values($groups)));
    }
    foreach (['commercial_study_form' => 'form', 'commercial_study_create' => 'create', 'commercial_study_update' => 'update', 'commercial_study_respond' => 'respond', 'commercial_study_properties' => 'properties', 'commercial_study_desist' => 'desist', 'commercial_study_desist_form' => 'desistForm', 'commercial_study_respond_form' => 'respondForm', 'commercial_studies_list' => 'list', 'commercial_study_view' => 'view'] as $action => $method) {
      self::assertSame($method, CommercialActionRouter::STUDY_ACTIONS[$action]);
    }
    self::assertContains('estudios', CommercialSettingsService::SECTIONS);
    foreach ([CommercialStudiesNotifier::EVENT_CREATED, CommercialStudiesNotifier::EVENT_ANSWERED, CommercialStudiesNotifier::EVENT_APPROVED, CommercialStudiesNotifier::EVENT_DESISTED] as $event) {
      self::assertContains($event, CommercialInternalNotifications::events());
    }
    self::assertTrue(CommercialTaskTools::allows(CommercialTaskTools::STUDY, 'Arriendo'));
    self::assertTrue(CommercialTaskTools::allows(CommercialTaskTools::STUDY, 'Arriendo y venta'));
    self::assertFalse(CommercialTaskTools::allows(CommercialTaskTools::STUDY, 'Venta'));

    $links = (new \ReflectionMethod(CommercialDashboardView::class, 'portfolioLinks'))->invoke(null, ['mis_tickets', 'estudios'], CommercialStudiesDatabase::policy($this->db));
    self::assertContains('Mis estudios', array_column($links, 'label'));
    self::assertSame(['portafolio' => '1'], $links[array_search('Mis estudios', array_column($links, 'label'), true)]['params']);
    self::assertSame('https://panel.test/public/estudio.php?id=', HistoryLinkMap::idButtons()['id_estudio_aseguradora']['base'], 'La cronología ya no abre la página de WordPress.');
  }

  // ── Crear ───────────────────────────────────────────

  public function testCreateSavesStudyMovesTaskAndNotifiesClientAndTeam(): void
  {
    (new Settings($this->db))->set(CommercialInternalNotifications::SETTING, ['estudio_creado' => ['303']], 1);
    $result = $this->create();
    $study = $this->row('jet_cct_estudios_aseguradoras', $result['id']);
    self::assertSame('Esperando respuesta', $study['estado']);
    self::assertSame('1500000', $study['valor']);
    self::assertSame('101', $study['id_empleado']);
    self::assertSame('101', $study['cct_author_id'], 'El autor es el id_empleado real.');
    self::assertSame('700', $study['id_ticket']);
    self::assertSame('55', $study['id_cliente']);
    self::assertSame('Finca Raíz', $study['medio'], 'El estudio hereda el medio de la tarea.');
    $task = $this->row('jet_cct_tickets', 700);
    self::assertSame('En estudio', $task['estado_comercial']);
    self::assertSame('En proceso', $task['estado']);
    self::assertSame('Pendiente', $task['estado_administrativo'], 'estado_administrativo no se toca.');
    $history = $this->db->getCol("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '700' ORDER BY _ID");
    self::assertStringContainsString('estudio #' . $result['id'], $history[0]);
    self::assertStringContainsString('estudio.php?e=', $history[0]);
    self::assertStringContainsString('"Mostrando" a "En estudio"', $history[1]);

    self::assertSame(['correo' => true, 'whatsapp' => true], $result['enviado']);
    self::assertSame('laura@example.test', $this->emails[0]['to']);
    self::assertStringContainsString('Su consultor/a asignado es', $this->emails[0]['html']);
    self::assertSame(['101@example.test', '303@example.test'], $this->emails[1]['to'], 'Quien lo hizo y Notificaciones internas.');
    $whatsapp = $this->whatsapps[0];
    self::assertSame(CommercialStudiesNotifier::TEMPLATE_CREATED, $whatsapp['template']);
    self::assertSame('+573001234567', $whatsapp['phone']);
    $values = array_column($whatsapp['components'][0]['parameters'], 'text');
    self::assertSame(['Laura Cliente', 'El libertador', (string) $result['id']], array_slice($values, 0, 3));
    self::assertSame('Consultora Uno · Correo: 101@example.test · Celular: 3000000101', $values[3]);
    self::assertSame($result['id'], PublicStudyAccess::verify($whatsapp['components'][1]['parameters'][0]['text']));
  }

  public function testCreateValidatesTopicPermissionInsurerAndDuplicates(): void
  {
    try {
      $this->create([], 702);
      self::fail('Una tarea de venta no tiene estudios.');
    } catch (\RuntimeException $exception) {
      self::assertStringContainsString('no aplica a las tareas de Venta', $exception->getMessage());
    }
    foreach ([['aseguradora' => 'Inventada'], ['num_solicitud' => ''], ['valor' => '0'], ['email' => '', 'celular' => '']] as $bad) {
      try {
        $this->create($bad);
        self::fail('Debió rechazar ' . json_encode($bad));
      } catch (\InvalidArgumentException) {
        self::assertTrue(true);
      }
    }
    $this->create();
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('ya tiene el estudio');
    $this->create();
  }

  public function testCargoWithoutActionsCannotCreate(): void
  {
    $this->login('707', '7');
    $this->expectException(\RuntimeException::class);
    $this->create();
  }

  // ── Responder ───────────────────────────────────────

  public function testPostponedKeepsTaskOpenAndRequiresMissingInfo(): void
  {
    $id = $this->create()['id'];
    try {
      $this->service()->respond($id, 700, ['estado' => 'Aplazado']);
      self::fail('Aplazado pide lo que falta.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('falta', $exception->getMessage());
    }
    $this->whatsapps = [];
    $this->service()->respond($id, 700, ['estado' => 'Aplazado', 'faltante' => 'Certificado laboral']);
    self::assertSame('Aplazado', $this->row('jet_cct_estudios_aseguradoras', $id)['estado']);
    self::assertSame('En estudio', $this->row('jet_cct_tickets', 700)['estado_comercial'], 'La tarea sigue abierta, no postergada.');
    $values = array_column($this->whatsapps[0]['components'][0]['parameters'], 'text');
    self::assertSame(CommercialStudiesNotifier::TEMPLATE_ANSWERED, $this->whatsapps[0]['template']);
    self::assertSame('Aplazado: faltan documentos', $values[3]);
    self::assertSame('Necesitamos: Certificado laboral', $values[4]);

    // Desde Aplazado se puede volver a "Esperando respuesta" cuando llegan los documentos.
    $this->service()->respond($id, 700, ['estado' => 'Esperando respuesta']);
    self::assertSame('Esperando respuesta', $this->row('jet_cct_estudios_aseguradoras', $id)['estado']);
  }

  public function testRejectedAndDesistedAskWhetherToCloseTheTask(): void
  {
    $id = $this->create()['id'];
    // Hay que decidir: cerrar la tarea o dejarla abierta para otro estudio.
    try {
      $this->service()->respond($id, 700, ['estado' => 'Rechazado', 'observacion' => 'Ingresos insuficientes']);
      self::fail('Sin decidir sobre la tarea no se responde.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('cierra la tarea', $exception->getMessage());
    }
    // El rechazo pide su motivo, de la lista (Configuración › Motivos).
    foreach (['', 'Inventado'] as $reason) {
      try {
        $this->service()->respond($id, 700, ['estado' => 'Rechazado', 'motivo_rechazo' => $reason, 'observacion' => 'Ingresos insuficientes', 'cerrar_tarea' => '0']);
        self::fail('Sin motivo de la lista no se registra el rechazo.');
      } catch (\InvalidArgumentException $exception) {
        self::assertSame('Elige el motivo del rechazo.', $exception->getMessage());
      }
    }
    // Abierta: el cliente puede hacer otro estudio (misma u otra aseguradora).
    $result = $this->service()->respond($id, 700, ['estado' => 'Rechazado', 'motivo_rechazo' => 'Ingresos insuficientes', 'observacion' => 'Puede volver a intentarlo con un codeudor', 'cerrar_tarea' => '0']);
    $task = $this->row('jet_cct_tickets', 700);
    self::assertSame(['Rechazado', 'Mostrando', 'En proceso'], [$this->row('jet_cct_estudios_aseguradoras', $id)['estado'], $task['estado_comercial'], $task['estado']]);
    self::assertSame('Ingresos insuficientes', $this->row('jet_cct_estudios_aseguradoras', $id)['motivo_rechazo'], 'El motivo queda en su columna.');
    self::assertSame('', (string) $task['motivo_cierre'], 'La tarea sigue abierta: sin motivo de cierre.');
    self::assertStringNotContainsString('Ingresos insuficientes', (string) $this->db->getVar("SELECT GROUP_CONCAT(respuesta) FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '700'"), 'El cliente no ve el motivo, solo la observación.');
    $card = CommercialStudiesView::taskPanel($this->service()->formData(700));
    self::assertStringContainsString('<dt>Motivo del rechazo</dt><dd>Ingresos insuficientes</dd>', $card);
    self::assertStringContainsString('sigue abierta', $result['message']);
    self::assertStringContainsString('sigue abierta para hacer otro estudio', (string) $this->db->getVar("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '700' ORDER BY _ID DESC LIMIT 1"));

    // Otro estudio en la misma tarea, desistido y con la tarea cerrada.
    $other = $this->create(['num_solicitud' => '999', 'aseguradora' => 'Sura'])['id'];
    self::assertSame('En estudio', $this->row('jet_cct_tickets', 700)['estado_comercial']);
    try {
      $this->service()->respond($other, 700, ['estado' => 'Desistido', 'motivo' => 'Inventado', 'cerrar_tarea' => '1']);
      self::fail('El motivo debe ser de Motivos de desistimiento.');
    } catch (\InvalidArgumentException) {
      self::assertTrue(true);
    }
    $closed = $this->service()->respond($other, 700, ['estado' => 'Desistido', 'motivo' => 'Encontró otro inmueble', 'observacion' => 'Consiguió otro', 'cerrar_tarea' => '1']);
    self::assertSame('Encontró otro inmueble · Consiguió otro', $this->row('jet_cct_estudios_aseguradoras', $other)['razon_desistido']);
    self::assertSame(['Desistido', 'Cerrado'], [$this->row('jet_cct_tickets', 700)['estado_comercial'], $this->row('jet_cct_tickets', 700)['estado']]);
    self::assertSame('Encontró otro inmueble', $this->row('jet_cct_tickets', 700)['motivo_cierre'], 'Cerrada desde el estudio desistido: la tarea lleva el motivo de desistimiento elegido.');
    self::assertStringContainsString('La tarea quedó cerrada', $closed['message']);

    // Rechazado y con la tarea cerrada.
    $third = $this->create(['num_solicitud' => '1000', 'aseguradora' => 'Sura'])['id'];
    $this->service()->respond($third, 700, ['estado' => 'Rechazado', 'motivo_rechazo' => 'Codeudor no aprobado', 'motivo_rechazo_otro' => 'se ignora', 'cerrar_tarea' => '1']);
    self::assertSame(['Rechazado', \SCM\Commercial\CommercialTaskReasons::STUDY_REJECTED_CLOSURE], [$this->row('jet_cct_tickets', 700)['estado_comercial'], $this->row('jet_cct_tickets', 700)['motivo_cierre']]);
    self::assertSame('Codeudor no aprobado', $this->row('jet_cct_estudios_aseguradoras', $third)['motivo_rechazo']);
    // Rechazado con «Otro»: el motivo escrito queda limpio en el estudio y nuevo en Motivos de rechazo de estudio.
    $fourth = $this->create(['num_solicitud' => '1001', 'aseguradora' => 'Sura'])['id'];
    $this->service()->respond($fourth, 700, ['estado' => 'Rechazado', 'motivo_rechazo' => 'Otro', 'motivo_rechazo_otro' => 'CODEUDOR  con embargos', 'cerrar_tarea' => '0']);
    self::assertSame('Codeudor con embargos', $this->row('jet_cct_estudios_aseguradoras', $fourth)['motivo_rechazo']);
    self::assertContains('Codeudor con embargos', \SCM\Commercial\CommercialTaskReasons::options(new Settings($this->db), 'rechazo_estudio'));
  }

  public function testCloseTaskQuestionOnlyForRejectedAndDesisted(): void
  {
    $this->create();
    $html = CommercialStudiesView::taskPanel($this->service()->formData(700));
    self::assertStringContainsString('<fieldset class="cst-close-task" data-cst-when="Desistido Rechazado" hidden>', $html);
    self::assertStringContainsString('name="cerrar_tarea" value="0"', $html);
    self::assertStringContainsString('name="cerrar_tarea" value="1"', $html);
    self::assertStringNotContainsString('name="cerrar_tarea" value="0" checked', $html);
  }

  public function testApprovalCreatesDeliveryCaseContractAndClosesProperty(): void
  {
    (new Settings($this->db))->set(CommercialInternalNotifications::SETTING, ['estudio_aprobado' => ['303']], 1);
    $id = $this->create()['id'];
    $result = $this->approve($id);
    self::assertGreaterThan(0, $result['caso_entrega']);
    self::assertGreaterThan(0, $result['contrato']);

    $study = $this->row('jet_cct_estudios_aseguradoras', $id);
    self::assertSame(['Aprobado', 'Por entregar', '9001', '13000'], [$study['estado'], $study['estado_contrato'], $study['id_inmueble'], $study['id_inmueble_data']]);
    self::assertSame((string) $result['caso_entrega'], $study['id_ticket_entrega']);
    self::assertSame((string) $result['contrato'], $study['id_contrato_mandato_arrendamiento']);
    self::assertSame('101', $study['id_empleado'], 'Quien responde no reemplaza a quien hizo el estudio.');
    self::assertSame('321 699 9529', $study['contacto_llaves']);

    $delivery = $this->row('jet_cct_tickets', $result['caso_entrega']);
    self::assertSame('404', $delivery['id_empleado'], 'El responsable de las entregas de Configuración.');
    self::assertSame('Entrega de inmuebles', $delivery['tema_ayuda']);
    self::assertSame('REVISION ANTES DE LA OCUPACION', $delivery['asunto']);
    self::assertSame(['Nuevo', 'Nuevo'], [$delivery['estado'], $delivery['estado_administrativo']]);
    self::assertSame('Ana Propietaria', $delivery['solicitante']);
    self::assertSame('Consultora Uno', $delivery['consultor_entrega']);
    self::assertSame((string) $result['contrato'], $delivery['id_contrato']);
    self::assertSame(PublicStudyAccess::documentsUrl($id), $delivery['anexos_entrega'], 'El caso de entrega abre los documentos del estudio.');
    self::assertSame($id, PublicStudyAccess::verifyDocuments(substr($delivery['anexos_entrega'], strpos($delivery['anexos_entrega'], '?d=') + 3)));
    $documents = CommercialStudiesService::documents($study);
    self::assertSame(['asegurable', 'servicios', 'servicios', 'arrendatario'], array_column($documents, 'tipo'));
    self::assertSame('Consultora Uno', $documents[0]['por']);
    self::assertStringContainsString('Libia Entregas', $delivery['descripcion']);

    $contract = $this->row('jet_cct_contratos_arrendamiento', $result['contrato']);
    self::assertSame(['Por entregar', 'No asignado', 'El libertador', '12548532', '700', 'Finca Raíz'], [$contract['estado'], $contract['contrato'], $contract['aseguradora'], $contract['numero_solicitud'], $contract['id_ticket_cliente'], $contract['medio']]);
    self::assertSame(serialize(['Agua', 'Gas']), $contract['servicios_publicos'], 'Solo servicios del glosario.');

    $property = $this->row('jet_cct_inmuebles', 13000);
    self::assertSame(['En proceso de cierre', (string) $id, (string) $result['contrato']], [$property['estado'], $property['id_estudio_aseguradora'], $property['id_contrato_arrendamiento']]);
    self::assertSame('En proceso de cierre', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id = 9001 AND meta_key = 'estado'"));
    self::assertSame((string) $id, $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id = 9001 AND meta_key = 'id_estudio_aseguradora'"));
    self::assertSame('Aprobado', $this->row('jet_cct_tickets', 700)['estado_comercial']);

    $subjects = array_column($this->emails, 'subject');
    self::assertNotEmpty(array_filter($subjects, static fn(string $subject): bool => str_contains($subject, 'caso de entrega #' . $result['caso_entrega'])));
    $staff = $this->emails[array_key_first(array_filter($subjects, static fn(string $subject): bool => str_contains($subject, 'caso de entrega')))]['to'];
    self::assertSame(['404@example.test', '303@example.test'], $staff);
    $approvedHtml = $this->emails[array_key_first(array_filter($subjects, static fn(string $subject): bool => str_contains($subject, 'caso de entrega')))]['html'];
    self::assertStringContainsString(ServicesCaseLink::DEFAULT_BASE . '/?scm_case=' . $result['caso_entrega'], $approvedHtml, 'El correo abre el caso de entrega en el panel inmobiliario.');
    self::assertStringContainsString('Ver caso de entrega', $approvedHtml);
    self::assertStringNotContainsString('abrir_tarea=', $approvedHtml, 'No lleva a la tarea comercial.');
    self::assertContains('ana@example.test', array_column($this->emails, 'to'), 'El propietario recibe la revisión antes de la ocupación.');

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('ya fue respondido');
    $this->approve($id);
  }

  public function testAnswerWhatsAppGoesToCreatorAndEveryStateListAndApprovalOnlyToItsList(): void
  {
    (new Settings($this->db))->set(CommercialInternalNotifications::SETTING, ['estudio_respondido' => ['202', '303'], 'estudio_aprobado' => ['707']], 1);
    $id = $this->create()['id'];
    $this->login('303', '13');
    $this->whatsapps = [];
    $result = $this->approve($id);

    $staff = array_values(array_filter($this->whatsapps, static fn(array $message): bool => $message['template'] === CommercialCallsNotifier::TEMPLATE_STAFF_MOVED));
    $phones = array_column($staff, 'phone');
    sort($phones);
    self::assertSame(['+573000000101', '+573000000202'], $phones, 'Creador y "todos los estados" por la respuesta (tarea comercial); quien respondió, nada.');
    $texts = array_map(static fn(array $message): string => implode(' | ', array_column($message['components'][0]['parameters'], 'text')), $staff);
    self::assertCount(2, array_filter($texts, static fn(string $text): bool => str_contains($text, 'Estudio #' . $id . ' con El libertador: Aprobado')));

    // La aprobación: responsable y "solo aprobados" con el caso asignado del panel inmobiliario, que abre el caso de entrega.
    $delivery = array_values(array_filter($this->whatsapps, static fn(array $message): bool => $message['template'] === CommercialStudiesNotifier::TEMPLATE_CASE_ASSIGNED));
    $phones = array_column($delivery, 'phone');
    sort($phones);
    self::assertSame(['+573000000404', '+573000000707'], $phones, 'Responsable y "solo aprobados" por la aprobación.');
    foreach ($delivery as $message) {
      $values = array_column($message['components'][0]['parameters'], 'text');
      self::assertCount(6, $values, 'Las seis variables de scm_caso_asignado_v1.');
      self::assertSame([(string) $result['caso_entrega'], 'Entrega de inmuebles', 'No asignado', 'Libia Entregas'], [$values[1], $values[3], $values[4], $values[5]]);
      self::assertStringContainsString('Revisión antes de la ocupación (estudio #' . $id . ' aprobado)', $values[2]);
      $reference = $message['components'][1]['parameters'][0]['text'];
      self::assertMatchesRegularExpression('/^' . $result['caso_entrega'] . '\.\d{10}\.funcionario\.(404|707)\.[a-f0-9]{64}$/', $reference, 'Enlace individual firmado al caso, no a la tarea.');
      [$case, $expires, , $employee, $signature] = explode('.', $reference);
      self::assertSame(hash_hmac('sha256', 'public_case_login_v1|' . $case . '|' . $expires . '|funcionario|' . $employee, SCM_APP_SECRET), $signature, 'Misma firma que PublicCaseAccess::staffReference del panel inmobiliario.');
    }

    // Otra respuesta (rechazado): solo creador y "todos los estados".
    $other = $this->create(['num_solicitud' => '999'])['id'];
    $this->whatsapps = [];
    $this->service()->respond($other, 700, ['estado' => 'Rechazado', 'motivo_rechazo' => 'Información no verificable', 'observacion' => 'No cumple', 'cerrar_tarea' => '0']);
    $phones = array_column(array_filter($this->whatsapps, static fn(array $message): bool => $message['template'] === CommercialCallsNotifier::TEMPLATE_STAFF_MOVED), 'phone');
    sort($phones);
    self::assertSame(['+573000000202'], $phones, 'El creador (303) es quien respondió; 707 solo recibe aprobados.');
  }

  public function testApprovalRejectsWrongPropertyAndMissingResponsible(): void
  {
    $id = $this->create()['id'];
    foreach (['9003' => 'solo se entregan', '9004' => 'no tiene propietario'] as $code => $message) {
      try {
        $this->approve($id, ['id_inmueble' => $code]);
        self::fail('Debió rechazar el inmueble ' . $code);
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString($message, $exception->getMessage());
      }
    }
    self::assertSame(0, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_tickets WHERE tema_ayuda = 'Entrega de inmuebles'"), 'Nada se crea si falla.');
    (new Settings($this->db))->set(CommercialStudiesService::SETTING, ['responsable_entrega' => ''], 1);
    try {
      $this->service()->respond($id, 700, ['estado' => 'Aprobado', 'id_inmueble' => '9001', 'ubicacion_llaves' => 'a', 'persona_llaves' => 'b', 'contacto_llaves' => '3001234567', 'fecha_posible_entrega' => '2026-12-15'], self::documents());
      self::fail('Sin responsable de entregas no se aprueba.');
    } catch (\RuntimeException $exception) {
      self::assertStringContainsString('Configuración', $exception->getMessage());
    }
    // Sin elegir, el responsable es quien atendió la última entrega de un estudio.
    $this->db->insert('wp_jet_cct_tickets', ['tema_ayuda' => 'Entrega de inmuebles', 'id_estudio_aseguradora' => '1', 'id_empleado' => '404']);
    self::assertSame('404', (string) ($this->service()->deliveryResponsible()['id_empleado'] ?? ''));
  }

  public function testApprovalRequiresTheThreeDocumentsAndTheColumn(): void
  {
    $id = $this->create()['id'];
    try {
      $this->approve($id, [], ['asegurable' => [self::file('a.pdf')], 'servicios' => [], 'arrendatario' => []]);
      self::fail('Sin los documentos no se aprueba.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('Recibos de servicios públicos, Documento del arrendatario', $exception->getMessage());
    }
    // Un enlace que no es un archivo del panel no se guarda como documento.
    try {
      $this->approve($id, [], ['asegurable' => [['nombre' => 'x', 'url' => 'https://otro.sitio/x.pdf']], 'servicios' => [self::file('b.pdf')], 'arrendatario' => [self::file('c.pdf')]]);
      self::fail('Solo archivos firmados del panel.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('Asegurable', $exception->getMessage());
    }
    self::assertSame('Esperando respuesta', $this->row('jet_cct_estudios_aseguradoras', $id)['estado']);
    $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_estudios_aseguradoras DROP COLUMN documentos');
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('bin/add-study-documents-field.php');
    $this->approve($id);
  }

  public function testDocumentsPageForTheDeliveryCase(): void
  {
    $id = $this->create()['id'];
    $this->approve($id);
    $data = $this->service()->documentsData($id);
    self::assertSame('#9001 · Calle 9001 apto 1', $data['inmueble']);
    $html = PublicStudyView::documents($data, 'public-study.css', '', '');
    self::assertStringContainsString('Documentos de la aprobación', $html);
    self::assertStringContainsString('Recibos de servicios públicos', $html);
    self::assertStringContainsString('cedula.png', $html);
    self::assertStringNotContainsString('Portería', $html);
    self::assertStringContainsString('name="ps-visor"', $html, 'Los documentos se ven dentro de la misma página');
    self::assertMatchesRegularExpression('#<iframe[^>]+src="[^"]*file\.php\?n=[^"]+"#', $html);
    $servicios = PublicStudyView::documents($data, 'public-study.css', '', '', 'servicios');
    self::assertMatchesRegularExpression('#<li class="is-current"><a [^>]*data-ps-doc="servicios"#', $servicios, 'Se abre en el documento pedido');
    self::assertMatchesRegularExpression('#<li class="is-current"><a [^>]*data-ps-doc="asegurable"#', PublicStudyView::documents($data, 'public-study.css', '', '', 'asegurable'));
    // Con el visor de PDF (PDF.js): celular y tablet no muestran un PDF en un iframe; el iframe solo queda sin JavaScript.
    $visor = PublicStudyView::documents($data, 'public-study.css', '', '', 'asegurable', 'docs.js', ['lib' => 'pdf.min.js', 'worker' => 'pdf.worker.min.js']);
    self::assertStringContainsString('data-ps-visor data-pdfjs="pdf.min.js" data-pdfjs-worker="pdf.worker.min.js"', $visor);
    self::assertMatchesRegularExpression('#<noscript><iframe[^>]+name="ps-visor"#', $visor, 'Sin JavaScript sigue el iframe');
    self::assertStringContainsString('data-ps-kind="image"', $visor, 'cedula.png se muestra como imagen');
    self::assertMatchesRegularExpression('#class="ps-docs-out"[^>]*>Abrir <span aria-hidden="true">↗</span></a>#', $visor, 'Botón Abrir de un toque');
    self::assertSame(0, PublicStudyAccess::verifyDocuments($id . '.' . str_repeat('a', 64)));
    self::assertSame(0, PublicStudyAccess::verifyDocuments(PublicStudyAccess::reference($id)), 'El enlace del cliente no abre los documentos.');
  }

  // ── Editar ──────────────────────────────────────────

  public function testUpdateAddsAndRemovesDocumentsOfAnApprovedStudy(): void
  {
    $id = $this->create()['id'];
    $base = ['aseguradora' => 'El libertador', 'num_solicitud' => '12548532', 'valor' => '1500000', 'cliente' => 'Laura Cliente', 'email' => 'laura@example.test', 'celular' => '3001234567'];
    try {
      $this->service()->update($id, 700, $base, ['servicios' => [self::file('gas.pdf')]]);
      self::fail('Solo un estudio aprobado tiene documentos.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('aprobado', $exception->getMessage());
    }
    $this->approve($id);
    try {
      $this->service()->update($id, 700, $base, ['asegurable' => [self::file('otro.pdf')]]);
      self::fail('El asegurable es uno solo.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('Quita el anterior', $exception->getMessage());
    }
    $result = $this->service()->update($id, 700, $base + ['quitar_documentos' => ['0', '2']], ['asegurable' => [self::file('nuevo.pdf')], 'servicios' => [self::file('gas.pdf')]]);
    self::assertStringContainsString('2 documentos nuevos y 2 documentos quitados', $result['message']);
    self::assertSame([self::file('asegurable.pdf')['url'], self::file('energia.jpg', 'jpg')['url']], $result['removed'], 'El controlador borra los archivos quitados.');
    $names = array_column(CommercialStudiesService::documents($this->row('jet_cct_estudios_aseguradoras', $id)), 'nombre');
    self::assertSame(['agua.pdf', 'cedula.png', 'nuevo.pdf', 'gas.pdf'], $names);
  }

  public function testUpdateCorrectsDataAndSyncsDeliveryCaseAndContract(): void
  {
    $id = $this->create()['id'];
    $approved = $this->approve($id);
    $result = $this->service()->update($id, 700, ['aseguradora' => 'Sura', 'num_solicitud' => 'NUEVA-1', 'valor' => '1500000', 'cliente' => 'Laura Cliente', 'email' => 'laura@example.test', 'celular' => '3001234567']);
    self::assertStringContainsString('aseguradora, número de solicitud', $result['message']);
    self::assertSame('Sura', $this->row('jet_cct_estudios_aseguradoras', $id)['aseguradora']);
    self::assertSame(['Sura', 'NUEVA-1'], [$this->row('jet_cct_contratos_arrendamiento', $approved['contrato'])['aseguradora'], $this->row('jet_cct_contratos_arrendamiento', $approved['contrato'])['numero_solicitud']]);
    self::assertSame('NUEVA-1', $this->row('jet_cct_tickets', $approved['caso_entrega'])['numero_solicitud']);
    self::assertStringContainsString('No hubo cambios', $this->service()->update($id, 700, ['aseguradora' => 'Sura', 'num_solicitud' => 'NUEVA-1', 'valor' => '1500000', 'cliente' => 'Laura Cliente', 'email' => 'laura@example.test', 'celular' => '3001234567'])['message']);
  }

  // ── Desistir ────────────────────────────────────────

  public function testDesistReplicatesClosingSheetDesist(): void
  {
    (new Settings($this->db))->set(CommercialInternalNotifications::SETTING, ['estudio_negocio_desistido' => ['303']], 1);
    $id = $this->create()['id'];
    $approved = $this->approve($id);
    $this->emails = [];
    try {
      $this->service()->desist($id, ['motivo' => 'Encontró otro inmueble']);
      self::fail('Pide confirmación.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('Confirma', $exception->getMessage());
    }
    $this->service()->desist($id, ['motivo' => 'Encontró otro inmueble', 'observacion' => 'Se fue del país', 'confirmar' => '1']);

    $contract = $this->row('jet_cct_contratos_arrendamiento', $approved['contrato']);
    self::assertSame(['Desistido', 'Encontró otro inmueble'], [$contract['estado'], $contract['razon_desistido']]);
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_historial_contrato_arrendamiento WHERE tipo_reporte = 'Contrato desistido'"));
    self::assertSame('En borrador', $this->row('jet_cct_inmuebles', 13000)['estado']);
    self::assertSame('En borrador', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id = 9001 AND meta_key = 'estado'"));
    $study = $this->row('jet_cct_estudios_aseguradoras', $id);
    self::assertSame(['Aprobado', 'Desistido'], [$study['estado'], $study['estado_contrato']]);
    $delivery = $this->row('jet_cct_tickets', $approved['caso_entrega']);
    self::assertSame(['Cerrado', 'Desistido'], [$delivery['estado'], $delivery['estado_administrativo']]);
    $task = $this->row('jet_cct_tickets', 700);
    self::assertSame(['Desistido', 'Cerrado', 'Pendiente'], [$task['estado_comercial'], $task['estado'], $task['estado_administrativo']]);
    self::assertSame('Encontró otro inmueble', $task['motivo_cierre'], 'La tarea lleva el motivo de desistimiento elegido, para las estadísticas.');
    self::assertSame(['101@example.test', '404@example.test', '202@example.test', '303@example.test'], $this->emails[0]['to'], 'Quien hizo el estudio, el responsable de la entrega, el consultor/a del inmueble y Notificaciones internas, en un solo correo.');
    $consultant = array_values(array_filter($this->whatsapps, static fn(array $message): bool => $message['template'] === CommercialPropertyOperationService::TEMPLATE_STAFF));
    self::assertCount(1, $consultant, 'El consultor/a del inmueble recibe su WhatsApp.');
    self::assertSame('+573000000202', $consultant[0]['phone']);
    $values = array_column($consultant[0]['components'][0]['parameters'], 'text');
    self::assertSame(['Consultor', '9001', 'Ana Propietaria', 'devuelto a borrador por negocio desistido'], array_slice($values, 0, 4));
    self::assertStringContainsString('Motivo: Encontró otro inmueble (Se fue del país)', $values[5]);
    self::assertSame('Negocio desistido', CommercialStudiesService::listState($study['estado'], $study['estado_contrato']));

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('ya está desistido');
    $this->service()->desist($id, ['motivo' => 'Encontró otro inmueble', 'confirmar' => '1']);
  }

  public function testDesistLeavesTheClosingSheetDesistedAndWithdrawsTheMandateInSignature(): void
  {
    $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_cierres (_ID INTEGER PRIMARY KEY, estado TEXT, id_contrato TEXT, id_estudio_aseguradora TEXT, razon_desistido TEXT, fecha_desistido TEXT, desistido_por TEXT, cct_modified TEXT)');
    $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_contrato_mandato (_ID INTEGER PRIMARY KEY, estado TEXT, id_esignatures TEXT, id_estudio_aseguradora TEXT, id_hoja_cierre TEXT, estado_hoja_cierre TEXT, cct_modified TEXT)');
    $id = $this->create()['id'];
    $this->approve($id);
    $this->db->insert('wp_jet_cct_contrato_mandato', ['_ID' => 650, 'estado' => 'Enviado', 'id_esignatures' => 'esig-650', 'id_estudio_aseguradora' => (string) $id, 'id_hoja_cierre' => '', 'estado_hoja_cierre' => 'Aprobada']);
    $this->db->insert('wp_jet_cct_cierres', ['_ID' => 442, 'estado' => 'Aprobada', 'id_contrato' => '650', 'id_estudio_aseguradora' => (string) $id]);
    // Otro negocio (otro estudio): no se toca.
    $this->db->insert('wp_jet_cct_contrato_mandato', ['_ID' => 647, 'estado' => 'Enviado', 'id_esignatures' => 'esig-647', 'id_estudio_aseguradora' => '9999', 'id_hoja_cierre' => '', 'estado_hoja_cierre' => 'Aprobada']);
    $this->db->insert('wp_jet_cct_cierres', ['_ID' => 439, 'estado' => 'Aprobada', 'id_contrato' => '647', 'id_estudio_aseguradora' => '9999']);
    $calls = [];
    $signature = new \SCM\Commercial\Mandates\MandateSignature('token', false, static function (string $method, string $path, ?array $body) use (&$calls): array {
      $calls[] = $method . ' ' . $path;
      return [];
    });

    $result = $this->service($signature)->desist($id, ['motivo' => 'El propietario desistió', 'confirmar' => '1']);

    $closing = $this->row('jet_cct_cierres', 442);
    self::assertSame(['Desistida', 'El propietario desistió', 'Consultora Uno'], [$closing['estado'], $closing['razon_desistido'], $closing['desistido_por']]);
    $mandate = $this->row('jet_cct_contrato_mandato', 650);
    self::assertSame(['No enviado', 'Desistida'], [$mandate['estado'], $mandate['estado_hoja_cierre']], 'La firma se anuló y el mandato refleja la hoja desistida.');
    self::assertSame(['POST contracts/esig-650/withdraw'], $calls, 'Solo se anula la firma del mandato de este estudio.');
    self::assertSame('Aprobada', $this->row('jet_cct_cierres', 439)['estado']);
    self::assertSame('Enviado', $this->row('jet_cct_contrato_mandato', 647)['estado']);
    self::assertStringContainsString('la hoja de cierre #442 quedó "Desistida"', $result['message']);
    self::assertStringContainsString('Se anuló la firma del mandato #650', $result['message']);
  }

  public function testDesistAlsoFindsTheClosingSheetLinkedOnlyToTheUnassignedContract(): void
  {
    $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_cierres (_ID INTEGER PRIMARY KEY, estado TEXT, id_contrato TEXT, id_estudio_aseguradora TEXT, id_contrato_arrendamiento TEXT, razon_desistido TEXT, fecha_desistido TEXT, desistido_por TEXT, cct_modified TEXT)');
    $id = $this->create()['id'];
    $this->approve($id);
    $contractId = (string) $this->row('jet_cct_estudios_aseguradoras', $id)['id_contrato_mandato_arrendamiento'];
    // Hoja abierta desde el mandato antes de la corrección: sin estudio, solo con el contrato "No asignado".
    $this->db->insert('wp_jet_cct_cierres', ['_ID' => 443, 'estado' => 'En verificacion de servicios', 'id_contrato' => '', 'id_estudio_aseguradora' => '', 'id_contrato_arrendamiento' => $contractId]);
    $this->db->insert('wp_jet_cct_cierres', ['_ID' => 444, 'estado' => 'Aprobada', 'id_contrato' => '', 'id_estudio_aseguradora' => '', 'id_contrato_arrendamiento' => '99999']);

    // Las opciones de antes (glosario «Razón de desistir» de WordPress) siguen sirviendo, y la tarea queda con ese motivo.
    $this->service()->desist($id, ['motivo' => 'No pago de valores iniciales', 'confirmar' => '1']);
    self::assertSame('No pago de valores iniciales', $this->row('jet_cct_tickets', 700)['motivo_cierre']);

    self::assertSame('Desistida', $this->row('jet_cct_cierres', 443)['estado']);
    self::assertSame('Aprobada', $this->row('jet_cct_cierres', 444)['estado'], 'La hoja de otro contrato no se toca.');
  }

  public function testDesistingWithAnotherAgencySaysWhichOneIfKnown(): void
  {
    $pdo = $this->db->pdo();
    $pdo->exec('CREATE TABLE IF NOT EXISTS wp_jet_cct_inmobiliarias (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, inmobiliaria TEXT)');
    $pdo->exec('ALTER TABLE wp_jet_cct_estudios_aseguradoras ADD COLUMN inmobiliaria_competencia TEXT');
    $pdo->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN inmobiliaria_competencia TEXT');
    $this->db->insert('wp_jet_cct_inmobiliarias', ['inmobiliaria' => 'Nueva Raíz']);
    self::assertContains('Nueva Raíz', $this->service()->formData(700)['inmobiliarias']);

    // Responder como desistido: con un motivo que lo dice, la inmobiliaria (del catálogo, sin repetirla) va al estudio y a
    // la tarea cerrada; el cliente no la ve.
    $id = $this->create()['id'];
    $this->service()->respond($id, 700, ['estado' => 'Desistido', 'motivo' => 'Otro', 'motivo_otro' => 'Arrendó con otra inmobiliaria', 'inmobiliaria' => ['nueva raiz'], 'cerrar_tarea' => '1']);
    self::assertSame('Nueva Raíz', $this->row('jet_cct_estudios_aseguradoras', $id)['inmobiliaria_competencia']);
    self::assertSame(['Arrendó con otra inmobiliaria', 'Nueva Raíz'], [$this->row('jet_cct_tickets', 700)['motivo_cierre'], $this->row('jet_cct_tickets', 700)['inmobiliaria_competencia']]);
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmobiliarias'));
    self::assertStringNotContainsString('Nueva Raíz', (string) $this->db->getVar("SELECT GROUP_CONCAT(respuesta) FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '700'"));

    // Con otro motivo no se pide ni se guarda.
    $this->db->update('wp_jet_cct_tickets', ['estado_comercial' => 'Mostrando', 'estado' => 'En proceso'], ['_ID' => 700]);
    $other = $this->create(['num_solicitud' => '999'])['id'];
    $this->service()->respond($other, 700, ['estado' => 'Desistido', 'motivo' => 'Encontró otro inmueble', 'inmobiliaria' => 'Casa Llave', 'cerrar_tarea' => '0']);
    self::assertSame('', (string) $this->row('jet_cct_estudios_aseguradoras', $other)['inmobiliaria_competencia']);
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmobiliarias'), 'No se agrega al catálogo.');

    // Desistir el negocio de un estudio aprobado: una nueva queda en el catálogo y en el historial del inmueble.
    $approved = $this->create(['num_solicitud' => '1000'])['id'];
    $this->approve($approved);
    $this->service()->desist($approved, ['motivo' => 'Otro', 'motivo_otro' => 'Vendió por otra agencia', 'inmobiliaria' => '  Casa   Llave ', 'confirmar' => '1']);
    self::assertSame('Casa Llave', $this->row('jet_cct_estudios_aseguradoras', $approved)['inmobiliaria_competencia']);
    self::assertSame('Casa Llave', $this->row('jet_cct_tickets', 700)['inmobiliaria_competencia']);
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_inmobiliarias WHERE inmobiliaria = 'Casa Llave'"));
    self::assertStringContainsString('Inmobiliaria: Casa Llave.', (string) $this->db->getVar("SELECT GROUP_CONCAT(observacion) FROM wp_jet_cct_historial_del_inmueble"));

    // El formulario la ofrece oculta hasta que el motivo la pida.
    $form = CommercialStudiesView::desistForm($approved, ['Vendió con otra inmobiliaria'], 700, '', ['Casa Llave', 'Nueva Raíz']);
    self::assertMatchesRegularExpression('/data-cst-agency data-cst-agency-pattern="[^"]+" hidden>.*name="inmobiliaria" multiple data-allow-create data-max="1"/s', $form);
    self::assertStringContainsString('<option value="Casa Llave">', $form);
    $this->create(['num_solicitud' => '1001']);
    self::assertStringContainsString('data-cst-agency', CommercialStudiesView::taskPanel($this->service()->formData(700)), 'También al responder como desistido.');
  }

  public function testDesistWarnsWhenTheSignatureCouldNotBeWithdrawn(): void
  {
    $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_contrato_mandato (_ID INTEGER PRIMARY KEY, estado TEXT, id_esignatures TEXT, id_estudio_aseguradora TEXT, id_hoja_cierre TEXT, estado_hoja_cierre TEXT, cct_modified TEXT)');
    $id = $this->create()['id'];
    $this->approve($id);
    $this->db->insert('wp_jet_cct_contrato_mandato', ['_ID' => 650, 'estado' => 'Enviado', 'id_esignatures' => 'esig-650', 'id_estudio_aseguradora' => (string) $id]);
    try {
      $this->service()->desist($id, ['motivo' => 'Otro', 'motivo_otro' => '', 'confirmar' => '1']);
      self::fail('Con Otro hay que escribir el motivo.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('escribe cuál es el motivo', $exception->getMessage());
    }
    // Con Otro, el motivo escrito queda limpio en el estudio y en la tarea, y nuevo en Motivos de desistimiento.
    $result = $this->service()->desist($id, ['motivo' => 'Otro', 'motivo_otro' => '  el FIADOR   se retiró ', 'confirmar' => '1']);
    self::assertSame('El fiador se retiró', $this->row('jet_cct_estudios_aseguradoras', $id)['razon_desistido']);
    self::assertSame('El fiador se retiró', $this->row('jet_cct_tickets', 700)['motivo_cierre']);
    self::assertContains('El fiador se retiró', \SCM\Commercial\CommercialTaskReasons::options(new Settings($this->db), 'desistimiento'));
    self::assertStringContainsString('No se pudo anular la firma del mandato #650 en eSignatures', $result['message']);
    self::assertSame('Enviado', $this->row('jet_cct_contrato_mandato', 650)['estado']);
  }

  public function testDesistedBusinessListsThePropertyUntilItIsPublishedAgain(): void
  {
    $repository = new \SCM\Commercial\CommercialPropertiesRepository($this->db);
    $codes = static fn(array $result): array => array_map(static fn(array $row): string => (string) $row['codigo'], $result['rows']);
    self::assertSame([], $codes($repository->search(['property_subtab' => 'negocio_desistido'], true)), 'Sin negocios desistidos la lista está vacía.');

    $id = $this->create()['id'];
    $this->approve($id);
    $this->service()->desist($id, ['motivo' => 'Encontró otro inmueble', 'observacion' => 'Se fue del país', 'confirmar' => '1']);

    $result = $repository->search(['property_subtab' => 'negocio_desistido'], true);
    self::assertSame(['9001'], $codes($result), 'El inmueble 9002 también está en borrador, pero no viene de un negocio desistido.');
    self::assertSame('Encontró otro inmueble · Se fue del país', $result['rows'][0]['negocio_desistido_motivo']);
    self::assertSame($id, (int) $result['rows'][0]['negocio_desistido_estudio']);
    self::assertSame(1, $repository->menuCounts(true)['inmuebles.negocio_desistido']);

    // Sin alcance de equipo: solo su consultor/a (202) lo ve.
    $_SESSION['scm_employee_id'] = '202';
    self::assertSame(['9001'], $codes($repository->search(['property_subtab' => 'negocio_desistido'], false)));
    self::assertSame(1, $repository->menuCounts(false)['inmuebles.negocio_desistido']);
    $_SESSION['scm_employee_id'] = '101';
    self::assertSame([], $codes($repository->search(['property_subtab' => 'negocio_desistido'], false)));
    self::assertSame(0, $repository->menuCounts(false)['inmuebles.negocio_desistido']);

    $cards = CommercialDashboardView::renderPropertyCards($result['rows']);
    self::assertStringContainsString('Negocio desistido', $cards);
    self::assertStringContainsString('Motivo: Encontró otro inmueble · Se fue del país', $cards);

    // Publicado de nuevo, sale de la lista.
    $this->db->update('wp_jet_cct_inmuebles', ['estado' => 'Publico'], ['codigo' => '9001']);
    self::assertSame([], $codes($repository->search(['property_subtab' => 'negocio_desistido'], true)));
  }

  public function testChangeOfPropertyReopensStudyAndContractWithNumberBlocksDesist(): void
  {
    $id = $this->create()['id'];
    $approved = $this->approve($id);
    $this->service()->desist($id, ['motivo' => 'Cambio de inmueble', 'confirmar' => '1']);
    $study = $this->row('jet_cct_estudios_aseguradoras', $id);
    self::assertSame(['Esperando respuesta', ''], [$study['estado'], $study['estado_contrato']]);
    self::assertSame('En estudio', $this->row('jet_cct_tickets', 700)['estado_comercial']);
    // Se aprueba con otro inmueble.
    $again = $this->approve($id, ['id_inmueble' => '9002']);
    self::assertNotSame($approved['caso_entrega'], $again['caso_entrega']);
    $this->db->update('wp_jet_cct_contratos_arrendamiento', ['contrato' => '1450'], ['_ID' => $again['contrato']]);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Marcar desistido');
    $this->service()->desist($id, ['motivo' => 'Encontró otro inmueble', 'confirmar' => '1']);
  }

  // ── Listado y alcance ──────────────────────────────

  public function testListingScopeStateTabsAndStudyAccess(): void
  {
    $own = $this->create()['id'];
    $this->login('202', '9');
    $other = $this->service()->create(701, ['aseguradora' => 'Sura', 'num_solicitud' => '1', 'valor' => '900000', 'cliente' => 'Pedro', 'celular' => '3009998888']);
    $listing = $this->service()->listing([]);
    self::assertSame([$other['id']], array_column($listing['rows'], 'id'), 'El cargo 9 ve solo los suyos.');
    try {
      $this->service()->studyFor($own);
      self::fail('No puede abrir el estudio de otro sin la tarea.');
    } catch (\RuntimeException) {
      self::assertTrue(true);
    }
    $this->login('303', '13');
    $team = $this->service()->listing([]);
    self::assertSame(2, $team['total']);
    self::assertSame(['Esperando respuesta' => 2], $team['estados']);
    self::assertSame(1, $this->service()->listing(['es_aseguradora' => 'Sura'])['total']);
    $mine = $this->service()->listing(['portafolio' => '1']);
    self::assertSame(0, $mine['total'], 'Mis estudios es solo lo de la persona, también para administradores.');
    self::assertTrue($mine['mine']);
    self::assertSame(0, $this->service()->listing(['es_estado' => 'Aprobado'])['total']);
    $waiting = CommercialStudiesView::results($team, CommercialStudiesDatabase::policy($this->db), true);
    self::assertStringContainsString('data-cst-respond="' . $own . '"', $waiting, 'Responder en el listado');
    $dialog = CommercialStudiesView::respondDialog($this->service()->formData(700)['studies'][0], $this->service()->formData(700), 700);
    self::assertStringContainsString('data-cst-task data-ticket-pk="700"', $dialog, 'La búsqueda de inmuebles usa la tarea del estudio');
    self::assertStringContainsString('data-cst-form="respond" novalidate', $dialog, 'El formulario sale abierto');
    self::assertStringContainsString('data-cst-dialog-close>Cancelar', $dialog);
    self::assertStringNotContainsString('Volver a la tarea', $dialog);

    // Columna Inmueble con su ficha y botón del enlace del cliente.
    $this->login('101', '9');
    $this->approve($own);
    $listing = $this->service()->listing([]);
    self::assertSame(['9001', 'Apartamento · Calle 9001 apto 1'], [$listing['rows'][0]['inmueble'], $listing['rows'][0]['inmueble_titulo']]);
    self::assertSame($own, PublicStudyAccess::verify(substr($listing['rows'][0]['enlace'], strpos($listing['rows'][0]['enlace'], '?e=') + 3)));
    $html = CommercialStudiesView::results($listing, CommercialStudiesDatabase::policy($this->db), true);
    self::assertStringContainsString('<th>Inmueble</th>', $html);
    self::assertStringNotContainsString('data-cst-respond="' . $own . '"', $html, 'Un estudio aprobado ya no se responde');
    self::assertStringContainsString('data-commercial-property-detail="9001" data-study-id="' . $own . '"', $html);
    self::assertStringContainsString('data-cst-copy="' . htmlspecialchars($listing['rows'][0]['enlace'], ENT_QUOTES), $html);
  }

  public function testPropertySheetOpensFromAStudyThePersonCanSee(): void
  {
    $own = $this->create()['id'];
    $this->approve($own);
    $controller = new \SCM\Http\Controller\CommercialApiController($this->db, new Settings($this->db), new \SCM\Core\Csrf(str_repeat('x', 40)), ['dashboard_admin_cargos' => ['13'], 'commercial_employee_cargos' => ['9', '13']]);
    $check = new \ReflectionMethod($controller, 'canOpenPropertyFromStudy');
    self::assertTrue($check->invoke($controller, ['codigo' => '9001'], $own, 0), 'Su estudio abre la ficha de su inmueble.');
    self::assertFalse($check->invoke($controller, ['codigo' => '9002'], $own, 0), 'Solo el inmueble del estudio.');
    self::assertFalse($check->invoke($controller, ['codigo' => '9001'], 0, 0));
    $this->login('202', '9');
    $controller = new \SCM\Http\Controller\CommercialApiController($this->db, new Settings($this->db), new \SCM\Core\Csrf(str_repeat('x', 40)), ['dashboard_admin_cargos' => ['13'], 'commercial_employee_cargos' => ['9', '13']]);
    self::assertFalse($check->invoke($controller, ['codigo' => '9001'], $own, 0), 'El estudio de otro no abre la ficha.');
    $this->login('303', '13');
    $controller = new \SCM\Http\Controller\CommercialApiController($this->db, new Settings($this->db), new \SCM\Core\Csrf(str_repeat('x', 40)), ['dashboard_admin_cargos' => ['13'], 'commercial_employee_cargos' => ['9', '13']]);
    self::assertTrue($check->invoke($controller, ['codigo' => '9001'], $own, 0), 'Quien ve todo el equipo en Estudios.');
  }

  // ── Vistas ──────────────────────────────────────────

  public function testPublicViewHidesInternalDataAndStaffViewShowsIt(): void
  {
    $id = $this->create()['id'];
    $approved = $this->approve($id);
    $public = $this->service()->viewData($id);
    self::assertNull($public['interno']);
    self::assertSame('Aprobado', $public['estado_label']);
    self::assertSame('15/12/2026', $public['fecha_entrega']);
    $html = PublicStudyView::render($public, 'public-study.css', '');
    self::assertStringContainsString('Su consultor/a asignado es', $html);
    self::assertStringContainsString('Construimos confianza, protegemos su patrimonio.', $html);
    self::assertStringNotContainsString('Portería', $html, 'El cliente no ve las llaves.');
    self::assertStringNotContainsString('Ana Propietaria', $html);
    $staff = PublicStudyView::render($this->service()->viewData($id, true), 'public-study.css', '');
    self::assertStringContainsString('Portería', $staff);
    self::assertStringContainsString('#' . $approved['caso_entrega'], $staff);
    self::assertStringContainsString('asegurable.pdf', $staff, 'El equipo ve los documentos.');
    self::assertStringNotContainsString('asegurable.pdf', $html, 'El cliente no ve los documentos.');
    self::assertStringContainsString('no es válido', PublicStudyView::render(null, 'x.css', '', 'Este enlace no es válido o venció.'));
    self::assertSame(0, PublicStudyAccess::verify($id . '.9999999999.' . str_repeat('a', 64)));
  }

  public function testTaskPanelShowsActionsByPermissionAndState(): void
  {
    $id = $this->create()['id'];
    (new Settings($this->db))->set(CommercialStudiesService::SETTING, ['responsable_entrega' => '404'], 1);
    $html = CommercialStudiesView::taskPanel($this->service()->formData(700));
    self::assertStringContainsString('Libia Entregas', $html, 'La respuesta dice quién recibe el caso de entrega.');
    self::assertStringContainsString('data-cst-toggle="respond-' . $id . '"', $html);
    self::assertStringContainsString('data-cst-toggle="edit-' . $id . '"', $html);
    self::assertStringNotContainsString('data-cst-toggle="desist-' . $id . '"', $html, 'Solo se desiste un estudio aprobado.');
    self::assertStringContainsString('data-cst-form="create"', $html);
    self::assertStringContainsString('name="docs_asegurable[]"', $html, 'La aprobación pide los archivos, no el enlace de Drive.');
    self::assertStringNotContainsString('link_drive', $html);
    $this->approve($id);
    $html = CommercialStudiesView::taskPanel($this->service()->formData(700));
    self::assertStringContainsString('data-cst-file=', $html, 'La tarjeta lista los documentos.');
    self::assertStringContainsString('name="quitar_documentos[]"', $html);
    self::assertStringContainsString('data-commercial-property-detail="9001" data-study-id="' . $id . '" data-ticket-pk="700"', $html);
    self::assertStringNotContainsString('data-cst-toggle="respond-' . $id . '"', $html);
    self::assertStringContainsString('data-cst-toggle="desist-' . $id . '"', $html);

    $this->login('707', '7');
    $this->expectException(\RuntimeException::class);
    $this->service()->formData(700);
  }

  public function testSettingsAcceptOnlyActiveEmployees(): void
  {
    $settings = new Settings($this->db);
    $repository = new CommercialStudiesRepository($this->db);
    CommercialStudiesService::saveSettings($settings, $repository, ['responsable_entrega' => '404'], 1);
    self::assertSame('404', CommercialStudiesService::settingsFrom($settings)['responsable_entrega']);
    $this->expectException(\InvalidArgumentException::class);
    CommercialStudiesService::saveSettings($settings, $repository, ['responsable_entrega' => '505'], 1);
  }

  public function testPropertySearchOffersTheTaskQuotesAndFilters(): void
  {
    $service = $this->service();
    $quoted = $service->searchProperties('', 700, ['origen' => 'cotizados']);
    // Primero los cotizados que se pueden entregar; el arrendado sale al final sin poder elegirse.
    self::assertSame(['9002', '9003'], array_column($quoted, 'codigo'));
    self::assertSame([true, false], array_column($quoted, 'disponible'));
    self::assertSame([true, true], array_column($quoted, 'cotizado'));
    $html = CommercialStudiesView::propertyResults($quoted, true);
    self::assertStringContainsString('data-cst-pick="9002"', $html);
    self::assertStringNotContainsString('data-cst-pick="9003"', $html);
    self::assertStringContainsString('No se puede entregar: está "Arrendado"', $html);
    self::assertStringContainsString('Cotizado', $html);

    $all = $service->searchProperties('', 700, ['origen' => 'todos']);
    self::assertEqualsCanonicalizing(['9001', '9002', '9004'], array_column($all, 'codigo'));
    self::assertSame(['9002'], array_column(array_filter($all, static fn(array $item): bool => $item['cotizado']), 'codigo'));
    self::assertSame(['9002'], array_column($service->searchProperties('', 700, ['estado' => 'En borrador']), 'codigo'));
    self::assertSame([], $service->searchProperties('', 700, ['tipo' => 'Casa']));
    self::assertSame([], $service->searchProperties('', 701, ['origen' => 'cotizados']));
    self::assertStringContainsString('Ningún inmueble cotizado', CommercialStudiesView::propertyResults([], true));

    $data = $service->formData(700);
    self::assertSame(2, $data['cotizados']);
  }

  public function testUploadTypeIsReadFromTheFileContent(): void
  {
    $dir = sys_get_temp_dir() . '/scm-mime-' . bin2hex(random_bytes(4));
    mkdir($dir);
    try {
      // PDF de factura con bytes antes de "%PDF-": finfo lo da como octet-stream, pero es un PDF.
      file_put_contents($dir . '/recibo.pdf', "\r\n\x00\x00junk%PDF-1.4\n1 0 obj\n");
      self::assertSame('application/pdf', StoredFileService::contentMime($dir . '/recibo.pdf', 'application/octet-stream'));
      file_put_contents($dir . '/foto.jpg', "\xFF\xD8\xFF\xE0rest");
      self::assertSame('image/jpeg', StoredFileService::contentMime($dir . '/foto.jpg', 'application/octet-stream'));
      self::assertSame('application/pdf', StoredFileService::contentMime($dir . '/foto.jpg', 'application/x-pdf'));
      file_put_contents($dir . '/nota.pdf', '<html>no es pdf</html>');
      self::assertSame('text/html', StoredFileService::contentMime($dir . '/nota.pdf', 'text/html'));
    } finally {
      array_map('unlink', glob($dir . '/*') ?: []);
      rmdir($dir);
    }
  }
}
