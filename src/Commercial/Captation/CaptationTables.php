<?php

declare(strict_types=1);

namespace SCM\Commercial\Captation;

use SCM\Core\Database;

/**
 * Tablas propias de los controles de captación (se crean solas). Reportes las lee en MercadeoOportunidades: si cambia una
 * columna, cambiarla también allá.
 *
 *  - scm_captation_log: con qué inmueble o con qué otra tarea se cerró, y qué se hará al retomar. Una fila por hecho.
 *  - scm_captation_handoffs: traslados y si quien recibe los aceptó o los devolvió.
 *  - scm_captation_reviews: una fila por tarea, regla y ciclo; avisos enviados y lo que decidió quien revisa.
 */
final class CaptationTables
{
  public const LOG = 'scm_captation_log';
  public const HANDOFFS = 'scm_captation_handoffs';
  public const REVIEWS = 'scm_captation_reviews';

  private const COLUMNS = [
    self::LOG => "`id_tarea` BIGINT NOT NULL, `accion` VARCHAR(15) NOT NULL, `estado` VARCHAR(20) NOT NULL DEFAULT '', `codigo` VARCHAR(20) NOT NULL DEFAULT '', `tipo` VARCHAR(15) NOT NULL DEFAULT '',
      `tarea_relacionada` BIGINT NOT NULL DEFAULT 0, `proxima_accion` VARCHAR(200) NOT NULL DEFAULT '', `fecha_retomar` BIGINT NOT NULL DEFAULT 0, `autor` VARCHAR(40) NOT NULL DEFAULT '', `fecha` BIGINT NOT NULL",
    self::HANDOFFS => "`id_tarea` BIGINT NOT NULL, `de` VARCHAR(40) NOT NULL DEFAULT '', `de_nombre` VARCHAR(180) NOT NULL DEFAULT '', `para` VARCHAR(40) NOT NULL, `para_nombre` VARCHAR(180) NOT NULL DEFAULT '',
      `motivo` VARCHAR(500) NOT NULL DEFAULT '', `autor` VARCHAR(40) NOT NULL DEFAULT '', `fecha` BIGINT NOT NULL, `estado` VARCHAR(12) NOT NULL DEFAULT 'pendiente', `respondido` BIGINT NOT NULL DEFAULT 0, `nota` VARCHAR(500) NOT NULL DEFAULT ''",
    self::REVIEWS => "`id_tarea` BIGINT NOT NULL, `regla` VARCHAR(25) NOT NULL, `ciclo` VARCHAR(40) NOT NULL DEFAULT '', `id_empleado` VARCHAR(40) NOT NULL DEFAULT '', `estado` VARCHAR(12) NOT NULL DEFAULT 'abierta',
      `nivel` SMALLINT NOT NULL DEFAULT 0, `detectada` BIGINT NOT NULL, `limite` BIGINT NOT NULL DEFAULT 0, `resuelta` BIGINT NOT NULL DEFAULT 0, `nota` VARCHAR(500) NOT NULL DEFAULT '', `decidio` VARCHAR(40) NOT NULL DEFAULT ''",
  ];
  private const KEYS = [
    self::LOG => ['tarea' => '`id_tarea`'],
    self::HANDOFFS => ['tarea' => '`id_tarea`', 'estado' => '`estado`'],
    self::REVIEWS => ['unica' => '`id_tarea`, `regla`, `ciclo`', 'estado' => '`estado`'],
  ];

  /** @var array<int,array<string,true>> Tablas ya revisadas en esta conexión. */
  private static array $ready = [];

  /** Nombre completo de la tabla, creada si no existía. */
  public static function name(Database $db, string $table): string
  {
    $name = $db->table($table);
    $connection = spl_object_id($db);
    if (isset(self::$ready[$connection][$name])) {
      return $name;
    }
    $mysql = $db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
      $keys = '';
      foreach (self::KEYS[$table] as $key => $columns) $keys .= ', ' . ($key === 'unica' ? 'UNIQUE ' : '') . "KEY `{$key}` ({$columns})";
      $db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$name}` (`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, " . self::COLUMNS[$table] . $keys . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } else {
      $unique = isset(self::KEYS[$table]['unica']) ? ', UNIQUE (' . self::KEYS[$table]['unica'] . ')' : '';
      $db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$name}` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, " . self::COLUMNS[$table] . $unique . ')');
      return $name;
    }
    self::$ready[$connection][$name] = true;
    return $name;
  }
}
