<?php

namespace SCM\Core;

/**
 * Autenticación basada en sesiones PHP.
 * Autentica contra la tabla wp_jet_cct_funcionarios del sistema.
 */
final class Auth
{
  /** Horas sin usar el panel tras las que se cierra la sesión (8 h, como el panel inmobiliario). */
  public const IDLE_SECONDS = 28800;

  private Database $db;
  private bool $allowLegacyPasswords;

  public function __construct(Database $db, bool $allowLegacyPasswords = false)
  {
    $this->db = $db;
    $this->allowLegacyPasswords = $allowLegacyPasswords;
  }

  /**
   * Intenta autenticar con usuario (user_others_apss) y contraseña (pass_others_apss).
   * Solo funcionarios con activo = 'Si' pueden ingresar.
   */
  public function attempt(string $user, string $pass): bool
  {
    if ($user === '' || $pass === '') {
      return false;
    }

    $table = $this->db->table('jet_cct_funcionarios');
    $row = $this->db->getRow(
      "SELECT `_ID`, `id_empleado`, `nombre`, `rol`, `user_others_apss`, `pass_others_apss`,
              TRIM(COALESCE(`id_cargo`, '')) AS id_cargo
         FROM `{$table}`
        WHERE `user_others_apss` = ?
          AND `activo` = 'Si'
        LIMIT 1",
      [$user]
    );

    if (!is_array($row) || $row === []) {
      return false;
    }

    $storedPass = (string) ($row['pass_others_apss'] ?? '');

    $passwordInfo = password_get_info($storedPass);
    $isHashed = ($passwordInfo['algoName'] ?? 'unknown') !== 'unknown';
    $passwordOk = $isHashed && password_verify($pass, $storedPass);

    if (!$isHashed && $this->allowLegacyPasswords && hash_equals($storedPass, $pass)) {
      $passwordOk = true;
    }

    if (!$passwordOk) {
      return false;
    }

    return $this->establishSession($row, $user);
  }

  /**
   * Inicia sesión para un funcionario activo después de que un mecanismo
   * externo confiable (por ejemplo, un enlace HMAC) validó su identidad.
   */
  public function attemptTrustedUser(string $user): bool
  {
    $user = trim($user);
    if ($user === '') {
      return false;
    }

    $table = $this->db->table('jet_cct_funcionarios');
    $row = $this->db->getRow(
      "SELECT `_ID`, `id_empleado`, `nombre`, `rol`, `user_others_apss`,
              TRIM(COALESCE(`id_cargo`, '')) AS id_cargo
         FROM `{$table}`
        WHERE `user_others_apss` = ?
          AND `activo` = 'Si'
        LIMIT 1",
      [$user]
    );

    return is_array($row) && $row !== [] && $this->establishSession($row, $user);
  }

  /**
   * Inicia la sesión del funcionario activo con ese id_empleado, después de validar un enlace firmado individual
   * (SCM\Support\StaffTaskLink). Copia de Auth::loginByEmployeeId de control-servicios-inmobiliarios.
   */
  public function loginByEmployeeId(string $employeeId): bool
  {
    $employeeId = trim($employeeId);
    if ($employeeId === '' || strlen($employeeId) > 80) {
      return false;
    }

    $table = $this->db->table('jet_cct_funcionarios');
    $row = $this->db->getRow(
      "SELECT `_ID`, `id_empleado`, `nombre`, `rol`, `user_others_apss`,
              TRIM(COALESCE(`id_cargo`, '')) AS id_cargo
         FROM `{$table}`
        WHERE `id_empleado` = ?
          AND `activo` = 'Si'
        LIMIT 1",
      [$employeeId]
    );

    return is_array($row) && $row !== [] && $this->establishSession($row, (string) ($row['user_others_apss'] ?? $employeeId));
  }

  /** @param array<string,mixed> $row */
  private function establishSession(array $row, string $fallbackLogin): bool
  {
    session_regenerate_id(true);
    // Si vuelve a entrar la misma persona, las pestañas que ya tenía abiertas siguen sirviendo; si es otra, sus tokens no.
    if (empty($_SESSION['scm_logged_in']) || trim((string) ($row['id_empleado'] ?? '')) === '' || (string) ($_SESSION['scm_employee_id'] ?? '') !== trim((string) $row['id_empleado'])) {
      unset($_SESSION['scm_csrf'], $_SESSION['scm_csrf_pool']); // El segundo es del panel inmobiliario (misma sesión).
    }
    $_SESSION['scm_logged_in']  = true;
    $_SESSION['scm_last_activity'] = time();
    $_SESSION['scm_user_id']    = (int) ($row['_ID'] ?? 0);
    $_SESSION['scm_employee_id'] = trim((string) ($row['id_empleado'] ?? ''));
    $_SESSION['scm_user']       = trim((string) ($row['nombre'] ?? $fallbackLogin));
    $_SESSION['scm_user_login'] = trim((string) ($row['user_others_apss'] ?? $fallbackLogin));
    $_SESSION['scm_user_rol']   = (string) ($row['rol'] ?? '');
    $_SESSION['scm_user_cargo'] = trim((string) ($row['id_cargo'] ?? ''));

    return $_SESSION['scm_user_id'] > 0;
  }

  public function logout(): void
  {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
      $params = session_get_cookie_params();
      setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'],
      ]);
    }
    session_destroy();
  }

  /**
   * Con la misma regla de inactividad del panel inmobiliario (Auth::isLoggedIn), que comparte esta sesión: si aquí no se
   * anotara la actividad, él la cerraría aunque la persona llevara horas trabajando en este panel.
   */
  public static function isLoggedIn(): bool
  {
    if (empty($_SESSION['scm_logged_in'])) {
      return false;
    }
    $now = time();
    $last = (int) ($_SESSION['scm_last_activity'] ?? $now);
    if ($last > 0 && $now - $last > self::IDLE_SECONDS) {
      foreach (array_keys($_SESSION) as $key) {
        if (str_starts_with((string) $key, 'scm_')) {
          unset($_SESSION[$key]);
        }
      }
      return false;
    }
    $_SESSION['scm_last_activity'] = $now;
    return true;
  }

  /** Devuelve el nombre completo del funcionario autenticado. */
  public static function user(): string
  {
    return (string) ($_SESSION['scm_user'] ?? '');
  }

  /** Devuelve el login (user_others_apss) del funcionario autenticado. */
  public static function userLogin(): string
  {
    return (string) ($_SESSION['scm_user_login'] ?? '');
  }

  /** Devuelve el _ID del funcionario autenticado. */
  public static function userId(): int
  {
    return (int) ($_SESSION['scm_user_id'] ?? 0);
  }

  /** Devuelve el id_empleado del funcionario autenticado. */
  public static function employeeId(): string
  {
    return (string) ($_SESSION['scm_employee_id'] ?? '');
  }

  /** Devuelve el rol del funcionario autenticado. */
  public static function userRol(): string
  {
    return (string) ($_SESSION['scm_user_rol'] ?? '');
  }

  /** Devuelve el id_cargo del funcionario autenticado. */
  public static function userCargo(): string
  {
    return (string) ($_SESSION['scm_user_cargo'] ?? '');
  }

  /** Redirige a login si no está autenticado. */
  public static function requireLogin(string $loginUrl = '/login.php'): void
  {
    if (!static::isLoggedIn()) {
      header('Location: ' . $loginUrl);
      exit;
    }
  }
}
