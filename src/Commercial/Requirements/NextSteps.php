<?php

declare(strict_types=1);

namespace SCM\Commercial\Requirements;

use SCM\Commercial\CommercialTicketsRepository;
use SCM\Core\Database;

/**
 * Lo que sigue en una tarea, con su fecha: la cita, la próxima llamada, la fecha para retomarla o el recordatorio más cercano,
 * de hoy en adelante. Es lo mismo que Reportes llama proxima_accion.
 */
final class NextSteps
{
  /** @param list<array<string,mixed>> $tasks Filas de la tarea @return array<int,array{0:string,1:int}> por número de tarea */
  public static function of(Database $db, array $tasks, int $now): array
  {
    $zone = new \DateTimeZone('America/Bogota');
    $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->setTime(0, 0)->getTimestamp();
    $dates = [];
    foreach ($tasks as $task) {
      foreach (['Retomarla' => CommercialTicketsRepository::RESUME_COLUMN, 'Recordatorio' => 'fecha_recordatorio'] as $name => $column) {
        if ((int) ($task[$column] ?? 0) >= $today) $dates[(int) $task['_ID']][] = [$name, (int) $task[$column]];
      }
    }
    foreach (array_chunk(array_map(static fn(array $task): int => (int) $task['_ID'], $tasks), 400) as $ids) {
      $marks = implode(',', array_fill(0, count($ids), '?'));
      self::attempt(function () use ($db, $ids, $marks, $zone, $now, &$dates): void {
        foreach ($db->getResults("SELECT `id_ticket`, `fecha_inicio`, `estado` FROM `calendario_actividades` WHERE `id_ticket` IN ({$marks})", $ids) as $row) {
          // «No» es una cita sin hacer; «Si» ya se hizo y las demás se cancelaron.
          $at = date_create_immutable((string) $row['fecha_inicio'], $zone);
          if ($at !== false && $at->getTimestamp() >= $now && strcasecmp(trim((string) $row['estado']), 'No') === 0) $dates[(int) $row['id_ticket']][] = ['Cita', $at->getTimestamp()];
        }
      });
      self::attempt(function () use ($db, $ids, $marks, $today, &$dates): void {
        foreach ($db->getResults('SELECT `id_ticket`, `siguiente_contacto` FROM `' . $db->table('jet_cct_log_llamadas') . "` WHERE `id_ticket` IN ({$marks})", array_map('strval', $ids)) as $row) {
          $raw = trim((string) $row['siguiente_contacto']);
          $at = ctype_digit($raw) ? (int) $raw : (int) strtotime($raw);
          if ($at >= $today) $dates[(int) $row['id_ticket']][] = ['Llamada', $at];
        }
      });
    }
    $out = [];
    foreach ($dates as $task => $list) {
      usort($list, static fn(array $a, array $b): int => $a[1] <=> $b[1]);
      $out[$task] = $list[0];
    }
    return $out;
  }

  /** Si una de las fuentes no se puede leer, valen las demás. */
  private static function attempt(\Closure $read): void
  {
    try {
      $read();
    } catch (\Throwable $error) {
      error_log('[proximo-paso] ' . $error->getMessage());
    }
  }
}
