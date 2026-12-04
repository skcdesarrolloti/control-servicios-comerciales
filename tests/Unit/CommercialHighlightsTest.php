<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialHighlights;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Core\Database;
use SCM\Core\Settings;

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
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $portalColumns = implode(', ', array_map(static fn(array $p): string => '`' . $p['property_column'] . '` TEXT', CommercialPropertiesRepository::PORTALS));
    $quotaColumns = implode(', ', array_map(static fn(string $k): string => "`{$k}` INTEGER DEFAULT 0", array_keys(CommercialPropertiesRepository::PORTALS)));
    $historyColumns = implode(', ', array_map(static fn(array $p): string => '`' . $p['history_column'] . '` TEXT', CommercialPropertiesRepository::PORTALS));
    $pdo->exec("CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY, codigo TEXT, estado TEXT, id_funcionario TEXT, tipo_inmueble TEXT, barrio TEXT, ciudad TEXT, destacado TEXT, marcado_destacado TEXT, fecha_destacado INTEGER, promocion_premium TEXT, {$portalColumns})");
    $pdo->exec("CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT, {$quotaColumns})");
    $pdo->exec('CREATE TABLE wp_skc_destacado_solicitudes (id INTEGER PRIMARY KEY AUTOINCREMENT, codigo_inmueble TEXT, inmueble_id INTEGER, portal TEXT, razon TEXT, oportunidad TEXT, negociable TEXT, estado TEXT, solicitado_por_id TEXT, solicitado_por_nombre TEXT, quota_consumida TEXT, requested_at TEXT)');
    $pdo->exec("CREATE TABLE wp_jet_cct_inmuebles_destacados (_ID INTEGER PRIMARY KEY, id_inmueble TEXT, id_empleado TEXT, {$historyColumns})");
    $pdo->exec('CREATE TABLE wp_jet_cct_historial_del_inmueble (_ID INTEGER PRIMARY KEY, fecha INTEGER, id_inmueble TEXT, id_empleado TEXT, funcionario TEXT, tipo_reporte TEXT, observacion TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY, cct_status TEXT, cct_author_id INTEGER, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT)');
    $this->db = new Database($pdo);

    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '700', 'nombre' => 'Ana Consultora', 'correo' => 'ana@x.test', 'celular' => '3009998877', 'activo' => 'Si', 'finca_raiz_gold' => 3, 'proppit_promocionados' => 1]);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '800', 'nombre' => 'Luis Consultor', 'correo' => 'luis@x.test', 'activo' => 'Si', 'finca_raiz_gold' => 2]);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '900', 'nombre' => 'Encargada Destacados', 'correo' => 'destacados@x.test', 'celular' => '3001112233', 'activo' => 'Si']);
    foreach ([['1', 'Publico', '700', 'Si'], ['2', 'Publico', '800', 'Si'], ['3', 'Publico', '800', 'No'], ['4', 'Arrendado', '700', 'No'], ['5', 'Publico', '700', 'No']] as [$code, $state, $owner, $gold]) {
      $this->db->insert('wp_jet_cct_inmuebles', ['_ID' => (int) $code, 'codigo' => $code, 'estado' => $state, 'id_funcionario' => $owner, 'finca_raiz_gold' => $gold, 'destacado' => $gold, 'tipo_inmueble' => 'Apartamento', 'barrio' => 'Cabecera', 'ciudad' => 'Bucaramanga']);
    }
    // El inmueble 2 es de Luis, pero su cupo Gold lo pidió Ana: es de Ana (como en portales-sucasa).
    $this->db->insert('wp_jet_cct_inmuebles_destacados', ['id_inmueble' => '2', 'id_empleado' => '700', 'finca_raiz_gold' => 'Si']);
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
    // Usados: el 1 (suyo, sin historial) y el 2 (lo pidió ella). Pendiente: el 5. Le queda 0 de 3.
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
    $this->expectExceptionMessage('Finca Raiz Gold llegó a su límite general: 2 de 2 cupos en uso.');
    $this->highlights()->request('3', 'finca_raiz_gold', 'Precio', false, false, '800', 'Luis Consultor');
  }

  public function testRequestIsValidatedOnTheServer(): void
  {
    $cases = [
      ['4', 'finca_raiz_gold', 'Precio', '700', 'Solo se puede destacar un inmueble público.'],
      ['5', 'finca_raiz_gold', 'Otra', '700', 'Elige la razón del destacado.'],
      ['5', 'portal_x', 'Precio', '700', 'Elige un portal válido.'],
      ['1', 'finca_raiz_gold', 'Precio', '700', 'El inmueble ya está destacado en Finca Raiz Gold.'],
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
    self::assertStringContainsString('Finca Raiz Gold', $result['message']);
    $request = $this->db->getRow('SELECT * FROM wp_skc_destacado_solicitudes');
    self::assertSame(['5', 'finca_raiz_gold', 'Ubicacion', 'Si', 'No', 'pendiente', '700'], [$request['codigo_inmueble'], $request['portal'], $request['razon'], $request['oportunidad'], $request['negociable'], $request['estado'], $request['solicitado_por_id']]);
    self::assertSame('Si', $this->db->getVar("SELECT marcado_destacado FROM wp_jet_cct_inmuebles WHERE codigo = '5'"));
    $history = $this->db->getRow('SELECT * FROM wp_jet_cct_historial_del_inmueble');
    self::assertSame(['5', 'Destacado', '700'], [$history['id_inmueble'], $history['tipo_reporte'], $history['cct_author_id']]);
    self::assertStringContainsString('Razón: Ubicación', $history['observacion']);

    self::assertCount(1, $this->sent, 'Un solo correo.');
    self::assertSame(['destacados@x.test'], $this->sent[0]['to']);
    self::assertSame('Destacar el inmueble #5 en Finca Raiz Gold', $this->sent[0]['subject']);
    self::assertStringContainsString('Construimos confianza, protegemos su patrimonio.', $this->sent[0]['html']);

    // WhatsApp al encargado (marcado en el aviso), con el contacto de quien lo pidió en una sola variable.
    self::assertCount(1, $this->whatsapps);
    self::assertSame(['+573001112233', CommercialHighlights::TEMPLATE_REQUESTED], [$this->whatsapps[0]['phone'], $this->whatsapps[0]['template']]);
    self::assertSame(
      ['Encargada', '5', 'Apartamento en Cabecera', 'Finca Raiz Gold', 'Ubicación · Oportunidad: Sí · Negociable: No', 'Ana Consultora · Correo: ana@x.test · Celular: 3009998877'],
      array_column($this->whatsapps[0]['components'][0]['parameters'], 'text')
    );
    self::assertCount(1, $this->whatsapps[0]['components'], 'El botón a la administración de destacados es fijo: no lleva parámetros.');
    self::assertStringContainsString(CommercialHighlights::PORTALS_ADMIN_URL, $this->sent[0]['html']);

    $this->expectExceptionMessage('El inmueble ya tiene una solicitud pendiente en Finca Raiz Gold.');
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
    self::assertSame('Solicitud de Proppit cancelada.', $this->highlights()->cancel($id, '700', 'Ana Consultora'));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_skc_destacado_solicitudes'));
    self::assertSame('No', $this->db->getVar("SELECT marcado_destacado FROM wp_jet_cct_inmuebles WHERE codigo = '5'"));
    self::assertSame(1, $this->highlights()->quotas('700')['proppit_promocionados']['available'], 'El cupo vuelve a quedar libre.');
  }

  public function testReleaseFreesTheQuotaAndTellsWhoHadIt(): void
  {
    $message = $this->highlights()->release('2', 'finca_raiz_gold', '800', 'Luis Consultor');
    self::assertSame('Cupo de Finca Raiz Gold liberado en el inmueble #2.', $message);
    $property = $this->db->getRow("SELECT * FROM wp_jet_cct_inmuebles WHERE codigo = '2'");
    self::assertSame(['No', 'No', 'No'], [$property['finca_raiz_gold'], $property['destacado'], $property['marcado_destacado']]);
    self::assertSame(1, $this->highlights()->quotas('700')['finca_raiz_gold']['used'], 'A Ana solo le queda usado el inmueble 1.');
    self::assertStringContainsString('Se liberó el cupo de destacado de Finca Raiz Gold', (string) $this->db->getVar('SELECT observacion FROM wp_jet_cct_historial_del_inmueble'));
    self::assertCount(1, $this->sent);
    self::assertSame(['ana@x.test', 'destacados@x.test'], $this->sent[0]['to'], 'Quien tenía el cupo y el encargado, en un solo correo.');
    // WhatsApp a quien tenía el cupo (siempre) y al encargado marcado, con el contacto de quien lo liberó.
    self::assertSame(['+573009998877', '+573001112233'], array_column($this->whatsapps, 'phone'));
    self::assertSame([CommercialHighlights::TEMPLATE_RELEASED], array_values(array_unique(array_column($this->whatsapps, 'template'))));
    self::assertSame(['Ana', '2', 'Apartamento en Cabecera', 'Finca Raiz Gold', 'Luis Consultor · Correo: luis@x.test'], array_column($this->whatsapps[0]['components'][0]['parameters'], 'text'));

    $this->expectExceptionMessage('El inmueble no está destacado en Finca Raiz Gold.');
    $this->highlights()->release('2', 'finca_raiz_gold', '800', 'Luis Consultor');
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
}
