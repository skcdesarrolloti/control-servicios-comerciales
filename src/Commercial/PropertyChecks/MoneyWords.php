<?php

declare(strict_types=1);

namespace SCM\Commercial\PropertyChecks;

/** Un valor en pesos escrito en letras, para ver de un vistazo si sobra o falta un cero. */
final class MoneyWords
{
  private const UNITS = ['', 'un', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve', 'diez', 'once', 'doce', 'trece', 'catorce', 'quince', 'dieciséis', 'diecisiete', 'dieciocho', 'diecinueve',
    'veinte', 'veintiún', 'veintidós', 'veintitrés', 'veinticuatro', 'veinticinco', 'veintiséis', 'veintisiete', 'veintiocho', 'veintinueve'];
  private const TENS = [3 => 'treinta', 'cuarenta', 'cincuenta', 'sesenta', 'setenta', 'ochenta', 'noventa'];
  private const HUNDREDS = ['', 'ciento', 'doscientos', 'trescientos', 'cuatrocientos', 'quinientos', 'seiscientos', 'setecientos', 'ochocientos', 'novecientos'];

  public static function pesos(float $value): string
  {
    $value = (int) round($value);
    if ($value <= 0) return 'cero pesos';
    $millions = intdiv($value, 1000000);
    $rest = $value % 1000000;
    $words = [];
    if ($millions > 0) $words[] = $millions === 1 ? 'un millón' : self::thousands($millions) . ' millones';
    if ($rest > 0) $words[] = self::thousands($rest);
    return implode(' ', $words) . ($rest === 0 ? ' de pesos' : ' pesos');
  }

  private static function thousands(int $value): string
  {
    $thousands = intdiv($value, 1000);
    $rest = $value % 1000;
    return trim(($thousands === 0 ? '' : ($thousands === 1 ? 'mil' : self::hundreds($thousands) . ' mil')) . ' ' . self::hundreds($rest));
  }

  private static function hundreds(int $value): string
  {
    if ($value === 100) return 'cien';
    $rest = $value % 100;
    $tail = $rest < 30 ? self::UNITS[$rest] : self::TENS[intdiv($rest, 10)] . ($rest % 10 > 0 ? ' y ' . self::UNITS[$rest % 10] : '');
    return trim(self::HUNDREDS[intdiv($value, 100)] . ' ' . $tail);
  }
}
