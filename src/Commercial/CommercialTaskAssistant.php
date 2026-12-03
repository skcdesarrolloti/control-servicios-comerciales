<?php

declare(strict_types=1);

namespace SCM\Commercial;

/**
 * Asistente de la tarea ("Generar Resumen Ejecutivo con IA"). La consulta corre dentro de la solicitud web, así que el
 * contexto va acotado (lo más reciente del historial, campos útiles de la tarea) y se pide una respuesta breve: un
 * contexto sin límite y una respuesta larga eran los que hacían lento el análisis y lo dejaban cortado.
 */
final class CommercialTaskAssistant
{
  /** Entradas del historial que se envían como máximo (las más recientes). */
  public const MAX_TIMELINE = 40;
  /** Caracteres de cada entrada del historial. */
  public const TIMELINE_MESSAGE_CHARS = 700;
  /** Caracteres de todo el historial enviado. */
  public const TIMELINE_BUDGET = 16000;
  /** Caracteres de los datos de la tarea. */
  public const TASK_BUDGET = 5000;
  /** Tokens de la respuesta: holgura para el JSON breve que se pide (y el razonamiento si el modelo lo escribe). */
  private const MAX_TOKENS = 3000;
  /** Si el primer intento llegó dañado, solo se repite si no se ha pasado este tiempo (segundos). */
  private const RETRY_WITHIN = 22;
  /** Campos de la tarea que no aportan al análisis (técnicos o de sistema). */
  private const TASK_SKIP = '/^(_|cct_(?!created)|scm_(?!sla_label|attention_days|sla_is_overdue)|id_(?!ticket$|inmueble$)|.*(token|hash|password|clave|firma|json|_ip$|url|imagen|evidencia|archivo|adjunto))/i';

  private MiniMaxChat|\Closure $chat;
  private string $model;

  public function __construct(string $apiKey, string $baseUrl = 'https://api.minimax.io/v1', string $model = 'MiniMax-M3', int $timeout = 45)
  {
    $client = new MiniMaxChat($apiKey, $baseUrl, $model, $timeout);
    $this->chat = $client;
    $this->model = $client->model();
  }

  /**
   * Con otra conexión (en las pruebas, una función que responde como la IA).
   * @param MiniMaxChat|\Closure(list<array<string,mixed>>,int,float):string $chat
   */
  public static function using(MiniMaxChat|\Closure $chat, string $model = 'MiniMax-M3'): self
  {
    $assistant = new self('');
    $assistant->chat = $chat;
    $assistant->model = $chat instanceof MiniMaxChat ? $chat->model() : $model;
    return $assistant;
  }

  public function isConfigured(): bool
  {
    return $this->chat instanceof \Closure || $this->chat->isConfigured();
  }

  /**
   * @param array{ticket:array<string,mixed>,timeline:array<int,array<string,mixed>>,gestion?:array<string,mixed>} $detail
   * @return array<string,mixed>
   */
  public function analyze(array $detail): array
  {
    if (!$this->isConfigured()) {
      throw new \RuntimeException('Configura MINIMAX_API_KEY en el .env para usar el asistente.');
    }

    $messages = $this->messages($this->buildContext($detail));
    $started = microtime(true);
    $decoded = self::parseAnswer($this->complete($messages, 0.2));
    // Respuesta dañada o cortada: un segundo intento, más frío, si aún hay tiempo antes de que el servidor corte.
    if ($decoded === null && microtime(true) - $started < self::RETRY_WITHIN) {
      $decoded = self::parseAnswer($this->complete($messages, 0.1));
    }
    if ($decoded === null) {
      throw new \RuntimeException('La IA devolvió una respuesta incompleta. Intenta de nuevo en un momento; no se guardó ningún análisis.');
    }
    return $this->normalizeAnalysis($decoded);
  }

  /**
   * Lo que se puede usar de la respuesta: el JSON (aun cortado) o, si el modelo respondió en texto plano, ese texto como
   * resumen. Un JSON roto sin nada útil da null.
   * @return array<string,mixed>|null
   */
  public static function parseAnswer(string $content): ?array
  {
    $decoded = MiniMaxChat::decodeJson($content);
    if (is_array($decoded)) {
      $useful = array_intersect_key($decoded, array_flip(['resumen', 'estado_actual', 'proximos_pasos', 'recomendaciones']));
      return array_filter($useful, static fn($value): bool => $value !== '' && $value !== []) !== [] ? $decoded : null;
    }
    $plain = MiniMaxChat::stripThinking($content);
    if ($plain === '' || str_contains($plain, '{') || mb_strlen($plain) < 40) {
      return null;
    }
    return ['resumen' => $plain];
  }

