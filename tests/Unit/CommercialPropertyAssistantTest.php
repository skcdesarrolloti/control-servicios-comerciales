<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPropertyAssistant;
use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Commercial\MiniMaxChat;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialPropertyEntryView;
use Tests\Fixtures\CommercialPropertyEntryDatabase;

require_once dirname(__DIR__) . '/Fixtures/CommercialPropertyEntryDatabase.php';
require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';

/** IA de Ingresar inmueble: título y descripción (hasta 5 por tarea) y llenado a partir de lo dictado. */
final class CommercialPropertyAssistantTest extends TestCase
{
  private Database $db;
  private CommercialPropertyEntryService $entry;
  private array $previous;
  /** @var list<list<array{role:string,content:string}>> */
  private array $prompts = [];

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_user_id'=>1,'scm_employee_id'=>'101','scm_user_cargo'=>'9','scm_user'=>'Funcionario de prueba'];
    $this->db = CommercialPropertyEntryDatabase::create();
    $policy = new CommercialAccessPolicy(new Settings($this->db, false, 'control_servicios_comerciales_config'), $this->db, ['11']);
    $this->entry = new CommercialPropertyEntryService($this->db, $policy);
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  private function assistant(string $answer): CommercialPropertyAssistant
  {
    return new CommercialPropertyAssistant($this->db, $this->entry, function (array $messages) use ($answer): string { $this->prompts[] = $messages; return $answer; });
  }

  /** @return array<string,mixed> */
  private function form(): array
  {
    return ['tipo_oferta'=>'117','tipo_inmueble'=>'106','destinacion'=>'121','habitaciones'=>'3','banos'=>'2','area_construida'=>'120','precio_arriendo'=>'2500000','barrio'=>'El Poblado','ciudad'=>'Medellín','pais'=>'Colombia','interiores'=>['Sala','Cocina Integral'],'id_propietario'=>'10','referencia_catastral'=>'NO-DEBE-SALIR'];
  }

  public function testWritesTitleAndDescriptionWithTheFormDataUpToFiveTimes(): void
  {
    $assistant = $this->assistant('```json {"titulo": "Casa en arriendo en El Poblado", "descripcion": "Amplia casa de 3 habitaciones."} ```');
    $result = $assistant->write(100, $this->form());
    self::assertSame(['Casa en arriendo en El Poblado', 'Amplia casa de 3 habitaciones.', 4], [$result['titulo'], $result['descripcion'], $result['restantes']]);
    $prompt = $this->prompts[0][1]['content'];
    self::assertStringContainsString('Tipo de inmueble: Casa', $prompt, 'La IA recibe las etiquetas, no los códigos.');
    self::assertStringContainsString('Tipo de oferta: Arriendo', $prompt);
    self::assertStringContainsString('Características internas: Sala, Cocina Integral', $prompt);
    self::assertStringNotContainsString('NO-DEBE-SALIR', $prompt, 'Datos internos (referencia catastral, propietario) no van a la IA.');
    self::assertStringNotContainsString('Propietario de prueba', $prompt);
    self::assertStringContainsString('asesor', $this->prompts[0][0]['content'], 'La regla de no decir "asesor" va en las instrucciones.');

    for ($i = 0; $i < 4; $i++) $assistant->write(100, $this->form());
    self::assertSame(0, CommercialPropertyAssistant::remaining(100));
    $this->expectException(\InvalidArgumentException::class);
    $assistant->write(100, $this->form());
  }

  public function testGarbledTextIsRetriedAndNeverDelivered(): void
  {
    $bad = '{"titulo": "Apartamento en arriendo", "descripcion": "Pensados para-IP comfortable. Además, cuenta conEQ zonas sociales y sorroundings queVI framework"}';
    $good = '{"titulo": "Apartamento en arriendo en Manga", "descripcion": "Amplio apartamento con balcón y zonas sociales."}';
    foreach (['para-IP', 'cuenta conEQ zonas', 'queVI', 'framework', 'comfortable', 'cerca de colleges', 'churches', 'supermarkets'] as $sample) self::assertTrue(CommercialPropertyAssistant::garbled($sample), $sample);
    self::assertFalse(CommercialPropertyAssistant::garbled('Apartamento en SKC SuCasa Inmobiliaria con aire acondicionado, cerca del C.C. Caribe Plaza.'));

    // El primer intento llega dañado y el segundo bien: se entrega el bueno.
    $answers = [$bad, $good];
    $assistant = new CommercialPropertyAssistant($this->db, $this->entry, function () use (&$answers): string { return (string) array_shift($answers); });
    self::assertSame('Amplio apartamento con balcón y zonas sociales.', $assistant->write(100, $this->form())['descripcion']);
    // Los dos dañados: no se entrega y no gasta versión.
    $remaining = CommercialPropertyAssistant::remaining(100);
    try { $this->assistant($bad)->write(100, $this->form()); self::fail('Se entregó un texto dañado.'); } catch (\RuntimeException $exception) {}
    self::assertSame($remaining, CommercialPropertyAssistant::remaining(100));
  }

