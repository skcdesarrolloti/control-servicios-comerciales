<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\TaskDeliveries;
use SCM\Core\Database;
use SCM\Support\SharedNotificationsBridge;
use SCM\Views\CommercialTicketModalView;

final class TaskDeliveriesTest extends TestCase
{
  private Database $db;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE skc_notification_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, project_code TEXT, channel TEXT, destination TEXT, destination_name TEXT, payload_json TEXT, status TEXT, attempts INTEGER DEFAULT 0, max_attempts INTEGER DEFAULT 3, scheduled_at TEXT, sent_at TEXT, last_error TEXT, created_at TEXT, dedupe_key TEXT)');
    $this->db = new Database($pdo);
  }

  private function queue(string $key, string $channel, string $destination, string $status, array $extra = []): void
  {
    $this->db->insert('skc_notification_queue', $extra + [
      'project_code' => SharedNotificationsBridge::PROJECT_CODE, 'channel' => $channel, 'destination' => $destination, 'status' => $status,
      'scheduled_at' => '2026-12-04 10:00:00', 'created_at' => '2026-12-04 10:00:00', 'sent_at' => $status === 'sent' ? '2026-12-04 10:01:00' : null, 'dedupe_key' => $key,
    ]);
  }

  private const TASK = [
    'solicitante' => 'Laura Prueba', 'correo_solicitante' => 'laura@example.test', 'celular_solicitante' => '3001234567',
    'nombre_empleado' => 'Ana Consultora', 'correo_empleado' => 'ana@sucasa.test', 'celular_empleado' => '3109998888',
  ];

  public function testGroupsTaskQuoteAndStudyDeliveriesWithTheirStatus(): void
  {
    $this->queue('llamadas:tarea:7:solicitante', 'email', 'laura@example.test', 'sent');
    $this->queue('llamadas:tarea:7:whatsapp:solicitante', 'whatsapp', '573001234567', 'failed', ['last_error' => 'Número sin WhatsApp']);
    $this->queue('llamadas:tarea:7:asignado', 'email', 'ana@sucasa.test', 'pending');
    $this->queue('llamadas:tarea:7:admin', 'email', 'jefe@sucasa.test', 'sent', ['destination_name' => 'Jefe', 'payload_json' => json_encode(['cc' => ['a@x.test', 'b@x.test']])]);
    $this->queue('llamadas:tarea:7:funcionario:abc', 'email', 'laura@example.test', 'sent', ['created_at' => '2026-12-04 12:00:00']);
    $this->queue('cotizaciones:3:whatsapp', 'whatsapp', '573001234567', 'sent', ['created_at' => '2026-12-04 11:00:00']);
    $this->queue('estudios:5:creado:cliente', 'email', 'laura@example.test', 'pending', ['attempts' => 1, 'last_error' => 'SMTP ocupado', 'created_at' => '2026-12-04 13:00:00']);
    // Otra tarea (#70 empieza igual que #7) y otro panel: no salen.
    $this->queue('llamadas:tarea:70:solicitante', 'email', 'otro@example.test', 'sent');
    $this->queue('llamadas:tarea:7:solicitante', 'email', 'laura@example.test', 'sent', ['project_code' => 'control-servicios-inmobiliarios']);

    $result = (new TaskDeliveries($this->db))->forTask(7, self::TASK, [3], [5]);
    self::assertTrue($result['available']);
    self::assertSame(['sent' => 4, 'pending' => 2, 'failed' => 1], $result['counts']);
    self::assertSame(['Estudio #5 · creado', 'Respuesta al cliente', 'Cotización #3 enviada', 'Tarea creada'], array_column($result['groups'], 'label'), 'Lo más reciente primero.');
    $created = $result['groups'][3]['items'];
    self::assertSame('Cliente · Laura Prueba', $created[0]['quien'], 'Primero el cliente.');
    self::assertSame('Consultor/a · Ana Consultora', $created[2]['quien']);
    self::assertSame('Equipo · Jefe y 2 copias', $created[3]['quien']);
    $whatsapp = array_values(array_filter($created, static fn(array $item): bool => $item['canal'] === 'WhatsApp'))[0];
    self::assertSame('No se pudo enviar', $whatsapp['estado']);
    self::assertSame('Número sin WhatsApp', $whatsapp['detalle']);
    self::assertSame('Reintentando', $result['groups'][0]['items'][0]['estado']);

    $html = CommercialTicketModalView::deliveriesCard(7, $result);
    self::assertStringContainsString('Avisos enviados', $html);
    self::assertStringContainsString('<details class="group" open>', $html, 'Con un envío fallido se abre sola.');
    self::assertStringContainsString('1 sin enviar', $html);
    self::assertStringContainsString('data-commercial-deliveries-refresh data-ticket-pk="7"', $html);
    self::assertStringNotContainsString('slate-', $html);
  }

  public function testWithoutQueueOrDeliveriesSaysSo(): void
  {
    $empty = (new TaskDeliveries($this->db))->forTask(9, self::TASK);
    self::assertSame([], $empty['groups']);
    self::assertStringContainsString('aún no tiene avisos', CommercialTicketModalView::deliveriesCard(9, $empty));
    $this->db->pdo()->exec('DROP TABLE skc_notification_queue');
    $missing = (new TaskDeliveries($this->db))->forTask(9, self::TASK);
    self::assertFalse($missing['available']);
    self::assertStringContainsString('No se pudo consultar', CommercialTicketModalView::deliveriesCard(9, $missing));
  }

  public function testEndpointIsRouted(): void
  {
    $router = new \ReflectionMethod(\SCM\Http\Api\CommercialActionRouter::class, 'controllerMethod');
    self::assertSame('ticketDeliveries', $router->invoke(null, 'commercial_ticket_deliveries'));
  }
}
