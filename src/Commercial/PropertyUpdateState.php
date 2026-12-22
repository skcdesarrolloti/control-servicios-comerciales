<?php

declare(strict_types=1);

namespace SCM\Commercial;

/**
 * Estado de actualización de un inmueble publicado (al día, en alerta o vencido) con los plazos de Configuración ›
 * Inmuebles › Actualizaciones. La usan el control de Actualizaciones, las cotizaciones (un inmueble vencido no se cotiza
 * hasta actualizarlo) y los listados de Inmuebles (tarjeta, filtro y orden), para que todos digan lo mismo.
 */
final class PropertyUpdateState
{
  /** Filtro `actualizacion` de los listados de Inmuebles: estado de evaluate() y su nombre. */
  public const FILTERS = ['vencido' => 'Vencidos', 'alerta' => 'Por vencer', 'ok' => 'Al día'];

  /** De dónde sale la última fecha, en orden: el primer valor que haya. */
  private const COLUMNS = ['fecha_actualizacion', 'fecha_publicacion', 'cct_modified', 'cct_created'];

  /**
   * @param array<string,mixed> $row Fila de jet_cct_inmuebles (fecha_actualizacion, fecha_publicacion, cct_modified, cct_created, tipo_negocio).
   * @param array<string,array{alerta:int,vencido:int}> $limits CommercialSettingsService::propertyUpdateLimits().
   * @return array{status:string,label:string,days:int,max:int,min:int}
   */
  public static function evaluate(array $row, array $limits, ?int $now = null): array
  {
    $now ??= time();
    $reference = self::reference($row)['timestamp'];
    [$min, $max] = self::limitsFor((string) ($row['tipo_negocio'] ?? ''), $limits);
    $days = $reference > 0 ? max(0, (int) floor(($now - $reference) / 86400)) : 0;
    if ($days >= $max) {
      return ['status' => 'vencido', 'label' => 'Actualización vencida', 'days' => $days, 'max' => $max, 'min' => $min];
    }
    if ($days >= $min) {
      return ['status' => 'alerta', 'label' => 'Actualización en alerta', 'days' => $days, 'max' => $max, 'min' => $min];
    }
    return ['status' => 'ok', 'label' => 'Actualización al día', 'days' => $days, 'max' => $max, 'min' => $min];
  }

  /**
   * ¿Este motivo de «¿Qué se actualizó?» (glosario 514) confirma los datos del inmueble? Todos menos las fotos: cambiarlas no
   * dice nada del precio, las condiciones ni de que siga disponible. A quién se le aplica lo decide PropertyPhotoTerm.
   */
  public static function renews(string $reason): bool
  {
    return preg_match('/\bfotos?\b|fotograf/iu', $reason) !== 1;
  }

  /**
   * La fecha desde la que cuenta el plazo y de qué columna salió ('' si no hay ninguna).
   * @param array<string,mixed> $row
   * @return array{timestamp:int,column:string}
   */
  public static function reference(array $row): array
  {
    foreach (self::COLUMNS as $column) {
      $timestamp = self::timestamp($row[$column] ?? null);
      if ($timestamp > 0) {
        return ['timestamp' => $timestamp, 'column' => $column];
      }
    }
    return ['timestamp' => 0, 'column' => ''];
  }

  /** La misma fecha de reference() en SQL (tabla con alias i); 0 si no hay ninguna. */
  public static function referenceSql(): string
  {
    return 'COALESCE(NULLIF(i.`fecha_actualizacion`, 0), NULLIF(i.`fecha_publicacion`, 0), NULLIF(UNIX_TIMESTAMP(i.`cct_modified`), 0), NULLIF(UNIX_TIMESTAMP(i.`cct_created`), 0), 0)';
  }

  /**
   * Días del plazo en SQL según el tipo de negocio, como limitsFor().
   * @param array<string,array{alerta:int,vencido:int}> $limits
   * @param 'alerta'|'vencido' $which
   */
  public static function limitSql(array $limits, string $which): string
  {
    $index = $which === 'alerta' ? 0 : 1;
    $type = "LOWER(COALESCE(i.`tipo_negocio`, ''))";
    return "(CASE WHEN {$type} LIKE '%venta%' AND {$type} LIKE '%arriendo%' THEN " . self::limitsFor('Arriendo/Venta', $limits)[$index]
      . " WHEN {$type} LIKE '%venta%' THEN " . self::limitsFor('Venta', $limits)[$index]
      . ' ELSE ' . self::limitsFor('Arriendo', $limits)[$index] . ' END)';
  }

  /**
   * Condición SQL de un estado de evaluate() (vencido, alerta u ok); '' si el estado no existe.
   * @param array<string,array{alerta:int,vencido:int}> $limits
   */
  public static function stateSql(string $status, array $limits, ?int $now = null): string
  {
    if (!isset(self::FILTERS[$status])) {
      return '';
    }
    $reference = self::referenceSql();
    // Sin ninguna fecha son 0 días, como en evaluate().
    $elapsed = '(CASE WHEN ' . $reference . ' > 0 THEN ' . ($now ?? time()) . ' - ' . $reference . ' ELSE 0 END)';
    $due = $elapsed . ' >= ' . self::limitSql($limits, 'vencido') . ' * 86400';
    $warning = $elapsed . ' >= ' . self::limitSql($limits, 'alerta') . ' * 86400';
    return match ($status) {
      'vencido' => "({$due})",
      'alerta' => "({$warning} AND NOT ({$due}))",
      default => "(NOT ({$warning}) AND NOT ({$due}))",
    };
  }

  /**
   * @param array<string,array{alerta:int,vencido:int}> $limits
   * @return array{0:int,1:int} [alerta, vencido]
   */
  public static function limitsFor(string $businessType, array $limits): array
  {
    $type = mb_strtolower($businessType, 'UTF-8');
    $hasSale = str_contains($type, 'venta');
    $hasRent = str_contains($type, 'arriendo');
    $key = $hasSale ? ($hasRent ? 'arriendo_venta' : 'venta') : 'arriendo';
    $pair = $limits[$key] ?? ['alerta' => 80, 'vencido' => 90];
    return [(int) $pair['alerta'], (int) $pair['vencido']];
  }

  /**
   * Enlace al panel que abre el formulario interno "Actualizar inmueble" (el de Inmuebles, con su permiso
   * inmueble_actualizar validado en el servidor). Ya no va al formulario "Actualizar inmueble" de WordPress.
   * @param array<string,mixed> $row Con codigo (o _ID).
   */
  public static function updateUrl(array $row): string
  {
    $code = trim((string) ($row['codigo'] ?? $row['_ID'] ?? ''));
    if (!ctype_digit($code) || (int) $code <= 0) {
      return '';
    }
    return (defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '') . '/index.php?actualizar_inmueble=' . (int) $code;
  }

  /** @param mixed $value */
  public static function timestamp($value): int
  {
    if (is_numeric($value)) {
      return (int) $value;
    }
    $value = trim((string) $value);
    if ($value === '' || str_contains($value, '0000-00-00')) {
      return 0;
    }
    $timestamp = strtotime($value);
    return $timestamp !== false ? $timestamp : 0;
  }
}
