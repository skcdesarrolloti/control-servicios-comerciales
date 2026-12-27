<?php

declare(strict_types=1);

namespace SCM\Commercial\PropertyChecks;

/**
 * Lo que el título y la descripción dicen del inmueble, para compararlo con los datos (SKC 3.1.6 v3, punto 5). Solo lee: nunca
 * cambia un dato por lo que diga el texto. Cada hallazgo trae el pedazo de texto, para señalarlo.
 */
final class PropertyTextReader
{
  private const NUMBERS = ['un' => 1, 'una' => 1, 'uno' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10];

  /** Sin etiquetas, tildes ni mayúsculas, y con el mismo largo que el original para poder citarlo. */
  public static function plain(string $text): string
  {
    $text = mb_strtolower($text, 'UTF-8');
    return strtr($text, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
  }

  public static function clean(string $html): string
  {
    $text = html_entity_decode(strip_tags((string) preg_replace('/<(br|\/p|\/li|\/div)[^>]*>/i', ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim((string) preg_replace('/\s+/u', ' ', $text));
  }

  /**
   * Medidas en m² que menciona. @return list<array{valor:float,texto:string}>
   */
  public static function areas(string $text): array
  {
    $out = [];
    preg_match_all('/(\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?|\d+(?:[.,]\d{1,2})?)\s*(?:m2|m²|mts2|mts²|mt2|mts\b|metros)\s*(cuadrados)?/u', self::plain($text), $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    foreach ($found as $match) {
      $whole = $match[0][0];
      // «a 200 metros de la playa» es una distancia.
      if (preg_match('/(metros|mts)$/u', trim($whole)) === 1) continue;
      $raw = $match[1][0];
      $value = preg_match('/^\d{1,3}(\.\d{3})+/', $raw) === 1 ? (float) str_replace(['.', ','], ['', '.'], $raw) : (float) str_replace(',', '.', $raw);
      if ($value > 0) $out[] = ['valor' => $value, 'texto' => self::quote($text, $match[0][1], strlen($whole))];
    }
    return $out;
  }

  /** Valores en pesos. @return list<array{valor:float,texto:string}> */
  public static function amounts(string $text): array
  {
    $out = [];
    preg_match_all('/\$\s?(\d{1,3}(?:[.,\']\d{3}){1,4}|\d{6,12})/u', self::plain($text), $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    foreach ($found as $match) $out[] = ['valor' => (float) preg_replace('/\D/', '', $match[1][0]), 'texto' => self::quote($text, $match[0][1], strlen($match[0][0]))];
    return $out;
  }

  /** Cuántas habitaciones o baños dice. @return list<array{valor:int,texto:string}> */
  public static function counts(string $text, string $words): array
  {
    $out = [];
    preg_match_all('/\b(\d{1,2}|' . implode('|', array_keys(self::NUMBERS)) . ')\s+(?:amplias?\s+|comodas?\s+|grandes?\s+)?(?:' . $words . ')\b/u', self::plain($text), $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    foreach ($found as $match) $out[] = ['valor' => self::NUMBERS[$match[1][0]] ?? (int) $match[1][0], 'texto' => self::quote($text, $match[0][1], strlen($match[0][0]))];
    return $out;
  }

  /** El primer pedazo que cumple el patrón (sobre el texto sin tildes), o ''. */
  public static function find(string $text, string $pattern): string
  {
    return preg_match($pattern, self::plain($text), $match, PREG_OFFSET_CAPTURE) === 1 ? self::quote($text, $match[0][1], strlen($match[0][0])) : '';
  }

  /** El pedazo del texto original. Las posiciones son del texto sin tildes: se pasan a caracteres. */
  private static function quote(string $text, int $offset, int $length): string
  {
    $plain = self::plain($text);
    $start = mb_strlen(substr($plain, 0, $offset), 'UTF-8');
    return trim(mb_substr($text, $start, mb_strlen(substr($plain, $offset, $length), 'UTF-8'), 'UTF-8'));
  }
}
