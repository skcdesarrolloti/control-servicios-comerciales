<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\Quality\QualitySurvey;

/** Encuesta al cliente (public/encuesta.php): pensada para el celular y sin JavaScript. Trata al cliente de usted. */
final class PublicSurveyView
{
  private static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  /**
   * @param array<string,mixed>|null $row null: solo el mensaje (gracias, vencida…)
   * @param array<string,mixed> $values Lo que ya había marcado, si faltó algo.
   */
  public static function render(?array $row, string $message, bool $done, array $values, string $css, string $logo): string
  {
    $html = '<!doctype html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
      . '<title>¿Cómo fue su atención? · SKC SuCasa Inmobiliaria</title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
      . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&amp;display=swap"><link rel="stylesheet" href="' . self::e($css) . '"></head><body>'
      . '<header class="sv-top">' . (str_starts_with($logo, 'https://') ? '<img src="' . self::e($logo) . '" alt="SKC SuCasa Inmobiliaria">' : '') . '<span>SKC SuCasa Inmobiliaria</span></header><main class="sv-wrap">';
    if ($row === null) {
      return $html . '<section class="sv-card sv-done"><span class="sv-mark' . ($done ? '' : ' is-off') . '" aria-hidden="true">' . ($done ? '✓' : '!') . '</span><h1>' . ($done ? '¡Recibido!' : 'Encuesta no disponible') . '</h1><p role="status">' . self::e($message) . '</p></section></main></body></html>';
    }
    $html .= '<h1>¿Cómo fue su atención?</h1><p class="sv-lead">Son preguntas cortas sobre su tarea <strong>#' . (int) $row['id_tarea'] . '</strong>. Sus respuestas llegan al equipo de calidad y no las ve su consultor/a. Responder es voluntario y no cambia su trámite.</p>'
      . ($message !== '' ? '<p class="sv-error" role="alert">' . self::e($message) . '</p>' : '') . '<form method="post">';
    foreach (QualitySurvey::questions((string) $row['accion'], (int) $row['id']) as $key => [$question, $options]) {
      $html .= '<fieldset class="sv-card"><legend>' . self::e($question) . '</legend><div class="sv-options' . (count($options) <= 4 ? ' is-short' : '') . '">';
      foreach ($options as $value => $label) {
        $html .= '<label><input type="radio" name="' . $key . '" value="' . self::e($value) . '" required' . (($values[$key] ?? '') === (string) $value ? ' checked' : '') . '><span>' . self::e($label) . '</span></label>';
      }
      $html .= '</div></fieldset>';
    }
    $comment = is_string($values['comentario'] ?? null) ? $values['comentario'] : '';
    return $html . '<label class="sv-card sv-comment"><span>¿Quiere contarnos algo más? <small>(opcional)</small></span><textarea name="comentario" rows="4" maxlength="' . QualitySurvey::MAX_COMMENT . '">' . self::e($comment) . '</textarea></label>'
      . '<button type="submit">Enviar mi opinión</button></form></main></body></html>';
  }
}
