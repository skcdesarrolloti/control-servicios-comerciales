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
 * - Nombre, celular y correo de la IA solo quedan si aparecen en lo dictado o en lo que transcribió de la captura
 *   (grounded) y si no son de un funcionario activo; el correo se corrige si el proveedor quedó mal ("gmial.con").
 * - Merece tarea siempre, salvo que el cliente diga lo contrario. Si no dijo si es comisionista o cuándo necesita el inmueble,
 *   queda "Por confirmar": nunca se supone.
 * - El presupuesto solo sale de lo que dijo el cliente (nunca del precio del inmueble); si dijo que no tiene, queda en No.
 * - También lee capturas del chat de WhatsApp (hasta 3): se procesan en memoria y van a MiniMax como data URL en base64,
 *   nunca se guardan ni se registran. La IA devuelve además la transcripción de lo que escribió el cliente para pasarle
 *   las mismas reglas de correo y celular.
 */
final class CommercialCallsSmartFill
{
  public const FIXED = ['comisionista' => CommercialCallsService::UNCONFIRMED, 'cliente_inmediato' => CommercialCallsService::UNCONFIRMED, 'merece_ticket' => 'Si'];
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
    'tipo_inmueble' => 'Tipo de inmueble', 'destinacion' => 'Destinación', 'uso' => 'Uso', 'barrio' => 'Barrio', 'otros_barrios' => 'Otros barrios', 'presupuesto' => 'Presupuesto',
    'precio' => 'Precio', 'tiene_presupuesto' => 'Presupuesto', 'factores_importantes' => 'Factores importantes', 'descripcion' => 'Descripción',
    'mes_inmueble' => 'Mes en que lo necesita', 'proposito' => 'Para qué lo quiere',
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
    $staff = self::staff($options);
    $fields = self::rules($text, $staff);
    $ai = false;
    $notice = '';
    if ($this->chat instanceof \Closure || ($this->chat instanceof MiniMaxChat && $this->chat->isConfigured())) {
      try {
        $answer = MiniMaxChat::decodeJson($this->complete($this->messages($text, $options, $images), $images === [] ? 900 : 1400, 0.1));
        if ($answer === null && $images !== []) throw new \RuntimeException('Respuesta sin JSON.');
        $answer ??= [];
        // Lo que la IA transcribió del cliente (y el encabezado del chat) pasa por las mismas reglas de correo y celular.
        $heard = '';
        foreach (['encabezado', 'transcripcion'] as $key) {
          $heard .= ' ' . (is_scalar($answer[$key] ?? null) ? mb_substr((string) $answer[$key], 0, 4000) : '');
        }
        $heard = trim(preg_replace('/\s+/u', ' ', $heard) ?? '');
        // Nombre, celular y correo de la IA solo se aceptan si aparecen en lo dictado o en lo que leyó de la captura.
        $grounded = self::grounded(self::validate($answer, $options), trim($text . ' ' . $heard), $staff);
        $fields = self::reconcileEmail(array_merge($grounded, self::rules($heard, $staff), array_filter($fields, static fn($value): bool => $value !== '')), $grounded);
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

    // Sin nombre de la IA, el que el cliente dijo con "me llamo…" o "mi nombre es…".
    if (!isset($fields['cliente'])) {
      $spoken = self::spokenName($text, $staff);
      if ($spoken !== '') $fields['cliente'] = $spoken;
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
      unset($fields['id_inmueble'], $fields['presupuesto'], $fields['presupuesto_minimo'], $fields['incluye_administracion'], $fields['tiene_presupuesto'], $fields['proposito']);
      if (!in_array($topic, ['Captacion', 'Recaptacion'], true)) unset($fields['precio']);
    }
    $fields += self::FIXED;

    $filled = array_values(array_unique(array_map(static fn(string $key): string => self::LABELS[$key], array_keys(array_intersect_key($fields, self::LABELS)))));
    $wanted = ['cliente', 'celular', 'email', 'medio', 'tema_ayuda'];
    $missing = array_values(array_map(static fn(string $key): string => self::LABELS[$key], array_diff($wanted, array_keys($fields))));
    // Lo que más se equivoca (nombre, celular y correo) se muestra tal cual para revisarlo letra por letra.
    $check = [];
    foreach (['cliente', 'celular', 'email'] as $key) {
      if (is_string($fields[$key] ?? null) && $fields[$key] !== '') $check[] = self::LABELS[$key] . ': ' . $fields[$key];
    }
    return ['campos' => $fields, 'llenados' => $filled, 'faltantes' => $missing, 'verificar' => $check, 'ia' => $ai, 'aviso' => $notice];
  }

  /**
   * @param array<string,mixed> $options
   * @return array{names:list<string>,phones:list<string>,emails:list<string>}
   */
  private static function staff(array $options): array
  {
    $staff = is_array($options['staff'] ?? null) ? $options['staff'] : [];
    $list = static fn(string $key): array => array_values(array_filter(array_map(static fn($item): string => is_scalar($item) ? trim((string) $item) : '', is_array($staff[$key] ?? null) ? $staff[$key] : []), static fn(string $item): bool => $item !== ''));
    return ['names' => $list('names'), 'phones' => $list('phones'), 'emails' => array_map('mb_strtolower', $list('emails'))];
  }

  /** Letras y números sin tildes ni signos, en minúscula: para comparar lo que dijo la IA con lo dictado o leído. */
  private static function plain(string $text): string
  {
    $text = mb_strtolower($text);
    $text = strtr($text, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u']);
    return preg_replace('/[^a-z0-9]+/', '', $text) ?? '';
  }

  /** Dígitos del texto con los números dictados por partes unidos ("300 123 45 67" -> "3001234567"). */
  private static function joinedDigits(string $text): string
  {
    return preg_replace('/(?<=\d)[\s.\-()]+(?=\d)/u', '', $text) ?? $text;
  }

  /**
   * Quita de lo que propuso la IA el nombre, los celulares y el correo que no aparecen en la fuente (los inventó o los
   * leyó mal) o que son de un funcionario.
   * @param array<string,string|list<string>> $fields
   * @param array{names:list<string>,phones:list<string>,emails:list<string>} $staff
   * @return array<string,string|list<string>>
   */
  public static function grounded(array $fields, string $source, array $staff = ['names' => [], 'phones' => [], 'emails' => []]): array
  {
    $plainSource = self::plain(preg_replace('/\b(?:arroba|punto|gui[oó]n|bajo)\b/iu', '', $source) ?? $source);
    $digits = self::joinedDigits($source);
    foreach (['celular', 'celular_wsp'] as $phone) {
      $value = is_string($fields[$phone] ?? null) ? $fields[$phone] : '';
      if ($value === '') continue;
      if (!str_contains($digits, $value) || in_array(substr($value, -10), $staff['phones'], true)) unset($fields[$phone]);
    }
    $email = is_string($fields['email'] ?? null) ? $fields['email'] : '';
    if ($email !== '') {
      [$local, $domain] = explode('@', $email, 2) + [1 => ''];
      $label = explode('.', $domain)[0];
      // El proveedor pudo quedar corregido ("gmial" -> "gmail"): vale si en la fuente está escrito de cualquiera de esas formas.
      $providerSeen = false;
      foreach (array_merge([$label], self::PROVIDER_TYPOS[$label] ?? []) as $variant) {
        $providerSeen = $providerSeen || str_contains($plainSource, self::plain($variant));
      }
      if (in_array($email, $staff['emails'], true) || !str_contains($plainSource, self::plain($local)) || !$providerSeen) {
        unset($fields['email']);
      }
    }
    $name = is_string($fields['cliente'] ?? null) ? self::cleanName($fields['cliente']) : '';
    if ($name === '' || self::isStaffName($name, $staff['names'])) {
      unset($fields['cliente']);
    } else {
      // Cada palabra del nombre debe estar en la fuente: así no se cuela un apellido inventado.
      $plainWords = array_filter(preg_split('/\s+/u', $source) ?: [], static fn(string $word): bool => $word !== '');
      $known = array_flip(array_map(static fn(string $word): string => self::plain($word), $plainWords));
      $words = array_values(array_filter(explode(' ', $name), static fn(string $word): bool => isset($known[self::plain($word)]) || in_array(self::plain($word), self::CONNECTORS, true)));
      $kept = trim(implode(' ', $words));
      if ($kept === '' || in_array(self::plain($kept), self::CONNECTORS, true)) {
        unset($fields['cliente']);
      } else {
        $fields['cliente'] = $kept;
      }
    }
    return $fields;
  }

  /**
   * Un correo dictado por partes ("laura gomez arroba gmail punto com") lo arman las reglas solo con la última palabra
   * ("gomez@gmail.com"); si la IA lo armó completo con el mismo proveedor, va el de la IA.
   * @param array<string,string|list<string>> $fields
   * @param array<string,string|list<string>> $ai
   * @return array<string,string|list<string>>
   */
  private static function reconcileEmail(array $fields, array $ai): array
  {
    $rule = is_string($fields['email'] ?? null) ? $fields['email'] : '';
    $guess = is_string($ai['email'] ?? null) ? $ai['email'] : '';
    if ($rule === '' || $guess === '' || $rule === $guess) return $fields;
    [$ruleLocal, $ruleDomain] = explode('@', $rule, 2) + [1 => ''];
    [$guessLocal, $guessDomain] = explode('@', $guess, 2) + [1 => ''];
    if ($ruleDomain === $guessDomain && strlen($guessLocal) > strlen($ruleLocal) && str_ends_with($guessLocal, $ruleLocal)) {
      $fields['email'] = $guess;
    }
    return $fields;
  }

  private const TITLES = '/^(?:sr|sra|srta|se[nñ]or|se[nñ]ora|se[nñ]orita|don|do[nñ]a|dr|dra|doctor|doctora|ing|ingeniero|ingeniera|lic|arq)\.?\s+/iu';
  private const NOT_NAMES = ['cliente', 'usuario', 'hola', 'buenas', 'buenos dias', 'buenas tardes', 'buenas noches', 'contacto', 'desconocido', 'sin nombre', 'whatsapp', 'skc', 'sucasa', 'skc sucasa', 'skc sucasa inmobiliaria', 'inmobiliaria', 'yo', 'mama', 'papa'];

  /** Nombre limpio: sin emojis, números, títulos (Sr., Doña) ni signos; vacío si no parece un nombre. */
  public static function cleanName(string $name): string
  {
    if (str_contains($name, '@')) return '';
    $name = preg_replace('/[^\p{L}\s\'\-.]+/u', ' ', $name) ?? '';
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    for ($i = 0; $i < 2; $i++) {
      $name = trim(preg_replace(self::TITLES, '', $name) ?? $name);
    }
    $name = trim(str_replace('.', '', $name));
    if (mb_strlen($name) < 2 || preg_match('/\p{L}{2,}/u', $name) !== 1 || in_array(self::plainWords($name), self::NOT_NAMES, true)) return '';
    return mb_convert_case(mb_strtolower(mb_substr($name, 0, 120)), MB_CASE_TITLE);
  }

  private static function plainWords(string $text): string
  {
    return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]+/', '', strtr(mb_strtolower($text), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n'])) ?? '') ?? '');
  }

  /** @param list<string> $staffNames */
  private static function isStaffName(string $name, array $staffNames): bool
  {
    $key = self::plainWords($name);
    foreach ($staffNames as $staff) {
      $other = self::plainWords($staff);
      // El mismo nombre, o el nombre corto de un funcionario ("Kellys Roqueme" de "Kellys Roqueme Camacho").
      if ($other !== '' && ($key === $other || (str_word_count($key) >= 2 && str_starts_with($other . ' ', $key . ' ')))) return true;
    }
    return false;
  }

  private const CONNECTORS = ['de', 'del', 'la', 'las', 'los', 'y'];
  private const NAME_STOP = ['y', 'e', 'con', 'mi', 'el', 'para', 'que', 'celular', 'cel', 'numero', 'número', 'telefono', 'teléfono', 'correo', 'email', 'estoy', 'busco', 'quiero', 'necesito', 'tengo', 'soy', 'me', 'llamo', 'interesado', 'interesada', 'en', 'por', 'desde', 'y', 'mi', 'es'];

  /**
   * Nombre dicho por el cliente: "me llamo Laura Gómez", "mi nombre es…", "le habla Laura Gómez". Hasta cuatro palabras
   * sin contar "de", "del", "la"… ("Juan Camilo de la Hoz"). "Habla con…" no cuenta: suele ser el funcionario.
   * @param array{names?:list<string>} $staff
   */
  public static function spokenName(string $text, array $staff = ['names' => [], 'phones' => [], 'emails' => []]): string
  {
    if (preg_match('/\b(?:me\s+llamo|mi\s+nombre\s+es|le\s+habla|les\s+habla)\s+([\p{L}\'\-]+(?:\s+[\p{L}\'\-]+){0,7})/iu', $text, $match) !== 1) return '';
    $words = [];
    $counted = 0;
    foreach (preg_split('/\s+/u', $match[1]) ?: [] as $word) {
      $lower = mb_strtolower($word);
      if (in_array($lower, self::NAME_STOP, true)) break;
      $words[] = $word;
      if (!in_array($lower, self::CONNECTORS, true) && ++$counted >= 4) break;
    }
    while ($words !== [] && in_array(mb_strtolower((string) end($words)), self::CONNECTORS, true)) array_pop($words);
    $name = self::cleanName(implode(' ', $words));
    return $name !== '' && !self::isStaffName($name, $staff['names'] ?? []) ? $name : '';
  }

  /**
   * Correo y celular por reglas: el dictado los trae como "laura arroba gmail punto com" y "300 123 45 67".
   * @return array<string,string>
   */
  public static function rules(string $text, array $staff = ['names' => [], 'phones' => [], 'emails' => []]): array
  {
    $out = [];
    // Los proveedores dictados por partes: "g mail", "hot mail", "out look".
    $spoken = preg_replace(['/\bg\s+mail\b/iu', '/\bhot\s+mail\b/iu', '/\bout\s+look\b/iu', '/\bi\s+cloud\b/iu'], ['gmail', 'hotmail', 'outlook', 'icloud'], $text) ?? $text;
    $spoken = preg_replace('/\s*\barroba\b\s*/iu', '@', $spoken) ?? $spoken;
    // Antes de la arroba también se dicta: "laura punto gomez", "laura guion bajo gomez", "laura guion gomez".
    $spoken = preg_replace('/\s+gui[oó]n\s+bajo\s+(?=[\p{L}0-9._%+-]*@)/iu', '_', $spoken) ?? $spoken;
    $spoken = preg_replace('/\s+gui[oó]n\s+(?=[\p{L}0-9._%+-]*@)/iu', '-', $spoken) ?? $spoken;
    $spoken = preg_replace('/\s+punto\s+(?=[\p{L}0-9._%+-]*@)/iu', '.', $spoken) ?? $spoken;
    $spoken = preg_replace('/\s*@\s*/u', '@', $spoken) ?? $spoken;
    $staffEmails = array_map('mb_strtolower', $staff['emails'] ?? []);
    if (preg_match_all('/([\p{L}0-9._%+-]+)@([\p{L}0-9-]+(?:\s*(?:\.|\bpunto\b)\s*[\p{L}0-9-]+)+)/iu', $spoken, $matches, PREG_SET_ORDER)) {
      foreach ($matches as $match) {
        $domain = preg_replace('/\s*(?:\.|\bpunto\b)\s*/iu', '.', $match[2]) ?? $match[2];
        $email = self::normalizeEmail($match[1] . '@' . $domain);
        if ($email !== '' && !in_array($email, $staffEmails, true)) {
          $out['email'] = $email;
          break;
        }
      }
    }
    // El primer celular colombiano que no sea de un funcionario (las capturas y lo dictado suelen traer el de quien atiende).
    if (preg_match_all('/(?<!\d)(?:\+?\s*57[\s.-]*)?(3\d{2}(?:[\s.-]*\d){7})(?!\d)/u', $text, $matches, PREG_SET_ORDER)) {
      foreach ($matches as $match) {
        $digits = preg_replace('/\D+/', '', $match[1]) ?? '';
        if ($digits !== '' && !in_array($digits, $staff['phones'] ?? [], true)) {
          $out['celular'] = $digits;
          break;
        }
      }
    }
    return $out;
  }

  /** Errores frecuentes al dictar o al leer una captura en los proveedores de correo más usados. */
  private const PROVIDER_TYPOS = [
    'gmail' => ['gmial', 'gmal', 'gamil', 'gmai', 'gmaill', 'gmeil', 'gnail', 'gmall', 'jmail', 'gemail', 'gimail'],
    'hotmail' => ['hotmial', 'hotmal', 'homail', 'hotmai', 'hotmaill', 'hotmeil', 'jotmail', 'hormail', 'hotamil', 'hotnail'],
    'outlook' => ['outlok', 'outllok', 'outloo', 'otlook', 'autlook', 'outlookk'],
    'yahoo' => ['yaho', 'yahooo', 'yhaoo', 'yahho', 'yajoo'],
    'icloud' => ['iclod', 'icloude', 'icoud'],
  ];

  /**
   * Correo en minúscula, sin espacios ni tildes, con el proveedor corregido si quedó mal dictado o mal leído
   * ("gmial.com", "gmail.con", "hotmail.co" -> .com). Vacío si no es un correo válido.
   */
  public static function normalizeEmail(string $email): string
  {
    $email = mb_strtolower(preg_replace('/\s+/u', '', trim($email)) ?? '');
    $email = strtr($email, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    $email = trim($email, '.,;:');
    if (substr_count($email, '@') !== 1) return '';
    [$local, $domain] = explode('@', $email);
    $labels = explode('.', $domain);
    foreach (self::PROVIDER_TYPOS as $provider => $typos) {
      if (in_array($labels[0], $typos, true)) $labels[0] = $provider;
    }
    // Los grandes proveedores no usan .co, .con ni .cm: es la terminación .com mal dictada o leída.
    if (count($labels) === 2 && isset(self::PROVIDER_TYPOS[$labels[0]]) && in_array($labels[1], ['co', 'con', 'cm', 'om', 'comm', 'cpm', 'vom', 'xom', 'coom'], true)) {
      $labels[1] = 'com';
    }
    $email = $local . '@' . implode('.', $labels);
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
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
    $name = self::cleanName($text('cliente', 120));
    if ($name !== '') $out['cliente'] = $name;
    foreach (['celular', 'celular_wsp'] as $phone) {
      $digits = preg_replace('/\D+/', '', $text($phone)) ?? '';
      if (str_starts_with($digits, '57') && strlen($digits) === 12) $digits = substr($digits, 2);
      if (strlen($digits) >= 7 && strlen($digits) <= 15) $out[$phone] = $digits;
    }
    $email = self::normalizeEmail($text('email'));
    if ($email !== '') $out['email'] = $email;
    // Tipo de cliente: solo cuando lo dijo claro; si no, quedan los valores de siempre (FIXED).
    $agent = MedioResolver::key($text('comisionista'));
    if (in_array($agent, ['si', 'no'], true)) $out['comisionista'] = $agent === 'si' ? 'Si' : 'No';
    if (MedioResolver::key($text('cliente_inmediato')) === 'si') $out['cliente_inmediato'] = 'Si';
    if (MedioResolver::key($text('cliente_inmediato')) === 'no') {
      $out['cliente_inmediato'] = 'No';
      $month = $pick($text('mes_inmueble'), is_array($options['meses'] ?? null) ? $options['meses'] : []);
      if ($month !== '') $out['mes_inmueble'] = $month;
    }
    $country = preg_replace('/\D+/', '', $text('indicativo')) ?? '';
    if ($country !== '' && in_array($country, array_column($options['paises'] ?? [], 'value'), true)) $out['indicativo'] = $country;
    foreach (['medio' => 'medios', 'tema_ayuda' => 'temas', 'tipo_inmueble' => 'tipos', 'destinacion' => 'destinaciones', 'uso' => 'usos', 'proposito' => 'propositos'] as $field => $list) {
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
    // Un mínimo solo vale con su máximo y si es menor (dijo un rango).
    $minimum = (int) (preg_replace('/\D+/', '', $text('presupuesto_minimo')) ?? '');
    if ($minimum >= 100000 && isset($out['presupuesto']) && $minimum < (int) $out['presupuesto']) $out['presupuesto_minimo'] = (string) $minimum;
    $fee = MedioResolver::key($text('incluye_administracion'));
    if (in_array($fee, ['si', 'no'], true)) $out['incluye_administracion'] = $fee === 'si' ? 'Si' : 'No';
    $factors = [];
    foreach (is_array($answer['factores_importantes'] ?? null) ? $answer['factores_importantes'] : [] as $factor) {
      $value = is_scalar($factor) ? $pick((string) $factor, is_array($options['factores'] ?? null) ? $options['factores'] : []) : '';
      if ($value !== '') $factors[] = $value;
    }
    if ($factors !== []) $out['factores_importantes'] = array_values(array_unique($factors));
    $neighborhood = $text('barrio', 80);
    if ($neighborhood !== '') $out['barrio'] = mb_convert_case(mb_strtolower($neighborhood), MB_CASE_TITLE);
    // Otros barrios que también le sirven: solo los del catálogo.
    $others = [];
    foreach (is_array($answer['otros_barrios'] ?? null) ? $answer['otros_barrios'] : [] as $place) {
      $value = is_scalar($place) ? $pick((string) $place, is_array($options['barrios'] ?? null) ? $options['barrios'] : []) : '';
      if ($value !== '' && MedioResolver::key($value) !== MedioResolver::key($neighborhood)) $others[] = $value;
    }
    if ($others !== []) $out['otros_barrios'] = array_values(array_unique($others));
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
      'mes_inmueble' => $options['meses'] ?? [],
      'proposito' => array_values(array_filter($options['propositos'] ?? [], static fn($item): bool => is_string($item) && mb_strtolower($item) !== 'otro')),
    ];
    $json = json_encode($lists, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    $fields = "cliente (nombre completo de la persona), celular (solo dígitos, sin indicativo), celular_wsp (solo si dio otro número de WhatsApp), email, indicativo (código de país, 57 para Colombia), medio, tema_ayuda, tipo_inmueble, destinacion, uso, id_inmueble (código del inmueble si lo menciona), barrio (el barrio o sector donde busca o donde está su inmueble; uno solo, el que más le interesa), otros_barrios (arreglo con los demás barrios donde dijo que también buscaría), presupuesto (pesos, solo dígitos, lo que puede pagar en arriendo o compra; si dio un rango, el valor más alto; vacío si no lo dijo), presupuesto_minimo (el valor más bajo, solo si dio un rango), incluye_administracion (Si o No, solo si dijo si ese valor ya incluye la administración), tiene_presupuesto (No solo si dijo que aún no tiene presupuesto definido; si no, vacío), precio (pesos, solo dígitos, el valor de su inmueble si quiere que se lo arrienden o vendan), factores_importantes (arreglo), proposito (para qué quiere el inmueble quien busca: vivir, su negocio, invertir; solo si lo dijo), comisionista (Si solo si dijo que es comisionista o que busca para un cliente suyo; No solo si dijo que no lo es o que el inmueble es para él, su familia o su empresa; si no lo dijo, vacío), cliente_inmediato (Si solo si dijo que lo necesita ya o lo antes posible; No solo si dijo que lo necesita más adelante; si no dijo cuándo, vacío), mes_inmueble (el mes en que lo necesita, si lo dijo) y descripcion (dos o tres frases en tercera persona con lo que busca: zona, características y condiciones).\n"
      . "Para medio, tema_ayuda, tipo_inmueble, destinacion, uso, proposito, mes_inmueble y factores_importantes usa exactamente un valor de estas listas o déjalo vacío. tema_ayuda: Arriendo o Venta si busca un inmueble; Captacion si ofrece su inmueble para arrendar o vender.\n"
      . "Nombre, celular y correo son los datos que más se equivocan: cópialos exactamente como aparecen, letra por letra y dígito por dígito, sin completarlos, corregirlos ni deducirlos (no armes el correo con el nombre ni el nombre con el correo). cliente: nombre y apellidos tal como los dijo o escribió, sin títulos (señor, doña), apodos ni emojis; nunca el nombre del funcionario, de la inmobiliaria (SKC SuCasa) ni de un portal. celular: el del cliente, en Colombia 10 dígitos que empiezan por 3; nunca el de la inmobiliaria ni el del funcionario. Si un dato no está completo o no lo lees con seguridad, déjalo vacío: es mejor vacío que equivocado.\nListas: {$json}";
    if ($images !== []) {
      $note = $text !== '' ? $text : '(sin texto: usa solo las capturas)';
      $parts = [['type' => 'text', 'text' => "Las imágenes son capturas de un chat de WhatsApp entre el cliente y un funcionario de la inmobiliaria. Los mensajes del cliente suelen ser las burbujas de la izquierda (blancas o grises) y los del funcionario las de la derecha (verdes). Toma los datos solo de lo que dijo el cliente; ignora los datos del funcionario, las horas y la barra del teléfono. El nombre o número del encabezado del chat es el del cliente. Si no lees un dato con seguridad, déjalo vacío. El presupuesto solo sale de lo que el cliente dijo que puede pagar, nunca del precio de un inmueble que le enviaron.\n"
        . "Primero transcribe y después llena los campos solo con lo transcrito. De las capturas y del texto, devuelve JSON con estas llaves: encabezado (nombre o número tal como aparece arriba en el chat, con el + y los espacios), transcripcion (copia literal en una sola línea de lo que escribió el cliente con sus datos: nombre, correo, celular, dirección, precios), {$fields}\n\nTexto que agregó el funcionario: {$note}"]];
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
