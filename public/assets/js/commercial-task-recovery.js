(function () {
  "use strict";
  // Recuperación de Mercadeo (SCM\Commercial\Recovery\MarketingRecoveries): en una tarea perdida o postergada, qué se hizo con
  // el cliente, con su soporte. Si terminó en negocio y cuánto ingresó lo cuenta Reportes.
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var FIELD = "mt-1 w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface font-normal";

  function esc(text) { var node = document.createElement("span"); node.textContent = String(text == null ? "" : text); return node.innerHTML.replace(/"/g, "&quot;"); }
  function send(action, task, extra) {
    var body = new FormData();
    body.set("action", action);
    body.set("nonce", runtime.nonce || "");
    body.set("ticket_pk", task);
    Object.keys(extra || {}).forEach(function (key) { body.set(key, extra[key]); });
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta del servidor."); }).then(function (payload) {
        if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo completar la operación.");
        return payload.data || {};
      });
    });
  }
  function choices(data) {
    var keys = Object.keys(data.soportes);
    if (data.responsable) return '<p class="p-3 rounded-2xl bg-surface-container-low text-sm text-secondary">Eres el responsable de esta tarea: retomarla es tu trabajo normal y no cuenta como recuperación de Mercadeo.</p>';
    if (!keys.length && data.registradas.some(function (item) { return !item.quitada; })) return "";
    if (!keys.length) return '<p class="p-3 rounded-2xl bg-surface-container-low text-sm text-secondary">Todavía no hay nada tuyo con este cliente después de esa fecha. Contáctalo, usa <strong class="text-on-surface">Registrar gestión</strong> y vuelve aquí.</p>';
    return '<fieldset class="space-y-2"><legend class="text-xs font-semibold text-secondary">¿Qué hiciste con el cliente? *</legend>' + keys.map(function (key) {
      return '<label class="flex items-start gap-2 p-3 rounded-2xl border border-surface-container text-sm text-on-surface cursor-pointer"><input type="radio" name="soporte" value="' + esc(key) + '" class="mt-1"' + (keys.length === 1 ? " checked" : "") + "><span>" + esc(data.soportes[key]) + "</span></label>";
    }).join("") + "</fieldset>";
  }
  function saved(data) {
    if (!data.registradas.length) return "";
    return '<div class="p-3 rounded-2xl border border-surface-container"><p class="text-sm font-bold text-on-surface">Ya anotadas</p>' + data.registradas.map(function (item) {
      return '<div class="py-2 border-t border-surface-container flex items-start justify-between gap-3 text-xs text-secondary"><span><strong class="text-on-surface">' + esc(item.texto) + "</strong><span class=\"block\">" + esc(item.fecha) + " · " + esc(item.quien) + "</span>" +
        (item.quitada ? '<span class="block">Quitada por ' + esc(item.quitada) + "</span>" : "") + "</span>" +
        (item.quitar ? '<button type="button" class="shrink-0 px-3 py-1.5 rounded-full bg-surface-container text-on-surface font-semibold cursor-pointer" data-recovery-remove="' + esc(item.id) + '">Quitar</button>' : "") + "</div>";
    }).join("") + "</div>";
  }
  function markup(data) {
    return '<div class="space-y-3 text-left" data-task-recovery><div class="p-3 rounded-2xl border border-surface-container text-sm"><span class="block text-xs text-secondary">Qué hay que recuperar</span><strong class="text-on-surface">' + esc(data.perdida) + "</strong></div>" +
      choices(data) + saved(data) + '<p class="text-xs text-secondary">No cambia la tarea ni le llega al cliente. Cuenta como negocio recuperado solo si después se reactiva y termina en contrato o venta.</p></div>';
  }
  function done(task, message) {
    if (window.SCMCommercialReloadCase) window.SCMCommercialReloadCase(task);
    window.Swal.fire({ toast: true, position: "top-end", icon: "success", title: message, showConfirmButton: false, timer: 3500 });
  }
  function remove(task, id) {
    window.Swal.fire({
      title: "Quitar la intervención", html: '<label class="block text-left text-xs font-semibold text-secondary">¿Por qué la quitas? *<input type="text" maxlength="300" data-recovery-reason class="' + FIELD + '" placeholder="Ej.: era de otro cliente"></label>', focusConfirm: false,
      showCancelButton: true, confirmButtonText: "Quitar", cancelButtonText: "Cancelar", confirmButtonColor: "#735c00", showLoaderOnConfirm: true,
      preConfirm: function () {
        return send("commercial_ticket_recovery_save", task, { quitar: id, motivo: window.Swal.getPopup().querySelector("[data-recovery-reason]").value.trim() }).catch(function (error) { window.Swal.showValidationMessage(error.message); return false; });
      },
    }).then(function (answer) { if (answer.isConfirmed) done(task, answer.value.message); });
  }
  function open(button) {
    if (!window.Swal) return;
    var task = button.getAttribute("data-commercial-task-recovery");
    button.disabled = true;
    send("commercial_ticket_recovery", task).then(function (data) {
      return window.Swal.fire({
        title: "Recuperación de Mercadeo", html: markup(data), width: 600, focusConfirm: false, showCancelButton: true, showConfirmButton: Object.keys(data.soportes).length > 0, confirmButtonText: "Guardar", cancelButtonText: "Cerrar", confirmButtonColor: "#735c00", showLoaderOnConfirm: true,
        didOpen: function (popup) {
          popup.addEventListener("change", function () { window.Swal.resetValidationMessage(); });
          popup.addEventListener("click", function (event) {
            var target = event.target.closest("[data-recovery-remove]");
            if (target) remove(task, target.getAttribute("data-recovery-remove"));
          });
        },
        preConfirm: function () {
          var chosen = window.Swal.getPopup().querySelector('input[name="soporte"]:checked');
          return send("commercial_ticket_recovery_save", task, { soporte: chosen ? chosen.value : "" }).catch(function (error) { window.Swal.showValidationMessage(error.message); return false; });
        },
      });
    }).then(function (answer) {
      if (answer.isConfirmed) done(task, answer.value.message);
    }).catch(function (error) {
      window.Swal.fire({ icon: "error", title: "No se pudo abrir", text: error.message });
    }).finally(function () { button.disabled = false; });
  }
  document.addEventListener("click", function (event) {
    var button = event.target.closest && event.target.closest("[data-commercial-task-recovery]");
    if (button) open(button);
  });
})();
