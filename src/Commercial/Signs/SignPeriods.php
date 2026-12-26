<?php

declare(strict_types=1);

namespace SCM\Commercial\Signs;

use SCM\Commercial\Routes\RouteCatalog;
use SCM\Commercial\Tools\PropertyMapService;
use SCM\Commercial\Tools\RentabilityCalculator;
use SCM\Core\Database;

/**
 * Cuánto tiempo estuvo puesto cada aviso en fachada (wp_scm_sign_periods): una fila por tramo, con la ruta, el barrio y el
 * negocio que tenía en ese tiempo. Un traslado de ruta abre otro tramo y no cambia lo de antes. Los tramos de un inmueble nunca
 * se cruzan: sus días se pueden sumar.
 *
 *  - ciclo: el mismo aviso físico. Un retoque no lo reinicia; una instalación nueva después de retirarlo, sí.
 *  - inicio: instalado, reactivado (el inmueble volvió a publicarse) o cambio (de ruta, barrio o negocio).
 *  - fin: retirado (no lo quiere, se arrendó o se vendió), suspendido (dejó de estar publicado y puede volver) o cambio.
 *  - desde_fiable y hasta_fiable: 0 si no se sabe el día. Antes de esa fecha no se inventa nada.
 *
 * Lo de antes se arma una sola vez con el registro de avisos (jet_cct_retoques) y las despublicaciones; desde ahí, sync() anota
 * lo que va cambiando. Reportes la va a leer: un cambio de columnas o de valores va en los dos.
 */
