<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;

/**
 * IA de Ingresar inmueble (MiniMax, como el llenado inteligente de llamadas):
 * - write(): título y descripción para publicar, con todo lo que ya tiene el formulario y, como referencia de estilo,
 *   títulos de inmuebles parecidos ya registrados. Hasta MAX_TEXTS veces por tarea (se cuenta en el servidor).
 * - fill(): lo que el funcionario dicta o escribe del inmueble se vuelve campos del formulario, solo con valores de sus
 *   catálogos. La IA recibe lo que el formulario ya tiene: eso no se cambia (los campos llenos se dejan como están y, si
 *   lo dictado es distinto, se avisa en "diferencias") y las características solo se suman. Los alrededores también
 *   pueden salir de los comunes del barrio; las zonas sociales son de la copropiedad y solo se marcan si se dicen.
 * La IA nunca inventa: lo que no se dijo se deja vacío y el funcionario revisa antes de guardar.
 */
final class CommercialPropertyAssistant
{
  public const MAX_TEXTS = 5;
  /** El texto dañado se vuelve a pedir solo si el primer intento no pasó de este tiempo (segundos). */
  private const RETRY_WITHIN = 22;

  /** Campos de una opción que la IA puede llenar (valor del catálogo). */
  private const CHOICES = ['tipo_oferta', 'tipo_inmueble', 'destinacion', 'pertenece_regimen', 'tiene_parqueadero', 'tiene_deposito', 'tiene_vigilancia', 'amoblado', 'estrato', 'administracion_incluida'];
  /** Campos numéricos. */
  private const NUMBERS = ['habitaciones', 'banos', 'parqueaderos', 'piso', 'area_construida', 'area_privada', 'area_terreno', 'precio_arriendo', 'precio_venta', 'precio_administracion', 'ano_construccion'];
  /** Características (varias opciones del catálogo). */
  private const FEATURES = ['interiores', 'exteriores', 'alrededores', 'zonas_sociales'];

  /** @param MiniMaxChat|\Closure(list<array{role:string,content:string}>,int,float):string|null $chat La IA (en las pruebas, una función que responde). */
  public function __construct(private Database $db, private CommercialPropertyEntryService $entry, private MiniMaxChat|\Closure|null $chat) {}

