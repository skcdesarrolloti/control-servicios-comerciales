<?php

declare(strict_types=1);

namespace SCM\Views\Promotion;

use SCM\Commercial\Attribution\CampaignCosts;
use SCM\Commercial\Attribution\MarketingCampaigns;
use SCM\Commercial\Attribution\MarketingPieces;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Medios\MedioCatalog;
use SCM\Commercial\Medios\TaskReferrals;
use SCM\Commercial\Tools\UtmLinkBuilder;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Promoción › Campañas y resultados: el catálogo de campañas, lo que costaron según sus facturas y qué negocios salieron de
 * cada una. Los resultados los calcula Reportes (reportes/mercadeo/campanas) y se piden al abrir su pestaña; aquí no se
 * vuelve a contar nada. Crear campañas y registrar gasto pide atribucion_gestionar.
 */
final class AttributionView
{
  public const ACTION = 'atribucion_gestionar';
  private const TABS = ['campanas' => 'Campañas', 'publicaciones' => 'Publicaciones', 'gasto' => 'Gasto', 'resultados' => 'Resultados', 'referidos' => 'Referidos por verificar'];
  private const MONTHS = ['1' => 'Enero', '2' => 'Febrero', '3' => 'Marzo', '4' => 'Abril', '5' => 'Mayo', '6' => 'Junio', '7' => 'Julio', '8' => 'Agosto', '9' => 'Septiembre', '10' => 'Octubre', '11' => 'Noviembre', '12' => 'Diciembre'];

  /** @param array<string,mixed> $input @return array<string,mixed> */
  public static function context(array $input, CommercialAccessPolicy $policy, Database $db, Settings $settings, ?string $today = null): array
  {
    $today ??= date('Y-m-d');
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';
    $tabs = self::TABS;
    if (!$policy->canAct(TaskReferrals::ACTION)) unset($tabs['referidos']);
    $tab = isset($tabs[$text('pr_vista')]) ? $text('pr_vista') : 'campanas';
    $year = preg_match('/^20\d{2}$/', $text('pr_anio')) === 1 ? min((int) $text('pr_anio'), (int) substr($today, 0, 4) + 1) : (int) substr($today, 0, 4);
    $campaigns = (new MarketingCampaigns($db, $settings))->all();
    $people = array_column($db->getResults('SELECT id_empleado, nombre FROM `' . $db->table('jet_cct_funcionarios') . "` WHERE activo = 'Si' ORDER BY nombre"), 'nombre', 'id_empleado');
    $costs = $tab === 'gasto' ? (new CampaignCosts($db, $settings))->year($year, true) : [];
    $extra = ['tabs' => $tabs, 'publicaciones' => $tab === 'publicaciones' ? (new MarketingPieces($db, $settings))->all() : [], 'referidos' => $tab === 'referidos' ? (new TaskReferrals($db))->pending() : []];
    return $extra + ['vista' => $tab, 'anio' => $year, 'hoy' => $today, 'campanas' => $campaigns, 'personas' => $people, 'gastos' => $costs, 'puede' => $policy->canAct(self::ACTION),
      'medios' => array_column((new MedioCatalog($db, $settings))->all(), 'nombre', 'slug'), 'linea' => $text('pr_linea'), 'mes' => $text('pr_mes'), 'campana' => $text('pr_campana'), 'publico' => $text('pr_publico')];
  }

