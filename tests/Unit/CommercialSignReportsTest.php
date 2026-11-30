<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Reports\CommercialSignReportsService;
use SCM\Core\Database;
use SCM\Http\Api\CommercialActionRouter;
use Tests\Fixtures\CommercialCallsDatabase;

require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';

/** Reportes de avisos (plugin reportes-avisos): exportar los propios y pagar los exportados con quien autoriza. */
final class CommercialSignReportsTest extends TestCase
{
  private Database $db;
  private CommercialSignReportsService $service;

  protected function setUp(): void
  {
    $this->db = CommercialCallsDatabase::create();
    $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_reportes_avisos (_ID INTEGER PRIMARY KEY AUTOINCREMENT, fecha TEXT, tipo_reporte TEXT, observacion TEXT, cantidad_avisos TEXT, valor TEXT, funcionario TEXT, fue_pagado TEXT, id_empleado TEXT, id_inmueble TEXT, id_aviso TEXT, id_ticket TEXT, sucursal TEXT, exportado TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT)');
    $rows = [
      [1, '101', '2026-11-02 10:00', 'No', 'No', '500', '15000'],
      [2, '101', '2026-11-10 10:00', 'No', 'No', '600', '15000'],
      [3, '101', '2026-11-05 10:00', 'Si', 'No', '500', '15000'],
      [4, '101', '2026-10-05 10:00', 'Si', 'Si', '500', '15000'],
      [5, '202', '2026-11-03 10:00', 'Si', 'No', '700', '20000'],
      [6, '202', '2026-11-04 10:00', 'No', 'No', '700', '20000'],
    ];
    foreach ($rows as [$id, $employee, $day, $exported, $paid, $property, $value]) {
      $this->db->insert('wp_jet_cct_reportes_avisos', ['_ID' => $id, 'fecha' => (string) strtotime($day), 'tipo_reporte' => 'Retoque', 'observacion' => 'Se ha agregado un retoque de aviso al inmueble <b>' . $property . '</b> con evidencia <a href="https://x.test">Ver aviso</a>', 'valor' => $value, 'funcionario' => $employee === '101' ? 'Consultora Uno' : 'Consultor Dos', 'fue_pagado' => $paid, 'id_empleado' => $employee, 'id_inmueble' => $property, 'id_aviso' => (string) (90 + $id), 'id_ticket' => '100', 'exportado' => $exported]);
    }
    $this->service = new CommercialSignReportsService($this->db);
  }

  public function testOwnShowsOnlyTheEmployeesReportsByState(): void
  {
    $data = $this->service->own('101', 'no_exportados');
    self::assertSame([2, 1], array_column($data['items'], 'id'), 'Del más reciente al más antiguo.');
    self::assertSame(['no_exportados' => 2, 'exportados' => 1, 'pagados' => 1], $data['counts']);
    self::assertSame(['count' => 2, 'total' => 30000], $data['summary']);
    self::assertSame('Se ha agregado un retoque de aviso al inmueble 500 con evidencia', $data['items'][1]['observacion']);
    self::assertSame([1], array_column($this->service->own('101', 'no_exportados', ['inmueble' => '500'])['items'], 'id'));
    self::assertSame([2], array_column($this->service->own('101', 'no_exportados', ['desde' => '2026-11-09', 'hasta' => '2026-11-30'])['items'], 'id'));
    self::assertSame([], $this->service->own('', 'no_exportados')['items'], 'Sin saber quién es no se muestra nada.');
  }

  public function testExportMarksOnlyOwnUnexportedReports(): void
  {
    try { $this->service->export('101', [1, 6]); self::fail('Se exportó un reporte ajeno.'); }
    catch (\DomainException $exception) { self::assertStringContainsString('no son tuyos', $exception->getMessage()); }
    self::assertSame('No', $this->db->getVar('SELECT exportado FROM wp_jet_cct_reportes_avisos WHERE _ID = 1'), 'Sin cambios parciales.');
    try { $this->service->export('101', [3]); self::fail('Se volvió a exportar.'); } catch (\DomainException $exception) {}
    $items = $this->service->export('101', [2, 1]);
    self::assertSame([1, 2], array_column($items, 'id'));
    self::assertSame(['Si', 'Si'], $this->db->getCol('SELECT exportado FROM wp_jet_cct_reportes_avisos WHERE _ID IN (1, 2) ORDER BY _ID'));
    self::assertSame(3, $this->service->own('101', 'exportados')['summary']['count']);
  }

