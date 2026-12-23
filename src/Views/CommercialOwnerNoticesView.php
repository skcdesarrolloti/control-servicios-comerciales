<?php

declare(strict_types=1);

namespace SCM\Views;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\OwnerNotices\OwnerNoticeMessenger;
use SCM\Commercial\OwnerNotices\OwnerNotices;
use SCM\Commercial\OwnerNotices\OwnerReportApprovals;
use SCM\Commercial\OwnerNotices\OwnerReportReviews;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Inmuebles › Avisos a propietarios: a quién se le preguntó si su inmueble sigue disponible, qué respondió y qué falta.
 * Actualizar y despublicar son los mismos botones de la tarjeta del inmueble. Estilo de Inmuebles.
 */
final class CommercialOwnerNoticesView
{
  private const INPUT = 'w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all';
  private const PRIMARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer whitespace-nowrap';
  private const SECONDARY = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold border border-outline-variant/30 transition-all cursor-pointer whitespace-nowrap';
  private const HELP = [
    'por_aprobar' => 'Informes listos que todavía no le han llegado al propietario. Salen cuando quien los aprueba dice que sí.',
    'por_revisar' => 'Ya pasaron los días prometidos en el informe: mira cómo va el inmueble y anota qué se va a hacer. No se le escribe al propietario.',
    'respondieron' => 'Ya respondieron: haz lo que piden. Al actualizar o despublicar el inmueble, el aviso termina solo.',
    'por_llamar' => 'Pasaron más de ' . OwnerNotices::WAIT_DAYS . ' días sin respuesta, aun con el recordatorio: llámalos y registra lo que digan.',
    'esperando' => 'Se les escribió hace poco. No hay que hacer nada todavía.',
    'sin_avisar' => 'Inmuebles por vencer o vencidos a los que no se les ha escrito. Los que están por vencer pasan solos a Por aprobar; los vencidos los pides tú.',
    'terminados' => 'Los que se actualizaron o dejaron de promocionarse en los últimos 90 días.',
  ];

