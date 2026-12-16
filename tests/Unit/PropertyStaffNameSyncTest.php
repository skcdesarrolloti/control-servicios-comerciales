<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\PropertyStaffNameSync;
use SCM\Core\Database;

/** bin/sync-property-staff-names.php: el nombre del consultor/a de cada inmueble al día con su id_funcionario. */
final class PropertyStaffNameSyncTest extends TestCase
{
  private Database $db;
  private string $dir;

  protected function setUp(): void
  {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios(_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles(_ID INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT, id_funcionario TEXT, funcionario TEXT, cct_modified TEXT)');
    $pdo->exec('CREATE TABLE wp_postmeta(meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
    $this->db = new Database($pdo);
    foreach ([['8', 'Gloria Correa Rivera', 'gloria@x.test', '300', 'Si'], ['4', 'Asesor retirado', 'retirado@x.test', '', 'No']] as [$id, $name, $mail, $phone, $active]) {
      $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => $id, 'nombre' => $name, 'correo' => $mail, 'celular' => $phone, 'activo' => $active]);
    }
    foreach ([['101', '8', 'Kelly Yepes Florian'], ['102', '8', 'Gloria Correa Rivera'], ['103', '4', 'Kelly Yepes Florian'], ['104', '99', 'Sin funcionario']] as [$code, $id, $name]) {
      $this->db->insert('wp_jet_cct_inmuebles', ['codigo' => $code, 'id_funcionario' => $id, 'funcionario' => $name, 'cct_modified' => '2026-01-01 00:00:00']);
    }
    // 101: nombre viejo en el CCT y en el post; 102: bien en el CCT, nombre largo en el post y sin celular en el post.
    foreach ([[101, 'empleado', 'Kelly Yepes Florian'], [101, 'email-empleado', 'kelly@x.test'], [101, 'celular-empleado', '311'], [102, 'empleado', 'Gloria Maria Correa Rivera'], [102, 'email-empleado', 'gloria@x.test'], [103, 'empleado', 'Kelly Yepes Florian']] as [$post, $key, $value]) {
      $this->db->insert('wp_postmeta', ['post_id' => $post, 'meta_key' => $key, 'meta_value' => $value]);
    }
    $this->dir = sys_get_temp_dir() . '/scm-staff-sync-' . bin2hex(random_bytes(4));
  }

  protected function tearDown(): void
  {
    foreach (glob($this->dir . '/*') ?: [] as $file) @unlink($file);
    @rmdir($this->dir);
  }

  public function testPlanApplyAndRevert(): void
  {
    $sync = new PropertyStaffNameSync($this->db);
    $plan = array_column($sync->plan(), null, 'codigo');
    self::assertSame(['101', '102'], array_map('strval', array_keys($plan)), 'Ni el de un funcionario inactivo ni el de uno que no existe.');
    self::assertSame(['103' => '4'], $sync->inactive);
    self::assertSame(['funcionario' => ['Kelly Yepes Florian', 'Gloria Correa Rivera']], $plan['101']['cct']);
    self::assertSame(['empleado', 'email-empleado', 'celular-empleado'], array_keys($plan['101']['meta']));
    self::assertSame([], $plan['102']['cct']);
    self::assertSame(['empleado' => ['Gloria Maria Correa Rivera', 'Gloria Correa Rivera']], $plan['102']['meta'], 'No crea la meta del celular que el post no tenía.');

    $result = $sync->apply($this->dir);
    self::assertSame(2, $result['inmuebles']);
    self::assertFileExists($result['respaldo']);
    self::assertSame('Gloria Correa Rivera', $this->db->getVar("SELECT funcionario FROM wp_jet_cct_inmuebles WHERE codigo = '101'"));
    self::assertSame('2026-01-01 00:00:00', $this->db->getVar("SELECT cct_modified FROM wp_jet_cct_inmuebles WHERE codigo = '101'"), 'Corregir el nombre no es una modificación del inmueble.');
    self::assertSame('300', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id = 101 AND meta_key = 'celular-empleado'"));
    self::assertSame('Kelly Yepes Florian', $this->db->getVar("SELECT funcionario FROM wp_jet_cct_inmuebles WHERE codigo = '103'"));
    self::assertSame([], $sync->plan());

    self::assertSame(2, $sync->revert($result['respaldo']));
    self::assertSame('Kelly Yepes Florian', $this->db->getVar("SELECT funcionario FROM wp_jet_cct_inmuebles WHERE codigo = '101'"));
    self::assertSame('Gloria Maria Correa Rivera', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id = 102 AND meta_key = 'empleado'"));
  }
}
