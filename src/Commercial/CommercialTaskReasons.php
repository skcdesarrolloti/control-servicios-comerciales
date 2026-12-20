<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Listas de motivos para cerrar, desistir y postergar tareas, para registrar un estudio rechazado por la aseguradora y para
 * cerrar una precaptación (SCM\Precaptacion\Workflow). Con «Otro» se escribe el motivo (resolveOther) y queda en la lista. El
 * motivo se elige de la lista (no texto libre) y queda en su propia columna para contarlo en las estadísticas (Reportes ›
 * Motivos de cierre, CommercialReasonsReport): motivo_cierre (con su fecha_cierre) y motivo_postergacion en el CCT
 * tickets, motivo_rechazo en estudios_aseguradoras (bin/add-task-reason-fields.php). La observación escrita sigue siendo
 * la que recibe el cliente; el motivo elegido es interno.
 *
 * Desistir un negocio de arriendo o de venta usa siempre «Motivos de desistimiento»: al cerrar la tarea como Desistido,
 * al responder un estudio como desistido y al desistir el negocio de un estudio aprobado. Así todos los desistimientos
 * se cuentan con la misma lista (desistOptions: la de Configuración más el glosario «Razón de desistir» de WordPress).
 * Los demás cierres usan «Motivos de cierre».
 *
 * Las listas son datos del negocio: se editan en Configuración › Actividades comerciales › Motivos y se guardan en
 * Settings (control_servicios_comerciales_config). Sin nada guardado se usan DEFAULTS.
 */
final class CommercialTaskReasons
{
  public const SETTING = 'commercial_task_reasons';

  /** Lista => [título, para qué sirve]. */
  public const LISTS = [
    'cierre' => ['Motivos de cierre', 'Se elige al cerrar una tarea con cualquier resultado menos Desistido (Finalizado, Rechazado, Duplicado…).'],
    'desistimiento' => ['Motivos de desistimiento', 'Por qué no siguió un negocio de arriendo o de venta: al cerrar la tarea como Desistido y al desistir un estudio o su negocio. Se ofrecen junto con los de la lista «Razón de desistir» de WordPress.'],
    'postergacion' => ['Motivos de postergación', 'Se elige al postergar una tarea, junto con la fecha para retomarla.'],
    'rechazo_estudio' => ['Motivos de rechazo de estudio', 'Se elige al registrar que la aseguradora rechazó un estudio. El cliente no lo ve.'],
    'precaptacion' => ['Motivos de cierre de precaptación', 'Se elige al cerrar una precaptación contactada que no merece tarea.'],
    'proposito' => ['Propósito del cliente', 'Para qué quiere el inmueble quien busca en arriendo o venta (vivir, negocio, inversión…). Se pregunta al registrar la llamada y queda en la tarea, para contar qué tipo de cliente trae cada medio.'],
    'uso' => ['Usos del inmueble', 'Uso que le dará al inmueble quien busca en arriendo o venta. Obligatorio al registrar la llamada y en su tarea. Empezó con las opciones del glosario «Uso» de WordPress, que no se modifica porque lo usan los inmuebles.'],
    'factores' => ['Factores importantes', 'Lo que más le importa a quien busca en arriendo o venta (se marca al menos uno). Al registrar la llamada y en su tarea.'],
  ];

  /** Lista => [tabla CCT sin prefijo, columna] donde queda el motivo elegido. */
  public const COLUMNS = [
    'cierre' => ['jet_cct_tickets', 'motivo_cierre'],
    'desistimiento' => ['jet_cct_tickets', 'motivo_cierre'],
    'postergacion' => ['jet_cct_tickets', 'motivo_postergacion'],
    'rechazo_estudio' => ['jet_cct_estudios_aseguradoras', 'motivo_rechazo'],
    // La precaptación guarda el suyo en su proceso (SCM\Precaptacion\Workflow, closure_reason), no en una columna del CCT.
    'precaptacion' => ['scm_precaptacion_proceso', 'closure_reason'],
    // También en la llamada (cct_llamadas.proposito). Ver bin/add-call-fields.php.
    'proposito' => ['jet_cct_tickets', 'proposito'],
    // Columnas de siempre del CCT (también en cct_llamadas: uso y factores_importantes).
    'uso' => ['jet_cct_tickets', 'uso'],
    'factores' => ['jet_cct_tickets', 'factores'],
  ];

