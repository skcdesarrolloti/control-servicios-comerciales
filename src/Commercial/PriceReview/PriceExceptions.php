<?php

declare(strict_types=1);

namespace SCM\Commercial\PriceReview;

use SCM\Commercial\ModuleActivation;
use SCM\Commercial\Tools\MarketStatsService;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Excepción a la revisión del valor por m² (CommercialPriceReview): si el precio es real aunque se salga del rango, quien lo publica
 * explica por qué, con su soporte, y otra persona lo aprueba hasta una fecha. Un comentario solo no lo desbloquea.
 *
 * wp_scm_price_exceptions solo agrega filas: cada solicitud y cada decisión. Lo aprobado vale para los mismos datos (`marca`): si
 * cambian el precio, el área, el tipo, el barrio, el amoblado o la propiedad horizontal, hay que pedirlo otra vez.
 */
final class PriceExceptions
{
  public const REQUEST = 'solicitud';
  public const APPROVED = 'autorizada';
  public const RETURNED = 'devuelta';
  /** categoría => [nombre, para qué lado sirve ('mas' = vale más, 'menos' = vale menos, '' = los dos), ejemplo] */
  public const CATEGORIES = [
    'atributo' => ['Tiene algo que lo hace valer más', 'mas', 'Por ejemplo: vista al mar, remodelado, terraza propia.'],
    'limitacion' => ['Tiene algo que lo hace valer menos', 'menos', 'Por ejemplo: necesita reparaciones, no tiene ascensor, hay ruido.'],
    'condicion' => ['Es por una condición del negocio', '', 'Por ejemplo: el precio incluye la administración o el propietario necesita vender ya.'],
  ];
  public const MIN_TEXT = 20;
  public const MAX_TEXT = 1000;
  public const DEFAULT_DAYS = 90;
  public const MAX_DAYS = 365;
  /** Formatos del soporte. */
  public const PROOF = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

  private bool $ready = false;

  public function __construct(private Database $db) {}

  public static function enabled(Settings $settings, string $employee): bool
  {
    return ModuleActivation::includes($employee, ModuleActivation::scope($settings, ModuleActivation::PRICE_EXCEPTIONS));
  }

  /** Marca de los datos que definen la comparación. @param array<string,mixed> $property */
  public static function mark(array $property): string
  {
    $text = static fn(string $key): string => mb_strtolower(trim((string) ($property[$key] ?? '')), 'UTF-8');
    return substr(hash('sha256', PricePerMeter::fingerprint(PricePerMeter::prices($property), MarketStatsService::area($property)) . '|' . $text('tipo_inmueble') . '|' . $text('barrio')
      . '|' . (MarketStatsService::isYes($property['amoblado'] ?? '') ? 1 : 0) . '|' . (MarketStatsService::isRph($property['pertenece_copropiedad'] ?? '') ? 1 : 0)), 0, 32);
  }

  /** Precios de la revisión que hay que explicar. @param array<string,mixed> $check @return list<array{modo:string,clave:string,variacion:float,sentido:string}> */
  public static function modes(array $check): array
  {
    $out = [];
    foreach ($check['modes'] ?? [] as $mode) {
      if (empty($mode['atypical'])) continue;
      $variation = (float) $mode['variation'];
      $out[] = ['modo' => (string) $mode['modo'], 'clave' => mb_strtolower((string) $mode['modo'], 'UTF-8'), 'variacion' => $variation, 'sentido' => $variation > 0 ? 'mas' : 'menos'];
    }
    return $out;
  }

