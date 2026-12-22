<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Ofertas de compra de una tarea de venta: cuánto ofreció el cliente por un inmueble y qué respondió el propietario.
 *
 * Cada paso es una fila nueva de wp_scm_purchase_offers (nunca se edita ni se borra): la oferta y sus respuestas comparten
 * id_oferta y vale la última. No cierra la tarea ni marca el inmueble vendido (eso lo hace CommercialPropertySaleService).
 * Reportes la lee de ahí (DemandaArriendo: evento oferta_compra).
 */
final class CommercialPurchaseOffers
{
  public const ACTION = 'ofertas_compra';
  public const NEW = 'presentada';
  /** Pasos: clave => [nombre, ¿lleva valor?, ¿termina la oferta?]. */
  public const STEPS = [
    self::NEW => ['Oferta nueva', true, false],
    'contraoferta' => ['El propietario hizo una contraoferta', true, false],
    'mejorada' => ['El cliente cambió su oferta', true, false],
    'aceptada' => ['Oferta aceptada', true, false],
    'rechazada' => ['El propietario la rechazó', false, true],
    'retirada' => ['El cliente se retiró', false, true],
  ];
  public const PAYMENT = Requirements\ClientRequirements::PAYMENT;
  private const SHORT = [self::NEW => 'Presentada', 'contraoferta' => 'Contraoferta', 'mejorada' => 'Cambiada', 'aceptada' => 'Aceptada', 'rechazada' => 'Rechazada', 'retirada' => 'Retirada'];

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db, private Settings $settings)
  {
    $this->table = $db->table('scm_purchase_offers');
  }

  /** Tareas de venta abiertas. @param array<string,mixed> $task */
  public static function applies(array $task): bool
  {
    return CommercialPropertySaleService::appliesTo($task)
      && !CommercialStatusCatalog::isClosed(trim((string) ($task['estado_comercial'] ?? '')), trim((string) ($task['estado'] ?? '')));
  }

  /** @param array<string,mixed> $task @return array<string,mixed> */
  public function view(array $task): array
  {
    self::assertApplies($task);
    $names = [];
    $offers = [];
    foreach ($this->rows((int) $task['_ID']) as $row) {
      $employee = (string) $row['id_empleado'];
      $names[$employee] ??= trim((string) $this->db->getVar('SELECT nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE id_empleado = ? LIMIT 1', [$employee])) ?: 'Funcionario';
      $id = (int) $row['id_oferta'];
      $offers[$id] ??= ['id' => $id, 'codigo' => (string) $row['codigo'], 'forma_pago' => (string) $row['forma_pago'], 'pasos' => []];
      $step = (string) $row['paso'];
      $offers[$id]['pasos'][] = ['paso' => self::SHORT[$step] ?? $step, 'valor' => (int) $row['valor'], 'fecha' => date('d/m/Y', (int) $row['fecha']), 'detalle' => (string) $row['detalle'], 'quien' => $names[$employee]];
      $offers[$id]['estado'] = self::SHORT[$step] ?? $step;
      $offers[$id]['abierta'] = !(self::STEPS[$step][2] ?? false);
      if ((int) $row['valor'] > 0) $offers[$id]['valor'] = (int) $row['valor'];
    }
    return [
      'inmuebles' => (new CommercialPropertySaleService($this->db, $this->settings))->candidates($task),
      'pasos' => array_map(static fn(array $step): array => ['nombre' => $step[0], 'valor' => $step[1]], self::STEPS),
      'formas_pago' => self::PAYMENT, 'hoy' => date('Y-m-d'), 'ofertas' => array_reverse(array_values($offers)),
    ];
  }

  /**
   * @param array<string,mixed> $task @param array<string,mixed> $input paso, oferta, codigo, valor, forma_pago, fecha, detalle
   * @return string Lo que quedó, para la nota interna.
   */
  public function save(array $task, array $input, string $employee, int $now): string
  {
    self::assertApplies($task);
    $text = static fn(string $key, int $max): string => mb_substr(is_scalar($input[$key] ?? null) ? trim(strip_tags((string) $input[$key])) : '', 0, $max, 'UTF-8');
    $step = $text('paso', 20);
    if (!isset(self::STEPS[$step])) throw new \InvalidArgumentException('Elige qué pasó con la oferta.');
    $current = null;
    if ($step === self::NEW) {
      $code = $text('codigo', 20);
      $allowed = array_column((new CommercialPropertySaleService($this->db, $this->settings))->candidates($task), null, 'codigo');
      if (!isset($allowed[$code])) throw new \InvalidArgumentException('Elige el inmueble: el de la tarea o uno de los cotizados.');
      if (!$allowed[$code]['disponible']) throw new \InvalidArgumentException('El inmueble #' . $code . ' ya está vendido.');
    } else {
      foreach ($this->rows((int) $task['_ID']) as $row) if ((int) $row['id_oferta'] === (int) $text('oferta', 20)) $current = $row;
      if ($current === null) throw new \InvalidArgumentException('Elige la oferta.');
      if (self::STEPS[(string) $current['paso']][2] ?? false) throw new \InvalidArgumentException('Esa oferta ya terminó: registra una nueva.');
      $code = (string) $current['codigo'];
    }
    $value = self::STEPS[$step][1] ? CommercialPropertySaleService::amount($text('valor', 30)) : 0;
    if (self::STEPS[$step][1] && $value < 1000000) throw new \InvalidArgumentException('Escribe el valor completo en pesos.');
    $payment = $step === self::NEW ? $text('forma_pago', 60) : (string) ($current['forma_pago'] ?? '');
    if ($payment !== '' && !in_array($payment, self::PAYMENT, true)) throw new \InvalidArgumentException('Elige una forma de pago de la lista.');
    $detail = $text('detalle', 500);
    if (self::STEPS[$step][2] && mb_strlen($detail, 'UTF-8') < 5) throw new \InvalidArgumentException('Escribe por qué.');
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text('fecha', 10));
    if ($date === false || $date->format('Y-m-d') !== $text('fecha', 10)) throw new \InvalidArgumentException('Escribe la fecha.');
    if ($date->getTimestamp() > $now) throw new \InvalidArgumentException('La fecha no puede ser futura.');
    if ($current !== null && $date->format('Y-m-d') < date('Y-m-d', (int) $current['fecha'])) throw new \InvalidArgumentException('La fecha no puede ser anterior al paso previo de la oferta.');
    // Hoy guarda la hora; otro día, solo la fecha (medianoche): Reportes sabe que no tiene hora.
    $when = $date->format('Y-m-d') === date('Y-m-d', $now) ? $now : $date->getTimestamp();

    $this->ensureTable();
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $this->db->insert($this->table, ['id_oferta' => (int) ($current['id_oferta'] ?? 0), 'id_ticket' => (int) $task['_ID'], 'codigo' => $code, 'paso' => $step, 'valor' => $value, 'forma_pago' => $payment,
        'detalle' => $detail, 'id_empleado' => $employee, 'fecha' => $when, 'creado' => $now]);
      if ($current === null) {
        $id = (int) $this->db->lastInsertId();
        $this->db->update($this->table, ['id_oferta' => $id], ['id' => $id]);
      }
      $this->db->update($this->db->table('jet_cct_tickets'), TaskTouch::stamp($now), ['_ID' => (int) $task['_ID']]);
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
    return 'Oferta de compra por el inmueble #' . $code . ': ' . mb_strtolower(self::SHORT[$step], 'UTF-8') . ($value > 0 ? ' por $ ' . number_format($value, 0, ',', '.') : '')
      . ' el ' . $date->format('d/m/Y') . '.' . ($step === self::NEW && $payment !== '' ? ' Paga con: ' . $payment . '.' : '') . ($detail !== '' ? ' ' . $detail : '');
  }

  /** @param array<string,mixed> $task */
  private static function assertApplies(array $task): void
  {
    if (!self::applies($task)) throw new \InvalidArgumentException('Las ofertas de compra son de tareas de venta abiertas.');
  }

  /** @return list<array<string,mixed>> */
  private function rows(int $ticket): array
  {
    $this->ensureTable();
    return $this->db->getResults("SELECT id, id_oferta, codigo, paso, valor, forma_pago, detalle, id_empleado, fecha FROM `{$this->table}` WHERE id_ticket = ? ORDER BY id ASC", [$ticket]);
  }

  private function ensureTable(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table}` (id {$key}, id_oferta BIGINT NOT NULL DEFAULT 0, id_ticket BIGINT NOT NULL, codigo VARCHAR(20) NOT NULL, paso VARCHAR(20) NOT NULL, valor BIGINT NOT NULL DEFAULT 0,"
      . " forma_pago VARCHAR(60) NOT NULL DEFAULT '', detalle VARCHAR(500) NOT NULL DEFAULT '', id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL, creado BIGINT NOT NULL"
      . ($mysql ? ', KEY scm_purchase_offers_task (id_ticket, id), KEY scm_purchase_offers_code (codigo)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    $this->ready = true;
  }
}
