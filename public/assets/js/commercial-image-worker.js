/* Ajustes locales de la foto. El retoque solo cambia los píxeles pintados. */
"use strict";
self.onmessage = function (event) {
  try {
    var job = event.data, width = job.width, height = job.height, pixels = new Uint8ClampedArray(job.pixels), size = width * height;
    if (width < 1 || height < 1 || size > 2040000 || pixels.length !== size * 4) throw new Error("Tamaño de imagen no permitido.");
    // «develop» siempre parte de la misma foto: primero la geometría (ojo de pez y enderezar) y luego la mejora con su
    // intensidad (0-1). Así repetir la mejora no la acumula.
    if (job.action === "develop") {
      if (job.lens || job.angle) pixels = geometry(pixels, width, height, Number(job.lens) || 0, Number(job.angle) || 0);
      var strength = Math.max(0, Math.min(1, Number(job.strength) || 0));
      if (strength > 0) { var before = new Uint8ClampedArray(pixels); enhance(pixels, width, height); for (var p = 0; p < pixels.length; p++) if (p % 4 !== 3) pixels[p] = before[p] + (pixels[p] - before[p]) * strength; }
    }
    else if (job.action === "heal") {
      var mask = new Uint8Array(job.mask), i, c;
      if (mask.length !== size) throw new Error("La máscara no corresponde a la imagen.");
      var marked = 0; for (i = 0; i < size; i++) if (mask[i]) marked++;
      if (!marked) throw new Error("Pinta primero la zona que deseas retocar.");
      if (marked > size * .3) throw new Error("Retoca zonas más pequeñas, de una en una.");
      var queued = new Uint8Array(size), queue = new Int32Array(size), tail = 0;
      function neighbors(index) { var nx = index % width, ny = Math.floor(index / width); return [nx > 0 ? index - 1 : -1,nx + 1 < width ? index + 1 : -1,ny > 0 ? index - width : -1,ny + 1 < height ? index + width : -1]; }
      for (i = 0; i < size; i++) if (mask[i] && neighbors(i).some(function (n) { return n >= 0 && !mask[n]; })) { queue[tail++] = i; queued[i] = 1; }
      for (var head = 0; head < tail; head++) {
        var at = queue[head], px = at % width, py = Math.floor(at / width), totals = [0,0,0], weight = 0;
        for (var dy = -3; dy <= 3; dy++) for (var dx = -3; dx <= 3; dx++) {
          var nx = px + dx, ny = py + dy;
          if (nx < 0 || ny < 0 || nx >= width || ny >= height || (!dx && !dy)) continue;
          var sample = ny * width + nx; if (mask[sample]) continue;
          var w = 1 / (dx * dx + dy * dy); weight += w;
          for (c = 0; c < 3; c++) totals[c] += pixels[sample * 4 + c] * w;
        }
        if (weight) { for (c = 0; c < 3; c++) pixels[at * 4 + c] = totals[c] / weight; mask[at] = 0; }
        neighbors(at).forEach(function (n) { if (n >= 0 && mask[n] && !queued[n]) { queued[n] = 1; queue[tail++] = n; } });
      }
    } else throw new Error("Ajuste de imagen desconocido.");
    self.postMessage({pixels:pixels.buffer},[pixels.buffer]);
  } catch (error) { self.postMessage({error:error.message || "No se pudo procesar la imagen."}); }
};

/*
 * Mejora automática para fotos de inmuebles (muchas tomadas con poca luz):
 * 1) luz local: el promedio de luz alrededor de cada punto decide cuánto se aclara (sombras mucho, lo claro casi nada);
 * 2) niveles: estira negros y blancos ignorando el 0,5 % de los extremos;
 * 3) balance de blancos parcial (quita dominantes amarillas o azules suaves) y un poco más de color;
 * 4) nitidez suave.
 */
