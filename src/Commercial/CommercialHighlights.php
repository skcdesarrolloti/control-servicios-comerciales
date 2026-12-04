<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\SharedNotificationsBridge;
use SCM\Commercial\Calls\CommercialCallsNotifier;

/**
 * Destacados de inmuebles en portales: cupos del funcionario, solicitar, cancelar y liberar. Las tablas son las que
 * comparte con portales-sucasa (backend/app/Services/WordPressHighlightService.php) y gestor-destacados; el encargado
 * activa las solicitudes desde allá. La cuenta de cupos sigue la misma regla para que ambos digan lo mismo:
 *  - asignados: la columna del portal en wp_jet_cct_funcionarios;
 *  - usados: inmuebles públicos con el portal activo cuyo cupo es de la persona (quien lo pidió, según la última fila
 *    de wp_jet_cct_inmuebles_destacados de ese portal; si no hay, el consultor/a del inmueble);
 *  - pendientes: sus solicitudes pendientes de ese portal que aún no están activas;
 *  - sin asignar: asignados − usados − pendientes, sin pasar del límite general del portal (Configuración › Inmuebles ›
 *    Cupos de destacados, fila del portal en wp_jet_cct_confi_sistema; 0 = sin límite general).
 */
final class CommercialHighlights
{
  public const REQUESTED_EVENT = 'destacado_solicitado';
  public const RELEASED_EVENT = 'destacado_liberado';
  /** WhatsApp de solicitar y liberar (plantillas en docs/plantillas-whatsapp-inmuebles.md). */
  public const TEMPLATE_REQUESTED = 'scm_destacado_solicitado_funcionario_v1';
  public const TEMPLATE_RELEASED = 'scm_destacado_liberado_funcionario_v1';
  /** Administración de destacados en el panel de portales (portales-sucasa), donde el encargado activa y retira. */
  public const PORTALS_ADMIN_URL = 'https://portal-admin-8xq2.sucasainmobiliaria.com.co/#/property-highlights';

  /** Razones que se ofrecen al solicitar (valor guardado => texto). */
  public const REASONS = ['Precio' => 'Precio', 'Ubicacion' => 'Ubicación', 'Fotos' => 'Fotos', 'Oportunidad' => 'Oportunidad', 'Rotacion' => 'Rotación'];

  private const LOCK = 'scm_destacados';

  private Database $db;
  private ?Settings $settings;
  /** @var callable(list<string>,string,string,array<string,mixed>):void */
  private $enqueue;
  /** @var callable(string,string,list<array<string,mixed>>,array<string,mixed>):void */
  private $whatsapp;

  public function __construct(Database $db, ?Settings $settings = null, ?callable $enqueue = null, ?callable $whatsapp = null)
  {
    $this->db = $db;
    $this->settings = $settings;
    $this->enqueue = $enqueue ?? static function (array $to, string $subject, string $html, array $options) use ($db): void {
      (new EmailQueue($db))->enqueue($to, $subject, $html, $options);
    };
    $this->whatsapp = $whatsapp ?? static function (string $phone, string $template, array $components, array $options) use ($db): void {
      $bridge = new SharedNotificationsBridge($db);
      $queue = $bridge->queue();
      if ($queue !== null) {
        $queue->enqueueWhatsAppOfficialTemplate($phone, $template, $components, $options + ['project_code' => $bridge->projectCode(), 'created_by' => 'control-servicios-comerciales']);
      }
    };
  }

  /** @return array<string,int> portal => límite general (0 = sin límite). */
  public function limits(): array
  {
    $limits = array_fill_keys(array_keys(CommercialPropertiesRepository::PORTALS), 0);
    try {
      $keys = array_keys($limits);
      $rows = $this->db->getResults('SELECT `funcion`, `valor` FROM `' . $this->db->table('jet_cct_confi_sistema') . '` WHERE `funcion` IN (' . implode(',', array_fill(0, count($keys), '?')) . ')', $keys);
      foreach ($rows as $row) {
        $key = (string) ($row['funcion'] ?? '');
        if (array_key_exists($key, $limits)) {
          $limits[$key] = max(0, (int) ($row['valor'] ?? 0));
        }
      }
    } catch (\Throwable) {
      // Sin la tabla de configuración no hay límite general.
    }
    return $limits;
  }

