<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialOwnerRequestNotifier;
use SCM\Commercial\CommercialOwnerRequests;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Commercial\OwnerNotices\OwnerNoticeAccess;
use SCM\Commercial\OwnerNotices\OwnerNoticeMessenger;
use SCM\Commercial\OwnerNotices\OwnerNotices;
use SCM\Commercial\OwnerNotices\OwnerReportBuilder;
use SCM\Commercial\OwnerNotices\OwnerReportNotifier;
use SCM\Commercial\OwnerNotices\OwnerReportReviews;
use SCM\Commercial\OwnerNotices\OwnerReportSource;
use SCM\Commercial\OwnerNotices\OwnerUnhappyNotice;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Controller\PublicOwnerNoticePageController;
use SCM\Support\FileRateLimiter;
use SCM\Views\CommercialOwnerNoticesView;
use SCM\Views\OwnerReportView;

final class OwnerNoticesTest extends TestCase
{
  private Database $db;
  private int $now;
  /** @var list<array{to:mixed,subject:string,html:string,options:array<string,mixed>}> */
  private array $mails = [];
  /** @var list<array{phone:string,template:string,values:list<string>,button:string}> */
  private array $messages = [];
  /** @var list<list<int>> */
  private array $requested = [];
  /** Correos internos (resumen y devoluciones). @var list<array{to:mixed,subject:string,html:string,options:array<string,mixed>}> */
  private array $internal = [];
  private const NOTHING = ['por_aprobar' => 0, 'mensajes' => 0, 'recordatorios' => 0, 'revisiones' => 0];

