<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Medios\MedioEquivalences;
use SCM\Commercial\Medios\MedioResolver;
use SCM\Commercial\Medios\MedioSeed;
use SCM\Commercial\Medios\TaskOrigin;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialTicketModalView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Origen y canal: lo que dice cada medio sin tocar los registros, y su corrección en la tarea. */
final class TaskOriginTest extends TestCase
{
  private const NOW = 1790000000;
  private Database $db;
  /** @var array<string,mixed> */
  private array $previousSession;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 303, 'scm_employee_id' => '303', 'scm_user_cargo' => '13', 'scm_user' => 'Prueba'];
    $this->db = CommercialCallsDatabase::create();
    $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN fecha_actualizacion INTEGER');
  }

  protected function tearDown(): void { $_SESSION = $this->previousSession; }

  /** @param array<string,mixed> $more @return array<string,mixed> */
  private function task(array $more = []): array
  {
    $this->db->insert('wp_jet_cct_tickets', $more + ['fecha' => self::NOW - 86400, 'tema_ayuda' => 'Arriendo', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo', 'id_empleado' => '101', 'medio' => 'WhatsApp']);
    return (array) $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [(int) $this->db->lastInsertId()]);
  }

  public function testEveryMedioOfTheListHasItsEquivalence(): void
  {
    $definition = MedioEquivalences::definition();
    $known = array_map(MedioResolver::key(...), array_keys($definition['medios']));
    foreach (array_keys(MedioSeed::ROWS) as $medio) self::assertContains(MedioResolver::key((string) $medio), $known, (string) $medio);
    foreach ($definition['medios'] as $medio => [$origin, $channel, $decision]) {
      self::assertTrue($origin === null || isset($definition['origenes'][$origin]), $medio);
      self::assertTrue($channel === null || isset($definition['canales'][$channel]), $medio);
      self::assertArrayHasKey($decision, MedioEquivalences::DECISIONS);
    }
    foreach ($definition['origenes'] as [, $family]) self::assertArrayHasKey($family, $definition['familias']);
    $equivalences = new MedioEquivalences($this->db);
    self::assertSame(['finca_raiz', ''], array_values(array_slice($equivalences->of('Finca Raíz'), 0, 2)), 'Un portal es un origen; por dónde escribió no se sabe.');
    self::assertSame(['', 'whatsapp'], array_values(array_slice($equivalences->of('WhatsApp'), 0, 2)), 'WhatsApp es un canal, no cómo nos conoció.');
    self::assertSame(['', '', 'por_validar', ''], array_values($equivalences->of('Medio nuevo')));
  }

  public function testCorrectingAMedioKeepsTheHistoryAndTheRecords(): void
  {
    $task = $this->task(['medio' => 'Publicidad']);
    $equivalences = new MedioEquivalences($this->db);
    self::assertTrue($equivalences->save('Publicidad', 'google', '', 'Toda la publicidad es de Google', '1', self::NOW));
    self::assertFalse($equivalences->save('Publicidad', 'google', '', 'Otra vez', '1', self::NOW));
    $equivalences->save('Publicidad', 'facebook', '', 'Era de Facebook', '1', self::NOW + 1);
    self::assertSame(['facebook', 'corregido'], [(new MedioEquivalences($this->db))->of('Publicidad')['origen'], (new MedioEquivalences($this->db))->of('Publicidad')['decision']]);
    self::assertSame('facebook', (new MedioEquivalences($this->db))->of('Anuncios', ['Publicidad'])['origen'], 'Si se renombra el medio, conserva lo que significaba.');
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_medio_equivalences'), 'Cada cambio queda.');
    self::assertSame('Publicidad', $this->db->getVar('SELECT medio FROM wp_jet_cct_tickets WHERE _ID = ?', [$task['_ID']]), 'El registro no cambia.');
    $this->expectExceptionMessage('por qué se cambia');
    $equivalences->save('Publicidad', 'google', '', '', '1', self::NOW);
  }

  public function testTheTaskIsCorrectedWithProofAndReasonAndKeepsItsMedio(): void
  {
    $origin = new TaskOrigin($this->db, new Settings($this->db));
    $task = $this->task();
    $view = $origin->view($task);
    self::assertSame(['WhatsApp', '', 'whatsapp', false], [$view['medio'], $view['origen'], $view['canal'], $view['corregido']]);
    self::assertSame('', $origin->save($task, ['origen' => '', 'canal' => 'whatsapp'], '101', self::NOW), 'Sin cambios no pide nada.');
    foreach ([[['soporte' => ''], 'cómo lo sabemos'], [['motivo' => ''], 'motivo'], [['origen' => 'inventado'], 'origen de la lista']] as [$bad, $message]) {
      try { $origin->save($task, $bad + ['origen' => 'instagram', 'canal' => 'whatsapp', 'soporte' => 'cliente', 'motivo' => 'Vio la historia'], '101', self::NOW); self::fail($message); }
      catch (\InvalidArgumentException $exception) { self::assertStringContainsString($message, $exception->getMessage()); }
    }
    $note = $origin->save($task, ['origen' => 'instagram', 'canal' => 'whatsapp', 'soporte' => 'cliente', 'motivo' => 'Vio la historia'], '101', self::NOW);
    self::assertSame('Origen y canal corregidos: origen Instagram, canal WhatsApp. Lo dijo el cliente. Motivo: Vio la historia', $note);
    $saved = (array) $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$task['_ID']]);
    self::assertSame(['WhatsApp', self::NOW], [$saved['medio'], (int) $saved['fecha_actualizacion']]);
    $origin->save($saved, ['origen' => 'facebook', 'canal' => 'whatsapp', 'soporte' => 'mensaje', 'motivo' => 'El enlace era de Facebook'], '101', self::NOW + 5);
    $view = $origin->view($saved);
    self::assertSame(['facebook', true, 2, 'origen Facebook, canal WhatsApp'], [$view['origen'], $view['corregido'], count($view['historial']), $view['historial'][0]['texto']]);
  }

  public function testItIsInTrialAndOnlyForOpenTasksOfClients(): void
  {
    self::assertContains(TaskOrigin::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertTrue(TaskOrigin::applies(['tema_ayuda' => 'Captación', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo']));
    self::assertFalse(TaskOrigin::applies(['tema_ayuda' => 'Avaluo', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo']));
    self::assertFalse(TaskOrigin::applies(['tema_ayuda' => 'Venta', 'estado' => 'Cerrado', 'estado_comercial' => 'Desistido']));
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/CommercialApiController.php');
    self::assertMatchesRegularExpression('/function originTask.*?verify\(.*?TaskOrigin::ACTION.*?authorizeTicketScope\(/s', $source);
    $task = $this->task();
    $settings = new Settings($this->db);
    $view = fn(): string => CommercialTicketModalView::render(['ticket' => $task, 'timeline' => []], new CommercialAccessPolicy($settings, $this->db, ['13']), []);
    self::assertStringContainsString('data-commercial-task-origin="' . $task['_ID'] . '"', $view());
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 101, 'scm_employee_id' => '101', 'scm_user_cargo' => '9', 'scm_user' => 'Consultora'];
    self::assertStringNotContainsString('data-commercial-task-origin', $view());
  }
}
