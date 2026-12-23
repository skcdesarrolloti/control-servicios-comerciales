// Captaciones por revisar con base SQLite aislada (tests/Fixtures/commercial-calls.php?tab=captaciones_revisar). Servir el
// repositorio en 127.0.0.1:8774 y ejecutar: node tools/check-commercial-captation.cjs RUTA_A_NODE_MODULES
const path = require('node:path');
const fs = require('node:fs');
const assert = require('node:assert/strict');
const { chromium } = require(process.argv[2] ? path.join(process.argv[2], 'playwright') : 'playwright');
const endpoint = 'http://127.0.0.1:8774/tests/Fixtures/commercial-calls.php';

(async () => {
  const browser = await chromium.launch({ headless: true, channel: process.env.SCM_BROWSER_CHANNEL || 'msedge' });
  try {
    fs.mkdirSync('output', { recursive: true });
    const context = await browser.newContext({ viewport: { width: 1440, height: 950 } });
    const page = await context.newPage();
    page.setDefaultTimeout(8000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const open = () => page.goto(endpoint + '?tab=captaciones_revisar');
    await open();
    await page.locator('[data-commercial-captation-review]').waitFor();
    assert.equal(await page.locator('[data-commercial-captation-review] h1').innerText(), 'Captaciones por revisar');
    assert.equal(await page.locator('[data-captation-row]').count(), 3);
    assert.equal(await page.locator('[data-commercial-dropdown-menu="comerciales"] [data-commercial-tab="captaciones_revisar"]').count(), 2, 'Menú: equipo y Mis captaciones');
    await page.screenshot({ path: 'output/captation.png' });

    // Ligar: propone el inmueble del mensaje y solo muestra su campo; un código que no existe se rechaza sin cerrar.
    const dialog = page.locator('[data-captation-dialog]');
    await page.locator('[data-captation-row="911"] [data-captation-action="ligar"]').click();
    assert.equal(await dialog.locator('[name="codigo"]').inputValue(), '95001');
    assert.ok(await dialog.locator('[name="tarea_relacionada"]').isHidden() && await dialog.locator('[name="nota"]').isHidden());
    await page.screenshot({ path: 'output/captation-link.png' });
    await dialog.locator('[name="codigo"]').fill('77777');
    await dialog.locator('[type="submit"]').click();
    await page.waitForFunction(() => document.querySelector('[data-captation-error]').textContent.includes('No existe un inmueble'));
    await dialog.locator('[name="codigo"]').fill('95001');
    let done = page.waitForResponse(response => (response.request().postData() || '').includes('commercial_captation_link'));
    await dialog.locator('[type="submit"]').click();
    assert.equal((await done).status(), 200);
    await open();
    assert.equal(await page.locator('[data-captation-row="911"]').count(), 0, 'Corregida, sale de la lista');

    await page.locator('[data-captation-row="912"] [data-captation-action="original"]').click();
    await dialog.locator('[name="tarea_relacionada"]').fill('911');
    done = page.waitForResponse(response => (response.request().postData() || '').includes('commercial_captation_original'));
    await dialog.locator('[type="submit"]').click();
    assert.equal((await done).status(), 200);
    await open();
    await page.locator('[data-captation-row="913"] [data-captation-action="descartar"]').click();
    await dialog.locator('[name="nota"]').fill('Ya se habló con el propietario');
    done = page.waitForResponse(response => (response.request().postData() || '').includes('commercial_captation_dismiss'));
    await dialog.locator('[type="submit"]').click();
    assert.equal((await done).status(), 200);
    await open();
    assert.equal(await page.locator('[data-captation-row]').count(), 0);
    assert.ok(await page.getByText('No hay captaciones por revisar aquí.').isVisible());

    // Ventana de la tarea: al cerrar solo se pide lo del resultado elegido, y el traslado se acepta o se devuelve.
    await page.route(endpoint, async route => {
      const body = route.request().postData() || '';
      if (!body.includes('commercial_ticket_detail')) return route.continue();
      const html = await (await page.request.get(endpoint + '?ventana_tarea=911&captacion=1')).text();
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: { html } }) });
    });
    await page.evaluate(() => { const button = document.createElement('button'); button.setAttribute('data-commercial-open-case', '911'); button.id = 'abrir'; document.querySelector('[data-commercial-captation-review]').append(button); button.click(); });
    const handoff = page.locator('[data-captation-handoff]');
    await handoff.waitFor();
    assert.ok((await handoff.innerText()).includes('Consultor Dos, que sigue respondiendo por ella'));
    await handoff.locator('[data-captation-handoff-answer="devolver"]').click();
    assert.ok((await handoff.innerText()).includes('Escribe por qué la devuelves.'));
    await page.screenshot({ path: 'output/captation-task.png' });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({ path: 'output/captation-task-mobile.png' });
    await page.setViewportSize({ width: 1440, height: 950 });

    // Cerrar (tarea abierta).
    await page.goto(endpoint + '?tab=captaciones_revisar&abierta=1');
    await page.evaluate(() => { const button = document.createElement('button'); button.setAttribute('data-commercial-open-case', '911'); document.querySelector('[data-commercial-captation-review]').append(button); button.click(); });
    const opener = page.locator('[data-commercial-open-workflow="close"]');
    await opener.waitFor();
    await opener.first().click();
    const form = page.locator('[data-commercial-workflow-form="close"]');
    const code = form.locator('[name="codigo_inmueble"]'), other = form.locator('[name="tarea_relacionada"]');
    assert.ok(await code.isHidden() && await other.isHidden(), 'Finalizado no pide nada más');
    await form.locator('[name="estado"]').selectOption('Captado');
    assert.ok(await code.isVisible() && await other.isHidden() && await code.evaluate(input => input.required && !input.disabled));
    await page.screenshot({ path: 'output/captation-close.png' });
    await form.locator('[name="estado"]').selectOption('Duplicado');
    assert.ok(await code.isHidden() && await other.isVisible() && await code.evaluate(input => input.disabled));
    await form.locator('[name="estado"]').selectOption('Desistido');
    assert.ok(await code.isHidden() && await other.isHidden());

    await page.unroute(endpoint);
    await page.setViewportSize({ width: 390, height: 844 });
    await open();
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1), 'Sin desborde en móvil');
    assert.deepEqual(errors, []);
    console.log('OK: Captaciones por revisar.');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