  /**
   * @param array{rows:list<array<string,mixed>>,counts:array<string,int>,grupo:string,trial:string,off?:bool} $listing
   * @param array<string,mixed> $filters
   * @param list<array{id:string,name:string}> $people Funcionarios para el filtro; vacío sin alcance de equipo.
   */
  public static function render(array $listing, array $filters, ?CommercialAccessPolicy $policy, string $baseUrl, array $people = []): string
  {
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $group = $listing['grupo'];
    $search = trim((string) ($filters['busqueda'] ?? ''));
    $person = trim((string) ($filters['id_funcionario'] ?? ''));
    $url = static fn(array $params): string => rtrim($baseUrl, '/') . '/index.php?' . http_build_query(array_filter(['tab' => 'inmuebles', 'property_subtab' => 'avisos_propietario'] + $params, static fn($value): bool => $value !== ''));
    $can = static fn(string $action): bool => !$policy instanceof CommercialAccessPolicy || $policy->canAct($action);
    ob_start(); ?>
    <div data-commercial-owner-notices class="space-y-4">
      <?php if ($listing['off'] ?? false): ?>
        <p class="flex items-start gap-2 bg-primary/10 text-on-surface text-xs rounded-2xl px-4 py-3" role="note" data-owner-notices-off><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">notifications_off</span><span><b>Apagados.</b> No se le escribe a ningún propietario. Quien ya recibió el mensaje todavía puede responder.</span></p>
      <?php elseif ($listing['trial'] !== ''): ?>
        <p class="flex items-start gap-2 bg-primary/10 text-on-surface text-xs rounded-2xl px-4 py-3" role="note"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">science</span><span><b>En prueba.</b> Todos los mensajes le llegan a <?php echo $e($listing['trial']); ?>, no a los propietarios, y las respuestas no crean solicitudes.</span></p>
      <?php endif; ?>
      <nav class="flex flex-wrap items-center gap-2" aria-label="Estado de los avisos">
        <?php foreach (OwnerNotices::GROUPS as $key => $label): $active = $group === $key; ?>
          <a href="<?php echo $e($url(['grupo_aviso' => $key, 'busqueda' => $search, 'id_funcionario' => $person])); ?>" data-commercial-filter-link <?php echo $active ? 'aria-current="true"' : ''; ?> class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer <?php echo $active ? 'bg-inverse-surface text-on-secondary shadow-sm' : 'bg-surface-container hover:bg-surface-container-high text-on-surface'; ?>">
            <span><?php echo $e($label); ?></span>
            <span class="px-2 py-0.5 rounded-full text-label-sm <?php echo $active ? 'bg-primary-container text-on-surface font-bold' : 'bg-surface-container-lowest text-secondary'; ?>"><?php echo $e(number_format($listing['counts'][$key])); ?></span>
          </a>
        <?php endforeach; ?>
      </nav>

      <form method="GET" action="<?php echo $e(rtrim($baseUrl, '/') . '/index.php'); ?>" data-commercial-properties-filter-form class="bg-surface-container-lowest p-5 rounded-2xl border border-surface-container shadow-xs">
        <input type="hidden" name="tab" value="inmuebles"><input type="hidden" name="property_subtab" value="avisos_propietario"><input type="hidden" name="grupo_aviso" value="<?php echo $e($group); ?>">
        <div class="grid grid-cols-1 <?php echo $people !== [] ? 'md:grid-cols-[2fr_1fr_auto]' : 'md:grid-cols-[1fr_auto]'; ?> gap-3 items-center">
          <div class="relative">
            <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-secondary text-[18px]" aria-hidden="true">search</span>
            <input type="search" name="busqueda" value="<?php echo $e($search); ?>" placeholder="Buscar por código, propietario o barrio…" aria-label="Buscar" class="<?php echo self::INPUT; ?> pl-9">
          </div>
          <?php if ($people !== []): ?>
          <select name="id_funcionario" aria-label="Consultor/a" class="<?php echo self::INPUT; ?>">
            <option value="">Todo el equipo</option>
            <?php foreach ($people as $option): ?><option value="<?php echo $e($option['id']); ?>"<?php echo $person === (string) $option['id'] ? ' selected' : ''; ?>><?php echo $e($option['name']); ?></option><?php endforeach; ?>
          </select>
          <?php endif; ?>
          <div class="flex items-center gap-2">
            <button type="submit" class="flex-1 inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">filter_list</span><span>Filtrar</span></button>
            <a href="<?php echo $e($url(['grupo_aviso' => $group])); ?>" data-commercial-filter-link class="px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary text-xs font-semibold transition-all cursor-pointer border border-outline-variant/30" data-scm-tip="Limpiar filtros"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">restart_alt</span></a>
          </div>
        </div>
      </form>

      <p class="text-xs text-secondary px-1"><?php echo $e(self::HELP[$group]); ?></p>
      <?php if ($listing['rows'] === []): ?>
        <div class="bg-surface-container-lowest p-10 rounded-2xl border border-surface-container shadow-xs text-center space-y-2">
          <span class="material-symbols-outlined text-[40px] text-secondary" aria-hidden="true">mark_email_read</span>
          <p class="text-sm font-semibold text-on-surface">No hay inmuebles aquí.</p>
          <p class="text-xs text-secondary">Los informes se preparan solos cuando la actualización de un inmueble está por vencer.</p>
        </div>
      <?php else: ?>
        <div class="bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs overflow-x-auto">
          <table class="w-full text-xs">
            <thead class="bg-surface-container-low text-secondary uppercase tracking-wide text-[11px]">
              <tr>
                <?php foreach (['Inmueble', 'Propietario', $group === 'terminados' ? 'Resultado' : ($group === 'por_revisar' ? 'Revisar desde' : 'Vence'), 'Aviso', 'Respuesta', 'Consultor/a'] as $title): ?><th scope="col" class="text-left px-4 py-3"><?php echo $e($title); ?></th><?php endforeach; ?>
                <?php if ($group !== 'terminados'): ?><th scope="col" class="text-left px-4 py-3">Qué hacer</th><?php endif; ?>
              </tr>
            </thead>
            <tbody class="divide-y divide-surface-container">
              <?php foreach ($listing['rows'] as $row) echo self::row($row, $group, $can, $e); ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      <?php if ($can(OwnerNotices::ACTION)) echo self::dialog($e); ?>
      <?php if ($can(OwnerNotices::APPROVE)) echo self::approvalDialog($e) . self::followUpDialog($e); ?>
      <dialog data-owner-report-dialog aria-labelledby="scm-owner-report-title" class="m-auto rounded-3xl p-0 w-[min(720px,94vw)] max-h-[92vh] overflow-y-auto border border-surface-container shadow-xl backdrop:bg-inverse-surface/40">
        <div class="p-6 space-y-4">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined" aria-hidden="true">monitoring</span></div>
            <div class="min-w-0 flex-1"><h2 id="scm-owner-report-title" class="text-base font-bold text-on-surface" data-owner-report-title></h2><p class="text-xs text-secondary" data-owner-report-state></p></div>
            <button type="button" data-owner-notice-cancel class="w-8 h-8 rounded-xl hover:bg-surface-container text-secondary flex items-center justify-center cursor-pointer" aria-label="Cerrar" data-scm-tip="Cerrar"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span></button>
          </div>
          <div data-owner-report-body></div>
          <div class="flex justify-end"><a href="#" data-owner-report-pdf data-base="<?php echo $e(rtrim($baseUrl, '/') . '/informe-inmueble.php?codigo='); ?>" data-scm-loader-download="informe.pdf" class="<?php echo self::PRIMARY; ?> !px-4 !py-2"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">picture_as_pdf</span>Descargar PDF</a></div>
        </div>
      </dialog>
    </div>
    <?php return (string) ob_get_clean();
  }

