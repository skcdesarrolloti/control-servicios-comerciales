<?php

declare(strict_types=1);

namespace SCM\Views;

/**
 * Página pública de un aviso (public/aviso.php): datos del aviso y sus fotos, solo lectura. Usa los estilos y el visor de
 * fotos de la vista pública de la tarea (public-task.css / public-task.js). Nunca muestra la ubicación GPS.
 */
final class PublicSignView
{
  /**
   * @param array<string,mixed>|null $sign Datos de PublicSignPageController::publicData.
   * @param array{css?:string,js?:string,logo?:string,favicon?:string} $assets
   */
  public static function render(?array $sign, array $assets, string $error = ''): string
  {
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $title = $sign !== null ? 'Aviso ' . mb_strtolower((string) $sign['tipo']) . ' #' . $sign['id'] : 'Aviso no disponible';
    $html = '<!doctype html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
      . '<title>' . $e($title) . ' · SKC SuCasa Inmobiliaria</title>'
      . (($assets['favicon'] ?? '') !== '' ? '<link rel="icon" href="' . $e($assets['favicon']) . '" sizes="32x32">' : '')
      . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap">'
      . (($assets['css'] ?? '') !== '' ? '<link rel="stylesheet" href="' . $e($assets['css']) . '">' : '')
      . (($assets['js'] ?? '') !== '' ? '<script defer src="' . $e($assets['js']) . '"></script>' : '')
      . '</head><body class="ptk"><main class="ptk-main"><article class="ptk-card">'
      . '<header class="ptk-head"><div class="ptk-head-brand">' . (($assets['logo'] ?? '') !== '' ? '<img src="' . $e($assets['logo']) . '" alt="SKC SuCasa Inmobiliaria" class="ptk-logo">' : '')
      . '<div><p class="ptk-brand">SKC SuCasa Inmobiliaria</p><h1>' . $e($title) . '</h1><p class="ptk-head-sub">Registro del aviso en fachada</p></div></div>'
      . ($sign !== null ? '<div class="ptk-head-actions"><button type="button" data-print class="ptk-ghost">Imprimir</button></div>' : '')
      . '</header><div class="ptk-body">';
    if ($sign === null) {
      return $html . '<p role="alert" class="ptk-alert is-error">' . $e($error) . '</p></div></article></main></body></html>';
    }

    $placed = (string) $sign['pego_aviso'] === 'No' ? 'No' . ((string) $sign['razon'] !== '' ? ' · ' . $sign['razon'] : '') : 'Sí';
    $html .= '<section class="ptk-summary"><div class="ptk-summary-head"><h2>Inmueble #' . $e($sign['id_inmueble']) . '</h2>'
      . '<span class="ptk-badge">' . $e($sign['tipo']) . '</span></div><dl class="ptk-details">';
    foreach ([
      'Fecha' => $sign['fecha'],
      '¿Pegó aviso?' => $placed,
      'Cantidad de avisos' => $sign['cantidad'],
      'Barrio' => $sign['barrio'],
      'Punto de referencia' => $sign['punto_referencia'],
      'Tipo de inmueble' => implode(' · ', array_filter([(string) $sign['tipo_inmueble'], (string) $sign['categoria']])),
      'Registrado por' => $sign['creador'],
    ] as $label => $value) {
      if (trim((string) $value) !== '') {
        $html .= '<div><dt>' . $e($label) . '</dt><dd>' . $e($value) . '</dd></div>';
      }
    }
    $html .= '</dl></section>';

    $html .= '<section class="ptk-history" aria-labelledby="ptk-photos-title"><h2 id="ptk-photos-title" class="ptk-title">Fotografías del aviso</h2>';
    if ($sign['fotos'] === []) {
      $html .= '<p class="ptk-muted">Este aviso no tiene fotografías guardadas.</p>';
    } else {
      $html .= '<div class="ptk-entry-files ptk-sign-photos">';
      foreach ($sign['fotos'] as $i => $url) {
        $html .= '<button type="button" data-preview="image" data-url="' . $e($url) . '" data-title="Foto ' . ($i + 1) . '"><img src="' . $e($url) . '" alt="Foto ' . ($i + 1) . ' del aviso" loading="lazy"></button>';
      }
      $html .= '</div>';
    }
    $html .= '</section><footer class="ptk-signoff"><p class="ptk-muted-xs">SKC SuCasa Inmobiliaria</p><p class="ptk-muted-xs"><b>Construimos confianza, protegemos su patrimonio.</b></p></footer>';

    return $html . '</div></article></main>'
      . '<dialog data-evidence-dialog class="ptk-preview"><div class="ptk-preview-head"><h2 data-preview-title>Foto</h2><button type="button" data-close-preview class="ptk-ghost">Cerrar</button></div><div data-preview-body class="ptk-preview-body"></div></dialog>'
      . '</body></html>';
  }
}
