<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\SharedNotificationsBridge;

/**
 * Aviso de una solicitud nueva del propietario (la crea el menú del propietario y llama a public/owner-requests-api.php).
 * Al consultor/a del inmueble siempre (correo y WhatsApp) y a los marcados en Notificaciones internas › Solicitud de un
 * propietario (un solo correo con copia; su WhatsApp si se encendió). Todo por la cola de shared-notifications con el
 * código de este panel. Plantilla en docs/plantillas-whatsapp-inmuebles.md.
 */
final class CommercialOwnerRequestNotifier
{
  public const EVENT = 'propietario_solicitud';
  public const TEMPLATE_STAFF = 'scm_propietario_solicitud_funcionario_v1';

  /** @var callable(string|list<string>,string,string,array<string,mixed>):void */
  private $enqueue;
  /** @var callable(string,string,list<array<string,mixed>>,array<string,mixed>):void */
  private $whatsapp;

  /**
   * @param (callable(string|list<string>,string,string,array<string,mixed>):void)|null $enqueue
   * @param (callable(string,string,list<array<string,mixed>>,array<string,mixed>):void)|null $whatsapp
   */
  public function __construct(private Database $db, private Settings $settings, ?callable $enqueue = null, ?callable $whatsapp = null)
  {
    $this->enqueue = $enqueue ?? [new EmailQueue($db), 'enqueue'];
    $this->whatsapp = $whatsapp ?? static function (string $phone, string $template, array $components, array $options) use ($db): void {
      $bridge = new SharedNotificationsBridge($db);
      $queue = $bridge->queue();
      if ($queue !== null) $queue->enqueueWhatsAppOfficialTemplate($phone, $template, $components, $options + ['project_code' => $bridge->projectCode(), 'created_by' => 'control-servicios-comerciales']);
    };
  }

  /** Dónde se atiende: Inmuebles › Solicitudes del propietario. */
  public static function panelUrl(): string
  {
    return (defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '') . '/?tab=inmuebles&property_subtab=solicitudes_propietario';
  }

  /** @return array{correo:int,whatsapp:int} Cuántos avisos se encolaron. */
  public function created(int $id): array
  {
    $row = $this->request($id);
    $code = trim((string) ($row['id_inmueble'] ?? ''));
    $type = CommercialOwnerRequests::TYPES[CommercialOwnerRequests::type($row)];
    $owner = $this->ownerName($row);
    $message = trim((string) ($row['mensaje'] ?? ''));
    $price = trim((string) ($row['precio_solicitado'] ?? ''));
    $priceText = $price === '' ? '' : (is_numeric($price) ? '$ ' . number_format((float) $price, 0, ',', '.') : $price);
    $detail = trim(($priceText !== '' ? 'Precio pedido: ' . $priceText . '. ' : '') . $message);

    $e = static fn(string $value): string => EmailTemplate::e($value);
    $p = static fn(string $html): string => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
    $body = $p('El propietario <b>' . $e($owner) . '</b> envió una solicitud de <b>' . $e(mb_strtolower($type, 'UTF-8')) . '</b> para el inmueble <b>#' . $e($code) . '</b>.')
      . ($priceText !== '' ? $p('Precio pedido: <b>' . $e($priceText) . '</b>') : '')
      . ($message !== '' ? $p(nl2br($e($message))) : '')
      . $p('Atiéndela desde <b>Inmuebles › Solicitudes del propietario</b>: al actualizar, publicar o despublicar el inmueble queda atendida, o ciérrala con una respuesta.')
      . $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
    return $this->deliver($id, $this->consultantId($row), $type . ' · inmueble #' . $code . ' · solicitud #' . $id, $body, [$owner, mb_strtolower($type, 'UTF-8'), $code, $detail !== '' ? $detail : 'Sin detalle']);
  }

  /**
   * Varias solicitudes que el propietario hizo a la vez (respondió por todos sus inmuebles): un solo aviso a cada
   * consultor/a con la lista, no uno por inmueble.
   * @param list<int> $ids
   * @return array{correo:int,whatsapp:int}
   */
  public function createdTogether(array $ids): array
  {
    $sent = ['correo' => 0, 'whatsapp' => 0];
    $groups = [];
    foreach ($ids as $id) {
      $row = $this->request($id);
      $groups[$this->consultantId($row)][$id] = $row;
    }
    foreach ($groups as $consultantId => $rows) {
      $first = (int) array_key_first($rows);
      if (count($rows) === 1) {
        $result = $this->created($first);
      } else {
        $e = static fn(string $value): string => EmailTemplate::e($value);
        $owner = $this->ownerName($rows[$first]);
        $items = $codes = [];
        foreach ($rows as $row) {
          $codes[] = trim((string) $row['id_inmueble']);
          $price = trim((string) ($row['precio_solicitado'] ?? ''));
          $items[] = '<b>#' . $e(trim((string) $row['id_inmueble'])) . '</b>: ' . $e(trim((string) $row['mensaje'])) . (is_numeric($price) ? ' Precio pedido: $ ' . number_format((float) $price, 0, ',', '.') . '.' : '');
        }
        $p = static fn(string $html): string => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
        $body = $p('El propietario <b>' . $e($owner) . '</b> respondió por <b>' . count($rows) . ' inmuebles</b>.') . $p(implode('<br>', $items))
          . $p('Atiéndelas desde <b>Inmuebles › Solicitudes del propietario</b>: al actualizar o despublicar cada inmueble queda atendida.') . $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
        $result = $this->deliver($first, (string) $consultantId, 'Un propietario respondió por ' . count($rows) . ' inmuebles', $body,
          [$owner, 'actualización de ' . count($rows) . ' inmuebles', count($codes) <= 4 ? implode(', #', $codes) : implode(', #', array_slice($codes, 0, 3)) . ' y ' . (count($codes) - 3) . ' más', 'El detalle de cada inmueble está en el panel']);
      }
      foreach ($sent as $channel => $count) $sent[$channel] = $count + $result[$channel];
    }
    return $sent;
  }

