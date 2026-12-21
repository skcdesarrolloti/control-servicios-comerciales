<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\Closures\TaskClosures;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\FollowUp\FollowUpTrial;
use SCM\Commercial\Quality\QualitySurvey;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Controller\PublicSurveyPageController;
use SCM\Support\FileRateLimiter;
use SCM\Support\PublicQuoteAccess;
use SCM\Support\PublicSurveyAccess;
use SCM\Views\CommercialQualityView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Encuesta al cliente al postergar o cerrar: a quién se envía, qué se compara y quién la ve. */
final class QualitySurveyTest extends TestCase
{
  private const NOW = 1790000000;
  private const HAPPY = ['resultado' => 'otra', 'motivo' => 'precio', 'respuesta' => 'si', 'opciones' => 'si', 'seguimiento' => 'na', 'influencia' => 'neutral'];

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
        'solicitante' => 'Laura Prueba', 'correo_solicitante' => 'laura@example.test', 'celular_solicitante' => '3001234567', 'indicativo' => '57']);
    }
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  private function survey(): QualitySurvey
  {
    return new QualitySurvey($this->db);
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
  private function capture(array $closure = [], int $task = 1, string $only = ''): bool
  {
    return $this->survey()->capture($this->task($task), $closure + ['accion' => 'cierre', 'resultado' => 'R03', 'motivo' => 'Recibió una mejor oferta económica', 'motivo_codigo' => 'M06'], self::NOW, $only);
  }

  private function send(int $at = self::NOW + 900): int
  {
    return $this->survey()->dispatch($this->notifier(), $at, '');
  }

  /** @return array<string,mixed> */
  private function row(int $id = 1): array
  {
    return $this->db->getRow('SELECT * FROM wp_scm_quality_surveys WHERE id = ?', [$id]) ?? [];
  }

  public function testOnlyRealOutcomesOfRentTasksAreSurveyed(): void
  {
    self::assertFalse($this->capture(['resultado' => 'A01']), 'Repetida.');
    self::assertFalse($this->capture(['resultado' => 'A02']), 'Sigue en otra tarea.');
    self::assertFalse($this->capture(['no_contactar' => 1]), 'Pidió que no lo contacten.');
    self::assertFalse($this->survey()->capture(['tema_ayuda' => 'Venta'] + $this->task(), ['accion' => 'cierre', 'resultado' => 'R05'], self::NOW, ''));
    self::assertFalse($this->capture([], 1, '202'), 'En prueba con otra persona.');
    self::assertTrue($this->capture([], 1, '101'));
    self::assertTrue($this->capture(['accion' => 'postergacion', 'resultado' => '', 'pausa_acordada' => 'si']));
    self::assertSame('1', FollowUpTrial::EMPLOYEE, 'Mientras se prueba, solo las tareas del funcionario 1.');
    self::assertSame(['servicio', 'inventario', 'propietario', 'desconocido', 'otro'], array_map([QualitySurvey::class, 'family'], ['M10', 'M13', 'M14', 'M21', 'M24']));
  }

  public function testItIsSentOnceAndOnlyIfTheTaskIsStillClosed(): void
  {
    $this->capture();
    self::assertSame(0, $this->send(self::NOW + 60), 'Espera unos minutos: no llega junto con el aviso del cierre.');
    self::assertSame(1, $this->send());
    self::assertSame(0, $this->send());
    self::assertSame(['laura@example.test'], array_column($this->emails, 'para'));
    self::assertSame([CommercialCallsNotifier::TEMPLATE_SURVEY], array_column($this->whatsapps, 'plantilla'));
    self::assertStringNotContainsString('Consultora Uno', $this->emails[0]['html'], 'Es un canal aparte del consultor/a.');
    self::assertStringStartsWith('1.' . (self::NOW + 900 + QualitySurvey::VALID_SECONDS) . '.', $this->whatsapps[0]['componentes'][1]['parameters'][0]['text'], 'El enlace vence a los 7 días.');

    // Otro cierre de la misma tarea en la semana no vuelve a encuestar; una reabierta tampoco.
    $this->capture();
    self::assertSame(0, $this->send());
    self::assertSame('omitida', $this->row(2)['estado']);
    $this->capture([], 2);
    $this->db->update('wp_jet_cct_tickets', ['estado' => 'Nuevo', 'estado_comercial' => 'Nuevo'], ['_ID' => 2]);
    self::assertSame(0, $this->send());

    // Sin correo ni celular válidos, o con los canales bloqueados, no hay por dónde enviarla.
    $this->db->update('wp_jet_cct_tickets', ['estado' => 'Cerrado', 'estado_comercial' => 'Cerrado', 'correo_solicitante' => '', 'celular_solicitante' => '123'], ['_ID' => 2]);
    $this->capture([], 2);
    self::assertSame(0, $this->send());
    self::assertCount(1, $this->emails);
  }

  public function testAnswerIsSavedOnceAndComparedWithWhatWasRegistered(): void
  {
    $this->capture();
    $this->send();
    $survey = $this->survey();
    try {
      $survey->answer(1, ['respuesta' => 'tal vez'] + self::HAPPY, self::NOW + 1000);
      self::fail('Una opción que no existe no se guarda.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('¿Le respondimos a tiempo?', $exception->getMessage());
    }
    $result = $survey->answer(1, ['comentario' => '<b>Todo bien</b>'] + self::HAPPY, self::NOW + 1000);
    self::assertSame([true, false], [$result['guardada'], $result['revisar']], 'Coincide y no hay quejas.');
    self::assertSame(['resultado' => 'coincide', 'motivo' => 'coincide'], json_decode((string) $this->row()['contraste'], true));
    self::assertSame('Todo bien', $this->row()['comentario']);
    self::assertFalse($survey->answer(1, ['resultado' => 'busca'] + self::HAPPY, self::NOW + 1100)['guardada'], 'Se responde una sola vez.');
    self::assertSame('Desistido', $this->task()['estado_comercial'], 'Responder no cambia la tarea.');
  }

  /** @return iterable<string,array{0:array<string,string>}> */
  public static function complaints(): iterable
  {
    yield 'dice que sigue buscando' => [['resultado' => 'busca']];
    yield 'no le respondieron a tiempo' => [['respuesta' => 'no']];
    yield 'la atención influyó en contra' => [['influencia' => 'negativa']];
    yield 'otro motivo' => [['motivo' => 'servicio']];
  }

  /** @param array<string,string> $change */
  #[\PHPUnit\Framework\Attributes\DataProvider('complaints')]
  public function testDifferencesAndComplaintsGoToReview(array $change): void
  {
    $this->capture();
    $this->send();
    self::assertTrue($this->survey()->answer(1, $change + self::HAPPY, self::NOW + 1000)['revisar']);
  }

  public function testUnknownNeverCountsAsADifference(): void
  {
    $this->capture(['resultado' => 'R06', 'motivo_codigo' => 'M21']);
    $this->send();
    $this->survey()->answer(1, ['resultado' => 'desiste'] + self::HAPPY, self::NOW + 1000);
    self::assertSame(['resultado' => 'sin_base', 'motivo' => 'sin_base'], json_decode((string) $this->row()['contraste'], true));
  }

  public function testReviewIsByAnotherPersonAndTheConsultantNeverSeesTheAnswer(): void
  {
    $this->capture();
    $this->send();
    $this->survey()->answer(1, ['respuesta' => 'no', 'comentario' => 'Nadie me llamó'] + self::HAPPY, self::NOW + 1000);
    $survey = $this->survey();
    self::assertSame([], $survey->listing([], '101', self::NOW + 2000, '')['rows'], 'El responsable no la ve.');
    self::assertSame([], $survey->listing([], '', self::NOW + 2000, '')['rows']);
    self::assertCount(1, $survey->listing([], '101', self::NOW + 2000, '101')['rows'], 'En la prueba, la misma persona hace los dos papeles.');
    $listing = $survey->listing([], '303', self::NOW + 2000, '');
    self::assertSame([1, 1, 0], [$listing['counts']['por_revisar'], $listing['counts']['respondidas'], $listing['counts']['sin_respuesta']]);

    $policy = new CommercialAccessPolicy(new Settings($this->db), $this->db, ['13']);
    $html = CommercialQualityView::page([], $this->db, $policy, 'https://panel.test/public', self::NOW + 2000, '');
    self::assertStringContainsString('Nadie me llamó', $html);
    self::assertStringContainsString('Arrendó con otra inmobiliaria · Recibió una mejor oferta económica', $html);
    self::assertStringNotContainsString('encuesta.php', $html, 'El enlace del cliente nunca sale en el panel.');

    try {
      $survey->review(1, 'corroborada', 'Yo mismo lo reviso', '101', self::NOW + 2000, '');
      self::fail('El responsable no puede revisarse.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('otra persona', $exception->getMessage());
    }
    $survey->review(1, 'corroborada', 'No hay contacto en la tarea; se acordó llamarla', '303', self::NOW + 2000, '');
    self::assertSame(0, $survey->listing([], '303', self::NOW + 2100, '')['counts']['por_revisar']);
    $this->expectExceptionMessage('ya fue revisada');
    $survey->review(1, 'descartada', 'Otra conclusión', '303', self::NOW + 2200, '');
  }

  public function testReviewNoticeOnlyReachesThePersonInTheTrial(): void
  {
    (new CommercialInternalNotifications($this->db, new Settings($this->db)))->save([CommercialCallsNotifier::EVENT_SURVEY_REVIEW => ['303', '404']]);
    $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => 1, 'id_empleado' => '1', 'nombre' => 'Quien prueba', 'correo' => 'prueba@example.test', 'celular' => '3000000001', 'activo' => 'Si']);
    $this->notifier()->surveyToReview(7, '101');
    self::assertSame([['prueba@example.test']], array_column($this->emails, 'para'));
    self::assertStringContainsString('tab=calidad', $this->emails[0]['html']);
  }

  public function testPublicPageOnlyOpensWithItsOwnSignedLink(): void
  {
    $this->db->insert('wp_scm_quality_surveys', ['id' => 5, 'id_tarea' => 1, 'accion' => 'postergacion', 'id_empleado' => '101', 'fecha' => time() - 900, 'estado' => 'enviada', 'interno' => '{"resultado":"pausa","motivo":"desconocido","pausa":"si","alertas":0}', 'enviada_en' => time() - 60, 'vence' => time() + 86400]);
    $limits = sys_get_temp_dir() . '/scm-survey-' . getmypid();
    $page = function (string $reference, string $method = 'GET', array $post = []) use ($limits): string {
      ob_start();
      @(new PublicSurveyPageController($this->db, new Settings($this->db), new FileRateLimiter($limits)))->handle(['e' => $reference], $post, $method, '127.0.0.1');
      return (string) ob_get_clean();
    };
    $link = PublicSurveyAccess::reference(5, time() + 86400);
    self::assertStringContainsString('¿Acordó con nosotros retomar la búsqueda más adelante?', $page($link));
    foreach ([substr($link, 0, -4) . 'zzzz', PublicQuoteAccess::reference(5), '5', PublicSurveyAccess::reference(5, time() - 5)] as $wrong) {
      self::assertStringContainsString('Encuesta no disponible', $page($wrong));
    }
    self::assertStringContainsString('Falta responder', $page($link, 'POST', ['resultado' => 'pausa']));
    self::assertStringContainsString('¡Recibido!', $page($link, 'POST', ['resultado' => 'pausa', 'pausa' => 'si'] + self::HAPPY));
    self::assertStringContainsString('¡Recibido!', $page($link), 'Al volver a abrirlo no se puede cambiar.');
  }

  public function testClosingATaskLeavesItsSurveyReady(): void
  {
    $this->db->pdo()->exec("CREATE TABLE wp_scm_task_closures (id INTEGER PRIMARY KEY, token TEXT, id_tarea INTEGER, accion TEXT, resultado TEXT, motivo TEXT, motivo_codigo TEXT, tema TEXT, id_empleado TEXT, autor TEXT, estado_previo TEXT, inmobiliaria TEXT, fecha INTEGER)");
    $this->db->update('wp_jet_cct_tickets', ['id_empleado' => FollowUpTrial::EMPLOYEE], ['_ID' => 1]);
    $closures = new TaskClosures($this->db, new Settings($this->db));
    foreach ([1, 2] as $id) $closures->record($this->task($id), ['accion' => 'cierre', 'resultado' => 'R05', 'motivo' => 'Ya no necesita el inmueble', 'motivo_codigo' => 'M19'], '303', self::NOW);
    self::assertSame([1], array_map('intval', $this->db->getCol('SELECT id_tarea FROM wp_scm_quality_surveys')), 'Durante la prueba, solo la tarea de esa persona.');
    self::assertContains('calidad', CommercialAccessPolicy::OPT_IN_VIEWS);
  }
}
