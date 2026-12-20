<?php

declare(strict_types=1);

namespace SCM\Precaptacion;

use SCM\Commercial\CommercialTaskReasons;
use SCM\Core\App;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;

final class Workflow
{
    private array $processes = [];
    /** @var array<string,string>|null */
    private ?array $jetFields = null;
    public const LABELS = ['por_llamar'=>'Por llamar','no_contesto'=>'No contestó','contactado'=>'Contactado',
        'seguimiento'=>'En seguimiento','pendiente_tarea'=>'Pendiente de crear tarea','cerrada'=>'Cerrada','convertida'=>'Convertida a tarea'];
    /** REASONS[0] lo pone el sistema al tercer intento; los motivos que se eligen salen de Configuración (reasons()). */
    public const REASONS = ['Sin contacto: 3 intentos agotados','No interesado','Teléfono inválido','Duplicada','Sin información','Otro'];
    /** Depuración de años anteriores: lo abierto registrado antes de esta fecha se cierra como no efectivo. */
    public const CUTOFF = '2026-01-01';
    public const OLD_REASON = 'No efectiva: registro anterior a 2026';

    /**
     * Motivos para cerrar una precaptación contactada que no merece tarea: los de Configuración › Actividades comerciales ›
     * Motivos (CommercialTaskReasons, lista «precaptacion»). REASONS[0] no se elige: lo pone el sistema al tercer intento.
     * @return list<string>
     */
    public static function reasons(): array
    {
        $settings = self::settings();
        $reasons = $settings !== null ? CommercialTaskReasons::options($settings, 'precaptacion') : CommercialTaskReasons::DEFAULTS['precaptacion'];
        return array_values(array_filter($reasons, static fn(string $reason): bool => $reason !== self::REASONS[0]));
    }

    /** La del módulo (Module::init) o, si no se inició, la del panel. */
    private static function settings(): ?Settings
    {
        if (Module::settings() !== null) return Module::settings();
        try {
            return App::settings();
        } catch (\RuntimeException) {
            return null;
        }
    }

