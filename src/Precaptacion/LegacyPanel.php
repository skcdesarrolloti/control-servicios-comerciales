<?php
/**
 * Adapted from the supplied Precaptaciones WordPress plugin.
 * Description: filtros, listados y resultado de precaptaciones de SuCasa Inmobiliaria.
 * Version: 1.0.0
 * Author: SuCasa Inmobiliaria
 */

namespace SCM\Precaptacion;

final class LegacyPanel
{
    private const VERSION = '1.0.0';

    /** @var array<string, array<int, string>> */
    private static $schema_cache = [];

    /** @var bool */
    private static $assets_printed = false;

    /**
     * Uso:
     * [precaptaciones modo="mis"]
     * [precaptaciones modo="control"]
     */
    public static function render_shortcode($atts = []): string
    {
        $atts = shortcode_atts(
            [
                'modo' => 'mis',
                'por_pagina' => 10,
                'url_formulario' => '',
                'clase' => '',
                // Filtros de la dirección (precaptaciones_estado_contacto, precaptaciones_agenda…): los enlaces de Inicio abren ya filtrado.
                'filtros' => [],
            ],
            $atts,
            'precaptaciones'
        );

        return self::render_panel($atts);
    }

    public static function render_mis_shortcode($atts = []): string
    {
        $atts = shortcode_atts(
            [
                'modo' => 'mis',
                'por_pagina' => 50,
                'url_formulario' => '',
                'clase' => '',
            ],
            $atts,
            'mis_precaptaciones'
        );

        return self::render_panel($atts);
    }

    public static function render_control_shortcode($atts = []): string
    {
        $atts = shortcode_atts(
            [
                'modo' => 'control',
                'por_pagina' => 50,
                'url_formulario' => '',
                'clase' => '',
            ],
            $atts,
            'control_precaptaciones'
        );

        return self::render_panel($atts);
    }

