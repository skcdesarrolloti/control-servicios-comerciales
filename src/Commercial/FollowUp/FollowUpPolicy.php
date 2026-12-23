<?php

declare(strict_types=1);

namespace SCM\Commercial\FollowUp;

use SCM\Commercial\Reports\CommercialReasonsReport;
use SCM\Core\Settings;
use SCM\Support\BusinessHoursClock;

/**
 * Plazos del seguimiento de arriendo y de venta (compradores), cada uno con los suyos, en minutos hábiles: aviso preventivo,
 * límite y escalamiento de cada control, y el horario laboral con que se cuentan. Captación, recaptación y avalúo no entran. Se cambian en Configuración › Seguimiento y calidad › Alertas de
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

  /** Negocios con alertas: «Arriendo o venta» cuenta como arriendo. */
  public const LINES = ['arriendo' => 'Arriendo', 'venta' => 'Venta'];

  /** En venta cambian el nombre y lo que hay que hacer de algunos controles: se cotiza una propuesta y se habla de precio. */
  public const SALE_RULES = [
    'cotizacion' => ['Primera propuesta', 'Desde que se crea la tarea hasta la primera propuesta (cotización) enviada', 'Envía la propuesta de inmuebles o registra que no hay oferta compatible y avísale al cliente.'],
    'seguimiento' => ['Seguimiento', 'Desde la primera propuesta hasta el siguiente contacto o avance', 'Pregúntale al cliente si el precio, el barrio y la forma de pago se ajustan y registra su respuesta o el próximo paso.'],
    'estancamiento' => ['Negocio estancado', 'Desde el último avance comprobable de la tarea', 'Define el próximo paso: otra opción de inmueble, una visita, la oferta o el cierre con su motivo.'],
  ];

  /** Minutos hábiles de arriendo: [aviso preventivo (0 = no hay), límite, escalamiento]. */
  public const DEFAULTS = [
    'asignacion' => [0, 5, 5],
    'gestion' => [30, 60, 120],
    'cotizacion' => [60, 120, 240],
    'seguimiento' => [360, 480, 960],
    'estancamiento' => [720, 960, 960],
  ];

  /**
   * Venta (piloto para compradores del documento de alertas): gestión 1 h, propuesta 4 h, seguimiento 16 h y estancamiento
   * 32 h, con su intervención a las 2, 8, 24 y 32 h. Los avisos previos van a la misma proporción que en arriendo.
   */
  public const SALE_DEFAULTS = [
    'asignacion' => [0, 5, 5],
    'gestion' => [30, 60, 120],
    'cotizacion' => [120, 240, 480],
    'seguimiento' => [720, 960, 1440],
    'estancamiento' => [1440, 1920, 1920],
  ];

  private const MAX_MINUTES = 60000;

  /** @var array<string,array<string,array{0:int,1:int,2:int}>> negocio => control => plazos */
  private array $limits;
  private BusinessHoursClock $clock;

  /** @param array<string,mixed> $stored Lo guardado en Configuración. */
  public function __construct(private array $stored = [])
  {
    foreach (self::LINES as $line => $label) {
      $this->limits[$line] = self::defaults($line);
      $key = self::storedKey($line);
      foreach (self::DEFAULTS as $rule => $default) {
        $saved = is_array($stored[$key][$rule] ?? null) ? array_map('intval', array_values($stored[$key][$rule])) : [];
        if (count($saved) === 3 && self::validLimits($saved)) {
          $this->limits[$line][$rule] = [$saved[0], $saved[1], $saved[2]];
        }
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
  public function limits(string $rule, string $line = 'arriendo'): array
  {
    return $this->limits[isset(self::LINES[$line]) ? $line : 'arriendo'][$rule];
  }

  /** @return array<string,array{0:int,1:int,2:int}> */
  private static function defaults(string $line): array
  {
    return $line === 'venta' ? self::SALE_DEFAULTS : self::DEFAULTS;
  }

  /** Dónde se guardan los plazos de cada negocio: los de arriendo siguen en «plazos», como antes. */
  private static function storedKey(string $line): string
  {
    return $line === 'arriendo' ? 'plazos' : 'plazos_' . $line;
  }

  /** Negocio de la tarea por su tema: venta o arriendo (también «Arriendo o venta»). */
  public static function lineOf(string $topic): string
  {
    return CommercialReasonsReport::group($topic) === 'venta' ? 'venta' : 'arriendo';
  }

  /** @return array{0:string,1:string,2:string} [título, qué se mide, qué hacer] del control en ese negocio. */
  public static function rule(string $rule, string $line = 'arriendo'): array
  {
    return ($line === 'venta' ? self::SALE_RULES[$rule] ?? null : null) ?? self::RULES[$rule];
  }

  public function clock(): BusinessHoursClock
  {
    return $this->clock;
  }

  /**
   * Para Configuración: los controles de cada negocio con sus plazos.
   * @return array{rules:list<array{key:string,title:string,help:string,limits:array{0:int,1:int,2:int}}>,lineas:list<array{key:string,title:string,rules:list<array{key:string,title:string,help:string,limits:array{0:int,1:int,2:int}}>}>,horario:array<string,mixed>}
   */
  public function view(): array
  {
    $lines = [];
    foreach (self::LINES as $line => $label) {
      $rules = [];
      foreach (array_keys(self::RULES) as $key) {
        [$title, $help] = self::rule($key, $line);
        $rules[] = ['key' => $key, 'title' => $title, 'help' => $help, 'limits' => $this->limits[$line][$key]];
      }
      $lines[] = ['key' => $line, 'title' => $label, 'rules' => $rules];
    }
    return ['rules' => $lines[0]['rules'], 'lineas' => $lines, 'horario' => $this->clock->schedule(), 'captacion_horas' => (int) ($this->stored['captacion_horas'] ?? 0) ?: \SCM\Commercial\Captation\CaptationReview::DEFAULT_HOURS];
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
   * @param array<string,mixed> $limits control => [preventivo, límite, escalamiento] de arriendo
   * @param array<string,mixed> $schedule
   * @param array<string,mixed>|null $saleLimits Los de venta; null deja los que había.
   * @param int|null $captationHours Horas hábiles para resolver una captación por revisar (CaptationReview); null deja las que había.
   */
  public static function save(Settings $settings, array $limits, array $schedule, int $userId, ?array $saleLimits = null, ?int $captationHours = null): void
  {
    $stored = $settings->get(self::SETTING, []);
    $stored = is_array($stored) ? $stored : [];
    $clean = [];
    foreach (['arriendo' => $limits, 'venta' => $saleLimits] as $line => $input) {
      if ($input === null) continue;
      foreach (self::DEFAULTS as $rule => $default) {
        $values = array_map(static fn(mixed $value): int => is_numeric($value) ? (int) $value : -1, array_values(is_array($input[$rule] ?? null) ? $input[$rule] : []));
        if (count($values) !== 3 || !self::validLimits($values)) {
          throw new \InvalidArgumentException('Revisa «' . self::rule($rule, $line)[0] . '» de ' . mb_strtolower(self::LINES[$line]) . ': el aviso previo va antes del límite y el escalamiento, en el límite o después.');
        }
        $clean[self::storedKey($line)][$rule] = $values;
      }
    }
    if ($captationHours !== null) {
      if ($captationHours < 1 || $captationHours > 240) {
        throw new \InvalidArgumentException('Las horas para resolver una captación por revisar van de 1 a 240.');
      }
      $clean['captacion_horas'] = $captationHours;
    }
    $hours = BusinessHoursClock::validSchedule($schedule);
    if ($hours === null) {
      throw new \InvalidArgumentException('Revisa el horario laboral: cada franja debe terminar después de empezar y no cruzarse con otra.');
    }
    $settings->set(self::SETTING, $clean + ['horario' => $hours, 'version' => max(1, (int) ($stored['version'] ?? 1)) + 1] + $stored, $userId);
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
