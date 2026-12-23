<?php

declare(strict_types=1);

namespace SCM\Commercial\OwnerNotices;

/**
 * Las cifras del informe al propietario, tal como las entrega Reportes (`reportes/oferta/cobertura`, docs/informe-propietario.md
 * de su backend): una sola consulta para todos los inmuebles, guardada una hora. El panel no las vuelve a calcular, así el
 * propietario, Reportes y Gestión Financiera ven lo mismo.
 *
 * Si Reportes falla se usa el último corte de menos de un día; más viejo no sirve para escribirle a nadie.
 */
final class OwnerReportSource
{
  private const API_URL = 'https://sucasainmobiliaria.com.co/reportesgerenciales/index.php';
  private const TIMEOUT_SECONDS = 40;
  private const FRESH_SECONDS = 3600;
  private const MAX_AGE = 86400;
  /** Días hacia atrás que se piden; cada inmueble cuenta desde que empezó su ciclo si fue después. */
  public const WINDOW_DAYS = 180;
  private const VERSION = 1;
  private const FIGURES = ['leads', 'toques', 'cotizaciones', 'visitas', 'llamadas', 'casos', 'contratos', 'destacados', 'desde', 'hasta', 'inicio_ciclo', 'portales_detalle'];

  /** @var array{at:int,corte:string,inmuebles:array<string,array<string,mixed>>}|null */
  private ?array $loaded = null;

  /** @param \Closure(array<string,scalar>):?array<string,mixed> $fetch */
  public function __construct(private string $directory, private \Closure $fetch) {}

  public static function remote(): self
  {
    $base = defined('SCM_STORAGE_PATH') ? (string) constant('SCM_STORAGE_PATH') . '/cache' : sys_get_temp_dir();
    return new self($base . '/informes-propietario', static fn(array $params): ?array => self::request($params));
  }

  /** Si el panel tiene la clave con la que Reportes entrega el código de cada inmueble. */
  public static function configured(): bool
  {
    return self::token() !== '';
  }

  /**
   * @return array{at:int,corte:string,inmuebles:array<string,array<string,mixed>>} código => datos
   * @throws \RuntimeException Si no hay un corte de hoy o de ayer con qué informar.
   */
  public function load(int $now): array
  {
    if ($this->loaded !== null && $this->loaded['at'] > $now - self::FRESH_SECONDS) return $this->loaded;
    $file = $this->directory . '/corte.json';
    $saved = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    $saved = is_array($saved) && ($saved['v'] ?? 0) === self::VERSION && is_array($saved['inmuebles'] ?? null) ? $saved : null;
    if ($saved !== null && $saved['at'] > $now - self::FRESH_SECONDS) return $this->loaded = $saved;
    try {
      $fresh = self::trim(($this->fetch)(['route' => 'reportes/oferta/cobertura', 'desde' => date('Y-m-d', $now - self::WINDOW_DAYS * 86400), 'fecha_corte' => date('Y-m-d', $now), 'incluir_inmuebles' => 1]), $now);
    } catch (\RuntimeException $exception) {
      if ($saved === null || $saved['at'] < $now - self::MAX_AGE) throw $exception;
      error_log('[informe-propietario] Se usa el corte anterior: ' . $exception->getMessage());
      return $this->loaded = $saved;
    }
    if (is_dir($this->directory) || @mkdir($this->directory, 0775, true)) @file_put_contents($file, (string) json_encode($fresh, JSON_UNESCAPED_UNICODE), LOCK_EX);
    return $this->loaded = $fresh;
  }

  /**
   * Solo los públicos y solo lo que usa el informe.
   * @param array<string,mixed>|null $response
   * @return array{v:int,at:int,corte:string,inmuebles:array<string,array<string,mixed>>}
   */
  private static function trim(?array $response, int $now): array
  {
    if ($response === null || empty($response['success']) || !is_array($response['inmuebles'] ?? null)) throw new \RuntimeException('Reportes no entregó las cifras de los inmuebles. Intenta de nuevo en unos minutos.');
    $out = [];
    $public = 0;
    foreach ($response['inmuebles'] as $row) {
      $promotion = is_array($row['promocion'] ?? null) ? $row['promocion'] : [];
      if (($promotion['estado'] ?? 'no_publico') === 'no_publico') continue;
      $public++;
      $code = trim((string) ($promotion['codigo'] ?? ''));
      if ($code === '' || !array_key_exists('leads', $promotion)) continue;
      $out[$code] = ['tipo' => (string) ($row['tipo'] ?? ''), 'modalidad' => (string) ($row['modalidad'] ?? ''), 'validado' => substr((string) ($row['fecha_validacion'] ?? ''), 0, 10)] + array_intersect_key($promotion, array_flip(self::FIGURES));
    }
    if ($public > 0 && $out === []) throw new \RuntimeException('Reportes no entregó el código de los inmuebles: falta REPORTES_API_TOKEN en el panel o Reportes está en una versión anterior a la 1.25.0.');
    return ['v' => self::VERSION, 'at' => $now, 'corte' => (string) ($response['corte']['id'] ?? ''), 'inmuebles' => $out];
  }

  /** @param array<string,scalar> $params @return array<string,mixed>|null */
  private static function request(array $params): ?array
  {
    $handle = curl_init(self::API_URL . '?' . http_build_query($params));
    $token = self::token();
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_ENCODING => '',
      CURLOPT_HTTPHEADER => $token !== '' ? ['X-Reportes-Token: ' . $token, 'X-Reportes-Cliente: panel comercial'] : []]);
    $body = curl_exec($handle);
    $ok = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE) === 200;
    curl_close($handle);
    $decoded = $ok ? json_decode((string) $body, true) : null;
    return is_array($decoded) ? $decoded : null;
  }

  private static function token(): string
  {
    return trim((string) (getenv('REPORTES_API_TOKEN') ?: ($_ENV['REPORTES_API_TOKEN'] ?? '')));
  }
}
