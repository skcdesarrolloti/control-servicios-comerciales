<?php

declare(strict_types=1);

namespace SCM\Commercial\Captation;

use SCM\Commercial\TaskTouch;
use SCM\Core\Database;

/**
 * Con qué termina una tarea de captación: Captado y Recaptado necesitan el inmueble publicado (y que sea nuevo o recaptado,
 * porque la meta solo cuenta las captaciones nuevas), y Duplicado y Trasladado, el número de la otra tarea. Publicar desde
 * el panel ya cierra la tarea con su inmueble; esto es para los cierres a mano.
 */
final class CaptationClosing
{
  /** Resultado => tipo de captación del inmueble. */
  public const WITH_PROPERTY = ['Captado' => 'nueva', 'Recaptado' => 'recaptacion'];
  public const LINKED = ['Duplicado', 'Trasladado'];
  public const MIN_NEXT = 5;
  private const COLUMNS = '`_ID`, TRIM(CAST(`codigo` AS CHAR)) AS `codigo`, `estado`, `tipo_captacion`, `fecha_publicacion`, `fecha_captacion`, `id_funcionario`, `id_ticket`';

  public function __construct(private Database $db)
  {
  }

  /**
   * Inmuebles ligados a cada tarea, por cualquiera de los lugares donde queda guardado (los mismos de Reportes,
   * VinculoTareaInmueble).
   * @param list<int> $tasks
   * @return array<int,array<string,array<string,mixed>>> tarea => código => inmueble
   */
  public function linked(array $tasks): array
  {
    if ($tasks === []) {
      return [];
    }
    // Por pasos y no con JOIN: esas columnas son de texto con distinta codificación y MySQL no las deja comparar entre sí.
    $codes = [];
    $keys = [];
    foreach (array_chunk(array_map('intval', $tasks), 400) as $ids) {
      $marks = implode(',', array_fill(0, count($ids), '?'));
      $texts = array_map('strval', $ids);
      $sources = [
        ['SELECT `id_ticket` AS `tarea`, `codigo` FROM `' . $this->db->table('jet_cct_inmuebles') . "` WHERE `id_ticket` IN ({$marks})", $texts],
        ['SELECT `meta_value` AS `tarea`, `post_id` AS `codigo` FROM `' . $this->db->table('postmeta') . "` WHERE `meta_key` = 'id-ticket' AND `meta_value` IN ({$marks})", $texts],
        ['SELECT `id_ticket` AS `tarea`, `id_inmueble` AS `codigo` FROM `' . $this->db->table('jet_cct_historial_del_inmueble') . "` WHERE `id_ticket` IN ({$marks}) AND `tipo_reporte` IN ('Captacion', 'Captación', 'Codigo adelantado', 'Código adelantado')", $texts],
      ];
      foreach ($sources as [$sql, $args]) {
        foreach ($this->db->getResults($sql, $args) as $row) if ((int) $row['codigo'] > 0) $codes[trim((string) $row['codigo'])][(int) $row['tarea']] = true;
      }
      foreach ($this->db->getResults('SELECT `_ID`, `id_inmueble_data` FROM `' . $this->db->table('jet_cct_tickets') . "` WHERE `_ID` IN ({$marks}) AND TRIM(COALESCE(`id_inmueble_data`, '')) NOT IN ('', '0')", $ids) as $row) {
        $keys[(int) $row['id_inmueble_data']][(int) $row['_ID']] = true;
      }
    }
    unset($keys[0]);
    $out = [];
    foreach ([['codigo', $codes], ['_ID', $keys]] as [$column, $pairs]) {
      foreach (array_chunk(array_keys($pairs), 400) as $values) {
        $rows = $this->db->getResults('SELECT ' . self::COLUMNS . ' FROM `' . $this->db->table('jet_cct_inmuebles') . "` WHERE `{$column}` IN (" . implode(',', array_fill(0, count($values), '?')) . ')', $column === '_ID' ? $values : array_map('strval', $values));
        foreach ($rows as $row) foreach (array_keys($pairs[$column === '_ID' ? (int) $row['_ID'] : (string) $row['codigo']] ?? []) as $task) $out[$task][(string) $row['codigo']] = $row;
      }
    }
    return $out;
  }

  /** @return array<string,mixed>|null La ficha del inmueble (si el código está repetido, la publicada). */
  public function property(string $code): ?array
  {
    $code = trim(ltrim(trim($code), '#'));
    return preg_match('/^\d{1,10}$/D', $code) !== 1 ? null : $this->db->getRow(
      'SELECT ' . self::COLUMNS . ' FROM `' . $this->db->table('jet_cct_inmuebles')
      . "` WHERE `codigo` = ? ORDER BY CASE WHEN `estado` = 'Publico' THEN 0 ELSE 1 END, `_ID` DESC LIMIT 1", [$code]);
  }

