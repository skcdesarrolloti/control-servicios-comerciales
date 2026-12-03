<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;

/**
 * Las respuestas y tareas guardadas desde el panel viejo (formularios de WordPress / JetFormBuilder) llevan sus imágenes
 * como ID de adjunto de WordPress ("152964", "23766,23767" o una lista serializada de ID), no como URL. Este paso las
 * cambia por la URL del adjunto (wp_posts.guid) en una sola consulta, para que el historial las muestre igual que las
 * nuevas. Misma lógica que HistoryPresentationConcern::resolveHistoryAttachmentUrlFromId del panel inmobiliario.
 */
final class LegacyAttachmentIds
{
  /**
   * Cambia, en cada fila, los ID de adjunto del campo $field por una lista serializada de URL. Lo que no es ID (URL,
   * listas de URL) queda igual; un ID que ya no existe se descarta.
   * @param array<int,array<string,mixed>> $rows
   * @return array<int,array<string,mixed>>
   */
  public static function resolve(Database $db, array $rows, string $field): array
  {
    $idsByRow = [];
    $all = [];
    foreach ($rows as $index => $row) {
      $ids = self::ids($row[$field] ?? null);
      if ($ids !== null) {
        $idsByRow[$index] = $ids;
        foreach ($ids as $id) {
          $all[$id] = true;
        }
      }
    }
    if ($all === []) {
      return $rows;
    }
    $urls = self::urls($db, array_keys($all));
    foreach ($idsByRow as $index => $ids) {
      $list = [];
      foreach ($ids as $id) {
        if (isset($urls[$id])) {
          $list[] = $urls[$id];
        }
      }
      $rows[$index][$field] = $list === [] ? '' : serialize($list);
    }
    return $rows;
  }

  /**
   * Los ID de adjunto del valor, o null si no es una lista de ID (vacío, URL u otra cosa).
   * @param mixed $raw
   * @return list<int>|null
   */
  public static function ids($raw): ?array
  {
    if (is_array($raw)) {
      $items = $raw;
    } else {
      $value = trim((string) $raw);
      if ($value === '') {
        return null;
      }
      if (preg_match('/^[aObis]:/', $value)) {
        $decoded = @unserialize($value, ['allowed_classes' => false]);
        if (!is_array($decoded)) {
          return null;
        }
        $items = $decoded;
      } else {
        $items = explode(',', $value);
      }
    }
    $ids = [];
    foreach ($items as $item) {
      $item = is_scalar($item) ? trim((string) $item) : '';
      if ($item === '' || !ctype_digit($item) || (int) $item <= 0) {
        return null;
      }
      $ids[] = (int) $item;
    }
    return $ids === [] ? null : $ids;
  }

  /**
   * URL de cada adjunto de WordPress que exista, por ID.
   * @param list<int> $ids
   * @return array<int,string>
   */
  private static function urls(Database $db, array $ids): array
  {
    $out = [];
    try {
      foreach (array_chunk($ids, 500) as $chunk) {
        $rows = $db->getResults(
          'SELECT `ID`, `guid` FROM `' . $db->table('posts') . "` WHERE `post_type` = 'attachment' AND `ID` IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')',
          $chunk
        );
        foreach ($rows as $row) {
          $url = trim((string) ($row['guid'] ?? ''));
          if (filter_var($url, FILTER_VALIDATE_URL)) {
            $out[(int) $row['ID']] = $url;
          }
        }
      }
    } catch (\Throwable $exception) {
      error_log('[historial:adjuntos] ' . $exception->getMessage());
    }
    return $out;
  }
}
