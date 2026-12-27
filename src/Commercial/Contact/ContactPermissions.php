<?php

declare(strict_types=1);

namespace SCM\Commercial\Contact;

use SCM\Core\Database;
use SCM\Support\ColombiaBusinessCalendar;

/**
 * Autorizaciones de publicidad con su prueba: por qué medio y para qué tipo de mensaje aceptó la persona, cuándo y dónde quedó.
 *
 * Tabla wp_scm_contact_permissions: solo se agregan filas; anular una mal registrada es otra fila. Los permisos «permite_*» de
 * las listas nacen en «sí» y no prueban nada, así que aquí no cuentan. Una baja o una pausa (ContactRestrictions) manda siempre
 * sobre una autorización. Vale solo para el celular o el correo que quedó en la autorización: si la persona cambia de número,
 * hay que volver a preguntarle.
 */
final class ContactPermissions
{
  private const ADD = 'autoriza';
  private const VOID = 'anula';
  /** Cómo quiere recibir la revista. Solo «Impresa» no autoriza a enviársela por un mensaje. */
  public const FORMATS = ['digital' => 'Digital, por enlace', 'impresa' => 'Impresa', 'ambas' => 'Digital e impresa'];

  private string $table;
  private bool $ready = false;
  /** @var array{celulares:array<string,list<array<string,mixed>>>,correos:array<string,list<array<string,mixed>>>}|null */
  private ?array $index = null;

  public function __construct(private Database $db)
  {
    $this->table = $db->table('scm_contact_permissions');
  }

  /**
   * Si hay una autorización con prueba que valga para ese destino, ese medio y ese tipo de mensaje.
   * @param list<string> $proofs pruebas que gerencia acepta (ContactPolicy)
   */
  public function allows(string $destination, string $channel, string $purpose, array $proofs): bool
  {
    $email = $channel === 'email';
    $value = $email ? ContactRestrictions::email($destination) : ContactRestrictions::phone($destination);
    foreach ($value === '' ? [] : ($this->index()[$email ? 'correos' : 'celulares'][$value] ?? []) as $row) {
      if ($purpose === ContactRestrictions::MAGAZINE && ($row['formato'] ?? '') === 'impresa') continue;
      if (in_array($row['prueba'], $proofs, true) && in_array($channel, explode(',', (string) $row['canales']), true) && in_array($purpose, explode(',', (string) $row['finalidades']), true)) return true;
    }
    return false;
  }

  /**
   * Los medios por los que esa persona aceptó ese tipo de mensaje, también si solo lo quiere impreso.
   * @param array<string,mixed> $person @param list<string> $proofs @return list<string>
   */
  public function accepted(array $person, string $purpose, array $proofs): array
  {
    $out = [];
    $phone = ContactRestrictions::phone($person['celular'] ?? ($person['telefono'] ?? ''));
    $email = ContactRestrictions::email($person['correo'] ?? '');
    $index = $this->index();
    foreach (array_merge($phone === '' ? [] : ($index['celulares'][$phone] ?? []), $email === '' ? [] : ($index['correos'][$email] ?? [])) as $row) {
      if (!in_array($row['prueba'], $proofs, true) || !in_array($purpose, explode(',', (string) $row['finalidades']), true)) continue;
      foreach (explode(',', (string) $row['canales']) as $channel) if (($channel === 'email' ? $email : $phone) !== '') $out[$channel] = $channel;
    }
    return array_values($out);
  }