  /** Lo que espera a la persona: respondieron, hay que llamarlos y, si aprueba, los informes y las revisiones (el conteo del menú). @param array{counts:array<string,int>} $listing */
  public static function pending(array $listing, bool $approver = false): int
  {
    return ($approver ? (int) ($listing['counts']['por_aprobar'] ?? 0) + (int) ($listing['counts']['por_revisar'] ?? 0) : 0) + (int) ($listing['counts']['respondieron'] ?? 0) + (int) ($listing['counts']['por_llamar'] ?? 0);
  }

  /** El conteo de la entrada del menú, solo si la ve. @return array<string,int> */
  public static function menuCount(CommercialAccessPolicy $policy, Database $db, Settings $settings): array
  {
    if (!$policy->canSubview('inmuebles', 'avisos_propietario')) return [];
    $count = (new OwnerNotices($db, $settings))->pendingCount(Auth::employeeId(), $policy->canSeeAll('inmuebles'), time(), $policy->canAct(OwnerNotices::APPROVE));
    return $count === null ? [] : ['inmuebles.avisos_propietario' => $count];
  }

  /** @param array<string,mixed> $row @param \Closure(string):bool $can @param \Closure(mixed):string $e */
  private static function row(array $row, string $group, \Closure $can, \Closure $e): string
  {
    $code = (string) $row['codigo'];
    $answer = (string) ($row['respuesta'] ?? '');
    $days = (int) (new \DateTimeImmutable('today'))->diff(new \DateTimeImmutable(date('Y-m-d', (int) $row['vence'])))->format('%r%a');
    $price = OwnerNoticeMessenger::price($row);
    $phone = trim((string) ($row['propietario_celular'] ?? ''));
    ob_start(); ?>
    <tr class="align-top">
      <td class="px-4 py-3">
        <button type="button" class="font-semibold text-primary hover:underline cursor-pointer" data-commercial-property-detail="<?php echo $e($code); ?>" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información y las fotos del inmueble.">#<?php echo $e($code); ?></button>
        <span class="block text-on-surface"><?php echo $e(OwnerNoticeMessenger::name($row)); ?></span>
        <?php if ($price !== ''): ?><span class="block text-secondary"><?php echo $e($price); ?></span><?php endif; ?>
      </td>
      <td class="px-4 py-3 text-on-surface"><?php echo $e(trim((string) ($row['propietario_nombre'] ?? '')) ?: 'Sin nombre'); ?>
        <?php if ($group !== 'terminados' && $phone !== ''): ?><span class="block text-secondary"><?php echo $e($phone); ?></span><?php endif; ?></td>
      <td class="px-4 py-3 whitespace-nowrap">
        <?php if ($group === 'terminados'): $renewed = $row['cierre'] === 'renovado'; ?>
          <span class="inline-block px-2 py-0.5 rounded-full text-[11px] font-bold <?php echo $renewed ? 'bg-primary/10 text-primary' : 'bg-surface-container text-on-surface'; ?>"><?php echo $renewed ? 'Actualizado' : 'Retirado'; ?></span>
          <span class="block mt-1 text-secondary"><?php echo $e(date('d/m/Y', (int) $row['cerrado']) . (!$renewed && $row['cierre_detalle'] !== '' ? ' · ' . $row['cierre_detalle'] : '')); ?></span>
        <?php elseif ($group === 'por_revisar'): ?>
          <b class="text-on-surface"><?php echo $e(date('d/m/Y', (int) $row['revision']['vence'])); ?></b>
        <?php else: ?>
          <b class="<?php echo $days < 0 ? 'text-error' : 'text-on-surface'; ?>"><?php echo $e(date('d/m/Y', (int) $row['vence'])); ?></b>
          <span class="block text-secondary"><?php echo $e($days < 0 ? 'Venció hace ' . abs($days) . (abs($days) === 1 ? ' día' : ' días') : ($days === 0 ? 'Vence hoy' : 'Faltan ' . $days . ($days === 1 ? ' día' : ' días'))); ?></span>
        <?php endif; ?>
      </td>
      <td class="px-4 py-3 whitespace-nowrap">
        <?php $approval = $row['aprobacion'] ?? null; if ($group === 'por_aprobar'): ?><span class="text-on-surface">Preparado el <?php echo $e(date('d/m/Y', (int) $approval['pedido'])); ?></span>
          <?php if ((int) $approval['version'] > 1): ?><span class="block text-secondary">Versión <?php echo (int) $approval['version']; ?></span><?php endif; ?>
        <?php elseif ((int) $row['id'] === 0): ?><span class="text-secondary">Sin avisar</span>
        <?php else: ?><span class="text-on-surface"><?php echo $e(date('d/m/Y', (int) $row['enviado'])); ?></span>
          <?php if ((int) ($row['recordado'] ?? 0) > 0): ?><span class="block text-secondary">Recordatorio: <?php echo $e(date('d/m/Y', (int) $row['recordado'])); ?></span><?php endif; ?>
          <?php foreach ((array) ($row['envios'] ?? []) as $channel => $state): ?><span class="block <?php echo $state === 'no salió' ? 'text-error' : 'text-secondary'; ?>"><?php echo $e($channel . ': ' . $state); ?></span><?php endforeach; ?>
          <?php if ($group !== 'por_revisar' && is_array($row['revision'] ?? null)) echo self::reviewLine($row['revision'], $e); ?>
        <?php endif; ?>
      </td>
      <td class="px-4 py-3 max-w-[280px]">
        <?php if (($row['aprobacion']['estado'] ?? '') === OwnerReportApprovals::RETURNED): ?>
          <span class="inline-block px-2 py-0.5 rounded-full bg-error-container text-error text-[11px] font-bold">Devuelto</span>
          <p class="mt-1 text-on-surface whitespace-pre-line"><?php echo $e($row['aprobacion']['motivo']); ?></p>
        <?php elseif ($answer === ''): ?><span class="text-secondary"><?php echo (int) $row['id'] === 0 ? '—' : 'Sin respuesta'; ?></span>
        <?php else: ?>
          <span class="inline-block px-2 py-0.5 rounded-full bg-primary/10 text-primary text-[11px] font-bold"><?php echo $e(OwnerNotices::ANSWERS[$answer][1] ?? $answer); ?></span>
          <?php if (($row['como'] ?? '') !== ''): ?><span class="block mt-1 text-on-surface"><?php echo $e(OwnerNotices::HOW[$row['como']] ?? ''); ?></span><?php endif; ?>
          <?php if ((int) $row['precio'] > 0): ?><span class="block mt-1 font-semibold text-on-surface">Precio pedido: $ <?php echo $e(number_format((int) $row['precio'], 0, ',', '.')); ?></span><?php endif; ?>
          <?php if (trim((string) $row['detalle']) !== ''): ?><p class="mt-1 text-on-surface whitespace-pre-line"><?php echo $e($row['detalle']); ?></p><?php endif; ?>
          <span class="block mt-1 text-secondary"><?php echo $e(date('d/m/Y', (int) $row['respondido']) . ((string) $row['respondio_por'] !== '' ? ' · lo registró el equipo' : ' · desde el enlace')); ?></span>
        <?php endif; ?>
        <?php if ((int) ($row['nota'] ?? 0) > 0): $low = (int) $row['nota'] <= OwnerNotices::LOW_RATING; ?>
          <span class="block mt-1 font-semibold <?php echo $low ? 'text-error' : 'text-on-surface'; ?>">Gestión: <?php echo $e(mb_strtolower(OwnerNotices::RATINGS[(int) $row['nota']] ?? '', 'UTF-8') . ' (' . (int) $row['nota'] . ' de 5)'); ?></span>
          <?php if (trim((string) ($row['comentario'] ?? '')) !== ''): ?><p class="mt-1 text-on-surface whitespace-pre-line"><?php echo $e($row['comentario']); ?></p><?php endif; ?>
        <?php endif; ?>
      </td>
      <td class="px-4 py-3 text-on-surface"><?php echo $e($row['consultor'] ?? ''); ?></td>
      <?php if ($group !== 'terminados'): ?><td class="px-4 py-3"><div class="flex flex-col items-stretch gap-1.5"><?php echo self::actions($row, $group, $can, $e); ?><button type="button" class="<?php echo self::SECONDARY; ?>" data-owner-report="<?php echo $e($code); ?>"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">monitoring</span>Ver informe</button></div></td><?php endif; ?>
    </tr>
    <?php return (string) ob_get_clean();
  }

