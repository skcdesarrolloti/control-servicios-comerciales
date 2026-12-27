<?php
declare(strict_types=1);
namespace SCM\Views;

use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Commercial\CommercialPropertyOperationService;

final class CommercialPropertyEntryView
{
  /**
   * @param string $operation ingresar (desde la tarea) o editar, actualizar y publicar el inmueble $code (desde el listado
   *   de Inmuebles con $taskId 0, o editar desde la tarea): el mismo formulario con todo lo guardado.
   * @param list<array<string,mixed>> $ownerRequests Solicitudes del propietario que la operación deja atendidas: se
   *   muestran con su campo de respuesta.
   */
  public static function render(CommercialPropertyEntryService $service, int $taskId, string $operation = 'ingresar', int $code = 0, ?CommercialPropertyOperationService $operations = null, array $ownerRequests = []): string
  {
    $task = $service->task($taskId); $definition = $service::definition(); $options = $service->options();
    $isOperation = $operation !== 'ingresar' && $code > 0;
    // Con un código adelantado vinculado a la tarea, el formulario solo completa ese código (y propone lo que dejó el aviso nuevo).
    $draft = $isOperation ? $code : $service->linkedDraftCode($task); $draftDefaults = $draft > 0 ? $service->draftDefaults($draft) : [];
    // Al actualizar o publicar de nuevo, los datos de ingreso (tipo de captación y código anterior) se muestran pero no se cambian.
    $entryFixed = $isOperation && $service->entryFixedFor($operation, $code) ? CommercialPropertyEntryService::entryFixed($draftDefaults) : [];
    // El aliado PPH que ya recibió los puntos se muestra fijo (no se pide otra vez al publicar de nuevo).
    $pphFixed = $isOperation ? $service->pphFixed($code, $draftDefaults) : [];
    $entryFixed += $pphFixed;
    $saved = $draftDefaults['procedencia'] ?? '';
    $origin = $isOperation && is_string($saved) && $saved !== '' ? $saved : $service->taskOrigin($task); // Procedencia = medio de la tarea, no se cambia.
    // Sin inmueble vinculado, Ingresar inmueble pregunta primero: generar un código adelantado (para pegar el aviso antes) o ingresarlo completo.
    $canReserve = !$isOperation && $draft === 0 && (int) ($task['id_inmueble'] ?? 0) <= 0 && (int) ($task['id_inmueble_data'] ?? 0) <= 0;
    $heading = ['editar'=>'Editar inmueble #', 'actualizar'=>'Actualizar inmueble #', 'publicar'=>'Publicar inmueble #'][$operation] ?? '';
    $submit = ['editar'=>'Guardar cambios', 'actualizar'=>'Actualizar inmueble', 'publicar'=>'Publicar inmueble'][$operation] ?? 'Guardar inmueble';
    $intro = ['editar'=>'Revisa y corrige la información del inmueble. Sigue en borrador hasta que se publique.', 'actualizar'=>'Cambia lo que sea necesario y cuenta qué se actualizó: avisamos al propietario y al consultor/a.', 'publicar'=>'Revisa toda la información y las fotos: al publicar, el inmueble sale en la página y los portales, y la tarea se cierra.'][$operation] ?? '';
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    // Editar, actualizar y publicar no exigen tarea (hay inmuebles antiguos sin ella).
    if ($isOperation) foreach ($definition['fields'] as &$field) if ($field['name'] === 'id_ticket') $field['required'] = false;
    unset($field);
    $json = json_encode($definition, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
    $steps = [['Datos','home','Empecemos por lo esencial'],['Detalles','tune','Espacios, valores y condiciones'],['Ubicación','location_on','Dónde queda el inmueble'],['Características','checklist','Lo que hace especial al inmueble'],['Título y descripción','edit_note','Cómo se presentará el inmueble'],['Fotos y video','photo_camera','Las mejores fotos cuentan su historia']];
    // Publicar y editar (borrador): la revisión del valor por m² va en su propio paso, al final (después de las fotos y el
    // video). Al editar solo informa: lo que bloquea es publicar.
    $priceStep = $isOperation && (in_array($operation, ['publicar', 'editar'], true) || ($operation === 'actualizar' && $service->priceExceptions()));
    if ($priceStep) $steps[] = ['Revisión de precio','price_check',['publicar'=>'Revisa el valor por m² antes de publicar', 'actualizar'=>'Revisa el valor por m² antes de actualizar'][$operation] ?? 'Así quedará el valor por m² al publicarlo'];
    // El título y la descripción van al final (antes de las fotos): así la IA los escribe con todo lo demás ya lleno.
    $panels = array_fill(0, count($steps), []);
    foreach ($definition['fields'] as $field) {
      $step = match ($field['section']) { 'Datos de ingreso','Oferta y tipo de inmueble'=>0, 'Título y descripción'=>4, 'Ubicación del inmueble'=>2, 'Características del inmueble','Zonas sociales'=>3, default=>1 };
      $panels[$step][$field['section']][] = $field;
    }
    ob_start(); ?>
    <div class="commercial-entry-shell cpe-shell"><section class="csg cpe" data-commercial-property-entry data-property-definition="<?php echo $e($json); ?>" data-schedule-defaults="<?php echo $e((string) json_encode(CommercialPropertyEntryService::DEFAULT_SCHEDULES)); ?>">
      <header class="cpe-hero"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">add_home_work</span></span><div><span class="csg-eyebrow">Portafolio comercial <span>/</span> <?php echo $taskId > 0 ? 'Tarea #' . $e($taskId) : 'Inmuebles'; ?></span><h1><?php echo $isOperation ? $e($heading . $code) : ($draft > 0 ? 'Completar inmueble #' . $e($draft) : 'Ingresar inmueble'); ?></h1><p><?php echo $e($isOperation ? $intro : ($task['asunto'] ?? 'Todos los detalles de tu próxima publicación, en un solo lugar.')); ?></p></div><?php if ($taskId > 0): ?><button type="button" class="csg-secondary" data-commercial-return-case="<?php echo $e($taskId); ?>"><span class="material-symbols-outlined" aria-hidden="true">arrow_back</span> Volver a la tarea</button><?php else: ?><button type="button" class="csg-secondary" data-commercial-close-property-form><span class="material-symbols-outlined" aria-hidden="true">close</span> Cerrar</button><?php endif; ?></header>
      <?php if ($canReserve): ?>
      <div class="csg-choices cpe-start" data-entry-start-choices>
        <button type="button" class="csg-choice" data-commercial-reserve-code data-ticket-pk="<?php echo $e($taskId); ?>">
          <span class="csg-choice-icon material-symbols-outlined" aria-hidden="true">pin</span>
          <span class="csg-choice-tag">Para pegar el aviso primero</span><strong>Generar código adelantado</strong><span>Reserva el código del inmueble y lo vincula a esta tarea. Con él registras el aviso nuevo y completas la información después.</span><span class="csg-choice-action">Generar código <span class="material-symbols-outlined" aria-hidden="true">arrow_forward</span></span>
        </button>
        <button type="button" class="csg-choice" data-entry-start>
          <span class="csg-choice-icon material-symbols-outlined" aria-hidden="true">add_home_work</span>
          <span class="csg-choice-tag">Con toda la información a la mano</span><strong>Ingresar desde cero</strong><span>Llena los datos, la ubicación, las características y las fotos del inmueble ahora.</span><span class="csg-choice-action">Ingresar inmueble <span class="material-symbols-outlined" aria-hidden="true">arrow_forward</span></span>
        </button>
      </div>
      <?php endif; ?>
      <div class="cpe-body" data-entry-body<?php echo $canReserve ? ' hidden' : ''; ?>>
      <nav class="cpe-steps" aria-label="Secciones del inmueble"><?php foreach ($steps as $index => [$title,$icon,$description]): ?><button type="button" class="cpe-step" data-entry-tab="<?php echo $index; ?>" aria-controls="cpe-panel-<?php echo $index; ?>" aria-current="<?php echo $index === 0 ? 'step' : 'false'; ?>"><b class="cpe-step-pending" data-entry-pending hidden></b><span class="cpe-step-number"><?php echo $index + 1; ?></span><span class="material-symbols-outlined" aria-hidden="true"><?php echo $icon; ?></span><span><?php echo $e($title); ?></span></button><?php endforeach; ?></nav>
      <form data-property-entry-form novalidate enctype="multipart/form-data">
        <input type="hidden" name="ticket_pk" value="<?php echo $e($taskId); ?>"><input type="hidden" name="request_id" value="<?php echo bin2hex(random_bytes(16)); ?>"><?php if ($isOperation): ?><input type="hidden" name="operacion" value="<?php echo $e($operation); ?>" data-property-operation><input type="hidden" name="codigo_operacion" value="<?php echo $e($code); ?>"><?php endif; ?>
        <?php foreach ($steps as $index => [$title,$icon,$description]): ?>
          <section class="cpe-panel" id="cpe-panel-<?php echo $index; ?>" data-entry-panel="<?php echo $index; ?>"<?php echo $index ? ' hidden' : ''; ?> aria-label="<?php echo $e($title); ?>">
            <div class="cpe-panel-heading"><span class="cpe-icon"><span class="material-symbols-outlined" aria-hidden="true"><?php echo $icon; ?></span></span><div><span class="cpe-kicker">Sección <?php echo $index + 1; ?> de <?php echo count($steps); ?></span><h2><?php echo $e($description); ?></h2></div></div>
            <?php if ($index === 0 && $isOperation): echo CommercialOwnerRequestsView::answerBlock($ownerRequests, $operation), self::operationBlock($operation, $code, $operations, $e); ?>
            <?php elseif ($index === 0 && $draft > 0): // Con el código vinculado no hay nada que elegir: el modo y el código van ocultos (el título ya dice «Completar inmueble #»). ?><div class="cpe-mode-hidden" style="display:none"><input type="hidden" name="modo_ingreso" value="adelantado"><div data-property-reserved><label for="cpe-reserved">Código adelantado *</label><input id="cpe-reserved" name="codigo_adelantado" type="number" value="<?php echo $e($draft); ?>" readonly data-property-linked-code><p class="csg-help">Código #<?php echo $e($draft); ?> vinculado a esta tarea. La información se guarda con ese código.</p></div></div>
            <?php elseif ($index === 0 && $canReserve): // Elegir «Ingresar desde cero» ya respondió la pregunta: inmueble nuevo (si después se reserva el código para el video, pasa a adelantado). ?><div class="cpe-mode-hidden" style="display:none"><input type="hidden" name="modo_ingreso" value="nuevo"><div data-property-reserved hidden><input id="cpe-reserved" name="codigo_adelantado" type="number" min="1" step="1"></div></div>
            <?php elseif ($index === 0): ?><div class="cpe-mode csg-grid"><div><label for="cpe-mode">¿Cómo deseas ingresar el inmueble?</label><select id="cpe-mode" name="modo_ingreso"><option value="nuevo">Nuevo inmueble · generar código</option><option value="adelantado">Completar un código adelantado</option></select></div><div data-property-reserved hidden><label for="cpe-reserved">Código adelantado *</label><input id="cpe-reserved" name="codigo_adelantado" type="number" min="1" step="1" inputmode="numeric"><p class="csg-help">Completa un inmueble en borrador asignado a tu usuario.</p></div></div><?php endif; ?>
            <?php echo self::smartBox($index, $isOperation, $e); ?>
            <?php if ($index === 4): $remaining = \SCM\Commercial\CommercialPropertyAssistant::remaining($taskId); ?><section class="ccl-smart cpe-smart" data-entry-write data-remaining="<?php echo $e($remaining); ?>" aria-labelledby="cpe-write-title"><div class="ccl-smart-head"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">edit_note</span></span><div><h3 id="cpe-write-title">Escribir con IA</h3><p>La IA escribe el título y la descripción con todo lo que ya llenaste y con el estilo de los inmuebles publicados en la zona. Puedes generar hasta <?php echo \SCM\Commercial\CommercialPropertyAssistant::MAX_TEXTS; ?> versiones y editarlas.</p></div></div><div class="ccl-smart-actions"><button type="button" class="csg-primary" data-entry-write-run<?php echo $remaining ? '' : ' disabled'; ?>><span class="material-symbols-outlined" aria-hidden="true">auto_awesome</span><span data-entry-write-label>Generar título y descripción</span></button><button type="button" class="csg-secondary" data-entry-write-undo hidden><span class="material-symbols-outlined" aria-hidden="true">undo</span>Volver a la versión anterior</button><p class="ccl-hint" data-entry-write-status role="status" aria-live="polite"><?php echo $remaining ? 'Te quedan ' . $e($remaining) . ' de ' . \SCM\Commercial\CommercialPropertyAssistant::MAX_TEXTS . '.' : 'Ya usaste las ' . \SCM\Commercial\CommercialPropertyAssistant::MAX_TEXTS . ' versiones de esta tarea.'; ?></p></div></section><?php endif; ?>
            <?php if ($index === 3): ?><div class="cpe-neighborhood" role="status" data-neighborhood-status><span class="material-symbols-outlined" aria-hidden="true">location_on</span><span>Elige un barrio en Ubicación para ver los alrededores comunes de la zona. Marca solo las características que tenga este inmueble.</span></div><?php endif; ?>
            <?php foreach ($panels[$index] as $section => $fields): ?>
              <details class="cpe-section" open><summary><?php echo $e($section); ?></summary><div class="csg-grid">
              <?php foreach ($fields as $field):
                $name = $field['name']; $id = 'cpe-' . $name; $multiple = $service::multiple($field);
                $feature = in_array($name, ['interiores','exteriores','alrededores','zonas_sociales'], true);
                $choices = $options[$name] ?? [];
                $cards = $feature || in_array($name, ['tipo_inmueble','tipo_oferta','destinacion','tipo_apartamento'], true) || ($field['source'] === 'glossary' && $field['glossary'] === 175);
                $label = ['interiores'=>'Características internas','exteriores'=>'Características externas','alrededores'=>'Alrededores','zonas_sociales'=>'Zonas sociales'][$name] ?? ($field['label'] === $name ? ucfirst(str_replace('_', ' ', $name)) : $field['label']);
                $savedValue = $draftDefaults[$name] ?? '';
                $selected = is_array($savedValue) ? array_map('strval', $savedValue) : [];
                $savedValue = is_array($savedValue) ? (string) ($savedValue[0] ?? '') : (string) $savedValue;
                // Aviso nuevo ya montado en el código: ¿Desea aviso? queda en «Sí» y bloqueado (el servidor lo fija igual).
                $signLocked = $name === 'desea_aviso' && ($draftDefaults['presenta-aviso'] ?? '') === 'Si';
                if ($signLocked) { $savedValue = 'Si'; $selected = ['Si']; }
                $default = $name === 'id_ticket' ?($taskId > 0 ? (string) $taskId : (string) ($isOperation && ($linked = $service->linkedTask($code)) > 0 ? $linked : '')) : ($savedValue !== '' ? $savedValue : ($name === 'id_propietario' ? (string) ($task['id_propietario'] ?? '') : ($name === 'pais' ? 'Colombia' : '')));
                if ($selected === [] && $default !== '') $selected = [$default];
              ?><div data-property-field="<?php echo $e($name); ?>" class="<?php echo $cards || in_array($name, ['id_propietario','barrio'], true) || $field['type'] === 'textarea' ? 'csg-full' : ''; ?>">
                <label for="<?php echo $e($id); ?>"><?php echo $e($label . ($field['required'] ? ' *' : '')); ?><?php if ($feature): ?><span class="cpe-selected-count" data-feature-count="<?php echo $e($name); ?>">0 seleccionadas</span><?php endif; ?></label>
                <?php if ($name === 'presenta-aviso'): ?><p class="csg-help">Se marca solo: «Sí» cuando ya se registró el aviso nuevo de este código. Si el inmueble se registra antes de montar el aviso, queda en «No».</p><?php endif; ?>
                <?php if ($signLocked): ?><p class="csg-help">El aviso nuevo de este código ya se montó: queda en «Sí» y no se cambia.</p><?php endif; ?>
                <?php if ($name === 'id_propietario'): echo self::ownerPicker($service, $taskId, (int) $default, $e); ?>
                <?php elseif ($name === 'procedencia' && $origin !== ''): ?><select id="<?php echo $e($id); ?>" name="procedencia" data-locked aria-describedby="cpe-procedencia-help"><option value="<?php echo $e($origin); ?>" selected><?php echo $e(self::choiceLabel($options['procedencia'] ?? [], $origin)); ?></option></select><p class="csg-help" id="cpe-procedencia-help">Es el medio con el que se creó la tarea; no se cambia aquí.</p>
                <?php elseif (isset($entryFixed[$name]) && $field['source'] !== ''): ?><select id="<?php echo $e($id); ?>" name="<?php echo $e($name); ?>" data-locked aria-describedby="<?php echo $e($id); ?>-fixed"><option value="<?php echo $e($entryFixed[$name]); ?>" selected><?php echo $e(self::choiceLabel($options[$name] ?? [], $entryFixed[$name])); ?></option></select><p class="csg-help" id="<?php echo $e($id); ?>-fixed"><?php echo isset($pphFixed[$name]) ? 'Este aliado ya recibió los puntos por el inmueble; no se cambia.' : 'Se definió al captar el inmueble; no se cambia al actualizarlo ni al publicarlo de nuevo.'; ?></p>
                <?php elseif (isset($entryFixed[$name])): ?><input id="<?php echo $e($id); ?>" name="<?php echo $e($name); ?>" type="text" value="<?php echo $e($entryFixed[$name]); ?>" readonly data-locked aria-describedby="<?php echo $e($id); ?>-fixed"><p class="csg-help" id="<?php echo $e($id); ?>-fixed">Se definió al captar el inmueble; no se cambia al actualizarlo ni al publicarlo de nuevo.</p>
                <?php elseif ($field['source'] !== ''): ?>
                  <select id="<?php echo $e($id); ?>" name="<?php echo $e($name . ($multiple ? '[]' : '')); ?>"<?php echo $multiple ? ' multiple size="4"' : ''; ?><?php echo $signLocked ? ' data-locked' : ''; ?><?php echo $cards ? ' class="cpe-native-choice" tabindex="-1" aria-label="' . $e($label) . '"' : ($name === 'barrio' ? ' class="cpe-native-choice cpe-barrio-native" tabindex="-1" aria-label="Barrio"' : ''); ?>>
                    <?php if (!$multiple): ?><option value="">Selecciona una opción</option><?php endif; ?>
                    <?php foreach ($choices as $choice): ?><option value="<?php echo $e($choice['value']); ?>"<?php echo in_array($choice['value'], $selected, true) ? ' selected' : ''; ?><?php foreach (['pais','departamento','ciudad','ruta_asignada','latitud','longitud','codigo_postal'] as $extra) if (isset($choice[$extra])) echo ' data-' . $extra . '="' . $e($choice[$extra]) . '"'; ?>><?php echo $e($choice['label'] . ($name === 'id_propietario' ? ' · #' . $choice['value'] : '')); ?></option><?php endforeach; ?>
                  </select>
                  <?php if ($name === 'barrio') echo self::neighborhoodPicker($taskId, $e); ?>
                  <?php if ($cards): ?>
                    <div class="cpe-choice-group" data-choice-group="<?php echo $e($name); ?>">
                      <?php if ($feature): ?><div class="cpe-feature-tools"><label class="cpe-search"><span class="material-symbols-outlined" aria-hidden="true">search</span><input type="search" placeholder="Buscar una característica…" aria-label="<?php echo $e('Buscar en ' . $label); ?>" data-feature-search></label><button type="button" class="csg-secondary" data-apply-suggestions hidden>Marcar comunes del barrio</button></div><?php endif; ?>
                      <div class="cpe-choices<?php echo $feature ? ' cpe-feature-choices' : ''; ?>" role="group" aria-label="<?php echo $e($label); ?>">
                        <?php foreach ($choices as $choice): ?><button type="button" class="cpe-choice" data-choice-value="<?php echo $e($choice['value']); ?>" aria-pressed="false"><i class="fa-solid <?php echo $e(CommercialPropertyIcons::name($choice['label'])); ?>" aria-hidden="true"></i><span><?php echo $e($choice['label']); ?></span><?php if (($hint = self::choiceHint($name, $choice['label'])) !== ''): ?><span class="cpe-choice-hint"><?php echo $e($hint); ?></span><?php endif; ?><span class="cpe-choice-mark" aria-hidden="true"><i class="fa-solid fa-check"></i></span><small data-choice-suggestion hidden></small></button><?php endforeach; ?>
                      </div><p class="csg-help" data-feature-empty hidden>No hay características que coincidan con la búsqueda.</p>
                    </div>
                  <?php endif; ?>
                <?php elseif ($field['type'] === 'textarea'): ?><textarea id="<?php echo $e($id); ?>" name="<?php echo $e($name); ?>" rows="4" maxlength="20000"><?php echo $e($default); ?></textarea>
                <?php elseif ($field['type'] === 'media'): ?><label class="cpe-file" for="<?php echo $e($id); ?>" data-entry-file><span class="material-symbols-outlined" aria-hidden="true">upload_file</span><span><strong data-entry-file-name>Seleccionar el PDF</strong><small>Opcional · PDF de hasta 6 MB · arrástralo aquí o pulsa para elegir</small></span><input id="<?php echo $e($id); ?>" name="uso_suelo" type="file" accept="application/pdf"></label>
                <?php elseif (in_array($name, CommercialPropertyEntryService::MONEY, true)): ?><input id="<?php echo $e($id); ?>" name="<?php echo $e($name); ?>" type="text" inputmode="numeric" autocomplete="off" maxlength="25" pattern="[0-9.]*(,[0-9]+)?" placeholder="0" data-money value="<?php echo $e(is_numeric($default) ? number_format((float) $default, 0, ',', '.') : $default); ?>">
                <?php else: $type = in_array($field['type'], ['number','calculated'], true) ? 'number' : (in_array($field['type'], ['date','time'], true) ? $field['type'] : 'text'); ?><input id="<?php echo $e($id); ?>" name="<?php echo $e($name); ?>" type="<?php echo $e($type); ?>" value="<?php echo $e($default); ?>"<?php echo $type === 'number' ? ' min="0" step="any"' : ''; ?><?php echo in_array($name, ['id_ticket','ruta','edad_inmueble'], true) ? ' readonly' : ''; ?>><?php endif; ?>
              </div><?php if ($name === 'pertenece_regimen') echo self::buildingPicker($service, $taskId, $service->draftBuilding($draft), $e); ?><?php if ($name === 'referencia_catastral'): ?><div class="csg-full cpe-cadastral" data-cadastral-warning hidden role="status"></div><?php endif; ?><?php endforeach; ?></div></details>
            <?php endforeach; ?>
            <?php if ($index === 1 && $service->typeData() !== null) echo CommercialPropertyDataView::entryBlock(...$service->typeDataSaved($draft)); ?>
            <?php if ($index === 1 && $service->checks() !== null): ?><section class="cpe-section cpe-checks-summary" data-checks-summary aria-live="polite" hidden><h3>Así se leería publicado</h3><div class="csg-grid" data-checks-summary-body></div></section><?php endif; ?>
            <?php if ($index === 6 && $priceStep) echo self::priceCheck($e, $operation === 'actualizar'); ?>
            <?php if ($index === count($steps) - 1 && $service->checks() !== null): ?><section class="cpe-checks" data-checks-list aria-live="polite" hidden><h3>Datos que no cuadran</h3><p class="csg-help" data-checks-help></p><div data-checks-cards></div></section><?php endif; ?>
            <?php if ($index === 5) echo CommercialPropertyMediaView::embedded($taskId, $isOperation && $taskId === 0 ? ['operacion'=>$operation,'codigo_operacion'=>$code] : []); ?>
          </section>
        <?php endforeach; ?>
        <div class="csg-error" role="alert" data-property-error hidden></div><p class="cpe-save-status" role="status" data-property-save-status></p>
        <footer class="cpe-footer"><div><span class="cpe-kicker">Registro del inmueble</span><strong data-entry-progress>Datos del inmueble</strong><small class="cpe-autosave" data-autosave-status></small></div><div class="cpe-footer-actions"><button type="button" class="csg-secondary" data-entry-prev hidden>Anterior</button><button type="button" class="csg-primary" data-entry-next>Continuar <span class="material-symbols-outlined" aria-hidden="true">arrow_forward</span></button><button type="submit" class="csg-primary" data-property-submit hidden><span class="material-symbols-outlined" aria-hidden="true"><?php echo $operation === 'publicar' ? 'public' : 'check'; ?></span> <span data-property-submit-label><?php echo $e($submit); ?></span></button></div></footer>
      </form><div class="csg-result" role="status" data-property-result hidden></div></div>
    </section></div>
    <?php return (string) ob_get_clean();
  }

  /**
   * Encabezado de editar, actualizar y publicar: el código (como un código adelantado), el consultor/a asignado (solo se
   * muestra: se cambia con Transferir) y, al actualizar, qué se actualizó con su información y evidencia.
   */
  private static function operationBlock(string $operation, int $code, ?CommercialPropertyOperationService $operations, \Closure $e): string
  {
    $current = $operations ? $operations->assignedConsultant($code) : ['id'=>'', 'name'=>''];
    ob_start(); ?>
    <input type="hidden" name="modo_ingreso" value="adelantado"><div data-property-reserved hidden><input type="hidden" name="codigo_adelantado" value="<?php echo $e($code); ?>" data-property-linked-code></div>
    <div class="cpe-mode csg-grid" data-property-operation-block>
      <div><label for="cpe-consultant">Consultor/a asignado</label>
        <input id="cpe-consultant" type="text" value="<?php echo $e($current['name'] ?: ($current['id'] !== '' ? '#' . $current['id'] : 'Sin asignar')); ?>" readonly aria-readonly="true"><p class="csg-help">No se cambia aquí. Para pasar el inmueble a otra persona, usa <b>Transferir</b> en la tarjeta del inmueble.</p>
      </div>
      <?php if ($operation === 'actualizar'): $reasons = $operations ? $operations->updateReasons() : []; ?>
      <div><label for="cpe-update-reason">¿Qué se actualizó? *</label><select id="cpe-update-reason" name="observacion_actualizacion" data-operation-required><option value="">Selecciona una opción</option><?php foreach ($reasons as $reason): ?><option value="<?php echo $e($reason['value']); ?>"><?php echo $e($reason['label']); ?></option><?php endforeach; ?></select></div>
      <div class="csg-full"><label for="cpe-update-notes">Información adicional <span class="csg-help">(opcional)</span></label><textarea id="cpe-update-notes" name="evidencia_texto" rows="2" maxlength="2000" placeholder="Detalle o razón de la actualización"></textarea></div>
      <div class="csg-full"><label class="cpe-file" for="cpe-update-evidence" data-entry-file><span class="material-symbols-outlined" aria-hidden="true">add_photo_alternate</span><span><strong data-entry-file-name>Seleccionar la evidencia</strong><small>Opcional · JPG o PNG · por ejemplo, la conversación con el propietario</small></span><input id="cpe-update-evidence" name="evidencia_imagen" type="file" accept="image/jpeg,image/png"></label></div>
      <?php elseif ($operation === 'publicar'): ?>
      <div class="csg-full cpe-neighborhood" role="note"><span class="material-symbols-outlined" aria-hidden="true">public</span><span>Al publicar, el inmueble queda <b>Público</b> en la página y los portales, la tarea de la captación se cierra (Captado o Recaptado; si estaba arrendado, vendido o no público, solo se publica de nuevo), el aliado PPH suma sus puntos si llegó por el Club y avisamos al propietario y al consultor/a. Necesita la foto de portada. Antes se revisa el <b>valor por m²</b> frente al de su sector (último paso, Revisión de precio): si se sale del rango del mercado, no se publica y pasa a revisión de gerencia.</span></div>
      <?php endif; ?>
    </div>
    <?php return (string) ob_get_clean();
  }

  /**
   * Copropiedad (solo si pertenece a propiedad horizontal): se busca por nombre o NIT o se registra con los datos
   * básicos de la hoja de cierre (CommercialPropertyBuildingService). Se envía como id_copropiedad.
   */
  /** @param list<array{value:string,label:string}> $choices */
  private static function choiceLabel(array $choices, string $value): string
  {
    foreach ($choices as $choice) if ($choice['value'] === $value) return $choice['label'];
    return $value;
  }

  /**
   * Publicar: revisión en vivo del valor por m² frente al mercado (commercial-price-review.js, CommercialPriceReview). Se
   * recalcula al cambiar el precio, el área, el tipo, el barrio o la propiedad horizontal; el servidor la vuelve a hacer al
   * publicar y, si se sale del rango sin autorización, no publica.
   */
  private static function priceCheck(\Closure $e, bool $updating = false): string
  {
    return '<section class="cpe-price-check" data-price-check aria-live="polite"><div class="cpe-price-check-head"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">price_check</span></span><div><h3>Revisión del valor por m²</h3><p>Comparamos el valor por m² del inmueble con el de su sector (mismo tipo de inmueble en el barrio). En propiedad horizontal se usa el área privada. ' . ($updating ? 'Si cambias el precio o el área y la variación pasa del máximo, no se guarda hasta que lo corrijas o lo aprueben.' : 'Si la variación pasa del máximo, el inmueble no se publica y pasa a revisión de gerencia.') . '</p></div></div><div data-price-check-body><p class="csg-help">Escribe el precio y el área para ver la revisión.</p></div></section>';
  }

  private static function buildingPicker(CommercialPropertyEntryService $service, int $taskId, int $selectedId, \Closure $e): string
  {
    $building = $service->buildings()->find($selectedId);
    $input = static fn(string $name, string $label, string $type = 'text', bool $required = true, string $extra = ''): string => '<div><label for="cpe-building-' . $name . '">' . $e($label) . ($required ? ' *' : '') . '</label><input id="cpe-building-' . $name . '" type="' . $type . '" data-building-field="' . $name . '"' . ($required ? ' data-building-required' : '') . $extra . '></div>';
    ob_start(); ?>
    <div class="csg-full" data-building-block hidden>
      <label for="cpe-building-search">Copropiedad (opcional)</label>
      <p class="csg-help">Si la conoces, búscala o regístrala: trae los horarios y zonas sociales. Si no tienes sus datos, sigue sin ella.</p>
      <input type="hidden" name="id_copropiedad" value="<?php echo $e($building['id'] ?? ''); ?>" data-building-id>
      <div class="cpe-owner" data-building-picker data-ticket-pk="<?php echo $e($taskId); ?>">
        <div class="cpe-owner-selected" data-building-selected<?php echo $building ? '' : ' hidden'; ?>>
          <span class="cpe-icon" aria-hidden="true"><span class="material-symbols-outlined">apartment</span></span>
          <div><strong data-building-name><?php echo $e($building['nombre'] ?? ''); ?></strong><span data-building-meta><?php echo $e($building ? implode(' · ', array_filter(['NIT ' . $building['nit'], $building['administrador'], $building['contacto']])) : ''); ?></span></div>
          <button type="button" class="csg-secondary" data-building-change><span class="material-symbols-outlined" aria-hidden="true">swap_horiz</span>Cambiar</button>
        </div>
        <div class="cpe-owner-finder" data-building-finder<?php echo $building ? ' hidden' : ''; ?>>
          <label class="cpe-search"><span class="material-symbols-outlined" aria-hidden="true">search</span><input id="cpe-building-search" type="search" placeholder="Busca la copropiedad por nombre o NIT (mínimo 3 caracteres)" aria-label="Buscar copropiedad" autocomplete="off" data-building-search></label>
          <ul class="cpe-owner-results" data-building-results aria-live="polite"></ul>
          <button type="button" class="csg-secondary" data-building-new><span class="material-symbols-outlined" aria-hidden="true">domain_add</span>Registrar copropiedad nueva</button>
        </div>
        <div class="cpe-owner-new" data-building-form hidden>
          <div class="cpe-owner-new-head"><span class="cpe-icon" aria-hidden="true"><span class="material-symbols-outlined">domain_add</span></span><div><strong>Nueva copropiedad</strong><span>Solo el nombre y el NIT. Queda registrada y seleccionada para este inmueble; el administrador y los demás datos se completan después en Copropiedades.</span></div></div>
          <div class="csg-grid">
            <?php echo $input('copropiedad', 'Nombre de la copropiedad'); ?>
            <?php echo $input('nit', 'NIT', 'text', true, ' inputmode="numeric"'); ?>
          </div>
          <p class="csg-error" role="alert" data-building-error hidden></p>
          <div class="cpe-owner-actions"><button type="button" class="csg-secondary" data-building-cancel>Cancelar</button><button type="button" class="csg-primary" data-building-save><span class="material-symbols-outlined" aria-hidden="true">check</span>Guardar copropiedad</button></div>
        </div>
      </div>
    </div>
    <?php return (string) ob_get_clean();
  }

  /**
   * Barrio: se busca entre los de la ciudad elegida (el select oculto conserva el valor y sus datos: ruta, coordenadas y
   * código postal) o se registra si no existe (CommercialPropertyNeighborhoodService, sin duplicar).
   */
  private static function neighborhoodPicker(int $taskId, \Closure $e): string
  {
    ob_start(); ?>
    <div class="cpe-owner cpe-place" data-barrio-picker data-ticket-pk="<?php echo $e($taskId); ?>">
      <div class="cpe-owner-selected" data-barrio-selected hidden>
        <span class="cpe-icon" aria-hidden="true"><span class="material-symbols-outlined">location_city</span></span>
        <div><strong data-barrio-name></strong><span data-barrio-meta></span></div>
        <button type="button" class="csg-secondary" data-barrio-change><span class="material-symbols-outlined" aria-hidden="true">swap_horiz</span>Cambiar</button>
      </div>
      <div class="cpe-owner-finder" data-barrio-finder>
        <label class="cpe-search"><span class="material-symbols-outlined" aria-hidden="true">search</span><input type="search" placeholder="Busca el barrio en la ciudad elegida" aria-label="Buscar barrio" autocomplete="off" data-barrio-search></label>
        <ul class="cpe-owner-results" data-barrio-results aria-live="polite"></ul>
        <button type="button" class="csg-secondary" data-barrio-new><span class="material-symbols-outlined" aria-hidden="true">add_location_alt</span>Registrar barrio nuevo</button>
      </div>
      <div class="cpe-owner-new" data-barrio-form hidden>
        <div class="cpe-owner-new-head"><span class="cpe-icon" aria-hidden="true"><span class="material-symbols-outlined">add_location_alt</span></span><div><strong>Nuevo barrio</strong><span data-barrio-city-note>Queda en el catálogo de barrios de la ciudad elegida y seleccionado para este inmueble.</span></div></div>
        <div class="csg-grid">
          <div><label for="cpe-barrio-nombre">Nombre del barrio *</label><input id="cpe-barrio-nombre" type="text" maxlength="80" data-barrio-field="barrio"></div>
          <div><label for="cpe-barrio-ruta">Ruta *</label><select id="cpe-barrio-ruta" data-barrio-field="ruta_asignada"><option value="">Selecciona la ruta</option></select><p class="csg-help">Las rutas de los barrios de esta ciudad.</p></div>
          <div class="csg-full"><label for="cpe-barrio-coordenadas">Ubicación del barrio *</label><div class="cpe-coords"><input id="cpe-barrio-coordenadas" type="text" placeholder="Pega el enlace de Google Maps o escribe latitud, longitud" data-barrio-coords><button type="button" class="csg-secondary" data-barrio-locate><span class="material-symbols-outlined" aria-hidden="true">my_location</span>Usar mi ubicación</button></div><p class="csg-help" data-barrio-coords-help>Ejemplo: 10.4236, -75.5478</p></div>
          <div><label for="cpe-barrio-postal">Código postal</label><input id="cpe-barrio-postal" type="text" inputmode="numeric" maxlength="10" data-barrio-field="codigo_postal"></div>
        </div>
        <p class="csg-error" role="alert" data-barrio-error hidden></p>
        <div class="cpe-owner-actions"><button type="button" class="csg-secondary" data-barrio-cancel>Cancelar</button><button type="button" class="csg-primary" data-barrio-save><span class="material-symbols-outlined" aria-hidden="true">check</span>Guardar barrio</button></div>
      </div>
    </div>
    <?php return (string) ob_get_clean();
  }

  /** Guía corta bajo la opción de las tarjetas que no se entienden solas (Tipo de apartamento). */
  private static function choiceHint(string $field, string $label): string
  {
    if ($field !== 'tipo_apartamento') return '';
    $key = str_replace(' ', '', strtr(mb_strtolower(trim($label)), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u']));
    return [
      'duplex' => 'Dos pisos dentro del mismo apartamento, unidos por una escalera interna.',
      'loft' => 'Espacio abierto, casi sin muros, con techo alto; a veces con un mezzanine.',
      'penthouse' => 'En el último piso del edificio, por lo general con terraza privada y vista.',
    ][$key] ?? '';
  }

  /**
   * Llenado inteligente (CommercialPropertyAssistant::fill) al comienzo de Datos, Detalles y Características: se dicta o
   * escribe y la IA llena los campos de todo el formulario; cada recuadro muestra lo que tiene y lo que falta en su
   * pestaña. Ubicación (barrio en el mapa), Título (tiene su propio "Escribir con IA") y Fotos no lo llevan.
   */
  private static function smartBox(int $index, bool $isOperation, \Closure $e): string
  {
    $tabs = [
      0 => ['Dicta qué inmueble es: oferta, tipo y destinación.', 'Ej.: Apartamento en arriendo, destinación vivienda.'],
      1 => ['Dicta los espacios, áreas, valores y condiciones: la IA llena habitaciones, baños, parqueaderos, áreas, precios y lo demás.', 'Ej.: 3 habitaciones, 2 baños y 1 parqueadero, 85 metros, piso 7, estrato 4. Arriendo 2.800.000 más administración 450.000.'],
      3 => ['Di solo lo que tiene el inmueble y la IA lo marca en Interiores, Exteriores, Alrededores o Zonas sociales. No hace falta decir precios ni áreas.', 'Ej.: Piscina, gimnasio, canchas, salón social, zona BBQ, cocina integral, balcón, aire acondicionado, cerca de parques y centros comerciales.'],
    ];
    if (!isset($tabs[$index]) || ($index === 0 && $isOperation)) return '';
    [$intro, $example] = $tabs[$index];
    $id = 'cpe-smart-' . $index;
    return '<section class="ccl-smart cpe-smart" data-entry-smart' . ($index === 3 ? ' data-entry-smart-examples data-entry-smart-scope="caracteristicas"' : '') . ' aria-labelledby="' . $id . '-title"><div class="ccl-smart-head"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">auto_awesome</span></span><div><h3 id="' . $id . '-title">Llenado inteligente</h3><p>' . $e($intro) . ' Lo que ya está lleno no se cambia; si lo que dices es distinto, te avisa. Revisa todo antes de guardar.</p></div></div>'
      . '<div class="cpe-smart-known" data-entry-smart-known><p data-entry-smart-have></p><p data-entry-smart-missing></p></div>'
      . '<label class="ccl-field" for="' . $id . '-text"><span>Cómo es el inmueble</span><textarea id="' . $id . '-text" rows="3" data-entry-smart-text placeholder="' . $e($example) . '"></textarea></label>'
      . '<div class="ccl-smart-actions"><button type="button" class="csg-secondary" data-entry-dictate aria-pressed="false"><span class="material-symbols-outlined" aria-hidden="true">mic</span><span data-entry-dictate-label>Dictar</span></button><button type="button" class="csg-primary" data-entry-smart-fill><span class="material-symbols-outlined" aria-hidden="true">auto_awesome</span>Llenar con IA</button><p class="ccl-hint" data-entry-smart-status role="status" aria-live="polite"></p></div></section>';
  }

  /**
   * Propietario: se busca por nombre o documento (como en el mandato) o se registra con los campos del formulario
   * "Añadir propietario". El select oculto conserva el valor para la validación del formulario.
   */
  private static function ownerPicker(CommercialPropertyEntryService $service, int $taskId, int $selectedId, \Closure $e): string
  {
    $owners = $service->owners(); $owner = $owners->find($selectedId); $options = $owners->options();
    // $default: valor elegido de entrada (Colombia, Bolívar y Cartagena, que van de primeros en su lista).
    $select = static function (string $name, string $label, array $items, string $default = '') use ($e): string {
      $html = '<div><label for="cpe-owner-' . $name . '">' . $e($label) . ' *</label><select id="cpe-owner-' . $name . '" data-owner-field="' . $name . '" data-owner-required data-default="' . $e($default) . '"><option value="">Selecciona una opción</option>';
      foreach ($items as $item) {
        $html .= '<option value="' . $e($item['value']) . '"' . ($default !== '' && $item['value'] === $default ? ' selected' : '');
        foreach (['pais','departamento'] as $extra) if (isset($item[$extra])) $html .= ' data-' . $extra . '="' . $e($item[$extra]) . '"';
        $html .= '>' . $e($item['label']) . '</option>';
      }
      return $html . '</select></div>';
    };
    $first = static function (array $items, string $start): string {
      $label = strtr(mb_strtolower(trim((string) ($items[0]['label'] ?? ''))), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u']);
      return str_starts_with($label, $start) ? (string) $items[0]['value'] : '';
    };
    $input = static fn(string $name, string $label, string $type = 'text', bool $required = true, string $extra = ''): string => '<div><label for="cpe-owner-' . $name . '">' . $e($label) . ($required ? ' *' : '') . '</label><input id="cpe-owner-' . $name . '" type="' . $type . '" data-owner-field="' . $name . '"' . ($required ? ' data-owner-required' : '') . $extra . '></div>';
    ob_start(); ?>
    <select id="cpe-id_propietario" name="id_propietario" class="cpe-native-choice cpe-owner-native" tabindex="-1" aria-label="Propietario"><option value="">Sin propietario</option><?php if ($owner): ?><option value="<?php echo $e($owner['id']); ?>" selected><?php echo $e($owner['label']); ?></option><?php endif; ?></select>
    <div class="cpe-owner" data-owner-picker data-ticket-pk="<?php echo $e($taskId); ?>">
      <div class="cpe-owner-selected" data-owner-selected<?php echo $owner ? '' : ' hidden'; ?>>
        <span class="cpe-icon" aria-hidden="true"><span class="material-symbols-outlined">person</span></span>
        <div><strong data-owner-name><?php echo $e($owner['nombre'] ?? ''); ?></strong><span data-owner-meta><?php echo $e($owner ? implode(' · ', array_filter([$owner['documento'], $owner['celular'], $owner['correo']])) : ''); ?></span></div>
        <button type="button" class="csg-secondary" data-owner-change><span class="material-symbols-outlined" aria-hidden="true">swap_horiz</span>Cambiar</button>
      </div>
      <div class="cpe-owner-finder" data-owner-finder<?php echo $owner ? ' hidden' : ''; ?>>
        <label class="cpe-search"><span class="material-symbols-outlined" aria-hidden="true">person_search</span><input type="search" placeholder="Busca por nombre o documento (mínimo 3 caracteres)" aria-label="Buscar propietario" autocomplete="off" data-owner-search></label>
        <ul class="cpe-owner-results" data-owner-results aria-live="polite"></ul>
        <button type="button" class="csg-secondary" data-owner-new><span class="material-symbols-outlined" aria-hidden="true">person_add</span>Registrar propietario nuevo</button>
      </div>
      <div class="cpe-owner-new" data-owner-form hidden>
        <div class="cpe-owner-new-head"><span class="cpe-icon" aria-hidden="true"><span class="material-symbols-outlined">person_add</span></span><div><strong>Nuevo propietario</strong><span>Queda registrado en Propietarios y seleccionado para este inmueble.</span></div></div>
        <div class="csg-grid">
          <?php echo $select('tipo_persona', 'Tipo de persona', $options['tipo_persona']); ?>
          <?php echo $input('nombre', 'Nombre completo'); ?>
          <?php echo $select('tipo_documento', 'Tipo de documento', $options['tipo_documento']); ?>
          <div><label for="cpe-owner-documento">Documento *</label><input id="cpe-owner-documento" type="text" inputmode="numeric" data-owner-field="documento" data-owner-required><p class="csg-help">Sin puntos ni espacios.</p></div>
          <?php echo $input('expedicion', 'Lugar de expedición'); ?>
          <?php echo $select('sexo', 'Sexo', $options['sexo']); ?>
          <div class="csg-full" data-owner-legal hidden><div class="csg-grid"><?php echo $input('representante_legal', 'Representante legal'); ?><?php echo $input('documento_legal', 'Documento del representante legal'); ?></div></div>
          <?php echo $select('indicativo', 'País', $options['indicativo'], $first($options['indicativo'], 'colombia')); ?>
          <?php echo $input('celular', 'Celular', 'tel', true, ' inputmode="numeric"'); ?>
          <?php echo $input('correo', 'Correo', 'email'); ?>
          <?php echo $input('direccion', 'Dirección'); ?>
          <?php echo $select('departamento', 'Departamento', $options['departamento'], $first($options['departamento'], 'bolivar')); ?>
          <?php echo $select('ciudad', 'Ciudad', $options['ciudad'], $first($options['ciudad'], 'cartagena')); ?>
          <?php echo $input('cumpleanos', 'Cumpleaños', 'date', false, ' max="' . date('Y-m-d') . '"'); ?>
        </div>
        <p class="csg-error" role="alert" data-owner-error hidden></p>
        <div class="cpe-owner-actions"><button type="button" class="csg-secondary" data-owner-cancel>Cancelar</button><button type="button" class="csg-primary" data-owner-save><span class="material-symbols-outlined" aria-hidden="true">check</span>Guardar propietario</button></div>
      </div>
    </div>
    <?php return (string) ob_get_clean();
  }
}
