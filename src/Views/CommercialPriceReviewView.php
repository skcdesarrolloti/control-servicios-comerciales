<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\MarketSamples\SampleRules;
use SCM\Commercial\PriceReview\CommercialPriceReview;
use SCM\Commercial\PriceReview\PriceExceptions;
use SCM\Commercial\PriceReview\PriceReviewRepository;

/**
 * Inmuebles › Precios atípicos por m²: los inmuebles que no se publicaron porque su valor por m² se sale del rango del
 * mercado (CommercialPriceReview). Cada revisión muestra el inmueble, su valor por m² frente al promedio, las muestras con
 * que se comparó y lo que ha pasado; gerencia (inmueble_precio_atipico) la autoriza, la envía a actualizar o cita al
 * consultor/a. La mediana, el rango y las muestras solo los ve gerencia; el consultor/a y quien publicó ven el valor
 * por m² del inmueble, el de su sector y la variación. Estilo de Inmuebles.
 */
final class CommercialPriceReviewView
{
  private const INPUT = 'w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all';
  private const BUTTON = 'inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-surface-container-low text-on-surface hover:bg-surface-container border border-outline-variant/40 text-xs font-semibold transition-all cursor-pointer whitespace-nowrap';
  private const PRIMARY = 'inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-primary text-white hover:bg-primary/90 text-xs font-semibold transition-all cursor-pointer whitespace-nowrap';

