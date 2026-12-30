<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialSignService;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialSignView;
use Tests\Fixtures\CommercialSignDatabase;

require_once dirname(__DIR__) . '/Fixtures/CommercialSignDatabase.php';
require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';

final class CommercialSignServiceTest extends TestCase
{
  private Database $db;
  private CommercialSignService $service;
  private CommercialAccessPolicy $policy;
  private array $previousSession;

  protected function setUp(): void
  {
    foreach (['SCM_BASE_URL'=>'https://example.test','SCM_UPLOAD_PATH'=>sys_get_temp_dir() . '/scm-sign-tests','SCM_APP_SECRET'=>str_repeat('x', 40),'SCM_UPLOAD_MAX_BYTES'=>10485760] as $key => $value) if (!defined($key)) define($key, $value);
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_user_id'=>1,'scm_employee_id'=>'101','scm_user_cargo'=>'9','scm_user'=>'Funcionario de prueba'];
    $this->db = CommercialSignDatabase::create();
    $this->policy = new CommercialAccessPolicy(new Settings($this->db, false, 'control_servicios_comerciales_config'), $this->db, ['11']);
    $this->service = new CommercialSignService($this->db, $this->policy, ['base_url'=>'https://example.test', 'sign_notification_emails'=>'admin@example.test']);
  }

  protected function tearDown(): void { $_SESSION = $this->previousSession; }

  private function input(array $overrides = []): array
  {
    return $overrides + ['request_id'=>str_repeat('a', 32),'tipo_aviso'=>'Nuevo','id_ticket'=>'100','id_inmueble'=>'500','barrio_id'=>'1','tipo_inmueble'=>'Casa','categoria'=>'Arriendo','aviso_senuelo'=>'No','pego_aviso'=>'Si','punto_referencia'=>'Frente al parque','cantidad'=>'2','mapa_latitud'=>'6.2','mapa_longitud'=>'-75.5','mapa_precision'=>'12'];
  }

  private function save(array $overrides = []): array { return $this->service->save($this->input($overrides), static fn(): array => ['https://example.test/evidence.jpg']); }

  public function testOptionsUseSerializedJetEngineGlossariesWithoutTheLegacyOptionsTable(): void
  {
    $this->db->pdo()->exec('DROP TABLE wp_options');
    $options = $this->service->options();
    self::assertCount(12, $options['tipo_inmueble']);
    self::assertSame(['Arriendo','Arriendo o venta','Venta'], array_column($options['categoria'], 'value'));
    self::assertSame(['Directo','Inmmobiliaria'], array_column($options['promocionado_por'], 'value'));
    self::assertContains('No quiere promocion', array_column($options['razon'], 'value'));
    $html = CommercialSignView::render($this->service, $this->policy);
    self::assertStringContainsString('value="Apartaestudio"', $html);
    self::assertStringContainsString('value="Arriendo o venta"', $html);
  }

  public function testGlossariesPreserveDifferentValuesAndLabelsForSavingAndDisplay(): void
  {
    $items = [['value'=>'Casa','label'=>'Casa residencial','is_checked'=>false], ['value'=>'0','label'=>'Sin clasificar']];
    $this->db->update('wp_jet_post_types', ['meta_fields'=>serialize($items)], ['id'=>783]);
    self::assertSame([['value'=>'Casa','label'=>'Casa residencial'],['value'=>'0','label'=>'Sin clasificar']], $this->service->options()['tipo_inmueble']);
    self::assertSame('Casa', $this->service->validate($this->input())['tipo_inmueble']);
    self::assertStringContainsString('value="Casa">Casa residencial</option>', CommercialSignView::render($this->service, $this->policy));
  }

