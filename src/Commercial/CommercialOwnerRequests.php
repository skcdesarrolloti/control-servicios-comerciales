<?php

declare(strict_types=1);

namespace SCM\Commercial;

use PDO;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;

/**
 * Solicitudes del propietario sobre sus inmuebles (CCT solicitudes_actualizacion), creadas desde el menú del propietario
 * (actores/propietario): actualización, cambio de precio, publicar de nuevo y retirar de la promoción. Se atienden
 * haciendo la acción sobre el inmueble (actualizar, publicar o despublicar), que cierra las pendientes de ese tipo, o se
 * cierran sin cambios con una respuesta para el propietario.
 *
 * Las columnas tipo_solicitud, precio_solicitado, respuesta e id_empleado_atendio las crea
 * bin/add-owner-request-fields.php; sin ellas toda solicitud cuenta como actualización y se cierra sin respuesta guardada.
 */
final class CommercialOwnerRequests
{
  public const TABLE = 'jet_cct_solicitudes_actualizacion';
  public const PENDING = 'Esperando actualizacion';
  public const CLOSED = 'Cerrada';
  public const TYPES = [
    'actualizacion' => 'Actualización',
    'precio' => 'Cambio de precio',
    'publicar' => 'Publicar de nuevo',
    'retirar' => 'Retirar de la promoción',
  ];
  /** Estado con el que queda cada tipo al atenderse con su acción. */
  public const DONE = ['actualizacion' => 'Actualizado', 'precio' => 'Actualizado', 'publicar' => 'Publicado', 'retirar' => 'Retirado'];
  /** Qué acción del inmueble atiende cada tipo. */
  public const ATTENDED_BY = ['actualizar' => ['actualizacion', 'precio'], 'publicar' => ['publicar'], 'despublicar' => ['retirar']];

  /** @var list<string>|null */
  private ?array $columns = null;
  /** @var callable(string|list<string>,string,string,array<string,mixed>):void */
  private $enqueue;

  /** @param (callable(string|list<string>,string,string,array<string,mixed>):void)|null $enqueue */
  public function __construct(private Database $db, ?callable $enqueue = null)
  {
    $this->enqueue = $enqueue ?? [new EmailQueue($db), 'enqueue'];
  }

  /** Cómo llama el menú del propietario a cada tipo (lo pone como "[Etiqueta] " al inicio del mensaje sin la columna tipo_solicitud). */
  private const PORTAL_LABELS = ['Actualizar información' => 'actualizacion', 'Cambiar el precio' => 'precio', 'Publicar de nuevo' => 'publicar', 'Retirar de la promoción' => 'retirar'];

  /** @param array<string,mixed> $row */
  public static function type(array $row): string
  {
    $type = trim((string) ($row['tipo_solicitud'] ?? ''));
    if (isset(self::TYPES[$type])) return $type;
    // Sin la columna, el menú del propietario deja el tipo como prefijo del mensaje.
    if (preg_match('/^\[([^\]]+)\]/u', trim((string) ($row['mensaje'] ?? '')), $match)) {
      $label = trim($match[1]);
      return self::PORTAL_LABELS[$label] ?? (array_flip(self::TYPES)[$label] ?? 'actualizacion');
    }
    return 'actualizacion';
  }

  /** Solicitudes pendientes que ve la persona (todas con alcance de equipo; si no, las de sus inmuebles); null sin tabla. */
  public function pendingCount(bool $canSeeAll): ?int
  {
    [$where, $args] = $this->scope($canSeeAll);
    try {
      return (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table(self::TABLE) . '` s WHERE TRIM(s.`estado`) = ?' . ($where !== '' ? ' AND ' . $where : ''), array_merge([self::PENDING], $args));
    } catch (\Throwable $error) {
      error_log('[solicitudes-propietario] ' . $error->getMessage());
      return null;
    }
  }

