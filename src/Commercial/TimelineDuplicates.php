<?php

declare(strict_types=1);

namespace SCM\Commercial;

/**
 * El flujo heredado del panel inmobiliario guarda Cerrar, Postergar, Activar y (hasta el 2026-12-03) Seguimiento dos
 * veces: en el historial del cliente (jet_cct_historial_del_ticket) y en seguimientos (jet_cct_seguimiento_ticket), con el
 * mismo texto y en el mismo segundo. La cronología muestra una sola entrada:
 * - Cerrar, Postergar y Activar («Tarea cerrada: …») le llegan al cliente: queda la respuesta.
 * - Un seguimiento es interno: queda el seguimiento, y la copia del historial tampoco sale en el enlace del cliente.
 * La entrada que queda toma los adjuntos de la que se oculta si no tiene los suyos.
 */
final class TimelineDuplicates
{
  /** Segundos de diferencia entre las dos copias de la misma acción. */
  private const WINDOW = 10;

  /** Lo que guardan Cerrar, Postergar y Activar (y sus versiones de antes, con «Ticket»). */
  public static function isStatusNotice(string $text): bool
  {
    return preg_match('/^\s*(?:<[^>]+>\s*)*(?:Tarea|Ticket)( administrativ[oa])? (cerrad|postergad|activad|reabiert)[oa]\s*:/iu', $text) === 1;
  }

  /**
   * Quita de la cronología del popup la copia repetida de cada acción.
   * @param array<int,array<string,mixed>> $timeline Entradas con type, message, _timestamp, image y documents.
   * @return array<int,array<string,mixed>>
   */
  public static function collapse(array $timeline): array
  {
    $replies = [];
    foreach ($timeline as $index => $entry) {
      if (($entry['type'] ?? '') === 'respuesta') {
        $replies[self::text($entry['message'] ?? '')][] = $index;
      }
    }
    $drop = [];
    foreach ($timeline as $index => $entry) {
      if (($entry['type'] ?? '') !== 'seguimiento') {
        continue;
      }
      $text = self::text($entry['message'] ?? '');
      foreach ($replies[$text] ?? [] as $replyIndex) {
        if (isset($drop[$replyIndex]) || abs((int) ($timeline[$replyIndex]['_timestamp'] ?? 0) - (int) ($entry['_timestamp'] ?? 0)) > self::WINDOW) {
          continue;
        }
        [$keep, $hide] = self::isStatusNotice((string) ($entry['message'] ?? '')) ? [$replyIndex, $index] : [$index, $replyIndex];
        foreach (['image', 'documents'] as $field) {
          if (trim((string) ($timeline[$keep][$field] ?? '')) === '' && trim((string) ($timeline[$hide][$field] ?? '')) !== '') {
            $timeline[$keep][$field] = $timeline[$hide][$field];
          }
        }
        $drop[$hide] = true;
        break;
      }
    }
    return array_values(array_diff_key($timeline, $drop));
  }

  /**
   * Respuestas del historial que son la copia de un seguimiento interno: no se muestran al cliente.
   * @param array<int,array<string,mixed>> $history Filas del historial (respuesta, fecha, cct_created).
   * @param array<int,array<string,mixed>> $followUps Filas de seguimientos (observacion, fecha, cct_created).
   * @return array<int,array<string,mixed>>
   */
  public static function withoutFollowUpCopies(array $history, array $followUps): array
  {
    $times = [];
    foreach ($followUps as $row) {
      $text = (string) ($row['observacion'] ?? '');
      if (!self::isStatusNotice($text)) {
        $times[self::text($text)][] = self::time($row);
      }
    }
    if ($times === []) {
      return $history;
    }
    return array_values(array_filter($history, static function (array $row) use ($times): bool {
      $time = self::time($row);
      foreach ($times[self::text($row['respuesta'] ?? '')] ?? [] as $followUpTime) {
        if (abs($followUpTime - $time) <= self::WINDOW) {
          return false;
        }
      }
      return true;
    }));
  }

  /**
   * Evidencia de un seguimiento: una URL, o una lista serializada con URL de imágenes y documentos
   * (['archivo' => url, 'nombre_archivo' => nombre]). Devuelve las imágenes y los documentos por separado, serializados
   * como los guarda el historial.
   * @return array{image:string,documents:string}
   */
  public static function splitEvidence(string $raw): array
  {
    $raw = trim($raw);
    if (!str_starts_with($raw, 'a:')) {
      return ['image' => $raw, 'documents' => ''];
    }
    $items = @unserialize($raw, ['allowed_classes' => false]);
    if (!is_array($items)) {
      return ['image' => $raw, 'documents' => ''];
    }
    $images = [];
    $documents = [];
    foreach ($items as $item) {
      if (is_array($item)) {
        $documents[] = $item;
      } elseif (is_scalar($item) && trim((string) $item) !== '') {
        $images[] = trim((string) $item);
      }
    }
    return ['image' => $images === [] ? '' : serialize($images), 'documents' => $documents === [] ? '' : serialize($documents)];
  }

  /** Mismo texto (sin etiquetas, espacios ni mayúsculas): las dos copias de una acción. */
  public static function sameText(string $a, string $b): bool
  {
    return self::text($a) === self::text($b);
  }

  /** Segundos máximos entre las dos copias de la misma acción. */
  public static function window(): int
  {
    return self::WINDOW;
  }

  /** @param mixed $text */
  private static function text($text): string
  {
    $plain = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $plain)), 'UTF-8');
  }

  /** @param array<string,mixed> $row */
  private static function time(array $row): int
  {
    $raw = trim((string) ($row['fecha'] ?? ''));
    return ctype_digit($raw) && (int) $raw > 0 ? (int) $raw : (int) (strtotime((string) ($row['cct_created'] ?? '')) ?: 0);
  }
}
