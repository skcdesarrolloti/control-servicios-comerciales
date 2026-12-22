<?php

declare(strict_types=1);

namespace SCM\Support;

use SCM\Core\Auth;

/**
 * Enlace individual firmado a una vista del panel (no a una tarea) para los WhatsApp internos: index.php?ir=REF inicia la
 * sesión del funcionario y abre la vista, como StaffTaskLink con las tareas y PublicMandateAccess::staffLink con los
 * mandatos. Solo en mensajes a una persona, nunca en correos con copias.
 *
 * El destino va por nombre (DESTINATIONS), nunca una dirección: el enlace no puede llevar a otro lado. Con sesión abre la
 * vista; si el enlace venció o no es válido, pasa por el login y vuelve a la vista. Los permisos del cargo siguen mandando.
 */
final class StaffPanelLink
{
  /** @var array<string,array<string,string>> */
  public const DESTINATIONS = [
    'destacados_pendientes' => ['tab' => 'destacados_portales', 'dp_tab' => 'pendientes'],
    'destacados_activos' => ['tab' => 'destacados_portales', 'dp_tab' => 'activos'],
    'destacados_historial' => ['tab' => 'destacados_portales', 'dp_tab' => 'historial'],
    'mis_destacados' => ['tab' => 'inmuebles', 'property_subtab' => 'mis_inmuebles', 'destacado' => 'destacados'],
    // Lo que pidió el agente de destacados con los cupos de la persona (Inmuebles › Mis solicitudes de destacado).
    'destacados_mis_solicitudes' => ['tab' => 'inmuebles', 'property_subtab' => 'mis_solicitudes'],
    self::QUOTES_TO_AUTHORIZE => ['tab' => 'cotizaciones', 'ca_estado' => 'pendiente'],
    self::BILLING_COMMERCIAL => ['tab' => 'cuentas_cobro'],
    self::BILLING_SIGNS => ['tab' => 'reportes_avisos', 'rc_estado' => 'cuentas_avisos'],
    self::PRICE_REVIEWS => ['tab' => 'inmuebles', 'property_subtab' => 'precios_atipicos'],
    self::PROPERTY_TO_UPDATE => ['tab' => 'inmuebles', 'property_subtab' => 'mis_inmuebles'],
  ];
  /** Cotizaciones con menos de 3 inmuebles que esperan la autorización de gerencia. */
  public const QUOTES_TO_AUTHORIZE = 'cotizaciones_por_autorizar';
  /** Cuenta de cobro de reportes comerciales (Reportes › Cuentas de cobro) y de reportes de avisos (Reportes de avisos › Cuentas de cobro). */
  public const BILLING_COMMERCIAL = 'cuentas_cobro_comerciales';
  public const BILLING_SIGNS = 'cuentas_cobro_avisos';
  /** Inmuebles › Precios atípicos: revisiones del valor por m² que no dejaron publicar un inmueble (CommercialPriceReview). */
  public const PRICE_REVIEWS = 'precios_atipicos';
  /** Mis inmuebles con el inmueble buscado por su código: una muestra del precio por m² que gerencia envió a actualizar. */
  public const PROPERTY_TO_UPDATE = 'inmueble_actualizar';
  /**
   * Destinos que abren un registro puntual: el número va en el enlace (destino-número, firmado con él) y llega a la vista
   * en este parámetro. Así el aviso de una solicitud abre esa solicitud y no solo la lista.
   */
  public const RECORD_PARAMS = [self::QUOTES_TO_AUTHORIZE => 'ca_id', self::BILLING_COMMERCIAL => 'rc_cuenta', self::BILLING_SIGNS => 'rc_cuenta', self::PRICE_REVIEWS => 'pa_id', self::PROPERTY_TO_UPDATE => 'busqueda'];
  private const EMPLOYEE = '[0-9A-Za-z_-]{1,40}';

