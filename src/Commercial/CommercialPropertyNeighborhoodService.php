<?php

declare(strict_types=1);

namespace SCM\Commercial;

use PDO;
use SCM\Core\Auth;
use SCM\Core\Database;

/**
 * Barrio de Ingresar inmueble: si no está en el catálogo (`wp_jet_cct_barrios`), el funcionario lo registra con su
 * ciudad, ruta, coordenadas y código postal. Nunca se duplica: un barrio con el mismo nombre en la misma ciudad
 * (sin importar tildes, mayúsculas ni espacios) se devuelve para usarlo.
 */
final class CommercialPropertyNeighborhoodService
{
  /** @var array<string,list<string>> */
  private array $columns = [];

  public function __construct(private Database $db, private CommercialPropertyEntryService $entry) {}

  /**
   * @param array<string,mixed> $input
   * @return array{neighborhood:array<string,string>,created:bool,message:string}
   */
  public function register(int $taskId, array $input): array
  {
    $this->entry->task($taskId);
    $v = static fn(string $key): string => trim(strip_tags((string) (is_scalar($input[$key] ?? null) ? $input[$key] : '')));
    $name = (string) preg_replace('/\s+/u', ' ', $v('barrio'));
    $city = $v('ciudad'); $country = $v('pais');
    if (mb_strlen($name) < 3 || mb_strlen($name) > 80) throw new \InvalidArgumentException('Escribe el nombre del barrio (entre 3 y 80 caracteres).');
    $options = $this->entry->options();
    $cityRow = null;
    foreach ($options['ciudad'] ?? [] as $choice) if ($choice['value'] === $city && (($choice['pais'] ?? $country) === $country)) { $cityRow = $choice; break; }
    if ($cityRow === null) throw new \InvalidArgumentException('Elige primero el país, el departamento y la ciudad del barrio.');

    foreach ($options['barrio'] ?? [] as $choice) {
      if (($choice['ciudad'] ?? '') === $city && self::normalize($choice['value']) === self::normalize($name)) {
        return ['neighborhood'=>self::choice($choice), 'created'=>false, 'message'=>'El barrio ' . $choice['value'] . ' ya estaba registrado en ' . $city . ': quedó seleccionado.'];
      }
    }

    $routes = array_values(array_unique(array_filter(array_map(static fn(array $choice): string => trim((string) ($choice['ruta_asignada'] ?? '')), $options['barrio'] ?? []))));
    $route = $v('ruta_asignada');
    if (!in_array($route, $routes, true)) throw new \InvalidArgumentException('Elige la ruta del barrio.');
    $lat = $v('latitud'); $lng = $v('longitud');
    foreach (['latitud'=>[$lat, 90], 'longitud'=>[$lng, 180]] as $label => [$value, $limit]) {
      if (!is_numeric($value) || !is_finite((float) $value) || abs((float) $value) > $limit || (float) $value === 0.0) throw new \InvalidArgumentException('Escribe la ' . $label . ' del barrio (o usa tu ubicación o el enlace de Google Maps).');
    }
    $postal = (string) preg_replace('/\D/', '', $v('codigo_postal'));
    if ($postal !== '' && (strlen($postal) < 5 || strlen($postal) > 10)) throw new \InvalidArgumentException('Revisa el código postal del barrio.');

    $employee = $this->db->getRow('SELECT id_empleado FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE `_ID` = ?', [Auth::userId()]);
    if (!$employee || trim((string) $employee['id_empleado']) === '') throw new \RuntimeException('No se pudo identificar al funcionario.');
    $now = date('Y-m-d H:i:s');
    $row = ['cct_status'=>'publish', 'cct_author_id'=>(string) $employee['id_empleado'], 'cct_created'=>$now, 'cct_modified'=>$now,
      'barrio'=>$name, 'pais'=>$country, 'departamento'=>(string) ($cityRow['departamento'] ?? ''), 'ciudad'=>$city, 'ruta_asignada'=>$route,
      'latitud'=>(string) round((float) $lat, 7), 'longitud'=>(string) round((float) $lng, 7), 'codigo_postal'=>$postal];
    $changes = new \SCM\Commercial\Routes\RouteChanges($this->db);
    if (!$this->db->pdo()->inTransaction()) $changes->prepare();
    $this->db->insert($this->db->table('jet_cct_barrios'), array_intersect_key($row, array_flip($this->columns('jet_cct_barrios'))));
    $changes->record((int) $this->db->lastInsertId(), $name, '', $route, 'inmueble', (string) $employee['id_empleado'], time());
    $saved = ['value'=>$name, 'label'=>$name] + array_intersect_key($row, array_flip(['pais','departamento','ciudad','ruta_asignada','latitud','longitud','codigo_postal']));
    return ['neighborhood'=>self::choice($saved), 'created'=>true, 'message'=>'Barrio ' . $name . ' registrado en ' . $city . ' y seleccionado.'];
  }

  /** Mismo nombre aunque cambien tildes, mayúsculas o espacios ("El  Cabrero" = "el cabrero"). */
  public static function normalize(string $name): string
  {
    $name = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    return strtr($name, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
  }

  /** @param array<string,mixed> $choice @return array<string,string> */
  private static function choice(array $choice): array
  {
    $out = [];
    foreach (['value','label','pais','departamento','ciudad','ruta_asignada','latitud','longitud','codigo_postal'] as $key) $out[$key] = trim((string) ($choice[$key] ?? ''));
    return $out;
  }

  /** @return list<string> */
  private function columns(string $name): array
  {
    if (!isset($this->columns[$name])) {
      $table = $this->db->table($name);
      $this->columns[$name] = array_map('strval', $this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? array_column($this->db->getResults('PRAGMA table_info(`' . $table . '`)'), 'name')
        : $this->db->getCol('SHOW COLUMNS FROM `' . $table . '`'));
    }
    return $this->columns[$name];
  }
}
