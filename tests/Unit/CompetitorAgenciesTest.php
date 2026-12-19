<?php

declare(strict_types=1);

namespace SCM\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Commercial\CompetitorAgencies;
use SCM\Core\Database;
use Tests\Fixtures\CommercialCallsDatabase;

/** Con qué inmobiliaria se hizo el negocio al perderlo con otra: motivos que la piden, catálogo sin repetidas y la tarea. */
final class CompetitorAgenciesTest extends TestCase
{
  private Database $db;

  protected function setUp(): void
  {
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    $this->db = CommercialCallsDatabase::create();
    $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS wp_jet_cct_inmobiliarias (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, inmobiliaria TEXT)');
    foreach (['Águila Inmobiliaria', 'Nueva Raíz', 'nueva raiz '] as $name) {
      $this->db->insert('wp_jet_cct_inmobiliarias', ['inmobiliaria' => $name]);
    }
  }

  public function testOnlyReasonsAboutAnotherAgencyAskForIt(): void
  {
    foreach (['Vendió con otra inmobiliaria', 'Arrendó con otro', 'ARRENDÓ POR OTRA AGENCIA', 'Cliente compró con otra inmobiliaria', 'Inmobiliaria de la competencia'] as $reason) {
      self::assertTrue(CompetitorAgencies::asked($reason), $reason);
    }
    foreach (['Encontró otro inmueble', 'Trasladada a otro consultor/a o área', 'El cliente ya encontró inmueble por su cuenta', 'Otro', '', 'Esperando documentos del cliente'] as $reason) {
      self::assertFalse(CompetitorAgencies::asked($reason), $reason);
    }
    // El navegador usa el mismo patrón sobre el texto sin tildes: debe valer como expresión de JavaScript.
    self::assertStringNotContainsString('/', CompetitorAgencies::PATTERN);
  }

  public function testCatalogWithoutRepeatsAndNewOnesAreAdded(): void
  {
    self::assertSame(['Águila Inmobiliaria', 'Nueva Raíz'], CompetitorAgencies::names($this->db), 'Sin repetir por tildes, mayúsculas ni espacios.');
    self::assertSame('Águila Inmobiliaria', CompetitorAgencies::resolve($this->db, '  aguila   INMOBILIARIA ', '101'), 'Se usa el nombre del catálogo.');
    self::assertSame('Nueva Raíz', CompetitorAgencies::resolve($this->db, ['nueva raiz', 'otra'], '101'), 'De una selección, la primera.');
    self::assertSame('', CompetitorAgencies::resolve($this->db, '', '101'), 'Es opcional.');
    self::assertSame('', CompetitorAgencies::resolve($this->db, [], '101'));
    self::assertSame(3, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmobiliarias'), 'Nada nuevo todavía.');

    self::assertSame('Casa Llave', CompetitorAgencies::resolve($this->db, ' Casa   <b>Llave</b> ', '101'));
    self::assertSame('101', $this->db->getVar("SELECT cct_author_id FROM wp_jet_cct_inmobiliarias WHERE inmobiliaria = 'Casa Llave'"), 'Con el id_empleado de quien la escribió.');
    self::assertSame('Casa Llave', CompetitorAgencies::resolve($this->db, 'casa llave', '101'));
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_jet_cct_inmobiliarias WHERE inmobiliaria = 'Casa Llave'"), 'No se repite.');

    $this->expectException(\InvalidArgumentException::class);
    CompetitorAgencies::resolve($this->db, str_repeat('a', CompetitorAgencies::MAX + 1), '101');
  }

  public function testTaskKeepsTheAgencyWithItsReason(): void
  {
    $this->db->insert('wp_jet_cct_tickets', ['_ID' => 900, 'asunto' => 'Vende su casa']);
    $this->mirrorSchema();
    // Sin las columnas no se rompe: el motivo queda en la nota interna.
    (new CommercialTicketsRepository($this->db))->setTaskReason(900, 'desistimiento', 'Vendió con otra inmobiliaria', 'Nueva Raíz');
    foreach (['motivo_cierre TEXT', 'fecha_cierre INTEGER', 'inmobiliaria_competencia TEXT', 'fecha_actualizacion TEXT', 'cct_modified TEXT'] as $column) {
      if (!in_array(strtok($column, ' '), array_column($this->db->getResults('PRAGMA main.table_info(wp_jet_cct_tickets)'), 'name'), true)) $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_tickets ADD COLUMN ' . $column);
    }
    $this->mirrorSchema();
    $tickets = new CommercialTicketsRepository($this->db);
    $tickets->setTaskReason(900, 'desistimiento', 'Vendió con otra inmobiliaria', 'Nueva Raíz');
    $row = $this->db->getRow('SELECT motivo_cierre, inmobiliaria_competencia FROM wp_jet_cct_tickets WHERE _ID = 900');
    self::assertSame(['motivo_cierre' => 'Vendió con otra inmobiliaria', 'inmobiliaria_competencia' => 'Nueva Raíz'], $row);
    $tickets->setTaskReason(900, 'cierre', 'Negocio realizado', '');
    self::assertSame('', $this->db->getVar('SELECT inmobiliaria_competencia FROM wp_jet_cct_tickets WHERE _ID = 900'), 'Otro motivo la borra.');
  }

  /** SchemaInspector consulta information_schema (MySQL): se simula con las tablas y columnas de la base SQLite. */
  private function mirrorSchema(): void
  {
    $pdo = $this->db->pdo();
    $pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'fixture');
    if (in_array('information_schema', array_column($pdo->query('PRAGMA database_list')->fetchAll(\PDO::FETCH_ASSOC), 'name'), true)) $pdo->exec('DETACH DATABASE information_schema');
    $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
    $pdo->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
    $pdo->exec('CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT)');
    foreach ($pdo->query("SELECT name FROM main.sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN) as $table) {
      $pdo->prepare('INSERT INTO information_schema.TABLES VALUES (?,?)')->execute(['fixture', $table]);
      foreach ($pdo->query('PRAGMA main.table_info(`' . $table . '`)')->fetchAll(\PDO::FETCH_ASSOC) as $column) {
        $pdo->prepare('INSERT INTO information_schema.COLUMNS VALUES (?,?,?)')->execute(['fixture', $table, $column['name']]);
      }
    }
  }

  public function testWiredInTheTaskAndUnpublishForms(): void
  {
    $root = dirname(__DIR__, 2);
    $controller = (string) file_get_contents($root . '/src/Http/Controller/CommercialApiController.php');
    self::assertSame(2, substr_count($controller, "\$agency = \$this->competitorAgency(\$reason, \$input['inmobiliaria'] ?? '');"), 'Cerrar (y desistir) y postergar.');
    self::assertStringContainsString("\$detail['agencies'] = \\SCM\\Commercial\\CompetitorAgencies::names(\$this->db);", $controller);
    $js = (string) file_get_contents($root . '/public/assets/js/commercial-dashboard.js');
    self::assertStringContainsString('function syncAgency(box)', $js);
    self::assertStringContainsString('name="inmobiliaria" multiple data-allow-create data-max="1"', $js, 'Despublicar.');
    self::assertStringContainsString('data-max', (string) file_get_contents($root . '/public/assets/js/scm-multiselect.js'));
    self::assertStringContainsString('CompetitorAgencies::COLUMN', (string) file_get_contents($root . '/bin/add-competitor-agency-fields.php'));
  }
}
