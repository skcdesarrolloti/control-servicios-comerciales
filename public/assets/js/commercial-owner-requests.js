/**
 * Inmuebles › Solicitudes del propietario: "Atender" abre un popup con lo que pide el propietario y sus salidas. Actualizar,
 * editar, publicar y despublicar son los mismos botones de la tarjeta del inmueble, que atiende commercial-dashboard.js (la
 * respuesta se escribe en ese formulario); "Solo responder" envía la respuesta y cierra la solicitud
 * (commercial_owner_request_close). Delegado: sirve con el listado recargado.
 */
(function () {
  "use strict";
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var current = 0;

  function dialogOf(node) {
    var root = node.closest("[data-commercial-owner-requests]");
    return root ? root.querySelector("[data-commercial-owner-request-dialog]") : null;
  }

  function showAnswer(dialog, visible) {
    dialog.querySelector("[data-commercial-owner-request-answer]").hidden = !visible;
    dialog.querySelector("[data-commercial-owner-request-submit]").hidden = !visible;
    var reply = dialog.querySelector("[data-commercial-owner-request-reply]");
    if (reply) reply.setAttribute("aria-expanded", String(visible));
    if (visible) dialog.querySelector('[name="respuesta"]').focus();
  }

  async function close(id, answer) {
    var data = new FormData();
    data.set("action", "commercial_owner_request_close");
    data.set("nonce", runtime.nonce || "");
    data.set("id", String(id));
    data.set("respuesta", answer);
    var response = await fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: data, credentials: "same-origin" });
    var payload;
    try { payload = await response.json(); } catch (_error) { throw new Error("No se pudo procesar la respuesta. Intenta de nuevo."); }
    if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo cerrar la solicitud.");
    return payload.data || {};
  }

  document.addEventListener("click", function (event) {
    var button = event.target.closest && event.target.closest("[data-commercial-owner-request-open]");
    if (button) {
      var dialog = dialogOf(button);
      if (!dialog) return;
      current = Number(button.getAttribute("data-commercial-owner-request-open")) || 0;
      dialog.querySelector("[data-commercial-owner-request-title]").textContent = "Atender la solicitud #" + current;
      dialog.querySelector("[data-commercial-owner-request-label]").textContent = button.getAttribute("data-request-label") || "";
      var body = dialog.querySelector("[data-commercial-owner-request-body]");
      var template = button.parentNode.querySelector("[data-commercial-owner-request-template]");
      body.replaceChildren(template ? template.content.cloneNode(true) : "");
      dialog.querySelector("[data-commercial-owner-request-form]").reset();
      dialog.querySelector("[data-commercial-owner-request-error]").hidden = true;
      dialog.showModal();
      // Si no hay nada que hacer sobre el inmueble (o no tiene el permiso), solo queda responder.
      showAnswer(dialog, !body.querySelector("[data-commercial-owner-request-action]"));
      return;
    }
    var reply = event.target.closest && event.target.closest("[data-commercial-owner-request-reply]");
    if (reply) { showAnswer(reply.closest("dialog"), true); return; }
    // La acción del inmueble abre su propio formulario: este popup se cierra para no taparlo.
    var action = event.target.closest && event.target.closest("[data-commercial-owner-request-action]");
    if (action) { action.closest("dialog").close(); return; }
    var cancel = event.target.closest && event.target.closest("[data-commercial-owner-request-cancel]");
    if (cancel) { var open = cancel.closest("dialog"); if (open) open.close(); }
  });

  document.addEventListener("submit", function (event) {
    var form = event.target.closest && event.target.closest("[data-commercial-owner-request-form]");
    if (!form) return;
    event.preventDefault();
    var dialog = form.closest("dialog");
    var error = dialog.querySelector("[data-commercial-owner-request-error]");
    var answer = String(form.elements.namedItem("respuesta").value || "").trim();
    if (!answer) { error.textContent = "Escribe la respuesta para el propietario."; error.hidden = false; return; }
    var submit = form.querySelector('[type="submit"]');
    submit.disabled = true;
    var work = function () { return close(current, answer); };
    var run = window.SCMLoader ? window.SCMLoader.run({ title: "Cerrando la solicitud", detail: "Guardamos la respuesta y se la enviamos al propietario.", icon: "pdf" }, work) : work();
    Promise.resolve(run).then(function () {
      dialog.close();
      // Recarga el listado con la pestaña de estado activa (la navegación del panel).
      var root = dialog.closest("[data-commercial-owner-requests]");
      var active = root && root.querySelector('[data-commercial-filter-link][aria-current="true"]');
      if (active) active.click(); else window.location.reload();
    }).catch(function (err) {
      error.textContent = err.message;
      error.hidden = false;
    }).finally(function () { submit.disabled = false; });
  });
})();
