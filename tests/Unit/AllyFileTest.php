<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Pph\AllyBuildings;
use SCM\Commercial\Pph\AllyFile;
use SCM\Commercial\Pph\ClubPphService;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialClubPphView;
use Tests\Fixtures\CommercialNotificationsFixture;

/** Club PPH: qué le falta a la ficha del aliado y en qué barrio queda cada conjunto (fase 26). */
final class AllyFileTest extends TestCase
{
  private array $previousSession;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialNotificationsFixture.php';
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  public function testTheSharedCases(): void
  {
    foreach (AllyFile::rules()['casos'] as $case) {
      $row = $case['ficha'];
      $row['cumpleanos'] = $row['cumpleanos'] === '' ? '0' : (string) strtotime($row['cumpleanos'] . ' 00:00:00');
      // En el archivo, la respuesta lleva el dato que confirmó; guardada va su huella.
      $answers = array_map(static fn(array $answer): array => [$answer[0], $answer[1] === '' ? '' : AllyFile::print($answer[1])], $case['respuestas'] ?? []);
      $file = AllyFile::evaluate($row, (int) strtotime($case['hoy'] . ' 10:00:00'), $answers);
      self::assertSame([$case['faltan'], $case['motivo'], $case['faltan'] !== []], [$file['faltan'], $file['motivo'], $file['alerta']], $case['caso']);
      foreach ($case['estados'] as $field => $state) self::assertSame($state, $file['campos'][$field]['estado'], $case['caso'] . ': ' . $field);
    }
    self::assertSame(ClubPphService::CARGOS_SIN_COPROPIEDAD, AllyFile::current()['sin_copropiedad']);
    self::assertArrayNotHasKey('correo', AllyFile::required(), 'El correo y el documento son opcionales.');
    self::assertArrayNotHasKey('documento', AllyFile::required());
    self::assertSame('teléfono, sexo y 2 más', AllyFile::sentence(['telefono', 'sexo', 'cumpleanos', 'municipio']));
    $copy = dirname(__DIR__, 3) . '/reportes/backend/club_pph_ficha.json';
    if (is_file($copy)) self::assertFileEquals($copy, AllyFile::FILE, 'Las reglas van iguales en Reportes.');
  }

  /** @return array{0:Database,1:ClubPphService,2:Settings} */
  private function boot(bool $admin, string $mode): array
  {
    [$db, $policy] = CommercialNotificationsFixture::make($admin);
    $pdo = $db->pdo();
    $pdo->exec('DROP TABLE wp_jet_cct_confi_sistema');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT)');
    $pdo->exec('DROP TABLE wp_jet_cct_club_pph');
    $columns = ['cct_status', 'nombre', 'sexo', 'barrio_residencia', 'municipio', 'cumpleanos', 'fecha', 'telefono', 'indicativo', 'correo', 'documento', 'barrio_copropiedad', 'nombre_copropiedad', 'empleado', 'id_empleado', 'tarjeta_bienvenida', 'cargo', 'total_puntos', 'tiene_tarjeta', 'membresia', 'activo', 'total_referidos', 'informacion_completa', 'interesado_fondo', 'pertenece_fondo', 'puntos_fondo', 'observaciones'];
    $pdo->exec('CREATE TABLE wp_jet_cct_club_pph (_ID INTEGER PRIMARY KEY AUTOINCREMENT, ' . implode(' TEXT, ', $columns) . ' TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_barrios (_ID INTEGER PRIMARY KEY, barrio TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_barrios VALUES (26,'Castillogrande'),(127,'Ternera'),(208,'Parque Heredia'),(9,'Manga')");
    foreach ([
      ['Completa', 'Conjunto Uno', 'Manga', '1961-05-02', 'No', 'uno@example.test'],
      ['Sin cumpleaños', 'Conjunto Candil Parque Heredia', 'Ternera', '', 'No', ''],
      ['Otra', 'Parque Heredia conjunto candil', 'Parque Heredia', '1990-03-15', 'Si', ''],
      ['Dos barrios', 'Edificio Mar', 'Castillo Grande', '1990-03-15', 'No', ''],
      ['Dos barrios b', 'Edificio Mar', 'Castillogrande', '1990-03-15', 'No', ''],
      ['Fuera', 'Edificio Sol', 'Cartagena', '1990-03-15', 'No', ''],
    ] as $i => [$name, $building, $place, $birthday, $mark, $mail]) {
      $db->insert('wp_jet_cct_club_pph', ['_ID' => 100 + $i, 'nombre' => $name, 'cargo' => 'Portero', 'sexo' => 'Masculino', 'telefono' => '300111223' . $i, 'indicativo' => '+57', 'correo' => $mail, 'documento' => '0', 'barrio_residencia' => 'Manga', 'municipio' => 'Cartagena',
        'cumpleanos' => $birthday === '' ? '0' : (string) strtotime($birthday), 'nombre_copropiedad' => $building, 'barrio_copropiedad' => $place, 'id_empleado' => '900', 'empleado' => 'Ana Pérez', 'activo' => 'Si', 'tiene_tarjeta' => 'No', 'informacion_completa' => $mark, 'fecha' => (string) strtotime('2025-02-18')]);
    }
    $settings = new Settings($db, false, 'control_servicios_comerciales_config');
    $settings->set(ModuleActivation::SETTING, [ModuleActivation::PPH => ['modo' => $mode, 'prueba' => '900']], 1);
    return [$db, new ClubPphService($db, $policy, $settings, static fn() => null, static fn() => null), $settings];
  }

