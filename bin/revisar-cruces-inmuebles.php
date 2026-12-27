<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// ¿Se cambió algún inmueble por otro? Hasta la fase 32, Estado, Transferir y Destacar buscaban el inmueble por su código o por
// su número interno, y el código de uno puede ser el número interno de otro. Muestra esas parejas y los cambios que quedaron en
// el que pudo tomarse por error, para comprobar cada uno con quien lo hizo. Solo consulta: no cambia nada.
//
// Uso: php bin/revisar-cruces-inmuebles.php [AAAA-MM-DD]   (desde esa fecha; por defecto 2026-11-24, cuando salieron los botones)

use SCM\Core\App;

try {
  $db = App::db();
  $since = strtotime((string) ($argv[1] ?? '2026-11-24'));
  if ($since === false) throw new InvalidArgumentException('Escribe la fecha así: 2026-11-24.');
  $table = $db->table('jet_cct_inmuebles');
  $byId = $byCode = [];
  foreach ($db->getResults("SELECT `_ID`, TRIM(CAST(`codigo` AS CHAR)) AS codigo, `estado` FROM `{$table}`") as $row) {
    $byId[(string) $row['_ID']] = $row;
    if ((string) $row['codigo'] !== '') $byCode[(string) $row['codigo']] ??= $row;
  }
  $pairs = [];
  foreach ($byCode as $code => $row) {
    $other = $byId[(string) $code] ?? null;
    if ($other !== null && (string) $other['_ID'] !== (string) $row['_ID'] && (string) $other['codigo'] !== '') $pairs[(string) $other['codigo']] = (string) $code;
  }
  $public = count(array_filter($pairs, static fn(string $code): bool => trim((string) $byCode[$code]['estado']) === 'Publico'));
  echo 'Inmuebles cuyo código es el número interno de otro: ' . count($pairs) . " ({$public} públicos).\n\n";
  $found = 0;
  foreach (array_chunk(array_map('strval', array_keys($pairs)), 200) as $codes) {
    $rows = $db->getResults('SELECT TRIM(CAST(`id_inmueble` AS CHAR)) AS codigo, `fecha`, `tipo_reporte`, `id_empleado` FROM `' . $db->table('jet_cct_historial_del_inmueble') . '` WHERE TRIM(CAST(`id_inmueble` AS CHAR)) IN (' . implode(',', array_fill(0, count($codes), '?')) . ")
      AND `tipo_reporte` IN ('Cambio de estado', 'Traslado', 'Destacado', 'Promoción premium') ORDER BY `_ID`", $codes);
    foreach ($rows as $row) {
      $date = ctype_digit((string) $row['fecha']) ? (int) $row['fecha'] : (int) strtotime((string) $row['fecha']);
      if ($date < $since) continue;
      $found++;
      echo date('d/m/Y H:i', $date) . '  ' . $row['tipo_reporte'] . ' en el #' . $row['codigo'] . '. Comprobar que no era para el #' . $pairs[(string) $row['codigo']] . '. Funcionario ' . $row['id_empleado'] . ".\n";
    }
  }
  echo ($found > 0 ? "\n" : '') . "Cambios por comprobar desde el " . date('d/m/Y', $since) . ": {$found}.\n";
} catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
