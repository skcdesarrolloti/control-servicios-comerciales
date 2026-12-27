<?php

declare(strict_types=1);

namespace SCM\Commercial\Contact;

use SCM\Core\Database;
use SCM\Core\Settings;

/** Lo que muestra Notificaciones › Bajas y pausas, y qué se guarda según lo que se elija en «Gestionar contacto». */
final class ContactBoard
{
  public const PERMISSION = 'autoriza';
  /** Lo que se agrega a los motivos de una baja en la ventana: clave => [nombre, clase, ayuda]. */
  public const EXTRA = [
    self::PERMISSION => ['Autorizó recibir publicidad', 'permiso', 'Solo si quedó una prueba. Marca cada medio y cada tipo de mensaje que aceptó.'],
    'datos_rectificacion' => ['Pide corregir sus datos', 'solicitud', 'Se le da un radicado y un plazo. No frena la publicidad.'],
    'datos_consulta' => ['Pregunta qué datos tenemos', 'solicitud', 'Se le da un radicado y un plazo. No frena la publicidad.'],
  ];
  private const PER_PAGE = 25;

  public function __construct(private Database $db, private Settings $settings)
  {
  }

  /** @param array<string,mixed> $input bj_estado, bj_motivo, bj_q y bj_pag @return array<string,mixed> */
  public function listing(array $input, int $now): array
  {
    $state = is_scalar($input['bj_estado'] ?? null) ? (string) $input['bj_estado'] : '';
    $listing = (new ContactRestrictions($this->db))->listing($input, $now);
    $proofs = ContactPolicy::from($this->settings)['pruebas'];
    $page = max(1, (int) (is_scalar($input['bj_pag'] ?? null) ? $input['bj_pag'] : 1));
    $permissions = (new ContactPermissions($this->db))->listing($listing['q'], $proofs, $page, self::PER_PAGE);
    $requests = (new DataRequests($this->db, $this->settings))->listing($listing['q'], $now);
    $listing['conteos'] = ['vigentes' => $listing['conteos']['vigentes'], 'revisar' => $listing['conteos']['revisar'], 'autorizados' => $permissions['total'], 'datos' => $requests['abiertas'], 'quitadas' => $listing['conteos']['quitadas']];
    if ($state === 'autorizados') return ['estado' => $state, 'filas' => $permissions['filas'], 'total' => $permissions['total'], 'page' => $page] + $listing;
    if ($state === 'datos') return ['estado' => $state, 'filas' => $requests['filas'], 'total' => 0, 'page' => 1] + $listing;
    return $listing;
  }

  /** @param array<string,mixed> $input @return array{message:string} */
  public function save(array $input, string $actor, int $now): array
  {
    $reason = is_scalar($input['motivo'] ?? null) ? (string) $input['motivo'] : '';
    if ($reason === self::PERMISSION) return ['message' => (new ContactPermissions($this->db))->add($input, $actor, $now)];
    if (str_starts_with($reason, 'datos_')) return ['message' => $this->requests()->open(['tipo' => substr($reason, 6)] + $input, $actor, $now)['message']];
    $saved = (new ContactRestrictions($this->db))->add($input, $actor, $now);
    if ($reason !== 'supresion') return ['message' => $saved['message']];
    // Ya no se le escribe, y además su solicitud queda con radicado y plazo.
    $request = $this->requests()->open(['tipo' => 'supresion', 'token' => md5((string) $input['token'] . 'datos')] + $input, $actor, $now);
    return ['message' => 'Ya no se le escribe. ' . $request['message']];
  }

  /** Prorrogar o responder una solicitud. @param array<string,mixed> $input */
  public function handle(array $input, string $actor, int $now): string
  {
    return match (is_scalar($input['op'] ?? null) ? (string) $input['op'] : '') {
      'prorroga' => $this->requests()->extend($input, $actor, $now),
      'responder' => $this->requests()->answer($input, $actor, $now),
      default => throw new \InvalidArgumentException('Operación no válida.'),
    };
  }

  private function requests(): DataRequests
  {
    return new DataRequests($this->db, $this->settings);
  }
}
