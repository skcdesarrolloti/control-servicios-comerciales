<?php

namespace SCM\Core;

/**
 * Tokens CSRF simples (reemplaza wp_nonce_field/wp_verify_nonce).
 */
final class Csrf
{
  private string $secret;

  public function __construct(string $secret)
  {
    $this->secret = $secret;
  }

  /**
   * Token CSRF de una acción. Se reutiliza mientras siga en la sesión: si cada carga lo
   * cambiara, abrir el panel en otra pestaña dejaría la primera con "Verificación de seguridad fallida".
   */
  public function token(string $action): string
  {
    $current = $_SESSION['scm_csrf'][$action] ?? null;
    if (is_string($current) && $current !== '') {
      return $current;
    }
    $salt  = bin2hex(random_bytes(8));
    $value = hash_hmac('sha256', $action . '|' . $salt, $this->secret);
    $token = $salt . '|' . $value;

    // Guardarlo en sesión para validación
    $_SESSION['scm_csrf'][$action] = $token;
    return $token;
  }

  /**
   * Verifica un token CSRF.
   *
   * @param bool $singleUse true (defecto) para formularios: invalida el token tras el primer uso.
   *                        false para nonces AJAX: permite múltiples verificaciones con el mismo token.
   */
  public function verify(string $action, string $token, bool $singleUse = true): bool
  {
    // Tras cerrarse la sesión no hay token guardado: cuenta igual como vencido.
    $stored = $_SESSION['scm_csrf'][$action] ?? '';
    $ok     = $token !== '' && is_string($stored) && $stored !== '' && hash_equals($stored, $token);

    if ($ok && $singleUse) {
      unset($_SESSION['scm_csrf'][$action]);
    }

    // Token vencido de una petición del panel: la página lo renueva y la repite (scm-session.js).
    if (!$ok && !$singleUse && !headers_sent()) {
      header('X-SCM-Auth: csrf-expired');
    }

    return $ok;
  }

  /** Renderiza un campo hidden con el token. */
  public function field(string $action): string
  {
    $token = $this->token($action);
    $esc   = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
    $act   = htmlspecialchars($action, ENT_QUOTES, 'UTF-8');
    return "<input type=\"hidden\" name=\"_csrf_token\" value=\"{$esc}\">"
      . "<input type=\"hidden\" name=\"_csrf_action\" value=\"{$act}\">";
  }

  /** Verifica el token del POST actual. */
  public function check(string $action): bool
  {
    $token = (string) ($_POST['_csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return $this->verify($action, $token);
  }
}
