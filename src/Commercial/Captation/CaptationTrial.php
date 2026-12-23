<?php

declare(strict_types=1);

namespace SCM\Commercial\Captation;

use SCM\Commercial\CommercialTaskTools;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Settings;

/**
 * A quién aplican los controles de captación (Configuración › Seguimiento y calidad › Activación, ModuleActivation): las
 * reglas nuevas de cierre, postergación y traslado y los avisos de Captaciones por revisar. En prueba son solo para una
 * persona; a los demás todo les funciona como antes.
 */
final class CaptationTrial
{
  /** '' = todo el equipo, un id_empleado = solo esa persona, ModuleActivation::OFF = nadie. */
  public static function scope(Settings $settings): string
  {
    return ModuleActivation::scope($settings, ModuleActivation::CAPTATION);
  }

  public static function includes(string $employee, string $only): bool
  {
    return ModuleActivation::includes($employee, $only);
  }

  /** Tareas de captación y recaptación. @param array<string,mixed> $task */
  public static function isCaptation(array $task): bool
  {
    return in_array(CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task)), ['captacion', 'recaptacion'], true);
  }

  /** Si a quien opera esta tarea ya le aplican las reglas nuevas. @param array<string,mixed> $task */
  public static function applies(array $task, string $actor, string $only): bool
  {
    return self::isCaptation($task) && self::includes($actor, $only);
  }
}
