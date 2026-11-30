<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialSettingsService;
use SCM\Commercial\Locations\LocationCatalogService;
use SCM\Core\Database;
use SCM\Core\Settings;

require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';

/** Configuración › Inmuebles › Ubicaciones (antes el Gestor de ubicaciones de WordPress). */
final class CommercialLocationsTest extends TestCase
{
  private Database $db;
  private array $previous;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_user_cargo' => '13', 'scm_user_id' => 7, 'scm_employee_id' => '1007'];
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $meta = '_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT';
    $pdo->exec("CREATE TABLE wp_jet_cct_paises ($meta, pais TEXT, codigo TEXT)");
    $pdo->exec("CREATE TABLE wp_jet_cct_departamentos ($meta, departamento TEXT, pais TEXT)");
    $pdo->exec("CREATE TABLE wp_jet_cct_ciudades ($meta, ciudad TEXT, departamento TEXT, pais TEXT, ciencuadras_city_id TEXT)");
    $pdo->exec("CREATE TABLE wp_jet_cct_rutas ($meta, barrio TEXT, ruta TEXT)");
    $pdo->exec("CREATE TABLE wp_jet_cct_barrios ($meta, barrio TEXT, ciudad TEXT, pais TEXT, latitud TEXT, longitud TEXT, codigo_postal TEXT, ruta_asignada TEXT, departamento TEXT, fincaraiz_location_id TEXT)");
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT, barrio TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_paises (pais, codigo) VALUES ('Colombia','+57'), ('España','+34')");
    $pdo->exec("INSERT INTO wp_jet_cct_departamentos (departamento, pais) VALUES ('Bolívar','Colombia'), ('Antioquia','Colombia')");
    $pdo->exec("INSERT INTO wp_jet_cct_ciudades (ciudad, departamento, pais, ciencuadras_city_id) VALUES ('Cartagena','Bolívar','Colombia','327'), ('Medellín','Antioquia','Colombia','')");
    $pdo->exec("INSERT INTO wp_jet_cct_rutas (ruta) VALUES ('1'), ('2'), ('10')");
    $pdo->exec("INSERT INTO wp_jet_cct_barrios (barrio, ciudad, departamento, pais, ruta_asignada, fincaraiz_location_id) VALUES ('Manga','Cartagena','Bolívar','Colombia','1','fr-9'), ('Bocagrande','Cartagena','Bolívar','Colombia','2',''), ('Crespo','Cartagena','Bolívar','Colombia','','')");
    $pdo->exec("INSERT INTO wp_jet_cct_inmuebles (codigo, barrio) VALUES ('500','Manga'), ('501','manga')");
    $this->db = new Database($pdo);
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  private function service(): LocationCatalogService { return new LocationCatalogService($this->db); }

  private function id(string $table, string $column, string $value): int
  {
    return (int) $this->db->getVar("SELECT _ID FROM wp_jet_cct_$table WHERE $column = ?", [$value]);
  }

  public function testLoadsEveryCatalogWithRoutesUsageAndNaturalOrder(): void
  {
    $data = $this->service()->load();
    self::assertTrue($data['ready']);
    self::assertSame(['Bocagrande', 'Crespo', 'Manga'], array_column($data['barrios'], 'barrio'));
    self::assertSame(['1', '2', '10'], array_column($data['rutas'], 'ruta'));
    self::assertSame(['Manga'], array_column($data['rutas'][0]['barrios'], 'nombre'));
    self::assertSame(2, $data['barrios'][2]['inmuebles']);
    self::assertSame(3, $data['ciudades'][0]['usos']);
  }

  public function testCreatesABarrioFromItsCityWithoutDuplicatesAndWithTheRealEmployeeId(): void
  {
    $city = $this->id('ciudades', 'ciudad', 'Cartagena');
    $this->service()->apply(['op' => 'save', 'tipo' => 'barrios', 'fields' => ['barrio' => '  El   Cabrero ', 'ciudad_id' => $city, 'ruta_asignada' => '10', 'latitud' => '10,4332', 'longitud' => '-75.5412', 'codigo_postal' => '130002']], '1007');
    $row = $this->db->getRow("SELECT * FROM wp_jet_cct_barrios WHERE barrio = 'El Cabrero'");
    self::assertSame(['Cartagena', 'Bolívar', 'Colombia', '10', '10.4332', '1007', 'publish'], [$row['ciudad'], $row['departamento'], $row['pais'], $row['ruta_asignada'], $row['latitud'], $row['cct_author_id'], $row['cct_status']]);

    $this->expectExceptionMessage('ya existe');
    $this->service()->apply(['op' => 'save', 'tipo' => 'barrios', 'fields' => ['barrio' => 'el cabrero', 'ciudad_id' => $city]], '1007');
  }

  public function testEditingABarrioKeepsItsPortalIdsAndRejectsBadCoordinatesOrRoutes(): void
  {
    $id = $this->id('barrios', 'barrio', 'Manga');
    $city = $this->id('ciudades', 'ciudad', 'Cartagena');
    $this->service()->apply(['op' => 'save', 'tipo' => 'barrios', 'id' => $id, 'fields' => ['barrio' => 'Manga', 'ciudad_id' => $city, 'ruta_asignada' => '2']], '1007');
    self::assertSame(['2', 'fr-9'], array_values($this->db->getRow('SELECT ruta_asignada, fincaraiz_location_id FROM wp_jet_cct_barrios WHERE _ID = ?', [$id])));
    foreach ([['latitud' => '9.239° N'], ['ruta_asignada' => '99']] as $bad) {
      try {
        $this->service()->apply(['op' => 'save', 'tipo' => 'barrios', 'id' => $id, 'fields' => $bad + ['barrio' => 'Manga', 'ciudad_id' => $city]], '1007');
        self::fail('Debió rechazar ' . json_encode($bad));
      } catch (\InvalidArgumentException) {
        self::addToAssertionCount(1);
      }
    }
  }

