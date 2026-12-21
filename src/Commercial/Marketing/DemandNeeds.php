<?php

declare(strict_types=1);

namespace SCM\Commercial\Marketing;

use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\Calls\CommercialCallsService;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\FollowUp\ContactLog;
use SCM\Commercial\FollowUp\FollowUpTrial;
use SCM\Commercial\Reports\CommercialReasonsReport;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Necesidades de clientes para Mercadeo (tema 6 del expediente: «sin inventario, aviso interno de demanda insatisfecha»).
 * Una tarea de arriendo o de venta que pasa a «En busqueda», o en la que el consultor/a registra «No hay oferta compatible»,
 * es una necesidad: se avisa a los marcados en Notificaciones internas › Cliente sin un inmueble que le sirva (gerencia y
 * Mercadeo) y sale en Configuración › Promoción › Plan de Mercadeo, agrupada con las que buscan lo mismo. Desde ahí se
 * vuelve un número del plan con un clic; cuando Mercadeo consigue el inmueble, la captación lleva ese número
 * (MarketingOrigin) y se cierra el ciclo.
 *
 * La detecta bin/follow-up-worker.php cada 5 minutos (tabla wp_scm_demand_needs, una fila por tarea). Mientras las alertas
 * estén en prueba (FollowUpTrial), solo las tareas de esa persona y el aviso le llega solo a ella.
 */