  /** Columna con la fecha (Unix) en que se cerró la tarea con su motivo: las estadísticas cuentan los cierres por esa fecha. */
  public const CLOSED_AT = 'fecha_cierre';
  /** Resultado de cierre que pide un motivo de desistimiento en vez de uno de cierre. */
  public const DESISTED = 'Desistido';

  /** Motivo de cierre de una tarea que se cierra desde su estudio rechazado (no se elige: lo pone el sistema). */
  public const STUDY_REJECTED_CLOSURE = 'Estudio rechazado por la aseguradora';
  /** Motivo de cierre de una tarea de venta cerrada con Marcar inmueble vendido (CommercialPropertySaleService). */
  public const SALE_CLOSURE = 'Inmueble vendido';

  public const DEFAULTS = [
    'cierre' => [
      'Negocio realizado',
      'El cliente ya encontró inmueble por su cuenta',
      'El cliente desistió',
      'No hubo acuerdo económico',
      'Presupuesto del cliente insuficiente',
      'No hay inmuebles que cumplan lo que busca',
      'El inmueble ya no está disponible',
      'El propietario desistió',
      'No cumple los requisitos',
      'Sin respuesta del cliente',
      'Datos de contacto errados',
      'Tarea duplicada',
      'Trasladada a otro consultor/a o área',
      'Fuera de la zona o del servicio',
      'Otro',
    ],
    'desistimiento' => [
      'Encontró otro inmueble',
      'Recibió una mejor oferta económica',
      'Se cansó de esperar',
      'Tuvo dificultades con los requisitos contractuales',
      'Encontró problemas en el inmueble',
      'Perdió interés por falta de seguimiento',
      'Cambió su decisión por circunstancias personales',
      'El cliente desistió',
      'El propietario desistió',
      'Otro',
    ],
    'postergacion' => [
      'El cliente pidió que lo contactemos más adelante',
      'Esperando documentos del cliente',
      'Esperando respuesta del propietario',
      'Esperando disponibilidad de un inmueble',
      'El cliente está de viaje o sin tiempo',
      'Esperando aprobación interna',
      'Sin respuesta del cliente por ahora',
      'Otro',
    ],
    'rechazo_estudio' => [
      'Ingresos insuficientes',
      'Reportes negativos en centrales de riesgo',
      'Codeudor no aprobado',
      'Capacidad de endeudamiento insuficiente',
      'Documentación inconsistente',
      'Información no verificable',
      'Otro',
    ],
    // Sin «Sin contacto: 3 intentos agotados», que lo pone el sistema (SCM\Precaptacion\Workflow::REASONS[0]). El motivo queda
    // también como razón de la precaptación, que leen los informes: los de la antigua lista «Razones» van con su texto de
    // siempre, que Reportes reconoce (no desea inmobiliaria, otro intermediario, arrendado…). bin/add-precaptacion-reasons.php
    // los agrega a una lista ya guardada.
    'precaptacion' => [
      'No interesado',
      'No desea inmobiliaria',
      'Otro intermediario',
      'Directo',
      'Exclusivo de una inmobiliaria',
      'Se encuentra arrendado',
      'Ya lo vendieron',
      'Ya no se encuentra disponible',
      'Ellos nos avisan',
      'Cuando tenga clientes llama',
      'No entrega documentos',
      'Son inmobiliaria',
      'Inmueble ya está aquí',
      'Teléfono inválido',
      'Duplicada',
      'Sin información',
      'Otro',
    ],
    'proposito' => [
      'Para vivir',
      'Para su negocio u oficina',
      'Inversión para arrendarlo',
      'Inversión para revender',
      'Otro',
    ],
    // Los valores del glosario 292 tal cual (sin tilde en «Inversion»), para que las estadísticas sigan sumando igual.
    'uso' => ['Familiar', 'Habitar', 'Inversion', 'Renta', 'Establecimiento de negocio', 'Otro'],
    // Glosario 293.
    'factores' => ['Diseño', 'Espacio', 'Privacidad', 'Tranquilidad', 'Ubicación', 'Vista', 'Otro'],
  ];

