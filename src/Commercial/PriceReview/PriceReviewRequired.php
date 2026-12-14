<?php

declare(strict_types=1);

namespace SCM\Commercial\PriceReview;

/** El inmueble no se publica: su valor por m² se sale del rango y quedó (o sigue) en revisión. */
final class PriceReviewRequired extends \InvalidArgumentException
{
  /** @param array<string,mixed> $details Lo que ve quien publica (sin muestras): estado, valores por m² y variación de cada precio. */
  public function __construct(string $message, public readonly int $reviewId = 0, public readonly array $details = [])
  {
    parent::__construct($message);
  }
}
