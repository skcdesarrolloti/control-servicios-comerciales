<?php

declare(strict_types=1);

namespace SCM\Commercial\Tools;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Commercial\PropertyUpdateState;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Herramientas › Inteligencia inmobiliaria: rentabilidad de los inmuebles públicos frente a su avalúo catastral, con
 * las fórmulas del libro «Presupuesto promoción 2027» (hoja Presupuesto COP, L16:M33):
 *
 *  - Arriendo: valor comercial inferido = avalúo catastral / 80 %; renta bruta = canon × 12 / valor comercial;
 *    renta ajustada = canon × (1 − 10 %) × 12 / valor comercial (el 10 % es el factor de ajuste por descuento).
 *  - Venta: diferencia = precio ofertado / avalúo catastral − 1.
 *  - Arriendo o venta: «no existe la inferencia del valor comercial»: el valor comercial es el precio de venta ofertado,
 *    así que la renta se calcula sobre él y, además, la diferencia del precio frente al avalúo.
 *
 * El rango de la herramienta se compara con la renta ajustada (arriendo y arriendo o venta) o con la diferencia (venta).
 * El 80 % y el 10 % se cambian en Configuración › Herramientas. También lista los inmuebles públicos sin avalúo
 * catastral (por consultor/a), que salen en el popup del Inicio para que los actualicen.
 */
final class RentabilityCalculator
{
  public const SETTING = 'commercial_rentabilidad';
  /** Porcentaje del valor comercial que representa el avalúo catastral y descuento del canon (factor de ajuste). */
  public const DEFAULTS = ['inferencia' => 80.0, 'descuento' => 10.0];
  /**
   * Mapa de cobertura (Configuración › Herramientas › Inteligencia inmobiliaria): confianza y margen de error de la muestra
   * mínima por barrio (población finita: las viviendas DANE 2018 del barrio) y los umbrales de ocupación de la estrategia.
   */
  public const MAP_DEFAULTS = ['confianza' => 90, 'error' => 20.0, 'ocupacion_alta' => 60.0, 'ocupacion_baja' => 30.0];
  /** Nivel de confianza (%) => valor Z de la distribución normal. */
  public const CONFIDENCE_Z = [80 => 1.2816, 85 => 1.4395, 90 => 1.6449, 95 => 1.96, 99 => 2.5758];
  /** Gestión del filtro => texto visible. */
  public const GESTIONES = ['arriendo' => 'Arriendo', 'venta' => 'Venta', 'arriendo_venta' => 'Arriendo o venta'];
  /** Ver los inmuebles sin avalúo de todo el equipo y el resumen por consultor/a. */
  public const TEAM_ACTION = 'rentabilidad_equipo';
  private const LIMIT = 500;
  /** Meta del post del inmueble donde el formulario de ingreso guarda el avalúo catastral. */
  public const APPRAISAL_META = 'avaluo-catastral';
  /** Meta con la fecha del avalúo (campo «Fecha de avalúo» del mismo formulario). */
  public const APPRAISAL_DATE_META = 'fecha-avaluo';

  public function __construct(private Database $db, private ?Settings $settings = null) {}

  /** @return array{inferencia:float,descuento:float} */
  public static function settingsFrom(?Settings $settings): array
  {
    try {
      $raw = $settings ? $settings->get(self::SETTING, []) : [];
    } catch (\Throwable) {
      $raw = [];
    }
    $raw = is_array($raw) ? $raw : [];
    $inference = is_numeric($raw['inferencia'] ?? null) ? (float) $raw['inferencia'] : self::DEFAULTS['inferencia'];
    $discount = is_numeric($raw['descuento'] ?? null) ? (float) $raw['descuento'] : self::DEFAULTS['descuento'];
    return ['inferencia' => max(1.0, min(100.0, $inference)), 'descuento' => max(0.0, min(99.0, $discount))];
  }

