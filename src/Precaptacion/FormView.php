<?php

declare(strict_types=1);

namespace SCM\Precaptacion;

final class FormView
{
  /**
   * Añadir precaptación es su propia página (como Añadir aviso): el formulario va en una tarjeta, no en un popup sobre el
   * listado. Con $mode 'list' solo quedan los avisos de confirmación que usan los listados.
   * @param array{mias?:string} $links Enlace a Mis precaptaciones para el aviso de guardado (si el cargo puede abrirla).
   */
  public static function render(Repository $repository, string $mode = 'page', array $links = []): string
  {
    if ($mode === 'list') {
      return self::notice();
    }
    $config = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/precaptacion-form.json'), true);
    $options = $repository->options();
    $userCountry = (string) get_user_meta(get_current_user_id(), 'pais-user', true);
    $userCity = (string) get_user_meta(get_current_user_id(), 'ciudad-user', true);
    // Mismo diseño que Añadir aviso (CommercialSignView): secciones numeradas apiladas en una tarjeta centrada, grilla
    // compacta de dos columnas, opciones cortas como burbujas y selección múltiple con burbujas (scm-multiselect.js).
    $sections = [
      ['title'=>'Inmueble','help'=>'Origen y características de la oportunidad.','fields'=>['origen','id_pph','tipo_inmueble','categoria']],
      ['title'=>'Ubicación','help'=>'Identifica dónde se encuentra el inmueble.','fields'=>['barrio','direccion','punto_referencia']],
      ['title'=>'Contacto','help'=>'Datos del contacto y quién promociona el inmueble.','fields'=>['tipo_contacto','contacto','indicativo','celular','telefono','promocionado_por','competencia']],
      ['title'=>'Evidencias','help'=>'Adjunta las fotografías del inmueble y agrega lo que debas recordar al llamar.','fields'=>['fotos','observaciones']],
    ];
    $fields = array_column(array_filter($config['fields'], static fn(array $field): bool => $field['type'] !== 'hidden-field'), null, 'name');
    $catalogs = Module::policy()->canAct('precaptacion_catalogos');
    ob_start();
    ?>
    <?php if (Module::policy()->canAct('precaptacion_crear')): ?>
    <section id="precap-create" class="csg precap-create-page" aria-labelledby="precap-create-title">
      <div class="precap-success" data-precap-success role="status" hidden>
        <span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">task_alt</span></span>
        <div>
          <h2 tabindex="-1" data-precap-success-title>Precaptación registrada</h2>
          <p data-precap-success-text>Quedó a tu cargo para llamar al contacto y registrar el resultado.</p>
          <div class="precap-success-actions">
            <?php if (($links['mias'] ?? '') !== ''): ?><a class="csg-primary" href="<?php echo esc_url($links['mias']); ?>" target="_top" data-precap-success-mine><span class="material-symbols-outlined" aria-hidden="true">add_home_work</span>Ver mis precaptaciones</a><?php endif; ?>
            <button type="button" class="csg-secondary" data-precap-again><span class="material-symbols-outlined" aria-hidden="true">add</span>Registrar otra precaptación</button>
          </div>
        </div>
      </div>
      <form id="precap-create-form" class="precap-create-form" enctype="multipart/form-data" novalidate>
        <?php foreach ($sections as $index => $section): ?>
        <fieldset class="csg-section" data-precap-section="<?php echo $index; ?>">
          <legend><span><?php echo $index + 1; ?></span> <?php echo esc_html($section['title']); ?></legend>
          <p class="csg-help"><?php echo esc_html($section['help']); ?></p>
          <div class="csg-grid">
            <?php foreach ($section['fields'] as $name): ?>
              <?php if (isset($fields[$name])) echo self::field($fields[$name], $options, $catalogs); ?>
            <?php endforeach; ?>
          </div>
        </fieldset>
        <?php endforeach; ?>
        <p class="precap-form-message" data-precap-message role="status" aria-live="polite"></p>
        <div class="csg-footer"><p>Los campos con * son obligatorios.</p><button type="submit" class="csg-primary"><span class="material-symbols-outlined" aria-hidden="true">save</span>Guardar precaptación</button></div>
      </form>
    </section>
    <?php endif; ?>
    <?php echo self::notice(); ?>
    <?php if ($catalogs): ?>
      <?php foreach (['barrio'=>'Barrio'] as $kind => $label): ?>
      <dialog id="precap-add-<?php echo $kind; ?>" aria-labelledby="precap-add-<?php echo $kind; ?>-title">
        <form data-precap-catalog="<?php echo $kind; ?>">
          <header><h2 id="precap-add-<?php echo $kind; ?>-title">Añadir <?php echo mb_strtolower($label); ?></h2><button type="button" data-precap-close aria-label="Cerrar">×</button></header>
          <p>Si ya existe, se seleccionará el registro existente.</p>
          <label><?php echo $label; ?> *<input name="<?php echo $kind; ?>" maxlength="180" required<?php echo $kind === 'barrio' ? ' data-precap-catalog-check' : ''; ?>></label>
          <?php if ($kind === 'barrio'): ?>
            <div class="precap-fields">
              <label class="precap-location-field">País *
                <span class="precap-location-control" data-precap-location-control="pais">
                  <select name="pais" required data-precap-location-select data-precap-catalog-check>
                    <option value="">Selecciona un país</option>
                    <?php
                    $countryFound = $userCountry === '';
                    foreach ($options['pais'] as $option):
                      $countryFound = $countryFound || $option['value'] === $userCountry;
                    ?>
                      <option value="<?php echo esc_attr($option['value']); ?>"<?php echo $option['value'] === $userCountry ? ' selected' : ''; ?>><?php echo esc_html($option['label']); ?></option>
                    <?php endforeach; ?>
                    <?php if (!$countryFound): ?><option value="<?php echo esc_attr($userCountry); ?>" selected><?php echo esc_html($userCountry); ?></option><?php endif; ?>
                  </select>
                  <input name="pais" maxlength="120" placeholder="Nuevo país" disabled hidden data-precap-location-input data-precap-catalog-check>
                  <button type="button" class="precap-inline-add" data-precap-location-add="pais" aria-expanded="false">Agregar país</button>
                </span>
              </label>
              <label class="precap-location-field">Ciudad *
                <span class="precap-location-control" data-precap-location-control="ciudad">
                  <select name="ciudad" required data-precap-location-select data-precap-city-select data-precap-catalog-check>
                    <option value="">Selecciona una ciudad</option>
                    <?php
                    $cityFound = $userCity === '';
                    foreach ($options['ciudad'] as $option):
                      $cityFound = $cityFound || ($option['value'] === $userCity && ($option['country'] ?? '') === $userCountry);
                    ?>
                      <option value="<?php echo esc_attr($option['value']); ?>" data-country="<?php echo esc_attr((string) ($option['country'] ?? '')); ?>"<?php echo $option['value'] === $userCity && ($option['country'] ?? '') === $userCountry ? ' selected' : ''; ?>><?php echo esc_html($option['label']); ?></option>
                    <?php endforeach; ?>
                    <?php if (!$cityFound): ?><option value="<?php echo esc_attr($userCity); ?>" data-country="<?php echo esc_attr($userCountry); ?>" selected><?php echo esc_html($userCity); ?></option><?php endif; ?>
                  </select>
                  <input name="ciudad" maxlength="120" placeholder="Nueva ciudad" disabled hidden data-precap-location-input data-precap-catalog-check>
                  <button type="button" class="precap-inline-add" data-precap-location-add="ciudad" aria-expanded="false">Agregar ciudad</button>
                </span>
              </label>
              <label>Latitud *<input name="latitud" type="number" step="any" min="-90" max="90" required></label>
              <label>Longitud *<input name="longitud" type="number" step="any" min="-180" max="180" required></label>
              <label>Código postal *<input name="codigo_postal" inputmode="numeric" pattern="[0-9]{4,10}" required></label>
            </div>
            <small data-precap-catalog-status="barrio" aria-live="polite"></small>
          <?php endif; ?>
          <p data-precap-message role="status" aria-live="polite"></p>
          <footer><button type="button" class="precap-secondary" data-precap-close>Cancelar</button><button type="submit">Guardar y seleccionar</button></footer>
        </form>
      </dialog>
      <?php endforeach; ?>
    <?php endif; ?>
    <?php
    return (string) ob_get_clean();
  }

