<?php

declare(strict_types=1);

namespace SCM\Commercial\Profile;

/**
 * Presupuesto y resultado de toda la empresa pide a Reportes una consulta por actividad (de dos en dos, como su
 * propio frontend): el resultado se guarda unos minutos en storage/cache para no repetirlas en cada filtro.
 * «Actualizar» (refresh) vuelve a consultar.
 */
final class BudgetReportCache
{
  private const VERSION = 'v2';
  public function __construct(private string $directory, private int $ttl = 600)
  {
  }

  public static function default(): self
  {
    $base = defined('SCM_STORAGE_PATH') ? (string) constant('SCM_STORAGE_PATH') . '/cache' : sys_get_temp_dir();
    return new self($base . '/presupuestos');
  }

  /**
   * @param \Closure():array<string,mixed> $work
   * @return array<string,mixed> el resultado y `cached_at` (cuándo se consultó Reportes)
   */
  public function remember(string $key, bool $refresh, \Closure $work): array
  {
    // VERSION cambia cuando cambia la forma de los datos (v2: áreas e indicadores de toda la empresa).
    $file = $this->directory . '/' . hash('sha256', self::VERSION . '|' . $key) . '.json';
    if (!$refresh && is_file($file) && filemtime($file) >= time() - $this->ttl) {
      $saved = json_decode((string) file_get_contents($file), true);
      if (is_array($saved) && isset($saved['cached_at'])) {
        return $saved;
      }
    }
    $data = $work() + ['cached_at' => time()];
    if (is_dir($this->directory) || @mkdir($this->directory, 0775, true)) {
      @file_put_contents($file, (string) json_encode($data), LOCK_EX);
    }
    return $data;
  }
}