  /**
   * @param array{rows:list<array<string,mixed>>,counts:array<string,int>,estado:string,selected:int,reglas?:bool} $listing
   * @param array<string,mixed> $filters
   */
  public static function render(array $listing, array $filters, ?CommercialAccessPolicy $policy, string $baseUrl): string
  {
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $state = $listing['estado'];
    $search = trim((string) ($filters['busqueda'] ?? ''));
    $url = static fn(array $params): string => rtrim($baseUrl, '/') . '/index.php?' . http_build_query(array_filter(['tab' => 'inmuebles', 'property_subtab' => 'precios_atipicos'] + $params, static fn($value): bool => $value !== '' && $value !== null));
    $can = static fn(string $action): bool => !$policy instanceof CommercialAccessPolicy || $policy->canAct($action);
    $canResolve = $can('inmueble_precio_atipico');
    // Promedio, mediana, rango y muestras: solo gerencia. Los demás ven el valor por m² del inmueble y su variación.
    $canSamples = $canResolve;
    $empty = [PriceReviewRepository::PENDING => 'No hay inmuebles con precio atípico por revisar.', PriceReviewRepository::RETURNED => 'No hay inmuebles enviados a actualizar.', PriceReviewRepository::APPROVED => 'No hay publicaciones autorizadas recientes.', PriceReviewRepository::FIXED => 'No hay revisiones corregidas recientes.'];
    ob_start(); ?>
    <div data-commercial-price-reviews class="space-y-4">
      <nav class="flex flex-wrap items-center gap-2" aria-label="Estado de las revisiones">
        <?php foreach (PriceReviewRepository::STATES as $key => $label): $active = $state === $key; ?>
          <a href="<?php echo $e($url(['estado_revision' => $key === PriceReviewRepository::PENDING ? '' : $key, 'busqueda' => $search])); ?>" data-commercial-filter-link data-price-review-state="<?php echo $e($key); ?>" <?php echo $active ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $active ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
            <span><?php echo $e($label); ?></span>
            <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo $e(number_format((int) ($listing['counts'][$key] ?? 0))); ?></span>
          </a>
        <?php endforeach; ?>
      </nav>

      <form method="GET" action="<?php echo $e(rtrim($baseUrl, '/') . '/index.php'); ?>" data-commercial-properties-filter-form class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs">
        <input type="hidden" name="tab" value="inmuebles"><input type="hidden" name="property_subtab" value="precios_atipicos">
        <?php if ($state !== PriceReviewRepository::PENDING): ?><input type="hidden" name="estado_revision" value="<?php echo $e($state); ?>"><?php endif; ?>
        <div class="grid grid-cols-1 md:grid-cols-[1fr_auto] gap-3 items-center">
          <div class="relative">
            <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-secondary text-[18px]" aria-hidden="true">search</span>
            <input type="search" name="busqueda" value="<?php echo $e($search); ?>" placeholder="Buscar por código, barrio, consultor/a o quien lo publicó…" aria-label="Buscar" class="<?php echo self::INPUT; ?> pl-9">
          </div>
          <div class="flex items-center gap-2">
            <button type="submit" class="flex-1 inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_list</span><span>Filtrar</span></button>
            <a href="<?php echo $e($url([])); ?>" data-commercial-tab="inmuebles" class="px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary text-xs font-semibold transition-all cursor-pointer border border-outline-variant/30" aria-label="Limpiar filtros" data-scm-tip="Limpiar filtros"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">restart_alt</span></a>
          </div>
        </div>
      </form>

      <?php if ($listing['rows'] === []): ?>
        <div class="bg-surface-container-lowest p-10 rounded-2xl border border-surface-container shadow-xs text-center space-y-2">
          <span class="material-symbols-outlined text-[40px] text-secondary" aria-hidden="true">price_check</span>
          <p class="text-sm font-semibold text-on-surface"><?php echo $e($empty[$state] ?? 'No hay revisiones.'); ?></p>
          <p class="text-xs text-secondary">Aquí llegan los inmuebles que no se publicaron porque su valor por m² se sale del rango del mercado.</p>
        </div>
      <?php else: ?>
        <?php foreach ($listing['rows'] as $row) echo self::card($row, $listing['selected'] === (int) $row['id'], $canResolve, $canSamples, $can, $e, !empty($listing['reglas'])); ?>
      <?php endif; ?>

      <?php if ($canResolve): ?>
      <dialog data-price-review-dialog class="rounded-3xl p-0 w-[min(540px,92vw)] border border-surface-container shadow-xl backdrop:bg-inverse-surface/40">
        <form method="dialog" class="p-6 space-y-4" data-price-review-form>
          <input type="hidden" name="decision" value="">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined" aria-hidden="true" data-price-review-icon>gavel</span></div>
            <div><h2 class="text-base font-bold text-on-surface" data-price-review-title>Decidir</h2><p class="text-xs text-secondary" data-price-review-label></p></div>
          </div>
          <p class="text-xs text-secondary" data-price-review-help></p>
          <label class="text-xs font-bold text-on-surface" style="display:none" data-price-review-meeting>Fecha y hora de la reunión *
            <input type="datetime-local" name="reunion" class="mt-1.5 <?php echo self::INPUT; ?>">
          </label>
          <label class="text-xs font-bold text-on-surface" style="display:none" data-price-review-until>¿Hasta cuándo vale? *
            <input type="date" name="vigencia" value="<?php echo $e(date('Y-m-d', time() + PriceExceptions::DEFAULT_DAYS * 86400)); ?>" min="<?php echo $e(date('Y-m-d')); ?>" max="<?php echo $e(date('Y-m-d', time() + PriceExceptions::MAX_DAYS * 86400)); ?>" class="mt-1.5 <?php echo self::INPUT; ?>">
            <span class="block mt-1 font-normal text-secondary">Después de ese día, para publicarlo otra vez hay que pedirla de nuevo. Lo que ya esté público sigue igual.</span>
          </label>
          <label class="block text-xs font-bold text-on-surface"><span data-price-review-comment-label>Comentario *</span>
            <textarea name="comentario" rows="4" maxlength="2000" required class="mt-1.5 <?php echo self::INPUT; ?>"></textarea>
          </label>
          <p class="text-xs text-secondary" data-price-review-note>Le llega al consultor/a y a quien intentó publicarlo por correo y WhatsApp, y queda en el historial de la revisión.</p>
          <p class="text-xs text-error" data-price-review-error hidden></p>
          <div class="flex justify-end gap-2">
            <button type="button" data-price-review-cancel class="px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold border border-outline-variant/30 cursor-pointer">Cancelar</button>
            <button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">send</span><span data-price-review-submit>Guardar</span></button>
          </div>
        </form>
      </dialog>
      <?php endif; ?>
    </div>
    <?php return (string) ob_get_clean();
  }

