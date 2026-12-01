<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\StoredFileService;

/**
 * Video del inmueble: el navegador lo arma (commercial-property-video.js). Aquí vive lo que Promoción cambia cada mes
 * en Configuración › Promoción › Videos de inmuebles: el diseño de la portada (marco PNG, colores, aclarado y altura
 * del texto) y las imágenes de cierre (una general y, si se quiere, una por tipo de inmueble). También entrega la
 * música de public/assets/audio/musica/<estilo>/ y el contacto de la tarjeta de cierre (el celular del funcionario
 * con el cargo comercial, id_cargo = 1). Las imágenes se guardan sin reducir en el almacenamiento del panel (file.php con enlace firmado) y la
 * configuración en Settings, porque es propia del panel.
 */
final class CommercialPropertyVideoService
{
  public const SETTING = 'video_inmuebles';
  public const TYPE_TAXONOMY = 'tipo-de-inmueble';
  public const IMAGE_FORMATS = ['image/jpeg' => 'jpg', 'image/png' => 'png'];
  /** Diseño de la portada por defecto: el de las piezas de la marca. */
  public const COVER_DEFAULTS = ['marco' => '', 'color_tipo' => '#0b2a5b', 'color_franja' => '#f47c20', 'color_texto_franja' => '#ffffff', 'aclarado' => 72, 'altura' => 50];
  /** Nombres visibles de las carpetas de música (las carpetas van sin tildes para que las direcciones no fallen). */
  private const STYLE_LABELS = ['Romantico' => 'Romántico', 'SuCasa' => 'SuCasa'];
  /** Canción que viene elegida al abrir el creador de videos (carpeta/archivo sin .mp3); si no existe, va la primera. */
  public const DEFAULT_SONG = 'Alegre/kornevmusic-upbeat-happy-corporate-487426';

  /** @param (\Closure(string):bool)|null $ownFile Las pruebas reemplazan la comprobación del enlace firmado. */
  public function __construct(private Database $db, private Settings $settings, private ?\Closure $ownFile = null) {}

  /** @return array{general:string,tipos:array<string,string>} */
  public function closings(): array
  {
    $closing = $this->saved()['cierre'] ?? [];
    $closing = is_array($closing) ? $closing : [];
    $types = [];
    foreach ((array) ($closing['tipos'] ?? []) as $id => $url) {
      if (ctype_digit((string) $id) && is_string($url) && $url !== '') $types[(string) $id] = $url;
    }
    return ['general' => is_string($closing['general'] ?? null) ? $closing['general'] : '', 'tipos' => $types];
  }

  /** @return array{marco:string,color_tipo:string,color_franja:string,color_texto_franja:string,aclarado:int,altura:int} */
  public function cover(): array
  {
    $saved = $this->saved()['portada'] ?? [];
    $saved = is_array($saved) ? $saved : [];
    $cover = self::COVER_DEFAULTS;
    if (is_string($saved['marco'] ?? null)) $cover['marco'] = $saved['marco'];
    foreach (['color_tipo', 'color_franja', 'color_texto_franja'] as $key) {
      if (is_string($saved[$key] ?? null) && preg_match('/^#[0-9a-f]{6}$/iD', $saved[$key])) $cover[$key] = strtolower($saved[$key]);
    }
    foreach (['aclarado' => [0, 95], 'altura' => [35, 65]] as $key => [$min, $max]) {
      if (is_numeric($saved[$key] ?? null)) $cover[$key] = max($min, min($max, (int) $saved[$key]));
    }
    return $cover;
  }