  /** @param array<string,mixed> $row @param \Closure(string):bool $can @param \Closure(mixed):string $e */
  private static function actions(array $row, string $group, \Closure $can, \Closure $e): string
  {
    $code = $e($row['codigo']);
    $icon = static fn(string $name): string => '<span class="material-symbols-outlined text-[16px]" aria-hidden="true">' . $name . '</span>';
    $update = $can('inmueble_actualizar') ? static fn(string $class): string => '<button type="button" class="' . $class . '" data-commercial-property-operation="actualizar" data-property-code="' . $code . '">' . $icon('edit_note') . 'Actualizar</button>' : null;
    if ($group === 'por_aprobar') return $can(OwnerNotices::APPROVE) ? '<button type="button" class="' . self::PRIMARY . '" data-owner-approval="' . (int) $row['aprobacion']['id'] . '">' . $icon('fact_check') . 'Revisar y aprobar</button>' : '<span class="text-secondary">Espera aprobación</span>';
    if ($group === 'por_revisar') return $can(OwnerNotices::APPROVE) ? '<button type="button" class="' . self::PRIMARY . '" data-owner-review="' . (int) $row['revision']['id'] . '">' . $icon('event_repeat') . 'Hacer revisión</button>' : '<span class="text-secondary">La hace quien aprueba</span>';
    if ($group === 'respondieron') {
      $leaves = (OwnerNotices::ANSWERS[$row['respuesta']][2] ?? '') === 'retirar';
      if ($leaves && $can('inmueble_despublicar')) return '<button type="button" class="' . self::PRIMARY . '" data-commercial-property-unpublish="' . $code . '">' . $icon('unpublished') . 'Despublicar</button>';
      return $update !== null && !$leaves ? $update(self::PRIMARY) : '<span class="text-secondary">Lo hace quien tenga el permiso</span>';
    }
    if ($group === 'sin_avisar') {
      if (($row['impide'] ?? '') !== '') return '<span class="text-secondary">' . $e($row['impide']) . '</span>';
      return $can(OwnerNotices::ACTION) ? '<button type="button" class="' . self::PRIMARY . '" data-owner-notice-send="' . $code . '">' . $icon('send') . 'Pedir aprobación</button>' : '<span class="text-secondary">—</span>';
    }
    $register = $can(OwnerNotices::ACTION) ? '<button type="button" class="' . ($group === 'por_llamar' ? self::PRIMARY : self::SECONDARY) . '" data-owner-notice-register="' . (int) $row['id'] . '" data-label="' . $e('Inmueble #' . $row['codigo'] . ' · ' . trim((string) ($row['propietario_nombre'] ?? ''))) . '">' . $icon('call') . 'Registrar respuesta</button>' : '';
    return $register !== '' ? $register : '<span class="text-secondary">—</span>';
  }

