<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\Pph\ClubPphRecordsService;
use SCM\Commercial\Pph\ClubPphService;

/**
 * Registros › Club PPH, Mi portafolio › Mis Club PPH y el formulario de registro y edición (Registrar › Club PPH).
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
  ];

  /** @param array<string,mixed> $input */
  public static function page(array $input, ClubPphService $service): string
  {
    $sections = $service->sections();
    $section = (string) ($input['subtab'] ?? '');
    if (!in_array($section, $sections, true)) $section = $sections[0] ?? 'aliados';
    $portfolio = (string) ($input['portafolio'] ?? '') === '1';
    $nav = '';
    if (count($sections) > 1) {
      $nav = '<nav class="cst-pills cpph-sections" aria-label="Secciones del Club PPH">';
      foreach ($sections as $key) {
        $query = ['tab' => ClubPphService::VIEW, 'subtab' => $key] + ($portfolio ? ['portafolio' => '1'] : []);
        $nav .= '<a class="cst-pill" data-commercial-tab="club_pph" href="?' . self::e(http_build_query($query)) . '" aria-pressed="' . ($key === $section ? 'true" aria-current="page' : 'false') . '">' . self::icon(self::SECTIONS[$key][0]) . self::e(self::SECTIONS[$key][1]) . '</a>';
      }
      $nav .= '</nav>';
    }
    if ($section !== 'aliados') {
      return self::recordsPage($input, $section, $service, $nav);
    }
    $listing = $service->listing($input);
    $f = $listing['filters'];
    $html = '<section class="cqt cqt-page cst" data-cpph-page' . ((string) ($input['abrir'] ?? '') === 'registrar' && $listing['can_register'] ? ' data-cpph-autoopen' : '') . '>'
      . '<header class="cqt-head"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">diversity_3</span></span><div><p class="cqt-eyebrow">' . ($listing['mine'] ? 'Mi portafolio' : 'Actividades comerciales · Registros') . '</p><h1>' . ($listing['mine'] ? 'Mis Club PPH' : 'Club PPH') . '</h1><p>'
      . ($listing['mine'] ? 'Los aliados del Club PPH que tienes a cargo.' : 'Los aliados del Club PPH de todo el equipo.')
      . ' ' . self::SECTIONS['aliados'][2] . '</p></div>'
      . ($listing['can_register'] ? '<button type="button" class="cqt-primary" data-cpph-new>' . self::icon('person_add') . 'Registrar aliado</button>' : '')
      . '</header>' . $nav
      . '<form class="cqt-filters cqt-list-filters" data-cpph-list-filters aria-label="Filtros del Club PPH">'
      . '<input type="hidden" name="subtab" value="aliados">'
      . ($listing['mine'] ? '<input type="hidden" name="portafolio" value="1">' : '')
      . '<input type="hidden" name="pp_estado" value="' . self::e($f['estado']) . '">'
      . '<label class="cqt-field cqt-wide"><span>Buscar</span><input type="search" name="pp_q" value="' . self::e($f['q']) . '" placeholder="Nombre, tarjeta, teléfono, documento o propiedad horizontal"></label>'
      . self::select('pp_cargo', 'Cargo', self::pairs(ClubPphService::CARGOS), $f['cargo'], 'Todos')
      . self::select('pp_mes', 'Cumpleaños en', ClubPphService::MONTHS, $f['mes'], 'Cualquier mes')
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
    if ($listing['rows'] === []) {
      return $html . '<p class="cqt-empty">No hay aliados con estos filtros.</p>';
    }
    $html .= '<div class="cqt-table-wrap"><table class="cqt-table"><thead><tr><th>Tarjeta</th><th>Aliado</th><th>Contacto</th><th>Propiedad horizontal</th><th>Consultor/a</th><th>Membresía y puntos</th><th><span class="sr-only">Acciones</span></th></tr></thead><tbody>';
    foreach ($listing['rows'] as $row) {
      $tags = (!$row['activo'] ? '<span class="cqt-tag cpph-tag--off">Inactivo</span>' : '') . ($row['fondo'] ? '<span class="cqt-tag cpph-tag--ok">En el fondo</span>' : ($row['interesado'] ? '<span class="cqt-tag">Interesado en el fondo</span>' : ''))
        . (!$row['tiene_tarjeta'] ? '<span class="cqt-tag cpph-tag--warn">Sin tarjeta</span>' : '');
      $phone = $row['telefono'] !== '' ? ($row['indicativo'] !== '' && $row['indicativo'] !== '57' ? '+' . $row['indicativo'] . ' ' : '') . $row['telefono'] : '';
      $whatsapp = $row['telefono'] !== '' ? 'https://wa.me/' . ($row['indicativo'] !== '' ? $row['indicativo'] : '57') . $row['telefono'] : '';
      $actions = '';
      if ($row['can_edit']) {
        $actions .= '<button type="button" class="cqt-secondary cqt-small" data-cpph-edit="' . $row['id'] . '">' . self::icon('edit') . 'Editar</button>';
        if (!$row['fondo']) $actions .= '<button type="button" class="cqt-secondary cqt-small" data-cpph-fund="' . $row['id'] . '" data-cpph-name="' . self::e($row['nombre']) . '">' . self::icon('savings') . 'Agregar al fondo</button>';
      }
      $html .= '<tr>'
        . '<td data-label="Tarjeta" class="cpph-nowrap"><strong>#' . self::e($row['tarjeta'] ?: '—') . '</strong><small>' . self::e($row['fecha']) . '</small></td>'
        . '<td data-label="Aliado"><strong>' . self::e($row['nombre'] ?: 'Sin nombre') . '</strong><small>' . self::e($row['cargo']) . ($row['cumpleanos'] !== '' ? ' · Cumpleaños ' . self::e(substr($row['cumpleanos'], 0, 5)) : '') . '</small>' . $tags . '</td>'
        . '<td data-label="Contacto">' . ($whatsapp !== '' ? '<a class="cqt-link" href="' . self::e($whatsapp) . '" target="_blank" rel="noopener">' . self::icon('chat') . self::e($phone) . '</a>' : '<span class="cqt-muted">Sin teléfono</span>') . '</td>'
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

  /**
   * Formulario de registro (sin $row) o de edición del aliado, para la ventana del panel.
   * @param array<string,mixed> $options ClubPphService::options()
   * @param array<string,mixed>|null $row
   */
  public static function form(array $options, ?array $row = null): string
  {
    $editing = $row !== null;
    $value = static fn(string $key): string => $editing ? trim((string) ($row[$key] ?? '')) : '';
    $birthday = $editing && (int) ($row['cumpleanos'] ?? 0) > 0 ? date('Y-m-d', (int) $row['cumpleanos']) : '';
    $country = $value('indicativo') ?: '57';
    $countries = [];
    foreach ($options['paises'] as $item) $countries[$item['value']] = $item['label'];
    $yesNo = ['Si' => 'Sí', 'No' => 'No'];
    $list = static fn(string $id, array $values): string => '<datalist id="' . $id . '">' . implode('', array_map(static fn(string $item): string => '<option value="' . self::e($item) . '"></option>', $values)) . '</datalist>';
    // Familiar, Amistad y Funcionario no trabajan en una propiedad horizontal: sus campos se ocultan y no se piden.
    $building = ClubPphService::worksInBuilding($value('cargo'));
    $buildingAttrs = ' data-cpph-building' . ($building ? ' required' : '');
    $buildingHidden = $building ? '' : ' hidden';
    $html = '<form class="cpph-form" data-cpph-form data-cpph-sin-copropiedad="' . self::e((string) json_encode(ClubPphService::CARGOS_SIN_COPROPIEDAD, JSON_UNESCAPED_UNICODE)) . '" novalidate>'
      . ($editing ? '<input type="hidden" name="id" value="' . (int) $row['_ID'] . '">' : '')
      . '<header class="cqt-viewer-head"><div><p class="cqt-eyebrow">Club PPH</p><h2 id="cpph-form-title">' . ($editing ? 'Editar aliado · tarjeta #' . self::e($value('tarjeta_bienvenida')) : 'Registrar aliado') . '</h2></div>'
      . '<button type="button" class="cqt-icon" data-cpph-close aria-label="Cerrar">' . self::icon('close') . '</button></header>'
      . '<div class="cpph-form-body">'
      . ($editing ? '' : '<p class="cqt-hint">Al guardar se le asigna la siguiente tarjeta de bienvenida y queda como aliado Bronce activo. Si lo refirió otro aliado, ese aliado recibe sus puntos por referido.</p>')
      . '<section class="cqt-panel"><h2>' . self::icon('badge') . 'Datos personales</h2><div class="cqt-grid">'
      . '<label class="cqt-field cqt-span"><span>Nombre completo <em aria-hidden="true">*</em></span><input name="nombre" value="' . self::e($value('nombre')) . '" maxlength="150" required autocomplete="off"></label>'
      . self::select('cargo', 'Cargo', self::pairs(ClubPphService::CARGOS), $value('cargo'), 'Elige el cargo', true, ' data-cpph-cargo')
      . self::select('sexo', 'Sexo', self::pairs(ClubPphService::SEXOS), $value('sexo'), 'Elige una opción', true)
      . '<label class="cqt-field"><span>Fecha de cumpleaños <em aria-hidden="true">*</em></span><input type="date" name="cumpleanos" value="' . self::e($birthday) . '" max="' . date('Y-m-d') . '" required></label>'
      . '<label class="cqt-field"><span>Documento</span><input name="documento" value="' . self::e($value('documento')) . '" inputmode="numeric" maxlength="20" autocomplete="off"></label>'
      . '<label class="cqt-field"><span>Barrio de residencia <em aria-hidden="true">*</em></span><input name="barrio_residencia" list="cpph-barrios" value="' . self::e($value('barrio_residencia')) . '" required autocomplete="off"></label>'
      . '<label class="cqt-field"><span>Municipio de residencia <em aria-hidden="true">*</em></span><input name="municipio" list="cpph-municipios" value="' . self::e($value('municipio')) . '" required autocomplete="off"></label>'
      . '</div></section>'
      . '<section class="cqt-panel"><h2>' . self::icon('apartment') . 'Contacto y propiedad horizontal</h2><div class="cqt-grid">'
      . self::select('indicativo', 'País', $countries ?: ['57' => 'Colombia (57)'], $country, 'Elige el país', true)
      . '<label class="cqt-field"><span>Número telefónico <em aria-hidden="true">*</em></span><input type="tel" name="telefono" value="' . self::e($value('telefono')) . '" inputmode="numeric" maxlength="15" required autocomplete="off" data-cpph-phone' . ($editing ? ' data-cpph-except="' . (int) $row['_ID'] . '"' : '') . '><small class="cpph-field-error" data-cpph-phone-error hidden>Este número ya está registrado en el Club PPH.</small></label>'
      . '<label class="cqt-field"><span>Correo</span><input type="email" name="correo" value="' . self::e($value('correo')) . '" maxlength="120" autocomplete="off"></label>'
      . '<label class="cqt-field cqt-span" data-cpph-building-field' . $buildingHidden . '><span>Propiedad horizontal donde trabaja <em aria-hidden="true">*</em></span><input name="nombre_copropiedad" value="' . self::e($value('nombre_copropiedad')) . '" maxlength="150"' . $buildingAttrs . ' autocomplete="off"></label>'
      . '<label class="cqt-field cqt-span" data-cpph-building-field' . $buildingHidden . '><span>Barrio de la propiedad horizontal <em aria-hidden="true">*</em></span><input name="barrio_copropiedad" list="cpph-barrios" value="' . self::e($value('barrio_copropiedad')) . '"' . $buildingAttrs . ' autocomplete="off"></label>'
      . '</div></section>'
      . '<section class="cqt-panel"><h2>' . self::icon('handshake') . 'Vinculación</h2><div class="cqt-grid">'
      . ($options['choose_consultant'] ? self::select('id_empleado', 'Consultor/a', $options['consultores'], $value('id_empleado'), $editing ? 'Sin cambiar' : 'Yo (quien registra)') : '<p class="cqt-hint cqt-span">' . ($editing ? 'Consultor/a: ' . self::e($value('empleado') ?: 'sin asignar') . '.' : 'Quedará a tu cargo como consultor/a.') . '</p>');
    if ($editing) {
      $html .= self::select('activo', '¿Activo?', $yesNo, $value('activo') === 'Si' ? 'Si' : 'No', 'Elige una opción', true)
        . self::select('tiene_tarjeta', '¿Tiene la tarjeta física?', $yesNo, $value('tiene_tarjeta') === 'Si' ? 'Si' : 'No', 'Elige una opción', true)
        . self::select('interesado_fondo', '¿Interesado en el fondo?', $yesNo, $value('interesado_fondo') === 'Si' ? 'Si' : 'No', 'Elige una opción', true)
        . '<label class="cqt-field cqt-span"><span>Observaciones</span><textarea name="observaciones" rows="3" maxlength="1000">' . self::e($value('observaciones')) . '</textarea></label>';
    } else {
      $html .= self::select('fue_referido', '¿Lo refirió otro aliado?', $yesNo, '', 'Elige una opción', true, ' data-cpph-referred')
        . '<label class="cqt-field" data-cpph-referrer hidden><span>Tarjeta del aliado que lo refirió <em aria-hidden="true">*</em></span><input name="tarjeta_referido" inputmode="numeric" maxlength="10" autocomplete="off" placeholder="Ej.: 12863"></label>'
        . self::select('desea_fondo', '¿Desea pertenecer al fondo?', $yesNo, '', 'Elige una opción', true);
    }
    return $html . '</div></section>'
      . $list('cpph-barrios', $options['barrios']) . $list('cpph-municipios', $options['municipios'])
      . '<p class="cqt-error" data-cpph-error role="alert" hidden></p></div>'
      . '<footer class="cpph-form-foot"><button type="button" class="cqt-secondary" data-cpph-close>Cancelar</button><button type="submit" class="cqt-primary" data-cpph-submit>' . self::icon($editing ? 'save' : 'person_add') . ($editing ? 'Guardar cambios' : 'Registrar aliado') . '</button></footer>'
      . '</form>';
  }
}
