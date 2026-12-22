<?php

declare(strict_types=1);

namespace SCM\Commercial\Requirements;

use SCM\Commercial\Calls\CommercialCallsService;
use SCM\Commercial\CommercialTaskTools;
use SCM\Commercial\Medios\MedioResolver;
use SCM\Commercial\Neighborhoods\NeighborhoodSuggester;
use SCM\Commercial\TaskTouch;
use SCM\Core\Database;

/**
 * Ficha del cliente: qué busca quien quiere arrendar o comprar, dato por dato, y qué tan firme es cada uno. Se llena desde
 * la tarea cuando el cliente lo confirma; nunca se copia del anuncio por el que preguntó.
 *
 * Cada cambio es una fila nueva de wp_scm_client_requirements (nunca se edita ni se borra una): la vigente es la última de
 * cada dato y las anteriores son el historial. Reportes la lee de ahí (DemandaArriendo), también a un corte anterior.
 */
final class ClientRequirements
{
  public const ACTION = 'ficha_cliente';

  public const REQUIRED = 'obligatorio';
  public const PREFERRED = 'deseable';
  public const ANY = 'sin_preferencia';
  public const NOT_APPLICABLE = 'no_aplica';
  public const UNKNOWN = 'por_confirmar';
  public const STATES = [
    self::REQUIRED => 'Obligatorio', self::PREFERRED => 'Lo prefiere', self::ANY => 'Le da igual',
    self::NOT_APPLICABLE => 'No aplica', self::UNKNOWN => 'Por confirmar',
  ];
  /** Estados que llevan un valor; en los demás el dato va vacío (nunca cero). */
  private const WITH_VALUE = [self::REQUIRED, self::PREFERRED];

  /** Dato => [nombre, tipo, tema (vacío = arriendo y venta), grupo]. */
  public const FIELDS = [
    'tipo_inmueble' => ['Tipo de inmueble', 'opcion', '', 'Qué busca'],
    'destinacion' => ['Destinación', 'opcion', '', 'Qué busca'],
    'barrios' => ['Barrios que le sirven', 'lista', '', 'Qué busca'],
    'presupuesto' => ['Presupuesto', 'presupuesto', '', 'Cuánto y cuándo'],
    'fecha_mudanza' => ['Fecha en que se muda', 'fecha', 'arriendo', 'Cuánto y cuándo'],
    'plazo_compra' => ['Cuándo piensa comprar', 'opcion', 'venta', 'Cuánto y cuándo'],
    'forma_pago' => ['Cómo paga', 'opcion', 'venta', 'Cuánto y cuándo'],
    'financiacion_preaprobada' => ['Crédito preaprobado', 'opcion', 'venta', 'Cuánto y cuándo'],
    'habitaciones' => ['Habitaciones (mínimo)', 'entero', '', 'Cómo lo quiere'],
    'banos' => ['Baños (mínimo)', 'entero', '', 'Cómo lo quiere'],
    'parqueaderos' => ['Parqueaderos (mínimo)', 'entero', '', 'Cómo lo quiere'],
    'area' => ['Área en m²', 'rango', '', 'Cómo lo quiere'],
    'estratos' => ['Estratos', 'lista', '', 'Cómo lo quiere'],
    'amoblado' => ['Amoblado', 'opcion', '', 'Cómo lo quiere'],
    'caracteristicas' => ['Características', 'lista', '', 'Cómo lo quiere'],
  ];

  private const YES_NO = ['Si', 'No'];
  /** Plazo de compra => días desde hoy (Reportes lo devuelve como urgencia_dias). Copia en DemandaArriendo::PLAZOS_COMPRA. */
  public const PURCHASE_TERMS = ['Lo antes posible' => 0, 'En un mes' => 30, 'En tres meses' => 90, 'En seis meses' => 180, 'En un año o más' => 365];
  public const PAYMENT = ['Recursos propios', 'Crédito hipotecario', 'Leasing habitacional', 'Subsidio', 'Permuta', 'Varias formas'];
  public const FEATURES = ['Ascensor', 'Balcón', 'Terraza', 'Patio', 'Piscina', 'Gimnasio', 'Zonas sociales', 'Vigilancia', 'Depósito', 'Aire acondicionado', 'Cocina integral', 'Vista al mar', 'Acepta mascotas'];
  private const STRATA = ['1', '2', '3', '4', '5', '6'];
  private const MAX_INTEGER = 50;
  private const MAX_AREA = 100000;

