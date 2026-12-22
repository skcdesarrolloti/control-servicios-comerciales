// Alertas de seguimiento con base SQLite aislada (tests/Fixtures/commercial-calls.php?tab=seguimiento). Servir el repositorio
// en 127.0.0.1:8774 y ejecutar: node tools/check-commercial-follow-up.cjs RUTA_A_NODE_MODULES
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
    await page.goto(endpoint + '?tab=seguimiento');
    await page.locator('[data-commercial-follow-up]').waitFor();
    assert.equal(await page.locator('[data-commercial-follow-up] h1').innerText(), 'Alertas de seguimiento');
    assert.equal(await page.locator('[data-follow-up-row]').count(), 3);
    assert.ok((await page.locator('[data-follow-up-row]').first().innerText()).includes('En supervisión'), 'Primero lo más grave');
    assert.equal(await page.locator('[data-commercial-dropdown-menu="comerciales"] [data-commercial-tab="seguimiento"]').count(), 2, 'Menú: equipo y Mis alertas');
    await page.screenshot({ path: 'output/follow-up.png' });

    // Registrar gestión en la ventana de la tarea: pide lo que falta, cambia los campos y queda como nota interna.
    let saved = '';
    await page.route(endpoint, async route => {
      const body = route.request().postData() || '';
      if (body.includes('commercial_ticket_detail')) {
        const html = await (await page.request.get(endpoint + '?ventana_tarea=902')).text();
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: { html } }) });
      }
      const response = await route.fetch();
      if (body.includes('commercial_ticket_contact')) saved = await response.text();
      return route.fulfill({ response });
    });
    await page.locator('[data-commercial-open-case="902"]').click();
    await page.locator('[data-commercial-open-workflow="contact"]').click();
    const form = page.locator('[data-commercial-workflow-form="contact"]');
    await form.locator('[name="canal"]').waitFor();
    await form.locator('[name="tipo"]').selectOption('sin_oferta');
    assert.ok(await form.locator('[name="canal"]').isHidden() && await form.locator('[name="informado"]').isVisible(), 'Sin oferta pide la constancia');
    await form.locator('[name="tipo"]').selectOption('contacto');
    await form.locator('[name="canal"]').selectOption('Llamada');
    await form.locator('[name="resultado"]').selectOption('El cliente respondió');
    await page.screenshot({ path: 'output/follow-up-contact.png' });
    await form.locator('[type="submit"]').click();
    assert.equal(saved, '', 'Si el cliente respondió, hay que escribir qué dijo');
    await form.locator('[name="detalle"]').fill('Quiere verlo el jueves');
    await form.locator('[type="submit"]').click();
    for (let i = 0; i < 60 && saved === ''; i++) await page.waitForTimeout(100);
    assert.ok(saved.includes('Gestión registrada') || saved.includes('Gesti\\u00f3n registrada'), saved);

    // Sugerir barrios: propone los cercanos con inmuebles, exige la respuesta y el medio, y solo lo aceptado entra a la tarea.
    await page.keyboard.press('Escape');
    await page.goto(endpoint + '?tab=seguimiento');
    await page.locator('[data-commercial-open-case="902"]').click();
    await page.locator('[data-commercial-neighborhoods]').click();
    await page.locator('[data-neighborhood-row]').first().waitFor();
    assert.equal(await page.locator('[data-neighborhood-row]').count(), 2);
    assert.ok((await page.locator('[data-neighborhood-row]').first().innerText()).includes('El Poblado'), 'Primero el más cercano');
    await page.locator('.swal2-confirm').click();
    assert.ok((await page.locator('.swal2-validation-message').innerText()).includes('al menos un barrio'));
    await page.locator('[data-neighborhood-row]').nth(0).getByText('Lo acepta').click();
    await page.locator('[data-neighborhood-row]').nth(1).getByText('No le sirve').click();
    await page.locator('.swal2-confirm').click();
    assert.ok((await page.locator('.swal2-validation-message').innerText()).includes('por dónde'));
    await page.locator('[data-neighborhood-channel]').selectOption('WhatsApp');
    await page.screenshot({ path: 'output/neighborhoods.png' });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({ path: 'output/neighborhoods-mobile.png' });
    assert.ok(await page.locator('.swal2-popup').evaluate(node => node.scrollWidth <= node.clientWidth + 1), 'Sin desborde en móvil');
    await page.setViewportSize({ width: 1440, height: 950 });
    await page.locator('.swal2-confirm').click();
    await page.waitForFunction(() => (document.querySelector('[data-purpose="requested-neighborhoods"]') || {}).textContent?.includes('Belén, El Poblado'));
    // Ficha del cliente: propone lo de la tarea, escribir un dato lo marca y queda guardado con su historial.
    await page.locator('[data-commercial-requirements]').click();
    const card = page.locator('[data-client-requirements]');
    await card.waitFor();
    const field = name => card.locator('[data-req-row="' + name + '"]');
    assert.equal(await field('habitaciones').locator('[data-req-state]').inputValue(), 'por_confirmar');
    assert.equal(await field('barrios').locator('[data-req-state]').inputValue(), 'deseable', 'Los barrios de la tarea salen propuestos');
    await field('habitaciones').locator('[data-req-value]').fill('2');
    assert.equal(await field('habitaciones').locator('[data-req-state]').inputValue(), 'deseable', 'Escribir el dato lo marca');
    await field('habitaciones').locator('[data-req-state]').selectOption('obligatorio');
    await field('banos').locator('[data-req-state]').selectOption('sin_preferencia');
    assert.ok(await field('banos').locator('[data-req-value]').isDisabled(), 'Si le da igual no hay dato que escribir');
    await field('caracteristicas').locator('.scm-ms-input').fill('ascen');
    await field('caracteristicas').locator('.scm-ms-option').first().click();
    assert.equal(await field('caracteristicas').locator('[data-req-state]').inputValue(), 'deseable');
    await field('presupuesto').locator('[data-req-part="max"]').fill('2500000');
    assert.equal(await field('presupuesto').locator('[data-req-part="max"]').inputValue(), '2.500.000');
    await field('presupuesto').locator('[data-req-part="min"]').fill('3000000');
    await field('presupuesto').locator('[data-req-part="administracion"]').selectOption('Si');
    await page.locator('.swal2-confirm').click();
    await page.waitForFunction(() => (document.querySelector('.swal2-validation-message') || {}).textContent?.includes('no puede ser mayor'));
    await field('presupuesto').locator('[data-req-part="min"]').fill('1800000');
    await page.screenshot({ path: 'output/requirements.png' });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({ path: 'output/requirements-mobile.png' });
    assert.ok(await page.locator('.swal2-popup').evaluate(node => node.scrollWidth <= node.clientWidth + 1), 'La ficha no se desborda en móvil');
    await page.setViewportSize({ width: 1440, height: 950 });
    await page.locator('.swal2-confirm').click();
    await page.waitForFunction(() => (document.querySelector('[data-purpose="client-budget"]') || {}).textContent?.includes('2.500.000'));
    await page.locator('[data-commercial-requirements]').click();
    await card.waitFor();
    assert.equal(await field('habitaciones').locator('[data-req-value]').inputValue(), '2');
    assert.ok((await card.locator('details').innerText()).includes('Historial de cambios'));
    await page.locator('.swal2-cancel').click();
    // Origen y canal: parte del medio, pide soporte y motivo, y deja la corrección en el historial.
    await page.locator('[data-commercial-task-origin]').click();
    const origin = page.locator('[data-task-origin]');
    await origin.waitFor();
    await origin.locator('[data-origin="origen"]').selectOption('instagram');
    await origin.locator('[data-origin="canal"]').selectOption('whatsapp');
    await page.locator('.swal2-confirm').click();
    await page.waitForFunction(() => (document.querySelector('.swal2-validation-message') || {}).textContent?.includes('cómo lo sabemos'));
    await origin.locator('[data-origin="soporte"]').selectOption('cliente');
    await origin.locator('[data-origin="motivo"]').fill('Vio la historia en Instagram');
    await page.screenshot({ path: 'output/task-origin.png' });
    await page.setViewportSize({ width: 390, height: 844 });
    assert.ok(await page.locator('.swal2-popup').evaluate(node => node.scrollWidth <= node.clientWidth + 1), 'El origen no se desborda en móvil');
    await page.setViewportSize({ width: 1440, height: 950 });
    await page.locator('.swal2-confirm').click();
    await page.locator('.swal2-toast').waitFor();
    await page.locator('[data-commercial-task-origin]').click();
    await origin.waitFor();
    assert.equal(await origin.locator('[data-origin="origen"]').inputValue(), 'instagram');
    assert.ok((await origin.locator('details').textContent()).includes('Vio la historia en Instagram'));
    await page.locator('.swal2-cancel').click();
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await page.goto(endpoint + '?tab=seguimiento');

    // Ofertas de compra (tarea de venta): la oferta, la respuesta del propietario y su historial.
    await page.route(endpoint, async route => {
      const body = route.request().postData() || '';
      if (!body.includes('commercial_ticket_detail')) return route.continue();
      const html = await (await page.request.get(endpoint + '?ventana_tarea=904')).text();
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: { html } }) });
    });
    await page.locator('[data-commercial-open-case="902"]').click();
    await page.locator('[data-commercial-purchase-offers]').click();
    const offers = page.locator('[data-purchase-offers]');
    await offers.waitFor();
    assert.equal(await offers.locator('[data-offer="paso"] option').count(), 1, 'Sin ofertas solo se puede registrar una nueva');
    await page.locator('.swal2-confirm').click();
    await page.waitForFunction(() => (document.querySelector('.swal2-validation-message') || {}).textContent?.includes('valor completo'));
    await offers.locator('[data-offer="valor"]').fill('320000000');
    assert.equal(await offers.locator('[data-offer="valor"]').inputValue(), '320.000.000');
    await offers.locator('[data-offer="forma_pago"]').selectOption('Crédito hipotecario');
    await page.locator('.swal2-confirm').click();
    await page.locator('.swal2-toast').waitFor();
    await page.locator('[data-commercial-purchase-offers]').click();
    await offers.locator('[data-offer-item]').waitFor();
    await offers.locator('[data-offer="paso"]').selectOption('contraoferta');
    assert.ok(await offers.locator('[data-offer="codigo"]').isHidden() && await offers.locator('[data-offer="oferta"]').isVisible(), 'Una respuesta va sobre una oferta');
    await offers.locator('[data-offer="valor"]').fill('335000000');
    await offers.locator('[data-offer="detalle"]').fill('Acepta si firma este mes');
    await page.screenshot({ path: 'output/purchase-offers.png' });
    await page.setViewportSize({ width: 390, height: 844 });
    assert.ok(await page.locator('.swal2-popup').evaluate(node => node.scrollWidth <= node.clientWidth + 1), 'Las ofertas no se desbordan en móvil');
    await page.setViewportSize({ width: 1440, height: 950 });
    await page.locator('.swal2-confirm').click();
    await page.locator('.swal2-toast').waitFor();
    await page.locator('[data-commercial-purchase-offers]').click();
    await page.waitForFunction(() => (document.querySelector('[data-offer-item]') || {}).textContent?.includes('335.000.000'));
    await page.locator('.swal2-cancel').click();
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await page.goto(endpoint + '?tab=seguimiento');

    // Cerrar una tarea de arriendo: según qué pasó se pide solo lo que aplica (el envío se simula).
    let closed = '';
    await page.route(endpoint, async route => {
      const body = route.request().postData() || '';
      if (body.includes('commercial_ticket_detail')) {
        const html = await (await page.request.get(endpoint + '?ventana_tarea=903')).text();
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: { html } }) });
      }
      if (body.includes('commercial_ticket_close')) {
        closed = body;
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: { message: 'Tarea cerrada como Desistido.' } }) });
      }
      return route.continue();
    });
    await page.locator('[data-commercial-open-case="903"]').click();
    await page.locator('[data-commercial-open-workflow="close"]').first().click();
    const close = page.locator('[data-closure-form]');
    await close.locator('[name="resultado"]').waitFor();
    assert.ok(await close.locator('[name="motivo_cierre"]').isHidden() && await close.locator('[name="tarea_relacionada"]').isHidden(), 'Antes de responder no se pide nada más');
    await close.locator('[name="resultado"]').selectOption('A01');
    assert.ok(await close.locator('[name="tarea_relacionada"]').isVisible() && await close.locator('[name="soporte"]').isHidden(), 'Repetida solo pide la otra tarea');
    await close.locator('[name="resultado"]').selectOption('R03');
    for (const name of ['motivo_cierre', 'motivo_fuente', 'canal_confirmacion', 'soporte', 'barrio_final']) assert.ok(await close.locator('[name="' + name + '"]').isVisible(), name);
    assert.ok(await close.locator('.scm-ms').isVisible(), 'Pregunta con qué inmobiliaria');
    await close.locator('[name="motivo_cierre"]').selectOption('Otro');
    assert.ok(await close.locator('[name="motivo_otro"]').isVisible(), 'Otro pide escribirlo');
    await close.locator('[name="motivo_cierre"]').selectOption('Motivo desconocido');
    assert.ok(await close.locator('[name="motivo_detalle"]').isVisible() && await close.locator('[name="motivo_fuente"]').isHidden(), 'Desconocido pide qué se intentó, no quién lo dijo');
    await page.screenshot({ path: 'output/closure-unknown.png' });
    await close.locator('[name="motivo_cierre"]').selectOption('Recibió una mejor oferta económica');
    assert.ok(await close.locator('[name="motivo_detalle"]').isHidden() && await close.locator('[name="motivo_fuente"]').isVisible());
    assert.ok(await close.locator('[name="motivo_otro"]').isHidden());
    await close.locator('[name="motivo_fuente"]').selectOption('cliente');
    await close.locator('[name="canal_confirmacion"]').selectOption('WhatsApp');
    await close.locator('[name="canon_final"]').pressSequentially('2100000');
    assert.equal(await close.locator('[name="canon_final"]').inputValue(), '2.100.000');
    await close.locator('[name="observacion"]').fill('Gracias por contactarnos.');
    await page.screenshot({ path: 'output/closure.png' });
    await close.locator('[type="submit"]').click();
    assert.equal(closed, '', 'Falta el soporte');
    await close.locator('[name="soporte"]').selectOption('ninguno');
    await close.locator('[type="submit"]').click();
    for (let i = 0; i < 60 && closed === ''; i++) await page.waitForTimeout(100);
    assert.ok(closed.includes('R03') && closed.includes('name="soporte"') && !closed.includes('name="tarea_relacionada"') && !closed.includes('name="por_confirmar"'), 'Lo que no aplica no se envía');
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await page.goto(endpoint + '?tab=seguimiento');

    // ¿Qué hago?: la ayuda de la IA (simulada) sale en su ventana, con el mensaje para copiar.
    await page.route(endpoint, route => (route.request().postData() || '').includes('commercial_follow_up_help')
      ? route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: { ayuda: { resumen: 'Recibió <b>tres opciones</b> y le gustó una.', obstaculo: 'No sabe si el canon incluye la administración.', accion: 'Acláreselo y propóngale una visita.', mensaje: 'Buenos días. ¿Le gustaría visitar el apartamento?', confianza: 'media' } } }) })
      : route.continue());
    await page.locator('[data-follow-up-help]').first().click();
    await page.locator('[data-follow-up-ai]').waitFor();
    assert.ok((await page.locator('[data-follow-up-ai]').innerText()).includes('<b>tres opciones</b>'), 'Lo que escribe la IA sale como texto, no como código');
    assert.ok((await page.locator('[data-follow-up-message]').inputValue()).startsWith('Buenos días'));
    await page.waitForTimeout(400);
    await page.screenshot({ path: 'output/follow-up-ai.png' });
    await page.locator('.swal2-cancel').click();
    await page.locator('.swal2-container').waitFor({ state: 'detached' });
    await page.unrouteAll({ behavior: 'ignoreErrors' });

    await page.locator('[data-follow-up-decide]').first().click();
    await page.locator('.swal2-popup').waitFor();
    await page.locator('.swal2-confirm').click();
    await page.locator('.swal2-validation-message').waitFor();
    assert.ok((await page.locator('.swal2-validation-message').innerText()).includes('Escribe qué acordaron'));
    await page.screenshot({ path: 'output/follow-up-review.png' });
    await page.locator('[name="follow-up-decision"][value="falsa_alarma"]').check();
    await page.locator('#follow-up-note').fill('La atendió en la oficina');
    await page.locator('.swal2-confirm').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-follow-up-row]').length === 2 && !document.querySelector('.swal2-popup'));

    // Encuesta al cliente en el celular y su revisión en el panel (mismo navegador: comparte la base de prueba).
    const client = await context.newPage();
    await client.setViewportSize({ width: 390, height: 844 });
    await client.goto(endpoint + '?e=prueba');
    await client.locator('fieldset').first().waitFor();
    assert.ok(await client.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'La encuesta cabe en el celular');
    await client.screenshot({ path: 'output/survey.png', fullPage: true });
    for (const [name, value] of Object.entries({ nota: '2', resultado: 'busca', motivo: 'servicio', respuesta: 'no', opciones: 'si', seguimiento: 'no', influencia: 'negativa' })) await client.locator('[name="' + name + '"][value="' + value + '"]').check();
    await client.locator('[name="comentario"]').fill('Escribí dos veces y nadie contestó.');
    await client.locator('button[type="submit"]').click();
    await client.getByText('¡Recibido!').waitFor();
    await client.close();
    await page.goto(endpoint + '?tab=calidad');
    await page.locator('[data-quality-row]').first().waitFor();
    assert.ok((await page.locator('[data-quality-row]').first().innerText()).includes('No coincide con lo registrado'));
    await page.screenshot({ path: 'output/quality.png' });
    await page.locator('[data-quality-review]').first().click();
    await page.locator('[name="quality-finding"][value="corroborada"]').check();
    await page.locator('#quality-note').fill('No hay contacto en la tarea');
    await page.locator('.swal2-confirm').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-quality-row]').length === 0 && !document.querySelector('.swal2-popup'));

    const phone = await browser.newPage({ viewport: { width: 390, height: 844 } });
    await phone.goto(endpoint + '?tab=seguimiento&as=101');
    await phone.locator('[data-commercial-follow-up]').waitFor();
    assert.ok(await phone.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'Sin desborde en móvil');
    assert.deepEqual(errors, []);
    console.log('Alertas de seguimiento: listado, menú, revisión y móvil OK.');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
