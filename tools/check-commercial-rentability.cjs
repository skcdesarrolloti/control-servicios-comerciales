/* Herramientas › Calculadora de rentabilidad. Contra el fixture local: php -S 127.0.0.1:8771 -t . */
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
    assert.match(await page.locator('[data-commercial-dropdown-menu="herramientas"] a[href$="tab=calculadora_rentabilidad"]').innerText(), /Calculadora de rentabilidad/);
    // Sin filtros: los públicos con datos (el ejemplo del libro en arriendo y en venta).
    assert.equal(await tool.locator('[data-rentability-row]').count(), 2);
    const rent = tool.locator('[data-rentability-row="960"]');
    assert.match(await rent.innerText(), /\$ 161\.500\.000/);
    assert.match(await rent.innerText(), /8,17 %/);
    assert.match(await rent.innerText(), /20\/11\/2026/);
    assert.equal(await rent.locator('[data-commercial-property-detail="960"]').count(), 1);
    assert.match(await rent.innerText(), /7,36 %/);
    assert.match(await tool.locator('[data-rentability-row="961"]').innerText(), /39,32 %/);
    // Sin avalúo: solo los de la persona (el cargo sin «rentabilidad_equipo»).
    assert.equal(await tool.locator('[data-rentability-missing-row]').count(), 1);
    assert.equal(await tool.locator('[data-rentability-missing-row="962"]').count(), 1);

    // Filtrar por rango y gestión sin recargar la página.
    await tool.locator('input[name="renta_desde"]').fill('7');
    await tool.locator('input[name="renta_hasta"]').fill('7,5');
    await tool.locator('select[name="gestion"]').selectOption('arriendo');
    await tool.locator('button[type="submit"]').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-rentability-row]').length === 1 && document.querySelector('input[name="renta_desde"]').value === '7');
    assert.equal(await page.locator('[data-rentability-row="960"]').count(), 1);
    await page.locator('[data-commercial-tool="calculadora_rentabilidad"] input[name="renta_desde"]').fill('30');
    await page.locator('[data-commercial-tool="calculadora_rentabilidad"] input[name="renta_hasta"]').fill('');
    await page.locator('[data-commercial-tool="calculadora_rentabilidad"] select[name="gestion"]').selectOption('venta');
    await page.locator('[data-commercial-tool="calculadora_rentabilidad"] button[type="submit"]').click();
    await page.waitForFunction(() => !!document.querySelector('[data-rentability-row="961"]') && !document.querySelector('[data-rentability-row="960"]'));
    await page.screenshot({ path: 'output/commercial-rentability.png', fullPage: true });

    // Administrador: los sin avalúo de todo el equipo, con el resumen por consultor/a.
    await page.goto('http://127.0.0.1:8771/tests/Fixtures/commercial-tools.php?tab=calculadora_rentabilidad&cargo=11');
    await page.locator('[data-rentability-missing]').waitFor();
    assert.equal(await page.locator('[data-rentability-missing-row]').count(), 2);
    assert.match(await page.locator('[data-rentability-people]').innerText(), /Otra Consultora/);
    assert.deepEqual(errors, []);
    console.log('Calculadora de rentabilidad: menú, cálculo del libro, filtros, sin avalúo propio y del equipo: OK');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
