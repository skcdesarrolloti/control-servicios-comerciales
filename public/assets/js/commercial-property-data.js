/**
 * Lotes y datos por tipo (PropertyTypeData): la ventana de Inmuebles › Lotes y datos por completar (commercial_property_data_form y
 * commercial_property_data_save) y el bloque del formulario del inmueble. Muestra solo lo que pide cada tipo y avisa junto al campo;
 * el servidor vuelve a validar todo. Delegado: sirve con el listado recargado.
 */
(function () {
  "use strict";
  var app = document.getElementById("scm-app");
  var runtime = {};
  try { runtime = JSON.parse((app && app.getAttribute("data-scm-runtime")) || "{}"); } catch (_error) {}

  // «1.875» y «1.875,5» son miles, igual que en el servidor (PropertyTypeData::decimal).
  function number(text) {
    text = String(text || "").replace(/\s|m²|m2$/g, "");
    if (/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/.test(text)) return Number(text.replace(/\./g, "").replace(",", "."));
    return /^\d+([.,]\d{1,2})?$/.test(text) ? Number(text.replace(",", ".")) : 0;
  }
  function show(value) { return Number(value).toLocaleString("es-CO", { maximumFractionDigits: 2 }); }
  function field(root, name) { return root.querySelector('[name="' + name + '"]'); }

  /** Lo que se pide según el alcance, y el valor por m² que resulta. area y precios: los del formulario. */
  function syncLand(root, area, prices) {
    var scope = field(root, "dt_alcance").value, base = field(root, "dt_base").value, offered = field(root, "dt_ofrecida"), hint = root.querySelector("[data-pd-hint]"), texts = [];
    var needs = scope === "fraccion" || scope === "conjunto";
    root.querySelector("[data-pd-offered]").hidden = !needs;
    offered.disabled = !needs;
    root.querySelector("[data-pd-codes]").hidden = scope !== "conjunto";
    field(root, "dt_codigos").disabled = scope !== "conjunto";
    root.querySelector("[data-pd-offered-label]").textContent = scope === "conjunto" ? "Área de todos los lotes juntos (m²)" : "Área que se ofrece (m²)";
    var measure = needs ? number(offered.value) : scope === "total" ? area : 0;
    if (scope === "fraccion" && area && measure > area) texts.push("Lo que se ofrece no puede ser más que el lote (" + show(area) + " m²).");
    if (scope === "total" && !area) texts.push("Falta el área total del lote.");
    if (measure && !texts.length) Object.keys(prices).forEach(function (line) {
      if (!prices[line]) return;
      var unit = base === "por_m2" ? prices[line] : prices[line] / measure;
      texts.push((line === "arriendo" ? "Arriendo" : "Venta") + ": $ " + Math.round(unit).toLocaleString("es-CO") + " por m² de terreno" + (base === "por_m2" ? ", $ " + Math.round(prices[line] * measure).toLocaleString("es-CO") + " en total" : "") + ".");
    });
    hint.textContent = texts.join(" ");
  }

  function syncReasons(root) {
    root.querySelectorAll("[data-pd-field]").forEach(function (box) {
      var name = box.getAttribute("data-pd-field"), main = field(box, "dt_" + name), skip = field(box, "dt_na_" + name);
      var none = skip ? skip.checked : main.value === "no_aplica", reason = box.querySelector("[data-pd-reason]");
      if (skip) main.disabled = none || box.hidden;
      reason.hidden = !none;
      reason.disabled = !none || box.hidden;
    });
  }

  function syncDialog(form) {
    var root = form.querySelector("[data-pd-root]");
    if (root) {
      var prices = JSON.parse(form.getAttribute("data-prices") || "{}"), line = field(form, "operacion"), only = line && line.value;
      if (only) Object.keys(prices).forEach(function (key) { if (key !== only) delete prices[key]; });
      syncLand(root, number(field(form, "total").value), prices);
    }
    syncReasons(form);
  }

  // ---------------------------------------------------------- Formulario del inmueble
  document.addEventListener("cpe:refresh", function (event) {
    var block = event.target.querySelector("[data-pd-entry]");
    if (!block) return;
    var data = event.detail || {}, asked = (JSON.parse(block.getAttribute("data-pd-types") || "{}")[data.tipo_inmueble_1] || []).slice(), offer = String(data.tipo_oferta_1 || "").toLowerCase();
    var money = function (value) { return Number(String(value || "").replace(/\D/g, "")) || 0; };
    if (offer.indexOf("arriendo") !== -1 && money(data.precio_administracion)) asked.push("administracion_incluida");
    var land = block.querySelector("[data-pd-land]"), any = false;
    land.hidden = asked.indexOf("terreno") === -1;
    land.querySelectorAll("input,select").forEach(function (node) { node.disabled = land.hidden; });
    block.querySelectorAll("[data-pd-field]").forEach(function (box) {
      box.hidden = asked.indexOf(box.getAttribute("data-pd-field")) === -1;
      box.querySelectorAll("input,select").forEach(function (node) { node.disabled = box.hidden; });
      any = any || !box.hidden;
    });
    block.hidden = land.hidden && !any;
    field(block, "dt_presente").disabled = block.hidden;
    block._data = { area: number(data.area_terreno), prices: {} };
    if (offer.indexOf("arriendo") !== -1) block._data.prices.arriendo = money(data.precio_arriendo);
    if (offer.indexOf("venta") !== -1) block._data.prices.venta = money(data.precio_venta);
    if (!land.hidden) syncLand(land, block._data.area, block._data.prices);
    syncReasons(block);
  });

  function changed(event) {
    if (!event.target.closest || !/^(dt_|total$|operacion$)/.test(event.target.name || "")) return;
    var block = event.target.closest("[data-pd-entry]"), form = event.target.closest("[data-property-data-form]");
    if (block && block._data) { var land = block.querySelector("[data-pd-land]"); if (!land.hidden) syncLand(land, block._data.area, block._data.prices); syncReasons(block); }
    if (!form) return;
    if (event.target.name === "operacion" && event.type === "change") {
      // Cada línea trae lo suyo.
      var lines = JSON.parse(form.getAttribute("data-lines") || "{}"), saved = lines[event.target.value] || lines[Object.keys(lines)[0]] || {};
      ["alcance", "base", "codigos", "fuente", "nota"].forEach(function (key) { field(form, "dt_" + key).value = saved[key] || ""; });
      field(form, "dt_ofrecida").value = saved.ofrecida ? show(saved.ofrecida) : "";
    }
    syncDialog(form);
  }
  document.addEventListener("change", changed);
  document.addEventListener("input", changed);
  if (!app) return;

  // ---------------------------------------------------------- Lista
  function send(action, data) {
    data.set("action", action);
    data.set("nonce", runtime.nonce || "");
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: data, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta. Intenta de nuevo."); }).then(function (payload) {
        if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo guardar.");
        return payload.data || {};
      });
    });
  }
  function toast(icon, text) { if (window.Swal) window.Swal.fire({ toast: true, position: "top-end", icon: icon, title: text, showConfirmButton: false, timer: 4500 }); }

  document.addEventListener("click", function (event) {
    if (!event.target.closest) return;
    var cancel = event.target.closest("[data-property-data-cancel]");
    if (cancel) { cancel.closest("dialog").close(); return; }
    var open = event.target.closest("[data-property-data]");
    if (!open || open.disabled) return;
    var data = new FormData(), dialog = open.closest("[data-commercial-property-data]").querySelector("[data-property-data-dialog]"), code = open.getAttribute("data-property-data");
    data.set("codigo", code);
    open.disabled = true;
    send("commercial_property_data_form", data).then(function (result) {
      dialog.innerHTML = result.html;
      var form = dialog.querySelector("form");
      if (!form || field(form, "codigo").value !== code) throw new Error("La respuesta no es del #" + code + ". Vuelve a abrirlo.");
      syncDialog(form);
      dialog.showModal();
    }).catch(function (problem) { toast("error", problem.message); }).finally(function () { open.disabled = false; });
  });

  document.addEventListener("submit", function (event) {
    var form = event.target;
    if (!form.matches || !form.matches("[data-property-data-form]")) return;
    event.preventDefault();
    var dialog = form.closest("dialog"), root = dialog.closest("[data-commercial-property-data]"), error = form.querySelector("[data-property-data-error]"), submit = form.querySelector('[type="submit"]'), data = new FormData(form);
    error.hidden = true;
    submit.disabled = true;
    send("commercial_property_data_save", data).then(function (result) {
      dialog.close();
      toast("success", result.message || "Guardado.");
      var active = root.querySelector('[data-commercial-filter-link][aria-current="true"]');
      // El filtro que está puesto se conserva.
      var filter = root.querySelector("[data-commercial-properties-filter-form]");
      if (filter && filter.requestSubmit) filter.requestSubmit(); else if (active) active.click();
    }).catch(function (problem) {
      error.textContent = problem.message;
      error.hidden = false;
    }).finally(function () { submit.disabled = false; });
  });
})();