  /** @return array{confianza:int,error:float,ocupacion_alta:float,ocupacion_baja:float,z:float} */
  public static function mapSettings(?Settings $settings): array
  {
    try {
      $raw = $settings ? $settings->get(self::SETTING, []) : [];
    } catch (\Throwable) {
      $raw = [];
    }
    $raw = is_array($raw) ? $raw : [];
    $confidence = (int) ($raw['confianza'] ?? self::MAP_DEFAULTS['confianza']);
    $confidence = isset(self::CONFIDENCE_Z[$confidence]) ? $confidence : self::MAP_DEFAULTS['confianza'];
    $number = static fn(string $key, float $min, float $max): float => is_numeric($raw[$key] ?? null) ? max($min, min($max, (float) $raw[$key])) : self::MAP_DEFAULTS[$key];
    $high = $number('ocupacion_alta', 1, 100);
    $low = min($number('ocupacion_baja', 0, 99), $high - 1);
    return ['confianza' => $confidence, 'error' => $number('error', 1, 50), 'ocupacion_alta' => $high, 'ocupacion_baja' => max(0.0, $low), 'z' => self::CONFIDENCE_Z[$confidence]];
  }

  /**
   * Muestra mínima para que el dato de un barrio sea representativo: tamaño de muestra para población finita
   * n = N·Z²·p·q ÷ (e²·(N − 1) + Z²·p·q), con p = q = 0,5 (la mayor variabilidad) y N las viviendas DANE del barrio.
   */
  public static function sampleSize(int $population, float $z, float $errorPercent): int
  {
    if ($population <= 0) return 0;
    $e = $errorPercent / 100;
    $pq = 0.25;
    return (int) ceil($population * $z * $z * $pq / ($e * $e * ($population - 1) + $z * $z * $pq));
  }

  /** @param array<string,mixed> $data */
  public static function saveSettings(Settings $settings, array $data, int $userId): string
  {
    $inference = str_replace(',', '.', trim((string) ($data['inferencia'] ?? '')));
    $discount = str_replace(',', '.', trim((string) ($data['descuento'] ?? '')));
    if (!is_numeric($inference) || (float) $inference < 1 || (float) $inference > 100) throw new \InvalidArgumentException('El avalúo catastral frente al valor comercial va de 1 % a 100 %.');
    if (!is_numeric($discount) || (float) $discount < 0 || (float) $discount > 99) throw new \InvalidArgumentException('El factor de ajuste va de 0 % a 99 %.');
    // Las del Mapa de cobertura: si no vienen, quedan las que había.
    $map = self::mapSettings($settings);
    $confidence = (int) ($data['confianza'] ?? $map['confianza']);
    if (!isset(self::CONFIDENCE_Z[$confidence])) throw new \InvalidArgumentException('La confianza puede ser 80 %, 85 %, 90 %, 95 % o 99 %.');
    $read = static fn(string $key): string => str_replace(',', '.', trim((string) ($data[$key] ?? $map[$key])));
    [$error, $high, $low] = [$read('error'), $read('ocupacion_alta'), $read('ocupacion_baja')];
    if (!is_numeric($error) || (float) $error < 1 || (float) $error > 50) throw new \InvalidArgumentException('El margen de error va de 1 % a 50 %.');
    if (!is_numeric($high) || !is_numeric($low) || (float) $high > 100 || (float) $low < 0 || (float) $low >= (float) $high) throw new \InvalidArgumentException('El porcentaje de «Pocos arrendados» tiene que ser menor que el de «Muchos arrendados» (de 0 % a 100 %).');
    $settings->set(self::SETTING, ['inferencia' => round((float) $inference, 2), 'descuento' => round((float) $discount, 2), 'confianza' => $confidence, 'error' => round((float) $error, 2), 'ocupacion_alta' => round((float) $high, 2), 'ocupacion_baja' => round((float) $low, 2)], $userId);
    $settings->refresh();
    return 'Inteligencia inmobiliaria guardada.';
  }

  /** Quién ve los inmuebles sin avalúo de todo el equipo: null = todos; si no, el id_empleado de la persona. */
  public static function scopeFor(?CommercialAccessPolicy $policy): ?string
  {
    if ($policy instanceof CommercialAccessPolicy && $policy->canAct(self::TEAM_ACTION)) return null;
    return trim(Auth::employeeId());
  }

