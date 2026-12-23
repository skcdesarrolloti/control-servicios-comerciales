<?php

declare(strict_types=1);

namespace SCM\Commercial\FollowUp;

use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\ColombiaBusinessCalendar;

/**
 * Una revisión completa: lee las tareas de arriendo y de venta abiertas, calcula sus controles, pone al día las alertas y avisa lo que
 * subió de nivel. Fuera del horario laboral no hace nada: lo que venció al cierre se revisa y se avisa en la siguiente
 * apertura. La corre bin/follow-up-worker.php cada 5 minutos (con un bloqueo para que no corran dos a la vez).
 *
 * Entran todas las tareas de arriendo y de venta abiertas, cada negocio con sus plazos, pero solo se avisa lo que empezó a contar desde la primera corrida
 * (FollowUpPolicy::start): los atrasos anteriores quedan guardados para verlos, sin una avalancha de avisos.
 */
final class FollowUpRunner
{
  /** A quién aplica (FollowUpTrial::scope). */
  private string $only;

  /** @param string|null $only null lo toma de Configuración. */
  public function __construct(
    private Database $db,
    private Settings $settings,
    private ?CommercialCallsNotifier $notifier = null,
    private ?TaskEventReader $reader = null,
    ?string $only = null
  ) {
    $this->only = $only ?? FollowUpTrial::scope($settings);
  }

  /** @return array{abierto:bool,tareas:int,avisos:int,cerradas:int} */
  public function run(int $now): array
  {
    if (!FollowUpPolicy::from($this->settings)->clock()->isOpen($now)) {
      return ['abierto' => false, 'tareas' => 0, 'avisos' => 0, 'cerradas' => 0];
    }
    if ($this->only === ModuleActivation::OFF) {
      return ['abierto' => true, 'tareas' => 0, 'avisos' => 0, 'cerradas' => 0];
    }
    $policy = FollowUpPolicy::start($this->settings, $now, $this->only);
    [$tasks, $controls] = $this->evaluate($policy, 0, $now);
    $incidents = new FollowUpIncidents($this->db);
    $notifier = $this->notifier ?? new CommercialCallsNotifier($this->db, $this->settings);
    $supervisors = FollowUpTrial::supervisors($this->db, $this->only);
    $sent = 0;
    foreach ($tasks as $id => $task) {
      $employee = TaskEventReader::state($task)['empleado'];
      $raised = array_filter($incidents->sync($id, $employee, $controls[$id], $now, $policy->version()), static fn(array $item): bool => $item['inicio'] >= $policy->since());
      foreach (self::notices(array_values($raised), $employee !== '', $policy, $now) as $to => $notice) {
        try {
          if ($to === 'responsable') {
            $notifier->followUpAlert($id, $task, $notice);
          } else {
            $notifier->followUpEscalated($id, $task, $notice, $supervisors);
          }
          $sent++;
        } catch (\Throwable $exception) {
          error_log('[seguimiento:aviso] Tarea #' . $id . ': ' . $exception->getMessage());
        }
      }
    }
    return ['abierto' => true, 'tareas' => count($tasks), 'avisos' => $sent, 'cerradas' => $incidents->closeMissing(array_keys($tasks), $now, $this->only)];
  }

  /**
   * Las alertas que habría ahora con las tareas creadas desde $since, sin guardar ni enviar nada.
   * @return list<array{tarea:int,responsable:string,nivel:int,motivo:string,avisa:string}>
   */
  public function simulate(int $since, int $now): array
  {
    $policy = FollowUpPolicy::from($this->settings);
    [$tasks, $controls] = $this->evaluate($policy, $since, $now);
    $out = [];
    foreach ($tasks as $id => $task) {
      foreach ($controls[$id] as $control) {
        if ($control['estado'] !== 'activo' || $control['nivel'] === 0) continue;
        $out[] = ['tarea' => $id, 'responsable' => trim((string) $task['nombre_empleado']) ?: 'Sin asignar', 'nivel' => (int) $control['nivel'],
          'motivo' => self::reason($control, $policy, $now), 'avisa' => $control['nivel'] === 3 ? 'Supervisión' : 'Responsable'];
      }
    }
    return $out;
  }

