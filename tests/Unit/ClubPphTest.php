<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\Pph\ClubPphService;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Api\CommercialActionRouter;
use SCM\Views\CommercialClubPphView;
use SCM\Views\CommercialDashboardView;
use Tests\Fixtures\CommercialNotificationsFixture;

/** Registrar › Club PPH, Registros › Club PPH y Mi portafolio › Mis Club PPH. */
final class ClubPphTest extends TestCase
{
  private array $previousSession;
  /** @var list<array{to:string|list<string>,subject:string,html:string}> */
  private array $mails = [];
  /** @var list<array{phone:string,template:string,components:list<array<string,mixed>>}> */
  private array $whatsapps = [];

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

  /** @return array{0:Database,1:CommercialAccessPolicy,2:Settings} */
  private function boot(bool $admin): array
  {
    [$db, $policy] = CommercialNotificationsFixture::make($admin);
    $pdo = $db->pdo();
    $pdo->exec('DROP TABLE wp_jet_cct_confi_sistema');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT)');
    $pdo->exec('DROP TABLE wp_jet_cct_club_pph');
    $pdo->exec('CREATE TABLE wp_jet_cct_club_pph (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, nombre TEXT, sexo TEXT, barrio_residencia TEXT, municipio TEXT, cumpleanos TEXT, fecha TEXT, telefono TEXT, indicativo TEXT, correo TEXT, documento TEXT,'
      . ' barrio_copropiedad TEXT, nombre_copropiedad TEXT, empleado TEXT, id_empleado TEXT, tarjeta_bienvenida TEXT, cargo TEXT, total_puntos TEXT, tiene_tarjeta TEXT, membresia TEXT, activo TEXT, total_referidos TEXT,'
      . ' referido_por TEXT, tarjeta_referido TEXT, fue_referido TEXT, informacion_completa TEXT, interesado_fondo TEXT, fecha_actividad TEXT, puntos_fondo TEXT, tiene_prestamo TEXT, uso_imagen TEXT, pertenece_fondo TEXT, fecha_fondo TEXT, observaciones TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_puntos_pph (_ID INTEGER PRIMARY KEY, cantidad_por_referido TEXT, porcentaje_plata TEXT, porcentaje_oro TEXT, porcentaje_platino TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_historial_puntos_pph (_ID INTEGER PRIMARY KEY AUTOINCREMENT, fecha TEXT, tipo_punto TEXT, cantidad TEXT, efectivo TEXT, id_pph TEXT, tarjeta_pph TEXT, nombre TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_barrios (_ID INTEGER PRIMARY KEY, barrio TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_ciudades (_ID INTEGER PRIMARY KEY, ciudad TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_barrios VALUES (1,'Manga'),(2,'Bocagrande')");
    $pdo->exec("INSERT INTO wp_jet_cct_ciudades VALUES (1,'Cartagena')");
    $pdo->exec("INSERT INTO wp_jet_cct_puntos_pph VALUES (1,'10','1.2','1.5','2')");
    $allies = [
      [100, 'Gerlin Corpas', '12863', '900', 'Ana Pérez', 'Plata', '50', 'Si', 'Si', 'No', '3165016346', '1990-03-15'],
      [101, 'Julio Cova', '12862', '901', 'Otro usuario', 'Bronce', '20', 'Si', 'No', 'Si', '3004912681', '1985-07-02'],
      [102, 'Franklin Pérez', '12632', '900', 'Ana Pérez', 'Bronce', '0', 'No', 'No', 'No', '3107231851', '1979-03-30'],
    ];
    foreach ($allies as [$id, $name, $card, $employee, $consultant, $membership, $points, $active, $card_, $fund, $phone, $birthday]) {
      $db->insert('wp_jet_cct_club_pph', ['_ID' => $id, 'nombre' => $name, 'tarjeta_bienvenida' => $card, 'id_empleado' => $employee, 'empleado' => $consultant, 'membresia' => $membership, 'total_puntos' => $points, 'total_referidos' => '0',
        'activo' => $active, 'tiene_tarjeta' => $card_, 'pertenece_fondo' => $fund, 'interesado_fondo' => $fund, 'telefono' => $phone, 'indicativo' => '57', 'cumpleanos' => (string) strtotime($birthday), 'fecha' => (string) strtotime('2025-02-18'),
        'cargo' => 'Portero', 'nombre_copropiedad' => 'Conjunto ' . $id, 'barrio_copropiedad' => 'Manga', 'informacion_completa' => 'No']);
    }
    return [$db, $policy, new Settings($db, false, 'control_servicios_comerciales_config')];
  }

