<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\Pph\AllyFile;
use SCM\Commercial\Pph\AllyPilot;
use SCM\Commercial\Pph\ClubPphService;

/** Club PPH › Piloto de revisión: la lista fija, la ventana para revisar a un aliado y las horas (AllyPilot). */
final class CommercialClubPphPilotView
{
  private const PILLS = ['por_revisar' => 'Por revisar', 'pendientes' => 'Falta algo', 'no_contactables' => 'No se pudo contactar', 'volver' => 'Toca volver a revisar', 'resueltas' => 'Resueltas', 'todas' => 'Todas'];
  private const TONES = ['resuelta' => 'cpph-tag--ok', 'pendiente' => 'cpph-tag--warn', 'no_contactable' => 'cpph-tag--off', 'repetida' => '', 'salio' => ''];

  private static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  private static function icon(string $name): string
  {
    return '<span class="material-symbols-outlined" aria-hidden="true">' . $name . '</span>';
  }

  private static function number(int $value): string
  {
    return number_format($value, 0, ',', '.');
  }

  /** @param array<int|string,string> $values */
  private static function select(string $name, array $values, string $current, string $empty, string $extra = ''): string
  {
    $html = '<select name="' . $name . '"' . $extra . '>' . ($empty !== '' ? '<option value="">' . self::e($empty) . '</option>' : '');
    foreach ($values as $value => $text) $html .= '<option value="' . self::e($value) . '"' . ((string) $value === $current ? ' selected' : '') . '>' . self::e($text) . '</option>';
    return $html . '</select>';
  }

  /** @param array<string,mixed> $view ClubPphService::pilot() */
  public static function page(array $view, string $nav): string
  {
    [$icon, $title, $help] = CommercialClubPphView::SECTIONS['piloto'];
    return '<section class="cqt cqt-page cst" data-cpph-page data-pilot-page><header class="cqt-head"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">' . $icon . '</span></span><div><p class="cqt-eyebrow">' . ($view['portafolio'] ? 'Mi portafolio · Club PPH' : 'Actividades comerciales · Club PPH') . '</p><h1>' . $title . '</h1><p>'
      . $help . ($view['mine'] ? ' Solo tus aliados.' : '') . '</p></div></header>' . $nav
      . ($view['guardada'] ? '<form class="cqt-filters cqt-list-filters" data-pilot-filters aria-label="Filtros del piloto"><input type="hidden" name="pl_estado" value="' . self::e($view['estado']) . '">' . ($view['portafolio'] ? '<input type="hidden" name="portafolio" value="1">' : '')
        . '<label class="cqt-field cqt-wide"><span>Buscar</span><input type="search" name="pl_q" value="' . self::e($view['q']) . '" placeholder="Nombre, tarjeta, teléfono o propiedad horizontal"></label>'
        . '<label class="cqt-field"><span>Grupo</span>' . self::select('pl_grupo', AllyPilot::TEXTS, $view['grupo'], 'Los tres') . '</label>'
        . '<div class="cqt-filter-actions"><button type="submit" class="cqt-primary">' . self::icon('filter_alt') . 'Filtrar</button><button type="button" class="cqt-secondary" data-pilot-clear>Limpiar</button></div></form>' : '')
      . '<div data-pilot-board aria-live="polite">' . self::board($view) . '</div></section>';
  }

  /** @param array<string,mixed> $view */
  public static function board(array $view): string
  {
    if (!$view['guardada']) return self::prepare($view);
    $html = self::calendar($view) . '<div class="cst-pills" role="group" aria-label="Cómo va la revisión">';
    foreach (self::PILLS as $key => $label) $html .= '<button type="button" class="cst-pill" data-pilot-state="' . $key . '" aria-pressed="' . ($view['estado'] === $key ? 'true' : 'false') . '">' . $label . ' <strong>' . self::number($view['conteos'][$key]) . '</strong></button>';
    $html .= '</div>';
    if ($view['filas'] === []) $html .= '<p class="cqt-empty">' . self::icon('task_alt') . ' No hay fichas aquí.</p>';
    else {
      $html .= '<div class="cqt-table-wrap"><table class="cqt-table"><thead><tr><th>Aliado</th><th>Propiedad horizontal</th><th>Qué falta hoy</th><th>Última revisión</th><th>Revista Esencia</th><th><span class="sr-only">Acciones</span></th></tr></thead><tbody>';
      foreach ($view['filas'] as $item) $html .= self::row($item, $view);
      $html .= '</tbody></table></div>';
      $pages = (int) ceil($view['total'] / $view['per_page']);
      if ($pages > 1) $html .= '<nav class="cqt-pager" aria-label="Páginas del piloto"><button type="button" class="cqt-secondary" data-pilot-page-to="' . ($view['page'] - 1) . '"' . ($view['page'] <= 1 ? ' disabled' : '') . '>Anterior</button><span>Página ' . $view['page'] . ' de ' . $pages . '</span><button type="button" class="cqt-secondary" data-pilot-page-to="' . ($view['page'] + 1) . '"' . ($view['page'] >= $pages ? ' disabled' : '') . '>Siguiente</button></nav>';
    }
    return $html . ($view['puede'] && $view['empezo'] ? self::hours($view) : '');
  }

