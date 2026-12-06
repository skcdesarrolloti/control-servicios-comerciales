// Eventos desde la tarea: categorías de cita e internas (contrato, búsqueda de llaves), tiempo de transporte y cancelar
// (tarjeta, agenda y detalle del calendario). Fixture tests/Fixtures/commercial-calendar.php con la API simulada.
// Servir el repositorio en 127.0.0.1:8769 y ejecutar: node tools/check-commercial-task-events.cjs RUTA_A_NODE_MODULES
const path = require('path');
const { chromium } = require(path.join(process.argv[2], 'playwright'));
const endpoint = 'http://127.0.0.1:8769/tests/Fixtures/commercial-calendar.php';
const pad = n => String(n).padStart(2, '0');
const now = new Date();
const today = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
const t = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1);
const tomorrow = `${t.getFullYear()}-${pad(t.getMonth() + 1)}-${pad(t.getDate())}`;
function assert(c, m) { if (!c) throw new Error(m); }
const categories = [
  { id: 3, nombre: 'Cita con cliente' }, { id: 26, nombre: 'Captación' }, { id: 31, nombre: 'Elaboracion de Contrato' }, { id: 33, nombre: 'Manejo de Avisos y llaves' }, { id: 12, nombre: 'Preventiva', cobro: 'reporte' }, { id: 44, nombre: 'Citas medicas', cobro: 'no' },
];
const events = [{ id: 501, tipo_item: 'evento', titulo: 'Visita apartamento Manga', fecha_inicio: `${today} 09:00:00`, fecha_fin: `${today} 10:00:00`, id_empleado: '999', id_categoria: 3, categoria: 'Cita con cliente', estado: 'No', ubicacion: 'Manga', id_ticket: '1', meta: { transporte_minutos: 30, hora_cita: '09:30' } }];
const overdue = [{ id: 502, tipo_item: 'evento', titulo: 'Buscar llave Campestre', fecha_inicio: '2026-01-05 08:30:00', fecha_fin: '2026-01-05 09:30:00', id_empleado: '999', id_categoria: 33, categoria: 'Manejo de Avisos y llaves', estado: 'No', ubicacion: 'Oficina' }];
(async () => {
  const browser = await chromium.launch({ headless: true, channel: 'msedge' });
  const page = await browser.newPage({ viewport: { width: 1440, height: 950 } });
  const errors = []; const calls = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.route('**/calendar-api.php**', route => {
    const action = new URL(route.request().url()).searchParams.get('action');
    let body = {}; try { body = route.request().postDataJSON() || {}; } catch (e) {}
    calls.push({ action, body });
    const data = {
      listar_categorias: categories, filtrar_eventos_admin: events, listar_items_calendario: events, listar_pendientes_vencidos: overdue,
      filtrar_eventos: events, crear_evento: { id: 900 },
      llaves_tarea: { codigo: '4501', ubicacion: 'Portería', contacto: 'Don José', telefono: '3001234567', donde: 'Con el propietario' },
      cancelar_evento: [],
      inmuebles_tarea: [{ id: '4501', codigo: '4501', titulo: 'Apartamento Manga', direccion: 'Calle 25' }, { id: '4502', codigo: '4502', titulo: 'Casa Crespo', direccion: 'Calle 70' }],
    }[action] ?? [];
    return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, message: 'OK', data }) });
  });
  await page.goto(endpoint + '?tab=tarea');
  await page.evaluate(() => { const app = document.getElementById('scm-app'); const r = JSON.parse(app.getAttribute('data-scm-runtime')); r.calendarCategoryIds = ['3', '26', '31', '33', '12', '44']; app.setAttribute('data-scm-runtime', JSON.stringify(r)); });
  // Tarjeta: la cita con transporte y el botón Cancelar.
  await page.locator('[data-commercial-calendar-complete="501"]').waitFor();
  const card = await page.locator('[data-commercial-calendar-task-events]').textContent();
  assert(card.includes('Salida 09:00 · cita 09:30'), 'La tarjeta no muestra el transporte: ' + card);
  await page.locator('[data-commercial-calendar-cancel="501"]').click();
  await page.locator('[data-commercial-cancel-form]').waitFor();
  await page.locator('.swal2-confirm').click();
  await page.locator('.swal2-validation-message:has-text("Escribe por qué")').waitFor();
  await page.locator('[data-cancel-reason="El cliente canceló la cita"]').click();
  await page.locator('.swal2-confirm').click();
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 });
  const cancel = calls.filter(c => c.action === 'cancelar_evento').pop();
  assert(cancel && cancel.body.id_evento === '501' && cancel.body.motivo === 'El cliente canceló la cita', 'No se envió la cancelación: ' + JSON.stringify(cancel));
  // Agenda: detalle con transporte y cancelar.
  await page.goto(endpoint + '?tab=tarea');
  await page.evaluate(() => { const app = document.getElementById('scm-app'); const r = JSON.parse(app.getAttribute('data-scm-runtime')); r.calendarCategoryIds = ['3', '26', '31', '33', '12', '44']; app.setAttribute('data-scm-runtime', JSON.stringify(r)); });
  await page.locator('[data-commercial-calendar-task] [data-commercial-calendar-agenda]').click();
  await page.locator('.scm-task-agenda-chip.is-task').first().click();
  const detail = await page.locator('.scm-task-agenda-detail').textContent();
  assert(detail.includes('Salida 09:00 · cita 09:30 (30 min de transporte)'), 'El detalle no muestra el transporte: ' + detail);
  assert(await page.locator('[data-agenda-cancel="501"]').count() === 1, 'El detalle no ofrece cancelar');
  await page.locator('.swal2-close').click();
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 });
  // Pendientes: se ven y se cancelan (o marcan realizados) desde el popup.
  assert((await page.locator('[data-commercial-calendar-schedule]').textContent()).includes('Agendar evento de la tarea'), 'El botón no dice Agendar evento de la tarea');
  await page.locator('[data-commercial-calendar-pending]').click();
  await page.locator('[data-pending-view="502"]').click();
  assert((await page.locator('.scm-task-agenda-detail').textContent()).includes('Buscar llave Campestre'), 'Pendientes: no se ve el detalle');
  assert(await page.locator('.scm-task-agenda-detail [data-agenda-complete="502"]').count() === 1, 'Pendientes: el detalle no ofrece Marcar realizado');
  await page.locator('[data-agenda-back]').click();
  assert(await page.locator('[data-commercial-pending-body] [data-agenda-complete="502"]').count() === 1, 'Pendientes: falta Realizado');
  await page.locator('[data-commercial-pending-body] [data-agenda-cancel="502"]').click();
  await page.locator('[data-commercial-cancel-form]').waitFor();
  await page.locator('[data-cancel-reason="El cliente canceló la cita"]').click();
  await page.locator('.swal2-confirm').click();
  await page.waitForFunction(() => !document.querySelector('[data-commercial-cancel-form]'));
  assert(calls.filter(c => c.action === 'cancelar_evento').pop().body.id_evento === '502', 'Pendientes: no se canceló');
  await page.locator('[data-commercial-pending-body] [data-agenda-cancel="502"]').waitFor({ timeout: 5000 });
  await page.locator('.swal2-close').click();
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 });
  // Formulario: todas las categorías habilitadas; las de la tarea primero.
  await page.goto(endpoint + '?tab=tarea');
  await page.evaluate(() => { const app = document.getElementById('scm-app'); const r = JSON.parse(app.getAttribute('data-scm-runtime')); r.calendarCategoryIds = ['3', '26', '31', '33', '12', '44']; app.setAttribute('data-scm-runtime', JSON.stringify(r)); });
  await page.locator('[data-commercial-calendar-schedule]').click();
  await page.locator('[data-commercial-schedule-form]').waitFor();
  const options = await page.locator('[name="id_categoria"] option').allTextContents();
  assert(options.join('|') === 'Selecciona categoría|Cita con cliente|Captación|Elaboracion de Contrato|Búsqueda de llaves|Preventiva', 'Categorías de la tarea (sin las personales, como Citas medicas): ' + options.join(', '));
  assert((await page.locator('.swal2-confirm').textContent()) === 'Agendar cita', 'La cita no dice Agendar cita');
  // Cita con 30 min de transporte: empieza a la salida y el aviso lleva la hora de la cita.
  await page.locator('[name="fecha"]').fill(tomorrow);
  await page.locator('[name="hora_inicio"]').fill('16:00');
  await page.locator('[name="transporte_minutos"]').selectOption('30');
  // Desde la tarea la ubicación es solo barrio y ciudad (le llega al cliente), nunca la dirección del inmueble.
  const taskCard = await page.locator('[data-commercial-calendar-task]').evaluate(el => ({ barrio: el.dataset.barrio || '', ciudad: el.dataset.ciudad || '' }));
  const address = await page.locator('[name="ubicacion"]').inputValue();
  assert(taskCard.barrio === '' ? address === '' : address === taskCard.barrio + ', ' + (taskCard.ciudad || 'Cartagena'), 'La ubicación no es barrio y ciudad: ' + address + ' ' + JSON.stringify(taskCard));
  assert((await page.locator('[name="lugar_cliente"]').count()) === 0, 'Sobra el campo aparte del barrio');
  if (address === '') await page.locator('[name="ubicacion"]').fill('Manga, Cartagena');
  // Los inmuebles de la visita se eligen (ninguno viene marcado) y quedan en el evento.
  await page.locator('[data-form-properties]:not([hidden])').waitFor();
  assert((await page.locator('[name="inmuebles"]').evaluate(el => Array.from(el.selectedOptions).length)) === 0, 'Los inmuebles vienen marcados');
  await page.locator('[name="inmuebles"]').selectOption(['4501', '4502']);
  const hint = await page.locator('[data-form-transport-hint]').textContent();
  assert(hint.includes('3:30 p. m.') && hint.includes('4:00 p. m.'), 'El aviso del transporte: ' + hint);
  await page.locator('.swal2-confirm').click();
  await page.waitForFunction(() => !document.querySelector('[data-commercial-schedule-form]'));
  const cita = calls.filter(c => c.action === 'crear_evento').pop();
  assert(cita.body.fecha_inicio === tomorrow + ' 15:30:00' && cita.body.fecha_fin === tomorrow + ' 17:00:00', 'Rango con transporte: ' + cita.body.fecha_inicio + ' - ' + cita.body.fecha_fin);
  assert(cita.body.es_cita === 'si' && cita.body.meta.transporte_minutos === 30 && cita.body.meta.hora_cita === '16:00', 'Meta de transporte: ' + JSON.stringify(cita.body.meta));
  assert(cita.body.descripcion.includes('Hora de la cita: 4:00 p. m. · salida: 3:30 p. m. (30 min de transporte)'), 'Descripción: ' + cita.body.descripcion);
  assert(cita.body.ubicacion === (address || 'Manga, Cartagena') && cita.body.meta.lugar_cliente === undefined && JSON.stringify(cita.body.meta.inmuebles) === '["4501","4502"]' && cita.body.descripcion.includes('Inmuebles de la visita: #4501, #4502') && !cita.body.descripcion.includes('Inmueble: #'), 'Cita: ' + JSON.stringify(cita.body));
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 8000 }).catch(() => {});
  // Elaboración de contrato: evento interno, sin aviso al cliente.
  await page.goto(endpoint + '?tab=tarea');
  await page.evaluate(() => { const app = document.getElementById('scm-app'); const r = JSON.parse(app.getAttribute('data-scm-runtime')); r.calendarCategoryIds = ['3', '26', '31', '33', '12', '44']; app.setAttribute('data-scm-runtime', JSON.stringify(r)); });
  await page.locator('[data-commercial-calendar-task] [data-commercial-calendar-schedule]').click();
  await page.locator('[data-commercial-schedule-form]').waitFor();
  await page.locator('[name="id_categoria"]').selectOption('31');
  assert((await page.locator('.swal2-confirm').textContent()) === 'Crear evento', 'Contrato no dice Crear evento');
  assert((await page.locator('[data-form-category-hint]').textContent()).includes('no se le avisa al cliente'), 'Falta el aviso de evento interno');
  assert((await page.locator('[name="titulo"]').inputValue()).startsWith('Elaboracion de Contrato · Tarea #1'), 'Título del contrato');
  assert(await page.locator('[name="ubicacion"]').inputValue() !== '', 'El evento interno no trae la dirección de la tarea');
  await page.locator('[name="fecha"]').fill(tomorrow);
  await page.locator('[name="hora_inicio"]').fill('11:00');
  await page.locator('.swal2-confirm').click();
  await page.waitForFunction(() => !document.querySelector('[data-commercial-schedule-form]'));
  const contract = calls.filter(c => c.action === 'crear_evento').pop();
  assert(contract.body.es_cita === 'no' && contract.body.id_ticket === '1' && contract.body.meta.tipo === 'evento' && contract.body.meta.modulo === 'tarea', 'Contrato: ' + JSON.stringify(contract.body));
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 8000 }).catch(() => {});
  // Búsqueda de llaves: trae dónde están las llaves del inmueble.
  await page.goto(endpoint + '?tab=tarea');
  await page.evaluate(() => { const app = document.getElementById('scm-app'); const r = JSON.parse(app.getAttribute('data-scm-runtime')); r.calendarCategoryIds = ['3', '26', '31', '33', '12', '44']; app.setAttribute('data-scm-runtime', JSON.stringify(r)); });
  await page.locator('[data-commercial-calendar-task] [data-commercial-calendar-schedule]').click();
  await page.locator('[data-commercial-schedule-form]').waitFor();
  await page.locator('[name="id_categoria"]').selectOption('33');
  await page.locator('[data-form-category-hint]:has-text("Portería")').waitFor();
  assert((await page.locator('[name="titulo"]').inputValue()).startsWith('Búsqueda de llaves · Tarea #1') || (await page.locator('[name="titulo"]').inputValue()).startsWith('Manejo de Avisos y llaves'), 'Título llaves: ' + await page.locator('[name="titulo"]').inputValue());
  const desc = await page.evaluate(() => { const f = document.querySelector('[data-commercial-schedule-form]'); return f ? f.elements.descripcion.value : 'SIN FORMULARIO'; });
  assert(desc.includes('Llaves: Portería') && desc.includes('Contacto de llaves: Don José · 3001234567'), 'Descripción llaves: ' + desc);
  await page.locator('.swal2-close').click();
  // Desde la tarea, aun sin el permiso «crear eventos en horas pasadas»: la fecha no tiene mínimo y se crea ayer (la visita
  // se hizo y no alcanzó a agendarse) sin avisar al cliente.
  const y = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
  const yesterday = `${y.getFullYear()}-${pad(y.getMonth() + 1)}-${pad(y.getDate())}`;
  await page.goto(endpoint + '?tab=tarea');
  await page.evaluate(() => { const app = document.getElementById('scm-app'); const r = JSON.parse(app.getAttribute('data-scm-runtime')); r.calendarCategoryIds = ['3', '26', '31', '33', '12', '44']; r.config = Object.assign(r.config || {}, { calendar_can_create_past: false }); app.setAttribute('data-scm-runtime', JSON.stringify(r)); });
  await page.locator('[data-commercial-calendar-task] [data-commercial-calendar-schedule]').click();
  await page.locator('[data-commercial-schedule-form]').waitFor();
  assert((await page.locator('[name="fecha"]').getAttribute('min')) === null, 'Desde la tarea la fecha no debe tener mínimo');
  await page.locator('[name="id_categoria"]').selectOption('3');
  await page.locator('[name="fecha"]').fill(yesterday);
  await page.locator('[name="hora_inicio"]').fill('09:00');
  await page.locator('[name="ubicacion"]').fill('Oficina Manga');
  await page.locator('.swal2-confirm').click();
  await page.waitForFunction(() => !document.querySelector('[data-commercial-schedule-form]'));
  const pastEvent = calls.filter(c => c.action === 'crear_evento').pop();
  assert(pastEvent.body.fecha_inicio === yesterday + ' 09:00:00', 'Evento en el pasado: ' + pastEvent.body.fecha_inicio);
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 8000 }).catch(() => {});
  // Calendario: el detalle del evento ofrece Cancelar evento y abre el mismo popup.
  await page.goto(endpoint + '?tab=calendario&subtab=mine');
  await page.locator('[data-scm-calendar-view-mode="week"]').click();
  await page.locator('[data-scm-calendar-week-grid] .scm-calendar-time-event[data-event-id="501"]').click();
  await page.locator('.scm-calendar-event-detail-swal [data-scm-calendar-cancel-event]').click();
  await page.locator('[data-commercial-cancel-form]').waitFor();
  await page.locator('[name="motivo"]').fill('No se sabe si se reprograma');
  await page.locator('.swal2-confirm').click();
  await page.waitForFunction(() => !document.querySelector('[data-commercial-cancel-form]'));
  const fromCalendar = calls.filter(c => c.action === 'cancelar_evento').pop();
  assert(fromCalendar.body.motivo === 'No se sabe si se reprograma' && fromCalendar.body.id_evento === '501', 'Cancelar desde el calendario');
  // Lista del día: un evento pendiente se cancela desde su ícono.
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 8000 }).catch(() => {});
  await page.goto(endpoint + '?tab=calendario&subtab=mine');
  await page.locator('[data-scm-calendar-events] [data-scm-calendar-cancel-event][data-event-id="501"]').click();
  await page.locator('[data-commercial-cancel-form]').waitFor();
  await page.locator('[data-cancel-reason="El cliente no llegó"]').click();
  await page.locator('.swal2-confirm').click();
  await page.waitForFunction(() => !document.querySelector('[data-commercial-cancel-form]'));
  assert(calls.filter(c => c.action === 'cancelar_evento').pop().body.motivo === 'El cliente no llegó', 'Cancelar desde la lista del día');
  // Realizado: solo se ve y se abre su tarea; ni en la lista ni en el detalle se edita, traslada o cancela.
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 8000 }).catch(() => {});
  events[0].estado = 'Si';
  events[0].observacion = 'Visita con el cliente; pidió cotizar';
  await page.goto(endpoint + '?tab=calendario&subtab=mine');
  const doneRow = page.locator('[data-scm-calendar-events] article').filter({ has: page.locator('[data-event-id="501"]') }).first();
  await doneRow.waitFor();
  for (const action of ['complete', 'reschedule', 'edit', 'cancel']) {
    assert(!(await doneRow.locator(`[data-scm-calendar-${action}-event]`).count()), 'Un evento realizado ofrece ' + action + ' en la lista');
  }
  assert(await doneRow.locator('[data-scm-calendar-view-ticket]').count() === 1, 'Un evento realizado no ofrece Ver tarea');
  await page.locator('[data-scm-calendar-view-mode="week"]').click();
  await page.locator('[data-scm-calendar-week-grid] .scm-calendar-time-event[data-event-id="501"]').click();
  const doneDetail = page.locator('.scm-calendar-event-detail-swal .scm-evd');
  await doneDetail.waitFor();
  for (const action of ['complete', 'reschedule', 'edit', 'cancel']) {
    assert(!(await doneDetail.locator(`[data-scm-calendar-${action}-event]`).count()), 'El detalle de un evento realizado ofrece ' + action);
  }
  assert((await doneDetail.locator('[data-scm-calendar-view-ticket]').textContent()).includes('Ver tarea'), 'El detalle no ofrece Ver tarea');
  assert(!(await doneDetail.textContent()).includes('caso'), 'El detalle todavía habla de caso');
  assert((await doneDetail.locator('.scm-evd-note.is-done').textContent()).includes('pidió cotizar'), 'El detalle no muestra el resultado');
  if (process.env.SCM_SHOT) { await page.waitForTimeout(600); await page.screenshot({ path: process.env.SCM_SHOT }); }
  // Tarea de captación: la categoría que viene elegida es la de captación (no la cita con cliente).
  await page.goto(endpoint + '?tab=tarea');
  await page.evaluate(() => { const app = document.getElementById('scm-app'); const r = JSON.parse(app.getAttribute('data-scm-runtime')); r.calendarCategoryIds = ['3', '26', '31', '33', '12', '44']; app.setAttribute('data-scm-runtime', JSON.stringify(r)); document.querySelector('[data-commercial-calendar-task]').setAttribute('data-tema', 'Captacion'); });
  await page.locator('[data-commercial-calendar-task] [data-commercial-calendar-schedule]').click();
  await page.locator('[data-commercial-schedule-form]').waitFor();
  assert(await page.locator('[name="id_categoria"]').inputValue() === '26', 'En captación no viene elegida la categoría de captación');
  assert((await page.locator('[name="titulo"]').inputValue()).startsWith('Captación · Tarea #1'), 'Título de captación: ' + await page.locator('[name="titulo"]').inputValue());
  await page.locator('.swal2-close').click();
  assert(errors.length === 0, 'Errores: ' + errors.join(' | '));
  console.log('OK tarea: categorías, transporte, llaves, pendientes, hora pasada y cancelar');
  await browser.close();
})().catch(async e => { console.error(e); process.exit(1); });
