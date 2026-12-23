<?php

declare(strict_types=1);

namespace SCM\Http\Controller;

use SCM\Commercial\OwnerNotices\OwnerNoticeAccess;
use SCM\Commercial\OwnerNotices\OwnerNoticeMessenger;
use SCM\Commercial\OwnerNotices\OwnerNotices;
use SCM\Support\FileRateLimiter;
use SCM\Views\OwnerReportView;

/**
 * public/confirmar-inmueble.php: el propietario ve el informe de promoción de sus inmuebles y confirma sus datos. Sin
 * sesión, pensada para el celular; el permiso es el enlace firmado y hay límite por IP. Funciona sin JavaScript: solo se usa
 * para el aviso de espera del PDF (&pdf=código). Solo muestra los inmuebles de ese mensaje, sin
 * dirección ni datos personales, porque el enlace se puede reenviar. Abrir el enlace no cambia nada: solo enviar.
 */
final class PublicOwnerNoticePageController
{
  private const INVALID = 'Este enlace venció o no está disponible. Si quiere decirnos algo de su inmueble, comuníquese con su consultor/a.';

  public function __construct(private OwnerNotices $notices, private FileRateLimiter $limiter, private string $assets, private string $logo) {}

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
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; connect-src 'self'; style-src 'self' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; img-src 'self' https:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
    if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
      $this->message(405, 'Método no permitido.');
      return;
    }
    if (!$this->limiter->consume('owner-notice:' . $ip, 40, 60)) {
      header('Retry-After: 60');
      $this->message(429, 'Espere un momento y vuelva a abrir el enlace.');
      return;
    }
    $now = time();
    $group = OwnerNoticeAccess::verify(is_string($query['c'] ?? null) ? $query['c'] : '');
    $rows = $group > 0 ? $this->notices->open($group, $now) : [];
    if ($rows === []) {
      $this->message(403, self::INVALID);
      return;
    }
    if ($method !== 'POST' && is_string($query['pdf'] ?? null)) {
      $this->pdf($rows, $query['pdf'], $ip);
      return;
    }
    if ($method !== 'POST') {
      $this->form(200, $rows, '');
      return;
    }
    try {
      $answers = is_array($post['inmueble'] ?? null) ? $post['inmueble'] : [];
      $count = $this->notices->answer($group, $answers, ($post['no_mas'] ?? '') === '1', $now, is_scalar($post['nota'] ?? null) ? (int) $post['nota'] : 0, is_string($post['comentario'] ?? null) ? $post['comentario'] : '');
      $left = count(array_filter($this->notices->open($group, $now), static fn(array $row): bool => $row['abierto']));
      $this->message(200, ($count > 0 ? 'Gracias por responder. Su consultor/a ya lo sabe y se encarga de lo que sigue.' : (($post['no_mas'] ?? '') === '1' ? 'Listo. No le volveremos a enviar estos recordatorios.' : 'Gracias por calificarnos. Nos ayuda a mejorar.'))
        . ($count > 0 && $left > 0 ? ' Le ' . ($left === 1 ? 'falta 1 inmueble' : 'faltan ' . $left . ' inmuebles') . ' por confirmar: puede volver a abrir el enlace cuando quiera.' : ''), true);
    } catch (\InvalidArgumentException $exception) {
      $this->form(422, $rows, $exception->getMessage(), $post);
    } catch (\Throwable $exception) {
      error_log('[avisos-propietario:pagina] ' . $exception->getMessage());
      $this->form(500, $rows, 'No pudimos guardar su respuesta. Intente de nuevo en unos minutos.', $post);
    }
  }

  /** @param list<array<string,mixed>> $rows */
  private function pdf(array $rows, string $code, string $ip): void
  {
    $row = array_values(array_filter($rows, static fn(array $row): bool => (string) $row['codigo'] === $code))[0] ?? null;
    $report = $row !== null ? OwnerNotices::report($row) : null;
    if ($report === null || !$this->limiter->consume('owner-notice-pdf:' . $ip, 6, 60)) {
      $this->message($report === null ? 404 : 429, $report === null ? 'Este informe no está disponible.' : 'Espere un momento y vuelva a descargarlo.');
      return;
    }
    $bytes = OwnerReportView::pdf('#' . $code . ' · ' . OwnerNoticeMessenger::name($row), OwnerNoticeMessenger::price($row), $report, $this->notices->consultant($row));
    if ($bytes === null) {
      $this->message(503, 'No pudimos preparar el PDF. Intente de nuevo en unos minutos.');
      return;
    }
    self::download($bytes, $code);
  }

  public static function download(string $bytes, string $code): void
  {
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="informe-promocion-' . preg_replace('/\D+/', '', $code) . '.pdf"');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
  }

  private static function e(mixed $value): string
  {
    return htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  private function head(int $status): string
  {
    http_response_code($status);
    $css = '';
    foreach (['public-survey', 'public-owner-notice', 'owner-report', 'scm-loader'] as $file) $css .= '<link rel="stylesheet" href="' . self::e($this->assets . '/css/' . $file . '.css?v=' . rawurlencode((string) SCM_VERSION)) . '">';
    return '<!doctype html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
      . '<title>Su inmueble · SKC SuCasa Inmobiliaria</title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
      . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&amp;display=swap">' . $css . '<script src="' . self::e($this->assets . '/js/scm-loader.js?v=' . rawurlencode((string) SCM_VERSION)) . '" defer></script></head><body>'
      . '<header class="sv-top">' . (str_starts_with($this->logo, 'https://') ? '<img src="' . self::e($this->logo) . '" alt="">' : '') . '<span>SKC SuCasa Inmobiliaria</span></header><main class="sv-wrap">';
  }

  private function message(int $status, string $text, bool $done = false): void
  {
    echo $this->head($status) . '<section class="sv-card sv-done"><span class="sv-mark' . ($done ? '' : ' is-off') . '" aria-hidden="true">' . ($done ? '✓' : '!') . '</span><h1>' . ($done ? '¡Recibido!' : 'Enlace no disponible') . '</h1><p role="status">' . self::e($text) . '</p></section></main></body></html>';
  }

  /** @param list<array<string,mixed>> $rows @param array<string,mixed> $post Lo que ya había escrito, si faltó algo. */
  private function form(int $status, array $rows, string $error, array $post = []): void
  {
    $open = array_filter($rows, static fn(array $row): bool => $row['abierto']);
    $several = count($rows) > 1;
    $informed = array_filter($rows, static fn(array $row): bool => OwnerNotices::report($row) !== null) !== [];
    $html = $this->head($status) . '<h1>' . ($informed ? ($several ? 'Cómo va la promoción de sus inmuebles' : 'Cómo va la promoción de su inmueble') : ($several ? '¿Sus inmuebles siguen disponibles?' : '¿Su inmueble sigue disponible?')) . '</h1>'
      . '<p class="sv-lead">' . ($open === [] ? 'No hay nada pendiente por confirmar.' : ($informed ? 'Revise el informe y al final díganos' : 'Díganos') . ' si los datos son los mismos. Su respuesta le llega a su consultor/a; nada cambia en la publicación hasta que lo revisemos.') . '</p>'
      . ((int) $rows[0]['prueba'] === 1 ? '<p class="on-trial">Esto es una prueba: la respuesta se guarda, pero no crea ninguna solicitud.</p>' : '')
      . ($error !== '' ? '<p class="sv-error" role="alert">' . self::e($error) . '</p>' : '') . '<form method="post">';
    foreach ($rows as $row) $html .= $this->card($row, is_array($post['inmueble'][$row['codigo']] ?? null) ? $post['inmueble'][$row['codigo']] : []);
    if ($open !== []) {
      $html .= '<fieldset class="sv-card"><legend>¿Cómo califica nuestra gestión hasta ahora?</legend><p class="on-hint">Es opcional y no la ve su consultor/a.</p><div class="sv-options">';
      foreach (OwnerNotices::RATINGS as $value => $label) $html .= '<label><input type="radio" name="nota" value="' . $value . '"' . ((string) (is_scalar($post['nota'] ?? null) ? $post['nota'] : '') === (string) $value ? ' checked' : '') . '><span>' . $label . '</span></label>';
      $html .= '</div><div class="on-more"><label>¿Qué podemos mejorar? <small>(opcional)</small><textarea name="comentario" rows="2" maxlength="' . OwnerNotices::MAX_DETAIL . '">' . self::e($post['comentario'] ?? '') . '</textarea></label></div></fieldset>';
      $html .= '<label class="on-stop"><input type="checkbox" name="no_mas" value="1"' . (($post['no_mas'] ?? '') === '1' ? ' checked' : '') . '><span>No quiero recibir más estos recordatorios</span></label><button type="submit">Enviar</button>';
    }
    echo $html . '</form></main></body></html>';
  }

  /** @param array<string,mixed> $row @param array<string,mixed> $values */
  private function card(array $row, array $values): string
  {
    $code = (string) $row['codigo'];
    $price = OwnerNoticeMessenger::price($row);
    $title = '#' . self::e($code) . ' · ' . self::e(OwnerNoticeMessenger::name($row));
    $facts = ($price !== '' ? '<p class="on-price">' . self::e($price) . '</p>' : '');
    $report = OwnerNotices::report($row);
    if ($report !== null) {
      $link = '?c=' . rawurlencode(OwnerNoticeAccess::reference((int) $row['grupo'], (int) $row['enviado'] + OwnerNoticeAccess::TTL)) . '&pdf=' . rawurlencode($code);
      $facts .= OwnerReportView::body($report) . '<p class="on-pdf"><a href="' . self::e($link) . '" data-scm-loader-download="informe-promocion-' . self::e($code) . '.pdf">Descargar en PDF</a></p>';
    }
    if (!$row['abierto']) {
      $state = (int) $row['respondido'] > 0 ? 'Ya nos respondió: ' . (OwnerNotices::ANSWERS[(string) $row['respuesta']][0] ?? '') . '.'
        : ((string) $row['cierre'] === 'renovado' ? 'Ya está confirmado. No tiene que hacer nada.' : 'Ya no está en promoción.');
      return '<section class="sv-card on-closed"><h2>' . $title . '</h2>' . $facts . '<p>' . self::e($state) . '</p></section>';
    }
    $name = 'inmueble[' . self::e($code) . ']';
    $html = '<fieldset class="sv-card"><legend>' . $title . '</legend>' . $facts . '<h2 class="on-ask">¿Sigue disponible?</h2><div class="sv-options">';
    foreach (OwnerNotices::ANSWERS as $key => [$label]) {
      $html .= '<label><input type="radio" name="' . $name . '[respuesta]" value="' . $key . '"' . (($values['respuesta'] ?? '') === $key ? ' checked' : '') . '><span>' . self::e($label) . '</span></label>';
    }
    $html .= '</div><div class="on-more"><label>Si ya se arrendó o se vendió, ¿cómo? <small>(opcional)</small><select name="' . $name . '[como]"><option value="">Elija…</option>';
    foreach (OwnerNotices::HOW as $key => $label) $html .= '<option value="' . $key . '"' . (($values['como'] ?? '') === $key ? ' selected' : '') . '>' . self::e($label) . '</option>';
    return $html . '</select></label><label>Si quiere otro precio, ¿cuál? <small>(opcional)</small><input type="text" inputmode="numeric" maxlength="20" name="' . $name . '[precio]" value="' . self::e($values['precio'] ?? '') . '" placeholder="Por ejemplo: 1.800.000"></label>'
      . '<label>¿Algo que debamos saber? <small>(opcional si nada cambió)</small><textarea name="' . $name . '[detalle]" rows="3" maxlength="' . OwnerNotices::MAX_DETAIL . '" placeholder="Por ejemplo: queda libre el 15 de enero, o ya lo arrendé">' . self::e($values['detalle'] ?? '') . '</textarea></label></div></fieldset>';
  }
}
