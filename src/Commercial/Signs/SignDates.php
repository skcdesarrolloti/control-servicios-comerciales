<?php

declare(strict_types=1);

namespace SCM\Commercial\Signs;

use SCM\Core\Database;

/**
 * La fecha de los avisos puestos que quedaron sin ella. Un aviso nuevo se puede registrar en un código adelantado, antes de que
 * exista su inmueble: el registro (jet_cct_retoques) guarda la fecha, pero el inmueble se crea después sin saberla y el control
 * lo da por al día. Aquí se busca en el registro y, si no está, en la ficha web (postmeta).
 *
 * Solo llena lo que está vacío: nunca cambia una fecha, ni la actualización del inmueble. Lo usan el ingreso del inmueble y
 * bin/completar-fechas-avisos.php.
 */
final class SignDates
{
  /** tipo de aviso => [columna del inmueble, meta de la ficha web] */
  private const FIELDS = ['Nuevo' => ['fecha_aviso', 'fecha-aviso'], 'Retoque' => ['fecha_retoque', 'fecha-retoque']];

  public function __construct(private Database $db) {}

  /**
   * Los inmuebles con aviso puesto y sin ninguna fecha, y la que se encontró.
   * @param list<string>|null $codes null = todos los publicados
   * @return array<string,array{fechas:array<string,int>,origen:string}> código => columna => fecha; sin fechas si no se encontró
   */
  public function missing(?array $codes = null): array
  {
    $sql = 'SELECT codigo, fecha_aviso, fecha_retoque FROM `' . $this->db->table('jet_cct_inmuebles') . "` WHERE LOWER(TRIM(COALESCE(presenta_aviso, ''))) LIKE '%si%'";
    if ($codes === []) return [];
    $rows = $codes === null
      ? $this->db->getResults($sql . " AND LOWER(TRIM(COALESCE(estado, ''))) IN ('publico', 'publicado')")
      : $this->db->getResults($sql . ' AND TRIM(CAST(codigo AS CHAR)) IN (' . implode(',', array_fill(0, count($codes), '?')) . ')', $codes);
    $out = [];
    foreach ($rows as $row) {
      $code = trim((string) $row['codigo']);
      if ($code !== '' && SignState::time($row['fecha_aviso']) === 0 && SignState::time($row['fecha_retoque']) === 0) $out[$code] = ['fechas' => [], 'origen' => ''];
    }
    foreach (array_chunk(array_map('strval', array_keys($out)), 400) as $chunk) {
      $in = implode(',', array_fill(0, count($chunk), '?'));
      foreach ($this->db->getResults('SELECT id_inmueble, tipo_aviso, fecha FROM `' . $this->db->table('jet_cct_retoques') . "` WHERE TRIM(CAST(id_inmueble AS CHAR)) IN ({$in}) AND TRIM(pego_aviso) = 'Si'", $chunk) as $sign) {
        $column = self::FIELDS[trim((string) $sign['tipo_aviso'])][0] ?? '';
        $time = SignState::time($sign['fecha']);
        $code = trim((string) $sign['id_inmueble']);
        if ($column === '' || $time === 0 || !isset($out[$code])) continue;
        $out[$code]['fechas'][$column] = max($time, $out[$code]['fechas'][$column] ?? 0);
        $out[$code]['origen'] = 'registro de avisos';
      }
      foreach ($this->db->getResults('SELECT post_id, meta_key, meta_value FROM `' . $this->db->table('postmeta') . "` WHERE post_id IN ({$in}) AND meta_key IN ('fecha-aviso', 'fecha-retoque')", array_map('intval', $chunk)) as $meta) {
        $code = (string) $meta['post_id'];
        $time = SignState::time($meta['meta_value']);
        if ($time === 0 || !isset($out[$code]) || $out[$code]['origen'] === 'registro de avisos') continue;
        $out[$code]['fechas'][$meta['meta_key'] === 'fecha-aviso' ? 'fecha_aviso' : 'fecha_retoque'] = $time;
        $out[$code]['origen'] = 'ficha web';
      }
    }
    return $out;
  }

  /** @param list<string>|null $codes @return int Cuántos inmuebles quedaron con su fecha. */
  public function complete(?array $codes = null): int
  {
    $done = 0;
    foreach ($this->missing($codes) as $code => $found) {
      if ($found['fechas'] === []) continue;
      $this->db->update($this->db->table('jet_cct_inmuebles'), $found['fechas'], ['codigo' => (string) $code]);
      $done++;
    }
    return $done;
  }
}
