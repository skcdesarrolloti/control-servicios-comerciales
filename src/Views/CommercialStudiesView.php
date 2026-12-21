<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\Closures\ReasonCategories;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Studies\CommercialStudiesService;
use SCM\Support\PublicStudyAccess;

/**
 * Estudios de aseguradora en el panel: la ventana del popup de la tarea (Gestión operativa › Estudio de aseguradora:
 * crear, responder, editar y desistir), el visor, el formulario de desistir y la pestaña Estudios / Mis estudios.
 * Usa las clases de las cotizaciones (cqt-*) y las propias en commercial-studies.css (cst-*).
 */
final class CommercialStudiesView
{
  /** Color de cada estado (clase cst-state--*). */
  private const STATE_TONES = [
    CommercialStudiesService::WAITING => 'wait',
    CommercialStudiesService::POSTPONED => 'warn',
    CommercialStudiesService::APPROVED => 'ok',
    'Entregado' => 'done',
    'Negocio desistido' => 'off',
    CommercialStudiesService::REJECTED => 'bad',
    CommercialStudiesService::DESISTED => 'off',
  ];

  private static function e($value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  private static function icon(string $name): string
  {
    return '<span class="material-symbols-outlined" aria-hidden="true">' . $name . '</span>';
  }

  public static function state(string $state): string
  {
    return '<span class="cst-state cst-state--' . (self::STATE_TONES[$state] ?? 'wait') . '">' . self::e($state) . '</span>';
  }

  /** @param array<int|string,string> $values valor => texto */
  private static function select(string $name, string $label, array $values, string $current, string $empty, bool $required = false, string $extra = ''): string
  {
    $html = '<label class="cqt-field"><span>' . $label . ($required ? ' <em aria-hidden="true">*</em>' : '') . '</span><select name="' . $name . '"' . ($required ? ' required' : '') . $extra . '><option value="">' . $empty . '</option>';
    foreach ($values as $value => $text) {
      // Con una lista en vez de un texto, es un grupo de opciones (los motivos por categoría).
      if (is_array($text)) {
        $html .= '<optgroup label="' . self::e($value) . '">';
        foreach ($text as $option) $html .= '<option value="' . self::e($option) . '"' . ($option === $current ? ' selected' : '') . '>' . self::e($option) . '</option>';
        $html .= '</optgroup>';
        continue;
      }
      $html .= '<option value="' . self::e($value) . '"' . ((string) $value === $current ? ' selected' : '') . '>' . self::e($text) . '</option>';
    }
    return $html . '</select></label>';
  }

  /** @param list<string> $values @return array<string,string> */
  private static function pairs(array $values): array
  {
    return $values === [] ? [] : array_combine($values, $values);
  }

  private static function input(string $name, string $label, string $value = '', bool $required = false, string $type = 'text', string $extra = ''): string
  {
    return '<label class="cqt-field"><span>' . $label . ($required ? ' <em aria-hidden="true">*</em>' : '') . '</span><input type="' . $type . '" name="' . $name . '" value="' . self::e($value) . '"' . ($required ? ' required' : '') . $extra . ' autocomplete="off"></label>';
  }

  // ── Popup de la tarea ───────────────────────────────

  /**
   * @param array<string,mixed> $data CommercialStudiesService::formData()
   * @param string $flash Mensaje de la última acción (se anuncia arriba).
   */
  public static function taskPanel(array $data, string $flash = ''): string
  {
    $pk = (int) $data['ticket_pk'];
    $can = $data['can'];
    $studies = $data['studies'];
    $html = '<section class="cqt cqt-task cst" data-cst-task data-ticket-pk="' . $pk . '">'
      . '<header class="cqt-task-head"><button type="button" class="cqt-back" data-commercial-return-case="' . $pk . '">' . self::icon('arrow_back') . 'Volver a la tarea</button>'
      . '<div><p class="cqt-eyebrow">Tarea #' . $pk . ($data['asunto'] !== '' ? ' · ' . self::e($data['asunto']) : '') . '</p><h1 tabindex="-1">Estudios de aseguradora</h1>'
      . '<p>Registra el estudio, su respuesta y, si se cae el negocio, desístelo. El cliente recibe cada novedad por correo y WhatsApp.</p></div>'
      . '<button type="button" class="cqt-icon" data-commercial-close-case aria-label="Cerrar">' . self::icon('close') . '</button></header>'
      . '<div class="cqt-task-body"><div class="cqt-main">'
      . ($flash !== '' ? '<p class="cst-flash" role="status">' . self::icon('check_circle') . '<span>' . self::e($flash) . '</span></p>' : '');
    if ($studies === []) {
      $html .= '<p class="cqt-empty">Esta tarea todavía no tiene estudios de aseguradora.' . ($can['crear'] ? ' Regístralo con el formulario <strong>Nuevo estudio</strong>.' : '') . '</p>';
    }
    foreach ($studies as $study) {
      $html .= self::card($study, $data, $pk);
    }
    $html .= '</div><aside class="cqt-tray cst-new" aria-labelledby="cst-new-title-' . $pk . '"><div class="cqt-tray-in">';
    if ($can['crear']) {
      $html .= '<h2 id="cst-new-title-' . $pk . '">Nuevo estudio</h2>'
        . '<form class="cst-form" data-cst-form="create" novalidate><input type="hidden" name="ticket_pk" value="' . $pk . '">'
        . self::baseFields($data, [])
        . '<p class="cqt-error" data-cst-error role="alert" hidden></p>'
        . '<button type="submit" class="cqt-primary cqt-send">' . self::icon('send') . 'Registrar estudio</button>'
        . '<p class="cqt-hint">La tarea pasa a "En estudio" y el cliente recibe el aviso con el enlace para seguir su estudio.</p></form>';
    } else {
      $html .= '<h2 id="cst-new-title-' . $pk . '">Nuevo estudio</h2><p class="cqt-hint">Tu cargo no tiene permiso para crear estudios.</p>';
    }
    return $html . '</div></aside></div></section>';
  }

  /**
   * Aseguradora, solicitud, valor y datos del cliente (crear y editar).
   * @param array<string,mixed> $data
   * @param array<string,mixed> $study Fila del estudio al editar; vacío al crear.
   */
  private static function baseFields(array $data, array $study): string
  {
    $edit = $study !== [];
    $insurers = self::pairs($data['aseguradoras']);
    $current = $edit ? (string) $study['aseguradora'] : '';
    if ($current !== '' && !isset($insurers[$current])) {
      $insurers[$current] = $current;
    }
    return '<div class="cst-grid">'
      . self::select('aseguradora', 'Aseguradora', $insurers, $current, 'Elige una aseguradora', true)
      . self::input('num_solicitud', 'Número de solicitud', $edit ? (string) $study['num_solicitud'] : '', true, 'text', ' maxlength="60"')
      . self::input('valor', 'Valor del canon', $edit && $study['valor_raw'] !== '' ? '$ ' . number_format((int) $study['valor_raw'], 0, ',', '.') : '', true, 'text', ' inputmode="numeric" data-cst-money placeholder="$"')
      . self::input('cliente', 'Cliente', $edit ? (string) $study['cliente'] : (string) $data['cliente'], true, 'text', ' maxlength="120"')
      . self::input('email', 'Correo del cliente', $edit ? (string) $study['correo'] : (string) $data['email'], false, 'email', ' maxlength="160"')
      . self::input('celular', 'Celular (WhatsApp)', $edit ? (string) $study['celular'] : (string) $data['celular'], false, 'tel', ' maxlength="30"')
      . '</div>';
  }

  /**
   * Un estudio de la tarea con sus acciones y sus formularios (ocultos hasta pedirlos).
   * @param array<string,mixed> $study CommercialStudiesService listRow
   * @param array<string,mixed> $data
   */
  private static function card(array $study, array $data, int $pk): string
  {
    $id = (int) $study['id'];
    $can = $data['can'];
    $facts = array_filter([
      'Solicitud' => $study['num_solicitud'],
      'Valor' => $study['valor'],
      'Registrado' => $study['fecha'] . ($study['asesor'] !== '' ? ' por ' . $study['asesor'] : ''),
      'Cliente' => $study['cliente'],
      'Caso de entrega' => $study['caso_entrega'] > 0 ? '#' . $study['caso_entrega'] : '',
      'Motivo del rechazo' => (string) ($study['motivo_rechazo'] ?? ''),
    ], static fn($value): bool => (string) $value !== '');
    $html = '<article class="cqt-panel cst-card" data-cst-card="' . $id . '">'
      . '<header class="cst-card-head"><div><h2>Estudio #' . $id . ' · ' . self::e($study['aseguradora'] ?: 'Sin aseguradora') . '</h2>' . self::state($study['estado']) . '</div></header><dl class="cst-facts">';
    foreach ($facts as $label => $value) {
      $html .= '<div><dt>' . $label . '</dt><dd>' . self::e($value) . '</dd></div>';
    }
    if ($study['inmueble'] !== '') {
      $html .= '<div><dt>Inmueble</dt><dd>' . self::propertyButton($study, $pk) . '</dd></div>';
    }
    $html .= '</dl>';
    if ($study['documentos'] !== []) {
      $html .= self::documentList($study['documentos']);
    }
    if ($study['estado'] === CommercialStudiesService::POSTPONED && $study['faltante'] !== '') {
      $html .= '<p class="cst-note"><strong>Falta:</strong> ' . nl2br(self::e($study['faltante'])) . '</p>';
    }
    $html .= '<div class="cst-actions"><button type="button" class="cqt-secondary cqt-small" data-cst-view="' . $id . '" data-ticket-pk="' . $pk . '">' . self::icon('visibility') . 'Ver estudio</button>'
      . self::copyButton($study['enlace'], 'Copiar enlace del cliente');
    if ($can['responder'] && $study['respondible']) {
      $html .= '<button type="button" class="cqt-primary cqt-small" data-cst-toggle="respond-' . $id . '" aria-expanded="false">' . self::icon('fact_check') . 'Registrar respuesta</button>';
    }
    if ($can['crear'] && $study['editable']) {
      $html .= '<button type="button" class="cqt-secondary cqt-small" data-cst-toggle="edit-' . $id . '" aria-expanded="false">' . self::icon('edit') . 'Editar</button>';
    }
    if ($can['desistir'] && $study['desistible']) {
      $html .= '<button type="button" class="cqt-secondary cqt-small cst-danger" data-cst-toggle="desist-' . $id . '" aria-expanded="false">' . self::icon('block') . 'Desistir negocio</button>';
    }
    $html .= '</div>';
    if ($can['responder'] && $study['respondible']) {
      $html .= self::respondForm($study, $data, $pk);
    }
    if ($can['crear'] && $study['editable']) {
      $html .= '<form class="cst-form cst-inline" data-cst-form="edit" data-cst-panel="edit-' . $id . '" hidden novalidate><h3>Editar estudio #' . $id . '</h3>'
        . '<input type="hidden" name="ticket_pk" value="' . $pk . '"><input type="hidden" name="id" value="' . $id . '">'
        . self::baseFields($data, $study)
        . ($study['estado'] === CommercialStudiesService::POSTPONED ? '<label class="cqt-field"><span>Información o documentación faltante <em aria-hidden="true">*</em></span><textarea name="faltante" rows="3" maxlength="2000" required>' . self::e($study['faltante']) . '</textarea></label>' : '')
        . ($study['estado'] === CommercialStudiesService::APPROVED ? self::documentEditor($study['documentos']) : '')
        . '<p class="cqt-hint">Si el estudio ya tiene caso de entrega y contrato, también se les corrige la aseguradora y la solicitud.</p>'
        . '<p class="cqt-error" data-cst-error role="alert" hidden></p>'
        . '<div class="cst-form-actions"><button type="submit" class="cqt-primary cqt-small">' . self::icon('save') . 'Guardar cambios</button><button type="button" class="cqt-secondary cqt-small" data-cst-toggle="edit-' . $id . '">Cancelar</button></div></form>';
    }
    if ($can['desistir'] && $study['desistible']) {
      $html .= self::desistForm($id, $data['motivos_negocio'], $pk, 'desist-' . $id, $data['inmobiliarias'] ?? [], $data['categorias_motivo'] ?? []);
    }
    return $html . '</article>';
  }

  /**
   * Popup de Responder del listado: el resumen del estudio y su formulario de respuesta, sin abrir la tarea.
   * El contenedor lleva data-cst-task para que la búsqueda de inmuebles use la tarea del estudio.
   * @param array<string,mixed> $study @param array<string,mixed> $data CommercialStudiesService::formData()
   */
  public static function respondDialog(array $study, array $data, int $pk): string
  {
    $summary = implode(' · ', array_filter([(string) $study['cliente'], trim((string) $study['aseguradora'] . ($study['num_solicitud'] !== '' ? ' · solicitud ' . $study['num_solicitud'] : '')), 'Tarea #' . $pk]));
    return '<div data-cst-task data-ticket-pk="' . $pk . '"><p class="cqt-eyebrow">' . self::e($summary) . '</p>'
      . ($study['estado'] === CommercialStudiesService::POSTPONED && $study['faltante'] !== '' ? '<p class="cst-note"><strong>Falta:</strong> ' . nl2br(self::e($study['faltante'])) . '</p>' : '')
      . self::respondForm($study, $data, $pk, true) . '</div>';
  }

  /** @param array<string,mixed> $study @param array<string,mixed> $data */
  private static function respondForm(array $study, array $data, int $pk, bool $dialog = false): string
  {
    $id = (int) $study['id'];
    $options = self::pairs(CommercialStudiesService::RESPONSES);
    if ($study['estado'] === CommercialStudiesService::POSTPONED) {
      $options = [CommercialStudiesService::WAITING => 'Esperando respuesta (se completaron los documentos)'] + $options;
    }
    $services = '';
    foreach ($data['servicios'] as $service) {
      $services .= '<label class="cst-chip"><input type="checkbox" name="servicios_publicos[]" value="' . self::e($service) . '" data-cst-service><span>' . self::e($service) . '</span></label>';
    }
    return '<form class="cst-form cst-inline" data-cst-form="respond"' . ($dialog ? '' : ' data-cst-panel="respond-' . $id . '" hidden') . ' novalidate><h3>Respuesta del estudio #' . $id . '</h3>'
      . '<input type="hidden" name="ticket_pk" value="' . $pk . '"><input type="hidden" name="id" value="' . $id . '">'
      . '<div class="cst-grid">' . self::select('estado', 'Respuesta de la aseguradora', $options, '', 'Elige una opción', true, ' data-cst-response') . '</div>'
      . '<div data-cst-when="' . CommercialStudiesService::POSTPONED . '" hidden><label class="cqt-field"><span>Información o documentación faltante <em aria-hidden="true">*</em></span><textarea name="faltante" rows="3" maxlength="2000" placeholder="Todo lo que falta para obtener la respuesta del estudio">' . self::e($study['faltante']) . '</textarea></label></div>'
      . '<div data-cst-when="' . CommercialStudiesService::DESISTED . '" hidden><div class="cst-grid">' . self::select('motivo', 'Razón de desistir', ReasonCategories::group('desistimiento', $data['motivos'], $data['categorias_motivo'] ?? []), '', 'Elige una razón', false, ' data-cst-reason="desistimiento"') . '</div>' . self::otherReason('desistimiento', 'motivo_otro') . self::agencyField($data['inmobiliarias'] ?? []) . '</div>'
      . '<div data-cst-when="' . CommercialStudiesService::REJECTED . '" hidden><div class="cst-grid">' . self::select('motivo_rechazo', 'Motivo del rechazo <em aria-hidden="true">*</em>', self::pairs($data['motivos_rechazo'] ?? []), '', 'Elige un motivo', false, ' data-cst-reason="rechazo"') . '</div>' . self::otherReason('rechazo', 'motivo_rechazo_otro') . '<p class="cqt-hint">Es interno: sirve para las estadísticas y el cliente no lo ve.</p></div>'
      . '<div data-cst-when="' . CommercialStudiesService::DESISTED . ' ' . CommercialStudiesService::REJECTED . '" hidden><label class="cqt-field"><span>Observación para el cliente</span><textarea name="observacion" rows="2" maxlength="2000" placeholder="Opcional"></textarea></label></div>'
      . self::closeTaskChoice()
      . self::approveWizard($data, $services)
      . '<p class="cqt-error" data-cst-error role="alert" hidden></p>'
      . '<div class="cst-form-actions cst-respond-actions">'
      . '<button type="button" class="cqt-secondary cqt-small" data-cst-step-prev hidden>' . self::icon('arrow_back') . 'Anterior</button>'
      . '<button type="button" class="cqt-secondary cqt-small" ' . ($dialog ? 'data-cst-dialog-close' : 'data-cst-toggle="respond-' . $id . '"') . '>Cancelar</button>'
      . '<span class="cst-actions-gap"></span>'
      . '<button type="button" class="cqt-primary cqt-small" data-cst-step-next hidden>Siguiente' . self::icon('arrow_forward') . '</button>'
      . '<button type="submit" class="cqt-primary cqt-small">' . self::icon('send') . 'Guardar respuesta y avisar al cliente</button></div></form>';
  }

  /**
   * Rechazado o desistido: quien responde decide si la tarea se cierra o sigue abierta, porque el cliente puede hacer
   * otro estudio con la misma u otra aseguradora. Sin opción marcada para que sea una decisión consciente.
   */
  private static function closeTaskChoice(): string
  {
    $option = static fn(string $value, string $icon, string $title, string $detail): string => '<label class="cst-choice"><input type="radio" name="cerrar_tarea" value="' . $value . '" data-cst-close-task>'
      . '<span class="cst-choice-icon" aria-hidden="true">' . self::icon($icon) . '</span><span class="cst-choice-text"><strong>' . $title . '</strong><small>' . $detail . '</small></span></label>';
    return '<fieldset class="cst-close-task" data-cst-when="' . CommercialStudiesService::DESISTED . ' ' . CommercialStudiesService::REJECTED . '" hidden>'
      . '<legend>¿Cerrar la tarea? <em class="cst-req" aria-hidden="true">*</em></legend>'
      . '<p class="cqt-hint">El cliente puede hacer otro estudio con la misma u otra aseguradora. Si es así, deja la tarea abierta.</p>'
      . '<div class="cst-choices">'
      . $option('0', 'autorenew', 'No, dejarla abierta', 'Queda en "' . CommercialStudiesService::REOPEN_STATUS[0] . '" para registrar otro estudio.')
      . $option('1', 'task_alt', 'Sí, cerrar la tarea', 'Queda cerrada como rechazada o desistida.')
      . '</div></fieldset>';
  }

  /** Pasos de la aprobación: número => [título, qué se hace]. */
  private const APPROVE_STEPS = [
    1 => ['Inmueble', 'Cuál se entrega'],
    2 => ['Llaves y servicios', 'Dónde están y qué servicios tiene'],
    3 => ['Documentos', 'Asegurable, recibos y documento'],
    4 => ['Confirmar', 'Revisa y avisa al cliente'],
  ];

  /**
   * Datos de la aprobación en pasos (commercial-studies.js los recorre y valida antes de avanzar): inmueble, llaves y
   * servicios, documentos y un resumen para confirmar. Todo va en el mismo formulario: los pasos solo se ocultan.
   * @param array<string,mixed> $data
   */
  private static function approveWizard(array $data, string $services): string
  {
    $steps = '';
    foreach (self::APPROVE_STEPS as $number => [$title, $detail]) {
      $steps .= '<li><button type="button" class="cst-stepper-btn" data-cst-goto="' . $number . '" aria-label="Paso ' . $number . ': ' . $title . '"' . ($number === 1 ? ' aria-current="step"' : '') . '>'
        . '<span class="cst-stepper-num" aria-hidden="true">' . $number . '</span><span class="cst-stepper-text"><strong>' . $title . '</strong><small>' . $detail . '</small></span></button></li>';
    }
    $step = static fn(int $number, string $body): string => '<section class="cst-step" data-cst-step="' . $number . '"' . ($number === 1 ? '' : ' hidden') . ' aria-label="' . self::APPROVE_STEPS[$number][0] . '">'
      . '<h4 class="cst-step-title" tabindex="-1">Paso ' . $number . ' de ' . count(self::APPROVE_STEPS) . ' · ' . self::APPROVE_STEPS[$number][0] . '</h4>' . $body . '</section>';
    return '<div data-cst-when="' . CommercialStudiesService::APPROVED . '" hidden class="cst-approve" data-cst-wizard data-cst-current="1">'
      . '<ol class="cst-stepper" aria-label="Pasos de la aprobación">' . $steps . '</ol>'
      . $step(1, self::propertyPicker($data))
      . $step(2, '<p class="cqt-hint">Opcional, pero ayuda a quien hace la entrega.</p>'
        . '<div class="cst-box"><p class="cst-box-title">' . self::icon('key') . 'Llaves y entrega</p><div class="cst-pair">'
        . self::input('ubicacion_llaves', 'Dónde están las llaves', '', false, 'text', ' maxlength="160" placeholder="Ej.: en portería"')
        . self::input('persona_llaves', 'Quién las tiene', '', false, 'text', ' maxlength="160" placeholder="Nombre"')
        . self::input('contacto_llaves', 'Teléfono de quien las tiene', '', false, 'tel', ' maxlength="30" placeholder="Ej.: 300 123 4567"')
        . self::input('fecha_posible_entrega', 'Fecha posible de entrega', '', false, 'date')
        . '</div></div>'
        . '<div class="cst-box"><p class="cst-box-title">' . self::icon('bolt') . 'Servicios públicos del inmueble</p>'
        . '<p class="cqt-hint">Se marcan solos con los del inmueble elegido; corrígelos si hace falta.</p><div class="cst-service-chips">' . $services . '</div></div>')
      . $step(3, self::documentInputs(true))
      . $step(4, '<dl class="cst-summary" data-cst-summary></dl>'
        . '<p class="cst-approve-note">' . self::icon('info') . '<span>Al guardar se crea el caso de entrega "Revisión antes de la ocupación" para <strong>' . self::e($data['responsable_entrega'] !== '' ? $data['responsable_entrega'] : 'el responsable de las entregas (elígelo en Configuración)') . '</strong>, el contrato "No asignado" por entregar, el inmueble queda "En proceso de cierre" y el cliente recibe el aviso por correo y WhatsApp.</span></p>')
      . '</div>';
  }

  /**
   * Buscador del inmueble que se entrega: de entrada, los cotizados en la tarea (si tiene cotizaciones); con filtros de
   * origen (cotizados en la tarea o todos) y la búsqueda por texto. Los resultados se cargan al elegir "Aprobado" (commercial-studies.js).
   * @param array<string,mixed> $data
   */
  private static function propertyPicker(array $data): string
  {
    $quoted = (int) ($data['cotizados'] ?? 0);
    // Sin name: son filtros del buscador, no datos de la respuesta.
    $filter = static function (string $key, string $label, array $values, string $current): string {
      $html = '<label class="cqt-field"><span>' . $label . '</span><select data-cst-property-filter="' . $key . '">';
      foreach ($values as $value => $text) {
        $html .= '<option value="' . self::e($value) . '"' . ((string) $value === $current ? ' selected' : '') . '>' . self::e($text) . '</option>';
      }
      return $html . '</select></label>';
    };
    return '<div class="cst-property" data-cst-property><p class="cqt-hint">Elige el inmueble que se entrega <em class="cst-req" aria-hidden="true">*</em>. Solo se pueden entregar inmuebles públicos o en borrador'
      . ($quoted > 0 ? '; de entrada salen los cotizados en esta tarea.' : '. Esta tarea no tiene inmuebles cotizados.') . '</p>'
      . '<div class="cst-property-filters">'
      . $filter('origen', 'Mostrar', ['cotizados' => 'Cotizados en esta tarea (' . $quoted . ')', 'todos' => 'Todos los públicos o en borrador'], $quoted > 0 ? 'cotizados' : 'todos')
      . '<label class="cqt-field cst-property-q"><span>Buscar</span><input type="search" data-cst-property-search placeholder="Código, dirección, barrio, conjunto o propietario" autocomplete="off"></label>'
      . '</div>'
      . '<input type="hidden" name="id_inmueble" data-cst-property-code><p class="cst-picked" data-cst-property-picked hidden></p><ul class="cst-results" data-cst-property-results aria-live="polite"></ul></div>';
  }

  /** Código del inmueble que abre su ficha interna (la misma de la tarea; dentro está "Ver en la web"). @param array<string,mixed> $study */
  private static function propertyButton(array $study, int $pk = 0): string
  {
    return '<button type="button" class="cqt-link cst-property-link" data-commercial-property-detail="' . self::e($study['inmueble']) . '" data-study-id="' . (int) $study['id'] . '"' . ($pk > 0 ? ' data-ticket-pk="' . $pk . '"' : '') . ' title="Ver la ficha del inmueble">'
      . self::icon('home') . '#' . self::e($study['inmueble']) . '</button>';
  }

  private static function copyButton(string $url, string $label): string
  {
    return $url === '' ? '' : '<button type="button" class="cqt-secondary cqt-small" data-cst-copy="' . self::e($url) . '" title="Enlace para que el cliente siga su estudio">' . self::icon('link') . $label . '</button>';
  }

  /** Campos de archivo de cada documento (CommercialStudiesService::DOCUMENTS). */
  private static function documentInputs(bool $required): string
  {
    $html = '<fieldset class="cst-docs"><legend>' . ($required ? 'Documentos de la aprobación' : 'Agregar documentos') . '</legend>';
    foreach (CommercialStudiesService::DOCUMENTS as $type => [$title, $formats, $max, $help]) {
      $accept = implode(',', array_merge(array_map(static fn(string $ext): string => '.' . $ext, array_values(array_unique($formats))), array_keys($formats)));
      $kinds = implode(', ', array_map('strtoupper', array_values(array_unique($formats))));
      // La lista de archivos elegidos (con Quitar) va fuera del label para que sus botones no abran el selector.
      $html .= '<div class="cst-doc"><label class="cqt-field"><span>' . self::e($title) . ($required ? ' <em aria-hidden="true">*</em>' : '') . '</span>'
        . '<input type="file" name="docs_' . $type . '[]" accept="' . self::e($accept) . '"' . ($max > 1 ? ' multiple' : '') . ' data-cst-doc="' . $type . '" data-cst-doc-max="' . $max . '" data-cst-doc-title="' . self::e($title) . '" data-cst-doc-kinds="' . self::e(implode(',', array_values(array_unique($formats)))) . '"></label>'
        . '<ul class="cst-filelist" data-cst-doc-list="' . $type . '" aria-live="polite" hidden></ul>'
        . '<small class="cqt-hint">' . self::e($help) . ' ' . $kinds . ($max > 1 ? ', hasta ' . $max . ' archivos (puedes elegirlos en varias veces)' : '') . '.</small></div>';
    }
    return $html . '<p class="cqt-hint">Quedan en el estudio y en el caso de entrega ("Ver documentos" del panel inmobiliario).</p></fieldset>';
  }

  /**
   * Documentos de un estudio aprobado en el formulario de edición: quitar los que sobran y agregar otros.
   * @param list<array{tipo:string,titulo:string,nombre:string,url:string,fecha:int,por:string}> $documents
   */
  private static function documentEditor(array $documents): string
  {
    $html = '';
    if ($documents !== []) {
      $html .= '<fieldset class="cst-docs"><legend>Documentos actuales</legend>';
      foreach ($documents as $index => $document) {
        $html .= '<label class="cqt-check"><input type="checkbox" name="quitar_documentos[]" value="' . $index . '"><span>Quitar <strong>' . self::e($document['titulo']) . '</strong>: ' . self::e($document['nombre']) . '</span></label>';
      }
      $html .= '</fieldset>';
    }
    return $html . self::documentInputs(false);
  }

  /** @param list<array{tipo:string,titulo:string,nombre:string,url:string,fecha:int,por:string}> $documents */
  public static function documentList(array $documents): string
  {
    $html = '<div class="cst-doclist"><h3>Documentos</h3><ul>';
    foreach ($documents as $document) {
      $pdf = preg_match('/\.pdf&/', $document['url']) === 1;
      $html .= '<li><button type="button" class="cst-docbtn" data-cst-file="' . self::e($document['url']) . '" data-cst-file-title="' . self::e($document['titulo'] . ' · ' . $document['nombre']) . '">'
        . self::icon($pdf ? 'picture_as_pdf' : 'image') . '<span><strong>' . self::e($document['titulo']) . '</strong><small>' . self::e($document['nombre']) . '</small></span></button></li>';
    }
    return $html . '</ul></div>';
  }

  /**
   * Con «Otro» en el motivo de desistir o de rechazo, se escribe cuál (máximo cinco palabras): el servidor lo limpia y,
   * si es nuevo, lo agrega a su lista de Configuración (CommercialTaskReasons::resolveOther). Lo muestra el JS al elegir Otro.
   */
  private static function otherReason(string $list, string $name): string
  {
    $words = \SCM\Commercial\CommercialTaskReasons::OTHER_MAX_WORDS;
    return '<div data-cst-other="' . $list . '" hidden><label class="cqt-field"><span>¿Cuál es el motivo? <em aria-hidden="true">*</em></span>'
      . '<input type="text" name="' . $name . '" maxlength="60" disabled data-cst-max-words="' . $words . '" placeholder="Escríbelo en máximo ' . $words . ' palabras" autocomplete="off"></label>'
      . '<p class="cqt-hint">Si es nuevo, se agrega a la lista para elegirlo la próxima vez.</p></div>';
  }

  /**
   * «¿Con qué inmobiliaria?» al desistir con un motivo que dice que fue con otra (CompetitorAgencies, como al cerrar la
   * tarea): del catálogo de Añadir aviso y precaptación o escrita con «Agregar» (queda en el catálogo, sin repetirse).
   * Opcional e interna. El JS la muestra solo con esos motivos (el mismo patrón, sobre el motivo o lo escrito en «Otro»).
   * @param list<string> $agencies
   */
  private static function agencyField(array $agencies): string
  {
    $html = '<div data-cst-agency data-cst-agency-pattern="' . self::e(\SCM\Commercial\CompetitorAgencies::PATTERN) . '" hidden><label class="cqt-field"><span>¿Con qué inmobiliaria? <small>(opcional)</small></span>'
      . '<select name="inmobiliaria" multiple data-allow-create data-max="1" data-close-on-pick data-placeholder="Busca o escribe la inmobiliaria…" disabled>';
    foreach ($agencies as $agency) {
      $html .= '<option value="' . self::e($agency) . '">' . self::e($agency) . '</option>';
    }
    return $html . '</select></label><p class="cqt-hint">Si no está en la lista, escríbela y elige «Agregar». Si el cliente no lo dijo, déjalo vacío.</p></div>';
  }

  /**
   * Formulario de desistir el negocio (en la tarea, en línea; en el listado, dentro de un popup).
   * @param list<string> $reasons
   * @param list<string> $agencies Catálogo de inmobiliarias para los motivos que dicen que fue con otra.
   */
  public static function desistForm(int $id, array $reasons, int $ticketPk, string $panel = '', array $agencies = [], array $categories = []): string
  {
    return '<form class="cst-form cst-inline cst-desist" data-cst-form="desist"' . ($panel !== '' ? ' data-cst-panel="' . $panel . '" hidden' : '') . ' novalidate><h3>Desistir el negocio del estudio #' . $id . '</h3>'
      . ($ticketPk > 0 ? '<input type="hidden" name="ticket_pk" value="' . $ticketPk . '">' : '') . '<input type="hidden" name="id" value="' . $id . '">'
      . '<p class="cst-warning">' . self::icon('warning') . '<span>El contrato "No asignado" queda desistido, el inmueble vuelve a <strong>En borrador</strong>, el caso de entrega se cierra como desistido, la hoja de cierre queda desistida, si el mandato estaba en firma se anula (el propietario ya no lo puede firmar) y la tarea queda desistida. Con <strong>Cambio de inmueble</strong> el estudio vuelve a "Esperando respuesta" para aprobarlo con otro inmueble.</span></p>'
      . '<div class="cst-grid">' . self::select('motivo', 'Motivo', ReasonCategories::group('desistimiento', $reasons, $categories), '', 'Elige un motivo', true, ' data-cst-reason="desistimiento"') . '</div>' . self::otherReason('desistimiento', 'motivo_otro') . self::agencyField($agencies)
      . '<label class="cqt-field"><span>Observación</span><textarea name="observacion" rows="2" maxlength="2000" placeholder="Opcional"></textarea></label>'
      . '<label class="cqt-check"><input type="checkbox" name="confirmar" value="1" required> Entiendo que esta acción no se puede deshacer desde el panel.</label>'
      . '<p class="cqt-error" data-cst-error role="alert" hidden></p>'
      . '<div class="cst-form-actions"><button type="submit" class="cqt-primary cqt-small cst-danger-solid">' . self::icon('block') . 'Desistir negocio</button>'
      . ($panel !== '' ? '<button type="button" class="cqt-secondary cqt-small" data-cst-toggle="' . $panel . '">Cancelar</button>' : '<button type="button" class="cqt-secondary cqt-small" data-cst-dialog-close>Cancelar</button>') . '</div></form>';
  }

  /** Popup con el estudio (vista interna de estudio.php con la sesión del panel). */
  public static function viewer(int $id): string
  {
    $staff = PublicStudyAccess::staffUrl($id);
    $client = PublicStudyAccess::url($id);
    return '<div class="cqt-viewer-box" role="document"><header class="cqt-viewer-head"><h2 id="cst-viewer-title">Estudio de aseguradora #' . $id . '</h2><div class="cqt-viewer-actions">'
      . '<button type="button" class="cqt-secondary" data-cqt-copy="' . self::e($client) . '">' . self::icon('content_copy') . 'Copiar enlace del cliente</button>'
      . '<a class="cqt-secondary" href="' . self::e($staff) . '" target="_blank" rel="noopener">' . self::icon('open_in_new') . 'Abrir</a>'
      . '<button type="button" class="cqt-icon" data-cst-viewer-close aria-label="Cerrar">' . self::icon('close') . '</button></div></header>'
      . '<iframe class="cqt-frame" src="' . self::e($staff . '&embed=1') . '" title="Estudio de aseguradora #' . $id . '"></iframe></div>';
  }

  // ── Pestaña Estudios ────────────────────────────────

  /** @param array<string,mixed> $input */
  public static function page(array $input, CommercialStudiesService $service, CommercialAccessPolicy $policy): string
  {
    $listing = $service->listing($input);
    $f = $listing['filters'];
    $mine = $listing['mine'] || !$listing['team'];
    return '<section class="cqt cqt-page cst" data-cst-page>'
      . '<header class="cqt-head"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">verified_user</span></span><div><p class="cqt-eyebrow">Actividades comerciales · Registros</p><h1>' . ($listing['mine'] ? 'Mis estudios' : 'Estudios de aseguradora') . '</h1><p>'
      . ($mine ? 'Los estudios de aseguradora que has registrado.' : 'Los estudios de aseguradora de todo el equipo.')
      . ' Se crean y se editan desde el popup de cada tarea con el botón Estudio de aseguradora; los que esperan respuesta se responden también desde aquí con Responder.</p></div></header>'
      . '<form class="cqt-filters cqt-list-filters" data-cst-list-filters aria-label="Filtros de estudios">'
      . ($listing['mine'] ? '<input type="hidden" name="portafolio" value="1">' : '')
      . '<input type="hidden" name="es_estado" value="' . self::e($f['estado']) . '">'
      . '<label class="cqt-field cqt-wide"><span>Buscar</span><input type="search" name="es_q" value="' . self::e($f['q']) . '" placeholder="Cliente, celular, correo, solicitud, estudio, tarea o inmueble"></label>'
      . self::select('es_aseguradora', 'Aseguradora', self::pairs($service->insurers()), $f['aseguradora'], 'Todas')
      . ($listing['team'] && !$listing['mine'] ? self::select('es_empleado', 'Consultor/a', $service->creators(), $f['empleado'], 'Todo el equipo') : '')
      . '<label class="cqt-field"><span>Desde</span><input type="date" name="es_desde" value="' . self::e($f['desde']) . '"></label>'
      . '<label class="cqt-field"><span>Hasta</span><input type="date" name="es_hasta" value="' . self::e($f['hasta']) . '"></label>'
      . '<div class="cqt-filter-actions"><button type="submit" class="cqt-primary">Filtrar</button><button type="button" class="cqt-secondary" data-cst-list-clear>Limpiar</button></div>'
      . '</form><div data-cst-list aria-live="polite">' . self::results($listing, $policy, $service->canDesist()) . '</div></section>';
  }

  /** @param array<string,mixed> $listing */
  public static function results(array $listing, CommercialAccessPolicy $policy, bool $canDesist): string
  {
    $current = $listing['filters']['estado'];
    $all = array_sum($listing['estados']);
    $html = '<div class="cst-pills" role="group" aria-label="Estado del estudio"><button type="button" class="cst-pill" data-cst-state="" aria-pressed="' . ($current === '' ? 'true' : 'false') . '">Todos <strong>' . number_format($all, 0, ',', '.') . '</strong></button>';
    foreach (CommercialStudiesService::LIST_STATES as $state) {
      $count = (int) ($listing['estados'][$state] ?? 0);
      $html .= '<button type="button" class="cst-pill cst-pill--' . self::STATE_TONES[$state] . '" data-cst-state="' . self::e($state) . '" aria-pressed="' . ($current === $state ? 'true' : 'false') . '">' . self::e($state) . ' <strong>' . number_format($count, 0, ',', '.') . '</strong></button>';
    }
    $html .= '</div>';
    if ($listing['rows'] === []) {
      return $html . '<p class="cqt-empty">No hay estudios con estos filtros.</p>';
    }
    $canOpenTask = $policy->canAct('ver_ticket');
    $html .= '<div class="cqt-table-wrap"><table class="cqt-table"><thead><tr><th>Estudio</th><th>Cliente</th><th>Aseguradora</th><th>Inmueble</th><th>Tarea</th><th>Consultor/a</th><th><span class="sr-only">Acciones</span></th></tr></thead><tbody>';
    foreach ($listing['rows'] as $row) {
      $id = (int) $row['id'];
      $task = $row['tarea'] > 0 ? ($canOpenTask ? '<button type="button" class="cqt-link" data-commercial-open-case="' . $row['tarea'] . '">#' . $row['tarea'] . '</button>' : '#' . $row['tarea']) : '<span class="cqt-muted">Sin tarea</span>';
      $html .= '<tr>'
        . '<td data-label="Estudio"><strong>#' . $id . '</strong><small>' . self::e($row['fecha']) . '</small>' . self::state($row['estado']) . '</td>'
        . '<td data-label="Cliente"><strong>' . self::e($row['cliente'] ?: 'Sin nombre') . '</strong><small>' . self::e($row['celular']) . '</small><small>' . self::e($row['correo']) . '</small></td>'
        . '<td data-label="Aseguradora"><strong>' . self::e($row['aseguradora']) . '</strong><small>Solicitud ' . self::e($row['num_solicitud']) . '</small><small>' . self::e($row['valor']) . '</small></td>'
        . '<td data-label="Inmueble">' . ($row['inmueble'] !== ''
          ? self::propertyButton($row) . ($row['inmueble_titulo'] !== '' ? '<small>' . self::e($row['inmueble_titulo']) . '</small>' : '') . ($row['inmueble_detalle'] !== '' ? '<small>' . self::e($row['inmueble_detalle']) . '</small>' : '')
          : '<span class="cqt-muted">Sin inmueble</span>') . '</td>'
        . '<td data-label="Tarea">' . $task . '</td>'
        . '<td data-label="Consultor/a">' . self::e($row['asesor'] ?: 'Sin consultor/a') . '</td>'
        . '<td data-label="Acciones"><div class="cqt-row-actions cst-row-actions">'
        // Responder abre un popup con el mismo formulario de respuesta de la tarea, sin salir del listado.
        . ($canOpenTask && $row['tarea'] > 0 && $row['respondible'] ? '<button type="button" class="cqt-primary cqt-small" data-cst-respond="' . $id . '">' . self::icon('fact_check') . 'Responder</button>' : '')
        . '<button type="button" class="cqt-secondary cqt-small" data-cst-view="' . $id . '">' . self::icon('visibility') . 'Ver</button>'
        . self::copyButton($row['enlace'], 'Enlace')
        . ($canDesist && $row['desistible'] ? '<button type="button" class="cqt-secondary cqt-small cst-danger" data-cst-desist="' . $id . '">' . self::icon('block') . 'Desistir negocio</button>' : '')
        . '</div></td></tr>';
    }
    $html .= '</tbody></table></div>';
    $pages = (int) ceil($listing['total'] / $listing['per_page']);
    if ($pages > 1) {
      $page = $listing['page'];
      $html .= '<nav class="cqt-pager" aria-label="Páginas de estudios"><button type="button" class="cqt-secondary" data-cst-list-page="' . ($page - 1) . '"' . ($page <= 1 ? ' disabled' : '') . '>Anterior</button><span>Página ' . $page . ' de ' . $pages . '</span><button type="button" class="cqt-secondary" data-cst-list-page="' . ($page + 1) . '"' . ($page >= $pages ? ' disabled' : '') . '>Siguiente</button></nav>';
    }
    return $html;
  }

  /**
   * @param list<array{codigo:string,titulo:string,detalle:string,servicios:list<string>,cotizado?:bool,disponible?:bool,estado?:string}> $items
   * @param bool $quotedOnly Si se pidieron solo los cotizados en la tarea (cambia el texto del vacío).
   */
  public static function propertyResults(array $items, bool $quotedOnly = false): string
  {
    if ($items === []) {
      return '<li class="cst-results-empty">' . self::icon('home_work') . '<span>' . ($quotedOnly
        ? 'Ningún inmueble cotizado en esta tarea coincide. Cambia <strong>Mostrar</strong> a "Todos los públicos o en borrador" para buscar otro.'
        : 'No hay inmuebles públicos o en borrador con estos filtros.') . '</span></li>';
    }
    $html = '';
    foreach ($items as $item) {
      $state = (string) ($item['estado'] ?? '');
      $badges = (!empty($item['cotizado']) ? '<span class="cst-badge cst-badge--quoted">' . self::icon('request_quote') . 'Cotizado</span>' : '')
        . ($state !== '' ? '<span class="cst-badge">' . self::e($state === 'Publico' ? 'Público' : $state) . '</span>' : '');
      $body = '<strong>#' . self::e($item['codigo']) . ' · ' . self::e($item['titulo']) . '</strong>'
        . ($item['detalle'] !== '' ? '<small>' . self::e($item['detalle']) . '</small>' : '') . '<span class="cst-badges">' . $badges . '</span>';
      if (($item['disponible'] ?? true) === false) {
        $html .= '<li><div class="cst-result cst-result--off" aria-disabled="true">' . $body . '<small>No se puede entregar: está "' . self::e($state) . '".</small></div></li>';
        continue;
      }
      $html .= '<li><button type="button" class="cst-result" data-cst-pick="' . self::e($item['codigo']) . '" data-label="' . self::e('#' . $item['codigo'] . ' · ' . $item['titulo']) . '" data-services="' . self::e(implode('|', $item['servicios'])) . '">'
        . $body . '</button></li>';
    }
    return $html;
  }
}
