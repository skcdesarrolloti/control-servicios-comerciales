<?php

declare(strict_types=1);

namespace SCM\Support;

final class StoredFileService
{
  private string $directory;
  private string $baseUrl;
  private string $secret;
  private int $maxBytes;

  public function __construct(string $directory, string $baseUrl, string $secret, int $maxBytes)
  {
    $this->directory = rtrim($directory, '/\\');
    $this->baseUrl = rtrim($baseUrl, '/');
    $this->secret = $secret;
    $this->maxBytes = max(1024, $maxBytes);
  }

  public static function fromRuntime(): self
  {
    return new self(
      (string) SCM_UPLOAD_PATH,
      (string) SCM_BASE_URL,
      (string) SCM_APP_SECRET,
      (int) SCM_UPLOAD_MAX_BYTES
    );
  }

  /** Required evidence must be received completely; never silently skip a failed photo. */
  public function storeRequiredImages(string $fieldName, int $maximumFiles = 3): array
  {
    $files = $this->normalizeUploadedFiles($fieldName);
    if (count($files) < 1 || count($files) > $maximumFiles) throw new \InvalidArgumentException('Adjunta entre una y ' . $maximumFiles . ' fotografías.');
    foreach ($files as $file) {
      if (!$this->isAcceptableUpload($file) || filesize($file['tmp_name']) > min($this->maxBytes, 10 * 1024 * 1024)) throw new \InvalidArgumentException('No se recibió una fotografía válida. Revisa el tamaño máximo y vuelve a seleccionarla.');
      if (!in_array($this->detectMime($file['tmp_name']), ['image/jpeg','image/png','image/gif','image/webp','image/bmp','image/x-ms-bmp','image/heic','image/heif','image/tiff','image/avif'], true)) throw new \InvalidArgumentException('Formato de fotografía no permitido. Usa JPG, PNG, WebP, GIF, BMP, TIFF, AVIF, HEIC o HEIF.');
    }
    $stored = [];
    try {
      foreach ($files as $file) {
        $name = $this->storeImage($file);
        if ($name === '') throw new \RuntimeException('No se pudo guardar una de las fotografías.');
        $stored[] = $this->urlFor($name);
      }
      return $stored;
    } catch (\Throwable $exception) {
      $this->removeImages($stored);
      throw $exception;
    }
  }

