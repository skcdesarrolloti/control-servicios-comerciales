<?php

declare(strict_types=1);

namespace SCM\Commercial\Reports;

use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\SharedNotificationsBridge;
use SCM\Support\StaffPanelLink;

/**
 * Aviso a los funcionarios marcados en Configuración › Notificaciones internas cuando alguien crea su cuenta de cobro.
 * Cada tipo de reporte es su propio evento (comerciales y de avisos), con sus destinatarios y su pestaña: un solo correo
 * a los marcados (el primero como destinatario y los demás en copia) y un WhatsApp a cada uno con su enlace firmado
 * (StaffPanelLink), que abre esa cuenta. Quien la creó no recibe aviso de lo suyo. Si la cola falla, la cuenta ya quedó
 * creada: se registra el error y no se reporta.
 */
final class CommercialBillingNotifier
{
  public const EVENT_COMMERCIAL = 'cuenta_cobro_comercial';
  public const EVENT_SIGNS = 'cuenta_cobro_avisos';
  /** Plantilla de WhatsApp de los dos eventos (docs/plantillas-whatsapp-reportes.md). */
  public const TEMPLATE = 'scm_cuenta_cobro_creada_funcionario_v1';

  /** evento => [tipo que se lee en el aviso, destino del enlace, dónde se revisa]. */
  private const KINDS = [
    self::EVENT_COMMERCIAL => ['Reportes comerciales', StaffPanelLink::BILLING_COMMERCIAL, 'Reportes › Cuentas de cobro'],
    self::EVENT_SIGNS => ['Reportes de avisos', StaffPanelLink::BILLING_SIGNS, 'Reportes de avisos › Cuentas de cobro'],
  ];

  private Database $db;
  private CommercialInternalNotifications $internal;
  /** @var callable(string|list<string>,string,string,array<string,mixed>):void */
  private $enqueue;
  /** @var callable(string,string,list<array<string,mixed>>,array<string,mixed>):void */
  private $whatsapp;

  /**
   * @param (callable(string|list<string>,string,string,array<string,mixed>):void)|null $enqueue Correo; por defecto, shared-notifications.
   * @param (callable(string,string,list<array<string,mixed>>,array<string,mixed>):void)|null $whatsapp Por defecto, shared-notifications.
   */
  public function __construct(Database $db, Settings $settings, ?callable $enqueue = null, ?callable $whatsapp = null)
  {
    $this->db = $db;
    $this->internal = new CommercialInternalNotifications($db, $settings);
    $this->enqueue = $enqueue ?? [new EmailQueue($db), 'enqueue'];
    $this->whatsapp = $whatsapp ?? static function (string $phone, string $template, array $components, array $options) use ($db): void {
      $bridge = new SharedNotificationsBridge($db);
      $queue = $bridge->queue();
      if ($queue !== null) {
        $queue->enqueueWhatsAppOfficialTemplate($phone, $template, $components, $options + ['project_code' => $bridge->projectCode(), 'created_by' => 'control-servicios-comerciales']);
      }
    };
  }