    private static function render_panel(array $atts): string
    {
        if (!is_user_logged_in()) {
            return '<div class="precaptaciones-alerta">Debes iniciar sesion para ver las precaptaciones.</div>';
        }

        global $wpdb;

        $table = self::table_name('jet_cct_precaptaciones');
        if (!self::table_exists($table)) {
            return '<div class="precaptaciones-alerta">No se encontro la tabla de precaptaciones.</div>';
        }

        $mode = sanitize_key((string) $atts['modo']);
        $is_control = in_array($mode, ['control', 'admin', 'administrador'], true);
        if ($is_control && !self::current_user_can_view_team()) {
            return '<div class="precaptaciones-alerta">No tienes permisos para ver el panel de control de precaptaciones.</div>';
        }

        $per_page = max(1, min(200, absint($atts['por_pagina'])));
        $filters = self::read_filters(is_array($atts['filtros'] ?? null) ? $atts['filtros'] : []);

        ob_start();
        self::print_assets();
        ?>
        <link rel="stylesheet" href="<?php echo esc_url(SCM_BASE_URL . '/assets/css/precaptacion.css?v=' . filemtime(dirname(__DIR__, 2) . '/public/assets/css/precaptacion.css')); ?>">
        <section
            class="precaptaciones w-full text-on-surface <?php echo esc_attr((string) $atts['clase']); ?>"
            data-precaptaciones-panel
            data-mode="<?php echo esc_attr($is_control ? 'control' : 'mis'); ?>"
            data-per-page="<?php echo esc_attr((string) $per_page); ?>"
            data-nonce="<?php echo esc_attr(wp_create_nonce('precaptaciones_filtrar')); ?>"
        >
            <?php
            // Encabezado como Inmuebles (CommercialDashboardView::renderPropertiesPage): ícono, título, conteo y descripción.
            ob_start();
            $filtered_total = self::render_state_pills($table, $filters, $is_control);
            $state_pills = (string) ob_get_clean();
            $pending = self::pending_summary($is_control);
            ?>
            <header class="precap-head flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs">
                <div class="precap-head-copy flex items-start gap-4">
                    <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true"><?php echo $is_control ? 'list_alt' : 'add_home_work'; ?></span></div>
                    <div>
                        <div class="flex items-center gap-2.5 flex-wrap">
                            <h1 class="text-xl sm:text-2xl font-bold text-on-surface"><?php echo $is_control ? 'Precaptaciones' : 'Mis precaptaciones'; ?></h1>
                            <span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface" data-precap-total><?php echo esc_html(self::total_label($filtered_total)); ?></span>
                        </div>
                        <p class="text-sm text-secondary mt-1 max-w-3xl"><?php echo $is_control
                            ? 'Las oportunidades de captación de todo el equipo: llama, registra el resultado, depura duplicadas y crea la tarea cuando la oportunidad lo merece.'
                            : 'Las precaptaciones a tu cargo y las que registraste: llama las tuyas, registra el resultado y crea la tarea cuando la oportunidad lo merece. Las que trasladaste las ves, pero las llama quien las recibió.'; ?></p>
                    </div>
                </div>
                <div class="precap-heading-actions">
                    <button type="button" class="precap-export precap-pending-open" data-precap-guide-open data-scm-tip="Guía" data-scm-tip-detail="Paso a paso de cómo se trabaja una precaptación."><span class="material-symbols-outlined text-[16px]" aria-hidden="true">menu_book</span> Guía</button>
                    <button type="button" class="precap-export precap-pending-open" data-precap-pending-open data-scm-tip="Pendientes" data-scm-tip-detail="Cuántas faltan por contactar y por determinar, por responsable."><span class="material-symbols-outlined text-[16px]" aria-hidden="true">notifications_active</span> Pendientes <span class="precap-pending-count" data-precap-pending-count><?php echo esc_html(number_format_i18n((int) $pending['total'])); ?></span></button>
                    <button type="button" class="precap-export" data-precap-export>↓ Exportar CSV</button>
                    <?php if ($is_control && self::current_user_can_bulk_update()) : ?>
                        <?php self::render_bulk_promocionado_por_button(self::count_promocionado_por_por_normalizar($table)); ?>
                        <?php self::render_bulk_competencia_button(self::count_competencia_por_normalizar($table)); ?>
                    <?php endif; ?>
                </div>
            </header>
            <div class="precap-metrics" data-precap-metrics><?php self::render_metrics($table, $filters, $is_control); ?></div>
            <nav class="precap-contact-tabs" aria-label="Filtrar por estado del contacto" data-precap-states><?php echo $state_pills; ?></nav>
            <?php self::render_filters($table, $filters, $is_control); ?>
            <details class="precap-state-help"><summary>¿Qué significa cada estado?</summary><dl><div><dt>Todos</dt><dd>Muestra todos los registros, sin filtrar por contacto.</dd></div><div><dt>Por llamar / Sin llamada registrada</dt><dd>Todavía no tiene una llamada registrada. Las ediciones administrativas no cuentan como llamadas.</dd></div><div><dt>No contestó</dt><dd>La última gestión confirmó que se intentó contactar y no contestaron. Requiere otra llamada con fecha programada. Se cierra automáticamente después de tres llamadas consecutivas sin respuesta; las gestiones históricas no consumen intentos.</dd></div><div><dt>Contactados</dt><dd>La última gestión confirmó que la persona contestó y no se seleccionó Seguir llamando.</dd></div><div><dt>En seguimiento</dt><dd>La persona contestó, pero requiere otra llamada programada. Si no contestó, aparece en No contestó con su próxima llamada. Puedes ver detalles y editar si aún no tiene tarea y tu cargo tiene permiso.</dd></div><div><dt>Pendiente de crear tarea</dt><dd>La persona contestó y la oportunidad fue aprobada. Falta completar la creación de la tarea.</dd></div><div><dt>Cerrada</dt><dd>Se archivó con un motivo o se agotaron los tres intentos. Conserva los detalles y el historial; un administrador puede reabrirla con un motivo.</dd></div><div><dt>Convertida a tarea</dt><dd>Ya tiene una tarea vinculada. Su gestión continúa desde esa tarea y su estado aparece en los detalles.</dd></div></dl></details>

            <?php self::render_pending_dialog($pending, $is_control); ?>
            <?php self::render_guide_dialog($is_control); ?>
            <div class="precaptaciones__estado" data-precaptaciones-status aria-live="polite"></div>
            <div data-precaptaciones-results>
                <?php self::render_results($table, $filters, $is_control, $per_page, 1); ?>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    private static function render_results(string $table, array $filters, bool $is_control, int $per_page, int $page): void
    {
        $data = self::query_precaptaciones($table, $filters, $is_control, $per_page, $page);
        $rows = $data['rows'];
        $total = $data['total'];
        $page = $data['page'];
        ?>
        <div class="precap-results-card">
        <div class="precap-results-toolbar">
            <div class="precaptaciones__contador"><strong><?php echo esc_html(number_format_i18n($total)); ?> registros</strong><span> | Vista operativa de prospección</span></div>
            <label class="precap-page-size">Filas por página: <select data-precap-page-size aria-label="Filas por página"><?php foreach (array_unique([10, 25, 50, 100, $per_page]) as $size) : ?><option value="<?php echo (int) $size; ?>" <?php echo $size === $per_page ? 'selected' : ''; ?>><?php echo (int) $size; ?></option><?php endforeach; ?></select></label>
        </div>
        <div class="precaptaciones__tabla-wrap">
            <table class="precaptaciones__tabla">
                <thead>
                    <?php self::render_table_head($is_control); ?>
                </thead>
                <tbody>
                    <?php if (!$rows) : ?>
                        <tr>
                            <td colspan="<?php echo esc_attr((string) self::table_colspan($is_control)); ?>" class="precaptaciones__vacio">
                                <div class="precap-empty"><span class="material-symbols-outlined" aria-hidden="true">inventory_2</span><strong>No hay precaptaciones para los filtros seleccionados.</strong><p>Prueba con otro estado u otros filtros, o límpialos para ver todas.</p></div>
                            </td>
                        </tr>
                    <?php else : ?>
                        <?php foreach ($rows as $row) : ?>
                            <?php self::render_row($table, $row, $is_control); ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php self::render_pagination($total, $per_page, $page); ?>
        </div>
        <?php if ($rows) : ?>
            <div class="precaptaciones__modales">
                <?php foreach ($rows as $row) : ?>
                    <?php self::render_detail_modal($table, $row, $is_control); ?>
                    <?php if (Module::policy()->canAct('precaptacion_ticket') && self::contact_state($table, $row)[0] === 'pendiente_tarea') self::render_ticket_modal($table, $row); ?>
                    <?php if (Module::policy()->canAct('precaptacion_editar') && !self::row_actions_locked($table, $row)) : ?>
                        <?php self::render_edit_modal($table, $row); ?>
                    <?php endif; ?>
                    <?php if (self::can_transfer($table, $row)) self::render_transfer_modal($table, $row); ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php
    }

    private static function query_precaptaciones(string $table, array $filters, bool $is_control, int $per_page, int $page): array
    {
        global $wpdb;

        $page = max(1, $page);
        $offset = ($page - 1) * $per_page;
        [$where_sql, $where_values] = self::build_where($table, $filters, $is_control);

        $total_sql = "SELECT COUNT(*) FROM {$table} {$where_sql}";
        $total = (int) $wpdb->get_var($where_values ? $wpdb->prepare($total_sql, $where_values) : $total_sql);
        $page = min($page, max(1, (int) ceil($total / $per_page)));
        $offset = ($page - 1) * $per_page;

        $order_col = self::first_existing_column($table, ['fecha', 'cct_created', '_created', '_ID']);
        $order_sql = $order_col ? "ORDER BY {$order_col} DESC" : '';

        $rows_sql = "SELECT * FROM {$table} {$where_sql} {$order_sql} LIMIT %d OFFSET %d";
        $rows_values = array_merge($where_values, [$per_page, $offset]);
        $rows = $wpdb->get_results($wpdb->prepare($rows_sql, $rows_values), ARRAY_A);

        return [
            'rows' => $rows ?: [],
            'total' => $total,
            'page' => $page,
        ];
    }

    private static function render_metrics(string $table, array $filters, bool $is_control): void
    {
        global $wpdb;
        [$where, $values] = self::build_where($table, $filters, $is_control);
        $reason_column = self::column_for($table, 'razones');
        $contact_column = self::column_for($table, 'contactado');
        $reason = $reason_column ? "LOWER(COALESCE(`{$reason_column}`, ''))" : "''";
        $contact = $contact_column ? "LOWER(TRIM(COALESCE(`{$contact_column}`, '')))" : "''";
        $ticket_conditions = ["{$reason} IN ('ticket creado','tarea creada')"];
        foreach (['id_ticket_asignado', 'ticket_asignado', 'id_ticket', 'ticket', 'numero_de_ticket', 'url_ticket', 'url_ticket_precap'] as $candidate) {
            $column = self::first_existing_column($table, [$candidate]);
            if ($column) $ticket_conditions[] = "TRIM(COALESCE(`{$column}`, '')) NOT IN ('', '0')";
        }
        $ticket_column = self::column_for($table, 'tiene_ticket');
        if ($ticket_column) $ticket_conditions[] = "LOWER(TRIM(COALESCE(`{$ticket_column}`, ''))) IN ('si', 'sí', '1', 'true')";
        $ticket = '(' . implode(' OR ', $ticket_conditions) . ')';
        $contact_state = self::contact_state_expression($table);
        $sql = "SELECT COUNT(*) AS total, SUM(CASE WHEN {$ticket} THEN 1 ELSE 0 END) AS tickets,
            SUM(CASE WHEN {$reason} LIKE %s THEN 1 ELSE 0 END) AS duplicates,
            SUM(CASE WHEN NOT {$ticket} AND ({$contact_state}) NOT IN ('cerrada','convertida') AND (({$contact_state}) IN ('por_llamar','no_contesto','seguimiento','pendiente_tarea') OR {$reason} LIKE %s) THEN 1 ELSE 0 END) AS pending
            FROM {$table} {$where}";
        $data = $wpdb->get_row($wpdb->prepare($sql, array_merge(['%duplicad%', '%sin informaci%'], $values)), ARRAY_A) ?: [];
        $total = (int) ($data['total'] ?? 0);
        $pending = (int) ($data['pending'] ?? 0);
        $duplicates = (int) ($data['duplicates'] ?? 0);
        $tickets = (int) ($data['tickets'] ?? 0);
        $cards = [
            ['Total precaptaciones', number_format_i18n($total), 'registros', 'Listado actual', 'total'],
            ['Sin información / Pendientes', number_format_i18n($pending), 'por depurar', ($total ? round($pending * 100 / $total, 1) : 0) . '% del listado', 'pending'],
            ['Duplicadas identificadas', number_format_i18n($duplicates), 'registros marcados', $duplicates ? 'Revisar duplicadas' : 'Sin duplicadas', 'duplicates'],
            ['Conversión a tarea', number_format($total ? $tickets * 100 / $total : 0, 1) . '%', 'efectividad', number_format_i18n($tickets) . ' con tarea', 'conversion'],
        ];
        foreach ($cards as [$label, $value, $detail, $badge, $kind]) {
            echo '<article class="precap-metric precap-metric--' . esc_attr($kind) . '"><p>' . esc_html($label) . '</p><div><strong>' . esc_html($value) . '</strong><span>' . esc_html($detail) . '</span></div><small>' . esc_html($badge) . '</small></article>';
        }
    }

    /** Cuántas precaptaciones tiene a cargo la persona (por su id_empleado exacto; si no se sabe quién es, cero). */
    public static function mine_count(): int
    {
        $table = self::table_name('jet_cct_precaptaciones');
        return self::table_exists($table) ? array_sum(self::state_counts($table, self::read_filters([]), false)) : 0;
    }

    /** Si la fecha de registro (marca de tiempo o texto) es anterior al corte de depuración (Workflow::CUTOFF). */
    public static function registered_before_cutoff(string $raw): bool
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === '0') return false;
        $time = ctype_digit($raw) ? (int) $raw : strtotime($raw);
        return $time !== false && $time > 0 && $time < strtotime(Workflow::CUTOFF . ' 00:00:00');
    }

    /**
     * Precaptaciones abiertas (ni cerradas ni convertidas) que la persona puede ver, sin los filtros del listado.
     * @return list<array{id:int,estado:string,proxima:string,responsable:string,antigua:bool,categoria:string}>
     */
    private static function open_rows(string $table, bool $is_control): array
    {
        global $wpdb;
        [$where, $values] = self::build_where($table, self::read_filters([]), $is_control);
        $date = self::first_existing_column($table, ['fecha', 'cct_created', '_created']);
        $owners = array_values(array_filter([self::first_existing_column($table, ['id_empleado']), self::first_existing_column($table, ['cct_author_id'])]));
        $select = '_ID, (' . self::contact_state_expression($table) . ') AS estado, ' . Module::history()->expression($table, 'next_contact_at') . ' AS proxima, '
            . Module::workflow()->expression($table, 'responsible_id') . ' AS proceso_responsable, ' . ($date ? "`{$date}`" : "''") . ' AS registro';
        foreach ($owners as $index => $column) $select .= ", `{$column}` AS owner_{$index}";
        $category = self::first_existing_column($table, ['categoria', 'categoria_inmueble']);
        $select .= ', ' . ($category ? "`{$category}`" : "''") . ' AS categoria';
        $sql = "SELECT {$select} FROM {$table} {$where}";
        $rows = [];
        foreach ($wpdb->get_results($values ? $wpdb->prepare($sql, $values) : $sql, ARRAY_A) ?: [] as $row) {
            $state = (string) ($row['estado'] ?? '');
            if (in_array($state, ['cerrada', 'convertida'], true)) continue;
            // El mismo orden que Workflow::responsible(): proceso, quien registró, autor.
            $owner = '';
            foreach (array_merge([$row['proceso_responsable'] ?? ''], array_map(static fn(int $i) => $row['owner_' . $i] ?? '', array_keys($owners))) as $candidate) {
                if (trim((string) $candidate) !== '') { $owner = trim((string) $candidate); break; }
            }
            // En Mis precaptaciones, lo que se trasladó a otra persona se ve pero ya no es un pendiente de quien la registró.
            if (!$is_control && $owner !== trim(\SCM\Core\Auth::employeeId())) continue;
            $rows[] = ['id'=>(int) $row['_ID'], 'estado'=>$state, 'proxima'=>(string) ($row['proxima'] ?? ''), 'responsable'=>$owner,
                'antigua'=>self::registered_before_cutoff((string) ($row['registro'] ?? '')), 'categoria'=>trim((string) ($row['categoria'] ?? ''))];
        }
        return $rows;
    }

    /**
     * Cuántas precaptaciones faltan por contactar y por determinar, en total y por responsable, y cuántas siguen abiertas
     * desde antes del corte de depuración.
     * @return array<string,mixed>
     */
    public static function pending_summary(bool $is_control): array
    {
        $table = self::table_name('jet_cct_precaptaciones');
        $keys = ['por_llamar', 'no_contesto', 'contactado', 'seguimiento', 'pendiente_tarea'];
        $s = array_fill_keys(array_merge($keys, ['total', 'vencidas', 'sin_agenda', 'antiguas']), 0) + ['people' => [], 'antiguas_estado' => []];
        $s += ['retired' => [], 'receivers' => ['arriendo' => [], 'venta' => []], 'retired_total' => 0, 'linkable' => 0, 'assignable' => []];
        if (!self::table_exists($table)) return $s;
        $staff = self::staff_directory();
        $names = array_map(static fn(array $person): string => $person['name'], $staff);
        $now = current_time('mysql');
        $rows = self::open_rows($table, $is_control);
        foreach ($rows as $row) {
            if ($row['antigua']) {
                $s['antiguas']++;
                $s['antiguas_estado'][$row['estado']] = ($s['antiguas_estado'][$row['estado']] ?? 0) + 1;
            }
            if (!in_array($row['estado'], $keys, true)) continue;
            $s[$row['estado']]++;
            $s['total']++;
            $overdue = $row['proxima'] !== '' && $row['proxima'] <= $now;
            $unscheduled = $row['proxima'] === '' && in_array($row['estado'], ['no_contesto', 'seguimiento'], true);
            $s['vencidas'] += $overdue ? 1 : 0;
            $s['sin_agenda'] += $unscheduled ? 1 : 0;
            $owner = $row['responsable'];
            $s['people'][$owner] ??= ['id'=>$owner, 'name'=>$owner === '' ? 'Sin responsable' : ($names[$owner] ?? 'Funcionario ' . $owner),
                'retired'=>!empty($staff[$owner]['retired']),
                'por_contactar'=>0, 'por_determinar'=>0, 'pendiente_tarea'=>0, 'vencidas'=>0, 'antiguas'=>0, 'total'=>0];
            $person = &$s['people'][$owner];
            $person[in_array($row['estado'], ['por_llamar', 'no_contesto'], true) ? 'por_contactar' : ($row['estado'] === 'pendiente_tarea' ? 'pendiente_tarea' : 'por_determinar')]++;
            $person['vencidas'] += $overdue ? 1 : 0;
            $person['antiguas'] += $row['antigua'] ? 1 : 0;
            $person['total']++;
            unset($person);
        }
        $s['people'] = array_values($s['people']);
        usort($s['people'], static fn(array $a, array $b): int => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);
        if ($is_control) {
            foreach ($rows as $row) {
                $person = $staff[$row['responsable']] ?? null;
                if (!$person || !$person['retired']) continue;
                $s['retired'][$row['responsable']] ??= ['id'=>$row['responsable'], 'name'=>$person['name'], 'kind'=>$person['kind'], 'total'=>0];
                $s['retired'][$row['responsable']]['total']++;
                $s['retired_total']++;
            }
            $s['retired'] = array_values($s['retired']);
            foreach (self::receivers($staff) as $kind => $people) $s['receivers'][$kind] = array_column($people, 'name');
            $s['assignable'] = array_map(static fn(array $person): array => ['id'=>$person['id'], 'name'=>$person['name']], self::assignable($staff));
            // Captaciones hechas desde Llamadas con el celular o correo de una precaptación (TaskMatcher).
            $s['linkable'] = count((new TaskMatcher(Module::db()))->matches());
        }
        return $s;
    }

    private static function normalize_words(string $text): string
    {
        return mb_strtolower(remove_accents(trim($text)), 'UTF-8');
    }

    /**
     * Funcionarios por id_empleado: nombre, si está retirado (inactivo o con «retirado» en el nombre), si su cargo es de
     * consultor/a o asesor y de qué negocio es (arriendo o venta, por el nombre del cargo y, si no lo dice, por el suyo).
     * @return array<string,array{id:string,name:string,active:bool,retired:bool,cargo:string,consultant:bool,kind:string}>
     */
    private static function staff_directory(): array
    {
        $table = self::funcionarios_table();
        if ($table === '') return [];
        $cargos = [];
        $cargo_table = self::table_name('jet_cct_cargos');
        if (self::table_exists($cargo_table)) {
            foreach (Module::db()->getResults('SELECT _ID, nombre_cargo FROM `' . $cargo_table . '`') as $cargo) $cargos[(string) $cargo['_ID']] = trim((string) $cargo['nombre_cargo']);
        }
        $kind = static function (string $text): string {
            $text = self::normalize_words($text);
            return str_contains($text, 'arriendo') || str_contains($text, 'arrend') ? 'arriendo' : (str_contains($text, 'venta') ? 'venta' : '');
        };
        $staff = [];
        foreach (Module::db()->getResults('SELECT * FROM `' . $table . '`') as $row) {
            $id = trim((string) ($row['id_empleado'] ?? ''));
            if ($id === '') continue;
            $name = trim((string) ($row['nombre'] ?? ''));
            $cargo = $cargos[trim((string) ($row['id_cargo'] ?? ''))] ?? '';
            $active = trim((string) ($row['activo'] ?? '')) === 'Si';
            $staff[$id] = ['id'=>$id, 'name'=>$name !== '' ? $name : 'Funcionario ' . $id, 'active'=>$active,
                'retired'=>!$active || str_contains(self::normalize_words($name), 'retirad'), 'cargo'=>trim((string) ($row['id_cargo'] ?? '')),
                'consultant'=>preg_match('/consultor|asesor/', self::normalize_words($cargo)) === 1,
                'kind'=>$kind($cargo) ?: $kind($name)];
        }
        return $staff;
    }

    /**
     * Quiénes reciben lo de un retirado: consultores/as activos de arriendo o de venta cuyo cargo puede gestionar precaptaciones.
     * @param array<string,array<string,mixed>> $staff
     * @return array{arriendo:list<array<string,mixed>>,venta:list<array<string,mixed>>}
     */
    private static function receivers(array $staff): array
    {
        $permissions = Module::policy()->permissions();
        $admins = Module::policy()->adminCargoIds();
        $out = ['arriendo' => [], 'venta' => []];
        foreach ($staff as $person) {
            if (!$person['active'] || $person['retired'] || !$person['consultant'] || !isset($out[$person['kind']])) continue;
            $cargo = $person['cargo'];
            // Igual que Asignar responsable (Module::dispatch): el cargo debe poder ver y gestionar precaptaciones.
            if (isset($permissions[$cargo]) && !in_array($cargo, $admins, true)
                && (!in_array('precaptacion', $permissions[$cargo]['views'] ?? [], true) || !in_array('precaptacion_editar', $permissions[$cargo]['actions'] ?? [], true))) continue;
            $out[$person['kind']][] = $person;
        }
        foreach ($out as &$people) usort($people, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        unset($people);
        return $out;
    }

    /**
     * Reparte las precaptaciones abiertas de los funcionarios retirados: las de arriendo entre los consultores/as de arriendo
     * y las de venta entre los de venta (por la categoría de la precaptación; si es «Arriendo o venta» o no la tiene, por el
     * negocio del retirado), siempre a quien menos pendientes tenga. Cada una queda con su nuevo responsable en el historial.
     * @return array{moved:int,remaining:int,skipped:int}
     */
    public static function reassign_retired(int $limit = 200): array
    {
        return self::reassign(null, 'todas', '', $limit);
    }

    /** Estados que cubre cada opción de «Cuáles» al redistribuir. */
    public const REASSIGN_SCOPES = [
        'todas' => ['por_llamar', 'no_contesto', 'contactado', 'seguimiento', 'pendiente_tarea'],
        'por_contactar' => ['por_llamar', 'no_contesto'],
        'por_determinar' => ['contactado', 'seguimiento'],
    ];

    /**
     * Quién puede recibir precaptaciones a mano: funcionario activo, no retirado, cuyo cargo puede gestionarlas.
     * @param array<string,array<string,mixed>> $staff
     * @return list<array<string,mixed>>
     */
    private static function assignable(array $staff): array
    {
        $permissions = Module::policy()->permissions();
        $admins = Module::policy()->adminCargoIds();
        $out = [];
        foreach ($staff as $person) {
            if (!$person['active'] || $person['retired']) continue;
            $cargo = $person['cargo'];
            if (isset($permissions[$cargo]) && !in_array($cargo, $admins, true)
                && (!in_array('precaptacion', $permissions[$cargo]['views'] ?? [], true) || !in_array('precaptacion_editar', $permissions[$cargo]['actions'] ?? [], true))) continue;
            $out[] = $person;
        }
        usort($out, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    /**
     * Redistribuye precaptaciones abiertas. $from: id_empleado del responsable actual ('' = sin responsable; null = todos los
     * retirados). $scope: clave de REASSIGN_SCOPES. $to: id_empleado de quien las recibe todas, o '' para repartirlas entre los
     * consultores/as de arriendo y de venta (por la categoría; si es «Arriendo o venta», por el negocio de quien las tenía),
     * siempre a quien menos pendientes tenga y nunca a quien las tenía. Cada cambio queda en el historial.
     * @return array{moved:int,remaining:int,skipped:int}
     */
    public static function reassign(?string $from, string $scope = 'todas', string $to = '', int $limit = 200): array
    {
        $states = self::REASSIGN_SCOPES[$scope] ?? null;
        if ($states === null) throw new \InvalidArgumentException('Elige cuáles precaptaciones vas a redistribuir.');
        $table = self::table_name('jet_cct_precaptaciones');
        $staff = self::staff_directory();
        $target = null;
        if ($to !== '') {
            foreach (self::assignable($staff) as $person) if ($person['id'] === $to) $target = $person;
            if ($target === null) throw new \InvalidArgumentException('Quien recibe debe ser un funcionario activo con permiso para gestionar precaptaciones.');
            if ($from !== null && $to === $from) throw new \InvalidArgumentException('Elige a otra persona para recibirlas.');
        }
        $receivers = self::receivers($staff);
        if ($from !== null) foreach ($receivers as $kind => $people) $receivers[$kind] = array_values(array_filter($people, static fn(array $person): bool => $person['id'] !== $from));
        $rows = self::open_rows($table, true);
        $load = [];
        foreach ($rows as $row) $load[$row['responsable']] = ($load[$row['responsable']] ?? 0) + 1;
        $moved = 0; $skipped = 0; $pending = 0;
        foreach ($rows as $row) {
            $owner = $staff[$row['responsable']] ?? ['id'=>$row['responsable'], 'name'=>$row['responsable'] === '' ? 'Sin responsable' : 'Funcionario ' . $row['responsable'], 'retired'=>false, 'kind'=>''];
            if ($from === null ? !$owner['retired'] : $row['responsable'] !== $from) continue;
            if (!in_array($row['estado'], $states, true)) continue;
            $pending++;
            $category = self::normalize_words($row['categoria']);
            $kind = $category === 'arriendo' ? 'arriendo' : ($category === 'venta' ? 'venta' : $owner['kind']);
            if ($moved >= $limit) continue;
            if ($target !== null) {
                $receiver = $target;
            } else {
                if (!isset($receivers[$kind]) || $receivers[$kind] === []) { $skipped++; continue; }
                $candidates = $receivers[$kind];
                usort($candidates, static fn(array $a, array $b): int => [$load[$a['id']] ?? 0, $a['name']] <=> [$load[$b['id']] ?? 0, $b['name']]);
                $receiver = $candidates[0];
            }
            $record = Module::db()->getRow('SELECT * FROM `' . $table . '` WHERE _ID = ?', [$row['id']]);
            if (!$record || self::row_has_ticket($table, $record)) { $skipped++; continue; }
            $reason = 'Redistribución de precaptaciones de ' . $owner['name'] . (!empty($owner['retired']) ? ' (retirado)' : '') . ' a ' . $receiver['name']
                . ($target === null ? ', consultor/a de ' . $kind : '') . '.';
            try {
                Module::workflow()->administrative($record, 'asignar', $reason, $receiver['id']);
            } catch (\InvalidArgumentException $exception) { $skipped++; continue; }
            $load[$receiver['id']] = ($load[$receiver['id']] ?? 0) + 1;
            $moved++;
        }
        return ['moved'=>$moved, 'remaining'=>max(0, $pending - $moved - $skipped), 'skipped'=>$skipped];
    }

    /** Guía de uso del módulo: del registro en campo a la tarea, con lo que se decide en cada paso. */
    private static function render_guide_dialog(bool $is_control): void
    {
        $steps = [
            ['add_location_alt', 'Registra la oportunidad', 'En <strong>Añadir precaptación</strong> anota el inmueble que encontraste en campo: tipo, categoría (arriendo o venta), barrio y dirección, el contacto con su celular y una o dos fotos. Queda a tu cargo y entra como <strong>Por llamar</strong>. Si ya existe otra con el mismo teléfono y dirección, el sistema no la deja duplicar.'],
            ['call', 'Llama y registra cada llamada', 'Desde el listado, en <strong>Editar</strong>, elige <strong>Llamada realizada</strong> y el resultado real: <strong>Contestó</strong> o <strong>No contestó</strong>, con una nota de lo que pasó. Si solo corriges datos (nombre, celular…), elige <strong>Actualizar datos</strong>: no cuenta como llamada. Cada llamada queda a nombre de <strong>quien la hizo</strong>, que puede ser distinto de quien registró la precaptación: en el listado y en Detalles se ve «Contactó» o «Última llamada». Cada consultor/a responde solo las suyas; quien tiene permiso de ver todo el equipo puede responder cualquiera.'],
            ['phone_missed', 'Si no contesta', 'Programa la fecha y hora de la próxima llamada. Queda en <strong>No contestó</strong> y aparece en la agenda. A la <strong>tercera llamada seguida sin respuesta</strong> se cierra sola («Sin contacto: 3 intentos agotados»).'],
            ['help', 'Si contesta, decide si merece tarea', '<strong>Sí</strong>: pasa a <strong>Pendiente de crear tarea</strong>. <strong>Seguir llamando</strong>: queda <strong>En seguimiento</strong> con la próxima llamada programada. <strong>No</strong>: se cierra con su motivo (no interesado, teléfono inválido, duplicada, sin información u otro).'],
            ['assignment_add', 'Crea la tarea (paso final)', 'Con <strong>Crear tarea</strong> eliges el consultor/a, el asunto y la descripción. La tarea de captación queda en el panel con sus avisos por correo y WhatsApp, y la solicitud queda también como <strong>llamada</strong> en Llamadas (con su medio y la tarea vinculada). La precaptación pasa a <strong>Convertida a tarea</strong> y su seguimiento sigue en la tarea.'],
            ['notifications_active', 'Revisa tus pendientes', 'Al entrar al panel sale el popup de <strong>Pendientes</strong>: cuántas faltan por contactar, por determinar, con tarea por crear y llamadas vencidas. Cada tarjeta abre el listado filtrado. También está en el botón <strong>Pendientes</strong> de esta pantalla.'],
        ];
        ?>
        <dialog class="precap-pending-dialog" data-precap-guide aria-labelledby="precap-guide-title">
            <div data-precap-pending-body>
                <header class="flex items-start justify-between gap-4 p-6 border-b border-surface-container bg-surface-container-lowest">
                    <div class="flex items-start gap-4">
                        <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">menu_book</span></div>
                        <div>
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-secondary">Guía del módulo</p>
                            <h2 id="precap-guide-title" class="text-xl font-bold text-on-surface">Cómo trabajar una precaptación</h2>
                            <p class="text-sm text-secondary mt-1">Una precaptación es un inmueble que podría captarse. Termina de dos formas: <strong class="text-on-surface">convertida a tarea</strong> (éxito) o <strong class="text-on-surface">cerrada</strong> con su motivo.</p>
                        </div>
                    </div>
                    <button type="button" class="w-9 h-9 rounded-full bg-surface-container-low text-secondary flex items-center justify-center shrink-0" data-precap-guide-close aria-label="Cerrar guía"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span></button>
                </header>
                <div class="p-6 space-y-3 overflow-y-auto min-h-0">
                    <?php foreach ($steps as $index => [$icon, $title, $text]): ?>
                        <article class="flex items-start gap-3 rounded-2xl border border-surface-container bg-surface-container-low p-4">
                            <span class="w-9 h-9 rounded-xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[20px]" aria-hidden="true"><?php echo esc_html($icon); ?></span></span>
                            <div><h3 class="text-sm font-semibold text-on-surface"><?php echo (int) $index + 1; ?>. <?php echo esc_html($title); ?></h3><p class="text-xs text-secondary mt-1 leading-relaxed"><?php echo $text; ?></p></div>
                        </article>
                    <?php endforeach; ?>
                    <section class="rounded-2xl border border-surface-container p-4 text-xs text-secondary leading-relaxed">
                        <h3 class="text-sm font-semibold text-on-surface mb-1">Buenas prácticas</h3>
                        <ul class="list-disc pl-5 space-y-1">
                            <li>Registra la llamada el mismo día y escribe en la nota lo que dijo la persona.</li>
                            <li>Nunca dejes una en «No contestó» o «En seguimiento» sin la fecha de la próxima llamada.</li>
                            <li>Si la oportunidad ya estaba registrada, usa <strong>Duplicada</strong>; si faltan datos para contactarla, <strong>Sin información</strong>.</li>
                            <li>Las que ya tienen tarea no se editan aquí: se gestionan desde la tarea. Si la captación se crea desde <strong>Llamadas</strong> con el mismo celular o correo, la precaptación se vincula sola y cuenta como convertida.</li>
                            <?php if ($is_control): ?><li>Administración: <strong>Pendientes</strong> muestra la carga por responsable; desde ahí se redistribuyen las de cualquier persona (o las de funcionarios retirados de una vez), se vinculan las captaciones hechas desde Llamadas y se depura lo de años anteriores. Una cerrada se reabre desde sus detalles con un motivo.</li><?php endif; ?>
                        </ul>
                    </section>
                </div>
                <footer class="flex justify-end gap-3 p-5 border-t border-surface-container bg-surface-container-low">
                    <button type="button" class="rounded-xl bg-primary text-white px-4 py-2 text-sm font-semibold" data-precap-guide-close>Entendido</button>
                </footer>
            </div>
        </dialog>
        <?php
    }

    /** Dirección del listado con el filtro de una tarjeta del resumen (para el Inicio del panel). */
    private static function pending_filter_query(string $spec): array
    {
        [$kind, $value] = array_pad(explode(':', $spec, 2), 2, '');
        return match ($kind) {
            'estado' => ['precaptaciones_estado_contacto' => $value],
            'agenda' => ['precaptaciones_agenda' => $value],
            'funcionario' => ['precaptaciones_funcionario' => $value, 'precaptaciones_pendientes' => '1'],
            default => ['precaptaciones_pendientes' => '1'],
        };
    }

    /**
     * Cierra como no efectivas, en tandas, las precaptaciones abiertas registradas antes del corte. Cada una queda con su
     * motivo y una entrada en el historial de gestiones; las que ya tienen tarea no se tocan.
     * @return array{closed:int,remaining:int}
     */
    public static function purge_old(int $limit = 200): array
    {
        $table = self::table_name('jet_cct_precaptaciones');
        $ids = array_column(array_filter(self::open_rows($table, true), static fn(array $row): bool => $row['antigua']), 'id');
        $closed = 0;
        foreach (array_slice($ids, 0, max(1, $limit)) as $id) {
            $row = Module::db()->getRow('SELECT * FROM `' . $table . '` WHERE _ID = ?', [$id]);
            if (!$row || self::row_has_ticket($table, $row)) continue;
            try {
                Module::workflow()->administrative($row, 'cerrar', Workflow::OLD_REASON);
                $closed++;
            } catch (\InvalidArgumentException $exception) {
                continue;
            }
        }
        return ['closed'=>$closed, 'remaining'=>max(0, count($ids) - $closed)];
    }

    /** Ventana de pendientes por contactar y por determinar (se abre con el botón del encabezado y una vez al día). */
    private static function render_pending_dialog(array $s, bool $is_control): void
    {
        ?>
        <dialog class="precap-pending-dialog" data-precap-pending data-precap-pending-total="<?php echo (int) $s['total']; ?>" data-precap-pending-mode="<?php echo $is_control ? 'control' : 'mis'; ?>" aria-labelledby="precap-pending-title">
            <div data-precap-pending-body><?php echo self::render_pending_body($s, $is_control); ?></div>
        </dialog>
        <?php
    }

    /**
     * Contenido del resumen de pendientes. En el listado los filtros son botones (precaptacion.js); en el Inicio del panel,
     * $link arma la dirección de Precaptaciones con el filtro y la ventana se cierra como los demás avisos del Inicio.
     */
    public static function render_pending_body(array $s, bool $is_control, ?callable $link = null): string
    {
        $go = static function (string $spec, string $class, string $inner) use ($link): string {
            return $link
                ? '<a class="' . esc_attr($class) . '" href="' . esc_url($link(self::pending_filter_query($spec))) . '" target="_top">' . $inner . '</a>'
                : '<button type="button" class="' . esc_attr($class) . '" data-precap-pending-filter="' . esc_attr($spec) . '">' . $inner . '</button>';
        };
        $close = $link ? 'data-commercial-close-advisory' : 'data-precap-pending-close';
        // Depurar y repartir se hacen en Precaptaciones; desde el Inicio, el botón lleva allá.
        $tool = static function (string $attributes, string $label) use ($link): string {
            $class = 'shrink-0 rounded-xl bg-primary text-white px-4 py-2.5 text-sm font-semibold text-center';
            return $link
                ? '<a class="' . $class . '" href="' . esc_url($link(['precaptaciones_pendientes' => '1'])) . '" target="_top">Hacerlo en Precaptaciones</a>'
                : '<button type="button" class="' . $class . '" ' . $attributes . '>' . $label . '</button>';
        };
        $num = static fn($value): string => esc_html(number_format_i18n((int) $value));
        $contact = (int) $s['por_llamar'] + (int) $s['no_contesto'];
        $decide = (int) $s['contactado'] + (int) $s['seguimiento'];
        $cards = [
            ['call', 'Por llamar', 'Nunca se han llamado.', $s['por_llamar'], 'estado', 'por_llamar', false],
            ['phone_missed', 'No contestó', 'Hay que volver a llamar (se cierran solas al tercer intento sin respuesta).', $s['no_contesto'], 'estado', 'no_contesto', false],
            ['help', 'Por determinar', 'Contestaron y falta decidir si merece tarea.', $s['contactado'], 'estado', 'contactado', false],
            ['event_repeat', 'En seguimiento', 'Contestaron y piden otra llamada.', $s['seguimiento'], 'estado', 'seguimiento', false],
            ['assignment_add', 'Tarea por crear', 'Aprobadas: falta crear la tarea.', $s['pendiente_tarea'], 'estado', 'pendiente_tarea', false],
            ['alarm', 'Llamadas vencidas', 'La próxima llamada ya pasó.', $s['vencidas'], 'agenda', 'vencidas', true],
        ];
        $labels = Workflow::LABELS;
        ob_start();
        ?>
        <header class="flex items-start justify-between gap-4 p-6 border-b border-surface-container bg-surface-container-lowest">
            <div class="flex items-start gap-4">
                <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[28px]" aria-hidden="true">notifications_active</span></div>
                <div>
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-secondary"><?php echo $is_control ? 'Seguimiento de todo el equipo' : 'Mis precaptaciones'; ?></p>
                    <div class="flex items-center gap-2.5 flex-wrap"><h2 id="precap-pending-title" class="text-xl font-bold text-on-surface">Pendientes de precaptación</h2><span class="px-3 py-0.5 rounded-full text-xs font-semibold bg-primary-container text-on-surface"><?php echo $num($s['total']); ?> abiertas</span></div>
                    <p class="text-sm text-secondary mt-1"><strong class="text-on-surface"><?php echo $num($contact); ?></strong> por contactar · <strong class="text-on-surface"><?php echo $num($decide); ?></strong> por determinar · <strong class="text-on-surface"><?php echo $num($s['pendiente_tarea']); ?></strong> con tarea por crear</p>
                </div>
            </div>
            <button type="button" class="w-9 h-9 rounded-full bg-surface-container-low text-secondary flex items-center justify-center shrink-0" <?php echo $close; ?> aria-label="Cerrar pendientes"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span></button>
        </header>
        <div class="p-6 space-y-5 overflow-y-auto min-h-0">
            <div class="grid grid-cols-2 lg:grid-cols-3 gap-3">
                <?php foreach ($cards as [$icon, $label, $detail, $value, $kind, $filter, $alert]): ?>
                    <?php ob_start(); ?>
                        <span class="flex items-center gap-2 text-xs font-semibold <?php echo $alert && $value > 0 ? 'text-error' : 'text-secondary'; ?>"><span class="material-symbols-outlined text-[18px]" aria-hidden="true"><?php echo esc_html($icon); ?></span><?php echo esc_html($label); ?></span>
                        <strong class="block text-[26px] leading-tight font-bold mt-1 <?php echo $alert && $value > 0 ? 'text-error' : 'text-on-surface'; ?>"><?php echo $num($value); ?></strong>
                        <span class="block text-[11px] text-secondary mt-1"><?php echo esc_html($detail); ?></span>
                    <?php echo $go($kind . ':' . $filter, 'block text-left rounded-2xl border p-4 transition-colors ' . ($alert && $value > 0 ? 'border-error/30 bg-error-container/40 hover:bg-error-container/60' : 'border-surface-container bg-surface-container-low hover:bg-surface-container'), (string) ob_get_clean()); ?>
                <?php endforeach; ?>
            </div>
            <?php if ((int) $s['sin_agenda'] > 0): ?>
                <p class="flex items-start gap-2 rounded-xl bg-surface-container-low border border-surface-container p-3 text-xs text-secondary"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">event_busy</span><span><strong class="text-on-surface"><?php echo $num($s['sin_agenda']); ?></strong> en No contestó o En seguimiento no tienen la próxima llamada programada. Al registrar la gestión, deja siempre la fecha de la siguiente llamada.</span></p>
            <?php endif; ?>
            <?php if ($s['people'] !== []): ?>
                <section class="rounded-2xl border border-surface-container overflow-hidden">
                    <h3 class="px-4 py-3 text-sm font-semibold text-on-surface bg-surface-container-low"><?php echo $is_control ? 'Por responsable' : 'Resumen'; ?></h3>
                    <div class="overflow-x-auto"><table class="w-full text-xs">
                        <thead class="text-secondary"><tr><th class="text-left px-4 py-2 font-semibold">Responsable</th><th class="px-2 py-2 font-semibold">Por contactar</th><th class="px-2 py-2 font-semibold">Por determinar</th><th class="px-2 py-2 font-semibold">Tarea por crear</th><th class="px-2 py-2 font-semibold">Vencidas</th><th class="px-2 py-2 font-semibold">Antes de 2026</th><th class="px-4 py-2 font-semibold">Total</th><?php if ($is_control && !$link && self::current_user_can_bulk_update()): ?><th class="px-2 py-2"><span class="sr-only">Redistribuir</span></th><?php endif; ?></tr></thead>
                        <tbody>
                        <?php foreach ($s['people'] as $person): ?>
                            <tr class="border-t border-surface-container">
                                <td class="px-4 py-2 text-left"><?php echo $is_control && $person['id'] !== '' ? $go('funcionario:' . $person['id'], 'precap-plain-link font-semibold text-on-surface hover:underline text-left', esc_html($person['name'])) : '<span class="font-semibold text-on-surface">' . esc_html($person['name']) . '</span>'; ?><?php if (!empty($person['retired'])): ?> <span class="ml-1 px-2 py-0.5 rounded-full text-[10px] font-semibold bg-error-container text-error">Retirado</span><?php endif; ?></td>
                                <td class="px-2 py-2 text-center"><?php echo $num($person['por_contactar']); ?></td>
                                <td class="px-2 py-2 text-center"><?php echo $num($person['por_determinar']); ?></td>
                                <td class="px-2 py-2 text-center"><?php echo $num($person['pendiente_tarea']); ?></td>
                                <td class="px-2 py-2 text-center <?php echo $person['vencidas'] ? 'text-error font-semibold' : ''; ?>"><?php echo $num($person['vencidas']); ?></td>
                                <td class="px-2 py-2 text-center text-secondary"><?php echo $num($person['antiguas']); ?></td>
                                <td class="px-4 py-2 text-center font-semibold text-on-surface"><?php echo $num($person['total']); ?></td>
                                <?php if ($is_control && !$link && self::current_user_can_bulk_update()): ?><td class="px-2 py-2 text-center"><button type="button" class="precap-plain-link w-8 h-8 rounded-full bg-surface-container-low hover:bg-surface-container text-primary inline-flex items-center justify-center" data-precap-reassign-from="<?php echo esc_attr($person['id']); ?>" data-scm-tip="Redistribuir" data-scm-tip-detail="Pasar sus pendientes a otras personas."><span class="material-symbols-outlined text-[18px]" aria-hidden="true">swap_horiz</span></button></td><?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                </section>
            <?php endif; ?>
            <?php if ($is_control && self::current_user_can_bulk_update() && (int) ($s['linkable'] ?? 0) > 0): ?>
                <section class="rounded-2xl border border-primary/20 bg-primary/5 p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div>
                        <h3 class="text-sm font-semibold text-on-surface flex items-center gap-2"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">link</span>Captaciones hechas desde Llamadas</h3>
                        <p class="text-xs text-secondary mt-1"><strong class="text-on-surface"><?php echo $num($s['linkable']); ?></strong> precaptaciones ya tienen una tarea de captación creada desde Llamadas con su mismo celular o correo, después de registrarlas. Al vincularlas quedan «Convertida a tarea» y cuentan en la conversión. Las nuevas se vinculan solas al crear la tarea.</p>
                    </div>
                    <?php echo $tool('data-precap-link-tasks data-count="' . (int) $s['linkable'] . '"', 'Vincular ' . $num($s['linkable'])); ?>
                </section>
            <?php endif; ?>
            <?php if ($is_control && self::current_user_can_bulk_update() && (int) ($s['retired_total'] ?? 0) > 0): ?>
                <section class="rounded-2xl border border-error/20 bg-error-container/20 p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div>
                        <h3 class="text-sm font-semibold text-on-surface flex items-center gap-2"><span class="material-symbols-outlined text-[18px] text-error" aria-hidden="true">person_remove</span>Pendientes de funcionarios retirados</h3>
                        <p class="text-xs text-secondary mt-1">
                            <?php echo esc_html(implode(' · ', array_map(static fn(array $person): string => $person['name'] . ': ' . number_format_i18n($person['total']), $s['retired']))); ?>.
                            Las de arriendo pasan a consultores/as de arriendo (<?php echo esc_html(implode(', ', $s['receivers']['arriendo']) ?: 'no hay ninguno activo'); ?>)
                            y las de venta a los de venta (<?php echo esc_html(implode(', ', $s['receivers']['venta']) ?: 'no hay ninguno activo'); ?>), siempre a quien tenga menos pendientes.
                            Se decide por la categoría de la precaptación; si dice «Arriendo o venta», por el negocio del retirado.
                        </p>
                    </div>
                    <?php echo $tool('data-precap-reassign-retired data-count="' . (int) $s['retired_total'] . '"', 'Repartir ' . $num($s['retired_total'])); ?>
                </section>
            <?php endif; ?>
            <?php if ($is_control && !$link && self::current_user_can_bulk_update() && $s['people'] !== []): ?>
                <section class="rounded-2xl border border-surface-container p-4" data-precap-reassign-section>
                    <h3 class="text-sm font-semibold text-on-surface flex items-center gap-2"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">swap_horiz</span>Redistribuir pendientes</h3>
                    <p class="text-xs text-secondary mt-1">Pasa las precaptaciones abiertas de una persona a otras. Con «Repartir entre consultores/as», las de arriendo van a los de arriendo y las de venta a los de venta, siempre a quien tenga menos. Cada cambio queda en el historial.</p>
                    <form class="grid grid-cols-1 sm:grid-cols-3 gap-3 mt-3" data-precap-reassign-form>
                        <label class="text-xs font-semibold text-secondary">De
                            <select name="de" required class="mt-1 w-full rounded-xl bg-surface-container-low border border-outline-variant/40 px-3 py-2 text-sm text-on-surface">
                                <?php foreach ($s['people'] as $person): ?><option value="<?php echo esc_attr($person['id']); ?>" data-total="<?php echo (int) $person['total']; ?>" data-contact="<?php echo (int) $person['por_contactar']; ?>" data-decide="<?php echo (int) $person['por_determinar']; ?>"><?php echo esc_html($person['name'] . ' (' . number_format_i18n($person['total']) . ')'); ?></option><?php endforeach; ?>
                            </select>
                        </label>
                        <label class="text-xs font-semibold text-secondary">Cuáles
                            <select name="cuales" class="mt-1 w-full rounded-xl bg-surface-container-low border border-outline-variant/40 px-3 py-2 text-sm text-on-surface">
                                <option value="todas">Todas las abiertas</option><option value="por_contactar">Solo por contactar</option><option value="por_determinar">Solo por determinar</option>
                            </select>
                        </label>
                        <label class="text-xs font-semibold text-secondary">Para
                            <select name="para" class="mt-1 w-full rounded-xl bg-surface-container-low border border-outline-variant/40 px-3 py-2 text-sm text-on-surface">
                                <option value="">Repartir entre consultores/as (arriendo / venta)</option>
                                <?php foreach ($s['assignable'] as $person): ?><option value="<?php echo esc_attr($person['id']); ?>"><?php echo esc_html('Todas a ' . $person['name']); ?></option><?php endforeach; ?>
                            </select>
                        </label>
                        <div class="sm:col-span-3 flex justify-end"><button type="submit" class="rounded-xl bg-primary text-white px-4 py-2.5 text-sm font-semibold">Redistribuir</button></div>
                    </form>
                </section>
            <?php endif; ?>
            <?php if ($is_control && self::current_user_can_bulk_update()): ?>
                <section class="rounded-2xl border border-surface-container bg-surface-container-low p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div>
                        <h3 class="text-sm font-semibold text-on-surface flex items-center gap-2"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">inventory_2</span>Depurar años anteriores</h3>
                        <p class="text-xs text-secondary mt-1">
                            <?php if ((int) $s['antiguas'] > 0): ?>
                                <strong class="text-on-surface"><?php echo $num($s['antiguas']); ?></strong> siguen abiertas desde antes del 1 de enero de 2026<?php
                                $parts = [];
                                foreach ($s['antiguas_estado'] as $state => $count) $parts[] = ($labels[$state] ?? $state) . ': ' . number_format_i18n((int) $count);
                                echo $parts ? ' (' . esc_html(implode(' · ', $parts)) . ')' : ''; ?>. Se cierran como «<?php echo esc_html(Workflow::OLD_REASON); ?>»; conservan su historial y se pueden reabrir una por una.
                            <?php else: ?>
                                No queda nada abierto de antes del 1 de enero de 2026: el seguimiento es solo de este año.
                            <?php endif; ?>
                        </p>
                    </div>
                    <?php if ((int) $s['antiguas'] > 0) echo $tool('data-precap-purge-old data-count="' . (int) $s['antiguas'] . '"', 'Marcar ' . $num($s['antiguas']) . ' no efectivas'); ?>
                </section>
            <?php endif; ?>
        </div>
        <footer class="flex flex-wrap justify-end gap-3 p-5 border-t border-surface-container bg-surface-container-low">
            <button type="button" class="rounded-xl px-4 py-2 text-sm text-secondary bg-surface-container-lowest border border-outline-variant/40" <?php echo $close; ?>>Cerrar</button>
            <?php echo $go('pendientes:1', 'rounded-xl bg-primary text-white px-4 py-2 text-sm font-semibold', 'Ver todos los pendientes'); ?>
        </footer>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Precaptaciones por estado del contacto con los demás filtros (las píldoras muestran cuántas hay en cada uno).
     * @return array<string,int>
     */
    private static function state_counts(string $table, array $filters, bool $is_control): array
    {
        global $wpdb;
        [$where, $values] = self::build_where($table, ['estado_contacto' => ''] + $filters, $is_control);
        $sql = 'SELECT (' . self::contact_state_expression($table) . ") AS estado, COUNT(*) AS total FROM {$table} {$where} GROUP BY estado";
        $counts = [];
        foreach ($wpdb->get_results($values ? $wpdb->prepare($sql, $values) : $sql, ARRAY_A) ?: [] as $row) {
            $counts[(string) ($row['estado'] ?? '')] = (int) ($row['total'] ?? 0);
        }
        return $counts;
    }

    /** Píldoras de estado con su conteo (activa como en Inmuebles). Devuelve cuántas quedan con el filtro actual. */
    private static function render_state_pills(string $table, array $filters, bool $is_control): int
    {
        $counts = self::state_counts($table, $filters, $is_control);
        $all = array_sum($counts);
        $current = array_key_exists($filters['estado_contacto'] ?? '', Workflow::LABELS) ? (string) $filters['estado_contacto'] : '';
        foreach (([''=>'Todos'] + Workflow::LABELS) as $value => $label) {
            $active = $current === (string) $value;
            echo '<button type="button" data-precap-contact-filter="' . esc_attr((string) $value) . '"' . ($active ? ' class="is-active"' : '') . ' aria-pressed="' . ($active ? 'true' : 'false') . '">'
                . '<span>' . esc_html($label) . '</span><span class="precap-pill-count">' . esc_html(number_format_i18n($value === '' ? $all : ($counts[$value] ?? 0))) . '</span></button>';
        }
        return $current === '' ? $all : ($counts[$current] ?? 0);
    }

    private static function total_label(int $total): string
    {
        return number_format_i18n($total) . ($total === 1 ? ' precaptación' : ' precaptaciones');
    }

    /** Derive historical contact states from the recorded response, without inventing a call. */
    private static function contact_state_expression(string $table): string
    {
        $parts = [];
        foreach (['resultado', 'razones'] as $logical) {
            $column = self::column_for($table, $logical);
            if ($column) $parts[] = "LOWER(COALESCE(`{$column}`, ''))";
        }
        $no_answer = [];
        foreach ($parts as $part) {
            // INSTR avoids placeholder ambiguity in the inherited SQL adapter.
            foreach (['no contest', 'no respon', 'buzón', 'buzon', 'sin respuesta'] as $term) $no_answer[] = "INSTR(TRIM({$part}), '{$term}') = 1";
        }
        $contact_column = self::column_for($table, 'contactado');
        $contact = $contact_column ? "LOWER(TRIM(COALESCE(`{$contact_column}`, '')))" : "''";
        $observations = self::column_for($table, 'observaciones');
        if ($observations) {
            $empty_management = array_map(static fn(string $part): string => "TRIM({$part}) = ''", $parts);
            foreach (['no contest', 'no respon', 'buzón', 'buzon', 'sin respuesta'] as $term) {
                $no_answer[] = '(' . implode(' AND ', $empty_management ?: ['1=1']) . " AND {$contact} NOT IN ('si','sí','1') AND INSTR(LOWER(TRIM(COALESCE(`{$observations}`, ''))), '{$term}') = 1)";
            }
        }
        $merit_column = self::column_for($table, 'merece_ticket');
        $followup = $merit_column ? "LOWER(TRIM(COALESCE(`{$merit_column}`, ''))) = 'seguir llamando'" : '1=0';
        $has_result = [];
        foreach (['resultado', 'razones', 'seguimiento'] as $logical) {
            $column = self::column_for($table, $logical);
            if ($column) $has_result[] = "TRIM(COALESCE(`{$column}`, '')) NOT IN ('', 'No', 'no', '0')";
        }
        $merit_pending = $merit_column ? "LOWER(TRIM(COALESCE(`{$merit_column}`, ''))) = 'si'" : '1=0';
        $tasks = [];
        $reason_column = self::column_for($table, 'razones');
        if ($reason_column) $tasks[] = "LOWER(TRIM(COALESCE(`{$reason_column}`, ''))) IN ('ticket creado','tarea creada')";
        foreach (['id_ticket_asignado','ticket_asignado','id_ticket','ticket','numero_de_ticket','url_ticket','url_ticket_precap'] as $candidate) {
            $col = self::first_existing_column($table, [$candidate]);
            if ($col) $tasks[] = "TRIM(COALESCE(`{$col}`, '')) NOT IN ('', '0')";
        }
        $flag = self::column_for($table, 'tiene_ticket');
        if ($flag) $tasks[] = "LOWER(TRIM(COALESCE(`{$flag}`, ''))) IN ('si','sí','1','true')";
        $confirmed = Module::history()->expression($table, 'state');
        $confirmed = "CASE WHEN {$confirmed} = 'contactado' AND {$merit_pending} THEN 'pendiente_tarea' ELSE {$confirmed} END";
        return "CASE WHEN (" . implode(' OR ', $tasks ?: ['1=0']) . " ) THEN 'convertida' ELSE COALESCE(" . Module::workflow()->expression($table, 'status') . ', ' . $confirmed . ", CASE WHEN (" . implode(' OR ', $no_answer ?: ['1=0']) . ") THEN 'no_contesto'
            WHEN $merit_pending THEN 'pendiente_tarea'
            WHEN {$followup} THEN 'seguimiento'
            WHEN {$contact} IN ('si', 'sí', '1') THEN 'contactado'
            WHEN (" . implode(' OR ', $has_result ?: ['1=0']) . ") THEN 'seguimiento'
            ELSE 'por_llamar' END) END";
    }

    private static function contact_state(string $table, array $row): array
    {
        $process = Module::workflow()->get((int) ($row['_ID'] ?? 0));
        if ($process) $row['process_status'] = $process['status'];
        $state = Module::workflow()->status($row);
        return [$state, Workflow::LABELS[$state] ?? $state];
    }

    private static function render_filters(string $table, array $filters, bool $is_control): void
    {
        $active_filters = self::active_filter_count($filters);
        ?>
        <form class="precaptaciones__filtros rounded-lg border border-surface-container bg-white shadow-sm" method="post" data-precaptaciones-filters>
            <input type="hidden" name="precaptaciones_id" value="<?php echo esc_attr($filters['id']); ?>"><input type="hidden" name="precaptaciones_pendientes" value="<?php echo esc_attr($filters['pendientes']); ?>"><div class="precap-primary-filters">
                <label class="precaptaciones__campo precap-search min-w-0">
                    <span class="mb-2 block text-sm font-bold text-on-surface">Buscar</span>
                    <input class="precaptaciones__control" type="search" name="precaptaciones_buscar" value="<?php echo esc_attr($filters['buscar']); ?>" placeholder="Contacto, direccion, barrio, referencia o tarea">
                </label>

                <label class="precaptaciones__campo"><span>Estado del contacto</span><select class="precaptaciones__control" name="precaptaciones_estado_contacto" aria-label="Estado del contacto">
                    <?php foreach (([''=>'Todos los estados'] + Workflow::LABELS) as $value => $label): ?><option value="<?php echo esc_attr($value); ?>" <?php selected($filters['estado_contacto'], $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
                </select></label>
                <label class="precaptaciones__campo"><span>Agenda de llamadas</span><select class="precaptaciones__control" name="precaptaciones_agenda">
                    <?php foreach ([''=>'Todas','programadas'=>'Llamadas programadas','vencidas'=>'Llamadas vencidas','hoy'=>'Llamadas de hoy','proximas'=>'Por vencer en 24 horas'] as $value => $label): ?><option value="<?php echo esc_attr($value); ?>" <?php selected($filters['agenda'], $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
                </select></label>
                <?php self::render_distinct_select($table, 'tipo_inmueble', 'Tipo de inmueble', 'precaptaciones_tipo_inmueble', $filters['tipo_inmueble'], 'Todos los tipos'); ?>
                <?php self::render_distinct_select($table, 'barrio', 'Barrio', 'precaptaciones_barrio', $filters['barrio'], 'Todos los barrios'); ?>
                <?php if ($is_control): ?><label class="precaptaciones__campo"><span>Funcionario</span><?php self::render_user_select($table, 'precaptaciones_funcionario', $filters['funcionario']); ?></label><?php endif; ?>
            </div>
            <div id="precap-filter-fields" class="precaptaciones__filtros-grid" hidden>
                <fieldset class="precaptaciones__grupo min-w-0">
                    <legend class="mb-2 text-sm font-bold text-on-surface">Fecha (Desde / Hasta)</legend>
                    <div class="precaptaciones__fecha grid grid-cols-2 gap-2">
                        <input class="precaptaciones__control" type="date" name="precaptaciones_fecha_desde" value="<?php echo esc_attr($filters['fecha_desde']); ?>" aria-label="Fecha desde">
                        <input class="precaptaciones__control" type="date" name="precaptaciones_fecha_hasta" value="<?php echo esc_attr($filters['fecha_hasta']); ?>" aria-label="Fecha hasta">
                    </div>
                </fieldset>

                <label class="precaptaciones__campo min-w-0">
                    <span class="mb-2 block text-sm font-bold text-on-surface">Celular</span>
                    <input class="precaptaciones__control" type="search" name="precaptaciones_celular" value="<?php echo esc_attr($filters['celular']); ?>" placeholder="Escribe un celular">
                </label>

                <label class="precaptaciones__campo min-w-0">
                    <span class="mb-2 block text-sm font-bold text-on-surface">Tarea</span>
                    <input class="precaptaciones__control" type="search" name="precaptaciones_ticket" value="<?php echo esc_attr($filters['ticket']); ?>" placeholder="Escribe un numero">
                </label>

                <?php self::render_distinct_select($table, 'contactado', 'Contactado?', 'precaptaciones_contactado', $filters['contactado'], 'Elige una opcion'); ?>
                <?php self::render_distinct_select($table, 'merece_ticket', '¿Merece tarea?', 'precaptaciones_merece_ticket', $filters['merece_ticket'], 'Elige una opcion'); ?>
                <?php self::render_distinct_select($table, 'tiene_ticket', '¿Tiene tarea?', 'precaptaciones_tiene_ticket', $filters['tiene_ticket'], 'Selecciona una opcion'); ?>

                <?php self::render_distinct_select($table, 'ruta', 'Ruta', 'precaptaciones_ruta', $filters['ruta'], 'Elige una opcion'); ?>
                <?php self::render_distinct_select($table, 'categoria', 'Categoria', 'precaptaciones_categoria', $filters['categoria'], 'Selecciona una categoria'); ?>

                <?php if ($is_control) : ?>
                    <?php self::render_distinct_select($table, 'promocionado_por', 'Promocionado por', 'precaptaciones_promocionado_por', $filters['promocionado_por'], 'Elige una opcion'); ?>
                    <?php self::render_distinct_select($table, 'competencia', 'Competencia', 'precaptaciones_competencia', $filters['competencia'], 'Elige una opcion'); ?>
                    <?php self::render_distinct_select($table, 'origen', 'Origen', 'precaptaciones_origen', $filters['origen'], 'Selecciona uno'); ?>
                    <?php self::render_distinct_select($table, 'razones', 'Razon', 'precaptaciones_razones', $filters['razones'], 'Elige una opcion'); ?>
                    <?php self::render_distinct_select($table, 'seguimiento', 'Tuvo seguimiento?', 'precaptaciones_seguimiento', $filters['seguimiento'], 'Elige una opcion'); ?>
                <?php endif; ?>
            </div>

            <div class="precaptaciones__acciones-filtro flex flex-wrap items-center gap-3 border-t border-surface-container bg-surface-container-low px-5 py-4">
                <button class="precaptaciones__boton-filtrar inline-flex min-h-11 items-center justify-center rounded-xl bg-primary px-5 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-primary/90 focus:outline-none focus:ring-4 focus:ring-primary/20" type="submit">
                    Filtrar
                </button>
                <button class="precaptaciones__boton-limpiar inline-flex min-h-11 items-center justify-center rounded-lg border border-outline-variant/40 bg-white px-5 py-2 text-sm font-bold text-on-surface no-underline transition hover:bg-surface-container focus:outline-none focus:ring-4 focus:ring-primary/20" type="button" data-precaptaciones-clear-filters>
                    Limpiar filtros
                </button>
                <button type="button" class="precap-collapse" data-precap-collapse aria-expanded="false" aria-controls="precap-filter-fields">Más filtros ⌄</button>
                <span class="precaptaciones__filtros-activos" data-precaptaciones-active-filters><?php echo esc_html(number_format_i18n($active_filters)); ?> activos</span>
            </div>
        </form>
        <?php
    }

    private static function render_table_head(bool $is_control): void
    {
        ?>
        <tr>
            <th>Acciones</th>
            <th>Evidencia</th>
            <th>Fechas</th>
            <?php if ($is_control) : ?>
                <th>Funcionario</th>
            <?php endif; ?>
            <th>Barrio</th>
            <th>Tipo de inmueble</th>
            <th>Categoria</th>
            <th>Contacto / Resultado</th>
            <th>Razón / Detalle</th>
            <th>Tarea</th>
        </tr>
        <?php
    }

    private static function render_row(string $table, array $row, bool $is_control): void
    {
        $id = self::row_value($table, $row, ['_ID', 'id_precaptacion']);
        $employee_id = self::row_value($table, $row, ['id_empleado', 'cct_author_id', 'captador_precat']);
        if (!$employee_id) {
            $employee_id = get_current_user_id();
        }
        $process = Module::workflow()->get((int) $id);
        // Solo responde quien puede (Module::canHandle): todo el equipo con ese alcance, los demás solo lo suyo.
        $can_handle = Module::canHandle($row);
        $actions_locked = !$can_handle || !Module::policy()->canAct('precaptacion_editar') || self::row_actions_locked($table, $row);
        $has_ticket = self::row_has_ticket($table, $row);
        $reason_value = self::row_value($table, $row, ['razones', 'razones_precap', 'razon']);
        $merece_ticket_value = self::row_value($table, $row, ['merece_ticket', 'merece_ticket_precat', 'merece_ticket_precap', 'efectivo']);
        ?>
        <tr data-precaptaciones-row-id="<?php echo esc_attr((string) $id); ?>" data-precaptaciones-actions-locked="<?php echo $actions_locked ? '1' : '0'; ?>" data-precaptaciones-has-ticket="<?php echo $has_ticket ? '1' : '0'; ?>" data-precaptaciones-reason="<?php echo esc_attr($reason_value); ?>" data-precaptaciones-merece-ticket="<?php echo esc_attr($merece_ticket_value); ?>">
            <td class="precaptaciones__acciones">
                <button class="precaptaciones__detalle" type="button" data-precaptaciones-modal-open="precaptaciones-detalle-modal-<?php echo esc_attr((string) $id); ?>" title="Ver detalles de precaptacion" aria-label="Ver detalles de precaptacion">
                    Detalles
                </button>
                <?php if ($can_handle && Module::policy()->canAct('precaptacion_ticket') && self::contact_state($table, $row)[0] === 'pendiente_tarea') : ?><button class="precaptaciones__editar" type="button" data-precaptaciones-modal-open="precaptaciones-ticket-modal-<?php echo (int) $id; ?>">Crear tarea</button><?php endif; ?>
                <?php if (!$actions_locked) : ?>
                    <button class="precaptaciones__editar inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-[#ffc23d] px-3 py-2 text-sm font-black text-[#061d49] no-underline shadow-sm transition hover:bg-[#ffd36d] focus:outline-none focus:ring-4 focus:ring-[#ffc23d]/40" type="button" data-precaptaciones-modal-open="precaptaciones-precap-modal-<?php echo esc_attr((string) $id); ?>" title="Editar resultado de precaptacion" aria-label="Editar resultado de precaptacion">
                        <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none">
                            <path d="M12 20h9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                            <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/>
                        </svg>
                        Editar
                    </button>
                <?php endif; ?>
                <?php if ($is_control && !$actions_locked && self::current_user_can_bulk_update()) : ?>
                    <button
                        class="precaptaciones__duplicada"
                        type="button"
                        data-precaptaciones-duplicada
                        data-id="<?php echo esc_attr((string) $id); ?>"
                        data-nonce="<?php echo esc_attr(wp_create_nonce('precaptaciones_marcar_duplicada')); ?>"
                        title="Marcar como precaptacion duplicada"
                        aria-label="Marcar como precaptacion duplicada"
                    >
                        Duplicada
                    </button>
                    <button
                        class="precaptaciones__sin-informacion"
                        type="button"
                        data-precaptaciones-sin-informacion
                        data-id="<?php echo esc_attr((string) $id); ?>"
                        data-nonce="<?php echo esc_attr(wp_create_nonce('precaptaciones_marcar_sin_informacion')); ?>"
                        title="Marcar como precaptacion sin informacion"
                        aria-label="Marcar como precaptacion sin informacion"
                    >
                        <span>Sin</span>
                        <span>informacion</span>
                    </button>
                <?php endif; ?>
                <?php if (self::can_transfer($table, $row)) : ?>
                    <button class="precaptaciones__trasladar" type="button" data-precaptaciones-modal-open="precaptaciones-traslado-modal-<?php echo esc_attr((string) $id); ?>" data-scm-tip="Trasladar" data-scm-tip-detail="Pasa la precaptación a otra persona para que la llame. Quien la registró la sigue teniendo como suya.">
                        <span class="material-symbols-outlined" aria-hidden="true">move_up</span>Trasladar
                    </button>
                <?php endif; ?>
            </td>
            <td><?php echo self::render_evidence($table, $row); ?></td>
            <td class="precap-dates"><div class="precap-date-group"><div><small>Registro</small></div><div><time><?php echo esc_html(self::registration_date($table, $row)); ?></time></div></div><div class="precap-date-group"><div><small>Última respuesta</small></div><div><time><?php echo esc_html(self::response_date($table, $row)); ?></time></div></div></td>
            <?php if ($is_control) : ?>
                <td><div class="precap-employee"><span class="precap-avatar" aria-hidden="true"><?php echo esc_html(mb_strtoupper(mb_substr(self::employee_name($employee_id), 0, 1))); ?></span><strong><?php echo esc_html(self::employee_name($employee_id)); ?></strong></div></td>
            <?php endif; ?>
            <td><?php echo esc_html(self::row_value($table, $row, ['barrio', 'sector'])); ?></td>
            <td><span class="precap-property-badge"><?php echo esc_html(self::row_value($table, $row, ['tipo_inmueble', 'tipo_de_inmueble'])); ?></span></td>
            <td><span class="precap-category-badge"><?php echo esc_html(self::row_value($table, $row, ['categoria', 'categoria_inmueble'])); ?></span></td>
            <td class="precap-contact-cell"><?php [$state, $state_label] = self::contact_state($table, $row); $management = Module::history()->latest((int) $id); ?><span class="precap-contact-badge precap-contact-badge--<?php echo esc_attr($state); ?>"><?php echo esc_html($state_label); ?></span><?php if ($process): ?><small class="precap-history-note">Llamadas: <?php echo (int) $process['attempts']; ?> · Sin respuesta: <?php echo (int) $process['unanswered']; ?>/3</small><?php endif; ?><?php $callers = Module::history()->callers((int) $id); $first_contact = self::first_contact((int) $id); if ($first_contact): ?><small class="precap-history-note">Contactó: <?php echo esc_html(self::caller_label($first_contact)); ?></small><?php elseif ($callers['call']): ?><small class="precap-history-note">Última llamada: <?php echo esc_html(self::caller_label($callers['call'])); ?></small><?php endif; ?><?php $caller = Module::workflow()->responsible($row); $registrar = trim(self::row_value($table, $row, ['id_empleado', 'cct_author_id', 'captador_precat'])); if ($caller !== '' && $registrar !== '' && $caller !== $registrar): ?><small class="precap-history-note precap-transferred">Trasladada · la llama <?php echo esc_html(self::employee_name($caller)); ?></small><?php endif; ?><?php if (!$management && $state !== 'por_llamar'): ?><small class="precap-history-note">Estado histórico por verificar</small><?php endif; ?><?php if ($management && $management['next_contact_at'] && !$has_ticket && $state !== 'cerrada'): ?><small class="precap-history-note">Próxima llamada: <?php echo esc_html(self::format_date($management['next_contact_at'])); ?></small><?php endif; ?><p><?php echo esc_html(self::display_text(self::row_value($table, $row, ['resultado']))); ?></p></td>
            <td><?php echo esc_html(self::display_text($reason_value)); ?></td>
            <td><span class="precap-ticket-badge"><?php echo self::render_ticket($table, $row) ?: 'Sin tarea'; ?></span></td>
        </tr>
        <?php
    }

    /**
     * Quién logró el contacto: el primero guardado en el proceso (Workflow::apply, contacted_by); si la precaptación es de
     * antes y no lo tiene, el último contacto del historial.
     */
    private static function first_contact(int $id): ?array
    {
        $process = Module::workflow()->get($id) ?? [];
        if (trim((string) ($process['contacted_by'] ?? '')) !== '') return ['employee_id'=>(string) $process['contacted_by'], 'recorded_at'=>(string) ($process['contacted_at'] ?? '')];
        return Module::history()->callers($id)['contact'];
    }

    /** «Nombre · fecha» de quien hizo esa llamada (ManagementHistory::callers), o vacío si no hay. */
    private static function caller_label(?array $entry): string
    {
        if (!$entry || trim((string) ($entry['employee_id'] ?? '')) === '') return '';
        return self::employee_name((string) $entry['employee_id']) . ' · ' . self::format_date((string) $entry['recorded_at']);
    }

    private static function format_date(string $raw): string
    {
        if ($raw === '' || $raw === '0' || str_starts_with($raw, '0000-')) return '';
        try {
            $zone = new \DateTimeZone('America/Bogota');
            $date = is_numeric($raw)
                ? (new \DateTimeImmutable('@' . (string) (int) ((float) $raw > 9999999999 ? (float) $raw / 1000 : (float) $raw)))->setTimezone($zone)
                : new \DateTimeImmutable($raw, $zone);
            return $date->setTimezone($zone)->format('d/m/Y H:i');
        } catch (\Exception $exception) { return ''; }
    }

    private static function registration_date(string $table, array $row): string
    {
        foreach (['fecha', 'cct_created', '_created'] as $column) {
            $formatted = self::format_date(self::row_value($table, $row, [$column]));
            if ($formatted !== '') return $formatted;
        }
        return 'No registrada';
    }

    private static function response_date(string $table, array $row): string
    {
        return self::format_date(self::row_value($table, $row, ['cct_modified'])) ?: 'No registrada';
    }

    private static function render_detail_modal(string $table, array $row, bool $is_control): void
    {
        $id = self::row_value($table, $row, ['_ID', 'id_precaptacion']);
        $employee_id = self::row_value($table, $row, ['id_empleado', 'cct_author_id', 'captador_precat']);
        if (!$employee_id) {
            $employee_id = get_current_user_id();
        }

        $modal_id = 'precaptaciones-detalle-modal-' . $id;
        $fields = [
            'Fecha de registro' => self::registration_date($table, $row),
            'Última respuesta' => self::response_date($table, $row),
            'Última gestión confirmada' => self::format_date((string) (Module::history()->latest((int) $id)['recorded_at'] ?? '')),
            'Captador del registro' => self::employee_name($employee_id),
            'Responsable de llamadas' => self::employee_name(Module::workflow()->responsible($row)),
            // Primer contacto guardado en el proceso (Workflow::apply); si es de antes, el último del historial.
            'Contactado por' => self::caller_label(self::first_contact((int) $id)),
            'Tarea creada por' => self::caller_label(!empty(Module::workflow()->get((int) $id)['converted_by']) ? ['employee_id'=>Module::workflow()->get((int) $id)['converted_by'], 'recorded_at'=>(string) Module::workflow()->get((int) $id)['converted_at']] : null),
            'Última llamada por' => self::caller_label(Module::history()->callers((int) $id)['call']),
            'Llamadas registradas' => (string) (Module::workflow()->get((int) $id)['attempts'] ?? 0),
            'Intentos sin respuesta' => (string) (Module::workflow()->get((int) $id)['unanswered'] ?? 0) . '/3',
            'Motivo de cierre' => (string) (Module::workflow()->get((int) $id)['closure_reason'] ?? ''),
            'Estado de la tarea' => (string) (Module::workflow()->task($row)['estado_comercial'] ?? ''),
            'Ruta' => self::row_value($table, $row, ['ruta', 'numero_ruta']),
            'Barrio' => self::row_value($table, $row, ['barrio', 'sector']),
            'Direccion' => self::row_value($table, $row, ['direccion', 'direccion_inmueble']),
            'Referencia' => self::row_value($table, $row, ['referencia', 'referencia_inmueble']),
            'Tipo de inmueble' => self::row_value($table, $row, ['tipo_inmueble', 'tipo_de_inmueble']),
            'Categoria' => self::row_value($table, $row, ['categoria', 'categoria_inmueble']),
            'Contacto' => self::row_value($table, $row, ['contacto', 'nombre_contacto', 'nombre_del_contacto']),
            'Correo' => self::row_value($table, $row, ['correo', 'email']),
            'Celular' => self::row_value($table, $row, ['celular', 'celular_precat', 'telefono']),
            'Observaciones' => self::row_value($table, $row, ['observaciones', 'resultado_observaciones_precat']),
            'Resultado' => self::row_value($table, $row, ['resultado']),
            'Razon' => self::row_value($table, $row, ['razones', 'razones_precap', 'razon']),
            'Contactado' => self::row_value($table, $row, ['contactado']),
            'Merece tarea' => self::row_value($table, $row, ['merece_ticket']),
            'Tiene tarea' => self::row_value($table, $row, ['tiene_ticket']),
            'Tarea' => (string) (Module::workflow()->task($row)['_ID'] ?? ''),
            'Origen' => self::row_value($table, $row, ['origen']),
            'Promocionado por' => self::serialized_choice_label(self::row_value($table, $row, ['promocionado_por', 'promocionado'])),
            'Competencia' => self::serialized_choice_label(self::row_value($table, $row, ['competencia', 'competencias', 'competencia_precat'])),
            'Seguimiento' => self::row_value($table, $row, ['seguimiento', 'tuvo_seguimiento']),
            'PPH' => self::pph_name(self::row_value($table, $row, ['id_pph'])),
            'Bandera' => self::row_value($table, $row, ['bandera']),
        ];
        ?>
        <div class="precaptaciones-precap-modal" id="<?php echo esc_attr($modal_id); ?>" role="dialog" aria-modal="true" aria-labelledby="<?php echo esc_attr($modal_id); ?>-title" hidden>
            <div class="precaptaciones-precap-modal__backdrop" data-precaptaciones-modal-close></div>
            <div class="precaptaciones-precap-modal__panel" role="document">
                <div class="precaptaciones-precap-modal__header">
                    <div>
                        <p class="precaptaciones-precap-modal__eyebrow">Precaptacion #<?php echo esc_html((string) $id); ?></p>
                        <h2 id="<?php echo esc_attr($modal_id); ?>-title">Detalle de la precaptación</h2>
                    </div>
                    <button class="precaptaciones-precap-modal__close" type="button" data-precaptaciones-modal-close aria-label="Cerrar detalles">
                        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none">
                            <path d="M6 6l12 12M18 6 6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                        </svg>
                    </button>
                </div>
                <div class="precap-detail-body">
                    <?php [$contact_state, $contact_label] = self::contact_state($table, $row); ?>
                    <div class="precap-detail-summary"><?php echo self::render_evidence($table, $row); ?><div><strong><?php echo esc_html($fields['Contacto'] ?: 'Contacto por identificar'); ?></strong><p><?php echo esc_html($fields['Direccion'] ?: $fields['Barrio']); ?></p><span class="precap-contact-badge precap-contact-badge--<?php echo esc_attr($contact_state); ?>"><?php echo esc_html($contact_label); ?></span></div></div>
                    <?php foreach ([
                        'Inmueble y ubicación'=>['Tipo de inmueble','Categoria','Barrio','Direccion','Referencia','Ruta'],
                        'Información de contacto'=>['Contacto','Celular','Correo','Origen','Promocionado por','Competencia','PPH'],
                        'Gestión comercial'=>['Fecha de registro','Última respuesta','Última gestión confirmada','Captador del registro','Responsable de llamadas','Contactado por','Última llamada por','Tarea creada por','Llamadas registradas','Intentos sin respuesta','Motivo de cierre','Estado de la tarea','Observaciones','Resultado','Razon','Contactado','Merece tarea','Tiene tarea','Tarea','Seguimiento'],
                    ] as $group => $labels): ?>
                    <section class="precap-detail-section"><h3><?php echo esc_html($group); ?></h3><dl class="precaptaciones-detalle">
                        <?php foreach ($labels as $label): $value = $fields[$label] ?? ''; if (trim((string) $value) === '') continue; ?>
                        <div class="precaptaciones-detalle__item <?php echo strlen((string) $value) > 80 ? 'precaptaciones-detalle__item--wide' : ''; ?>"><dt><?php echo esc_html($label); ?></dt><dd><?php echo esc_html(self::display_text((string) $value)); ?></dd></div>
                        <?php endforeach; ?>
                    </dl></section>
                    <?php endforeach; ?>
                    <section class="precap-detail-section"><h3>Historial de gestiones</h3>
                    <?php $entries = Module::history()->entries((int) $id); if (!$entries): ?><p class="precap-history-note">No hay gestiones confirmadas en este módulo. El estado anterior es histórico y debe verificarse.</p><?php endif; ?>
                    <?php foreach ($entries as $entry): ?><article class="precap-history-entry"><strong><?php echo esc_html(self::format_date($entry['recorded_at'])); ?> · <?php echo esc_html($entry['event_type'] ?? 'histórica'); ?> · Ciclo <?php echo (int) ($entry['cycle'] ?? 0); ?> · <?php echo esc_html(self::employee_name($entry['employee_id'])); ?></strong><p><?php echo esc_html(['contactado'=>'Contestó','no_contesto'=>'No contestó','por_llamar'=>'Sin llamada realizada'][$entry['outcome']]); ?> · <?php echo esc_html($entry['merit'] === 'Seguir llamando' ? 'Seguir llamando' : 'Merece tarea: ' . $entry['merit']); ?></p><p><?php echo esc_html($entry['reason']); ?></p><p><?php echo esc_html($entry['result']); ?></p><?php if ($entry['next_contact_at']): ?><small>Próxima llamada: <?php echo esc_html(self::format_date($entry['next_contact_at'])); ?></small><?php endif; ?></article><?php endforeach; ?>
                    </section>
                </div>
                <div class="precaptaciones-precap-modal__footer">
                    <button class="precaptaciones-precap-modal__secondary" type="button" data-precaptaciones-modal-close>Cerrar</button>
                </div>
            </div>
        </div>
        <?php
    }

    private static function render_edit_modal(string $table, array $row): void
    {
        $id = self::row_value($table, $row, ['_ID', 'id_precaptacion']);
        $employee_id = self::row_value($table, $row, ['id_empleado', 'cct_author_id', 'captador_precat']);
        if (!$employee_id) {
            $employee_id = get_current_user_id();
        }

        $id_pph = self::row_value($table, $row, ['id_pph']);
        $origen = self::row_value($table, $row, ['origen']);
        $bandera = self::row_value($table, $row, ['bandera']);
        $is_pph = absint($id_pph) > 0 && strtolower(trim($origen)) === 'club pph';
        $contacto = self::row_value($table, $row, ['contacto', 'nombre_contacto', 'nombre_del_contacto']);
        $correo = self::row_value($table, $row, ['correo', 'email']);
        $celular = self::row_value($table, $row, ['celular', 'celular_precat', 'telefono']);
        $resultado = self::row_value($table, $row, ['resultado']);
        $merece_ticket = self::row_value($table, $row, ['merece_ticket']);
        $process = Module::workflow()->get((int) $id) ?? [];
        $unanswered = (int) ($process['unanswered'] ?? 0);
        $latest = Module::history()->latest((int) $id);
        $can_ticket = Module::policy()->canAct('precaptacion_ticket');
        $modal_id = 'precaptaciones-precap-modal-' . $id;
        ?>
        <div class="precaptaciones-precap-modal precap-edit-modal" id="<?php echo esc_attr($modal_id); ?>" role="dialog" aria-modal="true" aria-labelledby="<?php echo esc_attr($modal_id); ?>-title" hidden>
            <div class="precaptaciones-precap-modal__backdrop" data-precaptaciones-modal-close></div>
            <div class="precaptaciones-precap-modal__panel" role="document">
                <div class="precaptaciones-precap-modal__header">
                    <div class="precap-edit-title">
                        <span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">phone_in_talk</span></span>
                        <div>
                            <p class="precaptaciones-precap-modal__eyebrow">Precaptación #<?php echo esc_html((string) $id); ?><?php echo $contacto !== '' ? ' · ' . esc_html($contacto) : ''; ?></p>
                            <h2 id="<?php echo esc_attr($modal_id); ?>-title">Editar resultado</h2>
                            <p class="precap-edit-lead">Responde en orden: qué hiciste, si contestó y qué sigue. Solo aparece lo que hace falta.</p>
                        </div>
                    </div>
                    <button class="precaptaciones-precap-modal__close" type="button" data-precaptaciones-modal-close aria-label="Cerrar popup">
                        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none">
                            <path d="M6 6l12 12M18 6 6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                        </svg>
                    </button>
                </div>

                <form class="precaptaciones-precap-modal__form precap-edit" data-precaptaciones-precap-form data-precap-unanswered="<?php echo $unanswered; ?>" data-precap-merit="<?php echo esc_attr($merece_ticket); ?>">
                    <input type="hidden" name="action" value="precaptaciones_actualizar">
                    <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce('precaptaciones_actualizar')); ?>">
                    <input type="hidden" name="id_precaptacion" value="<?php echo esc_attr((string) $id); ?>">
                    <input type="hidden" name="gestion_version" value="<?php echo (int) ($latest['id'] ?? 0); ?>">
                    <input type="hidden" name="id_pph" value="<?php echo esc_attr($id_pph); ?>">
                    <input type="hidden" name="id_empleado" value="<?php echo esc_attr((string) $employee_id); ?>">
                    <input type="hidden" name="fecha" value="<?php echo esc_attr((string) time()); ?>">
                    <input type="hidden" name="origen" value="<?php echo esc_attr($origen); ?>">
                    <input type="hidden" name="bandera" value="<?php echo esc_attr($bandera); ?>">

                    <fieldset class="precap-edit-step">
                        <legend><span class="precap-edit-num">1</span>¿Qué hiciste?</legend>
                        <div class="precap-chips">
                            <label class="precap-chip"><input type="radio" name="tipo_gestion" value="llamada" required checked><span>Llamé al propietario</span></label>
                            <label class="precap-chip"><input type="radio" name="tipo_gestion" value="administrativa"><span>Solo corregir sus datos</span></label>
                        </div>
                        <p class="precap-edit-help">Corregir datos no cuenta como llamada ni gasta intentos.</p>
                    </fieldset>

                    <fieldset class="precap-edit-step" data-precap-step="outcome">
                        <legend><span class="precap-edit-num">2</span>¿Contestó?</legend>
                        <div class="precap-chips">
                            <label class="precap-chip"><input type="radio" name="resultado_contacto" value="contactado" required><span>Sí, hablé con el propietario</span></label>
                            <label class="precap-chip"><input type="radio" name="resultado_contacto" value="no_contesto"><span>No contestó</span></label>
                        </div>
                        <p class="precap-edit-help">Llamadas sin respuesta seguidas: <strong><?php echo $unanswered; ?> de 3</strong>. Al tercer intento sin respuesta se cierra sola.</p>
                    </fieldset>

                    <p class="precap-edit-note precap-edit-note--warn" data-precap-step="third" hidden><span class="material-symbols-outlined" aria-hidden="true">info</span>Es el tercer intento sin respuesta: al guardar, la precaptación se cierra como «<?php echo esc_html(Workflow::REASONS[0]); ?>».</p>

                    <fieldset class="precap-edit-step" data-precap-step="merit" hidden>
                        <legend><span class="precap-edit-num">3</span>¿Qué sigue?</legend>
                        <div class="precap-chips">
                            <?php if ($can_ticket) : ?><label class="precap-chip"><input type="radio" name="merece_ticket" value="Si" data-precaptaciones-merece-ticket required><span>Merece tarea</span></label><?php endif; ?>
                            <label class="precap-chip"><input type="radio" name="merece_ticket" value="Seguir llamando" data-precaptaciones-merece-ticket><span>Seguir llamando</span></label>
                            <label class="precap-chip"><input type="radio" name="merece_ticket" value="No" data-precaptaciones-merece-ticket><span>No avanza</span></label>
                        </div>
                        <p class="precap-edit-help"><?php echo $can_ticket ? 'Con «Merece tarea», al guardar se abre la creación de la tarea: créala de una vez, el informe mide los días de la precaptación a la tarea.' : '«No avanza» cierra la precaptación con su motivo.'; ?></p>
                    </fieldset>

                    <div class="precap-edit-grid">
                        <label data-precap-step="motivo" hidden><span>¿Por qué no avanza? <b aria-hidden="true">*</b></span><select class="precaptaciones__control" name="motivo_cierre"><option value="">Selecciona el motivo</option><?php foreach (Workflow::reasons() as $reason): ?><option><?php echo esc_html($reason); ?></option><?php endforeach; ?></select><small>Es la razón que ve el informe en «¿Por qué no avanzan?».</small></label>
                        <label data-precap-step="otro" hidden><span>¿Cuál es el motivo? <b aria-hidden="true">*</b></span><input class="precaptaciones__control" type="text" name="motivo_otro" maxlength="60" autocomplete="off" placeholder="Escríbelo en máximo <?php echo (int) \SCM\Commercial\CommercialTaskReasons::OTHER_MAX_WORDS; ?> palabras"><small>Si es nuevo, se agrega a la lista para elegirlo la próxima vez.</small></label>
                        <label data-precap-step="next" hidden><span>Próxima llamada <b aria-hidden="true">*</b></span><input class="precaptaciones__control" type="datetime-local" name="proximo_contacto" value="<?php echo esc_attr(str_replace(' ', 'T', substr((string) ($latest['next_contact_at'] ?? ''), 0, 16))); ?>"><small>Queda en el calendario y en Pendientes.</small></label>
                        <label data-precap-step="assign" data-precaptaciones-asignar-ticket hidden><span>Asignar la tarea a</span><?php self::render_task_assignee('id_empleado_2', $row); ?></label>
                    </div>

                    <?php if ($is_pph) : ?>
                        <p class="precap-edit-note" data-precaptaciones-pph-note><span class="material-symbols-outlined" aria-hidden="true">workspace_premium</span><span><strong>Club PPH:</strong> usa «Seguir llamando» para continuar la gestión. Los puntos por inmueble no efectivo se registran una sola vez, cuando el propietario contestó y eliges «No avanza».</span></p>
                    <?php endif; ?>

                    <label class="precap-edit-notes">
                        <span><span data-precap-notes-label>Notas de la llamada</span> <b aria-hidden="true">*</b></span>
                        <textarea class="precaptaciones__control" name="resultado" rows="4" required placeholder="Qué dijo el propietario, qué acordaron o qué datos cambiaste."></textarea>
                        <?php if (trim($resultado) !== '') : ?><small>Última nota: <?php echo esc_html(self::display_text($resultado)); ?></small><?php endif; ?>
                    </label>

                    <details class="precap-edit-contact" data-precap-contact>
                        <summary><span class="material-symbols-outlined" aria-hidden="true">contact_phone</span>Datos del contacto <small>Ábrelo si hay que corregirlos</small></summary>
                        <div class="precap-edit-grid">
                            <label><span>Contacto</span><input class="precaptaciones__control" type="text" name="contacto" value="<?php echo esc_attr($contacto); ?>" autocomplete="name"></label>
                            <label><span>Correo</span><input class="precaptaciones__control" type="email" name="correo" value="<?php echo esc_attr($correo); ?>" autocomplete="email"></label>
                            <label><span>Celular</span><input class="precaptaciones__control" type="tel" name="celular" value="<?php echo esc_attr($celular); ?>" autocomplete="tel"></label>
                        </div>
                    </details>

                    <div class="precaptaciones-precap-modal__message" data-precaptaciones-form-message aria-live="polite"></div>

                    <div class="precaptaciones-precap-modal__footer">
                        <button class="precaptaciones-precap-modal__secondary" type="button" data-precaptaciones-modal-close>Cancelar</button>
                        <button class="precaptaciones-precap-modal__primary" type="submit">Guardar respuesta</button>
                    </div>
                </form>
            </div>
        </div>
        <?php
    }

    /** @var array{arriendo:list<array<string,mixed>>,venta:list<array<string,mixed>>}|null */
    private static ?array $transfer_targets = null;

    /**
     * A quién se puede trasladar una precaptación: los mismos que reciben lo de un retirado (receivers): consultores/as
     * activos de arriendo o de venta cuyo cargo puede gestionar precaptaciones.
     * @return array{arriendo:list<array<string,mixed>>,venta:list<array<string,mixed>>}
     */
    public static function transfer_targets(): array
    {
        return self::$transfer_targets ??= self::receivers(self::staff_directory());
    }

    public static function is_transfer_target(string $id): bool
    {
        foreach (self::transfer_targets() as $people) {
            foreach ($people as $person) if ((string) $person['id'] === $id) return true;
        }
        return false;
    }

    /** Se traslada lo abierto y sin tarea, si quien la ve puede gestionarla. */
    private static function can_transfer(string $table, array $row): bool
    {
        return Module::policy()->canAct('precaptacion_editar') && Module::canHandle($row) && !self::row_actions_locked($table, $row)
            && !self::row_has_ticket($table, $row) && !in_array(self::contact_state($table, $row)[0], ['cerrada', 'convertida'], true);
    }

    /**
     * Trasladar: otra persona la llama (pasa a ser la responsable); quien la registró sigue como captador/a, la ve en Mis
     * precaptaciones y le cuenta en los informes. Primero se ofrecen los consultores/as del negocio de la precaptación.
     */
    private static function render_transfer_modal(string $table, array $row): void
    {
        $id = (int) self::row_value($table, $row, ['_ID', 'id_precaptacion']);
        $registrar = self::row_value($table, $row, ['id_empleado', 'cct_author_id', 'captador_precat']);
        $current = Module::workflow()->responsible($row);
        $category = self::normalize_words(self::row_value($table, $row, ['categoria', 'categoria_inmueble']));
        $kind = str_contains($category, 'arriendo') && !str_contains($category, 'venta') ? 'arriendo' : (str_contains($category, 'venta') && !str_contains($category, 'arriendo') ? 'venta' : '');
        $groups = self::transfer_targets();
        if ($kind === 'arriendo') $groups = ['arriendo' => $groups['arriendo'], 'venta' => $groups['venta']];
        else $groups = ['venta' => $groups['venta'], 'arriendo' => $groups['arriendo']];
        $modal_id = 'precaptaciones-traslado-modal-' . $id;
        $contact = self::row_value($table, $row, ['contacto', 'nombre_contacto', 'nombre_del_contacto']);
        ?>
        <div class="precaptaciones-precap-modal precap-edit-modal" id="<?php echo esc_attr($modal_id); ?>" role="dialog" aria-modal="true" aria-labelledby="<?php echo esc_attr($modal_id); ?>-title" hidden>
            <div class="precaptaciones-precap-modal__backdrop" data-precaptaciones-modal-close></div>
            <div class="precaptaciones-precap-modal__panel" role="document">
                <div class="precaptaciones-precap-modal__header">
                    <div class="precap-edit-title">
                        <span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">move_up</span></span>
                        <div>
                            <p class="precaptaciones-precap-modal__eyebrow">Precaptación #<?php echo $id; ?><?php echo $contact !== '' ? ' · ' . esc_html($contact) : ''; ?></p>
                            <h2 id="<?php echo esc_attr($modal_id); ?>-title">Trasladar precaptación</h2>
                            <p class="precap-edit-lead">Pásala a quien debe llamarla, por ejemplo un inmueble de venta a un consultor/a de venta.</p>
                        </div>
                    </div>
                    <button class="precaptaciones-precap-modal__close" type="button" data-precaptaciones-modal-close aria-label="Cerrar popup">
                        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none"><path d="M6 6l12 12M18 6 6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                    </button>
                </div>
                <form class="precaptaciones-precap-modal__form precap-edit" data-precap-transfer-form>
                    <input type="hidden" name="action" value="precaptaciones_trasladar">
                    <input type="hidden" name="nonce" value="<?php echo esc_attr(Module::nonce()); ?>">
                    <input type="hidden" name="id_precaptacion" value="<?php echo $id; ?>">
                    <p class="precap-edit-note"><span class="material-symbols-outlined" aria-hidden="true">info</span><span>La registró <strong><?php echo esc_html(self::employee_name($registrar)); ?></strong>: sigue contando como suya en los informes y la sigue viendo en Mis precaptaciones. Hoy la llama <strong><?php echo esc_html(self::employee_name($current)); ?></strong>; desde el traslado la llama quien elijas, con su historial completo.</span></p>
                    <div class="precap-edit-grid">
                        <label><span>¿Quién la llama ahora? <b aria-hidden="true">*</b></span>
                            <select class="precaptaciones__control" name="responsable" required>
                                <option value="">Elige a quién</option>
                                <?php foreach ($groups as $group => $people) : if ($people === []) continue; ?>
                                    <optgroup label="<?php echo esc_attr('Consultores/as de ' . $group . ($group === $kind ? ' · la precaptación es de ' . $group : '')); ?>">
                                        <?php foreach ($people as $person) : if ((string) $person['id'] === $current) continue; ?>
                                            <option value="<?php echo esc_attr((string) $person['id']); ?>"><?php echo esc_html((string) $person['name']); ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endforeach; ?>
                            </select>
                            <small>Categoría de la precaptación: <?php echo esc_html(self::row_value($table, $row, ['categoria', 'categoria_inmueble']) ?: 'sin categoría'); ?>.</small>
                        </label>
                        <label><span>Motivo del traslado <b aria-hidden="true">*</b></span>
                            <input class="precaptaciones__control" type="text" name="motivo" maxlength="200" required autocomplete="off" placeholder="Ej.: es un inmueble de venta">
                            <small>Queda en el historial de gestiones.</small>
                        </label>
                    </div>
                    <div class="precaptaciones-precap-modal__message" data-precaptaciones-form-message aria-live="polite"></div>
                    <div class="precaptaciones-precap-modal__footer">
                        <button class="precaptaciones-precap-modal__secondary" type="button" data-precaptaciones-modal-close>Cancelar</button>
                        <button class="precaptaciones-precap-modal__primary" type="submit">Trasladar</button>
                    </div>
                </form>
            </div>
        </div>
        <?php
    }

    private static function render_ticket_modal(string $table, array $row): void
    {
        $id = self::row_value($table, $row, ['_ID', 'id_precaptacion']);
        $employee_id = self::row_value($table, $row, ['id_empleado', 'cct_author_id', 'captador_precat']);
        if (!$employee_id) {
            $employee_id = get_current_user_id();
        }

        $contacto = self::row_value($table, $row, ['contacto', 'nombre_contacto', 'nombre_del_contacto']);
        $correo = self::row_value($table, $row, ['correo', 'email']);
        $celular = self::row_value($table, $row, ['celular', 'celular_precat', 'telefono']);
        $id_pph = self::row_value($table, $row, ['id_pph']);
        $origen = self::row_value($table, $row, ['origen']);
        $indicativo = self::row_value($table, $row, ['indicativo', 'pais_indicativo', 'codigo_pais']);
        $tipo_inmueble = self::row_value($table, $row, ['tipo_inmueble', 'tipo_de_inmueble']);
        $categoria = self::row_value($table, $row, ['categoria', 'categoria_inmueble']);
        $direccion = self::row_value($table, $row, ['direccion', 'direccion_inmueble']);
        $barrio = self::row_value($table, $row, ['barrio', 'sector']);
        $modal_id = 'precaptaciones-ticket-modal-' . $id;
        ?>
        <div class="precaptaciones-precap-modal" id="<?php echo esc_attr($modal_id); ?>" role="dialog" aria-modal="true" aria-labelledby="<?php echo esc_attr($modal_id); ?>-title" data-precaptaciones-ticket-modal hidden>
            <div class="precaptaciones-precap-modal__backdrop" data-precaptaciones-modal-close></div>
            <div class="precaptaciones-precap-modal__panel" role="document">
                <div class="precaptaciones-precap-modal__header">
                    <div>
                        <p class="precaptaciones-precap-modal__eyebrow">Precaptacion #<?php echo esc_html((string) $id); ?></p>
                        <h2 id="<?php echo esc_attr($modal_id); ?>-title">Crear tarea comercial</h2>
                    </div><button class="precaptaciones-precap-modal__close" type="button" data-precaptaciones-modal-close aria-label="Cerrar creación de tarea">×</button>
                </div>

                <form class="precaptaciones-precap-modal__form" data-precaptaciones-ticket-form>
                    <input type="hidden" name="action" value="precaptaciones_crear_ticket">
                    <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce('precaptaciones_crear_ticket')); ?>">
                    <input type="hidden" name="id_precaptacion" value="<?php echo esc_attr((string) $id); ?>">
                    <input type="hidden" name="id_pph" value="<?php echo esc_attr($id_pph); ?>">
                    <input type="hidden" name="id_empleado" value="<?php echo esc_attr((string) $employee_id); ?>">

                    <div class="precaptaciones-precap-modal__grid">
                        <label class="precaptaciones-precap-modal__wide">
                            <span>Asignar a</span>
                            <?php self::render_task_assignee('asignado', $row); ?>
                        </label>

                        <label>
                            <span>Nombre propietario o solicitante</span>
                            <input class="precaptaciones__control" type="text" name="solicitante" value="<?php echo esc_attr($contacto); ?>" readonly>
                        </label>

                        <label>
                            <span>Correo propietario o solicitante</span>
                            <input class="precaptaciones__control" type="email" name="correo_solicitante" value="<?php echo esc_attr($correo); ?>" readonly>
                        </label>

                        <label>
                            <span>Celular propietario o solicitante</span>
                            <input class="precaptaciones__control" type="tel" name="celular_solicitante" value="<?php echo esc_attr($celular); ?>" readonly>
                        </label>

                        <label>
                            <span>Pais / indicativo</span>
                            <?php self::render_value_label_select('indicativo', self::country_indicativo_options(), $indicativo, 'Elige un pais'); ?>
                        </label>

                        <label>
                            <span>Prioridad</span>
                            <input class="precaptaciones__control" type="text" name="prioridad" value="Prioridad comercial" readonly>
                        </label>

                        <label>
                            <span>Tema de ayuda</span>
                            <input class="precaptaciones__control" type="text" name="tema_ayuda" value="Captacion" readonly>
                        </label>

                        <label>
                            <span>Tipo de inmueble</span>
                            <?php self::render_simple_select('tipo_inmueble', self::ticket_tipo_inmueble_options($table, $tipo_inmueble), $tipo_inmueble, 'Seleccionar tipo de inmueble'); ?>
                        </label>

                        <label>
                            <span>Destinacion</span>
                            <?php self::render_simple_select('destinacion', self::ticket_destinacion_options($categoria), $categoria, 'Seleccionar destinacion'); ?>
                        </label>

                        <label>
                            <span>Medio</span>
                            <input class="precaptaciones__control" type="text" name="medio" value="<?php echo esc_attr($origen); ?>" readonly>
                        </label>

                        <label class="precaptaciones-precap-modal__wide">
                            <span>Asunto</span>
                            <input class="precaptaciones__control" type="text" name="asunto" value="<?php echo esc_attr(trim('Precaptacion comercial ' . $tipo_inmueble . ' ' . $barrio)); ?>">
                        </label>

                        <label class="precaptaciones-precap-modal__wide">
                            <span>Resumen</span>
                            <textarea class="precaptaciones__control" name="descripcion" rows="5"><?php echo esc_textarea(trim('Direccion: ' . $direccion . "\nBarrio: " . $barrio . "\nOrigen: " . $origen)); ?></textarea>
                        </label>
                    </div>

                    <div class="precaptaciones-precap-modal__message" data-precaptaciones-ticket-message aria-live="polite"></div>

                    <div class="precaptaciones-precap-modal__footer">
                        <button class="precaptaciones-precap-modal__secondary" type="button" data-precaptaciones-modal-close>Continuar después</button><button class="precaptaciones-precap-modal__primary" type="submit">Crear tarea comercial</button>
                    </div>
                </form>
            </div>
        </div>
        <?php
    }

    private static function distinct_values_for_candidates(string $table, array $candidates): array
    {
        $column = self::first_existing_column($table, $candidates);
        if (!$column) {
            return [];
        }

        return self::distinct_values($table, $column);
    }

    private static function render_select_options(array $options, string $selected, bool $include_selected = true): void
    {
        $options = $include_selected ? array_merge([$selected], $options) : $options;
        $options = array_values(array_unique(array_filter($options, 'strlen')));
        foreach ($options as $option) {
            printf(
                '<option value="%1$s" %2$s>%3$s</option>',
                esc_attr((string) $option),
                selected($selected, (string) $option, false),
                esc_html(self::display_text((string) $option))
            );
        }
    }

    private static function render_simple_select(string $name, array $options, string $selected, string $placeholder): void
    {
        ?>
        <select class="precaptaciones__control" name="<?php echo esc_attr($name); ?>">
            <option value=""><?php echo esc_html($placeholder); ?></option>
            <?php self::render_select_options($options, $selected); ?>
        </select>
        <?php
    }

    private static function render_value_label_select(string $name, array $options, string $selected, string $placeholder): void
    {
        ?>
        <select class="precaptaciones__control" name="<?php echo esc_attr($name); ?>">
            <option value=""><?php echo esc_html($placeholder); ?></option>
            <?php foreach ($options as $option) : ?>
                <option value="<?php echo esc_attr((string) $option['value']); ?>" <?php selected((string) $selected, (string) $option['value']); ?>>
                    <?php echo esc_html(self::display_text($option['label'])); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php
    }

    private static function ticket_tipo_inmueble_options(string $table, string $selected): array
    {
        static $cache = [];

        if (!isset($cache[$table])) {
            $cache[$table] = self::distinct_values_for_candidates($table, ['tipo_inmueble', 'tipo_de_inmueble']);
        }

        return array_merge([$selected], $cache[$table]);
    }

    private static function ticket_destinacion_options(string $selected): array
    {
        return array_merge([$selected], ['Arriendo', 'Venta', 'Arriendo o venta']);
    }

    private static function country_indicativo_options(): array
    {
        global $wpdb;

        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        $table = self::paises_table();
        if (!$table) {
            return $cache = [];
        }

        $name_col = self::first_existing_column($table, ['nombre', 'pais', 'country']);
        $value_col = self::first_existing_column($table, ['indicativo', 'codigo', 'phone_code']);
        if (!$name_col || !$value_col) {
            return $cache = [];
        }

        $rows = $wpdb->get_results("SELECT {$name_col} AS label, {$value_col} AS value FROM {$table} WHERE {$name_col} IS NOT NULL AND TRIM({$name_col}) <> '' AND {$value_col} IS NOT NULL AND TRIM({$value_col}) <> '' ORDER BY {$name_col} ASC", ARRAY_A);
        $options = [];
        foreach ($rows ?: [] as $row) {
            $label = trim((string) ($row['label'] ?? ''));
            $value = trim((string) ($row['value'] ?? ''));
            if ($label === '' || $value === '') {
                continue;
            }

            $options[$value] = [
                'label' => $label,
                'value' => $value,
            ];
        }

        return $cache = array_values($options);
    }

    private static function paises_table(): string
    {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        foreach (['jet_cct_paises', 'jet_cct_pais', 'paises', 'pais'] as $name) {
            $table = self::table_name($name);
            if (self::table_exists($table)) {
                return $cache = $table;
            }
        }

        return $cache = '';
    }

    /**
     * A quién va la tarea de la precaptación. Si es de quien está en sesión (o no ve todo el equipo), queda a su nombre y
     * no se puede cambiar (Module::taskAssigneeLocked, que el servidor vuelve a aplicar); si no, se elige y empieza en el
     * responsable de la precaptación.
     */
    private static function render_task_assignee(string $name, array $row): void
    {
        if (Module::taskAssigneeLocked($row)) {
            $me = \SCM\Core\Auth::employeeId();
            ?>
            <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($me); ?>">
            <span class="precap-assign-fixed"><span class="material-symbols-outlined" aria-hidden="true">lock</span><strong><?php echo esc_html(self::employee_name($me)); ?></strong></span>
            <small>La precaptación es tuya: la tarea queda a tu cargo.</small>
            <?php
            return;
        }
        self::render_ticket_employee_select($name, Module::workflow()->responsible($row));
    }

    private static function render_ticket_employee_select(string $name, string $selected): void
    {
        $employees = self::active_funcionarios();
        ?>
        <select class="precaptaciones__control" name="<?php echo esc_attr($name); ?>">
            <option value="">Elige una opcion</option>
            <?php foreach ($employees as $employee) : ?>
                <option value="<?php echo esc_attr((string) $employee['value']); ?>" <?php selected((string) $selected, (string) $employee['value']); ?>>
                    <?php echo esc_html($employee['label']); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php
    }

    private static function active_funcionarios(): array
    {
        global $wpdb;

        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        $table = self::funcionarios_table();
        if (!$table) {
            return $cache = [];
        }

        $id_col = self::first_existing_column($table, ['id_empleado']);
        $name_col = self::first_existing_column($table, ['nombre', 'display_name', 'nombre_funcionario', 'funcionario', 'nombre_empleado', 'empleado', 'nombres']);
        $active_col = self::first_existing_column($table, ['activo', 'funcionario_activo', 'funcionario-activo', 'empleado_activo', 'empleado-activo', 'estado', 'estado_funcionario', 'estatus']);
        if (!$id_col || !$name_col || !$active_col) {
            return $cache = [];
        }

        $rows = $wpdb->get_results(
            "SELECT * FROM {$table} WHERE LOWER(TRIM({$active_col})) IN ('si', 'sí', '1', 'activo', 'active') ORDER BY {$name_col} ASC",
            ARRAY_A
        );

        $employees = [];
        foreach ($rows ?: [] as $row) {
            $value = (string) ($row[$id_col] ?? '');
            $label = trim((string) ($row[$name_col] ?? ''));
            if ($value === '' || $label === '') {
                continue;
            }

            $employees[] = [
                'label' => $label,
                'value' => $value,
            ];
        }

        return $cache = $employees;
    }

    private static function funcionario_data($id): array
    {
        global $wpdb;

        $id = trim((string) $id);
        $table = self::funcionarios_table();
        if ($id === '' || !$table) {
            return [];
        }

        $id_col = self::first_existing_column($table, ['id_empleado']);
        if (!$id_col) {
            return [];
        }

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE {$id_col} = %s LIMIT 1", $id), ARRAY_A);
        if (!$row) {
            return [];
        }

        $name_col = self::first_existing_column($table, ['nombre', 'display_name', 'nombre_funcionario', 'funcionario', 'nombre_empleado', 'empleado', 'nombres']);
        $email_col = self::first_existing_column($table, ['user_email', 'correo', 'email', 'correo_empleado', 'correo_funcionario']);
        $phone_col = self::first_existing_column($table, ['celular', 'telefono', 'celular_empleado', 'celular_funcionario']);

        return [
            'celular' => $phone_col ? (string) ($row[$phone_col] ?? '') : '',
            'correo' => $email_col ? (string) ($row[$email_col] ?? '') : '',
            'nombre' => $name_col ? (string) ($row[$name_col] ?? '') : '',
            'user_id' => (string) ($row[$id_col] ?? $id),
        ];
    }

    private static function pph_name($id_pph): string
    {
        global $wpdb;

        $id_pph = absint($id_pph);
        if (!$id_pph) {
            return '';
        }

        static $cache = [];
        if (isset($cache[$id_pph])) {
            return $cache[$id_pph];
        }

        $table = self::table_name('jet_cct_club_pph');
        if (!self::table_exists($table)) {
            return $cache[$id_pph] = (string) $id_pph;
        }

        $name_col = self::first_existing_column($table, ['nombre', 'nombre_pph', 'solicitante']);
        if (!$name_col) {
            return $cache[$id_pph] = (string) $id_pph;
        }

        $name = trim((string) $wpdb->get_var($wpdb->prepare("SELECT {$name_col} FROM {$table} WHERE _ID = %d LIMIT 1", $id_pph)));

        return $cache[$id_pph] = ($name !== '' ? $name : (string) $id_pph);
    }

    private static function funcionarios_table(): string
    {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        foreach (['jet_cct_funcionarios', 'jet_cct_funcionario', 'jet_cct_empleados', 'jet_cct_empleado'] as $name) {
            $table = self::table_name($name);
            if (self::table_exists($table)) {
                return $cache = $table;
            }
        }

        return $cache = '';
    }

    private static function render_ticket(string $table, array $row): string
    {
        $ticket = self::row_value($table, $row, ['ticket', 'numero_de_ticket']);
        $url = self::row_value($table, $row, ['url_ticket', 'url_ticket_precap']);
        $assigned_ticket_id = self::row_value($table, $row, ['id_ticket_asignado', 'ticket_asignado', 'id_ticket']);
        $reason = self::row_value($table, $row, ['razones', 'razones_precap', 'razon']);
        if (!$assigned_ticket_id && $ticket && strtolower(remove_accents(trim($reason))) === 'ticket creado') {
            $assigned_ticket_id = $ticket;
        }

        if (!$ticket && !$url && !$assigned_ticket_id) {
            return '';
        }

        if ($assigned_ticket_id) {
            $ticket_url = \SCM\Commercial\Calls\CommercialCallsNotifier::panelUrl((int) $assigned_ticket_id);

            return sprintf(
                // Se abre en la ventana de la tarea del panel (precaptacion.js → SCMOpenCase), no en otra pestaña.
                '<a class="precaptaciones__ticket-boton" href="%s" data-precap-open-task="%d" data-scm-tip="Ver tarea" data-scm-tip-detail="Abre la tarea aquí mismo, en su ventana.">Ver tarea</a>',
                esc_url($ticket_url),
                (int) $assigned_ticket_id
            );
        }

        if ($url) {
            return sprintf(
                '<a class="precaptaciones__ticket-boton" href="%s" target="_blank" rel="noopener">%s</a>',
                esc_url($url),
                esc_html($ticket ?: 'Ver')
            );
        }

        return esc_html($ticket);
    }

    private static function row_actions_locked(string $table, array $row): bool
    {
        if ((Module::workflow()->get((int) ($row['_ID'] ?? 0))['status'] ?? '') === 'cerrada') return true;
        return self::row_has_ticket($table, $row);
    }

    public static function row_has_ticket(string $table, array $row): bool
    {
        $reason = self::normalize_choice(self::row_value($table, $row, ['razones', 'razones_precap', 'razon']));
        if (in_array($reason, ['ticket creado', 'tarea creada'], true)) {
            return true;
        }

        $tiene_ticket = self::normalize_choice(self::row_value($table, $row, ['tiene_ticket', 'ticket_creado', 'con_ticket']));
        if (in_array($tiene_ticket, ['si', '1', 'true'], true)) {
            return true;
        }

        foreach ([
            'id_ticket_asignado',
            'id_ticket-asignado',
            'id_ticket asignado',
            'ticket_asignado',
            'ticket-asignado',
            'ticket asignado',
            'id_ticket',
            'id-ticket',
            'id ticket',
            'ticket',
            'numero_de_ticket',
            'numero-ticket',
            'numero ticket',
            'ticket_id',
            'id_del_ticket',
            'url_ticket',
            'url_ticket_precap',
        ] as $field) {
            $ticket = trim(self::row_value($table, $row, [$field]));
            if ($ticket !== '' && $ticket !== '0') return true;
        }
        return false;
    }

    private static function normalize_choice(string $value): string
    {
        return strtolower(remove_accents(trim($value)));
    }

    private static function render_evidence(string $table, array $row): string
    {
        $urls = self::row_media_urls($table, $row);
        if (!$urls) {
            return '<span class="precaptaciones__sin-evidencia">Sin evidencia</span>';
        }

        $count = count($urls);
        $json = wp_json_encode(array_values($urls));
        if (!$json) {
            return '';
        }

        return sprintf(
            '<button class="precaptaciones__evidencia-boton" type="button" data-precaptaciones-evidence="%1$s" aria-label="%2$s"><img class="precaptaciones__evidencia" src="%3$s" alt="Evidencia">%4$s</button>',
            esc_attr($json),
            esc_attr($count > 1 ? sprintf('Ver %d evidencias', $count) : 'Ver evidencia'),
            esc_url($urls[0]),
            $count > 1 ? '<span class="precaptaciones__evidencia-cuenta">+' . esc_html((string) ($count - 1)) . '</span>' : ''
        );
    }

    private static function row_media_urls(string $table, array $row): array
    {
        $urls = [];
        foreach (self::evidence_candidates() as $candidate) {
            $raw = self::row_value($table, $row, [$candidate]);
            if ($raw !== '') {
                self::collect_media_urls($raw, $urls);
            }
        }

        if ($urls) {
            return array_values(array_unique(array_filter($urls, 'strlen')));
        }

        foreach ($row as $column => $value) {
            if (!self::looks_like_media_column((string) $column) || !is_scalar($value)) {
                continue;
            }

            self::collect_media_urls((string) $value, $urls);
        }

        return array_values(array_unique(array_filter($urls, 'strlen')));
    }

    private static function evidence_candidates(): array
    {
        return [
            'evidencia',
            'evidencias',
            'evidencia_precat',
            'evidencia_precap',
            'evidencia_precaptacion',
            'evidencia_fotografica',
            'foto',
            'fotos',
            'fotografia',
            'fotografias',
            'imagen',
            'imagenes',
            'image',
            'images',
            'foto_inmueble',
            'imagen_inmueble',
            'foto_fachada',
            'fachada',
            'galeria',
            'galeria_fotos',
            'galeria_de_fotos',
            'media',
            'archivo',
            'archivos',
            'file',
            'files',
            'attachment',
            'attachments',
        ];
    }

    private static function looks_like_media_column(string $column): bool
    {
        $column = strtolower(remove_accents($column));
        foreach (['evidencia', 'foto', 'imagen', 'image', 'galeria', 'media', 'archivo', 'file', 'attachment', 'fachada'] as $needle) {
            if (strpos($column, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    private static function extract_media_urls(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        $urls = [];
        self::collect_media_urls($raw, $urls);

        return array_values(array_unique(array_filter($urls, 'strlen')));
    }

    private static function collect_media_urls($value, array &$urls): void
    {
        if (is_array($value)) {
            foreach (['url', 'guid', 'source_url', 'full', 'thumbnail'] as $key) {
                if (!empty($value[$key])) {
                    self::collect_media_urls($value[$key], $urls);
                }
            }
            foreach ($value as $item) {
                self::collect_media_urls($item, $urls);
            }
            return;
        }

        if (is_object($value)) {
            self::collect_media_urls((array) $value, $urls);
            return;
        }

        if (!is_scalar($value)) {
            return;
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return;
        }
        $raw = html_entity_decode(stripslashes($raw), ENT_QUOTES, get_bloginfo('charset') ?: 'UTF-8');

        if (is_numeric($raw)) {
            $url = wp_get_attachment_image_url((int) $raw, 'large');
            if ($url) {
                $urls[] = $url;
            }
            return;
        }

        if (strpos($raw, '/wp-content/uploads/') === 0) {
            $urls[] = home_url($raw);
            return;
        }

        if (strpos($raw, 'wp-content/uploads/') === 0) {
            $urls[] = home_url('/' . $raw);
            return;
        }

        if (filter_var($raw, FILTER_VALIDATE_URL)) {
            $urls[] = $raw;
            return;
        }

        if (preg_match('/^\d+([\s,|]+\d+)+$/', $raw)) {
            foreach (preg_split('/[\s,|]+/', $raw) as $attachment_id) {
                self::collect_media_urls($attachment_id, $urls);
            }
            return;
        }

        if (function_exists(__NAMESPACE__ . '\\maybe_unserialize')) {
            $unserialized = maybe_unserialize($raw);
            if (is_array($unserialized) || is_object($unserialized)) {
                self::collect_media_urls($unserialized, $urls);
                return;
            }
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            self::collect_media_urls($decoded, $urls);
        }

        if (preg_match_all('/https?:\/\/[^\s"\',\]]+/i', $raw, $matches)) {
            foreach ($matches[0] as $match) {
                $urls[] = rtrim($match, '\\');
            }
        }

        if (preg_match_all('/(?:\/)?wp-content\/uploads\/[^\s"\',\]]+/i', $raw, $matches)) {
            foreach ($matches[0] as $match) {
                $match = '/' . ltrim(rtrim($match, '\\'), '/');
                $urls[] = home_url($match);
            }
        }
    }

    private static function render_pagination(int $total, int $per_page, int $current_page): void
    {
        $pages = max(1, (int) ceil($total / $per_page));
        $start = $total ? min($total, ($current_page - 1) * $per_page + 1) : 0;
        $end = min($total, $current_page * $per_page);
        echo '<footer class="precap-results-footer"><p>Mostrando <strong>' . number_format_i18n($start) . ' a ' . number_format_i18n($end) . '</strong> de <strong>' . number_format_i18n($total) . '</strong> precaptaciones</p>';
        echo '<nav class="precaptaciones__paginacion" aria-label="Paginación de precaptaciones">';
        echo '<button type="button" data-precaptaciones-page="' . max(1, $current_page - 1) . '"' . ($current_page <= 1 ? ' disabled' : '') . '>Anterior</button>';
        $visible = array_unique(array_merge([1, $pages], range(max(1, $current_page - 1), min($pages, $current_page + 1))));
        sort($visible);
        $previous = 0;
        foreach ($visible as $i) {
            if ($previous && $i > $previous + 1) echo '<span aria-hidden="true">…</span>';
            echo '<button type="button" data-precaptaciones-page="' . $i . '" aria-label="Página ' . $i . '"' . ($i === $current_page ? ' class="is-active" aria-current="page"' : '') . '>' . $i . '</button>';
            $previous = $i;
        }
        echo '<button type="button" data-precaptaciones-page="' . min($pages, $current_page + 1) . '"' . ($current_page >= $pages ? ' disabled' : '') . '>Siguiente</button></nav></footer>';
    }

    private static function render_bulk_old_not_contacted_button(int $count): void
    {
        ?>
        <div class="precaptaciones__bulk">
            <button
                class="precaptaciones__bulk-button"
                type="button"
                data-precaptaciones-bulk-old-not-contacted
                data-count="<?php echo esc_attr((string) $count); ?>"
                data-nonce="<?php echo esc_attr(wp_create_nonce('precaptaciones_marcar_antiguas_no_contactadas')); ?>"
                <?php disabled($count <= 0); ?>
            >
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none">
                    <path d="M20 6 9 17l-5-5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                Marcar antiguas no contactadas
            </button>
            <span class="precaptaciones__bulk-count" data-precaptaciones-bulk-count>
                <?php echo esc_html(number_format_i18n($count)); ?> pendientes antes de 2026
            </span>
            <span class="precaptaciones__bulk-message" data-precaptaciones-bulk-message aria-live="polite"></span>
        </div>
        <?php
    }

    private static function render_bulk_promocionado_por_button(int $count): void
    {
        ?>
        <div class="precaptaciones__bulk">
            <button
                class="precaptaciones__bulk-button"
                type="button"
                data-precaptaciones-normalizar-promocionado
                data-count="<?php echo esc_attr((string) $count); ?>"
                data-nonce="<?php echo esc_attr(wp_create_nonce('precaptaciones_normalizar_promocionado_por')); ?>"
                <?php disabled($count <= 0); ?>
            >
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none">
                    <path d="M4 7h10M4 12h16M4 17h7" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                </svg>
                Normalizar promocionado por
            </button>
            <span class="precaptaciones__bulk-count" data-precaptaciones-bulk-count>
                <?php echo esc_html(number_format_i18n($count)); ?>
            </span>
            <span class="precaptaciones__bulk-message" data-precaptaciones-bulk-message aria-live="polite"></span>
        </div>
        <?php
    }

    private static function render_bulk_competencia_button(int $count): void
    {
        ?>
        <div class="precaptaciones__bulk">
            <button
                class="precaptaciones__bulk-button"
                type="button"
                data-precaptaciones-normalizar-competencia
                data-count="<?php echo esc_attr((string) $count); ?>"
                data-nonce="<?php echo esc_attr(wp_create_nonce('precaptaciones_normalizar_competencia')); ?>"
                <?php disabled($count <= 0); ?>
            >
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none">
                    <path d="M5 5h14M5 12h14M5 19h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                </svg>
                Normalizar competencia
            </button>
            <span class="precaptaciones__bulk-count" data-precaptaciones-bulk-count>
                <?php echo esc_html(number_format_i18n($count)); ?>
            </span>
            <span class="precaptaciones__bulk-message" data-precaptaciones-bulk-message aria-live="polite"></span>
        </div>
        <?php
    }

    private static function count_precaptaciones_anteriores_no_contactadas(string $table): int
    {
        global $wpdb;

        $parts = self::old_not_contacted_query_parts($table);
        if (!$parts) {
            return 0;
        }

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE {$parts['where']}",
            $parts['values']
        ));
    }

    private static function old_not_contacted_query_parts(string $table): array
    {
        $contactado_col = self::column_for($table, 'contactado');
        $date_col = self::first_existing_column($table, ['fecha', 'cct_created', '_created']);

        if (!$contactado_col || !$date_col) {
            return [];
        }

        $threshold_timestamp = strtotime('2026-01-01 00:00:00');
        $threshold_date = '2026-01-01';

        return [
            'contactado_col' => $contactado_col,
            'date_col' => $date_col,
            'where' => "LOWER(TRIM({$contactado_col})) = %s AND {$date_col} IS NOT NULL AND {$date_col} <> '' AND (({$date_col} REGEXP '^[0-9]+$' AND CAST({$date_col} AS UNSIGNED) < %d) OR ({$date_col} NOT REGEXP '^[0-9]+$' AND {$date_col} < %s))",
            'values' => ['no', $threshold_timestamp, $threshold_date],
        ];
    }

    private static function count_promocionado_por_por_normalizar(string $table): int
    {
        return self::count_serialized_choice_por_normalizar($table, 'promocionado_por');
    }

    private static function count_competencia_por_normalizar(string $table): int
    {
        return self::count_serialized_choice_por_normalizar($table, 'competencia');
    }

    private static function count_razon_creado_por_normalizar(string $table): int
    {
        global $wpdb;

        $column = self::column_for($table, 'razones');
        if (!$column) {
            return 0;
        }

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE LOWER(TRIM({$column})) = %s",
            'creado'
        ));
    }

    private static function normalizar_razon_creado(string $table): array
    {
        global $wpdb;

        $column = self::column_for($table, 'razones');
        if (!$column) {
            return [
                'error' => 'No se encontro la columna de razon.',
                'remaining' => 0,
                'updated' => 0,
            ];
        }

        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET {$column} = %s WHERE LOWER(TRIM({$column})) = %s",
            'Ticket creado',
            'creado'
        ));

        if ($updated === false) {
            return [
                'error' => 'Error al actualizar razones: ' . $wpdb->last_error,
                'remaining' => self::count_razon_creado_por_normalizar($table),
                'updated' => 0,
            ];
        }

        return [
            'error' => '',
            'remaining' => self::count_razon_creado_por_normalizar($table),
            'updated' => (int) $updated,
        ];
    }

    private static function count_serialized_choice_por_normalizar(string $table, string $logical): int
    {
        global $wpdb;

        $column = self::column_for($table, $logical);
        if (!$column) {
            return 0;
        }

        $values = $wpdb->get_col("SELECT {$column} FROM {$table} WHERE {$column} IS NOT NULL AND TRIM({$column}) <> ''");
        return count(array_filter($values, static fn($raw): bool => self::canonical_serialized_choice(trim((string) $raw)) !== (string) $raw));
    }

    private static function normalize_promocionado_por_values(string $table): array
    {
        return self::normalize_serialized_choice_values($table, 'promocionado_por', 'promocionado por');
    }

    private static function normalize_competencia_values(string $table): array
    {
        return self::normalize_serialized_choice_values($table, 'competencia', 'competencia');
    }

    private static function normalize_serialized_choice_values(string $table, string $logical, string $label): array
    {
        global $wpdb;

        $column = self::column_for($table, $logical);
        $id_col = self::first_existing_column($table, ['_ID', 'id_precaptacion', 'id']);
        if (!$column || !$id_col) {
            return [
                'error' => sprintf('Faltan columnas requeridas para %s o ID.', $label),
            ];
        }

        $rows = $wpdb->get_results("SELECT {$id_col} AS row_id, {$column} AS raw_value FROM {$table} WHERE {$column} IS NOT NULL AND TRIM({$column}) <> ''", ARRAY_A);
        $updated = 0;
        $scanned = 0;

        foreach ($rows ?: [] as $row) {
            $scanned++;
            $raw = (string) ($row['raw_value'] ?? '');
            if (trim($raw) === '') {
                continue;
            }

            $canonical = self::canonical_serialized_choice($raw);
            if ($canonical === $raw) {
                continue;
            }

            $row_id = (string) ($row['row_id'] ?? '');
            if ($row_id === '') {
                continue;
            }

            $result = $wpdb->update(
                $table,
                [$column => $canonical],
                [$id_col => $row_id],
                ['%s'],
                [ctype_digit($row_id) ? '%d' : '%s']
            );

            if ($result === false) {
                return [
                    'error' => sprintf('Error al normalizar %s: %s', $label, $wpdb->last_error),
                ];
            }

            $updated += (int) $result;
        }

        return [
            'error' => '',
            'remaining' => self::count_serialized_choice_por_normalizar($table, $logical),
            'scanned' => $scanned,
            'updated' => $updated,
        ];
    }

    private static function render_distinct_select(
        string $table,
        string $logical,
        string $label,
        string $name,
        string $selected,
        string $placeholder
    ): void {
        $column = self::column_for($table, $logical);
        if (!$column && $logical !== 'tiene_ticket') {
            return;
        }

        $options = $column ? self::distinct_values($table, $column) : ['Si', 'No'];
        if ($logical === 'tiene_ticket') {
            $options = array_values(array_unique(array_merge(['Si', 'No'], $options)));
        }
        if ($logical === 'razones') {
            $options = array_values(array_unique(array_merge(['Ticket creado', 'Precaptacion duplicada', 'Precaptacion sin informacion'], $options)));
        }
        $options = in_array($logical, ['promocionado_por', 'competencia'], true)
            ? self::serialized_choice_options($options, $selected)
            : array_map(static function ($option): array {
                return [
                    'label' => (string) $option,
                    'value' => (string) $option,
                ];
            }, $options);
        ?>
        <label class="precaptaciones__campo min-w-0">
            <span class="mb-2 block text-sm font-bold text-on-surface"><?php echo esc_html($label); ?></span>
            <select class="precaptaciones__control" name="<?php echo esc_attr($name); ?>">
                <option value=""><?php echo esc_html($placeholder); ?></option>
                <?php foreach ($options as $option) : ?>
                    <option value="<?php echo esc_attr($option['value']); ?>" <?php selected($selected, $option['value']); ?>>
                        <?php echo esc_html(self::display_text($option['label'])); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php
    }

    private static function render_user_select(string $table, string $name, string $selected): void
    {
        global $wpdb;

        $employee_col = self::first_existing_column($table, ['id_empleado', 'cct_author_id', 'captador_precat']);
        if (!$employee_col) {
            return;
        }

        $ids = $wpdb->get_col("SELECT DISTINCT {$employee_col} FROM {$table} WHERE {$employee_col} IS NOT NULL AND {$employee_col} <> '' ORDER BY {$employee_col} ASC");
        ?>
        <select class="precaptaciones__control" name="<?php echo esc_attr($name); ?>">
            <option value="">Elige un funcionario</option>
            <?php foreach ($ids as $id) : ?>
                <option value="<?php echo esc_attr((string) $id); ?>" <?php selected((string) $selected, (string) $id); ?>>
                    <?php echo esc_html(self::employee_name($id)); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php
    }

    private static function employee_name($user_id): string
    {
        if (!$user_id) {
            return '';
        }

        $funcionario = self::funcionario_data($user_id);
        if (!empty($funcionario['nombre'])) {
            return (string) $funcionario['nombre'];
        }

        $user = get_userdata((int) $user_id);
        if ($user) {
            return $user->display_name;
        }

        return (string) $user_id;
    }

    private static function read_filters(?array $source = null): array
    {
        $source = $source ?? $_GET;
        $keys = [
            'fecha_desde',
            'fecha_hasta',
            'buscar',
            'ticket',
            'celular',
            'funcionario',
            'contactado',
            'estado_contacto',
            'agenda',
            'pendientes',
            'id',
            'merece_ticket',
            'tiene_ticket',
            'seguimiento',
            'ruta',
            'tipo_inmueble',
            'categoria',
            'barrio',
            'promocionado_por',
            'competencia',
            'origen',
            'razones',
        ];

        $filters = [];
        foreach ($keys as $key) {
            $value = sanitize_text_field(wp_unslash($source['precaptaciones_' . $key] ?? ''));
            $filters[$key] = in_array($key, ['fecha_desde', 'fecha_hasta'], true) ? self::normalize_date_filter($value) : trim($value);
        }

        return $filters;
    }

    private static function build_where(string $table, array $filters, bool $is_control): array
    {
        $where = ['1=1'];
        $values = [];

        // Lo de una persona va exacto por su id_empleado (texto, sin pasarlo a número) y, si no se sabe quién es, no se ve nada.
        if (!$is_control) {
            $me = trim(\SCM\Core\Auth::employeeId());
            if ($me === '') {
                $where[] = '1=0';
            } else {
                [$condition, $params] = self::responsible_condition($table, $me);
                // También las que registró y trasladó a otra persona: siguen siendo suyas (solo las ve; las llama quien las recibió).
                if (self::first_existing_column($table, ['id_empleado'])) {
                    $condition = "({$condition} OR TRIM(COALESCE(`id_empleado`, '')) = %s)";
                    $params[] = $me;
                }
                $where[] = $condition;
                array_push($values, ...$params);
            }
        } elseif ($filters['funcionario'] !== '') {
            [$condition, $params] = self::responsible_condition($table, $filters['funcionario']);
            $where[] = $condition;
            array_push($values, ...$params);
        }

        $date_col = self::first_existing_column($table, ['fecha', 'cct_created', '_created']);
        self::add_date_filter($where, $values, $date_col, '>=', $filters['fecha_desde'], '00:00:00');
        self::add_date_filter($where, $values, $date_col, '<=', $filters['fecha_hasta'], '23:59:59');

        if ($filters['id'] !== '') { $where[] = '_ID = %d'; $values[] = absint($filters['id']); }
        if ($filters['pendientes'] === '1') {
            $state = self::contact_state_expression($table); $next = Module::history()->expression($table, 'next_contact_at');
            $where[] = "({$state}) NOT IN ('cerrada','convertida') AND (({$state}) IN ('por_llamar','no_contesto','seguimiento','pendiente_tarea') OR {$next} IS NOT NULL)";
        }
        self::add_search_filter($table, $where, $values, $filters['buscar']);
        if (in_array($filters['agenda'], ['programadas','vencidas','hoy','proximas'], true)) {
            $next = Module::history()->expression($table, 'next_contact_at');
            $where[] = "{$next} IS NOT NULL";
            $where[] = '(' . self::contact_state_expression($table) . ") NOT IN ('cerrada','convertida')";
            if (in_array($filters['agenda'], ['hoy','proximas'], true)) {
                $where[] = "{$next} > %s AND {$next} <= %s";
                $values[] = current_time('mysql'); $values[] = $filters['agenda'] === 'hoy' ? date('Y-m-d 23:59:59') : date('Y-m-d H:i:s', time() + 86400);
            }
            if ($filters['agenda'] === 'vencidas') { $where[] = "{$next} <= %s"; $values[] = current_time('mysql'); }
            // A task supersedes the precaptación's scheduled call.
            foreach (['id_ticket_asignado','ticket_asignado','id_ticket','ticket','numero_de_ticket','url_ticket','url_ticket_precap'] as $candidate) {
                $column = self::first_existing_column($table, [$candidate]);
                if ($column) $where[] = "TRIM(COALESCE(`{$column}`, '')) IN ('', '0')";
            }
            $ticketFlag = self::column_for($table, 'tiene_ticket');
            if ($ticketFlag) $where[] = "LOWER(TRIM(COALESCE(`{$ticketFlag}`, ''))) NOT IN ('si','sí','1','true')";
            $reasonColumn = self::column_for($table, 'razones');
            if ($reasonColumn) $where[] = "LOWER(TRIM(COALESCE(`{$reasonColumn}`, ''))) NOT IN ('ticket creado','tarea creada')";
        }
        if (array_key_exists($filters['estado_contacto'], Workflow::LABELS)) {
            $where[] = '(' . self::contact_state_expression($table) . ') = %s';
            $values[] = $filters['estado_contacto'];
        }
        self::add_like_filter($table, $where, $values, 'ticket', $filters['ticket']);
        self::add_like_filter($table, $where, $values, 'celular', $filters['celular']);
        self::add_exact_filter($table, $where, $values, 'contactado', $filters['contactado']);
        self::add_exact_filter($table, $where, $values, 'merece_ticket', $filters['merece_ticket']);
        self::add_ticket_status_filter($table, $where, $values, $filters['tiene_ticket']);
        self::add_exact_filter($table, $where, $values, 'seguimiento', $filters['seguimiento']);
        self::add_exact_filter($table, $where, $values, 'ruta', $filters['ruta']);
        self::add_exact_filter($table, $where, $values, 'tipo_inmueble', $filters['tipo_inmueble']);
        self::add_exact_filter($table, $where, $values, 'categoria', $filters['categoria']);
        self::add_exact_filter($table, $where, $values, 'barrio', $filters['barrio']);
        self::add_serialized_choice_filter($table, $where, $values, 'promocionado_por', $filters['promocionado_por']);
        self::add_serialized_choice_filter($table, $where, $values, 'competencia', $filters['competencia']);
        self::add_exact_filter($table, $where, $values, 'origen', $filters['origen']);
        self::add_exact_filter($table, $where, $values, 'razones', $filters['razones']);
        return ['WHERE ' . implode(' AND ', $where), $values];
    }

    private static function normalize_date_filter(string $value): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return '';
        }

        return $value;
    }

    private static function active_filter_count(array $filters): int
    {
        return count(array_filter($filters, static function ($value): bool {
            return trim((string) $value) !== '';
        }));
    }

    private static function add_date_filter(array &$where, array &$values, string $column, string $operator, string $date, string $time): void
    {
        if (!$column || $date === '') {
            return;
        }

        $timestamp = strtotime($date . ' ' . $time);
        if (!$timestamp) {
            return;
        }

        $datetime = $date . ' ' . $time;
        $text_boundary = $operator === '>=' ? $date : $datetime;
        $where[] = "(({$column} REGEXP '^[0-9]+$' AND CAST({$column} AS UNSIGNED) {$operator} %d) OR ({$column} NOT REGEXP '^[0-9]+$' AND {$column} {$operator} %s))";
        $values[] = $timestamp;
        $values[] = $text_boundary;
    }

    private static function add_search_filter(string $table, array &$where, array &$values, string $value): void
    {
        global $wpdb;

        if ($value === '') {
            return;
        }

        $columns = [];
        foreach (['ticket', 'celular', 'barrio', 'direccion', 'referencia', 'contacto', 'resultado', 'razones'] as $logical) {
            $column = self::column_for($table, $logical);
            if ($column) {
                $columns[$column] = $column;
            }
        }

        if (!$columns) {
            return;
        }

        $clauses = [];
        $needle = '%' . $wpdb->esc_like($value) . '%';
        foreach ($columns as $column) {
            $clauses[] = "{$column} LIKE %s";
            $values[] = $needle;
        }

        $where[] = '(' . implode(' OR ', $clauses) . ')';
    }

    private static function add_like_filter(string $table, array &$where, array &$values, string $logical, string $value): void
    {
        global $wpdb;

        if ($value === '') {
            return;
        }

        $column = self::column_for($table, $logical);
        if (!$column) {
            return;
        }

        $where[] = "{$column} LIKE %s";
        $values[] = '%' . $wpdb->esc_like($value) . '%';
    }

    private static function add_exact_filter(string $table, array &$where, array &$values, string $logical, string $value): void
    {
        if ($value === '') {
            return;
        }

        $column = self::column_for($table, $logical);
        if (!$column) {
            return;
        }

        $where[] = "LOWER(TRIM({$column})) = LOWER(TRIM(%s))";
        $values[] = $value;
    }

    private static function add_serialized_choice_filter(string $table, array &$where, array &$values, string $logical, string $value): void
    {
        global $wpdb;

        if ($value === '') {
            return;
        }

        $column = self::column_for($table, $logical);
        if (!$column) {
            return;
        }

        $choices = self::serialized_choice_values($value);
        if (!$choices) {
            self::add_exact_filter($table, $where, $values, $logical, $value);
            return;
        }

        $clauses = [];
        foreach ($choices as $choice) {
            $variants = [
                $choice,
                self::canonical_serialized_choice($choice),
                maybe_serialize(['', $choice]),
            ];
            foreach (array_values(array_unique(array_filter(array_map('trim', $variants), 'strlen'))) as $variant) {
                $clauses[] = "LOWER(TRIM({$column})) = LOWER(TRIM(%s))";
                $values[] = $variant;
            }

            $clauses[] = "{$column} LIKE %s";
            $values[] = '%' . $wpdb->esc_like(':"' . $choice . '";') . '%';
        }

        if (!$clauses) {
            $clauses[] = "LOWER(TRIM({$column})) = LOWER(TRIM(%s))";
            $values[] = $value;
        }

        $where[] = '(' . implode(' OR ', $clauses) . ')';
    }

    private static function add_ticket_status_filter(string $table, array &$where, array &$values, string $value): void
    {
        if ($value === '') {
            return;
        }

        $column = self::column_for($table, 'tiene_ticket');
        if ($column) {
            self::add_exact_filter($table, $where, $values, 'tiene_ticket', $value);
            return;
        }

        $ticket_col = self::column_for($table, 'ticket');
        if (!$ticket_col) {
            return;
        }

        if (in_array(self::normalize_yes_no($value), ['si', 'yes', '1'], true)) {
            $where[] = "{$ticket_col} IS NOT NULL AND TRIM({$ticket_col}) <> ''";
            return;
        }

        if (in_array(self::normalize_yes_no($value), ['no', '0'], true)) {
            $where[] = "({$ticket_col} IS NULL OR TRIM({$ticket_col}) = '')";
        }
    }

    private static function normalize_yes_no(string $value): string
    {
        $normalized = strtolower(remove_accents(trim($value)));

        return $normalized === 'sí' ? 'si' : $normalized;
    }

    private static function column_for(string $table, string $logical): string
    {
        $map = [
            'ticket' => ['ticket', 'numero_de_ticket'],
            'celular' => ['celular', 'celular_precat', 'telefono'],
            'contactado' => ['contactado'],
            'merece_ticket' => ['merece_ticket'],
            'tiene_ticket' => ['tiene_ticket'],
            'seguimiento' => ['seguimiento', 'tuvo_seguimiento'],
            'ruta' => ['ruta', 'numero_ruta'],
            'tipo_inmueble' => ['tipo_inmueble', 'tipo_de_inmueble'],
            'categoria' => ['categoria', 'categoria_inmueble'],
            'barrio' => ['barrio', 'sector'],
            'direccion' => ['direccion', 'direccion_inmueble'],
            'referencia' => ['referencia', 'referencia_inmueble'],
            'contacto' => ['contacto', 'nombre_contacto', 'nombre_del_contacto'],
            'resultado' => ['resultado', 'resultado_observaciones_precat'],
            'promocionado_por' => ['promocionado_por', 'promocionado'],
            'competencia' => ['competencia', 'competencias', 'competencia_precat'],
            'origen' => ['origen'],
            'razones' => ['razones', 'razones_precap', 'razon'],
        ];

        return self::first_existing_column($table, $map[$logical] ?? [$logical]);
    }

    private static function row_value(string $table, array $row, array $candidates): string
    {
        $column = self::first_existing_column($table, $candidates);
        if (!$column || !array_key_exists($column, $row)) {
            return '';
        }

        return is_scalar($row[$column]) ? (string) $row[$column] : '';
    }

    private static function serialized_choice_options(array $values, string $selected): array
    {
        if ($selected !== '') {
            $values[] = $selected;
        }

        $options = [];
        foreach ($values as $value) {
            $raw = trim((string) $value);
            if ($raw === '') {
                continue;
            }

            foreach (self::serialized_choice_values($raw) as $choice) {
                if ($choice === '') {
                    continue;
                }

                $key = strtolower(remove_accents($choice));
                $options[$key] = [
                    'label' => $choice,
                    'value' => $choice,
                ];
            }
        }

        uasort($options, static function (array $first, array $second): int {
            return strcasecmp($first['label'], $second['label']);
        });

        return array_values($options);
    }

    private static function serialized_choice_label(string $raw): string
    {
        $values = self::serialized_choice_values($raw);

        return $values ? implode(' / ', $values) : '';
    }

    private static function canonical_serialized_choice(string $raw): string
    {
        $values = self::serialized_choice_values($raw);

        return maybe_serialize($values);
    }

    private static function serialized_choice_values(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        $value = is_serialized($raw) ? maybe_unserialize($raw) : $raw;
        if (is_array($value)) {
            $items = $value;
        } else {
            $items = preg_split('/[,|]+/', (string) $value) ?: [];
        }

        $values = [];
        $seen = [];
        foreach ($items as $item) {
            if (is_array($item) || is_object($item)) {
                continue;
            }

            $item = trim(sanitize_text_field((string) $item));
            if ($item === '') {
                continue;
            }

            $key = strtolower(remove_accents($item));
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $values[] = $item;
        }

        return $values;
    }

    private static function distinct_values(string $table, string $column): array
    {
        global $wpdb;

        $cache_key = md5($table . '|' . $column);
        static $cache = [];
        if (isset($cache[$cache_key])) {
            return $cache[$cache_key];
        }

        $values = $wpdb->get_col("SELECT DISTINCT TRIM({$column}) FROM {$table} WHERE {$column} IS NOT NULL AND TRIM({$column}) <> '' ORDER BY TRIM({$column}) ASC LIMIT 300");
        $values = array_map('strval', $values ?: []);
        $values = array_values(array_unique(array_filter(array_map('trim', $values), 'strlen')));
        natcasesort($values);
        $cache[$cache_key] = array_values($values);

        return $cache[$cache_key];
    }

    /**
     * Registros a cargo de $employee: el responsable del proceso y, si el proceso no tiene, quien lo registró
     * (como Workflow::responsible). Cada columna se compara sola con el valor: la tabla del proceso y la de
     * JetEngine pueden tener distinto cotejamiento y MySQL rechaza un COALESCE que las mezcle.
     *
     * @return array{0:string,1:list<string>}
     */
    private static function responsible_condition(string $table, string $employee): array
    {
        $process = '`' . Module::workflow()->table() . '`';
        $own = "EXISTS (SELECT 1 FROM {$process} rp WHERE rp.precaptacion_id = `{$table}`._ID AND TRIM(rp.responsible_id) = %s)";
        $values = [$employee];
        $fallback = [];
        $earlier = [];
        foreach (['id_empleado', 'cct_author_id', 'captador_precat'] as $candidate) {
            if (!self::first_existing_column($table, [$candidate])) continue;
            $fallback[] = '(' . implode(' AND ', array_merge($earlier, ["TRIM(COALESCE(`{$candidate}`, '')) = %s"])) . ')';
            $values[] = $employee;
            $earlier[] = "TRIM(COALESCE(`{$candidate}`, '')) = ''";
        }
        if ($fallback === []) return [$own, [$employee]];
        $orphan = "NOT EXISTS (SELECT 1 FROM {$process} rp WHERE rp.precaptacion_id = `{$table}`._ID AND TRIM(rp.responsible_id) <> '')";
        return ["({$own} OR ({$orphan} AND (" . implode(' OR ', $fallback) . ')))', $values];
    }

    private static function first_existing_column(string $table, array $candidates): string
    {
        $columns = self::table_columns($table);
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $columns, true)) {
                return $candidate;
            }
        }

        return '';
    }

    private static function table_columns(string $table): array
    {
        global $wpdb;

        if (!isset(self::$schema_cache[$table])) {
            self::$schema_cache[$table] = $wpdb->get_col("DESCRIBE {$table}", 0) ?: [];
        }

        return self::$schema_cache[$table];
    }

    private static function table_exists(string $table): bool
    {
        global $wpdb;

        return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
    }

    private static function table_name(string $name): string
    {
        global $wpdb;

        return $wpdb->prefix . $name;
    }

    private static function table_colspan(bool $is_control): int
    {
        return $is_control ? 10 : 9;
    }

    private static function preserve_query_args(array $exclude = []): void
    {
        foreach ($_GET as $key => $value) {
            if (in_array((string) $key, $exclude, true) || strpos((string) $key, 'precaptaciones_') === 0) {
                continue;
            }

            if (is_array($value)) {
                continue;
            }

            printf(
                '<input type="hidden" name="%s" value="%s">',
                esc_attr((string) $key),
                esc_attr(sanitize_text_field(wp_unslash($value)))
            );
        }
    }

    public static function export_csv(array $request): never
    {
        global $wpdb;
        $is_control = ($request['mode'] ?? '') === 'control';
        if ($is_control && !self::current_user_can_view_team()) wp_send_json_error(['message' => 'No tienes permiso para exportar el panel administrativo.'], 403);
        $table = self::table_name('jet_cct_precaptaciones');
        [$where, $values] = self::build_where($table, self::read_filters($request), $is_control);
        $sql = "SELECT * FROM {$table} {$where} ORDER BY _ID DESC";
        $statement = Module::db()->pdo()->query($values ? $wpdb->prepare($sql, $values) : $sql);
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, ['Precaptación', 'Funcionario', 'Contactado por', 'Fecha del contacto', 'Tarea creada por', 'Barrio', 'Tipo de inmueble', 'Categoría', 'Resultado', 'Razón', 'Tarea'], ';', '"', '');
        while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
            $cells = [
                self::row_value($table, $row, ['_ID', 'id_precaptacion']),
                self::employee_name(self::row_value($table, $row, ['id_empleado', 'cct_author_id', 'captador_precat'])),
                ...(static function (array $process): array { return [self::employee_name((string) ($process['contacted_by'] ?? '')), self::format_date((string) ($process['contacted_at'] ?? '')), self::employee_name((string) ($process['converted_by'] ?? ''))]; })(Module::workflow()->get((int) $row['_ID']) ?? []),
                self::row_value($table, $row, ['barrio', 'sector']),
                self::row_value($table, $row, ['tipo_inmueble', 'tipo_de_inmueble']),
                self::row_value($table, $row, ['categoria', 'categoria_inmueble']),
                self::display_text(self::row_value($table, $row, ['resultado'])),
                self::display_text(self::row_value($table, $row, ['razones', 'razones_precap', 'razon'])),
                self::row_value($table, $row, ['id_ticket_asignado', 'ticket_asignado', 'id_ticket', 'ticket', 'numero_de_ticket']),
            ];
            $cells = array_map(static fn(string $cell): string => preg_match('/^[=+@\-\t\r]/', $cell) ? "'" . $cell : $cell, $cells);
            fputcsv($stream, $cells, ';', '"', '');
        }
        rewind($stream);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="precaptaciones.csv"');
        header('Cache-Control: no-store');
        fpassthru($stream);
        fclose($stream);
        exit;
    }

    private static function display_text(string $text): string
    {
        return str_replace(['Ticket creado', 'ticket creado', 'Tickets', 'tickets', 'Ticket', 'ticket'], ['Tarea creada', 'tarea creada', 'Tareas', 'tareas', 'Tarea', 'tarea'], $text);
    }

    public static function ajax_filtrar_precaptaciones(): void
    {
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'Debes iniciar sesion para ver las precaptaciones.'], 403);
        }

        check_ajax_referer('precaptaciones_filtrar', 'nonce');

        $request = wp_unslash($_POST);
        $mode = sanitize_key((string) ($request['mode'] ?? 'mis'));
        $is_control = in_array($mode, ['control', 'admin', 'administrador'], true);
        if ($is_control && !self::current_user_can_view_team()) {
            wp_send_json_error(['message' => 'No tienes permisos para ver el panel de control de precaptaciones.'], 403);
        }

        $table = self::table_name('jet_cct_precaptaciones');
        if (!self::table_exists($table)) {
            wp_send_json_error(['message' => 'No se encontro la tabla de precaptaciones.'], 404);
        }

        $per_page = max(1, min(200, absint($request['per_page'] ?? 50)));
        $page = max(1, absint($request['page'] ?? 1));
        $filters = self::read_filters($request);

        ob_start();
        self::render_results($table, $filters, $is_control, $per_page, $page);
        $html = (string) ob_get_clean();
        ob_start();
        self::render_metrics($table, $filters, $is_control);
        $metrics = (string) ob_get_clean();
        ob_start();
        $total = self::render_state_pills($table, $filters, $is_control);
        $states = (string) ob_get_clean();

        wp_send_json_success([
            'active_filters' => self::active_filter_count($filters),
            'html' => $html,
            'metrics' => $metrics,
            'states' => $states,
            'total' => self::total_label($total),
            'normalization' => $is_control ? [
                'promocionado'=>self::count_promocionado_por_por_normalizar($table),
                'competencia'=>self::count_competencia_por_normalizar($table),
            ] : [],
        ]);
    }

    public static function ajax_actualizar_precaptacion(): void
    {
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'Debes iniciar sesion para editar la precaptacion.'], 403);
        }

        check_ajax_referer('precaptaciones_actualizar', 'nonce');

        $request = wp_unslash($_POST);

        ob_start();
        self::handle_resultado_precaptacion($request, null);
        $message = trim(wp_strip_all_tags((string) ob_get_clean()));

        if ($message === '') {
            $message = 'Precaptacion actualizada correctamente.';
        }

        if (stripos($message, 'error') !== false || stripos($message, 'no se recibio') !== false) {
            wp_send_json_error(['message' => $message], 400);
        }

        $ticket_modal_id = '';
        $ticket_modal_html = '';
        if (sanitize_text_field($request['merece_ticket'] ?? '') === 'Si' && Module::policy()->canAct('precaptacion_ticket')) {
            $id_precaptacion = absint($request['id_precaptacion'] ?? 0);
            $ticket_modal_id = 'precaptaciones-ticket-modal-' . $id_precaptacion;
            $table = self::table_name('jet_cct_precaptaciones');
            if ($id_precaptacion && self::table_exists($table)) {
                global $wpdb;

                $id_col = self::first_existing_column($table, ['_ID', 'id_precaptacion', 'id']);
                if ($id_col) {
                    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE {$id_col} = %d LIMIT 1", $id_precaptacion), ARRAY_A);
                    if ($row) {
                        ob_start();
                        self::render_ticket_modal($table, $row);
                        $ticket_modal_html = (string) ob_get_clean();
                    }
                }
            }
        }

        wp_send_json_success([
            'message' => $message,
            'ticket_modal_html' => $ticket_modal_html,
            'ticket_modal_id' => $ticket_modal_id,
        ]);
    }

    public static function ajax_crear_ticket(): void
    {
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'Debes iniciar sesion para crear la tarea.'], 403);
        }

        check_ajax_referer('precaptaciones_crear_ticket', 'nonce');

        global $wpdb;

        $request = wp_unslash($_POST);
        $precaptaciones_table = self::table_name('jet_cct_precaptaciones');
        $tickets_table = self::table_name('jet_cct_tickets');
        if (!self::table_exists($precaptaciones_table) || !self::table_exists($tickets_table)) {
            wp_send_json_error(['message' => 'No se encontraron las tablas requeridas para crear la tarea.'], 404);
        }

        $id_precaptacion = absint($request['id_precaptacion'] ?? 0);
        if (!$id_precaptacion) {
            wp_send_json_error(['message' => 'No se recibio la precaptacion para crear la tarea.'], 400);
        }

        $asignado = sanitize_text_field($request['asignado'] ?? $request['id_empleado'] ?? get_current_user_id());
        $assigned_funcionario = self::funcionario_data($asignado);
        $fecha = current_time('timestamp');
        $fecha_texto = current_time('mysql');
        $solicitante = sanitize_text_field($request['solicitante'] ?? '');
        $correo_solicitante = sanitize_email($request['correo_solicitante'] ?? '');
        $celular_solicitante = sanitize_text_field($request['celular_solicitante'] ?? '');
        $tema_ayuda = sanitize_text_field($request['tema_ayuda'] ?? 'Captacion');
        $asunto = sanitize_text_field($request['asunto'] ?? 'Tarea comercial');
        $descripcion = sanitize_textarea_field($request['descripcion'] ?? '');
        $id_inmueble = absint($request['id_inmueble'] ?? 0);
        $id_pph = absint($request['id_pph'] ?? 0);
        $pph = $id_pph ? $wpdb->get_row($wpdb->prepare('SELECT tarjeta_bienvenida, nombre FROM ' . self::table_name('jet_cct_club_pph') . ' WHERE _ID = %d', $id_pph), ARRAY_A) : [];

        $ticket_data = [
            'id_creador' => get_current_user_id(),
            'id_asignado' => $asignado,
            'asignado' => $asignado,
            'empleado' => $assigned_funcionario['nombre'] ?? (string) $asignado,
            'nombre_empleado' => $assigned_funcionario['nombre'] ?? (string) $asignado,
            'correo_empleado' => $assigned_funcionario['correo'] ?? '',
            'celular_empleado' => $assigned_funcionario['celular'] ?? '',
            'fecha' => $fecha,
            'fecha_creacion_ticket' => $fecha_texto,
            'solicitante' => $solicitante,
            'correo_solicitante' => $correo_solicitante,
            'celular_solicitante' => $celular_solicitante,
            'prioridad' => sanitize_text_field($request['prioridad'] ?? 'Prioridad comercial'),
            'tema_ayuda' => $tema_ayuda,
            'id_inmueble' => $id_inmueble,
            'tipo_inmueble' => sanitize_text_field($request['tipo_inmueble'] ?? ''),
            'destinacion' => sanitize_text_field($request['destinacion'] ?? ''),
            // Para qué ofrece el inmueble: la categoría de la precaptación (Arriendo, Venta o Arriendo o venta).
            'modalidad_oferta' => sanitize_text_field($request['modalidad_oferta'] ?? ''),
            'uso' => sanitize_text_field($request['uso'] ?? ''),
            'medio' => sanitize_text_field($request['medio'] ?? ''),
            'precio' => sanitize_text_field($request['precio'] ?? ''),
            'presupuesto' => sanitize_text_field($request['presupuesto'] ?? ''),
            'factores' => sanitize_text_field($request['factores'] ?? ''),
            'asunto' => $asunto,
            'descripcion' => $descripcion,
            // La tarea es de quien se elige en "Asignar a": Mis tareas y los avisos la buscan por id_empleado.
            'id_empleado' => $asignado,
            'sucursal' => get_user_meta(get_current_user_id(), 'sucursal-user', true),
            'id_pph' => $id_pph,
            'tarjeta_pph' => is_array($pph) ? (string) ($pph['tarjeta_bienvenida'] ?? '') : '',
            'nombre_pph' => is_array($pph) ? (string) ($pph['nombre'] ?? '') : '',
            'indicativo' => sanitize_text_field($request['indicativo'] ?? ''),
            'estado' => 'Nuevo',
            'estado_comercial' => 'Nuevo',
            'departamento' => 'Servicio al cliente',
            'tuvo_seguimiento' => 'No',
            'tuvo_reporte' => 'No',
            'creador_por' => 'Funcionario',
        ];
        if ($id_inmueble <= 0) {
            unset($ticket_data['id_inmueble']);
        }

        $ticket_id = self::insert_cct_row($tickets_table, $ticket_data);
        if (!$ticket_id) {
            wp_send_json_error(['message' => 'No se pudo crear la tarea: ' . $wpdb->last_error], 500);
        }

        self::registrar_historial_ticket($ticket_id, $ticket_data);
        self::actualizar_precaptacion_con_ticket($precaptaciones_table, $id_precaptacion, $ticket_id);
        $precaptacion = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$precaptaciones_table} WHERE _ID = %d", $id_precaptacion), ARRAY_A);
        Module::workflow()->converted($precaptacion, $ticket_id);
        self::registrar_llamada_de_tarea($tickets_table, $ticket_id, $ticket_data, is_array($precaptacion) ? $precaptacion : [], $id_precaptacion);
        // Mismos avisos que una tarea creada desde Llamadas; salen después de confirmar la transacción.
        Module::deferTask($ticket_id);

        $ticket_url = \SCM\Commercial\Calls\CommercialCallsNotifier::panelUrl($ticket_id);
        wp_send_json_success([
            'message' => sprintf('Tarea #%s creada con exito.', number_format_i18n($ticket_id)),
            'ticket_id' => $ticket_id,
            'ticket_url' => $ticket_url,
        ]);
    }

    private static function insert_cct_row(string $table, array $data): int
    {
        global $wpdb;

        $columns = self::table_columns($table);
        $data = array_intersect_key($data, array_flip($columns));
        if (!$data) {
            return 0;
        }

        $formats = array_fill(0, count($data), '%s');
        $inserted = $wpdb->insert($table, $data, $formats);
        if ($inserted === false) {
            return 0;
        }

        if ($wpdb->insert_id) {
            return (int) $wpdb->insert_id;
        }

        if (in_array('_ID', $columns, true)) {
            return (int) $wpdb->get_var("SELECT MAX(_ID) FROM {$table}");
        }

        return 0;
    }

    /**
     * La tarea que nace de una precaptación deja también su llamada en Llamadas (jet_cct_cct_llamadas), como una tarea
     * creada desde una llamada: con el medio de la precaptación, «merece tarea» en Sí y la tarea vinculada en los dos
     * sentidos (id_ticket en la llamada, id_llamada en la tarea). Así cuenta en las estadísticas por medio y el historial
     * del contacto no la muestra como «Tarea sin llamada».
     */
    private static function registrar_llamada_de_tarea(string $tickets_table, int $ticket_id, array $ticket, array $precaptacion, int $id_precaptacion): int
    {
        $calls_table = self::table_name('jet_cct_cct_llamadas');
        if (!self::table_exists($calls_table)) return 0;
        $now = current_time('mysql');
        $call_id = self::insert_cct_row($calls_table, [
            'cct_status' => 'publish',
            'cct_author_id' => \SCM\Core\Auth::employeeId(),
            'cct_created' => $now,
            'cct_modified' => $now,
            'fecha' => (string) $ticket['fecha'],
            'id_empleado' => (string) $ticket['id_empleado'],
            'sucursal' => (string) $ticket['sucursal'],
            'cliente' => (string) $ticket['solicitante'],
            'celular' => (string) $ticket['celular_solicitante'],
            'email' => (string) $ticket['correo_solicitante'],
            'indicativo' => (string) $ticket['indicativo'],
            'tipo_inmueble' => (string) $ticket['tipo_inmueble'],
            'destinacion' => (string) $ticket['destinacion'],
            'modalidad_oferta' => (string) ($ticket['modalidad_oferta'] ?? ''),
            'medio' => (string) $ticket['medio'],
            'tema_ayuda' => (string) $ticket['tema_ayuda'],
            'barrio' => (string) ($precaptacion['barrio'] ?? ''),
            'descripcion' => (string) $ticket['descripcion'],
            'observacion' => 'Llamada de la precaptación #' . $id_precaptacion . ': el contacto contestó y la oportunidad merece tarea.',
            'merece_ticket' => 'Si',
            'id_ticket' => (string) $ticket_id,
            'id_pph' => (string) ($ticket['id_pph'] ?: ''),
            'tarjeta_pph' => (string) $ticket['tarjeta_pph'],
            'nombre_pph' => (string) $ticket['nombre_pph'],
        ]);
        if ($call_id > 0) self::update_cct_row($tickets_table, ['id_llamada' => (string) $call_id], ['_ID' => $ticket_id]);
        return $call_id;
    }

    private static function update_cct_row(string $table, array $data, array $where): bool
    {
        global $wpdb;

        $columns = self::table_columns($table);
        $data = array_intersect_key($data, array_flip($columns));
        $where = array_intersect_key($where, array_flip($columns));
        if (!$data || !$where) {
            return false;
        }

        $data_formats = array_fill(0, count($data), '%s');
        $where_formats = array_fill(0, count($where), '%s');

        return $wpdb->update($table, $data, $where, $data_formats, $where_formats) !== false;
    }

    private static function registrar_historial_ticket(int $ticket_id, array $ticket_data): void
    {
        $table = self::table_name('jet_cct_historial_del_inmueble');
        if ((int) ($ticket_data['id_inmueble'] ?? 0) <= 0 || !self::table_exists($table)) {
            return;
        }

        self::insert_cct_row($table, [
            'reporte_realizado_por_his' => $ticket_data['id_asignado'] ?? '',
            'fecha_his' => $ticket_data['fecha'] ?? current_time('timestamp'),
            'id_del_inmueble_his' => $ticket_data['id_inmueble'] ?? '',
            'observacion_his' => $ticket_data['asunto'] ?: 'Se ha creado una tarea comercial.',
            'id_inmueble' => $ticket_data['id_inmueble'] ?? '',
            'funcionario' => $ticket_data['nombre_empleado'] ?? '',
            'fecha' => $ticket_data['fecha'] ?? current_time('timestamp'),
            'observacion' => 'Se ha creado una tarea comercial.',
            'id_empleado' => $ticket_data['id_empleado'] ?? '',
            'id_ticket' => $ticket_id,
            'tipo_de_reporte_his' => 'Ticket',
            'tipo_reporte' => 'Ticket',
        ]);
    }

    private static function actualizar_precaptacion_con_ticket(string $table, int $id_precaptacion, int $ticket_id): void
    {
        self::update_cct_row(
            $table,
            [
                'id_ticket_asignado' => $ticket_id,
                'ticket_asignado' => $ticket_id,
                'id_ticket' => $ticket_id,
                'ticket' => $ticket_id,
                'numero_de_ticket' => $ticket_id,
                'tiene_ticket' => 'Si',
                'merece_ticket' => 'Si',
                'contactado' => 'Si',
                'razones' => 'Ticket creado',
                'razones_precap' => 'Ticket creado',
                'razon' => 'Ticket creado',
            ],
            ['_ID' => $id_precaptacion]
        );
    }

    public static function ajax_marcar_duplicada(): void
    {
        check_ajax_referer('precaptaciones_marcar_duplicada', 'nonce');

        self::marcar_precaptacion_estado_admin(
            'Precaptacion duplicada',
            'revisando las fotografias y la informacion esta precaptacion ya fue ingresada anteriormente en el sistema',
            'Precaptacion marcada como duplicada.',
            'duplicada'
        );
    }

    public static function ajax_marcar_sin_informacion(): void
    {
        check_ajax_referer('precaptaciones_marcar_sin_informacion', 'nonce');

        self::marcar_precaptacion_estado_admin(
            'Precaptacion sin informacion',
            'No se cuenta con informacion suficiente para continuar la gestion de esta precaptacion.',
            'Precaptacion marcada como sin informacion.',
            'sin informacion'
        );
    }

    private static function marcar_precaptacion_estado_admin(string $razon, string $resultado, string $success_message, string $label): void
    {
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'Debes iniciar sesion para ejecutar esta accion.'], 403);
        }

        if (!self::current_user_can_bulk_update()) {
            wp_send_json_error(['message' => 'No tienes permisos para marcar precaptaciones como ' . $label . '.'], 403);
        }

        global $wpdb;

        $table = self::table_name('jet_cct_precaptaciones');
        if (!self::table_exists($table)) {
            wp_send_json_error(['message' => 'No se encontro la tabla de precaptaciones.'], 404);
        }

        $id = absint($_POST['id_precaptacion'] ?? 0);
        $id_col = self::first_existing_column($table, ['_ID', 'id_precaptacion', 'id']);
        $contactado_col = self::column_for($table, 'contactado');
        $razones_col = self::column_for($table, 'razones');
        $resultado_col = self::column_for($table, 'resultado');

        if (!$id || !$id_col || !$contactado_col || !$razones_col || !$resultado_col) {
            wp_send_json_error(['message' => 'Faltan datos o columnas requeridas para marcar ' . $label . '.'], 400);
        }

        $updated = $wpdb->update(
            $table,
            [
                $razones_col => $razon,
                $resultado_col => $resultado,
            ],
            [$id_col => $id],
            ['%s', '%s'],
            ['%d']
        );

        if ($updated === false) {
            wp_send_json_error(['message' => 'Error al marcar ' . $label . ': ' . $wpdb->last_error], 500);
        }

        wp_send_json_success([
            'message' => $success_message,
            'updated' => (int) $updated,
        ]);
    }

    public static function ajax_marcar_antiguas_no_contactadas(): void
    {
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'Debes iniciar sesion para ejecutar esta accion.'], 403);
        }

        if (!self::current_user_can_bulk_update()) {
            wp_send_json_error(['message' => 'No tienes permisos para ejecutar esta actualizacion masiva.'], 403);
        }

        check_ajax_referer('precaptaciones_marcar_antiguas_no_contactadas', 'nonce');

        global $wpdb;

        $table = self::table_name('jet_cct_precaptaciones');
        if (!self::table_exists($table)) {
            wp_send_json_error(['message' => 'No se encontro la tabla de precaptaciones.'], 404);
        }

        $parts = self::old_not_contacted_query_parts($table);
        $razones_col = self::first_existing_column($table, ['razones', 'razones_precap', 'razon']);
        $resultado_col = self::first_existing_column($table, ['resultado']);

        if (!$parts || !$razones_col || !$resultado_col) {
            wp_send_json_error([
                'message' => 'Faltan columnas requeridas: contactado, fecha, razones o resultado.',
            ], 400);
        }

        $reason = 'No contestó';
        $result = 'Se le deja mensaje de WhatsApp ofreciendole nuestros servicios';

        $before = self::count_precaptaciones_anteriores_no_contactadas($table);
        if ($before <= 0) {
            wp_send_json_success([
                'updated' => 0,
                'remaining' => 0,
                'message' => 'No hay precaptaciones antiguas pendientes por marcar.',
            ]);
        }

        $sql = "UPDATE {$table}
                SET {$parts['contactado_col']} = %s,
                    {$razones_col} = %s,
                    {$resultado_col} = %s
                WHERE {$parts['where']}";

        $updated = $wpdb->query($wpdb->prepare(
            $sql,
            array_merge(['Si', $reason, $result], $parts['values'])
        ));

        if ($updated === false) {
            wp_send_json_error([
                'message' => 'Error al actualizar precaptaciones: ' . $wpdb->last_error,
            ], 500);
        }

        $remaining = self::count_precaptaciones_anteriores_no_contactadas($table);

        wp_send_json_success([
            'updated' => (int) $updated,
            'remaining' => $remaining,
            'message' => sprintf(
                'Se actualizaron %s precaptaciones. Quedan %s pendientes.',
                number_format_i18n((int) $updated),
                number_format_i18n($remaining)
            ),
        ]);
    }

    public static function ajax_normalizar_promocionado_por(): void
    {
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'Debes iniciar sesion para ejecutar esta accion.'], 403);
        }

        if (!self::current_user_can_bulk_update()) {
            wp_send_json_error(['message' => 'No tienes permisos para ejecutar esta actualizacion masiva.'], 403);
        }

        check_ajax_referer('precaptaciones_normalizar_promocionado_por', 'nonce');

        $table = self::table_name('jet_cct_precaptaciones');
        if (!self::table_exists($table)) {
            wp_send_json_error(['message' => 'No se encontro la tabla de precaptaciones.'], 404);
        }

        $before = self::count_promocionado_por_por_normalizar($table);
        if ($before <= 0) {
            wp_send_json_success([
                'updated' => 0,
                'remaining' => 0,
                'message' => 'No hay valores de promocionado por pendientes por normalizar.',
            ]);
        }

        $result = self::normalize_promocionado_por_values($table);
        if (!empty($result['error'])) {
            wp_send_json_error(['message' => $result['error']], 500);
        }

        wp_send_json_success([
            'updated' => (int) $result['updated'],
            'remaining' => (int) $result['remaining'],
            'message' => sprintf(
                'Se normalizaron %s valores de promocionado por. Quedan %s pendientes.',
                number_format_i18n((int) $result['updated']),
                number_format_i18n((int) $result['remaining'])
            ),
        ]);
    }

    public static function ajax_normalizar_competencia(): void
    {
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'Debes iniciar sesion para ejecutar esta accion.'], 403);
        }

        if (!self::current_user_can_bulk_update()) {
            wp_send_json_error(['message' => 'No tienes permisos para ejecutar esta actualizacion masiva.'], 403);
        }

        check_ajax_referer('precaptaciones_normalizar_competencia', 'nonce');

        $table = self::table_name('jet_cct_precaptaciones');
        if (!self::table_exists($table)) {
            wp_send_json_error(['message' => 'No se encontro la tabla de precaptaciones.'], 404);
        }

        $before = self::count_competencia_por_normalizar($table);
        if ($before <= 0) {
            wp_send_json_success([
                'updated' => 0,
                'remaining' => 0,
                'message' => 'No hay valores de competencia pendientes por normalizar.',
            ]);
        }

        $result = self::normalize_competencia_values($table);
        if (!empty($result['error'])) {
            wp_send_json_error(['message' => $result['error']], 500);
        }

        wp_send_json_success([
            'updated' => (int) $result['updated'],
            'remaining' => (int) $result['remaining'],
            'message' => sprintf(
                'Se normalizaron %s valores de competencia. Quedan %s pendientes.',
                number_format_i18n((int) $result['updated']),
                number_format_i18n((int) $result['remaining'])
            ),
        ]);
    }

    public static function ajax_normalizar_razon_creado(): void
    {
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'Debes iniciar sesion para ejecutar esta accion.'], 403);
        }

        if (!self::current_user_can_bulk_update()) {
            wp_send_json_error(['message' => 'No tienes permisos para ejecutar esta actualizacion masiva.'], 403);
        }

        check_ajax_referer('precaptaciones_normalizar_razon_creado', 'nonce');

        $table = self::table_name('jet_cct_precaptaciones');
        if (!self::table_exists($table)) {
            wp_send_json_error(['message' => 'No se encontro la tabla de precaptaciones.'], 404);
        }

        $before = self::count_razon_creado_por_normalizar($table);
        if ($before <= 0) {
            wp_send_json_success([
                'updated' => 0,
                'remaining' => 0,
                'message' => 'No hay razones Creado pendientes por cambiar.',
            ]);
        }

        $result = self::normalizar_razon_creado($table);
        if (!empty($result['error'])) {
            wp_send_json_error(['message' => $result['error']], 500);
        }

        wp_send_json_success([
            'updated' => (int) $result['updated'],
            'remaining' => (int) $result['remaining'],
            'message' => sprintf(
                'Se cambiaron %s razones de Creado a Tarea creada. Quedan %s pendientes.',
                number_format_i18n((int) $result['updated']),
                number_format_i18n((int) $result['remaining'])
            ),
        ]);
    }

    /** Ver las precaptaciones de todo el equipo; las herramientas de control siguen siendo solo administrativas. */
    private static function current_user_can_view_team(): bool
    {
        return self::current_user_can_bulk_update() || Module::policy()->canSeeAll('precaptacion');
    }

    private static function current_user_can_bulk_update(): bool
    {
        if (current_user_can('manage_options')) {
            return true;
        }

        return false;
    }

    public static function handle_resultado_precaptacion($request, $handler): void
    {
        global $wpdb;

        $id_precaptacion = absint($request['id_precaptacion'] ?? 0);
        $id_pph = absint($request['id_pph'] ?? 0);
        $id_empleado = trim(sanitize_text_field($request['id_empleado'] ?? '')) ?: \SCM\Core\Auth::employeeId();
        $fecha = absint($request['fecha'] ?? time());
        $contacto = sanitize_text_field($request['contacto'] ?? '');
        $correo = sanitize_email($request['correo'] ?? '');
        $celular = sanitize_text_field($request['celular'] ?? '');
        $razones = sanitize_text_field($request['razones'] ?? '');
        $resultado = sanitize_textarea_field($request['resultado'] ?? '');
        $merece_ticket = sanitize_text_field($request['merece_ticket'] ?? '');
        $origen = sanitize_text_field($request['origen'] ?? '');
        $bandera = sanitize_text_field($request['bandera'] ?? '');
        $seguir_llamando = $merece_ticket === 'Seguir llamando';
        $bandera_final = $bandera;
        $tarjeta_pph = '';
        $puntos_registrados = 0;

        if (!$id_precaptacion) {
            echo 'No se recibio el ID de la precaptacion.';
            return;
        }

        if ($id_pph > 0) {
            $pph = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT total_puntos, tarjeta_bienvenida, nombre FROM ' . self::table_name('jet_cct_club_pph') . ' WHERE _ID = %d',
                    $id_pph
                )
            );
            $params = $wpdb->get_row('SELECT cantidad_inmueble_no_efectivo, porcentaje_plata, porcentaje_oro, porcentaje_platino, limite_bronce, limite_plata, limite_oro FROM ' . self::table_name('jet_cct_puntos_pph') . ' LIMIT 1');

            if ($pph) {
                $tarjeta_pph = (string) $pph->tarjeta_bienvenida;
            }

            if ($pph && $params && $origen === 'Club PPH' && $bandera === 'No' && $merece_ticket === 'No' && ($request['contactado'] ?? '') === 'Si' && ($request['tipo_gestion'] ?? '') !== 'administrativa') {
                $total_puntos = is_numeric($pph->total_puntos) ? (float) $pph->total_puntos : 0.0;
                $membresia = self::determinar_membresia(
                    $total_puntos,
                    (float) $params->limite_bronce,
                    (float) $params->limite_plata,
                    (float) $params->limite_oro
                );
                $puntos = self::determinar_cantidad_puntos(
                    (float) $params->cantidad_inmueble_no_efectivo,
                    $membresia,
                    (float) $params->porcentaje_plata,
                    (float) $params->porcentaje_oro,
                    (float) $params->porcentaje_platino
                );

                $wpdb->update(
                    self::table_name('jet_cct_club_pph'),
                    [
                        'total_puntos' => $total_puntos + $puntos,
                        'membresia' => $membresia,
                        'fecha_actividad' => $fecha,
                    ],
                    ['_ID' => $id_pph]
                );

                $historial_insertado = $wpdb->insert(
                    self::table_name('jet_cct_historial_puntos_pph'),
                    [
                        'cct_author_id' => $id_empleado,
                        'fecha' => $fecha,
                        'tipo_punto' => 'Inmueble',
                        'cantidad' => $puntos,
                        'efectivo' => $merece_ticket,
                        'id_pph' => $id_pph,
                        'tarjeta_pph' => $tarjeta_pph,
                        'nombre' => (string) $pph->nombre,
                    ]
                );

                if ($historial_insertado !== false) {
                    $puntos_registrados = $puntos;
                }

                $bandera_final = 'Si';
            }
        }

        $updated = $wpdb->update(
            self::table_name('jet_cct_precaptaciones'),
            [
                'id_precaptacion' => $id_precaptacion,
                'contacto' => $contacto,
                'correo' => $correo,
                'celular' => $celular,
                'razones' => $razones,
                'resultado' => $resultado,
                'merece_ticket' => $merece_ticket,
                'tarjeta_pph' => $tarjeta_pph,
                'bandera' => $bandera_final,
                'contactado' => $request['contactado'] === 'Si' ? 'Si' : 'No',
                'tiene_ticket' => 'No',
            ],
            ['_ID' => $id_precaptacion]
        );

        if ($updated === false) {
            echo 'Error al actualizar la precaptacion: ' . esc_html($wpdb->last_error);
            return;
        }

        if ($seguir_llamando) {
            echo 'Precaptacion guardada para seguir llamando. No se registraron puntos PPH.';
            return;
        }

        if ($puntos_registrados > 0) {
            echo sprintf('Precaptacion actualizada correctamente. Se registraron %s puntos PPH.', number_format_i18n($puntos_registrados));
            return;
        }

        echo 'Precaptacion actualizada correctamente.';
    }

    private static function determinar_membresia(float $total_puntos, float $limite_bronce, float $limite_plata, float $limite_oro): string
    {
        if ($total_puntos < $limite_bronce) {
            return 'Bronce';
        }
        if ($total_puntos < $limite_plata) {
            return 'Plata';
        }
        if ($total_puntos < $limite_oro) {
            return 'Oro';
        }

        return 'Platino';
    }

    private static function determinar_cantidad_puntos(
        float $puntos_base,
        string $membresia,
        float $porcentaje_plata,
        float $porcentaje_oro,
        float $porcentaje_platino
    ): int {
        if ($membresia === 'Plata') {
            return (int) ceil($puntos_base * $porcentaje_plata);
        }
        if ($membresia === 'Oro') {
            return (int) ceil($puntos_base * $porcentaje_oro);
        }
        if ($membresia === 'Platino') {
            return (int) ceil($puntos_base * $porcentaje_platino);
        }

        return (int) ceil($puntos_base);
    }

    private static function print_assets(): void
    {
        if (self::$assets_printed) {
            return;
        }
        self::$assets_printed = true;
        ?>
        <style>
            .precaptaciones {
                --precaptaciones-azul: #061d49;
                --precaptaciones-amarillo: #ffc23d;
                --precaptaciones-borde: #e2e8f0;
                --precaptaciones-superficie: #ffffff;
                --precaptaciones-fondo-suave: #f8fafc;
                color: #0f172a;
                font-family: inherit;
                width: 100%;
            }
            .precaptaciones-alerta {
                background: #fff3cd;
                border-left: 4px solid #ffc23d;
                color: #061d49;
                padding: 12px 14px;
            }
            .precaptaciones__filtros {
                background: var(--precaptaciones-superficie);
                border: 1px solid var(--precaptaciones-borde);
                border-radius: 8px;
                box-shadow: 0 1px 2px rgba(15, 23, 42, .06);
                margin: 0 0 28px;
                overflow: hidden;
                padding: 0;
            }
            .precaptaciones__filtros-titulo {
                background: linear-gradient(135deg, #ffffff 0%, #f8fafc 58%, #fff8df 100%);
                border-bottom: 1px solid var(--precaptaciones-borde);
                margin: 0;
                padding: 22px 28px;
            }
            .precaptaciones__filtros-eyebrow {
                color: var(--precaptaciones-amarillo);
                font-size: 13px;
                font-weight: 950;
                letter-spacing: 0;
                line-height: 1;
                margin: 0 0 8px;
                text-transform: uppercase;
            }
            .precaptaciones__filtros-heading {
                color: var(--precaptaciones-azul);
                font-size: 30px;
                font-weight: 950;
                line-height: 1.12;
                margin: 0;
            }
            .precaptaciones__filtros-subtitle {
                color: #475569;
                font-size: 15px;
                font-weight: 700;
                line-height: 1.35;
                margin: 7px 0 0;
            }
            .precaptaciones__filtros-activos {
                align-items: center;
                background: #fff8df;
                border: 1px solid #ffe29a;
                border-radius: 999px;
                color: var(--precaptaciones-azul);
                display: inline-flex;
                font-size: 13px;
                font-weight: 900;
                line-height: 1;
                min-height: 32px;
                padding: 8px 12px;
                width: fit-content;
            }
            .precaptaciones__filtros-grid {
                display: grid;
                gap: 16px;
                grid-template-columns: repeat(4, minmax(170px, 1fr));
                padding: 20px;
            }
            .precaptaciones__campo--wide {
                grid-column: 1 / -1;
            }
            .precaptaciones__campo,
            .precaptaciones__grupo {
                border: 0;
                display: flex;
                flex-direction: column;
                gap: 8px;
                margin: 0;
                min-width: 0;
                padding: 0;
            }
            .precaptaciones__campo span,
            .precaptaciones__grupo legend {
                color: #1e293b;
                font-size: 14px;
                font-weight: 700;
                line-height: 1.35;
                margin-bottom: 8px;
                padding: 0;
                text-align: left;
            }
            .precaptaciones__control,
            .precaptaciones input,
            .precaptaciones select {
                background: #fff;
                border: 1px solid #cbd5e1;
                border-radius: 8px;
                color: #0f172a;
                font-size: 15px;
                min-height: 44px;
                padding: 9px 12px;
                transition: border-color .16s ease, box-shadow .16s ease, background-color .16s ease;
                width: 100%;
            }
            .precaptaciones__control::placeholder,
            .precaptaciones input::placeholder {
                color: #94a3b8;
            }
            .precaptaciones__control:focus,
            .precaptaciones input:focus,
            .precaptaciones select:focus {
                border-color: var(--precaptaciones-azul);
                box-shadow: 0 0 0 4px rgba(6, 29, 73, .12);
                outline: none;
            }
            .precaptaciones__control[readonly],
            .precaptaciones input[readonly],
            .precaptaciones textarea[readonly] {
                background: #f8fafc;
                color: #475569;
                cursor: default;
            }
            .precaptaciones__fecha {
                display: grid;
                gap: 8px;
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
            .precaptaciones__acciones-filtro {
                align-items: center;
                background: var(--precaptaciones-fondo-suave);
                border-top: 1px solid var(--precaptaciones-borde);
                display: flex;
                flex-wrap: wrap;
                gap: 12px;
                margin-top: 0;
                padding: 16px 20px;
            }
            .precaptaciones__acciones-filtro button,
            .precaptaciones__acciones-filtro a {
                background: var(--precaptaciones-azul);
                border: 0;
                border-radius: 8px;
                color: #fff;
                cursor: pointer;
                display: inline-flex;
                font-size: 14px;
                font-weight: 800;
                justify-content: center;
                line-height: 1;
                min-height: 44px;
                padding: 12px 20px;
                text-decoration: none;
            }
            .precaptaciones__acciones-filtro a {
                background: #fff;
                border: 1px solid #cbd5e1;
                color: #334155;
            }
            .precaptaciones__acciones-filtro .precaptaciones__boton-limpiar {
                background: #ffffff;
                border: 1px solid #94a3b8;
                color: var(--precaptaciones-azul);
                font-weight: 900;
                min-width: 154px;
            }
            .precaptaciones__acciones-filtro .precaptaciones__boton-limpiar:hover,
            .precaptaciones__acciones-filtro .precaptaciones__boton-limpiar:focus {
                background: #fff8df;
                border-color: var(--precaptaciones-amarillo);
                color: var(--precaptaciones-azul);
            }
            .precaptaciones__contador {
                color: #0f172a;
            }
            .precaptaciones__estado {
                border-radius: 8px;
                display: none;
                font-size: 13px;
                font-weight: 800;
                margin: -12px 0 16px;
                padding: 10px 12px;
            }
            .precaptaciones__estado.is-loading,
            .precaptaciones__estado.is-error {
                display: block;
            }
            .precaptaciones__estado.is-loading {
                background: #eff6ff;
                color: #1d4ed8;
            }
            .precaptaciones__estado.is-error {
                background: #fef2f2;
                color: #b91c1c;
            }
            .precaptaciones.is-loading [data-precaptaciones-results] {
                opacity: .62;
                pointer-events: none;
            }
            .precaptaciones__bulk-group {
                align-items: flex-start;
                display: flex;
                flex-wrap: wrap;
                gap: 12px;
                justify-content: flex-end;
            }
            .precaptaciones__bulk {
                align-items: center;
                display: flex;
                flex-wrap: wrap;
                gap: 10px;
            }
            .precaptaciones__bulk-button {
                align-items: center;
                background: #061d49;
                border: 0;
                border-radius: 8px;
                color: #fff;
                cursor: pointer;
                display: inline-flex;
                gap: 8px;
                font-size: 14px;
                font-weight: 900;
                min-height: 44px;
                padding: 10px 14px;
                transition: background-color .16s ease, box-shadow .16s ease, opacity .16s ease;
            }
            .precaptaciones__bulk-button:hover {
                background: #0a2b6f;
            }
            .precaptaciones__bulk-button:focus {
                box-shadow: 0 0 0 4px rgba(6, 29, 73, .18);
                outline: none;
            }
            .precaptaciones__bulk-button:disabled {
                cursor: not-allowed;
                opacity: .52;
            }
            .precaptaciones__bulk-button svg {
                height: 17px;
                width: 17px;
            }
            .precaptaciones__bulk-count {
                color: #475569;
                font-size: 13px;
                font-weight: 800;
            }
            .precaptaciones__bulk-message {
                border-radius: 8px;
                display: none;
                font-size: 13px;
                font-weight: 800;
                padding: 8px 10px;
            }
            .precaptaciones__bulk-message.is-success {
                background: #ecfdf5;
                color: #047857;
                display: inline-flex;
            }
            .precaptaciones__bulk-message.is-error {
                background: #fef2f2;
                color: #b91c1c;
                display: inline-flex;
            }
            /* Tabla en tarjeta con el estilo de Inmuebles (encabezado claro, filas con línea suave). */
            .precaptaciones__tabla-wrap {
                background: #fff;
                border: 1px solid #e9edff;
                border-radius: 16px;
                overflow-x: auto;
                width: 100%;
            }
            .precaptaciones__tabla {
                border-collapse: collapse;
                color: #001944;
                font-size: 13px;
                min-width: 920px;
                table-layout: fixed;
                width: 100%;
            }
            .precaptaciones__tabla th {
                background: #f2f3ff;
                color: #4b5d8c;
                font-size: 11px;
                font-weight: 600;
                letter-spacing: .05em;
                padding: 12px;
                text-align: center;
                text-transform: uppercase;
                vertical-align: middle;
            }
            .precaptaciones__tabla td {
                background: #fff;
                border-bottom: 1px solid #e9edff;
                padding: 12px;
                text-align: center;
                vertical-align: middle;
                word-break: break-word;
            }
            .precaptaciones__tabla tbody tr:last-child td {
                border-bottom: 0;
            }
            .precaptaciones__tabla tbody tr:hover td {
                background: #f7f8ff;
            }
            .precaptaciones__tabla th:nth-child(1),
            .precaptaciones__tabla td:nth-child(1) {
                width: 138px;
            }
            .precaptaciones__tabla th:nth-child(2),
            .precaptaciones__tabla td:nth-child(2) {
                width: 130px;
            }
            .precaptaciones__acciones {
                align-items: center;
                display: flex;
                flex-direction: column;
                gap: 8px;
                justify-content: center;
                text-align: center;
            }
            .precaptaciones__detalle,
            .precaptaciones__editar,
            .precaptaciones__duplicada,
            .precaptaciones__sin-informacion {
                align-items: center;
                border: 0;
                border-radius: 8px;
                cursor: pointer;
                display: inline-flex;
                gap: 8px;
                font-size: 12px;
                font-weight: 800;
                min-height: 36px;
                justify-content: center;
                line-height: 1.12;
                max-width: 112px;
                padding: 8px 10px;
                text-decoration: none;
                transition: background-color .16s ease, box-shadow .16s ease;
                width: 100%;
                white-space: normal;
                word-break: normal;
            }
            .precaptaciones__detalle {
                background: #061d49;
                color: #fff;
            }
            .precaptaciones__detalle:hover {
                background: #0a2b6f;
            }
            .precaptaciones__detalle:focus {
                box-shadow: 0 0 0 4px rgba(6, 29, 73, .2);
                outline: none;
            }
            .precaptaciones__editar {
                background: var(--precaptaciones-amarillo);
                color: var(--precaptaciones-azul);
            }
            .precaptaciones__editar:hover {
                background: #ffd36d;
            }
            .precaptaciones__editar:focus {
                box-shadow: 0 0 0 4px rgba(255, 194, 61, .45);
                outline: none;
            }
            .precaptaciones__duplicada {
                background: #fef2f2;
                border: 1px solid #fecaca;
                color: #991b1b;
            }
            .precaptaciones__duplicada:hover {
                background: #fee2e2;
            }
            .precaptaciones__duplicada:focus {
                box-shadow: 0 0 0 4px rgba(220, 38, 38, .16);
                outline: none;
            }
            .precaptaciones__sin-informacion {
                background: #f8fafc;
                border: 1px solid #cbd5e1;
                color: #334155;
                flex-direction: column;
                gap: 1px;
                min-height: 42px;
            }
            .precaptaciones__sin-informacion:hover {
                background: #e2e8f0;
            }
            .precaptaciones__sin-informacion:focus {
                box-shadow: 0 0 0 4px rgba(100, 116, 139, .2);
                outline: none;
            }
            .precaptaciones__evidencia {
                border-radius: 8px;
                display: block;
                height: 86px;
                margin: 0 auto;
                object-fit: cover;
                width: 108px;
            }
            .precaptaciones__evidencia-boton {
                background: transparent;
                border: 0;
                cursor: zoom-in;
                display: inline-block;
                padding: 0;
                position: relative;
            }
            .precaptaciones__evidencia-boton:focus {
                border-radius: 8px;
                box-shadow: 0 0 0 4px rgba(6, 29, 73, .16);
                outline: none;
            }
            .precaptaciones__evidencia-cuenta {
                align-items: center;
                background: rgba(6, 29, 73, .92);
                border-radius: 999px;
                bottom: 8px;
                color: #fff;
                display: inline-flex;
                font-size: 13px;
                font-weight: 900;
                justify-content: center;
                min-height: 28px;
                min-width: 34px;
                padding: 5px 8px;
                position: absolute;
                right: 8px;
            }
            .precaptaciones__sin-evidencia {
                color: #64748b;
                display: inline-block;
                font-size: 12px;
                font-weight: 800;
                line-height: 1.2;
            }
            /* Enlace a la tarea: texto oscuro sobre la píldora dorada (precaptacion.css), con contraste suficiente. */
            .precaptaciones__ticket-boton {
                align-items: center;
                background: transparent;
                border-radius: 8px;
                color: #001944 !important;
                display: inline-flex;
                font-size: 13px;
                font-weight: 900;
                justify-content: center;
                min-height: 36px;
                padding: 9px 12px;
                text-decoration: none !important;
                white-space: nowrap;
            }
            .precaptaciones__ticket-boton:hover,
            .precaptaciones__ticket-boton:focus {
                background: transparent;
                color: #001944 !important;
                text-decoration: underline !important;
            }
            .precaptaciones-lightbox[hidden] {
                display: none;
            }
            .precaptaciones-lightbox {
                align-items: center;
                background: rgba(15, 23, 42, .86);
                display: flex;
                inset: 0;
                justify-content: center;
                padding: 22px;
                position: fixed;
                z-index: 100000;
            }
            .precaptaciones-lightbox__panel {
                align-items: center;
                display: grid;
                gap: 14px;
                grid-template-columns: 48px minmax(0, 1fr) 48px;
                max-width: min(1100px, 100%);
                width: 100%;
            }
            .precaptaciones-lightbox__figure {
                margin: 0;
                min-width: 0;
                text-align: center;
            }
            .precaptaciones-lightbox__image {
                background: #0f172a;
                border-radius: 8px;
                box-shadow: 0 24px 70px rgba(0, 0, 0, .35);
                max-height: calc(100vh - 140px);
                max-width: 100%;
                object-fit: contain;
            }
            .precaptaciones-lightbox__count {
                color: #fff;
                font-size: 14px;
                font-weight: 800;
                margin-top: 10px;
            }
            .precaptaciones-lightbox__close,
            .precaptaciones-lightbox__nav {
                align-items: center;
                background: #fff;
                border: 0;
                border-radius: 8px;
                color: #061d49;
                cursor: pointer;
                display: inline-flex;
                font-size: 24px;
                font-weight: 900;
                height: 48px;
                justify-content: center;
                width: 48px;
            }
            .precaptaciones-lightbox__close {
                position: absolute;
                right: 18px;
                top: 18px;
            }
            .precaptaciones-lightbox__nav:disabled {
                cursor: default;
                opacity: .38;
            }
            .precaptaciones-detalle {
                display: grid;
                gap: 14px;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                margin: 0;
                padding: 22px;
            }
            .precaptaciones-detalle__item {
                background: #f8fafc;
                border: 1px solid var(--precaptaciones-borde);
                border-radius: 8px;
                margin: 0;
                min-width: 0;
                padding: 12px;
            }
            .precaptaciones-detalle__item--wide {
                grid-column: 1 / -1;
            }
            .precaptaciones-detalle dt {
                color: #64748b;
                font-size: 12px;
                font-weight: 900;
                margin: 0 0 5px;
                text-transform: uppercase;
            }
            .precaptaciones-detalle dd {
                color: #0f172a;
                font-size: 14px;
                font-weight: 700;
                line-height: 1.45;
                margin: 0;
                overflow-wrap: anywhere;
            }
            .precaptaciones__vacio {
                font-weight: 700;
                padding: 28px;
            }
            .precaptaciones__paginacion {
                display: flex;
                flex-wrap: wrap;
                gap: 6px;
                justify-content: center;
                margin-top: 20px;
            }
            .precaptaciones__paginacion button {
                background: #fff;
                border: 1px solid var(--precaptaciones-borde);
                border-radius: 8px;
                color: #334155;
                cursor: pointer;
                font-weight: 800;
                padding: 8px 11px;
                text-decoration: none;
            }
            .precaptaciones__paginacion button.is-active {
                background: var(--precaptaciones-azul);
                color: #fff;
            }
            .precaptaciones-precap-modal[hidden] {
                display: none;
            }
            .precaptaciones-precap-modal {
                align-items: center;
                display: flex;
                inset: 0;
                justify-content: center;
                padding: 18px;
                position: fixed;
                z-index: 99999;
            }
            body.precaptaciones-precap-modal-open {
                overflow: hidden;
            }
            /* Popups de precaptación con el diseño del panel (tokens de tailwind.config.cjs, como Inmuebles y Llamadas). */
            .precaptaciones-precap-modal__backdrop {
                background: rgba(0, 25, 68, .45);
                inset: 0;
                position: absolute;
            }
            .precaptaciones-precap-modal__panel {
                background: #fff;
                border: 1px solid #e9edff;
                border-radius: 24px;
                box-shadow: 0 25px 60px -15px rgba(0, 25, 68, .35);
                max-height: min(780px, calc(100vh - 36px));
                max-width: 820px;
                overflow: auto;
                position: relative;
                width: min(820px, 100%);
            }
            .precaptaciones-precap-modal__header {
                align-items: flex-start;
                background: #faf8ff;
                border-bottom: 1px solid #e9edff;
                display: flex;
                gap: 16px;
                justify-content: space-between;
                padding: 20px 24px;
            }
            .precaptaciones-precap-modal__eyebrow {
                color: #4b5d8c;
                font-size: 11px;
                font-weight: 600;
                letter-spacing: .05em;
                margin: 0 0 2px;
                text-transform: uppercase;
            }
            .precaptaciones-precap-modal__header h2 {
                color: #001944;
                font-size: 20px;
                font-weight: 700;
                letter-spacing: 0;
                line-height: 1.25;
                margin: 0;
            }
            .precaptaciones-precap-modal__close {
                align-items: center;
                background: #f2f3ff;
                border: 1px solid #e9edff;
                border-radius: 12px;
                color: #4b5d8c;
                cursor: pointer;
                display: inline-flex;
                flex: 0 0 40px;
                height: 40px;
                justify-content: center;
                padding: 0;
                width: 40px;
            }
            .precaptaciones-precap-modal__close:hover {
                background: #e1e8ff;
                color: #001944;
            }
            .precaptaciones-precap-modal__close svg {
                height: 18px;
                width: 18px;
            }
            .precaptaciones-precap-modal__form {
                padding: 24px;
            }
            .precaptaciones-precap-modal__grid {
                display: grid;
                gap: 16px;
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
            .precaptaciones-precap-modal__grid label {
                color: #4b5d8c;
                display: flex;
                flex-direction: column;
                font-size: 12px;
                font-weight: 600;
                gap: 6px;
                min-width: 0;
            }
            .precaptaciones-precap-modal__wide {
                grid-column: 1 / -1;
            }
            .precaptaciones-precap-modal .precaptaciones__control {
                background: #f2f3ff;
                border: 1px solid rgba(208, 198, 174, .4);
                border-radius: 12px;
                color: #001944;
                font-size: 13px;
                font-weight: 400;
                min-height: 42px;
            }
            .precaptaciones-precap-modal .precaptaciones__control:focus {
                background: #fff;
                border-color: #735c00;
                box-shadow: 0 0 0 1px #735c00;
                outline: none;
            }
            .precaptaciones-precap-modal textarea.precaptaciones__control {
                line-height: 1.5;
                min-height: 104px;
                resize: vertical;
            }
            .precaptaciones-precap-modal__pph-note {
                background: #fff8e1;
                border: 1px solid rgba(248, 207, 74, .55);
                border-radius: 12px;
                color: #574500;
                font-size: 13px;
                font-weight: 500;
                line-height: 1.5;
                padding: 12px 14px;
            }
            .precaptaciones-precap-modal__message {
                border-radius: 12px;
                display: none;
                font-size: 13px;
                font-weight: 600;
                margin-top: 16px;
                padding: 12px 14px;
            }
            .precaptaciones-precap-modal__message.is-success {
                background: #effdf7;
                color: #00664f;
                display: block;
            }
            .precaptaciones-precap-modal__message.is-error {
                background: #ffdad6;
                color: #93000a;
                display: block;
            }
            .precaptaciones-precap-modal__footer {
                align-items: center;
                border-top: 1px solid #e9edff;
                display: flex;
                gap: 12px;
                justify-content: flex-end;
                margin: 24px -24px -24px;
                padding: 16px 24px;
            }
            .precaptaciones-precap-modal__primary,
            .precaptaciones-precap-modal__secondary {
                align-items: center;
                border-radius: 12px;
                cursor: pointer;
                display: inline-flex;
                font-size: 13px;
                font-weight: 600;
                justify-content: center;
                min-height: 42px;
                padding: 10px 18px;
            }
            .precaptaciones-precap-modal__primary {
                background: #735c00;
                border: 0;
                color: #fff;
            }
            .precaptaciones-precap-modal__primary:hover {
                background: #5c4a00;
            }
            .precaptaciones-precap-modal__primary[disabled] {
                cursor: wait;
                opacity: .72;
            }
            .precaptaciones-precap-modal__secondary {
                background: #f2f3ff;
                border: 1px solid rgba(208, 198, 174, .3);
                color: #001944;
            }
            .precaptaciones-precap-modal__secondary:hover {
                background: #e9edff;
            }
            /* Editar resultado: preguntas numeradas con burbujas (precap-chip) y los campos que piden sus respuestas. */
            .precap-edit-title {
                align-items: flex-start;
                display: flex;
                gap: 14px;
                min-width: 0;
            }
            .precap-edit-lead {
                color: #4b5d8c;
                font-size: 13px;
                line-height: 1.5;
                margin: 4px 0 0;
            }
            .precap-edit {
                display: flex;
                flex-direction: column;
                gap: 16px;
            }
            .precap-edit-step {
                background: #fff;
                border: 1px solid #e9edff;
                border-radius: 16px;
                margin: 0;
                min-width: 0;
                padding: 16px 18px;
            }
            .precap-edit-step legend {
                align-items: center;
                color: #001944;
                display: flex;
                float: left;
                font-size: 14px;
                font-weight: 600;
                gap: 10px;
                margin: 0 0 12px;
                padding: 0;
                width: 100%;
            }
            .precap-edit-step legend + * {
                clear: both;
            }
            .precap-edit-num {
                align-items: center;
                background: #0b2e67;
                border-radius: 999px;
                color: #fff;
                display: inline-flex;
                flex: 0 0 24px;
                font-size: 12px;
                font-weight: 700;
                height: 24px;
                justify-content: center;
            }
            .precap-edit .precap-chip {
                cursor: pointer;
                display: inline-flex;
                margin: 0;
                position: relative;
            }
            .precap-edit .precap-chip input {
                height: 1px;
                min-height: 0;
                opacity: 0;
                padding: 0;
                pointer-events: none;
                position: absolute;
                width: 1px;
            }
            .precap-edit .precap-chip input:disabled + span {
                cursor: not-allowed;
                opacity: .5;
            }
            .precap-edit-help {
                color: #4b5d8c;
                font-size: 12px;
                line-height: 1.5;
                margin: 10px 0 0;
            }
            .precap-edit-help strong {
                color: #001944;
            }
            .precap-edit-grid {
                display: grid;
                gap: 14px 16px;
                grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            }
            .precap-edit-grid:not(:has(> label:not([hidden]))) {
                display: none;
            }
            .precap-edit-grid label,
            .precap-edit-notes {
                color: #4b5d8c;
                display: flex;
                flex-direction: column;
                font-size: 12px;
                font-weight: 600;
                gap: 6px;
                min-width: 0;
            }
            .precap-assign-fixed {
                align-items: center;
                background: #f2f3ff;
                border: 1px solid rgba(208, 198, 174, .4);
                border-radius: 12px;
                color: #001944;
                display: flex;
                font-size: 13px;
                gap: 8px;
                min-height: 42px;
                padding: 8px 12px;
            }
            .precap-assign-fixed .material-symbols-outlined {
                color: #4b5d8c;
                font-size: 18px;
            }
            .precap-assign-fixed strong {
                font-weight: 500;
            }
            .precap-edit-grid label[hidden] {
                display: none;
            }
            .precap-edit-grid label b,
            .precap-edit-notes b {
                color: #ba1a1a;
            }
            .precap-edit-grid small,
            .precap-edit-notes small {
                color: #4b5d8c;
                font-size: 11px;
                font-weight: 400;
                line-height: 1.45;
                overflow-wrap: anywhere;
            }
            .precap-edit-note {
                align-items: flex-start;
                background: #fff8e1;
                border: 1px solid rgba(248, 207, 74, .55);
                border-radius: 12px;
                color: #574500;
                display: flex;
                font-size: 13px;
                gap: 10px;
                line-height: 1.5;
                margin: 0;
                padding: 12px 14px;
            }
            .precap-edit-note[hidden] {
                display: none;
            }
            .precap-edit-note .material-symbols-outlined {
                font-size: 20px;
            }
            .precap-edit-note--warn {
                background: #fff0ed;
                border-color: #f7c5bb;
                color: #9c2b1b;
            }
            .precap-edit-contact {
                background: #faf8ff;
                border: 1px solid #e9edff;
                border-radius: 16px;
                padding: 0 18px;
            }
            .precap-edit-contact summary {
                align-items: center;
                color: #001944;
                cursor: pointer;
                display: flex;
                font-size: 13px;
                font-weight: 600;
                gap: 8px;
                list-style: none;
                min-height: 48px;
            }
            .precap-edit-contact summary::-webkit-details-marker {
                display: none;
            }
            .precap-edit-contact summary::after {
                color: #4b5d8c;
                content: "expand_more";
                font-family: "Material Symbols Outlined";
                font-size: 20px;
                margin-left: auto;
            }
            .precap-edit-contact[open] summary::after {
                content: "expand_less";
            }
            .precap-edit-contact summary small {
                color: #4b5d8c;
                font-size: 11px;
                font-weight: 400;
            }
            .precap-edit-contact summary .material-symbols-outlined {
                color: #735c00;
                font-size: 20px;
            }
            .precap-edit-contact[open] {
                padding-bottom: 18px;
            }
            .precap-edit .precaptaciones-precap-modal__message {
                margin-top: 0;
            }
            .precap-edit .precaptaciones-precap-modal__footer {
                margin-top: 8px;
            }
            @media (max-width: 1024px) {
                .precaptaciones__filtros-grid {
                    grid-template-columns: repeat(2, minmax(170px, 1fr));
                }
                .precaptaciones-precap-modal__grid {
                    grid-template-columns: repeat(2, minmax(0, 1fr));
                }
            }
            @media (max-width: 640px) {
                .precaptaciones__filtros-grid,
                .precaptaciones__fecha {
                    grid-template-columns: 1fr;
                }
                .precaptaciones__filtros-grid,
                .precaptaciones__filtros-titulo,
                .precaptaciones__acciones-filtro {
                    padding-left: 14px;
                    padding-right: 14px;
                }
                .precaptaciones__filtros-heading {
                    font-size: 24px;
                }
                .precaptaciones__acciones-filtro .precaptaciones__boton-filtrar,
                .precaptaciones__acciones-filtro .precaptaciones__boton-limpiar {
                    width: 100%;
                }
                .precaptaciones-precap-modal {
                    align-items: flex-end;
                    padding: 0;
                }
                .precaptaciones-precap-modal__panel {
                    border-radius: 14px 14px 0 0;
                    max-height: 92vh;
                }
                .precaptaciones-precap-modal__grid {
                    grid-template-columns: 1fr;
                }
                .precaptaciones-precap-modal__footer {
                    align-items: stretch;
                    flex-direction: column-reverse;
                }
                .precaptaciones-detalle {
                    grid-template-columns: 1fr;
                    padding: 16px;
                }
                .precaptaciones-precap-modal__primary,
                .precaptaciones-precap-modal__secondary {
                    width: 100%;
                }
            }
        </style>
        <script>
            window.Precaptaciones = window.Precaptaciones || {
                ajaxUrl: "<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
            };
            (function () {
                const closeModal = (modal) => {
                    if (!modal) return;
                    modal.hidden = true;
                    document.body.classList.remove("precaptaciones-precap-modal-open");
                };
                const forceCloseModal = (modal) => {
                    if (!modal) return;
                    modal.hidden = true;
                    document.body.classList.remove("precaptaciones-precap-modal-open");
                };
                const openModal = (modal) => {
                    if (!modal) return;
                    modal.hidden = false;
                    document.body.classList.add("precaptaciones-precap-modal-open");
                    const firstInput = modal.querySelector("input:not([type='hidden']), select, textarea, button");
                    if (firstInput) firstInput.focus();
                    syncTicketField(modal);
                };
                // Respuestas del formulario Editar resultado. Al tercer intento sin respuesta se cierra (Workflow::apply).
                const precapEditState = (form) => {
                    const checked = (name) => { const input = form.querySelector('[name="' + name + '"]:checked'); return input ? input.value : ''; };
                    const admin = checked('tipo_gestion') === 'administrativa';
                    const outcome = admin ? '' : checked('resultado_contacto');
                    const third = outcome === 'no_contesto' && Number(form.dataset.precapUnanswered || 0) >= 2;
                    return { admin: admin, outcome: outcome, third: third, merit: outcome === 'contactado' ? checked('merece_ticket') : '' };
                };
                // Próxima llamada: el año mal escrito (0206) o la hora que ya pasó se avisan en el campo, antes de guardar
                // (las mismas reglas de ManagementHistory::nextCall).
                const checkNextCall = (input) => {
                    const now = new Date();
                    const limit = new Date(now); limit.setFullYear(limit.getFullYear() + 1);
                    const local = (date) => new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
                    input.max = local(limit);
                    let problem = '';
                    if (!input.disabled && input.value) {
                        const year = Number(input.value.split('-')[0]);
                        if (year < now.getFullYear() || input.value > local(limit)) {
                            problem = 'Revisa el año: quedó ' + input.value.split('-')[0] + ' y estamos en ' + now.getFullYear() + '. Puede ser hasta dentro de un año.';
                        } else if (input.value <= local(now)) {
                            problem = 'Esa fecha y hora ya pasaron: elige una que no haya pasado.';
                        }
                    }
                    input.setCustomValidity(problem);
                };
                const syncTicketField = (scope) => {
                    // Editar resultado: tres preguntas (qué hiciste, si contestó, qué sigue) y solo los campos que esas respuestas piden.
                    const form = scope && (scope.matches && scope.matches('[data-precaptaciones-precap-form]') ? scope : scope.querySelector('[data-precaptaciones-precap-form]'));
                    if (!form) return;
                    const state = precapEditState(form);
                    const reason = form.querySelector('[name="motivo_cierre"]');
                    const show = {
                        outcome: !state.admin,
                        third: state.third,
                        merit: state.outcome === 'contactado',
                        motivo: state.merit === 'No',
                        otro: state.merit === 'No' && (reason ? reason.value : '').trim().toLowerCase() === 'otro',
                        next: (state.outcome === 'contactado' && state.merit === 'Seguir llamando') || (state.outcome === 'no_contesto' && !state.third),
                        assign: state.merit === 'Si'
                    };
                    form.querySelectorAll('[data-precap-step]').forEach((step) => {
                        const on = Boolean(show[step.dataset.precapStep]);
                        step.hidden = !on;
                        step.querySelectorAll('input, select, textarea').forEach((field) => { field.disabled = !on; });
                    });
                    form.querySelectorAll('[name="resultado_contacto"]').forEach((radio) => { radio.required = show.outcome; });
                    form.querySelectorAll('[name="merece_ticket"]').forEach((radio) => { radio.required = show.merit; });
                    if (reason) reason.required = show.motivo;
                    const other = form.querySelector('[name="motivo_otro"]');
                    if (other) other.required = show.otro;
                    const next = form.querySelector('[name="proximo_contacto"]');
                    if (next) {
                        next.required = show.next;
                        checkNextCall(next);
                    }
                    const contact = form.querySelector('[data-precap-contact]');
                    if (contact && state.admin) contact.open = true;
                    const notes = form.querySelector('[data-precap-notes-label]');
                    if (notes) notes.textContent = state.admin ? '¿Qué datos corregiste?' : 'Notas de la llamada';
                    const submit = form.querySelector('button[type="submit"]');
                    if (submit && !submit.disabled) submit.textContent = state.admin ? 'Guardar datos' : (state.merit === 'Si' ? 'Guardar y crear la tarea' : 'Guardar respuesta');
                };
                // Abre una tarea en la ventana de tareas del panel que contiene esta página (commercial-dashboard.js, SCMOpenCase).
                const openTaskInPanel = (taskId) => {
                    try {
                        if (window.parent === window || typeof window.parent.SCMOpenCase !== "function") return false;
                    } catch (frameError) {
                        return false;
                    }
                    window.parent.postMessage({ type: "scm-open-task", pk: String(taskId || "") }, window.location.origin);
                    return true;
                };
                const showNotice = (type, title, text) => {
                    if (window.PrecapUI && typeof window.PrecapUI.fire === "function") {
                        return window.PrecapUI.fire({
                            confirmButtonColor: "#061d49",
                            icon: type,
                            text: text,
                            title: title
                        });
                    }
                    return Promise.resolve({ isConfirmed: true });
                };
                const confirmPphPoints = (form) => {
                    const isPph = Boolean(form.querySelector("[data-precaptaciones-pph-note]"));
                    const state = precapEditState(form);
                    if (!isPph || state.merit !== "No" || state.outcome !== "contactado") {
                        return Promise.resolve(true);
                    }

                    const text = "Esta precaptacion es Club PPH. Si marcas No, se registraran puntos PPH como inmueble no efectivo. Si debes continuar el seguimiento, usa Seguir llamando.";
                    if (window.PrecapUI && typeof window.PrecapUI.fire === "function") {
                        return window.PrecapUI.fire({
                            cancelButtonText: "Cancelar",
                            confirmButtonColor: "#061d49",
                            confirmButtonText: "Si, registrar No",
                            icon: "warning",
                            showCancelButton: true,
                            text: text,
                            title: "Confirmar puntos PPH"
                        }).then((result) => Boolean(result.isConfirmed));
                    }

                    return window.PrecapUI.confirm(text);
                };
                const syncTicketModalFromEdit = (editForm, ticketModal) => {
                    if (!editForm || !ticketModal) return;
                    const pairs = {
                        contacto: "solicitante",
                        correo: "correo_solicitante",
                        celular: "celular_solicitante"
                    };
                    Object.keys(pairs).forEach((sourceName) => {
                        const source = editForm.querySelector('[name="' + sourceName + '"]');
                        const target = ticketModal.querySelector('[name="' + pairs[sourceName] + '"]');
                        if (source && target) target.value = source.value || "";
                    });
                    const assignedSource = editForm.querySelector('[name="id_empleado_2"]');
                    const assignedTarget = ticketModal.querySelector('[name="asignado"]');
                    if (assignedSource && assignedTarget && assignedSource.value) {
                        assignedTarget.value = assignedSource.value;
                    }
                };
                const lightbox = {
                    index: 0,
                    urls: []
                };
                const getLightbox = () => {
                    let box = document.querySelector("[data-precaptaciones-lightbox]");
                    if (box) return box;
                    box = document.createElement("div");
                    box.className = "precaptaciones-lightbox";
                    box.hidden = true;
                    box.dataset.precaptacionesLightbox = "";
                    box.innerHTML = [
                        '<button class="precaptaciones-lightbox__close" type="button" data-precaptaciones-lightbox-close aria-label="Cerrar evidencia">x</button>',
                        '<div class="precaptaciones-lightbox__panel" role="dialog" aria-modal="true" aria-label="Evidencia">',
                        '<button class="precaptaciones-lightbox__nav" type="button" data-precaptaciones-lightbox-prev aria-label="Evidencia anterior">&lsaquo;</button>',
                        '<figure class="precaptaciones-lightbox__figure">',
                        '<img class="precaptaciones-lightbox__image" data-precaptaciones-lightbox-image alt="Evidencia ampliada">',
                        '<figcaption class="precaptaciones-lightbox__count" data-precaptaciones-lightbox-count></figcaption>',
                        '</figure>',
                        '<button class="precaptaciones-lightbox__nav" type="button" data-precaptaciones-lightbox-next aria-label="Evidencia siguiente">&rsaquo;</button>',
                        '</div>'
                    ].join("");
                    document.body.appendChild(box);
                    return box;
                };
                const renderLightbox = () => {
                    const box = getLightbox();
                    const image = box.querySelector("[data-precaptaciones-lightbox-image]");
                    const count = box.querySelector("[data-precaptaciones-lightbox-count]");
                    const prev = box.querySelector("[data-precaptaciones-lightbox-prev]");
                    const next = box.querySelector("[data-precaptaciones-lightbox-next]");
                    if (!image || !lightbox.urls.length) return;
                    image.src = lightbox.urls[lightbox.index];
                    if (count) count.textContent = (lightbox.index + 1).toLocaleString("es-CO") + " de " + lightbox.urls.length.toLocaleString("es-CO");
                    if (prev) prev.disabled = lightbox.urls.length <= 1;
                    if (next) next.disabled = lightbox.urls.length <= 1;
                };
                const openLightbox = (urls, index) => {
                    lightbox.urls = urls;
                    lightbox.index = index || 0;
                    const box = getLightbox();
                    renderLightbox();
                    box.hidden = false;
                    document.body.classList.add("precaptaciones-precap-modal-open");
                    const closeButton = box.querySelector("[data-precaptaciones-lightbox-close]");
                    if (closeButton) closeButton.focus();
                };
                const closeLightbox = () => {
                    const box = document.querySelector("[data-precaptaciones-lightbox]");
                    if (!box || box.hidden) return false;
                    box.hidden = true;
                    document.body.classList.remove("precaptaciones-precap-modal-open");
                    return true;
                };
                const moveLightbox = (step) => {
                    if (!lightbox.urls.length) return;
                    lightbox.index = (lightbox.index + step + lightbox.urls.length) % lightbox.urls.length;
                    renderLightbox();
                };
                const getPanel = (node) => node ? node.closest("[data-precaptaciones-panel]") : null;
                const currentPage = (panel) => {
                    const active = panel ? panel.querySelector("[data-precaptaciones-page].is-active") : null;
                    return active ? Number(active.dataset.precaptacionesPage || "1") : 1;
                };
                const updateActiveFilters = (panel, count) => {
                    const badge = panel ? panel.querySelector("[data-precaptaciones-active-filters]") : null;
                    if (!badge) return;
                    badge.hidden = false;
                    badge.textContent = count.toLocaleString("es-CO") + " activos";
                };
                const localActiveFilterCount = (form) => {
                    if (!form) return 0;
                    return Array.from(form.elements).filter((field) => {
                        return field.name && field.name.indexOf("precaptaciones_") === 0 && String(field.value || "").trim() !== "";
                    }).length;
                };
                const enforceLockedActions = (scope) => {
                    const root = scope || document;
                    root.querySelectorAll("[data-precaptaciones-row-id]").forEach((row) => {
                        const reason = String(row.dataset.precaptacionesReason || "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").trim().toLowerCase();
                        const shouldLock = row.dataset.precaptacionesActionsLocked === "1"
                            || row.dataset.precaptacionesHasTicket === "1"
                            || Boolean(row.querySelector(".precaptaciones__ticket-boton"))
                            || reason === "ticket creado";
                        if (!shouldLock) return;

                        row.querySelectorAll(".precaptaciones__editar, .precaptaciones__duplicada, .precaptaciones__sin-informacion").forEach((button) => button.remove());
                        const rowId = row.dataset.precaptacionesRowId || "";
                        if (rowId) {
                            const editModal = document.getElementById("precaptaciones-precap-modal-" + rowId);
                            if (editModal) editModal.remove();
                        }
                    });
                };
                const filterRequests = new WeakMap();
                const fetchResults = async (panel, page) => {
                    if (!panel) return;
                    const form = panel.querySelector("[data-precaptaciones-filters]");
                    const results = panel.querySelector("[data-precaptaciones-results]");
                    const status = panel.querySelector("[data-precaptaciones-status]");
                    if (!form || !results) return;
                    filterRequests.get(panel)?.abort();
                    const controller = new AbortController();
                    filterRequests.set(panel, controller);

                    const data = new FormData(form);
                    data.append("action", "precaptaciones_filtrar");
                    data.append("nonce", panel.dataset.nonce || "");
                    data.append("mode", panel.dataset.mode || "mis");
                    data.append("per_page", panel.dataset.perPage || "50");
                    data.append("page", String(page || 1));

                    panel.classList.add("is-loading");
                    if (status) {
                        status.className = "precaptaciones__estado is-loading";
                        status.textContent = "Filtrando precaptaciones...";
                    }

                    try {
                        const response = await window.PrecapFetch(window.Precaptaciones.ajaxUrl, {
                            method: "POST",
                            credentials: "same-origin",
                            signal: controller.signal,
                            body: data
                        });
                        const payload = await response.json();
                        if (filterRequests.get(panel) !== controller) return;
                        if (!payload.success) {
                            throw new Error(payload.data && payload.data.message ? payload.data.message : "No se pudo filtrar.");
                        }
                        results.innerHTML = payload.data.html || "";
                        const metrics = panel.querySelector("[data-precap-metrics]");
                        if (metrics && payload.data.metrics) metrics.innerHTML = payload.data.metrics;
                        const states = panel.querySelector("[data-precap-states]");
                        if (states && payload.data.states) states.innerHTML = payload.data.states;
                        const total = panel.querySelector("[data-precap-total]");
                        if (total && payload.data.total) total.textContent = payload.data.total;
                        Object.entries(payload.data.normalization || {}).forEach(([kind, count]) => {
                            const button = panel.querySelector('[data-precaptaciones-normalizar-' + kind + ']');
                            if (!button) return;
                            button.dataset.count = String(count);
                            button.disabled = Number(count) <= 0;
                            const badge = button.closest('.precaptaciones__bulk').querySelector('[data-precaptaciones-bulk-count]');
                            if (badge) badge.textContent = Number(count).toLocaleString('es-CO');
                        });
                        enforceLockedActions(results);
                        updateActiveFilters(panel, Number(payload.data.active_filters || localActiveFilterCount(form)));
                        if (status) {
                            status.className = "precaptaciones__estado";
                            status.textContent = "";
                        }
                    } catch (error) {
                        if (error.name === "AbortError") return;
                        if (status) {
                            status.className = "precaptaciones__estado is-error";
                            status.textContent = error.message || "No se pudo filtrar.";
                        }
                    } finally {
                        if (filterRequests.get(panel) === controller) panel.classList.remove("is-loading");
                    }
                };
                const filterTimers = new WeakMap();
                const scheduleFetch = (panel) => {
                    if (!panel) return;
                    window.clearTimeout(filterTimers.get(panel));
                    filterTimers.set(panel, window.setTimeout(() => fetchResults(panel, 1), 350));
                };
                enforceLockedActions(document);
                document.addEventListener('DOMContentLoaded', () => {
                    const query = new URLSearchParams(window.location.search);
                    if (query.get('abrir') === 'detalles' && /^\d+$/.test(query.get('precaptaciones_id') || '')) openModal(document.getElementById('precaptaciones-detalle-modal-' + query.get('precaptaciones_id')));
                });

                document.addEventListener("click", async (event) => {
                    const evidenceButton = event.target.closest("[data-precaptaciones-evidence]");
                    if (evidenceButton) {
                        try {
                            const urls = JSON.parse(evidenceButton.dataset.precaptacionesEvidence || "[]");
                            if (Array.isArray(urls) && urls.length) {
                                openLightbox(urls, 0);
                            }
                        } catch (error) {
                            window.open(evidenceButton.querySelector("img")?.src || "", "_blank", "noopener");
                        }
                        return;
                    }

                    if (event.target.closest("[data-precaptaciones-lightbox-close]") || event.target.matches("[data-precaptaciones-lightbox]")) {
                        closeLightbox();
                        return;
                    }

                    if (event.target.closest("[data-precaptaciones-lightbox-prev]")) {
                        moveLightbox(-1);
                        return;
                    }

                    if (event.target.closest("[data-precaptaciones-lightbox-next]")) {
                        moveLightbox(1);
                        return;
                    }

                    const clearButton = event.target.closest("[data-precaptaciones-clear-filters]");
                    if (clearButton) {
                        const panel = getPanel(clearButton);
                        const form = panel ? panel.querySelector("[data-precaptaciones-filters]") : null;
                        if (form) {
                            form.reset();
                            form.querySelectorAll('[name^="precaptaciones_"]').forEach(control => { control.value = ''; });
                            panel.querySelectorAll('[data-precap-contact-filter]').forEach(tab => { const active = tab.dataset.precapContactFilter === ''; tab.classList.toggle('is-active', active); tab.setAttribute('aria-pressed', String(active)); });
                            updateActiveFilters(panel, 0);
                            fetchResults(panel, 1);
                        }
                        return;
                    }

                    const pageButton = event.target.closest("[data-precaptaciones-page]");
                    if (pageButton) {
                        fetchResults(getPanel(pageButton), Number(pageButton.dataset.precaptacionesPage || "1"));
                        return;
                    }

                    const normalizarPromocionadoButton = event.target.closest("[data-precaptaciones-normalizar-promocionado]");
                    if (normalizarPromocionadoButton) {
                        const count = Number(normalizarPromocionadoButton.dataset.count || "0");
                        const panel = getPanel(normalizarPromocionadoButton);
                        const wrapper = normalizarPromocionadoButton.closest(".precaptaciones__bulk");
                        const message = wrapper ? wrapper.querySelector("[data-precaptaciones-bulk-message]") : null;
                        if (count <= 0) return;

                        const confirmed = await window.PrecapUI.confirm(
                            "Se normalizaran " + count.toLocaleString("es-CO") + " valores de Promocionado por al formato serializado. ¿Continuar?"
                        );
                        if (!confirmed) return;

                        const originalText = normalizarPromocionadoButton.textContent;
                        normalizarPromocionadoButton.disabled = true;
                        normalizarPromocionadoButton.textContent = "Normalizando...";
                        if (message) {
                            message.className = "precaptaciones__bulk-message";
                            message.textContent = "";
                        }

                        const data = new FormData();
                        data.append("action", "precaptaciones_normalizar_promocionado_por");
                        data.append("nonce", normalizarPromocionadoButton.dataset.nonce || "");

                        window.PrecapFetch(window.Precaptaciones.ajaxUrl, {
                            method: "POST",
                            credentials: "same-origin",
                            body: data
                        })
                            .then((response) => response.json())
                            .then((payload) => {
                                if (!payload.success) {
                                    throw new Error(payload.data && payload.data.message ? payload.data.message : "No se pudo normalizar.");
                                }
                                normalizarPromocionadoButton.textContent = originalText;
                                normalizarPromocionadoButton.dataset.count = String(payload.data.remaining || 0);
                                normalizarPromocionadoButton.disabled = Number(payload.data.remaining || 0) <= 0;
                                wrapper.querySelector('[data-precaptaciones-bulk-count]').textContent = String(payload.data.remaining || 0);
                                if (message) {
                                    message.className = "precaptaciones__bulk-message is-success";
                                    message.textContent = payload.data.message || "Normalizacion completada.";
                                }
                                setTimeout(() => fetchResults(panel, currentPage(panel)), 650);
                            })
                            .catch((error) => {
                                if (message) {
                                    message.className = "precaptaciones__bulk-message is-error";
                                    message.textContent = error.message || "No se pudo normalizar.";
                                }
                                normalizarPromocionadoButton.disabled = false;
                                normalizarPromocionadoButton.textContent = originalText;
                            });
                        return;
                    }

                    const normalizarCompetenciaButton = event.target.closest("[data-precaptaciones-normalizar-competencia]");
                    if (normalizarCompetenciaButton) {
                        const count = Number(normalizarCompetenciaButton.dataset.count || "0");
                        const panel = getPanel(normalizarCompetenciaButton);
                        const wrapper = normalizarCompetenciaButton.closest(".precaptaciones__bulk");
                        const message = wrapper ? wrapper.querySelector("[data-precaptaciones-bulk-message]") : null;
                        if (count <= 0) return;

                        const confirmed = await window.PrecapUI.confirm(
                            "Se normalizaran " + count.toLocaleString("es-CO") + " valores de Competencia al formato serializado. ¿Continuar?"
                        );
                        if (!confirmed) return;

                        const originalText = normalizarCompetenciaButton.textContent;
                        normalizarCompetenciaButton.disabled = true;
                        normalizarCompetenciaButton.textContent = "Normalizando...";
                        if (message) {
                            message.className = "precaptaciones__bulk-message";
                            message.textContent = "";
                        }

                        const data = new FormData();
                        data.append("action", "precaptaciones_normalizar_competencia");
                        data.append("nonce", normalizarCompetenciaButton.dataset.nonce || "");

                        window.PrecapFetch(window.Precaptaciones.ajaxUrl, {
                            method: "POST",
                            credentials: "same-origin",
                            body: data
                        })
                            .then((response) => response.json())
                            .then((payload) => {
                                if (!payload.success) {
                                    throw new Error(payload.data && payload.data.message ? payload.data.message : "No se pudo normalizar.");
                                }
                                normalizarCompetenciaButton.textContent = originalText;
                                normalizarCompetenciaButton.dataset.count = String(payload.data.remaining || 0);
                                normalizarCompetenciaButton.disabled = Number(payload.data.remaining || 0) <= 0;
                                wrapper.querySelector('[data-precaptaciones-bulk-count]').textContent = String(payload.data.remaining || 0);
                                if (message) {
                                    message.className = "precaptaciones__bulk-message is-success";
                                    message.textContent = payload.data.message || "Normalizacion completada.";
                                }
                                setTimeout(() => fetchResults(panel, currentPage(panel)), 650);
                            })
                            .catch((error) => {
                                if (message) {
                                    message.className = "precaptaciones__bulk-message is-error";
                                    message.textContent = error.message || "No se pudo normalizar.";
                                }
                                normalizarCompetenciaButton.disabled = false;
                                normalizarCompetenciaButton.textContent = originalText;
                            });
                        return;
                    }

                    const normalizarRazonCreadoButton = event.target.closest("[data-precaptaciones-normalizar-razon-creado]");
                    if (normalizarRazonCreadoButton) {
                        const count = Number(normalizarRazonCreadoButton.dataset.count || "0");
                        const panel = getPanel(normalizarRazonCreadoButton);
                        const wrapper = normalizarRazonCreadoButton.closest(".precaptaciones__bulk");
                        const message = wrapper ? wrapper.querySelector("[data-precaptaciones-bulk-message]") : null;
                        if (count <= 0) return;

                        const confirmed = await window.PrecapUI.confirm(
                            "Se cambiaran " + count.toLocaleString("es-CO") + " razones de Creado a Tarea creada. ¿Continuar?"
                        );
                        if (!confirmed) return;

                        const originalText = normalizarRazonCreadoButton.textContent;
                        normalizarRazonCreadoButton.disabled = true;
                        normalizarRazonCreadoButton.textContent = "Actualizando...";
                        if (message) {
                            message.className = "precaptaciones__bulk-message";
                            message.textContent = "";
                        }

                        const data = new FormData();
                        data.append("action", "precaptaciones_normalizar_razon_creado");
                        data.append("nonce", normalizarRazonCreadoButton.dataset.nonce || "");

                        window.PrecapFetch(window.Precaptaciones.ajaxUrl, {
                            method: "POST",
                            credentials: "same-origin",
                            body: data
                        })
                            .then((response) => response.json())
                            .then((payload) => {
                                if (!payload.success) {
                                    throw new Error(payload.data && payload.data.message ? payload.data.message : "No se pudo actualizar.");
                                }
                                if (message) {
                                    message.className = "precaptaciones__bulk-message is-success";
                                    message.textContent = payload.data.message || "Actualizacion completada.";
                                }
                                setTimeout(() => fetchResults(panel, currentPage(panel)), 650);
                            })
                            .catch((error) => {
                                if (message) {
                                    message.className = "precaptaciones__bulk-message is-error";
                                    message.textContent = error.message || "No se pudo actualizar.";
                                }
                                normalizarRazonCreadoButton.disabled = false;
                                normalizarRazonCreadoButton.textContent = originalText;
                            });
                        return;
                    }

                    const estadoButton = event.target.closest("[data-precaptaciones-duplicada], [data-precaptaciones-sin-informacion]");
                    if (estadoButton) {
                        const isSinInformacion = Boolean(estadoButton.matches("[data-precaptaciones-sin-informacion]"));
                        const panel = getPanel(estadoButton);
                        const text = isSinInformacion
                            ? "Esta precaptación quedará marcada como sin información. Confirma que faltan los datos necesarios para continuar."
                            : "Esta precaptación quedará marcada como duplicada. Confirma que la oportunidad ya está registrada.";
                        const title = isSinInformacion ? "Marcar sin informacion" : "Marcar duplicada";
                        const confirmText = isSinInformacion ? "Si, marcar sin informacion" : "Si, marcar duplicada";
                        const action = isSinInformacion ? "precaptaciones_marcar_sin_informacion" : "precaptaciones_marcar_duplicada";
                        const successTitle = isSinInformacion ? "Sin informacion" : "Duplicada";
                        const fallbackSuccess = isSinInformacion ? "Precaptacion marcada como sin informacion." : "Precaptacion marcada como duplicada.";
                        const fallbackError = isSinInformacion ? "No se pudo marcar sin informacion." : "No se pudo marcar duplicada.";
                        let confirmed = true;
                        if (window.PrecapUI && typeof window.PrecapUI.fire === "function") {
                            const result = await window.PrecapUI.fire({
                                cancelButtonText: "Cancelar",
                                confirmButtonColor: "#991b1b",
                                confirmButtonText: confirmText,
                                icon: "warning",
                                showCancelButton: true,
                                text: text,
                                title: title
                            });
                            confirmed = Boolean(result.isConfirmed);
                        } else {
                            confirmed = await window.PrecapUI.confirm(text);
                        }
                        if (!confirmed) return;

                        const originalText = estadoButton.textContent;
                        estadoButton.disabled = true;
                        estadoButton.textContent = "Guardando...";

                        const data = new FormData();
                        data.append("action", action);
                        data.append("nonce", estadoButton.dataset.nonce || "");
                        data.append("id_precaptacion", estadoButton.dataset.id || "");

                        window.PrecapFetch(window.Precaptaciones.ajaxUrl, {
                            method: "POST",
                            credentials: "same-origin",
                            body: data
                        })
                            .then((response) => response.json())
                            .then(async (payload) => {
                                if (!payload.success) {
                                    throw new Error(payload.data && payload.data.message ? payload.data.message : fallbackError);
                                }
                                await showNotice("success", successTitle, payload.data.message || fallbackSuccess);
                                fetchResults(panel, currentPage(panel));
                            })
                            .catch(async (error) => {
                                await showNotice("error", "No se pudo marcar", error.message || fallbackError);
                                estadoButton.disabled = false;
                                estadoButton.textContent = originalText;
                            });
                        return;
                    }

                    const bulkButton = event.target.closest("[data-precaptaciones-bulk-old-not-contacted]");
                    if (bulkButton) {
                        const count = Number(bulkButton.dataset.count || "0");
                        const panel = getPanel(bulkButton);
                        const wrapper = bulkButton.closest(".precaptaciones__bulk");
                        const message = wrapper ? wrapper.querySelector("[data-precaptaciones-bulk-message]") : null;
                        if (count <= 0) return;

                        const confirmed = await window.PrecapUI.confirm(
                            "Se marcaran " + count.toLocaleString("es-CO") + " precaptaciones anteriores a 2026 como contactadas. Razon: No contestó. ¿Continuar?"
                        );
                        if (!confirmed) return;

                        const originalText = bulkButton.textContent;
                        bulkButton.disabled = true;
                        bulkButton.textContent = "Actualizando...";
                        if (message) {
                            message.className = "precaptaciones__bulk-message";
                            message.textContent = "";
                        }

                        const data = new FormData();
                        data.append("action", "precaptaciones_marcar_antiguas_no_contactadas");
                        data.append("nonce", bulkButton.dataset.nonce || "");

                        window.PrecapFetch(window.Precaptaciones.ajaxUrl, {
                            method: "POST",
                            credentials: "same-origin",
                            body: data
                        })
                            .then((response) => response.json())
                            .then((payload) => {
                                if (!payload.success) {
                                    throw new Error(payload.data && payload.data.message ? payload.data.message : "No se pudo actualizar.");
                                }
                                if (message) {
                                    message.className = "precaptaciones__bulk-message is-success";
                                    message.textContent = payload.data.message || "Actualizacion completada.";
                                }
                                setTimeout(() => fetchResults(panel, currentPage(panel)), 650);
                            })
                            .catch((error) => {
                                if (message) {
                                    message.className = "precaptaciones__bulk-message is-error";
                                    message.textContent = error.message || "No se pudo actualizar.";
                                }
                                bulkButton.disabled = false;
                                bulkButton.textContent = originalText;
                            });
                        return;
                    }

                    const openTarget = event.target.closest("[data-precaptaciones-modal-open]");
                    if (openTarget) {
                        const panel = openTarget.closest('[data-precaptaciones-panel]');
                        window.clearTimeout(filterTimers.get(panel));
                        openModal(document.getElementById(openTarget.dataset.precaptacionesModalOpen));
                        return;
                    }

                    const closeTarget = event.target.closest("[data-precaptaciones-modal-close]");
                    if (closeTarget) {
                        closeModal(closeTarget.closest(".precaptaciones-precap-modal"));
                    }
                });

                document.addEventListener("keydown", (event) => {
                    if (event.key === "Escape") {
                        if (closeLightbox()) return;
                        closeModal(document.querySelector(".precaptaciones-precap-modal:not([hidden])"));
                    }
                    if (event.key === "ArrowLeft" && !getLightbox().hidden) {
                        moveLightbox(-1);
                    }
                    if (event.key === "ArrowRight" && !getLightbox().hidden) {
                        moveLightbox(1);
                    }
                });

                document.addEventListener("input", (event) => {
                    if (event.target.matches('[data-precaptaciones-precap-form] [name="proximo_contacto"]')) checkNextCall(event.target);
                });

                document.addEventListener("change", (event) => {
                    if (event.target.matches("[data-precaptaciones-precap-form] [name=merece_ticket], [data-precaptaciones-precap-form] [name=tipo_gestion], [data-precaptaciones-precap-form] [name=resultado_contacto], [data-precaptaciones-precap-form] [name=motivo_cierre]")) {
                        syncTicketField(event.target.closest(".precaptaciones-precap-modal"));
                    }
                    const filterForm = event.target.closest("[data-precaptaciones-filters]");
                    if (filterForm) {
                        fetchResults(getPanel(filterForm), 1);
                    }
                });

                document.addEventListener("input", (event) => {
                    const filterForm = event.target.closest("[data-precaptaciones-filters]");
                    if (filterForm) {
                        scheduleFetch(getPanel(filterForm));
                    }
                });

                document.addEventListener("submit", async (event) => {
                    const filterForm = event.target.closest("[data-precaptaciones-filters]");
                    if (filterForm) {
                        event.preventDefault();
                        fetchResults(getPanel(filterForm), 1);
                        return;
                    }

                    const ticketForm = event.target.closest("[data-precaptaciones-ticket-form]");
                    if (ticketForm) {
                        event.preventDefault();
                        const button = ticketForm.querySelector("button[type='submit']");
                        const message = ticketForm.querySelector("[data-precaptaciones-ticket-message]");
                        const originalText = button ? button.textContent : "";
                        if (button) {
                            button.disabled = true;
                            button.textContent = "Creando tarea...";
                        }
                        if (message) {
                            message.className = "precaptaciones-precap-modal__message";
                            message.textContent = "";
                        }
                        try {
                            const response = await window.PrecapFetch(window.Precaptaciones.ajaxUrl, {
                                method: "POST",
                                credentials: "same-origin",
                                body: new FormData(ticketForm)
                            });
                            const payload = await response.json();
                            if (!payload.success) {
                                throw new Error(payload.data && payload.data.message ? payload.data.message : "No se pudo crear la tarea.");
                            }
                            if (message) {
                                message.className = "precaptaciones-precap-modal__message is-success";
                                message.textContent = payload.data.message || "Tarea creada con exito.";
                            }
                            if (payload.data && payload.data.ticket_url) {
                                await showNotice("success", "Tarea creada", payload.data.message || "Tarea creada con exito.");
                                const panel = getPanel(ticketForm);
                                forceCloseModal(ticketForm.closest(".precaptaciones-precap-modal"));
                                fetchResults(panel, currentPage(panel));
                                // La tarea nueva se abre en su ventana del panel; fuera del panel, en esta misma pestaña.
                                if (!openTaskInPanel(payload.data.ticket_id)) window.location.href = payload.data.ticket_url;
                                return;
                            }
                            const panel = getPanel(ticketForm);
                            forceCloseModal(ticketForm.closest(".precaptaciones-precap-modal"));
                            fetchResults(panel, currentPage(panel));
                        } catch (error) {
                            if (message) {
                                message.className = "precaptaciones-precap-modal__message is-error";
                                message.textContent = error.message || "No se pudo crear la tarea.";
                            }
                            await showNotice("error", "No se pudo crear", error.message || "No se pudo crear la tarea.");
                            if (button) {
                                button.disabled = false;
                                button.textContent = originalText;
                            }
                        }
                        return;
                    }

                    const form = event.target.closest("[data-precaptaciones-precap-form]");
                    if (!form) return;

                    event.preventDefault();
                    const confirmedPph = await confirmPphPoints(form);
                    if (!confirmedPph) {
                        return;
                    }

                    const button = form.querySelector("button[type='submit']");
                    const message = form.querySelector("[data-precaptaciones-form-message]");
                    const originalText = button ? button.textContent : "";
                    if (button) {
                        button.disabled = true;
                        button.textContent = "Guardando...";
                    }
                    if (message) {
                        message.className = "precaptaciones-precap-modal__message";
                        message.textContent = "";
                    }

                    try {
                        const response = await window.PrecapFetch(window.Precaptaciones.ajaxUrl, {
                            method: "POST",
                            credentials: "same-origin",
                            body: (() => {
                                // Lo que el servidor exige aunque la pregunta no se muestre: actualizar datos no es una llamada y conserva
                                // lo que ya se había decidido; «No contestó» sigue llamando o, al tercer intento, cierra.
                                const data = new FormData(form);
                                const state = precapEditState(form);
                                if (state.admin) {
                                    data.set('resultado_contacto', 'por_llamar');
                                    data.set('merece_ticket', ['Si', 'No', 'Seguir llamando'].includes(form.dataset.precapMerit) ? form.dataset.precapMerit : 'No');
                                } else if (state.outcome === 'no_contesto') {
                                    data.set('merece_ticket', state.third ? 'No' : 'Seguir llamando');
                                }
                                return data;
                            })()
                        });
                        const payload = await response.json();
                        if (!payload.success) {
                            throw new Error(payload.data && payload.data.message ? payload.data.message : "No se pudo guardar.");
                        }
                        if (message) {
                            message.className = "precaptaciones-precap-modal__message is-success";
                            message.textContent = payload.data.message || "Precaptacion actualizada correctamente.";
                        }
                        await showNotice("success", "Guardado", payload.data.message || "Precaptacion actualizada correctamente.");
                        if (payload.data && payload.data.ticket_modal_id) {
                            let ticketModal = document.getElementById(payload.data.ticket_modal_id);
                            if (payload.data.ticket_modal_html) {
                                const oldTicketModal = document.getElementById(payload.data.ticket_modal_id);
                                if (oldTicketModal) oldTicketModal.remove();

                                const template = document.createElement("template");
                                template.innerHTML = String(payload.data.ticket_modal_html).trim();
                                ticketModal = template.content.firstElementChild;

                                const panelNode = form.closest("[data-precaptaciones-panel]");
                                const holder = (panelNode ? panelNode.querySelector(".precaptaciones__modales") : null) || document.body;
                                if (ticketModal) holder.appendChild(ticketModal);
                            }
                            if (!ticketModal) {
                                throw new Error("No se pudo abrir el formulario para crear la tarea.");
                            }
                            syncTicketModalFromEdit(form, ticketModal);
                            closeModal(form.closest(".precaptaciones-precap-modal"));
                            openModal(ticketModal);
                            return;
                        }
                        setTimeout(() => {
                            const panel = getPanel(form);
                            closeModal(form.closest(".precaptaciones-precap-modal"));
                            fetchResults(panel, currentPage(panel));
                        }, 700);
                    } catch (error) {
                        if (message) {
                            message.className = "precaptaciones-precap-modal__message is-error";
                            message.textContent = error.message || "No se pudo guardar.";
                        }
                        // El botón vuelve antes del aviso: detrás se veía «Guardando…» como si siguiera en proceso.
                        if (button) {
                            button.disabled = false;
                            button.textContent = originalText;
                        }
                        await showNotice("error", "No se pudo guardar", error.message || "No se pudo guardar.");
                    }
                });
            })();
        </script>
        <?php
    }
}
