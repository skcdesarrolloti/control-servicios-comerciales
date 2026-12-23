<?php

declare(strict_types=1);

namespace SCM\Commercial\OwnerNotices;

use SCM\Commercial\Closures\ReasonCategories;
use SCM\Commercial\CommercialPropertyMediaService;
use SCM\Commercial\PriceReview\CommercialPriceReview;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Arma el informe de promoción de un inmueble (OwnerReport): las cifras vienen de Reportes y aquí se agrega lo que solo sabe
 * el panel, que son el precio por m² frente a los parecidos (el mismo cálculo de Precios atípicos), las fotos y el video, y
 * por qué no se concretaron los negocios.
 */
final class OwnerReportBuilder
{
  public function __construct(private Database $db, private Settings $settings, private OwnerReportSource $source) {}

  public static function remote(Database $db, Settings $settings): self
  {
    return new self($db, $settings, OwnerReportSource::remote());
  }

  /**
   * Trae el corte; hay que llamarlo antes de escribirle a nadie.
   * @throws \RuntimeException Si no hay con qué informar.
   */
  public function ready(int $now): void
  {
    $this->source->load($now);
  }

  /** @return array<string,mixed>|null null si Reportes no tiene ese inmueble. */
  public function build(string $code, int $now): ?array
  {
    $cut = $this->source->load($now);
    $unit = $cut['inmuebles'][$code] ?? null;
    if ($unit === null) return null;
    $similar = [];
    foreach ($cut['inmuebles'] as $other => $row) {
      if ((string) $other === $code || $row['tipo'] !== $unit['tipo'] || $row['modalidad'] !== $unit['modalidad'] || empty($row['inicio_ciclo'])) continue;
      $similar[] = max(0, intdiv($now - (int) strtotime($row['inicio_ciclo'] . ' 00:00:00'), 86400));
    }
    return OwnerReport::compose($unit, $similar, $this->prices($code), $this->ad($code), $this->losses($code, (string) ($unit['desde'] ?? '')), $cut['corte'], $now, OwnerReportReviews::days($this->settings));
  }

  /** @return list<array{modo:string,m2:float,promedio:float,n:int,zona:string}> */
  private function prices(string $code): array
  {
    try {
      $review = new CommercialPriceReview($this->db, $this->settings);
      $property = $review->property((int) $code);
      $out = [];
      foreach ($property === null ? [] : $review->evaluate($property, $code)['modes'] as $mode) {
        if ($mode['enough']) $out[] = ['modo' => (string) $mode['modo'], 'm2' => (float) $mode['m2'], 'promedio' => (float) $mode['stats']['mean'], 'n' => (int) $mode['stats']['n'], 'zona' => (string) $mode['scope']];
      }
      return $out;
    } catch (\Throwable $exception) {
      error_log('[informe-propietario:precio] ' . $exception->getMessage());
      return [];
    }
  }

  /** @return array{fotos:?int,video:bool} */
  private function ad(string $code): array
  {
    try {
      $meta = [];
      foreach ($this->db->getResults('SELECT `meta_key`, `meta_value` FROM `' . $this->db->table('postmeta') . "` WHERE `post_id` = ? AND `meta_key` IN ('galeria-del-inmueble', 'galeria', 'video_del_inmueble') ORDER BY `meta_id`", [(int) $code]) as $row) $meta[$row['meta_key']] = trim((string) $row['meta_value']);
      return ['fotos' => count(CommercialPropertyMediaService::ids(($meta['galeria-del-inmueble'] ?? '') ?: ($meta['galeria'] ?? ''))), 'video' => ($meta['video_del_inmueble'] ?? '') !== ''];
    } catch (\Throwable $exception) {
      error_log('[informe-propietario:anuncio] ' . $exception->getMessage());
      return ['fotos' => null, 'video' => true];
    }
  }

  /** Por qué no se concretó lo que preguntaron por este inmueble en el período. @return array<string,int> categoría => tareas */
  private function losses(string $code, string $from): array
  {
    if ($from === '') return [];
    try {
      $chosen = ReasonCategories::chosen($this->settings);
      $out = [];
      foreach ($this->db->getResults('SELECT `estado_comercial`, `motivo_cierre` FROM `' . $this->db->table('jet_cct_tickets') . "` WHERE TRIM(CAST(`id_inmueble` AS CHAR)) = ? AND `tema_ayuda` IN ('Arriendo', 'Venta') AND `estado_comercial` IN ('Desistido', 'Rechazado', 'Finalizado') AND TRIM(COALESCE(`motivo_cierre`, '')) <> '' AND `cct_created` >= ?", [$code, $from . ' 00:00:00']) as $row) {
        $category = ReasonCategories::of($row['estado_comercial'] === 'Desistido' ? 'desistimiento' : 'cierre', (string) $row['motivo_cierre'], $chosen);
        $out[$category] = ($out[$category] ?? 0) + 1;
      }
      return $out;
    } catch (\Throwable $exception) {
      error_log('[informe-propietario:motivos] ' . $exception->getMessage());
      return [];
    }
  }
}
