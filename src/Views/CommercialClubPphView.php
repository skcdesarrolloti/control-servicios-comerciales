<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\Pph\AllyBuildings;
use SCM\Commercial\Pph\AllyFile;
use SCM\Commercial\Pph\ClubPphRecordsService;
use SCM\Commercial\Pph\ClubPphService;

/**
 * Registros › Club PPH, Mi portafolio › Mis Club PPH, la página Registrar aliado (Registrar › Club PPH, subpestaña
 * registrar) y la ventana para editar un aliado.
 * Mismo diseño que Hojas de cierre y Mandatos (clases cqt/cst de commercial-unified.css). Copia del listado de la página
 * mi-cuenta/club-pph de WordPress (filtros, columnas y "Agregar al fondo") y del formulario actores/club-pph/registro.php.
 */
final class CommercialClubPphView
{
  private static function e($value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  private static function icon(string $name): string
  {
    return '<span class="material-symbols-outlined" aria-hidden="true">' . $name . '</span>';
  }

  /** @param array<int|string,string> $values valor => texto */
  private static function select(string $name, string $label, array $values, string $current, string $empty, bool $required = false, string $extra = ''): string
  {
    $html = '<label class="cqt-field"><span>' . $label . ($required ? ' <em aria-hidden="true">*</em>' : '') . '</span><select name="' . $name . '"' . ($required ? ' required' : '') . $extra . '><option value="">' . $empty . '</option>';
    foreach ($values as $value => $text) {
      $html .= '<option value="' . self::e($value) . '"' . ((string) $value === $current ? ' selected' : '') . '>' . self::e($text) . '</option>';
    }
    return $html . '</select></label>';
  }

  /** @param list<string> $values @return array<string,string> */
  private static function pairs(array $values): array
  {
    return $values === [] ? [] : array_combine($values, $values);
  }

  /** Secciones del Club PPH (subpestañas de club_pph): ícono, título y descripción para el encabezado y las pestañas. */
  public const SECTIONS = [
    'aliados' => ['diversity_3', 'Aliados', 'Porteros, conserjes y demás personal de propiedad horizontal que refieren inmuebles y clientes y acumulan puntos.'],
    'historial' => ['history', 'Historial de puntos', 'Cada punto que ganaron los aliados: por inmuebles, clientes, referidos y avisos.'],
    'premios' => ['redeem', 'Premios otorgados', 'Los premios que los aliados reclamaron con sus puntos.'],
    'fondo' => ['savings', 'Fondo PPH', 'Los aportes al fondo del Club PPH, de los aliados y del fundador.'],
    'conjuntos' => ['location_city', 'Conjuntos por ubicar', 'Conjuntos que los aliados escribieron con barrios distintos. Di en qué barrio queda cada uno; la ficha del aliado no cambia.'],
    'piloto' => ['fact_check', 'Piloto de revisión', 'Las fichas que el 26 de diciembre salían incompletas en Parque Heredia, Manga y Castillogrande, y cómo va cada una.'],
  ];

  /** @param array<string,mixed> $input */
  public static function page(array $input, ClubPphService $service): string
  {
    $sections = $service->sections();
    $section = (string) ($input['subtab'] ?? '');
    // Registrar › Club PPH: el formulario es su propia página, sin el listado (como Añadir precaptación).
    if ($section === 'registrar' || ($sections === [] && $service->canRegister())) {
      return self::registerPage($service);
    }
    $portfolio = (string) ($input['portafolio'] ?? '') === '1';
    // Los conjuntos son de todo el equipo: no salen en Mis Club PPH.
    if ($portfolio) $sections = array_values(array_diff($sections, ['conjuntos']));
    if (!in_array($section, $sections, true)) $section = $sections[0] ?? 'aliados';
    $nav = '';
    if (count($sections) > 1) {
      $nav = '<nav class="cst-pills cpph-sections" aria-label="Secciones del Club PPH">';
      foreach ($sections as $key) {
        $query = ['tab' => ClubPphService::VIEW, 'subtab' => $key] + ($portfolio ? ['portafolio' => '1'] : []);
        $nav .= '<a class="cst-pill" data-commercial-tab="club_pph" href="?' . self::e(http_build_query($query)) . '" aria-pressed="' . ($key === $section ? 'true" aria-current="page' : 'false') . '">' . self::icon(self::SECTIONS[$key][0]) . self::e(self::SECTIONS[$key][1]) . '</a>';
      }
      $nav .= '</nav>';
    }
    if ($section === 'conjuntos') {
      return self::buildingsPage($service->buildings(), $nav);
    }
    if ($section === 'piloto') {
      return CommercialClubPphPilotView::page($service->pilot($input), $nav);
    }
    if ($section !== 'aliados') {
      return self::recordsPage($input, $section, $service, $nav);
    }
    $listing = $service->listing($input);
    $f = $listing['filters'];
    // Sin botón de registrar: se registra desde el menú (Registrar › Club PPH).
    $html = '<section class="cqt cqt-page cst" data-cpph-page>'
      . '<header class="cqt-head"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">diversity_3</span></span><div><p class="cqt-eyebrow">' . ($listing['mine'] ? 'Mi portafolio' : 'Actividades comerciales · Registros') . '</p><h1>' . ($listing['mine'] ? 'Mis Club PPH' : 'Club PPH') . '</h1><p>'
      . ($listing['mine'] ? 'Los aliados del Club PPH que tienes a cargo.' : 'Los aliados del Club PPH de todo el equipo.')
      . ' ' . self::SECTIONS['aliados'][2] . '</p></div>'
      . '</header>' . $nav
      . '<form class="cqt-filters cqt-list-filters" data-cpph-list-filters aria-label="Filtros del Club PPH">'
      . '<input type="hidden" name="subtab" value="aliados">'
      . ($listing['mine'] ? '<input type="hidden" name="portafolio" value="1">' : '')
      . '<input type="hidden" name="pp_estado" value="' . self::e($f['estado']) . '">'
      . '<label class="cqt-field cqt-wide"><span>Buscar</span><input type="search" name="pp_q" value="' . self::e($f['q']) . '" placeholder="Nombre, tarjeta, teléfono, documento o propiedad horizontal"></label>'
      . self::select('pp_cargo', 'Cargo', self::pairs(ClubPphService::CARGOS), $f['cargo'], 'Todos')
      . self::select('pp_mes', 'Cumpleaños en', ClubPphService::MONTHS, $f['mes'], 'Cualquier mes')
      . ($listing['checks'] ? self::select('pp_falta', 'Le falta', AllyFile::required(), $f['falta'], 'Cualquier dato') : '')
      . ($listing['team'] && !$listing['mine'] ? self::select('pp_empleado', 'Consultor/a', $service->consultantsWithAllies(), $f['empleado'], 'Todo el equipo') : '')
      . '<label class="cqt-field"><span>Registrado desde</span><input type="date" name="pp_desde" value="' . self::e($f['desde']) . '"></label>'
      . '<label class="cqt-field"><span>Hasta</span><input type="date" name="pp_hasta" value="' . self::e($f['hasta']) . '"></label>'
      . '<div class="cqt-filter-actions"><button type="submit" class="cqt-primary">' . self::icon('filter_alt') . 'Filtrar</button><button type="button" class="cqt-secondary" data-cpph-list-clear>Limpiar</button></div>'
      . '</form><div data-cpph-list aria-live="polite">' . self::results($listing) . '</div></section>';
    return $html;
  }

  /** Historial de puntos, Premios otorgados o Fondo PPH. @param array<string,mixed> $input */
  private static function recordsPage(array $input, string $section, ClubPphService $service, string $nav): string
  {
    $listing = $service->records()->listing($section, $input);
    $f = $listing['filters'];
    [$icon, $title, $help] = self::SECTIONS[$section];
    $fields = '<input type="hidden" name="subtab" value="' . $section . '">' . ((string) ($input['portafolio'] ?? '') === '1' ? '<input type="hidden" name="portafolio" value="1">' : '')
      . ($section === 'historial' ? '<input type="hidden" name="pp_tipo" value="' . self::e($f['tipo']) . '">' : '')
      . ($section === 'fondo' ? '<input type="hidden" name="pp_actor" value="' . self::e($f['actor']) . '">' : '')
      . '<label class="cqt-field cqt-wide"><span>Buscar</span><input type="search" name="pp_q" value="' . self::e($f['q']) . '" placeholder="' . ($section === 'premios' ? 'Aliado, tarjeta o premio' : 'Aliado o tarjeta') . '"></label>';
    if ($section === 'historial') {
      $fields .= self::select('pp_efectivo', '¿Efectivo?', ['Si' => 'Sí', 'No' => 'No'], $f['efectivo'], 'Todos')
        . '<label class="cqt-field"><span>Inmueble</span><input type="text" inputmode="numeric" name="pp_inmueble" value="' . self::e($f['inmueble']) . '" placeholder="Código"></label>'
        . '<label class="cqt-field"><span>Tarea</span><input type="text" inputmode="numeric" name="pp_tarea" value="' . self::e($f['tarea']) . '" placeholder="Número"></label>';
    }
    $fields .= ($listing['team'] && !$listing['mine'] ? self::select('pp_empleado', 'Consultor/a', $service->consultantsWithAllies(), $f['empleado'], 'Todo el equipo') : '')
      . '<label class="cqt-field"><span>Desde</span><input type="date" name="pp_desde" value="' . self::e($f['desde']) . '"></label>'
      . '<label class="cqt-field"><span>Hasta</span><input type="date" name="pp_hasta" value="' . self::e($f['hasta']) . '"></label>';
    return '<section class="cqt cqt-page cst" data-cpph-page>'
      . '<header class="cqt-head"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">' . $icon . '</span></span><div><p class="cqt-eyebrow">' . ($listing['mine'] ? 'Mi portafolio · Club PPH' : 'Actividades comerciales · Club PPH') . '</p><h1>' . self::e($title) . '</h1><p>'
      . self::e($help) . ($listing['mine'] ? ' Solo los de tus aliados.' : '') . '</p></div></header>' . $nav
      . '<form class="cqt-filters cqt-list-filters" data-cpph-list-filters aria-label="Filtros de ' . self::e(mb_strtolower($title, 'UTF-8')) . '">' . $fields
      . '<div class="cqt-filter-actions"><button type="submit" class="cqt-primary">' . self::icon('filter_alt') . 'Filtrar</button><button type="button" class="cqt-secondary" data-cpph-list-clear>Limpiar</button></div>'
      . '</form><div data-cpph-list aria-live="polite">' . self::records($listing) . '</div></section>';
  }

  /** Tabla de Historial de puntos, Premios otorgados o Fondo PPH. @param array<string,mixed> $listing ClubPphRecordsService::listing() */
  public static function records(array $listing): string
  {
    $section = $listing['section'];
    $f = $listing['filters'];
    $html = '';
    $pill = ['historial' => ['tipo', ClubPphRecordsService::TIPOS, 'Tipo de punto'], 'fondo' => ['actor', ClubPphRecordsService::ACTORES, 'Protagonista']][$section] ?? null;
    if ($pill !== null) {
      $html .= '<div class="cst-pills" role="group" aria-label="' . $pill[2] . '"><button type="button" class="cst-pill" data-cpph-pill="pp_' . $pill[0] . '" data-cpph-value="" aria-pressed="' . ($f[$pill[0]] === '' ? 'true' : 'false') . '">Todos <strong>' . number_format((int) $listing['estados'][''], 0, ',', '.') . '</strong></button>';
      foreach ($pill[1] as $value) {
        $html .= '<button type="button" class="cst-pill" data-cpph-pill="pp_' . $pill[0] . '" data-cpph-value="' . $value . '" aria-pressed="' . ($f[$pill[0]] === $value ? 'true' : 'false') . '">' . $value . ' <strong>' . number_format((int) ($listing['estados'][$value] ?? 0), 0, ',', '.') . '</strong></button>';
      }
      $html .= '</div>';
    }
    $noun = ['historial' => ['movimiento', 'movimientos', 'puntos otorgados'], 'premios' => ['premio', 'premios', 'puntos reclamados'], 'fondo' => ['aporte', 'aportes', 'en estos aportes']][$section];
    $html .= '<div class="cqt-chips"><span class="cqt-chip"><strong>' . number_format($listing['total'], 0, ',', '.') . '</strong>' . ($listing['total'] === 1 ? $noun[0] : $noun[1]) . '</span>'
      . '<span class="cqt-chip"><strong>' . ClubPphRecordsService::number($listing['sum']) . '</strong>' . $noun[2] . '</span>'
      . ($listing['acumulado'] !== null ? '<span class="cqt-chip"><strong>' . ClubPphRecordsService::number($listing['acumulado']) . '</strong>acumulado en el fondo</span>' : '') . '</div>';
    if ($listing['rows'] === []) {
      return $html . '<p class="cqt-empty">No hay ' . $noun[1] . ' con estos filtros.</p>';
    }
    $heads = [
      'historial' => ['Fecha', 'Aliado', 'Tipo', 'Puntos', 'Inmueble', 'Tarea'],
      'premios' => ['Fecha', 'Aliado', 'Premio', 'Cantidad', 'Puntos reclamados'],
      'fondo' => ['Fecha', 'Protagonista', 'Aliado', 'Cantidad al fondo', 'Cuenta de cobro'],
    ][$section];
    $html .= '<div class="cqt-table-wrap"><table class="cqt-table"><thead><tr><th>' . implode('</th><th>', $heads) . '</th></tr></thead><tbody>';
    foreach ($listing['rows'] as $row) {
      $ally = '<strong>' . self::e($row['nombre'] ?: 'Sin nombre') . '</strong><small>' . ($row['tarjeta'] !== '' ? 'Tarjeta #' . self::e($row['tarjeta']) : 'Sin tarjeta') . '</small>';
      $date = '<td data-label="Fecha" class="cpph-nowrap">' . self::e($row['fecha'] ?: '—') . '</td>';
      if ($section === 'historial') {
        $task = $row['tarea'] > 0 ? ($listing['can_task'] ? '<button type="button" class="cqt-link" data-commercial-open-case="' . $row['tarea'] . '">#' . $row['tarea'] . '</button>' : '#' . $row['tarea']) : '<span class="cqt-muted">Sin tarea</span>';
        $html .= '<tr>' . $date . '<td data-label="Aliado">' . $ally . '</td>'
          . '<td data-label="Tipo"><span class="cqt-tag">' . self::e($row['tipo'] ?: 'Sin tipo') . '</span>' . ($row['efectivo'] ? '<span class="cqt-tag cpph-tag--ok">Efectivo</span>' : '<span class="cqt-tag cpph-tag--warn">No efectivo</span>') . '</td>'
          . '<td data-label="Puntos"><strong>' . ClubPphRecordsService::number($row['cantidad']) . '</strong></td>'
          . '<td data-label="Inmueble">' . ($row['inmueble'] !== '' ? '<button type="button" class="cqt-link cst-property-link" data-commercial-property-detail="' . self::e($row['inmueble']) . '" title="Ver la ficha del inmueble">' . self::icon('home') . '#' . self::e($row['inmueble']) . '</button>' : '<span class="cqt-muted">Sin inmueble</span>') . '</td>'
          . '<td data-label="Tarea">' . $task . '</td></tr>';
      } elseif ($section === 'premios') {
        $html .= '<tr>' . $date . '<td data-label="Aliado">' . $ally . '</td><td data-label="Premio"><strong>' . self::e($row['premio'] ?: 'Sin premio') . '</strong></td>'
          . '<td data-label="Cantidad">' . $row['cantidad'] . '</td><td data-label="Puntos reclamados"><strong>' . ClubPphRecordsService::number($row['puntos']) . '</strong></td></tr>';
      } else {
        $html .= '<tr>' . $date . '<td data-label="Protagonista"><span class="cqt-tag' . ($row['actor'] === 'Fundador' ? ' cpph-tag--ok' : '') . '">' . self::e($row['actor'] ?: 'Sin dato') . '</span></td>'
          . '<td data-label="Aliado">' . $ally . '</td><td data-label="Cantidad al fondo"><strong>' . ClubPphRecordsService::number($row['cantidad']) . '</strong></td>'
          . '<td data-label="Cuenta de cobro">' . ($row['documento'] !== '' ? '<a class="cqt-secondary cqt-small" href="' . self::e($row['documento']) . '" download data-scm-loader-download="cuenta-cobro-pph-' . $row['id'] . '.pdf">' . self::icon('download') . 'Descargar</a>' : '<span class="cqt-muted">No aplica</span>') . '</td></tr>';
      }
    }
    $html .= '</tbody></table></div>';
    $pages = (int) ceil($listing['total'] / $listing['per_page']);
    if ($pages > 1) {
      $page = $listing['page'];
      $html .= '<nav class="cqt-pager" aria-label="Páginas"><button type="button" class="cqt-secondary" data-cpph-list-page="' . ($page - 1) . '"' . ($page <= 1 ? ' disabled' : '') . '>Anterior</button><span>Página ' . $page . ' de ' . $pages . '</span><button type="button" class="cqt-secondary" data-cpph-list-page="' . ($page + 1) . '"' . ($page >= $pages ? ' disabled' : '') . '>Siguiente</button></nav>';
    }
    return $html;
  }

  /** @param array<string,mixed> $listing */
  public static function results(array $listing): string
  {
    $current = $listing['filters']['estado'];
    $html = '<div class="cst-pills" role="group" aria-label="Estado del aliado"><button type="button" class="cst-pill" data-cpph-state="" aria-pressed="' . ($current === '' ? 'true' : 'false') . '">Todos <strong>' . number_format((int) $listing['estados'][''], 0, ',', '.') . '</strong></button>';
    foreach (ClubPphService::STATES as $key => [$label]) {
      $html .= '<button type="button" class="cst-pill" data-cpph-state="' . $key . '" aria-pressed="' . ($current === $key ? 'true' : 'false') . '">' . self::e($label) . ' <strong>' . number_format((int) ($listing['estados'][$key] ?? 0), 0, ',', '.') . '</strong></button>';
    }
    $html .= '</div><div class="cqt-chips"><span class="cqt-chip"><strong>' . number_format($listing['total'], 0, ',', '.') . '</strong>' . ($listing['total'] === 1 ? 'aliado' : 'aliados') . '</span>'
      . '<span class="cqt-chip"><strong>' . number_format($listing['puntos'], 0, ',', '.') . '</strong>puntos acumulados</span></div>';
    if ($listing['checks']) {
      $html .= '<p class="cpph-rule">' . self::icon('info') . '<span>«Información incompleta» sale si falta o está mal escrito un dato que el formulario pide. El correo, el documento y la tarjeta física no cuentan.'
        . ($listing['marca_anterior'] > 0 ? ' Con la marca de antes, que no miraba los datos, salían ' . number_format($listing['marca_anterior'], 0, ',', '.') . '.' : '') . '</span></p>';
    }
    if ($listing['rows'] === []) {
      return $html . '<p class="cqt-empty">No hay aliados con estos filtros.</p>';
    }
    $html .= '<div class="cqt-table-wrap"><table class="cqt-table"><thead><tr><th>Tarjeta</th><th>Aliado</th><th>Contacto</th><th>Propiedad horizontal</th><th>Consultor/a</th><th>Membresía y puntos</th><th><span class="sr-only">Acciones</span></th></tr></thead><tbody>';
    foreach ($listing['rows'] as $row) {
      $tags = (!$row['activo'] ? '<span class="cqt-tag cpph-tag--off">Inactivo</span>' : '') . ($row['fondo'] ? '<span class="cqt-tag cpph-tag--ok">En el fondo</span>' : ($row['interesado'] ? '<span class="cqt-tag">Interesado en el fondo</span>' : ''))
        . (!$row['tiene_tarjeta'] ? '<span class="cqt-tag cpph-tag--warn">Sin tarjeta</span>' : '')
        . ($row['ficha'] !== null ? self::missing($row['ficha']) : '');
      // El indicativo viene como 57 o como +57.
      $country = ClubPphService::digits($row['indicativo']) ?: '57';
      $phone = $row['telefono'] !== '' ? ($country !== '57' ? '+' . $country . ' ' : '') . $row['telefono'] : '';
      $whatsapp = $row['telefono'] !== '' ? 'https://wa.me/' . $country . ClubPphService::digits($row['telefono']) : '';
      $actions = '';
      if ($row['can_edit']) {
        $actions .= '<button type="button" class="cqt-secondary cqt-small" data-cpph-edit="' . $row['id'] . '">' . self::icon('edit') . 'Editar</button>';
        if (!$row['fondo']) $actions .= '<button type="button" class="cqt-secondary cqt-small" data-cpph-fund="' . $row['id'] . '" data-cpph-name="' . self::e($row['nombre']) . '">' . self::icon('savings') . 'Agregar al fondo</button>';
      }
      $html .= '<tr>'
        . '<td data-label="Tarjeta" class="cpph-nowrap"><strong>#' . self::e($row['tarjeta'] ?: '—') . '</strong><small>' . self::e($row['fecha']) . '</small></td>'
        . '<td data-label="Aliado"><strong>' . self::e($row['nombre'] ?: 'Sin nombre') . '</strong><small>' . self::e($row['cargo']) . ($row['cumpleanos'] !== '' ? ' · Cumpleaños ' . self::e(substr($row['cumpleanos'], 0, 5)) : '') . '</small>' . $tags . '</td>'
        . '<td data-label="Contacto">' . ($whatsapp !== '' ? '<a class="cqt-link" href="' . self::e($whatsapp) . '" target="_blank" rel="noopener">' . self::icon('chat') . self::e($phone) . '</a>' : '<span class="cqt-muted">Sin teléfono</span>') . ($row['ficha'] !== null ? '<small class="cpph-mail">' . ($row['correo'] !== '' ? self::e($row['correo']) : 'Sin correo (opcional)') . '</small>' : '') . '</td>'
        . '<td data-label="Propiedad horizontal">' . ($row['copropiedad'] === '' && !ClubPphService::worksInBuilding($row['cargo']) ? '<span class="cqt-muted">No aplica</span>' : '<strong>' . self::e($row['copropiedad'] ?: 'Sin dato') . '</strong>' . ($row['barrio'] !== '' ? '<small>' . self::e($row['barrio']) . '</small>' : '')) . '</td>'
        . '<td data-label="Consultor/a">' . self::e($row['consultor'] ?: 'Sin consultor/a') . '</td>'
        . '<td data-label="Membresía"><span class="cqt-tag">' . self::e($row['membresia']) . '</span><small>' . number_format($row['puntos'], 0, ',', '.') . ' puntos' . ($row['puntos_fondo'] > 0 ? ' · ' . number_format($row['puntos_fondo'], 0, ',', '.') . ' en el fondo' : '') . ($row['referidos'] > 0 ? ' · ' . $row['referidos'] . ' referidos' : '') . '</small></td>'
        . '<td data-label="Acciones"><div class="cqt-row-actions cst-row-actions cpph-row-actions">' . ($actions !== '' ? $actions : '<span class="cqt-muted">Solo consulta</span>') . '</div></td>'
        . '</tr>';
    }
    $html .= '</tbody></table></div>';
    $pages = (int) ceil($listing['total'] / $listing['per_page']);
    if ($pages > 1) {
      $page = $listing['page'];
      $html .= '<nav class="cqt-pager" aria-label="Páginas del Club PPH"><button type="button" class="cqt-secondary" data-cpph-list-page="' . ($page - 1) . '"' . ($page <= 1 ? ' disabled' : '') . '>Anterior</button><span>Página ' . $page . ' de ' . $pages . '</span><button type="button" class="cqt-secondary" data-cpph-list-page="' . ($page + 1) . '"' . ($page >= $pages ? ' disabled' : '') . '>Siguiente</button></nav>';
    }
    return $html;
  }

  /** Qué le falta a la ficha, en el listado. @param array<string,mixed> $file AllyFile::evaluate() */
  private static function missing(array $file): string
  {
    $of = static fn(string $state): array => array_values(array_filter($file['faltan'], static fn(string $key): bool => $file['campos'][$key]['estado'] === $state));
    $html = '';
    foreach (['ausente' => 'Falta', 'formato_invalido' => 'Revisar'] as $state => $verb) {
      if ($of($state) !== []) $html .= '<span class="cqt-tag cpph-tag--missing">' . $verb . ': ' . self::e(AllyFile::sentence($of($state))) . '</span>';
    }
    return $html;
  }

  /** Al editar: cada dato con su estado, los opcionales y la tarjeta física aparte. @param array<string,mixed> $file AllyFile::evaluate() */
  private static function fileStatus(array $file, bool $card): string
  {
    $rules = AllyFile::rules();
    $groups = array_fill_keys(array_keys($rules['clases']), '');
    foreach ($file['campos'] as $field) {
      $bad = in_array($field['estado'], AllyFile::MISSING, true);
      $tone = $bad && $field['clase'] !== 'opcional' ? 'warn' : ($bad || $field['estado'] === 'no_aplica' ? 'off' : 'ok');
      $groups[$field['clase']] .= '<li class="is-' . $tone . '">' . self::icon($tone === 'warn' ? 'error' : ($tone === 'ok' ? 'check_circle' : 'remove')) . '<span>' . self::e($field['nombre']) . '<small>' . self::e($rules['estados'][$field['estado']]) . '</small></span></li>';
    }
    $titles = ['indispensable' => 'Lo indispensable', 'respuesta' => 'Lo demás que pide el formulario', 'opcional' => 'Opcional: no causa la alerta'];
    $html = '<section class="cpph-file" aria-label="Estado de la ficha"><p class="cpph-file-head' . ($file['alerta'] ? ' is-warn' : '') . '">' . self::icon($file['alerta'] ? 'error' : 'check_circle') . '<strong>'
      . ($file['alerta'] ? 'Por completar: ' . self::e(AllyFile::sentence($file['faltan'], 12)) . '.' : 'No le falta ningún dato obligatorio.') . '</strong></p><details><summary>Ver dato por dato</summary><div class="cpph-file-grid">';
    foreach ($groups as $class => $items) {
      $html .= '<div><h3>' . $titles[$class] . '</h3><ul>' . $items . ($class === 'opcional' ? '<li class="is-' . ($card ? 'ok' : 'off') . '">' . self::icon($card ? 'check_circle' : 'remove') . '<span>Tarjeta física<small>' . ($card ? 'Entregada' : 'Sin entregar') . '</small></span></li>' : '') . '</ul></div>';
    }
    return $html . '</div></details></section>';
  }

  /** Conjuntos por ubicar. @param array<string,mixed> $view ClubPphService::buildings() */
  private static function buildingsPage(array $view, string $nav): string
  {
    return '<section class="cqt cqt-page cst" data-cpph-page><header class="cqt-head"><span class="scm-head-icon" aria-hidden="true">' . '<span class="material-symbols-outlined">' . self::SECTIONS['conjuntos'][0] . '</span></span><div><p class="cqt-eyebrow">Actividades comerciales · Club PPH</p><h1>' . self::SECTIONS['conjuntos'][1] . '</h1><p>'
      . self::SECTIONS['conjuntos'][2] . '</p></div></header>' . $nav . '<div data-cpph-buildings aria-live="polite">' . self::buildings($view) . '</div></section>';
  }

  /** @param array<string,mixed> $view ClubPphService::buildings() */
  public static function buildings(array $view): string
  {
    $can = (bool) $view['puede'];
    $number = static fn(int $value): string => number_format($value, 0, ',', '.');
    $written = static fn(array $row): string => implode(', ', array_map(static fn(string $name, int $times): string => self::e($name) . ($times > 1 ? ' (' . $times . ')' : ''), array_map('strval', array_keys($row['barrios'])), array_values($row['barrios'])));
    $html = '<div class="cqt-chips"><span class="cqt-chip"><strong>' . $number(count($view['pendientes'])) . '</strong>por ubicar</span><span class="cqt-chip"><strong>' . $number(count($view['ubicados'])) . '</strong>ubicados</span><span class="cqt-chip"><strong>' . $number($view['conjuntos']) . '</strong>conjuntos en total</span></div>';
    if ($view['pendientes'] === []) {
      $html .= '<p class="cqt-empty">' . self::icon('task_alt') . ' No hay conjuntos por ubicar.</p>';
    } else {
      $html .= '<form data-cpph-buildings-form><div class="cqt-table-wrap"><table class="cqt-table"><thead><tr>' . ($can ? '<th><span class="sr-only">Marcar</span></th>' : '') . '<th>Conjunto</th><th>Aliados</th><th>Barrio en sus fichas</th><th>Por qué revisarlo</th></tr></thead><tbody>';
      foreach ($view['pendientes'] as $i => $row) {
        $html .= '<tr>' . ($can ? '<td data-label="Marcar"><input type="checkbox" id="cpph-b-' . $i . '" value="' . self::e($row['clave']) . '" data-cpph-building-key></td>' : '')
          . '<td data-label="Conjunto">' . ($can ? '<label for="cpph-b-' . $i . '">' : '') . '<strong>' . self::e($row['nombre']) . '</strong>' . ($can ? '</label>' : '') . '</td><td data-label="Aliados">' . $number($row['aliados']) . '</td><td data-label="Barrio en sus fichas">' . $written($row) . '</td>'
          . '<td data-label="Por qué revisarlo">' . AllyBuildings::REASONS[$row['razon']] . ($row['sugerido'] !== null ? ': ' . self::e($row['sugerido']['barrio']) : '') . '</td></tr>';
      }
      $html .= '</tbody></table></div>';
      if ($can) {
        $html .= '<div class="cpph-place"><p><strong data-cpph-marked>Marca los conjuntos que quedan en el mismo barrio.</strong></p><div class="cqt-filters">'
          . self::select('id_barrio', 'Quedan en', $view['barrios'], '', 'Elige el barrio', true)
          . self::select('fuente', 'Cómo lo comprobaste', AllyBuildings::SOURCES, '', 'Elige una opción', true)
          . '<label class="cqt-field cqt-wide"><span>Motivo <em aria-hidden="true">*</em></span><input name="motivo" maxlength="300" required autocomplete="off" placeholder="Ej. La administración dio la dirección"></label>'
          . '<div class="cqt-filter-actions"><button type="submit" class="cqt-primary">' . self::icon('location_on') . 'Ubicar</button></div></div><p class="cpph-field-error" data-cpph-buildings-error role="alert" hidden></p></div>';
      }
      $html .= '</form>';
    }
    if ($view['ubicados'] === []) return $html;
    $html .= '<h2 class="cpph-placed-title">Ya ubicados</h2><div class="cqt-table-wrap"><table class="cqt-table"><thead><tr><th>Conjunto</th><th>Aliados</th><th>Queda en</th><th>Cómo se supo</th>' . ($can ? '<th><span class="sr-only">Acciones</span></th>' : '') . '</tr></thead><tbody>';
    foreach ($view['ubicados'] as $row) {
      $html .= '<tr><td data-label="Conjunto"><strong>' . self::e($row['nombre']) . '</strong><small>En sus fichas: ' . $written($row) . '</small></td><td data-label="Aliados">' . $number($row['aliados']) . '</td><td data-label="Queda en"><strong>' . self::e($row['barrio']) . '</strong></td>'
        . '<td data-label="Cómo se supo">' . self::e($row['fuente']) . '<small>' . self::e($row['motivo']) . ' · ' . self::e($row['quien']) . ', ' . self::e($row['fecha']) . '</small></td>'
        . ($can ? '<td data-label="Acciones"><button type="button" class="cqt-secondary cqt-small" data-cpph-building-undo="' . self::e($row['clave']) . '" data-cpph-name="' . self::e($row['nombre']) . '">' . self::icon('undo') . 'Quitar</button></td>' : '') . '</tr>';
    }
    return $html . '</tbody></table></div>';
  }

  /** Burbujas de una sola opción (Sí/No, sexo), como las opciones cortas de Añadir precaptación. @param array<string,string> $values valor => texto */
  private static function chips(string $name, string $label, array $values, string $current, bool $required = true, string $extra = ''): string
  {
    $id = 'cpph-label-' . $name;
    $html = '<div class="cpph-field" data-cpph-label="' . self::e($label) . '"><span class="cpph-group-label" id="' . $id . '">' . self::e($label) . ($required ? ' *' : '') . '</span><div class="cpph-chips" role="radiogroup" aria-labelledby="' . $id . '">';
    foreach ($values as $value => $text) {
      $html .= '<label class="cpph-chip"><input type="radio" name="' . $name . '" value="' . self::e($value) . '"' . ((string) $value === $current ? ' checked' : '') . ($required ? ' required' : '') . $extra . '><span>' . self::e($text) . '</span></label>';
    }
    return $html . '</div></div>';
  }

  /** Campo con su etiqueta encima (diseño de Añadir aviso). $control ya trae el id cpph-<name>. */
  private static function field(string $name, string $label, string $control, bool $required = false, string $attrs = ' class="cpph-field"'): string
  {
    return '<div' . $attrs . ' data-cpph-label="' . self::e($label) . '"><label for="cpph-' . $name . '">' . self::e($label) . ($required ? ' *' : '') . '</label>' . $control . '</div>';
  }

  /** @param array<int|string,string> $values valor => texto */
  private static function dropdown(string $name, array $values, string $current, string $empty, bool $required, string $extra = ''): string
  {
    $html = '<select id="cpph-' . $name . '" name="' . $name . '"' . ($required ? ' required' : '') . $extra . '>' . ($empty !== '' ? '<option value="">' . self::e($empty) . '</option>' : '');
    foreach ($values as $value => $text) {
      $html .= '<option value="' . self::e($value) . '"' . ((string) $value === $current ? ' selected' : '') . '>' . self::e($text) . '</option>';
    }
    return $html . '</select>';
  }

  /**
   * País del aliado: la lista de la tabla de países con Colombia de primera (ClubPphService::options) y, si no hay uno
   * guardado, Colombia elegida. El valor es el indicativo tal como está en la tabla.
   * @param list<array{value:string,label:string}> $countries
   * @return array{0:array<string,string>,1:string} opciones y la elegida
   */
  public static function countryChoices(array $countries, string $stored): array
  {
    $options = [];
    foreach ($countries as $item) $options[$item['value']] = $item['label'];
    if ($options === []) $options = ['57' => 'Colombia (57)'];
    $digits = ClubPphService::digits($stored);
    foreach (array_keys($options) as $code) {
      if ($digits !== '' ? ClubPphService::digits((string) $code) === $digits : ClubPphService::isColombia((string) $code)) return [$options, (string) $code];
    }
    if ($digits === '') return [$options, ''];
    return [$options + [$stored => $stored], $stored];
  }

  /**
   * Las tres secciones numeradas del formulario (registro y edición), con el diseño de Añadir aviso: grilla compacta de
   * dos columnas (una en el celular) y las opciones cortas como burbujas.
   * @param array<string,mixed> $options ClubPphService::options()
   * @param array<string,mixed>|null $row
   */
  private static function sections(array $options, ?array $row): string
  {
    $editing = $row !== null;
    $value = static fn(string $key): string => $editing ? trim((string) ($row[$key] ?? '')) : '';
    $birthday = $editing && (int) ($row['cumpleanos'] ?? 0) !== 0 ? date('Y-m-d', (int) $row['cumpleanos']) : '';
    [$countries, $country] = self::countryChoices($options['paises'], $value('indicativo'));
    $yesNo = ['Si' => 'Sí', 'No' => 'No'];
    $input = static fn(string $name, string $attrs): string => '<input id="cpph-' . $name . '" name="' . $name . '" value="' . self::e($value($name)) . '"' . $attrs . ' autocomplete="off">';
    // Familiar, Amistad y Funcionario no trabajan en una propiedad horizontal: sus campos se ocultan y no se piden.
    $building = ClubPphService::worksInBuilding($value('cargo'));
    $buildingInput = ' data-cpph-building' . ($building ? ' required' : '');
    $buildingField = ' data-cpph-building-field' . ($building ? '' : ' hidden');
    $html = '<fieldset class="csg-section"><legend><span>1</span> Datos personales</legend><p class="csg-help">' . ($editing ? 'Los datos con los que el aliado quedó registrado.' : 'Quién es el aliado y dónde vive.') . '</p><div class="csg-grid">'
      . self::field('nombre', 'Nombre completo', $input('nombre', ' maxlength="150" required'), true, ' class="cpph-field csg-full"')
      . self::field('cargo', 'Cargo', self::dropdown('cargo', self::pairs(ClubPphService::CARGOS), $value('cargo'), 'Elige el cargo', true, ' data-cpph-cargo'), true)
      . self::chips('sexo', 'Sexo', self::pairs(ClubPphService::SEXOS), $value('sexo'))
      . self::field('cumpleanos', 'Fecha de cumpleaños', '<input type="date" id="cpph-cumpleanos" name="cumpleanos" value="' . self::e($birthday) . '" max="' . date('Y-m-d') . '" required>', true)
      . self::field('documento', 'Documento', $input('documento', ' inputmode="numeric" maxlength="20"'))
      . self::field('barrio_residencia', 'Barrio de residencia', $input('barrio_residencia', ' list="cpph-barrios" required'), true)
      . self::field('municipio', 'Municipio de residencia', $input('municipio', ' list="cpph-municipios" required'), true)
      . '</div></fieldset>'
      . '<fieldset class="csg-section"><legend><span>2</span> Contacto y propiedad horizontal</legend><p class="csg-help">Cómo contactarlo y la propiedad horizontal donde trabaja (no aplica a familiares, amistades ni funcionarios).</p><div class="csg-grid">'
      . self::field('indicativo', 'País', self::dropdown('indicativo', $countries, $country, 'Elige el país', true), true)
      . self::field('telefono', 'Número telefónico', '<input type="tel" id="cpph-telefono" name="telefono" value="' . self::e($value('telefono')) . '" inputmode="numeric" maxlength="15" required autocomplete="off" placeholder="Ej. 3001234567" data-cpph-phone' . ($editing ? ' data-cpph-except="' . (int) $row['_ID'] . '"' : '') . '><small class="cpph-field-error" data-cpph-phone-error hidden>Este número ya está registrado en el Club PPH.</small>', true)
      . self::field('correo', 'Correo', '<input type="email" id="cpph-correo" name="correo" value="' . self::e($value('correo')) . '" maxlength="120" autocomplete="off">', false, ' class="cpph-field csg-full"')
      . self::field('nombre_copropiedad', 'Propiedad horizontal donde trabaja', $input('nombre_copropiedad', ' maxlength="150"' . $buildingInput), true, ' class="cpph-field"' . $buildingField)
      . self::field('barrio_copropiedad', 'Barrio de la propiedad horizontal', $input('barrio_copropiedad', ' list="cpph-barrios"' . $buildingInput), true, ' class="cpph-field"' . $buildingField)
      . '</div></fieldset>'
      . '<fieldset class="csg-section"><legend><span>3</span> Vinculación</legend><p class="csg-help">' . ($editing ? 'Su consultor/a, su tarjeta y el fondo PPH.' : 'Al guardar se le asigna la siguiente tarjeta de bienvenida y queda como aliado Bronce activo. Si lo refirió otro aliado, ese aliado recibe sus puntos por referido.') . '</p><div class="csg-grid">'
      . ($options['choose_consultant']
        ? self::field('id_empleado', 'Consultor/a', self::dropdown('id_empleado', $options['consultores'], $value('id_empleado'), $editing ? 'Sin cambiar' : 'Yo (quien registra)', false))
        : '<p class="csg-help csg-full cpph-note">' . ($editing ? 'Consultor/a: ' . self::e($value('empleado') ?: 'sin asignar') . '.' : 'Quedará a tu cargo como consultor/a.') . '</p>');
    if ($editing) {
      $html .= self::chips('activo', '¿Activo?', $yesNo, $value('activo') === 'Si' ? 'Si' : 'No')
        . self::chips('tiene_tarjeta', '¿Tiene la tarjeta física?', $yesNo, $value('tiene_tarjeta') === 'Si' ? 'Si' : 'No')
        . self::chips('interesado_fondo', '¿Interesado en el fondo?', $yesNo, $value('interesado_fondo') === 'Si' ? 'Si' : 'No')
        . self::field('observaciones', 'Observaciones', '<textarea id="cpph-observaciones" name="observaciones" rows="3" maxlength="1000">' . self::e($value('observaciones')) . '</textarea>', false, ' class="cpph-field csg-full"');
    } else {
      $html .= self::chips('fue_referido', '¿Lo refirió otro aliado?', $yesNo, '', true, ' data-cpph-referred')
        . self::field('tarjeta_referido', 'Tarjeta del aliado que lo refirió', '<input id="cpph-tarjeta_referido" name="tarjeta_referido" inputmode="numeric" maxlength="10" autocomplete="off" placeholder="Ej. 12863">', true, ' class="cpph-field" data-cpph-referrer hidden')
        . self::chips('desea_fondo', '¿Desea pertenecer al fondo?', $yesNo, '');
    }
    $list = static fn(string $id, array $values): string => '<datalist id="' . $id . '">' . implode('', array_map(static fn(string $item): string => '<option value="' . self::e($item) . '"></option>', $values)) . '</datalist>';
    return $html . '</div></fieldset>' . $list('cpph-barrios', $options['barrios']) . $list('cpph-municipios', $options['municipios']);
  }

  /** Atributos comunes del formulario (cargos sin propiedad horizontal). */
  private static function formAttrs(): string
  {
    return ' data-cpph-form data-cpph-sin-copropiedad="' . self::e((string) json_encode(ClubPphService::CARGOS_SIN_COPROPIEDAD, JSON_UNESCAPED_UNICODE)) . '" novalidate';
  }

  /**
   * Formulario del aliado en la ventana del panel: editar desde el listado (con $row). El registro de un aliado nuevo es
   * su propia página (registerPage); sin $row se devuelve el mismo formulario en ventana por compatibilidad.
   * @param array<string,mixed> $options ClubPphService::options()
   * @param array<string,mixed>|null $row
   */
  public static function form(array $options, ?array $row = null, ?array $file = null): string
  {
    $editing = $row !== null;
    return '<form class="csg cpph-form cpph-form--dialog"' . self::formAttrs() . '>'
      . ($editing ? '<input type="hidden" name="id" value="' . (int) $row['_ID'] . '">' : '')
      . '<header class="cqt-viewer-head"><div><p class="cqt-eyebrow">Club PPH</p><h2 id="cpph-form-title">' . ($editing ? 'Editar aliado · tarjeta #' . self::e(trim((string) ($row['tarjeta_bienvenida'] ?? ''))) : 'Registrar aliado') . '</h2></div>'
      . '<button type="button" class="cqt-icon" data-cpph-close aria-label="Cerrar">' . self::icon('close') . '</button></header>'
      . '<div class="cpph-form-body">' . ($file !== null ? self::fileStatus($file, trim((string) ($row['tiene_tarjeta'] ?? '')) === 'Si') : '') . self::sections($options, $row)
      . '<p class="csg-error" data-cpph-error role="alert" hidden></p></div>'
      . '<footer class="cpph-form-foot"><p>Los campos con * son obligatorios.</p><button type="button" class="csg-secondary" data-cpph-close>Cancelar</button><button type="submit" class="csg-primary" data-cpph-submit>' . self::icon($editing ? 'save' : 'person_add') . ($editing ? 'Guardar cambios' : 'Registrar aliado') . '</button></footer>'
      . '</form>';
  }

  /**
   * Registrar › Club PPH: su propia página (subpestaña registrar), como Añadir precaptación y Añadir aviso. Encabezado
   * de Inmuebles y el formulario en una tarjeta centrada; al guardar, el aviso con la tarjeta de bienvenida asignada.
   */
  public static function registerPage(ClubPphService $service): string
  {
    $listUrl = $service->canListAllies() ? '?' . http_build_query(['tab' => ClubPphService::VIEW, 'subtab' => 'aliados']) : '';
    $mine = $service->mineCount();
    $html = '<section class="cpph-register" data-cpph-register aria-labelledby="cpph-register-title">'
      . '<header class="cpph-register-head flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-surface-container-lowest p-6 rounded-3xl border border-surface-container">'
      . '<div class="flex items-start gap-4"><div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">person_add</span></div>'
      . '<div><div class="flex items-center gap-2.5 flex-wrap"><h1 id="cpph-register-title" class="text-xl sm:text-2xl font-bold text-on-surface">Registrar aliado</h1>'
      . '<span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface" data-cpph-mine-count>' . number_format($mine, 0, ',', '.') . ($mine === 1 ? ' aliado' : ' aliados') . ' a tu cargo</span></div>'
      . '<p class="text-sm text-secondary mt-1 max-w-3xl">Registra en el Club PPH a un portero, conserje o demás personal de propiedad horizontal (o a un familiar, amistad o funcionario) que refiere inmuebles y clientes y acumula puntos.</p></div></div>'
      . ($listUrl !== '' ? '<a href="' . self::e($listUrl) . '" data-commercial-tab="club_pph" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold self-start lg:self-center shrink-0">' . self::icon('diversity_3') . 'Ver aliados</a>' : '')
      . '</header>';
    if (!$service->canRegister()) {
      return $html . '<div class="cpph-register-empty bg-surface-container-lowest p-6 rounded-3xl border border-surface-container">' . self::icon('lock') . '<div><strong>Tu cargo no puede registrar aliados.</strong><p>Pide en Permisos la acción «Club PPH: registrar aliados nuevos».</p></div></div></section>';
    }
    return $html . '<div class="csg cpph-register-body">'
      . '<div class="cpph-success" data-cpph-success role="status" hidden><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">task_alt</span></span>'
      . '<div><h2 tabindex="-1" data-cpph-success-title>Aliado registrado</h2><p data-cpph-success-text></p>'
      . '<p class="cpph-success-card">' . self::icon('badge') . '<span>Tarjeta de bienvenida <strong data-cpph-success-card></strong></span></p>'
      . '<div class="cpph-success-actions">' . ($listUrl !== '' ? '<a class="csg-primary" href="' . self::e($listUrl) . '" data-commercial-tab="club_pph" data-cpph-success-list>' . self::icon('diversity_3') . 'Ver aliados</a>' : '')
      . '<button type="button" class="csg-secondary" data-cpph-again>' . self::icon('person_add') . 'Registrar otro aliado</button></div></div></div>'
      . '<form class="cpph-form cpph-form--page" data-cpph-page-form' . self::formAttrs() . '>' . self::sections($service->options(), null)
      . '<p class="csg-error" data-cpph-error role="alert" hidden></p>'
      . '<div class="csg-footer"><p>Los campos con * son obligatorios.</p><button type="submit" class="csg-primary" data-cpph-submit>' . self::icon('person_add') . 'Registrar aliado</button></div>'
      . '</form></div></section>';
  }
}
