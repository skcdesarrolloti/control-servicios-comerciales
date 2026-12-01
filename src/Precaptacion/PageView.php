<?php

declare(strict_types=1);

namespace SCM\Precaptacion;

use SCM\Commercial\CommercialAccessPolicy;

/**
 * Páginas de Precaptación, como las de Avisos en fachada: Añadir precaptación (solo el formulario), Precaptaciones
 * (el listado del equipo) y Mis precaptaciones (solo las de la persona). Son las subpestañas de
 * CommercialAccessPolicy::SUBVIEWS['precaptacion'] y se muestran en public/precaptaciones.php?vista=…
 */
final class PageView
{
  public const VIEW = 'precaptacion';

  /**
   * Subpestaña que se abre: la pedida en ?vista= (o ?subtab=) si el cargo puede, o la que le corresponde.
   * @param array<string,mixed> $input
   * @throws \RuntimeException si el cargo no puede abrir la subpestaña pedida.
   */
  public static function resolve(CommercialAccessPolicy $policy, array $input): string
  {
    $input['subtab'] = (string) ($input['vista'] ?? $input['subtab'] ?? '');
    return (string) $policy->resolveNavigation(self::VIEW, $input)['subtab'];
  }

  /** Dirección de la subpestaña dentro del panel. */
  public static function url(string $vista): string
  {
    return rtrim((string) SCM_BASE_URL, '/') . '/index.php?' . http_build_query(['tab' => self::VIEW, 'subtab' => $vista]);
  }

  /** @param array<string,mixed> $input Filtros de la dirección (precaptaciones_*), que llegan desde Inicio. */
  public static function render(string $vista, Repository $repository, array $input = []): string
  {
    $policy = Module::policy();
    if ($vista === 'registrar') {
      return '<div class="precap-page precap-form-page" data-precap-view="registrar">' . self::formPage($policy, $repository) . '</div>';
    }
    // Precaptaciones del equipo solo para quien ve todo el equipo; si no, el listado son las suyas.
    $team = $vista === 'listado' && $policy->canSeeAll(self::VIEW);
    $canRegister = $policy->canSubview(self::VIEW, 'registrar') && $policy->canAct('precaptacion_crear');
    return '<div class="precap-page" data-precap-view="' . ($team ? 'listado' : 'mias') . '">'
      . FormView::render($repository, 'list')
      . LegacyPanel::render_shortcode([
        'modo' => $team ? 'control' : 'mis',
        'url_formulario' => $canRegister ? self::url('registrar') : '',
        'filtros' => $input,
      ])
      . '</div>';
  }

  private static function formPage(CommercialAccessPolicy $policy, Repository $repository): string
  {
    $canCreate = $policy->canAct('precaptacion_crear');
    $mine = $policy->canSubview(self::VIEW, 'mias') ? self::url('mias') : '';
    $count = $mine !== '' ? LegacyPanel::mine_count() : 0;
    ob_start(); ?>
    <header class="precap-head flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs">
      <div class="precap-head-copy flex items-start gap-4">
        <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">add_location_alt</span></div>
        <div>
          <div class="flex items-center gap-2.5 flex-wrap">
            <h1 id="precap-create-title" class="text-xl sm:text-2xl font-bold text-on-surface">Añadir precaptación</h1>
            <?php if ($mine !== ''): ?><span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface" data-precap-mine-count><?php echo esc_html(number_format($count) . ' a tu cargo'); ?></span><?php endif; ?>
          </div>
          <p class="text-sm text-secondary mt-1 max-w-3xl">Registra una oportunidad de captación encontrada en campo: el inmueble, su ubicación, el contacto y las fotografías. Queda a tu cargo para llamar y registrar el resultado.</p>
        </div>
      </div>
      <?php if ($mine !== ''): ?>
      <a href="<?php echo esc_url($mine); ?>" target="_top" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold self-start lg:self-center shrink-0"><span class="material-symbols-outlined text-[17px]" aria-hidden="true">add_home_work</span>Mis precaptaciones</a>
      <?php endif; ?>
    </header>
    <?php if ($canCreate): ?>
      <?php echo FormView::render($repository, 'page', ['mias' => $mine]); ?>
    <?php else: ?>
      <div class="precap-empty-card bg-surface-container-lowest p-6 rounded-3xl border border-surface-container"><span class="material-symbols-outlined" aria-hidden="true">lock</span><strong>Tu cargo no puede registrar precaptaciones.</strong><p>Pide en Permisos la acción «Registrar precaptaciones».</p></div>
    <?php endif; ?>
    <?php
    return (string) ob_get_clean();
  }
}
