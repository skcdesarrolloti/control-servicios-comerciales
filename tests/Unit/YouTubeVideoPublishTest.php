<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Promotion\Social\Sync\YouTubeRequestSender;
use SCM\Commercial\Promotion\Social\Sync\YouTubeUploadService;

/** Publicar en YouTube el video del estudio del inmueble: datos del video, subida por partes, listas y permisos. */
final class YouTubeVideoPublishTest extends TestCase
{
  private string $directory;

  protected function setUp(): void
  {
    $this->directory = sys_get_temp_dir() . '/scm-youtube-test-' . bin2hex(random_bytes(4));
  }

  protected function tearDown(): void
  {
    foreach (glob($this->directory . '/*') ?: [] as $file) @unlink($file);
    @rmdir($this->directory);
  }

  private function file(string $path): string
  {
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
  }

  /** @param list<array{status:int,headers?:array<string,string>,json?:array<string,mixed>}> $responses */
  private function sender(array $responses): YouTubeRequestSender
  {
    return new class($responses) implements YouTubeRequestSender {
      /** @var list<array{method:string,url:string,body:string,headers:array<int,string>}> */
      public array $calls = [];
      /** @param list<array{status:int,headers?:array<string,string>,json?:array<string,mixed>}> $responses */
      public function __construct(private array $responses) {}
      public function send(string $method, string $url, string $body = '', array $headers = []): array
      {
        $this->calls[] = ['method' => $method, 'url' => $url, 'body' => $body, 'headers' => $headers];
        $next = array_shift($this->responses) ?? ['status' => 500];
        return ['status' => $next['status'], 'headers' => $next['headers'] ?? [], 'json' => $next['json'] ?? []];
      }
    };
  }

  public function testTitleAndDescriptionFollowTheChannelFormat(): void
  {
    $property = ['tipo' => 'Casa', 'negocio' => 'Venta', 'barrio' => 'Blas de Lezo', 'ciudad' => 'Cartagena', 'codigo' => 152945, 'descripcion' => '<p>Casa de dos pisos</p><br>con patio &amp; terraza'];
    self::assertSame('CASA EN VENTA EN BLAS DE LEZO CARTAGENA CÓDIGO 152945', YouTubeUploadService::title($property));
    self::assertSame('LOCAL EN ARRIENDO Y VENTA EN OLAYA CARTAGENA CÓDIGO 1', YouTubeUploadService::title(['tipo' => 'Local', 'negocio' => 'EN ARRIENDO Y VENTA', 'barrio' => 'Olaya', 'ciudad' => 'Cartagena', 'codigo' => 1]));
    $long = YouTubeUploadService::title(['tipo' => str_repeat('Apartamento ', 12), 'negocio' => 'Arriendo', 'codigo' => 99]);
    self::assertLessThanOrEqual(100, mb_strlen($long));
    self::assertStringEndsWith('CÓDIGO 99', $long, 'El código nunca se corta.');

    $description = YouTubeUploadService::description($property, 'https://sucasainmobiliaria.com.co/inmuebles/inmueble-152945', '300 123 4567');
    self::assertStringContainsString('Casa en venta en Blas de Lezo, Cartagena. Código 152945.', $description);
    self::assertStringContainsString('con patio & terraza', $description);
    self::assertStringNotContainsString('<p>', $description);
    self::assertStringContainsString('Fotos y más información: https://sucasainmobiliaria.com.co/inmuebles/inmueble-152945', $description);
    self::assertStringContainsString('Agenda tu visita: 300 123 4567', $description);
    self::assertStringContainsString('SKC SuCasa Inmobiliaria', $description);
    self::assertStringContainsString('#cartagena #venta', $description);
  }

  public function testPlaylistsAreChosenByDealFromTheChannelNames(): void
  {
    $playlists = [['id' => 'P1', 'title' => 'Sucasa Inmobiliaria'], ['id' => 'P2', 'title' => 'Arriendo'], ['id' => 'P3', 'title' => 'Venta'], ['id' => 'P4', 'title' => 'Ver más tarde']];
    self::assertSame(['P1', 'P3'], array_column(YouTubeUploadService::playlistsFor('venta', $playlists), 'id'));
    self::assertSame(['P1', 'P2'], array_column(YouTubeUploadService::playlistsFor('arriendo', $playlists), 'id'));
    self::assertSame(['P1', 'P3', 'P2'], array_column(YouTubeUploadService::playlistsFor('ambos', $playlists), 'id'));
    self::assertSame([], YouTubeUploadService::playlistsFor('venta', [['id' => 'X', 'title' => 'Ventanas y puertas']]), 'Solo palabras completas.');
    self::assertSame('ambos', YouTubeUploadService::deal('EN ARRIENDO Y VENTA'));
    self::assertSame('arriendo', YouTubeUploadService::deal('Arriendo'));
  }