  /**
   * Listado: pendientes (por defecto) o atendidas, con el inmueble, el propietario y el consultor/a.
   * @param array<string,mixed> $filters estado (pendientes|atendidas), tipo, busqueda
   * @return array{rows:list<array<string,mixed>>,counts:array{pendientes:int,atendidas:int},estado:string}
   */
  public function listing(array $filters, bool $canSeeAll): array
  {
    $state = ($filters['estado_solicitud'] ?? '') === 'atendidas' ? 'atendidas' : 'pendientes';
    $empty = ['rows' => [], 'counts' => ['pendientes' => 0, 'atendidas' => 0], 'estado' => $state];
    if ($this->columns() === []) return $empty;
    [$scope, $args] = $this->scope($canSeeAll);
    $where = $scope !== '' ? [$scope] : [];
    $type = trim((string) ($filters['tipo_solicitud'] ?? ''));
    if (isset(self::TYPES[$type]) && $this->has('tipo_solicitud')) {
      $where[] = $type === 'actualizacion' ? "(TRIM(COALESCE(s.`tipo_solicitud`, '')) IN ('', 'actualizacion'))" : 'TRIM(s.`tipo_solicitud`) = ?';
      if ($type !== 'actualizacion') $args[] = $type;
    }
    $search = trim((string) ($filters['busqueda'] ?? ''));
    if ($search !== '') {
      $where[] = '(CAST(s.`id_inmueble` AS CHAR) LIKE ? OR s.`propietario` LIKE ? OR s.`mensaje` LIKE ?)';
      array_push($args, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
    }
    $table = $this->db->table(self::TABLE);
    $base = $where !== [] ? ' AND ' . implode(' AND ', $where) : '';
    $counts = ['pendientes' => 0, 'atendidas' => 0];
    foreach ($this->db->getResults("SELECT CASE WHEN TRIM(s.`estado`) = ? THEN 'pendientes' ELSE 'atendidas' END AS grupo, COUNT(*) AS total FROM `{$table}` s WHERE 1 = 1{$base} GROUP BY 1", array_merge([self::PENDING], $args)) as $row) {
      $counts[(string) $row['grupo']] = (int) $row['total'];
    }
    $rows = $this->db->getResults(
      "SELECT s.*, i.`estado` AS inmueble_estado, i.`direccion` AS inmueble_direccion, i.`barrio` AS inmueble_barrio, i.`tipo_inmueble` AS inmueble_tipo,
              i.`precio_arriendo` AS inmueble_precio_arriendo, i.`precio_venta` AS inmueble_precio_venta,
              COALESCE(NULLIF(TRIM(p.`nombre`), ''), s.`propietario`) AS propietario_nombre, f.`nombre` AS consultor_nombre
         FROM `{$table}` s
         LEFT JOIN `" . $this->db->table('jet_cct_inmuebles') . "` i ON TRIM(CAST(i.`codigo` AS CHAR)) = TRIM(CAST(s.`id_inmueble` AS CHAR))
         LEFT JOIN `" . $this->db->table('jet_cct_propietarios') . "` p ON CAST(p.`_ID` AS CHAR) = TRIM(CAST(s.`id_propietario` AS CHAR))
         LEFT JOIN `" . $this->db->table('jet_cct_funcionarios') . "` f ON TRIM(f.`id_empleado`) = TRIM(s.`id_funcionario`)
        WHERE " . ($state === 'pendientes' ? 'TRIM(s.`estado`) = ?' : 'TRIM(s.`estado`) <> ?') . $base . '
        ORDER BY s.`_ID` ' . ($state === 'pendientes' ? 'ASC' : 'DESC') . ' LIMIT 200',
      array_merge([self::PENDING], $args)
    );
    return ['rows' => $rows, 'counts' => $counts, 'estado' => $state];
  }

  /**
   * La acción sobre el inmueble atendió sus solicitudes pendientes de ese tipo (actualizar, publicar o despublicar).
   * Las del propietario se enteran por el aviso de la propia acción. Devuelve cuántas cerró.
   */
  public function attend(string $code, string $action, string $employeeId): int
  {
    $types = self::ATTENDED_BY[$action] ?? [];
    $code = trim($code);
    if ($types === [] || $code === '' || !$this->has('id_inmueble') || !$this->has('estado')) return 0;
    // Atender las solicitudes nunca debe tumbar la acción del inmueble que ya se hizo.
    $closed = 0;
    try {
      foreach ($this->db->getResults('SELECT * FROM `' . $this->db->table(self::TABLE) . '` WHERE TRIM(CAST(`id_inmueble` AS CHAR)) = ? AND TRIM(`estado`) = ?', [$code, self::PENDING]) as $row) {
        $type = self::type($row);
        if (!in_array($type, $types, true)) continue;
        $this->db->update($this->db->table(self::TABLE), $this->only(['estado' => self::DONE[$type], 'fecha_actualizacion' => time(), 'id_empleado_atendio' => $employeeId, 'cct_modified' => date('Y-m-d H:i:s')]), ['_ID' => (int) $row['_ID']]);
        $closed++;
      }
    } catch (\Throwable $error) {
      error_log('[solicitudes-propietario] No se pudieron atender las solicitudes del inmueble #' . $code . ': ' . $error->getMessage());
    }
    return $closed;
  }

  /**
   * Cierra una solicitud sin hacer la acción (ya estaba hecha, no procede…), con la respuesta para el propietario, que
   * le llega por correo.
   * @return array{id:int,message:string}
   */
  public function close(int $id, string $answer, bool $canSeeAll): array
  {
    $answer = trim(strip_tags($answer));
    if ($answer === '') throw new \InvalidArgumentException('Escribe la respuesta para el propietario.');
    $answer = mb_substr($answer, 0, 2000);
    $row = $id > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table(self::TABLE) . '` WHERE `_ID` = ?', [$id]) : null;
    if (!$row) throw new \InvalidArgumentException('No se encontró la solicitud.');
    $employeeId = trim(Auth::employeeId());
    if (!$canSeeAll && ($employeeId === '' || trim((string) ($row['id_funcionario'] ?? '')) !== $employeeId)) throw new CommercialSignAccessDenied('Solo puedes cerrar las solicitudes de tus inmuebles.');
    if (trim((string) ($row['estado'] ?? '')) !== self::PENDING) throw new \InvalidArgumentException('La solicitud #' . $id . ' ya fue atendida.');
    $this->db->update($this->db->table(self::TABLE), $this->only(['estado' => self::CLOSED, 'respuesta' => $answer, 'fecha_actualizacion' => time(), 'id_empleado_atendio' => $employeeId, 'cct_modified' => date('Y-m-d H:i:s')]), ['_ID' => $id]);
    $this->notifyClosed($row, $answer);
    return ['id' => $id, 'message' => 'Solicitud #' . $id . ' cerrada. Le enviamos la respuesta al propietario.'];
  }

