<?php

declare(strict_types=1);

namespace SCM\Commercial\Contact;

use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Revisión antes de enviar publicidad en los envíos masivos: solo sale a quien tiene una autorización con prueba para ese medio,
 * no está en el Registro de Números Excluidos (consulta vigente) y no ha recibido demasiado. Si algo no se puede comprobar, no
 * sale. Se revisa al calcular, al programar y otra vez mientras los mensajes esperan en la cola (sweep, cada cinco minutos).
 *
 * Las bajas y pausas (ContactRestrictions) se respetan siempre, con esta revisión o sin ella. Los avisos de servicio
 * (categoría «Notificación») no pasan por aquí.
 */
final class SendingGate
{
  public const SERVICE = 'notif';
  /** Cuánto vale la lista calculada antes de programar. */
  public const SELECTION_HOURS = 24;
  /** El mismo mensaje por otro medio en la misma semana tampoco (Ley 2300 de 2023, artículo 3). */
  private const OTHER_CHANNEL_DAYS = 7;
  private const QUEUE = 'skc_notification_queue';
  public const PROBLEMS = ['no_permission' => 'Sin autorización comprobada', 'rne_listed' => 'En el Registro de Números Excluidos', 'rne' => 'Falta consultarlos en el Registro de Números Excluidos', 'frequency' => 'Ya recibieron publicidad hace poco'];

  private ContactPermissions $permissions;
  private ExcludedNumbers $excluded;
  /** @var array{pruebas:list<string>,campanas_mes:int,dias_entre:int,dias_pausa:int,dias_rne:int,responsable:string} */
  private array $policy;
  /** @var array<string,list<array{0:string,1:string,2:int,3:string}>>|null destino => [campaña, canal, fecha, estado] */
  private ?array $recent = null;

  public function __construct(private Database $db, Settings $settings)
  {
    $this->permissions = new ContactPermissions($db);
    $this->excluded = new ExcludedNumbers($db);
    $this->policy = ContactPolicy::from($settings);
  }

  /** Si los envíos de esta persona ya pasan por la revisión. */
  public static function enabled(Settings $settings, string $actor): bool
  {
    return ModuleActivation::includes($actor, ModuleActivation::scope($settings, ModuleActivation::GATE));
  }

  public function excluded(): ExcludedNumbers
  {
    return $this->excluded;
  }

  /**
   * Por qué no se le puede escribir (clave de PROBLEMS) o ''.
   * @param array<string,mixed> $person con celular y correo, para saber si ya se le escribió por otro medio
   */
  public function problem(array $person, string $destination, string $channel, string $campaign, int $now, string $purpose = ContactRestrictions::ADVERTISING): string
  {
    if (!$this->permissions->allows($destination, $channel, $purpose, $this->policy['pruebas'])) return 'no_permission';
    $rne = $this->excluded->problem($destination, $now, $this->policy['dias_rne']);
    if ($rne === 'excluido') return 'rne_listed';
    if ($this->tooMuch($person, $destination, $channel, $campaign, $now)) return 'frequency';
    // De último: así, lo que se manda a consultar es solo lo que de verdad falta.
    return $rne === '' ? '' : 'rne';
  }

  /** @param array<string,mixed> $person */
  private function tooMuch(array $person, string $destination, string $channel, string $campaign, int $now): bool
  {
    $recent = $this->recent($now);
    $keys = array_unique(array_filter([ExcludedNumbers::key($destination), ContactRestrictions::phone($person['celular'] ?? ($person['telefono'] ?? '')), ContactRestrictions::email($person['correo'] ?? '')]));
    $campaigns = [];
    $failed = 0;
    foreach ($keys as $key) {
      foreach ($recent[$key] ?? [] as [$tag, $by, $at, $status]) {
        if ($status === 'failed') {
          if ($at >= $now - $this->policy['dias_pausa'] * 86400) $failed++;
          continue;
        }
        if ($tag === $campaign) {
          if ($by !== $channel && abs($now - $at) < self::OTHER_CHANNEL_DAYS * 86400) return true;
          continue;
        }
        if (abs($now - $at) < $this->policy['dias_entre'] * 86400) return true;
        if ($at >= $now - 30 * 86400) $campaigns[$tag] = true;
      }
    }
    return $failed >= 2 || count($campaigns) >= $this->policy['campanas_mes'];
  }

  /** La publicidad de los últimos meses, por celular o correo. @return array<string,list<array{0:string,1:string,2:int,3:string}>> */
  private function recent(int $now): array
  {
    if ($this->recent !== null) return $this->recent;
    $this->recent = [];
    $since = gmdate('Y-m-d H:i:s', $now - max(31, $this->policy['dias_pausa']) * 86400);
    $rows = $this->db->getResults('SELECT `channel`, `destination`, `status`, `scheduled_at`, `sent_at`, `meta_json` FROM `' . self::QUEUE . "` WHERE `status` IN ('sent', 'pending', 'processing', 'paused', 'failed') AND `created_at` >= ? AND (`source_module` = 'commercial_campaigns' OR `project_code` = 'gestor-actores')", [$since]);
    foreach ($rows as $row) {
      $meta = json_decode((string) $row['meta_json'], true)['gda'] ?? [];
      if (($meta['categoria'] ?? '') === self::SERVICE) continue;
      $at = strtotime((string) ($row['sent_at'] ?: $row['scheduled_at']) . ' UTC');
      $this->recent[ExcludedNumbers::key((string) $row['destination'])][] = [(string) ($meta['campaign_tag'] ?? ''), (string) $row['channel'], (int) $at, (string) $row['status']];
    }
    return $this->recent;
  }

  /**
   * Lo que sigue en la cola se vuelve a comprobar: quien retiró su autorización o apareció en el registro ya no lo recibe.
   * @return int mensajes cancelados
   */
  public function sweep(int $now): int
  {
    $stopped = 0;
    foreach ($this->db->getResults('SELECT `id`, `channel`, `destination`, `meta_json` FROM `' . self::QUEUE . "` WHERE `status` IN ('pending', 'paused') AND `source_module` = 'commercial_campaigns'") as $row) {
      $meta = json_decode((string) $row['meta_json'], true)['gda'] ?? [];
      if (empty($meta['revisada']) || ($meta['categoria'] ?? '') === self::SERVICE) continue;
      $problem = !$this->permissions->allows((string) $row['destination'], (string) $row['channel'], (string) ($meta['finalidad'] ?? ContactRestrictions::ADVERTISING), $this->policy['pruebas']) ? 'no_permission'
        : ['excluido' => 'rne_listed', 'sin_consulta' => 'rne', '' => ''][$this->excluded->problem((string) $row['destination'], $now, $this->policy['dias_rne'])];
      if ($problem === '') continue;
      $statement = $this->db->pdo()->prepare('UPDATE `' . self::QUEUE . "` SET `status` = 'cancelled', `last_error` = ?, `updated_at` = ? WHERE `id` = ? AND `status` IN ('pending', 'paused')");
      $statement->execute([self::PROBLEMS[$problem] . '.', gmdate('Y-m-d H:i:s', $now), (int) $row['id']]);
      $stopped += $statement->rowCount();
    }
    return $stopped;
  }
}
