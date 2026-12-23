/**
 * Inmuebles › Avisos a propietarios: «Avisar» envía el aviso de un inmueble (commercial_owner_notice_send) y «Registrar
 * respuesta» guarda lo que el propietario dijo por teléfono (commercial_owner_notice_register). «Ver informe» muestra el
 * informe de promoción que se envió o el que saldría hoy (commercial_owner_notice_report) y su PDF (informe-inmueble.php). Actualizar y despublicar
 * los atiende commercial-dashboard.js. Delegado: sirve con el listado recargado.
 */
(function () {
  "use strict";
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var current = 0;

  async function post(action, values) {
    var data = new FormData();
    data.set("action", action);
    data.set("nonce", runtime.nonce || "");
    Object.keys(values).forEach(function (key) { data.set(key, values[key]); });
    var response = await fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: data, credentials: "same-origin" });
    var payload;
    try { payload = await response.json(); } catch (_error) { throw new Error("No se pudo procesar la respuesta. Intenta de nuevo."); }
    if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo guardar.");
    return payload.data || {};
  }

  function run(title, detail, work) {
    return Promise.resolve(window.SCMLoader ? window.SCMLoader.run({ title: title, detail: detail, icon: "pdf" }, work) : work());
  }

  // Recarga el listado con el estado elegido (la navegación del panel).
  function reload(root) {
    var active = root && root.querySelector('[data-commercial-filter-link][aria-current="true"]');
    if (active) active.click(); else window.location.reload();
  }

  function say(root, text, failed) {
    var note = root.querySelector("[data-owner-notice-status]");
    if (!note) {
      note = document.createElement("p");
      note.setAttribute("data-owner-notice-status", "");
      note.setAttribute("role", "status");
      root.prepend(note);
    }
    note.className = "text-xs font-semibold rounded-2xl px-4 py-3 " + (failed ? "bg-error-container text-error" : "bg-primary/10 text-on-surface");
    note.textContent = text;
  }

  document.addEventListener("click", function (event) {
    if (!event.target.closest) return;
    var send = event.target.closest("[data-owner-notice-send]");
    if (send) {
      var root = send.closest("[data-commercial-owner-notices]");
      send.disabled = true;
      run("Enviando el aviso", "Le escribimos por correo y WhatsApp.", function () {
        return post("commercial_owner_notice_send", { codigo: send.getAttribute("data-owner-notice-send") });
      }).then(function (data) {
        say(root, data.message || "Aviso enviado.", false);
        var row = send.closest("tr");
        send.replaceWith(document.createTextNode("Avisado"));
        if (row) row.setAttribute("data-owner-notice-sent", "");
      }).catch(function (error) { say(root, error.message, true); send.disabled = false; });
      return;
    }
    var register = event.target.closest("[data-owner-notice-register]");
    if (register) {
      var dialog = register.closest("[data-commercial-owner-notices]").querySelector("[data-owner-notice-dialog]");
      current = Number(register.getAttribute("data-owner-notice-register")) || 0;
      dialog.querySelector("[data-owner-notice-form]").reset();
      dialog.querySelector("[data-owner-notice-label]").textContent = register.getAttribute("data-label") || "";
      dialog.querySelector("[data-owner-notice-price]").hidden = true;
      dialog.querySelector("[data-owner-notice-how]").hidden = true;
      dialog.querySelector("[data-owner-notice-error]").hidden = true;
      dialog.showModal();
      return;
    }
    var report = event.target.closest("[data-owner-report]");
    if (report) {
      var box = report.closest("[data-commercial-owner-notices]");
      var code = report.getAttribute("data-owner-report");
      report.disabled = true;
      run("Preparando el informe", "Traemos las cifras de Reportes.", function () {
        return post("commercial_owner_notice_report", { codigo: code });
      }).then(function (data) {
        var view = box.querySelector("[data-owner-report-dialog]");
        var pdf = view.querySelector("[data-owner-report-pdf]");
        view.querySelector("[data-owner-report-title]").textContent = data.titulo + (data.precio ? " · " + data.precio : "");
        view.querySelector("[data-owner-report-state]").textContent = data.estado || "";
        view.querySelector("[data-owner-report-body]").innerHTML = data.html || "";
        pdf.href = pdf.getAttribute("data-base") + encodeURIComponent(code);
        pdf.setAttribute("data-scm-loader-download", "informe-promocion-" + code + ".pdf");
        view.showModal();
      }).catch(function (error) { say(box, error.message, true); }).finally(function () { report.disabled = false; });
      return;
    }
    var cancel = event.target.closest("[data-owner-notice-cancel]");
    if (cancel) cancel.closest("dialog").close();
  });

  document.addEventListener("change", function (event) {
    var form = event.target.closest && event.target.closest("[data-owner-notice-form]");
    if (!form || event.target.name !== "respuesta") return;
    form.querySelector("[data-owner-notice-price]").hidden = event.target.value !== "cambios" && event.target.value !== "precio";
    form.querySelector("[data-owner-notice-how]").hidden = event.target.value !== "arrendado";
  });

  document.addEventListener("submit", function (event) {
    var form = event.target.closest && event.target.closest("[data-owner-notice-form]");
    if (!form) return;
    event.preventDefault();
    var dialog = form.closest("dialog");
    var error = form.querySelector("[data-owner-notice-error]");
    var fields = form.elements;
    error.hidden = true;
    if (!fields.namedItem("respuesta").value) { error.textContent = "Elige qué respondió."; error.hidden = false; return; }
    var submit = form.querySelector('[type="submit"]');
    submit.disabled = true;
    run("Guardando la respuesta", "Queda en el historial del inmueble.", function () {
      return post("commercial_owner_notice_register", { id: String(current), respuesta: fields.namedItem("respuesta").value, precio: fields.namedItem("precio").value, como: fields.namedItem("como").value, detalle: fields.namedItem("detalle").value });
    }).then(function () {
      dialog.close();
      reload(dialog.closest("[data-commercial-owner-notices]"));
    }).catch(function (problem) {
      error.textContent = problem.message;
      error.hidden = false;
    }).finally(function () { submit.disabled = false; });
  });
})();
