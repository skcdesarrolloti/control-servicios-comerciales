<?php

declare(strict_types=1);

namespace SCM\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\CommercialPropertySaleService;
use SCM\Commercial\CommercialTaskReasons;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialTicketModalView;
use Tests\Fixtures\CommercialStudiesDatabase;

/** Marcar inmueble vendido desde una tarea de venta (antes el formulario "Marcar como vendido inmueble" de WordPress). */
final class CommercialPropertySaleTest extends TestCase
{
  private Database $db;
  private array $previousSession;
  /** @var list<array{to:mixed,subject:string,html:string}> */
  private array $emails = [];

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialStudiesDatabase.php';
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->db = CommercialStudiesDatabase::create();
    // Tarea 702 (Venta, responsable 101): vinculada al 9004 y con el 9001 cotizado.
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble' => '9004'], ['_ID' => 702]);
    $this->db->insert('wp_jet_cct_cotizacion_inmuebles', ['id_ticket' => '702', 'inmuebles' => serialize(['9001'])]);
    $this->db->update('wp_jet_cct_inmuebles', ['precio_venta' => '350000000', 'destinacion' => 'Vivienda', 'tipo_negocio' => 'Venta'], ['codigo' => '9001']);
    // La registra la coordinación (303), no el responsable.
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 303, 'scm_employee_id' => '303', 'scm_user_cargo' => '13', 'scm_user' => 'Coordinación'];
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  private function service(): CommercialPropertySaleService
  {
    return new CommercialPropertySaleService($this->db, new Settings($this->db), function ($to, string $subject, string $html, array $options): void {
      $this->emails[] = ['to' => $to, 'subject' => $subject, 'html' => $html];
    });
  }

  /** @return array<string,mixed> */
  private function task(int $id = 702): array
  {
    return (array) $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$id]);
  }

  /** @param array<string,mixed> $override */
  private function sell(array $override = [], int $task = 702): array
  {
    return $this->service()->markSold($this->task($task), $override + ['codigo' => '9001', 'valor' => '$ 342.500.000', 'fecha' => '2026-12-10', 'cliente' => 'Pedro Comprador', 'observacion' => 'Pago de contado'], strtotime('2026-12-16 10:00:00'));
  }

  public function testOnlySaleTasksAndTheirLinkedOrQuotedProperties(): void
  {
    self::assertTrue(CommercialPropertySaleService::appliesTo(['tema_ayuda' => 'Venta']));
    self::assertTrue(CommercialPropertySaleService::appliesTo(['tema_ayuda' => 'Arriendo y venta']));
    self::assertFalse(CommercialPropertySaleService::appliesTo(['tema_ayuda' => 'Arriendo']));
    self::assertSame(['9004', '9001'], array_column($this->service()->candidates($this->task()), 'codigo'));
    self::assertSame(350000000, $this->service()->candidates($this->task())[1]['precio_venta']);

    try {
      $this->sell([], 700);
      self::fail('Una tarea de arriendo no marca ventas.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('solo aplica a las tareas de venta', $exception->getMessage());
    }
    foreach ([[['codigo' => '9003'], 'Elige el inmueble vendido'], [['valor' => 'abc'], 'valor exacto'], [['fecha' => '2026-12-20'], 'de hoy o de los últimos 12 meses'], [['fecha' => '10/12/2026'], 'Elige la fecha']] as [$input, $message]) {
      try {
        $this->sell($input);
        self::fail('Debe rechazar ' . json_encode($input));
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString($message, $exception->getMessage());
      }
    }
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles_vendidos'), 'Un error no registra nada.');
  }

  public function testMarkSoldWritesWhatTheWordPressFormDidAndCreditsTheTaskOwner(): void
  {
    (new Settings($this->db))->set(CommercialInternalNotifications::SETTING, [CommercialPropertySaleService::EVENT => ['202']], 1);
    $result = $this->sell();
    self::assertSame(342500000, $result['valor']);
    self::assertStringContainsString('se le acreditó a Consultora Uno', $result['message']);

    // 1. La venta, acreditada al responsable de la tarea (101), no a quien la registró (303): es lo que cuenta Reportes.
    $sale = (array) $this->db->getRow('SELECT * FROM wp_jet_cct_inmuebles_vendidos');
    self::assertSame(['9001', '702', 'Pedro Comprador', '101', 'Consultora Uno', 'Apartamento', 'Vivienda', '342500000', '303'],
      [$sale['id_inmueble'], $sale['id__ticket'], $sale['cliente'], $sale['id_empleado'], $sale['empleado'], $sale['tipo_inmueble'], $sale['destinacion'], $sale['valor'], $sale['cct_author_id']]);
    self::assertSame('2026-12-10', date('Y-m-d', (int) $sale['fecha']));
    // 2. Historial del inmueble.
    $history = (array) $this->db->getRow("SELECT * FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble = '9001'");
    self::assertSame(['Vendido', CommercialPropertySaleService::OWNER_NOTE, '702'], [$history['tipo_reporte'], $history['observacion'], $history['id_ticket']]);
    // 3. El inmueble y su post.
    $property = (array) $this->db->getRow("SELECT * FROM wp_jet_cct_inmuebles WHERE codigo = '9001'");
    self::assertSame(['Vendido', '342500000'], [$property['estado'], $property['precio_venta']]);
    $meta = fn(string $key): string => (string) $this->db->getVar('SELECT meta_value FROM wp_postmeta WHERE post_id = 9001 AND meta_key = ? ORDER BY meta_id DESC LIMIT 1', [$key]);
    self::assertSame(['Vendido', '342500000', 'No'], [$meta('estado'), $meta('valor-venta'), $meta('publicado-portales')]);
    // 4. Despublicación.
    $unpublished = (array) $this->db->getRow('SELECT * FROM wp_jet_cct_despublicaciones');
    self::assertSame(['9001', 'Vendido', 'Venta', '202'], [$unpublished['id_inmueble'], $unpublished['estado'], $unpublished['categoria_publicacion'], $unpublished['id_empleado_dueno']]);
    // 5. La tarea: cerrada como Vendido, con su motivo de cierre, sin tocar el estado administrativo.
    $task = $this->task();
    self::assertSame(['Cerrado', 'Vendido', 'Pendiente', '9001', CommercialTaskReasons::SALE_CLOSURE], [$task['estado'], $task['estado_comercial'], $task['estado_administrativo'], $task['id_inmueble'], $task['motivo_cierre']]);
    self::assertNotEmpty($task['fecha_actualizacion']);
    self::assertNotEmpty($task['cct_modified']);
    // El historial lo ve el cliente: sin valor, sin a quién se acredita ni la observación; eso va en una nota interna.
    $public = (string) $this->db->getVar("SELECT GROUP_CONCAT(respuesta) FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '702'");
    self::assertStringContainsString(sprintf(CommercialPropertySaleService::CLIENT_NOTE, '9001'), $public);
    foreach (['342.500.000', 'acreditada', 'Pago de contado'] as $internal) {
      self::assertStringNotContainsString($internal, $public);
    }
    self::assertStringContainsString('Tarea cerrada como Vendido. Inmueble #9001 vendido a Pedro Comprador por $ 342.500.000 el 10/12/2026. Venta acreditada a Consultora Uno. Pago de contado', (string) $this->db->getVar("SELECT observacion FROM wp_jet_cct_notas_ticket WHERE id_ticket = '702'"));

    // Un solo correo: el responsable y en copia los marcados; al propietario, nada.
    self::assertCount(1, $this->emails);
    self::assertSame(['101@example.test', '202@example.test'], $this->emails[0]['to']);
    self::assertStringNotContainsString('ana@example.test', json_encode($this->emails));

    // Ya vendido y con la tarea cerrada: no se repite.
    try {
      $this->sell();
      self::fail('La tarea ya está cerrada.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('ya está cerrada', $exception->getMessage());
    }
  }

  public function testNoEmailWhenTheResponsibleRegistersItThemself(): void
  {
    $_SESSION['scm_employee_id'] = '101';
    $_SESSION['scm_user_id'] = 101;
    $this->sell(['codigo' => '9004']);
    self::assertSame([], $this->emails, 'Sin marcados y registrada por el mismo responsable: no hay a quién avisar.');
    self::assertSame('101', $this->db->getVar('SELECT id_empleado FROM wp_jet_cct_inmuebles_vendidos'));
  }

  public function testModalShowsTheSaleFormOnlyInOpenSaleTasks(): void
  {
    $policy = CommercialStudiesDatabase::policy($this->db);
    $service = $this->service();
    $render = fn(int $id, bool $sale = true): string => CommercialTicketModalView::render(['ticket' => $this->task($id), 'timeline' => []] + ($sale ? ['sale' => $service->candidates($this->task($id))] : []), $policy, []);
    $html = $render(702);
    self::assertStringContainsString('data-commercial-open-workflow="sold"', $html);
    preg_match('/data-commercial-workflow-form="sold".*?<\/form>/s', $html, $form);
    self::assertStringContainsString('name="codigo" required', $form[0]);
    self::assertStringContainsString('<option value="9001" data-sale-price="350000000">', $form[0]);
    self::assertStringContainsString('name="confirmar" value="1" required', $form[0]);
    self::assertStringContainsString('se le acredita en las metas a <strong>Consultora Uno</strong>', $form[0]);
    self::assertStringNotContainsString('data-commercial-workflow-form="sold"', $render(700, false), 'Arriendo: sin el formulario.');
    $this->sell();
    self::assertStringNotContainsString('data-commercial-open-workflow="sold"', $render(702), 'Cerrada: ya no sale.');

    // El controlador: ruta, permiso de cerrar, alcance de la tarea y "Vendido" en Cerrar desviado en las de venta.
    $root = dirname(__DIR__, 2);
    self::assertStringContainsString("'commercial_ticket_mark_sold' => 'markSold'", (string) file_get_contents($root . '/src/Http/Api/CommercialActionRouter.php'));
    $controller = (string) file_get_contents($root . '/src/Http/Controller/CommercialApiController.php');
    self::assertSame(1, preg_match('/function markSold\(array \$input\): never\s*\{\s*\$this->verify\(\$input\);\s*\$this->authorize\(\'cerrar\'[^;]*;\s*\$ticketPk = [^;]*;\s*\$this->authorizeTicketScope\(\$ticketPk\);/', $controller));
    self::assertStringContainsString('Para cerrar como Vendido usa «Marcar inmueble vendido»', $controller);
    self::assertArrayHasKey(CommercialPropertySaleService::EVENT, CommercialInternalNotifications::CATALOG['inmuebles']['items'] ?? []);
  }
}
