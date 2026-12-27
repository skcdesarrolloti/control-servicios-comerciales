<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Segments\SegmentRules;
use SCM\Commercial\Segments\SegmentSource;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\Promotion\SegmentsView;
use Tests\Fixtures\CommercialNotificationsFixture;

/** Segmentos: la regla se guarda en el panel y se calcula en Reportes (fase 31). */
final class SegmentsTest extends TestCase
{
  private const CATALOG = ['success' => true, 'version_catalogo' => 1, 'segmentos' => [['numero' => 4, 'nombre' => 'Propietarios activos', 'regla' => 'Tienen un inmueble', 'estado' => 'calculado', 'falta' => null], ['numero' => 7, 'nombre' => 'Copropiedades activas', 'regla' => 'Convenio', 'estado' => 'pendiente', 'falta' => 'No hay fuente'], ['numero' => 12, 'nombre' => 'Nuevos propietarios', 'regla' => 'Alta', 'estado' => 'parcial', 'falta' => null]],
    'opciones' => ['barrios' => [['valor' => '9', 'nombre' => 'Manga'], ['valor' => '26', 'nombre' => 'Castillogrande']], 'valor_de' => [['valor' => 'canon', 'nombre' => 'Canon de arriendo']], 'periodo' => [['valor' => 'anio', 'nombre' => 'Este año']], 'estratos' => [['valor' => '4', 'nombre' => '4']]]];
  private array $previousSession;
  private Database $db;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialNotificationsFixture.php';
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  private function rules(): SegmentRules
  {
    [$this->db] = CommercialNotificationsFixture::make(true);
    return new SegmentRules($this->db);
  }

  /** @return array<string,mixed> */
  private function catalog(): array
  {
    return (new SegmentSource(static fn(array $params): array => [200, self::CATALOG]))->catalog();
  }

  /** @param array<string,mixed> $input @param array<string,string> $rule */
  private function save(SegmentRules $rules, array $input, array $rule = ['segmentos' => '4', 'barrios' => '9'], string $actor = '900', bool $admin = false): string
  {
    return $rules->save($input + ['token' => bin2hex(random_bytes(16)), 'nombre' => 'Dueños de Manga'], $rule, $this->catalog(), $actor, $admin, 1798000000);
  }

  private static function rejected(callable $work, string $why): void
  {
    try { $work(); self::fail('Debió rechazar: ' . $why); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString($why, $exception->getMessage()); }
  }

  public function testTheRuleKeepsOnlyWhatWasAsked(): void
  {
    self::assertSame(['segmentos' => '4,8', 'area_min' => '60', 'valor_de' => 'canon', 'valor_min' => '3000000'], SegmentRules::rule(['segmentos' => '4,8', 'barrios' => ' ', 'valor_de' => 'canon', 'valor_min' => '$ 3.000.000', 'area_min' => '60', 'nombre' => 'x', 'celular' => '3001112233', 'nonce' => 'y']));
    self::assertSame(['segmentos' => '4'], SegmentRules::rule(['segmentos' => '4', 'valor_de' => 'canon', 'edificio' => ['x']]), 'Sin un valor, no importa de qué era.');
    self::assertSame('Propietarios activos, Nuevos propietarios · Barrio: Manga, Castillogrande · Canon de arriendo desde $ 3.000.000 · Nuevos: este año', SegmentRules::describe(['segmentos' => '4,12', 'barrios' => '9,26', 'valor_de' => 'canon', 'valor_min' => '3000000'], $this->catalog()));
  }

