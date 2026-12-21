// Calendario comercial con base SQLite aislada (tests/Fixtures/commercial-calendar.php) y public/calendar-api.php
// simulada. Servir el repositorio en 127.0.0.1:8769 y ejecutar:
//   node tools/check-commercial-calendar.cjs RUTA_A_NODE_MODULES
const path = require('path');
const { chromium } = require(process.argv[2] ? path.join(process.argv[2], 'playwright') : 'playwright');
const endpoint = 'http://127.0.0.1:8769/tests/Fixtures/commercial-calendar.php';
let browser;

const pad = n => String(n).padStart(2, '0');
const now = new Date();
const today = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
const categories = [
  { id: 3, nombre: 'Cita con cliente', color: '#2563eb' },
  { id: 26, nombre: 'Captación', color: '#16a34a' },
  { id: 40, nombre: 'Avalúo', color: '#f59e0b' },
  { id: 12, nombre: 'Preventiva', color: '#7c3aed' },
];
let overdue = [{ id: 77, titulo: 'Visita sin cerrar', fecha_inicio: '2026-10-20 10:00:00', fecha_fin: '2026-10-20 11:00:00', id_ticket: '1', id_empleado: '999' }];
let toClose = [];
const events = [
  { id: 501, tipo_item: 'evento', titulo: 'Visita apartamento Manga', fecha_inicio: `${today} 09:00:00`, fecha_fin: `${today} 10:00:00`, id_empleado: '999', id_categoria: 3, categoria: 'Cita con cliente', color: '#2563eb', estado: 'No', ubicacion: 'Manga calle 25', id_ticket: '1' },
  { id: 502, tipo_item: 'recordatorio', titulo: 'Llamar propietario', fecha_inicio: `${today} 11:00:00`, fecha_fin: `${today} 11:00:00`, recordatorio_at: `${today} 11:00:00`, id_empleado: '999', id_categoria: 26, categoria: 'Captación', color: '#16a34a', estado: 'pendiente' },
];

function assert(condition, message) {
  if (!condition) throw new Error(message);
}

// Configuración no se cierra al guardar: se cierra con la X.
async function closeConfig(page) {
  await page.locator('.scm-config-popup .swal2-close').click();
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});
}

async function closeSwal(page) {
  await page.locator('.swal2-confirm').click().catch(() => {});
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});
}

