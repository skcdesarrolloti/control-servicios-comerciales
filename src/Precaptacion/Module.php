<?php

declare(strict_types=1);

namespace SCM\Precaptacion;

use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\Calls\CommercialCallsRepository;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Medios\MedioCatalog;
use SCM\Core\Auth;
use SCM\Core\Csrf;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Response\JsonResponse;
use SCM\Support\EmailQueue;
use SCM\Support\StoredFileService;

final class Module
{
  private static Database $database;
  private static ?Settings $settings = null;
  private static CommercialAccessPolicy $access;
  private static Csrf $csrf;
  private static array $emails = [];
  /** @var list<int> Tareas creadas en esta petición: se avisan después de confirmar la transacción. */
  private static array $tasks = [];
  private static ?CommercialCallsNotifier $notifier = null;
  private static ManagementHistory $history;
  private static Workflow $workflow;

  public static function init(Database $db, Settings $settings, Csrf $csrf, array $config): void
  {
    self::$database = $db;
    self::$settings = $settings;
    self::$csrf = $csrf;
    self::$access = new CommercialAccessPolicy($settings, $db, $config['dashboard_admin_cargos'] ?? ['11','12','13','14']);
    require_once __DIR__ . '/Compatibility.php';
    require_once __DIR__ . '/LegacyPanel.php';
    $GLOBALS['wpdb'] = new DatabaseAdapter($db);
    self::$history = new ManagementHistory($db);
    self::$workflow = new Workflow($db, self::$history);
  }

  /** Si ya se inició en esta petición (el Inicio del panel lo inicia solo para quien ve Precaptación). */
  public static function ready(): bool { return isset(self::$database); }
  public static function db(): Database { return self::$database; }
  public static function history(): ManagementHistory { return self::$history; }
  public static function workflow(): Workflow { return self::$workflow; }
  public static function policy(): CommercialAccessPolicy { return self::$access; }
  /** Configuración del panel (motivos de cierre de precaptación, entre otros); null si el módulo no se ha iniciado. */
  public static function settings(): ?Settings { return self::$settings; }
  public static function nonce(): string { return $_SESSION['scm_csrf']['precaptacion_nonce'] ?? self::$csrf->token('precaptacion_nonce'); }
  public static function verify(string $nonce): void
  {
    if (self::$csrf->verify('precaptacion_nonce', $nonce, false)) return;
    // La sesión cambió con el formulario abierto (se cerró y se volvió a entrar en otra pestaña). Si es la misma persona que lo
    // abrió se le da un token nuevo y PrecapFetch (precaptacion.js) reintenta solo: no pierde lo escrito. Otro sitio no puede
    // leer esta respuesta, así que la protección sigue igual.
    $owner = trim((string) (is_scalar($_POST['empleado'] ?? null) ? $_POST['empleado'] : ''));
    if (self::sameEmployee($owner)) JsonResponse::error('La sesión del formulario venció. Vuelve a guardar.', 403, ['nonce'=>self::nonce()]);
    JsonResponse::error('En este navegador se cambió de usuario. Copia lo que escribiste y recarga la página.', 403);
  }
  /** Si quien abrió el formulario es quien tiene la sesión ahora. */
  public static function sameEmployee(string $owner): bool
  {
    return $owner !== '' && hash_equals(Auth::employeeId(), $owner);
  }
  public static function employee(string $id): array
  {
    return self::db()->getRow('SELECT * FROM `' . self::db()->table('jet_cct_funcionarios') . '` WHERE id_empleado = ? LIMIT 1', [$id]) ?? [];
  }

  /**
   * Correos de Notificaciones internas para ese evento; mientras no se marque a nadie se usan los de siempre (si el aviso se apagó por correo, ninguno).
   * @param array<int,string> $fallback
   * @return array<int,string>
   */
  public static function internalEmails(string $event, array $fallback): array
  {
    if (!self::$settings instanceof Settings) return $fallback;
    $internal = new \SCM\Commercial\CommercialInternalNotifications(self::db(), self::$settings);
    if (!$internal->sends($event, 'correo')) return [];
    return $internal->emails($event) ?: $fallback;
  }

