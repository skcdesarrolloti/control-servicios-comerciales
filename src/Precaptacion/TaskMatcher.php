<?php

declare(strict_types=1);

namespace SCM\Precaptacion;

use SCM\Core\Database;

/**
 * Tareas de captación hechas por fuera de la precaptación (normalmente desde Llamadas) con el mismo celular o correo de
 * una precaptación registrada antes: esa precaptación sí terminó en tarea, así que se vincula y queda «Convertida a
 * tarea» (con su entrada en el historial). Sin esto la conversión de Precaptaciones se ve más baja de lo que es.
 *
 * Cada tarea se vincula a una sola precaptación: la más reciente registrada antes de la tarea. Las tareas anteriores a la
 * precaptación no cuentan (la precaptación llegó tarde: era un contacto que ya se estaba gestionando).
 */
final class TaskMatcher
{
    private const TASK_FIELDS = ['id_ticket_asignado', 'ticket_asignado', 'id_ticket', 'ticket', 'numero_de_ticket'];

    private Repository $columns;

    public function __construct(private Database $db)
    {
        $this->columns = new Repository($db);
    }

    /** Celular comparable: los últimos 10 dígitos (con o sin indicativo), o el número completo si es corto; '' si no sirve. */
    public static function phoneKey(string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);
        if (strlen($digits) < 7) return '';
        return strlen($digits) >= 10 ? substr($digits, -10) : $digits;
    }

    public static function emailKey(string $email): string
    {
        $email = mb_strtolower(trim($email), 'UTF-8');
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    }

    private static function time(mixed $raw): int
    {
        $raw = trim((string) $raw);
        if ($raw === '' || $raw === '0') return 0;
        if (ctype_digit($raw)) return (int) $raw;
        $time = strtotime($raw);
        return $time === false ? 0 : $time;
    }

    /** Minúsculas y sin tildes (sin depender de Compatibility.php, que Llamadas no carga). */
    private static function normalize(string $text): string
    {
        return strtr(mb_strtolower(trim($text), 'UTF-8'), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
    }

    private static function isCaptacion(string $topic): bool
    {
        return self::normalize($topic) === 'captacion';
    }

    /**
     * Precaptaciones sin tarea que ya tienen una tarea de captación con su celular o correo.
     * @return list<array{precaptacion:int,task:int,by:string}>
     */
    public function matches(?int $onlyTask = null): array
    {
        $precapColumns = $this->columns->columns('jet_cct_precaptaciones');
        $taskColumns = $this->columns->columns('jet_cct_tickets');
        if ($precapColumns === [] || $taskColumns === [] || !in_array('tema_ayuda', $taskColumns, true)) return [];
        $workflow = $this->db->table('scm_precaptacion_proceso');

        // Tareas ya vinculadas a alguna precaptación: no se vuelven a usar.
        $used = [];
        $process = [];
        foreach ($this->db->getResults('SELECT precaptacion_id, status, task_id FROM `' . $workflow . '`') as $row) {
            $process[(int) $row['precaptacion_id']] = (string) $row['status'];
            if ((int) ($row['task_id'] ?? 0) > 0) $used[(int) $row['task_id']] = true;
        }
        $index = ['phone' => [], 'email' => []];
        foreach ($this->db->getResults('SELECT * FROM `' . $this->db->table('jet_cct_precaptaciones') . '`') as $row) {
            $id = (int) $row['_ID'];
            $linked = 0;
            foreach (self::TASK_FIELDS as $field) if ($linked === 0 && in_array($field, $precapColumns, true)) $linked = (int) ($row[$field] ?? 0);
            if ($linked > 0) { $used[$linked] = true; continue; }
            $flag = self::normalize((string) ($row['tiene_ticket'] ?? ''));
            $reason = self::normalize((string) ($row['razones'] ?? ''));
            if (in_array($flag, ['si', '1', 'true'], true) || in_array($reason, ['ticket creado', 'tarea creada'], true) || ($process[$id] ?? '') === 'convertida') continue;
            $entry = ['id' => $id, 'time' => self::time($row['fecha'] ?? ($row['cct_created'] ?? ''))];
            foreach (array_unique(array_filter([self::phoneKey((string) ($row['celular'] ?? '')), self::phoneKey((string) ($row['telefono'] ?? ''))])) as $key) $index['phone'][$key][] = $entry;
            if (($key = self::emailKey((string) ($row['correo'] ?? ''))) !== '') $index['email'][$key][] = $entry;
        }

        $sql = 'SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '`' . ($onlyTask !== null ? ' WHERE _ID = ?' : '') . ' ORDER BY _ID ASC';
        $taken = [];
        $out = [];
        foreach ($this->db->getResults($sql, $onlyTask !== null ? [$onlyTask] : []) as $task) {
            $taskId = (int) $task['_ID'];
            if (isset($used[$taskId]) || !self::isCaptacion((string) ($task['tema_ayuda'] ?? ''))) continue;
            $taskTime = self::time($task['fecha'] ?? '') ?: self::time($task['cct_created'] ?? '');
            $best = null;
            foreach (['phone' => self::phoneKey((string) ($task['celular_solicitante'] ?? '')), 'email' => self::emailKey((string) ($task['correo_solicitante'] ?? ''))] as $by => $key) {
                foreach ($key === '' ? [] : ($index[$by][$key] ?? []) as $entry) {
                    if (isset($taken[$entry['id']]) || ($taskTime > 0 && $entry['time'] > $taskTime)) continue;
                    if ($best === null || $entry['time'] > $best['time']) $best = $entry + ['by' => $by === 'phone' ? 'celular' : 'correo'];
                }
            }
            if ($best === null) continue;
            $taken[$best['id']] = true;
            $out[] = ['precaptacion' => $best['id'], 'task' => $taskId, 'by' => $best['by']];
        }
        return $out;
    }

    /** Vincula la precaptación con la tarea: queda convertida, con la tarea en sus campos y la razón en el historial. */
    public function link(array $match): void
    {
        $table = $this->db->table('jet_cct_precaptaciones');
        $row = $this->db->getRow('SELECT * FROM `' . $table . '` WHERE _ID = ?', [(int) $match['precaptacion']]);
        if ($row === null) return;
        $taskId = (int) $match['task'];
        $columns = $this->columns->columns('jet_cct_precaptaciones');
        $data = array_fill_keys(self::TASK_FIELDS, (string) $taskId) + ['tiene_ticket' => 'Si', 'razones' => 'Tarea creada'];
        $data = array_intersect_key($data, array_flip($columns));
        if ($data !== []) $this->db->update($table, $data, ['_ID' => (int) $row['_ID']]);
        $history = new ManagementHistory($this->db);
        $workflow = new Workflow($this->db, $history);
        $workflow->converted($row, $taskId);
        $process = $workflow->get((int) $row['_ID']) ?? [];
        $history->record((int) $row['_ID'], ['outcome' => 'contactado', 'state' => 'convertida', 'merit' => 'Si', 'next_contact_at' => null,
            'event_type' => 'vinculada', 'cycle' => (int) ($process['cycle'] ?? 1), 'attempt_number' => 0],
            ['resultado' => 'La tarea de captación #' . $taskId . ' se creó por fuera de la precaptación (desde Llamadas) con el mismo ' . $match['by'] . '. Se vincula para que cuente como convertida.']);
    }

    /** @return array{linked:int,remaining:int} */
    public function linkAll(int $limit = 200): array
    {
        $matches = $this->matches();
        $batch = array_slice($matches, 0, max(1, $limit));
        foreach ($batch as $match) $this->link($match);
        return ['linked' => count($batch), 'remaining' => count($matches) - count($batch)];
    }

    /** Al crear una tarea de captación (Llamadas): si una precaptación tenía ese celular o correo, se vincula de una vez. */
    public function linkTask(int $taskId): int
    {
        $matches = $this->matches($taskId);
        foreach ($matches as $match) $this->link($match);
        return (int) ($matches[0]['precaptacion'] ?? 0);
    }
}
