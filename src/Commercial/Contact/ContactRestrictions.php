<?php

declare(strict_types=1);

namespace SCM\Commercial\Contact;

use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\ColombiaBusinessCalendar;

/**
 * Bajas y pausas de publicidad: quién pidió no recibirla, por qué canal, desde cuándo y cómo se supo. Es la única fuente: la
 * consultan los envíos masivos y Notificaciones, y vale en todas las listas donde aparezca el mismo celular, correo o documento.
 *
 * Reglas:
 *   - Tabla wp_scm_contact_restrictions: solo se agregan filas. Quitar una restricción es otra fila, con su soporte.
 *   - Se respeta siempre, aunque el módulo esté en prueba o apagado: eso solo decide quién puede registrarlas.
 *   - Nada la borra sola: ni una llamada nueva, ni otra lista, ni el paso del tiempo. Una pausa vencida queda «por revisar» y
 *     sigue sin recibir publicidad hasta que alguien la quite.
 *   - Es solo publicidad. Las respuestas y los avisos de servicio (su contrato, su inmueble) no se frenan; un número
 *     equivocado, un fallecimiento o un dato en duda sí frenan todo lo que se escribe desde Notificaciones.
 *   - Dos registros son de la misma persona solo si lo dice quien registra. Aquí no se une a nadie por parecido.
 */
final class ContactRestrictions
{
  public const ACTION = 'contacto_gestionar';
  public const CHANNELS = ['whatsapp' => 'WhatsApp', 'email' => 'Correo', 'sms' => 'SMS', 'llamada' => 'Llamadas'];
  public const PURPOSES = ['ofertas' => 'Ofertas y promociones', 'referidos' => 'Pedirle referidos', self::MAGAZINE => 'Revista Esencia Inmobiliaria'];
  public const ADVERTISING = 'ofertas';
  /** La revista es una finalidad aparte: aceptar ofertas no es aceptar la revista, ni al revés. */
  public const MAGAZINE = 'esencia';
  /** Clases: publicidad (con alcance), destino (solo ese celular o correo), pausa (con fecha) y todo (no se le escribe nada). */
  public const REASONS = [
    'no_publicidad' => ['No quiere publicidad', 'publicidad', 'Lo pidió. Puede ser todo o solo un canal.'],
    'revoca' => ['Retira su autorización', 'publicidad', 'Antes había aceptado y ahora la retira.'],
    'supresion' => ['Pide que eliminemos sus datos', 'todo', 'Se frena todo de una vez. La eliminación sigue su propio trámite con el responsable de datos.'],
    'equivocado' => ['Número o correo equivocado', 'destino', 'Ese dato no es de la persona o no existe. Se deja de usar.'],
    'ahora_no' => ['No por ahora', 'pausa', 'Pidió que lo busquemos más adelante.'],
    'sin_respuesta' => ['No responde', 'pausa', 'Se descansa un tiempo. No es una negativa.'],
    'duda' => ['Dato compartido o en duda', 'todo', 'No se sabe de quién es. Queda por revisar.'],
    'fallecio' => ['Falleció', 'todo', 'No se le vuelve a escribir.'],
    'especial' => ['Restricción especial', 'todo', 'Por ejemplo, lo pidió Jurídica.'],
  ];
  public const SOURCES = ['llamada' => 'En una llamada', 'whatsapp' => 'Por WhatsApp', 'correo' => 'Por correo', 'oficina' => 'En persona', 'tarea' => 'En una tarea', 'rebote' => 'El mensaje no llegó', 'escrito' => 'En un escrito firmado'];
  private const ADD = 'restriccion';
  private const LIFT = 'levantar';
  private const QUEUE = 'skc_notification_queue';
  private const MIN_TEXT = 5;

  /**
   * Dónde se busca: clave => [tabla, nombre de la lista, columnas de nombre, celular, correo y documento].
   * @var array<string,array{0:string,1:string,2:list<string>,3:list<string>,4:list<string>,5:list<string>}>
   */
  private const LISTS = [
    'propietarios' => ['jet_cct_propietarios', 'Propietarios', ['nombre', 'nombre_juridico'], ['celular'], ['correo'], ['documento', 'documento_juridico']],
    'arrendatarios' => ['jet_cct_arrendatarios', 'Arrendatarios', ['nombre', 'nombre_juridico'], ['celular'], ['correo'], ['documento', 'documento_juridico']],
    'codeudores' => ['jet_cct_codeudores', 'Codeudores', ['nombre'], ['celular'], ['correo'], ['documento']],
    'copropiedades' => ['jet_cct_copropiedades', 'Copropiedades', ['copropiedad'], ['contacto'], ['correo'], ['nit']],
    'clientes' => ['jet_cct_clientes', 'Clientes', ['nombre'], ['celular'], ['correo'], []],
    'contactos' => ['jet_cct_contactos', 'Contactos', ['nombre'], ['celular'], ['correo'], []],
    'suscriptores' => ['jet_cct_newsletter', 'Suscriptores', ['nombre'], ['celular'], ['correo'], ['documento']],
    'club_pph' => ['jet_cct_club_pph', 'Club PPH', ['nombre'], ['telefono'], ['correo'], ['documento']],
    'llamadas' => ['jet_cct_cct_llamadas', 'Llamadas', ['cliente'], ['celular', 'celular_wsp'], ['email'], []],
  ];

