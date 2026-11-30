<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * Enlace firmado de la página pública de un aviso (public/aviso.php): quien lo tiene ve los datos y las fotos del aviso,
 * sin iniciar sesión y sin la ubicación GPS. Misma idea de PublicTaskAccess, con su propio dominio de firma.
 */
final class PublicSignAccess
{
  public const TTL = 365 * 86400;

  public static function reference(int $id, ?int $expires = null): string
  {
    if ($id < 1) {
      throw new \InvalidArgumentException('Aviso inválido.');
    }
    $expires ??= time() + self::TTL;
    return $id . '.' . $expires . '.' . self::signature($id, $expires);
  }

  public static function url(int $id): string
  {
    return rtrim((string) SCM_BASE_URL, '/') . '/aviso.php?a=' . self::reference($id);
  }

  /** Número del aviso si el enlace es auténtico y está vigente; 0 si no. */
  public static function verify(string $reference): int
  {
    if (preg_match('/^([1-9][0-9]{0,17})\.([0-9]{10})\.([a-f0-9]{64})$/D', $reference, $parts) !== 1) {
      return 0;
    }
    $id = (int) $parts[1];
    $expires = (int) $parts[2];
    return $expires > time() && hash_equals(self::signature($id, $expires), $parts[3]) ? $id : 0;
  }

  private static function signature(int $id, int $expires): string
  {
    return hash_hmac('sha256', 'public_sign_v1|' . $id . '|' . $expires, (string) SCM_APP_SECRET);
  }
}
