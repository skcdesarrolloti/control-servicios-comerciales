<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\Calls\BrokerMarks;
use SCM\Commercial\Calls\CallSigns;
use SCM\Commercial\Calls\CommercialCallsService;
use SCM\Commercial\Calls\CommercialCallsSmartFill;
use SCM\Commercial\CommercialAccessPolicy;

/** Actividades comerciales › Llamadas: listado con filtros, formulario de la llamada, tarea e historial del contacto. */
final class CommercialCallsView
{
  private static function e($value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  /** @param array<string,mixed> $input */
  public static function page(array $input, CommercialCallsService $service, CommercialAccessPolicy $policy): string
  {
    $listing = $service->listing($input);
    $options = $service->options();
    $f = $listing['filters'];
    $team = $service->seesTeam();
    $select = static function (string $name, string $label, array $values, string $current, string $empty): string {
      $html = '<label class="ccl-field"><span>' . $label . '</span><select name="' . $name . '"><option value="">' . $empty . '</option>';
      foreach ($values as $value => $text) {
        $html .= '<option value="' . self::e($value) . '"' . ((string) $value === $current ? ' selected' : '') . '>' . self::e($text) . '</option>';
      }
      return $html . '</select></label>';
    };
    $list = static fn(array $values): array => array_combine($values, $values) ?: [];
    $employees = [];
    foreach ($options['funcionarios'] as $employee) {
      $employees[(string) $employee['id']] = (string) $employee['name'];
    }
    $html = '<section class="ccl" data-ccl-page>'
      . '<header class="ccl-head"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">call</span></span><div><p class="ccl-eyebrow">Actividades comerciales</p><h1>Llamadas</h1><p>' . ($team ? 'Las llamadas de todo el equipo.' : 'Tus llamadas: las asignadas a ti y las que registraste.') . ' Cada llamada es una solicitud con su propio medio.</p></div>'
      . ($policy->canAct('llamadas_crear') ? '<button type="button" class="ccl-primary" data-ccl-new><span class="material-symbols-outlined" aria-hidden="true">add_call</span>Registrar llamada</button>' : '')
      . '</header>'
      . '<form class="ccl-filters" data-ccl-filters aria-label="Filtros de llamadas">'
      . '<label class="ccl-field ccl-field-wide"><span>Buscar</span><input type="search" name="ll_q" value="' . self::e($f['q']) . '" placeholder="Nombre, celular, correo o número de llamada"></label>'
      . $select('ll_medio', 'Medio', $list($options['medios_filtro']), $f['medio'], 'Todos')
      . $select('ll_tema', 'Motivo', $list($options['temas']), $f['tema'], 'Todos')
      . $select('ll_estado', 'Estado', ['pendientes' => 'Pendientes de crear tarea', 'con_tarea' => 'Con tarea', 'no_merece' => 'No merecen tarea'], $f['estado'], 'Todos')
      . $select('ll_comisionista', '¿Comisionista?', ['Si' => 'Comisionistas', 'No' => 'No comisionistas', CommercialCallsService::UNCONFIRMED => 'Por confirmar'], $f['comisionista'], 'Todos')
      . ($service->asksSign() ? $select('ll_aviso', '¿Qué aviso vio?', ['con' => 'Se sabe cuál', 'falta' => 'Falta saber cuál'], $f['aviso'] ?? '', 'Todas') : '')
      . ($service->asksDiscard() ? $select('ll_descarte', 'Descartes', ['pendientes' => 'Pendientes', 'aprobar' => 'Por aprobar', 'visitas' => 'Pidieron visita y no tienen tarea', 'vencidos' => 'Corrección vencida', 'validados' => 'Validados', 'historicos' => 'Sin causa registrada'], $f['descarte'] ?? '', 'Todos') : '')
      . $select('ll_inmediato', '¿Cliente inmediato?', ['Si' => 'Inmediatos', 'No' => 'Para más adelante'], $f['inmediato'], 'Todos')
      . $select('ll_mes', 'Mes que necesita', $list($options['meses']), $f['mes'], 'Todos')
      . ($team ? $select('ll_empleado', 'Responsable', $employees, $f['empleado'], 'Todo el equipo') : '')
      . '<label class="ccl-field"><span>Desde</span><input type="date" name="ll_desde" value="' . self::e($f['desde']) . '"></label>'
      . '<label class="ccl-field"><span>Hasta</span><input type="date" name="ll_hasta" value="' . self::e($f['hasta']) . '"></label>'
      . '<label class="ccl-field"><span>Aliado Club PPH</span><input type="search" name="ll_tarjeta" value="' . self::e($f['tarjeta']) . '" placeholder="Tarjeta o nombre"></label>'
      . '<div class="ccl-filter-actions"><button type="submit" class="ccl-primary">Filtrar</button><button type="button" class="ccl-secondary" data-ccl-clear>Limpiar</button></div>'
      . '</form>'
      . '<div data-ccl-results aria-live="polite">' . self::results($listing, $service, $policy) . '</div>'
      . '<div class="fixed inset-0 z-50 items-center justify-center p-3 sm:p-5 lg:p-7 bg-[#061D49]/50 backdrop-blur-md commercial-modal overflow-y-auto" id="commercial-call-modal" role="dialog" aria-modal="true" aria-labelledby="ccl-modal-title"><div class="ccl-modal" role="document" data-ccl-modal></div></div>'
      . '</section>';
    return $html;
  }

  /** @param array<string,mixed> $listing */
  public static function results(array $listing, CommercialCallsService $service, CommercialAccessPolicy $policy): string
  {
    $counts = $listing['counts'];
    $current = $listing['filters']['estado'];
    $chips = [['', 'Llamadas', $counts['total']], ['pendientes', 'Pendientes de crear tarea', $counts['pendientes']], ['con_tarea', 'Con tarea', $counts['con_tarea']]];
    $html = '<div class="ccl-chips">';
    foreach ($chips as [$key, $label, $value]) {
      $html .= '<button type="button" class="ccl-chip' . ($current === $key ? ' is-active' : '') . '" data-ccl-state="' . $key . '" aria-pressed="' . ($current === $key ? 'true' : 'false') . '"><strong>' . number_format($value, 0, ',', '.') . '</strong>' . $label . '</button>';
    }
    foreach ([['ll_comisionista', 'comisionista', 'Si', 'Comisionistas', $counts['comisionistas']], ['ll_inmediato', 'inmediato', 'No', 'Para más adelante', $counts['mas_adelante']]] as [$name, $filter, $wanted, $label, $value]) {
      $on = $listing['filters'][$filter] === $wanted;
      $html .= '<button type="button" class="ccl-chip' . ($on ? ' is-active' : '') . '" data-ccl-toggle="' . $name . '" data-value="' . $wanted . '" aria-pressed="' . ($on ? 'true' : 'false') . '"><strong>' . number_format($value, 0, ',', '.') . '</strong>' . $label . '</button>';
    }
    $html .= '<span class="ccl-chip is-static"><strong>' . number_format($counts['pph'], 0, ',', '.') . '</strong>Clientes dados por Club PPH</span></div>';
    if ($listing['rows'] === []) {
      return $html . '<p class="ccl-empty">No hay llamadas con estos filtros.</p>';
    }
    $canTask = $policy->canAct('llamadas_tarea');
    $canCreate = $policy->canAct('llamadas_crear');
    $canOpenTask = $policy->canAct('ver_ticket');
    $contacts = $service->managesContacts();
    $html .= '<div class="ccl-table-wrap"><table class="ccl-table"><thead><tr><th>Fecha</th><th>Contacto</th><th>Motivo</th><th>Medio</th><th>Responsable</th><th>Tarea</th><th><span class="sr-only">Acciones</span></th></tr></thead><tbody>';
    foreach ($listing['rows'] as $row) {
      $id = (int) $row['id'];
      $partner = $row['tarjeta'] !== '' || $row['aliado'] !== '' ? '<small class="ccl-partner">' . self::e(trim($row['aliado'] . ' · ' . $row['tarjeta'], ' ·')) . '</small>' : '';
      // Si el contacto tiene varias solicitudes sin tarea, el botón pregunta de cuál (data-ccl-pick); con una sola, la abre.
      if ($row['tarea'] > 0) {
        $status = '<span class="ccl-status">' . self::e(empty($row['tarea_existe']) ? 'Eliminada' : ($row['tarea_estado'] ?: 'Sin estado')) . '</span>';
        $task = ($canOpenTask && !empty($row['tarea_existe']) ? '<button type="button" class="ccl-link" data-commercial-open-case="' . (int) $row['tarea'] . '">#' . (int) $row['tarea'] . '</button>' : '<span>#' . (int) $row['tarea'] . '</span>') . $status
          // Ligada: el cliente volvió por este medio con el mismo interés de esa tarea (no la creó esta llamada).
          . (!empty($row['ligada']) ? '<span class="ccl-tag is-same" title="Volvió por este medio con el mismo interés: no se creó otra tarea">Mismo interés</span>' : '');
      } elseif ($row['merece'] === 'No') {
        // Marcada que no merece tarea: solo se dice. Para crearla, primero se edita la llamada y se marca que sí la merece.
        $reason = $row['descarte'] ?? null;
        $task = $reason === null ? '<span class="ccl-muted">No merece tarea</span>'
          : '<span class="ccl-status' . ($reason['alerta'] || $reason['estado'] === 'pendiente' ? ' is-warning' : '') . '">' . self::e($reason['texto']) . '</span>' . ($reason['detalle'] !== '' ? '<small>' . self::e($reason['detalle']) . '</small>' : '')
            . '<button type="button" class="ccl-link" data-ccl-discard="' . $id . '">Ver descarte</button>';
      } else {
        // Merece tarea (o no se definió en registros antiguos) y aún no la tiene: al crearla queda que sí la merecía.
        $task = $canTask && $row['editable'] ? '<button type="button" class="ccl-task-button" data-ccl-task="' . $id . '" data-ccl-pick>Crear tarea</button>' : '<span class="ccl-status is-warning">Pendiente</span>';
      }
      $actions = '<button type="button" class="ccl-icon" data-ccl-history="' . $id . '" aria-label="Historial del contacto de ' . self::e($row['cliente']) . '" title="Historial del contacto"><span class="material-symbols-outlined" aria-hidden="true">history</span></button>';
      if ($row['editable']) {
        $actions .= '<button type="button" class="ccl-icon" data-ccl-edit="' . $id . '" aria-label="Editar llamada de ' . self::e($row['cliente']) . '" title="Editar llamada"><span class="material-symbols-outlined" aria-hidden="true">edit</span></button>';
      }
      if ($contacts) {
        $actions .= '<button type="button" class="ccl-icon" data-contact-manage="llamadas:' . $id . '" aria-label="Gestionar contacto de ' . self::e($row['cliente']) . '" data-scm-tip="Gestionar contacto" data-scm-tip-detail="Registra si no quiere publicidad, pide una pausa o el número está equivocado."><span class="material-symbols-outlined" aria-hidden="true">do_not_disturb_on</span></button>';
      }
      if (!empty($row['borrable'])) {
        $actions .= self::deleteButton($id, (string) $row['cliente']);
      }
      if ($canCreate) {
        $actions .= '<button type="button" class="ccl-icon" data-ccl-repeat="' . $id . '" aria-label="Nueva solicitud de ' . self::e($row['cliente']) . '" title="Nueva solicitud de este contacto"><span class="material-symbols-outlined" aria-hidden="true">add_call</span></button>';
      }
      $quiet = $service->contactLabel($row);
      $tags = ($quiet !== '' ? '<span class="ccl-tag is-quiet">' . self::e($quiet) . '</span>' : '') . ($row['comisionista'] ? '<span class="ccl-tag">Comisionista' . (($row['comisionista_fuente'] ?? '') === BrokerMarks::VERIFIED ? ' · comprobado' : '') . '</span>' : '')
        . ($row['mas_adelante'] ? '<span class="ccl-tag is-later">' . self::e($row['mes'] !== '' ? 'Para ' . $row['mes'] : 'Para más adelante') . '</span>' : '');
      $sign = is_array($row['aviso'] ?? null) ? '<small data-ccl-row-sign="' . self::e($row['aviso']['estado'] ?: 'falta') . '">' . self::e($row['aviso']['texto']) . '</small>' : '';
      $html .= '<tr data-ccl-row="' . $id . '">'
        . '<td data-label="Fecha">' . self::e($row['fecha'] ?: 'Sin fecha') . (($row['hora'] ?? '') !== '' ? '<small>' . self::e($row['hora']) . '</small>' : '') . '</td>'
        . '<td data-label="Contacto"><strong>' . self::e($row['cliente'] ?: 'Sin nombre') . '</strong><small>' . self::e($row['celular']) . '</small><small>' . self::e($row['email']) . '</small>' . ($tags !== '' ? '<div class="ccl-tags">' . $tags . '</div>' : '')
          // Una fila por persona: si tiene más solicitudes, se ven en su historial.
          . ((int) ($row['solicitudes'] ?? 1) > 1 ? '<button type="button" class="ccl-requests" data-ccl-history="' . $id . '" title="Ver todas sus solicitudes"><span class="material-symbols-outlined" aria-hidden="true">history</span>' . (int) $row['solicitudes'] . ' solicitudes</button>' : '')
          . '</td>'
        . '<td data-label="Motivo">' . self::e($row['tema']) . ($row['tipo'] !== '' || $row['inmueble'] !== '' ? '<small>' . self::e(trim($row['tipo'] . ($row['inmueble'] !== '' ? ' · #' . $row['inmueble'] : ''), ' ·')) . '</small>' : '') . '</td>'
        . '<td data-label="Medio">' . self::e($row['medio'] ?: 'Sin medio') . $partner . $sign . '</td>'
        . '<td data-label="Responsable">' . self::e($row['responsable'] ?: 'Sin asignar') . '</td>'
        . '<td data-label="Tarea"><div class="ccl-task">' . $task . '</div></td>'
        . '<td data-label="Acciones"><div class="ccl-actions">' . $actions . '</div></td></tr>';
    }
    $html .= '</tbody></table></div>';
    $pages = (int) ceil($listing['total'] / $listing['per_page']);
    if ($pages > 1) {
      $page = $listing['page'];
      $html .= '<nav class="ccl-pager" aria-label="Páginas de llamadas"><button type="button" class="ccl-secondary" data-ccl-page-to="' . ($page - 1) . '"' . ($page <= 1 ? ' disabled' : '') . '>Anterior</button><span>Página ' . $page . ' de ' . $pages . '</span><button type="button" class="ccl-secondary" data-ccl-page-to="' . ($page + 1) . '"' . ($page >= $pages ? ' disabled' : '') . '>Siguiente</button></nav>';
    }
    return $html;
  }

  /** @param list<string> $values */
  private static function selectField(string $name, string $label, array $values, string $current, bool $required, string $class = ''): string
  {
    if ($current !== '' && !in_array($current, $values, true)) {
      $values[] = $current;
    }
    $html = '<label class="ccl-field ' . $class . '"><span>' . $label . ($required ? ' <em aria-hidden="true">*</em>' : '') . '</span><select name="' . $name . '"' . ($required ? ' required' : '') . '><option value="">Elige una opción</option>';
    foreach ($values as $value) {
      $html .= '<option value="' . self::e($value) . '"' . ($value === $current ? ' selected' : '') . '>' . self::e($value) . '</option>';
    }
    return $html . '</select></label>';
  }

  /** @param list<array{value:string,label:string}> $pairs */
  private static function pairField(string $name, string $label, array $pairs, string $current, bool $required): string
  {
    $html = '<label class="ccl-field"><span>' . $label . ($required ? ' <em aria-hidden="true">*</em>' : '') . '</span><select name="' . $name . '"' . ($required ? ' required' : '') . '><option value="">Elige una opción</option>';
    foreach ($pairs as $pair) {
      $html .= '<option value="' . self::e($pair['value']) . '"' . ($pair['value'] === $current ? ' selected' : '') . '>' . self::e($pair['label']) . '</option>';
    }
    return $html . '</select></label>';
  }

  private static function input(string $name, string $label, string $value, string $type = 'text', bool $required = false, string $extra = '', string $class = ''): string
  {
    return '<label class="ccl-field ' . $class . '"><span>' . $label . ($required ? ' <em aria-hidden="true">*</em>' : '') . '</span><input type="' . $type . '" name="' . $name . '" value="' . self::e($value) . '"' . ($required ? ' required' : '') . ' ' . $extra . '></label>';
  }

  /**
   * @param list<string> $values
   * @param list<string> $checked
   */
  private static function checks(string $name, string $label, array $values, array $checked): string
  {
    if ($values === [] && $checked === []) {
      return '';
    }
    $html = '<fieldset class="ccl-checks"><legend>' . $label . '</legend>';
    foreach (array_values(array_unique(array_merge($values, $checked))) as $value) {
      $html .= '<label><input type="checkbox" name="' . $name . '[]" value="' . self::e($value) . '"' . (in_array($value, $checked, true) ? ' checked' : '') . '><span>' . self::e($value) . '</span></label>';
    }
    return $html . '</fieldset>';
  }

  private static function modalHead(string $title, string $subtitle): string
  {
    return '<header class="ccl-modal-head"><div><h2 id="ccl-modal-title">' . self::e($title) . '</h2><p>' . self::e($subtitle) . '</p></div><button type="button" class="ccl-icon" data-ccl-close aria-label="Cerrar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></header>';
  }

  /**
   * @param array<string,mixed> $data
   * @param array<string,mixed> $options
   */
  public static function form(array $data, array $options): string
  {
    $call = $data['call'];
    $mode = $data['mode'];
    $v = static fn(string $key): string => trim((string) ($call[$key] ?? ''));
    $yesNo = ['Si', 'No'];
    $editing = $mode === 'edit';
    $savedMedio = $v('medio');
    // Sin tarea, el medio y si merece tarea se pueden corregir; con tarea quedan fijos (la tarea ya los heredó).
    $correctable = $editing && !empty($data['can_correct']);
    $lockedMedio = $editing && $savedMedio !== '' && !$correctable;
    $pph = (string) $options['pph_medio'];
    $hasPartner = !in_array($v('id_pph'), ['', '0'], true);
    $titles = ['new' => ['Registrar llamada', 'Registra el contacto y el medio por el que llegó.'], 'repeat' => ['Nueva solicitud', 'Ya conocemos a este contacto. Elige el medio por el que llegó esta vez.'], 'edit' => ['Editar llamada #' . (int) ($call['_ID'] ?? 0), $correctable ? 'Corrige los datos del contacto, el medio y si merece tarea.' : 'Aquí solo se corrigen los datos personales del contacto.']];
    [$title, $subtitle] = $titles[$mode];
    $origin = '';
    if ($lockedMedio) {
      $origin = '<div class="ccl-locked"><span class="material-symbols-outlined" aria-hidden="true">lock</span><div><strong>Medio: ' . self::e($savedMedio) . '</strong><p>Esta llamada ya tiene su tarea, que heredó el medio: queda fijo. El motivo, el inmueble y la asignación son de esta solicitud. Si algo de eso cambia, usa <strong>Nueva solicitud</strong> y quedará en su historial.</p></div></div>';
    } elseif ($correctable) {
      // Ligada por mismo interés a una tarea que no creó: se corrige el medio, pero no si merece tarea.
      $origin = '<div class="ccl-grid">' . self::selectField('medio', 'Medio', $options['medios'], $savedMedio, $savedMedio !== '')
        . (!empty($data['can_correct_merit']) || !array_key_exists('can_correct_merit', $data) ? self::selectField('merece_ticket', '¿Merece tarea?', $yesNo, $v('merece_ticket'), $v('merece_ticket') !== '') : '') . '</div>'
        . '<p class="ccl-hint">Corrige el medio solo si se registró mal: si la persona volvió por otro medio, usa <strong>Nueva solicitud</strong>. Si pasa a merecer tarea, al guardar se abre su tarea. El motivo, el inmueble y la asignación no cambian aquí.</p>';
    } else {
      $origin = self::selectField('medio', 'Medio', $options['medios'], '', !$editing) . '<p class="ccl-hint">Revísalo bien: después de crear su tarea no se puede cambiar.</p>';
    }
    if ($hasPartner && ($lockedMedio || $correctable)) {
      $origin .= '<p class="ccl-partner-box"' . ($correctable ? ' data-ccl-pph' : '') . '><span class="material-symbols-outlined" aria-hidden="true">loyalty</span>Aliado Club PPH: <strong>' . self::e(trim($v('nombre_pph') . ' · ' . $v('tarjeta_pph'), ' ·')) . '</strong></p>';
    } elseif (!$hasPartner) {
      $origin .= '<div class="ccl-card" data-ccl-pph' . ($savedMedio === $pph ? '' : ' hidden') . '><label class="ccl-field"><span>Tarjeta del aliado Club PPH' . ($editing ? '' : ' <em aria-hidden="true">*</em>') . '</span><input type="text" name="tarjeta_pph" value="" autocomplete="off"></label><p class="ccl-hint" data-ccl-card-result role="status">El aliado queda ligado a este cliente para poder sumarle los puntos.</p></div>';
    }
    // Con tarea, corregir nombre, correo, celular o país también corrige la tarea y la ficha del cliente.
    $taskId = (int) ($data['task_id'] ?? 0);
    $lock = $editing && $taskId > 0 && empty($data['can_fix_contact']) ? 'readonly' : '';
    $contactNote = !$editing || $taskId === 0 ? ''
      : ($lock !== ''
        ? '<p class="ccl-hint"><span class="material-symbols-outlined" aria-hidden="true">lock</span> Esta llamada tiene la tarea #' . $taskId . ': el nombre, el correo, el celular y el país los corrige quien tiene el permiso <strong>Editar datos de la tarea</strong>, porque también corrigen la tarea.</p>'
        : '<p class="ccl-hint">Si corriges el nombre, el correo, el celular o el país, también se corrigen la tarea #' . $taskId . ' (queda una nota interna) y la ficha del cliente.</p>');
    $html = self::modalHead($title, $subtitle)
      . '<form class="ccl-form" data-ccl-form data-pph-medio="' . self::e($pph) . '" novalidate>'
      . '<input type="hidden" name="id" value="' . ($mode === 'edit' ? (int) $call['_ID'] : 0) . '">'
      . '<div class="ccl-modal-body">'
      . '<p class="ccl-error" data-ccl-error role="alert" hidden></p>'
      . ($editing ? '' : self::smartFill())
      . '<h3>Contacto</h3>' . $contactNote . '<div class="ccl-grid-6">'
      . self::input('celular', 'Celular', $v('celular'), 'tel', true, 'inputmode="numeric" data-ccl-phone placeholder="Sin indicativo"' . ($lock !== '' ? ' ' . $lock : ''))
      . self::input('cliente', 'Nombre', $v('cliente'), 'text', true, $lock, 'ccl-wide')
      . self::input('email', 'Correo', $v('email'), 'email', !$editing || $v('email') !== '', $lock, 'ccl-wide')
      . ($lock !== ''
        ? str_replace('<select ', '<select disabled ', self::pairField('indicativo_bloqueado', 'País', $options['paises'], $v('indicativo'), false)) . '<input type="hidden" name="indicativo" value="' . self::e($v('indicativo')) . '">'
        : self::pairField('indicativo', 'País', $options['paises'], $v('indicativo'), !$editing || $v('indicativo') !== ''))
      . self::input('celular_wsp', 'Celular WhatsApp', $v('celular_wsp'), 'tel', false, 'inputmode="numeric"')
      . self::input('usuario_wsp', 'Usuario WhatsApp', $v('usuario_wsp'), 'text', false, '', 'ccl-wide')
      . '</div>'
      . '<div class="ccl-repeat" data-ccl-contact role="status" hidden></div>'
      . '<h3>Origen</h3><div class="ccl-origin">' . $origin . '</div>' . self::signBox($data['aviso'] ?? null, $editing, $savedMedio);
    if ($editing) {
      $repeat = !empty($data['can_repeat']) ? '<button type="button" class="ccl-secondary" data-ccl-repeat="' . (int) $call['_ID'] . '">Nueva solicitud</button>' : '';
      return $html . CallDiscardsView::fields($data['descarte'] ?? null, $v('merece_ticket') === 'No') . self::brokerBox($data['broker'] ?? null) . '</div><footer class="ccl-modal-foot"><button type="button" class="ccl-secondary" data-ccl-close>Cancelar</button>' . $repeat . '<button type="submit" class="ccl-primary">Guardar cambios</button></footer></form>';
    }
    $money = 'inputmode="numeric" autocomplete="off" data-ccl-money';
    $employees = array_map(static fn(array $employee): array => ['value' => (string) $employee['id'], 'label' => (string) $employee['name']], $options['funcionarios']);
    // Una solicitud nueva de un contacto que ya mereció tarea lleva tarea sin preguntar; si nunca la mereció, se pregunta.
    $merit = $mode === 'repeat' && !empty($data['deserved'])
      ? '<input type="hidden" name="merece_ticket" value="Si"><p class="ccl-hint ccl-wide">Al guardar se abre su tarea para la persona asignada.</p>'
      : self::selectField('merece_ticket', '¿Merece tarea?', $yesNo, '', true);
    return $html
      . '<h3>Solicitud</h3><div class="ccl-grid">'
      . self::input('fecha', 'Fecha', (new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota')))->format('Y-m-d'), 'date', true)
      // La hora cuenta para medir los medios: viene la de ahora; si la llamada fue antes, se corrige.
      . self::input('hora', 'Hora', (new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota')))->format('H:i'), 'time', true)
      . '</div>'
      // Si el contacto tiene una tarea abierta, commercial-calls.js pregunta aquí si es lo mismo que ya pidió o algo diferente.
      . '<div class="ccl-same" data-ccl-open-tasks role="group" aria-label="Tareas abiertas del contacto" hidden></div>'
      // Lo mismo que ya pidió: la solicitud se copia de su tarea, así que todo esto se oculta (data-ccl-linked-hide).
      . '<div class="ccl-grid" data-ccl-linked-hide="1">'
      . self::selectField('tema_ayuda', 'Motivo', $options['temas'], '', true)
      // En captación se pregunta para qué ofrece el inmueble; queda en la descripción (la llamada no tiene columna propia).
      . '<div data-ccl-topic-field="captacion" hidden>' . self::selectField('oferta', '¿Para qué ofrece el inmueble?', array_keys(CommercialCallsService::CLIENT_TOPICS), '', true) . '</div>'
      . '<div data-ccl-topic-field="codigo" hidden>' . self::needed(self::selectField('tiene_codigo', '¿Pregunta por un inmueble con código?', $yesNo, '', false), 'oferta') . '</div>'
      . '<div data-ccl-code-field hidden>' . self::input('id_inmueble', 'Código del inmueble', '', 'text', false, 'inputmode="numeric" data-ccl-property-code') . '</div>'
      . '</div>'
      . '<p class="ccl-hint" data-ccl-property-result data-ccl-linked-hide role="status" hidden></p>'
      . '<div data-ccl-property-fields data-ccl-linked-hide hidden><div class="ccl-grid">'
      // Tipo, destinación y barrio: obligatorios en arriendo, venta y captación (commercial-calls.js, data-ccl-needed).
      . self::needed(self::selectField('tipo_inmueble', 'Tipo de inmueble', $options['tipos'], '', false))
      // En captación solo se piden tipo, destinación y barrio: uso y factores se ocultan (data-ccl-topic-field="detalle").
      . self::needed(self::selectField('destinacion', 'Destinación', $options['destinaciones'], '', false))
      . '<div data-ccl-topic-field="detalle">' . self::listField('uso', 'Uso', $options['usos'], '') . '</div>'
      . self::needed(self::neighborhoodField('', $options['barrios'] ?? [], false))
      . self::adMatchField('')
      . self::otherNeighborhoodsField($options['barrios'] ?? [], [])
      . '<div data-ccl-topic-field="presupuesto" hidden>' . self::needed(self::selectField('tiene_presupuesto', '¿El cliente cuenta con presupuesto?', $yesNo, '', false), 'oferta') . '</div>'
      . self::budgetFields([])
      . '</div>'
      . '<div data-ccl-topic-field="detalle">' . self::factorsField('factores_importantes', $options['factores'], $data['factores']) . '</div>'
      . '</div>'
      // Tipo de cliente va abajo y solo para quien busca en arriendo o venta (commercial-calls.js lo muestra y lo vuelve obligatorio).
      . '<div data-ccl-topic-field="cliente" data-ccl-linked-hide hidden><h3>Tipo de cliente</h3><div class="ccl-grid">'
      . self::purposeField($options['propositos'] ?? [], '')
      // comisionista_leido: lo que puso la IA; se vacía si la persona lo elige (commercial-calls.js).
      . self::selectField('comisionista', '¿Es comisionista?', ['Si', 'No', CommercialCallsService::UNCONFIRMED], '', true) . '<input type="hidden" name="comisionista_leido" value="">'
      . self::selectField('cliente_inmediato', '¿Cliente inmediato?', ['Si', 'No', CommercialCallsService::UNCONFIRMED], '', true)
      . '<div data-ccl-month hidden>' . self::selectField('mes_inmueble', 'Mes en que necesita el inmueble', $options['meses'], '', false) . '</div>'
      . '</div></div>'
      // La descripción se arma sola con los datos de arriba mientras nadie la escriba a mano (commercial-calls.js).
      . '<div class="ccl-field"><div class="ccl-desc-head"><label for="ccl-descripcion">Descripción</label>'
      . '<button type="button" class="ccl-desc-compose" data-ccl-compose><span class="material-symbols-outlined" aria-hidden="true">auto_fix_high</span>Armar con los datos</button></div>'
      . '<textarea id="ccl-descripcion" name="descripcion" rows="3" data-ccl-auto-desc="1"></textarea>'
      . '<p class="ccl-hint">Se arma sola con lo que eliges arriba; si la escribes tú, se respeta lo tuyo.</p></div>'
      . '<div data-ccl-linked-hide="1"><h3>Asignación</h3><div class="ccl-grid">'
      . $merit
      . self::pairField('id_empleado', 'Asignar a', $employees, $v('id_empleado'), true)
      . '</div>' . CallDiscardsView::fields($data['descarte'] ?? null, false) . '</div></div><footer class="ccl-modal-foot"><button type="button" class="ccl-secondary" data-ccl-close>Cancelar</button><button type="submit" class="ccl-primary">Guardar llamada</button></footer></form>';
  }

  /**
   * ¿Qué aviso vio? Sale cuando el medio es un aviso (commercial-calls.js). En una llamada nueva hay que decir cuál o por qué no
   * se sabe; al editar, es para completarlo o corregirlo.
   * @param array{medios:list<string>,avisos:list<array{codigo:string,texto:string,detalle:string}>,actual:array{estado:string,codigo:string,texto:string},motivo:string}|null $sign
   */
  private static function signBox(?array $sign, bool $editing, string $medio): string
  {
    if ($sign === null || $sign['medios'] === []) {
      return '';
    }
    $current = $sign['actual']['codigo'];
    $known = array_column($sign['avisos'], 'codigo');
    $options = '';
    foreach (array_merge($current !== '' && !in_array($current, $known, true) ? [['codigo' => $current, 'texto' => '#' . $current, 'detalle' => 'Ya no está puesto']] : [], $sign['avisos']) as $item) {
      $options .= '<option value="' . self::e($item['codigo']) . '" data-chip="#' . self::e($item['codigo']) . '" data-detail="' . self::e($item['detalle']) . '"' . ($item['codigo'] === $current ? ' selected' : '') . '>' . self::e($item['texto']) . '</option>';
    }
    $reasons = [];
    foreach (CallSigns::REASONS as $key => $label) {
      $reasons[] = ['value' => $key, 'label' => $label];
    }
    return '<div data-ccl-sign data-medios="' . self::e((string) json_encode($sign['medios'], JSON_UNESCAPED_UNICODE)) . '" data-medio="' . self::e($medio) . '"' . (in_array($medio, $sign['medios'], true) ? '' : ' hidden') . '><h3 class="mb-2">¿Qué aviso vio?</h3>'
      . ($editing ? '<div class="ccl-locked"><span class="material-symbols-outlined" aria-hidden="true">signpost</span><div><strong>' . self::e($sign['actual']['texto']) . '</strong><p>Complétalo o corrígelo aquí. Queda guardado quién lo cambió y cuándo; el medio de la llamada no cambia.</p></div></div>' : '')
      . '<div class="ccl-grid"><label class="ccl-field ccl-wide"><span>Aviso que vio</span><select name="aviso_codigo[]" multiple data-max="1" data-close-on-pick data-allow-create data-placeholder="Código, barrio o punto de referencia">' . $options . '</select></label>'
      . self::pairField('aviso_pendiente', 'Si no se sabe cuál, ¿por qué?', $reasons, $sign['motivo'], false) . '</div>'
      . '<p class="ccl-hint" data-ccl-sign-same hidden><button type="button" class="ccl-link" data-ccl-sign-use></button></p>'
      . '<p class="ccl-hint" data-ccl-sign-result role="status">Es el aviso que lo hizo llamar, aunque pregunte por otro inmueble. Si ya no está puesto, escribe su código.</p></div>';
  }

  /**
   * Al editar: si es comisionista, cómo se sabe y, con su permiso, corregirlo.
   * @param array{texto:string,detalle:string,puede:bool}|null $broker
   */
  private static function brokerBox(?array $broker): string
  {
    if ($broker === null) {
      return '';
    }
    $html = '<h3>¿Es comisionista?</h3><div class="ccl-locked"><span class="material-symbols-outlined" aria-hidden="true">handshake</span><div><strong>' . self::e($broker['texto']) . '</strong>'
      . ($broker['detalle'] !== '' ? '<p>' . self::e($broker['detalle']) . '</p>' : '') . '</div></div>';
    if (!$broker['puede']) {
      return $html;
    }
    $proofs = [];
    foreach (BrokerMarks::PROOFS as $key => [$label]) {
      $proofs[] = ['value' => $key, 'label' => $label];
    }
    return $html . '<div class="ccl-grid">'
      . self::pairField('marca', 'Cambiar a', [['value' => 'Si', 'label' => 'Sí, es comisionista'], ['value' => 'No', 'label' => 'No es comisionista'], ['value' => CommercialCallsService::UNCONFIRMED, 'label' => 'Por confirmar']], '', false)
      . self::pairField('marca_soporte', '¿Cómo se sabe?', $proofs, '', false)
      . '</div>' . self::input('marca_nota', 'Nota', '', 'text', false, 'maxlength="' . BrokerMarks::MAX_NOTE . '" placeholder="Qué se comprobó. Si solo lo dijo el cliente, es opcional" autocomplete="off"')
      . '<p class="ccl-hint">Vale solo para esta llamada y no bloquea a nadie. Que una persona llame varias veces no la hace comisionista.</p>';
  }

  /**
   * Campo obligatorio según el motivo: commercial-calls.js lo vuelve obligatorio y muestra su asterisco. Sin $when, en
   * arriendo, venta y captación; con 'oferta', solo en arriendo y venta.
   */
  private static function needed(string $html, string $when = ''): string
  {
    $html = (string) preg_replace('/<(select|input) /', '<$1 data-ccl-needed' . ($when !== '' ? '="' . $when . '"' : '') . ' ', $html, 1);
    return (string) preg_replace('#</span>#', ' <em aria-hidden="true" data-ccl-needed-mark hidden>*</em></span>', $html, 1);
  }

  /**
   * ¿Para qué lo quiere? (lista «Propósito del cliente» de Configuración › Motivos y listas).
   * @param list<string> $options
   */
  private static function purposeField(array $options, string $current): string
  {
    return self::listField('proposito', '¿Para qué lo quiere?', $options, $current);
  }

  /**
   * Lista de Configuración › Motivos y listas (propósito, uso), obligatoria en arriendo y venta: con «Otro» se escribe
   * cuál en {campo}_otro y queda en la lista (commercial-calls.js muestra ese campo).
   * @param list<string> $options
   */
  private static function listField(string $name, string $label, array $options, string $current): string
  {
    if ($current !== '' && !in_array($current, $options, true)) {
      $options = array_merge([$current], $options);
    }
    return str_replace('<select ', '<select data-ccl-other ', self::selectField($name, $label, $options, $current, true))
      . '<div data-ccl-other-box="' . $name . '" hidden>' . self::input($name . '_otro', '¿Cuál?', '', 'text', true, 'maxlength="80" placeholder="Hasta 5 palabras" autocomplete="off"') . '</div>';
  }

  /**
   * Factores importantes (lista de Configuración › Motivos y listas): en arriendo y venta se marca al menos uno; con «Otro»
   * se escribe cuál en factores_otro y queda en la lista.
   * @param list<string> $values
   * @param list<string> $checked
   */
  private static function factorsField(string $name, array $values, array $checked): string
  {
    $html = str_replace(['<fieldset class="ccl-checks"><legend>Factores importantes</legend>'], ['<fieldset class="ccl-checks" data-ccl-factors><legend>Factores importantes <em aria-hidden="true">*</em></legend>'], self::checks($name, 'Factores importantes', $values, $checked));
    return $html . '<div data-ccl-other-box="factores" hidden>' . self::input('factores_otro', '¿Cuál otro factor?', '', 'text', true, 'maxlength="80" placeholder="Hasta 5 palabras" autocomplete="off"') . '</div>';
  }

  /**
   * Barrio: se escoge de la lista (o se escribe si no está); con código del inmueble se toma el suyo y queda fijo.
   * @param list<string> $barrios
   */
  private static function neighborhoodField(string $value, array $barrios, bool $fromProperty): string
  {
    $options = '';
    foreach ($barrios as $barrio) {
      $options .= '<option value="' . self::e((string) $barrio) . '"></option>';
    }
    return '<label class="ccl-field"><span>Barrio</span><input type="text" name="barrio" value="' . self::e($value) . '" list="ccl-barrios" autocomplete="off" maxlength="120" placeholder="Escoge o escribe el barrio (o «Sin preferencia»)" data-ccl-barrio' . ($fromProperty ? ' readonly title="Es el barrio del inmueble"' : '') . '></label>'
      . '<datalist id="ccl-barrios">' . $options . '</datalist>';
  }

  /**
   * Presupuesto del cliente: el máximo (obligatorio si dijo que tiene), el mínimo si lo dio y, en arriendo, si incluye la
   * administración. commercial-calls.js los muestra al responder que sí cuenta con presupuesto.
   * @param array<string,mixed> $row
   */
  private static function budgetFields(array $row): string
  {
    $money = 'inputmode="numeric" autocomplete="off" data-ccl-money';
    $value = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
    return '<div data-ccl-budget-field hidden>' . self::input('presupuesto', 'Presupuesto máximo <em aria-hidden="true">*</em>', CommercialCallsService::money($value('presupuesto')), 'text', false, $money) . '</div>'
      . '<div data-ccl-budget-field hidden>' . self::input('presupuesto_minimo', 'Presupuesto mínimo', CommercialCallsService::money($value('presupuesto_minimo')), 'text', false, $money . ' placeholder="Si dio un rango"') . '</div>'
      . '<div data-ccl-admin-field hidden>' . self::selectField('incluye_administracion', '¿Incluye la administración?', CommercialCallsService::ADMIN_FEE, $value('incluye_administracion'), true) . '</div>';
  }

  /**
   * Con código, el tipo y el barrio son los del anuncio. Se pregunta si son también los que busca el cliente, para no darlos por
   * pedidos sin saberlo. commercial-calls.js lo muestra solo cuando el barrio viene del inmueble. No es obligatorio.
   */
  private static function adMatchField(string $value): string
  {
    return '<div data-ccl-ad-field hidden>' . self::selectField('busca_como_anuncio', '¿Busca ese mismo tipo y barrio?', CommercialCallsService::AD_MATCH, $value, false) . '</div>';
  }

  /**
   * Otros barrios que le sirven a quien busca en arriendo o venta (varios, del catálogo). Se pregunta también cuando el
   * barrio es el del inmueble consultado: ese es el del anuncio, no lo que el cliente pidió.
   * @param list<string> $barrios
   * @param list<string> $chosen
   */
  private static function otherNeighborhoodsField(array $barrios, array $chosen): string
  {
    $any = CommercialCallsService::ANY_NEIGHBORHOOD;
    $options = '';
    foreach (array_values(array_unique(array_merge([$any], $barrios, $chosen))) as $barrio) {
      $options .= '<option value="' . self::e($barrio) . '"' . (in_array($barrio, $chosen, true) ? ' selected' : '') . '>' . self::e($barrio === $any ? $any . ' (le sirve cualquier zona)' : $barrio) . '</option>';
    }
    return '<div class="ccl-field ccl-field-wide" data-ccl-topic-field="cliente" data-ccl-others hidden><label for="ccl-otros-barrios">Otros barrios que le sirven</label>'
      . '<select id="ccl-otros-barrios" name="otros_barrios[]" multiple data-placeholder="Buscar y agregar barrios…">' . $options . '</select>'
      . '<p class="ccl-hint" data-ccl-others-hint hidden>El barrio de arriba es el del inmueble. Pregunta en cuáles más buscaría el cliente.</p></div>';
  }

  /** Llenado inteligente: dictar o pegar lo que dijo el cliente y que la IA complete el formulario (commercial-calls.js). */
  private static function smartFill(): string
  {
    return '<section class="ccl-smart" data-ccl-smart data-ccl-smart-drop aria-labelledby="ccl-smart-title">'
      . '<div class="ccl-smart-head"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">auto_awesome</span></span>'
      . '<div><h3 id="ccl-smart-title">Llenado inteligente</h3><p>Dicta o pega lo que dijo el cliente, o adjunta capturas del chat de WhatsApp, y la IA completa el formulario. Marca que merece tarea y deja «Por confirmar» si es comisionista o cliente inmediato cuando no lo dice. Compara nombre, celular y correo letra por letra antes de guardar.</p></div></div>'
      . '<label class="ccl-field"><span>Lo que dijo el cliente</span><textarea rows="3" data-ccl-smart-text placeholder="Ej.: Laura Gómez, interesada en arriendo de apartamento para vivienda en Laureles. Celular 300 123 4567, correo laura arroba gmail punto com. Presupuesto 2.500.000. Nos encontró en Facebook."></textarea></label>'
      // Capturas del chat: pegar con Ctrl + V (scm-paste-images.js las pone en este campo), elegir o arrastrar; hasta 3.
      . '<div class="ccl-smart-shots">'
      . '<label class="ccl-smart-pick"><input type="file" accept="image/jpeg,image/png,image/webp" multiple data-ccl-smart-files aria-describedby="ccl-smart-shots-hint">'
      . '<span class="material-symbols-outlined" aria-hidden="true">add_photo_alternate</span>'
      . '<span><strong>Capturas del chat</strong><small id="ccl-smart-shots-hint">Pega con Ctrl + V, arrastra o elige hasta ' . CommercialCallsSmartFill::MAX_IMAGES . ' imágenes (JPG, PNG o WebP).</small></span></label>'
      . '<ul class="ccl-smart-thumbs" data-ccl-smart-thumbs aria-label="Capturas adjuntas" hidden></ul></div>'
      . '<div class="ccl-smart-actions"><button type="button" class="ccl-secondary" data-ccl-dictate aria-pressed="false"><span class="material-symbols-outlined" aria-hidden="true">mic</span><span data-ccl-dictate-label>Dictar</span></button>'
      . '<button type="button" class="ccl-primary" data-ccl-smart-fill><span class="material-symbols-outlined" aria-hidden="true">auto_awesome</span>Completar formulario</button>'
      . '<p class="ccl-hint" data-ccl-smart-status role="status" aria-live="polite"></p></div></section>';
  }

  /**
   * @param array<string,mixed> $data
   * @param array<string,mixed> $options
   */
  public static function taskForm(array $data, array $options): string
  {
    $call = $data['call'];
    $v = static fn(string $key): string => trim((string) ($call[$key] ?? ''));
    $partner = !in_array($v('id_pph'), ['', '0'], true);
    $topic = $v('tema_ayuda');
    return self::modalHead('Crear tarea', 'Llamada #' . (int) $call['_ID'] . ' · ' . $v('cliente'))
      . '<form class="ccl-form" data-ccl-task-form novalidate><input type="hidden" name="id" value="' . (int) $call['_ID'] . '">'
      . '<div class="ccl-modal-body"><p class="ccl-error" data-ccl-error role="alert" hidden></p>'
      . '<div class="ccl-locked"><span class="material-symbols-outlined" aria-hidden="true">lock</span><div><strong>Medio: ' . self::e($v('medio') ?: 'Sin medio') . '</strong><p>La tarea conserva el medio de su llamada. El responsable se puede cambiar en Asignar a.</p></div></div>'
      . ($partner ? '<p class="ccl-partner-box"><span class="material-symbols-outlined" aria-hidden="true">loyalty</span>Aliado Club PPH: <strong>' . self::e(trim($v('nombre_pph') . ' · ' . $v('tarjeta_pph'), ' ·')) . '</strong></p>' : '')
      . '<h3>Solicitante</h3><div class="ccl-grid-6">'
      . self::input('solicitante', 'Nombre', $v('cliente'), 'text', true, '', 'ccl-wide')
      . self::input('correo_solicitante', 'Correo', $v('email'), 'email', false, '', 'ccl-wide')
      . self::input('celular_solicitante', 'Celular', $v('celular'), 'tel', true, 'inputmode="numeric"')
      . self::input('celular_wsp', 'Celular WhatsApp', $v('celular_wsp'), 'tel', false, 'inputmode="numeric"')
      . self::input('usuario_wsp', 'Usuario WhatsApp', $v('usuario_wsp'), 'text', false, '', 'ccl-wide')
      . '</div><h3>Tarea</h3><div class="ccl-grid">'
      // El responsable de la llamada viene puesto; si se cambia, la llamada queda con el nuevo responsable.
      . self::pairField('id_empleado', 'Asignar a', array_map(static fn(array $employee): array => ['value' => (string) $employee['id'], 'label' => (string) $employee['name']], $options['funcionarios']), $v('id_empleado'), true)
      . self::selectField('prioridad', 'Prioridad', $options['prioridades'], 'Prioridad comercial', true)
      . self::selectField('tema_ayuda', 'Tema', $options['temas'], $topic, true)
      // Captación: para qué ofrece el inmueble, traído de la llamada (su descripción lo dice).
      . '<div data-ccl-topic-field="captacion" hidden>' . self::selectField('oferta', '¿Para qué ofrece el inmueble?', array_keys(CommercialCallsService::CLIENT_TOPICS), trim((string) ($call['modalidad_oferta'] ?? '')) ?: CommercialCallsService::offerFrom((string) ($call['descripcion'] ?? '')), true) . '</div>'
      . '<div data-ccl-topic-field="codigo" hidden>' . self::input('id_inmueble', 'Código del inmueble', $v('id_inmueble'), 'text', false, 'inputmode="numeric" data-ccl-property-code') . '<p class="ccl-hint" data-ccl-property-result role="status" hidden></p></div>'
      . self::needed(self::selectField('tipo_inmueble', 'Tipo de inmueble', $options['tipos'], $v('tipo_inmueble'), false))
      . self::needed(self::selectField('destinacion', 'Destinación', $options['destinaciones'], $v('destinacion'), false))
      // En captación no se pide el uso, solo la destinación.
      . '<div data-ccl-topic-field="detalle">' . self::listField('uso', 'Uso', $options['usos'], $v('uso')) . '</div>'
      . self::needed(self::neighborhoodField($v('barrio'), $options['barrios'] ?? [], (int) $v('id_inmueble') > 0 && $v('barrio') !== ''))
      . self::adMatchField($v('busca_como_anuncio'))
      . self::otherNeighborhoodsField($options['barrios'] ?? [], $data['otros_barrios'] ?? [])
      . '<div data-ccl-topic-field="cliente" hidden>' . self::purposeField($options['propositos'] ?? [], $v('proposito')) . '</div>'
      . '<div data-ccl-topic-field="precio" hidden>' . self::input('precio', 'Precio', CommercialCallsService::money($v('precio')), 'text', false, 'inputmode="numeric" autocomplete="off" data-ccl-money') . '</div>'
      . '<div data-ccl-topic-field="presupuesto" hidden>' . self::needed(self::selectField('tiene_presupuesto', '¿El cliente cuenta con presupuesto?', ['Si', 'No'], (int) $v('presupuesto') > 0 ? 'Si' : ($v('tiene_presupuesto') === 'No' || str_contains((string) ($call['descripcion'] ?? ''), CommercialCallsService::NO_BUDGET_NOTE) ? 'No' : ''), false), 'oferta') . '</div>'
      . self::budgetFields($call)
      . '</div><div data-ccl-topic-field="factores" hidden>' . self::factorsField('factores', $options['factores'], $data['factores']) . '</div>'
      // El asunto se arma solo y corto con tema, tipo, barrio y presupuesto mientras nadie lo escriba (commercial-calls.js).
      . '<label class="ccl-field"><span>Asunto <em aria-hidden="true">*</em></span><input type="text" name="asunto" required maxlength="190" data-ccl-auto-subject="1"></label>'
      // Con la descripción de la llamada se respeta; sin ella el resumen se arma solo con los datos (commercial-calls.js).
      . '<div class="ccl-field"><div class="ccl-desc-head"><label for="ccl-task-resumen">Resumen <em aria-hidden="true">*</em></label>'
      . '<button type="button" class="ccl-desc-compose" data-ccl-compose><span class="material-symbols-outlined" aria-hidden="true">auto_fix_high</span>Armar con los datos</button></div>'
      . '<textarea id="ccl-task-resumen" name="descripcion" rows="4" required data-ccl-auto-desc="' . ($v('descripcion') === '' ? '1' : '0') . '">' . self::e($v('descripcion')) . '</textarea></div>'
      . '</div><footer class="ccl-modal-foot"><button type="button" class="ccl-secondary" data-ccl-close>Crear más tarde</button><button type="submit" class="ccl-primary">Crear tarea</button></footer></form>';
  }

  /**
   * Crear tarea con varias solicitudes sin tarea: se escoge de cuál (cada botón abre el formulario de esa solicitud).
   * @param list<array<string,mixed>> $pending
   */
  public static function taskChooser(array $pending, string $contact): string
  {
    $html = self::modalHead('¿De qué solicitud es la tarea?', $contact . ' · ' . count($pending) . ' solicitudes sin tarea')
      . '<div class="ccl-modal-body"><ol class="ccl-history">';
    foreach ($pending as $item) {
      $html .= '<li><div class="ccl-history-top"><span class="ccl-history-date">' . self::e($item['fecha'] ?: 'Sin fecha') . '</span><strong>' . self::e($item['tema'] ?: 'Sin motivo') . '</strong><span class="ccl-medio">' . self::e($item['medio'] ?: 'Sin medio') . '</span></div>'
        . '<p class="ccl-history-meta">' . self::e($item['responsable'] ?: 'Sin asignar') . '</p>'
        . ($item['descripcion'] !== '' ? '<p class="ccl-history-text">' . self::e($item['descripcion']) . '</p>' : '')
        . '<div class="ccl-task"><button type="button" class="ccl-task-button" data-ccl-task="' . (int) $item['id'] . '">Crear tarea de esta solicitud</button></div></li>';
    }
    return $html . '</ol></div><footer class="ccl-modal-foot"><button type="button" class="ccl-secondary" data-ccl-close>Cancelar</button></footer>';
  }

  /** Borrar una llamada sin tarea registrada por error (commercial-calls.js pide confirmación). */
  private static function deleteButton(int $id, string $contact): string
  {
    return '<button type="button" class="ccl-icon is-danger" data-ccl-delete="' . $id . '" aria-label="Borrar llamada #' . $id . ($contact !== '' ? ' de ' . self::e($contact) : '') . '" title="Borrar llamada" data-scm-tip="Borrar llamada" data-scm-tip-detail="Bórrala si se registró por error. Solo se puede mientras no tenga tarea."><span class="material-symbols-outlined" aria-hidden="true">delete</span></button>';
  }

  /** @param array<string,mixed> $history */
  public static function history(array $history, CommercialAccessPolicy $policy): string
  {
    $total = count($history['items']);
    $html = self::modalHead('Historial del contacto', ($history['contact']['cliente'] ?? '') . ' · ' . $total . ($total === 1 ? ' solicitud' : ' solicitudes'))
      . '<div class="ccl-modal-body">';
    if ($total === 0) {
      return $html . '<p class="ccl-empty">Este contacto no tiene solicitudes registradas.</p></div>';
    }
    $html .= '<ol class="ccl-history">';
    foreach ($history['items'] as $item) {
      $task = $item['tarea'] > 0
        ? ($policy->canAct('ver_ticket') && $item['propia'] && !empty($item['tarea_existe']) ? '<button type="button" class="ccl-link" data-commercial-open-case="' . (int) $item['tarea'] . '">Tarea #' . (int) $item['tarea'] . '</button>' : '<span>Tarea #' . (int) $item['tarea'] . '</span>') . (!empty($item['ligada']) ? ' <span class="ccl-tag is-same">Mismo interés</span>' : '') . (empty($item['tarea_existe']) ? ' <span class="ccl-status">Eliminada</span>' : ($item['tarea_estado'] !== '' ? ' <span class="ccl-status">' . self::e($item['tarea_estado']) . '</span>' : ''))
        : ($item['tipo'] === 'Llamada' && ($item['merece'] ?? '') === 'No'
          ? '<span class="ccl-muted">No merece tarea</span>'
          : ($item['tipo'] === 'Llamada' && !empty($item['editable']) && $policy->canAct('llamadas_tarea')
          // Cada solicitud sin tarea se la puede crear aquí, sin dudar de cuál es.
          ? '<button type="button" class="ccl-task-button" data-ccl-task="' . (int) $item['id'] . '">Crear tarea</button><span class="ccl-muted">Sin tarea</span>'
          : '<span class="ccl-muted">Sin tarea</span>'));
      // Editar y borrar cada llamada desde aquí (borrar solo sin tarea), igual que en la tabla.
      $tools = '';
      if ($item['tipo'] === 'Llamada' && !empty($item['editable'])) {
        $tools .= '<button type="button" class="ccl-icon" data-ccl-edit="' . (int) $item['id'] . '" aria-label="Editar llamada del ' . self::e($item['fecha']) . '" title="Editar llamada"><span class="material-symbols-outlined" aria-hidden="true">edit</span></button>';
      }
      if (!empty($item['borrable'])) {
        $tools .= self::deleteButton((int) $item['id'], (string) ($history['contact']['cliente'] ?? ''));
      }
      $html .= '<li><div class="ccl-history-top"><span class="ccl-history-date">' . self::e(($item['fecha'] ?: 'Sin fecha') . (($item['hora'] ?? '') !== '' ? ' · ' . $item['hora'] : '')) . '</span><strong>' . self::e($item['tema'] ?: $item['tipo']) . '</strong><span class="ccl-medio">' . self::e($item['medio'] ?: 'Sin medio') . '</span>' . ($tools !== '' ? '<span class="ccl-history-tools">' . $tools . '</span>' : '') . '</div>'
        . '<p class="ccl-history-meta">' . self::e($item['tipo']) . ' · ' . self::e($item['responsable'] ?: 'Sin asignar') . ($item['aliado'] !== '' ? ' · Aliado: ' . self::e($item['aliado']) : '') . '</p>'
        . ($item['descripcion'] !== '' ? '<p class="ccl-history-text">' . self::e($item['descripcion']) . '</p>' : '')
        . '<div class="ccl-task">' . $task . '</div></li>';
    }
    $html .= '</ol></div>';
    if ($policy->canAct('llamadas_crear') && $history['last_id'] > 0) {
      $html .= '<footer class="ccl-modal-foot"><button type="button" class="ccl-primary" data-ccl-repeat="' . (int) $history['last_id'] . '">Nueva solicitud</button></footer>';
    }
    return $html;
  }
}