  /** nueva, recaptacion o '' si la ficha no lo dice. Una recaptación hecha desde la tarea manda sobre la ficha. @param array<string,mixed> $property */
  public function kind(array $property, int $task): string
  {
    if ($this->db->getVar('SELECT 1 FROM `' . $this->db->table('jet_cct_recaptaciones') . '` WHERE `id_inmueble` = ? AND `id_ticket` = ? LIMIT 1', [(string) $property['codigo'], (string) $task]) !== null) {
      return 'recaptacion';
    }
    $type = mb_strtolower(trim((string) ($property['tipo_captacion'] ?? '')), 'UTF-8');
    return str_starts_with($type, 'recapt') ? 'recaptacion' : ($type === 'nueva' ? 'nueva' : '');
  }

  /** Cómo se cierra la tarea que captó este inmueble. @param array<string,mixed> $property */
  public function resultFor(array $property, int $task): string
  {
    return $this->kind($property, $task) === 'recaptacion' ? 'Recaptado' : 'Captado';
  }

  /**
   * Lo que falta para cerrar con ese resultado. No escribe nada.
   * @param array<string,mixed> $task
   * @param array<string,mixed> $input codigo_inmueble, tarea_relacionada
   * @return array{estado:string,inmueble:array<string,mixed>|null,tipo:string,tarea_relacionada:int,nota:string}
   * @throws \InvalidArgumentException Con lo que hay que corregir.
   */
  public function prepare(array $task, string $status, array $input): array
  {
    $id = (int) ($task['_ID'] ?? 0);
    $plan = ['estado' => $status, 'inmueble' => null, 'tipo' => '', 'tarea_relacionada' => 0, 'nota' => ''];
    if (isset(self::WITH_PROPERTY[$status])) {
      $code = is_scalar($input['codigo_inmueble'] ?? null) ? trim((string) $input['codigo_inmueble']) : '';
      if ($code === '') {
        $code = (string) (array_key_first($this->linked([$id])[$id] ?? []) ?? '');
      }
      if ($code === '') {
        throw new \InvalidArgumentException('Escribe el código del inmueble que se captó. Si no se captó ninguno, elige otro resultado.');
      }
      $property = $this->checkProperty($code, $id);
      $kind = $this->kind($property, $id);
      if ($kind !== '' && $kind !== self::WITH_PROPERTY[$status]) {
        throw new \InvalidArgumentException($kind === 'recaptacion'
          ? 'El inmueble #' . $property['codigo'] . ' es una recaptación: ciérrala como Recaptado. La meta solo cuenta las captaciones nuevas.'
          : 'El inmueble #' . $property['codigo'] . ' es una captación nueva: ciérrala como Captado.');
      }
      return ['inmueble' => $property, 'tipo' => self::WITH_PROPERTY[$status], 'nota' => 'Inmueble captado: #' . $property['codigo'] . ($status === 'Recaptado' ? ' (recaptación)' : '')] + $plan;
    }
    if (in_array($status, self::LINKED, true)) {
      $other = $this->otherTask($id, $input['tarea_relacionada'] ?? '', $status === 'Duplicado');
      return ['tarea_relacionada' => $other, 'nota' => ($status === 'Duplicado' ? 'Es la misma captación de la tarea #' : 'Sigue en la tarea #') . $other] + $plan;
    }
    return $plan;
  }

