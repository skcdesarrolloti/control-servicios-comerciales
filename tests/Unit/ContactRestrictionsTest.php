<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\Campaigns\CampaignEngine;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialNotificationsService;
use SCM\Commercial\Contact\ContactRestrictions;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\ContactRestrictionsView;
use Tests\Fixtures\CampaignFixture;

require_once dirname(__DIR__) . '/Fixtures/CampaignFixture.php';

/** Bajas y pausas de publicidad (fase 27): se registran una vez y valen en todas las listas. */
final class ContactRestrictionsTest extends TestCase
{
  private const NOW = 1798560000; // 29-dic-2026
  private array $previousSession;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  /** @return array{0:Database,1:CommercialAccessPolicy,2:CampaignEngine,3:ContactRestrictions} Laura está en Clientes, en Llamadas (dos veces) y en Club PPH. */
  private function boot(bool $admin = true): array
  {
    [$db, $policy, $engine] = CampaignFixture::make($admin);
    foreach (['propietarios' => ['documento', 'documento_juridico', 'nombre_juridico'], 'arrendatarios' => ['documento', 'documento_juridico', 'nombre_juridico'], 'codeudores' => ['documento'], 'copropiedades' => ['nit'], 'newsletter' => ['documento'], 'club_pph' => ['documento']] as $table => $columns) {
      foreach ($columns as $column) $db->pdo()->exec("ALTER TABLE wp_jet_cct_{$table} ADD COLUMN {$column} TEXT");
    }
    $db->pdo()->exec('CREATE TABLE wp_jet_cct_cct_llamadas (_ID INTEGER PRIMARY KEY, cliente TEXT, celular TEXT, celular_wsp TEXT, email TEXT, cct_status TEXT)');
    $db->insert('wp_jet_cct_cct_llamadas', ['_ID' => 55, 'cliente' => 'Laura Gomez', 'celular' => '+57 300 111 0000', 'email' => 'Laura@Example.test', 'cct_status' => 'publish']);
    $db->insert('wp_jet_cct_cct_llamadas', ['_ID' => 56, 'cliente' => 'Laura Gomez', 'celular' => '3001110000', 'email' => 'laura@example.test', 'cct_status' => 'publish']);
    $db->update('wp_jet_cct_club_pph', ['nombre' => 'Laura G.', 'telefono' => '3001110000', 'documento' => '1.047.123.456', 'indicativo' => '57', 'correo' => 'otra.laura@example.test'], ['_ID' => 40]);
    return [$db, $policy, $engine, new ContactRestrictions($db)];
  }

  /** @return array<string,string> */
  private function input(array $changes = []): array
  {
    return $changes + ['token' => bin2hex(random_bytes(16)), 'registros' => '["clientes:100"]', 'motivo' => 'no_publicidad', 'alcance' => 'todo', 'fuente' => 'llamada', 'referencia' => 'tarea 11640', 'detalle' => 'Dijo que no quiere más publicidad'];
  }

  /** @return array<string,mixed> */
  private function campaign(array $changes = []): array
  {
    return $changes + ['name' => 'Revista', 'channel' => 'email', 'category' => 'info', 'subject' => 'Hola', 'message' => 'Novedades', 'segments' => json_encode([['type' => 'clientes', 'q' => '']]), 'batch_size' => '2', 'batch_interval_minutes' => '15', 'max_per_day' => '4'];
  }

