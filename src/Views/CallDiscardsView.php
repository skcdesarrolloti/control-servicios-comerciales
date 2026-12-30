<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\Calls\CallDiscards;
use SCM\Commercial\Calls\CommercialCallsService;

/** Llamadas › por qué no lleva tarea: los campos del formulario y la ventana «Descarte» con su historial. */
final class CallDiscardsView
{
  private static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  /** @param array<string,string> $options */
  private static function select(string $name, string $label, array $options, string $current): string
  {
    $html = '<label class="ccl-field"><span>' . $label . '</span><select name="' . $name . '"><option value="">Elige una opción</option>';
    foreach ($options as $value => $text) $html .= '<option value="' . self::e($value) . '"' . ((string) $value === $current ? ' selected' : '') . '>' . self::e($text) . '</option>';
    return $html . '</select></label>';
  }

  private static function input(string $name, string $label, string $value, string $type = 'text', string $extra = ''): string
  {
    return '<label class="ccl-field"><span>' . $label . '</span><input type="' . $type . '" name="' . $name . '" value="' . self::e($value) . '" autocomplete="off" ' . $extra . '></label>';
  }

  /**
   * commercial-calls.js lo muestra con «No merece tarea» y enseña lo que pide cada motivo.
   * @param array{tema:string,fila:array<string,mixed>|null,puede:bool}|null $data
   */
  public static function fields(?array $data, bool $shown): string
  {
    if ($data === null) return '';
    $open = '<div data-ccl-discard-box data-topic="' . self::e($data['tema']) . '"' . ($shown ? '' : ' hidden') . '><h3>¿Por qué no lleva tarea?</h3>';
    if (!$data['puede']) return $open . '<p class="ccl-hint">El descarte ya está validado. Para cambiarlo, ábrelo en «Ver descarte» y reábrelo.</p></div>';
    $row = $data['fila'];
    if ($row !== null && $row['estado'] === CallDiscards::REOPENED) $row = null;
    $saved = static fn(string $key): string => (string) ($row[$key] ?? '');
    $details = json_decode($saved('datos') ?: '[]', true) ?: [];
    $detail = static fn(string $key): string => is_scalar($details[$key] ?? null) ? (string) $details[$key] : '';
    $catalog = CallDiscards::catalog();
    $secondary = array_filter(explode(',', $saved('secundarias')));
    $now = time();
    $main = $others = '';
    foreach ($catalog['causas'] as $code => $cause) {
      $owner = $cause['area'] === 'consultor' ? 'el consultor/a asignado' : $cause['area'];
      $operation = ' data-op="' . self::e($cause['operacion'] ?? '') . '"';
      $main .= '<option value="' . $code . '"' . $operation . ' data-guide="' . self::e($cause['guia']) . '" data-plan="' . self::e((empty($cause['cierra']) ? 'La búsqueda sigue abierta. ' : (!empty($cause['aprueba']) ? 'Lo aprueba otra persona. ' : '')) . 'Sigue: ' . $owner . ', hasta el ' . CommercialCallsService::dateLabel(CallDiscards::due((int) $cause['dias'], $now)) . '. ' . $cause['accion']) . '"'
        . ($code === $saved('causa') ? ' selected' : '') . '>' . self::e($code . ' · ' . $cause['nombre']) . '</option>';
      $others .= '<option value="' . $code . '"' . $operation . (in_array($code, $secondary, true) ? ' selected' : '') . '>' . self::e($code . ' · ' . $cause['nombre']) . '</option>';
    }
    $for = static fn(string $code, string $html): string => '<div data-ccl-discard-for="' . $code . '" hidden><div class="ccl-grid">' . $html . '</div></div>';
    $attempts = '';
    $list = is_array($details['intentos'] ?? null) ? $details['intentos'] : [];
    for ($i = 0; $i < max(CallDiscards::ATTEMPTS, min(10, count($list) + 1)); $i++) {
      $item = $list[$i] ?? [];
      $when = isset($item['fecha']) ? (new \DateTimeImmutable('@' . (int) $item['fecha']))->setTimezone(new \DateTimeZone('America/Bogota'))->format('Y-m-d\TH:i') : '';
      $attempts .= self::input('descarte_intento[' . $i . '][fecha]', 'Intento ' . ($i + 1), $when, 'datetime-local')
        . self::select('descarte_intento[' . $i . '][canal]', 'Por dónde', array_diff_key(CallDiscards::CHANNELS, ['oficina' => 1]), (string) ($item['canal'] ?? ''))
        . self::input('descarte_intento[' . $i . '][resultado]', 'Qué pasó', (string) ($item['resultado'] ?? ''), 'text', 'maxlength="120" placeholder="No contestó, buzón…"');
    }
    return $open
      . '<p class="ccl-hint">Si todavía busca inmueble, no es un descarte: elige qué lo impidió y la solicitud sigue abierta. Si te falta algo, guarda igual: queda pendiente.</p>'
      . ($saved('falta') !== '' ? '<p class="ccl-error">' . self::e($saved('falta')) . '</p>' : '')
      . '<div class="ccl-grid"><label class="ccl-field"><span>Motivo principal</span><select name="descarte_causa"><option value="">Elige una opción</option>' . $main . '</select></label>'
      . self::select('descarte_visita', '¿Pidió visitar un inmueble?', ['Si' => 'Sí', 'No' => 'No'], $saved('visita')) . '</div>'
      . '<p class="ccl-hint" data-ccl-discard-visit hidden>Si pidió visita, lo normal es crearle la tarea. Sin tarea, lo tiene que aprobar Coordinación.</p>'
      . '<div class="ccl-locked" data-ccl-discard-guide hidden><span class="material-symbols-outlined" aria-hidden="true">fact_check</span><div><strong data-guide></strong><p data-plan></p></div></div>'
      . $for('C01', self::input('descarte_original', 'Número de la llamada original', $detail('original'), 'text', 'inputmode="numeric"'))
      . $for('C02', self::select('descarte_invalido', '¿Qué se comprobó?', CallDiscards::INVALID, $detail('invalido')) . self::select('descarte_sin_canal', '¿Se probaron los otros canales y no queda ninguno?', ['Si' => 'Sí, no queda ninguno', 'No' => 'No, falta probar'], $detail('sin_canal')))
      . $for('C03', self::select('descarte_ajeno', '¿Qué era?', CallDiscards::FOREIGN, $detail('ajeno')) . self::input('descarte_evento', 'Identificador del mensaje', $detail('evento'), 'text', 'maxlength="120"'))
      . $for('C04', self::input('descarte_area_destino', 'Área que la recibió', $detail('area_destino'), 'text', 'maxlength="120"') . self::input('descarte_recepcion', 'Número con que la recibió', $detail('recepcion'), 'text', 'maxlength="120" placeholder="Tarea o radicado"'))
      . $for('C05', self::select('descarte_retiro', '¿Qué pasó?', CallDiscards::WITHDRAWAL, $detail('retiro')))
      . $for('C06', self::select('descarte_alcance', '¿Qué no quiere recibir?', CallDiscards::REACH, $detail('alcance')))
      . '<div data-ccl-discard-when hidden><div class="ccl-grid">' . self::input('descarte_cuando', '¿Qué día lo dijo?', $detail('cuando'), 'date') . self::select('descarte_canal', '¿Por dónde lo dijo?', CallDiscards::CHANNELS, $detail('canal')) . '</div></div>'
      . $for('C07', $attempts)
      . '<label class="ccl-field"><span>Soporte: qué pasó y cómo se sabe</span><textarea name="descarte_soporte" rows="2" maxlength="600" placeholder="Datos concretos. No escribas información financiera ni documentos.">' . self::e($saved('soporte')) . '</textarea></label>'
      . '<div class="ccl-grid"><label class="ccl-field ccl-wide"><span>Qué más influyó (opcional)</span><select name="descarte_secundarias[]" multiple data-placeholder="Otros motivos">' . $others . '</select></label>'
      . self::select('descarte_origen', '¿De dónde vino el problema?', $catalog['origenes'], $saved('origen')) . self::select('descarte_origen_confirmado', '¿Está comprobado?', ['Si' => 'Sí', 'No' => 'No, es probable'], $saved('origen_confirmado')) . '</div></div>';
  }

