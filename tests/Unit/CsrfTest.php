<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Core\Csrf;

final class CsrfTest extends TestCase
{
  protected function setUp(): void
  {
    $_SESSION = [];
  }

  public function testOpeningThePanelAgainKeepsTheTokenOfTheOtherTabValid(): void
  {
    $csrf = new Csrf('secreto');
    $firstTab = $csrf->token('commercial_nonce');
    $secondTab = $csrf->token('commercial_nonce');

    self::assertSame($firstTab, $secondTab);
    self::assertTrue($csrf->verify('commercial_nonce', $firstTab, false));
    self::assertFalse($csrf->verify('commercial_nonce', 'otro|token', false));
  }

  public function testSingleUseTokensAreReplacedAfterUse(): void
  {
    $csrf = new Csrf('secreto');
    $token = $csrf->token('login');

    self::assertTrue($csrf->verify('login', $token));
    self::assertFalse($csrf->verify('login', $token));
    self::assertNotSame($token, $csrf->token('login'));
  }

  #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
  public function testSigningInAgainKeepsOpenFormsOnlyForTheSamePerson(): void
  {
    ini_set('session.use_cookies', '0');
    session_cache_limiter('');
    session_start();
    $enter = new \ReflectionMethod(\SCM\Core\Auth::class, 'establishSession');
    $auth = (new \ReflectionClass(\SCM\Core\Auth::class))->newInstanceWithoutConstructor();
    $_SESSION = ['scm_logged_in' => true, 'scm_employee_id' => '101'];
    $csrf = new Csrf('secreto');
    $open = $csrf->token('commercial_nonce');

    $enter->invoke($auth, ['_ID' => 1, 'id_empleado' => '101'], 'a');
    self::assertTrue($csrf->verify('commercial_nonce', $open, false));
    $enter->invoke($auth, ['_ID' => 2, 'id_empleado' => '202'], 'b');
    self::assertFalse($csrf->verify('commercial_nonce', $open, false));
  }
}