  public function testUploadGoesInChunksAndFinishesWithThumbnailPlaylistsAndShortUrl(): void
  {
    $chunk = YouTubeUploadService::CHUNK_BYTES;
    $size = $chunk + 1000;
    $api = $this->sender([
      ['status' => 200, 'headers' => ['location' => 'https://www.googleapis.com/upload/youtube/v3/videos?upload_id=ABC']],
      ['status' => 308, 'headers' => ['range' => 'bytes=0-' . ($chunk - 1)]],
      ['status' => 200, 'json' => ['id' => 'abcdefghijk', 'status' => ['privacyStatus' => 'public']]],
      ['status' => 200, 'json' => ['items' => [['id' => 'P1', 'snippet' => ['title' => 'Sucasa Inmobiliaria']], ['id' => 'P3', 'snippet' => ['title' => 'Venta']]]]],
      ['status' => 200],
      ['status' => 200],
      ['status' => 200, 'json' => ['items' => [['processingDetails' => ['processingStatus' => 'processing']]]]],
      ['status' => 200, 'json' => ['items' => [['processingDetails' => ['processingStatus' => 'succeeded']]]]],
      ['status' => 200],
    ]);
    $service = new YouTubeUploadService($api, $this->directory);
    $session = $service->start('CASA EN VENTA', 'Descripción', $size, 'video/mp4', '77', 152945, 'https://x');
    self::assertSame($chunk, $session['chunk']);
    $start = json_decode($api->calls[0]['body'], true);
    self::assertSame('public', $start['status']['privacyStatus']);
    self::assertFalse($start['status']['selfDeclaredMadeForKids'], 'No es contenido para niños, como en YouTube Studio.');
    self::assertContains('X-Upload-Content-Length: ' . $size, $api->calls[0]['headers']);

    self::assertSame(['offset' => 0, 'done' => false], $service->chunk($session['token'], '77', 500, 'x'), 'Una parte fuera de lugar no se envía: se responde dónde seguir.');
    self::assertCount(1, $api->calls);
    self::assertSame(['offset' => $chunk, 'done' => false], $service->chunk($session['token'], '77', 0, str_repeat('a', $chunk)));
    self::assertContains('Content-Range: bytes 0-' . ($chunk - 1) . '/' . $size, $api->calls[1]['headers']);
    self::assertSame(['offset' => $size, 'done' => true], $service->chunk($session['token'], '77', $chunk, str_repeat('b', 1000)));
    self::assertSame(152945, $service->code($session['token'], '77'));

    self::assertSame('https://youtube.com/shorts/abcdefghijk', $service->url($session['token'], '77'), 'El enlace se conoce (y se guarda) apenas termina de subir.');

    // finish no espera a YouTube (el proxy corta las peticiones largas): solo listas; repetirlo no las duplica.
    $result = $service->finish($session['token'], '77', 'venta', 'jpeg-bytes');
    self::assertSame('https://youtube.com/shorts/abcdefghijk', $result['url']);
    self::assertFileExists($this->directory . '/' . $session['token'] . '.jpg', 'La portada queda en el servidor para ponerla después.');
    self::assertSame(['Sucasa Inmobiliaria', 'Venta'], $result['playlists']);
    self::assertSame([], $result['warnings']);
    self::assertCount(6, $api->calls);
    self::assertSame(['Sucasa Inmobiliaria', 'Venta'], $service->finish($session['token'], '77', 'venta')['playlists']);
    self::assertCount(6, $api->calls, 'Un reintento de finish no vuelve a llamar a YouTube.');

    // La miniatura se pide aparte, con consultas cortas; si se cerró la página, la termina pendingThumbnails().
    self::assertSame(['done' => false, 'thumbnail' => false, 'warning' => ''], $service->thumbnail($session['token'], '77'));
    self::assertSame(1, $service->pendingThumbnails(), 'Al abrir el estudio o en la tarea programada se pone la miniatura pendiente.');
    self::assertStringContainsString('thumbnails/set?videoId=abcdefghijk', $api->calls[8]['url']);
    self::assertSame('jpeg-bytes', $api->calls[8]['body']);
    self::assertSame([], glob($this->directory . '/*.{json,jpg}', GLOB_BRACE) ?: [], 'La sesión y su portada se borran al terminar la miniatura.');
    self::assertSame(0, $service->pendingThumbnails());
  }

