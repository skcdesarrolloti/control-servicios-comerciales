<?php

declare(strict_types=1);

namespace SCM\Commercial\Requirements;

use SCM\Commercial\Calls\CommercialCallsService;
use SCM\Commercial\Calls\CommercialCallsRepository;
use SCM\Commercial\CommercialTaskReasons;
use SCM\Commercial\CommercialTaskTools;
use SCM\Commercial\Medios\MedioResolver;
use SCM\Commercial\Neighborhoods\NeighborhoodSuggester;
use SCM\Commercial\TaskTouch;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;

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
  /** Dejar calificada una búsqueda a la que le falta un dato, con su motivo. */
  public const EXCEPT = 'calificacion_exceptuar';

  public const REQUIRED = 'obligatorio';
  public const PREFERRED = 'deseable';
  public const ANY = 'sin_preferencia';
  public const NOT_APPLICABLE = 'no_aplica';
  public const UNKNOWN = 'por_confirmar';
  public const STATES = [
    self::REQUIRED => 'Obligatorio', self::PREFERRED => 'Lo prefiere', self::ANY => 'Le da igual',
    self::NOT_APPLICABLE => 'No aplica', self::UNKNOWN => 'Por confirmar',
  ];
  /** Lo que es un hecho y no una preferencia (para qué compra, su sector…): se sabe o no se sabe. */
  public const CONFIRMED = 'confirmado';
  public const FACT_STATES = [self::CONFIRMED => 'Lo dijo el cliente', self::UNKNOWN => 'Por confirmar'];
  private const FACTS = ['flexibilidad_presupuesto', 'finalidad_compra', 'sector_economico'];
  /** Estados que llevan un valor; en los demás el dato va vacío (nunca cero). */
  private const WITH_VALUE = [self::REQUIRED, self::PREFERRED, self::CONFIRMED];

  /**
   * Filas que no son un dato de lo que busca: el cambio de arriendo a compra (o al revés), la otra tarea del mismo cliente
   * con la misma necesidad, la excepción y la primera vez que quedó calificada. Reportes las lee aparte (NecesidadesDemanda, Calificacion).
   */
  public const OPERATION = 'operacion';
  public const NEED = 'necesidad';
  public const EXCEPTION_ROW = 'excepcion';
  public const QUALIFIED = 'calificacion';
  private const SPECIAL = [self::QUALIFIED => 'Calificada', self::OPERATION => 'Si arrienda o compra', self::NEED => 'La misma necesidad', self::EXCEPTION_ROW => 'Calificada con excepción'];

  /** Dato => [nombre, tipo, tema (vacío = arriendo y venta), grupo]. */
  public const FIELDS = [
    'tipo_inmueble' => ['Tipo de inmueble', 'opcion', '', 'Qué busca'],
    'destinacion' => ['Destinación', 'opcion', '', 'Qué busca'],
    'finalidad_compra' => ['Para qué compra', 'finalidad', 'venta', 'Qué busca'],
    'sector_economico' => ['Sector económico', 'sector', '', 'Qué busca'],
    'barrios' => ['Barrios que le sirven', 'lista', '', 'Qué busca'],
    'presupuesto' => ['Presupuesto', 'presupuesto', '', 'Cuánto y cuándo'],
    'flexibilidad_presupuesto' => ['¿Puede ampliarlo?', 'flexibilidad', '', 'Cuánto y cuándo'],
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
  public const AREA_KINDS = ['Privada', 'Construida'];
  private const STRATA = ['1', '2', '3', '4', '5', '6'];
  /** Actividad que no está en la lista: se escribe cuál. */
  private const OTHER_SECTOR = 'otra';
  private const MAX_INTEGER = 50;
  private const MAX_AREA = 100000;

  private string $table;
  private bool $ready = false;

  /** @param array{tipos?:list<string>,destinaciones?:list<string>,barrios?:list<string>} $lists Las listas del formulario de llamada. */
  public function __construct(private Database $db, private array $lists = [], private ?Settings $settings = null)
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

  /** @return array<string,string> */
  private static function states(string $field): array
  {
    return in_array($field, self::FACTS, true) ? self::FACT_STATES : self::STATES;
  }

  /** Divisiones de la clasificación oficial de actividades económicas (CIIU, DANE). @return array{secciones:array<string,string>,divisiones:list<array{codigo:string,seccion:string,nombre:string}>} */
  public static function sectors(): array
  {
    static $sectors = null;
    return $sectors ??= json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/resources/ciiu/divisiones.json'), true, 512, JSON_THROW_ON_ERROR);
  }

  /** @return list<string> */
  private function options(string $field): array
  {
    return match ($field) {
      'finalidad_compra' => $this->settings !== null ? CommercialTaskReasons::options($this->settings, 'proposito') : CommercialTaskReasons::DEFAULTS['proposito'],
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
   * @return array<string,mixed>
   */
  public function view(array $task): array
  {
    if (!self::applies($task)) {
      throw new \InvalidArgumentException('La ficha del cliente es de tareas abiertas de arriendo o venta.');
    }
    $rows = $this->rows((int) $task['_ID']);
    $current = self::current($rows);
    $proposed = self::fromTask($task);
    $call = $this->call($task);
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
        'estados' => self::states($key), 'solo' => self::onlyFor($key),
        'estado' => $row !== null ? (string) $row['estado'] : ($proposed[$key]['estado'] ?? self::UNKNOWN), 'valor' => $value,
        'origen' => $row !== null ? 'ficha' : (isset($proposed[$key]) ? 'tarea' : ''),
        'detalle' => $row !== null ? date('d/m/Y', (int) $row['fecha']) . ' · ' . ($names[(string) $row['id_empleado']] ?? 'Funcionario') : (isset($proposed[$key]) ? 'De la tarea: confírmalo con el cliente' : (in_array($key, ['fecha_mudanza', 'plazo_compra'], true) ? self::callText($call) : '')),
      ];
    }
    $history = [];
    $before = [];
    foreach ($rows as $row) {
      $key = (string) $row['campo'];
      $text = self::text($key, (string) $row['estado'], self::decode($row['valor']));
      $history[] = ['fecha' => date('d/m/Y H:i', (int) $row['fecha']), 'quien' => $names[(string) $row['id_empleado']] ?? 'Funcionario',
        'dato' => self::FIELDS[$key][0] ?? self::SPECIAL[$key] ?? $key, 'antes' => $before[$key] ?? '', 'ahora' => $text];
      $before[$key] = $text;
    }
    return [
      'campos' => $fields, 'estados' => self::STATES, 'arriendo' => self::isRent($task),
      'anuncio' => (int) ($task['id_inmueble'] ?? 0) > 0 ? (string) (int) $task['id_inmueble'] : '',
      'historial' => array_slice(array_reverse($history), 0, 40),
      'actualizada' => $rows !== [] ? date('d/m/Y', (int) $rows[count($rows) - 1]['fecha']) : '',
      'sectores' => self::sectors(), 'clases_area' => self::AREA_KINDS,
      'calificacion' => $this->describe(self::qualification($task, $rows, $call, time(), $this->hasNext($task, time()))),
      'necesidad' => $this->need($task),
    ];
  }

  /**
   * En qué tipos y destinaciones se pregunta un dato, para apagarlo en pantalla al cambiarlos (null = en todos).
   * @return array{tipos:?list<string>,no_tipos:list<string>,destinaciones:?list<string>,no_propositos:list<string>}
   */
  private static function onlyFor(string $field): array
  {
    $rules = Qualification::rules();
    $rule = Qualification::version(time())['campos'][$field] ?? [];
    return ['tipos' => $rule['tipos'] ?? null, 'no_tipos' => $rule['no_tipos'] ?? [], 'destinaciones' => empty($rule['comercial']) ? null : $rules['comerciales'],
      'no_propositos' => array_keys(array_filter($rules['finalidades'], static fn(string $code): bool => in_array($code, $rule['sin_finalidad'] ?? [], true)))];
  }

  // ── Calificación ──────────────────────────────

  /**
   * Si la búsqueda está calificada, qué falta y desde cuándo. Cuenta lo que dijo el cliente en la ficha, en la tarea o en la
   * llamada; lo del anuncio por el que preguntó, no.
   * @param array<string,mixed> $task @param list<array<string,mixed>> $rows @param array<string,mixed>|null $call
   * @return array{estado:string,pendientes:list<string>,completa:bool,campos:array<string,array{aplica:?bool,necesario:bool,respondido:bool}>,version:int,desde:int,excepcion:?array{motivo:string,id_empleado:string,fecha:int}}
   */
  public static function qualification(array $task, array $rows, ?array $call, int $now, bool $next = false): array
  {
    $data = self::fromTask($task);
    // Lo que no dice el cliente sino la tarea: si se le puede contactar, quién responde y si hay un próximo paso con fecha.
    $phone = preg_replace('/\D+/', '', (string) ($task['celular_solicitante'] ?? '')) ?: preg_replace('/\D+/', '', (string) ($task['celular_wsp'] ?? ''));
    $facts = ['contacto' => strlen((string) $phone) >= 7 || filter_var(trim((string) ($task['correo_solicitante'] ?? '')), FILTER_VALIDATE_EMAIL) !== false,
      'responsable' => !in_array(trim((string) ($task['id_empleado'] ?? '')), ['', '0'], true), 'proxima_accion' => $next];
    foreach (array_filter($facts) as $key => $yes) $data[$key] = ['estado' => self::CONFIRMED, 'valor' => $yes];
    $version = Qualification::version($now);
    $created = (int) ($task['fecha'] ?? 0);
    if (self::callSaysWhen($call)) $data['fecha_mudanza'] = ['estado' => self::CONFIRMED, 'valor' => 'llamada'];
    $changed = [];
    $exception = null;
    foreach (self::current($rows) as $key => $row) {
      if ($key === self::EXCEPTION_ROW) $exception = (array) self::decode($row['valor']) + ['id_empleado' => (string) $row['id_empleado'], 'fecha' => (int) $row['fecha']];
      if (isset(self::SPECIAL[$key])) continue;
      $data[$key] = ['estado' => (string) $row['estado'], 'valor' => self::decode($row['valor'])];
      $changed[$key] = (int) $row['fecha'];
    }
    $operation = Qualification::operation(CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task)));
    $result = Qualification::evaluate($operation, $data, array_map('strval', (array) ($exception['campos'] ?? [])), $version);
    $since = 0;
    foreach ($result['pendientes'] as $key) {
      $at = $created;
      foreach ($version['campos'][$key]['de'] ?? [$key] as $source) $at = max($at, $changed[$source] ?? 0);
      $since = $since === 0 ? $at : min($since, $at);
    }
    return $result + ['version' => $version['version'], 'desde' => $since > 0 ? max($since, Qualification::since($version)) : 0,
      'excepcion' => $result['estado'] === Qualification::EXCEPTION ? ['motivo' => (string) ($exception['motivo'] ?? ''), 'id_empleado' => (string) ($exception['id_empleado'] ?? ''), 'fecha' => (int) ($exception['fecha'] ?? 0)] : null];
  }

  /** La calificación de una tarea abierta; null si no aplica. @param array<string,mixed> $task @return array<string,mixed>|null */
  public function status(array $task, int $now): ?array
  {
    return self::applies($task) ? $this->describe(self::qualification($task, $this->rows((int) $task['_ID']), $this->call($task), $now, $this->hasNext($task, $now))) : null;
  }

  /** @param array<string,mixed> $task */
  private function hasNext(array $task, int $now): bool
  {
    return NextSteps::of($this->db, [$task], $now) !== [];
  }

  /** Al guardar la ficha: si con eso quedó calificada, deja desde cuándo. @param array<string,mixed> $task */
  public function checkQualified(array $task, int $now): void
  {
    if (!self::applies($task)) return;
    $rows = $this->rows((int) $task['_ID']);
    $this->recordQualified($task, self::qualification($task, $rows, $this->call($task), $now, $this->hasNext($task, $now)), $rows, $now);
  }

  /**
   * La primera vez que quedó calificada, con la versión de la regla y quién respondía por ella. Después no se repite ni se
   * borra: es la base para medir resultados.
   * @param array<string,mixed> $task @param array<string,mixed> $result qualification() @param list<array<string,mixed>> $rows
   */
  public function recordQualified(array $task, array $result, array $rows, int $now): bool
  {
    if ($result['estado'] === Qualification::PENDING || in_array(self::QUALIFIED, array_column($rows, 'campo'), true)) return false;
    $this->add((int) $task['_ID'], self::QUALIFIED, self::CONFIRMED, ['version' => $result['version'], 'estado' => $result['estado']], trim((string) ($task['id_empleado'] ?? '')), $now);
    return true;
  }

  /**
   * Con palabras, para la pantalla.
   * @param array{estado:string,pendientes:list<string>,completa:bool,version:int,desde:int,excepcion:?array{motivo:string,id_empleado:string,fecha:int}} $result
   * @return array<string,mixed>
   */
  private function describe(array $result): array
  {
    $except = $result['excepcion'];
    return ['estado' => $result['estado'], 'nombre' => Qualification::STATES[$result['estado']], 'faltan' => self::labels($result['pendientes']), 'completa' => $result['completa'], 'version' => $result['version'],
      'desde' => $result['desde'] > 0 ? date('d/m/Y', $result['desde']) : '',
      'excepcion' => $except === null ? '' : ($this->names([$except['id_empleado']])[$except['id_empleado']] ?? 'Funcionario') . ', ' . date('d/m/Y', $except['fecha']) . ': ' . $except['motivo']];
  }

  /** @param list<string> $keys @return list<string> */
  public static function labels(array $keys): array
  {
    $fields = Qualification::version(time())['campos'];
    return array_map(static fn(string $key): string => (string) ($fields[$key]['nombre'] ?? $key), $keys);
  }

  /** @param array<string,mixed> $task @return array<string,mixed>|null La llamada que creó la tarea: ahí el cliente dijo si lo necesitaba ya. */
  private function call(array $task): ?array
  {
    $id = (int) ($task['id_llamada'] ?? 0);
    return $id > 0 ? $this->db->getRow('SELECT `_ID`, `fecha`, `cliente_inmediato`, `mes_inmueble` FROM `' . $this->db->table('jet_cct_cct_llamadas') . '` WHERE `_ID` = ? LIMIT 1', [$id]) : null;
  }

  /** «No» siempre lo dijo el cliente; un «Sí» de antes de esa fecha pudo venir puesto por el formulario (igual que en Reportes). @param array<string,mixed>|null $call */
  private static function callSaysWhen(?array $call): bool
  {
    $said = self::key((string) ($call['cliente_inmediato'] ?? ''));
    return $said === 'no' || ($said === 'si' && (int) ($call['fecha'] ?? 0) >= Qualification::since(['desde' => Qualification::rules()['inmediata_confiable_desde']]));
  }

  /** @param array<string,mixed>|null $call */
  private static function callText(?array $call): string
  {
    if (!self::callSaysWhen($call)) return '';
    $month = trim((string) ($call['mes_inmueble'] ?? ''));
    return self::key((string) $call['cliente_inmediato']) === 'si' ? 'En la llamada dijo que lo necesita ya' : 'En la llamada dijo que más adelante' . ($month !== '' ? ': ' . $month : '');
  }

  /**
   * Deja calificada la búsqueda aunque falte algo, con el motivo. Solo cubre lo que falta hoy.
   * @param array<string,mixed> $task @return string Lo que se dejó pasar, para la nota interna.
   */
  public function except(array $task, string $reason, string $employee, int $now): string
  {
    $reason = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($reason))), 0, 300, 'UTF-8');
    if (mb_strlen($reason, 'UTF-8') < 10) throw new \InvalidArgumentException('Escribe por qué se puede calificar aunque falten datos.');
    $status = self::qualification($task, $this->rows((int) $task['_ID']), $this->call($task), $now, $this->hasNext($task, $now));
    if ($status['pendientes'] === []) throw new \InvalidArgumentException('A esta búsqueda ya no le falta nada para calificarla.');
    $this->add((int) $task['_ID'], self::EXCEPTION_ROW, self::CONFIRMED, ['motivo' => $reason, 'campos' => $status['pendientes']], $employee, $now);
    $this->db->update($this->db->table('jet_cct_tickets'), TaskTouch::stamp($now), ['_ID' => (int) $task['_ID']]);
    return implode(', ', self::labels($status['pendientes'])) . '. Motivo: ' . $reason;
  }

  // ── La misma necesidad en arriendo y en compra ──────────────────────────────

  /**
   * Cuando el cliente aceptaría arrendar o comprar, cada operación lleva su tarea y su presupuesto; aquí se dice que son la
   * misma necesidad. Se puede marcar desde cualquiera de las dos.
   * @param array<string,mixed> $task @return array{tarea:int,opciones:list<array{id:int,texto:string}>}
   */
  public function need(array $task): array
  {
    $id = (int) $task['_ID'];
    $line = Qualification::operation(CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task)));
    $linked = $this->linked($id);
    $out = [];
    if ($line !== '') {
      foreach ((new CommercialCallsRepository($this->db))->contactTasks((string) preg_replace('/\D+/', '', (string) ($task['celular_solicitante'] ?? ''))) as $other) {
        $theirs = Qualification::operation(CommercialTaskTools::topicKey((string) ($other['tema_ayuda'] ?? '')));
        if ((int) $other['_ID'] === $id || $theirs === '' || $theirs === $line) continue;
        if ((int) $other['_ID'] !== $linked && (int) ($other['fecha'] ?? 0) < (int) ($task['fecha'] ?? 0) - 365 * 86400) continue;
        $out[] = ['id' => (int) $other['_ID'], 'texto' => '#' . (int) $other['_ID'] . ' · ' . $theirs . ' · ' . (trim((string) ($other['estado_comercial'] ?? '')) ?: 'Sin estado')];
      }
    }
    return ['tarea' => $linked, 'opciones' => $out];
  }

  /** La otra tarea de la misma necesidad (0 = ninguna), se haya marcado en esta o en la otra. */
  public function linked(int $task): int
  {
    $this->ensureTable();
    $last = [];
    foreach ($this->db->getResults("SELECT id_ticket, valor, estado FROM `{$this->table}` WHERE campo = ? AND (id_ticket = ? OR id_ticket IN (SELECT id_ticket FROM `{$this->table}` WHERE campo = ? AND valor = ?)) ORDER BY id", [self::NEED, $task, self::NEED, (string) $task]) as $row) {
      $last[(int) $row['id_ticket']] = (string) $row['estado'] === self::CONFIRMED ? (int) $row['valor'] : 0;
    }
    if (($last[$task] ?? 0) > 0) return $last[$task];
    return (int) (array_search($task, $last, true) ?: 0);
  }

  /** @param array<string,mixed> $task @param int $other 0 = son necesidades diferentes @return string Lo que cambió, para la nota interna. */
  public function relate(array $task, int $other, string $employee, int $now): string
  {
    $id = (int) $task['_ID'];
    $need = $this->need($task);
    if ($need['tarea'] === $other) return '';
    if ($other > 0 && !in_array($other, array_column($need['opciones'], 'id'), true)) throw new \InvalidArgumentException('Esa tarea no es de este cliente o es de la misma operación.');
    if ($other > 0 && ($busy = $this->linked($other)) > 0) throw new \InvalidArgumentException('La tarea #' . $other . ' ya está unida con la #' . $busy . '.');
    // El vínculo anterior se quita de las dos: pudo marcarse desde cualquiera.
    foreach ($need['tarea'] > 0 ? [$id, $need['tarea']] : [] as $each) $this->add($each, self::NEED, self::UNKNOWN, null, $employee, $now);
    if ($other > 0) $this->add($id, self::NEED, self::CONFIRMED, $other, $employee, $now);
    return $other > 0 ? 'Es la misma necesidad que la tarea #' . $other . ' (arrendaría o compraría)' : 'Ya no es la misma necesidad que la tarea #' . $need['tarea'];
  }

  /**
   * El cliente cambió de arrendar a comprar o al revés (Editar datos de la tarea). Deja desde cuándo, para que un corte
   * anterior conserve lo que buscaba entonces. Llamar prepare() antes de abrir la transacción.
   */
  public function operationChanged(int $task, string $before, string $after, string $employee, int $now): void
  {
    $topics = ['arriendo', 'venta', 'arriendo o venta'];
    [$from, $to] = [CommercialTaskTools::topicKey($before), CommercialTaskTools::topicKey($after)];
    if ($from === $to || !in_array($from, $topics, true) || !in_array($to, $topics, true)) return;
    $this->add($task, self::OPERATION, self::CONFIRMED, ['de' => ucfirst($from), 'a' => ucfirst($to)], $employee, $now);
  }

  /** Crea la tabla si falta: en MySQL crearla cierra la transacción abierta. */
  public function prepare(): self
  {
    $this->ensureTable();
    return $this;
  }

  private function add(int $task, string $field, string $state, mixed $value, string $employee, int $now): void
  {
    $this->ensureTable();
    $this->db->insert($this->table, ['id_ticket' => $task, 'campo' => $field, 'estado' => $state, 'id_empleado' => $employee, 'fecha' => $now,
      'valor' => $value === null ? '' : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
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
    $current = self::current($this->rows($id));
    $save = $summary = $columns = [];
    $next = $proposed = self::fromTask($task);
    $operation = Qualification::operation(CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task)));
    $version = Qualification::version($now);
    foreach ($current as $key => $row) $next[$key] = ['estado' => (string) $row['estado'], 'valor' => self::decode($row['valor'])];
    foreach (self::fieldsFor($task) as $key => [$label]) {
      if (!is_array($input[$key] ?? null)) continue;
      $state = is_scalar($input[$key]['estado'] ?? null) ? (string) $input[$key]['estado'] : '';
      if (!isset(self::states($key)[$state])) throw new \InvalidArgumentException($label . (in_array($key, self::FACTS, true) ? ': di si ya lo confirmó el cliente.' : ': elige qué tan importante es para el cliente.'));
      // El tipo, la destinación y para qué compra van antes en la lista: lo que no se pregunta en ese caso no se guarda.
      if ((Qualification::evaluate($operation, $next, [], $version)['campos'][$key]['aplica'] ?? null) === false) continue;
      $row = $current[$key] ?? null;
      $value = in_array($state, self::WITH_VALUE, true) ? $this->value($key, $label, $input[$key]['valor'] ?? null, $row !== null ? self::decode($row['valor']) : null, $task) : null;
      $next[$key] = ['estado' => $state, 'valor' => $value];
      // Pasar a «Por confirmar» lo que traía la tarea sí es un cambio.
      if ($row === null && $state === self::UNKNOWN && !isset($proposed[$key])) continue;
      if ($row !== null && (string) $row['estado'] === $state && self::decode($row['valor']) === $value) continue;
      $save[$key] = [$state, $value];
      $summary[] = $label . ': ' . self::text($key, $state, $value);
      $columns += self::columns($key, $state, $value, $task);
    }
    self::checkCeiling($next);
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

  /**
   * El tope ampliado es el máximo total que el cliente acepta, en las mismas condiciones del presupuesto (moneda, periodo y
   * administración): nunca puede ser menor.
   * @param array<string,array{estado:string,valor:mixed}> $data
   */
  private static function checkCeiling(array $data): void
  {
    $flexible = $data['flexibilidad_presupuesto']['valor'] ?? null;
    if (!is_array($flexible)) return;
    $max = (int) ($data['presupuesto']['valor']['max'] ?? 0);
    if ($max <= 0) throw new \InvalidArgumentException('Primero escribe el presupuesto y después di si el cliente puede ampliarlo.');
    if ($flexible['tope'] !== null && (int) $flexible['tope'] <= $max) throw new \InvalidArgumentException('El tope ampliado es el total que aceptaría pagar: debe ser mayor que el presupuesto máximo.');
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
        $kind = $text($raw['clase'] ?? '');
        if (in_array($kind, self::AREA_KINDS, true)) $range['clase'] = $kind;
        if ($range['min'] !== null && $range['max'] !== null && $range['min'] > $range['max']) throw new \InvalidArgumentException($label . ': el mínimo no puede ser mayor que el máximo.');
        return $range;
      case 'flexibilidad':
        $raw = is_array($raw) ? $raw : [];
        $answer = $text($raw['respuesta'] ?? '');
        if (!in_array($answer, ['Fijo', 'Ampliable'], true)) throw $missing;
        $ceiling = (int) CommercialCallsService::amount($text($raw['tope'] ?? ''));
        if ($answer === 'Ampliable' && $ceiling <= 0) throw new \InvalidArgumentException('Escribe hasta cuánto podría ampliar el presupuesto. Si no lo dijo, déjalo «Por confirmar».');
        return ['respuesta' => $answer, 'tope' => $answer === 'Ampliable' ? $ceiling : null];
      case 'finalidad':
        $raw = is_array($raw) ? $raw : ['valor' => $raw];
        $value = $text($raw['valor'] ?? '');
        if ($value === '') throw $missing;
        if ($value !== $saved && !in_array($value, $this->options($key), true) && $value !== trim((string) ($task['proposito'] ?? ''))) throw new \InvalidArgumentException($label . ': elige una opción de la lista.');
        if (!CommercialTaskReasons::isOther($value)) return $value;
        if ($this->settings === null) throw $missing;
        return CommercialTaskReasons::resolveOther($this->settings, 'proposito', $value, $raw['otro'] ?? '', $this->options($key), Auth::userId());
      case 'sector':
        $raw = is_array($raw) ? $raw : [];
        $code = $text($raw['codigo'] ?? '');
        if ($code === '') throw $missing;
        if ($code === self::OTHER_SECTOR) {
          $detail = mb_substr(CommercialTaskReasons::cleanWritten($raw['detalle'] ?? ''), 0, 80, 'UTF-8');
          if ($detail === '') throw new \InvalidArgumentException($label . ': escribe cuál es la actividad.');
          return ['codigo' => null, 'nombre' => 'Otra', 'detalle' => $detail];
        }
        foreach (self::sectors()['divisiones'] as $sector) if ($sector['codigo'] === $code) return ['codigo' => $code, 'nombre' => $sector['nombre'], 'detalle' => null];
        throw new \InvalidArgumentException($label . ': elige una actividad de la lista.');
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
      // Es la misma pregunta de la llamada («¿Para qué lo quiere?»): no hay dos respuestas.
      $key === 'finalidad_compra' => ['proposito' => $value],
      default => [],
    };
  }

  /**
   * La fila vigente de cada dato. Al pasar de comprar a arrendar (o al revés) el presupuesto se pregunta otra vez: lo que
   * pagaría por comprar no es un canon.
   * @param list<array<string,mixed>> $rows @return array<string,array<string,mixed>>
   */
  private static function current(array $rows): array
  {
    $out = [];
    foreach ($rows as $row) {
      if ((string) $row['campo'] === self::OPERATION) unset($out['presupuesto'], $out['flexibilidad_presupuesto']);
      $out[(string) $row['campo']] = $row;
    }
    return $out;
  }

  /** Lo que la tarea ya dice de lo que busca el cliente. @param array<string,mixed> $task @return array<string,array{estado:string,valor:mixed}> */
  private static function fromTask(array $task): array
  {
    $out = [];
    $value = static fn(string $key): string => trim((string) ($task[$key] ?? ''));
    // Con anuncio, el tipo solo cuenta si el cliente dijo que busca ese mismo (la destinación no se le pregunta).
    $own = (int) $value('id_inmueble') <= 0 ? ['tipo_inmueble', 'destinacion'] : ($value('busca_como_anuncio') === 'Si' ? ['tipo_inmueble'] : []);
    foreach ($own as $key) if ($value($key) !== '') $out[$key] = ['estado' => self::PREFERRED, 'valor' => $value($key)];
    // Sin anuncio, el barrio de la solicitud también lo pidió el cliente.
    $places = CommercialCallsService::neighborhoodList($task['barrios_pedidos'] ?? '') ?: ((int) $value('id_inmueble') <= 0 ? CommercialCallsService::neighborhoodList($task['barrio'] ?? '') : []);
    if ($places !== []) {
      $any = in_array(self::key(CommercialCallsService::ANY_NEIGHBORHOOD), array_map(self::key(...), $places), true);
      $out['barrios'] = $any ? ['estado' => self::ANY, 'valor' => null] : ['estado' => self::PREFERRED, 'valor' => $places];
    }
    $max = (int) CommercialCallsService::amount($value('presupuesto'));
    // Un valor de compra en una tarea de arriendo (o al revés) es de antes de cambiar: no se da por dicho.
    [$low, $high] = Qualification::rules()['rango_presupuesto'][Qualification::operation(CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task)))] ?? [1, PHP_INT_MAX];
    if ($max >= $low && $max <= $high) {
      $min = (int) CommercialCallsService::amount($value('presupuesto_minimo'));
      $out['presupuesto'] = ['estado' => self::PREFERRED, 'valor' => ['min' => $min > 0 ? $min : null, 'max' => $max, 'administracion' => $value('incluye_administracion')]];
    }
    if ($value('proposito') !== '' && str_contains(CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task)), 'venta')) $out['finalidad_compra'] = ['estado' => self::CONFIRMED, 'valor' => $value('proposito')];
    return $out;
  }

  private static function text(string $key, string $state, mixed $value): string
  {
    if ($key === self::QUALIFIED) return is_array($value) ? mb_strtolower(Qualification::STATES[$value['estado']] ?? '', 'UTF-8') : '';
    if ($key === self::NEED) return $value === null ? 'es otra necesidad' : 'tarea #' . (int) $value;
    if ($key === self::OPERATION) return is_array($value) ? $value['de'] . ' → ' . $value['a'] : '';
    if ($key === self::EXCEPTION_ROW) return is_array($value) ? implode(', ', self::labels(array_map('strval', (array) $value['campos']))) . '. ' . $value['motivo'] : '';
    $states = self::states($key);
    if ($value === null) return mb_strtolower($states[$state] ?? $state, 'UTF-8');
    $text = match (self::FIELDS[$key][1] ?? '') {
      'lista' => implode(', ', (array) $value),
      'fecha' => date('d/m/Y', (int) strtotime((string) $value)),
      'rango' => self::range($value, static fn(int $n): string => $n . ' m²') . (isset($value['clase']) ? ', área ' . mb_strtolower($value['clase'], 'UTF-8') : ''),
      'flexibilidad' => $value['tope'] === null ? 'no, es fijo' : 'sí, hasta $ ' . number_format((int) $value['tope'], 0, ',', '.') . ' en total',
      'sector' => $value['codigo'] === null ? (string) $value['detalle'] : $value['codigo'] . ' ' . $value['nombre'],
      'presupuesto' => self::range($value, static fn(int $n): string => '$ ' . number_format($n, 0, ',', '.')) . (['Si' => ', con administración', 'No' => ', sin administración'][$value['administracion'] ?? ''] ?? ''),
      default => (string) $value,
    };
    return $text . ($state === self::CONFIRMED ? '' : ' (' . mb_strtolower($states[$state] ?? $state, 'UTF-8') . ')');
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
