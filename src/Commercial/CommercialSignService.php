<?php

declare(strict_types=1);

namespace SCM\Commercial;

use PDO;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmailTemplate;

/** Native counterpart of the two JetFormBuilder forms and their business hooks. */
final class CommercialSignService
{
  /**
   * Fila de jet_cct_confi_sistema con los id_empleado (separados por coma) que cobran cada retoque a valor_aviso; los
   * demás no generan reporte de pago por sus retoques. Se cambia en Configuración › Inmuebles › Avisos en fachada.
   */
  public const PER_SIGN_SETTING = 'avisos_cobran_por_aviso';
  /** Mientras no se guarde la configuración, el único funcionario que cobraba por aviso. */
  public const PER_SIGN_DEFAULT = ['2038'];

  /**
   * Margen (metros) desde el cual la ubicación no viene del GPS sino de la estimación por red del navegador (computador
   * o GPS apagado). Se acepta igual, pero se avisa para revisarla en el mapa.
   */
  public const MAX_GPS_METERS = 100;

  /** Evento de Configuración › Notificaciones internas para la copia de cada aviso registrado. */
  public const INTERNAL_EVENT = 'aviso_registrado';

  /** @param Settings|null $settings Configuración del panel (Notificaciones internas); sin ella van los correos de siempre. */
  public function __construct(private Database $db, private CommercialAccessPolicy $policy, private array $config = [], private ?Settings $settings = null) {}

