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
    self::QUOTES_TO_AUTHORIZE => ['tab' => 'cotizaciones', 'ca_estado' => 'pendiente'],
  ];
  /** Cotizaciones con menos de 3 inmuebles que esperan la autorización de gerencia. */
  public const QUOTES_TO_AUTHORIZE = 'cotizaciones_por_autorizar';
  private const EMPLOYEE = '[0-9A-Za-z_-]{1,40}';

  /** Lo que va en el {{1}} del botón dinámico (destino.vence.id_empleado.firma). */
  public static function reference(string $destination, string $employeeId, ?int $expires = null): string
  {
    $employeeId = trim($employeeId);
    if (!isset(self::DESTINATIONS[$destination]) || preg_match('/^' . self::EMPLOYEE . '$/D', $employeeId) !== 1) {
      throw new \InvalidArgumentException('Destino o funcionario inválido.');
    }
    $expires ??= time() + StaffTaskLink::TTL;
    return $destination . '.' . $expires . '.' . $employeeId . '.' . self::signature($destination, $expires, $employeeId);
  }

  public static function url(string $destination, string $employeeId): string
  {
    return self::base() . '/index.php?ir=' . self::reference($destination, $employeeId);
  }

  /** Vista del panel sin firma (correos con copias). */
  public static function openUrl(string $destination): string
  {
    return self::base() . '/index.php?' . http_build_query(self::DESTINATIONS[$destination] ?? [], '', '&', PHP_QUERY_RFC3986);
  }

  /** @return array{destination:string,employee:string}|null */
  public static function verify(string $reference): ?array
  {
    $parts = self::parse($reference);
    if ($parts === null || $parts['expires'] <= time() || !hash_equals(self::signature($parts['destination'], $parts['expires'], $parts['employee']), $parts['signature'])) {
      return null;
    }
    return ['destination' => $parts['destination'], 'employee' => $parts['employee']];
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
    $open = self::openUrl($parts['destination']);
    if (Auth::isLoggedIn()) {
      return $open;
    }
    $link = self::verify((string) $query['ir']);
    if ($link !== null && $auth->loginByEmployeeId($link['employee'])) {
      return $open;
    }
    $reason = $parts['expires'] <= time() ? 'vencido' : ($link === null ? 'firma' : 'funcionario');
    error_log(sprintf('[staff-panel-link] %s, funcionario %s: no se inició sesión (%s)', $parts['destination'], $parts['employee'], $reason));
    return StaffTaskLink::loginUrl(self::DESTINATIONS[$parts['destination']]);
  }

  /** @return array{destination:string,expires:int,employee:string,signature:string}|null */
  private static function parse(string $reference): ?array
  {
    if (preg_match('/^([a-z_]{1,40})\.([0-9]{10})\.(' . self::EMPLOYEE . ')\.([a-f0-9]{64})$/D', $reference, $parts) !== 1 || !isset(self::DESTINATIONS[$parts[1]])) {
      return null;
    }
    return ['destination' => $parts[1], 'expires' => (int) $parts[2], 'employee' => $parts[3], 'signature' => $parts[4]];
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
