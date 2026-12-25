<?php

declare(strict_types=1);

namespace SCM\Commercial\Signs;

use SCM\Core\Database;

/**
 * Cómo está el aviso en fachada de un inmueble que lleva aviso: por colocar, al día, por vencer o vencido. Es la única regla:
 * la usan Avisos en fachada (CommercialTicketsRepository) y las cifras por ruta (RouteCatalog::signs). Reportes tiene la misma
 * en backend/ReporteAvisosEnFachada.php: un cambio va en los dos.
 *
 * Los plazos son los que comparten los paneles en wp_jet_cct_confi_sistema. Un aviso colocado sin fecha de aviso ni de retoque
 * sale al día, como siempre, pero con sin_fecha: no se sabe si lo está.
 */
final class SignState
{
  /** funcion de confi_sistema => días si no está. */
  public const LIMITS = ['dias-atraso-aviso-nuevo' => 5, 'dia-retoque-arriendo' => 45, 'dia-retoque-venta' => 60, 'dia-retoque-arriendo-venta' => 70];
  /** Días antes de vencer en que ya sale por vencer. */
  public const ALERT_DAYS = 10;

  /** @return array<string,int> */
  public static function limits(Database $db): array
  {
    $out = self::LIMITS;
    $keys = array_keys(self::LIMITS);
    // En orden: si un plazo está repetido vale la última fila, como en el resto del panel.
    foreach ($db->getResults('SELECT `funcion`, `valor` FROM `' . $db->table('jet_cct_confi_sistema') . '` WHERE `funcion` IN (' . implode(',', array_fill(0, count($keys), '?')) . ') ORDER BY `_ID`', $keys) as $row) {
      $key = trim((string) $row['funcion']);
      if (isset($out[$key])) $out[$key] = is_numeric($row['valor'] ?? null) ? (int) $row['valor'] : self::LIMITS[$key];
    }
    return $out;
  }

  /**
   * @param array<string,mixed> $row presenta_aviso, tipo_negocio, fecha_retoque, fecha_aviso, fecha_captacion y cct_created
   * @param array<string,int> $limits limits()
   * @return array{status:string,label:string,days:int,max:int,colocado:bool,sin_fecha:bool,desde:int}
   */
  public static function evaluate(array $row, array $limits, int $now): array
  {
    $limits += self::LIMITS;
    $placed = str_contains(mb_strtolower(trim((string) ($row['presenta_aviso'] ?? '')), 'UTF-8'), 'si');
    [$first, $second] = $placed ? ['fecha_retoque', 'fecha_aviso'] : ['fecha_captacion', 'cct_created'];
    $from = self::time($row[$first] ?? null) ?: self::time($row[$second] ?? null);
    $days = $from > 0 ? max(0, (int) floor(($now - $from) / 86400)) : 0;
    $max = $placed ? self::retouchLimit((string) ($row['tipo_negocio'] ?? ''), $limits) : $limits['dias-atraso-aviso-nuevo'];
    [$status, $label] = match (true) {
      !$placed => $days > $max ? ['instalacion_atrasada', 'Aviso nuevo atrasado'] : ['ok', 'Aviso nuevo al día'],
      $days >= $max => ['retoque_vencido', 'Retoque vencido'],
      $days >= max(0, $max - self::ALERT_DAYS) => ['retoque_alerta', 'Retoque por vencer'],
      default => ['ok', 'Aviso al día'],
    };
    return ['status' => $status, 'label' => $label, 'days' => $days, 'max' => $max, 'colocado' => $placed, 'sin_fecha' => $from <= 0, 'desde' => $from];
  }

  /** @param array<string,int> $limits */
  private static function retouchLimit(string $business, array $limits): int
  {
    $type = mb_strtolower($business, 'UTF-8');
    [$rent, $sale] = [str_contains($type, 'arriendo'), str_contains($type, 'venta')];
    return $limits[$rent && !$sale ? 'dia-retoque-arriendo' : ($sale && !$rent ? 'dia-retoque-venta' : 'dia-retoque-arriendo-venta')];
  }

  /** Una fecha guardada como número o como texto; 0 si no hay. */
  public static function time(mixed $value): int
  {
    if (is_numeric($value)) return max(0, (int) $value);
    $value = trim((string) $value);
    if ($value === '' || str_contains($value, '0000-00-00')) return 0;
    return max(0, (int) strtotime($value));
  }
}
