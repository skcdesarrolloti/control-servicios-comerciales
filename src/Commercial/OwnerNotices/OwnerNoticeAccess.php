<?php

declare(strict_types=1);

namespace SCM\Commercial\OwnerNotices;

/**
 * Enlace firmado con el que el propietario confirma los datos de sus inmuebles (public/confirmar-inmueble.php), con su
 * propio dominio de firma y vencimiento, como PublicTaskAccess. Abre un envío: solo los inmuebles de ese mensaje.
 */
final class OwnerNoticeAccess
{
  public const TTL = 45 * 86400;

  public static function reference(int $group, ?int $expires = null): string
  {
    if ($group < 1) {
      throw new \InvalidArgumentException('Aviso inválido.');
    }
    $expires ??= time() + self::TTL;
    return $group . '.' . $expires . '.' . self::signature($group, $expires);
  }

  public static function url(string $reference): string
  {
    return rtrim((string) SCM_BASE_URL, '/') . '/confirmar-inmueble.php?c=' . $reference;
  }

  /** Número del envío si el enlace es auténtico y está vigente; 0 si no. */
  public static function verify(string $reference): int
  {
    if (preg_match('/^([1-9][0-9]{0,17})\.([0-9]{10})\.([a-f0-9]{64})$/D', $reference, $parts) !== 1) {
      return 0;
    }
    $group = (int) $parts[1];
    $expires = (int) $parts[2];
    return $expires > time() && hash_equals(self::signature($group, $expires), $parts[3]) ? $group : 0;
  }

  private static function signature(int $group, int $expires): string
  {
    return hash_hmac('sha256', 'owner_notice_v1|' . $group . '|' . $expires, (string) SCM_APP_SECRET);
  }
}