  /** Lo que va en el {{1}} del botón dinámico (destino[-número].vence.id_empleado.firma). */
  public static function reference(string $destination, string $employeeId, ?int $expires = null, int $record = 0): string
  {
    $employeeId = trim($employeeId);
    if (!isset(self::DESTINATIONS[$destination]) || preg_match('/^' . self::EMPLOYEE . '$/D', $employeeId) !== 1 || ($record > 0 && !isset(self::RECORD_PARAMS[$destination]))) {
      throw new \InvalidArgumentException('Destino o funcionario inválido.');
    }
    $expires ??= time() + StaffTaskLink::TTL;
    $target = $destination . ($record > 0 ? '-' . $record : '');
    return $target . '.' . $expires . '.' . $employeeId . '.' . self::signature($target, $expires, $employeeId);
  }

  public static function url(string $destination, string $employeeId, int $record = 0): string
  {
    return self::base() . '/index.php?ir=' . self::reference($destination, $employeeId, null, $record);
  }

  /** Vista del panel sin firma (correos con copias); con $record, abre ese registro. */
  public static function openUrl(string $destination, int $record = 0): string
  {
    $query = self::DESTINATIONS[$destination] ?? [];
    if ($record > 0 && isset(self::RECORD_PARAMS[$destination])) {
      $query[self::RECORD_PARAMS[$destination]] = (string) $record;
    }
    return self::base() . '/index.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
  }

  /** @return array{destination:string,employee:string,record?:int}|null record solo si el enlace abre un registro. */
  public static function verify(string $reference): ?array
  {
    $parts = self::parse($reference);
    if ($parts === null || $parts['expires'] <= time() || !hash_equals(self::signature(self::target($parts), $parts['expires'], $parts['employee']), $parts['signature'])) {
      return null;
    }
    return ['destination' => $parts['destination'], 'employee' => $parts['employee']] + ($parts['record'] > 0 ? ['record' => $parts['record']] : []);
  }

  /** @param array{destination:string,record:int} $parts */
  private static function target(array $parts): string
  {
    return $parts['destination'] . ($parts['record'] > 0 ? '-' . $parts['record'] : '');
  }

  /**
   * A dónde mandar a quien abre ?ir=REF, o null si la dirección no lo trae.
   * @param array<string,mixed> $query
   */
  public static function redirectFor(Auth $auth, array $query): ?string
  {
    $parts = self::parse(is_string($query['ir'] ?? null) ? trim($query['ir']) : '');
    if ($parts === null) {
      return null;
    }
    $open = self::openUrl($parts['destination'], $parts['record']);
    if (Auth::isLoggedIn()) {
      return $open;
    }
    $link = self::verify((string) $query['ir']);
    if ($link !== null && $auth->loginByEmployeeId($link['employee'])) {
      return $open;
    }
    $reason = $parts['expires'] <= time() ? 'vencido' : ($link === null ? 'firma' : 'funcionario');
    error_log(sprintf('[staff-panel-link] %s, funcionario %s: no se inició sesión (%s)', $parts['destination'], $parts['employee'], $reason));
    $query = self::DESTINATIONS[$parts['destination']];
    if ($parts['record'] > 0) {
      $query[self::RECORD_PARAMS[$parts['destination']]] = (string) $parts['record'];
    }
    return StaffTaskLink::loginUrl($query);
  }

  /** @return array{destination:string,record:int,expires:int,employee:string,signature:string}|null */
  private static function parse(string $reference): ?array
  {
    if (preg_match('/^([a-z_]{1,40})(?:-([1-9][0-9]{0,11}))?\.([0-9]{10})\.(' . self::EMPLOYEE . ')\.([a-f0-9]{64})$/D', $reference, $parts) !== 1 || !isset(self::DESTINATIONS[$parts[1]])) {
      return null;
    }
    $record = (int) $parts[2];
    if ($record > 0 && !isset(self::RECORD_PARAMS[$parts[1]])) {
      return null;
    }
    return ['destination' => $parts[1], 'record' => $record, 'expires' => (int) $parts[3], 'employee' => $parts[4], 'signature' => $parts[5]];
  }

  private static function base(): string
  {
    return rtrim(defined('SCM_BASE_URL') ? (string) SCM_BASE_URL : '', '/');
  }

  private static function signature(string $destination, int $expires, string $employeeId): string
  {
    return hash_hmac('sha256', 'commercial_panel_login_v1|' . $destination . '|' . $expires . '|' . $employeeId, (string) SCM_APP_SECRET);
  }
}
