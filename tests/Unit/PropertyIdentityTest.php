<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Commercial\CommercialPropertyHistory;
use SCM\Commercial\CommercialPropertyTransfer;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Core\Database;
use SCM\Support\PropertyIdentity;

/** El código de un inmueble puede ser el número interno de otro: nunca se cruzan (SKC 3.1.8, caso 12237 y 74273). */
final class PropertyIdentityTest extends TestCase
{
  private Database $db;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'fixture');
    $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
    $pdo->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
    $pdo->exec('CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT)');
    foreach ([
      'wp_jet_cct_inmuebles' => '_ID INTEGER PRIMARY KEY, codigo TEXT, estado TEXT, id_funcionario TEXT, funcionario TEXT, id_propietario TEXT, propietario TEXT, direccion TEXT, barrio TEXT, ciudad TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, destinacion TEXT, foto_portada TEXT, galeria TEXT, cct_modified TEXT',
      'wp_postmeta' => 'meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT',
      'wp_jet_cct_funcionarios' => '_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, rol TEXT, id_cargo TEXT, correo TEXT, celular TEXT, activo TEXT',
      'wp_jet_cct_propietarios' => '_ID INTEGER PRIMARY KEY, nombre TEXT, nombre_juridico TEXT, celular TEXT, correo TEXT, documento TEXT',
      'wp_jet_cct_historial_del_inmueble' => '_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, fecha TEXT, id_inmueble TEXT, id_inmueble_data TEXT, id_empleado TEXT, funcionario TEXT, tipo_reporte TEXT, observacion TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT',
      'wp_jet_cct_contratos_arrendamiento' => '_ID INTEGER PRIMARY KEY, contrato TEXT, id_inmueble TEXT, id_inmueble_data TEXT, inmueble TEXT, arrendatario TEXT, estado TEXT, fecha TEXT',
      'wp_jet_rel_941' => '_ID INTEGER PRIMARY KEY AUTOINCREMENT, created TEXT, rel_id INTEGER, parent_rel INTEGER, parent_object_id TEXT, child_object_id TEXT',
      'wp_jet_cct_caract_internas' => 'valor TEXT, etiqueta TEXT',
      'wp_jet_cct_caract_externas' => 'valor TEXT, etiqueta TEXT',
      'wp_jet_cct_zonas_sociales' => 'valor TEXT, etiqueta TEXT',
      'wp_jet_cct_alrededores' => 'valor TEXT, etiqueta TEXT',
    ] as $table => $definition) {
      $pdo->exec("CREATE TABLE `{$table}` ({$definition})");
      $pdo->prepare('INSERT INTO information_schema.TABLES VALUES (?,?)')->execute(['fixture', $table]);
      foreach ($pdo->query("PRAGMA table_info(`{$table}`)")->fetchAll(\PDO::FETCH_ASSOC) as $column) $pdo->prepare('INSERT INTO information_schema.COLUMNS VALUES (?,?,?)')->execute(['fixture', $table, $column['name']]);
    }
    $this->db = new Database($pdo);
    // El local 74273 está en la fila 12237. El apartamento 12237 se guarda aquí en una fila posterior, para que el orden no ayude.
    foreach ([[12237, '74273', 'Zona Norte', 'Local', '900'], [20280, '12237', 'Crespo', 'Apartamento', '901'], [10936, '35188', 'Manga', 'Casa', '900'], [500, '', 'Bosque', 'Lote', '900']] as [$id, $code, $barrio, $type, $employee]) {
      $this->db->insert('wp_jet_cct_inmuebles', ['_ID' => $id, 'codigo' => $code, 'estado' => 'Publico', 'barrio' => $barrio, 'tipo_inmueble' => $type, 'id_funcionario' => $employee]);
    }
    foreach ([[612, '715', '12237', '20280', '10240'], [756, '827', '35188', '10936', '20280'], [800, '900', '35188', '20280', ''], [801, '901', '', '20280', ''], [802, '902', '', '', '12237']] as [$id, $number, $code, $internal, $old]) {
      $this->db->insert('wp_jet_cct_contratos_arrendamiento', ['_ID' => $id, 'contrato' => $number, 'id_inmueble' => $code, 'id_inmueble_data' => $internal, 'inmueble' => $old, 'estado' => 'Entregado', 'arrendatario' => 'Persona ' . $number, 'fecha' => (string) (1700000000 + $id)]);
    }
    foreach ([['901', 'Ana'], ['902', 'Luis']] as $i => [$id, $name]) $this->db->insert('wp_jet_cct_funcionarios', ['_ID' => $i + 1, 'id_empleado' => $id, 'nombre' => $name, 'id_cargo' => '9', 'activo' => 'Si']);
  }

  public function testTheCodeAlwaysWinsOverTheInternalNumber(): void
  {
    self::assertSame('Crespo', PropertyIdentity::find($this->db, '12237')['barrio']);
    self::assertSame('Zona Norte', PropertyIdentity::find($this->db, ' 74273 ')['barrio']);
    self::assertSame('35188', PropertyIdentity::find($this->db, '10936')['codigo'], 'Un número interno que no es código de nadie todavía sirve para consultar.');
    self::assertNull(PropertyIdentity::find($this->db, '10936', '*', true), 'Pero no para guardar: sería otro inmueble.');
    self::assertSame('Bosque', PropertyIdentity::find($this->db, '500', '*', true)['barrio'], 'Salvo la fila que no tiene código.');
    foreach (['', '0', 'abc', '99999'] as $nothing) self::assertNull(PropertyIdentity::find($this->db, $nothing));
  }

  public function testTheFileShowsThePropertyThatWasAsked(): void
  {
    $file = (new CommercialPropertiesRepository($this->db))->propertyDetail('12237', false);
    self::assertSame(['12237', 'Crespo', 'Apartamento'], [$file['codigo'], $file['barrio'], $file['tipo_inmueble']]);
  }

  public function testChangingTheStateAndTransferringNeverTouchTheOtherProperty(): void
  {
    self::assertTrue((new CommercialPropertiesRepository($this->db))->changeStatus('12237', 'En cierre', '', '901', 'Ana')['ok']);
    self::assertTrue((new CommercialPropertyTransfer($this->db, ['9']))->transfer('12237', '902', '1')['ok']);
    self::assertSame(['estado' => 'En cierre', 'id_funcionario' => '902'], $this->db->getRow('SELECT estado, id_funcionario FROM wp_jet_cct_inmuebles WHERE _ID = 20280'));
    self::assertSame(['estado' => 'Publico', 'id_funcionario' => '900'], $this->db->getRow('SELECT estado, id_funcionario FROM wp_jet_cct_inmuebles WHERE _ID = 12237'), 'El 74273 queda igual.');
    self::assertFalse((new CommercialPropertiesRepository($this->db))->changeStatus('10936', 'Vendido', '', '901', 'Ana')['ok']);
    self::assertSame('Publico', $this->db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE _ID = 10936'));
  }

  public function testTheHistoryOnlyHasItsOwnContractsAndSetsTheContradictionsApart(): void
  {
    $payload = (new CommercialPropertyHistory($this->db))->payload('12237');
    self::assertSame('Crespo', $payload['property']['barrio']);
    self::assertSame(['902', '901', '715'], array_column($payload['contracts'], 'number'), 'El 827 es del 35188: su campo inmueble trae un número viejo.');
    self::assertSame(3, $payload['counts']['contratos_arrendamiento']);
    $last = end($payload['sections']);
    self::assertSame(['por_confirmar', 1], [$last['key'], $last['count']], 'El 900 dice ser de los dos.');
    self::assertStringContainsString('35188', $last['items'][0]['reference']);
    self::assertNotContains('por_confirmar', array_column($payload['timeline'], 'source_key'));
    self::assertStringContainsString('Registros por confirmar', (new CommercialPropertyHistory($this->db))->render($payload));
    self::assertSame(['900', '827'], array_column((new CommercialPropertyHistory($this->db))->payload('35188')['contracts'], 'number'));
  }

  public function testTheTaskFindsItsPropertyWithoutTheOldNumbers(): void
  {
    $of = new \ReflectionMethod(CommercialTicketsRepository::class, 'propertyOfTask');
    $a = ['_ID' => '12237', 'codigo' => '74273'];
    $b = ['_ID' => '20280', 'codigo' => '12237'];
    $find = static fn(array $row): ?array => $of->invoke(null, $row, ['74273' => $a, '12237' => $b], ['12237' => $a, '20280' => $b]);
    self::assertSame($b, $find(['id_inmueble' => '12237']));
    self::assertSame($a, $find(['id_inmueble_data' => '12237']));
    self::assertSame($b, $find(['id_inmueble' => '20280']), 'Un número interno que no es código de nadie.');
    self::assertSame($b, $find(['inmueble' => '12237']));
    self::assertNull($find(['inmueble' => '20280']), 'inmueble trae números viejos: como interno no prueba nada.');
    self::assertNull($find(['id_inmueble' => '555', 'inmueble' => '12237']));
    self::assertNull($find([]));
  }

  public function testTheWindowDiscardsLateOrForeignAnswers(): void
  {
    $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/commercial-dashboard.js');
    self::assertStringContainsString('if (turn !== propertyDetailTurn) return;', $js);
    self::assertStringContainsString('String(res.pedido) !== String(propCode).trim()', $js);
  }

  public function testNoQueryMixesTheCodeWithTheInternalNumber(): void
  {
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
      if ($file->getExtension() !== 'php') continue;
      self::assertDoesNotMatchRegularExpression('/`codigo` = \?\s+OR\s+(?:\w+\.)?`_ID` = \?|`_ID` = \?\s+OR\s+(?:\w+\.)?`codigo` = \?/', (string) file_get_contents($file->getPathname()), $file->getFilename());
    }
  }
}
