<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Routes\RouteCatalog;
use SCM\Commercial\Signs\SignControl;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Avisos en fachada › Avisos por resolver (?tab=avisos&vista=resolver, SignControl): una fila por inmueble con todo lo que tiene
 * pendiente. Va en la pestaña Avisos en fachada, con su permiso y su alcance, y mientras esté en prueba solo le sale a esa
 * persona. Estilo de Inmuebles.
 */
final class CommercialSignControlView
{
  public const MODE = 'resolver';
  private const INPUT = 'w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-surface-container-lowest focus:border-primary transition-all';
  private const PRIMARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer whitespace-nowrap';
  private const SECONDARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold border border-outline-variant/30 transition-all cursor-pointer whitespace-nowrap';
  private const HELP = [
    'todos' => 'Una fila por inmueble con todo lo que tiene pendiente, primero lo más atrasado. Cuando se corrige, sale solo de la lista.',
    'vencidos' => 'El aviso está puesto y ya pasó su plazo de retoque.',
    'colocar' => 'El propietario quiere aviso y todavía no está puesto.',
    'por_vencer' => 'Al retoque le faltan 10 días o menos.',
    'sin_fecha' => 'El inmueble dice que tiene aviso, pero no se sabe desde cuándo. Hay que revisarlo y registrar un retoque para que empiece a contar.',
    'ruta' => 'El barrio no tiene ruta, o el inmueble va por una distinta de la de su barrio.',
    'definir' => 'Están publicados y su ficha no dice si el propietario quiere aviso. No cuentan como pendientes.',
    'aceptados' => 'Alguien dijo por qué van por otra ruta. Si la ruta cambia, vuelven a salir por revisar.',
  ];

  /** @param array<string,mixed> $input */
  public static function requested(array $input, ?CommercialAccessPolicy $policy, Settings $settings): bool
  {
    return (string) ($input['vista'] ?? '') === self::MODE && SignControl::enabled($policy, $settings, Auth::employeeId());
  }

  /** El conteo de la entrada del menú; sin la clave, la entrada no sale. @return array<string,int> */
  public static function menuCount(CommercialAccessPolicy $policy, Database $db, Settings $settings): array
  {
    if (!SignControl::enabled($policy, $settings, Auth::employeeId())) return [];
    return ['avisos.' . self::MODE => (new SignControl($db))->pendingCount($policy->seesTeam('avisos', []), Auth::employeeId()) ?? 0];
  }

  /** @param array<string,mixed> $input */
  public static function page(array $input, Database $db, Settings $settings, ?CommercialAccessPolicy $policy, string $baseUrl): string
  {
    $team = $policy === null || $policy->seesTeam('avisos', $input);
    $names = [];
    try {
      $listing = (new SignControl($db))->listing($input, $team, Auth::employeeId(), time());
      foreach ($db->getResults('SELECT id_empleado, nombre FROM `' . $db->table('jet_cct_funcionarios') . '` ORDER BY nombre') as $person) $names[trim((string) $person['id_empleado'])] = trim((string) $person['nombre']);
    } catch (\Throwable $error) {
      error_log('[avisos-control] ' . $error->getMessage());
      return '<section class="w-full px-margin py-6"><div class="bg-error-container/40 p-10 rounded-2xl border border-error/20 text-center" role="alert"><p class="text-sm font-semibold text-on-surface">No se pudo cargar la lista de avisos.</p><p class="text-xs text-secondary">Vuelve a intentarlo en un momento.</p></div></section>';
    }
    return self::render($listing, $input, $team, $names, [
      'registrar' => $policy === null || ($policy->canView('anadir_aviso') && $policy->canAct('registrar_aviso')),
      'mapa' => $policy === null || RouteCatalog::enabled($policy, $settings, Auth::employeeId()),
      'rutas' => $policy === null || RouteCatalog::canEdit($policy, $settings, Auth::employeeId()),
      'historial' => \SCM\Commercial\Calls\CallSigns::enabled($settings, Auth::employeeId()),
    ], $baseUrl);
  }

