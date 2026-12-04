<?php

declare(strict_types=1);

namespace SCM\Commercial\Calendar;

use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Zonas lejanas del reporte comercial (Configuración › Actividades comerciales › Transporte por zona). Donde hay que tomar
 * moto (zona norte, Mamonal…) el transporte normal (`valor_transporte`) no alcanza: cada zona agrupa barrios del catálogo
 * de Ubicaciones (`wp_jet_cct_barrios`) y tiene su valor por trayecto. Al cerrar la cita, el inmueble de un barrio de la
 * zona la trae elegida y el valor sale de aquí, nunca del navegador. Es propio del panel comercial: va en Settings.
 */
final class CalendarTransportZones
{
  public const SETTING = 'commercial_transport_zones';
  public const MAX_ZONES = 40;
  public const MAX_VALUE = 1000000;

  /** @return list<array{id:string,nombre:string,valor:int,barrios:list<int>}> */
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
        $zones[] = ['id' => $id, 'nombre' => $name, 'valor' => $value, 'barrios' => self::ids($row['barrios'] ?? [])];
      }
    }
    return $zones;
  }

  /** @return array{id:string,nombre:string,valor:int,barrios:list<int>}|null */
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
   * Barrios de Ubicaciones para elegir en cada zona; vacío si el catálogo no está disponible.
   * @return list<array{id:int,nombre:string,ciudad:string}>
   */
  public static function barrioOptions(Database $db): array
  {
    try {
      $rows = $db->getResults('SELECT `_ID`, `barrio`, `ciudad` FROM `' . $db->table('jet_cct_barrios') . "` WHERE COALESCE(`barrio`, '') <> ''");
    } catch (\Throwable) {
      return [];
    }
    $options = array_map(static fn(array $row): array => ['id' => (int) $row['_ID'], 'nombre' => trim((string) $row['barrio']), 'ciudad' => trim((string) ($row['ciudad'] ?? ''))], $rows);
    usort($options, static fn(array $a, array $b): int => strcmp(self::plain($a['nombre'] . ' ' . $a['ciudad']), self::plain($b['nombre'] . ' ' . $b['ciudad'])));
    return $options;
  }

  /**
   * Zona del barrio de un inmueble (los inmuebles guardan el nombre del barrio y de la ciudad, como en Ubicaciones).
   * @param list<array{id:string,nombre:string,valor:int,barrios:list<int>}> $zones
   * @param list<array{id:int,nombre:string,ciudad:string}> $barrios
   */
  public static function zoneFor(array $zones, array $barrios, string $barrio, string $city = ''): string
  {
    $barrio = self::plain($barrio);
    if ($barrio === '') {
      return '';
    }
    $city = self::plain($city);
    foreach ($barrios as $option) {
      if (self::plain($option['nombre']) !== $barrio || ($city !== '' && $option['ciudad'] !== '' && self::plain($option['ciudad']) !== $city)) {
        continue;
      }
      foreach ($zones as $zone) {
        if (in_array($option['id'], $zone['barrios'], true)) {
          return $zone['id'];
        }
      }
    }
    return '';
  }

  /**
   * Guarda la lista completa. Las zonas nuevas llegan sin id y reciben uno que no cambia al renombrarlas. Un barrio va en
   * una sola zona; con $known, solo se aceptan barrios que existen en Ubicaciones.
   * @param array<int,mixed> $rows
   * @param list<int>|null $known
   * @return list<array{id:string,nombre:string,valor:int,barrios:list<int>}>
   */
  public static function save(Settings $settings, array $rows, int $userId, ?array $known = null): array
  {
    $clean = [];
    $names = [];
    $taken = [];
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
      $barrios = self::ids($row['barrios'] ?? []);
      if ($known !== null) {
        $barrios = array_values(array_intersect($barrios, $known));
      }
      foreach ($barrios as $barrio) {
        if (isset($taken[$barrio])) {
          throw new \InvalidArgumentException('Un barrio no puede estar en dos zonas: revisa "' . $taken[$barrio] . '" y "' . $name . '".');
        }
        $taken[$barrio] = $name;
      }
      $id = (string) ($row['id'] ?? '');
      if (preg_match('/^z[0-9a-f]{8}$/', $id) !== 1) {
        $id = 'z' . bin2hex(random_bytes(4));
      }
      $clean[] = ['id' => $id, 'nombre' => $name, 'valor' => $value, 'barrios' => $barrios];
    }
    if (count($clean) > self::MAX_ZONES) {
      throw new \InvalidArgumentException('Se admiten hasta ' . self::MAX_ZONES . ' zonas.');
    }
    $settings->set(self::SETTING, $clean, $userId);
    $settings->refresh();
    return $clean;
  }

  /** @param mixed $raw @return list<int> */
  private static function ids($raw): array
  {
    return is_array($raw) ? array_values(array_unique(array_filter(array_map('intval', $raw), static fn(int $id): bool => $id > 0))) : [];
  }

  private static function plain(string $text): string
  {
    $text = mb_strtolower(trim($text), 'UTF-8');
    return preg_replace('/\s+/u', ' ', strtr($text, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n'])) ?? $text;
  }
}
