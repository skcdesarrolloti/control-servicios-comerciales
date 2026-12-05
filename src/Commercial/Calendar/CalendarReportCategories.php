<?php

declare(strict_types=1);

namespace SCM\Commercial\Calendar;

use SCM\Core\Settings;

/**
 * Qué categorías del calendario piden reporte comercial al finalizar (y con él, cobrar transporte) y en cuáles el inmueble
 * es obligatorio para cobrar (Configuración › Actividades comerciales › Calendario, columna "Cobra transporte"). Es propio
 * del panel comercial: va en Settings. Una categoría sin valor guardado sigue la regla de siempre: 3, 26 y 40 con inmueble;
 * las de nombre comercial (comercial, promoción, captación, avalúo, precaptador) sin inmueble; las demás no piden reporte.
 */
final class CalendarReportCategories
{
  public const SETTING = 'commercial_report_categories';
  public const NO = 'no';
  public const REPORT = 'reporte';
  public const WITH_PROPERTY = 'inmueble';
  public const MODES = [self::NO, self::REPORT, self::WITH_PROPERTY];
  /** La regla anterior (igual a COMMERCIAL_REPORT_CATEGORIES del panel inmobiliario). */
  public const DEFAULT_PROPERTY_CATEGORIES = [3, 26, 40];
  public const COMMERCIAL_WORDS = ['comercial', 'promocion', 'captacion', 'avaluo', 'precaptador', 'precaptacion'];

  /** @return array<int,string> id de categoría => modo guardado */
  public static function stored(?Settings $settings): array
  {
    if ($settings === null) {
      return [];
    }
    try {
      $raw = $settings->get(self::SETTING, []);
    } catch (\Throwable) {
      return [];
    }
    $modes = [];
    foreach (is_array($raw) ? $raw : [] as $id => $mode) {
      if ((int) $id > 0 && in_array($mode, self::MODES, true)) {
        $modes[(int) $id] = (string) $mode;
      }
    }
    return $modes;
  }

  public static function mode(?Settings $settings, int $id, string $name): string
  {
    $stored = self::stored($settings);
    return $stored[$id] ?? self::defaultMode($id, $name);
  }

  public static function defaultMode(int $id, string $name): string
  {
    if (in_array($id, self::DEFAULT_PROPERTY_CATEGORIES, true)) {
      return self::WITH_PROPERTY;
    }
    // Sin depender de iconv (en Windows translitera distinto): minúsculas y tildes fuera.
    $text = strtr(mb_strtolower($name, 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    foreach (self::COMMERCIAL_WORDS as $word) {
      if (strpos($text, $word) !== false) {
        return self::REPORT;
      }
    }
    return self::NO;
  }

  /**
   * Guarda el modo de las categorías que llegan; las demás conservan el suyo.
   * @param array<int|string,mixed> $modes id => modo
   */
  public static function save(Settings $settings, array $modes, int $userId): void
  {
    $stored = self::stored($settings);
    foreach ($modes as $id => $mode) {
      if ((int) $id <= 0) {
        continue;
      }
      if (!in_array($mode, self::MODES, true)) {
        throw new \InvalidArgumentException('Elige si la categoría cobra transporte: No, Sí o Sí, con inmueble.');
      }
      $stored[(int) $id] = (string) $mode;
    }
    ksort($stored);
    $settings->set(self::SETTING, $stored, $userId);
  }
}
