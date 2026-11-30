<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPropertyMediaService;
use SCM\Commercial\CommercialPropertyVideoService;
use SCM\Core\Database;
use SCM\Core\Settings;
use Tests\Fixtures\CommercialPropertyEntryDatabase;

require_once dirname(__DIR__) . '/Fixtures/CommercialPropertyEntryDatabase.php';

/** Video del inmueble: imágenes de cierre de Configuración, datos de la portada y contacto de la tarjeta de cierre. */
final class CommercialPropertyVideoTest extends TestCase
{
  private Database $db;
  private Settings $settings;
  private CommercialPropertyVideoService $video;
  private CommercialPropertyMediaService $media;
  private array $previous;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_user_id'=>1,'scm_employee_id'=>'101','scm_user_cargo'=>'9'];
    $this->db = CommercialPropertyEntryDatabase::create();
    $this->settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    $policy = new CommercialAccessPolicy($this->settings, $this->db, ['11']);
    $this->video = new CommercialPropertyVideoService($this->db, $this->settings, static fn(string $url): bool => str_starts_with($url, 'https://panel.test/file.php?n='));
    $this->media = new CommercialPropertyMediaService($this->db, $policy, ['wordpress_upload_path'=>sys_get_temp_dir(),'wordpress_upload_url'=>'https://example.test/wp-content/uploads']);
    $this->db->insert('wp_posts', ['ID'=>500,'post_type'=>'inmuebles','post_status'=>'publish']);
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  public function testSavesGeneralAndPerTypeClosingImages(): void
  {
    self::assertSame(['general'=>'','tipos'=>[]], $this->video->closings());
    $this->video->saveClosings(['general'=>'https://panel.test/file.php?n=a.jpg&s=1','tipos'=>['106'=>'https://panel.test/file.php?n=b.png&s=2','113'=>'']], 1);
    self::assertSame(['general'=>'https://panel.test/file.php?n=a.jpg&s=1','tipos'=>['106'=>'https://panel.test/file.php?n=b.png&s=2']], $this->video->closings());
    // Quitar la general deja la del tipo.
    $this->video->saveClosings(['general'=>'','tipos'=>['106'=>'https://panel.test/file.php?n=b.png&s=2']], 1);
    self::assertSame('', $this->video->closings()['general']);
    self::assertSame(['106'], array_map('strval', array_keys($this->video->closings()['tipos'])));
  }

  public function testRejectsForeignUrlsAndUnknownTypes(): void
  {
    foreach ([['general'=>'https://otro.test/imagen.jpg'], ['tipos'=>['999'=>'https://panel.test/file.php?n=c.jpg&s=3']], ['general'=>['x']]] as $data) {
      try { $this->video->saveClosings($data, 1); self::fail('Se aceptó una imagen de cierre inválida.'); }
      catch (\InvalidArgumentException $exception) {}
    }
    self::assertSame(['general'=>'','tipos'=>[]], $this->video->closings());
  }

  public function testListsOnlyPropertyTypes(): void
  {
    $types = array_column($this->video->types(), 'name', 'id');
    self::assertSame('Casa', $types['106']);
    self::assertArrayNotHasKey('119', $types);
  }

  public function testReadsCoverDataOfTheTaskProperty(): void
  {
    foreach ([106, 119] as $term) $this->db->insert('wp_term_relationships', ['object_id'=>500,'term_taxonomy_id'=>$term]);
    $this->db->update('wp_jet_cct_inmuebles', ['barrio'=>'Manga','ciudad'=>'Cartagena'], ['codigo'=>'500']);
    $property = $this->media->videoProperty(100, 500);
    self::assertSame(['codigo'=>500,'tipo_id'=>'106','tipo'=>'Casa','negocio'=>'Venta','barrio'=>'Manga','ciudad'=>'Cartagena'], $property);
  }

  public function testContactUsesTheBranchCommercialLine(): void
  {
    $columns = array_column($this->db->getResults('PRAGMA table_info(`wp_jet_cct_funcionarios`)'), 'name');
    foreach (['id_empleado','nombre','celular','correo','id_sucursal'] as $column) if (!in_array($column, $columns, true)) $this->db->pdo()->exec('ALTER TABLE `wp_jet_cct_funcionarios` ADD COLUMN `' . $column . '` TEXT');
    $this->db->insert('wp_jet_cct_sucursales', ['_ID'=>77,'correo_comercial'=>'comercial@example.test','celular_comercial'=>'3006838984']);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado'=>'7771','nombre'=>'María Pérez','celular'=>'3001234567','correo'=>'maria@example.test','id_sucursal'=>'77']);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado'=>'7772','nombre'=>'Sin sucursal','celular'=>'3009999999','correo'=>'otro@example.test']);
    // A la tarjeta va la línea comercial de la sucursal, donde llegan todos los clientes; sin ella, el celular propio.
    self::assertSame(['name'=>'María Pérez','phone'=>'3006838984','email'=>'comercial@example.test'], $this->video->contact('7771'));
    self::assertSame(['name'=>'Sin sucursal','phone'=>'3009999999','email'=>'otro@example.test'], $this->video->contact('7772'));
    self::assertSame(['name'=>'','phone'=>'','email'=>''], $this->video->contact(''));
  }

  public function testCoverDesignHasDefaultsAndValidatesChanges(): void
  {
    self::assertSame(CommercialPropertyVideoService::COVER_DEFAULTS, $this->video->cover());
    $design = ['marco'=>'https://panel.test/file.php?n=marco.png&s=1','color_tipo'=>'#112233','color_franja'=>'#AA5500','color_texto_franja'=>'#ffffff','aclarado'=>60,'altura'=>45];
    $this->video->saveClosings(['portada'=>$design], 1);
    self::assertSame(array_replace($design, ['color_franja'=>'#aa5500']), $this->video->cover());
    self::assertSame('#aa5500', $this->video->cover()['color_franja']);
    foreach ([['color_tipo'=>'red'], ['aclarado'=>99], ['altura'=>10], ['marco'=>'https://otro.test/m.png']] as $bad) {
      try { $this->video->saveClosings(['portada'=>$bad + $design], 1); self::fail('Se aceptó un diseño inválido.'); }
      catch (\InvalidArgumentException $exception) {}
    }
    self::assertSame(60, $this->video->cover()['aclarado']);
  }

  public function testMusicListsSongsByStyleWithReadableNames(): void
  {
    $public = sys_get_temp_dir() . '/scm-music-' . bin2hex(random_bytes(4));
    foreach (['Romantico/atlasaudio-romantic-piano-625734.mp3', 'SuCasa/real-estate.mp3', 'Alegre/bad name!.mp3'] as $file) {
      @mkdir(dirname($public . '/assets/audio/musica/' . $file), 0777, true);
      file_put_contents($public . '/assets/audio/musica/' . $file, 'x');
    }
    try {
      self::assertSame([
        ['style'=>'SuCasa','name'=>'Real estate','url'=>'https://panel.test/assets/audio/musica/SuCasa/real-estate.mp3'],
        ['style'=>'Romántico','name'=>'Romantic piano','url'=>'https://panel.test/assets/audio/musica/Romantico/atlasaudio-romantic-piano-625734.mp3'],
      ], CommercialPropertyVideoService::music($public, 'https://panel.test/'));
    } finally {
      foreach (glob($public . '/assets/audio/musica/*/*') ?: [] as $file) @unlink($file);
    }
  }
}
