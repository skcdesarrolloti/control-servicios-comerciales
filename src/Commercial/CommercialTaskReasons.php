<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Settings;

/**
 * Listas de motivos para cerrar y postergar tareas y para registrar un estudio rechazado por la aseguradora. El motivo
 * se elige de la lista (no texto libre) y queda en su propia columna para contarlo en estadísticas: motivo_cierre y
 * motivo_postergacion en el CCT tickets, motivo_rechazo en estudios_aseguradoras (bin/add-task-reason-fields.php).
 * La observación escrita sigue siendo la que recibe el cliente; el motivo elegido es interno.
 *
 * Las listas son datos del negocio: se editan en Configuración › Actividades comerciales › Motivos y se guardan en
 * Settings (control_servicios_comerciales_config). Sin nada guardado se usan DEFAULTS.
 */
final class CommercialTaskReasons
{
  public const SETTING = 'commercial_task_reasons';

  /** Lista => [título, para qué sirve]. */
  public const LISTS = [
    'cierre' => ['Motivos de cierre', 'Se elige al cerrar una tarea, junto con su resultado (Desistido, Rechazado, Vendido…).'],
    'postergacion' => ['Motivos de postergación', 'Se elige al postergar una tarea, junto con la fecha para retomarla.'],
    'rechazo_estudio' => ['Motivos de rechazo de estudio', 'Se elige al registrar que la aseguradora rechazó un estudio. El cliente no lo ve.'],
  ];

  /** Lista => [tabla CCT sin prefijo, columna] donde queda el motivo elegido. */
  public const COLUMNS = [
    'cierre' => ['jet_cct_tickets', 'motivo_cierre'],
    'postergacion' => ['jet_cct_tickets', 'motivo_postergacion'],
    'rechazo_estudio' => ['jet_cct_estudios_aseguradoras', 'motivo_rechazo'],
  ];

  /** Motivo de cierre de una tarea que se cierra desde su estudio (no se elige: lo pone el sistema). */
  public const STUDY_REJECTED_CLOSURE = 'Estudio rechazado por la aseguradora';
  public const STUDY_DESISTED_CLOSURE = 'Estudio o negocio desistido';
  /** Motivo de cierre de una tarea de venta cerrada con Marcar inmueble vendido (CommercialPropertySaleService). */
  public const SALE_CLOSURE = 'Inmueble vendido';

  public const DEFAULTS = [
    'cierre' => [
      'Negocio realizado',
      'El cliente ya encontró inmueble por su cuenta',
      'El cliente desistió',
      'No hubo acuerdo económico',
      'Presupuesto del cliente insuficiente',
      'No hay inmuebles que cumplan lo que busca',
      'El inmueble ya no está disponible',
      'El propietario desistió',
      'No cumple los requisitos',
      'Sin respuesta del cliente',
      'Datos de contacto errados',
      'Tarea duplicada',
      'Trasladada a otro consultor/a o área',
      'Fuera de la zona o del servicio',
      'Otro',
    ],
    'postergacion' => [
      'El cliente pidió que lo contactemos más adelante',
      'Esperando documentos del cliente',
      'Esperando respuesta del propietario',
      'Esperando disponibilidad de un inmueble',
      'El cliente está de viaje o sin tiempo',
      'Esperando aprobación interna',
      'Sin respuesta del cliente por ahora',
      'Otro',
    ],
    'rechazo_estudio' => [
      'Ingresos insuficientes',
      'Reportes negativos en centrales de riesgo',
      'Codeudor no aprobado',
      'Capacidad de endeudamiento insuficiente',
      'Documentación inconsistente',
      'Información no verificable',
      'Otro',
    ],
  ];

  public const MAX_ITEMS = 60;
  public const MAX_LABEL = 80;

  /** @return array<string,list<string>> Las tres listas vigentes (lo guardado o, si una está vacía, la de DEFAULTS). */
  public static function read(Settings $settings): array
  {
    try {
      $raw = $settings->get(self::SETTING, []);
    } catch (\Throwable) {
      $raw = [];
    }
    $raw = is_array($raw) ? $raw : [];
    $out = [];
    foreach (array_keys(self::LISTS) as $list) {
      $stored = is_array($raw[$list] ?? null) ? self::clean($raw[$list]) : [];
      $out[$list] = $stored !== [] ? $stored : self::DEFAULTS[$list];
    }
    return $out;
  }

  /** @return list<string> */
  public static function options(Settings $settings, string $list): array
  {
    return self::read($settings)[$list] ?? [];
  }

  /**
   * El motivo elegido, validado contra su lista.
   * @throws \InvalidArgumentException Si falta o no es de la lista.
   */
  public static function pick(Settings $settings, string $list, mixed $value): string
  {
    $reason = is_scalar($value) ? trim((string) $value) : '';
    if ($reason === '' || !in_array($reason, self::options($settings, $list), true)) {
      throw new \InvalidArgumentException(match ($list) {
        'cierre' => 'Elige el motivo del cierre.',
        'postergacion' => 'Elige el motivo de la postergación.',
        default => 'Elige el motivo del rechazo.',
      });
    }
    return $reason;
  }

  /**
   * Guarda las tres listas (cada una con al menos una opción).
   * @param array<string,mixed> $data
   * @return array<string,list<string>>
   * @throws \InvalidArgumentException Con el mensaje para el administrador.
   */
  public static function save(Settings $settings, array $data, int $userId): array
  {
    $clean = [];
    foreach (self::LISTS as $list => [$title]) {
      $rows = is_array($data[$list] ?? null) ? $data[$list] : [];
      foreach ($rows as $row) {
        if (is_scalar($row) && mb_strlen(trim((string) $row)) > self::MAX_LABEL) {
          throw new \InvalidArgumentException('En ' . $title . ', "' . mb_substr(trim((string) $row), 0, 30) . '…" supera ' . self::MAX_LABEL . ' caracteres.');
        }
      }
      $clean[$list] = self::clean($rows);
      if ($clean[$list] === []) {
        throw new \InvalidArgumentException('Agrega al menos un motivo en ' . $title . '.');
      }
      if (count($clean[$list]) > self::MAX_ITEMS) {
        throw new \InvalidArgumentException('En ' . $title . ' caben hasta ' . self::MAX_ITEMS . ' motivos.');
      }
    }
    $settings->set(self::SETTING, $clean, $userId);
    $settings->refresh();
    return $clean;
  }

  /**
   * Sin vacíos, sin etiquetas HTML ni espacios de más, y sin repetidos (sin distinguir mayúsculas; gana el primero).
   * @param array<int|string,mixed> $rows
   * @return list<string>
   */
  public static function clean(array $rows): array
  {
    $out = [];
    $seen = [];
    foreach ($rows as $row) {
      if (!is_scalar($row)) {
        continue;
      }
      $label = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $row))), 0, self::MAX_LABEL);
      $key = mb_strtolower($label, 'UTF-8');
      if ($label === '' || isset($seen[$key])) {
        continue;
      }
      $seen[$key] = true;
      $out[] = $label;
    }
    return $out;
  }
}
