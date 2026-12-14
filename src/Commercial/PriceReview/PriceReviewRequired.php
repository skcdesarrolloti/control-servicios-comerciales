<?php

declare(strict_types=1);

namespace SCM\Commercial\PriceReview;

/** El inmueble no se publica: su valor por m² se sale del rango y quedó (o sigue) en revisión. */
final class PriceReviewRequired extends \InvalidArgumentException
{
  public function __construct(string $message, public readonly int $reviewId = 0)
  {
    parent::__construct($message);
  }
}
