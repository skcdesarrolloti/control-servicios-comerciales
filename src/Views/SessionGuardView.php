<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Core\Auth;

/**
 * Aviso de sesión cerrada (scm-session.js) para las páginas del panel. Va antes de los demás scripts: vigila todas sus
 * peticiones a las API del panel.
 */
final class SessionGuardView
{
  public static function tags(string $baseUrl): string
  {
    $baseUrl = rtrim($baseUrl, '/');
    $asset = static fn(string $path): string => $baseUrl . '/assets/' . $path . '?v=' . substr((string) hash_file('sha256', dirname(__DIR__, 2) . '/public/assets/' . $path), 0, 16);
    $e = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    return '<link rel="stylesheet" href="' . $e($asset('css/scm-session.css')) . '">'
      . '<script src="' . $e($asset('js/scm-session.js')) . '" data-url="' . $e($baseUrl . '/sesion.php') . '" data-persona="' . $e((string) Auth::userId())
      . '" data-usuario="' . $e(Auth::userLogin()) . '" data-nombre="' . $e(Auth::user()) . '"></script>';
  }
}