  private string $table;
  private bool $ready = false;

  /** @param array{tipos?:list<string>,destinaciones?:list<string>,barrios?:list<string>} $lists Las listas del formulario de llamada. */
  public function __construct(private Database $db, private array $lists = [])
  {
    $this->table = $db->table('scm_client_requirements');
  }

  /** Las tareas abiertas de arriendo o venta, las mismas donde se sugieren barrios. @param array<string,mixed> $task */
  public static function applies(array $task): bool
  {
    return NeighborhoodSuggester::applies($task);
  }

  /** @param array<string,mixed> $task @return array<string,array{0:string,1:string,2:string,3:string}> */
  private static function fieldsFor(array $task): array
  {
    $topic = CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task));
    return array_filter(self::FIELDS, static fn(array $field): bool => $field[2] === '' || str_contains($topic, $field[2]));
  }

  /** @return list<string> */
  private function options(string $field): array
  {
    return match ($field) {
      'tipo_inmueble' => $this->lists['tipos'] ?? [],
      'destinacion' => $this->lists['destinaciones'] ?? [],
      'barrios' => array_values(array_filter($this->lists['barrios'] ?? [], static fn(string $name): bool => self::key($name) !== self::key(CommercialCallsService::ANY_NEIGHBORHOOD))),
      'plazo_compra' => array_keys(self::PURCHASE_TERMS),
      'forma_pago' => self::PAYMENT,
      'financiacion_preaprobada', 'amoblado' => self::YES_NO,
      'estratos' => self::STRATA,
      'caracteristicas' => self::FEATURES,
      default => [],
    };
  }

  /**
   * La ficha para mostrarla: cada dato con su valor, su estado y de dónde sale. Lo que la tarea ya decía (barrios,
   * presupuesto, y tipo y destinación si no vino por un anuncio) aparece propuesto, pero no es de la ficha hasta guardarla.
   * @param array<string,mixed> $task
   * @return array{campos:list<array<string,mixed>>,estados:array<string,string>,arriendo:bool,anuncio:string,historial:list<array<string,string>>,actualizada:string}
   */
  public function view(array $task): array
  {
    if (!self::applies($task)) {
      throw new \InvalidArgumentException('La ficha del cliente es de tareas abiertas de arriendo o venta.');
    }
    $rows = $this->rows((int) $task['_ID']);
    $current = [];
    foreach ($rows as $row) $current[(string) $row['campo']] = $row;
    $proposed = self::fromTask($task);
    $names = $this->names(array_column($rows, 'id_empleado'));
    $fields = [];
    foreach (self::fieldsFor($task) as $key => [$label, $type, , $group]) {
      $row = $current[$key] ?? null;
      $value = $row !== null ? self::decode($row['valor']) : ($proposed[$key]['valor'] ?? null);
      $options = $this->options($key);
      // Un valor guardado que ya no está en la lista se conserva mientras no se cambie.
      foreach (is_array($value) && array_is_list($value) ? $value : (is_string($value) && $options !== [] ? [$value] : []) as $saved) {
        if (!in_array($saved, $options, true)) $options[] = (string) $saved;
      }
      $fields[] = [
        'clave' => $key, 'nombre' => $label, 'tipo' => $type, 'grupo' => $group, 'opciones' => $options,
        'estado' => $row !== null ? (string) $row['estado'] : ($proposed[$key]['estado'] ?? self::UNKNOWN), 'valor' => $value,
        'origen' => $row !== null ? 'ficha' : (isset($proposed[$key]) ? 'tarea' : ''),
        'detalle' => $row !== null ? date('d/m/Y', (int) $row['fecha']) . ' · ' . ($names[(string) $row['id_empleado']] ?? 'Funcionario') : (isset($proposed[$key]) ? 'De la tarea: confírmalo con el cliente' : ''),
      ];
    }
    $history = [];
    $before = [];
    foreach ($rows as $row) {
      $key = (string) $row['campo'];
      $text = self::text($key, (string) $row['estado'], self::decode($row['valor']));
      $history[] = ['fecha' => date('d/m/Y H:i', (int) $row['fecha']), 'quien' => $names[(string) $row['id_empleado']] ?? 'Funcionario',
        'dato' => self::FIELDS[$key][0] ?? $key, 'antes' => $before[$key] ?? '', 'ahora' => $text];
      $before[$key] = $text;
    }
    return [
      'campos' => $fields, 'estados' => self::STATES, 'arriendo' => self::isRent($task),
      'anuncio' => (int) ($task['id_inmueble'] ?? 0) > 0 ? (string) (int) $task['id_inmueble'] : '',
      'historial' => array_slice(array_reverse($history), 0, 40),
      'actualizada' => $rows !== [] ? date('d/m/Y', (int) $rows[count($rows) - 1]['fecha']) : '',
    ];
  }

  /**
   * Guarda lo que cambió. Los barrios y el presupuesto pasan también a la tarea, que es de donde los toman Sugerir barrios y
   * las cotizaciones; el tipo y la destinación, solo si la tarea no vino por un anuncio (ahí son los del inmueble consultado).
   * @param array<string,mixed> $task @param array<string,mixed> $input clave => [estado, valor]
   * @return list<string> Lo que cambió, en palabras; vacío si no hubo cambios.
   */
  public function save(array $task, array $input, string $employee, int $now): array
  {
    if (!self::applies($task)) {
      throw new \InvalidArgumentException('La ficha del cliente es de tareas abiertas de arriendo o venta.');
    }
    $id = (int) $task['_ID'];
    $current = [];
    foreach ($this->rows($id) as $row) $current[(string) $row['campo']] = $row;
    $save = $summary = $columns = [];
    foreach (self::fieldsFor($task) as $key => [$label]) {
      if (!is_array($input[$key] ?? null)) continue;
      $state = is_scalar($input[$key]['estado'] ?? null) ? (string) $input[$key]['estado'] : '';
      if (!isset(self::STATES[$state])) throw new \InvalidArgumentException($label . ': elige qué tan importante es para el cliente.');
      $row = $current[$key] ?? null;
      $value = in_array($state, self::WITH_VALUE, true) ? $this->value($key, $label, $input[$key]['valor'] ?? null, $row !== null ? self::decode($row['valor']) : null, $task) : null;
      if ($row === null && $state === self::UNKNOWN) continue;
      if ($row !== null && (string) $row['estado'] === $state && self::decode($row['valor']) === $value) continue;
      $save[$key] = [$state, $value];
      $summary[] = $label . ': ' . self::text($key, $state, $value);
      $columns += self::columns($key, $state, $value, $task);
    }
    if ($save === []) return [];
    $columns = array_intersect_key($columns, $task);
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      foreach ($save as $key => [$state, $value]) {
        $this->db->insert($this->table, ['id_ticket' => $id, 'campo' => $key, 'estado' => $state, 'id_empleado' => $employee, 'fecha' => $now,
          'valor' => $value === null ? '' : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
      }
      $this->db->update($this->db->table('jet_cct_tickets'), $columns + TaskTouch::stamp($now), ['_ID' => $id]);
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
    return $summary;
  }

  /** El valor revisado de un dato. @param array<string,mixed> $task */
  private function value(string $key, string $label, mixed $raw, mixed $saved, array $task): mixed
  {
    $text = static fn(mixed $value): string => is_scalar($value) ? trim(strip_tags((string) $value)) : '';
    $missing = new \InvalidArgumentException($label . ': escribe el dato o marca «Por confirmar».');
    switch (self::FIELDS[$key][1]) {
      case 'opcion':
        $value = $text($raw);
        if ($value === '') throw $missing;
        if ($value !== $saved && !in_array($value, $this->options($key), true)) throw new \InvalidArgumentException($label . ': elige una opción de la lista.');
        return $value;
      case 'lista':
        $options = [];
        foreach ([...$this->options($key), ...(is_array($saved) ? $saved : [])] as $name) $options += [self::key((string) $name) => (string) $name];
        $chosen = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
          $item = $text($item);
          if ($item === '') continue;
          if (!isset($options[self::key($item)])) throw new \InvalidArgumentException($label . ': «' . mb_substr($item, 0, 60) . '» no está en la lista.');
          $chosen[self::key($item)] = $options[self::key($item)];
        }
        if ($chosen === []) throw $missing;
        if ($key === 'barrios' && count($chosen) > CommercialCallsService::MAX_NEIGHBORHOODS) throw new \InvalidArgumentException('Elige máximo ' . CommercialCallsService::MAX_NEIGHBORHOODS . ' barrios; si le sirve cualquiera, marca «Le da igual».');
        if ($key === 'estratos') ksort($chosen);
        return array_values($chosen);
      case 'entero':
        $value = $text($raw);
        if ($value === '') throw $missing;
        if (!ctype_digit($value) || (int) $value > self::MAX_INTEGER) throw new \InvalidArgumentException($label . ': escribe un número de 0 a ' . self::MAX_INTEGER . '.');
        return (int) $value;
      case 'fecha':
        $value = $text($raw);
        if ($value === '') throw $missing;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) throw new \InvalidArgumentException($label . ': escribe una fecha válida.');
        return $value;
      case 'rango':
        $raw = is_array($raw) ? $raw : [];
        $range = [];
        foreach (['min', 'max'] as $end) {
          $number = $text($raw[$end] ?? '');
          if ($number !== '' && (!ctype_digit($number) || (int) $number < 1 || (int) $number > self::MAX_AREA)) throw new \InvalidArgumentException($label . ': escribe metros cuadrados sin decimales.');
          $range[$end] = $number === '' ? null : (int) $number;
        }
        if ($range['min'] === null && $range['max'] === null) throw $missing;
        if ($range['min'] !== null && $range['max'] !== null && $range['min'] > $range['max']) throw new \InvalidArgumentException($label . ': el mínimo no puede ser mayor que el máximo.');
        return $range;
      default:
        $raw = is_array($raw) ? $raw : [];
        $money = static function (string $end) use ($raw, $text): ?int { $n = (int) CommercialCallsService::amount($text($raw[$end] ?? '')); return $n > 0 ? $n : null; };
        [$min, $max] = [$money('min'), $money('max')];
        if ($max === null) throw new \InvalidArgumentException('Presupuesto: escribe el valor máximo o marca «Por confirmar».');
        if ($min !== null && $min > $max) throw new \InvalidArgumentException('Presupuesto: el mínimo no puede ser mayor que el máximo.');
        $fee = $text($raw['administracion'] ?? '');
        if (self::isRent($task) && !in_array($fee, CommercialCallsService::ADMIN_FEE, true)) throw new \InvalidArgumentException('Presupuesto: indica si incluye la administración.');
        return ['min' => $min, 'max' => $max, 'administracion' => self::isRent($task) ? $fee : ''];
    }
  }

  /** Columnas de la tarea que toman el dato. @param array<string,mixed> $task @return array<string,string> */
  private static function columns(string $key, string $state, mixed $value, array $task): array
  {
    $own = (int) ($task['id_inmueble'] ?? 0) <= 0;
    return match (true) {
      $key === 'barrios' && $state === self::ANY => ['barrios_pedidos' => CommercialCallsService::ANY_NEIGHBORHOOD],
      $value === null => [],
      $key === 'barrios' => ['barrios_pedidos' => implode(', ', $value)],
      $key === 'presupuesto' => ['presupuesto' => (string) $value['max'], 'presupuesto_minimo' => (string) ($value['min'] ?? ''), 'incluye_administracion' => $value['administracion']],
      in_array($key, ['tipo_inmueble', 'destinacion'], true) && $own => [$key => $value],
      default => [],
    };
  }

  /** Lo que la tarea ya dice de lo que busca el cliente. @param array<string,mixed> $task @return array<string,array{estado:string,valor:mixed}> */
  private static function fromTask(array $task): array
  {
    $out = [];
    $value = static fn(string $key): string => trim((string) ($task[$key] ?? ''));
    if ((int) $value('id_inmueble') <= 0) {
      foreach (['tipo_inmueble', 'destinacion'] as $key) if ($value($key) !== '') $out[$key] = ['estado' => self::PREFERRED, 'valor' => $value($key)];
    }
    $places = CommercialCallsService::neighborhoodList($task['barrios_pedidos'] ?? '');
    if ($places !== []) {
      $any = in_array(self::key(CommercialCallsService::ANY_NEIGHBORHOOD), array_map(self::key(...), $places), true);
      $out['barrios'] = $any ? ['estado' => self::ANY, 'valor' => null] : ['estado' => self::PREFERRED, 'valor' => $places];
    }
    $max = (int) CommercialCallsService::amount($value('presupuesto'));
    if ($max > 0) {
      $min = (int) CommercialCallsService::amount($value('presupuesto_minimo'));
      $out['presupuesto'] = ['estado' => self::PREFERRED, 'valor' => ['min' => $min > 0 ? $min : null, 'max' => $max, 'administracion' => $value('incluye_administracion')]];
    }
    return $out;
  }

  private static function text(string $key, string $state, mixed $value): string
  {
    if ($value === null) return mb_strtolower(self::STATES[$state] ?? $state, 'UTF-8');
    $text = match (self::FIELDS[$key][1] ?? '') {
      'lista' => implode(', ', (array) $value),
      'fecha' => date('d/m/Y', (int) strtotime((string) $value)),
      'rango' => self::range($value, static fn(int $n): string => $n . ' m²'),
      'presupuesto' => self::range($value, static fn(int $n): string => '$ ' . number_format($n, 0, ',', '.')) . (['Si' => ', con administración', 'No' => ', sin administración'][$value['administracion'] ?? ''] ?? ''),
      default => (string) $value,
    };
    return $text . ' (' . mb_strtolower(self::STATES[$state] ?? $state, 'UTF-8') . ')';
  }

  /** @param array{min:?int,max:?int} $range @param callable(int):string $show */
  private static function range(array $range, callable $show): string
  {
    if (($range['min'] ?? null) === null) return 'hasta ' . $show((int) $range['max']);
    if (($range['max'] ?? null) === null) return 'desde ' . $show((int) $range['min']);
    return 'entre ' . $show((int) $range['min']) . ' y ' . $show((int) $range['max']);
  }

  /** @param array<string,mixed> $task */
  private static function isRent(array $task): bool
  {
    return str_contains(CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task)), 'arriendo');
  }

  private static function key(string $value): string
  {
    return MedioResolver::key($value);
  }

  private static function decode(mixed $value): mixed
  {
    return is_string($value) && $value !== '' ? json_decode($value, true) : null;
  }

  /** @return list<array<string,mixed>> Todas las filas de la tarea, de la más antigua a la más nueva. */
  private function rows(int $ticket): array
  {
    $this->ensureTable();
    return $this->db->getResults("SELECT id, campo, estado, valor, id_empleado, fecha FROM `{$this->table}` WHERE id_ticket = ? ORDER BY id ASC", [$ticket]);
  }

  /** @param array<int,mixed> $ids @return array<string,string> */
  private function names(array $ids): array
  {
    $ids = array_values(array_unique(array_filter(array_map(static fn($id): string => trim((string) $id), $ids), static fn(string $id): bool => $id !== '')));
    if ($ids === []) return [];
    $out = [];
    foreach ($this->db->getResults('SELECT id_empleado, nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE id_empleado IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $row) {
      $out[trim((string) $row['id_empleado'])] = trim((string) $row['nombre']);
    }
    return $out;
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id {$key}, id_ticket BIGINT NOT NULL, campo VARCHAR(40) NOT NULL, estado VARCHAR(20) NOT NULL, valor TEXT NOT NULL,"
      . " id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL" . ($mysql ? ', KEY scm_client_requirements_task (id_ticket, campo, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
  }
}