  private string $table;
  private bool $ready = false;
  /** @var list<array<string,mixed>>|null */
  private ?array $active = null;
  /** @var array{celulares:array<string,list<int>>,correos:array<string,list<int>>,documentos:array<string,list<int>>} */
  private array $index = ['celulares' => [], 'correos' => [], 'documentos' => []];

  public function __construct(private Database $db)
  {
    $this->table = $db->table('scm_contact_restrictions');
  }

  /** Si esta persona ya puede registrarlas: en prueba, solo una; activo, los cargos con el permiso. */
  public static function enabled(Settings $settings, string $actor): bool
  {
    return ModuleActivation::includes($actor, ModuleActivation::scope($settings, ModuleActivation::CONTACT));
  }

  // ── Datos comparables ───────────────────────────────────────────────

  public static function phone(mixed $value): string
  {
    $digits = (string) preg_replace('/\D+/', '', is_scalar($value) ? (string) $value : '');
    return strlen($digits) >= 7 ? substr($digits, -10) : '';
  }

  public static function email(mixed $value): string
  {
    $email = mb_strtolower(trim(is_scalar($value) ? (string) $value : ''), 'UTF-8');
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';
  }

  public static function document(mixed $value): string
  {
    $digits = (string) preg_replace('/\D+/', '', is_scalar($value) ? (string) $value : '');
    return strlen($digits) >= 5 && strlen($digits) <= 15 ? $digits : '';
  }

  // ── Consulta: ¿se le puede escribir? ────────────────────────────────

  /**
   * La restricción que impide ese mensaje, o null. Sirve la fila de cualquier lista (celular o telefono, correo o email…).
   * @param array<string,mixed> $person
   * @return array{id:int,motivo:string,texto:string,todo:bool}|null $todo: tampoco un aviso de servicio
   */
  public function against(array $person, string $channel, string $purpose = self::ADVERTISING): ?array
  {
    $found = null;
    foreach ($this->matching($person) as [$row, $by]) {
      $kind = self::REASONS[$row['motivo']][1] ?? 'todo';
      if ($kind === 'destino') {
        // Un celular equivocado no impide escribirle al correo.
        if (!in_array($channel === 'email' ? 'correos' : 'celulares', $by, true)) continue;
      } elseif ($kind !== 'todo') {
        if ($row['canales'] !== '' && !in_array($channel, explode(',', (string) $row['canales']), true)) continue;
        if ($row['finalidades'] !== '' && !in_array($purpose, explode(',', (string) $row['finalidades']), true)) continue;
      }
      $total = in_array($kind, ['todo', 'destino'], true);
      if ($found === null || ($total && !$found['todo'])) $found = ['id' => (int) $row['id'], 'motivo' => (string) $row['motivo'], 'texto' => self::REASONS[$row['motivo']][0] ?? 'Restricción', 'todo' => $total];
    }
    return $found;
  }

  /** Por qué a ese destino no se le escribe nada, ni un aviso de servicio: no es de la persona, o falleció. '' si se puede. */
  public function unreachable(string $destination, string $channel): string
  {
    foreach ($this->matching($channel === 'email' ? ['correo' => $destination] : ['celular' => $destination]) as [$row]) {
      if (in_array($row['motivo'], ['equivocado', 'fallecio'], true)) return self::REASONS[$row['motivo']][0] . ' (restricción ' . (int) $row['id'] . ')';
    }
    return '';
  }

  /** Si hay alguna vigente. */
  public function any(): bool
  {
    return $this->active() !== [];
  }

  /** Lo que se muestra junto a una persona: «No quiere publicidad · solo WhatsApp». @param array<string,mixed> $person */
  public function label(array $person): string
  {
    $labels = array_map(fn(array $match): string => $this->describe($match[0]), $this->matching($person));
    return implode(' / ', array_slice(array_values(array_unique($labels)), 0, 2));
  }

