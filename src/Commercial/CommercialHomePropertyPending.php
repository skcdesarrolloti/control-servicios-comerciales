<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Commercial\PriceReview\CommercialPriceReview;
use SCM\Commercial\PriceReview\PriceReviewRepository;
use SCM\Core\Auth;
use SCM\Core\Database;

/**
 * Pendientes de Inmuebles para los popups del Inicio: Pendientes por publicar, Negocio desistido, Solicitudes del
 * propietario y Precios atípicos por m². Cada uno sale con el permiso de su subpestaña: con Inmuebles de todo el equipo
 * (en precios atípicos, también quien los revisa) son los del equipo; si no, solo los de la persona.
 */
final class CommercialHomePropertyPending
{
  /** Subpestañas de Inmuebles con popup, en el orden en que se abren. */
  public const KEYS = ['pendientes', 'negocio_desistido', 'solicitudes_propietario', 'precios_atipicos'];

  public function __construct(private Database $db, private CommercialAccessPolicy $policy) {}

  /** @return array<string,array{rows:list<array<string,string>>,total:int,people:list<array{nombre:string,total:int}>,team:bool,employee:string}> Solo los que tienen algo pendiente. */
  public function all(): array
  {
    $out = [];
    foreach (self::KEYS as $key) {
      if (!$this->policy->canSubview('inmuebles', $key)) continue;
      try {
        $pending = $this->pending($key);
      } catch (\Throwable $error) {
        // Un aviso que no se puede calcular no debe tumbar el Inicio ni los demás.
        error_log('[commercial-home] ' . $key . ': ' . $error->getMessage());
        continue;
      }
      if ($pending['total'] > 0) $out[$key] = $pending;
    }
    return $out;
  }

  /** @return array{rows:list<array<string,string>>,total:int,people:list<array{nombre:string,total:int}>,team:bool,employee:string} */
  private function pending(string $key): array
  {
    $team = $this->policy->canSeeAll('inmuebles');
    $total = null;
    if ($key === 'solicitudes_propietario') {
      $listing = (new CommercialOwnerRequests($this->db))->listing([], $team);
      $total = $listing['counts']['pendientes'];
      $rows = array_map(static fn(array $row): array => self::row($row['id_inmueble'] ?? '', $row['inmueble_tipo'] ?? '', $row['inmueble_barrio'] ?? '', $row['consultor_nombre'] ?? '',
        CommercialOwnerRequests::TYPES[CommercialOwnerRequests::type($row)] . (trim((string) ($row['propietario_nombre'] ?? '')) !== '' ? ' · ' . trim((string) $row['propietario_nombre']) : '')), $listing['rows']);
    } elseif ($key === 'precios_atipicos') {
      $scope = CommercialPriceReview::scopeFor($this->policy);
      $team = $scope === null;
      $reviews = new PriceReviewRepository($this->db);
      $total = $reviews->counts($scope)[PriceReviewRepository::PENDING];
      $rows = array_map(static function (array $row): array {
        $change = (float) ($row['variacion'] ?? 0);
        return self::row($row['codigo'] ?? '', $row['tipo'] ?? '', $row['barrio'] ?? '', $row['nombre_consultor'] ?? '', ($change > 0 ? '+' : '') . number_format($change, 1, ',', '.') . ' % frente al promedio · desde el ' . substr((string) ($row['creado'] ?? ''), 0, 10));
      }, $reviews->search(PriceReviewRepository::PENDING, $scope));
    } else {
      $rows = array_map(static fn(array $row): array => self::row($row['codigo'] ?? '', $row['tipo_inmueble'] ?? '', $row['barrio'] ?? '', $row['funcionario_nombre'] ?? '',
        trim((string) ($row['motivo'] ?? '')) ?: (trim((string) ($row['tipo_inmueble'] ?? '')) === '' ? 'Código adelantado: falta su información' : trim((string) ($row['estado'] ?? '')))), (new CommercialPropertiesRepository($this->db))->homePending($key, $team));
    }
    $people = [];
    foreach ($rows as $row) $people[$row['funcionario']] = ($people[$row['funcionario']] ?? 0) + 1;
    arsort($people);
    return [
      'rows' => $rows, 'total' => (int) ($total ?? count($rows)), 'team' => $team, 'employee' => trim(Auth::employeeId()),
      'people' => array_map(static fn($name, int $count): array => ['nombre' => (string) $name, 'total' => $count], array_keys($people), array_values($people)),
    ];
  }

  /** @return array{codigo:string,inmueble:string,funcionario:string,detalle:string} */
  private static function row(mixed $code, mixed $type, mixed $zone, mixed $person, string $detail): array
  {
    return ['codigo' => trim((string) $code), 'inmueble' => implode(' · ', array_filter([trim((string) $type), trim((string) $zone)], static fn(string $part): bool => $part !== '')),
      'funcionario' => trim((string) $person) ?: 'Sin consultor/a', 'detalle' => $detail];
  }
}