  /** Gestión del inmueble según tipo_negocio: arriendo, venta, arriendo_venta o '' si no se sabe. */
  public static function business(string $type): string
  {
    $type = mb_strtolower($type, 'UTF-8');
    $rent = str_contains($type, 'arriendo');
    $sale = str_contains($type, 'venta');
    return $rent && $sale ? 'arriendo_venta' : ($rent ? 'arriendo' : ($sale ? 'venta' : ''));
  }

  /**
   * Cálculo de un inmueble (fila de jet_cct_inmuebles). Las proporciones van como fracción (0,0817 = 8,17 %); null cuando
   * falta un dato.
   * @param array<string,mixed> $row
   * @param array{inferencia:float,descuento:float} $config
   * @return array<string,mixed>
   */
  public static function compute(array $row, array $config): array
  {
    $business = self::business((string) ($row['tipo_negocio'] ?? ''));
    $cadastral = MarketStatsService::number($row['avaluo_catastral'] ?? '');
    $rent = MarketStatsService::number($row['precio_arriendo'] ?? '');
    $sale = MarketStatsService::number($row['precio_venta'] ?? '');
    $inferred = $cadastral > 0 ? $cadastral / ($config['inferencia'] / 100) : 0.0;
    // Arriendo o venta: el valor comercial es el precio ofertado (no se infiere del avalúo).
    $commercial = $business === 'arriendo_venta' ? $sale : $inferred;
    $adjustedMonth = $rent * (1 - $config['descuento'] / 100);
    $hasRent = $business !== 'venta' && $rent > 0 && $commercial > 0;
    $gross = $hasRent ? $rent * 12 / $commercial : null;
    $adjusted = $hasRent ? $adjustedMonth * 12 / $commercial : null;
    $difference = $business !== 'arriendo' && $sale > 0 && $cadastral > 0 ? $sale / $cadastral - 1 : null;
    return [
      'gestion' => $business,
      'avaluo' => $cadastral,
      'valor_comercial' => $commercial,
      'canon' => $rent,
      'renta_anual' => $rent * 12,
      'canon_ajustado' => $adjustedMonth,
      'renta_ajustada_anual' => $adjustedMonth * 12,
      'renta_bruta' => $gross,
      'renta_ajustada' => $adjusted,
      'precio_venta' => $sale,
      'diferencia' => $difference,
      // La que se compara con el rango: renta ajustada o, en venta, la diferencia frente al avalúo.
      'rentabilidad' => $business === 'venta' ? $difference : $adjusted,
    ];
  }

  /**
   * Inmuebles públicos cuya rentabilidad (en %) está en el rango, de la gestión elegida, de mayor a menor.
   * @param array<string,mixed> $filters desde, hasta (porcentajes, opcionales) y gestion
   * @return array{rows:list<array<string,mixed>>,total:int,limited:bool,sin_calculo:int,config:array{inferencia:float,descuento:float}}
   */
  public function listing(array $filters): array
  {
    $config = self::settingsFrom($this->settings);
    $business = (string) ($filters['gestion'] ?? '');
    $business = isset(self::GESTIONES[$business]) ? $business : '';
    $from = self::percentInput($filters['desde'] ?? '');
    $to = self::percentInput($filters['hasta'] ?? '');
    if ($from !== null && $to !== null && $from > $to) [$from, $to] = [$to, $from];
    $rows = [];
    $withoutData = 0;
    foreach ($this->publicProperties() as $row) {
      $result = self::compute($row, $config);
      if ($business !== '' && $result['gestion'] !== $business) continue;
      if ($result['gestion'] === '') continue;
      if ($result['rentabilidad'] === null) {
        $withoutData++;
        continue;
      }
      $percent = round($result['rentabilidad'] * 100, 2);
      if (($from !== null && $percent < $from) || ($to !== null && $percent > $to)) continue;
      $rows[] = self::item($row) + $result;
    }
    usort($rows, static fn(array $a, array $b): int => [$b['rentabilidad'], (int) $b['codigo']] <=> [$a['rentabilidad'], (int) $a['codigo']]);
    return ['rows' => array_slice($rows, 0, self::LIMIT), 'total' => count($rows), 'limited' => count($rows) > self::LIMIT, 'sin_calculo' => $withoutData, 'config' => $config];
  }

