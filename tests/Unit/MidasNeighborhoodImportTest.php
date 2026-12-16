<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\Locations\MidasNeighborhoodImport;
use SCM\Commercial\Tools\PropertyMapService;
use SCM\Core\Database;

final class MidasNeighborhoodImportTest extends TestCase
{
  private Database $db;
  private string $dir;

  protected function setUp(): void
  {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $meta = '_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT';
    $pdo->exec("CREATE TABLE wp_jet_cct_barrios ($meta, barrio TEXT, ciudad TEXT, departamento TEXT, pais TEXT, ruta_asignada TEXT, latitud TEXT, longitud TEXT, codigo_postal TEXT, ciencuadras_locality_id TEXT)");
    $pdo->exec("CREATE TABLE wp_jet_cct_rutas ($meta, ruta TEXT)");
    $pdo->exec("CREATE TABLE wp_jet_cct_ciudades ($meta, ciudad TEXT, departamento TEXT, pais TEXT)");
    $pdo->exec("CREATE TABLE wp_jet_cct_departamentos ($meta, departamento TEXT, pais TEXT)");
    $pdo->exec("CREATE TABLE wp_jet_cct_paises ($meta, pais TEXT)");
    $pdo->exec("INSERT INTO wp_jet_cct_rutas (ruta) VALUES ('4'), ('8')");
    $pdo->exec("INSERT INTO wp_jet_cct_ciudades (ciudad, departamento, pais) VALUES ('Cartagena', 'Bolívar', 'Colombia')");
    $pdo->exec("INSERT INTO wp_jet_cct_departamentos (departamento, pais) VALUES ('Bolívar', 'Colombia')");
    $pdo->exec("INSERT INTO wp_jet_cct_paises (pais) VALUES ('Colombia')");
    $this->db = new Database($pdo);
    // Lo Amador (ruta 4) queda junto a Nariño; Villa Fany es Villa Fanny de MIDAS escrito de otra forma.
    $this->db->insert('wp_jet_cct_barrios', ['cct_status' => 'publish', 'barrio' => 'Lo Amador', 'ciudad' => 'Cartagena', 'ruta_asignada' => '4', 'latitud' => '10.4258', 'longitud' => '-75.5275', 'codigo_postal' => '130003', 'ciencuadras_locality_id' => '327']);
    $this->db->insert('wp_jet_cct_barrios', ['cct_status' => 'publish', 'barrio' => 'Villa Fany', 'ciudad' => 'Cartagena', 'ruta_asignada' => '8', 'latitud' => '10.3685', 'longitud' => '-75.4790', 'codigo_postal' => '130013']);
    $this->dir = sys_get_temp_dir() . '/scm-midas-' . bin2hex(random_bytes(4));
  }

  protected function tearDown(): void
  {
    foreach (glob($this->dir . '/*') ?: [] as $file) unlink($file);
    if (is_dir($this->dir)) rmdir($this->dir);
  }

  public function testPlansTheMissingNeighborhoodsWithTheirNearestRouteAndPostalCode(): void
  {
    $plan = array_column((new MidasNeighborhoodImport($this->db))->plan(), null, 'barrio');
    // Lo que el catálogo ya tiene (por nombre o por su equivalencia) no se vuelve a crear.
    self::assertArrayNotHasKey('Lo Amador', $plan);
    self::assertArrayNotHasKey('Villa Fanny', $plan);
    self::assertSame(PropertyMapService::normalize('Villa Fanny'), PropertyMapService::normalize($this->territory((new PropertyMapService($this->db))->byName('Villa Fany'))));
    // Nariño: junto a Lo Amador, toma su ruta y su código postal; su punto cae dentro del barrio.
    $narino = $plan['Nariño'];
    self::assertSame(['4', '130003', 'Lo Amador'], [$narino['ruta_asignada'], $narino['codigo_postal'], $narino['vecino']]);
    self::assertSame('Nariño', $this->territory((new PropertyMapService($this->db))->locate((float) $narino['latitud'], (float) $narino['longitud'])));
    // Tierra Bomba queda lejos de todo el catálogo: sin ruta ni código postal.
    self::assertSame(['', ''], [$plan['Tierra Bomba']['ruta_asignada'], $plan['Tierra Bomba']['codigo_postal']]);
    // Con sus tildes.
    self::assertArrayHasKey('José Antonio Galán', $plan);
    self::assertArrayHasKey('Pablo VI I', $plan);
    self::assertSame('Puerta de las Américas Parque Residencial', MidasNeighborhoodImport::displayName('Puerta de las Americas Parque Residencial'));
  }

  public function testAppliesLikeLocationsAndRevertsFromTheBackup(): void
  {
    $import = new MidasNeighborhoodImport($this->db);
    $planned = count($import->plan());
    $result = $import->apply($this->dir, '7');
    self::assertSame($planned, $result['creados']);
    self::assertFileExists($result['respaldo']);
    $narino = $this->db->getRow("SELECT * FROM wp_jet_cct_barrios WHERE barrio = 'Nariño'") ?? [];
    self::assertSame(['Cartagena', 'Bolívar', 'Colombia', '4', '130003', '327', 'publish', '7'], [$narino['ciudad'], $narino['departamento'], $narino['pais'], $narino['ruta_asignada'], $narino['codigo_postal'], $narino['ciencuadras_locality_id'], $narino['cct_status'], $narino['cct_author_id']]);
    self::assertSame([], $import->plan(), 'Ya no falta ninguno.');
    self::assertSame($planned, $import->revert($result['respaldo']));
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_barrios'));
  }

  private function territory(string $code): string
  {
    $geo = json_decode((string) file_get_contents(PropertyMapService::path()), true);
    foreach ($geo['features'] as $feature) if ($feature['properties']['codigo'] === $code) return $feature['properties']['nombre'];
    return '';
  }
}
