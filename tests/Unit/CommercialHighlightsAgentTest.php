<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialHighlights;
use SCM\Commercial\CommercialHighlightsAdmin;
use SCM\Commercial\CommercialHighlightsAgent;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\StaffPanelLink;
use SCM\Views\Promotion\HighlightsAdminView;

/**
 * Cupos que se quedaban sin usar: solicitudes de inmuebles que ya no están públicos (se cancelan solas), «Destacar ya» de
 * quien activa los destacados y el agente que llena con IA los cupos libres de cada persona con sus inmuebles.
 */
final class CommercialHighlightsAgentTest extends TestCase
{
  private const NOW = 1798000000;
  private Database $db;
  /** @var list<array{to:list<string>,subject:string,html:string,options:array<string,mixed>}> */
  private array $sent = [];
  /** @var list<array{phone:string,template:string,components:list<array<string,mixed>>}> */
  private array $whatsapps = [];

  protected function setUp(): void
  {
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $portalColumns = implode(', ', array_map(static fn(array $p): string => '`' . $p['property_column'] . '` TEXT', CommercialPropertiesRepository::PORTALS));
    $quotaColumns = implode(', ', array_map(static fn(string $k): string => "`{$k}` INTEGER DEFAULT 0", array_keys(CommercialPropertiesRepository::PORTALS)));
    $historyColumns = implode(', ', array_map(static fn(array $p): string => '`' . $p['history_column'] . '` TEXT', CommercialPropertiesRepository::PORTALS));
    $pdo->exec("CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY, codigo TEXT, estado TEXT, id_funcionario TEXT, funcionario TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, direccion TEXT, barrio TEXT, ciudad TEXT, estrato TEXT, precio_arriendo TEXT, precio_venta TEXT, area_privada TEXT, area_construida TEXT, habitaciones TEXT, banos TEXT, fecha_publicacion INTEGER, fecha_retoque INTEGER, foto_portada TEXT, destacado TEXT, marcado_destacado TEXT, fecha_destacado INTEGER, promocion_premium TEXT, oportunidad TEXT, negociable TEXT, propietario TEXT, id_propietario TEXT, {$portalColumns})");
    $pdo->exec("CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, id_cargo TEXT, rol TEXT, gestion TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT, {$quotaColumns})");
    $pdo->exec('CREATE TABLE wp_skc_destacado_solicitudes (id INTEGER PRIMARY KEY AUTOINCREMENT, codigo_inmueble TEXT, inmueble_id INTEGER, portal TEXT, razon TEXT, oportunidad TEXT, negociable TEXT, estado TEXT, solicitado_por_id TEXT, solicitado_por_nombre TEXT, quota_consumida TEXT, requested_at TEXT, completado_por_id TEXT, completado_por_nombre TEXT, completed_at TEXT)');
    $pdo->exec("CREATE TABLE wp_jet_cct_inmuebles_destacados (_ID INTEGER PRIMARY KEY, fecha INTEGER, id_inmueble TEXT, id_empleado TEXT, empleado TEXT, observacion_destacado TEXT, veces_destacado TEXT, oportunidad TEXT, negociable TEXT, cct_author_id TEXT, cct_created TEXT, {$historyColumns})");
    $pdo->exec('CREATE TABLE wp_jet_cct_historial_del_inmueble (_ID INTEGER PRIMARY KEY, fecha INTEGER, id_inmueble TEXT, id_empleado TEXT, funcionario TEXT, tipo_reporte TEXT, observacion TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY, cct_status TEXT, cct_author_id INTEGER, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_propietarios (_ID INTEGER PRIMARY KEY, id_propietario TEXT, nombre TEXT, correo TEXT)');
    $this->db = new Database($pdo);

    // Ana (consultora) tiene 3 Proppit (uno lo ocupa el inmueble 14), 1 Gold y 5 Mercado Libre (ya no se usa). Dani activa
    // los destacados.
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '700', 'id_cargo' => '9', 'nombre' => 'Ana Consultora', 'correo' => 'ana@x.test', 'celular' => '3009998877', 'activo' => 'Si', 'proppit_promocionados' => 3, 'finca_raiz_gold' => 1, 'mercado_libre_destacados' => 5]);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '600', 'id_cargo' => '6', 'nombre' => 'Dani Promoción', 'correo' => 'dani@x.test', 'activo' => 'Si', 'finca_raiz_black' => 0]);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '900', 'id_cargo' => '4', 'nombre' => 'Encargada Destacados', 'correo' => 'destacados@x.test', 'celular' => '3001112233', 'activo' => 'Si']);
    $day = 86400;
    $properties = [
      // codigo, estado, de quién, estrato, arriendo, m², días publicado, foto, oportunidad
      ['10', 'Publico', '700', '3', 1000000, 50, 400, 'f', 'Si'],   // barato y oportunidad
      ['11', 'Publico', '700', '6', 9000000, 100, 300, 'f', ''],    // el de mayor valor: Gold
      ['12', 'Publico', '700', '3', 2000000, 50, 20, 'f', ''],      // nuevo y caro por m²
      ['13', 'Publico', '700', '3', 1500000, 50, 200, '', ''],      // sin foto: no
      ['14', 'Publico', '700', '3', 1500000, 50, 200, 'f', ''],     // ya destacado en Proppit: no
      ['15', 'Publico', '700', '3', 1500000, 50, 200, 'f', ''],     // con solicitud pendiente: no
      ['16', 'Publico', '700', '3', 1500000, 50, 200, 'f', ''],     // liberado hace 5 días: no
      ['17', 'Publico', '800', '3', 1500000, 50, 900, 'f', 'Si'],   // de otro consultor/a: no
      ['18', 'Arrendado', '700', '3', 1500000, 50, 200, 'f', ''],   // arrendado, con solicitud pendiente
    ];
    foreach ($properties as $index => [$code, $state, $owner, $stratum, $rent, $area, $days, $photo, $opportunity]) {
      $this->db->insert('wp_jet_cct_inmuebles', ['_ID' => $index + 1, 'codigo' => $code, 'estado' => $state, 'id_funcionario' => $owner, 'tipo_inmueble' => 'Apartamento', 'tipo_negocio' => 'Arriendo', 'barrio' => 'Manga', 'ciudad' => 'Cartagena', 'estrato' => $stratum, 'precio_arriendo' => (string) $rent, 'area_privada' => (string) $area, 'fecha_publicacion' => self::NOW - $days * $day, 'foto_portada' => $photo, 'oportunidad' => $opportunity, 'proppit_promocionado' => $code === '14' ? 'Si' : 'No']);
    }
    $this->db->insert('wp_skc_destacado_solicitudes', ['codigo_inmueble' => '15', 'portal' => 'finca_raiz_silver', 'estado' => 'pendiente', 'solicitado_por_id' => '800', 'solicitado_por_nombre' => 'Otro', 'requested_at' => '2026-12-01 10:00:00']);
    $this->db->insert('wp_skc_destacado_solicitudes', ['codigo_inmueble' => '18', 'portal' => 'proppit_promocionados', 'estado' => 'pendiente', 'solicitado_por_id' => '700', 'solicitado_por_nombre' => 'Ana Consultora', 'requested_at' => '2026-11-10 10:00:00']);
    $this->db->update('wp_jet_cct_inmuebles', ['marcado_destacado' => 'Si'], ['codigo' => '18']);
    $this->db->insert('wp_jet_cct_historial_del_inmueble', ['fecha' => self::NOW - 5 * $day, 'id_inmueble' => '16', 'tipo_reporte' => 'Destacado', 'observacion' => 'Se liberó el cupo de destacado de Proppit.']);
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion' => 'control_servicios_comerciales_config', 'valor' => (string) json_encode(['settings' => [CommercialInternalNotifications::SETTING => [CommercialHighlightsAgent::EVENT => ['900'], 'destacado_solicitado' => ['900']]]])]);
  }

  private function settings(): Settings
  {
    return new Settings($this->db, true, 'control_servicios_comerciales_config');
  }

  private function highlights(): CommercialHighlights
  {
    return new CommercialHighlights($this->db, $this->settings(), function (array $to, string $subject, string $html, array $options = []): void {
      $this->sent[] = ['to' => $to, 'subject' => $subject, 'html' => $html, 'options' => $options];
    }, static function (): void {
    });
  }

  private function agent(?\Closure $chat = null): CommercialHighlightsAgent
  {
    return new CommercialHighlightsAgent($this->db, $this->highlights(), $chat, static fn(string $cargo): bool => $cargo === '6', $this->settings(), function (array $to, string $subject, string $html, array $options = []): void {
      $this->sent[] = ['to' => $to, 'subject' => $subject, 'html' => $html, 'options' => $options];
    }, function (string $phone, string $template, array $components): void {
      $this->whatsapps[] = ['phone' => $phone, 'template' => $template, 'components' => $components];
    }, self::NOW);
  }

  public function testRequestsOfPropertiesNoLongerPublicDoNotTakeQuotaAndAreCancelled(): void
  {
    // Aunque siga pendiente, la del inmueble arrendado ya no ocupa el cupo de Ana ni sale en Por activar.
    $proppit = $this->highlights()->quotas('700')['proppit_promocionados'];
    self::assertSame([0, 2], [$proppit['pending'], $proppit['available']]);
    self::assertSame(1, (new CommercialHighlightsAdmin($this->db))->counts()['pendientes'], 'Solo la del inmueble 15, que sigue público.');

    $preview = $this->highlights()->cancelNonPublic(true);
    self::assertSame(['18', 'Proppit · Superdestacado', 'Arrendado', '700'], [$preview[0]['codigo'], $preview[0]['label'], $preview[0]['estado_inmueble'], $preview[0]['solicitado_por_id']]);
    self::assertSame('pendiente', $this->db->getVar("SELECT estado FROM wp_skc_destacado_solicitudes WHERE codigo_inmueble = '18'"), 'La vista previa no cambia nada.');

    self::assertCount(1, $this->highlights()->cancelNonPublic());
    $row = $this->db->getRow("SELECT * FROM wp_skc_destacado_solicitudes WHERE codigo_inmueble = '18'");
    self::assertSame([CommercialHighlights::CANCELLED, 'Sistema'], [$row['estado'], $row['completado_por_nombre']], 'Queda cancelada, no se borra.');
    self::assertSame('No', $this->db->getVar("SELECT marcado_destacado FROM wp_jet_cct_inmuebles WHERE codigo = '18'"));
    self::assertStringContainsString('porque el inmueble pasó a Arrendado', (string) $this->db->getVar("SELECT observacion FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble = '18'"));
    self::assertSame([], $this->highlights()->cancelNonPublic(), 'La segunda vez no hay nada.');
    self::assertSame('pendiente', $this->db->getVar("SELECT estado FROM wp_skc_destacado_solicitudes WHERE codigo_inmueble = '15'"), 'La del inmueble público sigue.');
  }

  public function testARepeatedPropertyCodeCountsOnce(): void
  {
    // En producción hay códigos repetidos en wp_jet_cct_inmuebles: la solicitud y el destacado cuentan una sola vez.
    $this->db->insert('wp_jet_cct_inmuebles', ['_ID' => 50, 'codigo' => '15', 'estado' => 'Publico', 'id_funcionario' => '700']);
    $this->db->insert('wp_jet_cct_inmuebles', ['_ID' => 51, 'codigo' => '14', 'estado' => 'Publico', 'id_funcionario' => '700', 'proppit_promocionado' => 'Si']);
    $this->db->insert('wp_skc_destacado_solicitudes', ['codigo_inmueble' => '10', 'portal' => 'finca_raiz_gold', 'estado' => 'pendiente', 'solicitado_por_id' => '700', 'requested_at' => '2026-12-01 10:00:00']);
    $this->db->insert('wp_jet_cct_inmuebles', ['_ID' => 52, 'codigo' => '10', 'estado' => 'Publico', 'id_funcionario' => '700']);
    $quotas = $this->highlights()->quotas('700');
    self::assertSame([1, 0], [$quotas['finca_raiz_gold']['pending'], $quotas['finca_raiz_gold']['available']]);
    self::assertSame([1, 2], [$quotas['proppit_promocionados']['used'], $quotas['proppit_promocionados']['available']]);
    $admin = new CommercialHighlightsAdmin($this->db);
    self::assertSame(2, $admin->counts()['pendientes'], 'Por activar no repite la solicitud del inmueble 15.');
    $ana = array_column($admin->quotaBoard(['q' => ''])['employees'], null, 'id_empleado')['700'];
    self::assertSame([1, 1], [$ana['portals']['finca_raiz_gold']['pending'], $ana['portals']['proppit_promocionados']['used']], 'Cupos por persona cuenta igual.');
  }

  public function testWhoActivatesCanHighlightDirectlyWithTheirQuota(): void
  {
    $this->db->update('wp_jet_cct_funcionarios', ['finca_raiz_black' => 3], ['id_empleado' => '600']);
    $this->db->update('wp_jet_cct_inmuebles', ['id_funcionario' => '600'], ['codigo' => '11']);
    $message = $this->highlights()->highlightNow('11', 'finca_raiz_black', 'Ubicacion', false, true, '600', 'Dani Promoción');
    self::assertStringContainsString('quedó destacado en Finca Raíz · Destacado Black con el cupo de Dani Promoción', $message);
    self::assertSame('Si', $this->db->getVar("SELECT finca_raiz_black FROM wp_jet_cct_inmuebles WHERE codigo = '11'"));
    self::assertSame(['destacado', '600', '600'], array_values($this->db->getRow("SELECT estado, solicitado_por_id, completado_por_id FROM wp_skc_destacado_solicitudes WHERE codigo_inmueble = '11'")));
    self::assertSame(['used' => 1, 'pending' => 0, 'available' => 2], array_intersect_key($this->highlights()->quotas('600')['finca_raiz_black'], array_flip(['used', 'pending', 'available'])));
    self::assertSame([], array_filter($this->sent, static fn(array $mail): bool => str_starts_with($mail['subject'], 'Destacar el inmueble')), 'No se avisa una solicitud que nadie tiene que activar.');
  }

  public function testTheAgentPlansOwnPropertiesForFreeQuotasOnly(): void
  {
    $plan = $this->agent()->plan(false);
    $byId = array_column($plan, null, 'id');
    self::assertArrayNotHasKey('600', $byId, 'Sin cupos no sale.');

    $ana = $byId['700'];
    self::assertSame(['proppit_promocionados' => 2, 'finca_raiz_gold' => 1], $ana['slots'], 'Mercado Libre ya no se usa.');
    $picks = array_column($ana['picks'], 'portal', 'codigo');
    self::assertSame('finca_raiz_gold', $picks['11'] ?? null, 'Gold toma el de mayor valor.');
    $codes = array_map('strval', array_column($ana['picks'], 'codigo'));
    sort($codes);
    self::assertSame(['10', '11', '12'], $codes, 'Solo sus inmuebles públicos, con foto, sin destacar, sin pedir y sin movimiento reciente.');
    $first = array_values(array_filter($ana['picks'], static fn(array $pick): bool => $pick['codigo'] === '10'))[0];
    self::assertSame(['proppit_promocionados', 'Oportunidad', true, 'orden'], [$first['portal'], $first['razon'], $first['oportunidad'], $first['fuente']]);
    self::assertStringContainsString('Publicado hace 400 días, nunca destacado', $first['por_que']);
  }

  public function testTheQuotasOfWhoActivatesGoToTheBestPropertiesOfTheWholeTeam(): void
  {
    $this->db->update('wp_jet_cct_funcionarios', ['finca_raiz_black' => 2], ['id_empleado' => '600']);
    $this->db->update('wp_jet_cct_inmuebles', ['estrato' => '6'], ['codigo' => '17']);
    $plan = $this->agent()->plan(false);
    self::assertSame(['600', '700'], array_column($plan, 'id'), 'Los Black van primero.');
    $black = array_column($plan[0]['picks'], 'codigo');
    sort($black);
    self::assertSame(['11', '17'], $black, 'Los de mayor valor de todo el equipo, también de otro consultor/a.');
    self::assertSame(['finca_raiz_black'], array_values(array_unique(array_column($plan[0]['picks'], 'portal'))));
    self::assertSame([], array_intersect($black, array_column($plan[1]['picks'], 'codigo')), 'Un inmueble no va a dos portales en la misma corrida.');
    self::assertSame('600', $this->agent()->start()['people'][0]['id'], 'El botón del panel también los llena.');
  }

  public function testTheAiChoosesAndOnlyValidChoicesAreKept(): void
  {
    $asked = [];
    $chat = static function (array $messages) use (&$asked): string {
      $asked = $messages;
      return 'Listo: {"elegidos":[{"codigo":"12","portal":"proppit_promocionados","razon":"Fotos","por_que":"Recién publicado, buenas fotos."},'
        . '{"codigo":"17","portal":"proppit_promocionados","razon":"Precio","por_que":"No es suyo."},'
        . '{"codigo":"10","portal":"mercado_libre_destacados","razon":"Precio","por_que":"Portal sin uso."},'
        . '{"codigo":"12","portal":"finca_raiz_gold","razon":"Precio","por_que":"Repetido."}]}';
    };
    $ana = array_column($this->agent($chat)->plan(), null, 'id')['700'];
    self::assertSame('ok', $ana['ai']);
    self::assertStringContainsString('"cupos":2', $asked[1]['content']);
    self::assertStringNotContainsString('"17"', $asked[1]['content'], 'La IA solo ve los inmuebles de la persona.');
    $ai = array_values(array_filter($ana['picks'], static fn(array $pick): bool => $pick['fuente'] === 'ia'));
    self::assertSame([['12', 'proppit_promocionados', 'Fotos', 'Recién publicado, buenas fotos.']], array_map(static fn(array $pick): array => [$pick['codigo'], $pick['portal'], $pick['razon'], $pick['por_que']], $ai));
    self::assertCount(3, $ana['picks'], 'Lo que la IA no llenó se completa con el orden calculado.');

    $broken = array_column($this->agent(static fn(): string => 'no sé')->plan(), null, 'id')['700'];
    self::assertStringContainsString('La IA no respondió', $broken['ai']);
    self::assertCount(3, $broken['picks']);
  }

  public function testApplyingCreatesTheRequestsAndSendsOneSummaryPerPerson(): void
  {
    $result = $this->agent()->run(true, false);
    self::assertCount(1, $result['cancelled']);
    $requests = $this->db->getResults("SELECT codigo_inmueble, portal, solicitado_por_id FROM wp_skc_destacado_solicitudes WHERE estado = 'pendiente' AND solicitado_por_id = '700' ORDER BY codigo_inmueble");
    self::assertSame(['10', '11', '12'], array_column($requests, 'codigo_inmueble'));
    self::assertSame(0, $this->highlights()->quotas('700')['proppit_promocionados']['available']);
    self::assertStringContainsString('La pidió el agente de destacados con un cupo libre: Publicado hace 400 días', (string) $this->db->getVar("SELECT observacion FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble = '10'"));

    self::assertCount(2, $this->sent, 'El resumen de Ana, sin un aviso por solicitud, y el recordatorio de lo que falta por activar.');
    self::assertSame(['destacados@x.test'], $this->sent[1]['to'], 'El recordatorio va a quien activa.');
    self::assertStringStartsWith('Destacados por activar: 4 (Finca Raíz, antes del ', $this->sent[1]['subject']);
    self::assertStringContainsString('Asciende tu anuncio', $this->sent[1]['html'], 'Dice cómo se llama en el portal.');
    self::assertSame(['ana@x.test', 'destacados@x.test'], $this->sent[0]['to'], 'Ana como destinataria y el encargado en copia.');
    self::assertSame('Destacados pedidos con tus cupos libres: 3', $this->sent[0]['subject']);
    self::assertStringContainsString('Se cancelaron solas 1 solicitud', $this->sent[0]['html']);
    self::assertStringContainsString('#18 en Proppit · Superdestacado (Arrendado)', $this->sent[0]['html']);
    self::assertStringContainsString('Construimos confianza, protegemos su patrimonio.', $this->sent[0]['html']);

    self::assertArrayNotHasKey('700', array_column($this->agent()->plan(false), null, 'id'), 'Con los cupos llenos no vuelve a pedir.');
  }

  public function testPolicyTellsWhetherACargoActivatesHighlights(): void
  {
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    $settings->set('commercial_permissions', ['9' => ['views' => ['inmuebles'], 'actions' => ['destacados_gestionar']], '6' => ['views' => ['promocion'], 'actions' => ['destacados_administrar']]], 0);
    $policy = new CommercialAccessPolicy($settings, $this->db, ['11']);
    self::assertTrue($policy->cargoCanAct('6', 'destacados_administrar'));
    self::assertFalse($policy->cargoCanAct('9', 'destacados_administrar'));
    self::assertTrue($policy->cargoCanAct('11', 'destacados_administrar'), 'Los cargos con acceso total tienen todo.');
    self::assertFalse($policy->cargoCanAct('20', 'destacados_administrar'), 'Sin configuración, las acciones opcionales no van.');
    self::assertContains(CommercialHighlightsAgent::EVENT, CommercialInternalNotifications::events());
  }

  public function testOwnerAndCopiesGetAWhatsAppWithTheirOwnLink(): void
  {
    $this->agent()->run(true, false);
    self::assertCount(2, $this->whatsapps, 'Ana (dueña de los cupos) y la encargada marcada.');
    [$owner, $copy] = $this->whatsapps;
    self::assertSame(['+573009998877', CommercialHighlightsAgent::TEMPLATE], [$owner['phone'], $owner['template']]);
    $values = array_column($owner['components'][0]['parameters'], 'text');
    self::assertSame(['Ana', 'Ana Consultora', '3'], array_slice($values, 0, 3));
    self::assertMatchesRegularExpression('/^#\d+ (Proppit · Superdestacado|Finca Raíz · Destacado Gold), #\d+ (Proppit · Superdestacado|Finca Raíz · Destacado Gold), #\d+ (Proppit · Superdestacado|Finca Raíz · Destacado Gold)$/', $values[3]);
    self::assertSame(['destination' => CommercialHighlightsAgent::OWNER_DESTINATION, 'employee' => '700'], StaffPanelLink::verify($owner['components'][1]['parameters'][0]['text']));
    self::assertSame('+573001112233', $copy['phone']);
    self::assertSame('Encargada', $copy['components'][0]['parameters'][0]['text']);
    self::assertSame(['destination' => CommercialHighlightsAgent::COPY_DESTINATION, 'employee' => '900'], StaffPanelLink::verify($copy['components'][1]['parameters'][0]['text']));
    self::assertSame(['tab' => 'inmuebles', 'property_subtab' => 'mis_solicitudes'], StaffPanelLink::DESTINATIONS[CommercialHighlightsAgent::OWNER_DESTINATION]);
    $twelve = array_map(static fn(int $n): array => ['codigo' => (string) $n, 'portal_label' => 'Proppit'], range(1, 12));
    self::assertSame('#1 Proppit, #2 Proppit, #3 Proppit, #4 Proppit, #5 Proppit, #6 Proppit, #7 Proppit, #8 Proppit y 4 más', CommercialHighlightsAgent::listLine($twelve));
  }

  public function testThePanelButtonRunsPersonByPerson(): void
  {
    $start = $this->agent()->start();
    self::assertCount(1, $start['cancelled'], 'Primero cancela lo que ya no está público.');
    self::assertSame([['id' => '700', 'nombre' => 'Ana Consultora', 'slots' => ['proppit_promocionados' => 2, 'finca_raiz_gold' => 1]]], $start['people'], 'Sin Dani, que no tiene cupos.');
    self::assertSame('Solicitudes de destacado canceladas: 1', $this->sent[0]['subject'], 'A Ana le llega la cancelación.');
    self::assertSame([], $this->whatsapps, 'La cancelación sola no va por WhatsApp.');

    $ana = $this->agent()->runPerson('700');
    self::assertNotNull($ana);
    self::assertCount(3, array_filter($ana['picks'], static fn(array $pick): bool => (int) ($pick['request_id'] ?? 0) > 0));
    self::assertSame('Destacados pedidos con tus cupos libres: 3', $this->sent[1]['subject']);
    self::assertCount(2, $this->whatsapps);
    self::assertNull($this->agent()->runPerson('999'), 'Solo personas con cupos de destacados.');
    self::assertSame('No tiene cupos libres.', $this->agent()->runPerson('700')['skipped'] ?? '');
  }

  public function testTheButtonShowsOnlyToWhoActivatesHighlights(): void
  {
    $admin = new CommercialHighlightsAdmin($this->db);
    $filters = CommercialHighlightsAdmin::filters([]);
    $context = ['filters' => $filters, 'counts' => $admin->counts(), 'employees' => [], 'data' => $admin->pending($filters), 'error' => '', 'can_admin' => true];
    self::assertStringContainsString('data-highlight-agent-run', HighlightsAdminView::render($context, '/public'));
    self::assertStringNotContainsString('data-highlight-agent-run', HighlightsAdminView::render(['can_admin' => false] + $context, '/public'));
    $router = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Api/CommercialActionRouter.php');
    self::assertStringContainsString("'commercial_highlight_agent_person' => 'highlightAgentPerson'", $router);
    $controller = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/CommercialApiController.php');
    foreach (['highlightAgentStart', 'highlightAgentPerson'] as $method) {
      $body = substr($controller, (int) strpos($controller, 'public function ' . $method), 400);
      self::assertStringContainsString('$this->authorizeHighlightAdmin();', $body, $method . ' valida el permiso en el servidor.');
    }
  }
}