  /**
   * @param array{rows:list<array<string,mixed>>,total:int,counts:array<string,int>,grupo:string,avisos:int,rutas:list<array<string,mixed>>} $listing
   * @param array<string,mixed> $input @param array<string,string> $names @param array{registrar:bool,mapa:bool,rutas:bool,historial?:bool} $can
   */
  public static function render(array $listing, array $input, bool $team, array $names, array $can, string $baseUrl): string
  {
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $text = static fn(string $key): string => trim(is_scalar($input[$key] ?? null) ? (string) $input[$key] : '');
    $base = rtrim($baseUrl, '/') . '/index.php';
    $group = $listing['grupo'];
    $kept = ['busqueda' => $text('busqueda'), 'av_ruta' => $text('av_ruta'), 'id_funcionario' => $team ? $text('id_funcionario') : '', 'portafolio' => $text('portafolio') === '1' ? '1' : ''];
    $url = static fn(array $params): string => $base . '?' . http_build_query(array_filter(['tab' => 'avisos', 'vista' => self::MODE] + $params, static fn($value): bool => $value !== ''));
    $alone = array_filter($listing['rutas'], static fn(array $route): bool => $route['responsable'] === null || !$route['responsable']['activo']);
    // Las píldoras vacías que solo explican algo aparte no estorban.
    $groups = array_filter(SignControl::GROUPS, static fn(string $key): bool => !in_array($key, ['definir', 'aceptados'], true) || $listing['counts'][$key] > 0 || $key === $group, ARRAY_FILTER_USE_KEY);
    ob_start(); ?>
    <section class="w-full px-margin py-6 space-y-6" data-sign-control>
      <div class="bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs flex items-start gap-4">
        <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">assignment_late</span></div>
        <div class="space-y-1">
          <div class="flex flex-wrap items-center gap-2"><h1 class="text-xl font-bold text-on-surface"><?php echo $team ? 'Avisos por resolver' : 'Mis avisos por resolver'; ?></h1><span class="px-2.5 py-0.5 rounded-full bg-primary-container text-on-surface text-[11px] font-bold"><?php echo $e(number_format($listing['counts']['todos'], 0, ',', '.')); ?></span></div>
          <p class="text-sm text-secondary">Qué falta en los avisos de fachada de los inmuebles publicados: retoques vencidos, avisos sin colocar o sin fecha, y rutas por corregir.</p>
        </div>
      </div>
      <?php if ($team && $alone !== []): ?>
        <div class="flex flex-wrap items-center justify-between gap-3 bg-surface-container-low rounded-2xl px-5 py-3 border border-surface-container" data-sign-control-alone>
          <p class="text-xs text-on-surface flex items-center gap-2"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">person_off</span><span><strong><?php echo count($alone) === count($listing['rutas']) ? 'Ninguna ruta tiene responsable.' : 'Sin responsable: ' . $e(implode(', ', array_map(static fn(array $route): string => RouteCatalog::label($route['nombre']), $alone))) . '.'; ?></strong> Así no se sabe quién debe atender sus avisos.</span></p>
          <?php if ($can['rutas']): ?><a href="<?php echo $e($base . '?tab=mapa_barrios&analizar=rutas'); ?>" class="<?php echo self::SECONDARY; ?>"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">edit_road</span>Asignar en el mapa</a><?php endif; ?>
        </div>
      <?php endif; ?>
      <nav class="flex flex-wrap items-center gap-2" aria-label="Qué falta">
        <?php foreach ($groups as $key => $label): $active = $group === $key; ?>
          <a href="<?php echo $e($url(['grupo_aviso' => $key] + $kept)); ?>" data-commercial-filter-link <?php echo $active ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-semibold transition-all cursor-pointer <?php echo $active ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>"><span><?php echo $e($label); ?></span><span class="px-2 py-0.5 rounded-full text-[11px] <?php echo $active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>" data-sign-control-count="<?php echo $e($key); ?>"><?php echo $e(number_format($listing['counts'][$key], 0, ',', '.')); ?></span></a>
        <?php endforeach; ?>
      </nav>
      <form method="get" action="<?php echo $e($base); ?>" data-commercial-filter-form class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs" aria-label="Filtros de avisos por resolver">
        <input type="hidden" name="tab" value="avisos"><input type="hidden" name="vista" value="<?php echo $e(self::MODE); ?>"><input type="hidden" name="grupo_aviso" value="<?php echo $e($group); ?>">
        <?php if ($text('portafolio') === '1'): ?><input type="hidden" name="portafolio" value="1"><?php endif; ?>
        <div class="grid grid-cols-1 sm:grid-cols-2 <?php echo $team ? 'lg:grid-cols-[2fr_1fr_1fr_auto]' : 'lg:grid-cols-[2fr_1fr_auto]'; ?> gap-3 items-end">
          <label class="block text-xs font-bold text-on-surface">Buscar<input type="search" name="busqueda" value="<?php echo $e($kept['busqueda']); ?>" placeholder="Código, barrio o tipo de inmueble" class="mt-1.5 <?php echo self::INPUT; ?>"></label>
          <label class="block text-xs font-bold text-on-surface">Ruta<select name="av_ruta" class="mt-1.5 <?php echo self::INPUT; ?>"><option value="">Todas las rutas</option><?php foreach ($listing['rutas'] as $route): ?><option value="<?php echo $e($route['nombre']); ?>"<?php echo $kept['av_ruta'] === $route['nombre'] ? ' selected' : ''; ?>><?php echo $e(RouteCatalog::label($route['nombre'])); ?></option><?php endforeach; ?><option value="sin"<?php echo $kept['av_ruta'] === 'sin' ? ' selected' : ''; ?>>Sin ruta</option></select></label>
          <?php if ($team): ?><label class="block text-xs font-bold text-on-surface">Consultor/a<select name="id_funcionario" class="mt-1.5 <?php echo self::INPUT; ?>"><option value="">Todo el equipo</option><?php foreach ($names as $id => $name): if ($name === '') continue; ?><option value="<?php echo $e($id); ?>"<?php echo $kept['id_funcionario'] === (string) $id ? ' selected' : ''; ?>><?php echo $e($name); ?></option><?php endforeach; ?></select></label><?php endif; ?>
          <div class="flex items-center gap-2">
            <button type="submit" class="flex-1 <?php echo self::PRIMARY; ?> !px-4 !py-2"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_list</span>Filtrar</button>
            <a href="<?php echo $e($url(['grupo_aviso' => $group, 'portafolio' => $kept['portafolio']])); ?>" data-commercial-filter-link class="<?php echo self::SECONDARY; ?> !py-2" data-scm-tip="Limpiar filtros" aria-label="Limpiar filtros"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">restart_alt</span></a>
          </div>
        </div>
      </form>
      <p class="text-xs text-secondary px-1"><?php echo $e(self::HELP[$group]); ?></p>
      <?php if ($listing['rows'] === []): ?>
        <div class="bg-surface-container-lowest p-10 rounded-2xl border border-surface-container shadow-xs text-center space-y-2"><span class="material-symbols-outlined text-[40px] text-primary" aria-hidden="true">task_alt</span><p class="text-sm font-semibold text-on-surface">No hay avisos aquí.</p></div>
      <?php else: ?>
        <div class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs overflow-x-auto">
          <table class="w-full text-xs">
            <thead class="bg-surface-container-low text-secondary uppercase tracking-wide text-[11px]"><tr><?php foreach (['Inmueble', $group === 'aceptados' ? 'Por qué' : 'Qué pasa', 'Ruta', 'Consultor/a', 'Qué hacer'] as $title): ?><th scope="col" class="text-left px-4 py-3"><?php echo $e($title); ?></th><?php endforeach; ?></tr></thead>
            <tbody class="divide-y divide-surface-container"><?php foreach ($listing['rows'] as $item) echo self::row($item, $group, $names, $can, $base, $e); ?></tbody>
          </table>
        </div>
        <?php if ($listing['total'] > count($listing['rows'])): ?><p class="text-xs text-secondary px-1">Se muestran <?php echo count($listing['rows']); ?> de <?php echo $e(number_format($listing['total'], 0, ',', '.')); ?>. Usa los filtros para ver los demás.</p><?php endif; ?>
      <?php endif; ?>
    </section>
    <?php return (string) ob_get_clean();
  }

