<?php

declare(strict_types=1);

namespace SCM\Commercial\OwnerNotices;

/**
 * Qué dice el informe de promoción de un inmueble. Es una foto: se arma al enviar el aviso y se guarda con él, para que el
 * propietario vea siempre lo mismo que se le envió.
 *
 * Reglas: una cifra que no se puede asegurar dice «Por confirmar» o no sale, nunca cero; del precio solo se compara con
 * suficientes inmuebles parecidos y nunca se sugiere una rebaja; y no lleva dirección, datos de clientes ni textos de tareas.
 */
final class OwnerReport
{
  public const VERSION = 1;
  /** Con menos inmuebles parecidos no se compara el tiempo en promoción. */
  private const MIN_SIMILAR = 5;
  /** Con menos fotos se propone renovarlas. */
  private const FEW_PHOTOS = 10;
  /** Hasta esta diferencia el precio está en el rango de los parecidos. */
  private const CLOSE_PRICE = 10;
  /** Categoría del motivo (ClosureCatalog) => cómo se le dice al propietario. Lo demás se suma en «Otros motivos». */
  private const LOSSES = ['precio' => 'Precio o presupuesto', 'requisitos' => 'Requisitos del cliente', 'personal' => 'Decisión personal del cliente', 'inmueble' => 'Características del inmueble', 'inventario' => 'Buscaba otra cosa'];

  /**
   * @param array<string,mixed> $unit Los datos de Reportes (OwnerReportSource).
   * @param list<int> $similarDays Días en promoción de los parecidos, sin este.
   * @param list<array{modo:string,m2:float,promedio:float,n:int,zona:string}> $prices Solo los que se pueden comparar.
   * @param array{fotos:?int,video:bool} $ad
   * @param array<string,int> $losses categoría => tareas que no se concretaron
   * @param int $reviewDays Días para la revisión que se le promete (OwnerReportReviews).
   * @return array<string,mixed>
   */
  public static function compose(array $unit, array $similarDays, array $prices, array $ad, array $losses, string $cut, int $now, int $reviewDays = OwnerReportReviews::DEFAULT_DAYS): array
  {
    $figures = [];
    foreach (['leads' => ['Personas interesadas', 'Preguntaron por su inmueble'], 'cotizaciones' => ['Veces que lo ofrecimos', 'En cotizaciones enviadas a clientes'], 'visitas' => ['Visitas realizadas', 'Con clientes'], 'toques' => ['Conversaciones de seguimiento', 'Con respuesta del interesado']] as $key => [$label, $help]) {
      $value = $unit[$key] ?? null;
      // Las conversaciones que no quedaron registradas no se pueden contar: se omite en vez de decir que faltan.
      if ($key === 'toques' && !$value) continue;
      $figures[] = ['clave' => $key, 'nombre' => $label, 'ayuda' => $help, 'valor' => $value === null ? null : (int) $value];
    }
    $portals = [];
    foreach ((array) ($unit['portales_detalle'] ?? []) as $portal) {
      if (!empty($portal['baja'])) continue;
      $portals[] = ['nombre' => (string) ($portal['portal'] ?? ''), 'desde' => (string) ($portal['alta'] ?? '')];
    }
    $started = self::time((string) ($unit['inicio_ciclo'] ?? ''));
    $days = $started > 0 ? max(0, intdiv($now - $started, 86400)) : null;
    sort($similarDays);
    $n = count($similarDays);
    $rotation = $days !== null && $n >= self::MIN_SIMILAR ? ['dias' => $days, 'mediana' => (int) round(($similarDays[intdiv($n - 1, 2)] + $similarDays[intdiv($n, 2)]) / 2), 'n' => $n] : null;
    $market = [];
    foreach ($prices as $price) {
      if ($price['promedio'] <= 0) continue;
      $market[] = ['modo' => $price['modo'], 'm2' => (int) round($price['m2']), 'promedio' => (int) round($price['promedio']), 'n' => $price['n'], 'zona' => $price['zona'], 'variacion' => (int) round(($price['m2'] / $price['promedio'] - 1) * 100)];
    }
    $reasons = [];
    foreach ($losses as $category => $count) {
      $label = self::LOSSES[$category] ?? 'Otros motivos';
      $reasons[$label] = ($reasons[$label] ?? 0) + $count;
    }
    arsort($reasons);
    // «Otros motivos» siempre va al final.
    if (isset($reasons['Otros motivos'])) $reasons = array_diff_key($reasons, ['Otros motivos' => 0]) + ['Otros motivos' => $reasons['Otros motivos']];
    $report = [
      'v' => self::VERSION, 'corte' => $cut, 'generado' => $now, 'desde' => (string) ($unit['desde'] ?? ''), 'hasta' => (string) ($unit['hasta'] ?? ''),
      'actualizado' => (string) ($unit['validado'] ?? ''), 'publicado' => $started > 0 ? date('Y-m-d', $started) : '', 'dias' => $days,
      'cifras' => $figures, 'portales' => $portals, 'destacados' => (int) ($unit['destacados'] ?? 0), 'precio' => $market, 'rotacion' => $rotation, 'anuncio' => $ad,
      'motivos' => array_map(static fn(string $label, int $count): array => ['nombre' => $label, 'n' => $count], array_keys($reasons), array_values($reasons)),
    ];
    return $report + ['lectura' => self::reading($unit, $market), 'propuestas' => self::proposals($unit, $market, $ad, $portals, $reviewDays)];
  }

