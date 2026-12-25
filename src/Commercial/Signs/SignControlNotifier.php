<?php

declare(strict_types=1);

namespace SCM\Commercial\Signs;

use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\FollowUp\FollowUpTrial;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Routes\RouteCatalog;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;

/**
 * Los dos correos diarios de Avisos por resolver: a Mercadeo, qué hay que hacer y qué salió desde el resumen anterior; a
 * Gerencia, cómo va cada ruta, lo que lleva más de un día sin atender y lo que no tiene responsable. Los destinatarios se eligen
 * en Notificaciones internas. En prueba, los dos le llegan solo a esa persona. Nunca se le escribe al propietario.
 */
final class SignControlNotifier
{
  public const TEAM = 'avisos_por_resolver';
  public const MANAGEMENT = 'avisos_resumen';
  /** Cuándo salió el último de cada uno: evento => [día|a quién, hora]. */
  public const SETTING = 'commercial_sign_digest';
  private const LIMIT = 12;

  /** @var callable(string|list<string>,string,string,array<string,mixed>):void */
  private $enqueue;
  private string $only;

  /** @param (callable(string|list<string>,string,string,array<string,mixed>):void)|null $enqueue */
  public function __construct(private Database $db, private Settings $settings, ?callable $enqueue = null)
  {
    $this->enqueue = $enqueue ?? [new EmailQueue($db), 'enqueue'];
    $this->only = ModuleActivation::scope($settings, ModuleActivation::SIGNS);
  }

  /** Revisa y, una vez al día, avisa. @return array{abiertas:int,nuevas:int,cerradas:int,correos:int} */
  public function run(int $now): array
  {
    if ($this->only === ModuleActivation::OFF) return ['abiertas' => 0, 'nuevas' => 0, 'cerradas' => 0, 'correos' => 0];
    $control = new SignControl($this->db);
    $result = $control->sync($now);
    return $result + ['correos' => $this->digest($control, $now)];
  }

