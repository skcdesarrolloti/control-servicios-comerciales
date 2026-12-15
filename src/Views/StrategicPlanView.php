<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Strategy\StrategicPlanRepository;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Views\Promotion\PromotionView;

/**
 * Plan estratégico (?tab=plan_estrategico; botón del encabezado, permiso de la subpestaña herramientas › plan_estrategico).
 * Adaptación del panel del plugin "Gestor Estratégico" V30.9 de WordPress con el diseño de las herramientas. El plan es
 * por años: el selector de año filtra los indicadores y las listas (StrategicPlanRepository::yearsOf), y cada objetivo se
 * puede copiar con sus metas a otro año. Indicadores que abren su lista, pestañas Mis tareas y Gestiones, y desde cada gestión "Ver"
 * baja por objetivos → metas → tareas → campañas con una ruta (migas) para volver a cualquier nivel, y popups internos para crear, editar, eliminar y llevar las bitácoras. Las listas las pinta
 * commercial-strategy.js con commercial_plan_list; sus estilos y su script se piden solo al abrir esta herramienta.
 * Los catálogos (gestiones, unidades, tipos, frecuencias y actores) se editan en Configuración › Plan estratégico.
 */
final class StrategicPlanView
{
  public const ASSET_CSS = '/assets/css/commercial-strategy.css';
  public const ASSET_JS = '/assets/js/commercial-strategy.js';

  /**
   * Abre en el año en curso.
   * budget: qué enlaces del presupuesto ve el cargo (Presupuesto y resultado, Reportes gerenciales) y si ve el
   * presupuesto de todos los responsables de una tarea o solo el suyo.
   * @return array{can_edit:bool,user:string,year:int,options:array<string,mixed>,summary:array<string,int>,budget:array{informe:bool,gerenciales:bool,personas_todos:bool}}
   */
  public static function context(CommercialAccessPolicy $policy, Database $db, ?int $now = null): array
  {
    $repository = new StrategicPlanRepository($db);
    $year = StrategicPlanRepository::currentYear($now);
    return [
      'can_edit' => $policy->canAct('plan_estrategico_editar'),
      'user' => Auth::user(),
      'year' => $year,
      'options' => $repository->options(),
      'summary' => $repository->summary(Auth::user(), $now, $year),
      'budget' => [
        'informe' => $policy->canSubview('reportes_comerciales', 'presupuesto_resultado'),
        'gerenciales' => CommercialDashboardView::canSeeManagementReports($policy),
        'personas_todos' => $policy->canSubview('reportes_comerciales', 'presupuesto_resultado'),
      ],
    ];
  }

