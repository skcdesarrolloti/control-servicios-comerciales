<?php

declare(strict_types=1);

namespace SCM\Commercial\Sales;

use SCM\Commercial\CommercialPropertySaleService;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Commercial\CompetitorAgencies;
use SCM\Core\Database;

/**
 * Inmuebles › Ventas por revisar: de cada «Vendido» dice si la venta fue nuestra, de otro o está por confirmar.
 *
 * Que una tarea o un inmueble digan Vendido no prueba que la venta sea nuestra. Es nuestra cuando está registrada en
 * inmuebles_vendidos (lo que cuentan las metas) y tiene un soporte. Los casos salen de tres lugares, y cada venta sale una vez:
 *   v{ID}      una venta registrada: le falta el soporte, está repetida, o su inmueble o su tarea dicen otra cosa;
 *   t{TAREA}   una tarea cerrada como Vendido sin venta registrada;
 *   i{CÓDIGO}  un inmueble despublicado como Vendido sin venta registrada. Si el motivo dice que se vendió de forma directa o
 *              por otra inmobiliaria ya se sabe que no fue nuestra y no hay que revisarlo.
 * Lo que se responde queda en wp_scm_sale_reviews con su historial. Ninguna respuesta cambia la tarea ni despublica el
 * inmueble. Reportes lee la tabla (backend: VentasConciliadas).
 */
