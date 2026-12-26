<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\Signs\SignPeriods;
use SCM\Core\Database;
use SCM\Views\CommercialSignPeriodsView;

/** Fase 23: cuánto tiempo estuvo puesto cada aviso, sin inventar fechas ni cambiar la historia al trasladar una ruta. */
final class SignPeriodsTest extends TestCase
{
  private const NOW = 1798120000;
  private Database $db;

  protected function setUp(): void
  {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $id = '_ID INTEGER PRIMARY KEY AUTOINCREMENT';
    foreach ([
      "wp_jet_cct_rutas ($id, ruta TEXT)", "wp_jet_cct_barrios ($id, barrio TEXT, ciudad TEXT, ruta_asignada TEXT, latitud TEXT, longitud TEXT)",
      "wp_jet_cct_inmuebles ($id, codigo TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, barrio TEXT, ciudad TEXT, ruta TEXT, estado TEXT, punto_referencia TEXT, desea_aviso TEXT, presenta_aviso TEXT, fecha_retoque TEXT, fecha_aviso TEXT, fecha_publicacion TEXT)",
      "wp_jet_cct_retoques ($id, id_inmueble TEXT, tipo_aviso TEXT, pego_aviso TEXT, fecha TEXT, ruta TEXT, barrio TEXT, categoria TEXT)", "wp_jet_cct_despublicaciones ($id, id_inmueble TEXT, fecha TEXT, estado TEXT)",
    ] as $table) $pdo->exec('CREATE TABLE ' . $table);
    $pdo->exec("INSERT INTO wp_jet_cct_rutas (ruta) VALUES ('4'), ('5')");
    $pdo->exec("INSERT INTO wp_jet_cct_barrios (barrio, ciudad, ruta_asignada) VALUES ('Manga','Cartagena','4')");
    $this->db = new Database($pdo);
  }

  private static function ago(int $days): int { return self::NOW - $days * 86400; }

  /** @param array<string,mixed> $values */
  private function property(string $code, array $values = []): void
  {
    $this->db->insert('wp_jet_cct_inmuebles', $values + ['codigo' => $code, 'tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Arriendo', 'barrio' => 'Manga', 'ciudad' => 'Cartagena', 'ruta' => '4', 'estado' => 'Publico', 'desea_aviso' => 'Si', 'presenta_aviso' => 'Si']);
  }

  private function sign(string $code, string $type, int $days, string $placed = 'Si', string $route = '4'): void
  {
    $this->db->insert('wp_jet_cct_retoques', ['id_inmueble' => $code, 'tipo_aviso' => $type, 'pego_aviso' => $placed, 'fecha' => (string) self::ago($days), 'ruta' => $route, 'barrio' => 'Manga', 'categoria' => 'Arriendo']);
  }

  private function out(string $code, int $days, string $state): void
  {
    $this->db->insert('wp_jet_cct_despublicaciones', ['id_inmueble' => $code, 'fecha' => (string) self::ago($days), 'estado' => $state]);
  }

  /** @return list<string> ciclo inicio desde>hasta fin; «?» si la fecha no se sabe */
  private function story(string $code, int $now = self::NOW): array
  {
    $day = static fn(array $row, string $key): string => (int) $row[$key] === 0 ? 'hoy' : (int) round((self::NOW - (int) $row[$key]) / 86400) . ((int) $row[$key . '_fiable'] === 1 ? '' : '?');
    return array_map(static fn(array $row): string => trim($row['ciclo'] . ' ' . $row['inicio'] . ' ' . $day($row, 'desde') . '>' . $day($row, 'hasta') . ' ' . $row['fin'] . ' R' . $row['ruta']), (new SignPeriods($this->db))->history($code, $now)['tramos']);
  }

