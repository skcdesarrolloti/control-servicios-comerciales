<?php

declare(strict_types=1);

namespace SCM\Commercial\FollowUp;

/**
 * Reglas del seguimiento, sin base de datos ni avisos: con una tarea, sus eventos y la hora dice en qué va cada control.
 *
 * Un traslado no reinicia ningún plazo, porque se cuentan desde la creación o desde el último avance y no desde quien la
 * tiene. Una acción hecha exactamente en el límite cumple. Mientras la tarea está postergada, el tiempo no corre; una cita
 * por venir detiene solo Seguimiento y Sin avance.
 */
final class FollowUpEngine
{
  /** Contactos de un funcionario hacia el cliente. */
  private const ATTEMPTS = ['intento', 'cotizacion', 'sin_oferta'];
  /** Avances del cliente o del negocio: repetir intentos sin respuesta no cuenta como avance. */
  private const PROGRESS = ['respuesta', 'cita', 'visita', 'estudio', 'decision'];

  public const LEVELS = [0 => 'A tiempo', 1 => 'Por vencer', 2 => 'Vencida', 3 => 'En supervisión'];

  public function __construct(private FollowUpPolicy $policy)
  {
  }

  /**
   * @param array{creada:int,empleado:string,cerrada:bool,postergada:bool,linea?:string} $task Con «linea» (arriendo o venta) se usan sus plazos.
   * @param list<array{tipo:string,ts:int,id:string,hasta?:int,resultado?:string}> $events
   * @return array<string,array{regla:string,ciclo:string,inicio:int,limite:int,nivel:int,estado:string,cumplido_en:int,evidencia:string,linea:string}>
   */
  public function evaluate(array $task, array $events, int $now): array
  {
    $created = $task['creada'];
    if ($created <= 0) {
      return [];
    }
    $events = array_values(array_filter($events, static fn(array $event): bool => $event['ts'] >= $created && $event['ts'] <= $now));
    usort($events, static fn(array $a, array $b): int => [$a['ts'], $a['id']] <=> [$b['ts'], $b['id']]);
    $stops = $this->postponements($task, $events);
    $appointments = array_merge($stops, array_values(array_map(static fn(array $event): array => [$event['ts'], $event['hasta']],
      array_filter($events, static fn(array $event): bool => $event['tipo'] === 'cita' && ($event['hasta'] ?? 0) > $event['ts']))));

    $first = static function (array $types, int $after = 0) use ($events): ?array {
      foreach ($events as $event) {
        if ($event['ts'] > $after && in_array($event['tipo'], $types, true)) return $event;
      }
      return null;
    };
    $out = [];
    if ($task['empleado'] === '') {
      $out['asignacion'] = $this->control('asignacion', 'creacion', $created, null, $stops, $task, $now);
    }
    $out['gestion'] = $this->control('gestion', 'creacion', $created, $first(array_merge(self::ATTEMPTS, self::PROGRESS)), $stops, $task, $now);
    $out['cotizacion'] = $this->control('cotizacion', 'creacion', $created, $first(['cotizacion', 'sin_oferta', 'estudio', 'decision']), $stops, $task, $now);
    $quote = $first(['cotizacion']);
    if ($quote !== null) {
      $out['seguimiento'] = $this->control('seguimiento', $quote['id'], $quote['ts'], $first(array_merge(['intento'], self::PROGRESS), $quote['ts']), $appointments, $task, $now);
    }

    // Último avance: el del cliente o la primera cotización (otra cotización no reinicia el reloj). Con el estudio aprobado
    // el negocio pasa a la entrega y ya no se mide aquí.
    $last = ['id' => 'creacion', 'ts' => $created];
    $approved = false;
    foreach ($events as $event) {
      if ($event === $quote || in_array($event['tipo'], self::PROGRESS, true)) $last = $event;
      if ($event['tipo'] === 'decision') $approved = ($event['resultado'] ?? '') === 'aprobado';
    }
    if (!$approved) {
      $out['estancamiento'] = $this->control('estancamiento', $last['id'], $last['ts'], null, $appointments, $task, $now);
    }
    return $out;
  }

  /**
   * @param array<string,mixed>|null $done Primer evento que cumple el control.
   * @param list<array{0:int,1:int|null}> $stops
   * @param array{creada:int,empleado:string,cerrada:bool,postergada:bool,linea?:string} $task
   * @return array{regla:string,ciclo:string,inicio:int,limite:int,nivel:int,estado:string,cumplido_en:int,evidencia:string,linea:string}
   */
  private function control(string $rule, string $cycle, int $from, ?array $done, array $stops, array $task, int $now): array
  {
    $line = $task['linea'] ?? 'arriendo';
    [$warning, $limit, $escalation] = $this->policy->limits($rule, $line);
    $due = $this->due($from, $limit, $stops);
    $at = $done['ts'] ?? $now;
    $level = 0;
    if ($warning > 0 && ($soon = $this->due($from, $warning, $stops)) !== null && $at >= $soon) $level = 1;
    if ($due !== null && $at > $due) $level = 2;
    if (($last = $this->due($from, $escalation, $stops)) !== null && $at > $last) $level = 3;
    $state = match (true) {
      $done !== null => $level >= 2 ? 'cumplido_tarde' : 'cumplido',
      $task['cerrada'] => 'cerrada',
      $task['postergada'] => 'pausado',
      default => 'activo',
    };
    return ['regla' => $rule, 'ciclo' => $cycle, 'inicio' => $from, 'limite' => $due ?? 0, 'nivel' => $level, 'estado' => $state,
      'cumplido_en' => (int) ($done['ts'] ?? 0), 'evidencia' => (string) ($done['id'] ?? ''), 'linea' => $line];
  }

  /**
   * Cuándo se cumplen esos minutos hábiles sin contar las pausas; null si una pausa sigue abierta antes de cumplirse.
   * @param list<array{0:int,1:int|null}> $stops
   */
  private function due(int $from, int $minutes, array $stops): ?int
  {
    usort($stops, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    $clock = $this->policy->clock();
    $left = $minutes * 60;
    foreach ($stops as [$start, $end]) {
      if ($end !== null && $end <= $from) continue;
      if ($start > $from) {
        $available = $clock->elapsedSeconds($from, $start);
        if ($available >= $left) break;
        $left -= $available;
      }
      if ($end === null) return null;
      $from = $end;
    }
    return $clock->addSeconds($from, $left);
  }

  /**
   * @param array{creada:int,empleado:string,cerrada:bool,postergada:bool} $task
   * @param list<array<string,mixed>> $events
   * @return list<array{0:int,1:int|null}> Tiempos en que la tarea estuvo postergada; null = sigue postergada.
   */
  private function postponements(array $task, array $events): array
  {
    $out = [];
    $start = null;
    $lastTs = $task['creada'];
    foreach ($events as $event) {
      if ($event['tipo'] === 'postergacion') {
        $start ??= $event['ts'];
      } elseif ($event['tipo'] === 'reactivacion' && $start !== null) {
        $out[] = [$start, $event['ts']];
        $start = null;
      }
      $lastTs = $event['ts'];
    }
    if ($task['postergada']) {
      $out[] = [$start ?? $lastTs, null];
    }
    return $out;
  }
}
