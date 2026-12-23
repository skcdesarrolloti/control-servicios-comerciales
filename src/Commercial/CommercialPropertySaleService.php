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
 * Marcar inmueble vendido desde una tarea de venta. Reemplaza el formulario "Marcar como vendido inmueble" de
 * JetFormBuilder (mi-cuenta/inmuebles) y escribe lo mismo, en un solo paso:
 *   1. inmuebles_vendidos: la venta. Es lo que cuenta Reportes en "Número de negocios" y "Valor de negocios" del área
 *      Ventas (reportes/backend/Ejecucion.php, fuente ventas_inmuebles_vendidos: id_empleado, fecha, valor). Se le
 *      acredita al responsable de la tarea (su id_empleado real), no a quien la registra;
 *   2. historial del inmueble ("Vendido");
 *   3. el CCT del inmueble y su post: estado Vendido, precio y fecha de la venta;
 *   4. despublicaciones (estado Vendido, categoría Venta);
 *   5. la tarea: Cerrada como Vendido, con su historial y sus dos fechas (TaskTouch).
 * No avisa al propietario (como el formulario: solo queda el historial). Al equipo, por Notificaciones internas.
 */
final class CommercialPropertySaleService
{
  /** Temas de tarea en que se marca la venta. */
  public const TOPICS = ['venta', 'arriendo o venta'];
  public const EVENT = 'inmueble_vendido';
  public const SOLD = 'Vendido';
  /** Estados del inmueble que no se pueden vender (ya cerrado su negocio o fuera del inventario). */
  public const BLOCKED_STATES = ['Vendido', 'Vendida'];
  public const OWNER_NOTE = 'Su inmueble ha sido vendido con éxito por nuestra inmobiliaria.';
  /** Lo que ve el cliente en el historial de su tarea (%s: código del inmueble). */
  public const CLIENT_NOTE = 'El inmueble #%s ha sido vendido al cliente de forma exitosa.';

  /** @var array<string,list<string>> */
  private array $columns = [];
  /** @var callable(string|list<string>,string,string,array<string,mixed>):void */
  private $enqueue;

  /** @param (callable(string|list<string>,string,string,array<string,mixed>):void)|null $enqueue */
  public function __construct(private Database $db, private Settings $settings, ?callable $enqueue = null)
  {
    $this->enqueue = $enqueue ?? [new EmailQueue($db), 'enqueue'];
  }