  /** @param array<string,mixed> $c */
  public static function render(array $c, string $baseUrl): string
  {
    $tabs = '';
    foreach ($c['tabs'] as $key => $label) {
      $tabs .= '<a class="cpr-tab' . ($key === $c['vista'] ? ' is-active' : '') . '" data-cpr-nav href="' . PromotionUi::e(PromotionUi::url($baseUrl, ['tab' => 'atribucion', 'pr_vista' => $key, 'pr_anio' => $c['anio']])) . '"' . ($key === $c['vista'] ? ' aria-current="page"' : '') . '>' . $label . '</a>';
    }
    $actions = '';
    if ($c['puede'] && $c['vista'] === 'campanas') $actions = self::button('campana', 'add', 'Nueva campaña');
    if ($c['puede'] && $c['vista'] === 'publicaciones') $actions = self::button('pieza', 'add', 'Nueva publicación');
    if ($c['puede'] && $c['vista'] === 'gasto') $actions = self::button('importar', 'content_paste', 'Pegar varias', 'cpr-ghost') . self::button('gasto', 'add', 'Registrar gasto');
    $body = match ($c['vista']) {
      'publicaciones' => self::pieces($c),
      'referidos' => self::referrals($c, $baseUrl),
      'gasto' => self::costs($c, $baseUrl),
      'resultados' => self::filters($c, $baseUrl) . '<div data-atr-results data-filters="' . PromotionUi::e(json_encode(['anio' => $c['anio'], 'mes' => $c['mes'], 'linea' => $c['linea'], 'publico' => $c['publico'], 'campana' => $c['campana']])) . '"><p class="cpr-empty">Buscando los resultados…</p></div>',
      default => self::campaigns($c),
    };
    return PromotionUi::hero('ads_click', 'Campañas y resultados', 'Qué campañas hay, cuánto costaron y qué clientes y negocios salieron de cada una.')
      . '<div class="cpr-live" data-cpr-live role="status" aria-live="polite"></div>'
      . '<div class="cpr-toolbar"><nav class="cpr-tabs" aria-label="Secciones de Campañas y resultados">' . $tabs . '</nav>' . ($actions !== '' ? '<div class="cpr-toolbar__actions">' . $actions . '</div>' : '') . '</div>'
      . $body . ($c['puede'] ? self::dialogs($c) : '');
  }

  /** @param array<string,mixed> $c */
  private static function campaigns(array $c): string
  {
    $rows = [];
    foreach ($c['campanas'] as $id => $row) {
      $medios = implode(', ', array_map(static fn(string $slug): string => (string) ($c['medios'][$slug] ?? $slug), $row['medios']));
      $ended = $row['hasta'] !== '' && $row['hasta'] < $c['hoy'];
      $data = array_intersect_key($row, array_flip(['campana', 'codigo', 'nombre', 'desde', 'hasta', 'tipo', 'estrategia', 'medios', 'linea', 'audiencias', 'responsable', 'presupuesto'])) + ['activa' => $row['activa'] ? '1' : '0'];
      $rows[] = [
        '<span class="cpr-cell-main">' . PromotionUi::e($row['nombre']) . '</span><span class="cpr-cell-sub">' . PromotionUi::e($id . ' · versión ' . $row['version']) . '</span>' . (!$row['activa'] ? '<span class="cpr-chip is-archived">Archivada</span>' : ($ended ? '<span class="cpr-chip is-archived">Terminó</span>' : '')),
        '<code>Ref. ' . PromotionUi::e($row['codigo']) . '</code><span class="cpr-cell-sub">utm_campaign: ' . PromotionUi::e(UtmLinkBuilder::slug($row['codigo'])) . '</span>',
        PromotionUi::e(PromotionUi::day($row['desde']) . ($row['hasta'] !== '' ? ' a ' . PromotionUi::day($row['hasta']) : ' en adelante')),
        '<span class="cpr-cell-main">' . PromotionUi::e(MarketingCampaigns::TYPES[$row['tipo']]) . '</span><span class="cpr-cell-sub">' . PromotionUi::e($medios) . '</span>',
        '<span class="cpr-cell-main">' . PromotionUi::e(MarketingCampaigns::LINES[$row['linea']]) . '</span><span class="cpr-cell-sub" style="overflow-wrap:normal">' . PromotionUi::e(implode(', ', array_map(static fn(string $key): string => MarketingCampaigns::AUDIENCES[$key] ?? $key, $row['audiencias']))) . '</span>',
        PromotionUi::e($c['personas'][$row['responsable']] ?? 'Funcionario'),
        PromotionUi::e($row['presupuesto'] > 0 ? '$' . PromotionUi::number($row['presupuesto']) : 'Sin dato'),
      ];
      if ($c['puede']) $rows[count($rows) - 1][] = '<button type="button" class="cpr-ghost is-small" data-atr-open="campana" data-atr-data="' . PromotionUi::e(json_encode($data, JSON_UNESCAPED_UNICODE)) . '">Editar</button>';
    }
    $headers = [['Campaña'], ['Referencia'], ['Vigencia'], ['Medios'], ['Para'], ['Responsable'], ['Presupuesto aprobado', true]];
    return '<p class="cpr-alert">Pon la referencia en el mensaje del anuncio, del QR o de WhatsApp («Hola, vi el inmueble. Ref. VENTAMAR27»). Al registrar la llamada con ese texto, el cliente queda unido a la campaña sin escribir nada más.</p>'
      . PromotionUi::tableCard('Campañas', count($c['campanas']) . (count($c['campanas']) === 1 ? ' registrada' : ' registradas'), $c['puede'] ? [...$headers, ['']] : $headers, $rows, 'Todavía no hay campañas. Lo que llegue mientras tanto se cuenta solo por su medio.');
  }

