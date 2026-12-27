<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Commercial\CommercialPropertyOperationService;
use SCM\Commercial\PropertyChecks\PropertyChecksRequired;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Commercial\PromotionTermsPdf;
use SCM\Commercial\PriceReview\CommercialPriceReview;
use SCM\Commercial\PriceReview\PriceReviewRequired;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialDashboardView;
use SCM\Views\CommercialPropertyEntryView;
use Tests\Fixtures\CommercialPropertyEntryDatabase;

require_once dirname(__DIR__) . '/Fixtures/CommercialPropertyEntryDatabase.php';
require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';

/** Editar, actualizar y publicar inmueble con el formulario de ingreso (formularios de JetFormBuilder de WordPress). */
final class CommercialPropertyOperationTest extends TestCase
{
  private Database $db;
  private array $previous;
  /** @var list<array{to:string|list<string>,subject:string,html:string}> */
  private array $mails = [];
  /** @var list<array{phone:string,template:string,components:list<array<string,mixed>>}> */
  private array $whatsapps = [];
  private int $code = 0;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $_SESSION = ['scm_user_id'=>1,'scm_employee_id'=>'101','scm_user_cargo'=>'9','scm_user'=>'Funcionario de prueba'];
    $this->db = CommercialPropertyEntryDatabase::create();
    $this->db->update('wp_jet_cct_funcionarios', ['correo'=>'consultor@example.test','nombre'=>'Funcionario de prueba'], ['_ID'=>1]);
    foreach (['jet_cct_actualizaciones'=>['id_inmueble','fecha','actualizaciones','observacion_actualizacion','empleado','id_empleado','evidencia_texto','evidencia_imagen','categoria_publicacion','tipo_publicacion','destinacion_publicacion'],
      'jet_cct_solicitudes_actualizacion'=>['estado','fecha_actualizacion'], 'jet_cct_puntos_pph'=>['cantidad_inmueble_efectivo','porcentaje_plata','porcentaje_oro','porcentaje_platino','limite_bronce','limite_plata','limite_oro','tasa_fondo_solidario','fondo_pph'],
      'jet_cct_historial_puntos_pph'=>['fecha','tipo_punto','cantidad','efectivo','id_pph','tarjeta_pph','nombre','id_inmueble','id_ticket'], 'jet_cct_historial_fondos_pph'=>['fecha','tipo_punto','cantidad','fondo','nombre','id_pph','tarjeta_pph']] as $table => $columns) {
      $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS wp_' . $table . ' (_ID INTEGER PRIMARY KEY AUTOINCREMENT,cct_status TEXT,cct_author_id TEXT,cct_created TEXT,cct_modified TEXT,' . implode(',', array_map(static fn(string $c): string => '`' . $c . '` TEXT', $columns)) . ')');
    }
    $existing = array_column($this->db->getResults('PRAGMA table_info(wp_jet_cct_club_pph)'), 'name');
    foreach (['total_puntos','membresia','fecha_actividad','puntos_fondo'] as $column) if (!in_array($column, $existing, true)) $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_club_pph ADD COLUMN ' . $column . ' TEXT');
    $this->db->insert('wp_jet_post_types', ['id'=>CommercialPropertyOperationService::GLOSSARY_UPDATE,'status'=>'glossary','labels'=>serialize(['name'=>'Actualización']),'args'=>serialize([]),'meta_fields'=>serialize([['value'=>'Precio','label'=>'Precio'],['value'=>'Fotos','label'=>'Fotos']])]);
    $this->code = (int) $this->entry()->save(100, $this->input())['id_inmueble'];
    // Lo ingresó otra persona (303) y el consultor/a asignado es quien actualiza o publica (101).
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID'=>303,'id_empleado'=>'303','nombre'=>'Laura Ingreso','correo'=>'ingreso@example.test','celular'=>'3003030303','activo'=>'Si']);
    $this->db->update('wp_jet_cct_historial_del_inmueble', ['id_empleado'=>'303'], ['id_inmueble'=>(string) $this->code,'tipo_reporte'=>'Captación']);
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  private function input(array $changes = []): array
  {
    return $changes + ['request_id'=>str_repeat('b',32),'modo_ingreso'=>'nuevo','tipo_captacion'=>'Nueva','id_propietario'=>'10','titulo'=>'Casa de prueba','descripcion'=>'Descripción del inmueble','tipo_oferta'=>'117','tipo_inmueble'=>'106','destinacion'=>'121','pertenece_regimen'=>'No','area_construida'=>'100','area_terreno'=>'120','tiene_parqueadero'=>'No','tiene_deposito'=>'No','tiene_vigilancia'=>'No','habitaciones'=>'2','banos'=>'1','precio_arriendo'=>'1500000','antiguedad_inmueble'=>'1 a 8 años','ano_construccion'=>'2020','avaluo_catastral'=>'100000000','referencia_catastral'=>'CAT123','estrato'=>'3','procedencia'=>'Internet','amoblado'=>'No','desea_aviso'=>'Si','pais'=>'Colombia','departamento'=>'Antioquia','ciudad'=>'Medellín','barrio'=>'El Poblado','ruta'=>'1','direccion_completa'=>'Calle 10 #20-30','punto_referencia'=>'Frente al parque','direccion_fisica'=>'Calle 10 #20-30','tiene_rnt'=>'No','interiores'=>['Sala','Cocina Integral']];
  }

  /** @return list<string> Todas las direcciones de los correos enviados (un correo puede ir a varias, con copia). */
  private function recipients(): array
  {
    return array_merge(...array_map(static fn(array $mail): array => (array) $mail['to'], $this->mails ?: [['to'=>[]]]));
  }

  private function policy(): CommercialAccessPolicy
  {
    return new CommercialAccessPolicy(new Settings($this->db, false, 'control_servicios_comerciales_config'), $this->db, ['11']);
  }

  private function entry(string $operation = ''): CommercialPropertyEntryService
  {
    return new CommercialPropertyEntryService($this->db, $this->policy(), $operation !== '' ? ['property_scope'=>['code'=>$this->code,'operation'=>$operation]] : []);
  }

  private function operations(CommercialPropertyEntryService $entry): CommercialPropertyOperationService
  {
    return new CommercialPropertyOperationService($this->db, new Settings($this->db, false, 'control_servicios_comerciales_config'), $entry,
      function ($to, string $subject, string $html, array $options = []): void { $this->mails[] = compact('to', 'subject', 'html', 'options'); },
      function (string $phone, string $template, array $components): void { $this->whatsapps[] = compact('phone', 'template', 'components'); },
      fn(): ?string => __FILE__);
  }

