<?php

declare(strict_types=1);

namespace SCM\Commercial\FollowUp;

use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * A quién aplican las alertas de seguimiento (Configuración › Seguimiento y calidad › Activación, ModuleActivation). En
 * prueba con una persona solo cuentan las tareas a su cargo y los avisos de supervisión le llegan a ella, no a los marcados
 * en Notificaciones internas. Al activarlas vuelve a empezar la cuenta: no sale una avalancha con lo que pasó antes.
 */
final class FollowUpTrial
{
  /** '' = todo el equipo, un id_empleado = solo esa persona, ModuleActivation::OFF = nadie. */
  public static function scope(Settings $settings): string
  {
    return ModuleActivation::scope($settings, ModuleActivation::FOLLOW_UP);
  }

  /** Si la tarea de esa persona entra. */
  public static function includes(string $employee, string $only): bool
  {
    return ModuleActivation::includes($employee, $only);
  }

  /**
   * Quién recibe los avisos de supervisión durante la prueba; null cuando ya está activo para todos (los marcados).
   * @return list<array{id:string,nombre:string,correo:string,celular:string,copia:bool,por_correo:bool,por_whatsapp:bool}>|null
   */
  public static function supervisors(Database $db, string $only): ?array
  {
    if ($only === '') {
      return null;
    }
    $row = $db->getRow('SELECT `id_empleado`, `nombre`, `correo`, `celular` FROM `' . $db->table('jet_cct_funcionarios') . "` WHERE `id_empleado` = ? AND `activo` = 'Si' LIMIT 1", [$only]);
    return $row === null ? [] : [['id' => trim((string) $row['id_empleado']), 'nombre' => (string) $row['nombre'], 'correo' => (string) $row['correo'], 'celular' => (string) $row['celular'], 'copia' => true, 'por_correo' => true, 'por_whatsapp' => true]];
  }
}
