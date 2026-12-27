<?php

declare(strict_types=1);

namespace SCM\Commercial\Pph;

use SCM\Commercial\Contact\ContactRestrictions;
use SCM\Commercial\Tools\PropertyMapService;
use SCM\Core\Database;
use SCM\Support\ColombiaBusinessCalendar;

/**
 * Club PPH › Piloto de revisión: la lista fija de fichas que salían con la marca «Información incompleta» el 26 de diciembre de
 * 2026 en Parque Heredia, Manga y Castillogrande, y qué pasó con cada una (SKC Red 04, puntos 2 y 3).
 *
 *   - wp_scm_pph_cohort: la lista. Se guarda una vez y no cambia, aunque después cambie la ficha o el aliado salga del Club.
 *   - wp_scm_pph_reviews: una fila por revisión. Vale la última; quitar una mal hecha es otra fila. Abrir la ficha no cuenta.
 *   - wp_scm_pph_pilot_log: desde cuándo cuentan los 30 días y las horas de cada persona, que otra confirma.
 *
 * Qué dato confirmó o prefirió no decir queda con una huella, no con el dato. Los indicadores los cuenta solo Reportes
 * (ClubPphPiloto.php): un cambio de columnas, resultados o reglas va en los dos. La revista Esencia se pregunta aparte
 * (MagazinePreference) y no es condición para nada.
 */
final class AllyPilot
{
  public const ACTION = 'pph_revisar';
  public const COHORT = '2026-12';
  public const VERSION = 1;
  public const CUT = '2026-12-26';
  public const EXPECTED = 221;
  public const DAYS = 30;
  /** Lo que se buscó en el listado, por su conjunto o su barrio. */
  public const TEXTS = ['parque heredia' => 'Parque Heredia', 'manga' => 'Manga', 'castillogrande' => 'Castillogrande'];
  /** clave => [nombre, ayuda, días que se proponen para volver a revisarla]. */
  public const RESULTS = [
    'resuelta' => ['Quedó al día', 'Confirmó o corrigió todo lo que pide la ficha, dónde trabaja y por dónde se le encuentra.', 180],
    'pendiente' => ['Falta algo', 'Se habló, pero quedó algo por confirmar. Di qué falta y cuándo se vuelve a intentar.', 7],
    'no_contactable' => ['No se pudo contactar', 'No responde o el número no sirve. Di qué se intentó.', 7],
    'repetida' => ['Es la misma persona de otra ficha', 'Las dos fichas se conservan; en los indicadores cuenta una sola persona.', 0],
    'salio' => ['Ya no está en el Club', 'Se anota aquí. Para inactivarlo, usa Editar en Aliados.', 0],
  ];
  /** Con qué resultados la ficha ya no necesita más gestión. */
  public const SOLVED = ['resuelta', 'repetida', 'salio'];
  private const REMOVED = 'anulada';
  public const CHANNELS = ['whatsapp' => 'WhatsApp', 'llamada' => 'Llamadas', 'email' => 'Correo'];
  public const SOURCES = ['llamada' => 'En una llamada', 'whatsapp' => 'Por WhatsApp', 'correo' => 'Por correo', 'oficina' => 'En persona'];
  private const START = 'inicio';
  private const HOURS = 'horas';
  private const CONFIRM = 'confirma';
  private const PER_PAGE = 25;

  private bool $ready = false;
  /** @var list<array<string,mixed>>|null */
  private ?array $reviews = null;
  /** @var array<string,string> */
  private array $people = [];

  public function __construct(private Database $db)
  {
  }

  private function table(string $name): string
  {
    return $this->db->table('scm_pph_' . $name);
  }

  // ── La lista ────────────────────────────────────────────────────────

  /** @return array<int,array{grupos:list<string>,faltaban:list<string>,activo:bool}> id del aliado => cómo estaba */
  public function cohort(): array
  {
    $this->ensureTables();
    $out = [];
    foreach ($this->db->getResults('SELECT * FROM `' . $this->table('cohort') . '` WHERE `cohorte` = ? ORDER BY `id`', [self::COHORT]) as $row) {
      $out[(int) $row['id_aliado']] = ['grupos' => array_values(array_filter(explode(',', (string) $row['grupos']))), 'faltaban' => array_values(array_filter(explode(',', (string) $row['faltaban']))), 'activo' => (int) $row['activo'] === 1];
    }
    return $out;
  }

