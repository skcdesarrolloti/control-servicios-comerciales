<?php

declare(strict_types=1);

namespace SCM\Commercial\Tools;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Core\Database;

/**
 * Inteligencia inmobiliaria › Mapa de cobertura: «Ubicar» un inmueble que no tiene coordenadas tocando su punto en el
 * mapa. Guarda latitud y longitud en el CCT del inmueble y en las metas del post (post_map de property-entry.json, como el
 * formulario de ingreso) y deja la novedad en el historial del inmueble. No cambia el barrio que escribió el consultor/a.
 */
final class PropertyLocationService
{
  public function __construct(private Database $db, private ?PropertyMapService $map = null) {}

  /** ¿Puede ubicar inmuebles? La pestaña del mapa, Inmuebles y «Actualizar inmueble» (la vista y el servidor, igual). */
  public static function allowed(CommercialAccessPolicy $policy): bool
  {
    return $policy->canSubview('herramientas', 'mapa_barrios') && $policy->canView('inmuebles') && $policy->canAct('inmueble_actualizar');
  }

  /**
   * @param string $actorEmployeeId id_empleado de quien lo ubica (autor del historial)
   * @param bool $anyProperty con Inmuebles de todo el equipo; si no, solo los suyos (id_funcionario exacto)
   * @return array{codigo:string,latitud:float,longitud:float,barrio:string,nombre_barrio:string}
   */
  public function save(string $code, mixed $lat, mixed $lng, string $actorEmployeeId, bool $anyProperty): array
  {
    $code = trim($code);
    if ($code === '' || !ctype_digit($code)) throw new \InvalidArgumentException('Falta el código del inmueble.');
    [$y, $x] = PropertyMapService::coordinates($lat, $lng);
    if ($y === null || $x === null) throw new \InvalidArgumentException('La ubicación no está en la región de Cartagena: toca el punto en el mapa.');
    $table = $this->db->table('jet_cct_inmuebles');
    $property = $this->db->getRow('SELECT `_ID`, `codigo`, `id_funcionario`, `funcionario` FROM `' . $table . '` WHERE TRIM(CAST(`codigo` AS CHAR)) = ? ORDER BY `_ID` DESC LIMIT 1', [$code]);
    if (!is_array($property)) throw new \InvalidArgumentException('No se encontró el inmueble #' . $code . '.');
    $actorEmployeeId = trim($actorEmployeeId);
    if (!$anyProperty && ($actorEmployeeId === '' || trim((string) ($property['id_funcionario'] ?? '')) !== $actorEmployeeId)) {
      throw new \DomainException('Solo puedes ubicar tus inmuebles.');
    }
    $map = $this->map ?? new PropertyMapService($this->db);
    $neighborhood = $map->locate($y, $x);
    $now = new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota'));
    $nowSql = $now->format('Y-m-d H:i:s');
    $latText = number_format($y, 6, '.', '');
    $lngText = number_format($x, 6, '.', '');
    $name = $neighborhood !== '' ? $map->name($neighborhood) : '';
    $pdo = $this->db->pdo();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
      $this->db->update($table, ['latitud' => $latText, 'longitud' => $lngText, 'cct_modified' => $nowSql], ['_ID' => (int) $property['_ID']]);
      foreach (['latitud' => $latText, 'longitud' => $lngText] as $key => $value) $this->setPostMeta((int) $code, $key, $value);
      $this->db->insert($this->db->table('jet_cct_historial_del_inmueble'), [
        'cct_status' => 'publish',
        'cct_author_id' => $actorEmployeeId,
        'cct_created' => $nowSql,
        'cct_modified' => $nowSql,
        'id_empleado' => $actorEmployeeId,
        'id_inmueble' => $code,
        'fecha' => $now->getTimestamp(),
        'tipo_reporte' => 'Ubicación',
        'observacion' => 'Ubicación puesta desde Inteligencia inmobiliaria › Mapa de cobertura: ' . $latText . ', ' . $lngText . ($name !== '' ? ' (barrio ' . $name . ')' : ' (fuera de los barrios de Cartagena)') . '.',
        'funcionario' => trim((string) ($property['funcionario'] ?? '')),
      ]);
      if ($own) $pdo->commit();
    } catch (\Throwable $error) {
      if ($own) $pdo->rollBack();
      throw $error;
    }
    return ['codigo' => $code, 'latitud' => $y, 'longitud' => $x, 'barrio' => $neighborhood, 'nombre_barrio' => $name];
  }

  /**
   * Catálogo de barrios (Configuración › Ubicaciones, `wp_jet_cct_barrios`) para elegir el de un inmueble: nombre, ciudad,
   * ruta, código postal y si trae coordenadas que el mapa pueda pintar.
   * @return list<array{id:int,barrio:string,ciudad:string,ruta:string,postal:string,ubicado:bool}>
   */
  public function catalog(): array
  {
    $out = [];
    foreach ($this->db->getResults('SELECT * FROM `' . $this->db->table('jet_cct_barrios') . "` WHERE TRIM(COALESCE(`barrio`, '')) <> '' ORDER BY `barrio`, `ciudad`") as $row) {
      [$y] = PropertyMapService::coordinates($row['latitud'] ?? '', $row['longitud'] ?? '');
      $out[] = ['id' => (int) $row['_ID'], 'barrio' => trim((string) $row['barrio']), 'ciudad' => trim((string) ($row['ciudad'] ?? '')), 'ruta' => trim((string) ($row['ruta_asignada'] ?? '')), 'postal' => trim((string) ($row['codigo_postal'] ?? '')), 'ubicado' => $y !== null];
    }
    return $out;
  }

  /**
   * Barrio del inmueble elegido del catálogo: le pone el barrio y lo que trae el catálogo (ciudad, departamento, país, ruta,
   * latitud, longitud y código postal) en el CCT del inmueble y en las metas del post, como el formulario de ingreso, y
   * deja la novedad en el historial. Las coordenadas son las del barrio en el catálogo (su centro, no la dirección).
   * @return array{codigo:string,latitud:?float,longitud:?float,barrio:string,nombre_barrio:string,barrio_catalogo:string,ruta:string}
   */
  public function assignNeighborhood(string $code, int $barrioId, string $actorEmployeeId, bool $anyProperty): array
  {
    $code = trim($code);
    if ($code === '' || !ctype_digit($code)) throw new \InvalidArgumentException('Falta el código del inmueble.');
    $barrio = $barrioId > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_barrios') . '` WHERE `_ID` = ? LIMIT 1', [$barrioId]) : null;
    $name = is_array($barrio) ? trim((string) ($barrio['barrio'] ?? '')) : '';
    if ($name === '') throw new \InvalidArgumentException('Elige un barrio del catálogo.');
    $table = $this->db->table('jet_cct_inmuebles');
    $property = $this->db->getRow('SELECT * FROM `' . $table . '` WHERE TRIM(CAST(`codigo` AS CHAR)) = ? ORDER BY `_ID` DESC LIMIT 1', [$code]);
    if (!is_array($property)) throw new \InvalidArgumentException('No se encontró el inmueble #' . $code . '.');
    $actorEmployeeId = trim($actorEmployeeId);
    if (!$anyProperty && ($actorEmployeeId === '' || trim((string) ($property['id_funcionario'] ?? '')) !== $actorEmployeeId)) {
      throw new \DomainException('Solo puedes cambiar el barrio de tus inmuebles.');
    }
    $text = static fn(string $key): string => trim((string) ($barrio[$key] ?? ''));
    [$y, $x] = PropertyMapService::coordinates($barrio['latitud'] ?? '', $barrio['longitud'] ?? '');
    $latText = $y !== null ? number_format($y, 6, '.', '') : '';
    $lngText = $x !== null ? number_format($x, 6, '.', '') : '';
    $postal = (string) preg_replace('/\D/', '', $text('codigo_postal'));
    $now = new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota'));
    $nowSql = $now->format('Y-m-d H:i:s');
    // CCT: lo que tenga el inmueble; post: las metas del formulario de ingreso (post_map de property-entry.json).
    $cct = array_filter(['barrio' => $name, 'ciudad' => $text('ciudad'), 'ruta' => $text('ruta_asignada'), 'latitud' => $latText, 'longitud' => $lngText], static fn(string $value): bool => $value !== '');
    $cct = array_intersect_key($cct, $property) + ['cct_modified' => $nowSql];
    $meta = array_filter(['barrio' => $name, 'ciudad' => $text('ciudad'), 'departamento' => $text('departamento'), 'pais' => $text('pais'), 'ruta' => $text('ruta_asignada'), 'latitud' => $latText, 'longitud' => $lngText, 'codigo-postal' => $postal], static fn(string $value): bool => $value !== '');
    $map = $this->map ?? new PropertyMapService($this->db);
    $neighborhood = $y !== null && $x !== null ? $map->locate($y, $x) : $map->byName($name);
    $mapName = $neighborhood !== '' ? $map->name($neighborhood) : '';
    $before = trim((string) ($property['barrio'] ?? ''));
    $details = array_values(array_filter([$text('ciudad'), $text('ruta_asignada') !== '' ? 'ruta ' . $text('ruta_asignada') : '', $postal !== '' ? 'código postal ' . $postal : '', $latText !== '' ? 'coordenadas del barrio ' . $latText . ', ' . $lngText : 'sin coordenadas en el catálogo']));
    $pdo = $this->db->pdo();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
      $this->db->update($table, $cct, ['_ID' => (int) $property['_ID']]);
      foreach ($meta as $key => $value) $this->setPostMeta((int) $code, $key, $value);
      $this->db->insert($this->db->table('jet_cct_historial_del_inmueble'), [
        'cct_status' => 'publish',
        'cct_author_id' => $actorEmployeeId,
        'cct_created' => $nowSql,
        'cct_modified' => $nowSql,
        'id_empleado' => $actorEmployeeId,
        'id_inmueble' => $code,
        'fecha' => $now->getTimestamp(),
        'tipo_reporte' => 'Ubicación',
        'observacion' => 'Barrio elegido del catálogo desde Inteligencia inmobiliaria › Mapa de cobertura: ' . $name . ($before !== '' && $before !== $name ? ' (antes ' . $before . ')' : '') . ' · ' . implode(' · ', $details) . '.',
        'funcionario' => trim((string) ($property['funcionario'] ?? '')),
      ]);
      if ($own) $pdo->commit();
    } catch (\Throwable $error) {
      if ($own) $pdo->rollBack();
      throw $error;
    }
    return ['codigo' => $code, 'latitud' => $y, 'longitud' => $x, 'barrio' => $neighborhood, 'nombre_barrio' => $mapName, 'barrio_catalogo' => $name, 'ruta' => $text('ruta_asignada')];
  }

  private function setPostMeta(int $postId, string $key, string $value): void
  {
    $table = $this->db->table('postmeta');
    $metaId = (int) $this->db->getVar("SELECT meta_id FROM `{$table}` WHERE post_id = ? AND meta_key = ? LIMIT 1", [$postId, $key]);
    if ($metaId > 0) {
      $this->db->update($table, ['meta_value' => $value], ['meta_id' => $metaId]);
    } else {
      $this->db->insert($table, ['post_id' => $postId, 'meta_key' => $key, 'meta_value' => $value]);
    }
  }
}
