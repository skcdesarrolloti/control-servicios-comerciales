<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\SharedNotificationsBridge;
use SCM\Support\StaffPanelLink;
use SCM\Commercial\Calls\CommercialCallsNotifier;

/**
 * Agente de destacados: llena con IA los cupos libres de cada persona (docs/destacados-agente.md).
 *
 * 1. Cancela solas las solicitudes pendientes de inmuebles que dejaron de estar públicos (CommercialHighlights::cancelNonPublic)
 *    o que no están publicados en ese portal (cancelUnpublished), y quita la marca de los destacados que ya terminaron en
 *    el portal (expireFinished).
 * 2. Por cada persona con cupos libres, busca SUS inmuebles públicos (id_funcionario) que no estén destacados ni pedidos,
 *    con foto, publicados en ese portal (panel de portales) y sin movimiento de destacado en los últimos COOLDOWN_DAYS días, y los ordena con los datos del inmueble:
 *    días publicado, precio por m² frente al sector, oportunidad, negociable, si nunca se ha destacado y fotos recientes.
 * 3. La IA (MiniMax, la del panel) elige cuáles van a cada portal y escribe la razón y por qué. Si la IA no responde o
 *    deja cupos sin llenar, se completan con el orden calculado. Cada portal de mayor nivel (Finca Raíz Black y Gold) toma
 *    primero los inmuebles de mayor valor.
 * 4. Crea las solicitudes a nombre de quien tiene el cupo (CommercialHighlights::request, con las mismas validaciones)
 *    y le manda un resumen por correo y WhatsApp, con copia a los marcados en Notificaciones internas › destacados_agente.
 *
 * Los cupos libres de Finca Raíz y Ciencuadras son los del mes del plan (CommercialHighlightPeriod): aunque un destacado
 * dure un día, no se vuelve a pedir otro con el mismo cupo hasta que se renueve.
 *
 * Los destacados que duran un día (Asciende tu anuncio y Ascendidos) no se piden todos el primer día: se reparten en el
 * mes para que siempre haya alguno arriba (paced). En los últimos días se pide lo que falte, porque lo no usado se pierde.
 *
 * El cron corre run(); el botón de Inmuebles › Destacados en portales corre start() y luego runPerson() por persona.
 *
 * Los cupos de quien activa los destacados (permiso destacados_administrar: los Finca Raíz Black) son de todo el equipo:
 * se llenan primero y con los mejores inmuebles de cualquiera, también de quien no tiene cupos. Mercado Libre ya no se usa
 * (SKIPPED_PORTALS).
 */
final class CommercialHighlightsAgent
{
  public const EVENT = 'destacados_agente';
  /** Portales que el agente no llena: Mercado Libre ya no se usa. */
  public const SKIPPED_PORTALS = ['mercado_libre_destacados'];
  /** Días en que no se vuelve a proponer un inmueble que tuvo movimiento de destacado (pedido, cancelado o liberado). */
  public const COOLDOWN_DAYS = 30;
  /** Días antes de renovarse el plan en que ya se piden todos los cupos que queden. */
  private const PACE_LAST_DAYS = 6;
  /** Nivel del portal: los de mayor nivel toman primero los inmuebles de mayor valor. */
  private const TIER = ['finca_raiz_black' => 3, 'finca_raiz_gold' => 2];
  /** Máximo de candidatos que se le muestran a la IA por persona. */
  private const SHORTLIST_MAX = 40;
  private const AI_TOKENS = 3500;
  /** Diferencia de precio por m² frente al sector (%) a partir de la cual se toma como dato mal cargado. */
  private const M2_OUTLIER = 60;
  /** WhatsApp a quien tiene los cupos y a los marcados (plantilla en docs/plantillas-whatsapp-inmuebles.md). */
  public const TEMPLATE = 'scm_destacados_agente_funcionario_v1';
  /** Vista del botón: la persona abre sus solicitudes; los marcados en copia, Por activar. */
  public const OWNER_DESTINATION = 'destacados_mis_solicitudes';
  public const COPY_DESTINATION = 'destacados_pendientes';
  /** Inmuebles que se nombran en el WhatsApp; los demás van como «y N más». */
  private const WHATSAPP_ITEMS = 8;

  private Database $db;
  private CommercialHighlights $highlights;
  /** @var (\Closure(list<array{role:string,content:string}>,int,float):string)|null */
  private ?\Closure $chat;
  /** @var (\Closure(string):bool)|null cargo => si activa destacados */
  private ?\Closure $isApprover;
  private ?Settings $settings;
  /** @var callable(list<string>,string,string,array<string,mixed>):void */
  private $enqueue;
  /** @var callable(string,string,list<array<string,mixed>>,array<string,mixed>):void */
  private $whatsapp;
  private int $now;
  /** @var array{groups:array<string,float>,prices:array<string,list<float>>}|null */
  private ?array $market = null;
  private CommercialPortalListings $listings;
  /** @var array<string,true> inmuebles ya elegidos en esta corrida: cada uno va a un solo portal */
  private array $taken = [];

  /**
   * @param (\Closure(list<array{role:string,content:string}>,int,float):string)|null $chat
   * @param (\Closure(string):bool)|null $isApprover
   */
  public function __construct(Database $db, CommercialHighlights $highlights, ?\Closure $chat = null, ?\Closure $isApprover = null, ?Settings $settings = null, ?callable $enqueue = null, ?callable $whatsapp = null, ?int $now = null)
  {
    $this->db = $db;
    $this->highlights = $highlights;
    $this->chat = $chat;
    $this->isApprover = $isApprover;
    $this->settings = $settings;
    $this->enqueue = $enqueue ?? static function (array $to, string $subject, string $html, array $options) use ($db): void {
      (new EmailQueue($db))->enqueue($to, $subject, $html, $options);
    };
    $this->whatsapp = $whatsapp ?? static function (string $phone, string $template, array $components, array $options) use ($db): void {
      $bridge = new SharedNotificationsBridge($db);
      $queue = $bridge->queue();
      if ($queue !== null) {
        $queue->enqueueWhatsAppOfficialTemplate($phone, $template, $components, $options + ['project_code' => $bridge->projectCode(), 'created_by' => 'control-servicios-comerciales']);
      }
    };
    $this->now = $now ?? time();
    $this->listings = new CommercialPortalListings($db);
  }