  public function testTheListSaysWhatIsMissingOnlyWithTheModule(): void
  {
    [, $service] = $this->boot(true, ModuleActivation::OFF);
    self::assertSame(5, $service->listing([])['estados']['incompletos'], 'Apagado sigue la marca de antes.');
    $page = CommercialClubPphView::page([], $service);
    self::assertStringNotContainsString('pp_falta', $page);
    self::assertStringNotContainsString('Falta:', $page);
    self::assertStringNotContainsString('Conjuntos por ubicar', $page);
    self::assertStringContainsString('Cumpleaños 02/05', $page, 'Quien nació antes de 1970 también tiene cumpleaños.');

    [, $service] = $this->boot(true, ModuleActivation::ACTIVE);
    $listing = $service->listing([]);
    self::assertSame([6, 1, 5], [$listing['total'], $listing['estados']['incompletos'], $listing['marca_anterior']]);
    self::assertSame([101], array_column($service->listing(['pp_estado' => 'incompletos'])['rows'], 'id'));
    $birthday = $service->listing(['pp_falta' => 'cumpleanos']);
    self::assertSame([[101], 1, 1], [array_column($birthday['rows'], 'id'), $birthday['estados'][''], $birthday['marca_anterior']]);
    self::assertSame(6, $service->listing(['pp_falta' => 'correo'])['total'], 'Lo opcional no es un filtro de lo que falta.');
    $page = CommercialClubPphView::page([], $service);
    self::assertStringContainsString('Falta: cumpleaños', $page);
    self::assertStringContainsString('Sin correo (opcional)', $page);
    self::assertStringContainsString('uno@example.test', $page);
    self::assertStringContainsString('https://wa.me/573001112230', $page, 'El indicativo se guarda como +57.');
    self::assertStringNotContainsString('++57', $page);
    $row = $service->find(101);
    $form = CommercialClubPphView::form($service->options(), $row, AllyFile::evaluate($row, time()));
    self::assertStringContainsString('Por completar: cumpleaños.', $form);
    self::assertStringContainsString('Tarjeta física<small>Sin entregar', $form);
    self::assertStringContainsString('value="1961-05-02"', CommercialClubPphView::form($service->options(), $service->find(100)));
  }

  public function testBuildingsArePlacedWithEvidenceAndTheHistoryStays(): void
  {
    [$db, $service] = $this->boot(true, ModuleActivation::ACTIVE);
    $view = $service->buildings();
    self::assertSame(5, $view['conjuntos'], 'Uno por nombre escrito.');
    self::assertSame(['conjunto candil parque heredia' => 'otro_barrio', 'edificio sol' => 'fuera_directorio'], array_column($view['pendientes'], 'razon', 'clave'), 'Castillo Grande y Castillogrande son el mismo barrio; el que ya está en Parque Heredia no se revisa.');
    self::assertStringContainsString('Su nombre es el de otro barrio: Parque Heredia', CommercialClubPphView::buildings($view));
    $before = $db->getResults('SELECT * FROM wp_jet_cct_club_pph');
    $input = ['decision' => 'ubicar', 'claves' => '["conjunto candil parque heredia"]', 'id_barrio' => '208', 'fuente' => 'administracion', 'motivo' => 'Dirección confirmada'];
    foreach ([['claves' => '[]'], ['claves' => '["edificio mar"]'], ['id_barrio' => '999'], ['fuente' => 'intuicion'], ['motivo' => 'ok'], ['decision' => 'borrar']] as $wrong) {
      try { $service->placeBuildings($wrong + $input); self::fail('Debió rechazar ' . json_encode($wrong)); }
      catch (\InvalidArgumentException) { self::assertCount(0, $service->buildings()['ubicados']); }
    }
    self::assertStringContainsString('cuenta desde ahora en Parque Heredia', $service->placeBuildings($input));
    $placed = $service->buildings()['ubicados'][0];
    self::assertSame(['Parque Heredia', 'Lo confirmó la administración del conjunto', 'Dirección confirmada'], [$placed['barrio'], $placed['fuente'], $placed['motivo']]);
    $service->placeBuildings(['decision' => 'revertir', 'claves' => '["conjunto candil parque heredia"]', 'motivo' => 'Era otro conjunto']);
    self::assertCount(2, $service->buildings()['pendientes']);
    self::assertSame(2, (int) $db->getVar('SELECT COUNT(*) FROM wp_scm_pph_buildings'), 'Deshacer agrega una fila.');
    self::assertSame($before, $db->getResults('SELECT * FROM wp_jet_cct_club_pph'), 'Ninguna ficha cambia.');
  }

  public function testOnlyTheRightPeopleSeeAndPlaceBuildings(): void
  {
    self::assertContains(AllyBuildings::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertNotContains('conjuntos', CommercialAccessPolicy::defaultSubviews('club_pph'), 'Se marca en Permisos.');
    [, $service] = $this->boot(false, ModuleActivation::ACTIVE);
    self::assertTrue($service->checksFiles());
    self::assertNotContains('conjuntos', $service->sections());
    $this->expectException(\RuntimeException::class);
    $service->placeBuildings(['decision' => 'ubicar']);
  }
}
