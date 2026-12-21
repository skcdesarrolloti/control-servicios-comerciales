<?php

declare(strict_types=1);

namespace SCM\Commercial\FollowUp;

use SCM\Core\Database;

/**
 * Prueba con una sola persona de lo que el panel envía solo (alertas de seguimiento y encuesta al cliente): mientras EMPLOYEE
 * tenga un id_empleado, solo cuentan las tareas a cargo de esa persona y los avisos de supervisión le llegan a ella, no a
 * los marcados en Notificaciones internas. Para activarlo a todo el equipo se deja vacío (''): ese día vuelve a empezar la
 * cuenta (FollowUpPolicy::start), así no sale una avalancha con lo que pasó durante la prueba.
 */
final class FollowUpTrial
{
  public const EMPLOYEE = '1';

  /** Si la tarea de esa persona entra. */
  public static function includes(string $employee, string $only = self::EMPLOYEE): bool
  {
    return $only === '' || trim($employee) === $only;
  }

  /**
   * Quién recibe los avisos de supervisión durante la prueba; null cuando ya está activo para todos (los marcados).
   * @return list<array{id:string,nombre:string,correo:string,celular:string,copia:bool,por_correo:bool,por_whatsapp:bool}>|null
   */
  public static function supervisors(Database $db, string $only = self::EMPLOYEE): ?array
  {
    if ($only === '') {
      return null;
    }
    $row = $db->getRow('SELECT `id_empleado`, `nombre`, `correo`, `celular` FROM `' . $db->table('jet_cct_funcionarios') . "` WHERE `id_empleado` = ? AND `activo` = 'Si' LIMIT 1", [$only]);
    return $row === null ? [] : [['id' => trim((string) $row['id_empleado']), 'nombre' => (string) $row['nombre'], 'correo' => (string) $row['correo'], 'celular' => (string) $row['celular'], 'copia' => true, 'por_correo' => true, 'por_whatsapp' => true]];
  }
}