  /** @param array<string,mixed> $task */
  public static function appliesTo(array $task): bool
  {
    return in_array(CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task)), self::TOPICS, true);
  }

  /**
   * Inmuebles que se pueden marcar vendidos desde la tarea: el vinculado y los cotizados, con sus datos.
   * @param array<string,mixed> $task
   * @return list<array{codigo:string,titulo:string,precio_venta:int,estado:string,tipo_inmueble:string,destinacion:string,disponible:bool}>
   */
  public function candidates(array $task): array
  {
    $codes = [];
    $linked = trim((string) ($task['id_inmueble'] ?? ''), " \t\n\r\0\x0B\"[]");
    if (ctype_digit($linked) && (int) $linked > 0) {
      $codes[$linked] = true;
    }
    try {
      foreach ((new Studies\CommercialStudiesRepository($this->db))->quotedCodes((int) ($task['_ID'] ?? 0)) as $code) {
        if (ctype_digit($code)) {
          $codes[$code] = true;
        }
      }
    } catch (\Throwable $exception) {
      error_log('[venta:cotizados] ' . $exception->getMessage());
    }
    $out = [];
    foreach (array_slice(array_keys($codes), 0, 40) as $code) {
      $row = $this->property((string) $code);
      if ($row === null) {
        continue;
      }
      $state = trim((string) ($row['estado'] ?? ''));
      $out[] = [
        'codigo' => (string) $row['codigo'],
        'titulo' => implode(' · ', array_filter([trim((string) ($row['tipo_inmueble'] ?? '')), trim((string) ($row['barrio'] ?? '')), trim((string) ($row['direccion'] ?? ''))])),
        'precio_venta' => self::amount((string) ($row['precio_venta'] ?? '')),
        'estado' => $state,
        'tipo_inmueble' => trim((string) ($row['tipo_inmueble'] ?? '')),
        'destinacion' => trim((string) ($row['destinacion'] ?? '')),
        'disponible' => !in_array($state, self::BLOCKED_STATES, true),
      ];
    }
    return $out;
  }

  /**
   * Registra la venta. El controlador ya validó el permiso de cerrar y el alcance de la tarea.
   * @param array<string,mixed> $task
   * @param array<string,mixed> $input codigo, valor, fecha (Y-m-d), cliente, observacion
   * @return array{venta:int,codigo:string,valor:int,message:string}
   */
  public function markSold(array $task, array $input, ?int $now = null): array
  {
    $now ??= time();
    $ticketPk = (int) ($task['_ID'] ?? 0);
    if ($ticketPk <= 0) {
      throw new \InvalidArgumentException('Tarea no encontrada.');
    }
    if (!self::appliesTo($task)) {
      throw new \InvalidArgumentException('Marcar inmueble vendido solo aplica a las tareas de venta.');
    }
    if (in_array(trim((string) ($task['estado_comercial'] ?? '')), CommercialStatusCatalog::CLOSED, true) || mb_strtolower(trim((string) ($task['estado'] ?? '')), 'UTF-8') === 'cerrado') {
      throw new \InvalidArgumentException('La tarea ya está cerrada: actívala para registrar la venta.');
    }
    $text = static fn(string $key, int $max): string => mb_substr(trim(strip_tags(is_scalar($input[$key] ?? null) ? (string) $input[$key] : '')), 0, $max);
    $code = $text('codigo', 20);
    $allowed = array_column($this->candidates($task), null, 'codigo');
    if (!isset($allowed[$code])) {
      throw new \InvalidArgumentException('Elige el inmueble vendido: el de la tarea o uno de los cotizados.');
    }
    if (!$allowed[$code]['disponible']) {
      throw new \InvalidArgumentException('El inmueble #' . $code . ' ya está marcado como vendido.');
    }
    $value = self::amount($text('valor', 30));
    if ($value <= 0) {
      throw new \InvalidArgumentException('Escribe el valor exacto de la venta.');
    }
    $saleTs = $this->saleDate($text('fecha', 10), $now);
    $client = $text('cliente', 160) ?: trim((string) ($task['solicitante'] ?? ''));
    if ($client === '') {
      throw new \InvalidArgumentException('Escribe el nombre del cliente que compró.');
    }
    $notes = $text('observacion', 2000);

    // A quién se le acredita la venta en las metas: al responsable de la tarea.
    $sellerId = trim((string) ($task['id_empleado'] ?? ''));
    $seller = $sellerId !== '' ? $this->db->getRow('SELECT id_empleado, nombre, correo FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE id_empleado = ? LIMIT 1', [$sellerId]) : null;
    if ($seller === null) {
      throw new \InvalidArgumentException('La tarea no tiene un consultor/a responsable: trasládala a quien hizo la venta antes de registrarla.');
    }
    $actorId = trim(Auth::employeeId());
    $actor = $actorId !== '' ? $this->db->getRow('SELECT id_empleado, nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE id_empleado = ? LIMIT 1', [$actorId]) : null;
    if ($actor === null) {
      throw new \RuntimeException('Tu usuario no está vinculado a un funcionario: no se puede registrar la venta.');
    }
    $actorName = trim((string) ($actor['nombre'] ?? '')) ?: Auth::user();
    $sellerName = trim((string) ($seller['nombre'] ?? ''));

    $property = $this->property($code) ?? [];
    $propertyId = (int) ($property['_ID'] ?? 0);
    $stamp = date('Y-m-d H:i:s', $now);
    $common = ['cct_status' => 'publish', 'cct_author_id' => $actorId, 'cct_created' => $stamp, 'cct_modified' => $stamp];
    $money = '$ ' . number_format($value, 0, ',', '.');
    $summary = 'Inmueble #' . $code . ' vendido a ' . $client . ' por ' . $money . ' el ' . date('d/m/Y', $saleTs) . '. Venta acreditada a ' . $sellerName . '.' . ($notes !== '' ? ' ' . $notes : '');

    $pdo = $this->db->pdo();
    $own = !$pdo->inTransaction();
    if ($own) {
      (new PropertyChangeLog($this->db))->install();
      $pdo->beginTransaction();
    }
    try {
      // 1. La venta (Reportes: Número y Valor de negocios de Ventas).
      $this->insert('jet_cct_inmuebles_vendidos', $common + [
        'fecha' => $saleTs, 'id_inmueble' => $code, 'id__ticket' => (string) $ticketPk, 'cliente' => $client,
        'id_empleado' => (string) $seller['id_empleado'], 'empleado' => $sellerName,
        'tipo_inmueble' => (string) ($property['tipo_inmueble'] ?? ''), 'destinacion' => (string) ($property['destinacion'] ?? ''), 'valor' => (string) $value,
      ], true);
      $saleId = (int) $this->db->lastInsertId();
      // 2. Historial del inmueble.
      $this->insert('jet_cct_historial_del_inmueble', $common + [
        'fecha' => $now, 'id_inmueble' => $code, 'id_inmueble_data' => (string) $propertyId, 'id_empleado' => $actorId, 'funcionario' => $actorName,
        'id_ticket' => (string) $ticketPk, 'tipo_reporte' => self::SOLD, 'tipo_de_reporte_his' => self::SOLD, 'observacion' => self::OWNER_NOTE,
      ]);
      // 3. El inmueble (CCT y post).
      if ($propertyId > 0) {
        (new PropertyChangeLog($this->db))->record($code, PropertyChangeLog::diff($property, ['precio_venta' => (string) $value]), 'venta', $actorId, $now);
        $this->update('jet_cct_inmuebles', $propertyId, ['estado' => self::SOLD, 'precio_venta' => (string) $value, 'fecha_actualizacion' => $now, 'cct_modified' => $stamp]);
      }
      foreach (['estado' => self::SOLD, 'fecha-despublicado' => (string) $saleTs, 'valor-venta' => (string) $value, 'publicado-portales' => 'No'] as $key => $meta) {
        $this->setMeta((int) $code, $key, $meta);
      }
      // 4. Despublicación.
      $this->insert('jet_cct_despublicaciones', $common + [
        'fecha' => $now, 'id_inmueble' => $code, 'empleado' => $actorName, 'id_empleado' => $actorId, 'estado' => self::SOLD,
        'categoria_publicacion' => 'Venta', 'observacion_despublicacion' => 'Inmueble vendido por nuestra inmobiliaria',
        'id_empleado_dueno' => (string) ($property['id_funcionario'] ?? ''), 'tipo_publicacion' => (string) ($property['tipo_inmueble'] ?? ''),
        'destinacion_publicacion' => (string) ($property['destinacion'] ?? ''),
      ]);
      // 5. La tarea: cerrada como Vendido (sin tocar estado_administrativo).
      $this->update('jet_cct_tickets', $ticketPk, ['estado' => 'Cerrado', 'estado_comercial' => self::SOLD, 'id_inmueble' => $code, 'id_inmueble_data' => (string) $propertyId,
        CommercialTicketsRepository::RESUME_COLUMN => null] + CommercialTaskReasons::closure(CommercialTaskReasons::SALE_CLOSURE, $now) + TaskTouch::stamp($now));
      // El historial lo ve el cliente en su vista pública: el mismo texto del formulario. El detalle (valor, a quién se
      // acredita, observación) va en una nota interna.
      $this->insert('jet_cct_historial_del_ticket', $common + [
        'fecha' => $now, 'id_ticket' => (string) $ticketPk, 'id_inmueble' => $code, 'id_empleado' => $actorId, 'nombre' => $actorName,
        'respuesta' => '<p>' . htmlspecialchars(sprintf(self::CLIENT_NOTE, $code), ENT_QUOTES, 'UTF-8') . '</p>',
      ]);
      $this->insert('jet_cct_notas_ticket', $common + [
        'fecha' => $now, 'id_ticket' => (string) $ticketPk, 'id_empleado' => $actorId, 'nombre' => $actorName, 'observacion' => 'Tarea cerrada como Vendido. ' . $summary,
      ]);
      if ($own) {
        $pdo->commit();
      }
    } catch (\Throwable $error) {
      if ($own) {
        $pdo->rollBack();
      }
      throw $error;
    }

    $this->notify($task, $code, $summary, (string) ($seller['correo'] ?? ''), $actorId === (string) $seller['id_empleado']);
    return ['venta' => $saleId, 'codigo' => $code, 'valor' => $value, 'message' => 'Inmueble #' . $code . ' marcado como vendido por ' . $money . '. La venta se le acreditó a ' . $sellerName . ' y la tarea quedó cerrada.'];
  }

  /** Valor en pesos sin puntos ni símbolos ("$ 350.000.000" => 350000000; los decimales con coma se ignoran). */
  public static function amount(string $value): int
  {
    $value = preg_replace('/[,]\d{1,2}$/', '', trim($value)) ?? '';
    $digits = preg_replace('/\D+/', '', $value) ?? '';
    return $digits === '' ? 0 : (int) $digits;
  }

  /** Fecha de la venta: hoy o antes (hasta un año atrás), al mediodía de Colombia. */
  private function saleDate(string $date, int $now): int
  {
    $zone = new \DateTimeZone(\SCM\Support\ColombiaBusinessCalendar::TIMEZONE);
    $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
    if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
      throw new \InvalidArgumentException('Elige la fecha de la venta.');
    }
    $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->setTime(0, 0);
    if ($parsed > $today || $parsed < $today->modify('-1 year')) {
      throw new \InvalidArgumentException('La fecha de la venta debe ser de hoy o de los últimos 12 meses.');
    }
    return $parsed->setTime(12, 0)->getTimestamp();
  }

  /**
   * Un solo correo: el responsable (si no la registró él mismo) y en copia los marcados en Notificaciones internas.
   * @param array<string,mixed> $task
   */
  private function notify(array $task, string $code, string $summary, string $sellerEmail, bool $selfRegistered): void
  {
    $internal = new CommercialInternalNotifications($this->db, $this->settings);
    $to = array_merge($selfRegistered ? [] : [$sellerEmail], $internal->emails(self::EVENT));
    $to = array_values(array_unique(array_filter(array_map('trim', $to), static fn(string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)));
    if ($to === []) {
      return;
    }
    $ticketPk = (int) ($task['_ID'] ?? 0);
    $body = '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . EmailTemplate::e($summary) . '</p>'
      . '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">Tarea #' . $ticketPk . ': ' . EmailTemplate::e(trim((string) ($task['asunto'] ?? ''))) . '</p>'
      . '<div style="text-align:center;">' . EmailTemplate::buttons([['url' => Calls\CommercialCallsNotifier::panelUrl($ticketPk), 'label' => 'Ver tarea']]) . '</div>';
    $html = str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render('Inmueble #' . $code . ' vendido', $body));
    try {
      ($this->enqueue)($to, 'Inmueble #' . $code . ' vendido · tarea #' . $ticketPk, $html, ['source_module' => 'inmuebles', 'provider' => 'email_smtp', 'dedupe_key' => self::EVENT . ':' . $code . ':' . $ticketPk]);
    } catch (\Throwable $exception) {
      error_log('[venta:aviso] ' . $exception->getMessage());
    }
  }

  /** @return array<string,mixed>|null */
  private function property(string $code): ?array
  {
    return ctype_digit($code) ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo = ? LIMIT 1', [$code]) : null;
  }

  /** @param array<string,mixed> $data Solo las columnas que existen; $required: sin la tabla no se registra la venta. */
  private function insert(string $name, array $data, bool $required = false): void
  {
    $columns = $this->columns($name);
    if ($columns === []) {
      if ($required) {
        throw new \RuntimeException('No existe la tabla ' . $name . ': no se puede registrar la venta.');
      }
      return;
    }
    $this->db->insert($this->db->table($name), array_intersect_key($data, array_flip($columns)));
  }

  /** @param array<string,mixed> $data */
  private function update(string $name, int $id, array $data): void
  {
    $data = array_intersect_key($data, array_flip($this->columns($name)));
    if ($id > 0 && $data !== []) {
      $this->db->update($this->db->table($name), $data, ['_ID' => $id]);
    }
  }

  private function setMeta(int $post, string $key, string $value): void
  {
    if ($post <= 0 || $this->columns('postmeta') === []) {
      return;
    }
    $table = $this->db->table('postmeta');
    $id = (int) $this->db->getVar('SELECT meta_id FROM `' . $table . '` WHERE post_id = ? AND meta_key = ? ORDER BY meta_id DESC LIMIT 1', [$post, $key]);
    if ($id > 0) {
      $this->db->update($table, ['meta_value' => $value], ['meta_id' => $id]);
    } else {
      $this->db->insert($table, ['post_id' => $post, 'meta_key' => $key, 'meta_value' => $value]);
    }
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
      } catch (\Throwable) {
        $this->columns[$name] = [];
      }
    }
    return $this->columns[$name];
  }
}
