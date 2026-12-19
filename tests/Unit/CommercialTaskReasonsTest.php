<?php

declare(strict_types=1);

namespace SCM\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialSettingsService;
use SCM\Commercial\CommercialTaskReasons;
use SCM\Core\Database;
use SCM\Core\Settings;

/** Motivos de cierre, desistimiento, postergación y rechazo de estudio: listas configurables y validación. */
final class CommercialTaskReasonsTest extends TestCase
{
  private Settings $settings;

  protected function setUp(): void
  {
    $pdo = new \PDO('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT)');
    $this->settings = new Settings(new Database($pdo));
  }

  public function testDefaultsUntilSomethingIsSaved(): void
  {
    self::assertSame(CommercialTaskReasons::DEFAULTS, CommercialTaskReasons::read($this->settings));
    self::assertSame(['cierre', 'desistimiento', 'postergacion', 'rechazo_estudio'], array_keys(CommercialTaskReasons::LISTS));
    self::assertSame(array_keys(CommercialTaskReasons::LISTS), array_keys(CommercialTaskReasons::COLUMNS));
    foreach (CommercialTaskReasons::DEFAULTS as $list) {
      self::assertContains('Otro', $list);
    }
  }

  public function testDesistingUsesItsOwnListForRentAndSale(): void
  {
    foreach (['Encontró otro inmueble', 'Recibió una mejor oferta económica', 'Se cansó de esperar', 'Tuvo dificultades con los requisitos contractuales', 'Encontró problemas en el inmueble', 'Perdió interés por falta de seguimiento', 'Cambió su decisión por circunstancias personales'] as $reason) {
      self::assertSame($reason, CommercialTaskReasons::pick($this->settings, 'desistimiento', $reason));
    }
    self::assertSame('desistimiento', CommercialTaskReasons::closureList('Desistido'));
    foreach (['Finalizado', 'Rechazado', 'Duplicado', 'Vendido'] as $status) {
      self::assertSame('cierre', CommercialTaskReasons::closureList($status));
    }
    self::assertNotContains('El cliente desistió', CommercialTaskReasons::DEFAULTS['cierre'], 'El desistimiento se explica con su propia lista.');
    self::assertSame(['jet_cct_tickets', 'motivo_cierre'], CommercialTaskReasons::COLUMNS['desistimiento'], 'Es el motivo del cierre de la tarea.');
    self::assertSame(['motivo_cierre' => 'Inmueble vendido', 'fecha_cierre' => 1700000000], CommercialTaskReasons::closure('Inmueble vendido', 1700000000));
    try {
      CommercialTaskReasons::pick($this->settings, 'desistimiento', 'Negocio realizado');
      self::fail('Un motivo de cierre no sirve para desistir.');
    } catch (\InvalidArgumentException $exception) {
      self::assertSame('Elige el motivo del desistimiento.', $exception->getMessage());
    }
  }

  public function testPickOnlyAcceptsReasonsFromItsList(): void
  {
    self::assertSame('Ingresos insuficientes', CommercialTaskReasons::pick($this->settings, 'rechazo_estudio', ' Ingresos insuficientes '));
    foreach ([['cierre', '', 'Elige el motivo del cierre.'], ['postergacion', 'Inventado', 'Elige el motivo de la postergación.'], ['rechazo_estudio', ['x'], 'Elige el motivo del rechazo.'], ['cierre', 'Ingresos insuficientes', 'Elige el motivo del cierre.']] as [$list, $value, $message]) {
      try {
        CommercialTaskReasons::pick($this->settings, $list, $value);
        self::fail('Debe rechazar ' . json_encode($value) . ' en ' . $list);
      } catch (\InvalidArgumentException $exception) {
        self::assertSame($message, $exception->getMessage());
      }
    }
  }

  public function testSaveCleansAndValidates(): void
  {
    $saved = CommercialTaskReasons::save($this->settings, [
      'cierre' => ['  Negocio   realizado ', '<b>Otro</b>', 'otro', '', 5],
      'desistimiento' => ['Encontró otro inmueble'],
      'postergacion' => ['Vacaciones'],
      'rechazo_estudio' => ['Ingresos insuficientes'],
    ], 1);
    self::assertSame(['Negocio realizado', 'Otro', '5'], $saved['cierre'], 'Sin HTML, espacios de más ni repetidos.');
    self::assertSame($saved, CommercialTaskReasons::read($this->settings));
    self::assertSame('Vacaciones', CommercialTaskReasons::pick($this->settings, 'postergacion', 'Vacaciones'));

    try {
      CommercialTaskReasons::save($this->settings, ['cierre' => ['A'], 'desistimiento' => ['C'], 'postergacion' => [], 'rechazo_estudio' => ['B']], 1);
      self::fail('Cada lista necesita al menos un motivo.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('Motivos de postergación', $exception->getMessage());
    }
    try {
      CommercialTaskReasons::save($this->settings, ['cierre' => [str_repeat('a', 81)], 'desistimiento' => ['C'], 'postergacion' => ['A'], 'rechazo_estudio' => ['B']], 1);
      self::fail('Nombre demasiado largo.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('supera 80 caracteres', $exception->getMessage());
    }
    self::assertSame(['Vacaciones'], CommercialTaskReasons::read($this->settings)['postergacion'], 'Un error no guarda nada.');
  }

  public function testRegisteredInConfigurationAndWired(): void
  {
    self::assertContains('motivos', CommercialSettingsService::SECTIONS);
    $root = dirname(__DIR__, 2);
    $js = (string) file_get_contents($root . '/public/assets/js/commercial-settings.js');
    self::assertStringContainsString('["tiempos", "Tiempos de atención"], ["motivos", "Motivos"]', $js, 'Pestaña del grupo Actividades comerciales.');
    $controller = (string) file_get_contents($root . '/src/Http/Controller/CommercialApiController.php');
    self::assertStringContainsString("\$this->taskReason('postergacion', \$input['motivo_postergacion'] ?? '')", $controller);
    self::assertStringContainsString("\$this->taskReason(\$list, \$input['motivo_cierre'] ?? '')", $controller);
    self::assertStringContainsString('CommercialTaskReasons::closureList($status)', $controller);
    self::assertStringContainsString("setTaskReason(\$ticketPk, \$list, \$reason)", $controller);
    self::assertStringContainsString("setTaskReason(\$ticketPk, 'postergacion', \$reason)", $controller);
    // El historial lo ve el cliente: el motivo va en una nota interna, nunca en postponeTicket/closeTicket.
    self::assertStringContainsString("\$this->reasonNote(\$ticketPk, \$list === 'desistimiento' ? 'Motivo del desistimiento' : 'Motivo del cierre', \$reason)", $controller);
    self::assertStringContainsString("\$this->reasonNote(\$ticketPk, 'Motivo de la postergación', \$reason)", $controller);
    self::assertSame(0, preg_match('/(postponeTicket|closeTicket)\([^;]*withReason/s', $controller), 'El motivo no va al historial del cliente.');
    self::assertSame(1, preg_match("/jet_cct_notas_ticket'\)/", $controller));
    $script = (string) file_get_contents($root . '/bin/add-task-reason-fields.php');
    foreach (CommercialTaskReasons::COLUMNS as [, $column]) {
      self::assertStringContainsString("'" . $column . "'", $script);
    }
  }
}
