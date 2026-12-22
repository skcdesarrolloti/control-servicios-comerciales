<?php

declare(strict_types=1);

namespace SCM\Commercial\OwnerNotices;

use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\CommercialPropertyOperationService;
use SCM\Core\Database;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\SharedNotificationsBridge;

/**
 * El mensaje al propietario para confirmar los datos de sus inmuebles antes de que venza su actualización: un correo y un
 * WhatsApp por envío, aunque sean varios inmuebles, por la cola de shared-notifications. No dice nada de otros clientes:
 * solo cuántas personas preguntaron. Plantilla en docs/avisos-a-propietarios.md.
 */
final class OwnerNoticeMessenger
{
  public const TEMPLATE = 'scm_propietario_confirmar_inmueble_v1';

  /** @var callable(string|list<string>,string,string,array<string,mixed>):void */
  private $enqueue;
  /** @var callable(string,string,list<array<string,mixed>>,array<string,mixed>):void */
  private $whatsapp;

  /**
   * @param (callable(string|list<string>,string,string,array<string,mixed>):void)|null $enqueue
   * @param (callable(string,string,list<array<string,mixed>>,array<string,mixed>):void)|null $whatsapp
   */
  public function __construct(Database $db, ?callable $enqueue = null, ?callable $whatsapp = null)
  {
    // EmailQueue no avisa si la cola no está: aquí hace falta saberlo para no dar por avisado a quien no recibió nada.
    $this->enqueue = $enqueue ?? static function ($to, string $subject, string $html, array $options) use ($db): void {
      if ((new SharedNotificationsBridge($db))->queue() === null) throw new \RuntimeException('La cola de notificaciones no está disponible.');
      (new EmailQueue($db))->enqueue($to, $subject, $html, $options);
    };
    $this->whatsapp = $whatsapp ?? static function (string $phone, string $template, array $components, array $options) use ($db): void {
      $bridge = new SharedNotificationsBridge($db);
      $queue = $bridge->queue();
      if ($queue === null) throw new \RuntimeException('La cola de notificaciones no está disponible.');
      $queue->enqueueWhatsAppOfficialTemplate($phone, $template, $components, $options + ['project_code' => $bridge->projectCode(), 'created_by' => 'control-servicios-comerciales']);
    };
  }

  /** Clave de la cola de cada canal: con ella el listado sabe si salió. */
  public static function dedupe(int $group, string $channel): string
  {
    return 'propietario-aviso:' . $group . ':' . $channel;
  }

  /** «Apartamento en Manga». @param array<string,mixed> $property */
  public static function name(array $property): string
  {
    $type = trim((string) ($property['tipo_inmueble'] ?? '')) ?: 'Inmueble';
    $zone = trim(strip_tags((string) ($property['barrio'] ?? '')));
    return $type . ($zone !== '' ? ' en ' . $zone : '');
  }

  /** «Canon $ 1.800.000 · Venta $ 350.000.000», según lo que se ofrece. @param array<string,mixed> $property */
  public static function price(array $property): string
  {
    $business = mb_strtolower((string) ($property['tipo_negocio'] ?? ''), 'UTF-8');
    $out = [];
    foreach (['arriendo' => ['precio_arriendo', 'Canon'], 'venta' => ['precio_venta', 'Venta']] as $kind => [$column, $label]) {
      $raw = trim((string) ($property[$column] ?? ''));
      $value = is_numeric($raw) && !preg_match('/^\d{1,3}\.\d{3}$/', $raw) ? (float) $raw : (float) preg_replace('/\D+/', '', $raw);
      if (str_contains($business, $kind) && $value > 0) $out[] = $label . ' $ ' . number_format($value, 0, ',', '.');
    }
    return implode(' · ', $out);
  }

  /** «15 de enero de 2027» */
  public static function day(int $at): string
  {
    $months = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    return date('j', $at) . ' de ' . $months[(int) date('n', $at) - 1] . ' de ' . date('Y', $at);
  }

