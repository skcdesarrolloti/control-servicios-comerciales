<?php

declare(strict_types=1);

namespace SCM\Views\Promotion;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Segments\SegmentRules;
use SCM\Core\Auth;
use SCM\Core\Database;

/**
 * Promoción › Segmentos: las reglas guardadas del equipo y cuántas personas cumple cada una hoy, según Reportes. No muestra quiénes
 * son ni permite escribirles.
 */
final class SegmentsView
{
  private const MOTIVES = ['sin_autorizacion_probada' => 'Sin autorización con prueba', 'sin_canal' => 'Sin celular ni correo', 'dijo_que_no' => 'Dijeron que no', 'en_pausa' => 'En pausa', 'dato_por_revisar' => 'Dato por revisar', 'destino_compartido' => 'Celular o correo compartido'];

  /** @return array<string,mixed> */
  public static function context(CommercialAccessPolicy $policy, Database $db): array
  {
    $people = array_column($db->getResults('SELECT TRIM(id_empleado) AS id, nombre FROM `' . $db->table('jet_cct_funcionarios') . '`'), 'nombre', 'id');
    return ['segmentos' => (new SegmentRules($db))->all(), 'personas' => $people, 'puede' => $policy->canAct(SegmentRules::ACTION), 'admin' => $policy->canManage(), 'yo' => trim(Auth::employeeId())];
  }

  /** @param array<string,mixed> $c */
  public static function render(array $c): string
  {
    $rows = '';
    foreach ($c['segmentos'] as $s) $rows .= self::card($s, $c);
    return PromotionUi::hero('groups', 'Segmentos', 'Arma un grupo de personas por lo que las une y mira cuántas son hoy. Aquí se guarda la regla, no las personas: cada consulta se calcula de nuevo.')
      . '<div class="cpr-live" data-cpr-live role="status" aria-live="polite"></div>'
      . ($c['puede'] ? '<div class="cpr-toolbar"><p class="cpr-help">Solo se ven totales. Un segmento no envía nada.</p><div class="cpr-toolbar__actions"><button type="button" class="cpr-primary" data-seg-open=""><span class="material-symbols-outlined" aria-hidden="true">add</span>Nuevo segmento</button></div></div>' : '')
      . ($rows !== '' ? '<div class="cpr-seg-list">' . $rows . '</div>' : '<section class="cpr-card"><p class="cpr-empty">Todavía no hay segmentos guardados.</p></section>')
      . '<dialog class="cpr-dialog is-wide" data-seg-dialog></dialog>';
  }

  /** @param array<string,mixed> $s @param array<string,mixed> $c */
  private static function card(array $s, array $c): string
  {
    $mine = $c['puede'] && ($c['admin'] || $s['propietario'] === $c['yo']);
    $paused = $s['estado'] === 'pausado';
    $data = ' data-seg-id="' . $s['id'] . '" data-seg-version="' . $s['version'] . '" data-seg-name="' . PromotionUi::e($s['nombre']) . '"';
    $button = static fn(string $do, string $text): string => '<button type="button" class="cpr-ghost is-small" data-seg-' . $do . $data . '>' . $text . '</button>';
    return '<section class="cpr-card" data-seg-card><div class="cpr-card__head cpr-card__head--split"><div><h2>' . PromotionUi::e($s['nombre']) . ' <span class="cpr-chip' . ($paused ? ' is-archived' : '') . '">' . SegmentRules::STATES[$s['estado']] . '</span></h2><p>' . PromotionUi::e($s['descripcion']) . '</p>'
      . '<p>Versión ' . $s['version'] . ' · ' . PromotionUi::e(PromotionUi::day(date('Y-m-d', $s['fecha']))) . ' · De ' . PromotionUi::e($c['personas'][$s['propietario']] ?? 'un funcionario') . ($paused && $s['motivo'] !== '' ? ' · Pausado: ' . PromotionUi::e($s['motivo']) : '') . '</p></div>'
      . '<div class="cpr-toolbar__actions">' . ($paused ? '' : '<button type="button" class="cpr-primary is-small" data-seg-query' . $data . '>Ver cuántos son</button>')
      . ($c['puede'] ? '<button type="button" class="cpr-ghost is-small" data-seg-open="' . $s['id'] . '" data-seg-copy="1">Copiar</button>' : '')
      . ($mine ? '<button type="button" class="cpr-ghost is-small" data-seg-open="' . $s['id'] . '">Editar</button>' . ($paused ? $button('resume', 'Reactivar') : $button('pause', 'Pausar')) . $button('archive', 'Archivar') : '') . '</div></div><div data-seg-result></div></section>';
  }