  /**
   * Cupos de la persona en cada portal.
   * @return array<string,array{label:string,assigned:int,used:int,pending:int,available:int,limit:int,portal_in_use:int}>
   */
  public function quotas(string $employeeId): array
  {
    $employeeId = trim($employeeId);
    $assignedRow = [];
    if ($employeeId !== '') {
      $cols = implode(', ', array_map(static fn(string $key): string => "`{$key}`", array_keys(CommercialPropertiesRepository::PORTALS)));
      try {
        $assignedRow = $this->db->getRow("SELECT {$cols} FROM `" . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [$employeeId]) ?? [];
      } catch (\Throwable) {
        $assignedRow = [];
      }
    }
    $limits = $this->limits();
    $out = [];
    foreach (CommercialPropertiesRepository::PORTALS as $key => $portal) {
      $assigned = max(0, (int) ($assignedRow[$key] ?? 0));
      $used = $this->usedBy($key, $employeeId);
      $pending = $employeeId !== '' ? $this->pendingBy($key, $employeeId) : 0;
      $inUse = $limits[$key] > 0 ? $this->portalInUse($key) : 0;
      $available = max(0, $assigned - $used - $pending);
      if ($limits[$key] > 0) {
        $available = min($available, max(0, $limits[$key] - $inUse));
      }
      $out[$key] = ['label' => (string) $portal['label'], 'assigned' => $assigned, 'used' => $used, 'pending' => $pending, 'available' => $available, 'limit' => $limits[$key], 'portal_in_use' => $inUse];
    }
    return $out;
  }

  /** Total de la persona: cupos, asignados a inmuebles (activos + pendientes) y sin asignar. @return array{assigned:int,in_use:int,available:int} */
  public static function totals(array $quotas): array
  {
    $assigned = $inUse = $available = 0;
    foreach ($quotas as $quota) {
      $assigned += (int) ($quota['assigned'] ?? 0);
      $inUse += (int) ($quota['used'] ?? 0) + (int) ($quota['pending'] ?? 0);
      $available += (int) ($quota['available'] ?? 0);
    }
    return ['assigned' => $assigned, 'in_use' => $inUse, 'available' => $available];
  }

  /**
   * Lo que necesita el popup Destacar: el inmueble, sus portales activos y pendientes y los cupos de la persona.
   * @return array<string,mixed>
   */
  public function options(string $code, string $employeeId): array
  {
    $property = $this->property($code);
    if ($property === null) {
      throw new \InvalidArgumentException('Inmueble no encontrado.');
    }
    $propCode = self::codeOf($property);
    $pending = array_map('strval', $this->db->getCol('SELECT `portal` FROM `' . $this->db->table('skc_destacado_solicitudes') . "` WHERE `codigo_inmueble` = ? AND `estado` = 'pendiente'", [$propCode]));
    $quotas = $this->quotas($employeeId);
    $portals = [];
    foreach (CommercialPropertiesRepository::PORTALS as $key => $portal) {
      $active = CommercialPropertiesRepository::isAffirmative($property[$portal['property_column']] ?? '');
      $portals[] = ['key' => $key, 'active' => $active, 'pending' => in_array($key, $pending, true)] + $quotas[$key];
    }
    return [
      'codigo' => $propCode,
      'estado' => trim((string) ($property['estado'] ?? '')),
      'publico' => self::isPublic($property),
      'portals' => $portals,
      'totals' => self::totals($quotas),
      'reasons' => array_map(static fn(string $value, string $label): array => ['value' => $value, 'label' => $label], array_keys(self::REASONS), self::REASONS),
    ];
  }

