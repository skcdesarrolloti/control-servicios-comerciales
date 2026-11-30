<?php

declare(strict_types=1);

namespace SCM\Commercial\Pph;

use SCM\Core\Database;

/**
 * Configuración del sistema de puntos del Club PPH (Configuración › Actividades comerciales › Club PPH). Antes era la
 * página de WordPress mi-cuenta/configuracion-pph; guarda en la misma fila de wp_jet_cct_puntos_pph (la primera) que usan
 * el registro de aliados, los puntos por referido y las demás aplicaciones.
 *
 * Las cuentas contables del fondo solidario (gasto_por_bonificacion, obligacion_fondo_ahorro) no se traen: su lista sale
 * de una consulta de WordPress y son datos de contabilidad, así que siguen en esa página.
 */
final class ClubPphPointsConfig
{
  /** grupo => [descripción, [columna => [etiqueta, ayuda, mínimo, máximo, decimales]]] */
  public const GROUPS = [
    'Factores constantes' => ['Valores base para calcular los puntos.', [
      'factor_seguridad' => ['Factor de seguridad', 'El factor de seguridad del sistema de puntos.', 0, 1000, 2],
      'rentabilidad_puntos' => ['Factor de rentabilidad', 'El factor de rentabilidad al calcular los puntos.', 0, 1000, 2],
      'valor_punto' => ['Valor del punto', 'Cuánto vale un punto, en pesos.', 0, 100000000, 2],
      'meses_contrato' => ['Meses de contrato máximos', 'Meses de contrato máximos que se tienen en cuenta.', 0, 600, 0],
      'tasa_administracion' => ['Tasa de administración máxima', 'Porcentaje de administración máximo.', 0, 100, 2],
      'derechos_inmobiliarios' => ['Derechos inmobiliarios máximos', 'Porcentaje de derechos inmobiliarios máximo.', 0, 100, 2],
    ]],
    'Puntos a otorgar' => ['Puntos que gana el aliado por cada aporte.', [
      'cantidad_inmueble_efectivo' => ['Inmueble efectivo', 'Por un inmueble referido que se captó.', 0, 100000, 2],
      'cantidad_inmueble_no_efectivo' => ['Inmueble no efectivo', 'Por un inmueble referido que no se captó.', 0, 100000, 2],
      'cantidad_cliente_no_efectivo' => ['Cliente no efectivo', 'Por un cliente referido que no cerró negocio.', 0, 100000, 2],
      'cantidad_por_referido' => ['Referido', 'Por cada aliado nuevo que refiere al Club PPH.', 0, 100000, 2],
      'cantidad_por_aviso' => ['Aviso', 'Por cada aviso instalado con el aliado.', 0, 100000, 2],
    ]],
    'Aumento según categoría' => ['Multiplicador de los puntos según la membresía del aliado (1 = sin aumento).', [
      'porcentaje_plata' => ['Plata', 'Multiplicador para la membresía plata.', 0, 10, 2],
      'porcentaje_oro' => ['Oro', 'Multiplicador para la membresía oro.', 0, 10, 2],
      'porcentaje_platino' => ['Platino', 'Multiplicador para la membresía platino.', 0, 10, 2],
    ]],
    'Rangos entre membresías' => ['Puntos hasta los que llega cada membresía; por encima de Oro es Platino.', [
      'limite_bronce' => ['Bronce', 'Puntos hasta donde la membresía es bronce.', 0, 10000000, 0],
      'limite_plata' => ['Plata', 'Puntos hasta donde la membresía es plata.', 0, 10000000, 0],
      'limite_oro' => ['Oro', 'Puntos hasta donde la membresía es oro.', 0, 10000000, 0],
    ]],
    'Préstamos del fondo Club PPH' => ['Condiciones para trasladar puntos al fondo y pedir préstamos.', [
      'dias_actividad' => ['Días de actividad', 'Días desde la participación en el fondo hasta la fecha del préstamo.', 0, 3650, 0],
      'transferencia_maxima' => ['Porcentaje máximo de traslado', 'Porcentaje máximo de sus puntos que el aliado puede trasladar al fondo.', 0, 100, 2],
      'puntos_minimo_fondo' => ['Puntos mínimos', 'Puntos mínimos en el fondo para poder pedir un préstamo.', 0, 10000000, 2],
      'ipc' => ['IPC', 'El IPC del año.', 0, 100, 2],
      'multiplicador_cupo' => ['Factor máximo multiplicador', 'Número máximo de veces lo ahorrado que se puede prestar.', 0, 100, 2],
      'tasa_ipc_max' => ['Tasa máxima del préstamo', 'Tasa máxima para los préstamos del Club PPH.', 0, 100, 2],
    ]],
  ];

