<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Reports\CommercialRentCommissionService;
use SCM\Core\Database;
use SCM\Core\Settings;

final class CommercialRentCommissionTest extends TestCase
{
  private Database $db;
  private CommercialRentCommissionService $service;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_contratos_arrendamiento (_ID INTEGER PRIMARY KEY, estado TEXT, fecha INTEGER, fecha_entrega INTEGER, id_inmueble TEXT, valor_canon TEXT, valor_administracion TEXT, arrendatario TEXT, direccion TEXT, id_ticket_cliente TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY, codigo TEXT, id_funcionario TEXT, funcionario TEXT, id_ticket TEXT, precio_arriendo TEXT, precio_admin TEXT, tipo_inmueble TEXT, barrio TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_reportes_comerciales (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, id_inmueble TEXT, fecha INTEGER, tipo_reporte TEXT, observacion TEXT, valor INTEGER, funcionario TEXT, id_empleado TEXT, id_ticket TEXT, id_contrato TEXT, fue_pagado TEXT, exportado TEXT, fecha_realizado INTEGER)');
    $this->db = new Database($pdo);
    $after = strtotime(CommercialRentCommissionService::START . ' 10:00:00');
    $before = strtotime(CommercialRentCommissionService::START . ' 10:00:00 -5 days');
    foreach ([
      ['A1', '5', 'Jocabeth', '6665', '1.000.000', ''],
      ['A2', '5', 'Jocabeth', '', '', ''],
      ['A3', '5', 'Jocabeth', '', '', ''],
      ['A4', '7', 'Kellys', '', '', ''],
      ['A5', '5', 'Jocabeth', '', '2.000.000', '300.000'],
      ['A6', '5', 'Jocabeth', '', '', ''],
    ] as $index => [$code, $employee, $name, $ticket, $rent, $admin]) {
      $this->db->insert('wp_jet_cct_inmuebles', ['_ID' => $index + 1, 'codigo' => $code, 'id_funcionario' => $employee, 'funcionario' => $name, 'id_ticket' => $ticket, 'precio_arriendo' => $rent, 'precio_admin' => $admin, 'tipo_inmueble' => 'Apartamento', 'barrio' => 'Bocagrande']);
    }
    foreach ([
      // Primer arriendo con canon y administración del contrato: 2 % de 1.200.000.
      [1, 'Entregado', $after, 'A1', '1.004.185', '195.815', '900'],
      // A2: ya tuvo un contrato (recibido) antes: no es primera vez.
      [2, 'Recibido', $before - 86400 * 400, 'A2', '900.000', '', ''],
      [3, 'Entregado', $after, 'A2', '1.000.000', '', ''],
      // A3: el anterior fue desistido, así que este sí es el primero.
      [4, 'Desistido', null, 'A3', '', '', ''],
      [5, 'Entregado', $after, 'A3', '1.500.000', 'No aplica', '901'],
      // A4: de otro captador.
      [6, 'Entregado', $after, 'A4', '3.000.000', '', ''],
      // A5: contrato sin canon escrito: se usa el precio del inmueble.
      [7, 'Por recibir', $after, 'A5', '', '', ''],
      // A6: entregado antes de la fecha de inicio: no se cuenta.
      [8, 'Entregado', $before, 'A6', '1.000.000', '', ''],
    ] as [$id, $state, $delivered, $code, $canon, $admin, $clientTicket]) {
      $this->db->insert('wp_jet_cct_contratos_arrendamiento', ['_ID' => $id, 'estado' => $state, 'fecha' => $delivered, 'fecha_entrega' => $delivered, 'id_inmueble' => $code, 'valor_canon' => $canon, 'valor_administracion' => $admin, 'id_ticket_cliente' => $clientTicket]);
    }
    $this->service = new CommercialRentCommissionService($this->db, new Settings($this->db, false, 'control_servicios_comerciales_config'));
  }

  public function testAmountsAndCommission(): void
  {
    self::assertSame(1004185, CommercialRentCommissionService::amount('1.004.185'));
    self::assertSame(0, CommercialRentCommissionService::amount('No aplica'));
    self::assertSame(1500000, CommercialRentCommissionService::amount('1.500.000,50'));
    self::assertSame(109312, CommercialRentCommissionService::commission(4200000 + 1265615), 'Como el reporte #3639 del inmueble 59189.');
  }

  public function testOnlyFirstRentalsOfTheCaptorSinceTheStartDate(): void
  {
    $items = array_column($this->service->contracts('5'), null, 'contrato');
    self::assertSame([7, 5, 1], array_keys($items), 'Sin A2 (ya arrendado), A4 (otro captador) ni A6 (antes del inicio).');
    self::assertSame(24000, $items[1]['valor']);
    self::assertSame(1200000, $items[1]['base']);
    self::assertSame('6665', $items[1]['id_ticket'], 'La tarea de captación del inmueble.');
    self::assertSame('901', $items[5]['id_ticket'], 'Sin tarea del inmueble, la del cliente.');
    self::assertSame(30000, $items[5]['valor'], 'Administración "No aplica" cuenta como cero.');
    self::assertSame(46000, $items[7]['valor'], 'Sin canon en el contrato: precio del inmueble.');
    self::assertCount(4, $this->service->contracts(), 'El administrador ve los de todos.');
  }