  /** @param array<string,mixed> $c */
  private static function pieces(array $c): string
  {
    $rows = [];
    foreach ($c['publicaciones'] as $code => $row) {
      $campaign = $c['campanas'][(string) $row['campana']] ?? null;
      $data = array_intersect_key($row, array_flip(['id', 'codigo', 'campana', 'red', 'cuenta', 'formato', 'publicada', 'tipo', 'linea', 'inmueble', 'objetivo', 'responsable'])) + ['activa' => $row['activa'] ? '1' : '0'];
      $line = [
        '<code>Pieza ' . PromotionUi::e($code) . '</code><span class="cpr-cell-sub">utm_content: ' . PromotionUi::e(UtmLinkBuilder::slug((string) $code)) . '</span>' . (!$row['activa'] ? '<span class="cpr-chip is-archived">Archivada</span>' : ''),
        PromotionUi::e($campaign['nombre'] ?? $row['campana']) . '<span class="cpr-cell-sub">Ref. ' . PromotionUi::e($campaign['codigo'] ?? '') . '</span>',
        '<span class="cpr-cell-main">' . PromotionUi::e(MarketingPieces::NETWORKS[$row['red']] ?? '') . '</span><span class="cpr-cell-sub">' . PromotionUi::e(implode(' · ', array_filter([$row['cuenta'], MarketingPieces::FORMATS[$row['formato']] ?? '', MarketingCampaigns::TYPES[$row['tipo']] ?? '']))) . '</span>',
        PromotionUi::e(PromotionUi::day($row['publicada'])),
        PromotionUi::e(MarketingCampaigns::LINES[$row['linea']] ?? '') . ($row['inmueble'] !== '' ? '<span class="cpr-cell-sub">Inmueble ' . PromotionUi::e($row['inmueble']) . '</span>' : ''),
        PromotionUi::e($c['personas'][$row['responsable']] ?? 'Funcionario'),
      ];
      if ($c['puede']) $line[] = '<button type="button" class="cpr-ghost is-small" data-atr-open="pieza" data-atr-data="' . PromotionUi::e(json_encode($data, JSON_UNESCAPED_UNICODE)) . '">Editar</button>';
      $rows[] = $line;
    }
    $headers = [['Publicación'], ['Campaña'], ['Dónde'], ['Fecha'], ['Para'], ['Responsable']];
    return '<p class="cpr-alert">Pon la campaña y la publicación en el mensaje («Hola, vi el inmueble. Ref. VENTAMAR27 · Pieza IG114086R01») o en el enlace, como utm_campaign y utm_content. Así se sabe qué publicación trajo a cada cliente.</p>'
      . PromotionUi::tableCard('Publicaciones', 'Cada una tiene su propia referencia, que no se cambia', $c['puede'] ? [...$headers, ['']] : $headers, $rows, 'Todavía no hay publicaciones. Mientras tanto solo se sabe la campaña.');
  }

  /** @param array<string,mixed> $c */
  private static function referrals(array $c, string $baseUrl): string
  {
    $rows = [];
    foreach ($c['referidos'] as $row) {
      $rows[] = ['<a class="cpr-ghost is-small" href="' . PromotionUi::e(rtrim($baseUrl, '/') . '/?abrir_tarea=' . (int) $row['id_ticket']) . '">Tarea ' . (int) $row['id_ticket'] . '</a>', 'Aliado #' . (int) $row['id_pph'], PromotionUi::e(TaskReferrals::ACTORS[(int) $row['actor']] ?? ''),
        PromotionUi::e(PromotionUi::day($row['recomendado'])), PromotionUi::e(TaskReferrals::STATES[$row['estado']] ?? ''), PromotionUi::e($row['nota'])];
    }
    return PromotionUi::tableCard('Referidos por verificar', 'Abre la tarea y entra a «Quién recomendó». Lo verifica una persona distinta de quien lo anotó.', [['Tarea'], ['Aliado'], ['Qué era de SuCasa'], ['Recomendó'], ['Estado'], ['Soporte']], $rows, 'No hay nada por verificar.');
  }

