<?php

declare(strict_types=1);

namespace SCM\Commercial\Promotion\Social\Sync;

/** Peticiones autorizadas al canal de YouTube (YouTubeApiService; en las pruebas, una respuesta simulada). */
interface YouTubeRequestSender
{
  /**
   * @param array<int,string> $headers
   * @return array{status:int,headers:array<string,string>,json:array<string,mixed>}
   */
  public function send(string $method, string $url, string $body = '', array $headers = []): array;
}