  /**
   * Prueba de los avisos: envía de verdad los dos (el del consultor/a y el de supervisión) a una sola persona, con los datos
   * de una tarea real. No guarda alertas ni le escribe a nadie más.
   * @return string Nombre de quien los recibe.
   */
  public function sendTest(int $task, string $employee, int $now): string
  {
    $row = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$task]);
    $person = $this->db->getRow('SELECT `id_empleado`, `nombre`, `correo`, `celular` FROM `' . $this->db->table('jet_cct_funcionarios') . "` WHERE `id_empleado` = ? AND `activo` = 'Si' LIMIT 1", [$employee]);
    if ($row === null || $person === null) {
      throw new \InvalidArgumentException($row === null ? 'No existe la tarea ' . $task . '.' : 'No hay un funcionario activo con id_empleado ' . $employee . '.');
    }
    $policy = FollowUpPolicy::from($this->settings);
    // Con la hora real en que se creó la tarea (campo fecha), contando solo horario laboral.
    $start = max(1, (int) $row['fecha']);
    $line = FollowUpPolicy::lineOf((string) ($row['tema_ayuda'] ?? ''));
    $limit = $policy->clock()->addMinutes($start, $policy->limits('gestion', $line)[1]);
    $notice = ['nivel' => 2, 'motivo' => 'PRUEBA. ' . self::reason(['regla' => 'gestion', 'inicio' => $start, 'linea' => $line], $policy, $now), 'limite' => self::moment($limit, $now), 'accion' => FollowUpPolicy::rule('gestion', $line)[2], 'clave' => 'prueba.' . $now];
    $notifier = $this->notifier ?? new CommercialCallsNotifier($this->db, $this->settings);
    $mine = ['id_empleado' => (string) $person['id_empleado'], 'nombre_empleado' => (string) $person['nombre'], 'correo_empleado' => (string) $person['correo'], 'celular_empleado' => (string) $person['celular']];
    $notifier->followUpAlert($task, $mine + $row, $notice);
    $notifier->followUpEscalated($task, $row, ['nivel' => 3] + $notice, [['id' => (string) $person['id_empleado'], 'nombre' => (string) $person['nombre'], 'correo' => (string) $person['correo'], 'celular' => (string) $person['celular'], 'copia' => true, 'por_correo' => true, 'por_whatsapp' => true]]);
    return (string) $person['nombre'];
  }

  /** @return array{0:array<int,array<string,mixed>>,1:array<int,array<string,array<string,mixed>>>} */
  private function evaluate(FollowUpPolicy $policy, int $since, int $now): array
  {
    $reader = $this->reader ?? new TaskEventReader($this->db);
    // Durante la prueba, solo las tareas a cargo de esa persona (FollowUpTrial).
    $tasks = array_filter($reader->openTasks($since), fn(array $task): bool => FollowUpTrial::includes((string) $task['id_empleado'], $this->only));
    $events = $reader->events($tasks);
    $engine = new FollowUpEngine($policy);
    $controls = [];
    foreach ($tasks as $id => $task) {
      $controls[$id] = $engine->evaluate(TaskEventReader::state($task), $events[$id], $now);
    }
    return [$tasks, $controls];
  }

  /**
   * Un solo aviso por persona aunque coincidan varios controles. Al responsable, el previo y el del límite; al escalar, a
   * supervisión, y también al responsable si no había recibido el del límite.
   * @param list<array{regla:string,nivel:int,antes:int,inicio:int,limite:int,linea?:string}> $raised
   * @return array<string,array{nivel:int,motivo:string,limite:string,accion:string,clave:string}>
   */
  private static function notices(array $raised, bool $assigned, FollowUpPolicy $policy, int $now): array
  {
    $groups = [
      'responsable' => $assigned ? array_filter($raised, static fn(array $item): bool => $item['nivel'] < 3 || $item['antes'] < 2) : [],
      'supervision' => array_filter($raised, static fn(array $item): bool => $item['nivel'] === 3),
    ];
    $out = [];
    foreach (array_filter($groups) as $to => $items) {
      usort($items, static fn(array $a, array $b): int => [$b['nivel'], $a['limite']] <=> [$a['nivel'], $b['limite']]);
      $out[$to] = [
        'nivel' => $items[0]['nivel'],
        'motivo' => implode('; ', array_map(static fn(array $item): string => self::reason($item, $policy, $now), $items)),
        'limite' => self::moment($items[0]['limite'], $now),
        'accion' => FollowUpPolicy::rule($items[0]['regla'], $items[0]['linea'] ?? 'arriendo')[2],
        'clave' => implode('-', array_map(static fn(array $item): string => $item['regla'] . $item['nivel'] . '.' . $item['inicio'], $items)),
      ];
    }
    return $out;
  }

  /**
   * «Primera cotización: lleva 2 h 10 min y el límite es 2 h de horario laboral». Con «linea» (o el tema de la tarea), los
   * plazos y el nombre de ese negocio.
   * @param array<string,mixed> $control
   */
  public static function reason(array $control, FollowUpPolicy $policy, int $now): string
  {
    $line = (string) ($control['linea'] ?? FollowUpPolicy::lineOf((string) ($control['tema_ayuda'] ?? '')));
    return FollowUpPolicy::rule((string) $control['regla'], $line)[0] . ': lleva ' . FollowUpPolicy::duration($policy->clock()->elapsedMinutes((int) $control['inicio'], $now))
      . ' y el límite es ' . FollowUpPolicy::duration($policy->limits((string) $control['regla'], $line)[1]) . ' de horario laboral';
  }

  /** «hoy a las 4:00 p. m.» o «22/12/2026 a las 8:30 a. m.» */
  public static function moment(int $at, int $now): string
  {
    $zone = new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE);
    $date = (new \DateTimeImmutable('@' . $at))->setTimezone($zone);
    $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d') === $date->format('Y-m-d');
    return ($today ? 'hoy' : $date->format('d/m/Y')) . ' a las ' . $date->format('g:i') . ($date->format('a') === 'am' ? ' a. m.' : ' p. m.');
  }
}
