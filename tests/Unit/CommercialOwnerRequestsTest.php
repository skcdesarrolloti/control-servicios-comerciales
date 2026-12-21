<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialOwnerRequests;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\CommercialOwnerRequestNotifier;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialOwnerRequestsView;

final class CommercialOwnerRequestsTest extends TestCase
{
  private Database $db;
  /** @var list<array{to:mixed,subject:string,html:string}> */
  private array $mails = [];
  private array $previousSession;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_employee_id' => '5'];
    $this->db = $this->database(true);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  private function database(bool $newColumns): Database
  {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_solicitudes_actualizacion (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, fecha INTEGER, fecha_actualizacion INTEGER, propietario TEXT, mensaje TEXT, id_inmueble TEXT, estado TEXT, id_funcionario TEXT, id_propietario TEXT'
      . ($newColumns ? ', tipo_solicitud TEXT, precio_solicitado TEXT, respuesta TEXT, id_empleado_atendio TEXT' : '') . ')');
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT, estado TEXT, direccion TEXT, barrio TEXT, tipo_inmueble TEXT, precio_arriendo TEXT, precio_venta TEXT, id_funcionario TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_propietarios (_ID INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT, correo TEXT, bloqueo_email INTEGER)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT DEFAULT "Si")');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)');
    $db = new Database($pdo);
    $db->insert('wp_jet_cct_propietarios', ['_ID' => 418, 'nombre' => 'Ana Propietaria', 'correo' => 'ana@example.test', 'bloqueo_email' => 0]);
    $db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '5', 'nombre' => 'Laura Consultora', 'correo' => 'laura@example.test', 'celular' => '3001112233']);
    $db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '8', 'nombre' => 'Pedro Consultor', 'correo' => 'pedro@example.test', 'celular' => '3004445566']);
    foreach ([['86577', 'Publico', '5'], ['41298', 'En borrador', '5'], ['86956', 'Publico', '8']] as [$code, $state, $employee]) {
      $db->insert('wp_jet_cct_inmuebles', ['codigo' => $code, 'estado' => $state, 'direccion' => 'Calle ' . $code, 'id_funcionario' => $employee]);
    }
    $requests = [
      ['86577', '5', 'actualizacion', 'Ya no tiene parqueadero.'],
      ['86577', '5', 'precio', 'Bajar el canon.'],
      ['86577', '5', 'retirar', 'Lo arrendé por mi cuenta.'],
      ['41298', '5', 'publicar', 'Ya está disponible otra vez.'],
      ['86956', '8', 'actualizacion', 'Pintaron la fachada.'],
    ];
    foreach ($requests as [$code, $employee, $type, $message]) {
      $db->insert('wp_jet_cct_solicitudes_actualizacion', ['cct_status' => 'publish', 'fecha' => 1795219200, 'propietario' => 'Ana Propietaria', 'mensaje' => $message, 'id_inmueble' => $code, 'estado' => CommercialOwnerRequests::PENDING, 'id_funcionario' => $employee, 'id_propietario' => '418']
        + ($newColumns ? ['tipo_solicitud' => $type, 'precio_solicitado' => $type === 'precio' ? '2300000' : ''] : []));
    }
    return $db;
  }

  private function service(?Database $db = null): CommercialOwnerRequests
  {
    return new CommercialOwnerRequests($db ?? $this->db, function ($to, string $subject, string $html): void { $this->mails[] = compact('to', 'subject', 'html'); });
  }

  public function testListingIsScopedByTheConsultantOfEachProperty(): void
  {
    $all = $this->service()->listing([], true);
    self::assertCount(5, $all['rows']);
    self::assertSame(['pendientes' => 5, 'atendidas' => 0], $all['counts']);
    self::assertSame('Ana Propietaria', $all['rows'][0]['propietario_nombre']);
    self::assertSame('Laura Consultora', $all['rows'][0]['consultor_nombre']);

    $mine = $this->service()->listing([], false);
    self::assertSame(['86577', '86577', '86577', '41298'], array_column($mine['rows'], 'id_inmueble'), 'Sin alcance de equipo, solo las de sus inmuebles.');
    self::assertSame(4, $this->service()->pendingCount(false));
    self::assertSame(['precio'], array_map([CommercialOwnerRequests::class, 'type'], $this->service()->listing(['tipo_solicitud' => 'precio'], true)['rows']));
    $_SESSION['scm_employee_id'] = '';
    self::assertSame([], $this->service()->listing([], false)['rows'], 'Si no se sabe quién es, nada.');
  }

  public function testEachActionAttendsOnlyItsKindOfRequest(): void
  {
    self::assertSame(2, $this->service()->attend('86577', 'actualizar', '5'), 'Actualizar atiende la actualización y el cambio de precio.');
    $states = $this->db->getCol('SELECT estado FROM wp_jet_cct_solicitudes_actualizacion WHERE id_inmueble = ? ORDER BY _ID', ['86577']);
    self::assertSame(['Actualizado', 'Actualizado', CommercialOwnerRequests::PENDING], $states);
    self::assertSame('5', $this->db->getVar('SELECT id_empleado_atendio FROM wp_jet_cct_solicitudes_actualizacion WHERE _ID = 1'));
    self::assertSame(1, $this->service()->attend('86577', 'despublicar', '5'));
    self::assertSame('Retirado', $this->db->getVar('SELECT estado FROM wp_jet_cct_solicitudes_actualizacion WHERE _ID = 3'));
    self::assertSame(1, $this->service()->attend('41298', 'publicar', '5'));
    self::assertSame('Publicado', $this->db->getVar('SELECT estado FROM wp_jet_cct_solicitudes_actualizacion WHERE _ID = 4'));
    self::assertSame(0, $this->service()->attend('41298', 'publicar', '5'), 'Ya atendida.');
    self::assertSame(['pendientes' => 1, 'atendidas' => 4], $this->service()->listing([], true)['counts']);
  }

  public function testUnpublishingAlsoAttendsUpdateAndPriceRequestsWithTheAnswer(): void
  {
    self::assertSame(3, $this->service()->attend('86577', 'despublicar', '5', 'Lo retiramos: ya está arrendado.'));
    $rows = $this->db->getResults('SELECT estado, respuesta FROM wp_jet_cct_solicitudes_actualizacion WHERE id_inmueble = ? ORDER BY _ID', ['86577']);
    self::assertSame(['Retirado', 'Retirado', 'Retirado'], array_column($rows, 'estado'));
    self::assertSame(['Lo retiramos: ya está arrendado.'], array_values(array_unique(array_column($rows, 'respuesta'))));
    self::assertSame([], $this->mails, 'La respuesta va en el aviso de la despublicación, no en otro correo.');
  }

  public function testEditingADraftOnlyAttendsWhenTheAnswerIsWritten(): void
  {
    $this->db->insert('wp_jet_cct_solicitudes_actualizacion', ['mensaje' => 'Ya no está para arriendo.', 'id_inmueble' => '41298', 'estado' => CommercialOwnerRequests::PENDING, 'id_funcionario' => '5', 'id_propietario' => '418', 'tipo_solicitud' => 'actualizacion']);
    self::assertSame(0, $this->service()->answerAfterEditing('41298', '5', ''));
    self::assertSame([], $this->mails);
    self::assertSame(1, $this->service()->answerAfterEditing('41298', '5', "Quedó corregido.\nGracias."));
    self::assertSame('Actualizado', $this->db->getVar('SELECT estado FROM wp_jet_cct_solicitudes_actualizacion WHERE _ID = 6'));
    self::assertSame(CommercialOwnerRequests::PENDING, $this->db->getVar('SELECT estado FROM wp_jet_cct_solicitudes_actualizacion WHERE _ID = 4'), 'La de publicar de nuevo sigue pendiente.');
    self::assertCount(1, $this->mails);
    self::assertStringContainsString("Quedó corregido.<br />\nGracias.", $this->mails[0]['html']);
  }

  public function testTheActionFormShowsOnlyTheRequestsItAttendsAndThePersonCanSee(): void
  {
    self::assertSame(['actualizacion', 'precio'], array_column($this->service()->pendingFor('86577', 'actualizar', false), 'tipo_solicitud'));
    self::assertCount(3, $this->service()->pendingFor('86577', 'despublicar', false));
    self::assertSame([], $this->service()->pendingFor('86956', 'actualizar', false), 'La de otro consultor/a no se muestra sin alcance de equipo.');
    self::assertCount(1, $this->service()->pendingFor('86956', 'actualizar', true));

    $block = CommercialOwnerRequestsView::answerBlock($this->service()->pendingFor('86956', 'despublicar', true), 'despublicar');
    self::assertStringContainsString('Pintaron la fachada.', $block);
    self::assertStringContainsString('name="solicitud_respuesta"', $block);
    self::assertSame('', CommercialOwnerRequestsView::answerBlock([], 'actualizar'));
    self::assertStringContainsString('&lt;b&gt;', CommercialOwnerRequestsView::answerBlock([['_ID' => 9, 'mensaje' => '<b>x</b>']], 'editar'), 'El mensaje del propietario va escapado.');
  }

  public function testClosingAnswersTheOwnerAndOnlyForOwnProperties(): void
  {
    try { $this->service()->close(5, 'No aplica.', false); self::fail('Cerró la solicitud de otro consultor/a.'); } catch (CommercialSignAccessDenied) {}
    try { $this->service()->close(1, '  ', true); self::fail('Cerró sin respuesta.'); } catch (\InvalidArgumentException $exception) { self::assertStringContainsString('respuesta', $exception->getMessage()); }

    $this->service()->close(1, 'El parqueadero ya estaba quitado en la página.', false);
    $row = $this->db->getRow('SELECT * FROM wp_jet_cct_solicitudes_actualizacion WHERE _ID = 1');
    self::assertSame([CommercialOwnerRequests::CLOSED, 'El parqueadero ya estaba quitado en la página.', '5'], [$row['estado'], $row['respuesta'], $row['id_empleado_atendio']]);
    self::assertCount(1, $this->mails);
    self::assertSame('ana@example.test', $this->mails[0]['to']);
    self::assertStringContainsString('El parqueadero ya estaba quitado en la página.', $this->mails[0]['html']);
    self::assertStringContainsString('Su consultor/a asignado es', $this->mails[0]['html']);
    self::assertStringContainsString('Construimos confianza, protegemos su patrimonio.', $this->mails[0]['html']);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('ya fue atendida');
    $this->service()->close(1, 'Otra vez.', true);
  }

  public function testWithoutTheNewColumnsEveryRequestIsAnUpdate(): void
  {
    $db = $this->database(false);
    self::assertSame(['actualizacion'], array_values(array_unique(array_map([CommercialOwnerRequests::class, 'type'], $this->service($db)->listing([], true)['rows']))));
    self::assertSame(3, $this->service($db)->attend('86577', 'actualizar', '5'));
    self::assertSame(0, $this->service($db)->attend('41298', 'publicar', '5'));
    // El menú del propietario deja el tipo como prefijo del mensaje mientras no exista la columna.
    $db->insert('wp_jet_cct_solicitudes_actualizacion', ['mensaje' => '[Retirar de la promoción] Lo vendí.', 'id_inmueble' => '86956', 'estado' => CommercialOwnerRequests::PENDING, 'id_funcionario' => '8']);
    self::assertSame('retirar', CommercialOwnerRequests::type(['mensaje' => '[Retirar de la promoción] Lo vendí.']));
    self::assertSame('precio', CommercialOwnerRequests::type(['mensaje' => '[Cambiar el precio] Nuevo precio: $ 2.000.000']));
    self::assertSame(2, $this->service($db)->attend('86956', 'despublicar', '8'), 'La de retirar y la de actualización que ya tenía.');
  }

  public function testTheListOffersTheActionThatAttendsEachRequest(): void
  {
    $html = CommercialOwnerRequestsView::render($this->service()->listing([], true), [], null, 'http://x');
    self::assertStringContainsString('data-commercial-property-operation="actualizar" data-property-code="86577"', $html);
    // Actualización, precio y retiro de un inmueble público: también se pueden atender despublicándolo.
    self::assertSame(3, substr_count($html, 'data-commercial-property-unpublish="86577"'));
    self::assertStringNotContainsString('data-commercial-property-unpublish="41298"', $html, 'Publicar de nuevo no ofrece despublicar.');
    self::assertStringContainsString('data-commercial-property-operation="publicar" data-property-code="41298"', $html);
    self::assertSame(5, substr_count($html, 'data-commercial-owner-request-open='), 'Un solo botón Atender por solicitud.');
    self::assertSame(5, substr_count($html, 'data-commercial-owner-request-reply'), 'Toda solicitud se puede solo responder.');
    self::assertStringContainsString('Precio pedido: $ 2.300.000', $html);
    self::assertStringContainsString('Retirar de la promoción', $html);
    self::assertDoesNotMatchRegularExpression('/[\s"]slate-/', $html, 'Tokens del panel, no slate.');

    $empty = CommercialOwnerRequestsView::render(['rows' => [], 'counts' => ['pendientes' => 0, 'atendidas' => 0], 'estado' => 'pendientes'], [], null, 'http://x');
    self::assertStringContainsString('No hay solicitudes pendientes.', $empty);
  }

  public function testANewRequestNoticeGoesToTheConsultantAndTheMarkedPeople(): void
  {
    $settings = new Settings($this->db);
    $settings->set(CommercialInternalNotifications::SETTING, [CommercialOwnerRequestNotifier::EVENT => ['8']], 1);
    $whatsapps = [];
    $notifier = new CommercialOwnerRequestNotifier($this->db, $settings,
      function ($to, string $subject, string $html): void { $this->mails[] = compact('to', 'subject', 'html'); },
      function (string $phone, string $template, array $components) use (&$whatsapps): void { $whatsapps[] = compact('phone', 'template', 'components'); });

    self::assertSame(['correo' => 1, 'whatsapp' => 1], $notifier->created(2));
    self::assertSame(['laura@example.test', 'pedro@example.test'], $this->mails[0]['to'], 'Un solo correo: el consultor/a del inmueble y los marcados.');
    self::assertSame('Cambio de precio · inmueble #86577 · solicitud #2', $this->mails[0]['subject']);
    self::assertStringContainsString('Precio pedido: <b>$ 2.300.000</b>', $this->mails[0]['html']);
    self::assertStringContainsString('property_subtab=solicitudes_propietario', $this->mails[0]['html']);
    self::assertCount(1, $whatsapps, 'Las copias de los marcados van solo por correo hasta que se encienda su WhatsApp.');
    self::assertSame([CommercialOwnerRequestNotifier::TEMPLATE_STAFF, '+573001112233'], [$whatsapps[0]['template'], $whatsapps[0]['phone']]);
    $values = array_column($whatsapps[0]['components'][0]['parameters'], 'text');
    self::assertSame(['Laura', 'Ana Propietaria', 'cambio de precio', '86577', 'Precio pedido: $ 2.300.000. Bajar el canon'], $values);
    self::assertSame('2', $whatsapps[0]['components'][1]['parameters'][0]['text'], 'El botón abre la solicitud en el panel.');

    $this->expectException(\InvalidArgumentException::class);
    $notifier->created(999);
  }
}
