// Pantallazos para la presentación a gerencia (docs/seguimiento-con-ia/README.md): la app real con datos ficticios, al doble de
// tamaño y recortados. Servir el repositorio en 127.0.0.1:8774 y en 127.0.0.1:8769 (reportes) y ejecutar: node tools/presentation-shots.cjs RUTA_A_NODE_MODULES CARPETA
// Por cada mejora nueva se agrega su captura aquí.
const path = require('node:path');
const fs = require('node:fs');
const { chromium } = require(path.join(process.argv[2], 'playwright'));
const out = path.resolve(process.argv[3] || 'output/presentacion');
const endpoint = 'http://127.0.0.1:8774/tests/Fixtures/commercial-calls.php';
// Los nombres de la base de prueba, cambiados al mostrarlos por otros ficticios más creíbles.
const NAMES = { 'Belén': 'Manga', 'El Poblado': 'Pie de la Popa', 'Laureles': 'Crespo', 'Laura Prueba': 'Laura Pérez', 'Pedro Prueba': 'Pedro Díaz', 'Marta Prueba': 'Marta Ruiz', 'Consultora Uno': 'Ana Torres', 'Consultor Dos': 'Luis Mora' };
const escaped = text => JSON.stringify(text).slice(1, -1).replace(/[\u0080-\uffff]/g, char => '\\u' + char.charCodeAt(0).toString(16).padStart(4, '0'));
const rename = body => Object.entries(NAMES).reduce((text, [from, to]) => text.replaceAll(from, to).replaceAll(escaped(from), escaped(to)), body);

