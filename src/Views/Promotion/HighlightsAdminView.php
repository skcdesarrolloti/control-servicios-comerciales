<?php

declare(strict_types=1);

namespace SCM\Views\Promotion;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialHighlightPeriod;
use SCM\Commercial\CommercialHighlights;
use SCM\Commercial\CommercialHighlightsAdmin;
use SCM\Commercial\CommercialPortalListings;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Core\Database;

/**
 * Inmuebles › Destacados (antes en el menú Promoción): la administración de destacados traída del panel de portales (portales-sucasa
 * panel/src/pages/property-highlights.js), con el estilo de Inmuebles. Pestañas: solicitudes por activar, activos, cupos
 * por persona, historial y Premium. Ver la vista pide su subpestaña; activar, liberar, cambiar cupos, Premium y
 * reportes piden además `destacados_administrar` (también en el servidor). Promoción › Dashboard portales abre el panel
 * de portales, que queda para revisar su actividad.
 */
final class HighlightsAdminView
{
  /** @param array<string,mixed> $input @return array<string,mixed> */
  public static function context(array $input, CommercialAccessPolicy $policy, Database $db): array
  {
    $filters = CommercialHighlightsAdmin::filters($input);
    $admin = new CommercialHighlightsAdmin($db);
    $data = [];
    $error = '';
    try {
      $data = match ($filters['tab']) {
        'activos' => $admin->active($filters),
        'cupos' => $admin->quotaBoard($filters),
        'historial' => $admin->history($filters),
        'premium' => $admin->premium($filters),
        default => $admin->pending($filters),
      };
    } catch (\Throwable $exception) {
      error_log('[commercial-destacados-admin] ' . $exception->getMessage());
      $error = 'No se pudieron leer los destacados. Intenta de nuevo en unos minutos.';
    }
    return [
      'filters' => $filters,
      'counts' => $admin->counts(),
      'employees' => in_array($filters['tab'], ['pendientes', 'activos', 'historial'], true) ? $admin->employees() : [],
      'data' => $data,
      'error' => $error,
      'policy' => $policy,
      'by_portal' => $filters['tab'] === 'pendientes' && $error === '' ? $admin->pendingSummary() : [],
      'to_remove' => $filters['tab'] === 'pendientes' && $error === '' ? $admin->toRemove() : [],
      'can_admin' => $policy->canAct('destacados_administrar'),
      // El límite general de cada portal es configuración (Configuración › Inmuebles › Cupos de destacados): solo administradores.
      'can_limits' => $policy->canManage(),
    ];
  }

  /** @param array<string,mixed> $context */
  public static function render(array $context, string $baseUrl): string
  {
    $filters = $context['filters'];
    $tab = (string) $filters['tab'];
    $counts = $context['counts'];
    $e = static fn($value): string => PromotionUi::e($value);
    $html = '<div class="space-y-6 text-on-surface" data-highlights-admin="' . $e($tab) . '">';
    $html .= '<div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs">'
      . '<div class="flex items-start gap-4"><div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">star</span></div>'
      . '<div><div class="flex items-center gap-2.5 flex-wrap"><h1 class="text-xl sm:text-2xl font-bold text-on-surface">Destacados en portales</h1>'
      . '<span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface">' . $e(number_format((int) $counts['pendientes'])) . ' por activar</span></div>'
      . '<p class="text-sm text-secondary mt-1 max-w-3xl">Activa en el portal lo que pidió el equipo y márcalo aquí como destacado, reparte los cupos de cada persona, libera los que ya no se usan y lleva la promoción Premium.</p></div></div>'
      // El agente de destacados (CommercialHighlightsAgent) también se corre aquí, además del cron de cada mañana.
      . ($context['can_admin']
        ? '<button type="button" data-highlight-agent-run class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-xl bg-primary hover:bg-primary/90 text-white text-xs font-semibold shadow-sm cursor-pointer self-start lg:self-center" data-scm-tip="Llenar cupos libres" data-scm-tip-detail="El agente con IA pide destacados con los cupos libres de cada persona, usando sus propios inmuebles."><span class="material-symbols-outlined text-[18px]" aria-hidden="true">auto_awesome</span>Llenar cupos libres</button>'
        : '<span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low text-secondary text-xs font-semibold self-start lg:self-center"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">visibility</span>Solo consulta</span>')
      . '</div>';

    $html .= self::sections($tab, $baseUrl, $context['policy'] ?? null, $counts);
    // En Cupos por persona el buscador va debajo del resumen, como en el panel de portales.
    $html .= $tab === 'cupos' ? '' : self::filtersForm($context, $baseUrl);
    $html .= '<div class="cpr-live" data-cpr-live role="status" aria-live="polite"></div>';

    if ($context['error'] !== '') {
      return $html . self::empty('error', $context['error'], '') . '</div>';
    }
    $html .= match ($tab) {
      'activos' => self::active($context, $baseUrl),
      'cupos' => self::quotas($context, $baseUrl),
      'historial' => self::history($context, $baseUrl),
      'premium' => self::premium($context, $baseUrl),
      default => self::pending($context, $baseUrl),
    };
    return $html . '</div>';
  }

  /** Quien abre la administración de destacados de todo el equipo. @param mixed $policy */
  public static function seesTeam($policy): bool
  {
    return $policy instanceof CommercialAccessPolicy && $policy->canView('promocion') && $policy->canSubview('promocion', 'destacados_portales');
  }

