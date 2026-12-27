<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\Contact\ContactRestrictions;

/** Notificaciones › Bajas y pausas: quién no recibe publicidad, por qué, desde cuándo y cómo se supo (ContactRestrictions). */
final class ContactRestrictionsView
{
  private const STATES = ['vigentes' => 'Vigentes', 'revisar' => 'Por revisar', 'datos' => 'Piden eliminar sus datos', 'quitadas' => 'Quitadas'];

  private static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  private static function icon(string $name): string
  {
    return '<span class="material-symbols-outlined" aria-hidden="true">' . $name . '</span>';
  }

  /** @param array<string,mixed> $listing ContactRestrictions::listing() */
  public static function page(array $listing, bool $can): string
  {
    $options = '<option value="">Todos</option>';
    foreach (ContactRestrictions::REASONS as $key => [$label]) $options .= '<option value="' . $key . '"' . ($listing['motivo'] === $key ? ' selected' : '') . '>' . self::e($label) . '</option>';
    return '<section class="cqt cqt-page cst" data-contact-page><header class="cqt-head"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">do_not_disturb_on</span></span><div><p class="cqt-eyebrow">Notificaciones</p><h1>Bajas y pausas</h1>'
      . '<p>Quién no quiere publicidad, quién pidió una pausa y qué números están equivocados. Se registra una vez y vale en todas las listas. Las respuestas y los avisos de servicio no se frenan.</p></div>'
      . ($can ? '<button type="button" class="cqt-primary" data-contact-manage="">' . self::icon('add') . 'Registrar</button>' : '') . '</header>'
      . '<form class="cqt-filters cqt-list-filters" data-contact-filters aria-label="Filtros de bajas y pausas"><input type="hidden" name="bj_estado" value="' . $listing['estado'] . '">'
      . '<label class="cqt-field cqt-wide"><span>Buscar</span><input type="search" name="bj_q" value="' . self::e($listing['q']) . '" placeholder="Nombre, celular, correo o documento"></label>'
      . '<label class="cqt-field"><span>Qué pasó</span><select name="bj_motivo">' . $options . '</select></label>'
      . '<div class="cqt-filter-actions"><button type="submit" class="cqt-primary">' . self::icon('filter_alt') . 'Filtrar</button><button type="button" class="cqt-secondary" data-contact-clear>Limpiar</button></div></form>'
      . '<div data-contact-list aria-live="polite">' . self::results($listing, $can) . '</div></section>';
  }

  /** @param array<string,mixed> $listing */
  public static function results(array $listing, bool $can): string
  {
    $html = '<div class="cst-pills" role="group" aria-label="Estado">';
    foreach (self::STATES as $key => $label) {
      $html .= '<button type="button" class="cst-pill" data-contact-state="' . $key . '" aria-pressed="' . ($listing['estado'] === $key ? 'true' : 'false') . '">' . $label . ' <strong>' . number_format((int) $listing['conteos'][$key], 0, ',', '.') . '</strong></button>';
    }
    $html .= '</div>';
    if ($listing['estado'] === 'revisar') $html .= '<p class="cpph-rule">' . self::icon('info') . '<span>Pausas que ya se cumplieron y datos en duda. Siguen sin recibir publicidad hasta que alguien los revise y los quite.</span></p>';
    if ($listing['estado'] === 'datos') $html .= '<p class="cpph-rule">' . self::icon('info') . '<span>Ya no se les escribe. La eliminación de sus datos la tramita el responsable de protección de datos.</span></p>';
    if ($listing['filas'] === []) {
      return $html . '<p class="cqt-empty">' . self::icon('task_alt') . ' No hay registros aquí.</p>';
    }
    $gone = $listing['estado'] === 'quitadas';
    $html .= '<div class="cqt-table-wrap"><table class="cqt-table"><thead><tr><th>Persona</th><th>Qué pasó</th><th>Cómo se supo</th><th>Desde</th><th>' . ($gone ? 'Por qué se quitó' : 'Hasta') . '</th>' . ($can && !$gone ? '<th><span class="sr-only">Acciones</span></th>' : '') . '</tr></thead><tbody>';
    foreach ($listing['filas'] as $row) {
      $html .= '<tr><td data-label="Persona"><strong>' . self::e($row['nombre'] ?: 'Sin nombre') . '</strong><small class="cpph-mail">' . self::e($row['datos']) . '</small></td>'
        . '<td data-label="Qué pasó"><span class="cqt-tag ccr-tag' . ($row['revisar'] ? ' is-review' : '') . '">' . self::e($row['texto']) . '</span><small>' . self::e($row['detalle']) . '</small></td>'
        . '<td data-label="Cómo se supo">' . self::e($row['fuente']) . ($row['referencia'] !== '' ? '<small>' . self::e($row['referencia']) . '</small>' : '') . '</td>'
        . '<td data-label="Desde" class="cpph-nowrap">' . self::e($row['desde']) . '<small>' . self::e($row['quien']) . '</small></td>'
        . '<td data-label="' . ($gone ? 'Por qué se quitó' : 'Hasta') . '">' . ($gone ? self::e($row['quitada']) : ($row['hasta'] !== '' ? self::e($row['hasta']) . ($row['revisar'] ? '<small>Ya se cumplió</small>' : '') : 'Sin fecha')) . '</td>'
        . ($can && !$gone ? '<td data-label="Acciones"><button type="button" class="cqt-secondary cqt-small" data-contact-lift="' . (int) $row['id'] . '" data-contact-consent="' . ($row['pide_autorizacion'] ? '1' : '') . '" data-contact-name="' . self::e($row['nombre'] ?: $row['datos']) . '">' . self::icon('undo') . 'Quitar</button></td>' : '') . '</tr>';
    }
    $html .= '</tbody></table></div>';
    $pages = (int) ceil($listing['total'] / $listing['per_page']);
    if ($pages > 1) {
      $page = $listing['page'];
      $html .= '<nav class="cqt-pager" aria-label="Páginas"><button type="button" class="cqt-secondary" data-contact-page-to="' . ($page - 1) . '"' . ($page <= 1 ? ' disabled' : '') . '>Anterior</button><span>Página ' . $page . ' de ' . $pages . '</span><button type="button" class="cqt-secondary" data-contact-page-to="' . ($page + 1) . '"' . ($page >= $pages ? ' disabled' : '') . '>Siguiente</button></nav>';
    }
    return $html;
  }
}
