<?php

declare(strict_types=1);

namespace SCM\Commercial;

use PDO;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\SharedNotificationsBridge;
use SCM\Commercial\Calls\CommercialCallsNotifier;

/**
 * Editar, actualizar y publicar un inmueble con el formulario de ingreso (CommercialPropertyEntryService), como los
 * formularios de JetFormBuilder "Editar inmueble", "Actualizar inmueble" y "Publicar inmueble" de WordPress:
 *  - editar (en borrador, desde el listado o la tarea): guarda los datos sin cambiar el estado; sin avisos.
 *  - actualizar (públicos): además, contador de actualizaciones, motivo (glosario 514), información y evidencia,
 *    historial "Actualizado", registro en jet_cct_actualizaciones, la solicitud de actualización si viene de una, y
 *    avisos al propietario, al consultor/a y a Notificaciones internas.
 *  - publicar (en borrador): primero se guardan los datos y las fotos; publish() revisa el valor por m² frente al mercado
 *    (CommercialPriceReview: si pasa la variación máxima y no está autorizado, no publica y deja la revisión a gerencia),
 *    exige la portada y publica: post y CCT
 *    en Publico, portales, la tarea Cerrada como Captado o Recaptado, historial "Publicado", el mensaje de la tarea
 *    (hook crear-reporte-publicacion), los puntos del aliado PPH (hook asignar-puntos-efectivo-inmueble) y los avisos.
 * Avisos (shared-notifications, siempre activos, plantillas fijas en docs/plantillas-whatsapp-inmuebles.md): al propietario
 * por correo y WhatsApp (al publicar, con el PDF de términos y condiciones, PromotionTermsPdf), y por correo y WhatsApp
 * al consultor/a asignado, a quien ingresó el inmueble y a Notificaciones internas; quien lo hace no recibe su WhatsApp.
 * El consultor/a del inmueble no se cambia aquí: solo con Transferir, desde la tarjeta (CommercialPropertyTransfer).
 * Los portales leen el estado del inmueble en sus sincronizaciones (portales-sucasa): no se llama al hook portales.
 */
final class CommercialPropertyOperationService
{
  public const GLOSSARY_UPDATE = 514;
  public const EVENTS = ['actualizar'=>'inmueble_actualizado', 'publicar'=>'inmueble_publicado'];
  /** Aliado del Club PPH que recibe los puntos del fondo solidario (hook asignar-puntos-efectivo-inmueble). */
  public const PPH_FUND_FOUNDER = 703;
  public const PROPERTY_URL = 'https://sucasainmobiliaria.com.co/inmuebles/inmueble-';
  /**
   * Al propietario: publicar lleva de encabezado el PDF de términos y condiciones; actualizar, sin encabezado. Las dos
   * tienen un segundo botón estático al menú de propietario (CommercialPropertyOwnerService::OWNER_PORTAL), sin parámetros.
   */
  public const TEMPLATE_OWNER = ['publicar'=>'scm_inmueble_publicado_propietario_v2', 'actualizar'=>'scm_inmueble_actualizado_propietario_v1'];
  /** Al consultor/a, a quien ingresó el inmueble y a Notificaciones internas. */
  public const TEMPLATE_STAFF = 'scm_inmueble_movimiento_funcionario_v1';
  /** Más grande no se adjunta el PDF de términos al correo (queda el botón). */
  private const MAX_ATTACHMENT = 10 * 1024 * 1024;

  /** @var array<string,list<string>> */
  private array $columns = [];
  /** @var callable(string|list<string>,string,string,array<string,mixed>):void */
  private $enqueue;
  /** @var callable(string,string,list<array<string,mixed>>,array<string,mixed>):void */
  private $whatsapp;
  /** @var callable():?string */
  private $terms;

  /**
   * @param (callable(string|list<string>,string,string,array<string,mixed>):void)|null $enqueue Correo; por defecto, shared-notifications.
   * @param (callable(string,string,list<array<string,mixed>>,array<string,mixed>):void)|null $whatsapp Por defecto, shared-notifications.
   * @param (callable():?string)|null $terms Ruta del PDF de términos (PromotionTermsPdf::ensure) para adjuntarlo al correo.
   */
  public function __construct(private Database $db, private Settings $settings, private CommercialPropertyEntryService $entry, ?callable $enqueue = null, ?callable $whatsapp = null, ?callable $terms = null)
  {
    $this->enqueue = $enqueue ?? [new EmailQueue($db), 'enqueue'];
    $this->whatsapp = $whatsapp ?? static function (string $phone, string $template, array $components, array $options) use ($db): void {
      $bridge = new SharedNotificationsBridge($db);
      $queue = $bridge->queue();
      if ($queue !== null) $queue->enqueueWhatsAppOfficialTemplate($phone, $template, $components, $options + ['project_code'=>$bridge->projectCode(), 'created_by'=>'control-servicios-comerciales']);
    };
    $this->terms = $terms ?? static fn(): ?string => PromotionTermsPdf::fromRuntime()?->ensure();
  }

