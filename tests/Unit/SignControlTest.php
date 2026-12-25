<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Signs\SignControl;
use SCM\Commercial\Signs\SignControlNotifier;
use SCM\Commercial\Signs\SignDates;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialSignControlView;

/** Fase 22: qué falta en cada aviso en fachada, desde cuándo, y los dos correos del día. */
final class SignControlTest extends TestCase
{
  private const NOW = 1798120000;
  private Database $db;
  /** @var array<string,mixed> */
  private array $previous;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 7, 'scm_employee_id' => '1007', 'scm_user_cargo' => '9'];
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $id = '_ID INTEGER PRIMARY KEY AUTOINCREMENT';
    foreach ([
      "wp_jet_cct_rutas ($id, ruta TEXT)", "wp_jet_cct_barrios ($id, barrio TEXT, ciudad TEXT, ruta_asignada TEXT, latitud TEXT, longitud TEXT)",
      "wp_jet_cct_inmuebles ($id, codigo TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, barrio TEXT, ciudad TEXT, direccion TEXT, ruta TEXT, estado TEXT, id_funcionario TEXT, funcionario TEXT, desea_aviso TEXT, presenta_aviso TEXT, fecha_retoque TEXT, fecha_aviso TEXT, fecha_captacion TEXT, cct_created TEXT, cct_modified TEXT, fecha_actualizacion TEXT)",
      "wp_jet_cct_retoques ($id, id_inmueble TEXT, tipo_aviso TEXT, pego_aviso TEXT, fecha TEXT)", 'wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT)',
      "wp_jet_cct_funcionarios ($id, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT, id_cargo TEXT)",
      "wp_jet_cct_confi_sistema ($id, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)",
    ] as $table) $pdo->exec('CREATE TABLE ' . $table);
    foreach (['1', '4', '5'] as $route) $pdo->exec("INSERT INTO wp_jet_cct_rutas (ruta) VALUES ('$route')");
    $pdo->exec("INSERT INTO wp_jet_cct_barrios (barrio, ciudad, ruta_asignada) VALUES ('Manga','Cartagena','4'), ('Boston','Cartagena','5'), ('Líbano','Cartagena','')");
    $pdo->exec("INSERT INTO wp_jet_cct_funcionarios (id_empleado, nombre, correo, activo) VALUES ('1','Persona Prueba','prueba@skc.test','Si'), ('1007','Mercadeo Uno','mercadeo@skc.test','Si'), ('1008','Gerencia','gerencia@skc.test','Si')");
    $this->db = new Database($pdo);
    $ago = static fn(int $days): string => (string) (self::NOW - $days * 86400);
    foreach ([
      // código, barrio, ruta, negocio, quiere, puesto, retoque, captación, consultor/a
      ['100', 'Manga', '4', 'Arriendo', 'Si', 'Si', $ago(50), '', '1007'], ['101', 'Manga', '4', 'Arriendo', 'Si', 'Si', $ago(10), '', '1007'], ['102', 'Manga', '1', 'Venta', 'Si', 'Si', $ago(90), '', '1008'],
      ['103', 'Manga', '1', 'Arriendo', 'Si', 'Si', $ago(3), '', '1008'], ['104', 'Boston', '5', 'Arriendo', 'Si', '', '', $ago(9), '1007'], ['105', 'Boston', '5', 'Arriendo', 'Si', '', '', $ago(2), '1007'],
      ['106', 'Boston', '5', 'Arriendo', 'Si', 'Si', $ago(40), '', '1008'], ['107', 'Boston', '5', 'Arriendo', 'Si', 'Si', '', '', '1008'], ['108', 'Líbano', '4', 'Arriendo', 'Si', 'Si', $ago(1), '', '1008'],
      ['109', 'Boston', '', 'Arriendo', 'Si', 'Si', $ago(1), '', '1008'], ['110', 'Otro sitio', '5', 'Arriendo', 'Si', 'Si', $ago(1), '', '1008'], ['111', 'Boston', '5', 'Arriendo', '', '', '', $ago(80), '1008'], ['112', 'Boston', '5', 'Arriendo', 'No', '', '', $ago(80), '1008'],
    ] as [$code, $barrio, $route, $business, $wants, $placed, $retouch, $captured, $employee]) {
      $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => $code, 'tipo_inmueble' => 'Casa', 'barrio' => $barrio, 'ciudad' => 'Cartagena', 'ruta' => $route, 'tipo_negocio' => $business, 'estado' => 'Publico', 'desea_aviso' => $wants, 'presenta_aviso' => $placed, 'fecha_retoque' => $retouch, 'fecha_captacion' => $captured, 'id_funcionario' => $employee, 'cct_modified' => '2026-01-01 00:00:00']);
    }
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  /** @return array<string,list<string>> código => motivos */
  private function reasons(): array
  {
    $out = [];
    foreach ((new SignControl($this->db))->cases(self::NOW)['filas'] as $item) $out[$item['codigo']] = array_column($item['motivos'], 'motivo');
    return $out;
  }

  /** @return array{0:Settings,1:SignControlNotifier,2:\ArrayObject<int,array{0:list<string>,1:string,2:string,3:array<string,mixed>}>} */
  private function notifier(string $mode = ''): array
  {
    $settings = new Settings($this->db);
    if ($mode !== '') $settings->set(ModuleActivation::SETTING, [ModuleActivation::SIGNS => ['modo' => $mode, 'prueba' => '1']]);
    $mails = new \ArrayObject();
    return [$settings, new SignControlNotifier($this->db, $settings, static function (array|string $to, string $subject, string $html, array $options) use ($mails): void { $mails->append([(array) $to, $subject, $html, $options]); }), $mails];
  }

  public function testEveryPropertyComesOnceWithAllItsReasonsMostLateFirst(): void
  {
    self::assertSame([
      '104' => ['atrasado'], '102' => ['vencido', 'otra_ruta'], '100' => ['vencido'], '105' => ['nuevo'], '106' => ['alerta'], '107' => ['sin_fecha'],
      '110' => ['sin_barrio'], '108' => ['barrio_sin_ruta'], '109' => ['sin_ruta'], '103' => ['otra_ruta'], '111' => [],
    ], $this->reasons(), 'El 101 está al día y el 112 no quiere aviso.');
    $listing = (new SignControl($this->db))->listing([], true, '', self::NOW);
    self::assertSame(['todos' => 10, 'vencidos' => 2, 'colocar' => 2, 'por_vencer' => 1, 'sin_fecha' => 1, 'ruta' => 5, 'definir' => 1, 'aceptados' => 0], $listing['counts']);
    self::assertSame([11, 10], [$listing['avisos'], $listing['total']]);
    self::assertSame(['102', '100'], array_column((new SignControl($this->db))->listing(['grupo_aviso' => 'vencidos'], true, '', self::NOW)['rows'], 'codigo'));
    self::assertSame(['102', '103'], array_column((new SignControl($this->db))->listing(['av_ruta' => '1'], true, '', self::NOW)['rows'], 'codigo'));
    self::assertFalse($this->hasTable(), 'Mirar no crea nada.');
  }

  private function hasTable(): bool { return $this->db->getVar("SELECT 1 FROM sqlite_master WHERE name = 'wp_scm_sign_incidents'") !== null; }

  public function testWhoOnlySeesTheirOwnNeverSeesTheRest(): void
  {
    $control = new SignControl($this->db);
    self::assertSame(['104', '100', '105'], array_column($control->listing(['id_funcionario' => '1008'], false, '1007', self::NOW)['rows'], 'codigo'), 'El filtro no abre lo de otra persona.');
    self::assertSame(0, $control->listing([], false, '', self::NOW)['total'], 'Sin saber quién es, nada.');
    $control->sync(self::NOW);
    self::assertSame([8, 2, null], [$control->pendingCount(true, ''), $control->pendingCount(false, '1007'), $control->pendingCount(false, '')]);
  }

  public function testRunningAgainDoesNotRepeatAndACorrectionClosesIt(): void
  {
    $control = new SignControl($this->db);
    self::assertSame(['abiertas' => 9, 'nuevas' => 9, 'cerradas' => 0], $control->sync(self::NOW), 'Lo que está a tiempo no se guarda como pendiente.');
    self::assertSame(['abiertas' => 9, 'nuevas' => 0, 'cerradas' => 0], $control->sync(self::NOW + 3600));
    $this->db->update('wp_jet_cct_inmuebles', ['fecha_retoque' => (string) self::NOW], ['codigo' => '100']);
    $this->db->update('wp_jet_cct_inmuebles', ['estado' => 'Arrendado'], ['codigo' => '104']);
    self::assertSame(['abiertas' => 7, 'nuevas' => 0, 'cerradas' => 2], $control->sync(self::NOW + 7200));
    self::assertSame(['100' => 'corregida', '104' => 'retirada'], array_column($this->db->getResults("SELECT codigo, cierre FROM wp_scm_sign_incidents WHERE estado = 'resuelta' ORDER BY codigo"), 'cierre', 'codigo'));
    // Otro ciclo del mismo código es otro pendiente; el anterior queda como terminó.
    self::assertSame(1, $control->sync(self::NOW + 46 * 86400)['nuevas'] >= 1 ? 1 : 0);
    self::assertSame(2, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_scm_sign_incidents WHERE codigo = '100' AND motivo = 'vencido'"));
  }

  public function testAnotherRouteOnPurposeStopsComingOutUntilItChanges(): void
  {
    $control = new SignControl($this->db);
    $control->sync(self::NOW);
    try {
      $control->accept('103', true, 'sí', '1007', self::NOW);
      self::fail('Debía pedir el motivo.');
    } catch (\InvalidArgumentException $error) {
      self::assertStringContainsString('Escribe por qué', $error->getMessage());
    }
    self::assertStringContainsString('sigue por la Ruta 1', $control->accept('103', true, 'Queda de paso <b>al Centro</b>', '1007', self::NOW));
    $listing = $control->listing(['grupo_aviso' => 'aceptados'], true, '', self::NOW);
    self::assertSame(['103', 'Queda de paso al Centro', '1007'], [$listing['rows'][0]['codigo'], $listing['rows'][0]['aceptado']['nota'], $listing['rows'][0]['aceptado']['quien']]);
    self::assertSame(4, $listing['counts']['ruta']);
    self::assertSame(0, $control->sync(self::NOW + 60)['cerradas'], 'Sigue aceptado.');
    self::assertSame('1', $this->db->getVar("SELECT ruta FROM wp_jet_cct_inmuebles WHERE codigo = '103'"), 'No cambia la ruta.');
    $this->db->update('wp_jet_cct_inmuebles', ['ruta' => '5'], ['codigo' => '103']);
    self::assertSame(['otra_ruta'], $this->reasons()['103'], 'Con otra ruta vuelve a salir.');
    $this->expectException(\InvalidArgumentException::class);
    $control->accept('101', true, 'No va por otra ruta', '1007', self::NOW);
  }

  public function testTheTwoMailsGoOnceADayAndInTrialOnlyToThatPerson(): void
  {
    [, $notifier, $mails] = $this->notifier();
    self::assertSame(2, $notifier->run(self::NOW)['correos']);
    self::assertSame(0, $notifier->run(self::NOW + 900)['correos'], 'Una vez al día.');
    foreach ($mails as [$to, $subject, $html, $options]) {
      self::assertSame(['prueba@skc.test'], $to);
      self::assertStringStartsWith('PRUEBA · ', $subject);
      self::assertStringContainsString('SKC SuCasa Inmobiliaria', $html);
      self::assertStringNotContainsStringIgnoringCase('tu cuenta', $html);
    }
    self::assertStringContainsString('4 avisos por atender', $mails[0][1]);
    self::assertStringContainsString('2 retoques vencidos, 2 avisos sin colocar, 1 por vencer, 1 sin fecha y 5 con la ruta por corregir', $mails[0][2]);
    self::assertStringContainsString('Ninguna ruta tiene responsable', $mails[1][2]);
    self::assertStringNotContainsString('más de un día sin atender', $mails[1][2], 'Se detectaron hoy.');

    $this->db->update('wp_jet_cct_inmuebles', ['fecha_retoque' => (string) (self::NOW - 45 * 86400)], ['codigo' => '101']);
    $notifier->run(self::NOW + 86400);
    self::assertCount(4, $mails);
    self::assertStringContainsString('Lo nuevo desde el resumen anterior', $mails[2][2]);
    self::assertStringContainsString('#101', $mails[2][2]);
    self::assertStringNotContainsString('#100<', $mails[2][2], 'El de ayer no se repite uno por uno.');
    self::assertStringContainsString('más de un día sin atender', $mails[3][2]);
  }

  public function testActiveItGoesToWhoIsMarkedAndOffNobodyHears(): void
  {
    [$settings, $notifier, $mails] = $this->notifier(ModuleActivation::ACTIVE);
    self::assertSame(0, $notifier->run(self::NOW)['correos'], 'Nadie marcado: no sale.');
    $settings->set(CommercialInternalNotifications::SETTING, [SignControlNotifier::TEAM => ['1007'], SignControlNotifier::MANAGEMENT => ['1008']]);
    self::assertSame(2, $notifier->run(self::NOW + 900)['correos']);
    self::assertSame([['mercadeo@skc.test'], ['gerencia@skc.test']], [$mails[0][0], $mails[1][0]]);
    self::assertStringNotContainsString('PRUEBA', $mails[0][1]);

    [, $off, $none] = $this->notifier(ModuleActivation::OFF);
    self::assertSame(['abiertas' => 0, 'nuevas' => 0, 'cerradas' => 0, 'correos' => 0], $off->run(self::NOW + 90000));
    self::assertCount(0, $none);
    self::assertContains(SignControlNotifier::TEAM, CommercialInternalNotifications::events());
    self::assertContains(SignControlNotifier::MANAGEMENT, CommercialInternalNotifications::events());
  }

  public function testTheMissingDateComesFromTheRegistryAndNothingElseChanges(): void
  {
    $old = self::NOW - 80 * 86400;
    foreach ([['107', 'Nuevo', 'Si', $old], ['107', 'Retoque', 'No', self::NOW], ['100', 'Retoque', 'Si', self::NOW]] as [$code, $type, $placed, $date]) $this->db->insert('wp_jet_cct_retoques', ['id_inmueble' => $code, 'tipo_aviso' => $type, 'pego_aviso' => $placed, 'fecha' => (string) $date]);
    $dates = new SignDates($this->db);
    self::assertSame(['107' => ['fechas' => ['fecha_aviso' => $old], 'origen' => 'registro de avisos']], $dates->missing(), 'El 100 ya tenía su fecha; un retoque que no se pegó no cuenta.');
    self::assertSame(1, $dates->complete());
    $row = $this->db->getRow("SELECT fecha_aviso, fecha_retoque, cct_modified FROM wp_jet_cct_inmuebles WHERE codigo = '107'") ?? [];
    self::assertSame([(string) $old, '', '2026-01-01 00:00:00'], array_map('strval', array_values($row)));
    self::assertSame(['vencido'], $this->reasons()['107'], 'Con su fecha se sabe que está vencido.');
    self::assertSame([], $dates->missing());

    $this->db->update('wp_jet_cct_inmuebles', ['fecha_aviso' => ''], ['codigo' => '107']);
    $this->db->pdo()->exec('DELETE FROM wp_jet_cct_retoques');
    $this->db->insert('wp_postmeta', ['post_id' => 107, 'meta_key' => 'fecha-retoque', 'meta_value' => (string) $old]);
    self::assertSame(['fechas' => ['fecha_retoque' => $old], 'origen' => 'ficha web'], $dates->missing(['107'])['107']);
    self::assertSame([], $dates->missing([]));
    self::assertStringContainsString('SignDates', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Commercial/CommercialPropertyEntryService.php'), 'También al ingresar el inmueble.');
  }

  public function testTheListOnlyComesOutForWhoShouldSeeIt(): void
  {
    $settings = new Settings($this->db);
    $settings->set('commercial_permissions', ['9' => ['views' => ['avisos'], 'actions' => []]]);
    $policy = new CommercialAccessPolicy(new Settings($this->db), $this->db, ['13']);
    self::assertFalse(CommercialSignControlView::requested(['vista' => 'resolver'], $policy, $settings), 'En prueba con otra persona.');
    self::assertSame([], CommercialSignControlView::menuCount($policy, $this->db, $settings));
    $settings->set(ModuleActivation::SETTING, [ModuleActivation::SIGNS => ['modo' => ModuleActivation::ACTIVE]]);
    self::assertTrue(CommercialSignControlView::requested(['vista' => 'resolver'], $policy, $settings));
    self::assertSame(['avisos.resolver' => 0], CommercialSignControlView::menuCount($policy, $this->db, $settings));

    $control = new SignControl($this->db);
    $all = ['registrar' => true, 'mapa' => true, 'rutas' => true];
    $html = CommercialSignControlView::render($control->listing([], true, '', self::NOW), ['busqueda' => '"><b>x'], true, ['1007' => 'Ana <i>'], $all, 'https://panel.test');
    self::assertStringContainsString('Ninguna ruta tiene responsable', $html);
    self::assertStringContainsString('aviso_tipo=Retoque&amp;aviso_codigo=100', $html);
    self::assertStringContainsString('aviso_tipo=Nuevo&amp;aviso_codigo=104', $html);
    self::assertStringContainsString('data-sign-control-accept="103"', $html);
    self::assertMatchesRegularExpression('/data-sign-control-move="109" data-barrio="2" data-route="3" data-label="Ruta 5"/', $html);
    self::assertStringNotContainsString('"><b>x', $html);
    self::assertStringNotContainsString('Ana <i>', $html);
    $own = CommercialSignControlView::render($control->listing([], false, '1007', self::NOW), [], false, [], ['registrar' => false, 'mapa' => false, 'rutas' => false], 'https://panel.test');
    self::assertStringContainsString('Mis avisos por resolver', $own);
    foreach (['data-sign-control-register', 'data-sign-control-accept', 'name="id_funcionario"', 'data-sign-control-alone'] as $mark) self::assertStringNotContainsString($mark, $own);
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/CommercialApiController.php');
    self::assertMatchesRegularExpression('/function signControlAccept\(array \$input\): never\s*\{\s*\$this->routesAccess/', $source);
  }
}
