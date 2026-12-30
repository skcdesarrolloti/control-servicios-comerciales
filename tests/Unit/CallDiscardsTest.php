<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\Calls\CallDiscards;
use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\Calls\CommercialCallsService;
use SCM\Commercial\Contact\ContactRestrictions;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CallDiscardsView;
use SCM\Views\CommercialCallsView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Por qué una llamada no lleva tarea: los casos de «Control de descartes en Llamadas» que deben pasar antes de activarlo. */
final class CallDiscardsTest extends TestCase
{
  private const PROOF = 'Lo confirmó hoy por teléfono con la consultora.';
  private Database $db;
  /** @var array<string,mixed> */
  private array $previous;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    $this->previous = $_SESSION ?? [];
    $this->db = CommercialCallsDatabase::create();
    $pdo = $this->db->pdo();
    foreach (['propietarios', 'arrendatarios', 'codeudores', 'copropiedades', 'contactos', 'newsletter'] as $name) $pdo->exec("CREATE TABLE IF NOT EXISTS wp_jet_cct_{$name} (_ID INTEGER PRIMARY KEY, nombre TEXT, nombre_juridico TEXT, copropiedad TEXT, celular TEXT, contacto TEXT, correo TEXT, documento TEXT, documento_juridico TEXT, nit TEXT)");
    foreach (['telefono', 'correo', 'documento'] as $column) $pdo->exec("ALTER TABLE wp_jet_cct_club_pph ADD COLUMN {$column} TEXT");
    $this->login('101', '9');
    $this->mode(ModuleActivation::ACTIVE);
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  private function login(string $id, string $cargo): void
  {
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => (int) $id, 'scm_employee_id' => $id, 'scm_user_cargo' => $cargo, 'scm_user' => 'Prueba'];
  }

  private function mode(string $mode): void
  {
    (new Settings($this->db))->set(ModuleActivation::SETTING, [ModuleActivation::DISCARDS => ['modo' => $mode, 'prueba' => '1']]);
  }

  private function service(): CommercialCallsService
  {
    return new CommercialCallsService($this->db, new Settings($this->db), CommercialCallsDatabase::policy($this->db), [], new CommercialCallsNotifier($this->db, new Settings($this->db), static function (): void {}));
  }

  /** @param array<string,mixed> $input @return array{id:int,next:string,message:string} */
  private function save(array $input): array
  {
    return $this->service()->save(CommercialCallsDatabase::validInput($input + ['merece_ticket' => 'No', 'descarte_visita' => 'No', 'descarte_soporte' => self::PROOF]));
  }

  /** @return array<string,mixed> */
  private function row(int $call): array { return (new CallDiscards($this->db))->last([$call])[$call] ?? []; }

  /** @return list<int> */
  private function listed(string $filter): array { return array_column($this->service()->listing(['ll_descarte' => $filter])['rows'], 'id'); }

  /** @param array<string,string> $extra @return array<string,mixed> */
  private static function withdrawal(array $extra = []): array
  {
    return $extra + ['descarte_causa' => 'C05', 'descarte_retiro' => 'propia', 'descarte_cuando' => date('Y-m-d'), 'descarte_canal' => 'llamada'];
  }

  public function testWithoutACauseTheCallIsKeptPendingWithItsOwner(): void
  {
    $saved = $this->save(['descarte_soporte' => '']);
    $row = $this->row($saved['id']);
    self::assertSame(['pendiente', 'datos', '101'], [$row['estado'], $row['espera'], $row['responsable']]);
    self::assertStringContainsString('Falta el motivo', $saved['message']);
    foreach (['otro', 'otro otro otro otro otro', 'no aplica'] as $index => $empty) {
      $id = $this->save(['celular' => '301000000' . $index, 'descarte_causa' => 'C08', 'descarte_soporte' => $empty])['id'];
      self::assertSame('datos', $this->row($id)['espera'], '«' . $empty . '» no es un soporte.');
    }
    self::assertContains($saved['id'], $this->listed('pendientes'));
    self::assertSame([], $this->listed('historicos'));
  }

  public function testACommonCauseWithItsProofClosesAndAnObstacleDoesNot(): void
  {
    $closed = $this->save(self::withdrawal(['descarte_secundarias' => ['A02', 'V02', 'C05']]))['id'];
    self::assertSame(['validado', '', '101', '1', 'A02'], [$this->row($closed)['estado'], $this->row($closed)['falta'], $this->row($closed)['decide'], $this->row($closed)['version'], $this->row($closed)['secundarias']]);
    $open = $this->save(['celular' => '3010000001', 'descarte_causa' => 'A01'])['id'];
    self::assertSame(['pendiente', 'gestion', 'Oferta'], [$this->row($open)['estado'], $this->row($open)['espera'], $this->row($open)['area']]);
    self::assertGreaterThan(time(), (int) $this->row($open)['vence']);
    self::assertSame([$closed], $this->listed('validados'));
    // Un obstáculo de venta no sirve en arriendo.
    $this->expectExceptionMessage('no es de esta operación');
    $this->save(['celular' => '3010000002', 'descarte_causa' => 'V01']);
  }

  public function testADuplicateNeedsTheOriginalTheSamePersonAndTheSameNeed(): void
  {
    $first = $this->save(self::withdrawal(['id_inmueble' => '84016', 'tiene_codigo' => 'Si']))['id'];
    $other = $this->save(['celular' => '3019999999', 'email' => 'otra@example.test', 'id_inmueble' => '84016', 'tiene_codigo' => 'Si', 'medio' => 'Proppit', 'descarte_causa' => 'C01', 'descarte_original' => (string) $first]);
    self::assertSame('pendiente', $this->row($other['id'])['estado'], 'Dos clientes que preguntan por la misma ficha son dos solicitudes.');
    self::assertStringContainsString('misma persona', $other['message']);
    $need = $this->save(['medio' => 'Aviso', 'barrio' => 'Manga', 'descarte_causa' => 'C01', 'descarte_original' => (string) $first]);
    self::assertStringContainsString('no es un duplicado', $need['message']);
    self::assertStringContainsString('llamada original', $this->save(['medio' => 'Instagram', 'descarte_causa' => 'C01'])['message']);
    $same = $this->save(['medio' => 'Finca Raíz', 'id_inmueble' => '84016', 'tiene_codigo' => 'Si', 'descarte_causa' => 'C01', 'descarte_original' => (string) $first]);
    self::assertSame('validado', $this->row($same['id'])['estado']);
  }

  public function testADuplicateOfAnOpenTaskGoesWithIt(): void
  {
    $first = $this->save(self::withdrawal())['id'];
    $this->db->insert('wp_jet_cct_tickets', ['_ID' => 900, 'fecha' => time(), 'id_llamada' => (string) $first, 'tema_ayuda' => 'Arriendo', 'estado' => 'Abierto', 'estado_comercial' => 'Pendiente', 'id_empleado' => '101']);
    $this->db->update('wp_jet_cct_cct_llamadas', ['id_ticket' => '900'], ['_ID' => $first]);
    $copy = $this->save(['medio' => 'Finca Raíz', 'descarte_causa' => 'C01', 'descarte_original' => (string) $first]);
    self::assertSame(['900', 'Si'], array_values($this->db->getRow('SELECT id_ticket, merece_ticket FROM wp_jet_cct_cct_llamadas WHERE _ID = ?', [$copy['id']]) ?? []));
    self::assertSame('list', $copy['next'], 'No se crea otra tarea.');
  }

  public function testAVisitIsNotClosedByTheConsultant(): void
  {
    $id = $this->save(self::withdrawal(['descarte_visita' => 'Si']))['id'];
    self::assertSame(['pendiente', 'aprobacion'], [$this->row($id)['estado'], $this->row($id)['espera']]);
    $expired = $this->save(['celular' => '3010000001', 'descarte_visita' => 'Si', 'descarte_causa' => 'A01'])['id'];
    self::assertSame(['pendiente', 'gestion'], [$this->row($expired)['estado'], $this->row($expired)['espera']]);
    self::assertEqualsCanonicalizing([$id, $expired], $this->listed('visitas'));
    // Al crearle la tarea deja de estar pendiente, pero la corrección de la ficha sigue abierta.
    $this->service()->createTask(CommercialCallsDatabase::validInput(['id' => (string) $expired, 'solicitante' => 'Laura Prueba', 'correo_solicitante' => 'laura@example.test', 'celular_solicitante' => '3010000001', 'asunto' => 'Busca apartamento', 'prioridad' => 'Prioridad comercial', 'factores' => ['Espacio']]));
    self::assertSame('reabierto', $this->row($expired)['estado']);
    self::assertSame([$id], $this->listed('visitas'));
    self::assertGreaterThan(0, (int) $this->row($expired)['vence']);
    self::assertSame(0, (int) $this->row($expired)['resuelta']);
  }

  public function testOnlyAnotherPersonApproves(): void
  {
    $id = $this->save(['descarte_causa' => 'C08', 'descarte_soporte' => 'Pidió información para un trabajo de la universidad.'])['id'];
    self::assertSame('aprobacion', $this->row($id)['espera']);
    $act = fn(string $operation, string $reason = 'Revisé el caso con la consultora') => $this->service()->discardAct(['id' => (string) $id, 'operacion' => $operation, 'razon' => $reason]);
    try {
      $act('aprobar');
      self::fail('El consultor/a no aprueba.');
    } catch (\RuntimeException $error) {
      self::assertStringContainsString('permiso', $error->getMessage());
    }
    $this->login('303', '13');
    $act('devolver', 'Falta decir qué universidad era');
    self::assertSame(['pendiente', 'datos'], [$this->row($id)['estado'], $this->row($id)['espera']]);
    $this->login('101', '9');
    $this->service()->save(CommercialCallsDatabase::validInput(['id' => (string) $id, 'merece_ticket' => 'No', 'descarte_visita' => 'No', 'descarte_causa' => 'C08', 'descarte_soporte' => 'Trabajo de la Universidad de Cartagena sobre arriendos.']));
    $this->login('303', '13');
    $act('aprobar');
    self::assertSame(['validado', '303', '101'], [$this->row($id)['estado'], $this->row($id)['aprueba'], $this->row($id)['decide']]);
    self::assertCount(4, (new CallDiscards($this->db))->history($id));
    self::assertStringContainsString('Se devolvió', CallDiscardsView::detail($this->service()->discard(['id' => (string) $id])));
    // Lo que registró Coordinación lo aprueba otra persona.
    $own = $this->save(['celular' => '3010000001', 'descarte_causa' => 'C08'])['id'];
    $this->expectExceptionMessage('otra persona');
    $this->service()->discardAct(['id' => (string) $own, 'operacion' => 'aprobar', 'razon' => 'Revisé el caso completo hoy']);
  }

  public function testNoAnswerNeedsThreeRealAttemptsAndApproval(): void
  {
    $zone = new \DateTimeZone('America/Bogota');
    // Lunes 7 y martes 8 de diciembre de 2026: el 8 es festivo.
    $attempt = static fn(string $when): array => ['fecha' => $when, 'canal' => 'llamada', 'resultado' => 'No contestó'];
    $input = ['descarte_causa' => 'C07'];
    $id = $this->save($input + ['fecha' => '2026-12-04', 'hora' => '08:00', 'descarte_intento' => [$attempt('2026-12-04T09:00'), $attempt('2026-12-04T10:00')]])['id'];
    self::assertStringContainsString('van 2', $this->row($id)['falta']);
    $again = function (array $attempts) use ($id, $input): array {
      $this->service()->save(CommercialCallsDatabase::validInput($input + ['id' => (string) $id, 'merece_ticket' => 'No', 'descarte_visita' => 'No', 'descarte_soporte' => self::PROOF, 'descarte_intento' => $attempts]));
      return $this->row($id);
    };
    self::assertStringContainsString('dos días hábiles', $again([$attempt('2026-12-07T09:00'), $attempt('2026-12-08T15:00'), $attempt('2026-12-07T18:00')])['falta'], 'Un festivo no cuenta como día hábil.');
    self::assertStringContainsString('otro horario', $again([$attempt('2026-12-07T09:00'), $attempt('2026-12-09T09:30'), $attempt('2026-12-10T10:00')])['falta']);
    self::assertStringContainsString('van 2', $again([$attempt('2026-12-01T09:00'), $attempt('2026-12-09T15:00'), $attempt('2026-12-10T10:00')])['falta'], 'Antes de la llamada no es un intento.');
    $done = $again([$attempt('2026-12-07T09:00'), $attempt('2026-12-09T15:00'), $attempt('2026-12-10T18:00')]);
    self::assertSame(['pendiente', 'aprobacion', ''], [$done['estado'], $done['espera'], $done['falta']]);
    self::assertSame('2026-12-07 09:00', (new \DateTimeImmutable('@' . json_decode($done['datos'], true)['intentos'][0]['fecha']))->setTimezone($zone)->format('Y-m-d H:i'));
  }

  public function testAskingForNoContactBlocksWithTheExactReach(): void
  {
    $person = ['celular' => '3001234567'];
    $input = ['descarte_causa' => 'C06', 'descarte_cuando' => date('Y-m-d'), 'descarte_canal' => 'llamada'];
    $ads = $this->save($input + ['descarte_alcance' => 'publicidad'])['id'];
    $block = (new ContactRestrictions($this->db))->against($person, 'whatsapp');
    self::assertSame(['no_publicidad', false], [$block['motivo'] ?? '', $block['todo'] ?? null]);
    self::assertSame(['pendiente', 'gestion'], [$this->row($ads)['estado'], $this->row($ads)['espera']], 'Rechazar publicidad no es dejar de buscar.');
    $total = $this->save($input + ['celular' => '3010000001', 'descarte_alcance' => 'todo', 'descarte_visita' => 'Si'])['id'];
    self::assertTrue((new ContactRestrictions($this->db))->against(['celular' => '3010000001'], 'email')['todo'] ?? false);
    self::assertSame('validado', $this->row($total)['estado'], 'No se le busca para confirmar.');
  }

  public function testReopeningKeepsTheSameCallAndItsHistory(): void
  {
    $id = $this->save(self::withdrawal())['id'];
    $before = $this->db->getRow('SELECT fecha, medio FROM wp_jet_cct_cct_llamadas WHERE _ID = ?', [$id]);
    try {
      $this->service()->save(CommercialCallsDatabase::validInput(['id' => (string) $id, 'merece_ticket' => 'No', 'descarte_causa' => 'C08', 'descarte_visita' => 'No', 'descarte_soporte' => self::PROOF]));
      self::fail('Lo validado no se cambia sin reabrir.');
    } catch (\InvalidArgumentException $error) {
      self::assertStringContainsString('reábrelo', $error->getMessage());
    }
    $this->service()->discardAct(['id' => (string) $id, 'operacion' => 'reabrir', 'razon' => 'Volvió a llamar y sigue buscando']);
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_cct_llamadas'));
    self::assertSame($before, $this->db->getRow('SELECT fecha, medio FROM wp_jet_cct_cct_llamadas WHERE _ID = ?', [$id]));
    self::assertSame(['reabierto', 'validado', '101'], [$this->row($id)['estado'], $this->row($id)['anterior'], $this->row($id)['id_empleado']]);
    self::assertSame('Si', $this->db->getVar('SELECT merece_ticket FROM wp_jet_cct_cct_llamadas WHERE _ID = ?', [$id]));
  }

  public function testInTrialNothingChangesForTheRestAndOldCallsHaveNoCause(): void
  {
    $this->mode(ModuleActivation::TRIAL);
    $id = $this->save(['descarte_causa' => 'C05'])['id'];
    self::assertSame([], $this->row($id));
    $service = $this->service();
    self::assertStringNotContainsString('data-ccl-discard-box', CommercialCallsView::form($service->formData([]), $service->options()));
    self::assertStringContainsString('No merece tarea', CommercialCallsView::results($service->listing([]), $service, CommercialCallsDatabase::policy($this->db)));
    $this->mode(ModuleActivation::ACTIVE);
    $service = $this->service();
    self::assertSame([$id], $this->listed('historicos'));
    self::assertStringContainsString('Sin causa registrada', CommercialCallsView::results($service->listing([]), $service, CommercialCallsDatabase::policy($this->db)));
    self::assertStringContainsString('name="descarte_causa"', CommercialCallsView::form($service->formData([]), $service->options()));
    // Corregir otro dato de una llamada de antes no obliga a inventarle un motivo.
    $service->save(CommercialCallsDatabase::validInput(['id' => (string) $id, 'merece_ticket' => 'No', 'cliente' => 'Laura Corregida']));
    self::assertSame([], $this->row($id));
  }

  public function testReportsHasTheSameCatalog(): void
  {
    $copy = dirname(__DIR__, 3) . '/reportes/backend/descartes_catalogo.json';
    if (!is_file($copy)) self::markTestSkipped('Reportes no está al lado.');
    self::assertSame(CallDiscards::catalog(), json_decode((string) file_get_contents($copy), true));
  }
}