  /**
   * Lo que explicó quien publica, por cada precio fuera del rango.
   * @param array<string,mixed> $check @param array<string,mixed> $input categoria_{modo} y explicacion_{modo}
   * @return list<array{modo:string,variacion:float,sentido:string,categoria:string,explicacion:string}>
   */
  public static function reasons(array $check, array $input): array
  {
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $input[$key]))) : '';
    $out = [];
    foreach (self::modes($check) as $mode) {
      $of = ' del precio de ' . $mode['clave'];
      $category = $text('categoria_' . $mode['clave']);
      if (!isset(self::CATEGORIES[$category])) throw new \InvalidArgumentException('Elige la razón' . $of . '.');
      $side = self::CATEGORIES[$category][1];
      if ($side !== '' && $side !== $mode['sentido']) throw new \InvalidArgumentException('La razón' . $of . ' no explica la diferencia: está ' . ($mode['sentido'] === 'mas' ? 'por encima' : 'por debajo') . ' del sector.');
      $why = mb_substr($text('explicacion_' . $mode['clave']), 0, self::MAX_TEXT, 'UTF-8');
      if (mb_strlen($why, 'UTF-8') < self::MIN_TEXT) throw new \InvalidArgumentException('Explica con más detalle la razón' . $of . ': qué tiene y cómo cambia el precio.');
      $out[] = ['modo' => $mode['modo'], 'variacion' => $mode['variacion'], 'sentido' => $mode['sentido'], 'categoria' => $category, 'explicacion' => $why];
    }
    if ($out === []) throw new \InvalidArgumentException('Esta revisión no tiene precios fuera del rango.');
    return $out;
  }

  /** Hasta cuándo vale (fin de ese día). */
  public static function until(string $date, int $now): int
  {
    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($date));
    if (!$day || $day->format('Y-m-d') !== trim($date)) throw new \InvalidArgumentException('Elige hasta cuándo vale la autorización.');
    $end = $day->getTimestamp() + 86399;
    if ($end <= $now) throw new \InvalidArgumentException('La autorización debe valer al menos hasta hoy.');
    if ($end > $now + (self::MAX_DAYS + 1) * 86400) throw new \InvalidArgumentException('La autorización vale máximo un año.');
    return $end;
  }

  /**
   * Agrega la solicitud. La misma no entra dos veces, aunque se pulse dos veces el botón: devuelve false.
   * @param list<array<string,mixed>> $reasons
   */
  public function request(int $review, string $code, string $mark, array $reasons, string $proof, string $employee, string $name, int $now): bool
  {
    return $this->add(['revision_id' => $review, 'codigo' => $code, 'accion' => self::REQUEST, 'marca' => $mark, 'motivos' => json_encode($reasons, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
      'soporte' => mb_substr($proof, 0, 500), 'id_empleado' => $employee, 'nombre' => mb_substr($name, 0, 160, 'UTF-8'), 'fecha' => $now, 'clave' => $review . ':' . $mark . ':' . $this->decisions($review)]);
  }

  /** Agrega la decisión sobre una solicitud. */
  public function decide(int $review, string $code, string $action, string $mark, int $until, string $comment, string $employee, string $name, int $now): void
  {
    $this->add(['revision_id' => $review, 'codigo' => $code, 'accion' => $action, 'marca' => $mark, 'motivos' => '[]', 'vigente_hasta' => $until, 'detalle' => mb_substr($comment, 0, 2000, 'UTF-8'),
      'id_empleado' => $employee, 'nombre' => mb_substr($name, 0, 160, 'UTF-8'), 'fecha' => $now, 'clave' => $review . ':decision:' . ($this->decisions($review) + 1)]);
  }

  /**
   * En qué va la excepción de una revisión: la última solicitud, si espera decisión y la última autorización.
   * @return array{solicitud:?array<string,mixed>,abierta:bool,autorizacion:?array<string,mixed>}
   */
  public function status(int $review): array
  {
    return $this->statuses([$review])[$review];
  }

  /** @param list<int> $reviews @return array<int,array{solicitud:?array<string,mixed>,abierta:bool,autorizacion:?array<string,mixed>}> */
  public function statuses(array $reviews): array
  {
    $out = array_fill_keys($reviews, ['solicitud' => null, 'abierta' => false, 'autorizacion' => null]);
    if ($reviews === []) return $out;
    $this->install();
    foreach ($this->db->getResults('SELECT * FROM `' . $this->table() . '` WHERE `revision_id` IN (' . implode(',', array_fill(0, count($reviews), '?')) . ') ORDER BY `id`', $reviews) as $row) {
      $id = (int) $row['revision_id'];
      if ($row['accion'] === self::REQUEST) {
        $reasons = json_decode((string) $row['motivos'], true);
        $out[$id]['solicitud'] = ['motivos' => is_array($reasons) ? $reasons : []] + $row;
        $out[$id]['abierta'] = true;
      } else {
        $out[$id]['abierta'] = false;
        $out[$id]['autorizacion'] = $row['accion'] === self::APPROVED ? $row : null;
      }
    }
    return $out;
  }

  private function decisions(int $review): int
  {
    $this->install();
    return (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->table() . '` WHERE `revision_id` = ? AND `accion` <> ?', [$review, self::REQUEST]);
  }

  /** @param array<string,mixed> $row */
  private function add(array $row): bool
  {
    $this->install();
    try {
      $this->db->insert($this->table(), $row + ['soporte' => '', 'vigente_hasta' => 0, 'detalle' => '']);
      return true;
    } catch (\PDOException $error) {
      // La clave es única: ya estaba.
      if (str_starts_with((string) $error->getCode(), '23')) return false;
      throw $error;
    }
  }

  private function table(): string
  {
    return $this->db->table('scm_price_exceptions');
  }

  /** Crea la tabla. Se llama antes de abrir una transacción: en MySQL un CREATE TABLE confirma lo que esté abierto. */
  public function install(): void
  {
    if ($this->ready) return;
    $pdo = $this->db->pdo();
    $mysql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    if (!$mysql || !$this->db->getVar('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$this->table()])) {
      $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
      $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $this->table() . "` (`id` {$key}, `revision_id` BIGINT NOT NULL, `codigo` VARCHAR(20) NOT NULL, `accion` VARCHAR(12) NOT NULL, `marca` VARCHAR(32) NOT NULL, `motivos` TEXT NOT NULL,"
        . " `soporte` VARCHAR(500) NOT NULL DEFAULT '', `vigente_hasta` BIGINT NOT NULL DEFAULT 0, `detalle` TEXT NOT NULL, `id_empleado` VARCHAR(40) NOT NULL DEFAULT '', `nombre` VARCHAR(160) NOT NULL DEFAULT '', `clave` VARCHAR(80) NOT NULL UNIQUE,"
        . ' `fecha` BIGINT NOT NULL DEFAULT 0' . ($mysql ? ', KEY scm_price_exceptions_review (revision_id, id), KEY scm_price_exceptions_code (codigo)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    }
    $this->ready = true;
  }
}
