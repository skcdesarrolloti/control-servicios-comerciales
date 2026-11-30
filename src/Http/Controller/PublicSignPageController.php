<?php

declare(strict_types=1);

namespace SCM\Http\Controller;

use SCM\Commercial\Reports\CommercialSignReportsService;
use SCM\Core\Database;
use SCM\Support\FileRateLimiter;
use SCM\Support\PublicSignAccess;
use SCM\Views\PublicSignView;

/** public/aviso.php: sin sesión, solo lectura. El permiso es el enlace firmado y hay límite por IP. */
final class PublicSignPageController
{
  private const INVALID = 'Este enlace no es válido o venció. Pide a SKC SuCasa Inmobiliaria un enlace nuevo.';

  public function __construct(private Database $db, private FileRateLimiter $limiter) {}

  /** @param array<string,mixed> $query */
  public function handle(array $query, string $method, string $ip): void
  {
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, private');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    header("Content-Security-Policy: default-src 'none'; style-src 'self' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' https: blob:; script-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
    if (!in_array($method, ['GET', 'HEAD'], true)) {
      $this->page(405, null, 'Método no permitido.');
      return;
    }
    if (!$this->limiter->consume('public-sign:' . $ip, 90, 60)) {
      header('Retry-After: 60');
      $this->page(429, null, 'Espera un momento y vuelve a abrir el enlace.');
      return;
    }
    $id = PublicSignAccess::verify(is_string($query['a'] ?? null) ? $query['a'] : '');
    $row = $id > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_retoques') . '` WHERE _ID = ? LIMIT 1', [$id]) : null;
    if (!is_array($row)) {
      $this->page(403, null, self::INVALID);
      return;
    }
    $this->page(200, self::publicData($row), '');
  }

  /**
   * Solo lo que puede ver alguien de fuera: sin ubicación GPS, sucursal, ruta ni datos de pago.
   * @param array<string,mixed> $row
   * @return array<string,mixed>
   */
  public static function publicData(array $row): array
  {
    $sign = CommercialSignReportsService::signItem($row);
    $date = (int) $sign['fecha'];
    return [
      'id' => $sign['id'], 'tipo' => $sign['tipo'], 'fecha' => $date > 0 ? wp_date('d/m/Y h:i a', $date) : '',
      'creador' => $sign['creador'], 'id_inmueble' => $sign['id_inmueble'], 'barrio' => $sign['barrio'],
      'punto_referencia' => $sign['punto_referencia'], 'tipo_inmueble' => $sign['tipo_inmueble'], 'categoria' => $sign['categoria'],
      'pego_aviso' => $sign['pego_aviso'], 'razon' => $sign['razon'], 'cantidad' => trim((string) ($row['cantidad'] ?? '')), 'fotos' => $sign['fotos'],
    ];
  }

  /** @param array<string,mixed>|null $sign */
  private function page(int $status, ?array $sign, string $error): void
  {
    http_response_code($status);
    $base = rtrim((string) SCM_BASE_URL, '/');
    $version = defined('SCM_VERSION') ? '?v=' . rawurlencode((string) SCM_VERSION) : '';
    echo PublicSignView::render($sign, [
      'css' => $base . '/assets/css/public-task.css' . $version,
      'js' => $base . '/assets/js/public-task.js' . $version,
      'logo' => system_image('portal_logo_url'),
      'favicon' => system_image('portal_favicon_url', SCM_DEFAULT_PORTAL_FAVICON_URL),
    ], $error);
  }
}
