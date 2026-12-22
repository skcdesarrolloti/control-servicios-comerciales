<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialHighlights;
use SCM\Commercial\CommercialHighlightPeriod;
use SCM\Commercial\CommercialHighlightsAdmin;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\StaffPanelLink;
use SCM\Views\Promotion\HighlightsAdminView;

/** Destacados: cupos, solicitar, cancelar y liberar (CommercialHighlights), con la misma cuenta que portales-sucasa. */
final class CommercialHighlightsTest extends TestCase
{
  private Database $db;
  /** @var list<array{to:list<string>,subject:string,html:string}> */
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
    $pdo->exec("CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY, codigo TEXT, estado TEXT, id_funcionario TEXT, funcionario TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, direccion TEXT, barrio TEXT, ciudad TEXT, estrato TEXT, destacado TEXT, marcado_destacado TEXT, fecha_destacado INTEGER, promocion_premium TEXT, oportunidad TEXT, negociable TEXT, propietario TEXT, id_propietario TEXT, {$portalColumns})");
    $pdo->exec("CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, id_cargo TEXT, rol TEXT, gestion TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT, {$quotaColumns})");
    $pdo->exec('CREATE TABLE wp_skc_destacado_solicitudes (id INTEGER PRIMARY KEY AUTOINCREMENT, codigo_inmueble TEXT, inmueble_id INTEGER, portal TEXT, razon TEXT, oportunidad TEXT, negociable TEXT, estado TEXT, solicitado_por_id TEXT, solicitado_por_nombre TEXT, quota_consumida TEXT, requested_at TEXT, completado_por_id TEXT, completado_por_nombre TEXT, completed_at TEXT)');
    $pdo->exec("CREATE TABLE wp_jet_cct_inmuebles_destacados (_ID INTEGER PRIMARY KEY, fecha INTEGER, id_inmueble TEXT, id_empleado TEXT, empleado TEXT, observacion_destacado TEXT, veces_destacado TEXT, oportunidad TEXT, negociable TEXT, cct_author_id TEXT, cct_created TEXT, {$historyColumns})");
    $pdo->exec('CREATE TABLE wp_jet_cct_historial_del_inmueble (_ID INTEGER PRIMARY KEY, fecha INTEGER, id_inmueble TEXT, id_empleado TEXT, funcionario TEXT, tipo_reporte TEXT, observacion TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY, cct_status TEXT, cct_author_id INTEGER, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_propietarios (_ID INTEGER PRIMARY KEY, id_propietario TEXT, nombre TEXT, correo TEXT)');
    $pdo->exec('CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT)');
    $pdo->exec('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_reportes_comerciales (_ID INTEGER PRIMARY KEY, cct_status TEXT, id_inmueble TEXT, fecha INTEGER, tipo_reporte TEXT, observacion TEXT, valor INTEGER, funcionario TEXT, id_empleado TEXT, cct_author_id TEXT, cct_created TEXT)');
    $this->db = new Database($pdo);

    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '700', 'id_cargo' => '11', 'rol' => 'Consultor', 'nombre' => 'Ana Consultora', 'correo' => 'ana@x.test', 'celular' => '3009998877', 'activo' => 'Si', 'finca_raiz_gold' => 3, 'proppit_promocionados' => 1]);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '800', 'id_cargo' => '13', 'rol' => 'Consultor', 'nombre' => 'Luis Consultor', 'correo' => 'luis@x.test', 'activo' => 'Si', 'finca_raiz_gold' => 2]);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '900', 'id_cargo' => '4', 'nombre' => 'Encargada Destacados', 'correo' => 'destacados@x.test', 'celular' => '3001112233', 'activo' => 'Si']);
    foreach ([['1', 'Publico', '700', 'Si'], ['2', 'Publico', '800', 'Si'], ['3', 'Publico', '800', 'No'], ['4', 'Arrendado', '700', 'No'], ['5', 'Publico', '700', 'No']] as [$code, $state, $owner, $gold]) {
      $this->db->insert('wp_jet_cct_inmuebles', ['_ID' => (int) $code, 'codigo' => $code, 'estado' => $state, 'id_funcionario' => $owner, 'finca_raiz_gold' => $gold, 'destacado' => $gold, 'tipo_inmueble' => 'Apartamento', 'barrio' => 'Cabecera', 'ciudad' => 'Bucaramanga']);
    }
    // El inmueble 2 es de Luis, pero su cupo Gold lo pidió Ana: es de Ana (como en portales-sucasa).
    $this->db->insert('wp_jet_cct_inmuebles_destacados', ['fecha' => time(), 'id_inmueble' => '1', 'id_empleado' => '700', 'empleado' => 'Ana Consultora', 'finca_raiz_gold' => 'Si']);
    $this->db->insert('wp_jet_cct_inmuebles_destacados', ['fecha' => time(), 'id_inmueble' => '2', 'id_empleado' => '700', 'empleado' => 'Ana Consultora', 'veces_destacado' => '1', 'observacion_destacado' => 'Precio', 'finca_raiz_gold' => 'Si']);
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion' => 'control_servicios_comerciales_config', 'valor' => (string) json_encode(['settings' => [CommercialInternalNotifications::SETTING => ['destacado_solicitado' => ['900'], 'destacado_liberado' => ['900']]]])]);
  }

  private function highlights(): CommercialHighlights
  {
    $settings = new Settings($this->db, true, 'control_servicios_comerciales_config');
    return new CommercialHighlights($this->db, $settings, function (array $to, string $subject, string $html): void {
      $this->sent[] = ['to' => $to, 'subject' => $subject, 'html' => $html];
    }, function (string $phone, string $template, array $components): void {
      $this->whatsapps[] = ['phone' => $phone, 'template' => $template, 'components' => $components];
    });
  }

  public function testQuotasCountWhoseQuotaEachHighlightIs(): void
  {
    $this->db->insert('wp_skc_destacado_solicitudes', ['codigo_inmueble' => '5', 'portal' => 'finca_raiz_gold', 'estado' => 'pendiente', 'solicitado_por_id' => '700']);
    $ana = $this->highlights()->quotas('700')['finca_raiz_gold'];
    // Usados este mes del plan: el 1 y el 2 (los dos los pidió ella). Pendiente: el 5. Le queda 0 de 3.
    self::assertSame(['assigned' => 3, 'used' => 2, 'pending' => 1, 'available' => 0], array_intersect_key($ana, array_flip(['assigned', 'used', 'pending', 'available'])));
    $luis = $this->highlights()->quotas('800')['finca_raiz_gold'];
    self::assertSame(0, $luis['used'], 'El cupo del inmueble 2 no se le descuenta a Luis aunque sea su consultor.');
    self::assertSame(2, $luis['available']);
    self::assertSame(['assigned' => 4, 'in_use' => 3, 'available' => 1], CommercialHighlights::totals($this->highlights()->quotas('700')));
  }

  public function testTheGeneralLimitCapsWhatIsLeft(): void
  {
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion' => 'finca_raiz_gold', 'valor' => '2']);
    $luis = $this->highlights()->quotas('800')['finca_raiz_gold'];
    self::assertSame(2, $luis['portal_in_use']);
    self::assertSame(0, $luis['available'], 'Luis tiene 2 libres, pero el portal ya llegó a 2 de 2.');
    $this->expectExceptionMessage('Finca Raíz · Destacado Gold llegó a su límite general: 2 de 2 cupos en uso.');
    $this->highlights()->request('3', 'finca_raiz_gold', 'Precio', false, false, '800', 'Luis Consultor');
  }

  public function testRequestIsValidatedOnTheServer(): void
  {
    $cases = [
      ['4', 'finca_raiz_gold', 'Precio', '700', 'Solo se puede destacar un inmueble público.'],
      ['5', 'finca_raiz_gold', 'Otra', '700', 'Elige la razón del destacado.'],
      ['5', 'portal_x', 'Precio', '700', 'Elige un portal válido.'],
      ['1', 'finca_raiz_gold', 'Precio', '700', 'El inmueble ya está destacado en Finca Raíz · Destacado Gold.'],
      ['5', 'mercado_libre_destacados', 'Precio', '700', 'No tienes cupos asignados en Mercado Libre.'],
      ['5', 'finca_raiz_gold', 'Precio', '', 'No se pudo identificar tu usuario de funcionario para descontar el cupo.'],
    ];
    foreach ($cases as [$code, $portal, $reason, $employee, $message]) {
      try {
        $this->highlights()->request($code, $portal, $reason, false, false, $employee, 'Ana Consultora');
        self::fail('Debía rechazar: ' . $message);
      } catch (\InvalidArgumentException $error) {
        self::assertSame($message, $error->getMessage());
      }
    }
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_skc_destacado_solicitudes'));
  }

  public function testRequestSavesTracesAndNotifiesTheManager(): void
  {
    $result = $this->highlights()->request('5', 'finca_raiz_gold', 'Ubicacion', true, false, '700', 'Ana Consultora');
    self::assertStringContainsString('Finca Raíz · Destacado Gold', $result['message']);
    $request = $this->db->getRow('SELECT * FROM wp_skc_destacado_solicitudes');
    self::assertSame(['5', 'finca_raiz_gold', 'Ubicacion', 'Si', 'No', 'pendiente', '700'], [$request['codigo_inmueble'], $request['portal'], $request['razon'], $request['oportunidad'], $request['negociable'], $request['estado'], $request['solicitado_por_id']]);
    self::assertSame('Si', $this->db->getVar("SELECT marcado_destacado FROM wp_jet_cct_inmuebles WHERE codigo = '5'"));
    $history = $this->db->getRow('SELECT * FROM wp_jet_cct_historial_del_inmueble');
    self::assertSame(['5', 'Destacado', '700'], [$history['id_inmueble'], $history['tipo_reporte'], $history['cct_author_id']]);
    self::assertStringContainsString('Razón: Ubicación', $history['observacion']);

    self::assertCount(1, $this->sent, 'Un solo correo.');
    self::assertSame(['destacados@x.test'], $this->sent[0]['to']);
    self::assertSame('Destacar el inmueble #5 en Finca Raíz · Destacado Gold', $this->sent[0]['subject']);
    self::assertStringContainsString('Construimos confianza, protegemos su patrimonio.', $this->sent[0]['html']);

    // WhatsApp al encargado (marcado en el aviso), con el contacto de quien lo pidió en una sola variable.
    self::assertCount(1, $this->whatsapps);
    self::assertSame(['+573001112233', CommercialHighlights::TEMPLATE_REQUESTED], [$this->whatsapps[0]['phone'], $this->whatsapps[0]['template']]);
    self::assertSame(
      ['Encargada', '5', 'Apartamento en Cabecera', 'Finca Raíz · Destacado Gold', 'Ubicación · Oportunidad: Sí · Negociable: No', 'Ana Consultora · Correo: ana@x.test · Celular: 3009998877'],
      array_column($this->whatsapps[0]['components'][0]['parameters'], 'text')
    );
    // Botón dinámico: el enlace firmado de la persona, que inicia su sesión y abre Por activar.
    $button = $this->whatsapps[0]['components'][1];
    self::assertSame(['button', 'url', '0'], [$button['type'], $button['sub_type'], $button['index']]);
    self::assertSame(['destination' => 'destacados_pendientes', 'employee' => '900'], StaffPanelLink::verify($button['parameters'][0]['text']));
    self::assertStringContainsString('https://panel.test/public/index.php?tab=destacados_portales&amp;dp_tab=pendientes', $this->sent[0]['html'], 'El correo lleva a Promoción › Destacados en portales.');

    $this->expectExceptionMessage('El inmueble ya tiene una solicitud pendiente en Finca Raíz · Destacado Gold.');
    $this->highlights()->request('5', 'finca_raiz_gold', 'Precio', false, false, '800', 'Luis Consultor');
  }

  public function testOnlyTheRequesterCancelsAndTheMarkIsCleared(): void
  {
    $this->highlights()->request('5', 'proppit_promocionados', 'Fotos', false, false, '700', 'Ana Consultora');
    $id = (int) $this->db->getVar('SELECT id FROM wp_skc_destacado_solicitudes');
    try {
      $this->highlights()->cancel($id, '800', 'Luis Consultor');
      self::fail('Luis no puede cancelar la solicitud de Ana.');
    } catch (\InvalidArgumentException $error) {
      self::assertSame('Solo puedes cancelar tus solicitudes.', $error->getMessage());
    }
    self::assertSame('Solicitud de Proppit · Superdestacado cancelada.', $this->highlights()->cancel($id, '700', 'Ana Consultora'));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_skc_destacado_solicitudes'));
    self::assertSame('No', $this->db->getVar("SELECT marcado_destacado FROM wp_jet_cct_inmuebles WHERE codigo = '5'"));
    self::assertSame(1, $this->highlights()->quotas('700')['proppit_promocionados']['available'], 'El cupo vuelve a quedar libre.');
  }

  public function testReleaseFreesTheQuotaAndTellsWhoHadIt(): void
  {
    $message = $this->highlights()->release('2', 'finca_raiz_gold', '800', 'Luis Consultor');
    self::assertSame('Destacado de Finca Raíz · Destacado Gold liberado en el inmueble #2. El cupo ya se gastó al activarlo y vuelve cuando se renueve el plan: Finca Raíz · Destacado Gold (' . CommercialHighlightPeriod::day((int) CommercialHighlightPeriod::renewal('finca_raiz_gold', time())) . ').', $message);
    $property = $this->db->getRow("SELECT * FROM wp_jet_cct_inmuebles WHERE codigo = '2'");
    self::assertSame(['No', 'No', 'No'], [$property['finca_raiz_gold'], $property['destacado'], $property['marcado_destacado']]);
    self::assertSame(2, $this->highlights()->quotas('700')['finca_raiz_gold']['used'], 'En Finca Raíz el cupo se gasta al activar: liberar no lo devuelve.');
    self::assertStringContainsString('Se liberó el cupo de destacado de Finca Raíz · Destacado Gold', (string) $this->db->getVar('SELECT observacion FROM wp_jet_cct_historial_del_inmueble'));
    self::assertCount(1, $this->sent);
    self::assertSame(['ana@x.test', 'destacados@x.test'], $this->sent[0]['to'], 'Quien tenía el cupo y el encargado, en un solo correo.');
    // WhatsApp a quien tenía el cupo (siempre) y al encargado marcado, con el contacto de quien lo liberó.
    self::assertSame(['+573009998877', '+573001112233'], array_column($this->whatsapps, 'phone'));
    self::assertSame([CommercialHighlights::TEMPLATE_RELEASED], array_values(array_unique(array_column($this->whatsapps, 'template'))));
    self::assertSame(['Ana', '2', 'Apartamento en Cabecera', 'Finca Raíz · Destacado Gold', 'Luis Consultor · Correo: luis@x.test'], array_column($this->whatsapps[0]['components'][0]['parameters'], 'text'));

    $this->expectExceptionMessage('El inmueble no está destacado en Finca Raíz · Destacado Gold.');
    $this->highlights()->release('2', 'finca_raiz_gold', '800', 'Luis Consultor');
  }

  public function testReleasingProppitKeepsTheQuotaUntilItIsRemovedInThePortal(): void
  {
    $this->db->update('wp_jet_cct_inmuebles', ['proppit_promocionado' => 'Si'], ['codigo' => '5']);
    self::assertSame(0, $this->highlights()->quotas('700')['proppit_promocionados']['available']);
    $message = $this->highlights()->release('5', 'proppit_promocionados', '800', 'Luis Consultor');
    self::assertStringContainsString('vuelve cuando se quite allá', $message);
    $quota = $this->highlights()->quotas('700')['proppit_promocionados'];
    self::assertSame([1, 0], [$quota['used'], $quota['available']], 'Allá sigue destacado: el cupo todavía no está libre.');
    $admin = new CommercialHighlightsAdmin($this->db, $this->highlights());
    [$row] = $admin->toRemove();
    self::assertSame(['5', '700', 'Ana Consultora', 'Lo liberó Luis Consultor'], [$row['codigo_inmueble'], $row['solicitado_por_id'], $row['solicitado_por_nombre'], $row['razon']]);
    self::assertSame(1, $admin->quotaBoard(CommercialHighlightsAdmin::filters(['dp_tab' => 'cupos']))['portals']['proppit_promocionados']['used'], 'El tablero cuenta igual.');
    try {
      $this->highlights()->request('5', 'proppit_promocionados', 'Precio', false, false, '700', 'Ana Consultora');
      self::fail('No se puede pedir otra vez mientras sigue allá.');
    } catch (\InvalidArgumentException $error) {
      self::assertStringContainsString('Por retirar', $error->getMessage());
    }
    // Dejarlo destacado lo devuelve a quien lo tenía.
    self::assertSame('El inmueble #5 sigue destacado en Proppit · Superdestacado.', $this->highlights()->confirmRemoved((int) $row['id'], true, '900', 'Encargada'));
    self::assertSame(['Si', []], [$this->db->getVar("SELECT proppit_promocionado FROM wp_jet_cct_inmuebles WHERE codigo = '5'"), $admin->toRemove()]);
    self::assertSame(1, $this->highlights()->quotas('700')['proppit_promocionados']['used']);
    // Quitado de verdad: ahora sí vuelve el cupo.
    $this->highlights()->release('5', 'proppit_promocionados', '700', 'Ana Consultora');
    $this->highlights()->confirmRemoved((int) $admin->toRemove()[0]['id'], false, '900', 'Encargada');
    self::assertSame(1, $this->highlights()->quotas('700')['proppit_promocionados']['available']);
    // Quien ya lo quitó allá lo libera en un solo paso.
    $this->db->update('wp_jet_cct_inmuebles', ['proppit_promocionado' => 'Si'], ['codigo' => '5']);
    self::assertSame('Destacado de Proppit · Superdestacado liberado en el inmueble #5.', $this->highlights()->release('5', 'proppit_promocionados', '900', 'Encargada', true));
    self::assertSame([], $admin->toRemove());
    $this->expectExceptionMessage('Ese inmueble ya no está por retirar.');
    $this->highlights()->confirmRemoved((int) $row['id'], false, '900', 'Encargada');
  }

  public function testNobodyCanAskForMoreThanThePortalReallyHas(): void
  {
    $this->db->pdo()->exec('CREATE TABLE portal_contracts (id INTEGER PRIMARY KEY, starts_on TEXT, ends_on TEXT, usage TEXT, usage_at TEXT, archived_at TEXT)');
    $usage = static fn(int $remaining): string => (string) json_encode([['product' => 'finca_raiz_gold', 'cycle' => 'month', 'quantity' => 28, 'remaining' => $remaining], ['product' => 'proppit_promocionados', 'cycle' => 'simultaneous', 'quantity' => 1, 'remaining' => 1]]);
    $this->db->insert('portal_contracts', ['usage' => $usage(1), 'usage_at' => gmdate('Y-m-d H:i:s', time() + 60)]);
    $quota = $this->highlights()->quotas('800')['finca_raiz_gold'];
    self::assertSame([2, 1, 1], [$quota['assigned'], $quota['available'], $quota['portal_free']], 'Luis tiene 2, pero en el portal queda 1.');
    $this->highlights()->request('3', 'finca_raiz_gold', 'Precio', false, false, '800', 'Luis Consultor');
    self::assertSame(0, $this->highlights()->portalFree()['finca_raiz_gold'], 'Lo pedido ya cuenta.');
    self::assertSame(1, $this->highlights()->portalFree()['proppit_promocionados']);
    $this->db->update('wp_jet_cct_inmuebles', ['proppit_promocionado' => 'Si'], ['codigo' => '1']);
    self::assertSame(0, $this->highlights()->portalFree()['proppit_promocionados']);
    $this->highlights()->release('1', 'proppit_promocionados', '700', 'Ana Consultora');
    self::assertSame(0, $this->highlights()->portalFree()['proppit_promocionados'], 'Liberado aquí, pero allá sigue.');
    // Un dato de antes de la renovación, o un contrato vencido, no limita.
    $this->db->update('portal_contracts', ['usage_at' => gmdate('Y-m-d H:i:s', (int) CommercialHighlightPeriod::start('finca_raiz_gold', time()) - 60)], ['id' => 1]);
    self::assertArrayNotHasKey('finca_raiz_gold', $this->highlights()->portalFree());
    $this->db->update('portal_contracts', ['usage_at' => gmdate('Y-m-d H:i:s', time() + 60)], ['id' => 1]);
    try {
      $this->highlights()->request('5', 'finca_raiz_gold', 'Precio', false, false, '700', 'Ana Consultora');
      self::fail('El portal no tiene más.');
    } catch (\InvalidArgumentException $error) {
      self::assertStringContainsString('no tiene cupos libres en el portal', $error->getMessage());
    }
    $this->db->update('portal_contracts', ['ends_on' => '2020-01-01'], ['id' => 1]);
    self::assertSame([], $this->highlights()->portalFree());
  }

  public function testReleasingAllKeepsTheRequestMarkWhilePending(): void
  {
    $this->db->update('wp_jet_cct_inmuebles', ['proppit_promocionado' => 'Si'], ['codigo' => '1']);
    $this->db->insert('wp_skc_destacado_solicitudes', ['codigo_inmueble' => '1', 'portal' => 'mercado_libre_destacados', 'estado' => 'pendiente', 'solicitado_por_id' => '700']);
    $this->highlights()->release('1', 'todos', '700', 'Ana Consultora');
    $property = $this->db->getRow("SELECT * FROM wp_jet_cct_inmuebles WHERE codigo = '1'");
    self::assertSame(['No', 'No', 'No', 'Si'], [$property['finca_raiz_gold'], $property['proppit_promocionado'], $property['destacado'], $property['marcado_destacado']]);
    self::assertSame(['destacados@x.test'], $this->sent[0]['to'], 'Nadie recibe aviso de lo que hace él mismo.');
    self::assertSame(['+573001112233'], array_column($this->whatsapps, 'phone'), 'Ni su propio WhatsApp.');
  }

  public function testOptionsTellThePopupWhatCanBeChosen(): void
  {
    $options = $this->highlights()->options('1', '700');
    self::assertTrue($options['publico']);
    $gold = array_values(array_filter($options['portals'], static fn(array $p): bool => $p['key'] === 'finca_raiz_gold'))[0];
    self::assertTrue($gold['active']);
    self::assertSame(['assigned' => 4, 'in_use' => 2, 'available' => 2], $options['totals']);
    self::assertSame(array_keys(CommercialHighlights::REASONS), array_column($options['reasons'], 'value'));
    self::assertFalse($this->highlights()->options('4', '700')['publico']);
  }
  public function testCompletingConsumesTheRequesterQuotaAndTellsThem(): void
  {
    $this->db->update('wp_jet_cct_inmuebles', ['id_propietario' => 'P1', 'propietario' => 'Marta Dueña'], ['_ID' => 5]);
    $this->db->insert('wp_jet_cct_propietarios', ['id_propietario' => 'P1', 'nombre' => 'Marta', 'correo' => 'marta@x.test']);
    $this->highlights()->request('5', 'finca_raiz_gold', 'Ubicacion', true, false, '700', 'Ana Consultora');
    $id = (int) $this->db->getVar('SELECT id FROM wp_skc_destacado_solicitudes');
    $this->sent = $this->whatsapps = [];

    $message = $this->highlights()->complete($id, '900', 'Encargada Destacados');
    self::assertSame('El inmueble #5 quedó destacado en Finca Raíz · Destacado Gold con el cupo de Ana Consultora.', $message);
    $property = $this->db->getRow("SELECT * FROM wp_jet_cct_inmuebles WHERE codigo = '5'");
    self::assertSame(['Si', 'Si', 'No', 'Si', 'No'], [$property['finca_raiz_gold'], $property['destacado'], $property['marcado_destacado'], $property['oportunidad'], $property['negociable']]);
    $history = $this->db->getRow("SELECT * FROM wp_jet_cct_inmuebles_destacados WHERE id_inmueble = '5'");
    self::assertSame(['700', 'Ana Consultora', 'Ubicación', '1', 'Si', 'No'], [$history['id_empleado'], $history['empleado'], $history['observacion_destacado'], $history['veces_destacado'], $history['finca_raiz_gold'], $history['proppit_promocionados']]);
    $request = $this->db->getRow('SELECT * FROM wp_skc_destacado_solicitudes');
    self::assertSame(['destacado', '900', 'Encargada Destacados'], [$request['estado'], $request['completado_por_id'], $request['completado_por_nombre']]);
    $quota = $this->highlights()->quotas('700')['finca_raiz_gold'];
    self::assertSame([3, 0, 0], [$quota['used'], $quota['pending'], $quota['available']], 'El cupo queda usado, ya no pendiente.');

    self::assertSame([['marta@x.test'], ['ana@x.test']], array_column($this->sent, 'to'), 'Correo al propietario y a quien lo pidió.');
    self::assertStringContainsString('Su consultor/a asignado es <b>Ana Consultora</b>', $this->sent[0]['html']);
    self::assertStringContainsString('https://sucasainmobiliaria.com.co/inmuebles/inmueble-5', $this->sent[0]['html']);
    self::assertCount(1, $this->whatsapps, 'WhatsApp siempre a quien lo pidió.');
    self::assertSame(['+573009998877', CommercialHighlights::TEMPLATE_ACTIVATED], [$this->whatsapps[0]['phone'], $this->whatsapps[0]['template']]);
    self::assertSame(['Ana', '5', 'Apartamento en Cabecera', 'Finca Raíz · Destacado Gold', 'Encargada Destacados · Correo: destacados@x.test · Celular: 3001112233'], array_column($this->whatsapps[0]['components'][0]['parameters'], 'text'));
    self::assertSame('mis_destacados', StaffPanelLink::verify($this->whatsapps[0]['components'][1]['parameters'][0]['text'])['destination'] ?? '', 'Abre Mis destacados de quien lo pidió.');

    $this->expectExceptionMessage('La solicitud ya no está pendiente o no existe.');
    $this->highlights()->complete($id, '900', 'Encargada Destacados');
  }

  public function testCompletingNeedsAFreeQuotaOfTheRequester(): void
  {
    $this->db->insert('wp_skc_destacado_solicitudes', ['codigo_inmueble' => '3', 'portal' => 'proppit_promocionados', 'estado' => 'pendiente', 'solicitado_por_id' => '800', 'solicitado_por_nombre' => 'Luis Consultor']);
    $this->expectExceptionMessage('No hay cupos libres de Proppit · Superdestacado para Luis Consultor. Asignados: 0, usados: 0.');
    $this->highlights()->complete((int) $this->db->getVar('SELECT id FROM wp_skc_destacado_solicitudes'), '900', 'Encargada Destacados');
  }

  public function testWhatWasActivatedInThePortalIsFoundAndRegisteredWithoutNotices(): void
  {
    $this->db->update('wp_jet_cct_inmuebles', ['proppit_promocionado' => 'Si'], ['codigo' => '1']);
    $this->db->update('wp_jet_cct_inmuebles', ['proppit_promocionado' => 'Si'], ['codigo' => '3']);
    $this->db->insert('wp_skc_destacado_solicitudes', ['codigo_inmueble' => '5', 'portal' => 'proppit_promocionados', 'estado' => 'pendiente', 'solicitado_por_id' => '700']);
    // En el portal: el 1 (ya está), el 2 (falta), el 4 (arrendado), el 5 (con solicitud) y uno que no existe. El 3 ya no está allá.
    $codes = ['1', '2', '2', ' 4 ', '5', '999', 'x'];
    $compared = $this->highlights()->compareWithPortal('proppit_promocionados', $codes);
    self::assertSame(['label' => 'Proppit · Superdestacado', 'in_portal' => 5, 'matching' => 1, 'missing' => ['2'], 'pending' => ['5'], 'extra' => ['3'], 'unknown' => ['4', '999']], $compared);

    $result = $this->highlights()->registerActive('proppit_promocionados', $codes, 'Encargada Destacados');
    self::assertSame(['registered' => ['2'], 'skipped' => ['5', '4', '999']], $result);
    $property = $this->db->getRow("SELECT * FROM wp_jet_cct_inmuebles WHERE codigo = '2'");
    self::assertSame(['Si', 'Si', 'Si'], [$property['proppit_promocionado'], $property['destacado'], $property['finca_raiz_gold']], 'Lo que ya tenía en otros portales sigue igual.');
    $history = $this->db->getRow("SELECT * FROM wp_jet_cct_inmuebles_destacados WHERE id_inmueble = '2' ORDER BY _ID DESC LIMIT 1");
    self::assertSame(['800', 'Si', 'No', '2'], [$history['id_empleado'], $history['proppit_promocionados'] ?? $history[CommercialPropertiesRepository::PORTALS['proppit_promocionados']['history_column']], $history['finca_raiz_gold'], $history['veces_destacado']]);
    self::assertStringContainsString('ya estaba activo en el portal', (string) $this->db->getVar("SELECT observacion FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble = '2'"));
    // Cuenta en el cupo de su consultor/a aunque no tenga cupos asignados; el Gold sigue siendo de Ana.
    self::assertSame([0, 2, 0], [$this->highlights()->quotas('800')['proppit_promocionados']['assigned'], $this->highlights()->quotas('800')['proppit_promocionados']['used'], $this->highlights()->quotas('800')['proppit_promocionados']['available']]);
    self::assertSame(2, $this->highlights()->quotas('700')['finca_raiz_gold']['used']);
    self::assertSame([[], []], [$this->sent, $this->whatsapps], 'Registrar lo que ya estaba activo no avisa a nadie.');
    self::assertSame([], $this->highlights()->registerActive('proppit_promocionados', ['2'], 'Encargada Destacados')['registered'], 'Repetirlo no lo duplica.');
  }

  public function testOnlyPortalsWithoutExpiryAreCompared(): void
  {
    $this->expectExceptionMessage('Ese portal no se puede comparar');
    $this->highlights()->registerActive('finca_raiz_gold', ['2'], 'Encargada Destacados');
  }

  public function testAdministrationListsRequestsActiveQuotasAndHistory(): void
  {
    $admin = new CommercialHighlightsAdmin($this->db, $this->highlights());
    $this->highlights()->request('3', 'finca_raiz_gold', 'Precio', false, true, '800', 'Luis Consultor');
    $filters = CommercialHighlightsAdmin::filters(['dp_tab' => 'pendientes']);
    $pending = $admin->pending($filters);
    self::assertSame(1, $pending['total']);
    self::assertSame(['3', 'Finca Raíz · Destacado Gold', 'Precio', 'Luis Consultor'], [$pending['rows'][0]['codigo_inmueble'], $pending['rows'][0]['portal_label'], $pending['rows'][0]['razon_label'], $pending['rows'][0]['solicitado_por_nombre']]);
    self::assertSame(0, $admin->pending(CommercialHighlightsAdmin::filters(['dp_portal' => 'proppit_promocionados']))['total']);

    $active = $admin->active(CommercialHighlightsAdmin::filters(['dp_tab' => 'activos']));
    self::assertSame(['2', '1'], array_column($active['rows'], 'codigo'));
    self::assertSame('Ana Consultora', $active['rows'][0]['portals'][0]['holder'], 'El cupo Gold del 2 es de quien lo pidió.');

    $board = $admin->quotaBoard(['q' => '']);
    self::assertSame(['Ana Consultora', 'Luis Consultor'], array_column($board['employees'], 'nombre'), 'Solo los cargos con cupos (la encargada no).');
    self::assertSame(['assigned' => 3, 'used' => 2, 'pending' => 0, 'available' => 1], array_intersect_key($board['employees'][0]['portals']['finca_raiz_gold'], array_flip(['assigned', 'used', 'pending', 'available'])));
    self::assertSame(['limit' => 0, 'assigned' => 5, 'used' => 2, 'pending' => 1, 'unassigned' => null, 'available' => 2, 'over' => 0], array_diff_key($board['portals']['finca_raiz_gold'], ['label' => 1, 'portal_free' => 1]));

    $history = $admin->history(CommercialHighlightsAdmin::filters(['dp_tab' => 'historial', 'dp_funcionario' => '700']));
    self::assertSame(2, $history['total']);
    self::assertSame(['Finca Raíz · Destacado Gold'], $history['rows'][0]['portals']);
    self::assertSame(['pendientes' => 1, 'activos' => 2, 'cupos' => 2, 'historial' => 2, 'premium' => 0], $admin->counts());
  }

  public function testQuotasRespectTheGeneralLimit(): void
  {
    $admin = new CommercialHighlightsAdmin($this->db, $this->highlights());
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion' => 'finca_raiz_gold', 'valor' => '6']);
    try {
      $admin->updateQuotas('800', ['finca_raiz_gold' => '4']);
      self::fail('Debía rechazar pasar el límite general.');
    } catch (\InvalidArgumentException $error) {
      self::assertSame('Finca Raíz · Destacado Gold pasa el límite general: quedarían 7 de 6 cupos asignados.', $error->getMessage());
    }
    self::assertSame('Cupos de Luis Consultor guardados.', $admin->updateQuotas('800', ['finca_raiz_gold' => '3', 'proppit_promocionados' => '2']));
    self::assertSame(['3', '2'], array_map('strval', array_values($this->db->getRow("SELECT finca_raiz_gold, proppit_promocionados FROM wp_jet_cct_funcionarios WHERE id_empleado = '800'"))));
    foreach ([['800', ['finca_raiz_gold' => '-1'], 'Los cupos de Finca Raíz · Destacado Gold deben ser un número entre 0 y 10000.'], ['900', ['finca_raiz_gold' => '1'], 'No se encontró la persona activa con cupos de destacados.']] as [$who, $values, $message]) {
      try {
        $admin->updateQuotas($who, $values);
        self::fail('Debía rechazar: ' . $message);
      } catch (\InvalidArgumentException $error) {
        self::assertSame($message, $error->getMessage());
      }
    }
  }

  public function testPremiumMarksTheWebAndKeepsReports(): void
  {
    $admin = new CommercialHighlightsAdmin($this->db, $this->highlights());
    $this->db->update('wp_jet_cct_inmuebles', ['estrato' => '5'], ['_ID' => 5]);
    $this->db->update('wp_jet_cct_inmuebles', ['estrato' => '3'], ['_ID' => 3]);
    $this->db->insert('wp_posts', ['ID' => 5, 'post_type' => 'inmuebles']);
    $this->db->insert('wp_posts', ['ID' => 3, 'post_type' => 'inmuebles']);
    self::assertSame(1, $admin->premium(CommercialHighlightsAdmin::filters([]))['total'], 'Solo públicos de estratos 4, 5 y 6.');

    self::assertSame('Inmueble #5 marcado como Premium.', $admin->togglePremium('5', true, '900', 'Encargada Destacados'));
    self::assertSame('Si', $this->db->getVar("SELECT promocion_premium FROM wp_jet_cct_inmuebles WHERE codigo = '5'"));
    self::assertSame('Si', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id = 5 AND meta_key = 'inmueble-premium'"));
    $admin->togglePremium('5', false, '900', 'Encargada Destacados');
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_postmeta WHERE post_id = 5"), 'Actualiza la meta, no la repite.');
    self::assertSame('No', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id = 5"));
    try {
      $admin->togglePremium('3', true, '900', 'Encargada Destacados');
      self::fail('Estrato 3 no puede ser Premium.');
    } catch (\InvalidArgumentException $error) {
      self::assertSame('Solo los inmuebles públicos de estratos 4, 5 y 6 pueden ser Premium.', $error->getMessage());
    }

    $admin->togglePremium('5', true, '900', 'Encargada Destacados');
    self::assertStringContainsString('#5', $admin->addReport('5', 'Visita', 'Visita con cliente interesado en comprar.', '2026-12-03', '900', 'Encargada Destacados'));
    $reports = $admin->reports('5');
    self::assertSame([1, 1, 'Visita', '2026-12-03'], [count($reports['rows']), $reports['visitas'], $reports['rows'][0]['tipo'], $reports['rows'][0]['fecha']]);
    self::assertSame('900', $this->db->getVar('SELECT cct_author_id FROM wp_jet_cct_reportes_comerciales'));
    $this->expectExceptionMessage('La observación debe tener entre 10 y 3.000 caracteres.');
    $admin->addReport('5', 'Visita', 'Corta', '2026-12-03', '900', 'Encargada Destacados');
  }

  public function testEverythingAboutHighlightsIsOnOneBarAndOneMenuGroup(): void
  {
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    $settings->set('commercial_permissions', [
      '6' => ['views' => ['inmuebles', 'promocion'], 'actions' => ['destacados_administrar'], 'subviews' => ['inmuebles' => ['publicos', 'destacados', 'mis_solicitudes', 'mis_inmuebles'], 'promocion' => ['destacados_portales', 'banco_piezas', 'analitica_web']]],
      '9' => ['views' => ['inmuebles'], 'subviews' => ['inmuebles' => ['publicos', 'destacados', 'mis_solicitudes', 'mis_inmuebles']]],
      '8' => ['views' => ['promocion'], 'subviews' => ['promocion' => ['destacados_portales', 'banco_piezas']]],
    ], 0);
    $as = function (string $cargo) use ($settings): CommercialAccessPolicy {
      $_SESSION['scm_user_cargo'] = $cargo;
      $_SESSION['scm_employee_id'] = '900';
      return new CommercialAccessPolicy($settings, $this->db, ['11']);
    };
    $menu = static fn(string $html, string $name): string => substr($html, (int) strpos($html, 'data-commercial-dropdown-menu="' . $name . '"'), 14000);

    $policy = $as('6');
    self::assertSame(['pendientes', 'activos', 'mis_solicitudes', 'cupos', 'historial', 'premium'], array_values(array_diff(array_keys(HighlightsAdminView::links($policy)), ['mis_destacados'])));
    $bar = HighlightsAdminView::sections('mis_solicitudes', '/public', $policy, ['pendientes' => 4]);
    self::assertStringContainsString('property_subtab=mis_solicitudes" aria-current="page"', $bar);
    self::assertStringContainsString('dp_tab=pendientes', $bar);
    self::assertStringNotContainsString('data-cpr-nav', $bar, 'Fuera de Promoción navega por el panel.');
    $html = \SCM\Views\CommercialDashboardView::renderTabs(['inmuebles', 'promocion'], 'inmuebles', [], ['destacados.por_activar' => 41], '/public', [], $policy);
    self::assertMatchesRegularExpression('#data-commercial-menu-section="destacados".*?dp_tab=pendientes.*?>41</span>#su', $menu($html, 'inmuebles'));
    $promotion = $menu($html, 'promocion');
    self::assertStringContainsString('data-promotion-group>Resultados</div>', $promotion);
    self::assertStringContainsString('data-promotion-group>Piezas y material</div>', $promotion);
    self::assertStringNotContainsString('Portales inmobiliarios', substr($promotion, 0, (int) strpos($promotion, 'data-commercial-dropdown-menu="mobile"') ?: null), 'Destacados ya está en Inmuebles: sin nada más, el grupo no sale.');
    self::assertStringContainsString('dp_tab=pendientes', $menu($html, 'mobile'), 'El móvil lleva lo mismo.');

    $own = HighlightsAdminView::links($as('9'));
    self::assertArrayNotHasKey('pendientes', $own, 'Sin la administración, solo lo suyo.');
    self::assertArrayHasKey('mis_solicitudes', $own);
    $only = \SCM\Views\CommercialDashboardView::renderTabs(['promocion'], 'promocion', [], [], '/public', [], $as('8'));
    self::assertStringContainsString('tab=destacados_portales', $menu($only, 'promocion'), 'Sin el menú Inmuebles, sigue en Promoción.');
    unset($_SESSION['scm_user_cargo'], $_SESSION['scm_employee_id']);
  }

  public function testTheAdministrationViewShowsActionsOnlyWithThePermission(): void
  {
    $admin = new CommercialHighlightsAdmin($this->db, $this->highlights());
    $this->highlights()->request('3', 'finca_raiz_gold', 'Precio', false, false, '800', 'Luis Consultor');
    foreach (['pendientes' => 'data-highlight-admin-complete', 'activos' => 'data-commercial-release-highlight', 'cupos' => 'data-highlight-admin-quotas'] as $tab => $button) {
      $filters = CommercialHighlightsAdmin::filters(['dp_tab' => $tab]);
      $data = $tab === 'pendientes' ? $admin->pending($filters) : ($tab === 'activos' ? $admin->active($filters) : $admin->quotaBoard($filters));
      $context = ['filters' => $filters, 'counts' => $admin->counts(), 'employees' => [], 'data' => $data, 'error' => '', 'can_admin' => true];
      $html = HighlightsAdminView::render($context, '/public');
      self::assertStringContainsString($button, $html, $tab);
      self::assertStringContainsString('<h1 class="text-xl sm:text-2xl font-bold text-on-surface">Destacados en portales</h1>', $html);
      self::assertStringContainsString('dp_tab=' . $tab . '" aria-current="page"', $html);
      $readOnly = HighlightsAdminView::render(['can_admin' => false] + $context, '/public');
      self::assertSame($tab === 'pendientes', str_contains($html, 'data-highlight-bulk-complete'), 'Marcar varios, solo en Por activar.');
      self::assertSame($tab === 'activos', str_contains($html, 'data-highlight-portal-compare'), 'Comparar con Proppit, solo en Inmuebles destacados.');
      self::assertStringNotContainsString('data-highlight-portal-compare', $readOnly);
      self::assertStringNotContainsString('data-highlight-bulk', $readOnly);
      self::assertStringNotContainsString($button, $readOnly, $tab . ' sin permiso');
      self::assertStringContainsString('Solo consulta', $readOnly);
    }
    self::assertStringContainsString(CommercialHighlights::PORTALS_DASHBOARD_URL, HighlightsAdminView::dashboard());

    // Cupos por persona como en el panel de portales: resumen, tarjetas por portal y tabla; los límites, solo administradores.
    $filters = CommercialHighlightsAdmin::filters(['dp_tab' => 'cupos']);
    $context = ['filters' => $filters, 'counts' => $admin->counts(), 'employees' => [], 'data' => $admin->quotaBoard($filters), 'error' => '', 'can_admin' => true, 'can_limits' => true];
    $board = HighlightsAdminView::render($context, '/public');
    foreach (['data-highlight-quota-board', 'Administración de cupos', 'Disponibles asignados', 'Excedidos', 'asignados · sin límite general', '>Exceso</th>', 'data-commercial-config-open="destacados"'] as $text) {
      self::assertStringContainsString($text, $board);
    }
    self::assertLessThan(strpos($board, 'data-cpr-filters'), strpos($board, 'data-highlight-quota-board'), 'El buscador va debajo del resumen.');
    self::assertStringNotContainsString('data-commercial-config-open', HighlightsAdminView::render(['can_limits' => false] + $context, '/public'), 'Los límites generales son configuración: solo administradores.');
    self::assertDoesNotMatchRegularExpression('/(slate|emerald|amber|rose)-/', $board);
    self::assertArrayHasKey('destacados_administrar', CommercialAccessPolicy::ACTIONS);
    self::assertContains('destacados_administrar', CommercialAccessPolicy::OPT_IN_ACTIONS);
  }

  public function testPanelLinkIsSignedPerEmployeeAndOnlyOpensKnownViews(): void
  {
    $reference = StaffPanelLink::reference('destacados_pendientes', '101');
    self::assertSame(['destination' => 'destacados_pendientes', 'employee' => '101'], StaffPanelLink::verify($reference));
    self::assertNull(StaffPanelLink::verify(str_replace('.101.', '.202.', $reference)), 'Otro funcionario no sirve con la misma firma.');
    self::assertNull(StaffPanelLink::verify(str_replace('destacados_pendientes', 'destacados_activos', $reference)), 'Ni otra vista.');
    self::assertNull(StaffPanelLink::verify(StaffPanelLink::reference('mis_destacados', '101', time() - 10)), 'Vencido no sirve.');
    self::assertSame('https://panel.test/public/index.php?tab=inmuebles&property_subtab=mis_inmuebles&destacado=destacados', StaffPanelLink::openUrl('mis_destacados'));
    self::assertStringStartsWith('https://panel.test/public/index.php?ir=destacados_pendientes.', StaffPanelLink::url('destacados_pendientes', '101'));
    $this->expectException(\InvalidArgumentException::class);
    StaffPanelLink::reference('https://otro.test', '101');
  }

  public function testPanelLinkRedirectsToTheViewOrThroughTheLogin(): void
  {
    $auth = new \SCM\Core\Auth($this->db);
    self::assertNull(StaffPanelLink::redirectFor($auth, ['tab' => 'inmuebles']));
    self::assertNull(StaffPanelLink::redirectFor($auth, ['ir' => 'otra_vista.1999999999.101.' . str_repeat('a', 64)]), 'Un destino desconocido no se atiende.');
    $_SESSION = [];
    $expired = (string) @StaffPanelLink::redirectFor($auth, ['ir' => StaffPanelLink::reference('destacados_pendientes', '101', time() - 10)]);
    self::assertStringContainsString('/login.php?next=', $expired);
    self::assertStringContainsString(rawurlencode('dp_tab=pendientes'), $expired, 'El login vuelve a la misma vista.');
    self::assertSame('https://panel.test/public/index.php?tab=destacados_portales&dp_tab=pendientes', \SCM\Support\StaffTaskLink::nextUrl('tab=destacados_portales&dp_tab=pendientes'));
  }
}