  public function removeImages(array $urls): void
  {
    foreach ($urls as $url) {
      $parts = [];
      parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $parts);
      $name = (string) ($parts['n'] ?? '');
      if (!$this->isValidSignature($name, (string) ($parts['s'] ?? ''))) continue;
      $path = $this->pathFor($name);
      if ($path !== null) @unlink($path);
    }
  }

  /** @return string[] */
  public function storeImages(string $fieldName, int $maximumFiles = 10): array
  {
    $stored = [];
    foreach ($this->normalizeUploadedFiles($fieldName) as $file) {
      if (count($stored) >= max(1, $maximumFiles)) {
        break;
      }
      $name = $this->storeImage($file);
      if ($name !== '') {
        $stored[] = $this->urlFor($name);
      }
    }
    return $stored;
  }

  /** @param string[] $titles @return array<int,array{nombre_archivo:string,archivo:string}> */
  public function storeDocuments(string $fieldName, array $titles = [], int $maximumFiles = 10): array
  {
    $stored = [];
    foreach ($this->normalizeUploadedFiles($fieldName) as $index => $file) {
      if (count($stored) >= max(1, $maximumFiles)) {
        break;
      }
      $name = $this->storeDocument($file);
      if ($name === '') {
        continue;
      }
      $stored[] = [
        'nombre_archivo' => trim(strip_tags(stripslashes((string) ($titles[$index] ?? '')))),
        'archivo' => $this->urlFor($name),
      ];
    }
    return $stored;
  }

  /**
   * Archivos de un campo, todos válidos o ninguno: si uno no sirve se borran los ya guardados y se avisa cuál falló.
   * Solo formatos que sirve public/file.php.
   * @param array<string,string> $formats mime => extensión
   * @return list<array{nombre:string,url:string}>
   */
  public function storeFiles(string $fieldName, array $formats, int $maximumFiles, string $label): array
  {
    // Un campo de archivo sin elegir llega como una entrada vacía (UPLOAD_ERR_NO_FILE): no es un archivo.
    $files = array_values(array_filter($this->normalizeUploadedFiles($fieldName), static fn(array $file): bool => (int) $file['error'] !== UPLOAD_ERR_NO_FILE));
    if (count($files) > $maximumFiles) {
      throw new \InvalidArgumentException($label . ': sube máximo ' . $maximumFiles . ' archivo' . ($maximumFiles === 1 ? '' : 's') . '.');
    }
    $stored = [];
    try {
      foreach ($files as $file) {
        $original = mb_substr(trim(basename(str_replace('\\', '/', (string) ($file['name'] ?? '')))), 0, 120, 'UTF-8');
        if (!$this->isAcceptableUpload($file)) {
          throw new \InvalidArgumentException($label . ': no se recibió "' . $original . '". Revisa que no pese más de ' . (int) floor($this->maxBytes / 1048576) . ' MB.');
        }
        $mime = self::contentMime((string) $file['tmp_name'], $this->detectMime((string) $file['tmp_name']));
        if (!isset($formats[$mime])) {
          $kinds = self::kindsText($formats);
          throw new \InvalidArgumentException($label . ': "' . $original . '" no es un ' . $kinds . ' válido'
            . ($original !== '' && in_array(strtolower((string) pathinfo($original, PATHINFO_EXTENSION)), array_values($formats), true)
              ? ' aunque su nombre termine en .' . strtolower((string) pathinfo($original, PATHINFO_EXTENSION)) . ' (puede estar dañado o ser otro tipo de archivo). Ábrelo y guárdalo o imprímelo de nuevo como PDF, o súbelo como foto.'
              : '. Sube el archivo en ' . $kinds . '.'));
        }
        if (!$this->ensureDirectory()) {
          throw new \RuntimeException('No se pudo preparar la carpeta de archivos del panel. Intenta de nuevo y, si sigue, avisa a soporte.');
        }
        $name = $this->moveUpload((string) $file['tmp_name'], $formats[$mime]);
        if ($name === '') {
          throw new \RuntimeException('No se pudo guardar "' . $original . '".');
        }
        $stored[] = ['nombre' => $original !== '' ? $original : $name, 'url' => $this->urlFor($name)];
      }
      return $stored;
    } catch (\Throwable $exception) {
      $this->removeImages(array_column($stored, 'url'));
      throw $exception;
    }
  }

  /** "PDF, JPG o PNG" a partir de mime => extensión. @param array<string,string> $formats */
  private static function kindsText(array $formats): string
  {
    $kinds = array_values(array_unique(array_map('strtoupper', array_values($formats))));
    $last = array_pop($kinds);
    return $kinds === [] ? (string) $last : implode(', ', $kinds) . ' o ' . $last;
  }

  /**
   * Tipo real del archivo: el de finfo y, si no lo reconoce o da un alias, el de sus primeros bytes. Muchos PDF de
   * facturas (empresas de servicios, bancos) traen bytes antes de "%PDF-" y finfo los da como application/octet-stream,
   * aunque cualquier visor los abre (el estándar permite el encabezado dentro del primer KB).
   */
  public static function contentMime(string $path, string $detected): string
  {
    $aliases = [
      'application/x-pdf' => 'application/pdf', 'application/acrobat' => 'application/pdf', 'application/vnd.pdf' => 'application/pdf', 'text/pdf' => 'application/pdf',
      'image/pjpeg' => 'image/jpeg', 'image/jpg' => 'image/jpeg', 'image/x-png' => 'image/png',
    ];
    $detected = strtolower(trim($detected));
    $detected = $aliases[$detected] ?? $detected;
    if (in_array($detected, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
      return $detected;
    }
    $head = is_file($path) && is_readable($path) ? (string) @file_get_contents($path, false, null, 0, 1024) : '';
    if ($head === '') {
      return $detected;
    }
    if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) return 'image/jpeg';
    if (strncmp($head, "\x89PNG\r\n\x1A\n", 8) === 0) return 'image/png';
    if (strncmp($head, 'GIF8', 4) === 0) return 'image/gif';
    if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') return 'image/webp';
    if (str_contains($head, '%PDF-')) return 'application/pdf';
    return $detected;
  }

  public function urlFor(string $name): string
  {
    $name = basename($name);
    return $this->baseUrl . '/file.php?n=' . rawurlencode($name)
      . '&s=' . rawurlencode($this->signature($name));
  }

  /** @param array<string,mixed> $file @return array{type:string,url:string,name:string} */
  public function storeNotificationMedia(array $file, string $type): array
  {
    $limits = ['image' => 5 * 1024 * 1024, 'document' => 100 * 1024 * 1024, 'video' => 16 * 1024 * 1024];
    if (!isset($limits[$type]) || !$this->isAcceptableUpload($file)) {
      throw new \InvalidArgumentException('No se pudo recibir el archivo. Verifica su tamaño y vuelve a intentarlo.');
    }
    $path = (string) $file['tmp_name'];
    $bytes = filesize($path);
    if ($bytes === false || $bytes > min($limits[$type], $this->maxBytes)) {
      throw new \InvalidArgumentException('El archivo excede el tamaño permitido.');
    }
    $mime = $this->detectMime($path);
    $formats = [
      'image' => ['image/jpeg' => 'jpg', 'image/png' => 'png'],
      'document' => ['application/pdf' => 'pdf'],
      'video' => ['video/mp4' => 'mp4'],
    ];
    if (!isset($formats[$type][$mime]) || ($type === 'image' && @getimagesize($path) === false)) {
      throw new \InvalidArgumentException('Formato inválido: usa JPG/PNG, PDF o video MP4 según la plantilla.');
    }
    if (!$this->ensureDirectory()) {
      throw new \RuntimeException('No se pudo crear el directorio de archivos.');
    }
    $stored = $this->moveUpload($path, $formats[$type][$mime]);
    if ($stored === '') {
      throw new \RuntimeException('No se pudo guardar el archivo.');
    }
    return ['type' => $type, 'url' => $this->urlFor($stored), 'name' => basename((string) $file['name'])];
  }

  /**
   * Guarda un PDF que no llegó como subida (por ejemplo, el contrato firmado que se descarga de eSignatures) y devuelve
   * su enlace firmado (file.php).
   */
  public function storePdfBytes(string $bytes): string
  {
    if (strncmp($bytes, '%PDF', 4) !== 0) {
      throw new \InvalidArgumentException('El archivo no es un PDF.');
    }
    if (!$this->ensureDirectory()) {
      throw new \RuntimeException('No se pudo crear el directorio de archivos.');
    }
    $name = $this->newName('pdf');
    if (file_put_contents($this->directory . '/' . $name, $bytes, LOCK_EX) === false) {
      throw new \RuntimeException('No se pudo guardar el PDF.');
    }
    return $this->urlFor($name);
  }

  public function isValidSignature(string $name, string $signature): bool
  {
    $name = basename($name);
    return $name !== '' && $signature !== '' && hash_equals($this->signature($name), $signature);
  }

  public function pathFor(string $name): ?string
  {
    $name = basename($name);
    if ($name === '' || preg_match('/^[a-f0-9]{24}_[0-9]+\.[a-z0-9]{1,8}$/', $name) !== 1) {
      return null;
    }
    $path = $this->directory . '/' . $name;
    return is_file($path) ? $path : null;
  }

  /** @param array<string,mixed> $file */
  private function storeImage(array $file): string
  {
    if (!$this->isAcceptableUpload($file)) {
      return '';
    }

    $mime = $this->detectMime((string) $file['tmp_name']);
    $extensionMap = [
      'image/jpeg' => 'jpg',
      'image/png' => 'png',
      'image/gif' => 'gif',
      'image/webp' => 'webp',
      'image/bmp' => 'bmp',
      'image/x-ms-bmp' => 'bmp',
      'image/heic' => 'heic',
      'image/heif' => 'heif',
      'image/tiff' => 'tiff',
      'image/avif' => 'avif',
    ];
    if (!isset($extensionMap[$mime]) || !$this->ensureDirectory()) {
      return '';
    }

    $tmpName = (string) $file['tmp_name'];
    if ($mime === 'image/gif' || !extension_loaded('gd')) {
      return $this->moveUpload($tmpName, $extensionMap[$mime]);
    }

    $source = match ($mime) {
      'image/jpeg' => @imagecreatefromjpeg($tmpName),
      'image/png' => @imagecreatefrompng($tmpName),
      'image/webp' => @imagecreatefromwebp($tmpName),
      default => false,
    };
    if ($source === false) {
      return $this->moveUpload($tmpName, $extensionMap[$mime]);
    }

    $width = imagesx($source);
    $height = imagesy($source);
    if ($width > 1600 || $height > 1600) {
      $ratio = min(1600 / $width, 1600 / $height);
      $canvas = imagecreatetruecolor((int) round($width * $ratio), (int) round($height * $ratio));
      if ($canvas !== false) {
        imagecopyresampled(
          $canvas,
          $source,
          0,
          0,
          0,
          0,
          imagesx($canvas),
          imagesy($canvas),
          $width,
          $height
        );
        imagedestroy($source);
        $source = $canvas;
      }
    }

    $name = $this->newName('jpg');
    $saved = imagejpeg($source, $this->directory . '/' . $name, 78);
    imagedestroy($source);
    return $saved ? $name : '';
  }

  /** @param array<string,mixed> $file */
  private function storeDocument(array $file): string
  {
    if (!$this->isAcceptableUpload($file) || !$this->ensureDirectory()) {
      return '';
    }

    $mime = $this->detectMime((string) $file['tmp_name']);
    $originalExtension = strtolower((string) pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    $allowed = [
      'pdf' => ['application/pdf'],
      'doc' => ['application/msword'],
      'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
      'xls' => ['application/vnd.ms-excel'],
      'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
      'txt' => ['text/plain'],
      'csv' => ['text/csv', 'text/plain', 'application/csv'],
      'jpg' => ['image/jpeg'],
      'jpeg' => ['image/jpeg'],
      'png' => ['image/png'],
      'gif' => ['image/gif'],
      'webp' => ['image/webp'],
    ];
    if (!isset($allowed[$originalExtension]) || !in_array($mime, $allowed[$originalExtension], true)) {
      return '';
    }

    return $this->moveUpload((string) $file['tmp_name'], $originalExtension === 'jpeg' ? 'jpg' : $originalExtension);
  }

  /** @param array<string,mixed> $file */
  private function isAcceptableUpload(array $file): bool
  {
    return (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
      && (string) ($file['tmp_name'] ?? '') !== ''
      && (int) ($file['size'] ?? 0) > 0
      && (int) ($file['size'] ?? 0) <= $this->maxBytes
      && is_uploaded_file((string) $file['tmp_name']);
  }

  private function moveUpload(string $tmpName, string $extension): string
  {
    $name = $this->newName($extension);
    return move_uploaded_file($tmpName, $this->directory . '/' . $name) ? $name : '';
  }

  private function newName(string $extension): string
  {
    return bin2hex(random_bytes(12)) . '_' . time() . '.' . $extension;
  }

  private function detectMime(string $path): string
  {
    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    return (string) $finfo->file($path);
  }

  private function ensureDirectory(): bool
  {
    return is_dir($this->directory)
      || (mkdir($this->directory, 0750, true) && is_dir($this->directory));
  }

  private function signature(string $name): string
  {
    return hash_hmac('sha256', 'stored-file|' . $name, $this->secret);
  }

  /** @return array<int,array{name:string,type:string,tmp_name:string,error:int,size:int}> */
  private function normalizeUploadedFiles(string $fieldName): array
  {
    $file = $_FILES[$fieldName] ?? null;
    if (!is_array($file) || !isset($file['name'])) {
      return [];
    }
    if (!is_array($file['name'])) {
      return [[
        'name' => (string) $file['name'],
        'type' => (string) ($file['type'] ?? ''),
        'tmp_name' => (string) ($file['tmp_name'] ?? ''),
        'error' => (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE),
        'size' => (int) ($file['size'] ?? 0),
      ]];
    }

    $normalized = [];
    foreach ($file['name'] as $index => $name) {
      $normalized[] = [
        'name' => (string) $name,
        'type' => (string) ($file['type'][$index] ?? ''),
        'tmp_name' => (string) ($file['tmp_name'][$index] ?? ''),
        'error' => (int) ($file['error'][$index] ?? UPLOAD_ERR_NO_FILE),
        'size' => (int) ($file['size'][$index] ?? 0),
      ];
    }
    return $normalized;
  }
}