function enhance(pixels, width, height) {
  var size = width * height, i, c, x, y, light = new Float32Array(size);
  for (i = 0; i < size; i++) light[i] = (0.2126 * pixels[i * 4] + 0.7152 * pixels[i * 4 + 1] + 0.0722 * pixels[i * 4 + 2]) / 255;
  // Luz de la zona: promedio en una rejilla pequeña, desenfocada y leída con interpolación bilineal.
  var step = Math.max(1, Math.round(Math.max(width, height) / 160)), gw = Math.ceil(width / step), gh = Math.ceil(height / step), grid = new Float32Array(gw * gh), counts = new Float32Array(gw * gh);
  for (y = 0; y < height; y++) for (x = 0; x < width; x++) { var cell = Math.floor(y / step) * gw + Math.floor(x / step); grid[cell] += light[y * width + x]; counts[cell]++; }
  for (i = 0; i < grid.length; i++) grid[i] /= counts[i] || 1;
  function blurGrid(radius) {
    var temp = new Float32Array(grid.length), gx, gy, k, sum, n;
    for (gy = 0; gy < gh; gy++) for (gx = 0; gx < gw; gx++) { sum = 0; n = 0; for (k = -radius; k <= radius; k++) { var px = gx + k; if (px >= 0 && px < gw) { sum += grid[gy * gw + px]; n++; } } temp[gy * gw + gx] = sum / n; }
    for (gy = 0; gy < gh; gy++) for (gx = 0; gx < gw; gx++) { sum = 0; n = 0; for (k = -radius; k <= radius; k++) { var py = gy + k; if (py >= 0 && py < gh) { sum += temp[py * gw + gx]; n++; } } grid[gy * gw + gx] = sum / n; }
  }
  blurGrid(6); blurGrid(6);
  function area(px, py) {
    var fx = Math.max(0, Math.min(gw - 1, px / step - 0.5)), fy = Math.max(0, Math.min(gh - 1, py / step - 0.5)), x0 = Math.floor(fx), y0 = Math.floor(fy), x1 = Math.min(gw - 1, x0 + 1), y1 = Math.min(gh - 1, y0 + 1), ax = fx - x0, ay = fy - y0;
    return (grid[y0 * gw + x0] * (1 - ax) + grid[y0 * gw + x1] * ax) * (1 - ay) + (grid[y1 * gw + x0] * (1 - ax) + grid[y1 * gw + x1] * ax) * ay;
  }
  var histogram = new Uint32Array(256), means = [0, 0, 0];
  for (y = 0; y < height; y++) for (x = 0; x < width; x++) {
    i = y * width + x;
    var gain = Math.max(0.92, Math.min(2.4, Math.pow(0.46 / Math.max(area(x, y), 0.05), 0.6))), target = light[i] * gain;
    if (target > 0.82) target = 0.82 + (target - 0.82) / (1 + (target - 0.82) / 0.18);
    var ratio = target / Math.max(light[i], 0.004);
    for (c = 0; c < 3; c++) { var value = Math.min(255, pixels[i * 4 + c] * ratio); pixels[i * 4 + c] = value; means[c] += value; }
    histogram[Math.min(255, Math.round(target * 255))]++;
  }
  var count = 0, low = 0, high = 255;
  for (i = 0; i < 256; i++) { count += histogram[i]; if (count >= size * 0.005) { low = i; break; } }
  count = 0; for (i = 255; i >= 0; i--) { count += histogram[i]; if (count >= size * 0.005) { high = i; break; } }
  var black = Math.min(28, low), white = Math.max(high, black + 150), gray = (means[0] + means[1] + means[2]) / 3;
  var balance = means.map(function (mean) { return Math.max(0.92, Math.min(1.08, gray / Math.max(1, mean))); });
  for (i = 0; i < pixels.length; i += 4) {
    var r = (pixels[i] * balance[0] - black) * 255 / (white - black), g = (pixels[i + 1] * balance[1] - black) * 255 / (white - black), b = (pixels[i + 2] * balance[2] - black) * 255 / (white - black);
    var mid = 0.2126 * r + 0.7152 * g + 0.0722 * b;
    pixels[i] = mid + (r - mid) * 1.08; pixels[i + 1] = mid + (g - mid) * 1.08; pixels[i + 2] = mid + (b - mid) * 1.08;
  }
  var source = new Uint8ClampedArray(pixels);
  for (y = 1; y < height - 1; y++) for (x = 1; x < width - 1; x++) {
    i = (y * width + x) * 4;
    for (c = 0; c < 3; c++) { var around = (source[i - 4 + c] + source[i + 4 + c] + source[i - width * 4 + c] + source[i + width * 4 + c]) / 4; pixels[i + c] = source[i + c] + Math.max(-6, Math.min(6, (source[i + c] - around) * 0.25)); }
  }
}

/*
 * Ojo de pez y enderezar. lens (0-1) corrige la distorsión de barril de las cámaras gran angular (las paredes y techos
 * curvos se vuelven rectos): cada punto toma el color de uno más cercano al centro, r / (1 + k·r²) (modelo de división,
 * que no se dobla sobre sí mismo aunque la corrección sea fuerte). angle (grados) gira
 * la foto. En los dos casos se amplía lo justo para llenar el cuadro, sin esquinas vacías.
 */
function geometry(pixels, width, height, lens, angle) {
  var k = 0.6 * Math.max(0, Math.min(1, lens)), theta = Math.max(-20, Math.min(20, angle)) * Math.PI / 180, cos = Math.cos(theta), sin = Math.sin(theta);
  var cx = width / 2, cy = height / 2, radius2 = cx * cx + cy * cy, out = new Uint8ClampedArray(pixels.length);
  var zoom = Math.max((width * Math.abs(cos) + height * Math.abs(sin)) / width, (width * Math.abs(sin) + height * Math.abs(cos)) / height);
  for (var y = 0; y < height; y++) for (var x = 0; x < width; x++) {
    var dx = (x + 0.5 - cx) / zoom, dy = (y + 0.5 - cy) / zoom, ux = dx * cos - dy * sin, uy = dx * sin + dy * cos, f = 1 / (1 + k * (ux * ux + uy * uy) / radius2);
    var sx = Math.max(0, Math.min(width - 1.001, cx + ux * f - 0.5)), sy = Math.max(0, Math.min(height - 1.001, cy + uy * f - 0.5)), x0 = Math.floor(sx), y0 = Math.floor(sy), ax = sx - x0, ay = sy - y0;
    var a = (y0 * width + x0) * 4, b = a + 4, c = a + width * 4, d = c + 4, target = (y * width + x) * 4;
    for (var ch = 0; ch < 3; ch++) out[target + ch] = (pixels[a + ch] * (1 - ax) + pixels[b + ch] * ax) * (1 - ay) + (pixels[c + ch] * (1 - ax) + pixels[d + ch] * ax) * ay;
    out[target + 3] = 255;
  }
  return out;
}