final class DemandNeeds
{
  public const OPEN = 'abierta';
  public const IN_PLAN = 'en_plan';
  public const CLOSED = 'cerrada';
  public const SEARCHING = 'En busqueda';
  private const MAX_DESCRIPTION = 120;

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db)
  {
    $this->table = $db->table('scm_demand_needs');
  }

  /**
   * Busca necesidades nuevas, cierra las de tareas que ya no están abiertas y avisa las nuevas.
   * @return array{nuevas:int,cerradas:int}
   */
  public function run(?CommercialCallsNotifier $notifier, int $now, string $only = FollowUpTrial::EMPLOYEE): array
  {
    $this->ensureTable();
    $known = [];
    foreach ($this->db->getResults("SELECT `id`, `id_tarea`, `estado` FROM `{$this->table}`") as $row) $known[(int) $row['id_tarea']] = $row;
    $open = [];
    $new = 0;
    $people = FollowUpTrial::supervisors($this->db, $only);
    foreach ($this->candidates($only) as $id => [$task, $origin]) {
      $open[$id] = true;
      if (isset($known[$id])) continue;
      $summary = self::summary($task);
      $this->db->insert($this->table, ['id_tarea' => $id, 'tema' => CommercialReasonsReport::group((string) $task['tema_ayuda']) === 'venta' ? 'venta' : 'arriendo',
        'resumen' => $summary, 'clave' => self::key($task), 'origen' => $origin, 'estado' => self::OPEN, 'ficha' => '', 'detectada_en' => $now, 'avisada_en' => 0, 'cerrada_en' => 0]);
      $new++;
      if ($notifier === null) continue;
      try {
        $notifier->demandNeed($id, $task, $summary, $people);
        $this->db->update($this->table, ['avisada_en' => $now], ['id_tarea' => $id]);
      } catch (\Throwable $exception) {
        error_log('[mercadeo:necesidad] Tarea #' . $id . ': ' . $exception->getMessage());
      }
    }
    // Una necesidad abierta cuya tarea se cerró, o salió de la búsqueda sin haber registrado que no hay oferta, ya no está.
    $closed = 0;
    foreach ($known as $id => $row) {
      if ($row['estado'] === self::OPEN && !isset($open[$id]) && $this->included($id, $only)) {
        $this->db->update($this->table, ['estado' => self::CLOSED, 'cerrada_en' => $now], ['id' => (int) $row['id']]);
        $closed++;
      }
    }
    return ['nuevas' => $new, 'cerradas' => $closed];
  }

  /**
   * Las abiertas para Plan de Mercadeo, agrupadas por lo que buscan; las que ya tienen número, aparte por número.
   * @return array{abiertas:list<array{clave:string,resumen:string,tema:string,tareas:list<array{id:int,cliente:string,consultor:string,desde:int}>}>,por_ficha:array<string,int>}
   */
  public function overview(): array
  {
    $this->ensureTable();
    $groups = [];
    $plans = [];
    $rows = $this->db->getResults(
      "SELECT n.*, t.`solicitante`, t.`nombre_empleado` FROM `{$this->table}` n LEFT JOIN `" . $this->db->table('jet_cct_tickets') . "` t ON t.`_ID` = n.`id_tarea`"
      . " WHERE n.`estado` IN (?, ?) ORDER BY n.`detectada_en` ASC",
      [self::OPEN, self::IN_PLAN]
    );
    foreach ($rows as $row) {
      if ($row['estado'] === self::IN_PLAN) {
        $plans[(string) $row['ficha']] = ($plans[(string) $row['ficha']] ?? 0) + 1;
        continue;
      }
      $key = (string) $row['clave'];
      $groups[$key] ??= ['clave' => $key, 'resumen' => (string) $row['resumen'], 'tema' => (string) $row['tema'], 'tareas' => []];
      $groups[$key]['tareas'][] = ['id' => (int) $row['id_tarea'], 'cliente' => trim((string) $row['solicitante']) ?: 'Sin nombre',
        'consultor' => trim((string) $row['nombre_empleado']) ?: 'Sin asignar', 'desde' => (int) $row['detectada_en']];
    }
    $groups = array_values($groups);
    usort($groups, static fn(array $a, array $b): int => count($b['tareas']) <=> count($a['tareas']));
    return ['abiertas' => $groups, 'por_ficha' => $plans];
  }

  /**
   * Vuelve un grupo de necesidades un número nuevo del plan, con lo que buscan como descripción.
   * @return string El número nuevo.
   * @throws \InvalidArgumentException
   */
  public function addToPlan(Settings $settings, string $key, int $userId): string
  {
    $this->ensureTable();
    $rows = $this->db->getResults("SELECT `id`, `resumen` FROM `{$this->table}` WHERE `clave` = ? AND `estado` = ?", [$key, self::OPEN]);
    if ($rows === []) {
      throw new \InvalidArgumentException('Esa necesidad ya no está abierta. Actualiza la lista.');
    }
    $plan = MarketingOrigin::plan($settings);
    $next = 1;
    foreach ($plan['fichas'] as $row) {
      if (ctype_digit($row['codigo'])) $next = max($next, (int) $row['codigo'] + 1);
    }
    $code = sprintf('%03d', $next);
    $plan['fichas'][] = ['codigo' => $code, 'descripcion' => mb_substr((string) $rows[0]['resumen'], 0, self::MAX_DESCRIPTION), 'activa' => true];
    MarketingOrigin::saveSettings($settings, $this->db, $plan, $userId);
    foreach ($rows as $row) $this->db->update($this->table, ['estado' => self::IN_PLAN, 'ficha' => $code], ['id' => (int) $row['id']]);
    return $code;
  }

  /** «Apartamento en arriendo · Manga, Crespo · Hasta $2.500.000». @param array<string,mixed> $task */
  public static function summary(array $task): string
  {
    $type = trim((string) ($task['tipo_inmueble'] ?? '')) ?: 'Inmueble';
    $deal = CommercialReasonsReport::group((string) ($task['tema_ayuda'] ?? '')) === 'venta' ? 'en venta' : 'en arriendo';
    $places = self::places($task);
    $budget = CommercialCallsService::budgetLabel($task);
    if ($budget === '' && (int) preg_replace('/\D+/', '', (string) ($task['precio'] ?? '')) > 0) $budget = 'Hasta $' . CommercialCallsService::money((string) $task['precio']);
    return implode(' · ', array_filter([$type . ' ' . $deal, implode(', ', $places), $budget]));
  }

  /** Las que buscan lo mismo (tipo, negocio y barrios) van juntas. @param array<string,mixed> $task */
  public static function key(array $task): string
  {
    $places = array_map(static fn(string $place): string => mb_strtolower($place), self::places($task));
    sort($places);
    $deal = CommercialReasonsReport::group((string) ($task['tema_ayuda'] ?? '')) === 'venta' ? 'venta' : 'arriendo';
    return mb_substr($deal . '|' . mb_strtolower(trim((string) ($task['tipo_inmueble'] ?? ''))) . '|' . implode(',', $places), 0, 190);
  }

  /** @param array<string,mixed> $task @return list<string> */
  private static function places(array $task): array
  {
    $list = array_filter(array_map('trim', explode(',', (string) ($task['barrios_pedidos'] ?? ''))));
    if ($list === [] && trim((string) ($task['barrio'] ?? '')) !== '') $list = [trim((string) $task['barrio'])];
    return array_slice(array_values(array_unique($list)), 0, 4);
  }

  /**
   * Tareas abiertas de arriendo o venta en búsqueda o con «sin oferta» registrado.
   * @return array<int,array{0:array<string,mixed>,1:string}> número => [tarea, origen]
   */
  private function candidates(string $only): array
  {
    $tickets = $this->db->table('jet_cct_tickets');
    $notes = $this->db->table('jet_cct_notas_ticket');
    $closed = CommercialStatusCatalog::CLOSED;
    $marks = implode(',', array_fill(0, count($closed), '?'));
    $noOffer = [];
    try {
      foreach ($this->db->getResults("SELECT DISTINCT `id_ticket` FROM `{$notes}` WHERE `observacion` LIKE ?", [ContactLog::NO_OFFER . '%']) as $row) $noOffer[(int) $row['id_ticket']] = true;
    } catch (\Throwable) {
      $noOffer = [];
    }
    $ids = array_keys($noOffer);
    $byNote = $ids === [] ? '' : ' OR `_ID` IN (' . implode(',', array_map('intval', $ids)) . ')';
    $rows = $this->db->getResults(
      "SELECT * FROM `{$tickets}` WHERE (TRIM(COALESCE(`estado_comercial`, '')) = ?{$byNote}) AND COALESCE(`estado_comercial`, '') NOT IN ({$marks})",
      array_merge([self::SEARCHING], $closed)
    );
    $out = [];
    foreach ($rows as $row) {
      if (!in_array(CommercialReasonsReport::group((string) $row['tema_ayuda']), ['arriendo', 'arriendo_venta', 'venta'], true)) continue;
      if (CommercialStatusCatalog::isClosed((string) $row['estado_comercial'], (string) $row['estado'])) continue;
      if (!FollowUpTrial::includes((string) $row['id_empleado'], $only)) continue;
      $out[(int) $row['_ID']] = [$row, trim((string) $row['estado_comercial']) === self::SEARCHING ? 'busqueda' : 'sin_oferta'];
    }
    return $out;
  }

  private function included(int $task, string $only): bool
  {
    if ($only === '') return true;
    return FollowUpTrial::includes((string) $this->db->getVar('SELECT `id_empleado` FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$task]), $only);
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    // En las pruebas (SQLite) la tabla la crea la base de prueba (DEMAND_NEEDS de CommercialCallsDatabase).
    if ($this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
      $this->ready = true;
      return;
    }
    $this->db->pdo()->exec(
      "CREATE TABLE IF NOT EXISTS `{$this->table}` (
        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        `id_tarea` BIGINT UNSIGNED NOT NULL,
        `tema` VARCHAR(20) NOT NULL DEFAULT '',
        `resumen` VARCHAR(255) NOT NULL DEFAULT '',
        `clave` VARCHAR(190) NOT NULL DEFAULT '',
        `origen` VARCHAR(20) NOT NULL DEFAULT '',
        `estado` VARCHAR(20) NOT NULL DEFAULT 'abierta',
        `ficha` VARCHAR(10) NOT NULL DEFAULT '',
        `detectada_en` BIGINT NOT NULL DEFAULT 0,
        `avisada_en` BIGINT NOT NULL DEFAULT 0,
        `cerrada_en` BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY (`id`),
        UNIQUE KEY `tarea` (`id_tarea`),
        KEY `estado_clave` (`estado`, `clave`)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $this->ready = true;
  }
}