  /**
   * @param array<string,mixed> $input Lo que lleva el formulario.
   * @return array{titulo:string,descripcion:string,restantes:int}
   */
  public function write(int $taskId, array $input): array
  {
    $this->entry->task($taskId);
    $used = (int) ($_SESSION['scm_property_ai_texts'][$taskId] ?? 0);
    if ($used >= self::MAX_TEXTS) throw new \InvalidArgumentException('Ya usaste las ' . self::MAX_TEXTS . ' generaciones con IA de esta tarea. Ajusta el título y la descripción a mano.');
    $summary = $this->summary($input);
    if (count($summary) < 4) throw new \InvalidArgumentException('Llena primero los datos del inmueble (tipo, oferta, espacios, ubicación y características) para que la IA tenga con qué escribir.');
    $chat = $this->chat();
    $examples = $this->similarTitles($input);
    $messages = [
      ['role'=>'system', 'content'=>"Eres redactor inmobiliario de SKC SuCasa Inmobiliaria en Colombia. Escribes en español de Colombia, en tercera persona y con trato de usted, claro y atractivo, sin exagerar, pensando en el posicionamiento en buscadores (SEO).\n"
        . "Reglas: usa SOLO los datos dados (nunca inventes características, medidas, precios ni lugares); no pongas datos de contacto, teléfonos, correos ni enlaces; no uses emojis ni mayúsculas sostenidas; no digas \"asesor\".\n"
        . "Privacidad: nunca escribas el nombre del conjunto, edificio o copropiedad, ni la dirección, ni puntos de referencia, ni tiendas o negocios con nombre propio, ni la torre o el número del apartamento: la ubicación va solo con el barrio y la ciudad.\n"
        . "Caracteres: solo letras, números y puntuación común (. , : ; ( ) -). Nada de símbolos como ², ·, •, comillas, viñetas ni barras; las áreas se escriben m2. Todo en español, sin palabras en inglés (colegios, iglesias, supermercados, centros comerciales).\n"
        . "Si dos datos no coinciden (por ejemplo la antigüedad y la edad del inmueble), no menciones ninguno ni señales la diferencia.\n"
        . "Título (SEO): entre 50 y 70 caracteres, sin punto final; empieza por el tipo de inmueble y la oferta, y lleva el barrio y la ciudad (por ejemplo: Apartamento en arriendo en Manga, Cartagena, con 2 habitaciones).\n"
        . "Descripción (SEO): 2 a 4 párrafos cortos (entre 500 y 1100 caracteres); el primero dice con naturalidad el tipo de inmueble, la oferta, el barrio y la ciudad; luego espacios, características destacadas, zonas sociales y alrededores en general, y cierra invitando a agendar una visita.\n"
        . "Responde SOLO un objeto JSON: {\"titulo\": \"...\", \"descripcion\": \"...\"}."],
      ['role'=>'user', 'content'=>"Datos del inmueble:\n- " . implode("\n- ", $summary)
        . ($examples !== [] ? "\n\nTítulos de inmuebles parecidos ya publicados (solo como referencia de estilo, no los copies):\n- " . implode("\n- ", $examples) : '')
        . ($used > 0 ? "\n\nEs la versión " . ($used + 1) . ": escribe una distinta a las anteriores." : '')],
    ];
    // A veces el modelo devuelve texto dañado (palabras en inglés, pedazos pegados como "conEQ" o "para-IP"): se
    // vuelve a pedir una vez más con menos temperatura y, si sigue dañado, no se entrega ni se cuenta la versión. El
    // segundo intento solo va si el primero fue rápido: dos esperas largas pasan del tiempo que da el servidor web.
    $title = $text = '';
    $started = microtime(true);
    foreach ([$used > 0 ? 0.7 : 0.5, 0.3] as $attempt => $temperature) {
      if ($attempt > 0 && microtime(true) - $started > self::RETRY_WITHIN) break;
      $answer = MiniMaxChat::decodeJson($chat($messages, 1200, $temperature)) ?? [];
      $title = rtrim(self::plain((string) ($answer['titulo'] ?? '')), '.');
      $text = self::plain((string) ($answer['descripcion'] ?? ''));
      if ($title !== '' && $text !== '' && !self::garbled($title . "\n" . $text) && !self::revealsLocation($title . "\n" . $text, $input)) break;
      $title = $text = '';
    }
    if ($title === '' || $text === '') throw new \RuntimeException('La IA devolvió un texto con errores. Intenta de nuevo; no se contó como versión.');
    $_SESSION['scm_property_ai_texts'][$taskId] = $used + 1;
    return ['titulo'=>mb_substr($title, 0, 120), 'descripcion'=>mb_substr($text, 0, 4000), 'restantes'=>self::MAX_TEXTS - $used - 1];
  }

  /**
   * Texto dañado por el modelo: palabras en inglés frecuentes, minúsculas pegadas a siglas ("conEQ", "queVI"),
   * guion seguido de sigla ("para-IP") o caracteres de otros alfabetos.
   */
  public static function garbled(string $text): bool
  {
    return preg_match('/\b(the|and|with|for|framework|surroundings?|sorroundings?|comfortable|located|features?|amenities|nearby|bedrooms?|bathrooms?|supermarkets?|parking|rooftop|colleges?|churche?s?|schools?|malls?|shopping|downtown)\b/iu', $text) === 1
      || preg_match('/\p{Ll}{2,}\p{Lu}{2,}\b/u', $text) === 1
      || preg_match('/\p{L}-\p{Lu}{2,}\b/u', $text) === 1
      || preg_match('/[\p{Han}\p{Cyrillic}\p{Arabic}\p{Hangul}\p{Hiragana}\p{Katakana}]/u', $text) === 1;
  }

