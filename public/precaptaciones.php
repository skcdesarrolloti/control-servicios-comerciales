<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap/app.php';
\SCM\Core\Auth::requireLogin(SCM_BASE_URL . '/login.php');
\SCM\Precaptacion\Module::init($scmDb, $scmSettings, $scmCsrf, $scmConfig);
$policy = \SCM\Precaptacion\Module::policy();
// Cada subpestaña (Añadir precaptación, Precaptaciones, Mis precaptaciones) es su propia página: ?vista=registrar|listado|mias.
try {
  $vista = \SCM\Precaptacion\PageView::resolve($policy, $_GET);
} catch (\RuntimeException $exception) {
  $vista = '';
}
if ($vista === '' || !$policy->canView('precaptacion') || (!$policy->canSeeAll('precaptacion') && \SCM\Core\Auth::employeeId() === '')) {
  http_response_code(403);
  echo \SCM\Views\CommercialDashboardView::renderAccessDenied(SCM_BASE_URL);
  exit;
}
$nonce = \SCM\Precaptacion\Module::nonce();
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?php echo esc_html(\SCM\Commercial\CommercialAccessPolicy::SUBVIEWS['precaptacion'][$vista] ?? 'Precaptación'); ?> · SKC SuCasa Inmobiliaria</title>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&amp;display=swap">
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200">
  <link rel="stylesheet" href="<?php echo esc_url(SCM_BASE_URL . '/assets/css/tailwind.css'); ?>">
  <?php if ($vista === 'registrar'): // Añadir precaptación usa el diseño de Añadir aviso (csg-*) y las burbujas de selección múltiple. ?>
  <link rel="stylesheet" href="<?php echo esc_url(SCM_BASE_URL . '/assets/css/commercial-signs.css?v=' . filemtime(__DIR__ . '/assets/css/commercial-signs.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url(SCM_BASE_URL . '/assets/css/commercial-unified.css?v=' . filemtime(__DIR__ . '/assets/css/commercial-unified.css')); ?>">
  <?php endif; ?>
  <link rel="stylesheet" href="<?php echo esc_url(SCM_BASE_URL . '/assets/css/precaptacion.css?v=' . filemtime(__DIR__ . '/assets/css/precaptacion.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url(SCM_BASE_URL . '/assets/css/scm-loader.css?v=' . filemtime(__DIR__ . '/assets/css/scm-loader.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url(SCM_BASE_URL . '/assets/css/scm-tooltip.css?v=' . filemtime(__DIR__ . '/assets/css/scm-tooltip.css')); ?>">
</head>
<body data-precap-api="<?php echo esc_url(SCM_BASE_URL . '/precaptacion-api.php'); ?>" data-precap-nonce="<?php echo esc_attr($nonce); ?>" data-precap-empleado="<?php echo esc_attr(\SCM\Core\Auth::employeeId()); ?>">
  <?php echo \SCM\Precaptacion\PageView::render($vista, new \SCM\Precaptacion\Repository($scmDb), $_GET); ?>
  <script src="<?php echo esc_url(SCM_BASE_URL . '/assets/js/scm-loader.js?v=' . filemtime(__DIR__ . '/assets/js/scm-loader.js')); ?>"></script>
  <script src="<?php echo esc_url(SCM_BASE_URL . '/assets/js/scm-tooltip.js?v=' . filemtime(__DIR__ . '/assets/js/scm-tooltip.js')); ?>"></script>
  <script src="<?php echo esc_url(SCM_BASE_URL . '/assets/js/scm-paste-images.js?v=' . filemtime(__DIR__ . '/assets/js/scm-paste-images.js')); ?>"></script>
  <?php if ($vista === 'registrar'): ?><script src="<?php echo esc_url(SCM_BASE_URL . '/assets/js/scm-multiselect.js?v=' . filemtime(__DIR__ . '/assets/js/scm-multiselect.js')); ?>"></script><?php endif; ?>
  <script src="<?php echo esc_url(SCM_BASE_URL . '/assets/js/precaptacion.js?v=' . filemtime(__DIR__ . '/assets/js/precaptacion.js')); ?>"></script>
</body>
</html>
