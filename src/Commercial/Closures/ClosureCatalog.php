<?php

declare(strict_types=1);

namespace SCM\Commercial\Closures;

use SCM\Commercial\CommercialTaskReasons;
use SCM\Commercial\CompetitorAgencies;
use SCM\Commercial\Reports\CommercialReasonsReport;

/**
 * Qué pasó con el cliente al cerrar una tarea de colocación en arriendo, y los códigos estables de sus motivos (R, M y P del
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

  /** El cliente arrendó por fuera: pide cómo se confirmó y con qué soporte. */
  public const EXTERNAL = ['R02', 'R03', 'R04'];
  /** Quien cierra elige el motivo y dice si lo dijo el cliente. */
  public const WITH_REASON = ['R02', 'R03', 'R04', 'R05'];
  /** Se cierra porque sigue en otra tarea: pide su número y no cuenta como pérdida. */
  public const LINKED = ['A01', 'A02'];

  public const CATEGORIES = [
    'inventario' => 'Lo que teníamos', 'precio' => 'Precio', 'atencion' => 'Nuestra atención', 'inmueble' => 'Inmueble o propietario',
    'requisitos' => 'Requisitos', 'personal' => 'Decisión del cliente', 'contacto' => 'Contacto y zona',
    // Estas tres dicen qué pasó, no por qué: en arriendo no se ofrecen (reasonGroups); en venta y captación, sí.
    'competencia' => 'Se fue con otro', 'negocio' => 'Negocio hecho', 'interno' => 'Cambio o registro interno', 'otros' => 'Otros',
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
  ];
  public const OTHER = 'M24';
  public const UNKNOWN = 'M00';
  /** Se puede elegir en arriendo: en vez de quién lo dijo, pide qué se intentó averiguar. */
  public const UNKNOWN_LABEL = 'Motivo desconocido';
  /**
   * Son respuestas de «¿Qué pasó con el cliente?» (R01, A01, A02), que ponen ese motivo solas: no se ofrecen otra vez como motivo.
   * Los demás motivos de la empresa se ofrecen todos, cada uno en su categoría.
   */
  private const OUTCOMES = ['Negocio realizado', 'Tarea duplicada', 'Trasladada a otro consultor/a o área'];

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
  ];
  public const OTHER_PAUSE = 'P15';

  /** ¿La postergación se habló con el cliente? */
  public const PAUSE_AGREED = ['si' => 'Sí, el cliente lo pidió o estuvo de acuerdo', 'no' => 'No, es una pausa nuestra', 'desconocido' => 'No hemos podido hablarlo con el cliente'];

  /** Este cierre aplica a las tareas de colocación en arriendo; las demás siguen con el cierre de siempre. */
  public static function applies(array $task): bool
  {
    return in_array(CommercialReasonsReport::group((string) ($task['tema_ayuda'] ?? '')), ['arriendo', 'arriendo_venta'], true);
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
   * Motivos que se ofrecen al cerrar una tarea de arriendo, por categoría: todos los que la empresa ya tenía (desistimiento de
   * Configuración y WordPress, y los de cierre), menos las respuestas que ya ponen su motivo, y los del documento que falten.
   * «Motivo desconocido» y «Otro» van de últimos.
   * @param list<string> $configured CommercialTaskReasons::desistOptions
   * @param array<string,array<string,string>> $chosen Categorías elegidas en Configuración (ReasonCategories::chosen)
   * @param list<string> $closing Motivos de cierre de Configuración (CommercialTaskReasons::options 'cierre')
   * @return array<string,list<string>> categoría => motivos
   */
  public static function reasonGroups(array $configured, array $chosen = [], array $closing = []): array
  {
    $skip = array_map([self::class, 'key'], self::OUTCOMES);
    $groups = array_fill_keys(array_keys(self::CATEGORIES), []);
    $covered = [];
    foreach ($configured as $reason) {
      $key = self::key($reason);
      if (in_array($key, $skip, true) || $key === self::key(self::UNKNOWN_LABEL) || CommercialTaskReasons::isOther($reason)) continue;
      $code = self::reasonCode($reason);
      $covered[$code] = true;
      $groups[ReasonCategories::of('desistimiento', $reason, $chosen)][$key] = $reason;
    }
    foreach ($closing as $reason) {
      $key = self::key($reason);
      if (in_array($key, $skip, true) || $key === self::key(self::UNKNOWN_LABEL) || CommercialTaskReasons::isOther($reason)) continue;
      $covered[self::reasonCode($reason)] = true;
      $category = ReasonCategories::of('cierre', $reason, $chosen);
      $groups[$category][$key] ??= $reason;
    }
    foreach (self::REASONS as $code => [$category, $label]) {
      if (!isset($covered[$code])) $groups[$category][self::key($label)] = $label;
    }
    array_push($groups['otros'], self::UNKNOWN_LABEL, CommercialTaskReasons::OTHER);
    return array_map('array_values', array_filter($groups));
  }

  /**
   * Motivos de postergación que se ofrecen en arriendo: los de Configuración y los del documento que falten, con «Otro» al final.
   * @param list<string> $configured
   * @return list<string>
   */
  public static function pauseOptions(array $configured): array
  {
    $covered = array_map([self::class, 'pauseCode'], $configured);
    $missing = [];
    foreach (self::PAUSES as $code => $texts) {
      if (!in_array($code, $covered, true)) $missing[] = $texts[0];
    }
    return CommercialTaskReasons::withMissing($configured, $missing)[0];
  }
}
