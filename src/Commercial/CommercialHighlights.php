<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\StaffPanelLink;
use SCM\Support\SharedNotificationsBridge;
use SCM\Commercial\Calls\CommercialCallsNotifier;

/**
 * Destacados de inmuebles en portales: cupos del funcionario, solicitar, cancelar, liberar y activar (marcar como
 * destacada una solicitud). Las tablas son las que comparte con portales-sucasa
 * (backend/app/Services/WordPressHighlightService.php, de donde se copió completeRequest); el encargado activa las
 * solicitudes en Inmuebles › Destacados en portales. La cuenta de cupos sigue la misma regla para que ambos digan lo mismo:
 *  - asignados: la columna del portal en wp_jet_cct_funcionarios;
 *  - usados: en los portales con cupos por mes (CommercialHighlightPeriod: Finca Raíz y Ciencuadras), lo que la persona
 *    activó desde la última renovación, aunque ya haya terminado; en los demás (Proppit), sus inmuebles públicos con el
 *    portal activo (quien lo pidió, según la última fila de wp_jet_cct_inmuebles_destacados de ese portal; si no hay, el
 *    consultor/a del inmueble);
 *  - pendientes: sus solicitudes pendientes de ese portal que aún no están activas;
 *  - sin asignar: asignados − usados − pendientes, sin pasar del límite general del portal (Configuración › Inmuebles ›
 *    Cupos de destacados, fila del portal en wp_jet_cct_confi_sistema; 0 = sin límite general).
 */
final class CommercialHighlights
{
  public const REQUESTED_EVENT = 'destacado_solicitado';
  public const RELEASED_EVENT = 'destacado_liberado';
  public const ACTIVATED_EVENT = 'destacado_activado';
  /** WhatsApp de solicitar, liberar y activar (plantillas en docs/plantillas-whatsapp-inmuebles.md). */
  public const TEMPLATE_REQUESTED = 'scm_destacado_solicitado_funcionario_v1';
  public const TEMPLATE_RELEASED = 'scm_destacado_liberado_funcionario_v1';
  public const TEMPLATE_ACTIVATED = 'scm_destacado_activado_funcionario_v1';
  /** Vista que abre el botón de cada WhatsApp (StaffPanelLink, con inicio de sesión). */
  private const BUTTON_DESTINATION = [
    self::REQUESTED_EVENT => 'destacados_pendientes',
    self::RELEASED_EVENT => 'destacados_pendientes',
    self::ACTIVATED_EVENT => 'mis_destacados',
  ];
  /** Panel de portales (portales-sucasa): queda para revisar la actividad de los portales (Promoción › Dashboard portales). */
  public const PORTALS_DASHBOARD_URL = 'https://portal-admin-8xq2.sucasainmobiliaria.com.co/#/dashboard';
  /** Ficha pública del inmueble en la web. */
  public const PUBLIC_PROPERTY_URL = 'https://sucasainmobiliaria.com.co/inmuebles/inmueble-';

  /** Estado de la solicitud que se canceló sola porque el inmueble dejó de estar público (portales-sucasa solo mira 'pendiente'). */
  public const CANCELLED = 'cancelada';
  /** Liberado aquí pero todavía destacado en el portal (cupos a la vez): ocupa el cupo hasta confirmar que se quitó allá. */
  public const TO_REMOVE = 'por_retirar';
  /** Ya se quitó del portal. */
  public const REMOVED = 'retirado';
  /** Días que se espera una solicitud de un inmueble que no está publicado en ese portal antes de cancelarla sola. */
  public const UNPUBLISHED_DAYS = 3;
  /** Estados del inmueble que cuentan como público. */
  private const PUBLIC_STATES = ['Publico', 'Público', 'Publicado'];

  /** Portales con cupos a la vez (no vencen): se pueden comparar con lo que el portal muestra activo. */
  private const COMPARABLE_PORTALS = ['proppit_promocionados'];

  /** Razones que se ofrecen al solicitar (valor guardado => texto). */
  public const REASONS = ['Precio' => 'Precio', 'Ubicacion' => 'Ubicación', 'Fotos' => 'Fotos', 'Oportunidad' => 'Oportunidad', 'Rotacion' => 'Rotación'];

  private const LOCK = 'scm_destacados';

  private Database $db;
  private ?Settings $settings;
  /** @var callable(list<string>,string,string,array<string,mixed>):void */
  private $enqueue;
  /** @var callable(string,string,list<array<string,mixed>>,array<string,mixed>):void */
  private $whatsapp;

  public function __construct(Database $db, ?Settings $settings = null, ?callable $enqueue = null, ?callable $whatsapp = null, private ?int $now = null)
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