  private function meta(string $key): string
  {
    return (string) $this->db->getVar('SELECT meta_value FROM wp_postmeta WHERE post_id=? AND meta_key=? ORDER BY meta_id DESC', [$this->code, $key]);
  }

  private function makePublic(): void
  {
    $this->db->update('wp_postmeta', ['meta_value'=>'Publico'], ['post_id'=>$this->code,'meta_key'=>'estado']);
    $this->db->update('wp_jet_cct_inmuebles', ['estado'=>'Publico'], ['codigo'=>(string) $this->code]);
  }

  public function testTheFormOpensWithEverythingSavedAndEditingKeepsTheDraft(): void
  {
    $saved = $this->entry()->savedValues($this->code);
    self::assertSame(['Casa de prueba','106','117','1500000','El Poblado','10'], [$saved['titulo'],$saved['tipo_inmueble'],$saved['tipo_oferta'],$saved['precio_arriendo'],$saved['barrio'],$saved['id_propietario']]);
    self::assertSame(['Sala','Cocina Integral'], $saved['interiores']);

    // Desde la tarea: el borrador ya ingresado se edita (no se vuelve a ingresar).
    $entry = $this->entry();
    self::assertTrue($entry->isEntered($this->code));
    $html = CommercialPropertyEntryView::render($entry, 100, 'editar', $this->code, $this->operations($entry));
    self::assertStringContainsString('Editar inmueble #' . $this->code, $html);
    self::assertStringContainsString('name="operacion" value="editar"', $html);
    self::assertMatchesRegularExpression('#<textarea id="cpe-descripcion" name="descripcion"[^>]*>Descripción del inmueble</textarea>#', $html);
    self::assertMatchesRegularExpression('#<option value="Sala" selected>#', $html);
    self::assertStringContainsString('Guardar cambios', $html);
    self::assertMatchesRegularExpression('#<select id="cpe-tipo_captacion" name="tipo_captacion">#', $html, 'Al editar, el tipo de captación se puede cambiar.');

    $mails = (int) $this->db->getVar('SELECT COUNT(*) FROM skc_notification_queue');
    $captured = $this->meta('fecha-captado');
    // El ingreso registró cuándo se pusieron el precio y el avalúo; se llevan al pasado para ver qué cambia al editar.
    self::assertGreaterThan(0, (int) $this->meta(CommercialPropertyEntryService::PRICE_CHANGED_META));
    self::assertGreaterThan(0, (int) $this->meta(CommercialPropertyEntryService::APPRAISAL_CHANGED_META));
    $this->db->update('wp_postmeta', ['meta_value'=>'1000'], ['post_id'=>$this->code, 'meta_key'=>CommercialPropertyEntryService::PRICE_CHANGED_META]);
    $this->db->update('wp_postmeta', ['meta_value'=>'1000'], ['post_id'=>$this->code, 'meta_key'=>CommercialPropertyEntryService::APPRAISAL_CHANGED_META]);
    // El avalúo con otro formato (puntos) es el mismo valor: no cuenta como cambio.
    $result = $this->operations($entry)->save(100, 'editar', $this->code, $this->input(['request_id'=>str_repeat('c',32),'titulo'=>'Casa editada','precio_arriendo'=>'1.800.000','avaluo_catastral'=>'100.000.000']));
    self::assertGreaterThan(1000, (int) $this->meta(CommercialPropertyEntryService::PRICE_CHANGED_META), 'Cambió el canon: se marca la fecha.');
    self::assertSame('1000', $this->meta(CommercialPropertyEntryService::APPRAISAL_CHANGED_META), 'El avalúo no cambió.');
    self::assertSame($this->code, $result['id_inmueble']);
    self::assertSame('Casa editada', $this->db->getVar('SELECT post_title FROM wp_posts WHERE ID=?', [$this->code]));
    self::assertSame(['En borrador','En borrador','1800000',$captured], [$this->meta('estado'), $this->db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo=?', [$this->code]), $this->meta('valor-arriendo'), $this->meta('fecha-captado')]);
    self::assertSame($mails, (int) $this->db->getVar('SELECT COUNT(*) FROM skc_notification_queue'), 'Editar no avisa a nadie.');
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket WHERE id_inmueble=?', [$this->code]), 'Editar no repite el mensaje del ingreso en la tarea.');
    self::assertSame('Por publicar', $this->db->getVar('SELECT estado_comercial FROM wp_jet_cct_tickets WHERE _ID=100'));

    $this->expectException(\InvalidArgumentException::class);
    $this->makePublic();
    $this->operations($this->entry('editar'))->save(0, 'editar', $this->code, $this->input(['request_id'=>str_repeat('d',32)]));
  }

  public function testUpdatingAPublicPropertyRecordsTheUpdateAndNotifies(): void
  {
    $this->makePublic();
    $_SESSION['scm_user_cargo'] = '11';
    $entry = $this->entry('actualizar');
    $html = CommercialPropertyEntryView::render($entry, 0, 'actualizar', $this->code, $this->operations($entry));
    self::assertStringContainsString('Actualizar inmueble #' . $this->code, $html);
    self::assertStringContainsString('name="observacion_actualizacion"', $html);
    self::assertStringContainsString('data-commercial-close-property-form', $html);
    self::assertStringContainsString('&quot;operacion&quot;:&quot;actualizar&quot;', $html, 'Las fotos se guardan con el inmueble del listado.');
    // El consultor/a solo se muestra, aun con permiso de transferir: se cambia con Transferir en la tarjeta.
    self::assertMatchesRegularExpression('#<input id="cpe-consultant" type="text" value="[^"]*" readonly#', $html);
    self::assertStringNotContainsString('name="id_empleado_asignado"', $html);
    // El tipo de captación es dato de ingreso: al actualizar se muestra bloqueado (solo se cambia al añadir, editar o publicar).
    self::assertMatchesRegularExpression('#<select id="cpe-tipo_captacion" name="tipo_captacion" data-locked[^>]*><option value="Nueva" selected>Nueva</option></select>#', $html);
    self::assertStringContainsString('no se cambia al actualizarlo', $html);

    try { $this->operations($entry)->save(0, 'actualizar', $this->code, $this->input(['request_id'=>str_repeat('e',32)])); self::fail('Se actualizó sin decir qué.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('qué se actualizó', $exception->getMessage()); }

    $this->operations($entry)->save(0, 'actualizar', $this->code, $this->input(['request_id'=>str_repeat('f',32),'precio_arriendo'=>'1700000','observacion_actualizacion'=>'Precio','evidencia_texto'=>'El propietario bajó el canon.','id_empleado_asignado'=>'202','tipo_captacion'=>'Recaptacion','codigo_anterior'=>'555']));
    self::assertSame(['Nueva','Nueva'], [$this->meta('tipo-captacion'), $this->db->getVar('SELECT tipo_captacion FROM wp_jet_cct_inmuebles WHERE codigo=?', [(string) $this->code])], 'Actualizar no cambia el tipo de captación aunque llegue otro.');
    self::assertSame(['101','101'], [$this->meta('id_empleado'), $this->db->getVar('SELECT id_funcionario FROM wp_jet_cct_inmuebles WHERE codigo=?', [(string) $this->code])], 'Actualizar no cambia el consultor/a aunque llegue otro.');
    self::assertSame(['Publico','1','Precio','101','1700000'], [$this->meta('estado'), $this->meta('actualizaciones'), $this->meta('observacion_actualizacion'), $this->meta('actualizado_por'), $this->meta('valor-arriendo')]);
    $record = $this->db->getRow('SELECT * FROM wp_jet_cct_actualizaciones WHERE id_inmueble=?', [(string) $this->code]);
    self::assertSame(['1','Precio','El propietario bajó el canon.','101','Casa'], [$record['actualizaciones'],$record['observacion_actualizacion'],$record['evidencia_texto'],$record['cct_author_id'],$record['tipo_publicacion']]);
    self::assertSame('Actualizado', $this->db->getVar("SELECT tipo_reporte FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble=? ORDER BY _ID DESC", [(string) $this->code]));
    self::assertStringContainsString('Precio de arriendo: $ 1.500.000 → $ 1.700.000.', (string) $this->db->getVar("SELECT observacion FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble=? ORDER BY _ID DESC", [(string) $this->code]));
    $change = $this->db->getResults("SELECT campo, anterior, nuevo, origen, id_empleado FROM wp_scm_property_changes WHERE codigo=? AND origen<>'ingresar'", [(string) $this->code]);
    self::assertSame([['campo'=>'precio_arriendo','anterior'=>'1500000','nuevo'=>'1700000','origen'=>'actualizar','id_empleado'=>'101']], $change, 'Solo queda lo que cambió, con el valor anterior.');
    $to = array_map(static fn(array $mail) => $mail['to'], $this->mails);
    self::assertContains('owner@example.test', $to);
    self::assertContains('consultor@example.test', $this->recipients());
    $owner = $this->mails[array_search('owner@example.test', $to, true)]['html'];
    self::assertStringContainsString('Su consultor/a asignado es', $owner);
    self::assertStringContainsString('Construimos confianza, protegemos su patrimonio.', $owner);
    self::assertStringContainsString('inmuebles/inmueble-' . $this->code, $owner);
    self::assertContains('ingreso@example.test', $this->recipients(), 'Quien ingresó el inmueble recibe el aviso.');
    self::assertContains(['consultor@example.test','ingreso@example.test'], array_column($this->mails, 'to'), 'Al equipo va un solo correo.');

    $owner = $this->whatsapp('+573000000000');
    self::assertSame(CommercialPropertyOperationService::TEMPLATE_OWNER['actualizar'], $owner['template']);
    self::assertSame(['body','button'], array_column($owner['components'], 'type'));
    self::assertSame(['Propietario de prueba', (string) $this->code, 'Precio. El propietario bajó el canon.'], array_slice(array_column($owner['components'][0]['parameters'], 'text'), 0, 3));
    self::assertStringContainsString('Correo: consultor@example.test', $owner['components'][0]['parameters'][3]['text']);
    $staff = $this->whatsapp('+573003030303');
    self::assertSame(CommercialPropertyOperationService::TEMPLATE_STAFF, $staff['template']);
    self::assertSame(['Laura', (string) $this->code, 'Propietario de prueba', 'actualizado', 'Funcionario de prueba', 'Precio. El propietario bajó el canon.'], array_column($staff['components'][0]['parameters'], 'text'));
    self::assertCount(2, $this->whatsapps, 'Quien actualiza no recibe su propio WhatsApp.');
  }

  public function testUpdatingAnswersTheOwnersRequestInTheSameEmail(): void
  {
    foreach (['mensaje','id_inmueble','id_funcionario','tipo_solicitud','respuesta','id_empleado_atendio'] as $column) $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_solicitudes_actualizacion ADD COLUMN ' . $column . ' TEXT');
    $this->db->insert('wp_jet_cct_solicitudes_actualizacion', ['mensaje'=>'El canon está en 2.400.000.','id_inmueble'=>(string) $this->code,'estado'=>'Esperando actualizacion','id_funcionario'=>'101','tipo_solicitud'=>'actualizacion']);
    $this->makePublic();
    $_SESSION['scm_user_cargo'] = '11';
    $entry = $this->entry('actualizar');
    $requests = (new \SCM\Commercial\CommercialOwnerRequests($this->db))->pendingFor((string) $this->code, 'actualizar', true);
    $html = CommercialPropertyEntryView::render($entry, 0, 'actualizar', $this->code, $this->operations($entry), $requests);
    self::assertStringContainsString('El canon está en 2.400.000.', $html);
    self::assertStringContainsString('name="solicitud_respuesta"', $html);
    self::assertStringNotContainsString('name="solicitud_respuesta"', CommercialPropertyEntryView::render($entry, 0, 'actualizar', $this->code, $this->operations($entry)));

    $result = $this->operations($entry)->save(0, 'actualizar', $this->code, $this->input(['request_id'=>str_repeat('f',32),'observacion_actualizacion'=>'Precio','solicitud_respuesta'=>'Ya quedó con el nuevo canon.']));
    self::assertStringContainsString('La solicitud del propietario quedó atendida.', $result['message']);
    self::assertSame(['Actualizado','Ya quedó con el nuevo canon.'], array_values($this->db->getRow('SELECT estado, respuesta FROM wp_jet_cct_solicitudes_actualizacion WHERE _ID=1')));
    $owner = array_values(array_filter($this->mails, static fn(array $mail): bool => $mail['to'] === 'owner@example.test'));
    self::assertCount(1, $owner);
    self::assertStringContainsString('Ya quedó con el nuevo canon.', $owner[0]['html']);
  }

  public function testInternalCopiesGoByEmailOnlyUntilWhatsAppIsTurnedOn(): void
  {
    $this->makePublic();
    $_SESSION['scm_user_cargo'] = '11';
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID'=>404,'id_empleado'=>'404','nombre'=>'Copia Interna','correo'=>'copia@example.test','celular'=>'3004040404','activo'=>'Si']);
    $internal = new CommercialInternalNotifications($this->db, new Settings($this->db, false, 'control_servicios_comerciales_config'));
    $internal->save(['inmueble_actualizado'=>['404']]);
    self::assertSame(['correo'=>true, 'whatsapp'=>false], $internal->channels()['inmueble_actualizado'], 'De entrada, las copias de inmuebles solo por correo.');
    self::assertSame(['correo'=>true, 'whatsapp'=>true], $internal->channels()['llamada_tarea_creada'], 'Los avisos que ya iban por los dos siguen marcados.');
    self::assertSame(['correo'=>true], $internal->channels()['cotizacion_creada']);

    $update = fn(string $request) => $this->operations($this->entry('actualizar'))->save(0, 'actualizar', $this->code, $this->input(['request_id'=>$request,'observacion_actualizacion'=>'Precio','evidencia_texto'=>'Cambio.']));
    $update(str_repeat('a', 32));
    self::assertContains('copia@example.test', $this->recipients(), 'Los marcados reciben el correo.');
    self::assertNotContains('+573004040404', array_column($this->whatsapps, 'phone'), 'Sin WhatsApp para los marcados.');
    self::assertContains('+573003030303', array_column($this->whatsapps, 'phone'), 'Quien ingresó el inmueble lo recibe siempre.');

    $internal->save(['inmueble_actualizado'=>['404']], ['inmueble_actualizado'=>['correo'=>false, 'whatsapp'=>true]]);
    $this->mails = $this->whatsapps = [];
    $update(str_repeat('d', 32));
    self::assertNotContains('copia@example.test', $this->recipients());
    self::assertContains('+573004040404', array_column($this->whatsapps, 'phone'));
  }

  /** @return array{phone:string,template:string,components:list<array<string,mixed>>} */
  private function whatsapp(string $phone): array
  {
    foreach ($this->whatsapps as $message) if ($message['phone'] === $phone) return $message;
    self::fail('No se envió WhatsApp a ' . $phone . ': ' . implode(', ', array_column($this->whatsapps, 'phone')));
  }

  public function testPublishingNeedsTheCoverClosesTheTaskAndAwardsPphPoints(): void
  {
    $_SESSION['scm_user_cargo'] = '11';
    $operations = $this->operations($this->entry('publicar'));
    try { $operations->publish($this->code); self::fail('Se publicó sin portada.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('portada', $exception->getMessage()); }

    $this->db->insert('wp_postmeta', ['post_id'=>$this->code,'meta_key'=>'_thumbnail_id','meta_value'=>'55']);
    try { $operations->publish($this->code); self::fail('Se publicó sin video de YouTube.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('YouTube', $exception->getMessage()); }
    $this->db->insert('wp_postmeta', ['post_id'=>$this->code,'meta_key'=>'video_del_inmueble','meta_value'=>'https://youtu.be/abcdefghijk']);
    foreach (['procedencia'=>'Club PPH','id_pph'=>'1','punto_pph'=>'No'] as $key => $value) {
      $this->db->delete('wp_postmeta', ['post_id'=>$this->code,'meta_key'=>$key]);
      $this->db->insert('wp_postmeta', ['post_id'=>$this->code,'meta_key'=>$key,'meta_value'=>$value]);
    }
    $this->db->update('wp_jet_cct_club_pph', ['total_puntos'=>'150','tarjeta_bienvenida'=>'T-1','nombre'=>'Aliado PPH'], ['_ID'=>1]);
    $this->db->insert('wp_jet_cct_club_pph', ['_ID'=>CommercialPropertyOperationService::PPH_FUND_FOUNDER,'nombre'=>'Fundador','puntos_fondo'=>'10']);
    $this->db->insert('wp_jet_cct_puntos_pph', ['_ID'=>1,'cantidad_inmueble_efectivo'=>'100','porcentaje_plata'=>'1.2','porcentaje_oro'=>'1.5','porcentaje_platino'=>'2','limite_bronce'=>'100','limite_plata'=>'500','limite_oro'=>'1000','tasa_fondo_solidario'=>'10','fondo_pph'=>'40']);

    $result = $operations->publish($this->code);
    self::assertStringContainsString('cerrada como Captado', $result['message']);
    self::assertSame(['publish','Publico','Si','1'], [$this->db->getVar('SELECT post_status FROM wp_posts WHERE ID=?', [$this->code]), $this->meta('estado'), $this->meta('publicado-portales'), $this->meta('destinador-portales')]);
    self::assertSame('Publico', $this->db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo=?', [$this->code]));
    self::assertSame(['Cerrado','Captado'], array_values($this->db->getRow('SELECT estado, estado_comercial FROM wp_jet_cct_tickets WHERE _ID=100')));
    self::assertSame('Publicado', $this->db->getVar("SELECT tipo_reporte FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble=? ORDER BY _ID DESC", [(string) $this->code]));
    self::assertStringContainsString('ha sido publicado en nuestra página web', (string) $this->db->getVar('SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_ticket=100 ORDER BY _ID DESC'));
    // Plata (150 puntos): 100 × 1,2 = 120 puntos; fondo del 10 % = 12.
    self::assertSame(['270','Plata'], array_values($this->db->getRow('SELECT total_puntos, membresia FROM wp_jet_cct_club_pph WHERE _ID=1')));
    self::assertSame('120', (string) $this->db->getVar('SELECT cantidad FROM wp_jet_cct_historial_puntos_pph WHERE id_inmueble=?', [(string) $this->code]));
    self::assertEquals(52, (float) $this->db->getVar('SELECT fondo_pph FROM wp_jet_cct_puntos_pph WHERE _ID=1'));
    self::assertEquals(22, (float) $this->db->getVar('SELECT puntos_fondo FROM wp_jet_cct_club_pph WHERE _ID=?', [CommercialPropertyOperationService::PPH_FUND_FOUNDER]));
    self::assertSame('Si', $this->meta('punto_pph'));
    $to = array_map(static fn(array $mail) => $mail['to'], $this->mails);
    self::assertContains('owner@example.test', $to);
    $mail = $this->mails[array_search('owner@example.test', $to, true)];
    self::assertStringContainsString('publicado', $mail['subject']);
    self::assertStringContainsString('href="' . PromotionTermsPdf::url() . '"', $mail['html']);
    self::assertSame('terminos-y-condiciones-skc-sucasa-inmobiliaria.pdf', $mail['options']['payload']['attachments'][0]['name'], 'El correo lleva el PDF de términos adjunto.');
    self::assertContains('ingreso@example.test', $this->recipients());
    $owner = $this->whatsapp('+573000000000');
    self::assertSame(CommercialPropertyOperationService::TEMPLATE_OWNER['publicar'], $owner['template']);
    self::assertSame('document', $owner['components'][0]['parameters'][0]['type'], 'El WhatsApp lleva el PDF de términos.');
    self::assertSame(PromotionTermsPdf::url(), $owner['components'][0]['parameters'][0]['document']['link']);
    self::assertSame((string) $this->code, $owner['components'][2]['parameters'][0]['text']);
    self::assertSame('publicado', $this->whatsapp('+573003030303')['components'][0]['parameters'][3]['text']);

    $this->expectException(\InvalidArgumentException::class);
    $operations->publish($this->code); // Ya es público.
  }

  public function testPublishingStopsWhenThePricePerMeterIsAtypicalUntilManagementAuthorizesIt(): void
  {
    $_SESSION['scm_user_cargo'] = '11';
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    foreach (['_thumbnail_id'=>'55', 'video_del_inmueble'=>'https://youtu.be/abcdefghijk'] as $key => $value) $this->db->insert('wp_postmeta', ['post_id'=>$this->code,'meta_key'=>$key,'meta_value'=>$value]);
    // Mercado: casas en arriendo en El Poblado a $10.000/m²; la del formulario pide 1.500.000 por 100 m² ($15.000/m², +50 %).
    foreach ([1000000, 1050000, 950000] as $index => $price) {
      $this->db->insert('wp_jet_cct_inmuebles', ['cct_status'=>'publish','codigo'=>(string) (9000 + $index),'barrio'=>'El Poblado','tipo_inmueble'=>'Casa','tipo_negocio'=>'Arriendo','estado'=>'Publico','precio_arriendo'=>(string) $price,'area_construida'=>'100']);
    }
    (new CommercialInternalNotifications($this->db, $settings))->save([CommercialPriceReview::EVENT=>['303']]);
    $operations = $this->operations($this->entry('publicar'));
    $id = 0;
    try { $operations->publish($this->code); self::fail('Se publicó con el valor por m² fuera del rango.'); }
    catch (PriceReviewRequired $exception) {
      self::assertStringContainsString('+50 %', $exception->getMessage());
      self::assertStringContainsString('Quedó en revisión #' . $exception->reviewId, $exception->getMessage());
      $id = $exception->reviewId;
    }
    self::assertNotSame('Publico', $this->db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo=?', [(string) $this->code]), 'Sigue sin publicar.');
    $mail = $this->mails[0];
    self::assertSame(['ingreso@example.test'], $mail['to'], 'El detalle, a gerencia.');
    self::assertSame(['consultor@example.test'], $this->mails[1]['to'], 'Al consultor/a y a quien publicó, aparte: solo valor por m² y variación.');
    self::assertStringNotContainsString('promedio', $this->mails[1]['html']);
    self::assertStringContainsString('precio por m² atípico', $mail['subject']);
    self::assertStringContainsString('pa_id=' . $id, $mail['html']);
    $request = $this->whatsapp('+573003030303');
    self::assertSame(CommercialPriceReview::TEMPLATE_REQUEST, $request['template']);
    self::assertStringStartsWith('precios_atipicos-' . $id . '.', $request['components'][1]['parameters'][0]['text'], 'El botón abre esa revisión con su enlace firmado.');

    $sent = count($this->mails) + count($this->whatsapps);
    try { $operations->publish($this->code); self::fail('Se publicó sin autorización.'); } catch (PriceReviewRequired) {}
    self::assertSame($sent, count($this->mails) + count($this->whatsapps), 'Otro intento con el mismo precio no repite el aviso.');
    self::assertSame('2', (string) $this->db->getVar('SELECT intentos FROM wp_scm_property_price_reviews WHERE id=?', [$id]));

    $review = new CommercialPriceReview($this->db, $settings,
      function ($to, string $subject, string $html, array $options = []): void { $this->mails[] = compact('to', 'subject', 'html', 'options'); },
      function (string $phone, string $template, array $components): void { $this->whatsapps[] = compact('phone', 'template', 'components'); });
    $this->db->update('wp_jet_cct_funcionarios', ['celular'=>'3000000101'], ['_ID'=>1]);
    $manager = $this->db->getRow('SELECT * FROM wp_jet_cct_funcionarios WHERE id_empleado=?', ['303']);
    // Al autorizar se publica enseguida, con los avisos de publicación, y la decisión dice que quedó publicado.
    $before = count($this->mails);
    $answer = $review->resolve($id, 'autorizar', 'Tiene piscina privada y el propietario no negocia.', '', $manager, fn(int $code): array => $operations->publish($code, true));
    self::assertTrue($answer['publicado']);
    self::assertStringContainsString('autorizado y publicado', $answer['message']);
    self::assertSame('Publico', $this->db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo=?', [(string) $this->code]));
    self::assertContains('Inmueble #' . $this->code . ' publicado', array_column(array_slice($this->mails, $before), 'subject'), 'Salen los avisos de publicación.');
    $whatsapp = $this->whatsapp('+573000000101');
    self::assertSame(CommercialPriceReview::TEMPLATE_ANSWER, $whatsapp['template']);
    self::assertStringContainsString('Autorizada y publicada', $whatsapp['components'][0]['parameters'][2]['text']);
    self::assertNotSame('', (string) $this->db->getVar('SELECT publicado FROM wp_scm_property_price_reviews WHERE id=?', [$id]), 'La autorización queda usada.');
    $entry = $this->db->getRow('SELECT * FROM wp_scm_captation_entries WHERE codigo=?', [(string) $this->code]) ?? [];
    self::assertSame(['arriendo', 'Nueva', 'autorizado', true], [$entry['operaciones'], $entry['tipo_captacion'], json_decode($entry['hallado'], true)['precio']['arriendo']['estado'], json_decode($entry['hallado'], true)['video']], 'Queda cómo entró la captación.');
    self::assertStringContainsString('Lo publicó gerencia', (string) $this->db->getVar("SELECT observacion FROM wp_jet_cct_historial_del_inmueble WHERE tipo_reporte='Publicado' ORDER BY _ID DESC LIMIT 1"));
  }

  public function testANewPriceOfAPublicPropertyWaitsForAnotherPersonBeforeItIsSaved(): void
  {
    $_SESSION['scm_user_cargo'] = '11';
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    $settings->set(\SCM\Commercial\ModuleActivation::SETTING, [\SCM\Commercial\ModuleActivation::PRICE_EXCEPTIONS=>['modo'=>'prueba', 'prueba'=>'101']]);
    foreach ([1400000, 1500000, 1600000] as $index => $price) $this->db->insert('wp_jet_cct_inmuebles', ['cct_status'=>'publish','codigo'=>(string) (9000 + $index),'barrio'=>'El Poblado','tipo_inmueble'=>'Casa','tipo_negocio'=>'Arriendo','estado'=>'Publico','precio_arriendo'=>(string) $price,'area_construida'=>'100']);
    $this->makePublic();
    $price = fn(): string => (string) $this->db->getVar('SELECT precio_arriendo FROM wp_jet_cct_inmuebles WHERE codigo=?', [(string) $this->code]);
    $save = fn(string $request, string $value): array => $this->operations($this->entry('actualizar'))->save(0, 'actualizar', $this->code, $this->input(['request_id'=>str_repeat($request, 32), 'precio_arriendo'=>$value, 'observacion_actualizacion'=>'Precio']));
    $id = 0;
    try { $save('1', '2500000'); self::fail('Guardó un precio fuera del rango.'); } catch (PriceReviewRequired $exception) { $id = $exception->reviewId; }
    self::assertSame(['1500000', 0], [$price(), (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_actualizaciones')], 'Sigue público con el precio de antes.');
    $review = new CommercialPriceReview($this->db, $settings, static function (): void {}, static function (): void {});
    $person = fn(string $employee): array => $this->db->getRow('SELECT * FROM wp_jet_cct_funcionarios WHERE id_empleado=?', [$employee]) ?? [];
    $review->requestException($id, ['categoria_arriendo'=>'atributo', 'explicacion_arriendo'=>'Se entregó recién remodelada y con piscina propia.'], static fn(): string => 'https://panel.test/file.php?f=1', $person('101'), time());
    $review->resolve($id, 'autorizar', 'Las fotos lo respaldan.', '', $person('303'), null, date('Y-m-d', time() + 86400 * 30));
    $save('2', '2500000');
    self::assertSame('2500000', $price());
    self::assertNotSame('', (string) $this->db->getVar('SELECT publicado FROM wp_scm_property_price_reviews WHERE id=?', [$id]), 'La autorización queda usada.');
    $save('2', '2500000'); // El mismo envío repetido no lo vuelve a guardar.
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_actualizaciones'));
    $save('3', '1550000');
    self::assertSame('1550000', $price(), 'Dentro del rango se guarda como siempre.');
  }

  public function testAuthorizingWithoutWhatIsMissingToPublishKeepsTheAuthorizationAndSaysWhy(): void
  {
    $_SESSION['scm_user_cargo'] = '11';
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    // Sin video: la revisión del precio va primero, así que queda en revisión aunque falte el video.
    $this->db->insert('wp_postmeta', ['post_id'=>$this->code,'meta_key'=>'_thumbnail_id','meta_value'=>'55']);
    foreach ([1000000, 1050000, 950000] as $index => $price) {
      $this->db->insert('wp_jet_cct_inmuebles', ['cct_status'=>'publish','codigo'=>(string) (9000 + $index),'barrio'=>'El Poblado','tipo_inmueble'=>'Casa','tipo_negocio'=>'Arriendo','estado'=>'Publico','precio_arriendo'=>(string) $price,'area_construida'=>'100']);
    }
    $operations = $this->operations($this->entry('publicar'));
    try { $operations->publish($this->code); self::fail('Se publicó fuera del rango.'); }
    catch (PriceReviewRequired $exception) {
      $id = $exception->reviewId;
      $details = $exception->details;
      self::assertSame([$id, 'pendiente', '±15 %'], [$details['id'], $details['estado'], $details['limite']], 'El formulario arma su tarjeta con estos datos.');
      self::assertSame(['modo'=>'Arriendo', 'precio'=>'$ 1.500.000', 'm2'=>'$ 15.000', 'sector'=>'$ 10.000', 'scope'=>'El Poblado', 'variacion'=>'+50 %', 'atipico'=>true], $details['modos'][0]);
      self::assertStringContainsString('pa_id=' . $id, $details['url']);
      self::assertArrayNotHasKey('items', $details['modos'][0], 'Sin muestras para quien publica.');
    }
    $review = new CommercialPriceReview($this->db, $settings,
      function ($to, string $subject, string $html, array $options = []): void { $this->mails[] = compact('to', 'subject', 'html', 'options'); },
      function (string $phone, string $template, array $components): void { $this->whatsapps[] = compact('phone', 'template', 'components'); });
    $this->db->update('wp_jet_cct_funcionarios', ['celular'=>'3000000101'], ['_ID'=>1]);
    $manager = $this->db->getRow('SELECT * FROM wp_jet_cct_funcionarios WHERE id_empleado=?', ['303']);
    $answer = $review->resolve($id, 'autorizar', 'El precio está justificado.', '', $manager, fn(int $code): array => $operations->publish($code, true));
    self::assertFalse($answer['publicado']);
    self::assertStringContainsString('no se pudo publicar', $answer['message']);
    self::assertStringContainsString('video', $answer['message']);
    self::assertNotSame('Publico', $this->db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo=?', [(string) $this->code]));
    self::assertSame('autorizada', $this->db->getVar('SELECT estado FROM wp_scm_property_price_reviews WHERE id=?', [$id]), 'La autorización queda para publicarlo después.');
    self::assertStringContainsString('no se pudo publicar', $this->whatsapp('+573000000101')['components'][0]['parameters'][2]['text']);
    // Con el video, el consultor/a lo publica y pasa con esa autorización.
    $this->db->insert('wp_postmeta', ['post_id'=>$this->code,'meta_key'=>'video_del_inmueble','meta_value'=>'https://youtu.be/abcdefghijk']);
    self::assertStringContainsString('publicado', $operations->publish($this->code)['message']);
  }
  public function testWhatWasConfirmedInTheFormIsNotAskedAgainWhenPublishing(): void
  {
    $_SESSION['scm_user_cargo'] = '11';
    foreach (['_thumbnail_id'=>'55', 'video_del_inmueble'=>'https://youtu.be/abcdefghijk'] as $key => $value) $this->db->insert('wp_postmeta', ['post_id'=>$this->code,'meta_key'=>$key,'meta_value'=>$value]);
    $entry = new CommercialPropertyEntryService($this->db, $this->policy(), ['avisos_formulario'=>true, 'operacion'=>'publicar']);
    $operations = $this->operations($entry);
    $input = $this->input(['precio_arriendo'=>'150.000.000', 'descripcion'=>'Casa con cinco habitaciones']);
    $checks = $entry->checks();
    self::assertNotNull($checks);
    try { $checks->beforeSave('publicar', $this->code, $input, '101', time()); self::fail('Debía pedir que se confirme.'); }
    catch (PropertyChecksRequired $exception) { $found = $exception->checks; }
    self::assertContains('texto_habitaciones', array_column($found, 'codigo'));
    foreach ($found as $check) $input += ['rv_ok_' . $check['codigo']=>'1', 'rv_valor_' . $check['codigo']=>$check['valor'], 'rv_por_' . $check['codigo']=>'Así lo pidió el propietario'];
    $checks->beforeSave('publicar', $this->code, $input, '101', time());
    $operations->save(0, 'publicar', $this->code, $input);
    self::assertStringContainsString('publicado', mb_strtolower($operations->publish($this->code)['message']));
    self::assertSame('Publico', $this->db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo=?', [(string) $this->code]));
    // Sin pasar por el formulario, un dato que cambió en la base sí se revisa.
    $this->db->update('wp_posts', ['post_status'=>'draft'], ['ID'=>$this->code]);
    foreach (['wp_jet_cct_inmuebles'=>['estado'=>'En borrador', 'precio_arriendo'=>'1500']] as $table => $row) $this->db->update($table, $row, ['codigo'=>(string) $this->code]);
    $this->db->update('wp_postmeta', ['meta_value'=>'En borrador'], ['post_id'=>$this->code, 'meta_key'=>'estado']);
    $this->db->update('wp_postmeta', ['meta_value'=>'1500'], ['post_id'=>$this->code, 'meta_key'=>'valor-arriendo']);
    $this->expectException(PropertyChecksRequired::class);
    $operations->publish($this->code);
  }

  public function testEachListingOperationNeedsItsPermissionOnAnyPropertyAndKeepsItsConsultant(): void
  {
    // Cargo sin permisos guardados: editar sí (sale del permiso de ingresar), publicar y actualizar no (opcionales).
    self::assertSame((string) $this->code, $this->entry('editar')->task(0)['id_inmueble']);
    try { $this->entry('publicar')->task(0); self::fail('Publicó sin permiso.'); } catch (CommercialSignAccessDenied $exception) {}
    // Con el permiso, también el inmueble de otro consultor/a; al guardar sigue siendo de ese consultor/a.
    $this->db->update('wp_jet_cct_inmuebles', ['id_funcionario'=>'202'], ['codigo'=>(string) $this->code]);
    $this->db->update('wp_postmeta', ['meta_value'=>'202'], ['post_id'=>$this->code,'meta_key'=>'id_empleado']);
    self::assertSame((string) $this->code, $this->entry('editar')->task(0)['id_inmueble']);
    $this->operations($this->entry('editar'))->save(0, 'editar', $this->code, $this->input(['request_id'=>str_repeat('9',32),'titulo'=>'Editada por otro']));
    self::assertSame(['202','202'], [$this->meta('id_empleado'), $this->db->getVar('SELECT id_funcionario FROM wp_jet_cct_inmuebles WHERE codigo=?', [(string) $this->code])], 'Editar no cambia el consultor/a: eso es Transferir.');
  }

  public function testCardsShowEditAndPublishForDraftsAndUpdateForPublicOnes(): void
  {
    $policy = new CommercialAccessPolicy(new Settings($this->db, false, 'control_servicios_comerciales_config'), $this->db, ['9']);
    $draft = CommercialDashboardView::renderPropertyCards([['_ID'=>1,'codigo'=>'900','estado'=>'En borrador','tipo_inmueble'=>'Casa','id_funcionario'=>'101']], $policy);
    self::assertStringContainsString('data-commercial-property-operation="editar"', $draft);
    self::assertStringContainsString('data-commercial-property-operation="publicar"', $draft);
    self::assertStringNotContainsString('data-commercial-property-operation="actualizar"', $draft);
    $public = CommercialDashboardView::renderPropertyCards([['_ID'=>1,'codigo'=>'900','estado'=>'Publico','id_funcionario'=>'101']], $policy);
    self::assertStringContainsString('data-commercial-property-operation="actualizar"', $public);
    self::assertStringNotContainsString('data-commercial-property-operation="editar"', $public);
    self::assertStringNotContainsString('data-commercial-property-operation="publicar"', $public, 'Un público ya está publicado.');
    // Arrendado, vendido o no público: se puede publicar de nuevo, pero no editar ni actualizar.
    $rented = CommercialDashboardView::renderPropertyCards([['_ID'=>1,'codigo'=>'900','estado'=>'Arrendado','id_funcionario'=>'101']], $policy);
    self::assertStringContainsString('data-commercial-property-operation="publicar"', $rented);
    self::assertStringNotContainsString('data-commercial-property-operation="editar"', $rented);
    self::assertStringNotContainsString('data-commercial-property-operation="actualizar"', $rented);
  }

  public function testARentedPropertyIsPublishedAgainWithoutTouchingItsCaptationTask(): void
  {
    $_SESSION['scm_user_cargo'] = '11';
    foreach (['_thumbnail_id'=>'55','video_del_inmueble'=>'https://youtu.be/abcdefghijk'] as $key => $value) $this->db->insert('wp_postmeta', ['post_id'=>$this->code,'meta_key'=>$key,'meta_value'=>$value]);
    $this->db->update('wp_postmeta', ['meta_value'=>'Arrendado'], ['post_id'=>$this->code,'meta_key'=>'estado']);
    $this->db->update('wp_jet_cct_inmuebles', ['estado'=>'Arrendado'], ['codigo'=>(string) $this->code]);
    $this->db->update('wp_jet_cct_tickets', ['estado'=>'Cerrado','estado_comercial'=>'Captado'], ['_ID'=>100]);
    $responses = (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket WHERE id_ticket=100');

    // Publicar de nuevo no pregunta el tipo de captación: ya se definió al captarlo (en borrador sí se elige).
    $entry = $this->entry('publicar');
    self::assertTrue($entry->entryFixedFor('publicar', $this->code));
    self::assertTrue($entry->entryFixedFor('actualizar', $this->code));
    self::assertFalse($entry->entryFixedFor('editar', $this->code));
    $html = CommercialPropertyEntryView::render($entry, 0, 'publicar', $this->code, $this->operations($entry));
    self::assertMatchesRegularExpression('#<select id="cpe-tipo_captacion" name="tipo_captacion" data-locked[^>]*><option value="Nueva" selected>Nueva</option></select>#', $html);
    self::assertStringContainsString('ni al publicarlo de nuevo', $html);
    // La revisión del valor por m² es el último paso del formulario de publicar, después de Fotos y video.
    self::assertMatchesRegularExpression('#data-entry-panel="6"[^>]*>.*?data-price-check#s', $html);
    self::assertStringContainsString('Revisión de precio', $html);
    self::assertStringNotContainsString('data-price-check', CommercialPropertyEntryView::render($entry, 0, 'actualizar', $this->code, $this->operations($entry)), 'Al publicar y al editar, no al actualizar.');
    self::assertMatchesRegularExpression('#data-entry-panel="6"[^>]*>.*?data-price-check#s', CommercialPropertyEntryView::render($entry, 0, 'editar', $this->code, $this->operations($entry)), 'Al editar también se ve, como información.');
    self::assertSame('Nueva', $entry->validate(0, $this->input(['tipo_captacion'=>'Recaptacion']), 'publicar', $this->code)['tipo_captacion'], 'Aunque llegue otro tipo, se conserva el de la captación.');

    $result = $this->operations($this->entry('publicar'))->publish($this->code);
    self::assertStringContainsString('publicado de nuevo', $result['message']);
    self::assertStringNotContainsString('tarea', $result['message']);
    self::assertSame(['Publico','Publico'], [$this->meta('estado'), $this->db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo=?', [(string) $this->code])]);
    self::assertSame($responses, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket WHERE id_ticket=100'), 'Al cliente no se le repite la bienvenida en la tarea vieja.');
    self::assertStringContainsString('estaba Arrendado', (string) $this->db->getVar("SELECT observacion FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble=? AND tipo_reporte='Publicado' ORDER BY _ID DESC", [(string) $this->code]));
    self::assertContains('owner@example.test', array_map(static fn(array $mail) => $mail['to'], $this->mails), 'El propietario sabe que su inmueble está publicado otra vez.');

    // Ya es público: no se vuelve a publicar.
    $this->expectException(\InvalidArgumentException::class);
    $this->operations($this->entry('publicar'))->publish($this->code);
  }

  public function testPublishingAgainKeepsTheFirstPublicationDateAndRenewsTheUpdateTerm(): void
  {
    $_SESSION['scm_user_cargo'] = '11';
    $columns = array_column($this->db->getResults('PRAGMA table_info(wp_jet_cct_inmuebles)'), 'name');
    foreach (['fecha_publicacion', 'fecha_actualizacion'] as $column) if (!in_array($column, $columns, true)) $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_inmuebles ADD COLUMN ' . $column . ' TEXT');
    foreach (['_thumbnail_id'=>'55','video_del_inmueble'=>'https://youtu.be/abcdefghijk'] as $key => $value) $this->db->insert('wp_postmeta', ['post_id'=>$this->code,'meta_key'=>$key,'meta_value'=>$value]);
    $dates = fn(): array => $this->db->getRow('SELECT fecha_publicacion, fecha_actualizacion FROM wp_jet_cct_inmuebles WHERE codigo=?', [(string) $this->code]);
    $start = time();

    // La primera vez, la fecha es la de hoy.
    $this->operations($this->entry('publicar'))->publish($this->code);
    self::assertGreaterThanOrEqual($start, (int) $dates()['fecha_publicacion']);
    self::assertSame((string) $dates()['fecha_publicacion'], $this->meta('fecha-publicado'));

    // Se arrendó y vuelve a estar disponible: conserva la fecha original y el plazo de actualización empieza hoy.
    $first = $start - 400 * 86400;
    foreach (['Arrendado', 'En borrador'] as $state) {
      $this->db->update('wp_postmeta', ['meta_value'=>$state], ['post_id'=>$this->code,'meta_key'=>'estado']);
      $this->db->update('wp_postmeta', ['meta_value'=>(string) $first], ['post_id'=>$this->code,'meta_key'=>'fecha-publicado']);
      $this->db->update('wp_jet_cct_inmuebles', ['estado'=>$state,'fecha_publicacion'=>$state === 'Arrendado' ? (string) $first : '','fecha_actualizacion'=>''], ['codigo'=>(string) $this->code]);
      $this->operations($this->entry('publicar'))->publish($this->code);
      self::assertSame((string) $first, (string) $dates()['fecha_publicacion'], $state);
      self::assertSame((string) $first, $this->meta('fecha-publicado'), $state);
      self::assertGreaterThanOrEqual($start, (int) $dates()['fecha_actualizacion'], 'No sale vencido apenas se publica.');
    }
  }

  public function testPublishingAgainAPphPropertyKeepsThePartnerThatAlreadyGotThePoints(): void
  {
    $_SESSION['scm_user_cargo'] = '11';
    $this->db->update('wp_jet_cct_club_pph', ['tarjeta_bienvenida'=>'T-1','nombre'=>'Aliado PPH'], ['_ID'=>1]);
    foreach (['procedencia'=>'Club PPH','id_pph'=>'1','punto_pph'=>'Si','estado'=>'No publicar'] as $key => $value) {
      $this->db->delete('wp_postmeta', ['post_id'=>$this->code,'meta_key'=>$key]);
      $this->db->insert('wp_postmeta', ['post_id'=>$this->code,'meta_key'=>$key,'meta_value'=>$value]);
    }
    $this->db->update('wp_jet_cct_inmuebles', ['estado'=>'No publicar','procedencia'=>'Club PPH'], ['codigo'=>(string) $this->code]);

    $entry = $this->entry('publicar');
    self::assertSame('1', $entry->savedValues($this->code)['id_pph'], 'El aliado guardado se carga en el formulario.');
    $html = CommercialPropertyEntryView::render($entry, 0, 'publicar', $this->code, $this->operations($entry));
    self::assertMatchesRegularExpression('#<select id="cpe-id_pph" name="id_pph" data-locked[^>]*><option value="1" selected>#', $html, 'El aliado que ya dio puntos no se vuelve a pedir.');
    self::assertStringContainsString('ya recibió los puntos', $html);

    // Aunque llegue otro aliado (o ninguno), se conserva el que recibió los puntos.
    $this->operations($entry)->save(0, 'publicar', $this->code, $this->input(['request_id'=>str_repeat('e',32),'id_pph'=>'']));
    self::assertSame(['1','Si'], [$this->meta('id_pph'), $this->meta('punto_pph')]);
  }
}