  /** Cuándo se revisa o qué se decidió. @param array<string,mixed> $review @param \Closure(mixed):string $e */
  private static function reviewLine(array $review, \Closure $e): string
  {
    $text = match ($review['estado']) {
      OwnerReportReviews::PENDING => 'Se revisa el ' . date('d/m/Y', (int) $review['vence']),
      OwnerReportReviews::DONE => 'Revisado el ' . date('d/m/Y', (int) $review['cerrada']),
      default => '',
    };
    if ($text === '') return '';
    $result = OwnerReportReviews::RESULTS[$review['resultado']] ?? '';
    return '<span class="block text-secondary">' . $e($text) . '</span>' . ($result !== '' ? '<span class="block max-w-[220px] whitespace-normal text-on-surface">' . $e($result . (trim((string) $review['nota']) !== '' ? '. ' . $review['nota'] : '')) . '</span>' : '');
  }

  /**
   * El popup de aprobación: el mensaje completo, con lo que verá el propietario.
   * @param array{items:list<array<string,mixed>>,huella:string,propietario:string,canales:list<string>,consultor:string} $review
   * @return array{titulo:string,estado:string,huella:string,html:string}
   */
  public static function approval(array $review): array
  {
    $e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '';
    foreach ($review['items'] as $item) {
      $version = (int) $item['aprobacion']['version'];
      $html .= '<section class="space-y-2 pt-4 first:pt-0 border-t border-surface-container first:border-0"><h3 class="text-sm font-bold text-on-surface">#' . $e($item['codigo'] . ' · ' . OwnerNoticeMessenger::name($item)) . '</h3><p class="text-xs text-secondary">' . $e(implode(' · ', array_filter([OwnerNoticeMessenger::price($item), 'Vence el ' . date('d/m/Y', (int) $item['vence']), $version > 1 ? 'Versión ' . $version : '']))) . '</p>'
        . ($item['informe'] !== null ? OwnerReportView::body($item['informe']) : '<p class="text-xs text-on-surface bg-surface-container-low rounded-2xl px-4 py-3">Reportes todavía no tiene cifras de este inmueble: el mensaje solo le pregunta si sigue disponible y con el mismo precio.</p>') . '</section>';
    }
    $several = count($review['items']);
    return ['titulo' => $review['propietario'], 'estado' => ($several > 1 ? 'Un solo mensaje con ' . $several . ' inmuebles' : 'Un mensaje') . ' por ' . (implode(' y ', $review['canales']) ?: 'los canales que permita') . '. Consultor/a: ' . ($review['consultor'] ?: 'sin asignar') . '.', 'huella' => $review['huella'], 'html' => $html];
  }

