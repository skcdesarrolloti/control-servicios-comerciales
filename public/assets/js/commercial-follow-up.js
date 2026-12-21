(function () {
  "use strict";
  // Alertas de seguimiento: la decisión de supervisión (Revisar) y el formulario Registrar gestión de la tarea.
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}

  function esc(text) { var node = document.createElement("span"); node.textContent = String(text == null ? "" : text); return node.innerHTML; }
  function send(data, action) {
    var body = new FormData();
    Object.keys(data).forEach(function (key) { body.append(key, data[key]); });
    body.set("action", action || "commercial_follow_up_decide");
    body.set("nonce", runtime.nonce || "");
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta del servidor."); }).then(function (payload) {
        if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo completar la operación.");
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

  // Encuestas de calidad: conclusión de gerencia sobre lo que respondió el cliente.
  function reviewSurvey(button) {
    if (!window.Swal) return;
    var option = function (value, title, help, checked) {
      return '<label class="flex items-start gap-2 p-3 rounded-xl bg-surface-container-low cursor-pointer"><input type="radio" name="quality-finding" value="' + value + '"' + (checked ? " checked" : "") + ' class="mt-1"><span class="text-sm"><strong class="block text-on-surface">' + title + '</strong><span class="text-secondary">' + help + "</span></span></label>";
    };
    window.Swal.fire({
      title: "Encuesta de la tarea #" + button.getAttribute("data-quality-task"),
      html: '<div class="space-y-3 text-left">' + option("corroborada", "Sí hubo una falla nuestra", "Lo que dice el cliente se confirma con la tarea.", false) + option("descartada", "No hubo falla", "La tarea muestra que sí se atendió bien.", false) +
        option("inconclusa", "No se puede saber", "No hay cómo confirmarlo.", true) +
        '<label class="block text-xs font-semibold text-secondary">Qué encontraste y qué se va a hacer *<textarea id="quality-note" rows="3" maxlength="600" class="mt-1 w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface font-normal"></textarea></label>' +
        '<p class="text-xs text-secondary">Solo la ve quien revisa encuestas. No queda en la tarea ni cambia pagos.</p></div>',
      showCancelButton: true, confirmButtonText: "Guardar", cancelButtonText: "Cancelar", confirmButtonColor: "#735c00", showLoaderOnConfirm: true, focusConfirm: false,
      preConfirm: function () {
        var note = document.getElementById("quality-note").value.trim();
        if (note.length < 5) { window.Swal.showValidationMessage("Escribe qué encontraste y qué se va a hacer."); return false; }
        return send({ id: button.getAttribute("data-quality-review"), decision: document.querySelector('[name="quality-finding"]:checked').value, nota: note }, "commercial_quality_review")
          .catch(function (error) { window.Swal.showValidationMessage(error.message); return false; });
      },
    }).then(function (answer) { if (answer.isConfirmed) window.location.reload(); });
  }

  // ¿Qué hago?: la IA resume la tarea y sugiere el siguiente paso. Nunca envía nada: el mensaje se copia y se revisa.
  function help(button) {
    if (!window.Swal) return;
    var task = button.getAttribute("data-follow-up-task");
    button.disabled = true;
    if (window.SCMLoader) window.SCMLoader.show({ icon: "ai", title: "Leyendo la tarea #" + task, detail: "La IA está revisando qué ha pasado para sugerirte el siguiente paso. Puede tardar unos segundos." });
    send({ id: button.getAttribute("data-follow-up-help") }, "commercial_follow_up_help").then(function (result) {
      if (window.SCMLoader) window.SCMLoader.hide();
      var data = result.ayuda || {};
      var block = function (icon, title, text) {
        return text ? '<div class="flex items-start gap-3 p-3 rounded-2xl bg-surface-container-low"><span class="material-symbols-outlined text-[20px] text-primary" aria-hidden="true">' + icon + '</span><div class="text-sm"><strong class="block text-on-surface">' + title + '</strong><span class="text-secondary">' + esc(text) + "</span></div></div>" : "";
      };
      return window.Swal.fire({
        title: "Tarea #" + task,
        html: '<div class="space-y-2 text-left" data-follow-up-ai>' + block("history", "Qué ha pasado", data.resumen) + block("report", "Qué la frena", data.obstaculo) + block("task_alt", "Qué hacer ahora", data.accion) +
          (data.mensaje ? '<label class="block text-xs font-semibold text-secondary pt-1">Mensaje sugerido (revísalo antes de enviarlo)<textarea rows="4" data-follow-up-message class="mt-1 w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface font-normal"></textarea></label>' : "") +
          '<p class="text-xs text-secondary">Sugerencia de la IA · confianza ' + esc(data.confianza) + ". Puede equivocarse y no le escribe al cliente.</p></div>",
        didOpen: function (popup) { var area = popup.querySelector("[data-follow-up-message]"); if (area) area.value = data.mensaje; },
        showCancelButton: true, showDenyButton: !!data.mensaje, confirmButtonText: "Abrir la tarea", denyButtonText: "Copiar mensaje", cancelButtonText: "Cerrar", confirmButtonColor: "#735c00", denyButtonColor: "#0b2a5b", width: 640,
        preDeny: function () {
          var area = document.querySelector("[data-follow-up-message]");
          return navigator.clipboard.writeText(area.value).then(function () { window.Swal.getDenyButton().textContent = "Copiado"; return false; }).catch(function () { area.select(); window.Swal.showValidationMessage("Cópialo con Ctrl + C."); return false; });
        },
      });
    }).then(function (answer) {
      if (!answer.isConfirmed) return;
      var open = document.querySelector('[data-commercial-follow-up] [data-commercial-open-case="' + task + '"]');
      if (open) open.click();
    }).catch(function (error) {
      if (window.SCMLoader) window.SCMLoader.hide();
      window.Swal.fire({ icon: "error", title: "No se pudo consultar la IA", text: error.message });
    }).finally(function () { button.disabled = false; });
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
    var survey = event.target.closest("[data-quality-review]");
    if (survey) reviewSurvey(survey);
    var helper = event.target.closest("[data-follow-up-help]");
    if (helper) help(helper);
  });
  document.addEventListener("change", function (event) {
    var form = event.target.closest('[data-commercial-workflow-form="contact"]');
    if (form) syncContact(form);
  });
})();