  public function testOneRequestCountsInEveryListWhereThePersonAppears(): void
  {
    [$db, , , $contacts] = $this->boot();
    $found = $contacts->lookup('', 'llamadas:55');
    self::assertSame(['Clientes' => 1, 'Club PPH' => 1, 'Llamadas' => 2], array_column($found['registros'], 'veces', 'lista') + [], 'La misma persona con dos llamadas sale una vez.');
    self::assertStringNotContainsString('otra.laura@', json_encode($found), 'Lo que no se buscó sale tapado.');
    self::assertStringContainsString('•••3456', json_encode($found, JSON_UNESCAPED_UNICODE));
    $contacts->add($this->input(['registros' => json_encode(array_column($found['registros'], 'ref'))]), '900', self::NOW);

    // En otra lista, con otro formato o por otro de sus datos.
    foreach ([['telefono' => '57 300-111-0000'], ['email' => 'LAURA@example.test'], ['celular' => '3990000000', 'correo' => 'otra.laura@example.test'], ['nit' => '1047123456']] as $person) {
      self::assertSame('no_publicidad', $contacts->against($person, 'whatsapp')['motivo'] ?? null, json_encode($person));
    }
    self::assertNull($contacts->against(['celular' => '3001110001'], 'whatsapp'));
    self::assertFalse($contacts->against(['celular' => '3001110000'], 'email')['todo'], 'Un aviso de servicio sí puede salir.');

    // Una llamada nueva o volver a importar a la persona no la borra, tampoco leyendo de cero.
    $db->insert('wp_jet_cct_cct_llamadas', ['_ID' => 57, 'cliente' => 'Laura', 'celular' => '3001110000', 'cct_status' => 'publish']);
    self::assertNotNull((new ContactRestrictions($db))->against(['celular' => '3001110000'], 'sms'));
    self::assertSame('No quiere publicidad', (new ContactRestrictions($db))->lookup('300 111 0000')['restricciones'][0]['texto']);
  }

  public function testAPartialRequestStopsOnlyThatChannelOrPurpose(): void
  {
    [, , , $contacts] = $this->boot();
    $contacts->add($this->input(['alcance' => 'algunos', 'canales' => '["whatsapp"]']), '900', self::NOW);
    self::assertNotNull($contacts->against(['celular' => '3001110000'], 'whatsapp'));
    self::assertNull($contacts->against(['celular' => '3001110000'], 'email'));
    self::assertSame('No quiere publicidad · solo WhatsApp', $contacts->label(['celular' => '3001110000']));
    // La segunda se suma, no reemplaza a la primera.
    $contacts->add($this->input(['alcance' => 'algunos', 'canales' => '[]', 'finalidades' => '["referidos"]']), '900', self::NOW);
    self::assertNotNull($contacts->against(['celular' => '3001110000'], 'email', 'referidos'));
    self::assertNull($contacts->against(['celular' => '3001110000'], 'email'));
    self::assertNotNull($contacts->against(['celular' => '3001110000'], 'whatsapp'));
  }

  public function testAWrongNumberOnlyRetiresThatNumber(): void
  {
    [, , , $contacts] = $this->boot();
    $contacts->add($this->input(['motivo' => 'equivocado', 'destino' => '300 111 0000', 'fuente' => 'rebote']), '900', self::NOW);
    $hit = $contacts->against(['celular' => '3001110000', 'correo' => 'laura@example.test'], 'whatsapp');
    self::assertTrue($hit['todo'], 'Ni publicidad ni avisos a un número que no es suyo.');
    self::assertNull($contacts->against(['celular' => '3001110000', 'correo' => 'laura@example.test'], 'email'), 'El correo sigue sirviendo.');
    self::assertNull($contacts->against(['celular' => '3009998877', 'correo' => 'laura@example.test'], 'whatsapp'), 'Con el número corregido, también.');
    $this->expectExceptionMessage('Elige cuál es el celular');
    $contacts->add($this->input(['motivo' => 'equivocado', 'destino' => '3005550000']), '900', self::NOW);
  }

  public function testAPauseThatEndsWaitsForAReview(): void
  {
    [, , , $contacts] = $this->boot();
    $contacts->add($this->input(['motivo' => 'sin_respuesta', 'hasta' => '2027-03-29']), '900', self::NOW);
    $later = strtotime('2027-04-10');
    self::assertSame(['vigentes' => 1, 'revisar' => 0, 'datos' => 0, 'quitadas' => 0], $contacts->listing([], self::NOW)['conteos']);
    self::assertSame(1, $contacts->listing([], $later)['conteos']['revisar']);
    self::assertNotNull($contacts->against(['celular' => '3001110000'], 'whatsapp'), 'El paso del tiempo no la quita.');
    self::assertStringContainsString('Ya se cumplió', ContactRestrictionsView::results($contacts->listing(['bj_estado' => 'revisar'], $later), true));
    foreach (['2020-01-01', '', '2099-01-01', '2027-02-31'] as $day) {
      try { $contacts->add($this->input(['motivo' => 'ahora_no', 'hasta' => $day]), '900', self::NOW); self::fail('Debió rechazar ' . $day); }
      catch (\InvalidArgumentException $exception) { self::assertStringContainsString('hasta cuándo', $exception->getMessage()); }
    }
  }