  public function testTeamFiltersAndPaysOnlyExportedReports(): void
  {
    $data = $this->service->team('no_pagados', [], 1);
    self::assertSame([3, 5], array_column($data['items'], 'id'));
    self::assertSame(['sin_exportar' => 3, 'no_pagados' => 2, 'pagados' => 1], $data['counts']);
    self::assertSame(35000, $data['summary']['total']);
    self::assertSame([['id' => '202', 'nombre' => 'Consultor Dos'], ['id' => '101', 'nombre' => 'Consultora Uno']], $data['employees'], 'Por nombre.');
    self::assertSame([5], array_column($this->service->team('no_pagados', ['funcionario' => '202'], 1)['items'], 'id'));
    try { $this->service->pay([5, 6]); self::fail('Se pagó un reporte sin exportar.'); } catch (\DomainException $exception) {}
    self::assertSame('No', $this->db->getVar('SELECT fue_pagado FROM wp_jet_cct_reportes_avisos WHERE _ID = 5'));
    self::assertSame([5, 3], array_column($this->service->pay([3, 5]), 'id'), 'Del más antiguo al más reciente, como el Excel.');
    self::assertSame(3, $this->service->team('pagados', [], 1)['summary']['count']);
  }

  public function testExcelHasTotalsAndWhoAuthorized(): void
  {
    $items = $this->service->pay([3, 5]);
    $items[0]['funcionario'] = '=HYPERLINK("x")';
    $excel = CommercialSignReportsService::excel($items, 'PAGO', 'Gerencia Comercial');
    self::assertStringContainsString('<th>Autorizado por</th>', $excel);
    self::assertStringContainsString('Gerencia Comercial', $excel);
    self::assertStringContainsString('TOTAL (2 reportes)', $excel);
    self::assertStringContainsString('$35.000', $excel);
    self::assertStringContainsString('&#039;=HYPERLINK', $excel, 'Una fórmula se escribe como texto.');
  }

  public function testEvidenceReturnsTheSignWithItsPhotos(): void
  {
    $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_retoques (_ID INTEGER PRIMARY KEY, tipo_aviso TEXT, fecha TEXT, creador TEXT, id_inmueble TEXT, barrio TEXT, ruta TEXT, punto_referencia TEXT, tipo_inmueble TEXT, categoria TEXT, pego_aviso TEXT, razon TEXT, fotos TEXT)');
    $this->db->insert('wp_jet_cct_retoques', ['_ID' => 91, 'tipo_aviso' => 'Retoque', 'fecha' => '1762000000', 'creador' => 'Consultora Uno', 'id_inmueble' => '500', 'barrio' => 'Manga', 'pego_aviso' => 'Si', 'fotos' => 'https://panel.test/file.php?n=a.jpg,javascript:alert(1),https://panel.test/file.php?n=b.jpg']);
    $data = $this->service->evidence(1);
    self::assertSame(1, $data['reporte']['id']);
    self::assertSame('Manga', $data['aviso']['barrio']);
    self::assertSame(['https://panel.test/file.php?n=a.jpg', 'https://panel.test/file.php?n=b.jpg'], $data['aviso']['fotos'], 'Solo direcciones http(s).');
    self::assertNull($this->service->evidence(2)['aviso'], 'Reporte sin aviso guardado.');
    self::assertNull($this->service->evidence(999));
  }

  public function testSubviewsActionAndEndpointsAreRegistered(): void
  {
    self::assertSame('Mis reportes de avisos', CommercialAccessPolicy::SUBVIEWS['reportes_comerciales']['mis_reportes_avisos']);
    self::assertSame('Reportes de avisos', CommercialAccessPolicy::SUBVIEWS['reportes_comerciales']['reportes_avisos']);
    self::assertArrayHasKey('avisos_pagar', CommercialAccessPolicy::ACTIONS);
    self::assertContains('avisos_pagar', CommercialAccessPolicy::OPT_IN_ACTIONS);
    $groups = (new \ReflectionClassConstant(\SCM\Views\CommercialDashboardView::class, 'PERMISSION_ACTION_GROUPS'))->getValue();
    self::assertContains('avisos_pagar', $groups['Reportes comerciales']);
    $menu = (new \ReflectionClassConstant(\SCM\Views\CommercialDashboardView::class, 'REPORT_MENU'))->getValue();
    self::assertArrayHasKey('mis_reportes_avisos', $menu);
    self::assertArrayHasKey('reportes_avisos', $menu);
    foreach (['commercial_sign_reports_own' => 'signsOwn', 'commercial_sign_reports_export' => 'signsExport', 'commercial_sign_reports_team' => 'signsTeam', 'commercial_sign_reports_pay' => 'signsPay', 'commercial_sign_reports_evidence' => 'signsEvidence'] as $action => $method) {
      self::assertSame($method, CommercialActionRouter::REPORT_ACTIONS[$action]);
    }
  }
}
