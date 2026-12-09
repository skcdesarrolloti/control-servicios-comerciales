/*
 * Borrador mágico con IA (Web Worker). Quita lo que se pintó y reconstruye la zona con LaMa (Large Mask Inpainting,
 * exportación ONNX de Carve/LaMa-ONNX, licencia Apache 2.0) ejecutado con ONNX Runtime Web: primero WebGPU (tarjeta
 * gráfica) y, si no hay, WebAssembly (procesador). Todo pasa en el navegador: la foto no se envía a ningún servicio.
 *
 * El modelo (unos 200 MB) se descarga la primera vez y queda en la Cache API del navegador; la sesión vive mientras la
 * página esté abierta. LaMa trabaja a 512 × 512: se procesa solo un recorte alrededor de lo pintado (con contexto), se
 * escala a 512, se reconstruye y se devuelve a su tamaño; fuera de la zona pintada los píxeles quedan intactos.
 *
 * Mensajes: entra {id, width, height, pixels (RGBA, ArrayBuffer), mask (Uint8, 1 = borrar, ArrayBuffer)}; sale
 * {id, type: "progress", stage: "download" | "prepare" | "run", value}, {id, type: "done", pixels, engine} o
 * {id, type: "error", message}.
 */
"use strict";
var ORT_BASE = "https://cdn.jsdelivr.net/npm/onnxruntime-web@1.31.1/dist/";
// Fijado a una versión del repositorio para que el modelo no cambie solo.
var MODEL_URL = "https://huggingface.co/Carve/LaMa-ONNX/resolve/c3c0c9e468934d62e79c329e35d82dd09ff8c444/lama_fp32.onnx";
var MODEL_BYTES = 208044816, CACHE_NAME = "scm-ia-modelos-v1", SIDE = 512;
var session = null, engine = "", starting = null, current = 0;

function progress(stage, value) { self.postMessage({ id: current, type: "progress", stage: stage, value: value || 0 }); }

function runtime() {
  if (self.ort) return;
  try { importScripts(ORT_BASE + "ort.webgpu.min.js"); }
  catch (_error) { throw new Error("No se pudo cargar el motor de IA. Revisa tu conexión a internet e intenta de nuevo."); }
  self.ort.env.wasm.wasmPaths = ORT_BASE;
}

async function modelBytes() {
  var cache = null;
  try { cache = await caches.open(CACHE_NAME); } catch (_error) { cache = null; }
  var hit = cache ? await cache.match(MODEL_URL) : null;
  if (hit) { progress("prepare"); return new Uint8Array(await hit.arrayBuffer()); }
  var response;
  try { response = await fetch(MODEL_URL); } catch (_error) { throw new Error("No se pudo descargar la IA. Revisa tu conexión a internet e intenta de nuevo."); }
  if (!response.ok || !response.body) throw new Error("No se pudo descargar la IA (respuesta " + response.status + "). Intenta de nuevo más tarde.");
  var total = Number(response.headers.get("Content-Length")) || MODEL_BYTES, bytes = new Uint8Array(total), received = 0, reader = response.body.getReader(), last = 0;
  for (;;) {
    var chunk = await reader.read();
    if (chunk.done) break;
    if (received + chunk.value.length > bytes.length) { var grown = new Uint8Array(Math.max(bytes.length * 2, received + chunk.value.length)); grown.set(bytes.subarray(0, received)); bytes = grown; }
    bytes.set(chunk.value, received); received += chunk.value.length;
    if (received - last > 2000000) { last = received; progress("download", Math.min(1, received / total)); }
  }
  var data = bytes.subarray(0, received);
  if (cache) { try { await cache.put(MODEL_URL, new Response(data, { headers: { "Content-Type": "application/octet-stream" } })); } catch (_error) { /* Sin espacio: se usa esta vez sin guardarla. */ } }
  progress("prepare");
  return data;
}