  public function testWrittenTextIsPlainAndNeverRevealsTheBuildingOrReferencePoint(): void
  {
    self::assertSame("Apartamento de 200 m2 con cocina, cocineta y balcón.\n\nCerca de parques.", CommercialPropertyAssistant::plain("<p>Apartamento de 200 m² con “cocina” · cocineta y balcón •.</p>\n\n\n Cerca de parques."));
    $form = $this->form() + ['nombre_del_conjunto'=>'Roy Bandidos y Asociados', 'punto_referencia'=>'Tienda El Imán', 'direccion_completa'=>'Calle 25 # 20-30'];
    self::assertTrue(CommercialPropertyAssistant::revealsLocation('Dentro del conjunto ROY BANDIDOS Y ASOCIADOS.', $form));
    self::assertTrue(CommercialPropertyAssistant::revealsLocation('A pocos pasos de la Tienda El Iman.', $form));
    self::assertFalse(CommercialPropertyAssistant::revealsLocation('Apartamento en arriendo en Manga, Cartagena.', $form));

    $bad = '{"titulo": "Apartamento en arriendo en Manga", "descripcion": "Dentro del conjunto Roy Bandidos y Asociados, cerca de la Tienda El Imán."}';
    $good = '{"titulo": "Apartamento en arriendo en Manga, Cartagena.", "descripcion": "Apartamento de 200 m² en Manga · Cartagena."}';
    $answers = [$bad, $good];
    $assistant = new CommercialPropertyAssistant($this->db, $this->entry, function (array $messages) use (&$answers): string { $this->prompts[] = $messages; return (string) array_shift($answers); });
    $result = $assistant->write(100, $form);
    self::assertSame(['Apartamento en arriendo en Manga, Cartagena', 'Apartamento de 200 m2 en Manga, Cartagena.'], [$result['titulo'], $result['descripcion']]);
    $prompt = $this->prompts[0][1]['content'];
    self::assertStringNotContainsString('Roy Bandidos', $prompt, 'El nombre del conjunto no va a la IA.');
    self::assertStringNotContainsString('Tienda El Imán', $prompt, 'El punto de referencia no va a la IA.');
    self::assertStringContainsString('SEO', $this->prompts[0][0]['content']);
  }

  public function testWritingNeedsDataAndTheAi(): void
  {
    try { $this->assistant('{}')->write(100, ['tipo_inmueble'=>'106']); self::fail('Se escribió sin datos.'); } catch (\InvalidArgumentException $exception) {}
    try { (new CommercialPropertyAssistant($this->db, $this->entry, new MiniMaxChat('')))->write(100, $this->form()); self::fail('Sin IA configurada.'); }
    catch (\RuntimeException $exception) { self::assertStringContainsString('MINIMAX_API_KEY', $exception->getMessage()); }
    self::assertSame(5, CommercialPropertyAssistant::remaining(100), 'Un intento fallido no gasta versiones.');
    $this->expectException(CommercialSignAccessDenied::class);
    $this->assistant('{}')->write(200, $this->form());
  }