  /**
   * Glosario JetEngine «Razón de desistir» (1463), el que usan el panel inmobiliario y los formularios de WordPress. Sus
   * motivos se ofrecen siempre junto a los de desistimiento (desistOptions); sin el glosario, los de DESIST_GLOSSARY_FALLBACK.
   */
  public const DESIST_GLOSSARY = 1463;
  public const DESIST_GLOSSARY_FALLBACK = ['Arrendatario desistio', 'Propietario desistio', 'No aprobado por aseguradora', 'Documentacion incompleta', 'No pago de valores iniciales', 'No hubo acuerdo económico', 'No hubo acuerdo en condiciones del contrato', 'Inmueble no apto para entrega', 'Falta de respuesta del cliente', 'Falta de acuerdo en reparaciones', 'Demora operativa', 'Error operativo / registro duplicado', 'Motivo personal del cliente', 'Cambio de inmueble'];
  /** Opción del glosario que no es un desistimiento: en Desistir negocio vuelve a abrir el estudio con otro inmueble. */
  public const CHANGE_PROPERTY = 'Cambio de inmueble';

  public const MAX_ITEMS = 60;
  public const MAX_LABEL = 80;

  /** @return array<string,list<string>> Las listas vigentes (lo guardado o, si una está vacía, la de DEFAULTS). */
  public static function read(Settings $settings): array
  {
    try {
      $raw = $settings->get(self::SETTING, []);
    } catch (\Throwable) {
      $raw = [];
    }
    $raw = is_array($raw) ? $raw : [];
    $out = [];
    foreach (array_keys(self::LISTS) as $list) {
      $stored = is_array($raw[$list] ?? null) ? self::clean($raw[$list]) : [];
      $out[$list] = $stored !== [] ? $stored : self::DEFAULTS[$list];
    }
    return $out;
  }

  /** @return list<string> */
  public static function options(Settings $settings, string $list): array
  {
    return self::read($settings)[$list] ?? [];
  }

  /**
   * El motivo elegido, validado contra su lista.
   * @throws \InvalidArgumentException Si falta o no es de la lista.
   */
  public static function pick(Settings $settings, string $list, mixed $value): string
  {
    $reason = is_scalar($value) ? trim((string) $value) : '';
    if ($reason === '' || !in_array($reason, self::options($settings, $list), true)) {
      throw new \InvalidArgumentException(match ($list) {
        'cierre' => 'Elige el motivo del cierre.',
        'desistimiento' => 'Elige el motivo del desistimiento.',
        'postergacion' => 'Elige el motivo de la postergación.',
        'precaptacion' => 'Selecciona el motivo de cierre.',
        'proposito' => 'Elige para qué quiere el cliente el inmueble.',
        'uso' => 'Elige el uso del inmueble.',
        'factores' => 'Marca al menos un factor importante.',
        default => 'Elige el motivo del rechazo.',
      });
    }
    return $reason;
  }

  /**
   * Motivos para desistir un negocio (arriendo o venta): los de «Motivos de desistimiento» de Configuración y, antes de
   * «Otro», los del glosario «Razón de desistir» (1463) que no estén ya, sin «Cambio de inmueble». Los mismos al cerrar
   * la tarea como Desistido, al responder un estudio como desistido y al desistir su negocio.
   * @return list<string>
   */
  public static function desistOptions(Settings $settings, Database $db): array
  {
    $configured = self::options($settings, 'desistimiento');
    $other = array_values(array_filter($configured, static fn(string $reason): bool => mb_strtolower($reason, 'UTF-8') === 'otro'));
    $glossary = array_values(array_filter(self::desistGlossary($db), static fn(string $reason): bool => $reason !== self::CHANGE_PROPERTY));
    return self::clean(array_merge(array_diff($configured, $other), $glossary, $other));
  }

  /**
   * El motivo de desistimiento elegido, validado contra desistOptions.
   * @throws \InvalidArgumentException Si falta o no es de la lista.
   */
  public static function pickDesist(Settings $settings, Database $db, mixed $value): string
  {
    $reason = is_scalar($value) ? trim((string) $value) : '';
    if ($reason === '' || !in_array($reason, self::desistOptions($settings, $db), true)) {
      throw new \InvalidArgumentException('Elige el motivo del desistimiento.');
    }
    return $reason;
  }

