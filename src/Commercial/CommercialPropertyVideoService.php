<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\StoredFileService;

/**
 * Video del inmueble: el navegador lo arma (commercial-property-video.js). Aquí solo viven las imágenes de cierre de
 * Configuración › Inmuebles › Videos de inmuebles (una general y, si se quiere, una por tipo de inmueble) y el contacto
 * del consultor/a para la tarjeta de cierre. Las imágenes se guardan sin reducir en el almacenamiento del panel
 * (file.php con enlace firmado) y la configuración en Settings, porque es propia del panel.
 */
final class CommercialPropertyVideoService
{
  public const SETTING = 'video_inmuebles';
  public const TYPE_TAXONOMY = 'tipo-de-inmueble';
  public const IMAGE_FORMATS = ['image/jpeg' => 'jpg', 'image/png' => 'png'];

  /** @param (\Closure(string):bool)|null $ownFile Las pruebas reemplazan la comprobación del enlace firmado. */
  public function __construct(private Database $db, private Settings $settings, private ?\Closure $ownFile = null) {}

  /** @return array{general:string,tipos:array<string,string>} */
  public function closings(): array
  {
    $saved = $this->settings->get(self::SETTING, []);
    $closing = is_array($saved) && is_array($saved['cierre'] ?? null) ? $saved['cierre'] : [];
    $types = [];
    foreach ((array) ($closing['tipos'] ?? []) as $id => $url) {
      if (ctype_digit((string) $id) && is_string($url) && $url !== '') $types[(string) $id] = $url;
    }
    return ['general' => is_string($closing['general'] ?? null) ? $closing['general'] : '', 'tipos' => $types];
  }

  /** @return list<array{id:string,name:string}> Tipos de inmueble de WordPress, para una imagen de cierre por tipo. */
  public function types(): array
  {
    $rows = $this->db->getResults('SELECT CAST(t.term_id AS CHAR) AS id, t.name FROM `' . $this->db->table('terms') . '` t JOIN `' . $this->db->table('term_taxonomy') . '` tt ON tt.term_id=t.term_id WHERE tt.taxonomy=? ORDER BY t.name', [self::TYPE_TAXONOMY]);
    return array_map(static fn(array $row): array => ['id' => (string) $row['id'], 'name' => (string) $row['name']], $rows);
  }

  /** @param array<string,mixed> $data {general:url, tipos:{term_id:url}}; un valor vacío quita la imagen. */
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
    $saved = $this->settings->get(self::SETTING, []);
    $saved = is_array($saved) ? $saved : [];
    $saved['cierre'] = ['general' => $general, 'tipos' => $types];
    $this->settings->set(self::SETTING, $saved, $userId);
    return 'Imágenes de cierre del video guardadas.';
  }

  /** Guarda la imagen subida en el campo closing_image tal como llega (JPG o PNG) y devuelve su enlace firmado. */
  public static function storeUpload(StoredFileService $files): string
  {
    $stored = $files->storeFiles('closing_image', self::IMAGE_FORMATS, 1, 'Imagen de cierre');
    if ($stored === []) throw new \InvalidArgumentException('Elige la imagen de cierre (JPG o PNG).');
    return $stored[0]['url'];
  }

  /** @return array{name:string,phone:string,email:string} Quien crea el video firma la tarjeta de cierre. */
  public function contact(string $employeeId): array
  {
    $row = trim($employeeId) === '' ? null : $this->db->getRow('SELECT nombre, celular, correo FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(id_empleado) = ? LIMIT 1', [trim($employeeId)]);
    return ['name' => trim((string) ($row['nombre'] ?? '')), 'phone' => trim((string) ($row['celular'] ?? '')), 'email' => trim((string) ($row['correo'] ?? ''))];
  }

  /** Solo enlaces del almacenamiento del panel: nadie guarda direcciones de otros sitios en la configuración. */
  private function checkedUrl($url): string
  {
    if (!is_string($url)) throw new \InvalidArgumentException('Imagen de cierre inválida.');
    $url = trim($url);
    if ($url === '') return '';
    $own = $this->ownFile ?? static function (string $url): bool {
      parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
      $name = is_string($query['n'] ?? null) ? $query['n'] : '';
      return $name !== '' && StoredFileService::fromRuntime()->urlFor($name) === $url;
    };
    if (!$own($url)) throw new \InvalidArgumentException('Sube la imagen de cierre desde esta configuración.');
    return $url;
  }
}
