<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;

/**
 * Inmobiliaria con la que el cliente o el propietario cerró el negocio, cuando se pierde con otra: al cerrar, desistir o
 * postergar una tarea con un motivo que lo dice («Vendió con otra inmobiliaria», «Arrendó con otro»…) y al despublicar un
 * inmueble como Arrendado o Vendido. Se elige del mismo catálogo de Añadir aviso y precaptación (jet_cct_inmobiliarias);
 * si no está, se escribe y queda en el catálogo, sin repetirse (sin distinguir tildes, mayúsculas ni espacios). Es
 * opcional: muchas veces la persona no lo dice.
 */
final class CompetitorAgencies
{
  public const TABLE = 'jet_cct_inmobiliarias';
  /** Columna de la tarea (jet_cct_tickets) y de la despublicación (jet_cct_despublicaciones). bin/add-competitor-agency-fields.php */
  public const COLUMN = 'inmobiliaria_competencia';
  public const MAX = 180;
  /**
   * Motivos que piden la inmobiliaria, sobre el texto en minúsculas y sin tildes (plain). El mismo patrón lo usa el
   * navegador (data-commercial-agency-pattern), así que debe valer igual en PHP y en JavaScript.
   */
  public const PATTERN = 'inmobiliari|agencia|\\b(con|por) otr[oa]s?\\b';

  /** Minúsculas, sin tildes y con un solo espacio entre palabras. */
  public static function plain(string $text): string
  {
    return strtr(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)), 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
  }

  /** Si el motivo dice que el negocio se hizo con otra inmobiliaria (y entonces se pregunta cuál). */
  public static function asked(string $reason): bool
  {
    return trim($reason) !== '' && preg_match('/' . self::PATTERN . '/u', self::plain($reason)) === 1;
  }

  /** @return list<string> Las inmobiliarias del catálogo, sin repetidas y en orden alfabético. */
  public static function names(Database $db): array
  {
    try {
      $rows = $db->getCol('SELECT inmobiliaria FROM `' . $db->table(self::TABLE) . '` ORDER BY _ID');
    } catch (\Throwable) {
      return [];
    }
    $out = [];
    foreach ($rows as $name) {
      $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
      if ($name !== '') $out[self::plain($name)] ??= $name;
    }
    ksort($out, SORT_STRING);
    return array_values($out);
  }

  /**
   * El nombre escrito o elegido, limpio (sin etiquetas ni espacios de más), sin tocar el catálogo: para validarlo antes de
   * una transacción y guardarlo con resolve() dentro de ella. Vacío si no se dijo.
   * @param mixed $value Un nombre o, desde una selección múltiple, una lista (se toma la primera).
   * @throws \InvalidArgumentException Si el nombre es demasiado largo.
   */
  public static function clean(mixed $value): string
  {
    if (is_array($value)) $value = reset($value);
    $name = is_scalar($value) ? trim((string) preg_replace('/\s+/u', ' ', strip_tags(stripslashes((string) $value)))) : '';
    if (mb_strlen($name, 'UTF-8') > self::MAX) throw new \InvalidArgumentException('El nombre de la inmobiliaria admite hasta ' . self::MAX . ' caracteres.');
    return $name;
  }

  /**
   * La inmobiliaria elegida, con el nombre del catálogo si ya está (sin importar tildes, mayúsculas ni espacios); si es
   * nueva, se agrega al catálogo para la próxima vez. Vacío si no se eligió ninguna (es opcional).
   * @param mixed $value Un nombre o, desde una selección múltiple, una lista (se toma la primera).
   * @throws \InvalidArgumentException Si el nombre es demasiado largo.
   */
  public static function resolve(Database $db, mixed $value, string $author): string
  {
    $name = self::clean($value);
    if ($name === '') return '';
    $key = self::plain($name);
    foreach (self::names($db) as $known) {
      if (self::plain($known) === $key) return $known;
    }
    $now = date('Y-m-d H:i:s');
    $db->insert($db->table(self::TABLE), ['inmobiliaria' => $name, 'cct_status' => 'publish', 'cct_author_id' => $author, 'cct_created' => $now, 'cct_modified' => $now]);
    return $name;
  }
}
