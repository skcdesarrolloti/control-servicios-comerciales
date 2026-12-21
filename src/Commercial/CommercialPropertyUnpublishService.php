<?php

declare(strict_types=1);

namespace SCM\Commercial;

use PDO;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;

/**
 * Despublicar inmueble desde el listado de Inmuebles, como el formulario "Despublicar inmueble" de JetFormBuilder:
 * estado de despublicación (Arrendado, Desistido, Ocupado, Vendido o Vetado), motivo (glosario 343), información
 * adicional y evidencia. Actualiza el post (estado, fechas, contador de actualizaciones, publicado-portales = No), el
 * CCT del inmueble, el historial y el registro de despublicaciones, y avisa al propietario, al consultor/a del
 * inmueble y a los funcionarios marcados en Notificaciones internas. Los portales lo retiran solos: sus sincronizaciones
 * automáticas (portales-sucasa) leen el estado del inmueble.
 *
 * Si se arrendó o se vendió (AGENCY_STATES) o el motivo dice que fue con otra inmobiliaria, se puede decir con cuál
 * (CompetitorAgencies, opcional): queda en la despublicación (inmobiliaria_competencia), en el historial y en el aviso
 * interno.
 */
final class CommercialPropertyUnpublishService
{
  public const STATES = ['Arrendado', 'Desistido', 'Ocupado', 'Vendido', 'Vetado'];
  public const GLOSSARY_REASON = 343;
  public const PUBLISHED = ['Publico', 'Público', 'Publicado'];
  public const EVENT = 'inmueble_despublicado';
  /** Estados en los que se pregunta con qué inmobiliaria se hizo el negocio. */
  public const AGENCY_STATES = ['Arrendado', 'Vendido'];

  /** @var array<string,list<string>> */
  private array $columns = [];
  /** @var callable(string|list<string>,string,string,array<string,mixed>):void */
  private $enqueue;

  /** @param (callable(string|list<string>,string,string,array<string,mixed>):void)|null $enqueue */
  public function __construct(private Database $db, private CommercialAccessPolicy $policy, private Settings $settings, ?callable $enqueue = null)
  {
    $this->enqueue = $enqueue ?? [new EmailQueue($db), 'enqueue'];
  }

  /** @return array{estados:list<string>,motivos:list<array{value:string,label:string}>,inmobiliarias:list<string>,estados_inmobiliaria:list<string>,patron_inmobiliaria:string} */
  public function options(): array
  {
    $raw = $this->db->getVar('SELECT meta_fields FROM `' . $this->db->table('jet_post_types') . '` WHERE id = ? AND status = ?', [self::GLOSSARY_REASON, 'glossary']);
    $items = @unserialize((string) $raw, ['allowed_classes'=>false]);
    $reasons = [];
    foreach (is_array($items) ? $items : [] as $item) {
      if (is_array($item) && is_scalar($item['value'] ?? null) && trim((string) $item['value']) !== '') $reasons[] = ['value'=>(string) $item['value'], 'label'=>(string) (is_scalar($item['label'] ?? null) ? $item['label'] : $item['value'])];
    }
    return ['estados'=>self::STATES, 'motivos'=>$reasons, 'inmobiliarias'=>CompetitorAgencies::names($this->db), 'estados_inmobiliaria'=>self::AGENCY_STATES, 'patron_inmobiliaria'=>CompetitorAgencies::PATTERN];
  }

  /**
   * Se despublica un inmueble público o un borrador de Negocio desistido (el propietario ya no sigue: se arrendó, se
   * vendió, desistió…), que si no se quedaría en esa lista para siempre.
   * @param callable():bool $isDesistedDraft
   */
  public static function canUnpublishState(string $state, callable $isDesistedDraft): bool
  {
    $state = trim($state);
    if (in_array($state, self::PUBLISHED, true)) return true;
    return in_array($state, CommercialPropertiesRepository::STATUSES_PENDING, true) && $isDesistedDraft();
  }

  /**
   * El inmueble que se puede despublicar: público (o borrador de Negocio desistido) y, si el cargo no ve todo el
   * inventario, suyo.
   * @return array<string,mixed>
   */
  public function property(string $code): array
  {
    if (!$this->policy->canView('inmuebles') || !$this->policy->canAct('inmueble_despublicar')) throw new CommercialSignAccessDenied('No tienes permiso para despublicar inmuebles.');
    $code = trim($code);
    $row = ctype_digit($code) ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo = ? LIMIT 1', [$code]) : null;
    if (!$row) throw new \InvalidArgumentException('No se encontró el inmueble.');
    if (!self::canUnpublishState((string) ($row['estado'] ?? ''), fn(): bool => (new CommercialPropertiesRepository($this->db))->isDesistedDraft($code))) throw new \InvalidArgumentException('Solo se despublican inmuebles públicos o en Negocio desistido: el #' . $code . ' está en "' . trim((string) ($row['estado'] ?? 'sin estado')) . '".');
    return $row;
  }