(async () => {
  fs.mkdirSync(out, { recursive: true });
  const browser = await chromium.launch({ headless: true, channel: process.env.SCM_BROWSER_CHANNEL || 'msedge' });
  try {
    const context = await browser.newContext({ viewport: { width: 1280, height: 1000 }, deviceScaleFactor: 2, locale: 'es-CO', reducedMotion: 'reduce' });
    const page = await context.newPage();
    page.setDefaultTimeout(12000);
    const answers = {};
    const show = async route => {
      const body = route.request().postData() || '';
      const mock = Object.keys(answers).find(action => body.includes(action));
      if (mock) return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: await answers[mock]() }) });
      // La encuesta redirige a su enlace firmado: pasa directo.
      if (route.request().url().includes('?e=')) return route.continue();
      const response = await route.fetch();
      return route.fulfill({ response, body: rename(await response.text()) });
    };
    await context.route(url => url.href.startsWith(endpoint), show);
    // Recorta una zona de la pantalla entre dos elementos, con margen.
    const shot = async (name, first, last = first, pad = 14, target = page) => {
      await target.waitForTimeout(1000);
      const a = await first.boundingBox(), b = await last.boundingBox();
      const size = target.viewportSize();
      const x = Math.max(0, Math.min(a.x, b.x) - pad), y = Math.max(0, Math.min(a.y, b.y) - pad);
      const right = Math.min(size.width, Math.max(a.x + a.width, b.x + b.width) + pad), bottom = Math.min(size.height, Math.max(a.y + a.height, b.y + b.height) + pad);
      await target.screenshot({ path: path.join(out, name + '.png'), clip: { x, y, width: right - x, height: bottom - y } });
    };

    // Llamada: barrios, presupuesto y factores; y lo que falta, en rojo.
    await page.goto(endpoint);
    await page.locator('[data-ccl-new]').click();
    const modal = page.locator('#commercial-call-modal');
    await modal.locator('[data-ccl-form]').waitFor();
    await modal.locator('[type="submit"]').click();
    await page.addStyleTag({ content: '.swal2-container.swal2-top-end,.swal2-container.swal2-top-right{display:none!important}[data-ccl-smart]{display:none!important}' });
    await page.evaluate(() => { document.activeElement.blur(); });
    await shot('llamada-falta', modal.locator('[data-ccl-error]'), modal.locator('[name="medio"]').locator('xpath=..'), 4);
    const set = async values => { for (const [name, value] of Object.entries(values)) { const field = modal.locator('[name="' + name + '"]'); await field.evaluate(node => node.tagName) === 'SELECT' ? await field.selectOption(value) : await field.fill(value); } };
    await set({ celular: '3001234567', cliente: 'Laura Pérez', email: 'laura@example.com', medio: 'Referido', tema_ayuda: 'Arriendo', tiene_codigo: 'No', destinacion: 'Vivienda', uso: 'Habitar', barrio: 'Manga', tiene_presupuesto: 'Si' });
    await modal.locator('[name="tipo_inmueble"]').selectOption({ index: 1 });
    for (const place of ['Pie de la Popa', 'Crespo']) { await modal.locator('[data-ccl-others] .scm-ms-input').fill(place); await modal.locator('[data-ccl-others] .scm-ms-option').first().click(); }
    await modal.locator('[name="presupuesto_minimo"]').pressSequentially('1500000');
    await modal.locator('[name="presupuesto"]').pressSequentially('2000000');
    await modal.locator('[name="incluye_administracion"]').selectOption('Si');
    for (const factor of ['Espacio', 'Ubicación']) await modal.locator('[name="factores_importantes[]"][value="' + factor + '"]').check();
    await page.keyboard.press('Escape');
    await page.evaluate(() => { document.activeElement.blur(); document.querySelector('[name="tipo_inmueble"]').scrollIntoView({ block: 'center' }); });
    await shot('llamada', modal.locator('[name="tipo_inmueble"]').locator('xpath=..'), modal.locator('[data-ccl-factors]'), 8);

    // Alertas y ayuda de la IA (respuesta de ejemplo: aquí no hay IA conectada).
    await page.goto(endpoint + '?tab=seguimiento');
    await page.locator('[data-follow-up-row]').first().waitFor();
    // Las tareas de prueba tienen todas el mismo tiempo: se muestran con uno que corresponde a su estado.
    await page.evaluate(() => {
      const form = document.querySelector('[data-commercial-follow-up] form');
      if (form) form.style.display = 'none';
      const rows = [['lleva 12 h', 'lleva 2 h 30 min', '21/12/2026 a las 9:30 a. m.'], ['lleva 12 h', 'lleva 2 h 40 min', '21/12/2026 a las 10:20 a. m.'], ['lleva 12 h', 'lleva 6 h 30 min', '21/12/2026 a las 2:30 p. m.']];
      document.querySelectorAll('[data-follow-up-row]').forEach((row, i) => {
        const walker = document.createTreeWalker(row, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) walker.currentNode.textContent = walker.currentNode.textContent.replace(rows[i][0], rows[i][1]).replace(/\d{2}\/\d{2}\/\d{4} a las [\d:]+.[ap]\. m\./, rows[i][2]);
      });
    });
    await shot('alertas', page.locator('[data-commercial-follow-up] > *').first(), page.locator('[data-follow-up-row]').last(), 0);
    answers.commercial_follow_up_help = () => ({ ayuda: { resumen: 'El cliente busca apartamento en Manga y pidió que lo llamaran en la tarde. Nadie ha registrado la llamada.', obstaculo: 'Falta el primer contacto y saber si su presupuesto alcanza con la administración.', accion: 'Llámalo hoy, confirma el presupuesto y ofrécele dos opciones.', mensaje: 'Buenas tardes. Recibimos su solicitud de apartamento en arriendo en Manga. ¿A qué hora le queda bien que lo llamemos?', confianza: 'media' } });
    await page.locator('[data-follow-up-help]').first().click();
    await page.locator('[data-follow-up-ai]').waitFor();
    await shot('ia', page.locator('.swal2-popup'), undefined, 0);
    await page.locator('.swal2-cancel').click();
    await page.locator('.swal2-container').waitFor({ state: 'detached' });

    // La ventana de la tarea.
    const detail = id => async () => ({ html: rename(await (await page.request.get(endpoint + '?ventana_tarea=' + id)).text()) });
    answers.commercial_ticket_detail = detail(902);
    await page.locator('[data-commercial-open-case="902"]').click();
    await page.locator('[data-commercial-neighborhoods]').click();
    await page.locator('[data-neighborhood-row]').first().waitFor();
    await page.locator('[data-neighborhood-row]').nth(0).getByText('Lo acepta').click();
    await page.locator('[data-neighborhood-row]').nth(1).getByText('No le sirve').click();
    await page.locator('[data-neighborhood-channel]').selectOption('WhatsApp');
    await page.evaluate(() => document.activeElement.blur());
    await shot('barrios', page.locator('.swal2-popup'), undefined, 0);
    await page.locator('.swal2-cancel').click();
    await page.locator('[data-commercial-open-workflow="contact"]').click();
    const contact = page.locator('[data-commercial-workflow-form="contact"]');
    await contact.locator('[name="canal"]').selectOption('Llamada');
    await contact.locator('[name="resultado"]').selectOption('El cliente respondió');
    await contact.locator('[name="detalle"]').fill('Quiere ver el apartamento el jueves en la tarde.');
    await contact.locator('[name="detalle"]').scrollIntoViewIfNeeded();
    await shot('gestion', contact);

    // Cierre: qué pasó con el cliente.
    await page.setViewportSize({ width: 1280, height: 1500 });
    await page.goto(endpoint + '?tab=seguimiento');
    answers.commercial_ticket_detail = detail(903);
    await page.locator('[data-commercial-open-case="903"]').click();
    await page.locator('[data-commercial-open-workflow="close"]').first().click();
    const close = page.locator('[data-closure-form]');
    await close.locator('[name="resultado"]').selectOption('R03');
    await close.locator('[name="motivo_cierre"]').selectOption('Recibió una mejor oferta económica');
    await close.locator('[name="motivo_fuente"]').selectOption('cliente');
    await close.locator('[name="canal_confirmacion"]').selectOption('WhatsApp');
    await close.locator('[name="barrio_final"]').fill('Crespo');
    await close.locator('[name="canon_final"]').pressSequentially('2100000');
    await page.evaluate(() => { document.activeElement.blur(); document.querySelector('[data-closure-form] [name="motivo_cierre"]').scrollIntoView({ block: 'center' }); });
    await shot('cierre', close.locator('[name="resultado"]').locator('xpath=..'), close.locator('[name="canon_final"]').locator('xpath=..'));

    // Encuesta en el celular y lo que ve gerencia.
    const phone = await context.newPage();
    await phone.setViewportSize({ width: 390, height: 800 });
    await phone.goto(endpoint + '?e=prueba');
    await phone.locator('fieldset').first().waitFor();
    await phone.locator('[name="resultado"][value="busca"]').check();
    await phone.waitForTimeout(400);
    await phone.screenshot({ path: path.join(out, 'encuesta.png') });
    for (const [name, value] of Object.entries({ nota: '2', motivo: 'servicio', respuesta: 'no', opciones: 'si', seguimiento: 'no', influencia: 'negativa' })) await phone.locator('[name="' + name + '"][value="' + value + '"]').check();
    await phone.locator('[name="comentario"]').fill('Escribí dos veces y nadie me contestó.');
    await phone.locator('button[type="submit"]').click();
    await phone.getByText('¡Recibido!').waitFor();
    await phone.close();
    await page.goto(endpoint + '?tab=calidad');
    await shot('calidad', page.locator('[data-quality-row]').first(), undefined, 0);

    // Ficha del cliente: qué busca y qué tan importante es cada dato.
    const ficha = await context.newPage();
    await ficha.goto(endpoint + '?ventana_tarea=902').catch(() => {});
    await ficha.goto(endpoint + '?tab=seguimiento');
    await ficha.route(endpoint, async route => {
      if (!(route.request().postData() || '').includes('commercial_ticket_detail')) return show(route);
      const html = rename(await (await ficha.request.get(endpoint + '?ventana_tarea=902')).text());
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: { html } }) });
    });
    await ficha.locator('[data-commercial-open-case="902"]').click();
    await ficha.locator('[data-commercial-requirements]').click();
    const requirement = name => ficha.locator('[data-req-row="' + name + '"]');
    await requirement('habitaciones').waitFor();
    for (const [name, value, state] of [['habitaciones', '2', 'obligatorio'], ['parqueaderos', '1', 'deseable']]) {
      await requirement(name).locator('[data-req-value]').fill(value);
      await requirement(name).locator('[data-req-state]').selectOption(state);
    }
    await requirement('banos').locator('[data-req-state]').selectOption('sin_preferencia');
    await requirement('amoblado').locator('[data-req-value]').selectOption('No');
    await ficha.evaluate(() => { document.activeElement.blur(); document.querySelector('[data-req-row="habitaciones"]').scrollIntoView({ block: 'center' }); });
    await shot('ficha', requirement('presupuesto'), requirement('amoblado'), 18, ficha);
    await ficha.close();

    // Llamada: si el cliente no dijo cuándo lo necesita queda «Por confirmar».
    const urgency = await context.newPage();
    await urgency.goto(endpoint);
    await urgency.locator('[data-ccl-new]').click();
    const callForm = urgency.locator('#commercial-call-modal [data-ccl-form]');
    await callForm.waitFor();
    await callForm.locator('[name="tema_ayuda"]').selectOption('Arriendo');
    await callForm.locator('[data-ccl-smart-text]').fill('Laura Pérez busca arriendo, celular 300 765 43 21');
    await callForm.locator('[data-ccl-smart-fill]').click();
    await callForm.locator('[data-ccl-smart-status][data-state="warn"]').waitFor();
    const clientType = callForm.locator('[data-ccl-topic-field="cliente"][data-ccl-linked-hide]');
    await clientType.scrollIntoViewIfNeeded();
    await shot('inmediato', clientType, undefined, 14, urgency);
    await urgency.close();

    // Reporte: qué pasó con los clientes de arriendo (cifras de ejemplo).
    const report = await context.newPage();
    await report.route('**/*', async route => {
      if (!(route.request().postData() || '').includes('commercial_reasons_report')) return route.continue();
      const response = await route.fetch(), json = await response.json();
      const rows = [['R01', 'Arrendó con nosotros', 9], ['R03', 'Arrendó con otra inmobiliaria', 7], ['R05', 'Ya no va a arrendar', 5], ['R02', 'Arrendó directo con el propietario', 3], ['R06', 'No logramos contactarlo', 1]];
      json.data.arriendo = { total: 25, aparte: 2, resultados: rows.map(([codigo, nombre, total]) => ({ codigo, nombre, total, porcentaje: total * 4 })), por_confirmar: [{ tarea: 903, nombre: 'Arrendó con otra inmobiliaria', detalle: 'Sin soporte de lo que dijo el cliente', fecha: 1 }] };
      return route.fulfill({ response, json });
    });
    await report.goto('http://127.0.0.1:8769/tests/Fixtures/commercial-reports.php?sub=motivos_cierre');
    const title = report.getByText('¿Qué pasó con los clientes de arriendo?');
    await title.waitFor();
    await title.evaluate(node => window.scrollTo(0, node.getBoundingClientRect().top + window.scrollY - 140));
    await shot('reporte', title, report.getByText('Sin soporte de lo que dijo el cliente').locator('xpath=ancestor::table'), 20, report);
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
