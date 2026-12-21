<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap/app.php';

// Encuesta de atención del cliente de una tarea (SCM\Surveys, compartido con el panel inmobiliario).
(new \SCM\Surveys\SurveyPage(
  $scmDb,
  \SCM\Commercial\Quality\QualitySurvey::PANEL,
  new \SCM\Support\FileRateLimiter(SCM_STORAGE_PATH . '/data/rate-limits'),
  static function (array $survey) use ($scmDb, $scmSettings): void {
    (new \SCM\Commercial\Calls\CommercialCallsNotifier($scmDb, $scmSettings))->surveyToReview((int) $survey['id_registro'], (string) $survey['id_empleado']);
  },
  rtrim((string) SCM_BASE_URL, '/') . '/assets/css/public-survey.css?v=' . rawurlencode((string) SCM_VERSION),
  system_image('portal_logo_url')
))->handle($_GET, $_POST, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