  /**
   * @param array<string,mixed> $input
   * @param (callable():array{url:string})|null $storeEvidence Guarda la foto de evidencia (opcional).
   * @return array{codigo:string,estado:string,message:string}
   */
  public function unpublish(string $code, array $input, ?callable $storeEvidence = null): array
  {
    $property = $this->property($code);
    $code = (string) $property['codigo'];
    $v = static fn(string $key): string => trim(strip_tags((string) (is_scalar($input[$key] ?? null) ? $input[$key] : '')));
    $state = $v('estado');
    if (!in_array($state, self::STATES, true)) throw new \InvalidArgumentException('Elige el estado con el que se despublica el inmueble.');
    $reason = $v('motivo');
    if (!in_array($reason, array_column($this->options()['motivos'], 'value'), true)) throw new \InvalidArgumentException('Elige el motivo de la despublicación.');
    $notes = mb_substr($v('informacion'), 0, 2000);
    $answer = CommercialOwnerRequests::cleanAnswer($input['solicitud_respuesta'] ?? '');
    $asksAgency = in_array($state, self::AGENCY_STATES, true) || CompetitorAgencies::asked($reason);
    if ($asksAgency) {
      $typed = is_array($input['inmobiliaria'] ?? null) ? reset($input['inmobiliaria']) : ($input['inmobiliaria'] ?? '');
      if (is_scalar($typed) && mb_strlen(trim((string) $typed), 'UTF-8') > CompetitorAgencies::MAX) throw new \InvalidArgumentException('El nombre de la inmobiliaria admite hasta ' . CompetitorAgencies::MAX . ' caracteres.');
    }
    $evidence = $storeEvidence ? (string) $storeEvidence()['url'] : '';

    $employee = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE `_ID` = ?', [Auth::userId()]);
    if (!$employee || trim((string) $employee['id_empleado']) === '') throw new \RuntimeException('No se pudo identificar al funcionario.');
    $employeeId = (string) $employee['id_empleado']; $employeeName = trim((string) ($employee['nombre'] ?? Auth::user()));
    $now = time(); $date = date('Y-m-d H:i:s', $now);
    $post = (int) $code;
    $updates = (int) $this->meta($post, 'actualizaciones') + 1;

    $pdo = $this->db->pdo(); $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
      // Con qué inmobiliaria (opcional): la del catálogo o, si es nueva, agregada a él.
      $agency = $asksAgency ? CompetitorAgencies::resolve($this->db, $input['inmobiliaria'] ?? '', $employeeId) : '';
      foreach (['estado'=>$state, 'fecha-actualizado'=>(string) $now, 'fecha-despublicado'=>(string) $now, 'actualizaciones'=>(string) $updates,
        'actualizado-por-nombre'=>$employeeName, 'actualizado_por'=>$employeeId, 'observacion-despublicacion'=>$reason, 'publicado-portales'=>'No'] as $key => $value) $this->setMeta($post, $key, $value);
      $this->db->update($this->db->table('jet_cct_inmuebles'), array_intersect_key(['estado'=>$state, 'cct_modified'=>$date], array_flip($this->columns('jet_cct_inmuebles'))), ['_ID'=>(int) $property['_ID']]);
      $this->db->insert($this->db->table('jet_cct_historial_del_inmueble'), array_intersect_key([
        'cct_status'=>'publish', 'cct_author_id'=>$employeeId, 'cct_created'=>$date, 'cct_modified'=>$date, 'fecha'=>$now, 'id_inmueble'=>$code,
        'id_empleado'=>$employeeId, 'funcionario'=>$employeeName, 'tipo_reporte'=>'Despublicado', 'tipo_de_reporte_his'=>'Despublicado',
        'observacion'=>'El inmueble ha sido despublicado como ' . $state . '. Motivo: ' . $reason . '.' . ($agency !== '' ? ' Inmobiliaria: ' . $agency . '.' : '') . ($notes !== '' ? ' ' . $notes : ''),
      ], array_flip($this->columns('jet_cct_historial_del_inmueble'))));
      $record = ['cct_status'=>'publish', 'cct_author_id'=>$employeeId, 'cct_created'=>$date, 'cct_modified'=>$date, 'id_inmueble'=>$code, 'fecha'=>$now,
        'actualizaciones'=>$updates, 'empleado'=>$employeeName, 'id_empleado'=>$employeeId, 'observacion_despublicacion'=>$reason, 'estado'=>$state,
        'evidencia_texto'=>$notes, 'evidencia_imagen'=>$evidence, 'id_empleado_dueno'=>(string) ($property['id_funcionario'] ?? ''),
        'tipo_publicacion'=>(string) ($property['tipo_inmueble'] ?? ''), 'categoria_publicacion'=>(string) ($property['tipo_negocio'] ?? ''), 'destinacion_publicacion'=>(string) ($property['destinacion'] ?? ''), CompetitorAgencies::COLUMN=>$agency];
      $columns = $this->columns('jet_cct_despublicaciones');
      if ($columns !== []) $this->db->insert($this->db->table('jet_cct_despublicaciones'), array_intersect_key($record, array_flip($columns)));
      // Las solicitudes del propietario de retirar o actualizar este inmueble quedan atendidas, con la respuesta si se escribió.
      $attended = (new CommercialOwnerRequests($this->db))->attend($code, 'despublicar', $employeeId, $answer);
      if ($own) $pdo->commit();
    } catch (\Throwable $error) {
      if ($own) $pdo->rollBack();
      throw $error;
    }
    $this->notify($property, $state, $reason, $notes, $employeeName, $agency, $attended > 0 ? $answer : '');
    return ['codigo'=>$code, 'estado'=>$state, 'message'=>'Inmueble #' . $code . ' despublicado como ' . $state . '. Los portales lo retiran en su próxima sincronización.' . ($attended > 0 ? ' La solicitud del propietario quedó atendida.' : '')];
  }

  /** Avisos (cola de shared-notifications): propietario, consultor/a del inmueble y funcionarios de Notificaciones internas. */
  private function notify(array $property, string $state, string $reason, string $notes, string $by, string $agency = '', string $answer = ''): void
  {
    $code = (string) $property['codigo'];
    $e = static fn(string $value): string => EmailTemplate::e($value);
    $p = static fn(string $html): string => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
    $consultant = $this->db->getRow('SELECT nombre, correo, celular FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE id_empleado = ? LIMIT 1', [(string) ($property['id_funcionario'] ?? '')]) ?? [];
    $ownerId = trim((string) ($property['id_propietario'] ?? '')) ?: $this->meta((int) $code, 'id_propietario');
    $owner = ctype_digit($ownerId) ? ($this->db->getRow('SELECT nombre, correo FROM `' . $this->db->table('jet_cct_propietarios') . '` WHERE `_ID` = ?', [(int) $ownerId]) ?? []) : [];
    $detail = $p('Estado: <b>' . $e($state) . '</b> · Motivo: <b>' . $e($reason) . '</b>') . ($notes !== '' ? $p($e($notes)) : '');
    $closing = $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
    $send = function ($to, string $subject, string $title, string $body, string $dedupe, array $buttons = []): void {
      if ($to === [] || $to === '') return;
      $html = str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render($title, $body . ($buttons ? '<div style="text-align:center;">' . EmailTemplate::buttons($buttons) . '</div>' : '')));
      try { ($this->enqueue)($to, $subject, $html, ['source_module'=>'inmuebles', 'provider'=>'email_smtp', 'dedupe_key'=>$dedupe]); }
      catch (\Throwable $exception) { error_log('[inmueble:despublicado] ' . $exception->getMessage()); }
    };
    $key = 'inmueble_despublicado:' . $code . ':' . date('YmdHi');
    if (filter_var((string) ($owner['correo'] ?? ''), FILTER_VALIDATE_EMAIL)) {
      $line = \SCM\Commercial\Calls\CommercialCallsNotifier::contactLine(['nombre_empleado'=>(string) ($consultant['nombre'] ?? ''), 'correo_empleado'=>(string) ($consultant['correo'] ?? ''), 'celular_empleado'=>(string) ($consultant['celular'] ?? '')]);
      $send((string) $owner['correo'], 'Inmueble #' . $code . ' despublicado', 'Apreciado/a ' . trim((string) ($owner['nombre'] ?? '')),
        $p('Su inmueble <b>#' . $e($code) . '</b> fue despublicado de nuestra plataforma.') . $detail . CommercialOwnerRequests::answerHtml($answer) . $p('<b>Su consultor/a asignado es</b> ' . $e($line) . '.') . $p('Recuerde que en su <b>menú de propietario</b> puede consultar la información de sus inmuebles (usuario y contraseña: su número de documento).') . $closing,
        $key . ':propietario', [['url'=>CommercialPropertyOwnerService::OWNER_PORTAL, 'label'=>'Entrar a mi menú de propietario']]);
    }
    // La inmobiliaria con la que se hizo el negocio va solo en el aviso interno.
    $staffBody = $p('El inmueble <b>#' . $e($code) . '</b> fue despublicado por <b>' . $e($by) . '</b>.') . $detail . ($agency !== '' ? $p('Inmobiliaria: <b>' . $e($agency) . '</b>') : '') . $closing;
    // Un solo correo: el consultor/a como destinatario y los marcados en Notificaciones internas en copia.
    $staff = array_values(array_filter(array_merge([(string) ($consultant['correo'] ?? '')], (new CommercialInternalNotifications($this->db, $this->settings))->emails(self::EVENT)), static fn(string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false));
    if ($staff !== []) $send($staff, 'Inmueble #' . $code . ' despublicado', 'Inmueble despublicado', $staffBody, $key . ':funcionarios');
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