  /** La ventana para armar la regla. @param array<string,mixed> $catalog SegmentSource::catalog() @param array<string,mixed>|null $s segmento que se edita o se copia */
  public static function form(array $catalog, ?array $s, bool $copy): string
  {
    $rule = $s['regla'] ?? [];
    $value = static fn(string $key): string => (string) ($rule[$key] ?? '');
    $has = static fn(string $key): array => array_map('trim', explode(',', $value($key)));
    $options = static function (string $key, string $empty) use ($catalog, $has): string {
      $html = $empty !== '' ? '<option value="">' . $empty . '</option>' : '';
      foreach ((array) ($catalog['opciones'][$key] ?? []) as $item) $html .= '<option value="' . PromotionUi::e($item['valor']) . '"' . (in_array((string) $item['valor'], $has($key), true) ? ' selected' : '') . '>' . PromotionUi::e($item['nombre']) . '</option>';
      return $html;
    };
    $one = static fn(string $key, string $label, string $empty): string => '<label class="cpr-field"><span class="cpr-label">' . $label . '</span><select name="' . $key . '">' . $options($key, $empty) . '</select></label>';
    $many = static fn(string $key, string $label, string $hint): string => '<label class="cpr-field"><span class="cpr-label">' . $label . '</span><select name="' . $key . '" multiple data-placeholder="' . $hint . '">' . $options($key, '') . '</select></label>';
    $text = static fn(string $key, string $label, string $hint, string $extra = ''): string => '<label class="cpr-field"><span class="cpr-label">' . $label . '</span><input name="' . $key . '" value="' . PromotionUi::e($value($key)) . '" placeholder="' . $hint . '" autocomplete="off"' . $extra . '></label>';
    $number = ' inputmode="numeric" maxlength="16"';
    $groups = '';
    foreach ($catalog['segmentos'] as $group) {
      $off = $group['estado'] === 'pendiente';
      $groups .= '<label class="cpr-check"' . ($off ? '' : ' title="' . PromotionUi::e($group['regla']) . '"') . '><input type="checkbox" name="segmentos" value="' . (int) $group['numero'] . '"' . (in_array((string) $group['numero'], $has('segmentos'), true) ? ' checked' : '') . ($off ? ' disabled' : '') . '><span>' . PromotionUi::e($group['nombre']) . ($off ? ' <small>(falta el dato)</small>' : '') . '</span></label>';
    }
    $edit = $s !== null && !$copy;
    return '<form method="dialog" data-seg-form novalidate><input type="hidden" name="token" value="' . bin2hex(random_bytes(16)) . '">' . ($edit ? '<input type="hidden" name="id" value="' . (int) $s['id'] . '"><input type="hidden" name="version" value="' . (int) $s['version'] . '">' : '')
      . '<div class="cpr-dialog__head"><h2>' . ($edit ? 'Editar segmento' : 'Nuevo segmento') . '</h2><button type="button" class="cpr-ghost is-small" data-seg-close>Cerrar</button></div>'
      . '<div class="cpr-dialog__grid"><label class="cpr-field is-wide"><span class="cpr-label">Nombre *</span><input name="nombre" maxlength="80" autocomplete="off" value="' . PromotionUi::e($s === null ? '' : ($copy ? mb_substr('Copia de ' . $s['nombre'], 0, 80, 'UTF-8') : $s['nombre'])) . '" placeholder="Ej.: Propietarios de Manga con canon alto"></label>'
      . '<fieldset class="cpr-pop-lines is-wide"><legend>¿A quiénes? * <small>Está en cualquiera de los que marques</small></legend><div class="cpr-seg-groups">' . $groups . '</div></fieldset>'
      . '<h3 class="cpr-seg-title is-wide">Dónde <small>Todo lo que sigue se cumple a la vez, en el mismo inmueble</small></h3>'
      . $many('barrios', 'Barrios', 'Todos') . $many('rutas', 'Rutas', 'Todas') . $text('edificio', 'Conjunto o edificio', 'Parte del nombre', ' maxlength="80"') . $one('relacion', 'Qué tiene que ver con el barrio', 'Cualquiera')
      . '<h3 class="cpr-seg-title is-wide">Con qué inmueble</h3>'
      . $one('linea', 'Negocio', 'Cualquiera') . $many('tipos', 'Tipo de inmueble', 'Todos') . $many('destinaciones', 'Uso', 'Todos') . $many('estratos', 'Estrato', 'Todos')
      . $text('area_min', 'Área desde (m²)', 'Ej.: 60', $number) . $text('area_max', 'Área menor que (m²)', 'Ej.: 120', $number)
      . $one('valor_de', 'Valor de', 'Elige cuál') . $text('valor_min', 'Desde ($)', 'Ej.: 3.000.000', $number) . $text('valor_max', 'Menor que ($)', 'Ej.: 6.000.000', $number)
      . '<h3 class="cpr-seg-title is-wide">Cómo es la persona</h3>'
      . $one('recencia', 'Nos llamó o abrió una tarea', 'En cualquier fecha') . $one('historial', 'Historial', 'Cualquiera') . $one('canal', 'Tiene este medio', 'Cualquiera')
      . $one('periodo', 'Los grupos «nuevos» cuentan desde', '') . $one('finalidad', 'Para qué se les escribiría', '') . '</div>'
      . '<p class="cpr-alert is-error" data-seg-error role="alert" hidden></p><div data-seg-result></div>'
      . '<div class="cpr-dialog__foot"><button type="button" class="cpr-ghost" data-seg-preview>Ver cuántos son</button><button type="submit" class="cpr-primary" value="save">Guardar</button></div></form>';
  }

