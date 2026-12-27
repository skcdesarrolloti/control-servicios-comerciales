<?php

declare(strict_types=1);

namespace SCM\Commercial\PropertyChecks;

use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Tools\PropertyMapService;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Revisión de los datos de un inmueble (PropertyChecks) con lo que hace falta de la base: cómo estaba antes, si ya existe otro igual
 * y si el punto cae en su barrio. Guarda cada intento en wp_scm_property_checks: qué salió, qué se confirmó y por qué, y si frenó.
 *
 * La tabla solo agrega filas. Lo confirmado vale mientras no cambie ese dato, para no preguntar dos veces lo mismo. Un borrador se
 * guarda siempre; publicar y actualizar un público piden corregir o confirmar.
 */
final class PropertyChecksService
{
  public const MAX_NOTE = 300;
  /** Operaciones que dejan el inmueble a la vista de los clientes. */
  private const PUBLIC_OPERATIONS = ['publicar', 'actualizar'];

  private bool $ready = false;

  public function __construct(private Database $db, private CommercialPropertyEntryService $entry, private ?PropertyMapService $map = null) {}

  public static function enabled(Settings $settings, string $employee): bool
  {
    return ModuleActivation::includes($employee, ModuleActivation::scope($settings, ModuleActivation::PROPERTY_CHECKS));
  }

  /**
   * Mientras se llena el formulario. No guarda nada.
   * @param array<string,mixed> $input
   * @return array{avisos:list<array<string,mixed>>,resumen:list<array{titulo:string,texto:string}>,frena:bool}
   */
  public function live(string $operation, int $code, array $input): array
  {
    $data = PropertyChecks::read($input);
    $previous = $this->confirmed((string) $code);
    $found = array_map(static fn(array $check): array => $check + ['confirmado' => $check['nivel'] === PropertyChecks::CONFIRM ? ($previous[$check['codigo'] . '|' . $check['valor']] ?? '') : ''], PropertyChecks::evaluate($data, $this->context($data, $code, true)));
    return ['avisos' => $found, 'resumen' => PropertyChecks::summary($data), 'frena' => in_array($operation, self::PUBLIC_OPERATIONS, true)];
  }

  /**
   * Antes de guardar. En publicar y actualizar no deja seguir con algo por corregir o sin confirmar. Va fuera de la transacción del
   * guardado: el intento queda aunque no se guarde el inmueble.
   * @param array<string,mixed> $input rv_ok_{codigo}, rv_valor_{codigo} y rv_por_{codigo} traen lo que se confirmó
   * @throws PropertyChecksRequired
   */
  public function beforeSave(string $operation, int $code, array $input, string $employee, int $now): void
  {
    $data = PropertyChecks::read($input);
    $found = PropertyChecks::evaluate($data, $this->context($data, $code, true));
    $answers = $this->answers($found, $input);
    $this->settle('guardar', $operation, $code, $found, $answers, (string) (is_scalar($input['request_id'] ?? null) ? $input['request_id'] : ''), $employee, $now);
  }

  /**
   * Antes de publicar, con lo que quedó guardado: también revisa si se llama directo, sin pasar por el formulario.
   * @param bool $authorized Gerencia ya autorizó el precio: solo frena lo que se contradice.
   * @throws PropertyChecksRequired
   */
  public function beforePublish(int $code, string $employee, int $now, bool $authorized = false): void
  {
    $data = PropertyChecks::read($this->entry->savedValues($code));
    $found = PropertyChecks::evaluate($data, $this->context($data, $code, false));
    if ($authorized) $found = array_values(array_filter($found, static fn(array $check): bool => $check['nivel'] === PropertyChecks::FIX));
    $this->settle('publicar', 'publicar', $code, $found, [], '', $employee, $now);
  }

  /** Al ingresar un inmueble nuevo todavía no hay código: se anota después. @param array<string,mixed> $input */
  public function afterEntry(int $code, array $input, string $employee, int $now): void
  {
    try {
      $data = PropertyChecks::read($input);
      $found = PropertyChecks::evaluate($data, $this->context($data, $code, false));
      $this->settle('guardar', 'ingresar', $code, $found, $this->answers($found, $input), (string) (is_scalar($input['request_id'] ?? null) ? $input['request_id'] : ''), $employee, $now);
    } catch (\Throwable $error) {
      error_log('[inmueble:revision] ' . $error->getMessage());
    }
  }