  /**
   * Corre el agente completo (cron). Sin $apply solo dice qué haría (no cancela, no pide, no avisa).
   * @return array{cancelled:list<array<string,mixed>>,expired:list<array<string,mixed>>,people:list<array<string,mixed>>}
   */
  public function run(bool $apply, bool $useAi = true): array
  {
    $cancelled = array_merge($this->highlights->cancelNonPublic(!$apply), $this->highlights->cancelUnpublished($this->listings, !$apply));
    $expired = $this->highlights->expireFinished(!$apply);
    $people = $this->plan($useAi);
    if ($apply) {
      $gone = self::byRequester($cancelled);
      foreach ($people as $index => $person) {
        $people[$index] = $this->apply($person);
        $this->notifyPerson($people[$index], $gone[$person['id']] ?? []);
        unset($gone[$person['id']]);
      }
      foreach ($gone as $id => $rows) {
        $this->notifyPerson($this->person((string) $id), $rows);
      }
      $this->remindPending();
    }
    return ['cancelled' => $cancelled, 'expired' => $expired, 'people' => $people];
  }

  /**
   * Primer paso del botón del panel: cancela las solicitudes de inmuebles que ya no están públicos (y se lo avisa a quien
   * las pidió), quita la marca de los destacados que ya terminaron y dice a quiénes hay que llenarles cupos. El resto va persona por persona (runPerson), cada una en su
   * propia petición, para no pasar el tiempo de una petición web con las consultas a la IA.
   * @return array{cancelled:list<array<string,mixed>>,expired:list<array<string,mixed>>,people:list<array{id:string,nombre:string,slots:array<string,int>}>}
   */
  public function start(): array
  {
    $cancelled = array_merge($this->highlights->cancelNonPublic(), $this->highlights->cancelUnpublished($this->listings));
    $expired = $this->highlights->expireFinished();
    foreach (self::byRequester($cancelled) as $id => $rows) {
      $this->notifyPerson($this->person((string) $id), $rows);
    }
    $people = [];
    foreach ($this->people() as $person) {
      $slots = $this->slots($person['id']);
      if ($slots !== []) {
        $people[] = ['id' => $person['id'], 'nombre' => $person['nombre'], 'slots' => $slots];
      }
    }
    return ['cancelled' => $cancelled, 'expired' => $expired, 'people' => $people];
  }

  /**
   * Llena los cupos libres de una persona, crea sus solicitudes y le avisa (correo y WhatsApp). null si no es alguien
   * con cupos de destacados.
   * @return array<string,mixed>|null
   */
  public function runPerson(string $employeeId, bool $useAi = true): ?array
  {
    $person = null;
    foreach ($this->people() as $row) {
      if ($row['id'] === trim($employeeId)) {
        $person = $row;
      }
    }
    if ($person === null) {
      return null;
    }
    $entry = $this->planFor($person, $useAi);
    if ($entry === null) {
      return ['id' => $person['id'], 'nombre' => $person['nombre'], 'slots' => [], 'picks' => [], 'skipped' => 'No tiene cupos libres.', 'ai' => ''];
    }
    if ($entry['picks'] !== []) {
      $entry = $this->apply($entry);
      $this->notifyPerson($entry, []);
    }
    return $entry;
  }

  /**
   * Lo que pediría el agente por persona: sus cupos libres por portal y los inmuebles elegidos.
   * @return list<array{id:string,nombre:string,correo:string,celular:string,slots:array<string,int>,picks:list<array<string,mixed>>,skipped:string,ai:string}>
   */
  public function plan(bool $useAi = true): array
  {
    $out = [];
    $this->taken = [];
    foreach ($this->people() as $person) {
      $entry = $this->planFor($person, $useAi);
      if ($entry !== null) {
        $out[] = $entry;
      }
    }
    return $out;
  }

  /**
   * @param array{id:string,nombre:string,correo:string,celular:string,cargo:string} $person
   * @return array{id:string,nombre:string,correo:string,celular:string,slots:array<string,int>,picks:list<array<string,mixed>>,skipped:string,ai:string}|null null si no tiene cupos libres
   */
  private function planFor(array $person, bool $useAi): ?array
  {
    $entry = ['id' => $person['id'], 'nombre' => $person['nombre'], 'correo' => $person['correo'], 'celular' => $person['celular'], 'slots' => $this->slots($person['id']), 'picks' => [], 'skipped' => '', 'ai' => ''];
    if ($entry['slots'] === []) {
      return null;
    }
    $this->market ??= $this->market();
    $shared = $this->approves($person);
    $candidates = array_values(array_filter($this->candidates($shared ? null : $person['id'], $this->market), fn(array $candidate): bool => !isset($this->taken[$candidate['codigo']]) && $this->portalsFor($candidate, $entry['slots']) !== []));
    if ($shared) {
      // De todo el inventario, a la IA solo le llegan los primeros: primero los de mayor valor.
      usort($candidates, static fn(array $a, array $b): int => [(float) $b['valor'] >= 0.75, $b['puntaje'], $a['codigo']] <=> [(float) $a['valor'] >= 0.75, $a['puntaje'], $b['codigo']]);
    }
    if ($candidates === []) {
      $entry['skipped'] = 'No tiene inmuebles públicos para destacar (con foto, publicados en esos portales, sin destacar ni pedir y sin movimiento de destacado en ' . self::COOLDOWN_DAYS . ' días).';
      return $entry;
    }
    $picks = [];
    if ($useAi && $this->chat !== null) {
      try {
        $picks = $this->aiPicks($entry['slots'], $candidates);
        $entry['ai'] = 'ok';
      } catch (\Throwable $error) {
        $entry['ai'] = 'La IA no respondió (' . $error->getMessage() . '): se eligió con el orden calculado.';
        error_log('[commercial-destacados-agente] IA: ' . $error->getMessage());
      }
    }
    $entry['picks'] = $this->fill($entry['slots'], $candidates, $picks);
    foreach ($entry['picks'] as $pick) {
      $this->taken[(string) $pick['codigo']] = true;
    }
    return $entry;
  }

