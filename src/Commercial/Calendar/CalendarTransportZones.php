<?php

declare(strict_types=1);

namespace SCM\Commercial\Calendar;

use SCM\Core\Settings;

/**
 * Zonas lejanas del reporte comercial (Configuración › Actividades comerciales › Transporte por zona). Donde hay que tomar
 * moto (zona norte, Mamonal…) el transporte normal (`valor_transporte`) no alcanza: al cerrar la cita se elige la zona y
 * el valor por trayecto sale de aquí, nunca del navegador. Es propio del panel comercial: va en Settings.
 */
final class CalendarTransportZones
{
  public const SETTING = 'commercial_transport_zones';
  public const MAX_ZONES = 40;
  public const MAX_VALUE = 1000000;

  /** @return list<array{id:string,nombre:string,valor:int}> */
  public static function all(?Settings $settings): array
  {
    if ($settings === null) {
      return [];
    }
    try {
      $raw = $settings->get(self::SETTING, []);
    } catch (\Throwable) {
      return [];
    }
    $zones = [];
    foreach (is_array($raw) ? $raw : [] as $row) {
      if (!is_array($row)) {
        continue;
      }
      $id = (string) ($row['id'] ?? '');
      $name = trim((string) ($row['nombre'] ?? ''));
      $value = (int) ($row['valor'] ?? 0);
      if (preg_match('/^z[0-9a-f]{8}$/', $id) === 1 && $name !== '' && $value > 0) {
        $zones[] = ['id' => $id, 'nombre' => $name, 'valor' => $value];
      }
    }
    return $zones;
  }

  /** @return array{id:string,nombre:string,valor:int}|null */
  public static function find(?Settings $settings, string $id): ?array
  {
    foreach (self::all($settings) as $zone) {
      if ($zone['id'] === $id) {
        return $zone;
      }
    }
    return null;
  }

  /**
   * Guarda la lista completa. Las zonas nuevas llegan sin id y reciben uno que no cambia al renombrarlas.
   * @param array<int,mixed> $rows
   * @return list<array{id:string,nombre:string,valor:int}>
   */
  public static function save(Settings $settings, array $rows, int $userId): array
  {
    $clean = [];
    $names = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $name = preg_replace('/\s+/u', ' ', trim((string) ($row['nombre'] ?? ''))) ?? '';
      if ($name === '' || mb_strlen($name) > 80) {
        throw new \InvalidArgumentException('Cada zona necesita un nombre de hasta 80 caracteres.');
      }
      $key = mb_strtolower($name, 'UTF-8');
      if (isset($names[$key])) {
        throw new \InvalidArgumentException('La zona "' . $name . '" está repetida.');
      }
      $names[$key] = true;
      $raw = preg_replace('/[^0-9]/', '', (string) ($row['valor'] ?? '')) ?? '';
      $value = (int) $raw;
      if ($raw === '' || $value < 1 || $value > self::MAX_VALUE) {
        throw new \InvalidArgumentException('El valor por trayecto de "' . $name . '" debe estar entre $1 y $' . number_format(self::MAX_VALUE, 0, ',', '.') . '.');
      }
      $id = (string) ($row['id'] ?? '');
      if (preg_match('/^z[0-9a-f]{8}$/', $id) !== 1) {
        $id = 'z' . bin2hex(random_bytes(4));
      }
      $clean[] = ['id' => $id, 'nombre' => $name, 'valor' => $value];
    }
    if (count($clean) > self::MAX_ZONES) {
      throw new \InvalidArgumentException('Se admiten hasta ' . self::MAX_ZONES . ' zonas.');
    }
    $settings->set(self::SETTING, $clean, $userId);
    $settings->refresh();
    return $clean;
  }
}
