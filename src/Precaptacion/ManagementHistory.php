<?php

declare(strict_types=1);

namespace SCM\Precaptacion;

use SCM\Core\Auth;
use SCM\Core\Database;

/** Explicit outcomes are kept separately from the shared JetEngine CCT. */
final class ManagementHistory
{
    private array $latest = [];
    public function __construct(private Database $db)
    {
        $table = $this->table();
        $sqlite = $db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $identity = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $index = $sqlite ? '' : ', INDEX precap_latest (precaptacion_id, id)';
        $db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$table}` (
            id {$identity}, precaptacion_id BIGINT NOT NULL, employee_id VARCHAR(80) NOT NULL,
            outcome VARCHAR(30) NOT NULL, state VARCHAR(30) NOT NULL, merit VARCHAR(30) NOT NULL,
            reason TEXT NOT NULL, result TEXT NOT NULL, recorded_at VARCHAR(19) NOT NULL,
            next_contact_at VARCHAR(19) NULL {$index}
        )" . ($sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'));
        if ($sqlite) $db->pdo()->exec("CREATE INDEX IF NOT EXISTS precap_latest ON `{$table}` (precaptacion_id, id)");
        $columns = (new DatabaseAdapter($db))->get_col('DESCRIBE ' . $table);
        foreach (['event_type'=>"VARCHAR(30) NOT NULL DEFAULT 'historica'",'cycle'=>'INTEGER NOT NULL DEFAULT 0','attempt_number'=>'INTEGER NOT NULL DEFAULT 0'] as $column => $type) {
            if (!in_array($column, $columns, true)) {
                try { $db->pdo()->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$type}"); }
                catch (\PDOException $exception) {
                    // Another request may have completed the same additive migration.
                    if (!in_array($column, (new DatabaseAdapter($db))->get_col('DESCRIBE ' . $table), true)) throw $exception;
                }
            }
        }
    }

    public function table(): string { return $this->db->table('scm_precaptacion_gestiones'); }

    public function latest(int $id): ?array
    {
        if (!array_key_exists($id, $this->latest)) $this->latest[$id] = $this->db->getRow('SELECT * FROM `' . $this->table() . '` WHERE precaptacion_id = ? ORDER BY id DESC LIMIT 1', [$id]);
        return $this->latest[$id];
    }

    /**
     * Quién llamó: la última llamada registrada y la última en que la persona contestó (cada gestión guarda su employee_id,
     * que puede ser distinto de quien registró la precaptación).
     * @return array{contact:?array<string,mixed>,call:?array<string,mixed>}
     */
    public function callers(int $id): array
    {
        $table = '`' . $this->table() . '`';
        return [
            'contact' => $this->db->getRow("SELECT employee_id, recorded_at FROM {$table} WHERE precaptacion_id = ? AND event_type = 'llamada' AND outcome = 'contactado' ORDER BY id DESC LIMIT 1", [$id]),
            'call' => $this->db->getRow("SELECT employee_id, recorded_at, outcome FROM {$table} WHERE precaptacion_id = ? AND event_type = 'llamada' ORDER BY id DESC LIMIT 1", [$id]),
        ];
    }

    public function entries(int $id): array
    {
        return $this->db->getResults('SELECT * FROM `' . $this->table() . '` WHERE precaptacion_id = ? ORDER BY id DESC', [$id]);
    }

    public function expression(string $sourceTable, string $field): string
    {
        if (!in_array($field, ['state','next_contact_at'], true)) throw new \InvalidArgumentException('Campo de gestión inválido.');
        return '(SELECT g.`' . $field . '` FROM `' . $this->table() . '` g WHERE g.precaptacion_id = `' . $sourceTable . '`._ID ORDER BY g.id DESC LIMIT 1)';
    }

    /** Tope de la próxima llamada: más allá casi siempre es un año mal escrito. */
    public const NEXT_CALL_MAX = '+1 year';

    /**
     * Fecha de la próxima llamada lista para guardar. El mensaje dice qué quedó mal, sobre todo el año (se escribe «206» y el
     * campo guarda 0206), que a simple vista no se nota.
     */
    public static function nextCall(string $next, \DateTimeImmutable $now): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $next);
        if (!$date || $date->format('Y-m-d\TH:i') !== $next) throw new \InvalidArgumentException('La fecha de la próxima llamada no es válida. Elígela de nuevo en el calendario.');
        $year = (int) $date->format('Y');
        if ($year < (int) $now->format('Y') || $date > $now->modify(self::NEXT_CALL_MAX)) {
            throw new \InvalidArgumentException('Revisa el año de la próxima llamada: quedó ' . $date->format('d/m/Y') . ' y estamos en ' . $now->format('Y') . '. Puede ser hasta dentro de un año.');
        }
        if ($date <= $now) throw new \InvalidArgumentException('La próxima llamada quedó para el ' . $date->format('d/m/Y') . ' a las ' . strtr($date->format('g:i a'), ['am'=>'a. m.', 'pm'=>'p. m.']) . ', que ya pasó. Pon una fecha y hora que no hayan pasado.');
        return $date->format('Y-m-d H:i:s');
    }

    public function validate(array $input): array
    {
        $outcome = (string) ($input['resultado_contacto'] ?? '');
        if (!in_array($outcome, ['contactado','no_contesto','por_llamar'], true)) throw new \InvalidArgumentException('Selecciona el resultado real del contacto.');
        $merit = (string) ($input['merece_ticket'] ?? '');
        if ($merit === 'Si' && $outcome !== 'contactado') throw new \InvalidArgumentException('Confirma el contacto antes de crear una tarea.');
        $next = trim((string) ($input['proximo_contacto'] ?? ''));
        if ($merit === 'Seguir llamando' && $next === '') throw new \InvalidArgumentException('Programa la próxima llamada para continuar el seguimiento.');
        // La fecha solo cuenta si se sigue llamando: con «No avanza» o «Merece tarea» una fecha vieja no debe impedir guardar.
        if ($merit === 'Seguir llamando') $next = self::nextCall($next, new \DateTimeImmutable());
        return ['outcome'=>$outcome,'state'=>$outcome === 'contactado' && $merit === 'Seguir llamando' ? 'seguimiento' : $outcome,
            'merit'=>$merit,'next_contact_at'=>$merit === 'Seguir llamando' ? $next : null];
    }

    public function record(int $id, array $data, array $input): void
    {
        $this->db->insert($this->table(), $data + ['precaptacion_id'=>$id,'employee_id'=>Auth::employeeId(),
            'reason'=>(string) ($input['razones'] ?? ''),'result'=>(string) ($input['resultado'] ?? ''),
            'recorded_at'=>date('Y-m-d H:i:s')]);
        unset($this->latest[$id]);
    }
}