  public function testReviewedEarlierContractsCanBeChargedOnce(): void
  {
    $before = strtotime(CommercialRentCommissionService::START . ' 10:00:00 -8 days');
    $this->db->insert('wp_jet_cct_inmuebles', ['_ID' => 13037, 'codigo' => '151187', 'id_funcionario' => '1508', 'funcionario' => 'Kellys', 'id_ticket' => '10819']);
    $this->db->insert('wp_jet_cct_contratos_arrendamiento', ['_ID' => CommercialRentCommissionService::EARLIER_CONTRACTS[0], 'estado' => 'Entregado', 'fecha' => $before, 'fecha_entrega' => $before, 'id_inmueble' => '151187', 'valor_canon' => '1.150.000', 'valor_administracion' => '250.000']);
    self::assertSame([['151187', 28000, 'por_cobrar']], array_map(static fn(array $item): array => [$item['id_inmueble'], $item['valor'], $item['estado']], $this->service->contracts('1508')));
    $this->service->charge('1508', 802, 'Kellys');
    $this->expectException(\DomainException::class);
    $this->service->charge('1508', 802, 'Kellys');
  }

  public function testChargeCreatesTheReportOnceWithTheSystemValue(): void
  {
    $created = $this->service->charge('5', 1, 'Jocabeth Cantillo');
    $report = $this->db->getRow('SELECT * FROM wp_jet_cct_reportes_comerciales WHERE _ID = ?', [$created['id']]);
    self::assertSame(24000, (int) $report['valor']);
    self::assertSame(['Captacion', 'A1', '1', '6665', 'No', 'No', '5'], [$report['tipo_reporte'], $report['id_inmueble'], $report['id_contrato'], $report['id_ticket'], $report['exportado'], $report['fue_pagado'], $report['id_empleado']]);
    self::assertStringStartsWith(CommercialRentCommissionService::OBSERVATION, $report['observacion']);
    $listing = $this->service->listing('cobrados', '5');
    self::assertSame([1], array_column($listing['items'], 'contrato'));
    self::assertSame(['por_cobrar' => 2, 'cobrados' => 1, 'ya_pagados' => 0], $listing['counts']);
    try {
      $this->service->charge('5', 1, 'Jocabeth Cantillo');
      self::fail('No se puede cobrar dos veces.');
    } catch (\DomainException) {
      self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_reportes_comerciales'));
    }
  }

  public function testCannotChargeSomeoneElsesOrNonFirstRentals(): void
  {
    foreach ([6, 3, 8, 99] as $contract) {
      try {
        $this->service->charge('5', $contract, 'Jocabeth');
        self::fail('Debe rechazar el contrato ' . $contract);
      } catch (\DomainException) {
        self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_reportes_comerciales'));
      }
    }
  }

  public function testPreviousManualReportsAndMarksBlockTheCharge(): void
  {
    $this->db->insert('wp_jet_cct_reportes_comerciales', ['id_inmueble' => 'A1', 'tipo_reporte' => 'Captacion', 'observacion' => 'Captación por inmueble arrendado.', 'valor' => 24000]);
    $this->db->insert('wp_jet_cct_reportes_comerciales', ['id_inmueble' => 'A3', 'tipo_reporte' => 'Visita', 'observacion' => 'Visita: el arrendador dijo que fue entregado', 'valor' => 4000]);
    $items = array_column($this->service->contracts('5'), null, 'contrato');
    self::assertSame('ya_pagados', $items[1]['estado']);
    self::assertStringContainsString('#1', $items[1]['motivo']);
    self::assertSame('por_cobrar', $items[5]['estado'], 'Una visita que menciona entregado no bloquea el cobro.');

    self::assertSame(1, $this->service->markPaid(CommercialRentCommissionService::parseCodes('A3, A3 '), 'Pagado en octubre', ['id_empleado' => '1', 'nombre' => 'Gerencia']));
    $items = array_column($this->service->contracts('5'), null, 'contrato');
    self::assertSame('ya_pagados', $items[5]['estado']);
    self::assertSame('Marcado por Gerencia: Pagado en octubre', $items[5]['motivo']);
    $this->expectException(\DomainException::class);
    try {
      $this->service->charge('5', 5, 'Jocabeth');
    } finally {
      self::assertTrue($this->service->unmark('A3'));
      self::assertSame('por_cobrar', array_column($this->service->contracts('5'), null, 'contrato')[5]['estado']);
    }
  }

  public function testSubviewIsScopedAndListedInTheMenu(): void
  {
    self::assertArrayHasKey('comisiones_arriendo', CommercialAccessPolicy::SUBVIEWS['reportes_comerciales']);
    self::assertArrayHasKey('reportes_comerciales.comisiones_arriendo', CommercialAccessPolicy::SCOPES);
    self::assertStringContainsString('comisiones_arriendo', (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/commercial-dashboard.js'));
  }
}