  /** Antes de guardar la lista. @param array<string,mixed> $view */
  private static function prepare(array $view): string
  {
    $parts = [];
    foreach (AllyPilot::TEXTS as $key => $name) $parts[] = '<span class="cqt-chip"><strong>' . self::number($view['por_grupo'][$key]) . '</strong>' . $name . '</span>';
    return '<div class="cpph-pilot-card"><h2>Guardar la lista inicial</h2><p>Son las fichas que salían con «Información incompleta» y se registraron hasta el 26 de diciembre de 2026. Se guarda una sola vez: después no entra ni sale nadie, aunque la ficha se complete.</p>'
      . '<div class="cqt-chips"><span class="cqt-chip"><strong>' . self::number($view['candidatas']) . '</strong>fichas en total</span>' . implode('', $parts) . '</div>'
      . ($view['candidatas'] !== AllyPilot::EXPECTED ? '<p class="cpph-rule">' . self::icon('info') . '<span>El documento de gerencia habla de ' . AllyPilot::EXPECTED . '. Hoy salen ' . self::number($view['candidatas']) . ': una ficha que está en dos grupos cuenta una sola vez, y alguna pudo cambiar de conjunto o de barrio.</span></p>' : '')
      . ($view['puede'] && $view['equipo'] ? '<button type="button" class="cqt-primary" data-pilot-freeze="' . $view['candidatas'] . '">' . self::icon('lock') . 'Guardar la lista</button>' : '<p class="cqt-muted">La guarda quien tiene el permiso y ve los aliados de todo el equipo.</p>') . '</div>';
  }

  /** Desde cuándo cuentan los 30 días. @param array<string,mixed> $view */
  private static function calendar(array $view): string
  {
    $start = (int) $view['inicio'];
    $change = $view['puede'] && $view['equipo'] && !$view['hay_revisiones'];
    if ($start === 0 && !$change) return '<p class="cpph-rule">' . self::icon('event') . '<span>Falta decir desde qué día cuenta el piloto. Mientras tanto no se anotan revisiones.</span></p>';
    $text = $start === 0 ? 'Di desde qué día cuentan los ' . AllyPilot::DAYS . ' días. Hasta entonces no se anotan revisiones.' : ($view['empezo'] ? 'Empezó' : 'Empieza') . ' el ' . AllyPilot::shown($start) . '. La meta es haber revisado todas a más tardar el ' . AllyPilot::shown((int) $view['fin'] - 1) . '.';
    if (!$change) return '<p class="cpph-rule">' . self::icon('event') . '<span>' . $text . '</span></p>';
    return '<form class="cpph-pilot-card" data-pilot-start><p><strong>' . $text . '</strong></p><div class="cpph-pilot-inline"><label class="cqt-field"><span>Empieza el</span><input type="date" name="dia" required min="' . AllyPilot::CUT . '" value="' . ($start > 0 ? date('Y-m-d', $start) : '') . '"></label><button type="submit" class="cqt-secondary">' . self::icon('event') . ($start === 0 ? 'Guardar fecha' : 'Cambiar fecha') . '</button></div></form>';
  }

