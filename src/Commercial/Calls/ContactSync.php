<?php

declare(strict_types=1);

namespace SCM\Commercial\Calls;

use SCM\Commercial\CommercialTicketsRepository;
use SCM\Commercial\TaskTouch;
use SCM\Core\Database;
use SCM\Precaptacion\Repository as ColumnsReader;

/**
 * Corrección de los datos del cliente (nombre, correo, celular, país) mal registrados: lo que se corrige en la llamada pasa
 * a su tarea y lo que se corrige en la tarea pasa a su llamada, y en los dos casos a la ficha del cliente
 * (`jet_cct_clientes`). Solo viaja lo que cambió, así un dato que la tarea ajustó a propósito no se pisa.
 *
 * La ficha del cliente se corrige cuando es de esta persona: si el celular no cambió (es el mismo contacto) o si la ficha
 * nació de esta llamada. Si el celular estaba mal y la ficha era de otra persona (ese otro celular), no se toca: la tarea
 * y la llamada pasan a la ficha del celular correcto, que se crea si no existe.
 */
final class ContactSync
{
  public const LABELS = ['nombre' => 'Nombre del cliente', 'correo' => 'Correo del cliente', 'celular' => 'Celular del cliente', 'indicativo' => 'País del cliente'];
  private const CALL = ['nombre' => 'cliente', 'correo' => 'email', 'celular' => 'celular', 'indicativo' => 'indicativo'];
  public const TASK_COLUMNS = ['nombre' => 'solicitante', 'correo' => 'correo_solicitante', 'celular' => 'celular_solicitante', 'indicativo' => 'indicativo'];
  private const CLIENT = ['nombre' => 'nombre', 'correo' => 'correo', 'celular' => 'celular', 'indicativo' => 'indicativo'];

  private Database $db;
  private CommercialCallsRepository $calls;
  private ColumnsReader $columns;

  public function __construct(Database $db)
  {
    $this->db = $db;
    $this->calls = new CommercialCallsRepository($db);
    $this->columns = new ColumnsReader($db);
  }

  /** @param array<string,mixed> $call @return array<string,string> */
  public static function fromCall(array $call): array
  {
    return self::pick($call, self::CALL);
  }

  /** @param array<string,mixed> $task @return array<string,string> */
  public static function fromTask(array $task): array
  {
    return self::pick($task, self::TASK_COLUMNS);
  }

  /**
   * Datos del cliente escritos en el formulario de la tarea, validados como en la llamada. Un correo o país vacío solo se
   * acepta si ya estaba vacío (tareas antiguas).
   * @param array<string,mixed> $input Claves del formulario de la tarea (solicitante, correo_solicitante…).
   * @param array<string,string> $current
   * @return array<string,string>
   */
  public static function validatedTaskInput(array $input, array $current): array
  {
    $text = static fn(string $key, int $max = 190): string => is_scalar($input[$key] ?? null) ? mb_substr(trim(strip_tags((string) $input[$key])), 0, $max) : '';
    $contact = $current;
    if (array_key_exists('solicitante', $input)) {
      $contact['nombre'] = $text('solicitante');
      if ($contact['nombre'] === '') {
        throw new \InvalidArgumentException('Escribe el nombre del cliente.');
      }
    }
    if (array_key_exists('correo_solicitante', $input)) {
      $contact['correo'] = $text('correo_solicitante');
      if ($contact['correo'] === '' ? $current['correo'] !== '' : filter_var($contact['correo'], FILTER_VALIDATE_EMAIL) === false) {
        throw new \InvalidArgumentException('Escribe un correo válido para el cliente.');
      }
    }
    if (array_key_exists('celular_solicitante', $input)) {
      $contact['celular'] = CommercialCallsRepository::digits($text('celular_solicitante'));
      if (strlen($contact['celular']) < 7 || strlen($contact['celular']) > 15) {
        throw new \InvalidArgumentException('Escribe el celular del cliente sin indicativo (solo números).');
      }
    }
    if (array_key_exists('indicativo', $input)) {
      $contact['indicativo'] = CommercialCallsRepository::digits($text('indicativo'));
      if ($contact['indicativo'] === '' && $current['indicativo'] !== '') {
        throw new \InvalidArgumentException('Selecciona el país del cliente.');
      }
    }
    return $contact;
  }

