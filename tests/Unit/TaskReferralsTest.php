<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Medios\TaskReferrals;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;
use Tests\Fixtures\CommercialCallsDatabase;

/** Quién recomendó: un aliado comprobado por otra persona, nunca una suposición. */
final class TaskReferralsTest extends TestCase
{
  private const NOW = 1798100000;
  private Database $db;
  private TaskReferrals $referrals;
  /** @var array<string,mixed> */
  private array $task = ['_ID' => 55, 'fecha' => self::NOW - 86400, 'tema_ayuda' => 'Captacion', 'estado' => 'Cerrado', 'estado_comercial' => 'Captado', 'id_pph' => '7'];

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    $this->db = CommercialCallsDatabase::create();
    $this->db->pdo()->exec('DROP TABLE IF EXISTS wp_jet_cct_club_pph');
    $this->db->pdo()->exec("CREATE TABLE wp_jet_cct_club_pph (_ID INTEGER PRIMARY KEY, nombre TEXT, cargo TEXT, nombre_copropiedad TEXT, tarjeta_bienvenida TEXT); INSERT INTO wp_jet_cct_club_pph VALUES (7, 'Ana Portera', 'Portero', 'Torre Mar', '1200'), (8, 'Luis Ruiz', 'Conserje', '', '')");
    $this->referrals = new TaskReferrals($this->db);
  }

  /** @param array<string,mixed> $more @return array<string,mixed> */
  private static function input(array $more = []): array
  {
    return $more + ['aliado' => '7', 'actor' => '16', 'recomendado' => '2026-12-01', 'soporte' => 'mensaje', 'nota' => 'Se ve en el chat', 'revision' => '0'];
  }

  /** @param callable():mixed $work */
  private function rejects(string $message, callable $work): void
  {
    try {
      $work();
    } catch (\InvalidArgumentException $error) {
      self::assertStringContainsString($message, $error->getMessage());
      return;
    }
    self::fail('Debía rechazar: ' . $message);
  }

  public function testItNeedsARealAllyAProofAndADateBeforeTheTask(): void
  {
    $view = $this->referrals->view($this->task, '101', true);
    self::assertSame([null, 7, false], [$view['actual'], $view['pista']['id'], $view['verificar']], 'El aliado de la tarea es una pista, no una prueba.');
    foreach (['Elige al aliado' => ['aliado' => '99'], 'qué relación' => ['actor' => '19'], 'No puede ser después' => ['recomendado' => '2027-06-01'], 'cómo lo sabemos' => ['soporte' => ''], 'dónde se ve' => ['nota' => 'x']] as $message => $more) {
      $this->rejects(mb_substr($message, 1), fn() => $this->referrals->save($this->task, self::input($more), '101', self::NOW));
    }
    $this->rejects('arriendo, venta o captación', fn() => $this->referrals->save(['tema_ayuda' => 'Ruta'] + $this->task, self::input(), '101', self::NOW));
    self::assertSame(['#7 · Ana Portera · Portero · Torre Mar'], array_column($this->referrals->search('porte'), 'texto'));
    self::assertSame([[7], [], []], [array_column($this->referrals->search('1200'), 'id'), $this->referrals->search('an'), $this->referrals->search('%%%')]);
    self::assertCount(18, TaskReferrals::ACTORS);
  }

  public function testAnotherPersonVerifiesItAndAChangeStartsOver(): void
  {
    $this->referrals->save($this->task, self::input(), '101', self::NOW);
    $id = (string) $this->referrals->view($this->task, '101', true)['actual']['revision'];
    self::assertSame([false, true, false], [$this->referrals->view($this->task, '101', true)['verificar'], $this->referrals->view($this->task, '202', true)['verificar'], $this->referrals->view($this->task, '202', false)['verificar']]);
    $review = ['estado' => 'verificado', 'nota' => 'Llamé al portero', 'revision' => $id];
    $this->rejects('distinta de quien lo anotó', fn() => $this->referrals->review($this->task, $review, '101', self::NOW));
    $this->rejects('Otra persona cambió', fn() => $this->referrals->review($this->task, ['revision' => '0'] + $review, '202', self::NOW));
    self::assertCount(1, $this->referrals->pending());
    $this->referrals->review($this->task, $review, '202', self::NOW);
    self::assertSame(['verificado', []], [$this->referrals->view($this->task, '202', true)['actual']['estado'], $this->referrals->pending()]);

    $id = (string) $this->referrals->view($this->task, '202', true)['actual']['revision'];
    $this->referrals->save($this->task, self::input(['aliado' => '8', 'revision' => $id]), '202', self::NOW);
    $now = $this->referrals->view($this->task, '202', true);
    self::assertSame(['registrado', 8, false], [$now['actual']['estado'], $now['actual']['aliado'], $now['verificar']], 'Quien lo corrige tampoco se verifica solo.');
    $this->referrals->review($this->task, ['estado' => 'quitado', 'nota' => 'No fue él', 'revision' => (string) $now['actual']['revision']], '101', self::NOW);
    self::assertNull($this->referrals->view($this->task, '101', true)['actual']);
    $this->referrals->save($this->task, self::input(), '101', self::NOW);
    self::assertSame(5, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_task_referrals'), 'Nada se borra.');
  }

  public function testItIsInTrialAndTheServerAsksForThePermission(): void
  {
    self::assertSame('1', ModuleActivation::scope(new Settings($this->db), ModuleActivation::REFERRALS));
    self::assertContains(TaskReferrals::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/CommercialApiController.php');
    self::assertMatchesRegularExpression('/function referralTask\(.*?verify\(.*?authorize\(.*?enabled\(.*?authorizeTicketScope\(/s', $source);
  }
}