  /** Política nueva que lee los permisos recién guardados. */
  private function policyFor(Database $db): CommercialAccessPolicy
  {
    return new CommercialAccessPolicy(new Settings($db, false, 'control_servicios_comerciales_config'), $db, ['11']);
  }

  private function service(Database $db, CommercialAccessPolicy $policy, Settings $settings): ClubPphService
  {
    return new ClubPphService($db, $policy, $settings,
      function ($to, string $subject, string $html): void { $this->mails[] = compact('to', 'subject', 'html'); },
      function (string $phone, string $template, array $components): void { $this->whatsapps[] = compact('phone', 'template', 'components'); });
  }

  /** @return array<string,string> */
  private function input(array $changes = []): array
  {
    return $changes + ['nombre' => 'Deivis Puello', 'cargo' => 'Conserje', 'sexo' => 'Masculino', 'cumpleanos' => '1992-11-05', 'barrio_residencia' => 'Manga', 'municipio' => 'Cartagena',
      'indicativo' => '57', 'telefono' => '324 542 6899', 'nombre_copropiedad' => 'Punta Alta', 'barrio_copropiedad' => 'Bocagrande', 'fue_referido' => 'No', 'desea_fondo' => 'Si'];
  }

  public function testRegisteringGivesTheNextCardAndRewardsTheReferrer(): void
  {
    [$db, $policy, $settings] = $this->boot(false);
    $service = $this->service($db, $policy, $settings);
    $result = $service->register($this->input(['fue_referido' => 'Si', 'tarjeta_referido' => '12863']));
    self::assertSame(12864, $result['tarjeta']);
    $row = $service->find($result['id']);
    self::assertSame(['3245426899', '900', 'Ana Pérez', 'Bronce', 'Si', 'No', '100', '12863', 'Si', '900'], [$row['telefono'], $row['id_empleado'], $row['empleado'], $row['membresia'], $row['activo'], $row['tiene_tarjeta'], $row['referido_por'], $row['tarjeta_referido'], $row['interesado_fondo'], $row['cct_author_id']]);
    // Plata: 10 × 1,2 = 12 puntos para quien lo refirió, con su línea en el historial.
    self::assertSame(['62', '1'], [$db->getVar('SELECT total_puntos FROM wp_jet_cct_club_pph WHERE _ID = 100'), $db->getVar('SELECT total_referidos FROM wp_jet_cct_club_pph WHERE _ID = 100')]);
    self::assertSame(['Referido', '12', '100', '12863'], array_values($db->getRow('SELECT tipo_punto, cantidad, id_pph, tarjeta_pph FROM wp_jet_cct_historial_puntos_pph')));
    self::assertStringContainsString('recibió 12 puntos', $result['message']);
    self::assertSame([], $this->mails, 'Quien registra a su propio aliado no se avisa a sí mismo.');

    foreach ([['telefono' => '3165016346'], ['fue_referido' => 'Si', 'tarjeta_referido' => '12632'], ['cargo' => 'Gerente'], ['cumpleanos' => '2999-01-01']] as $wrong) {
      try {
        $service->register($this->input($wrong + ['telefono' => '3001112233']));
        self::fail('Debió rechazar ' . json_encode($wrong));
      } catch (\InvalidArgumentException) {
      }
    }
    try { $service->register($this->input(['telefono' => '316-501-6346'])); self::fail('Teléfono repetido.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('ya está registrado', $exception->getMessage()); }
  }

  public function testFamilyFriendsAndStaffDoNotNeedAPropertyBuilding(): void
  {
    [$db, $policy, $settings] = $this->boot(true);
    (new CommercialInternalNotifications($db, $settings))->save([ClubPphService::EVENT => ['901']]);
    $service = $this->service($db, $policy, $settings);
    self::assertSame(['Familiar', 'Amistad', 'Funcionario'], ClubPphService::CARGOS_SIN_COPROPIEDAD);
    self::assertSame([], array_diff(ClubPphService::CARGOS_SIN_COPROPIEDAD, ClubPphService::CARGOS), 'Salen de la misma lista de cargos.');
    self::assertTrue(ClubPphService::worksInBuilding('Portero'));
    self::assertFalse(ClubPphService::worksInBuilding('Familiar'));

    $result = $service->register($this->input(['cargo' => 'Familiar', 'nombre_copropiedad' => '', 'barrio_copropiedad' => '', 'id_empleado' => '900']));
    $row = $service->find($result['id']);
    self::assertSame(['Familiar', '', ''], [$row['cargo'], $row['nombre_copropiedad'], $row['barrio_copropiedad']]);
    self::assertStringNotContainsString('Propiedad horizontal', $this->mails[0]['html'], 'El correo no imprime una propiedad horizontal vacía.');
    self::assertSame('No aplica (Familiar)', $this->whatsapps[0]['components'][0]['parameters'][3]['text']);
    // Lo que llegue de una propiedad horizontal para un familiar no se guarda.
    $friend = $service->register($this->input(['cargo' => 'Amistad', 'telefono' => '3009998877']));
    self::assertSame('', $service->find($friend['id'])['nombre_copropiedad']);

    foreach (['nombre_copropiedad', 'barrio_copropiedad'] as $field) {
      try {
        $service->register($this->input(['cargo' => 'Portero', $field => '', 'telefono' => '3001112233']));
        self::fail('Al portero se le sigue pidiendo ' . $field);
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString('propiedad horizontal', $exception->getMessage());
      }
    }

    $form = CommercialClubPphView::form($service->options());
    self::assertStringContainsString('data-cpph-sin-copropiedad="[&quot;Familiar&quot;,&quot;Amistad&quot;,&quot;Funcionario&quot;]"', $form);
    self::assertStringContainsString('name="cargo" required data-cpph-cargo', $form);
    self::assertMatchesRegularExpression('/<div class="cpph-field" data-cpph-building-field data-cpph-label="Propiedad horizontal donde trabaja">.*?name="nombre_copropiedad"[^>]*data-cpph-building required/', $form, 'En el registro se pide hasta elegir el cargo.');
    $edit = CommercialClubPphView::form($service->options(), $service->find($result['id']));
    self::assertSame(2, substr_count($edit, 'data-cpph-building-field hidden'), 'Al editar un familiar los campos salen ocultos.');
    self::assertStringNotContainsString('data-cpph-building required', $edit);
    $list = CommercialClubPphView::page([], $service);
    self::assertStringContainsString('<span class="cqt-muted">No aplica</span>', $list);
  }

  public function testTheConsultantAndTheMarkedStaffAreNotified(): void
  {
    [$db, $policy, $settings] = $this->boot(true);
    (new CommercialInternalNotifications($db, $settings))->save([ClubPphService::EVENT => ['901']]);
    $service = $this->service($db, $policy, $settings);
    $result = $service->register($this->input(['id_empleado' => '900']));
    self::assertSame('900', $service->find($result['id'])['id_empleado'], 'Quien ve todo el equipo elige el consultor/a.');
    self::assertSame([['ana@example.test', 'otro@example.test']], array_column($this->mails, 'to'), 'Un solo correo: el consultor/a y el marcado en copia.');
    self::assertStringContainsString('Construimos confianza, protegemos su patrimonio.', $this->mails[0]['html']);
    self::assertStringContainsString('Deivis Puello', $this->mails[0]['html']);
    self::assertSame(['+573001234567'], array_column($this->whatsapps, 'phone'), 'WhatsApp al consultor/a; a los marcados solo si se enciende en su canal.');
    self::assertSame(ClubPphService::TEMPLATE_STAFF, $this->whatsapps[0]['template']);
    self::assertSame(['Ana', 'Deivis Puello', '12864', 'Punta Alta', 'Administrador'], array_column($this->whatsapps[0]['components'][0]['parameters'], 'text'));
    self::assertSame('12864', $this->whatsapps[0]['components'][1]['parameters'][0]['text']);
  }

  public function testMyClubPphShowsOnlyMyAlliesAndTheFiltersWork(): void
  {
    [$db, $policy, $settings] = $this->boot(false);
    $service = $this->service($db, $policy, $settings);
    $listing = $service->listing([]);
    self::assertTrue($listing['mine'], 'Sin ver el equipo, solo lo suyo.');
    self::assertSame([102, 100], array_column($listing['rows'], 'id'));
    self::assertSame(50, $listing['puntos']);
    self::assertSame(['' => 2, 'activos' => 1, 'inactivos' => 1, 'sin_tarjeta' => 1, 'interesados' => 0, 'fondo' => 0, 'incompletos' => 2], $listing['estados']);
    self::assertSame([102], array_column($service->listing(['pp_estado' => 'inactivos'])['rows'], 'id'));
    self::assertSame([100], array_column($service->listing(['pp_q' => '12863'])['rows'], 'id'));
    self::assertSame([102, 100], array_column($service->listing(['pp_mes' => '3'])['rows'], 'id'), 'Cumpleaños en marzo.');
    self::assertSame([], $service->listing(['pp_mes' => '7'])['rows'], 'El de julio es de otro consultor.');

    [$db, $policy, $settings] = $this->boot(true);
    $service = $this->service($db, $policy, $settings);
    self::assertSame(3, $service->listing([])['total'], 'El administrador ve todo el equipo en Club PPH.');
    self::assertSame([101], array_column($service->listing(['pp_empleado' => '901'])['rows'], 'id'));
    self::assertSame([], $service->listing(['portafolio' => '1'])['rows'], 'Mis Club PPH del administrador: solo los suyos.');
  }

  public function testEditingAndTheFundOnlyForOwnAllies(): void
  {
    [$db, $policy, $settings] = $this->boot(false);
    $service = $this->service($db, $policy, $settings);
    self::assertTrue($service->canEdit($service->find(100)));
    self::assertFalse($service->canEdit($service->find(101)), 'Otro consultor/a.');
    $message = $service->update(100, $this->input(['nombre' => 'Gerlin Corpas Pérez', 'telefono' => '3165016346', 'activo' => 'No', 'tiene_tarjeta' => 'Si', 'interesado_fondo' => 'No', 'observaciones' => 'Cambió de edificio']));
    self::assertStringContainsString('#12863', $message);
    self::assertSame(['Gerlin Corpas Pérez', 'No', 'Cambió de edificio', '900'], array_values($db->getRow('SELECT nombre, activo, observaciones, id_empleado FROM wp_jet_cct_club_pph WHERE _ID = 100')));
    self::assertStringContainsString('fondo', $service->addToFund(100));
    self::assertSame('Si', $db->getVar('SELECT pertenece_fondo FROM wp_jet_cct_club_pph WHERE _ID = 100'));
    $this->expectException(\RuntimeException::class);
    $service->addToFund(101);
  }

  /** Historial de puntos, premios y fondo: movimientos de los aliados 100 y 102 (consultora 900) y 101 (901). */
  private function seedRecords(Database $db): void
  {
    $pdo = $db->pdo();
    $pdo->exec('DROP TABLE wp_jet_cct_historial_puntos_pph');
    $pdo->exec('CREATE TABLE wp_jet_cct_historial_puntos_pph (_ID INTEGER PRIMARY KEY AUTOINCREMENT, fecha TEXT, tipo_punto TEXT, cantidad TEXT, efectivo TEXT, id_pph TEXT, tarjeta_pph TEXT, nombre TEXT, id_inmueble TEXT, id_ticket TEXT, fondo TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_recompensas_pph (_ID INTEGER PRIMARY KEY AUTOINCREMENT, fecha TEXT, cantidad TEXT, id_pph TEXT, nombre TEXT, tarjeta_bienvenida TEXT, id_producto TEXT, producto TEXT, puntos TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_fondo_pph (_ID INTEGER PRIMARY KEY AUTOINCREMENT, fecha TEXT, actor TEXT, cantidad TEXT, valor TEXT, nombre_aliado TEXT, tarjeta_pph TEXT)');
    $day = static fn(string $date): string => (string) strtotime($date . ' 10:00:00');
    foreach ([
      ['2026-09-28', 'Inmueble', '10', 'Si', '100', '12863', 'Gerlin Corpas', '150995', '10740'],
      ['2026-08-29', 'Cliente', '5', 'No', '102', '12632', 'Franklin Pérez', '', ''],
      ['2026-08-01', 'Aviso', '3', 'Si', '101', '12862', 'Julio Cova', '84016', ''],
    ] as [$date, $type, $amount, $cash, $ally, $card, $name, $property, $task]) {
      $db->insert('wp_jet_cct_historial_puntos_pph', ['fecha' => $day($date), 'tipo_punto' => $type, 'cantidad' => $amount, 'efectivo' => $cash, 'id_pph' => $ally, 'tarjeta_pph' => $card, 'nombre' => $name, 'id_inmueble' => $property, 'id_ticket' => $task]);
    }
    $db->insert('wp_jet_cct_recompensas_pph', ['fecha' => $day('2026-03-21'), 'cantidad' => '1', 'id_pph' => '100', 'nombre' => 'Gerlin Corpas', 'tarjeta_bienvenida' => '12863', 'producto' => 'JUEGO RELOJ DE CUARZO', 'puntos' => '30']);
    $db->insert('wp_jet_cct_recompensas_pph', ['fecha' => $day('2026-03-21'), 'cantidad' => '1', 'id_pph' => '101', 'nombre' => 'Julio Cova', 'tarjeta_bienvenida' => '12862', 'producto' => 'MINI ALTAVOZ', 'puntos' => '45']);
    $db->insert('wp_jet_cct_fondo_pph', ['_ID' => 93, 'fecha' => $day('2025-10-10'), 'actor' => 'Aliado', 'cantidad' => '27', 'nombre_aliado' => 'Gerlin Corpas', 'tarjeta_pph' => '12863']);
    $db->insert('wp_jet_cct_fondo_pph', ['_ID' => 94, 'fecha' => $day('2025-10-10'), 'actor' => 'Fundador', 'cantidad' => '2.70', 'nombre_aliado' => 'Gerlin Corpas', 'tarjeta_pph' => '12863']);
    $db->insert('wp_jet_cct_fondo_pph', ['_ID' => 95, 'fecha' => $day('2025-11-02'), 'actor' => 'Aliado', 'cantidad' => '33', 'nombre_aliado' => 'Julio Cova', 'tarjeta_pph' => '12862']);
    $pdo->exec('DROP TABLE wp_jet_cct_puntos_pph');
    $columns = array_keys(\SCM\Commercial\Pph\ClubPphPointsConfig::fields());
    $pdo->exec('CREATE TABLE wp_jet_cct_puntos_pph (_ID INTEGER PRIMARY KEY, fondo_pph TEXT, ' . implode(' TEXT, ', $columns) . ' TEXT)');
    $db->insert('wp_jet_cct_puntos_pph', ['_ID' => 1, 'fondo_pph' => '62.7'] + array_merge(array_fill_keys($columns, '1'), ['limite_bronce' => '700', 'limite_plata' => '1400', 'limite_oro' => '2100', 'cantidad_por_referido' => '10', 'porcentaje_plata' => '1.2', 'porcentaje_oro' => '1.5', 'porcentaje_platino' => '2']));
  }

  public function testPointsHistoryPrizesAndFundShowOnlyMyAlliesAndFilter(): void
  {
    [$db, $policy, $settings] = $this->boot(false);
    $this->seedRecords($db);
    $records = $this->service($db, $policy, $settings)->records();
    $history = $records->listing('historial', []);
    self::assertTrue($history['mine']);
    self::assertSame(['Gerlin Corpas', 'Franklin Pérez'], array_column($history['rows'], 'nombre'), 'Solo los aliados de la consultora, por su tarjeta.');
    self::assertSame(15.0, $history['sum']);
    self::assertSame(['' => 2, 'Cliente' => 1, 'Inmueble' => 1, 'Referido' => 0, 'Aviso' => 0], $history['estados']);
    self::assertSame(['Franklin Pérez'], array_column($records->listing('historial', ['pp_tipo' => 'Cliente'])['rows'], 'nombre'));
    self::assertSame([10740], array_column($records->listing('historial', ['pp_tarea' => '10740', 'pp_efectivo' => 'Si'])['rows'], 'tarea'));
    self::assertSame([], $records->listing('historial', ['pp_inmueble' => '84016'])['rows'], 'El aviso es de un aliado de otro consultor/a.');
    self::assertSame([], $records->listing('historial', ['pp_desde' => '2026-10-01'])['rows']);
    $prizes = $records->listing('premios', []);
    self::assertSame(['JUEGO RELOJ DE CUARZO'], array_column($prizes['rows'], 'premio'));
    self::assertSame(30.0, $prizes['sum']);
    $fund = $records->listing('fondo', []);
    self::assertSame([94, 93], array_column($fund['rows'], 'id'));
    self::assertNull($fund['acumulado'], 'Lo acumulado del fondo es de todo el equipo.');
    self::assertSame(29.7, round($fund['sum'], 2));
    self::assertSame('', $fund['rows'][0]['documento'], 'El aporte del fundador no tiene cuenta de cobro.');
    self::assertSame('https://sucasainmobiliaria.com.co/wp-content/uploads/pph_docs_firmados/cuenta_cobro_firmada_Gerlin%20Corpas_93.pdf', $fund['rows'][1]['documento']);
    self::assertSame([93], array_column($records->listing('fondo', ['pp_actor' => 'Aliado'])['rows'], 'id'));

    [$db, $policy, $settings] = $this->boot(true);
    $this->seedRecords($db);
    $records = $this->service($db, $policy, $settings)->records();
    self::assertSame(3, $records->listing('historial', [])['total'], 'El administrador ve todo el equipo.');
    self::assertSame(['Julio Cova'], array_column($records->listing('historial', ['pp_empleado' => '901'])['rows'], 'nombre'));
    self::assertSame([], $records->listing('premios', ['portafolio' => '1'])['rows'], 'Mis Club PPH del administrador: solo sus aliados.');
    $fund = $records->listing('fondo', []);
    self::assertSame(62.7, $fund['acumulado']);
    self::assertSame('62,70', \SCM\Commercial\Pph\ClubPphRecordsService::number($fund['acumulado']));
    $html = CommercialClubPphView::records($fund);
    self::assertStringContainsString('acumulado en el fondo', $html);
    self::assertStringContainsString('data-scm-loader-download="cuenta-cobro-pph-95.pdf"', $html);
    self::assertStringContainsString('data-cpph-pill="pp_actor"', $html);
    $page = CommercialClubPphView::page(['subtab' => 'historial'], $this->service($db, $policy, $settings));
    self::assertStringContainsString('<h1>Historial de puntos</h1>', $page);
    self::assertStringContainsString('data-commercial-open-case="10740"', $page);
    self::assertStringContainsString('data-commercial-property-detail="150995"', $page);
    self::assertStringContainsString('subtab=fondo', $page, 'Pestañas de sección del Club PPH.');
    self::assertStringContainsString('name="pp_empleado"', $page);
  }

  public function testThePointsConfigurationSavesTheSharedRow(): void
  {
    [$db, , $settings] = $this->boot(true);
    $this->seedRecords($db);
    $config = new \SCM\Commercial\Pph\ClubPphPointsConfig($db);
    $loaded = $config->load();
    self::assertTrue($loaded['ready']);
    self::assertSame(['Factores constantes', 'Puntos a otorgar', 'Aumento según categoría', 'Rangos entre membresías', 'Préstamos del fondo Club PPH'], array_column($loaded['groups'], 'title'));
    self::assertStringContainsString('guardada', $config->save(['cantidad_por_referido' => '3', 'porcentaje_oro' => '1,13', 'ipc' => '5.20', 'limite_oro' => '2500', 'fondo_pph' => '999']));
    self::assertSame(['3', '1.13', '5.2', '2500', '62.7'], array_values($db->getRow('SELECT cantidad_por_referido, porcentaje_oro, ipc, limite_oro, fondo_pph FROM wp_jet_cct_puntos_pph WHERE _ID = 1')), 'Lo acumulado del fondo no se edita aquí.');
    foreach ([['limite_plata' => '3000'], ['ipc' => 'abc'], ['tasa_administracion' => '150']] as $wrong) {
      try { $config->save($wrong); self::fail('Debió rechazar ' . json_encode($wrong)); } catch (\InvalidArgumentException) {}
    }
    self::assertContains('club_pph', \SCM\Commercial\CommercialSettingsService::SECTIONS);
    $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/commercial-settings.js');
    self::assertStringContainsString('["club_pph", "Club PPH"]', $js, 'Pestaña del grupo Actividades comerciales del menú Configuración.');
    unset($settings);
  }

  public function testTheViewsMenusAndPermissionsAreWired(): void
  {
    [$db, $policy, $settings] = $this->boot(false);
    $service = $this->service($db, $policy, $settings);
    $page = CommercialClubPphView::page(['portafolio' => '1', 'subtab' => 'aliados'], $service);
    self::assertStringContainsString('<h1>Mis Club PPH</h1>', $page);
    self::assertStringNotContainsString('data-cpph-new', $page, 'Se registra desde el menú, no con un botón del listado.');
    self::assertStringNotContainsString('Registrar aliado', $page);
    self::assertStringNotContainsString('data-cpph-form', $page);
    self::assertStringContainsString('data-cpph-edit="100"', $page);
    self::assertStringNotContainsString('pp_empleado', $page, 'Sin ver el equipo no hay filtro de consultor/a.');
    $form = CommercialClubPphView::form($service->options());
    self::assertStringContainsString('name="tarjeta_referido"', $form);
    self::assertStringContainsString('<option value="Manga"></option>', $form);
    self::assertStringContainsString('Quedará a tu cargo como consultor/a.', $form);

    self::assertArrayHasKey('club_pph', CommercialAccessPolicy::VIEWS);
    self::assertContains('club_pph', CommercialAccessPolicy::VIEW_GROUPS['Actividades comerciales']);
    self::assertArrayHasKey('club_pph', CommercialAccessPolicy::SCOPED_VIEWS);
    self::assertArrayHasKey('pph_registrar', CommercialAccessPolicy::ACTIONS);
    self::assertSame('save', CommercialActionRouter::PPH_ACTIONS['commercial_pph_save']);
    self::assertArrayHasKey(ClubPphService::EVENT, CommercialInternalNotifications::CATALOG['club_pph']['items']);
    $links = (new \ReflectionMethod(CommercialDashboardView::class, 'portfolioLinks'))->invoke(null, ['club_pph'], null);
    self::assertContains('Mis Club PPH', array_column($links, 'label'));
    $groups = (new \ReflectionClassConstant(CommercialDashboardView::class, 'PERMISSION_ACTION_GROUPS'))->getValue();
    self::assertSame(['pph_registrar', 'pph_editar', 'pph_conjuntos', 'pph_revisar'], $groups['Club PPH']);
    self::assertSame(['registrar', 'aliados', 'historial', 'premios', 'fondo', 'conjuntos', 'piloto'], array_keys(CommercialAccessPolicy::SUBVIEWS['club_pph']));
    self::assertSame(['aliados', 'historial', 'premios', 'fondo'], $service->sections(), 'Registrar aliado no es una píldora del listado.');
    self::assertSame(array_values(array_diff(array_keys(CommercialAccessPolicy::SUBVIEWS['club_pph']), ['registrar'])), array_keys(CommercialClubPphView::SECTIONS));
    self::assertSame('Formulario de registro', CommercialAccessPolicy::SCOPES['club_pph.registrar']);
  }

  public function testRegisterAllyIsItsOwnPageFromTheMenu(): void
  {
    [$db, $policy, $settings] = $this->boot(false);
    $service = $this->service($db, $policy, $settings);
    // Registrar › Club PPH (y el enlace de antes ?abrir=registrar) abre la página del formulario, sin el listado.
    self::assertSame('registrar', $policy->resolveNavigation('club_pph', ['abrir' => 'registrar'])['subtab']);
    self::assertSame('aliados', $policy->resolveNavigation('club_pph', [])['subtab']);
    self::assertSame('aliados', $policy->resolveNavigation('club_pph', ['portafolio' => '1'])['subtab']);
    $page = CommercialClubPphView::page($policy->resolveNavigation('club_pph', ['subtab' => 'registrar']), $service);
    self::assertStringContainsString('data-cpph-register', $page);
    self::assertStringContainsString('>Registrar aliado</h1>', $page);
    self::assertStringContainsString('2 aliados a tu cargo', $page, 'Píldora con los aliados de la persona (id_empleado 900).');
    self::assertStringContainsString('data-cpph-page-form', $page);
    self::assertStringNotContainsString('data-cpph-list', $page, 'Solo el formulario: sin filtros ni tabla.');
    self::assertStringNotContainsString('cpph-sections', $page);
    self::assertStringNotContainsString('data-cpph-close', $page, 'No es una ventana.');
    foreach (['<legend><span>1</span> Datos personales</legend>', '<legend><span>2</span> Contacto y propiedad horizontal</legend>', '<legend><span>3</span> Vinculación</legend>', 'Los campos con * son obligatorios.', 'data-cpph-success', 'data-cpph-again', 'Registrar otro aliado', 'data-cpph-success-list'] as $piece) {
      self::assertStringContainsString($piece, $page);
    }
    // Opciones cortas como burbujas; el cargo sigue en su lista.
    self::assertStringContainsString('<label class="cpph-chip"><input type="radio" name="sexo" value="Femenino" required><span>Femenino</span></label>', $page);
    self::assertStringContainsString('name="fue_referido" value="Si" required data-cpph-referred', $page);
    self::assertStringContainsString('name="desea_fondo" value="No" required', $page);
    self::assertStringContainsString('<select id="cpph-cargo" name="cargo" required data-cpph-cargo>', $page);

    // Sin la subpestaña (aunque tenga la acción) no hay página ni registro en el servidor.
    $_SESSION['scm_user_cargo'] = '9';
    $settings->set('commercial_permissions', ['9' => ['views' => ['club_pph'], 'actions' => ['pph_registrar'], 'subviews' => ['club_pph' => ['aliados']], 'subviews_known' => ['club_pph.registrar']]]);
    $policy = $this->policyFor($db);
    $service = $this->service($db, $policy, $settings);
    self::assertFalse($service->canRegister());
    try {
      $policy->resolveNavigation('club_pph', ['subtab' => 'registrar']);
      self::fail('Sin la subpestaña registrar no se abre la página.');
    } catch (\RuntimeException) {
    }
    try {
      $service->register($this->input(['telefono' => '3001112233']));
      self::fail('El servidor también exige la subpestaña registrar.');
    } catch (\RuntimeException $exception) {
      self::assertStringContainsString('No tienes permiso', $exception->getMessage());
    }
    self::assertStringNotContainsString('data-cpph-page-form', CommercialClubPphView::registerPage($service));
  }

  public function testTheRegisterMenuEntryOpensThePage(): void
  {
    [$db, $policy] = $this->boot(false);
    $html = html_entity_decode(CommercialDashboardView::renderTabs(['inicio', 'club_pph'], 'inicio', [], [], 'http://x', [], $policy));
    self::assertStringContainsString('data-commercial-pph-link="registrar" href="http://x/index.php?tab=club_pph&subtab=registrar"', $html, 'Registrar › Club PPH.');
    self::assertStringNotContainsString('tab=club_pph&subtab=aliados', $html, 'Quien solo ve sus aliados no repite Registros › Club PPH: ya tiene Mis Club PPH.');
    self::assertStringContainsString('tab=club_pph&portafolio=1', $html);
    self::assertStringNotContainsString('tab=club_pph&abrir=registrar', $html);
    self::assertSame(2, substr_count($html, 'tab=club_pph&subtab=registrar'), 'Escritorio y móvil.');

    $_SESSION['scm_user_cargo'] = '9';
    (new Settings($db, false, 'control_servicios_comerciales_config'))->set('commercial_permissions', ['9' => ['views' => ['club_pph'], 'actions' => ['pph_registrar'], 'subviews' => ['club_pph' => ['aliados']], 'subviews_known' => ['club_pph.registrar']]]);
    $html = html_entity_decode(CommercialDashboardView::renderTabs(['inicio', 'club_pph'], 'inicio', [], [], 'http://x', [], $this->policyFor($db)));
    self::assertStringNotContainsString('subtab=registrar', $html, 'Sin la subpestaña no aparece en el menú.');
  }

  public function testCargosSavedBeforeRegisterPageKeepRegistering(): void
  {
    [$db, $policy, $settings] = $this->boot(false);
    $_SESSION['scm_user_cargo'] = '9';
    // Subpestañas guardadas antes de que existiera Registrar aliado: la hereda quien tenía la acción pph_registrar.
    $settings->set('commercial_permissions', ['9' => ['views' => ['club_pph'], 'actions' => ['pph_registrar'], 'subviews' => ['club_pph' => ['aliados', 'historial']]]]);
    $policy = $this->policyFor($db);
    self::assertTrue($policy->canSubview('club_pph', 'registrar'));
    self::assertTrue($this->service($db, $policy, $settings)->canRegister());
    $settings->set('commercial_permissions', ['9' => ['views' => ['club_pph'], 'actions' => [], 'subviews' => ['club_pph' => ['aliados']]]]);
    self::assertFalse($this->policyFor($db)->canSubview('club_pph', 'registrar'), 'Sin la acción no se hereda.');
  }

  public function testCountryListStartsWithColombiaSelected(): void
  {
    [$db, $policy, $settings] = $this->boot(false);
    $db->pdo()->exec('DELETE FROM wp_jet_cct_paises');
    $db->pdo()->exec("INSERT INTO wp_jet_cct_paises (_ID, pais, codigo) VALUES (1,'Argentina','54'),(2,'Colombia','57'),(3,'Venezuela','58')");
    $service = $this->service($db, $policy, $settings);
    $countries = $service->options()['paises'];
    self::assertSame(['57', '54', '58'], array_column($countries, 'value'), 'Colombia de primera; el resto en su orden.');
    $form = CommercialClubPphView::registerPage($service);
    self::assertStringContainsString('<select id="cpph-indicativo" name="indicativo" required><option value="">Elige el país</option><option value="57" selected>Colombia (57)</option><option value="54">', $form);
    // Al editar se conserva el indicativo guardado.
    $db->update('wp_jet_cct_club_pph', ['indicativo' => '58'], ['_ID' => 100]);
    $edit = CommercialClubPphView::form($service->options(), $service->find(100));
    self::assertStringContainsString('<option value="58" selected>Venezuela (58)</option>', $edit);
    self::assertStringNotContainsString('<option value="57" selected>', $edit);
    self::assertSame([['57' => 'Colombia (57)'], '57'], CommercialClubPphView::countryChoices([], ''));
    self::assertSame('+57', CommercialClubPphView::countryChoices([['value' => '+57', 'label' => 'Colombia (+57)']], '')[1]);
    // El País se ve como los demás campos: mismo alto, borde, fondo y radio que Barrio y Municipio.
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/commercial-unified.css');
    self::assertStringContainsString('.csg.cpph-form select, .cpph-form select { -webkit-appearance: none; appearance: none; height: 46px;', $css);
  }
}