  /**
   * Solicita destacar el inmueble en un portal. Lo valida todo en el servidor dentro de una transacción con candado, para
   * que dos solicitudes a la vez no gasten el mismo último cupo.
   * @return array{message:string,request_id:int}
   */
  public function request(string $code, string $portal, string $reason, bool $opportunity, bool $negotiable, string $employeeId, string $employeeName): array
  {
    $employeeId = trim($employeeId);
    if (!isset(CommercialPropertiesRepository::PORTALS[$portal])) {
      throw new \InvalidArgumentException('Elige un portal válido.');
    }
    if (!isset(self::REASONS[$reason])) {
      throw new \InvalidArgumentException('Elige la razón del destacado.');
    }
    if ($employeeId === '') {
      throw new \InvalidArgumentException('No se pudo identificar tu usuario de funcionario para descontar el cupo.');
    }
    $info = CommercialPropertiesRepository::PORTALS[$portal];
    $label = (string) $info['label'];

    $requestId = 0;
    $property = [];
    $this->locked(function () use ($code, $portal, $reason, $opportunity, $negotiable, $employeeId, $employeeName, $info, $label, &$requestId, &$property): void {
      $property = $this->property($code, true);
      if ($property === null) {
        throw new \InvalidArgumentException('Inmueble no encontrado.');
      }
      if (!self::isPublic($property)) {
        throw new \InvalidArgumentException('Solo se puede destacar un inmueble público.');
      }
      if (CommercialPropertiesRepository::isAffirmative($property[$info['property_column']] ?? '')) {
        throw new \InvalidArgumentException('El inmueble ya está destacado en ' . $label . '.');
      }
      $propCode = self::codeOf($property);
      $requests = $this->db->table('skc_destacado_solicitudes');
      if ((int) $this->db->getVar("SELECT COUNT(*) FROM `{$requests}` WHERE `codigo_inmueble` = ? AND `portal` = ? AND `estado` = 'pendiente'", [$propCode, $portal]) > 0) {
        throw new \InvalidArgumentException('El inmueble ya tiene una solicitud pendiente en ' . $label . '.');
      }
      $quota = $this->quotas($employeeId)[$portal];
      if ($quota['assigned'] <= 0) {
        throw new \InvalidArgumentException('No tienes cupos asignados en ' . $label . '.');
      }
      if ($quota['limit'] > 0 && $quota['portal_in_use'] >= $quota['limit']) {
        throw new \InvalidArgumentException($label . ' llegó a su límite general: ' . $quota['portal_in_use'] . ' de ' . $quota['limit'] . ' cupos en uso.');
      }
      if ($quota['available'] <= 0) {
        throw new \InvalidArgumentException('No tienes cupos sin asignar en ' . $label . '. Tienes ' . $quota['assigned'] . ', usados ' . $quota['used'] . ' y pendientes ' . $quota['pending'] . '.');
      }
      $now = time();
      $this->db->insert($requests, [
        'codigo_inmueble' => $propCode,
        'inmueble_id' => (int) $property['_ID'],
        'portal' => $portal,
        'razon' => $reason,
        'oportunidad' => $opportunity ? 'Si' : 'No',
        'negociable' => $negotiable ? 'Si' : 'No',
        'estado' => 'pendiente',
        'solicitado_por_id' => $employeeId,
        'solicitado_por_nombre' => $employeeName,
        'quota_consumida' => 'No',
        'requested_at' => date('Y-m-d H:i:s', $now),
      ]);
      $requestId = (int) $this->db->lastInsertId();
      $this->db->update($this->db->table('jet_cct_inmuebles'), ['marcado_destacado' => 'Si', 'fecha_destacado' => $now], ['_ID' => (int) $property['_ID']]);
      $this->history($propCode, $employeeId, $employeeName, 'Se solicitó destacar el inmueble en ' . $label . '. Razón: ' . self::REASONS[$reason] . '.', $now);
    });

    $this->notify(self::REQUESTED_EVENT, $property, $label, $employeeName, [
      'Razón' => self::REASONS[$reason],
      '¿Oportunidad?' => $opportunity ? 'Sí' : 'No',
      '¿Negociable?' => $negotiable ? 'Sí' : 'No',
    ], $employeeId, []);
    $this->whatsapp(self::REQUESTED_EVENT, self::TEMPLATE_REQUESTED, $property, $label, [$requestId > 0 ? (string) $requestId : date('YmdHi')], $employeeId, $employeeName, [], [
      self::REASONS[$reason] . ' · Oportunidad: ' . ($opportunity ? 'Sí' : 'No') . ' · Negociable: ' . ($negotiable ? 'Sí' : 'No'),
    ]);
    return ['message' => 'Solicitud de destacado en ' . $label . ' enviada. El encargado la activa en el portal.', 'request_id' => $requestId];
  }

