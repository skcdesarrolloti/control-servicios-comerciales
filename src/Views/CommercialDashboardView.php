<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Commercial\PropertySearchFilters;
use SCM\Core\Auth;

final class CommercialDashboardView
{
  /** @param array<string,mixed> $data */
  public static function render(array $data): string
  {
    $bucket = (string) ($data['bucket'] ?? 'inicio');
    $result = is_array($data['result'] ?? null) ? $data['result'] : [];
    $homeDashboard = is_array($data['home_dashboard'] ?? null) ? $data['home_dashboard'] : [];
    $filters = is_array($data['filters'] ?? null) ? $data['filters'] : [];
    $policy = $data['policy'] ?? null;
    $runtime = is_array($data['runtime'] ?? null) ? $data['runtime'] : [];
    $runtimeJson = json_encode($runtime, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $views = is_array($data['visible_views'] ?? null) ? $data['visible_views'] : [];
    $calendarEmployees = is_array($data['calendar_employees'] ?? null) ? $data['calendar_employees'] : [];
    $ticketEmployees = is_array($data['ticket_employees'] ?? null) ? $data['ticket_employees'] : [];
    $commercialEmployeeCargos = is_array($data['commercial_employee_cargos'] ?? null) ? array_values(array_map('strval', $data['commercial_employee_cargos'])) : [];
    $filterOptions = is_array($data['filter_options'] ?? null) ? $data['filter_options'] : [];
    $tabCounts = is_array($data['tab_counts'] ?? null) ? $data['tab_counts'] : [];
    $subtab = (string) ($data['subtab'] ?? 'mine');
    $topicHierarchy = is_array($data['topic_hierarchy'] ?? null) ? $data['topic_hierarchy'] : [];
    $recentTickets = is_array($data['recent_tickets'] ?? null) ? $data['recent_tickets'] : [];
    $recentCount = (int) ($data['recent_count'] ?? count($recentTickets));
    $baseUrl = rtrim((string) ($data['base_url'] ?? ''), '/');
    $overdueCount = (int) ($homeDashboard['sla_summary']['atrasados'] ?? 0);
    $propertyResult = is_array($data['property_result'] ?? null) ? $data['property_result'] : ['rows' => [], 'total' => 0, 'pagination' => []];
    $propertyFilters = is_array($data['property_filters'] ?? null) ? $data['property_filters'] : [];
    $propertyOptions = is_array($data['property_options'] ?? null) ? $data['property_options'] : [];

    $userName = trim(Auth::user());
    if ($userName === '') {
      $userName = 'Usuario';
    }
    $userCargo = $policy instanceof CommercialAccessPolicy ? $policy->userCargoName() : '';
    if ($userCargo === '') {
      $userCargo = Auth::userCargo() !== '' ? 'Cargo ' . Auth::userCargo() : 'Sin cargo asignado';
    }
    $userInitials = self::initials($userName);

    ob_start();
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta content="width=device-width, initial-scale=1.0" name="viewport">
  <meta content="web_standard" name="shell-type">
  <title><?php echo $bucket === 'sin_acceso' ? 'Acceso denegado' : 'Dashboard comercial'; ?> · SKC SuCasa Inmobiliaria</title>
  <link rel="icon" href="<?php echo esc_url(system_image('portal_favicon_url', SCM_DEFAULT_PORTAL_FAVICON_URL)); ?>" sizes="32x32">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin="">
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&amp;display=swap" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&amp;display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
  <style>
    @layer base {
      html, body { margin: 0; padding: 0; }
      body { overscroll-behavior: none; }
      main > :first-child { margin-top: 0 !important; }
      main > :last-child { margin-bottom: 0 !important; }
    }
    ::-webkit-scrollbar { display: none; }
    .commercial-modal,
    .commercial-advisory-modal,
    .commercial-guide,
    #scm-guide-modal {
      display: none;
    }
    .commercial-modal.open,
    .commercial-modal.active,
    .commercial-advisory-modal.open,
    .commercial-advisory-modal.active,
    .commercial-analysis-modal.open,
    .commercial-analysis-modal.active,
    .commercial-guide.open,
    .commercial-guide.active,
    #scm-guide-modal.open,
    #scm-guide-modal.active {
      display: flex !important;
    }
    .commercial-analysis-modal {
      display: none;
    }
    .commercial-modal-open {
      overflow: hidden;
    }
    /* Dropdowns y Submenús de Navegación */
    [data-commercial-dropdown-menu] {
      display: none;
    }
    [data-commercial-dropdown-menu].is-open,
    .group\/nav:hover > [data-commercial-dropdown-menu],
    [data-commercial-dropdown]:hover > [data-commercial-dropdown-menu] {
      display: block !important;
    }
    [data-commercial-subflyout] {
      display: none;
    }
    [data-commercial-subflyout].is-open,
    .group\/sub:hover > [data-commercial-subflyout],
    [data-commercial-subgroup]:hover > [data-commercial-subflyout],
    [data-commercial-subgroup].is-open > [data-commercial-subflyout] {
      display: block !important;
    }
    .group\/nav:hover [data-commercial-dropdown-trigger] .material-symbols-outlined,
    [data-commercial-dropdown].is-open [data-commercial-dropdown-trigger] .material-symbols-outlined {
      transform: rotate(180deg);
    }
    [data-commercial-subgroup]:hover [data-commercial-subflyout-trigger] .material-symbols-outlined,
    [data-commercial-subgroup].is-open [data-commercial-subflyout-trigger] .material-symbols-outlined {
      transform: translateX(2px);
      color: #735c00;
    }
    .sicv-ai-icon-rotate {
      animation: sicv-guardian-search 1.15s ease-in-out infinite;
    }
    .sicv-search-modal__progress {
      display: flex;
      justify-content: center;
      gap: 8px;
    }
    .sicv-search-modal__progress span {
      width: 10px;
      height: 10px;
      border-radius: 50%;
      background: #F59E0B;
      animation: sicv-search-pulse 1s ease-in-out infinite;
    }
    .sicv-search-modal__progress span:nth-child(2) {
      animation-delay: 0.14s;
    }
    .sicv-search-modal__progress span:nth-child(3) {
      animation-delay: 0.28s;
    }
    @keyframes sicv-guardian-search {
      0%, 100% { transform: rotate(-8deg) scale(0.96); }
      50% { transform: rotate(8deg) scale(1.04); }
    }
    @keyframes sicv-search-pulse {
      0%, 100% { opacity: 0.35; transform: scale(0.78); }
      50% { opacity: 1; transform: scale(1); }
    }
    /* Estilos para Disponibilidad, Franja Horaria y Popups del Calendario */
    .swal2-popup .scm-calendar-availability-status {
      border-radius: 12px;
      display: grid;
      gap: 4px;
      padding: 12px !important;
      text-align: left;
    }
    .swal2-popup .scm-calendar-availability-status strong {
      font-size: 13px;
      font-weight: 700;
    }
    .swal2-popup .scm-calendar-availability-status span {
      font-size: 11px;
      font-weight: 500;
      line-height: 1.35;
    }
    .swal2-popup .scm-calendar-availability-status.is-free {
      background: #ecfdf5 !important;
      border: 1px solid #a7f3d0 !important;
      color: #047857 !important;
    }
    .swal2-popup .scm-calendar-availability-status.is-busy {
      background: #fef2f2 !important;
      border: 1px solid #fecaca !important;
      color: #b91c1c !important;
    }
    .swal2-popup .scm-calendar-full-agenda-btn {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      background: #f1f5f9;
      border: 1px solid #cbd5e1;
      border-radius: 10px;
      padding: 6px 12px;
      font-size: 12px;
      font-weight: 600;
      color: #334155;
      cursor: pointer;
      margin-top: 8px;
    }
    .swal2-popup .scm-calendar-create-shell {
      text-align: left;
    }
    /* Grilla de Tiempo para Vistas Semanal y Diaria del Calendario (estilo Google Calendar) */
    .scm-calendar-time-grid {
      display: grid;
      grid-template-columns: 64px repeat(7, minmax(104px, 1fr));
      grid-template-rows: 56px auto;
      grid-auto-rows: 12px;
      position: relative;
      background-color: #ffffff;
      border-radius: 0.75rem;
      border: 1px solid #e2e8f0;
      overflow: auto;
      max-height: min(680px, calc(100vh - 240px));
      overscroll-behavior: contain;
    }
    .scm-calendar-time-grid--day {
      grid-template-columns: 64px minmax(260px, 1fr);
    }
    .scm-calendar-time-gutter {
      position: relative;
      font-size: 10px;
      color: #64748b;
      border-right: 1px solid #e2e8f0;
      text-align: right;
      user-select: none;
      background-color: #ffffff;
    }
    .scm-calendar-time-gutter > span {
      position: absolute;
      right: 8px;
      top: -7px;
      line-height: 14px;
      background: #ffffff;
      padding-left: 2px;
    }
    .scm-calendar-time-gutter--head,
    .scm-calendar-week-head {
      position: sticky;
      top: 0;
      z-index: 30;
      background-color: #ffffff;
    }
    .scm-calendar-time-gutter--allday {
      position: sticky;
      top: 56px;
      z-index: 30;
      padding: 6px 8px 6px 0;
      font-size: 10px;
      line-height: 1.2;
      border-bottom: 1px solid #cbd5e1;
    }
    .scm-calendar-week-head {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      gap: 2px;
      border-right: 1px solid #f1f5f9;
      font-size: 11px;
      font-weight: 500;
      color: #64748b;
      text-transform: uppercase;
      letter-spacing: 0.02em;
      cursor: pointer;
    }
    .scm-calendar-week-head:disabled {
      cursor: default;
    }
    .scm-calendar-week-head strong {
      width: 32px;
      height: 32px;
      display: flex;
      align-items: center;
      justify-content: center;
      border-radius: 9999px;
      font-size: 18px;
      font-weight: 500;
      color: #1e293b;
      transition: background 0.15s;
    }
    .scm-calendar-week-head:not(:disabled):hover strong {
      background-color: #f1f5f9;
    }
    .scm-calendar-week-head.is-today {
      color: #1e3c76;
    }
    .scm-calendar-week-head.is-today strong,
    .scm-calendar-week-head.is-today:hover strong {
      background-color: #1e3c76;
      color: #ffffff;
    }
    .scm-calendar-allday-cell {
      position: sticky;
      top: 56px;
      z-index: 25;
      display: flex;
      flex-direction: column;
      gap: 2px;
      min-height: 28px;
      padding: 3px 4px 4px;
      background: #ffffff;
      border-right: 1px solid #f1f5f9;
      border-bottom: 1px solid #cbd5e1;
      min-width: 0;
    }
    .scm-calendar-allday-chip {
      display: block;
      width: 100%;
      min-width: 0;
      padding: 2px 6px;
      border-radius: 4px;
      background: color-mix(in srgb, var(--event-color, #1e3c76) 14%, #ffffff);
      color: #0f172a;
      font-size: 11px;
      line-height: 16px;
      text-align: left;
      cursor: pointer;
    }
    .scm-calendar-allday-chip span {
      display: block;
      overflow: hidden;
      white-space: nowrap;
      text-overflow: ellipsis;
    }
    .scm-calendar-allday-chip::before {
      content: "";
      float: left;
      width: 6px;
      height: 6px;
      margin: 5px 5px 0 0;
      border-radius: 9999px;
      background: var(--event-color, #1e3c76);
    }
    .scm-calendar-allday-chip:hover {
      background: color-mix(in srgb, var(--event-color, #1e3c76) 24%, #ffffff);
    }
    .scm-calendar-allday-more {
      align-self: flex-start;
      padding: 1px 6px;
      border-radius: 4px;
      font-size: 11px;
      font-weight: 600;
      color: #475569;
      cursor: pointer;
    }
    .scm-calendar-allday-more:hover {
      background: #f1f5f9;
      color: #0f172a;
    }
    .scm-calendar-time-slot {
      border: 0;
      border-right: 1px solid #f1f5f9;
      background: transparent;
      cursor: pointer;
      padding: 0;
    }
    .scm-calendar-time-gutter.is-hour-end {
      border-bottom: 0;
    }
    .scm-calendar-time-slot.is-hour-end {
      border-bottom: 1px solid #eef2f6;
    }
    .scm-calendar-time-slot:hover {
      background-color: rgba(30, 60, 118, 0.04);
    }
    .scm-calendar-time-slot.is-past,
    .scm-calendar-time-slot.is-past:hover {
      background-color: rgba(148, 163, 184, 0.09);
      cursor: not-allowed;
    }
    .scm-calendar-time-slot.is-selecting {
      background-color: rgba(30, 60, 118, 0.14) !important;
    }
    /* Inicio y fin de lo seleccionado, dentro del bloque: se ve al arrastrar y después de soltar. */
    .scm-calendar-time-slot.is-selection-start {
      position: relative;
      overflow: visible;
      z-index: 5;
    }
    .scm-calendar-time-slot.is-selection-start[data-selection-label]::after {
      content: attr(data-selection-label);
      position: absolute;
      top: 2px;
      left: 6px;
      padding: 1px 7px;
      border-radius: 999px;
      background: #1e3c76;
      color: #ffffff;
      font-size: 11px;
      font-weight: 700;
      line-height: 1.5;
      white-space: nowrap;
      pointer-events: none;
    }
    .scm-calendar-time-event {
      position: relative;
      z-index: 10;
      align-self: stretch;
      justify-self: start;
      width: calc((100% - 10px) / var(--event-cols, 1) - 1px);
      margin: 0 0 1px calc(2px + (100% - 10px) * var(--event-col, 0) / var(--event-cols, 1));
      min-height: 0;
      padding: 2px 6px;
      border-radius: 6px;
      background: color-mix(in srgb, var(--event-color, #1e3c76) 16%, #ffffff);
      border-left: 3px solid var(--event-color, #1e3c76);
      box-shadow: 0 0 0 1px #ffffff;
      font-size: 11px;
      line-height: 1.3;
      text-align: left;
      overflow: hidden;
      cursor: pointer;
      display: flex;
      flex-direction: column;
    }
    .scm-calendar-time-event:hover {
      background: color-mix(in srgb, var(--event-color, #1e3c76) 26%, #ffffff);
      z-index: 15;
    }
    .scm-calendar-time-event.is-done {
      opacity: 0.55;
    }
    .scm-calendar-time-event.is-done strong {
      text-decoration: line-through;
    }
    .scm-calendar-time-event strong {
      font-weight: 600;
      color: #0f172a;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .scm-calendar-time-event em {
      font-style: normal;
      font-weight: 400;
      font-size: 10px;
      color: #475569;
    }
    .scm-calendar-time-event.is-compact {
      justify-content: center;
      padding-top: 0;
      padding-bottom: 0;
    }
    .scm-calendar-now-line {
      position: relative;
      z-index: 20;
      pointer-events: none;
    }
    .scm-calendar-now-line::before,
    .scm-calendar-now-line::after {
      content: "";
      position: absolute;
      top: var(--now-top, 0%);
      background: #ea4335;
    }
    .scm-calendar-now-line::before {
      left: 0;
      right: 0;
      height: 2px;
      margin-top: -1px;
    }
    .scm-calendar-now-line::after {
      left: -6px;
      width: 12px;
      height: 12px;
      margin-top: -6px;
      border-radius: 9999px;
    }
    .scm-calendar-due-popover {
      position: fixed;
      z-index: 60;
      width: min(360px, calc(100vw - 24px));
      max-height: calc(100vh - 24px);
      overflow-y: auto;
      padding: 12px 16px 16px;
      background: #ffffff;
      border-radius: 12px;
      box-shadow: 0 12px 32px rgba(15, 23, 42, 0.18), 0 2px 6px rgba(15, 23, 42, 0.08);
    }
  </style>
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/tailwind.css?v=' . filemtime(SCM_PUBLIC_PATH . '/assets/css/tailwind.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/commercial-calendar.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/commercial-calendar.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/commercial-calls.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/commercial-calls.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/commercial-quotes.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/commercial-quotes.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/commercial-studies.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/commercial-studies.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/commercial-mandates.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/commercial-mandates.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/scm-loader.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/scm-loader.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/property-history-report.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/property-history-report.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/commercial-signs.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/commercial-signs.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/commercial-tools.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/commercial-tools.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/commercial-property-entry.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/commercial-property-entry.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/commercial-editor-studio.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/commercial-editor-studio.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/commercial-property-video.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/commercial-property-video.css')); ?>">
  <!-- Estilo único (el de Inmuebles) para Actividades comerciales y sus popups: va después de las hojas de cada módulo. -->
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/commercial-unified.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/commercial-unified.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/mapa-demanda/mapa-demanda.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/mapa-demanda/mapa-demanda.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/owner-report.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/owner-report.css')); ?>">
  <link rel="stylesheet" href="<?php echo esc_url($baseUrl . '/assets/css/scm-tooltip.css?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/css/scm-tooltip.css')); ?>">
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11" defer></script>
</head>
<body class="bg-background font-body-md text-on-surface antialiased">
  <div id="scm-app" class="scm-wrap w-full bg-background min-h-screen flex flex-col" data-scm-runtime="<?php echo esc_attr((string) $runtimeJson); ?>">
  <!-- Header Principal -->
  <header class="fixed top-0 left-0 right-0 z-50 bg-inverse-surface shadow-[0_1px_8px_rgba(0,0,0,0.06)] overflow-visible">
    <div class="h-28 w-full overflow-visible">
      <!-- Top Row: Identidad y Acciones Rápidas -->
      <div class="h-16 px-margin flex items-center justify-between">
        <div class="flex items-center gap-space-md">
          <a class="flex items-center gap-space-sm hover:opacity-95 transition-opacity" href="<?php echo esc_url($baseUrl . '/index.php'); ?>">
            <div class="w-9 h-9 rounded-xl bg-primary-container flex items-center justify-center shadow-sm">
              <span class="material-symbols-outlined text-on-surface text-[22px]">domain</span>
            </div>
            <div>
              <span class="font-headline-sm text-headline-sm text-on-primary tracking-tight">Dashboard Comercial</span>
              <span class="hidden xl:inline ml-space-xs font-label-sm text-label-sm text-secondary-fixed opacity-80 uppercase">SKC SuCasa Inmobiliaria</span>
            </div>
          </a>
        </div>

        <div class="flex items-center gap-space-md">
          <?php
            // «Ver guía»: abre en el Manual Digital SKC la guía de la pestaña actual, con el autologin del funcionario.
            $manualUrl = \SCM\Support\ManualLink::url(
              defined('SCM_MANUAL_URL') ? (string) SCM_MANUAL_URL : '',
              'comercial',
              $bucket,
              $bucket === 'calendario' ? $subtab : (string) ($_GET['subtab'] ?? ''),
              Auth::employeeId(),
              defined('SCM_MANUAL_TOKEN') ? (string) SCM_MANUAL_TOKEN : '',
              Auth::user()
            );
          ?>
          <?php
            // Plan estratégico: va en el encabezado, no en el menú Herramientas (su permiso sigue siendo la subpestaña
            // herramientas › plan_estrategico). data-commercial-tab="plan_estrategico" (topTabFor) lo marca activo al navegar.
            $planActive = $bucket === 'herramientas' && (string) ($data['tools_view'] ?? '') === 'plan_estrategico';
          ?>
          <?php if (in_array('herramientas', $views, true) && (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('herramientas', 'plan_estrategico'))): ?>
            <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'plan_estrategico'])); ?>" data-commercial-tab="plan_estrategico" class="<?php echo $planActive ? 'active ' : ''; ?>flex items-center gap-space-xs font-label-md text-label-md text-secondary-fixed hover:text-on-primary [&.active]:text-on-primary [&.active]:bg-surface-container-lowest/15 px-space-sm py-space-xs rounded-lg transition-colors cursor-pointer" data-scm-tip="Plan estratégico" data-scm-tip-detail="Objetivos, metas, tareas y campañas."<?php echo $planActive ? ' aria-current="page"' : ''; ?>>
              <span class="material-symbols-outlined text-[18px]" aria-hidden="true">flag</span>
              <span class="hidden lg:inline">Plan estratégico</span>
            </a>
          <?php endif; ?>
          <?php if ($manualUrl !== ''): ?>
            <a href="<?php echo esc_url($manualUrl); ?>" target="_blank" rel="noopener" data-scm-manual-link class="hidden lg:flex items-center gap-space-xs font-label-md text-label-md text-secondary-fixed hover:text-on-primary transition-colors cursor-pointer" data-scm-tip="Ver guía" data-scm-tip-detail="Abre el manual de uso en la guía de esta pantalla.">
              <span class="material-symbols-outlined text-[18px]">menu_book</span>
              <span>Ver guía</span>
            </a>
            <script>
              // La pestaña puede cambiar sin recargar la página: al hacer clic se toma la de la dirección actual.
              document.addEventListener('click', function (event) {
                var link = event.target.closest('[data-scm-manual-link]');
                if (!link) return;
                var current = new URLSearchParams(window.location.search);
                var url = new URL(link.href);
                if (current.get('tab')) {
                  url.searchParams.set('tab', current.get('tab'));
                  if (current.get('subtab')) { url.searchParams.set('subtab', current.get('subtab')); } else { url.searchParams.delete('subtab'); }
                }
                link.href = url.toString();
              });
            </script>
          <?php endif; ?>
          <?php if ($policy instanceof CommercialAccessPolicy && $policy->canManage()): ?>
            <!-- Configuración: toda configuración del panel se abre desde este menú -->
            <div class="relative" data-commercial-config>
              <button type="button" class="flex items-center gap-space-xs font-label-md text-label-md text-on-primary bg-surface-container-lowest/15 hover:bg-surface-container-lowest/25 px-space-md py-space-xs rounded-lg transition-colors cursor-pointer" id="commercial-config-trigger" aria-haspopup="true" aria-expanded="false" aria-controls="commercial-config-menu">
                <span class="material-symbols-outlined text-[18px]">settings</span>
                <span class="hidden lg:inline">Configuración</span>
                <span class="material-symbols-outlined text-[16px]">expand_more</span>
              </button>
              <div id="commercial-config-menu" class="hidden absolute right-0 top-full mt-2 w-72 bg-surface-container-lowest rounded-2xl shadow-[0_16px_36px_rgba(0,0,0,0.18)] border border-outline-variant/30 z-50 overflow-hidden text-on-surface" role="menu">
                <div class="px-4 py-2.5 bg-surface-container-low border-b border-surface-container">
                  <p class="text-[10px] font-bold uppercase tracking-wider text-secondary">Configuración comercial</p>
                </div>
                <div class="p-1 flex flex-col gap-0.5">
                  <?php
                    // Grupos como los del menú principal: cada uno abre un popup con una pestaña por sección
                    // (commercial-settings.js, `groups`). Lo técnico (plantillas, canales de avisos) es fijo en el código.
                    $configItems = [
                      ['permissions', 'lock', 'Permisos del panel', 'Vistas, acciones y cargos visibles'],
                      ['notificaciones_internas', 'notifications_active', 'Notificaciones internas', 'Quién recibe copia de cada aviso'],
                      ['actividades', 'event_note', 'Actividades comerciales', 'Calendario, cotizaciones, estudios y mandatos'],
                      ['atencion', 'support_agent', 'Seguimiento y calidad', 'Tiempos, alertas, motivos, encuestas y activación'],
                      ['inmuebles', 'home_work', 'Inmuebles', 'Avisos, actualizaciones, destacados y ubicaciones'],
                      ['herramientas', 'construction', 'Herramientas', 'Calculadora de aseo, Generador UTM y Plan estratégico'],
                      ['promocion', 'campaign', 'Promoción', 'Medios, analítica web y Material POP'],
                    ];
                  ?>
                  <?php foreach ($configItems as [$configKey, $configIcon, $configLabel, $configHint]): ?>
                    <button type="button" class="flex items-start gap-2.5 w-full text-left px-3 py-2 rounded-xl hover:bg-surface-container-low transition-colors cursor-pointer" role="menuitem" data-commercial-config-action="<?php echo esc_attr($configKey); ?>"<?php echo $configKey === 'permissions' ? ' id="commercial-open-permissions"' : ''; ?>>
                      <span class="material-symbols-outlined text-[18px] text-secondary mt-0.5"><?php echo esc_html($configIcon); ?></span>
                      <span class="min-w-0">
                        <span class="block text-xs font-semibold text-on-surface"><?php echo esc_html($configLabel); ?></span>
                        <span class="block text-[11px] text-secondary"><?php echo esc_html($configHint); ?></span>
                      </span>
                    </button>
                  <?php endforeach; ?>
                </div>
              </div>
            </div>
          <?php endif; ?>
          <!-- Campana de Notificaciones (Últimas tareas creadas) -->
          <div class="relative" data-commercial-dropdown="notifications">
            <button type="button" class="relative flex items-center justify-center w-9 h-9 rounded-xl bg-surface-container-lowest/10 text-secondary-fixed hover:text-on-primary cursor-pointer transition-colors" id="btn-notifications-bell" aria-expanded="false" aria-haspopup="true" title="Últimas tareas creadas">
              <span class="material-symbols-outlined text-[20px]">notifications</span>
              <?php if ($recentCount > 0): ?>
                <span class="absolute -top-1 -right-1 px-1.5 py-0.2 bg-[#fbbf24] text-[#1e293b] font-bold text-[10px] rounded-full flex items-center justify-center shadow-sm leading-tight min-w-[18px]"><?php echo esc_html((string) $recentCount); ?></span>
              <?php endif; ?>
            </button>
            <div id="scm-notifications-dropdown" class="absolute right-0 top-full mt-2 hidden bg-surface-container-lowest shadow-[0_16px_36px_rgba(0,0,0,0.18)] rounded-2xl w-80 sm:w-96 max-w-[92vw] z-50 border border-outline-variant/30 overflow-hidden" role="menu">
              <div class="p-4 bg-surface-container-low border-b border-surface-container flex items-center justify-between">
                <div>
                  <div class="flex items-center gap-2">
                    <span class="font-headline-sm text-[16px] font-semibold text-on-surface">Últimas Tareas Creadas</span>
                    <span class="font-label-sm text-[10px] bg-primary-container text-on-surface px-1.5 py-0.5 rounded font-bold"><?php echo esc_html((string) count($recentTickets)); ?></span>
                  </div>
                  <p class="font-body-sm text-[11px] text-on-surface-variant mt-0.5">
                    <?php echo ($policy instanceof CommercialAccessPolicy && $policy->canSeeAll('inicio')) ? 'Últimas gestiones del equipo comercial' : 'Tus gestiones comerciales asignadas'; ?>
                  </p>
                </div>
                <button type="button" class="text-secondary hover:text-on-surface p-1 rounded-lg cursor-pointer" data-commercial-close-notifications aria-label="Cerrar">
                  <span class="material-symbols-outlined text-[18px]">close</span>
                </button>
              </div>

              <div class="max-h-[360px] overflow-y-auto divide-y divide-surface-container p-1">
                <?php if (empty($recentTickets)): ?>
                  <div class="py-10 text-center text-secondary font-body-sm text-[13px]">
                    <span class="material-symbols-outlined text-[32px] opacity-40 block mb-1">inbox</span>
                    <span>No hay tareas recientes para mostrar</span>
                  </div>
                <?php else: ?>
                  <?php foreach ($recentTickets as $ticket): ?>
                    <?php
                      $ticketId = (string) ($ticket['_ID'] ?? '');
                      $ticketCode = (string) ($ticket['id_ticket'] ?? $ticketId);
                      $asunto = (string) ($ticket['asunto'] ?? 'Sin asunto');
                      $solicitante = (string) ($ticket['solicitante'] ?? $ticket['inmueble'] ?? 'Sin solicitante');
                      $asesor = (string) ($ticket['nombre_empleado'] ?? '');
                      $estado = (string) ($ticket['estado_comercial'] ?? 'Nuevo');
                      $createdTs = (int) ($ticket['fecha'] ?? 0);
                      if ($createdTs <= 0 && !empty($ticket['cct_created'])) {
                        $createdTs = strtotime((string) $ticket['cct_created']) ?: 0;
                      }
                      $timeAgo = $createdTs > 0 ? self::timeAgo($createdTs) : '';
                    ?>
                    <div class="p-3 hover:bg-surface-container-low transition-colors rounded-xl cursor-pointer" data-commercial-open-case="<?php echo esc_attr($ticketId); ?>">
                      <div class="flex items-center justify-between gap-2 mb-1">
                        <span class="font-label-md text-[11px] font-bold text-primary">#<?php echo esc_html($ticketCode ?: $ticketId); ?></span>
                        <span class="font-label-sm text-[10px] px-2 py-0.5 rounded-full font-semibold bg-surface-container text-on-surface border border-outline-variant/30"><?php echo esc_html($estado); ?></span>
                      </div>
                      <p class="font-label-md text-[13px] font-semibold text-on-surface line-clamp-1 mb-0.5"><?php echo esc_html($asunto); ?></p>
                      <div class="flex items-center justify-between text-[11px] text-on-surface-variant font-body-sm mt-1">
                        <span class="truncate max-w-[180px]"><?php echo esc_html($solicitante); ?></span>
                        <?php if ($timeAgo !== ''): ?>
                          <span class="text-secondary shrink-0 ml-1"><?php echo esc_html($timeAgo); ?></span>
                        <?php endif; ?>
                      </div>
                      <?php if ($asesor !== '' && ($policy instanceof CommercialAccessPolicy && $policy->canSeeAll('inicio'))): ?>
                        <div class="text-[10px] text-secondary mt-1 flex items-center gap-1">
                          <span class="material-symbols-outlined text-[12px]">person</span>
                          <span class="truncate"><?php echo esc_html($asesor); ?></span>
                        </div>
                      <?php endif; ?>
                    </div>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>

              <div class="p-2.5 bg-surface-container-low border-t border-surface-container text-center">
                <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => ($policy instanceof CommercialAccessPolicy && $policy->canSeeAll('inicio')) ? 'abiertos' : 'mis_tickets'])); ?>" class="font-label-md text-[12px] text-primary hover:underline font-semibold flex items-center justify-center gap-1">
                  <span>Ver todas las tareas</span>
                  <span class="material-symbols-outlined text-[14px]">arrow_forward</span>
                </a>
              </div>
            </div>
          </div>
          <div class="h-6 w-px bg-surface-container-lowest/20 hidden sm:block"></div>
          <!-- Menú del usuario: consultas personales (commercial-my-space.js) y cerrar sesión -->
          <div class="relative pl-space-xs" data-commercial-user-menu>
            <button type="button" id="commercial-user-trigger" class="flex items-center gap-space-sm p-1 pl-1.5 rounded-xl hover:bg-surface-container-lowest/10 transition-colors cursor-pointer" aria-haspopup="true" aria-expanded="false" aria-controls="commercial-user-menu" title="<?php echo esc_attr($userName); ?>">
              <span class="text-right hidden sm:block">
                <span class="block font-label-md text-label-md text-on-primary font-semibold leading-tight"><?php echo esc_html($userName); ?></span>
                <span class="block font-label-sm text-label-sm text-secondary-fixed opacity-70"><?php echo esc_html($userCargo); ?></span>
              </span>
              <span class="w-8 h-8 rounded-full bg-primary flex items-center justify-center font-semibold text-on-primary font-label-sm text-label-sm"><?php echo esc_html($userInitials); ?></span>
              <span class="material-symbols-outlined text-[18px] text-secondary-fixed">expand_more</span>
            </button>
            <div id="commercial-user-menu" class="hidden absolute right-0 top-full mt-2 w-72 bg-surface-container-lowest rounded-2xl shadow-[0_16px_36px_rgba(0,0,0,0.18)] border border-outline-variant/30 z-50 overflow-hidden text-on-surface" role="menu">
              <div class="px-4 py-3 bg-surface-container-low border-b border-surface-container flex items-center gap-3">
                <span class="w-9 h-9 rounded-full bg-primary/10 text-primary flex items-center justify-center font-semibold text-xs shrink-0"><?php echo esc_html($userInitials); ?></span>
                <span class="min-w-0">
                  <span class="block text-xs font-semibold text-on-surface truncate"><?php echo esc_html($userName); ?></span>
                  <span class="block text-[11px] text-secondary truncate"><?php echo esc_html($userCargo); ?></span>
                </span>
              </div>
              <div class="p-1 flex flex-col gap-0.5">
                <p class="px-3 pt-1.5 pb-0.5 text-[10px] font-bold uppercase tracking-wider text-secondary">Mi gestión</p>
                <?php foreach (self::USER_MENU as [$meKey, $meIcon, $meLabel, $meHint]): if ($meKey === 'calificacion' && empty($data['show_score'])) continue; ?>
                  <button type="button" class="flex items-start gap-2.5 w-full text-left px-3 py-2 rounded-xl hover:bg-surface-container-low transition-colors cursor-pointer" role="menuitem" data-commercial-me="<?php echo esc_attr($meKey); ?>">
                    <span class="material-symbols-outlined text-[18px] text-secondary mt-0.5"><?php echo esc_html($meIcon); ?></span>
                    <span class="min-w-0 flex-1">
                      <span class="flex items-center gap-1.5 text-xs font-semibold text-on-surface"><?php echo esc_html($meLabel); ?><?php if ($meKey === 'politicas'): ?><span class="hidden px-1.5 py-0.5 rounded-full bg-error-container text-on-error-container text-[10px] font-bold" data-commercial-me-pending></span><?php endif; ?></span>
                      <span class="block text-[11px] text-secondary"><?php echo esc_html($meHint); ?></span>
                    </span>
                  </button>
                <?php endforeach; ?>
                <?php $quickLinks = self::userQuickLinks($views, $policy); ?>
                <?php if ($quickLinks !== []): ?>
                  <p class="px-3 pt-2 pb-0.5 text-[10px] font-bold uppercase tracking-wider text-secondary border-t border-surface-container mt-1">Accesos rápidos</p>
                  <?php foreach ($quickLinks as $quick): ?>
                    <a class="flex items-start gap-2.5 w-full text-left px-3 py-2 rounded-xl hover:bg-surface-container-low transition-colors" role="menuitem" href="<?php echo esc_url(self::url($baseUrl, $quick['params'])); ?>">
                      <span class="material-symbols-outlined text-[18px] text-secondary mt-0.5"><?php echo esc_html($quick['icon']); ?></span>
                      <span class="min-w-0">
                        <span class="block text-xs font-semibold text-on-surface"><?php echo esc_html($quick['label']); ?></span>
                        <span class="block text-[11px] text-secondary"><?php echo esc_html($quick['hint']); ?></span>
                      </span>
                    </a>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>
              <form method="post" action="<?php echo esc_url($baseUrl . '/logout.php'); ?>" class="m-0 p-1 border-t border-surface-container">
                <?php echo \SCM\Core\App::csrf()->field('logout'); ?>
                <button type="submit" class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-xl text-xs font-semibold text-error hover:bg-error-container/40 transition-colors cursor-pointer" role="menuitem">
                  <span class="material-symbols-outlined text-[18px]">logout</span>
                  Cerrar sesión
                </button>
              </form>
            </div>
          </div>
        </div>
      </div>

      <!-- Second Row: Navegación de Pestañas con Dropdowns -->
      <div class="h-12 bg-surface-container-lowest shadow-[0_1px_8px_rgba(0,0,0,0.04)] px-margin flex items-center justify-between overflow-visible relative z-30">
        <?php echo self::renderTabs($views, $bucket === 'promocion' && ($data['promotion_sub'] ?? '') === 'destacados_portales' && in_array('inmuebles', $views, true) ? 'inmuebles' : $bucket, $filters + ['herramienta' => (string) ($data['tools_view'] ?? '')], $tabCounts, $baseUrl, $topicHierarchy, $policy); ?>
        <div class="hidden 2xl:flex items-center gap-space-xs font-label-sm text-label-sm text-on-surface-variant">
          <span class="w-2 h-2 rounded-full bg-primary-container animate-pulse"></span>
          <span>Red Operativa Online</span>
        </div>
      </div>
    </div>
  </header>

  <!-- Contenedor Principal -->
  <main class="w-full pt-28 bg-background min-h-screen flex-1">
      <div class="scm-tab-panel commercial-panel active" id="commercial-tickets-panel" data-commercial-tickets-panel aria-live="polite">
        <?php
          if ($bucket === 'sin_acceso') {
            echo self::renderAccessDenied($baseUrl);
          } elseif ($bucket === 'inicio') {
            echo self::renderHome($homeDashboard, $filters, $policy, $baseUrl, $ticketEmployees, $filterOptions, $result, $tabCounts, $userName);
          } elseif ($bucket === 'actualizaciones') {
            echo self::renderPropertyUpdatesPage($filters, $ticketEmployees, $filterOptions, $policy);
          } elseif ($bucket === 'avisos' && (string) ($data['sign_registry_html'] ?? '') !== '') {
            echo (string) $data['sign_registry_html'];
          } elseif ($bucket === 'avisos') {
            echo self::renderSignsPage($filters, $ticketEmployees, $filterOptions, $policy);
          } elseif ($bucket === 'reportes_comerciales') {
            echo self::renderReportsPage((string) ($data['report_sub'] ?? ''), $policy, $baseUrl);
          } elseif ($bucket === 'calendario') {
            echo self::renderCalendarPage($runtime['config'] ?? [], $calendarEmployees, $subtab, $policy, $baseUrl);
          } elseif ($bucket === 'inmuebles') {
            echo self::renderPropertiesPage($propertyResult, $propertyFilters, $propertyOptions, $policy, $baseUrl);
          } elseif ($bucket === 'llamadas') {
            echo (string) ($data['calls_html'] ?? '');
          } elseif ($bucket === 'cotizaciones') {
            echo (string) ($data['quotes_html'] ?? '');
          } elseif ($bucket === 'estudios') {
            echo (string) ($data['studies_html'] ?? '');
          } elseif ($bucket === 'calidad') {
            echo (string) ($data['quality_html'] ?? '');
          } elseif ($bucket === 'seguimiento') {
            echo (string) ($data['follow_up_html'] ?? '');
          } elseif ($bucket === 'captaciones_revisar') {
            echo (string) ($data['captation_html'] ?? '');
          } elseif ($bucket === 'por_calificar') {
            echo (string) ($data['qualification_html'] ?? '');
          } elseif ($bucket === 'mandatos') {
            echo (string) ($data['mandates_html'] ?? '');
          } elseif ($bucket === 'cierres') {
            echo (string) ($data['closings_html'] ?? '');
          } elseif ($bucket === 'club_pph') {
            echo (string) ($data['pph_html'] ?? '');
          } elseif ($bucket === 'precaptacion') {
            echo self::renderPrecaptacion($baseUrl, $policy instanceof CommercialAccessPolicy ? $policy->resolveNavigation('precaptacion', $_GET) : $_GET);
          } elseif ($bucket === 'anadir_aviso') {
            echo CommercialSignView::render($data['sign_service'], $policy);
          } elseif ($bucket === 'herramientas') {
            echo CommercialToolsView::render((string) ($data['tools_view'] ?? ''), $data['tools_service'] ?? null, $baseUrl, $data['tools_context'] ?? []);
          } elseif ($bucket === 'promocion') {
            echo (string) ($data['promotion_html'] ?? '');
          } elseif ($bucket === 'notificaciones') {
            // Campañas y Plantillas de correo traen su HTML; Enviar notificaciones es la pantalla de siempre.
            echo (string) ($data['campaigns_html'] ?? '') !== '' ? (string) $data['campaigns_html'] : CommercialNotificationsView::render($data['notifications_service'], $policy);
          } else {
            echo self::renderTickets($bucket, $result, $filters, $ticketEmployees, $filterOptions, $tabCounts, $policy, $baseUrl, $homeDashboard);
          }
        ?>
      </div>

    <!-- Modal de Caso / Tarea -->
    <div class="fixed inset-0 z-50 items-center justify-center p-3 sm:p-5 lg:p-7 bg-[#061D49]/50 backdrop-blur-md commercial-modal overflow-y-auto" id="commercial-case-modal" role="dialog" aria-modal="true" aria-labelledby="commercial-case-title" aria-hidden="true">
      <div class="bg-white w-full max-w-[1400px] max-h-[94vh] rounded-3xl shadow-modal border border-surface-container flex flex-col overflow-hidden relative" role="document" data-commercial-case-content>
        <div class="flex items-center justify-center py-28 text-secondary gap-3">
          <span class="w-3 h-3 rounded-full bg-[#1E3C76] animate-ping"></span>
          <p class="font-body-md text-sm font-medium">Cargando información de la tarea…</p>
        </div>
      </div>
    </div>

    <!-- Modal Detalle Completo de Inmueble -->
    <div class="fixed inset-0 z-[60] items-center justify-center p-3 sm:p-5 lg:p-7 bg-[#061D49]/60 backdrop-blur-md commercial-modal overflow-y-auto" id="commercial-property-detail-modal" role="dialog" aria-modal="true" aria-labelledby="commercial-property-detail-title" aria-hidden="true">
      <div class="bg-surface-container-lowest w-full max-w-5xl max-h-[94vh] rounded-3xl shadow-modal border border-surface-container/80 flex flex-col overflow-hidden relative text-on-surface" role="document" data-commercial-property-detail-container>
        <div class="flex items-center justify-center py-28 text-secondary gap-3">
          <span class="w-3 h-3 rounded-full bg-[#1E3C76] animate-ping"></span>
          <p class="font-body-md text-sm font-medium">Cargando información del inmueble…</p>
        </div>
      </div>
    </div>

    <!-- Historial del inmueble (Inmuebles › tarjeta): el informe consolidado del panel inmobiliario. -->
    <div class="fixed inset-0 z-[60] items-center justify-center p-3 sm:p-5 lg:p-7 bg-[#061D49]/60 backdrop-blur-md commercial-modal overflow-y-auto" id="commercial-property-history-modal" role="dialog" aria-modal="true" aria-labelledby="commercial-property-history-title" aria-hidden="true">
      <div class="bg-surface-container-lowest w-full max-w-6xl max-h-[94vh] rounded-3xl shadow-modal border border-surface-container flex flex-col overflow-hidden relative text-on-surface" role="document">
        <div class="px-5 py-4 bg-surface-container-low border-b border-surface-container flex items-center justify-between gap-3">
          <div>
            <span class="font-label-sm text-secondary uppercase font-semibold">Inmuebles</span>
            <h2 class="font-headline-sm text-headline-sm text-on-surface" id="commercial-property-history-title">Historial del inmueble</h2>
          </div>
          <div class="flex items-center gap-2">
            <button type="button" class="px-3 py-1.5 rounded-lg bg-primary text-white hover:bg-primary/90 text-xs font-semibold transition-all shadow-xs cursor-pointer flex items-center gap-1 disabled:opacity-50" data-commercial-property-history-pdf disabled>
              <span class="material-symbols-outlined text-[14px]">picture_as_pdf</span>
              <span>Descargar PDF</span>
            </button>
            <button type="button" class="w-8 h-8 rounded-full hover:bg-surface-container-high text-secondary flex items-center justify-center cursor-pointer" data-commercial-close-property-history aria-label="Cerrar">
              <span class="material-symbols-outlined text-[20px]">close</span>
            </button>
          </div>
        </div>
        <div class="overflow-y-auto p-3 sm:p-5 bg-surface" data-commercial-property-history-content></div>
      </div>
    </div>

    <!-- Guía y Permisos -->
    <?php echo CommercialGuideView::render(); ?>
    <?php if ($policy instanceof CommercialAccessPolicy && $policy->canManage()): ?>
      <?php echo self::renderPermissions($policy, $commercialEmployeeCargos); ?>
    <?php endif; ?>
  </main>

  </div>

  <?php // Primero: vigila las peticiones de todos los demás scripts. ?>
  <?php echo SessionGuardView::tags($baseUrl); ?>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/scm-admin.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/scm-admin.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/admin-dashboard-runtime.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/admin-dashboard-runtime.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-dashboard.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-dashboard.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-settings.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-settings.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-reports.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-reports.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-budget-views.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-budget-views.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-my-space.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-my-space.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-calls.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-calls.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/scm-tooltip.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/scm-tooltip.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-property-whatsapp.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-property-whatsapp.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/scm-paste-images.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/scm-paste-images.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-owner-requests.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-owner-requests.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-owner-notices.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-owner-notices.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-sale-reviews.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-sale-reviews.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-property-checks.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-property-checks.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-property-data.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-property-data.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-captation-quality.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-captation-quality.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-price-review.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-price-review.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-market-samples.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-market-samples.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/scm-loader.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/scm-loader.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/scm-multiselect.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/scm-multiselect.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/scm-form-drafts.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/scm-form-drafts.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/property-history-report.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/property-history-report.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-closure.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-closure.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-neighborhoods.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-neighborhoods.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-client-requirements.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-client-requirements.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-task-referral.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-task-referral.js')); ?>" defer></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-task-origin.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-task-origin.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-task-recovery.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-task-recovery.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-contact.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-contact.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-purchase-offers.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-purchase-offers.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-follow-up.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-follow-up.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-captation.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-captation.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-quotes.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-quotes.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-studies.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-studies.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-mandate-form.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-mandate-form.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-mandates.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-mandates.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-pph.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-pph.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-calendar-form.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-calendar-form.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-calendar-schedule.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-calendar-schedule.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-notifications.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-notifications.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-signs.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-signs.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-sign-control.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-sign-control.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-tools.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-tools.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-calculators.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-calculators.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-utm.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-utm.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/mapa-demanda/mapa-demanda.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/mapa-demanda/mapa-demanda.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-routes-map.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-routes-map.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-routes-compare.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-routes-compare.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-demand-map.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-demand-map.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-property-map.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-property-map.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-property-entry.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-property-entry.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-property-media.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-property-media.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-property-video-scenes.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-property-video-scenes.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-property-video.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-property-video.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-ai-eraser.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-ai-eraser.js')); ?>" data-worker-version="<?php echo esc_attr(hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-ai-eraser-worker.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-editor-tools.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-editor-tools.js')); ?>" data-worker-version="<?php echo esc_attr(hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-image-worker.js')); ?>"></script>
  <script src="<?php echo esc_url($baseUrl . '/assets/js/commercial-media-editor.js?v=' . hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-media-editor.js')); ?>"></script>
</body>
</html>
<?php
    return (string) ob_get_clean();
  }

  public static function renderAccessDenied(string $baseUrl): string
  {
    ob_start();
?>
    <section data-commercial-access-denied class="px-4 md:px-margin py-12 sm:py-16">
      <div class="mx-auto max-w-xl rounded-2xl border border-surface-container bg-white p-6 sm:p-10 shadow-card text-center">
        <div class="mx-auto w-16 h-16 rounded-2xl bg-primary-container flex items-center justify-center text-on-surface"><span class="material-symbols-outlined text-[32px]" aria-hidden="true">lock</span></div>
        <p class="mt-5 text-xs font-semibold text-secondary uppercase tracking-wide">Acceso restringido · 403</p>
        <h2 class="mt-2 text-headline-md font-semibold text-on-surface focus:outline-none">No tienes permiso para entrar a esta página</h2>
        <p class="mt-3 text-sm text-secondary leading-relaxed">Tu cargo no tiene acceso a esta sección. Puedes volver al inicio o solicitar el permiso a un administrador.</p>
        <a data-commercial-denied-home href="<?php echo esc_url(rtrim($baseUrl, '/') . '/index.php'); ?>" class="mt-6 inline-flex items-center justify-center gap-2 min-h-[44px] rounded-xl bg-primary-container hover:bg-primary-fixed-dim px-5 py-3 text-sm font-semibold text-on-surface focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inverse-surface"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">home</span>Ir al inicio</a>
      </div>
    </section>
<?php
    return (string) ob_get_clean();
  }

  /**
   * @param array<int,string> $views
   * @param array<string,mixed> $filters
   * @param array<string,int> $tabCounts
   * @param array<int,array<string,mixed>> $topicHierarchy
   * @param mixed $policy
   */
  public static function renderTabs(array $views, string $bucket, array $filters, array $tabCounts, string $baseUrl, array $topicHierarchy = [], $policy = null): string
  {
    $taskViews = ['abiertos', 'mis_tickets', 'postergados', 'cerrados', 'todas'];
    $isTaskActive = in_array($bucket, $taskViews, true);
    $portfolioLinks = self::portfolioLinks($views, $policy);
    // Sin conteo (no se pudo calcular), la entrada conserva su etiqueta.
    $propertyBadge = static fn(string $view, string $label): string => isset($tabCounts["inmuebles.{$view}"]) ? number_format((int) $tabCounts["inmuebles.{$view}"]) : $label;
    $activeClasses = 'bg-primary-container text-on-surface font-semibold rounded-lg shadow-sm';
    $inactiveClasses = 'text-on-surface-variant hover:text-on-surface rounded-lg transition-colors whitespace-nowrap';

    $canSeeAll = $policy instanceof CommercialAccessPolicy && $policy->canSeeAll('inmuebles');

    $openCount = (int) ($tabCounts['abiertos'] ?? 0);
    $myCount = (int) ($tabCounts['mis_tickets'] ?? 0);
    $postponedCount = (int) ($tabCounts['postergados'] ?? 0);
    $closedCount = (int) ($tabCounts['cerrados'] ?? 0);
    $allTasksCount = (int) ($tabCounts['todas'] ?? 0);

    ob_start();
?>
    <div class="min-w-0" data-commercial-tabs data-active-classes="<?php echo esc_attr($activeClasses); ?>">
    <nav class="hidden lg:flex items-center gap-0.5 xl:gap-space-sm overflow-visible py-space-xs" aria-label="Navegación principal">
      <!-- Pestaña Inicio -->
      <?php if (in_array('inicio', $views, true)): ?>
        <a class="flex items-center gap-space-xs px-2 xl:px-3 py-space-xs transition-colors whitespace-nowrap font-label-md text-label-md <?php echo $bucket === 'inicio' ? ($activeClasses . ' active') : $inactiveClasses; ?>" data-commercial-tab="inicio" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inicio'])); ?>"<?php echo $bucket === 'inicio' ? ' aria-current="page"' : ''; ?>>
          <span class="material-symbols-outlined text-[16px]" aria-hidden="true">home</span>
          Inicio
        </a>
      <?php endif; ?>

      <!-- Dropdown Calendario Comercial (Mi calendario, Calendario equipo, Vencimientos) -->
      <?php if (in_array('calendario', $views, true)): ?>
        <div class="relative group/nav" data-commercial-dropdown="calendario">
          <button type="button" class="flex items-center gap-space-xs px-2 xl:px-3 py-space-xs font-label-md text-label-md <?php echo $bucket === 'calendario' ? ($activeClasses . ' active') : $inactiveClasses; ?> cursor-pointer select-none" data-commercial-tab="calendario" data-commercial-dropdown-trigger="calendario" aria-expanded="false">
            <span class="material-symbols-outlined text-[16px]">calendar_month</span>
            <span>Calendario</span>
            <span class="material-symbols-outlined text-[16px] group-hover/nav:rotate-180 transition-transform">expand_more</span>
          </button>
          <div class="absolute left-0 top-full hidden group-hover/nav:block bg-surface-container-lowest shadow-[0_12px_32px_rgba(0,0,0,0.14)] rounded-2xl py-space-xs min-w-[240px] z-50 border border-outline-variant/30 text-on-surface" data-commercial-dropdown-menu="calendario">
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('calendario', 'mine')): ?>
            <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="calendario" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'calendario', 'subtab' => 'mine'])); ?>">
              <span class="material-symbols-outlined text-[18px] text-primary">calendar_today</span>
              <div>
                <span class="block font-semibold text-on-surface">Mi calendario</span>
                <span class="block text-[11px] text-secondary">Agenda personal operativa</span>
              </div>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('calendario', 'team')): ?>
            <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="calendario" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'calendario', 'subtab' => 'team'])); ?>">
              <span class="material-symbols-outlined text-[18px] text-secondary">groups</span>
              <div>
                <span class="block font-semibold text-on-surface">Calendario equipo</span>
                <span class="block text-[11px] text-secondary">Disponibilidad de consultores</span>
              </div>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('calendario', 'due')): ?>
            <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="calendario" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'calendario', 'subtab' => 'due'])); ?>">
              <span class="material-symbols-outlined text-[18px] text-error">schedule</span>
              <div>
                <span class="block font-semibold text-on-surface">Vencimientos</span>
                <span class="block text-[11px] text-secondary">Control mensual de atrasos</span>
              </div>
            </a>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>

      <!-- Actividades comerciales: registrar (precaptación, aviso), gestión de tareas, actualizaciones y avisos en fachada -->
      <?php $commercialViews = array_merge(['llamadas', 'precaptacion', 'cotizaciones', 'estudios', 'mandatos', 'cierres', 'club_pph', 'anadir_aviso', 'actualizaciones', 'avisos', 'seguimiento', 'captaciones_revisar', 'por_calificar', 'calidad'], $taskViews); ?>
      <?php if (array_intersect($commercialViews, $views) !== []): ?>
        <div class="relative group/nav" data-commercial-dropdown="comerciales">
          <button type="button" class="flex items-center gap-space-xs px-2 xl:px-3 py-space-xs font-label-md text-label-md <?php echo ($isTaskActive || in_array($bucket, ['llamadas', 'precaptacion', 'cotizaciones', 'estudios', 'mandatos', 'cierres', 'club_pph', 'anadir_aviso', 'actualizaciones', 'avisos', 'seguimiento', 'captaciones_revisar', 'por_calificar', 'calidad'], true)) ? ($activeClasses . ' active') : $inactiveClasses; ?> cursor-pointer select-none" data-commercial-tab="comerciales" data-commercial-dropdown-trigger="comerciales" aria-expanded="false">
            <span class="material-symbols-outlined text-[16px]" aria-hidden="true">business_center</span>
            <span>Actividades comerciales</span>
            <span class="material-symbols-outlined text-[16px] group-hover/nav:rotate-180 transition-transform" aria-hidden="true">expand_more</span>
          </button>
          <div class="absolute left-0 top-full hidden group-hover/nav:block bg-surface-container-lowest shadow-[0_12px_32px_rgba(0,0,0,0.14)] rounded-2xl p-1 z-50 border border-outline-variant/30 text-on-surface" data-commercial-dropdown-menu="comerciales">
            <div class="flex flex-col md:flex-row md:items-start gap-1">
            <?php if ($portfolioLinks !== []): ?>
            <div class="min-w-[220px] md:border-r md:border-surface-container md:pr-1" data-commercial-menu-section="portafolio">
              <div class="flex items-center gap-1.5 px-3 pt-2 pb-1 font-label-sm text-[11px] uppercase font-semibold text-secondary"><span class="material-symbols-outlined text-[15px]" aria-hidden="true">folder_shared</span><span>Mi portafolio</span></div>
              <div class="p-1 space-y-0.5">
                <?php foreach ($portfolioLinks as $portfolioLink): ?>
                <?php if (!empty($portfolioLink['heading'])): ?>
                <div class="px-3 pt-2 pb-0.5 text-[11px] font-semibold text-secondary" data-commercial-portfolio-heading><?php echo esc_html($portfolioLink['heading']); ?></div>
                <?php endif; ?>
                <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="<?php echo esc_attr($portfolioLink['tab']); ?>" href="<?php echo esc_url(self::url($baseUrl, ['tab' => $portfolioLink['tab']] + $portfolioLink['params'])); ?>">
                  <span class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-[18px] text-tertiary" aria-hidden="true"><?php echo esc_html($portfolioLink['icon']); ?></span>
                    <span><?php echo esc_html($portfolioLink['label']); ?></span>
                  </span>
                  <?php $portfolioCount = $portfolioLink['tab'] === 'mis_tickets' ? $myCount : ($portfolioLink['tab'] === 'inmuebles' ? ($tabCounts[isset($portfolioLink['params']['destacado']) ? 'inmuebles.mis_destacados' : 'inmuebles.mis_inmuebles'] ?? null) : null); ?>
                  <?php if ($portfolioCount !== null): ?>
                    <span class="font-label-sm text-label-sm bg-primary-container px-space-xs py-0.5 rounded text-on-surface font-semibold"><?php echo esc_html(number_format($portfolioCount)); ?></span>
                  <?php endif; ?>
                </a>
                <?php endforeach; ?>
              </div>
            </div>
            <?php endif; ?>
            <?php if (array_intersect(['llamadas', 'precaptacion', 'cotizaciones', 'estudios', 'mandatos', 'cierres', 'club_pph', 'anadir_aviso', 'actualizaciones', 'avisos'], $views)): ?>
            <div class="min-w-[250px]">
            <?php if (array_intersect(['llamadas', 'precaptacion', 'club_pph', 'anadir_aviso'], $views)): ?>
              <div class="flex items-center gap-1.5 px-3 pt-2 pb-1 font-label-sm text-[11px] uppercase font-semibold text-secondary"><span class="material-symbols-outlined text-[15px]" aria-hidden="true">edit_note</span><span>Registrar</span></div>
              <?php if (in_array('llamadas', $views, true)): ?>
              <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="llamadas" href="<?php echo esc_url(self::url($baseUrl, ['tab'=>'llamadas'])); ?>">
                <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">call</span><span>Llamadas</span>
              </a>
              <?php endif; ?>
              <?php // Precaptación como Avisos en fachada: el formulario es su propia página (subpestaña registrar), no un popup sobre el listado. ?>
              <?php if (in_array('precaptacion', $views, true) && (!$policy instanceof CommercialAccessPolicy || ($policy->canSubview('precaptacion', 'registrar') && $policy->canAct('precaptacion_crear')))): ?>
              <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="precaptacion" data-commercial-precaptacion-link="registrar" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'precaptacion', 'subtab' => 'registrar'])); ?>">
                <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">add_location_alt</span>
                <span>Añadir precaptación</span>
              </a>
              <?php endif; ?>
              <?php // Registrar aliado es su propia página (subpestaña registrar), no una ventana sobre el listado. ?>
              <?php if (in_array('club_pph', $views, true) && (!$policy instanceof CommercialAccessPolicy || ($policy->canSubview('club_pph', 'registrar') && $policy->canAct('pph_registrar')))): ?>
              <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="club_pph" data-commercial-pph-link="registrar" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'club_pph', 'subtab' => 'registrar'])); ?>">
                <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">person_add</span><span>Club PPH</span>
              </a>
              <?php endif; ?>
              <?php if (in_array('anadir_aviso', $views, true)): ?>
              <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="anadir_aviso" href="<?php echo esc_url(self::url($baseUrl, ['tab'=>'anadir_aviso'])); ?>">
                <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">add_photo_alternate</span><span>Añadir aviso</span>
              </a>
              <?php endif; ?>
            <?php endif; ?>
            <?php $teamRecordViews = array_values(array_filter(['precaptacion', 'cotizaciones', 'estudios', 'mandatos', 'cierres', 'club_pph', 'avisos'], static fn(string $v): bool => in_array($v, $views, true) && !self::duplicatesPortfolio($v, $policy))); ?>
            <?php // Registros es el listado del equipo: quien solo ve lo suyo ya lo tiene en Mi portafolio (Mis cotizaciones…), sin repetirlo aquí. ?>
            <?php if ($teamRecordViews !== []): ?>
              <div class="flex items-center gap-1.5 px-3 pt-2 pb-1 font-label-sm text-[11px] uppercase font-semibold text-secondary"><span class="material-symbols-outlined text-[15px]" aria-hidden="true">folder_open</span><span>Registros</span></div>
              <?php // El listado del equipo, solo para quien lo ve; las de la persona están en Mi portafolio › Mis precaptaciones. ?>
              <?php if (in_array('precaptacion', $views, true) && (!$policy instanceof CommercialAccessPolicy || ($policy->canSubview('precaptacion', 'listado') && $policy->canSeeAll('precaptacion')))): ?>
              <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="precaptacion" data-commercial-precaptacion-link="listado" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'precaptacion', 'subtab' => 'listado'])); ?>">
                <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">list_alt</span>
                <span>Precaptaciones</span>
              </a>
              <?php endif; ?>
              <?php if (in_array('cotizaciones', $teamRecordViews, true)): ?>
              <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="cotizaciones" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'cotizaciones'])); ?>">
                <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">request_quote</span><span>Cotizaciones</span>
              </a>
              <?php endif; ?>
              <?php if (in_array('estudios', $teamRecordViews, true)): ?>
              <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="estudios" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'estudios'])); ?>">
                <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">verified_user</span><span>Estudios</span>
              </a>
              <?php endif; ?>
              <?php if (in_array('mandatos', $teamRecordViews, true)): ?>
              <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="mandatos" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'mandatos'])); ?>">
                <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">contract_edit</span><span>Mandatos</span>
              </a>
              <?php endif; ?>
              <?php if (in_array('cierres', $teamRecordViews, true)): ?>
              <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="cierres" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'cierres'])); ?>">
                <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">handshake</span><span>Hojas de cierre</span>
              </a>
              <?php endif; ?>
              <?php if (in_array('avisos', $teamRecordViews, true)): ?>
              <?php // Avisos nuevos y retoques registrados por el equipo; las de la persona están en Mi portafolio › Mis avisos. ?>
              <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="avisos" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'avisos', 'vista' => \SCM\Views\CommercialSignRegistryView::MODE])); ?>">
                <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">signpost</span><span>Avisos</span>
              </a>
              <?php endif; ?>
              <?php if (in_array('club_pph', $teamRecordViews, true)): ?>
              <?php // Una sola entrada: Historial de puntos, Premios otorgados y Fondo PPH son píldoras dentro de la vista (CommercialClubPphView::page). ?>
              <?php $pphSections = array_keys(\SCM\Views\CommercialClubPphView::SECTIONS); $pphFirst = null; foreach ($pphSections as $pphKey) { if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('club_pph', $pphKey)) { $pphFirst = $pphKey; break; } } ?>
              <?php if ($pphFirst !== null): ?>
              <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="club_pph" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'club_pph', 'subtab' => $pphFirst])); ?>">
                <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true"><?php echo esc_html(\SCM\Views\CommercialClubPphView::SECTIONS[$pphFirst][0]); ?></span><span>Club PPH</span>
              </a>
              <?php endif; ?>
              <?php endif; ?>
            <?php endif; ?>
            <?php if (in_array('actualizaciones', $views, true)): ?>
              <div class="flex items-center gap-1.5 px-3 pt-2 pb-1 font-label-sm text-[11px] uppercase font-semibold text-secondary"><span class="material-symbols-outlined text-[15px]" aria-hidden="true">published_with_changes</span><span><?php echo esc_html(self::controlTitle('actualizaciones', $policy)); ?></span></div>
              <a class="flex items-center justify-between px-space-md py-space-sm font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="actualizaciones" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'actualizaciones', 'estado_actualizacion' => 'OK'])); ?>">
                <span>Al Día</span>
                <span class="font-label-sm text-label-sm bg-surface-container px-space-xs py-0.5 rounded text-on-surface">Activo</span>
              </a>
              <a class="flex items-center justify-between px-space-md py-space-sm font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="actualizaciones" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'actualizaciones', 'estado_actualizacion' => 'Alerta'])); ?>">
                <span>En Alerta</span>
                <span class="font-label-sm text-label-sm bg-tertiary-fixed text-on-tertiary-fixed px-space-xs py-0.5 rounded font-semibold">Alerta</span>
              </a>
              <a class="flex items-center justify-between px-space-md py-space-sm font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="actualizaciones" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'actualizaciones', 'estado_actualizacion' => 'Vencido'])); ?>">
                <span>Vencidos</span>
                <span class="font-label-sm text-label-sm bg-error-container text-on-error-container px-space-xs py-0.5 rounded font-semibold">Vencido</span>
              </a>
            <?php endif; ?>
            <?php if (in_array('avisos', $views, true)): ?>
              <div class="flex items-center gap-1.5 px-3 pt-2 pb-1 font-label-sm text-[11px] uppercase font-semibold text-secondary"><span class="material-symbols-outlined text-[15px]" aria-hidden="true">signpost</span><span><?php echo esc_html(self::controlTitle('avisos', $policy)); ?></span></div>
              <?php if (isset($tabCounts['avisos.' . CommercialSignControlView::MODE])): $signsToSolve = (int) $tabCounts['avisos.' . CommercialSignControlView::MODE]; ?>
              <a class="flex items-center justify-between px-space-md py-space-sm font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="avisos" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'avisos', 'vista' => CommercialSignControlView::MODE])); ?>">
                <span>Avisos por resolver</span>
                <?php if ($signsToSolve > 0): ?><span class="font-label-sm text-label-sm bg-error-container text-on-error-container px-space-xs py-0.5 rounded font-semibold"><?php echo esc_html(number_format($signsToSolve, 0, ',', '.')); ?></span><?php endif; ?>
              </a>
              <?php endif; ?>
              <a class="flex items-center justify-between px-space-md py-space-sm font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="avisos" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'avisos', 'estado_aviso' => 'Vencido'])); ?>">
                <span>Retoques Vencidos</span>
                <span class="font-label-sm text-label-sm bg-error-container text-on-error-container px-space-xs py-0.5 rounded font-semibold">Vencidos</span>
              </a>
              <a class="flex items-center justify-between px-space-md py-space-sm font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="avisos" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'avisos', 'estado_aviso' => 'Alerta'])); ?>">
                <span>Avisos por Vencer</span>
                <span class="font-label-sm text-label-sm bg-tertiary-fixed text-on-tertiary-fixed px-space-xs py-0.5 rounded font-semibold">Alerta</span>
              </a>
              <a class="flex items-center justify-between px-space-md py-space-sm font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="avisos" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'avisos', 'estado_aviso' => 'Atrasado'])); ?>">
                <span>Nuevos sin Colocar</span>
                <span class="font-label-sm text-label-sm bg-secondary-fixed text-on-secondary-fixed px-space-xs py-0.5 rounded font-semibold">Pendientes</span>
              </a>
              <a class="flex items-center justify-between px-space-md py-space-sm font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="avisos" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'avisos'])); ?>">
                <span>Rutas Operativas</span>
                <span class="material-symbols-outlined text-secondary text-[16px]">near_me</span>
              </a>
            <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (array_intersect(array_diff($taskViews, ['mis_tickets']), $views) !== []): ?>
            <div class="min-w-[280px] max-w-[340px] md:border-l first:md:border-l-0 md:border-surface-container md:pl-1 first:md:pl-0" data-commercial-menu-section="tareas">
              <div class="flex items-center gap-1.5 px-3 pt-2 pb-1 font-label-sm text-[11px] uppercase font-semibold text-secondary"><span class="material-symbols-outlined text-[15px]" aria-hidden="true">task_alt</span><span>Gestión de tareas</span></div>
            <!-- Vistas Rápidas -->
            <div class="p-1 space-y-0.5">
              <?php if (in_array('abiertos', $views, true)): ?>
                <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="abiertos" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'abiertos'])); ?>">
                  <span class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-[18px] text-primary">inbox</span>
                    <span>Tareas Abiertas</span>
                  </span>
                  <span class="font-label-sm text-label-sm bg-surface-container px-space-xs py-0.5 rounded text-on-surface font-semibold"><?php echo esc_html(number_format($openCount)); ?></span>
                </a>
              <?php endif; ?>
              <?php if (in_array('seguimiento', $views, true) && !self::duplicatesPortfolio('seguimiento', $policy)): ?>
                <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="seguimiento" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'seguimiento'])); ?>">
                  <span class="material-symbols-outlined text-[18px] text-error">notifications_active</span>
                  <span>Alertas de seguimiento</span>
                </a>
              <?php endif; ?>
              <?php if (in_array('captaciones_revisar', $views, true) && !self::duplicatesPortfolio('captaciones_revisar', $policy)): ?>
                <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="captaciones_revisar" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'captaciones_revisar'])); ?>">
                  <span class="material-symbols-outlined text-[18px] text-primary">rule</span>
                  <span>Captaciones por revisar</span>
                </a>
              <?php endif; ?>
              <?php if (in_array('por_calificar', $views, true) && !self::duplicatesPortfolio('por_calificar', $policy)): ?>
                <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="por_calificar" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'por_calificar'])); ?>">
                  <span class="material-symbols-outlined text-[18px] text-primary">fact_check</span>
                  <span>Búsquedas por calificar</span>
                </a>
              <?php endif; ?>
              <?php if (in_array('calidad', $views, true)): ?>
                <a class="flex items-center gap-2 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="calidad" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'calidad'])); ?>">
                  <span class="material-symbols-outlined text-[18px] text-primary">reviews</span>
                  <span>Encuestas de calidad</span>
                </a>
              <?php endif; ?>
              <?php if (in_array('postergados', $views, true)): ?>
                <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="postergados" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'postergados'])); ?>">
                  <span class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-[18px] text-secondary">hourglass_empty</span>
                    <span>Tareas Postergadas</span>
                  </span>
                  <span class="font-label-sm text-label-sm bg-surface-container px-space-xs py-0.5 rounded text-on-surface font-semibold"><?php echo esc_html(number_format($postponedCount)); ?></span>
                </a>
              <?php endif; ?>
              <?php if (in_array('cerrados', $views, true)): ?>
                <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="cerrados" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'cerrados'])); ?>">
                  <span class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-[18px] text-outline">task_alt</span>
                    <span>Tareas Cerradas</span>
                  </span>
                  <span class="font-label-sm text-label-sm bg-surface-container px-space-xs py-0.5 rounded text-on-surface font-semibold"><?php echo esc_html(number_format($closedCount)); ?></span>
                </a>
              <?php endif; ?>
              <?php /* Solo para quien ve Abiertas, Postergadas y Cerradas de todo el equipo (CommercialAccessPolicy::DERIVED_VIEWS). */ ?>
              <?php if (in_array('todas', $views, true)): ?>
                <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="todas" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'todas'])); ?>">
                  <span class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-[18px] text-primary">select_all</span>
                    <span>Todas las tareas</span>
                  </span>
                  <span class="font-label-sm text-label-sm bg-surface-container px-space-xs py-0.5 rounded text-on-surface font-semibold"><?php echo esc_html(number_format($allTasksCount)); ?></span>
                </a>
              <?php endif; ?>
              <?php if (in_array('calendario', $views, true) && (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('calendario', 'due'))): ?>
                <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="calendario" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'calendario', 'subtab' => 'due'])); ?>">
                  <span class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-[18px] text-error">event_upcoming</span>
                    <span>Calendario de vencimientos</span>
                  </span>
                </a>
              <?php endif; ?>
            </div>

            <!-- Desglose por Tema de Ayuda y Estado Comercial -->
            <?php if (in_array('abiertos', $views, true) && !empty($topicHierarchy)): ?>
              <div class="my-1 border-t border-surface-container"></div>
              <div class="px-3 py-1 font-label-sm uppercase font-semibold text-secondary flex items-center justify-between">
                <span>Por Tema de Ayuda</span>
                <span class="text-[10px] text-secondary/70">Estados &rsaquo;</span>
              </div>
              <div class="p-1 space-y-0.5 overflow-visible">
                <?php foreach ($topicHierarchy as $th): ?>
                  <?php
                    $topicName = (string) ($th['topic'] ?? '');
                    $topicTotal = (int) ($th['total'] ?? 0);
                    $statuses = (array) ($th['statuses'] ?? []);
                  ?>
                  <div class="relative group/sub" data-commercial-subgroup>
                    <div class="flex items-center justify-between px-3 py-1.5 rounded-xl text-body-sm hover:bg-surface-container-low transition-colors">
                      <a class="flex-1 font-medium text-on-surface hover:text-primary transition-colors flex items-center justify-between" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'abiertos', 'tema' => $topicName])); ?>" data-commercial-tab="abiertos">
                        <span class="truncate max-w-[170px]" title="<?php echo esc_attr($topicName); ?>"><?php echo esc_html($topicName); ?></span>
                        <span class="font-label-sm text-[11px] bg-surface-container px-1.5 py-0.5 rounded text-on-surface font-semibold ml-1"><?php echo esc_html((string) $topicTotal); ?></span>
                      </a>
                      <?php if (!empty($statuses)): ?>
                        <button type="button" class="ml-1 p-1 -mr-1 text-secondary hover:text-primary rounded-lg transition-colors cursor-pointer flex items-center justify-center" data-commercial-subflyout-trigger aria-label="Ver estados comerciales de <?php echo esc_attr($topicName); ?>" title="Ver estados">
                          <span class="material-symbols-outlined text-[16px] transition-transform group-hover/sub:translate-x-0.5" aria-hidden="true">chevron_right</span>
                        </button>
                      <?php endif; ?>
                    </div>

                    <!-- Flyout Submenu a la derecha con Estados Comerciales del Tema -->
                    <?php if (!empty($statuses)): ?>
                      <div class="absolute left-full top-0 pl-1.5 hidden group-hover/sub:block z-50 pointer-events-auto" data-commercial-subflyout>
                        <div class="bg-surface-container-lowest shadow-[0_12px_32px_rgba(0,0,0,0.18)] rounded-2xl py-2 min-w-[220px] max-w-[280px] border border-outline-variant/30 p-1.5 space-y-1">
                          <div class="px-3 py-1.5 border-b border-surface-container pb-1.5 mb-1 bg-surface-container-low/50 rounded-xl">
                            <div class="flex items-center justify-between">
                              <span class="font-label-sm uppercase font-bold text-on-surface text-[11px] block truncate"><?php echo esc_html($topicName); ?></span>
                              <span class="font-label-sm text-[10px] bg-primary-container text-on-surface px-1.5 py-0.2 rounded font-bold"><?php echo esc_html((string) $topicTotal); ?></span>
                            </div>
                            <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'abiertos', 'tema' => $topicName])); ?>" class="text-[11px] text-primary hover:underline font-semibold flex items-center gap-1 mt-1" data-commercial-tab="abiertos">
                              <span>Ver todas las tareas</span>
                              <span class="material-symbols-outlined text-[12px]">arrow_forward</span>
                            </a>
                          </div>
                          <div class="max-h-[260px] overflow-y-auto space-y-0.5 pr-1">
                            <?php foreach ($statuses as $st): ?>
                              <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'abiertos', 'tema' => $topicName, 'estado' => $st['status']])); ?>" class="flex items-center justify-between px-2.5 py-1.5 rounded-xl text-[12px] text-on-surface hover:bg-surface-container hover:text-primary transition-colors font-medium" data-commercial-tab="abiertos">
                                <span class="truncate"><?php echo esc_html($st['status']); ?></span>
                                <span class="font-label-sm text-secondary bg-surface-container-high px-1.5 py-0.5 rounded text-[10px] ml-1 font-semibold"><?php echo esc_html((string) $st['total']); ?></span>
                              </a>
                            <?php endforeach; ?>
                          </div>
                        </div>
                      </div>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            </div>
            <?php endif; ?>
            </div>
          </div>
        </div>
      <?php endif; ?>

      <!-- Dropdown Inmuebles (Públicos, Pendientes por publicar, No públicos, Destacados, Solicitudes, Mis inmuebles) -->
      <?php if (in_array('inmuebles', $views, true)): ?>
        <div class="relative group/nav" data-commercial-dropdown="inmuebles">
          <button type="button" class="flex items-center gap-space-xs px-2 xl:px-3 py-space-xs font-label-md text-label-md <?php echo $bucket === 'inmuebles' ? ($activeClasses . ' active') : $inactiveClasses; ?> cursor-pointer select-none" data-commercial-tab="inmuebles" data-commercial-dropdown-trigger="inmuebles" aria-expanded="false">
            <span class="material-symbols-outlined text-[16px]">domain</span>
            <span>Inmuebles</span>
            <span class="material-symbols-outlined text-[16px] group-hover/nav:rotate-180 transition-transform">expand_more</span>
          </button>
          <div class="absolute left-0 top-full hidden group-hover/nav:block bg-surface-container-lowest shadow-[0_12px_32px_rgba(0,0,0,0.14)] rounded-2xl py-space-xs min-w-[270px] z-50 border border-outline-variant/30 text-on-surface" data-commercial-dropdown-menu="inmuebles">
            <div class="flex items-start gap-1">
            <div class="min-w-[270px]" data-commercial-menu-section="inventario">
              <div class="px-3 pt-1.5 pb-1 font-label-sm text-[11px] uppercase font-semibold text-secondary">Inventario</div>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'publicos')): ?>
            <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'publicos'])); ?>">
              <span class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-emerald-600">public</span>
                <span>Inmuebles públicos</span>
              </span>
              <span class="font-label-sm text-[11px] bg-emerald-100 text-emerald-800 px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html($propertyBadge('publicos', 'Portal')); ?></span>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'pendientes')): ?>
            <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'pendientes'])); ?>">
              <span class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-amber-600">pending_actions</span>
                <span>Pendientes por publicar</span>
              </span>
              <span class="font-label-sm text-[11px] bg-amber-100 text-amber-800 px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html($propertyBadge('pendientes', 'Borrador')); ?></span>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'negocio_desistido')): ?>
            <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'negocio_desistido'])); ?>">
              <span class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-error">undo</span>
                <span><?php echo $canSeeAll ? 'Negocio desistido' : 'Mis inmuebles con negocio desistido'; ?></span>
              </span>
              <span class="font-label-sm text-[11px] bg-error-container text-error px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html($propertyBadge('negocio_desistido', 'Por publicar')); ?></span>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'adelantados')): ?>
            <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'adelantados'])); ?>">
              <span class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-primary">pin</span>
                <span><?php echo $canSeeAll ? 'Códigos adelantados' : 'Mis códigos adelantados'; ?></span>
              </span>
              <span class="font-label-sm text-[11px] bg-primary/10 text-primary px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html($propertyBadge('adelantados', 'Por completar')); ?></span>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'solicitudes_propietario')): ?>
            <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'solicitudes_propietario'])); ?>">
              <span class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-primary">contact_mail</span>
                <span><?php echo $canSeeAll ? 'Solicitudes del propietario' : 'Solicitudes de mis propietarios'; ?></span>
              </span>
              <span class="font-label-sm text-[11px] bg-primary/10 text-primary px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html($propertyBadge('solicitudes_propietario', 'Pendientes')); ?></span>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'avisos_propietario')): ?>
            <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'avisos_propietario'])); ?>">
              <span class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-primary">forward_to_inbox</span>
                <span><?php echo $canSeeAll ? 'Avisos a propietarios' : 'Avisos a mis propietarios'; ?></span>
              </span>
              <span class="font-label-sm text-[11px] bg-primary/10 text-primary px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html($propertyBadge('avisos_propietario', 'Por atender')); ?></span>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'ventas_revisar')): ?>
            <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'ventas_revisar'])); ?>">
              <span class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-primary">real_estate_agent</span>
                <span><?php echo $canSeeAll ? 'Ventas por revisar' : 'Mis ventas por revisar'; ?></span>
              </span>
              <span class="font-label-sm text-[11px] bg-primary/10 text-primary px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html($propertyBadge('ventas_revisar', 'Por revisar')); ?></span>
            </a>
            <?php endif; ?>
            <?php if ($policy instanceof CommercialAccessPolicy && $policy->canSubview('inmuebles', 'datos_tipo')): ?>
            <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'datos_tipo'])); ?>">
              <span class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-primary">square_foot</span>
                <span><?php echo $canSeeAll ? 'Lotes y datos por completar' : 'Mis lotes y datos'; ?></span>
              </span>
              <span class="font-label-sm text-[11px] bg-primary/10 text-primary px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html($propertyBadge('datos_tipo', 'Por validar')); ?></span>
            </a>
            <?php endif; ?>
            <?php if ($policy instanceof CommercialAccessPolicy && $policy->canSubview('inmuebles', 'calidad_captacion')): ?>
            <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'calidad_captacion'])); ?>">
              <span class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-primary">fact_check</span>
                <span><?php echo $canSeeAll ? 'Calidad de la captación' : 'Calidad de mis captaciones'; ?></span>
              </span>
              <span class="font-label-sm text-[11px] bg-primary/10 text-primary px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html($propertyBadge('calidad_captacion', 'Por evaluar')); ?></span>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'precios_atipicos')): ?>
            <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'precios_atipicos'])); ?>">
              <span class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-primary">price_check</span>
                <span><?php echo $canSeeAll ? 'Precios atípicos por m²' : 'Mis inmuebles con precio atípico'; ?></span>
              </span>
              <span class="font-label-sm text-[11px] bg-primary/10 text-primary px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html($propertyBadge('precios_atipicos', 'Por revisar')); ?></span>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'no_publicos')): ?>
            <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'no_publicos'])); ?>">
              <span class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-secondary">inventory_2</span>
                <span>Inmuebles no públicos</span>
              </span>
              <span class="font-label-sm text-[11px] bg-surface-container text-on-surface px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html($propertyBadge('no_publicos', 'Cerrados')); ?></span>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'todos')): ?>
            <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'todos'])); ?>">
              <span class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-primary">apps</span>
                <span>Todos los inmuebles</span>
              </span>
              <span class="font-label-sm text-[11px] bg-surface-container text-on-surface px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html($propertyBadge('todos', 'Todos')); ?></span>
            </a>
            <?php endif; ?>
            </div>
            <div class="min-w-[280px] border-l border-surface-container pl-1">
            <?php // Todo lo de destacados en un solo grupo: lo del equipo para quien lo administra y lo de la persona (HighlightsAdminView::links). ?>
            <?php // Cupos por persona, Historial y Premium están en la barra que sale arriba de todas estas páginas. ?>
            <?php $highlightLinks = array_diff_key(\SCM\Views\Promotion\HighlightsAdminView::links($policy), ['cupos' => 1, 'historial' => 1, 'premium' => 1]); ?>
            <?php if ($highlightLinks !== []): ?>
            <div data-commercial-menu-section="destacados">
              <div class="px-3 pt-1.5 pb-1 font-label-sm text-[11px] uppercase font-semibold text-secondary">Destacados en portales</div>
              <?php foreach ($highlightLinks as $highlightKey => [$highlightLabel, $highlightIcon, $highlightParams, $highlightCount]): ?>
              <?php $highlightTotal = $tabCounts[$highlightCount] ?? ($highlightKey === 'activos' ? ($tabCounts['inmuebles.destacados'] ?? null) : null); ?>
              <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles"<?php echo $highlightKey === 'mis_destacados' ? ' data-commercial-my-featured' : ''; ?> href="<?php echo esc_url(self::url($baseUrl, $highlightParams)); ?>">
                <span class="flex items-center gap-2">
                  <span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true"><?php echo esc_html($highlightIcon); ?></span>
                  <span><?php echo esc_html($highlightLabel); ?></span>
                </span>
                <?php if ($highlightTotal !== null): ?><span class="font-label-sm text-[11px] <?php echo $highlightKey === 'pendientes' && (int) $highlightTotal > 0 ? 'bg-primary-container' : 'bg-surface-container'; ?> text-on-surface px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html(number_format((int) $highlightTotal)); ?></span><?php endif; ?>
              </a>
              <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="my-1 border-t border-surface-container"></div>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'mis_inmuebles')): ?>
            <a class="flex items-center justify-between px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="inmuebles" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'mis_inmuebles'])); ?>">
              <span class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-primary">person_pin</span>
                <span class="font-semibold text-primary">Mis inmuebles</span>
              </span>
              <span class="font-label-sm text-[11px] bg-primary-container text-on-surface px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html($propertyBadge('mis_inmuebles', 'Personal')); ?></span>
            </a>
            <?php endif; ?>
            </div>
            </div>
          </div>
        </div>
      <?php endif; ?>

      <!-- Dropdown Promoción: las subpestañas de SUBVIEWS['promocion'] que el cargo puede abrir, por grupos (PROMOTION_GROUPS) -->
      <?php if (in_array('promocion', $views, true)): ?>
        <div class="relative group/nav" data-commercial-dropdown="promocion">
          <button type="button" class="flex items-center gap-space-xs px-2 xl:px-3 py-space-xs font-label-md text-label-md <?php echo $bucket === 'promocion' ? ($activeClasses . ' active') : $inactiveClasses; ?> cursor-pointer select-none" data-commercial-tab="promocion" data-commercial-dropdown-trigger="promocion" aria-expanded="false">
            <span class="material-symbols-outlined text-[16px]" aria-hidden="true">campaign</span>
            <span>Promoción</span>
            <span class="material-symbols-outlined text-[16px] group-hover/nav:rotate-180 transition-transform" aria-hidden="true">expand_more</span>
          </button>
          <div class="absolute left-0 top-full hidden group-hover/nav:block bg-surface-container-lowest shadow-[0_12px_32px_rgba(0,0,0,0.14)] rounded-2xl py-space-xs min-w-[260px] z-50 border border-outline-variant/30 text-on-surface" data-commercial-dropdown-menu="promocion">
            <?php $promoGroups = self::promotionGroups($policy); ?>
            <div class="flex items-start gap-1">
            <?php foreach (self::PROMOTION_COLUMNS as $promoColumn): ?>
              <?php $promoColumn = array_intersect_key($promoGroups, array_flip($promoColumn)); ?>
              <?php if ($promoColumn === []) continue; ?>
              <div class="w-[220px] xl:w-[250px] border-l first:border-l-0 border-surface-container pl-1 first:pl-0">
              <?php foreach ($promoColumn as $promoTitle => $promoItems): ?>
                <div class="px-3 pt-2 pb-1 font-label-sm text-[11px] uppercase font-semibold text-secondary" data-promotion-group><?php echo esc_html($promoTitle); ?></div>
                <?php foreach ($promoItems as $promoKey => $promoLabel): ?>
                <?php [$promoIcon, $promoHint] = self::promotionMenu($promoKey); ?>
                <a class="flex items-center gap-2.5 px-3 py-1.5 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="promocion" href="<?php echo esc_url(self::url($baseUrl, ['tab' => $promoKey])); ?>">
                  <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true"><?php echo esc_html($promoIcon); ?></span>
                  <div>
                    <span class="block font-semibold text-on-surface"><?php echo esc_html($promoLabel); ?></span>
                    <?php if ($promoHint !== ''): ?><span class="block text-[11px] text-secondary"><?php echo esc_html($promoHint); ?></span><?php endif; ?>
                  </div>
                </a>
                <?php endforeach; ?>
              <?php endforeach; ?>
              </div>
            <?php endforeach; ?>
            </div>
          </div>
        </div>
      <?php endif; ?>

      <!-- Dropdown Reportes e informes: un grupo por REPORT_GROUPS que abre a un lado sus subpestañas (las que el cargo puede abrir) -->
      <?php if (in_array('reportes_comerciales', $views, true)): ?>
        <?php $reportLabels = CommercialAccessPolicy::SUBVIEWS['reportes_comerciales']; ?>
        <div class="relative group/nav" data-commercial-dropdown="reportes_comerciales">
          <button type="button" class="flex items-center gap-space-xs px-2 xl:px-3 py-space-xs whitespace-nowrap font-label-md text-label-md <?php echo $bucket === 'reportes_comerciales' ? ($activeClasses . ' active') : $inactiveClasses; ?> cursor-pointer select-none" data-commercial-tab="reportes_comerciales" data-commercial-dropdown-trigger="reportes_comerciales" aria-expanded="false">
            <span class="material-symbols-outlined text-[16px]" aria-hidden="true">receipt_long</span>
            <span>Reportes e informes</span>
            <span class="material-symbols-outlined text-[16px] group-hover/nav:rotate-180 transition-transform" aria-hidden="true">expand_more</span>
          </button>
          <div class="absolute right-0 top-full hidden group-hover/nav:block bg-surface-container-lowest shadow-[0_12px_32px_rgba(0,0,0,0.14)] rounded-2xl p-1.5 min-w-[340px] z-50 border border-outline-variant/30 text-on-surface" data-commercial-dropdown-menu="reportes_comerciales">
            <?php // Mis reportes y Mis reportes de avisos van sueltos, de primeros (REPORT_STANDALONE); luego los grupos. ?>
            <?php foreach (self::allowedStandaloneReports($policy) as $reportKey): ?>
              <?php [$reportIcon, $reportHint] = self::REPORT_MENU[$reportKey]; ?>
              <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="reportes_comerciales" data-report-standalone="<?php echo esc_attr($reportKey); ?>" href="<?php echo esc_url(self::url($baseUrl, ['tab' => $reportKey])); ?>">
                <span class="w-8 h-8 rounded-lg bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]" aria-hidden="true"><?php echo esc_html($reportIcon); ?></span></span>
                <div>
                  <span class="block font-semibold text-on-surface"><?php echo esc_html($reportLabels[$reportKey]); ?></span>
                  <span class="block text-[11px] text-secondary"><?php echo esc_html($reportHint); ?></span>
                </div>
              </a>
            <?php endforeach; ?>
            <?php if (self::allowedStandaloneReports($policy) !== [] && self::allowedReportGroups($policy) !== []): ?><div class="my-1 border-t border-surface-container"></div><?php endif; ?>
            <?php foreach (self::allowedReportGroups($policy) as $reportGroup => $reportSubs): ?>
              <?php [$groupTitle, $groupIcon, $groupHint] = self::REPORT_GROUPS[$reportGroup]; ?>
              <?php if (self::reportGroupIsDirect($reportGroup, $reportSubs)): ?>
                <?php // Una sola entrada: abre la primera subpestaña; Cuentas de cobro es pestaña dentro de la página. ?>
                <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="reportes_comerciales" data-report-group="<?php echo esc_attr($reportGroup); ?>" data-report-direct href="<?php echo esc_url(self::url($baseUrl, ['tab' => $reportSubs[0]])); ?>">
                  <span class="w-8 h-8 rounded-lg bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]" aria-hidden="true"><?php echo esc_html($groupIcon); ?></span></span>
                  <div>
                    <span class="block font-semibold text-on-surface"><?php echo esc_html($groupTitle); ?></span>
                    <span class="block text-[11px] text-secondary"><?php echo esc_html($groupHint); ?></span>
                  </div>
                </a>
                <?php continue; ?>
              <?php endif; ?>
              <div class="relative group/sub" data-commercial-subgroup data-report-group="<?php echo esc_attr($reportGroup); ?>">
                <div class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors cursor-pointer select-none">
                  <span class="w-8 h-8 rounded-lg bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]" aria-hidden="true"><?php echo esc_html($groupIcon); ?></span></span>
                  <div class="flex-1 min-w-0">
                    <span class="block font-semibold text-on-surface"><?php echo esc_html($groupTitle); ?></span>
                    <span class="block text-[11px] text-secondary"><?php echo esc_html($groupHint); ?></span>
                  </div>
                  <span class="font-label-sm text-[11px] bg-surface-container text-on-surface px-2 py-0.5 rounded-full font-semibold"><?php echo esc_html((string) count($reportSubs)); ?></span>
                  <button type="button" class="p-1 -mr-1 text-secondary hover:text-primary rounded-lg transition-colors cursor-pointer flex items-center justify-center" data-commercial-subflyout-trigger aria-label="Ver las opciones de <?php echo esc_attr($groupTitle); ?>">
                    <span class="material-symbols-outlined text-[16px] transition-transform" aria-hidden="true">chevron_right</span>
                  </button>
                </div>
                <?php // Las opciones del grupo abren hacia la derecha. ?>
                <div class="absolute left-full top-0 pl-1.5 hidden group-hover/sub:block z-50 pointer-events-auto" data-commercial-subflyout>
                  <div class="bg-surface-container-lowest shadow-[0_12px_32px_rgba(0,0,0,0.18)] rounded-2xl p-1.5 min-w-[290px] border border-outline-variant/30">
                    <div class="px-3 py-1.5 mb-1 font-label-sm uppercase text-[11px] font-bold text-secondary"><?php echo esc_html($groupTitle); ?></div>
                    <?php foreach ($reportSubs as $reportKey): ?>
                      <?php [$reportIcon, $reportHint] = self::REPORT_MENU[$reportKey]; ?>
                      <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="reportes_comerciales" href="<?php echo esc_url(self::url($baseUrl, ['tab' => $reportKey])); ?>">
                        <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true"><?php echo esc_html($reportIcon); ?></span>
                        <div>
                          <span class="block font-semibold text-on-surface"><?php echo esc_html($reportLabels[$reportKey]); ?></span>
                          <span class="block text-[11px] text-secondary"><?php echo esc_html($reportHint); ?></span>
                        </div>
                      </a>
                    <?php endforeach; ?>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
            <?php if (self::canSeeManagementReports($policy)): ?>
              <?php // Tablero externo: abre en otra pestaña (sin data-commercial-tab, para que la navegación del panel no lo tome). ?>
              <?php if (self::allowedStandaloneReports($policy) !== [] || self::allowedReportGroups($policy) !== []): ?><div class="my-1 border-t border-surface-container"></div><?php endif; ?>
              <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-report-external="reportes_gerenciales" href="<?php echo esc_url(self::managementReportsEntryUrl()); ?>" target="_blank" rel="noopener noreferrer">
                <span class="w-8 h-8 rounded-lg bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">analytics</span></span>
                <div class="flex-1 min-w-0">
                  <span class="block font-semibold text-on-surface">Reportes gerenciales</span>
                  <span class="block text-[11px] text-secondary">Informe anual por actividad (abre en otra pestaña)</span>
                </div>
                <span class="material-symbols-outlined text-[16px] text-secondary" aria-hidden="true">open_in_new</span>
              </a>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>

      <!-- Dropdown Notificaciones: una entrada por subpestaña de SUBVIEWS['notificaciones'] que el cargo puede abrir -->
      <?php if (in_array('notificaciones', $views, true)): ?>
        <div class="relative group/nav" data-commercial-dropdown="notificaciones">
          <button type="button" class="flex items-center gap-space-xs px-2 xl:px-3 py-space-xs whitespace-nowrap font-label-md text-label-md <?php echo $bucket === 'notificaciones' ? ($activeClasses . ' active') : $inactiveClasses; ?> cursor-pointer select-none" data-commercial-tab="notificaciones" data-commercial-dropdown-trigger="notificaciones" aria-expanded="false">
            <span class="material-symbols-outlined text-[16px]" aria-hidden="true">forward_to_inbox</span>
            <span>Notificaciones</span>
            <span class="material-symbols-outlined text-[16px] group-hover/nav:rotate-180 transition-transform" aria-hidden="true">expand_more</span>
          </button>
          <div class="absolute right-0 top-full hidden group-hover/nav:block bg-surface-container-lowest shadow-[0_12px_32px_rgba(0,0,0,0.14)] rounded-2xl py-space-xs min-w-[260px] z-50 border border-outline-variant/30 text-on-surface" data-commercial-dropdown-menu="notificaciones">
            <?php foreach (CommercialAccessPolicy::SUBVIEWS['notificaciones'] as $notifKey => $notifLabel): ?>
              <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('notificaciones', $notifKey)): ?>
              <?php [$notifIcon, $notifHint] = self::NOTIFICATION_MENU[$notifKey] ?? ['mail', '']; ?>
              <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="notificaciones" href="<?php echo esc_url(self::url($baseUrl, ['tab' => $notifKey])); ?>">
                <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true"><?php echo esc_html($notifIcon); ?></span>
                <div>
                  <span class="block font-semibold text-on-surface"><?php echo esc_html($notifLabel); ?></span>
                  <?php if ($notifHint !== ''): ?><span class="block text-[11px] text-secondary"><?php echo esc_html($notifHint); ?></span><?php endif; ?>
                </div>
              </a>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>

      <!-- Dropdown Herramientas (Simulador de ingreso neto, Ganancia ocasional, Calculadora de mercado, Calculadora de aseo, Inteligencia inmobiliaria, Generador UTM). El Plan estratégico va en el encabezado. -->
      <?php if (in_array('herramientas', $views, true)): ?>
        <div class="relative group/nav" data-commercial-dropdown="herramientas">
          <button type="button" class="flex items-center gap-space-xs px-2 xl:px-3 py-space-xs font-label-md text-label-md <?php echo $bucket === 'herramientas' && (string) ($filters['herramienta'] ?? '') !== 'plan_estrategico' ? ($activeClasses . ' active') : $inactiveClasses; ?> cursor-pointer select-none" data-commercial-tab="herramientas" data-commercial-dropdown-trigger="herramientas" aria-expanded="false">
            <span class="material-symbols-outlined text-[16px]" aria-hidden="true">handyman</span>
            <span>Herramientas</span>
            <span class="material-symbols-outlined text-[16px] group-hover/nav:rotate-180 transition-transform" aria-hidden="true">expand_more</span>
          </button>
          <div class="absolute right-0 top-full hidden group-hover/nav:block bg-surface-container-lowest shadow-[0_12px_32px_rgba(0,0,0,0.14)] rounded-2xl py-space-xs min-w-[260px] z-50 border border-outline-variant/30 text-on-surface" data-commercial-dropdown-menu="herramientas">
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('herramientas', 'simulador_ingreso_neto')): ?>
            <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="herramientas" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'simulador_ingreso_neto'])); ?>">
              <span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">savings</span>
              <div>
                <span class="block font-semibold text-on-surface">Simulador de ingreso neto</span>
                <span class="block text-[11px] text-secondary">Neto al propietario y crédito preaprobado</span>
              </div>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('herramientas', 'ganancia_ocasional')): ?>
            <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="herramientas" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'ganancia_ocasional'])); ?>">
              <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">calculate</span>
              <div>
                <span class="block font-semibold text-on-surface">Ganancia ocasional</span>
                <span class="block text-[11px] text-secondary">Impuesto por la venta de un inmueble</span>
              </div>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('herramientas', 'calculadora_mercado')): ?>
            <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="herramientas" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'calculadora_mercado'])); ?>">
              <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">query_stats</span>
              <div>
                <span class="block font-semibold text-on-surface">Calculadora de mercado</span>
                <span class="block text-[11px] text-secondary">Precio por m² de venta y arriendo</span>
              </div>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('herramientas', 'calculadora_aseo')): ?>
            <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="herramientas" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'calculadora_aseo'])); ?>">
              <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">cleaning_services</span>
              <div>
                <span class="block font-semibold text-on-surface">Calculadora de aseo</span>
                <span class="block text-[11px] text-secondary">Cotización del servicio de aseo</span>
              </div>
            </a>
            <?php endif; ?>
            <?php /* Inteligencia inmobiliaria: una sola entrada a su página, que tiene una tarjeta por herramienta. */ ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('herramientas', 'inteligencia_inmobiliaria')): ?>
            <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="herramientas" data-commercial-intelligence-menu href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inteligencia_inmobiliaria'])); ?>">
              <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">insights</span>
              <div>
                <span class="block font-semibold text-on-surface">Inteligencia inmobiliaria</span>
                <span class="block text-[11px] text-secondary">Oportunidades de renta y mapa de cobertura</span>
              </div>
            </a>
            <?php endif; ?>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('herramientas', 'generador_utm')): ?>
            <a class="flex items-center gap-2.5 px-3 py-2 rounded-xl font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface transition-colors" data-commercial-tab="herramientas" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'generador_utm'])); ?>">
              <span class="material-symbols-outlined text-[18px] text-secondary" aria-hidden="true">link</span>
              <div>
                <span class="block font-semibold text-on-surface">Generador UTM</span>
                <span class="block text-[11px] text-secondary">Enlaces de campaña con fuente y medio</span>
              </div>
            </a>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>
    </nav>
    <div class="relative group/nav lg:hidden" data-commercial-dropdown="mobile">
      <button type="button" class="flex items-center gap-2 min-h-[44px] text-sm font-medium text-on-surface" data-commercial-dropdown-trigger="mobile" aria-expanded="false" aria-label="Abrir navegación comercial">
        <span class="material-symbols-outlined text-[20px]" aria-hidden="true">menu</span>
        <span><?php echo esc_html(in_array($bucket, ['actualizaciones', 'avisos'], true) ? self::controlTitle($bucket, $policy, $filters) : (CommercialAccessPolicy::VIEWS[$bucket] ?? 'Navegación')); ?></span>
        <span class="material-symbols-outlined text-[18px]" aria-hidden="true">expand_more</span>
      </button>
      <?php
        // Menú móvil: las mismas secciones del encabezado de escritorio, en acordeón (una abierta a la vez) y con íconos.
        $mobileSections = self::mobileNavSections($views, $baseUrl, $policy, $portfolioLinks, $tabCounts);
        $mobileOpen = self::mobileSectionOf($bucket);
        if (!isset($mobileSections[$mobileOpen]) || $mobileOpen === 'top') {
          $mobileOpen = 'portafolio';
        }
      ?>
      <nav class="absolute left-0 top-full hidden bg-surface-container-lowest border border-surface-container rounded-3xl shadow-modal p-2 w-[min(22rem,calc(100vw-1.5rem))] max-h-[78vh] overflow-y-auto overscroll-contain z-50 space-y-1" data-commercial-dropdown-menu="mobile" aria-label="Navegación móvil">
        <?php foreach ($mobileSections as $sectionKey => [$sectionTitle, $sectionIcon, $sectionItems]): ?>
          <?php if ($sectionKey === 'top'): ?>
            <div class="grid grid-cols-2 gap-1.5 py-1" data-mobile-nav-section="top">
              <?php foreach ($sectionItems as $item): ?>
                <a class="flex items-center gap-2 px-3 py-2.5 rounded-2xl text-sm font-semibold <?php echo $item['tab'] === $bucket ? 'bg-inverse-surface text-on-secondary' : 'bg-surface-container-low text-on-surface hover:bg-surface-container'; ?>" data-commercial-tab="<?php echo esc_attr($item['tab']); ?>" href="<?php echo esc_url($item['href']); ?>">
                  <span class="material-symbols-outlined text-[20px]" aria-hidden="true"><?php echo esc_html($item['icon']); ?></span>
                  <span class="truncate"><?php echo esc_html($item['label']); ?></span>
                </a>
              <?php endforeach; ?>
            </div>
            <?php continue; ?>
          <?php endif; ?>
          <details class="group rounded-2xl open:bg-surface-container-low/60" name="scm-mobile-nav" data-mobile-nav-section="<?php echo esc_attr($sectionKey); ?>"<?php echo $sectionKey === $mobileOpen ? ' open' : ''; ?>>
            <summary class="flex items-center gap-3 px-2.5 py-2.5 rounded-2xl cursor-pointer select-none list-none [&::-webkit-details-marker]:hidden hover:bg-surface-container-low">
              <span class="w-9 h-9 rounded-xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[20px]" aria-hidden="true"><?php echo esc_html($sectionIcon); ?></span></span>
              <span class="flex-1 text-sm font-bold text-on-surface"><?php echo esc_html($sectionTitle); ?></span>
              <span class="text-[11px] font-semibold bg-surface-container text-on-surface px-2 py-0.5 rounded-full"><?php echo esc_html((string) count(array_filter($sectionItems, static fn(array $i): bool => $i['href'] !== ''))); ?></span>
              <span class="material-symbols-outlined text-[20px] text-secondary transition-transform group-open:rotate-180" aria-hidden="true">expand_more</span>
            </summary>
            <div class="pb-2 px-1.5 space-y-0.5">
              <?php foreach ($sectionItems as $item): ?>
                <?php if ($item['href'] === ''): ?>
                  <div class="px-3 pt-2.5 pb-1 text-[11px] font-bold uppercase tracking-wide text-secondary"><?php echo esc_html($item['label']); ?></div>
                  <?php continue; ?>
                <?php endif; ?>
                <?php if (!empty($item['external'])): ?>
                  <a class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm text-on-surface hover:bg-surface-container-lowest" data-report-external="reportes_gerenciales" href="<?php echo esc_url($item['href']); ?>" target="_blank" rel="noopener noreferrer">
                    <span class="material-symbols-outlined text-[19px] text-secondary" aria-hidden="true"><?php echo esc_html($item['icon']); ?></span>
                    <span class="flex-1"><?php echo esc_html($item['label']); ?></span>
                    <span class="material-symbols-outlined text-[16px] text-secondary" aria-hidden="true">open_in_new</span>
                  </a>
                  <?php continue; ?>
                <?php endif; ?>
                <a class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm text-on-surface hover:bg-surface-container-lowest" data-commercial-tab="<?php echo esc_attr($item['tab']); ?>" href="<?php echo esc_url($item['href']); ?>">
                  <span class="material-symbols-outlined text-[19px] text-secondary" aria-hidden="true"><?php echo esc_html($item['icon']); ?></span>
                  <span class="flex-1 min-w-0"><?php echo esc_html($item['label']); ?></span>
                </a>
              <?php endforeach; ?>
            </div>
          </details>
        <?php endforeach; ?>
      </nav>
    </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /** Sección del menú móvil de cada vista: las mismas del encabezado de escritorio. */
  public static function mobileSectionOf(string $view): string
  {
    if (in_array($view, ['inicio', 'calendario'], true)) {
      return 'top';
    }
    if ($view === 'mis_tickets') {
      return 'portafolio';
    }
    return in_array($view, ['inmuebles', 'promocion', 'reportes_comerciales', 'notificaciones', 'herramientas'], true) ? $view : 'actividades';
  }

  /**
   * Secciones del menú móvil con lo que el cargo puede abrir: clave => [título, ícono, entradas]. Cada entrada es
   * ['label','tab','href','icon']; con href vacío es un subtítulo. Solo quedan las secciones con alguna entrada.
   * @param array<int,string> $views
   * @param CommercialAccessPolicy|null $policy
   * @param array<int,array<string,mixed>> $portfolioLinks
   * @param array<string,int> $tabCounts Una entrada que depende de él (Avisos por resolver) solo sale si viene su conteo.
   * @return array<string,array{0:string,1:string,2:array<int,array{label:string,tab:string,href:string,icon:string,external?:bool}>}>
   */
  public static function mobileNavSections(array $views, string $baseUrl, $policy, array $portfolioLinks, array $tabCounts = []): array
  {
    $sections = [
      'portafolio' => ['Mi portafolio', 'folder_shared', []],
      'top' => ['', '', []],
      'actividades' => ['Actividades comerciales', 'business_center', []],
      'inmuebles' => ['Inmuebles', 'apartment', []],
      'promocion' => ['Promoción', 'campaign', []],
      'reportes_comerciales' => ['Reportes e informes', 'receipt_long', []],
      'notificaciones' => ['Notificaciones', 'forward_to_inbox', []],
      'herramientas' => ['Herramientas', 'handyman', []],
    ];
    $icons = [
      'inicio' => 'home', 'calendario' => 'calendar_month', 'llamadas' => 'call', 'cotizaciones' => 'request_quote', 'estudios' => 'verified_user',
      'mandatos' => 'contract_edit', 'cierres' => 'handshake', 'club_pph' => 'diversity_3', 'anadir_aviso' => 'add_photo_alternate',
      'actualizaciones' => 'published_with_changes', 'avisos' => 'signpost', 'abiertos' => 'inbox', 'postergados' => 'hourglass_empty',
      'cerrados' => 'task_alt', 'todas' => 'select_all', 'seguimiento' => 'notifications_active', 'captaciones_revisar' => 'rule', 'por_calificar' => 'fact_check', 'calidad' => 'reviews',
    ];
    $toolIcons = ['simulador_ingreso_neto' => 'savings', 'ganancia_ocasional' => 'calculate', 'calculadora_mercado' => 'query_stats', 'calculadora_aseo' => 'cleaning_services', 'calculadora_rentabilidad' => 'percent', 'mapa_barrios' => 'view_in_ar', 'generador_utm' => 'link', 'plan_estrategico' => 'flag'];
    $intelligenceListed = false;
    $item = static fn(string $label, string $tab, array $params, string $icon): array => ['label' => $label, 'tab' => $tab, 'href' => $params === [] ? '' : self::url($baseUrl, $params), 'icon' => $icon];
    $heading = static fn(string $label): array => ['label' => $label, 'tab' => '', 'href' => '', 'icon' => ''];
    $can = static fn(string $view, string $sub): bool => !$policy instanceof CommercialAccessPolicy || $policy->canSubview($view, $sub);

    foreach ($portfolioLinks as $link) {
      if (!empty($link['heading'])) {
        $sections['portafolio'][2][] = $heading((string) $link['heading']);
      }
      $sections['portafolio'][2][] = $item((string) $link['label'], (string) $link['tab'], ['tab' => (string) $link['tab']] + (array) $link['params'], (string) ($link['icon'] ?? 'chevron_right'));
    }
    foreach ($views as $view) {
      if ($view === 'mis_tickets' || !isset(CommercialAccessPolicy::VIEWS[$view])) {
        continue;
      }
      $section = self::mobileSectionOf($view);
      $teamRecord = !self::duplicatesPortfolio($view, $policy);
      $list = &$sections[$section][2];
      if ($view === 'club_pph') {
        if (!$policy instanceof CommercialAccessPolicy || ($policy->canSubview('club_pph', 'registrar') && $policy->canAct('pph_registrar'))) {
          $list[] = $item(CommercialAccessPolicy::SUBVIEWS['club_pph']['registrar'], 'club_pph', ['tab' => 'club_pph', 'subtab' => 'registrar'], 'person_add');
        }
        foreach (array_keys(\SCM\Views\CommercialClubPphView::SECTIONS) as $pphKey) {
          if ($teamRecord && $can('club_pph', $pphKey)) {
            $list[] = $item(CommercialAccessPolicy::VIEWS['club_pph'], 'club_pph', ['tab' => 'club_pph', 'subtab' => $pphKey], 'diversity_3');
            break;
          }
        }
      } elseif ($view === 'precaptacion') {
        foreach (CommercialAccessPolicy::SUBVIEWS['precaptacion'] as $key => $label) {
          if ($key === 'mias' || ($policy instanceof CommercialAccessPolicy && (!$policy->canSubview('precaptacion', $key) || ($key === 'registrar' && !$policy->canAct('precaptacion_crear')) || ($key === 'listado' && !$policy->canSeeAll('precaptacion'))))) {
            continue;
          }
          $list[] = $item($label, 'precaptacion', ['tab' => 'precaptacion', 'subtab' => $key], $key === 'registrar' ? 'add_location_alt' : 'list_alt');
        }
      } elseif ($view === 'inmuebles') {
        foreach (self::propertyViews($policy instanceof CommercialAccessPolicy && $policy->canSeeAll('inmuebles')) as $key => $property) {
          if (!in_array($key, ['mis_inmuebles', 'destacados', 'mis_solicitudes'], true) && $can('inmuebles', $key)) {
            $list[] = $item((string) $property['label'], 'inmuebles', ['tab' => 'inmuebles', 'property_subtab' => $key], (string) $property['icon']);
          }
        }
        // Destacados: el mismo grupo del menú de escritorio (Mis destacados ya está en Mi portafolio).
        $highlightLinks = array_diff_key(\SCM\Views\Promotion\HighlightsAdminView::links($policy), ['mis_destacados' => true]);
        if ($highlightLinks !== []) {
          $list[] = $heading('Destacados en portales');
          foreach ($highlightLinks as [$label, $icon, $params]) {
            $list[] = $item($label, 'inmuebles', $params, $icon);
          }
        }
      } elseif ($view === 'reportes_comerciales') {
        // Igual que en escritorio: los sueltos, cada grupo directo como una sola entrada y los demás con su subtítulo.
        $labels = CommercialAccessPolicy::SUBVIEWS['reportes_comerciales'];
        foreach (self::allowedStandaloneReports($policy) as $key) {
          $list[] = $item($labels[$key], $view, ['tab' => $key], self::REPORT_MENU[$key][0]);
        }
        foreach (self::allowedReportGroups($policy) as $group => $subs) {
          [$title, $icon] = self::REPORT_GROUPS[$group];
          if (self::reportGroupIsDirect($group, $subs)) {
            $list[] = $item($title, $view, ['tab' => $subs[0]], $icon);
            continue;
          }
          $list[] = $heading($title);
          foreach ($subs as $key) {
            $list[] = $item($labels[$key], $view, ['tab' => $key], self::REPORT_MENU[$key][0]);
          }
        }
        if (self::canSeeManagementReports($policy)) {
          $list[] = ['label' => 'Reportes gerenciales', 'tab' => '', 'href' => self::managementReportsEntryUrl(), 'icon' => 'analytics', 'external' => true];
        }
      } elseif (isset(CommercialAccessPolicy::TAB_GROUPS[$view])) {
        if ($view === 'promocion') {
          foreach (self::promotionGroups($policy) as $title => $items) {
            $list[] = $heading($title);
            foreach ($items as $key => $label) {
              $list[] = $item($label, $view, ['tab' => $key], self::promotionMenu($key)[0]);
            }
          }
        }
        foreach ($view === 'promocion' ? [] : CommercialAccessPolicy::SUBVIEWS[$view] as $key => $label) {
          if (!$can($view, $key)) {
            continue;
          }
          // Inteligencia inmobiliaria: una sola entrada a su página, como en el menú de escritorio.
          if ($view === 'herramientas' && isset(\SCM\Views\CommercialRentabilityView::SECTIONS[$key])) {
            if (!$intelligenceListed) $list[] = $item('Inteligencia inmobiliaria', $view, ['tab' => 'inteligencia_inmobiliaria'], 'insights');
            $intelligenceListed = true;
            continue;
          }
          $icon = $view === 'notificaciones' ? (self::NOTIFICATION_MENU[$key][0] ?? 'send') : ($toolIcons[$key] ?? 'handyman');
          $list[] = $item($label, $view, ['tab' => $key], $icon);
        }
      } elseif ($view === 'avisos') {
        // El control (retoques y nuevos) siempre; Avisos registrados del equipo solo con su alcance (como en escritorio).
        $list[] = $item(self::controlTitle($view, $policy), $view, ['tab' => $view], $icons[$view]);
        if (isset($tabCounts['avisos.' . CommercialSignControlView::MODE])) $list[] = $item('Avisos por resolver', $view, ['tab' => $view, 'vista' => CommercialSignControlView::MODE], 'assignment_late');
        if ($teamRecord) {
          $list[] = $item('Avisos', $view, ['tab' => $view, 'vista' => \SCM\Views\CommercialSignRegistryView::MODE], 'list_alt');
        }
      } elseif ($teamRecord) {
        $label = in_array($view, ['actualizaciones', 'avisos'], true) ? self::controlTitle($view, $policy) : ($view === 'calendario' ? 'Calendario' : CommercialAccessPolicy::VIEWS[$view]);
        $list[] = $item($label, $view, ['tab' => $view], $icons[$view] ?? 'chevron_right');
      }
      unset($list);
    }
    return array_filter($sections, static fn(array $section): bool => $section[2] !== []);
  }

  /**
   * Título de Actualizaciones y Avisos según lo que muestran: lo de la persona (Mi portafolio), todo el equipo, o solo
   * lo suyo para el cargo que no ve al equipo, que las conoce por su nombre de siempre.
   * @param mixed $policy
   * @param array<string,mixed> $input
   */
  private static function controlTitle(string $view, $policy, array $input = []): string
  {
    $isUpdates = $view === 'actualizaciones';
    if ((string) ($input['portafolio'] ?? '') === '1') {
      return $isUpdates ? 'Inmuebles por vencer' : 'Avisos pendientes';
    }
    if ($policy instanceof CommercialAccessPolicy && $policy->canSeeAll($view)) {
      return $isUpdates ? 'Actualizaciones del equipo' : 'Avisos en fachada del equipo';
    }
    return $isUpdates ? 'Actualizaciones de inmuebles' : 'Avisos en fachada';
  }

  /**
   * Menú del usuario › Mi gestión: popups propios sobre la vista actual (commercial-my-space.js), como el menú del
   * usuario del panel inmobiliario. Los tiene todo funcionario y solo muestran lo suyo (CommercialProfileApiController).
   * También se abren con ?mi_vista=perfil|politicas|funciones|presupuestos|calificacion.
   */
  public const USER_MENU = [
    ['perfil', 'badge', 'Mi perfil', 'Tus datos, tu cargo y su perfil'],
    ['politicas', 'policy', 'Mis políticas', 'Léelas y confirma «Leí y entiendo»'],
    ['funciones', 'checklist', 'Mis funciones', 'Lo que le corresponde a tu cargo'],
    ['presupuestos', 'query_stats', 'Mis ejecuciones y presupuestos', 'Tus metas, tu ejecución del año y del mes, y tu presupuesto'],
    // Solo sale a quien ya se le está calificando (show_score): mientras la encuesta está en prueba, a esa persona.
    ['calificacion', 'star', 'Mi calificación', 'Lo que opinan de tu atención, en promedio'],
  ];

  /**
   * Accesos rápidos del menú del usuario a sus pantallas personales, según los permisos del cargo.
   * @param array<int,string> $views
   * @param mixed $policy
   * @return array<int,array{label:string,hint:string,icon:string,params:array<string,string>}>
   */
  public static function userQuickLinks(array $views, $policy): array
  {
    $links = [];
    if (in_array('mis_tickets', $views, true)) {
      $links[] = ['label' => 'Mis tareas', 'hint' => 'Tus tareas comerciales asignadas', 'icon' => 'assignment_ind', 'params' => ['tab' => 'mis_tickets']];
    }
    if (in_array('calendario', $views, true) && (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('calendario', 'mine'))) {
      $links[] = ['label' => 'Mi calendario', 'hint' => 'Tus citas y vencimientos', 'icon' => 'calendar_month', 'params' => ['tab' => 'calendario', 'subtab' => 'mine']];
    }
    if (in_array('reportes_comerciales', $views, true) && (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('reportes_comerciales', 'mis_reportes'))) {
      $links[] = ['label' => 'Mis reportes', 'hint' => 'Tus reportes y cuentas de cobro', 'icon' => 'receipt_long', 'params' => ['tab' => 'mis_reportes']];
    }
    return $links;
  }

  /**
   * Registros (Precaptaciones, Cotizaciones, Estudios, Mandatos, Hojas de cierre, Club PPH) es el listado del equipo. Si el cargo solo ve
   * lo suyo, abriría lo mismo que su entrada de Mi portafolio (Mis cotizaciones…), así que no se repite en el menú.
   * @param CommercialAccessPolicy|null $policy
   */
  private static function duplicatesPortfolio(string $view, $policy): bool
  {
    return in_array($view, ['precaptacion', 'cotizaciones', 'estudios', 'mandatos', 'cierres', 'club_pph', 'avisos', 'seguimiento', 'captaciones_revisar', 'por_calificar'], true)
      && $policy instanceof CommercialAccessPolicy && !$policy->canSeeAll($view);
  }

  /**
   * Entradas de Mi portafolio: las mismas pantallas limitadas a la persona, también para quien ve todo el equipo.
   * @param array<int,string> $views
   * @param mixed $policy
   * @return array<int,array{tab:string,label:string,icon:string,params:array<string,string>,pending?:bool,heading?:string}>
   */
  private static function portfolioLinks(array $views, $policy): array
  {
    $links = [
      ['tab' => 'mis_tickets', 'label' => 'Mis tareas', 'icon' => 'assignment_ind', 'params' => []],
      ['tab' => 'inmuebles', 'label' => 'Mis inmuebles', 'icon' => 'person_pin', 'params' => ['property_subtab' => 'mis_inmuebles']],
      ['tab' => 'inmuebles', 'label' => 'Mis destacados', 'icon' => 'star', 'params' => ['property_subtab' => 'mis_inmuebles', 'destacado' => 'destacados']],
      ['tab' => 'precaptacion', 'label' => 'Mis precaptaciones', 'icon' => 'add_home_work', 'params' => ['subtab' => 'mias']],
      ['tab' => 'cotizaciones', 'label' => 'Mis cotizaciones', 'icon' => 'request_quote', 'params' => ['portafolio' => '1']],
      ['tab' => 'estudios', 'label' => 'Mis estudios', 'icon' => 'verified_user', 'params' => ['portafolio' => '1']],
      ['tab' => 'mandatos', 'label' => 'Mis mandatos', 'icon' => 'contract_edit', 'params' => ['portafolio' => '1']],
      ['tab' => 'cierres', 'label' => 'Mis cierres', 'icon' => 'handshake', 'params' => ['portafolio' => '1']],
      ['tab' => 'club_pph', 'label' => 'Mis Club PPH', 'icon' => 'diversity_3', 'params' => ['portafolio' => '1']],
      // Los avisos nuevos y retoques que registró la persona (CommercialSignRegistryView).
      ['tab' => 'avisos', 'label' => 'Mis avisos', 'icon' => 'signpost', 'params' => ['portafolio' => '1', 'vista' => \SCM\Views\CommercialSignRegistryView::MODE]],
      // Ayudas de control: abren solo lo que pide acción. El subtítulo sale sobre la primera que el cargo pueda abrir.
      ['tab' => 'seguimiento', 'label' => 'Mis alertas', 'icon' => 'notifications_active', 'params' => ['portafolio' => '1'], 'pending' => true],
      ['tab' => 'captaciones_revisar', 'label' => 'Mis captaciones por revisar', 'icon' => 'rule', 'params' => ['portafolio' => '1'], 'pending' => true],
      ['tab' => 'por_calificar', 'label' => 'Mis búsquedas por calificar', 'icon' => 'fact_check', 'params' => ['portafolio' => '1'], 'pending' => true],
      ['tab' => 'actualizaciones', 'label' => 'Inmuebles por vencer', 'icon' => 'published_with_changes', 'params' => ['portafolio' => '1', 'estado_actualizacion' => 'Pendientes'], 'pending' => true],
      ['tab' => 'avisos', 'label' => 'Avisos pendientes', 'icon' => 'signpost', 'params' => ['portafolio' => '1', 'estado_aviso' => 'Pendientes'], 'pending' => true],
    ];
    $links = array_values(array_filter($links, static function (array $link) use ($views, $policy): bool {
      if (!in_array($link['tab'], $views, true)) {
        return false;
      }
      if ($link['tab'] === 'precaptacion') {
        return !$policy instanceof CommercialAccessPolicy || $policy->canSubview('precaptacion', 'mias');
      }
      return $link['tab'] !== 'inmuebles' || !$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'mis_inmuebles');
    }));
    foreach ($links as $index => $link) {
      if (!empty($link['pending'])) {
        $links[$index]['heading'] = 'Pendientes';
        break;
      }
    }
    return $links;
  }

  /** @param array<string,mixed> $dashboard @param array<string,mixed> $filters */
  public static function renderHome(
    array $dashboard,
    array $filters,
    $policy,
    string $baseUrl,
    array $ticketEmployees = [],
    array $filterOptions = [],
    array $result = [],
    array $tabCounts = [],
    string $userName = ''
  ): string {
    $slaSummary = is_array($dashboard['sla_summary'] ?? null) ? $dashboard['sla_summary'] : [];
    $properties = is_array($dashboard['properties'] ?? null) ? $dashboard['properties'] : [];
    $signs = is_array($dashboard['signs'] ?? null) ? $dashboard['signs'] : [];
    $overdueAdvisors = is_array($dashboard['overdue_advisors'] ?? null) ? $dashboard['overdue_advisors'] : [];

    $taskTotal = (int) ($slaSummary['total'] ?? 0);
    $taskOverdue = (int) ($slaSummary['atrasados'] ?? 0);
    $taskCompliancePct = (int) ($slaSummary['porcentaje_cumplimiento'] ?? 0);

    $propertyAlert = (int) ($properties['actualizacion_alerta'] ?? 0);
    $propertyExpired = (int) ($properties['actualizacion_vencida'] ?? 0);
    $propertyPending = $propertyAlert + $propertyExpired;

    $retouchExpired = (int) ($signs['retoque_vencido'] ?? 0);
    $retouchAlert = (int) ($signs['retoque_alerta'] ?? 0);
    $newSignLate = (int) ($signs['instalacion_atrasada'] ?? 0);
    $signPending = $retouchExpired + $retouchAlert + $newSignLate;

    if ($userName === '') {
      $userName = trim(Auth::user()) ?: 'Usuario';
    }

    ob_start();
?>
    <div class="flex flex-col w-full space-y-space-md py-space-md">
      <!-- Sub-header Operativo y Acciones Clave -->
      <section class="w-full px-margin">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-space-md bg-surface-container-lowest p-space-lg rounded-2xl shadow-sm">
          <div class="space-y-space-xs">
            <div class="flex items-center gap-space-xs">
              <span class="inline-flex items-center justify-center w-2.5 h-2.5 rounded-full <?php echo $taskOverdue > 0 ? 'bg-error animate-ping' : 'bg-emerald-500'; ?>"></span>
              <span class="font-label-sm text-label-sm uppercase tracking-wider <?php echo $taskOverdue > 0 ? 'text-error' : 'text-emerald-700'; ?> font-semibold">Monitor Operativo en Vivo</span>
              <span class="text-outline-variant">•</span>
              <span class="font-label-sm text-label-sm text-secondary flex items-center gap-1">
                <span class="material-symbols-outlined text-[15px]">calendar_today</span>
                <?php echo esc_html(self::currentDateFormatted()); ?>
              </span>
            </div>
            <h1 class="font-headline-lg text-headline-lg text-on-surface tracking-tight">Centro de Control &amp; Servicios Comerciales</h1>
            <p class="font-body-md text-body-md text-on-surface-variant max-w-3xl">
              Bienvenido, <strong class="text-on-surface"><?php echo esc_html($userName); ?></strong>. Este módulo centraliza los avisos de pendientes críticos, cumplimiento de SLAs y accesos rápidos directos a cada sección operativa.
            </p>
          </div>
          <div class="flex flex-wrap items-center gap-space-sm pt-space-xs lg:pt-0">
            <?php if ($taskOverdue > 0 || $propertyPending > 0 || $signPending > 0): ?>
              <button type="button" class="flex items-center gap-space-xs bg-error-container hover:bg-error/20 text-on-error-container px-space-md py-2.5 rounded-xl font-label-md text-label-md transition-all shadow-sm cursor-pointer" data-commercial-open-advisory="task_updates">
                <span class="material-symbols-outlined text-[18px]">notification_important</span>
                <span>Aviso de Pendientes (<?php echo esc_html((string) ($taskOverdue + $propertyPending + $signPending)); ?>)</span>
              </button>
            <?php endif; ?>
            <?php $homeHighlightQuotas = is_array($dashboard['highlight_quotas'] ?? null) ? $dashboard['highlight_quotas'] : []; ?>
            <?php if ($homeHighlightQuotas !== []): ?>
              <?php $freeHighlights = \SCM\Commercial\CommercialHighlights::totals($homeHighlightQuotas)['available']; ?>
              <button type="button" class="flex items-center gap-space-xs <?php echo $freeHighlights > 0 ? 'bg-primary/10 hover:bg-primary/20' : 'bg-surface-container-low hover:bg-surface-container'; ?> text-on-surface px-space-md py-2.5 rounded-xl font-label-md text-label-md transition-all shadow-sm cursor-pointer" data-commercial-open-advisory="highlight_quotas">
                <span class="material-symbols-outlined text-[18px] text-primary">star</span>
                <span>Cupos de destacados (<?php echo esc_html((string) $freeHighlights); ?>)</span>
              </button>
            <?php endif; ?>
            <button type="button" class="flex items-center gap-space-xs bg-surface-container-low hover:bg-surface-container text-on-surface px-space-md py-2.5 rounded-xl font-label-md text-label-md transition-all shadow-sm cursor-pointer" id="btn-open-drawer">
              <span class="material-symbols-outlined text-[18px] text-error">warning</span>
              <span>Auditar Atrasados (<?php echo esc_html((string) $taskOverdue); ?>)</span>
            </button>
            <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'abiertos'])); ?>" class="flex items-center gap-space-xs bg-primary-container hover:bg-primary-fixed-dim text-on-surface px-space-lg py-2.5 rounded-xl font-label-md text-label-md font-semibold transition-all shadow-md transform hover:-translate-y-0.5 cursor-pointer">
              <span class="material-symbols-outlined text-[20px]">inbox</span>
              <span>Ir a Gestión de Tareas</span>
            </a>
          </div>
        </div>
      </section>

      <!-- Tarjetas de Alertas & KPIs Circulares -->
      <?php echo self::renderHomeCards($slaSummary, $properties, $signs, $baseUrl, $filters); ?>

      <?php if ($policy instanceof CommercialAccessPolicy && $policy->canView('precaptacion')) echo \SCM\Precaptacion\HomeView::render($dashboard['precaptations'] ?? [], $baseUrl); ?>

      <!-- Avisos Operativos de lo Pendiente (Alertas Claras del Día) -->
      <?php echo self::renderHomePendingSection($taskOverdue, $taskTotal, $taskCompliancePct, $propertyPending, $propertyExpired, $propertyAlert, $signPending, $retouchExpired, $newSignLate, $baseUrl); ?>

      <!-- Grid de Accesos Rápidos a Módulos -->
      <?php echo self::renderHomeQuickAccessGrid($tabCounts, $baseUrl, $policy); ?>

      <!-- Lateral Drawer / Auditoría de Atrasados -->
      <?php echo self::renderSideDrawer($slaSummary, $overdueAdvisors, $baseUrl, $filters, $policy instanceof CommercialAccessPolicy && $policy->canSeeAll('inicio')); ?>

      <!-- Modales de Asesoría / Popups de Avisos Pendientes -->
      <?php echo self::renderHomeAdvisoryModals($slaSummary, $properties, $signs, $baseUrl, $filters, $userName); ?>

      <!-- Recordatorio de cupos de destacados sin asignar: sale cada vez que se entra a Inicio mientras queden cupos -->
      <?php echo self::renderHighlightQuotaReminder(is_array($dashboard['highlight_quotas'] ?? null) ? $dashboard['highlight_quotas'] : [], $baseUrl, $policy); ?>

      <!-- Inmuebles sin avalúo catastral (Inteligencia inmobiliaria): se abre solo al entrar mientras haya alguno -->
      <?php $homeMissingAppraisal = is_array($dashboard['missing_appraisal'] ?? null) ? $dashboard['missing_appraisal'] : []; if ($homeMissingAppraisal !== []) echo CommercialRentabilityView::popup($homeMissingAppraisal, $baseUrl, !$policy instanceof CommercialAccessPolicy || $policy->canAct('inmueble_actualizar')); ?>

      <!-- Pendientes de Inmuebles: por publicar, negocio desistido, solicitudes del propietario y precios atípicos -->
      <?php echo CommercialHomePropertyPendingView::render(is_array($dashboard['property_pending'] ?? null) ? $dashboard['property_pending'] : [], $baseUrl); ?>
    </div>
<?php
    return (string) ob_get_clean();
  }

  private static function renderHomePendingSection(
    int $taskOverdue,
    int $taskTotal,
    int $taskCompliancePct,
    int $propertyPending,
    int $propertyExpired,
    int $propertyAlert,
    int $signPending,
    int $retouchExpired,
    int $newSignLate,
    string $baseUrl
  ): string {
    $hasAlerts = ($taskOverdue > 0 || $propertyPending > 0 || $signPending > 0);
    ob_start();
?>
    <section class="w-full px-margin">
      <div class="bg-surface-container-lowest p-space-lg rounded-2xl shadow-sm space-y-space-md">
        <div class="flex items-center justify-between pb-space-xs border-b border-surface-container">
          <div class="flex items-center gap-2">
            <span class="material-symbols-outlined text-[22px] <?php echo $hasAlerts ? 'text-error' : 'text-emerald-600'; ?>">
              <?php echo $hasAlerts ? 'pending_actions' : 'verified'; ?>
            </span>
            <h2 class="font-headline-sm text-headline-sm text-on-surface">Avisos de lo Pendiente &amp; Prioridades del Día</h2>
          </div>
          <span class="font-label-sm text-label-sm px-3 py-1 rounded-full <?php echo $hasAlerts ? 'bg-error-container text-on-error-container' : 'bg-emerald-100 text-emerald-800'; ?> font-semibold">
            <?php echo $hasAlerts ? 'Acción Requerida' : 'Al Día'; ?>
          </span>
        </div>

        <?php if (!$hasAlerts): ?>
          <div class="py-8 px-4 text-center rounded-xl bg-emerald-50/60 border border-emerald-100 space-y-2">
            <span class="material-symbols-outlined text-[36px] text-emerald-600">check_circle</span>
            <h3 class="font-headline-sm text-[16px] text-emerald-900 font-bold">¡Todo el módulo comercial se encuentra al día!</h3>
            <p class="font-body-sm text-body-sm text-emerald-700 max-w-lg mx-auto">
              No tienes tareas comerciales atrasadas, inmuebles con actualización vencida ni avisos con retoque pendiente.
            </p>
          </div>
        <?php else: ?>
          <div class="grid grid-cols-1 md:grid-cols-3 gap-space-md">
            <!-- Alerta Tareas -->
            <div class="p-space-md rounded-2xl <?php echo $taskOverdue > 0 ? 'bg-error-container/30 border border-error/20' : 'bg-surface-container-low border border-surface-container'; ?> flex flex-col justify-between space-y-3">
              <div class="space-y-1">
                <div class="flex items-center justify-between">
                  <span class="font-label-sm text-label-sm uppercase font-bold <?php echo $taskOverdue > 0 ? 'text-error' : 'text-secondary'; ?>">SLA Comercial</span>
                  <?php if ($taskOverdue > 0): ?>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-error text-on-error"><?php echo esc_html((string) $taskOverdue); ?> atrasadas</span>
                  <?php else: ?>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-surface-container text-secondary">Al día</span>
                  <?php endif; ?>
                </div>
                <h4 class="font-headline-sm text-[15px] font-semibold text-on-surface">Atención de Clientes</h4>
                <p class="font-body-sm text-body-sm text-on-surface-variant">
                  <?php if ($taskOverdue > 0): ?>
                    Hay <strong><?php echo esc_html((string) $taskOverdue); ?> solicitudes</strong> en espera que superaron el tiempo de atención asignado.
                  <?php else: ?>
                    Cumplimiento actual del <?php echo esc_html((string) $taskCompliancePct); ?>%. Todas las tareas están dentro del SLA.
                  <?php endif; ?>
                </p>
              </div>
              <div class="flex items-center justify-between pt-1">
                <button type="button" data-commercial-open-advisory="task_updates" class="text-xs text-secondary hover:text-on-surface font-semibold underline cursor-pointer">
                  Ver popup
                </button>
                <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'abiertos', 'sla_filter' => 'atrasado'])); ?>" class="px-3 py-1.5 rounded-xl text-xs font-semibold <?php echo $taskOverdue > 0 ? 'bg-error text-on-error hover:opacity-90' : 'bg-surface-container text-on-surface hover:bg-surface-container-high'; ?> transition-colors">
                  Gestionar Tareas
                </a>
              </div>
            </div>

            <!-- Alerta Inmuebles -->
            <div class="p-space-md rounded-2xl <?php echo $propertyPending > 0 ? 'bg-tertiary-fixed/20 border border-tertiary/20' : 'bg-surface-container-low border border-surface-container'; ?> flex flex-col justify-between space-y-3">
              <div class="space-y-1">
                <div class="flex items-center justify-between">
                  <span class="font-label-sm text-label-sm uppercase font-bold <?php echo $propertyPending > 0 ? 'text-tertiary' : 'text-secondary'; ?>">Vigencia Inventario</span>
                  <?php if ($propertyPending > 0): ?>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-tertiary-fixed text-on-tertiary-fixed"><?php echo esc_html((string) $propertyPending); ?> pendientes</span>
                  <?php else: ?>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-surface-container text-secondary">Al día</span>
                  <?php endif; ?>
                </div>
                <h4 class="font-headline-sm text-[15px] font-semibold text-on-surface">Actualización Inmuebles</h4>
                <p class="font-body-sm text-body-sm text-on-surface-variant">
                  <?php if ($propertyPending > 0): ?>
                    <strong><?php echo esc_html((string) $propertyExpired); ?> vencidos</strong> y <?php echo esc_html((string) $propertyAlert); ?> por vencer, según el plazo de actualización de cada negocio.
                  <?php else: ?>
                    Todos los inmuebles públicos tienen vigencia y datos al día.
                  <?php endif; ?>
                </p>
              </div>
              <div class="flex items-center justify-between pt-1">
                <button type="button" data-commercial-open-advisory="property_updates" class="text-xs text-secondary hover:text-on-surface font-semibold underline cursor-pointer">
                  Ver popup
                </button>
                <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'actualizaciones', 'estado_actualizacion' => ($propertyExpired > 0 ? 'Vencido' : 'Alerta')])); ?>" data-commercial-tab="actualizaciones" class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-surface-container hover:bg-surface-container-high text-on-surface transition-colors">
                  Auditar Inmuebles
                </a>
              </div>
            </div>

            <!-- Alerta Avisos -->
            <div class="p-space-md rounded-2xl <?php echo $signPending > 0 ? 'bg-secondary-fixed/20 border border-secondary/20' : 'bg-surface-container-low border border-surface-container'; ?> flex flex-col justify-between space-y-3">
              <div class="space-y-1">
                <div class="flex items-center justify-between">
                  <span class="font-label-sm text-label-sm uppercase font-bold text-secondary">Publicidad Exterior</span>
                  <?php if ($signPending > 0): ?>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-secondary-fixed text-on-secondary-fixed"><?php echo esc_html((string) $signPending); ?> pendientes</span>
                  <?php else: ?>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-surface-container text-secondary">Al día</span>
                  <?php endif; ?>
                </div>
                <h4 class="font-headline-sm text-[15px] font-semibold text-on-surface">Avisos en Fachada</h4>
                <p class="font-body-sm text-body-sm text-on-surface-variant">
                  <?php if ($signPending > 0): ?>
                    <strong><?php echo esc_html((string) $retouchExpired); ?> con retoque vencido</strong> y <?php echo esc_html((string) $newSignLate); ?> nuevos sin instalar.
                  <?php else: ?>
                    Todas las rutas de avisos y retoques operativos están al día.
                  <?php endif; ?>
                </p>
              </div>
              <div class="flex items-center justify-between pt-1">
                <button type="button" data-commercial-open-advisory="sign_status" class="text-xs text-secondary hover:text-on-surface font-semibold underline cursor-pointer">
                  Ver popup
                </button>
                <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'avisos'])); ?>" data-commercial-tab="avisos" class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-surface-container hover:bg-surface-container-high text-on-surface transition-colors">
                  Ver Rutas
                </a>
              </div>
            </div>
          </div>
        <?php endif; ?>
      </div>
    </section>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,int> $tabCounts */
  private static function renderHomeQuickAccessGrid(array $tabCounts, string $baseUrl, $policy): string
  {
    $openCount = (int) ($tabCounts['abiertos'] ?? 0);
    $myCount = (int) ($tabCounts['mis_tickets'] ?? 0);

    ob_start();
?>
    <section class="w-full px-margin pb-space-lg">
      <div class="bg-surface-container-lowest p-space-lg rounded-2xl shadow-sm space-y-space-md">
        <div class="flex items-center justify-between pb-space-xs border-b border-surface-container">
          <div class="flex items-center gap-2">
            <span class="material-symbols-outlined text-[22px] text-primary">grid_view</span>
            <h2 class="font-headline-sm text-headline-sm text-on-surface">Accesos Rápidos a Módulos</h2>
          </div>
          <span class="font-label-sm text-label-sm text-secondary font-medium">Navegación directa</span>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-space-md">
          <!-- Acceso 1: Gestión de Tareas Abiertas -->
          <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'abiertos'])); ?>" class="group p-space-md rounded-2xl bg-surface-container-low hover:bg-surface-container transition-all flex flex-col justify-between space-y-3 border border-transparent hover:border-outline-variant/30 shadow-sm cursor-pointer">
            <div class="space-y-2">
              <div class="flex items-center justify-between">
                <span class="w-10 h-10 rounded-xl bg-primary-container text-on-surface flex items-center justify-center shadow-sm group-hover:scale-105 transition-transform">
                  <span class="material-symbols-outlined text-[22px]">inbox</span>
                </span>
                <span class="px-2 py-0.5 rounded-full font-label-sm text-label-sm bg-surface-container text-on-surface font-bold"><?php echo esc_html(number_format($openCount)); ?></span>
              </div>
              <h3 class="font-headline-sm text-[16px] font-semibold text-on-surface group-hover:text-primary transition-colors">Tareas Abiertas</h3>
              <p class="font-body-sm text-body-sm text-on-surface-variant">
                Revisa el embudo completo de solicitudes, estados por tema y seguimiento a clientes.
              </p>
            </div>
            <span class="font-label-md text-label-md text-primary font-semibold flex items-center gap-1 pt-1">
              <span>Abrir tareas</span>
              <span class="material-symbols-outlined text-[16px] group-hover:translate-x-1 transition-transform">arrow_forward</span>
            </span>
          </a>

          <!-- Acceso 2: Mis Tareas -->
          <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'mis_tickets'])); ?>" class="group p-space-md rounded-2xl bg-surface-container-low hover:bg-surface-container transition-all flex flex-col justify-between space-y-3 border border-transparent hover:border-outline-variant/30 shadow-sm cursor-pointer">
            <div class="space-y-2">
              <div class="flex items-center justify-between">
                <span class="w-10 h-10 rounded-xl bg-secondary-container text-on-secondary-container flex items-center justify-center shadow-sm group-hover:scale-105 transition-transform">
                  <span class="material-symbols-outlined text-[22px]">assignment_ind</span>
                </span>
                <span class="px-2 py-0.5 rounded-full font-label-sm text-label-sm bg-primary-container text-on-surface font-bold"><?php echo esc_html(number_format($myCount)); ?></span>
              </div>
              <h3 class="font-headline-sm text-[16px] font-semibold text-on-surface group-hover:text-primary transition-colors">Mis Tareas Asignadas</h3>
              <p class="font-body-sm text-body-sm text-on-surface-variant">
                Tu cartera operativa individual de tareas asignadas con el plazo que tiene cada una para atenderla.
              </p>
            </div>
            <span class="font-label-md text-label-md text-primary font-semibold flex items-center gap-1 pt-1">
              <span>Ver mi cartera</span>
              <span class="material-symbols-outlined text-[16px] group-hover:translate-x-1 transition-transform">arrow_forward</span>
            </span>
          </a>

          <!-- Acceso 3: Actualizaciones de Inmuebles -->
          <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'actualizaciones'])); ?>" data-commercial-tab="actualizaciones" class="group p-space-md rounded-2xl bg-surface-container-low hover:bg-surface-container transition-all flex flex-col justify-between space-y-3 border border-transparent hover:border-outline-variant/30 shadow-sm cursor-pointer">
            <div class="space-y-2">
              <div class="flex items-center justify-between">
                <span class="w-10 h-10 rounded-xl bg-tertiary-fixed text-on-tertiary-fixed flex items-center justify-center shadow-sm group-hover:scale-105 transition-transform">
                  <span class="material-symbols-outlined text-[22px]">apartment</span>
                </span>
                <span class="material-symbols-outlined text-[18px] text-secondary">open_in_new</span>
              </div>
              <h3 class="font-headline-sm text-[16px] font-semibold text-on-surface group-hover:text-primary transition-colors">Actualizar Inmuebles</h3>
              <p class="font-body-sm text-body-sm text-on-surface-variant">
                Control de vigencia de inventario público, fichas técnicas y contacto con propietarios.
              </p>
            </div>
            <span class="font-label-md text-label-md text-primary font-semibold flex items-center gap-1 pt-1">
              <span>Ir a inmuebles</span>
              <span class="material-symbols-outlined text-[16px] group-hover:translate-x-1 transition-transform">arrow_forward</span>
            </span>
          </a>

          <!-- Acceso 4: Avisos en Fachada -->
          <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'avisos'])); ?>" data-commercial-tab="avisos" class="group p-space-md rounded-2xl bg-surface-container-low hover:bg-surface-container transition-all flex flex-col justify-between space-y-3 border border-transparent hover:border-outline-variant/30 shadow-sm cursor-pointer">
            <div class="space-y-2">
              <div class="flex items-center justify-between">
                <span class="w-10 h-10 rounded-xl bg-surface-container-high text-secondary flex items-center justify-center shadow-sm group-hover:scale-105 transition-transform">
                  <span class="material-symbols-outlined text-[22px]">signpost</span>
                </span>
                <span class="material-symbols-outlined text-[18px] text-secondary">open_in_new</span>
              </div>
              <h3 class="font-headline-sm text-[16px] font-semibold text-on-surface group-hover:text-primary transition-colors">Avisos en Fachada</h3>
              <p class="font-body-sm text-body-sm text-on-surface-variant">
                Control de retoques, colocación de avisos nuevos y hojas de ruta motorizada por barrio.
              </p>
            </div>
            <span class="font-label-md text-label-md text-primary font-semibold flex items-center gap-1 pt-1">
              <span>Ir a avisos</span>
              <span class="material-symbols-outlined text-[16px] group-hover:translate-x-1 transition-transform">arrow_forward</span>
            </span>
          </a>
        </div>
      </div>
    </section>
<?php
    return (string) ob_get_clean();
  }

  /**
   * Aviso de Inicio de los cupos de destacados, como los de tareas, inmuebles y avisos: existe para quien puede destacar
   * (sale con el botón "Cupos de destacados") y se abre solo cada vez que entra a Inicio mientras le queden cupos sin
   * asignar. Muestra cuántos tiene, cuántos asignó y cuántos le quedan por portal.
   * @param array<string,array<string,mixed>> $quotas CommercialHighlights::quotas
   * @param mixed $policy
   */
  public static function renderHighlightQuotaReminder(array $quotas, string $baseUrl, $policy = null): string
  {
    if ($quotas === []) {
      return '';
    }
    $totals = \SCM\Commercial\CommercialHighlights::totals($quotas);
    $free = array_filter($quotas, static fn(array $quota): bool => (int) ($quota['available'] ?? 0) > 0);
    $mine = !$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'mis_inmuebles');
    $target = self::url($baseUrl, $mine
      ? ['tab' => 'inmuebles', 'property_subtab' => 'mis_inmuebles', 'estado' => 'Publico', 'destacado' => 'no_destacados']
      : ['tab' => 'inmuebles', 'property_subtab' => 'publicos', 'destacado' => 'no_destacados']);
    ob_start();
?>
    <div class="fixed inset-0 z-50 items-center justify-center p-4 sm:p-6 bg-[#061D49]/50 backdrop-blur-md commercial-modal commercial-advisory-modal" id="commercial-advisory-modal-highlight_quotas" role="dialog" aria-modal="true" aria-labelledby="commercial-advisory-title-highlight_quotas" aria-hidden="true" data-commercial-advisory-modal="highlight_quotas" data-auto-open="<?php echo $totals['available'] > 0 ? '1' : '0'; ?>">
      <div class="bg-surface-container-lowest w-full max-w-xl rounded-3xl shadow-modal border border-surface-container overflow-hidden flex flex-col relative" role="document">
        <div class="p-6 bg-primary/10 border-b border-primary/10 flex items-center justify-between">
          <div class="flex items-center gap-3">
            <span class="w-10 h-10 rounded-2xl bg-primary text-white flex items-center justify-center shadow-sm">
              <span class="material-symbols-outlined text-[22px]">star</span>
            </span>
            <div>
              <span class="font-label-sm text-primary uppercase font-bold tracking-wider">Destacados en portales</span>
              <h2 id="commercial-advisory-title-highlight_quotas" class="font-headline-sm text-headline-sm text-on-surface"><?php echo $totals['available'] > 0 ? 'Tienes cupos sin asignar' : 'Tus cupos de destacados'; ?></h2>
            </div>
          </div>
          <button type="button" class="w-8 h-8 rounded-full bg-surface-container-low hover:bg-surface-container text-secondary flex items-center justify-center cursor-pointer transition-colors" data-commercial-close-advisory aria-label="Cerrar aviso">
            <span class="material-symbols-outlined text-[18px]">close</span>
          </button>
        </div>
        <div class="p-6 space-y-4">
          <div class="grid grid-cols-3 gap-3 text-center">
            <div class="p-3 rounded-2xl bg-surface-container text-on-surface">
              <span class="font-headline-md text-[26px] font-bold block"><?php echo esc_html((string) $totals['assigned']); ?></span>
              <span class="font-label-sm text-label-sm uppercase font-semibold">Tus cupos</span>
            </div>
            <div class="p-3 rounded-2xl bg-surface-container-low text-on-surface">
              <span class="font-headline-md text-[26px] font-bold block"><?php echo esc_html((string) $totals['in_use']); ?></span>
              <span class="font-label-sm text-label-sm uppercase font-semibold">Asignados</span>
            </div>
            <div class="p-3 rounded-2xl bg-primary/10 text-primary">
              <span class="font-headline-md text-[26px] font-bold block"><?php echo esc_html((string) $totals['available']); ?></span>
              <span class="font-label-sm text-label-sm uppercase font-semibold">Sin asignar</span>
            </div>
          </div>
          <?php if ($free !== []): ?>
          <ul class="divide-y divide-surface-container rounded-2xl border border-surface-container overflow-hidden" data-highlight-free-portals>
            <?php foreach ($free as $quota): ?>
              <li class="flex items-center justify-between gap-3 px-4 py-2.5 text-body-sm">
                <span class="flex items-center gap-2 text-on-surface font-semibold"><span class="material-symbols-outlined text-[18px] text-primary">star</span><?php echo esc_html((string) ($quota['label'] ?? '')); ?></span>
                <span class="px-2.5 py-0.5 rounded-full text-label-sm font-bold bg-inverse-surface text-on-secondary"><?php echo esc_html((int) $quota['available'] . ' de ' . (int) ($quota['assigned'] ?? 0) . ' sin asignar'); ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
          <?php endif; ?>
          <p class="font-body-sm text-body-sm text-on-surface-variant leading-relaxed">
            <?php if ($totals['assigned'] === 0): ?>
              No tienes cupos de destacados asignados. Pídeselos al encargado de destacados para poder destacar tus inmuebles en los portales.
            <?php elseif ($totals['available'] === 0): ?>
              Ya asignaste todos tus cupos de destacados. Los de Finca Raíz y Ciencuadras se renuevan cada mes; el de Proppit vuelve a quedar disponible si lo liberas.
            <?php else: ?>
            Tienes <strong><?php echo esc_html($totals['available'] === 1 ? '1 cupo' : $totals['available'] . ' cupos'); ?> de destacados sin usar</strong>. Destaca tus inmuebles públicos para que salgan primero en los portales: en la tarjeta del inmueble, botón <strong>Destacar</strong> (la estrella).
            <?php endif; ?>
          </p>
        </div>
        <div class="p-4 bg-surface-container-low border-t border-surface-container flex items-center justify-end gap-3">
          <button type="button" class="px-4 py-2 rounded-xl text-xs font-semibold text-secondary hover:text-on-surface hover:bg-surface-container transition-colors cursor-pointer" data-commercial-close-advisory>
            Más tarde
          </button>
          <a href="<?php echo esc_url($target); ?>" data-commercial-filter-link class="px-5 py-2 rounded-xl text-xs font-bold text-white bg-primary hover:bg-primary/90 transition-all shadow-sm flex items-center gap-1.5 cursor-pointer">
            <span>Ver inmuebles sin destacar</span>
            <span class="material-symbols-outlined text-[16px]">arrow_forward</span>
          </a>
        </div>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,mixed> $slaSummary @param array<string,mixed> $properties @param array<string,mixed> $signs @param array<string,mixed> $filters */
  private static function renderHomeAdvisoryModals(
    array $slaSummary,
    array $properties,
    array $signs,
    string $baseUrl,
    array $filters,
    string $userName = ''
  ): string {
    $taskOverdue = (int) ($slaSummary['atrasados'] ?? 0);
    $taskTotal = (int) ($slaSummary['total'] ?? 0);
    $taskCompliance = max(0, min(100, (int) ($slaSummary['porcentaje_cumplimiento'] ?? 0)));

    $propertyOk = (int) ($properties['actualizacion_ok'] ?? 0);
    $propertyAlert = (int) ($properties['actualizacion_alerta'] ?? 0);
    $propertyExpired = (int) ($properties['actualizacion_vencida'] ?? 0);
    $propertyPending = $propertyAlert + $propertyExpired;

    $retouchExpired = (int) ($signs['retoque_vencido'] ?? 0);
    $retouchAlert = (int) ($signs['retoque_alerta'] ?? 0);
    $newSignLate = (int) ($signs['instalacion_atrasada'] ?? 0);
    $signPending = $retouchExpired + $retouchAlert + $newSignLate;

    ob_start();
?>
    <!-- Modal 1: Tareas Atrasadas -->
    <div class="fixed inset-0 z-50 items-center justify-center p-4 sm:p-6 bg-[#061D49]/50 backdrop-blur-md commercial-modal commercial-advisory-modal" id="commercial-advisory-modal-task_updates" role="dialog" aria-modal="true" aria-labelledby="commercial-advisory-title-task_updates" aria-hidden="true" data-commercial-advisory-modal="task_updates" data-auto-open="<?php echo $taskOverdue > 0 ? '1' : '0'; ?>">
      <div class="bg-surface-container-lowest w-full max-w-xl rounded-3xl shadow-modal border border-surface-container overflow-hidden flex flex-col relative" role="document">
        <div class="p-6 bg-error-container/30 border-b border-error/10 flex items-center justify-between">
          <div class="flex items-center gap-3">
            <span class="w-10 h-10 rounded-2xl bg-error text-on-error flex items-center justify-center shadow-sm">
              <span class="material-symbols-outlined text-[22px]">warning</span>
            </span>
            <div>
              <span class="font-label-sm text-error uppercase font-bold tracking-wider">Aviso de Pendientes</span>
              <h2 id="commercial-advisory-title-task_updates" class="font-headline-sm text-headline-sm text-on-surface">Tareas Atrasadas de Atención</h2>
            </div>
          </div>
          <button type="button" class="w-8 h-8 rounded-full bg-surface-container-low hover:bg-surface-container text-secondary flex items-center justify-center cursor-pointer transition-colors" data-commercial-close-advisory aria-label="Cerrar aviso">
            <span class="material-symbols-outlined text-[18px]">close</span>
          </button>
        </div>
        <div class="p-6 space-y-4">
          <div class="p-4 rounded-2xl bg-surface-container-low space-y-2">
            <div class="flex items-center justify-between text-body-sm font-semibold">
              <span class="text-on-surface">Cumplimiento de Atención SLA</span>
              <span class="<?php echo $taskCompliance >= 80 ? 'text-secondary' : 'text-error font-bold'; ?>"><?php echo esc_html((string) $taskCompliance); ?>%</span>
            </div>
            <div class="w-full h-2 rounded-full bg-surface-container overflow-hidden">
              <div class="h-full rounded-full <?php echo $taskCompliance >= 80 ? 'bg-secondary' : 'bg-error'; ?>" style="width: <?php echo esc_attr((string) $taskCompliance); ?>%;"></div>
            </div>
          </div>
          <div class="grid grid-cols-3 gap-3 text-center">
            <div class="p-3 rounded-2xl bg-error-container text-on-error-container">
              <span class="font-headline-md text-[26px] font-bold block"><?php echo esc_html((string) $taskOverdue); ?></span>
              <span class="font-label-sm text-label-sm uppercase font-semibold">Atrasadas</span>
            </div>
            <div class="p-3 rounded-2xl bg-surface-container text-on-surface">
              <span class="font-headline-md text-[26px] font-bold block"><?php echo esc_html((string) ($slaSummary['al_dia'] ?? 0)); ?></span>
              <span class="font-label-sm text-label-sm uppercase font-semibold">Al Día</span>
            </div>
            <div class="p-3 rounded-2xl bg-surface-container-low text-secondary">
              <span class="font-headline-md text-[26px] font-bold block"><?php echo esc_html((string) $taskTotal); ?></span>
              <span class="font-label-sm text-label-sm uppercase font-semibold">Total Abiertas</span>
            </div>
          </div>
          <p class="font-body-sm text-body-sm text-on-surface-variant leading-relaxed">
            <?php if ($taskOverdue > 0): ?>
              Hay <strong><?php echo esc_html((string) $taskOverdue); ?> tareas comerciales</strong> que superaron el tiempo máximo de atención permitido. Te sugerimos gestionarlas o trasladarlas de inmediato.
            <?php else: ?>
              ¡Excelente! No tienes tareas atrasadas en este momento. Todas las actividades comerciales se encuentran al día.
            <?php endif; ?>
          </p>
        </div>
        <div class="p-4 bg-surface-container-low border-t border-surface-container flex items-center justify-end gap-3">
          <button type="button" class="px-4 py-2 rounded-xl text-xs font-semibold text-secondary hover:text-on-surface hover:bg-surface-container transition-colors cursor-pointer" data-commercial-close-advisory>
            Cerrar
          </button>
          <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'abiertos', 'sla_filter' => 'atrasado'])); ?>" data-commercial-filter-link class="px-5 py-2 rounded-xl text-xs font-bold text-on-error bg-error hover:opacity-95 transition-all shadow-sm flex items-center gap-1.5 cursor-pointer">
            <span>Gestionar Tareas Ahora</span>
            <span class="material-symbols-outlined text-[16px]">arrow_forward</span>
          </a>
        </div>
      </div>
    </div>

    <!-- Modal 2: Inmuebles Pendientes por Actualizar -->
    <div class="fixed inset-0 z-50 items-center justify-center p-4 sm:p-6 bg-[#061D49]/50 backdrop-blur-md commercial-modal commercial-advisory-modal" id="commercial-advisory-modal-property_updates" role="dialog" aria-modal="true" aria-labelledby="commercial-advisory-title-property_updates" aria-hidden="true" data-commercial-advisory-modal="property_updates" data-auto-open="<?php echo $propertyPending > 0 ? '1' : '0'; ?>">
      <div class="bg-surface-container-lowest w-full max-w-xl rounded-3xl shadow-modal border border-surface-container overflow-hidden flex flex-col relative" role="document">
        <div class="p-6 bg-tertiary-fixed/30 border-b border-tertiary-fixed/40 flex items-center justify-between">
          <div class="flex items-center gap-3">
            <span class="w-10 h-10 rounded-2xl bg-tertiary text-on-tertiary flex items-center justify-center shadow-sm">
              <span class="material-symbols-outlined text-[22px]">apartment</span>
            </span>
            <div>
              <span class="font-label-sm text-tertiary uppercase font-bold tracking-wider">Inventario Inmobiliario</span>
              <h2 id="commercial-advisory-title-property_updates" class="font-headline-sm text-headline-sm text-on-surface">Inmuebles por Actualizar</h2>
            </div>
          </div>
          <button type="button" class="w-8 h-8 rounded-full bg-surface-container-low hover:bg-surface-container text-secondary flex items-center justify-center cursor-pointer transition-colors" data-commercial-close-advisory aria-label="Cerrar aviso">
            <span class="material-symbols-outlined text-[18px]">close</span>
          </button>
        </div>
        <div class="p-6 space-y-4">
          <div class="grid grid-cols-3 gap-3 text-center">
            <div class="p-3 rounded-2xl bg-error-container text-on-error-container">
              <span class="font-headline-md text-[26px] font-bold block"><?php echo esc_html((string) $propertyExpired); ?></span>
              <span class="font-label-sm text-label-sm uppercase font-semibold">Vencidos</span>
            </div>
            <div class="p-3 rounded-2xl bg-tertiary-fixed text-on-tertiary-fixed">
              <span class="font-headline-md text-[26px] font-bold block"><?php echo esc_html((string) $propertyAlert); ?></span>
              <span class="font-label-sm text-label-sm uppercase font-semibold">En Alerta</span>
            </div>
            <div class="p-3 rounded-2xl bg-surface-container text-on-surface">
              <span class="font-headline-md text-[26px] font-bold block"><?php echo esc_html((string) $propertyOk); ?></span>
              <span class="font-label-sm text-label-sm uppercase font-semibold">Al Día</span>
            </div>
          </div>
          <p class="font-body-sm text-body-sm text-on-surface-variant leading-relaxed">
            <?php if ($propertyPending > 0): ?>
              Tienes <strong><?php echo esc_html((string) $propertyPending); ?> inmuebles públicos</strong> que superaron el periodo de vigencia o están en ventana de alerta sin contacto verificado con el propietario.
            <?php else: ?>
              Todos los inmuebles públicos se encuentran al día con sus actualizaciones.
            <?php endif; ?>
          </p>
        </div>
        <div class="p-4 bg-surface-container-low border-t border-surface-container flex items-center justify-end gap-3">
          <button type="button" class="px-4 py-2 rounded-xl text-xs font-semibold text-secondary hover:text-on-surface hover:bg-surface-container transition-colors cursor-pointer" data-commercial-close-advisory>
            Cerrar
          </button>
          <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'actualizaciones', 'estado_actualizacion' => ($propertyExpired > 0 ? 'Vencido' : 'Alerta')])); ?>" data-commercial-tab="actualizaciones" class="px-5 py-2 rounded-xl text-xs font-bold text-on-secondary bg-inverse-surface hover:bg-secondary transition-all shadow-sm flex items-center gap-1.5 cursor-pointer">
            <span>Auditar Inmuebles</span>
            <span class="material-symbols-outlined text-[16px]">arrow_forward</span>
          </a>
        </div>
      </div>
    </div>

    <!-- Modal 3: Avisos en Fachada Pendientes -->
    <div class="fixed inset-0 z-50 items-center justify-center p-4 sm:p-6 bg-[#061D49]/50 backdrop-blur-md commercial-modal commercial-advisory-modal" id="commercial-advisory-modal-sign_status" role="dialog" aria-modal="true" aria-labelledby="commercial-advisory-title-sign_status" aria-hidden="true" data-commercial-advisory-modal="sign_status" data-auto-open="<?php echo $signPending > 0 ? '1' : '0'; ?>">
      <div class="bg-surface-container-lowest w-full max-w-xl rounded-3xl shadow-modal border border-surface-container overflow-hidden flex flex-col relative" role="document">
        <div class="p-6 bg-surface-container border-b border-surface-container-high flex items-center justify-between">
          <div class="flex items-center gap-3">
            <span class="w-10 h-10 rounded-2xl bg-secondary text-on-secondary flex items-center justify-center shadow-sm">
              <span class="material-symbols-outlined text-[22px]">signpost</span>
            </span>
            <div>
              <span class="font-label-sm text-secondary uppercase font-bold tracking-wider">Publicidad Exterior</span>
              <h2 id="commercial-advisory-title-sign_status" class="font-headline-sm text-headline-sm text-on-surface">Estado de Avisos en Fachada</h2>
            </div>
          </div>
          <button type="button" class="w-8 h-8 rounded-full bg-surface-container-low hover:bg-surface-container text-secondary flex items-center justify-center cursor-pointer transition-colors" data-commercial-close-advisory aria-label="Cerrar aviso">
            <span class="material-symbols-outlined text-[18px]">close</span>
          </button>
        </div>
        <div class="p-6 space-y-4">
          <div class="grid grid-cols-3 gap-3 text-center">
            <div class="p-3 rounded-2xl bg-error-container text-on-error-container">
              <span class="font-headline-md text-[26px] font-bold block"><?php echo esc_html((string) $retouchExpired); ?></span>
              <span class="font-label-sm text-label-sm uppercase font-semibold">Retoque Vencido</span>
            </div>
            <div class="p-3 rounded-2xl bg-tertiary-fixed text-on-tertiary-fixed">
              <span class="font-headline-md text-[26px] font-bold block"><?php echo esc_html((string) $retouchAlert); ?></span>
              <span class="font-label-sm text-label-sm uppercase font-semibold">Por Vencer</span>
            </div>
            <div class="p-3 rounded-2xl bg-secondary-fixed text-on-secondary-fixed">
              <span class="font-headline-md text-[26px] font-bold block"><?php echo esc_html((string) $newSignLate); ?></span>
              <span class="font-label-sm text-label-sm uppercase font-semibold">Nuevos Atrasados</span>
            </div>
          </div>
          <p class="font-body-sm text-body-sm text-on-surface-variant leading-relaxed">
            <?php if ($signPending > 0): ?>
              Hay <strong><?php echo esc_html((string) $signPending); ?> avisos operativos</strong> que requieren mantenimiento o instalación inmediata en ruta.
            <?php else: ?>
              Todos los avisos de fachada están instalados y al día con sus retoques.
            <?php endif; ?>
          </p>
        </div>
        <div class="p-4 bg-surface-container-low border-t border-surface-container flex items-center justify-end gap-3">
          <button type="button" class="px-4 py-2 rounded-xl text-xs font-semibold text-secondary hover:text-on-surface hover:bg-surface-container transition-colors cursor-pointer" data-commercial-close-advisory>
            Cerrar
          </button>
          <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'avisos'])); ?>" data-commercial-tab="avisos" class="px-5 py-2 rounded-xl text-xs font-bold text-on-secondary bg-inverse-surface hover:bg-secondary transition-all shadow-sm flex items-center gap-1.5 cursor-pointer">
            <span>Ver Rutas de Avisos</span>
            <span class="material-symbols-outlined text-[16px]">arrow_forward</span>
          </a>
        </div>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,mixed> $slaSummary @param array<string,mixed> $properties @param array<string,mixed> $signs @param array<string,mixed> $filters */
  private static function renderHomeCards(array $slaSummary, array $properties, array $signs, string $baseUrl, array $filters): string
  {
    $taskTotal = (int) ($slaSummary['total'] ?? 0);
    $taskOnTime = (int) ($slaSummary['al_dia'] ?? 0);
    $taskOverdue = (int) ($slaSummary['atrasados'] ?? 0);
    $taskCompliancePct = max(0, min(100, (int) ($slaSummary['porcentaje_cumplimiento'] ?? 0)));
    $taskLatePct = max(0, min(100, (int) ($slaSummary['porcentaje_atraso'] ?? 0)));

    $propertyOk = (int) ($properties['actualizacion_ok'] ?? 0);
    $propertyAlert = (int) ($properties['actualizacion_alerta'] ?? 0);
    $propertyExpired = (int) ($properties['actualizacion_vencida'] ?? 0);
    $propertyTotal = (int) ($properties['publicos'] ?? ($propertyOk + $propertyAlert + $propertyExpired));
    $propertyPct = self::percent($propertyOk, $propertyTotal);

    $retouchExpired = (int) ($signs['retoque_vencido'] ?? 0);
    $retouchAlert = (int) ($signs['retoque_alerta'] ?? 0);
    $newSignLate = (int) ($signs['instalacion_atrasada'] ?? 0);
    $signOk = (int) ($signs['ok'] ?? 0);
    $signTotal = (int) ($signs['total'] ?? ($signOk + $retouchExpired + $retouchAlert + $newSignLate));
    $signPct = self::percent($signOk, $signTotal);

    ob_start();
?>
    <section class="w-full px-margin pb-space-lg">
      <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-space-md">
        <!-- Card 1: Alerta Crítica Tareas Atrasadas -->
        <div class="bg-surface-container-lowest p-space-lg rounded-2xl shadow-sm flex flex-col justify-between relative overflow-hidden group hover:shadow-md transition-all">
          <div class="absolute -right-6 -top-6 w-28 h-28 bg-error/5 rounded-full blur-xl pointer-events-none"></div>
          <div>
            <div class="flex items-center justify-between pb-space-md">
              <div class="flex items-center gap-space-xs">
                <span class="p-2 rounded-xl bg-error-container text-on-error-container">
                  <span class="material-symbols-outlined text-[20px]">notification_important</span>
                </span>
                <div>
                  <span class="font-label-sm text-label-sm uppercase font-semibold text-error">Alerta Crítica</span>
                  <h3 class="font-headline-sm text-headline-sm text-on-surface">Tareas Atrasadas</h3>
                </div>
              </div>
              <span class="font-label-sm text-label-sm px-2 py-0.5 rounded-full bg-error-container text-on-error-container font-semibold"><?php echo esc_html((string) $taskLatePct); ?>% Atraso</span>
            </div>
            <div class="flex items-center gap-space-lg py-space-sm">
              <!-- Radial SVG Progress -->
              <div class="relative w-24 h-24 flex-shrink-0">
                <svg class="w-full h-full transform -rotate-90" viewBox="0 0 36 36">
                  <path class="text-error-container" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831" fill="none" stroke="currentColor" stroke-width="3.5"></path>
                  <path class="text-error" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831" fill="none" stroke="currentColor" stroke-dasharray="<?php echo esc_attr((string) $taskCompliancePct); ?>, 100" stroke-linecap="round" stroke-width="3.5"></path>
                </svg>
                <div class="absolute inset-0 flex flex-col items-center justify-center">
                  <span class="font-headline-sm text-headline-sm font-bold text-on-surface leading-none"><?php echo esc_html((string) $taskCompliancePct); ?>%</span>
                  <span class="font-label-sm text-[9px] text-secondary font-medium uppercase mt-0.5">Al Día</span>
                </div>
              </div>
              <div class="flex-1 space-y-space-xs">
                <div class="flex items-baseline gap-1">
                  <span class="font-display-lg text-[34px] leading-tight font-bold text-error"><?php echo esc_html((string) $taskOverdue); ?></span>
                  <span class="font-body-sm text-body-sm text-secondary">/ <?php echo esc_html((string) $taskTotal); ?> abiertas</span>
                </div>
                <p class="font-body-sm text-body-sm text-on-surface-variant">
                  <?php echo esc_html((string) $taskOnTime); ?> casos al día. Se requiere traslado prioritario de cartera comercial.
                </p>
              </div>
            </div>
          </div>
          <div class="pt-space-md mt-space-sm flex items-center justify-between">
            <button type="button" class="font-label-md text-label-md text-error font-semibold flex items-center gap-1 hover:underline cursor-pointer" onclick="document.getElementById('side-drawer').classList.remove('translate-x-full')">
              <span>Ver desglose por consultor/a</span>
              <span class="material-symbols-outlined text-[16px]">arrow_forward</span>
            </button>
            <div class="flex items-center gap-2">
              <button type="button" data-commercial-open-advisory="task_updates" class="px-3 py-2 rounded-xl font-label-md text-label-md font-semibold text-secondary hover:text-on-surface hover:bg-surface-container transition-all cursor-pointer">
                Ver aviso
              </button>
              <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'abiertos', 'sla_filter' => 'atrasado'])); ?>" data-commercial-filter-link class="bg-error text-on-error px-space-md py-2 rounded-xl font-label-md text-label-md font-semibold hover:opacity-95 shadow-sm transition-all cursor-pointer">
                Gestionar Ahora
              </a>
            </div>
          </div>
        </div>

        <!-- Card 2: Actualización de Inmuebles -->
        <div class="bg-surface-container-lowest p-space-lg rounded-2xl shadow-sm flex flex-col justify-between relative overflow-hidden group hover:shadow-md transition-all">
          <div class="absolute -right-6 -top-6 w-28 h-28 bg-primary/5 rounded-full blur-xl pointer-events-none"></div>
          <div>
            <div class="flex items-center justify-between pb-space-md">
              <div class="flex items-center gap-space-xs">
                <span class="p-2 rounded-xl bg-surface-container text-secondary">
                  <span class="material-symbols-outlined text-[20px]">apartment</span>
                </span>
                <div>
                  <span class="font-label-sm text-label-sm uppercase font-semibold text-secondary">Vigencia de Inventario</span>
                  <h3 class="font-headline-sm text-headline-sm text-on-surface">Actualización Inmuebles</h3>
                </div>
              </div>
              <span class="font-label-sm text-label-sm px-2 py-0.5 rounded-full bg-surface-container text-on-surface font-semibold"><?php echo esc_html((string) $propertyTotal); ?> Fichas</span>
            </div>
            <div class="flex items-center gap-space-lg py-space-sm">
              <div class="relative w-24 h-24 flex-shrink-0">
                <svg class="w-full h-full transform -rotate-90" viewBox="0 0 36 36">
                  <path class="text-surface-container-high" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831" fill="none" stroke="currentColor" stroke-width="3.5"></path>
                  <path class="text-primary-container" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831" fill="none" stroke="currentColor" stroke-dasharray="<?php echo esc_attr((string) $propertyPct); ?>, 100" stroke-linecap="round" stroke-width="3.5"></path>
                </svg>
                <div class="absolute inset-0 flex flex-col items-center justify-center">
                  <span class="font-headline-sm text-headline-sm font-bold text-on-surface leading-none"><?php echo esc_html((string) $propertyPct); ?>%</span>
                  <span class="font-label-sm text-[9px] text-secondary font-medium uppercase mt-0.5">Vigentes</span>
                </div>
              </div>
              <div class="flex-1 space-y-2">
                <div class="flex flex-wrap gap-1.5">
                  <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-surface-container text-on-surface font-label-sm text-label-sm">
                    <span class="w-1.5 h-1.5 rounded-full bg-secondary"></span>
                    <strong><?php echo esc_html((string) $propertyOk); ?></strong> Al Día
                  </span>
                  <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-tertiary-fixed text-on-tertiary-fixed font-label-sm text-label-sm font-semibold">
                    <span class="w-1.5 h-1.5 rounded-full bg-tertiary"></span>
                    <strong><?php echo esc_html((string) $propertyAlert); ?></strong> En Alerta
                  </span>
                  <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-error-container text-on-error-container font-label-sm text-label-sm font-semibold">
                    <span class="w-1.5 h-1.5 rounded-full bg-error"></span>
                    <strong><?php echo esc_html((string) $propertyExpired); ?></strong> Vencidos
                  </span>
                </div>
                <p class="font-body-sm text-body-sm text-on-surface-variant">
                  <?php echo esc_html((string) $propertyExpired); ?> inmuebles superaron los 60 días sin contacto de propietario verificado.
                </p>
              </div>
            </div>
          </div>
          <div class="pt-space-md mt-space-sm flex items-center justify-between">
            <a class="font-label-md text-label-md text-secondary font-semibold flex items-center gap-1 hover:underline cursor-pointer" data-commercial-tab="actualizaciones" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'actualizaciones', 'estado_actualizacion' => 'Alerta'])); ?>">
              <span>Filtrar críticos</span>
              <span class="material-symbols-outlined text-[16px]">open_in_new</span>
            </a>
            <div class="flex items-center gap-2">
              <button type="button" data-commercial-open-advisory="property_updates" class="px-3 py-2 rounded-xl font-label-md text-label-md font-semibold text-secondary hover:text-on-surface hover:bg-surface-container transition-all cursor-pointer">
                Ver aviso
              </button>
              <a class="bg-surface-container hover:bg-surface-container-high text-on-surface px-space-md py-2 rounded-xl font-label-md text-label-md font-semibold transition-all cursor-pointer" data-commercial-tab="actualizaciones" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'actualizaciones'])); ?>">
                Auditar Inmuebles
              </a>
            </div>
          </div>
        </div>

        <!-- Card 3: Avisos en Fachada -->
        <div class="bg-surface-container-lowest p-space-lg rounded-2xl shadow-sm flex flex-col justify-between relative overflow-hidden group hover:shadow-md transition-all">
          <div class="absolute -right-6 -top-6 w-28 h-28 bg-secondary/5 rounded-full blur-xl pointer-events-none"></div>
          <div>
            <div class="flex items-center justify-between pb-space-md">
              <div class="flex items-center gap-space-xs">
                <span class="p-2 rounded-xl bg-surface-container-high text-secondary">
                  <span class="material-symbols-outlined text-[20px]">signpost</span>
                </span>
                <div>
                  <span class="font-label-sm text-label-sm uppercase font-semibold text-secondary">Publicidad Exterior</span>
                  <h3 class="font-headline-sm text-headline-sm text-on-surface">Avisos en Fachada</h3>
                </div>
              </div>
              <span class="font-label-sm text-label-sm px-2 py-0.5 rounded-full bg-secondary-fixed text-on-secondary-fixed font-semibold">Ruta Activa</span>
            </div>
            <div class="flex items-center gap-space-lg py-space-sm">
              <div class="relative w-24 h-24 flex-shrink-0">
                <svg class="w-full h-full transform -rotate-90" viewBox="0 0 36 36">
                  <path class="text-surface-container-high" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831" fill="none" stroke="currentColor" stroke-width="3.5"></path>
                  <path class="text-secondary" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831" fill="none" stroke="currentColor" stroke-dasharray="<?php echo esc_attr((string) $signPct); ?>, 100" stroke-linecap="round" stroke-width="3.5"></path>
                </svg>
                <div class="absolute inset-0 flex flex-col items-center justify-center">
                  <span class="font-headline-sm text-headline-sm font-bold text-on-surface leading-none"><?php echo esc_html((string) $signPct); ?>%</span>
                  <span class="font-label-sm text-[9px] text-secondary font-medium uppercase mt-0.5">Óptimos</span>
                </div>
              </div>
              <div class="flex-1 space-y-2">
                <div class="space-y-1">
                  <div class="flex items-center justify-between text-body-sm font-body-sm">
                    <span class="text-error font-medium flex items-center gap-1">
                      <span class="w-2 h-2 rounded-full bg-error"></span>Retoques vencidos:
                    </span>
                    <span class="font-semibold text-error"><?php echo esc_html((string) $retouchExpired); ?></span>
                  </div>
                  <div class="flex items-center justify-between text-body-sm font-body-sm">
                    <span class="text-tertiary font-medium flex items-center gap-1">
                      <span class="w-2 h-2 rounded-full bg-tertiary"></span>Avisos por vencer:
                    </span>
                    <span class="font-semibold text-tertiary"><?php echo esc_html((string) $retouchAlert); ?></span>
                  </div>
                  <div class="flex items-center justify-between text-body-sm font-body-sm">
                    <span class="text-secondary font-medium flex items-center gap-1">
                      <span class="w-2 h-2 rounded-full bg-secondary"></span>Nuevos sin colocar:
                    </span>
                    <span class="font-semibold text-secondary"><?php echo esc_html((string) $newSignLate); ?></span>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <div class="pt-space-md mt-space-sm flex items-center justify-between">
            <a class="font-label-md text-label-md text-secondary font-semibold flex items-center gap-1 hover:underline cursor-pointer" data-commercial-tab="avisos" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'avisos'])); ?>">
              <span>Logística motorizada</span>
              <span class="material-symbols-outlined text-[16px]">navigation</span>
            </a>
            <div class="flex items-center gap-2">
              <button type="button" data-commercial-open-advisory="sign_status" class="px-3 py-2 rounded-xl font-label-md text-label-md font-semibold text-secondary hover:text-on-surface hover:bg-surface-container transition-all cursor-pointer">
                Ver aviso
              </button>
              <a class="bg-surface-container hover:bg-surface-container-high text-on-surface px-space-md py-2 rounded-xl font-label-md text-label-md font-semibold transition-all cursor-pointer" data-commercial-tab="avisos" href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'avisos'])); ?>">
                Ver Rutas Operativas
              </a>
            </div>
          </div>
        </div>
      </div>
    </section>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,int> $counts @param array<string,mixed> $filters */
  private static function renderFunnelPills(string $bucket, array $counts, int $bucketTotal, array $filters, string $baseUrl, string $effectiveBucket = ''): string
  {
    $bucketKey = $effectiveBucket !== '' ? $effectiveBucket : ($bucket === 'inicio' ? 'abiertos' : $bucket);
    $bucketDef = CommercialStatusCatalog::buckets()[$bucketKey] ?? CommercialStatusCatalog::buckets()['abiertos'];
    $selectedStatus = trim((string) ($filters['estado'] ?? ''));
    $baseParams = self::filterParams($filters);

    ob_start();
?>
    <section class="w-full px-margin pb-space-md">
      <div class="bg-surface-container-lowest p-space-md rounded-2xl shadow-sm">
        <div class="flex items-center justify-between mb-space-sm px-space-xs">
          <div class="flex items-center gap-space-xs">
            <span class="material-symbols-outlined text-secondary text-[20px]">filter_list</span>
            <span class="font-label-lg text-label-lg text-on-surface font-semibold">Embudo de Tareas por Estado</span>
          </div>
          <span class="font-body-sm text-body-sm text-secondary">Total: <?php echo esc_html(number_format($bucketTotal)); ?> transacciones activas</span>
        </div>
        <div class="flex items-center gap-2 overflow-x-auto pb-1 scrollbar-none" id="funnel-pills">
          <?php $isAllActive = $selectedStatus === ''; ?>
          <a data-commercial-filter-link href="<?php echo esc_url(self::url($baseUrl, ['tab' => $bucket] + array_diff_key($baseParams, ['estado' => true, 'page' => true]))); ?>" class="funnel-tab flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all whitespace-nowrap cursor-pointer <?php echo $isAllActive ? 'active bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
            <span>Todos</span>
            <span class="px-2 py-0.5 rounded-full <?php echo $isAllActive ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary font-semibold'; ?> text-label-sm"><?php echo esc_html(number_format($bucketTotal)); ?></span>
          </a>
          <?php foreach ($bucketDef['statuses'] as $status): ?>
            <?php
              $statusCount = (int) ($counts[$status] ?? 0);
              $isActive = ($selectedStatus === $status);
              if ($statusCount <= 0 && !$isActive) {
                continue;
              }
            ?>
            <a data-commercial-filter-link href="<?php echo esc_url(self::url($baseUrl, ['tab' => $bucket, 'estado' => $status] + array_diff_key($baseParams, ['estado' => true, 'page' => true]))); ?>" class="funnel-tab flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all whitespace-nowrap cursor-pointer <?php echo $isActive ? 'active bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
              <span><?php echo esc_html($status); ?></span>
              <span class="px-2 py-0.5 rounded-full <?php echo $isActive ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary font-semibold'; ?> text-label-sm"><?php echo esc_html(number_format($statusCount)); ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
    </section>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,mixed> $filters @param array<int,array<string,string>> $ticketEmployees @param array<string,mixed> $filterOptions */
  private static function renderFiltersSection(
    string $bucket,
    array $filters,
    array $ticketEmployees,
    array $filterOptions,
    string $baseUrl,
    bool $isMyTasks = false,
    string $effectiveBucket = '',
    $policy = null
  ): string {
    $canFilterEmployees = ($policy instanceof CommercialAccessPolicy && $policy->canSeeAll($bucket) && !$isMyTasks);
    $activeFilterKeys = array_filter(
      ['busqueda', 'ticket_id', 'id_empleado', 'tema', 'medio', 'barrio', 'sla_filter', 'solicitante', 'celular', 'correo', 'fecha_desde', 'fecha_hasta'],
      static fn(string $k): bool => trim((string) ($filters[$k] ?? '')) !== ''
    );
    $activeCount = count($activeFilterKeys);

    ob_start();
?>
    <section class="w-full px-margin pb-space-md">
      <div class="bg-surface-container-lowest rounded-2xl shadow-sm p-space-lg">
        <div class="flex items-center justify-between pb-space-md cursor-pointer" id="filter-header" onclick="document.getElementById('advanced-filters-panel').classList.toggle('hidden'); document.getElementById('advanced-filters-panel').classList.toggle('grid');">
          <div class="flex items-center gap-space-xs">
            <span class="material-symbols-outlined text-secondary text-[22px]">tune</span>
            <h2 class="font-headline-sm text-headline-sm text-on-surface">Filtros Operativos de Tareas</h2>
            <?php if ($activeCount > 0): ?>
              <span class="font-label-sm text-label-sm bg-primary-container text-on-surface px-2 py-0.5 rounded-full font-semibold ml-2">Filtros Activos: <?php echo esc_html((string) $activeCount); ?></span>
            <?php endif; ?>
          </div>
          <button type="button" class="flex items-center gap-space-xs text-secondary hover:text-on-surface cursor-pointer">
            <span class="font-label-sm text-label-sm font-semibold uppercase">Opciones Avanzadas</span>
            <span class="material-symbols-outlined text-[18px]">unfold_more</span>
          </button>
        </div>

        <form class="commercial-filter-card" data-commercial-filter-form method="get" action="<?php echo esc_url($baseUrl . '/index.php'); ?>">
          <input type="hidden" name="tab" value="<?php echo esc_attr($bucket); ?>">
          <?php if (!empty($filters['estado'])): ?>
            <input type="hidden" name="estado" value="<?php echo esc_attr((string) $filters['estado']); ?>">
          <?php endif; ?>
          <?php if ($isMyTasks && $effectiveBucket !== ''): ?>
            <input type="hidden" name="mis_bucket" value="<?php echo esc_attr($effectiveBucket); ?>">
          <?php endif; ?>
          <?php if (CommercialTicketsRepository::sortKey($filters) !== ''): ?>
            <input type="hidden" name="orden" value="<?php echo esc_attr(CommercialTicketsRepository::sortKey($filters)); ?>">
          <?php endif; ?>

          <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 <?php echo $canFilterEmployees ? 'xl:grid-cols-7' : 'xl:grid-cols-6'; ?> gap-space-sm pt-space-xs">
            <!-- Input Búsqueda Rápida -->
            <div class="space-y-1">
              <label class="block font-label-sm text-label-sm text-secondary font-medium">Búsqueda rápida</label>
              <div class="relative">
                <span class="material-symbols-outlined absolute left-3 top-2.5 text-secondary text-[18px]">search</span>
                <input class="w-full pl-9 pr-3 py-2 bg-surface-container-low focus:bg-surface-container-lowest rounded-xl font-body-sm text-body-sm text-on-surface placeholder:text-secondary/60 outline-none transition-all shadow-inner border border-transparent focus:border-outline-variant" placeholder="Título, cliente o dirección..." type="text" name="busqueda" value="<?php echo esc_attr((string) ($filters['busqueda'] ?? '')); ?>">
              </div>
            </div>

            <!-- ID Tarea -->
            <div class="space-y-1">
              <label class="block font-label-sm text-label-sm text-secondary font-medium">ID Tarea</label>
              <input class="w-full px-3 py-2 bg-surface-container-low focus:bg-surface-container-lowest rounded-xl font-body-sm text-body-sm text-on-surface placeholder:text-secondary/60 outline-none transition-all shadow-inner border border-transparent focus:border-outline-variant" placeholder="Ej: 31797" type="text" name="ticket_id" value="<?php echo esc_attr((string) ($filters['ticket_id'] ?? '')); ?>">
            </div>

            <!-- Funcionario / Responsable -->
            <?php if ($canFilterEmployees): ?>
              <div class="space-y-1">
                <label class="block font-label-sm text-label-sm text-secondary font-medium">Responsable</label>
                <select name="id_empleado" class="w-full px-3 py-2 bg-surface-container-low focus:bg-surface-container-lowest rounded-xl font-body-sm text-body-sm text-on-surface outline-none transition-all cursor-pointer border border-transparent focus:border-outline-variant">
                  <option value="">Todos los consultores</option>
                  <?php foreach ($ticketEmployees as $employee): ?>
                    <?php $empVal = (string) ($employee['id'] ?? ''); ?>
                    <option value="<?php echo esc_attr($empVal); ?>"<?php selected((string) ($filters['id_empleado'] ?? ''), $empVal); ?>><?php echo esc_html((string) ($employee['name'] ?? '')); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            <?php else: ?>
              <input type="hidden" name="id_empleado" value="<?php echo esc_attr((string) ($filters['id_empleado'] ?? '')); ?>">
            <?php endif; ?>

            <!-- Tema de ayuda: el mismo filtro del menú Tareas abiertas › Por tema de ayuda, en todas las pestañas de tareas -->
            <div class="space-y-1">
              <label class="block font-label-sm text-label-sm text-secondary font-medium">Tema de ayuda</label>
              <select name="tema" class="w-full px-3 py-2 bg-surface-container-low focus:bg-surface-container-lowest rounded-xl font-body-sm text-body-sm text-on-surface outline-none transition-all cursor-pointer border border-transparent focus:border-outline-variant">
                <option value="">Todos los temas</option>
                <?php foreach (($filterOptions['temas'] ?? []) as $temaOpt): ?>
                  <option value="<?php echo esc_attr($temaOpt); ?>"<?php selected((string) ($filters['tema'] ?? ''), $temaOpt); ?>><?php echo esc_html($temaOpt); ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- Tipo Gestión / Medio -->
            <div class="space-y-1">
              <label class="block font-label-sm text-label-sm text-secondary font-medium">Tipo Gestión</label>
              <select name="medio" class="w-full px-3 py-2 bg-surface-container-low focus:bg-surface-container-lowest rounded-xl font-body-sm text-body-sm text-on-surface outline-none transition-all cursor-pointer border border-transparent focus:border-outline-variant">
                <option value="">Cualquier tipo</option>
                <?php foreach (($filterOptions['medios'] ?? []) as $med): ?>
                  <option value="<?php echo esc_attr($med); ?>"<?php selected((string) ($filters['medio'] ?? ''), $med); ?>><?php echo esc_html($med); ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- Barrio / Ubicación -->
            <div class="space-y-1">
              <label class="block font-label-sm text-label-sm text-secondary font-medium">Zona / Barrio</label>
              <select name="barrio" class="w-full px-3 py-2 bg-surface-container-low focus:bg-surface-container-lowest rounded-xl font-body-sm text-body-sm text-on-surface outline-none transition-all cursor-pointer border border-transparent focus:border-outline-variant">
                <option value="">Todas las zonas</option>
                <?php foreach (($filterOptions['barrios'] ?? []) as $barr): ?>
                  <option value="<?php echo esc_attr($barr); ?>"<?php selected((string) ($filters['barrio'] ?? ''), $barr); ?>><?php echo esc_html($barr); ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- Plazo de atención (SLA) -->
            <div class="space-y-1">
              <label class="block font-label-sm text-label-sm text-secondary font-medium">¿Va a tiempo?</label>
              <select name="sla_filter" class="w-full px-3 py-2 bg-surface-container-low focus:bg-surface-container-lowest rounded-xl font-body-sm text-body-sm text-on-surface outline-none transition-all cursor-pointer border border-transparent focus:border-outline-variant">
                <option value="">Todas</option>
                <option value="atrasado"<?php selected((string) ($filters['sla_filter'] ?? ''), 'atrasado'); ?>>Fuera de plazo (atrasadas)</option>
                <option value="al_dia"<?php selected((string) ($filters['sla_filter'] ?? ''), 'al_dia'); ?>>A tiempo</option>
              </select>
            </div>
          </div>

          <!-- Campos Avanzados (Desplegables) -->
          <div id="advanced-filters-panel" class="hidden grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-space-sm pt-space-md border-t border-surface-container mt-space-md">
            <div class="space-y-1">
              <label class="block font-label-sm text-label-sm text-secondary font-medium">Solicitante</label>
              <input class="w-full px-3 py-2 bg-surface-container-low rounded-xl font-body-sm text-body-sm text-on-surface outline-none" placeholder="Nombre cliente" type="text" name="solicitante" value="<?php echo esc_attr((string) ($filters['solicitante'] ?? '')); ?>">
            </div>
            <div class="space-y-1">
              <label class="block font-label-sm text-label-sm text-secondary font-medium">Correo</label>
              <input class="w-full px-3 py-2 bg-surface-container-low rounded-xl font-body-sm text-body-sm text-on-surface outline-none" placeholder="correo@ejemplo.com" type="text" name="correo" value="<?php echo esc_attr((string) ($filters['correo'] ?? '')); ?>">
            </div>
            <div class="space-y-1">
              <label class="block font-label-sm text-label-sm text-secondary font-medium">Celular</label>
              <input class="w-full px-3 py-2 bg-surface-container-low rounded-xl font-body-sm text-body-sm text-on-surface outline-none" placeholder="Número móvil" type="text" name="celular" value="<?php echo esc_attr((string) ($filters['celular'] ?? '')); ?>">
            </div>
            <div class="space-y-1">
              <label class="block font-label-sm text-label-sm text-secondary font-medium">Fecha Desde</label>
              <input class="w-full px-3 py-2 bg-surface-container-low rounded-xl font-body-sm text-body-sm text-on-surface outline-none" type="date" name="fecha_desde" value="<?php echo esc_attr((string) ($filters['fecha_desde'] ?? '')); ?>">
            </div>
            <div class="space-y-1">
              <label class="block font-label-sm text-label-sm text-secondary font-medium">Fecha Hasta</label>
              <input class="w-full px-3 py-2 bg-surface-container-low rounded-xl font-body-sm text-body-sm text-on-surface outline-none" type="date" name="fecha_hasta" value="<?php echo esc_attr((string) ($filters['fecha_hasta'] ?? '')); ?>">
            </div>
          </div>

          <!-- Acciones de Filtrado -->
          <div class="flex items-center justify-end gap-space-sm pt-space-md mt-space-sm">
            <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => $bucket] + self::globalFilterParams($filters))); ?>" data-commercial-filter-link class="px-space-md py-2 rounded-xl text-secondary hover:text-on-surface hover:bg-surface-container font-label-md text-label-md transition-colors cursor-pointer">
              Restablecer
            </a>
            <button type="submit" class="flex items-center gap-space-xs bg-inverse-surface hover:bg-secondary text-on-secondary px-space-lg py-2 rounded-xl font-label-md text-label-md font-semibold transition-all shadow-sm cursor-pointer">
              <span class="material-symbols-outlined text-[18px]">filter_alt</span>
              <span>Aplicar Filtros</span>
            </button>
          </div>
        </form>
      </div>
    </section>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<int,array<string,mixed>> $rows @param array<string,int> $pagination @param array<string,mixed> $filters */
  /**
   * Selector "Ordenar" de la tabla de tareas: lleva los filtros activos ocultos y, al cambiar, recarga el listado con el orden
   * (commercial-dashboard.js lo envía solo). Sin orden elegido, las abiertas van por semáforo y las demás por actividad.
   * @param array<string,mixed> $filters
   */
  private static function renderTicketSortForm(string $bucket, array $filters, string $baseUrl, string $listBucket): string
  {
    $current = CommercialTicketsRepository::sortKey($filters);
    $options = ['' => $listBucket === 'abiertos' ? 'Más urgentes primero' : 'Actividad más reciente'];
    foreach (CommercialTicketsRepository::SORTS as $key => $label) {
      if (($key === 'actividad' && $listBucket !== 'abiertos') || ($key === 'retomar' && $listBucket !== 'postergados')) {
        continue;
      }
      $options[$key] = $label;
    }
    $hidden = ['tab' => $bucket] + array_diff_key(self::filterParams($filters), ['page' => true, 'orden' => true]);
    ob_start();
?>
    <form class="flex items-center gap-2" data-commercial-filter-form data-commercial-sort-form method="get" action="<?php echo esc_url($baseUrl . '/index.php'); ?>">
      <?php foreach ($hidden as $name => $value): ?>
        <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>">
      <?php endforeach; ?>
      <label for="commercial-ticket-sort" class="flex items-center gap-1 font-label-sm text-label-sm font-semibold text-secondary whitespace-nowrap">
        <span class="material-symbols-outlined text-[18px]" aria-hidden="true">swap_vert</span>
        <span>Ordenar</span>
      </label>
      <select id="commercial-ticket-sort" name="orden" class="px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 font-body-sm text-body-sm text-on-surface outline-none cursor-pointer focus:border-outline-variant">
        <?php foreach ($options as $key => $label): ?>
          <option value="<?php echo esc_attr($key); ?>"<?php selected($current, $key); ?>><?php echo esc_html($label); ?></option>
        <?php endforeach; ?>
      </select>
      <noscript><button type="submit" class="px-3 py-2 rounded-xl bg-primary text-white font-label-sm text-label-sm font-semibold">Ordenar</button></noscript>
    </form>
<?php
    return (string) ob_get_clean();
  }

  private static function renderTicketsTableSection(
    string $bucket,
    array $rows,
    array $pagination,
    int $visibleTotal,
    $policy,
    string $baseUrl,
    array $filters,
    string $effectiveBucket = ''
  ): string {
    ob_start();
?>
    <section class="w-full px-margin pb-space-xl">
      <div class="bg-surface-container-lowest rounded-2xl shadow-sm overflow-hidden">
        <!-- Toolbar Superior de Tabla -->
        <div class="px-space-lg py-space-md flex flex-col sm:flex-row items-center justify-between gap-space-sm bg-surface-container-low/50">
          <div class="flex items-center gap-space-sm">
            <span class="font-headline-sm text-headline-sm text-on-surface">Tareas Operativas Activas</span>
            <span class="px-2 py-0.5 rounded-full bg-secondary-fixed text-on-secondary-fixed font-label-sm text-label-sm font-semibold">Mostrando <?php echo esc_html((string) count($rows)); ?> de <?php echo esc_html((string) $visibleTotal); ?></span>
          </div>
          <div class="flex items-center gap-space-xs">
            <?php echo self::renderTicketSortForm($bucket, $filters, $baseUrl, $effectiveBucket !== '' ? $effectiveBucket : $bucket); ?>
            <button type="button" class="p-2 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface transition-colors cursor-pointer" title="Actualizar vista" onclick="window.location.reload()">
              <span class="material-symbols-outlined text-[18px]">sync</span>
            </button>
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canAct('tarea_exportar')): ?>
            <button type="button" class="p-2 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface transition-colors cursor-pointer" id="btn-export-csv" title="Exportar CSV">
              <span class="material-symbols-outlined text-[18px]">file_download</span>
            </button>
            <?php endif; ?>
          </div>
        </div>

        <!-- Tabla Responsive -->
        <div class="overflow-x-auto">
          <table class="w-full text-left border-collapse" id="commercial-tickets-table">
            <thead>
              <tr class="bg-surface-container text-secondary font-label-sm text-label-sm uppercase tracking-wider">
                <th class="py-3 px-space-md font-semibold">ID / Código</th>
                <th class="py-3 px-space-md font-semibold">Tarea &amp; Solicitante</th>
                <th class="py-3 px-space-md font-semibold">Responsable</th>
                <th class="py-3 px-space-md font-semibold">Inmueble / Zona</th>
                <th class="py-3 px-space-md font-semibold">Estado comercial</th>
                <th class="py-3 px-space-md font-semibold">¿Va a tiempo?</th>
                <th class="py-3 px-space-md font-semibold text-right">Acciones</th>
              </tr>
            </thead>
            <tbody class="divide-y-0 text-on-surface font-body-sm text-body-sm">
              <?php if (empty($rows)): ?>
                <tr>
                  <td colspan="7" class="py-16 text-center text-secondary">
                    <span class="material-symbols-outlined text-[48px] text-secondary/40 block mb-2">folder_open</span>
                    <p class="font-headline-sm text-headline-sm">Sin tareas en esta vista</p>
                    <p class="font-body-sm text-body-sm text-secondary">Prueba con otro estado o restablece los filtros actuales.</p>
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($rows as $row): ?>
                  <?php echo self::renderTicketRow($row, $policy); ?>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <!-- Paginador de Tabla -->
        <?php echo self::renderTablePagination($bucket, $filters, $pagination, $baseUrl); ?>
      </div>
    </section>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,mixed> $row */
  private static function renderTicketRow(array $row, $policy): string
  {
    $pk = (int) ($row['_ID'] ?? 0);
    $logicalId = trim((string) ($row['id_ticket'] ?? '')) ?: (string) $pk;
    $subject = trim((string) ($row['asunto'] ?? '')) ?: 'Tarea comercial';
    $status = trim((string) ($row['estado_comercial'] ?? 'Sin estado'));
    $requester = trim((string) ($row['solicitante'] ?? '')) ?: 'Sin solicitante';
    $requesterPhone = trim((string) ($row['celular_solicitante'] ?? $row['celular'] ?? ''));
    $assigned = trim((string) ($row['nombre_empleado'] ?? 'Sin asignar')) ?: 'Sin asignar';
    $assignedCargo = trim((string) ($row['cargo_empleado'] ?? 'Consultor comercial'));

    $propertyTitle = trim((string) ($row['inmueble'] ?? ''));
    if ($propertyTitle === '') {
      $idInm = trim((string) ($row['id_inmueble'] ?? ''));
      $propertyTitle = $idInm !== '' ? ('Inmueble #' . $idInm) : 'Inmueble comercial';
    }
    $locationZone = trim(implode(', ', array_filter([trim((string) ($row['barrio'] ?? '')), trim((string) ($row['direccion'] ?? ''))])));

    $priority = trim((string) ($row['prioridad'] ?? ''));
    $priorityLabel = '';
    $priorityColor = 'text-secondary';
    if (stripos($priority, 'alta') !== false || stripos($priority, 'urgente') !== false) {
      $priorityLabel = 'Prioridad Alta';
      $priorityColor = 'text-error';
    } elseif (stripos($priority, 'media') !== false) {
      $priorityLabel = 'Prioridad Media';
      $priorityColor = 'text-tertiary';
    } elseif ($priority !== '') {
      $priorityLabel = $priority;
    }

    $managementType = trim((string) ($row['tipo_inmueble'] ?? $row['medio'] ?? $row['tipo'] ?? 'Comercial'));
    if ($managementType === '') {
      $managementType = 'Venta / Arriendo';
    }

    $slaStatus = trim((string) ($row['scm_sla_status'] ?? ''));
    $attentionDays = (int) ($row['scm_attention_days'] ?? 0);
    $dueDays = (int) ($row['scm_sla_due_days'] ?? 0);
    if ($dueDays <= 0) {
      $dueDays = 30;
    }

    $generalEstado = (string) ($row['estado'] ?? '');
    $isTicketClosed = ($slaStatus === 'cerrado' || CommercialStatusCatalog::isClosed($status, $generalEstado));
    $isTicketPostponed = (!$isTicketClosed && ($slaStatus === 'postergado' || CommercialStatusCatalog::isPostponed($status, $generalEstado)));
    $postponedLabel = '';

    $isOverdue = (!$isTicketClosed && !$isTicketPostponed && $slaStatus === 'atrasado');
    $isWarning = (!$isTicketClosed && !$isTicketPostponed && !$isOverdue && $attentionDays >= (int) ($dueDays * 0.8));

    if ($isTicketClosed) {
      $slaBadgeLabel = 'Cerrado';
      $slaBadgeBg = 'bg-surface-container';
      $slaBadgeText = 'text-on-surface-variant';
      $slaBarBg = 'bg-surface-container';
      $slaBarFill = 'bg-outline-variant';
      $slaBarPct = 100;
      $slaDaysColor = 'text-on-surface-variant';
    } elseif ($isTicketPostponed) {
      $slaBadgeLabel = 'Postergado';
      $slaBadgeBg = 'bg-amber-100';
      $slaBadgeText = 'text-amber-800';
      $slaBarBg = 'bg-amber-50';
      $slaBarFill = 'bg-amber-500';
      $slaBarPct = 50;
      $slaDaysColor = 'text-amber-700';
      // En vez de días de atención: hasta cuándo está postergada (fecha para retomar) y cuántos días faltan.
      $postponedLabel = 'Sin fecha para retomar';
      $resumeTs = (int) ($row['fecha_retomar'] ?? 0);
      if ($resumeTs > 0) {
        $zone = new \DateTimeZone(\SCM\Support\ColombiaBusinessCalendar::TIMEZONE);
        $resumeDay = (new \DateTimeImmutable('@' . $resumeTs))->setTimezone($zone)->setTime(0, 0);
        $today = new \DateTimeImmutable('today', $zone);
        $left = (int) $today->diff($resumeDay)->format('%r%a');
        $postponedLabel = 'Hasta ' . $resumeDay->format('d/m/Y');
        $slaBadgeLabel = $left > 1 ? 'Faltan ' . $left . ' días' : ($left === 1 ? 'Mañana' : 'Hoy');
        // La barra se llena en el último mes antes de volver (con más días, se ve casi vacía).
        $slaBarPct = max(5, min(100, (int) round((1 - max(0, $left) / 30) * 100)));
      }
    } elseif ($isOverdue) {
      $slaBadgeLabel = 'Vencido';
      $slaBadgeBg = 'bg-error-container';
      $slaBadgeText = 'text-on-error-container';
      $slaBarBg = 'bg-error-container';
      $slaBarFill = 'bg-error';
      $slaBarPct = 100;
      $slaDaysColor = 'text-error';
    } elseif ($isWarning) {
      $slaBadgeLabel = 'Por Vencer';
      $slaBadgeBg = 'bg-tertiary-fixed';
      $slaBadgeText = 'text-on-tertiary-fixed';
      $slaBarBg = 'bg-tertiary-fixed-dim/40';
      $slaBarFill = 'bg-tertiary';
      $slaBarPct = min(100, (int) round(($attentionDays / $dueDays) * 100));
      $slaDaysColor = 'text-tertiary';
    } else {
      $slaBadgeLabel = 'OK';
      $slaBadgeBg = 'bg-surface-container';
      $slaBadgeText = 'text-on-surface';
      $slaBarBg = 'bg-surface-container';
      $slaBarFill = 'bg-secondary';
      $slaBarPct = min(100, max(5, (int) round(($attentionDays / $dueDays) * 100)));
      $slaDaysColor = 'text-on-surface';
    }

    $badgeTone = 'bg-surface-container text-on-surface';
    if (stripos($status, 'aprob') !== false || stripos($status, 'cierre') !== false || stripos($status, 'nuevo') !== false) {
      $badgeTone = 'bg-primary-container text-on-surface';
    } elseif (stripos($status, 'contact') !== false || stripos($status, 'muestra') !== false || stripos($status, 'inmueble') !== false) {
      $badgeTone = 'bg-surface-container-high text-on-secondary-container';
    } elseif (stripos($status, 'estudio') !== false || stripos($status, 'prospect') !== false) {
      $badgeTone = 'bg-tertiary-fixed text-on-tertiary-fixed';
    }

    $canOpen = !$policy instanceof CommercialAccessPolicy || $policy->canAct('ver_ticket');
    $empInitials = self::initials($assigned);

    ob_start();
?>
    <tr class="hover:bg-surface-container-low transition-colors group">
      <td class="py-space-md px-space-md whitespace-nowrap">
        <span class="inline-flex items-center gap-1 font-label-md text-label-md font-semibold px-2.5 py-1 rounded-lg bg-surface-container text-on-surface">
          #<?php echo esc_html($logicalId); ?>
        </span>
        <?php if ($priorityLabel !== ''): ?>
          <span class="block text-[10px] <?php echo esc_attr($priorityColor); ?> font-semibold mt-0.5"><?php echo esc_html($priorityLabel); ?></span>
        <?php endif; ?>
      </td>
      <td class="py-space-md px-space-md">
        <?php if ($canOpen): ?>
          <button type="button" class="text-left font-title-md text-title-md font-semibold text-on-surface group-hover:text-primary transition-colors cursor-pointer" data-commercial-open-case="<?php echo esc_attr((string) $pk); ?>">
            <?php echo esc_html($subject); ?>
          </button>
        <?php else: ?>
          <div class="font-title-md text-title-md font-semibold text-on-surface">
            <?php echo esc_html($subject); ?>
          </div>
        <?php endif; ?>
        <div class="text-secondary font-body-sm text-body-sm flex items-center gap-1.5 mt-0.5">
          <span class="material-symbols-outlined text-[14px]">person</span>
          <span><?php echo esc_html($requester); ?></span>
          <?php if ($requesterPhone !== ''): ?>
            <span class="text-outline-variant">•</span>
            <span class="text-secondary font-mono text-[11px]"><?php echo esc_html($requesterPhone); ?></span>
          <?php endif; ?>
        </div>
      </td>
      <td class="py-space-md px-space-md whitespace-nowrap">
        <div class="flex items-center gap-2">
          <div class="w-8 h-8 rounded-full bg-secondary-fixed text-on-secondary-fixed flex items-center justify-center font-semibold text-label-sm">
            <?php echo esc_html($empInitials); ?>
          </div>
          <div>
            <span class="block font-label-md text-label-md font-semibold text-on-surface"><?php echo esc_html($assigned); ?></span>
            <span class="block text-[11px] text-secondary"><?php echo esc_html($assignedCargo); ?></span>
          </div>
        </div>
      </td>
      <td class="py-space-md px-space-md">
        <div class="font-label-md text-label-md font-medium text-on-surface"><?php echo esc_html($propertyTitle); ?></div>
        <?php if ($locationZone !== ''): ?>
          <div class="text-secondary flex items-center gap-1 text-[11px] mt-0.5">
            <span class="material-symbols-outlined text-[13px] text-tertiary">location_on</span>
            <span><?php echo esc_html($locationZone); ?></span>
          </div>
        <?php endif; ?>
      </td>
      <td class="py-space-md px-space-md whitespace-nowrap">
        <span class="inline-block px-2.5 py-1 rounded-full <?php echo esc_attr($badgeTone); ?> font-label-sm text-label-sm font-semibold">
          <?php echo esc_html($status); ?>
        </span>
      </td>
      <td class="py-space-md px-space-md whitespace-nowrap">
        <div class="space-y-1 <?php echo $isTicketPostponed ? 'w-48' : 'w-36'; ?>">
          <div class="flex items-center justify-between gap-2 text-[11px]">
            <span class="font-semibold <?php echo esc_attr($slaDaysColor); ?>"><?php echo esc_html($isTicketPostponed ? $postponedLabel : $attentionDays . ' / ' . $dueDays . ' días'); ?></span>
            <span class="px-1.5 py-0.2 rounded <?php echo esc_attr($slaBadgeBg . ' ' . $slaBadgeText); ?> font-bold text-[10px]"><?php echo esc_html($slaBadgeLabel); ?></span>
          </div>
          <div class="w-full h-1.5 rounded-full <?php echo esc_attr($slaBarBg); ?> overflow-hidden">
            <div class="<?php echo esc_attr($slaBarFill); ?> h-full rounded-full" style="width: <?php echo esc_attr((string) $slaBarPct); ?>%;"></div>
          </div>
        </div>
      </td>
      <td class="py-space-md px-space-md text-right whitespace-nowrap">
        <div class="flex items-center justify-end gap-1">
          <?php if ($requesterPhone !== ''): ?>
            <?php $phoneClean = preg_replace('/[^0-9]/', '', $requesterPhone); ?>
            <a href="https://wa.me/<?php echo esc_attr($phoneClean); ?>" target="_blank" rel="noopener" class="p-1.5 rounded-lg hover:bg-surface-container text-secondary hover:text-on-surface transition-colors inline-flex" title="Contactar por WhatsApp">
              <span class="material-symbols-outlined text-[18px]">phone_forwarded</span>
            </a>
          <?php endif; ?>
          <?php if ($canOpen): ?>
            <button type="button" class="p-1.5 rounded-lg hover:bg-surface-container text-secondary hover:text-on-surface transition-colors cursor-pointer inline-flex" data-commercial-open-case="<?php echo esc_attr((string) $pk); ?>" title="Ver ficha completa">
              <span class="material-symbols-outlined text-[18px]">visibility</span>
            </button>
            <button type="button" class="p-1.5 rounded-lg hover:bg-surface-container text-secondary hover:text-on-surface transition-colors cursor-pointer inline-flex" data-commercial-open-case="<?php echo esc_attr((string) $pk); ?>" title="Más opciones">
              <span class="material-symbols-outlined text-[18px]">more_vert</span>
            </button>
          <?php endif; ?>
        </div>
      </td>
    </tr>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,mixed> $filters @param array<string,int> $pagination */
  private static function renderTablePagination(string $bucket, array $filters, array $pagination, string $baseUrl): string
  {
    $page = max(1, (int) ($pagination['page'] ?? 1));
    $totalPages = max(1, (int) ($pagination['total_pages'] ?? 1));
    $total = (int) ($pagination['total'] ?? 0);
    $common = ['tab' => $bucket] + array_diff_key(self::filterParams($filters), ['page' => true]);

    $start = max(1, $page - 2);
    $end = min($totalPages, $page + 2);

    ob_start();
?>
    <div class="px-space-lg py-space-md flex flex-col sm:flex-row items-center justify-between gap-space-sm bg-surface-container-lowest border-t border-surface-container">
      <span class="font-body-sm text-body-sm text-secondary">
        Página <strong><?php echo esc_html((string) $page); ?></strong> de <strong><?php echo esc_html((string) $totalPages); ?></strong> (<?php echo esc_html(number_format($total)); ?> registros totales)
      </span>
      <div class="flex items-center gap-1">
        <?php if ($page > 1): ?>
          <a data-commercial-filter-link href="<?php echo esc_url(self::url($baseUrl, $common + ['page' => $page - 1])); ?>" class="px-3 py-1.5 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface font-label-sm text-label-sm transition-colors cursor-pointer">
            Anterior
          </a>
        <?php else: ?>
          <button class="px-3 py-1.5 rounded-lg bg-surface-container text-on-surface font-label-sm text-label-sm opacity-40 cursor-not-allowed" disabled>
            Anterior
          </button>
        <?php endif; ?>

        <?php for ($i = $start; $i <= $end; $i++): ?>
          <?php if ($i === $page): ?>
            <span class="w-8 h-8 rounded-lg bg-inverse-surface text-on-secondary font-label-sm text-label-sm font-semibold flex items-center justify-center">
              <?php echo $i; ?>
            </span>
          <?php else: ?>
            <a data-commercial-filter-link href="<?php echo esc_url(self::url($baseUrl, $common + ['page' => $i])); ?>" class="w-8 h-8 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface font-label-sm text-label-sm flex items-center justify-center transition-colors cursor-pointer">
              <?php echo $i; ?>
            </a>
          <?php endif; ?>
        <?php endfor; ?>

        <?php if ($end < $totalPages): ?>
          <span class="text-secondary px-1">...</span>
          <a data-commercial-filter-link href="<?php echo esc_url(self::url($baseUrl, $common + ['page' => $totalPages])); ?>" class="w-8 h-8 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface font-label-sm text-label-sm flex items-center justify-center transition-colors cursor-pointer">
            <?php echo $totalPages; ?>
          </a>
        <?php endif; ?>

        <?php if ($page < $totalPages): ?>
          <a data-commercial-filter-link href="<?php echo esc_url(self::url($baseUrl, $common + ['page' => $page + 1])); ?>" class="px-3 py-1.5 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface font-label-sm text-label-sm transition-colors cursor-pointer">
            Siguiente
          </a>
        <?php else: ?>
          <button class="px-3 py-1.5 rounded-lg bg-surface-container text-on-surface font-label-sm text-label-sm opacity-40 cursor-not-allowed" disabled>
            Siguiente
          </button>
        <?php endif; ?>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,mixed> $slaSummary @param array<int,array<string,mixed>> $overdueAdvisors @param array<string,mixed> $filters @param bool $seesTeam Si puede ver todo el equipo (solo entonces se ofrece quitar los filtros). */
  private static function renderSideDrawer(array $slaSummary, array $overdueAdvisors, string $baseUrl, array $filters, bool $seesTeam = false): string
  {
    $taskCompliancePct = max(0, min(100, (int) ($slaSummary['porcentaje_cumplimiento'] ?? 0)));
    $taskOverdue = (int) ($slaSummary['atrasados'] ?? 0);
    $gap = max(0, 85 - $taskCompliancePct);
    // Los filtros de la lista también limitan la auditoría (el de «¿A tiempo?» no: el resumen cuenta antes de aplicarlo).
    $filterLabels = [
      'busqueda' => 'Búsqueda', 'ticket_id' => 'Tarea', 'id_empleado' => 'Consultor/a', 'tema' => 'Tema', 'medio' => 'Medio',
      'barrio' => 'Zona', 'solicitante' => 'Cliente', 'celular' => 'Celular', 'correo' => 'Correo',
      'fecha_desde' => 'Desde', 'fecha_hasta' => 'Hasta', 'estado' => 'Estado',
    ];
    $activeFilters = [];
    foreach ($filterLabels as $key => $label) {
      $value = trim((string) ($filters[$key] ?? ''));
      if ($value === '') {
        continue;
      }
      if ($key === 'id_empleado') {
        foreach ($overdueAdvisors as $advisor) {
          if ((string) ($advisor['id'] ?? '') === $value) {
            $value = (string) ($advisor['name'] ?? $value);
            break;
          }
        }
      }
      $activeFilters[] = $label . ': ' . $value;
    }

    ob_start();
?>
    <div class="fixed inset-y-0 right-0 z-50 w-full sm:w-[480px] bg-surface-container-lowest shadow-2xl transform translate-x-full transition-transform duration-300 ease-in-out flex flex-col justify-between border-l border-outline-variant/30" id="side-drawer">
      <!-- Header Drawer -->
      <div class="p-space-lg bg-surface-container-low flex items-center justify-between">
        <div class="flex items-center gap-space-xs">
          <span class="p-2 rounded-xl bg-error-container text-on-error-container">
            <span class="material-symbols-outlined text-[20px]">warning</span>
          </span>
          <div>
            <span class="font-label-sm text-label-sm uppercase font-semibold text-error">Protocolo de Escalabilidad</span>
            <h2 class="font-headline-sm text-headline-sm text-on-surface">Auditoría: Tareas Atrasadas</h2>
          </div>
        </div>
        <button type="button" class="w-8 h-8 rounded-full hover:bg-surface-container-high text-secondary flex items-center justify-center cursor-pointer transition-colors" onclick="document.getElementById('side-drawer').classList.add('translate-x-full')">
          <span class="material-symbols-outlined text-[20px]">close</span>
        </button>
      </div>

      <!-- Contenido Drawer -->
      <div class="p-space-lg overflow-y-auto space-y-space-md flex-1">
        <?php if ($activeFilters !== [] && $seesTeam): ?>
          <div class="p-space-sm rounded-2xl bg-surface-container-low border border-outline-variant/40 flex items-start justify-between gap-space-sm" data-scm-drawer-filters>
            <div class="flex items-start gap-2 min-w-0">
              <span class="material-symbols-outlined text-[18px] text-primary mt-0.5" aria-hidden="true">filter_alt</span>
              <div class="min-w-0">
                <span class="block font-label-md text-label-md font-semibold text-on-surface">Filtrado</span>
                <span class="block font-body-sm text-body-sm text-secondary break-words"><?php echo esc_html(implode(' · ', $activeFilters)); ?></span>
              </div>
            </div>
            <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'abiertos'])); ?>" data-commercial-filter-link class="shrink-0 px-2.5 py-1 rounded-lg bg-primary text-white font-label-sm text-label-sm font-semibold cursor-pointer" onclick="document.getElementById('side-drawer').classList.add('translate-x-full')">
              Ver todo el equipo
            </a>
          </div>
        <?php endif; ?>
        <div class="bg-error-container/40 p-space-md rounded-2xl space-y-1">
          <div class="flex items-center justify-between font-label-md text-label-md text-on-error-container font-semibold">
            <span>Meta de Cumplimiento: 85%</span>
            <span class="text-error font-bold">Actual: <?php echo esc_html((string) $taskCompliancePct); ?>%</span>
          </div>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            El indicador general presenta una desviación de <?php echo esc_html((string) $gap); ?> puntos porcentuales. <?php echo esc_html((string) $taskOverdue); ?> <?php echo $taskOverdue === 1 ? 'tarea abierta está fuera' : 'tareas abiertas están fuera'; ?> del plazo de atención.
          </p>
        </div>

        <div class="space-y-space-xs">
          <h4 class="font-label-md text-label-md uppercase tracking-wider text-secondary font-semibold">
            Distribución por consultor comercial
          </h4>
          <div class="space-y-2 pt-1">
            <?php if (empty($overdueAdvisors)): ?>
              <div class="p-space-md rounded-xl bg-surface-container-low text-center text-secondary font-body-sm">
                No hay consultores con tareas atrasadas actualmente.
              </div>
            <?php else: ?>
              <?php foreach ($overdueAdvisors as $advisor): ?>
                <div class="bg-surface-container-low p-space-sm rounded-xl flex items-center justify-between">
                  <div class="flex items-center gap-2">
                    <div class="w-8 h-8 rounded-full bg-error text-on-error flex items-center justify-center font-semibold text-label-sm">
                      <?php echo esc_html((string) ($advisor['initials'] ?? 'KY')); ?>
                    </div>
                    <div>
                      <span class="block font-label-md text-label-md font-semibold text-on-surface"><?php echo esc_html((string) ($advisor['name'] ?? 'Consultor/a')); ?></span>
                      <span class="block font-body-sm text-body-sm text-secondary"><?php echo esc_html((string) ($advisor['count'] ?? 0)); ?> tareas atrasadas</span>
                    </div>
                  </div>
                  <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'abiertos', 'id_empleado' => $advisor['id'], 'sla_filter' => 'atrasado'])); ?>" data-commercial-filter-link class="px-2.5 py-1 bg-surface-container hover:bg-surface-container-high text-on-surface rounded-lg font-label-sm text-label-sm font-semibold transition-colors cursor-pointer" onclick="document.getElementById('side-drawer').classList.add('translate-x-full')">
                    Ver cartera
                  </a>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>

        <div class="p-space-md rounded-2xl bg-surface-container space-y-2">
          <span class="font-label-md text-label-md font-semibold text-on-surface flex items-center gap-1">
            <span class="material-symbols-outlined text-[18px] text-tertiary">lightbulb</span>
            Acción Operativa Sugerida
          </span>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            Activar la cuadrilla de soporte comercial para descongestionar el embudo de atención y transferir leads fríos a automatización WhatsApp.
          </p>
        </div>
      </div>

      <!-- Footer Drawer -->
      <div class="p-space-lg bg-surface-container-low flex items-center gap-space-sm">
        <button type="button" class="flex-1 py-2.5 rounded-xl bg-surface-container hover:bg-surface-container-high text-on-surface font-label-md text-label-md font-semibold transition-colors cursor-pointer" onclick="document.getElementById('side-drawer').classList.add('translate-x-full')">
          Cerrar
        </button>
        <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'abiertos', 'sla_filter' => 'atrasado'])); ?>" data-commercial-filter-link class="flex-1 text-center py-2.5 rounded-xl bg-inverse-surface hover:bg-secondary text-on-secondary font-label-md text-label-md font-semibold transition-all shadow-md cursor-pointer" onclick="document.getElementById('side-drawer').classList.add('translate-x-full')">
          Gestionar Todo
        </a>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,mixed> $result @param array<string,mixed> $filters @param array<int,array<string,string>> $ticketEmployees @param array<string,mixed> $filterOptions @param array<string,int> $tabCounts */
  public static function renderTickets(
    string $bucket,
    array $result,
    array $filters,
    array $ticketEmployees,
    array $filterOptions,
    array $tabCounts,
    $policy,
    string $baseUrl,
    array $homeDashboard = []
  ): string {
    $isMyTasks = ($bucket === 'mis_tickets');
    if ($isMyTasks) {
      $homeDashboard = []; // Sus indicadores salen de sus propias tareas, nunca del tablero del equipo.
    }
    $effectiveBucket = $isMyTasks ? self::myTasksBucket($filters, (string) ($result['effective_bucket'] ?? '')) : $bucket;
    $bucketDef = CommercialStatusCatalog::buckets()[$effectiveBucket] ?? CommercialStatusCatalog::buckets()['abiertos'];
    $rows = is_array($result['rows'] ?? null) ? $result['rows'] : [];
    $counts = is_array($result['counts'] ?? null) ? $result['counts'] : [];
    $bucketCounts = is_array($result['bucket_counts'] ?? null) ? $result['bucket_counts'] : [];
    $pagination = is_array($result['pagination'] ?? null) ? $result['pagination'] : [];
    $slaSummary = is_array($result['sla_summary'] ?? null) ? $result['sla_summary'] : (is_array($homeDashboard['sla_summary'] ?? null) ? $homeDashboard['sla_summary'] : []);
    // Los consultores salen de las mismas tareas que el resumen (con los filtros de la lista), para que cuadren.
    $overdueAdvisors = is_array($result['sla_summary'] ?? null)
      ? (is_array($result['overdue_advisors'] ?? null) ? $result['overdue_advisors'] : [])
      : (is_array($homeDashboard['overdue_advisors'] ?? null) ? $homeDashboard['overdue_advisors'] : []);

    $bucketTotal = (int) ($result['bucket_total'] ?? array_sum(array_intersect_key($counts, array_flip($bucketDef['statuses']))));
    $visibleTotal = isset($pagination['total']) ? (int) $pagination['total'] : $bucketTotal;

    $titles = [
      'abiertos' => 'Tareas Comerciales Abiertas',
      'mis_tickets' => 'Mis Tareas Asignadas',
      'postergados' => 'Tareas Comerciales Postergadas',
      'cerrados' => 'Histórico de Tareas Cerradas',
      'todas' => 'Todas las Tareas Comerciales',
    ];
    $pageTitle = $titles[$bucket] ?? $bucketDef['label'];

    ob_start();
?>
    <div class="flex flex-col w-full">
      <!-- Sub-header Operativo -->
      <section class="w-full px-margin py-space-md">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-space-md bg-surface-container-lowest p-space-lg rounded-2xl shadow-sm">
          <div class="space-y-space-xs">
            <div class="flex items-center gap-space-xs">
              <span class="inline-flex items-center justify-center w-2.5 h-2.5 rounded-full bg-primary-container"></span>
              <span class="font-label-sm text-label-sm uppercase tracking-wider text-secondary font-semibold"><?php echo esc_html($bucketDef['label']); ?></span>
              <span class="text-outline-variant">•</span>
              <span class="font-label-sm text-label-sm text-secondary flex items-center gap-1">
                <span class="material-symbols-outlined text-[15px]">calendar_today</span>
                <?php echo esc_html(self::currentDateFormatted()); ?>
              </span>
            </div>
            <h1 class="font-headline-lg text-headline-lg text-on-surface tracking-tight"><?php echo esc_html($pageTitle); ?></h1>
            <p class="font-body-md text-body-md text-on-surface-variant max-w-3xl">
              <?php echo esc_html($bucketDef['description']); ?>
            </p>
          </div>
          <div class="flex flex-wrap items-center gap-space-sm pt-space-xs lg:pt-0">
            <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canAct('tarea_exportar')): ?>
            <button type="button" class="flex items-center gap-space-xs bg-surface-container-low hover:bg-surface-container text-on-surface px-space-md py-2.5 rounded-xl font-label-md text-label-md transition-all shadow-sm cursor-pointer" id="btn-export-report">
              <span class="material-symbols-outlined text-[18px] text-secondary">download</span>
              <span>Exportar Vista</span>
            </button>
            <?php endif; ?>
            <?php if ($isMyTasks && !empty($slaSummary['atrasados'])): ?>
              <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'mis_tickets', 'sla_filter' => 'atrasado'])); ?>" data-commercial-filter-link class="flex items-center gap-space-xs bg-error-container hover:bg-error/20 text-on-error-container px-space-md py-2.5 rounded-xl font-label-md text-label-md transition-all shadow-sm cursor-pointer">
                <span class="material-symbols-outlined text-[18px]">warning</span>
                <span>Ver mis atrasadas (<?php echo esc_html((string) $slaSummary['atrasados']); ?>)</span>
              </a>
            <?php elseif (!empty($slaSummary['atrasados'])): ?>
              <button type="button" class="flex items-center gap-space-xs bg-error-container hover:bg-error/20 text-on-error-container px-space-md py-2.5 rounded-xl font-label-md text-label-md transition-all shadow-sm cursor-pointer" id="btn-open-drawer">
                <span class="material-symbols-outlined text-[18px]">warning</span>
                <span>Auditar Atrasados (<?php echo esc_html((string) $slaSummary['atrasados']); ?>)</span>
              </button>
            <?php endif; ?>
          </div>
        </div>
      </section>

      <?php if ($isMyTasks): ?>
        <!-- Sub-pestañas para Mis Tareas -->
        <section class="w-full px-margin pb-space-xs">
          <div class="bg-surface-container-lowest p-space-sm rounded-2xl shadow-sm flex items-center gap-2">
            <?php
              $subStages = [
                'abiertos' => ['label' => 'Abiertas', 'count' => (int) ($bucketCounts['abiertos'] ?? 0)],
                'postergados' => ['label' => 'Postergadas', 'count' => (int) ($bucketCounts['postergados'] ?? 0)],
                'cerrados' => ['label' => 'Cerradas', 'count' => (int) ($bucketCounts['cerrados'] ?? 0)],
                // Todas sus tareas, en cualquier estado; se filtran con el embudo y los filtros de abajo.
                'todas' => ['label' => 'Todas', 'count' => (int) ($bucketCounts['mis_tickets'] ?? 0)],
              ];
            ?>
            <?php foreach ($subStages as $subKey => $st): ?>
              <?php $isSubActive = ($effectiveBucket === ($subKey === 'todas' ? 'mis_tickets' : $subKey)); ?>
              <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'mis_tickets', 'mis_bucket' => $subKey])); ?>" data-commercial-filter-link class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $isSubActive ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
                <span><?php echo esc_html($st['label']); ?></span>
                <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $isSubActive ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo esc_html(number_format($st['count'])); ?></span>
              </a>
            <?php endforeach; ?>
          </div>
        </section>
      <?php endif; ?>

      <!-- Embudo de Estados -->
      <?php echo self::renderFunnelPills($bucket, $counts, $bucketTotal, $filters, $baseUrl, $effectiveBucket); ?>

      <!-- Filtros Operativos -->
      <?php echo self::renderFiltersSection($bucket, $filters, $ticketEmployees, $filterOptions, $baseUrl, $isMyTasks, $effectiveBucket, $policy); ?>

      <!-- Tabla de Tareas -->
      <?php echo self::renderTicketsTableSection($bucket, $rows, $pagination, $visibleTotal, $policy, $baseUrl, $filters, $effectiveBucket); ?>

      <!-- Drawer Auditoría -->
      <?php if (!empty($slaSummary) && !$isMyTasks): ?>
        <?php echo self::renderSideDrawer($slaSummary, $overdueAdvisors, $baseUrl, $filters, $policy instanceof CommercialAccessPolicy && $policy->canSeeAll($bucket)); ?>
      <?php endif; ?>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,mixed> $filters @param array<int,array<string,string>> $ticketEmployees @param array<string,mixed> $filterOptions */
  public static function renderPropertyUpdatesPage(array $filters, array $ticketEmployees, array $filterOptions, $policy): string
  {
    return self::renderOperationalControls($filters, $ticketEmployees, $filterOptions, $policy, 'updates');
  }

  /** @param array<string,mixed> $filters @param array<int,array<string,string>> $ticketEmployees @param array<string,mixed> $filterOptions */
  public static function renderSignsPage(array $filters, array $ticketEmployees, array $filterOptions, $policy): string
  {
    return self::renderOperationalControls($filters, $ticketEmployees, $filterOptions, $policy, 'signs');
  }

  /** @param array<string,mixed> $filters @param array<int,array<string,string>> $ticketEmployees @param array<string,mixed> $filterOptions */
  private static function renderOperationalControls(array $filters, array $ticketEmployees, array $filterOptions, $policy, string $activePanel): string
  {
    $canSeeAll = $policy instanceof CommercialAccessPolicy && $policy->seesTeam($activePanel === 'updates' ? 'actualizaciones' : 'avisos', $filters);
    $isPortfolio = (string) ($filters['portafolio'] ?? '') === '1';
    $selectedEmployee = trim((string) ($filters['id_empleado'] ?? ''));
    $barrios = is_array($filterOptions['barrios'] ?? null) ? $filterOptions['barrios'] : [];
    $tipos = is_array($filterOptions['tipos_inmueble'] ?? null) ? $filterOptions['tipos_inmueble'] : [];
    $rutas = is_array($filterOptions['rutas_avisos'] ?? null) ? $filterOptions['rutas_avisos'] : [];
    $selectedCode = trim((string) ($filters['codigo'] ?? ''));
    $selectedBusiness = trim((string) ($filters['gestion'] ?? ''));
    $selectedType = trim((string) ($filters['tipo'] ?? ''));
    $selectedNeighborhood = trim((string) ($filters['barrio'] ?? ''));
    $selectedRoute = trim((string) ($filters['ruta'] ?? ''));
    $selectedUpdateState = trim((string) ($filters['estado_actualizacion'] ?? ''));
    $selectedSignState = trim((string) ($filters['estado_aviso'] ?? ''));
    $isUpdates = ($activePanel === 'updates');
    $signMode = in_array($selectedSignState, ['Atrasado', 'A Tiempo'], true) ? 'new' : 'maintenance';
    $pageTitle = self::controlTitle($isUpdates ? 'actualizaciones' : 'avisos', $policy, $filters);
    $pageDescription = $isUpdates
      ? 'Control completo de inmuebles públicos que están al día, en alerta o vencidos por actualización.'
      : 'Control completo de avisos nuevos, retoques y rutas operativas por barrio o ruta.';
    if ($isPortfolio) {
      $pageDescription = $isUpdates
        ? 'Tus inmuebles con la actualización vencida o por vencer. Cambia el estado para ver también los que están al día.'
        : 'Los retoques y avisos que tienes pendientes. Cambia el estado para ver también los que están al día.';
    }

    ob_start();
?>
    <div class="flex flex-col w-full space-y-space-md py-space-md" data-commercial-home-controls>
      <section class="w-full px-margin">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-space-md bg-surface-container-lowest p-space-lg rounded-2xl shadow-sm">
          <div class="space-y-space-xs">
            <div class="flex items-center gap-space-xs">
              <span class="inline-flex items-center justify-center w-2.5 h-2.5 rounded-full bg-secondary"></span>
              <span class="font-label-sm text-label-sm uppercase tracking-wider text-secondary font-semibold">Módulo Operativo</span>
              <span class="text-outline-variant">•</span>
              <span class="font-label-sm text-label-sm text-secondary"><?php echo esc_html(self::currentDateFormatted()); ?></span>
            </div>
            <h1 class="font-headline-lg text-headline-lg text-on-surface tracking-tight"><?php echo esc_html($pageTitle); ?></h1>
            <p class="font-body-md text-body-md text-on-surface-variant max-w-3xl"><?php echo esc_html($pageDescription); ?></p>
          </div>
        </div>
      </section>

      <?php if ($isUpdates): ?>
        <section class="w-full px-margin active" id="commercial-property-updates-panel" data-commercial-home-control-panel="updates">
          <div class="bg-surface-container-lowest rounded-2xl shadow-sm p-space-lg space-y-space-md">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-space-sm pb-space-sm border-b border-surface-container">
              <div>
                <h3 class="font-headline-sm text-headline-sm text-on-surface">Panel para actualizar inmuebles</h3>
                <p class="font-body-sm text-body-sm text-on-surface-variant">Filtra inmuebles públicos por vigencia de actualización y abre la ficha técnica.</p>
              </div>
              <span class="px-3 py-1 rounded-full bg-surface-container font-label-md text-label-md text-secondary font-semibold" data-commercial-property-total>0 inmuebles</span>
            </div>

            <form class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-space-sm" data-commercial-property-control>
              <?php if ($isPortfolio): ?><input type="hidden" name="portafolio" value="1"><?php endif; ?>
              <div class="space-y-1">
                <label class="block font-label-sm text-label-sm text-secondary font-medium">Código</label>
                <input type="text" name="codigo" placeholder="Ej: 90480" value="<?php echo esc_attr($selectedCode); ?>" class="w-full px-3 py-2 bg-surface-container-low rounded-xl font-body-sm outline-none border border-transparent focus:border-outline-variant">
              </div>
              <div class="space-y-1">
                <label class="block font-label-sm text-label-sm text-secondary font-medium">Gestión</label>
                <select name="gestion" class="w-full px-3 py-2 bg-surface-container-low rounded-xl font-body-sm outline-none">
                  <option value="">Todas</option>
                  <option value="Arriendo"<?php selected($selectedBusiness, 'Arriendo'); ?>>Arriendo</option>
                  <option value="Venta"<?php selected($selectedBusiness, 'Venta'); ?>>Venta</option>
                </select>
              </div>
              <?php if ($canSeeAll): ?>
                <div class="space-y-1">
                  <label class="block font-label-sm text-label-sm text-secondary font-medium">Funcionario</label>
                  <select name="id_empleado" class="w-full px-3 py-2 bg-surface-container-low rounded-xl font-body-sm outline-none">
                    <option value="">Todos</option>
                    <?php foreach ($ticketEmployees as $emp): ?>
                      <option value="<?php echo esc_attr((string) ($emp['id'] ?? '')); ?>"<?php selected($selectedEmployee, (string) ($emp['id'] ?? '')); ?>><?php echo esc_html((string) ($emp['name'] ?? '')); ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              <?php endif; ?>
              <div class="space-y-1">
                <label class="block font-label-sm text-label-sm text-secondary font-medium">Estado</label>
                <select name="estado_actualizacion" class="w-full px-3 py-2 bg-surface-container-low rounded-xl font-body-sm outline-none">
                  <option value="">Todos</option>
                  <option value="Pendientes"<?php selected($selectedUpdateState, 'Pendientes'); ?>>Pendientes</option>
                  <option value="Vencido"<?php selected($selectedUpdateState, 'Vencido'); ?>>Vencidos</option>
                  <option value="Alerta"<?php selected($selectedUpdateState, 'Alerta'); ?>>Alerta</option>
                  <option value="OK"<?php selected($selectedUpdateState, 'OK'); ?>>Al día</option>
                </select>
              </div>
              <div class="flex items-end gap-2">
                <button type="submit" class="flex-1 bg-inverse-surface hover:bg-secondary text-on-secondary py-2 rounded-xl font-label-md font-semibold transition-colors cursor-pointer">Filtrar</button>
                <button type="button" data-commercial-control-clear class="px-space-md py-2 bg-surface-container hover:bg-surface-container-high text-on-surface rounded-xl font-label-md transition-colors cursor-pointer">Limpiar</button>
              </div>
            </form>

            <div class="font-label-sm text-label-sm text-secondary font-medium pt-1" data-commercial-property-stats>Al día: 0 · Alerta: 0 · Vencidos: 0</div>

            <div class="overflow-x-auto rounded-xl border border-surface-container">
              <table class="w-full text-left border-collapse">
                <thead>
                  <tr class="bg-surface-container text-secondary font-label-sm text-label-sm uppercase">
                    <th class="py-3 px-space-md">Código</th>
                    <?php if ($canSeeAll): ?><th class="py-3 px-space-md">Funcionario</th><?php endif; ?>
                    <th class="py-3 px-space-md">Gestión</th>
                    <th class="py-3 px-space-md">Estado</th>
                    <th class="py-3 px-space-md">Tiempo</th>
                    <th class="py-3 px-space-md text-right">Acciones</th>
                  </tr>
                </thead>
                <tbody data-commercial-property-rows class="divide-y divide-surface-container font-body-sm">
                  <tr><td colspan="<?php echo $canSeeAll ? '6' : '5'; ?>" class="py-8 text-center text-secondary">Cargando inmuebles…</td></tr>
                </tbody>
              </table>
            </div>
          </div>
        </section>
      <?php else: ?>
        <section class="w-full px-margin active" id="commercial-signs-panel" data-commercial-home-control-panel="signs">
          <div class="bg-surface-container-lowest rounded-2xl shadow-sm p-space-lg space-y-space-md">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-space-sm pb-space-sm border-b border-surface-container">
              <div>
                <h3 class="font-headline-sm text-headline-sm text-on-surface">Panel de avisos en fachada</h3>
                <p class="font-body-sm text-body-sm text-on-surface-variant">Controla retoques, avisos nuevos y rutas por barrio o ruta.</p>
              </div>
              <span class="px-3 py-1 rounded-full bg-surface-container font-label-md text-label-md text-secondary font-semibold" data-commercial-sign-total>0 avisos</span>
            </div>

            <div class="flex flex-wrap gap-2" role="tablist">
              <button class="px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $signMode === 'maintenance' ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>" type="button" data-commercial-sign-tab="maintenance">Retoque de avisos</button>
              <button class="px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $signMode === 'new' ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>" type="button" data-commercial-sign-tab="new">Avisos nuevos</button>
              <?php if ($canSeeAll): ?>
                <button class="px-space-md py-2 rounded-xl font-label-md text-label-md bg-surface-container hover:bg-surface-container-high text-on-surface transition-all cursor-pointer" type="button" data-commercial-sign-tab="routes_neighborhood">Rutas x barrio</button>
                <button class="px-space-md py-2 rounded-xl font-label-md text-label-md bg-surface-container hover:bg-surface-container-high text-on-surface transition-all cursor-pointer" type="button" data-commercial-sign-tab="routes_route">Rutas x ruta</button>
              <?php endif; ?>
            </div>

            <form class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-space-sm pt-2" data-commercial-sign-control data-mode="<?php echo esc_attr($signMode); ?>">
              <?php if ($isPortfolio): ?><input type="hidden" name="portafolio" value="1"><?php endif; ?>
              <div class="space-y-1">
                <label class="block font-label-sm text-label-sm text-secondary font-medium">Código</label>
                <input type="text" name="codigo" placeholder="Ej: 90480" value="<?php echo esc_attr($selectedCode); ?>" class="w-full px-3 py-2 bg-surface-container-low rounded-xl font-body-sm outline-none">
              </div>
              <div class="space-y-1">
                <label class="block font-label-sm text-label-sm text-secondary font-medium">Gestión</label>
                <select name="gestion" class="w-full px-3 py-2 bg-surface-container-low rounded-xl font-body-sm outline-none">
                  <option value="">Todas</option>
                  <option value="Arriendo"<?php selected($selectedBusiness, 'Arriendo'); ?>>Arriendo</option>
                  <option value="Venta"<?php selected($selectedBusiness, 'Venta'); ?>>Venta</option>
                </select>
              </div>
              <div class="space-y-1">
                <label class="block font-label-sm text-label-sm text-secondary font-medium">Barrio</label>
                <select name="barrio" class="w-full px-3 py-2 bg-surface-container-low rounded-xl font-body-sm outline-none">
                  <option value="">Todos</option>
                  <?php foreach ($barrios as $bar): ?><option value="<?php echo esc_attr($bar); ?>"<?php selected($selectedNeighborhood, $bar); ?>><?php echo esc_html($bar); ?></option><?php endforeach; ?>
                </select>
              </div>
              <div class="space-y-1">
                <label class="block font-label-sm text-label-sm text-secondary font-medium">Estado</label>
                <select name="estado_aviso" class="w-full px-3 py-2 bg-surface-container-low rounded-xl font-body-sm outline-none">
                  <option value="">Todos</option>
                  <option value="Pendientes"<?php selected($selectedSignState, 'Pendientes'); ?>>Pendientes</option>
                  <option value="Vencido"<?php selected($selectedSignState, 'Vencido'); ?>>Vencido</option>
                  <option value="Alerta"<?php selected($selectedSignState, 'Alerta'); ?>>Alerta</option>
                  <option value="OK"<?php selected($selectedSignState, 'OK'); ?>>Al día</option>
                  <option value="Atrasado"<?php selected($selectedSignState, 'Atrasado'); ?>>Nuevo atrasado</option>
                  <option value="A Tiempo"<?php selected($selectedSignState, 'A Tiempo'); ?>>Nuevo al día</option>
                </select>
              </div>
              <div class="sm:col-span-2 lg:col-span-4 flex items-center justify-end gap-2 pt-2">
                <button type="button" data-commercial-control-clear class="px-space-md py-2 bg-surface-container hover:bg-surface-container-high text-on-surface rounded-xl font-label-md transition-colors cursor-pointer">Limpiar</button>
                <button type="submit" class="bg-inverse-surface hover:bg-secondary text-on-secondary px-space-lg py-2 rounded-xl font-label-md font-semibold transition-colors cursor-pointer">Filtrar Avisos</button>
              </div>
            </form>

            <div class="overflow-x-auto rounded-xl border border-surface-container mt-space-md">
              <div data-commercial-sign-rows class="py-8 text-center text-secondary font-body-sm">Cargando avisos…</div>
            </div>
          </div>
        </section>
      <?php endif; ?>
    </div>

    <!-- Modals Ficha Inmueble y Detalle Aviso -->
    <div class="fixed inset-0 z-50 items-center justify-center p-4 bg-inverse-surface/60 backdrop-blur-sm commercial-modal" id="commercial-property-modal" aria-hidden="true" role="dialog" aria-modal="true">
      <div class="bg-surface-container-lowest rounded-2xl shadow-2xl w-full max-w-xl max-h-[85vh] overflow-hidden flex flex-col relative" role="document">
        <button type="button" class="absolute top-4 right-4 z-10 w-8 h-8 rounded-full bg-surface-container hover:bg-surface-container-high text-on-surface flex items-center justify-center cursor-pointer" data-commercial-close-property aria-label="Cerrar ficha">
          <span class="material-symbols-outlined text-[18px]">close</span>
        </button>
        <div class="p-space-lg overflow-y-auto" data-commercial-property-modal-content></div>
      </div>
    </div>

    <div class="fixed inset-0 z-50 items-center justify-center p-4 bg-inverse-surface/60 backdrop-blur-sm commercial-modal" id="commercial-sign-detail-modal" aria-hidden="true" role="dialog" aria-modal="true">
      <div class="bg-surface-container-lowest rounded-2xl shadow-2xl w-full max-w-xl max-h-[85vh] overflow-hidden flex flex-col relative" role="document">
        <button type="button" class="absolute top-4 right-4 z-10 w-8 h-8 rounded-full bg-surface-container hover:bg-surface-container-high text-on-surface flex items-center justify-center cursor-pointer" data-commercial-close-sign-detail aria-label="Cerrar detalle">
          <span class="material-symbols-outlined text-[18px]">close</span>
        </button>
        <div class="p-space-lg overflow-y-auto" data-commercial-sign-detail-content></div>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<int,array<string,mixed>> $rows */
  /**
   * Filas del control de Actualizaciones. Actualizar y Despublicar abren las ventanas internas del panel (las mismas de
   * Inmuebles), ya no los formularios de WordPress; cada botón sale solo con su permiso y el servidor lo valida igual.
   */
  public static function renderPropertyUpdateRows(array $rows, bool $showEmployee, bool $canUpdate = true, bool $canUnpublish = false): string
  {
    if ($rows === []) {
      return '<tr><td colspan="' . ($showEmployee ? '6' : '5') . '" class="py-8 text-center text-secondary">Sin inmuebles para este filtro.</td></tr>';
    }
    $html = '';
    foreach ($rows as $row) {
      $status = (string) ($row['estado'] ?? 'OK');
      $tone = self::controlTone($status);

      $badgeClass = 'bg-surface-container text-on-surface';
      if ($tone === 'danger') {
        $badgeClass = 'bg-error-container text-on-error-container';
      } elseif ($tone === 'warning') {
        $badgeClass = 'bg-tertiary-fixed text-on-tertiary-fixed';
      }

      $html .= '<tr class="hover:bg-surface-container-low transition-colors">';
      $html .= '<td class="py-3 px-space-md font-semibold text-on-surface">#' . esc_html((string) ($row['codigo'] ?? '')) . '</td>';
      if ($showEmployee) {
        $html .= '<td class="py-3 px-space-md text-on-surface">' . esc_html((string) ($row['funcionario'] ?? '')) . '</td>';
      }
      $html .= '<td class="py-3 px-space-md text-secondary">' . esc_html((string) ($row['gestion'] ?? '')) . '</td>';
      $html .= '<td class="py-3 px-space-md"><span class="inline-block px-2.5 py-0.5 rounded-full font-label-sm font-semibold ' . $badgeClass . '">' . esc_html($status) . '</span></td>';
      $html .= '<td class="py-3 px-space-md text-on-surface font-medium">' . esc_html((string) ($row['dias'] ?? 0)) . ' / ' . esc_html((string) ($row['max'] ?? 0)) . ' días</td>';
      $html .= '<td class="py-3 px-space-md text-right whitespace-nowrap"><div class="flex items-center justify-end gap-1.5">';
      $code = trim((string) ($row['codigo'] ?? ''));
      if ($canUpdate && $code !== '') {
        $html .= '<button type="button" class="px-2.5 py-1 bg-inverse-surface hover:bg-secondary text-on-secondary rounded-lg font-label-sm font-semibold transition-colors cursor-pointer" data-commercial-property-operation="actualizar" data-property-code="' . esc_attr($code) . '" data-scm-tip="Actualizar inmueble" data-scm-tip-detail="Pon al día el precio, las fotos y los datos del inmueble publicado.">Actualizar</button>';
      }
      if ($code !== '') {
        // La ficha completa del inmueble, la misma de Inmuebles y de las tareas (commercial_property_detail).
        $html .= '<button class="px-2.5 py-1 bg-surface-container hover:bg-surface-container-high text-on-surface rounded-lg font-label-sm font-semibold transition-colors cursor-pointer" type="button" data-commercial-property-detail="' . esc_attr($code) . '" data-property-origin="actualizaciones" data-scm-tip="Ficha del inmueble" data-scm-tip-detail="Abre la ficha completa del inmueble.">Ficha</button>';
      }
      if ($canUnpublish && $code !== '') {
        $html .= '<button type="button" class="px-2.5 py-1 bg-error text-on-error rounded-lg font-label-sm font-semibold transition-colors cursor-pointer" data-commercial-property-unpublish="' . esc_attr($code) . '" data-scm-tip="Despublicar" data-scm-tip-detail="Quita el inmueble del portal con su estado y motivo.">Despublicar</button>';
      }
      $html .= '</div></td></tr>';
    }
    return $html;
  }

  /** @param array<int,array<string,mixed>> $rows */
  public static function renderSignControlRows(array $rows, string $mode): string
  {
    if ($rows === []) {
      return '<div class="py-8 text-center text-secondary">Sin avisos para este filtro.</div>';
    }
    if (in_array($mode, ['routes_neighborhood', 'routes_route'], true)) {
      $groupKey = ($mode === 'routes_route' ? 'ruta' : 'barrio');
      $groups = [];
      foreach ($rows as $row) {
        $key = mb_strtoupper(trim((string) ($row[$groupKey] ?? '')), 'UTF-8') ?: ($mode === 'routes_route' ? 'SIN RUTA' : 'SIN BARRIO');
        $groups[$key][] = $row;
      }
      ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);
      $html = '<div class="space-y-4 p-space-md">';
      foreach ($groups as $group => $items) {
        $tableId = 'commercial-route-' . md5((string) $group);
        $html .= '<details class="bg-surface-container-low rounded-xl p-space-md border border-surface-container"><summary class="font-headline-sm text-headline-sm text-on-surface cursor-pointer flex items-center justify-between"><span>' . esc_html((string) $group) . ' <small class="text-secondary font-body-sm font-normal">(' . count($items) . ' avisos)</small></span><button type="button" class="px-3 py-1 bg-surface-container hover:bg-surface-container-high text-on-surface rounded-lg font-label-sm" data-commercial-copy-table="' . esc_attr($tableId) . '">Copiar tabla</button></summary>';
        $html .= '<div class="overflow-x-auto mt-space-md"><table id="' . esc_attr($tableId) . '" class="w-full text-left border-collapse text-body-sm"><thead><tr class="bg-surface-container text-secondary font-label-sm uppercase"><th class="py-2 px-3">' . ($mode === 'routes_route' ? 'Barrio' : 'Ruta') . '</th><th class="py-2 px-3">Dirección</th><th class="py-2 px-3">Punto ref.</th><th class="py-2 px-3">Cód.</th><th class="py-2 px-3">Funcionario</th><th class="py-2 px-3">Celular</th><th class="py-2 px-3">Tipo</th><th class="py-2 px-3">Maps</th></tr></thead><tbody class="divide-y divide-surface-container">';
        foreach ($items as $row) {
          $html .= self::renderSignRouteRow($row, $mode);
        }
        $html .= '</tbody></table></div></details>';
      }
      return $html . '</div>';
    }

    $headers = $mode === 'new'
      ? '<tr class="bg-surface-container text-secondary font-label-sm uppercase"><th class="py-3 px-space-md">Código</th><th class="py-3 px-space-md">Funcionario</th><th class="py-3 px-space-md">Barrio</th><th class="py-3 px-space-md">Captación</th><th class="py-3 px-space-md">Gestión</th><th class="py-3 px-space-md">Días / Max</th><th class="py-3 px-space-md">Estado</th><th class="py-3 px-space-md">Maps</th><th class="py-3 px-space-md text-right">Acción</th></tr>'
      : '<tr class="bg-surface-container text-secondary font-label-sm uppercase"><th class="py-3 px-space-md">Código</th><th class="py-3 px-space-md">Funcionario</th><th class="py-3 px-space-md">Barrio</th><th class="py-3 px-space-md">Gestión</th><th class="py-3 px-space-md">Estado</th><th class="py-3 px-space-md">Días</th><th class="py-3 px-space-md">Maps</th><th class="py-3 px-space-md text-right">Acción</th></tr>';

    $html = '<table class="w-full text-left border-collapse text-body-sm"><thead>' . $headers . '</thead><tbody class="divide-y divide-surface-container">';
    foreach ($rows as $row) {
      $status = (string) ($row['estado'] ?? 'OK');
      $tone = self::controlTone($status);
      $badgeClass = 'bg-surface-container text-on-surface';
      if ($tone === 'danger') {
        $badgeClass = 'bg-error-container text-on-error-container font-semibold';
      } elseif ($tone === 'warning') {
        $badgeClass = 'bg-tertiary-fixed text-on-tertiary-fixed font-semibold';
      }

      $maps = trim((string) ($row['maps_url'] ?? '')) !== '' ? '<a href="' . esc_url((string) $row['maps_url']) . '" target="_blank" rel="noopener" class="text-secondary hover:text-primary font-semibold">Ver mapa</a>' : '—';
      $detail = esc_attr((string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP));

      if ($mode === 'new') {
        $html .= '<tr class="hover:bg-surface-container-low transition-colors"><td class="py-3 px-space-md font-semibold text-on-surface">#' . esc_html((string) ($row['codigo'] ?? '')) . '</td><td class="py-3 px-space-md">' . esc_html((string) ($row['funcionario'] ?? '')) . '</td><td class="py-3 px-space-md">' . esc_html((string) ($row['barrio'] ?? '')) . '</td><td class="py-3 px-space-md">' . esc_html((string) ($row['fecha'] ?? '')) . '</td><td class="py-3 px-space-md">' . esc_html((string) ($row['gestion'] ?? '')) . '</td><td class="py-3 px-space-md font-medium">' . esc_html((string) ($row['dias'] ?? 0)) . ' / ' . esc_html((string) ($row['max'] ?? 0)) . ' días</td><td class="py-3 px-space-md"><span class="px-2 py-0.5 rounded-full font-label-sm ' . $badgeClass . '">' . esc_html($status) . '</span></td><td class="py-3 px-space-md">' . $maps . '</td><td class="py-3 px-space-md text-right"><button class="px-2.5 py-1 bg-surface-container hover:bg-surface-container-high text-on-surface rounded-lg font-label-sm font-semibold transition-colors cursor-pointer" type="button" data-commercial-sign-detail="' . $detail . '">Detalle</button></td></tr>';
      } else {
        $html .= '<tr class="hover:bg-surface-container-low transition-colors"><td class="py-3 px-space-md font-semibold text-on-surface">#' . esc_html((string) ($row['codigo'] ?? '')) . '</td><td class="py-3 px-space-md">' . esc_html((string) ($row['funcionario'] ?? '')) . '</td><td class="py-3 px-space-md">' . esc_html((string) ($row['barrio'] ?? '')) . '</td><td class="py-3 px-space-md">' . esc_html((string) ($row['gestion'] ?? '')) . '</td><td class="py-3 px-space-md"><span class="px-2 py-0.5 rounded-full font-label-sm ' . $badgeClass . '">' . esc_html($status) . '</span></td><td class="py-3 px-space-md font-medium">' . esc_html((string) ($row['dias'] ?? 0)) . ' / ' . esc_html((string) ($row['max'] ?? 0)) . '</td><td class="py-3 px-space-md">' . $maps . '</td><td class="py-3 px-space-md text-right"><button class="px-2.5 py-1 bg-surface-container hover:bg-surface-container-high text-on-surface rounded-lg font-label-sm font-semibold transition-colors cursor-pointer" type="button" data-commercial-sign-detail="' . $detail . '">Detalle</button></td></tr>';
      }
    }
    return $html . '</tbody></table>';
  }

  /** @param array<string,mixed> $row */
  private static function renderSignRouteRow(array $row, string $mode): string
  {
    $first = $mode === 'routes_route' ? (string) ($row['barrio'] ?? '') : (string) ($row['ruta'] ?? '');
    $maps = trim((string) ($row['maps_url'] ?? '')) !== '' ? '<a href="' . esc_url((string) $row['maps_url']) . '" target="_blank" rel="noopener" class="text-secondary hover:text-primary font-semibold">Mapa</a>' : '—';
    return '<tr class="hover:bg-surface-container-low transition-colors"><td class="py-2 px-3 font-medium">' . esc_html($first) . '</td><td class="py-2 px-3">' . esc_html((string) ($row['direccion'] ?? '')) . '</td><td class="py-2 px-3 text-secondary">' . esc_html((string) ($row['punto_referencia'] ?? '')) . '</td><td class="py-2 px-3 font-semibold">#' . esc_html((string) ($row['codigo'] ?? '')) . '</td><td class="py-2 px-3">' . esc_html((string) ($row['funcionario'] ?? '')) . '</td><td class="py-2 px-3 font-mono text-[11px]">' . esc_html((string) ($row['celular_funcionario'] ?? '')) . '</td><td class="py-2 px-3">' . esc_html((string) ($row['tipo'] ?? '')) . '</td><td class="py-2 px-3">' . $maps . '</td></tr>';
  }

  private static function controlTone(string $status): string
  {
    $normalized = mb_strtolower($status, 'UTF-8');
    if (str_contains($normalized, 'venc') || str_contains($normalized, 'atras')) {
      return 'danger';
    }
    if (str_contains($normalized, 'alert')) {
      return 'warning';
    }
    return 'success';
  }

  private static function timeAgo(int $timestamp): string
  {
    $diff = max(0, time() - $timestamp);
    if ($diff < 60) {
      return 'Hace un momento';
    }
    if ($diff < 3600) {
      $mins = (int) floor($diff / 60);
      return "Hace {$mins}m";
    }
    if ($diff < 86400) {
      $hours = (int) floor($diff / 3600);
      return "Hace {$hours}h";
    }
    $days = (int) floor($diff / 86400);
    if ($days < 7) {
      return "Hace {$days}d";
    }
    return date('d/m/Y', $timestamp);
  }

  /** Cada subpestaña de Reportes comerciales; los datos los carga commercial-reports.js según el permiso de cada endpoint. */
  public static function renderReportsPage(string $sub, CommercialAccessPolicy $policy, string $baseUrl = ''): string
  {
    $labels = CommercialAccessPolicy::SUBVIEWS['reportes_comerciales'];
    if (!isset(self::REPORT_MENU[$sub]) || !$policy->canSubview('reportes_comerciales', $sub)) {
      $allowed = array_values(array_intersect(array_keys(self::REPORT_MENU), $policy->allowedSubviews('reportes_comerciales')));
      $sub = $allowed[0] ?? '';
    }
    if ($sub === '') {
      return '';
    }
    [$icon, , $description] = self::REPORT_MENU[$sub];
    // Las demás subpestañas de su grupo (Reportes comerciales, Reportes de avisos, Informes) como pestañas tipo píldora.
    $group = self::reportGroupOf($sub);
    $siblings = self::allowedReportGroups($policy)[$group] ?? [];
    $tabs = '';
    if (count($siblings) > 1) {
      $tabs = '<nav class="flex flex-wrap gap-2" aria-label="' . esc_attr(self::REPORT_GROUPS[$group][0]) . '" data-report-group-tabs>';
      foreach ($siblings as $sibling) {
        $active = $sibling === $sub;
        $tabs .= '<a href="' . esc_url(self::url($baseUrl, ['tab' => $sibling])) . '" data-commercial-tab="reportes_comerciales"'
          . ($active ? ' aria-current="page"' : '')
          . ' class="inline-flex items-center gap-1.5 px-4 py-2 rounded-full text-sm font-semibold transition-colors '
          . ($active ? 'bg-inverse-surface text-on-secondary' : 'bg-surface-container text-on-surface hover:bg-surface-container-high') . '">'
          . '<span class="material-symbols-outlined text-[18px]" aria-hidden="true">' . esc_html(self::REPORT_MENU[$sibling][0]) . '</span>'
          . esc_html($labels[$sibling]) . '</a>';
      }
      $tabs .= '</nav>';
    }
    // Mismo diseño que las vistas de Inmuebles (renderPropertiesPage): encabezado en tarjeta, filtros y tabla en tarjetas.
    // Presupuesto y resultado lo dibuja commercial-budget-views.js (el mismo de Mis ejecuciones y presupuestos).
    $hook = $sub === 'presupuesto_resultado' ? 'data-commercial-budget-results' : 'data-commercial-reports';
    return '<section class="w-full px-margin py-6 space-y-6" ' . $hook . ' data-sub="' . esc_attr($sub) . '">'
      . '<div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs">'
      . '<div class="flex items-start gap-4"><div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">' . esc_html($icon) . '</span></div>'
      . '<div>' . ($group !== '' && count(self::REPORT_GROUPS[$group][3]) > 1 ? '<span class="block text-[11px] font-bold uppercase tracking-wide text-secondary">' . esc_html(self::REPORT_GROUPS[$group][0]) . '</span>' : '')
      . '<div class="flex items-center gap-2.5 flex-wrap"><h1 class="text-xl sm:text-2xl font-bold text-on-surface">' . esc_html($labels[$sub]) . '</h1>'
      . '<span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface" data-report-count hidden></span></div>'
      . '<p class="text-sm text-secondary mt-1 max-w-3xl">' . esc_html($description) . '</p></div></div>'
      // Consolidado: reporte manual para lo que no pasó por el calendario (permiso reportes_crear_manual).
      . ($sub === 'reportes_consolidado' && $policy->canAct('reportes_crear_manual')
        ? '<button type="button" data-report-manual class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl bg-primary text-white hover:bg-primary/90 text-sm font-semibold shadow-xs transition-all shrink-0 disabled:opacity-60"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">note_add</span>Crear reporte manual</button>'
        : '')
      . '</div>'
      . $tabs
      . '<div class="space-y-6" data-report-content>' . self::reportsLoading() . '</div></section>';
  }

  private static function reportsLoading(): string
  {
    return '<div class="bg-surface-container-lowest rounded-3xl p-12 text-center border border-surface-container shadow-xs text-xs text-secondary">'
      . '<span class="material-symbols-outlined text-[28px] text-primary animate-spin" aria-hidden="true">progress_activity</span><p class="mt-2">Cargando…</p></div>';
  }

  /**
   * @param array<string,mixed> $config
   * @param array<int,array<string,string>> $employees
   */
  public static function renderCalendarPage(array $config, array $employees, string $subtab = 'mine', $policy = null, string $baseUrl = ''): string
  {
    $employeeJson = json_encode($employees, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    $allowedCargos = is_array($config['calendar_allowed_cargos'] ?? null) ? $config['calendar_allowed_cargos'] : ['9', '10', '17'];
    $currentEmployeeId = trim((string) ($config['calendar_current_employee_id'] ?? ''));
    $canConfigure = !empty($config['calendar_can_configure']);
    $canFilterDueEmployee = !empty($config['calendar_due_employee_filter']);
    $dueTypes = is_array($config['calendar_due_types'] ?? null) ? $config['calendar_due_types'] : \SCM\Commercial\CommercialCalendarService::DUE_TYPES;
    $dueTypeIcons = [
      'tarea_atrasada' => ['assignment_late', 'text-error'],
      'tarea_por_vencer' => ['hourglass_top', 'text-warning'],
      'tarea_seguimiento' => ['support_agent', 'text-primary'],
      'actualizacion_inmueble' => ['update', 'text-tertiary'],
      'aviso_retoque' => ['format_paint', 'text-secondary'],
      'aviso_nuevo' => ['signpost', 'text-secondary'],
      'precaptacion_llamada' => ['call', 'text-warning'],
    ];

    $subtab = in_array($subtab, ['mine', 'team', 'due'], true) ? $subtab : 'mine';
    $mode = $subtab === 'mine' ? 'personal' : ($subtab === 'due' ? 'due' : 'team');
    $view = $subtab === 'due' ? 'pending' : 'month';

    if ($subtab === 'mine') {
      $title = 'Mi calendario';
      $kicker = 'Agenda personal';
      $description = 'Gestiona tus citas, visitas y recordatorios comerciales.';
      $showCreateActions = true;
      $showPendingAction = true;
      $showReportAction = true;
      $showEmployeeFilter = empty($currentEmployeeId);
    } elseif ($subtab === 'due') {
      $title = 'Vencimientos comerciales';
      $kicker = 'Seguimiento y plazos';
      $description = 'Monitorea plazos de tareas, seguimientos, actualizaciones de inmuebles, avisos y llamadas de precaptación.';
      $showCreateActions = false;
      $showPendingAction = false;
      $showReportAction = false;
      $showEmployeeFilter = true;
    } else {
      $title = 'Calendario del equipo';
      $kicker = 'Equipo comercial';
      $description = 'Consulta y programa citas y actividades de los consultores comerciales en tiempo real.';
      $showCreateActions = true;
      $showPendingAction = true;
      $showReportAction = true;
      $showEmployeeFilter = true;
    }

    ob_start();
?>
    <div class="scm-calendar-panel w-full max-w-[1680px] mx-auto px-4 sm:px-6 pt-5 pb-10 space-y-5 text-on-surface" data-scm-calendar-panel
      data-calendar-can-link-task="<?php echo !$policy instanceof CommercialAccessPolicy || $policy->canAct('tarea_agendar') ? '1' : '0'; ?>"
      data-calendar-mode="<?php echo esc_attr($mode); ?>"
      data-calendar-view="<?php echo esc_attr($view); ?>"
      data-calendar-lock-current="<?php echo $mode === 'personal' ? '1' : '0'; ?>"
      data-calendar-api-url="<?php echo esc_attr((string) ($config['calendar_api_url'] ?? '')); ?>"
      data-calendar-can-configure="<?php echo $canConfigure ? '1' : '0'; ?>"
      data-calendar-current-employee-id="<?php echo esc_attr($currentEmployeeId); ?>"
      data-calendar-allowed-cargos="<?php echo esc_attr(implode(',', $allowedCargos)); ?>"
      data-calendar-employees-json="<?php echo esc_attr($employeeJson ?: '[]'); ?>">

      <!-- Encabezado -->
      <header class="flex flex-wrap items-end justify-between gap-4">
        <div class="min-w-0">
          <p class="text-[13px] font-medium text-secondary">Calendario comercial</p>
          <h1 class="text-[26px] font-semibold tracking-tight text-on-surface leading-tight"><?php echo esc_html($title); ?></h1>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <?php if ($showPendingAction): ?>
            <button type="button" class="inline-flex items-center gap-2 h-9 px-3 rounded-lg border border-surface-container bg-white text-sm font-medium text-on-surface hover:bg-surface-container-low transition-colors cursor-pointer" data-scm-calendar-open-pending title="Eventos vencidos sin cerrar">
              <span>Sin cerrar</span>
              <em class="not-italic min-w-[20px] h-5 px-1.5 rounded-full bg-rose-50 text-rose-600 text-xs font-semibold inline-flex items-center justify-center" data-scm-calendar-pending-action-count>0</em>
            </button>
          <?php endif; ?>
          <?php if ($showReportAction): ?>
            <button type="button" class="inline-flex items-center h-9 px-3 rounded-lg border border-surface-container bg-white text-sm font-medium text-on-surface hover:bg-surface-container-low transition-colors cursor-pointer" data-scm-calendar-open-report>Informe del día</button>
          <?php endif; ?>
          <?php if ($showCreateActions): ?>
            <?php if ($mode === 'personal'): ?>
              <button type="button" class="inline-flex items-center h-9 px-3 rounded-lg border border-surface-container bg-white text-sm font-medium text-on-surface hover:bg-surface-container-low transition-colors cursor-pointer" data-scm-calendar-open-create data-calendar-mode="single" data-calendar-kind="reminder">Recordatorio</button>
            <?php endif; ?>
            <?php if ($mode !== 'personal' && !empty($config['calendar_can_assign_others'])): ?>
              <button type="button" class="inline-flex items-center h-9 px-3 rounded-lg border border-surface-container bg-white text-sm font-medium text-on-surface hover:bg-surface-container-low transition-colors cursor-pointer" data-scm-calendar-open-create data-calendar-mode="multiple" title="Un mismo evento para varios funcionarios">Para varios</button>
            <?php endif; ?>
            <button type="button" class="inline-flex items-center gap-1.5 h-9 pl-2.5 pr-3.5 rounded-lg bg-[#1E3C76] hover:bg-[#061D49] text-sm font-medium text-white shadow-sm transition-colors cursor-pointer" data-scm-calendar-open-create data-calendar-mode="single">
              <span class="material-symbols-outlined text-[18px]">add</span>
              <span>Nuevo evento</span>
            </button>
          <?php endif; ?>
        </div>
      </header>

      <!-- Vistas -->
      <nav class="flex items-center gap-6 border-b border-surface-container overflow-x-auto" aria-label="Vistas del calendario">
        <?php foreach (['mine' => 'Mi calendario', 'team' => 'Equipo', 'due' => 'Vencimientos'] as $tabKey => $tabLabel): ?>
          <?php if ($policy instanceof CommercialAccessPolicy && !$policy->canSubview('calendario', $tabKey)) continue; ?>
          <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'calendario', 'subtab' => $tabKey])); ?>"
             class="-mb-px py-2.5 text-sm font-medium whitespace-nowrap border-b-2 transition-colors <?php echo $subtab === $tabKey ? 'border-[#1E3C76] text-on-surface' : 'border-transparent text-secondary hover:text-on-surface hover:border-outline-variant/40'; ?>"
             data-commercial-tab="calendario" data-subtab="<?php echo esc_attr($tabKey); ?>"<?php echo $subtab === $tabKey ? ' aria-current="page"' : ''; ?>><?php echo esc_html($tabLabel); ?></a>
        <?php endforeach; ?>
      </nav>

      <div class="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_340px] gap-5 items-start">
        <!-- Calendario -->
        <section class="rounded-xl border border-surface-container bg-white min-w-0">
          <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 border-b border-surface-container">
            <div class="flex items-center gap-3 min-w-0">
              <button type="button" class="h-8 px-3 rounded-lg border border-surface-container text-sm font-medium text-on-surface hover:bg-surface-container-low cursor-pointer" data-scm-calendar-today-btn>Hoy</button>
              <div class="flex items-center">
                <button type="button" class="w-8 h-8 rounded-lg text-secondary hover:bg-surface-container hover:text-on-surface flex items-center justify-center cursor-pointer" data-scm-calendar-prev aria-label="Anterior"><span class="material-symbols-outlined text-[20px]">chevron_left</span></button>
                <button type="button" class="w-8 h-8 rounded-lg text-secondary hover:bg-surface-container hover:text-on-surface flex items-center justify-center cursor-pointer" data-scm-calendar-next aria-label="Siguiente"><span class="material-symbols-outlined text-[20px]">chevron_right</span></button>
              </div>
              <h2 class="text-lg font-semibold text-on-surface truncate first-letter:uppercase" data-scm-calendar-title>Calendario</h2>
              <span class="sr-only" data-scm-calendar-board-kicker>Vista mensual</span>
              <span class="w-4 h-4 rounded-full border-2 border-surface-container border-t-[#1E3C76] animate-spin opacity-0 [&.active]:opacity-100 transition-opacity" data-scm-calendar-spinner aria-hidden="true"></span>
            </div>
            <div class="flex items-center gap-4">
              <dl class="hidden md:flex items-center gap-4 text-[13px] text-secondary">
                <?php
                  $stats = $view === 'pending'
                    ? [['total', 'en total'], ['done', 'vencidos'], ['today', 'vencen hoy']]
                    : [['pending', 'pendientes'], ['done', 'realizados'], ['today', 'hoy']];
                ?>
                <?php foreach ($stats as [$statKey, $statLabel]): ?>
                  <div class="flex items-baseline gap-1"><dt class="sr-only"><?php echo esc_html($statLabel); ?></dt><dd class="font-semibold text-on-surface" data-scm-calendar-<?php echo esc_attr($statKey); ?>>0</dd><span><?php echo esc_html($statLabel); ?></span></div>
                <?php endforeach; ?>
                <?php if ($view !== 'pending'): ?><span class="hidden" data-scm-calendar-total>0</span><?php else: ?><span class="hidden" data-scm-calendar-pending>0</span><?php endif; ?>
              </dl>
              <div class="flex items-center p-0.5 rounded-lg bg-surface-container" aria-label="Modo de vista">
                <?php foreach (['month' => 'Mes', 'week' => 'Semana', 'day' => 'Día'] as $modeKey => $modeLabel): ?>
                  <button type="button" class="h-7 px-3 rounded-md text-[13px] font-medium transition-colors cursor-pointer <?php echo $modeKey === 'month' ? 'bg-white text-on-surface shadow-sm' : 'text-secondary hover:text-on-surface'; ?>" data-scm-calendar-view-mode="<?php echo esc_attr($modeKey); ?>" aria-pressed="<?php echo $modeKey === 'month' ? 'true' : 'false'; ?>"><?php echo esc_html($modeLabel); ?></button>
                <?php endforeach; ?>
              </div>
            </div>
          </div>

          <?php if ($view !== 'pending'): ?>
            <!-- Los filtros se aplican al cambiar -->
            <form class="flex flex-wrap items-center gap-2 px-4 py-2.5 border-b border-surface-container" data-scm-calendar-filters autocomplete="off" onsubmit="return false;">
              <?php if ($showEmployeeFilter): ?>
                <select name="id_empleado" data-scm-calendar-filter-employees aria-label="Funcionario" class="h-8 pl-2.5 pr-8 rounded-lg border border-surface-container bg-white text-[13px] text-on-surface outline-none focus:border-[#1E3C76] focus:ring-2 focus:ring-[#1E3C76]/10 max-w-[220px]">
                  <option value=""><?php echo $mode === 'personal' ? 'Mi calendario' : 'Todo el equipo'; ?></option>
                  <?php foreach ($employees as $emp): ?>
                    <?php
                      $empId = (string) ($emp['id_empleado'] ?? $emp['id'] ?? '');
                      $empName = trim((string) ($emp['nombre'] ?? $emp['display_name'] ?? ''));
                      if ($empId === '') continue;
                    ?>
                    <option value="<?php echo esc_attr($empId); ?>" <?php echo $empId === $currentEmployeeId && $mode === 'personal' ? 'selected' : ''; ?>><?php echo esc_html($empName ?: "Funcionario #$empId"); ?></option>
                  <?php endforeach; ?>
                </select>
              <?php else: ?>
                <input type="hidden" name="id_empleado" value="<?php echo esc_attr($currentEmployeeId); ?>">
              <?php endif; ?>
              <select name="id_categoria" data-scm-calendar-filter-categories aria-label="Categoría" class="h-8 pl-2.5 pr-8 rounded-lg border border-surface-container bg-white text-[13px] text-on-surface outline-none focus:border-[#1E3C76] focus:ring-2 focus:ring-[#1E3C76]/10 max-w-[200px]">
                <option value="">Todas las categorías</option>
              </select>
              <div class="flex flex-wrap items-center gap-1" data-scm-calendar-layer-filters aria-label="Qué mostrar">
                <?php if ($mode !== 'personal'): ?>
                  <?php foreach (['team' => 'Equipo', 'mine' => 'Solo yo'] as $scopeKey => $scopeLabel): ?>
                    <label class="relative cursor-pointer">
                      <input type="radio" name="calendar_scope" value="<?php echo esc_attr($scopeKey); ?>" class="peer sr-only" <?php echo $scopeKey === 'team' ? 'checked' : ''; ?>>
                      <span class="inline-flex items-center h-8 px-2.5 rounded-lg text-[13px] text-secondary hover:bg-surface-container-low peer-checked:bg-surface-container peer-checked:text-on-surface peer-checked:font-medium peer-focus-visible:ring-2 peer-focus-visible:ring-[#1E3C76]/30"><?php echo esc_html($scopeLabel); ?></span>
                    </label>
                  <?php endforeach; ?>
                  <span class="w-px h-5 bg-surface-container-high mx-1" aria-hidden="true"></span>
                <?php else: ?>
                  <input type="radio" name="calendar_scope" value="mine" checked class="hidden">
                <?php endif; ?>
                <?php foreach ([['item_type', 'evento', 'Eventos'], ['item_type', 'recordatorio', 'Recordatorios'], ['item_status', 'pending', 'Pendientes'], ['item_status', 'completed', 'Realizados']] as [$layerName, $layerValue, $layerLabel]): ?>
                  <label class="relative cursor-pointer">
                    <input type="checkbox" name="<?php echo esc_attr($layerName); ?>" value="<?php echo esc_attr($layerValue); ?>" checked class="peer sr-only">
                    <span class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg text-[13px] text-secondary/70 hover:bg-surface-container-low peer-checked:text-on-surface peer-focus-visible:ring-2 peer-focus-visible:ring-[#1E3C76]/30 [&>i]:border-outline-variant/40 peer-checked:[&>i]:bg-[#1E3C76] peer-checked:[&>i]:border-[#1E3C76]">
                      <i class="w-3.5 h-3.5 rounded border flex items-center justify-center" aria-hidden="true"><span class="material-symbols-outlined text-[12px] text-white">check</span></i><?php echo esc_html($layerLabel); ?>
                    </span>
                  </label>
                <?php endforeach; ?>
              </div>
              <button type="button" data-scm-calendar-clear class="ml-auto h-8 px-2.5 rounded-lg text-[13px] text-secondary hover:text-on-surface hover:bg-surface-container-low cursor-pointer">Limpiar filtros</button>
            </form>
          <?php else: ?>
            <!-- Tipos de vencimiento comercial -->
            <form class="flex flex-wrap items-center gap-1 px-4 py-2.5 border-b border-surface-container" data-scm-calendar-due-type-filter autocomplete="off" aria-label="Tipos de vencimiento">
              <?php if ($canFilterDueEmployee): ?>
                <select name="id_empleado" data-scm-calendar-due-employee aria-label="Funcionario" class="h-8 pl-2.5 pr-8 mr-1 rounded-lg border border-surface-container bg-white text-[13px] text-on-surface outline-none focus:border-[#1E3C76] focus:ring-2 focus:ring-[#1E3C76]/10 max-w-[220px]">
                  <option value="">Todo el equipo</option>
                  <?php foreach ($employees as $emp): ?>
                    <?php
                      $empId = (string) ($emp['id_empleado'] ?? $emp['id'] ?? '');
                      $empName = trim((string) ($emp['nombre'] ?? $emp['display_name'] ?? ''));
                      if ($empId === '') continue;
                    ?>
                    <option value="<?php echo esc_attr($empId); ?>"><?php echo esc_html($empName ?: "Funcionario #$empId"); ?></option>
                  <?php endforeach; ?>
                </select>
              <?php endif; ?>
              <?php foreach ($dueTypes as $dueKey => $dueType): ?>
                <label class="relative cursor-pointer">
                  <input type="checkbox" name="due_type" value="<?php echo esc_attr((string) $dueKey); ?>" checked class="peer sr-only">
                  <span class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg text-[13px] text-secondary/70 line-through decoration-secondary/40 hover:bg-surface-container-low peer-checked:no-underline peer-checked:text-on-surface peer-focus-visible:ring-2 peer-focus-visible:ring-[#1E3C76]/30">
                    <i class="w-2 h-2 rounded-full" style="background:<?php echo esc_attr((string) ($dueType['color'] ?? '#64748b')); ?>" aria-hidden="true"></i>
                    <?php echo esc_html((string) ($dueType['label'] ?? $dueKey)); ?>
                  </span>
                </label>
              <?php endforeach; ?>
            </form>
          <?php endif; ?>

          <div class="p-2 sm:p-3">
            <div class="grid grid-cols-7 text-[11px] font-medium uppercase tracking-wide text-secondary/70 pb-1.5" aria-hidden="true" data-scm-calendar-weekdays-header>
              <span class="px-2">Lun</span><span class="px-2">Mar</span><span class="px-2">Mié</span><span class="px-2">Jue</span><span class="px-2">Vie</span><span class="px-2">Sáb</span><span class="px-2">Dom</span>
            </div>
            <div class="scm-calendar-month-grid min-h-[420px]" data-scm-calendar-grid aria-live="polite">
              <div class="py-24 flex items-center justify-center"><span class="w-5 h-5 rounded-full border-2 border-surface-container border-t-[#1E3C76] animate-spin"></span></div>
            </div>
          </div>
        </section>

        <!-- Panel lateral -->
        <aside class="space-y-5 min-w-0">
          <?php if ($view === 'pending'): ?>
            <section class="rounded-xl border border-surface-container bg-white" data-scm-calendar-backlog-wrap hidden>
              <header class="px-4 pt-3.5 pb-2.5 border-b border-surface-container">
                <h3 class="text-sm font-semibold text-on-surface">Atrasados de meses anteriores</h3>
                <p class="text-xs text-secondary">Vencieron antes de este mes y siguen pendientes.</p>
              </header>
              <div class="divide-y divide-surface-container" data-scm-calendar-backlog></div>
            </section>
          <?php endif; ?>

          <section class="rounded-xl border border-surface-container bg-white">
            <header class="flex items-start justify-between gap-2 px-4 pt-3.5 pb-2.5 border-b border-surface-container">
              <div class="min-w-0">
                <h3 class="text-sm font-semibold text-on-surface" data-scm-calendar-day-title>Selecciona un día</h3>
                <p class="text-xs text-secondary" data-scm-calendar-day-subtitle></p>
              </div>
              <button type="button" class="w-7 h-7 -mr-1 rounded-md text-secondary/70 hover:text-on-surface hover:bg-surface-container flex items-center justify-center cursor-pointer" data-scm-calendar-refresh title="Actualizar" aria-label="Actualizar">
                <span class="material-symbols-outlined text-[18px]">refresh</span>
              </button>
            </header>
            <div class="p-2 overflow-y-auto max-h-[520px]" data-scm-calendar-events>
              <p class="py-10 text-center text-sm text-secondary/70">Selecciona un día del calendario.</p>
            </div>
            <?php if ($view !== 'pending' && $showCreateActions): ?>
              <div class="px-2 pb-2">
                <button type="button" class="w-full h-9 rounded-lg text-sm font-medium text-secondary hover:text-[#1E3C76] hover:bg-surface-container-low transition-colors cursor-pointer flex items-center justify-center gap-1" data-scm-calendar-open-create data-calendar-mode="single">
                  <span class="material-symbols-outlined text-[18px]">add</span>
                  <span>Agregar a este día</span>
                </button>
              </div>
            <?php endif; ?>
          </section>

          <section class="rounded-xl border border-surface-container bg-white">
            <header class="flex items-center justify-between px-4 pt-3.5 pb-2.5 border-b border-surface-container">
              <h3 class="text-sm font-semibold text-on-surface"><?php echo $view === 'pending' ? 'Próximos vencimientos' : 'Próximos'; ?></h3>
              <button type="button" class="text-xs font-medium text-[#1E3C76] hover:underline cursor-pointer" data-scm-calendar-upcoming-all>Ver todos</button>
            </header>
            <div class="p-2 overflow-y-auto max-h-[320px]" data-scm-calendar-upcoming>
              <p class="py-6 text-center text-xs text-secondary/70">Sin próximos eventos.</p>
            </div>
          </section>
        </aside>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /**
   * Render the dedicated Inmuebles module page.
   *
   * @param array<string,mixed> $result
   * @param array<string,mixed> $filters
   * @param array<string,mixed> $options
   * @param mixed $policy
   */
  /**
   * Características del inmueble en las vistas de Inmuebles, siempre visibles: precio, m², habitaciones, baños,
   * parqueaderos, estrato, antigüedad, amoblado, depósito, vigilancia, negociable y, solo con negocio Venta o
   * Arriendo/Venta, la permuta (PropertySearchFilters).
   * @param array<string,mixed> $filters
   * @param array<string,mixed> $options
   */
  public static function renderPropertyFeatureFilters(array $filters, array $options): string
  {
    $value = static fn(string $key): string => trim((string) ($filters[$key] ?? ''));
    $field = 'w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all';
    $label = static fn(string $text, string $control): string => '<label class="flex flex-col gap-1"><span class="text-[11px] font-semibold text-secondary">' . esc_html($text) . '</span>' . $control . '</label>';
    $number = static function (string $name, string $placeholder, bool $money) use ($value, $field): string {
      $current = $value($name);
      $shown = $current !== '' && $money ? number_format((float) $current, 0, ',', '.') : $current;
      return '<input type="text" name="' . esc_attr($name) . '" value="' . esc_attr($shown) . '" inputmode="numeric" autocomplete="off" placeholder="' . esc_attr($placeholder) . '" class="' . $field . '">';
    };
    $select = static function (string $name, array $choices, string $empty) use ($value, $field): string {
      $html = '<select name="' . esc_attr($name) . '" class="' . $field . '"><option value="">' . esc_html($empty) . '</option>';
      foreach ($choices as $key => $text) {
        $key = (string) $key;
        $html .= '<option value="' . esc_attr($key) . '"' . ($value($name) === $key ? ' selected' : '') . '>' . esc_html((string) $text) . '</option>';
      }
      return $html . '</select>';
    };
    $list = static function ($values): array {
      $values = is_array($values) ? array_values(array_map('strval', $values)) : [];
      return $values === [] ? [] : array_combine($values, $values);
    };
    $yesNo = ['Si' => 'Sí', 'No' => 'No'];
    $swap = PropertySearchFilters::allowsSwap($value('tipo_negocio'));
    $active = PropertySearchFilters::activeCount(PropertySearchFilters::withoutSwapUnless($swap, $filters));

    $html = '<div class="border-t border-surface-container pt-3" data-commercial-property-more-filters>'
      . '<p class="inline-flex items-center gap-1.5 text-xs font-semibold text-primary">'
      . '<span class="material-symbols-outlined text-[18px]">tune</span><span>Características del inmueble</span>'
      . ($active > 0 ? '<span class="px-2 py-0.5 rounded-full text-label-sm bg-primary/10 text-primary">' . $active . '</span>' : '') . '</p>'
      . '<div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 pt-3">'
      . $label('Precio desde', $number('precio_min', '$', true))
      . $label('Precio hasta', $number('precio_max', '$', true))
      . $label('Área desde (m²)', $number('area_min', 'm²', false))
      . $label('Área hasta (m²)', $number('area_max', 'm²', false))
      . $label('Habitaciones', $select('habitaciones', PropertySearchFilters::MIN_OPTIONS, 'Cualquiera'))
      . $label('Baños', $select('banos', PropertySearchFilters::MIN_OPTIONS, 'Cualquiera'))
      . $label('Parqueaderos', $select('parqueaderos', PropertySearchFilters::MIN_OPTIONS, 'Cualquiera'))
      . $label('Estrato', $select('estrato', $list($options['estratos'] ?? []), 'Todos'))
      . $label('Antigüedad', $select('edad_max', PropertySearchFilters::AGE_OPTIONS, 'Cualquiera'))
      . $label('Amoblado', $select('amoblado', $yesNo, 'Todos'))
      . ($swap ? $label('Acepta permuta', $select('acepta_permuta', $yesNo, 'Todos'))
        . $label('Qué recibe en permuta', $select('tipo_permuta', $list($options['tipos_permuta'] ?? []), 'Cualquiera')) : '')
      . $label('Depósito', $select('deposito', $yesNo, 'Todos'))
      . $label('Vigilancia', $select('vigilancia', $yesNo, 'Todos'))
      . $label('Negociable', $select('negociable', $yesNo, 'Todos'))
      . $label('Turístico (con RNT)', $select('turistico', $yesNo, 'Todos'))
      . $label('Tipo de apartamento', $select('tipo_apartamento', PropertySearchFilters::APARTMENT_TYPES, 'Todos'))
      . $label('Piso desde', $number('piso_min', 'Piso', false))
      . $label('Piso hasta', $number('piso_max', 'Piso', false))
      . '</div><p class="pt-2 text-[11px] text-secondary">El precio se compara con el de arriendo o el de venta según el negocio elegido; sin negocio, con cualquiera de los dos.'
      . ($swap ? '' : ' Los filtros de permuta aparecen al elegir Venta o Arriendo/Venta.') . '</p></div>';
    return $html;
  }

  public static function renderPropertiesPage(
    array $result,
    array $filters,
    array $options,
    $policy,
    string $baseUrl
  ): string {
    $rows = is_array($result['rows'] ?? null) ? $result['rows'] : [];
    $total = (int) ($result['total'] ?? 0);
    $pagination = is_array($result['pagination'] ?? null) ? $result['pagination'] : [];
    $currentSubtab = trim((string) ($filters['property_subtab'] ?? 'publicos'));
    $validSubtabs = ['publicos', 'pendientes', 'negocio_desistido', 'adelantados', 'solicitudes_propietario', 'avisos_propietario', 'ventas_revisar', 'datos_tipo', 'calidad_captacion', 'precios_atipicos', 'no_publicos', 'todos', 'destacados', 'mis_solicitudes', 'mis_inmuebles'];
    if (!in_array($currentSubtab, $validSubtabs, true)) {
      $currentSubtab = 'publicos';
    }

    $canSeeAll = $policy instanceof CommercialAccessPolicy && $policy->canSeeAll('inmuebles');
    $view = self::propertyViews($canSeeAll)[$currentSubtab];
    // Públicos, pendientes y no públicos listan los inmuebles de todos a cualquier cargo: ahí todos filtran por funcionario.
    $canFilterEmployee = in_array($currentSubtab, ['publicos', 'pendientes', 'no_publicos'], true) || ($canSeeAll && $currentSubtab !== 'mis_inmuebles');
    $statusCounts = in_array($currentSubtab, ['mis_inmuebles', 'todos'], true) && is_array($result['status_counts'] ?? null) ? $result['status_counts'] : [];

    $selectedTipo = trim((string) ($filters['tipo_inmueble'] ?? ''));
    $selectedNegocio = trim((string) ($filters['tipo_negocio'] ?? ''));
    $selectedDestinacion = trim((string) ($filters['destinacion'] ?? ''));
    $selectedDestacado = trim((string) ($filters['destacado'] ?? ''));
    $selectedCiudad = trim((string) ($filters['ciudad'] ?? ''));
    $selectedBarrio = trim((string) ($filters['barrio'] ?? ''));
    $selectedEstado = trim((string) ($filters['estado'] ?? ''));
    $selectedFuncionario = trim((string) ($filters['id_funcionario'] ?? ''));
    $selectedOrden = trim((string) ($filters['orden'] ?? ''));
    $searchQuery = trim((string) ($filters['busqueda'] ?? ''));

    $tiposInmueble = is_array($options['tipos_inmueble'] ?? null) ? $options['tipos_inmueble'] : [];
    $tiposNegocio = is_array($options['tipos_negocio'] ?? null) ? $options['tipos_negocio'] : [];
    $destinaciones = is_array($options['destinaciones'] ?? null) ? $options['destinaciones'] : [];
    $ciudades = is_array($options['ciudades'] ?? null) ? $options['ciudades'] : [];
    $barrios = is_array($options['barrios'] ?? null) ? $options['barrios'] : [];
    $estadosNoPublicos = is_array($options['estados_no_publicos'] ?? null) ? $options['estados_no_publicos'] : [];
    $funcionarios = is_array($options['funcionarios'] ?? null) ? $options['funcionarios'] : [];
    $pendingRequests = is_array($options['pending_requests'] ?? null) ? $options['pending_requests'] : [];
    $allQuotas = is_array($options['all_quotas'] ?? null) ? $options['all_quotas'] : [];

    ob_start();
?>
    <section class="w-full px-margin py-6 space-y-6" id="commercial-properties-panel" data-commercial-properties-panel data-commercial-property-view="<?php echo esc_attr($currentSubtab); ?>">
      <!-- Encabezado de la vista -->
      <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs">
        <div class="flex items-start gap-4">
          <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0">
            <span class="material-symbols-outlined text-[28px]" aria-hidden="true"><?php echo esc_html($view['icon']); ?></span>
          </div>
          <div>
            <div class="flex items-center gap-2.5 flex-wrap">
              <h1 class="text-xl sm:text-2xl font-bold text-on-surface"><?php echo esc_html($view['label']); ?></h1>
              <?php if ($currentSubtab !== 'mis_solicitudes'): ?>
              <span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface">
                <?php echo esc_html(number_format($total)); ?> inmuebles
              </span>
              <?php endif; ?>
            </div>
            <p class="text-sm text-secondary mt-1 max-w-3xl"><?php echo esc_html($view['desc']); ?></p>
          </div>
        </div>

        <?php if ($currentSubtab === 'publicos'): ?>
        <a href="https://sucasainmobiliaria.com.co/inmuebles/" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold transition-all self-start lg:self-center shrink-0">
          <span class="material-symbols-outlined text-[17px]">open_in_new</span>
          <span>Ver Portal Web</span>
        </a>
        <?php endif; ?>
      </div>

      <?php $highlightSection = ['destacados' => \SCM\Views\Promotion\HighlightsAdminView::seesTeam($policy) ? 'activos' : 'destacados', 'mis_solicitudes' => 'mis_solicitudes'][$currentSubtab] ?? ($currentSubtab === 'mis_inmuebles' && $selectedDestacado === 'destacados' ? 'mis_destacados' : ''); ?>
      <?php if ($highlightSection !== ''): ?>
        <!-- Todo lo de destacados, a un clic -->
        <?php echo \SCM\Views\Promotion\HighlightsAdminView::sections($highlightSection, $baseUrl, $policy, is_array($options['highlight_counts'] ?? null) ? $options['highlight_counts'] : []); ?>
      <?php endif; ?>
      <?php if ($statusCounts !== []): ?>
        <!-- Mis inmuebles / Todos los inmuebles por estado -->
        <nav class="bg-surface-container-lowest p-space-sm rounded-2xl shadow-sm flex flex-wrap items-center gap-2" aria-label="<?php echo esc_attr($view['label']); ?> por estado" data-commercial-property-states>
          <?php foreach (['' => array_sum($statusCounts)] + array_diff_key($statusCounts, ['' => 0]) as $statusKey => $statusTotal): ?>
            <?php $statusKey = (string) $statusKey; $isStatusActive = $selectedEstado === $statusKey && $selectedDestacado !== 'destacados'; ?>
            <a href="<?php echo esc_url(self::url($baseUrl, array_merge($filters, ['tab' => 'inmuebles', 'property_subtab' => $currentSubtab, 'estado' => $statusKey, 'destacado' => $selectedDestacado === 'destacados' ? '' : $selectedDestacado, 'page' => 1]))); ?>" data-commercial-filter-link <?php echo $isStatusActive ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $isStatusActive ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
              <span><?php echo esc_html($statusKey === '' ? 'Todos' : ($statusKey === 'Publico' ? 'Público' : $statusKey)); ?></span>
              <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $isStatusActive ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo esc_html(number_format((int) $statusTotal)); ?></span>
            </a>
          <?php endforeach; ?>
          <?php $isFeaturedActive = $selectedDestacado === 'destacados' && $selectedEstado === ''; $featuredTotal = (int) ($result['featured_count'] ?? 0); ?>
          <!-- Destacados: los que tienen algún destacado activo en los portales (o Premium), en cualquier estado -->
          <a href="<?php echo esc_url(self::url($baseUrl, array_merge($filters, ['tab' => 'inmuebles', 'property_subtab' => $currentSubtab, 'estado' => '', 'destacado' => 'destacados', 'page' => 1]))); ?>" data-commercial-filter-link data-commercial-property-featured <?php echo $isFeaturedActive ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $isFeaturedActive ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
            <span class="material-symbols-outlined text-[16px]" aria-hidden="true">star</span>
            <span>Destacados</span>
            <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $isFeaturedActive ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo esc_html(number_format($featuredTotal)); ?></span>
          </a>
          <?php $atypicalState = CommercialPropertiesRepository::ATYPICAL_STATE; $isAtypicalActive = $selectedEstado === $atypicalState && $selectedDestacado !== 'destacados'; $atypicalTotal = (int) ($result['atypical_count'] ?? 0); ?>
          <?php if ($atypicalTotal > 0 || $isAtypicalActive): ?>
          <!-- Precio atípico: borradores que no se publicaron por su precio por m² y siguen en revisión o enviados a actualizar -->
          <a href="<?php echo esc_url(self::url($baseUrl, array_merge($filters, ['tab' => 'inmuebles', 'property_subtab' => $currentSubtab, 'estado' => $atypicalState, 'destacado' => $selectedDestacado === 'destacados' ? '' : $selectedDestacado, 'page' => 1]))); ?>" data-commercial-filter-link data-commercial-property-atypical <?php echo $isAtypicalActive ? 'aria-current="true"' : ''; ?> data-scm-tip="Precio atípico" data-scm-tip-detail="Borradores que no se publicaron porque su precio por m² se sale del rango: en revisión de gerencia o enviados a actualizar." class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $isAtypicalActive ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
            <span class="material-symbols-outlined text-[16px]" aria-hidden="true">price_change</span>
            <span><?php echo esc_html($atypicalState); ?></span>
            <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $isAtypicalActive ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo esc_html(number_format($atypicalTotal)); ?></span>
          </a>
          <?php endif; ?>
        </nav>
      <?php endif; ?>

      <?php if ($currentSubtab === 'mis_solicitudes'): ?>
        <?php echo self::renderUserHighlightRequests($options, $baseUrl, $policy, $filters); ?>
      <?php elseif ($currentSubtab === 'precios_atipicos'): ?>
        <?php echo CommercialPriceReviewView::render(is_array($options['price_reviews'] ?? null) ? $options['price_reviews'] : ['rows' => [], 'counts' => [], 'estado' => 'pendiente', 'selected' => 0], $filters, $policy instanceof CommercialAccessPolicy ? $policy : null, $baseUrl); ?>
      <?php elseif ($currentSubtab === 'avisos_propietario'): ?>
        <?php echo CommercialOwnerNoticesView::render(is_array($options['owner_notices'] ?? null) ? $options['owner_notices'] : ['rows' => [], 'counts' => array_fill_keys(array_keys(\SCM\Commercial\OwnerNotices\OwnerNotices::GROUPS), 0), 'grupo' => 'respondieron', 'trial' => ''], $filters, $policy instanceof CommercialAccessPolicy ? $policy : null, $baseUrl, $canSeeAll ? $funcionarios : []); ?>
      <?php elseif ($currentSubtab === 'ventas_revisar'): ?>
        <?php echo CommercialSaleReviewsView::render(is_array($options['sale_reviews'] ?? null) ? $options['sale_reviews'] : ['rows' => [], 'counts' => array_fill_keys(array_keys(\SCM\Commercial\Sales\SaleReviews::GROUPS), 0), 'grupo' => 'por_revisar'], $filters, $policy instanceof CommercialAccessPolicy ? $policy : null, $baseUrl, $canSeeAll ? $funcionarios : [], (array) ($options['sale_agencies'] ?? [])); ?>
      <?php elseif ($currentSubtab === 'calidad_captacion'): ?>
        <?php echo CaptationQualityView::render(is_array($options['captation_quality'] ?? null) ? $options['captation_quality'] : ['rows' => [], 'total' => 0, 'counts' => array_fill_keys(array_keys(\SCM\Commercial\Quality\CaptationQuality::GROUPS), 0), 'grupo' => 'captacion', 'meses' => []], $filters, $baseUrl, $canSeeAll ? $funcionarios : [], $policy instanceof CommercialAccessPolicy ? CaptationQualityView::areas($policy) : []); ?>
      <?php elseif ($currentSubtab === 'datos_tipo'): ?>
        <?php echo CommercialPropertyDataView::render(is_array($options['property_data'] ?? null) ? $options['property_data'] : ['rows' => [], 'total' => 0, 'counts' => array_fill_keys(array_keys(\SCM\Commercial\PropertyData\PropertyTypeData::GROUPS), 0), 'grupo' => 'terreno', 'campos' => []], $filters, $baseUrl, $canSeeAll ? $funcionarios : []); ?>
      <?php elseif ($currentSubtab === 'solicitudes_propietario'): ?>
        <?php echo CommercialOwnerRequestsView::render(is_array($options['owner_requests'] ?? null) ? $options['owner_requests'] : ['rows' => [], 'counts' => ['pendientes' => 0, 'atendidas' => 0], 'estado' => 'pendientes'], $filters, $policy instanceof CommercialAccessPolicy ? $policy : null, $baseUrl); ?>
      <?php else: ?>
        <!-- Filtros Avanzados para Inmuebles -->
        <form method="GET" action="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles'])); ?>" data-commercial-properties-filter-form class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs space-y-4">
          <input type="hidden" name="tab" value="inmuebles">
          <input type="hidden" name="property_subtab" value="<?php echo esc_attr($currentSubtab); ?>" data-commercial-property-subtab-input>
          <input type="hidden" name="page" value="1" data-commercial-property-page-input>
          <?php if (in_array($currentSubtab, ['mis_inmuebles', 'todos'], true) && $selectedEstado !== ''): ?><input type="hidden" name="estado" value="<?php echo esc_attr($selectedEstado); ?>"><?php endif; ?>

          <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-8 gap-3">
            <!-- Búsqueda libre -->
            <div class="sm:col-span-2 relative">
              <span class="material-symbols-outlined absolute left-3 top-2.5 text-[18px] text-secondary">search</span>
              <input type="search" name="busqueda" value="<?php echo esc_attr($searchQuery); ?>" placeholder="Buscar por código, dirección, barrio, propietario..." class="w-full pl-9 pr-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary transition-all">
            </div>

            <!-- Tipo de Inmueble -->
            <div>
              <select name="tipo_inmueble" class="w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all">
                <option value="">Todos los tipos</option>
                <?php foreach ($tiposInmueble as $ti): ?>
                  <option value="<?php echo esc_attr($ti); ?>" <?php echo $selectedTipo === $ti ? 'selected' : ''; ?>>
                    <?php echo esc_html($ti); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- Tipo de Negocio -->
            <div>
              <select name="tipo_negocio" class="w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all">
                <option value="">Todos los negocios</option>
                <?php foreach ($tiposNegocio as $tn): ?>
                  <option value="<?php echo esc_attr($tn); ?>" <?php echo $selectedNegocio === $tn ? 'selected' : ''; ?>>
                    <?php echo esc_html($tn); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- Destinación -->
            <div>
              <select name="destinacion" class="w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all">
                <option value="">Todas las destinaciones</option>
                <?php foreach ($destinaciones as $dest): ?>
                  <option value="<?php echo esc_attr($dest); ?>" <?php echo $selectedDestinacion === $dest ? 'selected' : ''; ?>>
                    <?php echo esc_html($dest); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- Filtro Destacado / Promoción -->
            <div>
              <select name="destacado" aria-label="Filtrar por destacado" class="w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all">
                <option value=""><?php echo $currentSubtab === 'destacados' ? 'Destacado en: todos los portales' : 'Destacado: todos'; ?></option>
                <?php if ($currentSubtab !== 'destacados'): ?>
                <option value="destacados" <?php echo $selectedDestacado === 'destacados' ? 'selected' : ''; ?>>Destacados (cualquier portal)</option>
                <?php endif; ?>
                <option value="solicitud_pendiente" <?php echo $selectedDestacado === 'solicitud_pendiente' ? 'selected' : ''; ?>>Con solicitud pendiente</option>
                <?php if ($currentSubtab !== 'destacados'): ?>
                <option value="no_destacados" <?php echo $selectedDestacado === 'no_destacados' ? 'selected' : ''; ?>>No destacados</option>
                <?php endif; ?>
                <option value="premium" <?php echo $selectedDestacado === 'premium' ? 'selected' : ''; ?>>Solo Promoción Premium</option>
                <optgroup label="Por portal">
                  <option value="portal_mercado_libre" <?php echo $selectedDestacado === 'portal_mercado_libre' ? 'selected' : ''; ?>>Mercado Libre</option>
                  <option value="portal_ciencuadras" <?php echo $selectedDestacado === 'portal_ciencuadras' ? 'selected' : ''; ?>>Ciencuadras (todos)</option>
                  <option value="portal_finca_raiz" <?php echo $selectedDestacado === 'portal_finca_raiz' ? 'selected' : ''; ?>>Finca Raíz (todos)</option>
                  <option value="portal_proppit" <?php echo $selectedDestacado === 'portal_proppit' ? 'selected' : ''; ?>>Proppit</option>
                </optgroup>
                <optgroup label="Por producto">
                  <?php foreach (CommercialPropertiesRepository::PORTALS as $portalKey => $portalInfo): ?>
                    <option value="<?php echo esc_attr('producto_' . $portalKey); ?>" <?php echo $selectedDestacado === 'producto_' . $portalKey ? 'selected' : ''; ?>><?php echo esc_html($portalInfo['label']); ?></option>
                  <?php endforeach; ?>
                </optgroup>
              </select>
            </div>

            <!-- Video de YouTube: con o sin enlace guardado -->
            <div>
              <select name="video" aria-label="Filtrar por video de YouTube" class="w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all">
                <option value="">Video: todos</option>
                <option value="sin_video" <?php echo ($filters['video'] ?? '') === 'sin_video' ? 'selected' : ''; ?>>Sin video de YouTube</option>
                <option value="con_video" <?php echo ($filters['video'] ?? '') === 'con_video' ? 'selected' : ''; ?>>Con video de YouTube</option>
              </select>
            </div>

            <!-- Actualización: solo donde hay inmuebles públicos, que son los que tienen plazo -->
            <?php if (in_array($currentSubtab, CommercialPropertiesRepository::UPDATE_VIEWS, true)): ?>
            <div>
              <select name="actualizacion" aria-label="Filtrar por actualización" class="w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all">
                <option value="">Actualización: todos</option>
                <?php foreach (\SCM\Commercial\PropertyUpdateState::FILTERS as $updateKey => $updateLabel): ?>
                  <option value="<?php echo esc_attr($updateKey); ?>" <?php echo ($filters['actualizacion'] ?? '') === $updateKey ? 'selected' : ''; ?>><?php echo esc_html($updateLabel); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php endif; ?>

            <!-- Ciudad -->
            <div>
              <select name="ciudad" class="w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all">
                <option value="">Todas las ciudades</option>
                <?php foreach ($ciudades as $c): ?>
                  <option value="<?php echo esc_attr($c); ?>" <?php echo $selectedCiudad === $c ? 'selected' : ''; ?>>
                    <?php echo esc_html($c); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- Barrio -->
            <div>
              <select name="barrio" class="w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all">
                <option value="">Todos los barrios</option>
                <?php foreach ($barrios as $b): ?>
                  <option value="<?php echo esc_attr($b); ?>" <?php echo $selectedBarrio === $b ? 'selected' : ''; ?>>
                    <?php echo esc_html($b); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- Estado Específico (particularmente en No públicos) -->
            <?php if ($currentSubtab === 'no_publicos'): ?>
              <div>
                <select name="estado" class="w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all">
                  <option value="">Todos los estados</option>
                  <?php foreach ($estadosNoPublicos as $enp): ?>
                    <option value="<?php echo esc_attr($enp); ?>" <?php echo $selectedEstado === $enp ? 'selected' : ''; ?>>
                      <?php echo esc_html($enp); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            <?php endif; ?>

            <!-- Funcionario Asignado: en las vistas que listan inmuebles de todos; en las que son solo de la persona no sale -->
            <?php if ($canFilterEmployee): ?>
              <div>
                <select name="id_funcionario" class="w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all">
                  <option value="">Todos los funcionarios</option>
                  <?php foreach ($funcionarios as $func): ?>
                    <option value="<?php echo esc_attr($func['id']); ?>" <?php echo $selectedFuncionario === $func['id'] ? 'selected' : ''; ?>>
                      <?php echo esc_html($func['name']); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            <?php endif; ?>

            <!-- Ordenar por: sin elegir, destacados primero -->
            <div>
              <select name="orden" aria-label="Ordenar por" class="w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all">
                <?php foreach (\SCM\Commercial\CommercialPropertiesRepository::SORTS as $sortKey => $sortLabel): ?>
                  <option value="<?php echo esc_attr($sortKey); ?>" <?php echo $selectedOrden === $sortKey ? 'selected' : ''; ?>>
                    <?php echo esc_html('Ordenar: ' . $sortLabel); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- Botones de Acción de Filtro -->
            <div class="flex items-center gap-2">
              <button type="submit" class="flex-1 inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer">
                <span class="material-symbols-outlined text-[16px]">filter_list</span>
                <span>Filtrar</span>
              </button>
              <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => $currentSubtab])); ?>" data-commercial-tab="inmuebles" class="px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary text-xs font-semibold transition-all cursor-pointer border border-outline-variant/30" title="Limpiar filtros">
                <span class="material-symbols-outlined text-[16px]">restart_alt</span>
              </a>
            </div>
          </div>

          <?php echo self::renderPropertyFeatureFilters($filters, $options); ?>
        </form>

        <!-- Resumen de Resultados y Grid -->
        <div class="space-y-4">
          <div class="flex items-center justify-between text-xs text-secondary font-medium px-1">
            <span>Mostrando <strong><?php echo esc_html((string) count($rows)); ?></strong> de <strong><?php echo esc_html(number_format($total)); ?></strong> inmuebles</span>
          </div>

          <?php if ($rows === []): ?>
            <div class="bg-surface-container-lowest rounded-3xl p-12 text-center border border-surface-container shadow-xs space-y-3">
              <div class="w-16 h-16 rounded-2xl bg-surface-container text-secondary flex items-center justify-center mx-auto">
                <span class="material-symbols-outlined text-[32px]">home_work</span>
              </div>
              <h3 class="text-base font-bold text-on-surface">No se encontraron inmuebles</h3>
              <p class="text-xs text-secondary max-w-md mx-auto">
                No hay inmuebles que coincidan con los filtros aplicados en esta sección. Prueba limpiando o cambiando los criterios de búsqueda.
              </p>
              <div class="pt-2">
                <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => $currentSubtab])); ?>" data-commercial-tab="inmuebles" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white text-xs font-semibold hover:bg-primary/90 transition-all cursor-pointer">
                  <span class="material-symbols-outlined text-[16px]">refresh</span>
                  <span>Restablecer filtros</span>
                </a>
              </div>
            </div>
          <?php else: ?>
            <!-- Grid Responsivo de Tarjetas de Inmuebles -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-5" data-commercial-properties-grid>
              <?php echo self::renderPropertyCards($rows, $policy, $currentSubtab); ?>
            </div>

            <!-- Paginación -->
            <?php echo self::renderPropertyPagination($filters, $pagination, $baseUrl); ?>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </section>
<?php
    return (string) ob_get_clean();
  }

  /**
   * Las vistas de Inmuebles (CommercialAccessPolicy::SUBVIEWS['inmuebles']): cada una con su título y descripción.
   * @return array<string,array{label:string,icon:string,desc:string}>
   */
  private static function propertyViews(bool $canSeeAll): array
  {
    return [
      'publicos' => ['label' => 'Inmuebles públicos', 'icon' => 'public', 'desc' => 'Los inmuebles activos en el portal web.'],
      'pendientes' => ['label' => 'Pendientes por publicar', 'icon' => 'pending_actions', 'desc' => 'Inmuebles en borrador o en revisión, antes de salir al portal.'],
      'negocio_desistido' => ['label' => $canSeeAll ? 'Negocio desistido' : 'Mis inmuebles con negocio desistido', 'icon' => 'undo', 'desc' => 'Inmuebles que volvieron a borrador porque se desistió el negocio de su estudio. Revísalos y publícalos de nuevo.'],
      'adelantados' => ['label' => $canSeeAll ? 'Códigos adelantados' : 'Mis códigos adelantados', 'icon' => 'pin', 'desc' => 'Códigos reservados antes de tener la información del inmueble. Continúa el ingreso, registra el aviso nuevo o elimina el código si la captación se desistió.'],
      'solicitudes_propietario' => ['label' => $canSeeAll ? 'Solicitudes del propietario' : 'Solicitudes de mis propietarios', 'icon' => 'contact_mail', 'desc' => 'Lo que piden los propietarios desde su menú: actualizar, cambiar el precio, publicar de nuevo o retirar el inmueble. Al hacer la acción, la solicitud queda atendida.'],
      'avisos_propietario' => ['label' => $canSeeAll ? 'Avisos a propietarios' : 'Avisos a mis propietarios', 'icon' => 'forward_to_inbox', 'desc' => 'Antes de que venza la actualización de un inmueble, su propietario recibe el informe de promoción y nos dice si sigue disponible. Aquí se aprueban los informes y ves qué respondieron, a quién hay que llamar y qué hay que volver a revisar.'],
      'ventas_revisar' => ['label' => $canSeeAll ? 'Ventas por revisar' : 'Mis ventas por revisar', 'icon' => 'real_estate_agent', 'desc' => 'Lo que quedó como Vendido: si la venta fue nuestra, de otros o falta confirmarla. Una venta queda confirmada como nuestra cuando está registrada y tiene su soporte.'],
      'datos_tipo' => ['label' => $canSeeAll ? 'Lotes y datos por completar' : 'Mis lotes y datos por completar', 'icon' => 'square_foot', 'desc' => 'Qué terreno corresponde al precio de cada lote y qué datos le faltan a cada inmueble según su tipo. Solo avisa: no frena publicar ni retira nada.'],
      'calidad_captacion' => ['label' => $canSeeAll ? 'Calidad de la captación' : 'Calidad de mis captaciones', 'icon' => 'fact_check', 'desc' => 'Con qué entró cada captación nueva: disponibilidad, precio, ficha, demanda y material. No frena publicar.'],
      'precios_atipicos' => ['label' => $canSeeAll ? 'Precios atípicos por m²' : 'Mis inmuebles con precio atípico', 'icon' => 'price_check', 'desc' => 'Inmuebles que no se publicaron porque su valor por m² se sale del rango del mercado. Revisa sus muestras y autoriza la publicación, envíalos a actualizar o cita al consultor/a.'],
      'no_publicos' => ['label' => 'Inmuebles no públicos', 'icon' => 'inventory_2', 'desc' => 'Inmuebles arrendados, vendidos o inactivos.'],
      'todos' => ['label' => 'Todos los inmuebles', 'icon' => 'apps', 'desc' => 'Todo el inventario en cualquier estado: elige un estado o usa los filtros para encontrar el inmueble.'],
      'destacados' => ['label' => $canSeeAll ? 'Inmuebles destacados' : 'Mis inmuebles destacados', 'icon' => 'star', 'desc' => $canSeeAll ? 'Inmuebles destacados y promocionados en los portales.' : 'Tus inmuebles destacados y promocionados en los portales.'],
      'mis_solicitudes' => ['label' => 'Mis solicitudes de destacado', 'icon' => 'assignment_turned_in', 'desc' => 'Tus cupos de destacados y las solicitudes que tú hiciste: las que esperan que las activen en el portal y las que ya quedaron destacadas.'],
      'mis_inmuebles' => ['label' => 'Mis inmuebles', 'icon' => 'person_pin', 'desc' => 'Todos los inmuebles asignados a tu gestión, en cualquier estado.'],
    ];
  }

  /**
   * Mis solicitudes de destacado: cupos de la persona por portal y sus solicitudes, filtradas por estado y portal.
   *
   * @param array<string,mixed> $options
   * @param array<string,mixed> $filters estado_solicitud (pendiente|destacado) y portal
   */
  public static function renderUserHighlightRequests(array $options, string $baseUrl, $policy = null, array $filters = []): string
  {
    $userQuotas = is_array($options['user_quotas'] ?? null) ? $options['user_quotas'] : [];
    $allRequests = is_array($options['user_requests'] ?? null) ? $options['user_requests'] : [];
    $selectedPortal = trim((string) ($filters['portal'] ?? ''));
    $selectedPortal = isset(CommercialPropertiesRepository::PORTALS[$selectedPortal]) ? $selectedPortal : '';
    $selectedState = in_array($filters['estado_solicitud'] ?? '', ['pendiente', 'destacado'], true) ? (string) $filters['estado_solicitud'] : '';
    $byPortal = array_values(array_filter($allRequests, static fn(array $r): bool => $selectedPortal === '' || ($r['portal'] ?? '') === $selectedPortal));
    $pendingCount = count(array_filter($byPortal, static fn(array $r): bool => ($r['estado'] ?? '') === 'pendiente'));
    $completedCount = count(array_filter($byPortal, static fn(array $r): bool => ($r['estado'] ?? '') === 'destacado'));
    $totalRequests = count($byPortal);
    $userRequests = array_values(array_filter($byPortal, static fn(array $r): bool => $selectedState === '' || ($r['estado'] ?? '') === $selectedState));
    $totals = \SCM\Commercial\CommercialHighlights::totals($userQuotas);
    $requestsUrl = static fn(array $extra): string => self::url($baseUrl, array_merge(['tab' => 'inmuebles', 'property_subtab' => 'mis_solicitudes', 'portal' => $selectedPortal, 'estado_solicitud' => $selectedState], $extra));

    ob_start();
?>
    <div class="space-y-6">
      <!-- Tarjeta Resumen de Cupos Personales -->
      <div class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-4 border-b border-surface-container">
          <div>
            <h3 class="text-base font-bold text-on-surface flex items-center gap-2">
              <span class="material-symbols-outlined text-primary text-[22px]">stars</span>
              <span>Mis cupos de destacados</span>
            </h3>
            <p class="text-xs text-secondary mt-0.5"><?php echo $totals['assigned'] > 0 ? 'Tus cupos por portal: los asignados a inmuebles (usados y pendientes) y los que aún no has asignado.' : 'No tienes cupos de destacados asignados. Los cupos de cada persona se reparten en Inmuebles › Destacados en portales › Cupos por persona.'; ?></p>
          </div>
          <div class="flex items-center gap-2 flex-wrap self-start sm:self-auto" data-highlight-totals>
            <span class="px-3 py-1 rounded-full bg-surface-container text-on-surface text-xs font-semibold">Tus cupos: <strong><?php echo esc_html((string) $totals['assigned']); ?></strong></span>
            <span class="px-3 py-1 rounded-full bg-surface-container text-on-surface text-xs font-semibold">Asignados: <strong><?php echo esc_html((string) $totals['in_use']); ?></strong></span>
            <span class="px-3 py-1 rounded-full bg-inverse-surface text-on-secondary text-xs font-semibold">Sin asignar: <strong><?php echo esc_html((string) $totals['available']); ?></strong></span>
          </div>
        </div>

        <!-- Grid de Portales (sin cupos propios queda solo el aviso: siete tarjetas en cero no dicen nada) -->
        <?php if ($totals['assigned'] > 0 || $totals['in_use'] > 0): ?>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5 mt-4">
          <?php foreach (CommercialPropertiesRepository::PORTALS as $pKey => $pCfg): ?>
            <?php
              $q = $userQuotas[$pKey] ?? ['assigned' => 0, 'used' => 0, 'pending' => 0, 'available' => 0];
              $assigned = (int) ($q['assigned'] ?? 0);
              $used = (int) ($q['used'] ?? 0);
              $pending = (int) ($q['pending'] ?? 0);
              $available = (int) ($q['available'] ?? 0);

              $color = ['bg' => $available > 0 ? 'bg-primary/5' : 'bg-surface-container-low', 'border' => $available > 0 ? 'border-primary/30' : 'border-surface-container', 'text' => 'text-on-surface'];
            ?>
            <div class="p-4 rounded-xl border <?php echo esc_attr($color['border']); ?> <?php echo esc_attr($color['bg']); ?> flex flex-col justify-between">
              <div class="flex items-center justify-between">
                <span class="font-bold text-sm <?php echo esc_attr($color['text']); ?>"><?php echo esc_html($pCfg['label']); ?></span>
                <span class="px-2 py-0.5 rounded-full text-[11px] font-bold <?php echo $available > 0 ? 'bg-inverse-surface text-on-secondary' : 'bg-surface-container-high text-on-surface'; ?>">
                  <?php echo esc_html((string) $available); ?> sin asignar
                </span>
              </div>

              <div class="grid grid-cols-3 gap-2 mt-3 pt-3 border-t border-black/5 text-center">
                <div>
                  <span class="block text-[10px] text-secondary uppercase font-semibold">Cupos</span>
                  <span class="text-sm font-bold text-on-surface"><?php echo esc_html((string) $assigned); ?></span>
                </div>
                <div>
                  <span class="block text-[10px] text-secondary uppercase font-semibold">Usados</span>
                  <span class="text-sm font-bold text-on-surface"><?php echo esc_html((string) $used); ?></span>
                </div>
                <div>
                  <span class="block text-[10px] text-secondary uppercase font-semibold">Pendientes</span>
                  <span class="text-sm font-bold text-tertiary"><?php echo esc_html((string) $pending); ?></span>
                </div>
              </div>
              <?php if (($periodNote = \SCM\Commercial\CommercialHighlightPeriod::note($pKey, time())) !== ''): ?>
              <p class="text-[11px] text-secondary leading-snug mt-3"><?php echo esc_html($periodNote); ?></p>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>

      <!-- Sección Mis Solicitudes de Destacado -->
      <div class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-surface-container">
          <div>
            <h3 class="text-base font-bold text-on-surface flex items-center gap-2">
              <span class="material-symbols-outlined text-primary text-[22px]">assignment_turned_in</span>
              <span>Mis solicitudes</span>
            </h3>
            <p class="text-xs text-secondary mt-0.5">Las que tú pediste. <strong>Por activar</strong>: esperan que el encargado las active en el portal. <strong>Ya destacadas</strong>: quedaron activas y usan uno de tus cupos.</p>
          </div>
        </div>

        <!-- Filtros: estado en píldoras con su conteo y portal -->
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
          <nav class="flex flex-wrap items-center gap-2" aria-label="Solicitudes por estado" data-highlight-request-states>
            <?php foreach (['' => ['Todas', $totalRequests], 'pendiente' => ['Por activar', $pendingCount], 'destacado' => ['Ya destacadas', $completedCount]] as $stateKey => [$stateLabel, $stateCount]): ?>
              <?php $stateActive = $selectedState === $stateKey; ?>
              <a href="<?php echo esc_url($requestsUrl(['estado_solicitud' => $stateKey])); ?>" data-commercial-filter-link <?php echo $stateActive ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $stateActive ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
                <span><?php echo esc_html($stateLabel); ?></span>
                <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $stateActive ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo esc_html((string) $stateCount); ?></span>
              </a>
            <?php endforeach; ?>
          </nav>
          <form method="GET" action="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles'])); ?>" class="flex items-center gap-2" data-highlight-request-filter>
            <input type="hidden" name="tab" value="inmuebles">
            <input type="hidden" name="property_subtab" value="mis_solicitudes">
            <?php if ($selectedState !== ''): ?><input type="hidden" name="estado_solicitud" value="<?php echo esc_attr($selectedState); ?>"><?php endif; ?>
            <select name="portal" aria-label="Filtrar por portal" class="px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all">
              <option value="">Todos los portales</option>
              <?php foreach (CommercialPropertiesRepository::PORTALS as $portalKey => $portalInfo): ?>
                <option value="<?php echo esc_attr($portalKey); ?>" <?php echo $selectedPortal === $portalKey ? 'selected' : ''; ?>><?php echo esc_html($portalInfo['label']); ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer">
              <span class="material-symbols-outlined text-[16px]">filter_list</span>
              <span>Filtrar</span>
            </button>
            <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'mis_solicitudes'])); ?>" data-commercial-filter-link class="px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary text-xs font-semibold transition-all cursor-pointer border border-outline-variant/30" aria-label="Limpiar filtros" data-scm-tip="Limpiar filtros">
              <span class="material-symbols-outlined text-[16px]">restart_alt</span>
            </a>
          </form>
        </div>

        <?php if ($userRequests === []): ?>
          <div class="py-12 text-center space-y-3">
            <div class="w-16 h-16 rounded-2xl bg-surface-container text-secondary flex items-center justify-center mx-auto">
              <span class="material-symbols-outlined text-[32px]">assignment_late</span>
            </div>
            <h4 class="text-base font-bold text-on-surface"><?php echo $allRequests === [] ? 'No tienes solicitudes de destacado' : 'Sin solicitudes'; ?></h4>
            <p class="text-xs text-secondary max-w-md mx-auto">
              <?php echo $totalRequests > 0 || $selectedPortal !== '' ? 'No hay solicitudes con estos filtros.' : 'Aún no has solicitado destacar ningún inmueble. En la tarjeta de un inmueble público usa el botón Destacar (la estrella) y elige el portal.'; ?>
            </p>
            <div class="pt-2">
              <?php if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('inmuebles', 'mis_inmuebles')): ?>
              <a href="<?php echo esc_url(self::url($baseUrl, ['tab' => 'inmuebles', 'property_subtab' => 'mis_inmuebles'])); ?>" data-commercial-tab="inmuebles" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white text-xs font-semibold hover:bg-primary/90 transition-all cursor-pointer shadow-xs">
                <span class="material-symbols-outlined text-[16px]">person_pin</span>
                <span>Ver mis inmuebles</span>
              </a>
              <?php endif; ?>
            </div>
          </div>
        <?php else: ?>
          <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
            <?php foreach ($userRequests as $req): ?>
              <?php
                $reqId = (int) ($req['id'] ?? 0);
                $reqCode = trim((string) ($req['codigo_inmueble'] ?? ''));
                $reqPortal = (string) ($req['portal'] ?? '');
                $reqEstado = (string) ($req['estado'] ?? 'pendiente');
                $portalLabel = CommercialPropertiesRepository::PORTALS[$reqPortal]['label'] ?? ucfirst($reqPortal);
                $fotoPortadaUrl = trim((string) ($req['foto_portada_url'] ?? ''));
                $tipoInmueble = trim((string) ($req['tipo_inmueble'] ?? '')) ?: (isset($req['inmueble_id']) ? 'Inmueble' : 'Inmueble no encontrado en el inventario');
                $tipoNegocio = trim((string) ($req['tipo_negocio'] ?? ''));
                $ciudad = trim((string) ($req['ciudad'] ?? ''));
                $barrio = trim((string) ($req['barrio'] ?? ''));
                $direccion = trim((string) ($req['direccion'] ?? ''));

                $precioArriendo = self::parsePrice($req['precio_arriendo'] ?? null);
                $precioVenta = self::parsePrice($req['precio_venta'] ?? null);

                $portalColorBadge = 'bg-surface-container text-on-surface border-surface-container-high';

                $requestedDate = !empty($req['requested_at']) ? date('d/m/Y H:i', strtotime((string) $req['requested_at'])) : '-';
                $completedDate = !empty($req['completed_at']) ? date('d/m/Y H:i', strtotime((string) $req['completed_at'])) : null;
              ?>
              <article class="bg-surface-container-lowest rounded-2xl border border-surface-container p-4 shadow-xs hover:border-primary/50 transition-all flex flex-col justify-between gap-3">
                <!-- Portal & Estado -->
                <div class="flex items-center justify-between gap-2">
                  <span class="px-2.5 py-0.5 rounded-md text-xs font-bold border <?php echo esc_attr($portalColorBadge); ?>">
                    <?php echo esc_html($portalLabel); ?>
                  </span>
                  <?php if ($reqEstado === 'destacado'): ?>
                    <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-inverse-surface text-on-secondary">
                      <span class="material-symbols-outlined text-[14px]">check_circle</span>
                      <span>Ya destacada</span>
                    </span>
                  <?php elseif ($reqEstado === \SCM\Commercial\CommercialHighlights::CANCELLED): ?>
                    <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-surface-container text-secondary" data-scm-tip="Cancelada sola" data-scm-tip-detail="El inmueble dejó de estar público y el cupo volvió a quedar libre.">
                      <span class="material-symbols-outlined text-[14px]">block</span>
                      <span>Cancelada</span>
                    </span>
                  <?php else: ?>
                    <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-tertiary-fixed text-on-tertiary-fixed-variant">
                      <span class="material-symbols-outlined text-[14px]">hourglass_top</span>
                      <span>Por activar</span>
                    </span>
                  <?php endif; ?>
                </div>

                <!-- Cabecera de inmueble con imagen y datos -->
                <div class="flex items-start gap-3">
                  <div class="w-16 h-16 rounded-xl overflow-hidden bg-surface-container shrink-0 border border-surface-container-high">
                    <?php if ($fotoPortadaUrl !== ''): ?>
                      <img src="<?php echo esc_url($fotoPortadaUrl); ?>" alt="<?php echo esc_attr($tipoInmueble); ?>" class="w-full h-full object-cover">
                    <?php else: ?>
                      <div class="w-full h-full flex items-center justify-center text-secondary">
                        <span class="material-symbols-outlined text-[24px]">home</span>
                      </div>
                    <?php endif; ?>
                  </div>
                  <div class="min-w-0 flex-1">
                    <h4 class="font-bold text-on-surface text-sm truncate">
                      #<?php echo esc_html($reqCode); ?> · <?php echo esc_html($tipoInmueble); ?>
                    </h4>
                    <div class="text-xs text-secondary truncate mt-0.5">
                      <?php echo esc_html(trim(($barrio !== '' ? "{$barrio}, " : '') . $ciudad)); ?>
                    </div>
                    <?php if ($tipoNegocio !== ''): ?>
                      <div class="mt-1 flex items-center gap-1.5 flex-wrap">
                        <span class="px-2 py-0.5 rounded text-[10px] font-semibold bg-surface-container text-on-surface">
                          <?php echo esc_html($tipoNegocio); ?>
                        </span>
                        <?php if ($precioArriendo > 0): ?>
                          <span class="text-xs font-bold text-on-surface">
                            <?php echo esc_html(self::formatPrice($precioArriendo)); ?>/m
                          </span>
                        <?php elseif ($precioVenta > 0): ?>
                          <span class="text-xs font-bold text-on-surface">
                            <?php echo esc_html(self::formatPrice($precioVenta)); ?>
                          </span>
                        <?php endif; ?>
                      </div>
                    <?php endif; ?>
                  </div>
                </div>

                <!-- Detalles de la solicitud -->
                <div class="bg-surface-container-low/60 rounded-xl p-2.5 text-xs space-y-1 border border-outline-variant/20">
                  <?php if (!empty($req['razon'])): ?>
                    <div class="text-secondary line-clamp-2">
                      <strong class="text-on-surface font-semibold">Motivo:</strong> <?php echo esc_html($req['razon']); ?>
                    </div>
                  <?php endif; ?>
                  <div class="flex items-center gap-3 text-[11px] text-secondary pt-0.5">
                    <span>Oportunidad: <strong class="<?php echo ($req['oportunidad'] ?? '') === 'Si' ? 'text-primary font-bold' : 'text-on-surface'; ?>"><?php echo esc_html($req['oportunidad'] ?? 'No'); ?></strong></span>
                    <span>·</span>
                    <span>Negociable: <strong class="<?php echo ($req['negociable'] ?? '') === 'Si' ? 'text-primary font-bold' : 'text-on-surface'; ?>"><?php echo esc_html($req['negociable'] ?? 'No'); ?></strong></span>
                  </div>
                  <div class="text-[11px] text-secondary/80 pt-0.5 flex items-center justify-between">
                    <span>Solicitado: <?php echo esc_html($requestedDate); ?></span>
                    <?php if ($completedDate): ?>
                      <span class="text-primary font-medium">Gestionado: <?php echo esc_html($completedDate); ?></span>
                    <?php endif; ?>
                  </div>
                </div>

                <!-- Acciones -->
                <div class="flex items-center justify-between gap-2 pt-1 border-t border-surface-container">
                  <div class="flex items-center gap-1.5">
                    <?php if (isset($req['inmueble_id'])): ?>
                    <button type="button" data-commercial-property-detail="<?php echo esc_attr($reqCode); ?>" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer">
                      <span class="material-symbols-outlined text-[15px]">visibility</span>
                      <span>Ver ficha</span>
                    </button>
                    <?php else: ?>
                    <span class="text-[11px] text-secondary">El código ya no está en el inventario: no hay ficha que abrir.</span>
                    <?php endif; ?>
                  </div>

                  <?php if ($reqEstado === 'pendiente' && (!$policy instanceof CommercialAccessPolicy || $policy->canAct('destacados_gestionar'))): ?>
                    <button type="button" data-commercial-cancel-highlight-request="<?php echo esc_attr((string) $reqId); ?>" class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-xl text-red-600 hover:bg-red-50 hover:text-red-700 text-xs font-semibold transition-all cursor-pointer" title="Cancelar solicitud">
                      <span class="material-symbols-outlined text-[16px]">cancel</span>
                      <span>Cancelar</span>
                    </button>
                  <?php endif; ?>
                </div>
              </article>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }


  /**
   * Render cards for property rows.
   *
   * @param array<int,array<string,mixed>> $rows
   * @param mixed $policy
   */
  public static function renderPropertyCards(array $rows, $policy = null, string $currentSubtab = 'publicos'): string
  {
    if ($rows === []) {
      return '';
    }

    // Acciones de la tarjeta (estado, historial, transferir): cada una con su permiso; quien no ve todo el inventario,
    // solo en sus inmuebles (el servidor lo valida igual).
    $canChangeStatus = !$policy instanceof CommercialAccessPolicy || $policy->canAct('inmueble_cambiar_estado');
    $canSeeHistory = !$policy instanceof CommercialAccessPolicy || $policy->canAct('inmueble_ver_historial');
    $canTransfer = !$policy instanceof CommercialAccessPolicy || $policy->canAct('inmueble_transferir');
    $canUnpublish = !$policy instanceof CommercialAccessPolicy || $policy->canAct('inmueble_despublicar');
    // Mandato de un inmueble ya arrendado (contrato_arriendo): sin tarea ni hoja de cierre (CommercialMandateFormService::canLeased).
    $canLeasedMandate = !$policy instanceof CommercialAccessPolicy || ($policy->canView('mandatos') && $policy->canAct('mandato_crear') && $policy->canAct('mandato_inmueble_arrendado'));
    // Editar y publicar (en borrador) y actualizar (públicos) abren el formulario de ingreso con todo lo guardado.
    $operationButtons = [
      'editar' => [!$policy instanceof CommercialAccessPolicy || $policy->canAct('inmueble_editar'), true, 'edit', 'Editar inmueble', 'Corregir los datos del inmueble antes de publicarlo.'],
      'publicar' => [!$policy instanceof CommercialAccessPolicy || $policy->canAct('inmueble_publicar'), true, 'public', 'Publicar inmueble', 'Subir este inmueble al portal web (también uno arrendado, vendido o no público que vuelve a estar disponible).'],
      'actualizar' => [!$policy instanceof CommercialAccessPolicy || $policy->canAct('inmueble_actualizar'), false, 'edit_note', 'Actualizar inmueble', 'Poner al día el precio, las fotos y los datos del inmueble publicado.'],
    ];
    $canHighlight = !$policy instanceof CommercialAccessPolicy || $policy->canAct('destacados_gestionar');
    // Códigos adelantados: continuar el ingreso y el aviso nuevo van por su tarea; eliminarlo, con su permiso y solo los
    // propios salvo con Inmuebles de todo el equipo (el servidor lo valida igual).
    $canEnterProperty = !$policy instanceof CommercialAccessPolicy || ($policy->canAct('ver_ticket') && $policy->canAct('ingresar_inmueble'));
    $canNewSign = !$policy instanceof CommercialAccessPolicy || ($policy->canAct('ver_ticket') && $policy->canView('anadir_aviso') && $policy->canAct('registrar_aviso'));
    $canDiscard = !$policy instanceof CommercialAccessPolicy || $policy->canAct(\SCM\Commercial\CommercialPropertyEntryService::DISCARD_ACTION);
    $canDelete = !$policy instanceof CommercialAccessPolicy || $policy->canAct(\SCM\Commercial\CommercialPropertyEntryService::DELETE_ACTION);
    $discardAll = !$policy instanceof CommercialAccessPolicy || $policy->canSeeAll('inmuebles');
    $myEmployeeId = trim(\SCM\Core\Auth::employeeId());
    $secondaryButton = 'w-8 h-8 rounded-lg bg-surface-container-low text-on-surface hover:bg-surface-container border border-outline-variant/40 transition-all cursor-pointer flex items-center justify-center active:scale-95';
    $statusOptions = (string) json_encode(CommercialPropertiesRepository::EDITABLE_STATUSES, JSON_UNESCAPED_UNICODE);

    ob_start();
    foreach ($rows as $row) {
      $id = (int) ($row['_ID'] ?? 0);
      $codigo = trim((string) ($row['codigo'] ?? ''));
      if ($codigo === '') {
        $codigo = (string) $id;
      }
      $tipoInmueble = trim((string) ($row['tipo_inmueble'] ?? 'Inmueble'));
      $isAdvance = CommercialPropertiesRepository::isAdvanceRow($row);
      $advanceTask = $isAdvance ? (int) preg_replace('/\D+/', '', (string) ($row['id_ticket'] ?? '')) : 0;
      $tipoNegocio = trim((string) ($row['tipo_negocio'] ?? ''));
      $destinacion = trim((string) ($row['destinacion'] ?? ''));
      $estado = trim((string) ($row['estado'] ?? 'Publico'));
      $barrio = trim((string) ($row['barrio'] ?? ''));
      $ciudad = trim((string) ($row['ciudad'] ?? ''));
      $direccion = trim((string) ($row['direccion'] ?? ''));
      $fotoPortadaUrl = trim((string) ($row['foto_portada_url'] ?? ''));

      $precioArriendoVal = self::parsePrice($row['precio_arriendo'] ?? null);
      $precioVentaVal = self::parsePrice($row['precio_venta'] ?? null);
      $precioAdminVal = self::parsePrice($row['precio_admin'] ?? null);
      // La tarjeta muestra el valor completo: en arriendo, canon + administración + IVA del canon si
      // aplica, como la web y el texto de WhatsApp; la venta no suma administración. El desglose queda en la ficha.
      $arriendoTotalVal = \SCM\Commercial\PropertyWhatsAppText::rentAmounts($row)['total'];

      $habs = trim((string) ($row['habitaciones'] ?? ''));
      $banos = trim((string) ($row['banos'] ?? ''));
      $parqueaderos = trim((string) ($row['parqueaderos'] ?? $row['parqueadero'] ?? ''));
      $area = trim((string) ($row['area_construida'] ?? $row['area_privada'] ?? ''));
      $estrato = trim((string) ($row['estrato'] ?? ''));

      $funcionarioNombre = trim((string) ($row['funcionario_nombre'] ?? $row['funcionario'] ?? 'Sin asignar'));
      $funcionarioCelular = trim((string) ($row['funcionario_celular'] ?? ''));

      $isPremium = ($row['promocion_premium'] ?? '') === 'Si';
      $activePortals = [];
      foreach (CommercialPropertiesRepository::PORTALS as $pKey => $pCfg) {
        $propCol = (string) ($pCfg['property_column'] ?? '');
        if ($propCol !== '' && CommercialPropertiesRepository::isAffirmative($row[$propCol] ?? '')) {
          $activePortals[] = ['key' => $pKey, 'label' => $pCfg['label']];
        }
      }
      $hasPendingRequest = CommercialPropertiesRepository::isAffirmative($row['marcado_destacado'] ?? '') && empty($activePortals);
      $isDestacado = !empty($activePortals) || CommercialPropertiesRepository::isAffirmative($row['destacado'] ?? '');

      // Feature slots: decoupled to ensure estrato ALWAYS displays
      $featureSlots = [];
      if ($habs !== '') {
        $featureSlots[] = ['icon' => 'bed', 'value' => $habs, 'label' => 'habs', 'title' => 'Habitaciones'];
      }
      if ($banos !== '') {
        $featureSlots[] = ['icon' => 'bathtub', 'value' => $banos, 'label' => 'baños', 'title' => 'Baños'];
      }
      if ($area !== '') {
        $featureSlots[] = ['icon' => 'square_foot', 'value' => $area . ' m²', 'label' => 'área', 'title' => 'Área'];
      }
      if ($parqueaderos !== '') {
        $featureSlots[] = ['icon' => 'directions_car', 'value' => $parqueaderos, 'label' => 'parq.', 'title' => 'Parqueaderos'];
      }
      if ($estrato !== '') {
        $featureSlots[] = ['icon' => 'layers', 'value' => 'E' . $estrato, 'label' => 'estrato', 'title' => 'Estrato'];
      }

      // Status color styles
      $statusBadgeClass = 'bg-slate-700 text-white';
      if (in_array($estado, ['Publico', 'Publicado'], true)) {
        $statusBadgeClass = 'bg-emerald-600 text-white shadow-xs';
      } elseif (in_array($estado, ['En borrador', 'Borrador', 'Por publicar', 'Pendiente por publicar', 'Pendiente'], true)) {
        $statusBadgeClass = 'bg-amber-600 text-white shadow-xs';
      } elseif ($estado === 'Arrendado') {
        $statusBadgeClass = 'bg-sky-600 text-white shadow-xs';
      } elseif ($estado === 'Vendido') {
        $statusBadgeClass = 'bg-indigo-600 text-white shadow-xs';
      } elseif (in_array($estado, ['Desistido', 'Vetado'], true)) {
        $statusBadgeClass = 'bg-rose-600 text-white shadow-xs';
      } elseif (in_array($estado, ['Ocupado', 'En cierre', 'En proceso de cierre'], true)) {
        $statusBadgeClass = 'bg-teal-700 text-white shadow-xs';
      }

      // Business type badge
      $businessBadgeClass = 'bg-slate-900/80 text-white';
      if (str_contains($tipoNegocio, 'Arriendo') && str_contains($tipoNegocio, 'Venta')) {
        $businessBadgeClass = 'bg-purple-900/85 text-white';
      } elseif (str_contains($tipoNegocio, 'Arriendo')) {
        $businessBadgeClass = 'bg-[#061D49]/85 text-white';
      } elseif (str_contains($tipoNegocio, 'Venta')) {
        $businessBadgeClass = 'bg-[#1E3C76]/85 text-white';
      }

      // Revisión de precio por m² abierta (CommercialPropertiesRepository::attachPriceReviews): borrador atípico.
      $priceReview = is_array($row['precio_atipico'] ?? null) ? $row['precio_atipico'] : null;
      $title = ($isAdvance && $tipoInmueble === '' ? 'Código adelantado' : $tipoInmueble) . ($barrio !== '' ? " en {$barrio}" : '');
      $initials = self::initials($funcionarioNombre);
?>
      <article class="group bg-surface-container-lowest rounded-2xl border border-surface-container overflow-hidden shadow-xs hover:shadow-lg hover:border-outline-variant/60 transition-all duration-300 flex flex-col" data-commercial-property-card="<?php echo esc_attr($codigo); ?>">
        <!-- Contenedor de Imagen y Badges Superpuestos -->
        <div>
          <div class="relative w-full aspect-[16/10] bg-surface-container-high overflow-hidden">
            <?php if ($fotoPortadaUrl !== ''): ?>
              <img src="<?php echo esc_url($fotoPortadaUrl); ?>" alt="<?php echo esc_attr($title); ?>" loading="lazy" class="w-full h-full object-cover group-hover:scale-105 transition-transform duration-500 ease-out">
            <?php else: ?>
              <div class="w-full h-full flex flex-col items-center justify-center bg-gradient-to-br from-surface-container-high to-surface-container text-secondary gap-1.5">
                <span class="material-symbols-outlined text-[36px] text-secondary/60">home</span>
                <span class="text-[11px] font-medium text-secondary/80">Sin fotografía</span>
              </div>
            <?php endif; ?>

            <!-- Badges Superpuestos -->
            <div class="absolute top-2.5 left-2.5 flex items-center gap-1.5 flex-wrap">
              <span class="px-2 py-0.5 rounded-md font-bold text-[10px] uppercase tracking-wider <?php echo esc_attr($statusBadgeClass); ?>">
                <?php echo esc_html($isAdvance ? 'Código adelantado' : $estado); ?>
              </span>
              <?php if ($priceReview !== null): ?>
                <span class="px-2 py-0.5 rounded-md font-bold text-[10px] uppercase tracking-wider bg-error text-on-error shadow-xs flex items-center gap-0.5" title="Su precio por m² se sale del rango: no se publicó y está en Inmuebles › Precios atípicos">
                  <span class="material-symbols-outlined text-[12px]" aria-hidden="true">price_change</span>
                  <span>Precio atípico</span>
                </span>
              <?php endif; ?>
              <?php if ($tipoNegocio !== ''): ?>
                <span class="px-2 py-0.5 rounded-md font-semibold text-[10px] backdrop-blur-xs <?php echo esc_attr($businessBadgeClass); ?>">
                  <?php echo esc_html($tipoNegocio); ?>
                </span>
              <?php endif; ?>
              <?php if ($destinacion !== ''): ?>
                <span class="px-2 py-0.5 rounded-md font-semibold text-[10px] bg-slate-900/80 text-white backdrop-blur-xs">
                  <?php echo esc_html($destinacion); ?>
                </span>
              <?php endif; ?>
              <?php if ($isPremium): ?>
                <span class="px-2 py-0.5 rounded-md font-bold text-[10px] bg-amber-500 text-white shadow-xs flex items-center gap-0.5">
                  <span class="material-symbols-outlined text-[13px]">verified</span>
                  <span>PREMIUM</span>
                </span>
              <?php endif; ?>
              <?php if (!empty($activePortals)): ?>
                <?php foreach ($activePortals as $ap): ?>
                  <span class="px-2 py-0.5 rounded-md font-bold text-[10px] bg-amber-500 text-white shadow-xs flex items-center gap-0.5" title="Destacado activo en <?php echo esc_attr($ap['label']); ?>">
                    <span class="material-symbols-outlined text-[12px]">star</span>
                    <span><?php echo esc_html($ap['label']); ?></span>
                  </span>
                <?php endforeach; ?>
              <?php elseif ($hasPendingRequest): ?>
                <span class="px-2 py-0.5 rounded-md font-bold text-[10px] bg-indigo-600 text-white shadow-xs flex items-center gap-0.5" title="Tiene solicitud de destacado pendiente de gestión">
                  <span class="material-symbols-outlined text-[12px]">hourglass_top</span>
                  <span>SOLICITADO</span>
                </span>
              <?php elseif ($isDestacado): ?>
                <span class="px-2 py-0.5 rounded-md font-bold text-[10px] bg-amber-600 text-white shadow-xs flex items-center gap-0.5">
                  <span class="material-symbols-outlined text-[12px]">star</span>
                  <span>DESTACADO</span>
                </span>
              <?php endif; ?>
            </div>

            <!-- Código del Inmueble -->
            <div class="absolute bottom-2.5 left-2.5">
              <span class="px-2 py-0.5 rounded-md font-bold text-xs bg-surface-container-lowest/90 backdrop-blur-xs text-on-surface shadow-xs border border-surface-container">
                #<?php echo esc_html($codigo); ?>
              </span>
            </div>
          </div>

          <!-- Cuerpo de la Tarjeta -->
          <div class="p-4 space-y-3">
            <div>
              <h4 class="font-bold text-on-surface text-sm line-clamp-1 group-hover:text-primary transition-colors" title="<?php echo esc_attr($title); ?>">
                <?php echo esc_html($title); ?>
              </h4>
              <div class="flex items-center gap-1 text-xs text-secondary mt-0.5 truncate" title="<?php echo esc_attr($direccion !== '' ? "{$direccion}, {$ciudad}" : $ciudad); ?>">
                <span class="material-symbols-outlined text-[15px] shrink-0 text-primary">location_on</span>
                <span class="truncate"><?php echo esc_html($direccion !== '' ? $direccion : ($barrio !== '' ? "{$barrio}, {$ciudad}" : $ciudad)); ?></span>
              </div>
              <?php if (!empty($activePortals)): ?>
                <div class="flex flex-wrap items-center gap-1.5 mt-1.5">
                  <span class="text-[10px] font-semibold text-secondary uppercase tracking-wider">Destacado en:</span>
                  <?php foreach ($activePortals as $ap): ?>
                    <span class="px-1.5 py-0.5 rounded-md bg-amber-100 text-amber-900 border border-amber-300 text-[10px] font-bold flex items-center gap-0.5 shadow-2xs">
                      <span class="material-symbols-outlined text-[11px] text-amber-700">star</span>
                      <span><?php echo esc_html($ap['label']); ?></span>
                    </span>
                  <?php endforeach; ?>
                </div>
              <?php elseif ($hasPendingRequest): ?>
                <div class="flex items-center gap-1 mt-1.5 text-[11px] text-indigo-700 font-medium">
                  <span class="material-symbols-outlined text-[13px] text-indigo-600">hourglass_top</span>
                  <span>Solicitud pendiente por gestionar</span>
                </div>
              <?php endif; ?>
            </div>

            <!-- Precios robustamente formateados -->
            <div class="space-y-0.5 pt-1">
              <?php if ($arriendoTotalVal > 0): ?>
                <div class="flex items-baseline gap-1">
                  <span class="text-base font-bold text-on-surface"><?php echo esc_html(self::formatPrice($arriendoTotalVal)); ?></span>
                  <span class="text-[11px] text-secondary font-medium">/ mes</span>
                </div>
              <?php endif; ?>
              <?php if ($precioVentaVal > 0): ?>
                <div class="flex items-baseline gap-1">
                  <span class="text-base font-bold text-on-surface"><?php echo esc_html(self::formatPrice($precioVentaVal)); ?></span>
                  <span class="text-[11px] text-secondary font-medium">venta</span>
                </div>
              <?php endif; ?>
            </div>

            <!-- Fila de Características Clave (con estrato independiente garantizado) -->
            <?php if (!empty($featureSlots)): ?>
              <div class="grid gap-1.5 pt-2 border-t border-surface-container text-center font-label-sm text-[11px] text-secondary" style="grid-template-columns: repeat(<?php echo count($featureSlots); ?>, minmax(0, 1fr));">
                <?php foreach ($featureSlots as $slot): ?>
                  <div class="flex flex-col items-center justify-center p-1 rounded-lg bg-surface-container-low" title="<?php echo esc_attr($slot['title']); ?>">
                    <span class="material-symbols-outlined text-[16px] text-primary"><?php echo esc_html($slot['icon']); ?></span>
                    <span class="font-bold text-on-surface truncate max-w-full"><?php echo esc_html($slot['value']); ?></span>
                    <span class="text-[10px] text-secondary"><?php echo esc_html($slot['label']); ?></span>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        </div>

        <div style="margin-top: auto;">
        <?php if (trim((string) ($row['negocio_desistido_motivo'] ?? '')) !== ''): ?>
          <!-- Negocio desistido: por qué volvió a borrador -->
          <div class="mx-4 mb-2.5 p-2.5 rounded-xl bg-error-container/60 border border-error/20 text-xs text-on-surface flex items-start gap-2">
            <span class="material-symbols-outlined text-[16px] shrink-0 text-error" aria-hidden="true">undo</span>
            <span>
              <b>Negocio desistido<?php $desistedAt = trim((string) ($row['negocio_desistido_fecha'] ?? '')); echo $desistedAt !== '' && strtotime($desistedAt) ? ' el ' . esc_html(date('Y-m-d', (int) strtotime($desistedAt))) : ''; ?></b><?php echo (int) ($row['negocio_desistido_estudio'] ?? 0) > 0 ? ' · estudio #' . esc_html((string) (int) $row['negocio_desistido_estudio']) : ''; ?>.
              Motivo: <?php echo esc_html(trim((string) $row['negocio_desistido_motivo'])); ?>
            </span>
          </div>
        <?php endif; ?>

        <?php if ($priceReview !== null): ?>
          <!-- Precio por m² atípico: en qué va su revisión -->
          <?php
            $reviewDate = static fn(string $value): string => $value !== '' && strtotime($value) ? date('Y-m-d', (int) strtotime($value)) : '';
            $variation = (float) $priceReview['variacion'];
            $variationText = ($variation > 0 ? '+' : '') . number_format($variation, 1, ',', '.') . ' %';
            $returned = $priceReview['estado'] === \SCM\Commercial\PriceReview\PriceReviewRepository::RETURNED;
          ?>
          <div class="mx-4 mb-2.5 p-2.5 rounded-xl bg-error-container/60 border border-error/20 text-xs text-on-surface flex items-start gap-2" data-commercial-price-review-note="<?php echo esc_attr((string) $priceReview['id']); ?>">
            <span class="material-symbols-outlined text-[16px] shrink-0 text-error" aria-hidden="true">price_change</span>
            <span>
              <b>Precio por m² atípico (<?php echo esc_html($variationText); ?>)</b>.
              <?php if ($returned): ?>
                Gerencia lo envió a actualizar<?php $at = $reviewDate($priceReview['revisado']); echo $at !== '' ? ' el ' . esc_html($at) : ''; echo $priceReview['revisor'] !== '' ? ' (' . esc_html($priceReview['revisor']) . ')' : ''; ?>: corrige el precio o el área y publícalo de nuevo.<?php echo $priceReview['respuesta'] !== '' ? ' Respuesta: ' . esc_html($priceReview['respuesta']) : ''; ?>
              <?php else: ?>
                No se publicó: en revisión de gerencia<?php $at = $reviewDate($priceReview['creado']); echo $at !== '' ? ' desde el ' . esc_html($at) : ''; ?>.<?php $meeting = $reviewDate($priceReview['reunion']); echo $meeting !== '' ? ' Reunión citada para el ' . esc_html($meeting) . '.' : ''; ?>
              <?php endif; ?>
            </span>
          </div>
        <?php endif; ?>

        <?php if ($isAdvance): ?>
          <!-- Código adelantado: falta la información del inmueble -->
          <?php $reservedAt = trim((string) ($row['cct_created'] ?? '')); $hasSign = (int) ($row['aviso_nuevo'] ?? 0) > 0; ?>
          <div class="mx-4 mb-2.5 p-2.5 rounded-xl bg-primary/10 border border-primary/20 text-xs text-on-surface flex items-start gap-2" data-commercial-advance-note>
            <span class="material-symbols-outlined text-[16px] shrink-0 text-primary" aria-hidden="true">pin</span>
            <span>
              <b>Código adelantado<?php echo $reservedAt !== '' && strtotime($reservedAt) ? ' desde el ' . esc_html(date('Y-m-d', (int) strtotime($reservedAt))) : ''; ?></b><?php echo $advanceTask > 0 ? ' · tarea #' . esc_html((string) $advanceTask) : ' · sin tarea'; ?>.
              Falta completar la información del inmueble. <?php echo $hasSign ? 'Aviso nuevo registrado.' : 'Sin aviso nuevo.'; ?>
            </span>
          </div>
        <?php endif; ?>

        <?php echo self::renderPropertyUpdateNote($row); ?>

        <!-- Pie de Tarjeta: Funcionario y Acciones -->
        <div class="p-4 pt-2.5 border-t border-surface-container bg-surface-container-lowest/50 flex items-center justify-between gap-2">
          <div class="flex items-center gap-2 min-w-0">
            <div class="w-7 h-7 rounded-full bg-primary/10 text-primary flex items-center justify-center font-bold text-xs shrink-0">
              <?php echo esc_html($initials); ?>
            </div>
            <span class="text-xs text-on-surface-variant truncate font-medium" title="<?php echo esc_attr($funcionarioNombre); ?>">
              <?php echo esc_html($funcionarioNombre); ?>
            </span>
          </div>

          <div class="flex flex-wrap items-center justify-end gap-1.5">
            <?php if ($canSeeHistory): ?>
              <button type="button" class="<?php echo esc_attr($secondaryButton); ?>" data-commercial-property-history="<?php echo esc_attr($codigo); ?>" data-scm-tip="Historial" data-scm-tip-detail="Ver todo lo que se ha hecho con este inmueble." aria-label="Ver historial del inmueble #<?php echo esc_attr($codigo); ?>">
                <span class="material-symbols-outlined text-[16px]">history</span>
              </button>
            <?php endif; ?>
            <?php if ($canTransfer): ?>
              <button type="button" class="<?php echo esc_attr($secondaryButton); ?>" data-commercial-property-transfer="<?php echo esc_attr($codigo); ?>" data-current-name="<?php echo esc_attr($funcionarioNombre); ?>" data-current-id="<?php echo esc_attr(trim((string) ($row['id_funcionario'] ?? ''))); ?>" data-scm-tip="Transferir" data-scm-tip-detail="Pasar este inmueble a otro funcionario." aria-label="Transferir el inmueble #<?php echo esc_attr($codigo); ?>">
                <span class="material-symbols-outlined text-[16px]">person_add</span>
              </button>
            <?php endif; ?>
            <?php if ($canLeasedMandate && (int) ($row['contrato_arriendo'] ?? 0) > 0): ?>
              <button type="button" class="<?php echo esc_attr($secondaryButton); ?>" data-cma-form data-arriendo-inmueble="<?php echo esc_attr($codigo); ?>" data-scm-tip="Mandato de inmueble arrendado" data-scm-tip-detail="Hacer el contrato de mandato de este inmueble, que ya tiene contrato de arrendamiento (por ejemplo, si cambió el propietario), sin cotización, estudio ni hoja de cierre." aria-label="Mandato del inmueble arrendado #<?php echo esc_attr($codigo); ?>">
                <span class="material-symbols-outlined text-[16px]">contract_edit</span>
              </button>
            <?php endif; ?>
            <?php if ($isAdvance && $advanceTask > 0 && $canEnterProperty): ?>
              <button type="button" class="<?php echo esc_attr($secondaryButton); ?>" data-commercial-property-advance="property" data-ticket-pk="<?php echo esc_attr((string) $advanceTask); ?>" data-property-code="<?php echo esc_attr($codigo); ?>" data-scm-tip="Continuar ingreso" data-scm-tip-detail="Completar la información del inmueble de este código, desde su tarea." aria-label="Continuar el ingreso del código #<?php echo esc_attr($codigo); ?>">
                <span class="material-symbols-outlined text-[16px]">edit_document</span>
              </button>
            <?php endif; ?>
            <?php if ($isAdvance && $advanceTask > 0 && $canNewSign && (int) ($row['aviso_nuevo'] ?? 0) === 0): ?>
              <button type="button" class="<?php echo esc_attr($secondaryButton); ?>" data-commercial-property-advance="sign" data-ticket-pk="<?php echo esc_attr((string) $advanceTask); ?>" data-scm-tip="Aviso nuevo" data-scm-tip-detail="Registrar el aviso que se pegó en el inmueble de este código." aria-label="Registrar el aviso nuevo del código #<?php echo esc_attr($codigo); ?>">
                <span class="material-symbols-outlined text-[16px]">add_photo_alternate</span>
              </button>
            <?php endif; ?>
            <?php if ($isAdvance && $canDiscard && ($discardAll || ($myEmployeeId !== '' && trim((string) ($row['id_funcionario'] ?? '')) === $myEmployeeId)) && \SCM\Commercial\CommercialPropertyEntryService::isDiscardable($estado, '', (string) ($row['fecha_publicacion'] ?? ''))): ?>
              <button type="button" class="<?php echo esc_attr($secondaryButton); ?>" data-commercial-property-discard="<?php echo esc_attr($codigo); ?>" data-ticket-pk="<?php echo esc_attr($advanceTask > 0 ? (string) $advanceTask : ''); ?>" data-scm-tip="Eliminar código" data-scm-tip-detail="Quitar este código adelantado si la captación se desistió. Pide el motivo." aria-label="Eliminar el código adelantado #<?php echo esc_attr($codigo); ?>">
                <span class="material-symbols-outlined text-[16px] text-rose-600">delete</span>
              </button>
            <?php endif; ?>
            <?php $isDraft = \SCM\Commercial\CommercialPropertyEntryService::isDraftState($estado); ?>
            <?php // Borrador con su información que nunca se publicó y no merece publicarse; con negocio desistido se despublica. ?>
            <?php if (!$isAdvance && $isDraft && $canDelete && (int) ($row['negocio_desistido_estudio'] ?? 0) === 0 && ($discardAll || ($myEmployeeId !== '' && trim((string) ($row['id_funcionario'] ?? '')) === $myEmployeeId)) && \SCM\Commercial\CommercialPropertyEntryService::isDiscardable($estado, '', (string) ($row['fecha_publicacion'] ?? ''))): ?>
              <button type="button" class="<?php echo esc_attr($secondaryButton); ?>" data-commercial-property-discard="<?php echo esc_attr($codigo); ?>" data-property-entered="1" data-scm-tip="Eliminar inmueble" data-scm-tip-detail="Quitarlo del inventario si no se va a publicar. Pide el motivo." aria-label="Eliminar el inmueble #<?php echo esc_attr($codigo); ?>">
                <span class="material-symbols-outlined text-[16px] text-rose-600">delete</span>
              </button>
            <?php endif; ?>
            <?php foreach ($operationButtons as $operationKey => [$allowed, $forDraft, $operationIcon, $operationLabel, $operationDetail]): ?>
              <?php // Un código adelantado no se publica sin su información, y con tarea se completa con Continuar ingreso. ?>
              <?php if ($isAdvance && ($operationKey === 'publicar' || $advanceTask > 0)) continue; ?>
              <?php if ($allowed && ($operationKey === 'publicar' ? ($isDraft || \SCM\Commercial\CommercialPropertyEntryService::isRepublishState($estado)) : ($forDraft ? $isDraft : in_array($estado, \SCM\Commercial\CommercialPropertyEntryService::PUBLISHED_STATES, true)))): ?>
              <button type="button" class="<?php echo esc_attr($secondaryButton); ?>" data-commercial-property-operation="<?php echo esc_attr($operationKey); ?>" data-property-code="<?php echo esc_attr($codigo); ?>" data-scm-tip="<?php echo esc_attr($operationLabel); ?>" data-scm-tip-detail="<?php echo esc_attr($operationDetail); ?>" aria-label="<?php echo esc_attr($operationLabel . ' #' . $codigo); ?>">
                <span class="material-symbols-outlined text-[16px]"><?php echo esc_html($operationIcon); ?></span>
              </button>
              <?php endif; ?>
            <?php endforeach; ?>
            <?php // Negocio desistido: el borrador también se despublica (arrendado, vendido, desistido…) si el propietario ya no sigue. ?>
            <?php $isDesistedDraft = (int) ($row['negocio_desistido_estudio'] ?? 0) > 0 && in_array($estado, CommercialPropertiesRepository::STATUSES_PENDING, true); ?>
            <?php if ($canUnpublish && !$isAdvance && (in_array($estado, \SCM\Commercial\CommercialPropertyUnpublishService::PUBLISHED, true) || $isDesistedDraft)): ?>
              <button type="button" class="<?php echo esc_attr($secondaryButton); ?>" data-commercial-property-unpublish="<?php echo esc_attr($codigo); ?>" data-scm-tip="Despublicar" data-scm-tip-detail="<?php echo esc_attr($isDesistedDraft ? 'Sacarlo de Negocio desistido con su estado (arrendado, vendido, desistido…) y motivo, si el propietario ya no sigue.' : 'Quitar este inmueble del portal web.'); ?>" aria-label="Despublicar el inmueble #<?php echo esc_attr($codigo); ?>">
                <span class="material-symbols-outlined text-[16px]">unpublished</span>
              </button>
            <?php endif; ?>
            <?php // Según el estado: sin destacar sale Destacar; destacado en algún portal sale Liberar. ?>
            <?php if ($canHighlight && $activePortals === [] && in_array($estado, ['Publico', 'Público', 'Publicado'], true)): ?>
              <button type="button" class="<?php echo esc_attr($secondaryButton); ?>" data-commercial-highlight-open="<?php echo esc_attr($codigo); ?>" data-scm-tip="Destacar" data-scm-tip-detail="Pedir que este inmueble salga destacado en un portal, con uno de tus cupos." aria-label="Destacar el inmueble #<?php echo esc_attr($codigo); ?>">
                <span class="material-symbols-outlined text-[16px] text-amber-600">star</span>
              </button>
            <?php endif; ?>
            <?php if ($canHighlight && $activePortals !== []): ?>
              <button type="button" class="<?php echo esc_attr($secondaryButton); ?>" data-commercial-release-highlight="<?php echo esc_attr($codigo); ?>" data-portals="<?php echo esc_attr((string) json_encode($activePortals, JSON_UNESCAPED_UNICODE)); ?>" data-scm-tip="Liberar destacado" data-scm-tip-detail="Quitar el destacado de un portal para que el cupo quede libre." aria-label="Liberar el destacado del inmueble #<?php echo esc_attr($codigo); ?>">
                <span class="material-symbols-outlined text-[16px] text-rose-600">star_half</span>
              </button>
            <?php endif; ?>
            <?php if ($canChangeStatus): ?>
              <button type="button" class="<?php echo esc_attr($secondaryButton); ?>" data-commercial-property-status="<?php echo esc_attr($codigo); ?>" data-current="<?php echo esc_attr($estado); ?>" data-states="<?php echo esc_attr($statusOptions); ?>" data-can-publish="<?php echo $operationButtons['publicar'][0] && !$isAdvance && \SCM\Commercial\CommercialPropertyEntryService::canPublishState($estado) ? '1' : '0'; ?>" data-scm-tip="Cambiar estado" data-scm-tip-detail="Marcarlo como arrendado, vendido, en cierre u otro estado." aria-label="Cambiar el estado del inmueble #<?php echo esc_attr($codigo); ?>">
                <span class="material-symbols-outlined text-[16px]">swap_horiz</span>
              </button>
            <?php endif; ?>
            <?php echo self::renderPropertyWhatsAppButton($row, $secondaryButton); ?>
            <button type="button" class="px-3 py-1.5 rounded-lg bg-primary text-white hover:bg-primary/90 text-xs font-semibold transition-all shadow-xs cursor-pointer flex items-center gap-1 active:scale-95" data-commercial-property-detail="<?php echo esc_attr($codigo); ?>" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información y las fotos del inmueble.">
              <span class="material-symbols-outlined text-[14px]">visibility</span>
              <span>Ficha</span>
            </button>
          </div>
        </div>
        </div>
      </article>
<?php
    }
    return (string) ob_get_clean();
  }

  /**
   * Botón "Texto para WhatsApp" de la tarjeta y la ficha: lleva los textos de arriendo y venta (PropertyWhatsAppText)
   * para copiarlos al portapapeles (commercial-property-whatsapp.js). Si al negocio le falta el precio, el botón queda
   * sin acción y dice qué falta; si no aplica ninguna variante, no hay botón.
   * @param array<string,mixed> $row
   */
  public static function renderPropertyWhatsAppButton(array $row, string $classes): string
  {
    $variants = \SCM\Commercial\PropertyWhatsAppText::variants($row);
    if ($variants === []) {
      return '';
    }
    $items = [];
    $ready = [];
    $missing = [];
    foreach ($variants as $kind => $variant) {
      $items[] = ['kind' => $kind] + $variant;
      if ($variant['text'] !== '') {
        $ready[] = $kind;
      } else {
        $missing[] = $variant['missing'];
      }
    }
    $code = trim((string) ($row['codigo'] ?? $row['_ID'] ?? ''));
    $disabled = $ready === [];
    $detail = $disabled
      ? implode('. ', $missing) . ' del inmueble.'
      : 'Copiar los datos del inmueble en ' . implode(' y ', $ready) . ' para responder al cliente.' . ($missing !== [] ? ' ' . implode('. ', $missing) . '.' : '');
    return '<button type="button" class="' . esc_attr($classes . ($disabled ? ' opacity-50 cursor-not-allowed' : '')) . '"'
      . ' data-commercial-property-whatsapp="' . esc_attr($code) . '"'
      . ' data-whatsapp-texts="' . esc_attr((string) json_encode($items, JSON_UNESCAPED_UNICODE)) . '"'
      . ($disabled ? ' aria-disabled="true"' : '')
      . ' data-scm-tip="Texto para WhatsApp" data-scm-tip-detail="' . esc_attr($detail) . '"'
      . ' aria-label="' . esc_attr('Texto para WhatsApp del inmueble #' . $code) . '">'
      . '<span class="material-symbols-outlined text-[16px]">chat</span></button>';
  }

  /**
   * Render HTML for the complete property technical sheet inside the modal.
   *
   * @param array<string,mixed> $property
   * @param bool $highlights Muestra los destacados del inmueble (portales activos, solicitudes pendientes e historial), que
   *   piden la vista Inmuebles. Solo para consultar: destacar y liberar van en los botones de la tarjeta del inmueble.
   */
  public static function renderPropertyDetailModalContent(array $property, bool $highlights = true): string
  {
    $codigo = trim((string) ($property['codigo'] ?? $property['_ID'] ?? ''));
    $tipo = trim((string) ($property['tipo_inmueble'] ?? 'Inmueble'));
    $tipoNegocio = trim((string) ($property['tipo_negocio'] ?? ''));
    $estado = trim((string) ($property['estado'] ?? 'Publico'));
    $barrio = trim((string) ($property['barrio'] ?? ''));
    $ciudad = trim((string) ($property['ciudad'] ?? ''));
    $direccion = trim((string) ($property['direccion'] ?? ''));
    if ($direccion === '') {
      $direccion = trim((string) ($property['direccion_completa'] ?? ''));
    }
    // La dirección física es la nomenclatura real del inmueble (formulario de ingreso, campo aparte de la dirección).
    $direccionFisica = trim((string) ($property['direccion_fisica'] ?? ''));
    $copropiedad = trim((string) ($property['copropiedad'] ?? ''));

    $coverUrl = trim((string) ($property['foto_portada_url'] ?? ''));
    $galleryUrls = is_array($property['galeria_urls'] ?? null) ? $property['galeria_urls'] : [];

    $precioArriendoVal = self::parsePrice($property['precio_arriendo'] ?? null);
    $precioVentaVal = self::parsePrice($property['precio_venta'] ?? null);
    $precioAdminVal = self::parsePrice($property['precio_admin'] ?? null);
    $rentAmounts = \SCM\Commercial\PropertyWhatsAppText::rentAmounts($property);
    $ivaCanonVal = $rentAmounts['iva'];
    $arriendoTotalVal = $rentAmounts['total'];
    // Qué suma el total, para el rótulo: "canon + IVA + administración". La administración siempre va aparte.
    $totalParts = array_merge(['canon'], $ivaCanonVal > 0 ? ['IVA'] : [], $precioAdminVal > 0 ? ['administración'] : []);
    $totalNote = count($totalParts) > 1 ? implode(' + ', $totalParts) : '';

    $habs = trim((string) ($property['habitaciones'] ?? ''));
    $banos = trim((string) ($property['banos'] ?? ''));
    $parqueaderos = trim((string) ($property['parqueaderos'] ?? $property['parqueadero'] ?? ''));
    $areaConstruida = trim((string) ($property['area_construida'] ?? ''));
    $areaPrivada = trim((string) ($property['area_privada'] ?? ''));
    $areaTerreno = trim((string) ($property['area_terreno'] ?? ''));
    $estrato = trim((string) ($property['estrato'] ?? ''));
    $edad = trim((string) ($property['edad'] ?? ''));
    $matricula = trim((string) ($property['matricula_inmobiliaria'] ?? ''));
    $referencia = trim((string) ($property['referencia_catastral'] ?? ''));
    $usoSueloUrl = trim((string) ($property['uso_suelo_url'] ?? ''));
    $puntoRef = trim((string) ($property['punto_referencia'] ?? ''));

    $propietario = trim((string) ($property['propietario'] ?? ''));
    $idPropietario = trim((string) ($property['id_propietario'] ?? ''));
    $propietarioDoc = trim((string) ($property['propietario_documento'] ?? ''));
    $propietarioCel = trim((string) ($property['propietario_celular'] ?? ''));
    $propietarioCor = trim((string) ($property['propietario_correo'] ?? ''));
    $arrendatario = trim((string) ($property['arrendatario'] ?? ''));
    $funcionario = trim((string) ($property['funcionario_nombre'] ?? $property['funcionario'] ?? ''));
    $funcionarioCel = trim((string) ($property['funcionario_celular'] ?? ''));
    $funcionarioCorreo = trim((string) ($property['funcionario_correo'] ?? ''));

    $llavesUbi = trim((string) ($property['ubicacion_llaves'] ?? ''));
    $llavesDonde = trim((string) ($property['en_donde_estan_las_llaves'] ?? ''));
    $llavesContacto = trim((string) ($property['contacto_llaves'] ?? ''));
    $llavesTel = trim((string) ($property['telefono_contacto_llaves'] ?? ''));

    $interioresList = self::parseFeatureList($property['interiores'] ?? '');
    $exterioresList = self::parseFeatureList($property['exteriores'] ?? '');
    $zonasSocialesList = self::parseFeatureList($property['zonas_sociales'] ?? '');
    $alrededoresList = self::parseFeatureList($property['alrededores'] ?? '');
    $amenitiesMap = is_array($property['amenities_map'] ?? null) ? $property['amenities_map'] : [];
    $hasAnyFeatures = !empty($interioresList) || !empty($exterioresList) || !empty($zonasSocialesList) || !empty($alrededoresList);

    $descripcion = trim((string) ($property['descripcion'] ?? ''));
    $mapsUrl = trim((string) ($property['ubicacion_google_maps'] ?? ''));

    $portalUrl = "https://sucasainmobiliaria.com.co/inmuebles/inmueble-{$codigo}";

    ob_start();
?>
    <!-- Modal Header -->
    <header class="px-6 py-5 border-b border-surface-container flex items-center justify-between gap-4 bg-surface-container-low/40">
      <div class="flex items-center gap-3 flex-wrap">
        <div class="w-10 h-10 rounded-xl bg-primary/10 text-primary flex items-center justify-center font-bold text-sm">
          #<?php echo esc_html($codigo); ?>
        </div>
        <div>
          <div class="flex items-center gap-2 flex-wrap">
            <h2 class="text-lg sm:text-xl font-bold text-on-surface" id="commercial-property-detail-title">
              <?php echo esc_html($tipo); ?> · Código #<?php echo esc_html($codigo); ?>
            </h2>
            <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-emerald-100 text-emerald-800">
              <?php echo esc_html($estado); ?>
            </span>
            <?php if ($tipoNegocio !== ''): ?>
              <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface">
                <?php echo esc_html($tipoNegocio); ?>
              </span>
            <?php endif; ?>
          </div>
          <p class="text-xs text-secondary mt-0.5">
            <?php echo esc_html(implode(' · ', array_filter([$barrio, $ciudad, $copropiedad]))); ?>
          </p>
        </div>
      </div>

      <div class="flex items-center gap-2 shrink-0">
        <?php echo self::renderPropertyWhatsAppButton($property, 'w-8 h-8 rounded-xl bg-surface-container hover:bg-surface-container-high text-on-surface transition-all cursor-pointer flex items-center justify-center active:scale-95'); ?>
        <a href="<?php echo esc_url($portalUrl); ?>" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container hover:bg-surface-container-high text-on-surface text-xs font-semibold transition-all cursor-pointer">
          <span class="material-symbols-outlined text-[16px]">open_in_new</span>
          <span class="hidden sm:inline">Ver en la página web</span>
        </a>
        <button type="button" class="w-8 h-8 rounded-full bg-surface-container hover:bg-surface-container-high text-on-surface flex items-center justify-center cursor-pointer transition-colors" data-commercial-close-property-detail aria-label="Cerrar modal">
          <span class="material-symbols-outlined text-[18px]">close</span>
        </button>
      </div>
    </header>

    <!-- Modal Scrollable Content -->
    <div class="p-6 overflow-y-auto max-h-[calc(94vh-80px)] space-y-6">
      <!-- Galería de Fotos -->
      <?php if (!empty($galleryUrls) || $coverUrl !== ''): ?>
        <section class="space-y-3" data-commercial-property-gallery>
          <?php $allPhotos = !empty($galleryUrls) ? $galleryUrls : [$coverUrl]; ?>
          <div class="relative w-full aspect-[16/9] max-h-[380px] bg-slate-900 rounded-2xl overflow-hidden shadow-inner flex items-center justify-center">
            <img src="<?php echo esc_url($allPhotos[0]); ?>" alt="Inmueble #<?php echo esc_attr($codigo); ?>" class="w-full h-full object-contain" data-commercial-gallery-featured>
          </div>
          <?php if (count($allPhotos) > 1): ?>
            <div class="flex items-center gap-2 overflow-x-auto pb-2 pt-1">
              <?php foreach ($allPhotos as $idx => $photoUrl): ?>
                <button type="button" class="w-16 h-12 rounded-lg overflow-hidden shrink-0 border-2 transition-all cursor-pointer <?php echo $idx === 0 ? 'border-primary ring-2 ring-primary/30' : 'border-transparent opacity-75 hover:opacity-100'; ?>" data-commercial-gallery-thumb="<?php echo esc_url($photoUrl); ?>">
                  <img src="<?php echo esc_url($photoUrl); ?>" alt="Miniatura <?php echo $idx + 1; ?>" class="w-full h-full object-cover">
                </button>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <!-- Recorrido en Video (si existe) -->
      <?php
        $videoUrl = trim((string) ($property['video'] ?? ''));
        $videoEmbed = self::videoEmbedUrl($videoUrl);
      ?>
      <?php if ($videoUrl !== ''): ?>
        <?php // Acordeón cerrado: el video solo ocupa espacio cuando se quiere ver. ?>
        <details class="group/acc bg-surface-container-low/50 rounded-2xl border border-surface-container" data-commercial-property-video>
          <summary class="flex items-center justify-between gap-3 p-5 cursor-pointer select-none list-none [&::-webkit-details-marker]:hidden">
            <span class="flex items-center gap-2">
              <span class="material-symbols-outlined text-[22px] text-primary">smart_display</span>
              <span>
                <span class="text-[10px] uppercase font-bold text-secondary tracking-wider block">Recorrido en Video</span>
                <span class="text-sm font-bold text-on-surface block">Mira el inmueble por dentro</span>
              </span>
            </span>
            <span class="flex items-center gap-1 text-xs font-semibold text-primary">
              <span class="group-open/acc:hidden">Ver video</span>
              <span class="hidden group-open/acc:inline">Ocultar</span>
              <span class="material-symbols-outlined text-[20px] transition-transform group-open/acc:rotate-180">expand_more</span>
            </span>
          </summary>
          <div class="px-5 pb-5 space-y-3">
          <div class="flex justify-end border-t border-surface-container pt-3">
            <a href="<?php echo esc_url($videoUrl); ?>" target="_blank" rel="noopener noreferrer" class="text-xs text-primary hover:underline flex items-center gap-1 font-semibold">
              <span>Abrir original</span>
              <span class="material-symbols-outlined text-[15px]">open_in_new</span>
            </a>
          </div>
          <div class="relative w-full aspect-[16/9] max-h-[420px] bg-slate-900 rounded-2xl overflow-hidden shadow-inner flex items-center justify-center group/video sicv-video__frame">
            <?php if ($videoEmbed !== ''): ?>
              <button type="button" class="relative w-full h-full flex flex-col items-center justify-center cursor-pointer group-hover/video:scale-[1.01] transition-transform overflow-hidden" data-sicv-video-open data-embed="<?php echo esc_url($videoEmbed); ?>" aria-label="Reproducir video del inmueble #<?php echo esc_attr($codigo); ?>">
                <?php if ($coverUrl !== ''): ?>
                  <img src="<?php echo esc_url($coverUrl); ?>" alt="Portada video" class="absolute inset-0 w-full h-full object-cover opacity-70">
                  <div class="absolute inset-0 bg-gradient-to-t from-slate-950/85 via-slate-900/40 to-transparent"></div>
                <?php else: ?>
                  <div class="absolute inset-0 bg-slate-900"></div>
                <?php endif; ?>
                <div class="relative z-10 flex flex-col items-center gap-2 text-white">
                  <div class="w-16 h-16 rounded-full bg-primary text-white flex items-center justify-center shadow-xl group-hover/video:bg-primary/90 group-hover/video:scale-110 transition-all">
                    <span class="material-symbols-outlined text-[38px] ml-1">play_arrow</span>
                  </div>
                  <strong class="text-base font-bold tracking-wide drop-shadow-md">Reproducir Video</strong>
                  <span class="text-xs text-slate-200"><?php echo esc_html($tipo . ($tipoNegocio !== '' ? " en {$tipoNegocio}" : '')); ?></span>
                </div>
              </button>
            <?php else: ?>
              <a href="<?php echo esc_url($videoUrl); ?>" target="_blank" rel="noopener noreferrer" class="flex flex-col items-center gap-2 text-white hover:text-primary transition-colors p-6 text-center">
                <span class="material-symbols-outlined text-[48px]">play_circle</span>
                <strong class="text-sm font-bold">Ver video del inmueble</strong>
                <span class="text-xs text-secondary/50">Se abrirá en una nueva pestaña</span>
              </a>
            <?php endif; ?>
          </div>
          </div>
        </details>
      <?php endif; ?>

      <!-- 2-Column Grid: Valores y Especificaciones -->
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
        <!-- Bloque 1: Precios y Valores -->
        <div class="bg-surface-container-low/50 p-5 rounded-2xl border border-surface-container space-y-3">
          <div class="flex items-center gap-2 border-b border-surface-container pb-2">
            <span class="material-symbols-outlined text-[20px] text-primary">payments</span>
            <h3 class="text-sm font-bold text-on-surface uppercase tracking-wider">Condiciones Comerciales</h3>
          </div>
          <div class="grid grid-cols-2 gap-3 text-xs">
            <div>
              <span class="text-secondary block">Canon Arriendo:</span>
              <strong class="text-sm text-on-surface"><?php echo $precioArriendoVal > 0 ? esc_html(self::formatPrice($precioArriendoVal)) : 'No aplica'; ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Valor Venta:</span>
              <strong class="text-sm text-on-surface"><?php echo $precioVentaVal > 0 ? esc_html(self::formatPrice($precioVentaVal)) : 'No aplica'; ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Administración:</span>
              <strong class="text-on-surface"><?php echo $precioAdminVal > 0 ? esc_html(self::formatPrice($precioAdminVal)) : 'Sin administración'; ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Tipo Negocio:</span>
              <strong class="text-on-surface"><?php echo esc_html($tipoNegocio !== '' ? $tipoNegocio : 'No especificado'); ?></strong>
            </div>
            <?php if ($ivaCanonVal > 0): ?>
              <?php // Inmueble comercial con propietario responsable de IVA: 19 % sobre el canon, como la web. ?>
              <div class="col-span-2">
                <span class="text-secondary block">IVA del canon (<?php echo (int) \SCM\Commercial\PropertyWhatsAppText::IVA_RATE; ?> %):</span>
                <strong class="text-sm text-on-surface"><?php echo esc_html(self::formatPrice($ivaCanonVal)); ?></strong>
                <span class="text-[11px] text-secondary block">Inmueble comercial con propietario responsable de IVA.</span>
              </div>
            <?php endif; ?>
            <?php if ($precioArriendoVal > 0): ?>
              <?php // Lo que paga el arrendatario cada mes: canon + administración + IVA del canon si aplica. ?>
              <div class="col-span-2 flex items-center justify-between gap-3 rounded-xl bg-primary/10 px-3 py-2.5">
                <span class="text-on-surface font-semibold">Total arriendo mensual<?php echo $totalNote !== '' ? ' (' . esc_html($totalNote) . ')' : ''; ?>:</span>
                <strong class="text-base text-primary"><?php echo esc_html(self::formatPrice($arriendoTotalVal)); ?></strong>
              </div>
            <?php endif; ?>
          </div>
        </div>

        <!-- Bloque 2: Ficha Técnica -->
        <div class="bg-surface-container-low/50 p-5 rounded-2xl border border-surface-container space-y-3">
          <div class="flex items-center gap-2 border-b border-surface-container pb-2">
            <span class="material-symbols-outlined text-[20px] text-primary">straighten</span>
            <h3 class="text-sm font-bold text-on-surface uppercase tracking-wider">Ficha Técnica</h3>
          </div>
          <div class="grid grid-cols-2 sm:grid-cols-3 gap-3 text-xs">
            <div>
              <span class="text-secondary block">Habitaciones:</span>
              <strong class="text-on-surface"><?php echo esc_html($habs !== '' ? $habs : '-'); ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Baños:</span>
              <strong class="text-on-surface"><?php echo esc_html($banos !== '' ? $banos : '-'); ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Parqueaderos:</span>
              <strong class="text-on-surface"><?php echo esc_html($parqueaderos !== '' ? $parqueaderos : '-'); ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Área Construida:</span>
              <strong class="text-on-surface"><?php echo esc_html($areaConstruida !== '' ? "{$areaConstruida} m²" : '-'); ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Área Privada:</span>
              <strong class="text-on-surface"><?php echo esc_html($areaPrivada !== '' ? "{$areaPrivada} m²" : '-'); ?></strong>
            </div>
            <?php $landArea = \SCM\Commercial\Tools\MarketStatsService::number($areaTerreno); if ($landArea > 0 || \SCM\Commercial\PropertyData\PropertyTypeData::hasLand($tipo)): ?>
            <div>
              <span class="text-secondary block">Área de terreno:</span>
              <strong class="text-on-surface"><?php echo esc_html($landArea > 0 ? \SCM\Commercial\PropertyData\PropertyTypeData::measure($landArea) . ' m²' : '-'); ?></strong>
            </div>
            <?php endif; ?>
            <div>
              <span class="text-secondary block">Estrato:</span>
              <strong class="text-on-surface"><?php echo esc_html($estrato !== '' ? $estrato : '-'); ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Edad:</span>
              <strong class="text-on-surface"><?php echo esc_html($edad !== '' ? "{$edad} años" : '-'); ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Copropiedad:</span>
              <strong class="text-on-surface"><?php echo esc_html($copropiedad !== '' ? $copropiedad : '-'); ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Matrícula inmobiliaria:</span>
              <strong class="text-on-surface break-all"><?php echo esc_html($matricula !== '' ? $matricula : '-'); ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Referencia catastral:</span>
              <strong class="text-on-surface break-all"><?php echo esc_html($referencia !== '' ? $referencia : '-'); ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Uso del suelo:</span>
              <?php if ($usoSueloUrl !== ''): ?>
                <a href="<?php echo esc_url($usoSueloUrl); ?>" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 font-bold text-primary hover:underline">
                  <span class="material-symbols-outlined text-[15px]">picture_as_pdf</span>Ver PDF
                </a>
              <?php else: ?>
                <strong class="text-on-surface">-</strong>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>

      <!-- 2-Column Grid: Ubicación & Contactos -->
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
        <!-- Ubicación -->
        <div class="bg-surface-container-low/50 p-5 rounded-2xl border border-surface-container space-y-3">
          <div class="flex items-center gap-2 border-b border-surface-container pb-2">
            <span class="material-symbols-outlined text-[20px] text-primary">pin_drop</span>
            <h3 class="text-sm font-bold text-on-surface uppercase tracking-wider">Ubicación</h3>
          </div>
          <div class="space-y-2 text-xs">
            <div>
              <span class="text-secondary block">Ciudad:</span>
              <strong class="text-on-surface"><?php echo esc_html($ciudad !== '' ? $ciudad : '-'); ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Barrio:</span>
              <strong class="text-on-surface"><?php echo esc_html($barrio !== '' ? $barrio : '-'); ?></strong>
            </div>
            <div>
              <span class="text-secondary block">Dirección:</span>
              <strong class="text-on-surface"><?php echo esc_html($direccion !== '' ? $direccion : '-'); ?></strong>
            </div>
            <div data-commercial-property-physical-address>
              <span class="text-secondary block">Dirección física:</span>
              <strong class="text-on-surface"><?php echo esc_html($direccionFisica !== '' ? $direccionFisica : '-'); ?></strong>
            </div>
            <?php if ($puntoRef !== ''): ?>
              <div>
                <span class="text-secondary block">Punto de Referencia:</span>
                <span class="text-on-surface"><?php echo esc_html($puntoRef); ?></span>
              </div>
            <?php endif; ?>
            <?php if ($mapsUrl !== ''): ?>
              <div class="pt-2">
                <a href="<?php echo esc_url($mapsUrl); ?>" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-surface-container text-primary font-semibold text-xs hover:bg-surface-container-high transition-colors">
                  <span class="material-symbols-outlined text-[16px]">map</span>
                  <span>Ver en Google Maps</span>
                </a>
              </div>
            <?php endif; ?>
          </div>
        </div>

        <!-- Contactos y Gestión -->
        <div class="bg-surface-container-low/50 p-5 rounded-2xl border border-surface-container space-y-3">
          <div class="flex items-center gap-2 border-b border-surface-container pb-2">
            <span class="material-symbols-outlined text-[20px] text-primary">badge</span>
            <h3 class="text-sm font-bold text-on-surface uppercase tracking-wider">Contactos &amp; Asignación</h3>
          </div>
          <div class="space-y-2 text-xs">
            <div>
              <span class="text-secondary block">Consultor/a asignado:</span>
              <strong class="text-on-surface text-sm block"><?php echo esc_html($funcionario !== '' ? $funcionario : 'Sin asignar'); ?></strong>
              <div class="text-xs text-secondary space-y-0.5 mt-1">
                <?php if ($funcionarioCel !== ''): ?>
                  <div><span class="font-medium text-on-surface-variant">Celular:</span> <a href="tel:<?php echo esc_attr($funcionarioCel); ?>" class="text-primary hover:underline font-semibold"><?php echo esc_html($funcionarioCel); ?></a></div>
                <?php endif; ?>
                <?php if ($funcionarioCorreo !== ''): ?>
                  <div><span class="font-medium text-on-surface-variant">Correo:</span> <a href="mailto:<?php echo esc_attr($funcionarioCorreo); ?>" class="text-primary hover:underline"><?php echo esc_html($funcionarioCorreo); ?></a></div>
                <?php endif; ?>
              </div>
            </div>
            <div class="pt-2 border-t border-surface-container space-y-1">
              <span class="text-secondary block">Propietario / Dueño:</span>
              <strong class="text-on-surface text-sm block"><?php echo esc_html($propietario !== '' ? $propietario : 'No especificado'); ?></strong>
              <div class="text-xs text-secondary space-y-0.5">
                <?php if ($propietarioDoc !== ''): ?>
                  <div><span class="font-medium text-on-surface-variant">Documento:</span> <?php echo esc_html($propietarioDoc); ?></div>
                <?php endif; ?>
                <?php if ($propietarioCel !== ''): ?>
                  <div><span class="font-medium text-on-surface-variant">Celular:</span> <a href="tel:<?php echo esc_attr($propietarioCel); ?>" class="text-primary hover:underline font-semibold"><?php echo esc_html($propietarioCel); ?></a></div>
                <?php endif; ?>
                <?php if ($propietarioCor !== ''): ?>
                  <div><span class="font-medium text-on-surface-variant">Correo:</span> <a href="mailto:<?php echo esc_attr($propietarioCor); ?>" class="text-primary hover:underline"><?php echo esc_html($propietarioCor); ?></a></div>
                <?php endif; ?>
                <?php if ($idPropietario !== ''): ?>
                  <div class="text-[11px] opacity-75">ID Propietario: #<?php echo esc_html($idPropietario); ?></div>
                <?php endif; ?>
              </div>
            </div>
            <?php if ($arrendatario !== ''): ?>
              <div class="pt-1 border-t border-surface-container">
                <span class="text-secondary block">Arrendatario:</span>
                <strong class="text-on-surface"><?php echo esc_html($arrendatario); ?></strong>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Bloque de Gestión de Llaves (Diseño Exacto Tarjeta LLAVES) -->
      <?php if ($llavesUbi !== '' || $llavesDonde !== '' || $llavesContacto !== '' || $llavesTel !== ''): ?>
        <div class="bg-[#fefce8] border border-[#fef08a] rounded-2xl p-5 shadow-xs space-y-4">
          <div class="flex items-center gap-1.5 text-amber-700 font-bold text-xs uppercase tracking-wider">
            <span class="material-symbols-outlined text-[18px] text-amber-600">info</span>
            <span>LLAVES</span>
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div class="space-y-3">
              <div>
                <span class="text-[10px] font-bold text-amber-700 uppercase tracking-wider block">UBICACIÓN</span>
                <span class="text-sm font-bold text-on-surface"><?php echo esc_html($llavesUbi !== '' ? $llavesUbi : 'Sin dato'); ?></span>
              </div>
              <div>
                <span class="text-[10px] font-bold text-amber-700 uppercase tracking-wider block">CONTACTO</span>
                <span class="text-sm font-bold text-on-surface"><?php echo esc_html($llavesContacto !== '' ? $llavesContacto : 'Sin dato'); ?></span>
              </div>
              <div>
                <span class="text-[10px] font-bold text-amber-700 uppercase tracking-wider block">TELÉFONO</span>
                <?php if ($llavesTel !== ''): ?>
                  <a href="tel:<?php echo esc_attr($llavesTel); ?>" class="text-sm font-bold text-on-surface hover:text-amber-800 underline decoration-amber-400 block"><?php echo esc_html($llavesTel); ?></a>
                <?php else: ?>
                  <span class="text-sm font-bold text-on-surface">Sin dato</span>
                <?php endif; ?>
              </div>
            </div>
            <div>
              <span class="text-[10px] font-bold text-amber-700 uppercase tracking-wider block">LUGAR</span>
              <span class="text-sm font-bold text-on-surface"><?php echo esc_html($llavesDonde !== '' ? $llavesDonde : 'Sin dato'); ?></span>
            </div>
          </div>
        </div>
      <?php endif; ?>

      <!-- Destacados y portales (solo consulta): con la vista Inmuebles -->
      <?php if ($highlights): ?>
      <?php
        $activePortals = is_array($property['active_portals'] ?? null) ? $property['active_portals'] : [];
        $pendingRequests = is_array($property['pending_requests'] ?? null) ? $property['pending_requests'] : [];
        $history = is_array($property['highlight_history'] ?? null) ? $property['highlight_history'] : [];
        $isPrem = ($property['promocion_premium'] ?? '') === 'Si';
      ?>
      <div class="bg-surface-container-low/50 p-5 rounded-2xl border border-surface-container space-y-4">
        <div class="flex items-center justify-between border-b border-surface-container pb-2 flex-wrap gap-2">
          <div class="flex items-center gap-2">
            <span class="material-symbols-outlined text-[20px] text-amber-500">star</span>
            <div>
              <h3 class="text-sm font-bold text-on-surface uppercase tracking-wider">Destacados en portales</h3>
              <p class="text-[11px] text-secondary">Para destacar o liberar, usa los botones de la tarjeta del inmueble.</p>
            </div>
          </div>
          <?php if ($isPrem): ?>
            <div class="flex items-center gap-2">
              <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-xl text-xs font-semibold bg-amber-500 text-white shadow-xs">
                <span class="material-symbols-outlined text-[16px]">verified</span>
                <span>Inmueble Premium</span>
              </span>
            </div>
          <?php endif; ?>
        </div>

        <!-- Productos Activos -->
        <div class="space-y-2">
          <span class="text-xs font-semibold text-secondary uppercase tracking-wider block">Portales Activos:</span>
          <?php if ($activePortals === []): ?>
            <div class="text-xs text-secondary bg-surface-container-lowest p-3 rounded-xl border border-surface-container">
              Este inmueble no tiene productos destacados activos actualmente en portales.
            </div>
          <?php else: ?>
            <div class="flex flex-wrap gap-2">
              <?php foreach ($activePortals as $ap): ?>
                <?php
                  $pKey = is_array($ap) ? (string) ($ap['key'] ?? '') : (string) $ap;
                  $pLabel = is_array($ap) ? (string) ($ap['label'] ?? '') : (CommercialPropertiesRepository::PORTALS[$pKey]['label'] ?? $pKey);
                  if ($pKey === '') continue;
                ?>
                <div class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-xs font-semibold shadow-2xs">
                  <span class="material-symbols-outlined text-[16px] text-amber-600">star</span>
                  <span class="font-bold"><?php echo esc_html($pLabel); ?></span>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>

        <?php if ($pendingRequests !== []): ?>
        <!-- Solicitudes pendientes: se piden y se cancelan desde la tarjeta del inmueble y Mis solicitudes de destacado -->
        <div class="space-y-2">
          <span class="text-xs font-semibold text-secondary uppercase tracking-wider block">Solicitudes pendientes:</span>
          <div class="flex flex-wrap gap-2">
            <?php foreach ($pendingRequests as $pendingRequest): ?>
              <span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container text-on-surface text-xs font-semibold">
                <span class="material-symbols-outlined text-[16px] text-primary">hourglass_top</span>
                <span><?php echo esc_html((string) (CommercialPropertiesRepository::PORTALS[(string) ($pendingRequest['portal'] ?? '')]['label'] ?? ($pendingRequest['portal'] ?? ''))); ?></span>
                <span class="font-normal text-secondary">· <?php echo esc_html(trim((string) ($pendingRequest['solicitado_por_nombre'] ?? ''))); ?></span>
              </span>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>

        <!-- Historial de Destacados -->
        <?php if (!empty($history)): ?>
          <div class="pt-3 border-t border-surface-container space-y-2">
            <span class="text-xs font-semibold text-secondary uppercase tracking-wider block">Historial de Destacados (<?php echo count($history); ?>):</span>
            <div class="overflow-x-auto rounded-xl border border-surface-container">
              <table class="w-full text-left text-xs border-collapse">
                <thead class="bg-surface-container-low text-secondary font-semibold">
                  <tr>
                    <th class="p-2.5">Fecha</th>
                    <th class="p-2.5">Tipo</th>
                    <th class="p-2.5">Observación</th>
                    <th class="p-2.5">Funcionario</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-surface-container bg-surface-container-lowest">
                  <?php foreach ($history as $h): ?>
                    <?php
                      $hDate = !empty($h['cct_created']) ? date('d/m/Y H:i', strtotime((string) $h['cct_created'])) : (!empty($h['fecha']) ? date('d/m/Y', (int) $h['fecha']) : 'Sin fecha');
                    ?>
                    <tr>
                      <td class="p-2.5 whitespace-nowrap text-secondary"><?php echo esc_html($hDate); ?></td>
                      <td class="p-2.5"><span class="px-2 py-0.5 rounded-md bg-surface-container text-on-surface font-medium text-[11px]"><?php echo esc_html($h['tipo_reporte'] ?? 'Actividad'); ?></span></td>
                      <td class="p-2.5 text-on-surface"><?php echo esc_html($h['observacion'] ?? '-'); ?></td>
                      <td class="p-2.5 whitespace-nowrap text-secondary font-medium"><?php echo esc_html($h['funcionario'] ?? '-'); ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <!-- Amenidades y Características -->
      <?php if ($hasAnyFeatures): ?>
        <div class="bg-surface-container-low/50 p-5 rounded-2xl border border-surface-container space-y-4">
          <div class="flex items-center gap-2 border-b border-surface-container pb-2">
            <span class="material-symbols-outlined text-[20px] text-primary">interests</span>
            <h3 class="text-sm font-bold text-on-surface uppercase tracking-wider">Amenidades y Características</h3>
          </div>
          <div class="grid grid-cols-1 md:grid-cols-2 gap-5 text-xs">
            <?php
              $featureSections = [
                ['title' => 'Interiores', 'icon' => 'chair', 'items' => $interioresList],
                ['title' => 'Exteriores', 'icon' => 'deck', 'items' => $exterioresList],
                ['title' => 'Zonas Sociales', 'icon' => 'pool', 'items' => $zonasSocialesList],
                ['title' => 'Alrededores', 'icon' => 'storefront', 'items' => $alrededoresList],
              ];
            ?>
            <?php foreach ($featureSections as $section): ?>
              <?php if (!empty($section['items'])): ?>
                <div class="space-y-2">
                  <div class="flex items-center gap-1.5 font-semibold text-secondary text-xs uppercase tracking-wider">
                    <span class="material-symbols-outlined text-[16px] text-primary"><?php echo esc_html($section['icon']); ?></span>
                    <span><?php echo esc_html($section['title']); ?> (<?php echo count($section['items']); ?>):</span>
                  </div>
                  <div class="flex flex-wrap gap-1.5">
                    <?php foreach ($section['items'] as $item): ?>
                      <?php
                        $iconSvg = $amenitiesMap[$item] ?? $amenitiesMap[mb_strtolower($item)] ?? null;
                      ?>
                      <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-xl bg-surface-container text-on-surface font-medium border border-outline-variant/30 text-[11px] shadow-2xs hover:bg-surface-container-high transition-colors">
                        <?php if ($iconSvg !== null && $iconSvg !== ''): ?>
                          <span class="w-4 h-4 shrink-0 flex items-center justify-center text-primary [&>svg]:w-3.5 [&>svg]:h-3.5 [&>svg]:max-w-none [&>svg]:inline-block" aria-hidden="true">
                            <?php echo $iconSvg; ?>
                          </span>
                        <?php else: ?>
                          <span class="material-symbols-outlined text-[14px] text-primary/70 shrink-0" aria-hidden="true">check_circle</span>
                        <?php endif; ?>
                        <span><?php echo esc_html($item); ?></span>
                      </span>
                    <?php endforeach; ?>
                  </div>
                </div>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>

      <!-- Descripción Completa -->
      <?php if ($descripcion !== ''): ?>
        <div class="bg-surface-container-low/50 p-5 rounded-2xl border border-surface-container space-y-2">
          <div class="flex items-center gap-2 border-b border-surface-container pb-2">
            <span class="material-symbols-outlined text-[20px] text-primary">description</span>
            <h3 class="text-sm font-bold text-on-surface uppercase tracking-wider">Descripción del Inmueble</h3>
          </div>
          <div class="text-xs text-on-surface leading-relaxed whitespace-pre-line">
            <?php echo nl2br(esc_html($descripcion)); ?>
          </div>
        </div>
      <?php endif; ?>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /**
   * Render pagination controls for the Inmuebles grid.
   *
   * @param array<string,mixed> $filters
   * @param array<string,mixed> $pagination
   */
  /**
   * Tarjeta del inmueble: su última actualización y, si es público, si está al día, por vencer o vencido
   * (CommercialPropertiesRepository::attachUpdateState). '' si no hay fecha.
   * @param array<string,mixed> $row
   */
  private static function renderPropertyUpdateNote(array $row): string
  {
    $update = is_array($row['ultima_actualizacion'] ?? null) ? $row['ultima_actualizacion'] : null;
    if ($update === null) {
      return '';
    }
    // Si nunca se ha actualizado, el plazo cuenta desde la publicación (o desde el último cambio del registro).
    $label = ['fecha_actualizacion' => 'Última actualización', 'fecha_publicacion' => 'Publicado, sin actualizar desde', 'cct_modified' => 'Último cambio', 'cct_created' => 'Registrado'][$update['column']] ?? 'Última actualización';
    $state = is_array($update['estado'] ?? null) ? $update['estado'] : null;
    $pill = '';
    if ($state !== null) {
      $left = (int) $state['max'] - (int) $state['days'];
      $days = static fn(int $count): string => $count . ($count === 1 ? ' día' : ' días');
      [$class, $text] = match ($state['status']) {
        'vencido' => ['bg-error-container text-on-error-container', $left === 0 ? 'Vencido hoy' : 'Vencido hace ' . $days(-$left)],
        'alerta' => ['bg-primary-container text-on-surface', 'Vence en ' . $days($left)],
        default => ['bg-surface-container text-on-surface', 'Al día'],
      };
      $pill = '<span class="px-2 py-0.5 rounded-full text-[11px] font-bold whitespace-nowrap ' . $class . '" title="' . esc_attr('Lleva ' . $days((int) $state['days']) . '; el plazo es de ' . $days((int) $state['max'])) . '">' . esc_html($text) . '</span>';
    }
    return '<div class="mx-4 mb-2.5 flex flex-wrap items-center justify-between gap-1.5 text-[11px] text-secondary" data-commercial-property-updated="' . esc_attr((string) ($state['status'] ?? '')) . '">'
      . '<span class="inline-flex items-center gap-1"><span class="material-symbols-outlined text-[15px] text-primary" aria-hidden="true">event</span><span>' . esc_html($label) . ' <b class="text-on-surface">' . esc_html(date('Y-m-d', (int) $update['timestamp'])) . '</b></span></span>'
      . $pill . '</div>';
  }

  private static function renderPropertyPagination(array $filters, array $pagination, string $baseUrl): string
  {
    $page = (int) ($pagination['page'] ?? 1);
    $totalPages = (int) ($pagination['total_pages'] ?? 1);
    $totalItems = (int) ($pagination['total_items'] ?? 0);
    $from = (int) ($pagination['from'] ?? 0);
    $to = (int) ($pagination['to'] ?? 0);

    if ($totalPages <= 1) {
      return '';
    }

    ob_start();
?>
    <nav class="flex flex-col sm:flex-row items-center justify-between gap-4 pt-4 border-t border-surface-container" aria-label="Paginación de inmuebles">
      <div class="text-xs text-secondary font-medium">
        Mostrando <strong><?php echo esc_html((string) $from); ?></strong> a <strong><?php echo esc_html((string) $to); ?></strong> de <strong><?php echo esc_html(number_format($totalItems)); ?></strong> inmuebles
      </div>

      <div class="flex items-center gap-1.5 flex-wrap">
        <!-- Anterior -->
        <?php if ($page > 1): ?>
          <a href="<?php echo esc_url(self::url($baseUrl, array_merge($filters, ['tab' => 'inmuebles', 'page' => $page - 1]))); ?>" data-commercial-tab="inmuebles" class="px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold transition-colors cursor-pointer flex items-center gap-1">
            <span class="material-symbols-outlined text-[16px]">chevron_left</span>
            <span class="hidden sm:inline">Anterior</span>
          </a>
        <?php endif; ?>

        <!-- Páginas numéricas -->
        <?php
          $start = max(1, $page - 2);
          $end = min($totalPages, $page + 2);
          if ($start > 1) {
            echo '<a href="' . esc_url(self::url($baseUrl, array_merge($filters, ['tab' => 'inmuebles', 'page' => 1]))) . '" data-commercial-tab="inmuebles" class="w-8 h-8 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold transition-colors flex items-center justify-center cursor-pointer">1</a>';
            if ($start > 2) {
              echo '<span class="text-xs text-secondary px-1">…</span>';
            }
          }
          for ($i = $start; $i <= $end; $i++) {
            $isCur = $i === $page;
            $btnClass = $isCur ? 'bg-primary text-white font-bold shadow-xs' : 'bg-surface-container-low hover:bg-surface-container text-on-surface font-semibold';
            echo '<a href="' . esc_url(self::url($baseUrl, array_merge($filters, ['tab' => 'inmuebles', 'page' => $i]))) . '" data-commercial-tab="inmuebles" class="w-8 h-8 rounded-xl text-xs transition-colors flex items-center justify-center cursor-pointer ' . $btnClass . '">' . $i . '</a>';
          }
          if ($end < $totalPages) {
            if ($end < $totalPages - 1) {
              echo '<span class="text-xs text-secondary px-1">…</span>';
            }
            echo '<a href="' . esc_url(self::url($baseUrl, array_merge($filters, ['tab' => 'inmuebles', 'page' => $totalPages]))) . '" data-commercial-tab="inmuebles" class="w-8 h-8 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold transition-colors flex items-center justify-center cursor-pointer">' . $totalPages . '</a>';
          }
        ?>

        <!-- Siguiente -->
        <?php if ($page < $totalPages): ?>
          <a href="<?php echo esc_url(self::url($baseUrl, array_merge($filters, ['tab' => 'inmuebles', 'page' => $page + 1]))); ?>" data-commercial-tab="inmuebles" class="px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold transition-colors cursor-pointer flex items-center gap-1">
            <span class="hidden sm:inline">Siguiente</span>
            <span class="material-symbols-outlined text-[16px]">chevron_right</span>
          </a>
        <?php endif; ?>
      </div>
    </nav>
<?php
    return (string) ob_get_clean();
  }

  /** Ícono y ayuda de cada subpestaña de Promoción en el menú de escritorio (el móvil usa solo SUBVIEWS). */
  private const PROMOTION_MENU = [
    'analitica_web' => ['monitoring', 'Visitas, campañas y medios del sitio'],
    'atribucion' => ['ads_click', 'Campañas, lo que costaron y los negocios que dejaron'],
    'segmentos' => ['groups', 'Grupos de personas guardados y cuántas son hoy'],
    'actividad_portales' => ['login', 'Ingresos y menús de los portales de clientes'],
    'destacados_portales' => ['star', 'Activar solicitudes, cupos por persona y Premium'],
    'dashboard_portales' => ['dashboard', 'Panel de portales: publicación y sincronización'],
    'material_pop' => ['inventory_2', 'Existencias, entregas y movimientos de souvenirs'],
    'redes_sociales' => ['share', 'Instagram, Facebook, YouTube, TikTok y publicidad'],
    'banco_piezas' => ['palette', 'Artes de marca, su estado e impacto'],
    'fichas_funcionarios' => ['badge', 'Imagen de cada funcionario para los clientes'],
    'videos_inmuebles' => ['movie', 'Portada y cierre de los videos de inmuebles'],
    'banner_revista' => ['newspaper', 'Banner de los correos y link de la revista'],
  ];

  /** Ícono y ayuda de cada subpestaña de Notificaciones en el menú de escritorio. */
  /** Reportes comerciales: ícono, descripción del menú y del encabezado de cada subpestaña. */
  private const REPORT_MENU = [
    'mis_reportes' => ['assignment_ind', 'Tus reportes, su cobro y tus cuentas', 'Tus reportes comerciales: los que faltan por cobrar, los que están en cobro, los pagados y tus cuentas de cobro.'],
    'reportes_consolidado' => ['summarize', 'Reportes del equipo por exportar y pagar', 'Reportes de todo el equipo por exportar, pendientes de pago y pagados. Corrige valores y marca pagos.'],
    'cuentas_cobro' => ['request_quote', 'Cuentas de cobro de los funcionarios', 'Cuentas de cobro comerciales creadas por los funcionarios: revisa su detalle, descárgalas y márcalas como pagadas.'],
    'mis_reportes_avisos' => ['signpost', 'Tus retoques de aviso por cobrar', 'Tus reportes de retoques de aviso: crea la cuenta de cobro (PDF y Excel) con los que vas a cobrar y sigue los que están en cobro y pagados.'],
    'reportes_avisos' => ['fact_check', 'Retoques de aviso del equipo por pagar', 'Reportes de avisos de todo el equipo y sus cuentas de cobro: paga las cuentas completas o marca pagados los pendientes con el nombre de quien autoriza.'],
    'comisiones_arriendo' => ['key', 'Comisión por primer arriendo', 'Inmuebles arrendados por primera vez y la comisión de su captador: los que faltan por cobrar, los cobrados y los que ya se pagaron. Marca los ya pagados para que no se cobren dos veces.'],
    'videos_youtube' => ['smart_display', 'Videos publicados por día y por funcionario', 'Videos de inmuebles que el panel publicó en el canal de YouTube (creados en el estudio o ya hechos): cuántos se suben cada día y quién los sube.'],
    'motivos_cierre' => ['fact_check', 'Por qué se cierran y desisten los negocios', 'Por qué se cierran, se desisten y se postergan las tareas de arriendo, venta y captación, y por qué se rechazan o desisten los estudios: motivos más frecuentes, por negocio y por funcionario, para saber en qué mejorar.'],
    'presupuesto_resultado' => ['monitoring', 'Metas y ejecución de la empresa y por funcionario', 'Metas y ejecución de toda la empresa o de cada funcionario, con las cifras de Reportes: el mes, lo acumulado del año y el año completo, mes a mes y las metas de cada mes.'],
  ];

  /**
   * Grupos del menú Reportes e informes: cada uno abre sus subpestañas (cada grupo con sus cuentas de cobro) y la página
   * muestra las de su grupo como pestañas. Clave => [título, ícono, descripción, subpestañas].
   */
  public const REPORT_GROUPS = [
    'comerciales' => ['Reportes comerciales', 'receipt_long', 'Reportes del equipo y sus cuentas de cobro', ['reportes_consolidado', 'cuentas_cobro']],
    'avisos' => ['Reportes de avisos', 'signpost', 'Retoques de aviso del equipo y sus cuentas de cobro', ['reportes_avisos']],
    // Comisiones de arriendo va sola (una entrada directa), no dentro de Informes.
    'comisiones' => ['Comisiones de arriendo', 'key', 'Comisión por primer arriendo', ['comisiones_arriendo']],
    'informes' => ['Informes', 'insights', 'Metas, videos y motivos de cierre', ['presupuesto_resultado', 'videos_youtube', 'motivos_cierre']],
  ];

  /** Tablero externo de reportes gerenciales: se abre en otra pestaña desde Reportes e informes (permiso reportes_gerenciales). */
  public const MANAGEMENT_REPORTS_URL = 'https://reportes-gerenciales-skc.netlify.app/dashboard/informe-anual';

  /** Enlace a los reportes gerenciales: el año en curso (Bogotá) y Precaptaciones, si no se piden otros. */
  public static function managementReportsUrl(?int $now = null, mixed $year = '', mixed $activity = ''): string
  {
    $year = is_string($year) && preg_match('/^20\d{2}$/D', $year) === 1 ? $year : (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new \DateTimeZone('America/Bogota'))->format('Y');
    $activity = is_string($activity) ? mb_substr(trim($activity), 0, 120) : '';
    return self::MANAGEMENT_REPORTS_URL . '?' . http_build_query(['anio' => $year, 'actividad' => $activity !== '' ? $activity : 'Precaptaciones']);
  }

  /**
   * Lo que abre el botón: una página del panel que firma el enlace con el funcionario de la sesión al hacer clic
   * (`public/reportes-gerenciales.php`), para que Reportes muestre lo que ve su cargo.
   */
  public static function managementReportsEntryUrl(): string
  {
    return (defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '') . '/reportes-gerenciales.php';
  }

  /** @param CommercialAccessPolicy|null $policy */
  public static function canSeeManagementReports($policy): bool
  {
    return $policy instanceof CommercialAccessPolicy && $policy->canAct('reportes_gerenciales');
  }

  /** Subpestañas de reportes que van sueltas, de primeras en el menú y sin grupo (sin pestañas en su página). */
  public const REPORT_STANDALONE = ['mis_reportes', 'mis_reportes_avisos'];

  /**
   * Grupos que en el menú son una sola entrada (sin desplegar): abren su primera subpestaña y las demás (Cuentas de
   * cobro) quedan como pestañas de la página. Los avisos ya traen sus cuentas de cobro dentro de Reportes de avisos.
   */
  public const REPORT_DIRECT_GROUPS = ['comerciales', 'avisos'];

  /** @param array<int,string> $subs */
  public static function reportGroupIsDirect(string $group, array $subs): bool
  {
    return in_array($group, self::REPORT_DIRECT_GROUPS, true) || count($subs) === 1;
  }

  /** Grupo de REPORT_GROUPS de una subpestaña de reportes: '' si va suelta; las que no tengan grupo van en Informes. */
  public static function reportGroupOf(string $sub): string
  {
    if (in_array($sub, self::REPORT_STANDALONE, true)) {
      return '';
    }
    foreach (self::REPORT_GROUPS as $group => $definition) {
      if (in_array($sub, $definition[3], true)) {
        return $group;
      }
    }
    return 'informes';
  }

  /**
   * Subpestañas de reportes que el cargo puede abrir, por grupo y en el orden del menú (solo los grupos con alguna).
   * @param CommercialAccessPolicy|null $policy
   * @return array<string,array<int,string>>
   */
  public static function allowedReportGroups($policy): array
  {
    $groups = [];
    foreach (array_keys(CommercialAccessPolicy::SUBVIEWS['reportes_comerciales']) as $sub) {
      if (in_array($sub, self::REPORT_STANDALONE, true) || ($policy instanceof CommercialAccessPolicy && !$policy->canSubview('reportes_comerciales', $sub))) {
        continue;
      }
      $groups[self::reportGroupOf($sub)][] = $sub;
    }
    $ordered = [];
    foreach (array_keys(self::REPORT_GROUPS) as $group) {
      if (!empty($groups[$group])) {
        // En el orden del grupo y luego las que no tengan grupo propio (caen en Informes).
        $listed = array_values(array_intersect(self::REPORT_GROUPS[$group][3], $groups[$group]));
        $ordered[$group] = array_merge($listed, array_values(array_diff($groups[$group], $listed)));
      }
    }
    return $ordered;
  }

  /**
   * Subpestañas sueltas (REPORT_STANDALONE) que el cargo puede abrir.
   * @param CommercialAccessPolicy|null $policy
   * @return array<int,string>
   */
  public static function allowedStandaloneReports($policy): array
  {
    $allowed = [];
    foreach (self::REPORT_STANDALONE as $sub) {
      if (!$policy instanceof CommercialAccessPolicy || $policy->canSubview('reportes_comerciales', $sub)) {
        $allowed[] = $sub;
      }
    }
    return $allowed;
  }

  private const NOTIFICATION_MENU = [
    'enviar_notificaciones' => ['send', 'WhatsApp, correo o SMS a contactos puntuales'],
    'campanas' => ['campaign', 'A listas completas, por lotes y con informe por campaña'],
    'plantillas_correo' => ['draft', 'Correos diseñados para las campañas'],
    'bajas' => ['do_not_disturb_on', 'Quién no quiere publicidad y hasta cuándo'],
  ];

  /**
   * Menú Promoción por grupos. Destacados en portales va en Inmuebles › Destacados (HighlightsAdminView::links); aquí solo
   * sale para el cargo que no tiene el menú Inmuebles.
   */
  private const PROMOTION_GROUPS = [
    'Resultados' => ['atribucion', 'segmentos', 'analitica_web', 'redes_sociales', 'actividad_portales'],
    'Portales inmobiliarios' => ['dashboard_portales', 'destacados_portales'],
    'Piezas y material' => ['banco_piezas', 'videos_inmuebles', 'banner_revista', 'fichas_funcionarios', 'material_pop'],
  ];
  private const PROMOTION_COLUMNS = [['Resultados', 'Portales inmobiliarios'], ['Piezas y material']];

  /** Grupos de Promoción con lo que el cargo puede abrir. @param mixed $policy @return array<string,array<string,string>> título => clave => nombre */
  private static function promotionGroups($policy): array
  {
    $labels = CommercialAccessPolicy::SUBVIEWS['promocion'];
    $groups = [];
    foreach (self::PROMOTION_GROUPS as $title => $keys) {
      foreach ($keys as $key) {
        if ($policy instanceof CommercialAccessPolicy && (!$policy->canSubview('promocion', $key) || ($key === 'destacados_portales' && $policy->canView('inmuebles')))) {
          continue;
        }
        $groups[$title][$key] = $labels[$key];
      }
    }
    return $groups;
  }

  /** @return array{0:string,1:string} Ícono y ayuda; una subpestaña nueva sin entrada usa el ícono del grupo. */
  private static function promotionMenu(string $key): array
  {
    return self::PROMOTION_MENU[$key] ?? ['campaign', ''];
  }

  /** Acciones de la configuración de accesos, agrupadas por módulo. Toda acción de CommercialAccessPolicy::ACTIONS va en un grupo. */
  private const PERMISSION_ACTION_GROUPS = [
    'Reportes comerciales' => ['reportes_pagar', 'reportes_editar_valor', 'reportes_crear_manual', 'avisos_pagar', 'avisos_eliminar', 'reportes_gerenciales'],
    'Tareas' => ['ver_ticket', 'responder', 'agregar_nota', 'seguimiento', 'postergar', 'activar', 'cerrar', 'cambiar_estado', 'reasignar', 'seguimiento_supervisar', 'ficha_cliente', 'calificacion_exceptuar', 'origen_corregir', 'referido_verificar', 'recuperacion_registrar', 'ofertas_compra', 'captacion_revisar', 'tarea_editar_datos', 'tarea_agendar', 'tarea_analisis', 'tarea_exportar', 'respuestas_guia_editar', 'historial_editar'],
    'Calendario' => ['calendario_crear_pasado'],
    'Notificaciones' => ['enviar_notificacion', 'eliminar_notificacion', 'campanas_enviar', 'campanas_eliminar', 'plantillas_editar', 'contacto_gestionar'],
    'Llamadas' => ['llamadas_crear', 'llamadas_editar', 'llamadas_tarea', 'llamadas_eliminar', 'comisionista_verificar', 'descarte_aprobar'],
    'Cotizaciones' => ['cotizacion_crear', 'cotizacion_autorizar'],
    'Estudios de aseguradora' => ['estudio_crear', 'estudio_responder', 'estudio_desistir'],
    'Contratos de mandato' => ['mandato_crear', 'mandato_inmueble_arrendado', 'mandato_enviar_revision', 'mandato_responder_observaciones', 'mandato_enviar_firma', 'mandato_hoja_cierre'],
    'Precaptación' => ['precaptacion_crear', 'precaptacion_editar', 'precaptacion_ticket', 'precaptacion_catalogos'],
    'Club PPH' => ['pph_registrar', 'pph_editar', 'pph_conjuntos', 'pph_revisar'],
    'Inmuebles y avisos' => ['ingresar_inmueble', 'inmueble_multimedia', 'inmueble_cambiar_estado', 'inmueble_ver_historial', 'inmueble_transferir', 'inmueble_editar', 'inmueble_eliminar_adelantado', 'inmueble_eliminar', 'inmueble_actualizar', 'inmueble_publicar', 'inmueble_precio_atipico', 'inmueble_despublicar', 'propietario_avisar', 'propietario_aprobar', 'venta_revisar', 'terreno_validar', 'calidad_captacion', 'calidad_mercadeo', 'destacados_gestionar', 'registrar_aviso', 'editar_actor'],
    'Herramientas' => ['mercado_vista_completa', 'aseo_vista_interna', 'rentabilidad_equipo', 'zonas_homologar', 'rutas_editar', 'plan_estrategico_editar'],
    'Promoción' => ['atribucion_gestionar', 'segmentos_gestionar', 'promocion_ver_ip', 'destacados_administrar', 'pop_gestionar', 'pop_anular', 'pop_ver_costos', 'redes_ver_inversion', 'redes_sincronizar', 'piezas_gestionar', 'piezas_archivar', 'fichas_gestionar', 'videos_editar', 'videos_publicar_youtube', 'banner_editar'],
  ];

  /** @param array<int,string> $employeeCargoIds */
  private static function renderPermissions(CommercialAccessPolicy $policy, array $employeeCargoIds = []): string
  {
    $permissions = $policy->permissions();
    $cargos = $policy->cargoOptions();
    $adminCargoIds = array_flip($policy->adminCargoIds());
    $reportCargoSet = array_flip($policy->reportCargoIds());
    $employeeCargoSet = array_flip(array_values(array_unique(array_filter(array_map(
      static fn($id): string => trim((string) $id),
      $employeeCargoIds
    ), static fn(string $id): bool => $id !== ''))));

    ob_start();
?>
    <div class="fixed inset-0 z-50 items-center justify-center p-4 bg-inverse-surface/60 backdrop-blur-sm commercial-modal" id="commercial-permissions-modal" role="dialog" aria-modal="true" aria-labelledby="commercial-permissions-title" aria-hidden="true">
      <div class="bg-surface-container-lowest rounded-2xl shadow-2xl w-full max-w-4xl max-h-[88vh] overflow-hidden flex flex-col relative" role="document">
        <div class="p-space-lg bg-surface-container-low flex items-center justify-between border-b border-surface-container">
          <div>
            <span class="font-label-sm text-secondary uppercase font-semibold">Configuración de Accesos</span>
            <h2 class="font-headline-sm text-headline-sm text-on-surface" id="commercial-permissions-title">Visibilidad y Acciones por Cargo</h2>
          </div>
          <button type="button" class="w-8 h-8 rounded-full hover:bg-surface-container-high text-secondary flex items-center justify-center cursor-pointer" data-commercial-close-permissions aria-label="Cerrar">
            <span class="material-symbols-outlined text-[20px]">close</span>
          </button>
        </div>

        <form id="commercial-permissions-form" class="overflow-y-auto p-space-lg space-y-space-md flex-1">
          <div class="flex flex-wrap gap-1 p-1 bg-surface-container-low rounded-xl w-fit" role="tablist" aria-label="Secciones de accesos">
            <button type="button" role="tab" aria-selected="true" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-secondary hover:text-on-surface aria-selected:bg-inverse-surface aria-selected:text-on-secondary aria-selected:shadow-sm transition-colors cursor-pointer" data-perm-pane-tab="cargos">Permisos por cargo</button>
            <button type="button" role="tab" aria-selected="false" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-secondary hover:text-on-surface aria-selected:bg-inverse-surface aria-selected:text-on-secondary aria-selected:shadow-sm transition-colors cursor-pointer" data-perm-pane-tab="filtros">Cargos en filtros y traslados</button>
          </div>

          <div class="space-y-space-md" data-perm-pane="cargos">
            <label class="block">
              <span class="block font-label-sm text-secondary font-semibold pb-1">Cargo a configurar</span>
              <select class="w-full md:w-96 rounded-lg border border-surface-container bg-surface-container-lowest px-3 py-2 text-body-sm text-on-surface" data-commercial-permissions-cargo>
                <?php foreach ($cargos as $cargo): ?>
                  <option value="<?php echo esc_attr($cargo['id']); ?>"><?php echo esc_html($cargo['name'] . ' · ' . $cargo['total'] . ($cargo['total'] === 1 ? ' persona' : ' personas') . (isset($adminCargoIds[$cargo['id']]) ? ' · Acceso total' : '')); ?></option>
                <?php endforeach; ?>
              </select>
            </label>

            <?php foreach (array_values($cargos) as $index => $cargo): ?>
              <?php
              $cargoId = $cargo['id'];
              $isAdmin = isset($adminCargoIds[$cargoId]);
              $current = $permissions[$cargoId] ?? ['views' => CommercialAccessPolicy::defaultViews(), 'actions' => array_values(array_diff(array_keys(CommercialAccessPolicy::ACTIONS), CommercialAccessPolicy::OPT_IN_ACTIONS))];
              $field = 'permissions[' . $cargoId . ']';
              ?>
              <div class="bg-surface-container-low rounded-xl p-space-md border border-surface-container space-y-space-sm" data-cargo="<?php echo esc_attr($cargoId); ?>"<?php echo $index === 0 ? '' : ' hidden'; ?>>
                <div class="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-surface-container">
                  <span class="flex flex-wrap items-center gap-2">
                    <span class="font-label-md font-semibold text-on-surface"><?php echo esc_html($cargo['name']); ?></span>
                    <span class="px-2 py-0.5 rounded-full bg-primary/10 text-primary text-[11px] font-semibold" data-perm-summary aria-live="polite"></span>
                  </span>
                  <span class="font-label-sm text-secondary"><?php echo esc_html($cargo['total'] === 1 ? '1 funcionario activo con este cargo' : $cargo['total'] . ' funcionarios activos con este cargo'); ?> · ID <?php echo esc_html($cargoId); ?></span>
                </div>
                <label class="flex items-start gap-2 p-2 rounded-lg bg-surface-container-lowest cursor-pointer">
                  <input type="checkbox" name="admin_cargos[]" value="<?php echo esc_attr($cargoId); ?>"<?php checked($isAdmin); ?> class="rounded text-primary focus:ring-primary mt-0.5">
                  <span>
                    <span class="block font-label-sm font-semibold text-primary">Acceso total administrativo</span>
                    <span class="block text-[11px] text-secondary">Ve todo el panel, administra la configuración y opera todas las tareas, sin importar lo que se marque abajo.</span>
                  </span>
                </label>
                <input type="hidden" name="<?php echo esc_attr($field); ?>[configured]" value="1">
                <?php $ticketWarning = !$isAdmin && array_intersect(CommercialAccessPolicy::TASK_LIST_VIEWS, $current['views']) !== [] && !in_array('ver_ticket', $current['actions'], true); ?>
                <div class="flex items-start gap-2 p-2 rounded-lg bg-tertiary-fixed text-on-tertiary-fixed text-[11px]" role="status" data-perm-ticket-warning data-task-views="<?php echo esc_attr(implode(',', CommercialAccessPolicy::TASK_LIST_VIEWS)); ?>"<?php echo $ticketWarning ? '' : ' hidden'; ?>>
                  <span class="material-symbols-outlined text-[16px]" aria-hidden="true">warning</span>
                  <span>Este cargo puede ver listas de tareas, pero no podrá abrirlas: falta marcar <strong>Ver detalle de la tarea</strong> en la pestaña Acciones.</span>
                </div>

                <div class="flex flex-wrap gap-1 p-1 bg-surface-container rounded-xl w-fit" role="tablist" aria-label="Permisos de <?php echo esc_attr($cargo['name']); ?>">
                  <button type="button" role="tab" aria-selected="true" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-secondary hover:text-on-surface aria-selected:bg-inverse-surface aria-selected:text-on-secondary aria-selected:shadow-sm transition-colors cursor-pointer" data-perm-section-tab="vistas">Acceso a pestañas</button>
                  <button type="button" role="tab" aria-selected="false" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-secondary hover:text-on-surface aria-selected:bg-inverse-surface aria-selected:text-on-secondary aria-selected:shadow-sm transition-colors cursor-pointer" data-perm-section-tab="acciones">Acciones</button>
                </div>

                <div class="space-y-2" data-perm-section="vistas">
                  <div class="flex items-start gap-2 p-2 rounded-lg bg-primary-container/40 text-[11px] text-on-surface" data-perm-admin-note<?php echo $isAdmin ? '' : ' hidden'; ?>>
                    <span class="material-symbols-outlined text-[16px] text-primary" aria-hidden="true">admin_panel_settings</span>
                    <span>Este cargo tiene acceso total: ve todas las pestañas con la información de todo el equipo. Lo que tenía marcado se conserva y vuelve a aplicar si se quita el acceso total.</span>
                  </div>
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="text-[11px] text-secondary">Mismo orden del menú. En cada pestaña elige si el cargo ve solo lo suyo o la información de todo el equipo. Las subpestañas solo se ven si su pestaña principal está habilitada.</span>
                    <span class="flex gap-2">
                      <button type="button" class="px-3 py-1 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface text-xs font-semibold cursor-pointer" data-commercial-permissions-toggle="section" data-checked="true">Marcar todas</button>
                      <button type="button" class="px-3 py-1 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface text-xs font-semibold cursor-pointer" data-commercial-permissions-toggle="section" data-checked="false">Desmarcar todas</button>
                    </span>
                  </div>
                  <div class="space-y-space-sm<?php echo $isAdmin ? ' opacity-60' : ''; ?>" data-perm-view-groups>
                    <?php foreach (CommercialAccessPolicy::VIEW_GROUPS as $groupLabel => $groupViews): ?>
                      <div class="space-y-1">
                        <span class="block font-label-sm text-[11px] uppercase font-semibold text-secondary"><?php echo esc_html($groupLabel); ?></span>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-2 items-start">
                          <?php foreach ($groupViews as $viewKey): ?>
                            <?php $viewLabel = CommercialAccessPolicy::VIEWS[$viewKey]; $subviews = CommercialAccessPolicy::SUBVIEWS[$viewKey] ?? []; $viewOn = in_array($viewKey, $current['views'], true) || ($isAdmin && in_array($viewKey, CommercialAccessPolicy::OPT_IN_VIEWS, true)); $scope = CommercialAccessPolicy::SCOPES[$viewKey] ?? ''; $scopeOptions = CommercialAccessPolicy::SCOPED_VIEWS[$viewKey] ?? null; $seesAll = in_array($viewKey, $current['scope_all'] ?? [], true); ?>
                            <div class="p-2 rounded-lg bg-surface-container-lowest" data-perm-view>
                              <label class="flex items-start gap-2 text-body-sm font-semibold text-on-surface cursor-pointer">
                                <input type="checkbox" name="<?php echo esc_attr($field); ?>[views][]" value="<?php echo esc_attr($viewKey); ?>"<?php checked($viewOn); ?> class="rounded text-primary mt-0.5" data-perm-view-input>
                                <span>
                                  <span class="block"><?php echo esc_html($viewLabel); ?></span>
                                  <?php if ($scope !== ''): ?><span class="block text-[11px] font-normal text-secondary"><?php echo esc_html($scope); ?></span><?php endif; ?>
                                </span>
                              </label>
                              <?php if ($scopeOptions !== null): ?>
                                <div class="ml-6 mt-1 flex flex-wrap gap-1 p-0.5 bg-surface-container rounded-lg w-fit" role="radiogroup" aria-label="Alcance de <?php echo esc_attr($viewLabel); ?>">
                                  <?php foreach (['own' => $scopeOptions[0], 'all' => $scopeOptions[1]] as $scopeValue => $scopeLabel): ?>
                                    <label class="relative cursor-pointer">
                                      <input type="radio" name="<?php echo esc_attr($field); ?>[scope][<?php echo esc_attr($viewKey); ?>]" value="<?php echo esc_attr($scopeValue); ?>"<?php checked($seesAll === ($scopeValue === 'all')); ?> class="peer sr-only">
                                      <span class="block px-2 py-1 rounded-md text-[11px] text-secondary peer-checked:bg-surface-container-lowest peer-checked:text-on-surface peer-checked:font-semibold peer-checked:shadow-sm peer-focus-visible:ring-2 peer-focus-visible:ring-primary"><?php echo esc_html($scopeLabel); ?></span>
                                    </label>
                                  <?php endforeach; ?>
                                </div>
                              <?php endif; ?>
                              <?php if ($subviews !== []): ?>
                                <input type="hidden" name="<?php echo esc_attr($field); ?>[subviews][<?php echo esc_attr($viewKey); ?>][]" value="">
                                <div class="pl-6 pt-1 space-y-1<?php echo $viewOn ? '' : ' opacity-50'; ?>" data-perm-subviews>
                                  <?php foreach ($subviews as $subKey => $subLabel): ?>
                                    <?php $subScope = CommercialAccessPolicy::SCOPES[$viewKey . '.' . $subKey] ?? ''; ?>
                                    <label class="flex items-center gap-2 text-[11px] text-on-surface cursor-pointer">
                                      <input type="checkbox" name="<?php echo esc_attr($field); ?>[subviews][<?php echo esc_attr($viewKey); ?>][]" value="<?php echo esc_attr($subKey); ?>"<?php checked(in_array($subKey, $current['subviews'][$viewKey] ?? CommercialAccessPolicy::defaultSubviews($viewKey), true)); ?> class="rounded text-primary">
                                      <span><?php echo esc_html($subLabel); ?><?php if ($subScope !== ''): ?> <span class="text-secondary">· <?php echo esc_html($subScope); ?></span><?php endif; ?></span>
                                    </label>
                                  <?php endforeach; ?>
                                </div>
                              <?php endif; ?>
                            </div>
                          <?php endforeach; ?>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  </div>
                </div>

                <div class="space-y-2" data-perm-section="acciones" hidden>
                  <div class="flex items-start gap-2 p-2 rounded-lg bg-primary-container/40 text-[11px] text-on-surface" data-perm-admin-note<?php echo $isAdmin ? '' : ' hidden'; ?>>
                    <span class="material-symbols-outlined text-[16px] text-primary" aria-hidden="true">admin_panel_settings</span>
                    <span>Este cargo tiene acceso total: puede hacer todas las acciones. Lo que tenía marcado se conserva y vuelve a aplicar si se quita el acceso total.</span>
                  </div>
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="text-[11px] text-secondary">Eliminar notificaciones va con el acceso total administrativo; no se delega por separado.</span>
                    <span class="flex gap-2">
                      <button type="button" class="px-3 py-1 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface text-xs font-semibold cursor-pointer" data-commercial-permissions-toggle="section" data-checked="true">Marcar todas</button>
                      <button type="button" class="px-3 py-1 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface text-xs font-semibold cursor-pointer" data-commercial-permissions-toggle="section" data-checked="false">Desmarcar todas</button>
                    </span>
                  </div>
                  <div class="grid grid-cols-1 md:grid-cols-2 gap-2 items-start" data-perm-action-groups>
                    <?php foreach (self::PERMISSION_ACTION_GROUPS as $groupLabel => $groupActions): ?>
                      <div class="p-2 rounded-lg bg-surface-container-lowest space-y-1">
                        <span class="block font-label-sm text-secondary font-semibold"><?php echo esc_html($groupLabel); ?></span>
                        <?php foreach ($groupActions as $actionKey): ?>
                          <label class="flex items-center gap-2 text-[11px] text-on-surface cursor-pointer">
                            <input type="checkbox" name="<?php echo esc_attr($field); ?>[actions][]" value="<?php echo esc_attr($actionKey); ?>"<?php checked($actionKey === 'eliminar_notificacion' ? $isAdmin : ((in_array($actionKey, CommercialAccessPolicy::OPT_IN_ACTIONS, true) && $isAdmin) || in_array($actionKey, $current['actions'], true))); ?> <?php echo $actionKey === 'eliminar_notificacion' ? 'disabled' : ''; ?> class="rounded text-primary">
                            <span><?php echo esc_html(CommercialAccessPolicy::ACTIONS[$actionKey]); ?></span>
                          </label>
                        <?php endforeach; ?>
                      </div>
                    <?php endforeach; ?>
                  </div>
                  <?php // Obligación del cargo, no un permiso: el acceso total no la marca. Fila compartida calendario_reportes_comerciales_cargos. ?>
                  <div class="p-2 rounded-lg bg-surface-container-lowest space-y-1" data-perm-report-cargo>
                    <span class="block font-label-sm text-secondary font-semibold">Calendario</span>
                    <label class="flex items-start gap-2 text-[11px] text-on-surface cursor-pointer">
                      <input type="checkbox" name="report_cargos[]" value="<?php echo esc_attr($cargoId); ?>"<?php checked(isset($reportCargoSet[$cargoId])); ?> class="rounded text-primary mt-0.5">
                      <span>
                        <span class="block">Llenar el reporte comercial al cerrar citas, captaciones y demás eventos comerciales (transporte e inmueble, para cobrar en Reportes comerciales)</span>
                        <span class="block text-secondary">Sin marcar, el evento se cierra solo con la observación y no queda reporte. Es aparte del acceso total y se comparte con el panel inmobiliario.</span>
                      </span>
                    </label>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
            <input type="hidden" name="report_cargos_form" value="1">
          </div>

          <div class="bg-surface-container-low rounded-xl p-space-md border border-surface-container space-y-space-xs" data-perm-pane="filtros" hidden>
            <span class="font-label-md font-semibold text-on-surface block">Cargos visibles en filtros y traslados</span>
            <span class="block text-[11px] text-secondary">Los funcionarios de estos cargos aparecen en los filtros, los traslados y la búsqueda de responsables.</span>
            <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 pt-1">
              <?php foreach ($cargos as $cargo): ?>
                <label class="flex items-center gap-2 p-2 bg-surface-container-lowest rounded-lg text-body-sm cursor-pointer border border-transparent hover:border-surface-container">
                  <input type="checkbox" name="employee_cargo_ids[]" value="<?php echo esc_attr($cargo['id']); ?>"<?php checked(isset($employeeCargoSet[$cargo['id']])); ?> class="rounded text-primary">
                  <span><?php echo esc_html($cargo['name']); ?></span>
                </label>
              <?php endforeach; ?>
            </div>
          </div>

          <div class="p-space-md bg-surface-container-low flex items-center justify-between rounded-xl">
            <span data-commercial-permissions-message aria-live="polite" class="font-body-sm font-semibold"></span>
            <div class="flex items-center gap-space-sm">
              <button type="button" class="px-space-md py-2 rounded-xl bg-surface-container hover:bg-surface-container-high text-on-surface font-label-md font-semibold transition-colors cursor-pointer" data-commercial-close-permissions>Cancelar</button>
              <button type="submit" class="px-space-lg py-2 rounded-xl bg-inverse-surface hover:bg-secondary text-on-secondary font-label-md font-semibold transition-all shadow-md cursor-pointer">Guardar Configuración</button>
            </div>
          </div>
        </form>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  public static function renderPrecaptacion(string $baseUrl, array $input = []): string
  {
    // Cada subpestaña (Añadir precaptación, Precaptaciones, Mis precaptaciones) es su propia página: ?vista=…
    $vista = (string) ($input['subtab'] ?? '');
    $query = ['vista' => isset(CommercialAccessPolicy::SUBVIEWS['precaptacion'][$vista]) ? $vista : ''] + array_intersect_key($input, array_flip(['precaptaciones_estado_contacto','precaptaciones_agenda','precaptaciones_pendientes','precaptaciones_funcionario','precaptaciones_id','abrir','portafolio']));
    $query = array_filter($query, static fn($value): bool => is_scalar($value) && (string) $value !== '');
    $title = CommercialAccessPolicy::SUBVIEWS['precaptacion'][$vista] ?? 'Precaptación';
    return '<section class="w-full" data-commercial-precaptacion="' . esc_attr($vista) . '"><iframe src="' . esc_url(rtrim($baseUrl, '/') . '/precaptaciones.php' . ($query ? '?' . http_build_query($query) : '')) . '" title="' . esc_attr($title) . '" class="w-full border-0" style="height:calc(100vh - 145px);min-height:600px" loading="lazy"></iframe></section>';
  }

  private static function currentDateFormatted(): string
  {
    $days = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
    $months = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
    $dayName = $days[(int) date('w')];
    $dayNum = date('j');
    $monthName = $months[(int) date('n')];
    $year = date('Y');
    $shift = (int) date('G') < 13 ? 'Turno AM' : 'Turno PM';
    return "{$dayName}, {$dayNum} {$monthName} {$year} • {$shift}";
  }

  /**
   * Helper to parse serialized PHP, JSON, or comma-separated lists of features/amenities.
   *
   * @param mixed $raw
   * @return array<int,string>
   */
  public static function parseFeatureList(mixed $raw): array
  {
    if (is_array($raw)) {
      return array_values(array_filter(array_map('trim', array_map('strval', $raw))));
    }
    $raw = trim((string) $raw);
    if ($raw === '' || $raw === 'a:0:{}') {
      return [];
    }
    if (str_starts_with($raw, 'a:') || str_starts_with($raw, 's:') || str_starts_with($raw, 'O:')) {
      $data = @unserialize($raw, ['allowed_classes' => false]);
      if (is_array($data)) {
        return array_values(array_filter(array_map('trim', array_map('strval', $data))));
      }
    }
    if (str_starts_with($raw, '[') || str_starts_with($raw, '{')) {
      $data = json_decode($raw, true);
      if (is_array($data)) {
        return array_values(array_filter(array_map('trim', array_map('strval', $data))));
      }
    }
    return array_values(array_filter(array_map('trim', explode(',', $raw))));
  }

  /**
   * Parse numeric price robustly handling string formatted values with thousand-separator dots.
   */
  public static function parsePrice(mixed $val): float
  {
    if ($val === null || $val === '') {
      return 0.0;
    }
    $str = preg_replace('/[^\d.,]/', '', trim((string) $val)) ?? '';
    if ($str === '') {
      return 0.0;
    }
    if (strpos($str, '.') !== false && strpos($str, ',') !== false) {
      $lastDot = strrpos($str, '.');
      $lastComma = strrpos($str, ',');
      if ($lastComma > $lastDot) {
        $str = str_replace('.', '', $str);
        $str = str_replace(',', '.', $str);
      } else {
        $str = str_replace(',', '', $str);
      }
    } elseif (strpos($str, '.') !== false) {
      if (substr_count($str, '.') > 1 || preg_match('/\.\d{3}$/', $str)) {
        $str = str_replace('.', '', $str);
      }
    } elseif (strpos($str, ',') !== false) {
      if (substr_count($str, ',') > 1 || preg_match('/,\d{3}$/', $str)) {
        $str = str_replace(',', '', $str);
      } else {
        $str = str_replace(',', '.', $str);
      }
    }
    return (float) $str;
  }

  /**
   * Format numeric price in Colombian pesos.
   */
  public static function formatPrice(mixed $val): string
  {
    $num = self::parsePrice($val);
    if ($num <= 0) {
      return '';
    }
    return '$ ' . number_format($num, 0, ',', '.');
  }

  /**
   * Extract YouTube / Vimeo embed URL from various video URL formats.
   */
  public static function videoEmbedUrl(?string $url): string
  {
    $url = trim((string) $url);
    if ($url === '') {
      return '';
    }
    $parsed = parse_url($url);
    $host = strtolower((string) ($parsed['host'] ?? ''));
    $path = trim((string) ($parsed['path'] ?? ''), '/');

    if (strpos($host, 'youtu.be') !== false && $path !== '') {
      $id = explode('/', $path)[0];
      return 'https://www.youtube-nocookie.com/embed/' . rawurlencode($id) . '?autoplay=1&rel=0';
    }

    if (strpos($host, 'youtube.com') !== false || strpos($host, 'youtube-nocookie.com') !== false) {
      $videoId = '';
      if (preg_match('~(?:shorts|embed)/([^/?]+)~', $path, $matches)) {
        $videoId = $matches[1];
      } else {
        parse_str((string) ($parsed['query'] ?? ''), $query);
        $videoId = isset($query['v']) ? trim((string) $query['v'], '/') : '';
      }
      if ($videoId !== '') {
        return 'https://www.youtube-nocookie.com/embed/' . rawurlencode($videoId) . '?autoplay=1&rel=0';
      }
    }

    if (strpos($host, 'vimeo.com') !== false && preg_match('~(?:video/)?(\d+)~', $path, $matches)) {
      return 'https://player.vimeo.com/video/' . rawurlencode($matches[1]) . '?autoplay=1';
    }

    return '';
  }

  private static function initials(string $name): string
  {
    $parts = preg_split('/\s+/', trim($name));
    $initials = '';
    if (!empty($parts[0])) {
      $initials .= mb_substr($parts[0], 0, 1, 'UTF-8');
    }
    if (!empty($parts[1])) {
      $initials .= mb_substr($parts[1], 0, 1, 'UTF-8');
    }
    return mb_strtoupper($initials ?: 'SC', 'UTF-8');
  }

  private static function percent(int $part, int $total): int
  {
    if ($total <= 0) {
      return 0;
    }
    return max(0, min(100, (int) round(($part / $total) * 100)));
  }

  /** @param array<string,mixed> $filters @return array<string,string> */
  private static function filterParams(array $filters): array
  {
    $keys = [
      'estado', 'mis_bucket', 'busqueda', 'id_empleado', 'ticket_id', 'solicitante', 'celular', 'correo',
      'inmueble', 'barrio', 'medio', 'prioridad', 'tema', 'seguimiento', 'fecha_desde', 'fecha_hasta',
      'encargado_seguimiento', 'fecha_seguimiento_desde', 'fecha_seguimiento_hasta', 'sin_actualizar',
      'estado_administrativo', 'sla_filter', 'orden', 'page',
    ];
    $params = [];
    foreach ($keys as $key) {
      $value = trim((string) ($filters[$key] ?? ''));
      if ($value !== '') {
        $params[$key] = $value;
      }
    }
    return $params;
  }

  /** @param array<string,mixed> $filters */
  private static function myTasksBucket(array $filters, string $fallback = ''): string
  {
    $bucket = trim($fallback) !== '' ? trim($fallback) : trim((string) ($filters['mis_bucket'] ?? 'abiertos'));
    if ($bucket === 'todas') {
      return 'mis_tickets';
    }
    return in_array($bucket, ['abiertos', 'postergados', 'cerrados', 'mis_tickets'], true) ? $bucket : 'abiertos';
  }

  /** @param array<string,mixed> $filters @return array<string,string> */
  private static function globalFilterParams(array $filters): array
  {
    $employee = trim((string) ($filters['id_empleado'] ?? ''));
    return $employee !== '' ? ['id_empleado' => $employee] : [];
  }

  /** @param array<string,mixed> $params */
  private static function url(string $baseUrl, array $params): string
  {
    $params = array_filter($params, static fn($value): bool => $value !== '' && $value !== null);
    return $baseUrl . '/index.php' . ($params ? '?' . http_build_query($params) : '');
  }
}
