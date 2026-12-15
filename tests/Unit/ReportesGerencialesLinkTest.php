<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Support\ReportesGerencialesLink;

final class ReportesGerencialesLinkTest extends TestCase
{
  private const SECRET = 'clave-de-prueba-con-mas-de-32-caracteres-123';

  private static function decode(string $text): string
  {
    $text = strtr($text, '-_', '+/');
    return (string) base64_decode($text . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
  }

  public function testElEnlaceLlevaElFuncionarioFirmadoComoLoVerificaReportes(): void
  {
    $url = ReportesGerencialesLink::signed('https://reportes.test/dashboard?anio=2026', '1508', self::SECRET, 1_800_000_000);
    self::assertStringStartsWith('https://reportes.test/dashboard?anio=2026&acceso=', $url);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    [$body, $signature] = explode('.', (string) $query['acceso']);
    // Misma firma que AccesoFirma::verificar de Reportes: hmac_sha256 del cuerpo en base64url.
    self::assertSame(rtrim(strtr(base64_encode(hash_hmac('sha256', $body, self::SECRET, true)), '+/', '-_'), '='), $signature);
    $payload = json_decode(self::decode($body), true);
    self::assertSame('enlace', $payload['t']);
    self::assertSame('1508', $payload['id']);
    self::assertSame(1_800_000_000 + 600, $payload['exp']);
  }

  public function testSinSecretoOSinFuncionarioVaLaDireccionTalCual(): void
  {
    self::assertSame('https://reportes.test/x', ReportesGerencialesLink::signed('https://reportes.test/x', '1508', ''));
    self::assertSame('https://reportes.test/x', ReportesGerencialesLink::signed('https://reportes.test/x', '', self::SECRET));
    self::assertSame('https://reportes.test/x', ReportesGerencialesLink::signed('https://reportes.test/x', '15 08', self::SECRET));
    self::assertStringContainsString('?acceso=', ReportesGerencialesLink::signed('https://reportes.test/x', '1508', self::SECRET));
  }
}
