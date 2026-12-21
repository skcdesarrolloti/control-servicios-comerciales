<?php

declare(strict_types=1);

namespace SCM\Commercial\FollowUp;

use SCM\Core\Database;

/**
 * Alertas de seguimiento guardadas: una por tarea, control y ciclo (clave única), con el nivel más alto que alcanzó. Repetir
 * la revisión, recibir dos veces el mismo dato o trasladar la tarea no crea otra ni la reinicia.
 */
final class FollowUpIncidents
{
  public const OPEN = 'abierta';
  public const RESOLVED = 'resuelta';
  public const FALSE_ALARM = 'falsa_alarma';

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db)
  {
    $this->table = $db->table('scm_followup_incidents');
  }

  /**
   * Pone al día las alertas de una tarea con lo que dice el motor y devuelve las que subieron de nivel (las que hay que
   * avisar), con el nivel que tenían antes.
   * @param array<string,array<string,mixed>> $controls
   * @return list<array{regla:string,nivel:int,antes:int,inicio:int,limite:int,linea:string}>
   */
  public function sync(int $task, string $employee, array $controls, int $now, int $version): array
  {
    $this->ensureTable();
    $existing = [];
    foreach ($this->db->getResults("SELECT * FROM `{$this->table}` WHERE `id_tarea` = ?", [$task]) as $row) {
      $existing[$row['regla'] . '|' . $row['ciclo']] = $row;
    }
    $raised = [];
    foreach ($controls as $control) {
      $key = $control['regla'] . '|' . $control['ciclo'];
      $row = $existing[$key] ?? null;
      unset($existing[$key]);
      $before = (int) ($row['nivel'] ?? 0);
      if ($control['estado'] === 'activo' && $control['nivel'] > $before && ($row === null || $row['estado'] === self::OPEN)) {
        $data = ['nivel' => $control['nivel'], 'id_empleado' => $employee, 'limite' => $control['limite'], 'actualizada_en' => $now];
        if ($row === null) {
          $this->db->insert($this->table, $data + ['id_tarea' => $task, 'regla' => $control['regla'], 'ciclo' => $control['ciclo'], 'estado' => self::OPEN,
            'inicio' => $control['inicio'], 'abierta_en' => $now, 'politica' => $version]);
        } else {
          $this->db->update($this->table, $data, ['id' => (int) $row['id']]);
        }
        $raised[] = ['regla' => (string) $control['regla'], 'nivel' => (int) $control['nivel'], 'antes' => $before, 'inicio' => (int) $control['inicio'], 'limite' => (int) $control['limite'], 'linea' => (string) ($control['linea'] ?? 'arriendo')];
      } elseif ($row !== null && $row['estado'] === self::OPEN) {
        if ($control['cumplido_en'] > 0) {
          // Una acción tardía resuelve la alerta y conserva cuándo se hizo de verdad.
          $this->resolve((int) $row['id'], (int) $control['cumplido_en'], (string) $control['evidencia'], $now);
        } elseif ((string) $row['id_empleado'] !== $employee) {
          // Trasladada: la alerta sigue con el nuevo responsable, sin reiniciar el plazo.
          $this->db->update($this->table, ['id_empleado' => $employee, 'actualizada_en' => $now], ['id' => (int) $row['id']]);
        }
      }
    }
    // Un ciclo que ya no está (hubo un avance nuevo, la tarea ya tiene responsable) queda resuelto.
    foreach ($existing as $row) {
      if ($row['estado'] === self::OPEN) $this->resolve((int) $row['id'], $now, '', $now);
    }
    return $raised;
  }

  /**
   * Cierra las alertas de las tareas que ya no están abiertas. Con $only, solo revisa las de esa persona: las de los demás no
   * se miraron en esta corrida y no se sabe si siguen abiertas.
   * @param list<int> $openTasks
   */
  public function closeMissing(array $openTasks, int $now, string $only = ''): int
  {
    $this->ensureTable();
    $open = array_flip($openTasks);
    $closed = 0;
    foreach ($this->db->getResults("SELECT `id`, `id_tarea`, `id_empleado` FROM `{$this->table}` WHERE `estado` = ?", [self::OPEN]) as $row) {
      if (FollowUpTrial::includes((string) $row['id_empleado'], $only) && !isset($open[(int) $row['id_tarea']])) {
        $this->resolve((int) $row['id'], $now, 'cierre', $now);
        $closed++;
      }
    }
    return $closed;
  }

  public const PER_PAGE = 50;

  /**
   * Filtros del listado: nivel ('' todas, 1, 2, 3 o 'anteriores'), control, consultor/a y búsqueda.
   * @param array<string,mixed> $input
   * @return array{nivel:string,control:string,empleado:string,q:string}
   */
  public static function filters(array $input): array
  {
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? mb_substr(trim((string) $input[$key]), 0, 80) : '';
    return [
      'nivel' => in_array($text('sg_nivel'), ['1', '2', '3', 'anteriores'], true) ? $text('sg_nivel') : '',
      'control' => isset(FollowUpPolicy::RULES[$text('sg_control')]) ? $text('sg_control') : '',
      'empleado' => $text('sg_empleado'),
      'q' => $text('sg_q'),
    ];
  }

  /**
   * Alertas abiertas. Los atrasos que venían de antes de activar las alertas van aparte ('anteriores').
   * @param array<string,mixed> $input
   * @param string|null $employee id_empleado de quien solo ve lo suyo (vacío: no se sabe quién es y no ve nada); null, todo el equipo
   * @return array{rows:list<array<string,mixed>>,total:int,counts:array<int|string,int>,employees:array<int|string,string>,filters:array{nivel:string,control:string,empleado:string,q:string},page:int,pages:int}
   */
  public function listing(array $input, ?string $employee, int $since): array
  {
    $this->ensureTable();
    $filters = self::filters($input);
    $empty = ['rows' => [], 'total' => 0, 'counts' => [], 'employees' => [], 'filters' => $filters, 'page' => 1, 'pages' => 1];
    if ($employee === '') {
      return $empty;
    }
    $from = "`{$this->table}` i INNER JOIN `" . $this->db->table('jet_cct_tickets') . '` t ON t.`_ID` = i.`id_tarea`';
    $scope = 'i.`estado` = ?';
    $args = [self::OPEN];
    if ($employee !== null) {
      $scope .= ' AND i.`id_empleado` = ?';
      $args[] = $employee;
    }
    $employees = [];
    foreach ($employee === null ? $this->db->getResults("SELECT DISTINCT i.`id_empleado`, t.`nombre_empleado` FROM {$from} WHERE {$scope} ORDER BY t.`nombre_empleado` ASC", $args) : [] as $row) {
      if (trim((string) $row['id_empleado']) !== '') $employees[(string) $row['id_empleado']] = (string) $row['nombre_empleado'];
    }
    if ($filters['control'] !== '') {
      $scope .= ' AND i.`regla` = ?';
      $args[] = $filters['control'];
    }
    if ($employee === null && $filters['empleado'] !== '') {
      $scope .= ' AND i.`id_empleado` = ?';
      $args[] = $filters['empleado'];
    }
    if ($filters['q'] !== '') {
      $number = ltrim($filters['q'], '#');
      $scope .= ctype_digit($number) ? ' AND i.`id_tarea` = ?' : ' AND t.`solicitante` LIKE ?';
      $args[] = ctype_digit($number) ? (int) $number : '%' . $this->db->escapeLike($filters['q']) . '%';
    }
    $counts = ['' => 0, '1' => 0, '2' => 0, '3' => 0, 'anteriores' => 0];
    foreach ($this->db->getResults("SELECT i.`nivel`, CASE WHEN i.`inicio` < ? THEN 1 ELSE 0 END AS `anterior`, COUNT(*) AS `n` FROM {$from} WHERE {$scope} GROUP BY i.`nivel`, `anterior`", array_merge([$since], $args)) as $row) {
      if ((int) $row['anterior'] === 1) {
        $counts['anteriores'] += (int) $row['n'];
      } else {
        $counts[(string) (int) $row['nivel']] += (int) $row['n'];
        $counts[''] += (int) $row['n'];
      }
    }
    $scope .= $filters['nivel'] === 'anteriores' ? ' AND i.`inicio` < ?' : ' AND i.`inicio` >= ?';
    $args[] = $since;
    if (in_array($filters['nivel'], ['1', '2', '3'], true)) {
      $scope .= ' AND i.`nivel` = ?';
      $args[] = (int) $filters['nivel'];
    }
    $total = $counts[$filters['nivel']];
    $pages = max(1, (int) ceil($total / self::PER_PAGE));
    $page = min($pages, max(1, (int) ($input['sg_page'] ?? 1)));
    $rows = $this->db->getResults("SELECT i.*, t.`solicitante`, t.`estado_comercial`, t.`nombre_empleado`, t.`tema_ayuda` FROM {$from} WHERE {$scope} ORDER BY i.`nivel` DESC, i.`limite` ASC, i.`id` ASC LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $args);
    return ['rows' => $rows, 'total' => $total, 'counts' => $counts, 'employees' => $employees, 'filters' => $filters, 'page' => $page, 'pages' => $pages];
  }

  /** Responsable de una alerta (vacío si nadie la tiene); null si no existe. */
  public function owner(int $id): ?string
  {
    $this->ensureTable();
    $row = $this->db->getRow("SELECT `id_empleado` FROM `{$this->table}` WHERE `id` = ? LIMIT 1", [$id]);
    return $row === null ? null : trim((string) $row['id_empleado']);
  }

  /**
   * Decisión de supervisión sobre una alerta: revisada (sigue abierta hasta que se atienda) o falsa alarma (se quita y ese
   * mismo ciclo no vuelve a avisar). Nadie decide sobre sus propias tareas.
   * @return array{id_tarea:int,regla:string}
   */
  public function decide(int $id, string $decision, string $note, string $reviewer, int $now): array
  {
    $this->ensureTable();
    if (!in_array($decision, ['revisada', self::FALSE_ALARM], true)) {
      throw new \InvalidArgumentException('Elige si ya la revisaste o si es una falsa alarma.');
    }
    $note = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($note))), 0, 500);
    if (mb_strlen($note) < 5) {
      throw new \InvalidArgumentException('Escribe qué acordaron o qué pasó.');
    }
    $row = $this->db->getRow("SELECT * FROM `{$this->table}` WHERE `id` = ? LIMIT 1", [$id]);
    if ($row === null || $row['estado'] !== self::OPEN) {
      throw new \InvalidArgumentException('Esta alerta ya no está pendiente. Actualiza la página.');
    }
    if ($reviewer === '' || $reviewer === (string) $row['id_empleado']) {
      throw new \InvalidArgumentException('La revisión la hace otra persona, no el responsable de la tarea.');
    }
    $data = ['decision' => $decision, 'decision_nota' => $note, 'decision_por' => $reviewer, 'decision_en' => $now, 'actualizada_en' => $now];
    $this->db->update($this->table, $decision === self::FALSE_ALARM ? $data + ['estado' => self::FALSE_ALARM, 'resuelta_en' => $now] : $data, ['id' => $id]);
    return ['id_tarea' => (int) $row['id_tarea'], 'regla' => (string) $row['regla']];
  }

  private function resolve(int $id, int $at, string $evidence, int $now): void
  {
    $this->db->update($this->table, ['estado' => self::RESOLVED, 'resuelta_en' => $at, 'evidencia' => mb_substr($evidence, 0, 40), 'actualizada_en' => $now], ['id' => $id]);
  }

  private function ensureTable(): void
  {
    if ($this->ready) {
      return;
    }
    // En las pruebas (SQLite) la tabla la crea la base de prueba.
    if ($this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
      $this->db->pdo()->exec(
        "CREATE TABLE IF NOT EXISTS `{$this->table}` (
          `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          `id_tarea` BIGINT UNSIGNED NOT NULL,
          `regla` VARCHAR(20) NOT NULL,
          `ciclo` VARCHAR(40) NOT NULL,
          `id_empleado` VARCHAR(40) NOT NULL DEFAULT '',
          `nivel` TINYINT UNSIGNED NOT NULL,
          `estado` VARCHAR(20) NOT NULL,
          `inicio` BIGINT NOT NULL,
          `limite` BIGINT NOT NULL DEFAULT 0,
          `abierta_en` BIGINT NOT NULL,
          `actualizada_en` BIGINT NOT NULL,
          `resuelta_en` BIGINT NOT NULL DEFAULT 0,
          `evidencia` VARCHAR(40) NOT NULL DEFAULT '',
          `politica` INT UNSIGNED NOT NULL DEFAULT 1,
          `decision` VARCHAR(30) NOT NULL DEFAULT '',
          `decision_nota` VARCHAR(600) NOT NULL DEFAULT '',
          `decision_por` VARCHAR(40) NOT NULL DEFAULT '',
          `decision_en` BIGINT NOT NULL DEFAULT 0,
          PRIMARY KEY (`id`),
          UNIQUE KEY `tarea_regla_ciclo` (`id_tarea`, `regla`, `ciclo`),
          KEY `estado_nivel` (`estado`, `nivel`),
          KEY `empleado_estado` (`id_empleado`, `estado`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
      );
    }
    $this->ready = true;
  }
}