  /** @return list<array{value:string,label:string}> Motivos de actualización (glosario 514). */
  public function updateReasons(): array
  {
    $raw = $this->db->getVar('SELECT meta_fields FROM `' . $this->db->table('jet_post_types') . '` WHERE id = ? AND status = ?', [self::GLOSSARY_UPDATE, 'glossary']);
    $items = @unserialize((string) $raw, ['allowed_classes'=>false]);
    $reasons = [];
    foreach (is_array($items) ? $items : [] as $item) {
      if (is_array($item) && is_scalar($item['value'] ?? null) && trim((string) $item['value']) !== '') $reasons[] = ['value'=>(string) $item['value'], 'label'=>(string) (is_scalar($item['label'] ?? null) ? $item['label'] : $item['value'])];
    }
    return $reasons;
  }

  /** @return array{id:string,name:string} Consultor/a asignado al inmueble. */
  public function assignedConsultant(int $code): array
  {
    $id = trim($this->meta($code, 'id_empleado')) ?: trim((string) $this->db->getVar('SELECT id_funcionario FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo=? LIMIT 1', [$code]));
    $person = $this->employee($id);
    return ['id'=>$id, 'name'=>trim((string) ($person['nombre'] ?? $this->meta($code, 'empleado')))];
  }

  /**
   * Guarda los datos del formulario sobre el inmueble (y, al actualizar, el registro de la actualización).
   * @param array<string,mixed> $input
   * @param (callable():array{url:string})|null $storeDocument Uso del suelo nuevo.
   * @param (callable():array{url:string})|null $storeEvidence Evidencia de la actualización.
   * @return array{id_inmueble:int,operacion:string,message:string}
   */
  public function save(int $taskId, string $operation, int $code, array $input, ?callable $storeDocument = null, ?callable $storeEvidence = null): array
  {
    $request = $input['request_id'] ?? '';
    if (!is_string($request) || !preg_match('/^[a-f0-9]{32}$/D', $request)) throw new \InvalidArgumentException('Recarga el formulario antes de guardar.');
    // Respuesta a la solicitud del propietario, escrita en este mismo formulario (al publicar llega en publish()).
    $answer = CommercialOwnerRequests::cleanAnswer($input['solicitud_respuesta'] ?? '');
    $attended = 0;
    $receipt = $this->receipts();
    // Un precio nuevo de un inmueble público también pasa por la revisión del valor por m² (Excepciones de precio).
    $priceChanged = false;
    if ($operation === 'actualizar' && !$this->db->getVar('SELECT 1 FROM `' . $receipt . '` WHERE request_id=?', [$request])) {
      $this->entry->operationProperty($operation, $code, $taskId);
      $priceChanged = $this->priceReview()->guardUpdate($code, $input, $this->actor());
    }
    $pdo = $this->db->pdo();
    $files = [];
    $pdo->beginTransaction();
    try {
      $existing = $this->db->getRow('SELECT * FROM `' . $receipt . '` WHERE request_id=?', [$request]);
      if ($existing) {
        if ((int) $existing['user_id'] !== Auth::userId() || (int) $existing['property_id'] !== $code) throw new CommercialSignAccessDenied('La solicitud pertenece a otro inmueble o usuario.');
        $pdo->rollBack();
        return $this->result($operation, $code);
      }
      $this->db->insert($receipt, ['request_id'=>$request, 'user_id'=>Auth::userId(), 'ticket_id'=>$taskId, 'property_id'=>$code, 'created_at'=>gmdate('Y-m-d H:i:s')]);
      $context = $this->entry->operationProperty($operation, $code, $taskId);
      $data = $this->entry->validate($taskId, $input, $operation, $code);
      $v = static fn(string $key): string => trim(strip_tags((string) (is_scalar($input[$key] ?? null) ? $input[$key] : '')));
      $reason = ''; $notes = '';
      if ($operation === 'actualizar') {
        $reason = $v('observacion_actualizacion');
        if (!in_array($reason, array_column($this->updateReasons(), 'value'), true)) throw new \InvalidArgumentException('Elige qué se actualizó del inmueble.');
        $notes = mb_substr($v('evidencia_texto'), 0, 2000);
      }
      $actor = $this->actor();
      $actorId = (string) $actor['id_empleado'];
      // El consultor/a no se cambia al editar, publicar ni actualizar: solo con Transferir (CommercialPropertyTransfer).
      $assignedId = $context['assigned'];
      $assigned = $this->employee($assignedId) ?? ['id_empleado'=>$assignedId, 'nombre'=>(string) ($context['cct']['funcionario'] ?? ''), 'correo'=>'', 'celular'=>''];
      $owner = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_propietarios') . '` WHERE `_ID`=?', [(int) $data['id_propietario']]);
      if (!$owner) throw new \InvalidArgumentException('No se encontró el propietario.');
      $document = [];
      if ($storeDocument) { $document = $storeDocument(); $files[] = $document['url']; $data['uso-suelo'] = $document['url']; }
      $propertyId = $this->entry->writeProperty($code, $data, $owner, $assigned, $context['cct'] ?: null, $document, $actorId, null, $operation);
      if ($operation === 'actualizar') {
        $evidence = '';
        if ($storeEvidence) { $evidence = $storeEvidence()['url']; $files[] = $evidence; }
        $attended = $this->recordUpdate($code, $propertyId, $data, $actor, $reason, $notes, $evidence, (int) $v('id_actualizacion'), $answer, PropertyChangeLog::describe($this->entry->lastChanges()));
      }
      $pdo->commit();
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      $files = array_values(array_filter($files));
      if ($files) \SCM\Support\StoredFileService::fromRuntime()->removeImages($files);
      throw $exception;
    }
    if ($priceChanged) {
      try { $this->priceReview()->markPublished($code, trim((string) ($actor['nombre'] ?? '')), true); }
      catch (\Throwable $exception) { error_log('[inmueble:actualizar] Revisión de precio: ' . $exception->getMessage()); }
    }
    if ($operation === 'actualizar') $this->notify('actualizar', $code, $actor, $reason . ($notes !== '' ? '. ' . $notes : ''), $attended > 0 ? $answer : '');
    if ($operation === 'editar') $attended = (new CommercialOwnerRequests($this->db, $this->enqueue))->answerAfterEditing((string) $code, $actorId, $answer);
    $result = $this->result($operation, $code);
    if ($attended > 0) $result['message'] .= ' La solicitud del propietario quedó atendida.';
    return $result;
  }

  /** @return array{id_inmueble:int,operacion:string,message:string} */
  private function result(string $operation, int $code): array
  {
    $message = ['editar'=>'Cambios del inmueble #' . $code . ' guardados. Sigue en borrador.', 'actualizar'=>'Inmueble #' . $code . ' actualizado. Avisamos al propietario y al consultor/a.', 'publicar'=>'Datos del inmueble #' . $code . ' guardados.'][$operation] ?? 'Inmueble #' . $code . ' guardado.';
    return ['id_inmueble'=>$code, 'operacion'=>$operation, 'message'=>$message];
  }

  /**
   * Actualizar: metadatos del post, CCT, historial, jet_cct_actualizaciones y la solicitud de actualización. Devuelve
   * cuántas solicitudes atendió. Cualquier motivo renueva el plazo de actualización, también las fotos.
   */
  private function recordUpdate(int $code, int $propertyId, array $data, array $actor, string $reason, string $notes, string $evidence, int $requestId, string $answer = '', string $changes = ''): int
  {
    $now = time(); $date = date('Y-m-d H:i:s', $now);
    $actorId = (string) $actor['id_empleado']; $actorName = trim((string) ($actor['nombre'] ?? ''));
    $updates = (int) $this->meta($code, 'actualizaciones') + 1;
    foreach (['fecha-actualizado'=>(string) $now, 'actualizaciones'=>(string) $updates, 'observacion_actualizacion'=>$reason, 'actualizado-por-nombre'=>$actorName, 'actualizado_por'=>$actorId] as $key => $value) $this->setMeta($code, $key, $value);
    $this->update('jet_cct_inmuebles', ['fecha_actualizacion'=>$now, 'cct_modified'=>$date], ['_ID'=>$propertyId]);
    $common = ['cct_status'=>'publish', 'cct_author_id'=>$actorId, 'cct_created'=>$date, 'cct_modified'=>$date];
    $this->insert('jet_cct_historial_del_inmueble', $common + ['fecha'=>$now, 'id_inmueble'=>(string) $code, 'id_empleado'=>$actorId, 'funcionario'=>$actorName,
      'tipo_reporte'=>'Actualizado', 'tipo_de_reporte_his'=>'Actualizado', 'observacion'=>'El inmueble ha sido actualizado. ' . $reason . '.' . ($changes !== '' ? ' ' . $changes . '.' : '') . ($notes !== '' ? ' ' . $notes : '')]);
    $this->insert('jet_cct_actualizaciones', $common + ['id_inmueble'=>(string) $code, 'fecha'=>$now, 'actualizaciones'=>$updates, 'observacion_actualizacion'=>$reason,
      'empleado'=>$actorName, 'id_empleado'=>$actorId, 'evidencia_texto'=>$notes, 'evidencia_imagen'=>$evidence,
      'categoria_publicacion'=>(string) ($data['tipo_oferta_1'] ?? ''), 'tipo_publicacion'=>(string) ($data['tipo_inmueble_1'] ?? ''), 'destinacion_publicacion'=>(string) ($data['destinacion_1'] ?? '')]);
    if ($requestId > 0) $this->update('jet_cct_solicitudes_actualizacion', ['estado'=>'Actualizado', 'fecha_actualizacion'=>$now], ['_ID'=>$requestId]);
    // Las solicitudes del propietario de actualización o cambio de precio de este inmueble quedan atendidas.
    return (new CommercialOwnerRequests($this->db))->attend((string) $code, 'actualizar', $actorId, $answer);
  }

  /**
   * Publicar (después de guardar los datos y las fotos): exige la portada, publica el inmueble y cierra la tarea.
   * @param string $answer Respuesta a la solicitud del propietario de publicar de nuevo; va en su aviso.
   * @return array{id_inmueble:int,message:string}
   */
  public function publish(int $code, bool $authorized = false, string $answer = ''): array
  {
    $pdo = $this->db->pdo();
    $answer = CommercialOwnerRequests::cleanAnswer($answer); $attended = 0;
    $task = null; $taskId = 0; $result = ''; $actor = []; $republish = false; $previous = ''; $fromReceipt = false; $entered = 0;
    // Revisión del valor por m² (fuera de la transacción: la revisión y sus avisos quedan aunque no se publique). Si se sale
    // del rango y no hay autorización para ese precio y área, lanza PriceReviewRequired y el inmueble sigue sin publicar.
    // $authorized: lo publica gerencia al autorizar el precio (CommercialPriceReview::resolve); solo vale con esa autorización.
    $this->entry->operationProperty('publicar', $code, 0, $authorized);
    // Datos que no cuadran: se revisan aquí también, por si se publica sin pasar por el formulario.
    $this->entry->checks()?->beforePublish($code, (string) ($this->actor()['id_empleado'] ?? ''), time(), $authorized);
    $priceReview = $this->priceReview();
    $check = $priceReview->guardPublish($code, $this->actor());
    if ($authorized && empty($check['atypical'])) throw new \InvalidArgumentException('El precio del inmueble #' . $code . ' ya está dentro del rango: publícalo desde Inmuebles.');
    $pdo->beginTransaction();
    try {
      $context = $this->entry->operationProperty('publicar', $code, 0, $authorized);
      $cover = (int) ($this->meta($code, '_thumbnail_id') ?: ($context['cct']['foto_portada'] ?? 0));
      if ($cover <= 0) throw new \InvalidArgumentException('Sube la foto de portada del inmueble antes de publicarlo.');
      if (trim((string) ($context['cct']['tipo_inmueble'] ?? '')) === '') throw new \InvalidArgumentException('Completa la información del inmueble antes de publicarlo.');
      // Un inmueble se publica con su video: el enlace de YouTube es obligatorio (en el post o en el CCT).
      if (trim($this->meta($code, 'video_del_inmueble') ?: (string) ($context['cct']['video'] ?? '')) === '') throw new \InvalidArgumentException('Agrega el enlace del video de YouTube del inmueble antes de publicarlo.');
      $actor = $this->actor();
      $actorId = (string) $actor['id_empleado']; $actorName = trim((string) ($actor['nombre'] ?? ''));
      $now = time(); $date = date('Y-m-d H:i:s', $now);
      $common = ['cct_status'=>'publish', 'cct_author_id'=>$actorId, 'cct_created'=>$date, 'cct_modified'=>$date];
      $this->db->update($this->db->table('posts'), ['post_status'=>'publish', 'post_modified'=>$date, 'post_modified_gmt'=>gmdate('Y-m-d H:i:s', $now)], ['ID'=>$code]);
      // La fecha de publicación es la de la primera vez y no cambia al publicar de nuevo (Reportes cuenta las captaciones
      // con ella); cada publicación queda en el historial. Si solo está en el post o en el CCT, se completa el otro.
      $firstPublished = PropertyUpdateState::timestamp($context['cct']['fecha_publicacion'] ?? null) ?: PropertyUpdateState::timestamp($this->meta($code, 'fecha-publicado'));
      $publishedAt = $firstPublished > 0 ? $firstPublished : $now;
      // Al publicarlo de nuevo se revisaron sus datos: el plazo de actualización empieza hoy, no en la fecha original.
      $renewed = $firstPublished > 0;
      foreach (['estado'=>'Publico', 'fecha-publicado'=>(string) $publishedAt, 'publicado-portales'=>'Si', 'destinador-portales'=>'1'] + ($renewed ? ['fecha-actualizado'=>(string) $now] : []) as $key => $value) $this->setMeta($code, $key, $value);
      if ($context['cct']) $this->update('jet_cct_inmuebles', ['estado'=>'Publico', 'fecha_publicacion'=>$publishedAt, 'cct_modified'=>$date] + ($renewed ? ['fecha_actualizacion'=>$now] : []), ['_ID'=>(int) $context['cct']['_ID']]);
      // Volver a publicar (estaba arrendado, vendido…): la tarea de la captación ya se cerró la primera vez, así que no se
      // toca ni se le repite al cliente la bienvenida.
      $previous = (string) $context['state'];
      // Recibido en el panel inmobiliario (acta de recibo): queda «Por publicar» con por-publicar-origen = Recibido. Es una
      // republicación aunque su estado sea de borrador: no se cierra otra vez la captación ni se da la bienvenida.
      $fromReceipt = $this->meta($code, 'por-publicar-origen') === 'Recibido';
      $republish = CommercialPropertyEntryService::isRepublishState($previous) || $fromReceipt;
      $entered = !$republish && $firstPublished <= 0 ? $now : 0;
      if ($fromReceipt) $this->setMeta($code, 'por-publicar-origen', '');
      $taskId = $republish ? 0 : $context['task_id'];
      $task = $taskId > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID`=?', [$taskId]) : null;
      // La tarea de la captación se cierra como en WordPress (Nueva → Captado, Recaptación → Recaptado).
      $captation = mb_strtolower(trim($this->meta($code, 'tipo-captacion') ?: (string) ($context['cct']['tipo_captacion'] ?? '')));
      $result = str_starts_with($captation, 'recapt') ? 'Recaptado' : ($captation === 'nueva' ? 'Captado' : '');
      if ($task && $result !== '') $this->update('jet_cct_tickets', ['estado'=>'Cerrado', 'estado_comercial'=>$result] + TaskTouch::stamp($now), ['_ID'=>$taskId]);
      $this->insert('jet_cct_historial_del_inmueble', $common + ['fecha'=>$now, 'id_ticket'=>$task ? $taskId : '', 'id_inmueble'=>(string) $code, 'id_empleado'=>$actorId, 'funcionario'=>$actorName,
        'tipo_reporte'=>'Publicado', 'tipo_de_reporte_his'=>'Publicado', 'observacion'=>($fromReceipt ? 'El inmueble se publicó de nuevo: había sido recibido del arrendatario y estaba por publicar.' : ($republish ? 'El inmueble se publicó de nuevo (estaba ' . $previous . ').' : 'El inmueble ha sido publicado.')) . ($authorized ? ' Lo publicó gerencia al autorizar su precio por m².' : '')]);
      $owner = $this->owner($code, $context['cct']);
      // Hook crear-reporte-publicacion: la respuesta de la tarea que ve el cliente.
      if ($task) $this->insert('jet_cct_historial_del_ticket', $common + ['fecha'=>$now, 'id_ticket'=>$taskId, 'id_empleado'=>$actorId, 'nombre'=>$actorName, 'correo'=>(string) ($actor['correo'] ?? ''),
        'celular'=>(string) ($actor['celular'] ?? ''), 'id_inmueble'=>(string) $code, 'fue_editada'=>'Si',
        'respuesta'=>'Cordial saludo, Señor (a) ' . EmailTemplate::e(trim((string) ($owner['nombre'] ?? ''))) . '. </br> </br> Me dirijo a usted con el fin de darle la bienvenida a nuestra inmobiliaria. </br> </br> Su inmueble código <b>' . $code . '</b> ha sido publicado en nuestra página web. </br> </br> Para nosotros es un placer administrar y promocionar su inmueble.']);
      $this->awardPphPoints($code, $task ? $taskId : 0, $actorId, $now);
      // Las solicitudes del propietario de publicar de nuevo este inmueble quedan atendidas.
      $attended = (new CommercialOwnerRequests($this->db))->attend((string) $code, 'publicar', $actorId, $answer);
      $pdo->commit();
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $exception;
    }
    try { $priceReview->markPublished($code, trim((string) ($actor['nombre'] ?? ''))); }
    catch (\Throwable $exception) { error_log('[inmueble:publicar] Revisión de precio: ' . $exception->getMessage()); }
    // Cómo entró la captación, para evaluar su calidad después (Quality\CaptationQuality). Se guarda una vez y no frena nada.
    if ($entered > 0) {
      $property = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo=? LIMIT 1', [(string) $code]) ?? [];
      if ($property !== []) (new Quality\CaptationQuality($this->db))->recordEntry(['piso'=>$this->meta($code, 'piso')] + $property, $check, ['tipo_captacion'=>$this->meta($code, 'tipo-captacion') ?: (string) ($property['tipo_captacion'] ?? ''), 'ticket'=>$taskId, 'video'=>trim($this->meta($code, 'video_del_inmueble') ?: (string) ($property['video'] ?? '')) !== '', 'editor'=>(string) ($actor['id_empleado'] ?? '')], $entered);
    }
    $this->notify('publicar', $code, $actor, ($republish ? 'Publicado de nuevo (estaba ' . $previous . ') en la página web y los portales' : 'Publicado en la página web y los portales') . ($task && $result !== '' ? '; la tarea #' . $taskId . ' quedó cerrada como ' . $result : ''), $attended > 0 ? $answer : '');
    return ['id_inmueble'=>$code, 'message'=>'Inmueble #' . $code . ($republish ? ' publicado de nuevo' : ' publicado') . ($task && $result !== '' ? ' y la tarea #' . $taskId . ' cerrada como ' . $result : '') . '. Los portales lo toman en su próxima sincronización.' . ($attended > 0 ? ' La solicitud del propietario quedó atendida.' : '')];
  }

