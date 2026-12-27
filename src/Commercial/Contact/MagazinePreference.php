<?php

declare(strict_types=1);

namespace SCM\Commercial\Contact;

use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Qué decidió una persona sobre la revista Esencia Inmobiliaria: sin decisión, acepta, no acepta o retiró su autorización.
 *
 * No se guarda aparte: sale de las autorizaciones con prueba (ContactPermissions) y de las bajas (ContactRestrictions). Decir que
 * no cuenta igual que decir que sí, y ninguna de las dos cambia sus beneficios ni sus referidos. Reportes tiene copia de estas
 * reglas (ClubPphPiloto.php).
 */
final class MagazinePreference
{
  public const STATES = ['sin_decision' => 'Sin decisión', 'acepta' => 'La quiere', 'no_acepta' => 'No la quiere', 'revocada' => 'Retiró su autorización'];
  /** Por dónde puede llegarle. */
  public const CHANNELS = ['whatsapp', 'email'];

  private ContactPermissions $permissions;
  private ContactRestrictions $restrictions;
  /** @var list<string> */
  private array $proofs;

  public function __construct(Database $db, Settings $settings)
  {
    $this->permissions = new ContactPermissions($db);
    $this->restrictions = new ContactRestrictions($db);
    $this->proofs = ContactPolicy::from($settings)['pruebas'];
  }

  /**
   * @param array<string,mixed> $person fila de una lista, con celular o telefono y correo
   * @return array{estado:string,texto:string,frenada:string} frenada: aceptó, pero algo impide enviársela hoy
   */
  public function of(array $person): array
  {
    $accepted = $this->permissions->accepted($person, ContactRestrictions::MAGAZINE, $this->proofs);
    $negative = $stopped = null;
    $open = false;
    foreach (self::CHANNELS as $channel) {
      $hit = $this->restrictions->against($person, $channel, ContactRestrictions::MAGAZINE);
      if ($hit === null) $open = $open || in_array($channel, $accepted, true);
      elseif ((ContactRestrictions::REASONS[$hit['motivo']][1] ?? '') === 'publicidad' || $hit['motivo'] === 'supresion') $negative ??= $hit['motivo'];
      else $stopped ??= $hit['texto'];
    }
    // Negarse a un solo medio no es negarse a la revista si la aceptó por otro.
    $state = $open ? 'acepta' : ($negative !== null ? ($negative === 'revoca' || $accepted !== [] ? 'revocada' : 'no_acepta') : ($accepted !== [] ? 'acepta' : 'sin_decision'));
    return ['estado' => $state, 'texto' => self::STATES[$state], 'frenada' => $state === 'acepta' && !$open ? (string) $stopped : ''];
  }
}