  /** @param list<array<string,mixed>> $messages */
  private function complete(array $messages, float $temperature): string
  {
    if ($this->chat instanceof \Closure) {
      return (string) ($this->chat)($messages, self::MAX_TOKENS, $temperature);
    }
    return $this->chat->complete($messages, self::MAX_TOKENS, $temperature);
  }

  /**
   * Contexto acotado que se envía a la IA.
   * @param array<string,mixed> $detail ticket, timeline (del más reciente al más antiguo) y gestion
   * @return array<string,mixed>
   */
  public function buildContext(array $detail): array
  {
    $ticket = is_array($detail['ticket'] ?? null) ? $detail['ticket'] : [];
    $property = is_array($ticket['_scm_inmueble_data'] ?? null) ? $ticket['_scm_inmueble_data'] : [];
    $timeline = is_array($detail['timeline'] ?? null) ? array_values(array_filter($detail['timeline'], 'is_array')) : [];
    // El historial llega del más reciente al más antiguo; se envía lo reciente hasta el presupuesto de caracteres.
    $activity = [];
    $used = 0;
    foreach (array_slice($timeline, 0, self::MAX_TIMELINE) as $item) {
      $entry = $this->normalizeTimelineItem($item);
      $size = mb_strlen($entry['mensaje']) + 60;
      if ($activity !== [] && $used + $size > self::TIMELINE_BUDGET) {
        break;
      }
      $activity[] = $entry;
      $used += $size;
    }

    return array_filter([
      'tarea' => $this->taskFields($ticket),
      'inmueble' => array_filter([
        'id_inmueble' => $this->text($ticket['id_inmueble'] ?? ''),
        'codigo' => $this->text($property['codigo'] ?? $ticket['inmueble'] ?? ''),
        'tipo' => $this->text($property['tipo_inmueble'] ?? $ticket['tipo_inmueble'] ?? ''),
        'barrio' => $this->text($property['barrio'] ?? $ticket['barrio'] ?? ''),
        'ciudad' => $this->text($property['ciudad'] ?? ''),
        'direccion' => $this->text($property['direccion'] ?? $ticket['direccion'] ?? ''),
      ], static fn(string $value): bool => $value !== ''),
      'actividad' => $activity,
      'conteo_actividad' => [
        'total' => count($timeline),
        'enviadas' => count($activity),
        'respuestas' => $this->countTimelineType($timeline, 'respuesta'),
        'seguimientos' => $this->countTimelineType($timeline, 'seguimiento'),
        'notas' => $this->countTimelineType($timeline, 'nota'),
      ],
      'postergada_hasta' => (int) ($ticket['fecha_retomar'] ?? 0) > 0 ? date('d/m/Y', (int) $ticket['fecha_retomar']) : '',
      'gestion_operativa' => self::operationalContext(is_array($detail['gestion'] ?? null) ? $detail['gestion'] : []),
    ], static fn($value): bool => $value !== '' && $value !== []);
  }

  /**
   * Datos de la tarea sin campos técnicos (_ID, cct_*, tokens, enlaces, decoraciones del SLA), cada uno recortado y
   * hasta TASK_BUDGET caracteres en total. @param array<string,mixed> $ticket @return array<string,string>
   */
  private function taskFields(array $ticket): array
  {
    $fields = [];
    $used = 0;
    foreach ($ticket as $key => $value) {
      $key = (string) $key;
      if ((!is_scalar($value) && $value !== null) || preg_match(self::TASK_SKIP, $key) === 1) {
        continue;
      }
      $clean = $this->text($value, in_array($key, ['descripcion', 'asunto', 'observaciones'], true) ? 1500 : 300);
      if ($clean === '' || $clean === '0' || $used + mb_strlen($clean) > self::TASK_BUDGET) {
        continue;
      }
      $fields[$key] = $clean;
      $used += mb_strlen($clean);
    }
    return $fields;
  }

