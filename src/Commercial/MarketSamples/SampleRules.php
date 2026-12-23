<?php

declare(strict_types=1);

namespace SCM\Commercial\MarketSamples;

use SCM\Commercial\Tools\PropertyMapService;

/**
 * Reglas del 2.4D para leer las muestras del valor por m²: qué muestra se puede comparar directamente (mismo barrio, tipo
 * y modalidad, y área entre 80 % y 120 % de la del inmueble) y por qué las demás no. Solo informan: el ±15 % y lo que
 * bloquea la publicación siguen en CommercialPriceReview. Lo que falta se dice; nunca se reemplaza por algo parecido.
 */
final class SampleRules
{
  public const AREA_MIN = 0.8;
  public const AREA_MAX = 1.2;
  private const LAND = ['lote', 'casa lote'];
  /** Lo que hay que confirmar antes de decidir y las muestras no dicen. */
  private const CONFIRM = [
    'lote' => 'frente, vía, uso permitido y capacidad edificable',
    'casa lote' => 'frente, vía, uso permitido y capacidad edificable',
    'local' => 'si está en centro comercial, el acceso, el piso, el frente y si el área es privada o construida',
    'oficina' => 'el piso, los parqueaderos y si el área es privada o construida',
    'bodega' => 'la altura, el acceso de camiones y el área de patio',
  ];

  /** El mismo barrio escrito distinto: sin tildes, mayúsculas, artículo inicial ni «área urbana». «Cartagena» no es un barrio. */
  public static function barrioKey(string $barrio): string
  {
    $key = PropertyMapService::normalize($barrio);
    $key = (string) preg_replace('/\s+area urbana$/', '', $key);
    $key = (string) preg_replace('/^(?:barrio|br)\s+/', '', $key);
    $key = (string) preg_replace('/^(?:el|la|los|las)\s+(?=\S)/', '', $key);
    return in_array($key, ['cartagena', 'cartagena de indias'], true) ? '' : str_replace(' ', '', $key);
  }

  /** @return list<string> Por qué no se compara directamente; vacío = pasa. */
  public static function reasons(string $barrio, float $area, string $subjectBarrio, float $subjectArea): array
  {
    $out = [];
    $key = self::barrioKey($barrio);
    if ($key === '') $out[] = 'Sin barrio';
    elseif ($key !== self::barrioKey($subjectBarrio)) $out[] = 'Otro barrio';
    if ($area <= 0) $out[] = 'Sin área';
    elseif ($subjectArea > 0) {
      $ratio = $area / $subjectArea;
      if ($ratio < self::AREA_MIN) $out[] = 'Área menor (' . self::percent($ratio) . ' del inmueble)';
      elseif ($ratio > self::AREA_MAX) $out[] = 'Área mayor (' . self::percent($ratio) . ' del inmueble)';
    }
    return $out;
  }

  /**
   * Las muestras propias de un modo de la revisión, cada una con sus motivos, y lo que hay que tener en cuenta al leerlas.
   * @param array<string,mixed> $check @param array<string,mixed> $mode
   * @return array{items:list<array<string,mixed>>,pass:int,others:int,notices:list<array{tone:string,text:string}>}
   */
  public static function assess(array $check, array $mode): array
  {
    $barrio = (string) ($check['barrio'] ?? '');
    $area = (float) ($check['area'] ?? 0);
    $items = [];
    $pass = $others = 0;
    foreach ($mode['items'] ?? [] as $item) {
      $reasons = self::reasons((string) ($item['barrio'] ?? ''), (float) ($item['area'] ?? 0), $barrio, $area);
      if ($reasons === []) $pass++;
      if (in_array('Otro barrio', $reasons, true)) $others++;
      $items[] = ['motivos' => $reasons] + $item;
    }
    $minimum = max(1, (int) ($check['min_samples'] ?? 1));
    $total = count($items);
    $notices = [];
    if ($others > 0) $notices[] = ['tone' => 'alert', 'text' => 'Referencia de otras zonas: ' . $others . ' de ' . $total . ($total === 1 ? ' muestra es' : ' muestras son') . ' de otro barrio.'];
    $notices[] = $pass < $minimum
      ? ['tone' => 'alert', 'text' => 'Muestra insuficiente: ' . ($pass === 0 ? 'ninguna muestra pasa' : ($pass === 1 ? 'solo 1 muestra pasa' : 'solo ' . $pass . ' muestras pasan')) . ' el filtro de barrio y área (mínimo ' . $minimum . '). La variación es una alerta: no confirma el precio ni pide subirlo o bajarlo.']
      : ['tone' => 'info', 'text' => $pass . ' muestras pasan el filtro de barrio y área.'];
    $missing = (int) ($mode['sin_area'] ?? 0);
    if ($missing > 0) $notices[] = ['tone' => 'info', 'text' => ($missing === 1 ? '1 inmueble parecido no tiene' : $missing . ' inmuebles parecidos no tienen') . ' el área registrada y no se comparan.'];
    $type = mb_strtolower(trim((string) ($check['tipo'] ?? '')), 'UTF-8');
    $built = (float) ($check['area_construida'] ?? 0);
    if (in_array($type, self::LAND, true) && $built > 0) {
      $notices[] = ['tone' => 'alert', 'text' => 'Terreno y construcción van aparte: el valor por m² es solo del suelo (' . self::area($area) . '). Tiene además ' . self::area($built) . ' construidos, que este valor no separa.'];
    }
    if (isset(self::CONFIRM[$type])) $notices[] = ['tone' => 'info', 'text' => 'Antes de decidir, confirma ' . self::CONFIRM[$type] . '.'];
    return ['items' => $items, 'pass' => $pass, 'others' => $others, 'notices' => $notices];
  }

  public static function area(float $value): string
  {
    return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',') . ' m²';
  }

  private static function percent(float $ratio): string
  {
    return number_format($ratio * 100, $ratio < 10 ? 1 : 0, ',', '.') . ' %';
  }
}