  /** Revisión del valor por m² con los mismos canales de los avisos de este servicio (en las pruebas, los capturados). */
  private function priceReview(): \SCM\Commercial\PriceReview\CommercialPriceReview
  {
    return new \SCM\Commercial\PriceReview\CommercialPriceReview($this->db, $this->settings, $this->enqueue, $this->whatsapp);
  }

  /**
   * Hook asignar-puntos-efectivo-inmueble: si el inmueble llegó por el Club PPH y aún no dio puntos (punto_pph = No),
   * el aliado suma los puntos de un inmueble efectivo según su membresía (Bronce, Plata, Oro o Platino según sus
   * puntos), con su historial, y el porcentaje del fondo solidario va al fondo PPH y al aliado fundador del fondo.
   */
  private function awardPphPoints(int $code, int $taskId, string $actorId, int $now): void
  {
    if ($this->meta($code, 'procedencia') !== 'Club PPH' || $this->meta($code, 'punto_pph') === 'Si') return;
    $pphId = (int) $this->meta($code, 'id_pph');
    $club = $this->db->table('jet_cct_club_pph');
    $pph = $pphId > 0 ? $this->db->getRow('SELECT * FROM `' . $club . '` WHERE `_ID`=?', [$pphId]) : null;
    $rules = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_puntos_pph') . '` LIMIT 1');
    if (!$pph || !$rules) { error_log('[inmueble:publicar] Sin aliado PPH o sin parámetros de puntos para el inmueble ' . $code . '.'); return; }
    $total = is_numeric($pph['total_puntos'] ?? null) ? (float) $pph['total_puntos'] : 0.0;
    $number = static fn(string $key): float => is_numeric($rules[$key] ?? null) ? (float) $rules[$key] : 0.0;
    $membership = $total < $number('limite_bronce') ? 'Bronce' : ($total < $number('limite_plata') ? 'Plata' : ($total < $number('limite_oro') ? 'Oro' : 'Platino'));
    $base = $number('cantidad_inmueble_efectivo');
    $points = match ($membership) { 'Plata'=>ceil($base * $number('porcentaje_plata')), 'Oro'=>ceil($base * $number('porcentaje_oro')), 'Platino'=>ceil($base * $number('porcentaje_platino')), default=>$base };
    $fund = $points * ($number('tasa_fondo_solidario') / 100);
    $common = ['cct_status'=>'publish', 'cct_author_id'=>$actorId, 'cct_created'=>date('Y-m-d H:i:s', $now), 'cct_modified'=>date('Y-m-d H:i:s', $now)];
    $this->update('jet_cct_club_pph', ['total_puntos'=>$total + $points, 'membresia'=>$membership, 'fecha_actividad'=>$now], ['_ID'=>$pphId]);
    $this->insert('jet_cct_historial_puntos_pph', $common + ['fecha'=>$now, 'tipo_punto'=>'Inmueble', 'cantidad'=>$points, 'efectivo'=>'Si', 'id_pph'=>$pphId, 'tarjeta_pph'=>(string) ($pph['tarjeta_bienvenida'] ?? ''), 'nombre'=>(string) ($pph['nombre'] ?? ''), 'id_inmueble'=>(string) $code, 'id_ticket'=>$taskId ?: '']);
    $this->insert('jet_cct_historial_fondos_pph', $common + ['fecha'=>$now, 'tipo_punto'=>'Inmueble', 'cantidad'=>$points, 'fondo'=>$fund, 'nombre'=>(string) ($pph['nombre'] ?? ''), 'id_pph'=>$pphId, 'tarjeta_pph'=>(string) ($pph['tarjeta_bienvenida'] ?? '')]);
    $this->update('jet_cct_puntos_pph', ['fondo_pph'=>$number('fondo_pph') + $fund], ['_ID'=>(int) $rules['_ID']]);
    $founder = (float) $this->db->getVar('SELECT puntos_fondo FROM `' . $club . '` WHERE `_ID`=?', [self::PPH_FUND_FOUNDER]);
    $this->update('jet_cct_club_pph', ['puntos_fondo'=>$founder + $fund], ['_ID'=>self::PPH_FUND_FOUNDER]);
    $this->setMeta($code, 'punto_pph', 'Si');
  }

  /**
   * Avisos de actualizar y publicar: propietario (correo y WhatsApp, salvo que bloqueó el canal en su ficha), y el
   * consultor/a asignado, quien ingresó el inmueble y Notificaciones internas (correo y WhatsApp; quien lo hizo no
   * recibe su propio WhatsApp). $detail: qué se actualizó, o cómo quedó la publicación. $answer: la respuesta a la
   * solicitud del propietario, en su correo.
   */
  private function notify(string $operation, int $code, array $actor, string $detail, string $answer = ''): void
  {
    $cct = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo=? LIMIT 1', [$code]) ?? [];
    $consultant = $this->employee(trim($this->meta($code, 'id_empleado')) ?: (string) ($cct['id_funcionario'] ?? '')) ?? [];
    $owner = $this->owner($code, $cct);
    $ownerName = trim((string) ($owner['nombre'] ?? ''));
    $e = static fn(string $value): string => EmailTemplate::e($value);
    $p = static fn(string $html): string => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
    $closing = $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
    $published = $operation === 'publicar';
    $subject = 'Inmueble #' . $code . ($published ? ' publicado' : ' actualizado');
    $view = ['url'=>self::PROPERTY_URL . $code, 'label'=>$published ? 'Ver mi inmueble publicado' : 'Ver el inmueble'];
    $by = trim((string) ($actor['nombre'] ?? ''));
    $key = self::EVENTS[$operation] . ':' . $code . ':' . date('YmdHi');
    $change = !$published && $detail !== '' ? $p('Se actualizó: <b>' . $e($detail) . '</b>') : '';
    $line = CommercialCallsNotifier::contactLine(['nombre_empleado'=>(string) ($consultant['nombre'] ?? ''), 'correo_empleado'=>(string) ($consultant['correo'] ?? ''), 'celular_empleado'=>(string) ($consultant['celular'] ?? '')]);

    // Propietario.
    if ((int) ($owner['bloqueo_email'] ?? 0) !== 1 && filter_var((string) ($owner['correo'] ?? ''), FILTER_VALIDATE_EMAIL)) {
      $terms = $published ? ($this->terms)() : null;
      $attachments = $terms !== null && is_file($terms) && filesize($terms) <= self::MAX_ATTACHMENT ? [['path'=>$terms, 'name'=>PromotionTermsPdf::FILENAME]] : [];
      $intro = $published
        ? $p('Nuestro equipo publicó su inmueble <b>#' . $e((string) $code) . '</b> y desde hoy inicia su promoción comercial, sin costo para usted.') . $p('Lo mostramos en nuestra página web y en portales especializados (Fincaraíz, Ciencuadras, Proppit), con seguimiento de interesados, coordinación de visitas y acompañamiento en la negociación.')
          . $p(($attachments !== [] ? 'Le adjuntamos' : 'Le compartimos') . ' los <b>términos y condiciones de publicación, comercialización y administración inmobiliaria</b>.')
        : $p('Su inmueble <b>#' . $e((string) $code) . '</b> fue actualizado por ' . $e($by) . '.') . $change;
      $buttons = [$view];
      if ($published) $buttons[] = ['url'=>PromotionTermsPdf::url(), 'label'=>'Términos y condiciones'];
      $buttons[] = ['url'=>CommercialPropertyOwnerService::OWNER_PORTAL, 'label'=>'Entrar a mi menú de propietario'];
      $this->mail((string) $owner['correo'], $subject, 'Apreciado/a ' . $ownerName,
        $intro . CommercialOwnerRequests::answerHtml($answer) . $p('<b>Su consultor/a asignado es</b> ' . $e($line) . '.') . $p('En su <b>menú de propietario</b> puede consultar la información de sus inmuebles (usuario y contraseña: su número de documento).') . $closing,
        $key . ':propietario', $buttons, $attachments);
    }
    if ((int) ($owner['bloqueo_whatsapp'] ?? 0) !== 1) {
      $indicative = (string) preg_replace('/\D+/', '', (string) ($owner['indicativo'] ?? '')) ?: '57';
      $values = $published ? [$ownerName ?: 'propietario/a', (string) $code, $line] : [$ownerName ?: 'propietario/a', (string) $code, $detail ?: 'Información del inmueble', $line];
      $header = $published ? ['type'=>'header', 'parameters'=>[['type'=>'document', 'document'=>['link'=>PromotionTermsPdf::url(), 'filename'=>PromotionTermsPdf::FILENAME]]]] : null;
      $this->whatsappTo((string) ($owner['celular'] ?? ''), $indicative, self::TEMPLATE_OWNER[$operation], $values, (string) $code, $key . ':propietario:whatsapp', $header);
    }

    // Funcionarios: consultor/a asignado, quien ingresó el inmueble y Notificaciones internas.
    $people = [];
    foreach ([$consultant, $this->entrant($code)] as $person) {
      $id = trim((string) ($person['id_empleado'] ?? ''));
      if ($id !== '') $people[$id] ??= ['id'=>$id, 'nombre'=>trim((string) ($person['nombre'] ?? '')), 'correo'=>trim((string) ($person['correo'] ?? '')), 'celular'=>trim((string) ($person['celular'] ?? '')), 'directo'=>true];
    }
    $internal = new CommercialInternalNotifications($this->db, $this->settings);
    $copyMail = $internal->sends(self::EVENTS[$operation], 'correo');
    $copyWhatsApp = $internal->sends(self::EVENTS[$operation], 'whatsapp');
    foreach ($internal->recipients(self::EVENTS[$operation]) as $person) $people[$person['id']] ??= $person + ['directo'=>false];
    $staff = $p('El inmueble <b>#' . $e((string) $code) . '</b>' . ($ownerName !== '' ? ' del propietario <b>' . $e($ownerName) . '</b>' : '') . ' fue ' . ($published ? 'publicado' : 'actualizado') . ' por <b>' . $e($by) . '</b>.')
      . ($detail !== '' ? $p(($published ? '' : 'Se actualizó: ') . '<b>' . $e($detail) . '</b>.') : '') . $closing;
    $staffButtons = [$view, ['url'=>(defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '') . '/?tab=inmuebles', 'label'=>'Ver el portafolio']];
    // Un solo correo: el consultor/a y quien lo ingresó como destinatarios principales y los marcados en copia.
    $mails = [];
    foreach ($people as $person) {
      if (filter_var($person['correo'], FILTER_VALIDATE_EMAIL) && ($person['directo'] || $copyMail)) $mails[strtolower($person['correo'])] = $person['correo'];
    }
    if ($mails !== []) $this->mail(array_values($mails), $subject, $published ? 'Inmueble publicado' : 'Inmueble actualizado', $staff, $key . ':funcionarios', $staffButtons);
    $actorId = trim((string) ($actor['id_empleado'] ?? ''));
    foreach ($people as $person) {
      if ($person['id'] === $actorId || (!$person['directo'] && !$copyWhatsApp)) continue;
      $this->whatsappTo($person['celular'], '57', self::TEMPLATE_STAFF, [trim((string) strtok($person['nombre'], ' ')) ?: 'equipo', (string) $code, $ownerName ?: 'sin nombre', $published ? 'publicado' : 'actualizado', $by ?: 'el equipo comercial', $detail ?: 'Sin observaciones'],
        (string) $code, $key . ':funcionario:' . $person['id'] . ':whatsapp');
    }
  }

  /**
   * @param string|list<string> $to
   * @param list<array{url:string,label:string}> $buttons
   * @param list<array{path:string,name:string}> $attachments
   */
  private function mail($to, string $subject, string $title, string $body, string $dedupe, array $buttons, array $attachments = []): void
  {
    if ($to === [] || $to === '') return;
    $html = str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render($title, $body . '<div style="text-align:center;">' . EmailTemplate::buttons($buttons) . '</div>'));
    $options = ['source_module'=>'inmuebles', 'provider'=>'email_smtp', 'dedupe_key'=>$dedupe];
    if ($attachments !== []) $options['payload'] = ['attachments'=>$attachments];
    try { ($this->enqueue)($to, $subject, $html, $options); }
    catch (\Throwable $exception) { error_log('[inmuebles:correo] ' . $exception->getMessage()); }
  }

  /**
   * @param list<string> $values Variables del cuerpo: Meta no acepta vacíos, saltos de línea ni textos muy largos.
   * @param array<string,mixed>|null $header
   */
  private function whatsappTo(string $rawPhone, string $country, string $template, array $values, string $buttonValue, string $dedupe, ?array $header = null): void
  {
    $phone = CommercialCallsNotifier::phone($rawPhone, $country);
    if ($phone === '') return;
    $parameters = array_map(static function (string $value): array {
      $text = trim((string) preg_replace('/\s+/u', ' ', $value));
      return ['type'=>'text', 'text'=>$text !== '' ? mb_substr($text, 0, 180) : '-'];
    }, $values);
    $components = array_values(array_filter([$header, ['type'=>'body', 'parameters'=>$parameters], ['type'=>'button', 'sub_type'=>'url', 'index'=>'0', 'parameters'=>[['type'=>'text', 'text'=>$buttonValue]]]]));
    try { ($this->whatsapp)($phone, $template, $components, ['source_module'=>'inmuebles-whatsapp', 'dedupe_key'=>$dedupe, 'priority'=>100, 'template_language'=>CommercialCallsNotifier::TEMPLATE_LANGUAGE]); }
    catch (\Throwable $exception) { error_log('[inmuebles:whatsapp] ' . $exception->getMessage()); }
  }

  /**
   * Quien ingresó el inmueble: el funcionario de su historial de captación (el post_author de WordPress es el usuario de
   * WordPress, no el id_empleado, así que no sirve). Sin ese historial, solo avisa al consultor/a asignado.
   * @return array<string,mixed>
   */
  private function entrant(int $code): array
  {
    if ($this->columns('jet_cct_historial_del_inmueble') === []) return [];
    $id = trim((string) $this->db->getVar('SELECT id_empleado FROM `' . $this->db->table('jet_cct_historial_del_inmueble') . '` WHERE id_inmueble=? AND tipo_reporte IN (?,?) ORDER BY `_ID` ASC LIMIT 1', [(string) $code, 'Captación', 'Captacion']));
    return $this->employee($id) ?? [];
  }

  /** @return array<string,mixed> */
  private function owner(int $code, array $cct): array
  {
    $ownerId = trim($this->meta($code, 'id_propietario')) ?: trim((string) ($cct['id_propietario'] ?? ''));
    return ctype_digit($ownerId) ? ($this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_propietarios') . '` WHERE `_ID` = ?', [(int) $ownerId]) ?? []) : [];
  }

