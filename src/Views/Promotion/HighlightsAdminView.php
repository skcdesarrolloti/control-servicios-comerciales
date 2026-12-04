<?php

declare(strict_types=1);

namespace SCM\Views\Promotion;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialHighlights;
use SCM\Commercial\CommercialHighlightsAdmin;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Core\Database;

/**
 * Promoción › Destacados en portales: la administración de destacados traída del panel de portales (portales-sucasa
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
      'can_admin' => $policy->canAct('destacados_administrar'),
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
      . ($context['can_admin'] ? '' : '<span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low text-secondary text-xs font-semibold self-start lg:self-center"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">visibility</span>Solo consulta</span>')
      . '</div>';

    $html .= '<nav class="bg-surface-container-lowest p-space-sm rounded-2xl shadow-sm flex flex-wrap items-center gap-2" aria-label="Destacados en portales">';
    foreach (CommercialHighlightsAdmin::TABS as $key => [$label, $icon]) {
      $active = $key === $tab;
      $html .= '<a data-cpr-nav href="' . $e(PromotionUi::url($baseUrl, ['tab' => 'destacados_portales', 'dp_tab' => $key])) . '"' . ($active ? ' aria-current="page"' : '')
        . ' class="px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer ' . ($active ? 'bg-inverse-surface shadow-sm' : 'bg-surface-container hover:bg-surface-container-high') . '">'
        // El color va en el span: los estilos de Promoción ponen `.cpr a { color: inherit }`.
        . '<span class="flex items-center gap-2 ' . ($active ? 'text-on-secondary' : 'text-on-surface') . '"><span class="material-symbols-outlined text-[17px]" aria-hidden="true">' . $e($icon) . '</span><span>' . $e($label) . '</span>'
        . '<span class="px-2 py-0.5 rounded-full text-label-sm ' . ($active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary') . '">' . $e(number_format((int) ($counts[$key] ?? 0))) . '</span></span></a>';
    }
    $html .= '</nav>';
    $html .= self::filtersForm($context, $baseUrl);
    $html .= '<div class="cpr-live" data-cpr-live role="status" aria-live="polite"></div>';

    if ($context['error'] !== '') {
      return $html . self::empty('error', $context['error'], '') . '</div>';
    }
    $html .= match ($tab) {
      'activos' => self::active($context, $baseUrl),
      'cupos' => self::quotas($context),
      'historial' => self::history($context, $baseUrl),
      'premium' => self::premium($context, $baseUrl),
      default => self::pending($context, $baseUrl),
    };
    return $html . '</div>';
  }

  /** @param array<string,mixed> $context */
  private static function filtersForm(array $context, string $baseUrl): string
  {
    $filters = $context['filters'];
    $tab = (string) $filters['tab'];
    $e = static fn($value): string => PromotionUi::e($value);
    $field = 'w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all';
    $label = static fn(string $text, string $control): string => '<label class="block space-y-1.5"><span class="block text-[11px] font-bold uppercase tracking-wide text-secondary">' . PromotionUi::e($text) . '</span>' . $control . '</label>';
    $fields = $label('Buscar', '<input type="search" name="dp_q" value="' . $e($filters['q']) . '" maxlength="80" placeholder="' . ($tab === 'cupos' ? 'Nombre, rol o gestión' : 'Código, barrio, ciudad o persona') . '" class="' . $field . '">');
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
    return '<form data-cpr-filters data-tab="destacados_portales" action="' . $e(PromotionUi::url($baseUrl, ['tab' => 'destacados_portales'])) . '" class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs space-y-4">'
      . '<input type="hidden" name="dp_tab" value="' . $e($tab) . '">'
      . '<div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">' . $fields . '</div>'
      . '<div class="flex flex-wrap items-center justify-end gap-2">'
      . '<a data-cpr-nav href="' . $e(PromotionUi::url($baseUrl, ['tab' => 'destacados_portales', 'dp_tab' => $tab])) . '" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold transition-all"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_alt_off</span>Limpiar</a>'
      . '<button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary hover:bg-primary/90 text-white text-xs font-semibold shadow-xs transition-all cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_alt</span>Filtrar</button>'
      . '</div></form>';
  }

  /** @param array<string,mixed> $context */
  private static function pending(array $context, string $baseUrl): string
  {
    $data = $context['data'];
    if ($data['rows'] === []) {
      return self::empty('task_alt', 'No hay solicitudes por activar', 'Cuando alguien pida destacar un inmueble, aparece aquí para activarlo en el portal.');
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
      $rows .= '<tr class="border-t border-surface-container align-top">'
        . '<td class="px-4 py-3">' . self::property($code, $row, $baseUrl) . '</td>'
        . '<td class="px-4 py-3"><span class="px-2.5 py-1 rounded-full text-xs font-semibold bg-primary/10 text-primary whitespace-nowrap">' . $e($row['portal_label']) . '</span></td>'
        . '<td class="px-4 py-3"><span class="block text-xs font-semibold">' . $e($row['razon_label']) . '</span><span class="flex flex-wrap gap-1 mt-1">' . $chips . '</span></td>'
        . '<td class="px-4 py-3 text-xs"><span class="block font-semibold">' . $e((string) ($row['solicitado_por_nombre'] ?? '')) . '</span><span class="text-secondary">' . $e(self::date((string) ($row['requested_at'] ?? ''))) . '</span></td>'
        . '<td class="px-4 py-3 text-right">' . $action . '</td></tr>';
    }
    return self::table(['Inmueble', 'Portal', 'Razón', 'Lo pidió', ''], $rows, 'Confirma solo después de activarlo en el portal: se descuenta el cupo de quien lo pidió y se le avisa.') . self::pager($context, $baseUrl);
  }

  /** @param array<string,mixed> $context */
  private static function active(array $context, string $baseUrl): string
  {
    $data = $context['data'];
    if ($data['rows'] === []) {
      return self::empty('star_outline', 'No hay inmuebles destacados', 'Con estos filtros no hay inmuebles públicos destacados en los portales.');
    }
    $e = static fn($value): string => PromotionUi::e($value);
    $rows = '';
    foreach ($data['rows'] as $row) {
      $code = trim((string) ($row['codigo'] ?? ''));
      $portals = '';
      foreach ($row['portals'] as $portal) {
        $portals .= '<span class="inline-flex flex-col px-2.5 py-1 rounded-xl bg-primary/10 text-primary text-xs"><span class="font-semibold whitespace-nowrap">' . $e($portal['label']) . '</span>'
          . ($portal['holder'] !== '' ? '<span class="text-[10px] text-secondary">Cupo de ' . $e($portal['holder']) . '</span>' : '') . '</span>';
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
    return self::table(['Inmueble', 'Portales activos', 'Consultor/a', 'Desde', ''], $rows, 'Liberar quita el destacado del portal elegido en el panel y le avisa a quien tenía el cupo; retíralo también del portal.') . self::pager($context, $baseUrl);
  }

  /** @param array<string,mixed> $context */
  private static function quotas(array $context): string
  {
    $data = $context['data'];
    $e = static fn($value): string => PromotionUi::e($value);
    $cards = '';
    foreach ($data['portals'] as $portal) {
      $limit = (int) $portal['limit'];
      $cards .= '<article class="bg-surface-container-lowest rounded-2xl border border-surface-container p-4 space-y-2">'
        . '<h3 class="text-sm font-bold text-on-surface">' . $e($portal['label']) . '</h3>'
        . '<dl class="grid grid-cols-2 gap-x-3 gap-y-1 text-xs">'
        . '<dt class="text-secondary">Límite</dt><dd class="font-semibold text-right">' . ($limit > 0 ? $e((string) $limit) : 'Sin límite') . '</dd>'
        . '<dt class="text-secondary">Asignados</dt><dd class="font-semibold text-right">' . $e((string) $portal['assigned']) . '</dd>'
        . '<dt class="text-secondary">Activos</dt><dd class="font-semibold text-right">' . $e((string) $portal['used']) . '</dd>'
        . '<dt class="text-secondary">Pendientes</dt><dd class="font-semibold text-right">' . $e((string) $portal['pending']) . '</dd>'
        . ($portal['unassigned'] !== null ? '<dt class="text-secondary">Sin repartir</dt><dd class="font-bold text-right text-primary">' . $e((string) $portal['unassigned']) . '</dd>' : '')
        . '</dl></article>';
    }
    $html = '<section class="space-y-3"><div class="flex flex-wrap items-end justify-between gap-2"><div><h2 class="text-base font-bold text-on-surface">Cupos por portal</h2>'
      . '<p class="text-xs text-secondary">El límite general de cada portal se cambia en Configuración › Inmuebles › Cupos de destacados. Con límite, la suma de los cupos asignados no puede pasarlo.</p></div></div>'
      . '<div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">' . $cards . '</div></section>';
    if ($data['employees'] === []) {
      return $html . self::empty('group_off', 'No hay personas con cupos', 'Solo tienen cupos de destacados las personas activas de los cargos comerciales.');
    }
    $head = ['Persona'];
    foreach (CommercialPropertiesRepository::PORTALS as $info) {
      $head[] = (string) $info['label'];
    }
    $head[] = 'Total';
    $head[] = '';
    $rows = '';
    foreach ($data['employees'] as $person) {
      $cells = '';
      $values = [];
      foreach ($person['portals'] as $key => $portal) {
        $values[$key] = ['label' => $portal['label'], 'assigned' => $portal['assigned'], 'in_use' => $portal['used'] + $portal['pending']];
        $cells .= '<td class="px-3 py-3 text-xs text-center whitespace-nowrap' . ($portal['over'] > 0 ? ' text-rose-700 font-bold' : '') . '" title="Activos ' . $e((string) $portal['used']) . ' · Pendientes ' . $e((string) $portal['pending']) . ' · Sin asignar ' . $e((string) $portal['available']) . '">'
          . ($portal['assigned'] === 0 && $portal['used'] + $portal['pending'] === 0 ? '<span class="text-secondary">—</span>' : $e(($portal['used'] + $portal['pending']) . ' / ' . $portal['assigned'])) . '</td>';
      }
      $edit = $context['can_admin']
        ? '<button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold cursor-pointer" data-highlight-admin-quotas="' . $e($person['id_empleado']) . '" data-name="' . $e($person['nombre']) . '" data-quotas="' . $e((string) json_encode($values, JSON_UNESCAPED_UNICODE)) . '"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">edit</span>Cupos</button>'
        : '';
      $rows .= '<tr class="border-t border-surface-container align-top"><td class="px-4 py-3 min-w-[160px]"><span class="block text-sm font-semibold">' . $e($person['nombre']) . '</span><span class="text-xs text-secondary">' . $e(trim($person['rol'] . ($person['gestion'] !== '' ? ' · ' . $person['gestion'] : ''))) . '</span></td>'
        . $cells . '<td class="px-3 py-3 text-xs text-center font-bold whitespace-nowrap">' . $e(($person['totals']['used'] + $person['totals']['pending']) . ' / ' . $person['totals']['assigned']) . '</td><td class="px-4 py-3 text-right">' . $edit . '</td></tr>';
    }
    return $html . self::table($head, $rows, 'En uso (activos + pendientes) / cupos asignados de cada persona. En rojo, quien tiene más en uso que cupos.', true);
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
