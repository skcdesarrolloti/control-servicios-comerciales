/**
 * Inmuebles › Calidad de la captación (CaptationQuality): abre la ventana de una captación (commercial_captation_quality_form) y guarda lo
 * que evalúa cada área (commercial_captation_quality_save). El servidor vuelve a validar todo. Delegado: sirve con el listado recargado.
 */
(function () {
  "use strict";
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}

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
    var cancel = event.target.closest("[data-captation-quality-cancel]");
    if (cancel) { cancel.closest("dialog").close(); return; }
    var open = event.target.closest("[data-captation-quality]");
    if (!open || open.disabled) return;
    var data = new FormData(), dialog = open.closest("[data-commercial-captation-quality]").querySelector("[data-captation-quality-dialog]");
    data.set("id", open.getAttribute("data-captation-quality"));
    data.set("operacion", open.getAttribute("data-captation-quality-line"));
    open.disabled = true;
    send("commercial_captation_quality_form", data).then(function (result) {
      dialog.innerHTML = result.html;
      dialog.showModal();
    }).catch(function (problem) { toast("error", problem.message); }).finally(function () { open.disabled = false; });
  });

  document.addEventListener("submit", function (event) {
    var form = event.target;
    if (!form.matches || !form.matches("[data-captation-quality-form]")) return;
    event.preventDefault();
    var dialog = form.closest("dialog"), root = dialog.closest("[data-commercial-captation-quality]"), error = form.querySelector("[data-captation-quality-error]"), submit = form.querySelector('[type="submit"]'), data = new FormData(form);
    error.hidden = true;
    submit.disabled = true;
    var job = function () { return send("commercial_captation_quality_save", data); };
    var files = Array.prototype.some.call(form.querySelectorAll('input[type="file"]'), function (input) { return input.files.length; });
    (files && window.SCMLoader ? window.SCMLoader.run({ title: "Guardando la evaluación", detail: "Subimos los soportes.", icon: "pdf" }, job) : job()).then(function (result) {
      dialog.close();
      toast("success", result.message || "Guardado.");
      // El filtro que está puesto se conserva.
      var filter = root.querySelector("[data-commercial-properties-filter-form]");
      if (filter && filter.requestSubmit) filter.requestSubmit();
    }).catch(function (problem) {
      error.textContent = problem.message;
      error.hidden = false;
      error.scrollIntoView({ block: "nearest" });
    }).finally(function () { submit.disabled = false; });
  });
})();