  /**
   * Lo que cambió, para la nota del historial ("Correo del cliente: "a" → "b"").
   * @param array<string,string> $before
   * @param array<string,string> $after
   * @return list<string>
   */
  public static function changes(array $before, array $after): array
  {
    $out = [];
    foreach (self::changed($before, $after) as $key) {
      $shown = static fn(string $text): string => $text === '' ? '-' : $text;
      $out[] = self::LABELS[$key] . ': "' . $shown($before[$key] ?? '') . '" → "' . $shown($after[$key] ?? '') . '"';
    }
    return $out;
  }

  /** @param array<string,string> $before @param array<string,string> $after @return list<string> */
  public static function changed(array $before, array $after): array
  {
    $keys = [];
    foreach (array_keys(self::LABELS) as $key) {
      if (trim((string) ($before[$key] ?? '')) !== trim((string) ($after[$key] ?? ''))) {
        $keys[] = $key;
      }
    }
    return $keys;
  }

  /**
   * Lleva la corrección a la llamada o a la tarea que no la originó y a la ficha del cliente. Lo llama quien ya guardó su
   * propio registro, dentro de su transacción.
   * @param 'call'|'task' $origin
   * @param array<string,string> $before
   * @param array<string,string> $after
   * @return list<string> Qué más quedó corregido ("la tarea #5", "la ficha del cliente"), para avisarle a la persona.
   */
  public function propagate(string $origin, int $callId, int $taskId, array $before, array $after, string $me): array
  {
    $keys = self::changed($before, $after);
    if ($keys === []) {
      return [];
    }
    $call = $callId > 0 ? $this->calls->find($callId) : null;
    $task = $taskId > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$taskId]) : null;
    $done = [];
    $now = date('Y-m-d H:i:s');
    if ($origin === 'task' && is_array($call)) {
      $this->calls->update($callId, self::mapped($after, $keys, self::CALL) + ['cct_modified' => $now]);
      $done[] = 'la llamada #' . $callId;
    }
    if ($origin === 'call' && is_array($task)) {
      $this->updateTask($taskId, self::mapped($after, $keys, self::TASK_COLUMNS) + TaskTouch::stamp());
      (new CommercialTicketsRepository($this->db))->addInternalNote($taskId, "Datos del cliente corregidos desde la llamada #{$callId}:\n" . implode("\n", self::changes($before, $after)));
      $done[] = 'la tarea #' . $taskId;
    }
    $client = $this->client($call, $task, $before, $after, $keys, $me);
    if ($client['updated']) {
      $done[] = 'la ficha del cliente';
    }
    if ($client['id'] > 0 && $client['id'] !== $client['previous']) {
      if (is_array($call)) {
        $this->calls->update($callId, ['id_cliente' => (string) $client['id']]);
      }
      if (is_array($task)) {
        $this->updateTask($taskId, ['id_cliente' => (string) $client['id'], 'id_solicitante' => (string) $client['id']]);
      }
      $done[] = 'el cliente quedó con la ficha de su celular correcto';
    }
    return $done;
  }

  /**
   * @param array<string,mixed>|null $call
   * @param array<string,mixed>|null $task
   * @param array<string,string> $before
   * @param array<string,string> $after
   * @param list<string> $keys
   * @return array{id:int,previous:int,updated:bool}
   */
  private function client(?array $call, ?array $task, array $before, array $after, array $keys, string $me): array
  {
    if ($this->columns->columns('jet_cct_clientes') === []) {
      return ['id' => 0, 'previous' => 0, 'updated' => false];
    }
    $linked = 0;
    foreach ([[$task, 'id_cliente'], [$task, 'id_solicitante'], [$call, 'id_cliente']] as [$row, $column]) {
      $linked = $linked > 0 ? $linked : (is_array($row) ? (int) ($row[$column] ?? 0) : 0);
    }
    $previous = $linked;
    $oldDigits = CommercialCallsRepository::digits($before['celular'] ?? '');
    $newDigits = CommercialCallsRepository::digits($after['celular'] ?? '');
    $linked = $linked > 0 ? $linked : $this->calls->clientId($oldDigits);
    $row = $linked > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_clientes') . '` WHERE `_ID` = ?', [$linked]) : null;
    $phoneChanged = in_array('celular', $keys, true);
    $callId = is_array($call) ? (int) $call['_ID'] : 0;
    // La ficha es de esta persona si el celular es el mismo o si nació de esta llamada.
    $owned = is_array($row) && (!$phoneChanged || ($callId > 0 && trim((string) ($row['id_cliente'] ?? '')) === (string) $callId));
    $other = $phoneChanged ? $this->calls->clientId($newDigits) : 0;
    if ($owned && ($other === 0 || $other === $linked)) {
      $fields = self::mapped($after, $keys, self::CLIENT);
      if ($fields !== []) {
        $this->db->update($this->db->table('jet_cct_clientes'), $this->existing('jet_cct_clientes', $fields + ['cct_modified' => date('Y-m-d H:i:s')]), ['_ID' => $linked]);
      }
      return ['id' => $linked, 'previous' => $previous, 'updated' => $fields !== []];
    }
    if (!$phoneChanged) {
      return ['id' => $linked, 'previous' => $previous, 'updated' => false];
    }
    if ($other > 0) {
      return ['id' => $other, 'previous' => $previous, 'updated' => false];
    }
    if (!is_array($row)) {
      return ['id' => 0, 'previous' => $previous, 'updated' => false];
    }
    // El celular era de otra persona que ya tenía ficha: este cliente tiene la suya, con el mismo tipo.
    $now = date('Y-m-d H:i:s');
    $created = $this->calls->insertClient([
      'cct_status' => 'publish', 'cct_author_id' => $me, 'cct_created' => $now, 'cct_modified' => $now,
      'nombre' => $after['nombre'] ?? '', 'celular' => $newDigits, 'correo' => $after['correo'] ?? '', 'indicativo' => $after['indicativo'] ?? '',
      'tipo_cliente' => (string) ($row['tipo_cliente'] ?? ''), 'id_cliente' => $callId > 0 ? (string) $callId : '',
    ]);
    return ['id' => $created, 'previous' => $previous, 'updated' => false];
  }

  /** @param array<string,mixed> $data */
  private function updateTask(int $taskId, array $data): void
  {
    $data = $this->existing('jet_cct_tickets', $data);
    if ($data !== []) {
      $this->db->update($this->db->table('jet_cct_tickets'), $data, ['_ID' => $taskId]);
    }
  }

  /**
   * @param array<string,mixed> $data
   * @return array<string,mixed>
   */
  private function existing(string $table, array $data): array
  {
    return array_intersect_key($data, array_flip($this->columns->columns($table)));
  }

  /**
   * @param array<string,string> $contact
   * @param list<string> $keys
   * @param array<string,string> $map
   * @return array<string,string>
   */
  private static function mapped(array $contact, array $keys, array $map): array
  {
    $out = [];
    foreach ($keys as $key) {
      $out[$map[$key]] = (string) ($contact[$key] ?? '');
    }
    return $out;
  }

  /**
   * @param array<string,mixed> $row
   * @param array<string,string> $map
   * @return array<string,string>
   */
  private static function pick(array $row, array $map): array
  {
    $out = [];
    foreach ($map as $key => $column) {
      $value = trim((string) ($row[$column] ?? ''));
      $out[$key] = $key === 'celular' || $key === 'indicativo' ? CommercialCallsRepository::digits($value) : $value;
    }
    return $out;
  }
}