(async () => {
  browser = await chromium.launch({ headless: true, channel: process.env.SCM_BROWSER_CHANNEL || 'msedge' });
  const page = await browser.newPage({ viewport: { width: 1440, height: 950 } });
  const errors = [];
  const calls = [];
  page.on('pageerror', error => errors.push(error.message));
  const acceptDialogs = dialog => dialog.accept();
  page.on('dialog', acceptDialogs);
  const external = [];
  page.on('request', request => { if (/calendario-actividades|calendar-skc\.netlify/.test(request.url())) external.push(request.url()); });
  await page.route('**/calendar-api.php**', route => {
    const action = new URL(route.request().url()).searchParams.get('action');
    if (route.request().method() === 'POST') assert(route.request().headers()['x-scm-nonce'] === 'fixture', 'La API del calendario no recibe el nonce: ' + action);
    let body = {};
    try { body = route.request().postDataJSON() || {}; } catch (error) { body = {}; }
    calls.push({ action, body });
    const data = {
      listar_categorias: categories,
      listar_items_calendario: events,
      filtrar_eventos_admin: events,
      filtrar_eventos: events.filter(row => String(row.id_ticket || '') === String(body.id_ticket || '')),
      listar_pendientes_vencidos: overdue,
      listar_por_cerrar: toClose,
      crear_evento: { id: 900, google_pendiente: false },
      crear_item_calendario: { id: 901, aviso_programado: true, google_pendiente: false },
      crear_recordatorios: { creados: 3, aviso_programado: true },
      obtener_tickets_funcionario: [{ _ID: '1', id_ticket: '1', solicitante: 'Laura Gómez', direccion: 'Calle 25 #20-10', estado_comercial: 'Contactado' }],
      preparar_reporte_comercial: Number(body.id_evento) === 501 ? { habilitado: true, tipos_permitidos: ['Visita', 'Otras actividades'], tipo_predeterminado: 'Visita', inmueble_obligatorio: true, valor_transporte: 4000, valor_maximo: 8000, zonas: [{ id: 'z0000abcd', nombre: 'Mamonal', valor: 12000 }], inmuebles: [{ id: '4501', codigo: '4501', titulo: 'Apartamento Manga', direccion: 'Calle 25', id_cotizacion: '9', barrio: 'Mamonal', zona: 'z0000abcd' }, { id: '4502', codigo: '4502', titulo: 'Local Bocagrande', direccion: 'Carrera 1', id_cotizacion: '', barrio: 'Bocagrande', zona: '' }], tareas: [{ id: '77', solicitante: 'Laura Gómez', direccion: 'Calle 30' }] } : { habilitado: false },
      inmuebles_tarea_reporte: [{ id: '4600', codigo: '4600', titulo: 'Casa Crespo', direccion: 'Calle 70', id_cotizacion: '', barrio: 'Crespo', zona: '' }],
      cambiar_estado: { google_pendiente: false },
    }[action] ?? [];
    return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, message: 'OK', data }) });
  });

  await page.goto(endpoint + '?tab=calendario&subtab=mine');
  await page.locator('[data-scm-calendar-panel][data-scm-calendar-init="1"]').waitFor();
  await page.waitForFunction(() => document.querySelector('[data-scm-calendar-total]').textContent === '2');
  assert(!(await page.locator('[name="item_type"][value="tarea"]').count()), 'Sigue la capa de tareas que el calendario ya no soporta');
  assert(await page.locator('[data-scm-calendar-events] [data-scm-calendar-edit-event]').count() === 1, 'El evento del día no ofrece Editar');

  // Configuración → Calendario comercial: solo las categorías habilitadas se ofrecen al crear.
  const addDays = await page.locator('[data-scm-calendar-add-day]').evaluateAll(nodes => nodes.map(node => node.getAttribute('data-scm-calendar-add-day')));
  const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
  const yesterdayKey = `${yesterday.getFullYear()}-${pad(yesterday.getMonth() + 1)}-${pad(yesterday.getDate())}`;
  assert(addDays.length > 0 && addDays.every(key => key >= yesterdayKey), 'El mes ofrece crear en días ya pasados');
  assert(!(await page.locator('[data-scm-calendar-configure-categories]').count()), 'La configuración no debe quedar como botón dentro del panel');
  await page.locator('#commercial-config-trigger').click();
  assert(await page.locator('[data-commercial-config-action]').count() === 6, 'El menú Configuración debe tener 6 entradas agrupadas');
  assert(!(await page.locator('[data-commercial-config-action="llamadas"], [data-commercial-config-action="reportes"]').count()), 'Llamadas y Reportes ya no se configuran');
  await page.locator('[data-commercial-config-action="actividades"]').click();
  await page.locator('[data-config-form] [data-category-row] [data-field="panel"]').first().waitFor();
  assert(await page.locator('[data-category-row][data-id="3"] [data-category-remove]').count() === 0, 'Una categoría con eventos se puede eliminar');
  assert(await page.locator('[data-category-row][data-id="12"] [data-category-remove]').count() === 1, 'Una categoría sin eventos no ofrece Eliminar');
  // Notificar a: cada categoría despliega los funcionarios activos que reciben copia de sus avisos.
  await page.locator('[data-category-row][data-id="3"] [data-category-notify-toggle]').click();
  const notifyRow = page.locator('[data-category-row][data-id="3"] + [data-category-notify-row]');
  assert(await notifyRow.isVisible(), 'Notificar a no despliega los funcionarios');
  await notifyRow.locator('[data-category-notify]').first().check();
  assert(/1 funcionario/.test(await page.locator('[data-category-row][data-id="3"] [data-category-notify-count]').textContent()), 'El conteo de Notificar a no se actualiza');
  await page.locator('[data-category-add]').click();
  const newCategory = page.locator('[data-category-rows] [data-category-row]').last();
  await newCategory.locator('[data-field="nombre"]').fill('Feria inmobiliaria');
  const categorySave = page.waitForResponse(response => response.request().method() === 'POST' && (response.request().postData() || '').includes('commercial_settings_save'));
  // Panel de cada categoría: comercial y ambos se usan aquí; inmobiliario, solo en el panel administrativo.
  for (const select of await page.locator('[data-category-row] [data-field="panel"]').all()) await select.selectOption('inmobiliario');
  await page.locator('[data-category-row][data-id="3"] [data-field="panel"]').selectOption('comercial');
  await page.locator('[data-category-row][data-id="26"] [data-field="panel"]').selectOption('ambos');
  await newCategory.locator('[data-field="panel"]').selectOption('ambos');
  // Cobra transporte: cada categoría dice si pide reporte comercial y si exige inmueble para cobrar.
  assert(await page.locator('[data-category-row][data-id="3"] [data-field="cobro"]').inputValue() === 'inmueble', 'La categoría 3 no arranca cobrando con inmueble (regla de siempre)');
  assert(await newCategory.locator('[data-field="cobro"]').inputValue() === 'no', 'Una categoría nueva no debe cobrar transporte de entrada');
  await page.locator('[data-category-row][data-id="26"] [data-field="cobro"]').selectOption('reporte');
  await page.locator('.swal2-confirm').click();
  assert(/"id":"3"[^}]*"notificar":\["[^"]+"\]/.test((await categorySave).request().postData() || ''), 'No se envía Notificar a de la categoría');
  assert(/"id":"3"[^}]*"panel":"comercial"/.test((await categorySave).request().postData() || ''), 'No se envía el panel de la categoría');
  assert(/"id":"26"[^}]*"cobro":"reporte"/.test((await categorySave).request().postData() || ''), 'No se envía si la categoría cobra transporte');
  assert(((((await (await categorySave).json()).data.settings || {}).calendario || {}).categories || []).some(row => String(row.id) === '26' && row.cobro === 'reporte'), 'No quedó guardado si la categoría cobra transporte');
  const savedCategories = ((await (await categorySave).json()).data.settings || {}).calendario || {};
  assert((savedCategories.categories || []).some(row => row.nombre === 'Feria inmobiliaria'), 'La categoría nueva no quedó guardada');
  assert((savedCategories.category_ids || []).length === 3, 'La categoría nueva no quedó habilitada para comercial');
  await page.locator('[data-config-status]:has-text("Configuración del calendario comercial guardada")').waitFor();
  await closeConfig(page);
  const configSaves = calls.length;

  // Las demás secciones cargan y guardan desde su pestaña dentro del grupo.
  for (const [group, section, message] of [['actividades', 'tiempos', 'Tiempos de atención de tareas guardados'], ['actividades', 'seguimiento', 'Alertas de seguimiento guardadas'], ['promocion', 'plan_mercadeo', 'Plan de Mercadeo guardado'], ['inmuebles', 'avisos', 'Plazos y valores de avisos guardados'], ['inmuebles', 'actualizaciones', 'Plazos de actualización de inmuebles guardados'], ['inmuebles', 'destacados', 'Cupos de destacados guardados']]) {
    await page.locator('#commercial-config-trigger').click();
    await page.locator(`[data-commercial-config-action="${group}"]`).click();
    await page.locator(`[data-config-tab="${section}"]`).click();
    await page.locator(`[data-config-pane="${section}"] [data-config-form] input`).first().waitFor();
    if (section === 'seguimiento') {
      const text = await page.locator('[data-config-pane="seguimiento"]').innerText();
      assert(text.includes('Venta') && text.includes('Primera propuesta') && await page.locator('[name="plazo:estancamiento:1:venta"]').inputValue() === '1920', 'Faltan los plazos de venta');
      await page.screenshot({ path: 'output/config-seguimiento.png', fullPage: false });
    }
    if (section === 'plan_mercadeo') {
      assert(await page.locator('[data-plan-row]').count() === 14, 'El plan empieza con 001 a 014');
      const needs = page.locator('[data-plan-needs]');
      assert((await needs.innerText()).includes('2 clientes'), 'Las dos tareas que buscan lo mismo van juntas');
      await page.screenshot({ path: 'output/config-necesidades.png', fullPage: false });
      await needs.locator('[data-need-add]').first().click();
      // La base de esta página vive en memoria por pedido: que se guarde lo cubre DemandNeedsTest; aquí, que avisa sin cerrar la ventana.
      await page.locator('[data-config-status-text]:has-text("015")').waitFor();
      assert(await page.locator('[data-config-pane="plan_mercadeo"] [data-plan-row]').count() > 0, 'La ventana sigue abierta con el plan');
      const before = await page.locator('[data-plan-row]').count();
      await page.locator('[data-plan-add]').click();
      assert(await page.locator('[data-plan-row]').count() === before + 1, 'Agregar número suma una fila');
      await page.locator('[data-plan-row]').last().locator('[data-plan-code]').fill('099');
      await page.screenshot({ path: 'output/config-plan-mercadeo.png', fullPage: false });
    }
    await page.locator('.swal2-confirm').click();
    await page.locator(`[data-config-status]:has-text("${message}")`).waitFor();
    assert(await page.locator(`[data-config-pane="${section}"]`).isVisible(), `Guardar cerró el popup de ${section}`);
    await closeConfig(page);
  }

  // Configuración → Actividades → Transporte por zona: agregar una zona lejana con su valor por trayecto.
  await page.locator('#commercial-config-trigger').click();
  await page.locator('[data-commercial-config-action="actividades"]').click();
  await page.locator('[data-config-tab="transporte_zonas"]').click();
  await page.locator('[data-config-pane="transporte_zonas"] [data-zone-add]').click();
  const zoneRow = page.locator('[data-zone-rows] [data-zone-row]').last();
  await zoneRow.locator('[data-field="nombre"]').fill('Zona prueba ' + Date.now());
  await zoneRow.locator('[data-field="valor"]').fill('15000');
  // Los barrios salen de Ubicaciones (selección múltiple con burbujas).
  const barrio = await zoneRow.locator('[data-field="barrios"]').evaluate(select => {
    const option = select.options[0];
    if (!option) return '';
    option.selected = true;
    select.dispatchEvent(new Event('change', { bubbles: true }));
    return option.textContent;
  });
  assert(barrio, 'La zona no ofrece los barrios de Ubicaciones');
  await zoneRow.locator('.scm-ms-chips', { hasText: barrio }).waitFor();
  assert((await zoneRow.locator('[data-zone-round]').textContent()).includes('$30.000'), 'No calcula ida y vuelta de la zona');
  assert((await zoneRow.locator('[data-zone-count]').textContent()).trim() === '1 barrio', 'No cuenta los barrios de la zona');
  assert(await page.locator('[data-zone-empty]').isHidden(), 'Sigue el aviso de sin zonas con una zona agregada');
  // La lista de barrios se ve completa dentro del modal (se abre hacia arriba si abajo no cabe).
  // El popup no queda corrido: si algo lo desplaza, vuelve arriba con la X y los botones a la vista.
  await page.evaluate(() => { Swal.getPopup().scrollTop = 300; });
  await page.waitForFunction(() => Swal.getPopup().scrollTop === 0);
  await zoneRow.locator('.scm-ms-input').click();
  await zoneRow.locator('.scm-ms-list').waitFor();
  const clipped = await zoneRow.locator('.scm-ms-list').evaluate(list => {
    const box = list.getBoundingClientRect();
    const scroller = list.closest('.swal2-html-container') || document.documentElement;
    const area = scroller.getBoundingClientRect();
    return box.top < area.top - 1 || box.bottom > area.bottom + 1;
  });
  assert(!clipped, 'La lista de barrios queda cortada por el modal');
  await zoneRow.locator('.scm-ms-input').press('Escape');
  assert(await page.locator('.scm-config-popup').isVisible(), 'Esc en la lista de barrios cerró la configuración');
  // Cambios sin guardar: se marcan junto a los botones y la X pregunta antes de descartarlos.
  assert(await page.locator('[data-config-dirty]').isVisible(), 'No marca los cambios sin guardar');
  page.off('dialog', acceptDialogs);
  page.once('dialog', dialog => dialog.dismiss());
  await page.locator('.scm-config-popup .swal2-close').click();
  page.on('dialog', acceptDialogs);
  assert(await page.locator('.scm-config-popup').isVisible(), 'La X cerró sin preguntar por los cambios sin guardar');
  await page.locator('.swal2-confirm').click();
  await page.locator('[data-config-status]:has-text("Zonas lejanas guardadas")').waitFor();
  assert(await page.locator('[data-config-dirty]').isHidden(), 'Sigue marcando cambios sin guardar después de guardar');
  assert((await page.locator('.swal2-confirm').textContent()).trim() === 'Guardar', 'El botón no vuelve a Guardar');
  await closeConfig(page);

  // Configuración → Inmuebles → Ubicaciones: lista con píldoras, editor dentro del popup y guardado sin botón Guardar.
  await page.locator('#commercial-config-trigger').click();
  await page.locator('[data-commercial-config-action="inmuebles"]').click();
  await page.locator('[data-config-tab="ubicaciones"]').click();
  await page.locator('[data-ubi-root] [data-ubi-tab="barrios"]').waitFor();
  assert(await page.locator('[data-ubi-root] [data-ubi-edit]').count() === 2, 'Ubicaciones debe listar los barrios');
  assert(!(await page.locator('.swal2-confirm').isVisible()), 'Ubicaciones no lleva botón Guardar');
  await page.locator('[data-ubi-root] [data-ubi-search]').fill('cres');
  assert(await page.locator('[data-ubi-root] [data-ubi-edit]').count() === 1, 'El buscador de barrios no filtra');
  await page.locator('[data-ubi-root] [data-ubi-new]').click();
  await page.locator('[data-ubi-form] [name="barrio"]').fill('El Cabrero');
  await page.locator('[data-ubi-form] [name="ciudad_id"]').selectOption({ label: 'Cartagena · Bolívar, Colombia' });
  await page.locator('[data-ubi-form] [name="ruta_asignada"]').selectOption('2');
  const ubiSaved = page.waitForResponse(response => (response.request().postData() || '').includes('ubicaciones') && (response.request().postData() || '').includes('commercial_settings_save'));
  await page.locator('[data-ubi-form] button[type=submit]').click();
  const ubiData = ((await (await ubiSaved).json()).data.settings || {}).ubicaciones || {};
  assert((ubiData.barrios || []).some(row => row.barrio === 'El Cabrero' && row.ruta_asignada === '2' && row.ciudad === 'Cartagena'), 'No se creó el barrio: ' + JSON.stringify(ubiData.barrios));
  await page.locator('[data-ubi-root] [data-ubi-flash]:has-text("Barrio El Cabrero creado")').waitFor();
  await page.locator('[data-ubi-root] [data-ubi-tab="rutas"]').click();
  await page.locator('[data-ubi-root] [data-ubi-unassign]').first().click();
  await page.locator('[data-ubi-root] [data-ubi-confirm-go]').waitFor();
  await page.locator('.swal2-cancel').click();
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});

  // Configuración → Generador UTM: solo las campañas (el medio sale de Configuración → Medios); el servidor normaliza y
  // quita repetidos.
  await page.locator('#commercial-config-trigger').click();
  await page.locator('[data-commercial-config-action="herramientas"]').click();
  await page.locator('[data-config-tab="utm"]').click();
  await page.locator('[data-utm-list="campanas"]').waitFor();
  assert(!(await page.locator('[data-utm-list="medios"], [data-utm-list="fuentes"]').count()), 'El catálogo UTM sigue mostrando medios o fuentes');
  await page.locator('[data-utm-list="campanas"] [data-utm-add-row]').click();
  await page.locator('[data-utm-list="campanas"] tbody [data-utm-row] [data-field="label"]').last().fill('Feria Vivienda 2026');
  await page.locator('[data-utm-list="campanas"] [data-utm-add-row]').click();
  await page.locator('[data-utm-list="campanas"] tbody [data-utm-row] [data-field="label"]').last().fill('Feria vivienda 2026');
  // La base del fixture vive en memoria por petición: lo guardado se revisa en la respuesta (settings recargados).
  const utmSaved = page.waitForResponse(response => response.request().method() === 'POST' && (response.request().postData() || '').includes('commercial_settings_save'));
  await page.locator('.swal2-confirm').click();
  const utmSettings = ((await (await utmSaved).json()).data.settings || {}).utm || {};
  assert(JSON.stringify(utmSettings) === JSON.stringify({ campanas: [{ label: 'Feria Vivienda 2026', value: 'feria_vivienda_2026' }] }), 'El catálogo UTM no normalizó la campaña: ' + JSON.stringify(utmSettings));
  await page.locator('[data-config-status]:has-text("Campañas del generador UTM guardadas")').waitFor();
  await closeConfig(page);

  // Configuración → Medios sin la tabla instalada: muestra la lista inicial, avisa el paso de sistemas y no se edita.
  await page.locator('#commercial-config-trigger').click();
  await page.locator('[data-commercial-config-action="promocion"]').click();
  await page.locator('[data-medios-root] [data-medios-not-ready]').waitFor();
  assert(await page.locator('[data-medios-root] [data-medio-row]').count() >= 42, 'Falta la lista inicial de medios');
  assert(!(await page.locator('[data-medios-root] [data-medios-add], [data-medios-root] [data-medios-action]').count()), 'Sin instalar no se debe poder editar la lista');
  assert(!(await page.locator('.swal2-confirm').isVisible()), 'Medios no lleva botón Guardar');
  await page.locator('.swal2-cancel').click();
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});
  assert(configSaves > 0, 'No se consultaron las categorías del calendario');
  await page.locator('[data-scm-calendar-open-create][data-calendar-mode="single"]:not([data-calendar-kind])').first().click();
  await page.locator('.scm-calendar-create-form').waitFor();
  assert(await page.locator('.scm-cal-form [name="hora_inicio"]').inputValue() === '', 'La hora no debe venir llena: la coloca la persona');
  assert(await page.locator('.scm-cal-form [name="hora_inicio"]').evaluate(input => input.required), 'La hora debe ser obligatoria');
  assert(!(await page.locator('[data-commercial-schedule-agenda]').textContent()).trim(), 'Sin hora no se debe mostrar disponibilidad');
  const createCategories =await page.locator('.scm-calendar-create-form [name="id_categoria"] option').allTextContents();
  assert(createCategories.join('|') === 'Selecciona categoría|Cita con cliente|Captación', 'El popup de crear no respeta las categorías comerciales: ' + createCategories.join(', '));
  // Formulario corto: un solo paso, con lo opcional recogido.
  assert(await page.locator('.scm-cal-kinds input').count() === 2, 'Crear desde el calendario solo debe ofrecer evento y recordatorio');
  assert(await page.locator('[data-commercial-schedule-form] [name="id_empleado"]').getAttribute('type') === 'hidden', 'Mi calendario no debe pedir funcionario');
  assert(!(await page.locator('.scm-calendar-availability-panel').count()), 'Sigue el panel lateral del formulario anterior');
  assert(!(await page.locator('[name="sincronizar_google"]').count()) && !/google/i.test(await page.locator('.scm-calendar-create-shell').textContent()), 'El formulario sigue ofreciendo Google Calendar');
  assert(await page.locator('.scm-cal-form [name="descripcion"]').isVisible() && await page.locator('.scm-cal-form [name="repetir"]').isVisible(), 'Más opciones debe verse siempre en el evento');
  await page.locator('[data-commercial-schedule-form] [name="id_categoria"]').selectOption('26');
  assert(await page.locator('[name="titulo"]').inputValue() === 'Captación', 'El título no se completa con la categoría');
  await page.locator('[data-form-place="Oficina Manga"]').click();
  assert(await page.locator('[name="ubicacion"]').inputValue() === 'Oficina Manga', 'El acceso rápido de oficina no llena la ubicación');
  // Ancho: el formulario usa todo el popup y la categoría no se recorta.
  assert((await page.locator('.scm-cal-swal').boundingBox()).width >= 840, 'El formulario no tomó el ancho nuevo');
  assert((await page.locator('.scm-cal-form [name="id_categoria"]').boundingBox()).width >= 300, 'La categoría sigue angosta');
  const alignedTop = async selector => Math.round((await page.locator(selector).boundingBox()).y);
  assert(await alignedTop('.scm-cal-form [name="ubicacion"]') === await alignedTop('[data-ticket-search]'), 'Ubicación y Tarea relacionada no quedan alineadas');
  assert(await page.locator('.scm-cal-kinds label:has-text("Recordatorio") span').evaluate(node => node.scrollWidth <= node.clientWidth), 'Se parte el texto del selector de tipo');
  assert(!(await page.locator('[name="aviso_minutos_antes"]').isVisible()), 'Un evento no debe ofrecer Avisar: el aviso es del recordatorio');
  // Tarea relacionada con buscador.
  const ticketSearch = page.locator('[data-ticket-search]');
  await page.waitForFunction(() => document.querySelector('[data-ticket-search]').placeholder.startsWith('Buscar'));
  await ticketSearch.fill('gomez zzz');
  assert((await page.locator('[data-ticket-list]').textContent()).includes('Sin resultados'), 'El buscador de tareas no filtra');
  await ticketSearch.fill('laura gomez');
  await page.locator('[data-ticket-list] [role="option"]').first().click();
  assert(await page.locator('[name="id_ticket"]').inputValue() === '1' && (await ticketSearch.inputValue()).includes('Laura Gómez'), 'El buscador no selecciona la tarea');
  assert(await page.locator('[data-form-status]').evaluate(node => !node.hidden), 'Al elegir tarea debe habilitarse su estado comercial');
  await page.locator('[data-ticket-clear]').click();
  assert(await page.locator('[name="id_ticket"]').inputValue() === '', 'No se puede quitar la tarea elegida');
  await page.locator('.scm-cal-kinds label:has-text("Recordatorio")').click();
  assert(!(await page.locator('[name="ubicacion"]').isVisible()) && !(await page.locator('[name="duracion"]').isVisible()) && await page.locator('[name="aviso_minutos_antes"]').isVisible(), 'El recordatorio no adapta sus campos');
  assert(await page.locator('.scm-cal-form [name="descripcion"]').isVisible() && await page.locator('.scm-cal-form [name="repetir"]').isVisible(), 'Más opciones debe verse siempre en el recordatorio');
  await page.locator('.scm-cal-kinds label:has-text("Evento")').click();
  await page.setViewportSize({ width: 390, height: 800 });
  assert(await page.evaluate(() => { const form = document.querySelector('.scm-cal-form'); return form.scrollWidth <= form.clientWidth + 1; }), 'El formulario se desborda en móvil');
  await page.setViewportSize({ width: 1440, height: 950 });
  assert(!(await page.locator('.scm-calendar-create-shell').textContent()).includes('&'), 'El popup de crear muestra entidades HTML');
  await page.locator('.swal2-cancel').click();
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});

  // Un recordatorio también se repite: se crea uno por fecha.
  await page.locator('[data-scm-calendar-open-create][data-calendar-mode="single"]:not([data-calendar-kind])').first().click();
  await page.locator('.scm-calendar-create-form').waitFor();
  await page.locator('.scm-cal-kinds label:has-text("Recordatorio")').click();
  await page.locator('.scm-cal-form [name="id_categoria"]').selectOption('26');
  await page.locator('.scm-cal-form [name="titulo"]').fill('Llamar cada día');
  const repeatEnd = new Date(await page.locator('.scm-cal-form [name="fecha"]').inputValue() + 'T00:00:00');
  repeatEnd.setDate(repeatEnd.getDate() + 2);
  await page.locator('.scm-cal-form [name="repetir"]').selectOption('diario');
  await page.locator('.scm-cal-form [name="repetir_hasta"]').fill(`${repeatEnd.getFullYear()}-${pad(repeatEnd.getMonth() + 1)}-${pad(repeatEnd.getDate())}`);
  // Más de una hora atrás no se crea (de madrugada aún no hay hora suficiente para probarlo).
  if (new Date().getHours() >= 2) {
    await page.locator('.scm-cal-form [name="hora_inicio"]').fill('00:00');
    await page.locator('.swal2-confirm').click();
    await page.locator('.swal2-validation-message:has-text("una hora antes")').waitFor();
    assert(!calls.some(call => call.action === 'crear_recordatorios'), 'Se creó un recordatorio de hace más de una hora');
  }
  const clock = new Date();
  await page.locator('.scm-cal-form [name="hora_inicio"]').fill(`${pad(clock.getHours())}:${pad(clock.getMinutes())}`);
  await page.locator('.swal2-confirm').click();
  await page.waitForFunction(() => !document.querySelector('[data-commercial-schedule-form]'));
  const repeatedReminder = calls.filter(call => call.action === 'crear_recordatorios').pop();
  assert(repeatedReminder && repeatedReminder.body.fechas.length === 3 && repeatedReminder.body.titulo === 'Llamar cada día', 'El recordatorio no se repite por fecha');
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});

  // Vencimientos comerciales calculados en el servidor.
  await page.goto(endpoint + '?tab=calendario&subtab=due');
  await page.waitForFunction(() => Number(document.querySelector('[data-scm-calendar-total]').textContent) > 0);
  const dueText = await page.locator('[data-scm-calendar-grid]').textContent();
  assert(dueText.includes('Tarea #2') && dueText.includes('Seguimiento tarea #1'), 'Faltan los vencimientos de tareas y seguimientos');
  // Lo que venció antes del mes visible va en Atrasados, no en la grilla.
  assert((await page.locator('[data-scm-calendar-backlog]').textContent()).includes('Tarea #1'), 'Faltan las tareas atrasadas');
  assert(await page.locator('[data-scm-calendar-due-type-filter] [name="due_type"]').count() === 7, 'Faltan tipos de vencimiento comercial');

  // Filtro por funcionario: el administrador ve todo el equipo y puede acotar a un funcionario.
  const dueEmployee = page.locator('[data-scm-calendar-due-employee]');
  assert(await dueEmployee.count() === 1, 'Vencimientos no ofrece el filtro por funcionario');
  const dueEmployeeId = await dueEmployee.locator('option').nth(1).getAttribute('value');
  const dueRequest = page.waitForRequest(request => request.method() === 'POST' && (request.postData() || '').includes('commercial_calendar_due') && (request.postData() || '').includes(`name="id_empleado"\r\n\r\n${dueEmployeeId}`));
  await dueEmployee.selectOption(dueEmployeeId);
  await dueRequest;
  await page.locator('[data-scm-calendar-spinner].active').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});
  await dueEmployee.selectOption('');
  await page.waitForFunction(() => Number(document.querySelector('[data-scm-calendar-total]').textContent) > 0);

  // Semana y día estilo Google Calendar: los vencimientos sin hora van en "Todo el día" y abren su propio detalle.
  await page.locator('[data-scm-calendar-view-mode="week"]').click();
  await page.locator('[data-scm-calendar-week-grid] .scm-calendar-allday-cell').first().waitFor();
  assert(await page.locator('[data-scm-calendar-week-grid] .scm-calendar-allday-chip, [data-scm-calendar-week-grid] .scm-calendar-allday-more').count() > 0, 'La semana no muestra los vencimientos en la franja Todo el día');
  const tallDue = await page.locator('[data-scm-calendar-week-grid] .scm-calendar-time-event').evaluateAll(nodes => nodes.filter(node => node.getBoundingClientRect().height > 200).length);
  assert(tallDue === 0, 'Siguen apareciendo vencimientos como bloques de 08:00 a 18:00');
  const firstChip = page.locator('[data-scm-calendar-week-grid] .scm-calendar-allday-chip').first();
  const chipTitle = (await firstChip.textContent()).trim();
  await firstChip.click();
  await page.locator('[data-scm-calendar-due-popover]').waitFor();
  assert((await page.locator('[data-scm-calendar-due-popover]').textContent()).includes(chipTitle), 'El detalle no corresponde al vencimiento pulsado');
  assert(!(await page.locator('.swal2-container').count()), 'El vencimiento abre el detalle de evento');
  await page.keyboard.press('Escape');
  await page.locator('[data-scm-calendar-week-grid] [data-scm-calendar-open-day]').first().click();
  await page.locator('[data-scm-calendar-week-grid].scm-calendar-time-grid--day').waitFor();
  assert(await page.locator('[data-scm-calendar-view-mode="day"]').getAttribute('aria-pressed') === 'true', 'Clic en el día no abre la vista diaria');

  await page.goto(endpoint + '?tab=calendario&subtab=mine');
  await page.waitForFunction(() => document.querySelector('[data-scm-calendar-total]').textContent === '2');
  await page.locator('[data-scm-calendar-view-mode="week"]').click();
  const weekEvent = page.locator('[data-scm-calendar-week-grid] .scm-calendar-time-event[data-event-id="501"]');
  await weekEvent.waitFor();
  const eventBox = await weekEvent.boundingBox();
  assert(eventBox && eventBox.height > 40 && eventBox.height < 60, 'El evento de una hora no ocupa una hora en la semana');
  await weekEvent.click();
  await page.locator('.scm-calendar-event-detail-swal').waitFor();
  assert((await page.locator('.scm-calendar-event-detail-swal').textContent()).includes('Visita apartamento Manga'), 'El clic en la semana abre otro evento');
  await page.locator('.scm-calendar-event-detail-swal [data-scm-calendar-close]').first().click();
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});

  // Semana y día: lo que quedó más de una hora atrás no abre la creación; lo que viene sí.
  const assertSlotLimits = async () => {
    const pastSlots = page.locator('[data-scm-calendar-week-grid] [data-scm-calendar-week-slot].is-past');
    if (await pastSlots.count()) {
      const pastSlot = pastSlots.last();
      await pastSlot.scrollIntoViewIfNeeded();
      await pastSlot.click();
      assert(!(await page.locator('.scm-calendar-week-quick-popover').count()), 'Un horario pasado abre la creación');
      await page.locator('.swal2-title:has-text("Horario no disponible")').waitFor();
      assert(await page.locator('.swal2-icon-warning').isVisible(), 'El aviso de horario pasado no se muestra como advertencia');
      await page.locator('.swal2-confirm').click();
      await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});
    }
    const openSlot = page.locator('[data-scm-calendar-week-grid] [data-scm-calendar-week-slot]:not(.is-past)').last();
    await openSlot.scrollIntoViewIfNeeded();
    await openSlot.click();
    await page.locator('.scm-calendar-week-quick-popover').waitFor();
    await page.locator('.scm-calendar-week-quick-popover [data-week-quick-close]').click();
  };
  await assertSlotLimits();
  await page.locator('[data-scm-calendar-view-mode="day"]').click();
  await page.locator('[data-scm-calendar-week-grid].scm-calendar-time-grid--day').waitFor();
  await assertSlotLimits();

  // Agendar desde la tarea: solo cita, en la agenda del asignado, sin tocar los estados de la tarea.
  await page.goto(endpoint + '?tab=tarea');
  await page.locator('[data-commercial-calendar-task] [data-commercial-calendar-agenda]').click();
  // Ver agenda: semana del calendario propio; quien es el asignado no ve otra pestaña.
  await page.locator('.scm-task-agenda [data-agenda-title]:has-text("Mi calendario")').waitFor();
  await page.locator('.scm-task-agenda-week .scm-task-agenda-chip.is-task').first().waitFor();
  assert(await page.locator('.scm-task-agenda-day').count() === 7, 'Ver agenda no muestra la semana');
  assert(!(await page.locator('[data-agenda-owner]').count()), 'Quien es el asignado no necesita pestañas de calendario');
  const agendaCall = calls.filter(call => call.action === 'filtrar_eventos_admin').pop();
  assert(agendaCall && agendaCall.body.id_empleado === '999', 'Ver agenda no consulta el calendario propio');
  assert(!(await page.locator('[data-fixture-task] a:has-text("Ver en portal")').count()), 'La tarea sigue mostrando Ver en portal');
  // Clic en un evento: su detalle en la misma ventana y vuelta a la semana.
  await page.locator('.scm-task-agenda-chip.is-task').first().click();
  await page.locator('.scm-task-agenda-detail h4:has-text("Visita apartamento Manga")').waitFor();
  const detailText = await page.locator('.scm-task-agenda-detail').textContent();
  assert(detailText.includes('Manga calle 25') && detailText.includes('Esta tarea') && detailText.includes('09:00 – 10:00'), 'El detalle del evento no muestra hora, ubicación y tarea: ' + detailText);
  assert(await page.locator('[data-agenda-week]').isHidden(), 'El detalle no reemplaza la semana');
  // Marcar realizado desde el detalle: el evento exige reporte (transporte e inmueble); al cancelar vuelve a la agenda.
  await page.locator('.scm-task-agenda-detail [data-agenda-complete="501"]').click();
  await page.locator('[data-commercial-report-form] [name="transporte"]').first().waitFor();
  await page.locator('.swal2-cancel').click();
  await page.locator('.scm-task-agenda [data-agenda-title]:has-text("Mi calendario")').waitFor();
  await page.locator('.scm-task-agenda-chip.is-task').first().click();
  await page.locator('.scm-task-agenda-detail h4:has-text("Visita apartamento Manga")').waitFor();
  await page.locator('[data-agenda-back]').click();
  await page.locator('[data-agenda-week] .scm-task-agenda-chip.is-task').waitFor();
  const nextWeekRequest = page.waitForRequest(request => /action=filtrar_eventos_admin/.test(request.url()));
  await page.locator('[data-agenda-move="1"]').click();
  await nextWeekRequest;
  await page.locator('.scm-task-agenda-week:not(.is-loading)').waitFor();
  const nextWeek = calls.filter(call => call.action === 'filtrar_eventos_admin').pop();
  assert(nextWeek.body.fecha_inicio > agendaCall.body.fecha_inicio, 'La flecha no pasa a la semana siguiente');
  await page.locator('.swal2-close').click();
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 });
  // Las citas de la tarea también se marcan realizadas desde la tarjeta, con el mismo reporte.
  await page.locator('[data-commercial-calendar-task] [data-commercial-calendar-complete="501"]').click();
  await page.locator('[data-commercial-report-form] [name="transporte"]').first().waitFor();
  await page.locator('.swal2-cancel').click();
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 });
  // Con Calendario del equipo, en la tarea de otro funcionario también se ve el calendario del asignado.
  await page.goto(endpoint + '?tab=tarea&ticket=2');
  await page.locator('[data-commercial-calendar-task] [data-commercial-calendar-agenda]').click();
  await page.locator('.scm-task-agenda [data-agenda-title]:has-text("Mi calendario")').waitFor();
  const ownerTabs = await page.locator('[data-agenda-owner]').allTextContents();
  assert(ownerTabs.join('|') === 'Mi calendario|Ana Pérez · asignado', 'Faltan las pestañas del calendario propio y del asignado: ' + ownerTabs.join(', '));
  const assigneeRequest = page.waitForRequest(request => /action=filtrar_eventos_admin/.test(request.url()) && (request.postData() || '').includes('"900"'));
  await page.locator('[data-agenda-owner="900"]').click();
  await assigneeRequest;
  await page.locator('.scm-task-agenda [data-agenda-title]:has-text("Calendario de Ana Pérez")').waitFor();
  await page.goto(endpoint + '?tab=tarea');
  await page.locator('[data-commercial-calendar-task] [data-commercial-calendar-schedule]').click();
  await page.locator('[data-commercial-schedule-form]').waitFor();
  assert(!(await page.locator('.scm-cal-kinds').count()), 'Desde la tarea no se ofrece crear evento');
  assert(await page.locator('[data-commercial-schedule-form] [name="id_empleado"]').getAttribute('type') === 'hidden', 'Desde la tarea no debe pedir responsable');
  assert(await page.locator('[data-commercial-schedule-form] [name="id_empleado"]').inputValue() === '999', 'La cita no queda en la agenda del asignado');
  assert(!(await page.locator('[data-commercial-schedule-form] [name="estado_comercial"]').count()), 'Desde la tarea no se debe cambiar el estado comercial');
  const taskCategories = await page.locator('[data-commercial-schedule-form] [name="id_categoria"] option').allTextContents();
  assert(taskCategories.join('|') === 'Selecciona categoría|Cita con cliente|Captación', 'Desde la tarea solo van las categorías de cita: ' + taskCategories.join(', '));
  assert((await page.locator('[name="titulo"]').inputValue()).startsWith('Cita con cliente · Tarea #1'), 'El título no toma la categoría');
  await page.locator('[data-commercial-schedule-form] [name="id_categoria"]').selectOption('26');
  assert((await page.locator('[name="titulo"]').inputValue()).startsWith('Captación · Tarea #1'), 'El título no cambia con la categoría');
  // La simulación tiene un evento de 09:00 a 10:00 y la hora la coloca la persona.
  await page.locator('[data-commercial-schedule-form] [name="hora_inicio"]').fill('09:30');
  await page.locator('[data-commercial-schedule-agenda] .scm-calendar-availability-status.is-busy').waitFor();
  assert(await page.locator('[data-commercial-schedule-form] [name="fecha"]').inputValue() === today, 'Agendar desde la tarea propone la fecha de hoy');
  // Para guardar se pasa a mañana: hoy a las 09:30 puede haber pasado según la hora de la prueba.
  const tomorrowDate = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1);
  await page.locator('[data-commercial-schedule-form] [name="fecha"]').fill(`${tomorrowDate.getFullYear()}-${pad(tomorrowDate.getMonth() + 1)}-${pad(tomorrowDate.getDate())}`);
  await page.locator('[data-commercial-schedule-form] [name="hora_inicio"]').fill('10:30');
  await page.locator('[data-commercial-schedule-form] [name="id_categoria"]').selectOption('3');
  await page.locator('.swal2-confirm').click();
  await page.waitForFunction(() => !document.querySelector('[data-commercial-schedule-form]'));
  const created = calls.filter(call => call.action === 'crear_evento').pop();
  assert(created, 'No se creó la cita');
  assert(created.body.id_ticket === '1' && created.body.es_cita === 'si', 'La cita no queda vinculada a la tarea');
  assert(!created.body.estado_comercial, 'La cita desde la tarea no debe cambiar el estado comercial');
  assert(!('estado_administrativo' in created.body) && !('creado_por' in created.body), 'El navegador no debe decidir el estado administrativo ni el autor');
  await closeSwal(page);

  // "Sin cerrar" cuenta lo mismo que su popup; sin vencidos no hay número ni alerta.
  await page.goto(endpoint + '?tab=calendario&subtab=mine');
  await page.waitForFunction(() => document.querySelector('[data-scm-calendar-pending-action-count]').textContent === '1');
  assert(!(await page.locator('[data-calendar-kind="cita"]').count()), 'Cita con cliente sigue en el calendario');
  assert(!(await page.locator('[data-calendar-mode="multiple"]').count()), 'Para varios no aplica en Mi calendario');
  await page.locator('[data-scm-calendar-open-pending]').click();
  await page.locator('.scm-calendar-pending-modern-shell:has-text("Visita sin cerrar")').waitFor();
  assert(await page.locator('.scm-calendar-pending-modern-alert').isVisible(), 'Con vencidos debe mostrar la alerta');
  await page.locator('.scm-calendar-pending-modern-foot [data-calendar-pending-close]').click();
  overdue = [];
  await page.goto(endpoint + '?tab=calendario&subtab=mine');
  await page.waitForFunction(() => document.querySelector('[data-scm-calendar-pending-action-count]').style.display === 'none');
  await page.locator('[data-scm-calendar-open-pending]').click();
  await page.locator('.scm-calendar-pending-modern-shell:has-text("Sin compromisos vencidos")').waitFor();
  assert(!(await page.locator('[data-calendar-to-close]').isVisible()), 'La sección Por marcar realizado aparece vacía');
  await page.locator('.scm-calendar-pending-modern-foot [data-calendar-pending-close]').click();

  // "Por marcar realizado" va aparte y no suma al número del botón.
  toClose = [{ id: 78, titulo: 'Visita de esta mañana', fecha_inicio: `${today} 08:00:00`, fecha_fin: `${today} 09:00:00`, id_empleado: '999' }];
  await page.goto(endpoint + '?tab=calendario&subtab=mine');
  await page.waitForFunction(() => document.querySelector('[data-scm-calendar-pending-action-count]').style.display === 'none');
  await page.locator('[data-scm-calendar-open-pending]').click();
  await page.locator('[data-calendar-to-close]:has-text("Visita de esta mañana")').waitFor();
  assert((await page.locator('[data-calendar-pending-content]').textContent()).includes('Sin compromisos vencidos'), 'Lo reciente se mezcló con los vencidos');
  await page.locator('[data-calendar-to-close] [data-scm-calendar-complete-event][data-event-id="78"]').click();
  await page.locator('.scm-calendar-complete-form').waitFor();
  assert((await page.locator('.scm-calendar-complete-form').textContent()).includes('Visita de esta mañana'), 'Marcar realizado abre otro evento');
  await page.locator('.scm-calendar-complete-form [data-scm-calendar-complete-cancel]').first().click();
  await page.locator('.scm-calendar-pending-modern-shell').waitFor();
  toClose = [];
  assert(!(await page.locator('.scm-calendar-pending-modern-alert').isVisible()), 'Sin vencidos no debe decir que se encontraron compromisos');
  assert(!(await page.locator('.scm-calendar-pending-modern-head em').isVisible()), 'Sin vencidos no debe decir Urgente');
  await page.locator('.scm-calendar-pending-modern-foot [data-calendar-pending-close]').click();
  await page.goto(endpoint + '?tab=calendario&subtab=team');
  await page.locator('[data-calendar-mode="multiple"]').waitFor();

  // Cerrar un evento que exige reporte comercial pide inmueble y envía el reporte.
  await page.goto(endpoint + '?tab=calendario&subtab=mine');
  await page.waitForFunction(() => document.querySelector('[data-scm-calendar-total]').textContent === '2');
  await page.locator('[data-scm-calendar-events] [data-scm-calendar-complete-event]').first().click();
  await page.locator('[data-commercial-report-form]').waitFor();
  assert(await page.locator('[data-commercial-report-form] [name="transporte"]').count() === 4, 'No pregunta por el cobro de transporte (con zona lejana)');
  // Evento sin tarea: se elige la tarea y aparecen sus inmuebles al inicio (los ya listados siguen).
  await page.locator('[data-report-task]').selectOption('77');
  await page.locator('[data-commercial-report-form] [name="id_inmueble"] option[value="4600"]').waitFor({ state: 'attached' });
  assert(await page.locator('[data-commercial-report-form] [name="id_inmueble"] option[value="4501"]').count() === 1, 'Elegir la tarea borró los inmuebles ya listados');
  assert((await page.locator('[data-report-task-hint]').textContent()).includes('tarea #77'), 'No dice que cargó los inmuebles de la tarea');
  assert(await page.locator('[data-commercial-report-form] [name="id_inmueble"]').inputValue() === '4600', 'La tarea con un solo inmueble no lo deja elegido');
  await page.locator('[data-commercial-report-form] [name="id_inmueble"]').selectOption([]);
  assert((await page.locator('[data-commercial-report-form]').textContent()).includes('$8.000'), 'No muestra el valor configurado de transporte');
  await page.locator('.swal2-confirm').click();
  await page.locator('.swal2-validation-message:has-text("cobrar transporte")').waitFor();
  // Zona lejana: pide la zona y el trayecto, muestra el valor de la zona y solo envía la elección.
  assert(await page.locator('[data-report-zone]').isHidden(), 'La zona lejana se ve sin elegirla');
  await page.locator('[data-commercial-report-form] [name="transporte"][value="zona"]').check();
  await page.locator('[data-report-zone]').waitFor();
  await page.locator('.swal2-confirm').click();
  await page.locator('.swal2-validation-message:has-text("Elige la zona lejana")').waitFor();
  await page.locator('[data-commercial-report-form] [name="zona"]').selectOption('z0000abcd');
  assert((await page.locator('[data-report-zone]').textContent()).includes('$24.000'), 'No muestra ida y vuelta de la zona');
  await page.locator('[data-report-zone] label:has-text("Ida y vuelta")').click();
  await page.locator('.swal2-confirm').click();
  await page.locator('.swal2-validation-message:has-text("debes seleccionar el inmueble")').waitFor();
  await page.locator('[data-commercial-report-form] label:has-text("Sí, ida y vuelta")').click();
  assert(await page.locator('[data-report-zone]').isHidden(), 'La zona lejana sigue visible con el transporte normal');
  await page.locator('[data-commercial-report-form] [name="id_inmueble"]').selectOption('4501');
  // El inmueble es de un barrio de la zona: la zona lejana se elige sola.
  assert(await page.locator('[name="transporte"][value="zona"]').isChecked(), 'El barrio del inmueble no eligió la zona lejana');
  assert(await page.locator('[name="zona"]').inputValue() === 'z0000abcd', 'No quedó la zona del barrio');
  assert((await page.locator('[data-report-zone-hint]').textContent()).includes('Mamonal'), 'No dice el barrio de la zona');
  // Con cobro de transporte hay que contar qué se hizo: "Realizado" solo no basta.
  const result = page.locator('[data-commercial-report-form] [name="observacion"]');
  assert(await result.inputValue() === '', 'El resultado no debe venir lleno con "Realizado"');
  await result.fill('Realizado');
  await page.locator('.swal2-confirm').click();
  await page.locator('.swal2-validation-message:has-text("Cuenta qué se hizo")').waitFor();
  await result.fill('Visita con el cliente al apto; le gustó y pidió cotizar');
  await page.locator('.swal2-confirm').click();
  await page.waitForFunction(() => !document.querySelector('[data-commercial-report-form]'));
  const closed = calls.filter(call => call.action === 'cambiar_estado').pop();
  assert(closed && closed.body.reporte && closed.body.reporte.id_inmueble === '4501' && closed.body.reporte.id_cotizacion === '9' && closed.body.reporte.transporte === 'zona' && closed.body.reporte.zona === 'z0000abcd' && closed.body.reporte.trayecto === 'ida_vuelta' && closed.body.reporte.id_ticket === '77' && closed.body.observacion === 'Visita con el cliente al apto; le gustó y pidió cotizar' && !('valor' in closed.body.reporte), 'El cierre no envía el reporte comercial con la opción de transporte');

  assert(!external.length, 'Sigue llamando a la app externa: ' + external.join(', '));
  assert(!calls.some(call => /google/.test(call.action)), 'Sigue consultando Google Calendar');
  if (errors.length) throw new Error(errors.join('\n'));
  console.log('Calendario comercial UI: API propia, agenda, edición, Configuración y categorías, formulario corto, vencimientos, agendar desde la tarea y reporte al cerrar: OK');
  await browser.close();
})().catch(async error => { console.error(error); await browser?.close(); process.exitCode = 1; });
