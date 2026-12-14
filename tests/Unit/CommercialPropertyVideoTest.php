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

  public function testCatalogsComeFromThePropertyEntryLists(): void
  {
    $catalogs = $this->video->catalogs(['tipo_inmueble'=>[['value'=>'106','label'=>'Casa']], 'ciudad'=>[['value'=>'Cartagena','label'=>'Cartagena'],['value'=>'Cartagena','label'=>'Cartagena']],
      'barrio'=>[['value'=>'Manga','label'=>'Manga','ciudad'=>'Cartagena'],['value'=>'Manga','label'=>'Manga','ciudad'=>'Cartagena'],['value'=>'','label'=>'','ciudad'=>'Cartagena']]]);
    self::assertSame(['tipos'=>[['id'=>'106','name'=>'Casa']],'ciudades'=>['Cartagena'],'barrios'=>[['name'=>'Manga','ciudad'=>'Cartagena']]], $catalogs);
    // Sin lista del ingreso, los tipos salen de WordPress.
    self::assertContains(['id'=>'106','name'=>'Casa'], $this->video->catalogs([])['tipos']);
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
    self::assertSame(['codigo'=>500,'tipo_id'=>'106','tipo'=>'Casa','negocio'=>'Venta','barrio'=>'Manga','ciudad'=>'Cartagena','descripcion'=>'','video'=>''], $property);
  }

  public function testEntryFormIgnoresTheTaskPropertyOnceItIsManaged(): void
  {
    // El formulario «Ingresar inmueble» abre el estudio sin código: el inmueble de la tarea vale si aún se ingresa.
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble'=>'500'], ['_ID'=>100]);
    $this->db->update('wp_jet_cct_inmuebles', ['video'=>'https://youtube.com/shorts/abc'], ['codigo'=>'500']);
    $this->db->insert('wp_postmeta', ['post_id'=>500,'meta_key'=>'estado','meta_value'=>'En borrador']);
    self::assertSame(500, $this->media->videoProperty(100, 0)['codigo'] ?? null);
    // Ya publicado, lo que se ingresa es otro inmueble: ni su código ni su video («ya tiene video en YouTube»).
    $this->db->update('wp_postmeta', ['meta_value'=>'Publico'], ['post_id'=>500,'meta_key'=>'estado']);
    self::assertNull($this->media->videoProperty(100, 0));
    // Con su código (multimedia del inmueble) sigue siendo ese inmueble, con su video.
    self::assertSame('https://youtube.com/shorts/abc', $this->media->videoProperty(100, 500)['video'] ?? null);
  }

  public function testContactUsesTheCommercialCargoPhone(): void
  {
    $columns = array_column($this->db->getResults('PRAGMA table_info(`wp_jet_cct_funcionarios`)'), 'name');
    foreach (['id_empleado','nombre','celular','correo','id_sucursal','id_cargo','activo'] as $column) if (!in_array($column, $columns, true)) $this->db->pdo()->exec('ALTER TABLE `wp_jet_cct_funcionarios` ADD COLUMN `' . $column . '` TEXT');
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado'=>'7771','nombre'=>'María Pérez','celular'=>'3001234567','correo'=>'maria@example.test','id_sucursal'=>'2','id_cargo'=>'9','activo'=>'Si']);
    // Sin funcionario comercial activo: el celular de quien crea el video.
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado'=>'7700','nombre'=>'Comercial retirado','celular'=>'3000000000','id_cargo'=>'1','activo'=>'No']);
    self::assertSame(['name'=>'María Pérez','phone'=>'3001234567','email'=>'maria@example.test'], $this->video->contact('7771'));
    // Con cargo comercial (id_cargo = 1): su celular; si hay varios, el de la misma sucursal.
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado'=>'7701','nombre'=>'Comercial otra sede','celular'=>'3011111111','correo'=>'otra@example.test','id_sucursal'=>'1','id_cargo'=>'1','activo'=>'Si']);
    self::assertSame('3011111111', $this->video->contact('7771')['phone']);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado'=>'7702','nombre'=>'Comercial','celular'=>'3006838984','correo'=>'comercial@example.test','id_sucursal'=>'2','id_cargo'=>'1','activo'=>'Si']);
    self::assertSame(['name'=>'María Pérez','phone'=>'3006838984','email'=>'comercial@example.test'], $this->video->contact('7771'));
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
    foreach (['Romantico/atlasaudio-romantic-piano-625734.mp3', 'SuCasa/real-estate.mp3', 'Alegre/bad name!.mp3', CommercialPropertyVideoService::DEFAULT_SONG . '.mp3'] as $file) {
      @mkdir(dirname($public . '/assets/audio/musica/' . $file), 0777, true);
      file_put_contents($public . '/assets/audio/musica/' . $file, 'x');
    }
    try {
      // Real estate ya no va primero ni por defecto: viene elegida la canción de DEFAULT_SONG.
      self::assertSame([
        ['style'=>'Alegre','name'=>'Upbeat happy corporate','url'=>'https://panel.test/assets/audio/musica/Alegre/kornevmusic-upbeat-happy-corporate-487426.mp3','default'=>true],
        ['style'=>'Romántico','name'=>'Romantic piano','url'=>'https://panel.test/assets/audio/musica/Romantico/atlasaudio-romantic-piano-625734.mp3','default'=>false],
        ['style'=>'SuCasa','name'=>'Real estate','url'=>'https://panel.test/assets/audio/musica/SuCasa/real-estate.mp3','default'=>false],
      ], CommercialPropertyVideoService::music($public, 'https://panel.test/'));
    } finally {
      foreach (glob($public . '/assets/audio/musica/*/*') ?: [] as $file) @unlink($file);
    }
  }
}