  public function testSessionsBelongToWhoStartedThemAndPrivateVideosWarn(): void
  {
    $api = $this->sender([
      ['status' => 200, 'headers' => ['location' => 'https://upload.example/session']],
      ['status' => 201, 'json' => ['id' => 'zzzzzzzzzzz', 'status' => ['privacyStatus' => 'private']]],
      ['status' => 200, 'json' => ['items' => []]],
    ]);
    $service = new YouTubeUploadService($api, $this->directory);
    $session = $service->start('Título', '', 5000, 'video/webm', '77', 1, '');
    try {
      $service->chunk($session['token'], '88', 0, str_repeat('a', 5000));
      self::fail('Otro funcionario no puede continuar la subida.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('otra persona', $exception->getMessage());
    }
    $service->chunk($session['token'], '77', 0, str_repeat('a', 5000));
    $result = $service->finish($session['token'], '77', 'venta');
    self::assertSame('private', $result['privacy']);
    self::assertStringContainsString('auditoría', implode(' ', $result['warnings']));
    self::assertStringContainsString('no tiene listas', implode(' ', $result['warnings']));
  }

  public function testThumbnailGivesUpAfterTheWaitWithoutBlocking(): void
  {
    $api = $this->sender([
      ['status' => 200, 'headers' => ['location' => 'https://upload.example/session']],
      ['status' => 201, 'json' => ['id' => 'yyyyyyyyyyy', 'status' => ['privacyStatus' => 'public']]],
      ['status' => 200, 'json' => ['items' => []]],
      ['status' => 200, 'json' => ['items' => [['processingDetails' => ['processingStatus' => 'processing']]]]],
    ]);
    $service = new YouTubeUploadService($api, $this->directory);
    $session = $service->start('Título', '', 5000, 'video/mp4', '77', 1, '');
    $service->chunk($session['token'], '77', 0, str_repeat('a', 5000));
    try {
      $service->thumbnail($session['token'], '77', 'jpeg');
      self::fail('La miniatura va después de cerrar la publicación.');
    } catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('publicarse', $exception->getMessage());
    }
    $service->finish($session['token'], '77', 'venta', 'jpeg');
    $file = $this->directory . '/' . $session['token'] . '.json';
    $stored = json_decode((string) file_get_contents($file), true);
    $stored['finished'] = time() - YouTubeUploadService::THUMBNAIL_MINUTES * 60 - 5;
    file_put_contents($file, json_encode($stored));
    $answer = $service->thumbnail($session['token'], '77');
    self::assertTrue($answer['done']);
    self::assertFalse($answer['thumbnail']);
    self::assertStringContainsString('YouTube Studio', $answer['warning']);
    self::assertFileDoesNotExist($file);
  }

  public function testAPropertyWithAVideoLinkDoesNotPublishAnother(): void
  {
    $controller = $this->file('src/Http/Controller/CommercialApiController.php');
    self::assertStringContainsString('if ($existing !== \'\') $status = [\'can_upload\' => false, \'message\' => self::YOUTUBE_EXISTING_MESSAGE] + $status;', $controller);
    self::assertStringContainsString('if (trim((string) ($property[\'video\'] ?? \'\')) !== \'\') throw new \InvalidArgumentException(self::YOUTUBE_EXISTING_MESSAGE);', $controller, 'El servidor no abre la subida aunque el navegador lo intente.');
    $studio = $this->file('public/assets/js/commercial-property-video.js');
    self::assertStringContainsString('function youtubeReady() { return !!(info.youtube && info.youtube.ready) && !hasVideo(); }', $studio);
    self::assertStringContainsString('var taken = !!uploadField.value.trim();', $this->file('public/assets/js/commercial-property-media.js'));
  }

