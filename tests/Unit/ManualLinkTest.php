<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Support\ManualLink;

/** Botón «Ver guía»: enlace al Manual Digital SKC con la pestaña actual y el autologin de ActaAutologin. */
final class ManualLinkTest extends TestCase
{
  private const SECRET = '0123456789abcdef0123456789abcdef0123';

  public function testLinksToCurrentTabWithSignedEmployeeToken(): void
  {
    $url = ManualLink::url('https://ejemplo.test/manual/', 'comercial', 'calendario', 'team', 'E100', self::SECRET);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    self::assertStringStartsWith('https://ejemplo.test/manual/index.php?', $url);
    self::assertSame('comercial', $query['app']);
    self::assertSame('calendario', $query['tab']);
    self::assertSame('team', $query['subtab']);
    self::assertSame('E100', $query['id_empleado']);
    self::assertSame(hash_hmac('sha256', 'acta-autologin|E100', self::SECRET), $query['token']);
  }

  public function testBaseUrlEndingInIndexPhpDoesNotRepeatIt(): void
  {
    $url = ManualLink::url('https://ejemplo.test/index.php', 'comercial', 'inicio');

    self::assertSame('https://ejemplo.test/index.php?app=comercial&tab=inicio', $url);
  }

  public function testWithoutSecretOrEmployeeTheLinkHasNoCredentials(): void
  {
    foreach ([ManualLink::url('https://ejemplo.test/manual', 'comercial', 'inicio', '', 'E100', ''), ManualLink::url('https://ejemplo.test/manual', 'comercial', 'inicio', '', '', self::SECRET), ManualLink::url('https://ejemplo.test/manual', 'comercial', 'inicio', '', 'E100', 'corto')] as $url) {
      self::assertStringNotContainsString('token=', $url);
      self::assertStringNotContainsString('id_empleado=', $url);
    }
  }

  public function testIgnoresUnexpectedTabValuesAndEmptyBase(): void
  {
    self::assertSame('https://ejemplo.test/manual/index.php?app=comercial', ManualLink::url('https://ejemplo.test/manual', 'comercial', '../x', 'y'));
    self::assertSame('', ManualLink::url('', 'comercial', 'inicio'));
  }
}
