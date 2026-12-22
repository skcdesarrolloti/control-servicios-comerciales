<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;

/**
 * En qué portales está publicado cada inmueble, según el panel de portales (portales-sucasa: property_sync_statuses y
 * la lectura diaria portal_catalog_listings, en la misma base). Un destacado solo se puede activar donde el inmueble está publicado. Si
 * las tablas no se pueden leer, no se sabe: nada se filtra ni se cancela por esto.
 */
final class CommercialPortalListings
{
  /** Portal de cada cupo (integrations.slug). */
  public const SLUGS = ['mercado_libre_destacados' => 'mercadolibre', 'proppit_promocionados' => 'proppit', 'ciencuadras_ascendidos' => 'ciencuadras', 'ciencuadras_destacados' => 'ciencuadras', 'finca_raiz_silver' => 'fincaraiz', 'finca_raiz_gold' => 'fincaraiz', 'finca_raiz_black' => 'fincaraiz'];
  private const NAMES = ['mercadolibre' => 'Mercado Libre', 'proppit' => 'Proppit', 'ciencuadras' => 'Ciencuadras', 'fincaraiz' => 'Finca Raíz'];

  /** @var array<string,array<string,string>>|null slug => código => enlace del anuncio ('' si el portal no lo informa) */
  private ?array $published = null;

  public function __construct(private Database $db)
  {
  }

  /** true o false si se sabe; null si no se pudo leer o ese portal no tiene ninguno publicado. */
  public function isPublished(string $code, string $portal): ?bool
  {
    $codes = $this->published()[self::SLUGS[$portal] ?? ''] ?? [];
    return $codes === [] ? null : isset($codes[trim($code)]);
  }

  /** Enlace del anuncio en el portal, o vacío. */
  public function url(string $code, string $portal): string
  {
    $url = $this->published()[self::SLUGS[$portal] ?? ''][trim($code)] ?? '';
    return preg_match('#^https://#', $url) === 1 ? $url : '';
  }

  /** Nombre del portal de un cupo: «Finca Raíz» para Silver, Gold y Black. */
  public static function portalName(string $portal): string
  {
    return self::NAMES[self::SLUGS[$portal] ?? ''] ?? $portal;
  }

  /** @return array<string,array<string,string>> */
  private function published(): array
  {
    if ($this->published === null) {
      $this->published = [];
      // Vale por cualquiera de los dos: lo que publicó el panel (también mientras se actualiza) o lo que se vio publicado
      // en la última lectura del portal.
      foreach ([
        "SELECT g.`slug`, p.`code`, MAX(COALESCE(s.`external_url`, '')) AS url FROM `property_sync_statuses` s INNER JOIN `integrations` g ON g.`id` = s.`integration_id` INNER JOIN `properties` p ON p.`id` = s.`property_id` WHERE s.`environment` = 'production' AND (s.`sync_status` = 'synced' OR (s.`sync_status` IN ('pending', 'syncing') AND COALESCE(s.`external_id`, '') <> '')) GROUP BY g.`slug`, p.`code`",
        "SELECT `portal` AS slug, `code`, MAX(COALESCE(`url`, '')) AS url FROM `portal_catalog_listings` WHERE `environment` = 'production' AND `active` = 1 AND `code` IS NOT NULL GROUP BY `portal`, `code`",
      ] as $sql) {
        try {
          foreach ($this->db->getResults($sql) as $row) {
            $code = trim((string) $row['code']);
            $this->published[(string) $row['slug']][$code] = trim((string) ($row['url'] ?? '')) ?: ($this->published[(string) $row['slug']][$code] ?? '');
          }
        } catch (\Throwable $error) {
          error_log('[commercial-destacados] publicados en portales: ' . $error->getMessage());
        }
      }
    }
    return $this->published;
  }
}