  /** Cuántas personas cumplen la regla. @param array<string,mixed> $r respuesta de Reportes */
  public static function results(array $r): string
  {
    $n = static fn(mixed $value): string => $value === null ? 'Menos de 5' : PromotionUi::number((int) $value);
    $s = $r['seleccion'] ?? null;
    if (!is_array($s)) return '<p class="cpr-alert">Los grupos que elegiste todavía no se pueden contar: ninguna fuente guarda ese dato.</p>';
    if ($s['identidades'] === null) return '<p class="cpr-alert">Son menos de 5 personas. Para que no se sepa quiénes son, no se muestra la cifra: quita alguna condición.</p>';
    if ((int) $s['identidades'] === 0) $html = '<p class="cpr-empty">Hoy nadie cumple esta regla.</p>';
    else {
      $known = $s['personas_resueltas'] === null || $s['organizaciones'] === null ? null : $s['personas_resueltas'] + $s['organizaciones'];
      $html = '<div class="cpr-stats">' . PromotionUi::stat('Personas distintas', $n($s['identidades']), 'Al ' . PromotionUi::day((string) $r['corte']))
        . PromotionUi::stat('Con documento', $n($known), 'De ellas, ' . mb_strtolower($n($s['organizaciones']), 'UTF-8') . ' empresas') . PromotionUi::stat('Por verificar', $n($s['por_verificar']), 'Un celular, un correo o una ficha sin documento')
        . PromotionUi::stat('Se les puede escribir', $n($s['habilitados_unicos']), 'Autorizaron y quedó la prueba') . '</div>';
      $why = [];
      foreach ((array) ($s['motivos'] ?? []) as $key => $count) $why[] = (self::MOTIVES[$key] ?? $key) . ': ' . mb_strtolower($n($count), 'UTF-8');
      if ($why !== []) $html .= '<p class="cpr-note"><span class="material-symbols-outlined" aria-hidden="true">mail_lock</span><span>A quiénes no y por qué. ' . PromotionUi::e(implode(' · ', $why)) . '.</span></p>';
    }
    $groups = [];
    foreach ((array) ($r['por_segmento'] ?? []) as $group) $groups[] = $group['nombre'] . ': ' . ($group['estado'] === 'pendiente' ? 'falta el dato' : mb_strtolower($n($group['identidades']), 'UTF-8'));
    if (count($groups) > 1) $html .= '<p class="cpr-note"><span class="material-symbols-outlined" aria-hidden="true">groups</span><span>' . PromotionUi::e(implode(' · ', $groups)) . '. Quien está en dos cuenta una vez.</span></p>';
    $missing = [];
    foreach ((array) ($r['sin_dato'] ?? []) as $item) if ($item['identidades'] !== 0) $missing[] = mb_strtolower((string) $item['nombre'], 'UTF-8') . ' (' . mb_strtolower($n($item['identidades']), 'UTF-8') . ')';
    if ($missing !== []) $html .= '<p class="cpr-note"><span class="material-symbols-outlined" aria-hidden="true">help</span><span>Hay personas que cumplen lo demás, pero su registro no dice: ' . PromotionUi::e(implode(', ', $missing)) . '. No entran en la cuenta.</span></p>';
    return $html;
  }
}
