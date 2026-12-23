<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\MarketSamples\MarketSamples;
use SCM\Commercial\MarketSamples\MarketSampleSources;
use SCM\Commercial\MarketSamples\SampleRules;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\PriceReview\CommercialPriceReview;
use SCM\Commercial\PriceReview\PriceReviewRequired;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialPriceReviewView;
use SCM\Views\CommercialToolsView;
use SCM\Views\MarketSamplesView;

/** Muestras del valor por m² (2.4D): cuáles se comparan, por qué las demás no, y las de otras inmobiliarias. */
final class MarketSamplesTest extends TestCase
{
  private const NOW = 1798000000;
  private Database $db;
  private Settings $settings;
  private array $previous;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $_SESSION = ['scm_user_id' => 1, 'scm_employee_id' => '1', 'scm_user_cargo' => '11'];
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_barrios(_ID INTEGER PRIMARY KEY, barrio TEXT, ruta_asignada TEXT)');
    $pdo->exec("INSERT INTO wp_jet_cct_barrios(barrio, ruta_asignada) VALUES ('El Campestre','3'),('San Pedro','4'),('Torices','4'),('Boston','5'),('San Fernando','6')");
    $pdo->exec('CREATE TABLE wp_jet_cct_inmuebles(_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, codigo TEXT, barrio TEXT, tipo_inmueble TEXT, tipo_negocio TEXT, destinacion TEXT, estrato TEXT, estado TEXT, precio_venta TEXT, precio_arriendo TEXT, precio_admin TEXT, area_construida TEXT, area_privada TEXT, area_terreno TEXT, habitaciones TEXT, edad TEXT, parqueadero TEXT, deposito TEXT, vigilancia TEXT, pertenece_copropiedad TEXT, amoblado TEXT, id_funcionario TEXT, funcionario TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios(_ID INTEGER PRIMARY KEY AUTOINCREMENT, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT DEFAULT "Si")');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY AUTOINCREMENT, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, departamento TEXT)');
    $this->db = new Database($pdo);
    $this->settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '1', 'nombre' => 'Gina Gerente', 'correo' => 'gina@example.test', 'celular' => '3000000000']);
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previous;
  }

  /** @param array<string,string> $data */
  private function property(string $code, array $data): void
  {
    $this->db->insert('wp_jet_cct_inmuebles', $data + ['cct_status' => 'publish', 'codigo' => $code, 'estado' => 'Publico', 'id_funcionario' => '1', 'funcionario' => 'Gina Gerente']);
  }

  /** Deja el inmueble en revisión y devuelve su número. */
  private function review(int $code): int
  {
    $silent = static function (): void {};
    try {
      (new CommercialPriceReview($this->db, $this->settings, $silent, $silent))->guardPublish($code, ['id_empleado' => '1', 'nombre' => 'Gina Gerente']);
    } catch (PriceReviewRequired $exception) {
      return $exception->reviewId;
    }
    self::fail('El inmueble no quedó en revisión.');
  }

  /** @return array<string,mixed> Los datos guardados de la revisión. */
  private function check(int $id): array
  {
    return json_decode((string) $this->db->getVar('SELECT datos FROM wp_scm_property_price_reviews WHERE id = ?', [$id]), true);
  }

  /** @return array<string,array{0:int}> */
  public static function acceptance(): array
  {
    return ['153091 El Campestre' => [153091, 2], '153060 San Pedro' => [153060, 0], '153074 Boston' => [153074, 0], '153111 San Fernando' => [153111, 0]];
  }

  /** Los cuatro inmuebles del 2.4D con las muestras que describe: pasan 2, 0, 0 y 0. */
  #[DataProvider('acceptance')]
  public function testTheFourAcceptanceCases(int $code, int $expected): void
  {
    $rent = ['tipo_negocio' => 'Arriendo'];
    $sale = ['tipo_negocio' => 'Venta'];
    if ($code === 153091) {
      $flat = $rent + ['tipo_inmueble' => 'Apartamento', 'barrio' => 'El Campestre'];
      $this->property('153091', $flat + ['precio_arriendo' => '2000000', 'precio_admin' => '200000', 'area_privada' => '42', 'estado' => 'En borrador']);
      foreach ([['152770', '1080000', '42'], ['94817', '1080000', '42'], ['1001', '1200000', '60'], ['1002', '1200000', '60']] as [$sample, $price, $area]) $this->property($sample, $flat + ['precio_arriendo' => $price, 'area_privada' => $area]);
    } elseif ($code === 153060) {
      $flat = $sale + ['tipo_inmueble' => 'Apartamento'];
      $this->property('153060', $flat + ['barrio' => 'San Pedro', 'precio_venta' => '180000000', 'area_construida' => '65', 'estado' => 'En borrador']);
      foreach ([40, 52, 55, 60] as $index => $area) $this->property('200' . $index, $flat + ['barrio' => 'Torices', 'precio_venta' => (string) ($area * 4000000), 'area_construida' => (string) $area]);
    } elseif ($code === 153074) {
      $land = $sale + ['tipo_inmueble' => 'Lote', 'barrio' => 'Boston'];
      $this->property('153074', $land + ['precio_venta' => '2500000000', 'area_terreno' => '810', 'area_construida' => '146', 'estado' => 'En borrador']);
      foreach ([['84689', '1902'], ['3001', '91'], ['3002', '495'], ['3003', '1591']] as [$sample, $area]) $this->property($sample, $land + ['precio_venta' => (string) ((int) $area * 1500000), 'area_terreno' => $area]);
    } else {
      $shop = $rent + ['tipo_inmueble' => 'Local', 'barrio' => 'San Fernando'];
      $this->property('153111', $shop + ['precio_arriendo' => '9000000', 'area_construida' => '97', 'estado' => 'En borrador']);
      foreach ([['4001', '5500000', '38.15', ''], ['4002', '4938000', '73', ''], ['8681', '5471174', '76.71', '3328826']] as [$sample, $price, $area, $fee]) $this->property($sample, $shop + ['precio_arriendo' => $price, 'area_construida' => $area, 'precio_admin' => $fee]);
      // Con estos canones la variación queda dentro del ±15 %; se baja el máximo para que llegue a revisión.
      CommercialPriceReview::saveSettings($this->settings, ['variacion' => '1', 'muestras' => '3'], 1);
    }
    $check = $this->check($this->review($code));
    $mode = $check['modes'][0];
    $assessed = SampleRules::assess($check, $mode);
    self::assertSame($expected, $assessed['pass']);
    $text = implode(' ', array_column($assessed['notices'], 'text'));
    self::assertStringContainsString('Muestra insuficiente', $text);
    self::assertStringContainsString('no confirma el precio ni pide subirlo o bajarlo', $text);

    if ($code === 153060) self::assertStringContainsString('Referencia de otras zonas: 4 de 4', $text);
    if ($code === 153074) {
      self::assertStringContainsString('solo del suelo (810 m²)', $text);
      self::assertStringContainsString('146 m² construidos', $text);
      self::assertStringContainsString('uso permitido y capacidad edificable', $text);
    }
    if ($code === 153111) {
      $item = array_column($mode['items'], null, 'codigo')['8681'];
      $html = MarketSamplesView::rentCells($item);
      foreach (['$ 3.328.826', '$ 8.800.000', '$ 114.718/m²'] as $value) self::assertStringContainsString($value, $html);
      $own = MarketSamplesView::rent($check, $mode);
      self::assertStringContainsString('$ 92.784/m²', $own);
      self::assertStringContainsString('Sin dato', $own, 'Sin administración registrada no se supone que sea cero.');
    }
    if ($code === 153091) {
      self::assertStringContainsString('$ 2.200.000', MarketSamplesView::rent($check, $mode));
      self::assertStringContainsString('estrato sin dato', MarketSamplesView::details($mode['items'][0]));
    }
  }

  public function testTheRulesOnlyExplainAndDoNotChangeTheReview(): void
  {
    self::assertSame([], SampleRules::reasons('SAN FERNANDO', 80.0, 'San Fernando', 100.0), '80 % entra.');
    self::assertSame([], SampleRules::reasons('Campestre Área Urbana', 120.0, 'El Campestre', 100.0), '120 % entra y es el mismo barrio.');
    self::assertSame(['Área menor (79,1 % del inmueble)'], SampleRules::reasons('San Fernando', 76.71, 'San Fernando', 97.0));
    self::assertSame(['Otro barrio'], SampleRules::reasons('San Pedro Mártir', 65.0, 'San Pedro', 65.0));
    self::assertSame(['Sin barrio', 'Sin área'], SampleRules::reasons('Cartagena', 0.0, 'San Pedro', 65.0));
  }

  /** @param list<array<string,mixed>> $items */
  private static function metrocuadradoPage(array $items): string
  {
    $line = '2:' . json_encode([['props' => ['initialResults' => ['totalHits' => count($items), 'results' => $items]]]]) . "\n";
    // El sitio parte los datos en varios trozos.
    $chunks = str_split($line, 150);
    return '<html><body>' . implode('', array_map(static fn(string $chunk): string => '<script>self.__next_f.push(' . json_encode([1, $chunk], JSON_HEX_TAG) . ')</script>', $chunks)) . '</body></html>';
  }

  /** @return array<string,mixed> */
  private static function listing(string $id, float $price, float $area, string $barrio, ?float $fee = null, string $type = 'Local Comercial'): array
  {
    return ['title' => $type . ' en Arriendo', 'link' => '/inmueble/arriendo-local-' . $id . '/1-M' . $id, 'mtipoinmueble' => ['nombre' => $type], 'mtiponegocio' => 'arriendo', 'mvalorventa' => null, 'mvalorarriendo' => $price, 'marea' => $area,
      'mciudad' => ['nombre' => 'Cartagena de Indias'], 'mbarrio' => 'OTRO SECTOR', 'mnombrecomunbarrio' => $barrio, 'data' => ['mvaloradministracion' => $fee], 'comment' => ''];
  }

  public function testEachSourceIsReadWithWhatItPublishes(): void
  {
    $rows = MarketSampleSources::parse('metrocuadrado', self::metrocuadradoPage([self::listing('1', 5800000, 47, 'San Fernando', 1238126), self::listing('2', 0, 47, 'San Fernando'), self::listing('3', 900000, 30, 'CARTAGENA')]));
    self::assertCount(1, $rows, 'Sin precio o sin barrio no sirve; el sector catastral no reemplaza el barrio.');
    self::assertSame(['Local', 'Arriendo', 'San Fernando', 5800000.0, 47.0, 1238126.0], [$rows[0]['tipo'], $rows[0]['modo'], $rows[0]['barrio'], $rows[0]['precio'], $rows[0]['area'], $rows[0]['administracion']]);

    $rows = MarketSampleSources::parse('araujo', '<article data-property-card><a href="/inmuebles/local-en-arriendo-san-fernando-cartagena-c1/"><span>$8.500.000</span> / mes<h2>Local en Arriendo San Fernando</h2><span>76.71 m²</span></a></article>');
    self::assertSame([8500000.0, 76.71, 'San Fernando', null], [$rows[0]['precio'], $rows[0]['area'], $rows[0]['barrio'], $rows[0]['administracion']]);

    $card = static fn(string $city): string => '<div class="card-body"><span itemprop="price" content="2.300.000">$2.300.000</span><small>+ $150.000 Administración</small><a href="https://asesorarinmobiliaria.com/inmueble/x_1"><h2 itemprop="name"> Apartamento en Manga en Arriendo </h2></a><meta itemprop="addressLocality" content="' . $city . '"><meta itemprop="addressSubLocality" content="Manga"><p>Totalmente amoblado</p><span title="Área construida" itemprop="floorSize" content="40">40</span><span title="Alcobas" itemprop="floorSize" content="1">1</span></div>';
    $rows = MarketSampleSources::parse('asesorar', $card('Cartagena de Indias'));
    self::assertSame([2300000.0, 40.0, 150000.0, 'Si'], [$rows[0]['precio'], $rows[0]['area'], $rows[0]['administracion'], $rows[0]['amoblado']]);
    self::assertSame([], MarketSampleSources::parse('asesorar', $card('Bogotá')));

    $rows = MarketSampleSources::parse('acr', '<table class="x"><tr><td>área.t : ---</td><td>área.c : 101,14 m2</td></tr><tr><td>alcobas : 3</td><td>baños : 2</td></tr><tr><td title="Valor especificado en pesos colombianos">$890.600.000</td><td><a href="https://acrinmobiliaria.com/apartamento-en-venta-en-pie-de-la-popa-cartagena-colombia-26766.asp">VER</a></td></tr></table>');
    self::assertSame(['Apartamento', 'Pie De La Popa', 101.14, '3'], [$rows[0]['tipo'], $rows[0]['barrio'], $rows[0]['area'], $rows[0]['habitaciones']]);

    $simi = static fn(string $type): string => '<article class="simi-card"><div class="simi-icons"><span>90 m²</span><span>2 Alcobas</span></div><span class="simi-card-tipo">' . $type . '</span><h3 class="simi-card-titulo"><a href="/ventas/?simi_codigo=1-2">VENTA ' . mb_strtoupper($type) . ' 2 ALCOBAS EN MANGA</a></h3><div class="simi-card-precio">$700.000.000<small>COP</small></div></article>';
    self::assertEquals(['precio' => 700000000.0, 'area' => 90.0, 'barrio' => 'Manga'], array_intersect_key(MarketSampleSources::parse('inverfin', $simi('Apartamento'))[0], ['precio' => 1, 'area' => 1, 'barrio' => 1]));
    self::assertSame([], MarketSampleSources::parse('inverfin', $simi('Lote')), 'No publica el área del terreno.');

    $this->expectException(\RuntimeException::class);
    MarketSampleSources::parse('metrocuadrado', '<html></html>');
  }

  public function testPortalsThatForbidItAreNeverRead(): void
  {
    foreach (['Venta', 'Arriendo'] as $mode) {
      foreach (MarketSampleSources::pages('Apartamento', $mode, 'El Campestre') as $urls) {
        foreach ($urls as $url) {
          self::assertTrue(MarketSampleSources::allowed($url), $url);
          self::assertDoesNotMatchRegularExpression('/fincaraiz|ciencuadras|properati|mercadolibre/', $url);
        }
      }
    }
    self::assertFalse(MarketSampleSources::allowed('https://www.fincaraiz.com.co/venta'));
    self::assertFalse(MarketSampleSources::allowed('http://www.metrocuadrado.com/'));
    self::assertSame(['Fincaraíz', 'Ciencuadras', 'Properati', 'Mercado Libre'], array_column(MarketSampleSources::links('Local', 'Arriendo', 'San Fernando'), 'nombre'));
    self::assertSame([], MarketSampleSources::pages('Hotel', 'Venta', 'Manga'));
  }

  public function testSearchingStoresTheSamplesAndExplainsTheRest(): void
  {
    $shop = ['tipo_negocio' => 'Arriendo', 'tipo_inmueble' => 'Local', 'barrio' => 'San Fernando'];
    // Nuestro 8681 ya no es público, pero otro sitio lo sigue mostrando con la administración incluida.
    $this->property('8681', $shop + ['precio_arriendo' => '5471174', 'precio_admin' => '3328826', 'area_construida' => '76.71', 'estado' => 'Arrendado']);
    $calls = [];
    $status = 200;
    $page = self::metrocuadradoPage([self::listing('1', 8800000, 76, 'San Fernando'), self::listing('2', 7300000, 80, 'San Fernando', 3096582), self::listing('3', 10396582, 80, 'San Fernando'), self::listing('4', 5000000, 38, 'San Fernando'), self::listing('5', 7000000, 80, 'Ternera')]);
    $samples = new MarketSamples($this->db, function (array $urls) use (&$calls, &$status, $page): array {
      $calls[] = array_keys($urls);
      return array_map(static fn(string $url): array => str_contains($url, 'metrocuadrado') ? ['status' => 200, 'body' => $page] : ['status' => str_contains($url, 'araujo') ? $status : 404, 'body' => ''], $urls);
    });
    $context = ['area' => 76.0, 'm2' => 100000.0] + MarketSamples::openContext('Local', 'Arriendo', 'San Fernando');

    $status = 403;
    self::assertSame('5 avisos nuevos. No se pudo leer: Araújo & Segovia.', $samples->search($context, self::NOW));
    $data = $samples->panel($context, self::NOW);
    self::assertSame([7300000.0], array_column($data['pasan'], 'precio'), 'Solo una de verdad distinta y comparable; la de otro barrio no sale.');
    self::assertSame([['Área menor (50,0 % del inmueble)'], ['Es nuestro inmueble #8681'], ['Repetida: mismo barrio, área y precio que Metrocuadrado']], array_column($data['no_pasan'], 'motivos'));
    self::assertSame(['No permitió leer (403)', false], [$data['fuentes']['araujo']['error'], $data['fuentes']['araujo']['al_dia']]);

    // Lo que ya se leyó no se vuelve a pedir; lo que falló, sí.
    $status = 404;
    self::assertSame('No hay avisos nuevos.', $samples->search($context, self::NOW + 60));
    self::assertSame(['araujo#0'], $calls[1]);
    self::assertStringContainsString('últimos 7 días', $samples->search($context, self::NOW + 120));
    self::assertCount(2, $calls);

    // Quitada: queda la constancia y no vuelve al leer otra vez la fuente.
    $actor = ['id_empleado' => '1', 'nombre' => 'Gina Gerente'];
    $id = (int) $data['pasan'][0]['id'];
    self::assertSame('Muestra quitada.', $samples->remove($id, 'El área está mal.', $actor, self::NOW));
    $samples->search($context, self::NOW + 8 * 86400);
    $row = $this->db->getRow('SELECT * FROM wp_scm_market_samples WHERE id = ?', [$id]);
    self::assertSame(['quitada', 'El área está mal.', '1'], [$row['estado'], $row['nota'], $row['quitada_por']]);
    self::assertNotContains($id, array_map('intval', array_column($samples->panel($context, self::NOW)['pasan'], 'id')));
    // Un aviso que no se ve hace más de 60 días ya no se usa.
    $old = $samples->panel($context, self::NOW + 100 * 86400);
    self::assertSame([[], []], [$old['pasan'], $old['no_pasan']]);
  }

  public function testASampleIsAddedByHandWithItsLink(): void
  {
    $samples = new MarketSamples($this->db, static fn(): array => []);
    $context = ['area' => 65.0, 'amoblado' => false] + MarketSamples::openContext('Apartamento', 'Venta', 'San Pedro');
    $actor = ['id_empleado' => '1'];
    $input = ['enlace' => 'https://www.fincaraiz.com.co/apartamento/1', 'precio' => '200.000.000', 'area' => '66,5', 'barrio' => 'San Pedro'];
    self::assertSame('Muestra agregada.', $samples->add($context, $input, $actor, self::NOW));
    $row = $samples->panel($context, self::NOW)['pasan'][0];
    self::assertSame([200000000.0, 66.5, null, 'manual', '1', 'fincaraiz.com.co'], [$row['precio'], $row['area'], $row['administracion'], $row['origen'], $row['autor'], $row['fuente_nombre']]);
    $furnished = ['amoblado' => 'Si', 'enlace' => 'https://inmobiliaria.example.com/2', 'precio' => '210.000.000'] + $input;
    $samples->add($context, $furnished, $actor, self::NOW);
    self::assertSame([['Amoblado']], array_column($samples->panel($context, self::NOW)['no_pasan'], 'motivos'));

    foreach ([
      ['Ese aviso ya está guardado', []],
      ['Los datos de Ciencuadras no se guardan', ['enlace' => 'https://www.ciencuadras.com/inmueble/1']],
      ['Pega el enlace completo', ['enlace' => 'javascript:alert(1)']],
      ['Pega el enlace completo', ['enlace' => 'http://sitio.example.com/1']],
      ['Escribe el precio', ['enlace' => 'https://sitio.example.com/1', 'precio' => '']],
      ['Escribe el área', ['enlace' => 'https://sitio.example.com/1', 'area' => '0']],
      ['Escribe el barrio', ['enlace' => 'https://sitio.example.com/1', 'barrio' => 'Cartagena']],
    ] as [$message, $change]) {
      try { $samples->add($context, $change + $input, $actor, self::NOW); self::fail('Guardó: ' . $message); }
      catch (\InvalidArgumentException $exception) { self::assertStringContainsString($message, $exception->getMessage()); }
    }
  }

  public function testItIsInTrialAndOnlyWhoReviewsSeesIt(): void
  {
    self::assertSame([true, false, false], [MarketSamples::enabledFor($this->settings, '1'), MarketSamples::enabledFor($this->settings, '8'), MarketSamples::enabledFor($this->settings, '')]);
    $flat = ['tipo_negocio' => 'Arriendo', 'tipo_inmueble' => 'Apartamento', 'barrio' => 'El Campestre'];
    $this->property('500', $flat + ['precio_arriendo' => '2000000', 'area_privada' => '42', 'estado' => 'En borrador']);
    foreach (['501', '502', '503'] as $code) $this->property($code, $flat + ['precio_arriendo' => '1000000', 'area_privada' => '42']);
    $id = $this->review(500);
    $service = new CommercialPriceReview($this->db, $this->settings, static function (): void {}, static function (): void {});
    $policy = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    $html = CommercialPriceReviewView::render($service->listing([], null), [], $policy, 'http://x');
    foreach (['data-sample-notices', 'data-sample-pass', 'data-sample-rent', 'data-market-samples', 'data-origen="revision"'] as $marker) self::assertStringContainsString($marker, $html);
    self::assertStringContainsString('data-market-samples', CommercialToolsView::render('calculadora_mercado', null, 'http://x', CommercialToolsView::context('calculadora_mercado', $policy, $this->db, $this->settings)));

    // Un consultor/a no ve muestras, aunque sea la persona de la prueba.
    $_SESSION['scm_user_cargo'] = '9';
    $consultant = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    self::assertStringNotContainsString('data-sample-notices', CommercialPriceReviewView::render($service->listing([], null), [], $consultant, 'http://x'));

    // Otra persona de gerencia ve Precios atípicos como antes.
    $_SESSION = ['scm_user_id' => 2, 'scm_employee_id' => '8', 'scm_user_cargo' => '11'];
    $html = CommercialPriceReviewView::render($service->listing([], null), [], $policy, 'http://x');
    self::assertStringNotContainsString('data-market-samples', $html);
    self::assertStringNotContainsString('Comparación directa', $html);
    ModuleActivation::save($this->db, $this->settings, ['modulos' => [ModuleActivation::MARKET => ['modo' => ModuleActivation::OFF]]], '1', 1, self::NOW);
    self::assertFalse(MarketSamples::enabledFor($this->settings, '1'));

    $context = (new MarketSamples($this->db))->reviewContext($id, 'Arriendo');
    self::assertSame(['El Campestre', 42.0, '500', false], [$context['barrio'], $context['area'], $context['codigo'], $context['amoblado']]);
  }

  public function testThePanelEscapesWhatOtherSitesPublish(): void
  {
    $samples = new MarketSamples($this->db, static fn(): array => []);
    $context = MarketSamples::openContext('Local', 'Arriendo', 'San Fernando');
    $samples->add($context, ['enlace' => 'https://sitio.example.com/1?a=1&b=2', 'precio' => '1000000', 'area' => '20', 'barrio' => '"San Fernando"><', 'habitaciones' => '<b>1</b>'], ['id_empleado' => '1'], self::NOW);
    $html = MarketSamplesView::panel($samples->panel($context, self::NOW));
    self::assertStringContainsString('&quot;San Fernando&quot;&gt;&lt;', $html);
    self::assertStringContainsString('&lt;b&gt;1&lt;/b&gt;', $html);
    self::assertStringNotContainsString('<b>1</b>', $html);
    self::assertStringContainsString('Son precios de anuncios, no de contratos', $html);
    self::assertDoesNotMatchRegularExpression('/(?<![a-z])slate-/', $html);
  }
}
