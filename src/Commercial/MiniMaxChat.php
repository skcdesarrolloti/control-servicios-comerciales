<?php

declare(strict_types=1);

namespace SCM\Commercial;

/**
 * Conexión con MiniMax (API compatible con OpenAI) que comparten el asistente de tareas, la IA de Ingresar inmueble y el
 * llenado inteligente de llamadas. Se configura con MINIMAX_API_KEY, MINIMAX_BASE_URL, MINIMAX_MODEL y MINIMAX_TIMEOUT
 * en el .env.
 *
 * - MINIMAX_TIMEOUT es el tiempo TOTAL de una consulta (con su reintento), no el de cada intento: la petición del panel
 *   corre dentro de la solicitud web y el servidor la corta si pasa de ~60 s.
 * - Un fallo pasajero (no conecta, 429, 5xx) se reintenta una vez si queda tiempo; si la IA se demoró, no se reintenta.
 * - Los errores salen en español para quien usa el panel; el detalle técnico va al registro de PHP.
 * - El razonamiento que algunos modelos escriben en <think>…</think> nunca se devuelve como respuesta.
 */
final class MiniMaxChat
{
  /** Errores de cURL que vale la pena reintentar: no resolvió, no conectó, SSL al conectar, sin respuesta, recepción cortada. */
  private const RETRY_CURL = [5, 6, 7, 35, 52, 55, 56];
  /** Estados HTTP pasajeros (límite de uso o el servicio caído un momento). */
  private const RETRY_HTTP = [408, 429, 500, 502, 503, 504, 520, 522, 524, 529];
  /** Para reintentar debe quedar al menos este tiempo (segundos) del total. */
  private const MIN_RETRY_WINDOW = 12;

  private string $apiKey;
  private string $baseUrl;
  private string $model;
  private int $timeout;
  private string $finishReason = '';

  public function __construct(string $apiKey, string $baseUrl = 'https://api.minimax.io/v1', string $model = 'MiniMax-M3', int $timeout = 45)
  {
    $this->apiKey = trim($apiKey);
    $this->baseUrl = rtrim(trim($baseUrl), '/');
    $this->model = trim($model) !== '' ? trim($model) : 'MiniMax-M3';
    $this->timeout = max(10, min(55, $timeout));
  }

  /** @param array<string,mixed> $config La configuración de la app (config/app.php). */
  public static function fromConfig(array $config): self
  {
    return new self(
      (string) ($config['minimax_api_key'] ?? ''),
      (string) ($config['minimax_base_url'] ?? 'https://api.minimax.io/v1'),
      (string) ($config['minimax_model'] ?? 'MiniMax-M3'),
      (int) ($config['minimax_timeout'] ?? 45)
    );
  }

  public function isConfigured(): bool
  {
    return $this->apiKey !== '' && $this->baseUrl !== '';
  }

  public function model(): string
  {
    return $this->model;
  }

  public function timeout(): int
  {
    return $this->timeout;
  }

  /** Por qué terminó la última respuesta ("stop", "length" si se cortó por el límite de tokens…). */
  public function lastFinishReason(): string
  {
    return $this->finishReason;
  }

  /**
   * Envía la conversación y devuelve el texto de la respuesta (sin el razonamiento <think>).
   * @param list<array<string,mixed>> $messages Con imágenes, content es un arreglo de partes (text / image_url).
   */
  public function complete(array $messages, int $maxTokens = 1800, float $temperature = 0.2): string
  {
    if (!$this->isConfigured()) {
      throw new \RuntimeException('Configura MINIMAX_API_KEY en el .env para usar el asistente.');
    }
    $this->finishReason = '';
    $response = $this->postJson($this->baseUrl . '/chat/completions', [
      'model' => $this->model,
      'temperature' => $temperature,
      'max_completion_tokens' => $maxTokens,
      'thinking' => ['type' => 'disabled'],
      'messages' => $messages,
    ]);
    $this->finishReason = (string) ($response['choices'][0]['finish_reason'] ?? '');
    $content = $response['choices'][0]['message']['content'] ?? '';
    if (is_array($content)) {
      $content = implode("\n", array_map(static fn($part): string => is_array($part) ? (string) ($part['text'] ?? '') : (string) $part, $content));
    }
    $content = self::stripThinking((string) $content);
    if ($content === '') {
      self::log('respuesta sin contenido (finish_reason=' . $this->finishReason . ')');
      throw new \RuntimeException($this->finishReason === 'length'
        ? 'La IA se quedó sin espacio para responder. Intenta de nuevo en un momento.'
        : 'La IA no devolvió respuesta. Intenta de nuevo en un momento.');
    }
    return $content;
  }