  /** @param array<string,mixed> $unit @param list<array<string,mixed>> $market */
  private static function reading(array $unit, array $market): string
  {
    $leads = $unit['leads'] ?? null;
    $quotes = $unit['cotizaciones'] ?? null;
    $visits = $unit['visitas'] ?? null;
    $text = match (true) {
      (int) ($unit['contratos'] ?? 0) > 0 => 'Hay un negocio registrado con su inmueble en este período. Confirmemos juntos si sigue en promoción.',
      (int) $visits > 0 => 'Su inmueble ya recibió visitas. Lo que comentaron los clientes nos ayuda a definir qué ajustar para cerrar el negocio.',
      (int) $quotes > 0 && $visits === 0 => 'Lo hemos ofrecido a clientes, pero todavía no se concreta una visita. Vale la pena revisar qué los haría decidirse a conocerlo.',
      (int) $quotes > 0 => 'Lo hemos ofrecido a clientes que buscan algo parecido. El siguiente paso es convertir ese interés en visitas.',
      (int) $leads > 0 => 'Hay personas interesadas, pero el interés todavía no avanza a una propuesta.',
      $leads === 0 && $quotes === 0 => 'En este período no quedó registrado interés por su inmueble. Conviene renovar su presentación y su visibilidad.',
      default => 'Estamos confirmando parte de la actividad de este período. Lo que mostramos ya está verificado.',
    };
    foreach ($market as $price) {
      if (abs($price['variacion']) <= self::CLOSE_PRICE) continue;
      $text .= ' Su precio de ' . mb_strtolower($price['modo'], 'UTF-8') . ' por metro cuadrado está ' . abs($price['variacion']) . ' % ' . ($price['variacion'] > 0 ? 'por encima' : 'por debajo') . ' del promedio de inmuebles parecidos.';
      break;
    }
    return $text;
  }

  /**
   * Dos o tres acciones, según lo que muestran los datos.
   * @param array<string,mixed> $unit @param list<array<string,mixed>> $market @param array{fotos:?int,video:bool} $ad @param list<array<string,mixed>> $portals
   * @return list<string>
   */
  private static function proposals(array $unit, array $market, array $ad, array $portals, int $reviewDays): array
  {
    $out = [];
    if (array_filter($market, static fn(array $price): bool => $price['variacion'] > self::CLOSE_PRICE) !== []) $out[] = 'Revisar con usted el precio frente a los inmuebles parecidos que hay hoy en el mercado.';
    if ($ad['fotos'] !== null && $ad['fotos'] < self::FEW_PHOTOS) $out[] = 'Renovar las fotos del anuncio' . ($ad['video'] ? '.' : ' y grabarle un video.');
    elseif (!$ad['video']) $out[] = 'Grabar un video para que los clientes lo conozcan antes de visitarlo.';
    if ($portals === []) $out[] = 'Verificar cómo se está viendo el anuncio en los portales inmobiliarios.';
    elseif ((int) ($unit['destacados'] ?? 0) === 0 && (int) ($unit['leads'] ?? 0) === 0) $out[] = 'Darle más visibilidad al anuncio en los portales.';
    return array_merge(array_slice($out, 0, 2), ['Revisar los resultados de nuevo en ' . $reviewDays . ($reviewDays === 1 ? ' día.' : ' días.')]);
  }

  /**
   * Huella de lo que dice el informe y del precio del inmueble: si cambia, hay que aprobarlo de nuevo. Los días que pasan
   * solos (corte, tiempo en promoción y el de los parecidos) no son un cambio.
   * @param array<string,mixed>|null $report @param array<string,mixed> $property
   */
  public static function fingerprint(?array $report, array $property): string
  {
    return sha1((string) json_encode([array_diff_key($report ?? [], array_flip(['generado', 'corte', 'desde', 'hasta', 'dias', 'rotacion'])), OwnerNoticeMessenger::name($property), OwnerNoticeMessenger::price($property)], JSON_UNESCAPED_UNICODE));
  }

  /** «2 personas interesadas · 3 veces ofrecido · 1 visita», para el WhatsApp. @param array<string,mixed> $report */
  public static function summary(array $report): string
  {
    $values = array_column($report['cifras'] ?? [], 'valor', 'clave');
    $parts = [];
    foreach (['leads' => ['1 persona interesada', '%d personas interesadas'], 'cotizaciones' => ['ofrecido 1 vez a clientes', 'ofrecido %d veces a clientes'], 'visitas' => ['1 visita', '%d visitas']] as $key => [$one, $many]) {
      $value = (int) ($values[$key] ?? 0);
      if ($value > 0) $parts[] = $value === 1 ? $one : sprintf($many, $value);
    }
    $portals = count($report['portales'] ?? []);
    if ($portals > 0) $parts[] = 'publicado en ' . $portals . ($portals === 1 ? ' portal' : ' portales');
    return $parts === [] ? 'en promoción, sin movimientos nuevos por ahora' : implode(' · ', $parts);
  }

  /** «13 de agosto de 2026» */
  public static function day(string $date): string
  {
    $time = self::time($date);
    return $time > 0 ? OwnerNoticeMessenger::day($time) : '';
  }

  private static function time(string $date): int
  {
    return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1 ? (int) strtotime($date . ' 00:00:00') : 0;
  }
}