  /**
   * Texto limpio para publicar (SEO): sin HTML ni símbolos raros. "m²" pasa a "m2", los guiones tipográficos al común,
   * "·" a coma y se quitan comillas, viñetas, emojis y demás símbolos; se conservan los saltos de párrafo.
   */
  public static function plain(string $text): string
  {
    $text = strtr(strip_tags($text), ['²'=>'2', '³'=>'3', '–'=>'-', '—'=>'-', '…'=>'...', '·'=>',', '/'=>' o ', "\u{00A0}"=>' ']);
    $text = (string) preg_replace('/[^\p{L}\p{N}\s.,:;()¿?¡!%$-]/u', '', $text);
    $text = (string) preg_replace('/[ \t]+/u', ' ', $text);
    $text = (string) preg_replace('/ *\n */u', "\n", $text);
    $text = (string) preg_replace('/\n{3,}/u', "\n\n", $text);
    $text = (string) preg_replace('/ ([.,:;])/u', '$1', $text);
    return trim((string) preg_replace('/,{2,}/u', ',', $text));
  }

  /**
   * El texto nombra el conjunto, el punto de referencia o la dirección del formulario: le daría la ubicación al cliente.
   * @param array<string,mixed> $input
   */
  public static function revealsLocation(string $text, array $input): bool
  {
    $haystack = CommercialPropertyNeighborhoodService::normalize($text);
    foreach (['nombre_del_conjunto', 'punto_referencia', 'direccion_completa', 'direccion_fisica'] as $field) {
      $value = is_scalar($input[$field] ?? null) ? CommercialPropertyNeighborhoodService::normalize((string) $input[$field]) : '';
      if (mb_strlen($value) >= 4 && str_contains($haystack, $value)) return true;
    }
    return false;
  }

  /** Generaciones que le quedan a la tarea en esta sesión. */
  public static function remaining(int $taskId): int
  {
    return max(0, self::MAX_TEXTS - (int) ($_SESSION['scm_property_ai_texts'][$taskId] ?? 0));
  }