  /** @return array<string,mixed> */
  private function request(int $id): array
  {
    $row = $id > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table(CommercialOwnerRequests::TABLE) . '` WHERE `_ID` = ?', [$id]) : null;
    if (!$row) throw new \InvalidArgumentException('No se encontró la solicitud #' . $id . '.');
    return $row;
  }

  /** @param array<string,mixed> $row */
  private function ownerName(array $row): string
  {
    $owner = trim((string) ($row['propietario'] ?? ''));
    if ($owner === '' && ctype_digit(trim((string) ($row['id_propietario'] ?? '')))) {
      $owner = trim((string) $this->db->getVar('SELECT nombre FROM `' . $this->db->table('jet_cct_propietarios') . '` WHERE `_ID` = ?', [(int) $row['id_propietario']]));
    }
    return $owner !== '' ? $owner : 'Propietario';
  }

  /** El consultor/a del inmueble (el del CCT; si no, el que guardó la solicitud). @param array<string,mixed> $row */
  private function consultantId(array $row): string
  {
    return trim((string) $this->db->getVar('SELECT id_funcionario FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE TRIM(CAST(codigo AS CHAR)) = ? ORDER BY `_ID` DESC LIMIT 1', [trim((string) ($row['id_inmueble'] ?? ''))])) ?: trim((string) ($row['id_funcionario'] ?? ''));
  }

  /**
   * Correo (uno solo) y WhatsApp al consultor/a y a los marcados.
   * @param list<string> $template Propietario, tipo, inmueble y detalle de la plantilla; el nombre de quien recibe va primero.
   * @return array{correo:int,whatsapp:int}
   */
  private function deliver(int $id, string $consultantId, string $subject, string $body, array $template): array
  {
    $sent = ['correo' => 0, 'whatsapp' => 0];
    $consultant = $consultantId === '' ? null : $this->db->getRow('SELECT id_empleado, nombre, correo, celular FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(id_empleado) = ? LIMIT 1', [$consultantId]);
    $internal = new CommercialInternalNotifications($this->db, $this->settings);
    $to = [];
    foreach (array_merge([(string) ($consultant['correo'] ?? '')], $internal->emails(self::EVENT)) as $email) {
      $email = trim($email);
      if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) $to[strtolower($email)] = $email;
    }
    if ($to !== []) {
      $html = str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render('Solicitud de un propietario', $body . '<div style="text-align:center;">' . EmailTemplate::buttons([['url' => self::panelUrl(), 'label' => 'Atender la solicitud']]) . '</div>'));
      try {
        ($this->enqueue)(array_values($to), $subject, $html, ['source_module' => 'inmuebles', 'provider' => 'email_smtp', 'dedupe_key' => 'solicitud-propietario:' . $id . ':creada']);
        $sent['correo'] = 1;
      } catch (\Throwable $exception) {
        error_log('[solicitudes-propietario] ' . $exception->getMessage());
      }
    }

    // WhatsApp: el consultor/a siempre; los marcados si sus copias van por WhatsApp.
    $people = [];
    if ($consultant !== null) $people[trim((string) $consultant['id_empleado'])] = $consultant;
    foreach ($internal->recipients(self::EVENT, 'whatsapp') as $person) $people[$person['id']] ??= ['id_empleado' => $person['id'], 'nombre' => $person['nombre'], 'celular' => $person['celular']];
    foreach ($people as $personId => $person) {
      $phone = CommercialCallsNotifier::phone((string) ($person['celular'] ?? ''), '57');
      if ($phone === '') continue;
      $values = [trim((string) strtok(trim((string) ($person['nombre'] ?? '')), ' ')) ?: 'equipo', ...$template];
      $components = [
        ['type' => 'body', 'parameters' => array_map(static fn(string $value): array => ['type' => 'text', 'text' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', rtrim($value, '.'))), 0, 180) ?: '-'], $values)],
        ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => (string) $id]]],
      ];
      try {
        ($this->whatsapp)($phone, self::TEMPLATE_STAFF, $components, ['source_module' => 'inmuebles-whatsapp', 'dedupe_key' => 'solicitud-propietario:' . $id . ':whatsapp:' . $personId, 'priority' => 100, 'template_language' => CommercialCallsNotifier::TEMPLATE_LANGUAGE]);
        $sent['whatsapp']++;
      } catch (\Throwable $exception) {
        error_log('[solicitudes-propietario:whatsapp] ' . $exception->getMessage());
      }
    }
    return $sent;
  }
}
