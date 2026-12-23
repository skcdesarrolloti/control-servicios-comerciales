<?php

declare(strict_types=1);

namespace SCM\Commercial\OwnerNotices;

use SCM\Commercial\CommercialInternalNotifications;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;

/**
 * Un propietario calificó mal la gestión: un correo a los marcados en Notificaciones internas para llamarlo y recuperarlo.
 * El consultor/a del inmueble no lo recibe, como en las encuestas de atención. En prueba, solo le llega a esa persona.
 */
final class OwnerUnhappyNotice
{
  /** @var callable(string|list<string>,string,string,array<string,mixed>):void */
  private $enqueue;

  /** @param (callable(string|list<string>,string,string,array<string,mixed>):void)|null $enqueue */
  public function __construct(private Database $db, private Settings $settings, ?callable $enqueue = null)
  {
    $this->enqueue = $enqueue ?? [new EmailQueue($db), 'enqueue'];
  }

  /** @param array{grupo:int,nota:int,comentario:string,prueba:bool,persona:array<string,mixed>,fila:array<string,mixed>} $data */
  public function __invoke(array $data): void
  {
    $row = $data['fila'];
    if ($data['prueba']) {
      $to = array_filter([(string) ($data['persona']['correo'] ?? '')]);
    } else {
      $own = mb_strtolower(trim((string) $this->db->getVar('SELECT `correo` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [trim((string) ($row['id_funcionario'] ?? $row['id_empleado'] ?? ''))])));
      $to = array_filter((new CommercialInternalNotifications($this->db, $this->settings))->emails(OwnerNotices::EVENT_UNHAPPY), static fn(string $email): bool => mb_strtolower($email) !== $own);
    }
    if ($to === []) return;
    $e = static fn(mixed $value): string => EmailTemplate::e((string) $value);
    $p = static fn(string $html): string => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
    $code = (string) ($row['codigo'] ?? '');
    $owner = trim((string) ($row['propietario_nombre'] ?? '')) ?: 'El propietario';
    $phone = trim((string) ($row['propietario_celular'] ?? ''));
    $body = ($data['prueba'] ? $p('<b>PRUEBA:</b> esta calificación es de un aviso de prueba.') : '')
      . $p('<b>' . $e($owner) . '</b>, propietario del inmueble <b>#' . $e($code) . '</b> (' . $e(OwnerNoticeMessenger::name($row)) . '), calificó nuestra gestión como <b>' . $e(mb_strtolower(OwnerNotices::RATINGS[$data['nota']] ?? '', 'UTF-8')) . '</b> (' . $data['nota'] . ' de 5).')
      . ($data['comentario'] !== '' ? $p('«' . nl2br($e($data['comentario'])) . '»') : '')
      . $p('Llámelo pronto para escucharlo y acordar qué sigue.' . ($phone !== '' ? ' Celular: <b>' . $e($phone) . '</b>.' : ''))
      . $p('El consultor/a del inmueble no recibió este correo.');
    $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '';
    $button = $base === '' ? '' : '<div style="text-align:center;">' . EmailTemplate::buttons([['url' => $base . '/index.php?tab=inmuebles&property_subtab=avisos_propietario&busqueda=' . rawurlencode($code), 'label' => 'Ver en Avisos a propietarios']]) . '</div>';
    ($this->enqueue)(array_values($to), ($data['prueba'] ? 'PRUEBA · ' : '') . 'Un propietario calificó mal nuestra gestión · inmueble #' . $code, str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render('Propietario por recuperar', $body . $button)),
      ['source_module' => 'inmuebles', 'provider' => 'email_smtp', 'dedupe_key' => 'propietario-inconforme:' . $data['grupo']]);
  }
}
