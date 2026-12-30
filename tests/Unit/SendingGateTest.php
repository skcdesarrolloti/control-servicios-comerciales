<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\Campaigns\CampaignEngine;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\CommercialSettingsService;
use SCM\Commercial\Contact\ContactBoard;
use SCM\Commercial\Contact\ContactPermissions;
use SCM\Commercial\Contact\ContactPolicy;
use SCM\Commercial\Contact\ContactRestrictions;
use SCM\Commercial\Contact\DataRequests;
use SCM\Commercial\Contact\ExcludedNumbers;
use SCM\Commercial\Contact\SendingGate;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\ContactSafeStorage;
use SCM\Views\ContactRestrictionsView;
use Tests\Fixtures\CampaignFixture;

require_once dirname(__DIR__) . '/Fixtures/CampaignFixture.php';

/** Revisión antes de enviar publicidad, autorizaciones con prueba y solicitudes de datos (fase 28). */
final class SendingGateTest extends TestCase
{
  private const MONDAY = '2026-11-09 10:00:00';
  private array $previousSession;
  private Database $db;
  private Settings $settings;
  private CommercialAccessPolicy $policy;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    [$this->db] = CampaignFixture::make();
    foreach (['propietarios' => ['documento', 'documento_juridico', 'nombre_juridico'], 'arrendatarios' => ['documento', 'documento_juridico', 'nombre_juridico'], 'codeudores' => ['documento'], 'copropiedades' => ['nit'], 'newsletter' => ['documento'], 'club_pph' => ['documento', 'indicativo']] as $table => $columns) {
      $known = array_column($this->db->pdo()->query("PRAGMA table_info(wp_jet_cct_{$table})")->fetchAll(\PDO::FETCH_ASSOC), 'name');
      foreach (array_diff($columns, $known) as $column) $this->db->pdo()->exec("ALTER TABLE wp_jet_cct_{$table} ADD COLUMN {$column} TEXT");
    }
    $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_cct_llamadas (_ID INTEGER PRIMARY KEY, cliente TEXT, celular TEXT, celular_wsp TEXT, email TEXT, cct_status TEXT)');
    $this->db->pdo()->exec('DROP TABLE IF EXISTS wp_jet_cct_confi_sistema');
    $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT)');
    $this->settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    $this->policy = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  private static function at(string $local): int
  {
    return (new \DateTimeImmutable($local, new \DateTimeZone('America/Bogota')))->getTimestamp();
  }

  /** Cada vez de cero, como en cada petición. */
  private function engine(string $now = self::MONDAY): CampaignEngine
  {
    return CampaignFixture::engine($this->db, $this->policy, $now)->withGate(new SendingGate($this->db, $this->settings));
  }

  /** @param array<string,mixed> $changes @return array<string,mixed> */
  private function campaign(array $changes = []): array
  {
    return $changes + ['name' => 'Revista', 'channel' => 'email', 'category' => 'info', 'subject' => 'Hola', 'message' => 'Novedades', 'segments' => json_encode([['type' => 'clientes', 'q' => '']]), 'batch_size' => '2', 'batch_interval_minutes' => '15', 'max_per_day' => '4'];
  }

  /** @param array<string,mixed> $changes @return array<string,int> */
  private function totals(array $changes = [], string $now = self::MONDAY): array
  {
    $engine = $this->engine($now);
    return $engine->preview($engine->spec($this->campaign($changes)))['totals'];
  }

  /** @param array<string,string> $changes */
  private function authorize(array $changes = []): string
  {
    return (new ContactPermissions($this->db))->add($changes + ['token' => bin2hex(random_bytes(16)), 'registros' => '["clientes:100"]', 'canales' => '["email","whatsapp"]', 'finalidades' => '["ofertas"]', 'prueba' => 'formulario', 'cuando' => '2026-11-01', 'texto' => 'Política 2026', 'referencia' => 'Formulario web 55'], '900', self::at(self::MONDAY));
  }

  /** @param list<string> $data @param string $listed */
  private function consult(array $data, string $listed = '', string $now = self::MONDAY): void
  {
    $excluded = new ExcludedNumbers($this->db);
    $excluded->close($excluded->open($data, '900', self::at($now))['lote'], $listed, 'Trámite 123', '900', self::at($now));
  }

  public function testTheMagazineUsesItsOwnPermission(): void
  {
    $this->authorize();
    $some = $this->totals()['rne'];
    self::assertGreaterThan(0, $some, 'Aceptó ofertas: solo falta consultar el registro.');
    self::assertSame(0, $this->totals(['category' => 'esencia'])['rne'], 'Aceptar ofertas no es aceptar la revista.');
    $this->authorize(['finalidades' => '["esencia"]', 'formato' => 'digital']);
    self::assertSame($some, $this->totals(['category' => 'esencia'])['rne']);
    $spec = $this->engine()->spec($this->campaign(['category' => 'esencia', 'channel' => 'whatsapp']));
    self::assertSame(['esencia', 'marketing'], [$spec['purpose'], $spec['category']]);
  }

  public function testNothingGoesOutWithoutAProvenPermissionAndACheckOfTheRegistry(): void
  {
    $totals = $this->totals();
    self::assertSame(0, $totals['send'], 'Los permisos de la lista, que nacen en «sí», no prueban nada.');
    self::assertGreaterThan(0, $totals['no_permission']);

    $this->authorize();
    $totals = $this->totals();
    self::assertSame([0, 2], [$totals['send'], $totals['rne']], 'Autorizó, pero falta consultar el registro (sale dos veces en la lista, con el mismo correo).');
    $engine = $this->engine();
    self::assertSame(['laura@example.test'], $engine->toConsult($engine->spec($this->campaign())));

    $this->consult(['laura@example.test']);
    self::assertSame(1, $this->totals()['send']);
    self::assertSame(0, $this->totals(['channel' => 'whatsapp', 'template_id' => '2', 'category' => 'marketing'])['send'], 'Su celular no se ha consultado.');
    self::assertSame(1, $this->totals([], '2026-12-10 10:00:00')['rne'] > 0 ? 1 : 0, 'La consulta se vence.');

    // Un aviso de servicio y los envíos sin la revisión siguen igual.
    self::assertArrayNotHasKey('rne', $this->totals(['category' => 'notif']));
    self::assertGreaterThan(0, $this->totals(['category' => 'notif'])['send']);
    $plain = CampaignFixture::engine($this->db, $this->policy, self::MONDAY);
    self::assertGreaterThan(1, $plain->preview($plain->spec($this->campaign()))['totals']['send']);
  }

  public function testWhoIsInTheRegistryNeverReceivesEvenIfTheCheckIsOld(): void
  {
    $this->authorize();
    $this->consult(['laura@example.test', '3001110000'], "correo;estado\nLAURA@example.test;Excluido;2026-11-05\n");
    self::assertSame([0, 2], [$this->totals()['send'], $this->totals()['rne_listed']]);
    self::assertSame(2, $this->totals([], '2027-03-10 10:00:00')['rne_listed']);
    self::assertSame('', (new ExcludedNumbers($this->db))->problem('+57 300 111 0000', self::at(self::MONDAY), 30));
  }

  public function testTheResultMustBeOfThatSameGroup(): void
  {
    $excluded = new ExcludedNumbers($this->db);
    $now = self::at(self::MONDAY);
    $batch = $excluded->open(['3001110000', '300 111 0000', 'laura@example.test'], '900', $now);
    self::assertSame(['3001110000', 'laura@example.test'], $batch['datos']);
    foreach ([[$batch['lote'], '3005550000', 'Trámite 1', $now], [$batch['lote'], '', '', $now], [99, '', 'Trámite 1', $now], [$batch['lote'], '', 'Trámite 1', $now + 8 * 86400]] as [$lote, $listed, $reference, $at]) {
      try { $excluded->close($lote, $listed, $reference, '900', $at); self::fail('Debió rechazarlo.'); }
      catch (\InvalidArgumentException) { self::assertSame('sin_consulta', $excluded->problem('3001110000', $now, 30)); }
    }
    self::assertSame([2, 1], array_values(array_slice($excluded->close($batch['lote'], '573001110000', 'Trámite 1', '900', $now), 0, 2)));
    $this->expectExceptionMessage('ya tiene su resultado');
    $excluded->close($batch['lote'], '', 'Trámite 1', '900', $now);
  }

  public function testAPermissionNeedsEachMediumAProofAndNoRestriction(): void
  {
    foreach ([['canales' => '[]'], ['finalidades' => '[]'], ['prueba' => ''], ['referencia' => ''], ['cuando' => '2027-01-01'], ['cuando' => '2026-02-31'], ['registros' => '["clientes:103"]']] as $wrong) {
      try { $this->authorize($wrong); self::fail('Debió rechazar ' . json_encode($wrong)); }
      catch (\InvalidArgumentException) { self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_contact_permissions')); }
    }
    $this->authorize(['prueba' => 'verbal', 'canales' => '["email"]']);
    $proofs = ContactPolicy::from($this->settings)['pruebas'];
    self::assertFalse((new ContactPermissions($this->db))->allows('laura@example.test', 'email', 'ofertas', $proofs), 'Lo dicho sin prueba no vale.');
    $this->authorize(['canales' => '["email"]']);
    $permissions = new ContactPermissions($this->db);
    self::assertTrue($permissions->allows('LAURA@example.test', 'email', 'ofertas', $proofs));
    self::assertFalse($permissions->allows('3001110000', 'whatsapp', 'ofertas', $proofs), 'Solo el medio que autorizó.');
    self::assertFalse($permissions->allows('laura@example.test', 'email', 'referidos', $proofs), 'Solo el mensaje que autorizó.');
    $permissions->void(2, 'Era de otra persona', '900', self::at(self::MONDAY));
    self::assertFalse((new ContactPermissions($this->db))->allows('laura@example.test', 'email', 'ofertas', $proofs));
    self::assertSame(3, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_contact_permissions'), 'Anular es otra fila.');

    (new ContactRestrictions($this->db))->add(['token' => bin2hex(random_bytes(16)), 'registros' => '["clientes:100"]', 'motivo' => 'no_publicidad', 'alcance' => 'todo', 'fuente' => 'llamada', 'detalle' => 'No quiere más publicidad'], '900', self::at(self::MONDAY));
    $this->expectExceptionMessage('Tiene una restricción vigente');
    $this->authorize();
  }

  public function testItStopsWhenThePersonReceivedTooMuch(): void
  {
    $this->authorize();
    $this->consult(['laura@example.test', '3001110000']);
    $queue = function (string $tag, string $sent, string $channel = 'email', string $status = 'sent', string $category = 'info'): void {
      $utc = gmdate('Y-m-d H:i:s', self::at($sent));
      $this->db->insert('skc_notification_queue', ['project_code' => 'dashboard-comercial', 'source_module' => 'commercial_campaigns', 'channel' => $channel, 'provider' => 'x', 'destination' => $channel === 'email' ? 'laura@example.test' : '573001110000', 'status' => $status, 'scheduled_at' => $utc, 'sent_at' => $status === 'sent' ? $utc : null, 'created_at' => $utc, 'updated_at' => $utc, 'payload_json' => '{}', 'meta_json' => json_encode(['gda' => ['campaign_tag' => $tag, 'categoria' => $category]])]);
    };
    $check = function (array $rows) use ($queue): string {
      $this->db->pdo()->exec('DELETE FROM skc_notification_queue');
      foreach ($rows as $row) $queue(...$row);
      return (new SendingGate($this->db, $this->settings))->problem(['celular' => '3001110000', 'correo' => 'laura@example.test'], 'laura@example.test', 'email', 'Revista', self::at(self::MONDAY));
    };
    self::assertSame('', $check([]));
    self::assertSame('frequency', $check([['Otra', '2026-11-01 10:00:00']]), 'Otra campaña hace menos de 15 días.');
    self::assertSame('', $check([['Otra', '2026-10-20 10:00:00']]));
    self::assertSame('frequency', $check([['Otra', '2026-10-20 10:00:00'], ['Más', '2026-10-15 10:00:00', 'whatsapp']]), 'Ya van dos en el mes, por cualquier medio.');
    self::assertSame('frequency', $check([['Revista', '2026-11-06 10:00:00', 'whatsapp']]), 'La misma por otro medio en la misma semana.');
    self::assertSame('', $check([['Aviso', '2026-11-08 10:00:00', 'email', 'sent', 'notif'], ['Vieja', '2026-11-08 10:00:00', 'email', 'cancelled']]), 'Ni un aviso de servicio ni uno que no salió cuentan.');
    self::assertSame('frequency', $check([['A', '2026-09-01 10:00:00', 'email', 'failed'], ['B', '2026-09-20 10:00:00', 'email', 'failed']]), 'Dos que no le llegaron.');
  }

  public function testWhatWaitsIsCheckedAgain(): void
  {
    $this->authorize();
    $this->consult(['laura@example.test']);
    $engine = $this->engine();
    self::assertSame(1, $engine->send($engine->spec($this->campaign()), '999', 'Administrador')['queued']);
    $now = self::at(self::MONDAY);
    self::assertSame(0, (new SendingGate($this->db, $this->settings))->sweep($now));
    (new ContactPermissions($this->db))->void(1, 'Se registró mal', '900', $now);
    self::assertSame(1, (new SendingGate($this->db, $this->settings))->sweep($now));
    self::assertSame(['cancelled', 'Sin autorización comprobada.'], array_values($this->db->getRow('SELECT status, last_error FROM skc_notification_queue')));

    // Los envíos que nunca pasaron por la revisión no se tocan.
    $plain = CampaignFixture::engine($this->db, $this->policy, self::MONDAY);
    $plain->send($plain->spec($this->campaign(['name' => 'Sin revisión'])), '999', 'Administrador');
    self::assertSame(0, (new SendingGate($this->db, $this->settings))->sweep($now));
  }

  public function testTheHoursOfTheLaw(): void
  {
    $next = static fn(string $at): string => CampaignEngine::workingTime(new \DateTimeImmutable($at, new \DateTimeZone('America/Bogota')))->format('Y-m-d H:i');
    self::assertSame('2026-11-09 10:20', $next('2026-11-09 10:20'));
    self::assertSame('2026-11-09 07:00', $next('2026-11-09 05:30'));
    self::assertSame('2026-11-10 07:00', $next('2026-11-09 19:00'));
    self::assertSame('2026-11-14 08:00', $next('2026-11-14 07:10'), 'Los sábados desde las 8:00.');
    self::assertSame('2026-11-17 07:00', $next('2026-11-14 15:00'), 'Sábado tarde, domingo y lunes festivo no.');
    self::assertSame('2026-12-26 08:00', $next('2026-12-25 09:00'));

    $plain = CampaignFixture::engine($this->db, $this->policy, self::MONDAY);
    $plain->send($plain->spec($this->campaign()), '999', 'Administrador');
    $zone = new \DateTimeZone('America/Bogota');
    self::assertSame(0, CampaignEngine::holdOutsideHours($this->db, new \DateTimeImmutable('2026-11-09 11:00:00', $zone)));
    self::assertGreaterThan(0, CampaignEngine::holdOutsideHours($this->db, new \DateTimeImmutable('2026-11-09 22:00:00', $zone)));
    self::assertSame(['2026-11-10 12:00:00'], array_values(array_unique(array_column($this->db->getResults('SELECT scheduled_at FROM skc_notification_queue'), 'scheduled_at'))));
    self::assertSame(0, CampaignEngine::holdOutsideHours($this->db, new \DateTimeImmutable('2026-11-09 22:05:00', $zone)), 'Repetirlo no mueve nada.');
    self::assertGreaterThan(0, CampaignEngine::holdOutsideHours($this->db, new \DateTimeImmutable('2026-11-10 18:55:00', $zone)), 'Lo que alcanzaría a salir justo después del cierre también espera.');

    // Lo atrasado conserva el ritmo de su campaña: un mensaje cada 15 minutos y no todos a las 7:00.
    $this->db->pdo()->exec('UPDATE wp_jet_cct_campaign_config SET batch_size = 1, batch_interval_minutes = 15');
    $total = (int) $this->db->getVar('SELECT COUNT(*) FROM skc_notification_queue');
    self::assertGreaterThan(1, $total);
    CampaignEngine::holdOutsideHours($this->db, new \DateTimeImmutable('2026-11-11 22:00:00', $zone));
    $times = array_column($this->db->getResults('SELECT scheduled_at FROM skc_notification_queue ORDER BY scheduled_at'), 'scheduled_at');
    self::assertCount($total, array_unique($times));
    self::assertSame(['2026-11-12 12:00:00', '2026-11-12 12:15:00'], array_slice($times, 0, 2));
  }

  public function testAWrongNumberDoesNotEvenReceiveServiceNotices(): void
  {
    require_once dirname(__DIR__, 3) . '/shared-notifications/autoload.php';
    $contacts = new ContactRestrictions($this->db);
    $contacts->add(['token' => bin2hex(random_bytes(16)), 'registros' => '["clientes:100"]', 'motivo' => 'equivocado', 'destino' => 'laura@example.test', 'fuente' => 'rebote', 'detalle' => 'El correo rebota'], '900', self::at(self::MONDAY));
    $contacts->add(['token' => bin2hex(random_bytes(16)), 'registros' => '["clientes:105"]', 'motivo' => 'no_publicidad', 'alcance' => 'todo', 'fuente' => 'llamada', 'detalle' => 'No quiere más publicidad'], '900', self::at(self::MONDAY));
    $inner = $this->createMock(\SharedNotifications\Contracts\StorageAdapterInterface::class);
    $rows = [];
    $inner->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$rows): int { $rows[] = $data; return count($rows); });
    $storage = new ContactSafeStorage($inner, $contacts);
    foreach ([['LAURA@example.test', 'email'], ['pedro@example.test', 'email'], ['573001110000', 'whatsapp']] as [$to, $channel]) $storage->insert('cola', ['destination' => $to, 'channel' => $channel, 'status' => 'pending', 'last_error' => null]);
    self::assertSame(['cancelled', 'pending', 'pending'], array_column($rows, 'status'), 'Solo el correo equivocado: ni la baja de publicidad ni su celular frenan un aviso.');
    self::assertStringContainsString('restricción 1', $rows[0]['last_error']);
    self::assertStringNotContainsString('@', $rows[0]['last_error']);

    // La tabla se crea al abrir la cola, no al encolar: en MySQL eso cerraría la transacción de quien está guardando.
    $this->db->pdo()->exec('DROP TABLE wp_scm_contact_restrictions');
    (new ContactSafeStorage($inner, new ContactRestrictions($this->db)))->ensureSchema('cola', 'intentos');
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_contact_restrictions'));

    // Si shared-notifications agrega algo a su cola, esta clase también debe tenerlo.
    self::assertSame([], array_diff(get_class_methods(\SharedNotifications\Contracts\StorageAdapterInterface::class), get_class_methods(ContactSafeStorage::class)));
  }

  /** @param list<array{0:string|list<string>,1:string,2:string}> $mails */
  private function requests(array &$mails): DataRequests
  {
    return new DataRequests($this->db, $this->settings, static function ($to, string $subject, string $html) use (&$mails): void { $mails[] = [$to, $subject, $html]; });
  }

  public function testADataRequestHasANumberADeadlineAndOneExtension(): void
  {
    $mails = [];
    $requests = $this->requests($mails);
    $this->trial(ModuleActivation::CONTACT, '900');
    $now = self::at('2026-12-28 10:00:00');
    $input = ['token' => str_repeat('b', 32), 'tipo' => 'supresion', 'registros' => '["clientes:100"]', 'recibida' => '2026-12-28', 'fuente' => 'correo', 'detalle' => 'Pidió que borremos sus datos'];
    $saved = $requests->open($input, '900', $now);
    self::assertSame('DP-2026-0001', $saved['radicado']);
    self::assertSame('DP-2026-0001', $requests->open($input, '900', $now)['radicado'], 'Un doble clic no la duplica.');
    // 15 días hábiles sin contar el 1 de enero, los domingos ni el lunes de Reyes (11 de enero).
    self::assertSame(['16/01/2027', 'en_plazo'], [$requests->listing('', $now)['filas'][0]['vence'], $requests->listing('', $now)['filas'][0]['estado']]);
    self::assertSame('08/01/2027', $requests->open(['token' => str_repeat('c', 32), 'tipo' => 'consulta', 'recibida' => '2026-12-26'] + $input, '900', $now)['radicado'] === 'DP-2026-0002' ? $requests->listing('', $now)['filas'][0]['vence'] : '', 'Una consulta, 10 días.');
    self::assertSame(2, count($mails));
    self::assertStringNotContainsString('laura', strtolower($mails[0][2]), 'El correo no lleva los datos de la persona.');

    foreach ([['motivo' => ''], ['informada' => '']] as $wrong) {
      try { $requests->extend($wrong + ['id' => '1', 'motivo' => 'Falta el archivo de contabilidad', 'informada' => '1'], '900', $now); self::fail('Debió rechazarla.'); }
      catch (\InvalidArgumentException) { self::assertFalse($requests->listing('DP-2026-0001', $now)['filas'][0]['prorrogada']); }
    }
    $requests->extend(['id' => '1', 'motivo' => 'Falta el archivo de contabilidad', 'informada' => '1'], '900', $now);
    self::assertSame('26/01/2027', $requests->listing('DP-2026-0001', $now)['filas'][0]['vence']);
    try { $requests->extend(['id' => '1', 'motivo' => 'Falta el archivo de contabilidad', 'informada' => '1'], '900', $now); self::fail('Solo una prórroga.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('una sola', $exception->getMessage()); }

    $answer = ['id' => '1', 'decision' => 'parcial', 'respuesta' => 'Se quitó de las listas; el contrato se conserva por ley', 'medio' => 'correo', 'referencia' => 'Correo del 5 de enero'];
    foreach ([['decision' => ''], ['respuesta' => 'ok'], ['medio' => ''], ['referencia' => '']] as $wrong) {
      try { $requests->answer($wrong + $answer, '900', $now); self::fail('Debió rechazarla.'); }
      catch (\InvalidArgumentException) { self::assertSame(2, $requests->listing('', $now)['abiertas']); }
    }
    $requests->answer($answer, '901', $now + 86400);
    $listing = $requests->listing('', $now + 86400);
    self::assertSame([1, 'respondida'], [$listing['abiertas'], $listing['filas'][1]['estado']]);
    $this->expectExceptionMessage('ya se respondió');
    $requests->answer($answer, '901', $now + 86400);
  }

  public function testTheReminderGoesOnceADayAndInTrialOnlyToThatPerson(): void
  {
    $mails = [];
    $requests = $this->requests($mails);
    $input = ['token' => str_repeat('d', 32), 'tipo' => 'consulta', 'registros' => '["clientes:100"]', 'recibida' => '2026-11-09', 'fuente' => 'correo', 'detalle' => 'Quiere saber qué datos tenemos'];
    $this->settings->set(ContactPolicy::SETTING, ['responsable' => '901'] + ContactPolicy::DEFAULTS, 1);
    $this->trial(ModuleActivation::CONTACT, '900');
    $requests->open($input, '900', self::at(self::MONDAY));
    self::assertSame([['ana@example.test'], 'PRUEBA · Solicitud de datos personales DP-2026-0001'], [$mails[0][0], $mails[0][1]]);
    self::assertSame(0, $requests->remind(self::at('2026-11-10 08:00:00')), 'Todavía falta.');
    // Recibida el 9: 10 días hábiles, con el 16 festivo, es el 21.
    self::assertSame(1, $requests->remind(self::at('2026-11-19 08:00:00')));
    self::assertSame(0, $requests->remind(self::at('2026-11-19 12:00:00')));
    self::assertSame(1, $requests->remind(self::at('2026-11-23 08:00:00')));
    self::assertStringContainsString('se venció el 21/11/2026', $mails[2][2]);
    $this->trial(ModuleActivation::CONTACT, '');
    self::assertSame(1, $requests->remind(self::at('2026-11-24 08:00:00')));
    self::assertSame(['otro@example.test'], $mails[3][0], 'Activo, le llega al responsable de datos.');
  }

  /** Deja el módulo en prueba con esa persona, o activo para todos si va vacía. */
  private function trial(string $module, string $employee): void
  {
    ModuleActivation::save($this->db, $this->settings, ['modulos' => [$module => ['modo' => $employee === '' ? ModuleActivation::ACTIVE : ModuleActivation::TRIAL, 'prueba' => $employee]]], '999', 1, self::at(self::MONDAY));
    self::assertSame($employee, ModuleActivation::scope($this->settings, $module));
  }

  public function testTheBoardSavesEachThingInItsPlace(): void
  {
    $board = new ContactBoard($this->db, $this->settings);
    $now = self::at(self::MONDAY);
    $base = ['registros' => '["clientes:100"]', 'fuente' => 'llamada', 'referencia' => 'tarea 1', 'detalle' => 'Lo pidió por teléfono', 'recibida' => '2026-11-09'];
    $board->save($base + ['token' => bin2hex(random_bytes(16)), 'motivo' => ContactBoard::PERMISSION, 'canales' => '["email"]', 'finalidades' => '["ofertas"]', 'prueba' => 'grabacion', 'cuando' => '2026-11-02'], '900', $now);
    $board->save($base + ['token' => bin2hex(random_bytes(16)), 'motivo' => 'datos_consulta'], '900', $now);
    self::assertNull((new ContactRestrictions($this->db))->against(['correo' => 'laura@example.test'], 'email'), 'Preguntar qué datos hay no frena nada.');
    $token = bin2hex(random_bytes(16));
    self::assertStringContainsString('DP-2026-0002', $board->save($base + ['token' => $token, 'motivo' => 'supresion'], '900', $now)['message']);
    $board->save($base + ['token' => $token, 'motivo' => 'supresion'], '900', $now);
    self::assertSame(['vigentes' => 1, 'revisar' => 0, 'autorizados' => 1, 'datos' => 2, 'quitadas' => 0], $board->listing([], $now)['conteos']);

    $html = ContactRestrictionsView::results($board->listing(['bj_estado' => 'datos'], $now), true);
    foreach (['DP-2026-0001', 'data-request-answer="1"', 'data-request-extend="1"', 'En plazo'] as $text) self::assertStringContainsString($text, $html);
    $html = ContactRestrictionsView::results($board->listing(['bj_estado' => 'autorizados'], $now), false);
    self::assertStringContainsString('Una llamada grabada', $html);
    self::assertStringNotContainsString('data-contact-void', $html);
    self::assertStringContainsString('Laura Gómez', ContactRestrictionsView::page($board->listing(['bj_estado' => 'vigentes'], $now), true));
  }

  public function testItIsWiredInTrialAndItsLimitsAreChecked(): void
  {
    self::assertTrue(SendingGate::enabled($this->settings, ModuleActivation::DEFAULT_EMPLOYEE));
    self::assertFalse(SendingGate::enabled($this->settings, '900'), 'Nace en prueba con una persona.');
    self::assertContains(DataRequests::EVENT, CommercialInternalNotifications::events());
    self::assertContains('permisos_publicidad', CommercialSettingsService::SECTIONS);
    $valid = ['pruebas' => ['escrito'], 'campanas_mes' => '3', 'dias_entre' => '10', 'dias_pausa' => '60', 'dias_rne' => '30', 'responsable' => '900'];
    foreach ([['pruebas' => []], ['pruebas' => ['escrito', 'verbal']], ['campanas_mes' => '0'], ['dias_rne' => '400'], ['dias_entre' => 'x']] as $wrong) {
      try { ContactPolicy::save($this->settings, $wrong + $valid, 1); self::fail('Debió rechazar ' . json_encode($wrong)); }
      catch (\InvalidArgumentException) { self::assertSame(ContactPolicy::DEFAULTS, ContactPolicy::from($this->settings)); }
    }
    ContactPolicy::save($this->settings, $valid, 1);
    self::assertSame([['escrito'], 3, '900'], [ContactPolicy::from($this->settings)['pruebas'], ContactPolicy::from($this->settings)['campanas_mes'], ContactPolicy::from($this->settings)['responsable']]);
  }
}