  /**
   * Listas para escoger en la portada del video, las mismas del ingreso del inmueble: tipos (term_id y nombre),
   * ciudades y barrios con su ciudad.
   * @param array<string,list<array<string,string>>> $options CommercialPropertyEntryService::options()
   * @return array{tipos:list<array{id:string,name:string}>,ciudades:list<string>,barrios:list<array{name:string,ciudad:string}>}
   */
  public function catalogs(array $options): array
  {
    $types = array_map(static fn(array $row): array => ['id' => (string) $row['value'], 'name' => (string) $row['label']], $options['tipo_inmueble'] ?? []);
    if ($types === []) $types = $this->types();
    $cities = array_values(array_unique(array_filter(array_map(static fn(array $row): string => trim((string) $row['label']), $options['ciudad'] ?? []))));
    $neighborhoods = [];
    foreach ($options['barrio'] ?? [] as $row) {
      $name = trim((string) $row['label']);
      if ($name !== '') $neighborhoods[$name . '|' . trim((string) ($row['ciudad'] ?? ''))] = ['name' => $name, 'ciudad' => trim((string) ($row['ciudad'] ?? ''))];
    }
    return ['tipos' => $types, 'ciudades' => $cities, 'barrios' => array_values($neighborhoods)];
  }

  /** @return list<array{id:string,name:string}> Tipos de inmueble de WordPress, para una imagen de cierre por tipo. */
  public function types(): array
  {
    $rows = $this->db->getResults('SELECT CAST(t.term_id AS CHAR) AS id, t.name FROM `' . $this->db->table('terms') . '` t JOIN `' . $this->db->table('term_taxonomy') . '` tt ON tt.term_id=t.term_id WHERE tt.taxonomy=? ORDER BY t.name', [self::TYPE_TAXONOMY]);
    return array_map(static fn(array $row): array => ['id' => (string) $row['id'], 'name' => (string) $row['name']], $rows);
  }

  /**
   * @param array<string,mixed> $data {general:url, tipos:{term_id:url}, portada:{marco,color_*,aclarado,altura}};
   *   un enlace vacío quita la imagen.
   */
  public function saveClosings(array $data, int $userId): string
  {
    $general = $this->checkedUrl($data['general'] ?? '');
    $known = array_column($this->types(), 'id');
    $types = [];
    foreach ((array) ($data['tipos'] ?? []) as $id => $url) {
      $url = $this->checkedUrl($url);
      if ($url === '') continue;
      if (!in_array((string) $id, $known, true)) throw new \InvalidArgumentException('Uno de los tipos de inmueble ya no existe. Recarga la configuración.');
      $types[(string) $id] = $url;
    }
    $saved = $this->saved();
    $saved['cierre'] = ['general' => $general, 'tipos' => $types];
    if (isset($data['portada'])) $saved['portada'] = $this->checkedCover((array) $data['portada']);
    $this->settings->set(self::SETTING, $saved, $userId);
    return 'Diseño de los videos guardado.';
  }

  /** Guarda la imagen subida en el campo closing_image tal como llega (JPG o PNG) y devuelve su enlace firmado. */
  public static function storeUpload(StoredFileService $files): string
  {
    $stored = $files->storeFiles('closing_image', self::IMAGE_FORMATS, 1, 'Imagen del video');
    if ($stored === []) throw new \InvalidArgumentException('Elige la imagen (JPG o PNG).');
    return $stored[0]['url'];
  }

  /** Cargo cuyo celular es la línea comercial: ahí llegan todos los clientes. */
  public const COMMERCIAL_CARGO = '1';

  /**
   * Tarjeta de cierre: el nombre de quien crea el video y el celular del funcionario activo con el cargo comercial
   * (id_cargo = 1; si hay varios, el de su misma sucursal). Sin ese funcionario, el celular de quien crea el video.
   * @return array{name:string,phone:string,email:string}
   */
  public function contact(string $employeeId): array
  {
    $table = '`' . $this->db->table('jet_cct_funcionarios') . '`';
    $row = trim($employeeId) === '' ? null : $this->db->getRow('SELECT * FROM ' . $table . ' WHERE TRIM(id_empleado) = ? LIMIT 1', [trim($employeeId)]);
    $commercial = $this->db->getRow('SELECT celular, correo FROM ' . $table . " WHERE TRIM(id_cargo) = ? AND activo = 'Si' AND TRIM(COALESCE(celular, '')) <> '' ORDER BY CASE WHEN TRIM(COALESCE(id_sucursal, '')) = ? THEN 0 ELSE 1 END, _ID LIMIT 1", [self::COMMERCIAL_CARGO, trim((string) ($row['id_sucursal'] ?? ''))]);
    $phone = trim((string) ($commercial['celular'] ?? '')) ?: trim((string) ($row['celular'] ?? ''));
    $email = trim((string) ($commercial['correo'] ?? '')) ?: trim((string) ($row['correo'] ?? ''));
    return ['name' => trim((string) ($row['nombre'] ?? '')), 'phone' => $phone, 'email' => $email];
  }

