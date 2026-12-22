<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SCM\Core\Auth;
use SCM\Core\Csrf;
use SCM\Core\Database;
use SCM\Core\StaffLogin;
use SCM\Http\Controller\SessionController;
use SCM\Support\FileRateLimiter;

/** Sesión cerrada con el panel abierto: entrar de nuevo sin recargar (scm-session.js, public/sesion.php). */
#[RunTestsInSeparateProcesses]
final class SessionControllerTest extends TestCase
{
  private Csrf $csrf;
  private SessionController $controller;
  private string $limits;

  protected function setUp(): void
  {
    ini_set('session.use_cookies', '0');
    session_cache_limiter('');
    session_start();
    $_SESSION = [];
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, rol TEXT, id_cargo TEXT, activo TEXT, user_others_apss TEXT, pass_others_apss TEXT)');
    $db = new Database($pdo);
    foreach ([[7, '1508', 'Kellys', 'kellys'], [8, '5', 'Jocabeth', 'jocabeth']] as [$id, $employee, $name, $user]) {
      $db->insert('wp_jet_cct_funcionarios', ['_ID' => $id, 'id_empleado' => $employee, 'nombre' => $name, 'rol' => '', 'id_cargo' => '9', 'activo' => 'Si', 'user_others_apss' => $user, 'pass_others_apss' => password_hash('clave-de-prueba', PASSWORD_BCRYPT, ['cost' => 4])]);
    }
    $this->limits = sys_get_temp_dir() . '/scm-sesion-' . bin2hex(random_bytes(4));
    $this->csrf = new Csrf('secreto');
    $this->controller = new SessionController($this->csrf, new StaffLogin(new Auth($db), new FileRateLimiter($this->limits), '127.0.0.1'));
  }

  protected function tearDown(): void
  {
    foreach (glob($this->limits . '/*') ?: [] as $file) unlink($file);
    if (is_dir($this->limits)) rmdir($this->limits);
  }

  /** @return array{0:int,1:array<string,mixed>} */
  private function enter(string $user, string $pass, string $owner = '7'): array
  {
    [, $body] = $this->controller->handle('GET', ['persona' => $owner], []);
    return $this->controller->handle('POST', [], ['username' => $user, 'password' => $pass, 'persona' => $owner, '_csrf_token' => $body['data']['csrf'] ?? '']);
  }

  public function testClosedSessionIsReportedAndTheSamePersonGetsNewTokens(): void
  {
    [$status, $body] = $this->controller->handle('GET', ['persona' => '7'], []);
    self::assertSame([200, false, false], [$status, $body['data']['abierta'], $body['data']['misma']]);
    self::assertArrayNotHasKey('tokens', $body['data']);

    [$status, $body] = $this->enter('kellys', 'clave-de-prueba');
    self::assertSame([200, true], [$status, $body['data']['misma']]);
    self::assertTrue($this->csrf->verify('commercial_nonce', $body['data']['tokens']['panel'], false));
    self::assertTrue($this->csrf->verify('precaptacion_nonce', $body['data']['tokens']['precaptacion'], false));
  }

  public function testAnotherPersonNeverGetsTheTokensOfThePage(): void
  {
    [$status, $body] = $this->enter('jocabeth', 'clave-de-prueba');
    self::assertSame(409, $status);
    self::assertArrayNotHasKey('tokens', $body['data']);
    self::assertStringContainsString('Entraste como Jocabeth', $body['data']['message']);
    self::assertArrayNotHasKey('tokens', $this->controller->handle('GET', [], [])[1]['data'], 'Sin decir de quién es la página, tampoco.');
    self::assertSame(200, $this->enter('kellys', 'clave-de-prueba')[0], 'Su dueña puede entrar encima.');
  }

  public function testWrongPasswordMissingTokenAndTooManyAttempts(): void
  {
    self::assertSame(422, $this->controller->handle('POST', [], ['username' => 'kellys', 'password' => 'clave-de-prueba', 'persona' => '7'])[0], 'Sin token no entra.');
    self::assertFalse(Auth::isLoggedIn());
    for ($i = 0; $i < 10; $i++) self::assertSame('Usuario o contraseña incorrectos.', $this->enter('kellys', 'mala')[1]['data']['message']);
    self::assertSame(429, $this->enter('kellys', 'clave-de-prueba')[0]);
  }

  public function testSessionClosesOnlyAfterIdleHours(): void
  {
    $this->enter('kellys', 'clave-de-prueba');
    $_SESSION['scm_last_activity'] = time() - Auth::IDLE_SECONDS + 60;
    self::assertTrue(Auth::isLoggedIn());
    self::assertGreaterThanOrEqual(time() - 1, $_SESSION['scm_last_activity'], 'Usar el panel la mantiene viva.');
    $_SESSION['scm_last_activity'] = time() - Auth::IDLE_SECONDS - 60;
    self::assertFalse(Auth::isLoggedIn());
    self::assertArrayNotHasKey('scm_user_id', $_SESSION);
  }
}
