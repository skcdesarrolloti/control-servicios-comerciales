<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Commercial\CommercialTaskTools;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialPropertyEntryView;
use SCM\Views\CommercialTicketModalView;
use Tests\Fixtures\CommercialPropertyEntryDatabase;

require_once dirname(__DIR__) . '/Fixtures/CommercialPropertyEntryDatabase.php';
require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';

final class CommercialPropertyEntryTest extends TestCase
{
  private Database $db;
  private CommercialPropertyEntryService $service;
  private CommercialAccessPolicy $policy;
  private array $previous;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $_SESSION = ['scm_user_id'=>1,'scm_employee_id'=>'101','scm_user_cargo'=>'9','scm_user'=>'Funcionario de prueba'];
    $this->db = CommercialPropertyEntryDatabase::create();
    $this->policy = new CommercialAccessPolicy(new Settings($this->db, false, 'control_servicios_comerciales_config'), $this->db, ['11']);
    $this->service = new CommercialPropertyEntryService($this->db, $this->policy, ['property_entry_notification_emails'=>'admin@example.test']);
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  private function input(array $changes = []): array
  {
    return $changes + ['request_id'=>str_repeat('b',32),'modo_ingreso'=>'nuevo','tipo_captacion'=>'Nueva','id_propietario'=>'10','titulo'=>'Casa de prueba','descripcion'=>'Descripción del inmueble','tipo_oferta'=>'117','tipo_inmueble'=>'106','destinacion'=>'121','pertenece_regimen'=>'No','area_construida'=>'100','area_terreno'=>'120','tiene_parqueadero'=>'No','tiene_deposito'=>'No','tiene_vigilancia'=>'No','habitaciones'=>'2','banos'=>'1','precio_arriendo'=>'1500000','antiguedad_inmueble'=>'1 a 8 años','ano_construccion'=>'2020','avaluo_catastral'=>'100000000','referencia_catastral'=>'CAT123','estrato'=>'3','procedencia'=>'Internet','amoblado'=>'No','desea_aviso'=>'Si','pais'=>'Colombia','departamento'=>'Antioquia','ciudad'=>'Medellín','barrio'=>'El Poblado','ruta'=>'1','direccion_completa'=>'Calle 10 #20-30','punto_referencia'=>'Frente al parque','direccion_fisica'=>'Calle 10 #20-30','tiene_rnt'=>'No'];
  }

