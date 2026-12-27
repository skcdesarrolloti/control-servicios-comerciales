<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialSettingsService;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\Promotion\PromotionSettingsView;
use SCM\Views\Promotion\PromotionView;
use Tests\Fixtures\CommercialCallsDatabase;

require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';

/** Promoción › Videos de inmuebles y Banner y revista: subpestañas con su permiso de edición, fuera de Configuración. */
final class CommercialPromotionSettingsTest extends TestCase
{
  private Database $db;
  private array $previous;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    $this->db = CommercialCallsDatabase::create();
    foreach (['CREATE TABLE IF NOT EXISTS wp_terms (term_id INTEGER PRIMARY KEY,name TEXT)', 'CREATE TABLE IF NOT EXISTS wp_term_taxonomy (term_taxonomy_id INTEGER PRIMARY KEY,term_id INTEGER,taxonomy TEXT,count INTEGER DEFAULT 0)'] as $sql) $this->db->pdo()->exec($sql);
    $this->db->insert('wp_terms', ['term_id' => 106, 'name' => 'Casa']);
    $this->db->insert('wp_term_taxonomy', ['term_taxonomy_id' => 106, 'term_id' => 106, 'taxonomy' => 'tipo-de-inmueble']);
    // Cargo 6 (Promoción): entra a las dos subpestañas y solo edita los videos. Cargo 9: no entra a Promoción.
    $settings = new Settings($this->db);
    $permissions = $settings->get('commercial_permissions', []);
    $permissions['6'] = ['views' => ['promocion'], 'subviews' => ['promocion' => ['videos_inmuebles', 'banner_revista']], 'actions' => ['videos_editar'], 'scope' => []];
    $settings->set('commercial_permissions', $permissions, 1);
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  private function login(string $employee, string $cargo): void
  {
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => (int) $employee, 'scm_employee_id' => $employee, 'scm_user_cargo' => $cargo, 'scm_user' => 'Prueba'];
  }

  private function service(): CommercialSettingsService
  {
    return new CommercialSettingsService($this->db, new Settings($this->db), CommercialCallsDatabase::policy($this->db), []);
  }

  public function testSubviewsAndEditActionsAreRegistered(): void
  {
    self::assertSame('Videos de inmuebles', CommercialAccessPolicy::SUBVIEWS['promocion']['videos_inmuebles']);
    self::assertSame('Banner y revista', CommercialAccessPolicy::SUBVIEWS['promocion']['banner_revista']);
    foreach (['videos_editar', 'banner_editar'] as $action) {
      self::assertArrayHasKey($action, CommercialAccessPolicy::ACTIONS);
      self::assertContains($action, CommercialAccessPolicy::OPT_IN_ACTIONS);
    }
  }

  public function testPromotionCargoEditsOnlyWhatItsActionAllows(): void
  {
    $this->login('404', '6');
    $service = $this->service();
    self::assertSame(['video'], array_keys($service->load('video')), 'Sin ser administrador solo recibe su sección.');
    self::assertTrue($service->canEditPromotion('video'));
    self::assertFalse($service->canEditPromotion('banner_revista'));
    self::assertSame('Diseño de los videos guardado.', $service->save('video', ['general' => '', 'tipos' => [], 'portada' => ['marco' => '', 'color_tipo' => '#112233', 'color_franja' => '#f47c20', 'color_texto_franja' => '#ffffff', 'aclarado' => 60, 'altura' => 50]]));
    self::assertSame('#112233', $service->promotionSection('video')['portada']['color_tipo']);
    $this->expectException(\RuntimeException::class);
    $service->save('banner_revista', ['banner_url' => '', 'link_revista' => 'https://revista.test/']);
  }

  public function testCargoWithoutPromotionCannotSeeNorSave(): void
  {
    $this->login('101', '9');
    $service = $this->service();
    try { $service->promotionSection('video'); self::fail('Se entró sin permiso.'); }
    catch (\RuntimeException $exception) { self::assertStringContainsString('Promoción', $exception->getMessage()); }
    $this->expectException(\RuntimeException::class);
    $service->save('video', ['general' => '']);
  }

  public function testViewsRenderFormsAndReadOnlyWithoutAction(): void
  {
    $this->login('404', '6');
    $policy = CommercialCallsDatabase::policy($this->db);
    $video = PromotionView::page(['promocion_sub' => 'videos_inmuebles'], $policy, $this->db, new Settings($this->db), 'https://panel.test/public', false);
    self::assertStringContainsString('data-promo-settings="video"', $video);
    self::assertStringContainsString('data-promo-slot="marco"', $video);
    self::assertStringContainsString('data-promo-slot="106"', $video, 'Un cierre por cada tipo de inmueble.');
    self::assertStringContainsString('type="submit"', $video);
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion' => 'acta_hasta_pronto', 'valor' => 'https://ejemplo.test/acta.png']);
    $banner = PromotionView::page(['promocion_sub' => 'banner_revista'], $policy, $this->db, new Settings($this->db), 'https://panel.test/public', false);
    self::assertStringContainsString('data-promo-settings="banner_revista"', $banner);
    self::assertMatchesRegularExpression('/data-promo-slot="acta_hasta_pronto"[\\s\\S]*?value="https:\\/\\/ejemplo\\.test\\/acta\\.png"/', $banner, 'La imagen del acta guardada llega a la pantalla: si no, guardar la borra.');
    self::assertStringNotContainsString('type="submit"', $banner, 'Sin banner_editar solo se ve.');
    self::assertStringContainsString('Solo puedes ver', PromotionSettingsView::banner(['banner' => '', 'link_revista' => ''], false));
  }
}
