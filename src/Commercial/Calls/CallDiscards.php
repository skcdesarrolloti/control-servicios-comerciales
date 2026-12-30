<?php

declare(strict_types=1);

namespace SCM\Commercial\Calls;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\Contact\ContactRestrictions;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\ColombiaBusinessCalendar;

/**
 * Por qué una llamada de arriendo o venta no lleva tarea (wp_scm_call_discards).
 *
 * «No merece tarea» solo es un descarte cuando tiene una causa que cierra (C01 a C08), su soporte y, si hace falta, la aprobación
 * de otra persona. Los obstáculos (A y V) explican qué impidió atenderla y la dejan abierta. Lo que falta nunca hace perder la
 * llamada: queda pendiente y dice qué falta. Con tarea, el resultado va en la tarea. Las de antes, sin fila aquí, son históricas:
 * no se les pone causa.
 *
 * Cada cambio es una fila nueva con todo el estado y vale la última. Las causas (resources/llamadas/descartes.json) y las columnas
 * tienen copia en Reportes (backend/descartes_catalogo.json, DescartesLlamadas.php): un cambio va en los dos.
 */
final class CallDiscards
{
  public const TABLE = 'scm_call_discards';
  public const APPROVE = 'descarte_aprobar';
  public const PENDING = 'pendiente';
  public const VALID = 'validado';
  /** Volvió a merecer tarea. */
  public const REOPENED = 'reabierto';
  public const CHANNELS = ['llamada' => 'Llamada', 'whatsapp' => 'WhatsApp', 'email' => 'Correo', 'oficina' => 'En persona'];
  public const INVALID = ['numero_inexistente' => 'El número no existe', 'correo_rebotado' => 'El correo rebotó', 'destinatario_equivocado' => 'Contestó otra persona'];
  public const FOREIGN = ['prueba' => 'Prueba nuestra', 'robot' => 'Robot', 'publicidad' => 'Publicidad ajena'];
  public const WITHDRAWAL = ['propia' => 'Lo resolvió por su cuenta', 'tercero' => 'Lo resolvió con otra inmobiliaria o un tercero', 'desistio' => 'Desistió de buscar'];
  public const REACH = ['publicidad' => 'Solo la publicidad', 'todo' => 'Ningún mensaje ni llamada'];
  public const ATTEMPTS = 3;
  private const MIN_TEXT = 15;
  /** Lo que se guarda del formulario en `datos`, por causa. */
  private const DETAILS = ['C01' => ['original'], 'C02' => ['invalido', 'sin_canal'], 'C03' => ['ajeno', 'evento'], 'C04' => ['area_destino', 'recepcion'], 'C05' => ['retiro', 'cuando', 'canal'], 'C06' => ['alcance', 'cuando', 'canal'], 'C07' => ['intentos']];

