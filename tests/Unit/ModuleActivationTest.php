<?php

declare(strict_types=1);

namespace SCM\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialSettingsService;
use SCM\Commercial\FollowUp\FollowUpPolicy;
use SCM\Commercial\FollowUp\FollowUpRunner;
use SCM\Commercial\FollowUp\FollowUpTrial;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Database;
use SCM\Core\Settings;

final class ModuleActivationTest extends TestCase
{
  // Lunes 21 de diciembre de 2026, 10:00 a. m.
  private const NOW = 1797865200;
  private Database $db;
  private Settings $settings;

  protected function setUp(): void
  {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT)');
    $this->db = new Database($pdo);
    foreach ([['1', 'Uno', 'Si'], ['202', 'Dos', 'Si'], ['303', 'Retirado', 'No']] as $index => [$id, $name, $active]) {
      $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => $index + 1, 'id_empleado' => $id, 'nombre' => $name, 'correo' => $id . '@example.test', 'celular' => '3000000' . $id, 'activo' => $active]);
    }
    $this->settings = new Settings($this->db);
  }

  /** @param array<string,array{0:string,1?:string}> $modules */
  private function save(array $modules, bool $confirm = false, int $now = self::NOW): string
  {
    return ModuleActivation::save($this->db, $this->settings, ['modulos' => array_map(static fn(array $value): array => ['modo' => $value[0], 'prueba' => $value[1] ?? ''], $modules), 'confirma_propietarios' => $confirm], '202', 7, $now);
  }

  public function testEverythingStartsInTrialWithTheFirstEmployee(): void
  {
    self::assertContains('activacion', CommercialSettingsService::SECTIONS);
    foreach (array_keys(ModuleActivation::MODULES) as $module) {
      self::assertSame(['modo' => 'prueba', 'prueba' => '1', 'cambio' => 0, 'por' => ''], ModuleActivation::state($this->settings, $module));
      self::assertSame('1', ModuleActivation::scope($this->settings, $module));
    }
  }

  public function testWhoIsIncludedInEachMode(): void
  {
    self::assertTrue(ModuleActivation::includes('202', ''));
    self::assertTrue(ModuleActivation::includes(' 1 ', '1'));
    self::assertFalse(ModuleActivation::includes('202', '1'));
    self::assertFalse(ModuleActivation::includes(ModuleActivation::OFF, ModuleActivation::OFF), 'Apagada no incluye a nadie.');
    self::assertNull(FollowUpTrial::supervisors($this->db, ''), 'Activa: los marcados en Notificaciones internas.');
    self::assertSame([], FollowUpTrial::supervisors($this->db, ModuleActivation::OFF));
    self::assertSame(['202'], array_column(FollowUpTrial::supervisors($this->db, '202') ?? [], 'id'));
  }

  public function testEachModuleChangesOnItsOwnAndSaysWhoChangedIt(): void
  {
    self::assertSame('Guardado. Controles de captación: activa para todos.', $this->save(['seguimiento' => ['prueba', '1'], 'captacion' => ['activa']]));
    self::assertSame(['1', '1', ''], array_map(fn(string $module): string => ModuleActivation::scope($this->settings, $module), ['seguimiento', 'propietarios', 'captacion']));
    $state = ModuleActivation::state($this->settings, 'captacion');
    self::assertSame([self::NOW, '202'], [$state['cambio'], $state['por']]);
    self::assertSame(0, ModuleActivation::state($this->settings, 'seguimiento')['cambio'], 'Lo que no cambió no se marca.');
    self::assertSame('No hubo cambios.', $this->save(['captacion' => ['activa', '202']], false, self::NOW + 60));
    $view = ModuleActivation::view($this->db, $this->settings, self::NOW);
    self::assertStringContainsString('por Dos', array_column($view['modulos'], 'cambio', 'clave')['captacion']);
    self::assertSame(['202', '1'], array_column($view['funcionarios'], 'id'), 'Solo los activos, por nombre.');
    self::assertSame('en prueba con el funcionario 1', ModuleActivation::describe($this->settings, 'propietarios'));
  }

  public function testWritingToOwnersAsksForConfirmation(): void
  {
    try {
      $this->save(['captacion' => ['activa'], 'propietarios' => ['activa']]);
      self::fail('Debió pedir la confirmación.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('se les escribe a los propietarios', $exception->getMessage());
    }
    self::assertSame('1', ModuleActivation::scope($this->settings, 'captacion'), 'Si algo está mal no se guarda nada.');
    $this->save(['propietarios' => ['activa']], true);
    self::assertSame('', ModuleActivation::scope($this->settings, 'propietarios'));
    self::assertSame('Guardado. Controles de captación: apagada.', $this->save(['propietarios' => ['activa'], 'captacion' => ['apagada']]), 'Ya activa no la vuelve a pedir.');
  }

  public function testTheTrialNeedsAnActiveEmployee(): void
  {
    foreach (['', '303', '999'] as $employee) {
      try {
        $this->save(['seguimiento' => ['prueba', $employee]]);
        self::fail('Aceptó a ' . $employee);
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString('Elige con qué funcionario', $exception->getMessage());
      }
    }
    $this->expectExceptionMessage('apagada, en prueba o activa');
    $this->save(['seguimiento' => ['otra']]);
  }

  public function testTurningItOnAgainStartsTheCountOver(): void
  {
    $this->settings->set(FollowUpPolicy::SETTING, ['desde' => 100, 'solo' => '1', 'version' => 4]);
    $this->settings->set('commercial_captation_review', ['desde' => 100, 'solo' => '1']);
    $this->save(['seguimiento' => ['activa'], 'captacion' => ['activa']]);
    self::assertSame(['desde' => self::NOW, 'solo' => '', 'version' => 4], $this->settings->get(FollowUpPolicy::SETTING), 'Los plazos y la versión no se pierden.');
    self::assertSame(self::NOW, FollowUpPolicy::start($this->settings, self::NOW + 300, '')->since());
    self::assertSame(0, $this->settings->get('commercial_captation_review')['desde'], 'La próxima corrida apunta lo que ya había sin avisar.');

    // Apagar y volver a encender igual que estaba: lo que pasó en medio tampoco sale de una vez.
    $this->save(['seguimiento' => ['apagada']], false, self::NOW + 1000);
    self::assertSame(self::NOW, FollowUpPolicy::from($this->settings)->since());
    $this->save(['seguimiento' => ['activa']], false, self::NOW + 90000);
    self::assertSame(self::NOW + 90000, FollowUpPolicy::from($this->settings)->since());
  }

  public function testTurnedOffTheAlertsDoNothing(): void
  {
    $this->save(['seguimiento' => ['apagada']]);
    // Sin tablas de tareas: si intentara revisar algo, fallaría.
    self::assertSame(['abierto' => true, 'tareas' => 0, 'avisos' => 0, 'cerradas' => 0], (new FollowUpRunner($this->db, $this->settings))->run(self::NOW), 'Lo demás del cron sigue corriendo.');
  }

  public function testTheTabIsInSettings(): void
  {
    $script = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/commercial-settings.js');
    self::assertStringContainsString('["activacion", "Activación"]', $script);
    self::assertStringContainsString('confirma_propietarios', $script);
  }
}
