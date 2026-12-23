/**
 * Muestras de otras inmobiliarias para el valor por m² (MarketSamplesView, commercial_market_samples): el mismo bloque sirve en
 * Inmuebles › Precios atípicos (compara con el inmueble de la revisión) y en la Calculadora de mercado (con el barrio, el
 * tipo y la categoría elegidos en sus filtros). Se carga al abrirlo; buscar en las fuentes solo pasa con el botón.
 */
(function () {
  "use strict";
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}

  function context(block) {
    var values = { origen: block.getAttribute("data-origen") };
    if (values.origen === "revision") {
      values.id = block.getAttribute("data-id");
      values.modo = block.getAttribute("data-modo");
      return values;
    }
    var root = block.closest("[data-commercial-tool]");
    [["barrio", "barrio"], ["tipo_inmueble", "tipo"], ["categoria", "modo"]].forEach(function (pair) {
      var field = root && root.querySelector('[data-market-field="' + pair[0] + '"]');
      values[pair[1]] = field ? field.value : "";
    });
    return values;
  }

  async function send(block, operation, extra) {
    var data = new FormData();
    var values = Object.assign({ action: "commercial_market_samples", operacion: operation, nonce: runtime.nonce || "" }, context(block), extra || {});
    Object.keys(values).forEach(function (name) { data.set(name, values[name] == null ? "" : values[name]); });
    var response = await fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: data, credentials: "same-origin" });
    var payload;
    try { payload = await response.json(); } catch (_error) { throw new Error("No se pudo procesar la respuesta. Intenta de nuevo."); }
    if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo completar la acción.");
    return payload.data || {};
  }

  function paint(block, data) {
    block.querySelector("[data-market-samples-body]").innerHTML = data.html || "";
    var message = block.querySelector("[data-market-samples-message]");
    if (message && data.message) { message.textContent = data.message; message.hidden = false; }
  }

  function fail(block, error) {
    var note = document.createElement("p");
    note.className = "text-xs text-error";
    note.setAttribute("role", "alert");
    note.textContent = error.message;
    block.querySelector("[data-market-samples-body]").replaceChildren(note);
  }

  function load(block) {
    // Si cambian los filtros mientras llega una respuesta, solo vale la última.
    var serial = block._serial = (block._serial || 0) + 1;
    send(block, "ver").then(function (data) { if (block._serial === serial) paint(block, data); })
      .catch(function (error) { if (block._serial === serial) fail(block, error); });
  }

  // toggle no burbujea: se escucha en captura.
  document.addEventListener("toggle", function (event) {
    var block = event.target;
    if (block instanceof Element && block.matches("[data-market-samples]") && block.open) load(block);
  }, true);

  document.addEventListener("change", function (event) {
    var field = event.target instanceof Element && event.target.closest("[data-market-field]");
    if (!field || ["ruta", "barrio", "tipo_inmueble", "categoria"].indexOf(field.getAttribute("data-market-field")) < 0) return;
    var root = field.closest("[data-commercial-tool]");
    var block = root && root.querySelector("[data-market-samples][open]");
    if (block) window.setTimeout(function () { load(block); }, 0);
  });

  document.addEventListener("click", function (event) {
    var target = event.target instanceof Element ? event.target : null;
    var block = target && target.closest("[data-market-samples]");
    if (!block) return;
    var search = target.closest("[data-market-samples-search]");
    if (search) {
      search.disabled = true;
      block._serial = (block._serial || 0) + 1;
      var job = function () { return send(block, "buscar"); };
      var running = window.SCMLoader ? window.SCMLoader.run({ title: "Buscando más muestras", detail: "Leemos los avisos de otras inmobiliarias en ese barrio. Puede tardar unos segundos.", icon: "travel_explore" }, job) : job();
      Promise.resolve(running).then(function (data) { paint(block, data); }).catch(function (error) {
        search.disabled = false;
        var message = block.querySelector("[data-market-samples-message]");
        if (message) { message.textContent = error.message; message.hidden = false; }
      });
      return;
    }
    var open = target.closest("[data-market-samples-open]");
    if (open) {
      var dialog = block.querySelector('[data-market-samples-dialog="' + open.getAttribute("data-market-samples-open") + '"]');
      if (!dialog) return;
      dialog.querySelector("form").reset();
      dialog.querySelector("[data-market-samples-error]").hidden = true;
      if (open.hasAttribute("data-sample-id")) {
        dialog.querySelector('[name="muestra"]').value = open.getAttribute("data-sample-id");
        dialog.querySelector("[data-market-samples-label]").textContent = open.getAttribute("data-sample-label");
      }
      dialog.showModal();
      return;
    }
    var cancel = target.closest("[data-market-samples-cancel]");
    if (cancel) cancel.closest("dialog").close();
  });

  document.addEventListener("submit", function (event) {
    var form = event.target instanceof Element ? event.target.closest("[data-market-samples-form]") : null;
    if (!form) return;
    event.preventDefault();
    var block = form.closest("[data-market-samples]");
    var submit = form.querySelector('[type="submit"]');
    var error = form.querySelector("[data-market-samples-error]");
    submit.disabled = true;
    error.hidden = true;
    send(block, form.getAttribute("data-market-samples-form") === "add" ? "agregar" : "quitar", Object.fromEntries(new FormData(form))).then(function (data) {
      form.closest("dialog").close();
      paint(block, data);
    }).catch(function (problem) {
      error.textContent = problem.message;
      error.hidden = false;
      submit.disabled = false;
    });
  });
})();
