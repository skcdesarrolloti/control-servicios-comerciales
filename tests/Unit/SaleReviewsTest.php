<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Commercial\Sales\SaleReviews;
use SCM\Core\Database;
use SCM\Views\CommercialSaleReviewsView;

/** Inmuebles › Ventas por revisar: nuestra, de otros o por confirmar. */
final class SaleReviewsTest extends TestCase
{
  private Database $db;
  private int $now;

  protected function setUp(): void
  {
    $this->now = (int) strtotime('2026-12-23 10:00:00');
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles_vendidos (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, fecha INTEGER, id_inmueble TEXT, id__ticket TEXT, cliente TEXT, id_empleado TEXT, empleado TEXT, tipo_inmueble TEXT, destinacion TEXT, valor TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT, estado TEXT, tipo_inmueble TEXT, barrio TEXT, destinacion TEXT, id_funcionario TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_tickets (_ID INTEGER PRIMARY KEY, asunto TEXT, tema_ayuda TEXT, estado_comercial TEXT, id_inmueble TEXT, id_empleado TEXT, solicitante TEXT, fecha_actualizacion INTEGER, fecha_cierre INTEGER)');
    $pdo->exec('CREATE TABLE wp_jet_cct_despublicaciones (_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_inmueble TEXT, fecha INTEGER, estado TEXT, observacion_despublicacion TEXT, evidencia_texto TEXT, id_empleado TEXT, id_empleado_dueno TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_empleado TEXT, nombre TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_inmobiliarias (_ID INTEGER PRIMARY KEY AUTOINCREMENT, inmobiliaria TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_historial_del_inmueble (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, fecha INTEGER, funcionario TEXT, id_empleado TEXT, id_inmueble TEXT, tipo_reporte TEXT, observacion TEXT)');
    $this->db = new Database($pdo);
    foreach ([['5', 'Laura Consultora'], ['8', 'Pedro Consultor'], ['1', 'Gerencia']] as [$id, $name]) $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => $id, 'nombre' => $name]);
    // Los dos casos del documento: la venta de agosto (registrada, sin soporte) y la tarea Vendido sin venta, con el lote público.
    foreach ([['95470', 'Vendido', 'Apartamento', '5'], ['64395', 'Publico', 'Lote', '8'], ['70001', 'Vendido', 'Casa', '8'], ['70002', 'Vendido', 'Casa', '8'], ['70003', 'Vendido', 'Casa', '8'], ['70004', 'Publico', 'Casa', '8']] as [$code, $state, $type, $employee]) $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => $code, 'estado' => $state, 'tipo_inmueble' => $type, 'barrio' => 'Manga', 'destinacion' => 'Vivienda', 'id_funcionario' => $employee]);
    $this->db->insert('wp_jet_cct_tickets', ['_ID' => 10051, 'asunto' => 'Busca casa', 'tema_ayuda' => 'Venta', 'estado_comercial' => 'Vendido', 'id_inmueble' => '95470', 'id_empleado' => '5', 'solicitante' => 'Cliente Uno', 'fecha_actualizacion' => strtotime('2026-08-31'), 'fecha_cierre' => 0]);
    $this->db->insert('wp_jet_cct_tickets', ['_ID' => 5840, 'asunto' => 'Lote en San Isidro', 'tema_ayuda' => 'Venta', 'estado_comercial' => 'Vendido', 'id_inmueble' => '64395', 'id_empleado' => '8', 'solicitante' => 'Cliente Dos', 'fecha_actualizacion' => strtotime('2026-12-10'), 'fecha_cierre' => strtotime('2026-12-10')]);
    $this->db->insert('wp_jet_cct_tickets', ['_ID' => 77, 'asunto' => 'Arriendo', 'tema_ayuda' => 'Arriendo', 'estado_comercial' => 'Vendido', 'id_empleado' => '8', 'fecha_actualizacion' => $this->now]);
    $this->db->insert('wp_jet_cct_inmuebles_vendidos', ['fecha' => strtotime('2026-08-31 12:00'), 'id_inmueble' => '95470', 'id__ticket' => '10051', 'id_empleado' => '5', 'valor' => '290000000']);
    foreach ([['70001', 'Vendido por nosotros'], ['70002', 'Vendio de forma directa'], ['70003', 'Vendido por otra inmobiliaria'], ['70004', 'Vendido por nosotros'], ['95470', 'Vendido por nosotros']] as [$code, $reason]) $this->db->insert('wp_jet_cct_despublicaciones', ['id_inmueble' => $code, 'fecha' => $this->now - 86400, 'estado' => 'Vendido', 'observacion_despublicacion' => $reason, 'id_empleado' => '1', 'id_empleado_dueno' => '8']);
  }

  /** @return array<string,array<string,mixed>> clave => caso */
  private function cases(): array
  {
    return array_column((new SaleReviews($this->db))->cases($this->now), null, 'clave');
  }

  /** @param array<string,mixed> $input */
  private function resolve(string $key, array $input, string $employee = '1', bool $team = true, string $file = ''): string
  {
    return (new SaleReviews($this->db))->resolve($key, $input, $employee, $team, $this->now, $file)['message'];
  }

  public function testEachSaleComesOutOnceWithWhatIsMissing(): void
  {
    $cases = $this->cases();
    self::assertEqualsCanonicalizing(['v1', 't5840', 'i70001', 'i70002', 'i70003'], array_keys($cases), 'La 95470 ya salió por su venta; la 70004 volvió a publicarse; la 77 es de arriendo.');
    self::assertSame(['por_revisar', ['Falta el soporte de la venta'], 290000000], [$cases['v1']['grupo'], $cases['v1']['problemas'], $cases['v1']['valor']]);
    self::assertSame(['por_revisar', '64395', 5840], [$cases['t5840']['grupo'], $cases['t5840']['codigo'], $cases['t5840']['id_tarea']]);
    self::assertSame('por_revisar', $cases['i70001']['grupo'], 'Decir «por nosotros» no prueba la venta.');
    self::assertSame(['externas', 'propietario'], [$cases['i70002']['grupo'], $cases['i70002']['revision']['vendedor']]);
    self::assertSame(['externas', 'otra'], [$cases['i70003']['grupo'], $cases['i70003']['revision']['vendedor']]);
    $service = new SaleReviews($this->db);
    self::assertSame(['por_revisar' => 3, 'nuestras' => 0, 'externas' => 2, 'descartadas' => 0], $service->listing([], '1', true, $this->now)['counts']);
    self::assertSame(1, $service->pendingCount('5', false, $this->now), 'Cada uno ve las suyas.');
    self::assertSame([], $service->listing([], '', false, $this->now)['rows']);
  }

  public function testOurSaleNeedsItsProof(): void
  {
    try {
      $this->resolve('v1', ['decision' => 'propia', 'soporte' => ' ']);
      self::fail('Pide el soporte.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('promesa o la escritura', $exception->getMessage());
    }
    $this->resolve('v1', ['decision' => 'propia'], '1', true, 'https://panel.test/file.php?f=a.pdf');
    self::assertSame('nuestras', $this->cases()['v1']['grupo']);
    // Una nota después no borra el soporte; que la ficha vuelva a estar pública sí la devuelve a revisión.
    $this->resolve('v1', ['decision' => 'pendiente', 'nota' => 'Revisar el área del apartamento']);
    self::assertSame('https://panel.test/file.php?f=a.pdf', $this->cases()['v1']['revision']['soporte']);
    $this->db->update('wp_jet_cct_inmuebles', ['estado' => 'Publico'], ['codigo' => '95470']);
    self::assertSame(['El inmueble está como Publico'], $this->cases()['v1']['problemas']);
    $this->expectExceptionMessage('anúlala primero');
    $this->resolve('v1', ['decision' => 'externa', 'vendedor' => 'propietario']);
  }

  public function testAMissingSaleIsRegisteredOnceAndCreditedToTheTask(): void
  {
    $good = ['decision' => 'propia', 'codigo' => '64395', 'valor' => '$ 180.000.000', 'fecha' => '2026-12-09', 'soporte' => 'Escritura 1234, Notaría Tercera', 'confirmar' => '1'];
    foreach ([[['confirmar' => ''], 'Confirma'], [['codigo' => '1'], 'código del inmueble'], [['valor' => '0'], 'valor exacto'], [['fecha' => '2027-01-02'], 'últimos dos años'], [['codigo' => '95470'], 'ya tiene una venta registrada']] as [$wrong, $message]) {
      try {
        $this->resolve('t5840', $wrong + $good);
        self::fail($message);
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString($message, $exception->getMessage());
      }
    }
    self::assertStringContainsString('acreditada a Pedro Consultor', $this->resolve('t5840', $good));
    $sale = $this->db->getRow('SELECT * FROM wp_jet_cct_inmuebles_vendidos WHERE _ID = 2');
    self::assertSame(['64395', '5840', '8', '180000000', 'Cliente Dos'], [$sale['id_inmueble'], $sale['id__ticket'], $sale['id_empleado'], $sale['valor'], $sale['cliente']]);
    $cases = $this->cases();
    self::assertArrayNotHasKey('t5840', $cases, 'Ahora sale por su venta.');
    self::assertSame(['El inmueble está como Publico'], $cases['v2']['problemas'], 'Falta despublicarlo.');
    self::assertSame('Publico', $this->db->getVar("SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo = '64395'"), 'No cambia el inmueble.');
    $this->expectExceptionMessage('ya no está en la lista');
    $this->resolve('t5840', $good);
  }

  public function testExternalNotSoldAndPendingDoNotTouchTheGoals(): void
  {
    $this->resolve('t5840', ['decision' => 'externa', 'vendedor' => 'otra', 'inmobiliaria' => ['Raíz Nueva'], 'nota' => '<b>Lo dijo</b> el propietario']);
    $case = $this->cases()['t5840'];
    self::assertSame(['externas', 'Raíz Nueva', 'Lo dijo el propietario'], [$case['grupo'], $case['revision']['inmobiliaria'], $case['revision']['nota']]);
    $this->resolve('t5840', ['decision' => 'pendiente', 'nota' => 'Falta hablar con el propietario']);
    self::assertSame('por_revisar', $this->cases()['t5840']['grupo'], 'Se puede corregir.');
    $this->resolve('t5840', ['decision' => 'no_vendido', 'nota' => 'La tarea se cerró por error']);
    self::assertSame('descartadas', $this->cases()['t5840']['grupo']);
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles_vendidos'));
    $log = json_decode((string) $this->db->getVar("SELECT historial FROM wp_scm_sale_reviews WHERE clave = 't5840'"), true);
    self::assertSame(['externa', 'pendiente', 'no_vendido'], array_column($log, 'clase'));
    $this->expectException(CommercialSignAccessDenied::class);
    $this->resolve('t5840', ['decision' => 'pendiente', 'nota' => 'No es mía esta venta'], '5', false);
  }

  public function testVoidingRemovesItFromTheGoalsAndKeepsACopy(): void
  {
    foreach ([['nota' => 'corto', 'confirmar' => '1'], ['nota' => 'El negocio se deshizo en la notaría']] as $wrong) {
      try {
        $this->resolve('v1', ['decision' => 'anular'] + $wrong);
        self::fail('Pide motivo y confirmación.');
      } catch (\InvalidArgumentException) {
        self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles_vendidos'));
      }
    }
    $this->resolve('v1', ['decision' => 'anular', 'nota' => 'El negocio se deshizo en la notaría', 'confirmar' => '1']);
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles_vendidos'));
    $copy = json_decode((string) $this->db->getVar("SELECT copia FROM wp_scm_sale_reviews WHERE clave = 'v1'"), true);
    self::assertSame('290000000', $copy['valor']);
    $case = $this->cases()['t10051'];
    self::assertSame(['descartadas', 'anulada'], [$case['grupo'], $case['revision']['clase']], 'La tarea sigue diciendo Vendido, pero ya está respondida.');
    self::assertStringContainsString('Se anuló la venta', (string) $this->db->getVar("SELECT observacion FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble = '95470'"));
  }

  public function testRepeatedSalesAndTheProofFromTheTask(): void
  {
    $service = new SaleReviews($this->db);
    $service->fromTask(1, '95470', 10051, 'Promesa 88', '5', $this->now);
    self::assertSame('nuestras', $this->cases()['v1']['grupo']);
    $this->db->insert('wp_jet_cct_inmuebles_vendidos', ['fecha' => $this->now, 'id_inmueble' => '95470', 'id__ticket' => '', 'id_empleado' => '5', 'valor' => '290000000']);
    $service->fromTask(2, '95470', 0, '', '5', $this->now);
    $cases = $this->cases();
    self::assertSame(['Este inmueble tiene 2 ventas registradas'], $cases['v1']['problemas']);
    self::assertCount(2, $cases['v2']['problemas']);
  }

  public function testTheViewAndItsPermissions(): void
  {
    $service = new SaleReviews($this->db);
    $html = CommercialSaleReviewsView::render($service->listing([], '1', true, $this->now), [], null, 'http://x', [['id' => '8', 'name' => 'Pedro Consultor']], ['Raíz <Nueva>']);
    self::assertStringContainsString('data-sale-review="t5840"', $html);
    self::assertStringContainsString('data-commercial-open-case="5840"', $html);
    self::assertStringContainsString('Raíz &lt;Nueva&gt;', $html);
    self::assertDoesNotMatchRegularExpression('/-slate-\d/', $html);
    self::assertContains(SaleReviews::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertContains('ventas_revisar', CommercialAccessPolicy::OPT_IN_SUBVIEWS['inmuebles']);
  }

  /** Las píldoras piden el grupo por la dirección: si el panel no lo recibe, la lista nunca cambia. */
  public function testTheChosenGroupReachesTheListing(): void
  {
    foreach ([\SCM\Controllers\CommercialDashboardController::class, \SCM\Http\Controller\CommercialApiController::class] as $class) {
      $controller = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
      $filters = (new \ReflectionMethod($class, 'propertyFilters'))->invoke($controller, ['property_subtab' => 'ventas_revisar', 'grupo_venta' => 'externas'], false);
      self::assertSame('externas', $filters['grupo_venta'] ?? '', $class);
      self::assertSame('externas', (new SaleReviews($this->db))->listing($filters, '1', true, $this->now)['grupo']);
    }
  }
}
