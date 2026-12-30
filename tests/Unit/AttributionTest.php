<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\Attribution\CampaignCosts;
use SCM\Commercial\Attribution\CampaignEvents;
use SCM\Commercial\Attribution\CampaignResults;
use SCM\Commercial\Attribution\MarketingCampaigns;
use SCM\Commercial\Attribution\MarketingPieces;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Tools\UtmCatalog;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\Promotion\AttributionView;
use Tests\Fixtures\CommercialCallsDatabase;

/** Campañas, su gasto con soporte y los contactos que llegan por ellas. */
final class AttributionTest extends TestCase
{
  private const NOW = 1798100000;
  private Database $db;
  private Settings $settings;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    $this->db = CommercialCallsDatabase::create();
    $this->settings = new Settings($this->db);
  }

  /** @param array<string,mixed> $more */
  private function campaign(array $more = []): string
  {
    return (new MarketingCampaigns($this->db, $this->settings))->save($more + ['codigo' => 'ventamar27', 'nombre' => 'Ventas en Manga', 'desde' => '2027-01-01', 'hasta' => '', 'tipo' => 'pagada', 'linea' => 'venta',
      'medios' => ['finca_raiz'], 'audiencias' => ['comprador'], 'responsable' => '101', 'presupuesto' => '$600.000'], '303', self::NOW);
  }

  /** La hora de Bogotá, como la escribe el campo de fecha. */
  private function local(int $seconds): string
  {
    return (new \DateTimeImmutable('@' . (self::NOW + $seconds)))->setTimezone(new \DateTimeZone('America/Bogota'))->format('Y-m-d\TH:i');
  }

  /** @param callable():mixed $work */
  private function rejects(string $message, callable $work): void
  {
    try {
      $work();
    } catch (\InvalidArgumentException $error) {
      self::assertStringContainsString($message, $error->getMessage());
      return;
    }
    self::fail('Debía rechazar: ' . $message);
  }

  public function testACampaignKeepsItsIdItsCodeAndItsVersions(): void
  {
    $slugs = array_column((new \SCM\Commercial\Medios\MedioCatalog($this->db, $this->settings))->all(), 'slug');
    self::assertContains('finca_raiz', $slugs, implode(',', $slugs));
    $id = $this->campaign();
    self::assertSame('CMP-0001', $id);
    $this->rejects('ya es de «Ventas en Manga»', fn() => $this->campaign());
    $this->rejects('al menos un medio', fn() => $this->campaign(['codigo' => 'OTRA1', 'medios' => ['portal-inventado']]));
    $this->rejects('no se cambia', fn() => $this->campaign(['campana' => $id, 'codigo' => 'OTRO27']));
    $this->rejects('No cambiaste nada', fn() => $this->campaign(['campana' => $id]));
    $this->rejects('por qué la cambias', fn() => $this->campaign(['campana' => $id, 'presupuesto' => '800000']));
    $this->campaign(['campana' => $id, 'presupuesto' => '800000', 'nota' => 'Gerencia aprobó más']);
    $campaign = (new MarketingCampaigns($this->db, $this->settings))->all()[$id];
    self::assertSame([2, 800000, 'VENTAMAR27', ['finca_raiz']], [$campaign['version'], $campaign['presupuesto'], $campaign['codigo'], $campaign['medios']]);
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_mkt_campaigns'), 'La versión anterior no se borra.');
    self::assertSame(['label' => 'Ventas en Manga', 'value' => 'ventamar27'], UtmCatalog::withCampaigns($this->db, $this->settings)['campanas'][0], 'El Generador UTM la ofrece.');
  }

  public function testTheCostOfADocumentEntersOnceAndAlwaysAddsUp(): void
  {
    $id = $this->campaign();
    $costs = new CampaignCosts($this->db, $this->settings);
    $line = ['mes' => '2027-01', 'documento' => 'FE-1020', 'linea_doc' => '1', 'campana' => $id, 'medio' => 'finca_raiz', 'linea' => 'venta', 'tipo' => 'gasto', 'valor' => '900.000', 'dias_contratados' => '30', 'dias_usados' => '20'];
    $costs->save($line, '303', self::NOW);
    $this->rejects('ya está registrada', fn() => $costs->save(['documento' => 'fe-1020'] + $line, '303', self::NOW));
    $this->rejects('Sin soporte', fn() => $costs->save(['documento' => ''] + $line, '303', self::NOW));
    $this->rejects('más que los contratados', fn() => $costs->save(['linea_doc' => '2', 'dias_usados' => '31'] + $line, '303', self::NOW));
    $rows = "mes;documento;linea\n2027-01;FE-1020;1;Finca Raíz;VENTAMAR27;venta;gasto;900000;30;20;\n2027-02;FE-1100;1;Finca Raíz;;venta;gasto;400000;;;Sin campaña\n2027-02;NC-7;1;;VENTAMAR27;venta;ajuste;-100.000;;;";
    self::assertSame(['nuevas' => 2, 'repetidas' => 1], $costs->import($rows, '303', self::NOW));
    self::assertSame(['nuevas' => 0, 'repetidas' => 3], $costs->import($rows, '303', self::NOW), 'Volver a pegar no cambia los totales.');
    $this->rejects('Línea 2: No hay una campaña', fn() => $costs->import("2027-03;A;1;;;venta;gasto;5;;;\n2027-03;B;1;;NOEXISTE;venta;gasto;5;;;", '303', self::NOW));
    $this->rejects('otro valor', fn() => $costs->import('2027-02;FE-1100;1;;;venta;gasto;1;;;', '303', self::NOW));
    $totals = CampaignCosts::totals($costs->year(2027));
    self::assertSame(['gasto' => 1300000, 'ajustes' => -100000, 'asignado' => 500000, 'ocioso' => 300000, 'pendiente' => 400000, 'total' => 1200000], $totals);
    self::assertSame($totals['total'], $totals['asignado'] + $totals['ocioso'] + $totals['pendiente']);

    $pending = array_values(array_filter($costs->year(2027), static fn(array $row): bool => $row['documento'] === 'FE-1100'))[0];
    $this->rejects('por qué cambias', fn() => $costs->save(['id' => $pending['id'], 'campana' => $id] + $pending, '303', self::NOW));
    $costs->save(['id' => $pending['id'], 'campana' => $id, 'motivo' => 'Era de esta campaña'] + $pending, '303', self::NOW);
    self::assertSame([0, 1200000], [CampaignCosts::totals($costs->year(2027))['pendiente'], CampaignCosts::totals($costs->year(2027))['total']]);
    self::assertCount(4, $costs->year(2027, true), 'La línea anterior queda anulada, no borrada.');
  }

  public function testTheReferenceInTheCallIsRecognizedOnceAndAPortalNameIsNeverACampaign(): void
  {
    $id = $this->campaign();
    $campaigns = (new MarketingCampaigns($this->db, $this->settings))->all();
    self::assertSame([$id => 'referencia'], CampaignEvents::read('Hola, vi el inmueble. Ref. VENTAMAR27', $campaigns));
    self::assertSame([$id => 'enlace'], CampaignEvents::read('https://x.co/?utm_source=google&utm_campaign=ventamar27', $campaigns));
    foreach (['Lo vio en Finca Raíz', 'Ref. VENTAMAR270', 'utm_campaign=ventamar27-b', 'Las ventas en Manga'] as $text) self::assertSame([], CampaignEvents::read($text, $campaigns), $text);

    $created = date('Y-m-d H:i:s', self::NOW - 3600);
    $this->db->insert('wp_jet_cct_cct_llamadas', ['cct_status' => 'publish', 'fecha' => self::NOW - 86400, 'cct_created' => $created, 'cct_modified' => $created, 'descripcion' => 'Quiere comprar. Ref: ventamar27', 'observacion' => '', 'id_ticket' => '55']);
    $events = new CampaignEvents($this->db, $this->settings);
    self::assertSame([1, 0], [$events->detect(self::NOW), $events->detect(self::NOW + 3600)]);
    $row = $events->ofTask(55)[0];
    self::assertSame([$id, self::NOW - 86400, 'referencia'], [$row['campana'], (int) $row['ocurrido'], $row['fuente']], 'Vale cuándo llamó, no cuándo se escribió.');
  }

  public function testAPieceSaysTheExactPublicationAndItsReferenceNeverChanges(): void
  {
    $id = $this->campaign();
    $pieces = new MarketingPieces($this->db, $this->settings);
    $input = ['codigo' => 'ig114086r01', 'campana' => $id, 'red' => 'instagram', 'cuenta' => '@sucasa', 'formato' => 'imagen', 'publicada' => '2027-01-04', 'tipo' => 'organica', 'linea' => 'venta', 'inmueble' => '', 'responsable' => '101'];
    self::assertSame('IG114086R01', $pieces->save($input, '303', self::NOW));
    self::assertSame('FB114086R01', $pieces->save(['codigo' => 'FB114086R01', 'red' => 'facebook'] + $input, '303', self::NOW));
    $this->rejects('ya es de otra publicación', fn() => $pieces->save($input, '303', self::NOW));
    $this->rejects('ya es de una campaña', fn() => $pieces->save(['codigo' => 'VENTAMAR27'] + $input, '303', self::NOW));
    $this->rejects('letras y números', fn() => $pieces->save(['codigo' => 'SOLOLETRAS'] + $input, '303', self::NOW));
    $this->rejects('No hay un inmueble', fn() => $pieces->save(['codigo' => 'IG99R01', 'inmueble' => '999999'] + $input, '303', self::NOW));
    $this->rejects('No cambiaste nada', fn() => $pieces->save(['id' => '1'] + $input, '303', self::NOW));
    $this->rejects('no cambia de campaña', fn() => $pieces->save(['id' => '1', 'campana' => $this->campaign(['codigo' => 'OTRA27'])] + $input, '303', self::NOW));
    $pieces->save(['id' => '1', 'activa' => '0', 'nota' => 'Terminó'] + $input, '303', self::NOW);
    self::assertSame([false, 3], [$pieces->all()['IG114086R01']['activa'], (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_mkt_pieces')]);

    $all = $pieces->all();
    self::assertSame([$id => 'IG114086R01'], CampaignEvents::pieces('Hola. Ref. VENTAMAR27 · Pieza IG114086R01', $all));
    self::assertSame([$id => 'IG114086R01'], CampaignEvents::pieces('https://x.co/?utm_campaign=ventamar27&utm_content=ig114086r01', $all));
    self::assertSame([$id => ''], CampaignEvents::pieces('Pieza IG114086R01 y pieza FB114086R01', $all), 'Dos publicaciones: no se sabe cuál.');
    foreach (['Pieza IG114086R011', 'IG114086R01', 'utm_content=ig114086r01-b'] as $text) self::assertSame([], CampaignEvents::pieces($text, $all), $text);

    $created = date('Y-m-d H:i:s', self::NOW - 3600);
    $call = ['cct_status' => 'publish', 'fecha' => self::NOW - 86400, 'cct_created' => $created, 'cct_modified' => $created, 'observacion' => ''];
    $this->db->insert('wp_jet_cct_cct_llamadas', $call + ['descripcion' => 'Ref. VENTAMAR27', 'id_ticket' => '55']);
    $first = (int) $this->db->lastInsertId();
    $this->db->insert('wp_jet_cct_cct_llamadas', $call + ['descripcion' => 'Vio la pieza FB114086R01', 'id_ticket' => '56']);
    $events = new CampaignEvents($this->db, $this->settings);
    self::assertSame(2, $events->detect(self::NOW));
    self::assertSame(['', 'FB114086R01', 'pieza', $id], [$events->ofTask(55)[0]['pieza'], $events->ofTask(56)[0]['pieza'], $events->ofTask(56)[0]['fuente'], $events->ofTask(56)[0]['campana']]);
    $this->db->update('wp_jet_cct_cct_llamadas', ['descripcion' => 'Ref. VENTAMAR27 pieza IG114086R01'], ['_ID' => $first]);
    self::assertSame(0, $events->detect(self::NOW));
    $this->db->update('wp_jet_cct_cct_llamadas', ['descripcion' => 'Quiere comprar'], ['_ID' => $first]);
    $events->detect(self::NOW);
    self::assertSame('IG114086R01', $events->ofTask(55)[0]['pieza'], 'Editar la descripción no borra de dónde llegó.');
    $manual = ['campana' => $id, 'campana_fecha' => $this->local(-7200), 'soporte' => 'cliente', 'motivo' => 'Mandó la captura'];
    $this->rejects('no es de la campaña', fn() => $events->save(9, ['pieza' => 'NOEXISTE1'] + $manual, '101', self::NOW));
    self::assertStringContainsString('publicación FB114086R01', $events->save(9, ['pieza' => 'FB114086R01'] + $manual, '101', self::NOW));
    self::assertSame(['FB114086R01'], array_keys($events->view(9)['publicaciones']), 'La archivada no se ofrece.');
  }

  public function testTheTeamCanNoteItWithProofAndTakeItOffWithoutLosingIt(): void
  {
    $id = $this->campaign();
    $events = new CampaignEvents($this->db, $this->settings);
    $input = ['campana' => $id, 'campana_fecha' => $this->local(-7200), 'soporte' => 'cliente', 'motivo' => 'Dijo que vio el anuncio'];
    self::assertSame('', $events->save(9, ['campana' => ''], '101', self::NOW));
    $this->rejects('cómo lo sabemos', fn() => $events->save(9, ['soporte' => ''] + $input, '101', self::NOW));
    $this->rejects('cuándo nos contactó', fn() => $events->save(9, ['campana_fecha' => ''] + $input, '101', self::NOW));
    $this->rejects('cuándo nos contactó', fn() => $events->save(9, ['campana_fecha' => $this->local(7200)] + $input, '101', self::NOW));
    self::assertStringContainsString('Llegó por la campaña «Ventas en Manga (VENTAMAR27)»', $events->save(9, $input, '101', self::NOW));
    self::assertSame('', $events->save(9, $input, '101', self::NOW), 'El mismo contacto no se repite.');
    self::assertStringContainsString('Se quitó', $events->save(9, ['campana' => 'ninguna', 'motivo' => 'Se confundió'], '101', self::NOW));
    self::assertSame([], $events->ofTask(9));
    self::assertNotSame('', $events->save(9, $input, '101', self::NOW), 'Se puede volver a anotar.');
    self::assertSame(2, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_mkt_events'));
  }

  public function testItIsInTrialAndOnlyForWhoeverIsAllowed(): void
  {
    self::assertSame('1', ModuleActivation::scope($this->settings, ModuleActivation::CAMPAIGNS));
    self::assertContains('atribucion', CommercialAccessPolicy::OPT_IN_SUBVIEWS['promocion']);
    self::assertContains(AttributionView::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/PromotionApiController.php');
    self::assertMatchesRegularExpression('/function attribution\(.*?guard\(\$input, \'atribucion\'.*?canAct\(/s', $source);

    $this->campaign();
    (new CampaignCosts($this->db, $this->settings))->save(['mes' => '2027-01', 'documento' => '<b>FE-1</b>', 'linea' => 'venta', 'tipo' => 'gasto', 'valor' => '600000'], '303', self::NOW);
    $page = function (string $tab, bool $can): string {
      $policy = new CommercialAccessPolicy($this->settings, $this->db, ['13']);
      return AttributionView::render(['puede' => $can] + AttributionView::context(['pr_vista' => $tab, 'pr_anio' => '2027'], $policy, $this->db, $this->settings, '2027-01-20'), '/public');
    };
    self::assertStringContainsString('Ref. VENTAMAR27', $page('campanas', true));
    self::assertStringContainsString('data-atr-dialog="gasto"', $page('gasto', true));
    self::assertStringContainsString('data-atr-dialog="pieza"', $page('publicaciones', true));
    self::assertStringContainsString('Todavía no hay publicaciones', $page('publicaciones', false));
    self::assertStringContainsString('Por asignar', $page('gasto', false));
    self::assertStringNotContainsString('data-atr-open', $page('gasto', false) . $page('campanas', false));
    self::assertStringContainsString('data-atr-results', $page('resultados', false));
  }

  public function testTheResultsComeFromReportesAndMissingDataSaysWhy(): void
  {
    $asked = [];
    $results = new CampaignResults(function (array $params) use (&$asked): array {
      $asked = $params;
      return [200, ['success' => true, 'totales' => ['oportunidades' => 14, 'calificadas' => 12, 'cierres' => 2], 'gasto' => ['total' => 600000, 'pendiente' => 0], 'por_publico' => [['publico' => 'arrendatario', 'calificadas' => 0], ['publico' => 'propietario', 'calificadas' => 12]],
        'campanas' => [['nombre' => 'Ventas <i>', 'tipo' => 'pagada', 'oportunidades' => 14, 'calificadas' => 12, 'asistencias' => 3, 'cierres' => 2, 'gasto' => ['asignado' => 600000],
          'indicadores' => ['costo_por_calificada' => ['valor' => 50000], 'costo_por_cierre' => ['valor' => 300000], 'efectividad' => ['valor' => null, 'motivo' => 'Todavía no se cumplen los días']]]]]];
    });
    $html = AttributionView::results($results->load(['anio' => '2027', 'mes' => '3', 'linea' => 'venta', 'publico' => 'otro', 'campana' => 'CMP-0001']));
    self::assertSame(['route' => 'reportes/mercadeo/campanas', 'rol' => 'gerencia', 'year' => 2027, 'month_from' => 3, 'month_to' => 3, 'linea' => 'venta', 'campana' => 'CMP-0001'], $asked);
    foreach (['Arrendatarios: 0 · Propietarios: 12', '$50.000', '$300.000', 'Todavía no se cumplen los días', 'Ventas &lt;i&gt;'] as $text) self::assertStringContainsString($text, $html);
    $this->expectExceptionMessage('falta subir su backend');
    (new CampaignResults(static fn(array $params): array => [404, null]))->load(['anio' => '2027']);
  }
}