  public function testTheHistoryComesFromWhatWasRegistered(): void
  {
    // Puesto hace 100 días, dos retoques: un solo tramo, el retoque no lo reinicia.
    $this->property('1'); $this->sign('1', 'Nuevo', 100); $this->sign('1', 'Retoque', 60); $this->sign('1', 'Retoque', 10);
    // Lo primero que hay es un retoque: ya estaba puesto y no se sabe desde cuándo.
    $this->property('2'); $this->sign('2', 'Retoque', 30);
    // El retoque dice que no se pegó, y después se instaló otro: dos ciclos.
    $this->property('3'); $this->sign('3', 'Nuevo', 90); $this->sign('3', 'Retoque', 50, 'No'); $this->sign('3', 'Nuevo', 20);
    // Se arrendó: retirado. Y otro que pasó por borrador y volvió con el mismo aviso: suspendido y reactivado.
    $this->property('4', ['estado' => 'Arrendado']); $this->sign('4', 'Nuevo', 80); $this->out('4', 40, 'Arrendado');
    $this->property('5', ['fecha_publicacion' => (string) self::ago(25)]); $this->sign('5', 'Nuevo', 80); $this->out('5', 40, 'En revisión');
    // Cambió de ruta entre dos retoques: dos tramos del mismo ciclo.
    $this->property('6', ['ruta' => '5']); $this->sign('6', 'Nuevo', 70); $this->sign('6', 'Retoque', 30, 'Si', '5');
    // Ya no tiene aviso y nadie anotó cuándo se quitó: hasta la última vez que se vio.
    $this->property('7', ['presenta_aviso' => 'No']); $this->sign('7', 'Nuevo', 60); $this->sign('7', 'Retoque', 20);
    // Nunca tuvo aviso.
    $this->property('8', ['presenta_aviso' => 'No']); $this->out('8', 5, 'Desistido');
    // Dice que lo tiene, sin registro ni fecha.
    $this->property('9');
    self::assertSame(['nuevos' => 8, 'abiertos' => 0, 'cerrados' => 0], (new SignPeriods($this->db))->sync(self::NOW));
    self::assertSame(['1 instalado 100>hoy  R4'], $this->story('1'));
    self::assertSame(['1 instalado 30?>hoy  R4'], $this->story('2'));
    self::assertSame(['1 instalado 90>50 retirado R4', '2 instalado 20>hoy  R4'], $this->story('3'));
    self::assertSame(['1 instalado 80>40 retirado R4'], $this->story('4'));
    self::assertSame(['1 instalado 80>40 suspendido R4', '1 reactivado 25>hoy  R4'], $this->story('5'));
    self::assertSame(['1 instalado 70>30 cambio R4', '1 cambio 30>hoy  R5'], $this->story('6'));
    self::assertSame(['1 instalado 60>20? retirado R4'], $this->story('7'));
    self::assertSame([], $this->story('8'));
    self::assertSame(['1 instalado 0?>hoy  R4'], $this->story('9'));
    $periods = new SignPeriods($this->db);
    self::assertSame([[40 + 25, true], [40, false]], array_map(static fn(string $code): array => [$periods->history($code, self::NOW)['dias'], $periods->history($code, self::NOW)['fiable']], ['5', '7']), 'Lo suspendido no cuenta.');
  }

