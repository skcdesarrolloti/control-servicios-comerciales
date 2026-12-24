<?php

declare(strict_types=1);

namespace SCM\Commercial\Attribution;

use SCM\Core\Database;

/** Lectura de los formularios de campañas y creación de sus tablas. */
final class AttributionInput
{
  /** @param array<string,mixed> $input */
  public static function text(array $input, string $key, int $max): string
  {
    return is_scalar($input[$key] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $input[$key]))), 0, $max, 'UTF-8') : '';
  }

  /** AAAA-MM-DD, o vacío. @param array<string,mixed> $input */
  public static function day(array $input, string $key): string
  {
    $value = self::text($input, $key, 10);
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if ($value !== '' && ($date === false || $date->format('Y-m-d') !== $value)) throw new \InvalidArgumentException('Revisa la fecha.');
    return $value;
  }

  /** Pesos colombianos sin decimales: 600000, $600.000 o -20.000. null si no es un valor. @param array<string,mixed> $input */
  public static function money(array $input, string $key): ?int
  {
    $value = str_replace(['$', ' ', "\u{00A0}"], '', self::text($input, $key, 30));
    if ($value === '') return null;
    if (preg_match('/^-?(\d{1,12}|\d{1,3}(\.\d{3}){1,3}|\d{1,3}(,\d{3}){1,3})$/', $value) !== 1) throw new \InvalidArgumentException('Escribe el valor en pesos, sin decimales. Ejemplo: 600.000.');
    return (int) str_replace(['.', ','], '', $value);
  }

  /** @param array<string,mixed> $input @param array<string,string> $options */
  public static function choice(array $input, string $key, array $options, string $message): string
  {
    $value = self::text($input, $key, 40);
    if (!isset($options[$value])) throw new \InvalidArgumentException($message);
    return $value;
  }

  /** @param array<string,mixed> $input @return list<string> */
  public static function many(array $input, string $key): array
  {
    $value = $input[$key] ?? [];
    return array_values(array_unique(array_filter(array_map(static fn(mixed $item): string => is_scalar($item) ? trim((string) $item) : '', is_array($value) ? $value : explode(',', is_scalar($value) ? (string) $value : '')))));
  }

  public static function table(Database $db, string $table, string $columns, string $keys): void
  {
    $mysql = $db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $id = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    // En SQLite (pruebas) solo hacen falta las llaves únicas.
    preg_match_all('/UNIQUE KEY \w+ (\([^)]*\))/', $keys, $unique);
    $extra = $mysql ? $keys : implode(', ', array_map(static fn(string $on): string => 'UNIQUE ' . $on, $unique[1]));
    $db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$table}` (id {$id}, {$columns}" . ($extra !== '' ? ', ' . $extra : '') . ')' . ($mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ''));
  }
}