  /**
   * @param array<string,mixed> $row
   * @param \Closure(string):bool $can
   */
  private static function card(array $row, bool $open, bool $canResolve, bool $canSamples, \Closure $can, \Closure $e, bool $rules = false): string
  {
    $id = (int) $row['id'];
    $code = (string) $row['codigo'];
    $check = is_array($row['check'] ?? null) ? $row['check'] : [];
    $state = (string) $row['estado'];
    $variation = (float) $row['variacion'];
    $published = trim((string) ($row['publicado'] ?? '')) !== '';
    // Muestras que gerencia ya envió a actualizar (la última fecha de cada una), del historial de la revisión.
    $exception = is_array($row['excepcion'] ?? null) ? $row['excepcion'] : null;
    $updating = ($exception['operacion'] ?? '') === 'actualizar';
    $samplesSent = [];
    foreach ($row['events'] ?? [] as $event) if (is_array($event) && trim((string) ($event['muestra'] ?? '')) !== '') $samplesSent[(string) $event['muestra']] = (string) ($event['fecha'] ?? '');
    $label = 'Inmueble #' . $code . ' · ' . trim((string) $row['tipo']) . (trim((string) $row['barrio']) !== '' ? ' en ' . trim((string) $row['barrio']) : '');
    $stateTone = [PriceReviewRepository::PENDING => 'bg-error-container text-on-error-container', PriceReviewRepository::RETURNED => 'bg-secondary-container text-on-surface', PriceReviewRepository::APPROVED => 'bg-primary/10 text-primary', PriceReviewRepository::FIXED => 'bg-surface-container text-on-surface'][$state] ?? 'bg-surface-container text-on-surface';
    $stateLabel = [PriceReviewRepository::PENDING => 'Por revisar', PriceReviewRepository::RETURNED => 'Enviado a actualizar', PriceReviewRepository::APPROVED => $published ? ($updating ? 'Autorizado y guardado' : 'Autorizado y publicado') : ($updating ? 'Autorizado, sin guardar' : 'Autorizado, sin publicar'), PriceReviewRepository::FIXED => $updating ? 'Corregido' : ($published ? 'Corregido y publicado' : 'Dentro del rango, por publicar')][$state] ?? $state;
    $info = static fn(string $title, string $value, string $note = ''): string => '<div class="bg-surface-container-low rounded-xl px-3 py-2"><span class="block text-[11px] text-secondary">' . $e($title) . '</span><strong class="block text-sm text-on-surface">' . $e($value) . '</strong>' . ($note !== '' ? '<span class="block text-[11px] text-secondary">' . $e($note) . '</span>' : '') . '</div>';
    ob_start(); ?>
    <article class="bg-surface-container-lowest p-5 rounded-2xl border <?php echo $open ? 'border-primary shadow-md' : 'border-surface-container shadow-xs'; ?> space-y-4" data-price-review="<?php echo $e($id); ?>"<?php echo $open ? ' data-price-review-selected' : ''; ?> id="precio-atipico-<?php echo $e($id); ?>">
      <header class="flex flex-wrap items-start justify-between gap-3">
        <div class="flex items-start gap-3 min-w-0">
          <span class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined" aria-hidden="true">price_check</span></span>
          <div class="min-w-0">
            <h3 class="text-base font-bold text-on-surface">
              <button type="button" class="hover:underline cursor-pointer" data-commercial-property-detail="<?php echo $e($code); ?>" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información y las fotos del inmueble.">Inmueble #<?php echo $e($code); ?></button>
              <span class="text-secondary font-semibold text-sm">· <?php echo $e(trim((string) $row['tipo']) ?: 'Sin tipo'); ?><?php echo trim((string) $row['barrio']) !== '' ? ' en ' . $e($row['barrio']) : ''; ?></span>
            </h3>
            <p class="text-xs text-secondary">Revisión #<?php echo $e($id); ?> · <?php echo $e(substr((string) $row['creado'], 0, 16)); ?><?php echo (int) $row['intentos'] > 1 ? ' · ' . $e((int) $row['intentos']) . ' intentos de publicar' : ''; ?></p>
          </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <span class="px-2.5 py-1 rounded-full text-[11px] font-bold <?php echo $stateTone; ?>"><?php echo $e($stateLabel); ?></span>
          <span class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-inverse-surface text-on-secondary" data-scm-tip="Variación" data-scm-tip-detail="Diferencia del valor por m² del inmueble frente al promedio del mercado."><?php echo $e(CommercialPriceReview::signed($variation)); ?> <?php echo $variation >= 0 ? 'por encima' : 'por debajo'; ?></span>
        </div>
      </header>

      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2">
        <?php echo $info('Consultor/a del inmueble', trim((string) $row['nombre_consultor']) ?: 'Sin asignar'); ?>
        <?php echo $info($updating ? 'Intentó cambiar el precio' : 'Intentó publicarlo', trim((string) $row['nombre_publicador']) ?: '—'); ?>
        <?php echo $info((string) ($check['area_label'] ?? 'Área'), number_format((float) ($check['area'] ?? 0), 2, ',', '.') . ' m²', !empty($check['rph']) ? 'Propiedad horizontal: se usa el área privada' : ''); ?>
        <?php echo $info('Variación máxima', '±' . CommercialPriceReview::percent((float) ($check['limit'] ?? 0)), 'Configuración › Inmuebles'); ?>
      </div>

      <?php foreach ($check['modes'] ?? [] as $mode): $stats = is_array($mode['stats'] ?? null) ? $mode['stats'] : []; ?>
        <section class="rounded-2xl border border-outline-variant/40 p-4 space-y-3" aria-label="<?php echo $e('Valor por m² de ' . $mode['modo']); ?>">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h4 class="text-sm font-bold text-on-surface flex items-center gap-1.5"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">monitoring</span><?php echo $e($mode['modo']); ?>: <?php echo $e(CommercialPriceReview::money((float) $mode['precio'])); ?></h4>
            <?php if (!empty($mode['enough'])): ?>
              <span class="px-2 py-0.5 rounded-full text-[11px] font-bold <?php echo !empty($mode['atypical']) ? 'bg-error-container text-on-error-container' : 'bg-surface-container text-on-surface'; ?>"><?php echo $e(CommercialPriceReview::signed((float) $mode['variation'])); ?> <?php echo !empty($mode['atypical']) ? '· fuera del rango' : '· dentro del rango'; ?></span>
            <?php else: ?>
              <span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-surface-container text-secondary">Sin muestras suficientes</span>
            <?php endif; ?>
          </div>
          <?php if ($exception !== null && !empty($mode['enough']) && CommercialPriceReview::byRoute($mode)): ?>
            <p class="flex items-start gap-1.5 text-xs text-on-surface" data-price-route-only><span class="material-symbols-outlined text-[16px] text-primary" aria-hidden="true">info</span><span><b>Sin base suficiente en el barrio.</b> Se comparó con su ruta, que solo orienta: por sí sola no prueba que el precio esté mal.</span></p>
          <?php endif; ?>
          <?php if (!empty($mode['enough']) && $canSamples): ?>
          <div class="grid grid-cols-2 lg:grid-cols-5 gap-2">
            <?php echo $info('Valor m² del inmueble', CommercialPriceReview::money((float) $mode['m2'])); ?>
            <?php echo $info('Promedio m² del mercado', CommercialPriceReview::money((float) ($stats['mean'] ?? 0)), 'Referencia de la revisión'); ?>
            <?php echo $info('Mediana m²', CommercialPriceReview::money((float) ($stats['median'] ?? 0))); ?>
            <?php echo $info('Rango habitual', CommercialPriceReview::money((float) ($stats['lower'] ?? 0)) . ' – ' . CommercialPriceReview::money((float) ($stats['upper'] ?? 0)), '±1 desviación'); ?>
            <?php echo $info('Muestras', number_format((int) ($stats['n'] ?? 0)) . ' inmuebles', 'En ' . (string) $mode['scope'] . ((int) ($mode['excluded'] ?? 0) > 0 ? ' · ' . (int) $mode['excluded'] . ' atípicas fuera' : '')); ?>
          </div>
          <?php elseif (!empty($mode['enough'])): ?>
          <div class="grid grid-cols-2 lg:grid-cols-3 gap-2">
            <?php echo $info('Valor m² del inmueble', CommercialPriceReview::money((float) $mode['m2'])); ?>
            <?php echo $info('Valor m² del sector', CommercialPriceReview::money((float) ($mode['stats']['mean'] ?? 0)), 'En ' . (string) $mode['scope']); ?>
            <?php echo $info('Variación', CommercialPriceReview::signed((float) $mode['variation']), !empty($mode['atypical']) ? 'Fuera del rango permitido' : 'Dentro del rango permitido'); ?>
          </div>
          <?php endif; ?>
          <?php
          // Reglas del 2.4D (en prueba): solo explican las muestras; no cambian el promedio ni el límite.
          $assessed = $rules && $canSamples ? SampleRules::assess($check, $mode) : null;
          $items = $assessed['items'] ?? $mode['items'] ?? [];
          $rent = $assessed !== null && $mode['modo'] === 'Arriendo';
          if ($rent) echo MarketSamplesView::rent($check, $mode);
          if ($assessed !== null) echo MarketSamplesView::notices($assessed['notices']);
          ?>
          <?php if ($canSamples && $items !== []): ?>
            <details class="group"<?php echo $open ? ' open' : ''; ?>>
              <summary class="cursor-pointer text-xs font-semibold text-primary">Ver las <?php echo $e(count($items)); ?> muestras de <?php echo $e(mb_strtolower((string) $mode['modo'])); ?></summary>
              <div class="mt-2 overflow-x-auto rounded-xl border border-surface-container">
                <table class="w-full text-xs">
                  <thead class="bg-surface-container-low text-secondary uppercase tracking-wide text-[11px]"><tr>
                    <th scope="col" class="text-left px-3 py-2">Inmueble</th><th scope="col" class="text-left px-3 py-2">Barrio</th><th scope="col" class="text-left px-3 py-2">Estado</th>
                    <th scope="col" class="text-right px-3 py-2"><?php echo $rent ? 'Canon' : 'Precio'; ?></th><?php if ($rent): ?><th scope="col" class="text-right px-3 py-2">Administración</th><th scope="col" class="text-right px-3 py-2">Ocupación al mes</th><?php endif; ?><th scope="col" class="text-right px-3 py-2">Área</th><th scope="col" class="text-right px-3 py-2">Valor m²</th><th scope="col" class="text-right px-3 py-2">Frente al inmueble</th>
                    <?php if ($assessed !== null): ?><th scope="col" class="text-left px-3 py-2">Comparación directa</th><?php endif; ?>
                    <?php if ($canResolve): ?><th scope="col" class="text-right px-3 py-2"><span class="sr-only">Acciones</span></th><?php endif; ?>
                  </tr></thead>
                  <tbody class="divide-y divide-surface-container">
                    <?php foreach ($items as $item): $gap = (float) $item['m2'] > 0 ? ((float) $mode['m2'] / (float) $item['m2'] - 1) * 100 : 0.0; ?>
                    <tr class="<?php echo !empty($item['excluido']) ? 'opacity-60' : ''; ?>">
                      <td class="px-3 py-2"><?php if (trim((string) $item['codigo']) !== ''): ?><button type="button" class="font-semibold text-primary hover:underline cursor-pointer" data-commercial-property-detail="<?php echo $e($item['codigo']); ?>" data-scm-tip="Ficha" data-scm-tip-detail="Ver la información de esta muestra.">#<?php echo $e($item['codigo']); ?></button><?php else: ?>ID <?php echo $e($item['id']); ?><?php endif; ?><?php echo !empty($item['excluido']) ? ' <span class="text-[10px] text-secondary">(atípica, fuera del promedio)</span>' : ''; ?></td>
                      <td class="px-3 py-2"><?php echo $e($item['barrio']); ?></td>
                      <td class="px-3 py-2"><?php echo $e($item['estado']); ?></td>
                      <td class="px-3 py-2 text-right whitespace-nowrap"><?php echo $e(CommercialPriceReview::money((float) $item['precio'])); ?></td>
                      <?php if ($rent) echo MarketSamplesView::rentCells($item); ?>
                      <td class="px-3 py-2 text-right whitespace-nowrap"><?php echo $e(number_format((float) $item['area'], 2, ',', '.')); ?> m²</td>
                      <td class="px-3 py-2 text-right font-semibold whitespace-nowrap"><?php echo $e(CommercialPriceReview::money((float) $item['m2'])); ?></td>
                      <td class="px-3 py-2 text-right"><?php echo $e(CommercialPriceReview::signed($gap)); ?></td>
                      <?php if ($assessed !== null): ?><td class="px-3 py-2"><?php echo MarketSamplesView::result($item['motivos']) . MarketSamplesView::details($item); ?></td><?php endif; ?>
                      <?php if ($canResolve): $sentOn = $samplesSent[(string) $item['codigo']] ?? ''; ?>
                      <td class="px-3 py-2 text-right whitespace-nowrap">
                        <?php if (trim((string) $item['codigo']) !== ''): ?>
                          <?php if ($sentOn !== ''): ?><span class="mr-1 text-[10px] text-secondary">Enviado el <?php echo $e(substr($sentOn, 8, 2) . '/' . substr($sentOn, 5, 2)); ?></span><?php endif; ?>
                          <button type="button" class="<?php echo self::BUTTON; ?>" data-price-review-decision="muestra" data-review-id="<?php echo $e($id); ?>" data-review-sample="<?php echo $e($item['codigo']); ?>" data-review-label="<?php echo $e('Muestra #' . $item['codigo'] . ' · ' . CommercialPriceReview::money((float) $item['m2']) . '/m²'); ?>" data-scm-tip="Enviar a actualizar" data-scm-tip-detail="Avisa al consultor/a de este inmueble que revise su precio o su área con el propietario."><span class="material-symbols-outlined text-[15px]" aria-hidden="true">edit_note</span><?php echo $sentOn !== '' ? 'Reenviar' : 'Actualizar'; ?></button>
                        <?php endif; ?>
                      </td>
                      <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </details>
          <?php endif; ?>
          <?php if ($assessed !== null && $canResolve) echo MarketSamplesView::shell(['origen' => 'revision', 'id' => $id, 'modo' => (string) $mode['modo']]); ?>
        </section>
      <?php endforeach; ?>

      <?php if ($exception !== null) echo self::exception($exception, $e); ?>

      <?php if (trim((string) $row['reunion']) !== ''): ?>
        <div class="flex items-start gap-2 rounded-xl bg-secondary-container px-3 py-2 text-xs text-on-surface"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">event</span><span><b>Reunión con el consultor/a:</b> <?php echo $e(CommercialPriceReview::dateLabel((string) $row['reunion'])); ?><?php echo trim((string) ($row['reunion_nota'] ?? '')) !== '' ? ' · ' . $e($row['reunion_nota']) : ''; ?></span></div>
      <?php endif; ?>
      <?php if (trim((string) ($row['respuesta'] ?? '')) !== ''): ?>
        <div class="flex items-start gap-2 rounded-xl bg-surface-container-low px-3 py-2 text-xs text-on-surface"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">gavel</span><span><b><?php echo $e(trim((string) $row['nombre_revisor'])); ?>:</b> <?php echo $e($row['respuesta']); ?></span></div>
      <?php endif; ?>

      <?php if (($row['events'] ?? []) !== []): ?>
        <details>
          <summary class="cursor-pointer text-xs font-semibold text-secondary">Historial de la revisión (<?php echo $e(count($row['events'])); ?>)</summary>
          <ol class="mt-2 space-y-1.5 text-xs">
            <?php foreach (array_reverse($row['events']) as $event): ?>
              <li class="flex gap-2"><span class="text-secondary whitespace-nowrap"><?php echo $e(substr((string) ($event['fecha'] ?? ''), 0, 16)); ?></span><span class="text-on-surface"><b><?php echo $e($event['quien'] ?? ''); ?></b> · <?php echo $e($event['accion'] ?? ''); ?><?php echo trim((string) ($event['detalle'] ?? '')) !== '' ? ': ' . $e($event['detalle']) : ''; ?><?php if ($canSamples && is_array($event['muestras'] ?? null)) echo self::sampleChanges($event['muestras']); ?></span></li>
            <?php endforeach; ?>
          </ol>
        </details>
      <?php endif; ?>

      <footer class="flex flex-wrap gap-1.5 pt-1 border-t border-surface-container">
        <?php if (!empty($exception['puede_pedir'])): ?>
          <button type="button" class="<?php echo self::PRIMARY; ?>" data-price-exception="<?php echo $e($id); ?>" data-price-exception-label="<?php echo $e($label); ?>" data-price-exception-modes="<?php echo $e((string) json_encode($exception['modos'], JSON_UNESCAPED_UNICODE)); ?>" data-scm-tip="Pedir la revisión" data-scm-tip-detail="El precio es real: explica por qué y sube el soporte. Lo aprueba otra persona."><span class="material-symbols-outlined text-[15px]" aria-hidden="true">fact_check</span>Pedir la revisión</button>
        <?php endif; ?>
        <?php if ($state === PriceReviewRepository::PENDING && $canResolve): ?>
          <?php if (($exception['impide'] ?? '') === ''): ?>
          <button type="button" class="<?php echo self::PRIMARY; ?>" data-price-review-decision="autorizar"<?php echo $exception !== null ? ' data-review-until' : ''; ?><?php echo $updating ? ' data-review-updating' : ''; ?> data-review-id="<?php echo $e($id); ?>" data-review-label="<?php echo $e($label); ?>" data-scm-tip="Autorizar la publicación" data-scm-tip-detail="<?php echo $updating ? 'El precio está justificado: el consultor/a ya puede guardar la actualización.' : 'El precio está justificado: el inmueble se publica enseguida con este precio y salen los avisos de publicación.'; ?>"><span class="material-symbols-outlined text-[15px]" aria-hidden="true">verified</span><?php echo $updating ? 'Autorizar el precio' : 'Autorizar y publicar'; ?></button>
          <?php endif; ?>
          <button type="button" class="<?php echo self::BUTTON; ?>" data-price-review-decision="actualizar" data-review-id="<?php echo $e($id); ?>" data-review-label="<?php echo $e($label); ?>" data-scm-tip="Enviar a actualizar" data-scm-tip-detail="El consultor/a debe corregir el precio o el área antes de publicarlo."><span class="material-symbols-outlined text-[15px]" aria-hidden="true">edit_note</span>Enviar a actualizar</button>
          <button type="button" class="<?php echo self::BUTTON; ?>" data-price-review-decision="reunion" data-review-id="<?php echo $e($id); ?>" data-review-label="<?php echo $e($label); ?>" data-scm-tip="Citar al consultor/a" data-scm-tip-detail="Agenda una reunión para revisar el precio con el consultor/a. La revisión sigue pendiente."><span class="material-symbols-outlined text-[15px]" aria-hidden="true">groups</span>Citar al consultor/a</button>
        <?php endif; ?>
        <?php if (in_array($state, [PriceReviewRepository::PENDING, PriceReviewRepository::RETURNED], true) && !$published && $canResolve): ?>
          <button type="button" class="<?php echo self::BUTTON; ?>" data-price-review-recalculate data-review-id="<?php echo $e($id); ?>" data-scm-tip="Recalcular" data-scm-tip-detail="Vuelve a comparar con los datos actuales del inmueble y las muestras de hoy (solo públicos o en cierre). Si ya queda dentro del rango, pasa a Corregidos."><span class="material-symbols-outlined text-[15px]" aria-hidden="true">refresh</span>Recalcular</button>
        <?php endif; ?>
        <?php if ($updating && !$published && $state !== PriceReviewRepository::FIXED && $can('inmueble_actualizar')): ?>
          <button type="button" class="<?php echo self::BUTTON; ?>" data-commercial-property-operation="actualizar" data-property-code="<?php echo $e($code); ?>" data-scm-tip="Actualizar inmueble" data-scm-tip-detail="<?php echo $state === PriceReviewRepository::APPROVED ? 'Escribe el mismo precio y la misma área que se autorizaron, y guarda.' : 'Corrige el precio o el área.'; ?>"><span class="material-symbols-outlined text-[15px]" aria-hidden="true">edit</span>Actualizar inmueble</button>
        <?php endif; ?>
        <?php if (!$updating && in_array($state, [PriceReviewRepository::PENDING, PriceReviewRepository::RETURNED], true) && !$published && $can('inmueble_editar')): ?>
          <button type="button" class="<?php echo self::BUTTON; ?>" data-commercial-property-operation="editar" data-property-code="<?php echo $e($code); ?>" data-scm-tip="Editar inmueble" data-scm-tip-detail="Corrige el precio, el área u otros datos. Luego vuelve a publicarlo: si queda dentro del rango, se publica."><span class="material-symbols-outlined text-[15px]" aria-hidden="true">edit</span>Editar inmueble</button>
        <?php endif; ?>
        <?php if (!$updating && in_array($state, [PriceReviewRepository::APPROVED, PriceReviewRepository::FIXED], true) && !$published && $can('inmueble_publicar')): ?>
          <button type="button" class="<?php echo self::PRIMARY; ?>" data-commercial-property-operation="publicar" data-property-code="<?php echo $e($code); ?>" data-scm-tip="Publicar inmueble" data-scm-tip-detail="<?php echo $state === PriceReviewRepository::FIXED ? 'Ya está dentro del rango: revísalo y publícalo.' : 'Ya está autorizado con este precio y esta área: revísalo y publícalo.'; ?>"><span class="material-symbols-outlined text-[15px]" aria-hidden="true">public</span>Publicar</button>
        <?php endif; ?>
      </footer>
    </article>
    <?php return (string) ob_get_clean();
  }

