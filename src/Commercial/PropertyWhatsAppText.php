<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Views\CommercialDashboardView;

/**
 * Texto listo para pegar en WhatsApp con los datos de un inmueble (arriendo o venta), para responder a los clientes
 * desde la tarjeta de Inmuebles y la ficha. Sale de una fila de jet_cct_inmuebles (más `administracion_incluida`, del
 * post del inmueble) y nunca escribe datos vacíos: sin código, ubicación o área se quita esa parte, y sin el precio
 * del negocio no hay texto (se dice qué falta). No lleva datos del propietario.
 */
final class PropertyWhatsAppText
{
  public const KINDS = ['arriendo' => 'Texto arriendo', 'venta' => 'Texto venta'];
  public const MISSING = ['arriendo' => 'Falta el canon', 'venta' => 'Falta el valor de venta'];
  /** Nombres cortos del tipo de inmueble; los demás van tal cual. */
  private const SHORT_TYPES = ['apartamento' => 'Apto'];

  /**
   * Variantes que aplican al inmueble: las de su tipo de negocio y las que tienen precio. Cada una con su texto o,
   * si le falta el precio, el texto vacío y el motivo.
   * @param array<string,mixed> $row
   * @return array<string,array{label:string,text:string,missing:string}>
   */
  public static function variants(array $row): array
  {
    $business = mb_strtolower(trim((string) ($row['tipo_negocio'] ?? '')), 'UTF-8');
    $out = [];
    foreach (self::KINDS as $kind => $label) {
      $applies = str_contains($business, $kind) || self::price($row, $kind) > 0;
      if (!$applies) {
        continue;
      }
      $text = self::build($row, $kind);
      $out[$kind] = ['label' => $label, 'text' => $text, 'missing' => $text === '' ? self::MISSING[$kind] : ''];
    }
    return $out;
  }

  /**
   * Texto de una variante ('arriendo' o 'venta'), o vacío si falta su precio.
   * @param array<string,mixed> $row
   */
  public static function build(array $row, string $kind): string
  {
    $kind = mb_strtolower(trim($kind), 'UTF-8');
    if (!isset(self::KINDS[$kind])) {
      return '';
    }
    $price = self::price($row, $kind);
    if ($price <= 0) {
      return '';
    }

    $code = trim((string) ($row['codigo'] ?? ''));
    if ($code === '') {
      $code = trim((string) ($row['_ID'] ?? ''));
    }
    $code = $code === '0' ? '' : $code;
    $lines = ['🏡 ' . self::type($row) . ' en ' . $kind . ($code !== '' ? ' COD ' . $code : '')];

    $block = [];
    $place = trim((string) ($row['barrio'] ?? ''));
    if ($place === '') {
      $place = trim((string) ($row['ciudad'] ?? ''));
    }
    if ($place !== '') {
      $block[] = '📍 Ubicado ' . $place;
    }
    $features = self::features($row);
    if ($features !== '') {
      $block[] = $features;
    }
    if ($block !== []) {
      $lines[] = '';
      array_push($lines, ...$block);
    }

    $lines[] = '';
    if ($kind === 'venta') {
      $lines[] = '✅ Valor Comercial: ' . self::money($price);
      return implode("\n", $lines);
    }
    $admin = CommercialDashboardView::parsePrice($row['precio_admin'] ?? $row['precio_administracion'] ?? null);
    $lines[] = '💰 Canon: ' . self::money($price);
    if (self::isYes($row['administracion_incluida'] ?? '')) {
      $lines[] = '🏢 Administración: incluida';
      $admin = 0.0;
    } elseif ($admin > 0) {
      $lines[] = '🏢 Administración: ' . self::money($admin);
    } else {
      $admin = 0.0;
    }
    $lines[] = '✅ Total: ' . self::money($price + $admin);
    return implode("\n", $lines);
  }

  /** "$840.000". */
  public static function money(float $value): string
  {
    return '$' . number_format(round($value), 0, ',', '.');
  }

  /** @param array<string,mixed> $row */
  private static function price(array $row, string $kind): float
  {
    return CommercialDashboardView::parsePrice($row[$kind === 'venta' ? 'precio_venta' : 'precio_arriendo'] ?? null);
  }

  /** @param array<string,mixed> $row */
  private static function type(array $row): string
  {
    $type = trim((string) ($row['tipo_inmueble'] ?? ''));
    if ($type === '') {
      return 'Inmueble';
    }
    return self::SHORT_TYPES[mb_strtolower($type, 'UTF-8')] ?? $type;
  }

  /**
   * "[2] habitaciones | [2] baños | [N/A] parqueadero(s) | [52] m²". Sin dato o en 0 va N/A; el área solo si se sabe
   * (la construida, si no la privada y si no la del terreno, como QuoteComparison::normalize). Sin ningún dato, vacío.
   * @param array<string,mixed> $row
   */
  private static function features(array $row): string
  {
    $rooms = self::count($row['habitaciones'] ?? null);
    $baths = self::count($row['banos'] ?? null);
    $parking = self::count($row['parqueaderos'] ?? $row['parqueadero'] ?? null);
    $area = 0.0;
    foreach (['area_construida', 'area_privada', 'area_terreno'] as $column) {
      $area = CommercialDashboardView::parsePrice($row[$column] ?? null);
      if ($area > 0) {
        break;
      }
    }
    if ($rooms === '' && $baths === '' && $parking === '' && $area <= 0) {
      return '';
    }
    $parts = [
      '[' . ($rooms !== '' ? $rooms : 'N/A') . '] ' . ($rooms === '1' ? 'habitación' : 'habitaciones'),
      '[' . ($baths !== '' ? $baths : 'N/A') . '] ' . ($baths === '1' ? 'baño' : 'baños'),
      '[' . ($parking !== '' ? $parking : 'N/A') . '] parqueadero(s)',
    ];
    if ($area > 0) {
      $parts[] = '[' . rtrim(rtrim(number_format($area, 2, ',', '.'), '0'), ',') . '] m²';
    }
    return implode(' | ', $parts);
  }

  /** Cantidad como texto ("2", "1,5"), o vacío si no hay o es 0. @param mixed $value */
  private static function count($value): string
  {
    $text = str_replace(',', '.', (string) preg_replace('/[^\d,.]/', '', trim((string) $value)));
    if ($text === '' || !is_numeric($text) || (float) $text <= 0) {
      return '';
    }
    $number = (float) $text;
    return floor($number) === $number ? (string) (int) $number : str_replace('.', ',', (string) $number);
  }

  /** "Si", "Sí", "true", "1" o la lista serializada con "Si" (a:1:{i:0;s:2:"Si";}). @param mixed $value */
  public static function isYes($value): bool
  {
    $text = mb_strtolower(trim((string) $value), 'UTF-8');
    if (in_array($text, ['si', 'sí', 'yes', 'true', '1'], true)) {
      return true;
    }
    return str_contains($text, '"si"') || str_contains($text, '"sí"');
  }
}