  private function now(): int
  {
    return $this->now ?? time();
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
   * @return array<string,array{label:string,assigned:int,used:int,pending:int,available:int,limit:int,portal_in_use:int,portal_free:?int,note:string}>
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
    $free = $this->portalFree();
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
      if (isset($free[$key])) {
        $available = min($available, $free[$key]);
      }
      $out[$key] = ['label' => (string) $portal['label'], 'assigned' => $assigned, 'used' => $used, 'pending' => $pending, 'available' => $available, 'limit' => $limits[$key], 'portal_in_use' => $inUse, 'portal_free' => $free[$key] ?? null, 'note' => CommercialHighlightPeriod::note($key, $this->now())];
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
   * que dos solicitudes a la vez no gasten el mismo último cupo. $note se agrega al historial del inmueble (el agente de
   * destacados deja ahí por qué lo eligió) y sin $notify no se avisa por cada solicitud (el agente manda un resumen).
   * @return array{message:string,request_id:int}
   */
  public function request(string $code, string $portal, string $reason, bool $opportunity, bool $negotiable, string $employeeId, string $employeeName, string $note = '', bool $notify = true): array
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
    $this->locked(function () use ($code, $portal, $reason, $opportunity, $negotiable, $employeeId, $employeeName, $info, $label, $note, &$requestId, &$property): void {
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
      if ($quota['portal_free'] === 0) {
        throw new \InvalidArgumentException($label . ' no tiene cupos libres en el portal. ' . $quota['note']);
      }
      if ($this->toRemove($propCode, $portal) !== null) {
        throw new \InvalidArgumentException('El inmueble se liberó aquí, pero sigue destacado en ' . $label . '. En Por activar › Por retirar se puede dejar destacado o confirmar que ya se quitó.');
      }
      if ($quota['available'] <= 0) {
        throw new \InvalidArgumentException('No tienes cupos sin asignar en ' . $label . '. Tienes ' . $quota['assigned'] . ', usados ' . $quota['used'] . ' y pendientes ' . $quota['pending'] . '.');
      }
      $now = $this->now();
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
      $this->history($propCode, $employeeId, $employeeName, 'Se solicitó destacar el inmueble en ' . $label . '. Razón: ' . self::REASONS[$reason] . '.' . (trim($note) !== '' ? ' ' . trim($note) : ''), $now);
    });

    if (!$notify) {
      return ['message' => 'Solicitud de destacado en ' . $label . ' creada.', 'request_id' => $requestId];
    }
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

  /**
   * Destacar ya: quien activa los destacados (permiso destacados_administrar) lo destaca en el portal y lo deja marcado
   * en un paso, con su propio cupo, sin pasar por Por activar. Es solicitar sin avisos y activar enseguida.
   */
  public function highlightNow(string $code, string $portal, string $reason, bool $opportunity, bool $negotiable, string $employeeId, string $employeeName): string
  {
    $request = $this->request($code, $portal, $reason, $opportunity, $negotiable, $employeeId, $employeeName, 'Lo destacó directamente quien activa los destacados.', false);
    return $this->complete($request['request_id'], $employeeId, $employeeName);
  }

  /**
   * Cancela solas las solicitudes pendientes de inmuebles que dejaron de estar públicos (arrendados, vendidos…): ya no se
   * pueden destacar y le ocupaban el cupo a quien las pidió. Quedan en estado 'cancelada' (no se borran), con su
   * constancia en el historial del inmueble. Con $dryRun solo dice cuáles cancelaría.
   * @return list<array{id:int,codigo:string,portal:string,label:string,estado_inmueble:string,solicitado_por_id:string,solicitado_por_nombre:string}>
   */
  public function cancelNonPublic(bool $dryRun = false): array
  {
    $requests = $this->db->table('skc_destacado_solicitudes');
    $rows = $this->db->getResults("SELECT s.`id`, s.`codigo_inmueble`, s.`portal`, s.`solicitado_por_id`, s.`solicitado_por_nombre`, TRIM(COALESCE(i.`estado`, '')) AS estado_inmueble
        FROM `{$requests}` s LEFT JOIN `" . $this->db->table('jet_cct_inmuebles') . '` i ON ' . self::onePropertySql($this->db->table('jet_cct_inmuebles')) . "
       WHERE s.`estado` = 'pendiente' AND NOT " . self::publicSql() . ' ORDER BY s.`id`');
    return $this->cancelRows($rows, $dryRun);
  }

  /**
   * Cancela solas las solicitudes con más de UNPUBLISHED_DAYS días de inmuebles que no están publicados en ese portal
   * (CommercialPortalListings): no se pueden activar y le ocupaban el cupo a quien las pidió. Si no se sabe si está
   * publicado, no se toca. Mismo resultado que cancelNonPublic.
   * @return list<array{id:int,codigo:string,portal:string,label:string,estado_inmueble:string,solicitado_por_id:string,solicitado_por_nombre:string}>
   */
  public function cancelUnpublished(CommercialPortalListings $listings, bool $dryRun = false): array
  {
    $rows = $this->db->getResults('SELECT s.`id`, s.`codigo_inmueble`, s.`portal`, s.`solicitado_por_id`, s.`solicitado_por_nombre` FROM `' . $this->db->table('skc_destacado_solicitudes') . "` s
       WHERE s.`estado` = 'pendiente' AND s.`requested_at` < ? ORDER BY s.`id`", [date('Y-m-d H:i:s', $this->now() - self::UNPUBLISHED_DAYS * 86400)]);
    $rows = array_values(array_filter($rows, static fn(array $row): bool => $listings->isPublished((string) $row['codigo_inmueble'], (string) $row['portal']) === false));
    return $this->cancelRows(array_map(static fn(array $row): array => $row + ['estado_inmueble' => 'no está publicado en ' . CommercialPortalListings::portalName((string) $row['portal'])], $rows), $dryRun);
  }

  /**
   * @param list<array<string,mixed>> $rows solicitudes pendientes, con el motivo en estado_inmueble
   * @return list<array{id:int,codigo:string,portal:string,label:string,estado_inmueble:string,solicitado_por_id:string,solicitado_por_nombre:string}>
   */
  private function cancelRows(array $rows, bool $dryRun): array
  {
    $requests = $this->db->table('skc_destacado_solicitudes');
    $done = [];
    foreach ($rows as $row) {
      $id = (int) $row['id'];
      $code = (string) ($row['codigo_inmueble'] ?? '');
      $portal = (string) ($row['portal'] ?? '');
      $label = (string) (CommercialPropertiesRepository::PORTALS[$portal]['label'] ?? $portal);
      $state = trim((string) ($row['estado_inmueble'] ?? '')) ?: 'sin registro';
      $requesterId = trim((string) ($row['solicitado_por_id'] ?? ''));
      $requesterName = trim((string) ($row['solicitado_por_nombre'] ?? ''));
      $cancelled = $dryRun;
      $cancel = function () use ($requests, $id, $code, $label, $state, $requesterId, $requesterName, &$cancelled): void {
        $now = $this->now();
        if ($this->db->update($requests, ['estado' => self::CANCELLED, 'completado_por_id' => '', 'completado_por_nombre' => 'Sistema', 'completed_at' => date('Y-m-d H:i:s', $now)], ['id' => $id, 'estado' => 'pendiente']) === 0) {
          return;
        }
        $cancelled = true;
        $property = $this->property($code, true);
        if ($property === null) {
          return;
        }
        if ((int) $this->db->getVar("SELECT COUNT(*) FROM `{$requests}` WHERE `codigo_inmueble` = ? AND `estado` = 'pendiente'", [self::codeOf($property)]) === 0) {
          $this->db->update($this->db->table('jet_cct_inmuebles'), ['marcado_destacado' => 'No'], ['_ID' => (int) $property['_ID']]);
        }
        $this->history(self::codeOf($property), $requesterId, $requesterName, 'Se canceló sola la solicitud de destacado en ' . $label . ' porque el inmueble ' . (str_starts_with($state, 'no está') ? $state : 'pasó a ' . $state) . '. El cupo quedó libre.', $now);
      };
      if (!$dryRun) {
        $this->locked($cancel);
      }
      if ($cancelled) {
        $done[] = ['id' => $id, 'codigo' => $code, 'portal' => $portal, 'label' => $label, 'estado_inmueble' => $state, 'solicitado_por_id' => $requesterId, 'solicitado_por_nombre' => $requesterName];
      }
    }
    return $done;
  }

  /**
   * Une cada solicitud (alias s) con UNA fila de su inmueble (alias i): hay códigos repetidos en wp_jet_cct_inmuebles y
   * con un cruce por código la solicitud contaba dos veces y le quitaba un cupo a quien la pidió.
   */
  public static function onePropertySql(string $table): string
  {
    return 'i.`_ID` = (SELECT MIN(x.`_ID`) FROM `' . $table . '` x WHERE x.`codigo` = s.`codigo_inmueble`)';
  }

  /** Condición SQL "el inmueble está público" (para que las solicitudes de inmuebles que ya no lo están no ocupen cupo). */
  public static function publicSql(string $alias = 'i'): string
  {
    return 'TRIM(COALESCE(' . $alias . ".`estado`, '')) IN ('" . implode("', '", self::PUBLIC_STATES) . "')";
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
   * Libera el destacado del inmueble en un portal o en todos ('todos'). Donde los cupos son a la vez (Proppit) el inmueble queda
   * «por retirar»: allá sigue destacado, así que el cupo vuelve al confirmar que se quitó (confirmRemoved) o de una vez con $removed. Con el permiso, sobre cualquier inmueble (las acciones
   * del inmueble dependen del permiso, no de quién lo tiene). Avisa al encargado para que lo retire del portal.
   */
  public function release(string $code, string $portal, string $employeeId, string $employeeName, bool $removed = false): string
  {
    $employeeId = trim($employeeId);
    $released = [];
    $holders = [];
    $property = [];
    $this->locked(function () use ($code, $portal, $employeeId, $employeeName, $removed, &$released, &$holders, &$property): void {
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
        if (!$removed && in_array($key, self::COMPARABLE_PORTALS, true)) {
          $this->leaveToRemove($property, $propCode, $key, $holder !== '' ? $holder : $employeeId, $employeeName);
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
      $this->history($propCode, $employeeId, $employeeName, 'Se liberó el cupo de destacado de ' . $labels . ($remaining ? '. Los demás portales siguen activos.' : '.') . self::spentNote(array_keys($released), $this->now()), $this->now());
    });
    $labels = implode(', ', array_map(static fn(array $info): string => (string) $info['label'], $released));
    $this->notify(self::RELEASED_EVENT, $property, $labels, $employeeName, [], $employeeId, array_values($holders));
    $this->whatsapp(self::RELEASED_EVENT, self::TEMPLATE_RELEASED, $property, $labels, [date('YmdHi')], $employeeId, $employeeName, array_values($holders), []);
    return 'Destacado de ' . $labels . ' liberado en el inmueble #' . self::codeOf($property) . '.' . self::spentNote(array_keys($released), $this->now())
      . (!$removed && array_intersect(array_keys($released), self::COMPARABLE_PORTALS) !== [] ? ' El cupo de Proppit vuelve cuando se quite allá y se confirme en Por activar › Por retirar.' : '');
  }

  /** @param array<string,mixed> $property */
  private function leaveToRemove(array $property, string $code, string $portal, string $holderId, string $releasedBy): void
  {
    if ($this->toRemove($code, $portal) !== null) {
      return;
    }
    $name = trim((string) $this->db->getVar('SELECT `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [$holderId]));
    $this->db->insert($this->db->table('skc_destacado_solicitudes'), [
      'codigo_inmueble' => $code,
      'inmueble_id' => (int) $property['_ID'],
      'portal' => $portal,
      // Quién lo liberó, para saber a quién preguntarle; el cupo es de solicitado_por.
      'razon' => mb_substr('Lo liberó ' . $releasedBy, 0, 180),
      'oportunidad' => 'No',
      'negociable' => 'No',
      'estado' => self::TO_REMOVE,
      'solicitado_por_id' => $holderId,
      'solicitado_por_nombre' => $name !== '' ? $name : 'Funcionario',
      'quota_consumida' => 'No',
      'requested_at' => date('Y-m-d H:i:s', $this->now()),
    ]);
  }

  /** @return array<string,mixed>|null la fila «por retirar» del inmueble en ese portal */
  private function toRemove(string $code, string $portal): ?array
  {
    return $this->db->getRow('SELECT * FROM `' . $this->db->table('skc_destacado_solicitudes') . '` WHERE `codigo_inmueble` = ? AND `portal` = ? AND `estado` = ? LIMIT 1', [$code, $portal, self::TO_REMOVE]);
  }

  /**
   * Cierra un «por retirar»: ya se quitó en el portal (el cupo vuelve) o, con $keep, se deja destacado con el cupo que tenía.
   * Solo aquí: no cambia nada en el portal.
   */
  public function confirmRemoved(int $id, bool $keep, string $actorId, string $actorName): string
  {
    $table = $this->db->table('skc_destacado_solicitudes');
    $row = $id > 0 ? $this->db->getRow("SELECT * FROM `{$table}` WHERE `id` = ? AND `estado` = ? LIMIT 1", [$id, self::TO_REMOVE]) : null;
    if ($row === null) {
      throw new \InvalidArgumentException('Ese inmueble ya no está por retirar.');
    }
    $code = (string) $row['codigo_inmueble'];
    $label = (string) (CommercialPropertiesRepository::PORTALS[(string) $row['portal']]['label'] ?? $row['portal']);
    if ($keep) {
      // registerActive cierra la fila y respeta de quién era el cupo.
      if ($this->registerActive((string) $row['portal'], [$code], $actorName)['registered'] === []) {
        throw new \InvalidArgumentException('El inmueble no se puede dejar destacado: ya no está público.');
      }
      return 'El inmueble #' . $code . ' sigue destacado en ' . $label . '.';
    }
    $this->locked(function () use ($table, $row, $code, $label, $actorId, $actorName): void {
      $this->closeToRemove($table, (int) $row['id'], self::REMOVED, $actorId, $actorName);
      $this->history($code, $actorId, $actorName, 'Se confirmó que ya no está destacado en ' . $label . ': el cupo vuelve a estar libre.', $this->now());
    });
    return 'El inmueble #' . $code . ' ya no está en ' . $label . ': el cupo quedó libre.';
  }

  private function closeToRemove(string $table, int $id, string $state, string $actorId, string $actorName): void
  {
    $this->db->update($table, ['estado' => $state, 'completado_por_id' => $actorId, 'completado_por_nombre' => $actorName, 'completed_at' => date('Y-m-d H:i:s', $this->now())], ['id' => $id]);
  }

  /** Cuántos siguen ocupando el cupo en el portal aunque aquí ya se liberaron (de una persona o de todas). */
  private function toRemoveCount(string $portal, ?string $employeeId = null): int
  {
    if (!in_array($portal, self::COMPARABLE_PORTALS, true)) {
      return 0;
    }
    $inmuebles = $this->db->table('jet_cct_inmuebles');
    return (int) $this->db->getVar('SELECT COUNT(DISTINCT s.`codigo_inmueble`) FROM `' . $this->db->table('skc_destacado_solicitudes') . "` s LEFT JOIN `{$inmuebles}` i ON " . self::onePropertySql($inmuebles)
      . " WHERE s.`portal` = ? AND s.`estado` = ? AND COALESCE(i.`" . CommercialPropertiesRepository::PORTALS[$portal]['property_column'] . "`, 'No') <> 'Si' AND " . self::publicSql() . ($employeeId !== null ? ' AND TRIM(s.`solicitado_por_id`) = ?' : ''),
      array_merge([$portal, self::TO_REMOVE], $employeeId !== null ? [$employeeId] : []));
  }

  /**
   * Cupos que de verdad quedan en cada portal, según los contratos del panel de portales (portal_contracts, que recalcula lo
   * usado cada hora), menos lo activado y lo pedido después. Sin contrato vigente o sin dato, el portal no sale: no se limita.
   * @return array<string,int>
   */
  public function portalFree(): array
  {
    $free = [];
    try {
      $today = date('Y-m-d', $this->now());
      foreach ($this->db->getResults('SELECT `usage`, `usage_at` FROM `portal_contracts` WHERE `archived_at` IS NULL AND (`starts_on` IS NULL OR `starts_on` <= ?) AND (`ends_on` IS NULL OR `ends_on` >= ?) ORDER BY `starts_on` DESC, `id` DESC', [$today, $today]) as $row) {
        $at = (int) strtotime((string) ($row['usage_at'] ?? '') . ' UTC');
        foreach (json_decode((string) ($row['usage'] ?? ''), true) ?: [] as $item) {
          $portal = (string) ($item['product'] ?? '');
          if (isset($free[$portal]) || !isset(CommercialPropertiesRepository::PORTALS[$portal])) {
            continue;
          }
          if (($item['cycle'] ?? '') === 'simultaneous') {
            $free[$portal] = max(0, (int) ($item['quantity'] ?? 0) - $this->portalInUse($portal));
            continue;
          }
          $start = CommercialHighlightPeriod::start($portal, $this->now());
          // Si el cupo del mes se renovó después del último cálculo, ese dato ya no vale.
          if (!isset($item['remaining']) || $at <= 0 || (($item['cycle'] ?? '') === 'month' && $start !== null && $at < $start)) {
            continue;
          }
          $since = (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('jet_cct_inmuebles_destacados') . '` WHERE `' . CommercialPropertiesRepository::PORTALS[$portal]['history_column'] . "` = 'Si' AND `fecha` > ?", [$at]);
          $free[$portal] = max(0, (int) $item['remaining'] - $since - $this->pendingInPortal($portal));
        }
      }
    } catch (\Throwable) {
      // Sin la tabla de contratos no se limita por esto.
    }
    return $free;
  }

  /** Al liberar un portal con cupos por mes, el cupo ya se gastó: dice cuándo vuelve. @param list<string> $portals */
  private static function spentNote(array $portals, int $now): string
  {
    $spent = [];
    foreach ($portals as $portal) {
      $renewal = CommercialHighlightPeriod::renewal($portal, $now);
      if ($renewal !== null) {
        $spent[] = CommercialPropertiesRepository::PORTALS[$portal]['label'] . ' (' . CommercialHighlightPeriod::day($renewal) . ')';
      }
    }
    return $spent === [] ? '' : ' El cupo ya se gastó al activarlo y vuelve cuando se renueve el plan: ' . implode(', ', $spent) . '.';
  }

  /**
   * Quita la marca de los destacados que ya cumplieron su tiempo en el portal (CommercialHighlightPeriod): allá terminan
   * solos y aquí seguían «activos» y ocupando el cupo. Cuenta desde la última activación registrada del portal; si no
   * hay, desde la fecha de destacado del inmueble; sin ninguna fecha no se toca. Queda en el historial del inmueble con
   * la fecha en que terminó. No avisa: en el portal no hay nada que retirar. Con $dryRun solo dice cuáles.
   * portales-sucasa hace lo mismo cada hora (highlights:expire): el que llega segundo no encuentra nada.
   * @return list<array{codigo:string,portal:string,label:string,hasta:int,estado_inmueble:string}>
   */
  public function expireFinished(bool $dryRun = false): array
  {
    $inmuebles = $this->db->table('jet_cct_inmuebles');
    $history = $this->db->table('jet_cct_inmuebles_destacados');
    $now = $this->now();
    $done = [];
    foreach (CommercialPropertiesRepository::PORTALS as $portal => $info) {
      if (CommercialHighlightPeriod::days($portal) === null) {
        continue;
      }
      $column = $info['property_column'];
      foreach ($this->db->getResults("SELECT `_ID` FROM `{$inmuebles}` WHERE `{$column}` = 'Si' ORDER BY `_ID`") as $row) {
        $ended = null;
        $check = function () use ($row, $portal, $info, $column, $inmuebles, $history, $now, $dryRun, &$ended): void {
          $forUpdate = !$dryRun && $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
          $property = $this->db->getRow("SELECT * FROM `{$inmuebles}` WHERE `_ID` = ? AND `{$column}` = 'Si' LIMIT 1" . $forUpdate, [(int) $row['_ID']]);
          if ($property === null) {
            return;
          }
          $code = self::codeOf($property);
          $last = $this->db->getRow("SELECT `fecha`, `id_empleado`, `empleado` FROM `{$history}` WHERE `id_inmueble` = ? AND `{$info['history_column']}` = 'Si' ORDER BY `_ID` DESC LIMIT 1", [$code]) ?? [];
          $since = (int) ($last['fecha'] ?? 0) ?: (int) ($property['fecha_destacado'] ?? 0);
          $until = $since > 0 ? CommercialHighlightPeriod::expiresAt($portal, $since) : null;
          if ($until === null || $until > $now) {
            return;
          }
          $ended = ['codigo' => $code, 'portal' => $portal, 'label' => (string) $info['label'], 'hasta' => $until, 'estado_inmueble' => trim((string) ($property['estado'] ?? ''))];
          if ($dryRun) {
            return;
          }
          $remaining = array_filter(CommercialPropertiesRepository::PORTALS, static fn(array $other): bool => $other['property_column'] !== $column && CommercialPropertiesRepository::isAffirmative($property[$other['property_column']] ?? '')) !== [];
          $pending = (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('skc_destacado_solicitudes') . "` WHERE `codigo_inmueble` = ? AND `estado` = 'pendiente'", [$code]) > 0;
          $this->db->update($inmuebles, [
            $column => 'No',
            'destacado' => $remaining ? 'Si' : 'No',
            'marcado_destacado' => $pending ? 'Si' : 'No',
            'fecha_destacado' => ($remaining || $pending) ? ($property['fecha_destacado'] ?? null) : null,
          ], ['_ID' => (int) $property['_ID']]);
          $this->history($code, trim((string) ($last['id_empleado'] ?? '')) ?: trim((string) ($property['id_funcionario'] ?? '')), trim((string) ($last['empleado'] ?? '')) ?: trim((string) ($property['funcionario'] ?? '')),
            'Terminó el destacado en ' . $info['label'] . ': dura ' . CommercialHighlightPeriod::duration($portal) . ' y se cumplieron el ' . CommercialHighlightPeriod::day($until) . '.', $until);
        };
        $dryRun ? $check() : $this->locked($check);
        if ($ended !== null) {
          $done[] = $ended;
        }
      }
    }
    return $done;
  }

  /**
   * Marca como destacada una solicitud pendiente, después de que el encargado la activó en el portal (copia de
   * portales-sucasa WordPressHighlightService::completeRequest): consume el cupo de quien la pidió, deja la fila del
   * historial de destacados a su nombre (así el cupo es suyo), marca el portal en el inmueble y avisa al propietario
   * (correo) y a quien la pidió (correo y WhatsApp, siempre), con copia a los marcados de Notificaciones internas.
   */
  public function complete(int $requestId, string $actorId, string $actorName): string
  {
    $actorId = trim($actorId);
    $requests = $this->db->table('skc_destacado_solicitudes');
    $property = [];
    $request = [];
    $label = '';
    $this->locked(function () use ($requests, $requestId, $actorId, $actorName, &$property, &$request, &$label): void {
      $forUpdate = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
      $request = $requestId > 0 ? ($this->db->getRow("SELECT * FROM `{$requests}` WHERE `id` = ? AND `estado` = 'pendiente' LIMIT 1" . $forUpdate, [$requestId]) ?? []) : [];
      if ($request === []) {
        throw new \InvalidArgumentException('La solicitud ya no está pendiente o no existe.');
      }
      $portal = (string) ($request['portal'] ?? '');
      if (!isset(CommercialPropertiesRepository::PORTALS[$portal])) {
        throw new \InvalidArgumentException('La solicitud tiene un portal de destacado que no es válido.');
      }
      $info = CommercialPropertiesRepository::PORTALS[$portal];
      $label = (string) $info['label'];
      $property = $this->property((string) ($request['codigo_inmueble'] ?? ''), true) ?? [];
      if ($property === []) {
        throw new \InvalidArgumentException('No se encontró el inmueble de la solicitud.');
      }
      if (CommercialPropertiesRepository::isAffirmative($property[$info['property_column']] ?? '')) {
        throw new \InvalidArgumentException('El inmueble ya tiene activo ' . $label . '. Actualiza la lista antes de continuar.');
      }
      $requesterId = trim((string) ($request['solicitado_por_id'] ?? ''));
      $requesterName = trim((string) ($request['solicitado_por_nombre'] ?? '')) ?: 'Funcionario';
      $assigned = $requesterId !== '' ? (int) $this->db->getVar("SELECT `{$portal}` FROM `" . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [$requesterId]) : 0;
      $used = $this->usedBy($portal, $requesterId);
      if ($assigned <= 0 || $used >= $assigned) {
        throw new \InvalidArgumentException('No hay cupos libres de ' . $label . ' para ' . $requesterName . '. Asignados: ' . max(0, $assigned) . ', usados: ' . $used . '.');
      }
      $propCode = self::codeOf($property);
      $history = $this->db->table('jet_cct_inmuebles_destacados');
      $times = (int) $this->db->getVar("SELECT MAX(CAST(`veces_destacado` AS UNSIGNED)) FROM `{$history}` WHERE `id_inmueble` = ?", [$propCode]) + 1;
      $now = $this->now();
      $reason = (string) ($request['razon'] ?? '');
      $row = [
        'fecha' => $now,
        'id_inmueble' => $propCode,
        'id_empleado' => $requesterId,
        'empleado' => $requesterName,
        'cct_author_id' => $requesterId,
        'cct_created' => date('Y-m-d H:i:s', $now),
        'observacion_destacado' => self::REASONS[$reason] ?? $reason,
        'veces_destacado' => (string) $times,
        'oportunidad' => (string) ($request['oportunidad'] ?? ''),
        'negociable' => (string) ($request['negociable'] ?? ''),
      ];
      foreach (CommercialPropertiesRepository::PORTALS as $key => $other) {
        $row[$other['history_column']] = $key === $portal ? 'Si' : 'No';
      }
      $this->db->insert($history, $row);
      $this->history($propCode, $requesterId, $requesterName, 'El inmueble quedó destacado en ' . $label . ' para mayor promoción y visibilidad. Lo activó ' . $actorName . '.', $now);
      $this->db->update($requests, ['estado' => 'destacado', 'completado_por_id' => $actorId, 'completado_por_nombre' => $actorName, 'completed_at' => date('Y-m-d H:i:s', $now)], ['id' => (int) $request['id']]);
      $others = (int) $this->db->getVar("SELECT COUNT(*) FROM `{$requests}` WHERE `codigo_inmueble` = ? AND `estado` = 'pendiente'", [$propCode]);
      $this->db->update($this->db->table('jet_cct_inmuebles'), [
        $info['property_column'] => 'Si',
        'destacado' => 'Si',
        'fecha_destacado' => $now,
        'oportunidad' => (string) ($request['oportunidad'] ?? ''),
        'negociable' => (string) ($request['negociable'] ?? ''),
        'marcado_destacado' => $others > 0 ? 'Si' : 'No',
      ], ['_ID' => (int) $property['_ID']]);
    });

    $requesterId = trim((string) ($request['solicitado_por_id'] ?? ''));
    $requesterName = trim((string) ($request['solicitado_por_nombre'] ?? '')) ?: 'Funcionario';
    $this->ownerNotice($property, $requesterName);
    $this->notify(self::ACTIVATED_EVENT, $property, $label, $actorName, ['Lo pidió' => $requesterName], $actorId, $requesterId !== '' ? [$requesterId] : []);
    $this->whatsapp(self::ACTIVATED_EVENT, self::TEMPLATE_ACTIVATED, $property, $label, [(string) $requestId], $actorId, $actorName, $requesterId !== '' ? [$requesterId] : [], []);
    return 'El inmueble #' . self::codeOf($property) . ' quedó destacado en ' . $label . ' con el cupo de ' . $requesterName . '.';
  }

  /**
   * Compara lo destacado aquí con los códigos que el portal muestra activos. Solo para portales con cupos a la vez (Proppit):
   * en los demás el destacado termina solo y cada registro gastaría un cupo del mes.
   * @param list<string> $codes
   * @return array{label:string,in_portal:int,matching:int,missing:list<string>,pending:list<string>,extra:list<string>,unknown:list<string>}
   */
  public function compareWithPortal(string $portal, array $codes): array
  {
    [$info, $codes] = self::portalCodes($portal, $codes);
    $inmuebles = $this->db->table('jet_cct_inmuebles');
    $public = $active = $pending = [];
    foreach ($this->db->getResults("SELECT TRIM(`codigo`) AS codigo, `{$info['property_column']}` AS activo FROM `{$inmuebles}` WHERE TRIM(`estado`) IN (" . implode(',', array_fill(0, count(self::PUBLIC_STATES), '?')) . ')', self::PUBLIC_STATES) as $row) {
      $public[(string) $row['codigo']] = true;
      if (CommercialPropertiesRepository::isAffirmative($row['activo'] ?? '')) {
        $active[(string) $row['codigo']] = true;
      }
    }
    foreach ($this->db->getCol('SELECT `codigo_inmueble` FROM `' . $this->db->table('skc_destacado_solicitudes') . "` WHERE `portal` = ? AND `estado` = 'pendiente'", [$portal]) as $code) {
      $pending[trim((string) $code)] = true;
    }
    $out = ['label' => (string) $info['label'], 'in_portal' => count($codes), 'matching' => 0, 'missing' => [], 'pending' => [], 'extra' => [], 'unknown' => []];
    foreach ($codes as $code) {
      if (isset($active[$code])) {
        $out['matching']++;
      } else {
        $out[!isset($public[$code]) ? 'unknown' : (isset($pending[$code]) ? 'pending' : 'missing')][] = $code;
      }
    }
    $out['extra'] = array_values(array_map('strval', array_keys(array_diff_key($active, array_fill_keys($codes, true)))));
    return $out;
  }

  /**
   * Registra destacados que alguien activó directamente en el portal, sin solicitud: quedan con el cupo de su consultor/a
   * (aunque se pase de los asignados: ya están en uso) y con constancia en el historial. No avisa a nadie. Lo que tiene una
   * solicitud pendiente se marca en Por activar, para que se le avise a quien la pidió.
   * @param list<string> $codes
   * @return array{registered:list<string>,skipped:list<string>}
   */
  public function registerActive(string $portal, array $codes, string $actorName): array
  {
    [$info] = self::portalCodes($portal, $codes);
    $label = (string) $info['label'];
    $result = ['registered' => [], 'skipped' => []];
    $this->locked(function () use ($portal, $codes, $actorName, $info, $label, &$result): void {
      $compared = $this->compareWithPortal($portal, $codes);
      $result['skipped'] = array_merge($compared['pending'], $compared['unknown']);
      $history = $this->db->table('jet_cct_inmuebles_destacados');
      $now = $this->now();
      foreach ($compared['missing'] as $code) {
        $property = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE TRIM(`codigo`) = ? AND TRIM(`estado`) IN (' . implode(',', array_fill(0, count(self::PUBLIC_STATES), '?')) . ') LIMIT 1', array_merge([$code], self::PUBLIC_STATES));
        if ($property === null) {
          $result['skipped'][] = $code;
          continue;
        }
        $leaving = $this->toRemove($code, $portal);
        $holderId = trim((string) ($leaving['solicitado_por_id'] ?? '')) ?: trim((string) ($property['id_funcionario'] ?? ''));
        $holderName = trim((string) ($leaving['solicitado_por_nombre'] ?? '')) ?: trim((string) ($property['funcionario'] ?? ''));
        if ($leaving !== null) {
          $this->closeToRemove($this->db->table('skc_destacado_solicitudes'), (int) $leaving['id'], self::CANCELLED, '', $actorName);
        }
        $row = [
          'fecha' => $now,
          'id_inmueble' => $code,
          'id_empleado' => $holderId,
          'empleado' => $holderName,
          'cct_author_id' => $holderId,
          'cct_created' => date('Y-m-d H:i:s', $now),
          'observacion_destacado' => 'Ya estaba activo en el portal',
          'veces_destacado' => (string) ((int) $this->db->getVar("SELECT MAX(CAST(`veces_destacado` AS UNSIGNED)) FROM `{$history}` WHERE `id_inmueble` = ?", [$code]) + 1),
          'oportunidad' => (string) ($property['oportunidad'] ?? ''),
          'negociable' => (string) ($property['negociable'] ?? ''),
        ];
        foreach (CommercialPropertiesRepository::PORTALS as $key => $other) {
          $row[$other['history_column']] = $key === $portal ? 'Si' : 'No';
        }
        $this->db->insert($history, $row);
        $this->history($code, $holderId, $holderName, 'Se registró el destacado en ' . $label . ': ya estaba activo en el portal sin solicitud. Lo registró ' . $actorName . '.', $now);
        $this->db->update($this->db->table('jet_cct_inmuebles'), [$info['property_column'] => 'Si', 'destacado' => 'Si', 'fecha_destacado' => $now], ['_ID' => (int) $property['_ID']]);
        $result['registered'][] = $code;
      }
    });
    return $result;
  }

  /** El portal, si se puede comparar, y los códigos limpios y sin repetir. @param array<mixed> $codes @return array{0:array<string,mixed>,1:list<string>} */
  private static function portalCodes(string $portal, array $codes): array
  {
    if (!in_array($portal, self::COMPARABLE_PORTALS, true)) {
      throw new \InvalidArgumentException('Ese portal no se puede comparar: sus destacados terminan solos.');
    }
    $clean = [];
    foreach ($codes as $code) {
      if (is_scalar($code) && preg_match('/^\d{1,9}$/', trim((string) $code)) === 1) {
        $clean[trim((string) $code)] = true;
      }
    }
    if ($clean === []) {
      throw new \InvalidArgumentException('Pega los códigos de los inmuebles que el portal muestra destacados.');
    }
    if (count($clean) > 1000) {
      throw new \InvalidArgumentException('Son demasiados códigos: máximo 1.000.');
    }
    return [CommercialPropertiesRepository::PORTALS[$portal], array_map('strval', array_keys($clean))];
  }

  /** Correo al propietario: su inmueble quedó destacado, con el botón a su ficha en la web. @param array<string,mixed> $property */
  private function ownerNotice(array $property, string $consultant): void
  {
    if ($this->settings === null) {
      return;
    }
    try {
      $ownerId = trim((string) ($property['id_propietario'] ?? ''));
      $owner = $ownerId !== '' ? ($this->db->getRow('SELECT `nombre`, `correo` FROM `' . $this->db->table('jet_cct_propietarios') . '` WHERE `id_propietario` = ? LIMIT 1', [$ownerId]) ?? []) : [];
      $email = trim((string) ($owner['correo'] ?? ''));
      if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return;
      }
      $code = self::codeOf($property);
      $name = trim((string) ($property['propietario'] ?? '')) ?: (trim((string) ($owner['nombre'] ?? '')) ?: 'propietario/a');
      $e = static fn(string $value): string => EmailTemplate::e($value);
      $p = static fn(string $html): string => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
      $body = $p('Apreciado/a <b>' . $e($name) . '</b>,')
        . $p('Su inmueble <b>#' . $e($code) . '</b> quedó destacado en nuestros portales para lograr mayor visibilidad.')
        . $p('Su consultor/a asignado es <b>' . $e($consultant) . '</b>.')
        . $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
      $html = str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render('Su inmueble está destacado', $body . '<div style="text-align:center;">' . EmailTemplate::buttons([['url' => self::PUBLIC_PROPERTY_URL . rawurlencode($code), 'label' => 'Ver el inmueble']]) . '</div>'));
      ($this->enqueue)([$email], 'Su inmueble #' . $code . ' está destacado', $html, ['source_module' => 'inmuebles-destacados', 'provider' => 'email_smtp', 'dedupe_key' => 'destacado_propietario:' . $code . ':' . date('YmdHi')]);
    } catch (\Throwable $error) {
      error_log('[commercial-destacados] propietario: ' . $error->getMessage());
    }
  }

  /**
   * WhatsApp a los marcados del aviso en Notificaciones internas (si sus copias van por WhatsApp; de entrada sí) y, al
   * liberar, a quien tenía el cupo, que lo recibe siempre. Lleva el contacto de quien hizo la acción en una sola variable
   * y el botón con su enlace firmado (inicia su sesión y abre la vista). Nadie recibe el WhatsApp de lo que hizo él mismo.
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
        // Botón dinámico: en Meta la URL fija termina en index.php?ir={{1}} y aquí va el enlace firmado de la persona, que
        // inicia su sesión y abre la vista (StaffPanelLink).
        $components = [
          ['type' => 'body', 'parameters' => array_map(static fn(string $value): array => ['type' => 'text', 'text' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, 180) ?: '-'], $values)],
          ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => StaffPanelLink::reference(self::BUTTON_DESTINATION[$event], $person['id'])]]],
        ];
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
    $start = CommercialHighlightPeriod::start($portal, $this->now());
    if ($start !== null) {
      return (int) $this->db->getVar("SELECT COUNT(*) FROM `{$history}` WHERE `{$info['history_column']}` = 'Si' AND `fecha` >= ? AND TRIM(`id_empleado`) = ?", [$start, $employeeId]);
    }
    try {
      return (int) $this->db->getVar(
        'SELECT COUNT(DISTINCT i.`codigo`) FROM `' . $this->db->table('jet_cct_inmuebles') . "` i
           LEFT JOIN (SELECT `id_inmueble`, MAX(`_ID`) AS latest_id FROM `{$history}` WHERE `{$info['history_column']}` = 'Si' GROUP BY `id_inmueble`) m ON m.`id_inmueble` = i.`codigo`
           LEFT JOIN `{$history}` d ON d.`_ID` = m.latest_id
          WHERE TRIM(i.`estado`) = 'Publico' AND i.`{$info['property_column']}` = 'Si'
            AND COALESCE(NULLIF(TRIM(d.`id_empleado`), ''), NULLIF(TRIM(i.`id_funcionario`), '')) = ?",
        [$employeeId]
      ) + $this->toRemoveCount($portal, $employeeId);
    } catch (\Throwable) {
      // Sin la tabla del historial de destacados, el cupo es del consultor/a del inmueble.
      return (int) $this->db->getVar('SELECT COUNT(DISTINCT `codigo`) FROM `' . $this->db->table('jet_cct_inmuebles') . "` WHERE TRIM(`estado`) = 'Publico' AND `{$info['property_column']}` = 'Si' AND TRIM(`id_funcionario`) = ?", [$employeeId]);
    }
  }

  /** Pendientes de la persona en el portal; las de inmuebles que ya no están públicos no ocupan cupo. */
  private function pendingBy(string $portal, string $employeeId): int
  {
    $column = CommercialPropertiesRepository::PORTALS[$portal]['property_column'];
    return (int) $this->db->getVar(
      'SELECT COUNT(*) FROM `' . $this->db->table('skc_destacado_solicitudes') . '` s
         LEFT JOIN `' . $this->db->table('jet_cct_inmuebles') . '` i ON ' . self::onePropertySql($this->db->table('jet_cct_inmuebles')) . "
        WHERE s.`solicitado_por_id` = ? AND s.`portal` = ? AND s.`estado` = 'pendiente' AND COALESCE(i.`{$column}`, 'No') <> 'Si' AND " . self::publicSql(),
      [$employeeId, $portal]
    );
  }

  /** Cupos del portal en uso por todo el equipo: lo activado en el mes del plan (o los inmuebles públicos destacados, si los cupos son a la vez) y las solicitudes pendientes. */
  private function portalInUse(string $portal): int
  {
    $column = CommercialPropertiesRepository::PORTALS[$portal]['property_column'];
    $inmuebles = $this->db->table('jet_cct_inmuebles');
    $start = CommercialHighlightPeriod::start($portal, $this->now());
    $active = $start !== null
      ? (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('jet_cct_inmuebles_destacados') . '` WHERE `' . CommercialPropertiesRepository::PORTALS[$portal]['history_column'] . "` = 'Si' AND `fecha` >= ?", [$start])
      : (int) $this->db->getVar("SELECT COUNT(DISTINCT `codigo`) FROM `{$inmuebles}` WHERE TRIM(`estado`) = 'Publico' AND `{$column}` = 'Si'");
    return $active + $this->toRemoveCount($portal) + $this->pendingInPortal($portal);
  }

  /** Solicitudes de todo el equipo por activar en el portal. */
  private function pendingInPortal(string $portal): int
  {
    $column = CommercialPropertiesRepository::PORTALS[$portal]['property_column'];
    $inmuebles = $this->db->table('jet_cct_inmuebles');
    return (int) $this->db->getVar(
      'SELECT COUNT(*) FROM `' . $this->db->table('skc_destacado_solicitudes') . "` s LEFT JOIN `{$inmuebles}` i ON " . self::onePropertySql($inmuebles) . "
        WHERE s.`portal` = ? AND s.`estado` = 'pendiente' AND COALESCE(i.`{$column}`, 'No') <> 'Si' AND " . self::publicSql(),
      [$portal]
    );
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
    return in_array(trim((string) ($property['estado'] ?? '')), self::PUBLIC_STATES, true);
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
      $what = [
        self::REQUESTED_EVENT => ['Solicitud de destacado', 'Destacar el inmueble #', ' pidió destacar el inmueble ', 'Actívalo en el portal y márcalo como destacado en Inmuebles › Destacados en portales.', 'pendientes'],
        self::RELEASED_EVENT => ['Destacado liberado', 'Retirar destacado del inmueble #', ' liberó el cupo de destacado del inmueble ', 'Retíralo también del portal. En Proppit el cupo vuelve cuando lo quites allá y lo confirmes en Por activar › Por retirar; en Finca Raíz y Ciencuadras ya se gastó al activarlo y vuelve cuando se renueve el plan.', 'pendientes'],
        self::ACTIVATED_EVENT => ['Destacado activado', 'Inmueble destacado: #', ' activó el destacado del inmueble ', 'Ya cuenta como uno de los cupos de quien lo pidió. En Finca Raíz y Ciencuadras termina solo al cumplir su tiempo; en Proppit sigue hasta que se libere desde la tarjeta del inmueble.', 'activos'],
      ][$event];
      [$title, $subjectStart, $verb, $next, $tab] = $what;
      $subject = $subjectStart . $code . ' en ' . $portals;
      $body = $p('<b>' . $e($by) . '</b>' . $e($verb) . '<b>#' . $e($code) . '</b>' . ($place !== '' ? ' (' . $e($place) . ')' : '') . ' en <b>' . $e($portals) . '</b>.');
      foreach ($details as $name => $value) {
        $body .= $p($e($name) . ' <b>' . $e($value) . '</b>');
      }
      $body .= $p($e($next));
      $body .= $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
      $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '';
      $buttons = [];
      if ($base !== '') {
        // La administración de destacados vive en el panel (Inmuebles › Destacados en portales).
        $buttons[] = ['url' => $base . '/index.php?tab=destacados_portales&dp_tab=' . $tab, 'label' => 'Abrir destacados en portales'];
        $buttons[] = ['url' => $base . '/index.php?tab=inmuebles&property_subtab=todos&busqueda=' . rawurlencode($code), 'label' => 'Ver el inmueble en el panel'];
      }
      $html = str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render($title, $body . ($buttons !== [] ? '<div style="text-align:center;">' . EmailTemplate::buttons($buttons) . '</div>' : '')));
      ($this->enqueue)($emails, $subject, $html, ['source_module' => 'inmuebles-destacados', 'provider' => 'email_smtp', 'dedupe_key' => $event . ':' . $code . ':' . md5($portals) . ':' . date('YmdHi')]);
    } catch (\Throwable $error) {
      error_log('[commercial-destacados] ' . $event . ': ' . $error->getMessage());
    }
  }
}
