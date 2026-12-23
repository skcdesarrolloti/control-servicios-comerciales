<?php

declare(strict_types=1);

namespace SCM\Commercial\Closures;

use SCM\Commercial\CommercialTaskReasons;
use SCM\Commercial\CompetitorAgencies;
use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Reports\CommercialReasonsReport;
use SCM\Core\Settings;

/**
 * Qué pasó con el cliente al cerrar una tarea de arriendo o de venta (esta en prueba: ModuleActivation::SALES), y los códigos estables de sus motivos (R, M y P del
 * documento «Cierre, postergación y calidad de atención»). Las listas de motivos siguen siendo las de Configuración ›
 * Motivos y listas (CommercialTaskReasons): aquí solo se les pone su categoría y su código, para contarlos igual aunque
 * cambie el texto. Los códigos no se editan ni se muestran.
 */
final class ClosureCatalog
{
  /**
   * Resultado => [texto, estado comercial en que queda, ayuda, motivo que pone el sistema ('' = lo elige quien cierra)].
   * El estado sale del resultado, así no se elige dos veces lo mismo.
   */
  public const RESULTS = [
    'R01' => ['Arrendó con nosotros', 'Entregado', 'Necesita su estudio aprobado en esta tarea.', 'Negocio realizado'],
    'R02' => ['Arrendó directo con el propietario', 'Desistido', 'Solo si el cliente lo confirmó.', ''],
    'R03' => ['Arrendó con otra inmobiliaria', 'Desistido', 'Solo si el cliente lo confirmó.', ''],
    'R04' => ['Arrendó, pero no dijo con quién', 'Desistido', 'Solo si el cliente confirmó que ya arrendó.', ''],
    'R05' => ['Ya no va a arrendar', 'Desistido', 'El cliente dijo que no sigue buscando.', ''],
    'R06' => ['No logramos contactarlo', 'Cerrado', 'No responde después de varios intentos. No significa que haya arrendado.', 'Sin respuesta del cliente'],
    'R07' => ['La aseguradora rechazó el estudio', 'Rechazado', 'Si hay otra opción para el cliente, deja la tarea abierta.', CommercialTaskReasons::STUDY_REJECTED_CLOSURE],
    'R08' => ['No sabemos qué pasó', 'Cerrado', 'Queda por confirmar y no cuenta como negocio perdido.', 'Motivo desconocido'],
    'A01' => ['Está repetida en otra tarea', 'Duplicado', 'Escribe el número de la tarea que sigue.', 'Tarea duplicada'],
    'A02' => ['Sigue en otra tarea', 'Trasladado', 'Escribe el número de la tarea que sigue.', 'Trasladada a otro consultor/a o área'],
  ];

  public const RENT = 'arriendo';
  public const SALE = 'venta';

  /**
   * En venta se usan los mismos códigos con su texto. No están R01 (se registra con «Marcar inmueble vendido», que la cuenta en las
   * metas) ni R07 (la aseguradora solo estudia arriendos). Código => [texto, ayuda].
   */
  private const SALE_RESULTS = [
    'R02' => ['Compró directo con el propietario', 'Solo si el cliente lo confirmó.'],
    'R03' => ['Compró con otra inmobiliaria', 'Solo si el cliente lo confirmó.'],
    'R04' => ['Compró, pero no dijo con quién', 'Solo si el cliente confirmó que ya compró.'],
    'R05' => ['Ya no va a comprar', 'El cliente dijo que no sigue buscando.'],
    'R06' => ['No logramos contactarlo', 'No responde después de varios intentos. No significa que haya comprado.'],
    'R08' => ['No sabemos qué pasó', 'Queda por confirmar y no cuenta como negocio perdido.'],
    'A01' => ['Está repetida en otra tarea', 'Escribe el número de la tarea que sigue.'],
    'A02' => ['Sigue en otra tarea', 'Escribe el número de la tarea que sigue.'],
  ];

  /** El cliente arrendó o compró por fuera: pide cómo se confirmó y con qué soporte. */
  public const EXTERNAL = ['R02', 'R03', 'R04'];
  /** Quien cierra elige el motivo y dice si lo dijo el cliente. */
  public const WITH_REASON = ['R02', 'R03', 'R04', 'R05'];
  /** Se cierra porque sigue en otra tarea: pide su número y no cuenta como pérdida. */
  public const LINKED = ['A01', 'A02'];

  /**
   * Las ocho categorías del documento, iguales para cerrar, desistir y postergar. «Excepción» (clave 'otros') junta Otro, Motivo
   * desconocido, lo que la empresa agregue hasta que se le elija otra y los que dicen qué pasó en vez de por qué.
   */
  public const CATEGORIES = [
    'inventario' => 'Inventario', 'precio' => 'Precio', 'atencion' => 'Atención', 'inmueble' => 'Inmueble o propietario',
    'requisitos' => 'Requisitos', 'personal' => 'Decisión personal', 'contacto' => 'Contacto y zona', 'otros' => 'Excepción',
  ];

