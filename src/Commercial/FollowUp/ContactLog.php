<?php

declare(strict_types=1);

namespace SCM\Commercial\FollowUp;

/**
 * Gestión registrada: lo que el consultor/a hizo por fuera del panel (llamó, escribió por WhatsApp, atendió en la oficina) o
 * que no había oferta compatible. Queda como nota interna con un texto fijo, que TaskEventReader reconoce; el cliente no
 * la ve.
 */
final class ContactLog
{
  public const CHANNELS = ['Llamada', 'WhatsApp', 'Correo', 'Presencial'];
  /** Resultado => si el cliente respondió. */
  public const RESULTS = ['El cliente respondió' => true, 'No respondió' => false, 'Buzón o apagado' => false, 'Número errado' => false];
  public const MAX_DETAIL = 600;
  private const CONTACT = 'Gestión registrada: ';
  /** Así empieza la nota de «No hay oferta compatible» (DemandNeeds la busca). */
  public const NO_OFFER = 'Sin oferta compatible: ';

  /** @param array<string,mixed> $input canal, resultado, detalle */
  public static function contact(array $input): string
  {
    $channel = self::text($input, 'canal');
    $result = self::text($input, 'resultado');
    if (!in_array($channel, self::CHANNELS, true)) {
      throw new \InvalidArgumentException('Elige por dónde contactaste al cliente.');
    }
    if (!isset(self::RESULTS[$result])) {
      throw new \InvalidArgumentException('Elige el resultado del contacto.');
    }
    $detail = self::text($input, 'detalle');
    if (self::RESULTS[$result] && $detail === '') {
      throw new \InvalidArgumentException('Escribe qué respondió el cliente.');
    }
    return self::CONTACT . $channel . ' · ' . $result . '.' . ($detail !== '' ? ' ' . $detail : '');
  }

  /** @param array<string,mixed> $input detalle (qué busca y qué faltó) e informado (Si: ya se le avisó al cliente) */
  public static function noOffer(array $input): string
  {
    $detail = self::text($input, 'detalle');
    if (mb_strlen($detail) < 10) {
      throw new \InvalidArgumentException('Escribe qué busca el cliente y qué no encontraste: tipo, barrios y canon o precio máximo.');
    }
    if (self::text($input, 'informado') !== 'Si') {
      throw new \InvalidArgumentException('Avísale al cliente que no hay oferta compatible y confírmalo aquí.');
    }
    return self::NO_OFFER . $detail . ' (el cliente ya fue informado)';
  }

  /** @return array{respondio:bool,sin_oferta:bool}|null null si la nota no es una gestión registrada. */
  public static function parse(string $note): ?array
  {
    if (str_starts_with($note, self::NO_OFFER)) {
      return ['respondio' => false, 'sin_oferta' => true];
    }
    if (!str_starts_with($note, self::CONTACT) || preg_match('/^[^·]+ · ([^.]+)\./u', $note, $match) !== 1) {
      return null;
    }
    return ['respondio' => self::RESULTS[$match[1]] ?? false, 'sin_oferta' => false];
  }

  /** @param array<string,mixed> $input */
  private static function text(array $input, string $key): string
  {
    $value = is_scalar($input[$key] ?? null) ? (string) $input[$key] : '';
    return mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($value))), 0, self::MAX_DETAIL);
  }
}
