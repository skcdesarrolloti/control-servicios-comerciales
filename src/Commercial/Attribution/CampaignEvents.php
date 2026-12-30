<?php

declare(strict_types=1);

namespace SCM\Commercial\Attribution;

use SCM\Commercial\Medios\TaskOrigin;
use SCM\Commercial\Tools\UtmLinkBuilder;
use SCM\Core\App;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Contactos que llegaron por una campaña (wp_scm_mkt_events). Se reconocen solos cuando el mensaje que se pegó en la llamada
 * trae la referencia («Ref. VENTAMAR27») o el enlace con utm_campaign, y se pueden anotar en la tarea, en «Origen y canal»,
 * con su soporte. Un nombre de portal nunca basta para decir de qué campaña llegó alguien.
 *
 * Cada contacto tiene un identificador único: volver a leer la misma llamada no crea otro. Vale la fecha en que ocurrió, no
 * la de cuando se escribió. Reportes decide cuál fue el primero (CampanasMercadeo).
 */
final class CampaignEvents
{
  public const SOURCES = ['referencia' => 'La referencia está en el mensaje', 'enlace' => 'Llegó por el enlace de la campaña', 'pieza' => 'La publicación está en el mensaje'];
  /** Días de llamadas que se vuelven a mirar: una llamada se puede corregir después. */
  private const DAYS = 7;

  private string $table;
  private Settings $settings;
  private bool $ready = false;

  public function __construct(private Database $db, ?Settings $settings = null)
  {
    $this->table = $db->table('scm_mkt_events');
    $this->settings = $settings ?? App::settings();
  }

  /** Lee las llamadas de los últimos días y anota las que traen una campaña. @return int Cuántas nuevas. */
  public function detect(int $now): int
  {
    $campaigns = (new MarketingCampaigns($this->db, $this->settings))->all();
    if ($campaigns === []) return 0;
    $this->prepare();
    $pieces = (new MarketingPieces($this->db, $this->settings))->all();
    $since = (new \DateTimeImmutable('@' . ($now - self::DAYS * 86400)))->setTimezone(new \DateTimeZone('America/Bogota'))->format('Y-m-d H:i:s');
    $new = 0;
    foreach ($this->db->getResults('SELECT `_ID`, `fecha`, `cct_created`, `descripcion`, `observacion` FROM `' . $this->db->table('jet_cct_cct_llamadas') . '` WHERE `cct_created` >= ? OR `cct_modified` >= ?', [$since, $since]) as $call) {
      $text = $call['descripcion'] . "\n" . $call['observacion'];
      $read = self::pieces($text, $pieces);
      // Una publicación es de una sola campaña: si solo viene ella, la campaña se sabe.
      $found = self::read($text, $campaigns);
      if ($found === []) foreach ($read as $campaign => $piece) if (isset($campaigns[$campaign])) $found[$campaign] = 'pieza';
      foreach ($found as $campaign => $source) {
        $key = 'llamada:' . (int) $call['_ID'] . ':' . $campaign;
        $piece = $read[$campaign] ?? '';
        $before = $this->db->getRow("SELECT id, pieza FROM `{$this->table}` WHERE evento = ?", [$key]);
        if ($before) {
          // La publicación se escribió después: se completa. La que ya estaba no se cambia ni se borra.
          if ((string) $before['pieza'] === '' && $piece !== '') $this->db->update($this->table, ['pieza' => $piece], ['id' => (int) $before['id']]);
          continue;
        }
        $this->db->insert($this->table, ['evento' => $key, 'id_ticket' => 0, 'id_llamada' => (int) $call['_ID'], 'campana' => $campaign, 'pieza' => $piece, 'ocurrido' => self::when($call), 'recibido' => $now, 'fuente' => $source, 'evidencia' => 'Llamada #' . (int) $call['_ID']]);
        $new++;
      }
    }
    return $new;
  }

  /** Las campañas que nombra un texto. @param array<string,array<string,mixed>> $campaigns @return array<string,string> campana => fuente */
  public static function read(string $text, array $campaigns): array
  {
    $out = [];
    foreach ($campaigns as $id => $row) {
      $code = preg_quote((string) $row['codigo'], '/');
      if (preg_match('/[?&]utm_campaign=' . preg_quote(UtmLinkBuilder::slug((string) $row['codigo']), '/') . '(?![\w-])/i', $text) === 1) $out[(string) $id] = 'enlace';
      elseif (preg_match('/\bref(?:erencia)?\s*[.:#]*\s*' . $code . '(?![A-Za-z0-9])/iu', $text) === 1) $out[(string) $id] = 'referencia';
    }
    return $out;
  }