  /** @param array<string,mixed> $c */
  private static function costs(array $c, string $baseUrl): string
  {
    $totals = CampaignCosts::totals($c['gastos']);
    $money = static fn(int $value): string => ($value < 0 ? '-' : '') . '$' . PromotionUi::number(abs($value));
    $rows = [];
    foreach ($c['gastos'] as $row) {
      $void = (int) $row['anulado'] > 0;
      $campaign = $c['campanas'][(string) $row['campana']] ?? null;
      $data = array_intersect_key($row, array_flip(['id', 'mes', 'documento', 'linea_doc', 'campana', 'medio', 'linea', 'tipo', 'valor', 'dias_contratados', 'dias_usados', 'nota']));
      $line = [
        PromotionUi::e(self::month((string) $row['mes'])),
        '<span class="cpr-cell-main">' . PromotionUi::e($row['documento']) . '</span><span class="cpr-cell-sub">Línea ' . PromotionUi::e($row['linea_doc']) . ($row['tipo'] === 'ajuste' ? ' · Ajuste' : '') . '</span>' . ($void ? '<span class="cpr-chip is-out">Anulada</span><span class="cpr-cell-sub">' . PromotionUi::e($row['anulado_motivo']) . '</span>' : ''),
        ($campaign !== null ? '<span class="cpr-cell-main">' . PromotionUi::e($campaign['nombre']) . '</span>' : '<span class="cpr-chip is-warn">Por asignar</span>') . '<span class="cpr-cell-sub">' . PromotionUi::e(($c['medios'][$row['medio']] ?? 'Sin medio') . ' · ' . (MarketingCampaigns::LINES[$row['linea']] ?? '')) . '</span>',
        PromotionUi::e($money((int) $row['valor'])),
        PromotionUi::e($void ? '' : $money($row['asignado'])),
        PromotionUi::e($void ? '' : $money($row['ocioso'])) . ((int) $row['dias_contratados'] > 0 ? '<span class="cpr-cell-sub">' . (int) $row['dias_usados'] . ' de ' . (int) $row['dias_contratados'] . ' días usados</span>' : ''),
      ];
      if ($c['puede']) $line[] = $void ? '' : '<button type="button" class="cpr-ghost is-small" data-atr-open="gasto" data-atr-data="' . PromotionUi::e(json_encode($data, JSON_UNESCAPED_UNICODE)) . '">Corregir</button> <button type="button" class="cpr-ghost is-small" data-atr-open="anular" data-atr-data="' . PromotionUi::e(json_encode(['id' => $row['id']])) . '">Anular</button>';
      $rows[] = $line;
    }
    $headers = [['Mes'], ['Soporte'], ['Campaña'], ['Valor', true], ['Asignado', true], ['Sin usar', true]];
    $link = static fn(int $year): string => '<a class="cpr-ghost is-small" data-cpr-nav href="' . PromotionUi::e(PromotionUi::url($baseUrl, ['tab' => 'atribucion', 'pr_vista' => 'gasto', 'pr_anio' => $year])) . '">' . $year . '</a>';
    return '<div class="cpr-stats">' . PromotionUi::stat('Gasto de ' . $c['anio'], $money($totals['total']), $totals['ajustes'] !== 0 ? 'Con ' . $money($totals['ajustes']) . ' de ajustes' : 'Según los soportes', 'receipt_long')
      . PromotionUi::stat('Asignado a campañas', $money($totals['asignado']), '', 'ads_click') . PromotionUi::stat('Pagado sin usar', $money($totals['ocioso']), 'Días de cupo que no se usaron', 'hourglass_empty') . PromotionUi::stat('Por asignar', $money($totals['pendiente']), 'No se sabe de qué campaña es', 'help') . '</div>'
      . '<p class="cpr-note">Otros años: ' . $link($c['anio'] - 1) . ' ' . $link($c['anio'] + 1) . '</p>'
      . PromotionUi::tableCard('Líneas de gasto', 'Cada línea de una factura entra una sola vez. Asignado, sin usar y por asignar suman lo que dice el soporte.', $c['puede'] ? [...$headers, ['']] : $headers, $rows, 'No hay gasto registrado en ' . $c['anio'] . '. Sin él no se calculan los costos por cliente.');
  }

