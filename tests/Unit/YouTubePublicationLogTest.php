<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Promotion\Social\Sync\YouTubePublicationLog;
use SCM\Core\Database;

/** Reportes › Videos en YouTube: registro de cada video publicado desde el panel, por día y por funcionario. */
final class YouTubePublicationLogTest extends TestCase
{
  private function db(): Database
  {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (id_empleado TEXT, nombre TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_funcionarios VALUES ('11', 'Ana Pérez'), ('22', 'Luis Gómez')");
    return new Database($pdo);
  }

  public function testCountsVideosPerDayAndPerEmployeeWithoutDuplicates(): void
  {
    $log = new YouTubePublicationLog($this->db());
    $log->record('aaa', 'https://youtube.com/shorts/aaa', 152945, 'CASA EN VENTA', '11', 'estudio', '2026-12-10 09:00:00');
    $log->record('aaa', 'https://youtube.com/shorts/aaa', 152945, 'CASA EN VENTA', '11', 'estudio', '2026-12-10 09:05:00');
    $log->record('bbb', 'https://youtube.com/shorts/bbb', 99293, 'APARTAMENTO', '22', 'subido', '2026-12-10 15:30:00');
    $log->record('ccc', 'https://youtube.com/shorts/ccc', 95274, 'APARTAMENTO', '11', 'raro', '2026-12-11 08:00:00');
    $log->record('ddd', 'https://youtube.com/shorts/ddd', 1, 'OTRO MES', '22', 'estudio', '2026-11-30 23:59:00');

    $report = $log->report('2026-12-01', '2026-12-11');
    self::assertSame(3, $report['total'], 'Un reintento del mismo video no cuenta dos veces; noviembre queda fuera.');
    self::assertSame(2, $report['days']);
    self::assertSame(2, $report['people']);
    self::assertSame('2026-12-11', $report['by_day'][0]['fecha'], 'Del día más reciente al más antiguo.');
    self::assertSame(['fecha' => '2026-12-10', 'total' => 2, 'por' => [['id' => '11', 'nombre' => 'Ana Pérez', 'total' => 1], ['id' => '22', 'nombre' => 'Luis Gómez', 'total' => 1]]], $report['by_day'][1]);
    self::assertSame([['id' => '11', 'nombre' => 'Ana Pérez', 'total' => 2], ['id' => '22', 'nombre' => 'Luis Gómez', 'total' => 1]], $report['by_employee']);
    self::assertSame('Video ya hecho', $report['items'][1]['origen']);
    self::assertSame('Creado en el estudio', $report['items'][0]['origen'], 'Un origen desconocido se guarda como del estudio.');
    self::assertSame([['id' => '11', 'nombre' => 'Ana Pérez'], ['id' => '22', 'nombre' => 'Luis Gómez']], $report['employees']);

    $ana = $log->report('2026-12-01', '2026-12-11', '11');
    self::assertSame(2, $ana['total']);
    self::assertSame(['aaa', 'ccc'], array_map(static fn(array $item): string => substr($item['url'], -3), array_reverse($ana['items'])));
  }

  public function testTheReportIsItsOwnOptInSubviewWithItsEndpoint(): void
  {
    self::assertSame('Videos en YouTube', CommercialAccessPolicy::SUBVIEWS['reportes_comerciales']['videos_youtube']);
    self::assertContains('videos_youtube', CommercialAccessPolicy::OPT_IN_SUBVIEWS['reportes_comerciales'], 'Se marca en Permisos: no lo reciben todos.');
    $root = dirname(__DIR__, 2);
    self::assertStringContainsString("'commercial_youtube_videos_report' => 'youtubeVideos'", (string) file_get_contents($root . '/src/Http/Api/CommercialActionRouter.php'));
    self::assertStringContainsString("\$this->require(\$input, 'videos_youtube');", (string) file_get_contents($root . '/src/Http/Controller/CommercialReportsApiController.php'));
    self::assertStringContainsString('"videos_youtube", "motivos_cierre"].indexOf(tab) >= 0) return "reportes_comerciales";', (string) file_get_contents($root . '/public/assets/js/commercial-dashboard.js'));
    self::assertStringContainsString('YouTubePublicationLog($this->db))->record(', (string) file_get_contents($root . '/src/Http/Controller/CommercialApiController.php'));
  }
}
