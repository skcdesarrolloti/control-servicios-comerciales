<?php

declare(strict_types=1);

namespace SCM\Commercial\MarketSamples;

use SCM\Commercial\ModuleActivation;
use SCM\Commercial\PriceReview\PricePerMeter;
use SCM\Commercial\PriceReview\PriceReviewRepository;
use SCM\Commercial\Tools\MarketStatsService;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Muestras externas del valor por m² (2.4D): avisos de Metrocuadrado y de otras inmobiliarias, o agregados a mano, para que
 * gerencia tenga más con qué comparar en Precios atípicos y en la Calculadora de mercado. Se ven aparte: no entran al
 * promedio, ni al ±15 %, ni a lo que se publica. Se buscan solo cuando alguien lo pide, nunca al publicar.
 *
 * Tablas propias: scm_market_samples (una fila por aviso y modalidad) y scm_market_searches (cuándo se leyó cada fuente).
 */
final class MarketSamples
{
  /** Una fuente leída hace menos de esto no se vuelve a pedir. */
  private const FRESH_SECONDS = 7 * 86400;
  /** Un aviso que no se ha vuelto a ver en este tiempo ya no se usa. */
  private const MAX_AGE = 60 * 86400;
  public const READ = 'lectura';
  public const MANUAL = 'manual';

  /** @var callable(array<string,string>):array<string,array{status:int,body:string}> */
  private $fetch;
  private bool $ready = false;

  public function __construct(private Database $db, ?callable $fetch = null)
  {
    $this->fetch = $fetch ?? [MarketSampleHttp::class, 'fetch'];
  }

  /** Si esa persona ya ve las reglas y las muestras (Configuración › Seguimiento y calidad › Activación). */
  public static function enabledFor(Settings $settings, string $employee): bool
  {
    return trim($employee) !== '' && ModuleActivation::includes($employee, ModuleActivation::scope($settings, ModuleActivation::MARKET));
  }

  /**
   * Con qué se comparan las muestras de una revisión.
   * @return array{tipo:string,modo:string,barrio:string,area:float,codigo:string,amoblado:?bool,m2:float}
   */
  public function reviewContext(int $id, string $mode): array
  {
    $review = (new PriceReviewRepository($this->db))->find($id);
    $check = $review !== null ? json_decode((string) $review['datos'], true) : null;
    foreach (is_array($check) ? ($check['modes'] ?? []) : [] as $candidate) {
      if (($candidate['modo'] ?? '') !== $mode) continue;
      return ['tipo' => (string) $check['tipo'], 'modo' => $mode, 'barrio' => (string) $check['barrio'], 'area' => (float) $check['area'], 'codigo' => (string) $review['codigo'], 'amoblado' => (bool) ($check['amoblado'] ?? false), 'm2' => (float) $candidate['m2']];
    }
    throw new \InvalidArgumentException('No se encontró esa revisión.');
  }

  /** @return array{tipo:string,modo:string,barrio:string,area:float,codigo:string,amoblado:?bool,m2:float} Desde la calculadora: sin inmueble con qué comparar el área. */
  public static function openContext(string $type, string $mode, string $barrio): array
  {
    if (trim($type) === '' || trim($barrio) === '' || !isset(PricePerMeter::MODES[$mode])) throw new \InvalidArgumentException('Elige el barrio, el tipo de inmueble y la categoría (venta o arriendo).');
    return ['tipo' => trim($type), 'modo' => $mode, 'barrio' => trim($barrio), 'area' => 0.0, 'codigo' => '', 'amoblado' => null, 'm2' => 0.0];
  }

