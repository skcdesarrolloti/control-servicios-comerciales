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
  private Database $db;

  protected function setUp(): void
  {
    $pdo = new \PDO('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT)');
    $this->db = new Database($pdo);
    $this->settings = new Settings($this->db);
  }

  public function testDefaultsUntilSomethingIsSaved(): void
  {
    self::assertSame(CommercialTaskReasons::DEFAULTS, CommercialTaskReasons::read($this->settings));
    self::assertSame(['cierre', 'desistimiento', 'postergacion', 'rechazo_estudio', 'precaptacion', 'proposito', 'uso', 'factores'], array_keys(CommercialTaskReasons::LISTS));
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
    foreach (['El cliente desistió', 'El propietario desistió'] as $kept) {
      self::assertContains($kept, CommercialTaskReasons::DEFAULTS['cierre'], 'Las opciones que ya había siguen.');
      self::assertContains($kept, CommercialTaskReasons::DEFAULTS['desistimiento']);
    }

    // Al desistir se ofrecen también las del glosario «Razón de desistir» (sin la tabla, las de respaldo), antes de Otro
    // y sin «Cambio de inmueble», que solo tiene sentido en Desistir negocio.
    $options = CommercialTaskReasons::desistOptions($this->settings, $this->db);
    foreach (array_merge(['Encontró otro inmueble', 'El cliente desistió'], array_diff(CommercialTaskReasons::DESIST_GLOSSARY_FALLBACK, ['Cambio de inmueble'])) as $reason) {
      self::assertContains($reason, $options);
    }
    self::assertNotContains('Cambio de inmueble', $options);
    self::assertSame('Otro', end($options));
    self::assertSame('Falta de respuesta del cliente', CommercialTaskReasons::pickDesist($this->settings, $this->db, 'Falta de respuesta del cliente'));
    $this->db->pdo()->exec('CREATE TABLE wp_jet_post_types (id INTEGER, status TEXT, meta_fields TEXT)');
    $this->db->insert('wp_jet_post_types', ['id' => 1463, 'status' => 'glossary', 'meta_fields' => serialize([['value' => 'Arrendatario desistio', 'label' => 'x'], ['value' => 'Motivo nuevo de WordPress', 'label' => 'y']])]);
    self::assertSame(['Arrendatario desistio', 'Motivo nuevo de WordPress'], CommercialTaskReasons::desistGlossary($this->db), 'Lee el glosario de WordPress.');
    self::assertContains('Motivo nuevo de WordPress', CommercialTaskReasons::desistOptions($this->settings, $this->db));
    self::assertSame(['jet_cct_tickets', 'motivo_cierre'], CommercialTaskReasons::COLUMNS['desistimiento'], 'Es el motivo del cierre de la tarea.');
    self::assertSame(['motivo_cierre' => 'Inmueble vendido', 'fecha_cierre' => 1700000000], CommercialTaskReasons::closure('Inmueble vendido', 1700000000));
    try {
      CommercialTaskReasons::pick($this->settings, 'desistimiento', 'Negocio realizado');
      self::fail('Un motivo de cierre no sirve para desistir.');
    } catch (\InvalidArgumentException $exception) {
      self::assertSame('Elige el motivo del desistimiento.', $exception->getMessage());
    }
  }

  public function testOtherAsksForAShortWrittenReasonThatJoinsTheList(): void
  {
    self::assertSame('Ya no le interesa', CommercialTaskReasons::cleanWritten("  YA no   <b>le</b> interesa!!. "));
    self::assertSame('Se mudó de ciudad', CommercialTaskReasons::cleanWritten('se MUDÓ de ciudad'));
    self::assertSame('Negocio realizado', CommercialTaskReasons::resolveOther($this->settings, 'cierre', 'Negocio realizado', 'lo que sea', [], 1), 'Sin Otro, el elegido.');

    $desist = CommercialTaskReasons::desistOptions($this->settings, $this->db);
    $new = CommercialTaskReasons::resolveOther($this->settings, 'desistimiento', 'Otro', '  se MUDÓ   de ciudad ', $desist, 7);
    self::assertSame('Se mudó de ciudad', $new);
    $list = CommercialTaskReasons::read($this->settings)['desistimiento'];
    self::assertSame(['Se mudó de ciudad', 'Otro'], array_slice($list, -2), 'Queda en la lista, antes de Otro.');
    self::assertContains('Se mudó de ciudad', CommercialTaskReasons::desistOptions($this->settings, $this->db));

    // Igual a una que ya está (sin importar mayúsculas, tildes ni signos): se usa esa y no se duplica.
    self::assertSame('Se mudó de ciudad', CommercialTaskReasons::resolveOther($this->settings, 'desistimiento', 'Otro', 'se mudo de ciudad.', CommercialTaskReasons::desistOptions($this->settings, $this->db), 7));
    self::assertSame('Falta de respuesta del cliente', CommercialTaskReasons::resolveOther($this->settings, 'desistimiento', 'Otro', 'FALTA DE RESPUESTA DEL CLIENTE', CommercialTaskReasons::desistOptions($this->settings, $this->db), 7), 'También las del glosario.');
    self::assertSame('Encontró otro inmueble', CommercialTaskReasons::resolveOther($this->settings, 'desistimiento', 'Otro', 'encontro otro inmueble', CommercialTaskReasons::desistOptions($this->settings, $this->db), 7));
    self::assertCount(count($list), CommercialTaskReasons::read($this->settings)['desistimiento'], 'Nada duplicado.');

    // En cierre va a la lista de cierre.
    self::assertSame('Cliente viajó al exterior', CommercialTaskReasons::resolveOther($this->settings, 'cierre', 'Otro', 'cliente viajó al exterior', CommercialTaskReasons::options($this->settings, 'cierre'), 7));
    self::assertContains('Cliente viajó al exterior', CommercialTaskReasons::options($this->settings, 'cierre'));
    // Postergar, rechazo de estudio y cierre de precaptación, cada uno en su lista.
    foreach (['postergacion' => 'Esperando el crédito del banco', 'rechazo_estudio' => 'Codeudor con embargos', 'precaptacion' => 'Ya vendió el inmueble'] as $list => $written) {
      self::assertSame($written, CommercialTaskReasons::resolveOther($this->settings, $list, 'Otro', mb_strtoupper($written, 'UTF-8'), CommercialTaskReasons::options($this->settings, $list), 7));
      self::assertContains($written, CommercialTaskReasons::options($this->settings, $list));
    }
    self::assertNotContains('Sin contacto: 3 intentos agotados', \SCM\Precaptacion\Workflow::reasons(), 'Ese lo pone el sistema.');
    self::assertNotContains('Cliente viajó al exterior', CommercialTaskReasons::options($this->settings, 'desistimiento'));

    foreach (['', '   ', 'otro', 'uno dos tres cuatro cinco seis'] as $bad) {
      try {
        CommercialTaskReasons::resolveOther($this->settings, 'cierre', 'Otro', $bad, [], 7);
        self::fail('Debe pedir el motivo escrito: ' . $bad);
      } catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString('palabras', $exception->getMessage());
      }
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
      'precaptacion' => ['No interesado'],
      'proposito' => ['Para vivir', 'Otro'],
      'uso' => ['Habitar', 'Otro'],
      'factores' => ['Vista', 'Otro'],
    ], 1);
    self::assertSame(['Negocio realizado', 'Otro', '5'], $saved['cierre'], 'Sin HTML, espacios de más ni repetidos.');
    self::assertSame($saved, CommercialTaskReasons::read($this->settings));
    self::assertSame('Vacaciones', CommercialTaskReasons::pick($this->settings, 'postergacion', 'Vacaciones'));

    try {
      CommercialTaskReasons::save($this->settings, ['cierre' => ['A'], 'desistimiento' => ['C'], 'postergacion' => [], 'rechazo_estudio' => ['B'], 'precaptacion' => ['D'], 'proposito' => ['E'], 'uso' => ['F'], 'factores' => ['G']], 1);
      self::fail('Cada lista necesita al menos un motivo.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('Motivos de postergación', $exception->getMessage());
    }
    try {
      CommercialTaskReasons::save($this->settings, ['cierre' => [str_repeat('a', 81)], 'desistimiento' => ['C'], 'postergacion' => ['A'], 'rechazo_estudio' => ['B'], 'precaptacion' => ['D'], 'proposito' => ['E'], 'uso' => ['F'], 'factores' => ['G']], 1);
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
    self::assertStringContainsString('atencion: { title: "Seguimiento y calidad", tabs: [["tiempos", "Tiempos de atención"], ["seguimiento", "Alertas de seguimiento"], ["motivos", "Motivos y listas"]', $js, 'Pestaña del grupo Seguimiento y calidad.');
    $controller = (string) file_get_contents($root . '/src/Http/Controller/CommercialApiController.php');
    self::assertStringContainsString("\$this->taskReason('postergacion', \$input['motivo_postergacion'] ?? '')", $controller);
    self::assertStringContainsString("\$this->taskReason(\$list, \$input['motivo_cierre'] ?? '')", $controller);
    self::assertStringContainsString('CommercialTaskReasons::closureList($status)', $controller);
    self::assertStringContainsString("setTaskReason(\$ticketPk, \$list, \$reason, \$agency)", $controller);
    self::assertStringContainsString("setTaskReason(\$ticketPk, 'postergacion', \$reason, \$agency)", $controller);
    // El historial lo ve el cliente: el motivo va en una nota interna, nunca en postponeTicket/closeTicket.
    self::assertStringContainsString("\$this->reasonNote(\$ticketPk, \$list === 'desistimiento' ? 'Motivo del desistimiento' : 'Motivo del cierre', self::reasonWithAgency(\$reason, \$agency))", $controller);
    self::assertStringContainsString("\$this->reasonNote(\$ticketPk, 'Motivo de la postergación', self::reasonWithAgency(\$reason, \$agency)", $controller);
    self::assertSame(0, preg_match('/(postponeTicket|closeTicket)\([^;]*withReason/s', $controller), 'El motivo no va al historial del cliente.');
    self::assertSame(1, preg_match("/jet_cct_notas_ticket'\)/", $controller));
    // El propósito del cliente se crea con los campos de Registrar llamada.
    $script = (string) file_get_contents($root . '/bin/add-task-reason-fields.php') . (string) file_get_contents($root . '/bin/add-call-fields.php');
    // uso y factores son columnas de siempre del CCT: no hay que crearlas.
    foreach (array_filter(CommercialTaskReasons::COLUMNS, static fn(array $target): bool => str_starts_with($target[0], 'jet_cct_') && !in_array($target[1], ['uso', 'factores'], true)) as [, $column]) {
      self::assertStringContainsString("'" . $column . "'", $script);
    }
  }
}