  public function testInvalidRequestsAreRejectedBeforeCallingYouTube(): void
  {
    $api = $this->sender([]);
    $service = new YouTubeUploadService($api, $this->directory);
    foreach ([['', 5000, 'video/mp4'], [str_repeat('a', 101), 5000, 'video/mp4'], ['Título', 10, 'video/mp4'], ['Título', 5000, 'image/png']] as [$title, $size, $mime]) {
      try { $service->start($title, '', $size, $mime, '77', 1, ''); self::fail('Debía rechazarse.'); }
      catch (\InvalidArgumentException) { self::assertSame([], $api->calls); }
    }
    $this->expectException(\InvalidArgumentException::class);
    $service->chunk('../../etc/passwd', '77', 0, 'x');
  }

  public function testPublishingIsAnOptInActionCheckedOnTheServerAndOnlySentWithPermission(): void
  {
    self::assertArrayHasKey('videos_publicar_youtube', CommercialAccessPolicy::ACTIONS);
    self::assertContains('videos_publicar_youtube', CommercialAccessPolicy::OPT_IN_ACTIONS);
    self::assertStringContainsString("'videos_editar', 'videos_publicar_youtube', 'banner_editar'],", $this->file('src/Views/CommercialDashboardView.php'));
    $controller = $this->file('src/Http/Controller/CommercialApiController.php');
    self::assertStringContainsString("\$this->authorize('videos_publicar_youtube'", $controller);
    self::assertStringContainsString("if (!\$this->policy->canAct('videos_publicar_youtube')) return null;", $controller);
    $router = $this->file('src/Http/Api/CommercialActionRouter.php');
    foreach (['start', 'chunk', 'finish'] as $step) self::assertStringContainsString("'commercial_property_video_youtube_" . $step . "'", $router);
    self::assertStringContainsString('youtube.upload', $this->file('src/Commercial/Promotion/Social/Sync/YouTubeApiService.php'));
  }

  public function testStudioPublishesAfterCreatingAndUpdatesThePropertyField(): void
  {
    $script = $this->file('public/assets/js/commercial-property-video.js');
    self::assertStringContainsString('data-youtube-auto', $script);
    self::assertStringContainsString('if (autoPublish) { autoPublish = false; publish(); }', $script);
    self::assertStringContainsString('commercial_property_video_youtube_chunk', $script);
    self::assertStringContainsString('[name="video_del_inmueble"]', $script);
    self::assertStringContainsString('El video se está subiendo a YouTube', $script, 'Cerrar a mitad de la subida pide confirmación.');
  }

  public function testTheVideoFieldOffersUploadingAReadyMadeVideoOnlyWithThePermission(): void
  {
    self::assertStringContainsString('data-property-video-upload-box hidden', $this->file('src/Views/CommercialPropertyMediaView.php'));
    self::assertStringContainsString("'youtubePublish' => \$policy->canAct('videos_publicar_youtube')", $this->file('src/Controllers/CommercialDashboardController.php'));
    $media = $this->file('public/assets/js/commercial-property-media.js');
    self::assertStringContainsString('if (uploadBox && runtime.youtubePublish)', $media);
    self::assertStringContainsString('window.openCommercialPropertyVideo(root, { upload: true })', $media);
    $studio = $this->file('public/assets/js/commercial-property-video.js');
    self::assertStringContainsString('var uploadOnly = !!(mode && mode.upload);', $studio);
    self::assertStringContainsString('q("[data-generate]").hidden = uploadOnly;', $studio);
  }

  public function testAReadyMadeVideoIsPublishedWithTheSameTitleThumbnailAndPlaylists(): void
  {
    $script = $this->file('public/assets/js/commercial-property-video.js');
    self::assertStringContainsString('data-youtube-file', $script);
    self::assertStringContainsString('q("[data-youtube-file]").addEventListener("change", readyMadeVideo);', $script);
    self::assertStringContainsString('return "video/quicktime";', $script, 'Un .mov sin tipo en Windows se reconoce por la extensión.');
    $api = $this->sender([['status' => 200, 'headers' => ['location' => 'https://upload.example/session']]]);
    $session = (new YouTubeUploadService($api, $this->directory))->start('Título', '', 5000, 'video/quicktime', '77', 1, '');
    self::assertNotSame('', $session['token'], 'YouTube recibe MOV, como los videos grabados en iPhone.');
    $this->expectException(\InvalidArgumentException::class);
    (new YouTubeUploadService($this->sender([]), $this->directory))->start('Título', '', 5000, 'video/avi', '77', 1, '');
  }
}
