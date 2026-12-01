<?php

declare(strict_types=1);

namespace SCM\Commercial\Calendar;

use SCM\Core\Database;

/**
 * A qué panel pertenece cada categoría del calendario: comercial, inmobiliario o ambos (hay eventos que sirven a los dos).
 * Se guarda en la fila compartida `calendario_categorias_panel` de wp_jet_cct_confi_sistema como {"id": "comercial"}, para
 * que el panel inmobiliario (control-servicios-inmobiliarios, SCM\Modules\Calendar\CalendarCategoryPanels) lea lo mismo:
 * mantener las dos clases iguales. Una categoría sin valor es de los dos.
 */
final class CalendarCategoryPanels
{
  public const SETTING = 'calendario_categorias_panel';
  public const PANELS = ['comercial', 'inmobiliario', 'ambos'];

  /** @return array<string,string> id => panel, solo las marcadas. */
  public static function load(Database $db): array
  {
    $raw = $db->getVar('SELECT `valor` FROM `' . $db->table('jet_cct_confi_sistema') . '` WHERE `funcion` = ? ORDER BY `_ID` DESC LIMIT 1', [self::SETTING]);
    $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    $map = [];
    foreach (is_array($decoded) ? $decoded : [] as $id => $panel) {
      if (ctype_digit((string) $id) && in_array($panel, self::PANELS, true)) {
        $map[(string) $id] = $panel;
      }
    }
    return $map;
  }

  /** @param array<string,string> $map */
  public static function panel(array $map, int $id): string
  {
    return array_key_exists((string) $id, $map) ? $map[(string) $id] : 'ambos';
  }

  public static function clean(mixed $panel, string $default = 'ambos'): string
  {
    return in_array($panel, self::PANELS, true) ? (string) $panel : $default;
  }
}
