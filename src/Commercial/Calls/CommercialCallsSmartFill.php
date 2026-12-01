<?php

declare(strict_types=1);

namespace SCM\Commercial\Calls;

use SCM\Commercial\CommercialTaskAssistant;
use SCM\Commercial\Medios\MedioResolver;
use SCM\Commercial\MiniMaxChat;

/**
 * Llenado inteligente de "Registrar llamada": convierte lo que dictó o pegó el funcionario en los campos del formulario.
 * - Correo y celular se sacan con reglas (también dictados: "arroba", "punto com"), así funcionan aunque falle la IA.
 * - MiniMax llena lo demás, solo con valores de las listas del formulario (lo que no coincide se deja vacío).
 * - Siempre: no es comisionista, es cliente inmediato y merece tarea.
 * - El presupuesto solo sale de lo que dijo el cliente (nunca del precio del inmueble); si dijo que no tiene, queda en No.
 * - También lee capturas del chat de WhatsApp (hasta 3): se procesan en memoria y van a MiniMax como data URL en base64,
 *   nunca se guardan ni se registran. La IA devuelve además la transcripción de lo que escribió el cliente para pasarle
 *   las mismas reglas de correo y celular.
 */
final class CommercialCallsSmartFill
{
  public const FIXED = ['comisionista' => 'No', 'cliente_inmediato' => 'Si', 'merece_ticket' => 'Si'];
  public const MAX_IMAGES = 3;
  public const MAX_IMAGE_BYTES = 4194304;
  public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
  public const IMAGE_FAILED = 'No pudimos leer la captura; copia el texto del chat y pégalo.';
  /** Solo para pruebas: acepta archivos que no llegaron por subida HTTP. */
  public static bool $allowLocalFiles = false;
  private const OFFER_TOPICS = ['Arriendo', 'Venta', 'Arriendo o venta'];
  private const LABELS = [
    'cliente' => 'Nombre', 'celular' => 'Celular', 'email' => 'Correo', 'indicativo' => 'País', 'celular_wsp' => 'Celular WhatsApp',
    'medio' => 'Medio', 'tema_ayuda' => 'Motivo', 'tiene_codigo' => 'Código del inmueble', 'id_inmueble' => 'Código del inmueble',
    'tipo_inmueble' => 'Tipo de inmueble', 'destinacion' => 'Destinación', 'uso' => 'Uso', 'barrio' => 'Barrio', 'presupuesto' => 'Presupuesto',
    'precio' => 'Precio', 'tiene_presupuesto' => 'Presupuesto', 'factores_importantes' => 'Factores importantes', 'descripcion' => 'Descripción',
  ];

  /** @param MiniMaxChat|(\Closure(list<array<string,mixed>>,int,float):string)|null $chat Las pruebas pasan una función en vez de la API. */
  public function __construct(private MiniMaxChat|\Closure|null $chat)
  {
  }

