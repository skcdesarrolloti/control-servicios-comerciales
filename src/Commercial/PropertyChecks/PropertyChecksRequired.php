<?php

declare(strict_types=1);

namespace SCM\Commercial\PropertyChecks;

/** El inmueble no se publica ni se actualiza todavía: hay datos por corregir o por confirmar. */
final class PropertyChecksRequired extends \InvalidArgumentException
{
  /** @param list<array<string,mixed>> $checks */
  public function __construct(string $message, public readonly array $checks)
  {
    parent::__construct($message);
  }
}
