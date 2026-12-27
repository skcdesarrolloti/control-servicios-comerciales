<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\PriceReview\CommercialPriceReview;
use SCM\Commercial\Quality\CaptationQuality;
use SCM\Core\Auth;
use SCM\Core\Database;

/**
 * Inmuebles › Calidad de la captación (CaptationQuality): cada captación nueva con sus cinco criterios y la ventana para evaluarlos con
 * lo que había al entrar. Estilo de Inmuebles.
 */
final class CaptationQualityView
{
  private const INPUT = 'w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all';
  private const PRIMARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer whitespace-nowrap';
  private const SECONDARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold border border-outline-variant/30 transition-all cursor-pointer whitespace-nowrap';
  private const HELP = [
    'captacion' => 'Les falta comprobar la disponibilidad, el precio o la ficha.',
    'mercadeo' => 'Les falta comprobar la demanda o el material de promoción.',
    'aprobadas' => 'Tienen los cinco criterios evaluados y 85 puntos o más.',
    'no_aprobadas' => 'Tienen los cinco criterios evaluados y menos de 85 puntos.',
    'todas' => 'Todas las captaciones nuevas publicadas desde que se guarda cómo entran.',
  ];

  private static function escaper(): \Closure
  {
    return static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  /** Las áreas que puede evaluar. @return list<string> */
  public static function areas(CommercialAccessPolicy $policy): array
  {
    return array_values(array_filter(array_keys(CaptationQuality::ACTIONS), static fn(string $area): bool => $policy->canAct(CaptationQuality::ACTIONS[$area])));
  }

  /** @return array<string,int> */
  public static function menuCount(CommercialAccessPolicy $policy, Database $db): array
  {
    if (!$policy->canSubview('inmuebles', CaptationQuality::SUBVIEW)) return [];
    $count = (new CaptationQuality($db))->pendingCount(Auth::employeeId(), $policy->canSeeAll('inmuebles'), self::areas($policy));
    return $count === null ? [] : ['inmuebles.' . CaptationQuality::SUBVIEW => $count];
  }

  /**
   * @param array{rows:list<array<string,mixed>>,total:int,counts:array<string,int>,grupo:string,meses:list<string>} $listing
   * @param array<string,mixed> $filters @param list<array{id:string,name:string}> $people @param list<string> $areas
   */
  public static function render(array $listing, array $filters, string $baseUrl, array $people, array $areas): string
  {
    $e = self::escaper();
    $text = static fn(string $key): string => trim((string) ($filters[$key] ?? ''));
    $group = $listing['grupo'];
    $kept = ['campo_dato' => $text('campo_dato'), 'busqueda' => $text('busqueda'), 'id_funcionario' => $text('id_funcionario')];
    $names = array_column($people, 'name', 'id');
    $rules = CaptationQuality::rules()['criterios'];
    $url = static fn(array $params): string => rtrim($baseUrl, '/') . '/index.php?' . http_build_query(array_filter(['tab' => 'inmuebles', 'property_subtab' => CaptationQuality::SUBVIEW] + $params, static fn($value): bool => $value !== ''));
    ob_start(); ?>
    <div data-commercial-captation-quality class="space-y-4">
      <nav class="flex flex-wrap items-center gap-2" aria-label="En qué van">
        <?php foreach (CaptationQuality::GROUPS as $key => $label): $active = $group === $key; ?>
          <a href="<?php echo $e($url(['grupo_dato' => $key] + $kept)); ?>" data-commercial-filter-link <?php echo $active ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $active ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
            <span><?php echo $e($label); ?></span>
            <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo $e(number_format($listing['counts'][$key], 0, ',', '.')); ?></span>
          </a>
        <?php endforeach; ?>
      </nav>
      <form method="GET" action="<?php echo $e(rtrim($baseUrl, '/') . '/index.php'); ?>" data-commercial-properties-filter-form class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs">
        <input type="hidden" name="tab" value="inmuebles"><input type="hidden" name="property_subtab" value="<?php echo CaptationQuality::SUBVIEW; ?>"><input type="hidden" name="grupo_dato" value="<?php echo $e($group); ?>">
        <div class="flex flex-wrap gap-3 items-center">
          <div class="relative flex-1 min-w-[200px]">
            <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-secondary text-[18px]" aria-hidden="true">search</span>
            <input type="search" name="busqueda" value="<?php echo $e($kept['busqueda']); ?>" placeholder="Código, barrio o tipo…" aria-label="Buscar" class="<?php echo self::INPUT; ?> pl-9">
          </div>
          <div class="flex-1 min-w-[150px]"><select name="campo_dato" aria-label="Mes en que entró" class="<?php echo self::INPUT; ?>"><option value="">Todos los meses</option><?php foreach ($listing['meses'] as $month): ?><option value="<?php echo $e($month); ?>"<?php echo $kept['campo_dato'] === $month ? ' selected' : ''; ?>><?php echo $e(self::month($month)); ?></option><?php endforeach; ?></select></div>
          <?php if ($people !== []): ?>
          <div class="flex-1 min-w-[150px]"><select name="id_funcionario" aria-label="Consultor/a" class="<?php echo self::INPUT; ?>"><option value="">Todo el equipo</option><?php foreach ($people as $option): ?><option value="<?php echo $e($option['id']); ?>"<?php echo $kept['id_funcionario'] === (string) $option['id'] ? ' selected' : ''; ?>><?php echo $e($option['name']); ?></option><?php endforeach; ?></select></div>
          <?php endif; ?>
          <div class="flex items-center gap-2">
            <button type="submit" class="inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_list</span><span>Filtrar</span></button>
            <a href="<?php echo $e($url(['grupo_dato' => $group])); ?>" data-commercial-filter-link class="px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary text-xs font-semibold transition-all cursor-pointer border border-outline-variant/30" data-scm-tip="Limpiar filtros"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">restart_alt</span></a>
          </div>
        </div>
      </form>
      <p class="text-xs text-secondary px-1"><?php echo $e(self::HELP[$group]); ?><?php if ($listing['total'] > count($listing['rows'])): ?> Se muestran <?php echo count($listing['rows']); ?> de <?php echo $e(number_format($listing['total'], 0, ',', '.')); ?>: usa los filtros para ver las demás.<?php endif; ?></p>
      <?php if ($listing['rows'] === []): ?>
        <div class="bg-surface-container-lowest p-10 rounded-2xl border border-surface-container shadow-xs text-center space-y-2">
          <span class="material-symbols-outlined text-[40px] text-secondary" aria-hidden="true">verified</span>
          <p class="text-sm font-semibold text-on-surface">No hay captaciones aquí.</p>
          <p class="text-xs text-secondary">Entran solas al publicar por primera vez un inmueble de captación nueva. Las de antes no se evalúan: no se guardó cómo entraron.</p>
        </div>
      <?php else: ?>
        <div class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs overflow-x-auto">
          <table class="w-full text-xs">
            <thead class="bg-surface-container-low text-secondary uppercase tracking-wide text-[11px]"><tr><?php foreach (['Inmueble', 'Entró', 'Criterios', 'Puntos', 'Consultor/a', 'Qué hacer'] as $title): ?><th scope="col" class="text-left px-4 py-3"><?php echo $e($title); ?></th><?php endforeach; ?></tr></thead>
            <tbody class="divide-y divide-surface-container">
            <?php foreach ($listing['rows'] as $row): $mine = array_filter($row['pendientes'], static fn(string $key): bool => in_array($rules[$key]['area'], $areas, true)) !== []; ?>
              <tr class="align-top">
                <td class="px-4 py-3">
                  <button type="button" class="font-semibold text-primary hover:underline cursor-pointer" data-commercial-property-detail="<?php echo $e($row['codigo']); ?>" data-scm-tip="Ficha" data-scm-tip-detail="Ver el inmueble como está hoy.">#<?php echo $e($row['codigo']); ?></button>
                  <span class="block text-on-surface"><?php echo $e(implode(' · ', array_filter([$row['tipo'], $row['barrio']]))); ?></span><span class="block text-secondary"><?php echo $e(CaptationQuality::LINES[$row['operacion']]); ?></span>
                </td>
                <td class="px-4 py-3 whitespace-nowrap text-on-surface"><?php echo $e(date('d/m/Y', $row['fecha'])); ?></td>
                <td class="px-4 py-3 max-w-[340px]"><div class="flex flex-wrap gap-1"><?php foreach ($rules as $key => $rule) echo self::chip($rule['nombre'], (string) ($row['resultados'][$key] ?? 'pendiente'), $e); ?></div></td>
                <td class="px-4 py-3 whitespace-nowrap"><b class="text-sm text-on-surface"><?php echo $e($row['puntos']); ?></b><span class="block text-secondary"><?php echo $e($row['completa'] ? ($row['aprobada'] ? 'Aprobada' : 'No aprobada') : 'Sin terminar'); ?></span></td>
                <td class="px-4 py-3 text-on-surface"><?php echo $e($names[$row['id_consultor']] ?? ($names === [] ? 'Tú' : 'Sin consultor/a')); ?></td>
                <td class="px-4 py-3"><button type="button" class="<?php echo $mine ? self::PRIMARY : self::SECONDARY; ?>" data-captation-quality="<?php echo $e($row['id']); ?>" data-captation-quality-line="<?php echo $e($row['operacion']); ?>"><span class="material-symbols-outlined text-[16px]" aria-hidden="true"><?php echo $mine ? 'fact_check' : 'visibility'; ?></span><?php echo $mine ? 'Evaluar' : 'Ver'; ?></button></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      <dialog data-captation-quality-dialog aria-labelledby="scm-captation-quality-title" class="m-auto rounded-3xl p-0 w-[min(680px,94vw)] max-h-[92vh] overflow-y-auto border border-surface-container shadow-xl backdrop:bg-inverse-surface/40"></dialog>
    </div>
    <?php return (string) ob_get_clean();
  }

  /** El color nunca va solo: el ícono y el texto dicen lo mismo. */
  private static function chip(string $name, string $result, \Closure $e): string
  {
    [$class, $icon] = ['si' => ['bg-primary/10 text-primary', 'check'], 'no' => ['bg-error-container text-on-error-container', 'close']][$result] ?? ['bg-surface-container text-secondary', 'schedule'];
    return '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full ' . $class . '"><span class="material-symbols-outlined text-[13px]" aria-hidden="true">' . $icon . '</span>' . $e($name) . '<span class="sr-only">: ' . $e(CaptationQuality::RESULTS[$result] ?? 'Pendiente') . '</span></span>';
  }

  private static function month(string $month): string
  {
    $names = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    return ucfirst($names[max(1, min(12, (int) substr($month, 5, 2))) - 1]) . ' de ' . substr($month, 0, 4);
  }

  /** Lo que había al entrar que sirve para comprobar cada criterio. @param array<string,mixed> $detail @return array<string,string> */
  private static function found(array $detail): array
  {
    $sheet = $detail['ficha'];
    $found = $detail['hallado'];
    $price = $found['precio'][$detail['operacion']] ?? null;
    $missing = array_map('strval', (array) ($found['falta'] ?? []));
    $mandate = trim((string) ($sheet['id_contrato_mandato'] ?? ''));
    return [
      'disponibilidad' => $mandate !== '' && $mandate !== '0' ? 'Tenía mandato registrado.' : 'No tenía mandato registrado.',
      'precio' => $price === null ? 'No se guardó la revisión del precio.' : 'Entró ' . CaptationQuality::PRICE_STATES[$price['estado']] . ($price['variacion'] !== null ? ' (' . CommercialPriceReview::signed((float) $price['variacion']) . ', con ' . (int) $price['parecidos'] . ' parecidos' . (!empty($price['ruta']) ? ' de su ruta' : ' del barrio') . ')' : '') . '.',
      'ficha' => $missing === [] ? 'No le faltaba ningún dato de su tipo.' : 'Le faltaba: ' . implode(', ', $missing) . '.',
      'demanda' => 'Consulta el Mapa de demanda y escribe cuántos clientes buscaban algo así.',
      'material' => ((int) ($found['fotos'] ?? 0) === 1 ? '1 foto' : (int) ($found['fotos'] ?? 0) . ' fotos') . ', ' . (!empty($found['video']) ? 'con video' : 'sin video') . ' y descripción de ' . (int) ($found['descripcion'] ?? 0) . ' letras.',
    ];
  }

  /** La ventana de una captación. @param array<string,mixed> $detail CaptationQuality::detail @param list<string> $areas */
  public static function form(array $detail, array $areas): string
  {
    $e = self::escaper();
    $entry = $detail['entrada'];
    $sheet = $detail['ficha'];
    $line = (string) $detail['operacion'];
    $money = static fn(mixed $value): string => ($number = CaptationQuality::number($value)) > 0 ? '$ ' . number_format($number, 0, ',', '.') : 'sin precio';
    $measure = static fn(mixed $value): string => rtrim(rtrim(number_format(CaptationQuality::number($value), 2, ',', '.'), '0'), ',') . ' m²';
    $sizes = [];
    foreach (['area_privada' => 'privada', 'area_construida' => 'construida', 'area_terreno' => 'del terreno'] as $field => $label) if (CaptationQuality::number($sheet[$field] ?? '') > 0) $sizes[] = $measure($sheet[$field]) . ' ' . $label;
    $facts = array_filter([$sheet['tipo_inmueble'] ?? '', $sheet['barrio'] ?? '', $sheet['destinacion'] ?? '', trim((string) ($sheet['estrato'] ?? '')) !== '' ? 'estrato ' . $sheet['estrato'] : '', $money($sheet['precio_' . $line] ?? ''), ...$sizes]);
    $found = self::found($detail);
    ob_start(); ?>
    <form method="dialog" class="p-6 space-y-4" data-captation-quality-form novalidate>
      <input type="hidden" name="id" value="<?php echo $e($entry['id']); ?>"><input type="hidden" name="operacion" value="<?php echo $e($line); ?>"><input type="hidden" name="version" value="<?php echo $e($detail['version']); ?>">
      <div class="flex items-start gap-3">
        <div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined" aria-hidden="true">fact_check</span></div>
        <div><h2 id="scm-captation-quality-title" class="text-base font-bold text-on-surface">Calidad del #<?php echo $e($entry['codigo']); ?> · <?php echo $e(CaptationQuality::LINES[$line]); ?></h2><p class="text-xs text-secondary">Entró el <?php echo $e(date('d/m/Y', (int) $entry['fecha'])); ?>. <?php echo $e($detail['puntos']); ?> puntos<?php echo $detail['completa'] ? ', ' . ($detail['aprobada'] ? 'aprobada' : 'no aprobada') : ', sin terminar'; ?>.</p></div>
      </div>
      <p class="rounded-xl bg-surface-container-low px-3 py-2 text-xs text-on-surface"><b>Cómo entró:</b> <?php echo $e(implode(' · ', $facts)); ?>. <span class="text-secondary">Se evalúa con esto, aunque después haya cambiado.</span></p>
      <?php foreach (CaptationQuality::rules()['criterios'] as $key => $rule): $saved = $detail['evaluacion'][$key] ?? null; $result = (string) ($saved['resultado'] ?? 'pendiente'); $can = in_array($rule['area'], $areas, true); ?>
        <fieldset class="rounded-2xl border border-outline-variant/40 p-4 space-y-2" data-captation-criterion="<?php echo $e($key); ?>">
          <legend class="px-1 text-xs font-bold text-on-surface"><?php echo $e($rule['nombre'] . ' · ' . $rule['puntos'] . ' puntos · ' . CaptationQuality::AREAS[$rule['area']]); ?></legend>
          <p class="text-xs text-secondary"><?php echo $e($rule['comprobar']); ?></p>
          <p class="text-xs text-on-surface"><?php echo $key === 'demanda' ? '' : '<b>Al entrar:</b> '; ?><?php echo $e($found[$key]); ?></p>
          <?php if ($can): ?>
            <div class="grid grid-cols-1 sm:grid-cols-[150px_1fr] gap-2">
              <label class="text-xs font-bold text-on-surface">¿Cumple?<select name="resultado_<?php echo $e($key); ?>" class="mt-1 <?php echo self::INPUT; ?> font-normal"><?php foreach (['pendiente', 'si', 'no'] as $option): ?><option value="<?php echo $option; ?>"<?php echo $result === $option ? ' selected' : ''; ?>><?php echo $e(CaptationQuality::RESULTS[$option]); ?></option><?php endforeach; ?></select></label>
              <label class="text-xs font-bold text-on-surface">¿Cómo se comprobó?<input type="text" name="evidencia_<?php echo $e($key); ?>" maxlength="<?php echo CaptationQuality::MAX_NOTE; ?>" value="<?php echo $e($saved['evidencia'] ?? ''); ?>" class="mt-1 <?php echo self::INPUT; ?> font-normal"></label>
            </div>
            <label class="block text-xs font-bold text-on-surface">Soporte <span class="font-normal text-secondary">(opcional: PDF, JPG o PNG)</span><input type="file" name="soporte_<?php echo $e($key); ?>" accept="application/pdf,image/jpeg,image/png" class="mt-1 <?php echo self::INPUT; ?> font-normal"></label>
          <?php else: ?>
            <p class="text-xs text-on-surface"><?php echo self::chip(CaptationQuality::RESULTS[$result], $result, $e); ?><?php echo trim((string) ($saved['evidencia'] ?? '')) !== '' ? ' ' . $e($saved['evidencia']) : ''; ?></p>
          <?php endif; ?>
          <?php if ($saved !== null): ?><p class="text-[11px] text-secondary"><?php echo $e(trim((string) $saved['nombre']) . ' · ' . date('d/m/Y', (int) $saved['fecha'])); ?><?php if (preg_match('#^https?://#', (string) $saved['soporte']) === 1): ?> · <a href="<?php echo $e($saved['soporte']); ?>" target="_blank" rel="noopener" class="font-semibold text-primary hover:underline">Ver el soporte</a><?php endif; ?></p><?php endif; ?>
        </fieldset>
      <?php endforeach; ?>
      <p class="text-xs text-secondary">Se aprueba con los cinco evaluados y 85 puntos o más. No frena la publicación.</p>
      <p class="text-xs text-error" role="alert" data-captation-quality-error hidden></p>
      <div class="flex justify-end gap-2">
        <button type="button" data-captation-quality-cancel class="px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold border border-outline-variant/30 cursor-pointer"><?php echo $areas === [] ? 'Cerrar' : 'Cancelar'; ?></button>
        <?php if ($areas !== []): ?><button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">check</span>Guardar</button><?php endif; ?>
      </div>
    </form>
    <?php return (string) ob_get_clean();
  }
}
