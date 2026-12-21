(function () {
  "use strict";
  // Sugerir barrios en la tarea: barrios cercanos con inmuebles que cumplen lo que busca el cliente y lo que él responde
  // (SCM\Commercial\Neighborhoods\NeighborhoodSuggester). No le escribe al cliente: el mensaje se copia y se revisa.
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var ANSWERS = [["aceptado", "Lo acepta"], ["descartado", "No le sirve"], ["sin_respuesta", "No respondió"]];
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
  function count(total) { return total + (total === 1 ? " inmueble" : " inmuebles"); }

  function card(place) {
    return '<fieldset class="p-3 rounded-2xl bg-surface-container-low border border-surface-container" data-neighborhood-row="' + esc(place.id) + '">' +
      '<legend class="sr-only">' + esc(place.barrio) + "</legend>" +
      '<div class="flex flex-wrap items-baseline justify-between gap-x-3"><strong class="text-sm text-on-surface">' + esc(place.barrio) + (place.ciudad ? ' <span class="font-normal text-secondary">· ' + esc(place.ciudad) + "</span>" : "") + '</strong><span class="text-xs font-semibold text-primary">' + count(place.inmuebles) + " desde " + esc(place.desde) + "</span></div>" +
      '<p class="text-xs text-secondary">' + esc(place.motivo) + "</p>" +
      '<div class="flex flex-wrap gap-2 mt-2">' + ANSWERS.map(function (answer) {
        return '<label class="cursor-pointer"><input type="radio" class="peer sr-only" name="barrio-' + esc(place.id) + '" value="' + answer[0] + '"><span class="inline-flex px-3 py-1.5 rounded-full text-xs font-semibold bg-surface-container text-on-surface border border-outline-variant/40 peer-checked:bg-inverse-surface peer-checked:text-on-secondary peer-focus-visible:ring-2 peer-focus-visible:ring-primary">' + answer[1] + "</span></label>";
      }).join("") + "</div></fieldset>";
  }

  function markup(data) {
    var asked = (data.pedidos || []).map(function (place) { return esc(place.barrio) + " (" + (place.inmuebles ? count(place.inmuebles) : "ninguno") + ")"; }).join(", ");
    var html = '<div class="space-y-3 text-left" data-neighborhoods>' +
      '<div class="p-3 rounded-2xl border border-surface-container text-sm"><strong class="block text-on-surface">' + esc(data.busca) + "</strong>" +
      (asked ? '<span class="block text-xs text-secondary">Disponibles hoy en: ' + asked + "</span>" : '<span class="block text-xs text-secondary">Le sirve cualquier zona.</span>') +
      (data.avisos || []).map(function (text) { return '<span class="flex items-start gap-1 mt-1 text-xs text-secondary"><span class="material-symbols-outlined text-[15px] text-primary" aria-hidden="true">info</span><span>' + esc(text) + "</span></span>"; }).join("") + "</div>";
    if (!data.sugeridos.length) {
      html += '<div class="p-5 rounded-2xl bg-surface-container-low text-center text-sm text-secondary"><span class="material-symbols-outlined text-[28px] text-primary" aria-hidden="true">location_off</span><strong class="block text-on-surface">No hay otros barrios para sugerir</strong>Hoy no hay inmuebles cercanos que cumplan. Si ya le avisaste al cliente, déjalo en Registrar gestión › No hay oferta compatible.</div>';
    } else {
      html += '<p class="text-xs text-secondary">Pregúntale al cliente y marca qué respondió. Solo los que acepta se agregan a los barrios que pide.</p>' + data.sugeridos.map(card).join("") +
        '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3"><label class="block text-xs font-semibold text-secondary">Por dónde le preguntaste *<select data-neighborhood-channel class="' + FIELD + '"><option value="">Selecciona</option>' + ["Llamada", "WhatsApp", "Correo", "Presencial"].map(function (name) { return "<option>" + name + "</option>"; }).join("") + "</select></label>" +
        '<label class="block text-xs font-semibold text-secondary">Algo más que dijo<input type="text" maxlength="300" data-neighborhood-detail class="' + FIELD + '" placeholder="Ej.: que quede cerca al colegio"></label></div>';
    }
    if ((data.respondidos || []).length) html += '<p class="text-xs text-secondary"><strong class="text-on-surface">Ya le preguntaron:</strong> ' + data.respondidos.map(function (row) { return esc(row.barrio) + " (" + esc(row.respuesta.toLowerCase()) + ")"; }).join(", ") + "</p>";
    return html + "</div>";
  }

  function copy(text) {
    var button = window.Swal.getDenyButton();
    return navigator.clipboard.writeText(text).then(function () { button.textContent = "Mensaje copiado"; return false; })
      .catch(function () { window.Swal.showValidationMessage("El navegador no dejó copiar el mensaje."); return false; });
  }

  function save(task) {
    var popup = window.Swal.getPopup();
    var body = new FormData();
    var marked = 0;
    popup.querySelectorAll("[data-neighborhood-row]").forEach(function (row) {
      var answer = row.querySelector("input:checked");
      if (!answer) return;
      marked++;
      body.append("respuestas[" + row.getAttribute("data-neighborhood-row") + "]", answer.value);
    });
    if (!marked) { window.Swal.showValidationMessage("Marca qué respondió el cliente en al menos un barrio."); return false; }
    var channel = popup.querySelector("[data-neighborhood-channel]");
    if (!channel.value) { window.Swal.showValidationMessage("Elige por dónde le preguntaste al cliente."); channel.focus(); return false; }
    body.set("ticket_pk", task);
    body.set("canal", channel.value);
    body.set("detalle", popup.querySelector("[data-neighborhood-detail]").value);
    return send("commercial_ticket_neighborhoods_answer", body).catch(function (error) { window.Swal.showValidationMessage(error.message); return false; });
  }

  function open(button) {
    if (!window.Swal) return;
    var task = button.getAttribute("data-commercial-neighborhoods");
    var body = new FormData();
    body.set("ticket_pk", task);
    button.disabled = true;
    if (window.SCMLoader) window.SCMLoader.show({ title: "Buscando barrios", detail: "Revisando qué inmuebles cumplen con lo que busca el cliente." });
    send("commercial_ticket_neighborhoods", body).then(function (data) {
      if (window.SCMLoader) window.SCMLoader.hide();
      var any = data.sugeridos.length > 0;
      return window.Swal.fire({
        title: "Barrios sugeridos", html: markup(data), width: 640, focusConfirm: false, showConfirmButton: any, showDenyButton: any, showCancelButton: true, confirmButtonText: "Guardar respuestas", denyButtonText: "Copiar mensaje para el cliente", cancelButtonText: "Cerrar",
        confirmButtonColor: "#735c00", denyButtonColor: "#0b2a5b", showLoaderOnConfirm: true,
        didOpen: function (popup) { popup.addEventListener("change", function () { window.Swal.resetValidationMessage(); }); },
        preConfirm: function () { return save(task); }, preDeny: function () { return copy(data.mensaje); },
      });
    }).then(function (answer) {
      if (!answer.isConfirmed) return;
      if (window.SCMCommercialReloadCase) window.SCMCommercialReloadCase(task);
      window.Swal.fire({ toast: true, position: "top-end", icon: "success", title: answer.value.message, showConfirmButton: false, timer: 3500 });
    }).catch(function (error) {
      if (window.SCMLoader) window.SCMLoader.hide();
      window.Swal.fire({ icon: "error", title: "No se pudieron sugerir barrios", text: error.message });
    }).finally(function () { button.disabled = false; });
  }

  document.addEventListener("click", function (event) {
    var button = event.target.closest && event.target.closest("[data-commercial-neighborhoods]");
    if (button) open(button);
  });
})();