  /** Quiénes entrarían hoy con la búsqueda del 26 de diciembre. @return array{filas:array<int,array{grupos:list<string>,faltaban:list<string>,activo:bool,alta:int}>,por_grupo:array<string,int>} */
  public function candidates(int $now): array
  {
    $limit = self::day(self::CUT)->modify('+1 day')->getTimestamp();
    $rows = [];
    $groups = array_fill_keys(array_keys(self::TEXTS), 0);
    foreach ($this->db->getResults('SELECT * FROM `' . $this->db->table('jet_cct_club_pph') . "` WHERE COALESCE(`cct_status`, '') <> 'trash' AND TRIM(COALESCE(`informacion_completa`, '')) <> 'Si' ORDER BY `_ID`") as $row) {
      if ((int) $row['fecha'] >= $limit) continue;
      $place = PropertyMapService::normalize($row['nombre_copropiedad'] . ' | ' . $row['barrio_copropiedad']);
      $found = array_values(array_filter(array_keys(self::TEXTS), static fn(string $text): bool => str_contains($place, $text)));
      if ($found === []) continue;
      foreach ($found as $text) $groups[$text]++;
      $rows[(int) $row['_ID']] = ['grupos' => $found, 'faltaban' => AllyFile::evaluate($row, $now)['faltan'], 'activo' => trim((string) $row['activo']) === 'Si', 'alta' => (int) $row['fecha']];
    }
    return ['filas' => $rows, 'por_grupo' => $groups];
  }

  /** Guarda la lista. Solo una vez. */
  public function freeze(string $actor, int $now): string
  {
    $this->ensureTables();
    if ($this->cohort() !== []) throw new \InvalidArgumentException('La lista del piloto ya está guardada.');
    $rows = $this->candidates($now)['filas'];
    if ($rows === []) throw new \InvalidArgumentException('No hay fichas para la lista.');
    $this->transaction(function () use ($rows, $actor, $now): void {
      foreach ($rows as $id => $row) {
        $this->db->insert($this->table('cohort'), ['cohorte' => self::COHORT, 'version' => self::VERSION, 'id_aliado' => $id, 'grupos' => implode(',', $row['grupos']), 'faltaban' => implode(',', $row['faltaban']), 'activo' => $row['activo'] ? 1 : 0, 'alta' => $row['alta'],
          'fuente' => 'Listado del Club PPH con «Información incompleta» y altas hasta el ' . self::CUT, 'id_empleado' => $actor, 'fecha' => $now]);
      }
    });
    return 'Lista guardada con ' . count($rows) . ' fichas. Ya no cambia.';
  }

  /** Desde qué día cuentan los 30 días (marca de tiempo) o 0. */
  public function startedAt(): int
  {
    $this->ensureTables();
    return (int) $this->db->getVar('SELECT `dia` FROM `' . $this->table('pilot_log') . '` WHERE `accion` = ? AND `cohorte` = ? ORDER BY `id` DESC LIMIT 1', [self::START, self::COHORT]);
  }

  public function start(string $day, string $actor, int $now): string
  {
    if ($this->cohort() === []) throw new \InvalidArgumentException('Primero guarda la lista del piloto.');
    if ($this->reviews() !== []) throw new \InvalidArgumentException('Ya hay fichas revisadas: la fecha de inicio no se puede cambiar.');
    $at = self::day($day)->getTimestamp();
    if ($at < self::day(self::CUT)->getTimestamp() || $at > $now + 90 * 86400) throw new \InvalidArgumentException('Elige una fecha desde el ' . self::day(self::CUT)->format('d/m/Y') . ' y a máximo 90 días.');
    $this->log(['accion' => self::START, 'dia' => $at], $actor, $now);
    return 'El piloto cuenta desde el ' . self::shown($at) . '.';
  }