  /** Solo para pruebas: reemplaza el envío real a shared-notifications. */
  public static function useNotifier(?CommercialCallsNotifier $notifier): void
  {
    self::$notifier = $notifier;
  }

  /** La tarea creada desde una precaptación avisa igual que la de Llamadas (correo y WhatsApp al asignado y al cliente). */
  public static function deferTask(int $id): void
  {
    self::$tasks[] = $id;
  }

  public static function deferEmail(array $recipients, string $subject, string $html, array $headers = []): void
  {
    self::$emails[] = [$recipients, $subject, $html, $headers];
  }

  public static function commit(): void
  {
    if (($GLOBALS['wpdb']->last_error ?? '') !== '') wp_send_json_error(['message'=>'No se pudo guardar el cambio.'], 500);
    if (self::db()->pdo()->inTransaction()) self::db()->pdo()->commit();
    foreach (self::$emails as [$recipients, $subject, $html, $headers]) {
      try {
        (new EmailQueue(self::db()))->enqueue($recipients, $subject, $html, [
          'source_module'=>'precaptacion','provider'=>'email_smtp',
          'dedupe_key'=>'precaptacion:' . hash('sha256', $subject . $html),
          'meta'=>['employee_id'=>Auth::employeeId(),'headers'=>$headers],
        ]);
      } catch (\Throwable $exception) {
        error_log('[precaptacion:notification] ' . $exception->getMessage());
      }
    }
    self::$emails = [];
    $tasks = self::$tasks;
    self::$tasks = [];
    foreach ($tasks as $id) self::notifyTask($id);
  }

  public static function rollback(): void
  {
    if (self::db()->pdo()->inTransaction()) self::db()->pdo()->rollBack();
    self::$emails = [];
    self::$tasks = [];
  }

  private static function notifyTask(int $id): void
  {
    if (!self::$settings instanceof Settings) return;
    try {
      $task = self::db()->getRow('SELECT * FROM `' . self::db()->table('jet_cct_tickets') . '` WHERE _ID = ? LIMIT 1', [$id]);
      if ($task === null) return;
      try { $branch = (new CommercialCallsRepository(self::db()))->branch((string) ($task['sucursal'] ?? '')) ?? []; }
      catch (\Throwable $exception) { $branch = []; }
      (self::$notifier ?? new CommercialCallsNotifier(self::db(), self::$settings))->taskCreated($id, $task, $branch, 'precaptacion_tarea_creada');
    } catch (\Throwable $exception) {
      error_log('[precaptacion:tarea] ' . $exception->getMessage());
    }
  }

  /**
   * Quién responde una precaptación (registrar llamadas, crear la tarea): los administradores y los cargos con alcance de
   * todo el equipo en Precaptación, cualquiera; los demás, solo las que tienen a cargo (por su id_empleado exacto).
   */
  public static function canHandle(array $row): bool
  {
    if (self::policy()->canManage() || self::policy()->canSeeAll('precaptacion')) return true;
    $me = Auth::employeeId();
    return $me !== '' && self::workflow()->responsible($row) === $me;
  }

  /**
   * La tarea de una precaptación propia es de quien la tiene: no se puede asignar a otra persona. Solo quien ve todo el
   * equipo (administradores, canSeeAll) elige a quién va la tarea de una precaptación ajena.
   */
  public static function taskAssigneeLocked(array $row): bool
  {
    $me = Auth::employeeId();
    if (!self::policy()->canManage() && !self::policy()->canSeeAll('precaptacion')) return true;
    return $me !== '' && self::workflow()->responsible($row) === $me;
  }