    public function __construct(private Database $db, private ManagementHistory $history)
    {
        $table = $this->table();
        $mysql = $db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
        $db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$table}` (
            precaptacion_id BIGINT PRIMARY KEY, responsible_id VARCHAR(80) NOT NULL,
            status VARCHAR(30) NOT NULL, cycle INTEGER NOT NULL DEFAULT 1,
            attempts INTEGER NOT NULL DEFAULT 0, unanswered INTEGER NOT NULL DEFAULT 0,
            closure_reason TEXT NULL, task_id BIGINT NULL, updated_at VARCHAR(19) NOT NULL
        )" . ($mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ''));
        $this->migrateReportColumns();
    }

    /** @var \WeakMap<\PDO,array<string,bool>>|null Bases ya revisadas en esta petición (por conexión y tabla). */
    private static ?\WeakMap $migrated = null;

    /**
     * Para informes: quién logró el primer contacto y cuándo (contacted_by/contacted_at), y quién creó la tarea y cuándo
     * (converted_by/converted_at). Quien contacta puede ser otra persona distinta de quien registró la precaptación.
     * Al agregar las columnas, el primer contacto de lo que ya existía se completa desde el historial de llamadas.
     */
    private function migrateReportColumns(): void
    {
        $table = $this->table();
        self::$migrated ??= new \WeakMap();
        $pdo = $this->db->pdo();
        $seen = self::$migrated[$pdo] ?? [];
        if (isset($seen[$table])) return;
        self::$migrated[$pdo] = $seen + [$table => true];
        $columns = (new DatabaseAdapter($this->db))->get_col('DESCRIBE ' . $table);
        $added = false;
        foreach (['contacted_by' => 'VARCHAR(80) NULL', 'contacted_at' => 'VARCHAR(19) NULL', 'converted_by' => 'VARCHAR(80) NULL', 'converted_at' => 'VARCHAR(19) NULL'] as $column => $type) {
            if (in_array($column, $columns, true)) continue;
            try { $this->db->pdo()->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$type}"); $added = true; }
            catch (\PDOException $exception) {
                // Otra petición pudo agregarla al mismo tiempo.
                if (!in_array($column, (new DatabaseAdapter($this->db))->get_col('DESCRIBE ' . $table), true)) throw $exception;
            }
        }
        if ($added) $this->backfillContacts();
        $this->syncJetFields();
    }

    /** Completa el primer contacto desde el historial (la primera llamada en que la persona contestó). */
    public function backfillContacts(): void
    {
        $table = $this->table();
        $first = static fn(string $field, string $history): string => "(SELECT g.`{$field}` FROM `{$history}` g WHERE g.precaptacion_id = `{$table}`.precaptacion_id AND g.event_type = 'llamada' AND g.outcome = 'contactado' ORDER BY g.id ASC LIMIT 1)";
        $history = $this->history->table();
        $this->db->pdo()->exec("UPDATE `{$table}` SET contacted_by = " . $first('employee_id', $history) . ', contacted_at = ' . $first('recorded_at', $history) . ' WHERE contacted_by IS NULL');
    }

    public function table(): string { return $this->db->table('scm_precaptacion_proceso'); }
    public function get(int $id): ?array
    {
        if (!array_key_exists($id, $this->processes)) $this->processes[$id] = $this->db->getRow('SELECT * FROM `' . $this->table() . '` WHERE precaptacion_id = ?', [$id]);
        return $this->processes[$id];
    }
    /** El responsable del proceso; si quedó vacío, quien registró la precaptación. */
    public function responsible(array $row): string
    {
        foreach ([$this->get((int) ($row['_ID'] ?? 0))['responsible_id'] ?? '', $row['id_empleado'] ?? '', $row['cct_author_id'] ?? ''] as $candidate) {
            if (trim((string) $candidate) !== '') return trim((string) $candidate);
        }
        return '';
    }
    public function expression(string $table, string $field): string
    {
        if (!in_array($field, ['status','responsible_id'], true)) throw new \InvalidArgumentException('Campo de proceso inválido.');
        return '(SELECT p.`' . $field . '` FROM `' . $this->table() . '` p WHERE p.precaptacion_id = `' . $table . '`._ID)';
    }

    public function ensure(array $row): array
    {
        $id = (int) $row['_ID'];
        $process = $this->get($id);
        if ($process) return $process;
        $process = ['precaptacion_id'=>$id,'responsible_id'=>$this->responsible($row),
            'status'=>$this->status($row),'cycle'=>1,'attempts'=>0,'unanswered'=>0,'closure_reason'=>null,'task_id'=>null,'updated_at'=>date('Y-m-d H:i:s')];
        $this->db->insert($this->table(), $process);
        $this->processes[$id] = $process;
        return $process;
    }

    public function apply(array $row, array $input): array
    {
        $p = $this->ensure($row);
        if (in_array($p['status'], ['cerrada','convertida'], true)) throw new \InvalidArgumentException('El registro está cerrado. Un administrador debe reabrirlo antes de registrar llamadas.');
        $event = (string) ($input['tipo_gestion'] ?? '');
        if (!in_array($event, ['llamada','administrativa'], true)) throw new \InvalidArgumentException('Indica si realizaste una llamada o una gestión administrativa.');
        if ($event === 'administrativa' && ($input['resultado_contacto'] ?? '') !== 'por_llamar') throw new \InvalidArgumentException('Una gestión administrativa no puede confirmar una llamada.');
        $outcome = (string) ($input['resultado_contacto'] ?? '');
        if ($event === 'llamada' && $outcome === 'por_llamar') throw new \InvalidArgumentException('Selecciona el resultado de la llamada realizada.');
        if (trim((string) ($input['resultado'] ?? '')) === '') throw new \InvalidArgumentException('Describe el resultado de la gestión.');
        // Only actual calls consume attempts. The counter restarts after an answered call.
        $p['attempts'] = (int) $p['attempts'] + ($event === 'llamada' ? 1 : 0);
        $p['unanswered'] = $event === 'llamada' ? ($outcome === 'no_contesto' ? (int) $p['unanswered'] + 1 : 0) : (int) $p['unanswered'];
        $third = $event === 'llamada' && $outcome === 'no_contesto' && $p['unanswered'] >= 3;
        if ($third) {
            $input['merece_ticket'] = 'No'; $input['proximo_contacto'] = '';
        } elseif ($event === 'llamada' && $outcome === 'no_contesto') {
            $input['merece_ticket'] = 'Seguir llamando';
        }
        $data = $event === 'administrativa' ? ['outcome'=>'por_llamar','state'=>$p['status'],'merit'=>'','next_contact_at'=>null] : $this->history->validate($input);
        if ($event === 'administrativa') {
            // Editing contact information preserves the current call result and appointment.
            $latest = $this->history->latest((int) $row['_ID']);
            if ($latest) { $data['outcome'] = $latest['outcome']; $data['next_contact_at'] = $latest['next_contact_at']; $data['merit'] = $latest['merit']; }
            $data['state'] = $p['status'];
        } elseif ($third) {
            $data['state'] = 'cerrada'; $p['closure_reason'] = self::REASONS[0];
        } elseif ($data['merit'] === 'Si') {
            $data['state'] = 'pendiente_tarea';
        } elseif ($data['merit'] === 'No') {
            $reason = trim((string) ($input['motivo_cierre'] ?? ''));
            if (!in_array($reason, self::reasons(), true)) throw new \InvalidArgumentException('Selecciona el motivo de cierre.');
            // Con «Otro», el motivo escrito (hasta cinco palabras), limpio y, si es nuevo, agregado a la lista.
            $settings = self::settings();
            if ($settings !== null) $reason = CommercialTaskReasons::resolveOther($settings, 'precaptacion', $reason, $input['motivo_otro'] ?? '', self::reasons(), Auth::userId());
            $p['closure_reason'] = $reason; $data['state'] = 'cerrada';
        }
        $p['status'] = $data['state'];
        // Primer contacto logrado: queda a nombre de quien hizo esa llamada (para informes), aunque no sea quien la registró.
        if ($event === 'llamada' && $outcome === 'contactado' && trim((string) ($p['contacted_by'] ?? '')) === '') {
            $p['contacted_by'] = Auth::employeeId(); $p['contacted_at'] = date('Y-m-d H:i:s');
        }
        $this->save($p);
        $this->history->record((int) $row['_ID'], $data + ['event_type'=>$event,'cycle'=>(int) $p['cycle'],'attempt_number'=>(int) $p['unanswered']], $input);
        return $data;
    }

    /** Razón que queda en la precaptación mientras sigue en gestión (los informes la excluyen: no es un resultado). */
    public const REASON_IN_PROGRESS = 'En proceso';
    public const REASON_NO_ANSWER = 'No contestó';

    /**
     * La razón de la precaptación (`razones`, la que leen los informes de Reportes gerenciales) sale del resultado de la
     * gestión, no de una lista aparte: así nunca contradice lo que se respondió. Cerrada → su motivo de cierre; no contestó
     * → «No contestó»; contestó y sigue (tarea por crear o seguir llamando) → «En proceso». Actualizar datos la conserva.
     * @param array{state:string,outcome:string} $management Lo que devolvió apply().
     */
    public static function reasonFor(string $event, array $management, ?string $closureReason, string $current): string
    {
        if ($event === 'administrativa') return $current;
        if ($management['state'] === 'cerrada' && trim((string) $closureReason) !== '') return trim((string) $closureReason);
        return $management['outcome'] === 'no_contesto' ? self::REASON_NO_ANSWER : self::REASON_IN_PROGRESS;
    }

    public function administrative(array $row, string $action, string $reason, ?string $responsible = null): void
    {
        if (trim($reason) === '') throw new \InvalidArgumentException('Indica el motivo de la acción.');
        $p = $this->ensure($row);
        if ($p['status'] === 'convertida') throw new \InvalidArgumentException('Gestiona el registro desde su tarea vinculada.');
        if ($action === 'reabrir') {
            if ($p['status'] !== 'cerrada') throw new \InvalidArgumentException('Solo puedes reabrir un registro cerrado.');
            $p['cycle'] = (int) $p['cycle'] + 1; $p['attempts'] = 0; $p['unanswered'] = 0;
            $p['status'] = 'por_llamar'; $p['closure_reason'] = null;
        } elseif ($action === 'asignar') {
            $p['responsible_id'] = $responsible;
        } else {
            $p['status'] = 'cerrada'; $p['closure_reason'] = $reason;
        }
        $latest = $this->history->latest((int) $row['_ID']);
        $this->save($p);
        $this->history->record((int) $row['_ID'], ['outcome'=>$action === 'reabrir' ? 'por_llamar' : ($latest['outcome'] ?? 'por_llamar'),
            'state'=>$p['status'],'merit'=>$action === 'reabrir' ? '' : ($latest['merit'] ?? ''),
            'next_contact_at'=>$action === 'asignar' && $p['status'] !== 'cerrada' ? ($latest['next_contact_at'] ?? null) : null,
            'event_type'=>$action,'cycle'=>(int) $p['cycle'],'attempt_number'=>(int) $p['unanswered']], ['resultado'=>$reason]);
    }

    public function converted(array $row, int $taskId): void
    {
        $p = $this->ensure($row); $p['status'] = 'convertida'; $p['task_id'] = $taskId;
        $p['converted_by'] = Auth::employeeId(); $p['converted_at'] = date('Y-m-d H:i:s');
        $this->save($p);
    }

    private function save(array $p): void
    {
        $id = $p['precaptacion_id']; unset($p['precaptacion_id']); $p['updated_at'] = date('Y-m-d H:i:s');
        $this->db->update($this->table(), $p, ['precaptacion_id'=>$id]);
        unset($this->processes[$id]);
        $this->mirror((int) $id, $p);
    }

    /**
     * Los mismos datos en la tabla de precaptaciones de JetEngine, para reportes: se escriben solo en los campos que ya
     * existan allí (se crean en JetEngine › Precaptaciones, no desde el código). Las fechas van como marca de tiempo, igual
     * que `fecha`.
     */
    public const JET_FIELDS = ['contacted_by'=>'contactado_por', 'contacted_at'=>'fecha_contactado', 'converted_by'=>'tarea_creada_por', 'converted_at'=>'fecha_tarea_creada'];

    /** @return array<string,string> Campo del proceso => columna de JetEngine que existe. */
    private function jetFields(): array
    {
        if ($this->jetFields !== null) return $this->jetFields;
        $columns = (new Repository($this->db))->columns('jet_cct_precaptaciones');
        return $this->jetFields = array_filter(self::JET_FIELDS, static fn(string $column): bool => in_array($column, $columns, true));
    }

    private static function jetValue(string $field, string $value): string
    {
        if (!str_ends_with($field, '_at') || $value === '') return $value;
        $time = strtotime($value);
        return $time === false ? '' : (string) $time;
    }

    private function mirror(int $id, array $p): void
    {
        $data = [];
        foreach ($this->jetFields() as $field => $column) {
            $value = trim((string) ($p[$field] ?? ''));
            if ($value !== '') $data[$column] = self::jetValue($field, $value);
        }
        if ($data !== []) $this->db->update($this->db->table('jet_cct_precaptaciones'), $data, ['_ID'=>$id]);
    }

    /** Completa en JetEngine lo que el proceso ya sabe y allá falta (p. ej. cuando los campos se crean después). */
    public function syncJetFields(): int
    {
        $fields = $this->jetFields();
        if ($fields === []) return 0;
        $jet = $this->db->table('jet_cct_precaptaciones');
        $missing = [];
        foreach (['contacted_by', 'converted_by'] as $field) {
            if (isset($fields[$field])) $missing[] = "(p.`{$field}` IS NOT NULL AND p.`{$field}` <> '' AND COALESCE(j.`{$fields[$field]}`, '') = '')";
        }
        if ($missing === []) return 0;
        $rows = $this->db->getResults('SELECT p.* FROM `' . $this->table() . "` p JOIN `{$jet}` j ON j._ID = p.precaptacion_id WHERE " . implode(' OR ', $missing));
        foreach ($rows as $row) $this->mirror((int) $row['precaptacion_id'], $row);
        return count($rows);
    }

    /** Historical responses classify the inbox but never manufacture attempt counts. */
    public function status(array $row): string
    {
        $normalize = static fn($value): string => strtr(mb_strtolower(trim((string) $value)), ['í'=>'i','ó'=>'o']);
        if (!empty($row['linked_task']) || in_array($normalize($row['tiene_ticket'] ?? ''), ['si','1','true'], true)
            || in_array($normalize($row['razones'] ?? ''), ['ticket creado','tarea creada'], true)) return 'convertida';
        foreach (['id_ticket_asignado','ticket_asignado','id_ticket','ticket','numero_de_ticket','url_ticket','url_ticket_precap'] as $field) {
            if (!in_array(trim((string) ($row[$field] ?? '')), ['', '0'], true)) return 'convertida';
        }
        if (!empty($row['process_status'])) return $row['process_status'];
        $history = array_key_exists('confirmed_state', $row) ? $row['confirmed_state'] : ($this->history->latest((int) ($row['_ID'] ?? 0))['state'] ?? null);
        if ($history) return $history === 'contactado' && $normalize($row['merece_ticket'] ?? '') === 'si' ? 'pendiente_tarea' : $history;
        foreach (['resultado','razones'] as $field) {
            if (preg_match('/^(no contest|no respon|buzon|sin respuesta)/', $normalize($row[$field] ?? ''))) return 'no_contesto';
        }
        $contacted = in_array($normalize($row['contactado'] ?? ''), ['si','1'], true);
        if (trim((string) ($row['resultado'] ?? '')) === '' && trim((string) ($row['razones'] ?? '')) === '' && !$contacted
            && preg_match('/^(no contest|no respon|buzon|sin respuesta)/', $normalize($row['observaciones'] ?? ''))) return 'no_contesto';
        if ($normalize($row['merece_ticket'] ?? '') === 'si') return 'pendiente_tarea';
        if ($normalize($row['merece_ticket'] ?? '') === 'seguir llamando') return 'seguimiento';
        if ($contacted) return 'contactado';
        foreach (['resultado','razones','seguimiento'] as $field) {
            if (!in_array($normalize($row[$field] ?? ''), ['', 'no','0'], true)) return 'seguimiento';
        }
        return 'por_llamar';
    }

    public function summary(string $employee = ''): array
    {
        $s = $this->scan($employee);
        if (empty($s['available'])) return $s;
        usort($s['items'], static fn(array $a, array $b): int => [$b['overdue'], $a['next'] ?: '9999'] <=> [$a['overdue'], $b['next'] ?: '9999']);
        $s['items'] = array_slice($s['items'], 0, 10);
        return $s;
    }

    /** Llamadas de precaptación con próxima fecha de contacto programada (para el calendario comercial). */
    public function contactAgenda(string $employee = ''): array
    {
        $s = $this->scan($employee);
        if (empty($s['available'])) return [];
        return array_values(array_filter($s['items'], static fn(array $item): bool => $item['next'] !== ''));
    }

    /** Como responsible(), pero con el responsable del proceso que ya trae la fila del resumen. */
    private function rowResponsible(array $row): string
    {
        foreach ([$row['responsible_id'] ?? '', $row['id_empleado'] ?? '', $row['cct_author_id'] ?? ''] as $candidate) {
            if (trim((string) $candidate) !== '') return trim((string) $candidate);
        }
        return '';
    }

    private function scan(string $employee): array
    {
        $table = $this->db->table('jet_cct_precaptaciones');
        $adapter = new DatabaseAdapter($this->db);
        if (!$adapter->get_var($adapter->prepare('SHOW TABLES LIKE %s', $table))) return ['available'=>false];
        // El alcance personal se filtra en PHP: un COALESCE entre la tabla del proceso y la de JetEngine falla en MySQL si sus cotejamientos difieren.
        $columns = $adapter->get_col('DESCRIBE ' . $table);
        $ids = [];
        foreach (['id_ticket_asignado','ticket_asignado','id_ticket','ticket','numero_de_ticket'] as $field) if (in_array($field, $columns, true)) $ids[] = "NULLIF(NULLIF(p.`{$field}`, ''), '0')";
        $taskId = 'COALESCE(' . implode(', ', array_merge(['w.task_id'], $ids, ['0'])) . ')';
        $rows = $this->db->getResults('SELECT p.*, w.status AS process_status, w.responsible_id, w.unanswered, g.state AS confirmed_state, g.next_contact_at, t._ID AS linked_task FROM `' . $table . '` p LEFT JOIN `' . $this->table() . '` w ON w.precaptacion_id = p._ID LEFT JOIN `' . $this->history->table() . '` g ON g.id = (SELECT MAX(h.id) FROM `' . $this->history->table() . '` h WHERE h.precaptacion_id = p._ID) LEFT JOIN `' . $this->db->table('jet_cct_tickets') . '` t ON t._ID = ' . $taskId);
        if ($employee !== '') $rows = array_values(array_filter($rows, fn(array $row): bool => $this->rowResponsible($row) === $employee));
        $names = [];
        foreach ($this->db->getResults('SELECT id_empleado, nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '`') as $actor) $names[(string) $actor['id_empleado']] = (string) $actor['nombre'];
        $s = array_fill_keys(['total','por_llamar','sin_respuesta','vencidas','hoy','por_vencer','seguimiento','pendiente_tarea','cerradas','convertidas'], 0);
        $s['available'] = true; $s['scope'] = $employee === '' ? 'global' : 'personal';
        $s['items'] = []; $s['advisors'] = []; $s['pendientes'] = 0;
        foreach ($rows as $row) {
            $s['total']++;
            $status = $this->status($row);
            if ($status === 'cerrada') { $s['cerradas']++; continue; }
            if ($status === 'convertida') { $s['convertidas']++; continue; }
            $kind = ['por_llamar'=>'por_llamar','no_contesto'=>'sin_respuesta','seguimiento'=>'seguimiento','pendiente_tarea'=>'pendiente_tarea'][$status] ?? '';
            if ($kind) $s[$kind]++;
            $next = (string) ($row['next_contact_at'] ?? '');
            $due = '';
            if ($next !== '') {
                if ($next <= date('Y-m-d H:i:s')) { $s['vencidas']++; $due = 'vencidas'; }
                else {
                    if (substr($next, 0, 10) === date('Y-m-d')) { $s['hoy']++; $due = 'hoy'; }
                    if (strtotime($next) <= time() + 86400) { $s['por_vencer']++; $due = $due ?: 'por_vencer'; }
                }
            }
            if ($kind || $next !== '') {
                $s['pendientes']++;
                $owner = (string) ($row['responsible_id'] ?: $row['id_empleado']);
                $name = $names[$owner] ?? $owner;
                $s['advisors'][$owner] ??= ['name'=>$name,'pending'=>0,'overdue'=>0];
                $s['advisors'][$owner]['pending']++; $s['advisors'][$owner]['overdue'] += $due === 'vencidas' ? 1 : 0;
                $s['items'][] = ['id'=>(int) $row['_ID'],'contact'=>(string) ($row['contacto'] ?? ''),'phone'=>(string) ($row['celular'] ?? ''),'status'=>self::LABELS[$status] ?? $status,'next'=>$next,'owner'=>$name,'owner_id'=>$owner,'overdue'=>$due === 'vencidas'];
            }
        }
        return $s;
    }

    public function task(array $row): ?array
    {
        $id = (int) ($this->get((int) $row['_ID'])['task_id'] ?? 0);
        foreach (['id_ticket_asignado','ticket_asignado','id_ticket','ticket','numero_de_ticket'] as $field) if (!$id) $id = (int) ($row[$field] ?? 0);
        return $id > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE _ID = ?', [$id]) : null;
    }
}
