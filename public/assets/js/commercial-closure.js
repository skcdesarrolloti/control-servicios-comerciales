(function () {
  "use strict";
  // Cerrar una tarea de arriendo: según qué pasó con el cliente se muestra y se exige solo lo que aplica. Lo oculto va
  // desactivado, así no se envía. El servidor vuelve a validar todo (SCM\Commercial\Closures\TaskClosures).
  // Con «Motivo desconocido» no se pregunta quién lo dijo, sino qué se intentó averiguar.
  function syncReason(form) {
    var reason = form.elements.motivo_cierre;
    var unknown = form.querySelector('[data-closure-reason="unknown"]');
    if (!reason || !unknown) return;
    var isUnknown = reason.value === unknown.getAttribute("data-unknown-label");
    form.querySelectorAll("[data-closure-reason]").forEach(function (box) {
      var shown = !reason.disabled && (box === unknown) === isUnknown;
      box.style.display = shown ? "" : "none";
      box.querySelectorAll("select, textarea").forEach(function (field) { field.disabled = !shown; field.required = shown; });
    });
  }

  // «Lo dijo el cliente»: con qué se sabe.
  function syncSaid(form) {
    var box = form.querySelector("[data-closure-client-said]");
    var source = form.elements.motivo_fuente;
    if (!box || !source) return;
    var shown = form.elements.resultado.value === "R05" && !source.disabled && source.value === "cliente";
    box.hidden = !shown;
    box.querySelectorAll("select").forEach(function (field) { field.disabled = !shown; field.required = shown; });
  }

  function sync(form) {
    var select = form.elements.resultado;
    var code = select.value;
    form.querySelectorAll("[data-closure-for]").forEach(function (part) {
      var shown = code !== "" && part.getAttribute("data-closure-for").split(" ").indexOf(code) >= 0;
      part.style.display = shown ? "" : "none";
      part.querySelectorAll("input, select, textarea").forEach(function (field) {
        if (field.classList.contains("scm-ms-input")) return;
        // «¿Cuál es el motivo?» lo maneja la lista de motivos: solo con «Otro».
        if (field.closest("[data-commercial-reason-other]")) { if (!shown) { field.disabled = true; field.required = false; } return; }
        field.disabled = !shown;
        field.required = shown && field.hasAttribute("data-closure-required");
      });
    });
    syncReason(form);
    syncSaid(form);
    var option = select.options[select.selectedIndex];
    form.querySelector("[data-closure-help]").textContent = option ? option.getAttribute("data-help") || "" : "";
  }

  document.addEventListener("change", function (event) {
    // Postergar: el soporte del acuerdo o el aviso de que es un reintento.
    if (event.target.name === "pausa_acordada") {
      event.target.form.querySelectorAll("[data-pause-for]").forEach(function (part) {
        var on = part.getAttribute("data-pause-for") === event.target.value;
        part.hidden = !on;
        part.querySelectorAll("select").forEach(function (field) { field.disabled = !on; field.required = on; });
      });
      return;
    }
    var form = event.target.closest && event.target.closest("[data-closure-form]");
    if (!form) return;
    // Desde Responder se eligió un estado de cierre: se marca la primera respuesta que queda en ese estado.
    if (event.target.matches("[data-closure-status]")) {
      var wanted = event.target.value;
      var match = Array.prototype.filter.call(form.elements.resultado.options, function (option) { return option.getAttribute("data-status") === wanted; });
      // Con varias posibles (Desistido, Cerrado) se deja elegir a la persona.
      form.elements.resultado.value = match.length === 1 ? match[0].value : "";
      sync(form);
      return;
    }
    if (event.target.name === "motivo_cierre") { syncReason(form); syncSaid(form); }
    if (event.target.name === "motivo_fuente") syncSaid(form);
    if (event.target.name === "resultado") {
      sync(form);
      var reason = form.elements.motivo_cierre;
      if (reason && !reason.disabled) reason.dispatchEvent(new Event("change", { bubbles: true }));
    }
  });
  document.addEventListener("input", function (event) {
    if (!event.target.matches || !event.target.matches("[data-closure-money]")) return;
    var digits = event.target.value.replace(/\D/g, "").replace(/^0+(?=\d)/, "").slice(0, 12);
    event.target.value = digits.replace(/\B(?=(\d{3})+(?!\d))/g, ".");
  });
})();
