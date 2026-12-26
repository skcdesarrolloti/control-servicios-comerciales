<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Recovery\MarketingRecoveries;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialDashboardView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Fase 25: qué hizo Mercadeo para recuperar una tarea perdida o postergada. */
final class MarketingRecoveriesTest extends TestCase
{
  private const T = 1800000000;
  private Database $db;
  /** @var array<string,mixed> */
  private array $task = ['_ID' => 50, 'tema_ayuda' => 'Arriendo', 'estado_comercial' => 'Desistido'];

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    $this->db = CommercialCallsDatabase::create();
    foreach (['wp_scm_task_closures (id INTEGER PRIMARY KEY, id_tarea INT, accion TEXT, resultado TEXT, motivo TEXT, id_empleado TEXT, fecha INT)',
      'wp_jet_cct_notas_ticket (_ID INTEGER PRIMARY KEY, id_ticket TEXT, id_empleado TEXT, nombre TEXT, observacion TEXT, fecha TEXT, cct_created TEXT)',
      'wp_jet_cct_cotizacion_inmuebles (_ID INTEGER PRIMARY KEY, id_ticket TEXT, id_empleado TEXT, fecha TEXT, cct_created TEXT)'] as $table) {
      $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS ' . $table);
    }
  }

  /** @param array<string,mixed> $x */
  private function lose(array $x = []): void
  {
    $this->db->insert('wp_scm_task_closures', $x + ['id_tarea' => 50, 'accion' => 'cierre', 'resultado' => 'R05', 'motivo' => 'Se cansó de esperar', 'id_empleado' => '101', 'fecha' => self::T]);
  }

  private function note(string $who, int $at, string $text = 'Gestión registrada: Llamada · El cliente respondió. Quiere volver a mirar', int $task = 50): int
  {
    $this->db->insert('wp_jet_cct_notas_ticket', ['id_ticket' => (string) $task, 'id_empleado' => $who, 'observacion' => $text, 'fecha' => (string) $at]);
    return (int) $this->db->getVar('SELECT MAX(_ID) FROM wp_jet_cct_notas_ticket');
  }

  private function recoveries(): MarketingRecoveries { return new MarketingRecoveries($this->db); }

  /** @return list<array<string,mixed>> */
  private function saved(): array { return $this->db->getResults('SELECT * FROM wp_scm_marketing_recoveries ORDER BY id'); }

  /** @param array<string,mixed> $input @param array<string,mixed>|null $task */
  private function refuse(array $input, string $message, string $actor = '303', ?array $task = null): void
  {
    try {
      $this->recoveries()->save($task ?? $this->task, $input, $actor, self::T + 9000);
      self::fail('Debía rechazarlo: ' . $message);
    } catch (\InvalidArgumentException $error) {
      self::assertStringContainsString($message, $error->getMessage());
    }
  }

  public function testOnlyForTasksThatWereLostOrPostponed(): void
  {
    self::assertFalse($this->recoveries()->applies($this->task, '303'));
    $this->lose(['resultado' => 'R01']);
    $this->lose(['resultado' => 'A02']);
    self::assertFalse($this->recoveries()->applies($this->task, '303'), 'Arrendar con nosotros o seguir en otra tarea no es perder.');
    $this->lose(['accion' => 'postergacion', 'resultado' => '']);
    self::assertTrue($this->recoveries()->applies($this->task, '303'));
    self::assertFalse($this->recoveries()->applies(['tema_ayuda' => 'Captacion'] + $this->task, '303'));
    self::assertTrue($this->recoveries()->applies(['tema_ayuda' => 'Venta'] + $this->task, '303'));
  }

  public function testItIsSavedWithItsProofAndNeverTwice(): void
  {
    $this->lose();
    $this->note('303', self::T - 100);
    $this->note('404', self::T + 100);
    $this->note('303', self::T + 200, 'Intervención interna sin contacto');
    $this->note('303', self::T + 300, task: 51);
    $mine = $this->note('303', self::T + 3600);
    $view = $this->recoveries()->view($this->task, '303');
    self::assertSame(['n' . $mine], array_keys($view['soportes']), 'Solo lo suyo, en esta tarea, con el cliente y después de perderse.');
    self::assertStringContainsString('Se cansó de esperar', $view['perdida']);
    $this->refuse(['soporte' => ''], 'Registrar gestión');
    $this->refuse(['soporte' => 'n' . ($mine - 1)], 'Registrar gestión');
    $text = $this->recoveries()->save($this->task, ['soporte' => 'n' . $mine], '303', self::T + 9000);
    self::assertStringStartsWith('Intervención de Mercadeo registrada: llamada del ', $text);
    $row = $this->saved()[0];
    self::assertSame(['registro', 50, 1, 'llamada', 'nota', (string) $mine, '303', self::T + 3600, self::T + 9000], [$row['accion'], (int) $row['id_tarea'], (int) $row['id_cierre'], $row['gestion'], $row['evidencia_tipo'], $row['evidencia_id'], $row['id_empleado'], (int) $row['fecha'], (int) $row['creado_en']], 'La fecha es la de la gestión, no la de cuando se anotó.');
    $this->refuse(['soporte' => 'n' . $mine], 'Registrar gestión');
  }

  public function testTheTasksOwnerDoesNotRecoverIt(): void
  {
    $this->lose();
    $id = $this->note('101', self::T + 60);
    self::assertSame([], $this->recoveries()->view($this->task, '101')['soportes']);
    self::assertTrue($this->recoveries()->view($this->task, '101')['responsable']);
    $this->refuse(['soporte' => 'n' . $id], 'responsable', '101');
  }

  public function testMessagesAndQuotesAlsoCountButStatusLinesDoNot(): void
  {
    $this->lose();
    foreach (['Hola, tenemos un apartamento nuevo en Manga', 'Estado comercial actualizado de "Desistido" a "Contactado".', 'Responsable comercial actualizado de "Ana" a "Luis".'] as $text) {
      $this->db->insert('wp_jet_cct_historial_del_ticket', ['id_ticket' => '50', 'id_empleado' => '303', 'respuesta' => $text, 'fecha' => (string) (self::T + 500)]);
    }
    $this->db->insert('wp_jet_cct_cotizacion_inmuebles', ['id_ticket' => '50', 'id_empleado' => '303', 'fecha' => (string) (self::T + 600)]);
    self::assertSame(['c1', 'h1'], array_keys($this->recoveries()->view($this->task, '303')['soportes']));
    $this->recoveries()->save($this->task, ['soporte' => 'c1'], '303', self::T + 9000);
    self::assertSame(['propuesta', 'cotizacion'], [$this->saved()[0]['gestion'], $this->saved()[0]['evidencia_tipo']]);
  }

  public function testWhatWasDoneAfterItCameBackIsNotARecovery(): void
  {
    $this->lose();
    $before = $this->note('303', self::T + 100);
    $this->note('101', self::T + 200, 'Estado comercial actualizado de &quot;Desistido&quot; a &quot;Contactado&quot;.');
    $this->note('303', self::T + 300);
    $open = ['estado_comercial' => 'Contactado'] + $this->task;
    self::assertSame(['n' . $before], array_keys($this->recoveries()->view($open, '303')['soportes']));
    self::assertTrue($this->recoveries()->applies($open, '303'));
    self::assertFalse($this->recoveries()->applies($open, '404'), 'Ya está activa y esta persona no tiene nada por anotar.');
  }

  public function testRemovingKeepsTheRowAndAsksWhy(): void
  {
    $this->lose();
    $id = $this->note('303', self::T + 60);
    $this->recoveries()->save($this->task, ['soporte' => 'n' . $id], '303', self::T + 100);
    $this->refuse(['quitar' => '1', 'motivo' => ''], 'por qué');
    $this->refuse(['quitar' => '1', 'motivo' => 'Era de otro cliente'], 'no es tuya', '404');
    $this->recoveries()->save($this->task, ['quitar' => '1', 'motivo' => 'Era de otro cliente'], '303', self::T + 200);
    $this->refuse(['quitar' => '1', 'motivo' => 'Otra vez lo mismo'], 'ya se había quitado');
    self::assertSame([['registro', 0], ['anulacion', 1]], array_map(static fn(array $row): array => [$row['accion'], (int) $row['id_anula']], $this->saved()));
    $view = $this->recoveries()->view($this->task, '303');
    self::assertStringContainsString('Era de otro cliente', $view['registradas'][0]['quitada']);
    self::assertSame(['n' . $id], array_keys($view['soportes']), 'Quitada por error, se puede volver a anotar.');
  }

  public function testItIsBornInTrialAndActivatingLeavesTheDate(): void
  {
    $settings = new Settings($this->db);
    self::assertTrue(MarketingRecoveries::enabled($settings, '1'));
    self::assertFalse(MarketingRecoveries::enabled($settings, '303'));
    self::assertContains(MarketingRecoveries::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertContains(MarketingRecoveries::ACTION, array_merge(...array_values((new \ReflectionClassConstant(CommercialDashboardView::class, 'PERMISSION_ACTION_GROUPS'))->getValue())));
    ModuleActivation::save($this->db, $settings, ['modulos' => [ModuleActivation::RECOVERY => ['modo' => 'activa']]], '101', 101, self::T);
    self::assertTrue(MarketingRecoveries::enabled($settings, '303'));
    ModuleActivation::save($this->db, $settings, ['modulos' => [ModuleActivation::RECOVERY => ['modo' => 'activa']]], '101', 101, self::T + 5);
    ModuleActivation::save($this->db, $settings, ['modulos' => [ModuleActivation::RECOVERY => ['modo' => 'apagada']]], '101', 101, self::T + 10);
    self::assertSame([['alcance', 'activa', self::T], ['alcance', 'apagada', self::T + 10]], array_map(static fn(array $row): array => [$row['accion'], $row['alcance'], (int) $row['creado_en']], $this->saved()), 'Reportes lee de aquí desde cuándo el registro es de todos.');
  }
}
