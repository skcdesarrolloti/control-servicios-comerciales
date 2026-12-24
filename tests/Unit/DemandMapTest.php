<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Tools\DemandMap;
use SCM\Commercial\Tools\PropertyMapService;
use SCM\Commercial\Tools\ZoneEquivalences;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialPropertyMapView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Mapa de demanda: qué se le pide a Reportes, qué ve cada persona y las zonas que el equipo ubica. */
final class DemandMapTest extends TestCase
{
  private const NOW = 1801000000; // 26 de enero de 2027
  private Database $db;
  /** @var array<string,mixed> */
  private array $previousSession;
  private string $directory;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 101, 'scm_employee_id' => '101', 'scm_user_cargo' => '9', 'scm_user' => 'Consultora'];
    $this->db = CommercialCallsDatabase::create();
    $this->directory = sys_get_temp_dir() . '/scm-demanda-' . bin2hex(random_bytes(5));
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
    foreach (glob($this->directory . '/*.json') ?: [] as $file) unlink($file);
    if (is_dir($this->directory)) rmdir($this->directory);
  }

  private function fails(string $message, callable $action): void
  {
    try {
      $action();
      self::fail('Debía rechazarlo: ' . $message);
    } catch (\InvalidArgumentException|\RuntimeException $error) {
      self::assertStringContainsString($message, $error->getMessage());
    }
  }

  /** @param array<string,mixed> $grants */
  private function policy(array $grants): CommercialAccessPolicy
  {
    $settings = new Settings($this->db);
    $settings->set('commercial_permissions', ['9' => $grants]);
    return new CommercialAccessPolicy(new Settings($this->db), $this->db, ['13']);
  }

  public function testTheFinancieraLinkIsReviewedBeforeAskingReports(): void
  {
    self::assertSame(['tema' => 'Venta', 'year' => 2026, 'month_from' => 1, 'month_to' => 11], DemandMap::params(['line' => 'venta', 'year' => '2026', 'month' => '0', 'month_to' => '11'], self::NOW));
    self::assertSame(['tema' => 'Arriendo', 'year' => 2026, 'month_from' => 3, 'month_to' => 3], DemandMap::params(['line' => 'arriendo', 'year' => '2026', 'month' => '3', 'month_to' => '11'], self::NOW));
    self::assertSame(['tema' => 'Arriendo', 'year' => 2027, 'month_from' => 1, 'month_to' => 1], DemandMap::params(['line' => "x' OR 1=1", 'month_to' => '12'], self::NOW), 'Este año, hasta el mes en que vamos.');
    self::assertSame('Casa', DemandMap::params(['tipo' => ' <b>Casa</b> '], self::NOW)['tipo']);
    $this->fails('Elige un año', fn() => DemandMap::params(['year' => '2030'], self::NOW));
    $this->fails('no ha llegado', fn() => DemandMap::params(['year' => '2027', 'month' => '5'], self::NOW));
    $this->fails('mes válido', fn() => DemandMap::params(['year' => '2026', 'month' => '13'], self::NOW));
  }

  public function testEachPersonOnlyAsksForWhatTheyCanSee(): void
  {
    self::assertSame(['rol' => 'consultor', 'id_empleado' => '101'], DemandMap::scope($this->policy(['views' => ['herramientas', 'abiertos'], 'scope' => []]), '101'));
    self::assertSame(['rol' => 'gerencia'], DemandMap::scope($this->policy(['views' => ['herramientas', 'abiertos'], 'scope' => ['abiertos' => 'all']]), '101'));
    $this->fails('quién eres', fn() => DemandMap::scope($this->policy(['views' => ['herramientas'], 'scope' => []]), ''));
    $settings = new Settings($this->db);
    $with = $this->policy(['views' => ['herramientas'], 'subviews' => ['herramientas' => ['mapa_barrios']]]);
    self::assertSame('1', ModuleActivation::scope($settings, ModuleActivation::DEMAND_MAP), 'Nace en prueba.');
    self::assertFalse(DemandMap::enabled($with, $settings, '101'));
    self::assertTrue(DemandMap::enabled($with, $settings, '1'));
    self::assertContains(ZoneEquivalences::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/CommercialApiController.php');
    self::assertMatchesRegularExpression('/function zoneSave.*?demandMapAccess\(.*?ZoneEquivalences::ACTION/s', $source);
  }

  public function testItKeepsTheAnswerSomeMinutesAndSaysWhenReportsFails(): void
  {
    $asked = [];
    $answer = [200, ['success' => true, 'territorios' => [], 'base' => ['busquedas' => 3], 'filters' => ['id_empleado' => '101']]];
    $map = new DemandMap($this->directory, function (array $params) use (&$asked, &$answer): array { $asked[] = $params; return $answer; });
    $first = $map->load(['tema' => 'Venta', 'rol' => 'gerencia'], time());
    self::assertArrayNotHasKey('filters', $first, 'El número de funcionario no va al navegador.');
    $map->load(['rol' => 'gerencia', 'tema' => 'Venta'], time());
    self::assertCount(1, $asked, 'La misma consulta no se repite.');
    self::assertSame('reportes/demanda/territorio', $asked[0]['route']);
    $map->load(['tema' => 'Venta', 'rol' => 'consultor', 'id_empleado' => '101'], time());
    self::assertCount(2, $asked, 'Cada alcance tiene su propia respuesta.');
    $map->load(['tema' => 'Venta', 'rol' => 'gerencia'], time(), true);
    self::assertCount(3, $asked, 'Después de ubicar una zona se pide de nuevo.');
    $answer = [404, null];
    $this->fails('falta subir', fn() => $map->load(['tema' => 'Arriendo', 'rol' => 'gerencia'], time()));
    $answer = [401, ['success' => false]];
    $this->fails('Intenta de nuevo', fn() => $map->load(['tema' => 'Arriendo', 'rol' => 'gerencia'], time()));
  }

  public function testAZoneIsPlacedWithItsReasonAndCanBeReverted(): void
  {
    $map = new PropertyMapService($this->db);
    $manga = $map->byName('Manga');
    self::assertSame('', $map->byName('Pradera'), 'Nunca por parecido.');
    $zones = new ZoneEquivalences($this->db);
    $good = ['nombre' => 'Pradera', 'decision' => 'barrio', 'id_poligono' => $manga, 'fuente' => 'ficha', 'motivo' => 'Los dos anuncios quedan ahí'];
    $this->fails('barrio del mapa', fn() => $zones->save(['id_poligono' => 'b9999'] + $good, '101', self::NOW));
    $this->fails('cómo lo sabes', fn() => $zones->save(['fuente' => ''] + $good, '101', self::NOW));
    $this->fails('motivo', fn() => $zones->save(['motivo' => ''] + $good, '101', self::NOW));
    $this->fails('qué municipio', fn() => $zones->save(['decision' => 'otro_municipio'] + $good, '101', self::NOW));
    $this->fails('no tiene una decisión', fn() => $zones->save(['decision' => 'revertida'] + $good, '101', self::NOW));
    self::assertStringContainsString('cuenta desde ahora en Manga', $zones->save($good, '101', self::NOW));
    self::assertSame($manga, (new PropertyMapService($this->db))->byName('PRADERA'), 'El mapa de inmuebles usa la misma decisión.');
    $history = $zones->history();
    self::assertSame(['Pradera', true, 'Manga', 'Consultora Uno'], [$history[0]['nombre'], $history[0]['vigente'], $history[0]['decision'], $history[0]['quien']]);
    $zones->save(['nombre' => 'pradera', 'decision' => 'revertida', 'motivo' => 'Era otro sector'], '101', self::NOW + 5);
    self::assertSame('', (new PropertyMapService($this->db))->byName('Pradera'));
    self::assertCount(2, $zones->history(), 'Las dos quedan en el historial.');
    $zones->save(['decision' => 'otro_municipio', 'municipio' => 'Turbaco'] + $good, '101', self::NOW + 9);
    self::assertSame(['pradera'], array_keys($zones->active()));
    self::assertSame('Queda en otro municipio: Turbaco', $zones->history()[0]['decision']);
  }

  public function testTheModeAppearsOnlyWhenItIsOnAndOpensFromTheLink(): void
  {
    $data = ['rows' => [], 'totals' => [], 'sin_ubicacion' => 0, 'fuera' => 0, 'people' => []];
    self::assertStringNotContainsString('value="demanda"', CommercialPropertyMapView::render(['data' => $data], 'https://panel.test/public'));
    $demand = ['filtros' => ['line' => 'venta'], 'anios' => [2027], 'homologar' => false, 'decisiones' => [], 'fuentes' => [], 'abrir' => true, 'equipo' => false];
    $html = CommercialPropertyMapView::render(['data' => $data, 'demanda' => $demand], 'https://panel.test/public');
    self::assertStringContainsString('<option value="demanda" selected>', $html);
    self::assertStringContainsString('solo las de tus tareas', $html);
    self::assertStringNotContainsString('data-demand-map-history', $html, 'Sin el permiso no se revisan zonas.');
    self::assertStringContainsString('value="estrategia"', $html, 'Los demás modos siguen.');
    self::assertStringContainsString('data-demand-map-history', CommercialPropertyMapView::render(['data' => $data, 'demanda' => ['homologar' => true] + $demand], 'https://panel.test/public'));
  }

  public function testTheComponentDependsOnNothingFromThePanel(): void
  {
    $folder = dirname(__DIR__, 2) . '/public/assets/mapa-demanda/';
    $code = (string) file_get_contents($folder . 'mapa-demanda.js');
    foreach (['data-scm-runtime', 'Swal', 'api.php', 'SCMLoader', 'document.cookie', 'localStorage'] as $own) self::assertStringNotContainsString($own, $code);
    foreach (['estrategia', 'recomendación'] as $word) self::assertStringNotContainsString($word, mb_strtolower((string) preg_replace('~/\*.*?\*/~s', '', $code)), 'Solo cifras y explicaciones.');
    foreach (['MapLibre', 'OpenStreetMap', 'MIDAS', 'reportes/demanda/territorio', 'barrios/poligonos'] as $credit) self::assertStringContainsString($credit, (string) file_get_contents($folder . 'LEEME.md'));
  }
}