  /**
   * @param list<array<string,mixed>> $properties Los del envío: codigo, tipo_inmueble, barrio, precios, vence, interesados y cotizaciones.
   * @param array{nombre:string,correo:string,celular:string,indicativo:string} $to Sin correo o sin celular, no se manda por ese canal.
   * @param array<string,mixed> $consultant Fila del funcionario.
   * @return array{correo:bool,whatsapp:bool} Lo que quedó en la cola.
   */
  public function send(int $group, array $properties, array $to, array $consultant, bool $trial, int $now): array
  {
    $sent = ['correo' => false, 'whatsapp' => false];
    $reference = OwnerNoticeAccess::reference($group, $now + OwnerNoticeAccess::TTL);
    $line = CommercialCallsNotifier::contactLine(['nombre_empleado' => (string) ($consultant['nombre'] ?? ''), 'correo_empleado' => (string) ($consultant['correo'] ?? ''), 'celular_empleado' => (string) ($consultant['celular'] ?? '')]);
    $several = count($properties) > 1;
    $due = min(array_map(static fn(array $property): int => (int) $property['vence'], $properties));
    $late = $due <= $now;
    $codes = array_map(static fn(array $property): string => '#' . $property['codigo'], $properties);
    $name = trim($to['nombre']) ?: 'propietario/a';

    if ($to['correo'] !== '') {
      $e = static fn(string $value): string => EmailTemplate::e($value);
      $p = static fn(string $html): string => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
      $cards = '';
      foreach ($properties as $property) {
        $facts = array_filter([
          self::price($property) !== '' ? '<b>' . $e(self::price($property)) . '</b>' : '',
          self::interest($property) !== '' ? $e(self::interest($property)) : '',
        ]);
        $cards .= '<div style="margin:0 0 12px;padding:14px 16px;border:1px solid #dfe3ee;border-radius:14px;text-align:center;font-size:15px;line-height:1.6;color:#061d49;"><b>#' . $e((string) $property['codigo']) . ' · ' . $e(self::name($property)) . '</b>' . ($facts !== [] ? '<br>' . implode('<br>', $facts) : '') . '</div>';
      }
      $body = ($trial ? $p('<b>PRUEBA:</b> este mensaje sería para el propietario. No se le envió.') : '')
        . $p('Queremos confirmar con usted que los datos ' . ($several ? 'de sus inmuebles' : 'de su inmueble') . ' siguen siendo los mismos.') . $cards
        . $p($late
          ? ($several ? 'Están' : 'Está') . ' sin confirmar desde el <b>' . $e(self::day($due)) . '</b>, y mientras tanto no podemos ' . ($several ? 'incluirlos' : 'incluirlo') . ' en cotizaciones.'
          : 'Por favor respóndanos antes del <b>' . $e(self::day($due)) . '</b>: después de esa fecha no podemos ' . ($several ? 'incluirlos' : 'incluirlo') . ' en cotizaciones hasta ' . ($several ? 'confirmarlos' : 'confirmarlo') . '.')
        . $p('Con el botón nos dice si sigue disponible, si algo cambió o si prefiere que lo llamemos. No necesita usuario ni contraseña.')
        . $p('<b>Su consultor/a asignado es</b> ' . $e($line) . '.') . $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
      $buttons = [['url' => OwnerNoticeAccess::url($reference), 'label' => $several ? 'Confirmar mis inmuebles' : 'Confirmar mi inmueble']];
      if (!$several) $buttons[] = ['url' => CommercialPropertyOperationService::PROPERTY_URL . $properties[0]['codigo'], 'label' => 'Ver mi inmueble'];
      $html = str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render('Apreciado/a ' . $name, $body . '<div style="text-align:center;">' . EmailTemplate::buttons($buttons) . '</div>'));
      try {
        ($this->enqueue)($to['correo'], ($trial ? 'PRUEBA · ' : '') . ($several ? 'Sus inmuebles ' . self::list($codes) . ': ¿siguen disponibles?' : 'Su inmueble ' . $codes[0] . ': ¿sigue disponible?'), $html,
          ['source_module' => 'inmuebles', 'provider' => 'email_smtp', 'dedupe_key' => self::dedupe($group, 'correo')]);
        $sent['correo'] = true;
      } catch (\Throwable $exception) {
        error_log('[avisos-propietario:correo] ' . $exception->getMessage());
      }
    }

    $phone = CommercialCallsNotifier::phone($to['celular'], $to['indicativo'] ?: '57');
    if ($phone !== '') {
      $values = [($trial ? 'PRUEBA ' : '') . $name, $several ? self::list($codes) : $codes[0] . ' · ' . self::name($properties[0]), self::day($due), $several ? 'el de cada inmueble está en el enlace' : (self::price($properties[0]) ?: 'por confirmar'), $line];
      $components = [
        ['type' => 'body', 'parameters' => array_map(static fn(string $value): array => ['type' => 'text', 'text' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, 180) ?: '-'], $values)],
        ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $reference]]],
      ];
      try {
        ($this->whatsapp)($phone, self::TEMPLATE, $components, ['source_module' => 'inmuebles-whatsapp', 'dedupe_key' => self::dedupe($group, 'whatsapp'), 'priority' => 100, 'template_language' => CommercialCallsNotifier::TEMPLATE_LANGUAGE]);
        $sent['whatsapp'] = true;
      } catch (\Throwable $exception) {
        error_log('[avisos-propietario:whatsapp] ' . $exception->getMessage());
      }
    }
    return $sent;
  }

  /** Lo que ha pasado con el inmueble, solo si hay algo que contar. @param array<string,mixed> $property */
  public static function interest(array $property): string
  {
    $people = (int) ($property['interesados'] ?? 0);
    $quotes = (int) ($property['cotizaciones'] ?? 0);
    $parts = array_filter([
      $people > 0 ? ($people === 1 ? '1 persona preguntó por él' : $people . ' personas preguntaron por él') : '',
      $quotes > 0 ? 'lo incluimos en ' . $quotes . ($quotes === 1 ? ' cotización' : ' cotizaciones') : '',
    ]);
    return $parts === [] ? '' : 'En los últimos ' . OwnerNotices::INTEREST_DAYS . ' días ' . implode(' y ', $parts) . '.';
  }

  /** «#84016, #84017 y 3 más» @param list<string> $codes */
  private static function list(array $codes): string
  {
    return count($codes) <= 4 ? implode(', ', $codes) : implode(', ', array_slice($codes, 0, 3)) . ' y ' . (count($codes) - 3) . ' más';
  }
}