  /**
   * @param array<string,mixed> $input Lo que lleva el formulario (barrio y ciudad para usar lo que se sabe del barrio).
   * @return array{campos:array<string,string|list<string>>,llenados:list<string>,diferencias:list<string>}
   */
  public function fill(int $taskId, string $text, array $input): array
  {
    $this->entry->task($taskId);
    $text = trim(mb_substr((string) preg_replace('/\s+/u', ' ', $text), 0, 4000));
    // En Características (alcance=caracteristicas) solo se dicta lo que tiene el inmueble: piscina, canchas, árboles…
    $onlyFeatures = is_scalar($input['alcance'] ?? null) && (string) $input['alcance'] === 'caracteristicas';
    if (mb_strlen($text) < ($onlyFeatures ? 4 : 15)) throw new \InvalidArgumentException($onlyFeatures ? 'Dicta lo que tiene el inmueble (por ejemplo piscina, canchas, árboles, cine).' : 'Dicta o escribe lo que falta del inmueble (por ejemplo habitaciones, baños, área y sus características).');
    $options = $this->entry->options();
    $catalog = [];
    foreach ($onlyFeatures ? self::FEATURES : array_merge(self::CHOICES, self::FEATURES) as $field) $catalog[$field] = array_map(static fn(array $choice): string => $choice['value'] === $choice['label'] ? $choice['value'] : $choice['value'] . ' = ' . $choice['label'], $options[$field] ?? []);
    $known = [];
    $barrio = is_scalar($input['barrio'] ?? null) ? trim((string) $input['barrio']) : '';
    if ($barrio !== '') {
      try {
        $stats = $this->entry->neighborhoodSuggestions($taskId, ['barrio'=>$barrio, 'ciudad'=>(string) ($input['ciudad'] ?? ''), 'pais'=>(string) ($input['pais'] ?? ''), 'tipo_inmueble'=>(string) (is_scalar($input['tipo_inmueble'] ?? null) ? $input['tipo_inmueble'] : '')]);
        if ($stats['common']['alrededores'] ?? []) $known[] = 'alrededores más comunes en ' . $barrio . ': ' . implode(', ', array_slice(array_keys($stats['common']['alrededores']), 0, 10));
      } catch (\InvalidArgumentException) {}
    }
    $messages = [
      ['role'=>'system', 'content'=>"Conviertes lo que un funcionario inmobiliario dicta sobre un inmueble en los campos de un formulario.\n"
        . "Reglas: usa SOLO lo que dice el texto; si algo no se menciona, no lo incluyas. Para campos de opción y características usa EXACTAMENTE uno de los valores del catálogo (lo que va antes de \" = \"). "
        . "Números sin puntos ni símbolos (precios en pesos colombianos completos: \"2 millones\" = 2000000). Sí/No van como el catálogo (Si o No).\n"
        . "Alrededores: además de lo mencionado, puedes agregar los más comunes del barrio solo si el texto dice que el inmueble está en ese barrio. Zonas sociales y características internas o externas: SOLO las que el texto menciona.\n"
        . "El formulario ya tiene algunos datos: no los repitas salvo que el texto diga claramente otro valor.\n"
        . ($onlyFeatures ? "Solo se llenan características (interiores, exteriores, alrededores y zonas sociales): ubica cada cosa mencionada en la lista que corresponda. Ignora precios, áreas y demás datos.\n" : '')
        . "Responde SOLO un objeto JSON con los campos que puedas llenar, por ejemplo " . ($onlyFeatures ? "{\"zonas_sociales\": [\"Piscina\"], \"alrededores\": [\"Parques\"]}" : "{\"habitaciones\": 3, \"interiores\": [\"Sala\"]}") . "."],
      ['role'=>'user', 'content'=>"Catálogos:\n" . implode("\n", array_map(static fn(string $field, array $values): string => $field . ': ' . implode(' | ', $values), array_keys($catalog), $catalog))
        . ($onlyFeatures ? '' : "\nCampos numéricos: " . implode(', ', self::NUMBERS))
        . (($filled = $this->summary($input)) !== [] ? "\n\nLo que ya tiene el formulario:\n- " . implode("\n- ", $filled) : '')
        . ($known !== [] ? "\n\nLo que se sabe del barrio:\n- " . implode("\n- ", $known) : '')
        . "\n\nTexto del funcionario:\n" . $text],
    ];
    $answer = MiniMaxChat::decodeJson(($this->chat())($messages, 1200, 0.1)) ?? [];
    $fields = [];
    foreach ($onlyFeatures ? [] : self::CHOICES as $field) {
      $value = $this->choice($answer[$field] ?? null, $options[$field] ?? []);
      if ($value !== '') $fields[$field] = $value;
    }
    foreach ($onlyFeatures ? [] : self::NUMBERS as $field) {
      $raw = $answer[$field] ?? null;
      if (is_string($raw)) $raw = str_replace(['.', ',', '$', ' '], ['', '.', '', ''], $raw);
      if (is_numeric($raw) && (float) $raw >= 0 && (float) $raw < 1e13) $fields[$field] = (string) (0 + $raw);
    }
    foreach (self::FEATURES as $field) {
      $values = [];
      foreach ((array) ($answer[$field] ?? []) as $item) {
        $value = $this->choice($item, $options[$field] ?? []);
        if ($value !== '') $values[] = $value;
      }
      if ($values !== []) $fields[$field] = array_values(array_unique($values));
    }
    // Lo que ya está lleno no se cambia: si la IA trae otro valor, se avisa; las características solo se suman.
    $differences = [];
    $labels = array_column(CommercialPropertyEntryService::definition()['fields'], 'label', 'name');
    foreach ($fields as $field => $value) {
      $current = $input[$field] ?? null;
      if (is_array($value)) {
        $have = array_map('strval', array_filter(is_array($current) ? $current : [], 'is_scalar'));
        $new = array_values(array_diff($value, $have));
        if ($new === []) unset($fields[$field]); else $fields[$field] = $new;
        continue;
      }
      $current = is_scalar($current) ? trim((string) $current) : '';
      if ($current === '') continue;
      unset($fields[$field]);
      if (in_array($field, self::NUMBERS, true) ? (float) str_replace(['.', ',', '$', ' '], ['', '.', '', ''], $current) === (float) $value : $current === $value) continue;
      $choices = array_column($options[$field] ?? [], 'label', 'value');
      $label = CommercialPropertyEntryService::LABELS[$field] ?? ($labels[$field] ?? $field);
      $differences[] = $label . ': dijiste ' . ($choices[$value] ?? $value) . ' y el formulario tiene ' . ($choices[$current] ?? $current);
    }
    return ['campos'=>$fields, 'llenados'=>array_keys($fields), 'diferencias'=>$differences];
  }