  /** @param array<string,mixed> $person @return list<array{0:array<string,mixed>,1:list<string>}> restricción y por qué dato coincide */
  private function matching(array $person): array
  {
    $rows = $this->active();
    if ($rows === []) return [];
    $by = [];
    $look = function (string $kind, string $value) use (&$by): void {
      foreach ($value === '' ? [] : ($this->index[$kind][$value] ?? []) as $position) $by[$position][$kind] = true;
    };
    foreach (['celular', 'telefono', 'celular_wsp', 'contacto'] as $key) $look('celulares', self::phone($person[$key] ?? ''));
    foreach (['correo', 'email'] as $key) $look('correos', self::email($person[$key] ?? ''));
    foreach (['documento', 'documento_juridico', 'nit'] as $key) $look('documentos', self::document($person[$key] ?? ''));
    ksort($by);
    return array_map(static fn(int $position): array => [$rows[$position], array_keys($by[$position])], array_keys($by));
  }

  /** @return list<array<string,mixed>> Las que nadie ha quitado, también las pausas vencidas. */
  private function active(): array
  {
    if ($this->active !== null) return $this->active;
    $lifted = $rows = [];
    foreach ($this->all() as $row) {
      if ($row['accion'] === self::LIFT) $lifted[(int) $row['id_restriccion']] = true;
      else $rows[] = $row;
    }
    $rows = array_values(array_filter($rows, static fn(array $row): bool => !isset($lifted[(int) $row['id']])));
    $this->index = ['celulares' => [], 'correos' => [], 'documentos' => []];
    foreach ($rows as $position => $row) {
      foreach (array_keys($this->index) as $kind) {
        foreach (array_filter(explode(',', (string) $row[$kind])) as $value) $this->index[$kind][$value][] = $position;
      }
    }
    return $this->active = $rows;
  }

  // ── Buscar a la persona ─────────────────────────────────────────────

  /**
   * Todos los registros con ese celular, correo o documento exacto, o con los de ese registro («llamadas:55»).
   * @return array{dato:string,registros:list<array<string,mixed>>,restricciones:list<array<string,mixed>>}
   */
  public function lookup(string $query, string $ref = ''): array
  {
    $wanted = ['celulares' => [], 'correos' => [], 'documentos' => []];
    if ($ref !== '') {
      $row = $this->record($ref) ?? throw new \InvalidArgumentException('Ese registro ya no existe.');
      $wanted = self::identifiers($row);
      $query = $row['celulares'][0] ?? $row['correos'][0] ?? $row['documentos'][0] ?? '';
      if ($query === '') throw new \InvalidArgumentException('Ese registro no tiene celular, correo ni documento.');
    } else {
      $query = trim($query);
      if (str_contains($query, '@')) $wanted['correos'] = array_filter([self::email($query)]);
      else {
        $digits = (string) preg_replace('/\D+/', '', $query);
        $wanted['celulares'] = array_filter([self::phone($digits)]);
        $wanted['documentos'] = array_filter([self::document($digits)]);
      }
      if (array_filter($wanted) === []) throw new \InvalidArgumentException('Escribe el celular, el correo o el documento completo de la persona.');
    }
    $found = [];
    foreach (self::LISTS as $list => $config) {
      foreach ($this->rowsOf($list, $config, $wanted) as $row) {
        $record = self::shape($list, $config, $row);
        // Una persona con varias llamadas iguales sale una sola vez.
        $key = $list === 'llamadas' ? implode('|', ['llamadas', mb_strtolower($record['nombre'], 'UTF-8'), implode(',', $record['celulares']), implode(',', $record['correos'])]) : $record['ref'];
        if (isset($found[$key])) $found[$key]['veces']++;
        else $found[$key] = $record + ['veces' => 1];
      }
    }
    $restrictions = [];
    foreach ($found as $record) {
      foreach ($this->matching(['celular' => $record['celulares'][0] ?? '', 'celular_wsp' => $record['celulares'][1] ?? '', 'correo' => $record['correos'][0] ?? '', 'documento' => $record['documentos'][0] ?? '']) as [$row]) $restrictions[(int) $row['id']] = $row;
    }
    $typed = ['celular' => $wanted['celulares'][0] ?? '', 'correo' => array_values($wanted['correos'])[0] ?? '', 'documento' => array_values($wanted['documentos'])[0] ?? ''];
    foreach ($this->matching($typed) as [$row]) $restrictions[(int) $row['id']] = $row;
    return ['dato' => $query, 'registros' => array_map(static fn(array $record): array => self::masked($record, $wanted), array_values(array_slice($found, 0, 40))),
      'restricciones' => array_map(fn(array $row): array => $this->shown($row), array_values($restrictions))];
  }