  public function testLiftingNeedsProofAndKeepsTheHistory(): void
  {
    [$db, , , $contacts] = $this->boot();
    $saved = $contacts->add($this->input(['token' => str_repeat('a', 32)]), '900', self::NOW);
    self::assertSame('Ya estaba guardado.', $contacts->add($this->input(['token' => str_repeat('a', 32)]), '900', self::NOW)['message'], 'Un doble clic no la duplica.');
    $second = $contacts->add($this->input(['motivo' => 'ahora_no', 'hasta' => '2027-02-01']), '900', self::NOW);
    $lift = ['id' => (string) $saved['id'], 'fuente' => 'whatsapp', 'referencia' => 'tarea 11700', 'detalle' => 'Pidió volver a recibir ofertas', 'autoriza' => '1'];
    foreach ([['autoriza' => ''], ['referencia' => ''], ['detalle' => 'ok'], ['fuente' => 'rebote'], ['id' => '99']] as $wrong) {
      try { $contacts->lift($wrong + $lift, '900', self::NOW + 60); self::fail('Debió rechazar ' . json_encode($wrong)); }
      catch (\InvalidArgumentException) { self::assertNotNull($contacts->against(['celular' => '3001110000'], 'email')); }
    }
    $contacts->lift($lift, '901', self::NOW + 60);
    self::assertSame('ahora_no', $contacts->against(['celular' => '3001110000'], 'email')['motivo'], 'Quitar una no quita las demás.');
    $contacts->lift(['id' => (string) $second['id'], 'autoriza' => ''] + $lift, '901', self::NOW + 90);
    self::assertNull($contacts->against(['celular' => '3001110000'], 'email'));
    self::assertSame(4, (int) $db->getVar('SELECT COUNT(*) FROM wp_scm_contact_restrictions'), 'Dos restricciones y dos filas que las quitan.');
    $gone = $contacts->listing(['bj_estado' => 'quitadas'], self::NOW + 99);
    self::assertSame(2, $gone['total']);
    self::assertStringContainsString('Otro usuario: Pidió volver a recibir ofertas (tarea 11700)', $gone['filas'][1]['quitada']);
  }

  public function testTheMassMailingSkipsThemAndWhatWasWaitingIsCancelled(): void
  {
    [$db, , $engine, $contacts] = $this->boot();
    $before = $engine->preview($engine->spec($this->campaign()))['totals']['send'];
    $engine->send($engine->spec($this->campaign()), '999', 'Administrador');
    $db->pdo()->exec("UPDATE skc_notification_queue SET status = 'sent' WHERE destination = 'pedro@example.test'");
    $result = $contacts->add($this->input(), '900', self::NOW);
    self::assertStringContainsString('canceló 1 mensaje', $result['message']);
    self::assertSame('cancelled', $db->getVar("SELECT status FROM skc_notification_queue WHERE destination = 'laura@example.test'"));
    self::assertStringNotContainsString('@', (string) $db->getVar("SELECT last_error FROM skc_notification_queue WHERE status = 'cancelled'"), 'Sin datos de la persona en el registro.');
    self::assertSame('sent', $db->getVar("SELECT status FROM skc_notification_queue WHERE destination = 'pedro@example.test'"));

    $engine = CampaignFixture::engine($db, new CommercialAccessPolicy(new Settings($db, true, 'control_servicios_comerciales_config'), $db, ['11']));
    $next = $engine->preview($engine->spec($this->campaign(['name' => 'Otra'])))['totals'];
    self::assertSame([$before - 1, 2], [$next['send'], $next['restricted']], 'Laura está dos veces en la lista, con el mismo correo.');
    self::assertSame(0, $engine->preview($engine->spec($this->campaign(['name' => 'Servicio', 'category' => 'notif'])))['totals']['restricted'], 'Un aviso de servicio sí le llega.');
    // Reintentar los fallidos no revive su mensaje.
    $db->pdo()->exec("UPDATE skc_notification_queue SET status = 'failed' WHERE destination = 'laura@example.test'");
    $engine->retryFailed('Revista');
    self::assertSame('cancelled', $db->getVar("SELECT status FROM skc_notification_queue WHERE destination = 'laura@example.test'"));
  }