  // ── Revisiones ──────────────────────────────────────────────────────

  /** Las que nadie quitó, en orden. @return list<array<string,mixed>> */
  public function reviews(): array
  {
    if ($this->reviews !== null) return $this->reviews;
    $this->ensureTables();
    $removed = $rows = [];
    foreach ($this->db->getResults('SELECT * FROM `' . $this->table('reviews') . '` WHERE `cohorte` = ? ORDER BY `id`', [self::COHORT]) as $row) {
      if ($row['resultado'] === self::REMOVED) $removed[(int) $row['id_revision']] = true;
      else $rows[] = $row;
    }
    return $this->reviews = array_values(array_filter($rows, static fn(array $row): bool => !isset($removed[(int) $row['id']])));
  }

  /** Lo último que dijo cada aliado de cada dato, para AllyFile::evaluate. @return array<int,array<string,array{0:string,1:string}>> */
  public function answers(): array
  {
    $out = [];
    foreach ($this->reviews() as $row) {
      foreach ((array) json_decode((string) $row['campos'], true) as $field => $answer) if (is_array($answer)) $out[(int) $row['id_aliado']][(string) $field] = [(string) ($answer[0] ?? ''), (string) ($answer[1] ?? '')];
    }
    return $out;
  }

  /** @return array<int,array<string,mixed>> id del aliado => su última revisión */
  public function latest(): array
  {
    return array_column($this->reviews(), null, 'id_aliado');
  }

