<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialPropertiesRepository;
use SCM\Commercial\PropertyWhatsAppText;
use SCM\Core\Database;
use SCM\Views\CommercialDashboardView;
use Tests\Fixtures\CommercialNotificationsFixture;

/** Texto para WhatsApp de un inmueble (arriendo y venta) y su botón en la tarjeta y la ficha. */
final class PropertyWhatsAppTextTest extends TestCase
{
  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialNotificationsFixture.php';
  }

  public function testRentTextMatchesTheFormatTheTeamUses(): void
  {
    $row = [
      'codigo' => '120100', 'tipo_inmueble' => 'Apartamento', 'tipo_negocio' => 'Arriendo', 'barrio' => 'Villa Rosita', 'ciudad' => 'Bucaramanga',
      'habitaciones' => '2', 'banos' => '2', 'parqueaderos' => '0', 'area_construida' => '52', 'precio_arriendo' => '840.000', 'precio_admin' => '160000',
    ];
    self::assertSame(
      "🏡 Apto en arriendo COD 120100\n\n📍 Ubicado Villa Rosita\n[2] habitaciones | [2] baños | [N/A] parqueadero(s) | [52] m²\n\n💰 Canon: \$840.000\n🏢 Administración: \$160.000\n✅ Total mensual: $1.000.000",
      PropertyWhatsAppText::build($row, 'arriendo')
    );
  }

  public function testSaleTextMatchesTheFormatTheTeamUses(): void
  {
    $row = [
      'codigo' => '120100', 'tipo_inmueble' => 'Casa', 'tipo_negocio' => 'Venta', 'barrio' => 'Cabecera', 'habitaciones' => '7', 'banos' => '4',
      'parqueaderos' => '', 'area_construida' => '', 'area_privada' => '', 'area_terreno' => '120', 'precio_venta' => '350000000',
    ];
    self::assertSame(
      "🏡 Casa en venta COD 120100\n\n📍 Ubicado Cabecera\n[7] habitaciones | [4] baños | [N/A] parqueadero(s) | [120] m²\n\n✅ Valor Comercial: \$350.000.000",
      PropertyWhatsAppText::build($row, 'venta')
    );
  }

  public function testIncludedAdministrationIsNotAddedToTheTotal(): void
  {
    $row = ['codigo' => '7', 'tipo_inmueble' => 'Apartamento', 'precio_arriendo' => '1.500.000', 'precio_admin' => '200.000', 'administracion_incluida' => 'a:1:{i:0;s:2:"Si";}'];
    $text = PropertyWhatsAppText::build($row, 'arriendo');
    self::assertStringContainsString("💰 Canon: \$1.500.000\n🏢 Administración: incluida\n✅ Total mensual: $1.500.000", $text);

    $noAdmin = PropertyWhatsAppText::build(['codigo' => '7', 'precio_arriendo' => '900000', 'precio_admin' => '0'], 'arriendo');
    self::assertStringNotContainsString('Administración', $noAdmin);
    self::assertStringContainsString('✅ Total mensual: $900.000', $noAdmin);
  }

  public function testCommercialRentWithIvaShowsItAndAddsItToTheTotalLikeTheWeb(): void
  {
    $row = ['codigo' => '16088', 'tipo_inmueble' => 'Local', 'tipo_negocio' => 'Arriendo/Venta', 'barrio' => 'Getsemani', 'banos' => '1', 'area_construida' => '100', 'precio_arriendo' => '6000000', 'precio_venta' => '1500000000', 'precio_admin' => '0', 'iva_canon' => 'Si'];
    $text = PropertyWhatsAppText::build($row, 'arriendo');
    self::assertStringContainsString("💰 Canon: \$6.000.000\n🧾 IVA (19 %): \$1.140.000\n✅ Total mensual: \$7.140.000", $text);
    self::assertSame(['canon' => 6000000.0, 'admin' => 0.0, 'admin_included' => false, 'iva' => 1140000.0, 'total' => 7140000.0], PropertyWhatsAppText::rentAmounts($row));

    $withAdmin = PropertyWhatsAppText::build(['precio_arriendo' => '1000000', 'precio_admin' => '200000', 'iva_canon' => 'Si'], 'arriendo');
    self::assertStringContainsString("🧾 IVA (19 %): \$190.000\n🏢 Administración: \$200.000\n✅ Total mensual: \$1.390.000", $withAdmin, 'El IVA es sobre el canon, no sobre la administración.');
    self::assertStringNotContainsString('IVA', PropertyWhatsAppText::build(['precio_arriendo' => '1000000', 'iva_canon' => 'No'], 'arriendo'));
    self::assertStringNotContainsString('IVA', PropertyWhatsAppText::build($row, 'venta'), 'La venta no lleva IVA del canon.');

    $sheet = CommercialDashboardView::renderPropertyDetailModalContent($row, false);
    self::assertStringContainsString('IVA del canon (19 %):', $sheet);
    self::assertStringContainsString('$ 1.140.000', $sheet);
    self::assertMatchesRegularExpression('#Total arriendo mensual \(canon \+ IVA\):</span>\s*<strong[^>]*>\$ 7\.140\.000</strong>#u', $sheet);
    self::assertStringContainsString('Sin administración', $sheet);
  }

  public function testTheListingReadsRentIvaFromTheCommercialDestinationAndVatResponsible(): void
  {
    $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
    $pdo->exec('CREATE TABLE wp_term_relationships (object_id INTEGER, term_taxonomy_id INTEGER)');
    $pdo->exec('CREATE TABLE wp_term_taxonomy (term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER, taxonomy TEXT)');
    $pdo->exec("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (201, 'responsable-iva', 'Si'), (202, 'responsable-iva', 'Si'), (203, 'responsable-iva', 'No')");
    $pdo->exec("INSERT INTO wp_term_taxonomy VALUES (50, 122, 'destinacion'), (51, 121, 'destinacion')");
    $pdo->exec('INSERT INTO wp_term_relationships VALUES (201, 50), (202, 51), (203, 50)');
    $repository = new CommercialPropertiesRepository(new Database($pdo));
    $rows = (new \ReflectionMethod($repository, 'attachAdminIncluded'))->invoke($repository, [['codigo' => '201'], ['codigo' => '202'], ['codigo' => '203']]);
    self::assertSame(['Si', 'No', 'No'], array_column($rows, 'iva_canon'), 'Solo comercial (122) y responsable de IVA.');
  }

  public function testMissingDataIsLeftOutInsteadOfWrittenEmpty(): void
  {
    $row = ['codigo' => '', '_ID' => '', 'tipo_inmueble' => '', 'tipo_negocio' => 'Venta', 'barrio' => '', 'ciudad' => '', 'precio_venta' => '2.000.000'];
    $text = PropertyWhatsAppText::build($row, 'venta');
    self::assertSame("🏡 Inmueble en venta\n\n✅ Valor Comercial: \$2.000.000", $text);
    self::assertStringNotContainsString('COD', $text);
    self::assertStringNotContainsString('Ubicado', $text);
    self::assertStringNotContainsString('[ ]', $text);
    self::assertStringNotContainsString('[]', $text);

    // Sin barrio va la ciudad; sin área no va la parte de m².
    $city = PropertyWhatsAppText::build(['codigo' => '5', 'ciudad' => 'Floridablanca', 'habitaciones' => '1', 'banos' => '1', 'precio_arriendo' => '700000'], 'arriendo');
    self::assertStringContainsString("📍 Ubicado Floridablanca\n[1] habitación | [1] baño | [N/A] parqueadero(s)\n", $city);
    self::assertStringNotContainsString('m²', $city);

    // Sin el precio del negocio no hay texto ($0 nunca): la variante dice qué falta.
    self::assertSame('', PropertyWhatsAppText::build(['codigo' => '5', 'precio_venta' => '0'], 'venta'));
    $variants = PropertyWhatsAppText::variants(['codigo' => '5', 'tipo_negocio' => 'Arriendo/Venta', 'precio_arriendo' => '800000', 'precio_venta' => '']);
    self::assertSame(['arriendo', 'venta'], array_keys($variants));
    self::assertNotSame('', $variants['arriendo']['text']);
    self::assertSame('', $variants['venta']['text']);
    self::assertSame('Falta el valor de venta', $variants['venta']['missing']);
    foreach ($variants as $variant) {
      self::assertStringNotContainsString('$0', $variant['text']);
    }
  }

  public function testVariantsFollowTheBusinessAndThePrices(): void
  {
    self::assertSame(['arriendo'], array_keys(PropertyWhatsAppText::variants(['tipo_negocio' => 'Arriendo', 'precio_arriendo' => '1000000'])));
    self::assertSame(['venta'], array_keys(PropertyWhatsAppText::variants(['tipo_negocio' => 'Venta', 'precio_venta' => '1000000'])));
    self::assertSame(['arriendo', 'venta'], array_keys(PropertyWhatsAppText::variants(['tipo_negocio' => '', 'precio_arriendo' => '1000000', 'precio_venta' => '90000000'])));
    self::assertSame([], PropertyWhatsAppText::variants(['tipo_negocio' => '', 'precio_arriendo' => '', 'precio_venta' => '']));
  }

  public function testTheCardAndTheSheetCarryTheButtonWithTheTexts(): void
  {
    $row = ['_ID' => 1, 'codigo' => '120100', 'estado' => 'Publico', 'tipo_inmueble' => 'Apartamento', 'tipo_negocio' => 'Arriendo/Venta', 'barrio' => 'Villa Rosita', 'precio_arriendo' => '840000', 'precio_venta' => '250000000', 'id_funcionario' => '900', 'propietario' => 'Dueño Secreto'];
    [, $consultant] = CommercialNotificationsFixture::make(false);
    $html = CommercialDashboardView::renderPropertyCards([$row], $consultant);
    self::assertStringContainsString('data-commercial-property-whatsapp="120100"', $html, 'Cualquiera que ve la tarjeta tiene el botón.');
    self::assertStringContainsString('data-scm-tip="Texto para WhatsApp"', $html);
    preg_match('/data-whatsapp-texts="([^"]*)"/', $html, $match);
    $items = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
    self::assertIsArray($items);
    self::assertSame(['arriendo', 'venta'], array_column($items, 'kind'));
    self::assertStringContainsString('🏡 Apto en arriendo COD 120100', $items[0]['text']);
    self::assertStringContainsString('✅ Valor Comercial: $250.000.000', $items[1]['text']);
    self::assertStringNotContainsString('Dueño Secreto', $match[1], 'No lleva datos del propietario.');

    $sheet = CommercialDashboardView::renderPropertyDetailModalContent($row, false);
    self::assertStringContainsString('data-commercial-property-whatsapp="120100"', $sheet);

    $missing = CommercialDashboardView::renderPropertyWhatsAppButton(['codigo' => '9', 'tipo_negocio' => 'Arriendo', 'precio_arriendo' => ''], 'btn');
    self::assertStringContainsString('aria-disabled="true"', $missing);
    self::assertStringContainsString('Falta el canon', $missing);
    self::assertSame('', CommercialDashboardView::renderPropertyWhatsAppButton(['codigo' => '9'], 'btn'), 'Sin negocio ni precios no hay botón.');
  }

  public function testTheListingReadsIncludedAdministrationFromThePostInOneQuery(): void
  {
    $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
    $pdo->exec("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (101, 'administracion-incluida', 'Si'), (102, 'administracion-incluida', 'No'), (103, 'otro', 'Si')");
    $repository = new CommercialPropertiesRepository(new Database($pdo));
    $method = new \ReflectionMethod($repository, 'attachAdminIncluded');
    $rows = $method->invoke($repository, [['codigo' => '101'], ['codigo' => '102'], ['codigo' => '103'], ['codigo' => '']]);
    self::assertSame('Si', $rows[0]['administracion_incluida']);
    self::assertSame('No', $rows[1]['administracion_incluida']);
    self::assertArrayNotHasKey('administracion_incluida', $rows[2]);
    self::assertTrue(PropertyWhatsAppText::isYes($rows[0]['administracion_incluida']));
    self::assertFalse(PropertyWhatsAppText::isYes($rows[1]['administracion_incluida']));

    // Sin la tabla, las filas siguen como estaban.
    $broken = new CommercialPropertiesRepository(new Database(new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION])));
    self::assertSame([['codigo' => '101']], (new \ReflectionMethod($broken, 'attachAdminIncluded'))->invoke($broken, [['codigo' => '101']]));
  }
}