  /** @param array<string,mixed> $data CommercialCallsService::discard() */
  public static function detail(array $data): string
  {
    $id = (int) $data['call']['_ID'];
    $row = $data['fila'];
    $name = static fn(mixed $employee): string => trim((string) $employee) === '' ? 'Sin asignar' : ($data['nombres'][trim((string) $employee)] ?? 'Funcionario ' . trim((string) $employee));
    $causes = CallDiscards::catalog()['causas'];
    $cause = static fn(string $code): string => $code === '' ? 'Sin motivo' : $code . ' · ' . ($causes[$code]['nombre'] ?? '');
    $html = '<header class="ccl-modal-head"><div><h2 id="ccl-modal-title">Descarte de la llamada #' . $id . '</h2><p>' . self::e(trim((string) ($data['call']['cliente'] ?? '')) . ' · ' . trim((string) ($data['call']['tema_ayuda'] ?? '')) . ' · ' . trim((string) ($data['call']['medio'] ?? ''))) . '</p></div><button type="button" class="ccl-icon" data-ccl-close aria-label="Cerrar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></header>'
      . '<form class="ccl-form" data-ccl-discard-form novalidate><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="operacion" value=""><div class="ccl-modal-body"><p class="ccl-error" data-ccl-error role="alert" hidden></p>';
    if ($row === null) {
      $html .= '<p class="ccl-empty">Esta llamada se marcó «No merece tarea» sin registrar el motivo.</p>';
    } else {
      $html .= '<div class="ccl-locked"><span class="material-symbols-outlined" aria-hidden="true">fact_check</span><div><strong>' . self::e($data['estado']['texto'] ?? 'Reabierta') . ' · ' . self::e($cause((string) $row['causa'])) . '</strong>'
        . ($row['falta'] !== '' ? '<p>' . self::e($row['falta']) . '</p>' : '') . ($row['soporte'] !== '' ? '<p>' . self::e($row['soporte']) . '</p>' : '') . '</div></div>';
      if ((int) $row['vence'] > 0) {
        $html .= '<p class="ccl-hint"><strong>' . ((int) $row['resuelta'] > 0 ? 'Corrección hecha el ' . self::e(CommercialCallsService::dateLabel($row['resuelta'])) : ((int) $row['vence'] < time() ? 'Corrección vencida el ' : 'Corrección para el ') . self::e(CommercialCallsService::dateLabel($row['vence']))) . '.</strong> '
          . self::e($row['area'] . ($row['responsable'] !== '' ? ' (' . $name($row['responsable']) . ')' : '') . ': ' . $row['accion'] . ($row['resolucion'] !== '' ? ' ' . $row['resolucion'] : '')) . '</p>';
      }
    }
    $buttons = '';
    if ($data['aprobar']) $buttons .= '<button type="submit" class="ccl-secondary" value="devolver">Devolver</button><button type="submit" class="ccl-primary" value="aprobar">Aprobar descarte</button>';
    if ($data['corregir']) $buttons .= '<button type="submit" class="ccl-secondary" value="resolver">Corrección hecha</button>';
    if ($data['editar'] && $data['estado'] !== null) $buttons .= '<button type="submit" class="ccl-secondary" value="reabrir">Reabrir</button>';
    if ($buttons !== '') $html .= '<label class="ccl-field"><span>Qué revisaste, qué falta, qué se hizo o por qué se reabre</span><textarea name="razon" rows="2" maxlength="400"></textarea></label>';
    if ($data['historial'] !== []) {
      $events = ['decision' => 'Se registró', 'aprobacion' => 'Se aprobó', 'devolucion' => 'Se devolvió', 'reapertura' => 'Se reabrió', 'correccion' => 'Corrección hecha'];
      $states = ['' => 'sin causa', 'pendiente' => 'pendiente', 'validado' => 'validado', 'reabierto' => 'reabierta'];
      $html .= '<h3>Historial</h3><ol class="ccl-history">';
      foreach ($data['historial'] as $item) {
        $html .= '<li><div class="ccl-history-top"><span class="ccl-history-date">' . self::e(CommercialCallsService::dateLabel($item['fecha']) . ' · ' . CommercialCallsService::timeLabel($item['fecha'])) . '</span><strong>' . self::e($events[$item['evento']] ?? $item['evento']) . '</strong></div><p class="ccl-history-meta">' . self::e($name($item['id_empleado']) . ' · ' . $cause((string) $item['causa']) . ' · de ' . ($states[$item['anterior']] ?? $item['anterior']) . ' a ' . ($states[$item['estado']] ?? $item['estado'])) . '</p>'
          . (($text = (string) ($item['razon'] ?: ($item['evento'] === 'correccion' ? $item['resolucion'] : $item['falta']))) !== '' ? '<p class="ccl-history-text">' . self::e($text) . '</p>' : '') . '</li>';
      }
      $html .= '</ol>';
    }
    return $html . '</div><footer class="ccl-modal-foot"><button type="button" class="ccl-secondary" data-ccl-close>Cerrar</button>'
      . ($data['editar'] && $data['estado'] !== null && ($row === null || $row['estado'] !== CallDiscards::VALID) ? '<button type="button" class="ccl-secondary" data-ccl-edit="' . $id . '">' . ($row === null ? 'Registrar el motivo' : 'Completar o corregir') . '</button>' : '') . $buttons . '</footer></form>';
  }
}