  /**
   * Qué publicación nombra un texto, por campaña. Si nombra dos de la misma campaña no se puede saber cuál fue y queda vacía.
   * @param array<string,array<string,mixed>> $pieces @return array<string,string> campana => referencia
   */
  public static function pieces(string $text, array $pieces): array
  {
    $out = [];
    foreach ($pieces as $code => $row) {
      $code = (string) $code;
      if (preg_match('/[?&]utm_content=' . preg_quote(UtmLinkBuilder::slug($code), '/') . '(?![\w-])/i', $text) !== 1 && preg_match('/\bpieza\s*[.:#]*\s*' . preg_quote($code, '/') . '(?![A-Za-z0-9])/iu', $text) !== 1) continue;
      $out[(string) $row['campana']] = isset($out[(string) $row['campana']]) ? '' : $code;
    }
    return $out;
  }

  /** Lo anotado en una tarea, contando sus llamadas. @return list<array<string,mixed>> */
  public function ofTask(int $task): array
  {
    $this->prepare();
    $calls = array_map(static fn(array $row): int => (int) $row['_ID'], $this->db->getResults('SELECT `_ID` FROM `' . $this->db->table('jet_cct_cct_llamadas') . '` WHERE `id_ticket` = ?', [(string) $task]));
    $marks = $calls !== [] ? ' OR id_llamada IN (' . implode(',', $calls) . ')' : '';
    return $this->db->getResults("SELECT * FROM `{$this->table}` WHERE anulado = 0 AND (id_ticket = ?{$marks}) ORDER BY ocurrido, id", [$task]);
  }

  /** Lo que muestra «Origen y canal». @return array<string,mixed> */
  public function view(int $task): array
  {
    $campaigns = new MarketingCampaigns($this->db, $this->settings);
    $names = $campaigns->options(false);
    $pieces = array_filter((new MarketingPieces($this->db, $this->settings))->all(), static fn(array $row): bool => $row['activa']);
    return ['opciones' => $campaigns->options(), 'publicaciones' => array_map(static fn(array $row): string => $row['codigo'] . ' · ' . (MarketingPieces::NETWORKS[$row['red']] ?? '') . ' · ' . ($names[(string) $row['campana']] ?? ''), $pieces), 'contactos' => array_map(static fn(array $row): array => [
      'campana' => ($names[(string) $row['campana']] ?? (string) $row['campana']) . ((string) $row['pieza'] !== '' ? ' · publicación ' . $row['pieza'] : ''), 'fecha' => date('d/m/Y H:i', (int) $row['ocurrido']),
      'soporte' => self::SOURCES[(string) $row['fuente']] ?? TaskOrigin::PROOFS[(string) $row['fuente']] ?? '', 'motivo' => (string) $row['motivo'],
    ], $this->ofTask($task))];
  }