  public function testRouteAssignsAndReleasesBarriosAndRenamingMovesThem(): void
  {
    $route = $this->id('rutas', 'ruta', '1');
    $crespo = $this->id('barrios', 'barrio', 'Crespo');
    $this->service()->apply(['op' => 'save', 'tipo' => 'rutas', 'id' => $route, 'fields' => ['ruta' => '1A', 'barrios' => [$crespo]]], '1007');
    self::assertSame('1A', $this->db->getVar("SELECT ruta_asignada FROM wp_jet_cct_barrios WHERE barrio = 'Crespo'"));
    self::assertSame('', $this->db->getVar("SELECT ruta_asignada FROM wp_jet_cct_barrios WHERE barrio = 'Manga'"));

    $this->service()->apply(['op' => 'unassign', 'id' => $crespo], '1007');
    self::assertSame('', $this->db->getVar("SELECT ruta_asignada FROM wp_jet_cct_barrios WHERE barrio = 'Crespo'"));

    $this->service()->apply(['op' => 'delete', 'tipo' => 'rutas', 'id' => $this->id('rutas', 'ruta', '2'), 'confirm' => true], '1007');
    self::assertSame('', $this->db->getVar("SELECT ruta_asignada FROM wp_jet_cct_barrios WHERE barrio = 'Bocagrande'"));
    self::assertSame(0, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_rutas WHERE ruta = '2'"));
  }

  public function testRenamesCascadeThroughTheCatalogs(): void
  {
    $this->service()->apply(['op' => 'save', 'tipo' => 'departamentos', 'id' => $this->id('departamentos', 'departamento', 'Bolívar'), 'fields' => ['departamento' => 'Bolivar', 'pais_id' => $this->id('paises', 'pais', 'Colombia')]], '1007');
    self::assertSame('Bolivar', $this->db->getVar("SELECT departamento FROM wp_jet_cct_ciudades WHERE ciudad = 'Cartagena'"));
    self::assertSame(3, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_barrios WHERE departamento = 'Bolivar'"));

    $this->service()->apply(['op' => 'save', 'tipo' => 'ciudades', 'id' => $this->id('ciudades', 'ciudad', 'Cartagena'), 'fields' => ['ciudad' => 'Cartagena de Indias', 'departamento_id' => $this->id('departamentos', 'departamento', 'Bolivar')]], '1007');
    self::assertSame(3, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_barrios WHERE ciudad = 'Cartagena de Indias'"));
    self::assertSame('327', $this->db->getVar("SELECT ciencuadras_city_id FROM wp_jet_cct_ciudades WHERE ciudad = 'Cartagena de Indias'"));

    $this->service()->apply(['op' => 'save', 'tipo' => 'paises', 'id' => $this->id('paises', 'pais', 'Colombia'), 'fields' => ['pais' => 'República de Colombia', 'codigo' => '+57']], '1007');
    self::assertSame(0, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_barrios WHERE pais = 'Colombia'"));
    self::assertSame(2, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_departamentos WHERE pais = 'República de Colombia'"));
  }

  public function testDeletionNeedsConfirmationAndNeverRemovesWhatIsStillUsed(): void
  {
    $cartagena = $this->id('ciudades', 'ciudad', 'Cartagena');
    foreach ([['tipo' => 'ciudades', 'id' => $cartagena, 'confirm' => true], ['tipo' => 'paises', 'id' => $this->id('paises', 'pais', 'Colombia'), 'confirm' => true], ['tipo' => 'barrios', 'id' => $this->id('barrios', 'barrio', 'Crespo')]] as $attempt) {
      try {
        $this->service()->apply(['op' => 'delete'] + $attempt, '1007');
        self::fail('Debió impedir ' . json_encode($attempt));
      } catch (\InvalidArgumentException) {
        self::addToAssertionCount(1);
      }
    }
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_ciudades WHERE _ID = ?', [$cartagena]));

    $this->service()->apply(['op' => 'delete', 'tipo' => 'paises', 'id' => $this->id('paises', 'pais', 'España'), 'confirm' => true], '1007');
    self::assertSame(0, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_paises WHERE pais = 'España'"));
  }

  public function testOnlyAdministratorsReachTheSectionThroughSettings(): void
  {
    $_SESSION['scm_user_cargo'] = '9';
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    $service = new CommercialSettingsService($this->db, $settings, new CommercialAccessPolicy($settings, $this->db, ['13']), []);
    $this->expectException(\RuntimeException::class);
    $service->save('ubicaciones', ['op' => 'delete', 'tipo' => 'paises', 'id' => 2, 'confirm' => true]);
  }

  public function testConfigurationMenuOffersTheTabInsideInmuebles(): void
  {
    $script = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/commercial-settings.js');
    self::assertStringContainsString('["ubicaciones", "Ubicaciones"]', $script);
    self::assertContains('ubicaciones', CommercialSettingsService::SECTIONS);
  }
}