  /**
   * El popup de la revisión: lo que se le informó al propietario frente a lo de hoy.
   * @param array{titulo:string,fila:array<string,mixed>,antes:array<string,mixed>|null,hoy:array<string,mixed>|null,aviso:array<string,mixed>} $data
   * @return array{titulo:string,estado:string,html:string}
   */
  public static function followUp(array $data): array
  {
    $e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $today = array_column($data['hoy']['cifras'] ?? [], 'valor', 'clave');
    $show = static fn(mixed $value): string => $value === null ? 'Por confirmar' : (string) (int) $value;
    $rows = '';
    foreach ($data['antes']['cifras'] ?? [] as $figure) $rows .= '<tr><td class="px-3 py-2 text-on-surface">' . $e($figure['nombre']) . '</td><td class="px-3 py-2 text-right text-secondary">' . $show($figure['valor']) . '</td><td class="px-3 py-2 text-right font-bold text-on-surface">' . $show($today[$figure['clave']] ?? null) . '</td></tr>';
    $answer = (string) ($data['aviso']['respuesta'] ?? '');
    $html = '<table class="w-full text-xs rounded-2xl overflow-hidden border border-surface-container"><thead class="bg-surface-container-low text-secondary"><tr><th scope="col" class="px-3 py-2 text-left">En su ciclo de promoción</th><th scope="col" class="px-3 py-2 text-right">En el informe</th><th scope="col" class="px-3 py-2 text-right">Hoy</th></tr></thead><tbody class="divide-y divide-surface-container">' . $rows . '</tbody></table>'
      . ($data['hoy'] === null ? '<p class="text-xs text-secondary">Reportes no entregó las cifras de hoy de este inmueble.</p>' : '')
      . '<div class="text-xs text-on-surface space-y-1"><p class="font-bold">Qué se le propuso</p><ul class="list-disc pl-4">' . implode('', array_map(static fn(string $text): string => '<li>' . $e($text) . '</li>', $data['antes']['propuestas'] ?? [])) . '</ul><p><b>Qué respondió:</b> ' . $e($answer === '' ? 'todavía no ha respondido' : OwnerNotices::summary($data['aviso'])) . '.</p></div>';
    return ['titulo' => $data['titulo'], 'estado' => 'Informe enviado el ' . date('d/m/Y', (int) $data['fila']['enviado']) . '.', 'html' => $html];
  }