  /** @return list<string> Motivos del glosario 1463 (o los de respaldo si no se puede leer). */
  public static function desistGlossary(Database $db): array
  {
    try {
      $raw = (string) ($db->getVar("SELECT `meta_fields` FROM `" . $db->table('jet_post_types') . "` WHERE `id` = ? AND `status` = 'glossary' LIMIT 1", [self::DESIST_GLOSSARY]) ?? '');
    } catch (\Throwable) {
      $raw = '';
    }
    $items = $raw !== '' ? @unserialize($raw, ['allowed_classes' => false]) : [];
    $out = [];
    foreach (is_array($items) ? $items : [] as $item) {
      $value = is_array($item) ? trim((string) ($item['value'] ?? '')) : '';
      if ($value !== '') {
        $out[$value] = $value;
      }
    }
    return $out !== [] ? array_values($out) : self::DESIST_GLOSSARY_FALLBACK;
  }

  /** Opción que pide escribir el motivo (OTHER_MAX_WORDS palabras como máximo). */
  public const OTHER = 'Otro';
  public const OTHER_MAX_WORDS = 5;

  public static function isOther(string $reason): bool
  {
    return mb_strtolower(trim($reason), 'UTF-8') === mb_strtolower(self::OTHER, 'UTF-8');
  }

