<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\Signs\SignState;
use SCM\Core\Database;

/** La regla del aviso en fachada: una sola para Avisos en fachada y para las cifras por ruta. */
final class SignStateTest extends TestCase
{
  private const NOW = 1798120000;

  /** @return array<string,array{0:array<string,mixed>,1:string,2:int,3:int}> */
  public static function signs(): array
  {
    $ago = static fn(int $days): int => self::NOW - $days * 86400;
    return [
      'arriendo a 34 días' => [['presenta_aviso' => 'Si', 'tipo_negocio' => 'Arriendo', 'fecha_retoque' => $ago(34)], 'ok', 34, 45],
      'arriendo a 35 días ya sale por vencer' => [['presenta_aviso' => 'Si', 'tipo_negocio' => 'Arriendo', 'fecha_retoque' => $ago(35)], 'retoque_alerta', 35, 45],
      'el día del plazo ya está vencido' => [['presenta_aviso' => 'Si', 'tipo_negocio' => 'Arriendo', 'fecha_retoque' => $ago(45)], 'retoque_vencido', 45, 45],
      'en venta el plazo es otro' => [['presenta_aviso' => 'Si', 'tipo_negocio' => 'Venta', 'fecha_retoque' => $ago(45)], 'ok', 45, 60],
      'en arriendo o venta, el suyo' => [['presenta_aviso' => 'Si', 'tipo_negocio' => 'Arriendo/Venta', 'fecha_retoque' => $ago(65)], 'retoque_alerta', 65, 70],
      'sin retoque cuenta desde que se puso' => [['presenta_aviso' => 'Si', 'tipo_negocio' => 'Arriendo', 'fecha_retoque' => '', 'fecha_aviso' => date('Y-m-d H:i:s', $ago(50))], 'retoque_vencido', 50, 45],
      'sin colocar, a tiempo' => [['presenta_aviso' => null, 'tipo_negocio' => 'Arriendo', 'fecha_captacion' => $ago(5)], 'ok', 5, 5],
      'sin colocar, atrasado' => [['presenta_aviso' => 'No', 'tipo_negocio' => 'Arriendo', 'fecha_captacion' => $ago(6)], 'instalacion_atrasada', 6, 5],
      'sin captación cuenta desde que se creó' => [['tipo_negocio' => 'Venta', 'fecha_captacion' => '0000-00-00', 'cct_created' => date('Y-m-d H:i:s', $ago(9))], 'instalacion_atrasada', 9, 5],
    ];
  }

  /** @param array<string,mixed> $row */
  #[DataProvider('signs')]
  public function testEverySignHasItsState(array $row, string $status, int $days, int $max): void
  {
    $state = SignState::evaluate($row, SignState::LIMITS, self::NOW);
    self::assertSame([$status, $days, $max, false], [$state['status'], $state['days'], $state['max'], $state['sin_fecha']]);
  }

  public function testASignWithoutDateSaysSo(): void
  {
    $state = SignState::evaluate(['presenta_aviso' => 'Si', 'tipo_negocio' => 'Arriendo'], SignState::LIMITS, self::NOW);
    self::assertSame(['ok', true, true], [$state['status'], $state['colocado'], $state['sin_fecha']], 'Sigue al día en el control, pero se sabe que no hay fecha.');
  }

  public function testTheLimitsComeFromTheSharedConfiguration(): void
  {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_confi_sistema (funcion, valor) VALUES ('dia-retoque-arriendo', '30'), ('dia-retoque-arriendo', '40'), ('dia-retoque-venta', 'x'), ('otra', '1')");
    self::assertSame(['dias-atraso-aviso-nuevo' => 5, 'dia-retoque-arriendo' => 40, 'dia-retoque-venta' => 60, 'dia-retoque-arriendo-venta' => 70], SignState::limits(new Database($pdo)));
  }
}