  /**
   * Traslada la precaptación a otra persona para que la llame: cambia el responsable del proceso, no quien la registró.
   * Solo abiertas y sin tarea, a un consultor/a de arriendo o de venta que pueda gestionar precaptaciones, con motivo.
   * @throws \InvalidArgumentException Con el mensaje para la persona.
   */
  public static function transfer(array $row, string $target, string $reason): void
  {
    if (LegacyPanel::row_has_ticket(self::db()->table('jet_cct_precaptaciones'), $row)) throw new \InvalidArgumentException('Esta precaptación ya tiene tarea: se gestiona desde la tarea.');
    $status = self::workflow()->ensure($row)['status'] ?? '';
    if (in_array($status, ['cerrada', 'convertida'], true)) throw new \InvalidArgumentException('Solo se trasladan precaptaciones abiertas.');
    $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
    if ($reason === '') throw new \InvalidArgumentException('Escribe el motivo del traslado.');
    if (mb_strlen($reason) > 200) throw new \InvalidArgumentException('El motivo del traslado puede tener hasta 200 caracteres.');
    if ($target === self::workflow()->responsible($row)) throw new \InvalidArgumentException('Esa persona ya es quien la llama.');
    if (!LegacyPanel::is_transfer_target($target)) throw new \InvalidArgumentException('Elige un consultor/a activo de arriendo o de venta que pueda gestionar precaptaciones.');
    self::workflow()->administrative($row, 'asignar', 'Traslado: ' . $reason, $target);
  }

  public static function authorizeRecord(array $row): void
  {
    if ($row === []) throw new \InvalidArgumentException('Precaptación no encontrada.');
    if (!self::canHandle($row)) {
      throw new \RuntimeException('No tienes permiso para modificar esta precaptación.');
    }
  }