  private function digest(SignControl $control, int $now): int
  {
    $day = date('Y-m-d', $now) . '|' . ($this->only === '' ? 'equipo' : 'prueba');
    $last = $this->settings->get(self::SETTING, []);
    $last = is_array($last) ? $last : [];
    $due = array_filter([self::TEAM, self::MANAGEMENT], static fn(string $event): bool => ($last[$event][0] ?? '') !== $day);
    if ($due === []) return 0;
    $trial = FollowUpTrial::supervisors($this->db, $this->only);
    $cases = $control->cases($now);
    $open = array_values(array_filter($cases['filas'], static fn(array $item): bool => $item['motivos'] !== []));
    $sent = 0;
    foreach ($due as $event) {
      $to = $trial === null ? (new CommercialInternalNotifications($this->db, $this->settings))->emails($event) : array_column($trial, 'correo');
      $to = array_values(array_unique(array_filter(array_map(static fn($mail): string => trim((string) $mail), $to))));
      // Sin nada pendiente o sin a quién escribirle no sale nada, y se vuelve a mirar en la siguiente revisión.
      if ($to === [] || $open === []) continue;
      [$subject, $body, $group] = $event === self::TEAM ? self::team($open, (int) ($last[$event][1] ?? 0)) : self::management($open, $cases, $now);
      $test = $trial !== null;
      ($this->enqueue)($to, ($test ? 'PRUEBA · ' : '') . $subject, str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render('Avisos en fachada',
        ($test ? self::p('<b>PRUEBA:</b> este correo le llegaría a ' . ($event === self::TEAM ? 'Mercadeo' : 'Gerencia') . '.') : '') . $body . self::button($group))),
        ['source_module' => 'inmuebles', 'provider' => 'email_smtp', 'dedupe_key' => $event . ':' . $day]);
      $last[$event] = [$day, $now];
      $sent++;
    }
    if ($sent > 0) $this->settings->set(self::SETTING, $last, 0, true);
    return $sent;
  }

  /** @param list<array<string,mixed>> $open @return array{0:string,1:string,2:string} */
  private static function team(array $open, int $since): array
  {
    $counts = self::counts($open);
    $late = array_values(array_filter($open, static fn(array $item): bool => in_array($item['motivos'][0]['motivo'], ['vencido', 'atrasado', 'sin_fecha'], true)));
    $new = $since > 0 ? array_values(array_filter($open, static fn(array $item): bool => max(array_column($item['motivos'], 'detectada')) > $since)) : [];
    $list = $new !== [] ? $new : ($late !== [] ? $late : $open);
    $title = $new !== [] ? 'Lo nuevo desde el resumen anterior:' : 'Los más urgentes:';
    return [self::plural($counts['por_atender'], 'aviso por atender', 'avisos por atender'),
      self::p('Hoy hay ' . self::summary($counts) . '.') . self::p('<b>' . $title . '</b>') . self::cards($list), 'todos'];
  }

  /**
   * @param list<array<string,mixed>> $open @param array{filas:list<array<string,mixed>>,avisos:int,rutas:list<array<string,mixed>>} $cases
   * @return array{0:string,1:string,2:string}
   */
  private static function management(array $open, array $cases, int $now): array
  {
    $counts = self::counts($open);
    $today = (int) strtotime(date('Y-m-d', $now) . ' 00:00:00');
    $waiting = count(array_filter($open, static fn(array $item): bool => array_filter($item['motivos'], static fn(array $reason): bool => $reason['detectada'] > 0 && $reason['detectada'] < $today) !== []));
    $alone = array_filter($cases['rutas'], static fn(array $route): bool => $route['responsable'] === null || !$route['responsable']['activo']);
    $rows = '';
    foreach (array_merge($cases['rutas'], [['nombre' => '', 'responsable' => null]]) as $route) {
      $own = self::counts(array_values(array_filter($open, static fn(array $item): bool => $item['ruta'] === $route['nombre'])));
      if ($own['por_atender'] + $own['ruta'] === 0) continue;
      $name = $route['nombre'] === '' ? 'Sin ruta' : RouteCatalog::label($route['nombre']);
      $owner = $route['nombre'] === '' ? '' : ($route['responsable']['nombre'] ?? 'Sin responsable');
      $rows .= '<tr><td style="padding:8px 10px;border-top:1px solid #dfe3ee;"><b>' . EmailTemplate::e($name) . '</b><br><span style="font-size:13px;color:#5a678a;">' . EmailTemplate::e($owner) . '</span></td>'
        . implode('', array_map(static fn(int $count): string => '<td style="padding:8px 10px;border-top:1px solid #dfe3ee;text-align:center;">' . $count . '</td>', [$own['vencidos'], $own['colocar'], $own['sin_fecha'], $own['ruta']])) . '</tr>';
    }
    $head = implode('', array_map(static fn(string $title): string => '<th style="padding:8px 10px;font-size:13px;color:#5a678a;">' . $title . '</th>', ['Ruta', 'Vencidos', 'Sin colocar', 'Sin fecha', 'Ruta por corregir']));
    $body = self::p('De ' . self::plural($cases['avisos'], 'inmueble que lleva', 'inmuebles que llevan') . ' aviso, hay ' . self::summary($counts) . '.')
      . ($waiting > 0 ? self::p('<b>' . self::plural($waiting, 'inmueble lleva', 'inmuebles llevan') . ' más de un día sin atender.</b>') : '')
      . ($alone !== [] ? self::p(count($alone) === count($cases['rutas']) ? 'Ninguna ruta tiene responsable.' : 'Sin responsable: ' . EmailTemplate::e(implode(', ', array_map(static fn(array $route): string => RouteCatalog::label($route['nombre']), $alone))) . '.') : '')
      . ($rows !== '' ? '<table role="presentation" width="100%" style="border-collapse:collapse;font-size:14px;color:#061d49;margin:0 0 18px;"><tr>' . $head . '</tr>' . $rows . '</table>' : '');
    return ['Resumen de avisos en fachada: ' . self::plural($counts['vencidos'], 'vencido', 'vencidos'), $body, 'todos'];
  }

  /** Inmuebles por grupo; por_atender = vencidos, atrasados y sin fecha, sin repetir. @param list<array<string,mixed>> $open @return array<string,int> */
  private static function counts(array $open): array
  {
    $out = ['por_atender' => 0, 'vencidos' => 0, 'colocar' => 0, 'por_vencer' => 0, 'sin_fecha' => 0, 'ruta' => 0];
    foreach ($open as $item) {
      $reasons = array_column($item['motivos'], 'motivo');
      if (array_intersect($reasons, ['vencido', 'atrasado', 'sin_fecha']) !== []) $out['por_atender']++;
      foreach (array_unique(array_map(static fn(string $reason): string => SignControl::REASONS[$reason][0], $reasons)) as $group) $out[$group]++;
    }
    return $out;
  }

  /** @param array<string,int> $counts */
  private static function summary(array $counts): string
  {
    $parts = array_values(array_filter([
      $counts['vencidos'] > 0 ? self::plural($counts['vencidos'], 'retoque vencido', 'retoques vencidos') : '',
      $counts['colocar'] > 0 ? self::plural($counts['colocar'], 'aviso sin colocar', 'avisos sin colocar') : '',
      $counts['por_vencer'] > 0 ? $counts['por_vencer'] . ' por vencer' : '',
      $counts['sin_fecha'] > 0 ? $counts['sin_fecha'] . ' sin fecha' : '',
      $counts['ruta'] > 0 ? $counts['ruta'] . ' con la ruta por corregir' : '',
    ]));
    $last = array_pop($parts);
    return $parts === [] ? (string) $last : implode(', ', $parts) . ' y ' . $last;
  }

  /** @param list<array<string,mixed>> $rows */
  private static function cards(array $rows): string
  {
    $html = '';
    foreach (array_slice($rows, 0, self::LIMIT) as $item) {
      $html .= '<div style="margin:0 0 10px;padding:12px 16px;border:1px solid #dfe3ee;border-radius:14px;font-size:15px;line-height:1.5;color:#061d49;"><b>#' . EmailTemplate::e($item['codigo']) . '</b> · ' . EmailTemplate::e(($item['barrio'] ?: 'Sin barrio') . ($item['ruta'] !== '' ? ' · ' . RouteCatalog::label($item['ruta']) : ''))
        . '<br>' . EmailTemplate::e(implode('. ', array_column($item['motivos'], 'texto'))) . '.</div>';
    }
    return $html . (count($rows) > self::LIMIT ? self::p('Y ' . (count($rows) - self::LIMIT) . ' más en el panel.') : '');
  }

  private static function button(string $group): string
  {
    $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '';
    return $base === '' ? '' : '<div style="text-align:center;">' . EmailTemplate::buttons([['url' => $base . '/index.php?tab=avisos&vista=resolver&grupo_aviso=' . $group, 'label' => 'Ver en el panel']]) . '</div>';
  }

  private static function plural(int $count, string $one, string $many): string
  {
    return $count . ' ' . ($count === 1 ? $one : $many);
  }

  private static function p(string $html): string
  {
    return '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
  }
}
