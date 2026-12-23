<?php

declare(strict_types=1);

namespace SCM\Commercial\MarketSamples;

use SCM\Commercial\Tools\PropertyMapService;

/**
 * De dónde salen las muestras externas del valor por m² y cómo se lee cada sitio. La idea de los lectores viene de
 * gestion-avaluatoria (MetrocuadradoResultsParser y la captura de comparables), ampliada a más tipos y al arriendo.
 *
 * Se leen solas las fuentes que lo permiten (revisado el 23/12/2026). Fincaraíz y Ciencuadras prohíben el scraping en sus
 * términos, y Properati y Mercado Libre no dejan leer: de esos solo se arma el enlace para que la persona los abra. No
 * agregar un lector para ellos sin permiso escrito del portal.
 */
final class MarketSampleSources
{
  public const READ = ['metrocuadrado' => 'Metrocuadrado', 'araujo' => 'Araújo & Segovia', 'asesorar' => 'Asesorar', 'acr' => 'ACR Inmobiliaria', 'inverfin' => 'Inverfin'];
  private const HOSTS = ['metrocuadrado' => 'www.metrocuadrado.com', 'araujo' => 'www.araujoysegovia.com', 'asesorar' => 'asesorarinmobiliaria.com', 'acr' => 'acrinmobiliaria.com', 'inverfin' => 'inmobiliariainverfin.com'];
  /** Sitios de los que no se guardan datos, ni a mano: solo se abren. */
  public const LINK_ONLY = ['ciencuadras.com' => 'Ciencuadras', 'properati.com.co' => 'Properati', 'mercadolibre.com.co' => 'Mercado Libre'];
  /** Tipo del panel => cómo lo escribe cada sitio en su dirección. */
  private const SLUGS = [
    'metrocuadrado' => ['Apartamento' => 'apartamentos', 'Casa' => 'casas', 'Local' => 'locales', 'Oficina' => 'oficinas', 'Lote' => 'lotes', 'Bodega' => 'bodegas', 'Consultorio' => 'consultorios', 'Finca' => 'fincas'],
    'araujo' => ['Apartamento' => 'apartamentos', 'Casa' => 'casas', 'Local' => 'locales', 'Oficina' => 'oficinas'],
    'acr' => ['Apartamento' => 'apartamentos', 'Casa' => 'casas', 'Oficina' => 'oficinas', 'Bodega' => 'bodegas', 'Edificio' => 'edificios'],
    'fincaraiz' => ['Apartamento' => 'apartamentos', 'Apartaestudio' => 'apartaestudios', 'Casa' => 'casas', 'Local' => 'locales', 'Oficina' => 'oficinas', 'Lote' => 'lotes', 'Bodega' => 'bodegas', 'Consultorio' => 'consultorios', 'Finca' => 'fincas'],
    'ciencuadras' => ['Apartamento' => 'apartamento', 'Casa' => 'casa', 'Local' => 'local', 'Oficina' => 'oficina', 'Lote' => 'lote', 'Bodega' => 'bodega', 'Consultorio' => 'consultorio'],
  ];
  private const TYPES = ['apartamento' => 'Apartamento', 'apartaestudio' => 'Apartaestudio', 'casa' => 'Casa', 'local' => 'Local', 'local comercial' => 'Local', 'oficina' => 'Oficina', 'lote' => 'Lote', 'bodega' => 'Bodega', 'consultorio' => 'Consultorio', 'finca' => 'Finca', 'edificio' => 'Edificio'];
  private const ASESORAR_PAGES = 3;
  private const INVERFIN_PAGES = 4;
  private const MAX_ROWS = 200;

  /** Nombre del tipo como se guarda en las muestras («Local comercial» y «Local» son el mismo); '' si no se busca fuera. */
  public static function type(string $type): string
  {
    return self::TYPES[PropertyMapService::normalize($type)] ?? '';
  }

