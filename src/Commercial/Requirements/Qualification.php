<?php

declare(strict_types=1);

namespace SCM\Commercial\Requirements;

/**
 * Cuándo una búsqueda de arriendo o compra queda calificada: se sabe lo necesario según la operación, el tipo de inmueble y
 * la destinación. Las reglas, su versión y sus casos de prueba están en resources/calificacion/reglas.json, copia igual en
 * Reportes (backend/calificacion_reglas.json, que las aplica Calificacion.php). No bloquea nada: solo dice qué falta.
 */
final class Qualification
{
  public const QUALIFIED = 'calificada';
  public const EXCEPTION = 'calificada_con_excepcion';
  public const PENDING = 'pendiente';
  public const STATES = [self::PENDING => 'Por calificar', self::QUALIFIED => 'Calificada', self::EXCEPTION => 'Calificada con excepción'];
  private const WITH_VALUE = [ClientRequirements::REQUIRED, ClientRequirements::PREFERRED, ClientRequirements::CONFIRMED];

  /** @return array<string,mixed> */
  public static function rules(): array
  {
    static $rules = null;
    return $rules ??= json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/resources/calificacion/reglas.json'), true, 512, JSON_THROW_ON_ERROR);
  }

  /** La versión que regía ese día (la primera, para lo anterior). @return array{version:int,desde:string,campos:array<string,array<string,mixed>>} */
  public static function version(int $now): array
  {
    $versions = self::rules()['versiones'];
    $current = $versions[0];
    foreach ($versions as $version) if (self::since($version) <= $now) $current = $version;
    return $current;
  }

  /** @param array{desde:string} $version */
  public static function since(array $version): int
  {
    return (new \DateTimeImmutable($version['desde'] . ' 00:00:00', new \DateTimeZone('America/Bogota')))->getTimestamp();
  }

  /** Código de la finalidad de compra: vivienda_propia, inversion, uso_propio_comercial u otra. */
  public static function purpose(string $text): string
  {
    return self::rules()['finalidades'][$text] ?? 'otra';
  }

  /** Arriendo, Venta o '' si el tema todavía dice «Arriendo o venta». */
  public static function operation(string $topicKey): string
  {
    return ['arriendo' => 'Arriendo', 'venta' => 'Venta'][$topicKey] ?? '';
  }

  /**
   * @param array<string,array{estado:string,valor:mixed}> $data Lo que se sabe de cada dato.
   * @param list<string> $except Datos que una excepción autorizada dejó pasar.
   * @param array{campos:array<string,array<string,mixed>>} $version
   * @return array{estado:string,pendientes:list<string>,completa:bool,campos:array<string,array{aplica:?bool,necesario:bool,respondido:bool}>}
   */
  public static function evaluate(string $operation, array $data, array $except, array $version): array
  {
    $fields = $pending = [];
    $complete = true;
    foreach ($version['campos'] as $key => $rule) {
      $applies = self::applies($rule, $operation, $data);
      $needed = $applies === true && (!empty($rule['necesario']) || (!empty($rule['necesario_comercial']) && self::commercial($data) === true));
      $answered = $key === 'operacion' ? $operation !== '' : self::answered($rule['de'] ?? [$key], $data, $needed, !empty($rule['con_valor']));
      $fields[$key] = ['aplica' => $applies, 'necesario' => $needed, 'respondido' => $answered];
      if ($applies === true && !$answered) $complete = false;
      if ($needed && !$answered) $pending[] = $key;
    }
    $state = $pending === [] ? self::QUALIFIED : (array_diff($pending, $except) === [] ? self::EXCEPTION : self::PENDING);
    return ['estado' => $state, 'pendientes' => $pending, 'completa' => $complete, 'campos' => $fields];
  }

  /** Si el dato se pregunta en esa búsqueda; null si todavía no se sabe. @param array<string,mixed> $rule @param array<string,array{estado:string,valor:mixed}> $data */
  private static function applies(array $rule, string $operation, array $data): ?bool
  {
    $checks = [];
    if (!empty($rule['abierta'])) $checks[] = ($data['abierta']['valor'] ?? true) === true;
    if (isset($rule['operacion'])) $checks[] = $operation === '' ? null : $operation === $rule['operacion'];
    $type = self::value('tipo_inmueble', $data);
    if (isset($rule['tipos'])) $checks[] = $type === null ? null : in_array($type, $rule['tipos'], true);
    if (isset($rule['no_tipos'])) $checks[] = $type === null ? null : !in_array($type, $rule['no_tipos'], true);
    if (!empty($rule['comercial'])) $checks[] = self::commercial($data);
    $purpose = $operation === 'Venta' ? self::value('finalidad_compra', $data) : null;
    if (isset($rule['sin_finalidad']) && $purpose !== null) $checks[] = !in_array(self::purpose((string) $purpose), $rule['sin_finalidad'], true);
    return in_array(false, $checks, true) ? false : (in_array(null, $checks, true) ? null : true);
  }

  /** @param array<string,array{estado:string,valor:mixed}> $data */
  private static function commercial(array $data): ?bool
  {
    $use = self::value('destinacion', $data);
    return $use === null ? null : in_array($use, self::rules()['comerciales'], true);
  }

  /** @param array<string,array{estado:string,valor:mixed}> $data */
  private static function value(string $key, array $data): mixed
  {
    return in_array($data[$key]['estado'] ?? '', self::WITH_VALUE, true) ? $data[$key]['valor'] : null;
  }

  /** @param list<string> $keys @param array<string,array{estado:string,valor:mixed}> $data */
  private static function answered(array $keys, array $data, bool $needed, bool $value): bool
  {
    foreach ($keys as $key) {
      $state = $data[$key]['estado'] ?? '';
      if (self::value($key, $data) !== null) return true;
      if ($state === ClientRequirements::ANY && !$value) return true;
      // Decir que no aplica en algo que sí hace falta no lo responde: para eso está la excepción, con su motivo.
      if ($state === ClientRequirements::NOT_APPLICABLE && !$needed) return true;
    }
    return false;
  }
}