  /** Cancela una solicitud pendiente propia y deja el inmueble sin la marca de solicitado si ya no le queda ninguna. */
  public function cancel(int $requestId, string $employeeId, string $employeeName): string
  {
    $employeeId = trim($employeeId);
    $requests = $this->db->table('skc_destacado_solicitudes');
    $request = $requestId > 0 ? $this->db->getRow("SELECT * FROM `{$requests}` WHERE `id` = ? LIMIT 1", [$requestId]) : null;
    if ($request === null) {
      throw new \InvalidArgumentException('Solicitud no encontrada.');
    }
    if (($request['estado'] ?? '') !== 'pendiente') {
      throw new \InvalidArgumentException('Solo se pueden cancelar solicitudes pendientes.');
    }
    if ($employeeId === '' || trim((string) ($request['solicitado_por_id'] ?? '')) !== $employeeId) {
      throw new \InvalidArgumentException('Solo puedes cancelar tus solicitudes.');
    }
    $code = (string) ($request['codigo_inmueble'] ?? '');
    $label = (string) (CommercialPropertiesRepository::PORTALS[(string) ($request['portal'] ?? '')]['label'] ?? $request['portal'] ?? '');
    $this->locked(function () use ($requests, $requestId, $code, $label, $employeeId, $employeeName): void {
      $this->db->delete($requests, ['id' => $requestId]);
      $property = $this->property($code, true);
      if ($property !== null && (int) $this->db->getVar("SELECT COUNT(*) FROM `{$requests}` WHERE `codigo_inmueble` = ? AND `estado` = 'pendiente'", [self::codeOf($property)]) === 0) {
        $this->db->update($this->db->table('jet_cct_inmuebles'), ['marcado_destacado' => 'No'], ['_ID' => (int) $property['_ID']]);
      }
      $this->history($code, $employeeId, $employeeName, 'Se canceló la solicitud de destacado en ' . $label . '.', time());
    });
    return 'Solicitud de ' . $label . ' cancelada.';
  }

