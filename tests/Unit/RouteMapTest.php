<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Locations\LocationCatalogService;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Routes\RouteCatalog;
use SCM\Commercial\Routes\RouteChanges;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialPropertyMapView;

/** Rutas en el Mapa de cobertura: qué se ve, qué se mueve al cambiar una, el historial y cómo se deshace. */
final class RouteMapTest extends TestCase
{
  private const NOW = 1798120000;
  private const WHY = 'Queda de paso en ese recorrido';
  private Database $db;
  /** @var array<string,mixed> */
  private array $previous;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 7, 'scm_employee_id' => '1007', 'scm_user_cargo' => '9'];
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $meta = '_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT';
    $pdo->exec("CREATE TABLE wp_jet_cct_rutas ($meta, barrio TEXT, ruta TEXT)");
    $pdo->exec("CREATE TABLE wp_jet_cct_barrios ($meta, barrio TEXT, ciudad TEXT, pais TEXT, latitud TEXT, longitud TEXT, codigo_postal TEXT, ruta_asignada TEXT, departamento TEXT, fincaraiz_location_id TEXT)");
    foreach (['paises' => 'pais TEXT, codigo TEXT', 'departamentos' => 'departamento TEXT, pais TEXT', 'ciudades' => 'ciudad TEXT, departamento TEXT, pais TEXT'] as $table => $columns) $pdo->exec("CREATE TABLE wp_jet_cct_$table ($meta, $columns)");
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT, barrio TEXT, ciudad TEXT, ruta TEXT, estado TEXT, desea_aviso TEXT, cct_modified TEXT)');
    $pdo->exec('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_empleado TEXT, nombre TEXT, activo TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_funcionarios (id_empleado, nombre, activo) VALUES ('1007','Mercadeo Uno','Si'), ('1008','Ruta Dos','Si'), ('1009','Ya No Está','No')");
    $pdo->exec("INSERT INTO wp_jet_cct_ciudades (ciudad, departamento, pais) VALUES ('Cartagena','Bolívar','Colombia')");
    foreach (range(1, 10) as $route) $pdo->exec("INSERT INTO wp_jet_cct_rutas (ruta) VALUES ('$route')");
    $this->db = new Database($pdo);
    foreach ([
      [1, 'Manga', '4', '10.4126', '-75.5350'], [2, 'Boston', '5', '10.4125', '-75.5160'], [3, 'Líbano', '', '10.4128', '-75.5135'], [4, 'Libano', '', '10.4128', '-75.5135'],
      [5, 'Siete de Agosto', '', '19.8564', '-90.5060'], [6, 'Alto Prado', '3', '11.0045', '-74.8144'], [7, 'Turbaco', '9', '10.3300', '-75.4100'], [8, 'Mompox', '', '9.239° N', '-74.425° O'],
      [9, 'Once de Noviembre', '', '10.4020', '-75.4890'], [10, 'Olaya', '10', '10.4030', '-75.4900'],
    ] as [$id, $name, $route, $lat, $lng]) $this->db->insert('wp_jet_cct_barrios', ['_ID' => $id, 'barrio' => $name, 'ciudad' => $name === 'Mompox' ? '' : 'Cartagena', 'departamento' => 'Bolívar', 'pais' => 'Colombia', 'ruta_asignada' => $route, 'latitud' => $lat, 'longitud' => $lng, 'fincaraiz_location_id' => $name === 'Libano' ? 'fr-1' : '']);
    foreach ([
      ['100', 'Manga', '4', 'Publico', 'Si'], ['101', 'manga', '', 'Publicado', 'Si'], ['102', 'Manga', '4', 'Arrendado', 'Si'], ['103', 'Manga', '1', 'Publico', 'Si'], ['104', 'Manga', '1', 'Arrendado', 'Si'],
      ['200', 'Líbano', '2', 'Publico', 'Si'], ['201', 'Libano', '4', 'Publico', 'No'],
    ] as [$code, $name, $route, $state, $sign]) {
      $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => $code, 'barrio' => $name, 'ciudad' => 'Cartagena', 'ruta' => $route, 'estado' => $state, 'desea_aviso' => $sign, 'cct_modified' => '2026-01-01 00:00:00']);
      foreach (['ruta' => $route, 'barrio' => $name] as $key => $value) $this->db->insert('wp_postmeta', ['post_id' => (int) $code, 'meta_key' => $key, 'meta_value' => $value]);
    }
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  private function changes(): RouteChanges { return new RouteChanges($this->db); }

  private function route(string $code): string { return (string) $this->db->getVar('SELECT ruta FROM wp_jet_cct_inmuebles WHERE codigo = ?', [$code]); }

  private function barrio(int $id): string { return (string) $this->db->getVar('SELECT ruta_asignada FROM wp_jet_cct_barrios WHERE _ID = ?', [$id]); }

  private function fails(string $message, callable $action): void
  {
    try {
      $action();
    } catch (\InvalidArgumentException $error) {
      self::assertStringContainsString($message, $error->getMessage());
      return;
    }
    self::fail('Debía rechazarlo: ' . $message);
  }

  public function testTheMapSaysTheRouteOfEveryNeighborhoodAlsoOfThoseWithoutPolygon(): void
  {
    $map = (new RouteCatalog($this->db))->forMap();
    self::assertSame(['1', '2', '3', '4', '5', '6', '7', '8', '9', '10'], array_column($map['rutas'], 'nombre'));
    self::assertCount(10, array_unique(array_column($map['rutas'], 'color')));
    self::assertSame(9, $map['zonas']['turbaco']);
    $all = array_merge(...array_values($map['poligonos']));
    self::assertContains([1, 'Manga', 4], $all);
    self::assertContains([3, 'Líbano', 0], $all, 'Sin ruta también sale.');
    self::assertSame(5, $map['sin_ruta'], 'Los mismos que lista el editor.');
    self::assertFalse($this->hasTable(), 'Mirar no crea nada.');
  }

  public function testEverySignGoesByTheRouteOfItsPropertyWithItsState(): void
  {
    foreach (['tipo_negocio TEXT', 'presenta_aviso TEXT', 'fecha_retoque TEXT', 'fecha_aviso TEXT', 'fecha_captacion TEXT', 'cct_created TEXT'] as $column) $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_inmuebles ADD COLUMN ' . $column);
    $set = fn(string $code, array $values): int => $this->db->update('wp_jet_cct_inmuebles', $values + ['tipo_negocio' => 'Arriendo'], ['codigo' => $code]);
    $set('100', ['presenta_aviso' => 'Si', 'fecha_retoque' => (string) (self::NOW - 50 * 86400)]);
    $set('101', ['presenta_aviso' => 'Si']);
    $set('103', ['presenta_aviso' => 'Si', 'fecha_retoque' => (string) (self::NOW - 40 * 86400)]);
    $set('200', ['fecha_captacion' => (string) (self::NOW - 8 * 86400)]);
    $catalog = new RouteCatalog($this->db);
    self::assertEquals([
      '100' => [4, 'vencido', 50, 45], '101' => [0, 'sin_fecha', 0, 45], '103' => [1, 'alerta', 40, 45], '200' => [2, 'atrasado', 8, 5],
    ], $catalog->signs($catalog->routes(), self::NOW), 'Manga es de la Ruta 4, pero el 103 va por la 1. Los arrendados y los que no quieren aviso no cuentan.');
    self::assertCount(4, $catalog->forMap()['avisos']);
    $avisos = array_filter(array_column($catalog->forEditor()['rutas'], 'avisos', 'nombre'));
    self::assertSame(['1' => 1, '2' => 1, '4' => 1], $avisos, 'La misma cuenta del editor.');
  }

  private function hasTable(): bool { return $this->db->getVar("SELECT 1 FROM sqlite_master WHERE name = 'wp_scm_route_changes'") !== null; }

  public function testTheEditorShowsSuggestionsWithoutApplyingThem(): void
  {
    $editor = (new RouteCatalog($this->db))->forEditor();
    $rows = array_column($editor['barrios'], null, 'id');
    self::assertSame([5, 3, 3], [$rows[1]['inmuebles'], $rows[1]['publicados'], $rows[1]['avisos']]);
    self::assertSame([['103', '1']], $rows[1]['otras'], 'Solo los publicados que van por otra ruta.');
    self::assertSame(['1' => 1, '2' => 1, '4' => 1], array_filter(array_column($editor['rutas'], 'avisos', 'nombre')), 'Los avisos van por la ruta de cada inmueble, la misma cuenta de Revisar y guardar.');
    self::assertSame([1, 1], [$rows[3]['inmuebles'], $rows[4]['inmuebles']], 'Cada registro con los suyos, aunque se llamen casi igual.');
    $suggested = (array) $editor['sugerencias'];
    self::assertSame([5, 5, 'Boston'], [$suggested[3]['gerencia'], $suggested[3]['cerca'], $suggested[3]['cerca_de']]);
    self::assertSame([7, 'Boston'], [$suggested[9]['gerencia'], $suggested[9]['cerca_de']], 'La Ruta 10 no se sugiere por cercanía.');
    self::assertSame([1, 0], [$suggested[5]['gerencia'], $suggested[5]['cerca']], 'Con el punto equivocado no hay cercanía.');
    self::assertSame(0, $suggested[8]['gerencia']);
    self::assertSame([['ids' => [3, 4], 'seguro' => true]], $editor['repetidos']);
    $wrong = array_column($editor['ubicaciones'], 'motivo', 'id');
    self::assertSame('No tiene una ubicación válida.', $wrong[5]);
    self::assertSame('Su punto queda fuera de Cartagena.', $wrong[6]);
    self::assertArrayNotHasKey(1, $wrong);
    self::assertArrayNotHasKey(3, $wrong, 'El repetido ya sale en su lista.');
    self::assertSame('', $this->barrio(3));
    self::assertCount(68, RouteCatalog::proposals()['propuestas']);
  }

  public function testChangingARouteTakesThePropertiesThatFollowedItAndCanBeUndone(): void
  {
    $input = ['cambios' => [['id' => 1, 'antes' => 4, 'ruta' => 6]], 'motivo' => self::WHY];
    $preview = $this->changes()->preview($input);
    self::assertSame([3, 2, 1], [$preview['inmuebles'], $preview['avisos'], $preview['otras']]);
    $routes = array_column($preview['rutas'], null, 'nombre');
    self::assertSame([1, 0, 1, 0], [$routes['4']['antes'], $routes['4']['despues'], $routes['4']['barrios_antes'], $routes['4']['barrios_despues']]);
    self::assertSame(2, $routes['6']['despues']);
    self::assertSame('4', $this->barrio(1), 'Revisar no cambia nada.');

    self::assertSame('Manga queda en la Ruta 6, con 3 inmuebles.', $this->changes()->saveRoutes($input, '1007', self::NOW));
    self::assertSame(['6', '6', '6', '6', '1', '1'], [$this->barrio(1), $this->route('100'), $this->route('101'), $this->route('102'), $this->route('103'), $this->route('104')]);
    self::assertSame('6', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id = 101 AND meta_key = 'ruta'"));
    self::assertSame('2026-01-01 00:00:00', $this->db->getVar("SELECT cct_modified FROM wp_jet_cct_inmuebles WHERE codigo = '100'"), 'No es una actualización del inmueble.');
    self::assertSame(5, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_scm_route_changes WHERE tipo = 'inicial'"), 'Queda cómo estaban.');

    $history = $this->changes()->history();
    self::assertSame(['Mercadeo Uno', ['Manga: de Ruta 4 a Ruta 6'], 3, false], [$history[0]['quien'], $history[0]['lineas'], $history[0]['inmuebles'], $history[0]['deshecho']]);
    $this->db->update('wp_jet_cct_inmuebles', ['ruta' => '8'], ['codigo' => '102']);
    self::assertSame('Se deshizo el cambio.', $this->changes()->undo(['lote' => $history[0]['lote'], 'motivo' => 'Se asignó por error'], '1007', self::NOW + 5));
    self::assertSame(['4', '4', '', '8'], [$this->barrio(1), $this->route('100'), $this->route('101'), $this->route('102')], 'Cada uno a su ruta de antes; lo que se movió después no se toca.');
    $after = $this->changes()->history();
    self::assertSame([true, true, ''], [$after[0]['vuelta'], $after[1]['deshecho'], '']);
    $this->fails('ya se deshizo', fn() => $this->changes()->undo(['lote' => $after[1]['lote'], 'motivo' => self::WHY], '1007', self::NOW));
    $this->fails('vuelta atrás', fn() => $this->changes()->undo(['lote' => $after[0]['lote'], 'motivo' => self::WHY], '1007', self::NOW));
  }

  public function testPropertiesOnAnotherRouteOnlyMoveWhenAsked(): void
  {
    $same = [['id' => 1, 'antes' => 4, 'ruta' => 4]];
    $this->fails('ya tiene esa ruta', fn() => $this->changes()->preview(['cambios' => $same]));
    $this->changes()->saveRoutes(['cambios' => $same, 'otras' => '1', 'motivo' => self::WHY], '1007', self::NOW);
    self::assertSame(['4', '1'], [$this->route('103'), $this->route('104')], 'Lo arrendado que iba por otra conserva la suya.');
    self::assertSame(['Manga: sus inmuebles pasan a la Ruta 4'], $this->changes()->history()[0]['lineas']);
    $this->changes()->saveRoutes(['cambios' => [['id' => 1, 'antes' => 4, 'ruta' => 0]], 'motivo' => self::WHY], '1007', self::NOW);
    self::assertSame(['', '4'], [$this->barrio(1), $this->route('100')], 'Sin ruta nueva, el inmueble conserva la suya.');
  }

  public function testItRefusesWhatIsOldIncompleteOrWrongAndSavesAllOrNothing(): void
  {
    $good = ['id' => 3, 'antes' => 0, 'ruta' => 5];
    $save = fn(array $changes, string $reason = self::WHY) => $this->changes()->saveRoutes(['cambios' => $changes, 'motivo' => $reason], '1007', self::NOW);
    $this->fails('motivo', fn() => $save([$good], ''));
    $this->fails('No hay cambios', fn() => $save([]));
    $this->fails('Otra persona cambió la ruta de Manga', fn() => $save([$good, ['id' => 1, 'antes' => 2, 'ruta' => 5]]));
    self::assertSame('', $this->barrio(3), 'Ninguno queda a medias.');
    $this->fails('ruta que exista', fn() => $save([['ruta' => 99] + $good]));
    $this->fails('dos veces', fn() => $save([$good, $good]));
    $this->fails('ya no existe', fn() => $save([['id' => 999] + $good]));
    $this->fails('quién hace', fn() => $this->changes()->saveRoutes(['cambios' => [$good], 'motivo' => self::WHY], '', self::NOW));
    self::assertSame('Se cambiaron 2 barrios.', $save([$good, ['id' => 9, 'antes' => 0, 'ruta' => 7]]));
    self::assertSame('2', $this->route('200'), 'El inmueble de Líbano ya iba por la 2: se queda.');
  }

  public function testRepeatedNeighborhoodsAreMergedAndSeparatedAgain(): void
  {
    $settings = new Settings($this->db);
    $input = ['queda' => 3, 'sobra' => 4, 'motivo' => 'Es República del Líbano'];
    $this->fails('distintos', fn() => $this->changes()->saveMerge(['sobra' => 3] + $input, $settings, '1007', self::NOW));
    $this->fails('ciudades distintas', function () use ($input, $settings): void {
      $this->db->update('wp_jet_cct_barrios', ['ciudad' => 'Turbaco'], ['_ID' => 7]);
      $this->changes()->saveMerge(['sobra' => 7] + $input, $settings, '1007', self::NOW);
    });
    $settings->set('commercial_transport_zones', [['id' => 'z00000001', 'nombre' => 'Zona norte', 'valor' => 5000, 'barrios' => [4]]]);
    $this->fails('zona de transporte «Zona norte»', fn() => $this->changes()->saveMerge($input, $settings, '1007', self::NOW));
    $settings->set('commercial_transport_zones', []);
    $this->changes()->saveRoutes(['cambios' => [['id' => 3, 'antes' => 0, 'ruta' => 5]], 'motivo' => self::WHY], '1007', self::NOW);
    self::assertStringContainsString('quedó unido a Líbano (registro 3), con 1 inmueble', $this->changes()->saveMerge($input, $settings, '1007', self::NOW));
    self::assertNull($this->db->getRow('SELECT * FROM wp_jet_cct_barrios WHERE _ID = 4'));
    self::assertSame(['Líbano', '5'], array_values($this->db->getRow("SELECT barrio, ruta FROM wp_jet_cct_inmuebles WHERE codigo = '201'")));
    self::assertSame('fr-1', $this->db->getVar('SELECT fincaraiz_location_id FROM wp_jet_cct_barrios WHERE _ID = 3'), 'Lo que solo sabía el otro no se pierde.');
    $this->changes()->undo(['lote' => $this->changes()->history()[0]['lote'], 'motivo' => 'No eran el mismo'], '1007', self::NOW);
    self::assertSame(['Libano', '4'], array_values($this->db->getRow("SELECT barrio, ruta FROM wp_jet_cct_inmuebles WHERE codigo = '201'")));
    self::assertSame(['Libano', 'fr-1'], array_values($this->db->getRow('SELECT barrio, fincaraiz_location_id FROM wp_jet_cct_barrios WHERE _ID = 4')));
    self::assertSame('', $this->db->getVar('SELECT fincaraiz_location_id FROM wp_jet_cct_barrios WHERE _ID = 3'));
    self::assertSame('2', $this->route('200'));
  }

  public function testResponsibleLocationAndCoverageKeepTheirHistory(): void
  {
    $this->fails('funcionario activo', fn() => $this->changes()->saveResponsible(['ruta' => 4, 'persona' => '1009', 'motivo' => self::WHY], '1007', self::NOW));
    $this->changes()->saveResponsible(['ruta' => 4, 'persona' => '1008', 'motivo' => self::WHY], '1007', self::NOW);
    $this->fails('ya es responsable', fn() => $this->changes()->saveResponsible(['ruta' => 4, 'persona' => '1008', 'motivo' => self::WHY], '1007', self::NOW));
    self::assertSame(['id' => '1008', 'nombre' => 'Ruta Dos', 'activo' => true], (new RouteCatalog($this->db))->routes()[3]['responsable']);
    $this->db->update('wp_jet_cct_funcionarios', ['activo' => 'No'], ['id_empleado' => '1008']);
    self::assertFalse((new RouteCatalog($this->db))->routes()[3]['responsable']['activo']);

    $this->fails('dónde queda', fn() => $this->changes()->saveLocation(['id' => 5, 'lat' => '19.8', 'lng' => '-90', 'motivo' => self::WHY], '1007', self::NOW));
    $this->changes()->saveLocation(['id' => 5, 'lat' => '10.4402', 'lng' => '-75.5225', 'motivo' => self::WHY], '1007', self::NOW);
    self::assertNotContains(5, array_column((new RouteCatalog($this->db))->forEditor()['ubicaciones'], 'id'));
    $this->changes()->undo(['lote' => $this->changes()->history()[0]['lote'], 'motivo' => self::WHY], '1007', self::NOW);
    self::assertSame('19.8564', $this->db->getVar('SELECT latitud FROM wp_jet_cct_barrios WHERE _ID = 5'));

    $this->fails('tiene ruta', fn() => $this->changes()->saveCoverage(['id' => 1, 'fuera' => '1', 'motivo' => self::WHY], '1007', self::NOW));
    $this->changes()->saveCoverage(['id' => 8, 'fuera' => '1', 'motivo' => 'Es otro municipio'], '1007', self::NOW);
    $editor = (new RouteCatalog($this->db))->forEditor();
    self::assertTrue(array_column($editor['barrios'], 'fuera', 'id')[8]);
    self::assertArrayNotHasKey(8, (array) $editor['sugerencias']);
    $this->changes()->saveRoutes(['cambios' => [['id' => 8, 'antes' => 0, 'ruta' => 9]], 'motivo' => self::WHY], '1007', self::NOW);
    self::assertSame([], $this->changes()->outside(), 'Con ruta vuelve a estar en cobertura.');
  }

  public function testWhatIsChangedInUbicacionesAlsoStaysInTheHistory(): void
  {
    $city = (int) $this->db->getVar('SELECT _ID FROM wp_jet_cct_ciudades');
    $catalog = new LocationCatalogService($this->db);
    $catalog->apply(['op' => 'save', 'tipo' => 'barrios', 'id' => 1, 'fields' => ['barrio' => 'Manga', 'ciudad_id' => $city, 'ruta_asignada' => '2']], '1007');
    $catalog->apply(['op' => 'save', 'tipo' => 'barrios', 'id' => 1, 'fields' => ['barrio' => 'Manga', 'ciudad_id' => $city, 'ruta_asignada' => '2', 'codigo_postal' => '130001']], '1007');
    self::assertCount(1, $this->changes()->history(), 'Lo que no toca la ruta no se anota.');
    self::assertSame(['Manga: de Ruta 4 a Ruta 2'], $this->changes()->history()[0]['lineas']);
    self::assertSame('4', $this->route('100'), 'Desde ahí no se mueven los inmuebles.');
    $catalog->apply(['op' => 'delete', 'tipo' => 'rutas', 'id' => 9, 'confirm' => true], '1007');
    self::assertSame(['Turbaco: de Ruta 9 a sin ruta'], $this->changes()->history()[0]['lineas']);
  }

  public function testOnePropertyGoesToTheRouteOfItsNeighborhoodAndTheOthersStay(): void
  {
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => '105', 'barrio' => 'Manga', 'ciudad' => 'Cartagena', 'ruta' => '1', 'estado' => 'Publico', 'desea_aviso' => 'Si', 'cct_modified' => '2026-01-01 00:00:00']);
    $input = ['cambios' => [['id' => 1, 'antes' => 4, 'ruta' => 4]], 'otras' => '1', 'solo' => '103', 'motivo' => self::WHY];
    self::assertSame('Manga queda en la Ruta 4, con 1 inmueble.', $this->changes()->saveRoutes($input, '1007', self::NOW));
    self::assertSame(['4', '1', ''], [$this->route('103'), $this->route('105'), $this->route('101')], 'Los demás del barrio no se tocan.');
    $this->fails('ya cambió', fn() => $this->changes()->saveRoutes($input, '1007', self::NOW));
    $this->fails('ya cambió', fn() => $this->changes()->saveRoutes(['solo' => '105', 'cambios' => [['id' => 1, 'antes' => 4, 'ruta' => 6]]] + $input, '1007', self::NOW));
    $this->changes()->undo(['lote' => $this->changes()->history()[0]['lote'], 'motivo' => self::WHY], '1007', self::NOW);
    self::assertSame('1', $this->route('103'), 'Se puede deshacer.');
  }

  public function testOnlyWhoShouldSeesTheRoutesAndTheEditor(): void
  {
    $settings = new Settings($this->db);
    $grants = ['views' => ['herramientas'], 'subviews' => ['herramientas' => ['mapa_barrios']], 'actions' => []];
    $settings->set('commercial_permissions', ['9' => $grants]);
    $policy = new CommercialAccessPolicy(new Settings($this->db), $this->db, ['13']);
    self::assertSame('1', ModuleActivation::scope($settings, ModuleActivation::ROUTES), 'Nace en prueba.');
    self::assertFalse(RouteCatalog::enabled($policy, $settings, '1007'));
    self::assertTrue(RouteCatalog::enabled($policy, $settings, '1'));
    self::assertFalse(RouteCatalog::canEdit($policy, $settings, '1'), 'Ver no es cambiar.');
    self::assertContains(RouteCatalog::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/CommercialApiController.php');
    foreach (['routesLoad', 'routesPreview', 'routesSave', 'routesHistory'] as $method) self::assertMatchesRegularExpression('/function ' . $method . '\(array \$input\): never\s*\{\s*\$this->routesAccess/', $source);
    self::assertMatchesRegularExpression('/function routesAccess.*?verify\(.*?canEdit/s', $source);

    $data = ['rows' => [], 'totals' => [], 'sin_ubicacion' => 0, 'fuera' => 0, 'people' => []];
    $without = CommercialPropertyMapView::render(['data' => $data], 'https://panel.test/public');
    foreach (['data-property-map-route>', 'data-property-map-routes-compare', 'data-property-map-destination'] as $mark) self::assertStringNotContainsString($mark, $without);
    $routes = (new RouteCatalog($this->db))->forMap() + ['abrir' => true];
    $html = CommercialPropertyMapView::render(['data' => $data, 'rutas' => $routes + ['editar' => false]], 'https://panel.test/public');
    self::assertStringContainsString('<option value="rutas" selected>Rutas de avisos</option>', $html);
    self::assertStringNotContainsString('data-property-map-routes-editor', $html);
    self::assertStringContainsString('data-property-map-routes-compare', $html, 'Comparar no es cambiar.');
    self::assertStringContainsString('data-property-map-routes-editor', CommercialPropertyMapView::render(['data' => $data, 'rutas' => $routes + ['editar' => true]], 'https://panel.test/public'));
  }
}
