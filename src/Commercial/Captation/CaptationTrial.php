<?php

declare(strict_types=1);

namespace SCM\Commercial\Captation;

use SCM\Commercial\CommercialTaskTools;

/**
 * Prueba con una sola persona de los controles de captación: mientras EMPLOYEE tenga un id_empleado, las reglas nuevas de
 * cierre, postergación y traslado y los avisos de Captaciones por revisar son solo para esa persona; a los demás todo les
 * funciona como antes. Para activarlo a todo el equipo se deja en ''.
 */
final class CaptationTrial
{
  public const EMPLOYEE = '1';

  public static function includes(string $employee, string $only = self::EMPLOYEE): bool
  {
    return $only === '' || trim($employee) === $only;
  }

  /** Tareas de captación y recaptación. @param array<string,mixed> $task */
  public static function isCaptation(array $task): bool
  {
    return in_array(CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task)), ['captacion', 'recaptacion'], true);
  }

  /** Si a quien opera esta tarea ya le aplican las reglas nuevas. @param array<string,mixed> $task */
  public static function applies(array $task, string $actor, string $only = self::EMPLOYEE): bool
  {
    return self::isCaptation($task) && self::includes($actor, $only);
  }
}
