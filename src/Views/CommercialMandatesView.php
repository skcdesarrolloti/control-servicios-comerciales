<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\Mandates\CommercialMandatesRepository;
use SCM\Commercial\Mandates\CommercialMandatesService;
use SCM\Commercial\Mandates\MandateClosingSheet;
use SCM\Support\PublicMandateAccess;

/**
 * Contratos de mandato en el panel (Actividades comerciales › Registros › Mandatos y Mi portafolio › Mis mandatos): el
 * listado con el estado del mandato y de la revisión del propietario, y el popup con la vista interna de mandato.php
 * (enviar al propietario, responder observaciones, editar y enviar a firma). Usa las clases de cotizaciones y estudios.
 */
final class CommercialMandatesView
{
  private const STATE_TONES = ['No enviado' => 'wait', 'Enviado' => 'warn', 'Firmado' => 'done'];

  private static function e($value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  private static function icon(string $name): string
  {
    return '<span class="material-symbols-outlined" aria-hidden="true">' . $name . '</span>';
  }

  /** @param array<string,mixed> $input */
  public static function page(array $input, CommercialMandatesService $service): string
  {
    $listing = $service->listing($input);
    $f = $listing['filters'];
    $mine = $listing['mine'] || !$listing['team'];
    $html = '<section class="cqt cqt-page cst" data-cma-page>'
      . '<header class="cqt-head"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">contract_edit</span></span><div><p class="cqt-eyebrow">Actividades comerciales · Registros</p><h1>' . ($listing['mine'] ? 'Mis mandatos' : 'Contratos de mandato') . '</h1><p>'
      . ($mine ? 'Los contratos de mandato que has creado.' : 'Los contratos de mandato de todo el equipo.')
      . ' Puedes enviarle el contrato al propietario para que lo revise (opcional); para enviarlo a firma, la hoja de cierre debe estar aprobada. Se crean desde la tarea (Gestión operativa › Cierre del negocio) o aquí con Nuevo mandato.</p></div>'
      . ($listing['can_create'] ? '<button type="button" class="cqt-primary" data-cma-form>' . self::icon('add') . 'Nuevo mandato</button>' : '') . '</header>'
      . '<form class="cqt-filters cqt-list-filters" data-cma-list-filters aria-label="Filtros de mandatos">'
      . ($listing['mine'] ? '<input type="hidden" name="portafolio" value="1">' : '')
      . '<input type="hidden" name="ma_estado" value="' . self::e($f['estado']) . '">'
      . '<label class="cqt-field cqt-wide"><span>Buscar</span><input type="search" name="ma_q" value="' . self::e($f['q']) . '" placeholder="Número de mandato, propietario, documento, inmueble o dirección"></label>';
    if ($listing['team'] && !$listing['mine']) {
      $html .= '<label class="cqt-field"><span>Consultor/a</span><select name="ma_empleado"><option value="">Todo el equipo</option>';
      foreach ($service->creators() as $id => $name) {
        $html .= '<option value="' . self::e($id) . '"' . ((string) $id === $f['empleado'] ? ' selected' : '') . '>' . self::e($name) . '</option>';
      }
      $html .= '</select></label>';
    }
    return $html . '<div class="cqt-filter-actions"><button type="submit" class="cqt-primary">Filtrar</button><button type="button" class="cqt-secondary" data-cma-list-clear>Limpiar</button></div>'
      . '</form><div data-cma-list aria-live="polite">' . self::results($listing) . '</div></section>';
  }

  /** @param array<string,mixed> $listing */
  public static function results(array $listing): string
  {
    $current = $listing['filters']['estado'];
    $html = '<div class="cst-pills" role="group" aria-label="Estado del mandato"><button type="button" class="cst-pill" data-cma-state="" aria-pressed="' . ($current === '' ? 'true' : 'false') . '">Todos <strong>' . number_format(array_sum($listing['estados']), 0, ',', '.') . '</strong></button>';
    foreach (CommercialMandatesRepository::STATES as $state) {
      $html .= '<button type="button" class="cst-pill cst-pill--' . self::STATE_TONES[$state] . '" data-cma-state="' . self::e($state) . '" aria-pressed="' . ($current === $state ? 'true' : 'false') . '">' . self::e($state === 'Enviado' ? 'Enviado a firma' : $state) . ' <strong>' . number_format((int) ($listing['estados'][$state] ?? 0), 0, ',', '.') . '</strong></button>';
    }
    $html .= '</div>';
    if ($listing['rows'] === []) {
      return $html . '<p class="cqt-empty">No hay mandatos con estos filtros.</p>';
    }
    $html .= '<div class="cqt-table-wrap"><table class="cqt-table"><thead><tr><th>Mandato</th><th>Propietario</th><th>Inmueble</th><th>Revisión y hoja de cierre</th><th>Consultor/a</th><th><span class="sr-only">Acciones</span></th></tr></thead><tbody>';
    foreach ($listing['rows'] as $row) {
      $id = (int) $row['id'];
      [$label, $tone] = CommercialMandatesService::REVIEW_STATES[$row['revision']] ?? ['', 'wait'];
      $html .= '<tr>'
        . '<td data-label="Mandato"><strong>#' . $id . '</strong><small>' . self::e($row['fecha']) . ($row['tipo'] !== '' ? ' · ' . self::e($row['tipo']) : '') . '</small>'
        . '<span class="cst-state cst-state--' . (self::STATE_TONES[$row['estado']] ?? 'wait') . '">' . self::e($row['estado'] === 'Enviado' ? 'Enviado a firma' : $row['estado']) . '</span></td>'
        . '<td data-label="Propietario"><strong>' . self::e($row['propietarios'] !== [] ? implode(', ', $row['propietarios']) : 'Sin nombre') . '</strong><small>' . self::e($row['documento']) . '</small></td>'
        . '<td data-label="Inmueble">' . ($row['inmueble'] !== ''
          ? '<button type="button" class="cqt-link cst-property-link" data-commercial-property-detail="' . self::e($row['inmueble']) . '" title="Ver la ficha del inmueble">' . self::icon('home') . '#' . self::e($row['inmueble']) . '</button>'
          : '<span class="cqt-muted">Sin inmueble</span>') . '<small>' . self::e($row['direccion']) . '</small>' . ($row['canon'] !== '' ? '<small>Canon ' . self::e($row['canon']) . '</small>' : '') . '</td>'
        . '<td data-label="Revisión"><span class="cst-state cst-state--' . self::e($tone) . '">' . self::e($label) . '</span>'
        . ($row['pendientes'] > 0 ? '<small>' . $row['pendientes'] . ' observación(es) pendiente(s)</small>' : '') . ($row['envios'] > 1 ? '<small>Enviado ' . $row['envios'] . ' veces</small>' : '')
        . ($row['revision'] !== 'firmado' ? self::closingBadge($row['hoja'] ?? ['id' => 0, 'estado' => '']) : '') . self::missing($row) . '</td>'
        . '<td data-label="Consultor/a">' . self::e($row['consultor'] ?: 'Sin consultor/a') . '</td>'
        . '<td data-label="Acciones"><div class="cqt-row-actions cst-row-actions">'
        . self::actions($row, $listing['can_create'] ?? false, $listing['can_sign'] ?? false, 0, $listing['can_closing'] ?? false, $listing['can_leased'] ?? false)
        . '</div></td></tr>';
    }
    $html .= '</tbody></table></div>';
    $pages = (int) ceil($listing['total'] / $listing['per_page']);
    if ($pages > 1) {
      $page = $listing['page'];
      $html .= '<nav class="cqt-pager" aria-label="Páginas de mandatos"><button type="button" class="cqt-secondary" data-cma-list-page="' . ($page - 1) . '"' . ($page <= 1 ? ' disabled' : '') . '>Anterior</button><span>Página ' . $page . ' de ' . $pages . '</span><button type="button" class="cqt-secondary" data-cma-list-page="' . ($page + 1) . '"' . ($page >= $pages ? ' disabled' : '') . '>Siguiente</button></nav>';
    }
    return $html;
  }

  /**
   * Ventana del popup de la tarea (Gestión operativa › Contrato de mandato): los mandatos de la tarea con su revisión y
   * sus acciones, y "Nuevo mandato".
   * @param array{ticket:int,asunto:string,rows:list<array<string,mixed>>,can_create:bool,can_sign:bool,can_closing?:bool,can_leased?:bool,desistir?:int,flash:string} $data
   */
  public static function taskPanel(array $data): string
  {
    $pk = (int) $data['ticket'];
    $html = '<section class="cqt cqt-task cst cma" data-cma-task data-ticket-pk="' . $pk . '">'
      . '<header class="cqt-task-head"><button type="button" class="cqt-back" data-commercial-return-case="' . $pk . '">' . self::icon('arrow_back') . 'Volver a la tarea</button>'
      . '<div><p class="cqt-eyebrow">Tarea #' . $pk . ($data['asunto'] !== '' ? ' · ' . self::e($data['asunto']) : '') . '</p><h1 tabindex="-1">Cierre del negocio</h1>'
      . '<p>Del estudio aprobado a la firma del contrato de mandato, con el que el propietario nos entrega el inmueble. Sigue las etapas en orden: cada una dice qué hacer y todo se hace desde aquí.</p></div>'
      . '<button type="button" class="cqt-icon" data-commercial-close-case aria-label="Cerrar">' . self::icon('close') . '</button></header>'
      . '<div class="cma-task-body">'
      . ($data['flash'] !== '' ? '<p class="cma-flash" role="status">' . self::e($data['flash']) . '</p>' : '')
      // Una tarea tiene un solo mandato: con uno, se edita ese (el servidor tampoco deja crear otro).
      . (($data['can_new'] ?? $data['can_create']) ? '<p class="cma-new"><button type="button" class="cqt-primary" data-cma-form data-ticket-pk="' . $pk . '">' . self::icon('add') . 'Nuevo mandato</button></p>' : '');
    $desist = self::desistBox((int) ($data['desistir'] ?? 0), $pk);
    if ($data['rows'] === []) {
      return $html . self::guide($data['estudio'] ?? null) . $desist . '</div></section>';
    }
    $html .= '<div class="cma-cards">';
    foreach ($data['rows'] as $row) {
      $html .= '<article class="cst-card cma-card"><header><strong>Mandato #' . (int) $row['id'] . '</strong>' . self::badges($row) . '</header>'
        . '<p>' . self::e($row['propietarios'] !== [] ? implode(', ', $row['propietarios']) : 'Sin propietario') . ($row['inmueble'] !== '' ? ' · Inmueble #' . self::e($row['inmueble']) : '') . ($row['canon'] !== '' ? ' · Canon ' . self::e($row['canon']) : '') . '</p>'
        . self::route($row, $data, $pk) . '</article>';
    }
    return $html . '</div>' . $desist . '</div></section>';
  }

  /**
   * "¿El negocio no sigue?": abre el formulario de desistir del estudio (motivo, observación y confirmación) y desiste
   * todo el proceso (CommercialStudiesService::desist). Solo con un estudio aprobado sin entregar y el permiso.
   */
  private static function desistBox(int $study, int $pk): string
  {
    if ($study <= 0) {
      return '';
    }
    return '<aside class="cst-card cma-desist"><span class="scm-head-icon cma-desist-icon" aria-hidden="true">' . self::icon('block') . '</span>'
      . '<div><strong>¿El negocio no sigue?</strong><p>Si el propietario o el arrendatario desistieron, elige el motivo y se desiste todo el proceso: el estudio #' . $study
      . ', el contrato de arrendamiento sin número, la hoja de cierre, la firma del mandato (si estaba enviada) y el caso de entrega. El inmueble vuelve a "En borrador".</p></div>'
      . '<button type="button" class="cqt-secondary cst-danger" data-cst-desist="' . $study . '" data-ticket-pk="' . $pk . '">' . self::icon('block') . 'Desistir negocio</button></aside>';
  }

  /** Estudio aprobado de la tarea, como texto de su etapa. @param array{id:int,aseguradora:string,solicitud:string}|null $study */
  private static function studyText(?array $study): string
  {
    return $study === null ? 'El mandato ya está creado.'
      : 'Estudio #' . $study['id'] . ($study['aseguradora'] !== '' ? ' · ' . $study['aseguradora'] : '') . ($study['solicitud'] !== '' ? ' · solicitud ' . $study['solicitud'] : '') . ': aprobado.';
  }

  /**
   * Tarea sin mandato: las etapas del cierre del negocio, con la que sigue resaltada.
   * @param array{id:int,aseguradora:string,solicitud:string}|null $study
   */
  private static function guide(?array $study = null): string
  {
    $steps = [
      ['verified_user', 'Estudio de aseguradora aprobado', $study === null ? 'La tarea no tiene un estudio aprobado vigente.' : self::studyText($study)],
      ['edit_document', 'Crea el contrato de mandato','Con el botón Nuevo mandato: tipo de contrato, propietarios, inmueble, valores, garantías y condiciones.'],
      ['forward_to_inbox', 'Envía el mandato para revisión (opcional)', 'Al propietario le llega un enlace para leer el contrato y aprobarlo o dejar observaciones.'],
      ['handshake', 'Haz la hoja de cierre', 'Con los datos del negocio. Debe quedar aprobada.'],
      ['draw', 'Envíalo a firma digital', 'Cada propietario lo firma desde su correo y celular. Al firmar todos, queda Firmado con su PDF.'],
    ];
    $items = '';
    foreach ($steps as $i => [$icon, $title, $help]) {
      $state = $i === 0 && $study !== null ? 'is-done' : ($i === ($study !== null ? 1 : 0) ? 'is-current' : 'is-todo');
      $items .= '<li class="cma-step ' . $state . '"><span class="cma-step-dot">' . self::icon($state === 'is-done' ? 'check' : $icon) . '</span><div class="cma-step-body"><p class="cma-step-title">' . ($i + 1) . '. ' . self::e($title) . '</p><p class="cma-step-help">' . self::e($help) . '</p></div></li>';
    }
    return '<div class="cst-card cma-guide"><p class="cma-guide-lead">' . self::icon('info') . 'Así se cierra el negocio. Empieza con Nuevo mandato:</p><ol class="cma-route">' . $items . '</ol></div>';
  }

  /**
   * Ruta del mandato en la tarea: datos, revisión del propietario (opcional), hoja de cierre y firma digital. Cada paso
   * dice en qué va, qué hacer y tiene sus botones; el paso que sigue queda resaltado.
   * @param array<string,mixed> $row summary() @param array<string,mixed> $data
   */
  private static function route(array $row, array $data, int $pk): string
  {
    $id = (int) $row['id'];
    $signed = $row['estado'] === 'Firmado';
    $sent = $row['estado'] === 'Enviado';
    $open = !$signed;
    $ticketAttr = $pk > 0 ? ' data-ticket-pk="' . $pk . '"' : '';
    $closing = (array) ($row['hoja'] ?? ['id' => 0, 'estado' => '']);
    $closingState = trim((string) ($closing['estado'] ?? ''));
    $closingOk = in_array($closingState, CommercialMandatesService::CLOSING_APPROVED, true);
    $review = (string) $row['revision'];
    $view = static fn(string $mode, string $icon, string $label): string => '<button type="button" class="cqt-secondary cqt-small" data-cma-view="' . $id . '"' . ($mode !== '' ? ' data-cma-mode="' . $mode . '"' : '') . '>' . self::icon($icon) . self::e($label) . '</button>';

    // Estudio de aseguradora aprobado (con el mandato creado, esta etapa ya se cumplió).
    $study = $data['estudio'] ?? null;
    $steps = [[
      'done', 'verified_user', 'Estudio de aseguradora aprobado', '', self::studyText($study),
      $study !== null && $pk > 0 ? '<button type="button" class="cqt-secondary cqt-small" data-commercial-task-form="study" data-ticket-pk="' . $pk . '">' . self::icon('verified_user') . 'Ver estudio</button>' : '',
    ]];
    // Contrato de mandato creado
    $steps[] = [
      'done', 'edit_document', 'Contrato de mandato creado', '',
      $signed ? 'Firmado: ya no se puede cambiar.' : 'Revisa que todo esté bien. Puedes corregirlo hasta que se firme; si ya está en firma, el contrato se actualiza solo.',
      ($data['can_create'] && $open ? '<button type="button" class="cqt-secondary cqt-small" data-cma-form data-id="' . $id . '"' . $ticketAttr . '>' . self::icon('edit') . 'Editar datos</button>' : '')
        . $view('contrato', 'description', 'Ver contrato'),
    ];

    // Enviar mandato para revisión (opcional)
    [$reviewLabel] = CommercialMandatesService::REVIEW_STATES[$review] ?? [''];
    $reviewHelp = match ($review) {
      'sin_enviar' => 'Envíale el enlace por correo y WhatsApp para que lea el contrato y lo apruebe o deje observaciones. No es obligatorio, pero evita errores al firmar.',
      'enviado' => 'Ya se le envió. Esperando que lo abra.',
      'visto' => 'Ya lo abrió. Esperando que lo apruebe o deje observaciones.',
      'observaciones' => 'Dejó ' . (int) $row['pendientes'] . ' observación(es): ábrelas en Ver revisión, respóndelas y corrige los datos si hace falta.',
      'cambio' => 'Lo aprobó, pero después cambiaron los datos: envíaselo de nuevo para que apruebe la versión actual.',
      'aprobado' => 'Lo aprobó. Ya puedes seguir.',
      default => 'Firmado.',
    };
    $reviewDone = in_array($review, ['aprobado', 'firmado'], true);
    $steps[] = [
      $reviewDone ? 'done' : (in_array($review, ['observaciones', 'cambio'], true) ? 'warn' : 'optional'), 'forward_to_inbox', 'Enviar mandato para revisión', 'Opcional · ' . $reviewLabel, $reviewHelp,
      ($open && ($data['can_send'] ?? false) && !$reviewDone ? '<button type="button" class="' . ($review === 'sin_enviar' || $review === 'cambio' ? 'cqt-primary' : 'cqt-secondary') . ' cqt-small" data-cma-send-owner="' . $id . '"' . $ticketAttr . ' data-again="' . ((int) $row['envios'] > 0 ? '1' : '0') . '">' . self::icon('send') . ((int) $row['envios'] > 0 ? 'Enviar de nuevo' : 'Enviar al propietario') . '</button>' : '')
        . ((int) $row['envios'] > 0 || $review === 'observaciones' ? $view('', 'rate_review', 'Ver revisión') : '')
        . $view('contrato', 'description', 'Ver mandato')
        . $view('propietario', 'visibility', 'Ver como el propietario')
        . ((string) ($row['enlace'] ?? '') !== '' && !$signed ? '<button type="button" class="cqt-secondary cqt-small" data-cma-copy="' . self::e((string) $row['enlace']) . '" data-scm-tip="Copiar enlace" data-scm-tip-detail="Copia el enlace público para enviárselo al propietario por su chat o correo.">' . self::icon('link') . 'Copiar enlace del propietario</button>' : ''),
    ];

    // 3. Hoja de cierre (obligatoria)
    $steps[] = [
      $closingOk ? 'done' : 'todo', 'handshake', 'Hoja de cierre', $closingState === '' ? 'Sin hoja de cierre' : ($closingState === 'Realizada' ? 'Aprobada' : $closingState),
      $closingOk ? 'Aprobada.' : ($closingState === '' ? 'Créala con los datos del negocio. Tiene que quedar aprobada para poder enviar el mandato a firma.' : 'Ya está creada: falta que la aprueben para poder enviar a firma.'),
      (($data['can_closing'] ?? false) ? self::closingButton($id, $closing, $pk) : '')
        . (($data['can_leased'] ?? false) && $open ? self::leasedButton($row, $pk) : ''),
    ];
    if ((int) ($closing['arriendo'] ?? 0) > 0) {
      // Mandato de un inmueble ya arrendado (desde su tarjeta): no lleva hoja de cierre.
      $steps[count($steps) - 1] = ['done', 'handshake', 'Hoja de cierre', 'No aplica', 'Inmueble ya arrendado (contrato de arrendamiento #' . (int) $closing['arriendo'] . '): este mandato no lleva hoja de cierre.', ''];
    }

    // 4. Firma digital
    $blockers = $signed ? [] : (array) ($row['bloqueos'] ?? []);
    $signHelp = $signed ? 'Firmado por todos. El PDF firmado queda guardado.'
      : ($sent ? 'Enviado a eSignatures: cada propietario recibió el enlace por correo y celular. Cuando firmen todos, queda Firmado.' . (!empty($row['firma_pendiente']) ? ' Hay cambios que no llegaron al contrato: reenvíalo.' : '')
        : ($blockers === [] ? 'Todo listo: envíalo y eSignatures se lo manda a cada propietario por correo y celular.' : 'Se habilita cuando la hoja de cierre esté aprobada.'));
    $steps[] = [
      $signed ? 'done' : ($sent ? 'wait' : 'todo'), 'draw', 'Firma digital', $signed ? 'Firmado' : ($sent ? 'Esperando firmas' : 'Sin enviar'), $signHelp,
      self::signButton($row, $data['can_sign'] && $open, $ticketAttr)
        . ($row['pdf'] !== '' ? '<button type="button" class="cqt-primary cqt-small" data-cma-pdf="' . self::e($row['pdf']) . '" data-cma-pdf-title="Mandato #' . $id . ' firmado">' . self::icon('picture_as_pdf') . 'Ver PDF firmado</button>' : ''),
    ];

    // El paso que sigue: el primero obligatorio sin hacer (o la revisión si el propietario dejó algo por atender).
    $current = -1;
    foreach ($steps as $i => $step) {
      if ($step[0] === 'warn' || in_array($step[0], ['todo', 'wait'], true)) {
        $current = $i;
        break;
      }
    }
    $items = '';
    foreach ($steps as $i => [$status, $icon, $title, $badge, $help, $actions]) {
      $class = $status === 'done' ? 'is-done' : ($i === $current ? 'is-current' : ($status === 'warn' ? 'is-warn' : 'is-todo'));
      $items .= '<li class="cma-step ' . $class . '"><span class="cma-step-dot">' . self::icon($status === 'done' ? 'check' : $icon) . '</span><div class="cma-step-body">'
        . '<p class="cma-step-title">' . ($i + 1) . '. ' . self::e($title) . ($badge !== '' ? ' <span class="cma-step-badge">' . self::e($badge) . '</span>' : '') . ($i === $current ? ' <span class="cma-step-next">Sigue aquí</span>' : '') . '</p>'
        . '<p class="cma-step-help">' . self::e($help) . '</p>'
        . ($actions !== '' ? '<div class="cst-actions cma-step-actions">' . $actions . '</div>' : '') . '</div></li>';
    }
    return '<ol class="cma-route">' . $items . '</ol>';
  }

  /** Enviar o reenviar a firma (si no se ha enviado, o hay cambios que no llegaron a eSignatures). @param array<string,mixed> $row */
  private static function signButton(array $row, bool $can, string $ticketAttr): string
  {
    if (!$can || ($row['estado'] === 'Enviado' && empty($row['firma_pendiente']))) {
      return '';
    }
    $blocked = ($row['bloqueos'] ?? []) !== [];
    return '<button type="button" class="' . ($blocked ? 'cqt-secondary' : 'cqt-primary') . ' cqt-small' . ($blocked ? ' cma-blocked" aria-disabled="true" title="Falta lo que se indica para enviar a firma' : '') . '" data-review-notice="' . self::e((string) ($row['aviso_revision'] ?? '')) . '" data-cma-sign="' . (int) $row['id'] . '" data-blockers="' . self::e((string) json_encode($row['bloqueos'] ?? [], JSON_UNESCAPED_UNICODE)) . '" data-resend="' . ($row['estado'] === 'Enviado' ? '1' : '0') . '"' . $ticketAttr . '>' . self::icon('draw') . ($row['estado'] === 'Enviado' ? 'Reenviar a firma' : 'Enviar a firma') . '</button>';
  }

  /** @param array<string,mixed> $row */
  private static function badges(array $row): string
  {
    [$label, $tone] = CommercialMandatesService::REVIEW_STATES[$row['revision']] ?? ['', 'wait'];
    return '<span class="cst-state cst-state--' . (self::STATE_TONES[$row['estado']] ?? 'wait') . '">' . self::e($row['estado'] === 'Enviado' ? 'Enviado a firma' : $row['estado']) . '</span>'
      . ($row['revision'] !== 'firmado' ? '<span class="cst-state cst-state--' . self::e($tone) . '">' . self::e($label) . '</span>' . self::closingBadge($row['hoja'] ?? ['id' => 0, 'estado' => '']) : '');
  }

  /** Lo que falta para enviar a firma, a la vista (el botón y el servidor lo exigen). @param array<string,mixed> $row */
  private static function missing(array $row): string
  {
    $blockers = $row['estado'] === 'Firmado' ? [] : (array) ($row['bloqueos'] ?? []);
    if ($blockers === []) {
      $notice = (string) ($row['aviso_revision'] ?? '');
      return $row['estado'] === 'Firmado' ? '' : '<p class="cma-ready">' . self::icon('check_circle') . 'Listo para enviar a firma.</p>'
        . ($notice !== '' ? '<p class="cma-note">' . self::e($notice) . '</p>' : '');
    }
    return '<div class="cma-missing"><strong>' . self::icon('info') . 'Para enviar a firma falta:</strong><ul>'
      . implode('', array_map(static fn($reason): string => '<li>' . self::e($reason) . '</li>', $blockers)) . '</ul>'
      . ((int) ($row['arrendado'] ?? 0) > 0 ? '<p>El inmueble ya está arrendado (contrato de arrendamiento #' . (int) $row['arrendado'] . '): si este mandato no lleva hoja de cierre, usa «Ya arrendado: sin hoja de cierre».</p>' : '')
      . '</div>';
  }

  /** Estado de la hoja de cierre (debe estar aprobada para enviar a firma). @param array{id:int,estado:string} $closing */
  private static function closingBadge(array $closing): string
  {
    if ((int) ($closing['arriendo'] ?? 0) > 0) {
      return '<span class="cst-state cst-state--ok">' . self::e('Inmueble ya arrendado · contrato #' . (int) $closing['arriendo'] . ' (sin hoja de cierre)') . '</span>';
    }
    $state = $closing['estado'];
    $tone = in_array($state, CommercialMandatesService::CLOSING_APPROVED, true) ? 'ok' : ($state === '' ? 'off' : 'warn');
    $label = $state === '' ? 'Sin hoja de cierre' : 'Hoja de cierre' . ($closing['id'] > 0 ? ' #' . $closing['id'] : '') . ': ' . ($state === 'Realizada' ? 'Aprobada' : $state);
    return '<span class="cst-state cst-state--' . $tone . '">' . self::e($label) . '</span>';
  }

  /** Acciones de un mandato (tarea y pestaña). @param array<string,mixed> $row */
  private static function actions(array $row, bool $canEdit, bool $canSign, int $ticket = 0, bool $canClosing = false, bool $canLeased = false): string
  {
    $id = (int) $row['id'];
    $open = $row['estado'] !== 'Firmado';
    $ticketAttr = $ticket > 0 ? ' data-ticket-pk="' . $ticket . '"' : '';
    return '<button type="button" class="' . ($row['revision'] === 'observaciones' ? 'cqt-primary' : 'cqt-secondary') . ' cqt-small" data-cma-view="' . $id . '">' . self::icon('rate_review') . 'Revisión del propietario</button>'
      . '<button type="button" class="cqt-secondary cqt-small" data-cma-view="' . $id . '" data-cma-mode="contrato">' . self::icon('description') . 'Ver contrato</button>'
      . '<button type="button" class="cqt-secondary cqt-small" data-cma-view="' . $id . '" data-cma-mode="propietario">' . self::icon('visibility') . 'Ver como el propietario</button>'
      . ($canEdit && $open ? '<button type="button" class="cqt-secondary cqt-small" data-cma-form data-id="' . $id . '"' . $ticketAttr . '>' . self::icon('edit') . 'Editar</button>' : '')
      // Enviar a firma si no se ha enviado; Reenviar solo si hay cambios que no llegaron a eSignatures (al editar uno ya
      // enviado, el contrato se actualiza solo).
      . ($canSign && $open && ($row['estado'] !== 'Enviado' || !empty($row['firma_pendiente'])) ? '<button type="button" class="cqt-secondary cqt-small' . (($row['bloqueos'] ?? []) !== [] ? ' cma-blocked" aria-disabled="true" title="Falta lo que se indica para enviar a firma' : '') . '" data-review-notice="' . self::e((string) ($row['aviso_revision'] ?? '')) . '" data-cma-sign="' . $id . '" data-blockers="' . self::e((string) json_encode($row['bloqueos'] ?? [], JSON_UNESCAPED_UNICODE)) . '" data-resend="' . ($row['estado'] === 'Enviado' ? '1' : '0') . '"' . $ticketAttr . '>' . self::icon('draw') . ($row['estado'] === 'Enviado' ? 'Reenviar a firma' : 'Enviar a firma') . '</button>' : '')
      . ($canClosing && (int) ($row['hoja']['arriendo'] ?? 0) === 0 ? self::closingButton($id, $row['hoja'] ?? ['id' => 0, 'estado' => ''], $ticket) : '')
      . ($canLeased && $open ? self::leasedButton($row, $ticket) : '')
      . ($row['pdf'] !== '' ? '<button type="button" class="cqt-secondary cqt-small" data-cma-pdf="' . self::e($row['pdf']) . '" data-cma-pdf-title="Mandato #' . $id . ' firmado">' . self::icon('picture_as_pdf') . 'PDF firmado</button>' : '');
  }

  /**
   * Mandato hecho con Nuevo mandato de un inmueble ya arrendado (sin hoja de cierre empezada): lo marca con su contrato
   * de arrendamiento para enviarlo a firma sin hoja de cierre. Solo si el inmueble tiene uno (`arrendado`).
   * @param array<string,mixed> $row
   */
  private static function leasedButton(array $row, int $ticket = 0): string
  {
    $contract = (int) ($row['arrendado'] ?? 0);
    if ($contract <= 0) {
      return '';
    }
    return '<button type="button" class="cqt-secondary cqt-small" data-cma-mark-leased="' . (int) $row['id'] . '" data-contract="' . $contract . '"' . ($ticket > 0 ? ' data-ticket-pk="' . $ticket . '"' : '')
      . ' data-scm-tip="Inmueble ya arrendado" data-scm-tip-detail="El inmueble tiene el contrato de arrendamiento #' . $contract . ': el mandato se envía a firma sin hoja de cierre.">'
      . self::icon('key') . 'Ya arrendado: sin hoja de cierre</button>';
  }

  /**
   * Botón de la hoja de cierre: la crea o la abre en la ventana del panel (páginas del panel inmobiliario).
   * @param array{id:int,estado:string} $closing
   */
  public static function closingButton(int $mandate, array $closing, int $ticket = 0): string
  {
    $current = MandateClosingSheet::current($closing);
    $approved = in_array($closing['estado'], CommercialMandatesService::CLOSING_APPROVED, true);
    return '<button type="button" class="' . ($current === 0 || $approved ? 'cqt-secondary' : 'cqt-primary') . ' cqt-small" data-cma-closing="' . $mandate . '"'
      . ($ticket > 0 ? ' data-ticket-pk="' . $ticket . '"' : '') . ' data-cma-closing-title="' . self::e(MandateClosingSheet::label($closing) . ' · Mandato #' . $mandate) . '">'
      . self::icon($current > 0 ? 'handshake' : 'note_add') . self::e(MandateClosingSheet::label($closing)) . '</button>';
  }

  /** Formulario del mandato con su encabezado (en la tarea o en el popup de la pestaña). */
  public static function formPanel(string $form, int $id, int $ticket, string $subtitle): string
  {
    $back = $ticket > 0 ? '<button type="button" class="cqt-back" data-cma-task-open data-ticket-pk="' . $ticket . '">' . self::icon('arrow_back') . 'Volver a los mandatos</button>' : '<span></span>';
    $close = $ticket > 0 ? '<button type="button" class="cqt-icon" data-commercial-close-case aria-label="Cerrar">' . self::icon('close') . '</button>' : '<button type="button" class="cqt-icon" data-cma-viewer-close aria-label="Cerrar">' . self::icon('close') . '</button>';
    return '<section class="cqt cqt-task cst cma" data-cma-form-panel data-ticket-pk="' . ($ticket > 0 ? $ticket : '') . '">'
      . '<header class="cqt-task-head">' . $back . '<div><p class="cqt-eyebrow">' . self::e($subtitle) . '</p><h1 tabindex="-1">' . ($id > 0 ? 'Editar mandato #' . $id : 'Nuevo contrato de mandato') . '</h1>'
      . '<p>Completa cada paso; los valores de comisión, garantías y primas se calculan solos con las tasas de la configuración.</p></div>' . $close . '</header>'
      . $form . '</section>';
  }

  /** Popup con la vista interna de mandato.php (revisión del propietario y acciones del equipo). */
  public static function viewer(int $id, string $mode = ''): string
  {
    $staff = PublicMandateAccess::staffUrl($id);
    // Tres vistas en el mismo popup: la revisión (equipo), el contrato completo y lo que ve el propietario.
    $views = [
      '' => ['rate_review', 'Revisión', $staff . '&embed=1'],
      'contrato' => ['description', 'Contrato completo', $staff . '&embed=1&contrato=1#contrato'],
      'propietario' => ['visibility', 'Como el propietario', $staff . '&embed=1&como=propietario'],
    ];
    $mode = isset($views[$mode]) ? $mode : '';
    $tabs = '';
    foreach ($views as $key => [$icon, $label, $url]) {
      $tabs .= '<a class="cst-pill" href="' . self::e($url) . '" target="cma-frame-' . $id . '" data-cma-viewer-tab aria-pressed="' . ($key === $mode ? 'true' : 'false') . '">' . self::icon($icon) . self::e($label) . '</a>';
    }
    return '<div class="cqt-viewer-box" role="document"><header class="cqt-viewer-head"><h2 id="cma-viewer-title">Contrato de mandato #' . $id . '</h2>'
      . '<nav class="cst-pills cma-viewer-tabs" aria-label="Vistas del mandato">' . $tabs . '</nav><div class="cqt-viewer-actions">'
      . '<button type="button" class="cqt-icon" data-cma-viewer-close aria-label="Cerrar">' . self::icon('close') . '</button></div></header>'
      . '<iframe class="cqt-frame" name="cma-frame-' . $id . '" src="' . self::e($views[$mode][2]) . '" title="Contrato de mandato #' . $id . '"></iframe></div>';
  }

}