  /** Quita el razonamiento que el modelo escribe entre <think> y </think> (también uno sin cerrar). */
  public static function stripThinking(string $content): string
  {
    $content = preg_replace('/<think\b[^>]*>.*?<\/think>/is', '', $content) ?? $content;
    $content = preg_replace('/<think\b[^>]*>.*$/is', '', $content) ?? $content;
    return trim($content);
  }

  /**
   * Saca el objeto JSON de una respuesta: con o sin ```json, con texto antes o después, con <think> y aun cortado por el
   * límite de tokens (se conserva hasta el último valor completo y se cierran las llaves). @return array<string,mixed>|null
   */
  public static function decodeJson(string $content): ?array
  {
    $clean = self::stripThinking($content);
    if (preg_match('/```(?:json)?\s*(.*?)(?:```|$)/is', $clean, $fence) === 1 && str_contains($fence[1], '{')) {
      $clean = trim($fence[1]);
    }
    $decoded = json_decode($clean, true);
    if (is_array($decoded)) {
      return $decoded;
    }
    $start = strpos($clean, '{');
    if ($start === false) {
      return null;
    }
    $end = strrpos($clean, '}');
    if ($end !== false && $end > $start) {
      $decoded = json_decode(substr($clean, $start, $end - $start + 1), true);
      if (is_array($decoded)) {
        return $decoded;
      }
    }
    return self::repairTruncated(substr($clean, $start));
  }

  /**
   * JSON cortado a la mitad: se recorre guardando dónde termina cada valor completo y se prueba a cerrarlo ahí, del más
   * reciente al más antiguo. @return array<string,mixed>|null
   */
  private static function repairTruncated(string $json): ?array
  {
    $stack = [];
    $inString = false;
    $escaped = false;
    $cuts = [];
    $length = strlen($json);
    for ($i = 0; $i < $length; $i++) {
      $char = $json[$i];
      if ($inString) {
        if ($escaped) {
          $escaped = false;
        } elseif ($char === '\\') {
          $escaped = true;
        } elseif ($char === '"') {
          $inString = false;
        }
        continue;
      }
      if ($char === '"') {
        $inString = true;
      } elseif ($char === '{' || $char === '[') {
        $stack[] = $char === '{' ? '}' : ']';
      } elseif ($char === '}' || $char === ']') {
        array_pop($stack);
        if ($stack === []) {
          break;
        }
        $cuts[] = [$i + 1, $stack];
      } elseif ($char === ',') {
        $cuts[] = [$i, $stack];
      }
    }
    foreach (array_slice(array_reverse($cuts), 0, 12) as [$position, $open]) {
      $decoded = json_decode(substr($json, 0, $position) . implode('', array_reverse($open)), true);
      if (is_array($decoded) && $decoded !== []) {
        return $decoded;
      }
    }
    return null;
  }

  /**
   * @param array<string,mixed> $payload
   * @return array<string,mixed>
   */
  private function postJson(string $url, array $payload): array
  {
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($body)) {
      throw new \RuntimeException('No fue posible preparar la solicitud a la IA.');
    }

    $deadline = microtime(true) + $this->timeout;
    $attempt = 0;
    while (true) {
      $attempt++;
      $remaining = (int) floor($deadline - microtime(true));
      [$raw, $status, $errno, $error] = function_exists('curl_init')
        ? $this->sendWithCurl($url, $body, max(5, $remaining))
        : $this->sendWithStreams($url, $body, max(5, $remaining));

      $transient = ($raw === '' && in_array($errno, self::RETRY_CURL, true)) || in_array($status, self::RETRY_HTTP, true);
      if ($transient && $attempt < 2 && $deadline - microtime(true) >= self::MIN_RETRY_WINDOW) {
        self::log("intento {$attempt} falló (HTTP {$status}, cURL {$errno} {$error}); se reintenta");
        usleep($status === 429 ? 2000000 : 800000);
        continue;
      }
      break;
    }

