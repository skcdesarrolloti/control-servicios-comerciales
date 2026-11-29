<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\PromotionTermsPdf;

/** PDF de términos y condiciones que recibe el propietario al publicarse su inmueble. */
final class PromotionTermsPdfTest extends TestCase
{
  public function testTheDocumentHasTheLetterheadAllSectionsAndSaysConsultor(): void
  {
    $html = PromotionTermsPdf::html();
    self::assertStringContainsString('url(data:image/jpeg;base64,', $html, 'Membrete de fondo en cada hoja.');
    self::assertSame(14, substr_count($html, '<section class="td-section">'));
    self::assertStringContainsString('Tarifas y transparencia comercial', $html);
    self::assertStringContainsString('10% + IVA', $html);
    self::assertStringContainsString('asignación de consultor/a', $html);
    self::assertStringNotContainsString('asesor', mb_strtolower($html));
    self::assertStringContainsString('Construimos confianza, protegemos su patrimonio.', $html);
    self::assertStringContainsString('SKC SuCasa Inmobiliaria', $html);
  }

  public function testItIsGeneratedOnceAndKeptUntilTheDesignChanges(): void
  {
    $directory = sys_get_temp_dir() . '/scm-terms-' . bin2hex(random_bytes(4));
    $calls = 0;
    $pdf = new PromotionTermsPdf($directory, static function () use (&$calls): string { $calls++; return '%PDF-1.7 prueba'; });
    $path = $pdf->ensure();
    self::assertNotNull($path);
    self::assertSame('%PDF-1.7 prueba', file_get_contents($path));
    $pdf->ensure();
    self::assertSame(1, $calls, 'No se vuelve a generar si no cambió.');
    file_put_contents($path . '.huella', 'otra');
    $pdf->ensure();
    self::assertSame(2, $calls);

    // Si Chromium no responde, sirve el último guardado.
    $failing = new PromotionTermsPdf($directory, static fn(): ?string => null);
    file_put_contents($path . '.huella', 'otra');
    self::assertSame($path, $failing->ensure());
    array_map('unlink', glob($directory . '/*') ?: []);
    rmdir($directory);
  }
}