  /** Lo que explicó quien pide la excepción, su soporte y hasta cuándo vale lo autorizado. @param array<string,mixed> $exception */
  private static function exception(array $exception, \Closure $e): string
  {
    $request = $exception['solicitud'];
    $approval = $exception['autorizacion'];
    $day = static fn(mixed $time): string => date('d/m/Y', (int) $time);
    ob_start(); ?>
      <section class="rounded-2xl border border-outline-variant/40 p-4 space-y-2 text-xs text-on-surface" data-price-exception-info aria-label="Por qué el precio es ese">
        <h4 class="text-sm font-bold flex items-center gap-1.5"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">fact_check</span>Por qué el precio es ese</h4>
        <?php if ($request === null): ?>
          <p class="text-secondary">Todavía no lo han explicado. Quien lo publica puede corregir el dato o pedir la revisión con su soporte.</p>
        <?php else: ?>
          <?php foreach ($request['motivos'] as $reason): ?>
            <p><b><?php echo $e($reason['modo']); ?> (<?php echo $e(CommercialPriceReview::signed((float) $reason['variacion'])); ?>):</b> <?php echo $e(PriceExceptions::CATEGORIES[$reason['categoria']][0] ?? $reason['categoria']); ?>. <?php echo $e($reason['explicacion']); ?></p>
          <?php endforeach; ?>
          <p class="text-secondary"><?php echo $e(trim((string) $request['nombre'])); ?> · <?php echo $e($day($request['fecha'])); ?><?php if (preg_match('#^https?://#', (string) $request['soporte']) === 1): ?> · <a href="<?php echo $e($request['soporte']); ?>" target="_blank" rel="noopener" class="font-semibold text-primary hover:underline">Ver el soporte</a><?php endif; ?></p>
        <?php endif; ?>
        <?php if ($approval !== null): ?>
          <p data-price-exception-until><b><?php echo (int) $approval['vigente_hasta'] < time() ? 'Venció el' : 'Autorizado hasta el'; ?> <?php echo $e($day($approval['vigente_hasta'])); ?></b> por <?php echo $e(trim((string) $approval['nombre'])); ?>. Si cambian el precio, el área u otro dato que se compara, hay que pedirla de nuevo.</p>
        <?php elseif ($exception['impide'] !== '' && $request !== null): ?>
          <p class="text-secondary" data-price-exception-stop><?php echo $exception['abierta'] ? 'Esperando que la apruebe otra persona.' : 'La devolvieron: se puede corregir el dato o pedirla de nuevo con otro soporte.'; ?></p>
        <?php endif; ?>
      </section>
    <?php return (string) ob_get_clean();
  }

