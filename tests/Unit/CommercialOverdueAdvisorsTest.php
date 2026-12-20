<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialTicketsRepository;

/** La auditoría de tareas atrasadas reparte por consultor/a las mismas tareas que cuenta el resumen del plazo. */
final class CommercialOverdueAdvisorsTest extends TestCase
{
  public function testGroupsOverdueTasksByEmployeeId(): void
  {
    $rows = [
      ['id_empleado' => '7', 'nombre_empleado' => 'Ana Pérez', 'scm_sla_is_overdue' => '1'],
      ['id_empleado' => '7', 'nombre_empleado' => 'Ana Pérez', 'scm_sla_is_overdue' => '1'],
      ['id_empleado' => '9', 'nombre_empleado' => 'Luis Gómez', 'scm_sla_is_overdue' => '1'],
      ['id_empleado' => '9', 'nombre_empleado' => 'Luis Gómez', 'scm_sla_is_overdue' => '0'],
      ['id_empleado' => '', 'nombre_empleado' => '', 'scm_sla_is_overdue' => '1'],
    ];

    $advisors = CommercialTicketsRepository::overdueAdvisors($rows);

    self::assertSame(['7', '9', ''], array_column($advisors, 'id'));
    self::assertSame([2, 1, 1], array_column($advisors, 'count'));
    self::assertSame('AP', $advisors[0]['initials']);
    self::assertSame('Sin asignar', $advisors[2]['name']);
    self::assertSame(4, array_sum(array_column($advisors, 'count')), 'Suma lo mismo que «atrasados» del resumen.');
  }

  public function testNoOverdueTasksGivesEmptyList(): void
  {
    self::assertSame([], CommercialTicketsRepository::overdueAdvisors([['id_empleado' => '7', 'scm_sla_is_overdue' => '0']]));
  }
}