  /** Código => [categoría, texto que se ofrece si ninguna opción de la lista lo cubre, textos que ya significan lo mismo]. */
  public const REASONS = [
    'M01' => ['inventario', 'No teníamos en el barrio que quería', []],
    'M02' => ['inventario', 'No teníamos el tipo de inmueble', []],
    'M03' => ['inventario', 'Lo que teníamos no cumplía lo que buscaba', ['No hay inmuebles que cumplan lo que busca']],
    'M04' => ['inventario', 'El inmueble ya no estaba disponible', ['El inmueble ya no está disponible']],
    'M05' => ['precio', 'No le alcanzaba el presupuesto', ['Presupuesto del cliente insuficiente']],
    'M06' => ['precio', 'Recibió una mejor oferta económica', ['Mejor oferta económica']],
    'M07' => ['precio', 'No hubo acuerdo económico', ['No hubo acuerdo en condiciones del contrato', 'No pago de valores iniciales']],
    'M08' => ['atencion', 'Demoramos en responderle', ['Se cansó de esperar']],
    'M09' => ['atencion', 'Demoramos en cotizarle', []],
    'M10' => ['atencion', 'Perdió interés por falta de seguimiento', ['Falta de seguimiento']],
    'M11' => ['atencion', 'Demoramos en mostrarle el inmueble', []],
    'M12' => ['atencion', 'No le gustó la atención', ['Demora operativa']],
    'M13' => ['inmueble', 'Encontró problemas en el inmueble', ['Inmueble no apto para entrega', 'Falta de acuerdo en reparaciones']],
    'M14' => ['inmueble', 'El propietario desistió', ['Propietario desistio']],
    'M15' => ['requisitos', 'No cumple los requisitos', ['Tuvo dificultades con los requisitos contractuales', 'Documentacion incompleta']],
    'M16' => ['requisitos', 'No consiguió codeudor', []],
    'M17' => ['requisitos', 'Estudio rechazado por la aseguradora', ['No aprobado por aseguradora']],
    'M18' => ['personal', 'Cambió su decisión por circunstancias personales', ['Motivo personal del cliente']],
    'M19' => ['personal', 'Ya no necesita el inmueble', ['El cliente desistió', 'Arrendatario desistio']],
    'M20' => ['personal', 'Decidió comprar', []],
    'M21' => ['contacto', 'Sin respuesta del cliente', ['Falta de respuesta del cliente']],
    'M22' => ['contacto', 'Datos de contacto errados', []],
    'M23' => ['contacto', 'Fuera de la zona o del servicio', []],
    'M25' => ['requisitos', 'No le aprobaron el crédito', []],
    'M26' => ['personal', 'Decidió arrendar en vez de comprar', []],
  ];
  /** Motivos y pausas del documento que solo se ofrecen en un negocio: los de Configuración salen siempre. */
  private const ONLY = [
    self::RENT => ['M16', 'M17', 'M20', 'P02', 'P03', 'P07', 'P08'],
    self::SALE => ['M25', 'M26', 'P16', 'P17'],
  ];
  public const OTHER = 'M24';
  public const UNKNOWN = 'M00';
  /** Se puede elegir en arriendo: en vez de quién lo dijo, pide qué se intentó averiguar. */
  public const UNKNOWN_LABEL = 'Motivo desconocido';

  /** Código de los motivos de postergación => textos que lo significan. */
  public const PAUSES = [
    'P01' => ['El cliente pidió que lo contactemos más adelante'],
    'P02' => ['Se muda más adelante'],
    'P03' => ['Espera que termine su contrato actual'],
    'P04' => ['Esperando disponibilidad de un inmueble'],
    'P05' => ['Esperando que entre un inmueble que le sirva'],
    'P06' => ['Esperando documentos del cliente'],
    'P07' => ['Está buscando codeudor'],
    'P08' => ['Esperando respuesta de la aseguradora'],
    'P09' => ['Esperando respuesta del propietario'],
    'P10' => ['Negociación pendiente', 'Esperando aprobación interna'],
    'P11' => ['Reparaciones o adecuaciones pendientes'],
    'P12' => ['El cliente está de viaje o sin tiempo'],
    'P13' => ['Lo está decidiendo con su familia o empresa'],
    'P14' => ['Sin respuesta del cliente por ahora'],
    'P16' => ['Esperando respuesta del banco'],
    'P17' => ['Tiene que vender primero su inmueble'],
  ];
  public const OTHER_PAUSE = 'P15';

  /** ¿La postergación se habló con el cliente? */
  public const PAUSE_AGREED = ['si' => 'Sí, el cliente lo pidió o estuvo de acuerdo', 'no' => 'No, es una pausa nuestra', 'desconocido' => 'No hemos podido hablarlo con el cliente: es un reintento'];

  /** Tareas de colocación en arriendo: a ellas siempre les aplica este cierre. @param array<string,mixed> $task */
  public static function applies(array $task): bool
  {
    return self::kind($task) === self::RENT;
  }

  /** De qué negocio es la búsqueda del cliente: 'arriendo' (también «Arriendo o venta»), 'venta' o '' si no es una búsqueda. @param array<string,mixed> $task */
  public static function kind(array $task): string
  {
    return match (CommercialReasonsReport::group((string) ($task['tema_ayuda'] ?? ''))) {
      'arriendo', 'arriendo_venta' => self::RENT,
      'venta' => self::SALE,
      default => '',
    };
  }