  /** @return list<string> id_empleado que cobran por aviso. */
  public static function perSignEmployees(Database $db): array
  {
    $raw = $db->getVar('SELECT valor FROM `' . $db->table('jet_cct_confi_sistema') . '` WHERE funcion = ? ORDER BY _ID DESC LIMIT 1', [self::PER_SIGN_SETTING]);
    if ($raw === null) return self::PER_SIGN_DEFAULT;
    return array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $raw)), static fn(string $id): bool => $id !== '')));
  }

  public function authorize(): void
  {
    if (!$this->policy->canView('anadir_aviso') || !$this->policy->canAct('registrar_aviso')) {
      throw new CommercialSignAccessDenied('No tienes permiso para registrar avisos.');
    }
  }

  public function options(): array
  {
    $out = [];
    $fields = ['tipo_inmueble'=>783, 'categoria'=>784, 'promocionado_por'=>161, 'razon'=>940];
    $placeholders = implode(',', array_fill(0, count($fields), '?'));
    $rows = $this->db->getResults('SELECT id, meta_fields FROM `' . $this->db->table('jet_post_types') . '` WHERE status = ? AND id IN (' . $placeholders . ')', ['glossary', ...array_values($fields)]);
    $glossaries = [];
    foreach ($rows as $row) {
      // JetEngine stores glossary choices as a serialized PHP array in meta_fields.
      $items = @unserialize((string) $row['meta_fields'], ['allowed_classes' => false]);
      if (is_array($items)) $glossaries[(int) $row['id']] = $items;
    }
    foreach ($fields as $field => $id) {
      $out[$field] = [];
      foreach ($glossaries[$id] ?? [] as $item) {
        if (!is_array($item) || !is_scalar($item['value'] ?? null) || (string) $item['value'] === '') continue;
        $value = (string) $item['value'];
        $label = $item['label'] ?? $value;
        if (!is_scalar($label)) continue;
        $out[$field][] = ['value'=>$value, 'label'=>(string) $label];
      }
    }
    $out['barrio'] = $this->db->getResults('SELECT _ID, barrio, ciudad, ruta_asignada FROM `' . $this->db->table('jet_cct_barrios') . '` ORDER BY barrio, ciudad');
    $out['competencia'] = $this->db->getResults('SELECT inmobiliaria FROM `' . $this->db->table('jet_cct_inmobiliarias') . '` ORDER BY inmobiliaria');
    return $out;
  }

  public function lookup(int $ticketId, string $code): array
  {
    $this->authorize();
    // Sin tarea (0): un retoque, que no la necesita. El aviso nuevo la exige en validate().
    $ticket = $ticketId === 0 ? [] : $this->ticket($ticketId);
    if (!preg_match('/^[1-9][0-9]*$/D', $code)) throw new \InvalidArgumentException('Escribe un código de inmueble válido.');
    $property = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo = ? LIMIT 1' . $this->writeLock(), [$code]);
    if (!$property) throw new \InvalidArgumentException('No se encontró el inmueble.');
    if ($ticket === []) return ['ticket'=>null, 'property'=>array_intersect_key($property, array_flip(['codigo','direccion','barrio','ciudad','ruta','punto_referencia','tipo_inmueble','tipo_negocio','destinacion','ubicacion_google_maps']))];
    $linked = trim((string) ($ticket['id_inmueble'] ?? ''), " \t\n\r\0\x0B\"[]");
    if (ctype_digit($linked) && (int) $linked > 0 && $linked !== $code && $linked !== (string) $property['_ID']) {
      throw new \InvalidArgumentException('El inmueble no corresponde a la tarea seleccionada.');
    }
    return ['ticket'=>['_ID'=>$ticket['_ID'], 'asunto'=>$ticket['asunto'] ?? ''], 'property'=>self::withTaskData(array_intersect_key($property, array_flip(['codigo','direccion','barrio','ciudad','ruta','punto_referencia','tipo_inmueble','tipo_negocio','destinacion','ubicacion_google_maps'])), $ticket)];
  }

  /**
   * Un código adelantado todavía no tiene barrio, tipo ni negocio en jet_cct_inmuebles: el aviso nuevo los toma de la
   * tarea (vienen de la llamada; el negocio, de "Ofrece su inmueble para…" de la descripción). Lo del inmueble manda.
   * @param array<string,mixed> $property
   * @param array<string,mixed> $ticket
   * @return array<string,mixed>
   */
  public static function withTaskData(array $property, array $ticket): array
  {
    $description = mb_strtolower(trim((string) ($ticket['descripcion'] ?? '')));
    $deal = match (true) {
      str_starts_with($description, 'ofrece su inmueble para arrendar o vender') => 'Arriendo/Venta',
      str_starts_with($description, 'ofrece su inmueble para arrendar') => 'Arriendo',
      str_starts_with($description, 'ofrece su inmueble para vender') => 'Venta',
      default => '',
    };
    foreach (['barrio' => trim((string) ($ticket['barrio'] ?? '')), 'tipo_inmueble' => trim((string) ($ticket['tipo_inmueble'] ?? '')), 'tipo_negocio' => $deal, 'direccion' => trim((string) ($ticket['direccion'] ?? ''))] as $key => $value) {
      if (trim((string) ($property[$key] ?? '')) === '' && $value !== '') $property[$key] = $value;
    }
    return $property;
  }

  public function taskContext(int $ticketId): array
  {
    $this->authorize();
    if (!$this->policy->canAct('ver_ticket')) throw new CommercialSignAccessDenied('No tienes permiso para ver esta tarea.');
    $ticket = $this->ticket($ticketId);
    $code = trim((string) ($ticket['id_inmueble'] ?? ''), " \t\n\r\0\x0B\"[]");
    if ((int) ($ticket['id_inmueble_data'] ?? 0) > 0) {
      $code = (string) ($this->db->getVar('SELECT codigo FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE _ID=?', [(int) $ticket['id_inmueble_data']]) ?? $code);
    }
    return ['id_ticket'=>$ticketId,'id_inmueble'=>ctype_digit($code) ? $code : ''];
  }

  /**
   * Aviso registrado en la tarea, para «Ver aviso» en la tarea y su historial. Sin $signId, el último aviso nuevo (una
   * tarea lleva un solo aviso nuevo). Solo devuelve avisos de esa tarea (por su _ID o su número). Incluye la ubicación
   * capturada al guardarlo (misma fecha de creación e inmueble).
   * @param array<string,mixed> $ticket
   * @return array<string,mixed>|null
   */
  public function taskSign(array $ticket, int $signId = 0): ?array
  {
    $keys = array_values(array_unique(array_filter([trim((string) ($ticket['_ID'] ?? '')), trim((string) ($ticket['id_ticket'] ?? ''))], static fn(string $key): bool => $key !== '')));
    if ($keys === []) return null;
    $in = implode(',', array_fill(0, count($keys), '?'));
    $sql = 'SELECT * FROM `' . $this->db->table('jet_cct_retoques') . '` WHERE CAST(id_ticket AS CHAR) IN (' . $in . ')';
    $sign = $signId > 0
      ? $this->db->getRow($sql . ' AND _ID = ? LIMIT 1', [...$keys, $signId])
      : $this->db->getRow($sql . " AND tipo_aviso = 'Nuevo' ORDER BY _ID DESC LIMIT 1", $keys);
    if (!$sign) return null;
    return $this->signDetail($sign);
  }

  /**
   * Datos de la ventana «Ver aviso» (la tarea, su historial y Avisos registrados): el aviso, su página pública y la
   * ubicación capturada al guardarlo (misma fecha de creación e inmueble).
   * @param array<string,mixed> $sign
   * @return array<string,mixed>
   */
  public function signDetail(array $sign): array
  {
    $item = \SCM\Commercial\Reports\CommercialSignReportsService::signItem($sign);
    $item['publico'] = \SCM\Support\PublicSignAccess::url((int) $sign['_ID']);
    $item['mapa'] = '';
    try {
      $map = $this->db->getVar('SELECT google_maps_url FROM `' . $this->db->table('skc_ubicacion_inmuebles_mapa') . '` WHERE codigo_inmueble = ? AND cct_created = ? ORDER BY id DESC LIMIT 1', [(string) ($sign['id_inmueble'] ?? ''), (string) ($sign['cct_created'] ?? '')]);
      if (is_string($map) && str_starts_with($map, 'https://')) $item['mapa'] = $map;
    } catch (\Throwable) {
    }
    return $item;
  }

  private function ticket(int $id): array
  {
    if ($id < 1) throw new \InvalidArgumentException('Escribe el número de la tarea asignada.');
    $ticket = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE _ID = ? LIMIT 1' . $this->writeLock(), [$id]);
    if (!$ticket) throw new \InvalidArgumentException('No se encontró la tarea.');
    if (!$this->policy->canSeeAllTasks()) {
      $tickets = new CommercialTicketsRepository($this->db);
      if (!$tickets->ticketMatchesEmployeeFilter($id, $tickets->currentEmployeeTicketFilter())) {
        throw new CommercialSignAccessDenied('Esta tarea no está asignada a tu usuario.');
      }
    }
    return $ticket;
  }

  public function validate(array $input): array
  {
    $this->authorize();
    $data = [];
    foreach (['tipo_aviso','id_inmueble','punto_referencia','aviso_senuelo','pego_aviso','razon','barrio','barrio_id','tipo_inmueble','categoria','request_id'] as $key) {
      if (isset($input[$key]) && !is_scalar($input[$key])) throw new \InvalidArgumentException('El campo ' . $key . ' no es válido.');
      $data[$key] = trim(strip_tags((string) ($input[$key] ?? '')));
      if (mb_strlen($data[$key]) > ($key === 'punto_referencia' ? 1000 : 200)) throw new \InvalidArgumentException('El campo ' . $key . ' es demasiado largo.');
    }
    if (!in_array($data['tipo_aviso'], ['Nuevo','Retoque'], true)) throw new \InvalidArgumentException('Selecciona aviso nuevo o retoque.');
    if (!preg_match('/^[a-f0-9]{32}$/D', $data['request_id'])) throw new \InvalidArgumentException('Recarga el formulario antes de enviarlo.');
    // El retoque no necesita tarea (se hace recorriendo la ruta); si se escribe, se valida y queda ligado a ella.
    $rawTicket = trim((string) (is_scalar($input['id_ticket'] ?? null) ? $input['id_ticket'] : ''));
    $data['id_ticket'] = $rawTicket === '' && $data['tipo_aviso'] === 'Retoque' ? 0 : filter_var($rawTicket, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ($data['id_ticket'] === false) throw new \InvalidArgumentException('Escribe un número de tarea válido.');
    $lookup = $this->lookup($data['id_ticket'], $data['id_inmueble']);
    $property = $lookup['property'];
    $data['pego_aviso'] = $data['tipo_aviso'] === 'Nuevo' ? 'Si' : $data['pego_aviso'];
    foreach (['pego_aviso','aviso_senuelo'] as $field) {
      if (!in_array($data[$field], ['Si','No'], true)) throw new \InvalidArgumentException('Responde si pegaste aviso y aviso señuelo.');
    }
    $options = $this->options();
    if ($data['tipo_aviso'] === 'Retoque') {
      foreach (['barrio'=>'barrio','tipo_inmueble'=>'tipo_inmueble','categoria'=>'tipo_negocio'] as $field => $column) $data[$field] = trim((string) ($property[$column] ?? ''));
      $data['ruta'] = trim((string) ($property['ruta'] ?? ''));
    } else {
      $neighborhood = null;
      foreach ($options['barrio'] as $row) {
        if ((string) $row['_ID'] === $data['barrio_id']) { $neighborhood = $row; break; }
      }
      if (!$neighborhood) throw new \InvalidArgumentException('Selecciona un barrio del catálogo.');
      $data['barrio'] = (string) $neighborhood['barrio'];
      $data['ruta'] = trim((string) ($neighborhood['ruta_asignada'] ?? ''));
      foreach (['tipo_inmueble','categoria'] as $field) $this->choice($data[$field], $options[$field], $field);
    }
    foreach (['barrio','ruta','tipo_inmueble','categoria','punto_referencia'] as $field) {
      if ($data[$field] === '') throw new \InvalidArgumentException('Falta completar ' . str_replace('_', ' ', $field) . '.');
    }
    if ($data['pego_aviso'] === 'No') $this->choice($data['razon'], $options['razon'], 'motivo');
    else $data['razon'] = '';
    $data['cantidad'] = filter_var($input['cantidad'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>$data['pego_aviso'] === 'Si' ? 1 : 0, 'max_range'=>1000]]);
    if ($data['cantidad'] === false) throw new \InvalidArgumentException('Escribe una cantidad de avisos válida.');
    if ($data['pego_aviso'] === 'No') $data['cantidad'] = 0;
    foreach (['promocionado_por','competencia'] as $field) {
      $values = $input[$field] ?? [];
      if (!is_array($values) || count($values) > 100) throw new \InvalidArgumentException('Selección inválida en ' . $field . '.');
      foreach ($values as $value) if (!is_scalar($value)) throw new \InvalidArgumentException('Selección inválida.');
      $data[$field] = array_values(array_unique(array_map('strval', $values)));
    }
    foreach ($data['promocionado_por'] as $value) $this->choice($value, $options['promocionado_por'], 'promocionado por');
    if (array_intersect($data['promocionado_por'], ['Inmmobiliaria','Inmobiliaria']) === []) $data['competencia'] = [];
    // Una inmobiliaria escrita a mano se guarda con el nombre del catálogo si ya existe (sin importar tildes, mayúsculas
    // ni espacios); si no existe, queda en nuevas_inmobiliarias para crearla al guardar. Nunca se repite.
    $catalog = [];
    foreach (array_column($options['competencia'], 'inmobiliaria') as $name) $catalog[self::agencyKey((string) $name)] ??= (string) $name;
    $agencies = [];
    $data['nuevas_inmobiliarias'] = [];
    foreach ($data['competencia'] as $value) {
      $name = trim((string) preg_replace('/\s+/u', ' ', $value));
      if ($name === '') continue;
      if (mb_strlen($name) > 180) throw new \InvalidArgumentException('El nombre de la inmobiliaria admite hasta 180 caracteres.');
      $key = self::agencyKey($name);
      if (isset($agencies[$key])) continue;
      if (!isset($catalog[$key])) $data['nuevas_inmobiliarias'][] = $name;
      $agencies[$key] = $catalog[$key] ?? $name;
    }
    $data['competencia'] = array_values($agencies);
    // La ubicación es opcional (aviso nuevo y retoque): sin capturarla el aviso se guarda sin tocar el mapa del inmueble.
    // Si llega, debe venir completa y válida.
    $location = ['mapa_latitud'=>90, 'mapa_longitud'=>180, 'mapa_precision'=>100000];
    $data['con_ubicacion'] = false;
    $empty = true;
    foreach (array_keys($location) as $field) {
      $value = $input[$field] ?? '';
      if (!is_scalar($value) || trim((string) $value) !== '') $empty = false;
    }
    if (!$empty) {
      foreach ($location as $field => $limit) {
        $value = $input[$field] ?? '';
        if (!is_scalar($value) || !is_numeric($value) || !is_finite((float) $value) || abs((float) $value) > $limit || ($field === 'mapa_precision' && (float) $value < 0)) {
          throw new \InvalidArgumentException('La ubicación GPS capturada no es válida. Vuelve a capturarla o guarda sin ubicación.');
        }
        $data[$field] = (float) $value;
      }
      $data['con_ubicacion'] = true;
    }
    $data['unpublish'] = $data['tipo_aviso'] === 'Retoque' && $data['pego_aviso'] === 'No' && in_array($data['razon'], ['Arrendado','Vendido','No quiere promocion'], true);
    // Sin el permiso de despublicar, el retoque se guarda y se avisa, pero el inmueble sigue publicado.
    $data['reported_state'] = '';
    if ($data['unpublish'] && !$this->policy->canAct('inmueble_despublicar')) {
      $data['unpublish'] = false;
      $data['reported_state'] = $data['razon'] === 'No quiere promocion' ? 'sin interés del propietario en promoverlo' : mb_strtolower($data['razon'], 'UTF-8');
    }
    return $data;
  }

  /** Clave para comparar nombres de inmobiliarias sin tildes, mayúsculas ni espacios de más. */
  public static function agencyKey(string $name): string
  {
    return strtr(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)), 'UTF-8'), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
  }

  private function choice(string $value, array $options, string $field): void
  {
    if (!in_array($value, array_column($options, 'value'), true)) throw new \InvalidArgumentException('Selecciona una opción válida en ' . $field . '.');
  }

  public function ensureRequestsTable(): void
  {
    if ($this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && $this->db->getVar('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$this->db->table('scm_commercial_sign_requests')])) return;
    $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $this->db->table('scm_commercial_sign_requests') . '` (
      request_id VARCHAR(32) PRIMARY KEY, user_id BIGINT NOT NULL, id_aviso BIGINT NOT NULL DEFAULT 0,
      property_code VARCHAR(100) NOT NULL, created_at VARCHAR(19) NOT NULL
    )' . ($this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' ENGINE=InnoDB' : ''));
  }

  /** All local business writes and queue entries commit together; retries reuse the receipt. */
  public function save(array $input, callable $storePhotos): array
  {
    $data = $this->validate($input);
    $this->ensureRequestsTable();
    $pdo = $this->db->pdo();
    $photos = [];
    $pdo->beginTransaction();
    try {
      $existing = $this->db->getRow('SELECT * FROM `' . $this->db->table('scm_commercial_sign_requests') . '` WHERE request_id = ?', [$data['request_id']]);
      if ($existing) {
        if ((int) $existing['user_id'] !== Auth::userId() || $existing['property_code'] !== $data['id_inmueble']) throw new \RuntimeException('La solicitud ya fue utilizada.');
        $pdo->rollBack();
        return $this->result((int) $existing['id_aviso']);
      }
      $this->db->insert($this->db->table('scm_commercial_sign_requests'), ['request_id'=>$data['request_id'],'user_id'=>Auth::userId(),'property_code'=>$data['id_inmueble'],'created_at'=>gmdate('Y-m-d H:i:s')]);
      // Lock the property before incrementing counters or synchronizing metadata.
      $property = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo = ?' . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''), [$data['id_inmueble']]);
      if (!$property) throw new \InvalidArgumentException('El inmueble ya no está disponible.');
      $data = $this->validate($input);
      // Una tarea lleva un solo aviso nuevo (los retoques sí se repiten).
      if ($data['tipo_aviso'] === 'Nuevo') {
        $task = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE _ID = ? LIMIT 1', [$data['id_ticket']]);
        if (is_array($task) && $this->taskSign($task) !== null) throw new \InvalidArgumentException('Esta tarea ya tiene su aviso nuevo registrado. Ábrelo con «Ver aviso nuevo» en la tarea.');
      }
      $employee = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE _ID = ?', [Auth::userId()]);
      if (!$employee || trim((string) $employee['id_empleado']) === '') throw new \RuntimeException('No se pudo identificar al funcionario.');
      $author = (string) $employee['id_empleado'];
      $now = time();
      $common = ['cct_status'=>'publish','cct_author_id'=>$author,'cct_created'=>date('Y-m-d H:i:s'),'cct_modified'=>date('Y-m-d H:i:s')];
      // Solo quien cobra por aviso (Configuración) genera reporte de pago: a los demás el retoque no se les paga aparte,
      // y sus reportes quedarían sin exportar para siempre.
      $paysReport = $data['tipo_aviso'] === 'Retoque' && $data['pego_aviso'] === 'Si' && in_array($author, self::perSignEmployees($this->db), true);
      $reportValue = $paysReport ? $this->reportValue() : 0;
      $photos = $storePhotos();
      if (!is_array($photos) || count($photos) < 1 || count($photos) > 3) throw new \InvalidArgumentException('Adjunta entre una y tres fotografías de evidencia.');
      $record = array_intersect_key($data, array_flip(['tipo_aviso','id_inmueble','id_ticket','ruta','barrio','punto_referencia','tipo_inmueble','categoria','cantidad','pego_aviso','razon','aviso_senuelo']));
      if ($data['id_ticket'] === 0) $record['id_ticket'] = ''; // Retoque sin tarea.
      $record += ['fecha'=>$now,'creador'=>(string) $employee['nombre'],'id_empleado'=>$author,'sucursal'=>(string) ($employee['id_sucursal'] ?? ''),'fotos'=>implode(',', $photos),'promocionado_por'=>serialize($data['promocionado_por']),'competencia'=>serialize($data['competencia'])];
      // Las inmobiliarias nuevas quedan en el catálogo compartido (el mismo de precaptación) para la próxima vez.
      foreach ($data['nuevas_inmobiliarias'] as $agency) $this->db->insert($this->db->table('jet_cct_inmobiliarias'), ['inmobiliaria'=>$agency] + $common);
      $this->db->insert($this->db->table('jet_cct_retoques'), $record + $common);
      $id = (int) $this->db->lastInsertId();
      $meta = ['punto-referencia'=>$data['punto_referencia'],'presenta-aviso'=>$data['pego_aviso']];
      $update = ['punto_referencia'=>$data['punto_referencia'],'presenta_aviso'=>$data['pego_aviso']];
      if ($data['tipo_aviso'] === 'Nuevo') {
        $meta['fecha-aviso'] = $now;
        $update['fecha_aviso'] = $now;
      } else {
        $meta += ['avisos'=>(int) $this->postMeta($data['id_inmueble'], 'avisos') + 1,'retocado'=>$data['pego_aviso'],'fecha-retoque'=>$now];
        $update += ['fecha_actualizacion'=>$now,'fecha_retoque'=>$now,'fue_retocado'=>$data['pego_aviso']];
        // Que no se pudiera pegar no quiere decir que el propietario no quiera aviso: solo cambia si se pegó o si lo dijo.
        if ($data['pego_aviso'] === 'Si' || $data['razon'] === 'No quiere promocion') {
          $meta['desea-aviso'] = $data['pego_aviso'];
          $update['desea_aviso'] = $data['pego_aviso'];
        }
      }
      if ($data['con_ubicacion']) {
        $maps = 'https://www.google.com/maps?q=' . $data['mapa_latitud'] . ',' . $data['mapa_longitud'];
        $update['ubicacion_google_maps'] = $maps;
        $this->db->insert($this->db->table('skc_ubicacion_inmuebles_mapa'), [
          'codigo_inmueble'=>$data['id_inmueble'],'barrio'=>$data['barrio'],'ruta'=>$data['ruta'],
          'latitud'=>$data['mapa_latitud'],'longitud'=>$data['mapa_longitud'],'precision_metros'=>$data['mapa_precision'],
          'fuente'=>'gps','google_maps_url'=>$maps,'page_url'=>rtrim((string) ($this->config['base_url'] ?? ''), '/') . '/index.php?tab=anadir_aviso',
          'user_agent'=>substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1000),'created_by'=>$author,'cct_created'=>date('Y-m-d H:i:s'),
        ]);
      }
      if ($data['unpublish']) {
        [$state, $reason] = match ($data['razon']) {
          'Arrendado'=>['Arrendado','Arrendo de forma directa'], 'Vendido'=>['Vendido','Vendio de forma directa'], default=>['Desistido','No quiere promoción'],
        };
        $meta += ['fecha-despublicado'=>$now,'observacion-despublicacion'=>$reason,'estado'=>$state];
        $update['estado'] = $state;
        $this->db->insert($this->db->table('jet_cct_despublicaciones'), $common + ['fecha'=>$now,'id_inmueble'=>$data['id_inmueble'],'estado'=>$state,'observacion_despublicacion'=>$reason,'actualizaciones'=>$this->postMeta($data['id_inmueble'], 'actualizaciones'),'id_empleado'=>$author,'empleado'=>$employee['nombre'],'id_empleado_dueno'=>$this->postMeta($data['id_inmueble'], 'id_empleado'),'tipo_publicacion'=>$property['tipo_inmueble'],'categoria_publicacion'=>$property['tipo_negocio'],'destinacion_publicacion'=>$property['destinacion']]);
        $this->history($common, $data, $employee, $now, 'Despublicado', 'El inmueble ha sido despublicado.');
      }
      if ($data['reported_state'] !== '') $this->history($common, $data, $employee, $now, 'Retoque', 'En el retoque se encontró el inmueble como ' . $data['reported_state'] . '. Sigue publicado: lo despublica quien tenga ese permiso.');
      foreach ($meta as $key => $value) $this->setPostMeta($data['id_inmueble'], $key, (string) $value);
      $this->db->update($this->db->table('jet_cct_inmuebles'), $update, ['codigo'=>$data['id_inmueble']]);
      $message = $data['tipo_aviso'] === 'Nuevo' ? 'Hemos colocado el aviso con el fin de promocionar el inmueble y agilizar la gestión del mismo.' : ($data['pego_aviso'] === 'Si' ? 'Hemos retocado el aviso promocional con el fin de continuar con el proceso.' : 'No se pegó aviso. Motivo: ' . $data['razon'] . '.');
      $ticketMessage = $data['tipo_aviso'] === 'Nuevo' ? 'Estimado Propietario nos permitimos comunicarle que hemos colocado el aviso con el fin de promocionar el inmueble y agilizar la gestión del mismo.' : ($data['pego_aviso'] === 'Si' ? 'Se ha agregado retoque de aviso en la ruta que me fue asignada.' : $message);
      $this->history($common, $data, $employee, $now, $data['tipo_aviso'] === 'Nuevo' ? 'Aviso' : 'Retoque', $message);
      // La tarea (si la hay): su estado y la respuesta que ve el cliente. Un retoque sin tarea no toca ninguna.
      if ($data['id_ticket'] > 0) {
        $ticketUpdate = TaskTouch::stamp($now);
        if ($data['tipo_aviso'] === 'Retoque') $ticketUpdate += ['estado'=>'En proceso','estado_comercial'=>'Retocando'];
        $this->db->update($this->db->table('jet_cct_tickets'), $ticketUpdate, ['_ID'=>$data['id_ticket']]);
        $this->db->insert($this->db->table('jet_cct_historial_del_ticket'), $common + ['fecha'=>$now,'id_ticket'=>$data['id_ticket'],'id_aviso'=>$id,'id_inmueble'=>$data['id_inmueble'],'id_empleado'=>$author,'nombre'=>$employee['nombre'],'correo'=>$employee['correo'] ?? '', 'celular'=>$employee['celular'] ?? '', 'respuesta'=>$ticketMessage,'fue_editada'=>'No']);
      }
      if ($paysReport) {
        $this->db->insert($this->db->table('jet_cct_reportes_avisos'), $common + ['fecha'=>$now,'tipo_reporte'=>'Retoque','observacion'=>'Se ha agregado un retoque de aviso al inmueble <b>' . $data['id_inmueble'] . '</b>. La evidencia se ve con «Ver aviso» en Reportes de avisos.','cantidad_avisos'=>1,'valor'=>$reportValue,'funcionario'=>$employee['nombre'],'fue_pagado'=>'No','id_empleado'=>$author,'id_inmueble'=>$data['id_inmueble'],'id_aviso'=>$id,'id_ticket'=>$record['id_ticket'],'sucursal'=>$record['sucursal'],'exportado'=>'No']);
      }
      $this->enqueueEmails($id, $data, $employee);
      $this->db->update($this->db->table('scm_commercial_sign_requests'), ['id_aviso'=>$id], ['request_id'=>$data['request_id']]);
      $pdo->commit();
      $result = $this->result($id);
      if ($data['reported_state'] !== '') $result['message'] .= ' El inmueble sigue publicado: se avisó para que lo despublique quien tiene ese permiso.';
      return $result;
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      // A concurrent retry may have won the unique receipt insert.
      $existing = $this->db->getRow('SELECT * FROM `' . $this->db->table('scm_commercial_sign_requests') . '` WHERE request_id = ?', [$data['request_id']]);
      if ($existing && (int) $existing['user_id'] === Auth::userId() && $existing['property_code'] === $data['id_inmueble'] && (int) $existing['id_aviso'] > 0) return $this->result((int) $existing['id_aviso']);
      if ($photos) \SCM\Support\StoredFileService::fromRuntime()->removeImages($photos);
      throw $exception;
    }
  }

  /** Valor de cada retoque para quien cobra por aviso (valor_aviso de la fila compartida de configuración). */
  private function reportValue(): float
  {
    $value = $this->db->getVar('SELECT valor FROM `' . $this->db->table('jet_cct_confi_sistema') . '` WHERE funcion = ? LIMIT 1', ['valor_aviso']);
    if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0) throw new \RuntimeException('Revisa la configuración de valor_aviso antes de registrar el retoque.');
    return (float) $value;
  }

  private function postMeta(string $code, string $key): string
  {
    return (string) $this->db->getVar('SELECT meta_value FROM `' . $this->db->table('postmeta') . '` WHERE post_id = ? AND meta_key = ? LIMIT 1' . $this->writeLock(), [$code, $key]);
  }

  private function writeLock(): string
  {
    return $this->db->pdo()->inTransaction() && $this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
  }

  private function setPostMeta(string $code, string $key, string $value): void
  {
    $table = $this->db->table('postmeta');
    if ($this->db->getVar("SELECT meta_id FROM `{$table}` WHERE post_id = ? AND meta_key = ? LIMIT 1" . $this->writeLock(), [$code,$key])) $this->db->update($table, ['meta_value'=>$value], ['post_id'=>$code,'meta_key'=>$key]);
    else $this->db->insert($table, ['post_id'=>$code,'meta_key'=>$key,'meta_value'=>$value]);
  }

  private function history(array $common, array $data, array $employee, int $now, string $type, string $message): void
  {
    $this->db->insert($this->db->table('jet_cct_historial_del_inmueble'), $common + ['fecha'=>$now,'id_inmueble'=>$data['id_inmueble'],'id_ticket'=>$data['id_ticket'] ?: '','id_empleado'=>$employee['id_empleado'],'funcionario'=>$employee['nombre'],'tipo_reporte'=>$type,'observacion'=>$message]);
  }

  private function enqueueEmails(int $id, array $data, array $employee): void
  {
    // Los marcados en Notificaciones internas (aviso_registrado); mientras no haya nadie marcado, los correos de siempre
    // (SIGN_NOTIFICATION_EMAILS). Si las copias del evento no van por correo, solo quien registró el aviso.
    // Un solo correo: quien registró el aviso como destinatario y los marcados (o los de siempre) en copia.
    $recipients = array_merge([(string) ($employee['correo'] ?? '')], $this->internalEmails());
    $pending = '';
    if ($data['reported_state'] !== '') {
      // Quien lo encontró no puede despublicar: lo sabe también el consultor/a del inmueble, que es quien lo resuelve.
      $recipients[] = (string) $this->db->getVar('SELECT f.correo FROM `' . $this->db->table('jet_cct_funcionarios') . '` f INNER JOIN `' . $this->db->table('jet_cct_inmuebles') . '` i ON i.id_funcionario = f.id_empleado WHERE i.codigo = ? LIMIT 1', [$data['id_inmueble']]);
      $pending = '<p><strong>Por despublicar:</strong> en el retoque se encontró ' . EmailTemplate::e($data['reported_state']) . ' y el inmueble sigue publicado. Lo despublica, desde Inmuebles, quien tenga ese permiso.</p>';
    }
    $subject = 'Aviso ' . $data['tipo_aviso'] . ' #' . $id . ' agregado';
    // Abre la tarea del aviso en el panel (correo con copias: sin enlace de sesión), no la página vieja mi-cuenta/aviso.
    $url = (int) $data['id_ticket'] > 0 ? \SCM\Commercial\Calls\CommercialCallsNotifier::panelUrl((int) $data['id_ticket']) : '';
    $html = EmailTemplate::render($subject, '<p>El funcionario <strong>' . EmailTemplate::e((string) $employee['nombre']) . '</strong> registró un aviso ' . EmailTemplate::e($data['tipo_aviso']) . ' para el inmueble <strong>#' . EmailTemplate::e($data['id_inmueble']) . '</strong>.</p><p>¿Pegó aviso? ' . EmailTemplate::e($data['pego_aviso']) . ($data['razon'] ? '. Motivo: ' . EmailTemplate::e($data['razon']) : '') . '</p><p><a href="' . EmailTemplate::e(\SCM\Support\PublicSignAccess::url($id)) . '">Ver el aviso</a>' . ($url !== '' ? ' · <a href="' . EmailTemplate::e($url) . '">Ver la tarea en el panel</a>' : '') . '</p>' . $pending);
    $unique = [];
    foreach ($recipients as $email) {
      $email = trim((string) $email);
      if (filter_var($email, FILTER_VALIDATE_EMAIL) && !isset($unique[strtolower($email)])) $unique[strtolower($email)] = $email;
    }
    $list = array_values($unique);
    $cc = array_slice($list, 1);
    foreach (array_slice($list, 0, 1) as $email) {
      $now = gmdate('Y-m-d H:i:s');
      $this->db->insert('skc_notification_queue', [
        'project_code'=>\SCM\Support\SharedNotificationsBridge::PROJECT_CODE,'source_module'=>'commercial_signs','channel'=>'email','provider'=>'email_smtp',
        'destination'=>$email,'destination_name'=>'','subject'=>$subject,'message_html'=>$html,'message_text'=>strip_tags($html),
        'payload_json'=>json_encode(['reply_to'=>(string) ($employee['correo'] ?? ''),'cc'=>$cc], JSON_THROW_ON_ERROR),'meta_json'=>json_encode(['cc'=>$cc,'commercial_signs'=>['id_aviso'=>$id,'id_inmueble'=>$data['id_inmueble'],'user_id'=>Auth::userId(),'employee_id'=>$employee['id_empleado']]], JSON_THROW_ON_ERROR),
        'status'=>'pending','priority'=>100,'max_attempts'=>3,'scheduled_at'=>$now,'created_at'=>$now,'updated_at'=>$now,
        'created_by'=>\SCM\Support\SharedNotificationsBridge::PROJECT_CODE,'dedupe_key'=>'commercial_sign:' . $id . ':' . $email,
      ]);
    }
  }

  /** @return list<string> */
  private function internalEmails(): array
  {
    $fallback = array_values(array_filter(array_map('trim', explode(',', (string) ($this->config['sign_notification_emails'] ?? '')))));
    if (!$this->settings instanceof Settings) return $fallback;
    $internal = new CommercialInternalNotifications($this->db, $this->settings);
    if (!$internal->sends(self::INTERNAL_EVENT, 'correo')) return [];
    return $internal->emails(self::INTERNAL_EVENT) ?: $fallback;
  }

  private function result(int $id): array
  {
    return ['id_aviso'=>$id,'message'=>'Aviso #' . $id . ' registrado correctamente.'];
  }
}