  public static function dispatch(string $action, array $input): never
  {
    if (!self::policy()->canView('precaptacion')) JsonResponse::error('No tienes permiso para acceder a Precaptación.', 403);
    self::verify((string) ($input['nonce'] ?? ''));
    self::authorizeSubview($action, $input);
    if ($action === 'precaptaciones_marcar_antiguas_no_contactadas') {
      JsonResponse::error('Los registros antiguos deben verificarse individualmente. No se pueden confirmar llamadas ni mensajes de forma automática.', 409);
    }
    if ($action === 'precaptaciones_exportar') LegacyPanel::export_csv($input);
    if ($action === 'precaptaciones_pendientes') {
      $team = in_array((string) ($input['mode'] ?? ''), ['control', 'admin', 'administrador'], true);
      if ($team && (!self::policy()->canSubview(PageView::VIEW, 'listado') || !(self::policy()->canManage() || self::policy()->canSeeAll('precaptacion')))) {
        JsonResponse::error('No tienes permiso para ver los pendientes de todo el equipo.', 403);
      }
      $summary = LegacyPanel::pending_summary($team);
      JsonResponse::success(['total'=>(int) $summary['total'], 'html'=>LegacyPanel::render_pending_body($summary, $team)]);
    }
    if ($action === 'precaptaciones_vincular_tareas') {
      if (!self::policy()->canManage() || !self::policy()->canSubview(PageView::VIEW, 'listado')) JsonResponse::error('Esta acción requiere acceso administrativo.', 403);
      self::db()->pdo()->beginTransaction();
      try { $result = (new TaskMatcher(self::db()))->linkAll(200); }
      catch (\Throwable $exception) { self::rollback(); throw $exception; }
      self::commit();
      JsonResponse::success($result + ['message'=>sprintf('Se vincularon %s precaptaciones con su tarea.', number_format($result['linked'], 0, ',', '.'))]);
    }
    if ($action === 'precaptaciones_redistribuir') {
      // Las de cualquier responsable (también «Sin responsable», de = ''): a una persona o repartidas por arriendo / venta.
      if (!self::policy()->canManage() || !self::policy()->canSubview(PageView::VIEW, 'listado')) JsonResponse::error('Esta acción requiere acceso administrativo.', 403);
      if (!array_key_exists('de', $input)) throw new \InvalidArgumentException('Elige de quién son las precaptaciones.');
      self::db()->pdo()->beginTransaction();
      try { $result = LegacyPanel::reassign(trim((string) $input['de']), (string) ($input['cuales'] ?? 'todas'), trim((string) ($input['para'] ?? '')), 200); }
      catch (\Throwable $exception) { self::rollback(); throw $exception; }
      self::commit();
      JsonResponse::success($result + ['message'=>sprintf('Se redistribuyeron %s precaptaciones.', number_format($result['moved'], 0, ',', '.'))]);
    }
    if ($action === 'precaptaciones_repartir_retirados') {
      if (!self::policy()->canManage() || !self::policy()->canSubview(PageView::VIEW, 'listado')) JsonResponse::error('Esta acción requiere acceso administrativo.', 403);
      self::db()->pdo()->beginTransaction();
      try { $result = LegacyPanel::reassign_retired(200); }
      catch (\Throwable $exception) { self::rollback(); throw $exception; }
      self::commit();
      JsonResponse::success($result + ['message'=>sprintf('Se repartieron %s precaptaciones.', number_format($result['moved'], 0, ',', '.'))]);
    }
    if ($action === 'precaptaciones_depurar_antiguas') {
      // Cierra lo abierto de años anteriores como no efectivo, en tandas para no agotar el tiempo de la petición.
      if (!self::policy()->canManage() || !self::policy()->canSubview(PageView::VIEW, 'listado')) JsonResponse::error('Esta acción requiere acceso administrativo.', 403);
      self::db()->pdo()->beginTransaction();
      try { $result = LegacyPanel::purge_old(200); }
      catch (\Throwable $exception) { self::rollback(); throw $exception; }
      self::commit();
      JsonResponse::success($result + ['message'=>sprintf('Se marcaron %s precaptaciones como no efectivas. Quedan %s de antes de 2026.', number_format($result['closed'], 0, ',', '.'), number_format($result['remaining'], 0, ',', '.'))]);
    }
    if ($action === 'precaptaciones_trasladar') {
      // Trasladar: otra persona la llama (responsable del proceso); quien la registró sigue siendo su captador (id_empleado),
      // así cuenta para ella en los informes y la sigue viendo en Mis precaptaciones.
      if (!self::policy()->canAct('precaptacion_editar')) JsonResponse::error('No tienes permiso para trasladar precaptaciones.', 403);
      self::db()->pdo()->beginTransaction();
      $lock = self::db()->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
      $row = self::db()->getRow('SELECT * FROM `' . self::db()->table('jet_cct_precaptaciones') . '` WHERE _ID = ?' . $lock, [(int) ($input['id_precaptacion'] ?? 0)]) ?? [];
      try { self::authorizeRecord($row); }
      catch (\RuntimeException $exception) { self::rollback(); JsonResponse::error($exception->getMessage(), 403); }
      self::transfer($row, trim((string) ($input['responsable'] ?? '')), (string) ($input['motivo'] ?? ''));
      self::commit();
      JsonResponse::success(['message'=>'Precaptación trasladada a ' . (self::employee((string) $input['responsable'])['nombre'] ?? 'la persona elegida') . '.']);
    }
    $repository = new Repository(self::db());
    if ($action === 'precaptacion_catalog_create') {
      if (!self::policy()->canAct('precaptacion_catalogos')) JsonResponse::error('No tienes permiso para crear barrios o inmobiliarias.', 403);
      $result = $repository->createCatalog((string) ($input['kind'] ?? ''), $input);
      JsonResponse::success($result + ['message'=>$result['existing'] ? 'Ya existe. Se seleccionó el registro existente.' : 'Registro creado y seleccionado.']);
    }
    if ($action === 'precaptacion_catalog_lookup') {
      if (!self::policy()->canAct('precaptacion_catalogos')) JsonResponse::error('No tienes permiso para consultar barrios o inmobiliarias.', 403);
      JsonResponse::success($repository->catalogLookup((string) ($input['kind'] ?? ''), $input));
    }
    if ($action === 'precaptacion_create') {
      if (!self::policy()->canAct('precaptacion_crear')) JsonResponse::error('No tienes permiso para registrar precaptaciones.', 403);
      $data = $repository->validate($input);
      if ($repository->duplicate($data) > 0) throw new \InvalidArgumentException('Ya existe una precaptación con ese teléfono y dirección. Gestiona el registro existente o solicita su reapertura.');
      $sizes = (array) ($_FILES['fotos']['size'] ?? []);
      if (count($sizes) > 2 || array_filter($sizes, static fn($size): bool => (int) $size > 10485760)) {
        throw new \InvalidArgumentException('Adjunta una o dos fotografías de hasta 10 MB cada una.');
      }
      $photos = StoredFileService::fromRuntime()->storeImages('fotos', 2);
      if (count($photos) !== count($sizes)) throw new \InvalidArgumentException('No se pudieron recibir todas las fotografías. Verifica su formato y tamaño.');
      self::db()->pdo()->beginTransaction();
      $id = $repository->create($data, $photos);
      self::workflow()->ensure(self::db()->getRow('SELECT * FROM `' . self::db()->table('jet_cct_precaptaciones') . '` WHERE _ID = ?', [$id]) ?? []);
      self::notifyCreated($id, $data);
      self::commit();
      JsonResponse::success(['id'=>$id,'message'=>'Precaptación registrada correctamente.']);
    }
    $method = [
      'precaptaciones_filtrar'=>'ajax_filtrar_precaptaciones',
      'precaptaciones_actualizar'=>'ajax_actualizar_precaptacion',
      'precaptaciones_crear_ticket'=>'ajax_crear_ticket',
      'precaptaciones_marcar_duplicada'=>'ajax_marcar_duplicada',
      'precaptaciones_marcar_sin_informacion'=>'ajax_marcar_sin_informacion',
      'precaptaciones_normalizar_promocionado_por'=>'ajax_normalizar_promocionado_por',
      'precaptaciones_normalizar_competencia'=>'ajax_normalizar_competencia',
      'precaptaciones_normalizar_razon_creado'=>'ajax_normalizar_razon_creado',
    ][$action] ?? null;
    if ($method === null) JsonResponse::error('Acción desconocida.', 400);
    $management = [];
    if ($action !== 'precaptaciones_filtrar') {
      $permission = $action === 'precaptaciones_crear_ticket' ? 'precaptacion_ticket' : 'precaptacion_editar';
      if (!self::policy()->canAct($permission)) JsonResponse::error('No tienes permiso para realizar esta acción.', 403);
      if ($action === 'precaptaciones_actualizar') {
        if (!in_array($input['merece_ticket'] ?? '', ['Si','No','Seguir llamando'], true)) throw new \InvalidArgumentException('Indica si merece tarea o si debes seguir llamando.');
        if (($input['tipo_gestion'] ?? '') !== 'administrativa' && $input['merece_ticket'] === 'Si' && !self::policy()->canAct('precaptacion_ticket')) JsonResponse::error('No tienes permiso para crear tareas desde precaptación.', 403);
        $input['fecha'] = time();
      }
      if (str_contains($action, 'normalizar') || str_contains($action, 'marcar_')) {
        if (!self::policy()->canManage()) JsonResponse::error('Esta acción requiere acceso administrativo.', 403);
      }
      self::db()->pdo()->beginTransaction();
      if (isset($input['id_precaptacion'])) {
        $lock = self::db()->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $row = self::db()->getRow('SELECT * FROM `' . self::db()->table('jet_cct_precaptaciones') . '` WHERE _ID = ?' . $lock, [(int) $input['id_precaptacion']]) ?? [];
        try { self::authorizeRecord($row); }
        catch (\RuntimeException $exception) { wp_send_json_error(['message'=>$exception->getMessage()], 403); }
        $ticket = '';
        foreach (['id_ticket_asignado','ticket_asignado','id_ticket','ticket','numero_de_ticket'] as $field) {
          $candidate = trim((string) ($row[$field] ?? ''));
          if ($candidate !== '' && $candidate !== '0') { $ticket = $candidate; break; }
        }
        if (LegacyPanel::row_has_ticket(self::db()->table('jet_cct_precaptaciones'), $row)) {
          if ($action === 'precaptaciones_crear_ticket' && $ticket !== '') wp_send_json_success(['ticket_id'=>$ticket,'ticket_url'=>CommercialCallsNotifier::panelUrl((int) $ticket),'message'=>'La precaptación ya tiene una tarea.']);
          wp_send_json_error(['message'=>'Esta precaptación ya tiene una tarea y no se puede editar.'], 409);
        }
        // Identity and PPH reward state always come from the saved record.
        if ($action === 'precaptaciones_actualizar') {
          if (isset($input['gestion_version']) && (int) $input['gestion_version'] !== (int) (self::history()->latest((int) $input['id_precaptacion'])['id'] ?? 0)) {
            wp_send_json_error(['message'=>'Otra gestión se guardó mientras editabas. Recarga el listado antes de continuar.'], 409);
          }
          // Preserve omitted contact fields, rather than erasing them on partial requests.
          foreach (['contacto','correo','celular','resultado'] as $field) $input[$field] = $input[$field] ?? $row[$field] ?? '';
          $management = self::workflow()->apply($row, $input);
          // La razón no se elige: sale del resultado (Workflow::reasonFor), para que el informe nunca la vea contradecir la gestión.
          $input['razones'] = Workflow::reasonFor((string) ($input['tipo_gestion'] ?? ''), $management, self::workflow()->get((int) $row['_ID'])['closure_reason'] ?? null, (string) ($row['razones'] ?? ''));
          $input['contactado'] = $management['outcome'] === 'contactado' ? 'Si' : 'No';
          $input['merece_ticket'] = $management['merit'];
        }
        foreach (['origen','id_pph','bandera'] as $field) $input[$field] = $row[$field] ?? '';
        // Quien hizo la gestión es siempre quien está en sesión (no el captador): así queda en el historial y en los puntos PPH.
        if ($action === 'precaptaciones_actualizar') $input['id_empleado'] = Auth::employeeId();
        if ($action === 'precaptaciones_crear_ticket') {
          if (($row['merece_ticket'] ?? '') !== 'Si') wp_send_json_error(['message'=>'Guarda primero un resultado que merezca tarea.'], 409);
          $latest = self::history()->latest((int) $row['_ID']);
          if (!$latest || $latest['outcome'] !== 'contactado' || (self::workflow()->get((int) $row['_ID'])['status'] ?? '') !== 'pendiente_tarea') throw new \InvalidArgumentException('Registra un contacto confirmado y aprueba la creación de tarea primero.');
          if (self::taskAssigneeLocked($row)) $input['asignado'] = Auth::employeeId();
          $assigned = self::employee((string) ($input['asignado'] ?? $input['id_empleado'] ?? Auth::employeeId()));
          if (($assigned['activo'] ?? '') !== 'Si') wp_send_json_error(['message'=>'Selecciona un funcionario activo.'], 422);
          // Preserve the existing medium/origin while deriving identity from the saved record.
          foreach (['solicitante'=>'contacto','correo_solicitante'=>'correo','celular_solicitante'=>'celular','medio'=>'origen','tipo_inmueble'=>'tipo_inmueble','destinacion'=>'categoria','modalidad_oferta'=>'categoria'] as $target => $source) $input[$target] = $row[$source] ?? '';
          // El origen de la precaptación (glosario 185: "Ruta", "Club PPH") se guarda en la tarea con el nombre de la lista
          // única de Medios ("Ruta" -> "Por ruta"), para que el registro coincida con el glosario "Medio de llamada".
          if (self::$settings instanceof Settings) $input['medio'] = (new MedioCatalog(self::db(), self::$settings))->canonical((string) $input['medio']);
          $input['tema_ayuda'] = 'Captacion';
          if (trim((string) $input['solicitante']) === '' || trim((string) $input['celular_solicitante']) === '' || trim((string) ($input['asunto'] ?? '')) === '' || trim((string) ($input['descripcion'] ?? '')) === '') throw new \InvalidArgumentException('Completa contacto, celular, asunto y descripción de la tarea.');
        }
        if (in_array($action, ['precaptaciones_marcar_duplicada','precaptaciones_marcar_sin_informacion'], true)) self::workflow()->administrative($row, 'cerrar', $action === 'precaptaciones_marcar_duplicada' ? 'Duplicada' : 'Sin información');
        if (in_array($action, ['precaptaciones_actualizar','precaptaciones_marcar_duplicada','precaptaciones_marcar_sin_informacion'], true)) {
          if (array_key_exists('cct_modified', $row)) {
            self::db()->update(self::db()->table('jet_cct_precaptaciones'), ['cct_modified'=>current_time('mysql')], ['_ID'=>(int) $input['id_precaptacion']]);
          }
        }
      } elseif (in_array($action, ['precaptaciones_actualizar','precaptaciones_crear_ticket','precaptaciones_marcar_duplicada','precaptaciones_marcar_sin_informacion'], true)) {
        wp_send_json_error(['message'=>'Selecciona una precaptación válida.'], 422);
      }
    }
    $_POST = $input;
    LegacyPanel::{$method}();
    JsonResponse::error('No se pudo completar la operación.', 500);
  }