  /**
   * Lee las fuentes que falten o estén viejas y guarda sus avisos.
   * @param array<string,mixed> $context
   * @return string Qué pasó, para la persona.
   */
  public function search(array $context, int $now): string
  {
    $pages = MarketSampleSources::pages($context['tipo'], $context['modo'], $context['barrio']);
    if ($pages === []) throw new \InvalidArgumentException('Para «' . $context['tipo'] . '» en «' . $context['barrio'] . '» no hay fuentes que se puedan leer. Agrega las muestras a mano.');
    $this->install();
    $states = $this->sources($context, $now);
    $urls = [];
    foreach ($pages as $source => $list) {
      if ($states[$source]['al_dia'] ?? false) continue;
      foreach ($list as $index => $url) $urls[$source . '#' . $index] = $url;
    }
    if ($urls === []) return 'Las fuentes ya se leyeron en los últimos 7 días: estas son las muestras que hay.';
    $answers = ($this->fetch)($urls);
    $new = 0;
    $failed = [];
    foreach (array_keys($pages) as $source) {
      if ($states[$source]['al_dia'] ?? false) continue;
      $rows = [];
      $error = '';
      foreach (array_keys($pages[$source]) as $index) {
        $answer = $answers[$source . '#' . $index] ?? ['status' => 0, 'body' => ''];
        // 404: el sitio no tiene ese barrio, o ya no hay más páginas.
        if ($answer['status'] === 404) continue;
        if ($answer['status'] !== 200) {
          $error = $answer['status'] === 0 ? 'No respondió' : 'No permitió leer (' . $answer['status'] . ')';
          continue;
        }
        try {
          foreach (MarketSampleSources::parse($source, $answer['body']) as $row) $rows[$row['enlace'] . '|' . $row['modo']] = $row;
        } catch (\Throwable $exception) {
          $error = 'Cambió su formato';
          error_log('[muestras-m2] ' . $source . ': ' . $exception->getMessage());
        }
      }
      foreach ($rows as $row) $new += $this->store($row, $now) ? 1 : 0;
      if ($error !== '') $failed[] = MarketSampleSources::READ[$source];
      $this->log($source, $context, $error, count($rows), $now);
    }
    return ($new === 0 ? 'No hay avisos nuevos.' : ($new === 1 ? '1 aviso nuevo.' : $new . ' avisos nuevos.')) . ($failed !== [] ? ' No se pudo leer: ' . implode(', ', $failed) . '.' : '');
  }

  /**
   * Muestras del barrio, con las que pasan el filtro y por qué las demás no.
   * @param array<string,mixed> $context
   * @return array{contexto:array<string,mixed>,pasan:list<array<string,mixed>>,no_pasan:list<array<string,mixed>>,stats:array<string,float|int>,fuentes:array<string,array<string,mixed>>,enlaces:list<array{nombre:string,url:string,nota:string}>}
   */
  public function panel(array $context, int $now): array
  {
    $this->install();
    $type = MarketSampleSources::type($context['tipo']);
    $rows = $type === '' ? [] : $this->db->getResults('SELECT * FROM `' . $this->table() . "` WHERE tipo = ? AND modo = ? AND barrio_clave = ? AND estado = 'vigente' AND visto >= ? ORDER BY administracion IS NULL, area, id", [$type, $context['modo'], SampleRules::barrioKey($context['barrio']), $now - self::MAX_AGE]);
    $own = $rows === [] ? [] : $this->ownProperties($context['tipo'], $context['modo'], $context['barrio']);
    $pass = $rest = $kept = [];
    foreach ($rows as $row) {
      $row = ['precio' => (float) $row['precio'], 'area' => (float) $row['area'], 'administracion' => $row['administracion'] === null ? null : (float) $row['administracion'], 'fuente_nombre' => self::sourceName((string) $row['fuente'])] + $row;
      $row['m2'] = $row['precio'] / $row['area'];
      $reasons = SampleRules::reasons((string) $row['barrio'], $row['area'], (string) $context['barrio'], (float) $context['area']);
      if ($context['amoblado'] === true && $row['amoblado'] !== 'Si') $reasons[] = $row['amoblado'] === 'No' ? 'Sin amoblar' : 'No dice si es amoblado';
      if ($context['amoblado'] === false && $row['amoblado'] === 'Si') $reasons[] = 'Amoblado';
      foreach ($own as $property) {
        if (!self::same($row, $property)) continue;
        $reasons[] = $property['codigo'] === $context['codigo'] ? 'Es este mismo inmueble' : 'Es nuestro inmueble #' . $property['codigo'];
        break;
      }
      foreach ($kept as $other) {
        if (!self::same($row, $other)) continue;
        $reasons[] = 'Repetida: mismo barrio, área y precio que ' . $other['fuente_nombre'];
        break;
      }
      $kept[] = $row;
      if ($reasons === []) $pass[] = $row;
      else $rest[] = ['motivos' => $reasons] + $row;
    }
    return ['contexto' => $context, 'pasan' => $pass, 'no_pasan' => $rest, 'stats' => PricePerMeter::stats(array_column($pass, 'm2')), 'fuentes' => $this->sources($context, $now), 'enlaces' => MarketSampleSources::links($context['tipo'], $context['modo'], $context['barrio'])];
  }

