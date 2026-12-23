// Pestaña Llamadas con base SQLite aislada (tests/Fixtures/commercial-calls.php). Servir el repositorio en 127.0.0.1:8774 y ejecutar:
//   node tools/check-commercial-calls.cjs RUTA_A_NODE_MODULES
const path = require('node:path');
const fs = require('node:fs');
const assert = require('node:assert/strict');
const { chromium } = require(process.argv[2] ? path.join(process.argv[2], 'playwright') : 'playwright');
const endpoint = 'http://127.0.0.1:8774/tests/Fixtures/commercial-calls.php';

async function fillCall(modal, values) {
  for (const [name, value] of Object.entries(values)) {
    const field = modal.locator(`[name="${name}"]`);
    if (await field.evaluate(node => node.tagName === 'SELECT')) await field.selectOption(value);
    else await field.fill(value);
  }
}

(async () => {
  const browser = await chromium.launch({ headless: true, channel: process.env.SCM_BROWSER_CHANNEL || 'msedge' });
  try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    // El detalle de la tarea lo atiende el panel; aquí solo interesa que se pida.
    let openedCase = false;
    await page.route(endpoint, async route => {
      if ((route.request().postData() || '').includes('commercial_ticket_detail')) {
        openedCase = true;
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: { html: '<p data-fixture-case>Tarea abierta</p>' } }) });
      }
      return route.continue();
    });
    await page.goto(endpoint);
    await page.locator('[data-ccl-page]').waitFor();
    assert.equal(await page.locator('.ccl-head h1').innerText(), 'Llamadas');
    assert.equal(await page.locator('[data-commercial-dropdown-menu="comerciales"] [data-commercial-tab="llamadas"]').count(), 1, 'Falta la entrada del menú');
    assert.ok(await page.locator('[data-commercial-dropdown-menu="mobile"] [data-commercial-tab="llamadas"]').count() >= 1, 'Falta la entrada móvil');
    assert.ok((await page.locator('.ccl-empty').innerText()).includes('No hay llamadas'));
    const modal = page.locator('#commercial-call-modal');

    await page.locator('[data-ccl-new]').click();
    await modal.locator('[data-ccl-form]').waitFor();
    assert.ok(await modal.locator('[data-ccl-pph]').isHidden());
    assert.ok(await modal.locator('[name="tipo_inmueble"]').isHidden() && await modal.locator('[name="barrio"]').isHidden(), 'Tipo, destinación y barrio salen después de elegir el motivo');
    // Llenado inteligente (sin MINIMAX_API_KEY en pruebas: celular y correo por reglas, y el tipo de cliente fijo).
    assert.ok(await modal.locator('[data-ccl-smart] [data-ccl-dictate]').isVisible(), 'Falta el botón Dictar');
    assert.match(await modal.locator('[name="hora"]').inputValue(), /^\d{2}:\d{2}$/, 'La hora viene puesta con la de ahora');
    // Sin IA no se adivina el motivo: se elige antes para que se vea el tipo de cliente (solo de arriendo y venta).
    await modal.locator('[name="tema_ayuda"]').selectOption('Arriendo');
    await modal.locator('[data-ccl-smart-text]').fill('Laura Gómez busca arriendo, celular 300 765 43 21, correo laura punto gomez arroba gmail punto com');
    await modal.locator('[data-ccl-smart-fill]').click();
    await modal.locator('[data-ccl-smart-status][data-state="warn"]').waitFor();
    assert.equal(await modal.locator('[name="celular"]').inputValue(), '3007654321', 'El llenado inteligente toma el celular');
    assert.equal(await modal.locator('[name="email"]').inputValue(), 'laura.gomez@gmail.com', 'El llenado inteligente arma el correo dictado');
    assert.equal(await modal.locator('[name="comisionista"]').inputValue(), 'Por confirmar');
    assert.equal(await modal.locator('[name="cliente_inmediato"]').inputValue(), 'Por confirmar');
    assert.equal(await modal.locator('[name="merece_ticket"]').inputValue(), 'Si');
    assert.equal(await modal.locator('.ccl-smart-check [name="celular"]').count(), 1, 'El celular llenado queda marcado para revisar');
    assert.ok((await modal.locator('[data-ccl-smart-status]').innerText()).includes('Compara letra por letra: Celular: 3007654321'));
    await modal.locator('[name="celular"]').fill('3007654322');
    assert.equal(await modal.locator('.ccl-smart-check [name="celular"]').count(), 0, 'Al corregirlo deja de estar marcado');
    await page.screenshot({ path: 'output/calls-smart-fill.png' });
    await modal.locator('[data-ccl-close]').first().click();
    await modal.waitFor({ state: 'hidden' });
    await page.locator('[data-ccl-new]').click();
    await modal.locator('[data-ccl-form]').waitFor();
    await modal.locator('[type="submit"]').click();
    assert.ok(await modal.locator('[data-ccl-form]').isVisible(), 'No debe guardar con campos vacíos');
    // Lo que falta se ve: lista arriba y cada campo en rojo con su mensaje.
    const missing = await modal.locator('[data-ccl-error]').innerText();
    assert.ok(missing.includes('Celular') && missing.includes('Medio') && missing.includes('Motivo'), 'Dice qué falta: ' + missing);
    assert.ok(await modal.locator('.ccl-field.ccl-missing [name="medio"]').isVisible(), 'Marca el campo que falta');
    await page.screenshot({ path: 'output/calls-missing.png' });
    await modal.locator('[name="medio"]').selectOption('Referido');
    assert.equal(await modal.locator('.ccl-missing [name="medio"]').count(), 0, 'Al llenarlo deja de estar marcado');
    await fillCall(modal, { celular: '3001234567', cliente: 'Laura Prueba', email: 'laura@example.test', indicativo: '57', medio: 'Club PPH', tema_ayuda: 'Arriendo', tiene_codigo: 'No', comisionista: 'No', cliente_inmediato: 'No', merece_ticket: 'Si', id_empleado: '101', destinacion: 'Vivienda', barrio: 'Laureles', proposito: 'Para vivir', uso: 'Habitar' });
    // Solo falta un factor: antes no se mostraba nada, porque el recuadro (fieldset) no avisa por su cuenta.
    await modal.locator('[type="submit"]').click();
    assert.ok(await modal.locator('[data-ccl-factors].ccl-missing').isVisible(), 'Marca los factores');
    assert.ok((await modal.locator('[data-ccl-factors] [data-ccl-missing]').innerText()).includes('Marca al menos un factor'));
    await modal.locator('[name="factores_importantes[]"][value="Espacio"]').check();
    assert.equal(await modal.locator('[data-ccl-factors].ccl-missing').count(), 0);
    await modal.locator('[data-ccl-factors]').scrollIntoViewIfNeeded();
    await page.screenshot({ path: 'output/calls-factors.png' });
    // Otros barrios: «Sin preferencia» va sola y lo elegido sale en la descripción.
    const others = modal.locator('[data-ccl-others]');
    assert.ok(await others.isVisible(), 'Arriendo pregunta por otros barrios');
    await others.locator('.scm-ms-input').fill('Sin pref');
    await others.locator('.scm-ms-option').first().click();
    assert.ok((await modal.locator('[name="descripcion"]').inputValue()).includes('Le sirve cualquier barrio'));
    await others.locator('.scm-ms-input').fill('Poblado');
    await others.locator('.scm-ms-option').first().click();
    assert.deepEqual(await modal.locator('[name="otros_barrios[]"]').evaluate(node => Array.from(node.selectedOptions, option => option.value)), ['El Poblado']);
    assert.ok((await modal.locator('[name="descripcion"]').inputValue()).includes('También le sirve en: El Poblado'));
    await page.keyboard.press('Escape');
    assert.ok(await modal.locator('[data-ccl-pph]').isVisible(), 'Club PPH debe pedir la tarjeta');
    assert.ok(await modal.locator('[data-ccl-month]').isVisible(), 'Cliente no inmediato debe pedir el mes');
    await modal.locator('[name="mes_inmueble"]').selectOption('Enero');
    assert.ok(await page.evaluate(() => document.querySelector('.ccl-modal').getBoundingClientRect().width) >= 1200, 'El popup debe ser ancho');
    assert.ok(await modal.locator('[name="tiene_presupuesto"]').isVisible() && await modal.locator('[name="tiene_codigo"]').isVisible(), 'Arriendo pregunta si cuenta con presupuesto y por el código');
    assert.ok(await modal.locator('[name="presupuesto"]').isHidden(), 'El valor se pide solo si cuenta con presupuesto');
    await modal.locator('[name="tiene_presupuesto"]').selectOption('Si');
    assert.ok(await modal.locator('[name="presupuesto"]').isVisible(), 'Con Sí se pide el presupuesto');
    assert.ok(await modal.locator('[name="id_inmueble"]').isHidden(), 'Sin código se llena a mano');
    assert.ok(await modal.locator('[name="precio"]').isHidden(), 'Arriendo no pide precio');
    await modal.locator('[name="presupuesto"]').pressSequentially('1500000');
    await modal.locator('[name="incluye_administracion"]').selectOption('Si');
    assert.equal(await modal.locator('[name="presupuesto"]').inputValue(), '1.500.000');
    await modal.locator('[name="presupuesto"]').blur();
    const auto = await modal.locator('[name="descripcion"]').inputValue();
    assert.ok(auto.startsWith('Busca en arriendo') && auto.includes('Presupuesto: $1.500.000'), 'La descripción se arma con los datos: ' + auto);
    await modal.locator('[name="descripcion"]').fill('Escrita a mano');
    await modal.locator('[name="tipo_inmueble"]').selectOption({ index: 1 });
    assert.equal(await modal.locator('[name="descripcion"]').inputValue(), 'Escrita a mano', 'Lo escrito a mano no se pisa');
    await modal.locator('[data-ccl-compose]').click();
    await page.locator('.swal2-confirm').click();
    await page.waitForFunction(() => document.querySelector('[name="descripcion"]').value.startsWith('Busca en arriendo'));
    await modal.locator('[name="tema_ayuda"]').selectOption('Captacion');
    assert.equal(await modal.locator('[name="precio"]').count(), 0, 'La llamada de captación no pide precio (va en la tarea)');
    assert.ok(await modal.locator('[name="tiene_presupuesto"]').isHidden() && await modal.locator('[name="tiene_codigo"]').isHidden(), 'Captación no pide presupuesto ni código');
    await modal.locator('[name="tema_ayuda"]').selectOption('Arriendo');
    // Captación no lleva tipo de cliente: al volver a Arriendo se elige otra vez.
    await fillCall(modal, { tiene_codigo: 'No', comisionista: 'No', cliente_inmediato: 'No', mes_inmueble: 'Enero', uso: 'Habitar' });
    await modal.locator('[name="factores_importantes[]"][value="Espacio"]').check();
    await modal.locator('[name="tiene_presupuesto"]').selectOption('Si');
    await modal.locator('[name="presupuesto"]').pressSequentially('1500000');
    await modal.locator('[name="incluye_administracion"]').selectOption('Si');
    await modal.locator('[name="tarjeta_pph"]').fill('NO-EXISTE');
    await modal.locator('[name="tarjeta_pph"]').blur();
    await page.waitForFunction(() => document.querySelector('[data-ccl-card-result]').dataset.state === 'error');
    await modal.locator('[type="submit"]').click();
    await modal.locator('[data-ccl-error]').waitFor();
    assert.ok((await modal.locator('[data-ccl-error]').innerText()).includes('No encontramos'));
    await modal.locator('[name="tarjeta_pph"]').fill('TAR-1');
    await modal.locator('[name="tarjeta_pph"]').blur();
    await page.waitForFunction(() => document.querySelector('[data-ccl-card-result]').textContent.includes('Aliada Uno'));
    fs.mkdirSync('output', { recursive: true });
    await page.screenshot({ path: 'output/calls-form-desktop.png' });
    await modal.locator('[type="submit"]').click();

    // Al guardar una llamada que merece tarea, el mismo popup pasa al formulario de la tarea.
    await modal.locator('[data-ccl-task-form]').waitFor();
    const taskText = await modal.innerText();
    assert.ok(taskText.includes('Medio: Club PPH'));
    assert.ok(taskText.includes('Aliada Uno'));
    assert.equal(await modal.locator('[name="medio"]').count(), 0, 'La tarea no debe permitir cambiar el medio');
    assert.equal(await modal.locator('[name="solicitante"]').inputValue(), 'Laura Prueba');
    await page.screenshot({ path: 'output/calls-task-desktop.png' });
    assert.deepEqual(await modal.locator('[data-ccl-task-form] [name="otros_barrios[]"]').evaluate(node => Array.from(node.selectedOptions, option => option.value)), ['El Poblado'], 'La tarea trae los otros barrios de la llamada');
    await modal.locator('[name="solicitante"]').fill('');
    await modal.locator('[type="submit"]').click();
    assert.ok((await modal.locator('[data-ccl-error]').innerText()).includes('Nombre'), 'La tarea también dice qué falta');
    await modal.locator('[name="solicitante"]').fill('Laura Prueba');
    await modal.locator('[name="asunto"]').fill('Busca apartamento');
    await modal.locator('[name="descripcion"]').fill('Quiere arrendar en enero');
    await modal.locator('[type="submit"]').click();
    await modal.waitFor({ state: 'hidden' });
    await page.waitForFunction(() => document.querySelectorAll('[data-ccl-row]').length === 1 && document.querySelector('[data-ccl-row] [data-commercial-open-case]'));
    await page.waitForFunction(() => document.querySelector('[data-fixture-case]') !== null);
    assert.ok(openedCase, 'Debe abrir la tarea recién creada');
    await page.evaluate(() => { document.getElementById('commercial-case-modal').classList.remove('open'); document.body.classList.remove('commercial-modal-open'); });

    // "Ver tarea" de los avisos (?abrir_tarea=ID): la tarea se abre al cargar, sin buscarla en la lista.
    const linked = await context.newPage();
    let linkedPk = '';
    await linked.route(endpoint, async route => {
      const body = route.request().postData() || '';
      if (body.includes('commercial_ticket_detail')) {
        linkedPk = (body.match(/name="ticket_pk"\r?\n\r?\n(\d+)/) || body.match(/ticket_pk=(\d+)/) || [])[1] || '';
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: { html: '<p data-fixture-case>Tarea abierta</p>' } }) });
      }
      return route.continue();
    });
    await linked.goto(endpoint + '?tab=llamadas&abrir_tarea=1');
    await linked.locator('#commercial-case-modal.open [data-fixture-case]').waitFor();
    assert.equal(linkedPk, '1', 'Abre la tarea del enlace');
    assert.ok(!linked.url().includes('abrir_tarea'), 'Recargar no la vuelve a abrir');
    await linked.close();

    const row = await page.locator('[data-ccl-row]').innerText();
    assert.ok(row.includes('Aliada Uno') && row.includes('TAR-1'), row);
    assert.ok(row.includes('#1'), row);
    assert.equal(await page.locator('[data-ccl-state="con_tarea"] strong').innerText(), '1');
    assert.ok((await page.locator('.ccl-chip.is-static').innerText()).startsWith('1'));

    // Editar: el medio queda bloqueado y sin campo.
    await page.locator('[data-ccl-edit]').click();
    await modal.locator('[data-ccl-form]').waitFor();
    assert.equal(await modal.locator('[name="medio"]').count(), 0);
    assert.ok((await modal.innerText()).includes('Medio: Club PPH'));
    for (const name of ['tema_ayuda', 'comisionista', 'cliente_inmediato', 'presupuesto', 'descripcion', 'merece_ticket', 'id_empleado']) assert.equal(await modal.locator('[name="' + name + '"]').count(), 0, name + ' no se edita');
    await page.screenshot({ path: 'output/calls-edit-desktop.png' });
    await modal.locator('[name="cliente"]').fill('Laura Prueba Editada');
    await modal.locator('[type="submit"]').click();
    await modal.waitFor({ state: 'hidden' });
    await page.getByText('Laura Prueba Editada').first().waitFor();

    // Nueva solicitud del mismo contacto con otro medio.
    await page.locator('[data-ccl-row] [data-ccl-repeat]').click();
    await modal.locator('[data-ccl-form]').waitFor();
    assert.equal(await modal.locator('[name="cliente"]').inputValue(), 'Laura Prueba Editada');
    assert.equal(await modal.locator('[name="medio"]').inputValue(), '', 'La nueva solicitud elige su propio medio');
    assert.equal(await modal.locator('select[name="merece_ticket"]').count(), 0, 'Una solicitud nueva siempre lleva tarea: no se pregunta');
    // El contacto ya tiene su tarea abierta: se pregunta si es lo mismo o una solicitud diferente.
    await modal.locator('[name="misma_tarea"]').waitFor();
    await fillCall(modal, { misma_tarea: 'nueva', medio: 'Referido', tema_ayuda: 'Venta', comisionista: 'No', cliente_inmediato: 'Si', proposito: 'Para vivir', id_empleado: '101' });
    assert.ok(await modal.locator('[data-ccl-code-field]').isHidden(), 'El código se pide solo si lo tiene');
    assert.ok(await modal.locator('[name="tipo_inmueble"]').isHidden(), 'Tipo y destinación salen después de responder si tiene código');
    await fillCall(modal, { tiene_codigo: 'Si' });
    await modal.locator('[name="factores_importantes[]"][value="Espacio"]').check();
    assert.ok(await modal.locator('[name="tipo_inmueble"]').isVisible(), 'Con la respuesta aparecen tipo y destinación');
    await modal.locator('[name="id_inmueble"]').fill('84016');
    await modal.locator('[name="id_inmueble"]').blur();
    await modal.locator('[data-ccl-property-result][data-state="ok"]').waitFor();
    assert.equal(await modal.locator('[name="tipo_inmueble"]').inputValue(), 'Apartamento', 'El código trae el tipo');
    assert.equal(await modal.locator('[name="destinacion"]').inputValue(), 'Vivienda', 'El código trae la destinación');
    assert.equal(await modal.locator('[name="barrio"]').inputValue(), 'Laureles', 'El código trae el barrio del inmueble');
    assert.ok(await modal.locator('[name="barrio"]').evaluate(node => node.readOnly), 'El barrio del inmueble queda fijo');
    assert.ok(await modal.locator('[data-ccl-others-hint]').isVisible(), 'Con el barrio del inmueble se preguntan otros');
    await modal.locator('[data-ccl-others] .scm-ms-input').fill('Bel');
    await modal.locator('[data-ccl-others] .scm-ms-option').first().click();
    assert.equal(await modal.locator('[data-ccl-others] .scm-ms-chip').count(), 1);
    assert.equal(await modal.locator('[name="presupuesto"]').inputValue(), '', 'El código no llena el presupuesto: es del cliente');
    // El uso del inmueble de prueba no está en la lista: se elige (es obligatorio).
    await modal.locator('[name="uso"]').selectOption('Habitar');
    await modal.locator('[name="tiene_presupuesto"]').selectOption('No');
    await page.screenshot({ path: 'output/calls-repeat-property.png' });
    await modal.locator('[type="submit"]').click();
    await modal.locator('[data-ccl-task-form]').waitFor();
    assert.equal(await modal.locator('[data-ccl-task-form] [name="asunto"]').inputValue(), 'Cliente para compra: apartamento en Laureles', 'El asunto se arma corto con tema, tipo y barrio');
    assert.ok((await modal.locator('[data-ccl-task-form] [name="descripcion"]').inputValue()).length > 0, 'El resumen de la tarea no queda vacío');
    await modal.locator('[data-ccl-task-form] [data-ccl-close]').first().click();
    await modal.waitFor({ state: 'hidden' });
    // Una fila por persona: la solicitud nueva queda arriba y el distintivo abre todas sus solicitudes.
    await page.waitForFunction(() => document.querySelectorAll('[data-ccl-row]').length === 1);
    assert.ok((await page.locator('[data-ccl-row]').innerText()).includes('Referido'), 'La fila muestra la solicitud más reciente');
    assert.ok((await page.locator('[data-ccl-row] .ccl-requests').innerText()).includes('2 solicitudes'), 'Falta el distintivo de solicitudes');
    await page.locator('[data-ccl-row] .ccl-requests').click();
    await modal.locator('.ccl-history').waitFor();
    assert.equal(await modal.locator('.ccl-history li').count(), 2);
    const history = await modal.locator('.ccl-history').innerText();
    assert.ok(history.includes('Club PPH') && history.includes('Referido'), history);
    await page.screenshot({ path: 'output/calls-history-desktop.png' });
    await modal.locator('[data-ccl-close]').first().click();

    // Un número conocido avisa en el formulario.
    await page.locator('[data-ccl-new]').click();
    await modal.locator('[name="celular"]').fill('3001234567');
    await modal.locator('[name="celular"]').blur();
    await modal.locator('[data-ccl-contact]').waitFor();
    assert.ok((await modal.locator('[data-ccl-contact]').innerText()).includes('2 solicitudes'));
    await modal.locator('[data-ccl-close]').first().click();

    await page.locator('[data-ccl-filters] [name="ll_medio"]').selectOption('Referido');
    await page.locator('[data-ccl-filters] [type="submit"]').click();
    await page.waitForFunction(() => new URL(location.href).searchParams.get('ll_medio') === 'Referido' && document.querySelectorAll('[data-ccl-row]').length === 1);
    await page.locator('[data-ccl-filters] [name="ll_medio"]').selectOption('Club PPH');
    await page.locator('[data-ccl-filters] [type="submit"]').click();
    await page.waitForFunction(() => document.querySelector('[data-ccl-row]') && document.querySelector('[data-ccl-row]').innerText.includes('Club PPH'));
    // Con una fila por persona el número de filas no cambia: se espera por el filtro en la dirección y por el contenido.
    const listed = (param, value, text) => page.waitForFunction(([p, v, t]) => (new URL(location.href).searchParams.get(p) || '') === v
      && document.querySelectorAll('[data-ccl-row]').length === 1 && document.querySelector('[data-ccl-row]').innerText.includes(t), [param, value, text]);
    await page.locator('[data-ccl-clear]').click();
    await listed('ll_medio', '', 'Referido');
    await page.locator('[data-ccl-toggle="ll_inmediato"]').click();
    await listed('ll_inmediato', 'No', 'Para Enero');
    await page.locator('[data-ccl-toggle="ll_inmediato"]').click();
    await listed('ll_inmediato', '', 'Referido');
    // La nueva solicitud siempre merece tarea: queda pendiente hasta crearla.
    await page.locator('[data-ccl-state="pendientes"]').click();
    await listed('ll_estado', 'pendientes', 'Referido');
    await page.locator('[data-ccl-state=""]').click();
    await listed('ll_estado', '', 'Referido');
    await page.screenshot({ path: 'output/calls-list-desktop.png', fullPage: true });

    await page.setViewportSize({ width: 390, height: 844 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth), false, 'Desbordamiento del listado en móvil');
    await page.screenshot({ path: 'output/calls-list-mobile.png', fullPage: true });
    await page.locator('[data-ccl-new]').click();
    await modal.locator('[data-ccl-form]').waitFor();
    const layout = await modal.locator('.ccl-modal').evaluate(card => ({ overflow: card.scrollWidth > card.clientWidth, footer: card.querySelector('.ccl-modal-foot').getBoundingClientRect().bottom <= window.innerHeight }));
    await page.screenshot({ path: 'output/calls-form-mobile.png' });
    assert.deepEqual(layout, { overflow: false, footer: true });
    await page.keyboard.press('Escape');
    await modal.waitFor({ state: 'hidden' });

    // Vista pública: el cliente entra con su enlace firmado, escribe y no ve lo interno.
    const reference = await (await context.request.get(endpoint + '?enlace_tarea=1')).text();
    const client = await context.newPage();
    await client.setViewportSize({ width: 390, height: 844 });
    await client.goto(endpoint + '?t=' + reference);
    assert.ok((await client.locator('h1').innerText()).includes('#1'));
    assert.ok(!(await client.locator('body').innerText()).includes('Quiere arrendar en enero'), 'El resumen interno no se muestra al cliente');
    assert.equal(await client.locator('link[rel="icon"]').count(), 1, 'La vista pública lleva el favicon de la marca');
    assert.ok((await client.locator('.ptk-history').innerText()).includes('Historial de la tarea'));
    // Responde con una foto y un PDF, como en la vista del caso inmobiliario.
    const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
    const pdf = Buffer.from('%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF');
    await client.locator('[name="mensaje"]').fill('Quisiera visitar el apartamento el sábado');
    await client.locator('[data-media-input="image"]').setInputFiles({ name: 'sala.png', mimeType: 'image/png', buffer: png });
    await client.locator('[data-media-input="pdf"]').setInputFiles({ name: 'cedula.pdf', mimeType: 'application/pdf', buffer: pdf });
    assert.equal(await client.locator('[data-media-list] li').count(), 2, 'Se listan los adjuntos antes de enviar');
    await client.locator('[data-reply-submit]').click();
    await client.locator('.ptk-alert.is-success').waitFor();
    const entry = client.locator('.ptk-entry.is-external').last();
    assert.ok((await entry.innerText()).includes('Quisiera visitar'));
    assert.equal(await entry.locator('[data-preview="image"]').count(), 1, 'La foto queda en el historial');
    assert.equal(await entry.locator('[data-preview="pdf"]').innerText(), 'cedula.pdf');
    assert.equal(await client.evaluate(() => document.documentElement.scrollWidth > window.innerWidth), false, 'Desbordamiento de la vista pública');
    await client.screenshot({ path: 'output/calls-public-mobile.png', fullPage: true });
    const forged = await client.goto(endpoint + '?t=1.1893456000.' + 'a'.repeat(64));
    assert.equal(forged.status(), 403, 'Un enlace alterado no debe abrir');
    assert.ok((await client.locator('.ptk-alert').innerText()).includes('no es válido'));
    await client.close();

    // El consultor 202 no ve llamadas ajenas, y la API tampoco se las entrega.
    const other = await context.newPage();
    await other.goto(endpoint + '?as=202');
    await other.locator('[data-ccl-page]').waitFor();
    assert.equal(await other.locator('[data-ccl-row]').count(), 0);
    const denied = await other.request.post(endpoint, { form: { action: 'commercial_calls_form', nonce: 'fixture', id: '1' } });
    assert.equal(denied.status(), 403);
    assert.equal((await other.request.post(endpoint, { form: { action: 'commercial_calls_list', nonce: 'mala' } })).status(), 403);
    assert.deepEqual(errors, []);
    console.log('Llamadas: menú, registro, Club PPH, tarea, edición con medio bloqueado, nueva solicitud, historial, filtros, móvil y permisos OK.');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