  /** @param array<string,mixed> $item @param array<string,mixed> $view */
  private static function row(array $item, array $view): string
  {
    $row = $item['fila'];
    $review = $item['revision'];
    if ($row === null) return '<tr><td data-label="Aliado" colspan="6"><span class="cqt-muted">La ficha ' . (int) $item['id'] . ' ya no existe en el Club. Sigue contando en la lista.</span></td></tr>';
    $text = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
    $last = '<span class="cqt-muted">Sin revisar</span>';
    if ($review !== null) {
      $next = (int) $review['proxima'];
      $last = '<span class="cqt-tag ' . self::TONES[$review['resultado']] . '">' . AllyPilot::RESULTS[$review['resultado']][0] . '</span><small>' . AllyPilot::shown((int) $review['fecha']) . ($next > 0 ? ' · volver el ' . AllyPilot::shown($next) : '') . '</small>' . ($review['nota'] !== '' ? '<small>' . self::e($review['nota']) . '</small>' : '');
    }
    $magazine = $item['revista'];
    $actions = $view['puede'] && $view['empezo'] ? '<button type="button" class="cqt-secondary cqt-small" data-pilot-review="' . (int) $item['id'] . '">' . self::icon('fact_check') . ($review === null ? 'Revisar' : 'Revisar otra vez') . '</button>' : '';
    if ($view['contactos']) $actions .= '<button type="button" class="cqt-secondary cqt-small" data-contact-manage="club_pph:' . (int) $item['id'] . '" data-scm-tip="Gestionar contacto" data-scm-tip-detail="La revista Esencia, una baja o una autorización">' . self::icon('contact_mail') . 'Contacto</button>';
    return '<tr><td data-label="Aliado"><strong>' . self::e($text('nombre') ?: 'Sin nombre') . '</strong><small>#' . self::e($text('tarjeta_bienvenida') ?: '—') . ' · ' . self::e($text('cargo') ?: 'Sin cargo') . '</small>' . ($text('activo') !== 'Si' ? '<span class="cqt-tag cpph-tag--off">Inactivo</span>' : '') . ($item['freno'] !== '' ? '<span class="cqt-tag cpph-tag--off">No contactar: ' . self::e(mb_strtolower($item['freno'], 'UTF-8')) . '</span>' : '') . '</td>'
      . '<td data-label="Propiedad horizontal"><strong>' . self::e($text('nombre_copropiedad') ?: 'Sin dato') . '</strong><small>' . self::e($text('barrio_copropiedad')) . '</small></td>'
      . '<td data-label="Qué falta hoy">' . ($item['faltan'] === [] ? '<span class="cqt-muted">Nada obligatorio' . ($review === null ? '; falta confirmarlo' : '') . '</span>' : self::e(ucfirst(AllyFile::sentence($item['faltan'], 4)))) . '</td>'
      . '<td data-label="Última revisión">' . $last . '</td>'
      . '<td data-label="Revista Esencia">' . ($magazine['estado'] === 'sin_decision' ? '<span class="cqt-muted">' . $magazine['texto'] . '</span>' : '<span class="cqt-tag' . ($magazine['estado'] === 'acepta' ? ' cpph-tag--ok' : '') . '">' . $magazine['texto'] . '</span>') . ($magazine['frenada'] !== '' ? '<small>Hoy no se le envía: ' . self::e(mb_strtolower($magazine['frenada'], 'UTF-8')) . '</small>' : '') . '</td>'
      . '<td data-label="Acciones"><div class="cqt-row-actions cst-row-actions cpph-row-actions">' . ($actions !== '' ? $actions : '<span class="cqt-muted">Solo consulta</span>') . '</div></td></tr>';
  }

  /** @param array<string,mixed> $view */
  private static function hours(array $view): string
  {
    $html = '<section class="cpph-pilot-card" aria-labelledby="cpph-hours"><h2 id="cpph-hours">Horas dedicadas</h2><p>Anota cuánto le dedicaste cada día. Cuentan cuando otra persona las confirma; sin horas confirmadas, ese indicador queda pendiente.</p>'
      . '<form class="cpph-pilot-inline" data-pilot-hours><label class="cqt-field"><span>Día</span><input type="date" name="dia" required min="' . date('Y-m-d', (int) $view['inicio']) . '" max="' . date('Y-m-d') . '" value="' . date('Y-m-d') . '"></label><label class="cqt-field"><span>Horas</span><input name="horas" inputmode="decimal" maxlength="5" required placeholder="Ej.: 2,5" autocomplete="off"></label><button type="submit" class="cqt-secondary">' . self::icon('schedule') . 'Anotar</button></form>';
    if ($view['horas'] !== []) {
      $html .= '<div class="cqt-table-wrap"><table class="cqt-table"><thead><tr><th>Día</th><th>Quién</th><th>Horas</th><th>Estado</th></tr></thead><tbody>';
      foreach ($view['horas'] as $row) {
        $html .= '<tr><td data-label="Día">' . AllyPilot::shown($row['dia']) . '</td><td data-label="Quién">' . self::e($row['quien']) . '</td><td data-label="Horas"><strong>' . rtrim(rtrim(number_format($row['horas'], 2, ',', '.'), '0'), ',') . '</strong></td><td data-label="Estado">'
          . ($row['confirmada'] ? '<span class="cqt-tag cpph-tag--ok">Confirmadas</span>' : ($view['equipo'] && $row['id_empleado'] !== $view['yo'] ? '<button type="button" class="cqt-secondary cqt-small" data-pilot-confirm="' . $row['id'] . '">' . self::icon('check') . 'Confirmar</button>' : '<span class="cqt-tag cpph-tag--warn">Por confirmar</span>')) . '</td></tr>';
      }
      $html .= '</tbody></table></div>';
    }
    return $html . '</section>';
  }