  /**
   * Comprueba lo que llega de la ventana y dice qué se guarda y qué dato de la ficha hay que corregir. No escribe nada.
   * @param array<string,mixed> $row ficha del aliado
   * @param array<string,mixed> $input resultado, campos (JSON: campo => {valor, estado}), vinculo, canal, fuente, referencia, tarjeta, proxima, nota, token
   * @return array{revision:array<string,mixed>,cambios:array<string,string>}
   * @throws \InvalidArgumentException Con lo que falta.
   */
  public function prepare(array $row, array $input, int $now): array
  {
    $text = ContactRestrictions::reader($input);
    $id = (int) $row['_ID'];
    if (!isset($this->cohort()[$id])) throw new \InvalidArgumentException('Este aliado no está en la lista del piloto.');
    $start = $this->startedAt();
    if ($start === 0 || $start > $now) throw new \InvalidArgumentException($start === 0 ? 'Falta decir desde qué día cuenta el piloto.' : 'El piloto empieza el ' . self::shown($start) . '.');
    $token = $text('token', 40);
    if (preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) throw new \InvalidArgumentException('Vuelve a abrir la ventana.');
    $result = $text('resultado', 20);
    if (!isset(self::RESULTS[$result])) throw new \InvalidArgumentException('Elige cómo quedó la revisión.');
    $spoke = in_array($result, ['resuelta', 'pendiente'], true);
    [$answers, $changes] = $spoke ? $this->fields($row, $input, $now) : [[], []];
    $after = $changes + $row;
    $review = ['token' => $token, 'id_aliado' => $id, 'resultado' => $result, 'corregidos' => implode(',', array_keys($changes)), 'nota' => $text('nota', 300)];

    $file = AllyFile::evaluate($after, $now, $answers + ($this->answers()[$id] ?? []));
    $building = $file['campos']['nombre_copropiedad']['estado'] !== 'no_aplica';
    $link = $spoke ? $text('vinculo', 12) : '';
    if ($spoke && !$building) $link = 'no_aplica';
    elseif ($link !== '' && !in_array($link, ['sigue', 'no'], true)) throw new \InvalidArgumentException('Di si trabaja en la propiedad que dice su ficha.');
    $channel = $spoke ? $text('canal', 12) : '';
    if ($channel !== '') {
      if (!isset(self::CHANNELS[$channel])) throw new \InvalidArgumentException('Elige por dónde se le encuentra.');
      $field = $channel === 'email' ? 'correo' : 'telefono';
      if (in_array($file['campos'][$field]['estado'], AllyFile::MISSING, true)) throw new \InvalidArgumentException('Para ese medio hace falta un ' . ($field === 'correo' ? 'correo' : 'teléfono') . ' bien escrito.');
      if ((new ContactRestrictions($this->db))->unreachable((string) $after[$field], $channel) !== '') throw new \InvalidArgumentException('Ese ' . ($field === 'correo' ? 'correo' : 'número') . ' está anotado como equivocado en Bajas y pausas. Corrígelo o elige otro medio.');
    }
    $review += ['vinculo' => $link, 'canal' => $channel];

    if ($result === 'resuelta') {
      $left = [];
      foreach ($file['campos'] as $key => $field) {
        if ($field['clase'] === 'opcional' || in_array($field['estado'], ['confirmado', 'prefiere_no_informar', 'no_aplica'], true)) continue;
        if ($link === 'no' && in_array($key, ['nombre_copropiedad', 'barrio_copropiedad'], true)) continue;
        $left[] = (string) $key;
      }
      if ($left !== []) throw new \InvalidArgumentException('Para que quede al día falta confirmar: ' . AllyFile::sentence($left, 12) . '. Si no se pudo, elige «' . self::RESULTS['pendiente'][0] . '».');
      if ($link === '') throw new \InvalidArgumentException('Di si trabaja en la propiedad que dice su ficha.');
      if ($channel === '') throw new \InvalidArgumentException('Elige por dónde se le encuentra.');
    } elseif (mb_strlen($review['nota'], 'UTF-8') < 5) {
      throw new \InvalidArgumentException(match ($result) { 'pendiente' => 'Escribe qué quedó faltando.', 'no_contactable' => 'Escribe qué se intentó.', 'repetida' => 'Escribe cómo se supo que es la misma persona.', default => 'Escribe cómo se supo.' });
    }
    $source = $text('fuente', 20);
    if (($spoke || $source !== '') && !isset(self::SOURCES[$source])) throw new \InvalidArgumentException('Elige cómo hablaste con el aliado.');
    $review += ['fuente' => $source, 'referencia' => $text('referencia', 80)];
    if ($spoke && mb_strlen($review['referencia'], 'UTF-8') < 3) throw new \InvalidArgumentException('Escribe dónde quedó: el chat, la llamada, el correo o la visita.');
    if ($result === 'repetida') $review['repetida_de'] = $this->twin($id, $text('tarjeta', 12));
    if (self::RESULTS[$result][2] > 0) {
      $next = self::day($text('proxima', 10))->getTimestamp();
      if ($next <= $now || $next > $now + 366 * 86400) throw new \InvalidArgumentException('Elige cuándo se vuelve a revisar: una fecha futura, de máximo un año.');
      $review['proxima'] = $next;
    }
    return ['revision' => $review + ['campos' => json_encode((object) $answers, JSON_THROW_ON_ERROR)], 'cambios' => $changes];
  }

