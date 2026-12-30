(function () {
  "use strict";
  // Quién recomendó el caso (SCM\Commercial\Medios\TaskReferrals): lo anota quien atiende y lo verifica otra persona.
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var FIELD = "mt-1 w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface font-normal";
  var LABEL = "block text-xs font-semibold text-secondary";

  function esc(text) { var node = document.createElement("span"); node.textContent = String(text == null ? "" : text); return node.innerHTML.replace(/"/g, "&quot;"); }
  function send(action, fields) {
    var body = new FormData();
    Object.keys(fields).forEach(function (key) { body.set(key, fields[key]); });
    body.set("action", action);
    body.set("nonce", runtime.nonce || "");
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta del servidor."); }).then(function (payload) {
        if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo completar la operación.");
        return payload.data || {};
      });
    });
  }
  function options(list, chosen) {
    return '<option value="">Selecciona</option>' + Object.keys(list).map(function (key) { return '<option value="' + esc(key) + '"' + (String(key) === String(chosen) ? " selected" : "") + ">" + esc(list[key]) + "</option>"; }).join("");
  }
  function line(item) {
    return '<p class="py-2 border-t border-surface-container text-xs text-secondary"><strong class="text-on-surface">' + esc(item.texto) + "</strong> · " + esc(item.situacion) + '<span class="block">' + esc(item.papel) + " · Recomendó el " + esc(item.recomendado) + '</span><span class="block">' + esc(item.nota) + '</span><span class="block">' + esc(item.fecha) + " · " + esc(item.quien) + "</span></p>";
  }
  function markup(data) {
    var now = data.actual, start = now || {}, ally = now ? { id: now.aliado, texto: now.texto } : null;
    return '<div class="space-y-3 text-left" data-task-referral><input type="hidden" data-ref="revision" value="' + (now ? now.revision : 0) + '">' +
      (now ? '<div class="p-3 rounded-2xl border border-surface-container text-sm"><span class="block text-xs text-secondary">' + esc(now.situacion) + '</span><strong class="text-on-surface">' + esc(now.texto) + '</strong><span class="block text-xs text-secondary">' + esc(now.papel) + ". " + esc(now.nota) + "</span></div>" : "") +
      (data.pista ? '<p class="text-xs text-secondary">La tarea ya tenía a ' + esc(data.pista.texto) + '. Confirma que fue quien recomendó. <button type="button" class="font-bold text-primary underline" data-ref-pick="' + data.pista.id + '" data-text="' + esc(data.pista.texto) + '">Elegir</button></p>' : "") +
      '<label class="' + LABEL + '">Aliado del Club PPH *<input type="search" data-ref-search autocomplete="off" class="' + FIELD + '" placeholder="Nombre, número o tarjeta"></label><div data-ref-results class="space-y-1"></div>' +
      '<input type="hidden" data-ref="aliado" value="' + (ally ? ally.id : "") + '"><p class="text-sm text-on-surface" data-ref-chosen>' + (ally ? "Elegido: " + esc(ally.texto) : "") + "</p>" +
      '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3"><label class="' + LABEL + '">Qué era de SuCasa cuando recomendó *<select data-ref="actor" class="' + FIELD + '">' + options(data.papeles, start.actor) + "</select></label>" +
      '<label class="' + LABEL + '">Qué día lo recomendó *<input type="date" data-ref="recomendado" max="' + esc(data.maximo) + '" value="' + esc(start.recomendado || "") + '" class="' + FIELD + '"></label>' +
      '<label class="' + LABEL + '">¿Cómo lo sabemos? *<select data-ref="soporte" class="' + FIELD + '">' + options(data.soportes, start.soporte) + "</select></label>" +
      '<label class="' + LABEL + '">Dónde se ve o quién lo dijo *<input type="text" maxlength="300" data-ref="nota" class="' + FIELD + '"></label></div>' +
      (data.verificar ? '<div class="p-3 rounded-2xl border border-surface-container space-y-2"><p class="text-xs font-semibold text-secondary">O revisa lo anotado: escribe arriba qué comprobaste y elige.</p><div class="flex flex-wrap gap-2">' +
        [["verificado", "Verificado"], ["conflicto", "No coincide"], ["quitado", "Quitar"]].map(function (item) { return '<button type="button" class="px-3 py-2 rounded-xl bg-surface-container text-on-surface text-xs font-bold" data-ref-review="' + item[0] + '">' + item[1] + "</button>"; }).join("") + "</div></div>" : "") +
      '<p class="text-xs text-secondary">El medio y el origen no cambian. Lo que anotes cuenta en los informes cuando otra persona lo verifique.</p>' +
      (data.historial.length ? '<details class="p-3 rounded-2xl border border-surface-container"><summary class="cursor-pointer text-sm font-bold text-on-surface">Historial (' + data.historial.length + ")</summary>" + data.historial.map(line).join("") + "</details>" : "") + "</div>";
  }
  function open(button) {
    if (!window.Swal) return;
    var task = button.getAttribute("data-commercial-task-referral"), timer = 0, asked = 0;
    function values(more) {
      var out = { ticket_pk: task };
      window.Swal.getPopup().querySelectorAll("[data-ref]").forEach(function (field) { out[field.getAttribute("data-ref")] = field.value.trim(); });
      return Object.assign(out, more || {});
    }
    function save(more) { return send("commercial_ticket_referral_save", values(more)).catch(function (error) { window.Swal.showValidationMessage(esc(error.message)); return false; }); }
    function saved(message) {
      if (window.SCMCommercialReloadCase) window.SCMCommercialReloadCase(task);
      window.Swal.fire({ toast: true, position: "top-end", icon: "success", title: message, showConfirmButton: false, timer: 3500 });
    }
    button.disabled = true;
    send("commercial_ticket_referral", { ticket_pk: task }).then(function (data) {
      return window.Swal.fire({
        title: "Quién recomendó", html: markup(data), width: 680, focusConfirm: false, showCancelButton: true, confirmButtonText: "Guardar", cancelButtonText: "Cerrar", confirmButtonColor: "#735c00", showLoaderOnConfirm: true,
        didOpen: function (popup) {
          popup.addEventListener("input", function (event) {
            window.Swal.resetValidationMessage();
            if (!event.target.matches("[data-ref-search]")) return;
            clearTimeout(timer);
            var text = event.target.value.trim(), turn = ++asked;
            timer = setTimeout(function () {
              send("commercial_ticket_referral", { ticket_pk: task, buscar: text }).then(function (found) {
                if (turn !== asked) return;
                popup.querySelector("[data-ref-results]").innerHTML = found.aliados.map(function (item) { return '<button type="button" class="block w-full text-left px-3 py-2 rounded-xl bg-surface-container-low text-sm text-on-surface" data-ref-pick="' + item.id + '" data-text="' + esc(item.texto) + '">' + esc(item.texto) + "</button>"; }).join("") || (text.length > 2 ? '<p class="text-xs text-secondary">No está en el Club PPH. Primero hay que registrarlo.</p>' : "");
              }).catch(function (error) { window.Swal.showValidationMessage(esc(error.message)); });
            }, 300);
          });
          popup.addEventListener("click", function (event) {
            var pick = event.target.closest("[data-ref-pick]"), review = event.target.closest("[data-ref-review]");
            if (pick) {
              popup.querySelector('[data-ref="aliado"]').value = pick.getAttribute("data-ref-pick");
              popup.querySelector("[data-ref-chosen]").textContent = "Elegido: " + pick.getAttribute("data-text");
              popup.querySelector("[data-ref-results]").innerHTML = "";
              popup.querySelector("[data-ref-search]").value = "";
            }
            if (review) {
              review.disabled = true;
              save({ estado: review.getAttribute("data-ref-review") }).then(function (done) { if (done) saved(done.message); else review.disabled = false; });
            }
          });
        },
        preConfirm: function () { return save(); },
      });
    }).then(function (answer) { if (answer.isConfirmed && answer.value) saved(answer.value.message); }).catch(function (error) {
      window.Swal.fire({ icon: "error", title: "No se pudo abrir", text: error.message });
    }).finally(function () { button.disabled = false; });
  }
  document.addEventListener("click", function (event) {
    var button = event.target.closest && event.target.closest("[data-commercial-task-referral]");
    if (button) open(button);
  });
})();
