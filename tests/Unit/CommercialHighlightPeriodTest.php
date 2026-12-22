<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialHighlightPeriod;
use SCM\Commercial\CommercialHighlights;
use SCM\Commercial\CommercialHighlightsAdmin;
use SCM\Commercial\CommercialHighlightsAgent;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Core\Database;

/** Cupos por mes del plan y vencimiento de los destacados (CommercialHighlightPeriod, CommercialHighlights::expireFinished). */
final class CommercialHighlightPeriodTest extends TestCase
{
  private Database $db;
  private int $now;

  protected function setUp(): void
  {
    $this->now = self::at('2026-12-22 08:00');
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $columns = static fn(string $field, string $type): string => implode(', ', array_map(static fn(array $p): string => '`' . $p[$field] . '` ' . $type, CommercialPropertiesRepository::PORTALS));
    $quotas = implode(', ', array_map(static fn(string $k): string => "`{$k}` INTEGER DEFAULT 0", array_keys(CommercialPropertiesRepository::PORTALS)));
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY, codigo TEXT, estado TEXT, id_funcionario TEXT, funcionario TEXT, destacado TEXT, marcado_destacado TEXT, fecha_destacado INTEGER, oportunidad TEXT, negociable TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, ciudad TEXT, barrio TEXT, estrato TEXT, precio_arriendo TEXT, precio_venta TEXT, area_privada TEXT, area_construida TEXT, habitaciones TEXT, banos TEXT, fecha_publicacion INTEGER, fecha_retoque INTEGER, foto_portada TEXT, ' . $columns('property_column', 'TEXT') . ')');
    $pdo->exec("CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, id_cargo TEXT, rol TEXT, gestion TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT, {$quotas})");
    $pdo->exec('CREATE TABLE wp_skc_destacado_solicitudes (id INTEGER PRIMARY KEY AUTOINCREMENT, codigo_inmueble TEXT, inmueble_id INTEGER, portal TEXT, razon TEXT, oportunidad TEXT, negociable TEXT, estado TEXT, solicitado_por_id TEXT, solicitado_por_nombre TEXT, quota_consumida TEXT, requested_at TEXT, completado_por_id TEXT, completado_por_nombre TEXT, completed_at TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles_destacados (_ID INTEGER PRIMARY KEY, fecha INTEGER, id_inmueble TEXT, id_empleado TEXT, empleado TEXT, observacion_destacado TEXT, veces_destacado TEXT, oportunidad TEXT, negociable TEXT, cct_author_id TEXT, cct_created TEXT, ' . $columns('history_column', 'TEXT') . ')');
    $pdo->exec('CREATE TABLE wp_jet_cct_historial_del_inmueble (_ID INTEGER PRIMARY KEY, fecha INTEGER, id_inmueble TEXT, id_empleado TEXT, funcionario TEXT, tipo_reporte TEXT, observacion TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY, funcion TEXT, valor TEXT)');
    $this->db = new Database($pdo);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '700', 'id_cargo' => '9', 'nombre' => 'Ana Consultora', 'activo' => 'Si', 'finca_raiz_silver' => 2, 'finca_raiz_gold' => 1, 'proppit_promocionados' => 1]);
  }

  private static function at(string $date): int
  {
    return (new \DateTimeImmutable($date, new \DateTimeZone('America/Bogota')))->getTimestamp();
  }

  private function highlights(?int $now = null): CommercialHighlights
  {
    return new CommercialHighlights($this->db, null, static function (): void {
    }, static function (): void {
    }, $now ?? $this->now);
  }

  /** @param array<string,string> $activated portal => fecha de activación */
  private function property(string $code, array $activated, string $state = 'Publico'): void
  {
    $row = ['codigo' => $code, 'estado' => $state, 'id_funcionario' => '700', 'funcionario' => 'Ana Consultora', 'foto_portada' => 'f', 'tipo_negocio' => 'Arriendo', 'precio_arriendo' => '1000000', 'area_privada' => '50', 'destacado' => $activated === [] ? 'No' : 'Si', 'marcado_destacado' => 'No'];
    foreach ($activated as $portal => $date) {
      $info = CommercialPropertiesRepository::PORTALS[$portal];
      $row[$info['property_column']] = 'Si';
      $row['fecha_destacado'] = self::at($date);
      $this->db->insert('wp_jet_cct_inmuebles_destacados', ['fecha' => self::at($date), 'id_inmueble' => $code, 'id_empleado' => '700', 'empleado' => 'Ana Consultora', $info['history_column'] => 'Si']);
    }
    $this->db->insert('wp_jet_cct_inmuebles', $row);
  }

  public function testTheMonthOfThePlanStartsOnItsRenewalDay(): void
  {
    $day = static fn(?int $time): ?string => $time === null ? null : CommercialHighlightPeriod::day($time);
    self::assertSame(['29/11/2026', '29/12/2026'], [$day(CommercialHighlightPeriod::start('finca_raiz_gold', $this->now)), $day(CommercialHighlightPeriod::renewal('finca_raiz_gold', $this->now))]);
    self::assertSame(['04/12/2026', '04/01/2027'], [$day(CommercialHighlightPeriod::start('ciencuadras_destacados', $this->now)), $day(CommercialHighlightPeriod::renewal('ciencuadras_destacados', $this->now))]);
    $renewal = self::at('2026-12-29 00:00');
    self::assertSame($renewal, CommercialHighlightPeriod::renewal('finca_raiz_gold', $renewal - 1));
    self::assertSame($renewal, CommercialHighlightPeriod::start('finca_raiz_gold', $renewal), 'A medianoche de Colombia ya es el mes nuevo.');
    self::assertSame('28/02/2027', $day(CommercialHighlightPeriod::renewal('finca_raiz_silver', self::at('2027-02-10 12:00'))), 'Febrero no tiene 29.');
    self::assertSame('28/02/2027', $day(CommercialHighlightPeriod::start('finca_raiz_silver', self::at('2027-03-15 12:00'))));
    self::assertNull(CommercialHighlightPeriod::start('proppit_promocionados', $this->now));
    self::assertSame('En el portal es «Asciende tu anuncio». Dura 24 horas. Cupos del mes: se renuevan el 29/12/2026.', CommercialHighlightPeriod::note('finca_raiz_silver', $this->now));
    self::assertSame('En el portal es «Superdestacado». No vence: el cupo vuelve al liberarlo.', CommercialHighlightPeriod::note('proppit_promocionados', $this->now));
  }

  public function testFinishedHighlightsAreClearedAndTheRestStay(): void
  {
    $this->property('1', ['finca_raiz_silver' => '2026-11-19 15:00']);
    $this->property('2', ['finca_raiz_gold' => '2026-11-19 15:00', 'proppit_promocionados' => '2026-08-01 10:00']);
    $this->property('3', ['finca_raiz_gold' => '2026-12-12 15:00']);
    $this->property('4', ['finca_raiz_silver' => '2026-12-21 09:00']);
    $this->property('5', ['ciencuadras_ascendidos' => '2026-10-27 10:00'], 'Arrendado');
    // Marcado sin ninguna fecha: no se sabe desde cuándo, no se toca.
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => '6', 'estado' => 'Publico', 'finca_raiz_black' => 'Si', 'destacado' => 'Si']);
    $this->db->insert('wp_skc_destacado_solicitudes', ['codigo_inmueble' => '1', 'portal' => 'finca_raiz_gold', 'estado' => 'pendiente', 'solicitado_por_id' => '700']);

    self::assertCount(3, $this->highlights()->expireFinished(true));
    self::assertSame('Si', $this->db->getVar("SELECT finca_raiz_silver FROM wp_jet_cct_inmuebles WHERE codigo = '1'"), 'La vista previa no cambia nada.');

    $done = $this->highlights()->expireFinished();
    self::assertSame([['5', 'ciencuadras_ascendidos'], ['1', 'finca_raiz_silver'], ['2', 'finca_raiz_gold']], array_map(static fn(array $row): array => [$row['codigo'], $row['portal']], $done));
    $rows = array_column($this->db->getResults('SELECT * FROM wp_jet_cct_inmuebles'), null, 'codigo');
    self::assertSame(['No', 'No', 'Si'], [$rows['1']['finca_raiz_silver'], $rows['1']['destacado'], $rows['1']['marcado_destacado']], 'Sigue marcado como pedido: tiene otra solicitud.');
    self::assertSame(['No', 'Si', 'Si'], [$rows['2']['finca_raiz_gold'], $rows['2']['proppit_promocionado'], $rows['2']['destacado']], 'Proppit no vence.');
    self::assertSame(['Si', 'Si', 'Si'], [$rows['3']['finca_raiz_gold'], $rows['4']['finca_raiz_silver'], $rows['6']['finca_raiz_black']]);
    $log = $this->db->getRow("SELECT * FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble = '2'");
    self::assertSame(['Terminó el destacado en Finca Raiz Gold: dura 30 días y se cumplieron el 19/12/2026.', '700', self::at('2026-12-19 15:00')], [$log['observacion'], $log['id_empleado'], (int) $log['fecha']]);
    self::assertSame([], $this->highlights()->expireFinished(), 'La segunda vez no hay nada.');
    self::assertCount(1, $this->highlights(self::at('2026-12-22 09:00'))->expireFinished(), 'El 4 cumple sus 24 horas a las 9.');
  }

  public function testAnActivationSpendsTheQuotaUntilThePlanRenews(): void
  {
    $this->property('1', ['finca_raiz_silver' => '2026-11-19 15:00']);
    self::assertSame([0, 2], array_values(array_intersect_key($this->highlights()->quotas('700')['finca_raiz_silver'], ['used' => 1, 'available' => 1])), 'Lo del mes anterior ya no ocupa cupo, aunque siga marcado.');
    $this->property('2', ['finca_raiz_silver' => '2026-12-20 09:00']);
    $this->highlights()->expireFinished();
    $quota = $this->highlights()->quotas('700')['finca_raiz_silver'];
    self::assertSame([1, 1], [$quota['used'], $quota['available']], 'Duró un día, pero el cupo de este mes ya se gastó.');
    self::assertSame(2, $this->highlights(self::at('2026-12-29 00:00'))->quotas('700')['finca_raiz_silver']['available'], 'El 29 vuelven los dos.');
  }

  public function testTheAgentDoesNotSpendTheSameMonthlyQuotaEveryDay(): void
  {
    foreach (['10', '11', '12', '13', '14', '15'] as $code) {
      $this->property($code, []);
    }
    $spent = 0;
    for ($day = 0; $day < 5; $day++) {
      $now = $this->now + $day * 86400;
      $highlights = $this->highlights($now);
      $result = (new CommercialHighlightsAgent($this->db, $highlights, null, null, null, null, null, $now))->run(true, false);
      $spent += count($result['people'][0]['picks'] ?? []);
      foreach ($this->db->getCol("SELECT id FROM wp_skc_destacado_solicitudes WHERE estado = 'pendiente'") as $id) {
        $highlights->complete((int) $id, '900', 'Encargada');
      }
    }
    self::assertSame(4, $spent, '2 Asciende, 1 Gold y 1 Proppit en todo el mes, aunque los Asciende terminen al día siguiente.');
    self::assertSame(0, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_inmuebles WHERE finca_raiz_silver = 'Si'"));
  }

  public function testTheAgentOnlyAsksWhereThePropertyIsPublished(): void
  {
    foreach (['10', '11', '12'] as $code) {
      $this->property($code, []);
    }
    $this->db->pdo()->exec('CREATE TABLE integrations (id INTEGER PRIMARY KEY, slug TEXT)');
    $this->db->pdo()->exec('CREATE TABLE properties (id INTEGER PRIMARY KEY, code TEXT)');
    $this->db->pdo()->exec('CREATE TABLE property_sync_statuses (id INTEGER PRIMARY KEY, property_id INTEGER, integration_id INTEGER, environment TEXT, sync_status TEXT)');
    $this->db->insert('integrations', ['id' => 1, 'slug' => 'fincaraiz']);
    $this->db->insert('integrations', ['id' => 2, 'slug' => 'proppit']);
    foreach ([[10, 1, 'synced'], [11, 1, 'error'], [11, 2, 'synced'], [12, 2, 'paused']] as [$code, $portal, $status]) {
      if ((int) $this->db->getVar('SELECT COUNT(*) FROM properties WHERE id = ?', [$code]) === 0) {
        $this->db->insert('properties', ['id' => $code, 'code' => (string) $code]);
      }
      $this->db->insert('property_sync_statuses', ['property_id' => $code, 'integration_id' => $portal, 'environment' => 'production', 'sync_status' => $status]);
    }
    $agent = new CommercialHighlightsAgent($this->db, $this->highlights(), static fn(): string => '{"elegidos":[{"codigo":"11","portal":"finca_raiz_gold","razon":"Precio","por_que":"No está allá."}]}', null, null, null, null, $this->now);
    foreach ([true, false] as $useAi) {
      $picks = $agent->plan($useAi)[0]['picks'];
      self::assertSame(['10' => 'finca_raiz_gold', '11' => 'proppit_promocionados'], array_column($picks, 'portal', 'codigo'), 'El 12 no está publicado en ninguno de los dos.');
    }
  }

  public function testTheBoardCountsTheSameAsThePerson(): void
  {
    // El tablero usa la hora real: una activación de ahora siempre es del mes en curso y una de hace 40 días no.
    $this->db->insert('wp_jet_cct_inmuebles_destacados', ['fecha' => time(), 'id_inmueble' => '1', 'id_empleado' => '700', 'finca_raiz_silver' => 'Si']);
    $this->db->insert('wp_jet_cct_inmuebles_destacados', ['fecha' => time() - 40 * 86400, 'id_inmueble' => '2', 'id_empleado' => '700', 'finca_raiz_silver' => 'Si']);
    $board = (new CommercialHighlightsAdmin($this->db))->quotaBoard(['q' => '']);
    self::assertSame([1, 1], [$board['employees'][0]['portals']['finca_raiz_silver']['used'], $this->highlights(time())->quotas('700')['finca_raiz_silver']['used']]);
  }
}