  /**
   * Muestra que una persona vio y escribe a mano, con su enlace.
   * @param array<string,mixed> $context @param array<string,mixed> $input @param array<string,mixed> $actor Fila de funcionarios.
   */
  public function add(array $context, array $input, array $actor, int $now): string
  {
    $value = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';
    $type = MarketSampleSources::type($context['tipo']);
    if ($type === '') throw new \InvalidArgumentException('Este tipo de inmueble todavía no guarda muestras externas.');
    $link = $value('enlace');
    $host = strtolower((string) parse_url($link, PHP_URL_HOST));
    if (parse_url($link, PHP_URL_SCHEME) !== 'https' || !str_contains($host, '.') || filter_var($link, FILTER_VALIDATE_URL) === false || strlen($link) > 500) throw new \InvalidArgumentException('Pega el enlace completo del aviso (https://…).');
    foreach (MarketSampleSources::LINK_ONLY as $domain => $name) {
      if ($host === $domain || str_ends_with($host, '.' . $domain)) throw new \InvalidArgumentException('Los datos de ' . $name . ' no se guardan en el panel. Busca el mismo inmueble en la página de su inmobiliaria.');
    }
    $price = PricePerMeter::money($value('precio'));
    $area = PricePerMeter::area($value('area'));
    if ($price <= 0) throw new \InvalidArgumentException('Escribe el precio del aviso.');
    if ($area <= 0) throw new \InvalidArgumentException('Escribe el área del aviso.');
    if ($price >= 1e13 || $area >= 1e8) throw new \InvalidArgumentException('Revisa el precio y el área: son demasiado grandes.');
    $barrio = $value('barrio');
    if (SampleRules::barrioKey($barrio) === '') throw new \InvalidArgumentException('Escribe el barrio que dice el aviso.');
    $fee = $value('administracion');
    $furnished = $value('amoblado');
    $this->install();
    $created = $this->store(['fuente' => (string) preg_replace('/^www\./', '', $host), 'enlace' => $link, 'titulo' => '', 'tipo' => $type, 'modo' => $context['modo'], 'barrio' => mb_substr($barrio, 0, 160), 'precio' => $price, 'area' => $area,
      'administracion' => $fee === '' ? null : PricePerMeter::money($fee), 'habitaciones' => mb_substr($value('habitaciones'), 0, 10), 'banos' => '', 'parqueaderos' => '', 'amoblado' => in_array($furnished, ['Si', 'No'], true) ? $furnished : ''], $now, $actor);
    if (!$created) throw new \InvalidArgumentException('Ese aviso ya está guardado.');
    return SampleRules::barrioKey($barrio) === SampleRules::barrioKey((string) $context['barrio']) ? 'Muestra agregada.' : 'Muestra agregada en ' . $barrio . ': no sale en esta lista porque es de otro barrio.';
  }

  /** Quita una muestra que no sirve; queda guardado quién y por qué, y no vuelve al leer la fuente. @param array<string,mixed> $actor */
  public function remove(int $id, string $reason, array $actor, int $now): string
  {
    $reason = mb_substr(trim(strip_tags($reason)), 0, 300);
    if (mb_strlen($reason) < 3) throw new \InvalidArgumentException('Escribe por qué se quita.');
    $this->install();
    if ($this->db->getVar('SELECT 1 FROM `' . $this->table() . "` WHERE id = ? AND estado = 'vigente'", [$id]) === null) throw new \InvalidArgumentException('Esa muestra ya no está.');
    $this->db->update($this->table(), ['estado' => 'quitada', 'nota' => $reason, 'quitada_por' => self::employee($actor), 'quitada' => $now], ['id' => $id]);
    return 'Muestra quitada.';
  }

