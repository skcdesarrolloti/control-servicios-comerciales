<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\FollowUp\ContactLog;
use SCM\Commercial\Neighborhoods\NeighborhoodSuggester;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialTicketModalView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Barrios sugeridos: solo del catálogo, cerca o en la ruta, con inmuebles que cumplen, y lo que responde el cliente. */
final class NeighborhoodSuggesterTest extends TestCase
{
  private const NOW = 1790000000;

  private Database $db;
  /** @var array<string,mixed> */
  private array $previousSession;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 303, 'scm_employee_id' => '303', 'scm_user_cargo' => '13', 'scm_user' => 'Prueba'];
    $this->db = CommercialCallsDatabase::create();
    $this->db->pdo()->exec(CommercialCallsDatabase::NEIGHBORHOODS);
    $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_barrios (_ID INTEGER PRIMARY KEY, barrio TEXT, ciudad TEXT, ruta_asignada TEXT, latitud TEXT, longitud TEXT)');
    // Manga es el que pide; Pie de la Popa queda a 1 km, Bocagrande lejos, Turbaco Centro lejos pero en la misma ruta.
    foreach ([[1, 'Manga', 'Cartagena', 'Ruta 1', '10.4100', '-75.5350'], [2, 'Pie de la Popa', 'Cartagena', 'Ruta 2', '10.4190', '-75.5350'], [3, 'Bocagrande', 'Cartagena', 'Ruta 3', '10.4000', '-75.5800'],
      [4, 'El Recreo', 'Cartagena', 'Ruta 1', '10.3700', '-75.4700'], [5, 'Crespo', 'Cartagena', '', '', '']] as [$id, $name, $city, $route, $lat, $lng]) {
      $this->db->insert('wp_jet_cct_barrios', ['_ID' => $id, 'barrio' => $name, 'ciudad' => $city, 'ruta_asignada' => $route, 'latitud' => $lat, 'longitud' => $lng]);
    }
    $this->property('1001', 'Pie de la Popa', '1800000', '150000');
    $this->property('1002', 'PIE DE LA POPA', '1600000', '500000');
    $this->property('1003', 'Bocagrande', '1500000');
    $this->property('1004', 'El Recreo', '1200000');
    $this->property('1005', 'Barrio Escrito a Mano', '1000000');
    $this->property('1006', 'Manga', '1900000');
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  /** @param array<string,string> $more */
  private function property(string $code, string $place, string $rent, string $fee = '', array $more = []): void
  {
    $this->db->insert('wp_jet_cct_inmuebles', $more + ['codigo' => $code, 'tipo_inmueble' => 'Apartamento', 'tipo_negocio' => 'Arriendo', 'destinacion' => 'Vivienda', 'precio_arriendo' => $rent, 'precio_admin' => $fee, 'barrio' => $place,
      'ciudad' => 'Cartagena', 'estado' => 'Publicado', 'cct_modified' => date('Y-m-d H:i:s', self::NOW - 86400)]);
  }

  /** @param array<string,mixed> $more @return array<string,mixed> */
  private function task(array $more = []): array
  {
    $this->db->insert('wp_jet_cct_tickets', $more + ['fecha' => self::NOW - 86400, 'tema_ayuda' => 'Arriendo', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo', 'id_empleado' => '101', 'tipo_inmueble' => 'Apartamento', 'destinacion' => 'Vivienda',
      'barrio' => 'Manga', 'barrios_pedidos' => 'Manga', 'presupuesto' => '2000000', 'incluye_administracion' => 'Si', 'cct_modified' => '2020-01-01 00:00:00']);
    return $this->reload((int) $this->db->lastInsertId());
  }

  /** @return array<string,mixed> */
  private function reload(int $id): array
  {
    // fecha_actualizacion existe en MySQL y no en la base de prueba de llamadas.
    if ((int) $this->db->getVar("SELECT COUNT(*) FROM pragma_table_info('wp_jet_cct_tickets') WHERE name = 'fecha_actualizacion'") === 0) {
      $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN fecha_actualizacion INTEGER');
    }
    return $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$id]) ?? [];
  }

  private function suggester(): NeighborhoodSuggester
  {
    return new NeighborhoodSuggester($this->db, new Settings($this->db));
  }

  public function testSuggestsNearbyAndSameRouteWithCompatibleProperties(): void
  {
    $result = $this->suggester()->suggest($this->task(), '101', self::NOW);
    self::assertSame(['Pie de la Popa', 'El Recreo'], array_column($result['sugeridos'], 'barrio'), 'Bocagrande queda lejos y el barrio escrito a mano no está en el catálogo');
    // Con administración incluida, 1.600.000 + 500.000 se pasa del presupuesto: solo cuenta uno, con su administración.
    self::assertSame(1, $result['sugeridos'][0]['inmuebles']);
    self::assertSame('$1.950.000', $result['sugeridos'][0]['desde']);
    self::assertSame('A 1,0 km en línea recta', $result['sugeridos'][0]['motivo']);
    self::assertSame('En la misma ruta', $result['sugeridos'][1]['motivo']);
    self::assertSame([['barrio' => 'Manga', 'inmuebles' => 1]], $result['pedidos']);
    self::assertStringContainsString('*Pie de la Popa*: 1 opción desde $1.950.000', $result['mensaje']);
    self::assertSame(['sugerido', 'sugerido'], $this->db->getCol('SELECT estado FROM wp_scm_neighborhood_suggestions'));
  }

  public function testIgnoresExpiredOtherTypesAndSale(): void
  {
    $this->db->pdo()->exec("DELETE FROM wp_jet_cct_inmuebles WHERE barrio NOT IN ('Manga')");
    $this->property('2001', 'Pie de la Popa', '1000000', '', ['cct_modified' => '2015-01-01 00:00:00']);
    $this->property('2002', 'Pie de la Popa', '1000000', '', ['tipo_inmueble' => 'Casa']);
    $this->property('2003', 'Pie de la Popa', '1000000', '', ['destinacion' => 'Comercial']);
    $this->property('2004', 'Pie de la Popa', '', '', ['tipo_negocio' => 'Venta', 'precio_venta' => '1000000']);
    $this->property('2005', 'Pie de la Popa', '1000000', '', ['estado' => 'En borrador']);
    $result = $this->suggester()->suggest($this->task(), '101', self::NOW);
    self::assertSame([], $result['sugeridos']);
    self::assertSame('', $result['mensaje']);
  }

  /** @param array<string,mixed> $task */
  #[DataProvider('starts')]
  public function testStartingPoint(array $task, array $expected, string $notice): void
  {
    $result = $this->suggester()->suggest($this->task($task), '101', self::NOW);
    self::assertSame($expected, array_column($result['sugeridos'], 'barrio'));
    $notice === '' ? self::assertSame([], $result['avisos']) : self::assertStringContainsString($notice, implode(' ', $result['avisos']));
  }

  /** @return array<string,array{0:array<string,mixed>,1:list<string>,2:string}> */
  public static function starts(): array
  {
    return [
      'sin preferencia: donde hay más opciones' => [['barrio' => 'Sin preferencia', 'barrios_pedidos' => 'Sin preferencia', 'incluye_administracion' => 'No'], ['Pie de la Popa', 'El Recreo', 'Bocagrande', 'Manga'], 'sin administración'],
      'sin barrios pedidos: parte del barrio del inmueble' => [['barrios_pedidos' => ''], ['Pie de la Popa', 'El Recreo'], 'aún no ha dicho qué barrios quiere'],
      'sin presupuesto no se inventa uno' => [['presupuesto' => '', 'incluye_administracion' => ''], ['Pie de la Popa', 'El Recreo'], 'aún no tiene presupuesto'],
      'barrio pedido sin ubicación' => [['barrio' => 'Crespo', 'barrios_pedidos' => 'Crespo'], [], 'no tienen ubicación'],
    ];
  }

  public function testOnlyAcceptedNeighborhoodsBecomeRequested(): void
  {
    $suggester = $this->suggester();
    $task = $this->task();
    $suggester->suggest($task, '101', self::NOW);
    self::assertSame('Manga', $this->reload((int) $task['_ID'])['barrios_pedidos'], 'Sugerir no cambia lo que pidió el cliente');

    $note = $suggester->answer($task, ['respuestas' => ['2' => 'aceptado', '4' => 'descartado'], 'canal' => 'WhatsApp', 'detalle' => 'Cerca al colegio'], '101', self::NOW + 60);
    $saved = $this->reload((int) $task['_ID']);
    self::assertSame('Manga, Pie de la Popa', $saved['barrios_pedidos']);
    self::assertSame(self::NOW + 60, (int) $saved['fecha_actualizacion']);
    self::assertSame(date('Y-m-d H:i:s', self::NOW + 60), $saved['cct_modified']);
    self::assertSame('Gestión registrada: WhatsApp · El cliente respondió. Barrios sugeridos: acepta Pie de la Popa; no le sirve El Recreo. Cerca al colegio', $note);
    self::assertSame(['respondio' => true, 'sin_oferta' => false], ContactLog::parse($note), 'Cuenta como contacto para las alertas');
    self::assertSame(['101', '101'], $this->db->getCol('SELECT respondida_por FROM wp_scm_neighborhood_suggestions'));

    // Lo ya respondido no se vuelve a sugerir.
    $again = $suggester->suggest($saved, '101', self::NOW + 120);
    self::assertSame([], $again['sugeridos']);
    self::assertSame(['Lo acepta', 'No le sirve'], array_column($again['respondidos'], 'respuesta'));
  }

  public function testUnansweredCanBeSuggestedAgainAndIsNotAReply(): void
  {
    $suggester = $this->suggester();
    $task = $this->task();
    $suggester->suggest($task, '101', self::NOW);
    $note = $suggester->answer($task, ['respuestas' => ['2' => 'sin_respuesta'], 'canal' => 'Llamada'], '101', self::NOW);
    self::assertFalse(ContactLog::parse($note)['respondio'] ?? true);
    self::assertContains('Pie de la Popa', array_column($suggester->suggest($task, '101', self::NOW)['sugeridos'], 'barrio'));
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_neighborhood_suggestions'), 'Repetir no duplica');
  }

  public function testAcceptingKeepsNoPreference(): void
  {
    $task = $this->task(['barrio' => 'Sin preferencia', 'barrios_pedidos' => 'Sin preferencia']);
    $this->suggester()->suggest($task, '101', self::NOW);
    $this->suggester()->answer($task, ['respuestas' => ['2' => 'aceptado'], 'canal' => 'Llamada'], '101', self::NOW);
    self::assertSame('Sin preferencia', $this->reload((int) $task['_ID'])['barrios_pedidos']);
  }

  /** @param array<string,mixed> $input */
  #[DataProvider('invalidAnswers')]
  public function testRejectsInvalidAnswers(array $input, string $message): void
  {
    $task = $this->task();
    $this->suggester()->suggest($task, '101', self::NOW);
    try {
      $this->suggester()->answer($task, $input, '101', self::NOW);
      self::fail('Debe rechazarse');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString($message, $exception->getMessage());
    }
    self::assertSame('Manga', $this->reload((int) $task['_ID'])['barrios_pedidos']);
    self::assertSame(['sugerido', 'sugerido'], $this->db->getCol('SELECT estado FROM wp_scm_neighborhood_suggestions'));
  }

  /** @return array<string,array{0:array<string,mixed>,1:string}> */
  public static function invalidAnswers(): array
  {
    return [
      'nada marcado' => [['canal' => 'Llamada'], 'al menos un barrio'],
      'barrio no sugerido' => [['respuestas' => ['3' => 'aceptado'], 'canal' => 'Llamada'], 'no está entre los sugeridos'],
      'respuesta inventada' => [['respuestas' => ['2' => 'final'], 'canal' => 'Llamada'], 'no está entre los sugeridos'],
      'sin canal' => [['respuestas' => ['2' => 'aceptado']], 'por dónde'],
    ];
  }

  public function testClosedAndOtherTopicsDoNotOfferIt(): void
  {
    self::assertFalse(NeighborhoodSuggester::applies(['tema_ayuda' => 'Captacion', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo']));
    self::assertFalse(NeighborhoodSuggester::applies(['tema_ayuda' => 'Arriendo', 'estado' => 'Cerrado', 'estado_comercial' => 'Desistido']));
    $this->expectException(\InvalidArgumentException::class);
    $this->suggester()->suggest($this->task(['tema_ayuda' => 'Captacion']), '101', self::NOW);
  }

  public function testButtonNeedsPermissionToReply(): void
  {
    $task = $this->task();
    $settings = new Settings($this->db);
    $view = fn(): string => CommercialTicketModalView::render(['ticket' => $task, 'timeline' => []], new CommercialAccessPolicy($settings, $this->db, ['13']), []);
    self::assertStringContainsString('data-commercial-neighborhoods="' . $task['_ID'] . '"', $view());
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 101, 'scm_employee_id' => '101', 'scm_user_cargo' => '9', 'scm_user' => 'Consultora'];
    self::assertStringNotContainsString('data-commercial-neighborhoods', $view(), 'El cargo 9 de prueba no puede responder');
  }
}