  /**
   * Las entradas de destacados del cargo, en un solo lugar: las usan el grupo Destacados del menú Inmuebles y la barra que
   * sale arriba de todas sus páginas. clave => [etiqueta, ícono, parámetros del enlace, conteo del menú, si es del equipo].
   * @param mixed $policy null: solo la administración (vistas sin sesión de las pruebas)
   * @return array<string,array{0:string,1:string,2:array<string,string>,3:string,4:bool}>
   */
  public static function links($policy): array
  {
    $team = $policy === null || self::seesTeam($policy);
    $can = static fn(string $view): bool => $policy instanceof CommercialAccessPolicy && $policy->canView('inmuebles') && $policy->canSubview('inmuebles', $view);
    $admin = static fn(string $key): array => [CommercialHighlightsAdmin::TABS[$key][0], CommercialHighlightsAdmin::TABS[$key][1], ['tab' => 'destacados_portales', 'dp_tab' => $key], ['pendientes' => 'destacados.por_activar', 'activos' => 'destacados.activos'][$key] ?? '', true];
    $seesAll = $policy instanceof CommercialAccessPolicy && $policy->canSeeAll('inmuebles');
    $links = [];
    if ($team) {
      $links['pendientes'] = $admin('pendientes');
      $links['activos'] = ['Inmuebles destacados'] + $admin('activos');
    } elseif ($can('destacados')) {
      $links['destacados'] = [$seesAll ? 'Inmuebles destacados' : 'Mis inmuebles destacados', 'star', ['tab' => 'inmuebles', 'property_subtab' => 'destacados'], 'inmuebles.destacados', false];
    }
    if ($can('mis_inmuebles') && ($seesAll || !isset($links['destacados']))) {
      $links['mis_destacados'] = ['Mis inmuebles destacados', 'person_pin', ['tab' => 'inmuebles', 'property_subtab' => 'mis_inmuebles', 'destacado' => 'destacados'], 'inmuebles.mis_destacados', false];
    }
    if ($can('mis_solicitudes')) {
      $links['mis_solicitudes'] = ['Mis solicitudes de destacado', 'assignment_turned_in', ['tab' => 'inmuebles', 'property_subtab' => 'mis_solicitudes'], 'inmuebles.mis_solicitudes', false];
    }
    if ($team) {
      foreach (['cupos', 'historial', 'premium'] as $key) {
        $links[$key] = $admin($key);
      }
    }
    return $links;
  }