  /**
   * Inmuebles públicos sin avalúo catastral: los de la persona ($employeeId) o de todo el equipo (null), con el resumen
   * por consultor/a. Si no se sabe quién es la persona, no hay nada.
   * @return array{rows:list<array<string,mixed>>,total:int,people:list<array{id:string,nombre:string,total:int}>,team:bool}
   */
  public function missingAppraisal(?string $employeeId): array
  {
    $team = $employeeId === null;
    if (!$team && trim($employeeId) === '') return ['rows' => [], 'total' => 0, 'people' => [], 'team' => false];
    $rows = [];
    $people = [];
    foreach ($this->publicProperties($team ? null : trim($employeeId)) as $row) {
      if (MarketStatsService::number($row['avaluo_catastral'] ?? '') > 0) continue;
      $item = self::item($row) + ['gestion' => self::business((string) ($row['tipo_negocio'] ?? ''))];
      $rows[] = $item;
      $key = $item['id_funcionario'] !== '' ? $item['id_funcionario'] : '-';
      $people[$key] ??= ['id' => $item['id_funcionario'], 'nombre' => $item['funcionario'] !== '' ? $item['funcionario'] : 'Sin consultor/a', 'total' => 0];
      $people[$key]['total']++;
    }
    usort($rows, static fn(array $a, array $b): int => [$a['funcionario'], (int) $a['codigo']] <=> [$b['funcionario'], (int) $b['codigo']]);
    $people = array_values($people);
    usort($people, static fn(array $a, array $b): int => [$b['total'], $a['nombre']] <=> [$a['total'], $b['nombre']]);
    return ['rows' => $rows, 'total' => count($rows), 'people' => $people, 'team' => $team];
  }

  /** Porcentaje escrito por la persona ("7,5", "7.5 %") o null si está vacío. */
  public static function percentInput(mixed $value): ?float
  {
    $raw = str_replace([',', '%', ' '], ['.', '', ''], trim((string) $value));
    return $raw !== '' && is_numeric($raw) ? (float) $raw : null;
  }

  public static function percent(?float $ratio): string
  {
    return $ratio === null ? '—' : number_format($ratio * 100, 2, ',', '.') . ' %';
  }

  public static function money(float $value): string
  {
    return '$ ' . number_format($value, 0, ',', '.');
  }

  /**
   * @param array<string,mixed> $row
   * @return array{codigo:string,tipo:string,barrio:string,direccion:string,estado:string,id_funcionario:string,funcionario:string,actualizado:int,fecha_avaluo:int,cambio_precio:int,cambio_avaluo:int}
   */
  private static function item(array $row): array
  {
    // Última actualización del inmueble (precio y demás datos, con «Actualizar inmueble»); si nunca se actualizó, la
    // publicación o la última edición, como PropertyUpdateState.
    $updated = 0;
    foreach (['fecha_actualizacion', 'fecha_publicacion', 'cct_modified'] as $column) {
      $updated = PropertyUpdateState::timestamp($row[$column] ?? null);
      if ($updated > 0) break;
    }
    return [
      'actualizado' => $updated,
      'fecha_avaluo' => PropertyUpdateState::timestamp($row['fecha_avaluo'] ?? null),
      // Cuándo cambió el precio (arriendo o venta) y el avalúo catastral al guardar el inmueble en el panel.
      'cambio_precio' => PropertyUpdateState::timestamp($row['cambio_precio'] ?? null),
      'cambio_avaluo' => PropertyUpdateState::timestamp($row['cambio_avaluo'] ?? null),
      'codigo' => trim((string) ($row['codigo'] ?? '')),
      'tipo' => trim((string) ($row['tipo_inmueble'] ?? '')),
      'barrio' => trim((string) ($row['barrio'] ?? '')),
      'direccion' => trim((string) ($row['direccion'] ?? '')),
      'estado' => trim((string) ($row['estado'] ?? '')),
      'id_funcionario' => trim((string) ($row['id_funcionario'] ?? '')),
      'funcionario' => trim((string) ($row['funcionario'] ?? '')),
    ];
  }