  /** @param array<string,mixed> $c */
  private static function filters(array $c, string $baseUrl): string
  {
    $current = (int) substr($c['hoy'], 0, 4);
    $years = array_map('strval', range(max($current, $c['anio']), 2024));
    return '<form class="cpr-card cpr-filters" data-cpr-filters data-tab="atribucion" action="' . PromotionUi::e(PromotionUi::url($baseUrl, ['tab' => 'atribucion'])) . '"><input type="hidden" name="pr_vista" value="resultados"><div class="cpr-filters__grid is-wide">'
      . PromotionUi::select('pr_anio', 'Año', $years, (string) $c['anio'], 'Este año') . PromotionUi::select('pr_mes', 'Mes', array_map('strval', array_keys(self::MONTHS)), $c['mes'], 'Todo el año', self::MONTHS)
      . PromotionUi::select('pr_linea', 'Línea', ['arriendo', 'venta'], $c['linea'], 'Arriendo y venta', MarketingCampaigns::LINES) . PromotionUi::select('pr_publico', 'Quién', array_keys(MarketingCampaigns::AUDIENCES), $c['publico'], 'Todos', MarketingCampaigns::AUDIENCES)
      . PromotionUi::select('pr_campana', 'Campaña', array_map('strval', array_keys($c['campanas'])), $c['campana'], 'Todas', array_map(static fn(array $row): string => (string) $row['nombre'], $c['campanas']))
      . '</div><div class="cpr-filters__actions"><a class="cpr-ghost" data-cpr-nav href="' . PromotionUi::e(PromotionUi::url($baseUrl, ['tab' => 'atribucion', 'pr_vista' => 'resultados'])) . '">Limpiar</a><button type="submit" class="cpr-primary"><span class="material-symbols-outlined" aria-hidden="true">filter_alt</span>Filtrar</button></div></form>';
  }