  /** @return array<string,array{nombre:string,fecha:int,error:string,leidos:int,al_dia:bool}> */
  private function sources(array $context, int $now): array
  {
    $out = [];
    foreach (array_keys(MarketSampleSources::pages($context['tipo'], $context['modo'], $context['barrio'])) as $source) {
      $row = $this->db->getRow('SELECT * FROM `' . $this->searches() . '` WHERE clave = ?', [self::searchKey($source, $context)]);
      $date = (int) ($row['fecha'] ?? 0);
      $error = (string) ($row['error'] ?? '');
      $out[$source] = ['nombre' => MarketSampleSources::READ[$source], 'fecha' => $date, 'error' => $error, 'leidos' => (int) ($row['leidos'] ?? 0), 'al_dia' => $error === '' && $date > $now - self::FRESH_SECONDS];
    }
    return $out;
  }

  /** Inverfin se lee completa y Asesorar trae todos los tipos: no se repite la lectura por cada tipo o barrio. */
  private static function searchKey(string $source, array $context): string
  {
    $scope = match ($source) {
      'inverfin' => [$context['modo']],
      'asesorar' => [SampleRules::barrioKey($context['barrio'])],
      default => [MarketSampleSources::type($context['tipo']), $context['modo'], SampleRules::barrioKey($context['barrio'])],
    };
    return sha1($source . '|' . implode('|', $scope));
  }

  private function log(string $source, array $context, string $error, int $read, int $now): void
  {
    $key = self::searchKey($source, $context);
    $data = ['fecha' => $now, 'error' => $error, 'leidos' => $read];
    if ($this->db->getVar('SELECT 1 FROM `' . $this->searches() . '` WHERE clave = ?', [$key]) !== null) {
      $this->db->update($this->searches(), $data, ['clave' => $key]);
      return;
    }
    try {
      $this->db->insert($this->searches(), $data + ['clave' => $key, 'fuente' => $source]);
    } catch (\PDOException) {
      // Otra persona buscó lo mismo a la vez.
      $this->db->update($this->searches(), $data, ['clave' => $key]);
    }
  }

  /** Guarda o actualiza un aviso. @param array<string,mixed> $row @param array<string,mixed> $actor @return bool Si es nuevo. */
  private function store(array $row, int $now, array $actor = []): bool
  {
    $key = sha1($row['enlace'] . '|' . $row['modo']);
    $data = ['precio' => $row['precio'], 'administracion' => $row['administracion'], 'area' => $row['area'], 'barrio' => $row['barrio'], 'barrio_clave' => SampleRules::barrioKey($row['barrio']), 'tipo' => $row['tipo'], 'titulo' => $row['titulo'],
      'habitaciones' => mb_substr((string) $row['habitaciones'], 0, 10), 'banos' => mb_substr((string) $row['banos'], 0, 10), 'parqueaderos' => mb_substr((string) $row['parqueaderos'], 0, 10), 'amoblado' => $row['amoblado'], 'visto' => $now];
    $id = $this->db->getVar('SELECT id FROM `' . $this->table() . '` WHERE huella = ?', [$key]);
    if ($id === null) {
      try {
        $this->db->insert($this->table(), $data + ['huella' => $key, 'fuente' => $row['fuente'], 'enlace' => $row['enlace'], 'modo' => $row['modo'], 'origen' => $actor === [] ? self::READ : self::MANUAL, 'autor' => self::employee($actor), 'creado' => $now]);
        return true;
      } catch (\PDOException $exception) {
        $id = $this->db->getVar('SELECT id FROM `' . $this->table() . '` WHERE huella = ?', [$key]);
        if ($id === null) throw $exception;
      }
    }
    if ($actor === []) $this->db->update($this->table(), $data, ['id' => (int) $id]);
    return false;
  }