  public function testCreatesPostCctRelationsMetadataTaskHistoryAndQueuedEmails(): void
  {
    $result = $this->service->save(100, $this->input(['id_empleado'=>'202','sucursal'=>'999','edad_inmueble'=>'99','ruta'=>'999']));
    $code = $result['id_inmueble'];
    $post = $this->db->getRow('SELECT * FROM wp_posts WHERE ID=?', [$code]);
    $property = $this->db->getRow('SELECT * FROM wp_jet_cct_inmuebles WHERE codigo=?', [$code]);
    self::assertSame('101', $post['post_author']);
    self::assertSame('Casa de prueba', $post['post_title']);
    self::assertSame('En borrador', $property['estado']);
    self::assertSame('101', $property['id_funcionario']);
    self::assertSame('Casa', $property['tipo_inmueble']);
    self::assertSame('Arriendo', $property['tipo_negocio']);
    self::assertSame('CAT123', $property['referencia_catastral']);
    self::assertSame('3', $property['estrato']);
    self::assertSame('Internet', $property['procedencia']);
    self::assertSame('1', $property['ruta']);
    self::assertSame((string) ((int) date('Y') - 2020), $property['edad']);
    self::assertSame('Por publicar', $this->db->getVar('SELECT estado_comercial FROM wp_jet_cct_tickets WHERE _ID=100'));
    self::assertSame((string) $code, $this->db->getVar('SELECT id_inmueble FROM wp_jet_cct_tickets WHERE _ID=100'));
    self::assertSame('10', $this->db->getVar('SELECT parent_object_id FROM wp_jet_rel_658 WHERE child_object_id=?', [$code]));
    self::assertSame('101', $this->db->getVar('SELECT parent_object_id FROM wp_jet_rel_941 WHERE child_object_id=?', [$code]));
    self::assertSame(3, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_term_relationships WHERE object_id=?', [$code]));
    // Un solo correo: a quien lo ingresó, con copia a los de siempre, y con los enlaces para revisarlo, la tarea y su página.
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM skc_notification_queue'));
    $mail = $this->db->getRow('SELECT * FROM skc_notification_queue');
    self::assertSame(['admin@example.test'], json_decode((string) $mail['payload_json'], true)['cc']);
    self::assertStringContainsString('tab=inmuebles&amp;subtab=pendientes&amp;busqueda=' . $code, (string) $mail['message_html']);
    self::assertStringContainsString('abrir_tarea=100', (string) $mail['message_html']);
    self::assertStringContainsString('inmuebles/inmueble-' . $code, (string) $mail['message_html']);
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket WHERE id_inmueble=?', [$code]));
    self::assertSame('101', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=? AND meta_key='id_empleado'", [$code]));
    self::assertSame(serialize(['Si']), $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=? AND meta_key='desea-aviso'", [$code]));
  }

  public function testKeysLocationIsASingleChoiceSavedLikeTheOriginalCheckbox(): void
  {
    $html = \SCM\Views\CommercialPropertyEntryView::render($this->service, 100);
    self::assertMatchesRegularExpression('/<select id="cpe-donde_llaves" name="donde_llaves">/', $html);
    $code = $this->service->save(100, $this->input(['donde_llaves'=>'Con encargado']))['id_inmueble'];
    self::assertSame(serialize(['Con encargado']), $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=? AND meta_key='en-donde'", [$code]));
  }

  public function testPricesWithThousandsSeparatorAreSavedAsDigits(): void
  {
    $code = $this->service->save(100, $this->input(['precio_arriendo'=>'$ 18.000.000','avaluo_catastral'=>'250.000.000']))['id_inmueble'];
    self::assertSame('250000000', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=? AND meta_key='avaluo-catastral'", [$code]));
    self::assertSame('18000000', $this->db->getVar('SELECT precio_arriendo FROM wp_jet_cct_inmuebles WHERE codigo=?', [$code]));
    $html = \SCM\Views\CommercialPropertyEntryView::render($this->service, 100);
    self::assertMatchesRegularExpression('/name="precio_arriendo" type="text" inputmode="numeric"[^>]*data-money/', $html);
    self::assertStringNotContainsString('name="precio_administracion" type="number"', $html);
  }

  public function testTheCadastralAppraisalMustBeARealValue(): void
  {
    foreach (['0', '0000', '000 000', '$ 0', 'abc', '12a', '-5'] as $value) {
      try { $this->service->validate(100, $this->input(['avaluo_catastral'=>$value])); self::fail('Aceptó el avalúo «' . $value . '».'); }
      catch (\InvalidArgumentException $exception) { self::assertStringContainsString('avalúo catastral', $exception->getMessage()); }
    }
    self::assertSame('85000000', $this->service->validate(100, $this->input(['avaluo_catastral'=>'$ 85.000.000']))['avaluo_catastral']);
  }

  public function testOriginIsTheTaskMediumAndCannotBeChanged(): void
  {
    $this->db->update('wp_jet_cct_tickets', ['medio'=>'WhatsApp'], ['_ID'=>100]);
    $html = \SCM\Views\CommercialPropertyEntryView::render($this->service, 100);
    self::assertMatchesRegularExpression('#name="procedencia" data-locked[^>]*><option value="Whatsapp" selected>Whatsapp</option></select>#', $html);
    $code = $this->service->save(100, $this->input(['procedencia'=>'Club PPH']))['id_inmueble'];
    self::assertSame('Whatsapp', $this->db->getVar('SELECT procedencia FROM wp_jet_cct_inmuebles WHERE codigo=?', [$code]));
  }

  public function testOriginOutsideTheGlossaryIsKeptAsTheTaskMedium(): void
  {
    $this->db->update('wp_jet_cct_tickets', ['medio'=>'Feria inmobiliaria'], ['_ID'=>100]);
    $code = $this->service->save(100, $this->input(['procedencia'=>'Internet']))['id_inmueble'];
    self::assertSame('Feria inmobiliaria', $this->db->getVar('SELECT procedencia FROM wp_jet_cct_inmuebles WHERE codigo=?', [$code]));
  }

  public function testVisibleLabelsAreCorrectedWithoutTouchingTheExport(): void
  {
    $fields = array_column(CommercialPropertyEntryService::definition()['fields'], null, 'name');
    foreach (array_keys(CommercialPropertyEntryService::LABELS) as $name) self::assertArrayHasKey($name, $fields, 'La etiqueta corregida debe corresponder a un campo del formulario: ' . $name);
    self::assertSame('Tarea', $fields['id_ticket']['label']);
    self::assertSame('Tipo de captación', $fields['tipo_captacion']['label']);
    self::assertSame('Características del inmueble', $fields['interiores']['section']);
    self::assertSame('Llaves del inmueble', $fields['ubicacion_llaves']['section']);
    $hours = array_column(array_filter($fields, static fn(array $field): bool => $field['section'] === 'Horarios'), 'label');
    self::assertSame(count($hours), count(array_unique($hours)), 'Cada horario dice a qué corresponde (no "Inicio"/"Final" repetidos).');

    $html = CommercialPropertyEntryView::render($this->service, 100);
    foreach (['>Ticket', 'Tipo de captacion', 'Algunos Detalles', 'Datos de llamada', 'Muéstralo', 'Encuentra su lugar'] as $old) self::assertStringNotContainsString($old, $html);
    self::assertStringContainsString('Gimnasio: inicio', $html);
    self::assertSame(1, substr_count($html, 'Las mejores fotos cuentan su historia') - substr_count($html, 'class="cpm-intro"'), 'Fotos y video tiene un solo encabezado visible.');
  }

  public function testNeighborhoodSuggestionsDecodeLegacyValuesAndStayWithinCity(): void
  {
    $this->db->update('wp_jet_cct_inmuebles', ['interiores'=>serialize([json_encode(['Sala','Sala','Cocina Integral'])])], ['codigo'=>500]);
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo'=>'700','barrio'=>'El Poblado','ciudad'=>'Otra ciudad','interiores'=>serialize(['Sala'])]);
    $result = $this->service->neighborhoodSuggestions(100,['barrio'=>'El Poblado','ciudad'=>'Medellín','pais'=>'Colombia']);
    self::assertSame(1,$result['sample_size']);
    self::assertSame([],$result['groups']['interiores'], 'Sin tipo de inmueble no se sugieren características internas.');
    self::assertSame(1,$result['groups']['alrededores']['Parques cercanos']);
    self::assertSame(['Parques cercanos'=>1,'Cerca a colegio'=>1],$result['common']['alrededores'], 'Los alrededores son del barrio.');

    // Internas: solo "comunes" en al menos la mitad de los inmuebles del mismo tipo, y con SIMILAR_MIN o más.
    $this->db->update('wp_jet_cct_inmuebles', ['interiores'=>serialize(['Sala','Cocina Integral']),'zonas_sociales'=>serialize(['Piscina'])], ['codigo'=>500]);
    foreach ([['Sala'],['Sala','Balcon'],['Baño']] as $i => $features) $this->db->insert('wp_jet_cct_inmuebles', ['codigo'=>(string) (710 + $i),'barrio'=>'El Poblado','ciudad'=>'Medellín','tipo_inmueble'=>$i === 2 ? 'Apartamento' : 'casa','interiores'=>serialize($features)]);
    $casas = $this->service->neighborhoodSuggestions(100,['barrio'=>'El Poblado','ciudad'=>'Medellín','pais'=>'Colombia','tipo_inmueble'=>'106']);
    self::assertSame(['Casa',3],[$casas['tipo'],$casas['similar_size']]);
    self::assertSame(['Sala'=>3],$casas['common']['interiores'], 'Cocina y balcón están en menos de la mitad de las casas; el apartamento no cuenta.');
    self::assertSame([],$casas['common']['zonas_sociales'], 'Las zonas sociales salen de la copropiedad, no del barrio.');
    $apartamentos = $this->service->neighborhoodSuggestions(100,['barrio'=>'El Poblado','ciudad'=>'Medellín','pais'=>'Colombia','tipo_inmueble'=>'104']);
    self::assertSame([],$apartamentos['common']['interiores'], 'Con menos de ' . CommercialPropertyEntryService::SIMILAR_MIN . ' inmuebles parecidos no hay pista.');
    self::assertArrayNotHasKey('properties',$result);
    self::assertSame(['Sala','Cocina Integral'], array_values(array_unique($this->service::featureValues(serialize([json_encode(['Sala','Sala','Cocina Integral'])])))));
  }

  public function testNeighborhoodSuggestionsRequireTaskScopeAndValidLocation(): void
  {
    try { $this->service->neighborhoodSuggestions(200,['barrio'=>'El Poblado','ciudad'=>'Medellín','pais'=>'Colombia']); self::fail('Se permitió otra tarea.'); } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) {}
    $this->expectException(\InvalidArgumentException::class);
    $this->service->neighborhoodSuggestions(100,['barrio'=>'El Poblado','ciudad'=>'Otra ciudad','pais'=>'Colombia']);
  }

  public function testPremiumIconsAndMediaAreIncludedInsideEntryForm(): void
  {
    $html = CommercialPropertyEntryView::render($this->service,100);
    self::assertStringContainsString('data-media-embedded',$html);
    self::assertStringContainsString('data-choice-value="Sala"',$html);
    self::assertStringContainsString('fa-couch',$html);
    self::assertStringNotContainsString('Paso 2: subir multimedia',$html);
  }

  public function testCompletesReservedCodeWithoutCreatingAnotherPost(): void
  {
    $before = (int) $this->db->getVar('SELECT COUNT(*) FROM wp_posts');
    $result = $this->service->save(100, $this->input(['modo_ingreso'=>'adelantado','codigo_adelantado'=>'800','presenta-aviso'=>'Si']));
    self::assertSame(800, $result['id_inmueble']);
    self::assertSame($before, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_posts'));
    self::assertSame('No', $this->db->getVar('SELECT presenta_aviso FROM wp_jet_cct_inmuebles WHERE codigo=800'), '¿Presenta aviso? no lo elige el funcionario: sin aviso registrado es No.');
  }

  public function testCartagenaComesFirstAndOfferAndUseAreIconCards(): void
  {
    $this->db->insert('wp_jet_cct_departamentos', ['departamento'=>'Bolívar','pais'=>'Colombia']);
    $this->db->insert('wp_jet_cct_ciudades', ['ciudad'=>'Cartagena','departamento'=>'Bolívar','pais'=>'Colombia']);
    $this->db->insert('wp_jet_cct_ciudades', ['ciudad'=>'Bogotá','departamento'=>'Cundinamarca','pais'=>'Colombia']);
    $service = new CommercialPropertyEntryService($this->db, $this->policy);
    $options = $service->options();
    self::assertSame('Colombia', $options['pais'][0]['value']);
    self::assertSame('Bolívar', $options['departamento'][0]['value']);
    self::assertSame('Cartagena', $options['ciudad'][0]['value']);
    $html = CommercialPropertyEntryView::render($service, 100);
    foreach (['tipo_oferta','destinacion','tipo_inmueble'] as $name) self::assertStringContainsString('data-choice-group="' . $name . '"', $html);
    self::assertStringContainsString('fa-key', $html, 'Arriendo con su ícono.');
    self::assertMatchesRegularExpression('/<option value="Colombia"[^>]*selected/', $html, 'Colombia ya elegida.');
    self::assertStringContainsString('data-entry-file', $html, 'Uso del suelo como zona para el PDF.');
  }

  public function testPresentsSignOnlyWhenTheNewSignWasRegistered(): void
  {
    self::assertSame('No', $this->service->validate(100, $this->input(['modo_ingreso'=>'adelantado','codigo_adelantado'=>'800','presenta-aviso'=>'Si']))['presenta-aviso']);
    self::assertSame('No', $this->service->draftDefaults(800)['presenta-aviso']);
    $this->db->insert('wp_jet_cct_retoques', ['tipo_aviso'=>'Nuevo','id_inmueble'=>'800','pego_aviso'=>'Si']);
    self::assertSame('Si', $this->service->validate(100, $this->input(['modo_ingreso'=>'adelantado','codigo_adelantado'=>'800','presenta-aviso'=>'No']))['presenta-aviso']);
    self::assertSame('Si', $this->service->draftDefaults(800)['presenta-aviso']);
    // Con el aviso ya montado, ¿Desea aviso? es «Sí» aunque llegue «No» o vacío (el campo va bloqueado).
    self::assertSame('Si', $this->service->validate(100, $this->input(['modo_ingreso'=>'adelantado','codigo_adelantado'=>'800','desea_aviso'=>'']))['desea_aviso']);
    self::assertSame('Si', $this->service->validate(100, $this->input(['modo_ingreso'=>'adelantado','codigo_adelantado'=>'800','desea_aviso'=>'No']))['desea_aviso']);
    self::assertSame('No', $this->service->validate(100, $this->input(['request_id'=>str_repeat('e',32)]))['presenta-aviso'], 'Un inmueble nuevo aún no tiene aviso.');
  }

  public function testEntryCopiesGoToTheInternalNotificationRecipients(): void
  {
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado'=>'555','nombre'=>'Dirección comercial','correo'=>'direccion@example.test','celular'=>'300','activo'=>'Si']);
    (new \SCM\Commercial\CommercialInternalNotifications($this->db, new Settings($this->db)))->save([CommercialPropertyEntryService::INTERNAL_EVENT => ['555']]);
    $this->service->save(100, $this->input());
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM skc_notification_queue'));
    self::assertSame(['direccion@example.test'], json_decode((string) $this->db->getVar('SELECT payload_json FROM skc_notification_queue'), true)['cc'], 'Con alguien marcado ya no van los correos de siempre.');
  }

  public function testRetriedSubmissionDoesNotDuplicateBusinessRecords(): void
  {
    $first = $this->service->save(100, $this->input());
    $second = $this->service->save(100, $this->input());
    self::assertSame($first, $second);
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket'));
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM skc_notification_queue'));
  }

  public function testPublishedAndOtherEmployeesReservedCodesCannotBeOverwritten(): void
  {
    foreach (['Publico','En borrador'] as $state) {
      $this->db->update('wp_postmeta', ['meta_value'=>$state], ['post_id'=>800,'meta_key'=>'estado']);
      $this->db->update('wp_postmeta', ['meta_value'=>'202'], ['post_id'=>800,'meta_key'=>'id_empleado']);
      try { $this->service->save(100, $this->input(['modo_ingreso'=>'adelantado','codigo_adelantado'=>'800','presenta-aviso'=>'No'])); self::fail('Se sobrescribió un código no permitido.'); }
      catch (\InvalidArgumentException | \SCM\Commercial\CommercialSignAccessDenied $exception) {}
    }
    self::assertSame('Código reservado', $this->db->getVar('SELECT post_title FROM wp_posts WHERE ID=800'));
  }

  public function testConditionalSaleAndRecaptureFieldsAreValidatedOnTheServer(): void
  {
    foreach ([['tipo_oferta'=>'119'],['tipo_captacion'=>'Recaptacion'],['pertenece_regimen'=>'Si'],['procedencia'=>'Club PPH']] as $change) {
      try { $this->service->validate(100, $this->input($change)); self::fail('Se aceptó información condicional incompleta.'); } catch (\InvalidArgumentException $exception) {}
    }
    $result = $this->service->save(100, $this->input(['tipo_captacion'=>'Recaptacion','codigo_anterior'=>'500']));
    self::assertSame((string) $result['id_inmueble'], $this->db->getVar('SELECT id_inmueble FROM wp_jet_cct_recaptaciones'));
  }

  public function testBadCatalogChoicesLocationAndTaskScopeAreRejected(): void
  {
    foreach ([['tipo_inmueble'=>'999'],['id_propietario'=>'999'],['ciudad'=>'Otra'],['latitud'=>'100','longitud'=>'-75']] as $change) {
      try { $this->service->validate(100, $this->input($change)); self::fail('Se aceptaron datos inválidos.'); } catch (\InvalidArgumentException $exception) {}
    }
    $this->expectException(\SCM\Commercial\CommercialSignAccessDenied::class);
    $this->service->save(200, $this->input());
  }

  public function testQueueFailureRollsBackThePostPropertyMetadataAndTaskChanges(): void
  {
    $this->db->pdo()->exec("CREATE TRIGGER property_queue_failure BEFORE INSERT ON skc_notification_queue BEGIN SELECT RAISE(ABORT, 'queue failure'); END");
    $before = (int) $this->db->getVar('SELECT COUNT(*) FROM wp_posts');
    try { $this->service->save(100, $this->input()); self::fail('La cola debía fallar.'); } catch (\PDOException $exception) {}
    self::assertSame($before, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_posts'));
    self::assertSame('500', $this->db->getVar('SELECT id_inmueble FROM wp_jet_cct_tickets WHERE _ID=100'));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_rel_658'));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_property_entry_requests'));
  }

  public function testTaskActionsAndFormUseTheOriginalConditionalFieldsAndRealCatalogs(): void
  {
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=100');
    $html = CommercialTicketModalView::render(['ticket'=>$task,'timeline'=>[]], $this->policy, []);
    self::assertStringContainsString('data-commercial-task-form="sign"', $html);
    self::assertStringContainsString('data-commercial-task-form="property"', $html);
    self::assertStringNotContainsString('Ver en portal', $html, 'La tarea se gestiona en el panel: sin enlace al portal.');
    $form = CommercialPropertyEntryView::render($this->service, 100);
    self::assertStringContainsString('Completar un código adelantado', $form);
    self::assertStringContainsString('value="117"', $form);
    self::assertStringContainsString('name="horario-mudanza-inicio-1"', $form);
    self::assertStringContainsString('name="tipo_maquinaria_per[]"', $form);
    self::assertStringContainsString('Propietario de prueba', $form);
  }

  public function testTaskActionsDependOnTheTaskTopic(): void
  {
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=100');
    $buttons = fn(array $ticket): string => CommercialTicketModalView::render(['ticket'=>$ticket,'timeline'=>[]], $this->policy, []);
    $captacion = $buttons($task);
    self::assertStringNotContainsString('data-commercial-task-form="media"', $captacion, 'En Captación la multimedia va dentro de Ingresar inmueble.');
    self::assertStringNotContainsString('data-commercial-task-form="quote"', $captacion, 'Captación no cotiza.');

    $rent = $buttons(['tema_ayuda'=>'Arriendo'] + $task);
    foreach (['sign','property','media'] as $tool) self::assertStringNotContainsString('data-commercial-task-form="' . $tool . '"', $rent, 'Arriendo sin ' . $tool);
    self::assertStringContainsString('data-commercial-open-workflow="reply"', $rent, 'Los botones generales salen en todos los temas.');

    $update = $buttons(['tema_ayuda'=>'Actualización'] + $task);
    self::assertStringContainsString('data-commercial-task-form="media"', $update);
    self::assertStringNotContainsString('data-commercial-task-form="property"', $update);
    self::assertStringNotContainsString('data-commercial-task-form="sign"', $update);

    $touchUp = $buttons(['tema_ayuda'=>'retoque'] + $task);
    self::assertStringContainsString('data-commercial-task-form="sign"', $touchUp);
    self::assertStringNotContainsString('data-commercial-task-form="property"', $touchUp);
  }

  public function testStudyMandateAndClosingFollowTheTaskProgress(): void
  {
    $task = ['tema_ayuda'=>'Arriendo'] + $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=100');
    $render = fn(array $extra): string => CommercialTicketModalView::render(['ticket'=>$task,'timeline'=>[]] + $extra, $this->policy, []);
    $fresh = $render([]);
    self::assertStringContainsString('data-commercial-task-form="quote"', $fresh);
    self::assertStringNotContainsString('data-commercial-task-form="study"', $fresh, 'Sin cotización no hay estudio.');
    self::assertStringNotContainsString('data-commercial-task-form="mandate"', $fresh);
    self::assertStringNotContainsString('data-cma-closing=', $fresh);

    // Cierre del negocio: un solo botón (mandato, hoja de cierre y firma por etapas), habilitado con el estudio aprobado.
    $flow = static fn(int $studies, int $approved, array $mandates = [], ?array $closing = null): ?array => \SCM\Http\Controller\CommercialApiController::closingFlow(100, ['quotes' => [], 'studies' => array_fill(0, $studies, ['_ID' => 5]), 'mandates' => $mandates, 'closing' => $closing], $approved);
    $quoted = $render(['quotes_count'=>1, 'studies_count'=>1, 'closing_flow'=>$flow(1, 0)]);
    self::assertStringContainsString('data-commercial-task-form="study"', $quoted);
    self::assertStringNotContainsString('data-commercial-task-form="mandate"', $quoted, 'Sin estudio aprobado no se abre.');
    self::assertStringContainsString('Se habilita con el estudio aprobado', $quoted);
    self::assertStringContainsString('data-commercial-task-form="quote"', $quoted, 'Sin estudio aprobado se sigue cotizando.');

    $approved = $render(['quotes_count'=>1, 'studies_count'=>1, 'studies_approved'=>1, 'closing_flow'=>$flow(1, 1)]);
    self::assertStringContainsString('data-commercial-task-form="mandate"', $approved);
    self::assertStringContainsString('>1/4</span>', $approved, 'Etapa 1 de 4: estudio aprobado.');
    self::assertStringNotContainsString('data-commercial-task-form="quote"', $approved, 'Con el negocio aprobado ya no se cotiza.');
    self::assertStringNotContainsString('data-cma-closing=', $approved, 'La hoja de cierre va dentro de Cierre del negocio.');

    $mandate = ['_ID' => 7, 'id_ticket' => '100', 'estado' => 'No enviado'];
    $withMandate = $render(['studies_count'=>1, 'studies_approved'=>1, 'mandates_count'=>1, 'closing_flow'=>$flow(1, 1, [$mandate], ['id' => 7, 'hoja' => ['id' => 3, 'estado' => 'Aprobada']])]);
    self::assertStringContainsString('>3/4</span>', $withMandate, 'Estudio, mandato y hoja aprobada.');
    self::assertNull($flow(0, 0), 'Sin estudio de aseguradora (ni mandato) el botón no sale, aunque el tema sea Arriendo.');
    self::assertNull($flow(0, 0, [['_ID' => 2, 'id_ticket' => '55', 'estado' => 'Firmado']]), 'Un mandato firmado de otro negocio tampoco lo hace salir.');
    $other = $flow(1, 0, [['_ID' => 2, 'id_ticket' => '55', 'estado' => 'Firmado']]);
    self::assertSame([false, 0], [$other['enabled'], $other['done']], 'Un mandato firmado de otro negocio del inmueble no cuenta.');
    $desisted = $flow(1, 0, [['_ID' => 7, 'id_ticket' => '100', 'estado' => 'No enviado', 'estado_hoja_cierre' => 'Desistida']]);
    self::assertSame([false, 0], [$desisted['enabled'], $desisted['done']], 'Con el negocio desistido su mandato ya no cuenta: se vuelve a cotizar.');
    self::assertStringContainsString('data-commercial-task-form="quote"', $render(['quotes_count'=>1, 'studies_count'=>1, 'closing_flow'=>$desisted]));
  }

  public function testWorkflowFormsHaveNoNotificationCheckboxes(): void
  {
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=100');
    $html = CommercialTicketModalView::render(['ticket'=>$task,'timeline'=>[]], $this->policy, []);
    self::assertStringNotContainsString('name="notificar_', $html, 'Los avisos al cliente y al nuevo responsable van siempre, sin casilla.');
    self::assertStringContainsString('data-commercial-workflow-form="follow_up"', $html);
    self::assertStringContainsString('el cliente no lo recibe.', $html, 'El seguimiento es interno.');
  }

  public function testTaskToolsTopicRules(): void
  {
    self::assertTrue(CommercialTaskTools::allows(CommercialTaskTools::QUOTE, 'Arriendo y venta'));
    self::assertTrue(CommercialTaskTools::allows(CommercialTaskTools::PROPERTY, ' RECAPTACIÓN '));
    self::assertTrue(CommercialTaskTools::allows(CommercialTaskTools::SIGN, 'Ruta'));
    self::assertFalse(CommercialTaskTools::allows(CommercialTaskTools::SIGN, 'Avaluo'));
    self::assertFalse(CommercialTaskTools::allows(CommercialTaskTools::QUOTE, 'Retencion de contrato'));
    self::assertFalse(CommercialTaskTools::allows(CommercialTaskTools::MEDIA, ''), 'Sin tema no sale ninguna herramienta de tema.');
    self::assertSame('Ingresar inmueble no aplica a las tareas de Venta.', CommercialTaskTools::deniedMessage(CommercialTaskTools::PROPERTY, ['tema_ayuda'=>'Venta']));
  }

  public function testTaskActionsRespectPermissionsAndCannotAccessOtherTasks(): void
  {
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion'=>'control_servicios_comerciales_config','valor'=>json_encode(['commercial_permissions'=>['9'=>['views'=>['mis_tickets'],'actions'=>['ver_ticket']]]])]);
    $policy = new CommercialAccessPolicy(new Settings($this->db, false, 'control_servicios_comerciales_config'), $this->db, ['11']);
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=100');
    $html = CommercialTicketModalView::render(['ticket'=>$task,'timeline'=>[]], $policy, []);
    self::assertStringNotContainsString('data-commercial-task-form=', $html);
    $service = new CommercialPropertyEntryService($this->db, $policy);
    $this->expectException(\SCM\Commercial\CommercialSignAccessDenied::class);
    $service->save(100, $this->input());
  }

  public function testTaskSignContextPrefillsTheTaskAndPropertyWithUniqueFormIds(): void
  {
    $service = new \SCM\Commercial\CommercialSignService($this->db, $this->policy);
    $context = $service->taskContext(100);
    self::assertSame(['id_ticket'=>100,'id_inmueble'=>'500'], $context);
    $html = \SCM\Views\CommercialSignView::render($service, $this->policy, $context);
    self::assertStringContainsString('id="csg-task-100-form"', $html);
    self::assertStringNotContainsString('id="csg-form"', $html);
  }

  public function testPphCaptureCopiesTheAlliedMemberDetailsAndIgnoresHiddenFieldInjection(): void
  {
    $result = $this->service->save(100, $this->input(['procedencia'=>'Club PPH','id_pph'=>'1','rnt'=>'FORGED','tipo_maquinaria_per'=>['FORGED'],'ruta'=>'']));
    $code = $result['id_inmueble'];
    self::assertSame('Aliado', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=? AND meta_key='nombre-pph'", [$code]));
    self::assertSame('1', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=? AND meta_key='id_pph'", [$code]));
    self::assertSame('', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=? AND meta_key='rnt'", [$code]));
    self::assertSame(serialize([]), $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=? AND meta_key='tipo_maquinaria_per'", [$code]));
  }

  public function testCompletingAnExistingDraftKeepsItsCctIdentityAndDocument(): void
  {
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo'=>'800','estado'=>'En borrador','id_funcionario'=>'101']);
    $propertyId = (int) $this->db->lastInsertId();
    $this->db->insert('wp_postmeta', ['post_id'=>800,'meta_key'=>'uso-suelo','meta_value'=>'https://example.test/old-document.pdf']);
    $this->service->save(100, $this->input(['modo_ingreso'=>'adelantado','codigo_adelantado'=>'800','presenta-aviso'=>'No']));
    self::assertSame($propertyId, (int) $this->db->getVar('SELECT _ID FROM wp_jet_cct_inmuebles WHERE codigo=800'));
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles WHERE codigo=800'));
    self::assertSame('https://example.test/old-document.pdf', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=800 AND meta_key='uso-suelo'"));
  }

  public function testDocumentFailureDoesNotLeaveAPropertyOrReceipt(): void
  {
    $before = (int) $this->db->getVar('SELECT COUNT(*) FROM wp_posts');
    try { $this->service->save(100, $this->input(), static function (): array { throw new \InvalidArgumentException('Documento inválido.'); }); self::fail('Se guardó con un documento inválido.'); } catch (\InvalidArgumentException $exception) {}
    self::assertSame($before, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_posts'));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_property_entry_requests'));
  }

  public function testAdvanceCodeCreatesPrivatePostAndCctLinkedToTheTaskOnlyOnce(): void
  {
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble'=>''], ['_ID'=>100]);
    $result = $this->service->reserve(100);
    $code = $result['id_inmueble'];
    self::assertTrue($result['created']);
    $post = $this->db->getRow('SELECT * FROM wp_posts WHERE ID=?', [$code]);
    self::assertSame('private', $post['post_status']);
    self::assertSame('inmuebles', $post['post_type']);
    self::assertSame('101', $post['post_author']);
    $meta = fn(string $key) => $this->db->getVar('SELECT meta_value FROM wp_postmeta WHERE post_id=? AND meta_key=?', [$code,$key]);
    self::assertSame('En borrador', $meta('estado'));
    self::assertSame('101', $meta('id_empleado'));
    $property = $this->db->getRow('SELECT * FROM wp_jet_cct_inmuebles WHERE codigo=?', [$code]);
    self::assertSame('En borrador', $property['estado']);
    self::assertSame('101', $property['id_funcionario']);
    self::assertSame('101', $property['cct_author_id'], 'cct_author_id guarda el id_empleado real.');
    self::assertSame((string) $property['_ID'], $meta('id_inmueble_data'));
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=100');
    self::assertSame((string) $code, $task['id_inmueble']);
    self::assertSame((string) $property['_ID'], $task['id_inmueble_data']);
    self::assertSame('101', $this->db->getVar('SELECT parent_object_id FROM wp_jet_rel_941 WHERE child_object_id=?', [$code]));
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble=? AND tipo_reporte='Código adelantado'", [$code]));

    $again = $this->service->reserve(100);
    self::assertSame($code, $again['id_inmueble']);
    self::assertFalse($again['created']);
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_posts WHERE post_status='private'"), 'Un segundo clic no crea otro código.');

    // El aviso nuevo encuentra el código de la tarea antes de llenar el inmueble.
    $sign = new \SCM\Commercial\CommercialSignService($this->db, $this->policy);
    self::assertSame((string) $code, $sign->taskContext(100)['id_inmueble']);
    self::assertSame((string) $code, (string) $sign->lookup(100, (string) $code)['property']['codigo']);
  }

  public function testAdvanceCodeIsRejectedWhenTheTaskAlreadyHasAProperty(): void
  {
    $this->expectException(\InvalidArgumentException::class);
    $this->service->reserve(100);
  }

  public function testLinkedAdvanceCodeIsCompletedFromThePopup(): void
  {
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble'=>''], ['_ID'=>100]);
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=100');
    $fresh = CommercialTicketModalView::render(['ticket'=>$task,'timeline'=>[]], $this->policy, []);
    // Un solo botón en la tarea: Ingresar inmueble pregunta si generar el código adelantado o ingresarlo desde cero.
    self::assertStringNotContainsString('data-commercial-reserve-code', $fresh);
    self::assertStringContainsString('Ingresar inmueble', $fresh);
    self::assertStringNotContainsString('data-commercial-task-form="sign"', $fresh, 'Sin código en la tarea no hay aviso nuevo: primero Ingresar inmueble.');
    $chooser = CommercialPropertyEntryView::render($this->service, 100);
    self::assertStringContainsString('data-entry-start-choices', $chooser);
    self::assertStringContainsString('data-commercial-reserve-code', $chooser);
    self::assertStringContainsString('Generar código adelantado', $chooser);
    self::assertStringContainsString('Ingresar desde cero', $chooser);
    self::assertStringContainsString('data-entry-body hidden', $chooser);
    self::assertStringNotContainsString('¿Cómo deseas ingresar el inmueble?', $chooser, 'Elegir «Ingresar desde cero» ya responde la pregunta.');
    self::assertStringContainsString('<input type="hidden" name="modo_ingreso" value="nuevo">', $chooser);

    $code = $this->service->reserve(100)['id_inmueble'];
    $this->db->update('wp_jet_cct_inmuebles', ['presenta_aviso'=>'Si','punto_referencia'=>'Frente a la iglesia'], ['codigo'=>$code]);
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=100');
    $linked = CommercialTicketModalView::render(['ticket'=>['_scm_inmueble_data'=>$this->db->getRow('SELECT * FROM wp_jet_cct_inmuebles WHERE codigo=?', [$code])] + $task,'timeline'=>[]], $this->policy, []);
    self::assertStringNotContainsString('data-commercial-reserve-code', $linked);
    self::assertStringContainsString('Completar inmueble #' . $code, $linked);
    self::assertStringContainsString('data-property-code="' . $code . '"', $linked);
    self::assertStringContainsString('data-commercial-task-form="sign"', $linked, 'El aviso nuevo se registra con el código antes de llenar el inmueble.');

    $form = CommercialPropertyEntryView::render($this->service, 100);
    self::assertStringNotContainsString('data-entry-start-choices', $form, 'Con el código vinculado el formulario abre directo.');
    self::assertStringContainsString('data-property-linked-code', $form);
    self::assertStringContainsString('value="' . $code . '" readonly', $form);
    self::assertStringNotContainsString('Nuevo inmueble · generar código', $form);
    self::assertStringNotContainsString('¿Cómo deseas ingresar el inmueble?', $form, 'Con el código vinculado no se pregunta cómo ingresarlo.');
    self::assertStringContainsString('value="Frente a la iglesia"', $form);

    try { $this->service->save(100, $this->input()); self::fail('Se generó otro código con un código adelantado vinculado.'); } catch (\InvalidArgumentException $exception) {}
    $result = $this->service->save(100, $this->input(['request_id'=>str_repeat('d',32),'modo_ingreso'=>'adelantado','codigo_adelantado'=>(string) $code,'presenta-aviso'=>'Si']));
    self::assertSame($code, $result['id_inmueble']);
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles WHERE codigo=?', [$code]));
    self::assertSame('Casa de prueba', $this->db->getVar('SELECT post_title FROM wp_posts WHERE ID=?', [$code]));
  }

  public function testWordpressAdvanceCodeWithoutCctIsCompletedAndGetsItsRowForTheSign(): void
  {
    // El código 800 del fixture es como los del formulario de WordPress: post en borrador y sin fila CCT.
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble'=>'800'], ['_ID'=>100]);
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=100');
    self::assertSame(800, $this->service->linkedDraftCode($task));
    $html = CommercialTicketModalView::render(['ticket'=>$task,'timeline'=>[],'draft_code'=>800], $this->policy, []);
    self::assertStringContainsString('Completar inmueble #800', $html);
    self::assertStringNotContainsString('data-commercial-reserve-code', $html);

    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles WHERE codigo=800'));
    self::assertSame(800, $this->service->ensureDraftRow($task));
    self::assertSame(800, $this->service->ensureDraftRow($task));
    $property = $this->db->getRow('SELECT * FROM wp_jet_cct_inmuebles WHERE codigo=800');
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles WHERE codigo=800'));
    self::assertSame('En borrador', $property['estado']);
    self::assertSame('101', $property['id_funcionario']);
    self::assertSame((string) $property['_ID'], $this->db->getVar('SELECT id_inmueble_data FROM wp_jet_cct_tickets WHERE _ID=100'));
    $sign = new \SCM\Commercial\CommercialSignService($this->db, $this->policy);
    self::assertSame('800', (string) $sign->lookup(100, '800')['property']['codigo']);
  }

  public function testClosedTaskHidesTheCloseButton(): void
  {
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=100');
    $open = CommercialTicketModalView::render(['ticket'=>$task,'timeline'=>[]], $this->policy, []);
    self::assertStringContainsString('data-commercial-open-workflow="close"', $open);
    $closed = CommercialTicketModalView::render(['ticket'=>['estado'=>'Cerrado','estado_comercial'=>'Finalizado'] + $task,'timeline'=>[]], $this->policy, []);
    self::assertStringNotContainsString('data-commercial-open-workflow="close"', $closed);
    self::assertStringNotContainsString('data-commercial-workflow-form="close"', $closed);
  }

  public function testASeparateSubmissionCanUpdateTheSameDraftWithoutAnEmailKeyCollision(): void
  {
    $input = $this->input(['modo_ingreso'=>'adelantado','codigo_adelantado'=>'800','presenta-aviso'=>'No']);
    $this->service->save(100, $input);
    $input['request_id'] = str_repeat('c',32);
    $input['titulo'] = 'Información completada';
    $this->service->save(100, $input);
    self::assertSame('Información completada', $this->db->getVar('SELECT post_title FROM wp_posts WHERE ID=800'));
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM skc_notification_queue'));
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles WHERE codigo=800'));
  }
  public function testAdvanceCodeIsDiscardedWithItsReasonAndTheTaskCanReserveAnother(): void
  {
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble'=>''], ['_ID'=>100]);
    $code = $this->service->reserve(100)['id_inmueble'];
    $propertyId = (int) $this->db->getVar('SELECT _ID FROM wp_jet_cct_inmuebles WHERE codigo=?', [$code]);
    try { $this->service->discardAdvanceCode($code, 'no'); self::fail('Se eliminó sin motivo.'); } catch (\InvalidArgumentException $exception) {}

    $result = $this->service->discardAdvanceCode($code, 'El propietario desistió de la captación');
    self::assertSame([100], $result['tasks']);
    self::assertStringContainsString('Código adelantado #' . $code . ' eliminado', $result['message']);
    self::assertSame('trash', $this->db->getVar('SELECT post_status FROM wp_posts WHERE ID=?', [$code]));
    self::assertSame('private', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=? AND meta_key='_wp_trash_meta_status'", [$code]));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles WHERE _ID=?', [$propertyId]), 'Sale del inventario.');
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_rel_941 WHERE child_object_id=?', [$code]));
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=100');
    self::assertSame('', (string) $task['id_inmueble']);
    self::assertSame(0, (int) $task['id_inmueble_data']);
    $trace = (string) $this->db->getVar("SELECT observacion FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble=? AND tipo_reporte='Código adelantado eliminado'", [$code]);
    self::assertStringContainsString('Motivo: El propietario desistió de la captación', $trace);

    // La tarea vuelve a poder reservar otro código, y el eliminado ya no se elimina de nuevo.
    self::assertNotSame($code, $this->service->reserve(100)['id_inmueble']);
    $this->expectException(\InvalidArgumentException::class);
    $this->service->discardAdvanceCode($code, 'Segundo intento de eliminar');
  }

  public function testOnlyNeverPublishedDraftsOfTheConsultantAreDiscarded(): void
  {
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble'=>''], ['_ID'=>100]);
    $code = $this->service->reserve(100)['id_inmueble'];
    $this->db->update('wp_jet_cct_inmuebles', ['id_funcionario'=>'202'], ['codigo'=>$code]);
    $this->db->update('wp_postmeta', ['meta_value'=>'202'], ['post_id'=>$code,'meta_key'=>'id_empleado']);
    try { $this->service->discardAdvanceCode($code, 'Captación desistida'); self::fail('Eliminó el código de otro consultor/a.'); } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) {}
    $this->db->update('wp_postmeta', ['meta_value'=>'101'], ['post_id'=>$code,'meta_key'=>'id_empleado']);
    $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_inmuebles ADD COLUMN fecha_publicacion TEXT');
    $this->db->update('wp_jet_cct_inmuebles', ['id_funcionario'=>'101','fecha_publicacion'=>'2026-10-01'], ['codigo'=>$code]);
    try { $this->service->discardAdvanceCode($code, 'Captación desistida'); self::fail('Eliminó un inmueble que ya se publicó.'); } catch (\InvalidArgumentException $exception) {}
    self::assertSame('private', $this->db->getVar('SELECT post_status FROM wp_posts WHERE ID=?', [$code]));
    self::assertFalse(CommercialPropertyEntryService::isDiscardable('Publico', 'publish', ''));
    self::assertTrue(CommercialPropertyEntryService::isDiscardable('En borrador', 'private', ''));
  }

  public function testDraftWithItsInformationIsDeletedOnlyWithItsOwnPermission(): void
  {
    $code = $this->service->save(100, $this->input())['id_inmueble'];
    try { $this->service->discardAdvanceCode($code, 'No se va a publicar'); self::fail('Eliminó un inmueble sin el permiso inmueble_eliminar.'); } catch (\SCM\Commercial\CommercialSignAccessDenied $exception) {}
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles WHERE codigo=?', [$code]));

    $_SESSION['scm_user_cargo'] = '11';
    $reviews = new \SCM\Commercial\PriceReview\PriceReviewRepository($this->db);
    $review = $reviews->insert(['codigo'=>(string) $code, 'datos'=>'{}']);
    // El post de un inmueble ingresado es «publish» aunque nunca haya salido: lo que lo impide es haberse publicado.
    $this->db->insert('wp_jet_cct_historial_del_inmueble', ['id_inmueble'=>$code,'tipo_reporte'=>'Publicado']);
    try { $this->service->discardAdvanceCode($code, 'Está repetido'); self::fail('Eliminó un inmueble que ya se publicó.'); } catch (\InvalidArgumentException $exception) {}
    $this->db->delete('wp_jet_cct_historial_del_inmueble', ['id_inmueble'=>$code,'tipo_reporte'=>'Publicado']);
    $result = $this->service->discardAdvanceCode($code, 'Está repetido');
    self::assertSame([100], $result['tasks']);
    self::assertStringContainsString('Inmueble #' . $code . ' eliminado', $result['message']);
    self::assertSame('trash', $this->db->getVar('SELECT post_status FROM wp_posts WHERE ID=?', [$code]));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmuebles WHERE codigo=?', [$code]));
    $saved = json_decode((string) $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=? AND meta_key='_scm_inmueble_eliminado'", [$code]), true);
    self::assertSame('Casa', $saved['tipo_inmueble'], 'La fila queda guardada por si hay que recuperarla.');
    self::assertStringContainsString('Motivo: Está repetido', (string) $this->db->getVar("SELECT observacion FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble=? AND tipo_reporte='Inmueble eliminado'", [$code]));
    self::assertSame('corregida', $reviews->find($review)['estado'], 'No sigue en Precios atípicos.');
  }

  public function testTaskWithAnAdvanceCodeOffersToDiscardItUntilItIsCompleted(): void
  {
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble'=>''], ['_ID'=>100]);
    $code = $this->service->reserve(100)['id_inmueble'];
    $task = $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=100');
    $render = fn(array $property): string => CommercialTicketModalView::render(['ticket'=>['_scm_inmueble_data'=>$property] + $task,'timeline'=>[],'draft_code'=>$code], $this->policy, []);
    $html = $render($this->db->getRow('SELECT * FROM wp_jet_cct_inmuebles WHERE codigo=?', [$code]));
    self::assertStringContainsString('data-commercial-property-discard="' . $code . '"', $html);
    self::assertStringContainsString('Eliminar código', $html);
    $entered = $render(['tipo_inmueble'=>'Casa'] + $this->db->getRow('SELECT * FROM wp_jet_cct_inmuebles WHERE codigo=?', [$code]));
    self::assertStringNotContainsString('data-commercial-property-discard', $entered, 'Con la información ingresada ya no es un código adelantado.');
  }
}