  public function testEveryChangeIsAVersionAndAnOldCopyIsRefused(): void
  {
    $rules = $this->rules();
    $input = ['token' => str_repeat('a', 32)];
    self::assertSame('Segmento guardado.', $this->save($rules, $input));
    self::assertSame('Ya estaba guardado.', $this->save($rules, $input), 'Repetir la petición no duplica.');
    [$segment] = array_values($rules->all());
    self::assertSame([1, 'borrador', '900', ['segmentos' => '4', 'barrios' => '9']], [$segment['version'], $segment['estado'], $segment['propietario'], $segment['regla']]);
    $id = $segment['id'];
    self::rejected(fn() => $this->save($rules, []), 'Ya hay un segmento con ese nombre');
    self::rejected(fn() => $this->save($rules, ['id' => $id, 'version' => 1, 'nombre' => 'Otro'], actor: '901'), 'Solo lo cambia quien lo creó');
    self::assertSame('Guardado como versión 2.', $this->save($rules, ['id' => $id, 'version' => 1, 'nombre' => 'Dueños de Castillogrande'], ['segmentos' => '4', 'barrios' => '26'], '901', true));
    self::assertSame('900', $rules->all()[$id]['propietario'], 'Un administrador lo cambia, pero sigue siendo de quien lo creó.');
    self::rejected(fn() => $this->save($rules, ['id' => $id, 'version' => 1]), 'Alguien cambió este segmento');
    self::rejected(fn() => $rules->runnable($id, 1), 'Alguien cambió este segmento');
    self::assertSame([['segmentos' => '4', 'barrios' => '26'], 1], $rules->runnable($id, 2));
    self::rejected(fn() => $rules->state($id, 2, 'pausado', '', '900', false, 1798000001), 'motivo');
    $rules->state($id, 2, 'pausado', 'Falta aprobarlo', '900', false, 1798000001);
    self::rejected(fn() => $rules->runnable($id, 3), 'está pausado');
    $rules->state($id, 3, 'borrador', '', '900', false, 1798000002);
    $rules->state($id, 4, 'archivado', 'Ya no se usa', '900', false, 1798000003);
    self::assertSame([], $rules->all());
    self::assertSame(5, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_segments'), 'Nada se borra.');
    self::assertSame('Segmento guardado.', $this->save($rules, []), 'El nombre de uno archivado se puede volver a usar.');
  }

  public function testReportesDecidesIfTheRuleWorks(): void
  {
    $asked = [];
    $answer = [400, ['success' => false, 'message' => 'Uno de los barrios ya no está en el directorio.']];
    $source = new SegmentSource(function (array $params) use (&$asked, &$answer): array { $asked = $params; return $answer; });
    self::rejected(fn() => $source->query(['segmentos' => '4'], 1), 'ya no está en el directorio');
    self::assertSame(['route' => 'reportes/mercadeo/red-referidos/segmentos/consulta', 'rol' => 'gerencia', 'segmentos' => '4', 'version_catalogo' => 1], $asked);
    $answer = [409, ['success' => false, 'message' => 'La regla se guardó con otra versión del catálogo: revísala y guárdala de nuevo.']];
    self::rejected(fn() => $source->query(['segmentos' => '4'], 1), 'otra versión del catálogo');
    foreach ([[404, null, 'falta subir'], [401, null, 'REPORTES_API_TOKEN'], [500, null, 'Intenta de nuevo'], [200, ['success' => false], 'Intenta de nuevo']] as [$status, $body, $why]) {
      $answer = [$status, $body];
      try { $source->query(['segmentos' => '4'], 1); self::fail($why); }
      catch (\RuntimeException $exception) { self::assertStringContainsString($why, $exception->getMessage()); }
    }
  }

  public function testTheScreenShowsTotalsAndSaysWhatItCannotCount(): void
  {
    $metrics = ['identidades' => 40, 'personas_resueltas' => 30, 'organizaciones' => 4, 'por_verificar' => 6, 'habilitados_unicos' => 0, 'motivos' => ['sin_autorizacion_probada' => 38, 'sin_canal' => null]];
    $html = SegmentsView::results(['corte' => '2026-12-28', 'seleccion' => $metrics, 'por_segmento' => [['nombre' => 'Propietarios activos', 'estado' => 'calculado', 'identidades' => 40], ['nombre' => 'Copropiedades activas', 'estado' => 'pendiente', 'identidades' => null]], 'sin_dato' => [['nombre' => 'Estrato', 'identidades' => 7], ['nombre' => 'Barrio', 'identidades' => 0]]]);
    foreach (['>40<', '>34<', 'Sin autorización con prueba: 38', 'Sin celular ni correo: menos de 5', 'Copropiedades activas: falta el dato', 'no dice: estrato (7)'] as $text) self::assertStringContainsString($text, $html);
    self::assertStringContainsString('Son menos de 5 personas', SegmentsView::results(['seleccion' => ['identidades' => null], 'corte' => '2026-12-28']));
    self::assertStringContainsString('ninguna fuente guarda', SegmentsView::results(['seleccion' => null]));
    self::assertStringContainsString('nadie cumple', SegmentsView::results(['seleccion' => ['identidades' => 0], 'corte' => '2026-12-28']));
    $form = SegmentsView::form($this->catalog(), ['id' => 5, 'version' => 2, 'nombre' => 'Dueños', 'regla' => ['segmentos' => '4', 'barrios' => '26']], false);
    self::assertStringContainsString('value="4" checked', $form);
    self::assertStringContainsString('value="7" disabled', $form);
    self::assertStringContainsString('<option value="26" selected>', $form);
    self::assertStringContainsString('name="version" value="2"', $form);
    $copy = SegmentsView::form($this->catalog(), ['id' => 5, 'version' => 2, 'nombre' => 'Dueños', 'regla' => ['segmentos' => '4']], true);
    self::assertStringContainsString('Copia de Dueños', $copy);
    self::assertStringNotContainsString('name="version"', $copy);
  }

  public function testOnlyTheRightPeopleSeeIt(): void
  {
    self::assertContains(SegmentRules::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertNotContains('segmentos', CommercialAccessPolicy::defaultSubviews('promocion'));
    [$db] = CommercialNotificationsFixture::make(true);
    $db->pdo()->exec('DROP TABLE wp_jet_cct_confi_sistema');
    $db->pdo()->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT)');
    foreach ([['prueba', '999', true], ['prueba', '901', false], ['apagada', '', false], ['activa', '', true]] as [$mode, $trial, $sees]) {
      $settings = new Settings($db, false, 'control_servicios_comerciales_config');
      $settings->set(ModuleActivation::SETTING, [ModuleActivation::SEGMENTS => ['modo' => $mode, 'prueba' => $trial]], 1);
      self::assertSame($sees, (new CommercialAccessPolicy($settings, $db, ['11']))->canSubview('promocion', 'segmentos'), $mode . ' ' . $trial);
    }
  }
}