  /** @return array<string,mixed> */
  private function actor(): array
  {
    $actor = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE `_ID`=?', [Auth::userId()]);
    if (!$actor || trim((string) $actor['id_empleado']) === '') throw new \RuntimeException('No se pudo identificar al funcionario.');
    return $actor;
  }

  /** @return array<string,mixed>|null */
  private function employee(string $id): ?array
  {
    return $id === '' ? null : $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(id_empleado)=? LIMIT 1', [$id]);
  }

  private function receipts(): string
  {
    (new PropertyChangeLog($this->db))->install();
    $this->entry->typeData()?->install();
    $receipt = $this->db->table('scm_property_entry_requests');
    $mysql = $this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if (!$mysql || !$this->db->getVar('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$receipt])) $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $receipt . '` (request_id VARCHAR(32) PRIMARY KEY,user_id BIGINT NOT NULL,ticket_id BIGINT NOT NULL,property_id BIGINT NOT NULL DEFAULT 0,created_at VARCHAR(19) NOT NULL)' . ($mysql ? ' ENGINE=InnoDB' : ''));
    return $receipt;
  }

  private function meta(int $post, string $key): string
  {
    return (string) $this->db->getVar('SELECT meta_value FROM `' . $this->db->table('postmeta') . '` WHERE post_id = ? AND meta_key = ? ORDER BY meta_id DESC LIMIT 1', [$post, $key]);
  }

  private function setMeta(int $post, string $key, string $value): void
  {
    $table = $this->db->table('postmeta');
    $id = (int) $this->db->getVar('SELECT meta_id FROM `' . $table . '` WHERE post_id = ? AND meta_key = ? ORDER BY meta_id DESC LIMIT 1', [$post, $key]);
    if ($id > 0) $this->db->update($table, ['meta_value'=>$value], ['meta_id'=>$id]);
    else $this->db->insert($table, ['post_id'=>$post, 'meta_key'=>$key, 'meta_value'=>$value]);
  }

  /** Solo las columnas que existan (las tablas de WordPress cambian entre instalaciones). */
  private function insert(string $name, array $row): void
  {
    $columns = $this->columns($name);
    if ($columns !== []) $this->db->insert($this->db->table($name), array_intersect_key($row, array_flip($columns)));
  }

  private function update(string $name, array $row, array $where): void
  {
    $columns = $this->columns($name);
    $row = array_intersect_key($row, array_flip($columns));
    if ($row !== []) $this->db->update($this->db->table($name), $row, $where);
  }

  /** @return list<string> */
  private function columns(string $name): array
  {
    if (!isset($this->columns[$name])) {
      $table = $this->db->table($name);
      try {
        $this->columns[$name] = array_map('strval', $this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
          ? array_column($this->db->getResults('PRAGMA table_info(`' . $table . '`)'), 'name')
          : $this->db->getCol('SHOW COLUMNS FROM `' . $table . '`'));
      } catch (\Throwable) { $this->columns[$name] = []; }
    }
    return $this->columns[$name];
  }
}
