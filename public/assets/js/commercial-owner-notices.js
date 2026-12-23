/**
 * Inmuebles › Avisos a propietarios: «Pedir aprobación» deja el informe de un inmueble por aprobar (commercial_owner_notice_send),
 * «Revisar y aprobar» lo envía o lo devuelve (commercial_owner_report_review, _approve y _return), «Hacer revisión» guarda qué se
 * hace con el inmueble días después (commercial_owner_review_open y _done) y «Registrar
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
  // El informe que se está mirando: solo se aprueba ese (huella).
  var approval = { id: 0, huella: "" };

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

  // El listado se reemplaza al recargarlo: el resultado se dice en el nuevo.
  function sayAfterReload(old, text) {
    var watcher = new MutationObserver(function () {
      var fresh = document.querySelector("[data-commercial-owner-notices]");
      if (!fresh || fresh === old) return;
      watcher.disconnect();
      say(fresh, text, false);
    });
    watcher.observe(app, { childList: true, subtree: true });
    window.setTimeout(function () { watcher.disconnect(); }, 20000);
  }

  // Abre un popup con lo que responde el servidor (titulo, estado, html).
  function open(button, selector, title, detail, action, id) {
    var root = button.closest("[data-commercial-owner-notices]");
    button.disabled = true;
    return run(title, detail, function () { return post(action, { id: String(id) }); }).then(function (data) {
      var dialog = root.querySelector(selector);
      dialog.querySelector("form").reset();
      dialog.querySelector("[data-owner-dialog-title]").textContent = data.titulo || "";
      dialog.querySelector("[data-owner-dialog-state]").textContent = data.estado || "";
      dialog.querySelector("[data-owner-dialog-body]").innerHTML = data.html || "";
      dialog.querySelector("[data-owner-dialog-error]").hidden = true;
      dialog.showModal();
      dialog.scrollTop = 0;
      return { data: data, dialog: dialog };
    }).catch(function (error) { say(root, error.message, true); return null; }).finally(function () { button.disabled = false; });
  }

  // Devolver pide el motivo: el primer clic lo muestra y el segundo lo envía.
  function returning(dialog, on) {
    dialog.querySelector("[data-owner-return]").hidden = !on;
    dialog.querySelector('[type="submit"]').hidden = on;
    dialog.querySelector("[data-owner-return-open] span:last-child").textContent = on ? "Devolver al consultor/a" : "Devolver";
  }

  function finish(dialog, title, detail, action, values) {
    var root = dialog.closest("[data-commercial-owner-notices]");
    var error = dialog.querySelector("[data-owner-dialog-error]");
    var buttons = dialog.querySelectorAll("form button");
    error.hidden = true;
    buttons.forEach(function (button) { button.disabled = true; });
    return run(title, detail, function () { return post(action, values); }).then(function (data) {
      dialog.close();
      sayAfterReload(root, data.message || "Guardado.");
      reload(root);
    }).catch(function (problem) {
      error.textContent = problem.message;
      error.hidden = false;
    }).finally(function () { buttons.forEach(function (button) { button.disabled = false; }); });
  }

  document.addEventListener("click", function (event) {
    if (!event.target.closest) return;
    var check = event.target.closest("[data-owner-approval]");
    if (check) {
      approval = { id: Number(check.getAttribute("data-owner-approval")) || 0, huella: "" };
      open(check, "[data-owner-approval-dialog]", "Preparando el informe", "Traemos las cifras de Reportes.", "commercial_owner_report_review", approval.id).then(function (result) {
        if (!result) return;
        approval.huella = result.data.huella || "";
        returning(result.dialog, false);
      });
      return;
    }
    var back = event.target.closest("[data-owner-return-open]");
    if (back) {
      var box = back.closest("dialog");
      var reason = box.querySelector('[name="motivo"]');
      if (box.querySelector("[data-owner-return]").hidden) { returning(box, true); reason.focus(); return; }
      finish(box, "Devolviendo el informe", "Le avisamos al consultor/a.", "commercial_owner_report_return", { id: String(approval.id), motivo: reason.value });
      return;
    }
    var review = event.target.closest("[data-owner-review]");
    if (review) {
      current = Number(review.getAttribute("data-owner-review")) || 0;
      open(review, "[data-owner-review-dialog]", "Preparando la revisión", "Comparamos el informe con las cifras de hoy.", "commercial_owner_review_open", current);
      return;
    }
    var send = event.target.closest("[data-owner-notice-send]");
    if (send) {
      var root = send.closest("[data-commercial-owner-notices]");
      send.disabled = true;
      run("Preparando el informe", "Queda por aprobar. Todavía no se le escribe al propietario.", function () {
        return post("commercial_owner_notice_send", { codigo: send.getAttribute("data-owner-notice-send") });
      }).then(function (data) {
        say(root, data.message || "Quedó por aprobar.", false);
        var row = send.closest("tr");
        send.replaceWith(document.createTextNode("Por aprobar"));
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
    var target = event.target;
    if (target.matches && target.matches("[data-owner-approval-form]")) {
      event.preventDefault();
      finish(target.closest("dialog"), "Enviando el informe", "Le escribimos por correo y WhatsApp.", "commercial_owner_report_approve", { id: String(approval.id), huella: approval.huella });
      return;
    }
    if (target.matches && target.matches("[data-owner-review-form]")) {
      event.preventDefault();
      finish(target.closest("dialog"), "Guardando la revisión", "Queda en el historial del inmueble.", "commercial_owner_review_done", { id: String(current), resultado: target.elements.namedItem("resultado").value, nota: target.elements.namedItem("nota").value });
      return;
    }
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
