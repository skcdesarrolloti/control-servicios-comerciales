<?php

declare(strict_types=1);

namespace SCM\Commercial\Promotion\Social\Sync;

use RuntimeException;

/**
 * Publica en el canal de YouTube el video que arma el estudio del inmueble (commercial-property-video.js).
 *
 * El navegador manda el MP4 en partes de 4 MB y el servidor las pasa a una subida reanudable de YouTube
 * (videos.insert, uploadType=resumable): el archivo completo nunca queda guardado aquí y cada petición es corta.
 * La sesión (su dirección de subida y cuánto se ha enviado) vive en storage/cache/youtube-uploads, ligada a quien
 * la empezó; el navegador solo conoce un código al azar. Al terminar se pone la miniatura (la portada del video) y se
 * agrega a las listas del canal según el negocio (Venta / Arriendo) y a la general de SuCasa, como lo hacía Promoción
 * a mano en YouTube Studio.
 */
final class YouTubeUploadService
{
  /** Partes de 4 MB: YouTube exige múltiplos de 256 KB (salvo la última). */
  public const CHUNK_BYTES = 4 * 1024 * 1024;
  public const MAX_BYTES = 1024 * 1024 * 1024;
  private const UPLOAD_URL = 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status';

  /** Espera para revisar si YouTube terminó de procesar el video (en las pruebas no espera). @var callable(int):void */
  /**
   * Minutos que se sigue intentando la miniatura después de publicar (YouTube tarda en procesar el Short). La intentan
   * el navegador mientras la página siga abierta y, después, pendingThumbnails() (al abrir el estudio y en la tarea
   * programada de redes), con la portada que quedó guardada al cerrar la publicación.
   */
  public const THUMBNAIL_MINUTES = 1440;

  public function __construct(private YouTubeRequestSender $api, private string $directory)
  {
  }

  /**
   * Título como los del canal: «CASA EN VENTA EN BLAS DE LEZO CARTAGENA CÓDIGO 152945» (máximo 100 caracteres).
   * @param array{tipo?:string,negocio?:string,barrio?:string,ciudad?:string,codigo?:int|string} $property
   */
  public static function title(array $property): string
  {
    $deal = self::deal((string) ($property['negocio'] ?? ''));
    $parts = [trim((string) ($property['tipo'] ?? '')) ?: 'Inmueble', $deal === 'ambos' ? 'en arriendo y venta' : 'en ' . $deal];
    $place = trim((string) ($property['barrio'] ?? ''));
    if ($place !== '') $parts[] = 'en ' . $place;
    $city = trim((string) ($property['ciudad'] ?? ''));
    if ($city !== '') $parts[] = $city;
    $code = trim((string) ($property['codigo'] ?? ''));
    $tail = $code !== '' ? ' código ' . $code : '';
    $title = mb_strtoupper(preg_replace('/\s+/u', ' ', implode(' ', $parts)) ?? '', 'UTF-8');
    $tail = mb_strtoupper($tail, 'UTF-8');
    return mb_substr($title, 0, 100 - mb_strlen($tail)) . $tail;
  }

