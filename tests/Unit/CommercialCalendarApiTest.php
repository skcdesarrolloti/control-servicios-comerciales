<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\Calendar\CalendarCommercialReport;
use SCM\Commercial\Calendar\CalendarMailer;
use SCM\Commercial\Calendar\CalendarReportCategories;
use SCM\Commercial\Calendar\CalendarStore;
use SCM\Commercial\Calendar\CalendarTransportZones;
use SCM\Commercial\Calendar\CommercialCalendarApi;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialSettingsService;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\SharedNotificationsBridge;

final class CommercialCalendarApiTest extends TestCase
{
  private const MINE_ONLY = ['9' => ['views' => ['calendario', 'abiertos'], 'actions' => [], 'subviews' => ['calendario' => ['mine']]]];
  private const TEAM = ['9' => ['views' => ['calendario', 'abiertos'], 'actions' => [], 'subviews' => ['calendario' => ['mine', 'team']]]];

  private array $previousSession;
  private Database $db;
  private Settings $settings;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  /** @param array<string,mixed> $permissions @param array<string,mixed> $saved */
  private function api(string $cargo, string $employee, array $permissions = [], array $saved = []): CommercialCalendarApi
  {
    $_SESSION = ['scm_user_cargo' => $cargo, 'scm_user_id' => 7, 'scm_employee_id' => $employee, 'scm_user' => 'Prueba'];
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'fixture');
    $pdo->sqliteCreateFunction('CONCAT', static fn(...$parts): string => implode('', array_map('strval', $parts)));
    $pdo->exec("ATTACH ':memory:' AS information_schema");
    $pdo->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
    $pdo->exec('CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT)');
    $schemas = [
      'wp_jet_cct_confi_sistema' => '_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT',
      'wp_jet_cct_funcionarios' => "_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, correo TEXT, correo_google TEXT, celular TEXT, id_cargo TEXT, id_sucursal TEXT, activo TEXT",
      'categorias_calendario' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT, color TEXT, descripcion TEXT, roles_notificar TEXT',
      'calendario_actividades' => "id INTEGER PRIMARY KEY AUTOINCREMENT, titulo TEXT, descripcion TEXT, fecha_inicio TEXT, fecha_fin TEXT, id_empleado TEXT, creado_por TEXT, id_categoria INTEGER, id_ticket INTEGER, origen_app TEXT, external_ref TEXT, google_event_id TEXT, meta_json TEXT, estado TEXT DEFAULT 'No', observacion TEXT, ubicacion TEXT, fue_trasladado TEXT DEFAULT 'No'",
      'calendario_recordatorios' => "id INTEGER PRIMARY KEY AUTOINCREMENT, titulo TEXT, mensaje TEXT, recordatorio_at TEXT, canal TEXT, estado TEXT, id_empleado TEXT, creado_por TEXT, id_evento INTEGER, id_tarea INTEGER, id_ticket INTEGER, id_categoria INTEGER, notification_queue_id INTEGER, origen_app TEXT, external_ref TEXT, google_event_id TEXT, meta_json TEXT",
      'registro_bloqueos' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, id_empleado TEXT, cantidad_pendientes INTEGER, fecha_registro TEXT',
      'wp_jet_cct_tickets' => '_ID INTEGER PRIMARY KEY, id_ticket TEXT, estado TEXT, estado_comercial TEXT, estado_administrativo TEXT, solicitante TEXT, correo_solicitante TEXT, id_empleado TEXT, nombre_empleado TEXT, tema_ayuda TEXT, id_inmueble TEXT, id_inmueble_data TEXT, fecha_actualizacion INTEGER, cct_modified TEXT, asunto TEXT, descripcion TEXT, celular_solicitante TEXT, inmueble TEXT, direccion TEXT, barrio TEXT, medio TEXT, prioridad TEXT, tuvo_seguimiento TEXT, fecha_seguimiento TEXT, fecha INTEGER, cct_created TEXT',
      'wp_jet_cct_historial_del_ticket' => '_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, id_ticket INTEGER, fecha INTEGER, nombre TEXT, correo TEXT, celular TEXT, respuesta TEXT, id_empleado TEXT, id_evento INTEGER, fue_editada TEXT',
      'wp_jet_cct_reportes_comerciales' => '_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, id_inmueble TEXT, fecha INTEGER, tipo_reporte TEXT, observacion TEXT, valor INTEGER, funcionario TEXT, id_empleado TEXT, id_ticket TEXT, id_cotizacion TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, sucursal TEXT, fecha_realizado INTEGER, fue_pagado TEXT, id_contrato TEXT, exportado TEXT, id_evento TEXT',
      'wp_jet_cct_historial_del_inmueble' => '_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, inmuebles_cotizados TEXT, id_empleado TEXT, id_inmueble TEXT, fecha INTEGER, tipo_reporte TEXT, observacion TEXT, funcionario TEXT, id_ticket TEXT, id_inmueble_data TEXT',
      'wp_jet_cct_cotizacion_inmuebles' => '_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_ticket INTEGER, inmuebles TEXT',
      'wp_jet_cct_inmuebles' => '_ID INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT, direccion TEXT, id_contrato_arrendamiento TEXT, id_ticket TEXT, barrio TEXT, ciudad TEXT, estado TEXT',
      'wp_jet_cct_barrios' => '_ID INTEGER PRIMARY KEY AUTOINCREMENT, barrio TEXT, ciudad TEXT',
      'wp_jet_cct_cargos' => '_ID INTEGER PRIMARY KEY, nombre_cargo TEXT',
      'wp_options' => 'option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT, option_value TEXT, autoload TEXT',
      'wp_posts' => 'ID INTEGER PRIMARY KEY, post_title TEXT, post_type TEXT, post_status TEXT',
      'wp_postmeta' => 'meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT',
    ];
    foreach ($schemas as $table => $schema) {
      $pdo->exec("CREATE TABLE `{$table}` ({$schema})");
      $pdo->prepare('INSERT INTO information_schema.TABLES VALUES (?,?)')->execute(['fixture', $table]);
      foreach ($pdo->query("PRAGMA table_info(`{$table}`)")->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $pdo->prepare('INSERT INTO information_schema.COLUMNS VALUES (?,?,?)')->execute(['fixture', $table, $column['name']]);
      }
    }
    $this->db = new Database($pdo);
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion' => Settings::FUNCTION_KEY, 'valor' => json_encode(['commercial_permissions' => $permissions, 'commercial_admin_cargos' => ['13'], 'commercial_calendar_cargos' => ['9']] + $saved, JSON_THROW_ON_ERROR)]);
    foreach ([['calendario_reportes_comerciales_cargos', '[9]'], ['valor_transporte', '4000']] as [$key, $value]) {
      $this->db->insert('wp_jet_cct_confi_sistema', ['funcion' => $key, 'valor' => $value, 'cct_status' => 'publish']);
    }
    foreach ([[1, '100', 'Ana', 'ana@skc.test', '9'], [2, '200', 'Luis', 'luis@skc.test', '9'], [3, '300', 'Gerencia', 'g@skc.test', '20']] as [$pk, $id, $name, $mail, $cargo]) {
      $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => $pk, 'id_empleado' => $id, 'nombre' => $name, 'correo' => $mail, 'celular' => '300', 'id_cargo' => $cargo, 'id_sucursal' => '1', 'activo' => 'Si']);
    }
    $this->db->insert('categorias_calendario', ['id' => 3, 'nombre' => 'Cita con cliente', 'color' => '#D50B8B']);
    $this->db->insert('categorias_calendario', ['id' => 8, 'nombre' => 'Mantenimiento', 'color' => '#0D4715']);
    $this->db->insert('categorias_calendario', ['id' => 50, 'nombre' => 'Sin usar', 'color' => '#000000']);
    $this->db->insert('categorias_calendario', ['id' => 26, 'nombre' => 'Captación', 'color' => '#16a34a']);
    $this->db->insert('categorias_calendario', ['id' => 40, 'nombre' => 'Precaptación en campo', 'color' => '#f59e0b']);
    // La tarea 5 tiene cotización: se le puede agendar cita con el cliente.
    $this->db->insert('wp_jet_cct_cotizacion_inmuebles', ['id_ticket' => 5, 'inmuebles' => '4501']);
    $this->db->insert('wp_jet_cct_tickets', ['_ID' => 5, 'id_ticket' => '777', 'estado' => 'Nuevo', 'estado_comercial' => 'Contactado', 'estado_administrativo' => 'Sin novedad', 'solicitante' => 'Laura', 'correo_solicitante' => 'l@test.co', 'id_empleado' => '100', 'nombre_empleado' => 'Ana', 'tema_ayuda' => 'Captacion']);
    $this->db->insert('wp_jet_cct_tickets', ['_ID' => 6, 'id_ticket' => '778', 'estado' => 'Nuevo', 'estado_comercial' => 'Contactado', 'estado_administrativo' => 'Por inspeccionar', 'solicitante' => 'Pedro', 'id_empleado' => '200', 'nombre_empleado' => 'Luis', 'tema_ayuda' => 'Avaluo']);
    $future = date('Y-m-d', strtotime('+3 days'));
    $this->db->insert('calendario_actividades', ['id' => 10, 'titulo' => 'Visita de Ana', 'descripcion' => 'Datos privados', 'ubicacion' => 'Manga', 'fecha_inicio' => $future . ' 09:00:00', 'fecha_fin' => $future . ' 10:00:00', 'id_empleado' => '100', 'id_categoria' => 3]);
    $this->db->insert('calendario_actividades', ['id' => 11, 'titulo' => 'Visita de Luis', 'descripcion' => 'Secreto de Luis', 'ubicacion' => 'Crespo', 'fecha_inicio' => $future . ' 11:00:00', 'fecha_fin' => $future . ' 12:00:00', 'id_empleado' => '200', 'id_categoria' => 3, 'id_ticket' => 6]);
    $this->db->insert('calendario_actividades', ['id' => 12, 'titulo' => 'Cita médica', 'fecha_inicio' => $future . ' 15:00:00', 'fecha_fin' => $future . ' 16:00:00', 'id_empleado' => '300', 'id_categoria' => 8]);
    $this->settings = new Settings($this->db);
    $store = new CalendarStore($this->db);
    $mailer = new CalendarMailer($store, [], new SharedNotificationsBridge($this->db, 'C:/no-existe'));
    return new CommercialCalendarApi($this->db, $this->settings, new CommercialAccessPolicy($this->settings, $this->db, ['13']), ['calendar_allowed_cargos' => ['9']], $mailer);
  }

  /** @return array<string,mixed> */
  private static function event(array $overrides = []): array
  {
    $day = date('Y-m-d', strtotime('+5 days'));
    return $overrides + ['titulo' => 'Visita', 'fecha_inicio' => $day . ' 09:00:00', 'fecha_fin' => $day . ' 10:00:00', 'id_empleado' => '100', 'id_categoria' => 3, 'ubicacion' => 'Manga'];
  }

  public function testGoogleCalendarIsNotAvailable(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    self::assertSame(400, $api->handle('iniciar_google_oauth', ['id_empleado' => '100'])['status']);
    self::assertSame(400, $api->handle('estado_google_oauth', ['id_empleado' => '100'])['status']);
    $created = $api->handle('crear_evento', self::event(['sincronizar_google' => '1']));
    self::assertSame(['id'], array_keys($created['data']));
  }

  public function testRequiresCalendarPermission(): void
  {
    $result = $this->api('9', '100', ['9' => ['views' => ['abiertos'], 'actions' => []]])->handle('listar_categorias', []);
    self::assertFalse($result['success']);
    self::assertSame(403, $result['status']);
  }

  public function testWithoutTeamOnlySeesOwnAgendaAndOthersAsBusy(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $own = $api->handle('listar_items_calendario', []);
    self::assertSame(['Visita de Ana'], array_column($own['data'], 'titulo'));

    $colleague = $api->handle('filtrar_eventos_admin', ['id_empleado' => '200']);
    self::assertSame('Ocupado', $colleague['data']['data'][0]['titulo']);
    self::assertArrayNotHasKey('descripcion', $colleague['data']['data'][0]);
    self::assertArrayNotHasKey('id_ticket', $colleague['data']['data'][0]);
    self::assertStringNotContainsString('Secreto', (string) json_encode($colleague));

    self::assertSame([], $api->handle('filtrar_eventos_admin', ['id_empleado' => '300'])['data']['data']);
    self::assertSame([], $api->handle('listar_pendientes_vencidos', ['id_empleado' => '200'])['data']);
  }

  public function testTeamSeesOnlyCalendarEmployees(): void
  {
    $titles = array_column($this->api('9', '100', self::TEAM)->handle('listar_items_calendario', [])['data'], 'titulo');
    self::assertSame(['Visita de Ana', 'Visita de Luis'], $titles);
  }

  public function testUnknownPersonSeesNothing(): void
  {
    $_SESSION['scm_user_id'] = 0;
    $api = $this->api('9', '', self::MINE_ONLY);
    $this->db->update('wp_jet_cct_funcionarios', ['id_empleado' => ''], ['_ID' => 1]);
    $_SESSION['scm_user_id'] = 999;
    self::assertSame([], $api->handle('listar_items_calendario', [])['data']);
  }

  public function testLinkingTaskKeepsStatusesAndLeavesHistoryWithRealEmployee(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $result = $api->handle('crear_evento', self::event(['id_ticket' => '5', 'es_cita' => 'si', 'estado_administrativo' => 'Por inspeccionar']));
    self::assertTrue($result['success'], $result['message']);
    $ticket = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 5');
    self::assertSame('Sin novedad', $ticket['estado_administrativo']);
    self::assertSame('Contactado', $ticket['estado_comercial']);
    self::assertSame('777', $ticket['id_ticket']);
    self::assertSame('En proceso', $ticket['estado']);
    $history = $this->db->getRow('SELECT * FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = 5');
    self::assertSame('100', $history['cct_author_id']);
    self::assertSame((int) $result['data']['id'], (int) $history['id_evento']);
    $event = $this->db->getRow('SELECT * FROM calendario_actividades WHERE id = ?', [$result['data']['id']]);
    self::assertSame('100', $event['creado_por']);
    self::assertSame('control-servicios-comerciales', $event['origen_app']);
  }

  public function testClosedTaskStaysClosedAndStatusNeedsPermission(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $this->db->update('wp_jet_cct_tickets', ['estado' => 'Cerrado'], ['_ID' => 5]);
    $api->handle('crear_evento', self::event(['id_ticket' => '5', 'estado_comercial' => 'Nuevo']));
    $ticket = $this->db->getRow('SELECT estado, estado_comercial FROM wp_jet_cct_tickets WHERE _ID = 5');
    self::assertSame('Cerrado', $ticket['estado']);
    self::assertSame('Contactado', $ticket['estado_comercial'], 'Sin permiso de cambiar estado no se modifica.');
  }

  public function testOnlyCommercialCategoriesCanBeUsed(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY, ['commercial_calendar_categories' => ['3']]);
    $denied = $api->handle('crear_evento', self::event(['id_categoria' => 8]));
    self::assertFalse($denied['success']);
    self::assertStringContainsString('no está habilitada', $denied['message']);
    self::assertTrue($api->handle('crear_evento', self::event())['success']);
  }

  public function testAssigningToColleagueNeedsTeamOrTheirVisibleTask(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    self::assertSame(403, $api->handle('crear_evento', self::event(['id_empleado' => '200']))['status']);
    self::assertTrue($api->handle('crear_evento', self::event(['id_empleado' => '200', 'id_ticket' => '5']))['success']);
    self::assertSame(403, $api->handle('crear_evento', self::event(['id_ticket' => '6']))['status'], 'La tarea es de otro funcionario.');
    self::assertSame(403, $api->handle('crear_evento', self::event(['id_empleado' => '300']))['status'], 'No está en los cargos del calendario.');
    self::assertSame(403, $api->handle('crear_eventos', ['eventos' => [self::event()], 'empleados' => ['100', '200']])['status']);
    self::assertTrue($this->api('9', '100', self::TEAM)->handle('crear_evento', self::event(['id_empleado' => '200']))['success']);
  }

  public function testOverdueEventsBlockUntilConfirmedAndAreLogged(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $this->db->insert('calendario_actividades', ['titulo' => 'Vieja', 'fecha_inicio' => '2026-01-01 09:00:00', 'fecha_fin' => '2026-01-01 10:00:00', 'id_empleado' => '100', 'id_categoria' => 3]);
    $blocked = $api->handle('crear_evento', self::event());
    self::assertFalse($blocked['success']);
    self::assertTrue($blocked['data']['bloqueado_vencidos']);
    self::assertSame(1, $blocked['data']['cantidad']);
    self::assertTrue($api->handle('crear_evento', self::event(['permitir_vencidos' => '1']))['success']);
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM registro_bloqueos'));
  }

  public function testOnlyThePermissionCreatesEventsInThePast(): void
  {
    $past = (new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota')))->modify('-1 day')->format('Y-m-d');
    $event = self::event(['fecha_inicio' => $past . ' 09:00:00', 'fecha_fin' => $past . ' 10:00:00']);
    $own = $this->api('9', '100', self::MINE_ONLY);
    $denied = $own->handle('crear_evento', $event);
    self::assertFalse($denied['success']);
    self::assertStringContainsString('una hora antes', $denied['message']);
    // Desde la tarea sí: la visita se hizo y no alcanzó a agendarse, y hay que poder cobrarla.
    self::assertTrue($own->handle('crear_evento', $event + ['id_ticket' => '5'])['success'], 'El evento de una tarea va en hora pasada.');
    self::assertTrue($own->handle('crear_eventos', ['eventos' => [$event + ['id_ticket' => '5']], 'empleados' => ['100']])['success']);

    $allowed = ['9' => ['views' => ['calendario', 'abiertos'], 'actions' => ['calendario_crear_pasado'], 'subviews' => ['calendario' => ['mine']]]];
    $api = $this->api('9', '100', $allowed);
    self::assertTrue($api->handle('crear_evento', $event)['success']);
    self::assertTrue($api->handle('crear_item_calendario', ['tipo_item' => 'evento', 'titulo' => 'Llaves', 'fecha_inicio' => $past . ' 11:00:00', 'id_empleado' => '100', 'id_categoria' => 3])['success']);
    // Los recordatorios en el pasado no tienen sentido: siguen con el límite.
    self::assertFalse($api->handle('crear_item_calendario', ['tipo_item' => 'recordatorio', 'titulo' => 'Llamar', 'recordatorio_at' => $past . ' 09:00:00', 'id_empleado' => '100'])['success']);
  }

  public function testCreatePastIsAnOptInCalendarAction(): void
  {
    self::assertContains('calendario_crear_pasado', CommercialAccessPolicy::OPT_IN_ACTIONS);
    $groups = (new \ReflectionClassConstant(\SCM\Views\CommercialDashboardView::class, 'PERMISSION_ACTION_GROUPS'))->getValue();
    self::assertContains('calendario_crear_pasado', $groups['Calendario']);
  }

  public function testToCloseListsOnlyEndedEventsStillInTime(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $at = static fn(string $modify): string => (new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota')))->modify($modify)->format('Y-m-d H:i:s');
    $add = fn(int $id, string $title, string $end, string $status = 'No', string $employee = '100') => $this->db->insert('calendario_actividades', ['id' => $id, 'titulo' => $title, 'fecha_inicio' => $end, 'fecha_fin' => $end, 'id_empleado' => $employee, 'id_categoria' => 3, 'estado' => $status]);
    $add(30, 'Termino hace una hora', $at('-1 hour'));
    $add(31, 'Vencido hace tres dias', $at('-3 days'));
    $add(32, 'Todavia no termina', $at('+1 hour'));
    $add(33, 'Ya realizado', $at('-1 hour'), 'Si');
    $add(34, 'De otro funcionario', $at('-1 hour'), 'No', '200');

    self::assertSame(['Termino hace una hora'], array_column($api->handle('listar_por_cerrar', ['id_empleado' => '100'])['data'], 'titulo'));
    self::assertSame(['Vencido hace tres dias'], array_column($api->handle('listar_pendientes_vencidos', ['id_empleado' => '100'])['data'], 'titulo'), 'Las dos listas no se mezclan.');
    self::assertSame([], $api->handle('listar_por_cerrar', ['id_empleado' => '200'])['data'], 'De un compañero solo se ve ocupado o libre.');

    $team = $this->api('9', '100', self::TEAM);
    $add(34, 'De otro funcionario', $at('-1 hour'), 'No', '200');
    self::assertSame(['De otro funcionario'], array_column($team->handle('listar_por_cerrar', ['id_empleado' => '200'])['data'], 'titulo'), 'Con permiso de equipo sí se ve.');
  }

  public function testCannotChangeSomeoneElsesEvent(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    self::assertSame(403, $api->handle('actualizar_evento', ['id' => 11, 'titulo' => 'x', 'id_categoria' => 3])['status']);
    self::assertSame(403, $api->handle('cambiar_estado', ['id_evento' => 11, 'observacion' => 'x'])['status']);
    self::assertSame(403, $api->handle('trasladar_evento', ['id_evento' => 11, 'fecha_inicio' => '2026-12-01 09:00', 'fecha_fin' => '2026-12-01 10:00', 'observacion' => 'x'])['status']);
    self::assertSame('Visita de Luis', $this->db->getVar('SELECT titulo FROM calendario_actividades WHERE id = 11'));
  }

  public function testMoveEventRequiresValidRange(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    self::assertFalse($api->handle('trasladar_evento', ['id_evento' => 10, 'fecha_inicio' => '2026-12-01 10:00', 'fecha_fin' => '2026-12-01 09:00', 'observacion' => 'x'])['success']);
    self::assertTrue($api->handle('trasladar_evento', ['id_evento' => 10, 'fecha_inicio' => '2026-12-01 09:00', 'fecha_fin' => '2026-12-01 10:00', 'observacion' => 'x'])['success']);
    self::assertSame('Si', $this->db->getVar('SELECT fue_trasladado FROM calendario_actividades WHERE id = 10'));
  }

  public function testCancelledEventIsNeitherDoneNorPendingAndLeavesTheReasonInTheTask(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $created = $api->handle('crear_evento', self::event(['id_ticket' => '5', 'es_cita' => 'si', 'titulo' => 'Cita · Tarea #777']));
    $id = (int) $created['data']['id'];

    self::assertFalse($api->handle('cancelar_evento', ['id_evento' => $id, 'motivo' => '  '])['success'], 'Sin motivo no se cancela.');
    self::assertSame(403, $api->handle('cancelar_evento', ['id_evento' => 11, 'motivo' => 'x'])['status'], 'El evento de otro funcionario no se cancela.');
    $cancelled = $api->handle('cancelar_evento', ['id_evento' => $id, 'motivo' => 'El cliente canceló la cita']);
    self::assertTrue($cancelled['success'], $cancelled['message']);
    $row = $this->db->getRow('SELECT estado, observacion FROM calendario_actividades WHERE id = ?', [$id]);
    self::assertSame(['estado' => 'Cancelado', 'observacion' => 'Cancelado: El cliente canceló la cita'], $row);
    self::assertSame('Sin novedad', $this->db->getVar('SELECT estado_administrativo FROM wp_jet_cct_tickets WHERE _ID = 5'));
    $history = (string) $this->db->getVar("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = 5 AND respuesta LIKE 'Evento cancelado%'");
    self::assertStringContainsString('Cita · Tarea #777', $history);
    self::assertStringContainsString('Motivo: El cliente canceló la cita', $history);

    self::assertFalse($api->handle('cancelar_evento', ['id_evento' => $id, 'motivo' => 'Otra vez'])['success'], 'Ya estaba cancelado.');
    $done = $api->handle('cambiar_estado', ['id_evento' => $id, 'observacion' => 'Realizado']);
    self::assertFalse($done['success'], 'Un evento cancelado no se marca realizado.');
    self::assertSame('Cancelado', $this->db->getVar('SELECT estado FROM calendario_actividades WHERE id = ?', [$id]));
    self::assertSame([], $api->handle('filtrar_eventos', ['id_ticket' => 5])['data'], 'No queda entre los pendientes de la tarea.');

    $this->db->insert('calendario_actividades', ['id' => 40, 'titulo' => 'Vieja', 'fecha_inicio' => '2026-01-01 09:00:00', 'fecha_fin' => '2026-01-01 10:00:00', 'id_empleado' => '100', 'id_categoria' => 3]);
    self::assertSame(['Vieja'], array_column($api->handle('listar_pendientes_vencidos', ['id_empleado' => '100'])['data'], 'titulo'));
    self::assertTrue($api->handle('cancelar_evento', ['id_evento' => 40, 'motivo' => 'No se sabe si se reprograma'])['success']);
    self::assertSame([], $api->handle('listar_pendientes_vencidos', ['id_empleado' => '100'])['data'], 'Cancelado no cuenta como vencido ni bloquea.');

    $this->db->update('calendario_actividades', ['estado' => 'Si'], ['id' => 10]);
    // Realizado: solo se ve. No se cancela, edita ni traslada.
    $doneCancel = $api->handle('cancelar_evento', ['id_evento' => 10, 'motivo' => 'Se marcó realizado por error']);
    self::assertFalse($doneCancel['success']);
    self::assertStringContainsString('solo se puede ver', (string) $doneCancel['message']);
    self::assertFalse($api->handle('trasladar_evento', ['id_evento' => 10, 'fecha_inicio' => '2026-12-20 09:00', 'fecha_fin' => '2026-12-20 10:00', 'observacion' => 'x'])['success']);
    self::assertFalse($api->handle('actualizar_evento', ['id' => 10, 'titulo' => 'Otro', 'id_categoria' => 3])['success']);
    self::assertSame('Si', $this->db->getVar('SELECT estado FROM calendario_actividades WHERE id = 10'));
    $this->db->insert('calendario_actividades', ['id' => 41, 'titulo' => 'Con reporte', 'fecha_inicio' => '2026-01-02 09:00:00', 'fecha_fin' => '2026-01-02 10:00:00', 'id_empleado' => '100', 'id_categoria' => 3, 'estado' => 'Si']);
    $this->db->insert('wp_jet_cct_reportes_comerciales', ['id_evento' => '41', 'tipo_reporte' => 'Visita', 'valor' => 4000]);
    $withReport = $api->handle('cancelar_evento', ['id_evento' => 41, 'motivo' => 'x']);
    self::assertFalse($withReport['success'], 'Con reporte comercial (transporte cobrado) no se cancela.');
    self::assertSame('Si', $this->db->getVar('SELECT estado FROM calendario_actividades WHERE id = 41'));
  }

  public function testInternalTaskEventsLeaveHistoryAndTransportKeepsTheAppointmentHour(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $day = date('Y-m-d', strtotime('+5 days'));
    $created = $api->handle('crear_evento', self::event(['id_ticket' => '5', 'es_cita' => 'no', 'titulo' => 'Elaboracion de Contrato · Tarea #777', 'meta' => ['modulo' => 'tarea', 'tipo' => 'evento']]));
    self::assertTrue($created['success'], $created['message']);
    $history = (string) $this->db->getVar('SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = 5');
    self::assertStringStartsWith('Evento agendado: Elaboracion de Contrato · Tarea #777', $history);

    $event = ['fecha_inicio' => $day . ' 15:30:00', 'meta' => ['transporte_minutos' => 30]];
    self::assertSame($day . ' 16:00:00', CalendarStore::appointmentStart($event), 'Al cliente se le da la hora de la cita, no la de salida.');
    self::assertSame($day . ' 15:30:00', CalendarStore::appointmentStart(['fecha_inicio' => $day . ' 15:30:00']));
    self::assertSame(240, CalendarStore::transportMinutes('999'));
  }

  public function testTaskKeysComeFromThePropertyOnTheWebsite(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble' => '4501'], ['_ID' => 5]);
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble' => '4501'], ['_ID' => 6]);
    foreach (['ubicacion-llaves' => 'Portería', 'contacto-llaves' => 'Don José', 'telefono-llaves' => '3001234567', 'en-donde' => serialize(['Con el propietario'])] as $key => $value) {
      $this->db->insert('wp_postmeta', ['post_id' => 4501, 'meta_key' => $key, 'meta_value' => $value]);
    }
    $keys = $api->handle('llaves_tarea', ['id_ticket' => 5])['data'];
    self::assertSame(['codigo' => '4501', 'ubicacion' => 'Portería', 'contacto' => 'Don José', 'telefono' => '3001234567', 'donde' => 'Con el propietario'], $keys);
    self::assertNull($api->handle('llaves_tarea', ['id_ticket' => 6])['data'], 'De una tarea que no ve, nada.');
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble' => ''], ['_ID' => 5]);
    self::assertNull($api->handle('llaves_tarea', ['id_ticket' => 5])['data'], 'Sin inmueble no hay llaves.');
  }

  public function testCommercialReportIsRequiredAndClosesTheEvent(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $this->db->insert('wp_posts', ['ID' => 4501, 'post_title' => 'Apartamento Manga', 'post_type' => 'inmuebles', 'post_status' => 'publish']);

    $missing = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Listo']);
    self::assertFalse($missing['success']);
    self::assertTrue($missing['data']['requiere_reporte']);

    $prepared = $api->handle('preparar_reporte_comercial', ['id_evento' => 10]);
    self::assertTrue($prepared['data']['habilitado']);
    self::assertSame('Visita', $prepared['data']['tipo_predeterminado']);
    self::assertSame(8000, $prepared['data']['valor_maximo']);

    $unanswered = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => ['tipo_reporte' => 'Visita', 'id_inmueble' => '4501']]);
    self::assertStringContainsString('cobrar transporte', $unanswered['message']);
    self::assertFalse($api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => ['tipo_reporte' => 'Visita', 'transporte' => 'ida', 'id_inmueble' => '']])['success'], 'Para cobrar transporte falta el inmueble');
    self::assertSame('No', $this->db->getVar('SELECT estado FROM calendario_actividades WHERE id = 10'));

    $found = $api->handle('buscar_inmuebles_reporte', ['id_evento' => 10, 'termino' => 'Manga']);
    self::assertSame('4501', $found['data'][0]['id']);
    self::assertArrayNotHasKey('correo_propietario', $found['data'][0]);

    $done = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => ['tipo_reporte' => 'Visita', 'transporte' => 'ida_vuelta', 'valor' => 999999, 'id_inmueble' => '4501']]);
    self::assertTrue($done['success'], $done['message']);
    self::assertSame('Si', $this->db->getVar('SELECT estado FROM calendario_actividades WHERE id = 10'));
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_reportes_comerciales WHERE id_evento = '10'"));
    self::assertSame(8000, (int) $this->db->getVar("SELECT valor FROM wp_jet_cct_reportes_comerciales WHERE id_evento = '10'"), 'El valor sale de la configuración, no del navegador.');
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble = 4501'));
  }

  public function testReportSearchFindsRentedPropertiesAndByOwner(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $this->db->insert('wp_posts', ['ID' => 4501, 'post_title' => 'Apartamento Manga', 'post_type' => 'inmuebles', 'post_status' => 'publish']);
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => '4501', 'estado' => 'Arrendado']);
    $this->db->insert('wp_postmeta', ['post_id' => 4501, 'meta_key' => 'propietario', 'meta_value' => 'Yesenis Morales']);
    foreach (['4501', 'Yesenis'] as $term) {
      $found = $api->handle('buscar_inmuebles_reporte', ['id_evento' => 10, 'termino' => $term])['data'];
      self::assertSame([['4501', 'Arrendado']], array_map(static fn(array $row): array => [$row['id'], $row['estado']], $found), $term);
    }
    self::assertTrue($api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Se fijó el aviso antes de recibirlo', 'reporte' => ['tipo_reporte' => 'Aviso', 'transporte' => 'ida', 'id_inmueble' => '4501']])['success']);
  }

  /** @return array<int,array{0:string,1:int}> */
  public static function transportChoices(): array
  {
    return [['no', 0], ['ida', 4000], ['ida_vuelta', 8000]];
  }

  #[\PHPUnit\Framework\Attributes\DataProvider('transportChoices')]
  public function testTransportChargeComesFromSharedConfiguration(string $choice, int $expected): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $this->db->insert('wp_posts', ['ID' => 4501, 'post_title' => 'Apartamento', 'post_type' => 'inmuebles', 'post_status' => 'publish']);
    self::assertTrue($api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => ['tipo_reporte' => 'Visita', 'transporte' => $choice, 'id_inmueble' => '4501']])['success']);
    self::assertSame($expected, (int) $this->db->getVar('SELECT valor FROM wp_jet_cct_reportes_comerciales'));
  }

  public function testFarZoneChargesItsConfiguredValueAndNamesTheZone(): void
  {
    $zones = [['id' => 'z0000abcd', 'nombre' => 'Zona industrial', 'valor' => 12000, 'barrios' => [1]], ['id' => 'z0000beef', 'nombre' => 'Zona norte', 'valor' => 10000, 'barrios' => [2]]];
    $api = $this->api('9', '100', self::MINE_ONLY, [CalendarTransportZones::SETTING => $zones]);
    foreach ([[1, 'Mamonal', 'Cartagena'], [2, 'Barcelona de Indias', 'Cartagena'], [3, 'Mamonal', 'Turbaco']] as [$id, $name, $city]) {
      $this->db->insert('wp_jet_cct_barrios', ['_ID' => $id, 'barrio' => $name, 'ciudad' => $city]);
    }
    $this->db->insert('wp_posts', ['ID' => 4501, 'post_title' => 'Bodega', 'post_type' => 'inmuebles', 'post_status' => 'publish']);
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => '4501', 'direccion' => 'Km 5', 'barrio' => 'mamonal', 'ciudad' => 'Cartagena']);
    $prepared = $api->handle('preparar_reporte_comercial', ['id_evento' => 10])['data'];
    self::assertSame([['id' => 'z0000abcd', 'nombre' => 'Zona industrial', 'valor' => 12000], ['id' => 'z0000beef', 'nombre' => 'Zona norte', 'valor' => 10000]], $prepared['zonas']);
    self::assertSame('z0000abcd', $api->handle('buscar_inmuebles_reporte', ['id_evento' => 10, 'termino' => 'Bodega'])['data'][0]['zona'], 'El barrio del inmueble trae su zona.');

    $base = ['tipo_reporte' => 'Visita', 'transporte' => 'zona', 'id_inmueble' => '4501', 'valor' => 999999];
    $this->db->update('wp_jet_cct_inmuebles', ['barrio' => 'Crespo'], ['codigo' => '4501']);
    self::assertStringContainsString('zona lejana', $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => $base + ['zona' => 'z9999ffff', 'trayecto' => 'ida']])['message'], 'Una zona que no existe no se cobra.');
    $this->db->update('wp_jet_cct_inmuebles', ['barrio' => 'mamonal'], ['codigo' => '4501']);
    self::assertStringContainsString('Zona industrial', $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => $base + ['zona' => 'z0000beef', 'trayecto' => 'ida']])['message'], 'El inmueble de un barrio de zona no se cobra con otra zona.');
    self::assertStringContainsString('trayecto', $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => $base + ['zona' => 'z0000abcd']])['message']);
    self::assertSame('No', $this->db->getVar('SELECT estado FROM calendario_actividades WHERE id = 10'));

    $done = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => $base + ['zona' => 'z0000abcd', 'trayecto' => 'ida_vuelta']]);
    self::assertTrue($done['success'], $done['message']);
    $row = $this->db->getRow('SELECT valor, observacion FROM wp_jet_cct_reportes_comerciales WHERE id_evento = ?', ['10']);
    self::assertSame(24000, (int) $row['valor'], 'Ida y vuelta: dos trayectos de la zona, no lo que mande el navegador.');
    self::assertSame('Visita al inmueble con el cliente · Transporte zona lejana: Zona industrial (ida y vuelta, $24.000)', $row['observacion']);
    self::assertSame('Visita al inmueble con el cliente', $this->db->getVar('SELECT observacion FROM calendario_actividades WHERE id = 10'), 'El evento guarda la observación tal cual.');
  }

  public function testZoneMatchesTheBarrioOfTheSameCity(): void
  {
    $zones = [['id' => 'z0000abcd', 'nombre' => 'Zona industrial', 'valor' => 12000, 'barrios' => [1]]];
    $barrios = [['id' => 1, 'nombre' => 'Mamonal', 'ciudad' => 'Cartagena'], ['id' => 3, 'nombre' => 'Mamonal', 'ciudad' => 'Turbaco']];
    self::assertSame('z0000abcd', CalendarTransportZones::zoneFor($zones, $barrios, ' MAMONAL ', 'cartagena'));
    self::assertSame('z0000abcd', CalendarTransportZones::zoneFor($zones, $barrios, 'Mamonal'), 'Sin ciudad, basta el nombre.');
    self::assertSame('', CalendarTransportZones::zoneFor($zones, $barrios, 'Mamonal', 'Turbaco'), 'El de otra ciudad no es de la zona.');
    self::assertSame('', CalendarTransportZones::zoneFor($zones, $barrios, ''));
  }

  public function testTransportZonesAreSavedWithStableIdsAndValidated(): void
  {
    $this->api('9', '100');
    $saved = CalendarTransportZones::save($this->settings, [['nombre' => '  Zona   norte ', 'valor' => '15.000', 'barrios' => ['2', '9']], ['id' => 'z0000abcd', 'nombre' => 'Mamonal', 'valor' => 12000, 'barrios' => [1]]], 7, [1, 2]);
    self::assertSame('Zona norte', $saved[0]['nombre']);
    self::assertSame(15000, $saved[0]['valor']);
    self::assertSame([2], $saved[0]['barrios'], 'Solo barrios que existen en Ubicaciones.');
    self::assertMatchesRegularExpression('/^z[0-9a-f]{8}$/', $saved[0]['id']);
    self::assertSame('z0000abcd', $saved[1]['id'], 'Renombrar no cambia el id.');
    self::assertSame($saved, CalendarTransportZones::all(new Settings($this->db)));
    foreach ([[['nombre' => 'A', 'valor' => 1000], ['nombre' => 'a', 'valor' => 2000]], [['nombre' => 'B', 'valor' => 0]], [['nombre' => '', 'valor' => 1000]], [['nombre' => 'C', 'valor' => 1000, 'barrios' => [1]], ['nombre' => 'D', 'valor' => 1000, 'barrios' => [1]]]] as $invalid) {
      try {
        CalendarTransportZones::save($this->settings, $invalid, 7);
        self::fail('Debió rechazar ' . json_encode($invalid));
      } catch (\InvalidArgumentException) {
        self::assertCount(2, CalendarTransportZones::all(new Settings($this->db)), 'Lo inválido no se guarda.');
      }
    }
  }

  public function testVisitWithoutTransportClosesWithoutProperty(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $done = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Cliente no pidió cobro', 'reporte' => ['tipo_reporte' => 'Visita', 'transporte' => 'no', 'id_inmueble' => '']]);
    self::assertTrue($done['success'], (string) $done['message']);
    self::assertSame(['0', ''], array_map('strval', array_values($this->db->getRow('SELECT valor, id_inmueble FROM wp_jet_cct_reportes_comerciales WHERE id_evento = ?', ['10']) ?? [])));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble'), 'Sin inmueble no hay historial del inmueble.');
  }

  public function testCategoryChargeModeComesFromConfiguration(): void
  {
    // Sin valor guardado: la regla de siempre.
    self::assertSame('inmueble', CalendarReportCategories::defaultMode(3, 'Visita'));
    self::assertSame('reporte', CalendarReportCategories::defaultMode(77, 'Captación en campo'));
    self::assertSame('no', CalendarReportCategories::defaultMode(8, 'Cita médica'));
    $api = $this->api('9', '100', self::MINE_ONLY);
    $settings = new Settings($this->db);
    // "Sí" (sin inmueble): se cobra transporte en Otras actividades sin elegir inmueble.
    CalendarReportCategories::save($settings, [3 => 'reporte'], 7);
    $prepared = $api->handle('preparar_reporte_comercial', ['id_evento' => 10])['data'];
    self::assertTrue($prepared['habilitado']);
    self::assertFalse($prepared['inmueble_obligatorio']);
    $done = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Llevé las llaves al cerrajero', 'reporte' => ['tipo_reporte' => 'Otras actividades', 'transporte' => 'ida', 'id_inmueble' => '']]);
    self::assertTrue($done['success'], (string) $done['message']);
    $this->expectException(\InvalidArgumentException::class);
    CalendarReportCategories::save($settings, [3 => 'siempre'], 7);
  }

  public function testCategoryMarkedNoClosesWithoutReport(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    // "No": la categoría deja de pedir reporte y se finaliza con la observación.
    CalendarReportCategories::save(new Settings($this->db), [3 => 'no'], 7);
    self::assertFalse($api->handle('preparar_reporte_comercial', ['id_evento' => 10])['data']['habilitado']);
    self::assertTrue($api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Realizado'])['success'], 'Sin reporte se finaliza con la observación.');
  }

  public function testEventWithoutTaskChoosesItsTaskWhenClosing(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $this->db->insert('wp_posts', ['ID' => 4501, 'post_title' => 'Apartamento', 'post_type' => 'inmuebles', 'post_status' => 'publish']);
    // El evento 10 se creó en el calendario sin tarea: se ofrecen las tareas abiertas de su funcionario (no las de otros).
    $prepared = $api->handle('preparar_reporte_comercial', ['id_evento' => 10])['data'];
    self::assertSame(['5'], array_column($prepared['tareas'], 'id'));
    self::assertSame('Laura', $prepared['tareas'][0]['solicitante']);
    self::assertTrue($api->handle('inmuebles_tarea_reporte', ['id_evento' => 10, 'id_ticket' => '5'])['success']);
    self::assertFalse($api->handle('inmuebles_tarea_reporte', ['id_evento' => 10, 'id_ticket' => '6'])['success'], 'La tarea de otro funcionario no se elige.');
    $base = ['tipo_reporte' => 'Visita', 'transporte' => 'ida', 'id_inmueble' => '4501'];
    self::assertFalse($api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => $base + ['id_ticket' => '6']])['success']);
    $done = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => $base + ['id_ticket' => '5']]);
    self::assertTrue($done['success'], (string) $done['message']);
    self::assertSame('5', (string) $this->db->getVar('SELECT id_ticket FROM wp_jet_cct_reportes_comerciales WHERE id_evento = ?', ['10']), 'El reporte queda con la tarea elegida.');
    self::assertSame('5', (string) $this->db->getVar('SELECT id_ticket FROM calendario_actividades WHERE id = 10'), 'El evento queda vinculado a la tarea.');
    // Un evento con tarea no ofrece elegir otra.
    self::assertArrayNotHasKey('tareas', $api->handle('preparar_reporte_comercial', ['id_evento' => 11])['data'] ?? []);
  }

  public function testCategoriesSayWhetherTheyChargeTransport(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $modes = array_column($api->handle('listar_categorias', [])['data'], 'cobro', 'id');
    self::assertSame('inmueble', $modes[3], 'La cita con cliente cobra con inmueble: se ofrece en la tarea.');
    self::assertSame('no', $modes[8], 'Mantenimiento no es de la tarea.');
  }

  public function testEventWithoutTaskTakesTheTaskOfTheCapturedProperty(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    // El inmueble 4501 lo ingresó la captación de la tarea 5 (id_ticket en jet_cct_inmuebles).
    $this->db->insert('wp_posts', ['ID' => 4501, 'post_title' => 'Apartamento', 'post_type' => 'inmuebles', 'post_status' => 'publish']);
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => '4501', 'direccion' => 'Manga', 'id_ticket' => '777']);
    $found = $api->handle('buscar_inmuebles_reporte', ['id_evento' => 10, 'termino' => '4501'])['data'];
    self::assertSame('5', $found[0]['tarea'], 'La búsqueda dice de qué tarea es el inmueble (por su número 777).');
    $done = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => ['tipo_reporte' => 'Visita', 'transporte' => 'ida', 'id_inmueble' => '4501']]);
    self::assertTrue($done['success'], (string) $done['message']);
    self::assertSame('5', (string) $this->db->getVar('SELECT id_ticket FROM wp_jet_cct_reportes_comerciales WHERE id_evento = ?', ['10']));
    self::assertSame('5', (string) $this->db->getVar('SELECT id_ticket FROM calendario_actividades WHERE id = 10'), 'El evento queda con la tarea del inmueble.');
  }

  public function testCaptacionEventWithoutTaskSuggestsTheOnlyOpenCaptacionTask(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $this->db->update('calendario_actividades', ['id_categoria' => 26], ['id' => 10]);
    $prepared = $api->handle('preparar_reporte_comercial', ['id_evento' => 10])['data'];
    self::assertSame('5', $prepared['tarea_sugerida'], 'La única tarea de captación abierta del funcionario viene elegida.');
  }

  public function testAVisitReportsSeveralPropertiesWithAHistoryEach(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    foreach ([4501, 4502, 4503] as $id) {
      $this->db->insert('wp_posts', ['ID' => $id, 'post_title' => 'Inmueble ' . $id, 'post_type' => 'inmuebles', 'post_status' => 'publish']);
    }
    // Los elegidos al agendar la cita vienen marcados al finalizar.
    $this->db->update('calendario_actividades', ['meta_json' => json_encode(['inmuebles' => ['4502', '4503']])], ['id' => 10]);
    $prepared = $api->handle('preparar_reporte_comercial', ['id_evento' => 10])['data'];
    self::assertSame(['4502', '4503'], $prepared['inmuebles_elegidos']);
    $tooMany = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita con el cliente a tres inmuebles', 'reporte' => ['tipo_reporte' => 'Visita', 'transporte' => 'ida', 'id_inmuebles' => ['1', '2', '3', '4', '5', '6']]]);
    self::assertStringContainsString('hasta 5', (string) $tooMany['message']);
    $done = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita con el cliente a tres inmuebles', 'reporte' => ['tipo_reporte' => 'Visita', 'transporte' => 'ida', 'id_inmueble' => '4501', 'id_inmuebles' => ['4501', '4502', '4503']]]);
    self::assertTrue($done['success'], (string) $done['message']);
    $report = $this->db->getRow('SELECT valor, id_inmueble, observacion FROM wp_jet_cct_reportes_comerciales WHERE id_evento = ?', ['10']);
    self::assertSame([4000, '4501'], [(int) $report['valor'], (string) $report['id_inmueble']], 'Un solo cobro de transporte.');
    self::assertStringContainsString('Inmuebles mostrados: #4501, #4502, #4503', (string) $report['observacion']);
    self::assertSame(['4501', '4502', '4503'], array_map('strval', array_column($this->db->getResults('SELECT id_inmueble FROM wp_jet_cct_historial_del_inmueble ORDER BY _ID'), 'id_inmueble')), 'Cada inmueble queda con su historial.');
  }

  public function testScheduleFromTaskListsItsPropertiesOnlyForWhoSeesTheTask(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $this->db->insert('wp_posts', ['ID' => 4501, 'post_title' => 'Apartamento', 'post_type' => 'inmuebles', 'post_status' => 'publish']);
    $rows = $api->handle('inmuebles_tarea', ['id_ticket' => 5]);
    self::assertTrue($rows['success']);
    self::assertSame(['4501'], array_column($rows['data'], 'id'), 'Los cotizados de la tarea.');
    self::assertArrayNotHasKey('correo_propietario', $rows['data'][0]);
    self::assertFalse($api->handle('inmuebles_tarea', ['id_ticket' => 6])['success'], 'La tarea de otro funcionario no.');
  }

  public function testTaskPropertiesComeFromEverySourceOfTheTask(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    foreach ([4501, 4502, 4503, 4504, 4505] as $code) {
      $this->db->insert('wp_posts', ['ID' => $code, 'post_title' => 'Inmueble ' . $code, 'post_type' => 'inmuebles', 'post_status' => 'publish']);
    }
    // Varios códigos en la tarea (en lista), uno por su fila interna, uno del formulario de WordPress y uno del historial.
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble' => '["4501", "4502"]', 'id_inmueble_data' => '900'], ['_ID' => 5]);
    $this->db->insert('wp_jet_cct_inmuebles', ['_ID' => 900, 'codigo' => '4503']);
    $this->db->insert('wp_postmeta', ['post_id' => 4504, 'meta_key' => 'id-ticket', 'meta_value' => '5']);
    $this->db->insert('wp_jet_cct_historial_del_inmueble', ['id_inmueble' => '4505', 'id_ticket' => '5', 'tipo_reporte' => 'Actualización']);
    $rows = $api->handle('inmuebles_tarea_reporte', ['id_evento' => 10, 'id_ticket' => '5'])['data'];
    $ids = array_column($rows, 'id');
    sort($ids);
    self::assertSame(['4501', '4502', '4503', '4504', '4505'], $ids);
  }

  public function testKeysAndSignReportTypesNeedThePropertyToCharge(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    CalendarReportCategories::save(new Settings($this->db), [8 => 'reporte'], 7);
    $this->db->update('categorias_calendario', ['nombre' => 'Entrega de llaves'], ['id' => 8]);
    $future = date('Y-m-d', strtotime('+3 days'));
    $this->db->insert('calendario_actividades', ['id' => 60, 'titulo' => 'Llevar llaves', 'fecha_inicio' => $future . ' 09:00:00', 'fecha_fin' => $future . ' 10:00:00', 'id_empleado' => '100', 'id_categoria' => 8]);
    $prepared = $api->handle('preparar_reporte_comercial', ['id_evento' => 60])['data'];
    self::assertSame(['Visita', 'Llaves', 'Aviso', 'Otras actividades'], $prepared['tipos_permitidos']);
    self::assertSame('Llaves', $prepared['tipo_predeterminado'], 'La categoría de llaves trae Llaves elegido.');
    $missing = $api->handle('cambiar_estado', ['id_evento' => 60, 'observacion' => 'Llevé las llaves al inmueble del cliente', 'reporte' => ['tipo_reporte' => 'Llaves', 'transporte' => 'ida', 'id_inmueble' => '']]);
    self::assertFalse($missing['success']);
    self::assertStringContainsString('inmueble', (string) $missing['message']);
    $other = $api->handle('cambiar_estado', ['id_evento' => 60, 'observacion' => 'Llevé las llaves al inmueble del cliente', 'reporte' => ['tipo_reporte' => 'Otras actividades', 'transporte' => 'ida', 'id_inmueble' => '']]);
    self::assertTrue($other['success'], (string) $other['message']);
  }

  public function testCaptacionWithoutIngresadoPropertyChargesWithTheVisitedAddress(): void
  {
    $api = $this->api('9', '100');
    // Tarea de captación sin inmueble ingresado, evento de visita (categoría que pide inmueble).
    $this->db->update('wp_jet_cct_tickets', ['id_empleado' => '100', 'tema_ayuda' => 'Captacion'], ['_ID' => 6]);
    $created = $api->handle('crear_evento', self::event(['id_ticket' => '6', 'id_categoria' => 3]));
    self::assertTrue($created['success'], (string) ($created['message'] ?? ''));
    $event = (int) $this->db->getVar('SELECT MAX(id) FROM calendario_actividades WHERE id_categoria = 3');
    $prepared = $api->handle('preparar_reporte_comercial', ['id_evento' => $event])['data'];
    self::assertTrue($prepared['captacion'], 'El formulario ofrece la dirección del inmueble por captar.');
    $report = ['tipo_reporte' => 'Visita', 'transporte' => 'ida', 'id_inmueble' => ''];
    $missing = $api->handle('cambiar_estado', ['id_evento' => $event, 'observacion' => 'Visita al propietario para captar la casa', 'reporte' => $report]);
    self::assertFalse($missing['success']);
    self::assertStringContainsString('dirección del inmueble visitado', (string) $missing['message']);
    $done = $api->handle('cambiar_estado', ['id_evento' => $event, 'observacion' => 'Visita al propietario para captar la casa', 'reporte' => $report + ['direccion_captacion' => 'Cra 45 #22-10, Manga']]);
    self::assertTrue($done['success'], (string) $done['message']);
    $row = $this->db->getRow('SELECT valor, id_inmueble, observacion FROM wp_jet_cct_reportes_comerciales WHERE id_evento = ?', [(string) $event]);
    self::assertSame([4000, ''], [(int) $row['valor'], (string) $row['id_inmueble']]);
    self::assertStringContainsString('Inmueble por captar: Cra 45 #22-10, Manga', (string) $row['observacion']);

    // Fuera de captación la dirección no reemplaza al inmueble.
    $this->db->update('wp_jet_cct_tickets', ['tema_ayuda' => 'Avaluo'], ['_ID' => 6]);
    self::assertTrue($api->handle('crear_evento', self::event(['id_ticket' => '6', 'id_categoria' => 3]))['success']);
    $visit = (int) $this->db->getVar('SELECT MAX(id) FROM calendario_actividades WHERE id_categoria = 3');
    self::assertFalse($api->handle('preparar_reporte_comercial', ['id_evento' => $visit])['data']['captacion']);
    $other = $api->handle('cambiar_estado', ['id_evento' => $visit, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => $report + ['direccion_captacion' => 'Cra 45 #22-10, Manga']]);
    self::assertFalse($other['success']);
    self::assertStringContainsString('Debes seleccionar un inmueble', (string) $other['message']);
  }

  public function testEveryReportNeedsToSayWhatWasDone(): void
  {
    foreach (['Realizado', 'Realizado.', 'realizado - ok', 'REALIZADO visita'] as $vague) {
      self::assertFalse(CalendarCommercialReport::describesActivity($vague), $vague);
    }
    self::assertTrue(CalendarCommercialReport::describesActivity('Realizado - visita con el cliente, le gustó'));
    $api = $this->api('9', '100', self::MINE_ONLY);
    $this->db->insert('wp_posts', ['ID' => 4501, 'post_title' => 'Apartamento', 'post_type' => 'inmuebles', 'post_status' => 'publish']);
    $vague = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Realizado', 'reporte' => ['tipo_reporte' => 'Visita', 'transporte' => 'ida', 'id_inmueble' => '4501']]);
    self::assertStringContainsString('Cuenta qué se hizo', $vague['message']);
    self::assertSame('No', $this->db->getVar('SELECT estado FROM calendario_actividades WHERE id = 10'), 'Sin decir qué se hizo no se cierra ni se cobra.');
    $free = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Realizado', 'reporte' => ['tipo_reporte' => 'Visita', 'transporte' => 'no', 'id_inmueble' => '']]);
    self::assertFalse($free['success'], 'Sin cobro tampoco basta "Realizado".');
    self::assertStringContainsString('Cuenta qué se hizo', (string) $free['message']);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_reportes_comerciales'));
    $done = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'El cliente no llegó; se reprograma', 'reporte' => ['tipo_reporte' => 'Visita', 'transporte' => 'no', 'id_inmueble' => '']]);
    self::assertTrue($done['success'], 'Sin cobro, contando qué pasó, se cierra con valor 0.');
  }

  public function testTransportCannotBeChargedWithoutConfiguredValue(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $this->db->insert('wp_posts', ['ID' => 4501, 'post_title' => 'Apartamento', 'post_type' => 'inmuebles', 'post_status' => 'publish']);
    $this->db->update('wp_jet_cct_confi_sistema', ['valor' => '0'], ['funcion' => 'valor_transporte']);
    $result = $api->handle('cambiar_estado', ['id_evento' => 10, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => ['tipo_reporte' => 'Visita', 'transporte' => 'ida', 'id_inmueble' => '4501']]);
    self::assertStringContainsString('no está configurado', $result['message']);
    self::assertSame('No', $this->db->getVar('SELECT estado FROM calendario_actividades WHERE id = 10'));
  }

  public function testEventWithoutReportClosesNormally(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $this->db->insert('calendario_actividades', ['id' => 20, 'titulo' => 'Mantenimiento', 'fecha_inicio' => '2026-12-01 09:00:00', 'fecha_fin' => '2026-12-01 10:00:00', 'id_empleado' => '100', 'id_categoria' => 8]);
    self::assertFalse($api->handle('preparar_reporte_comercial', ['id_evento' => 20])['data']['habilitado']);
    self::assertTrue($api->handle('cambiar_estado', ['id_evento' => 20, 'observacion' => 'Hecho'])['success']);
    self::assertSame('Hecho', $this->db->getVar('SELECT observacion FROM calendario_actividades WHERE id = 20'));
  }

  public function testReminderLifecycle(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $at = date('Y-m-d', strtotime('+2 days')) . ' 08:00:00';
    $created = $api->handle('crear_item_calendario', ['tipo_item' => 'recordatorio', 'titulo' => 'Llamar', 'recordatorio_at' => $at, 'id_empleado' => '100', 'recordatorio_canal' => 'whatsapp', 'aviso_minutos_antes' => 15]);
    self::assertTrue($created['success'], $created['message']);
    self::assertSame(15, $created['data']['meta']['aviso_minutos_antes']);
    self::assertSame('Recordatorio creado.', $created['message']);
    $id = (int) $created['data']['id'];
    self::assertTrue($api->handle('actualizar_recordatorio', ['id_recordatorio' => $id, 'titulo' => 'Llamar hoy', 'recordatorio_at' => $at])['success']);
    self::assertSame('Llamar hoy', $this->db->getVar('SELECT titulo FROM calendario_recordatorios WHERE id = ?', [$id]));
    self::assertTrue($api->handle('actualizar_recordatorio_estado', ['id_recordatorio' => $id, 'estado' => 'cancelado'])['success']);
    self::assertSame('cancelado', $this->db->getVar('SELECT estado FROM calendario_recordatorios WHERE id = ?', [$id]));
    self::assertFalse($api->handle('crear_item_calendario', ['tipo_item' => 'tarea', 'titulo' => 'x', 'id_empleado' => '100'])['success']);
  }

  public function testNothingIsCreatedMoreThanOneHourBeforeNow(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $at = static fn(string $change): string => (new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota')))->modify($change)->format('Y-m-d H:i:00');
    $event = static fn(string $start, string $end): array => self::event(['fecha_inicio' => $at($start), 'fecha_fin' => $at($end)]);
    $reminder = ['tipo_item' => 'recordatorio', 'titulo' => 'Llamar', 'id_empleado' => '100', 'recordatorio_canal' => 'whatsapp'];
    $eventCount = fn(): int => (int) $this->db->getVar('SELECT COUNT(*) FROM calendario_actividades');
    $reminderCount = fn(): int => (int) $this->db->getVar('SELECT COUNT(*) FROM calendario_recordatorios');
    $events = $eventCount();

    self::assertTrue($api->handle('crear_evento', $event('-50 minutes', '+10 minutes'))['success'], 'Dentro de la hora de margen se puede crear.');
    self::assertSame($events + 1, $eventCount());

    $tooOld = $api->handle('crear_evento', $event('-70 minutes', '-10 minutes'));
    self::assertFalse($tooOld['success']);
    self::assertStringContainsString('una hora antes', $tooOld['message']);
    self::assertFalse($api->handle('crear_eventos', ['eventos' => [$event('+1 day', '+25 hours'), $event('-3 days', '-71 hours')], 'empleados' => ['100']])['success']);
    self::assertFalse($api->handle('crear_item_calendario', ['tipo_item' => 'evento'] + $event('-2 hours', '-1 hour'))['success']);
    self::assertSame($events + 1, $eventCount(), 'Una fecha vencida en el lote no deja crear ninguna.');

    self::assertFalse($api->handle('crear_item_calendario', $reminder + ['recordatorio_at' => $at('-2 hours')])['success']);
    self::assertFalse($api->handle('crear_recordatorios', $reminder + ['fechas' => [$at('+1 day'), $at('-2 days')]])['success']);
    self::assertSame(0, $reminderCount());
    self::assertTrue($api->handle('crear_item_calendario', $reminder + ['recordatorio_at' => $at('-30 minutes')])['success']);
  }

  public function testRepeatingReminderCreatesOnePerDateOrNone(): void
  {
    $api = $this->api('9', '100', self::MINE_ONLY);
    $count = fn(): int => (int) $this->db->getVar('SELECT COUNT(*) FROM calendario_recordatorios');
    $base = ['titulo' => 'Llamar', 'id_empleado' => '100', 'recordatorio_canal' => 'whatsapp', 'aviso_minutos_antes' => 15, 'descripcion' => 'Propietario'];
    $days = array_map(static fn(int $day): string => date('Y-m-d', strtotime('+' . $day . ' days')) . ' 08:00:00', [1, 2, 3]);

    $created = $api->handle('crear_recordatorios', $base + ['fechas' => $days]);
    self::assertTrue($created['success'], $created['message']);
    self::assertSame(3, $created['data']['creados']);
    self::assertSame(3, $count());
    self::assertSame($days, $this->db->getCol('SELECT recordatorio_at FROM calendario_recordatorios ORDER BY recordatorio_at'));
    self::assertSame('Propietario', $this->db->getVar('SELECT mensaje FROM calendario_recordatorios WHERE recordatorio_at = ?', [$days[2]]));

    self::assertFalse($api->handle('crear_recordatorios', $base + ['fechas' => [$days[0], 'no es fecha']])['success']);
    self::assertFalse($api->handle('crear_recordatorios', $base + ['fechas' => []])['success']);
    self::assertFalse($api->handle('crear_recordatorios', $base + ['fechas' => array_fill(0, 401, $days[0])])['success']);
    self::assertFalse($api->handle('crear_recordatorios', ['id_empleado' => '200'] + $base + ['fechas' => $days])['success'], 'Sin permiso de equipo no se agenda a otro funcionario');
    self::assertSame(3, $count());
  }

  public function testSettingsManageCategoriesAndNeverDeleteOnesWithEvents(): void
  {
    $this->api('13', '300');
    $service = new CommercialSettingsService($this->db, $this->settings, new CommercialAccessPolicy($this->settings, $this->db, ['13']), []);
    $base = ['cargo_ids' => ['9'], 'category_ids' => ['3'], 'available_category_ids' => ['3', '8', '50']];
    $this->db->update('categorias_calendario', ['descripcion' => 'Del panel administrativo', 'roles_notificar' => '100'], ['id' => 8]);

    try {
      $service->save('calendario', $base + ['deleted_category_ids' => ['3'], 'categories' => []]);
      self::fail('Una categoría con eventos no se elimina.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('tiene eventos', $exception->getMessage());
    }
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM calendario_actividades WHERE id = 10'));

    $service->save('calendario', $base + [
      'deleted_category_ids' => ['50'],
      'categories' => [
        ['id' => '3', 'nombre' => 'Cita con cliente', 'color' => '#112233', 'comercial' => true, 'notificar' => ['300', '999', '300']],
        ['id' => '8', 'nombre' => 'Mantenimiento', 'color' => '#0D4715', 'comercial' => false],
        ['id' => '', 'nombre' => 'Feria', 'color' => '#445566', 'comercial' => true],
      ],
      'cita_category_id' => '3',
    ]);
    self::assertSame('#112233', $this->db->getVar('SELECT color FROM categorias_calendario WHERE id = 3'));
    self::assertSame('300', $this->db->getVar('SELECT roles_notificar FROM categorias_calendario WHERE id = 3'), 'Notificar a guarda solo funcionarios que existen, sin repetir.');
    self::assertSame('Del panel administrativo', $this->db->getVar('SELECT descripcion FROM categorias_calendario WHERE id = 8'), 'Sin descripción en la fila se conserva la que tenía.');
    self::assertSame('100', $this->db->getVar('SELECT roles_notificar FROM categorias_calendario WHERE id = 8'), 'Sin Notificar a en la fila se conserva el que tenía.');
    self::assertNull($this->db->getVar('SELECT id FROM categorias_calendario WHERE id = 50'));
    $feria = (string) $this->db->getVar("SELECT id FROM categorias_calendario WHERE nombre = 'Feria'");
    $loaded = $service->load('calendario')['calendario'];
    self::assertSame(['3', $feria], $loaded['category_ids']);
    self::assertArrayNotHasKey('notifications', $loaded, 'Los avisos del calendario no se configuran: siempre salen.');
    self::assertArrayNotHasKey('report_cargo_ids', $loaded, 'Los cargos que llenan reporte se marcan en Permisos.');
    self::assertSame('3', $loaded['cita_category_id']);
    self::assertSame(['100', '300', '200'], array_column($loaded['employees'], 'id'), 'Notificar a ofrece los funcionarios activos, por nombre.');

    $this->expectException(\InvalidArgumentException::class);
    $service->save('calendario', $base + ['categories' => [['id' => '', 'nombre' => 'feria', 'color' => '#000000']]]);
  }

  public function testEachCategorySaysWhichPanelUsesIt(): void
  {
    $api = $this->api('13', '100');
    $service = new CommercialSettingsService($this->db, $this->settings, new CommercialAccessPolicy($this->settings, $this->db, ['13']), []);
    // Sin nada guardado: lo que el panel comercial ofrecía queda en ambos y lo demás en inmobiliario.
    $this->settings->set(\SCM\Commercial\CommercialCalendarService::CATEGORY_SETTING, ['3', '26'], 1);
    $panels = array_column($service->load('calendario')['calendario']['categories'], 'panel', 'id');
    self::assertSame(['ambos', 'inmobiliario', 'ambos'], [$panels['3'], $panels['8'], $panels['26']]);

    $service->save('calendario', ['cargo_ids' => ['9'], 'category_ids' => [], 'available_category_ids' => [], 'categories' => [
      ['id' => '3', 'nombre' => 'Cita con cliente', 'color' => '#D50B8B', 'panel' => 'comercial'],
      ['id' => '8', 'nombre' => 'Mantenimiento', 'color' => '#0D4715', 'panel' => 'inmobiliario'],
      ['id' => '26', 'nombre' => 'Captación', 'color' => '#16a34a', 'panel' => 'ambos'],
    ]]);
    self::assertSame(['3' => 'comercial', '8' => 'inmobiliario', '26' => 'ambos'], \SCM\Commercial\Calendar\CalendarCategoryPanels::load($this->db), 'Queda en la fila compartida con el panel inmobiliario.');
    $loaded = $service->load('calendario')['calendario'];
    self::assertEqualsCanonicalizing(['3', '26'], $loaded['category_ids'], 'El panel comercial ofrece las de comercial y ambos.');
    self::assertSame('comercial', array_column($loaded['categories'], 'panel', 'id')['3']);
    $result = $api->handle('crear_evento', self::event(['id_categoria' => 8]));
    self::assertFalse($result['success'], 'Una categoría del panel inmobiliario no se usa en el comercial.');
  }

  public function testNewEventEmailCopiesTheCategoryNotifyList(): void
  {
    $this->api('13', '300');
    $this->db->update('categorias_calendario', ['roles_notificar' => '200, 300'], ['id' => 3]);
    $mailer = new class(new CalendarStore($this->db), [], new SharedNotificationsBridge($this->db, 'C:/no-existe')) extends CalendarMailer {
      /** @var array<int,array<int,string>> */
      public array $sent = [];
      protected function sendEmail(array $destinations, string $subject, string $title, string $body, string $module, string $dedupe, array $meta): void
      {
        $this->sent[] = $destinations;
      }
    };
    $mailer->newEvent(['id_empleado' => '100', 'titulo' => 'Visita', 'fecha_inicio' => '2030-01-02 09:00:00', 'fecha_fin' => '2030-01-02 10:00:00', 'id_categoria' => 3, 'notificar_funcionarios' => ['300']], 99);
    $to = $mailer->sent[0];
    sort($to);
    self::assertSame(['ana@skc.test', 'g@skc.test', 'luis@skc.test'], $to);
  }

  public function testStaffEventEmailsSayWhichEventAndWhichTask(): void
  {
    $this->api('13', '300');
    $mailer = new class(new CalendarStore($this->db), [], new SharedNotificationsBridge($this->db, 'C:/no-existe')) extends CalendarMailer {
      /** @var array<int,string> */
      public array $bodies = [];
      protected function sendEmail(array $destinations, string $subject, string $title, string $body, string $module, string $dedupe, array $meta): void
      {
        $this->bodies[] = $body;
      }
    };
    $event = ['id_empleado' => '100', 'titulo' => 'Visita', 'descripcion' => 'Llevar llaves', 'fecha_inicio' => '2030-01-02 09:00:00', 'fecha_fin' => '2030-01-02 10:00:00', 'id_categoria' => 3, 'id_ticket' => 5];
    $mailer->newEvent($event, 99);
    $mailer->eventMoved($event, 99);
    $mailer->newEvent(['id_ticket' => 0] + $event, 100);

    [$created, $moved, $withoutTask] = $mailer->bodies;
    self::assertStringContainsString('#99', $created);
    self::assertStringContainsString('Llevar llaves', $created);
    self::assertStringContainsString('#5 · Captacion', $created, 'Dice de qué tarea es el evento.');
    self::assertStringContainsString('Laura', $created);
    self::assertStringContainsString('abrir_tarea=5', $created, 'Con copias, el enlace solo abre la tarea.');
    self::assertStringContainsString('ticket_id=5.', $moved, 'A una sola persona va su enlace individual firmado.');
    self::assertStringNotContainsString('Tarea:', $withoutTask);
  }

  public function testInmobiliarioCasesAreScheduledFromTheirOwnPanel(): void
  {
    $api = $this->api('13', '100');
    $this->db->update('wp_jet_cct_tickets', ['estado_comercial' => ''], ['_ID' => 5]);
    $result = $api->handle('crear_evento', self::event(['id_ticket' => '5']));
    self::assertFalse($result['success']);
    self::assertStringContainsString('panel inmobiliario', $result['message']);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM calendario_actividades WHERE id_ticket = 5'));
  }

  public function testOnlyRentAndSaleTasksNeedAQuoteToSchedule(): void
  {
    $api = $this->api('9', '100');
    // Captación (y los demás temas): se agenda cualquier categoría sin cotización ni inmueble.
    $this->db->update('wp_jet_cct_tickets', ['id_empleado' => '100'], ['_ID' => 6]);
    self::assertTrue($api->handle('crear_evento', self::event(['id_ticket' => '6']))['success'], 'Cita en una tarea de avalúo sin cotización.');
    self::assertTrue($api->handle('crear_evento', self::event(['id_ticket' => '6', 'id_categoria' => 26]))['success'], 'Captación sin inmueble ingresado.');
    // Captación sin inmueble en la tarea: al cerrar no se limita y se puede buscar.
    $noProperty = (int) $this->db->getVar('SELECT MAX(id) FROM calendario_actividades WHERE id_categoria = 26');
    self::assertFalse($api->handle('preparar_reporte_comercial', ['id_evento' => $noProperty])['data']['solo_tarea']);

    // Con el inmueble ingresado en la tarea, se ofrece y solo se aceptan los de la tarea.
    $captacion = self::event(['id_ticket' => '6', 'id_categoria' => 26]);
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => '4601', 'direccion' => 'Crespo', 'id_ticket' => '6']);
    self::assertTrue($api->handle('crear_evento', $captacion)['success']);
    $this->db->insert('wp_posts', ['ID' => 4601, 'post_title' => 'Casa Crespo', 'post_type' => 'inmuebles', 'post_status' => 'draft']);
    $event = (int) $this->db->getVar('SELECT MAX(id) FROM calendario_actividades WHERE id_categoria = 26');
    $prepared = $api->handle('preparar_reporte_comercial', ['id_evento' => $event])['data'];
    self::assertTrue($prepared['inmueble_obligatorio']);
    self::assertSame(['4601'], array_column($prepared['inmuebles'], 'id'), 'Al cerrar se ofrece el inmueble ingresado de la tarea.');
    self::assertTrue($prepared['solo_tarea']);
    self::assertFalse($api->handle('buscar_inmuebles_reporte', ['id_evento' => $event, 'termino' => 'Manga'])['success']);
    $this->db->insert('wp_posts', ['ID' => 4999, 'post_title' => 'Otro inmueble', 'post_type' => 'inmuebles', 'post_status' => 'publish']);
    $other = $api->handle('cambiar_estado', ['id_evento' => $event, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => ['tipo_reporte' => 'Otras actividades', 'transporte' => 'no', 'id_inmueble' => '4999']]);
    self::assertFalse($other['success']);
    self::assertStringContainsString('no está relacionado con la tarea', $other['message']);
    self::assertTrue($api->handle('cambiar_estado', ['id_evento' => $event, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => ['tipo_reporte' => 'Otras actividades', 'transporte' => 'no', 'id_inmueble' => '4601']])['success']);

    // Arriendo y venta: sin cotización no se agenda nada desde la tarea, en ninguna categoría; con cotización, sí.
    $this->db->update('wp_jet_cct_tickets', ['tema_ayuda' => 'Arriendo'], ['_ID' => 6]);
    foreach ([3, 26, 40] as $category) {
      $blocked = $api->handle('crear_evento', self::event(['id_ticket' => '6', 'id_categoria' => $category]));
      self::assertFalse($blocked['success'], 'Categoría ' . $category . ' en arriendo sin cotización.');
      self::assertStringContainsString('cotización', $blocked['message']);
    }
    $this->db->update('wp_jet_cct_tickets', ['tema_ayuda' => 'Venta'], ['_ID' => 6]);
    self::assertFalse($api->handle('crear_evento', self::event(['id_ticket' => '6', 'id_categoria' => 40]))['success']);
    $this->db->insert('wp_jet_cct_cotizacion_inmuebles', ['id_ticket' => 6, 'inmuebles' => '4601']);
    self::assertTrue($api->handle('crear_evento', self::event(['id_ticket' => '6']))['success']);
    $this->db->delete('wp_jet_cct_cotizacion_inmuebles', ['id_ticket' => 6]);
    $this->db->update('wp_jet_cct_tickets', ['tema_ayuda' => 'Avaluo'], ['_ID' => 6]);

    // Precaptación en campo: se agenda sin cotización ni inmueble y se cobra transporte sin inmueble.
    self::assertTrue($api->handle('crear_evento', self::event(['id_ticket' => '6', 'id_categoria' => 40]))['success']);
    $field = (int) $this->db->getVar('SELECT MAX(id) FROM calendario_actividades WHERE id_categoria = 40');
    $prepared = $api->handle('preparar_reporte_comercial', ['id_evento' => $field])['data'];
    self::assertTrue($prepared['habilitado']);
    self::assertFalse($prepared['inmueble_obligatorio']);
    self::assertSame('Otras actividades', $prepared['tipo_predeterminado']);
    $done = $api->handle('cambiar_estado', ['id_evento' => $field, 'observacion' => 'Visita al inmueble con el cliente', 'reporte' => ['tipo_reporte' => 'Otras actividades', 'transporte' => 'ida', 'id_inmueble' => '']]);
    self::assertTrue($done['success'], (string) $done['message']);
    self::assertSame(4000, (int) $this->db->getVar('SELECT valor FROM wp_jet_cct_reportes_comerciales WHERE id_evento = ?', [(string) $field]));
  }

  public function testEventEmailsGoToTheOwnerWithTheRestInCopy(): void
  {
    self::assertSame(['to' => 'ana@skc.test', 'cc' => ['G@skc.test', 'luis@skc.test']], CalendarMailer::addressing(['ana@skc.test', 'G@skc.test', 'malo', 'g@skc.test', 'luis@skc.test']));
    self::assertNull(CalendarMailer::addressing([''])['to']);
  }

  public function testNonAdminCannotConfigure(): void
  {
    $this->api('9', '100', self::TEAM);
    $service = new CommercialSettingsService($this->db, $this->settings, new CommercialAccessPolicy($this->settings, $this->db, ['13']), []);
    $this->expectException(\RuntimeException::class);
    $service->save('calendario', ['cargo_ids' => ['9'], 'categories' => []]);
  }
}