  /**
   * @param list<array<string,mixed>> $found @param array<string,array{valor:string,motivo:string}> $answers
   */
  private function settle(string $moment, string $operation, int $code, array $found, array $answers, string $token, string $employee, int $now): void
  {
    $previous = $this->confirmed((string) $code);
    $open = [];
    foreach ($found as $check) {
      if ($check['nivel'] === PropertyChecks::CONFIRM && (isset($answers[$check['codigo']]) || isset($previous[$check['codigo'] . '|' . $check['valor']]))) continue;
      $open[] = $check;
    }
    $stops = in_array($operation, self::PUBLIC_OPERATIONS, true) && $open !== [];
    $this->record(['codigo' => (string) $code, 'operacion' => $operation, 'momento' => $moment, 'bloqueado' => $stops ? 1 : 0, 'token' => mb_substr($token, 0, 40), 'id_empleado' => $employee, 'fecha' => $now,
      'version' => (int) PropertyChecks::rules()['version'],
      'avisos' => json_encode(array_map(static fn(array $check): array => array_intersect_key($check, array_flip(['codigo', 'nivel', 'campos', 'valor', 'texto'])), $found), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
      'respuestas' => $answers === [] ? '' : json_encode($answers, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    if (!$stops) return;
    $fix = count(array_filter($open, static fn(array $check): bool => $check['nivel'] === PropertyChecks::FIX));
    $confirm = count($open) - $fix;
    $parts = [];
    if ($fix > 0) $parts[] = $fix === 1 ? 'un dato por corregir' : $fix . ' datos por corregir';
    if ($confirm > 0) $parts[] = $confirm === 1 ? 'uno por confirmar' : $confirm . ' por confirmar';
    throw new PropertyChecksRequired('El inmueble no se ' . ($operation === 'publicar' ? 'publicó' : 'actualizó') . ': hay ' . implode(' y ', $parts) . '. ' . $open[0]['texto'], $open);
  }

  /**
   * Lo que se confirmó en el formulario: vale para el valor que la persona vio, con su motivo.
   * @param list<array<string,mixed>> $found @param array<string,mixed> $input
   * @return array<string,array{valor:string,motivo:string}>
   */
  private function answers(array $found, array $input): array
  {
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim(strip_tags((string) $input[$key])) : '';
    $out = [];
    foreach ($found as $check) {
      $code = $check['codigo'];
      if ($check['nivel'] !== PropertyChecks::CONFIRM || $text('rv_ok_' . $code) !== '1' || $text('rv_valor_' . $code) !== $check['valor']) continue;
      $reason = mb_substr($text('rv_por_' . $code), 0, self::MAX_NOTE, 'UTF-8');
      if (mb_strlen($reason, 'UTF-8') < 4) continue;
      $out[$code] = ['valor' => $check['valor'], 'motivo' => $reason];
    }
    return $out;
  }

  /** @return array<string,string> regla|valor => motivo, de lo que ya se confirmó en este inmueble */
  private function confirmed(string $code): array
  {
    if ((int) $code <= 0) return [];
    $this->install();
    $out = [];
    foreach ($this->db->getResults('SELECT `respuestas` FROM `' . $this->table() . "` WHERE `codigo` = ? AND `respuestas` <> '' ORDER BY `id`", [$code]) as $row) {
      foreach ((array) json_decode((string) $row['respuestas'], true) as $rule => $answer) if (is_array($answer)) $out[$rule . '|' . ($answer['valor'] ?? '')] = (string) ($answer['motivo'] ?? '');
    }
    return $out;
  }

  /**
   * @param array<string,mixed> $data @return array<string,mixed> Para PropertyChecks::evaluate
   */
  private function context(array $data, int $code, bool $withBefore): array
  {
    $out = ['iguales' => $this->same($data, $code)];
    if ($withBefore && $code > 0) $out['antes'] = PropertyChecks::read($this->entry->savedValues($code));
    $cities = [];
    $default = null;
    foreach ($this->entry->options()['barrio'] ?? [] as $choice) {
      if (($choice['ciudad'] ?? '') !== $data['ciudad']) continue;
      $cities[] = (string) $choice['value'];
      if ($choice['value'] === $data['barrio']) $default = $choice;
    }
    $out['barrios'] = $cities;
    if ($data['latitud'] !== '' || $data['longitud'] !== '') $out['punto'] = $this->point($data, $default);
    return $out;
  }

  /** @param array<string,mixed> $data @param array<string,mixed>|null $catalog El barrio del catálogo, con su punto por defecto @return array{fuera:bool,km:float,barrio:string} */
  private function point(array $data, ?array $catalog): array
  {
    [$lat, $lng] = PropertyMapService::coordinates($data['latitud'], $data['longitud']);
    if ($lat === null || $lng === null) return ['fuera' => true, 'km' => 0.0, 'barrio' => ''];
    // El punto que el formulario puso solo, el del catálogo, no es un error de quien llena.
    [$sameLat, $sameLng] = $catalog === null ? [null, null] : PropertyMapService::coordinates($catalog['latitud'] ?? '', $catalog['longitud'] ?? '');
    if ($sameLat !== null && abs($sameLat - $lat) < 0.0002 && abs((float) $sameLng - $lng) < 0.0002) return ['fuera' => false, 'km' => 0.0, 'barrio' => ''];
    try {
      $map = $this->map ??= new PropertyMapService($this->db);
      $home = $map->byName((string) $data['barrio']);
      return ['fuera' => false, 'km' => $home === '' ? 0.0 : $map->distance($home, $lat, $lng), 'barrio' => $map->name($map->locate($lat, $lng))];
    } catch (\Throwable $error) {
      error_log('[inmueble:revision] mapa: ' . $error->getMessage());
      return ['fuera' => false, 'km' => 0.0, 'barrio' => ''];
    }
  }

  /** Otros inmuebles con la misma matrícula o la misma dirección física. @param array<string,mixed> $data @return list<array{codigo:string,motivo:string,estado:string}> */
  private function same(array $data, int $code): array
  {
    $out = [];
    $table = $this->db->table('jet_cct_inmuebles');
    try {
      $plate = (string) preg_replace('/[\s.\-]+/', '', mb_strtoupper((string) $data['matricula'], 'UTF-8'));
      if (preg_match_all('/\d/', $plate) >= 5) {
        // La matrícula se guarda en la ficha web (meta matricula).
        $meta = $this->db->table('postmeta');
        foreach ($this->db->getResults("SELECT `post_id` AS codigo FROM `{$meta}` WHERE `meta_key` = 'matricula' AND REPLACE(REPLACE(REPLACE(UPPER(`meta_value`), ' ', ''), '.', ''), '-', '') = ? AND `post_id` <> ? ORDER BY `post_id` DESC LIMIT 1", [$plate, $code]) as $row) {
          $state = $this->db->getVar("SELECT `estado` FROM `{$table}` WHERE `codigo` = ? LIMIT 1", [(string) $row['codigo']]);
          if ($state === null) continue;
          $row['estado'] = $state;
          $out[] = ['codigo' => trim((string) $row['codigo']), 'motivo' => 'matricula', 'estado' => trim((string) $row['estado'])];
        }
      }
      $address = trim((string) $data['direccion']);
      if ($out === [] && mb_strlen($address, 'UTF-8') >= 10 && preg_match('/\d/', $address) === 1) {
        foreach ($this->db->getResults("SELECT `codigo`, `estado` FROM `{$table}` WHERE LOWER(TRIM(`direccion_fisica`)) = LOWER(?) AND TRIM(`barrio`) = ? AND `codigo` <> ? ORDER BY `_ID` DESC LIMIT 2", [$address, (string) $data['barrio'], (string) $code]) as $row) $out[] = ['codigo' => trim((string) $row['codigo']), 'motivo' => 'direccion', 'estado' => trim((string) $row['estado'])];
      }
    } catch (\Throwable $error) {
      error_log('[inmueble:revision] repetidos: ' . $error->getMessage());
    }
    // Una regla por motivo: el primero basta para que la persona lo mire.
    return array_slice($out, 0, 1);
  }

  /** @param array<string,mixed> $row */
  private function record(array $row): void
  {
    // Si no se puede anotar, el inmueble se guarda igual.
    try {
      $this->install();
      $this->db->insert($this->table(), $row);
    } catch (\Throwable $error) {
      error_log('[inmueble:revision] ' . $error->getMessage());
    }
  }

  private function table(): string
  {
    return $this->db->table('scm_property_checks');
  }

  /** Crea la tabla. Se llama antes de abrir una transacción: en MySQL un CREATE TABLE confirma lo que esté abierto. */
  public function install(): void
  {
    if ($this->ready) return;
    $pdo = $this->db->pdo();
    $mysql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    if (!$mysql || !$this->db->getVar('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$this->table()])) {
      if ($mysql && $pdo->inTransaction()) return;
      $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
      $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $this->table() . "` (`id` {$key}, `codigo` VARCHAR(20) NOT NULL, `operacion` VARCHAR(12) NOT NULL, `momento` VARCHAR(10) NOT NULL, `bloqueado` TINYINT NOT NULL DEFAULT 0, `token` VARCHAR(40) NOT NULL DEFAULT '',"
        . ' `version` INT NOT NULL DEFAULT 1, `avisos` TEXT NOT NULL, `respuestas` TEXT NOT NULL, `id_empleado` VARCHAR(40) NOT NULL DEFAULT \'\', `fecha` BIGINT NOT NULL DEFAULT 0' . ($mysql ? ', KEY scm_property_checks_code (codigo, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    }
    $this->ready = true;
  }
}
