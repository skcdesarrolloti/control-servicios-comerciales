// Estudio de video del inmueble en el navegador: portada con los datos del formulario, fotos elegidas y grabación MP4;
// después, un video hecho solo con el video del recorrido (el MP4 de la primera pasada) y una canción de la biblioteca.
// Uso: php -S 127.0.0.1:8771 -t .  y  SCM_PLAYWRIGHT_MODULE=.../node_modules/playwright node tools/check-commercial-property-video.cjs
// Necesita output/video-photos/foto-{0,1,2}.jpg (fotos de al menos 500 × 500 px).
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium} = require(process.env.SCM_PLAYWRIGHT_MODULE || 'playwright');

(async () => {
  const browser = await chromium.launch({headless:true,channel:process.env.SCM_BROWSER_CHANNEL || (process.platform === 'win32' ? 'msedge' : undefined),args:['--autoplay-policy=no-user-gesture-required']});
  try {
    const page = await (await browser.newContext({viewport:{width:1440,height:1000}})).newPage(), errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('http://127.0.0.1:8771/tests/Fixtures/commercial-property-entry.php');
    await page.locator('[data-commercial-open-case="100"]').click();
    await page.locator('[data-commercial-task-form="property"]').click();
    const root = page.locator('[data-commercial-property-entry]');
    await root.waitFor();
    const start = root.locator('[data-entry-start]');
    if (await start.isVisible().catch(() => false)) await start.click();
    await root.locator('[name="tipo_inmueble"]').evaluate(node => { node.value = '106'; node.dispatchEvent(new Event('change', {bubbles:true})); });
    await root.locator('[name="tipo_oferta"]').evaluate(node => { node.value = '119'; node.dispatchEvent(new Event('change', {bubbles:true})); });
    await root.locator('[data-entry-tab="5"]').click();
    const media = root.locator('[data-media-embedded]');
    await media.locator('[data-media-input="cover"]').setInputFiles('output/video-photos/foto-0.jpg');
    await media.locator('[data-media-input="gallery"]').setInputFiles(['output/video-photos/foto-1.jpg','output/video-photos/foto-2.jpg']);
    await media.locator('[data-media-gallery] img').nth(1).waitFor();
    await media.locator('[data-property-video-open]').click();
    const dialog = page.locator('.cpv-dialog');
    await dialog.waitFor();
    await page.waitForFunction(() => !document.querySelector('.cpv-dialog [data-generate]').disabled, null, {timeout:20000});
    // Tipo, ciudad y barrio se escogen de las listas del ingreso; vienen con lo del formulario.
    assert.equal(await dialog.locator('[data-option="type_id"]').inputValue(), '106');
    assert.equal((await dialog.locator('[data-option="type_id"] option:checked').textContent()).trim(), 'Casa');
    assert.ok(await dialog.locator('[data-option="city"] option').count() > 1);
    assert.ok(await dialog.locator('[data-option="city"]').inputValue());
    assert.ok(await dialog.locator('[data-barrios] option').count() >= 1);
    assert.equal(await dialog.locator('[data-option="deal"]').inputValue(), 'EN VENTA');
    // Van seleccionadas todas: la portada y la galería del formulario (con lo que ya tuviera el código adelantado).
    const total = await media.locator('[data-media-cover] img, [data-media-gallery] img').count();
    assert.ok(total >= 3);
    assert.equal(await dialog.locator('.cpv-photo.is-selected').count(), total);
    // Con imagen de cierre configurada viene elegida; sin ella, la tarjeta con el contacto. Se prueba la tarjeta.
    await dialog.locator('[data-option="closing"]').selectOption('card');
    await dialog.locator('[data-option="seconds"]').selectOption('2');
    // La biblioteca de música llega con su reproductor; el primer video va sin música.
    assert.ok(await dialog.locator('[data-option="music"] optgroup').count() >= 1);
    assert.ok(await dialog.locator('[data-music-preview]').getAttribute('src'));
    await dialog.locator('[data-option="music"]').selectOption('none');
    // Código y ubicación son obligatorios.
    await dialog.locator('[data-option="code"]').fill('');
    await page.waitForFunction(() => !document.querySelector('.cpv-dialog [data-generate]').disabled);
    await dialog.locator('[data-generate]').click();
    await dialog.getByRole('alert').filter({hasText:'código'}).waitFor();
    await dialog.locator('[data-option="code"]').fill('800');
    while (await dialog.locator('.cpv-photo.is-selected').count() > 2) await dialog.locator('.cpv-photo.is-selected input').last().click();
    assert.equal(await dialog.locator('.cpv-photo.is-selected').count(), 2);
    await page.waitForFunction(() => !document.querySelector('.cpv-dialog [data-generate]').disabled);
    await page.screenshot({path:'output/property-video-studio.png'});
    await dialog.locator('[data-generate]').click();
    await dialog.locator('[data-output]').waitFor({state:'visible', timeout:60000});
    const result = await dialog.locator('[data-output] video').evaluate(async video => {
      const blob = await (await fetch(video.src)).blob();
      await new Promise(resolve => { if (video.readyState >= 1) resolve(); else video.onloadedmetadata = resolve; });
      return {size:blob.size,type:blob.type,width:video.videoWidth,height:video.videoHeight};
    });
    assert.ok(result.size > 50000, 'El video quedó vacío.');
    assert.equal(result.width, 1080); assert.equal(result.height, 1920);
    assert.match(await dialog.locator('[data-download]').getAttribute('download'), /\.(mp4|webm)$/);
    await page.screenshot({path:'output/property-video-result.png'});
    const clip = 'output/video-photos/recorrido' + (result.type.includes('mp4') ? '.mp4' : '.webm');
    fs.writeFileSync(clip, Buffer.from(await dialog.locator('[data-output] video').evaluate(async video => {
      const bytes = new Uint8Array(await (await fetch(video.src)).arrayBuffer());
      let text = ''; for (let i = 0; i < bytes.length; i += 32768) text += String.fromCharCode.apply(null, bytes.subarray(i, i + 32768));
      return btoa(text);
    }), 'base64'));

    // Solo el video del recorrido, con una canción de la biblioteca.
    await dialog.locator('[data-option="mode"]').selectOption('video');
    assert.equal(await dialog.locator('[data-photos-step]').isHidden(), true);
    await dialog.locator('[data-clip]').setInputFiles(clip);
    const firstSong = await dialog.locator('[data-option="music"] optgroup option').first().getAttribute('value');
    await dialog.locator('[data-option="music"]').selectOption(firstSong);
    await page.waitForFunction(() => /video de/.test(document.querySelector('.cpv-dialog [data-duration]').textContent) && !document.querySelector('.cpv-dialog [data-generate]').disabled, null, {timeout:20000});
    await dialog.locator('[data-seek]').fill('400');
    await page.waitForTimeout(500);
    await page.screenshot({path:'output/property-video-clip-studio.png'});
    await dialog.locator('[data-generate]').click();
    await page.waitForFunction(() => /listo/.test(document.querySelector('.cpv-dialog [data-status]').textContent), null, {timeout:90000});
    const second = await dialog.locator('[data-output] video').evaluate(async video => {
      const blob = await (await fetch(video.src)).blob();
      await new Promise(resolve => { if (video.readyState >= 1 && isFinite(video.duration)) resolve(); else { video.onloadedmetadata = resolve; video.load(); } });
      return {size:blob.size,width:video.videoWidth,height:video.videoHeight};
    });
    assert.ok(second.size > 50000, 'El video con el recorrido quedó vacío.');
    assert.equal(second.width, 1080);
    assert.deepEqual(errors, []);
    console.log('Estudio de video OK', result, second);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