  /**
   * Libera el cupo del inmueble en un portal o en todos ('todos'). Con el permiso, sobre cualquier inmueble (las acciones
   * del inmueble dependen del permiso, no de quién lo tiene). Avisa al encargado para que lo retire del portal.
   */
  public function release(string $code, string $portal, string $employeeId, string $employeeName): string
  {
    $employeeId = trim($employeeId);
    $released = [];
    $holders = [];
    $property = [];
    $this->locked(function () use ($code, $portal, $employeeId, $employeeName, &$released, &$holders, &$property): void {
      $property = $this->property($code, true);
      if ($property === null) {
        throw new \InvalidArgumentException('Inmueble no encontrado.');
      }
      $active = array_filter(CommercialPropertiesRepository::PORTALS, static fn(array $info): bool => CommercialPropertiesRepository::isAffirmative($property[$info['property_column']] ?? ''));
      if ($portal === 'todos' || $portal === 'all') {
        $released = $active;
      } elseif (isset($active[$portal])) {
        $released = [$portal => $active[$portal]];
      } elseif (isset(CommercialPropertiesRepository::PORTALS[$portal])) {
        throw new \InvalidArgumentException('El inmueble no está destacado en ' . CommercialPropertiesRepository::PORTALS[$portal]['label'] . '.');
      } else {
        throw new \InvalidArgumentException('Elige el portal que vas a liberar.');
      }
      if ($released === []) {
        throw new \InvalidArgumentException('El inmueble no tiene destacados activos.');
      }
      $propCode = self::codeOf($property);
      foreach (array_keys($released) as $key) {
        $holder = $this->holder($key, $property);
        if ($holder !== '' && $holder !== $employeeId) {
          $holders[$holder] = $holder;
        }
      }
      $remaining = array_diff_key($active, $released) !== [];
      $pending = (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('skc_destacado_solicitudes') . "` WHERE `codigo_inmueble` = ? AND `estado` = 'pendiente'", [$propCode]) > 0;
      $update = array_fill_keys(array_map(static fn(array $info): string => (string) $info['property_column'], $released), 'No');
      $update['destacado'] = $remaining ? 'Si' : 'No';
      $update['marcado_destacado'] = $pending ? 'Si' : 'No';
      $update['fecha_destacado'] = ($remaining || $pending) ? ($property['fecha_destacado'] ?? time()) : null;
      $this->db->update($this->db->table('jet_cct_inmuebles'), $update, ['_ID' => (int) $property['_ID']]);
      $labels = implode(', ', array_map(static fn(array $info): string => (string) $info['label'], $released));
      $this->history($propCode, $employeeId, $employeeName, 'Se liberó el cupo de destacado de ' . $labels . ($remaining ? '. Los demás portales siguen activos.' : '.'), time());
    });
    $labels = implode(', ', array_map(static fn(array $info): string => (string) $info['label'], $released));
    $this->notify(self::RELEASED_EVENT, $property, $labels, $employeeName, [], $employeeId, array_values($holders));
    $this->whatsapp(self::RELEASED_EVENT, self::TEMPLATE_RELEASED, $property, $labels, [date('YmdHi')], $employeeId, $employeeName, array_values($holders), []);
    return 'Cupo de ' . $labels . ' liberado en el inmueble #' . self::codeOf($property) . '.';
  }