  protected function setUp(): void
  {
    $this->now = time();
    foreach (['SCM_APP_SECRET' => 'secreto-de-prueba', 'SCM_VERSION' => 'test', 'SCM_BASE_URL' => 'https://panel.test/public'] as $name => $value) defined($name) || define($name, $value);
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    // UNIX_TIMESTAMP es de MySQL: la usa PropertyUpdateState::referenceSql.
    $pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static fn($value) => $value === null || $value === '' ? null : strtotime((string) $value), 1);
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT, estado TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, barrio TEXT, precio_arriendo TEXT, precio_venta TEXT, fecha_actualizacion INTEGER, fecha_publicacion INTEGER, cct_modified TEXT, cct_created TEXT, id_funcionario TEXT, id_propietario TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_propietarios (_ID INTEGER PRIMARY KEY, nombre TEXT, correo TEXT, celular TEXT, indicativo TEXT, bloqueo_email INTEGER, bloqueo_whatsapp INTEGER, permite_aviso_email INTEGER DEFAULT 1, permite_aviso_whatsapp INTEGER DEFAULT 1)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT DEFAULT "Si")');
    $pdo->exec('CREATE TABLE wp_jet_cct_solicitudes_actualizacion (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, fecha INTEGER, fecha_actualizacion INTEGER, propietario TEXT, mensaje TEXT, id_inmueble TEXT, estado TEXT, id_funcionario TEXT, id_propietario TEXT, tipo_solicitud TEXT, precio_solicitado TEXT, respuesta TEXT, id_empleado_atendio TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_historial_del_inmueble (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, fecha INTEGER, funcionario TEXT, id_empleado TEXT, id_inmueble TEXT, tipo_reporte TEXT, observacion TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_tickets (_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_inmueble TEXT, tema_ayuda TEXT, estado_comercial TEXT, celular_solicitante TEXT, correo_solicitante TEXT, cct_created TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_cotizacion_inmuebles (_ID INTEGER PRIMARY KEY AUTOINCREMENT, inmuebles TEXT, cct_created TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)');
    $this->db = new Database($pdo);
    foreach ([['1', 'Royner Prueba', 'prueba@example.test', '3000000001'], ['5', 'Laura Consultora', 'laura@example.test', '3001112233'], ['8', 'Pedro Consultor', 'pedro@example.test', '3004445566']] as [$id, $name, $mail, $phone]) {
      $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => $id, 'nombre' => $name, 'correo' => $mail, 'celular' => $phone]);
    }
    foreach ([[10, 'Ana Propietaria', 'ana@example.test', '3101112233'], [11, 'Beto Dueño', 'beto@example.test', '3102223344'], [12, 'Caro Sin Avisos', 'caro@example.test', '3103334455']] as [$id, $name, $mail, $phone]) {
      $this->db->insert('wp_jet_cct_propietarios', ['_ID' => $id, 'nombre' => $name, 'correo' => $mail, 'celular' => $phone]);
    }
    // Plazos por defecto: arriendo avisa a los 80 días y vence a los 90; venta, 110 y 120.
    $this->property('84016', 85, '5', '10');
    $this->property('84017', 82, '5', '10', 'Venta/Arriendo');
    $this->property('84018', 81, '5', '10');
    $this->property('90001', 40, '5', '11');
    $this->property('90002', 130, '8', '11');
    $this->property('90003', 115, '8', '11', 'Venta');
  }

  private function property(string $code, int $days, string $employee, string $owner, string $business = 'Arriendo', string $state = 'Publico'): void
  {
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => $code, 'estado' => $state, 'tipo_inmueble' => 'Apartamento', 'tipo_negocio' => $business, 'barrio' => 'Manga', 'precio_arriendo' => '1800000', 'precio_venta' => '350000000',
      'fecha_actualizacion' => $this->now - $days * 86400 - 60, 'fecha_publicacion' => $this->now - 300 * 86400, 'id_funcionario' => $employee, 'id_propietario' => $owner]);
  }

  private function service(string $only = '', bool $works = true): OwnerNotices
  {
    $messenger = new OwnerNoticeMessenger($this->db, function ($to, string $subject, string $html, array $options) use ($works): void {
      if (!$works) throw new \RuntimeException('cola caída');
      $this->mails[] = compact('to', 'subject', 'html', 'options');
    }, function (string $phone, string $template, array $components) use ($works): void {
      if (!$works) throw new \RuntimeException('cola caída');
      $this->messages[] = ['phone' => $phone, 'template' => $template, 'values' => array_column($components[0]['parameters'], 'text'), 'button' => $components[1]['parameters'][0]['text']];
    });
    return new OwnerNotices($this->db, new Settings($this->db), $messenger, function (array $ids): void { $this->requested[] = $ids; }, $only,
      new OwnerReportNotifier($this->db, new Settings($this->db), function ($to, string $subject, string $html, array $options): void { $this->internal[] = compact('to', 'subject', 'html', 'options'); }));
  }

  /** Aprueba todo lo que está por aprobar. @return list<string> Lo que se le dice a quien aprueba. */
  private function approveAll(OwnerNotices $service, ?int $now = null): array
  {
    $now ??= $this->now;
    $out = [];
    while (($rows = $service->listing(['grupo_aviso' => 'por_aprobar'], '1', true, $now, true)['rows']) !== []) {
      // El de fila más antigua primero, para que el orden no dependa del vencimiento.
      $id = min(array_map(static fn(array $row): int => $row['aprobacion']['id'], $rows));
      $out[] = $service->approve($id, $service->review($id, $now)['huella'], '1', $now)['message'];
    }
    return $out;
  }

  /** La corrida automática y la aprobación de todo lo que dejó. */
  private function sendAll(OwnerNotices $service, ?int $now = null): int
  {
    $service->run($now ?? $this->now);
    return count($this->approveAll($service, $now));
  }

  /** Lo que hace la cola cuando el mensaje sale. */
  private function delivered(int $group, string $channel, string $status, int $at): void
  {
    $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS skc_notification_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, dedupe_key TEXT, status TEXT, sent_at TEXT)');
    $this->db->insert('skc_notification_queue', ['dedupe_key' => OwnerNoticeMessenger::dedupe($group, $channel) . ($channel === 'correo' ? ':alguien@example.test' : ''), 'status' => $status, 'sent_at' => $status === 'sent' ? date('Y-m-d H:i:s', $at) : null]);
  }

  private function group(): int
  {
    return OwnerNoticeAccess::verify($this->messages[array_key_last($this->messages)]['button']);
  }

  public function testOneMessagePerOwnerWithEveryPropertyThatIsAboutToExpire(): void
  {
    $service = $this->service();
    self::assertSame(['por_aprobar' => 3] + self::NOTHING, $service->run($this->now), 'El 84017 (mixto, 100 días) y el 90001 van al día; el 90002 ya venció y no sale solo.');
    self::assertSame([], $this->mails, 'Sin aprobación no le llega nada al propietario.');
    self::assertCount(2, $this->approveAll($service), 'Un solo mensaje por propietario y consultor/a.');
    self::assertSame(['ana@example.test', 'beto@example.test'], array_column($this->mails, 'to'));
    self::assertSame(['+573101112233', '+573102223344'], array_column($this->messages, 'phone'));
    self::assertStringContainsString('#84016', $this->mails[0]['html']);
    self::assertStringContainsString('#84018', $this->mails[0]['html']);
    self::assertStringContainsString('Laura Consultora', $this->mails[0]['html']);
    self::assertStringContainsString('SKC SuCasa Inmobiliaria', $this->mails[0]['html']);
    self::assertSame(OwnerNoticeMessenger::TEMPLATE, $this->messages[0]['template']);
    self::assertSame('#84016, #84018', $this->messages[0]['values'][1]);
    self::assertSame(['Beto Dueño', '#90003 · Apartamento en Manga', OwnerNoticeMessenger::day($this->now + 5 * 86400 - 60), 'Venta $ 350.000.000', 'Pedro Consultor · Correo: pedro@example.test · Celular: 3004445566'], $this->messages[1]['values']);

    self::assertSame(self::NOTHING, $this->service()->run($this->now + 300), 'Correr otra vez no repite.');
    self::assertCount(2, $this->mails);
  }

  public function testNoSecondMessageToTheSameOwnerWithinThreeDays(): void
  {
    $this->sendAll($this->service());
    $this->property('84019', 80, '5', '10');
    self::assertSame(0, $this->service()->run($this->now + 3600)['por_aprobar']);
    self::assertSame(1, $this->service()->run($this->now + 3 * 86400 + 60)['por_aprobar'], 'Pasados tres días, sí.');
  }

  public function testItRespectsBlockedChannelsAndPendingRequests(): void
  {
    $this->db->update('wp_jet_cct_propietarios', ['bloqueo_email' => 1], ['_ID' => 10]);
    $this->db->update('wp_jet_cct_propietarios', ['permite_aviso_email' => 0, 'permite_aviso_whatsapp' => 0], ['_ID' => 11]);
    $this->db->insert('wp_jet_cct_solicitudes_actualizacion', ['id_inmueble' => '84018', 'estado' => CommercialOwnerRequests::PENDING]);
    self::assertSame(1, $this->sendAll($this->service()));
    self::assertSame([], $this->mails, 'Bloqueó el correo.');
    self::assertSame('#84016 · Apartamento en Manga', $this->messages[0]['values'][1], 'El 84018 ya tiene una solicitud sin atender.');
  }

  public function testInTrialNothingReachesTheOwner(): void
  {
    $trial = $this->service('1');
    self::assertSame(self::NOTHING, $trial->run($this->now), 'Automáticos, solo los inmuebles de esa persona.');
    $this->property('70001', 85, '1', '10');
    self::assertSame(1, $this->sendAll($trial));
    self::assertSame(['prueba@example.test'], array_column($this->mails, 'to'));
    self::assertStringContainsString('PRUEBA', $this->mails[0]['subject']);
    self::assertSame('+573000000001', $this->messages[0]['phone']);
    // A mano, cualquier inmueble, pero también a esa persona.
    self::assertStringContainsString('quedó por aprobar', $trial->requestApproval('90002', '8', false, $this->now)['message']);
    self::assertStringContainsString('Al propietario no se le envió nada', $this->approveAll($trial)[0]);
    self::assertSame(['prueba@example.test', 'prueba@example.test'], array_column($this->mails, 'to'));
    // La respuesta de prueba no crea solicitudes ni historial.
    self::assertSame(1, $trial->answer($this->group(), ['90002' => ['respuesta' => 'igual']], false, $this->now));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_solicitudes_actualizacion'));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble'));
    self::assertSame([], $this->requested);
    // Al activarlo, lo de la prueba no cuenta como avisado.
    $this->service()->requestApproval('90002', '8', false, $this->now);
    self::assertStringContainsString('Aprobado y enviado al propietario', $this->approveAll($this->service())[0]);
  }

  public function testIfTheQueueIsDownItIsNotCountedAsSent(): void
  {
    $down = $this->service(works: false);
    $down->run($this->now);
    self::assertStringContainsString('no se pudo enviar todavía', $this->approveAll($down)[0]);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_owner_notices'));
    $rows = array_column($down->listing(['grupo_aviso' => 'sin_avisar'], '1', true, $this->now)['rows'], 'impide', 'codigo');
    self::assertStringContainsString('Aprobado', $rows['84016']);
    self::assertSame(2, $this->service()->run($this->now)['mensajes'], 'Lo aprobado sale en la siguiente corrida.');
    self::assertCount(2, $this->mails);
  }

  public function testTheEmailTellsHowManyPeopleAskedOnlyWhenThereAreSome(): void
  {
    $date = date('Y-m-d H:i:s', $this->now - 10 * 86400);
    foreach (['310 555 0001', '3105550001', '3105550002'] as $phone) $this->db->insert('wp_jet_cct_tickets', ['id_inmueble' => '84016', 'tema_ayuda' => 'Arriendo', 'celular_solicitante' => $phone, 'cct_created' => $date]);
    $this->db->insert('wp_jet_cct_tickets', ['id_inmueble' => '84016', 'tema_ayuda' => 'Captacion', 'celular_solicitante' => '3105550009', 'cct_created' => $date]);
    $this->db->insert('wp_jet_cct_cotizacion_inmuebles', ['inmuebles' => serialize(['84016', '90001']), 'cct_created' => $date]);
    $this->sendAll($this->service());
    self::assertStringContainsString('2 personas preguntaron por él y lo incluimos en 1 cotización', $this->mails[0]['html']);
    self::assertSame(1, substr_count($this->mails[0]['html'], 'En los últimos 90 días'), 'El 84018 no tiene nada que contar.');
    self::assertStringNotContainsString('3105550001', $this->mails[0]['html']);
  }

  public function testTheAnswerCreatesTheRequestAndTheCycleEndsWhenThePropertyIsUpdated(): void
  {
    $service = $this->service();
    $this->sendAll($service);
    $group = OwnerNoticeAccess::verify($this->messages[0]['button']);
    self::assertCount(2, $service->open($group, $this->now));
    self::assertSame(1, $service->answer($group, ['84016' => ['respuesta' => 'cambios', 'precio' => '1.700.000', 'detalle' => '<b>Pinté</b> la sala'], '90003' => ['respuesta' => 'retirar']], false, $this->now), 'Solo los del mensaje.');
    $request = $this->db->getRow('SELECT * FROM wp_jet_cct_solicitudes_actualizacion');
    self::assertSame(['84016', 'precio', '1700000', '5', '10', CommercialOwnerRequests::PENDING], [$request['id_inmueble'], $request['tipo_solicitud'], $request['precio_solicitado'], $request['id_funcionario'], $request['id_propietario'], $request['estado']]);
    self::assertSame('Sigue disponible, con cambios. Pinté la sala', $request['mensaje']);
    self::assertSame([[1]], $this->requested);
    self::assertStringContainsString('Precio pedido: $ 1.700.000', (string) $this->db->getVar('SELECT observacion FROM wp_jet_cct_historial_del_inmueble'));
    self::assertSame('Publico', $this->db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo = 84016'), 'La respuesta no cambia el inmueble.');

    $listing = $service->listing([], '5', false, $this->now);
    self::assertSame('respondieron', $listing['grupo']);
    self::assertSame(['por_aprobar' => 0, 'por_revisar' => 0, 'respondieron' => 1, 'por_llamar' => 0, 'esperando' => 1, 'sin_avisar' => 0, 'terminados' => 0], $listing['counts']);
    self::assertSame(1, $service->pendingCount('5', false, $this->now));

    // El consultor/a lo actualiza y el otro se arrienda: los dos terminan solos.
    $this->db->update('wp_jet_cct_inmuebles', ['fecha_actualizacion' => $this->now + 100], ['codigo' => '84016']);
    $this->db->update('wp_jet_cct_inmuebles', ['estado' => 'Arrendado'], ['codigo' => '84018']);
    $done = $service->listing(['grupo_aviso' => 'terminados'], '5', false, $this->now + 200);
    self::assertEqualsCanonicalizing([['84016', 'renovado', ''], ['84018', 'retirado', 'Arrendado']], array_map(static fn(array $row): array => [$row['codigo'], $row['cierre'], $row['cierre_detalle']], $done['rows']));
    self::assertSame(0, $service->pendingCount('5', false, $this->now + 200));
    self::assertFalse($service->open($group, $this->now + 200)[1]['abierto'], 'Un inmueble arrendado ya no se confirma.');
  }

  public function testEachPropertyIsAnsweredOnceAndTheAnswerIsValidated(): void
  {
    $service = $this->service();
    $this->sendAll($service);
    $group = OwnerNoticeAccess::verify($this->messages[0]['button']);
    foreach ([[[], 'Elija una respuesta'], [['84016' => ['respuesta' => 'otra']], 'Elija una respuesta'], [['84016' => ['respuesta' => 'cambios']], 'qué cambió'], [['84016' => ['respuesta' => 'cambios', 'precio' => '1700']], 'precio completo']] as [$answers, $message]) {
      try {
        $service->answer($group, $answers, false, $this->now);
        self::fail('Debía rechazarse: ' . $message);
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString($message, $exception->getMessage());
      }
    }
    self::assertSame(1, $service->answer($group, ['84016' => ['respuesta' => 'igual', 'precio' => '$ 1.750.000']], false, $this->now));
    self::assertSame('cambios', $service->open($group, $this->now)[0]['respuesta'], 'Si escribió otro precio, algo cambió.');
    $this->expectException(\InvalidArgumentException::class);
    $service->answer($group, ['84016' => ['respuesta' => 'retirar']], false, $this->now);
  }

  public function testAnOwnerWhoAsksToStopGetsNoMoreNotices(): void
  {
    $service = $this->service();
    $this->sendAll($service);
    self::assertSame(0, $service->answer(OwnerNoticeAccess::verify($this->messages[0]['button']), [], true, $this->now));
    $this->property('84020', 95, '5', '10');
    $later = $this->now + 30 * 86400;
    self::assertNotContains('10', array_column(array_merge(...$service->due($later)), 'id_propietario'));
    $this->expectExceptionMessage('pidió no recibir');
    $service->requestApproval('84020', '5', false, $this->now);
  }

  public function testAfterSixDaysTheConsultantCallsAndRegistersTheAnswer(): void
  {
    $service = $this->service();
    $this->sendAll($service);
    self::assertSame(0, $service->listing([], '5', false, $this->now + 4 * 86400)['counts']['por_llamar'], 'Primero va el recordatorio.');
    $later = $this->now + 7 * 86400;
    $listing = $service->listing(['grupo_aviso' => 'por_llamar'], '5', false, $later);
    self::assertCount(2, $listing['rows']);
    $id = (int) $listing['rows'][0]['id'];
    self::assertStringContainsString('Falta despublicar', $service->register($id, ['respuesta' => 'arrendado', 'como' => 'otra', 'detalle' => 'Lo arrendó'], '5', false, $later)['message']);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_solicitudes_actualizacion'), 'Lo atiende quien lo registró.');
    self::assertStringContainsString('lo registró Laura Consultora', (string) $this->db->getVar('SELECT observacion FROM wp_jet_cct_historial_del_inmueble'));
    $this->expectException(CommercialSignAccessDenied::class);
    $service->register((int) $listing['rows'][1]['id'], ['respuesta' => 'igual'], '8', false, $later);
  }

  /** @param array<string,mixed>|null $unit */
  private function reports(?array $unit = null, bool $works = true): OwnerReportBuilder
  {
    $unit ??= ['leads' => 2, 'toques' => null, 'cotizaciones' => 3, 'visitas' => 0, 'destacados' => 0, 'contratos' => 0, 'desde' => date('Y-m-d', $this->now - 85 * 86400), 'hasta' => date('Y-m-d', $this->now), 'inicio_ciclo' => date('Y-m-d', $this->now - 85 * 86400), 'portales_detalle' => []];
    $rows = array_map(static fn(string $code): array => ['tipo' => 'Apartamento', 'modalidad' => 'arriendo', 'fecha_validacion' => '2026-01-01', 'promocion' => ['codigo' => $code, 'estado' => 'alerta'] + $unit], ['84016', '84018', '90003']);
    $directory = sys_get_temp_dir() . '/scm-informes-' . bin2hex(random_bytes(6));
    return new OwnerReportBuilder($this->db, new Settings($this->db), new OwnerReportSource($directory, static fn(array $params): ?array => $works ? ['success' => true, 'corte' => ['id' => 'corte-1'], 'inmuebles' => $rows] : null));
  }

  public function testTheNoticeCarriesTheReportThatTheOwnerSees(): void
  {
    $service = $this->service()->withReports($this->reports());
    self::assertSame(2, $this->sendAll($service));
    self::assertSame(OwnerNoticeMessenger::TEMPLATE_REPORT, $this->messages[1]['template']);
    self::assertSame('2 personas interesadas · ofrecido 3 veces a clientes', $this->messages[1]['values'][2]);
    self::assertStringContainsString('Informe de promoción de su inmueble #90003', $this->mails[1]['subject']);
    self::assertStringContainsString('Ver mi informe', $this->mails[1]['html']);
    $row = $service->open($this->group(), $this->now)[0];
    self::assertSame('corte-1', OwnerNotices::report($row)['corte']);
    self::assertSame(0, OwnerNotices::report($row)['cifras'][2]['valor']);
    $preview = $service->preview('90003', '8', false, $this->now);
    self::assertGreaterThan(0, $preview['enviado'], 'Muestra el que se envió.');
    self::assertStringContainsString('Lo hemos ofrecido', OwnerReportView::body($preview['informe']));
    $this->expectException(CommercialSignAccessDenied::class);
    $service->preview('90003', '5', false, $this->now);
  }

  public function testWithoutFiguresNothingIsSent(): void
  {
    $service = $this->service()->withReports($this->reports(null, false));
    self::assertSame(self::NOTHING, $service->run($this->now));
    self::assertSame([], $this->mails);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_owner_notices'), 'Se intenta en la próxima corrida.');
    $this->expectExceptionMessage('Reportes no entregó las cifras');
    $service->requestApproval('84016', '5', false, $this->now);
  }

  public function testOneReminderAfterThreeDaysOnlyToWhoHasNotAnswered(): void
  {
    $service = $this->service()->withReports($this->reports());
    $this->sendAll($service);
    $service->answer(OwnerNoticeAccess::verify($this->messages[1]['button']), ['90003' => ['respuesta' => 'igual']], false, $this->now + 60);
    $this->mails = $this->messages = [];
    self::assertSame(0, $service->run($this->now + 2 * 86400)['recordatorios']);
    self::assertSame(1, $service->run($this->now + 3 * 86400 + 60)['recordatorios']);
    self::assertStringStartsWith('Recordatorio · ', $this->mails[0]['subject']);
    self::assertStringEndsWith(':recordatorio', $this->mails[0]['options']['dedupe_key']);
    self::assertSame('ana@example.test', $this->mails[0]['to']);
    self::assertSame(0, $service->run($this->now + 4 * 86400)['recordatorios'], 'Uno solo.');
  }

  public function testEachAnswerAsksForWhatFollows(): void
  {
    $service = $this->service()->withReports($this->reports());
    $this->sendAll($service);
    $group = OwnerNoticeAccess::verify($this->messages[0]['button']);
    $service->answer($group, ['84016' => ['respuesta' => 'precio', 'detalle' => 'Creo que está alto'], '84018' => ['respuesta' => 'arrendado', 'como' => 'otra']], false, $this->now);
    $service->answer($this->group(), ['90003' => ['respuesta' => 'suspender']], false, $this->now);
    $requests = $this->db->getResults('SELECT id_inmueble, tipo_solicitud, mensaje FROM wp_jet_cct_solicitudes_actualizacion ORDER BY _ID');
    self::assertSame(['precio', 'retirar', 'retirar'], array_column($requests, 'tipo_solicitud'));
    self::assertStringContainsString('Quiere revisar el precio. Creo que está alto', $requests[0]['mensaje']);
    self::assertStringContainsString('con otra inmobiliaria', $requests[1]['mensaje']);
    self::assertStringContainsString('suspender la promoción', $requests[2]['mensaje']);
    self::assertSame(3, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_inmuebles WHERE codigo IN ('84016', '84018', '90003') AND estado = 'Publico'"), 'Ninguna respuesta despublica.');
  }

  public function testABadRatingAsksToRecoverTheOwnerAndTheConsultantNeverSeesIt(): void
  {
    $alerts = [];
    $service = $this->service()->withReports($this->reports())->onUnhappy(static function (array $data) use (&$alerts): void { $alerts[] = $data; });
    $this->sendAll($service);
    $group = $this->group();
    self::assertSame(0, $service->answer($group, [], false, $this->now, 1, '<b>Nadie me llama</b>'), 'Puede calificar sin responder lo demás.');
    $service->answer($group, [], false, $this->now, 5);
    self::assertCount(1, $alerts, 'Vale la primera nota.');
    self::assertSame([1, 'Nadie me llama', false], [$alerts[0]['nota'], $alerts[0]['comentario'], $alerts[0]['prueba']]);
    $row = static fn(array $listing): array => array_column($listing['rows'], null, 'codigo')['90003'];
    self::assertArrayNotHasKey('nota', $row($service->listing(['grupo_aviso' => 'esperando'], '8', false, $this->now)));
    self::assertSame(1, (int) $row($service->listing(['grupo_aviso' => 'esperando'], '1', true, $this->now))['nota']);
    $mails = [];
    $notice = new OwnerUnhappyNotice($this->db, new Settings($this->db), static function ($to, string $subject, string $html) use (&$mails): void { $mails[] = [$to, $subject, $html]; });
    $notice($alerts[0]);
    self::assertSame([], $mails, 'Sin nadie marcado no sale.');
    $notice(['prueba' => true, 'persona' => ['correo' => 'prueba@example.test']] + $alerts[0]);
    self::assertSame(['prueba@example.test'], $mails[0][0]);
    self::assertStringContainsString('muy deficiente', $mails[0][2]);
    self::assertArrayHasKey(OwnerNotices::EVENT_UNHAPPY, array_merge(...array_column(\SCM\Commercial\CommercialInternalNotifications::CATALOG, 'items')));
  }

  public function testOnlyTheVersionThatWasSeenIsApproved(): void
  {
    $service = $this->service()->withReports($this->reports());
    $service->run($this->now);
    $id = (int) $this->db->getVar("SELECT id FROM wp_scm_owner_approvals WHERE codigo = '90003'");
    $seen = $service->review($id, $this->now);
    self::assertSame(['correo', 'WhatsApp'], $seen['canales']);
    self::assertSame($seen['huella'], $service->review($id, $this->now + 86400)['huella'], 'Que pase un día no es un cambio.');
    // Cambia el precio mientras se revisa: hay que mirarlo otra vez.
    $this->db->update('wp_jet_cct_inmuebles', ['precio_venta' => '340000000'], ['codigo' => '90003']);
    try {
      $service->approve($id, $seen['huella'], '1', $this->now);
      self::fail('El informe cambió.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('cambió mientras lo revisabas', $exception->getMessage());
    }
    self::assertSame([], $this->mails);
    $again = $service->review($id, $this->now);
    self::assertSame(2, (int) $again['items'][0]['aprobacion']['version']);
    self::assertStringContainsString('Versión 2', CommercialOwnerNoticesView::approval($again)['html']);
    $service->approve($id, $again['huella'], '1', $this->now);
    self::assertCount(1, $this->mails);
    $log = json_decode((string) $this->db->getVar('SELECT historial FROM wp_scm_owner_approvals WHERE id = ?', [$id]), true);
    self::assertSame(['pedido', 'cambio', 'aprobado'], array_column($log, 'que'));
    self::assertSame(['1', 2], [$log[2]['por'], $log[2]['version']]);
    $this->expectExceptionMessage('ya lo aprobó Royner Prueba');
    $service->approve($id, $again['huella'], '8', $this->now);
  }

  public function testWhatWasApprovedButChangedBeforeLeavingIsApprovedAgain(): void
  {
    $down = $this->service(works: false);
    $down->run($this->now);
    $this->approveAll($down);
    $this->db->update('wp_jet_cct_inmuebles', ['precio_arriendo' => '1700000'], ['codigo' => '84016']);
    self::assertSame(1, $this->service()->run($this->now + 60)['mensajes'], 'Sale el de Beto; el de Ana cambió.');
    self::assertSame(['beto@example.test'], array_column($this->mails, 'to'));
    self::assertSame(2, $this->service()->listing(['grupo_aviso' => 'por_aprobar'], '1', true, $this->now + 60)['counts']['por_aprobar'], 'Vuelve el mensaje completo.');
  }

  public function testReturnedGoesToTheConsultantAndIsAskedAgain(): void
  {
    $service = $this->service();
    $service->run($this->now);
    $id = (int) $this->db->getVar("SELECT id FROM wp_scm_owner_approvals WHERE codigo = '84016'");
    $this->internal = [];
    try {
      $service->giveBack($id, ' no ', '1', $this->now);
      self::fail('Pide el motivo.');
    } catch (\InvalidArgumentException) {
      self::assertSame([], $this->internal);
    }
    $service->giveBack($id, 'Faltan <b>fotos</b> de la cocina', '1', $this->now);
    self::assertSame(['laura@example.test'], $this->internal[0]['to']);
    self::assertStringContainsString('#84016, #84018', $this->internal[0]['subject'], 'El mensaje se devuelve completo.');
    self::assertStringContainsString('Faltan fotos de la cocina', $this->internal[0]['html']);
    self::assertSame(0, $service->run($this->now + 60)['por_aprobar'], 'No vuelve solo.');
    $listing = $service->listing(['grupo_aviso' => 'sin_avisar'], '5', false, $this->now);
    $html = CommercialOwnerNoticesView::render($listing, [], null, 'http://x');
    self::assertStringContainsString('Devuelto', $html);
    self::assertStringContainsString('data-owner-notice-send="84016"', $html);
    $service->requestApproval('84016', '5', false, $this->now);
    self::assertEquals([['estado' => 'pendiente', 'version' => 2, 'pedido_por' => '5']], array_map(static fn(array $row): array => ['version' => (int) $row['version']] + $row, $this->db->getResults('SELECT estado, version, pedido_por FROM wp_scm_owner_approvals WHERE id = ?', [$id])));
    self::assertSame([], $this->mails);
  }

  public function testNothingIsApprovedForAPropertyThatNoLongerNeedsIt(): void
  {
    $service = $this->service();
    $service->run($this->now);
    $ids = array_column($this->db->getResults('SELECT id, codigo FROM wp_scm_owner_approvals'), 'id', 'codigo');
    $this->db->update('wp_jet_cct_inmuebles', ['estado' => 'Vendido'], ['codigo' => '90003']);
    $this->db->update('wp_jet_cct_inmuebles', ['fecha_actualizacion' => $this->now], ['codigo' => '84016']);
    $this->db->insert('wp_jet_cct_solicitudes_actualizacion', ['id_inmueble' => '84018', 'estado' => CommercialOwnerRequests::PENDING]);
    self::assertSame(0, $service->listing([], '1', true, $this->now, true)['counts']['por_aprobar']);
    self::assertSame(['anulado'], array_values(array_unique($this->db->getCol('SELECT estado FROM wp_scm_owner_approvals'))));
    try {
      $service->review((int) $ids['84016'], $this->now);
      self::fail('Ya se actualizó.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('ya está al día', $exception->getMessage());
    }
    // Atendida la solicitud, vuelve a hacer falta.
    $this->db->update('wp_jet_cct_solicitudes_actualizacion', ['estado' => 'Atendida'], ['id_inmueble' => '84018']);
    self::assertSame(1, $service->run($this->now + 60)['por_aprobar']);
    $this->expectExceptionMessage('(Vendido)');
    $service->approve((int) $ids['90003'], 'x', '1', $this->now);
  }

  public function testTheReviewCountsFromWhenTheMessageReallyLeft(): void
  {
    $service = $this->service()->withReports($this->reports());
    $this->sendAll($service);
    $ana = OwnerNoticeAccess::verify($this->messages[0]['button']);
    $beto = $this->group();
    self::assertSame(0, $service->run($this->now + 300)['revisiones'], 'Aprobado y en la cola, pero todavía no sale.');
    $left = $this->now + 3600;
    $this->delivered($ana, 'correo', 'sent', $left);
    $this->delivered($ana, 'whatsapp', 'failed', $left);
    $this->delivered($beto, 'correo', 'failed', $left);
    $this->db->insert('skc_notification_queue', ['dedupe_key' => OwnerNoticeMessenger::dedupe($beto, 'correo', true) . ':beto@example.test', 'status' => 'sent', 'sent_at' => date('Y-m-d H:i:s', $left)]);
    $shown = array_column($service->listing(['grupo_aviso' => 'esperando'], '1', true, $left)['rows'], 'envios', 'codigo');
    self::assertSame(['Correo' => 'enviado', 'WhatsApp' => 'no salió'], $shown['84016']);
    self::assertSame('no salió', $shown['90003']['Correo'], 'El recordatorio es otro mensaje.');
    self::assertSame(2, $service->run($left + 60)['revisiones'], 'Una por inmueble; el de Beto falló.');
    self::assertSame(0, $service->run($left + 120)['revisiones'], 'Un reintento no crea otra.');
    self::assertSame([$left + 15 * 86400], array_values(array_unique(array_map('intval', $this->db->getCol('SELECT vence FROM wp_scm_owner_reviews')))));
    // Se actualiza el 84016 (se revisa igual) y se arrienda el 84018 (se cancela).
    $this->db->update('wp_jet_cct_inmuebles', ['fecha_actualizacion' => $left + 100], ['codigo' => '84016']);
    $this->db->update('wp_jet_cct_inmuebles', ['estado' => 'Arrendado'], ['codigo' => '84018']);
    self::assertSame(0, $service->listing([], '1', true, $left + 14 * 86400, true)['counts']['por_revisar']);
    $later = $left + 15 * 86400 + 60;
    $listing = $service->listing(['grupo_aviso' => 'por_revisar'], '8', false, $later, true);
    self::assertSame(['84016'], array_column($listing['rows'], 'codigo'), 'Quien aprueba ve los de todos.');
    self::assertSame(['cancelada', 'El inmueble ya no está público (Arrendado)'], array_values($this->db->getRow("SELECT estado, motivo FROM wp_scm_owner_reviews WHERE codigo = '84018'")));
    self::assertSame(1, $service->pendingCount('8', false, $later, true) - $service->pendingCount('8', false, $later));

    $id = (int) $listing['rows'][0]['revision']['id'];
    self::assertStringContainsString('data-owner-review="' . $id . '"', CommercialOwnerNoticesView::render($listing, [], null, 'http://x'));
    $html = CommercialOwnerNoticesView::followUp($service->followUp($id, $later))['html'];
    self::assertStringContainsString('Personas interesadas', $html);
    self::assertStringContainsString('todavía no ha respondido', $html);
    foreach ([['', '', 'Elige qué'], ['otro', '', 'Escribe qué']] as [$result, $note, $message]) {
      try {
        $service->finishFollowUp($id, $result, $note, '1', $later);
        self::fail($message);
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString($message, $exception->getMessage());
      }
    }
    $service->finishFollowUp($id, 'anuncio', 'Se piden fotos nuevas', '1', $later);
    self::assertStringContainsString('se mejora el anuncio (fotos, video o texto). Se piden fotos nuevas', (string) $this->db->getVar("SELECT observacion FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble = '84016'"));
    $this->expectExceptionMessage('ya se hizo');
    $service->finishFollowUp($id, 'bien', '', '1', $later);
  }

  public function testANewReportReplacesThePendingReview(): void
  {
    $service = $this->service()->withReports($this->reports());
    $this->sendAll($service);
    $this->delivered($this->group(), 'correo', 'sent', $this->now);
    $service->run($this->now + 60);
    // Otro vencimiento del mismo inmueble, con la revisión anterior sin hacer.
    $this->db->update('wp_jet_cct_inmuebles', ['fecha_actualizacion' => $this->now - 113 * 86400], ['codigo' => '90003']);
    $again = $this->now + 4 * 86400;
    $this->sendAll($service, $again);
    $this->delivered($this->group(), 'whatsapp', 'sent', $again);
    $service->run($again + 60);
    self::assertSame(['sustituida', 'pendiente'], $this->db->getCol("SELECT estado FROM wp_scm_owner_reviews WHERE codigo = '90003' ORDER BY id"));
  }

  public function testOneEmailADayToWhoApproves(): void
  {
    // Al mediodía: cerca de la medianoche, seis minutos después ya es otro día.
    $this->now = (int) strtotime('today 12:00');
    $this->service()->run($this->now);
    self::assertSame([], $this->internal, 'Sin nadie marcado no sale.');
    (new Settings($this->db))->set(\SCM\Commercial\CommercialInternalNotifications::SETTING, [OwnerReportNotifier::EVENT => ['1']]);
    $this->service()->run($this->now + 60);
    $this->service()->run($this->now + 360);
    self::assertCount(1, $this->internal);
    self::assertSame(['prueba@example.test'], $this->internal[0]['to']);
    self::assertStringContainsString('3 por aprobar', $this->internal[0]['subject']);
    self::assertStringContainsString('grupo_aviso=por_aprobar', html_entity_decode($this->internal[0]['html']));
    $this->service()->run($this->now + 86400);
    self::assertCount(2, $this->internal);
    // En prueba, solo a esa persona.
    $this->property('70001', 85, '1', '10');
    $this->service('5')->run($this->now + 90000);
    self::assertSame(['laura@example.test'], $this->internal[2]['to']);
    self::assertStringStartsWith('PRUEBA · ', $this->internal[2]['subject']);
  }

  public function testOnlyWhoApprovesSeesTheButtons(): void
  {
    $service = $this->service();
    $service->run($this->now);
    $mine = $service->listing(['grupo_aviso' => 'por_aprobar'], '8', false, $this->now);
    self::assertSame(['90003'], array_column($mine['rows'], 'codigo'), 'El consultor/a ve los suyos.');
    self::assertCount(3, $service->listing(['grupo_aviso' => 'por_aprobar'], '8', false, $this->now, true)['rows']);
    self::assertStringContainsString('data-owner-approval=', CommercialOwnerNoticesView::render($mine, [], null, 'http://x'));
    self::assertContains(OwnerNotices::APPROVE, CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertSame(15, OwnerReportReviews::days(new Settings($this->db)));
  }

  public function testTheOldTableGetsTheNewColumns(): void
  {
    $this->db->pdo()->exec('CREATE TABLE wp_scm_owner_notices (id INTEGER PRIMARY KEY AUTOINCREMENT, grupo BIGINT NOT NULL DEFAULT 0, codigo VARCHAR(20), id_propietario VARCHAR(40), base BIGINT, vence BIGINT, id_empleado VARCHAR(40) DEFAULT "", prueba TINYINT DEFAULT 0, enviado_por VARCHAR(40) DEFAULT "", enviado BIGINT, correo TINYINT DEFAULT 0, whatsapp TINYINT DEFAULT 0, respuesta VARCHAR(20) DEFAULT "", detalle VARCHAR(600) DEFAULT "", precio BIGINT DEFAULT 0, respondido BIGINT DEFAULT 0, respondio_por VARCHAR(40) DEFAULT "", baja BIGINT DEFAULT 0, id_solicitud BIGINT DEFAULT 0, cierre VARCHAR(20) DEFAULT "", cierre_detalle VARCHAR(60) DEFAULT "", cerrado BIGINT DEFAULT 0, UNIQUE (id_propietario, codigo, base, prueba))');
    self::assertSame(2, $this->sendAll($this->service()->withReports($this->reports())));
    self::assertNotSame('', (string) $this->db->getVar('SELECT informe FROM wp_scm_owner_notices LIMIT 1'));
  }

  public function testManualNoticeRules(): void
  {
    $service = $this->service();
    foreach ([['90001', '5', 'está al día'], ['99999', '5', 'no está público'], ['90002', '5', 'tus inmuebles']] as [$code, $employee, $message]) {
      try {
        $service->requestApproval($code, $employee, false, $this->now);
        self::fail($message);
      } catch (\RuntimeException | \InvalidArgumentException $exception) {
        self::assertStringContainsString($message, $exception->getMessage());
      }
    }
    $service->requestApproval('90002', '5', true, $this->now);
    try {
      $service->requestApproval('90002', '5', true, $this->now);
      self::fail('Ya está por aprobar.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('ya está por aprobar', $exception->getMessage());
    }
    self::assertStringContainsString('correo y WhatsApp', $this->approveAll($service)[0]);
    self::assertStringContainsString('sin confirmar desde', $this->mails[0]['html'], 'Ya venció.');
    $this->expectExceptionMessage('ya se le avisó');
    $service->requestApproval('90002', '8', false, $this->now);
  }

  public function testWithoutTeamScopeEachOneSeesOnlyTheirOwn(): void
  {
    $service = $this->service();
    self::assertSame(['84018', '84016'], array_column($service->listing(['grupo_aviso' => 'sin_avisar'], '5', false, $this->now)['rows'], 'codigo'));
    self::assertCount(4, $service->listing(['grupo_aviso' => 'sin_avisar'], '5', true, $this->now)['rows']);
    self::assertSame(['90003', '90002'], array_column($service->listing(['grupo_aviso' => 'sin_avisar', 'id_funcionario' => '8'], '5', true, $this->now)['rows'], 'codigo'));
    self::assertSame([], $service->listing([], '', false, $this->now)['rows'], 'Si no se sabe quién es, nada.');
  }

  public function testSeveralAnswersAreOneNoticeForTheConsultant(): void
  {
    $requests = new CommercialOwnerRequests($this->db, static function (): void {});
    $base = ['tipo' => 'actualizacion', 'precio' => 0, 'mensaje' => 'Sigue disponible, todo igual.', 'propietario' => 'Ana Propietaria', 'id_propietario' => '10', 'id_funcionario' => '5'];
    $ids = array_map(fn(string $code): int => $requests->create(['codigo' => $code] + $base, $this->now), ['84016', '84017', '84018', '90002']);
    $notifier = new CommercialOwnerRequestNotifier($this->db, new Settings($this->db), function ($to, string $subject, string $html, array $options): void { $this->mails[] = compact('to', 'subject', 'html', 'options'); },
      function (string $phone, string $template, array $components): void { $this->messages[] = ['phone' => $phone, 'template' => $template, 'values' => array_column($components[0]['parameters'], 'text'), 'button' => $components[1]['parameters'][0]['text']]; });
    self::assertSame(['correo' => 2, 'whatsapp' => 2], $notifier->createdTogether($ids));
    self::assertSame([['laura@example.test'], ['pedro@example.test']], array_column($this->mails, 'to'));
    self::assertStringContainsString('respondió por <b>3 inmuebles</b>', $this->mails[0]['html']);
    self::assertSame(['Laura', 'Ana Propietaria', 'actualización de 3 inmuebles', '84016, #84017, #84018', 'El detalle de cada inmueble está en el panel'], $this->messages[0]['values']);
    self::assertSame('90002', $this->messages[1]['values'][3]);
  }

  public function testTheLinkIsSignedAndExpires(): void
  {
    $reference = OwnerNoticeAccess::reference(7);
    self::assertSame(7, OwnerNoticeAccess::verify($reference));
    self::assertSame(0, OwnerNoticeAccess::verify('8' . substr($reference, 1)));
    self::assertSame(0, OwnerNoticeAccess::verify(OwnerNoticeAccess::reference(7, $this->now - 1)));
    self::assertSame(0, OwnerNoticeAccess::verify(\SCM\Support\PublicTaskAccess::reference(7)), 'El enlace de una tarea no sirve aquí.');
  }

  public function testThePublicPageShowsNoPersonalDataAndTakesTheAnswer(): void
  {
    $service = $this->service();
    $this->sendAll($service);
    $directory = sys_get_temp_dir() . '/scm-owner-notice-' . bin2hex(random_bytes(4));
    $page = new PublicOwnerNoticePageController($service, new FileRateLimiter($directory), 'http://x/assets', '');
    $open = static function (array $query, array $post = [], string $method = 'GET') use ($page): string {
      ob_start();
      @$page->handle($query, $post, $method, '127.0.0.1');
      return (string) ob_get_clean();
    };
    $link = ['c' => $this->messages[0]['button']];
    $html = $open($link);
    self::assertStringContainsString('#84016 · Apartamento en Manga', $html);
    self::assertStringContainsString('name="inmueble[84018][respuesta]"', $html);
    foreach (['Ana', '310111', 'ana@example', 'Calle'] as $private) self::assertStringNotContainsString($private, $html);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_owner_notices WHERE respondido > 0'), 'Abrir el enlace no responde.');
    self::assertStringContainsString('Cuéntenos qué cambió (inmueble #84016)', $open($link, ['inmueble' => ['84016' => ['respuesta' => 'cambios', 'detalle' => '']]], 'POST'));
    self::assertStringContainsString('falta 1 inmueble', $open($link, ['inmueble' => ['84016' => ['respuesta' => 'igual']]], 'POST'));
    self::assertStringContainsString('Ya nos respondió: Sigue disponible y todo está igual.', $open($link));
    self::assertStringContainsString('Este enlace venció', $open(['c' => 'x']));
    array_map('unlink', glob($directory . '/*') ?: []);
    @rmdir($directory);
  }

  public function testTheViewOffersWhatEachOneCanDo(): void
  {
    $service = $this->service('1');
    $html = CommercialOwnerNoticesView::render($service->listing(['grupo_aviso' => 'sin_avisar'], '5', true, $this->now), [], null, 'http://x', [['id' => '8', 'name' => 'Pedro']]);
    self::assertStringContainsString('En prueba.', $html);
    self::assertStringContainsString('data-owner-notice-send="84016"', $html);
    self::assertStringContainsString('<option value="8">Pedro</option>', $html);
    self::assertDoesNotMatchRegularExpression('/-slate-\d/', $html);
    $live = $this->service();
    $this->sendAll($live);
    $live->answer(OwnerNoticeAccess::verify($this->messages[0]['button']), ['84016' => ['respuesta' => 'retirar'], '84018' => ['respuesta' => 'igual', 'detalle' => '<script>x</script>']], false, $this->now);
    $html = CommercialOwnerNoticesView::render($live->listing([], '5', false, $this->now), [], null, 'http://x');
    self::assertStringContainsString('data-commercial-property-unpublish="84016"', $html);
    self::assertStringContainsString('data-commercial-property-operation="actualizar" data-property-code="84018"', $html);
    self::assertStringNotContainsString('<script>', $html);
  }

  public function testTurnedOffNothingIsSentButOwnersCanStillAnswer(): void
  {
    $this->sendAll($this->service());
    $group = OwnerNoticeAccess::verify($this->messages[0]['button']);
    $sent = count($this->mails);
    $off = $this->service(\SCM\Commercial\ModuleActivation::OFF);
    self::assertSame(self::NOTHING, $off->run($this->now + 10 * 86400));
    self::assertFalse($off->isTrial());
    $listing = $off->listing(['grupo_aviso' => 'sin_avisar'], '', true, $this->now);
    self::assertSame(['Avisos apagados'], array_values(array_unique(array_column($listing['rows'], 'impide'))));
    self::assertGreaterThan(0, $listing['counts']['esperando'], 'Lo ya enviado se sigue viendo.');
    $html = CommercialOwnerNoticesView::render($listing, [], null, 'http://x');
    self::assertStringContainsString('data-owner-notices-off', $html);
    self::assertStringNotContainsString('data-owner-notice-send', $html);
    self::assertSame(1, $off->answer($group, ['84016' => ['respuesta' => 'igual']], false, $this->now + 60));
    self::assertCount($sent, $this->mails);
    $this->expectExceptionMessage('apagados en Configuración');
    $off->requestApproval('90002', '5', true, $this->now);
  }

  public function testItStartsOnlyForWhoIsMarkedInPermissions(): void
  {
    self::assertTrue((new OwnerNotices($this->db, new Settings($this->db)))->isTrial(), 'Nace en prueba.');
    self::assertContains('avisos_propietario', CommercialAccessPolicy::OPT_IN_SUBVIEWS['inmuebles']);
    self::assertNotContains('avisos_propietario', CommercialAccessPolicy::defaultSubviews('inmuebles'));
    self::assertContains(OwnerNotices::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
  }
}
