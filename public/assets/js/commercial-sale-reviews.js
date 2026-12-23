/**
 * Inmuebles › Ventas por revisar: el popup muestra solo lo que pide cada respuesta y la guarda
 * (commercial_sale_review_save). El servidor vuelve a validar todo (SaleReviews). Delegado: sirve con el listado recargado.
 */
(function () {
  "use strict";
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var current = "";
  var NOTES = { anular: "¿Por qué se anula? *", no_vendido: "¿Qué pasó en realidad? *", pendiente: "¿Qué falta por averiguar? *" };

  function sync(dialog) {
    var form = dialog.querySelector("form");
    var decision = form.elements.namedItem("decision").value;
    var parts = { registrar: decision === "propia", soporte: decision === "propia" || decision === "soporte", externa: decision === "externa", anular: decision === "anular" };
    Object.keys(parts).forEach(function (name) { dialog.querySelector('[data-sale-part="' + name + '"]').hidden = !parts[name]; });
    dialog.querySelector("[data-sale-agency]").hidden = form.elements.namedItem("vendedor").value !== "otra";
    dialog.querySelector("[data-sale-note-label]").textContent = NOTES[decision] || "Nota";
  }

  function say(root, text) {
    var note = root.querySelector("[data-sale-review-status]");
    if (!note) {
      note = document.createElement("p");
      note.setAttribute("data-sale-review-status", "");
      note.setAttribute("role", "status");
      root.prepend(note);
    }
    note.className = "text-xs font-semibold rounded-2xl px-4 py-3 bg-primary/10 text-on-surface";
    note.textContent = text;
  }

  // El listado se reemplaza al recargarlo: el resultado se dice en el nuevo.
  function reload(root, text) {
    var watcher = new MutationObserver(function () {
      var fresh = document.querySelector("[data-commercial-sale-reviews]");
      if (!fresh || fresh === root) return;
      watcher.disconnect();
      say(fresh, text);
    });
    watcher.observe(app, { childList: true, subtree: true });
    window.setTimeout(function () { watcher.disconnect(); }, 20000);
    var active = root.querySelector('[data-commercial-filter-link][aria-current="true"]');
    if (active) active.click(); else window.location.reload();
  }

  document.addEventListener("click", function (event) {
    if (!event.target.closest) return;
    var open = event.target.closest("[data-sale-review]");
    if (open) {
      var dialog = open.closest("[data-commercial-sale-reviews]").querySelector("[data-sale-review-dialog]");
      var form = dialog.querySelector("form");
      current = open.getAttribute("data-sale-review");
      form.reset();
      var registered = open.getAttribute("data-registered");
      form.elements.namedItem("decision").querySelectorAll("option[data-for]").forEach(function (option) { option.hidden = option.disabled = option.getAttribute("data-for") !== registered; });
      form.elements.namedItem("codigo").value = open.getAttribute("data-code") || "";
      dialog.querySelector("[data-sale-review-label]").textContent = open.getAttribute("data-label") || "";
      dialog.querySelector("[data-sale-review-error]").hidden = true;
      if (window.SCMMultiSelect) window.SCMMultiSelect.refresh(form.elements.namedItem("inmobiliaria"));
      sync(dialog);
      dialog.showModal();
      return;
    }
    var cancel = event.target.closest("[data-sale-review-cancel]");
    if (cancel) cancel.closest("dialog").close();
  });

  document.addEventListener("change", function (event) {
    var form = event.target.closest && event.target.closest("[data-sale-review-form]");
    if (form && (event.target.name === "decision" || event.target.name === "vendedor")) sync(form.closest("dialog"));
  });

  document.addEventListener("input", function (event) {
    if (event.target.name !== "valor" || !event.target.closest("[data-sale-review-form]")) return;
    event.target.value = event.target.value.replace(/\D/g, "").slice(0, 12).replace(/\B(?=(\d{3})+(?!\d))/g, ".");
  });

  document.addEventListener("submit", function (event) {
    var form = event.target;
    if (!form.matches || !form.matches("[data-sale-review-form]")) return;
    event.preventDefault();
    var dialog = form.closest("dialog");
    var root = dialog.closest("[data-commercial-sale-reviews]");
    var error = dialog.querySelector("[data-sale-review-error]");
    var submit = form.querySelector('[type="submit"]');
    var data = new FormData(form);
    var decision = data.get("decision");
    data.set("confirmar", (decision === "anular" ? data.get("confirmar_anular") : data.get("confirmar_registro")) || "");
    if (decision !== "propia" && decision !== "soporte") data.delete("archivo");
    data.set("action", "commercial_sale_review_save");
    data.set("nonce", runtime.nonce || "");
    data.set("clave", current);
    error.hidden = true;
    submit.disabled = true;
    var work = function () {
      return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: data, credentials: "same-origin" }).then(function (response) {
        return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta. Intenta de nuevo."); }).then(function (payload) {
          if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo guardar.");
          return payload.data || {};
        });
      });
    };
    Promise.resolve(window.SCMLoader ? window.SCMLoader.run({ title: "Guardando la respuesta", detail: "Queda con tu nombre y la fecha." }, work) : work()).then(function (result) {
      dialog.close();
      reload(root, result.message || "Guardado.");
    }).catch(function (problem) {
      error.textContent = problem.message;
      error.hidden = false;
    }).finally(function () { submit.disabled = false; });
  });
})();
