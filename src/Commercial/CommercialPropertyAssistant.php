<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;

/**
 * IA de Ingresar inmueble (MiniMax, como el llenado inteligente de llamadas):
 * - write(): título y descripción para publicar, con todo lo que ya tiene el formulario y, como referencia de estilo,
 *   títulos de inmuebles parecidos ya registrados. Hasta MAX_TEXTS veces por tarea (se cuenta en el servidor).
 * - fill(): lo que el funcionario dicta o escribe del inmueble se vuelve campos del formulario, solo con valores de sus
 *   catálogos; los alrededores y las zonas sociales también pueden salir de lo que tienen los inmuebles del barrio.
 * La IA nunca inventa: lo que no se dijo se deja vacío y el funcionario revisa antes de guardar.
 */
final class CommercialPropertyAssistant
{
  public const MAX_TEXTS = 5;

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
      ['role'=>'system', 'content'=>"Eres redactor inmobiliario de SKC SuCasa Inmobiliaria en Colombia. Escribes en español de Colombia, en tercera persona y con trato de usted, claro y atractivo, sin exagerar.\n"
        . "Reglas: usa SOLO los datos dados (nunca inventes características, medidas, precios ni lugares); no pongas datos de contacto, teléfonos, correos ni enlaces; no uses emojis ni mayúsculas sostenidas; no digas \"asesor\".\n"
        . "Título: máximo 80 caracteres, con el tipo de inmueble, la oferta y el barrio o la zona.\n"
        . "Descripción: 2 a 4 párrafos cortos (entre 500 y 1100 caracteres): espacios, características destacadas, zonas sociales y alrededores, y cierra invitando a agendar una visita.\n"
        . "Responde SOLO un objeto JSON: {\"titulo\": \"...\", \"descripcion\": \"...\"}."],
      ['role'=>'user', 'content'=>"Datos del inmueble:\n- " . implode("\n- ", $summary)
        . ($examples !== [] ? "\n\nTítulos de inmuebles parecidos ya publicados (solo como referencia de estilo, no los copies):\n- " . implode("\n- ", $examples) : '')
        . ($used > 0 ? "\n\nEs la versión " . ($used + 1) . ": escribe una distinta a las anteriores." : '')],
    ];
    $answer = MiniMaxChat::decodeJson($chat($messages, 1200, $used > 0 ? 0.8 : 0.5)) ?? [];
    $title = trim(strip_tags((string) ($answer['titulo'] ?? '')));
    $text = trim(strip_tags((string) ($answer['descripcion'] ?? '')));
    if ($title === '' || $text === '') throw new \RuntimeException('La IA no devolvió el título y la descripción. Intenta de nuevo.');
    $_SESSION['scm_property_ai_texts'][$taskId] = $used + 1;
    return ['titulo'=>mb_substr($title, 0, 120), 'descripcion'=>mb_substr($text, 0, 4000), 'restantes'=>self::MAX_TEXTS - $used - 1];
  }

  /** Generaciones que le quedan a la tarea en esta sesión. */
  public static function remaining(int $taskId): int
  {
    return max(0, self::MAX_TEXTS - (int) ($_SESSION['scm_property_ai_texts'][$taskId] ?? 0));
  }

  /**
   * @param array<string,mixed> $input Lo que lleva el formulario (barrio y ciudad para usar lo que se sabe del barrio).
   * @return array{campos:array<string,string|list<string>>,llenados:list<string>}
   */
  public function fill(int $taskId, string $text, array $input): array
  {
    $this->entry->task($taskId);
    $text = trim(mb_substr((string) preg_replace('/\s+/u', ' ', $text), 0, 4000));
    if (mb_strlen($text) < 15) throw new \InvalidArgumentException('Dicta o escribe un poco más de cómo es el inmueble.');
    $options = $this->entry->options();
    $catalog = [];
    foreach (array_merge(self::CHOICES, self::FEATURES) as $field) $catalog[$field] = array_map(static fn(array $choice): string => $choice['value'] === $choice['label'] ? $choice['value'] : $choice['value'] . ' = ' . $choice['label'], $options[$field] ?? []);
    $known = [];
    $barrio = is_scalar($input['barrio'] ?? null) ? trim((string) $input['barrio']) : '';
    if ($barrio !== '') {
      try {
        $stats = $this->entry->neighborhoodSuggestions($taskId, ['barrio'=>$barrio, 'ciudad'=>(string) ($input['ciudad'] ?? ''), 'pais'=>(string) ($input['pais'] ?? '')]);
        foreach (['alrededores', 'zonas_sociales'] as $field) if ($stats['groups'][$field] ?? []) $known[] = $field . ' más comunes en ' . $barrio . ': ' . implode(', ', array_slice(array_keys($stats['groups'][$field]), 0, 10));
      } catch (\InvalidArgumentException) {}
    }
    $messages = [
      ['role'=>'system', 'content'=>"Conviertes lo que un funcionario inmobiliario dicta sobre un inmueble en los campos de un formulario.\n"
        . "Reglas: usa SOLO lo que dice el texto; si algo no se menciona, no lo incluyas. Para campos de opción y características usa EXACTAMENTE uno de los valores del catálogo (lo que va antes de \" = \"). "
        . "Números sin puntos ni símbolos (precios en pesos colombianos completos: \"2 millones\" = 2000000). Sí/No van como el catálogo (Si o No).\n"
        . "Alrededores y zonas sociales: además de lo mencionado, puedes agregar los más comunes del barrio solo si el texto dice que el inmueble está en ese barrio o conjunto.\n"
        . "Responde SOLO un objeto JSON con los campos que puedas llenar, por ejemplo {\"habitaciones\": 3, \"interiores\": [\"Sala\"]}."],
      ['role'=>'user', 'content'=>"Catálogos:\n" . implode("\n", array_map(static fn(string $field, array $values): string => $field . ': ' . implode(' | ', $values), array_keys($catalog), $catalog))
        . "\nCampos numéricos: " . implode(', ', self::NUMBERS)
        . ($known !== [] ? "\n\nLo que se sabe del barrio:\n- " . implode("\n- ", $known) : '')
        . "\n\nTexto del funcionario:\n" . $text],
    ];
    $answer = MiniMaxChat::decodeJson(($this->chat())($messages, 1200, 0.1)) ?? [];
    $fields = [];
    foreach (self::CHOICES as $field) {
      $value = $this->choice($answer[$field] ?? null, $options[$field] ?? []);
      if ($value !== '') $fields[$field] = $value;
    }
    foreach (self::NUMBERS as $field) {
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
    return ['campos'=>$fields, 'llenados'=>array_keys($fields)];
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
      if (in_array($name, ['id_ticket', 'id_propietario', 'titulo', 'descripcion', 'observaciones_internas', 'restricciones', 'referencia_catastral', 'matricula_inmobiliaria', 'avaluo_catastral', 'fecha_avaluo', 'codigo_anterior', 'latitud', 'longitud', 'codigo_postal', 'ruta', 'direccion_completa', 'direccion_fisica', 'presenta-aviso', 'desea_aviso', 'procedencia', 'tipo_captacion', 'id_pph', 'responsable_iva'], true) || $field['type'] === 'media' || str_starts_with($name, 'horario') || str_ends_with($name, '_llaves') || str_ends_with($name, '_per')) continue;
      $raw = $input[$name] ?? null;
      $values = array_values(array_filter(array_map(static fn($item): string => is_scalar($item) ? trim((string) $item) : '', is_array($raw) ? $raw : [$raw]), static fn(string $value): bool => $value !== ''));
      if ($values === []) continue;
      $labels = array_column($options[$name] ?? [], 'label', 'value');
      $values = array_map(static fn(string $value): string => (string) ($labels[$value] ?? $value), $values);
      $label = ['interiores'=>'Características internas', 'exteriores'=>'Características externas', 'alrededores'=>'Alrededores', 'zonas_sociales'=>'Zonas sociales', 'tipo_apartamento'=>'Tipo de apartamento'][$name] ?? $field['label'];
      $lines[] = $label . ': ' . mb_substr(implode(', ', $values), 0, 400);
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
