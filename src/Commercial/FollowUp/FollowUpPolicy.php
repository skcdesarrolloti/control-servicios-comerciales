<?php

declare(strict_types=1);

namespace SCM\Commercial\FollowUp;

use SCM\Core\Settings;
use SCM\Support\BusinessHoursClock;

/**
 * Plazos del seguimiento de colocación en arriendo, en minutos hábiles: aviso preventivo, límite y escalamiento de cada
 * control, y el horario laboral con que se cuentan. Se cambian en Configuración › Actividades comerciales › Alertas de
 * seguimiento; cada guardado sube la versión, que queda en cada alerta.
 */
final class FollowUpPolicy
{
  public const SETTING = 'commercial_follow_up';

  /** control => [título, qué se mide, qué hacer (mensaje fijo del aviso)]. */
  public const RULES = [
    'asignacion' => ['Asignación', 'Desde que se crea la tarea hasta que tiene responsable', 'Asigna un consultor/a a la tarea.'],
    'gestion' => ['Primera gestión', 'Desde que se crea la tarea hasta el primer contacto de un funcionario', 'Contacta al cliente y registra el resultado en la tarea.'],
    'cotizacion' => ['Primera cotización', 'Desde que se crea la tarea hasta la primera cotización enviada', 'Envía la cotización o registra que no hay oferta compatible y avísale al cliente.'],
    'seguimiento' => ['Seguimiento', 'Desde la primera cotización hasta el siguiente contacto o avance', 'Pregúntale al cliente si el canon y el barrio se ajustan y registra su respuesta o el próximo paso.'],
    'estancamiento' => ['Sin avance', 'Desde el último avance comprobable de la tarea', 'Define el próximo paso: otra opción de inmueble, una cita o el cierre con su motivo.'],
  ];

  /** Minutos hábiles: [aviso preventivo (0 = no hay), límite, escalamiento]. */
  public const DEFAULTS = [
    'asignacion' => [0, 5, 5],
    'gestion' => [30, 60, 120],
    'cotizacion' => [60, 120, 240],
    'seguimiento' => [360, 480, 960],
    'estancamiento' => [720, 960, 960],
  ];

  private const MAX_MINUTES = 60000;

  /** @var array<string,array{0:int,1:int,2:int}> */
  private array $limits;
  private BusinessHoursClock $clock;

  /** @param array<string,mixed> $stored Lo guardado en Configuración. */
  public function __construct(private array $stored = [])
  {
    $this->limits = self::DEFAULTS;
    foreach (self::DEFAULTS as $rule => $default) {
      $saved = is_array($stored['plazos'][$rule] ?? null) ? array_map('intval', array_values($stored['plazos'][$rule])) : [];
      if (count($saved) === 3 && self::validLimits($saved)) {
        $this->limits[$rule] = [$saved[0], $saved[1], $saved[2]];
      }
    }
    $this->clock = new BusinessHoursClock(is_array($stored['horario'] ?? null) ? $stored['horario'] : BusinessHoursClock::DEFAULT_SCHEDULE);
  }

  public static function from(Settings $settings): self
  {
    $stored = $settings->get(self::SETTING, []);
    return new self(is_array($stored) ? $stored : []);
  }

  /** @return array{0:int,1:int,2:int} */
  public function limits(string $rule): array
  {
    return $this->limits[$rule];
  }

  public function clock(): BusinessHoursClock
  {
    return $this->clock;
  }

  /** @return array{rules:list<array{key:string,title:string,help:string,limits:array{0:int,1:int,2:int}}>,horario:array<string,mixed>} Para Configuración. */
  public function view(): array
  {
    $rules = [];
    foreach (self::RULES as $key => [$title, $help]) {
      $rules[] = ['key' => $key, 'title' => $title, 'help' => $help, 'limits' => $this->limits[$key]];
    }
    return ['rules' => $rules, 'horario' => $this->clock->schedule()];
  }

  public function version(): int
  {
    return max(1, (int) ($this->stored['version'] ?? 1));
  }

  /** Desde cuándo cuentan las tareas (las creadas antes no generan alertas); 0 si el proceso aún no ha corrido. */
  public function since(): int
  {
    return max(0, (int) ($this->stored['desde'] ?? 0));
  }

  /**
   * La primera corrida real fija desde cuándo cuentan: las tareas anteriores nunca generan una avalancha de avisos. Al pasar
   * de la prueba con una persona a todo el equipo (FollowUpTrial) vuelve a empezar, por lo mismo.
   */
  public static function start(Settings $settings, int $now, string $only = FollowUpTrial::EMPLOYEE): self
  {
    $stored = $settings->get(self::SETTING, []);
    $stored = is_array($stored) ? $stored : [];
    if ((int) ($stored['desde'] ?? 0) <= 0 || (string) ($stored['solo'] ?? '') !== $only) {
      $stored['desde'] = $now;
      $stored['solo'] = $only;
      $settings->set(self::SETTING, $stored, 0, true);
      $settings->refresh();
    }
    return new self($stored);
  }

  /** @param array<int,int> $limits */
  private static function validLimits(array $limits): bool
  {
    [$warning, $limit, $escalation] = $limits;
    return $warning >= 0 && $limit > 0 && $warning < $limit && $escalation >= $limit && $escalation <= self::MAX_MINUTES;
  }

  /**
   * @param array<string,mixed> $limits control => [preventivo, límite, escalamiento]
   * @param array<string,mixed> $schedule
   */
  public static function save(Settings $settings, array $limits, array $schedule, int $userId): void
  {
    $stored = $settings->get(self::SETTING, []);
    $stored = is_array($stored) ? $stored : [];
    $clean = [];
    foreach (self::DEFAULTS as $rule => $default) {
      $values = array_map(static fn(mixed $value): int => is_numeric($value) ? (int) $value : -1, array_values(is_array($limits[$rule] ?? null) ? $limits[$rule] : []));
      if (count($values) !== 3 || !self::validLimits($values)) {
        throw new \InvalidArgumentException('Revisa «' . self::RULES[$rule][0] . '»: el aviso previo va antes del límite y el escalamiento, en el límite o después.');
      }
      $clean[$rule] = $values;
    }
    $hours = BusinessHoursClock::validSchedule($schedule);
    if ($hours === null) {
      throw new \InvalidArgumentException('Revisa el horario laboral: cada franja debe terminar después de empezar y no cruzarse con otra.');
    }
    $settings->set(self::SETTING, ['plazos' => $clean, 'horario' => $hours, 'version' => max(1, (int) ($stored['version'] ?? 1)) + 1] + $stored, $userId);
    $settings->refresh();
  }

  /** «2 h», «45 min», «1 h 30 min». */
  public static function duration(int $minutes): string
  {
    $hours = intdiv($minutes, 60);
    $rest = $minutes % 60;
    return trim(($hours > 0 ? $hours . ' h' : '') . ($rest > 0 || $hours === 0 ? ' ' . $rest . ' min' : ''));
  }
}
