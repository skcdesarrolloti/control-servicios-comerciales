<?php

declare(strict_types=1);

namespace SCM\Precaptacion;

/**
 * Precaptaciones en el Inicio del panel: tarjetas de resumen y el popup de pendientes (por contactar, por determinar,
 * tarea por crear, vencidas y por responsable), que se abre solo al entrar si hay pendientes. El popup es el mismo de
 * Precaptaciones (LegacyPanel::render_pending_body); aquí sus filtros son enlaces a la subpestaña.
 */
final class HomeView
{
    public static function render(array $s, string $baseUrl): string
    {
        if (empty($s['available'])) return '';
        $team = ($s['scope'] ?? '') === 'global';
        $link = static fn(array $filters): string => rtrim($baseUrl, '/') . '/index.php?' . http_build_query(['tab'=>'precaptacion', 'subtab'=>$team ? 'listado' : 'mias'] + $filters);
        $pending = Module::ready() ? LegacyPanel::pending_summary($team) : null;
        $metrics = [
            ['Por llamar','por_llamar',['precaptaciones_estado_contacto'=>'por_llamar']],
            ['Sin respuesta','sin_respuesta',['precaptaciones_estado_contacto'=>'no_contesto']],
            ['Llamadas vencidas','vencidas',['precaptaciones_agenda'=>'vencidas']],
            ['Tareas por crear','pendiente_tarea',['precaptaciones_estado_contacto'=>'pendiente_tarea']],
        ];
        $scope = $team ? 'Total global del equipo' : 'Mis registros asignados';
        $total = $pending !== null ? (int) $pending['total'] : (int) ($s['pendientes'] ?? 0);
        ob_start(); ?>
        <section class="w-full px-margin" data-precap-home>
          <div class="bg-surface-container-lowest rounded-3xl shadow-sm p-6 border border-surface-container">
            <div class="flex flex-wrap items-center justify-between gap-4 mb-4"><div class="flex items-start gap-4"><div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">add_home_work</span></div><div><p class="text-label-sm font-semibold uppercase tracking-wider text-secondary">Actividad de precaptaciones · <?php echo esc_html($scope); ?></p><h2 class="font-headline-sm text-headline-sm text-on-surface">Llamadas y oportunidades pendientes</h2></div></div><button type="button" data-commercial-open-advisory="precaptaciones" class="rounded-xl bg-primary text-white px-4 py-2.5 font-semibold">Ver pendientes (<?php echo $total; ?>)</button></div>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
              <?php foreach ($metrics as [$label,$key,$filters]): ?><a href="<?php echo esc_url($link($filters)); ?>" class="rounded-2xl border border-surface-container bg-surface-container-low p-4 text-on-surface hover:bg-surface-container transition-colors"><p class="font-label-sm text-secondary"><?php echo esc_html($label); ?></p><strong class="text-[28px] font-bold <?php echo $key === 'vencidas' ? 'text-error' : 'text-on-surface'; ?>"><?php echo (int) ($s[$key] ?? 0); ?></strong><span class="block text-label-sm mt-2">Gestionar →</span></a><?php endforeach; ?>
            </div>
            <div class="flex flex-wrap gap-4 mt-4 text-label-sm text-secondary"><a href="<?php echo esc_url($link(['precaptaciones_agenda'=>'hoy'])); ?>">Hoy: <strong><?php echo (int) ($s['hoy'] ?? 0); ?></strong></a><a href="<?php echo esc_url($link(['precaptaciones_agenda'=>'proximas'])); ?>">Por vencer en 24 horas: <strong><?php echo (int) ($s['por_vencer'] ?? 0); ?></strong></a><a href="<?php echo esc_url($link(['precaptaciones_estado_contacto'=>'seguimiento'])); ?>">En seguimiento: <?php echo (int) ($s['seguimiento'] ?? 0); ?></a><a href="<?php echo esc_url($link(['precaptaciones_estado_contacto'=>'cerrada'])); ?>">Cerradas: <?php echo (int) ($s['cerradas'] ?? 0); ?></a><a href="<?php echo esc_url($link(['precaptaciones_estado_contacto'=>'convertida'])); ?>">Convertidas: <?php echo (int) ($s['convertidas'] ?? 0); ?></a></div>
          </div>
        </section>
        <div class="fixed inset-0 z-50 items-center justify-center p-4 sm:p-6 bg-[#061D49]/50 backdrop-blur-md commercial-modal commercial-advisory-modal" role="dialog" aria-modal="true" aria-labelledby="precap-pending-title" aria-hidden="true" data-commercial-advisory-modal="precaptaciones" data-auto-open="<?php echo $total > 0 ? '1' : '0'; ?>">
          <div class="bg-surface-container-lowest w-full max-w-4xl max-h-[94vh] rounded-3xl shadow-modal border border-surface-container overflow-hidden flex flex-col relative" role="document">
            <?php if ($pending !== null): ?>
              <div class="flex flex-col min-h-0 max-h-[94vh]"><?php echo LegacyPanel::render_pending_body($pending, $team, $link); ?></div>
            <?php else: ?>
              <header class="shrink-0 p-6 border-b border-surface-container flex items-center justify-between"><h2 id="precap-pending-title" class="font-headline-sm text-headline-sm text-on-surface">Pendientes de precaptación</h2><button type="button" class="rounded-full bg-surface-container-low p-2 text-secondary" data-commercial-close-advisory aria-label="Cerrar pendientes">×</button></header>
              <div class="p-6"><p class="text-body-sm text-secondary"><?php echo $total; ?> registros pendientes. <a class="font-semibold text-on-surface" href="<?php echo esc_url($link(['precaptaciones_pendientes'=>'1'])); ?>">Gestionar precaptaciones →</a></p></div>
            <?php endif; ?>
          </div>
        </div>
        <?php return (string) ob_get_clean();
    }
}