  /**
   * Anota en la tarea la campaña por la que llegó el cliente, o quita lo anotado (campana = 'ninguna').
   * @param array<string,mixed> $input campana, campana_fecha, soporte y motivo
   * @return string La nota interna; vacía si no hubo cambio.
   */
  public function save(int $task, array $input, string $employee, int $now): string
  {
    $campaign = AttributionInput::text($input, 'campana', 20);
    if ($campaign === '') return '';
    $reason = AttributionInput::text($input, 'motivo', 300);
    if (mb_strlen($reason, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe el motivo del cambio.');
    $this->prepare();
    if ($campaign === 'ninguna') {
      $current = $this->ofTask($task);
      foreach ($current as $row) $this->db->update($this->table, ['anulado' => $now, 'anulado_por' => $employee, 'anulado_motivo' => $reason], ['id' => (int) $row['id']]);
      return $current !== [] ? 'Se quitó la campaña de esta tarea. Motivo: ' . $reason : '';
    }
    $names = (new MarketingCampaigns($this->db, $this->settings))->options();
    if (!isset($names[$campaign])) throw new \InvalidArgumentException('Elige una campaña de la lista.');
    $piece = strtoupper(AttributionInput::text($input, 'pieza', 24));
    if ($piece !== '' && (string) ((new MarketingPieces($this->db, $this->settings))->all()[$piece]['campana'] ?? '') !== $campaign) throw new \InvalidArgumentException('Esa publicación no es de la campaña que elegiste.');
    $proof = AttributionInput::choice($input, 'soporte', TaskOrigin::PROOFS, 'Elige cómo lo sabemos.');
    $at = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', substr(AttributionInput::text($input, 'campana_fecha', 19), 0, 16), new \DateTimeZone('America/Bogota'));
    if ($at === false || $at->getTimestamp() > $now) throw new \InvalidArgumentException('Escribe cuándo nos contactó por esa campaña.');
    $key = 'tarea:' . $task . ':' . $campaign . ':' . $at->getTimestamp();
    $before = $this->db->getRow("SELECT id, anulado FROM `{$this->table}` WHERE evento = ?", [$key]);
    if ($before && (int) $before['anulado'] === 0) return '';
    // Uno que se había quitado y se vuelve a anotar: la fila anulada se queda como historial.
    if ($before) $this->db->update($this->table, ['evento' => $key . '#' . $before['id']], ['id' => (int) $before['id']]);
    $this->db->insert($this->table, ['evento' => $key, 'id_ticket' => $task, 'id_llamada' => 0, 'campana' => $campaign, 'pieza' => $piece, 'ocurrido' => $at->getTimestamp(), 'recibido' => $now, 'fuente' => $proof, 'evidencia' => '', 'motivo' => $reason, 'id_empleado' => $employee]);
    return 'Llegó por la campaña «' . $names[$campaign] . '»' . ($piece !== '' ? ', publicación ' . $piece . ',' : '') . ' el ' . $at->format('d/m/Y H:i') . '. ' . TaskOrigin::PROOFS[$proof] . '. Motivo: ' . $reason;
  }

  /** @param array<string,mixed> $call */
  private static function when(array $call): int
  {
    $zone = new \DateTimeZone('America/Bogota');
    $created = (int) (date_create_immutable((string) $call['cct_created'], $zone) ?: new \DateTimeImmutable('@0'))->getTimestamp();
    $date = (int) $call['fecha'];
    // Una fecha a medianoche exacta es solo el día: si es el mismo de la creación, vale la hora de la creación.
    if ($date <= 86400) return $created;
    $local = (new \DateTimeImmutable('@' . $date))->setTimezone($zone);
    return $local->format('H:i') === '00:00' && $created > 0 && (new \DateTimeImmutable('@' . $created))->setTimezone($zone)->format('Y-m-d') === $local->format('Y-m-d') ? $created : $date;
  }

  private function prepare(): void
  {
    if ($this->ready) return;
    AttributionInput::table($this->db, $this->table, "evento VARCHAR(90) NOT NULL, id_ticket BIGINT NOT NULL DEFAULT 0, id_llamada BIGINT NOT NULL DEFAULT 0, campana VARCHAR(20) NOT NULL, pieza VARCHAR(24) NOT NULL DEFAULT '', ocurrido BIGINT NOT NULL, recibido BIGINT NOT NULL, fuente VARCHAR(20) NOT NULL,"
      . " evidencia VARCHAR(200) NOT NULL DEFAULT '', motivo VARCHAR(300) NOT NULL DEFAULT '', id_empleado VARCHAR(40) NOT NULL DEFAULT '', anulado BIGINT NOT NULL DEFAULT 0, anulado_por VARCHAR(40) NOT NULL DEFAULT '', anulado_motivo VARCHAR(300) NOT NULL DEFAULT ''",
      'UNIQUE KEY scm_mkt_events_key (evento), KEY scm_mkt_events_task (id_ticket), KEY scm_mkt_events_call (id_llamada)');
    // La tabla de antes no tenía la publicación.
    if ($this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' && $this->db->getRow("SHOW COLUMNS FROM `{$this->table}` LIKE 'pieza'") === null) {
      try {
        $this->db->pdo()->exec("ALTER TABLE `{$this->table}` ADD COLUMN `pieza` VARCHAR(24) NOT NULL DEFAULT '' AFTER `campana`");
      } catch (\PDOException $exception) {
        // Otra petición la agregó al mismo tiempo.
        if (!str_contains(strtolower($exception->getMessage()), 'duplicate column')) throw $exception;
      }
    }
    $this->ready = true;
  }
}
