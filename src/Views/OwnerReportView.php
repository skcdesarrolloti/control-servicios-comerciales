<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\OwnerNotices\OwnerReport;
use SCM\Support\HtmlPdfRenderer;

/**
 * El informe de promoción de un inmueble (OwnerReport), igual en la página del propietario, en el popup del panel y en el
 * PDF. Estilos en public/assets/css/owner-report.css. No usa estilos en línea: la página pública no los permite.
 */
final class OwnerReportView
{
  private static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  private static function money(int $value): string
  {
    return '$ ' . number_format($value, 0, ',', '.');
  }

  /** @param array<string,mixed> $report */
  public static function body(array $report): string
  {
    $period = $report['desde'] !== '' ? 'Del ' . OwnerReport::day($report['desde']) . ' al ' . OwnerReport::day($report['hasta']) : '';
    $html = '<div class="or"><p class="or-period">' . self::e($period) . '</p><div class="or-figures">';
    foreach ($report['cifras'] as $figure) {
      $known = $figure['valor'] !== null;
      $html .= '<div class="or-figure"><strong' . ($known ? '' : ' class="is-unknown"') . '>' . ($known ? (int) $figure['valor'] : 'Por confirmar') . '</strong><b>' . self::e($figure['nombre']) . '</b><span>' . self::e($figure['ayuda']) . '</span></div>';
    }
    $html .= '</div><div class="or-block or-reading"><h3>Nuestra lectura</h3><p>' . self::e($report['lectura']) . '</p></div>';

    $rows = [];
    if ($report['portales'] !== []) {
      $rows[] = ['Dónde está publicado', implode(' · ', array_map(static fn(array $portal): string => $portal['nombre'] . ($portal['desde'] !== '' ? ' (desde el ' . OwnerReport::day($portal['desde']) . ')' : ''), $report['portales'])) . ' · Página web de SKC SuCasa' . ($report['destacados'] > 0 ? '. Tiene ' . $report['destacados'] . ($report['destacados'] === 1 ? ' destacado activo' : ' destacados activos') : '')];
    } else {
      $rows[] = ['Dónde está publicado', 'Página web de SKC SuCasa. Estamos verificando los portales inmobiliarios'];
    }
    foreach ($report['precio'] as $price) {
      $diff = $price['variacion'];
      $rows[] = [$price['modo'] . ' por m²', self::money($price['m2']) . '. El promedio de ' . $price['n'] . ' inmuebles parecidos publicados en ' . $price['zona'] . ' es ' . self::money($price['promedio']) . ($diff === 0 ? '' : ' (el suyo está ' . abs($diff) . ' % ' . ($diff > 0 ? 'por encima' : 'por debajo') . ')')];
    }
    if ($report['dias'] !== null) {
      $rows[] = ['Tiempo en promoción', $report['dias'] . ($report['dias'] === 1 ? ' día' : ' días') . ' desde el ' . OwnerReport::day($report['publicado']) . ($report['rotacion'] !== null ? '. Entre ' . $report['rotacion']['n'] . ' inmuebles parecidos lo habitual hoy es ' . $report['rotacion']['mediana'] . ' días' : '')];
    }
    if ($report['anuncio']['fotos'] !== null && $report['anuncio']['fotos'] > 0) $rows[] = ['Su anuncio', $report['anuncio']['fotos'] . ($report['anuncio']['fotos'] === 1 ? ' foto' : ' fotos') . ($report['anuncio']['video'] ? ' y video' : ', sin video')];
    if ($report['motivos'] !== []) $rows[] = ['Por qué no se concretó', implode(' · ', array_map(static fn(array $reason): string => $reason['nombre'] . ' (' . $reason['n'] . ')', $report['motivos']))];
    $html .= '<dl class="or-facts">';
    foreach ($rows as [$label, $text]) $html .= '<div><dt>' . self::e($label) . '</dt><dd>' . self::e($text) . '.</dd></div>';
    $html .= '</dl><div class="or-block"><h3>Qué le proponemos</h3><ol>';
    foreach ($report['propuestas'] as $proposal) $html .= '<li>' . self::e($proposal) . '</li>';
    return $html . '</ol></div></div>';
  }

  /** @param array<string,mixed> $report */
  public static function pdf(string $title, string $price, array $report, string $consultant): ?string
  {
    $paper = dirname(__DIR__, 2) . '/resources/assets/membrete-sucasa.jpg';
    $html = '<style>@page{size:letter;margin:0}</style>' . (is_readable($paper) ? '<style>html{background:#fff url(data:image/jpeg;base64,' . base64_encode((string) file_get_contents($paper)) . ') repeat-y 0 0/215.9mm 279.4mm}</style>' : '')
      . '<article class="or-sheet"><header><p>Informe de promoción</p><h1>' . self::e($title) . '</h1>' . ($price !== '' ? '<strong>' . self::e($price) . '</strong>' : '') . '</header>' . self::body($report)
      . '<footer><p><b>Su consultor/a asignado es</b> ' . self::e($consultant !== '' ? $consultant : 'el equipo comercial') . '.</p><p>Las cifras son las que quedaron registradas en nuestro sistema al ' . self::e(OwnerReport::day($report['hasta'])) . '. Lo que no podemos asegurar aparece por confirmar.</p><p><b>Construimos confianza, protegemos su patrimonio.</b></p></footer></article>';
    $bytes = HtmlPdfRenderer::render($html, 'Informe de promoción ' . $title, ['stylesheets' => [dirname(__DIR__, 2) . '/public/assets/css/owner-report.css'], 'external_fonts' => true, 'body_class' => 'or-page']);
    return is_string($bytes) && str_starts_with($bytes, '%PDF-') ? $bytes : null;
  }
}
