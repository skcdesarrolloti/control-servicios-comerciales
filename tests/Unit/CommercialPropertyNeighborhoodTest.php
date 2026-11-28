<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Commercial\CommercialPropertyNeighborhoodService;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialPropertyEntryView;
use Tests\Fixtures\CommercialPropertyEntryDatabase;

require_once dirname(__DIR__) . '/Fixtures/CommercialPropertyEntryDatabase.php';
require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';

/** Barrio de Ingresar inmueble: buscarlo o registrarlo sin duplicar, con ruta, coordenadas y código postal. */
final class CommercialPropertyNeighborhoodTest extends TestCase
{
  private Database $db;
  private CommercialAccessPolicy $policy;
  private array $previous;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_user_id'=>1,'scm_employee_id'=>'101','scm_user_cargo'=>'9','scm_user'=>'Funcionario de prueba'];
    $this->db = CommercialPropertyEntryDatabase::create();
    $this->policy = new CommercialAccessPolicy(new Settings($this->db, false, 'control_servicios_comerciales_config'), $this->db, ['11']);
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  private function service(): CommercialPropertyNeighborhoodService
  {
    return new CommercialPropertyNeighborhoodService($this->db, new CommercialPropertyEntryService($this->db, $this->policy));
  }

  /** @return array<string,string> */
  private function input(array $changes = []): array
  {
    return $changes + ['pais'=>'Colombia','departamento'=>'Antioquia','ciudad'=>'Medellín','barrio'=>'  Laureles   Estadio ','ruta_asignada'=>'1','latitud'=>'6.2442031','longitud'=>'-75.5900911','codigo_postal'=>'050031'];
  }

  public function testRegistersTheNeighborhoodWithItsRouteCoordinatesAndPostalCode(): void
  {
    $result = $this->service()->register(100, $this->input());
    self::assertTrue($result['created']);
    $row = $this->db->getRow("SELECT * FROM wp_jet_cct_barrios WHERE barrio='Laureles Estadio'");
    self::assertSame(['Medellín','Colombia','1','6.2442031','-75.5900911','050031','101','publish'], [$row['ciudad'],$row['pais'],$row['ruta_asignada'],$row['latitud'],$row['longitud'],$row['codigo_postal'],$row['cct_author_id'],$row['cct_status']]);
    self::assertSame('Laureles Estadio', $result['neighborhood']['value']);

    // El formulario ya lo ofrece y el inmueble se valida con él: la ruta sale del barrio.
    $entry = new CommercialPropertyEntryService($this->db, $this->policy);
    self::assertContains('Laureles Estadio', array_column($entry->options()['barrio'], 'value'));
  }

  public function testSameNameInTheSameCityIsNotDuplicated(): void
  {
    $again = $this->service()->register(100, $this->input(['barrio'=>'el poblado', 'ruta_asignada'=>'']));
    self::assertFalse($again['created'], 'Sin importar mayúsculas ni tildes: "el poblado" es El Poblado.');
    self::assertSame('El Poblado', $again['neighborhood']['value']);
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_barrios WHERE ciudad='Medellín' AND barrio='El Poblado'"));
    self::assertSame(CommercialPropertyNeighborhoodService::normalize('Bocagrande Ávila'), CommercialPropertyNeighborhoodService::normalize('  bocagrande   avila'));
  }

  public function testInvalidNeighborhoodDataIsRejected(): void
  {
    $before = (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_barrios');
    foreach ([['barrio'=>'X'], ['ciudad'=>'Gotham'], ['ruta_asignada'=>'99'], ['latitud'=>''], ['longitud'=>'500'], ['codigo_postal'=>'12']] as $change) {
      try { $this->service()->register(100, $this->input($change)); self::fail('Se aceptó ' . json_encode($change)); } catch (\InvalidArgumentException $exception) {}
    }
    self::assertSame($before, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_barrios'));
    $this->expectException(CommercialSignAccessDenied::class);
    $this->service()->register(200, $this->input());
  }

  public function testFormHasTheNeighborhoodPicker(): void
  {
    $html = CommercialPropertyEntryView::render(new CommercialPropertyEntryService($this->db, $this->policy), 100);
    self::assertStringContainsString('data-barrio-picker', $html);
    self::assertStringContainsString('class="cpe-native-choice cpe-barrio-native"', $html);
    self::assertStringContainsString('Registrar barrio nuevo', $html);
    self::assertMatchesRegularExpression('/data-codigo_postal=|data-latitud=/', $html, 'Cada barrio lleva sus datos para llenar el inmueble.');
  }
}
