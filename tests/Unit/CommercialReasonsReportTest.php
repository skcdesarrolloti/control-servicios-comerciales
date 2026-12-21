<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Reports\CommercialReasonsReport;
use SCM\Core\Database;
use SCM\Views\CommercialDashboardView;

/** Reportes › Motivos de cierre y desistimiento: por qué se cierran, desisten y postergan las tareas y los estudios. */
final class CommercialReasonsReportTest extends TestCase
{
  private function db(bool $closedAt = true): Database
  {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (id_empleado TEXT, nombre TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_funcionarios VALUES ('11', 'Ana Pérez'), ('22', 'Luis Gómez')");
    $pdo->exec('CREATE TABLE wp_jet_cct_tickets (_ID INTEGER PRIMARY KEY, tema_ayuda TEXT, estado TEXT, estado_comercial TEXT, id_empleado TEXT, motivo_cierre TEXT, motivo_postergacion TEXT, fecha_actualizacion TEXT'
      . ($closedAt ? ', fecha_cierre INTEGER' : '') . ')');
    $pdo->exec('CREATE TABLE wp_jet_cct_estudios_aseguradoras (_ID INTEGER PRIMARY KEY, estado TEXT, estado_contrato TEXT, motivo_rechazo TEXT, razon_desistido TEXT, id_empleado TEXT, cct_modified TEXT)');
    $db = new Database($pdo);
    $dec = (new \DateTimeImmutable('2026-12-10 10:00:00', new \DateTimeZone('America/Bogota')))->getTimestamp();
    $nov = (new \DateTimeImmutable('2026-11-20 10:00:00', new \DateTimeZone('America/Bogota')))->getTimestamp();
    $rows = [
      // [tema, estado_comercial, empleado, motivo_cierre, fecha_cierre, fecha_actualizacion]
      ['Arriendo', 'Desistido', '11', 'Encontró otro inmueble', $dec, $dec],
      ['Arriendo', 'Desistido', '11', 'Encontró otro inmueble', $dec, $dec],
      ['Venta', 'Desistido', '22', 'Recibió una mejor oferta económica', $dec, $dec],
      ['Arriendo o venta', 'Desistido', '22', 'Encontró otro inmueble', $dec, $dec],
      ['Venta', 'Finalizado', '22', 'Negocio realizado', $dec, $dec],
      ['Captacion', 'Duplicado', '11', 'Tarea duplicada', $dec, $dec],
      ['Arriendo', 'Finalizado', '11', '', null, $dec], // Cerrada antes de que se pidiera el motivo: cuenta por su última actividad.
      ['Arriendo', 'Desistido', '11', 'Se cansó de esperar', $nov, $dec], // Cerrada en noviembre y tocada después: no entra.
      ['Arriendo', 'Mostrando', '11', '', null, $dec], // Abierta.
      ['Ruta interna', 'Finalizado', '11', 'Otro', $dec, $dec], // Tema que no es comercial.
    ];
    foreach ($rows as $index => [$topic, $status, $employee, $reason, $closedOn, $touched]) {
      $db->insert('wp_jet_cct_tickets', ['_ID' => $index + 1, 'tema_ayuda' => $topic, 'estado' => 'Cerrado', 'estado_comercial' => $status, 'id_empleado' => $employee, 'motivo_cierre' => $reason, 'fecha_actualizacion' => (string) $touched]
        + ($closedAt ? ['fecha_cierre' => $closedOn] : []));
    }
    $db->insert('wp_jet_cct_tickets', ['_ID' => 50, 'tema_ayuda' => 'Venta', 'estado' => 'Postergado', 'estado_comercial' => 'Postergado', 'id_empleado' => '22', 'motivo_postergacion' => 'Esperando documentos del cliente', 'fecha_actualizacion' => (string) $nov]);
    $db->insert('wp_jet_cct_estudios_aseguradoras', ['estado' => 'Rechazado', 'motivo_rechazo' => 'Codeudor no aprobado', 'id_empleado' => '11', 'cct_modified' => '2026-12-05 09:00:00']);
    $db->insert('wp_jet_cct_estudios_aseguradoras', ['estado' => 'Aprobado', 'estado_contrato' => 'Desistido', 'razon_desistido' => 'Encontró problemas en el inmueble · Humedad', 'id_empleado' => '11', 'cct_modified' => '2026-12-06 09:00:00']);
    $db->insert('wp_jet_cct_estudios_aseguradoras', ['estado' => 'Esperando respuesta', 'razon_desistido' => 'Cambio de inmueble', 'id_empleado' => '11', 'cct_modified' => '2026-12-06 09:00:00']);
    return $db;
  }

  private function reports(bool $closedAt = true): CommercialReasonsReport
  {
    $db = $this->db($closedAt);
    return new CommercialReasonsReport($db, new \SCM\Core\Settings($db));
  }

  public function testCountsReasonsByBusinessResultAndEmployee(): void
  {
    $report = $this->reports()->report('2026-12-01', '2026-12-31');
    self::assertTrue($report['ready']);
    self::assertSame(['cerradas' => 7, 'desistidas' => 4, 'con_motivo' => 6, 'sin_motivo' => 1, 'postergadas' => 1], $report['resumen']);
    self::assertSame(['Encontró otro inmueble', 'Recibió una mejor oferta económica'], array_column($report['desistimiento'], 'motivo'), 'Del más frecuente al menos.');
    self::assertSame(['arriendo' => 2, 'venta' => 0, 'arriendo_venta' => 1, 'otros' => 0], $report['desistimiento'][0]['grupos']);
    self::assertSame(75, $report['desistimiento'][0]['porcentaje']);
    self::assertSame(['Finalizado' => 1], $report['cierre'][0]['resultados'] + [], 'Los demás cierres dicen con qué resultado.');
    self::assertNotContains('Encontró otro inmueble', array_column($report['cierre'], 'motivo'), 'Los desistidos van aparte.');
    $finalizado = array_values(array_filter($report['resultados'], static fn(array $row): bool => $row['resultado'] === 'Finalizado'))[0];
    self::assertSame(['resultado' => 'Finalizado', 'total' => 2, 'con_motivo' => 1, 'sin_motivo' => 1], $finalizado);
    $ana = array_values(array_filter($report['funcionarios'], static fn(array $row): bool => $row['id'] === '11'))[0];
    self::assertSame(['id' => '11', 'nombre' => 'Ana Pérez', 'cerradas' => 4, 'desistidas' => 2, 'porcentaje' => 50, 'principal' => 'Encontró otro inmueble'], $ana);
    self::assertSame('Esperando documentos del cliente', $report['postergacion'][0]['motivo'], 'Las postergadas de hoy, sin importar las fechas.');
    self::assertSame(['Codeudor no aprobado'], array_column($report['estudios']['rechazo'], 'motivo'));
    self::assertSame(['Encontró problemas en el inmueble'], array_column($report['estudios']['desistimiento'], 'motivo'), 'Sin la observación ni el cambio de inmueble.');
    self::assertSame([['id' => '11', 'nombre' => 'Ana Pérez'], ['id' => '22', 'nombre' => 'Luis Gómez']], $report['employees']);
  }

  public function testFiltersByBusinessEmployeeAndResult(): void
  {
    $service = $this->reports();
    $sale = $service->report('2026-12-01', '2026-12-31', ['negocio' => 'venta']);
    self::assertSame(2, $sale['resumen']['cerradas']);
    self::assertSame(['Recibió una mejor oferta económica'], array_column($sale['desistimiento'], 'motivo'));
    self::assertSame([], $sale['estudios']['rechazo'], 'Los estudios son de arriendo.');
    self::assertCount(2, $sale['employees'], 'El filtro de funcionario ofrece a todos los del periodo.');

    $luis = $service->report('2026-12-01', '2026-12-31', ['funcionario' => '22', 'resultado' => 'Desistido']);
    self::assertSame(['cerradas' => 2, 'desistidas' => 2], array_intersect_key($luis['resumen'], ['cerradas' => 0, 'desistidas' => 0]));
    self::assertSame([], $luis['cierre']);
    self::assertSame('', $service->report('2026-12-01', '2026-12-31', ['negocio' => 'inventado', 'resultado' => 'Abierto'])['negocio'], 'Valores fuera de la lista se ignoran.');

    $november = $service->report('2026-11-01', '2026-11-30');
    self::assertSame(['Se cansó de esperar'], array_column($november['desistimiento'], 'motivo'), 'Cuenta por la fecha de cierre, no por la última actividad.');
  }

  public function testWithoutTheClosingDateColumnUsesTheLastActivity(): void
  {
    $report = $this->reports(false)->report('2026-12-01', '2026-12-31');
    self::assertSame(8, $report['resumen']['cerradas'], 'Sin fecha_cierre, la de noviembre tocada en diciembre cuenta en diciembre.');
  }

  public function testBusinessGroupOfEachTopic(): void
  {
    self::assertSame('arriendo', CommercialReasonsReport::group('Arriendo'));
    self::assertSame('venta', CommercialReasonsReport::group('Venta'));
    self::assertSame('arriendo_venta', CommercialReasonsReport::group('Arriendo y venta'));
    self::assertSame('otros', CommercialReasonsReport::group('Captacion'));
  }

  public function testItsOwnOptInSubviewEndpointAndMenu(): void
  {
    self::assertSame('Motivos de cierre y desistimiento', CommercialAccessPolicy::SUBVIEWS['reportes_comerciales']['motivos_cierre']);
    self::assertContains('motivos_cierre', CommercialAccessPolicy::OPT_IN_SUBVIEWS['reportes_comerciales'], 'Se marca en Permisos: no lo reciben todos.');
    self::assertArrayHasKey('reportes_comerciales.motivos_cierre', CommercialAccessPolicy::SCOPES);
    self::assertContains('motivos_cierre', CommercialDashboardView::REPORT_GROUPS['informes'][3]);
    $root = dirname(__DIR__, 2);
    self::assertStringContainsString("'commercial_reasons_report' => 'reasonsReport'", (string) file_get_contents($root . '/src/Http/Api/CommercialActionRouter.php'));
    self::assertStringContainsString("\$this->require(\$input, 'motivos_cierre');", (string) file_get_contents($root . '/src/Http/Controller/CommercialReportsApiController.php'));
    $js = (string) file_get_contents($root . '/public/assets/js/commercial-reports.js');
    self::assertStringContainsString('motivos_cierre: "commercial_reasons_report"', $js);
    self::assertStringContainsString('else if (sub === "motivos_cierre") renderReasons(data);', $js);
  }
}