  /** Lo que respondió Reportes, ya en pantalla. @param array<string,mixed> $data */
  public static function results(array $data): string
  {
    $n = static fn(mixed $value): string => PromotionUi::e(PromotionUi::number((int) $value));
    $value = static function (mixed $indicator, string $kind) use ($n): string {
      if (!is_array($indicator) || ($indicator['valor'] ?? null) === null) return '<span class="cpr-cell-sub">' . PromotionUi::e(is_array($indicator) ? ($indicator['motivo'] ?? 'Sin dato') : 'Sin dato') . '</span>';
      return match ($kind) { 'pesos' => '$' . $n($indicator['valor']), 'pct' => PromotionUi::e(PromotionUi::percent((float) $indicator['valor'])), default => PromotionUi::e(str_replace('.', ',', (string) $indicator['valor'])) };
    };
    [$t, $g] = [$data['totales'] ?? [], $data['gasto'] ?? []];
    // Quién está calificado: sin esto, las de propietarios parecen clientes.
    $who = [];
    foreach ($data['por_publico'] ?? [] as $row) $who[] = (MarketingCampaigns::AUDIENCES[$row['publico'] ?? ''] ?? 'Arriendo o compra') . ': ' . PromotionUi::number((int) ($row['calificadas'] ?? 0));
    $html = '<div class="cpr-stats">' . PromotionUi::stat('Oportunidades', PromotionUi::number((int) ($t['oportunidades'] ?? 0)), 'Cada cliente cuenta una vez, aunque escriba por varios portales', 'groups')
      . PromotionUi::stat('Calificadas', PromotionUi::number((int) ($t['calificadas'] ?? 0)), $who !== [] ? implode(' · ', $who) : 'Con lo necesario para atenderlas', 'verified')
      . PromotionUi::stat('Negocios cerrados', PromotionUi::number((int) ($t['cierres'] ?? 0)), 'De las oportunidades de este período', 'handshake')
      . PromotionUi::stat('Gasto con soporte', '$' . PromotionUi::number((int) ($g['total'] ?? 0)), 'Por asignar: $' . PromotionUi::number((int) ($g['pendiente'] ?? 0)), 'receipt_long') . '</div>';
    $rows = [];
    foreach ($data['campanas'] ?? [] as $row) {
      $i = $row['indicadores'] ?? [];
      $rows[] = ['<span class="cpr-cell-main">' . PromotionUi::e($row['nombre'] ?? '') . '</span><span class="cpr-cell-sub">' . PromotionUi::e(MarketingCampaigns::TYPES[$row['tipo'] ?? ''] ?? '') . '</span>', $n($row['oportunidades'] ?? 0), $n($row['calificadas'] ?? 0), $n($row['asistencias'] ?? 0), $n($row['cierres'] ?? 0),
        '$' . $n($row['gasto']['asignado'] ?? 0), $value($i['costo_por_calificada'] ?? null, 'pesos'), $value($i['costo_por_cierre'] ?? null, 'pesos'), $value($i['efectividad'] ?? null, 'pct')];
    }
    $html .= PromotionUi::tableCard('Por campaña', 'Cuenta para la campaña por la que llegó primero. «Ayudó» es cuando el cliente también escribió por ella, pero después.',
      [['Campaña'], ['Llegaron', true], ['Calificadas', true], ['Ayudó', true], ['Negocios', true], ['Gasto', true], ['Por calificada', true], ['Por negocio', true], ['De calificada a negocio', true]], $rows, 'Ninguna oportunidad de este período trae una campaña.');
    $rows = [];
    foreach ($data['publicaciones'] ?? [] as $row) $rows[] = ['<code>' . PromotionUi::e($row['pieza'] ?? '') . '</code><span class="cpr-cell-sub">' . PromotionUi::e(implode(' · ', array_filter([MarketingPieces::NETWORKS[$row['red'] ?? ''] ?? '', $row['campana'] ?? '']))) . '</span>', $n($row['oportunidades'] ?? 0), $n($row['calificadas'] ?? 0), $n($row['cierres'] ?? 0)];
    $html .= PromotionUi::tableCard('Por publicación', 'Solo los clientes que llegaron primero por una publicación con referencia.', [['Publicación'], ['Llegaron', true], ['Calificadas', true], ['Negocios', true]], $rows, 'Ninguna oportunidad de este período trae la publicación.');
    $rows = [];
    foreach ($data['grupos'] ?? [] as $row) $rows[] = ['<span class="cpr-cell-main">' . PromotionUi::e($row['nombre'] ?? '') . '</span><span class="cpr-cell-sub">' . PromotionUi::e($row['nota'] ?? '') . '</span>', $n($row['oportunidades'] ?? 0), $n($row['calificadas'] ?? 0), $n($row['cierres'] ?? 0)];
    $html .= PromotionUi::tableCard('Cómo llegaron', 'Cada oportunidad está en un solo grupo. Un negocio puede salir en dos si el propietario y el cliente llegaron distinto: el total lo cuenta una vez.', [['Grupo'], ['Oportunidades', true], ['Calificadas', true], ['Negocios', true]], $rows, 'No hay oportunidades en este período.');
    $rows = [];
    foreach ($data['medios'] ?? [] as $row) $rows[] = [PromotionUi::e($row['nombre'] ?? 'Por confirmar'), $n($row['oportunidades'] ?? 0), $n($row['calificadas'] ?? 0), $n($row['asistencias'] ?? 0), $n($row['cierres'] ?? 0)];
    $html .= PromotionUi::tableCard('Por medio', 'El primer medio por el que nos contactó', [['Medio'], ['Llegaron', true], ['Calificadas', true], ['Ayudó', true], ['Negocios', true]], $rows, 'No hay oportunidades en este período.');
    $rows = [];
    foreach ($data['cohortes'] ?? [] as $row) $rows[] = [PromotionUi::e((MarketingCampaigns::LINES[$row['linea'] ?? ''] ?? '') . ' · ' . (int) ($row['dias'] ?? 0) . ' días'), $n($row['maduras'] ?? 0), $n($row['cierres'] ?? 0), $value($row['efectividad'] ?? null, 'pct'), $n($row['sin_completar'] ?? 0)];
    $html .= PromotionUi::tableCard('Cuántas calificadas terminan en negocio', 'Solo se miden las que ya completaron los días; las demás todavía pueden cerrar', [['Plazo'], ['Ya cumplieron', true], ['Con negocio', true], ['Resultado', true], ['Todavía no cumplen', true]], $rows, 'Todavía no hay oportunidades calificadas en este período.');
    $months = [];
    foreach (['origen' => $data['por_mes_origen'] ?? [], 'cierre' => $data['por_mes_cierre'] ?? []] as $key => $list) foreach ($list as $row) $months[(string) $row['mes']][$key] = $row;
    ksort($months);
    $rows = [];
    foreach ($months as $month => $row) $rows[] = [PromotionUi::e(self::month((string) $month)), $n($row['origen']['oportunidades'] ?? 0), $n($row['origen']['calificadas'] ?? 0), $n($row['origen']['cierres'] ?? 0), $n($row['cierre']['cierres'] ?? 0)];
    $html .= PromotionUi::tableCard('Mes por mes', 'Un negocio aparece en el mes en que llegó el cliente y, aparte, en el mes en que se cerró. No se suman.', [['Mes'], ['Llegaron', true], ['Calificadas', true], ['Terminaron en negocio', true], ['Negocios cerrados ese mes', true]], $rows, 'No hay datos en este período.');
    $notes = '';
    foreach ($data['avisos'] ?? [] as $note) if (is_string($note)) $notes .= '<li>' . PromotionUi::e($note) . '</li>';
    return $html . ($notes !== '' ? '<section class="cpr-card"><div class="cpr-card__head"><div><h2>Para leerlo bien</h2></div></div><ul class="cpr-dialog__lead">' . $notes . '</ul></section>' : '');
  }

