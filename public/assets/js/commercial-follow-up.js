(function () {
  "use strict";
  // Alertas de seguimiento: la decisión de supervisión (Revisar) y el formulario Registrar gestión de la tarea.
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}

  function send(data) {
    var body = new FormData();
    Object.keys(data).forEach(function (key) { body.append(key, data[key]); });
    body.set("action", "commercial_follow_up_decide");
    body.set("nonce", runtime.nonce || "");
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta del servidor."); }).then(function (payload) {
        if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo guardar la revisión.");
        return payload.data || {};
      });
    });
  }

  function decide(button) {
    if (!window.Swal) return;
    window.Swal.fire({
      title: "Revisar la tarea #" + button.getAttribute("data-follow-up-task"),
      html: '<div class="space-y-3 text-left">' +
        '<label class="flex items-start gap-2 p-3 rounded-xl bg-surface-container-low cursor-pointer"><input type="radio" name="follow-up-decision" value="revisada" checked class="mt-1"><span class="text-sm"><strong class="block text-on-surface">Ya la revisé</strong><span class="text-secondary">La alerta sigue hasta que el consultor/a atienda la tarea.</span></span></label>' +
        '<label class="flex items-start gap-2 p-3 rounded-xl bg-surface-container-low cursor-pointer"><input type="radio" name="follow-up-decision" value="falsa_alarma" class="mt-1"><span class="text-sm"><strong class="block text-on-surface">Falsa alarma</strong><span class="text-secondary">Sí se atendió o no correspondía: la alerta se quita.</span></span></label>' +
        '<label class="block text-xs font-semibold text-secondary">Qué acordaron o qué pasó *<textarea id="follow-up-note" rows="3" maxlength="500" class="mt-1 w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface font-normal"></textarea></label>' +
        '<p class="text-xs text-secondary">Queda como nota interna de la tarea con tu nombre. El cliente no la ve.</p></div>',
      showCancelButton: true, confirmButtonText: "Guardar", cancelButtonText: "Cancelar", showLoaderOnConfirm: true, focusConfirm: false,
      preConfirm: function () {
        var note = document.getElementById("follow-up-note").value.trim();
        if (note.length < 5) { window.Swal.showValidationMessage("Escribe qué acordaron o qué pasó."); return false; }
        return send({ id: button.getAttribute("data-follow-up-decide"), decision: document.querySelector('[name="follow-up-decision"]:checked').value, nota: note })
          .catch(function (error) { window.Swal.showValidationMessage(error.message); return false; });
      },
    }).then(function (answer) { if (answer.isConfirmed) window.location.reload(); });
  }

  // Registrar gestión: según lo que pasó se piden el canal y el resultado, o la constancia de que no hay oferta.
  function syncContact(form) {
    var none = form.elements.tipo.value === "sin_oferta";
    form.querySelectorAll("[data-contact-part]").forEach(function (part) {
      var shown = (part.getAttribute("data-contact-part") === "sin_oferta") === none;
      part.style.display = shown ? "" : "none"; // hidden no basta: las clases grid y flex lo muestran igual
      part.querySelectorAll("select, input").forEach(function (field) { field.disabled = !shown; field.required = shown; });
    });
    var detail = form.elements.detalle;
    detail.required = none || form.elements.resultado.value === "El cliente respondió";
    detail.placeholder = none ? "Ej.: busca casa de 3 habitaciones en Manga o Pie de la Popa, hasta $2.500.000 con administración" : "Ej.: le interesa el apartamento, quiere verlo el jueves en la tarde";
  }

  document.addEventListener("click", function (event) {
    var button = event.target.closest("[data-follow-up-decide]");
    if (button) decide(button);
  });
  document.addEventListener("change", function (event) {
    var form = event.target.closest('[data-commercial-workflow-form="contact"]');
    if (form) syncContact(form);
  });
})();
