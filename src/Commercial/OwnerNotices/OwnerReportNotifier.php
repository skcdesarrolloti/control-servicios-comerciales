<?php

declare(strict_types=1);

namespace SCM\Commercial\OwnerNotices;

use SCM\Commercial\CommercialInternalNotifications;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;

/**
 * Los correos internos de los informes a propietarios: a quien los aprueba, uno al día con lo que hay por aprobar y por
 * revisar; al consultor/a, el informe que le devolvieron. En prueba, solo le llegan a esa persona.
 */
final class OwnerReportNotifier
{
  public const EVENT = 'propietario_informes';
  /** Día del último resumen: «AAAA-MM-DD» y a quién (prueba o equipo). */
  public const SETTING = 'commercial_owner_report_digest';
  private const LIMIT = 10;

  /** @var callable(string|list<string>,string,string,array<string,mixed>):void */
  private $enqueue;

  /** @param (callable(string|list<string>,string,string,array<string,mixed>):void)|null $enqueue */
  public function __construct(private Database $db, private Settings $settings, ?callable $enqueue = null)
  {
    $this->enqueue = $enqueue ?? [new EmailQueue($db), 'enqueue'];
  }

  /**
   * @param list<array<string,mixed>> $approve @param list<array<string,mixed>> $review Con los datos del inmueble.
   * @param array<string,mixed>|null $trial La persona de la prueba.
   */
  public function digest(array $approve, array $review, ?array $trial, int $now): void
  {
    $today = date('Y-m-d', $now) . '|' . ($trial === null ? 'equipo' : 'prueba');
    if ($this->settings->get(self::SETTING, '') === $today) return;
    // Los marcados en Notificaciones internas y quien aprobó lo que hay que revisar.
    $to = $trial !== null ? [(string) ($trial['correo'] ?? '')] : array_merge((new CommercialInternalNotifications($this->db, $this->settings))->emails(self::EVENT), $this->emails(array_column($review, 'responsable')));
    $to = array_values(array_unique(array_filter(array_map('trim', $to))));
    if ($to === []) return;
    $parts = array_filter([$approve !== [] ? count($approve) . ' por aprobar' : '', $review !== [] ? count($review) . ' por revisar' : '']);
    $body = ($trial !== null ? self::p('<b>PRUEBA:</b> este resumen le llegaría a quien aprueba los informes.') : '')
      . ($approve !== [] ? self::p('Estos informes esperan tu aprobación. Mientras tanto no se le escribe al propietario.') . self::cards($approve, static fn(array $row): string => 'La actualización vence el ' . OwnerNoticeMessenger::day((int) $row['vence'])) : '')
      . ($review !== [] ? self::p('Y ya es hora de mirar cómo van estos inmuebles después del informe que recibió su propietario.') . self::cards($review, static fn(array $row): string => 'Informe enviado el ' . OwnerNoticeMessenger::day((int) $row['enviado'])) : '');
    $this->send($to, ($trial !== null ? 'PRUEBA · ' : '') . 'Informes a propietarios: ' . implode(' y ', $parts), 'Informes a propietarios', $body, $approve !== [] ? 'por_aprobar' : 'por_revisar', 'informes-propietarios:' . $today);
    $this->settings->set(self::SETTING, $today, 0, true);
  }

  /** @param list<array<string,mixed>> $rows @param array<string,mixed> $person El consultor/a o la persona de la prueba. */
  public function returned(array $rows, string $reason, array $person, string $by, bool $trial, int $now): void
  {
    $mail = trim((string) ($person['correo'] ?? ''));
    if ($mail === '') return;
    $codes = implode(', ', array_map(static fn(array $row): string => '#' . $row['codigo'], $rows));
    $body = ($trial ? self::p('<b>PRUEBA:</b> este correo le llegaría al consultor/a del inmueble.') : '')
      . self::p('<b>' . EmailTemplate::e($by ?: 'Quien aprueba los informes') . '</b> devolvió el informe para el propietario. No se le envió.')
      . self::cards($rows, static fn(array $row): string => 'La actualización vence el ' . OwnerNoticeMessenger::day((int) $row['vence']))
      . self::p('<b>Qué hay que corregir:</b> ' . nl2br(EmailTemplate::e($reason))) . self::p('Cuando esté corregido, pídelo de nuevo con el botón <b>Pedir aprobación</b>.');
    $this->send([$mail], ($trial ? 'PRUEBA · ' : '') . 'Corrige antes de escribirle al propietario · ' . $codes, 'Informe devuelto', $body, 'sin_avisar', 'informe-devuelto:' . implode('-', array_column($rows, 'id')) . ':' . $now);
  }

  /** @param list<string> $to */
  private function send(array $to, string $subject, string $title, string $body, string $group, string $key): void
  {
    $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '';
    $button = $base === '' ? '' : '<div style="text-align:center;">' . EmailTemplate::buttons([['url' => $base . '/index.php?tab=inmuebles&property_subtab=avisos_propietario&grupo_aviso=' . $group, 'label' => 'Ver en el panel']]) . '</div>';
    ($this->enqueue)($to, $subject, str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render($title, $body . $button)), ['source_module' => 'inmuebles', 'provider' => 'email_smtp', 'dedupe_key' => $key]);
  }

  /** @param list<string> $ids @return list<string> */
  private function emails(array $ids): array
  {
    $ids = array_values(array_unique(array_filter(array_map('trim', $ids))));
    return $ids === [] ? [] : array_values(array_map('strval', $this->db->getCol('SELECT `correo` FROM `' . $this->db->table('jet_cct_funcionarios') . "` WHERE `activo` = 'Si' AND TRIM(`id_empleado`) IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids)));
  }

  private static function p(string $html): string
  {
    return '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
  }

  /** @param list<array<string,mixed>> $rows @param \Closure(array<string,mixed>):string $detail */
  private static function cards(array $rows, \Closure $detail): string
  {
    $html = '';
    foreach (array_slice($rows, 0, self::LIMIT) as $row) $html .= '<div style="margin:0 0 12px;padding:14px 16px;border:1px solid #dfe3ee;border-radius:14px;text-align:center;font-size:15px;line-height:1.6;color:#061d49;"><b>#' . EmailTemplate::e((string) $row['codigo']) . ' · ' . EmailTemplate::e(OwnerNoticeMessenger::name($row)) . '</b><br>' . EmailTemplate::e($detail($row)) . '.</div>';
    return $html . (count($rows) > self::LIMIT ? self::p('Y ' . (count($rows) - self::LIMIT) . ' más en el panel.') : '');
  }
}