    if ($raw === '' && $status >= 400) {
      self::log("error HTTP {$status} sin cuerpo");
      throw new \RuntimeException(self::httpMessage($status));
    }
    if ($raw === '') {
      self::log("sin respuesta (cURL {$errno} {$error}, HTTP {$status}, {$this->timeout} s)");
      throw new \RuntimeException($errno === 28
        ? "La IA tardó más de {$this->timeout} segundos en responder. Intenta de nuevo en un momento."
        : 'No fue posible conectar con la IA. Revisa la conexión e intenta de nuevo en un momento.');
    }
    $decoded = json_decode($raw, true);
    if ($status >= 400 || (is_array($decoded) && isset($decoded['error']))) {
      $detail = is_array($decoded) && is_array($decoded['error'] ?? null) ? (string) ($decoded['error']['message'] ?? '') : '';
      self::log("error HTTP {$status}: " . ($detail !== '' ? $detail : mb_substr($raw, 0, 300)));
      throw new \RuntimeException(self::httpMessage($status, $detail));
    }
    if (!is_array($decoded)) {
      self::log('respuesta no JSON: ' . mb_substr($raw, 0, 300));
      throw new \RuntimeException('La IA devolvió una respuesta no válida. Intenta de nuevo en un momento.');
    }
    // MiniMax responde HTTP 200 con base_resp.status_code ≠ 0 cuando rechaza la solicitud.
    $baseCode = (int) ($decoded['base_resp']['status_code'] ?? 0);
    if ($baseCode !== 0 && !isset($decoded['choices'])) {
      $detail = (string) ($decoded['base_resp']['status_msg'] ?? '');
      self::log("base_resp {$baseCode}: {$detail}");
      throw new \RuntimeException(self::httpMessage(in_array($baseCode, [1002, 1039], true) ? 429 : ($baseCode === 1004 ? 401 : 400), $detail));
    }
    return $decoded;
  }

  /** Mensaje para la persona según el estado HTTP; el detalle del proveedor solo si es un error de la solicitud. */
  public static function httpMessage(int $status, string $detail = ''): string
  {
    if ($status === 401 || $status === 403) {
      return 'La IA rechazó la clave de acceso (MINIMAX_API_KEY). Avisa al administrador del panel.';
    }
    if ($status === 429) {
      return 'La IA está recibiendo demasiadas solicitudes en este momento. Espera un minuto e intenta de nuevo.';
    }
    if ($status === 408 || $status === 504 || $status === 524) {
      return 'La IA tardó demasiado en responder. Intenta de nuevo en un momento.';
    }
    if ($status >= 500) {
      return 'El servicio de IA no está disponible en este momento. Intenta de nuevo en unos minutos.';
    }
    $detail = trim($detail);
    return 'La IA no pudo procesar la solicitud' . ($detail !== '' ? ' (' . mb_substr($detail, 0, 160) . ')' : '') . '. Intenta de nuevo en un momento.';
  }

  /** @return array{0:string,1:int,2:int,3:string} Respuesta, estado HTTP, número y texto del error de cURL. */
  private function sendWithCurl(string $url, string $body, int $timeout): array
  {
    $handle = curl_init($url);
    if ($handle === false) {
      return ['', 0, 2, 'curl_init'];
    }
    curl_setopt_array($handle, [
      CURLOPT_POST => true,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
      CURLOPT_TIMEOUT => $timeout,
      CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . $this->apiKey,
        'Content-Type: application/json',
      ],
      CURLOPT_POSTFIELDS => $body,
    ]);
    $raw = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($handle);
    $error = curl_error($handle);
    return [is_string($raw) ? $raw : '', $status, $errno, $error];
  }

  /** @return array{0:string,1:int,2:int,3:string} */
  private function sendWithStreams(string $url, string $body, int $timeout): array
  {
    $context = stream_context_create([
      'http' => [
        'method' => 'POST',
        'timeout' => $timeout,
        'ignore_errors' => true,
        'header' => "Authorization: Bearer {$this->apiKey}\r\nContent-Type: application/json\r\n",
        'content' => $body,
      ],
    ]);
    $started = microtime(true);
    $raw = @file_get_contents($url, false, $context);
    $status = 0;
    foreach (($http_response_header ?? []) as $header) {
      if (preg_match('/^HTTP\/\S+\s+(\d+)/', (string) $header, $matches)) {
        $status = (int) $matches[1];
        break;
      }
    }
    $raw = is_string($raw) ? $raw : '';
    // Sin cURL no hay número de error: se distingue el tiempo agotado (28) de no poder conectar (7).
    $errno = $raw === '' ? (microtime(true) - $started >= $timeout - 1 ? 28 : 7) : 0;
    return [$raw, $status, $errno, $raw === '' ? 'stream' : ''];
  }

  private static function log(string $message): void
  {
    error_log('[minimax] ' . $message);
  }
}
