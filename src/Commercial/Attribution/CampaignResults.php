<?php

declare(strict_types=1);

namespace SCM\Commercial\Attribution;

use SCM\Commercial\Tools\DemandMap;

/** Los resultados de las campañas como los entrega Reportes (reportes/mercadeo/campanas). El panel no los vuelve a calcular. */
final class CampaignResults
{
  /** @param \Closure(array<string,scalar>):array{0:int,1:?array<string,mixed>} $fetch */
  public function __construct(private \Closure $fetch) {}

  public static function remote(): self
  {
    return new self(static fn(array $params): array => DemandMap::request($params));
  }

  /** @param array<string,mixed> $input anio, mes, linea, publico y campana @return array<string,mixed> */
  public function load(array $input): array
  {
    $year = (int) AttributionInput::text($input, 'anio', 4);
    if ($year < 2024 || $year > 2100) throw new \InvalidArgumentException('Elige un año válido.');
    $month = (int) AttributionInput::text($input, 'mes', 2);
    $params = ['route' => 'reportes/mercadeo/campanas', 'rol' => 'gerencia', 'year' => $year, 'month_from' => $month >= 1 && $month <= 12 ? $month : 1, 'month_to' => $month >= 1 && $month <= 12 ? $month : 12];
    foreach (['linea' => ['arriendo' => '', 'venta' => ''], 'publico' => MarketingCampaigns::AUDIENCES] as $key => $allowed) if (isset($allowed[AttributionInput::text($input, $key, 20)])) $params[$key] = AttributionInput::text($input, $key, 20);
    if (preg_match('/^CMP-\d{4,}$/', AttributionInput::text($input, 'campana', 20)) === 1) $params['campana'] = AttributionInput::text($input, 'campana', 20);
    [$status, $response] = ($this->fetch)($params);
    if ($status === 404) throw new \RuntimeException('Reportes todavía no tiene esta consulta: falta subir su backend.');
    if ($status !== 200 || $response === null || empty($response['success'])) throw new \RuntimeException('Reportes no entregó los resultados. Intenta de nuevo en unos minutos.');
    return $response;
  }
}
