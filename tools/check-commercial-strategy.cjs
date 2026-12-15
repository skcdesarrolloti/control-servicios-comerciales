/* Plan estratégico (botón del encabezado) en el navegador. Run against the local-only fixture: php -S 127.0.0.1:8772 -t . */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require(process.env.SCM_PLAYWRIGHT_MODULE || 'playwright');

const BASE = 'http://127.0.0.1:8772/tests/Fixtures/commercial-strategy.php';

/** "Ver" en la fila que contiene el texto: baja al nivel hijo y espera a que la ruta lo muestre. */
async function drill(page, rowText) {
  await page.locator('[data-plan-list] tr', { hasText: rowText }).locator('.cps-link[data-plan-action="children"]').click();
  await page.waitForFunction(text => {
    const current = document.querySelector('[data-plan-context] .cps-crumb.is-current');
    return current && current.textContent === text && !document.querySelector('[data-plan-list]').hasAttribute('aria-busy');
  }, rowText);
}

async function openTab(page, tab, rows) {
  await page.locator(`[data-plan-tab="${tab}"]`).click();
  await page.waitForFunction(([name, count]) => document.querySelector(`[data-plan-tab="${name}"]`).getAttribute('aria-pressed') === 'true'
    && document.querySelector('[data-plan-context]').hidden && !document.querySelector('[data-plan-list]').hasAttribute('aria-busy')
    && document.querySelectorAll('[data-plan-list] tbody tr').length === count, [tab, rows]);
}

