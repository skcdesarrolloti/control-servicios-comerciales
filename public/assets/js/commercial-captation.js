/**
 * Controles de captación (CaptationReview, CaptationClosing y CaptationHandoff): los botones de Captaciones por revisar, lo
 * que se pide al cerrar según el resultado elegido y aceptar o devolver un traslado desde la ventana de la tarea.
 */
(function () {
  "use strict";
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var current = null;
  var TEXTS = {
    ligar: ["Ligar el inmueble a la tarea #", "La tarea queda con el inmueble que se captó.", "Ligar inmueble"],
    cerrar: ["Cerrar como captada la tarea #", "Liga el inmueble y deja la tarea cerrada como Captado, o Recaptado si ya había estado con nosotros. Al propietario no se le avisa.", "Ligar y cerrar"],
    original: ["La otra tarea de la #", "Si está repetida, la captación original. Si se trasladó, la tarea donde sigue.", "Guardar"],
    descartar: ["Quitar de la lista la tarea #", "La tarea no cambia: solo deja de salir por este motivo.", "Quitar"],
  };
  var ACTIONS = { ligar: "commercial_captation_link", original: "commercial_captation_original", descartar: "commercial_captation_dismiss" };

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

  function open(button) {
    var kind = button.getAttribute("data-captation-action");
    var dialog = button.closest("[data-commercial-captation-review]").querySelector("[data-captation-dialog]");
    var texts = TEXTS[kind === "ligar" && button.getAttribute("data-rule") === "publicada_sin_cerrar" ? "cerrar" : kind];
    if (!dialog || !texts) return;
    current = { kind: kind, tarea: button.getAttribute("data-task"), regla: button.getAttribute("data-rule"), ciclo: button.getAttribute("data-cycle") || "" };
    var form = dialog.querySelector("form");
    form.reset();
    dialog.querySelector("[data-captation-title]").textContent = texts[0] + current.tarea;
    dialog.querySelector("[data-captation-help]").textContent = texts[1];
    dialog.querySelector("[data-captation-submit]").textContent = texts[2];
    dialog.querySelector("[data-captation-error]").hidden = true;
    dialog.querySelectorAll("[data-captation-part]").forEach(function (part) { part.hidden = part.getAttribute("data-captation-part") !== kind; });
    if (kind === "ligar") form.elements.namedItem("codigo").value = button.getAttribute("data-code") || "";
    dialog.showModal();
    var field = dialog.querySelector('[data-captation-part="' + kind + '"] input, [data-captation-part="' + kind + '"] textarea');
    if (field) field.focus();
  }

  function reload(root) {
    var active = root && root.querySelector('[data-commercial-filter-link][aria-current="true"]');
    if (active) active.click(); else window.location.reload();
  }

  function answerHandoff(button) {
    var box = button.closest("[data-captation-handoff]");
    var error = box.querySelector("[data-captation-handoff-error]");
    var decision = button.getAttribute("data-captation-handoff-answer");
    var note = box.querySelector("[data-captation-handoff-note]");
    error.textContent = "";
    if (decision === "devolver" && note.value.trim().length < 5) { error.textContent = "Escribe por qué la devuelves."; note.focus(); return; }
    var buttons = box.querySelectorAll("button");
    buttons.forEach(function (item) { item.disabled = true; });
    post("commercial_captation_handoff", { ticket_pk: box.getAttribute("data-captation-handoff"), decision: decision, nota: note.value.trim() }).then(function (data) {
      box.textContent = data.message || "Guardado.";
      box.classList.add("text-xs", "font-semibold");
      box.setAttribute("role", "status");
    }).catch(function (problem) {
      error.textContent = problem.message;
      buttons.forEach(function (item) { item.disabled = false; });
    });
  }

  document.addEventListener("click", function (event) {
    if (!event.target.closest) return;
    var action = event.target.closest("[data-captation-action]");
    if (action) { open(action); return; }
    var answer = event.target.closest("[data-captation-handoff-answer]");
    if (answer) { answerHandoff(answer); return; }
    var cancel = event.target.closest("[data-captation-cancel]");
    if (cancel) cancel.closest("dialog").close();
  });

  // Cerrar tarea: solo se pide (y se envía) lo que aplica al resultado elegido.
  document.addEventListener("change", function (event) {
    if (!event.target.matches || !event.target.matches("[data-commercial-status-select]")) return;
    var form = event.target.closest("form");
    if (!form) return;
    form.querySelectorAll("[data-captation-for]").forEach(function (box) {
      var active = box.getAttribute("data-captation-for").split(" ").indexOf(event.target.value) >= 0;
      box.hidden = !active;
      box.querySelectorAll("input").forEach(function (input) { input.disabled = !active; input.required = active; });
    });
  });

  document.addEventListener("submit", function (event) {
    var form = event.target.closest && event.target.closest("[data-captation-form]");
    if (!form || !current) return;
    event.preventDefault();
    var error = form.querySelector("[data-captation-error]");
    var submit = form.querySelector('[type="submit"]');
    var values = { tarea: current.tarea, regla: current.regla, ciclo: current.ciclo };
    var name = { ligar: "codigo", original: "tarea_relacionada", descartar: "nota" }[current.kind];
    values[name] = form.elements.namedItem(name).value.trim();
    error.hidden = true;
    if (!values[name]) { error.textContent = "Completa el campo."; error.hidden = false; return; }
    submit.disabled = true;
    post(ACTIONS[current.kind], values).then(function (data) {
      var dialog = form.closest("dialog");
      dialog.close();
      if (window.Swal) window.Swal.fire({ toast: true, position: "top-end", icon: "success", title: data.message || "Guardado.", showConfirmButton: false, timer: 4000 });
      reload(dialog.closest("[data-commercial-captation-review]"));
    }).catch(function (problem) {
      error.textContent = problem.message;
      error.hidden = false;
    }).finally(function () { submit.disabled = false; });
  });
})();