  /**
   * Si a quien opera la tarea le sale este formulario: siempre en arriendo; en venta, según Configuración › Activación.
   * @param array<string,mixed> $task
   */
  public static function appliesTo(array $task, string $actor, Settings $settings): bool
  {
    $kind = self::kind($task);
    return $kind === self::RENT || ($kind === self::SALE && ModuleActivation::includes($actor, ModuleActivation::scope($settings, ModuleActivation::SALES)));
  }

  /** Respuestas que se ofrecen en ese negocio, con la forma de RESULTS. @return array<string,array{string,string,string,string}> */
  public static function results(string $kind): array
  {
    if ($kind !== self::SALE) return self::RESULTS;
    $out = [];
    foreach (self::SALE_RESULTS as $code => [$label, $help]) $out[$code] = [$label, self::RESULTS[$code][1], $help, self::RESULTS[$code][3]];
    return $out;
  }

  /** Texto de un resultado guardado; en venta R01 es la que se vendió. */
  public static function resultLabel(string $code, string $kind = self::RENT): string
  {
    if ($kind === self::SALE && $code === 'R01') return 'Compró con nosotros';
    return self::results($kind)[$code][0] ?? self::RESULTS[$code][0] ?? $code;
  }

  private static function offered(string $code, string $kind): bool
  {
    return !in_array($code, self::ONLY[$kind === self::SALE ? self::RENT : self::SALE], true);
  }

  private static function key(string $text): string
  {
    return (string) preg_replace('/[^a-z0-9]/', '', CompetitorAgencies::plain($text));
  }

  /** Código estable de un motivo de cierre o desistimiento; uno escrito con «Otro» es M24. */
  public static function reasonCode(string $reason): string
  {
    $key = self::key($reason);
    if ($key === '' || $key === self::key(self::UNKNOWN_LABEL)) {
      return self::UNKNOWN;
    }
    foreach (self::REASONS as $code => [, $label, $same]) {
      foreach (array_merge([$label], $same) as $text) {
        if (self::key($text) === $key) return $code;
      }
    }
    return self::OTHER;
  }

  public static function pauseCode(string $reason): string
  {
    $key = self::key($reason);
    foreach (self::PAUSES as $code => $texts) {
      foreach ($texts as $text) {
        if (self::key($text) === $key) return $code;
      }
    }
    return self::OTHER_PAUSE;
  }

  /**
   * Motivos que se ofrecen al cerrar una tarea de arriendo o de venta, por categoría: todos los que la empresa ya tenía (desistimiento de
   * Configuración y WordPress, y los de cierre) y los del documento que falten.
   * «Motivo desconocido» y «Otro» van de últimos.
   * @param list<string> $configured CommercialTaskReasons::desistOptions
   * @param array<string,array<string,string>> $chosen Categorías elegidas en Configuración (ReasonCategories::chosen)
   * @param list<string> $closing Motivos de cierre de Configuración (CommercialTaskReasons::options 'cierre')
   * @return array<string,list<string>> categoría => motivos
   */
  public static function reasonGroups(array $configured, array $chosen = [], array $closing = [], string $kind = self::RENT): array
  {
    $groups = array_fill_keys(array_keys(self::CATEGORIES), []);
    $covered = [];
    foreach ($configured as $reason) {
      $key = self::key($reason);
      if ($key === self::key(self::UNKNOWN_LABEL) || CommercialTaskReasons::isOther($reason)) continue;
      $code = self::reasonCode($reason);
      $covered[$code] = true;
      $groups[ReasonCategories::of('desistimiento', $reason, $chosen)][$key] = $reason;
    }
    foreach ($closing as $reason) {
      $key = self::key($reason);
      if ($key === self::key(self::UNKNOWN_LABEL) || CommercialTaskReasons::isOther($reason)) continue;
      $covered[self::reasonCode($reason)] = true;
      $category = ReasonCategories::of('cierre', $reason, $chosen);
      $groups[$category][$key] ??= $reason;
    }
    foreach (self::REASONS as $code => [$category, $label]) {
      if (!isset($covered[$code]) && self::offered($code, $kind)) $groups[$category][self::key($label)] = $label;
    }
    array_push($groups['otros'], self::UNKNOWN_LABEL, CommercialTaskReasons::OTHER);
    return array_map('array_values', array_filter($groups));
  }

  /**
   * Motivos de postergación que se ofrecen en arriendo o en venta: los de Configuración y los del documento que falten, con «Otro» al final.
   * @param list<string> $configured
   * @return list<string>
   */
  public static function pauseOptions(array $configured, string $kind = self::RENT): array
  {
    $covered = array_map([self::class, 'pauseCode'], $configured);
    $missing = [];
    foreach (self::PAUSES as $code => $texts) {
      if (!in_array($code, $covered, true) && self::offered($code, $kind)) $missing[] = $texts[0];
    }
    return CommercialTaskReasons::withMissing($configured, $missing)[0];
  }
}