function ensureSession() {
  if (session) return Promise.resolve(session);
  if (!starting) {
    starting = (async function () {
      runtime();
      var data = await modelBytes(), providers = self.navigator && self.navigator.gpu ? ["webgpu", "wasm"] : ["wasm"], failure = null;
      for (var i = 0; i < providers.length && !session; i++) {
        try { session = await self.ort.InferenceSession.create(data, { executionProviders: [providers[i]] }); engine = providers[i]; }
        catch (error) { failure = error; session = null; }
      }
      if (!session) throw new Error("Este navegador no pudo iniciar la IA" + (failure && /memory|memoria|allocat/i.test(String(failure.message)) ? " por falta de memoria" : "") + ". Usa Chrome o Edge actualizados en un computador.");
      return session;
    })().catch(function (error) { starting = null; throw error; });
  }
  return starting;
}

// Engrosa la zona pintada unos píxeles: así entran el borde y la sombra corta del objeto.
function dilate(mask, width, height, radius) {
  var temp = new Uint8Array(mask.length), out = new Uint8Array(mask.length), x, y, k, hit;
  for (y = 0; y < height; y++) for (x = 0; x < width; x++) { hit = 0; for (k = -radius; k <= radius && !hit; k++) { var px = x + k; if (px >= 0 && px < width && mask[y * width + px]) hit = 1; } temp[y * width + x] = hit; }
  for (y = 0; y < height; y++) for (x = 0; x < width; x++) { hit = 0; for (k = -radius; k <= radius && !hit; k++) { var py = y + k; if (py >= 0 && py < height && temp[py * width + x]) hit = 1; } out[y * width + x] = hit; }
  return out;
}

// Borde suave: cuánto pesa la reconstrucción en cada píxel (1 dentro de la zona, baja a 0 en 2-3 px por fuera).
function feather(mask, width, height, radius) {
  var temp = new Float32Array(mask.length), out = new Float32Array(mask.length), x, y, k, sum, n;
  for (y = 0; y < height; y++) for (x = 0; x < width; x++) { sum = 0; n = 0; for (k = -radius; k <= radius; k++) { var px = x + k; if (px >= 0 && px < width) { sum += mask[y * width + px]; n++; } } temp[y * width + x] = sum / n; }
  for (y = 0; y < height; y++) for (x = 0; x < width; x++) { sum = 0; n = 0; for (k = -radius; k <= radius; k++) { var py = y + k; if (py >= 0 && py < height) { sum += temp[py * width + x]; n++; } } out[y * width + x] = mask[y * width + x] ? 1 : Math.min(1, sum / n * 2); }
  return out;
}

function scaled(source, width, height, toWidth, toHeight) {
  var from = new OffscreenCanvas(width, height), to = new OffscreenCanvas(toWidth, toHeight), context = to.getContext("2d");
  from.getContext("2d").putImageData(source, 0, 0);
  context.imageSmoothingEnabled = true; context.imageSmoothingQuality = "high";
  context.drawImage(from, 0, 0, toWidth, toHeight);
  return context.getImageData(0, 0, toWidth, toHeight);
}

