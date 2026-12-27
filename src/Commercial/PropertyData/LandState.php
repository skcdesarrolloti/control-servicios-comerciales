<?php

declare(strict_types=1);

namespace SCM\Commercial\PropertyData;

/**
 * Qué terreno corresponde al precio de un inmueble y si está validado (SKC 3.1.9.5). Reportes tiene la misma regla
 * (backend/TerrenoOfrecido.php) y las dos cumplen resources/inmuebles/terreno-casos.json: un cambio va en los dos.
 *
 * El área de la ficha nunca se da por ofrecida: hay que decir si el precio es por todo el lote, por una parte o por varios
 * lotes. Lo validado deja de valer si después cambia el área de la ficha o el precio de esa línea.
 */
final class LandState
{
  public const SCOPES = ['total' => 'Todo el lote', 'fraccion' => 'Solo una parte del lote', 'conjunto' => 'Varios lotes juntos, con un solo precio', 'por_confirmar' => 'Falta confirmarlo'];
  public const BASES = ['total_ofrecido' => 'Por todo el terreno ofrecido', 'por_m2' => 'Por cada metro cuadrado', 'por_confirmar' => 'Falta confirmarlo'];
  public const LINES = ['arriendo' => 'Arriendo', 'venta' => 'Venta'];
  public const STATES = [
    'validado' => 'Terreno validado', 'por_validar' => 'Por validar', 'cambio' => 'Cambió después de validarse', 'sin_declarar' => 'Falta decir qué parte se ofrece',
    'sin_superficie' => 'Sin área de terreno', 'en_conjunto' => 'Va con otro lote', 'distinto_por_operacion' => 'Distinto en arriendo y en venta',
  ];

  /** Área y precios con los que se validó: si cambian, hay que validar otra vez. @param array<string,mixed> $prices */
  public static function fingerprint(?float $area, array $prices): string
  {
    $part = static fn(mixed $value): string => (float) $value > 0 ? rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') : '-';
    return $part($area) . '|' . $part($prices['arriendo'] ?? null) . '|' . $part($prices['venta'] ?? null);
  }

  /**
   * @param array<string,mixed> $prices arriendo y venta: solo las líneas que ofrece
   * @param list<array<string,mixed>> $rows Lo guardado, de lo más viejo a lo más nuevo. operacion '' = vale para las dos líneas
   * @param string $inSetOf Código del lote que lo lleva en su conjunto
   * @return array{estado:string,validado:bool,total:?float,ofrecida:?float,alcance:string,base:string,fila:?array<string,mixed>,lineas:array<string,array<string,mixed>>}
   */
  public static function resolve(?float $area, array $prices, array $rows, string $inSetOf = ''): array
  {
    $lines = array_keys(array_filter(array_intersect_key($prices, self::LINES), static fn(mixed $price): bool => (float) $price > 0)) ?: array_keys($prices) ?: ['venta'];
    $now = explode('|', self::fingerprint($area, $prices));
    $out = [];
    foreach ($lines as $line) {
      $own = array_values(array_filter($rows, static fn(array $row): bool => in_array((string) $row['operacion'], ['', $line], true)));
      $row = $own === [] ? null : $own[count($own) - 1];
      if ($row === null) {
        $out[$line] = ['estado' => $inSetOf !== '' ? 'en_conjunto' : ((float) $area > 0 ? 'sin_declarar' : 'sin_superficie'), 'total' => null, 'ofrecida' => null, 'alcance' => 'por_confirmar', 'base' => 'por_confirmar', 'fila' => null];
        continue;
      }
      $then = explode('|', (string) $row['huella']) + ['', '', ''];
      $position = $line === 'arriendo' ? 1 : 2;
      $state = (string) $row['estado'] !== 'validado' ? 'por_validar' : ($then[0] === $now[0] && $then[$position] === $now[$position] ? 'validado' : 'cambio');
      $out[$line] = ['estado' => $state, 'total' => self::number($row['total'] ?? null), 'ofrecida' => self::number($row['ofrecida'] ?? null), 'alcance' => (string) $row['alcance'], 'base' => (string) $row['base'], 'fila' => $row];
    }
    $first = $out[$lines[0]];
    foreach ($out as $line) {
      if ([$line['ofrecida'], $line['alcance'], $line['base']] !== [$first['ofrecida'], $first['alcance'], $first['base']]) {
        return ['estado' => 'distinto_por_operacion', 'validado' => false, 'total' => $first['total'], 'ofrecida' => null, 'alcance' => 'por_confirmar', 'base' => 'por_confirmar', 'fila' => null, 'lineas' => $out];
      }
      // Con una línea sin validar, lo común tampoco lo está.
      if ($line['estado'] !== 'validado' && $first['estado'] === 'validado') $first = $line;
    }
    return ['estado' => $first['estado'], 'validado' => $first['estado'] === 'validado'] + $first + ['lineas' => $out];
  }

  private static function number(mixed $value): ?float
  {
    return is_numeric($value) && (float) $value > 0 ? round((float) $value, 2) : null;
  }
}
