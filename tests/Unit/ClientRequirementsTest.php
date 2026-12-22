<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Requirements\ClientRequirements;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialTicketModalView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Ficha del cliente: lo que busca, qué tan importante es, su historial y lo que pasa a la tarea. */
final class ClientRequirementsTest extends TestCase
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
    $this->db->pdo()->exec("ALTER TABLE wp_jet_cct_tickets ADD COLUMN fecha_actualizacion INTEGER");
  }

  protected function tearDown(): void { $_SESSION = $this->previousSession; }

  private function card(): ClientRequirements
  {
    return new ClientRequirements($this->db, ['tipos' => ['Apartamento', 'Casa'], 'destinaciones' => ['Vivienda', 'Comercio'], 'barrios' => ['Manga', 'Crespo', 'Pie de la Popa', 'Sin preferencia']]);
  }

  /** @param array<string,mixed> $more @return array<string,mixed> */
  private function task(array $more = []): array
  {
    $this->db->insert('wp_jet_cct_tickets', $more + ['fecha' => self::NOW - 86400, 'tema_ayuda' => 'Arriendo', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo', 'id_empleado' => '101', 'tipo_inmueble' => 'Apartamento', 'destinacion' => 'Vivienda',
      'barrios_pedidos' => 'Manga', 'presupuesto' => '2000000', 'incluye_administracion' => 'Si', 'cct_modified' => '2020-01-01 00:00:00']);
    return $this->reload((int) $this->db->lastInsertId());
  }

  /** @return array<string,mixed> */
  private function reload(int $id): array
  {
    return (array) $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$id]);
  }

  /** @return array<string,array<string,mixed>> */
  private function fields(array $task): array
  {
    return array_column($this->card()->view($task)['campos'], null, 'clave');
  }

  public function testItProposesWhatTheTaskSaysButNeverTheAd(): void
  {
    $fields = $this->fields($this->task());
    self::assertSame(['Apartamento', 'deseable', 'tarea'], [$fields['tipo_inmueble']['valor'], $fields['tipo_inmueble']['estado'], $fields['tipo_inmueble']['origen']]);
    self::assertSame(['Manga'], $fields['barrios']['valor']);
    self::assertSame(['min' => null, 'max' => 2000000, 'administracion' => 'Si'], $fields['presupuesto']['valor']);
    self::assertSame([null, 'por_confirmar', ''], [$fields['habitaciones']['valor'], $fields['habitaciones']['estado'], $fields['habitaciones']['origen']]);
    self::assertArrayNotHasKey('plazo_compra', $fields, 'El plazo de compra es de venta.');
    self::assertNotContains('Sin preferencia', $fields['barrios']['opciones'], 'Para eso está «Le da igual».');
    $view = $this->card()->view($ad = $this->task(['id_inmueble' => '84016', 'barrios_pedidos' => '']));
    self::assertSame('84016', $view['anuncio']);
    self::assertSame(['por_confirmar', 'por_confirmar', 'por_confirmar'], array_map(fn(string $key): string => $this->fields($ad)[$key]['estado'], ['tipo_inmueble', 'destinacion', 'barrios']), 'Lo del anuncio no es lo que pide el cliente.');
    $sale = $this->fields($this->task(['tema_ayuda' => 'Venta']));
    self::assertArrayHasKey('forma_pago', $sale);
    self::assertArrayNotHasKey('fecha_mudanza', $sale);
  }

  public function testSavingKeepsHistoryAndUpdatesTheTask(): void
  {
    $task = $this->task();
    $changes = $this->card()->save($task, [
      'barrios' => ['estado' => 'obligatorio', 'valor' => ['Crespo', 'manga']],
      'presupuesto' => ['estado' => 'obligatorio', 'valor' => ['min' => '1.500.000', 'max' => '2.200.000', 'administracion' => 'No']],
      'habitaciones' => ['estado' => 'deseable', 'valor' => '0'], 'banos' => ['estado' => 'sin_preferencia', 'valor' => '3'],
      'area' => ['estado' => 'deseable', 'valor' => ['min' => '60', 'max' => '']], 'amoblado' => ['estado' => 'por_confirmar', 'valor' => ''],
    ], '101', self::NOW);
    self::assertContains('Habitaciones (mínimo): 0 (lo prefiere)', $changes);
    self::assertContains('Baños (mínimo): le da igual', $changes, 'Un valor escrito con «Le da igual» no se guarda.');
    self::assertContains('Área en m²: desde 60 m² (lo prefiere)', $changes);
    self::assertCount(5, $changes, 'Lo que sigue por confirmar no es un cambio.');
    $saved = $this->reload((int) $task['_ID']);
    self::assertSame(['Crespo, Manga', '2200000', '1500000', 'No', (string) self::NOW], [$saved['barrios_pedidos'], $saved['presupuesto'], $saved['presupuesto_minimo'], $saved['incluye_administracion'], (string) $saved['fecha_actualizacion']]);
    self::assertNotSame('2020-01-01 00:00:00', $saved['cct_modified'], 'Marca la gestión en la tarea.');

    $fields = $this->fields($saved);
    self::assertSame([0, 'ficha'], [$fields['habitaciones']['valor'], $fields['habitaciones']['origen']], 'Cero es un dato, no un vacío.');
    self::assertSame([null, 'sin_preferencia'], [$fields['banos']['valor'], $fields['banos']['estado']]);
    self::assertStringContainsString('Consultora Uno', $fields['habitaciones']['detalle']);

    self::assertSame([], $this->card()->save($saved, ['habitaciones' => ['estado' => 'deseable', 'valor' => '0']], '101', self::NOW + 10), 'Guardar lo mismo no agrega historial.');
    $this->card()->save($saved, ['habitaciones' => ['estado' => 'obligatorio', 'valor' => '2'], 'barrios' => ['estado' => 'sin_preferencia', 'valor' => []]], '101', self::NOW + 60);
    self::assertSame('Sin preferencia', $this->reload((int) $task['_ID'])['barrios_pedidos']);
    $history = $this->card()->view($this->reload((int) $task['_ID']))['historial'];
    self::assertSame(['Barrios que le sirven', 'Crespo, Manga (obligatorio)', 'le da igual'], [$history[1]['dato'], $history[1]['antes'], $history[1]['ahora']]);
    self::assertSame(['0 (lo prefiere)', '2 (obligatorio)'], [$history[0]['antes'], $history[0]['ahora']]);
    self::assertSame(7, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_client_requirements'), 'Cada cambio es una fila; las anteriores quedan.');
  }

  public function testTheAdKeepsItsOwnTypeInTheTask(): void
  {
    $task = $this->task(['id_inmueble' => '84016']);
    $this->card()->save($task, ['tipo_inmueble' => ['estado' => 'obligatorio', 'valor' => 'Casa']], '101', self::NOW);
    $saved = $this->reload((int) $task['_ID']);
    self::assertSame('Apartamento', $saved['tipo_inmueble'], 'La tarea conserva el tipo del inmueble consultado.');
    self::assertSame('Casa', $this->fields($saved)['tipo_inmueble']['valor']);
  }

  /** @param array<string,mixed> $input */
  #[DataProvider('invalid')]
  public function testItRejectsWhatDoesNotFit(array $input, string $message): void
  {
    $this->expectExceptionMessage($message);
    $this->card()->save($this->task(), $input, '101', self::NOW);
  }

  /** @return array<string,array{0:array<string,mixed>,1:string}> */
  public static function invalid(): array
  {
    return [
      'sin valor' => [['habitaciones' => ['estado' => 'obligatorio', 'valor' => '']], 'marca «Por confirmar»'],
      'barrio fuera de la lista' => [['barrios' => ['estado' => 'obligatorio', 'valor' => ['Otro lugar']]], 'no está en la lista'],
      'mínimo mayor' => [['area' => ['estado' => 'deseable', 'valor' => ['min' => '90', 'max' => '60']]], 'no puede ser mayor'],
      'presupuesto sin máximo' => [['presupuesto' => ['estado' => 'deseable', 'valor' => ['min' => '900000', 'max' => '']]], 'valor máximo'],
      'administración' => [['presupuesto' => ['estado' => 'deseable', 'valor' => ['min' => '', 'max' => '900000', 'administracion' => '']]], 'administración'],
      'fecha' => [['fecha_mudanza' => ['estado' => 'deseable', 'valor' => '2027-02-31']], 'fecha válida'],
      'estado' => [['banos' => ['estado' => 'quizas', 'valor' => '1']], 'qué tan importante'],
    ];
  }

  public function testItStartsOffForEveryoneButAdministrators(): void
  {
    self::assertContains(ClientRequirements::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertFalse(ClientRequirements::applies(['tema_ayuda' => 'Captacion', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo']));
    self::assertFalse(ClientRequirements::applies(['tema_ayuda' => 'Arriendo', 'estado' => 'Cerrado', 'estado_comercial' => 'Desistido']));
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/CommercialApiController.php');
    self::assertMatchesRegularExpression('/function requirementsTask.*?verify\(.*?ClientRequirements::ACTION.*?authorizeTicketScope\(/s', $source, 'El servidor valida el permiso y el alcance.');
    $task = $this->task();
    $settings = new Settings($this->db);
    $view = fn(): string => CommercialTicketModalView::render(['ticket' => $task, 'timeline' => []], new CommercialAccessPolicy($settings, $this->db, ['13']), []);
    self::assertStringContainsString('data-commercial-requirements="' . $task['_ID'] . '"', $view());
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 101, 'scm_employee_id' => '101', 'scm_user_cargo' => '9', 'scm_user' => 'Consultora'];
    self::assertStringNotContainsString('data-commercial-requirements', $view(), 'En pruebas: el cargo no la ve hasta marcarla en Permisos.');
  }
}