  /**
   * Un campo del formulario con el diseño de Añadir aviso. Las listas cortas de una sola opción van como burbujas
   * (radios); las largas, con el buscador de precaptación; las múltiples, con burbujas de scm-multiselect.js, y en
   * Competencia se puede escribir una inmobiliaria nueva (como en el aviso: se crea en el catálogo al guardar).
   * @param array<string,mixed> $field
   * @param array<string,list<array<string,string>>> $options
   */
  private static function field(array $field, array $options, bool $catalogs): string
  {
    $name = (string) $field['name'];
    $required = !empty($field['required']);
    $multiple = !empty($field['multiple']);
    $label = match ($name) { 'fotos' => 'Fotografías del inmueble', 'indicativo' => 'País / indicativo', default => (string) ($field['label'] ?? $name) } . ($required ? ' *' : '');
    $choices = $options[$name] ?? [];
    $chips = $field['type'] === 'select-field' && !$multiple && !in_array($name, ['barrio','id_pph','indicativo'], true) && $choices !== [] && count($choices) <= 6;
    $full = in_array($name, ['punto_referencia','fotos','observaciones','competencia'], true) || ($chips && count($choices) > 3);
    $attributes = ' class="precap-field' . ($full ? ' csg-full' : '') . '"' . (in_array($name, ['id_pph','competencia'], true) ? ' data-precap-conditional="' . esc_attr($name) . '" hidden' : '');
    $id = 'precap-' . $name;
    ob_start(); ?>
    <div<?php echo $attributes; ?>>
      <?php if ($chips): ?>
        <span class="precap-group-label" id="precap-label-<?php echo esc_attr($name); ?>"><?php echo esc_html($label); ?></span>
        <div class="precap-chips" role="radiogroup" aria-labelledby="precap-label-<?php echo esc_attr($name); ?>">
          <?php foreach ($choices as $index => $option): ?>
            <label class="precap-chip"><input type="radio" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($option['value']); ?>"<?php echo $index === 0 ? ' id="' . esc_attr($id) . '"' : ''; ?><?php echo $required ? ' required' : ''; ?>><span><?php echo esc_html($option['label']); ?></span></label>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <label id="precap-label-<?php echo esc_attr($name); ?>" for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label>
      <?php endif; ?>
      <?php if ($chips): ?>
      <?php elseif ($field['type'] === 'media-field'): ?>
        <input id="precap-fotos" name="fotos[]" type="file" accept="image/jpeg,image/png,image/gif,image/webp,image/bmp,image/heic,image/heif,image/tiff" multiple required aria-describedby="precap-fotos-help">
        <p id="precap-fotos-help" class="csg-help">Una o dos fotografías, hasta 30 MB por archivo. Se comprimen automáticamente antes de subir; también puedes pegar una captura con Ctrl + V.</p>
        <div class="csg-previews" data-precap-photo-preview></div>
      <?php elseif ($field['type'] === 'textarea-field'): ?>
        <textarea id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" rows="3" placeholder="Detalles útiles para la llamada"></textarea>
      <?php elseif ($name === 'barrio'): ?>
        <select id="precap-barrio" name="barrio" data-precap-picker<?php echo $catalogs ? ' data-precap-add-dialog="precap-add-barrio"' : ''; ?>><option value="">Selecciona un barrio</option><?php foreach ($choices as $option): ?><option value="<?php echo esc_attr($option['value']); ?>"><?php echo esc_html($option['label']); ?></option><?php endforeach; ?></select>
        <?php if ($catalogs): ?><button type="button" class="csg-secondary precap-add" data-precap-open="precap-add-barrio"><span class="material-symbols-outlined" aria-hidden="true">add_location</span>Añadir barrio</button><?php endif; ?>
      <?php elseif ($field['type'] === 'select-field' && ($choices !== [] || in_array($name, ['competencia','id_pph'], true))): ?>
        <select<?php echo $multiple ? '' : ' data-precap-picker'; ?> id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name . ($multiple ? '[]' : '')); ?>"<?php echo $multiple ? ' multiple size="4"' : ''; ?><?php echo $name === 'competencia' ? ' data-allow-create' : ''; ?><?php echo $required ? ' required' : ''; ?>>
          <?php if (!$multiple): ?><option value="">Selecciona una opción</option><?php endif; ?>
          <?php foreach ($choices as $option): ?><option value="<?php echo esc_attr($option['value']); ?>"><?php echo esc_html($option['label']); ?></option><?php endforeach; ?>
        </select>
        <?php if ($name === 'indicativo'): ?><p class="csg-help">Este es el indicativo para mensajes por SMS o WS.</p><?php endif; ?>
        <?php if ($name === 'promocionado_por'): ?><p class="csg-help">Puedes seleccionar varias opciones.</p><?php endif; ?>
        <?php if ($name === 'competencia'): ?><p class="csg-help">Si no está en la lista, escríbela y elige «Agregar».</p><?php endif; ?>
      <?php else: ?>
        <input id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" type="<?php echo in_array($name, ['telefono','celular'], true) ? 'tel' : 'text'; ?>"<?php echo $name === 'celular' ? ' inputmode="numeric" pattern="[0-9]{7,15}" placeholder="Ej. 3001234567"' : ''; ?><?php echo $name === 'direccion' ? ' placeholder="Ej. Calle 10 # 20-30"' : ''; ?><?php echo $name === 'punto_referencia' ? ' placeholder="Describe cómo identificar el inmueble"' : ''; ?><?php echo $required ? ' required' : ''; ?>>
      <?php endif; ?>
      <?php if ($name === 'tipo_contacto'): ?><input class="precap-other-contact" id="precap-tipo_contacto_otro" name="tipo_contacto_otro" type="text" maxlength="80" placeholder="Escribe el tipo de contacto" aria-label="Otro tipo de contacto" data-precap-contact-other hidden disabled><?php endif; ?>
    </div>
    <?php
    return (string) ob_get_clean();
  }

  /** Aviso de confirmación propio (PrecapUI): lo usan el formulario y los listados en lugar de los del navegador. */
  private static function notice(): string
  {
    return '<dialog id="precap-notice" class="rounded-3xl border border-brand-border bg-white shadow-modal" aria-labelledby="precap-notice-title"><form method="dialog"><header><h2 id="precap-notice-title"></h2><button value="cancel" aria-label="Cerrar">×</button></header><p data-precap-notice-text></p><footer><button class="precap-secondary" value="cancel" data-precap-notice-cancel>Cancelar</button><button value="confirm" data-precap-notice-confirm>Continuar</button></footer></form></dialog>';
  }
}