  public function testNotificationsRespectThemUnlessItIsAnExpectedNotice(): void
  {
    [$db, $policy, , $contacts] = $this->boot();
    $db->update('wp_jet_cct_propietarios', ['celular' => '3001110000', 'correo' => 'laura@example.test'], ['_ID' => 10]);
    $contacts->add($this->input(), '900', self::NOW);
    $send = function (bool $service) use ($db, $policy): array {
      $notifications = (new CommercialNotificationsService($db, $policy))->asService($service);
      $notifications->prepareDelivery(bin2hex(random_bytes(16)), []);
      return $notifications->enqueue('propietarios_activos', [10], ['email', 'whatsapp'], 'Tu inmueble', 'Mensaje', 'scm_marketing_generica_texto_v1');
    };
    self::assertSame([0, 2], [$send(false)['queued'], $send(false)['filtered']]);
    $service = $send(true);
    self::assertSame([1, 1], [$service['queued'], $service['filtered']], 'El correo sale; la plantilla de WhatsApp es de Marketing.');
    self::assertSame(0, $contacts->sweepQueue(), 'El aviso de servicio no se cancela.');
    $rows = (new CommercialNotificationsService($db, $policy))->search('propietarios_activos', 'Propietario 10')['rows'];
    self::assertSame('No quiere publicidad', $rows[0]['restriccion']);
  }

  public function testClosingATaskAndTypingAPersonWhoIsInNoList(): void
  {
    [$db, , , $contacts] = $this->boot();
    $contacts->fromTask(['_ID' => 11640, 'solicitante' => 'Nadie Conocido', 'celular_solicitante' => '3107778899', 'correo_solicitante' => ''], '900', self::NOW);
    $contacts->fromTask(['_ID' => 11641, 'solicitante' => 'Nadie Conocido', 'celular_solicitante' => '3107778899'], '900', self::NOW + 5);
    self::assertSame(1, (int) $db->getVar('SELECT COUNT(*) FROM wp_scm_contact_restrictions'), 'No la repite.');
    self::assertSame('Tarea 11640', $contacts->listing([], self::NOW)['filas'][0]['referencia']);
    $contacts->add($this->input(['registros' => '[]', 'dato' => '3112223344']), '900', self::NOW);
    self::assertNotNull($contacts->against(['celular' => '3112223344'], 'sms'));
    foreach ([['registros' => '[]', 'dato' => ''], ['registros' => '["clientes:9999"]'], ['registros' => '["wp_users:1"]'], ['motivo' => 'otro'], ['fuente' => ''], ['detalle' => 'no'], ['alcance' => 'algunos', 'canales' => '[]'], ['token' => 'x']] as $wrong) {
      try { $contacts->add($this->input($wrong), '900', self::NOW); self::fail('Debió rechazar ' . json_encode($wrong)); }
      catch (\InvalidArgumentException) { self::assertSame(2, (int) $db->getVar('SELECT COUNT(*) FROM wp_scm_contact_restrictions')); }
    }
  }

  public function testItIsWiredAndOnlyForWhoHasThePermission(): void
  {
    self::assertContains(ContactRestrictions::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertNotContains('bajas', CommercialAccessPolicy::defaultSubviews('notificaciones'));
    [$db, $policy, , $contacts] = $this->boot(false);
    self::assertFalse($policy->canAct(ContactRestrictions::ACTION));
    $settings = new Settings($db, true, 'control_servicios_comerciales_config');
    self::assertTrue(ContactRestrictions::enabled($settings, ModuleActivation::DEFAULT_EMPLOYEE));
    self::assertFalse(ContactRestrictions::enabled($settings, '900'), 'Nace en prueba con una persona.');
    $contacts->add($this->input(), '900', self::NOW);
    $page = ContactRestrictionsView::page($contacts->listing([], self::NOW), false);
    self::assertStringContainsString('Laura Gómez', $page);
    self::assertStringNotContainsString('data-contact-lift', $page);
    self::assertStringNotContainsString('data-contact-manage', $page);
  }
}
