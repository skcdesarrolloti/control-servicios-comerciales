<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\Calls\BrokerMarks;
use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\Calls\CommercialCallsRepository;
use SCM\Commercial\Calls\CommercialCallsService;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialCallsView;
use Tests\Fixtures\CommercialCallsDatabase;

final class BrokerMarksTest extends TestCase
{
  private Database $db;
  /** @var array<string,mixed> */
  private array $previousSession = [];

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->db = CommercialCallsDatabase::create();
    $this->login('303', '13');
    $this->activation('activa');
  }

  private function login(string $id, string $cargo): void
  {
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => (int) $id, 'scm_employee_id' => $id, 'scm_user_cargo' => $cargo, 'scm_user' => 'Prueba'];
  }

  private function activation(string $mode, string $trial = '1'): void
  {
    (new Settings($this->db))->set(ModuleActivation::SETTING, [ModuleActivation::BROKERS => ['modo' => $mode, 'prueba' => $trial, 'cambio' => 0, 'por' => '']], 1);
  }

  private function service(): CommercialCallsService
  {
    return new CommercialCallsService($this->db, new Settings($this->db), CommercialCallsDatabase::policy($this->db), [], new CommercialCallsNotifier($this->db, new Settings($this->db), static function (): void {}));
  }

  /** @param array<string,mixed> $x */
  private function call(array $x = []): int
  {
    return $this->service()->save(CommercialCallsDatabase::validInput($x))['id'];
  }

  /** @param array<string,mixed> $x */
  private function edit(int $id, array $x): void
  {
    $this->service()->save(['id' => (string) $id] + $x + CommercialCallsDatabase::validInput());
  }

  /** @return array<string,mixed> */
  private function mark(int $id): array
  {
    return (new BrokerMarks($this->db))->last([$id])[$id] ?? [];
  }

  private function value(int $id): string
  {
    return (string) $this->db->getVar('SELECT comisionista FROM wp_jet_cct_cct_llamadas WHERE _ID = ?', [$id]);
  }

  public function testEachAnswerKeepsWhereItCameFrom(): void
  {
    $said = $this->call(['celular' => '3001000001', 'comisionista' => 'No']);
    $read = $this->call(['celular' => '3001000002', 'comisionista' => 'Si', 'comisionista_leido' => 'Si']);
    $unknown = $this->call(['celular' => '3001000003', 'comisionista' => 'Por confirmar', 'comisionista_leido' => 'Por confirmar']);
    self::assertSame(['declaracion', 'automatico', 'sin_respuesta'], [$this->mark($said)['fuente'], $this->mark($read)['fuente'], $this->mark($unknown)['fuente']]);
    self::assertSame('303', $this->mark($said)['id_empleado']);
    $listing = $this->call(['tema_ayuda' => 'Captacion', 'oferta' => 'Venta', 'celular' => '3001000004', 'comisionista' => '', 'cliente_inmediato' => '', 'proposito' => '']);
    self::assertSame([], $this->mark($listing), 'En captación no se pregunta.');
    self::assertSame('declaracion', $this->mark($this->call(['tema_ayuda' => 'Venta', 'celular' => '3001000010', 'comisionista' => 'Si']))['fuente'], 'En venta también se pregunta.');
    self::assertArrayHasKey('Arriendo o venta', CommercialCallsService::CLIENT_TOPICS, 'Y en la modalidad mixta.');
  }

  public function testCorrectingNeedsHowItIsKnownAndAVerificationIsNotOverwritten(): void
  {
    $id = $this->call(['comisionista' => 'Por confirmar']);
    $this->edit($id, ['marca' => 'Si', 'marca_soporte' => 'cliente']);
    self::assertSame(['Si', 'declaracion'], [$this->value($id), $this->mark($id)['fuente']]);
    foreach ([['marca' => 'No'], ['marca' => 'No', 'marca_soporte' => 'perfil'], ['marca' => 'Tal vez', 'marca_soporte' => 'cliente'], ['marca' => 'Por confirmar']] as $wrong) {
      try {
        $this->edit($id, $wrong);
        self::fail('Debía pedir lo que falta: ' . json_encode($wrong));
      } catch (\InvalidArgumentException) {
        self::assertSame('Si', $this->value($id));
      }
    }
    $this->edit($id, ['marca' => 'No', 'marca_soporte' => 'mensaje', 'marca_nota' => 'Dice que busca para vivir']);
    self::assertSame(['No', 'verificacion', 'Dice que busca para vivir'], [$this->value($id), $this->mark($id)['fuente'], $this->mark($id)['nota']]);
    try {
      $this->edit($id, ['marca' => 'Si', 'marca_soporte' => 'cliente']);
      self::fail('Lo comprobado no se cambia sin otra comprobación.');
    } catch (\InvalidArgumentException $error) {
      self::assertStringContainsString('comprobado', $error->getMessage());
    }
    $this->edit($id, ['marca' => 'Si', 'marca_soporte' => 'convenio', 'marca_nota' => 'Convenio de 2026']);
    self::assertSame('Si', $this->value($id));
    self::assertSame(4, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_broker_marks WHERE id_llamada = ?', [$id]), 'Se conserva cada respuesta.');
    $this->edit($id, []);
    self::assertSame('Si', $this->value($id), 'Sin elegir nada no cambia.');
  }

  public function testOnlyWithPermissionAndInTrialOnlyForThatPerson(): void
  {
    self::assertContains(BrokerMarks::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    $id = $this->call(['comisionista' => 'No', 'id_empleado' => '101']);
    $this->login('101', '9');
    $this->edit($id, ['marca' => 'Si', 'marca_soporte' => 'cliente']);
    self::assertSame('No', $this->value($id), 'Sin permiso no cambia.');
    self::assertFalse($this->service()->formData(['id' => (string) $id])['broker']['puede']);
    $this->login('303', '13');
    $this->activation('prueba', '1');
    $this->edit($id, ['marca' => 'Si', 'marca_soporte' => 'cliente']);
    self::assertSame('No', $this->value($id), 'En prueba con otra persona no cambia.');
    self::assertNull($this->service()->formData(['id' => (string) $id])['broker']);
    $this->activation('prueba', '303');
    $this->edit($id, ['marca' => 'Si', 'marca_soporte' => 'cliente']);
    self::assertSame('Si', $this->value($id));
  }

  public function testOldAnswersAreNotShownAsVerified(): void
  {
    self::assertSame('Sí · lo dijo el cliente', BrokerMarks::describe(['comisionista' => 'Si'], null)['texto']);
    self::assertSame('No · sin confirmar', BrokerMarks::describe(['comisionista' => 'No'], null)['texto'], 'El No de antes lo ponía solo el formulario.');
    self::assertSame('Por confirmar', BrokerMarks::describe(['comisionista' => 'Por confirmar'], null)['texto']);
    self::assertSame('No se preguntó', BrokerMarks::describe(['comisionista' => ''], null)['texto']);
    self::assertSame('declaracion', BrokerMarks::describe(['comisionista' => 'Si'], ['valor' => 'No', 'fuente' => 'verificacion'])['fuente'], 'Una marca de otro valor no describe el de hoy.');
  }

  public function testTheTaskSaysWhatCanBeShared(): void
  {
    $marks = new BrokerMarks($this->db);
    $id = $this->call(['comisionista' => 'Si']);
    $this->db->insert('wp_jet_cct_tickets', ['tema_ayuda' => 'Arriendo', 'id_llamada' => (string) $id, 'estado_comercial' => 'Nuevo', 'celular_solicitante' => '3001234567']);
    $task = ['_ID' => (int) $this->db->lastInsertId(), 'tema_ayuda' => 'Arriendo', 'id_llamada' => (string) $id];
    self::assertSame('lo dijo el cliente', $marks->noticeFor($task));
    $this->edit($id, ['marca' => 'Si', 'marca_soporte' => 'perfil', 'marca_nota' => 'Perfil de Facebook']);
    self::assertSame('comprobado', $marks->noticeFor($task));
    $this->edit($id, ['marca' => 'No', 'marca_soporte' => 'otro', 'marca_nota' => 'Era una confusión']);
    self::assertSame('', $marks->noticeFor($task));
    self::assertSame('', $marks->noticeFor(['_ID' => 999, 'tema_ayuda' => 'Arriendo', 'id_llamada' => '0']));
    self::assertSame('', $marks->noticeFor(['tema_ayuda' => 'Captacion'] + $task));
  }

  /** Los casos de la tabla de aceptación que son del registro: mismo celular con y sin 57, familiares y varias llamadas. */
  public function testOtherCallsOfTheSamePhoneAreNeverMarkedAndTheCountryCodeIsRecognized(): void
  {
    $first = $this->call(['celular' => '3001000009', 'comisionista' => 'Si', 'email' => 'mama@example.test', 'cliente' => 'Ana Prueba', 'medio' => 'Referido']);
    $second = $this->call(['celular' => '+57 300 100 0009', 'comisionista' => 'Por confirmar', 'email' => 'hijo@example.test', 'cliente' => 'Luis Prueba', 'tema_ayuda' => 'Venta', 'tiene_presupuesto' => 'No', 'presupuesto' => '']);
    self::assertCount(2, (new CommercialCallsRepository($this->db))->contactCalls('3001000009'), 'Con y sin 57 es el mismo contacto.');
    self::assertSame(['Si', 'Por confirmar'], [$this->value($first), $this->value($second)], 'Un teléfono compartido no hereda la respuesta.');
    self::assertSame(['Ana Prueba', 'Luis Prueba'], array_map('strval', array_column($this->db->getResults('SELECT cliente FROM wp_jet_cct_cct_llamadas ORDER BY _ID'), 'cliente')), 'No se juntan dos personas.');
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_clientes'), 'Tampoco se repite la ficha del cliente.');
  }

  public function testTheEditFormShowsItEscapedAndTheListTellsWhatWasVerified(): void
  {
    $id = $this->call(['comisionista' => 'Si']);
    $this->edit($id, ['marca' => 'Si', 'marca_soporte' => 'perfil', 'marca_nota' => 'Página "Casas & más"']);
    $service = $this->service();
    $html = CommercialCallsView::form($service->formData(['id' => (string) $id]), $service->options());
    self::assertStringContainsString('Sí · comprobado', $html);
    self::assertStringContainsString('Casas &amp; más', $html);
    self::assertStringContainsString('name="marca_soporte"', $html);
    self::assertStringContainsString('Comisionista · comprobado', CommercialCallsView::results($service->listing([]), $service, CommercialCallsDatabase::policy($this->db)));
  }
}
