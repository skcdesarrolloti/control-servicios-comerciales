<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\Closures\TaskClosures;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\CommercialSettingsService;
use SCM\Commercial\Quality\QualitySurvey;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\FileRateLimiter;
use SCM\Support\PublicQuoteAccess;
use SCM\Surveys\SurveyAccess;
use SCM\Surveys\SurveyEngine;
use SCM\Surveys\SurveyPage;
use SCM\Surveys\SurveySettings;
use SCM\Views\CommercialQualityView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Encuesta de atención: a quién se envía, prueba y activación, qué se compara, quién la ve y la nota de cada funcionario. */
final class QualitySurveyTest extends TestCase
{
  private const NOW = 1790000000;
  private const HAPPY = ['nota' => '5', 'resultado' => 'otra', 'motivo' => 'precio', 'respuesta' => 'si', 'opciones' => 'si', 'seguimiento' => 'na', 'influencia' => 'neutral'];

  private Database $db;
  /** @var list<array{para:mixed,asunto:string,html:string}> */
  private array $emails = [];
  /** @var list<array{telefono:string,plantilla:string,componentes:array<int,mixed>}> */
  private array $whatsapps = [];
  /** @var array<string,mixed> */
  private array $previousSession;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 303, 'scm_employee_id' => '303', 'scm_user_cargo' => '13', 'scm_user' => 'Prueba'];
    $this->db = CommercialCallsDatabase::create();
    $this->db->pdo()->exec(CommercialCallsDatabase::SURVEYS);
    foreach ([1 => '101', 2 => '202'] as $id => $owner) {
      $this->db->insert('wp_jet_cct_tickets', ['_ID' => $id, 'fecha' => self::NOW - 86400, 'tema_ayuda' => 'Arriendo', 'estado' => 'Cerrado', 'estado_comercial' => 'Desistido', 'id_empleado' => $owner,
        'solicitante' => 'Laura Prueba', 'correo_solicitante' => 'laura' . $id . '@example.test', 'celular_solicitante' => '300123456' . $id, 'indicativo' => '57']);
    }
    $this->configure(SurveySettings::ACTIVE);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  /** @param array<string,mixed> $more */
  private function configure(string $mode, string $employee = '101', array $more = []): SurveySettings
  {
    return SurveySettings::save($this->db, 'comercial', $more + ['modo' => $mode, 'prueba' => $employee, 'minimo' => 2, 'momentos' => ['cierre' => ['activo' => true], 'postergacion' => ['activo' => true]]], '303', self::NOW - 1000);
  }

  private function engine(): SurveyEngine
  {
    return new SurveyEngine($this->db, 'comercial');
  }

  private function notifier(): CommercialCallsNotifier
  {
    return new CommercialCallsNotifier($this->db, new Settings($this->db),
      function ($to, string $subject, string $html): void { $this->emails[] = ['para' => $to, 'asunto' => $subject, 'html' => $html]; },
      function (string $phone, string $template, array $components): void { $this->whatsapps[] = ['telefono' => $phone, 'plantilla' => $template, 'componentes' => $components]; });
  }

  /** @return array<string,mixed> */
  private function task(int $id = 1): array
  {
    return $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$id]) ?? [];
  }

  /** @param array<string,mixed> $closure */
  private function capture(array $closure = [], int $task = 1): bool
  {
    return (new QualitySurvey($this->db))->capture($this->task($task), $closure + ['accion' => 'cierre', 'resultado' => 'R03', 'motivo' => 'Recibió una mejor oferta económica', 'motivo_codigo' => 'M06'], self::NOW);
  }

  private function send(int $at = self::NOW + 900): int
  {
    return (new QualitySurvey($this->db))->dispatch($this->notifier(), $at);
  }

  /** @return array<string,mixed> */
  private function row(int $id = 1): array
  {
    return $this->db->getRow('SELECT * FROM wp_scm_surveys WHERE id = ?', [$id]) ?? [];
  }

  public function testOnlyRealOutcomesOfRentTasksAreSurveyed(): void
  {
    self::assertFalse($this->capture(['resultado' => 'A01']), 'Repetida.');
    self::assertFalse($this->capture(['resultado' => 'A02']), 'Sigue en otra tarea.');
    self::assertFalse($this->capture(['no_contactar' => 1]), 'Pidió que no lo contacten.');
    self::assertFalse((new QualitySurvey($this->db))->capture(['tema_ayuda' => 'Venta'] + $this->task(), ['accion' => 'cierre', 'resultado' => 'R05'], self::NOW));
    self::assertTrue($this->capture());
    self::assertTrue($this->capture(['accion' => 'postergacion', 'resultado' => '', 'pausa_acordada' => 'si']));
    self::assertSame(['cierre', 'postergacion'], $this->db->getCol('SELECT momento FROM wp_scm_surveys'));
    self::assertStringNotContainsString('3001234561', (string) json_encode($this->row()), 'No se guarda el celular, solo una huella.');
    self::assertSame(['servicio', 'inventario', 'propietario', 'desconocido', 'otro'], array_map([QualitySurvey::class, 'family'], ['M10', 'M13', 'M14', 'M21', 'M24']));
  }

  public function testItStartsInTrialAndIsActivatedFromSettings(): void
  {
    $this->db->pdo()->exec("DELETE FROM wp_jet_cct_confi_sistema WHERE funcion = 'encuestas_atencion_comercial'");
    $default = SurveySettings::load($this->db, 'comercial');
    self::assertSame([SurveySettings::TRIAL, '1', 10], [$default->mode(), $default->trialEmployee(), $default->minimum()], 'Nace en prueba con el funcionario 1.');
    self::assertFalse($this->capture(), 'La tarea es de otra persona.');

    $this->configure(SurveySettings::TRIAL, '101');
    self::assertTrue($this->capture());
    self::assertFalse($this->capture([], 2));
    $this->configure(SurveySettings::OFF);
    self::assertFalse($this->capture(), 'Apagada no captura.');
    self::assertSame(0, $this->send(), 'Y lo que quedó pendiente no sale.');
    $this->configure(SurveySettings::ACTIVE);
    self::assertTrue($this->capture([], 2));
    $this->configure(SurveySettings::ACTIVE, '', ['momentos' => ['cierre' => ['activo' => true], 'postergacion' => ['activo' => false]]]);
    self::assertFalse($this->capture(['accion' => 'postergacion', 'resultado' => '']), 'Ese momento está desmarcado.');
  }

  /** @return iterable<string,array{0:array<string,mixed>,1:string}> */
  public static function badSettings(): iterable
  {
    yield 'sin estado' => [['modo' => ''], 'apagada, en prueba o activa'];
    yield 'prueba sin funcionario' => [['modo' => 'prueba', 'prueba' => '999'], 'funcionario'];
    yield 'mínimo en cero' => [['minimo' => 0], 'mínimo'];
    yield 'sin momentos' => [['momentos' => []], 'al menos un momento'];
  }

  /** @param array<string,mixed> $change */
  #[DataProvider('badSettings')]
  public function testSettingsAreValidated(array $change, string $message): void
  {
    $this->expectExceptionMessage($message);
    $this->configure(SurveySettings::ACTIVE, '101', $change);
  }

  public function testSettingsScreenSavesAndKeepsTheStartDate(): void
  {
    self::assertContains('encuestas', CommercialSettingsService::SECTIONS);
    $first = $this->configure(SurveySettings::TRIAL, '101');
    $again = SurveySettings::save($this->db, 'comercial', ['modo' => 'prueba', 'prueba' => '101', 'minimo' => 5, 'momentos' => ['cierre' => ['activo' => true, 'preguntas' => ['¿Nos <b>recomendaría</b>?', '', '¿Volvería?', '¿Otra más?']]]], '303', self::NOW + 5000);
    self::assertSame($first->since(), $again->since(), 'Cambiar otra cosa no vuelve a empezar la cuenta.');
    self::assertSame(['¿Nos recomendaría?', '¿Volvería?'], $again->extraQuestions('cierre'));
    self::assertSame(self::NOW + 6000, SurveySettings::save($this->db, 'comercial', ['modo' => 'activa', 'minimo' => 5, 'momentos' => ['cierre' => ['activo' => true]]], '303', self::NOW + 6000)->since());
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_confi_sistema WHERE funcion = 'encuestas_atencion_comercial'"));
    self::assertSame(SurveySettings::TRIAL, SurveySettings::load($this->db, 'inmobiliario')->mode(), 'Cada panel se activa por su lado.');
  }

  public function testItIsSentOnceAndOnlyIfTheTaskIsStillClosed(): void
  {
    $this->capture();
    self::assertSame(0, $this->send(self::NOW + 60), 'Espera unos minutos: no llega junto con el aviso del cierre.');
    self::assertSame(1, $this->send());
    self::assertSame(0, $this->send());
    self::assertSame(['laura1@example.test'], array_column($this->emails, 'para'));
    self::assertSame([CommercialCallsNotifier::TEMPLATE_SURVEY], array_column($this->whatsapps, 'plantilla'));
    self::assertStringNotContainsString('Consultora Uno', $this->emails[0]['html'], 'Es un canal aparte del consultor/a.');
    self::assertStringStartsWith('1.' . (self::NOW + 900 + SurveyEngine::VALID_SECONDS) . '.', $this->whatsapps[0]['componentes'][1]['parameters'][0]['text'], 'El enlace vence a los 7 días.');

    // La misma tarea, o la misma persona en otra tarea, no se vuelve a encuestar en la semana; una reabierta tampoco.
    $this->capture();
    self::assertSame(0, $this->send());
    self::assertSame('omitida', $this->row(2)['estado']);
    $this->db->update('wp_jet_cct_tickets', ['celular_solicitante' => '+57 300 123 4561'], ['_ID' => 2]);
    $this->capture([], 2);
    self::assertSame(0, $this->send(), 'Es la misma persona.');
    $this->db->update('wp_jet_cct_tickets', ['celular_solicitante' => '3009998877', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo'], ['_ID' => 2]);
    $this->capture([], 2);
    self::assertSame(0, $this->send());

    // Sin correo ni celular válidos, o con los canales bloqueados, no hay por dónde enviarla.
    $this->db->update('wp_jet_cct_tickets', ['estado' => 'Cerrado', 'estado_comercial' => 'Cerrado', 'correo_solicitante' => '', 'celular_solicitante' => '123'], ['_ID' => 2]);
    $this->capture([], 2);
    self::assertSame(0, $this->send());
    self::assertCount(1, $this->emails);
  }

  public function testTrialCanBeRepeatedWithTheSamePhone(): void
  {
    $this->configure(SurveySettings::TRIAL, '101');
    $this->capture();
    self::assertSame(1, $this->send());
    $this->capture();
    self::assertSame(1, $this->send(), 'En prueba no hay límite por persona.');
  }

  public function testAnswerIsSavedOnceAndComparedWithWhatWasRegistered(): void
  {
    $this->capture();
    $this->send();
    $engine = $this->engine();
    foreach ([['respuesta' => 'tal vez', '¿Le respondimos a tiempo?'], ['nota' => '9', '¿Cómo califica']] as $wrong) {
      try {
        $engine->answer(1, $wrong + self::HAPPY, self::NOW + 1000);
        self::fail('Una opción que no existe no se guarda.');
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString($wrong[0], $exception->getMessage());
      }
    }
    $result = $engine->answer(1, ['comentario' => '<b>Todo bien</b>'] + self::HAPPY, self::NOW + 1000);
    self::assertFalse($result['revisar'] ?? true, 'Coincide y no hay quejas.');
    self::assertSame(['resultado' => 'coincide', 'motivo' => 'coincide'], json_decode((string) $this->row()['contraste'], true));
    self::assertSame(['Todo bien', 5], [$this->row()['comentario'], (int) $this->row()['nota']]);
    self::assertNull($engine->answer(1, ['resultado' => 'busca'] + self::HAPPY, self::NOW + 1100), 'Se responde una sola vez.');
    self::assertSame('Desistido', $this->task()['estado_comercial'], 'Responder no cambia la tarea.');
  }

  /** @return iterable<string,array{0:array<string,string>}> */
  public static function complaints(): iterable
  {
    yield 'dice que sigue buscando' => [['resultado' => 'busca']];
    yield 'no le respondieron a tiempo' => [['respuesta' => 'no']];
    yield 'la atención influyó en contra' => [['influencia' => 'negativa']];
    yield 'otro motivo' => [['motivo' => 'servicio']];
    yield 'mala nota' => [['nota' => '2']];
  }

  /** @param array<string,string> $change */
  #[DataProvider('complaints')]
  public function testDifferencesAndComplaintsGoToReview(array $change): void
  {
    $this->capture();
    $this->send();
    self::assertTrue($this->engine()->answer(1, $change + self::HAPPY, self::NOW + 1000)['revisar'] ?? false);
  }

  public function testOwnQuestionsStayWithTheSurveyAndDoNotTriggerAReview(): void
  {
    $this->configure(SurveySettings::ACTIVE, '', ['momentos' => ['cierre' => ['activo' => true, 'preguntas' => ['¿Vio el inmueble en Facebook?']]]]);
    $this->capture();
    $this->configure(SurveySettings::ACTIVE, '', ['momentos' => ['cierre' => ['activo' => true, 'preguntas' => ['Otra pregunta']]]]);
    $this->send();
    self::assertSame('¿Vio el inmueble en Facebook?', SurveyEngine::questionsOf($this->row())['x0'][0], 'Cambiarla no altera las ya creadas.');
    self::assertFalse($this->engine()->answer(1, ['x0' => 'no'] + self::HAPPY, self::NOW + 1000)['revisar'] ?? true);
  }

  public function testUnknownNeverCountsAsADifference(): void
  {
    $this->capture(['resultado' => 'R06', 'motivo_codigo' => 'M21']);
    $this->send();
    $this->engine()->answer(1, ['resultado' => 'desiste'] + self::HAPPY, self::NOW + 1000);
    self::assertSame(['resultado' => 'sin_base', 'motivo' => 'sin_base'], json_decode((string) $this->row()['contraste'], true));
  }

  public function testReviewIsByAnotherPersonAndTheConsultantNeverSeesTheAnswer(): void
  {
    $this->capture();
    $this->send();
    $this->engine()->answer(1, ['respuesta' => 'no', 'comentario' => 'Nadie me llamó'] + self::HAPPY, self::NOW + 1000);
    $engine = $this->engine();
    self::assertSame([], $engine->listing([], '101', self::NOW + 2000)['rows'], 'El responsable no la ve.');
    self::assertSame([], $engine->listing([], '', self::NOW + 2000)['rows']);
    $this->configure(SurveySettings::TRIAL, '101');
    self::assertCount(1, $engine->listing([], '101', self::NOW + 2000)['rows'], 'En la prueba, la misma persona hace los dos papeles.');
    $policy = new CommercialAccessPolicy(new Settings($this->db), $this->db, ['13']);
    self::assertStringContainsString('En prueba.', CommercialQualityView::page([], $this->db, $policy, 'https://panel.test/public', self::NOW + 2000));
    $this->configure(SurveySettings::ACTIVE);
    $listing = $engine->listing([], '303', self::NOW + 2000);
    self::assertSame([1, 1, 0], [$listing['counts']['por_revisar'], $listing['counts']['respondidas'], $listing['counts']['sin_respuesta']]);

    $html = CommercialQualityView::page([], $this->db, $policy, 'https://panel.test/public', self::NOW + 2000);
    self::assertStringContainsString('Nadie me llamó', $html);
    self::assertStringContainsString('Arrendó con otra inmobiliaria · Recibió una mejor oferta económica', $html);
    self::assertStringNotContainsString('encuesta.php', $html, 'El enlace del cliente nunca sale en el panel.');
    self::assertStringNotContainsString('En prueba.', $html);

    try {
      $engine->review(1, 'corroborada', 'Yo mismo lo reviso', '101', self::NOW + 2000);
      self::fail('El responsable no puede revisarse.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('otra persona', $exception->getMessage());
    }
    $engine->review(1, 'corroborada', 'No hay contacto en la tarea; se acordó llamarla', '303', self::NOW + 2000);
    self::assertSame(0, $engine->listing([], '303', self::NOW + 2100)['counts']['por_revisar']);
    $this->expectExceptionMessage('ya fue revisada');
    $engine->review(1, 'descartada', 'Otra conclusión', '303', self::NOW + 2200);
  }

  public function testScoresNeedAMinimumOfAnswersAndJoinBothPanels(): void
  {
    $answer = static fn(string $onTime, string $solved): string => (string) json_encode(['respuesta' => $onTime, 'resuelto' => $solved]);
    foreach ([['comercial', '101', 'respondida', 5, $answer('si', 'si'), 'cliente'], ['inmobiliario', '101', 'respondida', 4, $answer('no', 'parte'), 'propietario'], ['inmobiliario', '101', 'enviada', 0, null, 'propietario'],
      ['comercial', '202', 'respondida', 1, $answer('no', 'no'), 'cliente'], ['comercial', '202', 'respondida', 1, $answer('no', 'no'), 'cliente']] as $index => [$panel, $employee, $state, $score, $answers, $audience]) {
      // La última es de hace más de 90 días.
      $this->db->insert('wp_scm_surveys', ['panel' => $panel, 'momento' => 'cierre', 'id_registro' => 1, 'audiencia' => $audience, 'id_empleado' => $employee, 'fecha' => self::NOW, 'estado' => $state, 'interno' => '{}', 'enviada_en' => self::NOW - ($index === 4 ? 100 : 1) * 86400, 'nota' => $score, 'respuesta' => $answers]);
    }
    $scores = $this->engine()->scores(90, '', self::NOW);
    self::assertSame(['101', '202'], array_column($scores['funcionarios'], 'id'));
    [$first, $second] = $scores['funcionarios'];
    self::assertSame([2, 3, 4.5, 50, 50, ['Comercial', 'Inmobiliario']], [$first['respondidas'], $first['enviadas'], $first['nota'], $first['a_tiempo'], $first['resuelto'], $first['paneles']]);
    self::assertSame([1, null, null], [$second['respondidas'], $second['nota'], $second['a_tiempo']], 'Una sola queja no califica a nadie.');
    self::assertSame(['Cliente', 'Propietario'], array_column($scores['audiencias'], 'nombre'));
    self::assertSame(1.0, $this->engine()->scores(365, '', self::NOW)['funcionarios'][1]['nota']);
    self::assertCount(1, $this->engine()->scores(90, 'inmobiliario', self::NOW)['funcionarios']);

    // Mi calificación: solo promedios, y solo si ya se le está calificando.
    $own = $this->engine()->own('101', self::NOW);
    self::assertSame([true, 4.5, 2], [$own['activa'], $own['periodos'][1]['nota'], $own['periodos'][1]['respondidas']]);
    self::assertSame(['nombre', 'enviadas', 'respondidas', 'participacion', 'nota', 'a_tiempo', 'resuelto', 'paneles'], array_keys($own['periodos'][0]));
    self::assertNull($this->engine()->own('202', self::NOW)['periodos'][1]['nota']);
    $this->configure(SurveySettings::TRIAL, '101');
    self::assertFalse($this->engine()->own('202', self::NOW)['activa'], 'En prueba, solo quien prueba la ve.');

    $policy = new CommercialAccessPolicy(new Settings($this->db), $this->db, ['13']);
    $html = CommercialQualityView::page(['ca_vista' => 'calificacion'], $this->db, $policy, 'https://panel.test/public', self::NOW);
    self::assertStringContainsString('4,5', $html);
    self::assertStringContainsString('Aún sin nota: necesita 2 respuestas', $html);
  }

  public function testReviewNoticeOnlyReachesThePersonInTheTrial(): void
  {
    (new CommercialInternalNotifications($this->db, new Settings($this->db)))->save([CommercialCallsNotifier::EVENT_SURVEY_REVIEW => ['303', '404']]);
    $this->configure(SurveySettings::TRIAL, '202');
    $this->notifier()->surveyToReview(7, '101');
    self::assertSame([['202@example.test']], array_column($this->emails, 'para'));
    self::assertStringContainsString('tab=calidad', $this->emails[0]['html']);
    $this->configure(SurveySettings::ACTIVE);
    $this->notifier()->surveyToReview(7, '303');
    self::assertSame(['404@example.test'], $this->emails[1]['para'], 'Activa: a los marcados, menos quien atendió.');
  }

  public function testPublicPageOnlyOpensWithItsOwnSignedLink(): void
  {
    $this->db->insert('wp_scm_surveys', ['id' => 5, 'panel' => 'comercial', 'momento' => 'postergacion', 'id_registro' => 1, 'numero' => '1', 'audiencia' => 'cliente', 'id_empleado' => '101', 'fecha' => time() - 900, 'estado' => 'enviada', 'interno' => '{"resultado":"pausa","motivo":"desconocido","pausa":"si","alertas":0}', 'enviada_en' => time() - 60, 'vence' => time() + 86400]);
    $limits = sys_get_temp_dir() . '/scm-survey-' . getmypid();
    $warned = 0;
    $page = function (string $reference, string $method = 'GET', array $post = [], string $panel = 'comercial') use ($limits, &$warned): string {
      ob_start();
      @(new SurveyPage($this->db, $panel, new FileRateLimiter($limits), static function () use (&$warned): void { $warned++; throw new \RuntimeException('el aviso falla'); }, '/x.css', ''))->handle(['e' => $reference], $post, $method, '127.0.0.1');
      return (string) ob_get_clean();
    };
    $link = SurveyAccess::reference(5, time() + 86400);
    self::assertStringContainsString('¿Acordó con nosotros retomar la búsqueda más adelante?', $page($link));
    self::assertStringContainsString('Encuesta no disponible', $page($link, 'GET', [], 'inmobiliario'), 'Cada panel abre solo las suyas.');
    foreach (['x' . $link, PublicQuoteAccess::reference(5), '5', SurveyAccess::reference(5, time() - 5)] as $wrong) {
      self::assertStringContainsString('Encuesta no disponible', $page($wrong));
    }
    self::assertStringContainsString('Falta responder', $page($link, 'POST', ['nota' => '1', 'resultado' => 'pausa']));
    self::assertStringContainsString('¡Recibido!', $page($link, 'POST', ['nota' => '1', 'resultado' => 'pausa', 'pausa' => 'si'] + self::HAPPY), 'Aunque falle el aviso interno.');
    self::assertSame(1, $warned);
    self::assertStringContainsString('¡Recibido!', $page($link), 'Al volver a abrirlo no se puede cambiar.');
  }

  public function testClosingATaskLeavesItsSurveyReady(): void
  {
    $this->db->pdo()->exec("CREATE TABLE wp_scm_task_closures (id INTEGER PRIMARY KEY, token TEXT, id_tarea INTEGER, accion TEXT, resultado TEXT, motivo TEXT, motivo_codigo TEXT, tema TEXT, id_empleado TEXT, autor TEXT, estado_previo TEXT, inmobiliaria TEXT, fecha INTEGER)");
    $this->configure(SurveySettings::TRIAL, '101');
    $closures = new TaskClosures($this->db, new Settings($this->db));
    foreach ([1, 2] as $id) $closures->record($this->task($id), ['accion' => 'cierre', 'resultado' => 'R05', 'motivo' => 'Ya no necesita el inmueble', 'motivo_codigo' => 'M19'], '303', self::NOW);
    self::assertSame([1], array_map('intval', $this->db->getCol('SELECT id_registro FROM wp_scm_surveys')), 'Durante la prueba, solo la tarea de esa persona.');
    self::assertContains('calidad', CommercialAccessPolicy::OPT_IN_VIEWS);
  }

  public function testSharedModuleIsTheSameInBothPanels(): void
  {
    $other = dirname(__DIR__, 3) . '/control-servicios-inmobiliarios';
    if (!is_dir($other . '/src/Surveys')) {
      self::markTestSkipped('El panel inmobiliario no está al lado.');
    }
    $read = static fn(string $file): string => str_replace("\r\n", "\n", (string) file_get_contents($file));
    foreach (glob(dirname(__DIR__, 2) . '/src/Surveys/*.php') ?: [] as $file) {
      self::assertSame($read($file), $read($other . '/src/Surveys/' . basename($file)), basename($file) . ' debe ser igual en los dos paneles.');
    }
    self::assertSame($read(dirname(__DIR__, 2) . '/public/assets/css/public-survey.css'), $read($other . '/public/assets/css/public-survey.css'));
  }
}
