<?php

declare(strict_types=1);

namespace SCM\Commercial\MarketSamples;

/**
 * Lee a la vez las páginas públicas de las fuentes de MarketSampleSources: solo HTTPS, solo esos sitios, sin sesión ni
 * cookies y con un nombre de lector que no imita a un navegador. Si un sitio no deja leer, se respeta: no se reintenta por
 * otro camino.
 */
final class MarketSampleHttp
{
  private const AGENT = 'Mozilla/5.0 (compatible; lector-comparables/1.0)';
  private const CONNECT_SECONDS = 6;
  private const TIMEOUT_SECONDS = 20;
  private const MAX_BYTES = 6291456;

  /**
   * @param array<string,string> $urls
   * @return array<string,array{status:int,body:string}> status 0 = no respondió.
   */
  public static function fetch(array $urls): array
  {
    $out = array_map(static fn(): array => ['status' => 0, 'body' => ''], $urls);
    if (!function_exists('curl_multi_init')) return $out;
    $multi = curl_multi_init();
    // Pocas a la vez por sitio: se lee como lo haría una persona, no en ráfaga.
    curl_multi_setopt($multi, CURLMOPT_MAX_HOST_CONNECTIONS, 1);
    $handles = $bodies = [];
    foreach ($urls as $key => $url) {
      if (!MarketSampleSources::allowed($url)) continue;
      $bodies[$key] = '';
      $handle = curl_init($url);
      if ($handle === false) continue;
      curl_setopt_array($handle, [
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CONNECTTIMEOUT => self::CONNECT_SECONDS, CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
        CURLOPT_ENCODING => '', CURLOPT_USERAGENT => self::AGENT, CURLOPT_HTTPHEADER => ['Accept: text/html', 'Accept-Language: es-CO,es'],
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$bodies, $key): int {
          if (strlen($bodies[$key]) + strlen($chunk) > self::MAX_BYTES) return 0;
          $bodies[$key] .= $chunk;
          return strlen($chunk);
        },
      ]);
      curl_multi_add_handle($multi, $handle);
      $handles[$key] = $handle;
    }
    do {
      $state = curl_multi_exec($multi, $running);
      if ($running > 0) curl_multi_select($multi, 1.0);
    } while ($running > 0 && $state === CURLM_OK);
    foreach ($handles as $key => $handle) {
      $final = (string) curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
      if (curl_errno($handle) === 0 && MarketSampleSources::allowed($final)) {
        $out[$key] = ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $bodies[$key]];
      }
      curl_multi_remove_handle($multi, $handle);
      curl_close($handle);
    }
    curl_multi_close($multi);
    return $out;
  }
}
