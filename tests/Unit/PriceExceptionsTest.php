<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\PriceReview\CommercialPriceReview;
use SCM\Commercial\PriceReview\PriceExceptions;
use SCM\Commercial\PriceReview\PriceReviewRepository;
use SCM\Commercial\PriceReview\PriceReviewRequired;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialPriceReviewView;

/** Excepciones de precio: explicación con soporte, aprobada por otra persona y hasta una fecha. */
final class PriceExceptionsTest extends TestCase
{
  private const WHY = 'Tiene vista directa a la bahía y se remodeló completo este año.';
  private Database $db;
  private Settings $settings;
  private array $previous;
  /** @var list<array{to:mixed,subject:string,html:string}> */
  private array $mails = [];
  /** @var list<array{phone:string,template:string,components:list<array<string,mixed>>}> */
  private array $whatsapps = [];

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $_SESSION = ['scm_user_id' => 1, 'scm_employee_id' => '1', 'scm_user_cargo' => '11'];
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_barrios(_ID INTEGER PRIMARY KEY, barrio TEXT, ruta_asignada TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_barrios(barrio, ruta_asignada) VALUES ('Manga','8'),('Crespo','8')");
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles(_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, codigo TEXT, barrio TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, destinacion TEXT, estrato TEXT, estado TEXT, precio_venta TEXT, precio_arriendo TEXT, area_construida TEXT, area_privada TEXT, area_terreno TEXT, habitaciones TEXT, edad TEXT, parqueadero TEXT, deposito TEXT, vigilancia TEXT, pertenece_copropiedad TEXT, amoblado TEXT, id_funcionario TEXT, funcionario TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios(_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT DEFAULT "Si")');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)');
    $this->db = new Database($pdo);
    $this->settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    // El 1 está en prueba (como nace el módulo); el 5 es el consultor del inmueble, el 8 publica sin estar en prueba y el 9 es gerencia.
    foreach ([['1', 'Paula Prueba', '3001110000'], ['5', 'Laura Consultora', '3001112233'], ['8', 'Pedro Publicador', '3004445566'], ['9', 'Gina Gerente', '3007778899']] as [$employee, $name, $phone]) {
      $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => $employee, 'nombre' => $name, 'correo' => strtolower((string) strtok($name, ' ')) . '@example.test', 'celular' => $phone]);
    }
    // El sector: $5.000.000 por m² exactos.
    foreach (['A1', 'A2', 'A3'] as $code) $this->property($code, ['precio_venta' => '500000000', 'estado' => 'Publico']);
    (new CommercialInternalNotifications($this->db, $this->settings))->save([CommercialPriceReview::EVENT => ['9']]);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previous;
  }

  /** @param array<string,string> $data */
  private function property(string $code, array $data): void
  {
    $this->db->insert('wp_jet_cct_inmuebles', $data + ['cct_status' => 'publish', 'codigo' => $code, 'barrio' => 'Manga', 'tipo_inmueble' => 'Apartamento', 'tipo_negocio' => 'Venta', 'area_privada' => '100', 'estado' => 'En borrador', 'id_funcionario' => '5', 'funcionario' => 'Laura Consultora']);
  }

  /** @param array<string,string> $data */
  private function change(string $code, array $data): void
  {
    $this->db->update('wp_jet_cct_inmuebles', $data, ['codigo' => $code]);
  }

  private function service(): CommercialPriceReview
  {
    return new CommercialPriceReview($this->db, $this->settings,
      function ($to, string $subject, string $html): void { $this->mails[] = compact('to', 'subject', 'html'); },
      function (string $phone, string $template, array $components): void { $this->whatsapps[] = compact('phone', 'template', 'components'); });
  }

  /** @return array<string,mixed> */
  private function employee(string $id): array
  {
    return $this->db->getRow('SELECT * FROM wp_jet_cct_funcionarios WHERE id_empleado = ?', [$id]) ?? [];
  }

  private function blocked(int $code, string $employee): PriceReviewRequired
  {
    try { $this->service()->guardPublish($code, $this->employee($employee)); }
    catch (PriceReviewRequired $exception) { return $exception; }
    self::fail('Dejó publicar un precio fuera del rango.');
  }

  /** @param array<string,string> $input */
  private function ask(int $id, string $employee = '1', array $input = [], string $proof = 'https://panel.test/file.php?f=avaluo.pdf'): string
  {
    return $this->service()->requestException($id, $input + ['categoria_venta' => 'atributo', 'explicacion_venta' => self::WHY], static fn(): string => $proof, $this->employee($employee), time())['message'];
  }

  private static function refused(callable $work, string $text): void
  {
    try { $work(); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString($text, $exception->getMessage()); return; }
    self::fail('No se rechazó: ' . $text);
  }

  private static function day(string $when): string
  {
    return date('Y-m-d', (int) strtotime($when));
  }

  public function testTheWholeWay(): void
  {
    $this->property('900', ['precio_venta' => '700000000']);
    $first = $this->blocked(900, '1');
    $id = $first->reviewId;
    self::assertStringContainsString('pide la revisión con su soporte', $first->getMessage());
    self::assertFalse($first->details['excepcion']['pedida']);
    self::assertSame(['atributo', 'condicion'], array_column($first->details['excepcion']['modos'][0]['razones'], 'clave'), 'Está por encima: una limitación no lo explica.');
    self::assertSame([[], []], [$this->mails, $this->whatsapps], 'A gerencia no se le avisa por el intento, sino por la solicitud.');
    $manager = $this->employee('9');
    self::refused(fn() => $this->service()->resolve($id, 'autorizar', 'Está bien ese precio.', '', $manager, null, self::day('+30 days')), 'explique el precio y suba el soporte');

    // Lo que falta en la solicitud.
    self::refused(fn() => $this->ask($id, '1', ['categoria_venta' => '']), 'Elige la razón');
    self::refused(fn() => $this->ask($id, '1', ['categoria_venta' => 'limitacion']), 'no explica la diferencia');
    self::refused(fn() => $this->ask($id, '1', ['explicacion_venta' => 'Es bonito']), 'Explica con más detalle');
    self::refused(fn() => $this->service()->requestException($id, ['categoria_venta' => 'atributo', 'explicacion_venta' => self::WHY], static fn(): string => throw new \InvalidArgumentException('Sube el soporte.'), $this->employee('1'), time()), 'Sube el soporte');
    self::refused(fn() => $this->ask($id, '8'), 'Solo puede pedirla');
    self::assertFalse($this->service()->exceptions()->status($id)['abierta'], 'Nada de eso quedó guardado.');

    self::assertStringContainsString('pediste la revisión', $this->ask($id));
    self::refused(fn() => $this->ask($id), 'Ya se pidió');
    self::assertSame(['gina@example.test'], $this->mails[0]['to']);
    self::assertStringContainsString('vista directa a la bahía', $this->mails[0]['html']);
    self::assertStringContainsString('avaluo.pdf', $this->mails[0]['html']);
    self::assertSame([CommercialPriceReview::TEMPLATE_REQUEST], array_column($this->whatsapps, 'template'));
    self::assertTrue($this->blocked(900, '1')->details['excepcion']['pedida'], 'Mientras no la aprueben sigue sin publicarse.');

    // Nadie se autoriza a sí mismo: ni quien publica ni el consultor/a del inmueble, aunque tenga el permiso.
    foreach (['1', '5'] as $own) self::refused(fn() => $this->service()->resolve($id, 'autorizar', 'Está bien ese precio.', '', $this->employee($own), null, self::day('+30 days')), 'otra persona');
    self::refused(fn() => $this->service()->resolve($id, 'autorizar', 'Está bien.', '', $manager, null, ''), 'hasta cuándo');
    self::refused(fn() => $this->service()->resolve($id, 'autorizar', 'Está bien.', '', $manager, null, self::day('-1 day')), 'al menos hasta hoy');
    self::refused(fn() => $this->service()->resolve($id, 'autorizar', 'Está bien.', '', $manager, null, self::day('+500 days')), 'máximo un año');
    $published = [];
    $result = $this->service()->resolve($id, 'autorizar', 'El avalúo lo respalda.', '', $manager, function (int $code) use (&$published, $manager): array { $published[] = $code; $this->service()->guardPublish($code, $manager); return ['message' => 'ok']; }, self::day('+30 days'));
    self::assertSame([[900], true], [$published, $result['publicado']]);
    self::assertTrue($this->service()->guardPublish(900, $this->employee('1'))['atypical'], 'Autorizado: se publica aunque siga fuera del rango.');
    $rows = $this->db->getResults('SELECT accion, id_empleado FROM wp_scm_price_exceptions ORDER BY id');
    self::assertSame([['solicitud', '1'], ['autorizada', '9']], array_map(static fn(array $row): array => [$row['accion'], (string) $row['id_empleado']], $rows));
  }

  public function testTheApprovalEndsWithItsDateOrWithTheData(): void
  {
    $this->property('901', ['precio_venta' => '700000000']);
    $id = $this->blocked(901, '1')->reviewId;
    $this->ask($id);
    $this->service()->resolve($id, 'autorizar', 'El avalúo lo respalda.', '', $this->employee('9'), null, self::day('+30 days'));
    $this->service()->guardPublish(901, $this->employee('1'));
    // Cambia el barrio sin tocar precio ni área: ya no es lo que se autorizó.
    foreach (['B1', 'B2', 'B3'] as $code) $this->property($code, ['barrio' => 'Crespo', 'precio_venta' => '500000000', 'estado' => 'Publico']);
    $this->change('901', ['barrio' => 'Crespo']);
    self::assertStringContainsString('Cambiaron los datos', $this->blocked(901, '1')->getMessage());
    $this->change('901', ['barrio' => 'Manga']);

    $this->property('902', ['precio_venta' => '700000000']);
    $other = $this->blocked(902, '1')->reviewId;
    $this->ask($other);
    $this->service()->resolve($other, 'autorizar', 'El avalúo lo respalda.', '', $this->employee('9'), null, self::day('+30 days'));
    $this->db->pdo()->exec('UPDATE wp_scm_price_exceptions SET vigente_hasta = ' . (time() - 60) . " WHERE codigo = '902' AND accion = 'autorizada'");
    $again = $this->blocked(902, '1');
    self::assertStringContainsString('venció el', $again->getMessage());
    self::assertNotSame($other, $again->reviewId, 'Es una revisión nueva; la anterior queda en el historial.');
  }

  public function testEditingAfterTheRequestAsksForItAgain(): void
  {
    $this->property('903', ['precio_venta' => '700000000']);
    $id = $this->blocked(903, '1')->reviewId;
    $this->ask($id);
    $this->change('903', ['precio_venta' => '720000000']);
    self::refused(fn() => $this->service()->resolve($id, 'autorizar', 'El avalúo lo respalda.', '', $this->employee('9'), null, self::day('+30 days')), 'cambiaron después de pedir');
    self::refused(fn() => $this->ask($id), 'cambiaron desde esta revisión');
    self::assertFalse($this->blocked(903, '1')->details['excepcion']['pedida']);
    self::assertStringContainsString('pediste', $this->ask($id));
  }

  public function testWhatIsSentBackCanBeAskedAgainWithAnotherProof(): void
  {
    $this->property('904', ['precio_venta' => '300000000']);
    $id = $this->blocked(904, '1')->reviewId;
    $this->ask($id, '1', ['categoria_venta' => 'limitacion', 'explicacion_venta' => 'Necesita reparar toda la cubierta y los baños.']);
    $this->service()->resolve($id, 'actualizar', 'Falta la cotización de los arreglos.', '', $this->employee('9'));
    $back = $this->blocked(904, '1');
    self::assertSame([PriceReviewRepository::RETURNED, 'Falta la cotización de los arreglos.', false], [$back->details['estado'], $back->details['respuesta'], $back->details['excepcion']['pedida']]);
    $this->ask($id, '1', ['categoria_venta' => 'limitacion', 'explicacion_venta' => 'Va la cotización de la cubierta y de los baños.'], 'https://panel.test/file.php?f=cotizacion.pdf');
    self::assertSame(PriceReviewRepository::PENDING, $this->service()->repository()->find($id)['estado']);
    self::assertStringContainsString('cotizacion.pdf', $this->service()->exceptions()->status($id)['solicitud']['soporte']);
    self::assertSame(3, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_price_exceptions'), 'Dos solicitudes y una devolución: nada se borra.');
  }

  public function testTheLimitIsInclusiveAndIsNotRoundedBefore(): void
  {
    // ±15 % exactos dejan publicar; ±15,01 % no. Con 100 m², $5.000.000 del sector.
    foreach ([['910', '575000000', false], ['911', '575050000', true], ['912', '425000000', false], ['913', '424950000', true], ['914', '575000100', true]] as [$code, $price, $out]) {
      $this->property($code, ['precio_venta' => $price]);
      self::assertSame($out, $this->service()->evaluate($this->service()->property((int) $code) ?? [], $code)['atypical'], $price);
    }
  }

  public function testAPublicPropertyIsReviewedOnlyWhenItsPriceMoves(): void
  {
    // Ya estaba público y fuera del rango: actualizar otra cosa no lo frena, y acercarlo al rango tampoco.
    $this->property('920', ['precio_venta' => '900000000', 'estado' => 'Publico']);
    $paula = $this->employee('1');
    self::assertFalse($this->service()->guardUpdate(920, ['precio_venta' => '900.000.000', 'area_privada' => '100', 'titulo' => 'Otro título'], $paula));
    self::assertTrue($this->service()->guardUpdate(920, ['precio_venta' => '700.000.000'], $paula), 'De +80 % a +40 %.');
    self::assertNull($this->service()->repository()->latest('920'));

    $this->property('921', ['precio_venta' => '520000000', 'estado' => 'Publico']);
    self::assertTrue($this->service()->guardUpdate(921, ['precio_venta' => '540.000.000'], $paula));
    self::assertFalse($this->service()->guardUpdate(921, ['precio_venta' => '900.000.000'], $this->employee('8')), 'A quien no está en prueba no le cambia nada.');
    $new = ['precio_venta' => '800.000.000'];
    try { $this->service()->guardUpdate(921, $new, $paula); self::fail('Guardó un precio fuera del rango.'); }
    catch (PriceReviewRequired $exception) { $id = $exception->reviewId; self::assertStringContainsString('no se actualizó', $exception->getMessage()); self::assertSame('actualizar', $exception->details['excepcion']['operacion']); }
    self::assertSame('520000000', $this->service()->property(921)['precio_venta'], 'Sigue publicado con el precio de antes.');
    self::assertSame(PriceReviewRepository::PENDING, $this->service()->recalculate($id, $this->employee('9'))['estado'], 'Se recalcula con el precio que se propuso.');
    $this->ask($id);
    self::assertStringContainsString('precio nuevo', $this->mails[0]['html']);
    $called = false;
    $result = $this->service()->resolve($id, 'autorizar', 'El avalúo lo respalda.', '', $this->employee('9'), function () use (&$called): array { $called = true; return ['message' => '']; }, self::day('+30 days'));
    self::assertFalse($called, 'Ya está público: no se publica otra vez.');
    self::assertStringContainsString('guarde la actualización', $result['message']);
    self::assertTrue($this->service()->guardUpdate(921, $new, $paula));
    try { $this->service()->guardUpdate(921, ['precio_venta' => '850.000.000'], $paula); self::fail('Guardó otro precio.'); } catch (PriceReviewRequired) {}
    $this->change('921', ['precio_venta' => '800000000']);
    $this->service()->markPublished(921, 'Paula Prueba', true);
    self::assertStringContainsString('Se guardó el precio autorizado', (string) $this->service()->repository()->find($id)['historial']);
  }

  public function testBothPricesOfAMixedPropertyAreExplained(): void
  {
    foreach (['R1', 'R2', 'R3'] as $code) $this->property($code, ['tipo_negocio' => 'Arriendo', 'precio_arriendo' => '3000000', 'estado' => 'Publico']);
    $this->property('930', ['tipo_negocio' => 'Arriendo/Venta', 'precio_venta' => '700000000', 'precio_arriendo' => '1500000']);
    $blocked = $this->blocked(930, '1');
    self::assertSame(['venta', 'arriendo'], array_column($blocked->details['excepcion']['modos'], 'clave'));
    self::refused(fn() => $this->ask($blocked->reviewId), 'precio de arriendo');
    self::refused(fn() => $this->ask($blocked->reviewId, '1', ['categoria_arriendo' => 'atributo', 'explicacion_arriendo' => self::WHY]), 'precio de arriendo no explica');
    $this->ask($blocked->reviewId, '1', ['categoria_arriendo' => 'condicion', 'explicacion_arriendo' => 'El arrendatario asume las reparaciones del local.']);
    self::assertCount(2, $this->service()->exceptions()->status($blocked->reviewId)['solicitud']['motivos']);
  }

  public function testOthersKeepTheReviewAsItWas(): void
  {
    $this->property('940', ['precio_venta' => '700000000']);
    // Lo intentó primero quien está en prueba y no lo explicó; después otra persona: ahí sí se le avisa a gerencia, como siempre.
    $id = $this->blocked(940, '1')->reviewId;
    self::assertArrayNotHasKey('excepcion', $this->blocked(940, '8')->details);
    self::assertSame(['gina@example.test'], $this->mails[0]['to']);
    self::refused(fn() => $this->ask($id, '5'), 'ya la tiene gerencia');
    $this->service()->resolve($id, 'autorizar', 'Está bien.', '', $this->employee('9'));
    self::assertTrue($this->service()->guardPublish(940, $this->employee('1'))['atypical'], 'Lo autorizado sin fecha sigue valiendo.');

    $this->settings->set(ModuleActivation::SETTING, [ModuleActivation::PRICE_EXCEPTIONS => ['modo' => ModuleActivation::OFF, 'prueba' => '1']]);
    $this->property('941', ['precio_venta' => '700000000']);
    self::assertArrayNotHasKey('excepcion', $this->blocked(941, '1')->details);
  }

  public function testTheScreenShowsTheReasonAndHidesTheButtonToWhoAskedForIt(): void
  {
    $this->property('950', ['precio_venta' => '700000000']);
    $id = $this->blocked(950, '1')->reviewId;
    $policy = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    $html = fn(): string => CommercialPriceReviewView::render($this->service()->listing(['pa_id' => $id], null), [], $policy, 'http://x');
    self::assertStringContainsString('data-price-exception="' . $id . '"', $html());
    self::assertStringContainsString('Todavía no lo han explicado', $html());
    $this->ask($id);
    self::assertStringNotContainsString('data-price-review-decision="autorizar"', $html(), 'Quien la pidió no la aprueba.');
    self::assertStringContainsString('Esperando que la apruebe otra persona', $html());
    $_SESSION['scm_employee_id'] = '9';
    self::assertStringContainsString('data-price-review-decision="autorizar" data-review-until', $html());
    self::assertStringContainsString('Ver el soporte', $html());
    self::assertStringContainsString('vista directa a la bahía', $html());
    $this->service()->resolve($id, 'autorizar', 'El avalúo lo respalda.', '', $this->employee('9'), null, self::day('+30 days'));
    self::assertStringContainsString('Autorizado hasta el ' . date('d/m/Y', (int) strtotime('+30 days')), $html());
  }

  public function testTheFormSaysHowManyWereComparedButNotWhich(): void
  {
    $this->property('960', ['precio_venta' => '700000000']);
    $mode = $this->service()->evaluateForm(960, [], true)['modes'][0];
    self::assertSame([3, false], [$mode['parecidos'], $mode['ruta']]);
    self::assertArrayNotHasKey('items', $mode);
    $this->property('961', ['precio_venta' => '700000000', 'barrio' => 'Crespo']);
    self::assertTrue($this->service()->evaluateForm(961, [], true)['modes'][0]['ruta'], 'En Crespo no hay: se comparó con la ruta.');
    self::assertStringStartsWith('Sin base suficiente en el barrio', $this->service()->evaluateForm(960, ['tipo_inmueble' => '', 'amoblado' => ['Si']], true)['reason']);
  }
}