  /** La ventana de la revisión. @param array<string,mixed> $data ClubPphService::pilotForm() */
  public static function form(array $data): string
  {
    $row = $data['fila'];
    $file = $data['ficha'];
    $results = '';
    foreach (AllyPilot::RESULTS as $key => [$name, $help, $days]) $results .= '<label class="cpph-chip"><input type="radio" name="resultado" value="' . $key . '" data-help="' . self::e($help) . '" data-next="' . ($days > 0 ? date('Y-m-d', strtotime('+' . $days . ' days')) : '') . '"><span>' . $name . '</span></label>';
    $fields = '';
    foreach ($file['campos'] as $key => $field) if ($field['estado'] !== 'no_aplica') $fields .= self::field((string) $key, $field, $row, (bool) $data['corrige']);
    $building = $file['campos']['nombre_copropiedad']['estado'] !== 'no_aplica';
    $history = '';
    foreach ($data['historial'] as $i => $item) {
      $history .= '<li><strong>' . AllyPilot::RESULTS[$item['resultado']][0] . '</strong> · ' . $item['cuando'] . ' · ' . self::e($item['quien']) . ($item['corregidos'] !== '' ? ' · corrigió ' . self::e(AllyFile::sentence(explode(',', $item['corregidos']), 12)) : '') . ($item['nota'] !== '' ? '<small>' . self::e($item['nota']) . '</small>' : '')
        . ($i === 0 && (string) $item['id_empleado'] === $data['yo'] ? ' <button type="button" class="cqt-link" data-pilot-remove="' . (int) $row['_ID'] . '">Quitar, se anotó mal</button>' : '') . '</li>';
    }
    $source = static fn(array $values, string $name, string $label, string $empty): string => '<div class="cpph-field"><label for="pl-' . $name . '">' . $label . '</label>' . self::select($name, $values, '', $empty, ' id="pl-' . $name . '"') . '</div>';
    return '<form class="csg cpph-form cpph-form--dialog" data-pilot-form novalidate><input type="hidden" name="id" value="' . (int) $row['_ID'] . '"><input type="hidden" name="token" value="' . bin2hex(random_bytes(16)) . '">'
      . '<header class="cqt-viewer-head"><div><p class="cqt-eyebrow">Piloto del Club PPH</p><h2 id="cpph-form-title">Revisar a ' . self::e(trim((string) $row['nombre']) ?: 'un aliado') . ' · tarjeta #' . self::e(trim((string) $row['tarjeta_bienvenida'])) . '</h2></div><button type="button" class="cqt-icon" data-cpph-close aria-label="Cerrar">' . self::icon('close') . '</button></header><div class="cpph-form-body">'
      . ($data['freno'] !== '' ? '<p class="csg-error">No lo contactes: ' . self::e(mb_strtolower($data['freno'], 'UTF-8')) . '. Revisa en Bajas y pausas qué pidió.</p>' : '')
      . ($history !== '' ? '<details class="cpph-file"><summary>Revisiones anteriores (' . count($data['historial']) . ')</summary><ul class="cpph-pilot-history">' . $history . '</ul></details>' : '')
      . '<fieldset class="csg-section"><legend><span>1</span> ¿Cómo quedó?</legend><div class="cpph-chips" role="radiogroup" aria-label="Cómo quedó">' . $results . '</div><p class="csg-help" data-pilot-help>Abrir esta ventana no cuenta como revisión.</p></fieldset>'
      . '<fieldset class="csg-section" data-pilot-spoke hidden><legend><span>2</span> Dato por dato</legend><p class="csg-help">Marca lo que confirmó.' . ($data['corrige'] ? ' Si lo cambias aquí, se corrige en su ficha.' : ' Para corregir un dato hace falta el permiso de editar aliados.') . ' Lo que prefiera no decir no afecta sus puntos ni sus beneficios.</p><div class="cpph-pilot-fields">' . $fields . '</div>'
      . '<datalist id="pl-barrios">' . implode('', array_map(static fn(string $name): string => '<option value="' . self::e($name) . '"></option>', $data['barrios'])) . '</datalist></fieldset>'
      . '<fieldset class="csg-section" data-pilot-spoke hidden><legend><span>3</span> Dónde trabaja y cómo se le encuentra</legend><div class="csg-grid">'
      . ($building ? $source(['sigue' => 'Sí, trabaja ahí', 'no' => 'No, ya no trabaja ahí'], 'vinculo', '¿Trabaja en esa propiedad horizontal?', 'Elige una opción') : '')
      . $source(AllyPilot::CHANNELS, 'canal', '¿Por dónde se le encuentra?', 'Elige una opción') . $source(AllyPilot::SOURCES, 'fuente', '¿Cómo hablaste con él o ella? *', 'Elige una opción')
      . '<div class="cpph-field"><label for="pl-referencia">Dónde quedó *</label><input id="pl-referencia" name="referencia" maxlength="80" autocomplete="off" placeholder="Ej.: chat del 28 de diciembre"></div></div></fieldset>'
      . '<fieldset class="csg-section" data-pilot-rest hidden><legend><span data-pilot-last>4</span> Para cerrar</legend><div class="csg-grid">'
      . '<div class="cpph-field" data-pilot-twin hidden><label for="pl-tarjeta">Tarjeta de la otra ficha *</label><input id="pl-tarjeta" name="tarjeta" inputmode="numeric" maxlength="10" autocomplete="off"></div>'
      . '<div class="cpph-field" data-pilot-next hidden><label for="pl-proxima">Volver a revisarla el *</label><input type="date" id="pl-proxima" name="proxima" min="' . date('Y-m-d', strtotime('+1 day')) . '"></div>'
      . '<div class="cpph-field csg-full"><label for="pl-nota" data-pilot-note>Nota</label><textarea id="pl-nota" name="nota" rows="2" maxlength="300"></textarea></div></div>'
      . '<p class="csg-help">La revista Esencia se pregunta aparte, con el botón Contacto. No es condición para nada de esto.</p></fieldset>'
      . '<p class="csg-error" data-cpph-error role="alert" hidden></p></div>'
      . '<footer class="cpph-form-foot"><p>No le llega ningún mensaje al aliado.</p><button type="button" class="csg-secondary" data-cpph-close>Cancelar</button><button type="submit" class="csg-primary" data-cpph-submit>' . self::icon('save') . 'Guardar revisión</button></footer></form>';
  }

