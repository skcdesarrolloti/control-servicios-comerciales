<?php
declare(strict_types=1);
namespace SCM\Views;

final class CommercialPropertyIcons
{
  public static function name(string $label): string
  {
    static $map;
    $map ??= json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/forms/property-feature-icons.json'), true, 512, JSON_THROW_ON_ERROR);
    $key = strtr(mb_strtolower(trim(strip_tags($label))), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
    if (isset($map[$key])) return $map[$key];
    // Tipo de apartamento.
    if (str_contains($key, 'duplex')) return 'fa-stairs';
    if (str_contains($key, 'loft')) return 'fa-couch';
    if (str_contains($key, 'penthouse') || str_contains($key, 'pent house')) return 'fa-crown';
    // Tipo de oferta y destinación (tarjetas con ícono como el tipo de inmueble): arriendo y venta juntos primero.
    if (str_contains($key, 'arriendo') && str_contains($key, 'venta')) return 'fa-arrow-right-arrow-left';
    foreach (['arriendo'=>'fa-key','venta'=>'fa-tag','vivienda'=>'fa-house-chimney','habitacional'=>'fa-house-chimney','comerci'=>'fa-shop','industri'=>'fa-industry','mixt'=>'fa-layer-group',
      'consultorio'=>'fa-stethoscope','hotel'=>'fa-hotel','turistic'=>'fa-umbrella-beach','agro'=>'fa-tractor','rural'=>'fa-tractor','institucional'=>'fa-landmark','parqueadero'=>'fa-square-parking'] as $word => $icon) {
      if (str_contains($key, $word)) return $icon;
    }
    return match ($key) { 'si','sí'=>'fa-check','no'=>'fa-minus','casa'=>'fa-house','apartamento','apartaestudio'=>'fa-building','bodega'=>'fa-warehouse','lote'=>'fa-map','oficina'=>'fa-briefcase','local'=>'fa-store',default=>'fa-circle-check' };
  }
}