  /**
   * Canciones de public/assets/audio/musica/<estilo>/*.mp3: para agregar una, se sube el archivo a la carpeta de su
   * estilo. El nombre visible sale del archivo (sin el autor ni el número de Pixabay).
   * @return list<array{style:string,name:string,url:string,default:bool}>
   */
  public static function music(string $publicPath, string $baseUrl): array
  {
    $songs = [];
    foreach (glob(rtrim($publicPath, '/\\') . '/assets/audio/musica/*/*.mp3') ?: [] as $file) {
      $folder = basename(dirname($file)); $name = basename($file, '.mp3');
      if (!preg_match('/^[A-Za-z0-9_-]+$/D', $folder) || !preg_match('/^[A-Za-z0-9_.-]+$/D', $name)) continue;
      $words = explode('-', preg_replace('/-\d{5,}$/', '', $name) ?? $name);
      if (count($words) > 2) array_shift($words);
      $title = ucfirst(str_replace('_', ' ', implode(' ', $words)));
      $songs[] = ['style' => self::STYLE_LABELS[$folder] ?? $folder, 'name' => $title, 'url' => rtrim($baseUrl, '/') . '/assets/audio/musica/' . $folder . '/' . $name . '.mp3', 'default' => $folder . '/' . $name === self::DEFAULT_SONG];
    }
    usort($songs, static fn(array $a, array $b): int => [$a['style'], $a['name']] <=> [$b['style'], $b['name']]);
    return $songs;
  }

  /** @return array<string,mixed> */
  private function saved(): array
  {
    $saved = $this->settings->get(self::SETTING, []);
    return is_array($saved) ? $saved : [];
  }

  /** @param array<string,mixed> $data @return array<string,mixed> */
  private function checkedCover(array $data): array
  {
    $cover = ['marco' => $this->checkedUrl($data['marco'] ?? '')];
    foreach (['color_tipo', 'color_franja', 'color_texto_franja'] as $key) {
      $value = $data[$key] ?? self::COVER_DEFAULTS[$key];
      if (!is_string($value) || !preg_match('/^#[0-9a-f]{6}$/iD', $value)) throw new \InvalidArgumentException('Elige los colores de la portada con el selector de color.');
      $cover[$key] = strtolower($value);
    }
    foreach (['aclarado' => [0, 95, 'El aclarado de la foto va de 0 a 95 %.'], 'altura' => [35, 65, 'La altura del texto va de 35 a 65 %.']] as $key => [$min, $max, $message]) {
      $value = $data[$key] ?? self::COVER_DEFAULTS[$key];
      if (!is_numeric($value) || (int) $value < $min || (int) $value > $max) throw new \InvalidArgumentException($message);
      $cover[$key] = (int) $value;
    }
    return $cover;
  }

  /** Solo enlaces del almacenamiento del panel: nadie guarda direcciones de otros sitios en la configuración. */
  private function checkedUrl($url): string
  {
    if (!is_string($url)) throw new \InvalidArgumentException('Imagen del video inválida.');
    $url = trim($url);
    if ($url === '') return '';
    $own = $this->ownFile ?? static function (string $url): bool {
      parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
      $name = is_string($query['n'] ?? null) ? $query['n'] : '';
      return $name !== '' && StoredFileService::fromRuntime()->urlFor($name) === $url;
    };
    if (!$own($url)) throw new \InvalidArgumentException('Sube las imágenes del video desde esta configuración.');
    return $url;
  }
}