  /**
   * El inmueble existe, ya se publicó y ninguna otra tarea lo captó.
   * @return array<string,mixed>
   */
  public function checkProperty(string $code, int $task): array
  {
    $property = $this->property($code);
    if ($property === null) {
      throw new \InvalidArgumentException('No existe un inmueble con el código ' . trim($code) . '.');
    }
    if (!self::published($property)) {
      throw new \InvalidArgumentException('El inmueble #' . $property['codigo'] . ' todavía no se ha publicado. Al publicarlo, la tarea se cierra sola.');
    }
    $owner = (int) ($property['id_ticket'] ?? 0);
    if ($owner > 0 && $owner !== $task && $this->kind($property, $task) !== 'recaptacion') {
      $other = $this->db->getRow('SELECT `_ID`, `tema_ayuda` FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$owner]);
      if ($other !== null && CaptationTrial::isCaptation($other)) {
        throw new \InvalidArgumentException('El inmueble #' . $property['codigo'] . ' ya se captó en la tarea #' . $owner . '. Si es la misma captación, ciérrala como Duplicado e indica esa tarea.');
      }
    }
    return $property;
  }

  /** El número de la otra tarea, si sirve: existe, no es esta y, en un duplicado, también es de captación y no es a su vez copia de esta. */
  public function otherTask(int $task, mixed $value, bool $original): int
  {
    $other = is_scalar($value) ? (int) preg_replace('/\D+/', '', (string) $value) : 0;
    $row = $other > 0 && $other !== $task ? $this->db->getRow('SELECT `_ID`, `tema_ayuda` FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$other]) : null;
    if ($row === null) {
      throw new \InvalidArgumentException('Escribe el número de la ' . ($original ? 'tarea original' : 'tarea donde sigue') . ' (debe existir y no ser esta).');
    }
    if ($original && !CaptationTrial::isCaptation($row)) {
      throw new \InvalidArgumentException('La tarea #' . $other . ' no es de captación. Escribe el número de la captación original.');
    }
    if ($original && in_array($task, $this->relatedTasks([$other]), true)) {
      throw new \InvalidArgumentException('La tarea #' . $other . ' ya quedó como duplicada de esta: esta es la original.');
    }
    return $other;
  }

  /** La otra tarea de cada duplicado o traslado. @param list<int> $tasks @return array<int,int> */
  public function relatedTasks(array $tasks): array
  {
    $table = CaptationTables::name($this->db, CaptationTables::LOG);
    $out = [];
    foreach (array_chunk($tasks, 400) as $ids) {
      foreach ($this->db->getResults("SELECT `id_tarea`, `tarea_relacionada` FROM `{$table}` WHERE `tarea_relacionada` > 0 AND `id_tarea` IN (" . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY `id`', $ids) as $row) {
        $out[(int) $row['id_tarea']] = (int) $row['tarea_relacionada'];
      }
    }
    return $out;
  }

  /**
   * Guarda con qué se cerró y liga el inmueble.
   * @param array<string,mixed> $task
   * @param array{estado:string,inmueble:array<string,mixed>|null,tipo:string,tarea_relacionada:int,nota:string} $plan
   */
  public function record(array $task, array $plan, string $author, int $now): void
  {
    if ($plan['inmueble'] === null && $plan['tarea_relacionada'] === 0) {
      return;
    }
    if ($plan['inmueble'] !== null) {
      $this->link($task, $plan['inmueble'], $now);
    }
    $this->db->insert(CaptationTables::name($this->db, CaptationTables::LOG), ['id_tarea' => (int) $task['_ID'], 'accion' => 'cierre', 'estado' => $plan['estado'], 'codigo' => (string) ($plan['inmueble']['codigo'] ?? ''),
      'tipo' => $plan['tipo'], 'tarea_relacionada' => $plan['tarea_relacionada'], 'autor' => $author, 'fecha' => $now]);
  }

  /**
   * Liga el inmueble a la tarea, sin quitar un vínculo que ya hubiera en ninguno de los dos.
   * @param array<string,mixed> $task
   * @param array<string,mixed> $property
   */
  private function link(array $task, array $property, int $now): void
  {
    $id = (int) $task['_ID'];
    $empty = static fn(mixed $value): bool => in_array(trim((string) $value), ['', '0'], true);
    $tickets = $this->db->table('jet_cct_tickets');
    if ($empty($task['id_inmueble_data'] ?? '')) {
      $this->db->update($tickets, ['id_inmueble' => (string) $property['codigo'], 'id_inmueble_data' => (string) $property['_ID']] + TaskTouch::stamp($now), ['_ID' => $id]);
    }
    if (!$empty($property['id_ticket'] ?? '')) {
      return;
    }
    $this->db->update($this->db->table('jet_cct_inmuebles'), ['id_ticket' => (string) $id], ['_ID' => (int) $property['_ID']]);
    $meta = $this->db->table('postmeta');
    $row = $this->db->getRow("SELECT `meta_id`, `meta_value` FROM `{$meta}` WHERE `post_id` = ? AND `meta_key` = 'id-ticket' LIMIT 1", [(int) $property['codigo']]);
    if ($row === null) {
      $this->db->insert($meta, ['post_id' => (int) $property['codigo'], 'meta_key' => 'id-ticket', 'meta_value' => (string) $id]);
    } elseif ($empty($row['meta_value'])) {
      $this->db->update($meta, ['meta_value' => (string) $id], ['meta_id' => (int) $row['meta_id']]);
    }
  }

  /** Lo que se hará al retomar una captación postergada. */
  public static function nextStep(mixed $value): string
  {
    $text = is_scalar($value) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags(stripslashes((string) $value)))), 0, 200) : '';
    if (mb_strlen($text) < self::MIN_NEXT) {
      throw new \InvalidArgumentException('Escribe qué vas a hacer cuando retomes la tarea.');
    }
    return $text;
  }

  public function recordPause(int $task, string $next, int $resume, string $author, int $now): void
  {
    $this->db->insert(CaptationTables::name($this->db, CaptationTables::LOG), ['id_tarea' => $task, 'accion' => 'postergacion', 'estado' => 'Postergado', 'proxima_accion' => $next, 'fecha_retomar' => $resume, 'autor' => $author, 'fecha' => $now]);
  }

  /** Si el inmueble ya se publicó (aunque después se haya arrendado o retirado). @param array<string,mixed> $property */
  public static function published(array $property): bool
  {
    return (int) ($property['fecha_publicacion'] ?? 0) > 0 && !in_array(trim((string) ($property['estado'] ?? '')), ['Codigo adelantado', 'Código adelantado', 'Por publicar'], true);
  }
}
