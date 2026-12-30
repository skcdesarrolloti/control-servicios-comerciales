(function () {
  "use strict";
  // Origen y canal de la tarea (SCM\Commercial\Medios\TaskOrigin): se corrigen con soporte y motivo; el medio no cambia.
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var FIELD = "mt-1 w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface font-normal";

  function esc(text) { var node = document.createElement("span"); node.textContent = String(text == null ? "" : text); return node.innerHTML.replace(/"/g, "&quot;"); }
  function send(action, body) {
    body.set("action", action);
    body.set("nonce", runtime.nonce || "");
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta del servidor."); }).then(function (payload) {
        if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo completar la operación.");
        return payload.data || {};
      });
    });
  }
  function select(name, label, help, list, chosen, empty) {
    return '<label class="block text-xs font-semibold text-secondary">' + label + '<select data-origin="' + name + '" class="' + FIELD + '"><option value="">' + empty + "</option>" + Object.keys(list).map(function (key) {
      return '<option value="' + esc(key) + '"' + (key === chosen ? " selected" : "") + ">" + esc(list[key]) + "</option>";
    }).join("") + "</select>" + (help ? '<span class="mt-1 block text-[11px] leading-snug font-normal">' + help + "</span>" : "") + "</label>";
  }
  // Por qué campaña llegó (SCM\Commercial\Attribution\CampaignEvents); solo le sale a quien la puede anotar.
  function campaign(data) {
    var info = data.campanas;
    if (!info) return "";
    var options = Object.assign({}, info.opciones);
    if (info.contactos.length) options.ninguna = "No llegó por una campaña (quitar lo anotado)";
    return '<div class="p-3 rounded-2xl border border-surface-container space-y-3" data-origin-campaign><div class="grid grid-cols-1 sm:grid-cols-2 gap-3">' + select("campana", "Campaña", "Si la referencia venía en la llamada, ya está anotada.", options, "", Object.keys(info.opciones).length ? "Sin cambios" : "No hay campañas activas") +
      '<label class="block text-xs font-semibold text-secondary">Cuándo nos contactó por ella<input type="datetime-local" data-origin="campana_fecha" class="' + FIELD + '"></label>' +
      (Object.keys(info.publicaciones || {}).length ? select("pieza", "Publicación", "La que vio, si se sabe.", info.publicaciones, "", "No se sabe") : "") + "</div>" +
      info.contactos.map(function (item) {
        return '<p class="text-xs text-secondary"><strong class="text-on-surface">' + esc(item.campana) + "</strong> · " + esc(item.fecha) + " · " + esc(item.soporte) + (item.motivo ? ". " + esc(item.motivo) : "") + "</p>";
      }).join("") + "</div>";
  }
  function markup(data) {
    return '<div class="space-y-3 text-left" data-task-origin>' +
      '<div class="p-3 rounded-2xl border border-surface-container text-sm"><span class="block text-xs text-secondary">Medio registrado</span><strong class="text-on-surface">' + esc(data.medio || "Sin medio") + "</strong>" + (data.nota && !data.corregido ? '<span class="block text-xs text-secondary">' + esc(data.nota) + "</span>" : "") + "</div>" +
      '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">' + select("origen", "Origen", "Dónde nos conoció.", data.origenes, data.origen, "Por confirmar") + select("canal", "Canal", "Por dónde nos escribió o llamó.", data.canales, data.canal, "Por confirmar") + "</div>" + campaign(data) +
      '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">' + select("soporte", "¿Cómo lo sabemos? *", "", data.soportes, "", "Selecciona") +
      '<label class="block text-xs font-semibold text-secondary">Motivo del cambio *<input type="text" maxlength="500" data-origin="motivo" class="' + FIELD + '" placeholder="Ej.: vio el anuncio en Instagram"></label></div>' +
      '<p class="text-xs text-secondary">El medio registrado no cambia. Esto solo corrige cómo se cuenta la tarea en los informes.</p>' +
      (data.historial.length ? '<details class="p-3 rounded-2xl border border-surface-container"><summary class="cursor-pointer text-sm font-bold text-on-surface">Correcciones (' + data.historial.length + ")</summary>" + data.historial.map(function (item) {
        return '<p class="py-2 border-t border-surface-container text-xs text-secondary"><strong class="text-on-surface">' + esc(item.texto) + "</strong><span class=\"block\">" + esc(item.soporte) + ". " + esc(item.motivo) + '</span><span class="block">' + esc(item.fecha) + " · " + esc(item.quien) + "</span></p>";
      }).join("") + "</details>" : "") + "</div>";
  }
  function save(task) {
    var body = new FormData();
    body.set("ticket_pk", task);
    window.Swal.getPopup().querySelectorAll("[data-origin]").forEach(function (item) { body.set(item.getAttribute("data-origin"), item.value.trim()); });
    return send("commercial_ticket_origin_save", body).catch(function (error) { window.Swal.showValidationMessage(error.message); return false; });
  }
  function open(button) {
    if (!window.Swal) return;
    var task = button.getAttribute("data-commercial-task-origin");
    var body = new FormData();
    body.set("ticket_pk", task);
    button.disabled = true;
    send("commercial_ticket_origin", body).then(function (data) {
      return window.Swal.fire({
        title: "Origen y canal", html: markup(data), width: 640, focusConfirm: false, showCancelButton: true, confirmButtonText: "Guardar", cancelButtonText: "Cerrar", confirmButtonColor: "#735c00", showLoaderOnConfirm: true,
        // Al escribir y no al salir del campo: si no, el botón se mueve justo al hacer clic en Guardar.
        didOpen: function (popup) { popup.addEventListener("input", function () { window.Swal.resetValidationMessage(); }); },
        preConfirm: function () { return save(task); },
      });
    }).then(function (answer) {
      if (!answer.isConfirmed) return;
      if (window.SCMCommercialReloadCase) window.SCMCommercialReloadCase(task);
      window.Swal.fire({ toast: true, position: "top-end", icon: "success", title: answer.value.message, showConfirmButton: false, timer: 3500 });
    }).catch(function (error) {
      window.Swal.fire({ icon: "error", title: "No se pudo abrir el origen", text: error.message });
    }).finally(function () { button.disabled = false; });
  }
  document.addEventListener("click", function (event) {
    var button = event.target.closest && event.target.closest("[data-commercial-task-origin]");
    if (button) open(button);
  });
})();
