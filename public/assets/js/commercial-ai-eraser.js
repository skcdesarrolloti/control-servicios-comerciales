/*
 * Borrador mágico con IA para el editor de imágenes (SuCasa Studio). Habla con commercial-ai-eraser-worker.js, que
 * descarga el modelo una vez, lo guarda en el navegador y lo deja listo mientras la página siga abierta (el mismo
 * trabajador sirve para todas las fotos que se editen).
 *
 * SCMAiEraser.erase({width, height, pixels: ArrayBuffer RGBA, mask: ArrayBuffer Uint8 (1 = borrar)}, onProgress)
 *   → Promise<{pixels: ArrayBuffer RGBA, engine: "webgpu" | "wasm"}>; onProgress({stage, value}).
 */
(function () {
  "use strict";
  if (window.SCMAiEraser) return;
  // La versión (hash del archivo) evita que el navegador siga usando un trabajador viejo guardado en caché.
  var script = document.currentScript, workerUrl = new URL("commercial-ai-eraser-worker.js?v=" + encodeURIComponent(script.dataset.workerVersion || "1"), script.src).href, worker = null, jobs = {}, sequence = 0;

  function reset(message) {
    if (worker) worker.terminate();
    worker = null;
    Object.keys(jobs).forEach(function (id) { jobs[id].reject(new Error(message)); delete jobs[id]; });
  }
  function ensureWorker() {
    if (worker) return worker;
    worker = new Worker(workerUrl);
    worker.onmessage = function (event) {
      var data = event.data, job = jobs[data.id];
      if (!job) return;
      if (data.type === "progress") { if (job.onProgress) job.onProgress({ stage: data.stage, value: data.value }); return; }
      delete jobs[data.id];
      if (data.type === "done") job.resolve({ pixels: data.pixels, engine: data.engine });
      else job.reject(new Error(data.message || "No se pudo borrar con IA."));
    };
    worker.onerror = function (event) { event.preventDefault(); reset("La IA se detuvo en este navegador (puede ser falta de memoria). Cierra otras pestañas e intenta de nuevo."); };
    return worker;
  }

  window.SCMAiEraser = {
    supported: function () { return typeof Worker === "function" && typeof OffscreenCanvas === "function" && typeof WebAssembly === "object"; },
    erase: function (job, onProgress) {
      if (!this.supported()) return Promise.reject(new Error("Este navegador no puede usar el borrador con IA. Usa Chrome o Edge actualizados."));
      var id = ++sequence;
      return new Promise(function (resolve, reject) {
        jobs[id] = { resolve: resolve, reject: reject, onProgress: onProgress };
        ensureWorker().postMessage({ id: id, width: job.width, height: job.height, pixels: job.pixels, mask: job.mask }, [job.pixels, job.mask]);
      });
    },
  };
})();