  /**
   * Barra de destacados: la misma en la administración, en Mis solicitudes y en los inmuebles destacados, para pasar de una
   * a otra sin volver al menú.
   * @param mixed $policy
   * @param array<string,int> $counts conteos de CommercialHighlightsAdmin::counts(), si la página ya los tiene
   */
  public static function sections(string $current, string $baseUrl, $policy, array $counts = []): string
  {
    $links = self::links($policy);
    if (count($links) < 2) {
      return '';
    }
    $e = static fn($value): string => PromotionUi::e($value);
    $inTeam = isset(CommercialHighlightsAdmin::TABS[$current]);
    $html = '<nav class="bg-surface-container-lowest p-space-sm rounded-2xl shadow-sm flex flex-wrap items-center gap-2" aria-label="Destacados en portales" data-highlight-sections>';
    foreach ($links as $key => [$label, $icon, $params, , $team]) {
      $active = $key === $current;
      // Entre pestañas de la administración se recarga solo Promoción; lo demás navega por el panel.
      $html .= '<a ' . ($team && $inTeam ? 'data-cpr-nav' : 'data-commercial-tab="inmuebles"') . ' href="' . $e(PromotionUi::url($baseUrl, $params)) . '"' . ($active ? ' aria-current="page"' : '')
        . ' class="px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer ' . ($active ? 'bg-inverse-surface shadow-sm' : 'bg-surface-container hover:bg-surface-container-high') . '">'
        // El color va en el span: los estilos de Promoción ponen `.cpr a { color: inherit }`.
        . '<span class="flex items-center gap-2 ' . ($active ? 'text-on-secondary' : 'text-on-surface') . '"><span class="material-symbols-outlined text-[17px]" aria-hidden="true">' . $e($icon) . '</span><span>' . $e($label) . '</span>'
        . (isset($counts[$key]) ? '<span class="px-2 py-0.5 rounded-full text-label-sm ' . ($active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary') . '">' . $e(number_format((int) $counts[$key])) . '</span>' : '') . '</span></a>';
    }
    return $html . '</nav>';
  }

  /** @param array<string,mixed> $context */
  private static function filtersForm(array $context, string $baseUrl): string
  {
    $filters = $context['filters'];
    $tab = (string) $filters['tab'];
    $e = static fn($value): string => PromotionUi::e($value);
    $field = 'w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all';
    $label = static fn(string $text, string $control): string => '<label class="block space-y-1.5"><span class="block text-[11px] font-bold uppercase tracking-wide text-secondary">' . PromotionUi::e($text) . '</span>' . $control . '</label>';
    $fields = $label('Buscar', '<input type="search" name="dp_q" value="' . $e($filters['q']) . '" maxlength="80" placeholder="' . ($tab === 'cupos' ? 'Nombre, ID, rol o gestión' : 'Código, barrio, ciudad o persona') . '" class="' . $field . '">');
    if (in_array($tab, ['pendientes', 'activos', 'historial'], true)) {
      $options = '<option value="">Todos los portales</option>';
      foreach (CommercialPropertiesRepository::PORTALS as $key => $info) {
        $options .= '<option value="' . $e($key) . '"' . ($filters['portal'] === $key ? ' selected' : '') . '>' . $e($info['label']) . '</option>';
      }
      $fields .= $label('Portal', '<select name="dp_portal" class="' . $field . '">' . $options . '</select>');
      $people = '<option value="">' . ($tab === 'activos' ? 'Todos los consultores/as' : 'Todas las personas') . '</option>';
      foreach ($context['employees'] as $id => $name) {
        $people .= '<option value="' . $e($id) . '"' . ($filters['funcionario'] === (string) $id ? ' selected' : '') . '>' . $e($name) . '</option>';
      }
      $fields .= $label($tab === 'activos' ? 'Consultor/a' : ($tab === 'pendientes' ? 'Lo pidió' : 'Funcionario'), '<select name="dp_funcionario" class="' . $field . '">' . $people . '</select>');
    }
    if ($tab === 'historial') {
      $fields .= $label('Desde', '<input type="date" name="dp_desde" value="' . $e($filters['desde']) . '" class="' . $field . '">');
      $fields .= $label('Hasta', '<input type="date" name="dp_hasta" value="' . $e($filters['hasta']) . '" class="' . $field . '">');
    }
    if ($tab === 'premium') {
      $states = '';
      foreach (['' => 'Todos', 'premium' => 'Premium', 'estandar' => 'Estándar'] as $key => $text) {
        $states .= '<option value="' . $e($key) . '"' . ($filters['premium'] === $key ? ' selected' : '') . '>' . $e($text) . '</option>';
      }
      $fields .= $label('Estado', '<select name="dp_premium" class="' . $field . '">' . $states . '</select>');
    }
    // En Cupos por persona solo se busca a la persona: campo y botones en una fila, como en el panel de portales.
    $single = $tab === 'cupos';
    return '<form data-cpr-filters data-tab="destacados_portales" action="' . $e(PromotionUi::url($baseUrl, ['tab' => 'destacados_portales'])) . '" class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs ' . ($single ? 'flex flex-col sm:flex-row sm:items-end gap-3' : 'space-y-4') . '">'
      . '<input type="hidden" name="dp_tab" value="' . $e($tab) . '">'
      . '<div class="' . ($single ? 'flex-1' : 'grid gap-3 sm:grid-cols-2 lg:grid-cols-4') . '">' . $fields . '</div>'
      . '<div class="flex flex-wrap items-center justify-end gap-2">'
      . '<a data-cpr-nav href="' . $e(PromotionUi::url($baseUrl, ['tab' => 'destacados_portales', 'dp_tab' => $tab])) . '" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold transition-all"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_alt_off</span>Limpiar</a>'
      . '<button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary hover:bg-primary/90 text-white text-xs font-semibold shadow-xs transition-all cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_alt</span>Filtrar</button>'
      . '</div></form>';
  }

  /** @param array<string,mixed> $context */
  private static function pending(array $context, string $baseUrl): string
  {
    $data = $context['data'];
    $top = self::toRemove($context, $baseUrl) . self::pendingPortals($context, $baseUrl);
    if ($data['rows'] === []) {
      return $top . self::empty('task_alt', 'No hay solicitudes por activar', 'Cuando alguien pida destacar un inmueble, aparece aquí para activarlo en el portal.');
    }
    $e = static fn($value): string => PromotionUi::e($value);
    $rows = '';

    foreach ($data['rows'] as $row) {
      $code = (string) ($row['codigo_inmueble'] ?? '');
      $chips = '';
      foreach (['oportunidad' => 'Oportunidad', 'negociable' => 'Negociable'] as $field => $text) {
        if (CommercialPropertiesRepository::isAffirmative($row[$field] ?? '')) {
          $chips .= '<span class="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-surface-container text-on-surface">' . $e($text) . '</span>';
        }
      }
      $action = $context['can_admin']
        ? '<button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-primary hover:bg-primary/90 text-white text-xs font-semibold cursor-pointer" data-highlight-admin-complete="' . $e((string) $row['id']) . '" data-code="' . $e($code) . '" data-portal="' . $e($row['portal_label']) . '" data-requester="' . $e((string) ($row['solicitado_por_nombre'] ?? '')) . '"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">star</span>Marcar como destacado</button>'
        : '';
      $missing = ($row['publicado'] ?? null) === false;
      $site = CommercialPortalListings::portalName((string) ($row['portal'] ?? ''));
      // Con el permiso se marcan varios de una vez; los que no están en el portal no se pueden activar.
      $check = $context['can_admin']
        ? '<td class="pl-4 pr-0 py-3 w-8">' . ($missing ? '' : '<input type="checkbox" class="rounded border-outline-variant text-primary focus:ring-primary" data-highlight-bulk value="' . $e((string) $row['id']) . '" data-code="' . $e($code) . '" data-portal="' . $e($row['portal_label']) . '" aria-label="Elegir el inmueble ' . $e($code) . ' en ' . $e($row['portal_label']) . '">') . '</td>'
        : '';
      $listing = $missing
        ? '<span class="flex items-center gap-1 mt-1 text-[11px] font-semibold text-error"><span class="material-symbols-outlined text-[14px]" aria-hidden="true">error</span>No está publicado en ' . $e($site) . '</span>'
        : ((string) ($row['anuncio'] ?? '') !== '' ? '<a href="' . $e((string) $row['anuncio']) . '" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 mt-1 text-[11px] font-semibold"><span class="text-primary">Ver en ' . $e($site) . '</span><span class="material-symbols-outlined text-[13px] text-primary" aria-hidden="true">open_in_new</span></a>' : '');
      $rows .= '<tr class="border-t border-surface-container align-top">' . $check
        . '<td class="px-4 py-3">' . self::property($code, $row, $baseUrl) . '</td>'
        . '<td class="px-4 py-3"><span class="px-2.5 py-1 rounded-full text-xs font-semibold bg-primary/10 text-primary whitespace-nowrap">' . $e($row['portal_label']) . '</span>' . self::portalDuration((string) ($row['portal'] ?? '')) . $listing . '</td>'
        . '<td class="px-4 py-3"><span class="block text-xs font-semibold">' . $e($row['razon_label']) . '</span><span class="flex flex-wrap gap-1 mt-1">' . $chips . '</span></td>'
        . '<td class="px-4 py-3 text-xs"><span class="block font-semibold">' . $e((string) ($row['solicitado_por_nombre'] ?? '')) . '</span><span class="text-secondary">' . $e(self::date((string) ($row['requested_at'] ?? ''))) . '</span></td>'
        . '<td class="px-4 py-3 text-right">' . $action . '</td></tr>';
    }
    $bulk = $context['can_admin']
      ? '<div class="bg-surface-container-lowest px-4 py-3 rounded-2xl border border-surface-container shadow-xs flex flex-wrap items-center justify-between gap-3">'
        . '<label class="inline-flex items-center gap-2 text-xs font-semibold text-on-surface cursor-pointer"><input type="checkbox" class="rounded border-outline-variant text-primary focus:ring-primary" data-highlight-bulk-all> Elegir todos los de esta página</label>'
        . '<button type="button" disabled class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary hover:bg-primary/90 text-white text-xs font-semibold shadow-xs cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed" data-highlight-bulk-complete><span class="material-symbols-outlined text-[16px]" aria-hidden="true">done_all</span><span data-highlight-bulk-label>Marcar elegidos como destacados</span></button></div>'
      : '';
    $headers = $context['can_admin'] ? ['', 'Inmueble', 'Portal', 'Razón', 'Lo pidió', ''] : ['Inmueble', 'Portal', 'Razón', 'Lo pidió', ''];
    return $top . $bulk . self::table($headers, $rows, 'Confirma solo después de activarlo en el portal: se descuenta el cupo de quien lo pidió y se le avisa.') . self::pager($context, $baseUrl);
  }

  /** Liberados aquí que siguen destacados en el portal: quitarlos allá y confirmarlo. @param array<string,mixed> $context */
  private static function toRemove(array $context, string $baseUrl): string
  {
    $list = is_array($context['to_remove'] ?? null) ? $context['to_remove'] : [];
    if ($list === []) {
      return '';
    }
    $e = static fn($value): string => PromotionUi::e($value);
    $rows = '';
    foreach ($list as $row) {
      $code = (string) $row['codigo_inmueble'];
      $button = static fn(string $action, string $icon, string $text, string $class): string => '<button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold cursor-pointer ' . $class . '" data-highlight-removed="' . $e((string) $row['id']) . '" data-action="' . $action . '" data-code="' . $e($code) . '" data-portal="' . $e($row['portal_label']) . '"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">' . $icon . '</span>' . $text . '</button>';
      $rows .= '<tr class="border-t border-surface-container align-top"><td class="px-4 py-3">' . self::property($code, $row, $baseUrl) . '</td>'
        . '<td class="px-4 py-3"><span class="px-2.5 py-1 rounded-full text-xs font-semibold bg-primary/10 text-primary whitespace-nowrap">' . $e($row['portal_label']) . '</span></td>'
        . '<td class="px-4 py-3 text-xs"><span class="block font-semibold">Cupo de ' . $e((string) $row['solicitado_por_nombre']) . '</span><span class="text-secondary">' . $e((string) $row['razon']) . ' · ' . $e(self::date((string) $row['requested_at'])) . '</span></td>'
        . '<td class="px-4 py-3 text-right"><div class="flex flex-wrap justify-end gap-2">' . ($context['can_admin'] ? $button('quitado', 'done', 'Ya lo quité', 'bg-primary hover:bg-primary/90 text-white') . $button('dejar', 'undo', 'Dejarlo destacado', 'bg-surface-container-low hover:bg-surface-container text-on-surface') : '') . '</div></td></tr>';
    }
    return '<section class="space-y-2" data-highlight-to-remove><h2 class="text-base font-bold text-on-surface">Por retirar del portal <span class="px-2 py-0.5 rounded-full text-xs bg-primary-container text-on-surface">' . $e((string) count($list)) . '</span></h2>'
      . self::table(['Inmueble', 'Portal', 'Quién lo tenía', ''], $rows, 'Se liberaron aquí, pero allá siguen destacados y ocupando el cupo. Quítalos en el portal y confírmalo: hasta entonces nadie puede usar ese cupo.') . '</section>';
  }

  /** Por activar por portal (cada uno filtra la lista) y hasta cuándo hay para no perder los cupos de Finca Raíz. @param array<string,mixed> $context */
  private static function pendingPortals(array $context, string $baseUrl): string
  {
    $summary = is_array($context['by_portal'] ?? null) ? $context['by_portal'] : [];
    if ($summary === []) {
      return '';
    }
    $e = static fn($value): string => PromotionUi::e($value);
    $selected = (string) $context['filters']['portal'];
    $pills = '';
    foreach (['' => ['label' => 'Todos', 'total' => array_sum(array_column($summary, 'total'))]] + $summary as $key => $row) {
      $active = $selected === (string) $key;
      $pills .= '<a data-cpr-nav href="' . $e(PromotionUi::url($baseUrl, ['tab' => 'destacados_portales', 'dp_tab' => 'pendientes'] + ($key !== '' ? ['dp_portal' => (string) $key] : []))) . '"' . ($active ? ' aria-current="true"' : '') . ' class="px-3 py-1.5 rounded-xl text-xs font-semibold transition-all ' . ($active ? 'bg-inverse-surface' : 'bg-surface-container hover:bg-surface-container-high') . '">'
        . '<span class="flex items-center gap-1.5 ' . ($active ? 'text-on-secondary' : 'text-on-surface') . '"><span>' . $e($row['label']) . '</span><span class="px-1.5 py-0.5 rounded-full text-[10px] ' . ($active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary') . '">' . $e(number_format((int) $row['total'])) . '</span></span></a>';
    }
    $losing = array_filter($summary, static fn(array $row): bool => ($row['se_pierde'] ?? null) !== null);
    $warning = '';
    if ($losing !== []) {
      $deadline = min(array_column($losing, 'se_pierde'));
      $days = max(0, (int) ceil(($deadline - time()) / 86400));
      $warning = '<p class="flex items-start gap-2 text-xs text-on-surface"><span class="material-symbols-outlined text-[18px] text-primary shrink-0" aria-hidden="true">schedule</span><span>Finca Raíz renueva sus cupos el <strong>' . $e(CommercialHighlightPeriod::day($deadline)) . '</strong> (' . ($days === 1 ? 'falta 1 día' : 'faltan ' . $days . ' días') . '): lo que no se active antes se pierde. Hay <strong>' . $e((string) array_sum(array_column($losing, 'total'))) . '</strong> por activar allá.</span></p>';
    }
    return '<section class="bg-surface-container-lowest p-4 rounded-2xl border border-surface-container shadow-xs space-y-3" data-highlight-pending-portals><div class="flex flex-wrap gap-2">' . $pills . '</div>' . $warning . '</section>';
  }

  /** Cuánto dura el destacado, debajo del nombre del cupo. */
  private static function portalDuration(string $portal): string
  {
    $duration = CommercialHighlightPeriod::duration($portal);
    return $duration === '' ? '' : '<span class="block text-[11px] text-secondary mt-1">Dura ' . PromotionUi::e($duration) . '</span>';
  }

  /** @param array<string,mixed> $context */
  private static function active(array $context, string $baseUrl): string
  {
    $data = $context['data'];
    // Lo que alguien activó en Proppit sin solicitarlo aquí no descuenta cupo: así se encuentra y se registra.
    $compare = $context['can_admin']
      ? '<section class="bg-surface-container-lowest p-4 rounded-2xl border border-surface-container shadow-xs flex flex-wrap items-center justify-between gap-3"><p class="text-xs text-on-surface max-w-2xl"><strong>¿Alguien activó superdestacados directamente en Proppit?</strong> Compáralos con los de aquí y registra los que falten, para que los cupos cuadren.</p>'
        . '<button type="button" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold cursor-pointer" data-highlight-portal-compare="proppit_promocionados"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">compare_arrows</span>Comparar con Proppit</button></section>'
      : '';
    if ($data['rows'] === []) {
      return $compare . self::empty('star_outline', 'No hay inmuebles destacados', 'Con estos filtros no hay inmuebles públicos destacados en los portales.');
    }
    $e = static fn($value): string => PromotionUi::e($value);
    $rows = '';
    foreach ($data['rows'] as $row) {
      $code = trim((string) ($row['codigo'] ?? ''));
      $portals = '';
      foreach ($row['portals'] as $portal) {
        $portals .= '<span class="inline-flex flex-col px-2.5 py-1 rounded-xl bg-primary/10 text-primary text-xs"><span class="font-semibold whitespace-nowrap">' . $e($portal['label']) . '</span>'
          . ($portal['holder'] !== '' ? '<span class="text-[10px] text-secondary">Cupo de ' . $e($portal['holder']) . '</span>' : '')
          . '<span class="text-[10px] text-secondary">' . ($portal['hasta'] !== null ? 'Hasta el ' . $e(CommercialHighlightPeriod::day((int) $portal['hasta'])) : 'No vence') . '</span></span>';
      }
      $release = $context['can_admin'] && $row['portals'] !== []
        ? '<button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold cursor-pointer" data-commercial-release-highlight="' . $e($code) . '" data-portals="' . $e((string) json_encode(array_map(static fn(array $p): array => ['key' => $p['key'], 'label' => $p['label']], $row['portals']), JSON_UNESCAPED_UNICODE)) . '"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">star_half</span>Liberar</button>'
        : '';
      $since = is_numeric($row['fecha_destacado'] ?? null) && (int) $row['fecha_destacado'] > 0 ? date('d/m/Y', (int) $row['fecha_destacado']) : '';
      $rows .= '<tr class="border-t border-surface-container align-top">'
        . '<td class="px-4 py-3">' . self::property($code, $row, $baseUrl) . '</td>'
        . '<td class="px-4 py-3"><div class="flex flex-wrap gap-1.5">' . ($portals !== '' ? $portals : '<span class="text-xs text-secondary">Destacado sin portal marcado</span>') . '</div></td>'
        . '<td class="px-4 py-3 text-xs font-semibold">' . $e((string) ($row['funcionario'] ?? '')) . '</td>'
        . '<td class="px-4 py-3 text-xs"><span class="block">' . $e($since) . '</span>' . ($row['razon'] !== '' ? '<span class="text-secondary">' . $e($row['razon']) . '</span>' : '') . ($row['veces'] > 1 ? '<span class="block text-secondary">' . $e((string) $row['veces']) . ' veces destacado</span>' : '') . '</td>'
        . '<td class="px-4 py-3 text-right">' . $release . '</td></tr>';
    }
    return $compare . self::table(['Inmueble', 'Portales activos', 'Consultor/a', 'Desde', ''], $rows, 'Finca Raíz y Ciencuadras terminan solos al cumplir su tiempo. Liberar quita el destacado antes y le avisa a quien tenía el cupo; retíralo también del portal.') . self::pager($context, $baseUrl);
  }

  /**
   * Cupos por persona, como «Administración de cupos» del panel de portales: resumen general, una tarjeta por portal con
   * su barra (asignados de su límite), el buscador y la tabla por persona.
   * @param array<string,mixed> $context
   */
  private static function quotas(array $context, string $baseUrl): string
  {
    $data = $context['data'];
    $e = static fn($value): string => PromotionUi::e($value);
    $portals = $data['portals'];
    $sum = static fn(string $field): int => array_sum(array_map(static fn(array $portal): int => (int) ($portal[$field] ?? 0), $portals));
    $limited = array_filter($portals, static fn(array $portal): bool => (int) $portal['limit'] > 0);
    $unlimited = count($portals) - count($limited);
    $over = $sum('over');
    $tiles = [
      ['Límite general', $limited === [] ? 'Sin límite' : number_format(array_sum(array_map(static fn(array $portal): int => (int) $portal['limit'], $limited))), $limited !== [] && $unlimited > 0 ? $unlimited . ' portal(es) sin límite' : 'Suma de los portales', 'bg-surface-container-low', 'text-on-surface'],
      ['Asignados', number_format($sum('assigned')), 'Cupos repartidos a personas', 'bg-surface-container', 'text-on-surface'],
      ['Usados', number_format($sum('used')), 'Gastados en el mes del plan o activos en Proppit', 'bg-primary/10', 'text-primary'],
      ['Pendientes', number_format($sum('pending')), 'Solicitudes por activar', 'bg-tertiary-fixed/60', 'text-on-tertiary-fixed-variant'],
      ['Disponibles asignados', number_format($sum('available')), 'Asignados que nadie ha usado', 'bg-secondary-fixed/60', 'text-on-secondary-fixed-variant'],
      ['Sin asignar', $limited === [] ? '—' : number_format(array_sum(array_map(static fn(array $portal): int => (int) ($portal['unassigned'] ?? 0), $limited))), 'Del límite, sin repartir', 'bg-surface-container-low', 'text-on-surface'],
      ['Excedidos', number_format($over), 'En uso por encima de sus cupos', $over > 0 ? 'bg-error-container' : 'bg-surface-container-low', $over > 0 ? 'text-on-error-container' : 'text-on-surface'],
    ];
    $tileHtml = '';
    foreach ($tiles as [$label, $value, $hint, $bg, $text]) {
      $tileHtml .= '<div class="rounded-2xl p-3.5 ' . $bg . '"><span class="block text-[11px] font-semibold ' . $text . '">' . $e($label) . '</span>'
        . '<strong class="block text-2xl font-bold ' . $text . '">' . $e($value) . '</strong><span class="block text-[10px] text-secondary leading-tight">' . $e($hint) . '</span></div>';
    }
    $limitsButton = ($context['can_limits'] ?? false)
      ? '<button type="button" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary hover:bg-primary/90 text-white text-xs font-semibold shadow-xs cursor-pointer self-start" data-commercial-config-open="destacados"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">tune</span>Editar límites generales</button>'
      : '';
    $html = '<section class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs space-y-4" data-highlight-quota-board>'
      . '<div class="flex flex-col lg:flex-row lg:items-start justify-between gap-3"><div class="flex items-start gap-3"><span class="w-10 h-10 rounded-xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[22px]" aria-hidden="true">donut_large</span></span>'
      . '<div><h2 class="text-base font-bold text-on-surface">Administración de cupos</h2>'
      . '<p class="text-xs text-secondary mt-0.5 max-w-3xl">Lo disponible de cada persona es <strong>asignados − usados − pendientes</strong>. En Finca Raíz y Ciencuadras cada activación gasta un cupo del mes, aunque el destacado ya haya terminado. Si el portal tiene límite general, la suma de los cupos asignados no puede pasarlo. Para cambiar los cupos de alguien usa <strong>Cupos</strong> en su fila.</p></div></div>'
      . $limitsButton . '</div>'
      . '<div class="grid gap-2.5 grid-cols-2 sm:grid-cols-4 xl:grid-cols-7">' . $tileHtml . '</div>'
      . self::portalCards($portals)
      . '</section>';
    $html .= self::filtersForm($context, $baseUrl);
    if ($data['employees'] === []) {
      return $html . self::empty('group_off', $context['filters']['q'] !== '' ? 'Nadie coincide con la búsqueda' : 'No hay personas con cupos', 'Solo tienen cupos de destacados las personas activas de los cargos comerciales.');
    }
    $rows = '';
    foreach ($data['employees'] as $person) {
      $values = [];
      $chips = '';
      $personOver = 0;
      foreach ($person['portals'] as $key => $portal) {
        $values[$key] = ['label' => $portal['label'], 'assigned' => $portal['assigned'], 'in_use' => $portal['used'] + $portal['pending']];
        $personOver += (int) $portal['over'];
        if ($portal['assigned'] > 0 || $portal['used'] + $portal['pending'] > 0) {
          $chips .= '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold ' . ($portal['over'] > 0 ? 'bg-error-container text-on-error-container' : 'bg-surface-container text-on-surface') . '" title="Usados ' . $e((string) $portal['used']) . ' · Pendientes ' . $e((string) $portal['pending']) . ' · Disponibles ' . $e((string) $portal['available']) . '">'
            . $e($portal['label']) . ' <strong>' . $e(($portal['used'] + $portal['pending']) . '/' . $portal['assigned']) . '</strong></span>';
        }
      }
      $totals = $person['totals'];
      $edit = $context['can_admin']
        ? '<button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold cursor-pointer" data-highlight-admin-quotas="' . $e($person['id_empleado']) . '" data-name="' . $e($person['nombre']) . '" data-quotas="' . $e((string) json_encode($values, JSON_UNESCAPED_UNICODE)) . '"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">edit</span>Cupos</button>'
        : '';
      $number = static fn(int $value, string $class = 'text-on-surface'): string => '<td class="px-3 py-3 text-sm text-center font-semibold whitespace-nowrap ' . $class . '">' . PromotionUi::e((string) $value) . '</td>';
      $rows .= '<tr class="border-t border-surface-container align-top"><td class="px-4 py-3 min-w-[240px]"><span class="block text-sm font-semibold">' . $e($person['nombre']) . '</span><span class="block text-xs text-secondary">' . $e(trim($person['rol'] . ($person['gestion'] !== '' ? ' · ' . $person['gestion'] : ''))) . '</span>'
        . ($chips !== '' ? '<span class="mt-1.5 flex flex-wrap gap-1">' . $chips . '</span>' : '<span class="block mt-1 text-[11px] text-secondary">Sin cupos asignados</span>') . '</td>'
        . $number((int) $totals['assigned']) . $number((int) $totals['used']) . $number((int) $totals['pending']) . $number((int) $totals['available'], 'text-primary')
        . $number($personOver, $personOver > 0 ? 'text-error' : 'text-secondary') . '<td class="px-4 py-3 text-right">' . $edit . '</td></tr>';
    }
    return $html . self::table(['Funcionario', 'Asignados', 'Usados', 'Pendientes', 'Disponibles', 'Exceso', 'Acción'], $rows, 'Cada portal muestra en uso (usados + pendientes) / cupos asignados. En rojo, quien tiene más en uso que cupos.');
  }

  /**
   * Una tarjeta por portal con su barra: asignados de su límite general (o en uso de lo asignado si no tiene límite) y
   * usados, pendientes, disponibles y libres. También la usa Inmuebles › Mis solicitudes de destacado.
   * @param array<string,array<string,mixed>> $portals CommercialHighlightsAdmin::quotaBoard()['portals']
   */
  public static function portalCards(array $portals): string
  {
    $e = static fn($value): string => PromotionUi::e($value);
    $stat = static fn(string $label, string $value, string $class = 'text-on-surface'): string => '<div><span class="block text-[10px] text-secondary">' . PromotionUi::e($label) . '</span><span class="block text-sm font-bold ' . $class . '">' . PromotionUi::e($value) . '</span></div>';
    $cards = '';
    foreach ($portals as $key => $portal) {
      $note = CommercialHighlightPeriod::note((string) $key, time());
      $real = array_key_exists('portal_free', $portal) && $portal['portal_free'] !== null ? (int) $portal['portal_free'] : null;
      $limit = (int) $portal['limit'];
      $assigned = (int) $portal['assigned'];
      $base = $limit > 0 ? $limit : $assigned;
      $filled = $limit > 0 ? $assigned : (int) $portal['used'] + (int) $portal['pending'];
      $percent = $base > 0 ? (int) min(100, round($filled * 100 / $base)) : 0;
      $caption = $limit > 0 ? '<strong>' . $e((string) $assigned) . '</strong> asignados de ' . $e((string) $limit) : '<strong>' . $e((string) $assigned) . '</strong> asignados · sin límite general';
      $cards .= '<article class="rounded-2xl border border-surface-container bg-surface-container-lowest p-3.5 space-y-2.5">'
        . '<div class="flex items-start justify-between gap-2"><div><h3 class="text-sm font-bold text-on-surface">' . $e($portal['label']) . '</h3><p class="text-[11px] text-secondary">' . $caption . '</p></div>'
        . '<span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-surface-container text-on-surface">' . $e($percent . '%') . '</span></div>'
        . '<div class="h-1.5 rounded-full bg-surface-container overflow-hidden" role="presentation"><div class="h-full rounded-full ' . ((int) ($portal['over'] ?? 0) > 0 ? 'bg-error' : 'bg-inverse-surface') . '" style="width:' . $percent . '%"></div></div>'
        . '<div class="grid grid-cols-4 gap-1 text-center">' . $stat('Usados', (string) $portal['used']) . $stat('Pend.', (string) $portal['pending']) . $stat('Disp.', (string) ($portal['available'] ?? 0), 'text-primary') . $stat('Libres', $portal['unassigned'] === null ? '—' : (string) $portal['unassigned']) . '</div>'
        . ($real !== null ? '<p class="text-[11px] font-semibold ' . ($real === 0 ? 'text-error' : 'text-on-surface') . '">' . ($real === 0 ? 'Sin cupos libres en el portal' : 'Quedan ' . $e((string) $real) . ' por pedir en el portal') . '</p>' : '')
        . ($note !== '' ? '<p class="text-[11px] text-secondary leading-snug">' . $e($note) . '</p>' : '')
        . '</article>';
    }
    return '<div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">' . $cards . '</div>';
  }

  /** @param array<string,mixed> $context */
  private static function history(array $context, string $baseUrl): string
  {
    $data = $context['data'];
    if ($data['rows'] === []) {
      return self::empty('history', 'Sin destacados en el historial', 'Con estos filtros no hay destacados registrados.');
    }
    $e = static fn($value): string => PromotionUi::e($value);
    $rows = '';
    foreach ($data['rows'] as $row) {
      $code = (string) ($row['id_inmueble'] ?? '');
      $chips = '';
      foreach (['oportunidad' => 'Oportunidad', 'negociable' => 'Negociable'] as $field => $text) {
        if (CommercialPropertiesRepository::isAffirmative($row[$field] ?? '')) {
          $chips .= '<span class="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-surface-container text-on-surface">' . $e($text) . '</span>';
        }
      }
      $rows .= '<tr class="border-t border-surface-container align-top">'
        . '<td class="px-4 py-3 text-xs whitespace-nowrap">' . $e(is_numeric($row['fecha'] ?? null) ? date('d/m/Y H:i', (int) $row['fecha']) : self::date((string) ($row['fecha'] ?? ''))) . '</td>'
        . '<td class="px-4 py-3">' . self::property($code, $row, $baseUrl) . '</td>'
        . '<td class="px-4 py-3 text-xs">' . $e(implode(', ', $row['portals'])) . '</td>'
        . '<td class="px-4 py-3 text-xs font-semibold">' . $e((string) ($row['empleado'] ?? '')) . '</td>'
        . '<td class="px-4 py-3 text-xs"><span class="block">' . $e((string) ($row['observacion_destacado'] ?? '')) . '</span><span class="flex flex-wrap gap-1 mt-1">' . $chips . '</span></td>'
        . '<td class="px-4 py-3 text-xs text-center">' . $e((string) (int) ($row['veces_destacado'] ?? 0)) . '</td></tr>';
    }
    return self::table(['Fecha', 'Inmueble', 'Portales', 'Funcionario', 'Razón', 'Veces'], $rows, 'Cada vez que un inmueble quedó destacado. El cupo es de quien aparece aquí.') . self::pager($context, $baseUrl);
  }

  /** @param array<string,mixed> $context */
  private static function premium(array $context, string $baseUrl): string
  {
    $data = $context['data'];
    if ($data['rows'] === []) {
      return self::empty('workspace_premium', 'No hay inmuebles para Premium', 'Pueden ser Premium los inmuebles públicos de estratos 4, 5 y 6.');
    }
    $e = static fn($value): string => PromotionUi::e($value);
    $rows = '';
    foreach ($data['rows'] as $row) {
      $code = trim((string) ($row['codigo'] ?? ''));
      $premium = (bool) $row['es_premium'];
      $toggle = $context['can_admin']
        ? '<button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl ' . ($premium ? 'bg-surface-container-low hover:bg-surface-container text-on-surface' : 'bg-primary hover:bg-primary/90 text-white') . ' text-xs font-semibold cursor-pointer" data-highlight-admin-premium="' . $e($code) . '" data-enable="' . ($premium ? 'No' : 'Si') . '"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">' . ($premium ? 'remove_moderator' : 'workspace_premium') . '</span>' . ($premium ? 'Retirar Premium' : 'Marcar Premium') . '</button>'
        : '';
      $reports = '<button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold cursor-pointer" data-highlight-admin-reports="' . $e($code) . '"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">fact_check</span>Reportes (' . $e((string) $row['reportes']) . ')</button>';
      $rows .= '<tr class="border-t border-surface-container align-top">'
        . '<td class="px-4 py-3">' . self::property($code, $row, $baseUrl) . '</td>'
        . '<td class="px-4 py-3 text-xs text-center">' . $e((string) ($row['estrato'] ?? '')) . '</td>'
        . '<td class="px-4 py-3 text-xs font-semibold">' . $e((string) ($row['funcionario'] ?? '')) . '</td>'
        . '<td class="px-4 py-3"><span class="px-2.5 py-1 rounded-full text-xs font-semibold ' . ($premium ? 'bg-inverse-surface text-on-secondary' : 'bg-surface-container text-on-surface') . '">' . ($premium ? 'Premium' : 'Estándar') . '</span></td>'
        . '<td class="px-4 py-3"><div class="flex flex-wrap justify-end gap-1.5">' . $reports . $toggle . '</div></td></tr>';
    }
    return self::table(['Inmueble', 'Estrato', 'Consultor/a', 'Estado', ''], $rows, 'Premium marca el inmueble también en la web. A los Premium se les registra la actividad (visitas, promoción, retoques) en Reportes.') . self::pager($context, $baseUrl);
  }

  /** Código con enlace a la ficha en Inmuebles, tipo y barrio. @param array<string,mixed> $row */
  private static function property(string $code, array $row, string $baseUrl): string
  {
    $e = static fn($value): string => PromotionUi::e($value);
    $place = trim(implode(' en ', array_filter([trim((string) ($row['tipo_inmueble'] ?? '')), trim((string) ($row['barrio'] ?? ''))])));
    $city = trim((string) ($row['ciudad'] ?? ''));
    return '<a class="text-sm font-bold hover:underline" data-commercial-tab="inmuebles" href="' . $e(PromotionUi::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'todos', 'busqueda' => $code])) . '"><span class="text-primary">#' . $e($code) . '</span></a>'
      . ($place !== '' || $city !== '' ? '<span class="block text-xs text-secondary">' . $e(trim($place . ($city !== '' ? ', ' . $city : ''), ', ')) . '</span>' : '');
  }

  /** @param list<string> $headers */
  private static function table(array $headers, string $rows, string $hint, bool $compact = false): string
  {
    $head = '';
    foreach ($headers as $header) {
      $head .= '<th scope="col" class="' . ($compact ? 'px-3 py-3 text-center text-[10px] leading-tight' : 'px-4 py-3 text-left text-[11px] whitespace-nowrap') . ' font-bold uppercase tracking-wide text-secondary">' . PromotionUi::e($header) . '</th>';
    }
    return '<section class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs overflow-hidden">'
      . '<p class="px-4 py-3 text-xs text-secondary border-b border-surface-container">' . PromotionUi::e($hint) . '</p>'
      . '<div class="overflow-x-auto"><table class="w-full min-w-[720px]"><thead class="bg-surface-container-low"><tr>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
  }

  private static function empty(string $icon, string $title, string $text): string
  {
    return '<div class="bg-surface-container-lowest rounded-2xl border border-surface-container p-10 text-center space-y-2">'
      . '<span class="material-symbols-outlined text-[40px] text-secondary" aria-hidden="true">' . PromotionUi::e($icon) . '</span>'
      . '<h3 class="text-base font-bold text-on-surface">' . PromotionUi::e($title) . '</h3>'
      . ($text !== '' ? '<p class="text-sm text-secondary max-w-md mx-auto">' . PromotionUi::e($text) . '</p>' : '') . '</div>';
  }

  /** @param array<string,mixed> $context */
  private static function pager(array $context, string $baseUrl): string
  {
    $data = $context['data'];
    $page = (int) $data['page'];
    $pages = (int) $data['pages'];
    if ($pages <= 1) {
      return '';
    }
    $filters = $context['filters'];
    $params = ['tab' => 'destacados_portales', 'dp_tab' => $filters['tab'], 'dp_portal' => $filters['portal'], 'dp_funcionario' => $filters['funcionario'], 'dp_q' => $filters['q'], 'dp_desde' => $filters['desde'], 'dp_hasta' => $filters['hasta'], 'dp_premium' => $filters['premium']];
    $link = static fn(int $target, string $text): string => '<a data-cpr-nav href="' . PromotionUi::e(PromotionUi::url($baseUrl, $params + ['dp_pag' => $target])) . '" class="px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold">' . PromotionUi::e($text) . '</a>';
    return '<nav class="flex items-center justify-between gap-2" aria-label="Páginas">'
      . ($page > 1 ? $link($page - 1, 'Anterior') : '<span></span>')
      . '<span class="text-xs text-secondary">Página ' . $page . ' de ' . $pages . ' · ' . number_format((int) $data['total']) . ' en total</span>'
      . ($page < $pages ? $link($page + 1, 'Siguiente') : '<span></span>') . '</nav>';
  }

  private static function date(string $value): string
  {
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/', $value, $m) === 1 ? $m[3] . '/' . $m[2] . '/' . $m[1] . (isset($m[4]) ? ' ' . $m[4] . ':' . $m[5] : '') : $value;
  }

  /** Promoción › Dashboard portales: el panel de portales (con su propio usuario y contraseña) para revisar su actividad. */
  public static function dashboard(): string
  {
    $e = static fn($value): string => PromotionUi::e($value);
    return '<div class="space-y-6 text-on-surface">'
      . '<div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs">'
      . '<div class="flex items-start gap-4"><div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">dashboard</span></div>'
      . '<div><h1 class="text-xl sm:text-2xl font-bold text-on-surface">Dashboard portales</h1>'
      . '<p class="text-sm text-secondary mt-1 max-w-3xl">El panel de portales muestra la publicación y la actividad de los inmuebles en Finca Raíz, Ciencuadras, Mercado Libre y Proppit. Se entra con tu usuario y contraseña de funcionario. Los destacados ya se administran aquí, en Destacados en portales.</p></div></div>'
      . '<a href="' . $e(CommercialHighlights::PORTALS_DASHBOARD_URL) . '" target="_blank" rel="noopener noreferrer" class="inline-flex items-center px-4 py-2 rounded-xl bg-primary hover:bg-primary/90 text-xs font-semibold shadow-xs self-start lg:self-center shrink-0"><span class="flex items-center gap-1.5 text-white"><span class="material-symbols-outlined text-[17px]" aria-hidden="true">open_in_new</span>Abrir el panel de portales</span></a>'
      . '</div></div>';
  }
}