  /**
   * WhatsApp a los marcados del aviso en Notificaciones internas (si sus copias van por WhatsApp; de entrada sí) y, al
   * liberar, a quien tenía el cupo, que lo recibe siempre. Lleva el contacto de quien hizo la acción en una sola variable
   * y el botón fijo a la administración de destacados. Nadie recibe el WhatsApp de lo que hizo él mismo.
   * @param array<string,mixed> $property
   * @param list<string> $dedupe
   * @param list<string> $holders id_empleado que lo reciben siempre
   * @param list<string> $extra variables entre el portal y el contacto
   */
  private function whatsapp(string $event, string $template, array $property, string $portals, array $dedupe, string $actorId, string $actorName, array $holders, array $extra): void
  {
    if ($this->settings === null) {
      return;
    }
    try {
      $funcionarios = $this->db->table('jet_cct_funcionarios');
      $people = [];
      foreach ($holders as $holder) {
        $row = $this->db->getRow("SELECT `id_empleado`, `nombre`, `celular` FROM `{$funcionarios}` WHERE TRIM(`id_empleado`) = ? AND `activo` = 'Si' LIMIT 1", [$holder]);
        if ($row !== null) {
          $people[$holder] = ['id' => $holder, 'nombre' => (string) ($row['nombre'] ?? ''), 'celular' => (string) ($row['celular'] ?? '')];
        }
      }
      foreach ((new CommercialInternalNotifications($this->db, $this->settings))->recipients($event, 'whatsapp') as $person) {
        $people[$person['id']] ??= $person;
      }
      unset($people[$actorId]);
      if ($people === []) {
        return;
      }
      $actor = $this->db->getRow("SELECT `nombre`, `correo`, `celular` FROM `{$funcionarios}` WHERE TRIM(`id_empleado`) = ? LIMIT 1", [$actorId]) ?? [];
      $contact = CommercialCallsNotifier::contactLine(['nombre_empleado' => trim((string) ($actor['nombre'] ?? '')) ?: $actorName, 'correo_empleado' => (string) ($actor['correo'] ?? ''), 'celular_empleado' => (string) ($actor['celular'] ?? '')]);
      $code = self::codeOf($property);
      $place = trim(implode(' en ', array_filter([trim((string) ($property['tipo_inmueble'] ?? '')), trim((string) ($property['barrio'] ?? ''))]))) ?: 'Inmueble';
      foreach ($people as $person) {
        $phone = CommercialCallsNotifier::phone($person['celular'], '57');
        if ($phone === '') {
          continue;
        }
        $values = array_merge([trim((string) strtok($person['nombre'], ' ')) ?: 'equipo', $code, $place, $portals], $extra, [$contact]);
        // El botón "Abrir destacados" es estático (PORTALS_ADMIN_URL): Meta lo envía tal cual, sin parámetros.
        $components = [['type' => 'body', 'parameters' => array_map(static fn(string $value): array => ['type' => 'text', 'text' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, 180) ?: '-'], $values)]];
        ($this->whatsapp)($phone, $template, $components, ['source_module' => 'inmuebles-destacados-whatsapp', 'dedupe_key' => $event . ':' . $code . ':' . implode(':', $dedupe) . ':whatsapp:' . $person['id'], 'priority' => 100, 'template_language' => CommercialCallsNotifier::TEMPLATE_LANGUAGE]);
      }
    } catch (\Throwable $error) {
      error_log('[commercial-destacados:whatsapp] ' . $event . ': ' . $error->getMessage());
    }
  }

  /** Cupos usados en el portal por la persona (ver la regla en la descripción de la clase). */
  private function usedBy(string $portal, string $employeeId): int
  {
    if ($employeeId === '') {
      return 0;
    }
    $info = CommercialPropertiesRepository::PORTALS[$portal];
    $history = $this->db->table('jet_cct_inmuebles_destacados');
    try {
      return (int) $this->db->getVar(
        'SELECT COUNT(*) FROM `' . $this->db->table('jet_cct_inmuebles') . "` i
           LEFT JOIN (SELECT `id_inmueble`, MAX(`_ID`) AS latest_id FROM `{$history}` WHERE `{$info['history_column']}` = 'Si' GROUP BY `id_inmueble`) m ON m.`id_inmueble` = i.`codigo`
           LEFT JOIN `{$history}` d ON d.`_ID` = m.latest_id
          WHERE TRIM(i.`estado`) = 'Publico' AND i.`{$info['property_column']}` = 'Si'
            AND COALESCE(NULLIF(TRIM(d.`id_empleado`), ''), NULLIF(TRIM(i.`id_funcionario`), '')) = ?",
        [$employeeId]
      );
    } catch (\Throwable) {
      // Sin la tabla del historial de destacados, el cupo es del consultor/a del inmueble.
      return (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('jet_cct_inmuebles') . "` WHERE TRIM(`estado`) = 'Publico' AND `{$info['property_column']}` = 'Si' AND TRIM(`id_funcionario`) = ?", [$employeeId]);
    }
  }

  private function pendingBy(string $portal, string $employeeId): int
  {
    $column = CommercialPropertiesRepository::PORTALS[$portal]['property_column'];
    return (int) $this->db->getVar(
      'SELECT COUNT(*) FROM `' . $this->db->table('skc_destacado_solicitudes') . '` s
         LEFT JOIN `' . $this->db->table('jet_cct_inmuebles') . "` i ON i.`codigo` = s.`codigo_inmueble`
        WHERE s.`solicitado_por_id` = ? AND s.`portal` = ? AND s.`estado` = 'pendiente' AND COALESCE(i.`{$column}`, 'No') <> 'Si'",
      [$employeeId, $portal]
    );
  }

  /** Cupos del portal en uso por todo el equipo: inmuebles públicos destacados ahí y solicitudes pendientes. */
  private function portalInUse(string $portal): int
  {
    $column = CommercialPropertiesRepository::PORTALS[$portal]['property_column'];
    $inmuebles = $this->db->table('jet_cct_inmuebles');
    $active = (int) $this->db->getVar("SELECT COUNT(*) FROM `{$inmuebles}` WHERE TRIM(`estado`) = 'Publico' AND `{$column}` = 'Si'");
    $pending = (int) $this->db->getVar(
      'SELECT COUNT(*) FROM `' . $this->db->table('skc_destacado_solicitudes') . "` s LEFT JOIN `{$inmuebles}` i ON i.`codigo` = s.`codigo_inmueble`
        WHERE s.`portal` = ? AND s.`estado` = 'pendiente' AND COALESCE(i.`{$column}`, 'No') <> 'Si'",
      [$portal]
    );
    return $active + $pending;
  }

  /** De quién es el cupo activo del inmueble en ese portal: quien lo pidió (último destacado) o su consultor/a. @param array<string,mixed> $property */
  private function holder(string $portal, array $property): string
  {
    $info = CommercialPropertiesRepository::PORTALS[$portal];
    try {
      $holder = trim((string) $this->db->getVar('SELECT `id_empleado` FROM `' . $this->db->table('jet_cct_inmuebles_destacados') . "` WHERE `id_inmueble` = ? AND `{$info['history_column']}` = 'Si' ORDER BY `_ID` DESC LIMIT 1", [self::codeOf($property)]));
    } catch (\Throwable) {
      $holder = '';
    }
    return $holder !== '' ? $holder : trim((string) ($property['id_funcionario'] ?? ''));
  }

  /** @return array<string,mixed>|null */
  private function property(string $code, bool $lock = false): ?array
  {
    $code = trim($code);
    if ($code === '') {
      return null;
    }
    $forUpdate = $lock && $this->db->pdo()->inTransaction() && $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    return $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE `codigo` = ? OR `_ID` = ? LIMIT 1' . $forUpdate, [$code, ctype_digit($code) ? (int) $code : 0]);
  }

  /** @param array<string,mixed> $property */
  private static function codeOf(array $property): string
  {
    $code = trim((string) ($property['codigo'] ?? ''));
    return $code !== '' ? $code : (string) (int) ($property['_ID'] ?? 0);
  }

  /** @param array<string,mixed> $property */
  private static function isPublic(array $property): bool
  {
    return in_array(trim((string) ($property['estado'] ?? '')), ['Publico', 'Público', 'Publicado'], true);
  }

  /** Transacción con candado del destacado (en MySQL, GET_LOCK) para que los cupos no se crucen entre dos solicitudes. */
  private function locked(callable $work): void
  {
    $pdo = $this->db->pdo();
    $mysql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql && (int) $this->db->getVar('SELECT GET_LOCK(?, 10)', [self::LOCK]) !== 1) {
      throw new \RuntimeException('Hay otra solicitud de destacado en curso. Intenta de nuevo en unos segundos.');
    }
    $own = !$pdo->inTransaction();
    try {
      if ($own) {
        $pdo->beginTransaction();
      }
      $work();
      if ($own) {
        $pdo->commit();
      }
    } catch (\Throwable $error) {
      if ($own) {
        $pdo->rollBack();
      }
      throw $error;
    } finally {
      if ($mysql) {
        $this->db->getVar('SELECT RELEASE_LOCK(?)', [self::LOCK]);
      }
    }
  }

  private function history(string $code, string $employeeId, string $employeeName, string $observation, int $now): void
  {
    $date = date('Y-m-d H:i:s', $now);
    $this->db->insert($this->db->table('jet_cct_historial_del_inmueble'), [
      'fecha' => $now,
      'id_inmueble' => $code,
      'id_empleado' => $employeeId,
      'funcionario' => $employeeName,
      'tipo_reporte' => 'Destacado',
      'observacion' => $observation,
      'cct_author_id' => $employeeId,
      'cct_created' => $date,
      'cct_modified' => $date,
    ]);
  }

  /**
   * Un solo correo con los marcados en Notificaciones internas (y, al liberar, quien tenía el cupo si no fue él mismo).
   * Si la cola falla, la acción ya quedó guardada: se registra y no se reporta como error.
   * @param array<string,mixed> $property
   * @param array<string,string> $details
   * @param list<string> $holders id_empleado que reciben siempre
   */
  private function notify(string $event, array $property, string $portals, string $by, array $details, string $actorId, array $holders): void
  {
    if ($this->settings === null) {
      return;
    }
    try {
      $emails = [];
      foreach ($holders as $holder) {
        $email = trim((string) $this->db->getVar('SELECT `correo` FROM `' . $this->db->table('jet_cct_funcionarios') . "` WHERE TRIM(`id_empleado`) = ? AND `activo` = 'Si' LIMIT 1", [$holder]));
        if ($holder !== $actorId && filter_var($email, FILTER_VALIDATE_EMAIL)) {
          $emails[] = $email;
        }
      }
      $emails = array_values(array_unique(array_merge($emails, (new CommercialInternalNotifications($this->db, $this->settings))->emails($event))));
      if ($emails === []) {
        return;
      }
      $code = self::codeOf($property);
      $e = static fn(string $value): string => EmailTemplate::e($value);
      $p = static fn(string $html): string => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
      $place = trim(implode(', ', array_filter([trim((string) ($property['tipo_inmueble'] ?? '')), trim((string) ($property['barrio'] ?? '')), trim((string) ($property['ciudad'] ?? ''))])));
      $requested = $event === self::REQUESTED_EVENT;
      $title = $requested ? 'Solicitud de destacado' : 'Destacado liberado';
      $subject = ($requested ? 'Destacar el inmueble #' : 'Retirar destacado del inmueble #') . $code . ' en ' . $portals;
      $body = $p(($requested ? '<b>' . $e($by) . '</b> pidió destacar el inmueble <b>#' : '<b>' . $e($by) . '</b> liberó el cupo de destacado del inmueble <b>#') . $e($code) . '</b>' . ($place !== '' ? ' (' . $e($place) . ')' : '') . ' en <b>' . $e($portals) . '</b>.');
      foreach ($details as $name => $value) {
        $body .= $p($e($name) . ' <b>' . $e($value) . '</b>');
      }
      $body .= $p($requested ? 'Actívalo en el portal y márcalo como destacado en la administración de destacados del panel de portales.' : 'Retíralo del portal para que el cupo quede libre también allá.');
      $body .= $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
      $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '';
      $buttons = [['url' => self::PORTALS_ADMIN_URL, 'label' => 'Abrir administración de destacados']];
      if ($base !== '') {
        $buttons[] = ['url' => $base . '/?tab=inmuebles&property_subtab=todos&busqueda=' . rawurlencode($code), 'label' => 'Ver el inmueble en el panel'];
      }
      $html = str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render($title, $body . '<div style="text-align:center;">' . EmailTemplate::buttons($buttons) . '</div>'));
      ($this->enqueue)($emails, $subject, $html, ['source_module' => 'inmuebles-destacados', 'provider' => 'email_smtp', 'dedupe_key' => $event . ':' . $code . ':' . md5($portals) . ':' . date('YmdHi')]);
    } catch (\Throwable $error) {
      error_log('[commercial-destacados] ' . $event . ': ' . $error->getMessage());
    }
  }
}
