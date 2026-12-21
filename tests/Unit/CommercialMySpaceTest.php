<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\Profile\CommercialBudgetReport;
use SCM\Commercial\Profile\BudgetReportCache;
use SCM\Commercial\Profile\StaffProfileRepository;
use SCM\Core\Database;
use SCM\Http\Api\CommercialActionRouter;
use SCM\Views\CommercialDashboardView;

/** Menú del usuario: Mi perfil, Mis políticas, Mis funciones y Mis ejecuciones y presupuestos (solo lo de la persona). */
final class CommercialMySpaceTest extends TestCase
{
  private Database $db;
  private StaffProfileRepository $profiles;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->sqliteCreateFunction('FIND_IN_SET', static fn($needle, $haystack): int => (int) array_search((string) $needle, explode(',', (string) $haystack), true) + (in_array((string) $needle, explode(',', (string) $haystack), true) ? 1 : 0));
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, documento TEXT, id_cargo TEXT, id_sucursal TEXT, pass_others_apss TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_cargos (_ID INTEGER PRIMARY KEY, nombre_cargo TEXT, id_area TEXT, cargos_a_cargo TEXT, mision_cargo TEXT, funcion_principal TEXT, kpis TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_areas_organizacion (_ID INTEGER PRIMARY KEY, nombre TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_sucursales (_ID INTEGER PRIMARY KEY, nombre TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_politicas (_ID INTEGER PRIMARY KEY, titulo TEXT, politica TEXT, id_cargo TEXT, codigo TEXT, version TEXT, estado TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funciones (_ID INTEGER PRIMARY KEY, funcion TEXT, frecuencia TEXT, id_cargo TEXT)');
    $this->db = new Database($pdo);
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => 1, 'id_empleado' => '100', 'nombre' => 'Ana Pérez', 'correo' => 'ana@x.co', 'celular' => '3001234567', 'id_cargo' => '1', 'id_sucursal' => '2', 'pass_others_apss' => 'secreto']);
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => 2, 'id_empleado' => '200', 'nombre' => 'Luis', 'id_cargo' => '6']);
    $this->db->insert('wp_jet_cct_cargos', ['_ID' => 1, 'nombre_cargo' => 'Consultor/a comercial', 'id_area' => '4', 'cargos_a_cargo' => '6', 'mision_cargo' => '<p>Captar inmuebles</p>', 'kpis' => 'Captaciones']);
    $this->db->insert('wp_jet_cct_cargos', ['_ID' => 6, 'nombre_cargo' => 'Asistente', 'id_area' => '4']);
    $this->db->insert('wp_jet_cct_areas_organizacion', ['_ID' => 4, 'nombre' => 'Comercial']);
    $this->db->insert('wp_jet_cct_sucursales', ['_ID' => 2, 'nombre' => 'Bucaramanga']);
    $this->db->insert('wp_jet_cct_politicas', ['_ID' => 10, 'titulo' => 'Atención al cliente', 'politica' => "Responder el mismo día.\n\n<script>x</script>", 'id_cargo' => '1, 6', 'codigo' => 'POL-COM-001', 'version' => '2', 'estado' => 'Vigente']);
    $this->db->insert('wp_jet_cct_politicas', ['_ID' => 11, 'titulo' => 'Borrador', 'politica' => 'x', 'id_cargo' => '1', 'estado' => 'Borrador']);
    $this->db->insert('wp_jet_cct_politicas', ['_ID' => 12, 'titulo' => 'Solo asistentes', 'politica' => '<p>Hola <script>alert(1)</script><strong>ya</strong></p>', 'id_cargo' => '6', 'estado' => 'Vigente']);
    $this->db->insert('wp_jet_cct_funciones', ['_ID' => 20, 'funcion' => 'Captar inmuebles', 'frecuencia' => 'Diaria', 'id_cargo' => '1']);
    $this->db->insert('wp_jet_cct_funciones', ['_ID' => 21, 'funcion' => 'Archivar', 'frecuencia' => 'Semanal', 'id_cargo' => '6']);
    $this->profiles = new StaffProfileRepository($this->db);
  }

  public function testProfileShowsOwnDataCargoProfileAndTeamWithoutCredentials(): void
  {
    $profile = $this->profiles->profile('100');
    self::assertNotNull($profile);
    self::assertSame('Ana Pérez', $profile['funcionario']['nombre']);
    self::assertSame(['Correo', 'Celular', 'Sucursal'], array_column($profile['datos'], 'label'));
    self::assertSame('Bucaramanga', $profile['datos'][2]['value']);
    self::assertSame(['Comercial'], $profile['areas']);
    self::assertSame('Consultor/a comercial', $profile['cargos'][0]['nombre']);
    self::assertSame(['Misión', 'KPIs'], array_column($profile['cargos'][0]['perfil'], 'label'), 'Solo los campos del perfil con texto.');
    self::assertSame('Captar inmuebles', $profile['cargos'][0]['perfil'][0]['text'], 'El perfil sale como texto, sin HTML.');
    self::assertSame(['Asistente'], array_column($profile['equipo'], 'nombre'));
    self::assertStringNotContainsString('secreto', (string) json_encode($profile));
    self::assertNull($this->profiles->profile(''), 'Sin id de empleado no se muestra nada.');
    self::assertNull($this->profiles->profile('999'));
  }

  public function testPoliciesAndFunctionsAreOnlyThoseOfOwnCargo(): void
  {
    $policies = $this->profiles->policies('100');
    self::assertSame([10], array_column($policies, '_ID'), 'Ni borradores ni las de otro cargo (tampoco las de los cargos a cargo).');
    self::assertSame('', $policies[0]['leida']);
    self::assertSame('2', $policies[0]['version']);
    self::assertArrayNotHasKey('politica', $policies[0]);
    self::assertSame(['Captar inmuebles'], array_column($this->profiles->functions('100'), 'funcion'));
    self::assertSame([], $this->profiles->policies(''));
    self::assertSame([], $this->profiles->functions(''));
  }

  public function testPolicyDetailIsSanitizedAndForeignPoliciesAreHidden(): void
  {
    $policy = $this->profiles->policy(10, '100');
    self::assertNotNull($policy);
    self::assertStringStartsWith('<p>Responder el mismo día.</p>', $policy['html']);
    self::assertStringNotContainsString('<script>', $policy['html'], 'El texto plano se escapa.');
    self::assertNull($this->profiles->policy(12, '100'), 'Política de otro cargo.');
    self::assertNull($this->profiles->policy(11, '100'), 'Borrador.');
    $foreign = $this->profiles->policy(12, '200');
    self::assertNotNull($foreign);
    self::assertSame('<p>Hola <strong>ya</strong></p>', $foreign['html']);
  }

  public function testConfirmReadIsPerVersionIdempotentAndOnlyForOwnPolicies(): void
  {
    $first = $this->profiles->confirmRead(10, '100', 'Ana Pérez');
    self::assertSame($first, $this->profiles->confirmRead(10, '100', 'Ana Pérez'), 'Repetir no duplica.');
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_gpo_politica_lecturas'));
    self::assertSame(['2', '100'], array_values(array_map('strval', $this->db->getRow('SELECT version, id_empleado FROM wp_gpo_politica_lecturas') ?? [])));
    self::assertSame($first, $this->profiles->policies('100')[0]['leida']);
    $this->db->update('wp_jet_cct_politicas', ['version' => '3'], ['_ID' => 10]);
    self::assertSame('', $this->profiles->policies('100')[0]['leida'], 'Una versión nueva pide confirmar otra vez.');
    $this->expectException(\DomainException::class);
    $this->profiles->confirmRead(12, '100', 'Ana Pérez');
  }

  public function testBudgetUsesReportesFiguresForTheSessionEmployeeOnly(): void
  {
    $calls = [];
    $fetch = static function (array $requests) use (&$calls): array {
      $out = [];
      foreach ($requests as $index => $request) {
        $calls[] = $request;
        $out[$index] = match ($request['route']) {
          'presupuestos/list' => ['success' => true, 'presupuestos' => [
            ['tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => 1, 'value' => 4],
            ['tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 6],
            ['tipo_presupuesto' => 'Numero de llamadas recibidas en Arriendo', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 10],
            ['tipo_presupuesto' => 'Numero de llamadas recibidas en Captacion', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 10],
            ['tipo_presupuesto' => 'Numero de miembros vinculados', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 2],
          ]],
          'ejecucion/funcionario-mensual' => ['success' => true, 'items' => [['month' => 1, 'ejecutado' => 4], ['month' => 2, 'ejecutado' => 3]]],
          'ejecucion/mensual' => ['success' => true, 'items' => [['month' => 2, 'detalle' => [['month' => 2, 'medio' => 'whatsapp'], ['month' => 2, 'medio' => 'WhatsApp'], ['month' => 2, 'medio' => 'Llamada'], ['month' => 1, 'medio' => 'Llamada']]]]],
          default => null,
        };
      }
      return $out;
    };
    $report = (new CommercialBudgetReport(\Closure::fromCallable($fetch)))->build('100', 2026, 2);
    $byName = array_column($report['activities'], null, 'name');
    self::assertSame(['Captaciones', 'Numero de llamadas recibidas en Captacion', 'Numero de Miembros Vinculados al Fondo PPH'], array_keys($byName), 'Sin las actividades retiradas y con el nombre actual de miembros vinculados.');
    self::assertSame(['target' => 6.0, 'done' => 3.0, 'pct' => 50.0], $byName['Captaciones']['month']);
    self::assertSame(['target' => 10.0, 'done' => 7.0, 'pct' => 70.0], $byName['Captaciones']['accumulated']);
    self::assertSame([['name' => 'Whatsapp', 'total' => 2], ['name' => 'Llamada', 'total' => 1]], $byName['Numero de llamadas recibidas en Captacion']['by_medium']);
    self::assertArrayNotHasKey('by_medium', $byName['Captaciones']);
    self::assertSame(['100'], array_values(array_unique(array_column($calls, 'id_empleado'))), 'Siempre con el id de la persona.');

    $calls = [];
    self::assertSame([], (new CommercialBudgetReport(\Closure::fromCallable($fetch)))->build('', 2026, 2)['activities']);
    self::assertSame([], $calls, 'Sin id no se consulta Reportes (devolvería a todos).');
  }

  public function testBudgetBringsTheMonthComplianceIndicators(): void
  {
    $calls = [];
    $fetch = static function (array $requests) use (&$calls): array {
      $out = [];
      foreach ($requests as $index => $request) {
        $calls[] = $request;
        $out[$index] = match ($request['route'] . ':' . ($request['tipo'] ?? '')) {
          'presupuestos/list:' => ['success' => true, 'presupuestos' => [['tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 6]]],
          'historial:tickets' => ['success' => true, 'data' => [$request['fecha_ref'] === '2026-01-31'
            ? ['fecha_snapshot' => '2026-01-31', 'total' => 10, 'cumple' => 4, 'incumple' => 6]
            : ['fecha_snapshot' => '2026-02-27', 'total' => 10, 'cumple' => 8, 'incumple' => 2]]],
          'historial:avisos' => ['success' => true, 'data' => [['fecha_snapshot' => '2026-02-27', 'total_deseados' => 4, 'total_colocados' => 1, 'total_pendientes' => 3, 'nuevos_estados' => ['total' => 3, 'a_tiempo' => 2, 'atrasado' => 1], 'retoques' => ['total' => 0, 'ok' => 0]]]],
          'historial:actualizaciones' => null,
          default => ['success' => true, 'items' => []],
        };
      }
      return $out;
    };
    $now = new \DateTimeImmutable('2026-12-15 10:00', new \DateTimeZone('America/Bogota'));
    $report = new CommercialBudgetReport(\Closure::fromCallable($fetch));
    $byKey = array_column($report->build('100', 2026, 2, [6], $now)['indicators'], null, 'key');
    self::assertSame(['tareas', 'avisos_nuevos', 'avisos_retoques'], array_keys($byKey), 'El cargo 6 no ve el cumplimiento de inmuebles.');
    self::assertSame(80.0, $byKey['tareas']['pct']);
    self::assertSame(25.0, $byKey['avisos_nuevos']['pct']);
    self::assertNull($byKey['avisos_retoques']['pct'], 'Sin registros no hay porcentaje.');
    self::assertSame([['label' => 'Cumplen', 'value' => 8, 'tone' => 'ok'], ['label' => 'Incumplen', 'value' => 2, 'tone' => 'bad']], $byKey['tareas']['breakdown']);
    self::assertSame(['Colocados', 'Pendientes a tiempo', 'Pendientes atrasados'], array_column($byKey['avisos_nuevos']['breakdown'], 'label'));
    self::assertSame([1, 2, 1], array_column($byKey['avisos_nuevos']['breakdown'], 'value'));
    self::assertSame(['total' => 20, 'done' => 12, 'pct' => 60.0], $byKey['tareas']['accumulated'], 'El acumulado suma los cierres de cada mes.');
    self::assertSame(40.0, $byKey['tareas']['months'][1]['pct']);
    self::assertNull($byKey['avisos_nuevos']['months'][1], 'Enero sin foto propia (Reportes dio la de febrero) no se cuenta dos veces.');
    self::assertSame(['total' => 4, 'done' => 1, 'pct' => 25.0], $byKey['avisos_nuevos']['accumulated']);
    $history = array_values(array_filter($calls, static fn(array $call): bool => $call['route'] === 'historial'));
    self::assertCount(4, $history, 'Una lectura por tipo y por mes; avisos nuevos y de retoque comparten la suya.');
    self::assertSame(['2026-01-31', '2026-02-28'], array_values(array_unique(array_column($history, 'fecha_ref'))), 'Al cierre de cada mes.');
    self::assertSame('Arriendo,Venta', $history[0]['temas'], 'Las tareas del cargo 6 son de Arriendo y Venta.');
    self::assertSame(['100'], array_values(array_unique(array_column($history, 'id_empleado'))));

    $byKey = array_column($report->build('100', 2026, 12, [3], $now)['indicators'], null, 'key');
    self::assertFalse($byKey['inmuebles']['available'], 'Si Reportes no responde se avisa.');
    $last = array_values(array_filter($calls, static fn(array $call): bool => $call['route'] === 'historial'));
    self::assertSame('2026-12-15', end($last)['fecha_ref'], 'Un mes sin terminar se lee a hoy.');
    self::assertSame([], $report->build('100', 2026, 2, [7], $now)['indicators'], 'El cargo 7 no usa estos indicadores.');

    $calls = [];
    self::assertSame(['tareas', 'inmuebles', 'avisos_nuevos', 'avisos_retoques'], array_column($report->build('100', 2026, 2, [1], $now)['indicators'], 'key'), 'El cargo 1 suma lo del 6 y conserva el de inmuebles.');
    $tickets = array_values(array_filter($calls, static fn(array $call): bool => ($call['tipo'] ?? '') === 'tickets'));
    self::assertSame('Captacion,Arriendo,Venta', $tickets[0]['temas'], 'Sus tareas son de Captación más las de Promoción (Arriendo y Venta).');
    self::assertSame([1, 6], CommercialBudgetReport::effectiveCargos([1, 9]));
    self::assertSame([6], CommercialBudgetReport::effectiveCargos([6]), 'El cargo 6 no cambia.');
    self::assertSame(['tareas', 'inmuebles', 'avisos_nuevos'], array_column($report->build('3', 2026, 2, [3], $now)['indicators'], 'key'), 'Las exclusiones personales de Reportes.');
  }

  public function testBudgetDetailOnlyKeepsRecordsThatMatchTheExecution(): void
  {
    $calls = [];
    $fetch = static function (array $requests) use (&$calls): array {
      $out = [];
      foreach ($requests as $index => $request) {
        $calls[] = $request;
        $out[$index] = match ($request['route']) {
          // Reportes trae filas de otros funcionarios en febrero y una que no cuadra en marzo.
          'ejecucion/mensual' => ['success' => true, 'items' => [
            ['month' => 1, 'ejecutado' => 2, 'detalle' => [
              ['month' => 1, 'id_empleado' => '100', 'tipo_inmueble' => 'Casa', 'destinacion' => 'Vivienda', 'fecha_evento' => '2026-01-05 10:00:00', 'id_inmueble' => '11', 'telefono' => '300'],
              ['month' => 1, 'id_empleado' => '999', 'tipo_inmueble' => 'Apartamento', 'destinacion' => '', 'fecha_evento' => '2026-01-06'],
            ]],
            ['month' => 2, 'ejecutado' => 2, 'detalle' => [
              ['month' => 2, 'id_empleado' => '100', 'tipo_inmueble' => 'Casa'],
              ['month' => 2, 'id_empleado' => '200', 'tipo_inmueble' => 'Local'],
            ]],
            ['month' => 3, 'ejecutado' => 0, 'detalle' => [['month' => 3, 'id_empleado' => '100', 'tipo_inmueble' => 'Lote']]],
          ]],
          'ejecucion/funcionario-mensual' => ['success' => true, 'items' => [['month' => 1, 'ejecutado' => 2], ['month' => 2, 'ejecutado' => 1], ['month' => 3, 'ejecutado' => 2]]],
          default => null,
        };
      }
      return $out;
    };
    $report = new CommercialBudgetReport(\Closure::fromCallable($fetch));
    $detail = $report->detail('Captaciones', 'cantidad', '100', 2026, 3);
    self::assertTrue($detail['available']);
    self::assertSame([1, 1, 2], array_column($detail['records'], 'month'), 'Enero cuadra completo; en febrero solo las de la persona.');
    self::assertSame([3], $detail['unmatched'], 'Marzo no cuadra y no se muestra.');
    self::assertNotContains('Local', array_column(array_column($detail['records'], 'dims'), 'tipo_inmueble'), 'Nunca registros de otro funcionario.');
    self::assertSame(['tipo_inmueble', 'destinacion'], array_column($detail['dimensions'], 'key'), 'Solo los campos con datos; sin «Funcionario» en lo de una persona.');
    self::assertSame('2026-01-05', $detail['records'][0]['fecha']);
    self::assertSame('11', $detail['records'][0]['inmueble']);
    self::assertStringNotContainsString('300', json_encode($detail['records']) ?: '', 'Sin el teléfono del cliente.');
    self::assertSame(['100'], array_values(array_unique(array_column($calls, 'id_empleado'))));

    $calls = [];
    $team = $report->detail('Captaciones', 'cantidad', '', 2026, 2);
    self::assertCount(4, $team['records'], 'Toda la empresa: cuadra con la ejecución general.');
    foreach ($calls as $call) {
      self::assertArrayNotHasKey('id_empleado', $call);
    }
    self::assertFalse($report->detail('Oferta inmobiliaria', 'cantidad', '100', 2026, 2)['available'], 'La oferta es un inventario: sin detalle.');
  }

  public function testBudgetBringsThePendingDeliveries(): void
  {
    $calls = [];
    $fetch = static function (array $requests) use (&$calls): array {
      $out = [];
      foreach ($requests as $index => $request) {
        $calls[] = $request;
        $out[$index] = match ($request['route']) {
          'presupuestos/list' => ['success' => true, 'presupuestos' => [['id_empleado' => '100', 'tipo_presupuesto' => 'Estudios a la aseguradora', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 4]]],
          'reportes/estudios-aseguradoras' => ['success' => true, 'pendientes_entrega_acumulado' => ['total' => 2, 'detalle' => [
            ['num_solicitud' => 'A1', 'cliente' => 'Ana', 'aseguradora' => 'El libertador', 'dias' => '4', 'funcionario' => 'Luis', 'fecha_ref' => '2026-02-10 08:00:00', 'valor' => '1000000.00', 'ticket_entrega' => '77'],
            ['num_solicitud' => 'A2', 'cliente' => 'Bea', 'dias' => '9', 'funcionario' => 'Luis', 'valor' => '500000'],
          ]]],
          default => ['success' => true, 'items' => []],
        };
      }
      return $out;
    };
    $report = new CommercialBudgetReport(\Closure::fromCallable($fetch));
    $mine = $report->build('100', 2026, 2, [7])['pending_deliveries'];
    self::assertSame(2, $mine['total']);
    self::assertSame(1500000.0, $mine['value']);
    self::assertSame(['A2', 'A1'], array_column($mine['rows'], 'solicitud'), 'Los más atrasados primero.');
    self::assertSame('', $mine['rows'][0]['funcionario'], 'En lo de una persona no se repite su nombre.');
    $pending = array_values(array_filter($calls, static fn(array $call): bool => $call['route'] === 'reportes/estudios-aseguradoras'));
    self::assertSame('100', $pending[0]['id_empleado']);

    $calls = [];
    $team = $report->buildTeam(2026, 2)['pending_deliveries'];
    self::assertSame('Luis', $team['rows'][0]['funcionario']);
    $pending = array_values(array_filter($calls, static fn(array $call): bool => $call['route'] === 'reportes/estudios-aseguradoras'));
    self::assertArrayNotHasKey('id_empleado', $pending[0], 'Toda la empresa: el global.');
  }

  public function testBudgetCarriesTheWholeYearTargets(): void
  {
    $fetch = static fn(array $requests): array => array_map(static fn(array $request): array => match ($request['route']) {
      'presupuestos/list' => ['success' => true, 'presupuestos' => [
        ['tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => 1, 'value' => 4],
        ['tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 6],
        ['tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => 12, 'value' => 10],
        ['tipo_presupuesto' => 'Oferta inmobiliaria', 'tipo_valor' => 'cantidad', 'month' => 1, 'value' => 30],
        ['tipo_presupuesto' => 'Oferta inmobiliaria', 'tipo_valor' => 'cantidad', 'month' => 6, 'value' => 40],
      ]],
      'ejecucion/funcionario-mensual' => ['success' => true, 'items' => [['month' => 1, 'ejecutado' => 4], ['month' => 2, 'ejecutado' => 3]]],
      'ejecucion/snapshot-mes' => ['success' => true, 'ejecutado' => 20 + (int) $request['mes']],
      default => ['success' => false],
    }, $requests);
    $byName = array_column((new CommercialBudgetReport(\Closure::fromCallable($fetch)))->build('100', 2026, 2)['activities'], null, 'name');
    self::assertSame(['target' => 20.0, 'done' => 7.0, 'pct' => 35.0], $byName['Captaciones']['year'], 'La meta de los 12 meses frente a lo ejecutado a la fecha.');
    self::assertSame(10.0, $byName['Captaciones']['targets'][12]);
    self::assertCount(12, $byName['Captaciones']['targets']);
    self::assertSame(40.0, $byName['Oferta inmobiliaria']['year']['target'], 'La oferta es un inventario: la meta del último mes con meta.');
    self::assertSame(22.0, $byName['Oferta inmobiliaria']['year']['done'], 'Y lo ejecutado al cierre del mes de corte.');
  }

  public function testTeamBudgetSumsEveryoneAndUsesTheGeneralExecution(): void
  {
    $calls = [];
    $fetch = static function (array $requests) use (&$calls): array {
      $out = [];
      foreach ($requests as $index => $request) {
        $calls[] = $request;
        $out[$index] = match ($request['route']) {
          'presupuestos/list' => ['success' => true, 'presupuestos' => [
            ['id_empleado' => '100', 'id_area' => 3, 'area' => 'Captación y actualización', 'tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 6],
            ['id_empleado' => '200', 'id_area' => 1, 'area' => 'Arrendamientos', 'tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 4],
            ['id_empleado' => '300', 'tipo_presupuesto' => 'Numero de llamadas recibidas en Venta', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 9],
            ['id_empleado' => '100', 'id_area' => 1, 'tipo_presupuesto' => 'Oferta inmobiliaria', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 50],
            ['id_empleado' => '200', 'id_area' => 1, 'tipo_presupuesto' => 'Oferta inmobiliaria', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 30],
            ['id_empleado' => '400', 'tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 0],
          ]],
          'ejecucion/mensual' => ['success' => true, 'items' => [['month' => 1, 'ejecutado' => 3], ['month' => 2, 'ejecutado' => 5]]],
          // La oferta es el inventario al cierre del mes (lo publicado en el mes sería mucho menos).
          'ejecucion/snapshot-mes' => ['success' => true, 'ejecutado' => 70 + (int) $request['mes']],
          'historial' => ['success' => true, 'fecha_snapshot_ref' => $request['fecha_ref'], 'data' => [
            ['id_empleado' => '100', 'total' => 8, 'cumple' => 6, 'al_dia' => 4, 'total_deseados' => 2, 'total_colocados' => 1, 'retoques' => ['total' => 3, 'ok' => 3]],
            ['id_empleado' => '200', 'total' => 2, 'cumple' => 2, 'al_dia' => 1, 'total_deseados' => 2, 'total_colocados' => 1, 'retoques' => ['total' => 1, 'ok' => 0]],
            // Reportes no le muestra estos indicadores al funcionario 8 en su reporte, pero en la empresa sí cuenta.
            ['id_empleado' => '8', 'total' => 10, 'cumple' => 0, 'retoques' => ['total' => 4, 'ok' => 3]],
          ]],
          default => null,
        };
      }
      return $out;
    };
    $report = new CommercialBudgetReport(\Closure::fromCallable($fetch));
    $now = new \DateTimeImmutable('2026-12-15 10:00', new \DateTimeZone('America/Bogota'));
    $team = $report->buildTeam(2026, 2, $now);
    $byName = array_column($team['activities'], null, 'name');
    self::assertSame(['Oferta inmobiliaria', 'Captaciones'], array_keys($byName), 'Sin actividades retiradas y por área (Arrendamientos antes que Arrendamientos y Captación).');
    self::assertSame('Arrendamientos', $byName['Oferta inmobiliaria']['area']);
    self::assertSame('Arrendamientos y Captación y actualización', $byName['Captaciones']['area'], 'Una sola fila con las metas en dos áreas: Reportes no separa la ejecución por área.');
    self::assertSame([['name' => 'Arrendamientos', 'target' => 4.0], ['name' => 'Captación y actualización', 'target' => 6.0]], $byName['Captaciones']['areas']);
    self::assertSame(['target' => 10.0, 'done' => 5.0, 'pct' => 50.0], $byName['Captaciones']['month'], 'Las metas de todos sumadas.');
    self::assertSame(8.0, $byName['Captaciones']['accumulated']['done']);
    self::assertSame(['target' => 80.0, 'done' => 72.0, 'pct' => 90.0], $byName['Oferta inmobiliaria']['month'], 'La oferta de la empresa es el inventario al cierre, no lo publicado en el mes.');
    $indicators = array_column($team['indicators'], null, 'key');
    self::assertSame(['tareas', 'inmuebles', 'avisos_nuevos', 'avisos_retoques'], array_keys($indicators), 'Toda la empresa ve los cuatro indicadores.');
    self::assertSame(['total' => 20, 'done' => 8, 'pct' => 40.0], array_intersect_key($indicators['tareas'], ['total' => 0, 'done' => 0, 'pct' => 0]), 'Suma de todos los funcionarios, también los excluidos en su reporte personal.');
    self::assertSame(75.0, $indicators['avisos_retoques']['pct']);
    self::assertSame(['total' => 40, 'done' => 16, 'pct' => 40.0], $indicators['tareas']['accumulated']);
    foreach ($calls as $call) {
      self::assertArrayNotHasKey('id_empleado', $call, 'Toda la empresa: sin funcionario.');
    }
    self::assertCount(1, array_filter($calls, static fn(array $call): bool => $call['route'] === 'presupuestos/list'), 'Una sola lectura de presupuestos.');
    self::assertSame(['100', '200'], $report->employeeIds(2026), 'Solo quien tiene metas vigentes (no retiradas ni en cero).');
  }

  public function testActivitiesWithGoalsInSeveralAreasAreSplitByArea(): void
  {
    $calls = [];
    $fetch = static function (array $requests) use (&$calls): array {
      $out = [];
      foreach ($requests as $index => $request) {
        $calls[] = $request;
        $route = $request['route'];
        $out[$index] = match (true) {
          $route === 'presupuestos/list' => ['success' => true, 'presupuestos' => [
            ['id_empleado' => '100', 'id_area' => 1, 'tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 6],
            ['id_empleado' => '200', 'id_area' => 2, 'tipo_presupuesto' => 'Captaciones', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 4],
            ['id_empleado' => '100', 'id_area' => 1, 'tipo_presupuesto' => 'Numero de negocios', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 5],
            ['id_empleado' => '200', 'id_area' => 2, 'tipo_presupuesto' => 'Numero de negocios', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 1],
            ['id_empleado' => '100', 'id_area' => 1, 'tipo_presupuesto' => 'Club PPH', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 3],
            ['id_empleado' => '200', 'id_area' => 2, 'tipo_presupuesto' => 'Club PPH', 'tipo_valor' => 'cantidad', 'month' => 2, 'value' => 2],
          ]],
          $route === 'ejecucion/mensual' && $request['tipo'] === 'Captaciones' => ['success' => true, 'items' => [
            ['month' => 1, 'ejecutado' => 1, 'detalle' => [['categoria' => 'Venta']]],
            ['month' => 2, 'ejecutado' => 3, 'detalle' => [['categoria' => 'Arriendo'], ['categoria' => 'Arriendo/Venta'], ['categoria' => 'Venta']]],
          ]],
          // Con `area` Reportes separa los negocios de Ventas; sin área (o con Arrendamientos) da el total.
          $route === 'ejecucion/mensual' && $request['tipo'] === 'Numero de negocios' => ['success' => true, 'items' => ($request['area'] ?? '') === 'Ventas'
            ? [['month' => 1, 'ejecutado' => 0], ['month' => 2, 'ejecutado' => 1]]
            : [['month' => 1, 'ejecutado' => 2], ['month' => 2, 'ejecutado' => 4]]],
          $route === 'ejecucion/mensual' => ['success' => true, 'items' => [['month' => 1, 'ejecutado' => 1], ['month' => 2, 'ejecutado' => 2]]],
          default => null,
        };
      }
      return $out;
    };
    $now = new \DateTimeImmutable('2026-12-15 10:00', new \DateTimeZone('America/Bogota'));
    $report = new CommercialBudgetReport(\Closure::fromCallable($fetch));
    $byName = array_column($report->buildTeam(2026, 2, $now)['activities'], null, 'name');

    $captaciones = array_column($byName['Captaciones']['by_area'], null, 'name');
    self::assertSame(['target' => 6.0, 'done' => 2.0, 'pct' => 33.3], $captaciones['Arrendamientos']['month'], 'Por la categoría de cada registro; «Arriendo/Venta» cuenta en las dos.');
    self::assertSame(['target' => 4.0, 'done' => 2.0, 'pct' => 50.0], $captaciones['Ventas']['month']);
    self::assertSame(3.0, $captaciones['Ventas']['accumulated']['done']);
    self::assertSame(['target' => 10.0, 'done' => 3.0, 'pct' => 30.0], $byName['Captaciones']['month'], 'La fila junta no cambia.');

    $negocios = array_column($byName['Numero de negocios']['by_area'], null, 'name');
    self::assertSame(3.0, $negocios['Arrendamientos']['month']['done'], 'Arrendamientos es el total menos Ventas.');
    self::assertSame(1.0, $negocios['Ventas']['month']['done']);
    self::assertTrue($negocios['Ventas']['separated']);

    $club = array_column($byName['Club PPH']['by_area'], null, 'name');
    self::assertFalse($club['Arrendamientos']['separated'], 'Reportes no separa el Club PPH por área.');
    self::assertNull($club['Arrendamientos']['month']['done']);
    self::assertSame(3.0, $club['Arrendamientos']['month']['target']);

    $areaCalls = array_values(array_filter($calls, static fn(array $call): bool => isset($call['area'])));
    self::assertSame(['Ventas'], array_column($areaCalls, 'area'), 'Solo se pide por área lo que Reportes separa, y no Arrendamientos (le da el total).');

    $calls = [];
    $future = $report->buildTeam(2027, 12, $now);
    self::assertSame([], $future['indicators'], 'Un año futuro no tiene fotos de cumplimiento.');
    self::assertSame([], array_filter($calls, static fn(array $call): bool => in_array($call['route'], ['historial', 'ejecucion/snapshot-mes'], true)));
  }

  public function testIndicatorsIgnoreSnapshotsFromLaterMonths(): void
  {
    // Reportes guarda fotos desde el 13 de febrero de 2026: con fallback_forward, 2025 y enero devolvían esa foto.
    $fetch = static fn(array $requests): array => array_map(static fn(array $request): ?array => match ($request['route']) {
      'presupuestos/list' => ['success' => true, 'presupuestos' => []],
      'historial' => ['success' => true, 'fecha_snapshot_ref' => max('2026-02-13', $request['fecha_ref']), 'data' => [['id_empleado' => '100', 'total' => 10, 'cumple' => 5]]],
      default => null,
    }, $requests);
    $now = new \DateTimeImmutable('2026-12-15 10:00', new \DateTimeZone('America/Bogota'));
    $report = new CommercialBudgetReport(\Closure::fromCallable($fetch));
    $tareas = array_column($report->buildTeam(2026, 3, $now)['indicators'], null, 'key')['tareas'];
    self::assertNull($tareas['months'][1], 'Enero no toma la foto de febrero.');
    self::assertSame(['total' => 20, 'done' => 10, 'pct' => 50.0], $tareas['accumulated'], 'Solo febrero y marzo.');
    $old = array_column($report->buildTeam(2025, 12, $now)['indicators'], null, 'key')['tareas'];
    self::assertSame(0, $old['accumulated']['total'], 'Un año sin fotos queda sin indicador.');
  }

  public function testBudgetPeriodNeverPassesTheCurrentMonth(): void
  {
    $now = new \DateTimeImmutable('2026-12-09', new \DateTimeZone('America/Bogota'));
    self::assertSame(['year' => 2026, 'month' => 12, 'current_year' => 2026, 'current_month' => 12, 'last_year' => 2030], CommercialBudgetReport::period([], $now));
    self::assertSame(['year' => 2025, 'month' => 12, 'current_year' => 2026, 'current_month' => 12, 'last_year' => 2030], CommercialBudgetReport::period(['year' => '2025', 'month' => '13'], $now));
    self::assertSame(2030, CommercialBudgetReport::period(['year' => '2030'], $now)['year'], 'Los años siguientes se pueden ver (su presupuesto).');
    self::assertSame(2026, CommercialBudgetReport::period(['year' => '2031'], $now)['year']);
    $june = new \DateTimeImmutable('2026-06-01', new \DateTimeZone('America/Bogota'));
    self::assertSame(6, CommercialBudgetReport::period(['year' => 2026, 'month' => 9], $june)['month']);
  }

  public function testBudgetCacheKeepsTheResultUntilRefresh(): void
  {
    $directory = sys_get_temp_dir() . '/scm-budget-cache-test-' . bin2hex(random_bytes(4));
    $cache = new BudgetReportCache($directory, 600);
    $runs = 0;
    $work = static function () use (&$runs): array { $runs++; return ['value' => $runs]; };
    self::assertSame(1, $cache->remember('empresa|2026|12', false, $work)['value']);
    self::assertSame(1, $cache->remember('empresa|2026|12', false, $work)['value'], 'Mientras no venza, no se consulta de nuevo.');
    self::assertArrayHasKey('cached_at', $cache->remember('empresa|2026|12', false, $work));
    self::assertSame(2, $cache->remember('empresa|2026|12', true, $work)['value'], 'Actualizar vuelve a consultar.');
    self::assertSame(3, $cache->remember('empresa|2026|11', false, $work)['value'], 'Cada filtro tiene lo suyo.');
    array_map('unlink', glob($directory . '/*') ?: []);
    rmdir($directory);
  }

  public function testBudgetViewsReplaceTheEmbeddedReports(): void
  {
    $script = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/commercial-budget-views.js');
    foreach (['Resumen del mes', 'Ejecución anual', 'Ejecución mensual', 'Presupuesto', 'commercial_budget_results', 'data-commercial-budget-results'] as $needle) {
      self::assertStringContainsString($needle, $script);
    }
    $mine = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/commercial-my-space.js');
    self::assertStringContainsString('SCMBudgetViews.mount(body, { action: "commercial_me_budget"', $mine);
    self::assertStringNotContainsString('<iframe', $mine, 'Sin reportes embebidos.');
    self::assertSame('budgetResults', CommercialActionRouter::REPORT_ACTIONS['commercial_budget_results']);
    self::assertSame('budgetResultsDetail', CommercialActionRouter::REPORT_ACTIONS['commercial_budget_results_detail']);
    // La pestaña llega por el menú sin recargar la página: se vigila el panel (si no, queda en «Cargando…»).
    self::assertStringContainsString('new MutationObserver(scan).observe(app', $script);
    self::assertStringContainsString('data-bv-mounted', $script);
    foreach (['data-bv-detail-open', 'commercial_budget_results_detail', 'Pendientes por entregar', 'Desglosar por'] as $needle) {
      self::assertStringContainsString($needle, $script);
    }
    self::assertStringContainsString('detailAction: "commercial_me_budget_detail"', $mine);

    // Gerencia (acceso total): la página de Reportes la dibuja commercial-budget-views.js, no commercial-reports.js.
    $previous = $_SESSION ?? [];
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (funcion TEXT, valor TEXT)');
    $db = new Database($pdo);
    $_SESSION = ['scm_user_cargo' => '13'];
    try {
      $html = CommercialDashboardView::renderReportsPage('presupuesto_resultado', new \SCM\Commercial\CommercialAccessPolicy(new \SCM\Core\Settings($db), $db, ['13']));
    } finally {
      $_SESSION = $previous;
    }
    self::assertStringContainsString('data-commercial-budget-results', $html);
    self::assertStringNotContainsString('data-commercial-reports ', $html);
  }

  public function testUserMenuEntriesAndEndpoints(): void
  {
    self::assertSame(['perfil', 'politicas', 'funciones', 'presupuestos', 'calificacion'], array_column(CommercialDashboardView::USER_MENU, 0));
    foreach (CommercialDashboardView::USER_MENU as $entry) {
      self::assertNotSame('', $entry[1], 'Cada entrada lleva ícono.');
      self::assertNotSame('', $entry[3], 'Cada entrada lleva descripción.');
    }
    self::assertSame(['Mis tareas', 'Mi calendario', 'Mis reportes'], array_column(CommercialDashboardView::userQuickLinks(['mis_tickets', 'calendario', 'reportes_comerciales'], null), 'label'));
    self::assertSame([], CommercialDashboardView::userQuickLinks(['inicio'], null));
    self::assertSame(['profile', 'policies', 'policy', 'policyConfirm', 'functions', 'budget', 'budgetDetail', 'score'], array_values(CommercialActionRouter::PROFILE_ACTIONS));
    self::assertSame('Mis ejecuciones y presupuestos', CommercialDashboardView::USER_MENU[3][2]);
    $view = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Views/CommercialDashboardView.php');
    self::assertStringContainsString('commercial-my-space.js', $view);
    self::assertStringContainsString('id="commercial-user-menu"', $view);
  }
}
