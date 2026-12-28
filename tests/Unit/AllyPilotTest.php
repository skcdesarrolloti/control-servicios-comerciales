<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Contact\ContactBoard;
use SCM\Commercial\Contact\ContactPermissions;
use SCM\Commercial\Contact\ContactRestrictions;
use SCM\Commercial\Contact\MagazinePreference;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Pph\AllyPilot;
use SCM\Commercial\Pph\ClubPphService;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialClubPphPilotView;
use SCM\Views\CommercialClubPphView;
use Tests\Fixtures\CommercialNotificationsFixture;

/** Piloto de revisión del Club PPH y la revista Esencia como permiso aparte (fase 29). */
final class AllyPilotTest extends TestCase
{
  private array $previousSession;
  private Database $db;
  private Settings $settings;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialNotificationsFixture.php';
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  private function boot(bool $admin = true, string $mode = ModuleActivation::ACTIVE): ClubPphService
  {
    [$this->db, $policy] = CommercialNotificationsFixture::make($admin);
    $pdo = $this->db->pdo();
    $pdo->exec('DROP TABLE wp_jet_cct_confi_sistema');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT)');
    $pdo->exec('DROP TABLE wp_jet_cct_club_pph');
    $pdo->exec('CREATE TABLE wp_jet_cct_club_pph (_ID INTEGER PRIMARY KEY AUTOINCREMENT, ' . implode(' TEXT, ', ['cct_status', 'cct_modified', 'nombre', 'sexo', 'barrio_residencia', 'municipio', 'cumpleanos', 'fecha', 'telefono', 'indicativo', 'correo', 'documento', 'barrio_copropiedad', 'nombre_copropiedad', 'empleado', 'id_empleado', 'tarjeta_bienvenida', 'cargo', 'total_puntos', 'tiene_tarjeta', 'membresia', 'activo', 'total_referidos', 'informacion_completa', 'interesado_fondo', 'pertenece_fondo', 'puntos_fondo', 'observaciones']) . ' TEXT)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS skc_notification_queue (id INTEGER PRIMARY KEY, channel TEXT, destination TEXT, source_module TEXT, project_code TEXT, status TEXT, meta_json TEXT, last_error TEXT, updated_at TEXT)');
    foreach ([
      ['Rosa', 'Conjunto Candil Parque Heredia', 'Ternera', 'No', '2026-05-01', '900'],
      ['Mario', 'Edificio Mar', 'Manga', 'No', '2026-05-01', '900'],
      ['Mario P.', 'Edificio Mar', 'Manga', 'No', '2026-12-26', '901'],
      ['Nueva', 'Edificio Mar', 'Manga', 'No', '2026-12-27', '900'],
      ['Al día', 'Edificio Mar', 'Manga', 'Si', '2026-05-01', '900'],
      ['De otro barrio', 'Edificio Sol', 'Crespo', 'No', '2026-05-01', '900'],
    ] as $i => [$name, $building, $place, $mark, $since, $employee]) {
      $this->db->insert('wp_jet_cct_club_pph', ['_ID' => 100 + $i, 'nombre' => $name, 'cargo' => 'Portero', 'sexo' => 'Masculino', 'telefono' => '300111223' . $i, 'indicativo' => '+57', 'correo' => '', 'documento' => '0', 'barrio_residencia' => 'Manga', 'municipio' => 'Cartagena', 'tarjeta_bienvenida' => (string) (500 + $i),
        'cumpleanos' => '0', 'nombre_copropiedad' => $building, 'barrio_copropiedad' => $place, 'id_empleado' => $employee, 'empleado' => 'Ana Pérez', 'activo' => 'Si', 'tiene_tarjeta' => 'No', 'informacion_completa' => $mark, 'fecha' => (string) strtotime($since . ' 12:00:00')]);
    }
    $this->settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    $this->settings->set(ModuleActivation::SETTING, [ModuleActivation::PILOT => ['modo' => $mode, 'prueba' => '900'], ModuleActivation::PPH => ['modo' => ModuleActivation::ACTIVE, 'prueba' => '']], 1);
    return new ClubPphService($this->db, $policy, $this->settings, static fn() => null, static fn() => null);
  }

  /** @param array<string,mixed> $changes @return array<string,mixed> */
  private static function review(array $changes = []): array
  {
    $fields = ['cumpleanos' => ['valor' => '1961-05-02', 'estado' => 'confirmado']];
    foreach (['nombre' => 'Rosa', 'cargo' => 'Portero', 'telefono' => '3001112230', 'nombre_copropiedad' => 'Conjunto Candil Parque Heredia', 'barrio_copropiedad' => 'Ternera', 'sexo' => 'Masculino', 'barrio_residencia' => 'Manga', 'municipio' => 'Cartagena'] as $key => $value) $fields[$key] = ['valor' => $value, 'estado' => 'confirmado'];
    foreach ($changes['datos'] ?? [] as $key => $value) $fields[$key] = $value;
    unset($changes['datos']);
    return $changes + ['op' => 'revisar', 'id' => '100', 'token' => bin2hex(random_bytes(16)), 'resultado' => 'resuelta', 'campos' => json_encode($fields), 'vinculo' => 'sigue', 'canal' => 'whatsapp', 'fuente' => 'whatsapp', 'referencia' => 'Chat del lunes', 'proxima' => date('Y-m-d', strtotime('+60 days'))];
  }

  private function rejected(ClubPphService $service, array $input, string $why): void
  {
    try { $service->pilotSave($input); self::fail('Debió rechazar: ' . $why); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString($why, $exception->getMessage()); }
  }

  private function started(ClubPphService $service): void
  {
    $service->pilotSave(['op' => 'congelar']);
    $pilot = new AllyPilot($this->db);
    $pilot->start('2026-12-26', '900', max(time(), (int) strtotime('2026-12-26 08:00:00')));
  }

  public function testTheListIsFrozenOnceAndDoesNotFollowTheFile(): void
  {
    $service = $this->boot();
    $before = $service->pilot([]);
    self::assertSame([false, 3, ['parque heredia' => 1, 'manga' => 2, 'castillogrande' => 0]], [$before['guardada'], $before['candidatas'], $before['por_grupo']]);
    self::assertStringContainsString('El documento de gerencia habla de 221', CommercialClubPphPilotView::board($before));
    self::assertStringContainsString('Lista guardada con 3 fichas', $service->pilotSave(['op' => 'congelar']));
    $this->rejected($service, ['op' => 'congelar'], 'ya está guardada');
    $this->db->pdo()->exec("UPDATE wp_jet_cct_club_pph SET informacion_completa = 'Si', barrio_copropiedad = 'Crespo' WHERE _ID = 101");
    $this->db->pdo()->exec('DELETE FROM wp_jet_cct_club_pph WHERE _ID = 102');
    self::assertSame(3, $service->pilot([])['conteos']['todas']);
    self::assertStringContainsString('ya no existe en el Club', CommercialClubPphPilotView::board($service->pilot([])));
    self::assertStringContainsString('Falta decir', (function () use ($service): string { try { $service->pilotSave(self::review()); } catch (\InvalidArgumentException $exception) { return $exception->getMessage(); } return ''; })(), 'Sin fecha de inicio no se revisa.');
  }

  public function testAReviewNeedsEverythingConfirmedAndOnlyTouchesWhatChanged(): void
  {
    $service = $this->boot();
    $this->started($service);
    $row = $service->find(100);
    CommercialClubPphPilotView::form($service->pilotForm(100));
    self::assertSame(3, $service->pilot([])['conteos']['por_revisar'], 'Abrir la ventana no cuenta.');
    foreach ([
      'falta confirmar: sexo' => ['datos' => ['sexo' => ['valor' => 'Masculino', 'estado' => '']]],
      'marca que lo confirmó' => ['datos' => ['municipio' => ['valor' => 'Turbaco', 'estado' => '']]],
      'está mal escrito' => ['datos' => ['telefono' => ['valor' => '30011', 'estado' => 'confirmado']]],
      'Su ficha ya tiene' => ['datos' => ['sexo' => ['valor' => '', 'estado' => 'prefiere_no_informar']]],
      'no se puede dejar sin decir' => ['datos' => ['telefono' => ['valor' => '', 'estado' => 'prefiere_no_informar']]],
      'por dónde se le encuentra' => ['canal' => ''],
      'hace falta un correo' => ['canal' => 'email'],
      'trabaja en la propiedad' => ['vinculo' => ''],
      'dónde quedó' => ['referencia' => ''],
      'fecha futura' => ['proxima' => '2020-01-01'],
      'cómo quedó' => ['resultado' => 'abierta'],
      'qué se intentó' => ['resultado' => 'no_contactable'],
      'ya está en otra ficha' => ['datos' => ['telefono' => ['valor' => '3001112231', 'estado' => 'confirmado']]],
    ] as $why => $wrong) $this->rejected($service, self::review($wrong), $why);
    self::assertSame($row, $service->find(100));
    $input = self::review();
    self::assertStringContainsString('Se corrigió en la ficha: cumpleaños', $service->pilotSave($input));
    self::assertSame('Ya estaba guardada.', $service->pilotSave($input), 'Repetir la petición no duplica.');
    $after = $service->find(100);
    self::assertSame(['cct_modified', 'cumpleanos'], array_keys(array_diff_assoc($after, $row)));
    $saved = $this->db->getRow('SELECT * FROM wp_scm_pph_reviews');
    self::assertStringNotContainsString('3001112230', implode('|', $saved), 'Queda la huella, no el dato.');
    self::assertSame('cumpleanos', $saved['corregidos']);
    $file = $service->listing(['pp_q' => 'Rosa'])['rows'][0]['ficha'];
    self::assertSame(['confirmado', 'confirmado'], [$file['campos']['telefono']['estado'], $file['campos']['cumpleanos']['estado']]);
    $this->db->pdo()->exec("UPDATE wp_jet_cct_club_pph SET telefono = '3009998877' WHERE _ID = 100");
    self::assertSame('sin_verificar', $service->pilotForm(100)['ficha']['campos']['telefono']['estado'], 'Un dato que cambia después vuelve a quedar sin confirmar.');
    self::assertSame(1, $service->pilot([])['conteos']['resueltas']);
    self::assertSame('informacion_completa', array_key_exists('informacion_completa', $after) && $after['informacion_completa'] === 'No' ? 'informacion_completa' : '', 'La marca de antes no se toca.');
  }

  public function testPreferringNotToSayIsAnAnswerAndRepeatedFilesStay(): void
  {
    $service = $this->boot();
    $this->started($service);
    $service->pilotSave(self::review(['datos' => ['cumpleanos' => ['valor' => '', 'estado' => 'prefiere_no_informar']]]));
    $row = $service->listing(['pp_q' => 'Rosa'])['rows'][0];
    self::assertSame(['prefiere_no_informar', false], [$row['ficha']['campos']['cumpleanos']['estado'], $row['ficha']['alerta']], 'No sigue saliendo como incompleta.');
    $twin = ['id' => '102', 'resultado' => 'repetida', 'nota' => 'Mismo celular y mismo turno'];
    $this->rejected($service, self::review($twin), 'tarjeta de la otra ficha');
    $service->pilotSave(self::review($twin + ['tarjeta' => '501']));
    self::assertSame(101, (int) $this->db->getVar("SELECT repetida_de FROM wp_scm_pph_reviews WHERE resultado = 'repetida'"));
    self::assertNotNull($service->find(102));
    $this->rejected($service, self::review(['id' => '101', 'resultado' => 'repetida', 'nota' => 'La misma persona', 'tarjeta' => '502']), 'ya está anotada como repetida');
    $service->pilotSave(self::review(['id' => '101', 'resultado' => 'salio', 'nota' => 'Dijo que se retira']));
    self::assertSame('Si', $service->find(101)['activo'], 'La afiliación no cambia sola.');
    $service->pilotSave(['op' => 'quitar', 'id' => '101', 'motivo' => 'Era otra persona']);
    self::assertSame([1, 2], [$service->pilot([])['conteos']['por_revisar'], $service->pilot([])['conteos']['resueltas']]);
    self::assertSame(4, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_pph_reviews'), 'Quitar agrega una fila.');
  }

  public function testHoursCountOnlyWhenSomeoneElseConfirmsThem(): void
  {
    $service = $this->boot();
    $this->started($service);
    $pilot = new AllyPilot($this->db);
    $now = (int) strtotime('2026-12-28 18:00:00');
    $pilot->addHours('2026-12-28', '2,5', '900', $now);
    $pilot->addHours('2026-12-28', '3', '900', $now);
    [$hours] = $pilot->hours();
    self::assertSame([3.0, false], [$hours['horas'], $hours['confirmada']], 'Vale lo último de ese día.');
    try { $pilot->confirmHours($hours['id'], '900', $now); self::fail('Nadie confirma sus horas.'); } catch (\InvalidArgumentException) { self::assertFalse($pilot->hours()[0]['confirmada']); }
    $pilot->confirmHours($hours['id'], '901', $now);
    self::assertTrue($pilot->hours()[0]['confirmada']);
    $pilot->addHours('2026-12-28', '4', '900', $now);
    self::assertFalse($pilot->hours()[0]['confirmada'], 'Si las cambia, hay que confirmarlas otra vez.');
    $this->expectException(\InvalidArgumentException::class);
    $pilot->addHours('2026-12-28', '20', '900', $now);
  }

  public function testOnlyTheRightPeopleSeeIt(): void
  {
    self::assertContains(AllyPilot::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertNotContains('piloto', CommercialAccessPolicy::defaultSubviews('club_pph'));
    $service = $this->boot(true, ModuleActivation::OFF);
    self::assertNotContains('piloto', $service->sections());
    self::assertStringNotContainsString('Piloto de revisión', CommercialClubPphView::page([], $service));
    $service = $this->boot(false);
    foreach ([['op' => 'congelar'], self::review()] as $input) {
      try { $service->pilotSave($input); self::fail('Sin el permiso no se guarda.'); } catch (\RuntimeException $exception) { self::assertNotInstanceOf(\InvalidArgumentException::class, $exception); }
    }
  }

  public function testTheMagazineIsItsOwnDecision(): void
  {
    $this->boot();
    $board = new ContactBoard($this->db, $this->settings);
    $person = ['telefono' => '3001112230', 'correo' => ''];
    $state = fn(): string => (new MagazinePreference($this->db, $this->settings))->of($person)['estado'];
    $yes = fn(array $changes = []): array => $changes + ['motivo' => 'esencia_si', 'token' => bin2hex(random_bytes(16)), 'registros' => '["club_pph:100"]', 'canales' => '["whatsapp"]', 'finalidades' => '["ofertas"]', 'formato' => 'digital', 'prueba' => 'mensaje', 'cuando' => (new \DateTimeImmutable('now', new \DateTimeZone(\SCM\Support\ColombiaBusinessCalendar::TIMEZONE)))->format('Y-m-d'), 'texto' => 'Política 2026', 'referencia' => 'Chat del lunes'];
    $no = fn(): array => ['motivo' => 'esencia_no', 'token' => bin2hex(random_bytes(16)), 'registros' => '["club_pph:100"]', 'fuente' => 'whatsapp', 'detalle' => 'No la quiere'];
    self::assertSame('sin_decision', $state());
    try { $board->save($yes(['formato' => '']), '900', time()); self::fail('Falta el formato.'); } catch (\InvalidArgumentException $exception) { self::assertStringContainsString('recibir la revista', $exception->getMessage()); }
    $board->save($yes(['prueba' => 'verbal']), '900', time());
    self::assertSame('sin_decision', $state(), 'Sin prueba no es una aceptación.');
    $board->save($yes(['formato' => 'impresa']), '900', time());
    self::assertSame('acepta', $state());
    $allowed = fn(string $purpose): bool => (new ContactPermissions($this->db))->allows('3001112230', 'whatsapp', $purpose, ['mensaje']);
    self::assertFalse($allowed('esencia'), 'Impresa no autoriza a mandársela por un mensaje.');
    $board->save($yes(), '900', time());
    self::assertSame([true, false], [$allowed('esencia'), $allowed('ofertas')], 'Aceptar la revista no es aceptar ofertas.');
    $board->save($no(), '900', time());
    self::assertSame('revocada', $state());
    $restrictions = new ContactRestrictions($this->db);
    self::assertNotNull($restrictions->against($person, 'whatsapp', 'esencia'));
    self::assertNull($restrictions->against($person, 'whatsapp'), 'Solo frena la revista.');
    $this->expectExceptionMessage('Tiene una restricción vigente');
    $board->save($yes(), '900', time());
  }
}