  /**
   * Cada acción pide la subpestaña donde se hace (SUBVIEWS['precaptacion']): registrar y sus catálogos, en Añadir
   * precaptación; el resto, en un listado. El listado de todo el equipo (mode=control) además pide Precaptaciones.
   */
  private static function authorizeSubview(string $action, array $input): void
  {
    if (!self::subviewAllows($action, $input)) {
      JsonResponse::error(self::isFormAction($action) ? 'No tienes permiso para entrar a Añadir precaptación.' : 'No tienes permiso para entrar a este listado de precaptaciones.', 403);
    }
  }

  /** @param array<string,mixed> $input */
  public static function subviewAllows(string $action, array $input): bool
  {
    $policy = self::policy();
    if (self::isFormAction($action)) {
      return $policy->canSubview(PageView::VIEW, 'registrar');
    }
    $team = in_array((string) ($input['mode'] ?? ''), ['control', 'admin', 'administrador'], true)
      && in_array($action, ['precaptaciones_filtrar', 'precaptaciones_exportar'], true);
    return $team
      ? $policy->canSubview(PageView::VIEW, 'listado')
      : $policy->canSubview(PageView::VIEW, 'listado') || $policy->canSubview(PageView::VIEW, 'mias');
  }

  private static function isFormAction(string $action): bool
  {
    return in_array($action, ['precaptacion_create', 'precaptacion_catalog_create', 'precaptacion_catalog_lookup'], true);
  }

  private static function notifyCreated(int $id, array $data): void
  {
    $config = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/precaptacion-form.json'), true)['notification'];
    $context = $data + ['creador'=>Auth::user(),'inserted_cct_precaptaciones'=>(string) $id,'panel_url'=>rtrim(SCM_BASE_URL, '/') . '/?tab=precaptacion','banner'=>system_image('banner', system_image('portal_logo_url', SCM_DEFAULT_PORTAL_LOGO_URL))];
    $replace = static function (string $text) use ($context): string {
      return preg_replace_callback('/%([\w]+)%/', static fn(array $match): string => esc_html((string) ($context[$match[1]] ?? '')), $text);
    };
    $html = $replace((string) $config['content']);
    $recipients = preg_split('/[,;]/', (string) $config['custom_email']);
    if (!empty($config['cc_email'])) $recipients = array_merge($recipients, preg_split('/[,;]/', (string) $config['cc_email']));
    self::deferEmail(self::internalEmails('precaptacion_creada', $recipients), $replace((string) $config['subject']), $html);
  }
}
