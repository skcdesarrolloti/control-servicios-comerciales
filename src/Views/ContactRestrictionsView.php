<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\Contact\ContactRestrictions;

/** Notificaciones › Bajas y pausas: quién no recibe publicidad, por qué, desde cuándo y cómo se supo (ContactRestrictions). */
final class ContactRestrictionsView
{
  private const STATES = ['vigentes' => 'No reciben publicidad', 'revisar' => 'Por revisar', 'autorizados' => 'Autorizaron', 'datos' => 'Solicitudes de datos', 'quitadas' => 'Quitadas'];
  private const DEADLINES = ['en_plazo' => ['En plazo', 'cpph-tag--ok'], 'por_vencer' => ['Por vencer', 'cpph-tag--warn'], 'vencida' => ['Vencida', 'cpph-tag--off'], 'respondida' => ['Respondida', '']];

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
      . '<p>Quién no quiere publicidad, quién la autorizó con prueba y quién pidió algo sobre sus datos. Se registra una vez y vale en todas las listas. Las respuestas y los avisos de servicio no se frenan.</p></div>'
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
    if ($listing['estado'] === 'datos') $html .= '<p class="cpph-rule">' . self::icon('info') . '<span>Tienen un plazo de ley para responderse. El panel no borra ni cambia datos: aquí queda qué se decidió y qué se le respondió a la persona.</span></p>';
    if ($listing['estado'] === 'autorizados') $html .= '<p class="cpph-rule">' . self::icon('info') . '<span>Solo cuentan para los envíos si su prueba vale según gerencia y no tienen una baja.</span></p>';
    if ($listing['filas'] === []) {
      return $html . '<p class="cqt-empty">' . self::icon('task_alt') . ' No hay registros aquí.</p>';
    }
    if ($listing['estado'] === 'datos') return $html . self::requests($listing['filas'], $can);
    if ($listing['estado'] === 'autorizados') return $html . self::permissions($listing['filas'], $can) . self::pager($listing);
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
    return $html . '</tbody></table></div>' . self::pager($listing);
  }

  /** @param list<array<string,mixed>> $rows ContactPermissions::listing() */
  private static function permissions(array $rows, bool $can): string
  {
    $html = '<div class="cqt-table-wrap"><table class="cqt-table"><thead><tr><th>Persona</th><th>Qué autorizó</th><th>Prueba</th><th>Desde</th>' . ($can ? '<th><span class="sr-only">Acciones</span></th>' : '') . '</tr></thead><tbody>';
    foreach ($rows as $row) {
      $html .= '<tr><td data-label="Persona"><strong>' . self::e($row['nombre'] ?: 'Sin nombre') . '</strong><small class="cpph-mail">' . self::e($row['datos']) . '</small></td>'
        . '<td data-label="Qué autorizó">' . self::e($row['mensajes']) . '<small>Por ' . self::e($row['medios']) . '</small></td>'
        . '<td data-label="Prueba">' . self::e($row['prueba']) . '<small>' . self::e($row['referencia'] . ($row['texto'] !== '' ? ' · texto ' . $row['texto'] : '')) . '</small>' . ($row['vale'] ? '' : '<span class="cqt-tag cpph-tag--warn">No vale para enviar</span>') . '</td>'
        . '<td data-label="Desde" class="cpph-nowrap">' . self::e($row['cuando']) . '<small>' . self::e($row['quien']) . '</small></td>'
        . ($can ? '<td data-label="Acciones"><button type="button" class="cqt-secondary cqt-small" data-contact-void="' . (int) $row['id'] . '" data-contact-name="' . self::e($row['nombre'] ?: $row['datos']) . '">' . self::icon('block') . 'Anular</button></td>' : '') . '</tr>';
    }
    return $html . '</tbody></table></div>';
  }

  /** @param list<array<string,mixed>> $rows DataRequests::listing() */
  private static function requests(array $rows, bool $can): string
  {
    $html = '<div class="cqt-table-wrap"><table class="cqt-table"><thead><tr><th>Radicado</th><th>Persona</th><th>Qué pidió</th><th>Se responde a más tardar</th>' . ($can ? '<th><span class="sr-only">Acciones</span></th>' : '') . '</tr></thead><tbody>';
    foreach ($rows as $row) {
      [$label, $tone] = self::DEADLINES[$row['estado']];
      $open = $row['estado'] !== 'respondida';
      $html .= '<tr><td data-label="Radicado" class="cpph-nowrap"><strong>' . self::e($row['radicado']) . '</strong><small>Recibida ' . self::e($row['recibida']) . '</small></td>'
        . '<td data-label="Persona"><strong>' . self::e($row['nombre'] ?: 'Sin nombre') . '</strong><small class="cpph-mail">' . self::e($row['datos']) . '</small></td>'
        . '<td data-label="Qué pidió">' . self::e($row['tipo']) . '<small>' . self::e($row['detalle']) . '</small></td>'
        . '<td data-label="Se responde a más tardar">' . ($open ? self::e($row['vence']) . ($row['prorrogada'] ? '<small>Con prórroga</small>' : '') : '') . ' <span class="cqt-tag ' . $tone . '">' . $label . '</span>' . ($open ? '' : '<small>' . self::e($row['respuesta']) . '</small>') . '</td>'
        . ($can ? '<td data-label="Acciones"><div class="cqt-row-actions">' . ($open ? '<button type="button" class="cqt-primary cqt-small" data-request-answer="' . (int) $row['id'] . '" data-contact-name="' . self::e($row['radicado']) . '">' . self::icon('reply') . 'Responder</button>'
          . ($row['prorrogada'] || $row['estado'] === 'vencida' ? '' : '<button type="button" class="cqt-secondary cqt-small" data-request-extend="' . (int) $row['id'] . '" data-contact-name="' . self::e($row['radicado']) . '">' . self::icon('more_time') . 'Prórroga</button>') : '') . '</div></td>' : '') . '</tr>';
    }
    return $html . '</tbody></table></div>';
  }

  /** @param array<string,mixed> $listing */
  private static function pager(array $listing): string
  {
    $html = '';
    $pages = (int) ceil($listing['total'] / $listing['per_page']);
    if ($pages > 1) {
      $page = $listing['page'];
      $html .= '<nav class="cqt-pager" aria-label="Páginas"><button type="button" class="cqt-secondary" data-contact-page-to="' . ($page - 1) . '"' . ($page <= 1 ? ' disabled' : '') . '>Anterior</button><span>Página ' . $page . ' de ' . $pages . '</span><button type="button" class="cqt-secondary" data-contact-page-to="' . ($page + 1) . '"' . ($page >= $pages ? ' disabled' : '') . '>Siguiente</button></nav>';
    }
    return $html;
  }
}