  /**
   * Descripción: el texto del inmueble, el enlace a su ficha, el contacto comercial y etiquetas.
   * @param array{tipo?:string,negocio?:string,barrio?:string,ciudad?:string,codigo?:int|string,descripcion?:string} $property
   */
  public static function description(array $property, string $propertyUrl, string $phone): string
  {
    $deal = self::deal((string) ($property['negocio'] ?? ''));
    $text = trim(preg_replace('/[ \t]+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", (string) ($property['descripcion'] ?? ''))), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    $lines = [];
    $lines[] = trim((string) ($property['tipo'] ?? 'Inmueble')) . ' ' . ($deal === 'ambos' ? 'en arriendo y venta' : 'en ' . $deal)
      . (trim((string) ($property['barrio'] ?? '')) !== '' ? ' en ' . trim((string) $property['barrio']) : '')
      . (trim((string) ($property['ciudad'] ?? '')) !== '' ? ', ' . trim((string) $property['ciudad']) : '')
      . (trim((string) ($property['codigo'] ?? '')) !== '' ? '. Código ' . trim((string) $property['codigo']) . '.' : '.');
    if ($text !== '') $lines[] = mb_substr($text, 0, 3500);
    if ($propertyUrl !== '') $lines[] = 'Fotos y más información: ' . $propertyUrl;
    $lines[] = 'Agenda tu visita' . ($phone !== '' ? ': ' . $phone : '') . ' · sucasainmobiliaria.com.co';
    $lines[] = 'SKC SuCasa Inmobiliaria · Construimos confianza, protegemos su patrimonio.';
    $tags = ['#inmobiliaria', '#bienesraices'];
    $city = self::hashtag((string) ($property['ciudad'] ?? ''));
    if ($city !== '') $tags[] = '#' . $city;
    if ($deal === 'venta' || $deal === 'ambos') $tags[] = '#venta';
    if ($deal === 'arriendo' || $deal === 'ambos') $tags[] = '#arriendo';
    $lines[] = implode(' ', $tags);
    return implode("\n\n", $lines);
  }

  /** venta, arriendo o ambos, a partir del negocio del inmueble («EN ARRIENDO Y VENTA», «Venta»…). */
  public static function deal(string $value): string
  {
    $plain = mb_strtolower($value, 'UTF-8');
    $rent = str_contains($plain, 'arriendo') || str_contains($plain, 'alquiler');
    $sale = str_contains($plain, 'venta');
    return $rent && $sale ? 'ambos' : ($rent ? 'arriendo' : 'venta');
  }

  /**
   * Listas del canal donde va el video: la general de SuCasa y la del negocio. Se buscan por nombre en el canal
   * (no se configuran): una lista que diga «venta», otra «arriendo» y otra «sucasa».
   * @param list<array{id:string,title:string}> $playlists
   * @return list<array{id:string,title:string}>
   */
  public static function playlistsFor(string $deal, array $playlists): array
  {
    $wanted = ['sucasa'];
    if ($deal === 'venta' || $deal === 'ambos') $wanted[] = 'venta';
    if ($deal === 'arriendo' || $deal === 'ambos') $wanted[] = 'arriendo';
    $chosen = [];
    foreach ($wanted as $word) {
      foreach ($playlists as $playlist) {
        $title = self::plain($playlist['title']);
        if (preg_match('/\b' . $word . '\b/u', $title) === 1 && !in_array($playlist, $chosen, true)) {
          $chosen[] = $playlist;
          break;
        }
      }
    }
    return $chosen;
  }

  /**
   * Abre la subida en YouTube y guarda la sesión. Devuelve el código de la sesión y el tamaño de cada parte.
   * @return array{token:string,chunk:int}
   */
  public function start(string $title, string $description, int $size, string $mime, string $employee, int $code, string $propertyUrl, string $origin = 'estudio'): array
  {
    $title = trim(preg_replace('/[<>]/u', '', $title) ?? '');
    $description = trim(str_replace(['<', '>'], '', $description));
    if ($title === '' || mb_strlen($title) > 100) throw new \InvalidArgumentException('El título del video debe tener entre 1 y 100 caracteres.');
    if (mb_strlen($description) > 4800) throw new \InvalidArgumentException('La descripción del video es demasiado larga.');
    if ($size < 1024 || $size > self::MAX_BYTES) throw new \InvalidArgumentException('El video no tiene un tamaño válido para YouTube.');
    if (!in_array($mime, ['video/mp4', 'video/webm', 'video/quicktime'], true)) throw new \InvalidArgumentException('Solo se pueden publicar videos MP4, MOV o WebM.');
    $this->purge();
    $body = json_encode([
      'snippet' => ['title' => $title, 'description' => $description, 'defaultLanguage' => 'es', 'defaultAudioLanguage' => 'es',
        'tags' => ['SuCasa Inmobiliaria', 'inmobiliaria', 'bienes raíces', 'Cartagena']],
      'status' => ['privacyStatus' => 'public', 'selfDeclaredMadeForKids' => false, 'embeddable' => true],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $response = $this->api->send('POST', self::UPLOAD_URL, $body, [
      'Content-Type: application/json; charset=UTF-8',
      'X-Upload-Content-Length: ' . $size,
      'X-Upload-Content-Type: ' . $mime,
    ]);
    $location = (string) ($response['headers']['location'] ?? '');
    if ($response['status'] !== 200 || !str_starts_with($location, 'https://')) {
      throw new RuntimeException('YouTube no abrió la subida: ' . self::error($response));
    }
    $token = bin2hex(random_bytes(24));
    $this->write($token, ['location' => $location, 'size' => $size, 'mime' => $mime, 'offset' => 0, 'employee' => $employee,
      'code' => $code, 'property_url' => $propertyUrl, 'video' => null, 'created' => time(), 'title' => $title, 'origin' => $origin === 'subido' ? 'subido' : 'estudio']);
    return ['token' => $token, 'chunk' => self::CHUNK_BYTES];
  }

  /**
   * Pasa una parte a YouTube. Si la parte no empieza donde YouTube espera, no se envía y se responde dónde seguir.
   * @return array{offset:int,done:bool}
   */
  public function chunk(string $token, string $employee, int $offset, string $bytes): array
  {
    $session = $this->read($token, $employee);
    if ($session['video'] !== null) return ['offset' => (int) $session['size'], 'done' => true];
    if ($offset !== (int) $session['offset']) return ['offset' => (int) $session['offset'], 'done' => false];
    $length = strlen($bytes);
    $end = $offset + $length;
    if ($length < 1 || $end > (int) $session['size'] || ($end < (int) $session['size'] && $length % (256 * 1024) !== 0)) {
      throw new \InvalidArgumentException('La parte del video no tiene un tamaño válido.');
    }
    $response = $this->api->send('PUT', (string) $session['location'], $bytes, [
      'Content-Type: ' . $session['mime'],
      'Content-Range: bytes ' . $offset . '-' . ($end - 1) . '/' . $session['size'],
    ]);
    if ($response['status'] === 308) {
      $range = (string) ($response['headers']['range'] ?? '');
      $session['offset'] = preg_match('/bytes=0-(\d+)/', $range, $match) ? (int) $match[1] + 1 : 0;
      $this->write($token, $session);
      return ['offset' => (int) $session['offset'], 'done' => false];
    }
    if (in_array($response['status'], [200, 201], true) && isset($response['json']['id'])) {
      $session['offset'] = (int) $session['size'];
      $session['video'] = ['id' => (string) $response['json']['id'], 'privacy' => (string) ($response['json']['status']['privacyStatus'] ?? '')];
      $this->write($token, $session);
      return ['offset' => (int) $session['size'], 'done' => true];
    }
    throw new RuntimeException('YouTube no recibió una parte del video: ' . self::error($response));
  }

  /**
   * Cierra la publicación sin esperar a YouTube (el proxy del servidor corta las peticiones largas): agrega el video a
   * sus listas y avisa si quedó privado. La miniatura va aparte con thumbnail(), cuando YouTube termine de procesarlo;
   * por eso la sesión se conserva.
   * @return array{video_id:string,url:string,privacy:string,playlists:list<string>,warnings:list<string>,deal:string,title:string,origin:string,first:bool}
   */
  public function finish(string $token, string $employee, string $deal, ?string $jpeg = null): array
  {
    $session = $this->read($token, $employee);
    if ($jpeg !== null && $jpeg !== '' && !is_file($this->imagePath($token))) @file_put_contents($this->imagePath($token), $jpeg, LOCK_EX);
    if (!is_array($session['video'])) throw new \InvalidArgumentException('El video todavía no termina de subir.');
    $id = (string) $session['video']['id'];
    $warnings = [];
    $added = [];
    $first = empty($session['finished']);
    if ($first) {
      try {
        $list = $this->api->send('GET', 'https://www.googleapis.com/youtube/v3/playlists?part=snippet&mine=true&maxResults=50');
        $playlists = array_map(static fn(array $item): array => ['id' => (string) ($item['id'] ?? ''), 'title' => (string) ($item['snippet']['title'] ?? '')], array_values(array_filter((array) ($list['json']['items'] ?? []), 'is_array')));
        $chosen = self::playlistsFor($deal, $playlists);
        if ($chosen === []) $warnings[] = 'El canal no tiene listas «Venta», «Arriendo» o «SuCasa»: el video quedó fuera de las listas.';
        foreach ($chosen as $playlist) {
          $body = json_encode(['snippet' => ['playlistId' => $playlist['id'], 'resourceId' => ['kind' => 'youtube#video', 'videoId' => $id]]], JSON_THROW_ON_ERROR);
          $response = $this->api->send('POST', 'https://www.googleapis.com/youtube/v3/playlistItems?part=snippet', $body, ['Content-Type: application/json']);
          if ($response['status'] === 200) $added[] = $playlist['title'];
          else $warnings[] = 'No se pudo agregar a la lista «' . $playlist['title'] . '» (' . self::error($response) . ').';
        }
      } catch (RuntimeException $exception) {
        $warnings[] = 'No se pudieron revisar las listas del canal: ' . $exception->getMessage();
      }
      // Un reintento de finish (si se cortó la respuesta) no repite las listas.
      $session['finished'] = time();
      $session['playlists'] = $added;
      $this->write($token, $session);
    } else {
      $added = (array) ($session['playlists'] ?? []);
    }
    $privacy = (string) $session['video']['privacy'];
    if ($privacy !== '' && $privacy !== 'public') {
      $warnings[] = 'YouTube dejó el video como ' . ($privacy === 'private' ? 'privado' : $privacy) . '. Si Google exige la auditoría de la API del proyecto, los videos subidos por la API quedan privados hasta aprobarla: mientras tanto, cámbialo a público en YouTube Studio.';
    }
    return ['video_id' => $id, 'url' => $this->url($token, $employee), 'privacy' => $privacy, 'playlists' => array_values(array_map('strval', $added)), 'warnings' => $warnings, 'deal' => $deal,
      'title' => (string) ($session['title'] ?? ''), 'origin' => (string) ($session['origin'] ?? 'estudio'), 'first' => $first];
  }

  /**
   * Pone la portada como miniatura si YouTube ya procesó el video; si no, responde done=false y el navegador vuelve a
   * preguntar en unos segundos (cada consulta es corta). La portada es la que llegó con finish (o la que se manda aquí).
   * @return array{done:bool,thumbnail:bool,warning:string}
   */
  public function thumbnail(string $token, string $employee, ?string $jpeg = null): array
  {
    $session = $this->read($token, $employee);
    if (!is_array($session['video']) || empty($session['finished'])) throw new \InvalidArgumentException('El video todavía no termina de publicarse.');
    if ($jpeg !== null && $jpeg !== '' && !is_file($this->imagePath($token))) @file_put_contents($this->imagePath($token), $jpeg, LOCK_EX);
    return $this->attempt($token, $session);
  }

  /**
   * Miniaturas que quedaron pendientes (se cerró la página antes de que YouTube procesara el video): las intenta sin
   * esperar. Devuelve cuántas terminaron. Una consulta corta por video, hasta $limit.
   */
  public function pendingThumbnails(int $limit = 5): int
  {
    $done = 0;
    foreach (glob(rtrim($this->directory, '/\\') . '/*.json') ?: [] as $file) {
      $token = basename($file, '.json');
      $session = json_decode((string) @file_get_contents($file), true);
      if (!is_array($session) || !is_array($session['video'] ?? null) || empty($session['finished']) || !is_file($this->imagePath($token))) continue;
      if ($limit-- <= 0) break;
      try {
        if ($this->attempt($token, $session)['done']) $done++;
      } catch (RuntimeException | \InvalidArgumentException) {
      }
    }
    return $done;
  }

  /** @param array<string,mixed> $session @return array{done:bool,thumbnail:bool,warning:string} */
  private function attempt(string $token, array $session): array
  {
    $id = (string) $session['video']['id'];
    $end = function (bool $done, string $warning = '') use ($token): array {
      @unlink($this->path($token));
      @unlink($this->imagePath($token));
      return ['done' => true, 'thumbnail' => $done, 'warning' => $warning];
    };
    $jpeg = (string) @file_get_contents($this->imagePath($token));
    if ($jpeg === '') return $end(false, 'No llegó la portada para la miniatura: YouTube usará un cuadro del video.');
    $response = $this->api->send('GET', 'https://www.googleapis.com/youtube/v3/videos?part=processingDetails&id=' . rawurlencode($id));
    $status = (string) ($response['json']['items'][0]['processingDetails']['processingStatus'] ?? '');
    if ($status === 'failed' || $status === 'terminated') return $end(false, 'YouTube no pudo procesar el video: revísalo en YouTube Studio.');
    if ($status !== 'succeeded') {
      if ((int) $session['finished'] < time() - self::THUMBNAIL_MINUTES * 60) return $end(false, 'YouTube aún está procesando el video: pon la miniatura luego en YouTube Studio.');
      return ['done' => false, 'thumbnail' => false, 'warning' => ''];
    }
    $response = $this->api->send('POST', 'https://www.googleapis.com/upload/youtube/v3/thumbnails/set?videoId=' . rawurlencode($id), $jpeg, ['Content-Type: image/jpeg']);
    return $response['status'] === 200 ? $end(true) : $end(false, 'No se pudo poner la portada como miniatura (' . self::error($response) . '). YouTube usará un cuadro del video.');
  }

  private function imagePath(string $token): string
  {
    return substr($this->path($token), 0, -5) . '.jpg';
  }

  /** Enlace del Short apenas termina de subir (antes de las listas y la miniatura). */
  public function url(string $token, string $employee): string
  {
    $session = $this->read($token, $employee);
    if (!is_array($session['video'])) throw new \InvalidArgumentException('El video todavía no termina de subir.');
    return 'https://youtube.com/shorts/' . (string) $session['video']['id'];
  }

  /** Código del inmueble de una sesión (para guardar el enlace en él al terminar). */
  public function code(string $token, string $employee): int
  {
    return (int) $this->read($token, $employee)['code'];
  }

  private static function error(array $response): string
  {
    $error = $response['json']['error'] ?? null;
    $message = is_array($error) ? (string) ($error['message'] ?? '') : (is_string($error) ? $error : '');
    return mb_substr($message !== '' ? strip_tags($message) : 'respuesta ' . (int) ($response['status'] ?? 0), 0, 300);
  }

  private static function plain(string $value): string
  {
    $value = mb_strtolower($value, 'UTF-8');
    return strtr($value, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);
  }

  private static function hashtag(string $value): string
  {
    return preg_replace('/[^a-z0-9]/', '', self::plain($value)) ?? '';
  }

  private function path(string $token): string
  {
    if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) throw new \InvalidArgumentException('La publicación no es válida. Vuelve a intentarlo.');
    return rtrim($this->directory, '/\\') . '/' . $token . '.json';
  }

  /** @return array<string,mixed> */
  private function read(string $token, string $employee): array
  {
    $raw = @file_get_contents($this->path($token));
    $session = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($session)) throw new \InvalidArgumentException('La publicación expiró. Vuelve a pulsar «Publicar en YouTube».');
    if (!hash_equals((string) $session['employee'], $employee)) throw new \InvalidArgumentException('Esta publicación la empezó otra persona.');
    return $session;
  }

  /** @param array<string,mixed> $session */
  private function write(string $token, array $session): void
  {
    if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
      throw new RuntimeException('No se pudo preparar la carpeta temporal de publicaciones.');
    }
    if (@file_put_contents($this->path($token), json_encode($session, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
      throw new RuntimeException('No se pudo guardar el avance de la publicación.');
    }
  }

  /** Las sesiones (y su portada) de más de dos días se borran (YouTube las vence a la semana). */
  private function purge(): void
  {
    foreach (array_merge(glob(rtrim($this->directory, '/\\') . '/*.json') ?: [], glob(rtrim($this->directory, '/\\') . '/*.jpg') ?: []) as $file) {
      if (filemtime($file) < time() - 2 * 86400) @unlink($file);
    }
  }
}
