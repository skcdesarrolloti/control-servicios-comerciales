<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\Captation\CaptationClosing;
use SCM\Commercial\Captation\CaptationHandoff;
use SCM\Commercial\Captation\CaptationReview;
use SCM\Commercial\Captation\CaptationTrial;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\FollowUp\FollowUpPolicy;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Api\CommercialActionRouter;
use SCM\Views\CommercialCaptationReviewView;

final class CaptationReviewTest extends TestCase
{
  private Database $db;
  private int $now;
  private array $session;
  /** @var list<array{tarea:int,nivel:int,motivo:string,supervisores:mixed}> */
  private array $notices = [];

  protected function setUp(): void
  {
    $this->session = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    foreach (['SCM_APP_SECRET' => 'secreto-de-prueba-de-al-menos-32-caracteres', 'SCM_VERSION' => 'test', 'SCM_BASE_URL' => 'https://panel.test/public'] as $name => $value) defined($name) || define($name, $value);
    $this->now = self::at('2026-12-21 10:00');
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_tickets (_ID INTEGER PRIMARY KEY, fecha INTEGER, fecha_actualizacion INTEGER, cct_modified TEXT, cct_created TEXT, tema_ayuda TEXT, estado TEXT, estado_comercial TEXT, estado_administrativo TEXT, id_empleado TEXT, nombre_empleado TEXT, solicitante TEXT, asunto TEXT, id_inmueble TEXT, id_inmueble_data TEXT, fecha_retomar INTEGER)');
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT, estado TEXT, tipo_captacion TEXT, fecha_publicacion INTEGER, fecha_captacion INTEGER, id_funcionario TEXT, id_ticket TEXT)');
    $pdo->exec('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_recaptaciones (_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_inmueble TEXT, id_ticket TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_historial_del_inmueble (_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_ticket TEXT, id_inmueble TEXT, tipo_reporte TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_historial_del_ticket (_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_ticket TEXT, respuesta TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT)');
    $pdo->exec('CREATE TABLE calendario_actividades (id INTEGER PRIMARY KEY, id_ticket INTEGER, fecha_fin TEXT, estado TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)');
    // SchemaInspector consulta information_schema (MySQL).
    $pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'fixture');
    $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
    $pdo->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
    $pdo->exec('CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT)');
    foreach ($pdo->query("SELECT name FROM main.sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
      $pdo->prepare('INSERT INTO information_schema.TABLES VALUES (?,?)')->execute(['fixture', $table]);
      foreach ($pdo->query('PRAGMA main.table_info(`' . $table . '`)')->fetchAll(PDO::FETCH_ASSOC) as $column) $pdo->prepare('INSERT INTO information_schema.COLUMNS VALUES (?,?,?)')->execute(['fixture', $table, $column['name']]);
    }
    $this->db = new Database($pdo);
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => 1, 'id_empleado' => '1', 'nombre' => 'Persona de Prueba', 'correo' => 'prueba@example.test', 'celular' => '3000000001', 'activo' => 'Si']);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->session;
  }

  private static function at(string $when): int
  {
    return (new \DateTimeImmutable($when, new \DateTimeZone('America/Bogota')))->getTimestamp();
  }

  /** @param array<string,mixed> $data */
  private function task(int $id, string $status, string $general, array $data = []): void
  {
    $at = self::at('2026-12-18 09:00');
    $this->db->insert('wp_jet_cct_tickets', $data + ['_ID' => $id, 'fecha' => self::at('2026-12-01 09:00'), 'fecha_actualizacion' => $at, 'cct_modified' => date('Y-m-d H:i:s', $at), 'tema_ayuda' => 'Captacion', 'estado' => $general, 'estado_comercial' => $status,
      'estado_administrativo' => 'En gestión', 'id_empleado' => '5', 'nombre_empleado' => 'Consultora Cinco', 'solicitante' => 'Ana Propietaria', 'id_inmueble' => '', 'id_inmueble_data' => '']);
  }

  private function property(string $code, string $type = 'Nueva', string $published = '2026-12-10', string $ticket = '', string $state = 'Publico'): void
  {
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => $code, 'estado' => $state, 'tipo_captacion' => $type, 'fecha_publicacion' => $published === '' ? 0 : self::at($published), 'id_funcionario' => '5', 'id_ticket' => $ticket]);
  }

  private function row(int $id): array
  {
    return $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$id]) ?? [];
  }

  private function review(string $only = ''): CaptationReview
  {
    return new CaptationReview($this->db, new Settings($this->db), $only, function (int $id, array $task, array $notice, ?array $supervisors): void {
      $this->notices[] = ['tarea' => $id, 'nivel' => $notice['nivel'], 'motivo' => $notice['motivo'], 'supervisores' => $supervisors];
    });
  }

  /** @return list<string> */
  private function found(?string $employee = null, array $input = []): array
  {
    return array_map(static fn(array $item): string => $item['tarea'] . ':' . $item['regla'] . ($item['codigo'] !== '' ? ':' . $item['codigo'] : ''), $this->review()->listing($input, $employee, $this->now)['rows']);
  }

  private function fails(string $message, \Closure $work): void
  {
    try {
      $work();
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString($message, $exception->getMessage());
      return;
    }
    self::fail('Debía rechazarlo: ' . $message);
  }

  public function testCapturedNeedsThePublishedPropertyAndTheRightKind(): void
  {
    $this->task(10, 'Por publicar', 'En proceso');
    $this->task(11, 'Captado', 'Cerrado');
    $this->property('84016');
    $this->property('84017', 'Recaptacion');
    $this->property('84018', 'Nueva', '');
    $this->property('84019', 'Nueva', '2026-12-10', '11');
    $closing = new CaptationClosing($this->db);
    $task = $this->row(10);
    $this->fails('Escribe el código del inmueble', fn() => $closing->prepare($task, 'Captado', []));
    $this->fails('No existe un inmueble', fn() => $closing->prepare($task, 'Captado', ['codigo_inmueble' => '99999']));
    $this->fails('todavía no se ha publicado', fn() => $closing->prepare($task, 'Captado', ['codigo_inmueble' => '84018']));
    $this->fails('ciérrala como Recaptado', fn() => $closing->prepare($task, 'Captado', ['codigo_inmueble' => '84017']));
    $this->fails('ciérrala como Captado', fn() => $closing->prepare($task, 'Recaptado', ['codigo_inmueble' => '84016']));
    $this->fails('ya se captó en la tarea #11', fn() => $closing->prepare($task, 'Captado', ['codigo_inmueble' => '84019']));

    $plan = $closing->prepare($task, 'Captado', ['codigo_inmueble' => ' #84016 ']);
    $closing->record($task, $plan, '1', $this->now);
    self::assertSame('84016', $this->row(10)['id_inmueble']);
    self::assertSame('En gestión', $this->row(10)['estado_administrativo']);
    self::assertSame('10', $this->db->getVar('SELECT id_ticket FROM wp_jet_cct_inmuebles WHERE codigo = ?', ['84016']));
    self::assertSame('10', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id = 84016 AND meta_key = 'id-ticket'"));
    self::assertSame('nueva', $this->db->getVar('SELECT tipo FROM wp_scm_captation_log WHERE id_tarea = 10'));
    // Ya ligada: no hay que volver a escribir el código.
    self::assertSame('84016', $closing->prepare($this->row(10), 'Captado', [])['inmueble']['codigo']);
  }

  public function testRepeatedNeedsTheOriginalAndOtherResultsAskNothing(): void
  {
    $this->task(20, 'Nuevo', 'Nuevo');
    $this->task(21, 'Nuevo', 'Nuevo');
    $this->task(22, 'Nuevo', 'Nuevo', ['tema_ayuda' => 'Arriendo']);
    $closing = new CaptationClosing($this->db);
    foreach (['', '20', '999'] as $value) $this->fails('tarea original', fn() => $closing->prepare($this->row(20), 'Duplicado', ['tarea_relacionada' => $value]));
    $this->fails('no es de captación', fn() => $closing->prepare($this->row(20), 'Duplicado', ['tarea_relacionada' => '22']));
    self::assertSame(22, $closing->prepare($this->row(20), 'Trasladado', ['tarea_relacionada' => '#22'])['tarea_relacionada'], 'Puede seguir en una tarea de otro tema.');
    $closing->record($this->row(20), $closing->prepare($this->row(20), 'Duplicado', ['tarea_relacionada' => '21']), '1', $this->now);
    $this->fails('esta es la original', fn() => $closing->prepare($this->row(21), 'Duplicado', ['tarea_relacionada' => '20']));
    self::assertSame('', $closing->prepare($this->row(20), 'Finalizado', [])['nota']);
    $this->fails('qué vas a hacer', fn() => CaptationClosing::nextStep(' ab '));
    self::assertSame('Llamarla en enero', CaptationClosing::nextStep(" <b>Llamarla</b>  en enero "));
  }

  public function testTheListFindsEachProblemOnceAndItLeavesWhenFixed(): void
  {
    $this->task(1, 'Captado', 'Cerrado');
    $this->db->insert('wp_jet_cct_historial_del_ticket', ['id_ticket' => '1', 'respuesta' => 'Su Inmueble C&oacute;digo <b> 91371 </b> ha sido publicado en nuestra p&aacute;gina web.']);
    $this->property('91371');
    $this->task(2, 'Contactado', 'Cerrado');
    $this->property('94419', 'Recaptacion', '2026-12-10', '2');
    $this->task(3, 'Contactado', 'Cerrado');
    $this->task(4, 'Duplicado', 'Cerrado');
    $this->task(5, 'Postergado', 'Postergado');
    $this->task(6, 'Postergado', 'Postergado', ['fecha_retomar' => self::at('2026-12-15')]);
    $this->task(7, 'Postergado', 'Postergado', ['fecha_retomar' => self::at('2027-01-15')]);
    $this->task(8, 'Contactado', 'En proceso');
    $this->db->insert('calendario_actividades', ['id' => 70, 'id_ticket' => 8, 'fecha_fin' => '2026-12-17 11:00:00', 'estado' => 'No']);
    $this->db->insert('calendario_actividades', ['id' => 71, 'id_ticket' => 8, 'fecha_fin' => '2026-12-28 11:00:00', 'estado' => 'No']);
    $old = self::at('2026-12-02 09:00');
    $this->task(9, 'Contactado', 'En proceso', ['fecha_actualizacion' => $old, 'cct_modified' => date('Y-m-d H:i:s', $old)]);
    $this->task(30, 'Desistido', 'Cerrado');
    $this->task(31, 'Contactado', 'Cerrado', ['fecha' => self::at('2025-11-01')]);
    $this->task(32, 'Captado', 'Cerrado', ['tema_ayuda' => 'Venta']);
    self::assertEqualsCanonicalizing(['1:sin_inmueble:91371', '2:publicada_sin_cerrar:94419', '3:estado_contradictorio', '4:sin_original', '5:sin_fecha_retomar', '6:retoma_vencida', '8:cita_sin_cumplir', '9:sin_proximo_paso'], $this->found());
    self::assertSame([], $this->found(''), 'Si no se sabe quién es, no ve nada.');
    self::assertSame([], $this->found('8'));
    self::assertSame(['5:sin_fecha_retomar'], $this->found(null, ['cr_regla' => 'sin_fecha_retomar']));
    self::assertSame(['2:publicada_sin_cerrar:94419'], $this->found(null, ['cr_q' => '94419']));

    $review = $this->review();
    $review->link(1, '91371', false, '1', null, $this->now);
    self::assertSame('Captado', $this->row(1)['estado_comercial']);
    $this->fails('ya no está por revisar', fn() => $review->link(2, '94419', false, '1', null, $this->now));
    $review->link(2, '94419', true, '1', null, $this->now);
    self::assertSame(['Cerrado', 'Recaptado', 'En gestión'], [$this->row(2)['estado'], $this->row(2)['estado_comercial'], $this->row(2)['estado_administrativo']], 'Recaptación: no cuenta para la meta.');
    $review->setOriginal(4, '3', '1', null, $this->now);
    $this->fails('Lo decide otra persona', fn() => $review->dismiss(3, 'estado_contradictorio', '', 'Está bien así', '5', null, $this->now));
    $review->dismiss(3, 'estado_contradictorio', '', 'Está bien así', '1', null, $this->now);
    self::assertEqualsCanonicalizing(['5:sin_fecha_retomar', '6:retoma_vencida', '8:cita_sin_cumplir', '9:sin_proximo_paso'], $this->found());
  }

  public function testNoticesGoOnceThenEscalateAndOldOnesStaySilent(): void
  {
    $this->task(1, 'Captado', 'Cerrado', ['id_empleado' => '1']);
    $review = $this->review('1');
    self::assertSame(0, $review->run($this->now)['avisos'], 'Lo que ya estaba no avisa.');
    $this->task(2, 'Captado', 'Cerrado', ['id_empleado' => '1']);
    $this->task(3, 'Captado', 'Cerrado', ['id_empleado' => '5']);
    $review->run($this->now + 300);
    $review->run($this->now + 600);
    self::assertSame([[2, 2]], array_map(static fn(array $n): array => [$n['tarea'], $n['nivel']], $this->notices), 'En prueba, solo las de esa persona y una sola vez.');
    // 16 horas hábiles después (dos días de trabajo) va a supervisión: en prueba, a la misma persona.
    $review->run(self::at('2026-12-23 09:00'));
    self::assertCount(1, $this->notices);
    $review->run(self::at('2026-12-23 11:00'));
    self::assertSame([2, 3], [$this->notices[1]['tarea'], $this->notices[1]['nivel']]);
    self::assertSame(['1'], array_column($this->notices[1]['supervisores'], 'id'));
    $review->run(self::at('2026-12-23 11:05'));
    self::assertCount(2, $this->notices);
    // Al corregirla se cierra sola.
    $this->property('84016');
    $this->review()->link(2, '84016', false, '7', null, $this->now);
    self::assertSame(1, $review->run(self::at('2026-12-23 11:10'))['resueltas']);

    $this->task(4, 'Contactado', 'En proceso', ['id_empleado' => '1']);
    $this->db->insert('calendario_actividades', ['id' => 70, 'id_ticket' => 4, 'fecha_fin' => '2026-12-21 11:00:00', 'estado' => 'No']);
    $review->run(self::at('2026-12-23 11:15'));
    self::assertSame([2, 3], array_column(array_slice($this->notices, 2), 'nivel'), 'Una cita sin cumplir avisa a los dos de una vez.');
  }

  public function testHandoffIsAcceptedOrGivenBack(): void
  {
    $this->task(1, 'Contactado', 'En proceso');
    $this->task(2, 'Contactado', 'En proceso', ['tema_ayuda' => 'Arriendo']);
    $trial = new CaptationHandoff($this->db, '1');
    self::assertFalse($trial->start($this->row(1), '8', 'Otro', 'Zona', '5', $this->now), 'En prueba, solo si la recibe esa persona.');
    self::assertFalse($trial->start($this->row(2), '1', 'Persona de Prueba', 'Zona', '5', $this->now), 'Solo captación.');
    self::assertFalse($trial->start($this->row(1), '1', 'Persona de Prueba', 'Zona', '1', $this->now), 'Quien se la asigna a sí mismo ya la aceptó.');
    self::assertTrue($trial->start($this->row(1), '1', 'Persona de Prueba', 'Zona norte', '5', $this->now));
    self::assertContains('1:traslado_por_aceptar', $this->found());
    $this->fails('Solo quien recibió', fn() => $trial->answer(1, '5', true, '', $this->now));
    $this->fails('por qué la devuelves', fn() => $trial->answer(1, '1', false, '', $this->now));
    self::assertStringContainsString('¿La aceptas?', CommercialCaptationReviewView::handoffBanner(1, $trial->pending(1), '1'));
    self::assertStringNotContainsString('data-captation-handoff-answer', CommercialCaptationReviewView::handoffBanner(1, $trial->pending(1), '5'));
    self::assertSame('5', $trial->answer(1, '1', false, 'No es mi zona', $this->now)['de']);
    self::assertNull($trial->pending(1));
    self::assertTrue($trial->start($this->row(1), '1', 'Persona de Prueba', 'Zona norte', '5', $this->now));
    self::assertFalse($trial->start($this->row(1), '8', 'Otro', 'Cambio', '5', $this->now));
    self::assertNull($trial->pending(1), 'Un traslado nuevo deja sin efecto el anterior.');
  }

  public function testTrialPermissionsAndWiring(): void
  {
    self::assertFalse(CaptationTrial::applies(['tema_ayuda' => 'Captación'], '5', '1'));
    self::assertFalse(CaptationTrial::applies(['tema_ayuda' => 'Captación'], '1', \SCM\Commercial\ModuleActivation::OFF), 'Apagado: se cierra como antes.');
    self::assertSame('1', CaptationTrial::scope(new Settings($this->db)), 'Nace en prueba.');
    self::assertSame(['revisadas' => 0, 'avisos' => 0, 'resueltas' => 0], $this->review(\SCM\Commercial\ModuleActivation::OFF)->run($this->now));
    self::assertTrue(CaptationTrial::applies(['tema_ayuda' => 'Recaptacion'], '1', '1'));
    self::assertFalse(CaptationTrial::applies(['tema_ayuda' => 'Venta'], '1', '1'));
    self::assertTrue(CaptationTrial::applies(['tema_ayuda' => 'Captacion'], '5', ''));
    self::assertContains(CaptationReview::VIEW, CommercialAccessPolicy::OPT_IN_VIEWS);
    self::assertArrayHasKey(CaptationReview::VIEW, CommercialAccessPolicy::SCOPED_VIEWS);
    self::assertContains(CaptationReview::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertContains(CaptationReview::EVENT, CommercialInternalNotifications::events());
    $router = (string) file_get_contents((string) (new \ReflectionClass(CommercialActionRouter::class))->getFileName());
    $script = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/commercial-captation.js');
    foreach (['commercial_captation_link', 'commercial_captation_original', 'commercial_captation_dismiss', 'commercial_captation_handoff'] as $action) {
      self::assertStringContainsString("'{$action}'", $router);
      self::assertStringContainsString('"' . $action . '"', $script);
    }
    $settings = new Settings($this->db);
    self::assertSame(16, CaptationReview::hours($settings));
    $view = FollowUpPolicy::from($settings)->view();
    FollowUpPolicy::save($settings, FollowUpPolicy::DEFAULTS, $view['horario'], 1, null, 8);
    self::assertSame(8, CaptationReview::hours(new Settings($this->db)));
    FollowUpPolicy::save($settings, FollowUpPolicy::DEFAULTS, $view['horario'], 1);
    self::assertSame(8, CaptationReview::hours(new Settings($this->db)), 'Guardar sin ese dato lo conserva.');
    $this->fails('de 1 a 240', fn() => FollowUpPolicy::save($settings, FollowUpPolicy::DEFAULTS, $view['horario'], 1, null, 0));
  }

  public function testThePageEscapesAndHidesActionsWithoutPermission(): void
  {
    $this->task(1, 'Captado', 'Cerrado', ['solicitante' => '<script>x</script>']);
    $page = function (array $grants): string {
      $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 7, 'scm_employee_id' => '7', 'scm_user_cargo' => '9', 'scm_user' => 'Prueba'];
      (new Settings($this->db))->set('commercial_permissions', ['9' => $grants]);
      return CommercialCaptationReviewView::page([], $this->db, new Settings($this->db), new CommercialAccessPolicy(new Settings($this->db), $this->db, ['13']), 'https://panel.test/public', $this->now);
    };
    $html = $page(['views' => [CaptationReview::VIEW], 'actions' => ['ver_ticket', CaptationReview::ACTION], 'scope' => [CaptationReview::VIEW => 'all']]);
    self::assertStringContainsString('Captada sin inmueble', $html);
    self::assertStringContainsString('data-captation-action="ligar"', $html);
    self::assertStringContainsString('En prueba.', $html);
    self::assertStringNotContainsString('<script>x', $html);
    self::assertStringNotContainsString('slate-', $html);
    $html = $page(['views' => [CaptationReview::VIEW], 'actions' => ['ver_ticket'], 'scope' => [CaptationReview::VIEW => 'all']]);
    self::assertStringNotContainsString('data-captation-action', $html);
    self::assertStringNotContainsString('data-captation-dialog', $html);
    self::assertStringContainsString('No hay captaciones por revisar', $page(['views' => [CaptationReview::VIEW], 'actions' => [], 'scope' => []]), 'Sin alcance de equipo solo ve lo suyo.');
    $fields = CommercialCaptationReviewView::closeFields(['84016']);
    self::assertStringContainsString('data-captation-for="Captado Recaptado" hidden', $fields);
    self::assertStringContainsString('value="84016"', $fields);
  }
}
