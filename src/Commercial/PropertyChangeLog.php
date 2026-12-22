<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;

/**
 * Historial de precio y características de un inmueble: cada valor que cambia, con el anterior, el nuevo, quién lo cambió
 * y desde dónde. La ficha (jet_cct_inmuebles) solo guarda el valor de hoy; con esto se sabe cuánto pedía y cómo era el
 * inmueble en una fecha (Reportes compara la búsqueda de un cliente con la oferta que había ese día).
 *
 * Empieza cuando se instala: lo anterior no se reconstruye. El primer cambio de cada inmueble guarda también el valor que
 * tenía, así que ese valor vale desde que empezó el historial.
 */
final class PropertyChangeLog
{
  /** Columnas de jet_cct_inmuebles que se siguen => [nombre visible, ¿es un valor en pesos o una medida?]. */
  public const FIELDS = [
    'precio_arriendo' => ['Precio de arriendo', true],
    'precio_venta' => ['Precio de venta', true],
    'precio_admin' => ['Administración', true],
    'tipo_negocio' => ['Tipo de negocio', false],
    'tipo_inmueble' => ['Tipo de inmueble', false],
    'destinacion' => ['Destinación', false],
    'barrio' => ['Barrio', false],
    'estrato' => ['Estrato', false],
    'area_construida' => ['Área construida', true],
    'area_privada' => ['Área privada', true],
    'area_terreno' => ['Área del terreno', true],
    'habitaciones' => ['Habitaciones', false],
    'banos' => ['Baños', false],
    'parqueadero' => ['Parqueadero', false],
    'parqueaderos' => ['Parqueaderos', false],
    'amoblado' => ['Amoblado', false],
  ];
  public const PRICES = ['precio_arriendo', 'precio_venta', 'precio_admin'];

  public function __construct(private Database $db) {}

  public function table(): string
  {
    return $this->db->table('scm_property_changes');
  }

  /** Crea la tabla. Se llama antes de abrir la transacción: en MySQL un CREATE TABLE confirma lo que esté abierto. */
  public function install(): void
  {
    $pdo = $this->db->pdo();
    $mysql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($pdo->inTransaction() && $mysql) return;
    if ($mysql && $this->db->getVar('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$this->table()])) return;
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $this->table() . "` (id {$key}, codigo VARCHAR(20) NOT NULL, campo VARCHAR(40) NOT NULL, anterior VARCHAR(190) NOT NULL DEFAULT '', nuevo VARCHAR(190) NOT NULL DEFAULT '',"
      . " origen VARCHAR(20) NOT NULL DEFAULT '', id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL"
      . ($mysql ? ', KEY scm_property_changes_code (codigo, fecha), KEY scm_property_changes_date (fecha)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
  }

  /**
   * Lo que cambia entre la ficha guardada y la nueva. Solo mira las columnas que trae la nueva; el mismo valor escrito de
   * otra forma (1.500.000 y 1500000, o una casilla guardada como lista) no es un cambio.
   * @param array<string,mixed> $before @param array<string,mixed> $after
   * @return array<string,array{0:string,1:string}> campo => [anterior, nuevo]
   */
  public static function diff(array $before, array $after): array
  {
    $changes = [];
    foreach (self::FIELDS as $field => [, $numeric]) {
      if (!array_key_exists($field, $after)) continue;
      $price = in_array($field, self::PRICES, true);
      $old = self::value($before[$field] ?? '', $numeric, $price);
      $new = self::value($after[$field], $numeric, $price);
      if ($old !== $new) $changes[$field] = [$old, $new];
    }
    return $changes;
  }

  /**
   * Guarda los cambios. Si algo falla, el inmueble se guarda igual y queda en el registro de errores.
   * @param array<string,array{0:string,1:string}> $changes diff()
   */
  public function record(int|string $code, array $changes, string $origin, string $employeeId, ?int $now = null): void
  {
    try {
      foreach ($changes as $field => [$old, $new]) {
        $this->db->insert($this->table(), ['codigo' => (string) $code, 'campo' => $field, 'anterior' => $old, 'nuevo' => $new,
          'origen' => $origin, 'id_empleado' => $employeeId, 'fecha' => $now ?? time()]);
      }
    } catch (\Throwable $exception) {
      error_log('[inmueble:historial-cambios] ' . $exception->getMessage());
    }
  }

  /**
   * Los cambios en una frase, para el historial del inmueble: «Precio de arriendo: $ 1.500.000 → $ 1.700.000».
   * @param array<string,array{0:string,1:string}> $changes
   */
  public static function describe(array $changes): string
  {
    $parts = [];
    foreach ($changes as $field => [$old, $new]) {
      $show = static fn(string $value): string => $value === '' ? 'sin dato' : (in_array($field, self::PRICES, true) ? '$ ' . number_format((float) $value, 0, ',', '.') : $value);
      $parts[] = (self::FIELDS[$field][0] ?? $field) . ': ' . $show($old) . ' → ' . $show($new);
    }
    return implode('; ', $parts);
  }

  private static function value(mixed $value, bool $numeric, bool $price = false): string
  {
    if (is_string($value) && preg_match('/^a:\d+:\{/', $value)) {
      $list = @unserialize($value, ['allowed_classes' => false]);
      if (is_array($list)) $value = $list;
    }
    if (is_array($value)) $value = implode(', ', array_filter(array_map(static fn($item): string => is_scalar($item) ? trim((string) $item) : '', $value), static fn(string $item): bool => $item !== ''));
    $value = is_scalar($value) ? trim((string) $value) : '';
    if (!$numeric) return mb_substr($value, 0, 190, 'UTF-8');
    if ($value === '') return '';
    // «900.000» en un precio son novecientos mil, no novecientos.
    if ($price && preg_match('/^\$?\s*\d{1,3}(\.\d{3})+$/', $value)) $value = (string) preg_replace('/\D/', '', $value);
    $number = round(\SCM\Commercial\Tools\MarketStatsService::number($value), 2);
    // Cero y vacío son lo mismo: el formulario deja en blanco el precio que no aplica.
    return $number > 0 ? rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.') : '';
  }
}
