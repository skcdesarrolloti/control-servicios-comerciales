<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\Calls\CallSigns;
use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\Calls\CommercialCallsService;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Signs\SignPeriods;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialCallsView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Fase 23: qué aviso vio quien llamó, aparte del inmueble por el que pregunta. */
final class CallSignsTest extends TestCase
{
  private Database $db;
  /** @var array<string,mixed> */
  private array $previous;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 101, 'scm_employee_id' => '101', 'scm_user_cargo' => '9', 'scm_user' => 'Prueba'];
    $this->db = CommercialCallsDatabase::create();
    $pdo = $this->db->pdo();
    foreach (['ruta', 'punto_referencia', 'desea_aviso', 'presenta_aviso', 'fecha_aviso', 'fecha_retoque', 'fecha_publicacion'] as $column) $pdo->exec("ALTER TABLE wp_jet_cct_inmuebles ADD COLUMN {$column} TEXT");
    foreach (['wp_jet_cct_rutas (_ID INTEGER PRIMARY KEY, ruta TEXT)', 'wp_jet_cct_barrios (_ID INTEGER PRIMARY KEY, barrio TEXT, ciudad TEXT, ruta_asignada TEXT, latitud TEXT, longitud TEXT)', 'wp_jet_cct_retoques (_ID INTEGER PRIMARY KEY, id_inmueble TEXT, tipo_aviso TEXT, pego_aviso TEXT, fecha TEXT, ruta TEXT, barrio TEXT, categoria TEXT)', 'wp_jet_cct_despublicaciones (_ID INTEGER PRIMARY KEY, id_inmueble TEXT, fecha TEXT, estado TEXT)'] as $table) $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $table);
    $pdo->exec("INSERT INTO wp_jet_cct_rutas (ruta) VALUES ('4')");
    foreach (['500' => 'Si', '600' => 'No'] as $code => $placed) $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => (string) $code, 'tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Venta', 'barrio' => 'Manga', 'ruta' => '4', 'estado' => 'Publico', 'desea_aviso' => 'Si', 'presenta_aviso' => $placed, 'punto_referencia' => 'Frente al parque']);
    $this->db->insert('wp_jet_cct_retoques', ['id_inmueble' => '500', 'tipo_aviso' => 'Nuevo', 'pego_aviso' => 'Si', 'fecha' => (string) (time() - 30 * 86400), 'ruta' => '4', 'barrio' => 'Manga', 'categoria' => 'Venta']);
    (new SignPeriods($this->db))->sync(time());
    $this->mode(ModuleActivation::ACTIVE);
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  private function mode(string $mode): void
  {
    (new Settings($this->db))->set(ModuleActivation::SETTING, [ModuleActivation::SIGN_ORIGIN => ['modo' => $mode, 'prueba' => '1']]);
  }

  private function service(): CommercialCallsService
  {
    return new CommercialCallsService($this->db, new Settings($this->db), CommercialCallsDatabase::policy($this->db), [], new CommercialCallsNotifier($this->db, new Settings($this->db), static function (): void {}));
  }

  /** @param array<string,mixed> $input */
  private function save(array $input): int { return $this->service()->save(CommercialCallsDatabase::validInput($input))['id']; }

  /** @return array<string,mixed> */
  private function mark(int $call): array { return (new CallSigns($this->db, new Settings($this->db)))->last([$call])[$call] ?? []; }

  public function testTheSignIsNotThePropertyTheyAskFor(): void
  {
    $id = $this->save(['medio' => 'Aviso', 'tiene_codigo' => 'Si', 'id_inmueble' => '84016', 'aviso_codigo' => ['500']]);
    $mark = $this->mark($id);
    self::assertSame(['confirmado', '500', 'fachada', '4', 'Manga', 'venta', '1', '101'], [$mark['estado'], $mark['codigo'], $mark['clase'], $mark['ruta'], $mark['barrio'], $mark['negocio'], (string) $mark['ciclo'], $mark['id_empleado']]);
    self::assertSame('84016', $this->db->getVar('SELECT id_inmueble FROM wp_jet_cct_cct_llamadas WHERE _ID = ?', [$id]), 'La ficha por la que pregunta sigue siendo la suya.');
    // Trasladar después el inmueble no cambia de dónde vino la llamada.
    $this->db->update('wp_jet_cct_inmuebles', ['ruta' => '9'], ['codigo' => '500']);
    self::assertSame('4', $this->mark($id)['ruta']);
  }

  public function testWithoutKnowingWhichItStaysPendingWithItsReason(): void
  {
    try {
      $this->save(['medio' => 'Aviso', 'merece_ticket' => 'No']);
      self::fail('Debía preguntar qué aviso vio.');
    } catch (\InvalidArgumentException $error) {
      self::assertStringContainsString('Di qué aviso vio', $error->getMessage());
    }
    self::assertSame(0, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_cct_llamadas"), 'No quedó una llamada a medias.');
    $id = $this->save(['medio' => 'Aviso', 'merece_ticket' => 'No', 'aviso_pendiente' => 'no_recuerda']);
    self::assertSame(['pendiente', 'no_recuerda', ''], [$this->mark($id)['estado'], $this->mark($id)['motivo'], $this->mark($id)['codigo']]);
    // Se completa después; lo anterior queda guardado.
    $this->save(['id' => (string) $id, 'medio' => 'Aviso', 'aviso_codigo' => '500']);
    self::assertSame('confirmado', $this->mark($id)['estado']);
    $this->save(['id' => (string) $id, 'medio' => 'Aviso', 'aviso_codigo' => '500', 'cliente' => 'Otra Vez']);
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_call_signs'), 'Guardar lo mismo no repite.');
    // Si el medio estaba mal, deja de contar como aviso.
    $this->save(['id' => (string) $id, 'medio' => 'Referido']);
    self::assertSame('anulado', $this->mark($id)['estado']);
  }

  public function testASignThatWasNotUpThatDayIsNotConfirmed(): void
  {
    $id = $this->save(['medio' => 'Aviso', 'aviso_codigo' => ['600']]);
    self::assertSame(['por_comprobar', '600', 0], [$this->mark($id)['estado'], $this->mark($id)['codigo'], (int) $this->mark($id)['id_tramo']]);
    self::assertStringContainsString('estaba puesto ese día', $this->service()->sign(['codigo' => '500'])['texto']);
    $before = (new \DateTimeImmutable('-60 days'))->format('Y-m-d');
    self::assertSame(false, $this->service()->sign(['codigo' => '500', 'fecha' => $before, 'hora' => '10:00'])['seguro']);
    $this->expectExceptionMessage('No encontramos el inmueble #777');
    $this->save(['medio' => 'Aviso', 'aviso_codigo' => ['777'], 'celular' => '3001110009']);
  }

  public function testTheListFindsWhatIsMissing(): void
  {
    $known = $this->save(['medio' => 'Aviso', 'aviso_codigo' => ['500'], 'celular' => '3001110001']);
    $missing = $this->save(['medio' => 'Aviso', 'aviso_pendiente' => 'varios', 'celular' => '3001110002']);
    $this->save(['medio' => 'Referido', 'celular' => '3001110003']);
    $ids = fn(string $wanted): array => array_column($this->service()->listing(['ll_aviso' => $wanted])['rows'], 'id');
    self::assertSame([[$known], [$missing]], [$ids('con'), $ids('falta')]);
    self::assertCount(3, $ids(''));
    $rows = array_column($this->service()->listing([])['rows'], 'aviso', 'id');
    self::assertSame('Vio el aviso del #500', $rows[$known]['texto']);
    self::assertCount(1, array_filter($rows, static fn($sign): bool => $sign === null), 'Un referido no vio ningún aviso.');
  }

  public function testNobodyElseIsAskedWhileItIsInTrial(): void
  {
    $form = fn(): string => CommercialCallsView::form($this->service()->formData([]), $this->service()->options());
    $html = $form();
    foreach (['data-ccl-sign ', 'name="aviso_codigo[]"', 'Frente al parque'] as $mark) self::assertStringContainsString($mark, $html);
    self::assertStringNotContainsString('value="600"', $html, 'Solo se ofrecen los que están puestos.');
    foreach ([ModuleActivation::TRIAL, ModuleActivation::OFF] as $mode) {
      $this->mode($mode);
      self::assertStringNotContainsString('data-ccl-sign ', $form());
      $id = $this->save(['medio' => 'Aviso', 'aviso_codigo' => ['500'], 'celular' => '300222000' . strlen($mode)]);
      self::assertSame([], $this->mark($id), 'A los demás no les cambia nada.');
      self::assertSame('', $this->service()->listing(['ll_aviso' => 'con'])['filters']['aviso']);
    }
    $this->expectException(\RuntimeException::class);
    $this->service()->sign(['codigo' => '500']);
  }
}
