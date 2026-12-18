<?php

declare(strict_types=1);

$env = static function (string $key, ?string $default = null): ?string {
  $value = getenv($key);
  return $value === false ? $default : $value;
};

$envBool = static function (string $key, bool $default = false) use ($env): bool {
  $value = $env($key);
  if ($value === null) {
    return $default;
  }
  return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
};

// Retorno de Google y TikTok: el del .env, salvo que siga siendo el de dashboard-marketing (copiado de ese panel, que
// sigue instalado y se queda con la respuesta): entonces, y sin variable, APP_URL/social-callback.php.
$socialCallback = static function (string $key) use ($env): string {
  $value = trim((string) $env($key, ''));
  return $value !== '' && !str_contains($value, '/dashboard-marketing/') ? $value : rtrim((string) $env('APP_URL', ''), '/') . '/social-callback.php';
};

return [
  'environment' => $env('APP_ENV', 'production'),
  'debug' => $envBool('APP_DEBUG', false),
  'secure_cookies' => $envBool('APP_SECURE_COOKIES', true),
  'timezone' => $env('APP_TIMEZONE', 'America/Bogota'),
  'base_url' => $env('APP_URL', ''),
  'app_secret' => $env('APP_SECRET', ''),

  'db_host' => $env('DB_HOST', ''),
  'db_port' => (int) $env('DB_PORT', '3306'),
  'db_name' => $env('DB_DATABASE', ''),
  'db_user' => $env('DB_USERNAME', ''),
  'db_pass' => $env('DB_PASSWORD', ''),
  'db_prefix' => $env('DB_PREFIX', 'wp_'),
  'db_charset' => $env('DB_CHARSET', 'utf8mb4'),

  // Firma del contrato de mandato por eSignatures. El token es secreto: solo en el .env. ESIGNATURES_TEST=true manda
  // contratos de prueba (sin costo, marcados como demo).
  'esignatures_token' => $env('ESIGNATURES_TOKEN', ''),
  'esignatures_test' => $envBool('ESIGNATURES_TEST', false),
  // Panel inmobiliario: la hoja de cierre del mandato se hace en sus páginas (MandateClosingSheet).
  'services_url' => $env('INMOBILIARIO_URL', ''),
  // Firma de los enlaces a sus casos (ServicesCaseLink); vacío = APP_SECRET, que debe ser igual en los dos paneles.
  'services_app_secret' => $env('INMOBILIARIO_APP_SECRET', ''),


  'sla_risk_days' => (int) $env('SLA_RISK_DAYS', '8'),
  'sla_overdue_days' => (int) $env('SLA_OVERDUE_DAYS', '15'),
  'default_per_page' => (int) $env('DEFAULT_PER_PAGE', '10'),

  'preventiva_url' => $env('PREVENTIVA_URL', ''),
  'correctiva_url' => $env('CORRECTIVA_URL', ''),
  'cotizacion_url' => $env('COTIZACION_URL', ''),
  'group_comercial' => $env('GROUP_COMERCIAL', ''),
  'shared_notifications_path' => $env('SHARED_NOTIFICATIONS_PATH', ''),
  'allow_legacy_passwords' => $envBool('AUTH_ALLOW_LEGACY_PASSWORDS', false),
  'settings_function_key' => $env('SETTINGS_FUNCTION_KEY', 'control_servicios_comerciales_config'),
  'dashboard_admin_cargos' => array_values(array_filter(array_map('trim', explode(',', (string) $env('DASHBOARD_ADMIN_CARGOS', '11,12,13,14'))))),
  'commercial_employee_cargos' => array_values(array_filter(array_map('trim', explode(',', (string) $env('COMMERCIAL_EMPLOYEE_CARGOS', '1,6,9,10,11,12,13,14,17'))))),
  'calendar_allowed_cargos' => array_values(array_filter(array_map('trim', explode(',', (string) $env('CALENDAR_ALLOWED_CARGOS', '9,10,17'))))),
  'reminder_template' => $env('CALENDARIO_WHATSAPP_REMINDER_TEMPLATE', 'recordatorio_calendario'),
  'reminder_template_lang' => $env('CALENDARIO_WHATSAPP_REMINDER_TEMPLATE_LANG', 'es_CO'),
  'minimax_api_key' => $env('MINIMAX_API_KEY', ''),
  'minimax_base_url' => rtrim((string) $env('MINIMAX_BASE_URL', 'https://api.minimax.io/v1'), '/'),
  'minimax_model' => $env('MINIMAX_MODEL', 'MiniMax-M3'),
  'minimax_timeout' => max(10, (int) $env('MINIMAX_TIMEOUT', '45')),
  'clipdrop_api_key' => $env('CLIPDROP_API_KEY', ''),
  'auto_login_enabled' => $envBool('AUTO_LOGIN_ENABLED', false),
  'auto_login_secret' => $env('AUTO_LOGIN_SECRET', ''),
  'auto_login_ttl' => max(60, (int) $env('AUTO_LOGIN_TTL', '300')),
  // Manual Digital SKC (guía de uso para funcionarios): el botón «Ver guía» del encabezado abre la guía de la pestaña
  // actual. Con ACTA_AUTOLOGIN_SECRET (el mismo del panel inmobiliario y del manual) entra sin pedir la contraseña.
  'manual_url' => rtrim((string) $env('MANUAL_URL', 'https://sucasainmobiliaria.com.co/manual-digital-skc'), '/'),
  'manual_token' => $env('MANUAL_TOKEN', ''),

  // Redes sociales: las mismas variables de dashboard-marketing. La dirección de retorno de Google y TikTok es la del
  // panel (APP_URL/social-callback.php), registrada en sus consolas; no la de dashboard-marketing, que sigue instalado.
  'meta' => [
    'graph_version' => $env('META_GRAPH_VERSION', 'v25.0'),
    'access_token' => $env('META_ACCESS_TOKEN', ''),
    'instagram_user_id' => $env('META_IG_USER_ID', ''),
    'facebook_page_id' => $env('META_FB_PAGE_ID', ''),
    'facebook_page_access_token' => $env('META_FB_PAGE_ACCESS_TOKEN', ''),
  ],
  'youtube' => [
    'client_id' => $env('GOOGLE_YOUTUBE_CLIENT_ID', ''),
    'client_secret' => $env('GOOGLE_YOUTUBE_CLIENT_SECRET', ''),
    'redirect_uri' => $socialCallback('GOOGLE_YOUTUBE_REDIRECT_URI'),
    'channel_id' => $env('GOOGLE_YOUTUBE_CHANNEL_ID', ''),
    'channel_name' => $env('GOOGLE_YOUTUBE_CHANNEL_NAME', ''),
    'token_key' => $env('GOOGLE_YOUTUBE_TOKEN_KEY', ''),
  ],
  'tiktok' => [
    'client_key' => $env('TIKTOK_CLIENT_KEY', ''),
    'client_secret' => $env('TIKTOK_CLIENT_SECRET', ''),
    'redirect_uri' => $socialCallback('TIKTOK_REDIRECT_URI'),
    'scopes' => $env('TIKTOK_SCOPES', 'user.info.basic,video.list'),
    'token_key' => $env('TIKTOK_TOKEN_KEY', ''),
  ],

  'upload_max_bytes' => (int) $env('UPLOAD_MAX_BYTES', '10485760'),
  'wordpress_upload_path' => $env('WORDPRESS_UPLOAD_PATH', ''),
  'wordpress_upload_url' => $env('WORDPRESS_UPLOAD_URL', ''),
  'upload_max_files' => (int) $env('UPLOAD_MAX_FILES', '10'),
  'sign_notification_emails' => $env('SIGN_NOTIFICATION_EMAILS', 'gcorrearivera@gmail.com,sc.dircomercial@gmail.com,sucasacomercial@gmail.com,sucasacorreos@gmail.com,nabuita1@gmail.com'),
  // Solo mientras no haya nadie marcado en Configuración › Notificaciones internas › Inmueble ingresado desde una tarea.
  'property_entry_notification_emails' => $env('PROPERTY_ENTRY_NOTIFICATION_EMAILS', 'sucasacomercial@gmail.com,gcorrearivera@gmail.com,sc.dircomercial@gmail.com'),

  'cliente_notifications_override' => [
    'enabled' => $envBool('CLIENTE_NOTIFICATION_OVERRIDE_ENABLED', false),
    'email' => $env('CLIENTE_NOTIFICATION_OVERRIDE_EMAIL', ''),
    'whatsapp' => $env('CLIENTE_NOTIFICATION_OVERRIDE_WHATSAPP', ''),
    'name' => $env('CLIENTE_NOTIFICATION_OVERRIDE_NAME', ''),
  ],
];
