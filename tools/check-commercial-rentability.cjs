/* Herramientas › Inteligencia inmobiliaria. Contra el fixture local: php -S 127.0.0.1:8771 -t . */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require(process.env.SCM_PLAYWRIGHT_MODULE || 'playwright');

(async () => {
  fs.rmSync('output/commercial-tools.sqlite', { force: true });
  const browser = await chromium.launch({ headless: true, channel: process.env.SCM_BROWSER_CHANNEL || (process.platform === 'win32' ? 'msedge' : undefined) });
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1050 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('http://127.0.0.1:8771/tests/Fixtures/commercial-tools.php?tab=calculadora_rentabilidad');
    const tool = page.locator('[data-commercial-tool="calculadora_rentabilidad"]');
    await tool.waitFor();
    // Menú Herramientas: una sola entrada a Inteligencia inmobiliaria.
    const intelligence = page.locator('[data-commercial-intelligence-menu]');
    assert.match(await intelligence.getAttribute('href'), /tab=inteligencia_inmobiliaria$/);
    assert.match(await intelligence.textContent(), /Inteligencia inmobiliaria/);
    // La herramienta no trae la pestaña de la otra: vuelve a Inteligencia inmobiliaria. En «Sin avalúo», ficha y Actualizar.
    assert.equal(await tool.locator('[data-intelligence-back]').count(), 1);
    assert.equal(await tool.locator('a[href$="tab=mapa_barrios"]').count(), 0);
    assert.equal(await tool.locator('[data-rentability-missing-row="962"] [data-commercial-property-detail="962"]').count(), 2);
    // Este cargo no tiene «Actualizar inmueble»: solo la ficha.
    assert.equal(await tool.locator('[data-rentability-missing-row="962"] [data-commercial-property-operation="actualizar"]').count(), 0);
    // Sin filtros no se lista nada: pide el rango. Sin avalúo va en un botón que abre el popup.
    assert.equal(await tool.locator('[data-rentability-row]').count(), 0);
    assert.equal(await tool.locator('[data-rentability-start]').count(), 1);
    assert.equal(await tool.locator('[data-rentability-total]').count(), 0);
    assert.equal(await page.locator('#commercial-advisory-modal-avaluo_catastral.open').count(), 0, 'En la herramienta el popup no se abre solo');
    await tool.locator('[data-rentability-missing-open]').click();
    await page.locator('#commercial-advisory-modal-avaluo_catastral.open').waitFor();
    assert.ok(await page.locator('[data-rentability-missing-row="962"]').isVisible());
    await page.locator('#commercial-advisory-modal-avaluo_catastral [data-commercial-close-advisory]').last().click();
    await page.waitForFunction(() => !document.querySelector('#commercial-advisory-modal-avaluo_catastral.open'));
    // Con la gestión: los públicos con datos (el ejemplo del libro en arriendo y en venta).
    await tool.locator('select[name="gestion"]').selectOption('arriendo');
    await tool.locator('button[type="submit"]').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-rentability-row]').length === 1);
    const rent = page.locator('[data-rentability-row="960"]');
    assert.match(await rent.innerText(), /\$ 161\.500\.000/);
    assert.match(await rent.innerText(), /8,17 %/);
    assert.match(await rent.innerText(), /20\/11\/2026/);
    assert.equal(await rent.locator('[data-commercial-property-detail="960"]').count(), 1);
    assert.match(await rent.innerText(), /7,36 %/);
    await page.locator('[data-commercial-tool="calculadora_rentabilidad"] select[name="gestion"]').selectOption('venta');
    await page.locator('[data-commercial-tool="calculadora_rentabilidad"] button[type="submit"]').click();
    await page.waitForFunction(() => !!document.querySelector('[data-rentability-row="961"]'));
    assert.match(await page.locator('[data-rentability-row="961"]').innerText(), /39,32 %/);
    // Sin avalúo: solo los de la persona (el cargo sin «rentabilidad_equipo»).
    assert.equal(await page.locator('[data-rentability-missing-row]').count(), 1);
    assert.equal(await page.locator('[data-rentability-missing-row="962"]').count(), 1);

    // Filtrar por rango y gestión sin recargar la página.
    const tool2 = page.locator('[data-commercial-tool="calculadora_rentabilidad"]');
    await tool2.locator('input[name="renta_desde"]').fill('7');
    await tool2.locator('input[name="renta_hasta"]').fill('7,5');
    await tool2.locator('select[name="gestion"]').selectOption('arriendo');
    await tool2.locator('button[type="submit"]').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-rentability-row]').length === 1 && !!document.querySelector('[data-rentability-row="960"]') && document.querySelector('input[name="renta_desde"]').value === '7');
    assert.equal(await page.locator('[data-rentability-row="960"]').count(), 1);
    await page.locator('[data-commercial-tool="calculadora_rentabilidad"] input[name="renta_desde"]').fill('30');
    await page.locator('[data-commercial-tool="calculadora_rentabilidad"] input[name="renta_hasta"]').fill('');
    await page.locator('[data-commercial-tool="calculadora_rentabilidad"] select[name="gestion"]').selectOption('venta');
    await page.locator('[data-commercial-tool="calculadora_rentabilidad"] button[type="submit"]').click();
    await page.waitForFunction(() => !!document.querySelector('[data-rentability-row="961"]') && !document.querySelector('[data-rentability-row="960"]'));
    await page.screenshot({ path: 'output/commercial-rentability.png', fullPage: true });

    // Administrador: los sin avalúo de todo el equipo, con el resumen por consultor/a.
    await page.goto('http://127.0.0.1:8771/tests/Fixtures/commercial-tools.php?tab=calculadora_rentabilidad&cargo=11');
    await page.locator('[data-rentability-missing-open]').waitFor();
    assert.equal(await page.locator('[data-rentability-missing-row]').count(), 2);
    assert.match(await page.locator('[data-rentability-people]').innerText(), /Otra Consultora/);
    // Actualizar abre el formulario del inmueble en la ventana del panel, sin ir a Inmuebles (cargo 7, con el permiso; el
    // administrador no carga los scripts en SQLite por la Configuración de permisos).
    await page.goto('http://127.0.0.1:8771/tests/Fixtures/commercial-tools.php?tab=calculadora_rentabilidad&cargo=7');
    await page.locator('[data-rentability-missing-open]').click();
    await page.locator('#commercial-advisory-modal-avaluo_catastral.open').waitFor();
    await page.locator('[data-rentability-missing-row="962"] [data-commercial-property-operation="actualizar"]').click();
    await page.locator('#commercial-case-modal.open').waitFor();
    await page.locator('#commercial-case-modal [data-commercial-property-entry], #commercial-case-modal .csg-error').first().waitFor({ timeout: 20000 });
    console.log('Actualizar desde Inteligencia inmobiliaria: ' + (await page.locator('#commercial-case-modal [data-commercial-property-entry]').count() ? 'formulario abierto' : 'ventana abierta (el fixture no tiene el formulario: ' + (await page.locator('#commercial-case-modal .csg-error').innerText()) + ')'));
    assert.match(page.url(), /tab=calculadora_rentabilidad/);
    await page.locator('#commercial-case-modal [data-commercial-close-property-form]').first().click();
    await page.waitForFunction(() => !document.querySelector('#commercial-case-modal.open'));
    // Al cerrar sin guardar vuelve el popup.
    await page.locator('#commercial-advisory-modal-avaluo_catastral.open').waitFor();
    await page.locator('#commercial-advisory-modal-avaluo_catastral [data-commercial-close-advisory]').last().click();
    assert.deepEqual(errors, []);
    console.log('Inteligencia inmobiliaria: menú, cálculo del libro, filtros, sin avalúo propio y del equipo: OK');

    // Encabezado: la sección arriba y la pestaña abierta con su título y descripción.
    assert.match(await tool.locator('[data-intelligence-section="calculadora_rentabilidad"] h1').innerText(), /Oportunidades de renta/);
    // Mapa de cobertura: desde la pestaña de la sección, sin recargar.
    // Volver a Inteligencia inmobiliaria: su página de entrada con las dos tarjetas, y de ahí al mapa.
    await tool.locator('[data-intelligence-back]').click();
    const hub = page.locator('[data-intelligence-hub]');
    await hub.waitFor();
    assert.equal(await hub.locator('.csg-choice').count(), 2);
    assert.match(page.url(), /tab=inteligencia_inmobiliaria/);
    await page.screenshot({ path: 'output/intelligence-hub.png' });
    await hub.locator('[data-intelligence-open="mapa_barrios"]').click();
    const map = page.locator('[data-commercial-property-map]');
    await map.waitFor();
    await map.locator('[data-property-map-group]').first().waitFor({ timeout: 20000 });
    assert.equal(await map.locator('[data-intelligence-back]').count(), 1);
    assert.equal(await map.locator('a[href$="tab=calculadora_rentabilidad"]').count(), 0);
    assert.match(await map.locator('[data-property-map-count="arriendo"]').innerText(), /^2$/);
    // Resumen con los filtros: precio por m² (arriendo públicos, arrendados y venta) y cuántos por tipo y por destinación.
    const insights = map.locator('[data-property-map-panel] [data-property-map-insights]');
    assert.match(await insights.locator('[data-property-map-meter="arriendo"]').innerText(), /\$ 20\.000/);
    // Con desviación y coeficiente de variación: 960 y 962 piden $ 20.000 por m² los dos, así que la cifra es precisa.
    assert.match(await insights.locator('[data-property-map-meter="arriendo"]').evaluate((node) => node.textContent), /Desviación \$ 0 · coeficiente 0 %Precisa/);
    assert.match(await insights.locator('[data-property-map-types-chart]').innerText(), /Apartamento/);
    assert.match(await insights.locator('[data-property-map-destinations-chart]').innerText(), /Vivienda/);
    assert.match(await insights.locator('[data-property-map-destinations-chart]').innerText(), /Comercio/);
    // El mapa base y MapLibre vienen de internet: si no hay conexión se avisa y el resumen sigue.
    await page.waitForFunction(() => document.querySelector('[data-property-map-loading]').classList.contains('hidden'), null, { timeout: 30000 });
    const mapLoaded = await map.locator('.maplibregl-canvas').count() === 1 && !(await map.locator('[data-property-map-failed]').isVisible());
    await page.waitForTimeout(mapLoaded ? 4000 : 0);
    await page.screenshot({ path: 'output/commercial-property-map.png', fullPage: true });
    // Guía del mapa: se abre desde el encabezado, cambia de tema y se cierra con Escape.
    await map.locator('[data-property-map-guide-open]').click();
    const guide = map.locator('[data-property-map-guide]');
    await guide.waitFor({ state: 'visible' });
    assert.match(await guide.locator('[data-property-map-guide-pane="basico"]').innerText(), /Los puntos son los inmuebles/);
    await guide.locator('[data-property-map-guide-tab="clases"]').click();
    assert.ok(await guide.locator('[data-property-map-guide-pane="basico"]').isHidden());
    assert.match(await guide.locator('[data-property-map-guide-pane="clases"]').innerText(), /Regla de Sturges[\s\S]*marca de clase/);
    await page.screenshot({ path: 'output/commercial-property-map-guide.png' });
    await page.keyboard.press('Escape');
    await guide.waitFor({ state: 'hidden' });
    // En 2D por defecto.
    assert.match(await map.locator('[data-property-map-pitch-label]').innerText(), /Ver en 3D/);
    // Barrios en burbujas: elegir Manga abre su detalle con la ficha.
    const barrios = map.locator('[data-property-map-barrios] + .scm-ms .scm-ms-input');
    await barrios.click();
    await barrios.fill('Manga');
    await barrios.press('Enter');
    await map.locator('[data-property-map-back]').waitFor();
    assert.match(await map.locator('[data-property-map-panel]').innerText(), /Manga/);
    assert.equal(await map.locator('[data-property-map-panel] [data-commercial-property-detail="960"]').count(), 1);
    // Estadística del barrio: viviendas DANE 2018 de MIDAS, muestra mínima y estrategia.
    assert.match(await map.locator('[data-property-map-panel] [data-property-map-territory]').innerText(), /5\.152 viviendas[\s\S]*Muestra mínima: 17[\s\S]*Estrategia:/);
    // Estadística del barrio: Arriendo · públicos y arrendados a la vista, con sus marcas de clase.
    assert.match(await map.locator('[data-property-map-panel] [data-property-map-population-stats="pub"]').innerText(), /Valor por m²[\s\S]*Canon promedio/);
    // Los inmuebles de cada grupo van abajo en acordeones, cerrados de entrada.
    const publicList = map.locator('[data-property-map-panel] details[data-property-map-list="arriendo"]');
    assert.equal(await publicList.evaluate((node) => node.open), false);
    await publicList.locator('summary').click();
    assert.ok(await publicList.locator('[data-commercial-property-detail="960"]').isVisible());
    // El barrio trae su propio resumen: precio por m² y canon en acordeón, con desviación y coeficiente.
    assert.equal(await map.locator('[data-property-map-panel] [data-property-map-insights] [data-property-map-meter]').count(), 3);
    const rentMeter = map.locator('[data-property-map-panel] details[data-property-map-meter="arriendo"]');
    await rentMeter.locator('summary').click();
    assert.match(await rentMeter.innerText(), /Valor por m²[\s\S]*Canon promedio/);
    // Por tipo: cada uno se abre con su valor por m² y canon por grupo.
    const apartment = map.locator('[data-property-map-panel] [data-property-map-types-chart] details[data-property-map-dist="Apartamento"]');
    await apartment.locator('summary').click();
    assert.match(await apartment.innerText(), /Arriendo · públicos[\s\S]*Valor por m²[\s\S]*Canon promedio/);
    // Al volver a pintar el panel (otro filtro) siguen abiertos.
    await map.locator('[data-property-map-category="venta"]').click();
    assert.equal(await publicList.evaluate((node) => node.open), true);
    assert.equal(await apartment.evaluate((node) => node.open), true);
    await map.locator('[data-property-map-category="venta"]').click();
    // Arrendados frente a todo lo de arriendo: arriendo o venta cuenta en el total, y es la misma cifra de la estrategia.
    const share = await map.locator('[data-property-map-panel] [data-property-map-share]').innerText();
    const [, leased, total, percent] = share.match(/Arrendados: (\d+) de (\d+) \((\d+) %\)/).map(Number);
    assert.equal(percent, Math.round(leased / total * 100));
    assert.match(share, /en arriendo o venta.*No es la ocupación del barrio/s);
    assert.ok((await map.locator('[data-property-map-panel] [data-property-map-territory]').innerText()).includes(leased + ' de ' + total + ' arrendados (' + percent + ' %)'));
    // Solo Venta: nada se dice con datos de arriendo, ni en el barrio ni en la estrategia.
    for (const cat of ['arriendo', 'arrendado', 'arriendo_venta']) await map.locator('[data-property-map-category="' + cat + '"]').click();
    assert.equal(await map.locator('[data-property-map-panel] [data-property-map-share]').count(), 0);
    assert.match(await map.locator('[data-property-map-panel] [data-property-map-territory]').innerText(), /Diagnóstico de ventas pendiente/);
    assert.equal(await map.locator('[data-property-map-panel] [data-property-map-population-stats]').count(), 0);
    await map.locator('[data-property-map-panel] [data-property-map-back]').click();
    await map.locator('[data-property-map-metric]').selectOption('estrategia');
    assert.match(await map.locator('[data-property-map-blocked]').innerText(), /Diagnóstico de ventas pendiente/);
    assert.equal(await map.locator('[data-property-map-strategy]').count(), 0);
    await map.locator('[data-property-map-metric]').selectOption('');
    for (const cat of ['arriendo', 'arrendado', 'arriendo_venta']) await map.locator('[data-property-map-category="' + cat + '"]').click();
    await map.locator('[data-property-map-panel] [data-property-map-group="' + await map.evaluate((node) => Array.from(node.querySelectorAll('[data-property-map-barrios] option')).find((o) => o.textContent === 'Manga').value) + '"]').first().click();
    // Ocultar una categoría actualiza el detalle.
    await map.locator('[data-property-map-category="arriendo"]').click();
    assert.equal(await map.locator('[data-property-map-category="arriendo"]').getAttribute('aria-pressed'), 'false');
    assert.equal(await map.locator('[data-property-map-panel] [data-commercial-property-detail="960"]').count(), 0);
    // Ocultando también la venta y lo arrendado, Manga queda sin presencia.
    for (const cat of ['venta', 'arrendado', 'arriendo_venta']) await map.locator('[data-property-map-category="' + cat + '"]').click();
    assert.match(await map.locator('[data-property-map-panel]').innerText(), /Sin presencia/);
    await map.locator('[data-property-map-reset]').click();
    await map.locator('[data-property-map-group]').first().waitFor();
    assert.equal(await map.locator('[data-property-map-category="arriendo"]').getAttribute('aria-pressed'), 'true');
    assert.equal(await map.locator('[data-property-map-barrios] + .scm-ms .scm-ms-chips li').count(), 0);
    // Tocar en el mapa otro barrio fuera de los elegidos quita el filtro de Barrios y abre ese barrio.
    if (mapLoaded) {
      await barrios.click();
      await barrios.fill('Manga');
      await barrios.press('Enter');
      await map.locator('[data-property-map-back]').waitFor();
      await page.waitForTimeout(1800);
      const box = await map.locator('[data-property-map-canvas] canvas').boundingBox();
      const spots = [[0.08, 0.5], [0.92, 0.5], [0.5, 0.08], [0.5, 0.92], [0.12, 0.12], [0.88, 0.88]];
      let cleared = false;
      for (const [fx, fy] of spots) {
        await page.mouse.click(box.x + box.width * fx, box.y + box.height * fy);
        await page.waitForTimeout(400);
        if (await map.locator('[data-property-map-barrios] + .scm-ms .scm-ms-chips li').count() === 0) { cleared = true; break; }
      }
      assert.ok(cleared, 'al tocar otro barrio en el mapa se quita el filtro de Barrios');
      assert.doesNotMatch(await map.locator('[data-property-map-panel] h2').first().innerText(), /^Manga$/);
      assert.match(await map.locator('[data-property-map-legend]').innerText(), /Con inmuebles[\s\S]*Sin presencia/);
      await map.locator('[data-property-map-reset]').click();
      await map.locator('[data-property-map-group]').first().waitFor();
    }
    // Analizar por: marcas de clase (Sturges) con su leyenda en el mapa; la Población se habilita.
    await map.locator('[data-property-map-metric]').selectOption('m2');
    assert.equal(await map.locator('[data-property-map-population]').isDisabled(), false);
    await map.locator('[data-property-map-classes]').waitFor();
    assert.match(await map.locator('[data-property-map-classes]').innerText(), /Marcas de clase · Valor por m²[\s\S]*muestra mínima/);
    assert.ok(await map.locator('[data-property-map-legend]').isVisible());
    await map.locator('[data-property-map-metric]').selectOption('estrategia');
    assert.equal(await map.locator('[data-property-map-population]').isDisabled(), true);
    assert.match(await map.locator('[data-property-map-classes]').innerText(), /Estrategia por barrio[\s\S]*Revisar precios[\s\S]*Captar más[\s\S]*Explorar/);
    await map.locator('[data-property-map-metric]').selectOption('');
    assert.equal(await map.locator('[data-property-map-classes]').count(), 0);
    // Barrios sin presencia: desde el aviso del resumen y en el filtro Presencia.
    await map.locator('[data-property-map-show-absent]').click();
    assert.equal(await map.locator('[data-property-map-presence]').inputValue(), 'sin');
    assert.match(await map.locator('[data-property-map-panel] h2').innerText(), /Barrios sin presencia/);
    assert.ok(await map.locator('[data-property-map-panel] [data-property-map-group]').count() > 100);
    // Consultor/a y tipo de inmueble.
    await map.locator('[data-property-map-presence]').selectOption('');
    await map.locator('[data-property-map-owner]').selectOption('mine');
    assert.match(await map.locator('[data-property-map-count="arriendo"]').innerText(), /^2$/);
    assert.match(await map.locator('[data-property-map-count="venta"]').innerText(), /^0$/);
    await map.locator('[data-property-map-reset]').click();
    if (mapLoaded) {
      await map.locator('[data-property-map-pitch]').click();
      assert.match(await map.locator('[data-property-map-pitch-label]').innerText(), /Ver en 2D/);
      await page.waitForTimeout(1500);
      await map.locator("[data-property-map-canvas]").screenshot({ path: "output/commercial-property-map-canvas-3d.png" });
      await map.locator("[data-property-map-pitch]").click();
      assert.match(await map.locator("[data-property-map-pitch-label]").innerText(), /Ver en 3D/);
      await page.waitForTimeout(1500);
      await map.locator('[data-property-map-canvas]').screenshot({ path: 'output/commercial-property-map-canvas.png' });
    }
    // Ubicar un inmueble sin ubicación: Ubicar, tocar el mapa y Guardar aquí; sale de la lista.
    assert.equal(await map.locator('[data-property-map-unlocated-item="964"] [data-property-map-locate="964"]').count(), 1);
    if (mapLoaded) {
      await map.locator('[data-property-map-locate="964"]').click();
      await map.locator('[data-property-map-placing]').waitFor({ state: 'visible' });
      assert.match(await map.locator('[data-property-map-placing-text]').innerText(), /#964/);
      const box = await map.locator('[data-property-map-canvas]').boundingBox();
      await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
      await page.locator('[data-property-map-place-save]').click();
      await page.waitForFunction(() => !document.querySelector('[data-property-map-unlocated-item="964"]'));
      assert.match(await map.locator('[data-property-map-placing-text]').innerText(), /Ubicación del inmueble #964 guardada/);
      await map.locator('[data-property-map-canvas]').screenshot({ path: 'output/commercial-property-map-located.png' });
    }
    // Barrio del catálogo: ya elegido el que tiene (La Plazuela), con su ruta y código postal; al guardar sale de la lista.
    await map.locator('[data-property-map-assign="965"]').click();
    const assignPanel = map.locator('[data-property-map-assign-panel]');
    await assignPanel.waitFor({ state: 'visible' });
    assert.match(await assignPanel.locator('[data-property-map-assign-select] option:checked').innerText(), /La Plazuela/);
    assert.match(await assignPanel.locator('[data-property-map-assign-meta]').innerText(), /Ruta 9[\s\S]*Código postal 130027/);
    await assignPanel.screenshot({ path: 'output/commercial-property-map-assign.png' });
    await assignPanel.locator('[data-property-map-assign-save]').click();
    await page.waitForFunction(() => !document.querySelector('[data-property-map-unlocated-item="965"]'));
    assert.match(await map.locator('[data-property-map-assign-status]').innerText(), /Inmueble #965 en La Plazuela \(ruta 9\)/);
    assert.ok(await assignPanel.isHidden());
    assert.deepEqual(errors, []);
    console.log('Mapa de cobertura: pestañas, resumen por barrio, búsqueda, categorías y ' + (mapLoaded ? 'mapa 3D cargado' : 'SIN mapa base (sin conexión)') + ': OK');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