  /** @param array{0:string,1:string,2:list<string>,3:list<string>,4:list<string>,5:list<string>} $config @param array<string,array<int|string,string>> $wanted @return list<array<string,mixed>> */
  private function rowsOf(string $list, array $config, array $wanted): array
  {
    [$table, , , $phones, $emails, $documents] = $config;
    $where = $args = [];
    foreach (['celulares' => $phones, 'correos' => $emails, 'documentos' => $documents] as $kind => $columns) {
      foreach ($columns as $column) {
        foreach ($wanted[$kind] as $value) {
          // Se guardan con espacios, puntos o +57: se traen por sus últimos números y se comparan limpios.
          $where[] = $kind === 'correos' ? "LOWER(TRIM(`{$column}`)) = ?" : "`{$column}` LIKE ?";
          $args[] = $kind === 'correos' ? $value : '%' . implode('%', str_split(substr($value, -7))) . '%';
        }
      }
    }
    if ($where === []) return [];
    try {
      $rows = $this->db->getResults('SELECT * FROM `' . $this->db->table($table) . '` WHERE ' . implode(' OR ', $where) . ' ORDER BY `_ID` DESC LIMIT 300', $args);
    } catch (\PDOException $exception) {
      error_log('[bajas] ' . $list . ': ' . $exception->getMessage());
      return [];
    }
    return array_values(array_filter($rows, static function (array $row) use ($list, $config, $wanted): bool {
      if (($row['cct_status'] ?? '') === 'trash') return false;
      $record = self::shape($list, $config, $row);
      foreach (['celulares', 'correos', 'documentos'] as $kind) if (array_intersect($record[$kind], $wanted[$kind]) !== []) return true;
      return false;
    }));
  }

  /** @return array<string,mixed>|null */
  private function record(string $ref): ?array
  {
    [$list, $id] = array_pad(explode(':', $ref, 2), 2, '');
    $config = self::LISTS[$list] ?? null;
    if ($config === null || !ctype_digit($id)) return null;
    $row = $this->db->getRow('SELECT * FROM `' . $this->db->table($config[0]) . '` WHERE `_ID` = ?', [(int) $id]);
    return $row === null ? null : self::shape($list, $config, $row);
  }

  /** @param array{0:string,1:string,2:list<string>,3:list<string>,4:list<string>,5:list<string>} $config @param array<string,mixed> $row @return array{ref:string,lista:string,nombre:string,celulares:list<string>,correos:list<string>,documentos:list<string>} */
  private static function shape(string $list, array $config, array $row): array
  {
    $pick = static fn(array $columns, callable $clean): array => array_values(array_unique(array_filter(array_map(static fn(string $column): string => $clean($row[$column] ?? ''), $columns))));
    $name = '';
    foreach ($config[2] as $column) if ($name === '') $name = trim((string) ($row[$column] ?? ''));
    return ['ref' => $list . ':' . (int) $row['_ID'], 'lista' => $config[1], 'nombre' => $name, 'celulares' => $pick($config[3], [self::class, 'phone']), 'correos' => $pick($config[4], [self::class, 'email']), 'documentos' => $pick($config[5], [self::class, 'document'])];
  }

  /** @param array<string,mixed> $record @return array{celulares:list<string>,correos:list<string>,documentos:list<string>} */
  private static function identifiers(array $record): array
  {
    return ['celulares' => $record['celulares'], 'correos' => $record['correos'], 'documentos' => $record['documentos']];
  }

  /** Lo buscado se ve completo; lo demás de esa persona, solo el final. @param array<string,mixed> $record @param array<string,array<int|string,string>> $wanted @return array<string,mixed> */
  private static function masked(array $record, array $wanted): array
  {
    $data = [];
    foreach (['celulares', 'correos', 'documentos'] as $kind) {
      foreach ($record[$kind] as $value) $data[] = in_array($value, $wanted[$kind], true) ? $value : ($kind === 'correos' ? mb_substr($value, 0, 2) . '•••' . strstr($value, '@') : '•••' . substr($value, -4));
    }
    return ['ref' => $record['ref'], 'lista' => $record['lista'], 'nombre' => $record['nombre'] !== '' ? $record['nombre'] : 'Sin nombre', 'datos' => implode(' · ', $data), 'veces' => $record['veces']];
  }

  // ── Registrar y quitar ──────────────────────────────────────────────

