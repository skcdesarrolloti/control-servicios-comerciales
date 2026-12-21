<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialSettingsService;
use SCM\Commercial\Marketing\MarketingOrigin;
use SCM\Commercial\Tools\UtmCatalog;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialTicketModalView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Origen de Mercadeo de las tareas de captación: plan en Configuración, solo Mercadeo lo marca, obligatorio si viene de Mercadeo. */
final class MarketingOriginTest extends TestCase
{
  private Database $db;
  private Settings $settings;
  /** @var array<string,mixed> */
  private array $previousSession = [];

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 303, 'scm_employee_id' => '303', 'scm_user_cargo' => '13', 'scm_user' => 'Prueba'];
    $this->db = CommercialCallsDatabase::create();
    $this->settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    foreach ([['501', 'Ana Mercadeo'], ['502', 'Beto Mercadeo']] as [$id, $name]) {
      $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => $id, 'nombre' => $name, 'activo' => 'Si']);
    }
    $this->db->insert('wp_jet_cct_tickets', ['_ID' => 1, 'fecha' => 1790000000, 'tema_ayuda' => 'Captacion', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo', 'id_empleado' => '101', 'solicitante' => 'Propietaria Prueba']);
    $this->db->insert('wp_jet_cct_tickets', ['_ID' => 2, 'fecha' => 1790000000, 'tema_ayuda' => 'Arriendo', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo', 'id_empleado' => '101', 'solicitante' => 'Cliente Prueba']);
    UtmCatalog::save($this->settings, ['campanas' => [['label' => 'Propietarios Manga', 'value' => 'propietarios_manga']]], 1);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  /** Las columnas de Mercadeo en la tabla de tareas y el catálogo que lee SchemaInspector. */
  private function addColumns(): void
  {
    $pdo = $this->db->pdo();
    foreach (MarketingOrigin::COLUMNS as $column) $pdo->exec("ALTER TABLE wp_jet_cct_tickets ADD COLUMN {$column} TEXT DEFAULT ''");
    $pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'panel');
    $pdo->exec("ATTACH ':memory:' AS information_schema");
    $pdo->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
    $pdo->exec('CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT)');
    $pdo->exec("INSERT INTO information_schema.TABLES SELECT 'panel', name FROM main.sqlite_master WHERE type = 'table'");
    $pdo->exec("INSERT INTO information_schema.COLUMNS SELECT 'panel', t.name, c.name FROM main.sqlite_master t, pragma_table_info(t.name) c WHERE t.type = 'table'");
  }

  /** @return array<string,mixed> */
  private function task(int $id): array
  {
    return $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$id]) ?? [];
  }

  private function plan(): void
  {
    MarketingOrigin::saveSettings($this->settings, $this->db, ['fichas' => [
      ['codigo' => '001', 'descripcion' => 'Casa en El Recreo', 'activa' => true],
      ['codigo' => '002', 'descripcion' => 'Apartamento en Manga', 'activa' => false],
    ], 'personas' => ['501', '999']], 1);
  }

  private function assertRejected(string $message, array $input, int $task = 1): void
  {
    try {
      MarketingOrigin::prepare($this->task($task), $input, $this->settings, $this->db);
      self::fail('Debió rechazar: ' . $message);
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString($message, $exception->getMessage());
    }
  }

  public function testThePlanStartsWithTheFourteenNumbersAndIsEditable(): void
  {
    self::assertSame(['001', '014'], [MarketingOrigin::plan($this->settings)['fichas'][0]['codigo'], MarketingOrigin::plan($this->settings)['fichas'][13]['codigo']]);
    $this->plan();
    $plan = MarketingOrigin::plan($this->settings);
    self::assertSame(['001', '002'], array_column($plan['fichas'], 'codigo'));
    self::assertSame(['501'], $plan['personas'], 'Solo funcionarios activos.');
    foreach ([[['codigo' => '00 1'], 'Revisa el número'], [['codigo' => '001'], 'repetido']] as [$extra, $message]) {
      try {
        MarketingOrigin::saveSettings($this->settings, $this->db, ['fichas' => [['codigo' => '001'], $extra]], 1);
        self::fail('Debió rechazar ' . $message);
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString($message, $exception->getMessage());
      }
    }
    $view = MarketingOrigin::settingsView($this->settings, $this->db);
    self::assertSame(['Ana Mercadeo', 'Beto Mercadeo'], array_slice(array_column($view['funcionarios'], 'nombre'), 0, 2), 'Todos los activos, por nombre.');
  }

  public function testOnlyCaptureTasksAndNeedsTheColumns(): void
  {
    $this->plan();
    $this->assertRejected('add-marketing-origin-fields.php', ['origen' => 'No']);
    $this->addColumns();
    $this->assertRejected('solo se marca en las tareas de captación', ['origen' => 'No'], 2);
    self::assertFalse(MarketingOrigin::view($this->task(2), $this->settings, $this->db)['aplica']);
    self::assertTrue(MarketingOrigin::applies(['tema_ayuda' => 'Recaptacion']));
  }

  public function testItIsRequiredOnlyWhenItComesFromMarketing(): void
  {
    $this->plan();
    $this->addColumns();
    $this->assertRejected('viene de Mercadeo', []);
    $this->assertRejected('número del plan', ['origen' => 'Si', 'gestor' => '501']);
    $this->assertRejected('número del plan', ['origen' => 'Si', 'ficha' => '002', 'gestor' => '501'], 1);
    $this->assertRejected('persona de Mercadeo', ['origen' => 'Si', 'ficha' => '001', 'gestor' => '502']);
    $this->assertRejected('campaña de la lista', ['origen' => 'Si', 'ficha' => '001', 'gestor' => '501', 'campana' => 'inventada']);

    $yes = MarketingOrigin::prepare($this->task(1), ['origen' => 'Si', 'ficha' => '001', 'gestor' => '501', 'campana' => 'propietarios_manga'], $this->settings, $this->db);
    self::assertSame(['mercadeo_origen' => 'Si', 'mercadeo_ficha' => '001', 'mercadeo_campana' => 'propietarios_manga', 'mercadeo_gestor' => '501'], $yes['datos']);
    self::assertSame('Origen de Mercadeo: 001 · Casa en El Recreo · campaña Propietarios Manga · Ana Mercadeo.', $yes['nota']);
    self::assertSame('', MarketingOrigin::prepare($this->task(1), ['origen' => 'Si', 'ficha' => '001', 'gestor' => '501'], $this->settings, $this->db)['datos']['mercadeo_campana'], 'La campaña es opcional.');

    $no = MarketingOrigin::prepare($this->task(1), ['origen' => 'No', 'ficha' => '001', 'gestor' => '501'], $this->settings, $this->db);
    self::assertSame(['mercadeo_origen' => 'No', 'mercadeo_ficha' => '', 'mercadeo_campana' => '', 'mercadeo_gestor' => ''], $no['datos'], 'Si no viene de Mercadeo, no se guarda nada más.');

    // Un número desactivado y una persona que ya no es de Mercadeo se conservan en la tarea que ya los tenía.
    $this->db->update('wp_jet_cct_tickets', ['mercadeo_origen' => 'Si', 'mercadeo_ficha' => '002', 'mercadeo_gestor' => '502'], ['_ID' => 1]);
    $view = MarketingOrigin::view($this->task(1), $this->settings, $this->db);
    self::assertSame(['002 · Apartamento en Manga', 'Beto Mercadeo'], [$view['textos']['ficha'], $view['textos']['gestor']]);
    self::assertSame('Si', MarketingOrigin::prepare($this->task(1), ['origen' => 'Si', 'ficha' => '002', 'gestor' => '502'], $this->settings, $this->db)['datos']['mercadeo_origen']);
  }

  public function testOnlyMarketingSeesTheButtonAndEveryoneSeesTheOrigin(): void
  {
    $this->plan();
    $this->addColumns();
    $policy = CommercialCallsDatabase::policy($this->db);
    self::assertArrayHasKey('mercadeo_origen', CommercialAccessPolicy::ACTIONS);
    self::assertContains('mercadeo_origen', CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertContains('plan_mercadeo', CommercialSettingsService::SECTIONS);
    self::assertStringContainsString('"plan_mercadeo", "Plan de Mercadeo"', (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/commercial-settings.js'));
    self::assertStringContainsString('marketing: "commercial_ticket_marketing"', (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/commercial-dashboard.js'));

    $this->db->update('wp_jet_cct_tickets', ['mercadeo_origen' => 'Si', 'mercadeo_ficha' => '001', 'mercadeo_gestor' => '501'], ['_ID' => 1]);
    $render = fn(int $id): string => CommercialTicketModalView::render(['ticket' => $this->task($id), 'timeline' => [], 'marketing' => MarketingOrigin::view($this->task($id), $this->settings, $this->db)], $policy, []);
    $capture = $render(1);
    self::assertStringContainsString('001 · Casa en El Recreo · Ana Mercadeo', $capture);
    self::assertSame($policy->canAct('mercadeo_origen'), str_contains($capture, 'data-commercial-workflow-form="marketing"'), 'El formulario sale solo con el permiso.');
    self::assertStringNotContainsString('data-marketing-summary', $render(2), 'Solo en captación.');
  }
}
