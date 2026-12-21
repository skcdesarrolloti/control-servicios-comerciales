<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\Closures\ClosureCatalog;
use SCM\Commercial\Closures\ReasonCategories;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialTaskReasons;
use SCM\Commercial\Reports\CommercialReasonsReport;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialTicketModalView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Categorías de los motivos de cierre, desistimiento y postergación: las que traen, las que se eligen y su suma en el reporte. */
final class ReasonCategoriesTest extends TestCase
{
  private Database $db;
  private Settings $settings;
  /** @var array<string,mixed> */
  private array $previousSession;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 303, 'scm_employee_id' => '303', 'scm_user_cargo' => '13', 'scm_user' => 'Prueba'];
    $this->db = CommercialCallsDatabase::create();
    // La fila de este panel, no la del inmobiliario (Settings::FUNCTION_KEY): quien la lea por su lado se equivoca de panel.
    $this->settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  public function testEveryKnownReasonHasACategory(): void
  {
    foreach (['cierre' => CommercialTaskReasons::DEFAULTS['cierre'], 'desistimiento' => array_merge(CommercialTaskReasons::DEFAULTS['desistimiento'], CommercialTaskReasons::DESIST_GLOSSARY_FALLBACK), 'postergacion' => array_merge(CommercialTaskReasons::DEFAULTS['postergacion'], ...array_values(ClosureCatalog::PAUSES))] as $list => $reasons) {
      foreach ($reasons as $reason) {
        $category = ReasonCategories::of($list, $reason);
        self::assertArrayHasKey($category, ReasonCategories::labels($list));
        if (!CommercialTaskReasons::isOther($reason)) self::assertNotSame('otros', $category, $list . ': ' . $reason . ' quedó sin categoría.');
      }
    }
    self::assertSame(['negocio', 'interno', 'competencia', 'atencion', 'otros'], array_map(static fn(string $reason): string => ReasonCategories::of('cierre', $reason), ['Inmueble vendido', 'Tarea duplicada', 'Encontró otro inmueble', 'Se cansó de esperar', 'Algo nuevo']));
    self::assertSame(['cliente', 'requisitos', 'contacto'], array_map(static fn(string $reason): string => ReasonCategories::of('postergacion', $reason), ['El cliente está de viaje o sin tiempo', 'Esperando documentos del cliente', 'Sin respuesta del cliente por ahora']));
  }

  public function testGroupsKeepEveryReasonOnceAndLeaveOtherLast(): void
  {
    $reasons = array_merge(CommercialTaskReasons::DEFAULTS['postergacion'], ['Está en vacaciones']);
    $groups = ReasonCategories::group('postergacion', $reasons);
    self::assertEqualsCanonicalizing($reasons, array_merge(...array_values($groups)));
    self::assertSame(['Está en vacaciones', 'Otro'], $groups['Otros']);
    self::assertSame('Otros', array_key_last($groups));
  }

  public function testACompanyReasonTakesTheCategoryChosenInSettings(): void
  {
    ReasonCategories::save($this->settings, ['desistimiento' => ['Se fue del país' => 'personal', 'El propietario desistió' => 'inmueble', 'Otro' => 'precio', 'Raro' => 'inventada'], 'postergacion' => ['Está en vacaciones' => 'cliente']], 1);
    $chosen = ReasonCategories::chosen($this->settings);
    self::assertSame(['desistimiento' => ['sefuedelpais' => 'personal'], 'postergacion' => ['estaenvacaciones' => 'cliente']], $chosen, 'Solo lo que cambia lo que el motivo ya trae.');
    self::assertContains('Se fue del país', ClosureCatalog::reasonGroups(['Se fue del país', 'Otro'], $chosen)['personal'], 'También al cerrar arriendo.');
    self::assertSame('otros', ReasonCategories::of('cierre', 'Se fue del país', $chosen), 'Cada lista tiene la suya.');
    $view = ReasonCategories::view($this->settings, ['desistimiento' => ['Se fue del país']]);
    self::assertSame('personal', $view['elegidas']['desistimiento']['Se fue del país']);
    ReasonCategories::save($this->settings, [], 1);
    self::assertSame([], ReasonCategories::chosen($this->settings));
  }

  public function testReportAddsUpByCategory(): void
  {
    $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN motivo_cierre TEXT');
    $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN motivo_postergacion TEXT');
    $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN fecha_cierre INTEGER');
    $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN fecha_actualizacion INTEGER');
    $day = (new \DateTimeImmutable('2026-12-10 10:00:00', new \DateTimeZone('America/Bogota')))->getTimestamp();
    foreach ([['Desistido', 'Se cansó de esperar'], ['Desistido', 'Perdió interés por falta de seguimiento'], ['Desistido', 'Recibió una mejor oferta económica'], ['Desistido', 'Se fue del país'], ['Vendido', 'Inmueble vendido']] as [$status, $reason]) {
      $this->db->insert('wp_jet_cct_tickets', ['tema_ayuda' => 'Venta', 'estado' => 'Cerrado', 'estado_comercial' => $status, 'id_empleado' => '101', 'motivo_cierre' => $reason, 'fecha_cierre' => $day]);
    }
    $this->db->insert('wp_jet_cct_tickets', ['tema_ayuda' => 'Captacion', 'estado' => 'Postergado', 'estado_comercial' => 'Postergado', 'id_empleado' => '101', 'motivo_postergacion' => 'Esperando respuesta del propietario']);
    $report = fn(Database $db): array => (new CommercialReasonsReport($db, $this->settings))->report('2026-12-01', '2026-12-31');
    $data = $report($this->db);
    self::assertSame([['categoria' => 'Nuestra atención', 'total' => 2, 'porcentaje' => 50], ['categoria' => 'Precio', 'total' => 1, 'porcentaje' => 25], ['categoria' => 'Otros', 'total' => 1, 'porcentaje' => 25]], $data['categorias']['desistimiento']);
    self::assertSame(['Negocio hecho'], array_column($data['categorias']['cierre'], 'categoria'));
    self::assertSame(['Inmueble o propietario'], array_column($data['categorias']['postergacion'], 'categoria'));
    self::assertSame('Negocio hecho', $data['cierre'][0]['categoria']);

    ReasonCategories::save($this->settings, ['desistimiento' => ['Se fue del país' => 'personal']], 1);
    self::assertContains('Decisión del cliente', array_column($report($this->db)['categorias']['desistimiento'], 'categoria'), 'Cambiarla reclasifica también lo anterior.');
  }

  public function testTaskFormsShowTheReasonsGrouped(): void
  {
    $policy = new CommercialAccessPolicy($this->settings, $this->db, ['13']);
    $detail = ['ticket' => ['_ID' => 5, 'tema_ayuda' => 'Venta', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo'], 'timeline' => [], 'reasons' => ['postergacion' => ['Está en vacaciones', 'Otro']], 'reason_categories' => ['postergacion' => ['estaenvacaciones' => 'cliente']]];
    $html = CommercialTicketModalView::render($detail, $policy, []);
    self::assertStringContainsString('<optgroup label="El cliente lo pidió"><option value="Está en vacaciones">', $html);
    self::assertStringContainsString('<optgroup label="Se fue con otro">', $html, 'En venta, al cerrar y al desistir.');
  }
}