final class SignPeriods
{
  public const TABLE = 'scm_sign_periods';
  public const STARTS = ['instalado' => 'Instalado', 'reactivado' => 'Reactivado', 'cambio' => 'Continuó'];
  public const ENDS = ['retirado' => 'Retirado', 'suspendido' => 'Suspendido', 'cambio' => 'Pasó a otra ruta, barrio o negocio'];
  /** Con estos estados el aviso ya no promociona: se da por retirado. Con otro que no sea publicado, suspendido. */
  private const REMOVED = ['arrendado', 'vendido', 'desistido', 'ocupado', 'vetado'];
  private const COLUMNS = ['codigo', 'ciclo', 'desde', 'hasta', 'inicio', 'fin', 'desde_fiable', 'hasta_fiable', 'ruta', 'ruta_barrio', 'barrio', 'negocio', 'registro_desde', 'registro_hasta', 'detalle'];

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db)
  {
    $this->table = $db->table(self::TABLE);
  }

  // ------------------------------------------------------------ Guardar

  /** Arma lo que falta y anota lo que cambió. @return array{nuevos:int,abiertos:int,cerrados:int} nuevos = inmuebles que no tenían historial */
  public function sync(int $now): array
  {
    $this->ensureTable();
    $properties = $this->properties();
    $events = $this->events($now);
    $last = [];
    foreach ($this->db->getResults("SELECT * FROM `{$this->table}` ORDER BY id") as $row) $last[(string) $row['codigo']] = $row;
    $out = ['nuevos' => 0, 'abiertos' => 0, 'cerrados' => 0];
    $pdo = $this->db->pdo();
    $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
      foreach (array_unique(array_merge(array_map('strval', array_keys($properties)), array_map('strval', array_keys($events)))) as $code) {
        $property = $properties[$code] ?? null;
        if (!isset($last[$code])) {
          $rows = self::replay($code, $events[$code] ?? [], $property, $now);
          foreach ($rows as $row) $this->db->insert($this->table, $row);
          if ($rows !== []) $out['nuevos']++;
          continue;
        }
        $row = $last[$code];
        $active = $property !== null && $property['activo'];
        $open = (int) $row['hasta'] === 0;
        if ($open && !$active) {
          [$end, $sure, $sign] = self::endOf($events[$code] ?? [], (int) $row['desde'], $now);
          $this->close((int) $row['id'], $end, self::kindOfEnd($property), $sure, $sign, $property === null ? 'El inmueble ya no existe' : $property['estado']);
          $out['cerrados']++;
        } elseif (!$open && $active) {
          $this->db->insert($this->table, self::reopen($code, $row, $events[$code] ?? [], $property, $now));
          $out['abiertos']++;
        } elseif ($open && self::differs($row, $property)) {
          $this->close((int) $row['id'], $now, 'cambio', true, 0, '');
          $this->db->insert($this->table, self::segment($code, (int) $row['ciclo'], $now, 'cambio', true, $property, 0));
          $out['abiertos']++;
        }
      }
      if ($owns) $pdo->commit();
    } catch (\Throwable $error) {
      if ($owns) $pdo->rollBack();
      throw $error;
    }
    return $out;
  }

  /**
   * La historia de un inmueble que todavía no la tiene, con lo que quedó registrado.
   * @param list<array<string,mixed>> $events De events(), del más antiguo al más nuevo.
   * @param array<string,mixed>|null $property De properties()
   * @return list<array<string,mixed>>
   */
  public static function replay(string $code, array $events, ?array $property, int $now): array
  {
    $rows = [];
    $open = null;
    $cycle = 0;
    $seen = 0;
    foreach ($events as $event) {
      if ($event['tipo'] === 'puesto') {
        $here = ['ruta' => $event['ruta'], 'ruta_barrio' => '', 'barrio' => $event['barrio'], 'negocio' => $event['negocio']];
        if ($open === null) {
          $before = $rows !== [] ? $rows[count($rows) - 1] : null;
          $back = $before !== null && $before['fin'] === 'suspendido' && !$event['nuevo'];
          if (!$back) $cycle++;
          // Si lo primero que hay es un retoque, el aviso ya estaba puesto y no se sabe desde cuándo.
          $open = self::segment($code, $cycle, $event['fecha'], $back ? 'reactivado' : 'instalado', $event['nuevo'], $here, $event['id']);
        } elseif (self::differs($open, $here)) {
          $rows[] = ['hasta' => $event['fecha'], 'fin' => 'cambio', 'hasta_fiable' => 1] + $open;
          $open = self::segment($code, $cycle, $event['fecha'], 'cambio', true, array_filter($here, static fn(string $value): bool => $value !== '') + $open, $event['id']);
        }
        $seen = $event['fecha'];
      } elseif ($open !== null) {
        $rows[] = ['hasta' => $event['fecha'], 'fin' => $event['tipo'] === 'fuera' ? self::kindOfEnd(['estado' => $event['estado'], 'publicado' => false]) : 'retirado', 'hasta_fiable' => 1, 'registro_hasta' => $event['id'], 'detalle' => $event['estado']] + $open;
        $open = null;
      }
    }
    $active = $property !== null && $property['activo'];
    if ($open !== null && !$active) {
      // Ya no está y nadie anotó cuándo se quitó: llega hasta la última vez que alguien lo vio.
      $rows[] = ['hasta' => max($seen, (int) $open['desde'] + 1), 'fin' => self::kindOfEnd($property), 'hasta_fiable' => 0, 'detalle' => $property === null ? 'El inmueble ya no existe' : $property['estado']] + $open;
    } elseif ($open !== null) {
      if (self::differs($open, ['ruta_barrio' => ''] + $property)) {
        $rows[] = ['hasta' => $now, 'fin' => 'cambio', 'hasta_fiable' => 0] + $open;
        $rows[] = self::segment($code, $cycle, $now, 'cambio', false, $property, 0);
      } else {
        $rows[] = ['ruta_barrio' => $property['ruta_barrio'], 'ruta' => $property['ruta'], 'barrio' => $property['barrio'], 'negocio' => $property['negocio']] + $open;
      }
    } elseif ($active) {
      $rows[] = $rows !== [] ? self::reopen($code, $rows[count($rows) - 1], [], $property, $now)
        : self::segment($code, 1, $property['fecha_aviso'] ?: ($property['fecha_retoque'] ?: $now), 'instalado', $property['fecha_aviso'] > 0, $property, 0);
    }
    return $rows;
  }

  /** @param array<string,mixed> $before @param list<array<string,mixed>> $events @param array<string,mixed> $property @return array<string,mixed> */
  private static function reopen(string $code, array $before, array $events, array $property, int $now): array
  {
    $end = (int) $before['hasta'];
    $sign = null;
    foreach ($events as $event) if ($event['tipo'] === 'puesto' && $event['fecha'] > $end) $sign ??= $event;
    $date = $sign['fecha'] ?? 0;
    // Sin un aviso registrado después, cuenta desde que el inmueble volvió a publicarse.
    if ($date === 0) foreach (['fecha_aviso', 'publicacion'] as $key) if ($date === 0 && $property[$key] > $end && $property[$key] <= $now) $date = $property[$key];
    $back = $before['fin'] === 'suspendido' && !($sign['nuevo'] ?? false);
    return self::segment($code, (int) $before['ciclo'] + ($back ? 0 : 1), $date ?: max($now, $end), $back ? 'reactivado' : 'instalado', $date > 0, $property, (int) ($sign['id'] ?? 0));
  }

  /** @param array<string,mixed> $at ruta, ruta_barrio, barrio y negocio @return array<string,mixed> */
  private static function segment(string $code, int $cycle, int $from, string $start, bool $sure, array $at, int $sign): array
  {
    return ['codigo' => $code, 'ciclo' => $cycle, 'desde' => $from, 'hasta' => 0, 'inicio' => $start, 'fin' => '', 'desde_fiable' => $sure ? 1 : 0, 'hasta_fiable' => 0,
      'ruta' => (string) $at['ruta'], 'ruta_barrio' => (string) $at['ruta_barrio'], 'barrio' => (string) $at['barrio'], 'negocio' => (string) $at['negocio'], 'registro_desde' => $sign, 'registro_hasta' => 0, 'detalle' => ''];
  }

  /** Si cambió de ruta, de barrio o de negocio. Lo que no se sabía no cuenta como un cambio. @param array<string,mixed> $before @param array<string,mixed> $after */
  private static function differs(array $before, array $after): bool
  {
    foreach (['ruta', 'ruta_barrio', 'barrio', 'negocio'] as $key) {
      [$old, $new] = [PropertyMapService::normalize((string) $before[$key]), PropertyMapService::normalize((string) $after[$key])];
      if ($old !== '' && $new !== '' && $old !== $new) return true;
    }
    return false;
  }

  /** @param array<string,mixed>|null $property */
  private static function kindOfEnd(?array $property): string
  {
    // Publicado y sin aviso: el propietario ya no lo quiere o no se pegó.
    return $property === null || $property['publicado'] || in_array(PropertyMapService::normalize((string) $property['estado']), self::REMOVED, true) ? 'retirado' : 'suspendido';
  }

  /** Cuándo terminó, según lo registrado; si nadie lo anotó, ahora. @param list<array<string,mixed>> $events @return array{0:int,1:bool,2:int} */
  private static function endOf(array $events, int $from, int $now): array
  {
    foreach (array_reverse($events) as $event) if ($event['tipo'] !== 'puesto' && $event['fecha'] > $from) return [$event['fecha'], true, $event['tipo'] === 'fuera' ? 0 : $event['id']];
    return [$now, false, 0];
  }

  private function close(int $id, int $date, string $end, bool $sure, int $sign, string $detail): void
  {
    $this->db->update($this->table, ['hasta' => $date, 'fin' => $end, 'hasta_fiable' => $sure ? 1 : 0, 'registro_hasta' => $sign, 'detalle' => mb_substr($detail, 0, 60, 'UTF-8')], ['id' => $id]);
  }

  // ------------------------------------------------------------ Consultar

  /**
   * Si el aviso de un inmueble estaba puesto en ese momento.
   * @return array{estado:string,tramo:array<string,mixed>|null,inicio:array<string,mixed>|null} puesto, quitado (había otro tramo, pero no ese día) o
   *   sin_registro; inicio: el tramo en que se puso, antes de sus cambios de ruta
   */
  public function at(string $code, int $time): array
  {
    $rows = $this->rows($code);
    for ($index = count($rows) - 1; $index >= 0; $index--) {
      $row = $rows[$index];
      if ((int) $row['desde'] > $time || ((int) $row['hasta'] !== 0 && (int) $row['hasta'] <= $time)) continue;
      while ($index > 0 && $rows[$index]['inicio'] === 'cambio') $index--;
      return ['estado' => 'puesto', 'tramo' => $row, 'inicio' => $rows[$index]];
    }
    // Antes del primer tramo, si ese ya estaba puesto y no se sabe desde cuándo, tampoco se puede negar.
    if ($rows === [] || ($time < (int) $rows[0]['desde'] && (int) $rows[0]['desde_fiable'] === 0)) return ['estado' => 'sin_registro', 'tramo' => $rows[0] ?? null, 'inicio' => null];
    return ['estado' => 'quitado', 'tramo' => null, 'inicio' => null];
  }

  /** Los tramos de un inmueble y cuántos días lleva puesto en total. @return array{listo:bool,dias:int,fiable:bool,tramos:list<array<string,mixed>>} listo = false: el historial todavía no se ha armado */
  public function history(string $code, int $now): array
  {
    $rows = $this->rows($code);
    $seconds = array_sum(array_map(static fn(array $row): int => max(0, ((int) $row['hasta'] ?: $now) - (int) $row['desde']), $rows));
    $unsure = array_filter($rows, static fn(array $row): bool => (int) $row['desde_fiable'] === 0 || ((int) $row['hasta'] > 0 && (int) $row['hasta_fiable'] === 0));
    return ['listo' => $this->exists(), 'dias' => (int) floor($seconds / 86400), 'fiable' => $unsure === [], 'tramos' => $rows];
  }

  /** @return list<array<string,mixed>> */
  private function rows(string $code): array
  {
    if (!$this->exists()) return [];
    return $this->db->getResults("SELECT * FROM `{$this->table}` WHERE codigo = ? ORDER BY desde, id", [trim($code)]);
  }

  /** Los avisos puestos hoy, para elegir cuál vio el cliente. @return list<array{codigo:string,texto:string,detalle:string}> */
  public function standing(): array
  {
    $out = [];
    // Una consulta corta: sale en cada formulario de llamada.
    foreach ($this->db->getResults('SELECT codigo, tipo_inmueble, barrio, ruta, punto_referencia FROM `' . $this->db->table('jet_cct_inmuebles') . "` WHERE LOWER(TRIM(COALESCE(estado, ''))) IN ('publico', 'publicado') AND LOWER(COALESCE(desea_aviso, '')) LIKE '%si%' AND LOWER(COALESCE(presenta_aviso, '')) LIKE '%si%'") as $row) {
      $text = static fn(string $key): string => trim((string) $row[$key]);
      if ($text('codigo') === '') continue;
      $out[] = ['codigo' => $text('codigo'), 'texto' => '#' . $text('codigo') . ' · ' . implode(' en ', array_filter([$text('tipo_inmueble') ?: 'Inmueble', $text('barrio')])), 'detalle' => implode(' · ', array_filter([$text('punto_referencia'), $text('ruta') !== '' ? RouteCatalog::label($text('ruta')) : '']))];
    }
    usort($out, static fn(array $a, array $b): int => (int) $a['codigo'] <=> (int) $b['codigo']);
    return $out;
  }

  // ------------------------------------------------------------ Lo registrado

  /** @return array<string,array<string,mixed>> código => cómo está hoy; activo = publicado, quiere aviso y lo tiene puesto */
  private function properties(): array
  {
    $catalog = new RouteCatalog($this->db);
    $routes = $catalog->routes();
    $names = array_column($routes, 'nombre', 'id');
    $neighborhoods = $catalog->neighborhoods($routes, false);
    $home = [];
    foreach ($catalog->propertiesByNeighborhood($neighborhoods) as $id => $list) foreach ($list as $property) $home[$property['codigo']] = $names[$neighborhoods[$id]['ruta']] ?? '';
    $out = [];
    foreach ($this->db->getResults('SELECT codigo, estado, tipo_negocio, barrio, ruta, desea_aviso, presenta_aviso, fecha_aviso, fecha_retoque, fecha_publicacion FROM `' . $this->db->table('jet_cct_inmuebles') . '` ORDER BY _ID') as $row) {
      $code = trim((string) $row['codigo']);
      if ($code === '') continue;
      $yes = static fn(string $key): bool => str_contains(mb_strtolower((string) $row[$key], 'UTF-8'), 'si');
      $published = in_array(PropertyMapService::normalize((string) $row['estado']), ['publico', 'publicado'], true);
      $out[$code] = ['estado' => trim((string) $row['estado']), 'publicado' => $published, 'activo' => $published && $yes('desea_aviso') && $yes('presenta_aviso'),
        'ruta' => trim((string) $row['ruta']), 'ruta_barrio' => $home[$code] ?? '', 'barrio' => trim((string) $row['barrio']), 'negocio' => RentabilityCalculator::business((string) $row['tipo_negocio']),
        'fecha_aviso' => SignState::time($row['fecha_aviso']), 'fecha_retoque' => SignState::time($row['fecha_retoque']), 'publicacion' => SignState::time($row['fecha_publicacion'])];
    }
    return $out;
  }

  /** @return array<string,list<array<string,mixed>>> código => lo que pasó, en orden */
  private function events(int $now): array
  {
    $out = [];
    foreach ($this->db->getResults('SELECT _ID, id_inmueble, tipo_aviso, pego_aviso, fecha, ruta, barrio, categoria FROM `' . $this->db->table('jet_cct_retoques') . '`') as $row) {
      $time = SignState::time($row['fecha']);
      $code = trim((string) $row['id_inmueble']);
      if ($code === '' || $time === 0 || $time > $now) continue;
      $placed = trim((string) $row['pego_aviso']) !== 'No';
      $out[$code][] = ['fecha' => $time, 'tipo' => $placed ? 'puesto' : 'no_puesto', 'id' => (int) $row['_ID'], 'nuevo' => trim((string) $row['tipo_aviso']) === 'Nuevo', 'ruta' => trim((string) $row['ruta']), 'barrio' => trim((string) $row['barrio']), 'negocio' => RentabilityCalculator::business((string) $row['categoria']), 'estado' => $placed ? '' : 'No se pegó'];
    }
    foreach ($this->db->getResults('SELECT id_inmueble, fecha, estado FROM `' . $this->db->table('jet_cct_despublicaciones') . '`') as $row) {
      $time = SignState::time($row['fecha']);
      $code = trim((string) $row['id_inmueble']);
      // Sin ningún aviso registrado, una despublicación no dice nada de él.
      if ($time === 0 || $time > $now || !isset($out[$code])) continue;
      $out[$code][] = ['fecha' => $time, 'tipo' => 'fuera', 'id' => 0, 'nuevo' => false, 'ruta' => '', 'barrio' => '', 'negocio' => '', 'estado' => trim((string) $row['estado'])];
    }
    foreach ($out as &$list) usort($list, static fn(array $a, array $b): int => [$a['fecha'], $a['tipo'] === 'puesto' ? 0 : 1] <=> [$b['fecha'], $b['tipo'] === 'puesto' ? 0 : 1]);
    return $out;
  }

  private function exists(): bool
  {
    if ($this->ready) return true;
    try {
      $this->db->getVar("SELECT 1 FROM `{$this->table}` LIMIT 1");
      return $this->ready = true;
    } catch (\Throwable) {
      return false;
    }
  }

  private function ensureTable(): void
  {
    if ($this->exists()) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $types = array_fill_keys(self::COLUMNS, "VARCHAR(20) NOT NULL DEFAULT ''");
    foreach (['ciclo', 'desde', 'hasta', 'desde_fiable', 'hasta_fiable', 'registro_desde', 'registro_hasta'] as $column) $types[$column] = 'BIGINT NOT NULL DEFAULT 0';
    foreach (['ruta' => 60, 'ruta_barrio' => 60, 'barrio' => 120, 'detalle' => 60] as $column => $size) $types[$column] = "VARCHAR({$size}) NOT NULL DEFAULT ''";
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id " . ($mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT')
      . implode('', array_map(static fn(string $column, string $type): string => ", {$column} {$type}", array_keys($types), $types))
      . ($mysql ? ', KEY codigo (codigo, desde), KEY tramo (desde, hasta)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
  }
}
