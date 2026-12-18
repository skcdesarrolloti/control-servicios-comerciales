<?php

declare(strict_types=1);

namespace SCM\Views\Promotion;

/**
 * Promoción › Videos de inmuebles y Promoción › Banner y revista: lo que el equipo de Promoción cambia cada mes. Antes
 * vivían en Configuración (solo administradores); van aquí para que los edite quien tenga videos_editar o
 * banner_editar. Se guardan con commercial_settings_save (CommercialSettingsService::PROMOTION_SECTIONS) y las imágenes
 * se suben al elegirlas (commercial_settings_video_closing y commercial_settings_banner); el JS está en
 * commercial-promotion.js (data-promo-settings).
 */
final class PromotionSettingsView
{
  /** @param array<string,mixed> $data CommercialSettingsService::promotionSection('video') */
  public static function video(array $data, bool $canEdit): string
  {
    $e = [PromotionUi::class, 'e'];
    $cover = (array) ($data['portada'] ?? []);
    $types = (array) ($data['types'] ?? []);
    $byType = (array) ($data['tipos'] ?? []);
    $html = PromotionUi::hero('movie', 'Videos de inmuebles', 'El diseño del video que crean los consultores desde las fotos o el video del inmueble: la portada y la imagen de cierre. Cámbialo cuando renueven la imagen del mes; aplica a los videos nuevos.')
      . '<div class="cpr-live" data-cpr-live role="status" aria-live="polite"></div>';
    $html .= '<form class="space-y-4" data-promo-settings="video">'
      . '<section class="cpr-card space-y-3"><div class="cpr-card__head"><h2>Portada</h2></div>'
      . '<p class="cpr-help">La foto de portada del inmueble va de fondo, aclarada; encima, el marco y el tipo de inmueble con la franja del negocio, el barrio y el código.</p>'
      . self::slot('marco', 'Marco de la portada', 'Sin marco se usan el logo y las esquinas de la marca. Sube un PNG transparente de 1080 × 1920 px con el logo y los adornos del mes.', (string) ($cover['marco'] ?? ''), $canEdit, 'image/png', 'commercial_settings_video_closing', 'closing_image')
      . '<div class="grid grid-cols-1 sm:grid-cols-3 gap-3">'
      . self::color('color_tipo', 'Tipo de inmueble', (string) ($cover['color_tipo'] ?? '#0b2a5b'), $canEdit)
      . self::color('color_franja', 'Franja del negocio', (string) ($cover['color_franja'] ?? '#f47c20'), $canEdit)
      . self::color('color_texto_franja', 'Texto de la franja', (string) ($cover['color_texto_franja'] ?? '#ffffff'), $canEdit) . '</div>'
      . '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">'
      . self::range('aclarado', 'Aclarado de la foto', (int) ($cover['aclarado'] ?? 72), 0, 95, 'Más alto, más blanca se ve la foto detrás del texto.', $canEdit)
      . self::range('altura', 'Altura del texto', (int) ($cover['altura'] ?? 50), 35, 65, '50 % lo deja en el centro; menos lo sube y más lo baja.', $canEdit) . '</div></section>'
      . '<section class="cpr-card space-y-3"><div class="cpr-card__head"><h2>Cierre</h2></div>'
      . '<p class="cpr-help">Última escena del video: imagen vertical de 1080 × 1920 px (JPG o PNG). Sin imagen, cierra con una tarjeta con el celular comercial de la empresa.</p>'
      . self::slot('general', 'Cierre general', 'Se usa en todos los tipos que no tengan una imagen propia.', (string) ($data['general'] ?? ''), $canEdit, 'image/jpeg,image/png', 'commercial_settings_video_closing', 'closing_image');
    if ($types !== []) {
      $html .= '<details class="rounded-2xl border border-surface-container"><summary class="px-3 py-2 text-sm font-semibold text-on-surface cursor-pointer">Cierre por tipo de inmueble <span class="text-secondary font-normal">(opcional · ' . count($byType) . ' configurado' . (count($byType) === 1 ? '' : 's') . ')</span></summary><div class="grid grid-cols-1 sm:grid-cols-2 gap-2 p-3">';
      foreach ($types as $type) {
        $html .= self::slot((string) $type['id'], (string) $type['name'], 'Usa el cierre general.', (string) ($byType[(string) $type['id']] ?? ''), $canEdit, 'image/jpeg,image/png', 'commercial_settings_video_closing', 'closing_image');
      }
      $html .= '</div></details>';
    }
    $html .= '</section>' . self::footer($canEdit) . '</form>';
    return $html;
  }