  /** Cupos libres de la persona por portal, sin los portales que ya no se usan. @return array<string,int> */
  private function slots(string $employeeId): array
  {
    $slots = [];
    foreach ($this->highlights->quotas($employeeId) as $portal => $quota) {
      $free = in_array($portal, self::SKIPPED_PORTALS, true) ? 0 : $this->paced($portal, $quota);
      if ($free > 0) {
        $slots[$portal] = $free;
      }
    }
    return $slots;
  }

  /**
   * Cuántos cupos se piden hoy. En los que duran un día, los que tocan hasta esta fecha del mes del plan: así no se gastan
   * todos el primer día. En los últimos PACE_LAST_DAYS días, todos los que queden.
   * @param array<string,mixed> $quota
   */
  private function paced(string $portal, array $quota): int
  {
    $free = (int) $quota['available'];
    $start = CommercialHighlightPeriod::start($portal, $this->now);
    $renewal = CommercialHighlightPeriod::renewal($portal, $this->now);
    if ($free <= 0 || CommercialHighlightPeriod::days($portal) !== 1 || $start === null || $renewal === null || $renewal - $this->now <= self::PACE_LAST_DAYS * 86400) {
      return max(0, $free);
    }
    $day = intdiv($this->now - $start, 86400) + 1;
    $due = (int) ceil((int) $quota['assigned'] * $day / max(1, (int) round(($renewal - $start) / 86400)));
    return max(0, min($free, $due - (int) $quota['used'] - (int) $quota['pending']));
  }

  /** @param array{cargo:string} $person */
  private function approves(array $person): bool
  {
    return $this->isApprover !== null && ($this->isApprover)($person['cargo']);
  }

  /**
   * @param list<array<string,mixed>> $cancelled
   * @return array<string,list<array<string,mixed>>> id_empleado => sus solicitudes canceladas
   */
  private static function byRequester(array $cancelled): array
  {
    $out = [];
    foreach ($cancelled as $row) {
      $out[(string) $row['solicitado_por_id']][] = $row;
    }
    return $out;
  }

  /**
   * Crea las solicitudes de la persona. Cada una se valida otra vez en CommercialHighlights::request (con candado).
   * @param array<string,mixed> $person
   * @return array<string,mixed>
   */
  public function apply(array $person): array
  {
    foreach ($person['picks'] as $index => $pick) {
      try {
        $result = $this->highlights->request(
          (string) $pick['codigo'],
          (string) $pick['portal'],
          (string) $pick['razon'],
          (bool) $pick['oportunidad'],
          (bool) $pick['negociable'],
          (string) $person['id'],
          (string) $person['nombre'],
          'La pidió el agente de destacados con un cupo libre: ' . $pick['por_que'],
          false
        );
        $person['picks'][$index]['request_id'] = $result['request_id'];
      } catch (\InvalidArgumentException | \RuntimeException $error) {
        $person['picks'][$index]['error'] = $error->getMessage();
      }
    }
    return $person;
  }

  // ── Candidatos ──────────────────────────────────────────────────────────