  /** @param \Closure(mixed):string $e */
  private static function approvalDialog(\Closure $e): string
  {
    ob_start(); ?>
      <dialog data-owner-approval-dialog aria-labelledby="scm-owner-approval-title" class="m-auto rounded-3xl p-0 w-[min(760px,94vw)] max-h-[92vh] overflow-y-auto border border-surface-container shadow-xl backdrop:bg-inverse-surface/40">
        <form method="dialog" class="p-6 space-y-4" data-owner-approval-form>
          <?php echo self::dialogHead('fact_check', 'scm-owner-approval-title'); ?>
          <div class="space-y-4" data-owner-dialog-body></div>
          <div data-owner-return hidden><label class="block text-xs font-bold text-on-surface">¿Qué hay que corregir? *
            <textarea name="motivo" rows="3" maxlength="<?php echo OwnerNotices::MAX_DETAIL; ?>" class="mt-1.5 <?php echo self::INPUT; ?>" placeholder="Se le envía al consultor/a del inmueble"></textarea>
          </label></div>
          <div class="sticky bottom-0 -mx-6 -mb-6 px-6 py-4 bg-surface-container-lowest border-t border-surface-container flex flex-wrap items-center justify-end gap-2">
            <p class="text-xs text-error flex-1 min-w-[200px]" role="alert" data-owner-dialog-error hidden></p>
            <button type="button" data-owner-return-open class="<?php echo self::SECONDARY; ?> !px-4 !py-2"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">undo</span><span>Devolver</span></button>
            <button type="submit" value="aprobar" class="<?php echo self::PRIMARY; ?> !px-4 !py-2"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">send</span>Aprobar y enviar</button>
          </div>
        </form>
      </dialog>
    <?php return (string) ob_get_clean();
  }

  /** @param \Closure(mixed):string $e */
  private static function followUpDialog(\Closure $e): string
  {
    ob_start(); ?>
      <dialog data-owner-review-dialog aria-labelledby="scm-owner-review-title" class="m-auto rounded-3xl p-0 w-[min(560px,94vw)] max-h-[92vh] overflow-y-auto border border-surface-container shadow-xl backdrop:bg-inverse-surface/40">
        <form method="dialog" class="p-6 space-y-4" data-owner-review-form>
          <?php echo self::dialogHead('event_repeat', 'scm-owner-review-title'); ?>
          <div class="space-y-4" data-owner-dialog-body></div>
          <label class="block text-xs font-bold text-on-surface">¿Qué se va a hacer? *
            <select name="resultado" class="mt-1.5 <?php echo self::INPUT; ?>"><option value="">Elige…</option><?php foreach (OwnerReportReviews::RESULTS as $key => $label): ?><option value="<?php echo $e($key); ?>"><?php echo $e($label); ?></option><?php endforeach; ?></select>
          </label>
          <label class="block text-xs font-bold text-on-surface">Detalle
            <textarea name="nota" rows="3" maxlength="<?php echo OwnerNotices::MAX_DETAIL; ?>" class="mt-1.5 <?php echo self::INPUT; ?>" placeholder="Queda en el historial del inmueble"></textarea>
          </label>
          <p class="text-xs text-secondary">Esto no cambia el inmueble ni le escribe al propietario.</p>
          <p class="text-xs text-error" role="alert" data-owner-dialog-error hidden></p>
          <div class="flex justify-end gap-2"><button type="submit" class="<?php echo self::PRIMARY; ?> !px-4 !py-2"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">save</span>Guardar revisión</button></div>
        </form>
      </dialog>
    <?php return (string) ob_get_clean();
  }

