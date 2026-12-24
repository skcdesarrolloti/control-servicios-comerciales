<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Requirements\ClientRequirements;
use SCM\Commercial\Requirements\Qualification;
use SCM\Commercial\Requirements\QualificationListing;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialQualificationView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Búsqueda calificada: qué falta según lo que busca, los tres datos nuevos de la ficha, la excepción, la misma necesidad y la lista. */
final class QualificationTest extends TestCase
{
  private const NOW = 1801000000; // enero de 2027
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
    $pdo = $this->db->pdo();
    $pdo->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN fecha_actualizacion INTEGER');
    $pdo->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN fecha_recordatorio INTEGER');
    $pdo->exec('CREATE TABLE calendario_actividades (id INTEGER PRIMARY KEY, id_ticket INTEGER, fecha_inicio TEXT, fecha_fin TEXT, estado TEXT)');
    // SchemaInspector consulta information_schema (MySQL).
    $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
    $pdo->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
    $pdo->exec('CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT)');
    $pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'fixture', 0);
    $pdo->exec("INSERT INTO information_schema.TABLES VALUES ('fixture', 'wp_jet_cct_tickets')");
    foreach ($pdo->query('PRAGMA table_info(wp_jet_cct_tickets)')->fetchAll(\PDO::FETCH_ASSOC) as $column) $pdo->prepare('INSERT INTO information_schema.COLUMNS VALUES (?,?,?)')->execute(['fixture', 'wp_jet_cct_tickets', $column['name']]);
  }

  protected function tearDown(): void { $_SESSION = $this->previousSession; }

  private function card(): ClientRequirements
  {
    return new ClientRequirements($this->db, ['tipos' => ['Apartamento', 'Casa', 'Bodega', 'Local'], 'destinaciones' => ['Vivienda', 'Comercio'], 'barrios' => ['Manga', 'Crespo', 'Bosque']], new Settings($this->db));
  }

  /** @param array<string,mixed> $more @return array<string,mixed> */
  private function task(array $more = []): array
  {
    $this->db->insert('wp_jet_cct_tickets', $more + ['fecha' => self::NOW - 86400, 'tema_ayuda' => 'Arriendo', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo', 'id_empleado' => '101', 'nombre_empleado' => 'Consultora Uno', 'solicitante' => 'Cliente', 'celular_solicitante' => '3001234567']);
    return $this->reload((int) $this->db->lastInsertId());
  }

  /** @return array<string,mixed> */
  private function reload(int $id): array
  {
    return (array) $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$id]);
  }

  /** @param array<string,array{0:string,1?:mixed}> $input @param array<string,mixed> $task */
  private function save(array $task, array $input, int $now = self::NOW): array
  {
    $this->card()->save($task, array_map(static fn(array $item): array => ['estado' => $item[0], 'valor' => $item[1] ?? ''], $input), '101', $now);
    return $this->reload((int) $task['_ID']);
  }

  private function fails(string $message, callable $action): void
  {
    try {
      $action();
      self::fail('Debía rechazarlo: ' . $message);
    } catch (\InvalidArgumentException $error) {
      self::assertStringContainsString($message, $error->getMessage());
    }
  }

  /** @return array<string,array{0:array<string,mixed>}> Los mismos casos que prueba Reportes. */
  public static function cases(): array
  {
    $rules = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/calificacion/reglas.json'), true);
    return array_combine(array_column($rules['casos'], 'caso'), array_map(static fn(array $case): array => [$case], $rules['casos']));
  }

  /** @param array<string,mixed> $case */
  #[DataProvider('cases')]
  public function testTheSharedCases(array $case): void
  {
    $data = array_map(static fn(array $item): array => ['estado' => $item[0], 'valor' => $item[1]], $case['datos']);
    $result = Qualification::evaluate($case['operacion'], $data, $case['excepcion'] ?? [], Qualification::rules()['versiones'][($case['version'] ?? 1) - 1]);
    self::assertSame([$case['estado'], $case['pendientes'], $case['completa']], [$result['estado'], $result['pendientes'], $result['completa']]);
    if (isset($case['no_aplican'])) self::assertSame($case['no_aplican'], array_keys(array_filter($result['campos'], static fn(array $field): bool => $field['aplica'] === false)));
  }

  public function testReportsHasTheSameRules(): void
  {
    $copy = dirname(__DIR__, 3) . '/reportes/backend/calificacion_reglas.json';
    if (!is_file($copy)) self::markTestSkipped('Reportes no está en este equipo.');
    self::assertFileEquals(dirname(__DIR__, 2) . '/resources/calificacion/reglas.json', $copy);
  }

  public function testTheAdAndTheFormDefaultsNeverQualify(): void
  {
    $this->db->insert('wp_jet_cct_cct_llamadas', ['_ID' => 70, 'fecha' => strtotime('2026-12-20'), 'cliente_inmediato' => 'Si']);
    $ad = $this->task(['id_inmueble' => '84016', 'tipo_inmueble' => 'Apartamento', 'destinacion' => 'Vivienda', 'barrio' => 'Manga', 'precio' => '1500000', 'id_llamada' => '70']);
    $status = $this->card()->status($ad, self::NOW);
    self::assertSame(['Barrios', 'Presupuesto', 'Cuándo lo necesita', 'Próximo paso con fecha'], $status['faltan'], 'Ni lo del anuncio ni el «Sí» que ponía el formulario son respuestas del cliente.');
    $this->db->insert('wp_jet_cct_cct_llamadas', ['_ID' => 71, 'fecha' => self::NOW - 86400, 'cliente_inmediato' => 'No', 'mes_inmueble' => 'Marzo']);
    $own = $this->task(['tipo_inmueble' => 'Apartamento', 'destinacion' => 'Vivienda', 'barrio' => 'Manga', 'presupuesto' => '2000000', 'incluye_administracion' => 'Si', 'id_llamada' => '71']);
    self::assertSame(['Próximo paso con fecha'], $this->card()->status($own, self::NOW)['faltan'], 'Lo que dijo en la llamada no se vuelve a preguntar.');
    self::assertSame('En la llamada dijo que más adelante: Marzo', array_column($this->card()->view($own)['campos'], 'detalle', 'clave')['fecha_mudanza']);
    $this->db->update('wp_jet_cct_tickets', ['fecha_recordatorio' => self::NOW + 86400], ['_ID' => $own['_ID']]);
    $own = $this->reload((int) $own['_ID']);
    self::assertSame(['Calificada', [], false], [($s = $this->card()->status($own, self::NOW))['nombre'], $s['faltan'], $s['completa']]);
    self::assertNull($this->card()->status(['tema_ayuda' => 'Captacion', 'estado' => 'Nuevo'], self::NOW));
  }

  public function testTheCeilingIsATotalAboveTheBudget(): void
  {
    $task = $this->task(['tipo_inmueble' => 'Casa']);
    $this->fails('Primero escribe el presupuesto', fn() => $this->save($task, ['flexibilidad_presupuesto' => ['confirmado', ['respuesta' => 'Ampliable', 'tope' => '2.500.000']]]));
    $budget = ['presupuesto' => ['obligatorio', ['min' => '1.500.000', 'max' => '2.000.000', 'administracion' => 'No sabe']]];
    $this->fails('mayor que el presupuesto', fn() => $this->save($task, $budget + ['flexibilidad_presupuesto' => ['confirmado', ['respuesta' => 'Ampliable', 'tope' => '500.000']]]));
    $this->fails('hasta cuánto', fn() => $this->save($task, $budget + ['flexibilidad_presupuesto' => ['confirmado', ['respuesta' => 'Ampliable', 'tope' => '']]]));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_client_requirements'), 'Si algo está mal no se guarda nada.');
    $task = $this->save($task, $budget + ['flexibilidad_presupuesto' => ['confirmado', ['respuesta' => 'Ampliable', 'tope' => '2.500.000']]]);
    self::assertSame('2000000', $task['presupuesto'], 'El tope ampliado no cambia el presupuesto de la tarea.');
    $field = array_column($this->card()->view($task)['campos'], null, 'clave')['flexibilidad_presupuesto'];
    self::assertSame(['respuesta' => 'Ampliable', 'tope' => 2500000], $field['valor']);
    self::assertSame(['confirmado', 'por_confirmar'], array_keys($field['estados']));
    $this->fails('mayor que el presupuesto', fn() => $this->save($task, ['presupuesto' => ['obligatorio', ['max' => '3.000.000', 'administracion' => 'Si']]]));
    $this->fails('si ya lo confirmó', fn() => $this->save($task, ['flexibilidad_presupuesto' => ['obligatorio', ['respuesta' => 'Fijo']]]));
  }

  public function testPurposeIsTheSameAnswerAsInTheCall(): void
  {
    $task = $this->task(['tema_ayuda' => 'Venta', 'proposito' => 'Inversión para arrendarlo', 'destinacion' => 'Comercio']);
    $fields = array_column($this->card()->view($task)['campos'], null, 'clave');
    self::assertSame(['Inversión para arrendarlo', 'tarea'], [$fields['finalidad_compra']['valor'], $fields['finalidad_compra']['origen']]);
    self::assertSame(['Inversión para arrendarlo', 'Inversión para revender'], $fields['sector_economico']['solo']['no_propositos']);
    $task = $this->save($task, ['finalidad_compra' => ['confirmado', ['valor' => 'Para su negocio u oficina']], 'sector_economico' => ['confirmado', ['codigo' => '56']]]);
    self::assertSame('Para su negocio u oficina', $task['proposito'], 'No hay dos respuestas a la misma pregunta.');
    $sector = array_column($this->card()->view($task)['campos'], null, 'clave')['sector_economico'];
    self::assertSame(['codigo' => '56', 'nombre' => 'Actividades de servicios de comidas y bebidas', 'detalle' => null], $sector['valor']);
    $task = $this->save($task, ['sector_economico' => ['confirmado', ['codigo' => 'otra', 'detalle' => 'Venta de <b>artesanías</b>']]], self::NOW + 5);
    self::assertSame('Venta de artesanías', array_column($this->card()->view($task)['campos'], null, 'clave')['sector_economico']['valor']['detalle']);
    $this->fails('elige una actividad', fn() => $this->save($task, ['sector_economico' => ['confirmado', ['codigo' => '04']]]));
    $this->fails('escribe cuál es', fn() => $this->save($task, ['sector_economico' => ['confirmado', ['codigo' => 'otra']]]));
    $task = $this->save($task, ['finalidad_compra' => ['confirmado', ['valor' => 'Otro', 'otro' => 'Para sus padres']]], self::NOW + 9);
    self::assertSame('Para sus padres', $task['proposito']);
    self::assertArrayNotHasKey('finalidad_compra', array_column($this->card()->view($this->task())['campos'], null, 'clave'), 'En arriendo no se pregunta para qué compra.');
    self::assertCount(88, ClientRequirements::sectors()['divisiones']);
  }

  public function testAWarehouseIsNotAskedForBedrooms(): void
  {
    $task = $this->save($this->task(), ['tipo_inmueble' => ['obligatorio', 'Bodega'], 'destinacion' => ['obligatorio', 'Comercio'], 'habitaciones' => ['obligatorio', '3'], 'parqueaderos' => ['deseable', '0'],
      'area' => ['obligatorio', ['min' => '120', 'max' => '180', 'clase' => 'Construida']]]);
    $fields = array_column($this->card()->view($task)['campos'], null, 'clave');
    self::assertSame('por_confirmar', $fields['habitaciones']['estado'], 'Lo que no se pregunta no se guarda.');
    self::assertSame(['min' => 120, 'max' => 180, 'clase' => 'Construida'], $fields['area']['valor']);
    self::assertSame([0, 'ficha'], [$fields['parqueaderos']['valor'], $fields['parqueaderos']['origen']], 'Cero no es lo mismo que no saber.');
    self::assertSame(['Barrios', 'Presupuesto', 'Cuándo lo necesita', 'Próximo paso con fecha'], $this->card()->status($task, self::NOW)['faltan']);
  }

  public function testAnExceptionCoversOnlyWhatWasMissing(): void
  {
    $task = $this->save($this->task(['tipo_inmueble' => 'Casa', 'destinacion' => 'Vivienda', 'barrio' => 'Manga', 'presupuesto' => '2000000']), ['fecha_mudanza' => ['deseable', '2027-03-01']]);
    $this->fails('Escribe por qué', fn() => $this->card()->except($task, 'porque', '303', self::NOW));
    self::assertStringContainsString('Próximo paso con fecha. Motivo: Lo confirma el viernes', $this->card()->except($task, 'Lo confirma el viernes', '303', self::NOW));
    $status = $this->card()->status($task, self::NOW);
    self::assertSame([Qualification::EXCEPTION, ['Próximo paso con fecha']], [$status['estado'], $status['faltan']]);
    self::assertStringContainsString('Coordinación', $status['excepcion']);
    $task = $this->save($task, ['presupuesto' => ['por_confirmar']], self::NOW + 86400 * 2);
    $status = $this->card()->status($task, self::NOW + 86400 * 3);
    self::assertSame(Qualification::PENDING, $status['estado'], 'No cubre lo que quedó faltando después.');
    $this->db->update('wp_jet_cct_tickets', ['fecha_recordatorio' => self::NOW + 86400 * 9], ['_ID' => $task['_ID']]);
    $task = $this->save($this->reload((int) $task['_ID']), ['presupuesto' => ['obligatorio', ['max' => '2.000.000', 'administracion' => 'Si']]], self::NOW + 86400 * 4);
    self::assertSame(Qualification::QUALIFIED, $this->card()->status($task, self::NOW)['estado']);
    $this->fails('ya no le falta nada', fn() => $this->card()->except($task, 'Lo confirma el viernes', '303', self::NOW));
    self::assertContains(ClientRequirements::EXCEPT, CommercialAccessPolicy::OPT_IN_ACTIONS);
  }

  public function testPendingCountsFromTheRulesOrFromWhenItWasLeftOpen(): void
  {
    $old = $this->task(['fecha' => strtotime('2026-05-01')]);
    self::assertSame('24/12/2026', $this->card()->status($old, self::NOW)['desde'], 'Lo de antes cuenta desde que existe la regla.');
    self::assertSame(date('d/m/Y', self::NOW - 86400), $this->card()->status($this->task(), self::NOW)['desde']);
  }

  public function testTheSameNeedInBothOperations(): void
  {
    $rent = $this->task();
    $sale = $this->task(['tema_ayuda' => 'Venta', 'celular_solicitante' => '+57 300 123 4567']);
    $another = $this->task(['tema_ayuda' => 'Venta', 'celular_solicitante' => '3009999999']);
    $twin = $this->task();
    self::assertSame([(int) $sale['_ID']], array_column($this->card()->need($rent)['opciones'], 'id'), 'Solo tareas de este cliente y de la otra operación.');
    $this->fails('no es de este cliente', fn() => $this->card()->relate($rent, (int) $another['_ID'], '101', self::NOW));
    self::assertStringContainsString('#' . $sale['_ID'], $this->card()->relate($rent, (int) $sale['_ID'], '101', self::NOW));
    self::assertSame([(int) $sale['_ID'], (int) $rent['_ID']], [$this->card()->linked((int) $rent['_ID']), $this->card()->linked((int) $sale['_ID'])], 'Se ve desde las dos.');
    self::assertSame('', $this->card()->relate($sale, (int) $rent['_ID'], '101', self::NOW), 'Repetirlo no agrega nada.');
    $this->fails('ya está unida', fn() => $this->card()->relate($twin, (int) $sale['_ID'], '101', self::NOW));
    $this->card()->relate($sale, 0, '101', self::NOW + 1);
    self::assertSame([0, 0], [$this->card()->linked((int) $rent['_ID']), $this->card()->linked((int) $sale['_ID'])], 'Se quita desde cualquiera.');
    self::assertSame('La misma necesidad', $this->card()->view($rent)['historial'][0]['dato']);
  }

  public function testChangingFromBuyingToRentingLeavesTheDate(): void
  {
    $task = $this->task(['tema_ayuda' => 'Venta']);
    (new CommercialTicketsRepository($this->db))->updateTaskData((int) $task['_ID'], ['tema_ayuda' => 'Arriendo'], ['tema_ayuda' => ['Arriendo', 'Venta', 'Captacion']]);
    $row = $this->db->getRow("SELECT * FROM wp_scm_client_requirements WHERE campo = 'operacion'");
    self::assertSame([(int) $task['_ID'], ['de' => 'Venta', 'a' => 'Arriendo']], [(int) $row['id_ticket'], json_decode($row['valor'], true)]);
    self::assertSame('Venta → Arriendo', $this->card()->view($this->reload((int) $task['_ID']))['historial'][0]['ahora']);
    (new CommercialTicketsRepository($this->db))->updateTaskData((int) $task['_ID'], ['tema_ayuda' => 'Captacion'], ['tema_ayuda' => ['Arriendo', 'Venta', 'Captacion']]);
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_client_requirements'), 'Una captación no es una búsqueda.');
  }

  public function testABuyingBudgetNeverBecomesARent(): void
  {
    $task = $this->save($this->task(['tema_ayuda' => 'Venta', 'presupuesto' => '450000000', 'tipo_inmueble' => 'Casa', 'destinacion' => 'Vivienda', 'barrio' => 'Manga']), ['presupuesto' => ['obligatorio', ['max' => '460.000.000']], 'habitaciones' => ['obligatorio', '3']]);
    (new CommercialTicketsRepository($this->db))->updateTaskData((int) $task['_ID'], ['tema_ayuda' => 'Arriendo'], ['tema_ayuda' => ['Arriendo', 'Venta']]);
    $task = $this->reload((int) $task['_ID']);
    $fields = array_column($this->card()->view($task)['campos'], null, 'clave');
    self::assertSame([null, 'por_confirmar'], [$fields['presupuesto']['valor'], $fields['presupuesto']['estado']]);
    self::assertSame(3, $fields['habitaciones']['valor'], 'Lo demás sigue siendo lo que busca.');
    self::assertContains('Presupuesto', $this->card()->status($task, self::NOW)['faltan']);
    $task = $this->save($task, ['presupuesto' => ['obligatorio', ['max' => '2.000.000', 'administracion' => 'Si']]], time() + 5);
    self::assertNotContains('Presupuesto', $this->card()->status($task, self::NOW)['faltan']);
  }

  public function testTheListShowsWhatIsMissingAndWhatComesNext(): void
  {
    $known = ['tipo_inmueble' => 'Casa', 'destinacion' => 'Vivienda', 'barrio' => 'Manga'];
    $a = $this->task(['solicitante' => '<script>x</script>', 'fecha_recordatorio' => self::NOW + 86400 * 5] + $known);
    $b = $this->task(['id_empleado' => '202', 'nombre_empleado' => 'Consultor Dos']);
    $this->task(['estado' => 'Cerrado', 'estado_comercial' => 'Desistido']);
    $this->task(['tema_ayuda' => 'Captacion']);
    $this->db->insert('calendario_actividades', ['id_ticket' => $a['_ID'], 'fecha_inicio' => date('Y-m-d H:i:s', self::NOW + 86400 * 2), 'estado' => 'No']);
    $this->db->insert('calendario_actividades', ['id_ticket' => $b['_ID'], 'fecha_inicio' => date('Y-m-d H:i:s', self::NOW + 86400), 'estado' => 'Cancelado']);
    $done = $this->save($this->task(['presupuesto' => '2000000', 'fecha_recordatorio' => self::NOW + 86400] + $known), ['fecha_mudanza' => ['deseable', '2027-03-01']]);
    $list = (new QualificationListing($this->db))->listing([], null, self::NOW);
    self::assertSame(['pendiente' => 2, 'calificada' => 1, 'calificada_con_excepcion' => 0], $list['counts']);
    $rows = array_column($list['rows'], null, 'tarea');
    self::assertSame('Cita', $rows[(int) $a['_ID']]['sigue'][0], 'Lo más cercano: la cita antes que el recordatorio.');
    self::assertNull($rows[(int) $b['_ID']]['sigue'], 'Una cita cancelada no es un próximo paso.');
    self::assertSame([(int) $b['_ID']], array_column((new QualificationListing($this->db))->listing(['ca_dato' => 'barrios'], null, self::NOW)['rows'], 'tarea'));
    self::assertSame([(int) $a['_ID']], array_column((new QualificationListing($this->db))->listing([], '101', self::NOW)['rows'], 'tarea'), 'Cada persona, solo lo suyo.');
    self::assertSame([(int) $done['_ID']], array_column((new QualificationListing($this->db))->listing(['ca_estado' => 'calificada'], null, self::NOW)['rows'], 'tarea'));
    self::assertSame(0, (new QualificationListing($this->db))->listing([], '', self::NOW)['total'], 'Sin saber quién es no se muestra nada.');

    self::assertSame(1, (new QualificationListing($this->db))->record(self::NOW));
    self::assertSame(0, (new QualificationListing($this->db))->record(self::NOW + 9000), 'La primera fecha no se repite ni se cambia.');
    self::assertSame([(int) $done['_ID'], self::NOW], array_map('intval', array_values((array) $this->db->getRow("SELECT id_ticket, fecha FROM wp_scm_client_requirements WHERE campo = 'calificacion'"))));

    $page = function (array $grants): string {
      $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 101, 'scm_employee_id' => '101', 'scm_user_cargo' => '9', 'scm_user' => 'Consultora'];
      (new Settings($this->db))->set('commercial_permissions', ['9' => $grants]);
      return CommercialQualificationView::page([], $this->db, new Settings($this->db), new CommercialAccessPolicy(new Settings($this->db), $this->db, ['13']), 'https://panel.test/public', self::NOW);
    };
    $html = $page(['views' => [QualificationListing::VIEW], 'actions' => ['ver_ticket', ClientRequirements::ACTION], 'scope' => [QualificationListing::VIEW => 'all']]);
    self::assertStringContainsString('En prueba.', $html);
    self::assertStringContainsString('data-commercial-requirements="' . $a['_ID'] . '"', $html);
    self::assertStringContainsString('Sin próximo paso', $html);
    self::assertStringNotContainsString('<script>x', $html);
    self::assertStringNotContainsString('slate-', $html);
    $html = $page(['views' => [QualificationListing::VIEW], 'actions' => [], 'scope' => []]);
    self::assertStringNotContainsString('data-commercial-requirements', $html);
    self::assertStringNotContainsString('Consultor Dos', $html);
  }

  public function testItStartsInTrialAndTheServerChecksThePermissions(): void
  {
    self::assertSame('1', ModuleActivation::scope(new Settings($this->db), ModuleActivation::QUALIFICATION));
    self::assertContains(QualificationListing::VIEW, CommercialAccessPolicy::OPT_IN_VIEWS);
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/CommercialApiController.php');
    self::assertMatchesRegularExpression('/function clientRequirementsSave.*?ClientRequirements::EXCEPT.*?403.*?->except\(/s', $source);
    self::assertSame('', CommercialQualificationView::notice(null));
    self::assertStringContainsString('barrios', CommercialQualificationView::notice($this->card()->status($this->task(), self::NOW)));
  }
}
