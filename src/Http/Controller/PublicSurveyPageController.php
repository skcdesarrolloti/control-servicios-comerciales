<?php

declare(strict_types=1);

namespace SCM\Http\Controller;

use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\Quality\QualitySurvey;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\FileRateLimiter;
use SCM\Support\PublicSurveyAccess;
use SCM\Views\PublicSurveyView;

/** public/encuesta.php: sin sesión. El permiso es el enlace firmado y hay límite por IP. Se responde una sola vez. */
final class PublicSurveyPageController
{
  private const INVALID = 'Este enlace venció o no está disponible. Gracias por su interés.';
  private const THANKS = 'Gracias. Su opinión llegó al equipo de calidad.';

  public function __construct(private Database $db, private Settings $settings, private FileRateLimiter $limiter) {}

  /**
   * @param array<string,mixed> $query
   * @param array<string,mixed> $post
   */
  public function handle(array $query, array $post, string $method, string $ip): void
  {
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, private');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    header("Content-Security-Policy: default-src 'none'; style-src 'self' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' https:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
    if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
      $this->page(405, null, 'Método no permitido.');
      return;
    }
    if (!$this->limiter->consume('public-survey:' . $ip, 40, 60)) {
      header('Retry-After: 60');
      $this->page(429, null, 'Espere un momento y vuelva a abrir el enlace.');
      return;
    }
    $reference = is_string($query['e'] ?? null) ? $query['e'] : '';
    $id = PublicSurveyAccess::verify($reference);
    $survey = new QualitySurvey($this->db);
    $now = time();
    $row = $id > 0 ? $survey->open($id, $now) : null;
    if ($row === null) {
      $answered = $id > 0 && $survey->isAnswered($id);
      $this->page($answered ? 200 : 403, null, $answered ? self::THANKS : self::INVALID, $answered);
      return;
    }
    if ($method === 'POST') {
      try {
        $result = $survey->answer($id, $post, $now);
        if ($result['revisar']) $this->warn($result['tarea'], $result['empleado']);
        $this->page(200, null, self::THANKS, true);
      } catch (\InvalidArgumentException $exception) {
        $this->page(422, $row, $exception->getMessage(), false, $post);
      }
      return;
    }
    $this->page(200, $row, '');
  }

  /** Avisa a gerencia que hay una encuesta por revisar. Un fallo del aviso no afecta la respuesta del cliente. */
  private function warn(int $task, string $employee): void
  {
    try {
      (new CommercialCallsNotifier($this->db, $this->settings))->surveyToReview($task, $employee);
    } catch (\Throwable $exception) {
      error_log('[encuesta:aviso] ' . $exception->getMessage());
    }
  }

  /**
   * @param array<string,mixed>|null $row
   * @param array<string,mixed> $values
   */
  private function page(int $status, ?array $row, string $message, bool $done = false, array $values = []): void
  {
    http_response_code($status);
    $version = defined('SCM_VERSION') ? '?v=' . rawurlencode((string) SCM_VERSION) : '';
    echo PublicSurveyView::render($row, $message, $done, $values, rtrim((string) SCM_BASE_URL, '/') . '/assets/css/public-survey.css' . $version, system_image('portal_logo_url'));
  }
}
