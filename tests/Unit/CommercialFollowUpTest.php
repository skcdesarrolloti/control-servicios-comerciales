<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\FollowUp\ContactLog;
use SCM\Commercial\FollowUp\FollowUpAssistant;
use SCM\Commercial\FollowUp\FollowUpEngine;
use SCM\Commercial\FollowUp\FollowUpIncidents;
use SCM\Commercial\FollowUp\FollowUpPolicy;
use SCM\Commercial\FollowUp\FollowUpRunner;
use SCM\Commercial\FollowUp\TaskEventReader;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\BusinessHoursClock;
use SCM\Views\CommercialFollowUpView;

/** Alertas de seguimiento de arriendo: reloj laboral, reglas, alertas sin duplicados y avisos. */
final class CommercialFollowUpTest extends TestCase
{
  private Database $db;
  /** @var list<array{para:mixed,asunto:string}> */
  private array $emails = [];
  /** @var list<array{telefono:string,plantilla:string,clave:string}> */
  private array $whatsapps = [];
  /** @var array<string,mixed> */
  private array $previousSession;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = [];
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static fn(string $value): int => (int) strtotime($value));
    $pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'panel');
    foreach ([
      'wp_jet_cct_tickets' => '_ID INTEGER PRIMARY KEY, fecha INTEGER, tema_ayuda TEXT, estado TEXT, estado_comercial TEXT, id_empleado TEXT, nombre_empleado TEXT, correo_empleado TEXT, celular_empleado TEXT, solicitante TEXT, asunto TEXT',
      'wp_jet_cct_historial_del_ticket' => '_ID INTEGER PRIMARY KEY, id_ticket TEXT, fecha INTEGER, nombre TEXT, id_empleado TEXT, respuesta TEXT, id_cotizacion_comercial TEXT, id_evento TEXT',
      'wp_jet_cct_notas_ticket' => '_ID INTEGER PRIMARY KEY, id_ticket TEXT, fecha INTEGER, id_empleado TEXT, observacion TEXT',
      'wp_jet_cct_cotizacion_inmuebles' => '_ID INTEGER PRIMARY KEY, id_ticket TEXT, fecha INTEGER',
      'wp_jet_cct_estudios_aseguradoras' => '_ID INTEGER PRIMARY KEY, id_ticket TEXT, fecha INTEGER, estado TEXT, fecha_respuesta INTEGER',
      'calendario_actividades' => 'id INTEGER PRIMARY KEY, id_ticket INTEGER, fecha_fin TEXT, estado TEXT, creado_en TEXT',
      'wp_jet_cct_funcionarios' => '_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT, ficha TEXT',
      'wp_jet_cct_confi_sistema' => '_ID INTEGER PRIMARY KEY, funcion TEXT, valor TEXT, departamento TEXT, imagen TEXT, fecha INTEGER, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT',
      'wp_scm_followup_ai' => 'id_incidente INTEGER PRIMARY KEY, evento TEXT, respuesta TEXT, creada_en INTEGER',
      'wp_scm_followup_incidents' => "id INTEGER PRIMARY KEY, id_tarea INTEGER, regla TEXT, ciclo TEXT, id_empleado TEXT, nivel INTEGER, estado TEXT, inicio INTEGER, limite INTEGER, abierta_en INTEGER, actualizada_en INTEGER, resuelta_en INTEGER DEFAULT 0, evidencia TEXT DEFAULT '', politica INTEGER, decision TEXT DEFAULT '', decision_nota TEXT DEFAULT '', decision_por TEXT DEFAULT '', decision_en INTEGER DEFAULT 0, UNIQUE (id_tarea, regla, ciclo)",
    ] as $table => $columns) {
      $pdo->exec("CREATE TABLE {$table} ({$columns})");
    }
    $pdo->exec("ATTACH ':memory:' AS information_schema");
    $pdo->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
    $pdo->exec('CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT)');
    $pdo->exec("INSERT INTO information_schema.TABLES SELECT 'panel', name FROM main.sqlite_master WHERE type = 'table'");
    $pdo->exec("INSERT INTO information_schema.COLUMNS SELECT 'panel', t.name, c.name FROM main.sqlite_master t, pragma_table_info(t.name) c WHERE t.type = 'table'");
    $this->db = new Database($pdo);
    foreach ([['101', 'Consultora Uno'], ['202', 'Consultor Dos'], ['303', 'Gerencia'], ['404', 'Gerencia Comercial']] as [$id, $name]) {
      $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => $id, 'nombre' => $name, 'correo' => $id . '@example.test', 'celular' => '3000000' . $id, 'activo' => 'Si']);
    }
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion' => Settings::FUNCTION_KEY, 'valor' => (string) json_encode(['internal_admin_notifications' => ['seguimiento_escalamiento' => ['303', '404']]])]);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  private static function at(string $local): int
  {
    return (new \DateTimeImmutable($local, new \DateTimeZone('America/Bogota')))->getTimestamp();
  }

  private function task(int $id, string $created, array $override = []): void
  {
    $this->db->insert('wp_jet_cct_tickets', $override + ['_ID' => $id, 'fecha' => self::at($created), 'tema_ayuda' => 'Arriendo', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo', 'id_empleado' => '101',
      'nombre_empleado' => 'Consultora Uno', 'correo_empleado' => '101@example.test', 'celular_empleado' => '3000000101', 'solicitante' => 'Laura Prueba', 'asunto' => 'Busca apartamento']);
  }

  private function note(int $task, string $at, string $text): void
  {
    $this->db->insert('wp_jet_cct_notas_ticket', ['id_ticket' => (string) $task, 'fecha' => self::at($at), 'observacion' => $text]);
  }

  private function run_(string $at, string $only = ''): array
  {
    $notifier = new CommercialCallsNotifier($this->db, new Settings($this->db),
      function ($to, string $subject): void { $this->emails[] = ['para' => $to, 'asunto' => $subject]; },
      function (string $phone, string $template, array $components, array $options): void { $this->whatsapps[] = ['telefono' => $phone, 'plantilla' => $template, 'clave' => $options['dedupe_key']]; });
    // Las pruebas son con todo el equipo; la prueba con una persona va en testTrialIsOnlyForOnePerson.
    return (new FollowUpRunner($this->db, new Settings($this->db), $notifier, null, $only))->run(self::at($at));
  }

  /** @return array<string,array<string,mixed>> */
  private function controls(int $task, string $at): array
  {
    $reader = new TaskEventReader($this->db);
    $tasks = $reader->openTasks();
    return (new FollowUpEngine(new FollowUpPolicy()))->evaluate(TaskEventReader::state($tasks[$task]), $reader->events($tasks)[$task], self::at($at));
  }

  /** @return array<string,mixed> */
  private function incident(int $task, string $rule): array
  {
    return $this->db->getRow('SELECT * FROM wp_scm_followup_incidents WHERE id_tarea = ? AND regla = ? ORDER BY id DESC', [$task, $rule]) ?? [];
  }

  public function testClockCountsOnlyWorkingHours(): void
  {
    $clock = new BusinessHoursClock();
    // Viernes 17:30 (el sábado se trabaja): gestión vence sábado 08:30 y cotización sábado 09:30.
    self::assertSame(self::at('2026-12-19 08:30'), $clock->addMinutes(self::at('2026-12-18 17:30'), 60));
    self::assertSame(self::at('2026-12-19 09:30'), $clock->addMinutes(self::at('2026-12-18 17:30'), 120));
    self::assertSame(self::at('2026-12-18 18:00'), $clock->addMinutes(self::at('2026-12-18 17:30'), 30));
    // Sábado 11:00 con lunes festivo (11 de enero de 2027, Reyes): 8 horas vencen el martes a las 17:00.
    self::assertSame(self::at('2027-01-12 17:00'), $clock->addMinutes(self::at('2027-01-09 11:00'), 480));
    self::assertSame(480, $clock->elapsedMinutes(self::at('2027-01-09 11:00'), self::at('2027-01-12 17:00')));
    self::assertSame(60, $clock->elapsedMinutes(self::at('2026-12-21 11:00'), self::at('2026-12-21 14:00')), 'El almuerzo no cuenta.');
    self::assertFalse($clock->isOpen(self::at('2026-12-20 10:00')), 'Domingo.');
    self::assertFalse($clock->isOpen(self::at('2026-12-25 10:00')), 'Navidad.');
    self::assertNull(BusinessHoursClock::validSchedule(['semana' => [['08:00', '07:00']], 'sabado' => []]));
  }

  public function testFirstContactAndQuoteAreMeasuredFromCreation(): void
  {
    $this->task(1, '2026-12-18 17:30');
    self::assertSame([1, 0], [$this->controls(1, '2026-12-19 08:00')['gestion']['nivel'], $this->controls(1, '2026-12-19 08:00')['cotizacion']['nivel']]);
    self::assertSame(1, $this->controls(1, '2026-12-19 08:30')['gestion']['nivel'], 'En el límite exacto aún no está vencida.');
    self::assertSame(2, $this->controls(1, '2026-12-19 08:31')['gestion']['nivel']);

    // Un contacto hecho exactamente en el límite cumple; un minuto después, cumple tarde.
    $this->db->insert('wp_jet_cct_historial_del_ticket', ['_ID' => 1, 'id_ticket' => '1', 'fecha' => self::at('2026-12-19 08:30'), 'nombre' => 'Consultora Uno', 'id_empleado' => '101', 'respuesta' => 'Hola Laura']);
    self::assertSame('cumplido', $this->controls(1, '2026-12-19 11:00')['gestion']['estado']);
    $this->db->update('wp_jet_cct_historial_del_ticket', ['fecha' => self::at('2026-12-19 08:31')], ['_ID' => 1]);
    self::assertSame('cumplido_tarde', $this->controls(1, '2026-12-19 11:00')['gestion']['estado']);
    self::assertSame(2, $this->controls(1, '2026-12-19 11:00')['cotizacion']['nivel'], 'Contactar no es cotizar.');
  }

  public function testAutomaticMessagesAndInternalNotesAreNotAContact(): void
  {
    $this->task(1, '2026-12-21 08:00');
    foreach ([['2026-12-21 08:00:30', 'Consultora Uno', '101'], ['2026-12-21 08:10', 'Sistema', '101'], ['2026-12-21 08:15', 'Portal', '']] as [$when, $name, $employee]) {
      $this->db->insert('wp_jet_cct_historial_del_ticket', ['id_ticket' => '1', 'fecha' => self::at($when), 'nombre' => $name, 'id_empleado' => $employee, 'respuesta' => 'Gracias por escribirnos']);
    }
    $this->note(1, '2026-12-21 08:20', 'Revisé la tarea y luego la llamo.');
    self::assertSame('activo', $this->controls(1, '2026-12-21 09:30')['gestion']['estado']);

    $this->note(1, '2026-12-21 08:40', ContactLog::contact(['canal' => 'Llamada', 'resultado' => 'No respondió']));
    self::assertSame('cumplido', $this->controls(1, '2026-12-21 09:30')['gestion']['estado'], 'La llamada registrada sí cuenta.');
    self::assertSame('creacion', $this->controls(1, '2026-12-21 09:30')['estancamiento']['ciclo'], 'Un intento sin respuesta no es un avance.');
  }

  public function testFollowUpAfterTheQuoteAndPauses(): void
  {
    $this->task(1, '2027-01-09 10:00');
    $this->db->insert('wp_jet_cct_cotizacion_inmuebles', ['_ID' => 5, 'id_ticket' => '1', 'fecha' => self::at('2027-01-09 11:00')]);
    self::assertSame(self::at('2027-01-12 17:00'), $this->controls(1, '2027-01-12 10:00')['seguimiento']['limite']);
    $this->note(1, '2027-01-12 17:00', ContactLog::contact(['canal' => 'WhatsApp', 'resultado' => 'El cliente respondió', 'detalle' => 'Quiere verlo el jueves']));
    $done = $this->controls(1, '2027-01-12 17:30');
    self::assertSame('cumplido', $done['seguimiento']['estado']);
    self::assertSame(self::at('2027-01-12 17:00'), $done['estancamiento']['inicio'], 'La respuesta del cliente es un avance y reinicia ese control.');

    // Otra cotización no reinicia el seguimiento de la primera, y una cita por venir lo detiene.
    $this->task(2, '2027-01-12 08:00');
    foreach ([[6, '2027-01-12 09:00'], [7, '2027-01-12 11:00']] as [$id, $when]) $this->db->insert('wp_jet_cct_cotizacion_inmuebles', ['_ID' => $id, 'id_ticket' => '2', 'fecha' => self::at($when)]);
    self::assertSame('c6', $this->controls(2, '2027-01-12 11:30')['seguimiento']['ciclo']);

    // Postergada: el tiempo no corre; al volver, sigue desde donde iba.
    $this->task(3, '2027-01-12 08:00');
    $this->note(3, '2027-01-12 08:30', 'Estado comercial actualizado de "Nuevo" a "Postergado".');
    $this->db->update('wp_jet_cct_tickets', ['estado_comercial' => 'Postergado'], ['_ID' => 3]);
    self::assertSame('pausado', $this->controls(3, '2027-01-14 10:00')['gestion']['estado']);
    $this->note(3, '2027-01-15 08:00', 'La tarea volvió a "Nuevo" (antes "Postergado"): se cumplió la fecha para retomarla (15/01/2027).');
    $this->db->update('wp_jet_cct_tickets', ['estado_comercial' => 'Nuevo'], ['_ID' => 3]);
    self::assertSame(self::at('2027-01-15 08:30'), $this->controls(3, '2027-01-15 08:10')['gestion']['limite']);
  }

  public function testRepeatedRunsAndATransferKeepOneAlertAndOneNotice(): void
  {
    $this->run_('2026-12-21 08:00');
    $this->task(1, '2026-12-21 08:30');
    for ($i = 0; $i < 10; $i++) $this->run_('2026-12-21 09:40');
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_scm_followup_incidents WHERE regla = 'gestion'"));
    self::assertCount(1, $this->emails, 'Gestión y cotización van en un solo aviso.');
    self::assertSame(['101@example.test'], [$this->emails[0]['para']]);
    self::assertSame([CommercialCallsNotifier::TEMPLATE_FOLLOW_UP_ALERT], array_column($this->whatsapps, 'plantilla'));

    $this->db->update('wp_jet_cct_tickets', ['id_empleado' => '202', 'nombre_empleado' => 'Consultor Dos', 'correo_empleado' => '202@example.test'], ['_ID' => 1]);
    $this->run_('2026-12-21 09:45');
    self::assertSame(['202', self::at('2026-12-21 08:30')], [$this->incident(1, 'gestion')['id_empleado'], (int) $this->incident(1, 'gestion')['inicio']], 'El traslado no reinicia el plazo.');
    self::assertCount(1, $this->emails);

    // Dos horas sin gestión: un solo correo a los marcados y un WhatsApp a cada uno.
    $this->run_('2026-12-21 10:35');
    self::assertSame(['303@example.test', '404@example.test'], $this->emails[array_key_last($this->emails)]['para']);
    self::assertSame(2, count(array_filter($this->whatsapps, static fn(array $sent): bool => $sent['plantilla'] === CommercialCallsNotifier::TEMPLATE_FOLLOW_UP_ESCALATED)));
  }

  public function testOldDelaysAreSavedButNotSentAndNewOnesInOldTasksAre(): void
  {
    $this->task(1, '2026-11-03 09:00');
    self::assertSame(0, $this->run_('2026-12-21 09:00')['avisos'], 'El primer día no salen los atrasos viejos.');
    self::assertSame(3, (int) $this->incident(1, 'gestion')['nivel'], 'Pero quedan guardados para verlos.');
    $this->db->insert('wp_jet_cct_cotizacion_inmuebles', ['_ID' => 9, 'id_ticket' => '1', 'fecha' => self::at('2026-12-21 10:00')]);
    self::assertSame(0, $this->run_('2026-12-21 10:05')['avisos']);
    self::assertGreaterThan(0, $this->run_('2026-12-22 09:00')['avisos'], 'Lo que se atrasa desde ahora sí avisa, aunque la tarea sea vieja.');
    self::assertStringContainsString('Seguimiento', FollowUpPolicy::RULES['seguimiento'][0]);
  }

  public function testClosingSuppressesNoticesAndNothingRunsOutsideWorkingHours(): void
  {
    $this->run_('2026-12-21 08:00');
    $this->task(1, '2026-12-21 08:05');
    $this->task(2, '2026-12-21 08:05', ['tema_ayuda' => 'Venta']);
    $this->task(3, '2026-12-21 08:05', ['tema_ayuda' => 'Captacion']);
    self::assertFalse($this->run_('2026-12-21 13:00')['abierto'], 'A la hora de almuerzo no se revisa.');
    self::assertSame([], $this->emails);
    self::assertSame(2, $this->run_('2026-12-21 08:40')['tareas'], 'Arriendo y venta; captación no.');
    $sent = count($this->emails);
    foreach ([1, 2] as $id) $this->db->update('wp_jet_cct_tickets', ['estado_comercial' => 'Desistido', 'estado' => 'Cerrado'], ['_ID' => $id]);
    self::assertGreaterThan(0, $this->run_('2026-12-21 15:00')['cerradas']);
    self::assertCount($sent, $this->emails, 'Cerrada: ya no avisa.');
    self::assertSame('resuelta', $this->incident(1, 'gestion')['estado']);
  }

  public function testTaskWithoutOwnerGoesToSupervisionAndAnApprovedStudyStopsTheClock(): void
  {
    $this->run_('2026-12-21 08:00');
    $this->task(1, '2026-12-21 08:05', ['id_empleado' => '', 'nombre_empleado' => '', 'correo_empleado' => '', 'celular_empleado' => '']);
    $this->run_('2026-12-21 08:15');
    self::assertSame(['303@example.test', '404@example.test'], $this->emails[0]['para']);

    $this->task(2, '2026-12-21 08:05');
    $this->db->insert('wp_jet_cct_estudios_aseguradoras', ['_ID' => 1, 'id_ticket' => '2', 'fecha' => self::at('2026-12-21 09:00'), 'estado' => 'Aprobado', 'fecha_respuesta' => self::at('2026-12-21 10:00')]);
    self::assertArrayNotHasKey('estancamiento', $this->controls(2, '2026-12-30 10:00'), 'Aprobado: sigue la entrega.');
  }

  /** @param array<string,mixed> $grants */
  private function policy(string $employee, array $grants): \SCM\Commercial\CommercialAccessPolicy
  {
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => (int) $employee, 'scm_employee_id' => $employee, 'scm_user_cargo' => '9', 'scm_user' => 'Prueba'];
    $settings = new Settings($this->db);
    $settings->set('commercial_permissions', ['9' => $grants + ['actions' => ['ver_ticket'], 'scope' => []]]);
    return new \SCM\Commercial\CommercialAccessPolicy(new Settings($this->db), $this->db, ['13']);
  }

  public function testListingRespectsScopeAndSeparatesOldDelays(): void
  {
    $this->task(1, '2026-11-03 09:00');
    $this->run_('2026-12-21 08:00');
    $this->task(2, '2026-12-21 08:05', ['solicitante' => '<b>Ana</b>']);
    $this->task(3, '2026-12-21 08:05', ['id_empleado' => '202', 'nombre_empleado' => 'Consultor Dos']);
    $this->run_('2026-12-21 10:30');
    $now = self::at('2026-12-21 10:30');

    $own = CommercialFollowUpView::page(['tab' => 'seguimiento'], $this->db, new Settings($this->db), $this->policy('101', ['views' => ['seguimiento']]), 'https://panel.test/public', $now, '');
    self::assertStringContainsString('Mis alertas', $own);
    self::assertStringContainsString('data-commercial-open-case="2"', $own);
    self::assertStringNotContainsString('data-commercial-open-case="3"', $own, 'Las de otra persona no salen.');
    self::assertStringNotContainsString('data-commercial-open-case="1"', $own, 'Los atrasos anteriores van en su propia píldora.');
    self::assertStringContainsString('&lt;b&gt;Ana&lt;/b&gt;', $own);
    self::assertStringNotContainsString('data-follow-up-decide', $own);
    $old = CommercialFollowUpView::page(['sg_nivel' => 'anteriores'], $this->db, new Settings($this->db), $this->policy('101', ['views' => ['seguimiento']]), 'https://panel.test/public', $now, '');
    self::assertStringContainsString('data-commercial-open-case="1"', $old);

    $boss = $this->policy('303', ['views' => ['seguimiento'], 'scope' => ['seguimiento' => 'all'], 'actions' => ['ver_ticket', 'seguimiento_supervisar']]);
    $team = CommercialFollowUpView::page(['sg_empleado' => '202'], $this->db, new Settings($this->db), $boss, 'https://panel.test/public', $now, '');
    self::assertStringContainsString('data-commercial-open-case="3"', $team);
    self::assertStringNotContainsString('data-commercial-open-case="2"', $team);
    self::assertStringContainsString('data-follow-up-decide', $team);
    self::assertSame([], (new FollowUpIncidents($this->db))->listing([], '', 0)['rows'], 'Si no se sabe quién es, no ve nada.');
  }

  public function testSupervisionDecidesButNeverOnItsOwnTasks(): void
  {
    $this->run_('2026-12-21 08:00');
    $this->task(1, '2026-12-21 08:05');
    $this->run_('2026-12-21 09:10');
    $incidents = new FollowUpIncidents($this->db);
    $id = (int) $this->incident(1, 'gestion')['id'];
    $now = self::at('2026-12-21 09:12');
    try {
      $incidents->decide($id, 'revisada', 'La llamo ya mismo', '101', $now);
      self::fail('El responsable no puede revisarse.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('otra persona', $exception->getMessage());
    }
    $incidents->decide($id, 'revisada', 'Acordamos llamar antes de las 10', '303', $now);
    self::assertSame('abierta', $this->incident(1, 'gestion')['estado'], 'Revisada sigue pendiente hasta que se atienda.');
    $incidents->decide($id, FollowUpIncidents::FALSE_ALARM, 'La atendió en la oficina', '303', $now);
    $this->run_('2026-12-21 11:30');
    self::assertSame(['falsa_alarma', 2], [$this->incident(1, 'gestion')['estado'], (int) $this->incident(1, 'gestion')['nivel']], 'Una falsa alarma no vuelve a escalar.');
    $this->expectExceptionMessage('ya no está pendiente');
    $incidents->decide($id, 'revisada', 'Otra vez', '303', $now);
  }

  public function testAssistantHidesPersonalDataAndIsReusedUntilSomethingHappens(): void
  {
    $this->run_('2026-12-21 08:00');
    $this->task(1, '2026-12-21 08:05', ['solicitante' => 'Laura Gómez']);
    $this->db->insert('wp_jet_cct_historial_del_ticket', ['_ID' => 9, 'id_ticket' => '1', 'fecha' => self::at('2026-12-21 08:05:20'), 'nombre' => 'Consultora Uno', 'id_empleado' => '101',
      'respuesta' => '<p>Hola Laura Gómez, su celular es 300 123-4567, correo laura@gmail.com y vea https://x.test/a. Hasta $2.500.000</p>']);
    $this->run_('2026-12-21 09:10');
    $now = self::at('2026-12-21 09:12');
    $policy = FollowUpPolicy::from(new Settings($this->db));
    $calls = [];
    $assistant = new FollowUpAssistant($this->db, function (array $messages) use (&$calls): string {
      $calls[] = $messages[1]['content'];
      return '```json {"resumen":"Pidió un apartamento y nadie la ha llamado.","obstaculo":"Falta el primer contacto.","accion":"Llámela hoy.","mensaje":"Buenos días, le escribimos por su búsqueda.","confianza":"Alta"} ```';
    });
    $id = (int) $this->incident(1, 'gestion')['id'];
    $help = $assistant->help($id, $policy, $now);
    self::assertSame(['Llámela hoy.', 'alta', false], [$help['accion'], $help['confianza'], $help['guardada']]);
    foreach (['Laura', 'Gómez', '300 123', 'laura@gmail.com', 'x.test', '3000000101'] as $private) self::assertStringNotContainsString($private, $calls[0]);
    self::assertStringContainsString('$2.500.000', $calls[0], 'El presupuesto sí ayuda.');
    self::assertTrue($assistant->help($id, $policy, $now)['guardada']);
    self::assertCount(1, $calls, 'Sin novedades no se consulta otra vez.');
    $this->note(1, '2026-12-21 09:20', ContactLog::contact(['canal' => 'Llamada', 'resultado' => 'No respondió']));
    $assistant->help($id, $policy, $now + 900);
    self::assertCount(2, $calls);

    $broken = new FollowUpAssistant($this->db, static fn(): string => 'no sé');
    $this->task(2, '2026-12-21 09:15');
    $this->run_('2026-12-21 10:20');
    self::assertSame(0, $broken->prepare($policy, self::at('2026-12-21 10:21')), 'Si la IA falla, la alerta sigue igual.');
    self::assertSame('abierta', $this->incident(2, 'gestion')['estado']);
    $this->expectException(\RuntimeException::class);
    $broken->help((int) $this->incident(2, 'gestion')['id'], $policy, $now);
  }

  public function testTrialIsOnlyForOnePerson(): void
  {
    // Una corrida anterior con todo el equipo dejó una alerta de otra persona: la prueba no la toca.
    $this->run_('2026-12-21 08:00');
    $this->task(1, '2026-12-21 08:05', ['id_empleado' => '202', 'nombre_empleado' => 'Consultor Dos', 'correo_empleado' => '202@example.test']);
    $this->run_('2026-12-21 08:40');
    $this->emails = $this->whatsapps = [];

    $this->run_('2026-12-21 09:00', '101');
    $this->task(2, '2026-12-21 09:05');
    self::assertSame(1, $this->run_('2026-12-21 11:30', '101')['tareas'], 'Solo las tareas a cargo de esa persona.');
    foreach ($this->emails as $email) self::assertSame(['101@example.test'], (array) $email['para'], 'Los avisos de supervisión también le llegan solo a ella.');
    self::assertSame(['+573000000101'], array_values(array_unique(array_column($this->whatsapps, 'telefono'))));
    self::assertSame(['abierta', 1], [$this->incident(1, 'gestion')['estado'], (int) $this->incident(1, 'gestion')['nivel']]);

    // Al activarlo para todos empieza de nuevo: lo que pasó durante la prueba no sale de golpe.
    $this->task(3, '2026-12-21 10:00', ['id_empleado' => '202']);
    self::assertSame(0, $this->run_('2026-12-21 16:00', '')['avisos']);
    self::assertSame(self::at('2026-12-21 16:00'), FollowUpPolicy::from(new Settings($this->db))->since());

    $boss = $this->policy('303', ['views' => ['seguimiento'], 'scope' => ['seguimiento' => 'all']]);
    $page = CommercialFollowUpView::page(['sg_nivel' => 'anteriores'], $this->db, new Settings($this->db), $boss, 'https://panel.test/public', self::at('2026-12-21 16:05'), '101');
    self::assertStringContainsString('data-follow-up-trial', $page);
    self::assertStringContainsString('data-commercial-open-case="2"', $page);
    self::assertStringNotContainsString('data-commercial-open-case="1"', $page);
  }

  public function testTestNoticesOnlyReachWhoAsksForThem(): void
  {
    $this->task(1, '2026-12-21 08:05');
    $notifier = new CommercialCallsNotifier($this->db, new Settings($this->db),
      function ($to, string $subject): void { $this->emails[] = ['para' => $to, 'asunto' => $subject]; },
      function (string $phone, string $template, array $components, array $options): void { $this->whatsapps[] = ['telefono' => $phone, 'plantilla' => $template, 'clave' => $options['dedupe_key']]; });
    $runner = new FollowUpRunner($this->db, new Settings($this->db), $notifier);
    self::assertSame('Consultor Dos', $runner->sendTest(1, '202', self::at('2026-12-21 10:00')));
    self::assertSame(['202@example.test', ['202@example.test']], array_column($this->emails, 'para'));
    self::assertSame(['+573000000202'], array_values(array_unique(array_column($this->whatsapps, 'telefono'))));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_followup_incidents'));
    $this->expectExceptionMessage('No hay un funcionario activo');
    $runner->sendTest(1, '999', self::at('2026-12-21 10:00'));
  }

  public function testPermissionsMenuAndSettingsAreConnected(): void
  {
    $policy = \SCM\Commercial\CommercialAccessPolicy::class;
    self::assertArrayHasKey('seguimiento', $policy::SCOPED_VIEWS);
    self::assertContains('seguimiento_supervisar', $policy::OPT_IN_ACTIONS);
    self::assertContains('seguimiento', \SCM\Commercial\CommercialSettingsService::SECTIONS);
    $dashboard = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/commercial-dashboard.js');
    self::assertStringContainsString('contact: "commercial_ticket_contact"', $dashboard);
    self::assertStringContainsString('"avisos", "seguimiento", "captaciones_revisar", "por_calificar", "calidad"]', $dashboard);
    self::assertContains('seguimiento_escalamiento', \SCM\Commercial\CommercialInternalNotifications::events());
  }

  public function testSimulationSavesAndSendsNothing(): void
  {
    $this->task(1, '2026-12-21 08:00');
    $rows = (new FollowUpRunner($this->db, new Settings($this->db), null, null, ''))->simulate(self::at('2026-12-20 00:00'), self::at('2026-12-21 10:30'));
    self::assertSame([1, 3, 'Supervisión'], [$rows[0]['tarea'], $rows[0]['nivel'], $rows[0]['avisa']]);
    self::assertSame('Primera gestión: lleva 2 h 30 min y el límite es 1 h de horario laboral', $rows[0]['motivo']);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_followup_incidents'));
    self::assertSame(0, FollowUpPolicy::from(new Settings($this->db))->since());
  }

  public function testSaleHasItsOwnTimes(): void
  {
    $this->task(5, '2026-12-21 08:00', ['tema_ayuda' => 'Venta']);
    $this->task(6, '2026-12-21 08:00');
    // Gestión igual (1 h y supervisión a las 2 h); la propuesta de venta tiene 4 h y la cotización de arriendo, 2 h.
    self::assertSame([3, 3], [$this->controls(5, '2026-12-21 10:05')['gestion']['nivel'], $this->controls(6, '2026-12-21 10:05')['gestion']['nivel']]);
    self::assertSame([1, 2], [$this->controls(5, '2026-12-21 10:05')['cotizacion']['nivel'], $this->controls(6, '2026-12-21 10:05')['cotizacion']['nivel']]);
    self::assertSame([1, 2], [$this->controls(5, '2026-12-21 12:00')['cotizacion']['nivel'], $this->controls(5, '2026-12-21 14:01')['cotizacion']['nivel']]);
    self::assertSame(['venta', 'arriendo'], [$this->controls(5, '2026-12-21 10:05')['cotizacion']['linea'], $this->controls(6, '2026-12-21 10:05')['cotizacion']['linea']]);

    $rows = (new FollowUpRunner($this->db, new Settings($this->db), null, null, ''))->simulate(self::at('2026-12-20 00:00'), self::at('2026-12-21 14:30'));
    $reasons = array_column(array_filter($rows, static fn(array $row): bool => $row['tarea'] === 5), 'motivo');
    self::assertContains('Primera propuesta: lleva 4 h 30 min y el límite es 4 h de horario laboral', $reasons);
    self::assertStringContainsString('precio', FollowUpPolicy::rule('seguimiento', 'venta')[2]);
    self::assertSame(FollowUpPolicy::RULES['gestion'], FollowUpPolicy::rule('gestion', 'venta'));
    self::assertSame(['arriendo', 'arriendo', 'venta'], array_map([FollowUpPolicy::class, 'lineOf'], ['Arriendo', 'Arriendo o venta', 'Venta']));

    // Se configuran aparte: guardar los de venta no cambia los de arriendo.
    $settings = new Settings($this->db);
    FollowUpPolicy::save($settings, FollowUpPolicy::DEFAULTS, BusinessHoursClock::DEFAULT_SCHEDULE, 303, ['estancamiento' => [1200, 2400, 2400]] + FollowUpPolicy::SALE_DEFAULTS);
    $saved = FollowUpPolicy::from(new Settings($this->db));
    self::assertSame([[1200, 2400, 2400], [720, 960, 960]], [$saved->limits('estancamiento', 'venta'), $saved->limits('estancamiento')]);
    self::assertSame(['Arriendo', 'Venta'], array_column($saved->view()['lineas'], 'title'));
    self::assertSame('Primera propuesta', $saved->view()['lineas'][1]['rules'][2]['title']);
    FollowUpPolicy::save($settings, FollowUpPolicy::DEFAULTS, BusinessHoursClock::DEFAULT_SCHEDULE, 303);
    self::assertSame([1200, 2400, 2400], FollowUpPolicy::from(new Settings($this->db))->limits('estancamiento', 'venta'), 'Sin los de venta, quedan los que había.');
    $this->expectExceptionMessage('Revisa «Negocio estancado» de venta');
    FollowUpPolicy::save($settings, FollowUpPolicy::DEFAULTS, BusinessHoursClock::DEFAULT_SCHEDULE, 303, ['estancamiento' => [2400, 1200, 2400]] + FollowUpPolicy::SALE_DEFAULTS);
  }

  public function testContactLogAndPolicyValidateWhatIsWritten(): void
  {
    self::assertSame(['respondio' => true, 'sin_oferta' => false], ContactLog::parse(ContactLog::contact(['canal' => 'Llamada', 'resultado' => 'El cliente respondió', 'detalle' => 'Va el lunes. Trae papeles'])));
    self::assertSame(['respondio' => false, 'sin_oferta' => true], ContactLog::parse(ContactLog::noOffer(['detalle' => 'Casa en Manga hasta 2 millones', 'informado' => 'Si'])));
    self::assertNull(ContactLog::parse('Llamé al cliente'));

    $settings = new Settings($this->db);
    FollowUpPolicy::save($settings, ['gestion' => [15, 45, 90]] + FollowUpPolicy::DEFAULTS, BusinessHoursClock::DEFAULT_SCHEDULE, 303);
    $saved = FollowUpPolicy::from(new Settings($this->db));
    self::assertSame([[15, 45, 90], 2], [$saved->limits('gestion'), $saved->version()]);
    $this->expectExceptionMessage('Revisa «Primera gestión» de arriendo');
    FollowUpPolicy::save($settings, ['gestion' => [60, 45, 90]] + FollowUpPolicy::DEFAULTS, BusinessHoursClock::DEFAULT_SCHEDULE, 303);
  }
}
