<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\OwnerNotices\OwnerReport;
use SCM\Commercial\OwnerNotices\OwnerReportSource;
use SCM\Views\OwnerReportView;

final class OwnerReportTest extends TestCase
{
  private int $now;

  protected function setUp(): void
  {
    $this->now = (int) strtotime('2026-12-22 10:00:00');
  }

  /** @param array<string,mixed> $unit @param list<array<string,mixed>> $prices @param array<string,mixed> $ad @param list<int> $similar @param array<string,int> $losses @return array<string,mixed> */
  private function report(array $unit = [], array $prices = [], array $ad = ['fotos' => 20, 'video' => true], array $similar = [], array $losses = []): array
  {
    return OwnerReport::compose($unit + ['leads' => 1, 'toques' => null, 'cotizaciones' => 3, 'visitas' => 0, 'contratos' => 0, 'destacados' => 0, 'desde' => '2026-08-13', 'hasta' => '2026-12-22', 'inicio_ciclo' => '2026-08-13', 'portales_detalle' => []], $similar, $prices, $ad, $losses, 'corte-x', $this->now);
  }

  public function testUnknownIsNeverZero(): void
  {
    $html = OwnerReportView::body($this->report(['visitas' => null]));
    self::assertStringContainsString('Por confirmar', $html);
    self::assertStringNotContainsString('Conversaciones de seguimiento', $html, 'Lo que no quedó registrado se omite.');
    self::assertStringContainsString('Conversaciones de seguimiento', OwnerReportView::body($this->report(['toques' => 2])));
    self::assertStringContainsString('Estamos verificando los portales', $html);
    self::assertStringContainsString('131 días desde el 13 de agosto de 2026', $html);
    self::assertStringContainsString('Estamos confirmando parte', $this->report(['leads' => null, 'cotizaciones' => null, 'visitas' => null])['lectura']);
  }

  public function testPortalsStillVisibleWithTheirDate(): void
  {
    $html = OwnerReportView::body($this->report(['portales_detalle' => [['portal' => 'Finca Raíz', 'alta' => null, 'baja' => null], ['portal' => 'Proppit', 'alta' => '2026-12-21', 'baja' => null], ['portal' => 'Ciencuadras', 'alta' => null, 'baja' => '2026-12-20']]]));
    self::assertStringContainsString('Finca Raíz · Proppit (desde el 21 de diciembre de 2026) · Página web', $html);
    self::assertStringNotContainsString('Ciencuadras', $html);
  }

  public function testThePriceIsComparedButNeverCut(): void
  {
    $price = static fn(float $own): array => [['modo' => 'Arriendo', 'm2' => $own, 'promedio' => 20000.0, 'n' => 6, 'zona' => 'Crespo']];
    $high = $this->report([], $price(27000));
    self::assertStringContainsString('35 % por encima del promedio de inmuebles parecidos', $high['lectura']);
    self::assertStringContainsString('Revisar con usted el precio', $high['propuestas'][0]);
    self::assertStringContainsString('6 inmuebles parecidos publicados en Crespo', OwnerReportView::body($high));
    self::assertStringNotContainsString('por encima', $this->report([], $price(21000))['lectura']);
    $all = json_encode([$high, $this->report()], JSON_UNESCAPED_UNICODE);
    foreach (['baj', 'rebaj', 'descuento', 'sobreprecio'] as $word) self::assertStringNotContainsString($word, (string) $all);
    self::assertSame([], $this->report()['precio'], 'Sin parecidos suficientes no se compara.');
  }

  public function testSimilarTimeNeedsEnoughProperties(): void
  {
    self::assertNull($this->report([], [], ['fotos' => 5, 'video' => false], [10, 20, 30, 40])['rotacion']);
    self::assertSame(['dias' => 131, 'mediana' => 30, 'n' => 5], $this->report([], [], ['fotos' => 5, 'video' => false], [50, 10, 30, 20, 40])['rotacion']);
  }

  public function testTwoActionsAndANewReview(): void
  {
    $proposals = $this->report([], [], ['fotos' => 4, 'video' => false])['propuestas'];
    self::assertSame(['Renovar las fotos del anuncio y grabarle un video.', 'Verificar cómo se está viendo el anuncio en los portales inmobiliarios.', 'Revisar los resultados de nuevo en 15 días.'], $proposals);
    self::assertStringNotContainsString('fotos', implode(' ', $this->report([], [], ['fotos' => null, 'video' => true])['propuestas']), 'Si no se sabe cuántas hay, no se opina.');
  }

  public function testReasonsAreGroupedWithoutInternalWords(): void
  {
    self::assertSame([['nombre' => 'Precio o presupuesto', 'n' => 2], ['nombre' => 'Otros motivos', 'n' => 2]], $this->report([], [], ['fotos' => 20, 'video' => true], [], ['atencion' => 1, 'precio' => 2, 'contacto' => 1])['motivos']);
  }

  public function testTheSummaryForWhatsApp(): void
  {
    self::assertSame('1 persona interesada · ofrecido 3 veces a clientes', OwnerReport::summary($this->report()));
    self::assertSame('en promoción, sin movimientos nuevos por ahora', OwnerReport::summary($this->report(['leads' => 0, 'cotizaciones' => 0, 'visitas' => null])));
  }

  public function testTheCutIsReusedAndAnOldOneIsNotEnough(): void
  {
    $directory = sys_get_temp_dir() . '/scm-corte-' . bin2hex(random_bytes(6));
    $calls = 0;
    $works = true;
    $source = static function () use ($directory, &$calls, &$works): OwnerReportSource {
      return new OwnerReportSource($directory, static function () use (&$calls, &$works): ?array {
        $calls++;
        return $works ? ['success' => true, 'corte' => ['id' => 'c1'], 'inmuebles' => [['tipo' => 'Casa', 'modalidad' => 'venta', 'promocion' => ['codigo' => '7', 'estado' => 'al_dia', 'leads' => 0]], ['promocion' => ['codigo' => '8', 'estado' => 'no_publico', 'leads' => 0]]]] : null;
      });
    };
    self::assertSame(['7'], array_map('strval', array_keys($source()->load($this->now)['inmuebles'])), 'Solo los públicos.');
    $source()->load($this->now + 600);
    self::assertSame(1, $calls, 'Se guarda una hora.');
    $works = false;
    self::assertSame('c1', $source()->load($this->now + 7200)['corte'], 'Si Reportes falla sirve el último corte del día.');
    $this->expectExceptionMessage('no entregó las cifras');
    $source()->load($this->now + 2 * 86400);
  }

  public function testItSaysWhenTheKeyIsMissing(): void
  {
    $source = new OwnerReportSource(sys_get_temp_dir() . '/scm-corte-' . bin2hex(random_bytes(6)), static fn(): array => ['success' => true, 'inmuebles' => [['promocion' => ['estado' => 'al_dia', 'leads' => 1]]]]);
    $this->expectExceptionMessage('REPORTES_API_TOKEN');
    $source->load($this->now);
  }
}
