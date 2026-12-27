<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Quality\CaptationQuality;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CaptationQualityView;

/** Calidad con la que entra una captación nueva: cinco criterios sobre la foto de ese día. */
final class CaptationQualityTest extends TestCase
{
  private const HOW = 'Se comprobó con el propietario por WhatsApp.';
  private Database $db;
  private CaptationQuality $quality;
  private array $previous;
  private int $now = 1798390000;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    $this->db = new Database(new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]));
    $this->quality = new CaptationQuality($this->db);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previous;
  }

  /** @param array<string,string> $values @param array<string,string> $states operación => estado del precio */
  private function enter(string $code, array $values = [], array $modes = [['modo' => 'Arriendo', 'enough' => true, 'atypical' => false, 'variation' => 4.5, 'm2' => 33333.3, 'stats' => ['n' => 4], 'scope' => 'Manga']], string $kind = 'Nueva'): int
  {
    $ok = $this->quality->recordEntry($values + ['codigo' => $code, 'tipo_inmueble' => 'Apartamento', 'tipo_negocio' => 'Arriendo', 'destinacion' => 'Vivienda', 'barrio' => 'Manga', 'estrato' => '5', 'precio_arriendo' => '3000000', 'area_construida' => '100', 'area_privada' => '90', 'banos' => '2',
      'habitaciones' => '3', 'galeria' => '11,12,13', 'descripcion' => 'Apartamento ficticio', 'id_funcionario' => '5', 'id_contrato_mandato' => '77'], ['modes' => $modes], ['tipo_captacion' => $kind, 'ticket' => 9, 'video' => true, 'editor' => '8'], $this->now);
    return $ok ? (int) $this->db->getVar('SELECT MAX(id) FROM wp_scm_captation_entries') : 0;
  }

  /** @param array<string,string> $results @param list<string> $areas @param array<string,string> $files */
  private function save(int $id, array $results, array $areas = ['captacion', 'mercadeo'], string $line = 'arriendo', array $files = [], string $employee = '9', bool $team = true): string
  {
    $input = ['version' => $this->quality->detail($id, $line, '9', true)['version']];
    foreach ($results as $key => $result) $input += ['resultado_' . $key => $result, 'evidencia_' . $key => self::HOW];
    return $this->quality->save($id, $line, $input, $areas, $employee, 'Gina Gerente', $team, static fn(string $key): string => $files[$key] ?? '', $this->now + 60)['message'];
  }

  private static function refused(callable $work, string $class, string $text): void
  {
    try { $work(); }
    catch (\Throwable $error) { self::assertInstanceOf($class, $error); self::assertStringContainsString($text, $error->getMessage()); return; }
    self::fail('No se rechazó: ' . $text);
  }

  public function testThePointsAddUpAndAPendingOneNeverApproves(): void
  {
    self::assertSame(100, array_sum(array_column(CaptationQuality::rules()['criterios'], 'puntos')));
    $all = array_fill_keys(array_keys(CaptationQuality::rules()['criterios']), 'si');
    self::assertSame([100, true], [CaptationQuality::score($all)['puntos'], CaptationQuality::score($all)['aprobada']]);
    self::assertSame([85, true], [CaptationQuality::score(['demanda' => 'no'] + $all)['puntos'], CaptationQuality::score(['demanda' => 'no'] + $all)['aprobada']], 'El mínimo se incluye.');
    self::assertFalse(CaptationQuality::score(['ficha' => 'no'] + $all)['aprobada'], '80 puntos.');
    $pending = CaptationQuality::score(['demanda' => 'pendiente'] + $all);
    self::assertSame([85, false, false, ['demanda']], [$pending['puntos'], $pending['aprobada'], $pending['completa'], $pending['pendientes']], 'Con 85 y uno pendiente no se aprueba.');
    self::assertSame(['arriendo', 'venta'], CaptationQuality::lines('Arriendo/Venta'));
  }

  public function testTheEntryKeepsWhatThereWasThatDay(): void
  {
    $id = $this->enter('800', ['estrato' => '']);
    $detail = $this->quality->detail($id, 'arriendo', '9', true);
    self::assertSame(['Manga', '3000000'], [$detail['ficha']['barrio'], $detail['ficha']['precio_arriendo']]);
    self::assertContains('Estrato', $detail['hallado']['falta']);
    self::assertContains('Piso', $detail['hallado']['falta']);
    self::assertNotContains('Piso', $this->quality->detail($this->enter('802', ['piso' => '0']), 'arriendo', '9', true)['hallado']['falta'], 'El piso está en la ficha web; 0 es una respuesta.');
    self::assertSame(['dentro', 4, 3], [$detail['hallado']['precio']['arriendo']['estado'], $detail['hallado']['precio']['arriendo']['parecidos'], $detail['hallado']['fotos']]);
    self::assertSame('8', (string) $detail['entrada']['id_editor'], 'Quien lo publicó no es necesariamente quien lo captó.');
    self::assertSame(0, $this->enter('800'), 'La misma entrada no se guarda dos veces.');
    self::assertSame(0, $this->enter('801', ['tipo_negocio' => 'Permuta']));
  }

  public function testEachAreaEvaluatesItsPartWithEvidence(): void
  {
    $id = $this->enter('810');
    self::refused(fn() => $this->save($id, ['demanda' => 'si'], ['captacion']), CommercialSignAccessDenied::class, 'lo evalúa Mercadeo');
    self::refused(fn() => $this->quality->save($id, 'arriendo', ['version' => '0', 'resultado_ficha' => 'si', 'evidencia_ficha' => 'ok'], ['captacion'], '9', 'G', true, static fn(): string => '', $this->now), \InvalidArgumentException::class, 'cómo se comprobó');
    self::assertStringContainsString('Faltan 2 criterios', $this->save($id, ['disponibilidad' => 'si', 'precio' => 'si', 'ficha' => 'si'], ['captacion']));
    self::assertStringContainsString('85 puntos, aprobada', $this->save($id, ['demanda' => 'no', 'material' => 'si'], ['mercadeo']));
    self::refused(fn() => $this->quality->save($id, 'arriendo', ['version' => '0', 'resultado_ficha' => 'no', 'evidencia_ficha' => self::HOW], ['captacion'], '9', 'G', true, static fn(): string => '', $this->now), \InvalidArgumentException::class, 'mientras la tenías abierta');
    self::assertStringContainsString('No hubo cambios', $this->save($id, ['ficha' => 'si'], ['captacion']));
    self::assertStringContainsString('65 puntos, no aprobada', $this->save($id, ['ficha' => 'no'], ['captacion']));
    self::assertSame(6, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_captation_quality'), 'Lo corregido se agrega; no borra lo anterior.');
    self::refused(fn() => $this->quality->detail($id, 'arriendo', '6', false), CommercialSignAccessDenied::class, 'tus captaciones');
    self::refused(fn() => $this->quality->detail($id, 'venta', '9', true), \InvalidArgumentException::class, 'No se encontró');
  }

  public function testAPriceWithoutBaseNeedsItsProof(): void
  {
    $id = $this->enter('820', [], [['modo' => 'Arriendo', 'enough' => false, 'atypical' => false, 'variation' => 0, 'm2' => 33333, 'stats' => ['n' => 1], 'scope' => 'Manga']]);
    self::refused(fn() => $this->save($id, ['precio' => 'si']), \InvalidArgumentException::class, 'sube el soporte');
    $this->save($id, ['precio' => 'si'], ['captacion'], 'arriendo', ['precio' => 'https://panel.test/file.php?f=1']);
    self::assertSame('https://panel.test/file.php?f=1', $this->quality->detail($id, 'arriendo', '9', true)['evaluacion']['precio']['soporte']);
    $this->save($this->enter('821', [], [['modo' => 'Arriendo', 'enough' => false, 'atypical' => false, 'variation' => 0, 'm2' => 1, 'stats' => ['n' => 0], 'scope' => 'X']]), ['precio' => 'no']);
    self::assertSame('no', $this->quality->detail(2, 'arriendo', '9', true)['evaluacion']['precio']['resultado']);
  }

  public function testTheListHasOneRowPerOperationAndLeavesOutRecaptures(): void
  {
    $mixed = $this->enter('830', ['tipo_negocio' => 'Arriendo/Venta', 'precio_venta' => '500000000']);
    $this->enter('831', ['id_funcionario' => '6', 'barrio' => 'Crespo']);
    $this->enter('832', [], [], 'Recaptacion');
    $list = $this->quality->listing([], '9', true);
    self::assertSame([3, 3, 0, 0, 3], array_values($list['counts']));
    self::assertSame(['831', '830', '830'], array_column($list['rows'], 'codigo'));
    $this->save($mixed, array_fill_keys(array_keys(CaptationQuality::rules()['criterios']), 'si'));
    self::assertSame(['830', 'arriendo'], [($row = $this->quality->listing(['grupo_dato' => 'aprobadas'], '9', true)['rows'][0])['codigo'], $row['operacion']], 'La venta sigue por evaluar.');
    self::assertSame(['831'], array_column($this->quality->listing(['busqueda' => 'crespo'], '9', true)['rows'], 'codigo'));
    self::assertSame(['831'], array_column($this->quality->listing([], '6', false)['rows'], 'codigo'), 'Sin alcance de equipo, solo las suyas.');
    self::assertSame([], $this->quality->listing([], '', false)['rows'], 'Si no se sabe quién es, nada.');
    self::assertSame([], $this->quality->listing(['campo_dato' => '2020-01'], '9', true)['rows']);
    self::assertSame(2, $this->quality->pendingCount('9', true, ['captacion']));
  }

  public function testItIsOnlyForWhoIsOnTrialAndShowsEachAreaItsFields(): void
  {
    $db = $this->db;
    $db->pdo()->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)');
    $settings = new Settings($db, false, 'control_servicios_comerciales_config');
    $_SESSION = ['scm_user_id' => 1, 'scm_employee_id' => '8', 'scm_user_cargo' => '11'];
    self::assertFalse((new CommercialAccessPolicy($settings, $db, ['11']))->canSubview('inmuebles', CaptationQuality::SUBVIEW), 'En prueba no sale ni a los administradores.');
    $_SESSION['scm_employee_id'] = '1';
    self::assertTrue((new CommercialAccessPolicy($settings, $db, ['11']))->canSubview('inmuebles', CaptationQuality::SUBVIEW));
    self::assertSame('1', ModuleActivation::scope($settings, ModuleActivation::CAPTATION_QUALITY));
    foreach (CaptationQuality::ACTIONS as $action) self::assertContains($action, CommercialAccessPolicy::OPT_IN_ACTIONS);

    $id = $this->enter('840', ['barrio' => '<b>Manga']);
    $html = CaptationQualityView::render($this->quality->listing([], '9', true), [], 'http://x', [], ['mercadeo']);
    self::assertStringContainsString('data-captation-quality="' . $id . '"', $html);
    self::assertStringContainsString('&lt;b&gt;Manga', $html);
    $form = CaptationQualityView::form($this->quality->detail($id, 'arriendo', '9', true), ['mercadeo']);
    self::assertStringContainsString('name="resultado_demanda"', $form);
    self::assertStringNotContainsString('name="resultado_precio"', $form, 'Captación lo evalúa.');
    self::assertStringContainsString('dentro del rango (+4,5 %, con 4 parecidos del barrio)', $form);
    self::assertStringNotContainsString('type="submit"', CaptationQualityView::form($this->quality->detail($id, 'arriendo', '9', true), []), 'Sin permiso solo se ve.');
  }
}