  /**
   * Dato por dato: lo confirmó (si lo cambió, se corrige) o prefiere no decirlo.
   * @param array<string,mixed> $row @param array<string,mixed> $input
   * @return array{0:array<string,array{0:string,1:string}>,1:array<string,string>} respuestas y correcciones
   */
  private function fields(array $row, array $input, int $now): array
  {
    $sent = json_decode(is_string($input['campos'] ?? null) ? $input['campos'] : '', true);
    $before = AllyFile::evaluate($row, $now)['campos'];
    $answers = $changes = [];
    foreach (is_array($sent) ? $sent : [] as $key => $item) {
      if (!isset($before[$key]) || !is_array($item) || $before[$key]['estado'] === 'no_aplica') continue;
      $name = mb_strtolower($before[$key]['nombre'], 'UTF-8');
      $state = is_string($item['estado'] ?? null) ? $item['estado'] : '';
      $value = self::clean((string) $key, is_scalar($item['valor'] ?? null) ? (string) $item['valor'] : '');
      $changed = $value !== self::clean((string) $key, self::display((string) $key, $row));
      if ($state === 'prefiere_no_informar') {
        if ($before[$key]['clase'] === 'indispensable') throw new \InvalidArgumentException('Sin ' . $name . ' la ficha no sirve: no se puede dejar sin decir.');
        if (!in_array($before[$key]['estado'], AllyFile::MISSING, true)) throw new \InvalidArgumentException('Su ficha ya tiene ' . $name . '. Si pide borrarlo, regístralo como solicitud en Gestionar contacto.');
        // Lo mal escrito se quita: no es un dato.
        if ($before[$key]['estado'] === 'formato_invalido') $changes[$key] = $key === 'cumpleanos' ? '0' : '';
        $answers[$key] = [$state, ''];
        continue;
      }
      if ($state !== 'confirmado') {
        if ($changed) throw new \InvalidArgumentException('Cambiaste ' . $name . ': marca que lo confirmó.');
        continue;
      }
      if ($changed) $changes[$key] = $key === 'cumpleanos' ? (string) (int) strtotime($value . ' 00:00:00') : $value;
      if ($key === 'cargo' && !in_array($value, ClubPphService::CARGOS, true) || $key === 'sexo' && !in_array($value, ClubPphService::SEXOS, true)) throw new \InvalidArgumentException('Elige ' . $name . ' de la lista.');
      $answers[$key] = [$state, ''];
    }
    if (isset($changes['cargo']) && ClubPphService::worksInBuilding((string) $row['cargo']) !== ClubPphService::worksInBuilding($changes['cargo'])) throw new \InvalidArgumentException('Ese cargo cambia lo que pide la ficha: corrígelo primero en Aliados › Editar.');
    $after = $changes + $row;
    $states = AllyFile::evaluate($after, $now)['campos'];
    foreach ($answers as $key => $answer) {
      if ($answer[0] !== 'confirmado') continue;
      if (in_array($states[$key]['estado'], AllyFile::MISSING, true)) throw new \InvalidArgumentException('Revisa ' . mb_strtolower($states[$key]['nombre'], 'UTF-8') . ': ' . ($states[$key]['estado'] === 'ausente' ? 'está vacío.' : 'está mal escrito.'));
      $answers[$key][1] = AllyFile::print($after[$key] ?? '');
    }
    return [$answers, $changes];
  }

  /** Como se escribe en la ventana. @param array<string,mixed> $row */
  public static function display(string $key, array $row): string
  {
    $value = trim((string) ($row[$key] ?? ''));
    if ($key === 'cumpleanos') return (int) $value !== 0 ? date('Y-m-d', (int) $value) : '';
    return $key === 'documento' && (int) $value === 0 ? '' : $value;
  }

