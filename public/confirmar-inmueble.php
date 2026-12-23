<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap/app.php';

// El propietario ve el informe y confirma los datos de sus inmuebles desde el aviso (docs/avisos-a-propietarios.md).
(new \SCM\Http\Controller\PublicOwnerNoticePageController(
  (new \SCM\Commercial\OwnerNotices\OwnerNotices($scmDb, $scmSettings))->onUnhappy(new \SCM\Commercial\OwnerNotices\OwnerUnhappyNotice($scmDb, $scmSettings)),
  new \SCM\Support\FileRateLimiter(SCM_STORAGE_PATH . '/data/rate-limits'),
  rtrim((string) SCM_BASE_URL, '/') . '/assets',
  system_image('portal_logo_url')
))->handle($_GET, $_POST, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