  /**
   * Inmuebles públicos (de una persona, exacto por id_funcionario, o de todos) con su avalúo catastral. El avalúo no
   * está en jet_cct_inmuebles: el formulario de ingreso lo guarda en la meta «avaluo-catastral» del post del inmueble
   * (post_id = código; post_map de resources/forms/property-entry.json), como la cédula catastral.
   * @return list<array<string,mixed>>
   */
  private function publicProperties(?string $employeeId = null): array
  {
    $rows = $this->publicRows($employeeId);
    $appraisals = $this->appraisals(array_map(static fn(array $row): int => (int) trim((string) ($row['codigo'] ?? '')), $rows));
    foreach ($rows as &$row) {
      $code = (int) trim((string) ($row['codigo'] ?? ''));
      $row['avaluo_catastral'] = $appraisals[$code][self::APPRAISAL_META] ?? '';
      $row['fecha_avaluo'] = $appraisals[$code][self::APPRAISAL_DATE_META] ?? '';
      $row['cambio_precio'] = $appraisals[$code][CommercialPropertyEntryService::PRICE_CHANGED_META] ?? '';
      $row['cambio_avaluo'] = $appraisals[$code][CommercialPropertyEntryService::APPRAISAL_CHANGED_META] ?? '';
    }
    unset($row);
    return $rows;
  }

  /**
   * Avalúo, fecha del avalúo y fechas de cambio del precio y del avalúo de cada código: la meta no vacía más reciente
   * de cada una.
   * @param list<int> $codes
   * @return array<int,array<string,string>>
   */
  private function appraisals(array $codes): array
  {
    $codes = array_values(array_unique(array_filter($codes, static fn(int $code): bool => $code > 0)));
    $out = [];
    foreach (array_chunk($codes, 500) as $chunk) {
      $sql = 'SELECT `post_id`, `meta_key`, `meta_value` FROM `' . $this->db->table('postmeta') . '` WHERE `meta_key` IN (?, ?, ?, ?) AND `post_id` IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY `meta_id`';
      foreach ($this->db->getResults($sql, array_merge([self::APPRAISAL_META, self::APPRAISAL_DATE_META, CommercialPropertyEntryService::PRICE_CHANGED_META, CommercialPropertyEntryService::APPRAISAL_CHANGED_META], $chunk)) as $meta) {
        if (trim((string) $meta['meta_value']) !== '') $out[(int) $meta['post_id']][(string) $meta['meta_key']] = (string) $meta['meta_value'];
      }
    }
    return $out;
  }

  /** @return list<array<string,mixed>> */
  private function publicRows(?string $employeeId): array
  {
    $table = $this->db->table('jet_cct_inmuebles');
    $columns = ['codigo', 'tipo_inmueble', 'tipo_negocio', 'barrio', 'direccion', 'estado', 'id_funcionario', 'funcionario', 'precio_arriendo', 'precio_venta', 'fecha_actualizacion', 'fecha_publicacion', 'cct_modified'];
    $states = CommercialPropertiesRepository::STATUSES_PUBLIC;
    $where = 'TRIM(COALESCE(`estado`, \'\')) IN (' . implode(',', array_fill(0, count($states), '?')) . ')';
    $args = $states;
    if ($employeeId !== null) {
      $where .= ' AND TRIM(COALESCE(`id_funcionario`, \'\')) = ?';
      $args[] = $employeeId;
    }
    return $this->db->getResults('SELECT `' . implode('`, `', $columns) . '` FROM `' . $table . '` WHERE ' . $where . ' ORDER BY `_ID` DESC', $args);
  }

}
