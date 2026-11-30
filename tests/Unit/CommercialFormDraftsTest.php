<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialFormDrafts;
use SCM\Core\Database;
use SCM\Http\Api\CommercialActionRouter;

/** Autoguardado de formularios en la base: por formulario, registro y funcionario. */
final class CommercialFormDraftsTest extends TestCase
{
  private Database $db;
  private CommercialFormDrafts $drafts;

  protected function setUp(): void
  {
    $pdo = new \PDO('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $this->db = new Database($pdo, 'wp_');
    $this->drafts = new CommercialFormDrafts($this->db);
  }

  public function testSavesLoadsAndUpdatesOnlyTheOwnersDraft(): void
  {
    self::assertNull($this->drafts->load('inmueble', '100:nuevo', '101'));
    $this->drafts->save('inmueble', '100:nuevo', '101', ['values' => ['barrio' => 'Manga'], 'saved' => 1]);
    $this->drafts->save('inmueble', '100:nuevo', '101', ['values' => ['barrio' => 'Bocagrande'], 'saved' => 2]);
    self::assertSame(['values' => ['barrio' => 'Bocagrande'], 'saved' => 2], $this->drafts->load('inmueble', '100:nuevo', '101')['datos']);
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_form_drafts'), 'Una fila por formulario, registro y funcionario.');
    self::assertNull($this->drafts->load('inmueble', '100:nuevo', '202'), 'Otro funcionario no ve el borrador.');
    self::assertNull($this->drafts->load('mandato', '100:nuevo', '101'), 'Cada formulario tiene los suyos.');
    $this->drafts->delete('inmueble', '100:nuevo', '101');
    self::assertNull($this->drafts->load('inmueble', '100:nuevo', '101'));
  }

  public function testOldDraftsExpireAndArePurged(): void
  {
    $this->drafts->save('mandato', 'm7', '101', ['values' => []]);
    $this->db->update('wp_scm_form_drafts', ['updated_at' => date('Y-m-d H:i:s', time() - 31 * 86400)], ['clave' => 'm7']);
    self::assertNull($this->drafts->load('mandato', 'm7', '101'));
    self::assertSame(1, $this->drafts->purge());
  }

  public function testRejectsUnknownFormsKeysWithoutEmployeeAndHugeDrafts(): void
  {
    foreach ([['otro', 'x', '101'], ['inmueble', 'a b', '101'], ['inmueble', '', '101']] as [$form, $key, $employee]) {
      try { $this->drafts->save($form, $key, $employee, []); self::fail('Se aceptó un borrador inválido.'); } catch (\InvalidArgumentException $exception) {}
    }
    try { $this->drafts->save('inmueble', 'k', ' ', []); self::fail('Se guardó sin funcionario.'); } catch (\RuntimeException $exception) {}
    $this->expectException(\InvalidArgumentException::class);
    $this->drafts->save('inmueble', 'k', '101', ['texto' => str_repeat('a', CommercialFormDrafts::MAX_BYTES)]);
  }

  public function testEndpointsAreRegistered(): void
  {
    $router = new \ReflectionClass(CommercialActionRouter::class);
    $source = (string) file_get_contents((string) $router->getFileName());
    foreach (['commercial_form_draft_load' => 'formDraftLoad', 'commercial_form_draft_save' => 'formDraftSave', 'commercial_form_draft_delete' => 'formDraftDelete'] as $action => $method) {
      self::assertStringContainsString("'" . $action . "' => '" . $method . "'", $source);
    }
  }
}
