<?php

declare(strict_types=1);

namespace SCM\Commercial\Segments;

use SCM\Commercial\Tools\DemandMap;

/**
 * Lo que entrega Reportes para los segmentos (reportes/mercadeo/red-referidos/segmentos): qué se puede pedir en una regla y cuántas
 * personas la cumplen. El panel no cuenta nada ni recibe nombres o teléfonos: solo totales.
 */
final class SegmentSource
{
  private const ROUTE = 'reportes/mercadeo/red-referidos/segmentos/';

  /** @var array<string,mixed>|null */
  private ?array $catalog = null;

  /** @param \Closure(array<string,scalar>):array{0:int,1:?array<string,mixed>} $fetch */
  public function __construct(private \Closure $fetch) {}

  public static function remote(): self
  {
    return new self(static fn(array $params): array => DemandMap::request($params));
  }

  /** @return array{version:int,segmentos:list<array<string,mixed>>,opciones:array<string,list<array{valor:string,nombre:string}>>} */
  public function catalog(): array
  {
    if ($this->catalog !== null) return $this->catalog;
    $response = $this->ask('catalogo', []);
    return $this->catalog = ['version' => (int) $response['version_catalogo'], 'segmentos' => (array) ($response['segmentos'] ?? []), 'opciones' => (array) ($response['opciones'] ?? [])];
  }

  /**
   * Cuántas personas cumplen la regla, calculado ahora.
   * @param array<string,string> $rule @return array<string,mixed>
   * @throws \InvalidArgumentException Si la regla no sirve, con el motivo.
   * @throws \RuntimeException Si Reportes no respondió.
   */
  public function query(array $rule, int $catalog): array
  {
    return $this->ask('consulta', $rule + ['version_catalogo' => $catalog]);
  }

  /** @param array<string,scalar> $params @return array<string,mixed> */
  private function ask(string $what, array $params): array
  {
    [$status, $response] = ($this->fetch)(['route' => self::ROUTE . $what, 'rol' => 'gerencia'] + $params);
    $message = is_string($response['message'] ?? null) ? $response['message'] : '';
    if (in_array($status, [400, 409], true) && $message !== '') throw new \InvalidArgumentException($message);
    if ($status === 404) throw new \RuntimeException('Reportes todavía no tiene esta consulta: falta subir su backend.');
    if ($status === 401 || $status === 403) throw new \RuntimeException('Reportes no reconoce al panel: falta REPORTES_API_TOKEN.');
    if ($status !== 200 || $response === null || empty($response['success'])) throw new \RuntimeException('Reportes no respondió. Intenta de nuevo en unos minutos.');
    return $response;
  }
}