  /** @param array<string,mixed> $item @param array<string,string> $names @param array{registrar:bool,mapa:bool,rutas:bool,historial?:bool} $can @param \Closure(mixed):string $e */
  private static function row(array $item, string $group, array $names, array $can, string $base, \Closure $e): string
  {
    $reasons = array_column($item['motivos'], null, 'motivo');
    $sign = array_values(array_intersect(array_keys($reasons), ['atrasado', 'vencido', 'nuevo', 'alerta', 'sin_fecha']))[0] ?? '';
    $new = in_array($sign, ['atrasado', 'nuevo'], true);
    $accepted = $item['aceptado'];
    ob_start(); ?>
    <tr class="align-top" data-sign-control-row="<?php echo $e($item['codigo']); ?>">
      <td class="px-4 py-3"><button type="button" class="font-semibold text-primary hover:underline cursor-pointer" data-commercial-property-detail="<?php echo $e($item['codigo']); ?>" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información y las fotos del inmueble.">#<?php echo $e($item['codigo']); ?></button><span class="block text-on-surface"><?php echo $e(implode(' en ', array_filter([$item['tipo'] ?: 'Inmueble', $item['barrio']]))); ?></span><span class="block text-secondary"><?php echo $e($item['negocio']); ?></span><?php if (!empty($can['historial']) && !$item['definir']) echo CommercialSignPeriodsView::button($item['codigo']); ?></td>
      <td class="px-4 py-3 max-w-[360px] space-y-1">
        <?php if ($item['definir']): ?><p class="text-on-surface">No dice si el propietario quiere aviso.</p><?php endif; ?>
        <?php if ($group === 'aceptados' && $accepted !== null): ?><p class="text-on-surface"><?php echo $e($accepted['nota']); ?></p><p class="text-[11px] text-secondary"><?php echo $e(($names[$accepted['quien']] ?? 'Funcionario') . ' · ' . date('d/m/Y', (int) $accepted['cuando'])); ?></p>
        <?php else: foreach ($item['motivos'] as $reason): $late = in_array($reason['motivo'], ['atrasado', 'vencido'], true); ?><p class="<?php echo $late ? 'text-error font-semibold' : 'text-on-surface'; ?>"><?php echo $e($reason['texto']); ?><?php if ($reason['detectada'] > 0 && date('Ymd', (int) $reason['detectada']) < date('Ymd')): ?><span class="block text-[11px] font-normal text-secondary">En la lista desde el <?php echo $e(date('d/m/Y', (int) $reason['detectada'])); ?></span><?php endif; ?></p><?php endforeach; endif; ?>
      </td>
      <td class="px-4 py-3 text-on-surface"><?php echo $e($item['ruta'] !== '' ? RouteCatalog::label($item['ruta']) : 'Sin ruta'); ?><?php if (!$item['definir']): ?><span class="block text-[11px] text-secondary"><?php echo $e(($item['responsable']['nombre'] ?? 'Sin responsable') . (isset($item['responsable']['activo']) && !$item['responsable']['activo'] ? ' (inactivo)' : '')); ?></span><?php endif; ?></td>
      <td class="px-4 py-3 text-on-surface"><?php echo $e(($names[$item['id_funcionario']] ?? $item['funcionario']) ?: 'Sin consultor/a'); ?></td>
      <td class="px-4 py-3 space-y-1.5">
        <?php foreach ($item['motivos'] as $reason): ?><p class="text-secondary"><?php echo $e(SignControl::REASONS[$reason['motivo']][2]); ?>.</p><?php endforeach; ?>
        <div class="flex flex-wrap gap-1.5">
          <?php if ($sign !== '' && $can['registrar']): ?><a href="<?php echo $e($base . '?' . http_build_query(['tab' => 'anadir_aviso', 'aviso_tipo' => $new ? 'Nuevo' : 'Retoque', 'aviso_codigo' => $item['codigo']])); ?>" class="<?php echo self::PRIMARY; ?>" data-sign-control-register><span class="material-symbols-outlined text-[16px]" aria-hidden="true">add_photo_alternate</span><?php echo $new ? 'Registrar aviso' : 'Registrar retoque'; ?></a><?php endif; ?>
          <?php if (array_intersect(array_keys($reasons), ['barrio_sin_ruta']) !== [] && $can['mapa']): ?><a href="<?php echo $e($base . '?tab=mapa_barrios&analizar=rutas'); ?>" class="<?php echo self::SECONDARY; ?>"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">map</span>Ver en el mapa</a><?php endif; ?>
          <?php if ((isset($reasons['otra_ruta']) || isset($reasons['sin_ruta'])) && $can['rutas']): ?><button type="button" class="<?php echo self::SECONDARY; ?>" data-sign-control-move="<?php echo $e($item['codigo']); ?>" data-barrio="<?php echo (int) $item['barrio_catalogo']['id']; ?>" data-route="<?php echo (int) $item['barrio_catalogo']['ruta']; ?>" data-label="<?php echo $e(RouteCatalog::label($item['ruta_barrio'])); ?>"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">alt_route</span>Pasar a la <?php echo $e(RouteCatalog::label($item['ruta_barrio'])); ?></button><?php endif; ?>
          <?php if (isset($reasons['otra_ruta']) && $can['rutas']): ?><button type="button" class="<?php echo self::SECONDARY; ?>" data-sign-control-accept="<?php echo $e($item['codigo']); ?>" data-text="<?php echo $e($reasons['otra_ruta']['texto']); ?>">Es a propósito</button><?php endif; ?>
          <?php if ($group === 'aceptados' && $accepted !== null && $can['rutas']): ?><button type="button" class="<?php echo self::SECONDARY; ?>" data-sign-control-revert="<?php echo $e($item['codigo']); ?>">Volver a revisar</button><?php endif; ?>
        </div>
      </td>
    </tr>
    <?php return (string) ob_get_clean();
  }
}