  /**
   * @param array<string,mixed> $input registros o dato (como en una baja), canales y finalidades (JSON), formato (de la revista), prueba, cuando, texto, referencia, detalle, token
   * @throws \InvalidArgumentException Con lo que falta.
   */
  public function add(array $input, string $actor, int $now): string
  {
    $text = ContactRestrictions::reader($input);
    if ($actor === '') throw new \InvalidArgumentException('No se sabe quién eres: vuelve a entrar al panel.');
    $token = $text('token', 40);
    if (preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) throw new \InvalidArgumentException('Vuelve a abrir la ventana.');
    $this->ensureTable();
    if ($this->db->getVar("SELECT 1 FROM `{$this->table}` WHERE `token` = ? LIMIT 1", [$token]) !== null) return 'Ya estaba guardado.';

    $restrictions = new ContactRestrictions($this->db);
    [$name, $data, $refs] = $restrictions->person($input, $text('dato', 120));
    // Autorizar es expreso: se dice cada medio y cada tipo de mensaje. Nada marcado no es «todo».
    $channels = ContactRestrictions::keys($input['canales'] ?? '', ContactRestrictions::CHANNELS);
    $purposes = ContactRestrictions::keys($input['finalidades'] ?? '', ContactRestrictions::PURPOSES);
    if ($channels === [] || $purposes === []) throw new \InvalidArgumentException('Marca por qué medio y para qué mensajes autorizó.');
    if (in_array('email', $channels, true) && $data['correos'] === []) throw new \InvalidArgumentException('Autorizó por correo, pero sus registros no tienen un correo válido.');
    if (array_diff($channels, ['email']) !== [] && $data['celulares'] === []) throw new \InvalidArgumentException('Autorizó por celular, pero sus registros no tienen un celular válido.');
    $format = in_array(ContactRestrictions::MAGAZINE, $purposes, true) ? $text('formato', 10) : '';
    if ($format !== '' && !isset(self::FORMATS[$format]) || $format === '' && in_array(ContactRestrictions::MAGAZINE, $purposes, true)) throw new \InvalidArgumentException('Elige cómo quiere recibir la revista.');
    $proof = $text('prueba', 20);
    if (!isset(ContactPolicy::PROOFS[$proof])) throw new \InvalidArgumentException('Elige qué prueba quedó.');
    $reference = $text('referencia', 80);
    if (mb_strlen($reference, 'UTF-8') < 3) throw new \InvalidArgumentException('Escribe dónde quedó la prueba: la tarea, el correo, el formulario o el archivo.');
    $day = $text('cuando', 10);
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE));
    if ($date === false || $date->format('Y-m-d') !== $day || $date->getTimestamp() > $now) throw new \InvalidArgumentException('Escribe qué día autorizó. No puede ser una fecha futura.');
    foreach ($channels as $channel) {
      foreach ($channel === 'email' ? array_map(static fn(string $value): array => ['correo' => $value], $data['correos']) : array_map(static fn(string $value): array => ['celular' => $value], $data['celulares']) as $person) {
        $hit = null;
        foreach ($purposes as $purpose) $hit ??= $restrictions->against($person, $channel, $purpose);
        if ($hit !== null) throw new \InvalidArgumentException('Tiene una restricción vigente: ' . mb_strtolower($hit['texto'], 'UTF-8') . '. Primero quítala con su soporte.');
      }
    }
    $this->insert(['token' => $token, 'accion' => self::ADD, 'canales' => implode(',', $channels), 'finalidades' => implode(',', $purposes), 'formato' => $format, 'prueba' => $proof, 'cuando' => $date->getTimestamp(), 'texto_version' => $text('texto', 40), 'referencia' => $reference, 'detalle' => $text('detalle', 300),
      'nombre' => $name, 'celulares' => implode(',', $data['celulares']), 'correos' => implode(',', $data['correos']), 'registros' => implode(',', $refs), 'id_empleado' => $actor, 'fecha' => $now]);
    return 'Autorización guardada con su prueba.';
  }

  /** Se registró mal: deja de valer y queda en el historial. Si la persona se arrepintió, es una baja. */
  public function void(int $id, string $reason, string $actor, int $now): string
  {
    if ($actor === '') throw new \InvalidArgumentException('No se sabe quién eres: vuelve a entrar al panel.');
    $reason = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($reason))), 0, 300, 'UTF-8');
    if (mb_strlen($reason, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe por qué se anula.');
    if (!in_array($id, array_map(static fn(array $row): int => (int) $row['id'], $this->active()), true)) throw new \InvalidArgumentException('Esa autorización ya no está vigente.');
    $this->insert(['token' => bin2hex(random_bytes(16)), 'accion' => self::VOID, 'id_autorizacion' => $id, 'detalle' => $reason, 'id_empleado' => $actor, 'fecha' => $now]);
    return 'Autorización anulada.';
  }

  /**
   * Las vigentes, de la más nueva a la más vieja.
   * @param list<string> $proofs
   * @return array{total:int,filas:list<array<string,mixed>>}
   */
  public function listing(string $q, array $proofs, int $page, int $per): array
  {
    $q = mb_strtolower(trim($q), 'UTF-8');
    $digits = (string) preg_replace('/\D+/', '', $q);
    $rows = array_values(array_filter(array_reverse($this->active()), static fn(array $row): bool => $q === '' || str_contains(mb_strtolower($row['nombre'] . ' ' . $row['correos'], 'UTF-8'), $q) || ($digits !== '' && str_contains((string) $row['celulares'], $digits))));
    $names = [];
    $day = static fn(int $at): string => (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE))->format('d/m/Y');
    $list = static fn(string $keys, array $catalog): string => implode(', ', array_intersect_key($catalog, array_flip(explode(',', $keys))));
    return ['total' => count($rows), 'filas' => array_map(function (array $row) use (&$names, $day, $list, $proofs): array {
      $id = (string) $row['id_empleado'];
      $names[$id] ??= trim((string) $this->db->getVar('SELECT `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [$id])) ?: 'Funcionario';
      return ['id' => (int) $row['id'], 'nombre' => (string) $row['nombre'], 'datos' => implode(' · ', array_filter([str_replace(',', ', ', (string) $row['celulares']), str_replace(',', ', ', (string) $row['correos'])])),
        'medios' => $list((string) $row['canales'], ContactRestrictions::CHANNELS), 'mensajes' => $list((string) $row['finalidades'], ContactRestrictions::PURPOSES) . (isset(self::FORMATS[$row['formato'] ?? '']) ? ' (' . mb_strtolower(self::FORMATS[$row['formato']], 'UTF-8') . ')' : ''), 'prueba' => ContactPolicy::PROOFS[$row['prueba']] ?? '', 'vale' => in_array($row['prueba'], $proofs, true),
        'referencia' => (string) $row['referencia'], 'texto' => (string) $row['texto_version'], 'cuando' => $day((int) $row['cuando']), 'quien' => $names[$id]];
    }, array_slice($rows, ($page - 1) * $per, $per))];
  }

  /** @return list<array<string,mixed>> */
  private function active(): array
  {
    $this->ensureTable();
    $void = $rows = [];
    foreach ($this->db->getResults("SELECT * FROM `{$this->table}` ORDER BY `id` ASC") as $row) {
      if ($row['accion'] === self::VOID) $void[(int) $row['id_autorizacion']] = true;
      else $rows[] = $row;
    }
    return array_values(array_filter($rows, static fn(array $row): bool => !isset($void[(int) $row['id']])));
  }

  /** @return array{celulares:array<string,list<array<string,mixed>>>,correos:array<string,list<array<string,mixed>>>} */
  private function index(): array
  {
    if ($this->index !== null) return $this->index;
    $index = ['celulares' => [], 'correos' => []];
    foreach ($this->active() as $row) {
      foreach (['celulares', 'correos'] as $kind) foreach (array_filter(explode(',', (string) $row[$kind])) as $value) $index[$kind][$value][] = $row;
    }
    return $this->index = $index;
  }

  /** @param array<string,mixed> $row */
  private function insert(array $row): void
  {
    $this->ensureTable();
    $this->db->insert($this->table, $row + ['token' => '', 'accion' => '', 'id_autorizacion' => 0, 'canales' => '', 'finalidades' => '', 'formato' => '', 'prueba' => '', 'cuando' => 0, 'texto_version' => '', 'referencia' => '', 'detalle' => '', 'nombre' => '', 'celulares' => '', 'correos' => '', 'registros' => '', 'id_empleado' => '', 'fecha' => 0]);
    $this->index = null;
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (`id` {$key}, `token` VARCHAR(40) NOT NULL, `accion` VARCHAR(12) NOT NULL, `id_autorizacion` BIGINT NOT NULL DEFAULT 0, `canales` VARCHAR(60) NOT NULL DEFAULT '', `finalidades` VARCHAR(120) NOT NULL DEFAULT '', `formato` VARCHAR(10) NOT NULL DEFAULT '',"
      . " `prueba` VARCHAR(20) NOT NULL DEFAULT '', `cuando` BIGINT NOT NULL DEFAULT 0, `texto_version` VARCHAR(40) NOT NULL DEFAULT '', `referencia` VARCHAR(80) NOT NULL DEFAULT '', `detalle` VARCHAR(300) NOT NULL DEFAULT '', `nombre` VARCHAR(150) NOT NULL DEFAULT '',"
      . " `celulares` TEXT NOT NULL, `correos` TEXT NOT NULL, `registros` TEXT NOT NULL, `id_empleado` VARCHAR(40) NOT NULL DEFAULT '', `fecha` BIGINT NOT NULL DEFAULT 0, UNIQUE (`token`)"
      . ($mysql ? ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ')'));
    // La tabla nació sin el formato de la revista (fase 28).
    if ($mysql && $this->db->getRow("SHOW COLUMNS FROM `{$this->table}` LIKE 'formato'") === null) $this->db->pdo()->exec("ALTER TABLE `{$this->table}` ADD COLUMN `formato` VARCHAR(10) NOT NULL DEFAULT ''");
    $this->ready = true;
  }
}