  public function testNonGlossaryRowsAndMalformedSerializedChoicesAreIgnored(): void
  {
    $this->db->update('wp_jet_post_types', ['status'=>'post_type'], ['id'=>783]);
    $this->db->update('wp_jet_post_types', ['meta_fields'=>'invalid serialized data'], ['id'=>784]);
    $this->db->update('wp_jet_post_types', ['meta_fields'=>serialize([['value'=>['invalid']], ['value'=>'Directo','label'=>['invalid']], ['value'=>'Inmmobiliaria','label'=>'Inmobiliaria']])], ['id'=>161]);
    $options = $this->service->options();
    self::assertSame([], $options['tipo_inmueble']);
    self::assertSame([], $options['categoria']);
    self::assertSame([['value'=>'Inmmobiliaria','label'=>'Inmobiliaria']], $options['promocionado_por']);
  }

  public function testNewSignWritesTheExistingTablesAndQueuesEmailAtomically(): void
  {
    $result = $this->save(['id_empleado'=>'202','creador'=>'Impostor','fecha'=>'1','ruta'=>'999','sucursal'=>'999']);
    $sign = $this->db->getRow('SELECT * FROM wp_jet_cct_retoques');
    self::assertSame('101', $sign['id_empleado']);
    self::assertSame('Funcionario de prueba', $sign['creador']);
    self::assertSame('3', $sign['sucursal']);
    self::assertSame('1', $sign['ruta']);
    self::assertSame('2', $sign['cantidad']);
    self::assertSame('https://example.test/evidence.jpg', $sign['fotos']);
    self::assertSame('Si', $this->db->getVar('SELECT presenta_aviso FROM wp_jet_cct_inmuebles WHERE codigo = 500'));
    self::assertSame('Si', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE meta_key = 'presenta-aviso'"));
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble'));
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket WHERE id_aviso = ?', [$result['id_aviso']]));
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM skc_notification_queue WHERE status='pending' AND source_module='commercial_signs' AND project_code='dashboard-comercial'"), 'Un solo correo con copias, firmado por el panel (dashboard-comercial).');
    self::assertSame('101', $this->db->getVar('SELECT created_by FROM wp_skc_ubicacion_inmuebles_mapa'));
    self::assertEquals(6.2, $this->db->getVar('SELECT latitud FROM wp_skc_ubicacion_inmuebles_mapa'));
    self::assertArrayNotHasKey('warning', $result);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_reportes_avisos'));
  }

  public function testRetouchUsesServerPropertyAndPaymentConfiguration(): void
  {
    $this->save(['tipo_aviso'=>'Retoque','barrio'=>'Falso','ruta'=>'999','tipo_inmueble'=>'Falso','categoria'=>'Falso','valor_transporte'=>'999999']);
    $sign = $this->db->getRow('SELECT * FROM wp_jet_cct_retoques');
    self::assertSame('El Poblado', $sign['barrio']);
    self::assertSame('Casa', $sign['tipo_inmueble']);
    self::assertSame('1', $sign['ruta']);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_reportes_avisos'), 'Quien no cobra por aviso no genera reporte de pago.');
    self::assertSame('1', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE meta_key = 'avisos'"));
    self::assertSame('Retocando', $this->db->getVar('SELECT estado_comercial FROM wp_jet_cct_tickets WHERE _ID=100'));
  }

  public function testRetouchDoesNotNeedATaskButANewSignDoes(): void
  {
    $ticketBefore = $this->db->getRow('SELECT estado, estado_comercial FROM wp_jet_cct_tickets WHERE _ID=100');
    $history = (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket');
    self::assertNull($this->service->lookup(0, '500')['ticket'], 'Sin tarea se consulta solo el inmueble.');
    $this->save(['tipo_aviso'=>'Retoque','id_ticket'=>'']);
    $sign = $this->db->getRow('SELECT * FROM wp_jet_cct_retoques');
    self::assertSame(['Retoque', '', '500'], [$sign['tipo_aviso'], (string) $sign['id_ticket'], $sign['id_inmueble']]);
    self::assertSame('', (string) $this->db->getVar("SELECT id_ticket FROM wp_jet_cct_historial_del_inmueble WHERE tipo_reporte='Retoque'"));
    self::assertSame($ticketBefore, $this->db->getRow('SELECT estado, estado_comercial FROM wp_jet_cct_tickets WHERE _ID=100'), 'No toca ninguna tarea.');
    self::assertSame($history, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket'));
    self::assertStringNotContainsString('Ver la tarea en el panel', (string) $this->db->getVar('SELECT message_html FROM skc_notification_queue ORDER BY id DESC LIMIT 1'));

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('número de tarea');
    $this->save(['request_id'=>str_repeat('c', 32),'id_ticket'=>'']);
  }

  public function testSpecialEmployeeKeepsTheOriginalPaymentRule(): void
  {
    $_SESSION['scm_employee_id'] = '2038';
    $this->db->update('wp_jet_cct_funcionarios', ['id_empleado'=>'2038'], ['_ID'=>1]);
    $this->db->update('wp_jet_cct_tickets', ['id_empleado'=>'2038'], ['_ID'=>100]);
    $this->save(['tipo_aviso'=>'Retoque']);
    self::assertEquals(3000, $this->db->getVar('SELECT valor FROM wp_jet_cct_reportes_avisos'));
    self::assertStringNotContainsString('mi-cuenta/aviso', (string) $this->db->getVar('SELECT observacion FROM wp_jet_cct_reportes_avisos'), 'Sin enlace a la página vieja.');
  }

  public function testCopiesGoToTheMarkedInternalRecipients(): void
  {
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    $service = new CommercialSignService($this->db, $this->policy, ['base_url'=>'https://example.test', 'sign_notification_emails'=>'admin@example.test'], $settings);
    $columns = array_column($this->db->getResults('PRAGMA table_info(`wp_jet_cct_funcionarios`)'), 'name');
    foreach (['nombre', 'correo', 'activo'] as $column) if (!in_array($column, $columns, true)) $this->db->pdo()->exec('ALTER TABLE `wp_jet_cct_funcionarios` ADD COLUMN `' . $column . '` TEXT');
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado'=>'555', 'nombre'=>'Coordinación', 'correo'=>'coordinacion@example.test', 'activo'=>'Si']);
    // Un solo correo: el destinatario y sus copias (CC).
    $destinations = function (): array { $all = []; foreach ($this->db->getResults('SELECT destination, payload_json FROM skc_notification_queue') as $row) { $all[] = $row['destination']; foreach ((array) (json_decode((string) $row['payload_json'], true)['cc'] ?? []) as $cc) $all[] = $cc; } sort($all); return $all; };
    // Sin nadie marcado: los correos de siempre y quien registró el aviso.
    $service->save($this->input(), static fn(): array => ['https://example.test/evidence.jpg']);
    $own = array_values(array_diff($destinations(), ['admin@example.test']));
    self::assertContains('admin@example.test', $destinations());
    self::assertCount(1, $own, 'Quien registró el aviso lo recibe siempre.');
    // Con alguien marcado en Notificaciones internas: solo los marcados (y quien lo registró).
    (new \SCM\Commercial\CommercialInternalNotifications($this->db, $settings))->save([CommercialSignService::INTERNAL_EVENT => ['555']]);
    $this->db->pdo()->exec('DELETE FROM skc_notification_queue');
    $service->save($this->input(['request_id'=>str_repeat('b', 32),'tipo_aviso'=>'Retoque']), static fn(): array => ['https://example.test/evidence.jpg']);
    self::assertEqualsCanonicalizing(array_merge(['coordinacion@example.test'], $own), $destinations());
    self::assertNotContains('admin@example.test', $destinations());
    self::assertContains('coordinacion@example.test', $destinations());
  }

  public function testWhoChargesPerSignComesFromConfiguration(): void
  {
    self::assertSame(['2038'], CommercialSignService::perSignEmployees($this->db), 'Sin configuración, el funcionario de siempre.');
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion'=>CommercialSignService::PER_SIGN_SETTING, 'valor'=>'101, 303']);
    self::assertSame(['101', '303'], CommercialSignService::perSignEmployees($this->db));
    $this->save(['tipo_aviso'=>'Retoque']);
    self::assertEquals(3000, $this->db->getVar('SELECT valor FROM wp_jet_cct_reportes_avisos'), 'El 101 cobra a valor por aviso.');
  }

  public function testNewSignTakesMissingPropertyDataFromTheTask(): void
  {
    $ticket = ['barrio'=>'Manga', 'tipo_inmueble'=>'Apartamento', 'descripcion'=>'Ofrece su inmueble para arrendar o vender: tres alcobas.'];
    self::assertSame(['codigo'=>'152917', 'barrio'=>'Manga', 'tipo_inmueble'=>'Apartamento', 'tipo_negocio'=>'Arriendo/Venta'], CommercialSignService::withTaskData(['codigo'=>'152917', 'barrio'=>'', 'tipo_inmueble'=>''], $ticket));
    self::assertSame('Venta', CommercialSignService::withTaskData([], ['descripcion'=>'Ofrece su inmueble para vender.'])['tipo_negocio']);
    // Lo del inmueble manda sobre lo de la tarea.
    self::assertSame('El Poblado', CommercialSignService::withTaskData(['barrio'=>'El Poblado'], $ticket)['barrio']);
  }

  public function testRetryDoesNotDuplicateEvidenceHistoriesCountersOrEmails(): void
  {
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion'=>CommercialSignService::PER_SIGN_SETTING, 'valor'=>'101']);
    $first = $this->save(['tipo_aviso'=>'Retoque']);
    $second = $this->service->save($this->input(['tipo_aviso'=>'Retoque']), static function (): array { throw new \LogicException('No debe guardar archivos otra vez.'); });
    self::assertSame($first['id_aviso'], $second['id_aviso']);
    foreach (['retoques','historial_del_inmueble','historial_del_ticket','reportes_avisos'] as $table) self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_' . $table));
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM skc_notification_queue'));
    self::assertSame('1', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE meta_key = 'avisos'"));
  }

  public function testWithoutThePermissionTheRetouchIsSavedButThePropertyStaysPublished(): void
  {
    $result = $this->save(['tipo_aviso'=>'Retoque','pego_aviso'=>'No','razon'=>'Arrendado','cantidad'=>'0']);
    self::assertStringContainsString('sigue publicado', $result['message']);
    self::assertSame('Publicado', $this->db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo=500'));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_despublicaciones'));
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble WHERE observacion LIKE '%como arrendado. Sigue publicado%'"));
    self::assertStringContainsString('Por despublicar', (string) $this->db->getVar('SELECT message_html FROM skc_notification_queue'));
  }

  public function testUnsuccessfulRetouchUnpublishesInTheCurrentDatabaseWithoutExternalSync(): void
  {
    // Con el permiso de despublicar (aquí, un cargo administrador).
    $_SESSION['scm_user_cargo'] = '11';
    foreach (['Arrendado'=>'Arrendado','Vendido'=>'Vendido','No quiere promocion'=>'Desistido'] as $reason => $state) {
      $result = $this->save(['request_id'=>bin2hex(random_bytes(16)),'tipo_aviso'=>'Retoque','pego_aviso'=>'No','razon'=>$reason,'cantidad'=>'0']);
      self::assertSame($state, $this->db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo=500'));
      self::assertArrayNotHasKey('portal_pending', $result);
      self::assertArrayNotHasKey('warning', $result);
      self::assertSame($state, $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=500 AND meta_key='estado'"));
    }
    self::assertSame(3, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_despublicaciones'));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_reportes_avisos'));
  }

  public function testOtherReasonDoesNotUnpublishOrGeneratePayment(): void
  {
    $result = $this->save(['tipo_aviso'=>'Retoque','pego_aviso'=>'No','razon'=>'Otra razon','cantidad'=>'0']);
    self::assertArrayNotHasKey('warning', $result);
    self::assertSame('Publicado', $this->db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo=500'));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_reportes_avisos'));
    self::assertNull($this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=500 AND meta_key='desea-aviso'"), 'No poder pegarlo no es que el propietario no quiera aviso.');
    $this->save(['request_id'=>bin2hex(random_bytes(16)),'tipo_aviso'=>'Retoque','pego_aviso'=>'No','razon'=>'No quiere promocion','cantidad'=>'0']);
    self::assertSame('No', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=500 AND meta_key='desea-aviso'"));
  }

  public function testExistingReceiptsWithRetiredSyncColumnsRemainCompatible(): void
  {
    $this->service->ensureRequestsTable();
    $this->db->pdo()->exec('ALTER TABLE wp_scm_commercial_sign_requests ADD COLUMN portal_pending INTEGER NOT NULL DEFAULT 1');
    $this->db->pdo()->exec('ALTER TABLE wp_scm_commercial_sign_requests ADD COLUMN last_error TEXT');
    $first = $this->save(['tipo_aviso'=>'Retoque','pego_aviso'=>'No','razon'=>'Arrendado','cantidad'=>'0']);
    $retry = $this->save(['tipo_aviso'=>'Retoque','pego_aviso'=>'No','razon'=>'Arrendado','cantidad'=>'0']);
    self::assertSame($first['id_aviso'], $retry['id_aviso']);
    self::assertArrayNotHasKey('warning', $retry);
    self::assertArrayNotHasKey('portal_pending', $retry);
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_retoques'));
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM skc_notification_queue'));
  }

  public function testInvalidCatalogChoicesAndMissingReasonAreRejected(): void
  {
    foreach ([['barrio_id'=>'999'], ['tipo_inmueble'=>'Falso'], ['categoria'=>'Falso'], ['tipo_aviso'=>'Retoque','pego_aviso'=>'No','razon'=>'']] as $change) {
      try { $this->save($change); self::fail('Se aceptó una selección inválida.'); } catch (\InvalidArgumentException $exception) {}
    }
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_retoques'));
  }

  public function testWrittenAgenciesAreCreatedOnceAndExistingOnesAreNotDuplicated(): void
  {
    $this->save(['promocionado_por'=>['Inmmobiliaria'],'competencia'=>['inmobiliaria  de PRUEBA','Nueva Raíz','nueva raiz',' Nueva   Raíz ']]);
    self::assertSame(['Inmobiliaria de prueba','Nueva Raíz'], unserialize((string) $this->db->getVar('SELECT competencia FROM wp_jet_cct_retoques')));
    self::assertSame(['Inmobiliaria de prueba','Nueva Raíz'], array_column($this->db->getResults('SELECT inmobiliaria FROM wp_jet_cct_inmobiliarias ORDER BY _ID'), 'inmobiliaria'));
    self::assertSame('101', $this->db->getVar("SELECT cct_author_id FROM wp_jet_cct_inmobiliarias WHERE inmobiliaria = 'Nueva Raíz'"));
    $this->save(['request_id'=>str_repeat('b', 32),'tipo_aviso'=>'Retoque','promocionado_por'=>['Inmmobiliaria'],'competencia'=>['NUEVA RAIZ']]);
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmobiliarias'));
    self::assertStringContainsString('data-allow-create', CommercialSignView::render($this->service, $this->policy));
  }

  public function testTaskHasASingleNewSignThatCanBeViewedFromTheTask(): void
  {
    $task = (array) $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 100');
    self::assertNull($this->service->taskSign($task));
    $result = $this->save();
    $sign = $this->service->taskSign($task);
    self::assertSame($result['id_aviso'], $sign['id']);
    self::assertSame('Nuevo', $sign['tipo']);
    self::assertSame(['https://example.test/evidence.jpg'], $sign['fotos']);
    self::assertStringStartsWith('https://www.google.com/maps?q=6.2', $sign['mapa']);
    // Un aviso de otra tarea no se abre desde esta.
    self::assertNull($this->service->taskSign((array) $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 200'), (int) $result['id_aviso']));
    try { $this->save(['request_id'=>str_repeat('c', 32)]); self::fail('Se aceptó un segundo aviso nuevo en la tarea.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('ya tiene su aviso nuevo', $exception->getMessage()); }
    $this->save(['request_id'=>str_repeat('d', 32),'tipo_aviso'=>'Retoque']);
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_retoques'));
    self::assertStringContainsString("'commercial_task_sign_view' => 'taskSignView'", (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Api/CommercialActionRouter.php'));
  }

  public function testPublicSignPageShowsTheSignWithoutLocationOnlyWithAValidLink(): void
  {
    $result = $this->save();
    $id = (int) $result['id_aviso'];
    $url = \SCM\Support\PublicSignAccess::url($id);
    self::assertStringStartsWith(rtrim((string) SCM_BASE_URL, '/') . '/aviso.php?a=' . $id . '.', $url);
    $reference = substr($url, strpos($url, '=') + 1);
    self::assertSame($id, \SCM\Support\PublicSignAccess::verify($reference));
    self::assertSame(0, \SCM\Support\PublicSignAccess::verify(substr($reference, 0, -1) . (str_ends_with($reference, 'a') ? 'b' : 'a')));
    self::assertSame(0, \SCM\Support\PublicSignAccess::verify(\SCM\Support\PublicSignAccess::reference($id, time() - 1)));
    self::assertSame(0, \SCM\Support\PublicTaskAccess::verify($reference), 'Un enlace de aviso no abre una tarea.');
    $this->db->update('wp_jet_cct_retoques', ['fotos'=>'https://example.test/file.php?n=a.jpg&s=1,javascript:alert(1)'], ['_ID'=>$id]);
    $data = \SCM\Http\Controller\PublicSignPageController::publicData((array) $this->db->getRow('SELECT * FROM wp_jet_cct_retoques WHERE _ID = ?', [$id]));
    self::assertSame(['https://example.test/file.php?n=a.jpg&s=1'], $data['fotos']);
    self::assertSame('2', $data['cantidad']);
    foreach (['mapa', 'ruta', 'sucursal', 'mapa_latitud'] as $hidden) self::assertArrayNotHasKey($hidden, $data);
    $html = \SCM\Views\PublicSignView::render($data, []);
    self::assertStringContainsString('Aviso nuevo #' . $id, $html);
    self::assertStringContainsString('Frente al parque', $html);
    self::assertStringContainsString('file.php?n=a.jpg&amp;s=1', $html);
    self::assertStringNotContainsString('maps', $html);
    self::assertStringContainsString('no es válido', \SCM\Views\PublicSignView::render(null, [], 'Este enlace no es válido o venció.'));
    // El correo del aviso y «Ver aviso» de la tarea llevan el enlace público.
    self::assertStringContainsString('aviso.php?a=' . $id . '.', (string) $this->db->getVar("SELECT message_html FROM skc_notification_queue WHERE channel = 'email' LIMIT 1"));
    self::assertStringStartsWith(rtrim((string) SCM_BASE_URL, '/') . '/aviso.php?a=' . $id . '.', $this->service->taskSign((array) $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 100'))['publico']);
  }

  public function testMissingGpsAndInvalidCoordinatesCannotCreateRecords(): void
  {
    foreach (['','abc','NaN','91','INF'] as $latitude) {
      try { $this->save(['mapa_latitud'=>$latitude]); self::fail('Se aceptaron coordenadas inválidas.'); }
      catch (\InvalidArgumentException $exception) { self::assertStringContainsString('GPS', $exception->getMessage()); }
    }
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_retoques'));
  }

  public function testSignIsSavedWithoutLocationAndKeepsThePropertyMap(): void
  {
    $this->db->update('wp_jet_cct_inmuebles', ['ubicacion_google_maps'=>'https://www.google.com/maps?q=1,2'], ['codigo'=>'500']);
    $this->save(['mapa_latitud'=>'','mapa_longitud'=>'','mapa_precision'=>'']);
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_retoques'));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_skc_ubicacion_inmuebles_mapa'));
    self::assertSame('https://www.google.com/maps?q=1,2', $this->db->getVar("SELECT ubicacion_google_maps FROM wp_jet_cct_inmuebles WHERE codigo = '500'"));
    self::assertStringContainsString('Ubicación actual del inmueble (opcional)', CommercialSignView::render($this->service, $this->policy));
  }

  public function testApproximateComputerLocationIsAccepted(): void
  {
    $this->save(['mapa_precision'=>'2000']);
    self::assertEquals(2000, $this->db->getVar('SELECT precision_metros FROM wp_skc_ubicacion_inmuebles_mapa'));
    self::assertStringContainsString('data-max-meters="100"', CommercialSignView::render($this->service, $this->policy));
  }

  public function testLocationAtZeroIsValid(): void
  {
    $this->save(['mapa_latitud'=>'0','mapa_longitud'=>'0','mapa_precision'=>'0']);
    self::assertSame(0.0, $this->db->getVar('SELECT latitud FROM wp_skc_ubicacion_inmuebles_mapa'));
  }

  public function testAnotherEmployeesTaskIsDeniedOnLookupAndSave(): void
  {
    $this->expectException(\RuntimeException::class);
    $this->service->lookup(200, '600');
  }

  public function testMismatchedPropertyIsDeniedEvenForTheAssignedTask(): void
  {
    $this->expectException(\InvalidArgumentException::class);
    $this->save(['id_inmueble'=>'600']);
  }

  public function testPermissionsAreRequiredOnTheServer(): void
  {
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion'=>'control_servicios_comerciales_config','valor'=>json_encode(['commercial_permissions'=>['9'=>['views'=>['inicio'],'actions'=>[]]]])]);
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    $service = new CommercialSignService($this->db, new CommercialAccessPolicy($settings, $this->db, ['11']));
    $this->expectException(\RuntimeException::class);
    $service->save($this->input(), static fn(): array => []);
  }

  public function testQueueFailureRollsBackAllLocalBusinessWrites(): void
  {
    $this->db->pdo()->exec("CREATE TRIGGER queue_failure BEFORE INSERT ON skc_notification_queue BEGIN SELECT RAISE(ABORT, 'simulated queue failure'); END");
    try { $this->save(); self::fail('La cola debía fallar.'); } catch (\PDOException $exception) { self::assertStringContainsString('simulated', $exception->getMessage()); }
    foreach (['wp_jet_cct_retoques','wp_skc_ubicacion_inmuebles_mapa','wp_postmeta','wp_jet_cct_historial_del_inmueble','wp_jet_cct_historial_del_ticket','wp_scm_commercial_sign_requests'] as $table) self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM ' . $table));
    self::assertNull($this->db->getVar('SELECT presenta_aviso FROM wp_jet_cct_inmuebles WHERE codigo=500'));
  }

  public function testFailedPhotoUploadRollsBackTheReceiptAndCanBeRetried(): void
  {
    try { $this->service->save($this->input(), static fn(): array => []); self::fail('Se aceptó un registro sin evidencia.'); } catch (\InvalidArgumentException $exception) {}
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_commercial_sign_requests'));
    self::assertGreaterThan(0, $this->save()['id_aviso']);
  }

  public function testInvalidPaymentConfigurationDoesNotSaveTheRetouch(): void
  {
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion'=>CommercialSignService::PER_SIGN_SETTING, 'valor'=>'101']);
    $this->db->update('wp_jet_cct_confi_sistema', ['valor'=>'-1'], ['funcion'=>'valor_aviso']);
    try { $this->save(['tipo_aviso'=>'Retoque']); self::fail('Se aceptó un valor por aviso negativo.'); } catch (\RuntimeException $exception) {}
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_retoques'));
  }

  public function testViewShowsTwoChoicesAndKeepsTheFormInitiallyHidden(): void
  {
    $html = CommercialSignView::render($this->service, $this->policy);
    self::assertStringContainsString('data-sign-type="Nuevo"', $html);
    self::assertStringContainsString('data-sign-type="Retoque"', $html);
    self::assertStringContainsString('data-sign-form hidden', $html);
    self::assertStringContainsString('name="mapa_latitud"', $html);
    self::assertStringContainsString('name="fotos[]"', $html);
  }
}
