<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * Enlaces a un caso del panel inmobiliario (control-servicios-inmobiliarios) para los casos que este panel crea pero
 * gestiona el inmobiliario, como el caso de entrega de un estudio aprobado. Es el espejo de
 * control-servicios-inmobiliarios/src/Support/CommercialTaskLink.php (sus enlaces a nuestras tareas).
 *
 * Las firmas son copia de las del panel inmobiliario y deben quedar iguales:
 * - panelUrl: control-servicios-inmobiliarios src/Support/CaseLink.php (`?scm_case=<id>`), sin iniciar sesión: correos con copias.
 * - staffReference/staffUrl: control-servicios-inmobiliarios src/Support/PublicCaseAccess.php::staffReference
 *   (`public_case_login_v1|id|expira|funcionario|id_empleado`): inicia la sesión del funcionario y abre el caso. Solo en
 *   mensajes a una persona (su WhatsApp). La referencia sola va en el botón de `scm_caso_asignado_v1`, que ya tiene fijo
 *   `.../control-servicios-inmobiliarios/public/?scm_case=`.
 * Se firman con INMOBILIARIO_APP_SECRET o, si no se configura, con APP_SECRET: los dos paneles deben usar el mismo valor.
 */
final class ServicesCaseLink
{
  public const DEFAULT_BASE = 'https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public';
  private const TTL = 30 * 86400;
  private const EMPLOYEE = '/^[0-9A-Za-z_-]{1,40}$/D';

  public static function base(): string
  {
    $base = defined('SCM_SERVICES_URL') ? trim((string) constant('SCM_SERVICES_URL')) : '';
    return rtrim($base !== '' ? $base : self::DEFAULT_BASE, '/');
  }

  /** Abre el caso en el panel inmobiliario; sin sesión pasa por su login y vuelve al caso. */
  public static function panelUrl(int $id): string
  {
    return self::base() . '/?scm_case=' . max(1, $id);
  }

  /** Referencia firmada del funcionario; sin id_empleado válido, solo el número del caso (abre con su login). */
  public static function staffReference(int $id, string $employeeId, ?int $expires = null): string
  {
    if ($id < 1) {
      throw new \InvalidArgumentException('Caso inválido.');
    }
    $employeeId = trim($employeeId);
    if (preg_match(self::EMPLOYEE, $employeeId) !== 1) {
      return (string) $id;
    }
    $expires ??= time() + self::TTL;
    $signature = hash_hmac('sha256', 'public_case_login_v1|' . $id . '|' . $expires . '|funcionario|' . $employeeId, self::secret());
    return $id . '.' . $expires . '.funcionario.' . $employeeId . '.' . $signature;
  }

  /** Enlace individual del funcionario: inicia su sesión en el panel inmobiliario y abre el caso. */
  public static function staffUrl(int $id, string $employeeId): string
  {
    return self::base() . '/?scm_case=' . self::staffReference($id, $employeeId);
  }

  private static function secret(): string
  {
    $secret = defined('SCM_SERVICES_SECRET') ? (string) constant('SCM_SERVICES_SECRET') : '';
    return $secret !== '' ? $secret : (string) SCM_APP_SECRET;
  }
}