  public static function allowed(string $url): bool
  {
    return parse_url($url, PHP_URL_SCHEME) === 'https' && in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), self::HOSTS, true);
  }

  public static function slug(string $barrio): string
  {
    $slug = str_replace(' ', '-', PropertyMapService::normalize($barrio));
    return ['castillo-grande' => 'castillogrande', 'boca-grande' => 'bocagrande'][$slug] ?? $slug;
  }

  /**
   * Páginas que hay que leer de cada fuente para ese tipo, modalidad y barrio. Una fuente que no maneja ese caso no sale.
   * @return array<string,list<string>> fuente => direcciones
   */
  public static function pages(string $type, string $mode, string $barrio): array
  {
    $type = self::type($type);
    $slug = self::slug($barrio);
    if ($type === '' || strlen($slug) < 3 || !in_array($mode, ['Venta', 'Arriendo'], true)) return [];
    $sale = $mode === 'Venta';
    $out = [];
    if (isset(self::SLUGS['metrocuadrado'][$type])) $out['metrocuadrado'] = ['https://www.metrocuadrado.com/' . self::SLUGS['metrocuadrado'][$type] . '/' . strtolower($mode) . '/cartagena-de-indias/' . $slug . '/'];
    if (isset(self::SLUGS['araujo'][$type])) $out['araujo'] = ['https://www.araujoysegovia.com/' . ($sale ? 'ventas' : 'arriendos') . '/cartagena/' . self::SLUGS['araujo'][$type] . '/' . $slug . '/'];
    $out['asesorar'] = array_map(static fn(int $page): string => 'https://asesorarinmobiliaria.com/inmuebles/n/' . $slug . '/' . ($page > 1 ? '?pagina=' . $page : ''), range(1, self::ASESORAR_PAGES));
    if ($sale && isset(self::SLUGS['acr'][$type])) $out['acr'] = ['https://acrinmobiliaria.com/' . self::SLUGS['acr'][$type] . '-en-venta-en-' . $slug . '-cartagena.asp'];
    if ($sale) $out['inverfin'] = array_map(static fn(int $page): string => 'https://inmobiliariainverfin.com/ventas/' . ($page > 1 ? '?simi_pag=' . $page : ''), range(1, self::INVERFIN_PAGES));
    return $out;
  }

  /** @return list<array{nombre:string,url:string,nota:string}> Portales que abre la persona. */
  public static function links(string $type, string $mode, string $barrio): array
  {
    $known = self::type($type);
    $slug = self::slug($barrio);
    if ($known === '' || $slug === '') return [];
    $operation = strtolower($mode);
    $google = static fn(string $domain): string => 'https://www.google.com/search?q=' . rawurlencode('site:' . $domain . ' ' . mb_strtolower($known) . ' en ' . $operation . ' ' . $barrio . ' Cartagena');
    $fincaraiz = self::SLUGS['fincaraiz'][$known] ?? '';
    $ciencuadras = self::SLUGS['ciencuadras'][$known] ?? '';
    return [
      ['nombre' => 'Fincaraíz', 'url' => $fincaraiz !== '' ? 'https://www.fincaraiz.com.co/' . $operation . '/' . $fincaraiz . '/' . $slug . '/cartagena' : $google('fincaraiz.com.co'), 'nota' => 'Sus términos no permiten lectura automática. Abre el portal y agrega a mano la que sirva.'],
      ['nombre' => 'Ciencuadras', 'url' => $ciencuadras !== '' ? 'https://www.ciencuadras.com/' . $operation . '/' . $ciencuadras . '/cartagena/' . $slug : $google('ciencuadras.com'), 'nota' => 'Solo para mirar: sus términos no permiten guardar sus datos.'],
      ['nombre' => 'Properati', 'url' => $google('properati.com.co'), 'nota' => 'Solo para mirar: el portal no permite lectura.'],
      ['nombre' => 'Mercado Libre', 'url' => $google('mercadolibre.com.co'), 'nota' => 'Solo para mirar: el portal no permite lectura.'],
    ];
  }

  /**
   * Avisos de una página, con lo que dice cada uno. Lo que el sitio no publica queda vacío o null.
   * @return list<array<string,mixed>>
   * @throws \RuntimeException Si el sitio cambió de formato y ya no se reconoce.
   */
  public static function parse(string $source, string $html): array
  {
    $rows = match ($source) {
      'metrocuadrado' => self::metrocuadrado($html),
      'araujo' => self::araujo($html),
      'asesorar' => self::asesorar($html),
      'acr' => self::acr($html),
      'inverfin' => self::inverfin($html),
      default => throw new \LogicException('Fuente sin lector: ' . $source),
    };
    $out = [];
    foreach ($rows as $row) {
      // Sin precio, área, barrio o tipo no sirve para comparar.
      if ($row['tipo'] === '' || $row['modo'] === '' || $row['barrio'] === '' || $row['precio'] <= 0 || $row['area'] <= 0) continue;
      $out[$row['enlace'] . '|' . $row['modo']] = $row;
      if (count($out) >= self::MAX_ROWS) break;
    }
    return array_values($out);
  }

  /** @return list<array<string,mixed>> */
  private static function metrocuadrado(string $html): array
  {
    $payload = '';
    foreach (self::dom($html)->query('//script') ?: [] as $script) {
      if (!preg_match('/^self\.__next_f\.push\((\[.*\])\)\s*;?$/s', trim((string) $script->textContent), $match)) continue;
      $chunk = json_decode($match[1], true, 64);
      if (is_array($chunk) && ($chunk[0] ?? null) === 1 && is_string($chunk[1] ?? null)) $payload .= $chunk[1];
    }
    $results = null;
    foreach (explode("\n", $payload) as $line) {
      $colon = strpos($line, ':');
      if ($colon === false || !str_contains($line, 'initialResults')) continue;
      $data = json_decode(substr($line, $colon + 1), true, 64);
      if (is_array($data) && ($results = self::find($data, 'initialResults')) !== null) break;
    }
    if (!is_array($results['results'] ?? null)) throw new \RuntimeException('Metrocuadrado cambió su formato.');
    $rows = [];
    foreach ($results['results'] as $item) {
      if (!is_array($item) || !preg_match('~^/inmueble/[a-z0-9-]+/[0-9A-Za-z-]+$~D', (string) ($item['link'] ?? ''))) continue;
      if (PropertyMapService::normalize((string) ($item['mciudad']['nombre'] ?? '')) !== 'cartagena de indias') continue;
      $mode = ['venta' => 'Venta', 'arriendo' => 'Arriendo'][mb_strtolower((string) ($item['mtiponegocio'] ?? ''))] ?? '';
      // El barrio común es el que ve quien busca; el otro, a veces, es un sector catastral de otra zona.
      $barrio = self::text($item['mnombrecomunbarrio'] ?? '');
      if (SampleRules::barrioKey($barrio) === '') $barrio = '';
      $rows[] = self::row('metrocuadrado', 'https://www.metrocuadrado.com' . $item['link'], self::text($item['title'] ?? ''), (string) ($item['mtipoinmueble']['nombre'] ?? ''), $mode, $barrio,
        self::number($item[$mode === 'Venta' ? 'mvalorventa' : 'mvalorarriendo'] ?? null), self::number($item['marea'] ?? null), [
          'administracion' => is_numeric($item['data']['mvaloradministracion'] ?? null) && (float) $item['data']['mvaloradministracion'] > 0 ? (float) $item['data']['mvaloradministracion'] : null,
          'habitaciones' => self::text($item['mnrocuartos'] ?? ''), 'banos' => self::text($item['mnrobanos'] ?? ''), 'parqueaderos' => self::text($item['mnrogarajes'] ?? ''),
          'amoblado' => self::furnished(self::text($item['title'] ?? '') . ' ' . self::text($item['comment'] ?? '', 4000)),
        ]);
    }
    return $rows;
  }

  /** @return list<array<string,mixed>> */
  private static function araujo(string $html): array
  {
    $dom = self::dom($html);
    $rows = [];
    foreach ($dom->query('//article[@data-property-card]') ?: [] as $card) {
      $text = self::cardText($dom, $card, 2000);
      $title = self::text($dom->evaluate('string(.//h2)', $card));
      $path = (string) $dom->evaluate('string(.//a/@href)', $card);
      if (!preg_match('~^/inmuebles/[a-z0-9-]+-cartagena-[a-z0-9-]+/$~D', $path) || !preg_match('/^(.+?) en (Venta|Arriendo) (.+)$/u', $title, $match)) continue;
      $rows[] = self::row('araujo', 'https://www.araujoysegovia.com' . $path, $title, $match[1], $match[2], $match[3], self::money($text), self::meters($text), ['amoblado' => self::furnished($text)]);
    }
    return $rows;
  }

  /** @return list<array<string,mixed>> */
  private static function asesorar(string $html): array
  {
    $dom = self::dom($html);
    $rows = [];
    foreach ($dom->query('//*[@itemprop="price"]/ancestor::div[contains(concat(" ", normalize-space(@class), " "), " card-body ")][1]') ?: [] as $card) {
      $name = self::text($dom->evaluate('string(.//h2[@itemprop="name"])', $card));
      $link = strtok((string) $dom->evaluate('string(.//a[contains(@href, "/inmueble/")]/@href)', $card), '?') ?: '';
      $city = PropertyMapService::normalize((string) $dom->evaluate('string(.//meta[@itemprop="addressLocality"]/@content)', $card));
      if (!str_starts_with($link, 'https://asesorarinmobiliaria.com/inmueble/') || !str_starts_with($city, 'cartagena') || !preg_match('/^(\S+(?: comercial)?) en .+ en (Venta|Arriendo)$/iu', $name, $match)) continue;
      $area = (string) $dom->evaluate('string(.//*[@itemprop="floorSize"][starts-with(@title, "Área")]/@content)', $card);
      $text = self::cardText($dom, $card, 4000);
      $rows[] = self::row('asesorar', $link, $name, $match[1], ucfirst(mb_strtolower($match[2])), self::text($dom->evaluate('string(.//meta[@itemprop="addressSubLocality"]/@content)', $card)),
        self::decimal((string) $dom->evaluate('string(.//*[@itemprop="price"]/@content)', $card)), self::decimal($area), [
          'administracion' => preg_match('/\+\s*\$\s*([\d.]+)\s*Administraci/iu', $text, $admin) ? (float) str_replace('.', '', $admin[1]) : null,
          'amoblado' => self::furnished($text),
        ]);
    }
    return $rows;
  }

  /** @return list<array<string,mixed>> */
  private static function acr(string $html): array
  {
    $dom = self::dom($html);
    $rows = [];
    foreach ($dom->query('//table[contains(concat(" ", normalize-space(@class), " "), " x ")]') ?: [] as $card) {
      $link = (string) $dom->evaluate('string(.//a[contains(@href, "-cartagena-colombia-")]/@href)', $card);
      if (!preg_match('~^https://acrinmobiliaria\.com/([a-z]+)-en-venta-en-([a-z0-9-]+)-cartagena-colombia-\d+\.asp$~D', $link, $match)) continue;
      $text = self::cardText($dom, $card, 2000);
      $built = preg_match('/área\.c\s*:\s*([\d.,]+)\s*m2/iu', $text, $area) ? self::decimal($area[1]) : 0.0;
      $price = self::text($dom->evaluate('string(.//td[contains(@title, "pesos colombianos")])', $card));
      $rows[] = self::row('acr', $link, ucfirst($match[1]) . ' en venta en ' . ucwords(str_replace('-', ' ', $match[2])), $match[1], 'Venta', ucwords(str_replace('-', ' ', $match[2])), self::money($price), $built, [
        'habitaciones' => preg_match('/alcobas\s*:\s*(\d+)/iu', $text, $rooms) ? $rooms[1] : '', 'banos' => preg_match('/baños\s*:\s*(\d+)/iu', $text, $baths) ? $baths[1] : '',
      ]);
    }
    return $rows;
  }

  /** @return list<array<string,mixed>> */
  private static function inverfin(string $html): array
  {
    $dom = self::dom($html);
    $rows = [];
    foreach ($dom->query('//article[contains(concat(" ", normalize-space(@class), " "), " simi-card ")]') ?: [] as $card) {
      $type = self::text($dom->evaluate('string(.//*[@class="simi-card-tipo"])', $card));
      $title = self::text($dom->evaluate('string(.//*[contains(@class, "simi-card-titulo")])', $card));
      $link = (string) $dom->evaluate('string(.//*[contains(@class, "simi-card-titulo")]//a/@href)', $card);
      // En los lotes publica el área construida, no la del terreno: no sirve para comparar.
      if (self::type($type) === 'Lote' || !preg_match('~^/ventas/\?simi_codigo=[\d-]+$~D', $link) || !preg_match('/^VENTA\b.* EN (.+)$/iu', $title, $match)) continue;
      $text = self::cardText($dom, $card, 4000);
      $rows[] = self::row('inverfin', 'https://inmobiliariainverfin.com' . $link, $title, $type, 'Venta', mb_convert_case($match[1], MB_CASE_TITLE, 'UTF-8'),
        self::money(self::text($dom->evaluate('string(.//*[contains(@class, "simi-card-precio")])', $card))), self::meters(self::text($dom->evaluate('string(.//*[contains(@class, "simi-icons")]//span[contains(., "m²")])', $card))), [
          'habitaciones' => preg_match('/(\d+)\s*Alcobas?/iu', $text, $rooms) ? $rooms[1] : '', 'amoblado' => self::furnished($text),
        ]);
    }
    return $rows;
  }

  /** @param array<string,mixed> $extra @return array<string,mixed> */
  private static function row(string $source, string $link, string $title, string $type, string $mode, string $barrio, float $price, float $area, array $extra): array
  {
    return $extra + ['fuente' => $source, 'enlace' => mb_substr($link, 0, 500), 'titulo' => mb_substr($title, 0, 200), 'tipo' => self::type($type), 'modo' => $mode, 'barrio' => mb_substr($barrio, 0, 160), 'precio' => $price, 'area' => $area,
      'administracion' => null, 'habitaciones' => '', 'banos' => '', 'parqueaderos' => '', 'amoblado' => ''];
  }

  /** 'Si' solo si el aviso lo dice; 'No' si dice que está sin amoblar; '' = no lo dice. */
  private static function furnished(string $text): string
  {
    if (preg_match('/\b(?:sin amoblar|no amoblado|sin muebles)\b/iu', $text)) return 'No';
    return preg_match('/\b(?:amoblad[oa]s?|amueblad[oa]s?)\b/iu', $text) ? 'Si' : '';
  }

  private static function dom(string $html): \DOMXPath
  {
    $previous = libxml_use_internal_errors(true);
    $document = new \DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . ($html !== '' ? $html : '<p></p>'), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new \DOMXPath($document);
  }

  /** @param array<mixed> $node @return array<mixed>|null */
  private static function find(array $node, string $key, int $depth = 0): ?array
  {
    if ($depth > 25) return null;
    if (is_array($node[$key] ?? null)) return $node[$key];
    foreach ($node as $value) if (is_array($value) && ($found = self::find($value, $key, $depth + 1)) !== null) return $found;
    return null;
  }

  /** Todo el texto de una tarjeta, con espacio entre elementos: juntos, «amoblado» y «40» se leerían «amoblado40». */
  private static function cardText(\DOMXPath $dom, \DOMNode $card, int $limit): string
  {
    $parts = [];
    foreach ($dom->query('.//text()', $card) ?: [] as $node) $parts[] = $node->nodeValue;
    return self::text(implode(' ', $parts), $limit);
  }

  private static function text(mixed $value, int $limit = 200): string
  {
    return is_scalar($value) ? mb_substr(trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', strip_tags((string) $value))), 0, $limit) : '';
  }

  private static function number(mixed $value): float
  {
    return is_numeric($value) ? max(0.0, (float) $value) : 0.0;
  }

  /** Primer precio en pesos del texto: "$450.000.000". */
  private static function money(string $text): float
  {
    return preg_match('/\$\s*(\d{1,3}(?:\.\d{3})+)(?!\d)/u', $text, $match) ? (float) str_replace('.', '', $match[1]) : 0.0;
  }

  /** Primera área del texto: "76.71 m²". */
  private static function meters(string $text): float
  {
    return preg_match('/([\d.,]+)\s*m(?:²|2)/u', $text, $match) ? self::decimal($match[1]) : 0.0;
  }

  /** "76.71", "76,71", "1.200" (miles) o "1.200,5". */
  private static function decimal(string $value): float
  {
    $value = trim($value, '.,');
    if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d+)?$/', $value)) $value = str_replace('.', '', $value);
    $value = str_replace(',', '.', $value);
    return is_numeric($value) ? (float) $value : 0.0;
  }
}