  /**
   * Motivo escrito, limpio para quedar como opción: sin etiquetas ni símbolos raros, un solo espacio entre palabras, sin
   * puntuación en los extremos y solo la primera letra en mayúscula («  ya NO   le interesa. » → «Ya no le interesa»).
   */
  public static function cleanWritten(mixed $value): string
  {
    $text = is_scalar($value) ? strip_tags((string) $value) : '';
    $text = (string) preg_replace('/[^\p{L}\p{N}\s\/,.\-]/u', ' ', $text);
    $text = trim((string) preg_replace('/\s+/u', ' ', $text), " .,-/");
    if ($text === '') {
      return '';
    }
    $text = mb_strtolower($text, 'UTF-8');
    return mb_strtoupper(mb_substr($text, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($text, 1, null, 'UTF-8');
  }

  /**
   * Si se eligió «Otro», el motivo escrito (hasta OTHER_MAX_WORDS palabras), limpio. Si ya existe una opción igual (sin
   * importar mayúsculas, tildes ni signos) se usa esa; si no, se agrega a su lista de Configuración, antes de «Otro», para
   * que la próxima vez se pueda elegir. Cualquier otro motivo se devuelve igual.
   * @param list<string> $offered Opciones que se ofrecieron (en desistimiento, también las del glosario).
   * @throws \InvalidArgumentException Si falta el texto o es demasiado largo.
   */
  public static function resolveOther(Settings $settings, string $list, string $reason, mixed $written, array $offered, int $userId): string
  {
    if (!self::isOther($reason)) {
      return $reason;
    }
    $text = self::cleanWritten($written);
    if ($text === '' || self::isOther($text)) {
      throw new \InvalidArgumentException('Elegiste «Otro»: escribe cuál es el motivo (hasta ' . self::OTHER_MAX_WORDS . ' palabras).');
    }
    if (count(explode(' ', $text)) > self::OTHER_MAX_WORDS || mb_strlen($text, 'UTF-8') > self::MAX_LABEL) {
      throw new \InvalidArgumentException('El motivo escrito puede tener hasta ' . self::OTHER_MAX_WORDS . ' palabras.');
    }
    $lists = self::read($settings);
    $key = self::compareKey($text);
    foreach (array_merge($offered, $lists[$list] ?? []) as $option) {
      if (self::compareKey($option) === $key) {
        return $option;
      }
    }
    $current = $lists[$list] ?? [];
    if (isset(self::LISTS[$list]) && count($current) < self::MAX_ITEMS) {
      $others = array_values(array_filter($current, [self::class, 'isOther']));
      $lists[$list] = array_merge(array_values(array_filter($current, static fn(string $option): bool => !self::isOther($option))), [$text], $others);
      try {
        $settings->set(self::SETTING, $lists, $userId);
        $settings->refresh();
      } catch (\Throwable $exception) {
        // Si no se pudo guardar en la lista, el motivo queda igual en la tarea.
        error_log('[motivos:otro] ' . $exception->getMessage());
      }
    }
    return $text;
  }

  /**
   * La lista con los motivos de $wanted que le faltan (sin distinguir mayúsculas ni tildes), puestos antes de «Otro».
   * @param list<string> $current
   * @param list<string> $wanted
   * @return array{0:list<string>,1:list<string>} [lista resultante, motivos agregados]
   */
  public static function withMissing(array $current, array $wanted): array
  {
    $keys = array_map([self::class, 'compareKey'], $current);
    $added = [];
    foreach ($wanted as $reason) {
      $key = self::compareKey($reason);
      if (!self::isOther($reason) && !in_array($key, $keys, true)) {
        $added[] = $reason;
        $keys[] = $key;
      }
    }
    $others = array_values(array_filter($current, [self::class, 'isOther']));
    $rest = array_values(array_filter($current, static fn(string $option): bool => !self::isOther($option)));
    return [array_merge($rest, $added, $others), $added];
  }

  /** Clave para comparar motivos: minúsculas, sin tildes, solo letras y números. */
  private static function compareKey(string $text): string
  {
    $text = strtr(mb_strtolower($text, 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return (string) preg_replace('/[^a-z0-9]/', '', $text);
  }

  /** Lista de la que sale el motivo al cerrar con este resultado: Desistido pide uno de desistimiento. */
  public static function closureList(string $status): string
  {
    return trim($status) === self::DESISTED ? 'desistimiento' : 'cierre';
  }

  /**
   * Columnas del cierre de una tarea: el motivo y la fecha en que se cerró (para las estadísticas). Quien escribe la fila
   * deja fuera las columnas que aún no existen.
   * @return array<string,string|int>
   */
  public static function closure(string $reason, ?int $now = null): array
  {
    return [self::COLUMNS['cierre'][1] => $reason, self::CLOSED_AT => $now ?? time()];
  }

  /**
   * Guarda las listas (cada una con al menos una opción).
   * @param array<string,mixed> $data
   * @return array<string,list<string>>
   * @throws \InvalidArgumentException Con el mensaje para el administrador.
   */
  public static function save(Settings $settings, array $data, int $userId): array
  {
    $clean = [];
    foreach (self::LISTS as $list => [$title]) {
      $rows = is_array($data[$list] ?? null) ? $data[$list] : [];
      foreach ($rows as $row) {
        if (is_scalar($row) && mb_strlen(trim((string) $row)) > self::MAX_LABEL) {
          throw new \InvalidArgumentException('En ' . $title . ', "' . mb_substr(trim((string) $row), 0, 30) . '…" supera ' . self::MAX_LABEL . ' caracteres.');
        }
      }
      $clean[$list] = self::clean($rows);
      if ($clean[$list] === []) {
        throw new \InvalidArgumentException('Agrega al menos un motivo en ' . $title . '.');
      }
      if (count($clean[$list]) > self::MAX_ITEMS) {
        throw new \InvalidArgumentException('En ' . $title . ' caben hasta ' . self::MAX_ITEMS . ' motivos.');
      }
    }
    $settings->set(self::SETTING, $clean, $userId);
    $settings->refresh();
    return $clean;
  }

  /**
   * Sin vacíos, sin etiquetas HTML ni espacios de más, y sin repetidos (sin distinguir mayúsculas; gana el primero).
   * @param array<int|string,mixed> $rows
   * @return list<string>
   */
  public static function clean(array $rows): array
  {
    $out = [];
    $seen = [];
    foreach ($rows as $row) {
      if (!is_scalar($row)) {
        continue;
      }
      $label = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $row))), 0, self::MAX_LABEL);
      $key = mb_strtolower($label, 'UTF-8');
      if ($label === '' || isset($seen[$key])) {
        continue;
      }
      $seen[$key] = true;
      $out[] = $label;
    }
    return $out;
  }
}
