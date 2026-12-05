<?php

declare(strict_types=1);

namespace SCM\Commercial;

/**
 * Lo que se opera desde una tarea (responder, cotizar, cambiar el estado, trasladar, editar, postergar, inmueble, aviso,
 * estudio…) marca su última actividad en las dos columnas: fecha_actualizacion (Unix) y cct_modified (fecha MySQL). El
 * plazo de atención (CommercialSlaService), los listados y el panel inmobiliario leen una u otra.
 */
final class TaskTouch
{
  /** @return array{fecha_actualizacion:int,cct_modified:string} */
  public static function stamp(?int $now = null): array
  {
    $now ??= time();
    return ['fecha_actualizacion' => $now, 'cct_modified' => date('Y-m-d H:i:s', $now)];
  }
}