  private static function dialogHead(string $icon, string $id): string
  {
    return '<div class="flex items-start gap-3"><div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined" aria-hidden="true">' . $icon . '</span></div>'
      . '<div class="min-w-0 flex-1"><h2 id="' . $id . '" class="text-base font-bold text-on-surface" data-owner-dialog-title></h2><p class="text-xs text-secondary" data-owner-dialog-state></p></div>'
      . '<button type="button" data-owner-notice-cancel class="w-8 h-8 rounded-xl hover:bg-surface-container text-secondary flex items-center justify-center cursor-pointer" aria-label="Cerrar" data-scm-tip="Cerrar"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span></button></div>';
  }

  /** @param \Closure(mixed):string $e */
  private static function dialog(\Closure $e): string
  {
    ob_start(); ?>
      <dialog data-owner-notice-dialog aria-labelledby="scm-owner-notice-title" class="m-auto rounded-3xl p-0 w-[min(520px,92vw)] max-h-[92vh] overflow-y-auto border border-surface-container shadow-xl backdrop:bg-inverse-surface/40">
        <form method="dialog" class="p-6 space-y-4" data-owner-notice-form>
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined" aria-hidden="true">call</span></div>
            <div><h2 id="scm-owner-notice-title" class="text-base font-bold text-on-surface">¿Qué respondió el propietario?</h2><p class="text-xs text-secondary" data-owner-notice-label></p></div>
          </div>
          <label class="block text-xs font-bold text-on-surface">Respuesta *
            <select name="respuesta" class="mt-1.5 <?php echo self::INPUT; ?>">
              <option value="">Elige…</option>
              <?php foreach (OwnerNotices::ANSWERS as $key => $answer): if ($key === 'llamar') continue; ?><option value="<?php echo $e($key); ?>"><?php echo $e($answer[1]); ?></option><?php endforeach; ?>
            </select>
          </label>
          <div data-owner-notice-how hidden><label class="block text-xs font-bold text-on-surface">¿Cómo se arrendó o se vendió?
            <select name="como" class="mt-1.5 <?php echo self::INPUT; ?>"><option value="">No se sabe</option><?php foreach (OwnerNotices::HOW as $key => $label): ?><option value="<?php echo $e($key); ?>"><?php echo $e($label); ?></option><?php endforeach; ?></select>
          </label></div>
          <div data-owner-notice-price hidden><label class="block text-xs font-bold text-on-surface">Precio que pide <span class="font-normal text-secondary">(si cambió)</span>
            <input type="text" name="precio" inputmode="numeric" maxlength="20" class="mt-1.5 <?php echo self::INPUT; ?>" placeholder="Por ejemplo: 1.800.000">
          </label></div>
          <label class="block text-xs font-bold text-on-surface">Detalle
            <textarea name="detalle" rows="3" maxlength="<?php echo OwnerNotices::MAX_DETAIL; ?>" class="mt-1.5 <?php echo self::INPUT; ?>" placeholder="Qué dijo, para que quede en el historial del inmueble"></textarea>
          </label>
          <p class="text-xs text-secondary">Esto no cambia el inmueble. Después actualízalo o despublícalo.</p>
          <p class="text-xs text-error" role="alert" data-owner-notice-error hidden></p>
          <div class="flex justify-end gap-2">
            <button type="button" data-owner-notice-cancel class="px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold border border-outline-variant/30 cursor-pointer">Cancelar</button>
            <button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">save</span>Guardar</button>
          </div>
        </form>
      </dialog>
    <?php return (string) ob_get_clean();
  }
}