final class SaleReviews
{
  public const ACTION = 'venta_revisar';
  public const TABLE = 'scm_sale_reviews';
  public const OWN = 'propia';
  public const EXTERNAL = 'externa';
  public const PENDING = 'pendiente';
  public const NOT_SOLD = 'no_vendido';
  public const VOID = 'anulada';
  public const GROUPS = ['por_revisar' => 'Por revisar', 'nuestras' => 'Vendidas por nosotros', 'externas' => 'Vendidas por otros', 'descartadas' => 'Anuladas o sin venta'];
  /** Quién vendió, si no fuimos nosotros. */
  public const SELLERS = ['propietario' => 'El propietario, directamente', 'otra' => 'Otra inmobiliaria', 'desconocido' => 'Por fuera, no se sabe con quién'];
  public const MAX_NOTE = 600;
  /** Solo lo del último año: lo anterior ya no se puede corregir en las metas. */
  private const LOOK_BACK = 365;
  /** Hasta cuándo atrás puede ser la venta que se registra desde aquí. */
  private const MAX_AGE = 730;

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db)
  {
    $this->table = $db->table(self::TABLE);
  }

  // ------------------------------------------------------------ Listado

  /**
   * @param array<string,mixed> $filters grupo_venta, busqueda, id_funcionario
   * @return array{rows:list<array<string,mixed>>,counts:array<string,int>,grupo:string}
   */
  public function listing(array $filters, string $employee, bool $team, int $now): array
  {
    $person = $team ? trim((string) ($filters['id_funcionario'] ?? '')) : trim($employee);
    $search = mb_strtolower(trim((string) ($filters['busqueda'] ?? '')), 'UTF-8');
    $counts = array_fill_keys(array_keys(self::GROUPS), 0);
    $chosen = isset(self::GROUPS[$filters['grupo_venta'] ?? '']) ? (string) $filters['grupo_venta'] : 'por_revisar';
    if (!$team && $person === '') return ['rows' => [], 'counts' => $counts, 'grupo' => $chosen];
    $rows = [];
    foreach ($this->cases($now) as $case) {
      if ($person !== '' && $case['id_empleado'] !== $person) continue;
      if ($search !== '' && !str_contains(mb_strtolower($case['codigo'] . ' ' . $case['titulo'] . ' ' . ($case['id_tarea'] ?: ''), 'UTF-8'), $search)) continue;
      $counts[$case['grupo']]++;
      if ($case['grupo'] === $chosen) $rows[] = $case;
    }
    return ['rows' => array_slice($rows, 0, 200), 'counts' => $counts, 'grupo' => $chosen];
  }

  /** Cuántas hay por revisar, para el menú; null si no se puede calcular. */
  public function pendingCount(string $employee, bool $team, int $now): ?int
  {
    try {
      return $this->listing([], $employee, $team, $now)['counts']['por_revisar'];
    } catch (\Throwable $error) {
      error_log('[ventas] ' . $error->getMessage());
      return null;
    }
  }

  /** @return list<array<string,mixed>> De la más reciente a la más antigua. */
  public function cases(int $now): array
  {
    $since = $now - self::LOOK_BACK * 86400;
    $sales = $this->db->getResults('SELECT `_ID`, `fecha`, `id_inmueble`, `id__ticket`, `id_empleado`, `valor`, `tipo_inmueble` FROM `' . $this->db->table('jet_cct_inmuebles_vendidos') . '` ORDER BY `fecha` DESC, `_ID` DESC');
    $soldTasks = $soldCodes = [];
    foreach ($sales as $sale) {
      if ((int) trim((string) $sale['id__ticket']) > 0) $soldTasks[(int) trim((string) $sale['id__ticket'])] = true;
      $soldCodes[trim((string) $sale['id_inmueble'])][] = (int) $sale['_ID'];
    }
    $sales = array_values(array_filter($sales, static fn(array $sale): bool => (int) $sale['fecha'] >= $since));

    $topics = array_values(array_filter(CommercialTicketsRepository::COMMERCIAL_TOPICS, static fn(string $topic): bool => CommercialPropertySaleService::appliesTo(['tema_ayuda' => $topic])));
    $tasks = $topics === [] ? [] : array_values(array_filter(
      $this->db->getResults('SELECT `_ID`, `asunto`, `id_inmueble`, `id_empleado`, `fecha_actualizacion`, `fecha_cierre` FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `tema_ayuda` IN (' . implode(',', array_fill(0, count($topics), '?')) . ") AND TRIM(`estado_comercial`) = 'Vendido'", $topics),
      static fn(array $task): bool => !isset($soldTasks[(int) $task['_ID']]) && self::closedAt($task) >= $since
    ));
    $unpublished = [];
    foreach ($this->db->getResults('SELECT `id_inmueble`, `fecha`, `observacion_despublicacion`, `id_empleado`, `id_empleado_dueno`, `evidencia_texto` FROM `' . $this->db->table('jet_cct_despublicaciones') . "` WHERE `estado` = 'Vendido' AND `fecha` >= ? ORDER BY `fecha`", [$since]) as $row) $unpublished[trim((string) $row['id_inmueble'])] = $row;

    $codes = array_merge(array_map(static fn(array $sale): string => trim((string) $sale['id_inmueble']), $sales), array_map([self::class, 'taskCode'], $tasks), array_map('strval', array_keys($unpublished)));
    $properties = $this->properties($codes);
    $states = $this->taskStates(array_map(static fn(array $sale): int => (int) trim((string) $sale['id__ticket']), $sales));
    $reviews = $this->reviews();

    $out = $seen = [];
    foreach ($sales as $sale) {
      $code = trim((string) $sale['id_inmueble']);
      $task = (int) trim((string) $sale['id__ticket']);
      $review = $reviews['v' . $sale['_ID']] ?? null;
      $problems = [];
      if (trim((string) ($review['soporte'] ?? '')) === '') $problems[] = 'Falta el soporte de la venta';
      if (count($soldCodes[$code] ?? []) > 1) $problems[] = 'Este inmueble tiene ' . count($soldCodes[$code]) . ' ventas registradas';
      if ((int) preg_replace('/\D+/', '', (string) $sale['valor']) <= 0) $problems[] = 'La venta no tiene valor';
      $state = trim((string) ($properties[$code]['estado'] ?? ''));
      if ($state !== '' && !in_array($state, CommercialPropertySaleService::BLOCKED_STATES, true)) $problems[] = 'El inmueble está como ' . $state;
      if ($task > 0 && isset($states[$task]) && $states[$task] !== CommercialPropertySaleService::SOLD) $problems[] = 'La tarea está como ' . $states[$task];
      $seen[$code] = true;
      $out[] = $this->row('v' . $sale['_ID'], $code, $task, (string) $sale['id_empleado'], (int) $sale['fecha'], $properties, $review, $problems === [] ? 'nuestras' : 'por_revisar', $problems)
        + ['valor' => (int) preg_replace('/\D+/', '', (string) $sale['valor']), 'id_venta' => (int) $sale['_ID']];
    }
    foreach ($tasks as $task) {
      $code = self::taskCode($task);
      if ($code !== '') $seen[$code] = true;
      $review = $reviews['t' . $task['_ID']] ?? null;
      $out[] = $this->row('t' . $task['_ID'], $code, (int) $task['_ID'], (string) $task['id_empleado'], self::closedAt($task), $properties, $review, self::group($review), ['La tarea dice Vendido y no hay una venta registrada'], trim((string) $task['asunto'])) + ['valor' => 0, 'id_venta' => 0];
    }
    foreach ($unpublished as $code => $row) {
      $code = (string) $code;
      // Con venta registrada o con su tarea ya salió arriba; publicado otra vez, no se vendió.
      if ($code === '' || isset($seen[$code]) || isset($soldCodes[$code]) || !in_array(trim((string) ($properties[$code]['estado'] ?? '')), CommercialPropertySaleService::BLOCKED_STATES, true)) continue;
      $review = $reviews['i' . $code] ?? null;
      $reason = trim((string) $row['observacion_despublicacion']);
      $seller = self::sellerFrom($reason);
      if ($review === null && $seller !== '') $review = ['clase' => self::EXTERNAL, 'vendedor' => $seller, 'nota' => 'Motivo de la despublicación: ' . $reason . '.', 'soporte' => '', 'inmobiliaria' => '', 'fecha' => (int) $row['fecha'], 'autor' => ''];
      $out[] = $this->row('i' . $code, $code, 0, trim((string) $row['id_empleado_dueno']) ?: (string) $row['id_empleado'], (int) $row['fecha'], $properties, $review, self::group($review), ['El inmueble se despublicó como Vendido' . ($reason !== '' ? ' («' . $reason . '»)' : '') . ' y no hay una venta registrada']) + ['valor' => 0, 'id_venta' => 0];
    }
    usort($out, static fn(array $a, array $b): int => [$b['fecha'], $b['clave']] <=> [$a['fecha'], $a['clave']]);
    return $out;
  }

  /** Quién vendió según el motivo de la despublicación; '' si dice que fuimos nosotros o no se sabe. */
  public static function sellerFrom(string $reason): string
  {
    $plain = CompetitorAgencies::plain($reason);
    if (str_contains($plain, 'nosotros')) return '';
    if (str_contains($plain, 'direct')) return 'propietario';
    return preg_match('/otr[oa] (inmobiliari|agencia)/', $plain) === 1 ? 'otra' : '';
  }

  /** @param array<string,mixed>|null $review */
  private static function group(?array $review): string
  {
    return match ($review['clase'] ?? '') {
      self::EXTERNAL => 'externas',
      self::NOT_SOLD, self::VOID => 'descartadas',
      default => 'por_revisar',
    };
  }

  /** @param array<string,array<string,mixed>> $properties @param array<string,mixed>|null $review @param list<string> $problems @return array<string,mixed> */
  private function row(string $key, string $code, int $task, string $employee, int $date, array $properties, ?array $review, string $group, array $problems, string $subject = ''): array
  {
    $property = $properties[$code] ?? [];
    $type = trim((string) ($property['tipo_inmueble'] ?? ''));
    $zone = trim(strip_tags((string) ($property['barrio'] ?? '')));
    return ['clave' => $key, 'codigo' => $code, 'titulo' => $type !== '' ? $type . ($zone !== '' ? ' en ' . $zone : '') : ($subject !== '' ? $subject : 'Sin inmueble'), 'asunto' => $subject, 'estado_inmueble' => trim((string) ($property['estado'] ?? '')),
      'id_tarea' => $task, 'id_empleado' => trim($employee), 'fecha' => $date, 'grupo' => $group, 'problemas' => $problems, 'revision' => $review];
  }

  // ---------------------------------------------------------- Respuestas

  /**
   * @param array<string,mixed> $input decision (propia, externa, no_vendido, pendiente, anular) y sus datos
   * @param string $file Dirección del archivo que se adjuntó como soporte; '' si no se adjuntó.
   * @return array{message:string}
   */
  public function resolve(string $key, array $input, string $employee, bool $team, int $now, string $file = ''): array
  {
    $case = array_column($this->cases($now), null, 'clave')[$key] ?? null;
    if ($case === null) throw new \InvalidArgumentException('Este caso ya no está en la lista. Actualiza la página.');
    if (!$team && (trim($employee) === '' || $case['id_empleado'] !== trim($employee))) throw new CommercialSignAccessDenied('Solo puedes revisar tus ventas.');
    $text = static fn(string $name, int $max): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_scalar($input[$name] ?? null) ? (string) $input[$name] : ''))), 0, $max, 'UTF-8');
    $note = $text('nota', self::MAX_NOTE);
    $proof = $file !== '' ? $file : $text('soporte', 200);
    $registered = $case['id_venta'] > 0;
    $data = ['nota' => $note, 'soporte' => $proof, 'vendedor' => '', 'inmobiliaria' => ''];
    $decision = $text('decision', 20);
    // Una venta ya registrada solo necesita su soporte.
    if ($decision === 'soporte' && $registered) $decision = self::OWN;
    if ($registered && in_array($decision, [self::EXTERNAL, self::NOT_SOLD], true)) throw new \InvalidArgumentException('Esta venta está registrada como nuestra: anúlala primero, con su motivo.');

    if ($decision === 'anular') {
      if (!$registered) throw new \InvalidArgumentException('No hay una venta registrada para anular.');
      if (mb_strlen($note, 'UTF-8') < 10) throw new \InvalidArgumentException('Escribe por qué se anula la venta.');
      if ((string) ($input['confirmar'] ?? '') !== '1') throw new \InvalidArgumentException('Confirma que la venta deja de contar en las metas.');
      $this->void($case, $data, $employee, $now);
      return ['message' => 'Venta anulada: ya no cuenta en las metas. Revisa si hay que activar la tarea o publicar otra vez el inmueble.'];
    }
    if ($decision === self::OWN) {
      if (mb_strlen($proof, 'UTF-8') < 5) throw new \InvalidArgumentException('Adjunta la promesa o la escritura, o escribe su número y su notaría.');
      if ($registered) {
        $this->save($case, self::OWN, $data, $employee, $now);
        return ['message' => 'Soporte guardado.'];
      }
      if ((string) ($input['confirmar'] ?? '') !== '1') throw new \InvalidArgumentException('Confirma que la venta la hicimos nosotros.');
      $seller = $this->register($case, $text('codigo', 20), $text('valor', 30), $text('fecha', 10), $data, $employee, $now);
      return ['message' => 'Venta registrada y acreditada a ' . $seller . '. Desde ahora cuenta en las metas.'];
    }
    if ($decision === self::EXTERNAL) {
      $data['vendedor'] = $text('vendedor', 15);
      if (!isset(self::SELLERS[$data['vendedor']])) throw new \InvalidArgumentException('Elige quién la vendió.');
      if ($data['vendedor'] === 'otra') $data['inmobiliaria'] = CompetitorAgencies::resolve($this->db, $input['inmobiliaria'] ?? '', $employee);
      $this->save($case, self::EXTERNAL, $data, $employee, $now);
      return ['message' => 'Quedó como vendida por otros. No cuenta en las metas ni como un cliente que compró con nosotros.'];
    }
    if ($decision === self::NOT_SOLD || $decision === self::PENDING) {
      if (mb_strlen($note, 'UTF-8') < 10) throw new \InvalidArgumentException($decision === self::PENDING ? 'Escribe qué falta por averiguar.' : 'Escribe qué pasó en realidad.');
      $this->save($case, $decision, $data, $employee, $now);
      return ['message' => $decision === self::PENDING ? 'Guardado. Sigue por revisar.' : 'Guardado. Corrige el estado de la tarea o del inmueble para que diga lo mismo.'];
    }
    throw new \InvalidArgumentException('Elige qué pasó con esta venta.');
  }

  /** El soporte que se dio al marcar el inmueble vendido desde la tarea; sin él, la venta queda por revisar. */
  public function fromTask(int $sale, string $code, int $task, string $proof, string $employee, int $now): void
  {
    $this->save(['clave' => 'v' . $sale, 'id_venta' => $sale, 'codigo' => $code, 'id_tarea' => $task], $proof !== '' ? self::OWN : self::PENDING, ['soporte' => $proof, 'nota' => '', 'vendedor' => '', 'inmobiliaria' => ''], $employee, $now);
  }

  /**
   * Una venta nuestra que nadie registró: la fila que cuentan las metas, acreditada al responsable de la tarea o, sin tarea, al
   * consultor/a del inmueble. No toca la tarea ni el estado del inmueble.
   * @param array<string,mixed> $case @param array<string,string> $data
   */
  private function register(array $case, string $code, string $value, string $date, array $data, string $employee, int $now): string
  {
    $code = $code !== '' ? $code : $case['codigo'];
    $property = ctype_digit($code) ? ($this->properties([$code])[$code] ?? null) : null;
    if ($property === null) throw new \InvalidArgumentException('Escribe el código del inmueble que se vendió.');
    if ((int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('jet_cct_inmuebles_vendidos') . '` WHERE TRIM(CAST(`id_inmueble` AS CHAR)) = ?', [$code]) > 0) throw new \InvalidArgumentException('El inmueble #' . $code . ' ya tiene una venta registrada.');
    $amount = CommercialPropertySaleService::amount($value);
    if ($amount <= 0) throw new \InvalidArgumentException('Escribe el valor exacto de la venta.');
    $zone = new \DateTimeZone(\SCM\Support\ColombiaBusinessCalendar::TIMEZONE);
    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
    if ($day === false || $day->format('Y-m-d') !== $date) throw new \InvalidArgumentException('Elige la fecha de la venta.');
    $sold = $day->setTime(12, 0)->getTimestamp();
    if ($day->getTimestamp() > $now || $sold < $now - self::MAX_AGE * 86400) throw new \InvalidArgumentException('La fecha de la venta debe ser de hoy o de los últimos dos años.');
    $sellerId = $case['id_tarea'] > 0 ? $case['id_empleado'] : trim((string) $property['id_funcionario']);
    $seller = $sellerId !== '' ? $this->db->getRow('SELECT `id_empleado`, `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [$sellerId]) : null;
    if ($seller === null) throw new \InvalidArgumentException('No hay un consultor/a a quien acreditarle la venta: asígnalo primero en la tarea o en el inmueble.');
    $client = $case['id_tarea'] > 0 ? trim((string) $this->db->getVar('SELECT `solicitante` FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ?', [$case['id_tarea']])) : '';
    $stamp = date('Y-m-d H:i:s', $now);
    $this->ensureTable();
    $this->transaction(function () use ($case, $code, $property, $amount, $sold, $seller, $client, $stamp, $data, $employee, $now): void {
      $this->db->insert($this->db->table('jet_cct_inmuebles_vendidos'), ['cct_status' => 'publish', 'cct_author_id' => $employee, 'cct_created' => $stamp, 'cct_modified' => $stamp, 'fecha' => $sold, 'id_inmueble' => $code, 'id__ticket' => $case['id_tarea'] > 0 ? (string) $case['id_tarea'] : '',
        'cliente' => $client, 'id_empleado' => (string) $seller['id_empleado'], 'empleado' => trim((string) $seller['nombre']), 'tipo_inmueble' => (string) $property['tipo_inmueble'], 'destinacion' => (string) $property['destinacion'], 'valor' => (string) $amount]);
      $sale = (int) $this->db->lastInsertId();
      $this->history($code, 'Venta registrada en Ventas por revisar: ' . date('d/m/Y', $sold) . ', $ ' . number_format($amount, 0, ',', '.') . '. Acreditada a ' . trim((string) $seller['nombre']) . '.', $employee, $now);
      $this->save(['clave' => 'v' . $sale, 'id_venta' => $sale, 'codigo' => $code, 'id_tarea' => $case['id_tarea']], self::OWN, $data, $employee, $now, $case['clave']);
    });
    return trim((string) $seller['nombre']);
  }

  /** Deja de contar en las metas. La fila completa queda guardada en la revisión. @param array<string,mixed> $case @param array<string,string> $data */
  private function void(array $case, array $data, string $employee, int $now): void
  {
    $this->ensureTable();
    $table = $this->db->table('jet_cct_inmuebles_vendidos');
    $this->transaction(function () use ($case, $data, $employee, $now, $table): void {
      $sale = $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ?", [$case['id_venta']]);
      if ($sale === null) throw new \InvalidArgumentException('La venta ya no está registrada.');
      $this->save($case, self::VOID, $data + ['copia' => (string) json_encode($sale, JSON_UNESCAPED_UNICODE)], $employee, $now);
      // La tarea o el inmueble siguen diciendo Vendido: esa pregunta ya quedó respondida con la anulación.
      foreach (array_filter([$case['id_tarea'] > 0 ? 't' . $case['id_tarea'] : '', $case['codigo'] !== '' ? 'i' . $case['codigo'] : '']) as $key) $this->save(['clave' => $key, 'id_venta' => 0, 'codigo' => $case['codigo'], 'id_tarea' => $case['id_tarea']], self::VOID, $data, $employee, $now);
      $this->db->delete($table, ['_ID' => $case['id_venta']]);
      $this->history($case['codigo'], 'Se anuló la venta registrada el ' . date('d/m/Y', (int) $sale['fecha']) . '. Motivo: ' . $data['nota'], $employee, $now);
    });
  }

  /**
   * @param array<string,mixed> $case @param array<string,string> $data
   * @param string $from Caso del que salió, si se registró desde otro.
   */
  private function save(array $case, string $class, array $data, string $employee, int $now, string $from = ''): void
  {
    $this->ensureTable();
    $row = $this->db->getRow("SELECT * FROM `{$this->table}` WHERE `clave` = ?", [$case['clave']]);
    $past = json_decode((string) ($row['historial'] ?? ''), true);
    $past = is_array($past) ? $past : [];
    $past[] = array_filter(['fecha' => $now, 'por' => $employee, 'clase' => $class, 'nota' => $data['nota'], 'soporte' => $data['soporte'], 'desde' => $from], static fn($value): bool => $value !== '');
    // Lo que no se vuelve a decir se conserva: un soporte ya guardado no se pierde por una nota.
    if ($row !== null && $data['soporte'] === '') $data['soporte'] = (string) $row['soporte'];
    $values = $data + ['clase' => $class, 'codigo' => $case['codigo'], 'id_tarea' => $case['id_tarea'], 'id_venta' => $case['id_venta'], 'autor' => $employee, 'fecha' => $now, 'historial' => (string) json_encode(array_slice($past, -40), JSON_UNESCAPED_UNICODE)];
    if ($row !== null) $this->db->update($this->table, $values, ['id' => (int) $row['id']]);
    else $this->db->insert($this->table, $values + ['clave' => $case['clave']]);
  }

  private function transaction(\Closure $work): void
  {
    $pdo = $this->db->pdo();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
      $work();
      if ($own) $pdo->commit();
    } catch (\Throwable $error) {
      if ($own && $pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
  }

  private function history(string $code, string $text, string $employee, int $now): void
  {
    if ($code === '') return;
    $date = date('Y-m-d H:i:s', $now);
    $name = trim((string) $this->db->getVar('SELECT `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [$employee]));
    $this->db->insert($this->db->table('jet_cct_historial_del_inmueble'), ['cct_status' => 'publish', 'cct_author_id' => $employee, 'cct_created' => $date, 'cct_modified' => $date, 'fecha' => $now, 'funcionario' => $name, 'id_empleado' => $employee, 'id_inmueble' => $code, 'tipo_reporte' => 'Cambio de estado', 'observacion' => $text]);
  }

  // ------------------------------------------------------------- Lectura

  /** @return array<string,array<string,mixed>> */
  private function reviews(): array
  {
    $this->ensureTable();
    return array_column($this->db->getResults("SELECT `clave`, `clase`, `vendedor`, `inmobiliaria`, `soporte`, `nota`, `autor`, `fecha` FROM `{$this->table}`"), null, 'clave');
  }

  /** @param array<string|int> $codes @return array<string,array<string,mixed>> */
  private function properties(array $codes): array
  {
    $codes = array_values(array_unique(array_filter(array_map('strval', $codes), static fn(string $code): bool => ctype_digit($code))));
    $out = [];
    foreach (array_chunk($codes, 300) as $chunk) {
      foreach ($this->db->getResults('SELECT TRIM(CAST(`codigo` AS CHAR)) AS codigo, `estado`, `tipo_inmueble`, `barrio`, `destinacion`, TRIM(CAST(`id_funcionario` AS CHAR)) AS id_funcionario FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE TRIM(CAST(`codigo` AS CHAR)) IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY `_ID`', $chunk) as $row) $out[(string) $row['codigo']] = $row;
    }
    return $out;
  }

  /** @param list<int> $ids @return array<int,string> */
  private function taskStates(array $ids): array
  {
    $ids = array_values(array_unique(array_filter($ids)));
    $out = [];
    foreach (array_chunk($ids, 300) as $chunk) {
      foreach ($this->db->getResults('SELECT `_ID`, `estado_comercial` FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $row) $out[(int) $row['_ID']] = trim((string) $row['estado_comercial']);
    }
    return $out;
  }

  /** @param array<string,mixed> $task */
  private static function taskCode(array $task): string
  {
    $code = trim((string) ($task['id_inmueble'] ?? ''), " \t\n\r\0\x0B\"[]");
    return ctype_digit($code) && (int) $code > 0 ? $code : '';
  }

  /** Cuándo se cerró; las de antes no guardaban esa fecha y se usa su última actividad. @param array<string,mixed> $task */
  private static function closedAt(array $task): int
  {
    return (int) ($task['fecha_cierre'] ?? 0) ?: (int) ($task['fecha_actualizacion'] ?? 0);
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id {$key}, clave VARCHAR(30) NOT NULL, clase VARCHAR(15) NOT NULL, codigo VARCHAR(20) NOT NULL DEFAULT '', id_tarea BIGINT NOT NULL DEFAULT 0, id_venta BIGINT NOT NULL DEFAULT 0,"
      . " vendedor VARCHAR(15) NOT NULL DEFAULT '', inmobiliaria VARCHAR(180) NOT NULL DEFAULT '', soporte VARCHAR(500) NOT NULL DEFAULT '', nota VARCHAR(600) NOT NULL DEFAULT '', copia TEXT NULL, historial TEXT NULL, autor VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL,"
      . ' UNIQUE ' . ($mysql ? 'KEY scm_sale_reviews_case ' : '') . '(clave)' . ($mysql ? ', KEY scm_sale_reviews_sale (id_venta), KEY scm_sale_reviews_task (id_tarea)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
  }
}