  /** @param array<string,mixed> $row */
  private function notifyClosed(array $row, string $answer): void
  {
    $owner = ctype_digit(trim((string) ($row['id_propietario'] ?? ''))) ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_propietarios') . '` WHERE `_ID` = ?', [(int) $row['id_propietario']]) : null;
    $email = trim((string) ($owner['correo'] ?? ''));
    if ($owner === null || (int) ($owner['bloqueo_email'] ?? 0) === 1 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) return;
    $e = static fn(string $value): string => EmailTemplate::e($value);
    $p = static fn(string $html): string => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#061d49;text-align:center;">' . $html . '</p>';
    $consultant = $this->db->getRow('SELECT nombre, correo, celular FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(id_empleado) = ? LIMIT 1', [trim((string) ($row['id_funcionario'] ?? ''))]) ?? [];
    $line = \SCM\Commercial\Calls\CommercialCallsNotifier::contactLine(['nombre_empleado' => (string) ($consultant['nombre'] ?? ''), 'correo_empleado' => (string) ($consultant['correo'] ?? ''), 'celular_empleado' => (string) ($consultant['celular'] ?? '')]);
    $code = trim((string) ($row['id_inmueble'] ?? ''));
    $label = self::TYPES[self::type($row)];
    $body = $p('Respondimos su solicitud de <b>' . $e(mb_strtolower($label, 'UTF-8')) . '</b> del inmueble <b>#' . $e($code) . '</b>.')
      . $p($e($answer))
      . ($line !== '' ? $p('<b>Su consultor/a asignado es</b> ' . $e($line) . '.') : '')
      . $p('En su <b>menú de propietario</b> puede ver sus solicitudes y la información de sus inmuebles.')
      . $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
    $html = str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render('Apreciado/a ' . trim((string) ($owner['nombre'] ?? '')), $body . '<div style="text-align:center;">' . EmailTemplate::buttons([['url' => CommercialPropertyOwnerService::OWNER_PORTAL, 'label' => 'Entrar a mi menú de propietario']]) . '</div>'));
    try {
      ($this->enqueue)($email, 'Respuesta a su solicitud · inmueble #' . $code, $html, ['source_module' => 'inmuebles', 'provider' => 'email_smtp', 'dedupe_key' => 'solicitud-propietario:' . (int) $row['_ID'] . ':cerrada']);
    } catch (\Throwable $exception) {
      error_log('[solicitudes-propietario] ' . $exception->getMessage());
    }
  }

  /** @return array{0:string,1:list<string>} Sin alcance de equipo, solo los inmuebles de la persona (por id_empleado). */
  private function scope(bool $canSeeAll): array
  {
    if ($canSeeAll) return ['', []];
    $employeeId = trim(Auth::employeeId());
    return $employeeId === '' ? ['1 = 0', []] : ['TRIM(s.`id_funcionario`) = ?', [$employeeId]];
  }

  /** @param array<string,mixed> $values @return array<string,mixed> Solo las columnas que existen. */
  private function only(array $values): array
  {
    return array_intersect_key($values, array_flip($this->columns()));
  }

  private function has(string $column): bool
  {
    return in_array($column, $this->columns(), true);
  }

  /** @return list<string> */
  private function columns(): array
  {
    if ($this->columns === null) {
      $table = $this->db->table(self::TABLE);
      try {
        $this->columns = array_map('strval', $this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
          ? array_column($this->db->getResults('PRAGMA table_info(`' . $table . '`)'), 'name')
          : $this->db->getCol('SHOW COLUMNS FROM `' . $table . '`'));
      } catch (\Throwable) {
        $this->columns = [];
      }
    }
    return $this->columns;
  }
}