  /**
   * @param array<string,mixed> $account La cuenta recién creada (account() del servicio de su tipo).
   * @return int Cuántas personas recibieron el aviso (por correo o WhatsApp).
   */
  public function created(string $event, array $account): int
  {
    if (!isset(self::KINDS[$event])) {
      throw new \InvalidArgumentException('Evento de cuenta de cobro desconocido: ' . $event);
    }
    [$kind, $destination, $where] = self::KINDS[$event];
    $id = (int) ($account['id'] ?? 0);
    $number = trim((string) ($account['numero'] ?? ''));
    $authorId = trim((string) ($account['id_empleado'] ?? ''));
    $author = $this->employee($authorId);
    $name = $author['nombre'] !== '' ? $author['nombre'] : (trim((string) ($account['funcionario'] ?? '')) ?: 'Un funcionario');
    $total = '$' . number_format((int) ($account['total'] ?? 0), 0, ',', '.');
    $count = (int) ($account['cantidad'] ?? count((array) ($account['reportes'] ?? [])));
    $reports = $count . ' ' . ($count === 1 ? 'reporte' : 'reportes');
    $period = self::date((string) ($account['fecha_inicio'] ?? '')) . ' a ' . self::date((string) ($account['fecha_fin'] ?? ''));
    $late = !empty($account['fuera_plazo']);
    $reached = [];

    $emails = array_values(array_filter($this->internal->emails($event), static fn(string $email): bool => strcasecmp($email, $author['correo']) !== 0));
    if ($emails !== []) {
      $e = static fn(string $value): string => EmailTemplate::e($value);
      $p = static fn(string $html): string => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
      $body = $p('<b>' . $e($name) . '</b> creó la cuenta de cobro <b>' . $e($number) . '</b> de <b>' . $e(mb_strtolower($kind, 'UTF-8')) . '</b>.')
        . $p('Total <b>' . $e($total) . '</b> · ' . $e($reports) . ' · período ' . $e($period) . '.')
        . ($late ? $p('<b>Quedó marcada fuera de plazo.</b>') : '')
        . $p('Revísala en ' . $e($where) . ' y márcala como pagada cuando se pague.')
        . $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
      $html = str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render('Cuenta de cobro ' . $number, $body
        . '<div style="text-align:center;">' . EmailTemplate::buttons([['url' => StaffPanelLink::openUrl($destination, $id), 'label' => 'Ver la cuenta de cobro']]) . '</div>'));
      $payload = filter_var($author['correo'], FILTER_VALIDATE_EMAIL) !== false ? ['reply_to' => $author['correo']] : [];
      try {
        ($this->enqueue)($emails, 'Cuenta de cobro ' . $number . ' de ' . $name . ' · ' . $total, $html, ['source_module' => 'cuentas-cobro', 'provider' => 'email_smtp', 'dedupe_key' => $event . ':' . $id . ':correo', 'payload' => $payload]);
        foreach ($this->internal->recipients($event, 'correo') as $person) {
          if (in_array($person['correo'], $emails, true)) $reached[$person['id']] = true;
        }
      } catch (\Throwable $exception) {
        error_log('[cuentas-cobro:correo] ' . $event . ': ' . $exception->getMessage());
      }
    }

    $contact = CommercialCallsNotifier::contactLine(['nombre_empleado' => $name, 'correo_empleado' => $author['correo'], 'celular_empleado' => $author['celular']]);
    foreach ($this->internal->recipients($event, 'whatsapp') as $person) {
      $phone = CommercialCallsNotifier::phone($person['celular'], '57');
      if ($person['id'] === $authorId || $phone === '') {
        continue;
      }
      $values = [trim((string) strtok($person['nombre'], ' ')) ?: 'equipo', $kind, $number, $total . ($late ? ' (fuera de plazo)' : ''), $reports, $period, $contact];
      // Botón dinámico: en Meta la URL fija termina en index.php?ir={{1}}; aquí va el enlace firmado de la persona, que
      // inicia su sesión y abre esa cuenta.
      $components = [
        ['type' => 'body', 'parameters' => array_map(static fn(string $value): array => ['type' => 'text', 'text' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, 180) ?: '-'], $values)],
        ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => StaffPanelLink::reference($destination, $person['id'], null, $id)]]],
      ];
      try {
        ($this->whatsapp)($phone, self::TEMPLATE, $components, ['source_module' => 'cuentas-cobro-whatsapp', 'dedupe_key' => $event . ':' . $id . ':whatsapp:' . $person['id'], 'priority' => 100, 'template_language' => CommercialCallsNotifier::TEMPLATE_LANGUAGE]);
        $reached[$person['id']] = true;
      } catch (\Throwable $exception) {
        error_log('[cuentas-cobro:whatsapp] ' . $event . ': ' . $exception->getMessage());
      }
    }
    return count($reached);
  }

  /** @return array{nombre:string,correo:string,celular:string} */
  private function employee(string $id): array
  {
    $row = $id !== '' ? $this->db->getRow('SELECT `nombre`, `correo`, `celular` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [$id]) : null;
    return ['nombre' => trim((string) ($row['nombre'] ?? '')), 'correo' => trim((string) ($row['correo'] ?? '')), 'celular' => trim((string) ($row['celular'] ?? ''))];
  }

  private static function date(string $value): string
  {
    $ts = $value !== '' ? strtotime($value) : false;
    return $ts ? date('d/m/Y', $ts) : ($value !== '' ? $value : '-');
  }
}
