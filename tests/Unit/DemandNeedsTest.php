<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\FollowUp\ContactLog;
use SCM\Commercial\Marketing\DemandNeeds;
use SCM\Commercial\Marketing\MarketingOrigin;
use SCM\Core\Database;
use SCM\Core\Settings;
use Tests\Fixtures\CommercialCallsDatabase;

/** Clientes sin un inmueble que les sirva: aviso a gerencia y Mercadeo, lista agrupada y número del plan con un clic. */
final class DemandNeedsTest extends TestCase
{
  private Database $db;
  /** @var list<array{para:mixed,asunto:string}> */
  private array $emails = [];
  /** @var list<array{telefono:string,plantilla:string,variables:list<string>}> */
  private array $whatsapps = [];
  /** @var array<string,mixed> */
  private array $previousSession = [];
  private const NOW = 1790100000;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 303, 'scm_employee_id' => '303', 'scm_user_cargo' => '13', 'scm_user' => 'Prueba'];
    $this->db = CommercialCallsDatabase::create();
    $pdo = $this->db->pdo();
    $pdo->exec(CommercialCallsDatabase::DEMAND_NEEDS);
    $pdo->exec('CREATE TABLE wp_jet_cct_notas_ticket (_ID INTEGER PRIMARY KEY, id_ticket TEXT, fecha INTEGER, id_empleado TEXT, observacion TEXT)');
    foreach (['barrios_pedidos', 'presupuesto_minimo', 'incluye_administracion'] as $column) {
      if ((int) $this->db->getVar("SELECT COUNT(*) FROM pragma_table_info('wp_jet_cct_tickets') WHERE name = ?", [$column]) === 0) $pdo->exec("ALTER TABLE wp_jet_cct_tickets ADD COLUMN {$column} TEXT DEFAULT ''");
    }
    (new Settings($this->db))->set('internal_admin_notifications', ['demanda_sin_oferta' => ['303']]);
    $task = fn(int $id, string $topic, string $status, string $owner, array $extra = []) => $this->db->insert('wp_jet_cct_tickets', $extra + [
      '_ID' => $id, 'fecha' => self::NOW - 86400, 'tema_ayuda' => $topic, 'estado' => 'En proceso', 'estado_comercial' => $status, 'id_empleado' => $owner,
      'nombre_empleado' => $owner === '101' ? 'Consultora Uno' : 'Consultor Dos', 'solicitante' => 'Cliente ' . $id, 'tipo_inmueble' => 'Apartamento',
      'barrios_pedidos' => 'Manga, Crespo', 'presupuesto' => '2500000',
    ]);
    $task(1, 'Arriendo', 'En busqueda', '101');
    $task(2, 'Venta', 'Mostrando', '202', ['tipo_inmueble' => 'Casa', 'barrios_pedidos' => 'El Recreo', 'presupuesto' => '', 'precio' => '450000000']);
    $task(3, 'Captacion', 'En busqueda', '101');
    $task(4, 'Arriendo', 'Nuevo', '101');
    $task(5, 'Arriendo', 'En busqueda', '202', ['barrios_pedidos' => 'Crespo, Manga']);
    $this->db->insert('wp_jet_cct_notas_ticket', ['id_ticket' => '2', 'fecha' => self::NOW - 3600, 'id_empleado' => '202', 'observacion' => ContactLog::noOffer(['detalle' => 'Casa en El Recreo hasta 450 millones', 'informado' => 'Si'])]);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  private function notifier(): CommercialCallsNotifier
  {
    return new CommercialCallsNotifier($this->db, new Settings($this->db),
      function ($to, string $subject): void { $this->emails[] = ['para' => $to, 'asunto' => $subject]; },
      function (string $phone, string $template, array $components): void {
        $this->whatsapps[] = ['telefono' => $phone, 'plantilla' => $template, 'variables' => array_column($components[0]['parameters'] ?? [], 'text')];
      });
  }

  public function testTasksInSearchOrWithoutOfferAreNeedsAndOnlyTheMarkedAreNotified(): void
  {
    $needs = new DemandNeeds($this->db);
    self::assertSame(['nuevas' => 3, 'cerradas' => 0], $needs->run($this->notifier(), self::NOW, ''), 'En búsqueda (1, 5) y sin oferta (2); captación y la tarea normal no.');
    self::assertCount(3, $this->emails);
    self::assertSame(['303@example.test'], (array) $this->emails[0]['para'], 'Solo los marcados: el consultor/a no.');
    self::assertSame(CommercialCallsNotifier::TEMPLATE_DEMAND_NEED, $this->whatsapps[0]['plantilla']);
    self::assertSame(['nuevas' => 0, 'cerradas' => 0], $needs->run($this->notifier(), self::NOW + 300, ''), 'Una sola vez por tarea.');
    self::assertCount(3, $this->emails);
    self::assertContains('demanda_sin_oferta', CommercialInternalNotifications::events());

    $this->db->update('wp_jet_cct_tickets', ['estado_comercial' => 'Desistido', 'estado' => 'Cerrado'], ['_ID' => 2]);
    self::assertSame(['nuevas' => 0, 'cerradas' => 1], $needs->run(null, self::NOW + 600, ''));
  }

  public function testDuringTheTrialOnlyThatPersonsTasksAndOnlyThatPersonIsNotified(): void
  {
    (new DemandNeeds($this->db))->run($this->notifier(), self::NOW, '101');
    self::assertSame(['1'], array_map('strval', array_column($this->db->getResults('SELECT id_tarea FROM wp_scm_demand_needs'), 'id_tarea')));
    self::assertSame(['101@example.test'], (array) $this->emails[0]['para']);
  }

  public function testSameSearchesGoTogetherAndBecomeAPlanNumber(): void
  {
    $needs = new DemandNeeds($this->db);
    $needs->run(null, self::NOW, '');
    $overview = $needs->overview();
    self::assertSame(['Apartamento en arriendo · Manga, Crespo · Hasta $2.500.000', 'Casa en venta · El Recreo · Hasta $450.000.000'], array_column($overview['abiertas'], 'resumen'), 'Las que buscan lo mismo, juntas y primero.');
    self::assertSame([1, 5], array_column($overview['abiertas'][0]['tareas'], 'id'));

    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    self::assertSame('015', $needs->addToPlan($settings, $overview['abiertas'][0]['clave'], 1), 'El siguiente después de 001 a 014.');
    $plan = MarketingOrigin::plan($settings)['fichas'];
    self::assertSame(['015', 'Apartamento en arriendo · Manga, Crespo · Hasta $2.500.000'], [end($plan)['codigo'], end($plan)['descripcion']]);
    $after = $needs->overview();
    self::assertCount(1, $after['abiertas']);
    self::assertSame(['015' => 2], $after['por_ficha']);
    $this->expectExceptionMessage('ya no está abierta');
    $needs->addToPlan($settings, $overview['abiertas'][0]['clave'], 1);
  }
}
