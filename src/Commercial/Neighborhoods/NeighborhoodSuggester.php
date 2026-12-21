<?php

declare(strict_types=1);

namespace SCM\Commercial\Neighborhoods;

use SCM\Commercial\Calls\CommercialCallsService;
use SCM\Commercial\CommercialSettingsService;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\CommercialTaskTools;
use SCM\Commercial\FollowUp\ContactLog;
use SCM\Commercial\PropertyUpdateState;
use SCM\Commercial\Quotes\CommercialQuotesRepository;
use SCM\Commercial\Quotes\QuoteComparison;
use SCM\Commercial\TaskTouch;
use SCM\Commercial\Tools\PropertyMapService;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Barrios sugeridos para quien busca en arriendo o venta: los del catálogo que están cerca de los que pide (o en su misma
 * ruta) y que hoy tienen inmuebles publicados y al día del tipo que busca, dentro de su presupuesto. Es un cálculo fijo,
 * sin IA: cada sugerencia dice por qué sale.
 *
 * Una sugerencia no es lo que pidió el cliente: queda aparte (wp_scm_neighborhood_suggestions) con su respuesta, quién la
 * registró y cuándo. Solo lo que el cliente acepta pasa a los barrios que pide (barrios_pedidos).
 */
final class NeighborhoodSuggester
{
  public const MAX = 5;
  /** Hasta dónde se considera cerca, en línea recta. */
  public const NEAR_KM = 3.0;
  public const SUGGESTED = 'sugerido';
  public const ACCEPTED = 'aceptado';
  public const REJECTED = 'descartado';
  public const UNANSWERED = 'sin_respuesta';
  public const ANSWERS = [self::ACCEPTED => 'Lo acepta', self::REJECTED => 'No le sirve', self::UNANSWERED => 'No respondió'];

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db, private Settings $settings)
  {
    $this->table = $db->table('scm_neighborhood_suggestions');
  }

  /** Tareas en las que se ofrece: las que se pueden cotizar y no están cerradas. @param array<string,mixed> $task */
  public static function applies(array $task): bool
  {
    return CommercialTaskTools::allowsTask(CommercialTaskTools::QUOTE, $task)
      && !CommercialStatusCatalog::isClosed(trim((string) ($task['estado_comercial'] ?? '')), trim((string) ($task['estado'] ?? '')));
  }

  /**
   * Calcula las sugerencias de la tarea y las deja registradas como sugeridas.
   * @param array<string,mixed> $task Fila de jet_cct_tickets
   * @return array{busca:string,cerca_de:list<string>,avisos:list<string>,pedidos:list<array{barrio:string,inmuebles:int}>,sugeridos:list<array{id:int,barrio:string,ciudad:string,motivo:string,inmuebles:int,desde:string}>,respondidos:list<array{barrio:string,respuesta:string}>,mensaje:string}
   */
  public function suggest(array $task, string $employee, int $now): array
  {
    if (!self::applies($task)) {
      throw new \InvalidArgumentException('Los barrios se sugieren en tareas abiertas de arriendo o venta.');
    }
    $this->ensureTable();
    $id = (int) $task['_ID'];
    $asked = CommercialCallsService::neighborhoodList($task['barrios_pedidos'] ?? '');
    $anywhere = in_array(self::key(CommercialCallsService::ANY_NEIGHBORHOOD), array_map(self::key(...), [...$asked, (string) ($task['barrio'] ?? '')]), true);
    $asked = $anywhere ? [] : $asked;
    // Sin barrios pedidos, el del inmueble por el que preguntó solo sirve de referencia para medir la cercanía.
    $near = $asked !== [] || $anywhere ? $asked : array_filter([trim((string) ($task['barrio'] ?? ''))]);

    $stock = $this->stock($task, $now);
    $catalog = $this->catalog($stock);
    $points = $routes = [];
    foreach ($near as $name) {
      foreach ($catalog[self::key($name)] ?? [] as $place) {
        if ($place['punto'] !== null) $points[] = $place['punto'];
        if ($place['ruta'] !== '') $routes[self::key($place['ruta'])] = true;
      }
    }
    $answers = $this->answers($id);
    $skip = array_fill_keys(array_map(self::key(...), $near), true);
    foreach ($answers as $row) {
      if (in_array($row['estado'], [self::ACCEPTED, self::REJECTED], true)) $skip[self::key($row['barrio'])] = true;
    }
    $found = [];
    foreach ($stock as $key => $offer) {
      if (isset($skip[$key]) || !isset($catalog[$key])) continue;
      $place = self::sameCity($catalog[$key], $offer['ciudad']);
      $km = null;
      foreach ($place['punto'] === null ? [] : $points as $point) {
        $km = min($km ?? INF, self::km($point, $place['punto']));
      }
      $close = $km !== null && $km <= self::NEAR_KM;
      $route = $place['ruta'] !== '' && isset($routes[self::key($place['ruta'])]);
      if ($near !== [] && !$close && !$route) continue;
      $found[] = ['id' => $place['id'], 'barrio' => $place['barrio'], 'ciudad' => $place['ciudad'], 'km' => $close ? $km : INF, 'inmuebles' => $offer['inmuebles'], 'desde' => $offer['desde'],
        'motivo' => $close ? 'A ' . self::distance($km) . ' en línea recta' . ($route ? ' y en la misma ruta' : '') : ($route ? 'En la misma ruta' : 'Donde hay más opciones para lo que busca')];
    }
    usort($found, static fn(array $a, array $b): int => [$a['km'], -$a['inmuebles'], $a['desde']] <=> [$b['km'], -$b['inmuebles'], $b['desde']]);
    $found = array_slice($found, 0, self::MAX);
    foreach ($found as $row) {
      $this->remember($id, $row, $employee, $now);
    }

    $notices = [];
    if (trim((string) ($task['tipo_inmueble'] ?? '')) === '') $notices[] = 'La tarea no dice qué tipo de inmueble busca: se cuentan todos.';
    if (self::budget($task)[1] <= 0) $notices[] = 'El cliente aún no tiene presupuesto definido: confirma el precio antes de ofrecer.';
    elseif (self::isRent($task) && trim((string) ($task['incluye_administracion'] ?? '')) !== 'Si') $notices[] = 'El precio es sin administración: confirma con el cliente si su presupuesto la incluye.';
    if ($asked === [] && !$anywhere && $near !== []) $notices[] = 'El cliente aún no ha dicho qué barrios quiere: se parte del barrio del inmueble por el que preguntó.';
    if ($near !== [] && $points === [] && $routes === []) $notices[] = 'Los barrios que pide no tienen ubicación ni ruta en Configuración › Ubicaciones, por eso no se puede saber cuáles quedan cerca.';

    $offers = array_map(static fn(array $row): array => ['id' => $row['id'], 'barrio' => $row['barrio'], 'ciudad' => $row['ciudad'], 'motivo' => $row['motivo'], 'inmuebles' => $row['inmuebles'], 'desde' => self::money($row['desde'])], $found);
    return [
      'busca' => self::wanted($task),
      'cerca_de' => $near,
      'avisos' => $notices,
      'pedidos' => array_map(static fn(string $name): array => ['barrio' => $name, 'inmuebles' => $stock[self::key($name)]['inmuebles'] ?? 0], $near),
      'sugeridos' => $offers,
      'respondidos' => array_values(array_map(static fn(array $row): array => ['barrio' => (string) $row['barrio'], 'respuesta' => self::ANSWERS[$row['estado']]], array_filter($answers, static fn(array $row): bool => isset(self::ANSWERS[$row['estado']])))),
      'mensaje' => self::message($task, $offers),
    ];
  }

  /**
   * Guarda lo que respondió el cliente sobre los barrios sugeridos. Solo lo aceptado entra a los barrios que pide.
   * @param array<string,mixed> $task
   * @param array<string,mixed> $input respuestas (id del barrio => aceptado | descartado | sin_respuesta), canal y detalle
   * @return string La gestión que queda como nota interna de la tarea (la reconocen las alertas de seguimiento)
   */
  public function answer(array $task, array $input, string $employee, int $now): string
  {
    if (!self::applies($task)) {
      throw new \InvalidArgumentException('Los barrios se sugieren en tareas abiertas de arriendo o venta.');
    }
    $this->ensureTable();
    $id = (int) $task['_ID'];
    $suggested = [];
    foreach ($this->answers($id) as $row) {
      $suggested[(int) $row['id_barrio']] = $row;
    }
    $groups = [];
    foreach (is_array($input['respuestas'] ?? null) ? $input['respuestas'] : [] as $place => $answer) {
      if ($answer === '' || $answer === null) continue;
      if (!is_string($answer) || !isset(self::ANSWERS[$answer]) || !isset($suggested[(int) $place])) {
        throw new \InvalidArgumentException('Ese barrio no está entre los sugeridos. Vuelve a abrir Sugerir barrios.');
      }
      $groups[$answer][(int) $place] = (string) $suggested[(int) $place]['barrio'];
    }
    if ($groups === []) {
      throw new \InvalidArgumentException('Marca qué respondió el cliente en al menos un barrio.');
    }
    $replied = isset($groups[self::ACCEPTED]) || isset($groups[self::REJECTED]);
    $summary = [];
    foreach ([self::ACCEPTED => 'acepta', self::REJECTED => 'no le sirve', self::UNANSWERED => 'sin respuesta sobre'] as $answer => $label) {
      if (isset($groups[$answer])) $summary[] = $label . ' ' . implode(', ', $groups[$answer]);
    }
    $detail = is_scalar($input['detalle'] ?? null) ? trim((string) $input['detalle']) : '';
    // La misma nota de Registrar gestión: hablar de barrios con el cliente también es contactarlo.
    $note = ContactLog::contact(['canal' => $input['canal'] ?? '', 'resultado' => $replied ? 'El cliente respondió' : 'No respondió',
      'detalle' => 'Barrios sugeridos: ' . implode('; ', $summary) . '.' . ($detail !== '' ? ' ' . $detail : '')]);

    $data = TaskTouch::stamp($now);
    $asked = CommercialCallsService::neighborhoodList($task['barrios_pedidos'] ?? '');
    $anywhere = in_array(self::key(CommercialCallsService::ANY_NEIGHBORHOOD), array_map(self::key(...), $asked), true);
    // A quien le sirve cualquier zona, aceptar un barrio no le quita las demás.
    if (isset($groups[self::ACCEPTED]) && !$anywhere) {
      if (!array_key_exists('barrios_pedidos', $task)) {
        throw new \InvalidArgumentException('Falta crear en el servidor la columna de barrios pedidos (bin/add-call-fields.php --aplicar).');
      }
      $all = [];
      foreach ([...$asked, ...array_values($groups[self::ACCEPTED])] as $name) {
        $all += [self::key($name) => $name];
      }
      if (count($all) > CommercialCallsService::MAX_NEIGHBORHOODS) {
        throw new \InvalidArgumentException('La tarea ya tiene el máximo de ' . CommercialCallsService::MAX_NEIGHBORHOODS . ' barrios pedidos.');
      }
      $data['barrios_pedidos'] = implode(', ', $all);
    }
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      foreach ($groups as $answer => $places) {
        foreach (array_keys($places) as $place) {
          $this->db->update($this->table, ['estado' => $answer, 'canal' => (string) $input['canal'], 'detalle' => mb_substr(strip_tags($detail), 0, ContactLog::MAX_DETAIL), 'respondida_por' => $employee, 'respondida_en' => $now], ['id_tarea' => $id, 'id_barrio' => $place]);
        }
      }
      $this->db->update($this->db->table('jet_cct_tickets'), $data, ['_ID' => $id]);
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
    return $note;
  }

  /**
   * Inmuebles publicados y al día que cumplen con lo que busca, por barrio.
   * @param array<string,mixed> $task
   * @return array<string,array{inmuebles:int,desde:float,ciudad:string,puntos:list<array{0:float,1:float}>}>
   */
  private function stock(array $task, int $now): array
  {
    $business = self::isRent($task) ? 'Arriendo' : 'Venta';
    $use = self::key((string) ($task['destinacion'] ?? ''));
    [$minimum, $maximum] = self::budget($task);
    $withFee = $business === 'Arriendo' && trim((string) ($task['incluye_administracion'] ?? '')) === 'Si';
    $limits = CommercialSettingsService::propertyUpdateLimits($this->settings);
    $out = [];
    foreach ((new CommercialQuotesRepository($this->db))->candidates(['tipo' => $business, 'tipo_inmueble' => trim((string) ($task['tipo_inmueble'] ?? ''))]) as $row) {
      $key = self::key((string) ($row['barrio'] ?? ''));
      $price = QuoteComparison::normalize($row, $business);
      if ($key === '' || $price['precio_tipo'] !== $business) continue;
      if ($use !== '' && ($own = self::key((string) ($row['destinacion'] ?? ''))) !== '' && $own !== $use) continue;
      $value = $price['precio'] + ($withFee ? max(0.0, $price['admin']) : 0.0);
      if (($maximum > 0 && $value > $maximum) || ($minimum > 0 && $value < $minimum)) continue;
      if (PropertyUpdateState::evaluate($row, $limits, $now)['status'] === 'vencido') continue;
      $out[$key] ??= ['inmuebles' => 0, 'desde' => $value, 'ciudad' => trim((string) ($row['ciudad'] ?? '')), 'puntos' => []];
      $out[$key]['inmuebles']++;
      $out[$key]['desde'] = min($out[$key]['desde'], $value);
      [$lat, $lng] = PropertyMapService::coordinates($row['latitud'] ?? '', $row['longitud'] ?? '');
      if ($lat !== null && $lng !== null) $out[$key]['puntos'][] = [$lat, $lng];
    }
    return $out;
  }

  /**
   * Catálogo de barrios por nombre (hay nombres repetidos entre ciudades). Sin coordenadas en el catálogo, se usan las de
   * sus inmuebles.
   * @param array<string,array{puntos:list<array{0:float,1:float}>,ciudad:string,...}> $stock
   * @return array<string,non-empty-list<array{id:int,barrio:string,ciudad:string,ruta:string,punto:array{0:float,1:float}|null}>>
   */
  private function catalog(array $stock): array
  {
    $out = [];
    foreach ($this->db->getResults('SELECT * FROM `' . $this->db->table('jet_cct_barrios') . "` WHERE TRIM(COALESCE(`barrio`, '')) <> ''") as $row) {
      $name = trim((string) $row['barrio']);
      $key = self::key($name);
      // La columna de la tarea separa los barrios con coma.
      if ($key === '' || str_contains($name, ',') || $key === self::key(CommercialCallsService::ANY_NEIGHBORHOOD)) continue;
      [$lat, $lng] = PropertyMapService::coordinates($row['latitud'] ?? '', $row['longitud'] ?? '');
      $own = $stock[$key]['puntos'] ?? [];
      $point = $lat !== null && $lng !== null ? [$lat, $lng] : ($own === [] ? null : [array_sum(array_column($own, 0)) / count($own), array_sum(array_column($own, 1)) / count($own)]);
      $out[$key][] = ['id' => (int) $row['_ID'], 'barrio' => $name, 'ciudad' => trim((string) ($row['ciudad'] ?? '')), 'ruta' => trim((string) ($row['ruta_asignada'] ?? '')), 'punto' => $point];
    }
    return $out;
  }

  /**
   * @param non-empty-list<array{id:int,barrio:string,ciudad:string,ruta:string,punto:array{0:float,1:float}|null}> $places
   * @return array{id:int,barrio:string,ciudad:string,ruta:string,punto:array{0:float,1:float}|null}
   */
  private static function sameCity(array $places, string $city): array
  {
    foreach ($places as $place) {
      if (self::key($place['ciudad']) === self::key($city)) return $place;
    }
    return $places[0];
  }

  /** @return list<array<string,mixed>> */
  private function answers(int $task): array
  {
    return $this->db->getResults("SELECT * FROM `{$this->table}` WHERE `id_tarea` = ? ORDER BY `id`", [$task]);
  }

  /** @param array<string,mixed> $row */
  private function remember(int $task, array $row, string $employee, int $now): void
  {
    $data = ['motivo' => $row['motivo'], 'inmuebles' => $row['inmuebles'], 'desde' => (int) $row['desde'], 'id_empleado' => $employee, 'fecha' => $now];
    $where = ['id_tarea' => $task, 'id_barrio' => $row['id']];
    if ((int) $this->db->getVar("SELECT COUNT(*) FROM `{$this->table}` WHERE `id_tarea` = ? AND `id_barrio` = ?", [$task, $row['id']]) > 0) {
      $this->db->update($this->table, $data, $where);
      return;
    }
    $this->db->insert($this->table, $where + $data + ['barrio' => $row['barrio'], 'estado' => self::SUGGESTED]);
  }

  /** @param array<string,mixed> $task */
  private static function isRent(array $task): bool
  {
    return CommercialTaskTools::topicKey(CommercialTaskTools::topicOf($task)) !== 'venta';
  }

  /** @param array<string,mixed> $task @return array{0:float,1:float} Mínimo y máximo; 0 si no lo dijo. */
  private static function budget(array $task): array
  {
    $number = static fn(string $column): float => (float) CommercialCallsService::amount((string) ($task[$column] ?? ''));
    return [$number('presupuesto_minimo'), $number('presupuesto')];
  }

  /** @param array<string,mixed> $task */
  private static function wanted(array $task): string
  {
    $budget = CommercialCallsService::budgetLabel($task);
    return (trim((string) ($task['tipo_inmueble'] ?? '')) ?: 'Inmueble') . (self::isRent($task) ? ' en arriendo' : ' en venta') . ($budget !== '' ? ' · ' . mb_strtolower(mb_substr($budget, 0, 1)) . mb_substr($budget, 1) : '');
  }

  /**
   * Borrador para el cliente: lo revisa y lo envía el consultor/a.
   * @param array<string,mixed> $task
   * @param list<array<string,mixed>> $offers
   */
  private static function message(array $task, array $offers): string
  {
    if ($offers === []) return '';
    $type = mb_strtolower(trim((string) ($task['tipo_inmueble'] ?? '')));
    $lines = array_map(static fn(array $offer): string => '• *' . $offer['barrio'] . '*: ' . $offer['inmuebles'] . ($offer['inmuebles'] === 1 ? ' opción' : ' opciones') . ' desde ' . $offer['desde'], $offers);
    return 'Hola. En su búsqueda de ' . ($type !== '' ? $type : 'inmueble') . (self::isRent($task) ? ' en arriendo' : ' en venta') . " también tenemos opciones en estos barrios:\n\n" . implode("\n", $lines) . "\n\n¿Le sirve alguno? Con gusto le envío la información.";
  }

  /** @param array{0:float,1:float} $a @param array{0:float,1:float} $b */
  private static function km(array $a, array $b): float
  {
    return hypot(($a[0] - $b[0]) * 110.6, ($a[1] - $b[1]) * 111.3 * cos(deg2rad(($a[0] + $b[0]) / 2)));
  }

  private static function distance(float $km): string
  {
    return round($km, 1) < 1 ? max(100, (int) round($km * 10) * 100) . ' m' : number_format($km, 1, ',', '') . ' km';
  }

  private static function money(float $value): string
  {
    return '$' . number_format($value, 0, ',', '.');
  }

  private static function key(string $value): string
  {
    return PropertyMapService::normalize($value);
  }

  private function ensureTable(): void
  {
    if ($this->ready) {
      return;
    }
    if ($this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
      $this->db->pdo()->exec(
        "CREATE TABLE IF NOT EXISTS `{$this->table}` (
          `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          `id_tarea` BIGINT UNSIGNED NOT NULL,
          `id_barrio` BIGINT UNSIGNED NOT NULL,
          `barrio` VARCHAR(120) NOT NULL,
          `motivo` VARCHAR(120) NOT NULL DEFAULT '',
          `inmuebles` INT UNSIGNED NOT NULL DEFAULT 0,
          `desde` BIGINT UNSIGNED NOT NULL DEFAULT 0,
          `id_empleado` VARCHAR(40) NOT NULL DEFAULT '',
          `fecha` BIGINT NOT NULL,
          `estado` VARCHAR(15) NOT NULL DEFAULT 'sugerido',
          `canal` VARCHAR(20) NOT NULL DEFAULT '',
          `detalle` VARCHAR(600) NOT NULL DEFAULT '',
          `respondida_por` VARCHAR(40) NOT NULL DEFAULT '',
          `respondida_en` BIGINT NOT NULL DEFAULT 0,
          PRIMARY KEY (`id`),
          UNIQUE KEY `tarea_barrio` (`id_tarea`, `id_barrio`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci"
      );
    }
    $this->ready = true;
  }
}