  /** Valor del catálogo que corresponde a lo que respondió la IA (por valor o por etiqueta, sin tildes ni mayúsculas). */
  private function choice(mixed $raw, array $choices): string
  {
    if (!is_scalar($raw) || trim((string) $raw) === '') return '';
    $wanted = CommercialPropertyNeighborhoodService::normalize((string) $raw);
    foreach ($choices as $choice) {
      if (CommercialPropertyNeighborhoodService::normalize($choice['value']) === $wanted || CommercialPropertyNeighborhoodService::normalize($choice['label']) === $wanted) return $choice['value'];
    }
    return '';
  }

  /**
   * Datos del formulario en palabras (etiquetas de los catálogos), para que la IA escriba sin adivinar.
   * @param array<string,mixed> $input
   * @return list<string>
   */
  private function summary(array $input): array
  {
    $options = $this->entry->options();
    $lines = [];
    foreach (CommercialPropertyEntryService::definition()['fields'] as $field) {
      $name = $field['name'];
      if (in_array($name, ['id_ticket', 'id_propietario', 'titulo', 'descripcion', 'observaciones_internas', 'nombre_del_conjunto', 'punto_referencia', 'restricciones', 'referencia_catastral', 'matricula_inmobiliaria', 'avaluo_catastral', 'fecha_avaluo', 'codigo_anterior', 'latitud', 'longitud', 'codigo_postal', 'ruta', 'direccion_completa', 'direccion_fisica', 'presenta-aviso', 'desea_aviso', 'procedencia', 'tipo_captacion', 'id_pph', 'responsable_iva'], true) || $field['type'] === 'media' || str_starts_with($name, 'horario') || str_ends_with($name, '_llaves') || str_ends_with($name, '_per')) continue;
      $raw = $input[$name] ?? null;
      $values = array_values(array_filter(array_map(static fn($item): string => is_scalar($item) ? trim((string) $item) : '', is_array($raw) ? $raw : [$raw]), static fn(string $value): bool => $value !== ''));
      if ($values === []) continue;
      $labels = array_column($options[$name] ?? [], 'label', 'value');
      $values = array_map(static fn(string $value): string => (string) ($labels[$value] ?? $value), $values);
      $label = ['interiores'=>'Características internas', 'exteriores'=>'Características externas', 'alrededores'=>'Alrededores', 'zonas_sociales'=>'Zonas sociales', 'tipo_apartamento'=>'Tipo de apartamento'][$name] ?? $field['label'];
      $lines[] = str_replace('m²', 'm2', $label) . ': ' . mb_substr(implode(', ', $values), 0, 400);
    }
    return $lines;
  }

  /** Hasta 5 títulos de inmuebles del mismo barrio (o ciudad) y tipo, como referencia de estilo. @return list<string> */
  private function similarTitles(array $input): array
  {
    $barrio = is_scalar($input['barrio'] ?? null) ? trim((string) $input['barrio']) : '';
    $city = is_scalar($input['ciudad'] ?? null) ? trim((string) $input['ciudad']) : '';
    if ($barrio === '' && $city === '') return [];
    try {
      $rows = $this->db->getCol('SELECT p.post_title FROM `' . $this->db->table('jet_cct_inmuebles') . '` i JOIN `' . $this->db->table('posts') . '` p ON p.ID = i.codigo WHERE p.post_status = ? AND ' . ($barrio !== '' ? 'i.barrio = ?' : 'i.ciudad = ?') . ' AND p.post_title <> \'\' ORDER BY p.ID DESC LIMIT 5', ['publish', $barrio !== '' ? $barrio : $city]);
    } catch (\Throwable) { return []; }
    return array_values(array_filter(array_map(static fn($title): string => mb_substr(trim(strip_tags((string) $title)), 0, 120), $rows)));
  }

  /** @return \Closure(list<array{role:string,content:string}>,int,float):string */
  private function chat(): \Closure
  {
    if ($this->chat instanceof \Closure) return $this->chat;
    if (!$this->chat instanceof MiniMaxChat || !$this->chat->isConfigured()) throw new \RuntimeException('La IA no está configurada (MINIMAX_API_KEY). Escribe los datos a mano.');
    return $this->chat->complete(...);
  }
}