(async () => {
  fs.rmSync('output/commercial-strategy.sqlite', { force: true });
  const browser = await browserLaunch();
  try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(BASE);
    const root = page.locator('[data-commercial-strategy]');
    await root.waitFor();
    // El plan va en el encabezado, no en el menú Herramientas, y se marca activo él.
    const menu = page.locator('[data-commercial-dropdown-menu="herramientas"]');
    assert.equal(await menu.locator('a[href*="tab=plan_estrategico"]').count(), 0);
    const headerLink = page.locator('header a[data-commercial-tab="plan_estrategico"]');
    assert.match(await headerLink.getAttribute('href'), /[?&]tab=plan_estrategico$/);
    assert.match(await headerLink.getAttribute('class'), /(^|\s)active(\s|$)/);
    assert.equal(await page.locator('[data-commercial-dropdown-trigger="herramientas"].active').count(), 0);
    // Abre en el año en curso.
    const year = new Date().getFullYear();
    assert.equal(await page.locator('[data-plan-year-title]').innerText(), String(year));
    assert.equal(await page.locator('[data-plan-year="' + year + '"]').getAttribute('aria-pressed'), 'true');

    // Solo dos pestañas; abre en Mis tareas porque el funcionario tiene una pendiente.
    const list = root.locator('[data-plan-list]');
    assert.deepEqual(await root.locator('[data-plan-tab]').evaluateAll(nodes => nodes.map(node => node.getAttribute('data-plan-tab'))), ['mis_tareas', 'gestiones']);
    await page.waitForFunction(() => document.querySelector('[data-plan-list]').textContent.includes('Referidos de propietarios'));
    assert.equal(await root.locator('[data-plan-tab="mis_tareas"]').getAttribute('aria-pressed'), 'true');
    assert.equal(await root.locator('[data-plan-stat="mis_pendientes"]').innerText(), '1');
    assert.equal(await list.locator('tbody tr').count(), 1);

    // Gestiones → objetivos → metas con "Ver"; la ruta muestra cada nivel y Gestiones sigue resaltada.
    await openTab(page, 'gestiones', 2);
    // Las gestiones se crean y eliminan aquí mismo.
    assert.equal(await root.locator('[data-plan-new-label]').innerText(), 'Nueva gestión');
    await root.locator('[data-plan-new]').click();
    await root.locator('#cps-f-nombre').fill('Gestión de Prueba');
    await root.locator('#cps-f-alcance').fill('Solo la prueba');
    await root.locator('[data-plan-form-submit]').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-plan-list] tbody tr').length === 3 && !document.querySelector('[data-plan-list]').hasAttribute('aria-busy'));
    await list.locator('tr', { hasText: 'Gestión de Prueba' }).locator('[data-plan-action="delete"]').click();
    await root.locator('[data-plan-confirm-ok]').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-plan-list] tbody tr').length === 2 && !document.querySelector('[data-plan-list]').hasAttribute('aria-busy'));
    await drill(page, 'Gestión Comercial');
    assert.equal(await list.locator('tbody tr').count(), 1);
    assert.equal(await root.locator('[data-plan-tab="gestiones"]').getAttribute('aria-pressed'), 'true');
    await drill(page, 'Aumentar cierres de arriendo');
    assert.equal(await list.locator('tbody tr').count(), 2);
    assert.deepEqual(await root.locator('[data-plan-context] .cps-crumb').allInnerTexts(), ['Gestiones', 'Gestión Comercial', 'Aumentar cierres de arriendo']);
    assert.match(await root.locator('[data-plan-context]').innerText(), /Metas del objetivo/i);
    assert.equal(await root.locator('[data-plan-filter="objetivo"]').count(), 0);
    assert.match(await list.locator('tr', { hasText: 'Cerrar 30 arriendos' }).innerText(), /Actual 12 \/ Meta 30 %[\s\S]*Cumplimiento\s*40 %/);

    // "+" en una meta crea una tarea con esa meta ya marcada.
    await list.locator('tr', { hasText: 'Cerrar 30 arriendos' }).locator('[data-plan-action="create-child"]').click();
    const form = root.locator('[data-plan-form-dialog]');
    await form.waitFor({ state: 'visible' });
    assert.equal(await form.locator('[data-plan-form-title]').innerText(), 'Crear tarea');
    assert.equal(await form.locator('[data-plan-multi="id_meta"] input:checked').count(), 1);
    await form.locator('[data-plan-form-submit]').click();
    assert.equal(await form.isVisible(), true, 'Sin nombre no se envía.');
    await form.locator('[name="nombre_tarea"]').fill('Llamar a administradores');
    await form.locator('[data-plan-multi="responsable"] [data-plan-multi-search]').fill('segundo');
    assert.equal(await form.locator('[data-plan-multi="responsable"] .cps-check:not([hidden])').count(), 1);
    await form.locator('[data-plan-multi="responsable"] .cps-check:not([hidden]) input').check();
    await form.locator('[name="fecha_inicio"]').fill('2026-05-10');
    await form.locator('[name="fecha_fin"]').fill('2026-05-01');
    await form.locator('[data-plan-form-submit]').click();
    await page.waitForFunction(() => /anterior a la de inicio/.test(document.querySelector('[data-plan-form-error]').textContent));
    await form.locator('[name="fecha_fin"]').fill('2026-05-30');
    await form.locator('[data-plan-form-submit]').click();
    await form.waitFor({ state: 'hidden' });
    await page.waitForFunction(() => document.querySelector('[data-plan-stat="tareas"]').textContent === '3');
    // La lista se vuelve a pedir después de guardar: la meta ya cuenta las dos tareas.
    await page.waitForFunction(() => /Completadas\s*0\/2/.test(Array.from(document.querySelectorAll('[data-plan-list] tr')).find(row => row.textContent.includes('Cerrar 30 arriendos')).innerText));

    // Tareas de la meta; dentro de un nivel, "Nueva tarea" ya la deja en esa meta.
    await drill(page, 'Cerrar 30 arriendos');
    await page.waitForFunction(() => document.querySelectorAll('[data-plan-list] tbody tr').length === 2);
    assert.equal(await root.locator('[data-plan-new-label]').innerText(), 'Nueva tarea');
    await root.locator('[data-plan-new]').click();
    assert.equal(await form.locator('[data-plan-multi="id_meta"] input:checked').count(), 1);
    await form.locator('footer [data-plan-close]').click();

    // Bitácora: el avance con "completada" cambia el estado y descuenta de Mis tareas pendientes.
    await list.locator('tr', { hasText: 'Referidos de propietarios' }).locator('[data-plan-action="log"]').click();
    const log = root.locator('[data-plan-log-dialog]');
    await log.waitFor({ state: 'visible' });
    assert.match(await log.locator('[data-plan-log-list]').innerText(), /14\/01\/2026 08:51\s+Funcionario de prueba\s+Primer contacto/);
    await log.locator('textarea[name="descripcion"]').fill('Se llamaron 20 propietarios');
    await log.locator('input[name="finalizar"]').check({ force: true });
    await log.locator('button[type="submit"]').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-plan-log-list] li').length === 2);
    assert.match(await log.locator('[data-plan-log-list] li').first().innerText(), /Funcionario de prueba\s+Se llamaron 20 propietarios/);
    assert.equal(await log.locator('[data-plan-log-finish]').isVisible(), false);
    await log.locator('header [data-plan-close]').click();
    assert.match(await list.locator('tr', { hasText: 'Referidos de propietarios' }).innerText(), /Completado/);
    assert.equal(await root.locator('[data-plan-stat="mis_pendientes"]').innerText(), '0');

    // Campañas de la tarea; un clic en la ruta vuelve directo a los objetivos de la gestión.
    await drill(page, 'Referidos de propietarios');
    assert.match(await list.innerText(), /Despide el año/);
    assert.equal(await root.locator('[data-plan-context] .cps-crumb').count(), 5);
    await root.locator('[data-plan-crumb="1"]').click();
    await page.waitForFunction(() => document.querySelector('[data-plan-context] .cps-crumb.is-current').textContent === 'Gestión Comercial'
      && document.querySelectorAll('[data-plan-list] tbody tr').length === 1 && document.querySelector('[data-plan-list]').textContent.includes('Aumentar cierres'));

    // Eliminar pide confirmación y no deja borrar un objetivo con metas.
    await list.locator('tr', { hasText: 'Aumentar cierres de arriendo' }).locator('[data-plan-action="delete"]').click();
    const confirm = root.locator('[data-plan-confirm-dialog]');
    await confirm.waitFor({ state: 'visible' });
    assert.match(await confirm.locator('[data-plan-confirm-text]').innerText(), /¿Eliminar el objetivo «Aumentar cierres de arriendo»\?/);
    await confirm.locator('[data-plan-confirm-ok]').click();
    await page.waitForFunction(() => /tiene 2 metas asociadas/.test(document.querySelector('[data-plan-confirm-error]').textContent));
    await confirm.locator('footer [data-plan-close]').click();

    // "Volver" sube un nivel (a Gestiones); en otra gestión, "Nuevo objetivo" ya trae la gestión.
    await root.locator('[data-plan-back]').click();
    await page.waitForFunction(() => document.querySelector('[data-plan-context]').hidden && document.querySelectorAll('[data-plan-list] tbody tr').length === 2);
    await drill(page, 'Gestión de Mercadeo');
    await root.locator('[data-plan-new]').click();
    assert.equal(await form.locator('[name="perspectiva"]').inputValue(), 'Gestión de Mercadeo');
    await form.locator('footer [data-plan-close]').click();
    await list.locator('tr', { hasText: 'Posicionar la marca' }).locator('[data-plan-action="delete"]').click();
    await confirm.locator('[data-plan-confirm-ok]').click();
    await confirm.waitFor({ state: 'hidden' });
    await page.waitForFunction(() => document.querySelector('[data-plan-list]').textContent.includes('No hay objetivos en'));
    assert.equal(await root.locator('[data-plan-stat="objetivos"]').innerText(), '1');

    // Mis tareas: filtro de gestión (sube por meta → objetivo → gestión).
    await openTab(page, 'mis_tareas', 1);
    await root.locator('[data-plan-filter="gestion"]').selectOption('Gestión de Mercadeo');
    await page.waitForFunction(() => document.querySelector('[data-plan-list]').textContent.includes('No tienes tareas'));
    await root.locator('[data-plan-filter="gestion"]').selectOption('Gestión Comercial');
    await page.waitForFunction(() => document.querySelectorAll('[data-plan-list] tbody tr').length === 1);

    // Glosario con las definiciones de los catálogos.
    await root.locator('[data-plan-glossary]').click();
    const glossary = root.locator('[data-plan-glossary-dialog]');
    await glossary.waitFor({ state: 'visible' });
    assert.match(await glossary.innerText(), /Gestión Comercial\s+Ventas y arriendos/);
    await glossary.locator('[data-plan-close]').click();

    // Configuración › Plan estratégico: renombrar un tipo de medio lo cambia en las campañas que lo usan.
    await page.locator('#commercial-config-trigger').click();
    await page.locator('[data-commercial-config-action="herramientas"]').click();
    await page.locator('[data-config-tab="plan"]').click();
    const popup = page.locator('.swal2-popup');
    await popup.locator('[data-plan-catalog="tipos_medio"]').waitFor();
    await popup.locator('[data-plan-catalog="tipos_medio"] summary').click();
    const mediaRows = popup.locator('[data-plan-catalog="tipos_medio"] tbody [data-plan-row]');
    assert.equal(await mediaRows.count(), 2);
    assert.equal(await popup.locator('[data-plan-catalog="tipos_medio"] tbody tr', { hasText: 'En uso: 1' }).count(), 2);
    assert.equal(await mediaRows.locator('[data-plan-remove]').count(), 0, 'Lo que está en uso no se puede quitar.');
    await mediaRows.locator('[data-field="nombre"]').nth(1).fill('Google Ads');
    await popup.locator('[data-plan-catalog="tipos_medio"] [data-plan-add-row]').click();
    await mediaRows.last().locator('[data-field="nombre"]').fill('Radio');
    await popup.locator('.swal2-confirm').click();
    await page.waitForFunction(() => !document.querySelector('.swal2-popup [data-plan-catalog]'));
    await openTab(page, 'gestiones', 2);
    await drill(page, 'Gestión Comercial');
    await drill(page, 'Aumentar cierres de arriendo');
    await drill(page, 'Cerrar 30 arriendos');
    await drill(page, 'Referidos de propietarios');
    assert.match(await list.innerText(), /Google Ads/);

    // Quitar un elemento libre exige marcar la confirmación.
    await page.locator('#commercial-config-trigger').click();
    await page.locator('[data-commercial-config-action="herramientas"]').click();
    await page.locator('[data-config-tab="plan"]').click();
    await popup.locator('[data-plan-catalog="tipos_medio"]').waitFor();
    await popup.locator('[data-plan-catalog="tipos_medio"] summary').click();
    await mediaRows.filter({ has: page.locator('input[value="Radio"]') }).locator('[data-plan-remove]').click();
    assert.equal(await popup.locator('[data-plan-confirm]').isVisible(), true);
    await popup.locator('.swal2-confirm').click();
    await page.waitForFunction(() => /Marca la confirmación/.test((document.querySelector('.swal2-validation-message') || {}).textContent || ''));
    await popup.locator('[name="confirm_delete"]').check();
    await popup.locator('.swal2-confirm').click();
    await page.waitForFunction(() => !document.querySelector('.swal2-popup [data-plan-catalog]'));

    // Indicadores: "Metas vencidas" abre esas metas del año, agrupadas por objetivo, con "Volver".
    await root.locator('[data-plan-open="metas_vencidas"]').click();
    await page.waitForFunction(() => document.querySelector('[data-plan-context] .cps-crumb.is-current')?.textContent.startsWith('Metas vencidas')
      && !document.querySelector('[data-plan-list]').hasAttribute('aria-busy'));
    assert.equal(await list.locator('tbody tr').count(), 1);
    assert.match(await list.locator('.cps-group__title').first().innerText(), /Aumentar cierres de arriendo/);

    // Avance de una meta en su popup: con el valor de la meta sugiere marcarla Realizado.
    await list.locator('tr', { hasText: 'Cerrar 30 arriendos' }).locator('[data-plan-action="goal"]').click();
    const goal = root.locator('[data-plan-goal-dialog]');
    await goal.waitFor({ state: 'visible' });
    await goal.locator('[name="valor_actual"]').fill('30');
    await page.waitForFunction(() => /marcarla como Realizado/.test(document.querySelector('[data-plan-goal-preview]').textContent));
    await goal.locator('[name="estado"]').selectOption('Realizado');
    await goal.locator('[data-plan-goal-submit]').click();
    await goal.waitFor({ state: 'hidden' });
    await page.waitForFunction(() => document.querySelector('[data-plan-stat="metas_vencidas"]').textContent === '0' && /Sin registros/.test(document.querySelector('[data-plan-list]').textContent));
    await root.locator('[data-plan-back]').click();

    // Estado rápido de una tarea desde su fila.
    await openTab(page, 'gestiones', 2);
    await root.locator('[data-plan-open="tareas"]').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-plan-list] [data-plan-state="tareas"]').length >= 2 && !document.querySelector('[data-plan-list]').hasAttribute('aria-busy'));
    const before = Number(await root.locator('[data-plan-stat="tareas"]').innerText());
    await list.locator('tr', { hasText: 'Visitar copropiedades' }).locator('[data-plan-state]').selectOption('Completado');
    await page.waitForFunction(() => /Actualizado: Visitar copropiedades/.test(document.querySelector('[data-plan-status]').textContent));
    assert.match(await root.locator('[data-plan-hint="tareas"]').innerText(), /^2 completadas/);
    assert.equal(Number(await root.locator('[data-plan-stat="tareas"]').innerText()), before);

    // Copiar un objetivo con sus metas al año siguiente; el selector de año lo muestra allá.
    await root.locator('[data-plan-open="objetivos"]').click();
    await page.waitForFunction(() => document.querySelector('[data-plan-context] .cps-crumb.is-current')?.textContent.startsWith('Objetivos'));
    await list.locator('tr', { hasText: 'Aumentar cierres de arriendo' }).locator('[data-plan-action="copy"]').click();
    const copy = root.locator('[data-plan-copy-dialog]');
    await copy.waitFor({ state: 'visible' });
    assert.equal(await copy.locator('[data-plan-copy-year]').inputValue(), String(year + 1));
    await copy.locator('[data-plan-copy-submit]').click();
    await copy.waitFor({ state: 'hidden' });
    await page.waitForFunction(next => /1 objetivo/.test(document.querySelector('[data-plan-year="' + next + '"]').textContent), year + 1);
    await root.locator('[data-plan-year="' + (year + 1) + '"]').click();
    await page.waitForFunction(next => document.querySelector('[data-plan-year-title]').textContent === String(next)
      && document.querySelector('[data-plan-stat="objetivos"]').textContent === '1' && document.querySelector('[data-plan-stat="metas"]').textContent === '2'
      && document.querySelector('[data-plan-stat="tareas"]').textContent === '0', year + 1);
    await drill(page, 'Gestión Comercial');
    await drill(page, 'Aumentar cierres de arriendo');
    assert.match(await list.locator('tr', { hasText: 'Cerrar 30 arriendos' }).innerText(), /Sin realizar[\s\S]*Actual 0 \/ Meta 30/);
    // Un objetivo nuevo pide el año (el que se está viendo) y la parte del año según el periodo.
    await root.locator('[data-plan-back]').click();
    await root.locator('[data-plan-new]').click();
    assert.equal(await form.locator('[name="anio"]').inputValue(), String(year + 1));
    await form.locator('[name="periodo_tipo"]').selectOption('Trimestral');
    assert.equal(await form.locator('[name="periodo_parte"] option').count(), 5);
    await form.locator('footer [data-plan-close]').click();
    await root.locator('[data-plan-year-step="-1"]').click();
    await page.waitForFunction(current => document.querySelector('[data-plan-year-title]').textContent === String(current), year);

    // Meta vinculada al presupuesto de Reportes (el de prueba): la meta y lo ejecutado salen de ahí y ya no se escriben.
    await openTab(page, 'gestiones', 2);
    await drill(page, 'Gestión Comercial');
    await drill(page, 'Aumentar cierres de arriendo');
    await list.locator('tr', { hasText: 'Estudios presentados' }).locator('[data-plan-action="edit"]').click();
    await form.locator('#cps-f-presupuesto:not([disabled])').waitFor();
    assert.deepEqual(await form.locator('#cps-f-presupuesto option').evaluateAll(nodes => nodes.map(node => node.value)), ['', 'Avisos nuevos|cantidad', 'Captaciones|valor', 'Precaptaciones|cantidad']);
    await form.locator('#cps-f-presupuesto').selectOption('Captaciones|valor');
    assert.equal(await form.locator('#cps-f-valor_meta').evaluate(node => node.readOnly), true, 'Con actividad, la meta la trae Reportes.');
    await form.locator('[data-plan-form-submit]').click();
    await form.waitFor({ state: 'hidden' });
    await page.waitForFunction(() => /Guardado con las cifras del presupuesto/.test(document.querySelector('[data-plan-status]').textContent));
    const linked = list.locator('tr', { hasText: 'Estudios presentados' });
    await page.waitForFunction(() => /Meta \$\s?12\.000\.000/.test(Array.from(document.querySelectorAll('[data-plan-list] tr')).find(row => row.textContent.includes('Estudios presentados')).innerText));
    assert.match(await linked.locator('.cps-budget__tag').innerText(), /Presupuesto: Captaciones \(valor\) · \d{4}/);
    assert.equal(await linked.locator('[data-plan-action="goal"]').count(), 0, 'El avance de una meta vinculada no se escribe a mano.');
    // Su estado lo calcula el sistema (90 %: En Proceso) y no se cambia en la fila.
    assert.equal(await linked.locator('[data-plan-state]').count(), 0);
    assert.equal(await linked.locator('.cps-auto .cps-badge').innerText(), 'En Proceso');
    assert.match(await linked.locator('a[target="_blank"]').getAttribute('href'), /informe-anual\?anio=\d{4}&actividad=Captaciones$/);
    assert.equal(await linked.locator('a[data-commercial-tab="reportes_comerciales"]').count(), 1);
    assert.equal(await root.locator('[data-plan-budget-sync]').isVisible(), true);
    await root.locator('[data-plan-budget-sync]').click();
    await page.waitForFunction(() => /Cifras de Reportes al día: 1 meta vinculada/.test(document.querySelector('[data-plan-status]').textContent));
    // Presupuesto personal de los responsables de una tarea de esa meta.
    await drill(page, 'Estudios presentados');
    await list.locator('tr', { hasText: 'Referidos de propietarios' }).locator('[data-plan-action="budget"]').click();
    const people = root.locator('[data-plan-people-dialog]');
    await people.waitFor({ state: 'visible' });
    await page.waitForFunction(() => document.querySelector('[data-plan-people-body] table'));
    assert.match(await people.locator('tbody tr').first().innerText(), /Funcionario de prueba\s+\$\s?12\.000\.000/);
    await people.locator('header [data-plan-close]').click();
    await root.locator('[data-plan-back]').click();

    assert.equal(errors.length, 0, errors.join('\n'));

    // Cargo sin plan_estrategico_editar: solo ve, y registra avances únicamente en sus tareas.
    const reader = await context.newPage();
    reader.on('pageerror', error => errors.push(error.message));
    await reader.goto(BASE + '?cargo=9&nombre=Segundo+consultor');
    const readerRoot = reader.locator('[data-commercial-strategy]');
    await reader.waitForFunction(() => document.querySelector('[data-plan-list]').textContent.includes('Visitar copropiedades'));
    assert.equal(await readerRoot.locator('[data-plan-new]').count(), 0);
    assert.equal(await readerRoot.locator('[data-plan-action="edit"], [data-plan-action="delete"], [data-plan-action="create-child"], [data-plan-action="goal"], [data-plan-action="copy"]').count(), 0);
    await readerRoot.locator('[data-plan-list] tr', { hasText: 'Visitar copropiedades' }).locator('[data-plan-action="log"]').click();
    assert.equal(await readerRoot.locator('[data-plan-log-form]').isVisible(), true);
    await readerRoot.locator('[data-plan-log-dialog] header [data-plan-close]').click();
    await openTab(reader, 'gestiones', 2);
    await drill(reader, 'Gestión Comercial');
    await drill(reader, 'Aumentar cierres de arriendo');
    await drill(reader, 'Cerrar 30 arriendos');
    await readerRoot.locator('[data-plan-list] tr', { hasText: 'Referidos de propietarios' }).locator('[data-plan-action="log"]').click();
    assert.equal(await readerRoot.locator('[data-plan-log-form]').isVisible(), false);
    await readerRoot.locator('[data-plan-log-dialog] header [data-plan-close]').click();

    // Móvil: sin desplazamiento horizontal de la página, también con la ruta abierta.
    await reader.setViewportSize({ width: 390, height: 844 });
    let overflow = await reader.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    assert.ok(overflow <= 0, 'La página se desborda ' + overflow + ' px en móvil con la ruta abierta.');
    await reader.reload();
    await reader.waitForFunction(() => document.querySelector('[data-plan-list] tbody'));
    overflow = await reader.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    assert.ok(overflow <= 0, 'La página se desborda ' + overflow + ' px en móvil.');
    assert.equal(errors.length, 0, errors.join('\n'));
    console.log('commercial strategy: ok');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });

function browserLaunch() {
  return chromium.launch({ headless: true, channel: process.env.SCM_BROWSER_CHANNEL || (process.platform === 'win32' ? 'msedge' : undefined) });
}