  private static function month(string $month): string
  {
    return (self::MONTHS[(string) (int) substr($month, 5, 2)] ?? '') . ' ' . substr($month, 0, 4);
  }

  private static function button(string $dialog, string $icon, string $label, string $class = 'cpr-primary'): string
  {
    return '<button type="button" class="' . $class . '" data-atr-open="' . $dialog . '"><span class="material-symbols-outlined" aria-hidden="true">' . $icon . '</span>' . $label . '</button>';
  }

  /** @param array<string,mixed> $c */
  private static function dialogs(array $c): string
  {
    $input = static fn(string $name, string $label, string $extra = '', string $help = '', string $type = 'text'): string => '<label class="cpr-field"><span class="cpr-label">' . $label . '</span><input type="' . $type . '" name="' . $name . '" autocomplete="off" ' . $extra . '>' . ($help !== '' ? '<span class="cpr-help">' . $help . '</span>' : '') . '</label>';
    $select = static function (string $name, string $label, array $options, string $empty = '', bool $multiple = false): string {
      $html = $empty !== '' ? '<option value="">' . PromotionUi::e($empty) . '</option>' : '';
      foreach ($options as $key => $text) $html .= '<option value="' . PromotionUi::e((string) $key) . '">' . PromotionUi::e($text) . '</option>';
      return '<label class="cpr-field' . ($multiple ? ' is-wide' : '') . '"><span class="cpr-label">' . $label . '</span><select name="' . $name . ($multiple ? '[]" multiple' : '"') . '>' . $html . '</select></label>';
    };
    $reason = static fn(string $name, string $label): string => '<label class="cpr-field is-wide" data-atr-reason hidden><span class="cpr-label">' . $label . '</span><input type="text" name="' . $name . '" maxlength="300" autocomplete="off"></label>';
    $dialog = static fn(string $key, string $title, string $action, string $body, string $submit): string => '<dialog class="cpr-dialog is-wide" data-atr-dialog="' . $key . '"><form method="dialog" data-atr-form="' . $action . '"><div class="cpr-dialog__head"><h2 data-atr-title="' . PromotionUi::e($title) . '">' . $title . '</h2><button type="button" class="cpr-ghost is-small" data-atr-close>Cerrar</button></div>'
      . $body . '<p class="cpr-alert is-error" data-atr-error hidden></p><div class="cpr-dialog__foot"><button type="button" class="cpr-ghost" data-atr-close>Cancelar</button><button type="submit" class="cpr-primary">' . $submit . '</button></div></form></dialog>';
    $names = array_map(static fn(array $row): string => $row['nombre'] . ' (' . $row['codigo'] . ')', $c['campanas']);
    return $dialog('campana', 'Nueva campaña', 'commercial_attribution_campaign', '<input type="hidden" name="campana"><div class="cpr-dialog__grid">'
        . $input('nombre', 'Nombre *', 'maxlength="120" required') . $input('codigo', 'Código *', 'maxlength="20" required pattern="[A-Za-z0-9]{4,20}"', 'Corto y sin espacios. Después no se puede cambiar.')
        . $input('desde', 'Desde *', 'required', '', 'date') . $input('hasta', 'Hasta', '', 'Vacío si no tiene fecha de fin.', 'date')
        . $select('tipo', 'Tipo *', MarketingCampaigns::TYPES) . $select('linea', 'Línea *', MarketingCampaigns::LINES)
        . $select('medios', 'Medios donde sale *', $c['medios'], '', true) . $select('audiencias', 'Para quién es *', MarketingCampaigns::AUDIENCES, '', true)
        . $select('responsable', 'Responsable *', $c['personas'], 'Selecciona') . $input('presupuesto', 'Presupuesto aprobado', 'inputmode="numeric" placeholder="600.000"', 'Lo aprobado, no lo gastado.')
        . '<label class="cpr-field is-wide"><span class="cpr-label">Estrategia</span><textarea name="estrategia" rows="2" maxlength="300"></textarea></label>'
        . $select('activa', 'Estado', ['1' => 'Activa', '0' => 'Archivada']) . $reason('nota', '¿Por qué la cambias? *') . '</div>', 'Guardar campaña')
      . $dialog('pieza', 'Nueva publicación', 'commercial_attribution_piece', '<input type="hidden" name="id"><div class="cpr-dialog__grid">'
        . $input('codigo', 'Referencia *', 'maxlength="24" required pattern="[A-Za-z0-9]{5,24}" placeholder="IG114086R01"', 'Letras y números. Después no se puede cambiar.') . $select('campana', 'Campaña *', $names, 'Selecciona')
        . $select('red', 'Dónde se publica *', MarketingPieces::NETWORKS, 'Selecciona') . $input('cuenta', 'Cuenta', 'maxlength="80" placeholder="@sucasainmobiliaria"')
        . $select('formato', 'Formato *', MarketingPieces::FORMATS, 'Selecciona') . $input('publicada', 'Fecha *', 'required', '', 'date')
        . $select('tipo', 'Tipo *', MarketingCampaigns::TYPES) . $select('linea', 'Línea *', MarketingCampaigns::LINES)
        . $input('inmueble', 'Código del inmueble', 'inputmode="numeric" maxlength="12"', 'Vacío si no es de un solo inmueble.') . $select('responsable', 'Responsable *', $c['personas'], 'Selecciona')
        . '<label class="cpr-field is-wide"><span class="cpr-label">Objetivo</span><input type="text" name="objetivo" maxlength="200"></label>'
        . $select('activa', 'Estado', ['1' => 'Activa', '0' => 'Archivada']) . $reason('nota', '¿Por qué la cambias? *') . '</div>', 'Guardar publicación')
      . $dialog('gasto', 'Registrar gasto', 'commercial_attribution_cost', '<input type="hidden" name="id" value="0"><div class="cpr-dialog__grid">'
        . $input('mes', 'Mes *', 'required', '', 'month') . $select('tipo', 'Tipo *', CampaignCosts::TYPES)
        . $input('documento', 'Factura o soporte *', 'maxlength="60" required') . $input('linea_doc', 'Línea del documento', 'maxlength="20" placeholder="1"', 'Si la factura cobra varias cosas, una línea por cada una.')
        . $input('valor', 'Valor en pesos *', 'inputmode="numeric" required placeholder="600.000"') . $select('campana', 'Campaña', $names, 'Por asignar')
        . $select('medio', 'Medio', $c['medios'], 'Sin medio') . $select('linea', 'Línea *', MarketingCampaigns::LINES)
        . $input('dias_contratados', 'Días de cupo contratados', 'min="0" max="9999"', 'Solo en suscripciones: lo que no se usó queda aparte.', 'number') . $input('dias_usados', 'Días de cupo usados', 'min="0" max="9999"', '', 'number')
        . '<label class="cpr-field is-wide"><span class="cpr-label">Nota</span><input type="text" name="nota" maxlength="300"></label>' . $reason('motivo', '¿Por qué la cambias? *') . '</div>', 'Guardar gasto')
      . $dialog('anular', 'Anular la línea', 'commercial_attribution_cost_void', '<input type="hidden" name="id"><p class="cpr-dialog__lead">Deja de contar en los resultados. Queda en la lista como anulada, con el motivo.</p><label class="cpr-field"><span class="cpr-label">Motivo *</span><input type="text" name="motivo" maxlength="300" required></label>', 'Anular')
      . $dialog('importar', 'Pegar varias líneas', 'commercial_attribution_import', '<p class="cpr-dialog__lead">Copia las filas desde la hoja de cálculo con estas columnas, en este orden: mes (2027-01), factura, línea, medio, código de la campaña, arriendo o venta, gasto o ajuste, valor, días contratados, días usados y nota. Lo que ya estaba no se repite.</p>'
        . '<label class="cpr-field"><span class="cpr-label">Filas *</span><textarea name="filas" rows="8" required placeholder="2027-01;FE-1020;1;Finca Raiz;VENTAMAR27;venta;gasto;600000;30;30;"></textarea></label>', 'Registrar');
  }
}
