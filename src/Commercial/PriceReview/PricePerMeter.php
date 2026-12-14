<?php

declare(strict_types=1);

namespace SCM\Commercial\PriceReview;

use SCM\Commercial\Tools\MarketStatsService;

/**
 * Cálculo del valor por m² de un inmueble frente al mercado, con la misma estadística de Herramientas › Calculadora de
 * mercado (commercial-calculators.js: marketStats y "Excluir atípicos"): promedio, mediana, ±1 desviación y, con 4 o más
 * muestras, sin los valores fuera de 1,5 veces el rango intercuartílico. El área sale de MarketStatsService::area (en
 * propiedad horizontal, el área privada). Sin base de datos: lo usan la revisión al publicar y sus pruebas.
 */
final class PricePerMeter
{
  public const MODES = ['Venta' => 'precio_venta', 'Arriendo' => 'precio_arriendo'];

  /**
   * @param list<float> $values
   * @return array{n:int,mean:float,std:float,median:float,p25:float,p75:float,lower:float,upper:float,min:float,max:float}
   */
  public static function stats(array $values): array
  {
    $sorted = array_map('floatval', $values);
    sort($sorted);
    $n = count($sorted);
    if ($n === 0) return ['n' => 0, 'mean' => 0.0, 'std' => 0.0, 'median' => 0.0, 'p25' => 0.0, 'p75' => 0.0, 'lower' => 0.0, 'upper' => 0.0, 'min' => 0.0, 'max' => 0.0];
    $mean = array_sum($sorted) / $n;
    $std = sqrt(array_sum(array_map(static fn(float $v): float => ($v - $mean) ** 2, $sorted)) / $n);
    $quantile = static function (float $q) use ($sorted, $n): float {
      $pos = ($n - 1) * $q;
      $base = (int) floor($pos);
      $next = $sorted[$base + 1] ?? $sorted[$base];
      return $sorted[$base] + ($pos - $base) * ($next - $sorted[$base]);
    };
    return ['n' => $n, 'mean' => $mean, 'std' => $std, 'median' => $quantile(0.5), 'p25' => $quantile(0.25), 'p75' => $quantile(0.75), 'lower' => max(0.0, $mean - $std), 'upper' => $mean + $std, 'min' => $sorted[0], 'max' => $sorted[$n - 1]];
  }

  /**
   * Muestras que quedan después de quitar los atípicos del mercado (como el botón "Excluir atípicos" de la calculadora).
   * @template T of array{m2:float}
   * @param list<T> $items
   * @return array{0:list<T>,1:list<T>} [incluidas, excluidas]
   */
  public static function withoutOutliers(array $items): array
  {
    if (count($items) < 4) return [$items, []];
    $s = self::stats(array_column($items, 'm2'));
    $iqr = $s['p75'] - $s['p25'];
    $low = $s['p25'] - 1.5 * $iqr;
    $high = $s['p75'] + 1.5 * $iqr;
    $kept = []; $out = [];
    foreach ($items as $item) {
      if ($item['m2'] < $low || $item['m2'] > $high) $out[] = $item;
      else $kept[] = $item;
    }
    return [$kept, $out];
  }

  /**
   * Precios que se revisan según el tipo de negocio (Arriendo, Venta o Arriendo/Venta); sin tipo, los que tengan valor.
   * @param array<string,mixed> $property
   * @return array<string,float> modo => precio
   */
  public static function prices(array $property): array
  {
    $business = mb_strtolower(trim((string) ($property['tipo_negocio'] ?? '')), 'UTF-8');
    $out = [];
    foreach (self::MODES as $mode => $field) {
      if ($business !== '' && !str_contains($business, mb_strtolower($mode, 'UTF-8'))) continue;
      $price = MarketStatsService::number($property[$field] ?? '');
      if ($price > 0) $out[$mode] = $price;
    }
    return $out;
  }

  /** Variación porcentual del valor frente a la referencia (+ más caro, − más barato). */
  public static function variation(float $value, float $reference): float
  {
    return $reference > 0 ? ($value / $reference - 1) * 100 : 0.0;
  }

  /** Dinero escrito en el formulario: puntos de miles y coma decimal ("450.000.000", "2.800.000,50"). */
  public static function money(mixed $value): float
  {
    $raw = preg_replace('/[^0-9,]/', '', (string) $value) ?? '';
    $raw = str_replace(',', '.', $raw);
    return is_numeric($raw) ? max(0.0, (float) $raw) : 0.0;
  }

  /** Área escrita en el formulario (campo numérico, "85.5" o "85,5"). */
  public static function area(mixed $value): float
  {
    $raw = str_replace(',', '.', trim((string) $value));
    return is_numeric($raw) ? max(0.0, (float) $raw) : 0.0;
  }

  /** Huella de lo revisado (precios y área): si cambia, la autorización ya no aplica. @param array<string,float> $prices */
  public static function fingerprint(array $prices, float $area): string
  {
    ksort($prices);
    return substr(hash('sha256', json_encode([array_map(static fn(float $v): int => (int) round($v), $prices), round($area, 2)], JSON_THROW_ON_ERROR)), 0, 32);
  }
}