  public function testFillKeepsOnlyCatalogValuesAndNumbers(): void
  {
    $answer = '{"tipo_inmueble": "casa", "tipo_oferta": "Arriendo", "habitaciones": 3, "banos": "2", "precio_arriendo": "2.800.000", "interiores": ["Sala", "Jacuzzi inventado", "cocina integral"], "alrededores": ["Parques cercanos"], "amoblado": "No", "estrato": "99"}';
    $result = $this->assistant($answer)->fill(100, 'Casa en arriendo de 3 habitaciones y 2 baños con sala y cocina integral, 2.800.000', ['barrio'=>'El Poblado','ciudad'=>'Medellín','pais'=>'Colombia']);
    self::assertSame('106', $result['campos']['tipo_inmueble'], 'Por etiqueta se encuentra el valor del catálogo.');
    self::assertSame('117', $result['campos']['tipo_oferta']);
    self::assertSame(['3', '2', '2800000'], [$result['campos']['habitaciones'], $result['campos']['banos'], $result['campos']['precio_arriendo']]);
    self::assertSame(['Sala', 'Cocina Integral'], $result['campos']['interiores'], 'Lo que no está en el catálogo se descarta.');
    self::assertSame(['Parques cercanos'], $result['campos']['alrededores']);
    self::assertArrayNotHasKey('estrato', $result['campos']);
    self::assertStringContainsString('alrededores más comunes en El Poblado', $this->prompts[0][1]['content'], 'La IA conoce los alrededores comunes del barrio.');
    self::assertStringNotContainsString('zonas_sociales más comunes', $this->prompts[0][1]['content'], 'Las zonas sociales no salen del barrio.');

    // Con el formulario lleno: lo que ya tiene no se cambia, lo distinto se avisa y las características solo se suman.
    $result = $this->assistant(str_replace('"habitaciones": 3', '"habitaciones": 4', str_replace('"cocina integral"', '"cocina integral", "Balcon"', $answer)))->fill(100, 'Casa de 4 habitaciones con sala, cocina integral y balcón', $this->form());
    self::assertSame(['amoblado', 'interiores', 'alrededores'], array_keys($result['campos']));
    self::assertSame(['Balcon'], $result['campos']['interiores']);
    self::assertSame(['Habitaciones: dijiste 4 y el formulario tiene 3', 'Precio de arriendo: dijiste 2800000 y el formulario tiene 2500000'], $result['diferencias']);
    self::assertStringContainsString('Lo que ya tiene el formulario', $this->prompts[1][1]['content']);

    // En Características solo se llenan características, aunque la IA traiga precios o habitaciones; basta una palabra corta.
    $result = $this->assistant($answer)->fill(100, 'sala y parques', ['alcance'=>'caracteristicas']);
    self::assertSame(['interiores', 'alrededores'], array_keys($result['campos']));
    self::assertStringNotContainsString('Campos numéricos', $this->prompts[2][1]['content']);
    $assistant = $this->assistant('{}');

    $this->expectException(\InvalidArgumentException::class);
    $assistant->fill(100, 'corto', $this->form());
  }

  public function testFormHasTheTitleStepBeforeThePhotosAndTheAiBoxes(): void
  {
    $html = CommercialPropertyEntryView::render($this->entry, 100);
    self::assertStringContainsString('data-entry-smart', $html);
    self::assertStringContainsString('data-entry-smart-known', $html, 'El llenado inteligente muestra lo que ya se tiene y lo que falta.');
    // Se dicta desde Datos, Detalles y Características; Ubicación no lo lleva.
    self::assertSame(3, substr_count($html, 'data-entry-smart aria-labelledby') + substr_count($html, 'data-entry-smart data-entry-smart-examples'));
    foreach (['cpe-smart-0-text', 'cpe-smart-1-text', 'cpe-smart-3-text'] as $id) self::assertStringContainsString('id="' . $id . '"', $html);
    self::assertStringNotContainsString('cpe-smart-2-text', $html);
    // Los horarios habituales van al navegador para llenarse de entrada.
    self::assertStringContainsString('data-schedule-defaults="{&quot;horario-mudanza-inicio-1&quot;:&quot;08:00&quot;', $html);
    self::assertStringContainsString('Marcar comunes del barrio', $html);
    self::assertStringNotContainsString('Marcar sugeridas', $html);
    self::assertStringContainsString('data-entry-write', $html);
    self::assertStringContainsString('Sección 6 de 6', $html);
    // El título va en el paso 5 y las fotos en el 6.
    self::assertMatchesRegularExpression('/data-entry-panel="4"[^>]*>.*name="titulo".*data-entry-panel="5"[^>]*>.*data-media-embedded/s', $html);
  }
}