  /** @param array{can_edit?:bool,user?:string,year?:int,options?:array<string,mixed>,summary?:array<string,int>,budget?:array<string,bool>} $context */
  public static function render(array $context, string $baseUrl): string
  {
    $canEdit = !empty($context['can_edit']);
    $year = (int) ($context['year'] ?? 0) ?: StrategicPlanRepository::currentYear();
    $summary = ($context['summary'] ?? []) + array_fill_keys(['objetivos', 'metas', 'metas_realizadas', 'metas_vencidas', 'tareas', 'tareas_completadas', 'tareas_en_proceso', 'campanas', 'mis_pendientes'], 0);
    $years = is_array($context['options']['anios'] ?? null) ? $context['options']['anios'] : [];
    $pills = '';
    foreach ($years as $item) {
      $value = (int) ($item['anio'] ?? 0);
      $count = (int) ($item['objetivos'] ?? 0);
      $pills .= '<button type="button" class="cps-year" data-plan-year="' . $value . '" aria-pressed="' . ($value === $year ? 'true' : 'false') . '">' . $value
        . '<small>' . ($count === 1 ? '1 objetivo' : $count . ' objetivos') . '</small></button>';
    }
    $options = json_encode($context['options'] ?? [], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
    $start = $summary['mis_pendientes'] > 0 ? 'mis_tareas' : 'gestiones';
    // Metas vinculadas al presupuesto de Reportes (StrategicPlanBudget): a dónde llevan sus enlaces.
    $budget = $context['budget'] ?? [];
    $budgetConfig = json_encode([
      'informe' => !empty($budget['informe']) ? $baseUrl . '/index.php?' . http_build_query(['tab' => 'presupuesto_resultado']) : '',
      'gerenciales' => !empty($budget['gerenciales']) ? CommercialDashboardView::MANAGEMENT_REPORTS_URL : '',
      'personas_todos' => !empty($budget['personas_todos']),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    $tabs = '';
    foreach (['mis_tareas' => ['person_check', 'Mis tareas'], 'gestiones' => ['account_tree', 'Gestiones']] as $key => [$icon, $label]) {
      $tabs .= '<button type="button" data-plan-tab="' . $key . '" aria-pressed="' . ($key === $start ? 'true' : 'false') . '"><span class="material-symbols-outlined" aria-hidden="true">' . $icon . '</span>' . $label . '</button>';
    }
    // Cada indicador abre su lista del año (data-plan-open).
    $stat = static fn(string $key, string $label, string $open, string $hint = '', string $class = ''): string => '<button type="button" class="ctl-stat cps-stat' . ($class !== '' ? ' ' . $class : '') . '" data-plan-open="' . $open . '" title="Ver ' . self::e(mb_strtolower($label)) . '">'
      . '<span>' . self::e($label) . '</span><strong data-plan-stat="' . $key . '">' . (int) $summary[$key] . '</strong>'
      . ($hint !== '' ? '<small data-plan-hint="' . $key . '">' . self::e($hint) . '</small>' : '<small>Ver lista</small>') . '</button>';
    $close = '<button type="button" class="ctl-icon" data-plan-close aria-label="Cerrar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>';

    return '<link rel="stylesheet" href="' . self::e(PromotionView::assetUrl($baseUrl, self::ASSET_CSS)) . '" data-commercial-module-style="plan_estrategico">'
      . '<section class="ctl cps" data-commercial-tool="plan_estrategico" data-commercial-strategy data-commercial-module-script="' . self::e(PromotionView::assetUrl($baseUrl, self::ASSET_JS)) . '"'
      . ' data-plan-start="' . $start . '" data-plan-can-edit="' . ($canEdit ? '1' : '0') . '" data-plan-user="' . self::e($context['user'] ?? '') . '" data-plan-options="' . self::e($options) . '"'
      . ' data-plan-year-current="' . $year . '" data-plan-budget="' . self::e($budgetConfig) . '">'
      . '<header class="ctl-hero cps-hero"><div class="ctl-hero__text"><span class="ctl-eyebrow"><span class="material-symbols-outlined" aria-hidden="true">flag</span>Plan anual</span><h1>Plan estratégico <span class="cps-hero__year" data-plan-year-title>' . $year . '</span></h1>'
      . '<p>Cada año tiene su plan: objetivos de cada gestión, sus metas medibles, las tareas que las cumplen y las campañas de cada tarea. Elige el año para ver su avance; registra los avances de tus tareas y los resultados de tus campañas.'
      . ($canEdit ? ' Para repetir un objetivo el año siguiente, cópialo con sus metas. Las gestiones se crean y editan aquí mismo; las unidades, tipos y actores, en <strong>Configuración › Plan estratégico</strong>.' : '') . '</p></div></header>'
      . '<nav class="cps-years" aria-label="Año del plan"><span class="cps-years__label"><span class="material-symbols-outlined" aria-hidden="true">calendar_month</span>Año del plan</span>'
      . '<button type="button" class="cps-year-step" data-plan-year-step="-1" aria-label="Año anterior" title="Año anterior"><span class="material-symbols-outlined" aria-hidden="true">chevron_left</span></button>'
      . '<div class="cps-years__list" data-plan-years>' . $pills . '</div>'
      . '<button type="button" class="cps-year-step" data-plan-year-step="1" aria-label="Año siguiente" title="Año siguiente"><span class="material-symbols-outlined" aria-hidden="true">chevron_right</span></button></nav>'
      . '<div class="ctl-stats cps-stats">'
      . $stat('mis_pendientes', 'Mis tareas pendientes', 'mis_tareas', 'Asignadas a ti y sin completar', 'is-total')
      . $stat('objetivos', 'Objetivos', 'objetivos')
      . $stat('metas', 'Metas', 'metas', $summary['metas_realizadas'] . ' realizadas')
      . $stat('metas_vencidas', 'Metas vencidas', 'metas_vencidas', 'Fecha límite pasada y sin realizar', 'is-late')
      . $stat('tareas', 'Tareas', 'tareas', $summary['tareas_completadas'] . ' completadas · ' . $summary['tareas_en_proceso'] . ' en proceso')
      . $stat('campanas', 'Campañas', 'campanas')
      . '</div>'
      . '<section class="ctl-card cps-board">'
      . '<div class="ctl-segment cps-tabs" role="group" aria-label="Secciones del plan">' . $tabs . '</div>'
      . '<div class="cps-toolbar">'
      . '<label class="ctl-field cps-search"><span class="ctl-label">Buscar</span><span class="ctl-input"><input type="search" data-plan-search placeholder="Nombre o descripción" autocomplete="off"></span></label>'
      . '<div class="cps-filters" data-plan-filters></div>'
      . '<div class="cps-toolbar__actions">'
      . ($canEdit ? '<button type="button" class="ctl-ghost" data-plan-budget-sync hidden title="Vuelve a traer de Reportes el presupuesto y lo ejecutado de las metas vinculadas"><span class="material-symbols-outlined" aria-hidden="true">sync</span>Actualizar con Reportes</button>' : '')
      . '<button type="button" class="ctl-ghost" data-plan-glossary><span class="material-symbols-outlined" aria-hidden="true">menu_book</span>Glosario</button>'
      . ($canEdit ? '<button type="button" class="ctl-primary cps-new" data-plan-new><span class="material-symbols-outlined" aria-hidden="true">add</span><span data-plan-new-label>Nuevo</span></button>' : '')
      . '</div></div>'
      . '<div class="cps-context" data-plan-context hidden></div>'
      . '<p class="ctl-status" role="status" aria-live="polite" data-plan-status></p>'
      . '<div class="cps-list" data-plan-list><div class="ctl-empty"><span class="material-symbols-outlined" aria-hidden="true">hourglass_empty</span><p>Cargando el plan…</p></div></div>'
      . '</section>'
      // Popups internos: formulario, bitácora (avances o resultados), glosario y confirmación de eliminación.
      . '<dialog class="ctl-dialog cps-dialog" data-plan-form-dialog aria-labelledby="cps-form-title"><form method="dialog" data-plan-form novalidate>'
      . '<header><h2 id="cps-form-title" data-plan-form-title>Registro</h2>' . $close . '</header>'
      . '<div class="ctl-dialog__body"><div class="ctl-grid cps-form-grid" data-plan-form-fields></div><p class="ctl-error" data-plan-form-error hidden></p></div>'
      . '<footer><button type="button" class="ctl-ghost" data-plan-close>Cancelar</button><button type="submit" class="ctl-primary" data-plan-form-submit><span class="material-symbols-outlined" aria-hidden="true">save</span>Guardar</button></footer>'
      . '</form></dialog>'
      . '<dialog class="ctl-dialog cps-dialog" data-plan-log-dialog aria-labelledby="cps-log-title">'
      . '<header><h2 id="cps-log-title" data-plan-log-title>Bitácora</h2>' . $close . '</header>'
      . '<div class="ctl-dialog__body"><p class="cps-log-subject" data-plan-log-subject></p>'
      . '<form class="cps-log-form" data-plan-log-form novalidate hidden>'
      . '<label class="ctl-field"><span class="ctl-label" data-plan-log-label>Descripción</span><textarea class="cps-textarea" name="descripcion" rows="3" maxlength="2000" required></textarea></label>'
      . '<label class="ctl-switch" data-plan-log-finish><input type="checkbox" name="finalizar" value="1"><span aria-hidden="true"></span>Marcar la tarea como completada</label>'
      . '<p class="ctl-error" data-plan-log-error hidden></p>'
      . '<div class="ctl-actions"><button type="submit" class="ctl-primary cps-inline">Registrar</button><span class="ctl-note" data-plan-log-author></span></div>'
      . '</form>'
      . '<h3>Historial</h3><ol class="cps-log" data-plan-log-list></ol></div>'
      . '</dialog>'
      . '<dialog class="ctl-dialog cps-dialog" data-plan-glossary-dialog aria-labelledby="cps-glossary-title">'
      . '<header><h2 id="cps-glossary-title"><span class="material-symbols-outlined" aria-hidden="true">menu_book</span>Glosario del plan</h2>' . $close . '</header>'
      . '<div class="ctl-dialog__body" data-plan-glossary-body></div>'
      . '</dialog>'
      . '<dialog class="ctl-dialog cps-dialog cps-dialog--confirm" data-plan-confirm-dialog aria-labelledby="cps-confirm-title"><form method="dialog">'
      . '<header><h2 id="cps-confirm-title"><span class="material-symbols-outlined" aria-hidden="true">delete</span>Eliminar</h2>' . $close . '</header>'
      . '<div class="ctl-dialog__body"><p data-plan-confirm-text></p><p class="ctl-error" data-plan-confirm-error hidden></p></div>'
      . '<footer><button type="button" class="ctl-ghost" data-plan-close>Cancelar</button><button type="submit" class="ctl-primary cps-danger" data-plan-confirm-ok>Eliminar</button></footer>'
      . '</form></dialog>'
      // Actualizar el avance de una meta: valor actual y estado, sin abrir todo el formulario.
      . '<dialog class="ctl-dialog cps-dialog cps-dialog--confirm" data-plan-goal-dialog aria-labelledby="cps-goal-title"><form method="dialog" data-plan-goal-form novalidate>'
      . '<header><h2 id="cps-goal-title"><span class="material-symbols-outlined" aria-hidden="true">trending_up</span>Actualizar avance</h2>' . $close . '</header>'
      . '<div class="ctl-dialog__body"><p class="cps-log-subject" data-plan-goal-subject></p><div class="ctl-grid cps-form-grid">'
      . '<div class="ctl-field"><label class="ctl-label" for="cps-goal-value">Valor actual</label><span class="ctl-input"><input id="cps-goal-value" name="valor_actual" inputmode="decimal" maxlength="30" autocomplete="off"></span></div>'
      . '<div class="ctl-field"><label class="ctl-label" for="cps-goal-state">Estado</label><span class="ctl-input"><select id="cps-goal-state" name="estado"></select></span></div>'
      . '</div><div class="cps-goal-preview" data-plan-goal-preview></div><p class="ctl-error" data-plan-goal-error hidden></p></div>'
      . '<footer><button type="button" class="ctl-ghost" data-plan-close>Cancelar</button><button type="submit" class="ctl-primary" data-plan-goal-submit><span class="material-symbols-outlined" aria-hidden="true">save</span>Guardar</button></footer>'
      . '</form></dialog>'
      // Presupuesto personal de los responsables de una tarea (metas vinculadas a Reportes).
      . '<dialog class="ctl-dialog cps-dialog" data-plan-people-dialog aria-labelledby="cps-people-title">'
      . '<header><h2 id="cps-people-title"><span class="material-symbols-outlined" aria-hidden="true">monitoring</span>Presupuesto de los responsables</h2>' . $close . '</header>'
      . '<div class="ctl-dialog__body"><p class="cps-log-subject" data-plan-people-subject></p><div data-plan-people-body></div></div>'
      . '</dialog>'
      // Copiar un objetivo con sus metas a otro año.
      . '<dialog class="ctl-dialog cps-dialog cps-dialog--confirm" data-plan-copy-dialog aria-labelledby="cps-copy-title"><form method="dialog" data-plan-copy-form novalidate>'
      . '<header><h2 id="cps-copy-title"><span class="material-symbols-outlined" aria-hidden="true">content_copy</span>Copiar a otro año</h2>' . $close . '</header>'
      . '<div class="ctl-dialog__body"><p class="cps-log-subject" data-plan-copy-subject></p>'
      . '<div class="ctl-field"><label class="ctl-label" for="cps-copy-year">Año de destino</label><span class="ctl-input"><select id="cps-copy-year" name="anio_destino" data-plan-copy-year></select></span></div>'
      . '<p class="ctl-note">Se crea el objetivo en ese año con sus metas en 0 y «Sin realizar»; las fechas límite se corren al año nuevo. Las tareas y campañas no se copian.</p>'
      . '<p class="ctl-error" data-plan-copy-error hidden></p></div>'
      . '<footer><button type="button" class="ctl-ghost" data-plan-close>Cancelar</button><button type="submit" class="ctl-primary" data-plan-copy-submit><span class="material-symbols-outlined" aria-hidden="true">content_copy</span>Copiar</button></footer>'
      . '</form></dialog>'
      . '</section>';
  }

  private static function e(mixed $value): string
  {
    return htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }
}