  public function __construct(private Database $db)
  {
  }

  /** @return array<string,array{label:string,help:string,min:int,max:int,step:string}> */
  public static function fields(): array
  {
    $out = [];
    foreach (self::GROUPS as [, $fields]) {
      foreach ($fields as $key => [$label, $help, $min, $max, $decimals]) {
        $out[$key] = ['label' => $label, 'help' => $help, 'min' => $min, 'max' => $max, 'step' => $decimals > 0 ? '0.' . str_repeat('0', $decimals - 1) . '1' : '1'];
      }
    }
    return $out;
  }

  private function table(): string
  {
    return $this->db->table('jet_cct_puntos_pph');
  }

  /** @return array{ready:bool,groups:list<array{title:string,help:string,fields:list<array<string,mixed>>}>} */
  public function load(): array
  {
    try {
      $row = $this->db->getRow('SELECT * FROM `' . $this->table() . '` ORDER BY `_ID` ASC LIMIT 1') ?? [];
      $ready = true;
    } catch (\Throwable) {
      $row = [];
      $ready = false;
    }
    $fields = self::fields();
    $groups = [];
    foreach (self::GROUPS as $title => [$help, $keys]) {
      $list = [];
      foreach (array_keys($keys) as $key) {
        if ($row !== [] && !array_key_exists($key, $row)) continue;
        $value = str_replace(',', '.', trim((string) ($row[$key] ?? '')));
        $list[] = ['key' => $key, 'value' => is_numeric($value) ? $value + 0 : ''] + $fields[$key];
      }
      if ($list !== []) $groups[] = ['title' => $title, 'help' => $help, 'fields' => $list];
    }
    return ['ready' => $ready && $row !== [], 'groups' => $groups];
  }

  /** @param array<string,mixed> $values */
  public function save(array $values): string
  {
    $row = $this->db->getRow('SELECT * FROM `' . $this->table() . '` ORDER BY `_ID` ASC LIMIT 1');
    if ($row === null) throw new \InvalidArgumentException('No existe la configuración de puntos del Club PPH (wp_jet_cct_puntos_pph).');
    $clean = [];
    foreach (self::fields() as $key => $field) {
      if (!array_key_exists($key, $values) || !array_key_exists($key, $row)) continue;
      $raw = str_replace(',', '.', trim((string) $values[$key]));
      if ($raw === '' || !is_numeric($raw) || (float) $raw < $field['min'] || (float) $raw > $field['max']) {
        throw new \InvalidArgumentException('"' . $field['label'] . '" debe ser un número entre ' . $field['min'] . ' y ' . number_format($field['max'], 0, ',', '.') . '.');
      }
      $clean[$key] = $field['step'] === '1' ? (string) (int) round((float) $raw) : rtrim(rtrim(number_format((float) $raw, 4, '.', ''), '0'), '.');
    }
    $limits = array_map('floatval', array_intersect_key($clean + $row, array_flip(['limite_bronce', 'limite_plata', 'limite_oro'])));
    if (count($limits) === 3 && !($limits['limite_bronce'] < $limits['limite_plata'] && $limits['limite_plata'] < $limits['limite_oro'])) {
      throw new \InvalidArgumentException('Los rangos de membresía deben subir: Bronce menor que Plata y Plata menor que Oro.');
    }
    if ($clean !== []) $this->db->update($this->table(), $clean, ['_ID' => $row['_ID']]);
    return 'Configuración de puntos del Club PPH guardada.';
  }
}