  /**
   * @param array<string,mixed> $input registros (JSON de «lista:id»), dato, motivo, canales y finalidades (JSON), destino, hasta, fuente, referencia, detalle, token
   * @return array{id:int,message:string}
   * @throws \InvalidArgumentException Con lo que falta.
   */
  public function add(array $input, string $actor, int $now): array
  {
    $text = self::reader($input);
    if ($actor === '') throw new \InvalidArgumentException('No se sabe quién eres: vuelve a entrar al panel.');
    $token = $text('token', 40);
    if (preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) throw new \InvalidArgumentException('Vuelve a abrir la ventana.');
    $this->ensureTable();
    $same = $this->db->getVar("SELECT `id` FROM `{$this->table}` WHERE `token` = ? LIMIT 1", [$token]);
    if ($same !== null) return ['id' => (int) $same, 'message' => 'Ya estaba guardado.'];

    $reason = $text('motivo', 20);
    if (!isset(self::REASONS[$reason])) throw new \InvalidArgumentException('Elige qué pasó.');
    $kind = self::REASONS[$reason][1];
    [$name, $data, $refs] = $this->person($input, $text('dato', 120));
    $channels = $purposes = '';
    if (in_array($kind, ['publicidad', 'pausa'], true)) {
      if ($text('alcance', 10) === 'algunos') {
        [$channels, $some] = self::chosen($input['canales'] ?? '', self::CHANNELS);
        [$purposes, $other] = self::chosen($input['finalidades'] ?? '', self::PURPOSES);
        if (!$some && !$other) throw new \InvalidArgumentException('Marca qué canal o qué tipo de mensaje no quiere.');
      }
    }
    if ($kind === 'destino') {
      $target = $text('destino', 120);
      $value = str_contains($target, '@') ? ['correos', self::email($target)] : ['celulares', self::phone($target)];
      if ($value[1] === '' || !in_array($value[1], $data[$value[0]], true)) throw new \InvalidArgumentException('Elige cuál es el celular o el correo equivocado.');
      $data = ['celulares' => [], 'correos' => [], 'documentos' => []];
      $data[$value[0]] = [$value[1]];
    }
    $until = 0;
    if ($kind === 'pausa') {
      $day = $text('hasta', 10);
      $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE));
      if ($date === false || $date->format('Y-m-d') !== $day || $date->getTimestamp() <= $now || $date->getTimestamp() > $now + 3 * 366 * 86400) throw new \InvalidArgumentException('Elige hasta cuándo es la pausa, con una fecha futura.');
      $until = $date->getTimestamp();
    }
    $source = $text('fuente', 20);
    if (!isset(self::SOURCES[$source])) throw new \InvalidArgumentException('Elige cómo se supo.');
    $detail = $text('detalle', 300);
    if (mb_strlen($detail, 'UTF-8') < self::MIN_TEXT) throw new \InvalidArgumentException('Escribe en pocas palabras qué dijo la persona o qué pasó.');
    $id = $this->insert(['token' => $token, 'accion' => self::ADD, 'motivo' => $reason, 'canales' => $channels, 'finalidades' => $purposes, 'hasta' => $until, 'fuente' => $source, 'referencia' => $text('referencia', 80), 'detalle' => $detail,
      'nombre' => $name, 'celulares' => implode(',', $data['celulares']), 'correos' => implode(',', $data['correos']), 'documentos' => implode(',', $data['documentos']), 'registros' => implode(',', $refs), 'id_empleado' => $actor, 'fecha' => $now]);
    $stopped = $this->sweepQueue();
    return ['id' => $id, 'message' => 'Guardado: ' . mb_strtolower(self::REASONS[$reason][0], 'UTF-8') . '.' . ($stopped > 0 ? ' Se ' . ($stopped === 1 ? 'canceló 1 mensaje que estaba' : 'cancelaron ' . $stopped . ' mensajes que estaban') . ' por salir.' : '')];
  }

  /**
   * De quién es: los registros que marcó quien registra o, si no está en ninguna lista, el dato escrito.
   * @param array<string,mixed> $input
   * @return array{0:string,1:array{celulares:list<string>,correos:list<string>,documentos:list<string>},2:list<string>}
   */
  public function person(array $input, string $typed): array
  {
    $sent = json_decode(is_string($input['registros'] ?? null) ? $input['registros'] : '', true);
    $refs = array_slice(array_values(array_unique(array_filter(is_array($sent) ? $sent : [], 'is_string'))), 0, 40);
    $data = ['celulares' => [], 'correos' => [], 'documentos' => []];
    $name = '';
    foreach ($refs as $ref) {
      $record = $this->record($ref) ?? throw new \InvalidArgumentException('Uno de los registros ya no existe. Busca de nuevo.');
      if ($name === '') $name = $record['nombre'];
      foreach (array_keys($data) as $kind) $data[$kind] = array_values(array_unique([...$data[$kind], ...$record[$kind]]));
    }
    if ($typed !== '') {
      if (str_contains($typed, '@')) $data['correos'] = array_values(array_unique([...$data['correos'], ...array_filter([self::email($typed)])]));
      elseif ($refs === []) {
        // Diez números que empiezan por 3 o por 60 son un teléfono; lo demás, un documento.
        $digits = (string) preg_replace('/\D+/', '', $typed);
        $isPhone = preg_match('/^(57)?(3\d{9}|60\d{8})$/D', $digits) === 1;
        $data[$isPhone ? 'celulares' : 'documentos'] = array_filter([$isPhone ? self::phone($digits) : self::document($digits)]);
      }
    }
    if (array_filter($data) === []) throw new \InvalidArgumentException('Marca los registros de la persona, o escribe su celular, correo o documento completo.');
    return [mb_substr($name, 0, 150, 'UTF-8'), $data, $refs];
  }

  /**
   * Quita una restricción. Volver a escribirle a quien dijo que no pide su autorización nueva, por escrito o grabada.
   * @param array<string,mixed> $input id, fuente, referencia, detalle, autoriza, token
   */
  public function lift(array $input, string $actor, int $now): string
  {
    $text = self::reader($input);
    if ($actor === '') throw new \InvalidArgumentException('No se sabe quién eres: vuelve a entrar al panel.');
    $row = array_values(array_filter($this->active(), static fn(array $item): bool => (int) $item['id'] === (int) $text('id', 12)))[0] ?? null;
    if ($row === null) throw new \InvalidArgumentException('Esa restricción ya se había quitado.');
    $source = $text('fuente', 20);
    if (!isset(self::SOURCES[$source]) || $source === 'rebote') throw new \InvalidArgumentException('Elige cómo se supo.');
    $detail = $text('detalle', 300);
    if (mb_strlen($detail, 'UTF-8') < self::MIN_TEXT) throw new \InvalidArgumentException('Escribe por qué se quita.');
    $consent = in_array($row['motivo'], ['no_publicidad', 'revoca', 'supresion'], true);
    if ($consent && $text('autoriza', 2) !== '1') throw new \InvalidArgumentException('La persona dijo que no. Confirma que después volvió a autorizarlo.');
    $reference = $text('referencia', 80);
    if ($consent && mb_strlen($reference, 'UTF-8') < 3) throw new \InvalidArgumentException('Escribe dónde quedó la prueba de su autorización: la tarea, la llamada o el mensaje.');
    $this->insert(['token' => bin2hex(random_bytes(16)), 'accion' => self::LIFT, 'id_restriccion' => (int) $row['id'], 'motivo' => (string) $row['motivo'], 'fuente' => $source, 'referencia' => $reference, 'detalle' => $detail, 'id_empleado' => $actor, 'fecha' => $now]);
    return 'Restricción quitada. Las demás que tenga la persona siguen.';
  }

  /** Quien al cerrar su tarea pidió que no lo contacten más. @param array<string,mixed> $task */
  public function fromTask(array $task, string $actor, int $now): void
  {
    $phones = array_values(array_unique(array_filter([self::phone($task['celular_solicitante'] ?? ''), self::phone($task['celular_wsp'] ?? '')])));
    $emails = array_filter([self::email($task['correo_solicitante'] ?? '')]);
    if ($phones === [] && $emails === []) return;
    $this->ensureTable();
    $token = md5('tarea:' . (int) $task['_ID'] . ':' . $now);
    if ($this->against(['celular' => $phones[0] ?? '', 'correo' => $emails[0] ?? ''], 'whatsapp') !== null) return;
    $this->insert(['token' => $token, 'accion' => self::ADD, 'motivo' => 'no_publicidad', 'fuente' => 'tarea', 'referencia' => 'Tarea ' . (int) $task['_ID'], 'detalle' => 'Al cerrar la tarea pidió que no lo contacten más.',
      'nombre' => mb_substr(trim((string) ($task['solicitante'] ?? '')), 0, 150, 'UTF-8'), 'celulares' => implode(',', $phones), 'correos' => implode(',', $emails), 'id_empleado' => $actor, 'fecha' => $now]);
    $this->sweepQueue();
  }

  // ── Cola ────────────────────────────────────────────────────────────

  /**
   * Cancela la publicidad que estaba por salir para quien ya no la recibe. Los avisos de servicio no se tocan.
   * @return int mensajes cancelados
   */
  public function sweepQueue(): int
  {
    if ($this->active() === []) return 0;
    $stopped = 0;
    try {
      $rows = $this->db->getResults('SELECT `id`, `channel`, `destination`, `source_module`, `meta_json` FROM `' . self::QUEUE . "` WHERE `status` IN ('pending', 'paused') AND (`source_module` IN ('commercial_campaigns', 'commercial_notifications') OR `project_code` = 'gestor-actores')");
      foreach ($rows as $row) {
        $meta = json_decode((string) $row['meta_json'], true);
        $service = $row['source_module'] === 'commercial_notifications' ? !empty($meta['commercial_notifications']['servicio']) : ($meta['gda']['categoria'] ?? '') === 'notif';
        $hit = $this->against($row['channel'] === 'email' ? ['correo' => $row['destination']] : ['celular' => $row['destination']], (string) $row['channel'], (string) ($meta['gda']['finalidad'] ?? self::ADVERTISING));
        if ($hit === null || ($service && !$hit['todo'])) continue;
        $statement = $this->db->pdo()->prepare('UPDATE `' . self::QUEUE . "` SET `status` = 'cancelled', `last_error` = ?, `updated_at` = ? WHERE `id` = ? AND `status` IN ('pending', 'paused')");
        $statement->execute([$hit['texto'] . ' (restricción ' . $hit['id'] . ').', gmdate('Y-m-d H:i:s'), (int) $row['id']]);
        $stopped += $statement->rowCount();
      }
    } catch (\PDOException $exception) {
      error_log('[bajas] cola: ' . $exception->getMessage());
    }
    return $stopped;
  }

  // ── Lista ───────────────────────────────────────────────────────────

  /**
   * @param array<string,mixed> $input bj_estado, bj_motivo, bj_q y bj_pag
   * @return array<string,mixed>
   */
  public function listing(array $input, int $now): array
  {
    $text = self::reader($input);
    $q = mb_strtolower($text('bj_q', 120), 'UTF-8');
    $digits = (string) preg_replace('/\D+/', '', $q);
    $state = in_array($text('bj_estado', 12), ['vigentes', 'revisar', 'datos', 'quitadas'], true) ? $text('bj_estado', 12) : 'vigentes';
    $reason = isset(self::REASONS[$text('bj_motivo', 20)]) ? $text('bj_motivo', 20) : '';
    $lifts = [];
    $rows = [];
    foreach ($this->all() as $row) {
      if ($row['accion'] === self::LIFT) $lifts[(int) $row['id_restriccion']] = $row;
      else $rows[] = $row;
    }
    $groups = ['vigentes' => [], 'revisar' => [], 'datos' => [], 'quitadas' => []];
    foreach (array_reverse($rows) as $row) {
      if ($reason !== '' && $row['motivo'] !== $reason) continue;
      if ($q !== '' && !str_contains(mb_strtolower($row['nombre'] . ' ' . $row['correos'], 'UTF-8'), $q) && ($digits === '' || !str_contains($row['celulares'] . ' ' . $row['documentos'], $digits))) continue;
      $lift = $lifts[(int) $row['id']] ?? null;
      if ($lift !== null) {
        $groups['quitadas'][] = $row + ['quitada' => $lift];
        continue;
      }
      $groups['vigentes'][] = $row;
      if ($this->needsReview($row, $now)) $groups['revisar'][] = $row;
      if ($row['motivo'] === 'supresion') $groups['datos'][] = $row;
    }
    $page = max(1, (int) $text('bj_pag', 6));
    $per = 25;
    return ['estado' => $state, 'motivo' => $reason, 'q' => $text('bj_q', 120), 'conteos' => array_map('count', $groups), 'total' => count($groups[$state]), 'page' => $page, 'per_page' => $per,
      'filas' => array_map(fn(array $row): array => $this->shown($row, $now, true), array_slice($groups[$state], ($page - 1) * $per, $per))];
  }

  /** @param array<string,mixed> $row */
  private function needsReview(array $row, int $now): bool
  {
    return $row['motivo'] === 'duda' || ((int) $row['hasta'] > 0 && (int) $row['hasta'] <= $now);
  }

  /** @param array<string,mixed> $row @return array<string,mixed> */
  private function shown(array $row, ?int $now = null, bool $full = false): array
  {
    $now ??= time();
    $day = static fn(int $at): string => (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE))->format('d/m/Y');
    $lift = $row['quitada'] ?? null;
    return ['id' => (int) $row['id'], 'motivo' => (string) $row['motivo'], 'texto' => $this->describe($row), 'nombre' => (string) $row['nombre'], 'detalle' => (string) $row['detalle'], 'fuente' => self::SOURCES[$row['fuente']] ?? '', 'referencia' => (string) $row['referencia'],
      'desde' => $day((int) $row['fecha']), 'hasta' => (int) $row['hasta'] > 0 ? $day((int) $row['hasta']) : '', 'revisar' => $lift === null && $this->needsReview($row, $now), 'quien' => $this->employee((string) $row['id_empleado']),
      'pide_autorizacion' => in_array($row['motivo'], ['no_publicidad', 'revoca', 'supresion'], true),
      'datos' => $full ? implode(' · ', array_filter([str_replace(',', ', ', (string) $row['celulares']), str_replace(',', ', ', (string) $row['correos']), str_replace(',', ', ', (string) $row['documentos'])])) : '',
      'quitada' => $lift === null ? '' : 'El ' . $day((int) $lift['fecha']) . ', ' . $this->employee((string) $lift['id_empleado']) . ': ' . $lift['detalle'] . ($lift['referencia'] !== '' ? ' (' . $lift['referencia'] . ')' : '')];
  }

  /** «No quiere publicidad · solo WhatsApp y SMS». @param array<string,mixed> $row */
  private function describe(array $row): string
  {
    $names = static fn(string $keys, array $catalog): array => array_values(array_intersect_key($catalog, array_flip(array_filter(explode(',', $keys)))));
    $join = static fn(array $items): string => count($items) > 1 ? implode(', ', array_slice($items, 0, -1)) . ' y ' . end($items) : (string) ($items[0] ?? '');
    $text = self::REASONS[$row['motivo']][0] ?? 'Restricción';
    if ($row['canales'] !== '') $text .= ' · solo ' . $join($names((string) $row['canales'], self::CHANNELS));
    if ($row['finalidades'] !== '') $text .= ' · ' . mb_strtolower($join($names((string) $row['finalidades'], self::PURPOSES)), 'UTF-8');
    if ((self::REASONS[$row['motivo']][1] ?? '') === 'destino') $text .= $row['celulares'] !== '' ? ' · celular' : ' · correo';
    return $text;
  }

  /** @var array<string,string> */
  private array $people = [];

  private function employee(string $id): string
  {
    return $this->people[$id] ??= trim((string) $this->db->getVar('SELECT `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [$id])) ?: 'Funcionario';
  }

  // ── Tabla ───────────────────────────────────────────────────────────

  /** @param array<string,mixed> $input @return callable(string,int):string */
  public static function reader(array $input): callable
  {
    return static fn(string $key, int $max): string => is_scalar($input[$key] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $input[$key]))), 0, $max, 'UTF-8') : '';
  }

  /** Lo elegido de un catálogo y si se marcó algo. Todo marcado es lo mismo que sin límite: ''. @param array<string,string> $catalog @return array{0:string,1:bool} */
  private static function chosen(mixed $sent, array $catalog): array
  {
    $keys = self::keys($sent, $catalog);
    return [count($keys) === count($catalog) ? '' : implode(',', $keys), $keys !== []];
  }

  /** Lo marcado que está en el catálogo, en su orden. @param array<string,string> $catalog @return list<string> */
  public static function keys(mixed $sent, array $catalog): array
  {
    $keys = is_string($sent) ? json_decode($sent, true) : $sent;
    return array_values(array_intersect(array_keys($catalog), is_array($keys) ? $keys : []));
  }

  /** @param array<string,mixed> $row */
  private function insert(array $row): int
  {
    $this->ensureTable();
    $this->db->insert($this->table, $row + ['token' => '', 'accion' => '', 'id_restriccion' => 0, 'motivo' => '', 'canales' => '', 'finalidades' => '', 'hasta' => 0, 'fuente' => '', 'referencia' => '', 'detalle' => '', 'nombre' => '', 'celulares' => '', 'correos' => '', 'documentos' => '', 'registros' => '', 'id_empleado' => '', 'fecha' => 0]);
    $this->active = null;
    return (int) $this->db->lastInsertId();
  }

  /** @return list<array<string,mixed>> */
  private function all(): array
  {
    $this->ensureTable();
    return $this->db->getResults("SELECT * FROM `{$this->table}` ORDER BY `id` ASC");
  }

  /** Crea la tabla si falta. Se llama antes de abrir una transacción: en MySQL crear una tabla la cierra. */
  public function prepare(): self
  {
    $this->ensureTable();
    return $this;
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (`id` {$key}, `token` VARCHAR(40) NOT NULL, `accion` VARCHAR(12) NOT NULL, `id_restriccion` BIGINT NOT NULL DEFAULT 0, `motivo` VARCHAR(20) NOT NULL DEFAULT '',"
      . " `canales` VARCHAR(60) NOT NULL DEFAULT '', `finalidades` VARCHAR(120) NOT NULL DEFAULT '', `hasta` BIGINT NOT NULL DEFAULT 0, `fuente` VARCHAR(20) NOT NULL DEFAULT '', `referencia` VARCHAR(80) NOT NULL DEFAULT '', `detalle` VARCHAR(300) NOT NULL DEFAULT '',"
      . " `nombre` VARCHAR(150) NOT NULL DEFAULT '', `celulares` TEXT NOT NULL, `correos` TEXT NOT NULL, `documentos` TEXT NOT NULL, `registros` TEXT NOT NULL, `id_empleado` VARCHAR(40) NOT NULL DEFAULT '', `fecha` BIGINT NOT NULL DEFAULT 0, UNIQUE (`token`)"
      . ($mysql ? ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ')'));
    $this->ready = true;
  }
}
