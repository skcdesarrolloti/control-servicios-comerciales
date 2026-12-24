<?php

declare(strict_types=1);

namespace SCM\Commercial\Tools;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Settings;

/**
 * Mapa de cobertura › Analizar por › Demanda: las búsquedas únicas por barrio, como las entrega Reportes
 * (reportes/demanda/territorio), que es la misma cuenta de Gestión Financiera. El panel no las vuelve a calcular: solo pide
 * lo que la persona puede ver y lo guarda unos minutos. Lo dibuja public/assets/mapa-demanda (docs/mapa-de-demanda.md).
 */
final class DemandMap
{
  private const API_URL = 'https://sucasainmobiliaria.com.co/reportesgerenciales/index.php';
  private const FRESH_SECONDS = 600;
  public const FIRST_YEAR = 2024;

  /** @param \Closure(array<string,scalar>):array{0:int,1:?array<string,mixed>} $fetch */
  public function __construct(private string $directory, private \Closure $fetch) {}

  public static function remote(): self
  {
    $base = defined('SCM_STORAGE_PATH') ? (string) constant('SCM_STORAGE_PATH') . '/cache' : sys_get_temp_dir();
    return new self($base . '/mapa-demanda', static fn(array $params): array => self::request($params));
  }

  public static function enabled(CommercialAccessPolicy $policy, Settings $settings, string $employee): bool
  {
    return $policy->canSubview('herramientas', 'mapa_barrios') && ModuleActivation::includes($employee, ModuleActivation::scope($settings, ModuleActivation::DEMAND_MAP));
  }

  /**
   * Los filtros revisados, como los pide Reportes. Los nombres (line, year, month, month_to) son los del enlace que manda
   * Gestión Financiera; month = 0 es todo el año hasta month_to.
   * @param array<string,mixed> $input @return array<string,scalar>
   */
  public static function params(array $input, int $now): array
  {
    $int = static fn(string $key): int => is_scalar($input[$key] ?? null) && preg_match('/^\d{1,4}$/', (string) $input[$key]) === 1 ? (int) $input[$key] : 0;
    $today = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('America/Bogota'));
    [$currentYear, $currentMonth] = [(int) $today->format('Y'), (int) $today->format('n')];
    $year = $int('year') ?: $currentYear;
    if ($year < self::FIRST_YEAR || $year > $currentYear) throw new \InvalidArgumentException('Elige un año entre ' . self::FIRST_YEAR . ' y ' . $currentYear . '.');
    $last = $year === $currentYear ? $currentMonth : 12;
    [$month, $to] = [$int('month'), $int('month_to')];
    if ($month > 12 || $to > 12) throw new \InvalidArgumentException('Elige un mes válido.');
    if ($month > $last) throw new \InvalidArgumentException('Ese mes todavía no ha llegado.');
    $out = ['tema' => ($input['line'] ?? '') === 'venta' ? 'Venta' : 'Arriendo', 'year' => $year, 'month_from' => $month ?: 1, 'month_to' => $month ?: min($to ?: $last, $last)];
    $type = is_scalar($input['tipo'] ?? null) ? mb_substr(trim(strip_tags((string) $input['tipo'])), 0, 60, 'UTF-8') : '';
    return $type !== '' ? $out + ['tipo' => $type] : $out;
  }

  /** Lo de todo el equipo, o solo lo de sus tareas, según el alcance de Tareas abiertas. @return array<string,string> */
  public static function scope(CommercialAccessPolicy $policy, string $employee): array
  {
    if ($policy->canSeeAll('abiertos')) return ['rol' => 'gerencia'];
    if (trim($employee) === '') throw new \InvalidArgumentException('No se sabe quién eres: vuelve a entrar al panel.');
    return ['rol' => 'consultor', 'id_empleado' => trim($employee)];
  }

  /**
   * @param array<string,scalar> $params params() + scope()
   * @return array<string,mixed>
   * @throws \RuntimeException Si Reportes no respondió.
   */
  public function load(array $params, int $now, bool $fresh = false): array
  {
    ksort($params);
    $file = $this->directory . '/' . hash('sha256', (string) json_encode($params)) . '.json';
    $saved = !$fresh && is_file($file) && filemtime($file) > $now - self::FRESH_SECONDS ? json_decode((string) file_get_contents($file), true) : null;
    if (is_array($saved)) return $saved;
    [$status, $response] = ($this->fetch)(['route' => 'reportes/demanda/territorio'] + $params);
    if ($status === 404) throw new \RuntimeException('Reportes todavía no tiene esta consulta: falta subir su backend.');
    if ($status !== 200 || $response === null || empty($response['success']) || !is_array($response['territorios'] ?? null)) throw new \RuntimeException('Reportes no entregó la demanda por barrio. Intenta de nuevo en unos minutos.');
    // Los filtros traen el número de funcionario: al navegador no le hace falta.
    unset($response['filters'], $response['meta']);
    if (is_dir($this->directory) || @mkdir($this->directory, 0775, true)) @file_put_contents($file, (string) json_encode($response, JSON_UNESCAPED_UNICODE), LOCK_EX);
    return $response;
  }

  /** También la usan los resultados de campañas. @param array<string,scalar> $params @return array{0:int,1:?array<string,mixed>} */
  public static function request(array $params): array
  {
    if (!function_exists('curl_init')) return [0, null];
    $token = trim((string) (getenv('REPORTES_API_TOKEN') ?: ($_ENV['REPORTES_API_TOKEN'] ?? '')));
    $handle = curl_init(self::API_URL . '?' . http_build_query($params));
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_ENCODING => '',
      CURLOPT_HTTPHEADER => $token !== '' ? ['X-Reportes-Token: ' . $token, 'X-Reportes-Cliente: panel comercial'] : []]);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);
    $decoded = json_decode((string) $body, true);
    return [$status, is_array($decoded) ? $decoded : null];
  }
}