async function erase(job) {
  var width = job.width, height = job.height, pixels = new Uint8ClampedArray(job.pixels), painted = new Uint8Array(job.mask), size = width * height, i, x, y;
  if (width < 1 || height < 1 || size > 4000000 || pixels.length !== size * 4 || painted.length !== size) throw new Error("Tamaño de imagen no permitido.");
  var radius = Math.max(3, Math.round(Math.min(width, height) / 160)), hole = dilate(painted, width, height, radius);
  var left = width, top = height, right = -1, bottom = -1, marked = 0;
  for (y = 0; y < height; y++) for (x = 0; x < width; x++) if (hole[y * width + x]) { marked++; if (x < left) left = x; if (x > right) right = x; if (y < top) top = y; if (y > bottom) bottom = y; }
  if (!marked) throw new Error("Pinta primero el objeto o la zona que deseas quitar.");
  if (marked > size * 0.45) throw new Error("La zona pintada es muy grande. Borra los objetos de uno en uno.");
  // Recorte cuadrado alrededor de lo pintado, con el doble de contexto (mínimo 256 px) y dentro de la foto.
  var side = Math.max(256, Math.round(Math.max(right - left + 1, bottom - top + 1) * 1.9)), cropWidth = Math.min(width, side), cropHeight = Math.min(height, side);
  var cropX = Math.max(0, Math.min(width - cropWidth, Math.round((left + right) / 2 - cropWidth / 2))), cropY = Math.max(0, Math.min(height - cropHeight, Math.round((top + bottom) / 2 - cropHeight / 2)));
  var crop = new ImageData(cropWidth, cropHeight);
  for (y = 0; y < cropHeight; y++) crop.data.set(pixels.subarray(((cropY + y) * width + cropX) * 4, ((cropY + y) * width + cropX + cropWidth) * 4), y * cropWidth * 4);
  var input = scaled(crop, cropWidth, cropHeight, SIDE, SIDE), plane = SIDE * SIDE, image = new Float32Array(plane * 3), mask = new Float32Array(plane);
  // La máscara a 512: un punto es «borrar» si cae en la zona (al ampliar) o si algún píxel de la zona cae en él (al reducir).
  for (y = 0; y < SIDE; y++) for (x = 0; x < SIDE; x++) { var sx = cropX + Math.min(cropWidth - 1, Math.floor((x + 0.5) * cropWidth / SIDE)), sy = cropY + Math.min(cropHeight - 1, Math.floor((y + 0.5) * cropHeight / SIDE)); if (hole[sy * width + sx]) mask[y * SIDE + x] = 1; }
  for (y = 0; y < cropHeight; y++) for (x = 0; x < cropWidth; x++) if (hole[(cropY + y) * width + cropX + x]) mask[Math.min(SIDE - 1, Math.floor(y * SIDE / cropHeight)) * SIDE + Math.min(SIDE - 1, Math.floor(x * SIDE / cropWidth))] = 1;
  for (i = 0; i < plane; i++) { var keep = mask[i] ? 0 : 1; image[i] = input.data[i * 4] / 255 * keep; image[plane + i] = input.data[i * 4 + 1] / 255 * keep; image[plane * 2 + i] = input.data[i * 4 + 2] / 255 * keep; }

  var model = await ensureSession();
  progress("run");
  var outputs = await model.run({ image: new self.ort.Tensor("float32", image, [1, 3, SIDE, SIDE]), mask: new self.ort.Tensor("float32", mask, [1, 1, SIDE, SIDE]) });
  var result = outputs[model.outputNames[0]].data, rebuilt = new ImageData(SIDE, SIDE);
  // La salida viene en 0-255; si un modelo la diera en 0-1 se escala.
  var peak = 0; for (i = 0; i < result.length; i += 97) if (result[i] > peak) peak = result[i];
  var factor = peak <= 1.5 ? 255 : 1;
  for (i = 0; i < plane; i++) { rebuilt.data[i * 4] = result[i] * factor; rebuilt.data[i * 4 + 1] = result[plane + i] * factor; rebuilt.data[i * 4 + 2] = result[plane * 2 + i] * factor; rebuilt.data[i * 4 + 3] = 255; }
  var back = scaled(rebuilt, SIDE, SIDE, cropWidth, cropHeight), cropHole = new Uint8Array(cropWidth * cropHeight);
  for (y = 0; y < cropHeight; y++) for (x = 0; x < cropWidth; x++) cropHole[y * cropWidth + x] = hole[(cropY + y) * width + cropX + x];
  var weight = feather(cropHole, cropWidth, cropHeight, 2);
  for (y = 0; y < cropHeight; y++) for (x = 0; x < cropWidth; x++) {
    var w = weight[y * cropWidth + x]; if (!w) continue;
    var target = ((cropY + y) * width + cropX + x) * 4, from = (y * cropWidth + x) * 4;
    for (var c = 0; c < 3; c++) pixels[target + c] = pixels[target + c] * (1 - w) + back.data[from + c] * w;
  }
  return pixels;
}

self.onmessage = function (event) {
  var job = event.data;
  current = job.id;
  erase(job).then(function (pixels) {
    self.postMessage({ id: job.id, type: "done", pixels: pixels.buffer, engine: engine }, [pixels.buffer]);
  }).catch(function (error) {
    self.postMessage({ id: job.id, type: "error", message: error && error.message ? error.message : "No se pudo borrar con IA." });
  });
};
