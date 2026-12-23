<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\Closures\ClosureCatalog;
use SCM\Commercial\Closures\TaskClosures;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\CommercialTaskReasons;
use SCM\Commercial\FollowUp\ContactLog;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialTicketModalView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Cierre y postergación de tareas de arriendo: qué pasó, por qué, quién lo dice y con qué soporte. */
final class TaskClosuresTest extends TestCase
{
  private Database $db;
  /** @var array<string,mixed> */
  private array $previousSession;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 303, 'scm_employee_id' => '303', 'scm_user_cargo' => '13', 'scm_user' => 'Prueba'];
    $this->db = CommercialCallsDatabase::create();
    $pdo = $this->db->pdo();
    $pdo->exec('CREATE TABLE wp_jet_cct_notas_ticket (_ID INTEGER PRIMARY KEY, id_ticket TEXT, fecha INTEGER, id_empleado TEXT, observacion TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_estudios_aseguradoras (_ID INTEGER PRIMARY KEY, id_ticket TEXT, fecha INTEGER, estado TEXT, fecha_respuesta INTEGER)');
    $pdo->exec('CREATE TABLE wp_jet_cct_inmobiliarias (_ID INTEGER PRIMARY KEY, inmobiliaria TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles_vendidos (_ID INTEGER PRIMARY KEY, id__ticket TEXT)');
    $pdo->exec("CREATE TABLE wp_scm_task_closures (id INTEGER PRIMARY KEY, token TEXT, id_tarea INTEGER, accion TEXT, resultado TEXT DEFAULT '', motivo TEXT DEFAULT '', motivo_codigo TEXT DEFAULT '', motivo_fuente TEXT DEFAULT '', canal TEXT DEFAULT '', soporte_tipo TEXT DEFAULT '', soporte_id TEXT DEFAULT '', inmobiliaria TEXT DEFAULT '', ofrecido TEXT DEFAULT '', barrio_final TEXT DEFAULT '', canon_final INTEGER, tarea_relacionada INTEGER DEFAULT 0, intentos INTEGER DEFAULT 0, pausa_acordada TEXT DEFAULT '', proxima_accion TEXT DEFAULT '', fecha_retomar INTEGER DEFAULT 0, no_contactar INTEGER DEFAULT 0, detalle TEXT DEFAULT '', revision TEXT DEFAULT '', tema TEXT DEFAULT '', id_empleado TEXT DEFAULT '', autor TEXT DEFAULT '', estado_previo TEXT DEFAULT '', fecha INTEGER, UNIQUE (id_tarea, token))");
    $pdo->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN fecha_actualizacion INTEGER');
    $pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'panel');
    $pdo->exec("ATTACH ':memory:' AS information_schema");
    $pdo->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
    $pdo->exec('CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT)');
    $pdo->exec("INSERT INTO information_schema.TABLES SELECT 'panel', name FROM main.sqlite_master WHERE type = 'table'");
    $pdo->exec("INSERT INTO information_schema.COLUMNS SELECT 'panel', t.name, c.name FROM main.sqlite_master t, pragma_table_info(t.name) c WHERE t.type = 'table'");
    foreach ([1, 2] as $id) {
      $this->db->insert('wp_jet_cct_tickets', ['_ID' => $id, 'fecha' => 1790000000, 'tema_ayuda' => 'Arriendo', 'estado' => 'En proceso', 'estado_comercial' => 'Mostrando', 'id_empleado' => '101', 'solicitante' => 'Laura Prueba']);
    }
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  private function closures(bool $asksProof = true): TaskClosures
  {
    return new TaskClosures($this->db, new Settings($this->db), $asksProof);
  }

  /** @return array<string,mixed> */
  private function task(int $id = 1): array
  {
    return $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$id]) ?? [];
  }

  /** @param array<string,mixed> $input @return array<string,mixed> */
  private function close(array $input, bool $files = false, int $task = 1): array
  {
    return $this->closures()->prepareClose($this->task($task), $input, $files, '303', 303);
  }

  private function assertRejected(string $message, array $input, bool $files = false): void
  {
    try {
      $this->close($input, $files);
      self::fail('Debía rechazarse: ' . $message);
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString($message, $exception->getMessage());
    }
  }

  private const EXTERNAL = ['resultado' => 'R03', 'motivo_cierre' => 'Recibió una mejor oferta económica', 'motivo_fuente' => 'cliente', 'canal_confirmacion' => 'WhatsApp', 'soporte' => 'ninguno'];

  public function testCatalogHasStableCodesAndKeepsEveryConfiguredReason(): void
  {
    foreach (ClosureCatalog::RESULTS as [, $status]) self::assertContains($status, CommercialStatusCatalog::CLOSED);
    self::assertSame(['M06', 'M10', 'M05', 'M24', 'M00'], array_map([ClosureCatalog::class, 'reasonCode'], ['Recibió una MEJOR oferta economica', 'Perdió interés por falta de seguimiento', 'Presupuesto del cliente insuficiente', 'Algo escrito a mano', 'Motivo desconocido']));
    self::assertSame(['P01', 'P14', 'P15'], array_map([ClosureCatalog::class, 'pauseCode'], ['El cliente pidió que lo contactemos más adelante', 'Sin respuesta del cliente por ahora', 'Otro']));

    $configured = CommercialTaskReasons::desistOptions(new Settings($this->db), $this->db);
    $groups = ClosureCatalog::reasonGroups(array_merge($configured, ['Se fue del país']));
    $offered = array_merge(...array_values($groups));
    self::assertContains('Se fue del país', $groups['otros'], 'Lo que la empresa agregó sigue saliendo.');
    self::assertContains('No consiguió codeudor', $groups['requisitos'], 'Lo que faltaba se agrega.');
    self::assertContains('Encontró otro inmueble', $groups['otros'], 'Los motivos que ya había se conservan: dice qué pasó, no por qué, así que va en Excepción.');
    $withClosing = ClosureCatalog::reasonGroups($configured, [], CommercialTaskReasons::DEFAULTS['cierre']);
    self::assertContains('Presupuesto del cliente insuficiente', $withClosing['precio'], 'También los de la lista de cierre, con su texto.');
    self::assertNotContains('No le alcanzaba el presupuesto', $withClosing['precio'], 'Si ya hay uno de la empresa, no se agrega otro igual.');
    foreach (['El cliente ya encontró inmueble por su cuenta', 'Negocio realizado', 'Tarea duplicada', 'Trasladada a otro consultor/a o área'] as $kept) self::assertContains($kept, $withClosing['otros'], $kept);
    self::assertSame(count($offered), count(array_unique($offered)));
    self::assertSame(['Motivo desconocido', 'Otro'], array_slice($groups['otros'], -2));
    self::assertSame('Otro', array_slice(ClosureCatalog::pauseOptions(CommercialTaskReasons::DEFAULTS['postergacion']), -1)[0]);
    self::assertFalse(ClosureCatalog::applies(['tema_ayuda' => 'Venta']));
    self::assertFalse(ClosureCatalog::applies(['tema_ayuda' => 'Captacion']));
  }

  public function testRentedElsewhereNeedsProofFromThisTask(): void
  {
    $this->db->insert('wp_jet_cct_historial_del_ticket', ['_ID' => 50, 'id_ticket' => '1', 'fecha' => 1790001000, 'id_empleado' => 'cliente', 'respuesta' => 'Ya firmé con otra inmobiliaria']);
    $this->db->insert('wp_jet_cct_historial_del_ticket', ['_ID' => 51, 'id_ticket' => '2', 'fecha' => 1790001000, 'id_empleado' => 'cliente', 'respuesta' => 'Mensaje de otra tarea']);
    $this->db->insert('wp_jet_cct_historial_del_ticket', ['_ID' => 52, 'id_ticket' => '1', 'fecha' => 1790001000, 'id_empleado' => '101', 'respuesta' => 'Mensaje del consultor']);
    $this->db->insert('wp_jet_cct_notas_ticket', ['_ID' => 60, 'id_ticket' => '1', 'fecha' => 1790002000, 'observacion' => ContactLog::contact(['canal' => 'Llamada', 'resultado' => 'No respondió'])]);
    self::assertSame(['h50'], array_keys($this->closures()->proofs(1)), 'Solo lo que dijo el cliente en esta tarea; un intento sin respuesta no prueba nada.');

    $plan = $this->close(['soporte' => 'h50', 'inmobiliaria' => 'Raíz Nueva', 'canon_final' => '2.100.000', 'barrio_final' => 'Crespo'] + self::EXTERNAL);
    self::assertSame(['Desistido', 'Raíz Nueva'], [$plan['estado'], $plan['inmobiliaria']]);
    self::assertSame(['mensaje', '50', 'M06', 2100000, ''], [$plan['fila']['soporte_tipo'], $plan['fila']['soporte_id'], $plan['fila']['motivo_codigo'], $plan['fila']['canon_final'], $plan['fila']['revision']]);
    $this->assertRejected('Elige el soporte', ['soporte' => 'h51'] + self::EXTERNAL);
    $this->assertRejected('Elige el soporte', ['soporte' => 'h52'] + self::EXTERNAL);
    $this->assertRejected('Adjunta la captura', ['soporte' => 'adjunto'] + self::EXTERNAL);
    self::assertSame('adjunto', $this->close(['soporte' => 'adjunto'] + self::EXTERNAL, true)['fila']['soporte_tipo']);
    $this->assertRejected('por dónde confirmó', ['canal_confirmacion' => ''] + self::EXTERNAL);
    $this->assertRejected('motivo principal', ['motivo_cierre' => 'Inventado'] + self::EXTERNAL);
    $this->assertRejected('lo dijo el cliente', ['motivo_fuente' => ''] + self::EXTERNAL);

    // El cliente no dijo por qué: se elige «Motivo desconocido» y se escribe qué se intentó, no quién lo dijo.
    $unknown = ['motivo_cierre' => 'Motivo desconocido', 'motivo_fuente' => ''] + self::EXTERNAL;
    $this->assertRejected('qué intentaste', $unknown);
    $plan = $this->close($unknown + ['motivo_detalle' => 'Le pregunté y prefirió no decirlo']);
    self::assertSame(['M00', '', 'Le pregunté y prefirió no decirlo'], [$plan['fila']['motivo_codigo'], $plan['fila']['motivo_fuente'], $plan['fila']['detalle']]);
    self::assertStringContainsString('se intentó: Le pregunté', $plan['nota']);
    $this->assertRejected('en la lista de motivos', ['motivo_cierre' => 'Otro', 'motivo_otro' => 'motivo DESCONOCIDO'] + self::EXTERNAL);

    // Sin soporte se cierra, pero queda por confirmar; lo que no se sabe queda vacío, nunca en cero.
    $weak = $this->close(self::EXTERNAL);
    self::assertSame(TaskClosures::TO_CONFIRM, $weak['fila']['revision']);
    self::assertNull($weak['fila']['canon_final']);
    self::assertStringContainsString('inmobiliaria: no la dijo', $weak['nota']);
  }

  public function testEachAnswerAsksOnlyWhatItNeeds(): void
  {
    $this->assertRejected('Elige qué pasó', []);
    $this->assertRejected('estudio aprobado', ['resultado' => 'R01']);
    $this->assertRejected('estudio rechazado', ['resultado' => 'R07']);
    $this->db->insert('wp_jet_cct_estudios_aseguradoras', ['_ID' => 7, 'id_ticket' => '1', 'fecha' => 1790001000, 'estado' => 'Aprobado']);
    self::assertSame(['Entregado', '7', 'Negocio realizado'], [$this->close(['resultado' => 'R01'])['estado'], $this->close(['resultado' => 'R01'])['fila']['soporte_id'], $this->close(['resultado' => 'R01'])['motivo']]);

    $this->assertRejected('ningún intento de contacto', ['resultado' => 'R06']);
    $this->db->insert('wp_jet_cct_notas_ticket', ['id_ticket' => '1', 'fecha' => 1790002000, 'observacion' => ContactLog::contact(['canal' => 'Llamada', 'resultado' => 'Buzón o apagado'])]);
    $lost = $this->close(['resultado' => 'R06']);
    self::assertSame(['Cerrado', 1, 'M21'], [$lost['estado'], $lost['fila']['intentos'], $lost['fila']['motivo_codigo']]);

    $this->assertRejected('qué falta por confirmar', ['resultado' => 'R08', 'por_confirmar' => 'nada']);
    self::assertSame(['pendiente', 'M00'], [$this->close(['resultado' => 'R08', 'por_confirmar' => 'Dijo «ya conseguí» y no contestó más'])['fila']['revision'], $this->close(['resultado' => 'R08', 'por_confirmar' => 'Dijo «ya conseguí» y no contestó más'])['fila']['motivo_codigo']]);

    foreach (['1', '999', ''] as $wrong) $this->assertRejected('número de la otra tarea', ['resultado' => 'A01', 'tarea_relacionada' => $wrong]);
    self::assertSame(['Duplicado', 2], [$this->close(['resultado' => 'A01', 'tarea_relacionada' => '#2'])['estado'], $this->close(['resultado' => 'A01', 'tarea_relacionada' => '#2'])['fila']['tarea_relacionada']]);

    self::assertSame('', $this->close(['resultado' => 'A02', 'tarea_relacionada' => '2'])['fila']['motivo_codigo'], 'Seguir en otra tarea no es una pérdida.');

    $quiet = $this->close(['resultado' => 'R05', 'motivo_cierre' => 'Otro', 'motivo_otro' => 'se fue a vivir afuera', 'motivo_fuente' => 'consultor', 'no_contactar' => '1']);
    self::assertTrue($quiet['silencio']);
    self::assertSame(['Se fue a vivir afuera', 'M24'], [$quiet['motivo'], $quiet['fila']['motivo_codigo']]);
    $this->db->update('wp_jet_cct_tickets', ['estado_comercial' => 'Desistido'], ['_ID' => 1]);
    $this->assertRejected('ya está cerrada', ['resultado' => 'R05']);
  }

  public function testRecordIsIdempotentAndTheReportSeparatesWhatIsNotALoss(): void
  {
    $closures = $this->closures();
    $token = str_repeat('a', 32);
    $closures->record($this->task(), $this->close(['token' => $token] + self::EXTERNAL)['fila'], '303', 1790003000);
    self::assertTrue($closures->alreadySaved(1, $token), 'Un doble clic no lo guarda dos veces.');
    self::assertFalse($closures->alreadySaved(1, 'otro'));
    $closures->record($this->task(2), $this->close(['resultado' => 'A01', 'tarea_relacionada' => '1'], false, 2)['fila'], '303', 1790003100);
    $summary = $closures->summary(1790000000, 1790009999);
    self::assertSame([1, 1], [$summary['total'], $summary['aparte']], 'Una repetida no cuenta como negocio perdido.');
    self::assertSame([1], array_column($summary['por_confirmar'], 'tarea'));
    // Si se reabre y se cierra otra vez, cuenta el último cierre y el anterior se conserva.
    $closures->recordFromStudy($this->task(), true, 'Estudio rechazado por la aseguradora', 7, '303', 1790004000);
    $summary = $closures->summary(1790000000, 1790009999, '101');
    self::assertSame([['codigo' => 'R07', 'nombre' => 'La aseguradora rechazó el estudio', 'total' => 1, 'porcentaje' => 100]], $summary['resultados']);
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_task_closures WHERE id_tarea = 1'));
    // La entrega la cierra sola (sin formulario): cuenta como arrendó con nosotros.
    $this->db->update('wp_jet_cct_tickets', ['estado_comercial' => 'Entregado', 'fecha_actualizacion' => 1790005000], ['_ID' => 2]);
    $this->db->insert('wp_jet_cct_tickets', ['_ID' => 3, 'fecha' => 1790000000, 'tema_ayuda' => 'Venta', 'estado_comercial' => 'Entregado', 'fecha_actualizacion' => 1790005000, 'id_empleado' => '101']);
    self::assertSame(['R07' => 1], array_column($closures->summary(1790000000, 1790009999, '101')['resultados'], 'total', 'codigo'), 'La 2 ya tiene su cierre (repetida).');
    $this->db->pdo()->exec("DELETE FROM wp_scm_task_closures WHERE id_tarea = 2");
    self::assertEqualsCanonicalizing(['R01' => 1, 'R07' => 1], array_column($closures->summary(1790000000, 1790009999, '101')['resultados'], 'total', 'codigo'), 'Venta no cuenta.');
    self::assertSame(0, array_sum(array_column($closures->summary(1790000000, 1790009999, '999')['resultados'], 'total')));
    $closures->recordFromStudy(['tema_ayuda' => 'Venta'] + $this->task(2), true, 'x', 7, '303', 1790004000);
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_task_closures'), 'La de venta no se registra.');
  }

  public function testPauseSaysIfItWasAgreedAndCountsRepeatedOnes(): void
  {
    $this->db->insert('wp_jet_cct_historial_del_ticket', ['_ID' => 50, 'id_ticket' => '1', 'fecha' => 1789000000, 'id_empleado' => 'cliente', 'respuesta' => 'Llámeme más adelante']);
    $pause = $this->closures()->preparePause(['pausa_acordada' => 'si', 'soporte_pausa' => 'h50', 'proxima_accion' => 'Llamarla para confirmar la mudanza'], 'Esperando documentos del cliente', 1791000000, 1, false, 1790000000);
    self::assertSame(['mensaje', '50'], [$pause['fila']['soporte_tipo'], $pause['fila']['soporte_id']], 'Lo acordado con el cliente lleva con qué se sabe.');
    self::assertSame(['P06', 'si', 1791000000], [$pause['fila']['motivo_codigo'], $pause['fila']['pausa_acordada'], $pause['fila']['fecha_retomar']]);
    foreach ([['pausa_acordada' => '', 'proxima_accion' => 'Llamarla'], ['pausa_acordada' => 'no', 'proxima_accion' => '']] as $wrong) {
      try {
        $this->closures()->preparePause($wrong, 'Otro', 1791000000, 1, false, 1790000000);
        self::fail('Debía rechazarse.');
      } catch (\InvalidArgumentException) {
        self::assertTrue(true);
      }
    }
    foreach ([[1790001000, 'Estado comercial actualizado de "Mostrando" a "Postergado".'], [1790002000, 'La tarea volvió a "Nuevo" (antes "Postergado"): se cumplió la fecha.'], [1790003000, 'Estado comercial actualizado de "Nuevo" a "Postergado".']] as [$at, $text]) {
      $this->db->insert('wp_jet_cct_notas_ticket', ['id_ticket' => '1', 'fecha' => $at, 'observacion' => $text]);
    }
    self::assertSame(2, $this->closures()->pausesInARow($this->task()));
    $this->db->insert('wp_jet_cct_historial_del_ticket', ['id_ticket' => '1', 'fecha' => 1790002500, 'id_empleado' => 'cliente', 'respuesta' => 'Sigo interesada']);
    self::assertSame(1, $this->closures()->pausesInARow($this->task()), 'Si el cliente respondió en el medio, empieza de nuevo.');
  }

  public function testARetryWithoutTalkingToTheClientIsShort(): void
  {
    $now = (int) strtotime('2026-12-23 10:00:00');
    $input = ['pausa_acordada' => 'desconocido', 'proxima_accion' => 'Volver a llamarlo en la tarde'];
    self::assertSame('desconocido', $this->closures()->preparePause($input, 'Sin respuesta del cliente por ahora', (int) strtotime('2026-12-29 07:00:00'), 1, false, $now)['fila']['pausa_acordada']);
    self::assertSame('', $this->closures()->preparePause(['pausa_acordada' => 'no'] + $input, 'Negociación pendiente', (int) strtotime('2027-02-15 07:00:00'), 1, false, $now)['fila']['soporte_tipo'], 'La pausa nuestra no lleva ese límite.');
    $this->expectExceptionMessage('es un reintento');
    $this->closures()->preparePause($input, 'Sin respuesta del cliente por ahora', (int) strtotime('2027-01-15 07:00:00'), 1, false, $now);
  }

  public function testWhoIsNotInTheTrialClosesAndPostponesAsBefore(): void
  {
    $now = (int) strtotime('2026-12-23 10:00:00');
    $row = $this->closures(false)->preparePause(['pausa_acordada' => 'desconocido', 'proxima_accion' => 'Volver a llamarlo'], 'Otro', (int) strtotime('2027-02-15'), 1, false, $now)['fila'];
    self::assertSame(['desconocido', ''], [$row['pausa_acordada'], $row['soporte_tipo']]);
    self::assertSame('', $this->closures(false)->preparePause(['pausa_acordada' => 'si', 'proxima_accion' => 'Volver a llamarlo'], 'Otro', (int) strtotime('2027-02-15'), 1, false, $now)['fila']['soporte_tipo']);
    $row = $this->closures(false)->prepareClose($this->task(), ['resultado' => 'R05', 'motivo_cierre' => 'Se cansó de esperar', 'motivo_fuente' => 'cliente'], false, '303', 303)['fila'];
    self::assertSame('', $row['revision']);
    self::assertArrayNotHasKey('soporte_tipo', $row, 'Queda por comprobar, no como cumplido.');
    self::assertTrue(TaskClosures::asksProof(new Settings($this->db), '1'), 'Nace en prueba con el funcionario 1.');
    self::assertFalse(TaskClosures::asksProof(new Settings($this->db), '303'));
    $policy = CommercialCallsDatabase::policy($this->db);
    $detail = ['ticket' => ['tema_ayuda' => 'Venta'] + $this->task(), 'timeline' => [], 'closure_form' => true];
    self::assertStringNotContainsString('name="soporte_pausa"', CommercialTicketModalView::render($detail, $policy, []));
    $html = CommercialTicketModalView::render($detail + ['asks_proof' => true], $policy, []);
    foreach (['name="soporte_pausa"', 'name="soporte_motivo"'] as $field) self::assertStringContainsString($field, $html);
  }

  public function testWhatTheClientSaidNeedsProofAndASecondReasonIsApart(): void
  {
    $this->db->insert('wp_jet_cct_historial_del_ticket', ['_ID' => 50, 'id_ticket' => '1', 'fecha' => 1790001000, 'id_empleado' => 'cliente', 'respuesta' => 'Llámeme más adelante']);
    $input = ['resultado' => 'R05', 'motivo_cierre' => 'Se cansó de esperar', 'motivo_fuente' => 'cliente'];
    $this->assertRejected('Elige el soporte', $input);
    self::assertSame(['mensaje', ''], [$this->close(['soporte_motivo' => 'h50'] + $input)['fila']['soporte_tipo'], $this->close(['soporte_motivo' => 'h50'] + $input)['fila']['revision']]);
    self::assertSame('pendiente', $this->close(['soporte_motivo' => 'ninguno'] + $input)['fila']['revision']);
    self::assertArrayNotHasKey('soporte_tipo', $this->close(['motivo_fuente' => 'consultor'] + $input)['fila'], 'Lo que creemos no lleva soporte.');
    $plan = $this->close(['soporte_motivo' => 'h50', 'motivo_secundario' => 'Recibió una mejor oferta económica'] + $input);
    self::assertSame(['M08', 'Recibió una mejor oferta económica'], [$plan['fila']['motivo_codigo'], $plan['fila']['motivo_secundario']]);
    $this->assertRejected('distinto del principal', ['soporte_motivo' => 'h50', 'motivo_secundario' => 'Se cansó de esperar'] + $input);
  }

  public function testRentTaskHasItsOwnCloseFormAndTheRestKeepTheirs(): void
  {
    $policy = CommercialCallsDatabase::policy($this->db);
    $render = fn(string $topic): string => CommercialTicketModalView::render(['ticket' => ['tema_ayuda' => $topic] + $this->task(), 'timeline' => [], 'proofs' => ['h50' => 'Mensaje <b>del</b> cliente']], $policy, []);
    $rent = $render('Arriendo');
    self::assertStringContainsString('name="resultado" required', $rent);
    self::assertStringContainsString('<option value="Motivo desconocido">', $rent);
    self::assertStringContainsString('Mensaje &lt;b&gt;del&lt;/b&gt; cliente', $rent);
    self::assertStringContainsString('name="pausa_acordada" required', $rent);
    self::assertMatchesRegularExpression('/name="token" value="[a-f0-9]{32}"/', $rent);
    self::assertStringNotContainsString('data-closure-form', $render('Venta'));
    self::assertStringNotContainsString('name="pausa_acordada"', $render('Captacion'));
  }

  /** Venta: mismos códigos con su texto, sin lo que solo existe en arriendo, y en prueba con una persona. */
  public function testSaleAsksTheSameWithItsOwnWords(): void
  {
    $this->db->update('wp_jet_cct_tickets', ['tema_ayuda' => 'Venta'], ['_ID' => 1]);
    $results = ClosureCatalog::results(ClosureCatalog::SALE);
    self::assertSame(['R02', 'R03', 'R04', 'R05', 'R06', 'R08', 'A01', 'A02'], array_keys($results));
    self::assertSame(['Compró directo con el propietario', 'Desistido'], array_slice($results['R02'], 0, 2));
    self::assertStringNotContainsStringIgnoringCase('arrend', json_encode($results, JSON_UNESCAPED_UNICODE));

    $groups = array_merge(...array_values(ClosureCatalog::reasonGroups([], [], [], ClosureCatalog::SALE)));
    self::assertContains('No le aprobaron el crédito', $groups);
    self::assertNotContains('No consiguió codeudor', $groups);
    self::assertNotContains('Decidió comprar', $groups);
    self::assertNotContains('No le aprobaron el crédito', array_merge(...array_values(ClosureCatalog::reasonGroups([]))));
    $pauses = ClosureCatalog::pauseOptions([], ClosureCatalog::SALE);
    self::assertContains('Esperando respuesta del banco', $pauses);
    self::assertNotContains('Está buscando codeudor', $pauses);
    self::assertSame(['M25', 'P17'], [ClosureCatalog::reasonCode('no le aprobaron el credito'), ClosureCatalog::pauseCode('Tiene que vender primero su inmueble')]);

    $this->assertRejected('Marcar inmueble vendido', ['resultado' => 'R01']);
    $this->assertRejected('Elige qué pasó', ['resultado' => 'R07']);
    $this->assertRejected('que ya compró', ['canal_confirmacion' => ''] + self::EXTERNAL);
    $plan = $this->close(['motivo_cierre' => 'No le aprobaron el crédito', 'canon_final' => '320.000.000'] + self::EXTERNAL);
    self::assertSame(['Desistido', 'M25', 320000000], [$plan['estado'], $plan['fila']['motivo_codigo'], $plan['fila']['canon_final']]);
    self::assertStringContainsString('Compró con otra inmobiliaria', $plan['nota']);
  }

  public function testSaleFormIsOnlyForTheTrialPersonAndSummariesDoNotMix(): void
  {
    $settings = new Settings($this->db);
    $sale = ['tema_ayuda' => 'Venta'] + $this->task();
    $trial = \SCM\Commercial\ModuleActivation::state($settings, \SCM\Commercial\ModuleActivation::SALES)['prueba'];
    self::assertTrue(ClosureCatalog::appliesTo($sale, $trial, $settings));
    self::assertFalse(ClosureCatalog::appliesTo($sale, 'otra-persona', $settings));
    self::assertTrue(ClosureCatalog::appliesTo($this->task(), 'otra-persona', $settings), 'Arriendo sigue igual para todos.');
    self::assertFalse(ClosureCatalog::appliesTo(['tema_ayuda' => 'Captacion'], $trial, $settings));

    $policy = CommercialCallsDatabase::policy($this->db);
    $html = CommercialTicketModalView::render(['ticket' => $sale, 'timeline' => [], 'closure_form' => true], $policy, []);
    foreach (['Ya no va a comprar', 'Barrio donde compró', 'Precio que pagó', 'Marcar vendido', 'name="pausa_acordada" required'] as $text) self::assertStringContainsString($text, $html);
    self::assertStringNotContainsString('Ya no va a arrendar', $html);

    $closures = $this->closures();
    $closures->record($this->task(), $this->close(self::EXTERNAL)['fila'], '303', 1790003000);
    $this->db->update('wp_jet_cct_tickets', ['tema_ayuda' => 'Venta'], ['_ID' => 2]);
    $closures->record(['tema_ayuda' => 'Venta'] + $this->task(2), ['resultado' => 'R05'] + TaskClosures::plain('cierre', 'Decidió arrendar en vez de comprar'), '303', 1790003000);
    self::assertSame(['R03' => 1], array_column($closures->summary(1790000000, 1790009999)['resultados'], 'total', 'codigo'));
    self::assertSame([['codigo' => 'R05', 'nombre' => 'Ya no va a comprar', 'total' => 1, 'porcentaje' => 100]], $closures->summary(1790000000, 1790009999, '', ClosureCatalog::SALE)['resultados']);
  }

  /** Cada cierre y postergación de venta queda una vez, aunque se haga con el formulario de siempre. */
  public function testPlainSaleEventsAreCountedOnceAndADateFixKeepsItsId(): void
  {
    $sale = ['tema_ayuda' => 'Venta'] + $this->task();
    $closures = $this->closures();
    $closures->record($sale, TaskClosures::plain('postergacion', 'Esperando respuesta del banco', 1791000000), '303', 1790003000);
    $closures->correctResume(1, 1792000000, 1790004000);
    $rows = $this->db->getResults('SELECT id, resultado, motivo_codigo, fecha_retomar, version, editado, pausa_acordada FROM wp_scm_task_closures');
    self::assertCount(1, $rows);
    self::assertSame(['', 'P16', 1792000000, 2, 1790004000, ''], [$rows[0]['resultado'], $rows[0]['motivo_codigo'], (int) $rows[0]['fecha_retomar'], (int) $rows[0]['version'], (int) $rows[0]['editado'], $rows[0]['pausa_acordada']]);
    $closures->record($sale, TaskClosures::plain('cierre', 'El cliente desistió'), '303', 1790005000);
    $closures->correctResume(1, 1793000000, 1790006000);
    self::assertSame(1792000000, (int) $this->db->getVar("SELECT MAX(fecha_retomar) FROM wp_scm_task_closures"), 'Con un cierre después ya no hay postergación que corregir.');
    self::assertSame([], $closures->summary(1790000000, 1790009999, '', ClosureCatalog::SALE)['resultados'], 'Sin el formulario no se sabe qué pasó con el cliente.');
  }
}