  /** @var array<string,mixed>|null */
  private static ?array $catalog = null;
  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db)
  {
    $this->table = $db->table(self::TABLE);
  }

  /** Si a esta persona ya se le pide la causa. */
  public static function enabled(Settings $settings, string $employee): bool
  {
    return ModuleActivation::includes($employee, ModuleActivation::scope($settings, ModuleActivation::DISCARDS));
  }

  /** @return array{version:string,origenes:array<string,string>,causas:array<string,array<string,mixed>>} */
  public static function catalog(): array
  {
    return self::$catalog ??= json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/resources/llamadas/descartes.json'), true, 16, JSON_THROW_ON_ERROR);
  }

  /** Las causas que aplican a esa operación: las comunes y sus obstáculos. @return array<string,array<string,mixed>> */
  public static function causes(string $topic): array
  {
    return array_filter(self::catalog()['causas'], static fn(array $cause): bool => !isset($cause['operacion']) || str_contains(mb_strtolower($topic), mb_strtolower((string) $cause['operacion'])));
  }

  public static function applies(string $topic): bool
  {
    return isset(CommercialCallsService::CLIENT_TOPICS[trim($topic)]);
  }

  /** Crea las tablas. Se llama antes de abrir la transacción: en MySQL, crear una tabla la cerraría. */
  public function prepare(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id " . ($mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT')
      . ", id_llamada BIGINT NOT NULL, evento VARCHAR(20) NOT NULL, version VARCHAR(10) NOT NULL DEFAULT '', estado VARCHAR(15) NOT NULL, anterior VARCHAR(15) NOT NULL DEFAULT '', espera VARCHAR(15) NOT NULL DEFAULT '', falta VARCHAR(400) NOT NULL DEFAULT '',"
      . " causa VARCHAR(5) NOT NULL DEFAULT '', secundarias VARCHAR(80) NOT NULL DEFAULT '', visita VARCHAR(5) NOT NULL DEFAULT '', datos TEXT NOT NULL, soporte VARCHAR(600) NOT NULL DEFAULT '', origen VARCHAR(20) NOT NULL DEFAULT '', origen_confirmado VARCHAR(5) NOT NULL DEFAULT '',"
      . " area VARCHAR(40) NOT NULL DEFAULT '', responsable VARCHAR(40) NOT NULL DEFAULT '', accion VARCHAR(200) NOT NULL DEFAULT '', vence BIGINT NOT NULL DEFAULT 0, resuelta BIGINT NOT NULL DEFAULT 0, resolucion VARCHAR(400) NOT NULL DEFAULT '',"
      . " decide VARCHAR(40) NOT NULL DEFAULT '', decidido BIGINT NOT NULL DEFAULT 0, aprueba VARCHAR(40) NOT NULL DEFAULT '', aprobado BIGINT NOT NULL DEFAULT 0, razon VARCHAR(400) NOT NULL DEFAULT '', id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL"
      . ($mysql ? ', KEY llamada (id_llamada, id), KEY estado (estado)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    (new ContactRestrictions($this->db))->prepare();
    $this->ready = true;
  }

  /**
   * Guarda por qué no lleva tarea. Si falta algo no se rechaza: queda pendiente y dice qué falta.
   * @param array<string,mixed> $call La llamada como queda guardada, con su _ID.
   * @param array<string,mixed> $input descarte_*
   * @return array{estado:string,falta:string,tarea:int} tarea: la original ya tiene una abierta y esta llamada va con ella.
   */
  public function save(array $call, array $input, string $employee, int $now): array
  {
    $id = (int) $call['_ID'];
    $last = $this->last([$id])[$id] ?? null;
    if ($last !== null && $last['estado'] === self::VALID) throw new \InvalidArgumentException('Este descarte ya está validado. Para cambiarlo, primero reábrelo.');
    $row = $this->evaluate($call, $input, $employee, $now);
    if ($row['tarea'] > 0) return ['estado' => 'con_tarea', 'falta' => '', 'tarea' => $row['tarea']];
    unset($row['tarea']);
    // Corregir la causa no borra que la acción de la misma causa ya se resolvió ni le da más plazo.
    if ($last !== null && $last['causa'] === $row['causa'] && $last['estado'] === self::PENDING && (int) $last['vence'] > 0) {
      foreach (['vence', 'resuelta', 'resolucion'] as $key) $row[$key] = $last[$key];
    }
    if ($last !== null && $last['estado'] === self::PENDING && !array_filter($row, static fn($value, string $key): bool => !in_array($key, ['decidido', 'decide'], true) && (string) $value !== (string) $last[$key], ARRAY_FILTER_USE_BOTH)) {
      return ['estado' => (string) $last['estado'], 'falta' => (string) $last['falta'], 'tarea' => 0];
    }
    if ($row['causa'] === 'C06') $this->block($id, $row, $employee, $now);
    $this->add($id, ['evento' => 'decision', 'anterior' => (string) ($last['estado'] ?? '')] + $row, $employee, $now);
    return ['estado' => $row['estado'], 'falta' => $row['falta'], 'tarea' => 0];
  }

  /** La llamada pasa a merecer tarea: se conserva lo que se había dicho. */
  public function reopen(int $callId, string $reason, string $employee, int $now): void
  {
    $last = $this->last([$callId])[$callId] ?? null;
    if ($last === null || $last['estado'] === self::REOPENED) return;
    $this->add($callId, ['evento' => 'reapertura', 'estado' => self::REOPENED, 'anterior' => $last['estado'], 'espera' => '', 'falta' => '', 'razon' => $reason, 'aprueba' => '', 'aprobado' => 0] + $last, $employee, $now);
  }

  /**
   * Aprobar, devolver o marcar la corrección como hecha.
   * @param array<string,mixed> $call
   */
  public function act(array $call, string $operation, string $reason, string $employee, CommercialAccessPolicy $policy, int $now): string
  {
    $id = (int) $call['_ID'];
    $last = $this->last([$id])[$id] ?? throw new \InvalidArgumentException('Esta llamada no tiene un descarte registrado.');
    $reason = mb_substr(trim(strip_tags($reason)), 0, 400, 'UTF-8');
    if ($operation === 'resolver') {
      if ((int) $last['vence'] === 0 || (int) $last['resuelta'] > 0) throw new \InvalidArgumentException('No hay una corrección pendiente.');
      if (!self::explains($reason)) throw new \InvalidArgumentException('Escribe qué se hizo.');
      $this->add($id, ['evento' => 'correccion', 'anterior' => $last['estado'], 'resuelta' => $now, 'resolucion' => $reason, 'razon' => ''] + $last, $employee, $now);
      return 'Corrección marcada como hecha.';
    }
    if (!in_array($operation, ['aprobar', 'devolver'], true)) throw new \InvalidArgumentException('Acción no válida.');
    if (!$policy->canAct(self::APPROVE)) throw new \RuntimeException('No tienes permiso para aprobar descartes.');
    if ($last['estado'] !== self::PENDING || $last['espera'] !== 'aprobacion') throw new \InvalidArgumentException('Este descarte no está esperando aprobación.');
    if (in_array($employee, [trim((string) $last['decide']), trim((string) ($call['id_empleado'] ?? ''))], true)) throw new \InvalidArgumentException('Lo tiene que revisar otra persona: tú lo registraste o la llamada es tuya.');
    if (!self::explains($reason)) throw new \InvalidArgumentException($operation === 'aprobar' ? 'Escribe qué revisaste.' : 'Escribe qué falta.');
    if ($operation === 'devolver') {
      $this->add($id, ['evento' => 'devolucion', 'anterior' => $last['estado'], 'espera' => 'datos', 'falta' => $reason, 'razon' => $reason] + $last, $employee, $now);
      return 'Devuelto. La solicitud sigue pendiente.';
    }
    $done = (int) $last['resuelta'] === 0 && !empty(self::catalog()['causas'][$last['causa']]['aprueba']) ? ['resuelta' => $now, 'resolucion' => 'Revisado y aprobado.'] : [];
    $this->add($id, ['evento' => 'aprobacion', 'estado' => self::VALID, 'anterior' => $last['estado'], 'espera' => '', 'falta' => '', 'aprueba' => $employee, 'aprobado' => $now, 'razon' => $reason] + $done + $last, $employee, $now);
    return 'Descarte aprobado.';
  }

  /** Lo último de cada llamada; vacío si la tabla aún no existe. @param list<int> $ids @return array<int,array<string,mixed>> */
  public function last(array $ids): array
  {
    $out = [];
    foreach ($this->rows($ids) as $row) $out[(int) $row['id_llamada']] = $row;
    return $out;
  }

  /** @return list<array<string,mixed>> Del más nuevo al más viejo. */
  public function history(int $callId): array
  {
    return array_reverse($this->rows([$callId]));
  }

  /**
   * Cómo está una llamada marcada «No merece tarea», o null si no aplica.
   * @param array<string,mixed> $call @param array<string,mixed>|null $row last()
   * @return array{estado:string,texto:string,detalle:string,alerta:bool}|null
   */
  public static function describe(array $call, ?array $row, int $now): ?array
  {
    if (!self::applies((string) ($call['tema_ayuda'] ?? '')) || trim((string) ($call['merece_ticket'] ?? '')) !== 'No' || (int) ($call['id_ticket'] ?? 0) > 0) return null;
    if ($row === null || $row['estado'] === self::REOPENED) return ['estado' => 'historico', 'texto' => 'Sin causa registrada', 'detalle' => '', 'alerta' => false];
    $cause = $row['causa'] !== '' ? $row['causa'] . ' · ' . (self::catalog()['causas'][$row['causa']]['nombre'] ?? '') : 'Sin causa';
    if ($row['estado'] === self::VALID) return ['estado' => self::VALID, 'texto' => 'Descarte validado', 'detalle' => $cause, 'alerta' => false];
    $late = (int) $row['vence'] > 0 && (int) $row['resuelta'] === 0 && (int) $row['vence'] < $now;
    return ['estado' => self::PENDING, 'texto' => ['aprobacion' => 'Por aprobar', 'gestion' => 'Sigue abierta'][$row['espera']] ?? 'Descarte pendiente', 'detalle' => $cause . ($late ? ' · vencida' : ''), 'alerta' => $late || $row['visita'] === 'Si'];
  }

  /**
   * Condición para filtrar el listado, sobre `_ID`.
   * @return array{0:string,1:list<string|int>}
   */
  public function filter(string $what, int $now): array
  {
    $this->prepare();
    $last = "SELECT d.id_llamada FROM `{$this->table}` d WHERE d.id = (SELECT MAX(x.id) FROM `{$this->table}` x WHERE x.id_llamada = d.id_llamada) AND ";
    $base = "`merece_ticket` = 'No' AND `tema_ayuda` IN ('Arriendo', 'Venta', 'Arriendo o venta') AND NOT (" . CommercialCallsRepository::HAS_TASK . ') AND `_ID` ';
    return match ($what) {
      'pendientes' => [$base . 'IN (' . $last . "d.estado = 'pendiente')", []],
      'aprobar' => [$base . 'IN (' . $last . "d.estado = 'pendiente' AND d.espera = 'aprobacion')", []],
      'visitas' => [$base . 'IN (' . $last . "d.estado = 'pendiente' AND d.visita = 'Si')", []],
      'validados' => [$base . 'IN (' . $last . "d.estado = 'validado')", []],
      'historicos' => [$base . 'NOT IN (' . $last . "d.estado IN ('pendiente', 'validado'))", []],
      // Una corrección vencida sigue vencida aunque la solicitud ya tenga tarea.
      'vencidos' => ['`_ID` IN (' . $last . 'd.vence > 0 AND d.resuelta = 0 AND d.vence < ?)', [$now]],
      default => ['1 = 1', []],
    };
  }

  /** Vence al final del día: hoy, o a los días hábiles de la causa. */
  public static function due(int $days, int $now): int
  {
    $date = new \DateTimeImmutable('@' . $now);
    // Lo que entra un domingo o festivo cuenta desde el siguiente día hábil.
    if ($days === 0 && !ColombiaBusinessCalendar::isBusinessDay($now)) $days = 1;
    $date = ($days > 0 ? ColombiaBusinessCalendar::addBusinessDays($now, $days) : null) ?? $date;
    return $date->setTimezone(new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE))->setTime(23, 59, 59)->getTimestamp();
  }

  /** @param array<string,mixed> $call @param array<string,mixed> $input @return array<string,mixed> */
  private function evaluate(array $call, array $input, string $employee, int $now): array
  {
    $text = static fn(string $key, int $max = 600): string => is_scalar($input['descarte_' . $key] ?? null) ? mb_substr(trim(strip_tags((string) $input['descarte_' . $key])), 0, $max, 'UTF-8') : '';
    $catalog = self::catalog();
    $allowed = self::causes((string) ($call['tema_ayuda'] ?? ''));
    $code = $text('causa', 5);
    if ($code !== '' && !isset($allowed[$code])) throw new \InvalidArgumentException('Ese motivo no es de esta operación.');
    $sent = is_array($input['descarte_secundarias'] ?? null) ? $input['descarte_secundarias'] : [];
    $others = array_values(array_unique(array_filter($sent, static fn($value): bool => is_string($value) && isset($allowed[$value]) && $value !== $code)));
    $visit = $text('visita', 5);
    $cause = $allowed[$code] ?? null;
    $support = $text('soporte');
    $data = [];
    foreach (self::DETAILS[$code] ?? [] as $key) $data[$key] = $key === 'intentos' ? self::attempts($input, $now) : $text($key, 120);

    $missing = [];
    $task = 0;
    if ($cause === null) $missing[] = 'el motivo';
    if (!in_array($visit, ['Si', 'No'], true)) $missing[] = 'si pidió una visita';
    if ($cause !== null && !self::explains($support)) $missing[] = 'el soporte: escribe qué pasó, con datos concretos';
    if ($code === 'C01') [$problem, $task] = $this->duplicate($call, (int) preg_replace('/\D+/', '', $data['original']));
    else $problem = $cause === null ? '' : $this->incomplete($call, $code, $data, $now);
    if ($problem !== '') $missing[] = $problem;

    $closes = !empty($cause['cierra']);
    // Rechazar la publicidad no es dejar de buscar.
    if ($code === 'C06' && ($data['alcance'] ?? '') === 'publicidad') $closes = false;
    // Con visita pedida solo cierra Coordinación; si pidió que no lo contacten, no se espera a nadie.
    $approval = $closes && (!empty($cause['aprueba']) || ($visit === 'Si' && $code !== 'C06'));
    $wait = $missing !== [] ? 'datos' : (!$closes ? 'gestion' : ($approval ? 'aprobacion' : ''));
    $owner = trim((string) ($call['id_empleado'] ?? ''));
    $own = ($cause['area'] ?? '') === 'consultor';
    $origin = $text('origen', 20);
    $plan = $cause ?? ['area' => 'consultor', 'accion' => 'Completar el motivo y el soporte.', 'dias' => 0];
    if ($cause === null) $own = true;
    return [
      'tarea' => $missing === [] ? $task : 0,
      'version' => $catalog['version'], 'estado' => $wait === '' ? self::VALID : self::PENDING, 'espera' => $wait, 'falta' => $missing === [] ? '' : mb_substr('Falta ' . implode('; ', $missing) . '.', 0, 400, 'UTF-8'),
      'causa' => $code, 'secundarias' => implode(',', $others), 'visita' => $visit, 'datos' => (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'soporte' => $support,
      'origen' => isset($catalog['origenes'][$origin]) ? $origin : 'sin_determinar', 'origen_confirmado' => $text('origen_confirmado', 5) === 'Si' ? 'Si' : 'No',
      'area' => $own ? 'Consultor/a' : (string) $plan['area'], 'responsable' => $own ? $owner : '', 'accion' => (string) $plan['accion'], 'vence' => self::due((int) $plan['dias'], $now), 'resuelta' => 0, 'resolucion' => '',
      'decide' => $employee, 'decidido' => $now, 'aprueba' => '', 'aprobado' => 0, 'razon' => '',
    ];
  }

  /**
   * C01: la original existe, es de la misma persona y pide lo mismo. Si ya tiene tarea abierta, esta llamada va con ella.
   * @param array<string,mixed> $call
   * @return array{0:string,1:int}
   */
  private function duplicate(array $call, int $original): array
  {
    if ($original <= 0) return ['el número de la llamada original', 0];
    $row = $original === (int) $call['_ID'] ? null : $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_cct_llamadas') . '` WHERE `_ID` = ?', [$original]);
    if ($row === null) return ['una llamada original que exista y no sea esta misma', 0];
    if ((int) $row['_ID'] > (int) $call['_ID']) return ['la primera llamada: la #' . $original . ' se registró después de esta', 0];
    $value = static fn(array $from, string $key): string => mb_strtolower(trim((string) ($from[$key] ?? '')), 'UTF-8');
    $phone = static fn(array $from): string => substr(CommercialCallsRepository::digits((string) ($from['celular'] ?? '')), -10);
    $same = ($phone($call) !== '' && $phone($call) === $phone($row)) || ($value($call, 'email') !== '' && $value($call, 'email') === $value($row, 'email'));
    if (!$same) return ['comprobar que es la misma persona: el celular y el correo de la #' . $original . ' son otros', 0];
    $sameProperty = (int) $value($call, 'id_inmueble') > 0 && $value($call, 'id_inmueble') === $value($row, 'id_inmueble');
    $sameSearch = $value($call, 'tipo_inmueble') === $value($row, 'tipo_inmueble') && $value($call, 'barrio') === $value($row, 'barrio');
    if ($value($call, 'tema_ayuda') !== $value($row, 'tema_ayuda') || (!$sameProperty && !$sameSearch)) return ['otra causa: la #' . $original . ' pide algo distinto, así que no es un duplicado', 0];
    $task = (int) ($row['id_ticket'] ?? 0);
    $found = $task > 0 ? (new CommercialCallsRepository($this->db))->task($task) : null;
    return ['', $found !== null && !CommercialStatusCatalog::isClosed((string) ($found['estado_comercial'] ?? ''), (string) ($found['estado'] ?? '')) ? $task : 0];
  }

  /** Qué le falta al soporte de esa causa, o ''. @param array<string,mixed> $call @param array<string,mixed> $data */
  private function incomplete(array $call, string $code, array $data, int $now): string
  {
    $pick = static fn(string $key, array $options): bool => isset($options[$data[$key] ?? '']);
    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($data['cuando'] ?? ''), new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE));
    $dated = $day !== false && $day->format('Y-m-d') === $data['cuando'] && $day->getTimestamp() <= $now && $pick('canal', self::CHANNELS);
    return match ($code) {
      'C02' => !$pick('invalido', self::INVALID) ? 'qué se comprobó del dato' : (($data['sin_canal'] ?? '') !== 'Si' ? 'confirmar que no queda otro canal válido; si queda uno, intenta por ahí' : ''),
      'C03' => !$pick('ajeno', self::FOREIGN) || mb_strlen((string) $data['evento']) < 3 ? 'si fue prueba, robot o publicidad, y el identificador del mensaje' : '',
      'C04' => mb_strlen((string) $data['area_destino']) < 3 || preg_match('/\d/', (string) $data['recepcion']) !== 1 ? 'el área que la recibió y su número de recepción' : '',
      'C05' => !$pick('retiro', self::WITHDRAWAL) || !$dated ? 'cómo lo resolvió, qué día lo dijo y por dónde' : '',
      'C06' => !$pick('alcance', self::REACH) || !$dated ? 'qué pidió, qué día y por dónde' : '',
      'C07' => $this->attemptsProblem($call, is_array($data['intentos'] ?? null) ? $data['intentos'] : []),
      default => '',
    };
  }

  /** @param array<string,mixed> $input @return list<array{fecha:int,canal:string,resultado:string}> */
  private static function attempts(array $input, int $now): array
  {
    $out = [];
    foreach (is_array($input['descarte_intento'] ?? null) ? array_slice($input['descarte_intento'], 0, 10) : [] as $item) {
      if (!is_array($item)) continue;
      $when = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', is_string($item['fecha'] ?? null) ? $item['fecha'] : '', new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE));
      $channel = is_string($item['canal'] ?? null) ? $item['canal'] : '';
      $result = is_string($item['resultado'] ?? null) ? mb_substr(trim(strip_tags($item['resultado'])), 0, 120, 'UTF-8') : '';
      if ($when !== false && $when->getTimestamp() <= $now && isset(self::CHANNELS[$channel]) && $channel !== 'oficina' && mb_strlen($result) >= 3) $out[$when->getTimestamp()] = ['fecha' => $when->getTimestamp(), 'canal' => $channel, 'resultado' => $result];
    }
    ksort($out);
    return array_values($out);
  }

  /** @param array<string,mixed> $call @param list<array{fecha:int,canal:string,resultado:string}> $attempts */
  private function attemptsProblem(array $call, array $attempts): string
  {
    $restrictions = new ContactRestrictions($this->db);
    $days = $bands = [];
    $valid = 0;
    foreach ($attempts as $item) {
      $blocked = $restrictions->against($call, $item['canal']);
      // Un intento por un canal bloqueado o antes de la llamada no cuenta.
      if (($blocked !== null && $blocked['todo']) || $item['fecha'] < (int) ($call['fecha'] ?? 0)) continue;
      $valid++;
      $local = (new \DateTimeImmutable('@' . $item['fecha']))->setTimezone(new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE));
      if (ColombiaBusinessCalendar::isBusinessDay($item['fecha'])) $days[$local->format('Y-m-d')] = true;
      $hour = (int) $local->format('G');
      $bands[$hour < 12 ? 'manana' : ($hour < 17 ? 'tarde' : 'noche')] = true;
    }
    if ($valid < self::ATTEMPTS) return self::ATTEMPTS . ' intentos completos por un canal permitido, después de la llamada (van ' . $valid . ')';
    if (count($days) < 2) return 'intentar en al menos dos días hábiles distintos';
    return count($bands) < 2 ? 'intentar en otro horario: mañana, tarde o después de las 5' : '';
  }

  /** C06: el bloqueo queda puesto con lo que se guarda, con el alcance que pidió. @param array<string,mixed> $row */
  private function block(int $callId, array $row, string $employee, int $now): void
  {
    $data = json_decode((string) $row['datos'], true);
    $reach = (string) ($data['alcance'] ?? '');
    if (!isset(self::REACH[$reach])) return;
    (new ContactRestrictions($this->db))->add([
      'token' => md5('descarte:' . $callId . ':' . $reach), 'registros' => json_encode(['llamadas:' . $callId]), 'motivo' => $reach === 'todo' ? 'especial' : 'no_publicidad',
      'fuente' => ['llamada' => 'llamada', 'whatsapp' => 'whatsapp', 'email' => 'correo', 'oficina' => 'oficina'][$data['canal'] ?? ''] ?? 'llamada', 'referencia' => 'Llamada #' . $callId,
      'detalle' => mb_substr(($reach === 'todo' ? 'Pidió que no lo contacten. ' : 'Pidió no recibir publicidad. ') . $row['soporte'], 0, 300, 'UTF-8'),
    ], $employee, $now);
  }

  /** Si un texto dice algo: no vale vacío, corto ni genérico. */
  private static function explains(string $text): bool
  {
    $key = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text, 'UTF-8')));
    return mb_strlen($key, 'UTF-8') >= self::MIN_TEXT && count(array_unique(explode(' ', $key))) >= 3;
  }

  /** @param array<string,mixed> $row */
  private function add(int $callId, array $row, string $employee, int $now): void
  {
    unset($row['id'], $row['id_llamada'], $row['id_empleado'], $row['fecha']);
    $this->db->insert($this->table, ['id_llamada' => $callId, 'id_empleado' => $employee, 'fecha' => $now] + $row);
  }

  /** @param list<int> $ids @return list<array<string,mixed>> */
  private function rows(array $ids): array
  {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    if ($ids === []) return [];
    $this->prepare();
    return $this->db->getResults("SELECT * FROM `{$this->table}` WHERE id_llamada IN (" . implode(',', $ids) . ') ORDER BY id');
  }
}
