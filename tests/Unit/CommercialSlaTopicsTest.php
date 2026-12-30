<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialSlaService;
use Tests\Fixtures\CommercialSignDatabase;

require_once dirname(__DIR__) . '/Fixtures/CommercialSignDatabase.php';

/** Cada tema usa su propio plazo, aunque su nombre contenga el de otro. */
final class CommercialSlaTopicsTest extends TestCase
{
  public function testEachTopicUsesItsOwnRule(): void
  {
    $db = CommercialSignDatabase::create();
    $rule = static fn(int $days): array => ['warning_from' => $days, 'overdue_after' => $days];
    $db->insert('wp_jet_cct_confi_sistema', ['funcion' => CommercialSlaService::CONFIG_KEY, 'valor' => json_encode(['topics' => ['Captacion' => $rule(5), 'Recaptacion' => $rule(9), 'Arriendo' => $rule(4), 'Arriendo o venta' => $rule(3), 'Venta' => $rule(2), 'Reparaciones locativas' => $rule(7)]])]);
    $sla = new CommercialSlaService($db);
    $days = static fn(string $topic): int => $sla->ruleFor($topic)['overdue_after'];
    self::assertSame([5, 9, 4, 3, 3, 2], array_map($days, ['Captación', 'Recaptación', 'Arriendo', 'Arriendo o venta', 'Arriendo y venta', 'Venta']));
    self::assertSame(9, $days('Recaptación de un inmueble'), 'El tema más largo que contenga.');
    self::assertSame(7, $days('Reparaciones'));
    self::assertSame(5, $days('Otro tema'), 'Sin plazo propio, el de siempre.');
  }
}