  /**
   * Gestión operativa de la tarea en el panel: cotizaciones → estudio de aseguradora → contrato de mandato → hoja de
   * cierre. La etapa sale de los registros, no del estado comercial escrito, para que el análisis no se quede atrás.
   * @param array<string,mixed> $gestion cotizaciones, estudios, mandatos, hoja_cierre y ocultos (lo que el cargo no ve)
   * @return array<string,mixed>
   */
  public static function operationalContext(array $gestion): array
  {
    $list = static fn(string $key): array => array_values(array_filter(is_array($gestion[$key] ?? null) ? $gestion[$key] : [], 'is_array'));
    $value = static function (array $row, string ...$keys): string {
      foreach ($keys as $key) {
        $text = is_scalar($row[$key] ?? null) ? self::stripNoise(html_entity_decode(strip_tags((string) $row[$key]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
        if ($text !== '') {
          return mb_substr($text, 0, 400);
        }
      }
      return '';
    };
    $date = static function ($raw): string {
      if (is_numeric($raw) && (int) $raw > 0) {
        return date('d/m/Y', (int) $raw);
      }
      $parsed = is_string($raw) && trim($raw) !== '' ? strtotime($raw) : false;
      return $parsed !== false ? date('d/m/Y', $parsed) : '';
    };
    $clean = static fn(array $row): array => array_filter($row, static fn($item): bool => $item !== '' && $item !== []);

    $quotes = array_map(static fn(array $quote): array => $clean([
      'numero' => (string) ($quote['_ID'] ?? ''),
      'fecha' => $date($quote['cct_created'] ?? $quote['fecha'] ?? ''),
      'tipo' => $value($quote, 'tipo'),
      'inmuebles' => \SCM\Commercial\Quotes\CommercialQuotesRepository::codes($quote['inmuebles'] ?? ''),
      'enviada_a' => $value($quote, 'destinatario'),
      'observaciones' => $value($quote, 'observaciones'),
      'consultor' => $value($quote, 'creador'),
    ]), array_slice($list('cotizaciones'), 0, 10));

    $studies = array_map(static fn(array $study): array => $clean([
      'numero' => (string) ($study['_ID'] ?? ''),
      'solicitud' => $value($study, 'num_solicitud'),
      'fecha' => $date($study['cct_created'] ?? $study['fecha'] ?? ''),
      'aseguradora' => $value($study, 'aseguradora'),
      'estado' => $value($study, 'estado'),
      'estado_contrato' => $value($study, 'estado_contrato'),
      'fecha_respuesta' => $date($study['fecha_respuesta'] ?? ''),
      'faltante' => $value($study, 'faltante'),
      'razon_desistido' => $value($study, 'razon_desistido'),
      'inmueble' => $value($study, 'id_inmueble'),
      'canon' => $value($study, 'valor'),
      'posible_entrega' => $date($study['fecha_posible_entrega'] ?? ''),
    ]), array_slice($list('estudios'), 0, 10));

    $mandates = array_map(static fn(array $mandate): array => $clean([
      'numero' => (string) ($mandate['_ID'] ?? ''),
      'fecha' => $date($mandate['cct_created'] ?? $mandate['fecha'] ?? ''),
      'estado' => $value($mandate, 'estado'),
      'tipo' => $value($mandate, 'tipo_contrato', 'tipo'),
      'inmueble' => $value($mandate, 'id_inmueble'),
      'canon' => $value($mandate, 'canon', 'valor'),
      'firma_pendiente' => (int) ($mandate['rev_firma_pendiente'] ?? 0) > 0 ? 'sí' : '',
      'observaciones_pendientes' => (int) ($mandate['rev_pendientes'] ?? 0) > 0 ? (string) (int) $mandate['rev_pendientes'] : '',
    ]), array_slice($list('mandatos'), 0, 10));

    $closing = is_array($gestion['hoja_cierre'] ?? null) ? $gestion['hoja_cierre'] : [];
    $closingState = trim((string) ($closing['estado'] ?? ''));
    $approved = array_filter($studies, static fn(array $study): bool => ($study['estado'] ?? '') === 'Aprobado' && mb_strtolower((string) ($study['estado_contrato'] ?? ''), 'UTF-8') !== 'desistido');

    if ($closingState !== '') {
      $stage = 'Hoja de cierre (' . $closingState . ')';
      $next = 'Completar la hoja de cierre y la entrega del inmueble.';
    } elseif ($mandates !== []) {
      $stage = 'Contrato de mandato';
      $next = 'Lograr la firma del mandato y abrir la hoja de cierre.';
    } elseif ($approved !== []) {
      $stage = 'Estudio aprobado';
      $next = 'Elaborar y enviar el contrato de mandato.';
    } elseif ($studies !== []) {
      $stage = 'Estudio de aseguradora en curso';
      $next = 'Hacer seguimiento al estudio y completar lo que falte para que lo aprueben.';
    } elseif ($quotes !== []) {
      $stage = 'Cotización enviada';
      $next = 'Confirmar el interés del cliente en un inmueble cotizado y, si sigue, radicar el estudio de aseguradora.';
    } else {
      $stage = 'Sin cotización';
      $next = 'Enviar una cotización con inmuebles que se ajusten a lo que pide el cliente.';
    }

    $hidden = array_values(array_filter(is_array($gestion['ocultos'] ?? null) ? $gestion['ocultos'] : [], 'is_string'));
    return $clean([
      'flujo' => 'Cotización → Estudio de aseguradora → Cierre del negocio (con estudio aprobado: contrato de mandato, revisión del propietario, hoja de cierre y firma)',
      'etapa' => $stage,
      'siguiente_paso_del_flujo' => $next,
      'cotizaciones' => $quotes,
      'estudios_aseguradora' => $studies,
      'contratos_mandato' => $mandates,
      'sin_acceso' => $hidden,
    ]) + ['conteo' => ['cotizaciones' => count($quotes), 'estudios' => count($studies), 'estudios_aprobados' => count($approved), 'mandatos' => count($mandates)]];
  }

  /** @param array<string,mixed> $item @return array{tipo:string,autor:string,fecha:string,mensaje:string,tiene_evidencia:bool,tiene_documentos:bool} */
  private function normalizeTimelineItem(array $item): array
  {
    return [
      'tipo' => $this->text($item['type'] ?? ''),
      'autor' => $this->text($item['nombre'] ?? '', 120),
      'fecha' => $this->formatDate($item['_timestamp'] ?? $item['fecha'] ?? $item['cct_created'] ?? ''),
      'mensaje' => $this->text($item['message'] ?? '', self::TIMELINE_MESSAGE_CHARS),
      'tiene_evidencia' => trim((string) ($item['image'] ?? '')) !== '',
      'tiene_documentos' => trim((string) ($item['documents'] ?? '')) !== '',
    ];
  }

  /** @param array<int,array<string,mixed>> $timeline */
  private function countTimelineType(array $timeline, string $type): int
  {
    $count = 0;
    foreach ($timeline as $item) {
      if ((string) ($item['type'] ?? '') === $type) {
        $count++;
      }
    }
    return $count;
  }

  /**
   * Limpia lo que va y viene del modelo; también se aplica a los análisis ya guardados.
   * - Marcadores de plantilla sin reemplazar (${solicitante}, {{1}}): no son datos, ni se mandan ni se muestran.
   * - Palabras de otros alfabetos (가치, 价值) que el modelo a veces mete: el panel solo muestra español.
   */
  public static function stripNoise(string $text): string
  {
    $text = preg_replace('/\s*[-–—:]?\s*(?:\$\{[^}]*\}|\{\{[^}]*\}\})/u', '', $text) ?? $text;
    $text = preg_replace('/[\p{Han}\p{Hangul}\p{Hiragana}\p{Katakana}\p{Cyrillic}\p{Arabic}\p{Hebrew}\p{Thai}\p{Devanagari}]+/u', '', $text) ?? $text;
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    $text = preg_replace('/\s+([,.;:!?])/u', '$1', $text) ?? $text;
    return trim($text);
  }

  /** @param mixed $value */
  private function text($value, int $limit = 1200): string
  {
    $text = self::stripNoise(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if (mb_strlen($text) > $limit) {
      return mb_substr($text, 0, $limit - 1) . '…';
    }
    return $text;
  }

  /** @param mixed $value */
  private function formatDate($value): string
  {
    if (is_numeric($value) && (int) $value > 0) {
      return date('d/m/Y h:i a', (int) $value);
    }
    $parsed = strtotime((string) $value);
    return $parsed !== false ? date('d/m/Y h:i a', $parsed) : $this->text($value);
  }

  /**
   * @param array<string,mixed> $context
   * @return list<array{role:string,content:string}>
   */
  private function messages(array $context): array
  {
    $contextJson = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($contextJson)) {
      throw new \RuntimeException('No fue posible preparar la información de la tarea.');
    }

    return [
      [
        'role' => 'system',
        'content' => 'Eres un asistente comercial inmobiliario de SuCasa. Analiza tareas comerciales con criterio práctico, sin inventar datos. Responde siempre en español claro para un consultor, solo con alfabeto latino: nunca escribas palabras ni caracteres de otros idiomas (chino, coreano, japonés u otros). Si un dato aparece como marcador de plantilla (${...} o {{...}}), trátalo como dato faltante y no lo copies. En el mensaje sugerido, trata al cliente de usted y llama "consultor/a" a quien lo atiende. Si falta información, indícalo como dato faltante. No reveles razonamiento interno. Sé breve: responde de inmediato solo con el JSON pedido, sin texto antes ni después.',
      ],
      [
        'role' => 'user',
        'content' => "Analiza esta tarea comercial. Usa la información de la tarea, inmueble, historial (actividad, de lo más reciente a lo más antiguo; si conteo_actividad.total es mayor que enviadas, lo más antiguo no se incluyó), respuestas, seguimientos, notas, adjuntos y la gestión operativa (cotizaciones, estudios de aseguradora, contratos de mandato y hoja de cierre). La gestión operativa es la fuente de verdad del avance: en estado_actual di en qué etapa del flujo va según gestion_operativa.etapa, y basa los próximos pasos en siguiente_paso_del_flujo y en el detalle de cada registro (aseguradora, estado del estudio, lo que falta, firma pendiente u observaciones del mandato). No recomiendes un paso que ya se hizo ni saltarte uno del flujo. Si la tarea está postergada (postergada_hasta), tenlo en cuenta. Si algo aparece en sin_acceso, no supongas su contenido.\n\nDevuelve únicamente un objeto JSON válido con estas llaves: resumen (máximo 4 frases), cliente (1 o 2 frases), estado_actual (1 o 2 frases), riesgos, oportunidades, recomendaciones, proximos_pasos, mensaje_sugerido (máximo 600 caracteres) y datos_faltantes. Las llaves riesgos, oportunidades, recomendaciones, proximos_pasos y datos_faltantes son arreglos de hasta 5 textos de una frase cada uno.\n\nContexto:\n{$contextJson}",
      ],
    ];
  }

  /** @param array<string,mixed> $decoded @return array<string,mixed> */
  private function normalizeAnalysis(array $decoded): array
  {
    return [
      'resumen' => $this->textValue($decoded['resumen'] ?? '', 1600) ?: 'No fue posible generar un resumen claro.',
      'cliente' => $this->textValue($decoded['cliente'] ?? '', 900),
      'estado_actual' => $this->textValue($decoded['estado_actual'] ?? '', 900),
      'riesgos' => $this->normalizeList($decoded['riesgos'] ?? []),
      'oportunidades' => $this->normalizeList($decoded['oportunidades'] ?? []),
      'recomendaciones' => $this->normalizeList($decoded['recomendaciones'] ?? []),
      'proximos_pasos' => $this->normalizeList($decoded['proximos_pasos'] ?? []),
      'mensaje_sugerido' => $this->textValue($decoded['mensaje_sugerido'] ?? '', 1800),
      'datos_faltantes' => $this->normalizeList($decoded['datos_faltantes'] ?? []),
      'model' => $this->model,
      'generated_at' => date('d/m/Y h:i a'),
    ];
  }

  /** @param mixed $value */
  private function textValue($value, int $limit): string
  {
    if (is_array($value)) {
      $parts = [];
      foreach ($value as $key => $item) {
        if (is_array($item)) {
          $nested = $this->textValue($item, $limit);
          if ($nested !== '') {
            $parts[] = is_string($key) ? ($key . ': ' . $nested) : $nested;
          }
          continue;
        }
        $text = $this->text($item, $limit);
        if ($text !== '') {
          $parts[] = is_string($key) ? ($key . ': ' . $text) : $text;
        }
      }
      return $this->text(implode(' · ', $parts), $limit);
    }

    return $this->text($value, $limit);
  }

  /**
   * @param mixed $value
   * @return array<int,string>
   */
  private function normalizeList($value): array
  {
    if (is_string($value)) {
      $value = preg_split('/\r?\n|•|- /', $value) ?: [$value];
    }
    if (!is_array($value)) {
      return [];
    }

    $items = [];
    foreach ($value as $item) {
      if (is_array($item)) {
        $encoded = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $item = is_string($encoded) ? $encoded : '';
      }
      $text = $this->text($item, 280);
      if ($text !== '') {
        $items[] = $text;
      }
    }
    return array_slice(array_values(array_unique($items)), 0, 8);
  }
}