  /** @param array{banner:string,link_revista:string,acta_hasta_pronto?:string} $data */
  public static function banner(array $data, bool $canEdit): string
  {
    $e = [PromotionUi::class, 'e'];
    $disabled = $canEdit ? '' : ' disabled';
    return PromotionUi::hero('newspaper', 'Banner y revista', 'La imagen superior de los correos y el enlace de la revista que se comparte en ellos. Si subes una imagen nueva, se reduce para que el correo no pese.')
      . '<div class="cpr-live" data-cpr-live role="status" aria-live="polite"></div>'
      . '<form class="space-y-4" data-promo-settings="banner_revista">'
      . '<section class="cpr-card space-y-3"><div class="cpr-card__head"><h2>Imagen del banner</h2></div>'
      . '<div data-promo-slot="banner" data-promo-endpoint="commercial_settings_banner" data-promo-field="banner_image">'
      . '<img class="w-full max-h-48 object-contain rounded-xl border border-surface-container' . ($data['banner'] !== '' ? '' : ' hidden') . '" src="' . $e($data['banner']) . '" alt="Banner actual" data-promo-preview>'
      . ($canEdit ? '<label class="cpr-field mt-2"><span>Subir imagen nueva</span><input type="file" accept="image/jpeg,image/png,image/webp" data-promo-file></label>' : '')
      . '<p class="cpr-help" data-promo-hint></p>'
      . '<label class="cpr-field"><span>Dirección de la imagen</span><input name="banner_url" value="' . $e($data['banner']) . '" placeholder="https://..." data-promo-url' . $disabled . '></label></div></section>'
      . '<section class="cpr-card space-y-3"><div class="cpr-card__head"><h2>Link de la revista</h2></div><p class="cpr-help">Edición de la revista que se enlaza desde los correos.</p>'
      . '<label class="cpr-field"><span>Enlace</span><input name="link_revista" value="' . $e($data['link_revista']) . '" placeholder="https://..."' . $disabled . '></label></section>'
      . '<section class="cpr-card space-y-3"><div class="cpr-card__head"><h2>Acta de hasta pronto</h2></div><p class="cpr-help">Imagen de despedida que se envía al arrendatario y al propietario cuando se recibe el inmueble (acta de recibo del panel inmobiliario).</p>'
      . self::slot('acta_hasta_pronto', 'Imagen del acta de hasta pronto', 'Sin imagen: los correos de recibo salen sin ella.', (string) ($data['acta_hasta_pronto'] ?? ''), $canEdit, 'image/jpeg,image/png,image/webp', 'commercial_settings_hasta_pronto', 'hasta_pronto_image') . '</section>'
      . self::footer($canEdit) . '</form>';
  }

  private static function footer(bool $canEdit): string
  {
    return $canEdit
      ? '<div class="cpr-card flex flex-wrap items-center justify-between gap-3"><p class="cpr-help">Las imágenes se suben al elegirlas; quedan en uso al pulsar Guardar.</p><div class="flex items-center gap-3"><p class="cpr-alert is-error" data-promo-error hidden></p><button type="submit" class="cpr-primary">Guardar</button></div></div>'
      : '<p class="cpr-note">Solo puedes ver este diseño. Para cambiarlo pide el permiso en Permisos del panel.</p>';
  }

  private static function slot(string $key, string $label, string $hint, string $url, bool $canEdit, string $accept, string $endpoint, string $field): string
  {
    $e = [PromotionUi::class, 'e'];
    return '<div class="flex gap-3 items-center p-3 rounded-2xl border border-surface-container bg-surface-container-lowest" data-promo-slot="' . $e($key) . '" data-promo-endpoint="' . $e($endpoint) . '" data-promo-field="' . $e($field) . '">'
      . '<div class="w-[54px] h-[96px] shrink-0 rounded-xl overflow-hidden bg-surface-container-low border border-outline-variant/40 grid place-items-center">'
      . '<img class="w-full h-full object-cover' . ($url !== '' ? '' : ' hidden') . '" src="' . $e($url) . '" alt="" data-promo-preview><span class="material-symbols-outlined text-secondary' . ($url !== '' ? ' hidden' : '') . '" data-promo-empty>image</span></div>'
      . '<div class="flex-1 min-w-0"><p class="text-sm font-semibold text-on-surface">' . $e($label) . '</p><p class="text-[11px] text-secondary mb-2" data-promo-hint>' . $e($url !== '' ? 'Imagen configurada.' : $hint) . '</p>'
      . ($canEdit ? '<div class="flex flex-wrap gap-2"><label class="px-3 py-1.5 rounded-lg bg-surface-container text-xs font-semibold text-on-surface cursor-pointer hover:bg-surface-container-high">Subir imagen<input class="sr-only" type="file" accept="' . $e($accept) . '" data-promo-file></label>'
        . '<button type="button" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-secondary hover:text-on-surface' . ($url !== '' ? '' : ' hidden') . '" data-promo-remove>Quitar</button></div>' : '')
      . '<input type="hidden" value="' . $e($url) . '" data-promo-url></div></div>';
  }

  private static function color(string $name, string $label, string $value, bool $canEdit): string
  {
    $e = [PromotionUi::class, 'e'];
    return '<label class="flex items-center gap-2 text-xs font-semibold text-on-surface"><input type="color" class="w-10 h-9 rounded-lg border border-outline-variant/40 bg-surface-container-low cursor-pointer" name="' . $e($name) . '" value="' . $e($value) . '"' . ($canEdit ? '' : ' disabled') . '>' . $e($label) . '</label>';
  }

  private static function range(string $name, string $label, int $value, int $min, int $max, string $hint, bool $canEdit): string
  {
    $e = [PromotionUi::class, 'e'];
    return '<label class="block text-xs font-semibold text-on-surface">' . $e($label) . ' · <span data-range-value="' . $e($name) . '">' . $value . ' %</span>'
      . '<input type="range" class="w-full accent-primary" name="' . $e($name) . '" min="' . $min . '" max="' . $max . '" value="' . $value . '" data-promo-range' . ($canEdit ? '' : ' disabled') . '>'
      . '<span class="block text-[11px] font-normal text-secondary">' . $e($hint) . '</span></label>';
  }
}