  /** Personas activas con cupos de destacados; primero quien activa, que reparte los Black entre todo el equipo. @return list<array{id:string,nombre:string,correo:string,celular:string,cargo:string}> */
  private function people(): array
  {
    $ids = CommercialHighlightsAdmin::QUOTA_CARGO_IDS;
    $rows = $this->db->getResults('SELECT `id_empleado`, `nombre`, `correo`, `celular`, `id_cargo` FROM `' . $this->db->table('jet_cct_funcionarios') . "` WHERE `activo` = 'Si' AND TRIM(`id_cargo`) IN (" . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY `nombre`', $ids);
    $out = [];
    foreach ($rows as $row) {
      $id = trim((string) ($row['id_empleado'] ?? ''));
      if ($id !== '') {
        $out[] = ['id' => $id, 'nombre' => trim((string) ($row['nombre'] ?? '')) ?: $id, 'correo' => trim((string) ($row['correo'] ?? '')), 'celular' => trim((string) ($row['celular'] ?? '')), 'cargo' => trim((string) ($row['id_cargo'] ?? ''))];
      }
    }
    usort($out, fn(array $a, array $b): int => $this->approves($b) <=> $this->approves($a));
    return $out;
  }

  /**
   * De los portales con cupo, en cuáles está publicado el inmueble (CommercialPortalListings). Si no se sabe, vale.
   * @param array<string,mixed> $candidate
   * @param array<string,int> $slots
   * @return list<string>
   */
  private function portalsFor(array $candidate, array $slots): array
  {
    return array_values(array_filter(array_keys($slots), fn(string $portal): bool => $this->listings->isPublished((string) $candidate['codigo'], $portal) !== false));
  }

  /**
   * Precio por m² de referencia de los inmuebles públicos (mediana por negocio, tipo y barrio; y por negocio, tipo y
   * ciudad si el barrio tiene menos de 3) y el precio de cada negocio para saber qué tan alto es uno.
   * @return array{groups:array<string,float>,prices:array<string,list<float>>}
   */
  private function market(): array
  {
    $rows = $this->db->getResults('SELECT `tipo_negocio`, `tipo_inmueble`, `barrio`, `ciudad`, `precio_arriendo`, `precio_venta`, `area_privada`, `area_construida` FROM `' . $this->db->table('jet_cct_inmuebles') . '` i WHERE ' . CommercialHighlights::publicSql());
    $values = [];
    $prices = [];
    foreach ($rows as $row) {
      [$deal, $price, $perM2] = self::price($row);
      if ($price <= 0) {
        continue;
      }
      $prices[$deal][] = $price;
      if ($perM2 > 0) {
        foreach (self::groupKeys($row, $deal) as $key) {
          $values[$key][] = $perM2;
        }
      }
    }
    $groups = [];
    foreach ($values as $key => $list) {
      if (count($list) >= 3) {
        sort($list);
        $middle = intdiv(count($list), 2);
        $groups[$key] = count($list) % 2 === 1 ? $list[$middle] : ($list[$middle - 1] + $list[$middle]) / 2;
      }
    }
    foreach ($prices as $deal => $list) {
      sort($list);
      $prices[$deal] = $list;
    }
    return ['groups' => $groups, 'prices' => $prices];
  }

  /**
   * Inmuebles públicos de la persona (o de todo el equipo, con null) que se pueden pedir, con su puntaje, del mejor al peor.
   * @param array{groups:array<string,float>,prices:array<string,list<float>>} $market
   * @return list<array<string,mixed>>
   */
  private function candidates(?string $employeeId, array $market): array
  {
    $columns = implode(', ', array_map(static fn(array $info): string => 'i.`' . $info['property_column'] . '`', CommercialPropertiesRepository::PORTALS));
    $rows = $this->db->getResults(
      'SELECT i.`_ID`, i.`codigo`, i.`tipo_inmueble`, i.`tipo_negocio`, i.`ciudad`, i.`barrio`, i.`estrato`, i.`precio_arriendo`, i.`precio_venta`, i.`area_privada`, i.`area_construida`, i.`habitaciones`, i.`banos`, i.`fecha_publicacion`, i.`fecha_retoque`, i.`foto_portada`, i.`oportunidad`, i.`negociable`, ' . $columns
      . ' FROM `' . $this->db->table('jet_cct_inmuebles') . '` i WHERE ' . CommercialHighlights::publicSql() . ($employeeId === null ? '' : ' AND TRIM(i.`id_funcionario`) = ?') . " AND TRIM(COALESCE(i.`foto_portada`, '')) <> ''"
      . ' AND NOT EXISTS (SELECT 1 FROM `' . $this->db->table('skc_destacado_solicitudes') . "` s WHERE s.`codigo_inmueble` = i.`codigo` AND s.`estado` = 'pendiente')",
      $employeeId === null ? [] : [$employeeId]
    );
    $rows = array_values(array_filter($rows, static function (array $row): bool {
      foreach (CommercialPropertiesRepository::PORTALS as $info) {
        if (CommercialPropertiesRepository::isAffirmative($row[$info['property_column']] ?? '')) {
          return false;
        }
      }
      return trim((string) ($row['codigo'] ?? '')) !== '';
    }));
    if ($rows === []) {
      return [];
    }
    $codes = array_map(static fn(array $row): string => trim((string) $row['codigo']), $rows);
    $marks = implode(',', array_fill(0, count($codes), '?'));
    $recent = array_flip(array_map('strval', $this->db->getCol('SELECT DISTINCT `id_inmueble` FROM `' . $this->db->table('jet_cct_historial_del_inmueble') . "` WHERE `tipo_reporte` = 'Destacado' AND `fecha` >= ? AND `id_inmueble` IN ({$marks})", array_merge([$this->now - self::COOLDOWN_DAYS * 86400], $codes))));
    $past = [];
    try {
      foreach ($this->db->getResults('SELECT `id_inmueble`, COUNT(*) AS veces, MAX(`fecha`) AS ultima FROM `' . $this->db->table('jet_cct_inmuebles_destacados') . "` WHERE `id_inmueble` IN ({$marks}) GROUP BY `id_inmueble`", $codes) as $row) {
        $past[(string) $row['id_inmueble']] = ['veces' => (int) $row['veces'], 'ultima' => (int) $row['ultima']];
      }
    } catch (\Throwable) {
      $past = [];
    }
    $out = [];
    foreach ($rows as $row) {
      $code = trim((string) $row['codigo']);
      if (isset($recent[$code])) {
        continue;
      }
      $out[] = $this->describe($row, $past[$code] ?? ['veces' => 0, 'ultima' => 0], $market);
    }
    usort($out, static fn(array $a, array $b): int => [$b['puntaje'], $a['codigo']] <=> [$a['puntaje'], $b['codigo']]);
    return $out;
  }

  /**
   * Datos del inmueble que se le muestran a la IA y su puntaje (0 a 100).
   * @param array<string,mixed> $row
   * @param array{veces:int,ultima:int} $past
   * @param array{groups:array<string,float>,prices:array<string,list<float>>} $market
   * @return array<string,mixed>
   */
  private function describe(array $row, array $past, array $market): array
  {
    [$deal, $price, $perM2] = self::price($row);
    $reference = 0.0;
    foreach (self::groupKeys($row, $deal) as $key) {
      if (isset($market['groups'][$key])) {
        $reference = $market['groups'][$key];
        break;
      }
    }
    $doubtful = false;
    $versus = $perM2 > 0 && $reference > 0 ? (int) round(($perM2 / $reference - 1) * 100) : null;
    if ($versus !== null && abs($versus) > self::M2_OUTLIER) {
      // Tan lejos del sector suele ser un área o un precio mal cargado: no se usa como argumento y baja en la lista, para
      // no gastar el cupo mostrando un dato equivocado.
      $versus = null;
      $doubtful = true;
    }
    $list = $market['prices'][$deal] ?? [];
    $below = 0;
    foreach ($list as $value) {
      if ($value < $price) {
        $below++;
      }
    }
    $percentile = $list !== [] && $price > 0 ? $below / count($list) : 0.0;
    $published = (int) ($row['fecha_publicacion'] ?? 0);
    $days = $published > 0 ? max(0, intdiv($this->now - $published, 86400)) : 0;
    $retouch = (int) ($row['fecha_retoque'] ?? 0);
    $freshPhotos = $retouch > 0 && $this->now - $retouch <= 60 * 86400;
    $stratum = ctype_digit(trim((string) ($row['estrato'] ?? ''))) ? (int) trim((string) $row['estrato']) : 0;
    $opportunity = CommercialPropertiesRepository::isAffirmative($row['oportunidad'] ?? '');
    $negotiable = CommercialPropertiesRepository::isAffirmative($row['negociable'] ?? '');

    $score = min($days, 180) / 180 * 35;
    if ($versus !== null && $versus < 0) {
      $score += min(30, -$versus) / 30 * 25;
    }
    $score += ($opportunity ? 15 : 0) + ($negotiable ? 10 : 0) + ($freshPhotos ? 5 : 0);
    if ($past['veces'] === 0) {
      $score += 10;
    } elseif ($this->now - $past['ultima'] > 90 * 86400) {
      $score += 5;
    }
    if ($doubtful) {
      $score = max(0, $score - 20);
    }
    $area = (float) ($row['area_privada'] ?? 0) ?: (float) ($row['area_construida'] ?? 0);
    return [
      'codigo' => trim((string) $row['codigo']),
      'tipo' => trim((string) ($row['tipo_inmueble'] ?? '')),
      'negocio' => trim((string) ($row['tipo_negocio'] ?? '')),
      'barrio' => trim((string) ($row['barrio'] ?? '')),
      'ciudad' => trim((string) ($row['ciudad'] ?? '')),
      'estrato' => trim((string) ($row['estrato'] ?? '')),
      'precio' => (int) round($price),
      'area_m2' => (int) round($area),
      'habitaciones' => trim((string) ($row['habitaciones'] ?? '')),
      'm2_vs_sector' => $versus,
      'precio_o_area_por_revisar' => $doubtful,
      'dias_publicado' => $days,
      'veces_destacado' => $past['veces'],
      'fotos_recientes' => $freshPhotos,
      'oportunidad' => $opportunity,
      'negociable' => $negotiable,
      'valor' => max($stratum >= 5 ? 1.0 : ($stratum === 4 ? 0.6 : 0.0), $percentile),
      'puntaje' => (int) round($score),
    ];
  }

  /** @param array<string,mixed> $row @return array{0:string,1:float,2:float} negocio (arriendo|venta), precio y precio por m² */
  private static function price(array $row): array
  {
    $rent = (float) preg_replace('/[^0-9.]/', '', (string) ($row['precio_arriendo'] ?? ''));
    $sale = (float) preg_replace('/[^0-9.]/', '', (string) ($row['precio_venta'] ?? ''));
    $isSale = str_starts_with(mb_strtolower(trim((string) ($row['tipo_negocio'] ?? ''))), 'venta') || ($rent <= 0 && $sale > 0);
    $price = $isSale ? $sale : $rent;
    $area = (float) ($row['area_privada'] ?? 0) ?: (float) ($row['area_construida'] ?? 0);
    return [$isSale ? 'venta' : 'arriendo', $price, $price > 0 && $area > 0 ? $price / $area : 0.0];
  }

  /** @param array<string,mixed> $row @return list<string> */
  private static function groupKeys(array $row, string $deal): array
  {
    $type = mb_strtolower(trim((string) ($row['tipo_inmueble'] ?? '')));
    return [
      $deal . '|' . $type . '|' . mb_strtolower(trim((string) ($row['barrio'] ?? ''))),
      $deal . '|' . $type . '|*' . mb_strtolower(trim((string) ($row['ciudad'] ?? ''))),
    ];
  }

  // ── Elegir ──────────────────────────────────────────────────────────────

  /**
   * Lo que elige la IA entre los mejores candidatos. Devuelve solo elecciones válidas (inmueble de la lista, portal con
   * cupo, razón conocida); lo que falte lo completa fill().
   * @param array<string,int> $slots
   * @param list<array<string,mixed>> $candidates
   * @return list<array<string,mixed>>
   */
  private function aiPicks(array $slots, array $candidates): array
  {
    $needed = array_sum($slots);
    $shortlist = array_slice($candidates, 0, min(self::SHORTLIST_MAX, max(10, $needed * 2)));
    $portals = [];
    foreach ($slots as $portal => $count) {
      $portals[] = ['portal' => $portal, 'nombre' => CommercialPropertiesRepository::PORTALS[$portal]['label'], 'cupos' => $count, 'nivel' => self::TIER[$portal] ?? 1, 'dura' => CommercialHighlightPeriod::duration($portal) ?: 'no vence'];
    }
    $list = array_map(function (array $candidate) use ($slots): array {
      $item = $candidate;
      unset($item['valor']);
      $item['portales'] = $this->portalsFor($candidate, $slots);
      return $item;
    }, $shortlist);
    $system = 'Eres el agente de destacados de SKC SuCasa Inmobiliaria (Colombia). Eliges qué inmuebles destacar en portales '
      . 'inmobiliarios con los cupos libres de una persona del equipo, para que se arrienden o vendan más rápido. Reglas: '
      . '1) Usa solo códigos de la lista y portales de la lista, sin pasar los cupos de cada portal. '
      . '2) Cada inmueble va a un solo portal, y solo a uno de sus «portales», que es donde está publicado. '
      . '3) Los portales de nivel 3 y 2 (Finca Raíz Black y Gold) son los más visibles: van a los inmuebles de mayor valor (estrato alto, precio alto). '
      . '4) Prefiere inmuebles con más días publicados, precio por m² por debajo del sector (m2_vs_sector negativo), oportunidad o negociable, y los que nunca se han destacado. Evita los que tienen precio_o_area_por_revisar. '
      . '5) Los que duran 24 horas son un empujón de un día: van a inmuebles con buen precio, oportunidad o negociable. Los que duran 30 días o no vencen, a los que llevan más tiempo publicados. '
      . '6) razon es una de: Precio, Ubicacion, Fotos, Oportunidad, Rotacion. '
      . '7) por_que: una frase en español, máximo 140 caracteres, con el dato que lo justifica. '
      . 'Responde SOLO con JSON: {"elegidos":[{"codigo":"","portal":"","razon":"","por_que":""}]}.';
    $user = json_encode(['portales' => $portals, 'inmuebles' => $list], JSON_UNESCAPED_UNICODE);
    $text = ($this->chat)([['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => (string) $user]], self::AI_TOKENS, 0.2);
    $start = strpos($text, '{');
    $end = strrpos($text, '}');
    $data = $start !== false && $end !== false ? json_decode(substr($text, $start, $end - $start + 1), true) : null;
    if (!is_array($data) || !is_array($data['elegidos'] ?? null)) {
      throw new \RuntimeException('respuesta sin JSON válido');
    }
    $byCode = [];
    foreach ($shortlist as $candidate) {
      $byCode[$candidate['codigo']] = $candidate;
    }
    $left = $slots;
    $picks = [];
    foreach ($data['elegidos'] as $choice) {
      if (!is_array($choice)) {
        continue;
      }
      $code = trim((string) ($choice['codigo'] ?? ''));
      $portal = trim((string) ($choice['portal'] ?? ''));
      if (!isset($byCode[$code]) || ($left[$portal] ?? 0) <= 0 || isset($picks[$code]) || !in_array($portal, $this->portalsFor($byCode[$code], $slots), true)) {
        continue;
      }
      $reason = trim((string) ($choice['razon'] ?? ''));
      $why = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($choice['por_que'] ?? ''))), 0, 180);
      $picks[$code] = self::pick($byCode[$code], $portal, isset(CommercialHighlights::REASONS[$reason]) ? $reason : self::ruleReason($byCode[$code]), $why !== '' ? $why : self::ruleWhy($byCode[$code]), 'ia');
      $left[$portal]--;
    }
    return array_values($picks);
  }

  /**
   * Completa los cupos que falten con el orden calculado: primero los portales de mayor nivel, con los inmuebles de
   * mayor valor; cada inmueble en un solo portal.
   * @param array<string,int> $slots
   * @param list<array<string,mixed>> $candidates
   * @param list<array<string,mixed>> $picks
   * @return list<array<string,mixed>>
   */
  private function fill(array $slots, array $candidates, array $picks): array
  {
    $used = [];
    foreach ($picks as $pick) {
      $used[$pick['codigo']] = true;
      $slots[$pick['portal']]--;
    }
    uksort($slots, static fn(string $a, string $b): int => [self::TIER[$b] ?? 1, $a] <=> [self::TIER[$a] ?? 1, $b]);
    foreach ($slots as $portal => $count) {
      $tier = self::TIER[$portal] ?? 1;
      $pool = $candidates;
      if ($tier > 1) {
        // Los de mayor valor primero; a igual valor, el de mejor puntaje.
        $floor = $tier === 3 ? 0.75 : 0.5;
        usort($pool, static fn(array $a, array $b): int => [(float) $b['valor'] >= $floor, $b['puntaje']] <=> [(float) $a['valor'] >= $floor, $a['puntaje']]);
      }
      foreach ($pool as $candidate) {
        if ($count <= 0) {
          break;
        }
        if (isset($used[$candidate['codigo']]) || $this->portalsFor($candidate, [$portal => $count]) === []) {
          continue;
        }
        $used[$candidate['codigo']] = true;
        $picks[] = self::pick($candidate, $portal, self::ruleReason($candidate), self::ruleWhy($candidate), 'orden');
        $count--;
      }
    }
    return $picks;
  }

  /** @param array<string,mixed> $candidate @return array<string,mixed> */
  private static function pick(array $candidate, string $portal, string $reason, string $why, string $source): array
  {
    return [
      'codigo' => $candidate['codigo'],
      'portal' => $portal,
      'portal_label' => (string) CommercialPropertiesRepository::PORTALS[$portal]['label'],
      'razon' => $reason,
      'por_que' => $why,
      'oportunidad' => (bool) $candidate['oportunidad'],
      'negociable' => (bool) $candidate['negociable'],
      'fuente' => $source,
      'lugar' => trim(implode(' en ', array_filter([(string) $candidate['tipo'], (string) $candidate['barrio']]))),
      'puntaje' => $candidate['puntaje'],
    ];
  }

  /** Razón cuando la IA no la da. @param array<string,mixed> $c */
  private static function ruleReason(array $c): string
  {
    return match (true) {
      (bool) $c['oportunidad'] => 'Oportunidad',
      $c['m2_vs_sector'] !== null && $c['m2_vs_sector'] <= -10 => 'Precio',
      $c['dias_publicado'] >= 90 => 'Rotacion',
      (bool) $c['fotos_recientes'] => 'Fotos',
      (float) $c['valor'] >= 0.75 => 'Ubicacion',
      default => 'Rotacion',
    };
  }

  /** Por qué, con los datos que lo justifican. @param array<string,mixed> $c */
  private static function ruleWhy(array $c): string
  {
    $parts = ['Publicado hace ' . $c['dias_publicado'] . ' días'];
    $parts[] = $c['veces_destacado'] === 0 ? 'nunca destacado' : 'destacado ' . $c['veces_destacado'] . ' ' . ($c['veces_destacado'] === 1 ? 'vez' : 'veces');
    if ($c['m2_vs_sector'] !== null && $c['m2_vs_sector'] !== 0) {
      $parts[] = 'precio por m² ' . abs($c['m2_vs_sector']) . ' % ' . ($c['m2_vs_sector'] < 0 ? 'por debajo' : 'por encima') . ' del sector';
    }
    if ($c['oportunidad']) {
      $parts[] = 'marcado como oportunidad';
    }
    if ($c['negociable']) {
      $parts[] = 'precio negociable';
    }
    return implode(', ', $parts) . '.';
  }

  // ── Aviso ───────────────────────────────────────────────────────────────

  /**
   * Avisa a la persona lo que se pidió a su nombre y lo que se le canceló solo: un correo con los marcados del aviso en
   * copia y, si se pidió algo, un WhatsApp para ella (siempre) y para los marcados que reciben copias por WhatsApp.
   * @param array<string,mixed>|null $person
   * @param list<array<string,mixed>> $gone
   */
  private function notifyPerson(?array $person, array $gone): void
  {
    if ($this->settings === null || $person === null) {
      return;
    }
    $made = array_values(array_filter((array) ($person['picks'] ?? []), static fn(array $pick): bool => (int) ($pick['request_id'] ?? 0) > 0));
    if ($made === [] && $gone === []) {
      return;
    }
    $id = (string) $person['id'];
    $notifications = new CommercialInternalNotifications($this->db, $this->settings);
    $batch = substr(md5(implode(',', array_merge(array_column($made, 'request_id'), array_column($gone, 'id')))), 0, 10);
    try {
      $to = array_values(array_filter(array_merge([(string) ($person['correo'] ?? '')], $notifications->emails(self::EVENT)), static fn(string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false));
      if ($to !== []) {
        $subject = $made !== [] ? 'Destacados pedidos con tus cupos libres: ' . count($made) : 'Solicitudes de destacado canceladas: ' . count($gone);
        ($this->enqueue)($to, $subject, $this->email((string) $person['nombre'], $made, $gone), ['source_module' => 'inmuebles-destacados-agente', 'provider' => 'email_smtp', 'dedupe_key' => self::EVENT . ':' . $id . ':' . $batch]);
      }
    } catch (\Throwable $error) {
      error_log('[commercial-destacados-agente] correo: ' . $error->getMessage());
    }
    if ($made !== []) {
      $this->whatsappPerson($person, $made, $notifications, $batch);
    }
  }

  /**
   * Recordatorio de la mañana a quien activa los destacados (los marcados del aviso, en un solo correo): cuántas
   * solicitudes esperan en cada portal, desde cuándo y qué cupos se pierden si no se activan a tiempo. El agente solo pide:
   * si nadie activa, los cupos se pierden.
   */
  private function remindPending(): void
  {
    if ($this->settings === null) {
      return;
    }
    try {
      $summary = (new CommercialHighlightsAdmin($this->db, $this->highlights))->pendingSummary($this->now);
      $to = array_values(array_filter((new CommercialInternalNotifications($this->db, $this->settings))->emails(self::EVENT), static fn(string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false));
      $total = array_sum(array_column($summary, 'total'));
      $toRemove = count((new CommercialHighlightsAdmin($this->db, $this->highlights))->toRemove());
      if (($total === 0 && $toRemove === 0) || $to === []) {
        return;
      }
      $e = static fn(string $value): string => EmailTemplate::e($value);
      $p = static fn(string $html): string => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
      $rows = '';
      $urgent = null;
      foreach ($summary as $portal => $row) {
        $limit = $row['se_pierde'] !== null ? 'Antes del ' . CommercialHighlightPeriod::day($row['se_pierde']) : '';
        $urgent = $row['se_pierde'] !== null ? min($urgent ?? $row['se_pierde'], $row['se_pierde']) : $urgent;
        $rows .= '<tr><td style="padding:8px;border-bottom:1px solid #e5e9f2;font-weight:bold;">' . $e($row['label']) . '</td>'
          . '<td style="padding:8px;border-bottom:1px solid #e5e9f2;text-align:center;">' . $row['total'] . '</td>'
          . '<td style="padding:8px;border-bottom:1px solid #e5e9f2;">' . $e($row['desde']) . '</td>'
          . '<td style="padding:8px;border-bottom:1px solid #e5e9f2;">' . $e($limit) . '</td></tr>';
      }
      $leaving = $toRemove === 0 ? '' : $p('Además hay <b>' . $toRemove . '</b> por retirar en Proppit: se liberaron aquí, pero allá siguen ocupando el cupo. Quítalos allá y confírmalo en Por activar.');
      $body = $total === 0 ? $leaving : $p('Hay <b>' . $total . '</b> ' . ($total === 1 ? 'destacado' : 'destacados') . ' por activar en los portales.' . ($urgent !== null ? ' Lo de Finca Raíz que no se active antes del <b>' . $e(CommercialHighlightPeriod::day($urgent)) . '</b> se pierde.' : ''))
        . '<table style="width:100%;border-collapse:collapse;font-size:13px;color:#061d49;margin:0 0 16px;text-align:left;"><tr style="background:#f3f5fa;"><th style="padding:8px;">Portal</th><th style="padding:8px;text-align:center;">Por activar</th><th style="padding:8px;">Desde</th><th style="padding:8px;">Actívalos</th></tr>' . $rows . '</table>'
        . $p('Actívalos en el portal y márcalos en Inmuebles › Destacados › Por activar.')
        . $leaving;
      $body .= $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
      $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '';
      $button = $base === '' ? '' : '<div style="text-align:center;">' . EmailTemplate::buttons([['url' => $base . '/index.php?tab=destacados_portales&dp_tab=pendientes', 'label' => 'Abrir Por activar']]) . '</div>';
      $html = str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render('Destacados por activar', $body . $button));
      ($this->enqueue)($to, ($total === 0 ? 'Destacados por retirar: ' . $toRemove : 'Destacados por activar: ' . $total) . ($urgent !== null ? ' (Finca Raíz, antes del ' . CommercialHighlightPeriod::day($urgent) . ')' : ''), $html, ['source_module' => 'inmuebles-destacados-agente', 'provider' => 'email_smtp', 'dedupe_key' => self::EVENT . ':recordatorio:' . date('Ymd', $this->now)]);
    } catch (\Throwable $error) {
      error_log('[commercial-destacados-agente] recordatorio: ' . $error->getMessage());
    }
  }

  /**
   * WhatsApp (TEMPLATE) a quien tiene los cupos, siempre, y a los marcados del aviso si sus copias van por WhatsApp. El
   * botón lleva el enlace firmado de cada uno (StaffPanelLink): la persona abre sus solicitudes; los marcados, Por activar.
   * @param array<string,mixed> $person
   * @param list<array<string,mixed>> $made
   */
  private function whatsappPerson(array $person, array $made, CommercialInternalNotifications $notifications, string $batch): void
  {
    try {
      $id = (string) $person['id'];
      $people = [$id => ['id' => $id, 'nombre' => (string) $person['nombre'], 'celular' => (string) ($person['celular'] ?? ''), 'destino' => self::OWNER_DESTINATION]];
      foreach ($notifications->recipients(self::EVENT, 'whatsapp') as $copy) {
        $people[$copy['id']] ??= ['id' => $copy['id'], 'nombre' => $copy['nombre'], 'celular' => $copy['celular'], 'destino' => self::COPY_DESTINATION];
      }
      $list = self::listLine($made);
      foreach ($people as $recipient) {
        $phone = CommercialCallsNotifier::phone($recipient['celular'], '57');
        if ($phone === '') {
          continue;
        }
        $values = [trim((string) strtok($recipient['nombre'], ' ')) ?: 'equipo', (string) $person['nombre'], (string) count($made), $list];
        $components = [
          ['type' => 'body', 'parameters' => array_map(static fn(string $value): array => ['type' => 'text', 'text' => trim((string) preg_replace('/\s+/u', ' ', $value)) ?: '-'], $values)],
          ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => StaffPanelLink::reference($recipient['destino'], $recipient['id'])]]],
        ];
        ($this->whatsapp)($phone, self::TEMPLATE, $components, ['source_module' => 'inmuebles-destacados-agente-whatsapp', 'dedupe_key' => self::EVENT . ':' . $id . ':' . $batch . ':whatsapp:' . $recipient['id'], 'priority' => 100, 'template_language' => CommercialCallsNotifier::TEMPLATE_LANGUAGE]);
      }
    } catch (\Throwable $error) {
      error_log('[commercial-destacados-agente] whatsapp: ' . $error->getMessage());
    }
  }

  /** «#46061 Finca Raíz · Destacado Gold, #93136 Proppit…» en una sola línea (Meta no acepta saltos en una variable). @param list<array<string,mixed>> $made */
  public static function listLine(array $made): string
  {
    $items = array_map(static fn(array $pick): string => '#' . $pick['codigo'] . ' ' . $pick['portal_label'], array_slice($made, 0, self::WHATSAPP_ITEMS));
    $rest = count($made) - count($items);
    return implode(', ', $items) . ($rest > 0 ? ' y ' . $rest . ' más' : '');
  }

  /** @return array{id:string,nombre:string,correo:string,celular:string,picks:list<array<string,mixed>>}|null */
  private function person(string $id): ?array
  {
    if ($id === '') {
      return null;
    }
    $row = $this->db->getRow('SELECT `nombre`, `correo`, `celular` FROM `' . $this->db->table('jet_cct_funcionarios') . "` WHERE TRIM(`id_empleado`) = ? AND `activo` = 'Si' LIMIT 1", [$id]);
    return $row === null ? null : ['id' => $id, 'nombre' => trim((string) ($row['nombre'] ?? '')), 'correo' => trim((string) ($row['correo'] ?? '')), 'celular' => trim((string) ($row['celular'] ?? '')), 'picks' => []];
  }

  /**
   * @param list<array<string,mixed>> $made
   * @param list<array<string,mixed>> $gone
   */
  private function email(string $name, array $made, array $gone): string
  {
    $e = static fn(string $value): string => EmailTemplate::e($value);
    $p = static fn(string $html): string => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
    $body = $p('Hola <b>' . $e(trim((string) strtok($name, ' ')) ?: $name) . '</b>,');
    if ($made !== []) {
      $body .= $p('El agente de destacados pidió <b>' . count($made) . '</b> ' . (count($made) === 1 ? 'destacado' : 'destacados') . ' con tus cupos libres. Quedan por activar en el portal.');
      $rows = '';
      foreach ($made as $pick) {
        $rows .= '<tr><td style="padding:8px;border-bottom:1px solid #e5e9f2;font-weight:bold;">#' . $e((string) $pick['codigo']) . '</td>'
          . '<td style="padding:8px;border-bottom:1px solid #e5e9f2;">' . $e((string) $pick['lugar']) . '</td>'
          . '<td style="padding:8px;border-bottom:1px solid #e5e9f2;">' . $e((string) $pick['portal_label']) . '</td>'
          . '<td style="padding:8px;border-bottom:1px solid #e5e9f2;">' . $e(CommercialHighlights::REASONS[(string) $pick['razon']] ?? (string) $pick['razon']) . '<br><span style="color:#5b6b8c;font-size:12px;">' . $e((string) $pick['por_que']) . '</span></td></tr>';
      }
      $body .= '<table style="width:100%;border-collapse:collapse;font-size:13px;color:#061d49;margin:0 0 16px;text-align:left;"><tr style="background:#f3f5fa;"><th style="padding:8px;">Inmueble</th><th style="padding:8px;">Qué es</th><th style="padding:8px;">Portal</th><th style="padding:8px;">Razón</th></tr>' . $rows . '</table>';
      $body .= $p('Si alguno no conviene, cancélalo en Inmuebles › Mis solicitudes de destacado y el cupo queda libre.');
    }
    if ($gone !== []) {
      $items = implode(', ', array_map(static fn(array $row): string => '#' . $e((string) $row['codigo']) . ' en ' . $e((string) $row['label']) . ' (' . $e((string) $row['estado_inmueble']) . ')', $gone));
      $body .= $p('Se cancelaron solas ' . count($gone) . ' ' . (count($gone) === 1 ? 'solicitud' : 'solicitudes') . ' que ya no se pueden activar y el cupo volvió a quedar libre: ' . $items . '.');
    }
    $body .= $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
    $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '';
    $buttons = $base === '' ? [] : [
      ['url' => $base . '/index.php?tab=inmuebles&property_subtab=mis_solicitudes', 'label' => 'Ver mis solicitudes de destacado'],
      ['url' => $base . '/index.php?tab=destacados_portales&dp_tab=pendientes', 'label' => 'Abrir Por activar'],
    ];
    return str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render('Destacados pedidos por el agente', $body . ($buttons !== [] ? '<div style="text-align:center;">' . EmailTemplate::buttons($buttons) . '</div>' : '')));
  }
}
