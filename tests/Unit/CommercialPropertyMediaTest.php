<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPropertyMediaService;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Core\Database;
use SCM\Core\Settings;
use Tests\Fixtures\CommercialPropertyEntryDatabase;

require_once dirname(__DIR__) . '/Fixtures/CommercialPropertyEntryDatabase.php';

final class CommercialPropertyMediaTest extends TestCase
{
  private Database $db;
  private CommercialPropertyMediaService $service;
  private array $previous;

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_user_id'=>1,'scm_employee_id'=>'101','scm_user_cargo'=>'9'];
    $this->db = CommercialPropertyEntryDatabase::create();
    $policy = new CommercialAccessPolicy(new Settings($this->db, false, 'control_servicios_comerciales_config'), $this->db, ['11']);
    $this->service = new CommercialPropertyMediaService($this->db, $policy, ['wordpress_upload_path'=>sys_get_temp_dir(),'wordpress_upload_url'=>'https://example.test/wp-content/uploads']);
    $this->db->insert('wp_posts', ['ID'=>500,'post_type'=>'inmuebles','post_status'=>'publish']);
    foreach ([901,902,903,904] as $id) $this->db->insert('wp_posts', ['ID'=>$id,'post_type'=>'attachment','post_status'=>'inherit','post_mime_type'=>'image/jpeg','post_parent'=>$id === 904 ? 600 : 500,'guid'=>'https://example.test/wp-content/uploads/' . $id . '.jpg']);
    foreach (['_thumbnail_id'=>'901','galeria-del-inmueble'=>serialize([902,903]),'video_del_inmueble'=>'https://youtu.be/abcdefghijk'] as $key=>$value) $this->db->insert('wp_postmeta', ['post_id'=>500,'meta_key'=>$key,'meta_value'=>$value]);
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  public function testSavesMediaInWordPressAndCctPreservingOrderAndTaskState(): void
  {
    $input = ['portada_id'=>'902','galeria_ids'=>['903','901'],'video_del_inmueble'=>'https://www.youtube.com/watch?v=abcdefghijk'];
    $this->service->save(100,500,$input);
    $this->service->save(100,500,$input);
    $property = $this->db->getRow('SELECT * FROM wp_jet_cct_inmuebles WHERE codigo=500');
    self::assertSame('902', $property['foto_portada']); self::assertSame('903,901', $property['galeria']);
    self::assertSame($input['video_del_inmueble'], $property['video']);
    self::assertSame([903,901], unserialize($this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=500 AND meta_key='galeria-del-inmueble'"), ['allowed_classes'=>false]));
    self::assertSame('Solicitando aviso', $this->db->getVar('SELECT estado_comercial FROM wp_jet_cct_tickets WHERE _ID=100'));
    self::assertSame(0, (int) $this->db->getVar('SELECT COUNT(*) FROM skc_notification_queue'));
    self::assertSame(1, (int) $this->db->getVar("SELECT COUNT(*) FROM wp_postmeta WHERE post_id=500 AND meta_key='_thumbnail_id'"));
  }

  public function testNewPhotosOrVideoRenewTheTermOfAPublishedProperty(): void
  {
    $media = ['portada_id'=>'901','galeria_ids'=>['902','903'],'video_del_inmueble'=>'https://youtu.be/abcdefghijk'];
    $date = fn(): int => (int) $this->db->getVar('SELECT fecha_actualizacion FROM wp_jet_cct_inmuebles WHERE codigo=500');
    $log = fn(): array => $this->db->getCol("SELECT observacion FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble='500' AND tipo_reporte='Actualizado' ORDER BY _ID");
    $reset = function (string $state): void { $this->db->update('wp_jet_cct_inmuebles', ['estado'=>$state,'fecha_actualizacion'=>'1000'], ['codigo'=>'500']); };
    $reset('Publico');
    $this->service->save(100,500,$media);
    self::assertSame(1000, $date(), 'Guardar lo mismo no renueva.');
    $this->service->save(100,500,['galeria_ids'=>['903','902']] + $media);
    self::assertGreaterThan(time() - 60, $date());
    self::assertSame((string) $date(), $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=500 AND meta_key='fecha-actualizado'"));
    $reset('Publico');
    $this->service->saveVideoUrl(100,500,'https://youtu.be/zyxwvutsrqp');
    self::assertGreaterThan(time() - 60, $date(), 'El video también renueva.');
    self::assertSame(['Se actualizaron las fotos. El plazo de actualización empieza de nuevo.','Se actualizó el video. El plazo de actualización empieza de nuevo.'], $log());
    self::assertSame('101', (string) $this->db->getVar("SELECT cct_author_id FROM wp_jet_cct_historial_del_inmueble WHERE tipo_reporte='Actualizado' LIMIT 1"));
    // En borrador no hay plazo que renovar.
    $reset('En borrador');
    $this->service->saveVideoUrl(100,500,'https://youtu.be/abcdefghijk');
    self::assertSame(1000, $date());
    self::assertCount(2, $log());
  }

  public function testUploadUrlUsesPanelDomainInsteadOfStaleSiteUrl(): void
  {
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS wp_options (option_name TEXT, option_value TEXT)');
    $this->db->insert('wp_options', ['option_name'=>'siteurl','option_value'=>'https://dominio-anterior.test']);
    $service = new CommercialPropertyMediaService($this->db, new CommercialAccessPolicy(new Settings($this->db, false, 'control_servicios_comerciales_config'), $this->db, ['11']), ['wordpress_upload_path'=>sys_get_temp_dir()]);
    $location = (new \ReflectionMethod($service, 'uploadLocation'))->invoke($service);
    $parts = parse_url((string) SCM_BASE_URL);
    self::assertSame($parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . '/wp-content/uploads', $location[1]);
  }

  public function testRejectsAttachmentsFromAnotherPropertyWithoutPartialChanges(): void
  {
    try { $this->service->save(100,500,['portada_id'=>901,'galeria_ids'=>[902,904]]); self::fail('Se aceptó una foto ajena.'); }
    catch (CommercialSignAccessDenied $exception) {}
    self::assertSame('901', $this->db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id=500 AND meta_key='_thumbnail_id'"));
    self::assertFalse($this->db->pdo()->inTransaction());
  }

  public function testRequiresTaskScopeAndPropertyAssociation(): void
  {
    foreach ([[200,600],[100,600]] as [$task,$property]) {
      try { $this->service->context($task,$property); self::fail('Se accedió a otro inmueble.'); } catch (CommercialSignAccessDenied $exception) {}
    }
    self::assertSame(500,$this->service->context(100)['id_inmueble']);
  }

  public function testPhotoUrlPrefersWordPressGuidAndKeepsBuiltUrlAsAlternative(): void
  {
    $this->db->update('wp_posts', ['guid'=>'https://sitio.test/wp-content/uploads/2026/07/sala.jpg'], ['ID'=>901]);
    $this->db->insert('wp_postmeta', ['post_id'=>901,'meta_key'=>'_wp_attached_file','meta_value'=>'2026/07/sala.jpg']);
    $cover = $this->service->context(100)['portada'];
    self::assertSame('https://sitio.test/wp-content/uploads/2026/07/sala.jpg', $cover['url']);
    self::assertSame('https://example.test/wp-content/uploads/2026/07/sala.jpg', $cover['alt']);
    // Sin guid válido se usa la dirección armada con la carpeta de medios.
    $this->db->update('wp_posts', ['guid'=>''], ['ID'=>901]);
    $cover = $this->service->context(100)['portada'];
    self::assertSame('https://example.test/wp-content/uploads/2026/07/sala.jpg', $cover['url']);
    self::assertSame('', $cover['alt']);
  }

  public function testRequiresCoverGalleryAndYouTubeVideo(): void
  {
    foreach ([['portada_id'=>0,'galeria_ids'=>[902]],['portada_id'=>901,'galeria_ids'=>[]],['portada_id'=>901,'galeria_ids'=>['../../x']],['portada_id'=>901,'galeria_ids'=>[902],'video_del_inmueble'=>'https://youtube.com.evil.test/watch?v=abcdefghijk']] as $input) {
      try { $this->service->save(100,500,$input); self::fail('Se aceptó multimedia inválida.'); } catch (\InvalidArgumentException $exception) {}
    }
    self::assertFalse($this->db->pdo()->inTransaction());
  }

  public function testGalleryLimitUsesPropertyTypeAndKeepsHistoricalGallery(): void
  {
    // Mínimo 6 para locales, lotes y bodegas y 12 para los demás; se pueden subir más, hasta 30.
    self::assertSame(['min'=>6,'max'=>30], CommercialPropertyMediaService::galleryLimits(true));
    self::assertSame(['min'=>12,'max'=>30], CommercialPropertyMediaService::galleryLimits(false));
    self::assertSame(['min'=>3,'max'=>30], CommercialPropertyMediaService::galleryLimits(false, 3), 'Un inmueble antiguo con pocas fotos se puede editar.');
    self::assertSame(['min'=>12,'max'=>40], CommercialPropertyMediaService::galleryLimits(false, 40), 'Uno que ya tenía más del máximo las conserva.');

    $this->db->insert('wp_term_relationships', ['object_id'=>500,'term_taxonomy_id'=>113]);
    $this->db->update('wp_postmeta', ['meta_value'=>serialize(range(901,915))], ['post_id'=>500,'meta_key'=>'galeria-del-inmueble']);
    self::assertSame([6,30], [$this->service->context(100)['min_gallery'], $this->service->context(100)['max_gallery']]);
  }

  public function testAcceptsOnlySupportedYouTubeVideoUrls(): void
  {
    foreach (['','https://youtu.be/abcdefghijk?t=4','https://www.youtube.com/watch?v=abcdefghijk','https://youtube.com/shorts/abcdefghijk'] as $url) self::assertTrue(CommercialPropertyMediaService::validVideo($url), $url);
    foreach (['javascript:alert(1)','http://youtu.be/abcdefghijk','https://youtube.com.evil.test/watch?v=abcdefghijk','https://youtube.com/','https://user@youtube.com/watch?v=abcdefghijk','https://youtube.com/watch?v[]=abcdefghijk'] as $url) self::assertFalse(CommercialPropertyMediaService::validVideo($url), $url);
  }

  public function testCanPreviewOwnReservedMediaBeforeLinkingTask(): void
  {
    $result = $this->service->draftContext(100,800);
    self::assertSame(800,$result['id_inmueble']);
    self::assertSame([], $result['galeria']);
    self::assertSame('500',$this->db->getVar('SELECT id_inmueble FROM wp_jet_cct_tickets WHERE _ID=100'));
    $this->db->update('wp_postmeta',['meta_value'=>'202'],['post_id'=>800,'meta_key'=>'id_empleado']);
    $this->expectException(CommercialSignAccessDenied::class);
    $this->service->draftContext(100,800);
  }

  public function testReservedMediaPreviewRejectsPublishedProperties(): void
  {
    $this->expectException(\InvalidArgumentException::class);
    $this->service->draftContext(100,500);
  }

  public function testImageValidationChecksActualDimensionsAndMime(): void
  {
    $file = tempnam(sys_get_temp_dir(),'scm-media-');
    try {
      file_put_contents($file,'<?php echo "image";');
      try { CommercialPropertyMediaService::validateImage($file); self::fail('Se aceptó un archivo falso.'); } catch (\InvalidArgumentException $exception) {}
      $png = static function (int $width, int $height): string {
        $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)) . $chunk('IDAT', gzcompress(str_repeat("\0" . str_repeat("\xff", $width * 3), $height))) . $chunk('IEND', '');
      };
      file_put_contents($file,$png(900,600));
      self::assertSame(900,CommercialPropertyMediaService::validateImage($file)['width']);
      file_put_contents($file,$png(300,300));
      try { CommercialPropertyMediaService::validateImage($file); self::fail('Se aceptó una imagen pequeña.'); } catch (\InvalidArgumentException $exception) {}
    } finally { @unlink($file); }
  }

  public function testVideoResolvesOnlyOwnGalleryFilesInsideTheUploadDirectory(): void
  {
    $folder = sys_get_temp_dir() . '/scm-video-path-' . bin2hex(random_bytes(6)); mkdir($folder);
    $outside = tempnam(sys_get_temp_dir(),'scm-other-'); file_put_contents($outside,'outside');
    file_put_contents($folder . '/photo.jpg','inside');
    $policy = new CommercialAccessPolicy(new Settings($this->db,false,'control_servicios_comerciales_config'),$this->db,['11']);
    $service = new CommercialPropertyMediaService($this->db,$policy,['wordpress_upload_path'=>$folder,'wordpress_upload_url'=>'https://example.test/uploads']);
    $this->db->insert('wp_postmeta',['post_id'=>902,'meta_key'=>'_wp_attached_file','meta_value'=>'photo.jpg']);
    try {
      self::assertSame([902=>realpath($folder . '/photo.jpg')],$service->videoPhotoPaths(100,500,[902]));
      try { $service->videoPhotoPaths(100,500,[904]); self::fail('Se aceptó una imagen de otro inmueble.'); } catch (CommercialSignAccessDenied $exception) {}
      $this->db->update('wp_postmeta',['meta_value'=>'../' . basename($outside)],['post_id'=>902,'meta_key'=>'_wp_attached_file']);
      try { $service->videoPhotoPaths(100,500,[902]); self::fail('Se leyó un archivo fuera de uploads.'); } catch (\InvalidArgumentException $exception) {}
      $this->db->update('wp_postmeta',['meta_value'=>'photo.jpg'],['post_id'=>902,'meta_key'=>'_wp_attached_file']);
      $this->db->insert('wp_postmeta',['post_id'=>800,'meta_key'=>'galeria-del-inmueble','meta_value'=>serialize([902])]);
      self::assertSame([902=>realpath($folder . '/photo.jpg')],$service->videoPhotoPaths(100,800,[902]));
      $this->db->update('wp_postmeta',['meta_value'=>'202'],['post_id'=>800,'meta_key'=>'id_empleado']);
      $this->expectException(CommercialSignAccessDenied::class); $service->videoPhotoPaths(100,800,[902]);
    } finally { @unlink($folder . '/photo.jpg'); @rmdir($folder); @unlink($outside); }
  }
}