  /** @param array{nombre:string,clase:string,estado:string} $field @param array<string,mixed> $row */
  private static function field(string $key, array $field, array $row, bool $edit): string
  {
    $value = AllyPilot::display($key, $row);
    $lock = $edit ? '' : ' disabled';
    $attrs = ' data-pilot-value aria-label="' . self::e($field['nombre']) . '"' . $lock;
    $input = match ($key) {
      'cargo' => self::select('', array_combine(ClubPphService::CARGOS, ClubPphService::CARGOS), $value, 'Sin dato', $attrs),
      'sexo' => self::select('', array_combine(ClubPphService::SEXOS, ClubPphService::SEXOS), $value, 'Sin dato', $attrs),
      default => '<input value="' . self::e($value) . '" autocomplete="off" maxlength="150"' . match ($key) { 'cumpleanos' => ' type="date" max="' . date('Y-m-d') . '"', 'telefono', 'documento' => ' inputmode="numeric"', 'correo' => ' type="email"', 'barrio_residencia', 'barrio_copropiedad' => ' list="pl-barrios"', default => '' } . $attrs . '>',
    };
    $missing = in_array($field['estado'], AllyFile::MISSING, true);
    $states = AllyFile::rules()['estados'];
    return '<div class="cpph-pilot-field" data-pilot-field="' . $key . '" data-was="' . self::e($value) . '"><div><strong>' . self::e($field['nombre']) . '</strong><small class="' . ($missing && $field['clase'] !== 'opcional' ? 'is-warn' : '') . '">' . self::e($states[$field['estado']]) . ($field['clase'] === 'opcional' ? ' · opcional' : '') . '</small></div>' . $input
      . '<label class="cqt-check"><input type="checkbox" value="confirmado"> Lo confirmó</label>'
      . ($missing && $field['clase'] !== 'indispensable' ? '<label class="cqt-check"><input type="checkbox" value="prefiere_no_informar"> Prefiere no decirlo</label>' : '') . '</div>';
  }
}
