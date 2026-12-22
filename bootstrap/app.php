<?php

declare(strict_types=1);

define('SCM_ROOT', dirname(__DIR__));
define('SCM_PUBLIC_PATH', SCM_ROOT . '/public');
define('SCM_STORAGE_PATH', SCM_ROOT . '/storage');
define('SCM_RESOURCES_PATH', SCM_ROOT . '/resources');
define('SCM_BASE_PATH', SCM_PUBLIC_PATH);
define('SCM_VERSION', '1.1.37');

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

$logsDir = SCM_STORAGE_PATH . '/logs';
if ((is_dir($logsDir) || @mkdir($logsDir, 0750, true)) && is_writable($logsDir)) {
  ini_set('error_log', $logsDir . '/php-error.log');
}

set_exception_handler(static function (\Throwable $exception): never {
  error_log(sprintf(
    '[uncaught] %s in %s:%d',
    $exception->getMessage(),
    $exception->getFile(),
    $exception->getLine()
  ));

  if (!headers_sent()) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
  }

  echo 'No fue posible iniciar la aplicación.';
  exit(1);
});

$composerAutoload = SCM_ROOT . '/vendor/autoload.php';
if (is_readable($composerAutoload)) {
  require_once $composerAutoload;
} else {
  require_once SCM_ROOT . '/src/Core/Autoloader.php';
  \SCM\Core\Autoloader::register(SCM_ROOT . '/src');
}

\SCM\Core\EnvironmentLoader::load(SCM_ROOT . '/.env');

$configFile = SCM_ROOT . '/config/app.php';
if (!is_readable($configFile)) {
  http_response_code(500);
  exit('La configuración de la aplicación no está disponible.');
}

/** @var array<string,mixed> $scmConfig */
$scmConfig = require $configFile;

$requiredConfig = ['db_host', 'db_name', 'db_user', 'db_pass', 'app_secret', 'base_url'];
foreach ($requiredConfig as $requiredKey) {
  if (trim((string) ($scmConfig[$requiredKey] ?? '')) === '') {
    throw new \RuntimeException('Falta la variable de entorno requerida: ' . strtoupper($requiredKey));
  }
}
if (strlen((string) $scmConfig['app_secret']) < 32) {
  throw new \RuntimeException('APP_SECRET debe tener al menos 32 caracteres.');
}

define('SCM_APP_SECRET', (string) $scmConfig['app_secret']);
define('SCM_UPLOAD_MAX_BYTES', max(1024, (int) ($scmConfig['upload_max_bytes'] ?? 10485760)));

if (!is_dir($logsDir) && !mkdir($logsDir, 0750, true) && !is_dir($logsDir)) {
  throw new \RuntimeException('No se pudo crear el directorio de logs.');
}

$debug = (bool) ($scmConfig['debug'] ?? false);
ini_set('display_errors', $debug ? '1' : '0');
ini_set('display_startup_errors', $debug ? '1' : '0');
ini_set('error_log', $logsDir . '/php-error.log');

date_default_timezone_set((string) ($scmConfig['timezone'] ?? 'America/Bogota'));

// Las APIs públicas (inventory-api.php) definen SCM_NO_SESSION: no abren sesión ni envían su cookie.
if (session_status() === PHP_SESSION_NONE && !defined('SCM_NO_SESSION')) {
  ini_set('session.use_strict_mode', '1');
  // Igual que el panel inmobiliario, con el que comparte la cookie y la carpeta de sesiones: con el valor por defecto de PHP (24 min) este
  // panel podía borrar las sesiones quietas de los dos y los formularios abiertos salían con «La sesión del formulario venció».
  ini_set('session.gc_maxlifetime', (string) \SCM\Core\Auth::IDLE_SECONDS);
  session_name('scm_sess');
  session_start([
    'cookie_httponly' => true,
    'cookie_secure' => (bool) ($scmConfig['secure_cookies'] ?? true),
    'cookie_samesite' => 'Lax',
  ]);
}

try {
  $pdo = new \PDO(
    sprintf(
      'mysql:host=%s;port=%d;dbname=%s;charset=%s',
      (string) $scmConfig['db_host'],
      (int) ($scmConfig['db_port'] ?? 3306),
      (string) $scmConfig['db_name'],
      (string) ($scmConfig['db_charset'] ?? 'utf8mb4')
    ),
    (string) $scmConfig['db_user'],
    (string) $scmConfig['db_pass'],
    [
      \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
      \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
      \PDO::ATTR_EMULATE_PREPARES => false,
    ]
  );
} catch (\PDOException $exception) {
  error_log('[database] ' . $exception->getMessage());
  http_response_code(500);
  exit('No fue posible iniciar la aplicación.');
}

$scmDb = new \SCM\Core\Database($pdo, (string) ($scmConfig['db_prefix'] ?? 'wp_'));
$scmAuth = new \SCM\Core\Auth($scmDb, (bool) ($scmConfig['allow_legacy_passwords'] ?? false));
$scmCsrf = new \SCM\Core\Csrf((string) $scmConfig['app_secret']);
$scmSettings = new \SCM\Core\Settings(
  $scmDb,
  false,
  (string) ($scmConfig['settings_function_key'] ?? 'control_servicios_comerciales_config')
);

\SCM\Core\App::init($scmDb, $scmAuth, $scmCsrf, $scmSettings);

require_once SCM_ROOT . '/src/Core/Helpers.php';

define('SCM_BASE_URL', rtrim((string) $scmConfig['base_url'], '/'));
// Panel inmobiliario: enlaces a sus casos (ServicesCaseLink), como el caso de entrega de un estudio aprobado.
define('SCM_SERVICES_URL', rtrim((string) ($scmConfig['services_url'] ?? ''), '/'));
define('SCM_SERVICES_SECRET', (string) ($scmConfig['services_app_secret'] ?? ''));
define('SCM_UPLOAD_PATH', SCM_STORAGE_PATH . '/uploads');
define('SCM_MANUAL_URL', (string) ($scmConfig['manual_url'] ?? ''));
// MANUAL_TOKEN: el mismo valor en el .env del manual y del panel inmobiliario; firma el autologin del botón «Ver guía».
define('SCM_MANUAL_TOKEN', trim((string) ($scmConfig['manual_token'] ?? '')));
