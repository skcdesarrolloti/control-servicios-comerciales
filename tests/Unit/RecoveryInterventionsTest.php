<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\FollowUp\RecoveryInterventions;
use SCM\Core\Database;
use Tests\Fixtures\CommercialCallsDatabase;

/** Recuperación comercial: lo que otra persona hace en una tarea vencida va a Reportes como intervención. */
final class RecoveryInterventionsTest extends TestCase
{
  private Database $db;
  private const T = 1790100000;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    $this->db = CommercialCallsDatabase::create();
    $pdo = $this->db->pdo();
    $pdo->exec(CommercialCallsDatabase::RECOVERY);
    $pdo->exec('CREATE TABLE wp_scm_followup_incidents (id INTEGER PRIMARY KEY, id_tarea INTEGER, regla TEXT, ciclo TEXT, id_empleado TEXT, nivel INTEGER, estado TEXT, inicio INTEGER, limite INTEGER, resuelta_en INTEGER DEFAULT 0)');
    $pdo->exec('CREATE TABLE wp_jet_cct_notas_ticket (_ID INTEGER PRIMARY KEY, id_ticket TEXT, fecha INTEGER, cct_created TEXT, id_empleado TEXT, observacion TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_seguimiento_ticket (_ID INTEGER PRIMARY KEY, id_ticket TEXT, fecha INTEGER, cct_created TEXT, id_coordinador TEXT, observacion TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_cotizacion_inmuebles (_ID INTEGER PRIMARY KEY, id_ticket TEXT, fecha INTEGER, cct_created TEXT, id_empleado TEXT)');
    foreach ([[1, 'Arriendo', '101'], [2, 'Arriendo o venta', '101'], [3, 'Venta', '202']] as [$id, $topic, $owner]) {
      $this->db->insert('wp_jet_cct_tickets', ['_ID' => $id, 'fecha' => self::T - 86400, 'tema_ayuda' => $topic, 'estado' => 'En proceso', 'estado_comercial' => 'Mostrando', 'id_empleado' => $owner]);
    }
    $incident = fn(int $id, int $task, string $owner, int $level, int $resolved = 0) => $this->db->insert('wp_scm_followup_incidents',
      ['id' => $id, 'id_tarea' => $task, 'regla' => 'seguimiento', 'ciclo' => 'c' . $id, 'id_empleado' => $owner, 'nivel' => $level, 'estado' => 'abierta', 'inicio' => self::T - 3600, 'limite' => self::T, 'resuelta_en' => $resolved]);
    $incident(1, 1, '101', 3);
    $incident(2, 2, '101', 3);
    $incident(3, 3, '202', 2, self::T + 500);
    $incident(4, 1, '101', 1);
    $history = fn(int $id, int $task, int $at, string $who, string $text, string $name = 'Alguien') => $this->db->insert('wp_jet_cct_historial_del_ticket', ['_ID' => $id, 'id_ticket' => (string) $task, 'fecha' => $at, 'id_empleado' => $who, 'nombre' => $name, 'respuesta' => $text]);
    $history(10, 1, self::T - 60, '303', 'Antes de vencer: no es recuperación');
    $history(11, 1, self::T + 20, '101', 'El mismo responsable: su trabajo normal');
    $history(12, 1, self::T + 30, 'cliente', 'El cliente escribió');
    $history(13, 1, self::T + 40, '303', 'Estado comercial actualizado de "Nuevo" a "Mostrando".');
    $history(14, 1, self::T + 100, '303', 'Hola, ¿sigue buscando apartamento?');
    $this->db->insert('wp_jet_cct_notas_ticket', ['_ID' => 20, 'id_ticket' => '1', 'fecha' => self::T + 50, 'id_empleado' => '404', 'observacion' => 'Gestión registrada: Llamada · No respondió.']);
    $this->db->insert('wp_jet_cct_notas_ticket', ['_ID' => 21, 'id_ticket' => '1', 'fecha' => self::T + 45, 'id_empleado' => '404', 'observacion' => 'Nota interna cualquiera']);
    $this->db->insert('wp_jet_cct_seguimiento_ticket', ['_ID' => 30, 'id_ticket' => '3', 'fecha' => self::T + 600, 'id_coordinador' => '303']);
    $this->db->insert('wp_jet_cct_cotizacion_inmuebles', ['_ID' => 40, 'id_ticket' => '3', 'fecha' => self::T + 200, 'id_empleado' => '303']);
    $this->db->insert('wp_jet_cct_historial_del_ticket', ['_ID' => 15, 'id_ticket' => '2', 'fecha' => self::T + 100, 'id_empleado' => '303', 'nombre' => 'Coordinación', 'respuesta' => 'Arriendo o venta no va a Reportes']);
  }

  /** @return array<string,array<string,mixed>> */
  private function saved(): array
  {
    $out = [];
    foreach ($this->db->getResults('SELECT * FROM wp_scm_recovery_interventions ORDER BY id_tarea') as $row) $out[(string) $row['id_tarea']] = $row;
    return $out;
  }

  public function testOnlyWhatSomeoneElseDidAfterTheDeadlineCounts(): void
  {
    $recovery = new RecoveryInterventions($this->db);
    self::assertSame(2, $recovery->collect(self::T + 1000, ''));
    self::assertSame(0, $recovery->collect(self::T + 2000, ''), 'Una sola vez por acción.');
    $saved = $this->saved();
    self::assertSame([1, 3], array_keys($saved), 'Arriendo o venta y las alertas por vencer no van.');
    self::assertSame(['nota', '20', 'llamada', '404'], [$saved['1']['evidencia_tipo'], (string) $saved['1']['evidencia_id'], $saved['1']['accion'], $saved['1']['actor']], 'La primera de otra persona: la llamada registrada.');
    self::assertSame(['cotizacion', 'propuesta'], [$saved['3']['evidencia_tipo'], $saved['3']['accion']], 'Lo que pasó después de resolverse no cuenta.');
    self::assertSame([
      'id_evento' => 'scm-nota-20', 'id_tarea' => 1, 'fecha' => (new \DateTimeImmutable('@' . (self::T + 50)))->setTimezone(new \DateTimeZone('America/Bogota'))->format('Y-m-d\TH:i:sP'),
      'actor' => ['tipo' => 'supervisor', 'id_empleado' => '404'], 'accion' => 'llamada', 'evidencia' => ['tipo' => 'nota', 'id' => '20'],
    ], RecoveryInterventions::payload($saved['1']));
    self::assertStringEndsWith('-05:00', RecoveryInterventions::payload($saved['1'])['fecha']);
  }

  public function testDuringTheTrialOnlyThatPersonsTasks(): void
  {
    self::assertSame(1, (new RecoveryInterventions($this->db))->collect(self::T + 1000, '101'));
    self::assertSame([1], array_keys($this->saved()));
  }

  public function testReportesAnswerDecidesWhatHappens(): void
  {
    $recovery = new RecoveryInterventions($this->db);
    $recovery->collect(self::T + 1000, '');
    $sent = [];
    $result = $recovery->send(function (array $body) use (&$sent): array {
      $sent[] = $body['id_evento'];
      return $body['id_tarea'] === 1 ? [201, ['registrada' => true, 'verificada' => true]] : [422, ['message' => 'La intervención no se registró.', 'errores' => ['id_tarea' => 'La búsqueda ya terminó en Vendido.']]];
    }, self::T + 2000);
    self::assertSame(['enviadas' => 1, 'rechazadas' => 1], $result);
    $saved = $this->saved();
    self::assertSame([RecoveryInterventions::SENT, 1], [$saved['1']['estado'], (int) $saved['1']['verificada']]);
    self::assertSame(RecoveryInterventions::REJECTED, $saved['3']['estado']);
    self::assertStringContainsString('Vendido', (string) $saved['3']['respuesta']);
    self::assertSame(['enviadas' => 0, 'rechazadas' => 0], $recovery->send(fn(): array => [201, []], self::T + 3000), 'Lo enviado no se repite.');

    $this->db->update('wp_scm_recovery_interventions', ['estado' => RecoveryInterventions::PENDING], ['id_tarea' => 3]);
    $recovery->send(fn(): array => [500, []], self::T + 4000);
    self::assertSame([RecoveryInterventions::PENDING, 1], [$this->saved()['3']['estado'], (int) $this->saved()['3']['intentos']], 'Si Reportes no responde, se reintenta.');
  }
}