  public function testItWritesDownWhatChangesAndNeverTouchesThePast(): void
  {
    $this->property('1'); $this->sign('1', 'Nuevo', 100);
    $periods = new SignPeriods($this->db);
    $periods->sync(self::NOW);
    self::assertSame(['nuevos' => 0, 'abiertos' => 0, 'cerrados' => 0], $periods->sync(self::NOW + 900), 'Volver a revisar no repite.');
    $day = self::NOW + 86400;
    $this->db->update('wp_jet_cct_inmuebles', ['ruta' => '5'], ['codigo' => '1']);
    self::assertSame(1, $periods->sync($day)['abiertos']);
    self::assertSame(['1 instalado 100>-1 cambio R4', '1 cambio -1>hoy  R5'], $this->story('1', $day));
    // Se saca de publicación y vuelve: mismo aviso, reactivado. Después se retira y se pone otro.
    $this->db->update('wp_jet_cct_inmuebles', ['estado' => 'En borrador'], ['codigo' => '1']);
    self::assertSame(1, $periods->sync($day + 86400)['cerrados']);
    $this->db->update('wp_jet_cct_inmuebles', ['estado' => 'Publico'], ['codigo' => '1']);
    $periods->sync($day + 2 * 86400);
    $this->sign('1', 'Retoque', -4, 'No');
    $this->db->update('wp_jet_cct_inmuebles', ['presenta_aviso' => 'No', 'desea_aviso' => 'No'], ['codigo' => '1']);
    $periods->sync($day + 4 * 86400);
    $this->sign('1', 'Nuevo', -6);
    $this->db->update('wp_jet_cct_inmuebles', ['presenta_aviso' => 'Si', 'desea_aviso' => 'Si'], ['codigo' => '1']);
    $periods->sync($day + 6 * 86400);
    self::assertSame(['1 instalado 100>-1 cambio R4', '1 cambio -1>-2? suspendido R5', '1 reactivado -3?>-4 retirado R5', '2 instalado -6>hoy  R5'], $this->story('1', $day + 6 * 86400));
    $rows = $periods->history('1', $day + 6 * 86400)['tramos'];
    for ($i = 1; $i < count($rows); $i++) self::assertGreaterThanOrEqual((int) $rows[$i - 1]['hasta'], (int) $rows[$i]['desde'], 'Los tramos no se cruzan.');
  }

  public function testItSaysIfTheSignWasUpThatDay(): void
  {
    $this->property('3'); $this->sign('3', 'Nuevo', 90); $this->sign('3', 'Retoque', 50, 'No'); $this->sign('3', 'Nuevo', 20);
    $this->property('2'); $this->sign('2', 'Retoque', 30);
    $periods = new SignPeriods($this->db);
    self::assertSame('sin_registro', $periods->at('3', self::NOW)['estado'], 'Sin historial todavía no se niega nada.');
    $periods->sync(self::NOW);
    self::assertSame(['puesto', 'quitado', 'puesto', 'quitado'], array_map(static fn(int $days): string => $periods->at('3', self::ago($days))['estado'], [70, 40, 5, 95]));
    self::assertSame(2, (int) $periods->at('3', self::ago(5))['tramo']['ciclo']);
    self::assertSame('sin_registro', $periods->at('2', self::ago(45))['estado'], 'Ya estaba puesto y no se sabe desde cuándo.');
    self::assertSame('sin_registro', $periods->at('999', self::NOW)['estado']);
    self::assertSame(['2', '3'], array_column($periods->standing(), 'codigo'));
    $this->property('6', ['ruta' => '5']); $this->sign('6', 'Nuevo', 70); $this->sign('6', 'Retoque', 30, 'Si', '5');
    $periods->sync(self::NOW);
    $found = $periods->at('6', self::ago(3));
    self::assertSame([5, self::ago(70)], [(int) $found['tramo']['ruta'], (int) ($found['inicio']['desde'] ?? 0)], 'Está puesto desde que se instaló, aunque después cambió de ruta.');
  }

  public function testThePopupDoesNotPretendToKnowTheDates(): void
  {
    $this->property('7', ['presenta_aviso' => 'No', 'barrio' => 'Manga <b>']); $this->sign('7', 'Retoque', 20);
    $periods = new SignPeriods($this->db);
    self::assertStringContainsString('todavía no se ha armado', CommercialSignPeriodsView::render($periods->history('7', self::NOW), self::NOW));
    $periods->sync(self::NOW);
    $html = CommercialSignPeriodsView::render($periods->history('7', self::NOW), self::NOW);
    foreach (['al menos: hay fechas que no se saben', 'Ya estaba el', 'se vio por última vez el', 'Retirado'] as $text) self::assertStringContainsString($text, $html);
    self::assertStringNotContainsString('<b>', $html);
    self::assertStringContainsString('No hay registro', CommercialSignPeriodsView::render($periods->history('8', self::NOW), self::NOW));
  }
}
