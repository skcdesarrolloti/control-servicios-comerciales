<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Views\CommercialDashboardView;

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

  public function testDrawerSaysWhatFiltersLimitItAndOffersTheWholeTeam(): void
  {
    $render = new \ReflectionMethod(CommercialDashboardView::class, 'renderSideDrawer');
    $summary = ['porcentaje_cumplimiento' => 0, 'atrasados' => 40];
    $advisors = [['id' => '1223', 'name' => 'Ciro Castillo', 'initials' => 'CC', 'count' => 40]];
    $filters = ['tab' => 'abiertos', 'id_empleado' => '1223', 'sla_filter' => 'atrasado'];

    $html = (string) $render->invoke(null, $summary, $advisors, 'https://panel.test', $filters, true);
    self::assertStringContainsString('Consultor/a: Ciro Castillo', $html);
    self::assertStringContainsString('Ver todo el equipo', $html);

    $own = (string) $render->invoke(null, $summary, $advisors, 'https://panel.test', $filters, false);
    self::assertStringNotContainsString('Ver todo el equipo', $own, 'Quien solo ve lo suyo no puede quitar su filtro.');

    $all = (string) $render->invoke(null, $summary, $advisors, 'https://panel.test', ['tab' => 'abiertos', 'sla_filter' => 'atrasado'], true);
    self::assertStringNotContainsString('data-scm-drawer-filters', $all, '«¿A tiempo?» no limita el resumen, así que no cuenta como filtro.');
  }
}