  private static function clean(string $key, string $value): string
  {
    $value = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($value))), 0, 150, 'UTF-8');
    if (in_array($key, ['telefono', 'documento'], true)) return (string) preg_replace('/\D+/', '', $value);
    return $key === 'cumpleanos' && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1 ? '' : $value;
  }

  private function twin(int $id, string $card): int
  {
    $other = ctype_digit($card) ? (int) $this->db->getVar('SELECT `_ID` FROM `' . $this->db->table('jet_cct_club_pph') . "` WHERE TRIM(`tarjeta_bienvenida`) = ? AND COALESCE(`cct_status`, '') <> 'trash' LIMIT 1", [$card]) : 0;
    if ($other === 0 || $other === $id) throw new \InvalidArgumentException('Escribe la tarjeta de la otra ficha de la misma persona.');
    $review = $this->latest()[$other] ?? null;
    if ($review !== null && $review['resultado'] === 'repetida') throw new \InvalidArgumentException('Esa otra ficha ya está anotada como repetida. Escribe la tarjeta de la que se conserva.');
    return $other;
  }

  /** Si esa ventana ya se había guardado. */
  public function saved(string $token): bool
  {
    $this->ensureTables();
    return $this->db->getVar('SELECT 1 FROM `' . $this->table('reviews') . '` WHERE `token` = ? LIMIT 1', [$token]) !== null;
  }

  /** @param array<string,mixed> $review prepare()['revision'] */
  public function add(array $review, string $actor, int $now): void
  {
    $this->db->insert($this->table('reviews'), $review + ['cohorte' => self::COHORT, 'id_revision' => 0, 'repetida_de' => 0, 'proxima' => 0, 'id_empleado' => $actor, 'fecha' => $now]);
    $this->reviews = null;
  }

  /** Quita la última revisión de un aliado, si la hizo la misma persona. Lo que se corrigió en la ficha no se devuelve. */
  public function remove(int $ally, string $reason, string $actor, int $now): string
  {
    $review = $this->latest()[$ally] ?? null;
    if ($review === null) throw new \InvalidArgumentException('Esa ficha no tiene una revisión.');
    if ((string) $review['id_empleado'] !== $actor) throw new \InvalidArgumentException('Solo la quita quien la hizo.');
    $reason = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($reason))), 0, 300, 'UTF-8');
    if (mb_strlen($reason, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe por qué se quita.');
    $this->add(['token' => bin2hex(random_bytes(16)), 'id_aliado' => $ally, 'resultado' => self::REMOVED, 'id_revision' => (int) $review['id'], 'campos' => '{}', 'corregidos' => '', 'vinculo' => '', 'canal' => '', 'fuente' => '', 'referencia' => '', 'nota' => $reason], $actor, $now);
    return 'Revisión quitada. Queda en el historial.';
  }

  // ── Horas ───────────────────────────────────────────────────────────

  /** Cuánto dedicó una persona un día. Si lo vuelve a anotar, vale lo último y hay que confirmarlo otra vez. */
  public function addHours(string $day, string $hours, string $actor, int $now): string
  {
    $start = $this->startedAt();
    $at = self::day($day)->getTimestamp();
    if ($start === 0 || $at < $start || $at > $now) throw new \InvalidArgumentException('Elige un día desde que empezó el piloto y hasta hoy.');
    $value = str_replace(',', '.', trim($hours));
    if (!is_numeric($value) || (float) $value < 0 || (float) $value > 12) throw new \InvalidArgumentException('Escribe las horas, de 0 a 12.');
    $this->log(['accion' => self::HOURS, 'dia' => $at, 'horas' => round((float) $value, 2)], $actor, $now);
    return 'Horas anotadas. Cuentan cuando otra persona las confirme.';
  }

  /** Las confirma otra persona. */
  public function confirmHours(int $id, string $actor, int $now): string
  {
    $row = array_column($this->hours(), null, 'id')[$id] ?? null;
    if ($row === null) throw new \InvalidArgumentException('Esas horas se cambiaron. Actualiza la página.');
    if ($row['confirmada']) return 'Ya estaban confirmadas.';
    if ($row['id_empleado'] === $actor) throw new \InvalidArgumentException('Tus horas las confirma otra persona.');
    $this->log(['accion' => self::CONFIRM, 'dia' => $row['dia'], 'id_registro' => $id], $actor, $now);
    return 'Horas confirmadas.';
  }

  /** Lo último de cada persona y día. @return list<array{id:int,dia:int,horas:float,id_empleado:string,confirmada:bool}> */
  public function hours(): array
  {
    $this->ensureTables();
    $rows = [];
    foreach ($this->db->getResults('SELECT * FROM `' . $this->table('pilot_log') . '` WHERE `cohorte` = ? ORDER BY `id`', [self::COHORT]) as $row) {
      if ($row['accion'] === self::HOURS) $rows[$row['id_empleado'] . '|' . $row['dia']] = ['id' => (int) $row['id'], 'dia' => (int) $row['dia'], 'horas' => (float) $row['horas'], 'id_empleado' => (string) $row['id_empleado'], 'confirmada' => false];
      elseif ($row['accion'] === self::CONFIRM) foreach ($rows as $key => $item) if ($item['id'] === (int) $row['id_registro']) $rows[$key]['confirmada'] = true;
    }
    $rows = array_values(array_filter($rows, static fn(array $row): bool => $row['horas'] > 0));
    usort($rows, static fn(array $a, array $b): int => [$b['dia'], $a['id_empleado']] <=> [$a['dia'], $b['id_empleado']]);
    return $rows;
  }

  // ── Lo que se muestra ───────────────────────────────────────────────

  /**
   * @param array<string,mixed> $input pl_estado, pl_grupo, pl_q y pl_pag
   * @param ?string $employee solo sus aliados, o null para todos
   * @return array<string,mixed>
   */
  public function board(array $input, ?string $employee, int $now): array
  {
    $text = ContactRestrictions::reader($input);
    $cohort = $this->cohort();
    $start = $this->startedAt();
    $out = ['guardada' => $cohort !== [], 'inicio' => $start, 'fin' => $start > 0 ? $start + self::DAYS * 86400 : 0, 'empezo' => $start > 0 && $start <= $now, 'hay_revisiones' => $this->reviews() !== []];
    if ($cohort === []) {
      $candidates = $this->candidates($now);
      return $out + ['candidatas' => count($candidates['filas']), 'por_grupo' => $candidates['por_grupo']];
    }
    $allies = [];
    foreach ($this->db->getResults('SELECT * FROM `' . $this->db->table('jet_cct_club_pph') . '` WHERE `_ID` IN (' . implode(',', array_keys($cohort)) . ')') as $row) $allies[(int) $row['_ID']] = $row;
    $latest = $this->latest();
    $answers = $this->answers();
    $restrictions = new ContactRestrictions($this->db);
    $q = PropertyMapService::normalize($text('pl_q', 120));
    $group = isset(self::TEXTS[$text('pl_grupo', 30)]) ? $text('pl_grupo', 30) : '';
    $groups = ['todas' => [], 'por_revisar' => [], 'pendientes' => [], 'no_contactables' => [], 'volver' => [], 'resueltas' => []];
    foreach ($cohort as $id => $then) {
      $row = $allies[$id] ?? null;
      if ($employee !== null && ($row === null || $employee === '' || trim((string) $row['id_empleado']) !== $employee)) continue;
      if ($group !== '' && !in_array($group, $then['grupos'], true)) continue;
      if ($q !== '' && ($row === null || !str_contains(PropertyMapService::normalize(implode(' | ', [$row['nombre'], $row['tarjeta_bienvenida'], $row['telefono'], $row['nombre_copropiedad'], $row['barrio_copropiedad']])), $q))) continue;
      $review = $latest[$id] ?? null;
      $item = ['id' => $id, 'entonces' => $then, 'fila' => $row, 'revision' => $review];
      $groups['todas'][] = $item;
      if ($review === null) $groups['por_revisar'][] = $item;
      else $groups[in_array($review['resultado'], self::SOLVED, true) ? 'resueltas' : ($review['resultado'] === 'pendiente' ? 'pendientes' : 'no_contactables')][] = $item;
      if ($review !== null && (int) $review['proxima'] > 0 && (int) $review['proxima'] <= $now) $groups['volver'][] = $item;
    }
    $state = isset($groups[$text('pl_estado', 20)]) ? $text('pl_estado', 20) : ($groups['por_revisar'] !== [] ? 'por_revisar' : 'todas');
    $page = max(1, (int) $text('pl_pag', 6));
    return $out + ['estado' => $state, 'grupo' => $group, 'q' => $text('pl_q', 120), 'total' => count($groups[$state]), 'conteos' => array_map('count', $groups), 'page' => $page, 'per_page' => self::PER_PAGE,
      'filas' => array_map(function (array $item) use ($answers, $restrictions, $now): array {
        $row = $item['fila'];
        if ($row === null) return $item + ['faltan' => [], 'freno' => ''];
        $hit = $restrictions->against($row, 'llamada');
        return $item + ['faltan' => AllyFile::evaluate($row, $now, $answers[$item['id']] ?? [])['faltan'], 'freno' => $hit !== null && $hit['todo'] ? $hit['texto'] : ''];
      }, array_slice($groups[$state], ($page - 1) * self::PER_PAGE, self::PER_PAGE))];
  }

  /** Las revisiones de un aliado, de la más nueva a la más vieja. @return list<array<string,mixed>> */
  public function history(int $ally): array
  {
    return array_map(fn(array $row): array => $row + ['quien' => $this->employee((string) $row['id_empleado']), 'cuando' => self::shown((int) $row['fecha'])], array_reverse(array_values(array_filter($this->reviews(), static fn(array $row): bool => (int) $row['id_aliado'] === $ally))));
  }

  public function employee(string $id): string
  {
    return $this->people[$id] ??= trim((string) $this->db->getVar('SELECT `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [$id])) ?: 'Funcionario';
  }

  public static function shown(int $at): string
  {
    return (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE))->format('d/m/Y');
  }

  private static function day(string $day): \DateTimeImmutable
  {
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($day), new \DateTimeZone(ColombiaBusinessCalendar::TIMEZONE));
    if ($date === false || $date->format('Y-m-d') !== trim($day)) throw new \InvalidArgumentException('Elige una fecha.');
    return $date;
  }

  // ── Tablas ──────────────────────────────────────────────────────────

  /** @param array<string,mixed> $row */
  private function log(array $row, string $actor, int $now): void
  {
    $this->db->insert($this->table('pilot_log'), $row + ['cohorte' => self::COHORT, 'horas' => 0, 'id_registro' => 0, 'id_empleado' => $actor, 'fecha' => $now]);
  }

  /** @param callable():void $work */
  public function transaction(callable $work): void
  {
    // MySQL cierra la transacción al crear una tabla.
    $this->ensureTables();
    $pdo = $this->db->pdo();
    $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
      $work();
      if ($owns) $pdo->commit();
    } catch (\Throwable $exception) {
      if ($owns) $pdo->rollBack();
      $this->reviews = null;
      throw $exception;
    }
  }

  private function ensureTables(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $end = $mysql ? ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ')';
    $who = '`id_empleado` VARCHAR(40) NOT NULL DEFAULT \'\', `fecha` BIGINT NOT NULL DEFAULT 0';
    foreach ([
      'cohort' => "`cohorte` VARCHAR(20) NOT NULL, `version` INT NOT NULL DEFAULT 1, `id_aliado` BIGINT NOT NULL, `grupos` VARCHAR(120) NOT NULL DEFAULT '', `faltaban` VARCHAR(300) NOT NULL DEFAULT '', `activo` TINYINT NOT NULL DEFAULT 0, `alta` BIGINT NOT NULL DEFAULT 0, `fuente` VARCHAR(160) NOT NULL DEFAULT '', {$who}, UNIQUE (`cohorte`, `id_aliado`)",
      'reviews' => "`token` VARCHAR(40) NOT NULL, `cohorte` VARCHAR(20) NOT NULL, `id_aliado` BIGINT NOT NULL, `resultado` VARCHAR(20) NOT NULL, `id_revision` BIGINT NOT NULL DEFAULT 0, `campos` TEXT NOT NULL, `corregidos` VARCHAR(300) NOT NULL DEFAULT '', `vinculo` VARCHAR(12) NOT NULL DEFAULT '', `canal` VARCHAR(12) NOT NULL DEFAULT '',"
        . " `fuente` VARCHAR(20) NOT NULL DEFAULT '', `referencia` VARCHAR(80) NOT NULL DEFAULT '', `repetida_de` BIGINT NOT NULL DEFAULT 0, `proxima` BIGINT NOT NULL DEFAULT 0, `nota` VARCHAR(300) NOT NULL DEFAULT '', {$who}, UNIQUE (`token`)",
      'pilot_log' => "`cohorte` VARCHAR(20) NOT NULL, `accion` VARCHAR(12) NOT NULL, `dia` BIGINT NOT NULL DEFAULT 0, `horas` DECIMAL(5,2) NOT NULL DEFAULT 0, `id_registro` BIGINT NOT NULL DEFAULT 0, {$who}",
    ] as $name => $columns) $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $this->table($name) . "` (`id` {$key}, {$columns}{$end}");
    $this->ready = true;
  }
}