  /**
   * Revisa las capturas subidas (entrada capturas[] de $_FILES) sin guardarlas: tipo real por contenido, tamaño y cantidad.
   * @param array<string,mixed> $files
   * @return list<array{mime:string,data:string}>
   */
  public static function images(array $files): array
  {
    $names = $files['tmp_name'] ?? [];
    $errors = $files['error'] ?? [];
    $sizes = $files['size'] ?? [];
    if (!is_array($names)) {
      $names = [$names];
      $errors = [$errors];
      $sizes = [$sizes];
    }
    $errors = is_array($errors) ? $errors : [];
    $sizes = is_array($sizes) ? $sizes : [];
    $out = [];
    foreach ($names as $index => $tmp) {
      $error = (int) ($errors[$index] ?? UPLOAD_ERR_NO_FILE);
      if ($error === UPLOAD_ERR_NO_FILE) continue;
      if (count($out) >= self::MAX_IMAGES) throw new \InvalidArgumentException('Adjunta máximo ' . self::MAX_IMAGES . ' capturas.');
      if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int) ($sizes[$index] ?? 0) > self::MAX_IMAGE_BYTES) {
        throw new \InvalidArgumentException('Una captura pesa demasiado: máximo 4 MB cada una.');
      }
      if ($error !== UPLOAD_ERR_OK || !is_string($tmp) || $tmp === '' || (!self::$allowLocalFiles && !is_uploaded_file($tmp))) {
        throw new \InvalidArgumentException('No se pudo recibir una de las capturas. Intenta de nuevo.');
      }
      if ((int) @filesize($tmp) > self::MAX_IMAGE_BYTES) throw new \InvalidArgumentException('Una captura pesa demasiado: máximo 4 MB cada una.');
      $data = @file_get_contents($tmp);
      if (!is_string($data) || $data === '') throw new \InvalidArgumentException('No se pudo leer una de las capturas. Intenta de nuevo.');
      $info = @getimagesizefromstring($data);
      $mime = is_array($info) ? (string) $info['mime'] : '';
      if (!is_array($info) || !in_array($mime, self::IMAGE_TYPES, true) || $info[0] < 1 || $info[1] < 1) {
        throw new \InvalidArgumentException('Las capturas deben ser imágenes JPG, PNG o WebP.');
      }
      $out[] = ['mime' => $mime, 'data' => $data];
    }
    return $out;
  }

  /**
   * @param array<string,mixed> $options CommercialCallsService::options()
   * @param list<array{mime:string,data:string}> $images Capturas ya revisadas con images().
   * @return array{campos:array<string,string|list<string>>,llenados:list<string>,faltantes:list<string>,ia:bool,aviso:string}
   */
  public function fill(string $text, array $options, array $images = []): array
  {
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    $fields = self::rules($text);
    $ai = false;
    $notice = '';
    if ($this->chat instanceof \Closure || ($this->chat instanceof MiniMaxChat && $this->chat->isConfigured())) {
      try {
        $answer = MiniMaxChat::decodeJson($this->complete($this->messages($text, $options, $images), $images === [] ? 900 : 1400, 0.1));
        if ($answer === null && $images !== []) throw new \RuntimeException('Respuesta sin JSON.');
        $answer ??= [];
        // Lo que la IA transcribió del cliente pasa por las mismas reglas de correo y celular.
        $heard = is_scalar($answer['transcripcion'] ?? null) ? mb_substr((string) $answer['transcripcion'], 0, 4000) : '';
        $heard = trim(preg_replace('/\s+/u', ' ', $heard) ?? '');
        $fields = array_merge(self::validate($answer, $options), self::rules($heard), array_filter($fields, static fn($value): bool => $value !== ''));
        $ai = true;
      } catch (\RuntimeException $exception) {
        // Con capturas nunca se repite su contenido: solo el aviso para pegar el texto.
        $notice = $images !== [] ? self::IMAGE_FAILED : 'La IA no respondió (' . $exception->getMessage() . '): se llenó solo el celular y el correo.';
      }
    } else {
      $notice = $images !== []
        ? 'La IA no está configurada (MINIMAX_API_KEY). ' . self::IMAGE_FAILED
        : 'La IA no está configurada (MINIMAX_API_KEY): se llenó solo el celular y el correo.';
    }

    if (!isset($fields['indicativo']) && in_array('57', array_column($options['paises'] ?? [], 'value'), true) && isset($fields['celular'])) {
      $fields['indicativo'] = '57';
    }
    $topic = (string) ($fields['tema_ayuda'] ?? '');
    if (in_array($topic, self::OFFER_TOPICS, true)) {
      $fields['tiene_codigo'] = isset($fields['id_inmueble']) ? 'Si' : 'No';
      unset($fields['precio']);
      // Con cifra, cuenta con presupuesto; si dijo que no tiene, No (y al guardar queda en la descripción).
      if (isset($fields['presupuesto'])) {
        $fields['tiene_presupuesto'] = 'Si';
      } elseif (($fields['tiene_presupuesto'] ?? '') !== 'No') {
        unset($fields['tiene_presupuesto']);
      }
    } else {
      unset($fields['id_inmueble'], $fields['presupuesto'], $fields['tiene_presupuesto']);
      if (!in_array($topic, ['Captacion', 'Recaptacion'], true)) unset($fields['precio']);
    }
    $fields += self::FIXED;

    $filled = array_values(array_unique(array_map(static fn(string $key): string => self::LABELS[$key], array_keys(array_intersect_key($fields, self::LABELS)))));
    $wanted = ['cliente', 'celular', 'email', 'medio', 'tema_ayuda'];
    $missing = array_values(array_map(static fn(string $key): string => self::LABELS[$key], array_diff($wanted, array_keys($fields))));
    return ['campos' => $fields, 'llenados' => $filled, 'faltantes' => $missing, 'ia' => $ai, 'aviso' => $notice];
  }

  /**
   * Correo y celular por reglas: el dictado los trae como "laura arroba gmail punto com" y "300 123 45 67".
   * @return array<string,string>
   */
  public static function rules(string $text): array
  {
    $out = [];
    $spoken = preg_replace('/\s*\barroba\b\s*/iu', '@', $text) ?? $text;
    // Antes de la arroba también se dicta: "laura punto gomez", "laura guion bajo gomez".
    $spoken = preg_replace('/\s+gui[oó]n\s+bajo\s+(?=[\p{L}0-9._%+-]*@)/iu', '_', $spoken) ?? $spoken;
    $spoken = preg_replace('/\s+punto\s+(?=[\p{L}0-9._%+-]*@)/iu', '.', $spoken) ?? $spoken;
    if (preg_match('/([\p{L}0-9._%+-]+)@([\p{L}0-9-]+(?:\s*(?:\.|\bpunto\b)\s*[\p{L}0-9-]+)+)/iu', $spoken, $match)) {
      $domain = preg_replace('/\s*(?:\.|\bpunto\b)\s*/iu', '.', $match[2]) ?? $match[2];
      $email = mb_strtolower($match[1] . '@' . $domain);
      if (filter_var($email, FILTER_VALIDATE_EMAIL)) $out['email'] = $email;
    }
    if (preg_match('/(?<!\d)(?:\+?\s*57[\s.-]*)?(3\d{2}(?:[\s.-]*\d){7})(?!\d)/u', $text, $match)) {
      $out['celular'] = preg_replace('/\D+/', '', $match[1]) ?? '';
    }
    return array_filter($out, static fn(string $value): bool => $value !== '');
  }

  /**
   * Solo pasa lo que existe en las listas del formulario; el resto queda vacío para llenarlo a mano.
   * @param array<string,mixed> $answer
   * @param array<string,mixed> $options
   * @return array<string,string|list<string>>
   */
  public static function validate(array $answer, array $options): array
  {
    $text = static fn(string $key, int $limit = 120): string => is_scalar($answer[$key] ?? null) ? mb_substr(CommercialTaskAssistant::stripNoise((string) $answer[$key]), 0, $limit) : '';
    $pick = static function (string $value, array $list): string {
      $key = MedioResolver::key($value);
      if ($key === '') return '';
      foreach ($list as $item) {
        if (MedioResolver::key((string) $item) === $key) return (string) $item;
      }
      return '';
    };
    $out = [];
    $name = $text('cliente', 120);
    if ($name !== '') $out['cliente'] = mb_convert_case(mb_strtolower($name), MB_CASE_TITLE);
    foreach (['celular', 'celular_wsp'] as $phone) {
      $digits = preg_replace('/\D+/', '', $text($phone)) ?? '';
      if (str_starts_with($digits, '57') && strlen($digits) === 12) $digits = substr($digits, 2);
      if (strlen($digits) >= 7 && strlen($digits) <= 15) $out[$phone] = $digits;
    }
    $email = mb_strtolower(str_replace(' ', '', $text('email')));
    if (filter_var($email, FILTER_VALIDATE_EMAIL)) $out['email'] = $email;
    $country = preg_replace('/\D+/', '', $text('indicativo')) ?? '';
    if ($country !== '' && in_array($country, array_column($options['paises'] ?? [], 'value'), true)) $out['indicativo'] = $country;
    foreach (['medio' => 'medios', 'tema_ayuda' => 'temas', 'tipo_inmueble' => 'tipos', 'destinacion' => 'destinaciones', 'uso' => 'usos'] as $field => $list) {
      $value = $pick($text($field), is_array($options[$list] ?? null) ? $options[$list] : []);
      if ($value !== '') $out[$field] = $value;
    }
    if (MedioResolver::key($text('tiene_presupuesto')) === 'no') $out['tiene_presupuesto'] = 'No';
    $code = preg_replace('/\D+/', '', $text('id_inmueble')) ?? '';
    if ($code !== '' && strlen($code) <= 9) $out['id_inmueble'] = $code;
    foreach (['presupuesto', 'precio'] as $money) {
      $amount = (int) (preg_replace('/\D+/', '', $text($money)) ?? '');
      if ($amount >= 100000) $out[$money] = (string) $amount;
    }
    $factors = [];
    foreach (is_array($answer['factores_importantes'] ?? null) ? $answer['factores_importantes'] : [] as $factor) {
      $value = is_scalar($factor) ? $pick((string) $factor, is_array($options['factores'] ?? null) ? $options['factores'] : []) : '';
      if ($value !== '') $factors[] = $value;
    }
    if ($factors !== []) $out['factores_importantes'] = array_values(array_unique($factors));
    $neighborhood = $text('barrio', 80);
    if ($neighborhood !== '') $out['barrio'] = mb_convert_case(mb_strtolower($neighborhood), MB_CASE_TITLE);
    $description = $text('descripcion', 1000);
    if ($description !== '') $out['descripcion'] = $description;
    return $out;
  }

  /** @param list<array<string,mixed>> $messages */
  private function complete(array $messages, int $maxTokens, float $temperature): string
  {
    if ($this->chat instanceof \Closure) return (string) ($this->chat)($messages, $maxTokens, $temperature);
    if (!$this->chat instanceof MiniMaxChat) throw new \RuntimeException('La IA no está configurada.');
    return $this->chat->complete($messages, $maxTokens, $temperature);
  }

  /**
   * Con capturas, el mensaje del usuario lleva partes: las instrucciones y cada imagen como data URL en base64 (Chat
   * Completions compatible con OpenAI; MiniMax-M3 acepta imágenes). Sin capturas queda igual que siempre.
   * @param array<string,mixed> $options
   * @param list<array{mime:string,data:string}> $images
   * @return list<array<string,mixed>>
   */
  public function messages(string $text, array $options, array $images = []): array
  {
    $lists = [
      'medio' => $options['medios'] ?? [],
      'tema_ayuda' => $options['temas'] ?? [],
      'tipo_inmueble' => $options['tipos'] ?? [],
      'destinacion' => $options['destinaciones'] ?? [],
      'uso' => $options['usos'] ?? [],
      'factores_importantes' => $options['factores'] ?? [],
    ];
    $json = json_encode($lists, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    $fields = "cliente (nombre completo de la persona), celular (solo dígitos, sin indicativo), celular_wsp (solo si dio otro número de WhatsApp), email, indicativo (código de país, 57 para Colombia), medio, tema_ayuda, tipo_inmueble, destinacion, uso, id_inmueble (código del inmueble si lo menciona), barrio (el barrio o sector donde busca o donde está su inmueble), presupuesto (pesos, solo dígitos, lo que puede pagar en arriendo o compra; vacío si no lo dijo), tiene_presupuesto (No solo si dijo que aún no tiene presupuesto definido; si no, vacío), precio (pesos, solo dígitos, el valor de su inmueble si quiere que se lo arrienden o vendan), factores_importantes (arreglo) y descripcion (dos o tres frases en tercera persona con lo que busca: zona, características y condiciones).\n"
      . "Para medio, tema_ayuda, tipo_inmueble, destinacion, uso y factores_importantes usa exactamente un valor de estas listas o déjalo vacío. tema_ayuda: Arriendo o Venta si busca un inmueble; Captacion si ofrece su inmueble para arrendar o vender.\nListas: {$json}";
    if ($images !== []) {
      $note = $text !== '' ? $text : '(sin texto: usa solo las capturas)';
      $parts = [['type' => 'text', 'text' => "Las imágenes son capturas de un chat de WhatsApp entre el cliente y un funcionario de la inmobiliaria. Los mensajes del cliente suelen ser las burbujas de la izquierda (blancas o grises) y los del funcionario las de la derecha (verdes). Toma los datos solo de lo que dijo el cliente; ignora los datos del funcionario, las horas y la barra del teléfono. El nombre o número del encabezado del chat es el del cliente. Si no lees un dato con seguridad, déjalo vacío. El presupuesto solo sale de lo que el cliente dijo que puede pagar, nunca del precio de un inmueble que le enviaron.\n"
        . "De las capturas y del texto, devuelve JSON con estas llaves: transcripcion (copia literal en una sola línea de lo que escribió el cliente con sus datos: nombre, correo, celular, dirección, precios), {$fields}\n\nTexto que agregó el funcionario: {$note}"]];
      foreach (array_slice($images, 0, self::MAX_IMAGES) as $image) {
        $parts[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $image['mime'] . ';base64,' . base64_encode($image['data'])]];
      }
      return [
        ['role' => 'system', 'content' => 'Extraes datos de la conversación de un cliente con una inmobiliaria colombiana para llenar un formulario. No inventes: si un dato no aparece, déjalo vacío. Escribe solo en español con alfabeto latino. Devuelve únicamente JSON válido.'],
        ['role' => 'user', 'content' => $parts],
      ];
    }
    return [
      [
        'role' => 'system',
        'content' => 'Extraes datos de una llamada comercial de una inmobiliaria colombiana para llenar un formulario. No inventes: si un dato no aparece, déjalo vacío. Escribe solo en español con alfabeto latino. Devuelve únicamente JSON válido.',
      ],
      [
        'role' => 'user',
        'content' => "Del texto, devuelve JSON con estas llaves: {$fields}\n\nTexto: {$text}",
      ],
    ];
  }
}
