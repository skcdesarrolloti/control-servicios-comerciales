// Reportes comerciales con base SQLite aislada (tests/Fixtures/commercial-reports.php). Servir el repositorio en 127.0.0.1:8769 y ejecutar:
//   node tools/check-commercial-reports.cjs RUTA_A_NODE_MODULES [CARPETA_DE_CAPTURAS]
const path = require('path');
const { chromium } = require(process.argv[2] ? path.join(process.argv[2], 'playwright') : 'playwright');
const endpoint = 'http://127.0.0.1:8769/tests/Fixtures/commercial-reports.php';
let browser;

function assert(condition, message) {
  if (!condition) throw new Error(message);
}

(async () => {
  browser = await chromium.launch({ headless: true, channel: process.env.SCM_BROWSER_CHANNEL || 'msedge' });
  const page = await browser.newPage({ viewport: { width: 1440, height: 950 } });
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  const saved = text => page.waitForResponse(response => response.request().method() === 'POST' && (response.request().postData() || '').includes(text));

  // Mis reportes: solo los propios, y crear la cuenta con confirmación.
  await page.goto(endpoint + '?sub=mis_reportes');
  await page.locator('[data-report-row="1"]').waitFor();
  assert(await page.locator('[data-commercial-dropdown-menu="reportes_comerciales"] a').count() === 7, 'El menú Reportes e informes no tiene sus siete entradas');
  assert(await page.locator('[data-commercial-dropdown-menu="reportes_comerciales"] [data-report-direct]').count() === 3, 'Reportes comerciales, Reportes de avisos y Comisiones de arriendo no son una sola entrada');
  assert(await page.locator('[data-commercial-dropdown-menu="reportes_comerciales"] [data-report-group]').count() === 4, 'El menú no tiene Reportes comerciales, Reportes de avisos, Comisiones de arriendo e Informes');
  assert(await page.locator('[data-commercial-dropdown-menu="reportes_comerciales"] [data-report-standalone]').count() === 2, 'Mis reportes y Mis reportes de avisos no van sueltos');
  assert(!(await page.locator('[data-report-group-tabs]').count()), 'Mis reportes no lleva pestañas de grupo');
  assert(!(await page.locator('[data-report-row="3"]').count()), 'Mis reportes muestra reportes de otro funcionario');
  assert(!(await page.locator('[data-report-row="1"]').innerHTML()).includes('<b>'), 'La observación no se escapa');
  assert(await page.locator('[data-report-action="create"]').isDisabled(), 'Se puede crear una cuenta sin seleccionar reportes');
  assert((await page.locator('[data-report-deadline]').textContent()).includes('sábado'), 'No muestra el día límite');
  assert((await page.locator('[data-report-row="1"]').textContent()).includes('Fuera de plazo'), 'No marca el reporte atrasado');
  await page.locator('[data-report-row="1"] [data-report-check]').check();
  await page.locator('[data-report-row="2"] [data-report-check]').check();
  assert((await page.locator('[data-report-selection]').textContent()).includes('$12.000'), 'La selección no suma el valor');
  await page.locator('[data-report-action="create"]').click();
  await page.locator('.swal2-popup:has-text("$12.000"):has-text("fuera de plazo")').waitFor();
  const create = saved('commercial_reports_account_create');
  const fileRequests = [];
  const onRequest = request => { const body = request.postData() || ''; if (/commercial_reports_account_(pdf|excel)/.test(body)) fileRequests.push(body); };
  page.on('request', onRequest);
  await page.locator('.swal2-confirm').click();
  const created = await (await create).json();
  // Al crear la cuenta se piden solos su PDF y su Excel para descargarlos, y sale el aviso con Ver PDF / Ver Excel. (Esta
  // base se recrea en cada petición: la cuenta nueva ya no existe al pedir los archivos; la descarga se prueba con la 31.)
  await page.locator('.swal2-popup:has-text("creada") [data-created-excel]').waitFor();
  page.off('request', onRequest);
  assert(['pdf', 'excel'].every(kind => fileRequests.some(body => body.includes('commercial_reports_account_' + kind) && body.includes(String(created.data.id)))), 'Al crear la cuenta no se pidieron su PDF y su Excel');
  await page.locator('.swal2-popup .swal2-confirm').click();
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});
  assert(created.success && created.data.numero.startsWith('CCO-'), 'La cuenta no quedó con número comercial: ' + JSON.stringify(created));
  assert(created.data.summary.total === 12000, 'El total no sale de la base');
  assert(created.data.fuera_plazo === true && created.data.message.includes('fuera de plazo'), 'La cuenta atrasada no quedó marcada');

  // Al crear la cuenta se pasa solo a Mis cuentas de cobro (allí se descarga); abre el detalle sin la cuenta administrativa.
  await page.locator('[data-report-state="cuentas"][aria-selected="true"]').waitFor();
  assert((await page.locator('[data-report-state="cuentas"]').textContent()).includes('Mis cuentas de cobro'), 'La pestaña no dice Mis cuentas de cobro');
  await page.locator('[data-account-open="31"]').waitFor();
  assert(!(await page.locator('[data-report-content]').textContent()).includes('CC-000030'), 'Aparece una cuenta administrativa en Mis cuentas');
  await page.locator('[data-account-open="31"]').click();
  await page.locator('.swal2-popup [data-report-row="4"]').waitFor();
  await page.locator('.swal2-close').click();
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});
  // El Excel se ve en el panel antes de decidir descargarlo.
  await page.locator('[data-account-excel="31"]').click();
  await page.locator('.swal2-popup iframe[srcdoc*="CUENTA DE COBRO"]').waitFor();
  const excel = page.waitForEvent('download');
  await page.locator('.swal2-popup .swal2-confirm:has-text("Descargar")').click();
  assert((await excel).suggestedFilename() === 'cuenta_cobro_CCO-000031.xls', 'El Excel no se descarga desde la vista previa');
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});

  // Consolidado: todo el equipo, corregir valor y pagar.
  await page.goto(endpoint + '?sub=reportes_consolidado');
  await page.locator('[data-report-row="3"]').waitFor();
  // Crear reporte manual: popup con funcionario, tipo, valor (atajos de transporte) y qué se hizo; "Realizado" no basta.
  await page.locator('[data-report-manual]').click();
  const manual = page.locator('[data-manual-report]');
  await manual.waitFor();
  const employee = await manual.locator('[name="id_empleado"] option').nth(1).getAttribute('value');
  assert(employee, 'El reporte manual no ofrece funcionarios');
  await manual.locator('[name="id_empleado"]').selectOption(employee);
  await manual.locator('[name="tipo_reporte"]').selectOption('Otras actividades');
  assert(await manual.locator('[data-manual-property-required]').isHidden(), 'Otras actividades no debe exigir el inmueble');
  await manual.locator('[data-manual-value]').first().click();
  assert(Number(await manual.locator('[name="valor"]').inputValue()) > 0, 'El atajo no pone el valor del transporte');
  await manual.locator('[name="observacion"]').fill('Realizado');
  await page.locator('.swal2-confirm').click();
  await page.locator('.swal2-validation-message:has-text("Cuenta qué se hizo")').waitFor();
  await manual.locator('[name="observacion"]').fill('Llevé las llaves al cerrajero para sacar copia');
  const manualCreate = saved('commercial_reports_manual_create');
  await page.locator('.swal2-confirm').click();
  const manualResult = await (await manualCreate).json();
  assert(manualResult.success && manualResult.data.id > 0 && manualResult.data.message.includes('Sin exportar'), 'No se creó el reporte manual: ' + JSON.stringify(manualResult));
  await page.locator('[data-manual-report]').waitFor({ state: 'detached' });
  await page.locator('[data-report-row="3"]').waitFor();
  const value = saved('commercial_reports_value');
  await page.locator('[data-report-row="3"] [data-report-value]').fill('6000');
  await page.locator('[data-report-row="3"] [data-report-value]').blur();
  assert((await (await value).json()).data.valor === 6000, 'No se corrige el valor');
  await page.locator('[data-report-filters] [name="funcionario"]').selectOption('900');
  await page.locator('[data-report-filters] [type="submit"]').click();
  await page.locator('[data-report-row="1"]').waitFor({ state: 'detached' });
  await page.locator('[data-report-state="no_pagados"]').click();
  await page.locator('[data-report-state="no_pagados"][aria-selected="true"]').waitFor();
  await page.locator('[data-report-filters] [name="funcionario"]').selectOption('');
  await page.locator('[data-report-filters] [type="submit"]').click();
  await page.locator('[data-report-row="4"] [data-report-check]').check();
  await page.locator('[data-report-action="pay"]').click();
  const pay = saved('commercial_reports_pay_reports');
  await page.locator('.swal2-confirm').click();
  assert((await (await pay).json()).data.updated === 1, 'No se marcó pagado');
  await page.locator('[data-report-row="4"]').waitFor();
  assert(await page.locator('[data-report-row="4"] [data-commercial-open-case="7"]').count() === 1, 'La tarea no se puede abrir desde el reporte');
  assert(await page.locator('[data-report-row="4"] [data-commercial-property-detail="4501"]').count() === 1, 'El inmueble no abre su ficha desde el reporte');
  // Marcar todos pagados: todos los pendientes con los filtros, sin seleccionar uno a uno (la base del fixture se recrea en cada petición).
  assert(!(await page.locator('[data-report-pay-all]').isDisabled()), 'Marcar todos pagados no debe pedir selección');
  await page.locator('[data-report-pay-all]').click();
  await page.locator('.swal2-popup:has-text("todas las páginas"):has-text("$8.000")').waitFor();
  const payAll = saved('commercial_reports_pay_all');
  await page.locator('.swal2-confirm').click();
  const paidAll = await (await payAll).json();
  assert(paidAll.success && paidAll.data.updated === 1 && paidAll.data.total === 8000, 'No se marcaron todos pagados: ' + JSON.stringify(paidAll));

  // Mis reportes › Arriendos por cobrar: solo los que captó, con el 2 % ya calculado, y Cobrar crea el reporte.
  await page.goto(endpoint + '?sub=mis_reportes');
  await page.locator('[data-report-state="arriendos"]').click();
  await page.locator('[data-rent-charge="50"]').waitFor();
  assert(!(await page.locator('[data-rent-charge="51"]').count()), 'Muestra el arriendo de otro captador');
  assert((await page.locator('[data-rent-row="50"]').textContent()).includes('$40.000'), 'La comisión no es el 2 % de canon + administración');
  await page.locator('[data-rent-charge="50"]').click();
  await page.locator('.swal2-popup:has-text("$40.000"):has-text("R-500")').waitFor();
  const charge = saved('commercial_rent_commission_charge');
  await page.locator('.swal2-confirm').click();
  const charged = await (await charge).json();
  assert(charged.success && charged.data.valor === 40000, 'No se creó el reporte de la comisión: ' + JSON.stringify(charged));

  // Comisiones de arriendo (administración): todo el equipo y marcar ya pagados.
  await page.goto(endpoint + '?sub=comisiones_arriendo');
  await page.locator('[data-rent-row="51"]').waitFor();
  assert(await page.locator('[data-rent-row="50"]').count() === 1, 'No muestra los arriendos de todo el equipo');
  await page.locator('[data-rent-mark="R-501"]').click();
  const mark = saved('commercial_rent_commission_mark');
  const reload = saved('commercial_rent_commissions');
  await page.locator('.swal2-confirm').click();
  assert((await (await mark).json()).success, 'No se marcó como ya pagado');
  await reload;
  await page.locator('.swal2-container').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});
  await page.locator('[data-rent-mark-form] [name="codigos"]').fill('R-777');
  await page.locator('[data-rent-mark-form] [type="submit"]').click();
  await page.locator('.swal2-popup:has-text("R-777")').waitFor();
  await page.locator('.swal2-cancel').click();

  // Cuentas de cobro: solo comerciales, y pagar pide confirmación.
  await page.goto(endpoint + '?sub=cuentas_cobro');
  await page.locator('[data-account-open="31"]').waitFor();
  assert(!(await page.locator('[data-account-open="30"]').count()), 'Aparece una cuenta administrativa');
  assert((await page.locator('tr:has([data-account-open="32"])').textContent()).includes('Fuera de plazo'), 'No marca la cuenta creada después del día límite');
  assert(!(await page.locator('tr:has([data-account-open="31"])').textContent()).includes('Fuera de plazo'), 'Marca una cuenta creada a tiempo');
  await page.locator('[data-account-check][value="31"]').check();
  await page.locator('[data-report-action="pay-accounts"]').click();
  const payAccount = saved('commercial_reports_pay_accounts');
  await page.locator('.swal2-confirm').click();
  const paid = await (await payAccount).json();
  assert(paid.data.accounts === 1 && paid.data.reports === 1, 'No se pagó la cuenta: ' + JSON.stringify(paid));

  // Motivos de cierre y desistimiento: desistidos por motivo, por negocio y por funcionario; filtrar por venta.
  await page.goto(endpoint + '?sub=motivos_cierre');
  await page.locator('[data-report-filters] [name="negocio"]').waitFor();
  const reasonsText = await page.locator('[data-report-content]').textContent();
  assert(reasonsText.includes('¿Por qué desisten los negocios?') && reasonsText.includes('Encontró otro inmueble'), 'Faltan los motivos de desistimiento');
  assert(reasonsText.includes('Codeudor no aprobado') && reasonsText.includes('Encontró problemas en el inmueble'), 'Faltan los motivos de los estudios');
  assert(reasonsText.includes('Esperando documentos del cliente'), 'Faltan las postergadas por motivo');
  const desistRow = page.locator('tr:has-text("Encontró otro inmueble")').first();
  assert((await desistRow.textContent()).includes('67 %'), 'El motivo más frecuente no muestra su parte del total');
  if (process.argv[3]) await page.screenshot({ path: path.join(process.argv[3], 'reportes-motivos-cierre.png'), fullPage: true });
  await page.locator('[data-report-filters] [name="negocio"]').selectOption('venta');
  const filtered = saved('commercial_reasons_report');
  await page.locator('[data-report-filters] [type="submit"]').click();
  const sale = (await (await filtered).json()).data;
  assert(sale.resumen.cerradas === 2 && sale.desistimiento.length === 1 && sale.estudios.rechazo.length === 0, 'El filtro de venta no aplica: ' + JSON.stringify(sale.resumen));
  await page.waitForFunction(() => document.querySelector('[data-report-filters] [name="negocio"]').value === 'venta');

  await page.setViewportSize({ width: 390, height: 800 });
  await page.goto(endpoint + '?sub=reportes_consolidado');
  await page.locator('[data-report-row="3"]').waitFor();
  assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'La página se desborda en móvil');

  if (errors.length) throw new Error(errors.join('\n'));
  console.log('Reportes comerciales UI: Mis reportes, cuentas CCO, consolidado, pagos y móvil: OK');
  await browser.close();
})().catch(async error => { console.error(error); await browser?.close(); process.exitCode = 1; });