  /**
   * Inmuebles propios de ese tipo y barrio, en cualquier estado: un portal puede seguir mostrando uno que ya no es público.
   * @return list<array{codigo:string,barrio:string,precio:float,administracion:?float,areas:list<float>}>
   */
  private function ownProperties(string $type, string $mode, string $barrio): array
  {
    $out = [];
    $key = SampleRules::barrioKey($barrio);
    foreach ($this->db->getResults('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . "` WHERE cct_status = 'publish' AND TRIM(tipo_inmueble) = ? AND TRIM(barrio) = ?", [trim($type), trim($barrio)]) as $row) {
      $price = MarketStatsService::number($row[PricePerMeter::MODES[$mode]] ?? '');
      if ($price <= 0 || SampleRules::barrioKey((string) $row['barrio']) !== $key) continue;
      $fee = trim((string) ($row['precio_admin'] ?? ''));
      $out[] = ['codigo' => trim((string) $row['codigo']), 'barrio' => (string) $row['barrio'], 'precio' => $price, 'administracion' => $mode === 'Arriendo' && $fee !== '' ? MarketStatsService::number($fee) : null,
        'areas' => array_values(array_filter(array_map(static fn(string $field): float => MarketStatsService::number($row[$field] ?? ''), ['area_privada', 'area_construida', 'area_terreno'])))];
    }
    return $out;
  }

  /** Mismo aviso en otro sitio: igual área (±1 m²) y el mismo precio, solo o con la administración incluida. */
  private static function same(array $a, array $b): bool
  {
    $area = false;
    foreach ($b['areas'] ?? [$b['area']] as $other) $area = $area || abs($a['area'] - $other) <= 1.0;
    if (!$area) return false;
    $prices = static fn(array $row): array => array_values(array_unique([$row['precio'], $row['precio'] + (float) $row['administracion']]));
    foreach ($prices($a) as $first) foreach ($prices($b) as $second) if (abs($first - $second) <= $second * 0.005) return true;
    return false;
  }

  private static function sourceName(string $source): string
  {
    return MarketSampleSources::READ[$source] ?? $source;
  }

  /** @param array<string,mixed> $actor */
  private static function employee(array $actor): string
  {
    return trim((string) ($actor['id_empleado'] ?? ''));
  }

  private function table(): string
  {
    return $this->db->table('scm_market_samples');
  }

  private function searches(): string
  {
    return $this->db->table('scm_market_searches');
  }

  private function install(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $id = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $end = $mysql ? ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ')';
    $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $this->table() . "` (id {$id}, huella CHAR(40) NOT NULL UNIQUE, fuente VARCHAR(120) NOT NULL, enlace VARCHAR(500) NOT NULL, titulo VARCHAR(200) NOT NULL DEFAULT '',"
      . " tipo VARCHAR(40) NOT NULL, modo VARCHAR(10) NOT NULL, barrio VARCHAR(160) NOT NULL, barrio_clave VARCHAR(160) NOT NULL, precio DECIMAL(16,2) NOT NULL, administracion DECIMAL(16,2) NULL, area DECIMAL(12,2) NOT NULL,"
      . " habitaciones VARCHAR(10) NOT NULL DEFAULT '', banos VARCHAR(10) NOT NULL DEFAULT '', parqueaderos VARCHAR(10) NOT NULL DEFAULT '', amoblado VARCHAR(2) NOT NULL DEFAULT '', origen VARCHAR(10) NOT NULL DEFAULT 'lectura',"
      . " autor VARCHAR(40) NOT NULL DEFAULT '', creado BIGINT NOT NULL, visto BIGINT NOT NULL, estado VARCHAR(10) NOT NULL DEFAULT 'vigente', nota VARCHAR(300) NOT NULL DEFAULT '', quitada_por VARCHAR(40) NOT NULL DEFAULT '', quitada BIGINT NOT NULL DEFAULT 0"
      . ($mysql ? ', KEY scm_market_zone (barrio_clave, tipo, modo)' : '') . $end);
    $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $this->searches() . "` (id {$id}, clave CHAR(40) NOT NULL UNIQUE, fuente VARCHAR(40) NOT NULL, fecha BIGINT NOT NULL, error VARCHAR(120) NOT NULL DEFAULT '', leidos INT NOT NULL DEFAULT 0" . $end);
    $this->ready = true;
  }
}
