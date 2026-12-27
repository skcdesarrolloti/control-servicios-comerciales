<?php

declare(strict_types=1);

namespace SCM\Commercial\Pph;

use SCM\Commercial\Tools\PropertyMapService;

/**
 * Qué le falta a la ficha de un aliado del Club PPH, dato por dato. Las reglas, sus versiones y sus casos de prueba están en
 * resources/club-pph/ficha.json (copia igual en Reportes: backend/club_pph_ficha.json, que lee ClubPphFicha.php): un cambio de
 * reglas es una versión nueva y va en los dos.
 *
 * La alerta anterior («Información incompleta») es la versión 1: una marca guardada que ningún dato cambia. La versión 2 mira
 * los campos que el formulario pide como obligatorios. El correo, el documento y la tarjeta física nunca causan la alerta.
 * Un dato anotado queda «sin confirmar»: que tenga buen formato no prueba que siga vigente. Lo que el aliado confirmó o prefirió
 * no decir sale de las revisiones del piloto (AllyPilot): vale mientras el dato siga igual. Quien prefiere no decir un dato no
 * queda con la alerta, salvo en lo indispensable.
 */
final class AllyFile
{
  public const FILE = __DIR__ . '/../../../resources/club-pph/ficha.json';
  public const MISSING = ['ausente', 'formato_invalido'];

  /** @var array<string,mixed>|null */
  private static ?array $rules = null;

  /** @return array<string,mixed> Todo el archivo. */
  public static function rules(): array
  {
    return self::$rules ??= json_decode((string) file_get_contents(self::FILE), true, 512, JSON_THROW_ON_ERROR);
  }

  /** @return array<string,mixed> La versión vigente. */
  public static function current(): array
  {
    $versions = self::rules()['versiones'];
    return $versions[count($versions) - 1];
  }

  /** @return array<string,string> campo => nombre, los que pueden causar la alerta. */
  public static function required(): array
  {
    return array_map(static fn(array $field): string => (string) $field['nombre'], array_filter(self::current()['campos'], static fn(array $field): bool => $field['clase'] !== 'opcional'));
  }

  /**
   * @param array<string,mixed> $row Fila de jet_cct_club_pph
   * @param array<string,array{0:string,1:string}> $answers lo último que dijo de cada dato: campo => [estado, huella del dato]
   * @return array{campos:array<string,array{nombre:string,clase:string,estado:string}>,faltan:list<string>,alerta:bool,motivo:?string}
   */
  public static function evaluate(array $row, int $now, array $answers = []): array
  {
    $rule = self::current();
    $building = !in_array(trim((string) ($row['cargo'] ?? '')), $rule['sin_copropiedad'], true);
    $fields = $missing = [];
    $reason = null;
    foreach ($rule['campos'] as $key => $field) {
      $state = !$building && !empty($field['copropiedad']) ? 'no_aplica' : self::stateOf($row, (string) $key, (string) ($field['formato'] ?? ''), $rule, $now);
      $answer = $answers[$key] ?? ['', ''];
      if ($state === 'sin_verificar' && $answer[0] === 'confirmado' && $answer[1] === self::print($row[$key] ?? '')) $state = 'confirmado';
      if ($state === 'ausente' && $answer[0] === 'prefiere_no_informar' && $field['clase'] !== 'indispensable') $state = 'prefiere_no_informar';
      $fields[$key] = ['nombre' => (string) $field['nombre'], 'clase' => (string) $field['clase'], 'estado' => $state];
      if ($field['clase'] === 'opcional' || !in_array($state, self::MISSING, true)) continue;
      $missing[] = (string) $key;
      if ($reason !== 'indispensable') $reason = (string) $field['clase'];
    }
    return ['campos' => $fields, 'faltan' => $missing, 'alerta' => $missing !== [], 'motivo' => $reason];
  }

  /** Para saber si un dato confirmado cambió después, sin guardarlo otra vez. */
  public static function print(mixed $value): string
  {
    return substr(hash('sha256', trim((string) $value)), 0, 16);
  }

  /** @param array<string,mixed> $row @param array<string,mixed> $rule */
  private static function stateOf(array $row, string $key, string $format, array $rule, int $now): string
  {
    $value = trim((string) ($row[$key] ?? ''));
    if (in_array(PropertyMapService::normalize($value), $rule['vacios'], true)) return 'ausente';
    $digits = (string) preg_replace('/\D+/', '', $value);
    $valid = match ($format) {
      'telefono' => self::validPhone($digits, (string) preg_replace('/\D+/', '', (string) ($row['indicativo'] ?? ''))),
      'correo' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
      'documento' => strlen($digits) >= 5 && strlen($digits) <= 15,
      // Marca de tiempo: quien nació antes de 1970 la tiene negativa.
      'nacimiento' => (int) $value >= strtotime('-' . $rule['edad'][1] . ' years', $now) && (int) $value <= strtotime('-' . $rule['edad'][0] . ' years', $now),
      default => true,
    };
    return $valid ? 'sin_verificar' : 'formato_invalido';
  }

  /** En Colombia, diez números: un celular (3…) o un fijo (60…). Sin indicativo se toma como de Colombia. */
  private static function validPhone(string $digits, string $country): bool
  {
    if ($country !== '' && $country !== '57') return strlen($digits) >= 7 && strlen($digits) <= 15;
    if (strlen($digits) === 12 && str_starts_with($digits, '57')) $digits = substr($digits, 2);
    return preg_match('/^(3\d{9}|60\d{8})$/D', $digits) === 1;
  }

  /** «cumpleaños y municipio donde vive», «teléfono, sexo y 2 más». @param list<string> $keys */
  public static function sentence(array $keys, int $max = 3): string
  {
    $fields = self::current()['campos'];
    $names = array_map(static fn(string $key): string => mb_strtolower((string) $fields[$key]['nombre'], 'UTF-8'), $keys);
    if (count($names) > $max) $names = array_merge(array_slice($names, 0, $max - 1), [(count($names) - $max + 1) . ' más']);
    $last = array_pop($names);
    return $names === [] ? (string) $last : implode(', ', $names) . ' y ' . $last;
  }
}
