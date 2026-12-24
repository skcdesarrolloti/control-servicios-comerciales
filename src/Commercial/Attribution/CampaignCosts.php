<?php

declare(strict_types=1);

namespace SCM\Commercial\Attribution;

use SCM\Commercial\Medios\MedioCatalog;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Lo que costó cada campaña, según su factura (wp_scm_mkt_costs). Una línea de un documento entra una sola vez, aunque se
 * vuelva a pegar la lista. De una suscripción se asigna lo que corresponde a los días de cupo usados y el resto es capacidad
 * sin usar; lo que no se sabe de qué campaña es queda por asignar. Asignado + sin usar + por asignar = lo que dice el soporte.
 *
 * Nada se borra ni se cambia: corregir o quitar una línea la anula con su motivo. Reportes lee la tabla (CampanasMercadeo).
 */
final class CampaignCosts
{
  public const TYPES = ['gasto' => 'Gasto', 'ajuste' => 'Ajuste o nota crédito'];
  /** Lo que se pega desde la hoja de cálculo, en este orden. */
  public const COLUMNS = ['mes', 'documento', 'linea_doc', 'medio', 'codigo', 'linea', 'tipo', 'valor', 'dias_contratados', 'dias_usados', 'nota'];
  private const MAX_LINES = 300;

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db, private Settings $settings)
  {
    $this->table = $db->table('scm_mkt_costs');
  }

  /** @return list<array<string,mixed>> Las líneas del año, de la más nueva a la más vieja, con su reparto. */
  public function year(int $year, bool $withVoided = false): array
  {
    $this->prepare();
    return array_map(static fn(array $row): array => $row + self::split($row), $this->db->getResults("SELECT * FROM `{$this->table}` WHERE mes LIKE ?" . ($withVoided ? '' : ' AND anulado = 0') . ' ORDER BY mes DESC, id DESC', [$year . '-%']));
  }

  /** @param array<string,mixed> $row @return array{asignado:int,ocioso:int,pendiente:int} */
  public static function split(array $row): array
  {
    $value = (int) $row['valor'];
    if ((string) $row['campana'] === '') return ['asignado' => 0, 'ocioso' => 0, 'pendiente' => $value];
    $days = (int) $row['dias_contratados'];
    $assigned = $days > 0 ? (int) round($value * min($days, (int) $row['dias_usados']) / $days) : $value;
    return ['asignado' => $assigned, 'ocioso' => $value - $assigned, 'pendiente' => 0];
  }

  /** @param list<array<string,mixed>> $rows year() @return array{gasto:int,ajustes:int,asignado:int,ocioso:int,pendiente:int,total:int} */
  public static function totals(array $rows): array
  {
    $out = ['gasto' => 0, 'ajustes' => 0, 'asignado' => 0, 'ocioso' => 0, 'pendiente' => 0, 'total' => 0];
    foreach ($rows as $row) {
      if ((int) $row['anulado'] > 0) continue;
      $out[$row['tipo'] === 'ajuste' ? 'ajustes' : 'gasto'] += (int) $row['valor'];
      $out['total'] += (int) $row['valor'];
      foreach (['asignado', 'ocioso', 'pendiente'] as $key) $out[$key] += $row[$key];
    }
    return $out;
  }

  /**
   * Una línea nueva o, con id, la corrección de otra: la anterior queda anulada con el motivo.
   * @param array<string,mixed> $input
   */
  public function save(array $input, string $employee, int $now): string
  {
    $this->prepare();
    $row = $this->clean($input);
    $id = (int) ($input['id'] ?? 0);
    $reason = AttributionInput::text($input, 'motivo', 300);
    if ($id > 0 && mb_strlen($reason, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe por qué cambias esta línea.');
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      if ($id > 0) $this->annul($id, 'Se corrigió: ' . $reason, $employee, $now);
      if ($this->existing($row['clave']) !== null) throw new \InvalidArgumentException('Esa línea del documento ya está registrada.');
      $this->db->insert($this->table, $row + ['id_empleado' => $employee, 'fecha' => $now]);
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
    return $id > 0 ? 'Línea corregida. La anterior quedó anulada.' : ($row['campana'] === '' ? 'Gasto registrado, por asignar a una campaña.' : 'Gasto registrado.');
  }

  public function void(int $id, string $reason, string $employee, int $now): void
  {
    $this->prepare();
    if (mb_strlen($reason, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe por qué se anula.');
    $this->annul($id, $reason, $employee, $now);
  }

  /**
   * Varias líneas pegadas desde la hoja de cálculo. Entran todas o ninguna; las que ya estaban se dejan como están.
   * @return array{nuevas:int,repetidas:int}
   */
  public function import(string $text, string $employee, int $now): array
  {
    $this->prepare();
    $lines = array_values(array_filter(array_map('rtrim', preg_split('/\R/u', $text) ?: []), static fn(string $line): bool => trim($line) !== ''));
    if ($lines !== [] && preg_match('/^\s*mes\b/iu', $lines[0]) === 1) array_shift($lines);
    if ($lines === []) throw new \InvalidArgumentException('Pega al menos una línea.');
    if (count($lines) > self::MAX_LINES) throw new \InvalidArgumentException('Pega hasta ' . self::MAX_LINES . ' líneas cada vez.');
    $codes = array_map(static fn(array $row): string => (string) $row['codigo'], (new MarketingCampaigns($this->db, $this->settings))->all());
    $new = [];
    $repeated = 0;
    foreach ($lines as $number => $line) {
      $cells = array_map('trim', explode(str_contains($line, "\t") ? "\t" : ';', $line));
      $input = array_combine(self::COLUMNS, array_slice(array_pad($cells, count(self::COLUMNS), ''), 0, count(self::COLUMNS)));
      try {
        $code = strtoupper($input['codigo']);
        $input['campana'] = $code !== '' ? (string) array_search($code, $codes, true) : '';
        if ($code !== '' && $input['campana'] === '') throw new \InvalidArgumentException('No hay una campaña con el código ' . $code . '.');
        $input['tipo'] = str_starts_with(mb_strtolower($input['tipo'], 'UTF-8'), 'ajuste') ? 'ajuste' : 'gasto';
        $input['linea'] = mb_strtolower($input['linea'], 'UTF-8') ?: 'todas';
        $row = $this->clean($input);
        $before = $new[$row['clave']] ?? $this->existing($row['clave']);
        if ($before !== null) {
          if ((int) $before['valor'] !== $row['valor']) throw new \InvalidArgumentException('Ese documento y línea ya está con otro valor. Corrígelo en la lista.');
          $repeated++;
          continue;
        }
        $new[$row['clave']] = $row;
      } catch (\InvalidArgumentException $error) {
        throw new \InvalidArgumentException('Línea ' . ($number + 1) . ': ' . $error->getMessage() . ' No se guardó ninguna.');
      }
    }
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      foreach ($new as $row) $this->db->insert($this->table, $row + ['id_empleado' => $employee, 'fecha' => $now]);
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
    return ['nuevas' => count($new), 'repetidas' => $repeated];
  }

  /** @param array<string,mixed> $input @return array<string,mixed> */
  private function clean(array $input): array
  {
    $month = AttributionInput::text($input, 'mes', 7);
    if (preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $month) !== 1) throw new \InvalidArgumentException('Escribe el mes así: 2027-01.');
    $document = AttributionInput::text($input, 'documento', 60);
    if ($document === '') throw new \InvalidArgumentException('Escribe el número de la factura o del soporte. Sin soporte no se registra el gasto.');
    $line = AttributionInput::text($input, 'linea_doc', 20) ?: '1';
    $campaign = AttributionInput::text($input, 'campana', 20);
    if ($campaign !== '' && !isset((new MarketingCampaigns($this->db, $this->settings))->all()[$campaign])) throw new \InvalidArgumentException('Elige una campaña de la lista.');
    $medio = AttributionInput::text($input, 'medio', 80);
    if ($medio !== '') {
      $catalog = new MedioCatalog($this->db, $this->settings);
      $slugs = array_column($catalog->all(), 'slug', 'nombre');
      $slug = in_array($medio, $slugs, true) ? $medio : ($slugs[$catalog->canonical($medio)] ?? '');
      if ($slug === '') throw new \InvalidArgumentException('El medio «' . $medio . '» no está en la lista de Medios.');
      $medio = (string) $slug;
    }
    $type = AttributionInput::choice($input, 'tipo', self::TYPES, 'Elige si es un gasto o un ajuste.');
    $value = AttributionInput::money($input, 'valor');
    if ($value === null || $value === 0) throw new \InvalidArgumentException('Escribe el valor en pesos.');
    if ($type === 'gasto' && $value < 0) throw new \InvalidArgumentException('Un gasto no puede ser negativo: si es una nota crédito, elige Ajuste.');
    $days = array_map(static fn(string $key): int => ctype_digit(AttributionInput::text($input, $key, 5)) ? (int) AttributionInput::text($input, $key, 5) : 0, ['dias_contratados', 'dias_usados']);
    if ($days[0] === 0 && $days[1] > 0 || $days[1] > $days[0]) throw new \InvalidArgumentException('Los días usados no pueden ser más que los contratados.');
    return [
      'clave' => mb_strtoupper($document, 'UTF-8') . '|' . mb_strtoupper($line, 'UTF-8'), 'mes' => $month, 'documento' => $document, 'linea_doc' => $line, 'campana' => $campaign, 'medio' => $medio,
      'linea' => AttributionInput::choice($input, 'linea', MarketingCampaigns::LINES, 'Elige si es de arriendo, de venta o de las dos.'), 'tipo' => $type, 'valor' => $value,
      'dias_contratados' => $days[0], 'dias_usados' => $days[1], 'nota' => AttributionInput::text($input, 'nota', 300),
    ];
  }

  /** @return array<string,mixed>|null */
  private function existing(string $key): ?array
  {
    return $this->db->getRow("SELECT id, valor FROM `{$this->table}` WHERE clave = ?", [$key]) ?: null;
  }

  private function annul(int $id, string $reason, string $employee, int $now): void
  {
    $row = $this->db->getRow("SELECT id, clave FROM `{$this->table}` WHERE id = ? AND anulado = 0", [$id]);
    if (!$row) throw new \InvalidArgumentException('Esa línea ya no está vigente.');
    // La llave única es de lo vigente: la anulada suelta su documento y línea.
    $this->db->update($this->table, ['clave' => $row['clave'] . '#' . $id, 'anulado' => $now, 'anulado_por' => $employee, 'anulado_motivo' => mb_substr($reason, 0, 300, 'UTF-8')], ['id' => $id]);
  }

  private function prepare(): void
  {
    if ($this->ready) return;
    AttributionInput::table($this->db, $this->table, "clave VARCHAR(110) NOT NULL, mes CHAR(7) NOT NULL, documento VARCHAR(60) NOT NULL, linea_doc VARCHAR(20) NOT NULL DEFAULT '1', campana VARCHAR(20) NOT NULL DEFAULT '', medio VARCHAR(80) NOT NULL DEFAULT '',"
      . " linea VARCHAR(12) NOT NULL DEFAULT 'todas', tipo VARCHAR(12) NOT NULL DEFAULT 'gasto', valor BIGINT NOT NULL, dias_contratados INT NOT NULL DEFAULT 0, dias_usados INT NOT NULL DEFAULT 0, nota VARCHAR(300) NOT NULL DEFAULT '',"
      . " id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL, anulado BIGINT NOT NULL DEFAULT 0, anulado_por VARCHAR(40) NOT NULL DEFAULT '', anulado_motivo VARCHAR(300) NOT NULL DEFAULT ''", 'UNIQUE KEY scm_mkt_costs_key (clave), KEY scm_mkt_costs_month (mes)');
    $this->ready = true;
  }
}