  /** Qué muestras salieron, entraron o cambiaron de valor al recalcular. @param list<array<string,mixed>> $modes */
  private static function sampleChanges(array $modes): string
  {
    $e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $money = static fn(array $item, string $key = 'm2'): string => CommercialPriceReview::money((float) ($item[$key] ?? 0)) . '/m²';
    $place = static fn(array $item): string => trim((string) ($item['barrio'] ?? '')) . ', ' . SampleRules::area((float) ($item['area'] ?? 0));
    $html = '';
    foreach ($modes as $mode) {
      if (!is_array($mode)) continue;
      $lines = [
        'Salieron' => array_map(static fn(array $i): string => '#' . $i['codigo'] . ' (' . $i['motivo'] . ')', $mode['salieron'] ?? []),
        'Entraron' => array_map(static fn(array $i): string => '#' . $i['codigo'] . ' (' . $place($i) . ', ' . $money($i) . ')', $mode['entraron'] ?? []),
        'Cambiaron de valor' => array_map(static fn(array $i): string => '#' . $i['codigo'] . ' (de ' . $money($i, 'm2_antes') . ' a ' . $money($i) . ')', $mode['cambiaron'] ?? []),
      ];
      $html .= '<span class="block mt-1 text-secondary" data-price-review-samples>' . $e('Muestras de ' . mb_strtolower((string) ($mode['modo'] ?? '')) . ': ' . (int) ($mode['antes'] ?? 0) . ' antes, ' . (int) ($mode['ahora'] ?? 0) . ' ahora.');
      foreach ($lines as $label => $items) if ($items !== []) $html .= '<span class="block"><b class="text-on-surface">' . $e($label) . ':</b> ' . $e(implode('; ', $items)) . '.</span>';
      $html .= (array_filter($lines) === [] ? ' Son las mismas y con el mismo valor.' : '') . '</span>';
    }
    return $html;
  }
}
