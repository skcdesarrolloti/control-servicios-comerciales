<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\PropertyChangeLog;
use SCM\Commercial\PropertyUpdateState;

/** Historial de precio y características del inmueble, y qué motivos renuevan el plazo de actualización. */
final class PropertyChangeLogTest extends TestCase
{
  public function testOnlyRealChangesCount(): void
  {
    $before = ['precio_arriendo' => '900.000', 'precio_venta' => '', 'habitaciones' => '3', 'amoblado' => serialize(['No']), 'area_privada' => '51,22', 'titulo' => 'A'];
    self::assertSame([], PropertyChangeLog::diff($before, ['precio_arriendo' => '900000', 'precio_venta' => '0', 'habitaciones' => 3, 'amoblado' => 'No', 'area_privada' => '51.22', 'titulo' => 'B']), 'El mismo valor escrito de otra forma no es un cambio.');
    $changes = PropertyChangeLog::diff($before, ['precio_arriendo' => '1.100.000', 'habitaciones' => '4']);
    self::assertSame(['precio_arriendo' => ['900000', '1100000'], 'habitaciones' => ['3', '4']], $changes);
    self::assertSame('Precio de arriendo: $ 900.000 → $ 1.100.000; Habitaciones: 3 → 4', PropertyChangeLog::describe($changes));
    self::assertSame('Precio de venta: sin dato → $ 300.000.000', PropertyChangeLog::describe(PropertyChangeLog::diff([], ['precio_venta' => '300000000'])));
  }

  public function testPhotosDoNotRenewTheUpdateTerm(): void
  {
    foreach (['Actualizacion de fotos', 'Fotos', 'Actualización de fotografías'] as $reason) self::assertFalse(PropertyUpdateState::renews($reason), $reason);
    foreach (['Actualizacion de precio', 'Actualizacion de caracteristicas', 'Actualizacion de informacion general', 'Actualizacion por llamada del propietario'] as $reason) self::assertTrue(PropertyUpdateState::renews($reason), $reason);
  }
}
