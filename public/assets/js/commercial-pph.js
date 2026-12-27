(function () {
  "use strict";
  // Club PPH: Registros › Club PPH y Mis Club PPH (aliados, historial de puntos, premios y fondo: filtros, estados y páginas), la
  // página Registrar aliado (Registrar › Club PPH, ?subtab=registrar: el formulario en su tarjeta y, al guardar, el aviso con
  // la tarjeta de bienvenida) y la ventana para editar un aliado desde el listado.
  // El panel reemplaza su contenido al navegar: todo va por delegación.
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var FILTERS = ["pp_q", "pp_estado", "pp_empleado", "pp_cargo", "pp_mes", "pp_desde", "pp_hasta", "pp_tipo", "pp_efectivo", "pp_inmueble", "pp_tarea", "pp_actor", "pp_falta"];
  var listPage = 1;
  var returnFocus = null;

  function notify(type, message) {
    if (window.Swal) window.Swal.fire({ toast: true, position: "top-end", timer: 4800, showConfirmButton: false, icon: type, title: message });
  }
  // Registrar o editar un aliado (y avisar) muestra el loader de la marca.
  var LOADERS = { commercial_pph_save: { title: "Guardando el aliado", detail: "Guardamos los datos del aliado del Club PPH. No cierres esta ventana.", icon: "pdf" } };
  function request(action, data) {
    if (LOADERS[action] && window.SCMLoader) return window.SCMLoader.run(LOADERS[action], function () { return sendRequest(action, data); });
    return sendRequest(action, data);
  }
  async function sendRequest(action, data) {
    var body = data instanceof FormData ? data : new FormData();
    if (!(data instanceof FormData)) Object.keys(data || {}).forEach(function (key) { body.append(key, data[key]); });
    body.set("action", action);
    body.set("nonce", runtime.nonce || "");
    var response = await fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body, credentials: "same-origin" });
    var payload;
    try { payload = await response.json(); } catch (_error) { throw new Error("No se pudo procesar la respuesta del servidor."); }
    if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo completar la operación.");
    return payload.data || {};
  }

  // ── Listado ─────────────────────────────────────────
  function refreshList(page) {
    var holder = document.querySelector("[data-cpph-list]");
    if (!holder) return;
    listPage = page || 1;
    var form = document.querySelector("[data-cpph-list-filters]");
    var values = { pp_pag: String(listPage) };
    if (form) {
      FILTERS.forEach(function (name) { if (form.elements[name]) values[name] = form.elements[name].value; });
      if (form.elements.portafolio) values.portafolio = form.elements.portafolio.value;
      // Sección del Club PPH (aliados, historial, premios o fondo): el servidor arma su tabla.
      if (form.elements.subtab) values.subtab = form.elements.subtab.value;
    }
    holder.setAttribute("aria-busy", "true");
    request("commercial_pph_list", values).then(function (result) {
      holder.innerHTML = result.html || "";
      var url = new URL(window.location.href);
      FILTERS.concat("pp_pag").forEach(function (name) {
        if (values[name] && !(name === "pp_pag" && values[name] === "1")) url.searchParams.set(name, values[name]);
        else url.searchParams.delete(name);
      });
      url.searchParams.delete("abrir");
      if (values.subtab) url.searchParams.set("subtab", values.subtab);
      window.history.replaceState(window.history.state, "", url);
    }).catch(function (error) { notify("error", error.message); }).finally(function () { holder.removeAttribute("aria-busy"); });
  }

  // ── Ventana del formulario ─────────────────────────
  function closeDialog() {
    var dialog = document.getElementById("cpph-dialog");
    if (dialog) dialog.remove();
    if (returnFocus && document.contains(returnFocus)) returnFocus.focus();
  }
  function openForm(id, button, action) {
    returnFocus = button || document.activeElement;
    if (button) button.disabled = true;
    request(action || "commercial_pph_form", { id: id || "" }).then(function (result) {
      closeDialog();
      var dialog = document.createElement("div");
      dialog.id = "cpph-dialog";
      dialog.className = "cqt-viewer cpph-dialog";
      dialog.setAttribute("role", "dialog");
      dialog.setAttribute("aria-modal", "true");
      dialog.setAttribute("aria-labelledby", "cpph-form-title");
      dialog.innerHTML = '<div class="cpph-dialog-box">' + (result.html || "") + "</div>";
      document.body.appendChild(dialog);
      var first = dialog.querySelector("input:not([type=hidden]), select");
      if (first) first.focus();
    }).catch(function (error) { notify("error", error.message); }).finally(function () { if (button) button.disabled = false; });
  }
  function showError(form, message) {
    var box = form.querySelector("[data-cpph-error]");
    if (!box) return notify("error", message);
    box.textContent = message;
    box.hidden = !message;
    if (message) box.scrollIntoView({ block: "nearest" });
  }
  // Un campo obligatorio vacío: en las burbujas (radios), ninguna elegida.
  function isEmpty(form, field) {
    if (field.type === "radio") return !form.querySelector('input[type=radio][name="' + field.name + '"]:checked');
    return !String(field.value || "").trim();
  }
  function submitForm(form) {
    var required = Array.prototype.find.call(form.querySelectorAll("[required]"), function (field) { return !field.closest("[hidden]") && isEmpty(form, field); });
    if (required) {
      var holder = required.closest("[data-cpph-label]");
      showError(form, "Completa: " + (holder ? holder.getAttribute("data-cpph-label") : "los campos obligatorios") + ".");
      required.focus();
      return;
    }
    if (form.querySelector("[data-cpph-phone-error]:not([hidden])")) { showError(form, "Este número ya está registrado en el Club PPH."); return; }
    var button = form.querySelector("[data-cpph-submit]");
    button.disabled = true;
    showError(form, "");
    request("commercial_pph_save", new FormData(form)).then(function (result) {
      if (form.matches("[data-cpph-page-form]")) { showSuccess(form, result); return; }
      closeDialog();
      notify("success", result.message || "Aliado guardado.");
      refreshList(form.elements.id ? listPage : 1);
    }).catch(function (error) { showError(form, error.message); }).finally(function () { button.disabled = false; });
  }
  // Página Registrar aliado: el aviso con la tarjeta asignada reemplaza el formulario hasta "Registrar otro aliado".
  function showSuccess(form, result) {
    var page = form.closest("[data-cpph-register]");
    var box = page && page.querySelector("[data-cpph-success]");
    if (!box) { notify("success", result.message || "Aliado registrado."); resetForm(form); return; }
    box.querySelector("[data-cpph-success-text]").textContent = result.message || "Aliado registrado.";
    box.querySelector("[data-cpph-success-card]").textContent = result.tarjeta ? "#" + result.tarjeta : "";
    form.hidden = true;
    box.hidden = false;
    var title = box.querySelector("[data-cpph-success-title]");
    if (title) { title.focus(); title.scrollIntoView({ block: "center" }); }
  }
  function resetForm(form) {
    form.reset();
    showError(form, "");
    var note = form.querySelector("[data-cpph-phone-error]");
    if (note) note.hidden = true;
    var cargo = form.querySelector("[data-cpph-cargo]");
    if (cargo) syncBuilding(cargo);
    var referrer = form.querySelector("[data-cpph-referrer]");
    if (referrer) { referrer.hidden = true; referrer.querySelector("input").required = false; }
  }
  function registerAgain(button) {
    var page = button.closest("[data-cpph-register]");
    var form = page && page.querySelector("[data-cpph-page-form]");
    if (!form) return;
    resetForm(form);
    page.querySelector("[data-cpph-success]").hidden = true;
    form.hidden = false;
    page.scrollIntoView({ block: "start" });
    var first = form.querySelector("input:not([type=hidden])");
    if (first) first.focus();
  }
  var phoneTimer = null;
  function checkPhone(input) {
    clearTimeout(phoneTimer);
    var form = input.closest("form");
    var note = form && form.querySelector("[data-cpph-phone-error]");
    if (!note) return;
    var digits = String(input.value || "").replace(/\D+/g, "");
    if (digits.length < 7) { note.hidden = true; return; }
    phoneTimer = setTimeout(function () {
      request("commercial_pph_phone", { telefono: digits, except: input.getAttribute("data-cpph-except") || "" }).then(function (result) {
        note.hidden = !result.exists;
      }).catch(function () { note.hidden = true; });
    }, 350);
  }
  function addToFund(button) {
    var name = button.getAttribute("data-cpph-name") || "el aliado";
    var go = function () {
      button.disabled = true;
      request("commercial_pph_fund", { id: button.getAttribute("data-cpph-fund") }).then(function (result) {
        notify("success", result.message);
        refreshList(listPage);
      }).catch(function (error) { notify("error", error.message); button.disabled = false; });
    };
    if (!window.Swal) { if (window.confirm("¿Agregar a " + name + " al fondo PPH?")) go(); return; }
    window.Swal.fire({ title: "Agregar al fondo", text: "¿Agregar a " + name + " al fondo PPH?", icon: "question", showCancelButton: true, confirmButtonText: "Sí, agregar", cancelButtonText: "Cancelar", confirmButtonColor: "#061d49" })
      .then(function (answer) { if (answer.isConfirmed) go(); });
  }

  // ── Conjuntos por ubicar ───────────────────────────
  function saveBuildings(values, button, form) {
    if (button) button.disabled = true;
    request("commercial_pph_buildings_save", values).then(function (result) {
      var holder = document.querySelector("[data-cpph-buildings]");
      if (holder) holder.innerHTML = result.html || "";
      notify("success", result.message);
    }).catch(function (error) {
      if (button) button.disabled = false;
      var box = form && form.querySelector("[data-cpph-buildings-error]");
      if (!box) { notify("error", error.message); return; }
      box.textContent = error.message;
      box.hidden = false;
    });
  }
  function markedBuildings(form) {
    return Array.prototype.slice.call(form.querySelectorAll("[data-cpph-building-key]:checked"));
  }
  function syncBuildings(form) {
    var marked = markedBuildings(form);
    var label = form.querySelector("[data-cpph-marked]");
    if (label) label.textContent = marked.length ? marked.length + (marked.length === 1 ? " conjunto marcado." : " conjuntos marcados.") : "Marca los conjuntos que quedan en el mismo barrio.";
    var box = form.querySelector("[data-cpph-buildings-error]");
    if (box) box.hidden = true;
  }
  function undoBuilding(button) {
    var ask = "Vuelve a la lista de conjuntos por ubicar. Lo que se decidió queda en el historial.";
    if (!window.Swal) return;
    window.Swal.fire({ title: "Quitar el barrio de " + (button.getAttribute("data-cpph-name") || "este conjunto"), text: ask, input: "text", inputLabel: "Motivo", inputAttributes: { maxlength: "300" }, showCancelButton: true, confirmButtonText: "Quitar", cancelButtonText: "Cancelar", confirmButtonColor: "#061d49",
      inputValidator: function (value) { return String(value || "").trim().length < 5 ? "Escribe el motivo en pocas palabras." : undefined; } })
      .then(function (answer) { if (answer.isConfirmed) saveBuildings({ decision: "revertir", claves: JSON.stringify([button.getAttribute("data-cpph-building-undo")]), motivo: answer.value }, button); });
  }

  // ── Piloto de revisión ─────────────────────────────
  var pilotPage = 1;
  function refreshPilot(page) {
    var holder = document.querySelector("[data-pilot-board]");
    if (!holder) return;
    pilotPage = page || 1;
    var form = document.querySelector("[data-pilot-filters]");
    // Al guardar la lista aparecen los filtros: se carga la página completa.
    if (!form) { window.location.reload(); return; }
    var values = { pl_pag: String(pilotPage) };
    ["pl_estado", "pl_q", "pl_grupo", "portafolio"].forEach(function (name) { if (form.elements[name]) values[name] = form.elements[name].value; });
    holder.setAttribute("aria-busy", "true");
    request("commercial_pph_pilot_list", values).then(function (result) { holder.innerHTML = result.html || ""; })
      .catch(function (error) { notify("error", error.message); }).finally(function () { holder.removeAttribute("aria-busy"); });
  }
  function savePilot(values, button) {
    if (button) button.disabled = true;
    return request("commercial_pph_pilot_save", values).then(function (result) { notify("success", result.message); refreshPilot(pilotPage); })
      .catch(function (error) { notify("error", error.message); }).finally(function () { if (button) button.disabled = false; });
  }
  function askPilot(options, values, button) {
    if (!window.Swal) return;
    window.Swal.fire(Object.assign({ showCancelButton: true, cancelButtonText: "Cancelar", confirmButtonColor: "#061d49" }, options)).then(function (answer) {
      if (!answer.isConfirmed) return;
      if (options.input) values.motivo = answer.value;
      savePilot(values, button).then(function () { if (options.input) closeDialog(); });
    });
  }
  function syncPilot(form) {
    var picked = form.querySelector("[name=resultado]:checked");
    var result = picked ? picked.value : "", spoke = result === "resuelta" || result === "pendiente";
    form.querySelectorAll("[data-pilot-spoke]").forEach(function (box) { box.hidden = !spoke; });
    form.querySelector("[data-pilot-rest]").hidden = !result;
    form.querySelector("[data-pilot-last]").textContent = spoke ? "4" : "2";
    form.querySelector("[data-pilot-twin]").hidden = result !== "repetida";
    var next = picked ? picked.getAttribute("data-next") : "";
    form.querySelector("[data-pilot-next]").hidden = !next;
    form.querySelector("[data-pilot-note]").textContent = { resuelta: "Nota", pendiente: "¿Qué quedó faltando? *", no_contactable: "¿Qué se intentó? *" }[result] || "¿Cómo se supo? *";
    if (picked) form.querySelector("[data-pilot-help]").textContent = picked.getAttribute("data-help");
  }
  function submitPilot(form) {
    var fields = {};
    form.querySelectorAll("[data-pilot-field]").forEach(function (box) {
      var state = box.querySelector("input[type=checkbox]:checked");
      fields[box.getAttribute("data-pilot-field")] = { valor: box.querySelector("[data-pilot-value]").value, estado: state ? state.value : "" };
    });
    var values = { op: "revisar", campos: JSON.stringify(fields) }, picked = form.querySelector("[name=resultado]:checked"), button = form.querySelector("[data-cpph-submit]");
    ["id", "token", "vinculo", "canal", "fuente", "referencia", "tarjeta", "proxima", "nota"].forEach(function (name) { if (form.elements[name]) values[name] = form.elements[name].value; });
    values.resultado = picked ? picked.value : "";
    button.disabled = true;
    showError(form, "");
    request("commercial_pph_pilot_save", values).then(function (result) { closeDialog(); notify("success", result.message); refreshPilot(pilotPage); })
      .catch(function (error) { showError(form, error.message); }).finally(function () { button.disabled = false; });
  }
  document.addEventListener("scm:contact-changed", function () { if (document.querySelector("[data-pilot-filters]")) refreshPilot(pilotPage); });

  document.addEventListener("click", function (event) {
    var target = event.target;
    if (!(target instanceof Element)) return;
    var pilot = target.closest("[data-pilot-review],[data-pilot-state],[data-pilot-page-to],[data-pilot-clear],[data-pilot-freeze],[data-pilot-confirm],[data-pilot-remove]");
    if (pilot) {
      var pilotFilters = document.querySelector("[data-pilot-filters]");
      if (pilot.hasAttribute("data-pilot-review")) openForm(pilot.getAttribute("data-pilot-review"), pilot, "commercial_pph_pilot_form");
      else if (pilot.hasAttribute("data-pilot-page-to")) refreshPilot(parseInt(pilot.getAttribute("data-pilot-page-to"), 10));
      else if (pilot.hasAttribute("data-pilot-confirm")) savePilot({ op: "confirmar", id: pilot.getAttribute("data-pilot-confirm") }, pilot);
      else if (pilot.hasAttribute("data-pilot-freeze")) askPilot({ title: "Guardar la lista inicial", text: "Quedan " + pilot.getAttribute("data-pilot-freeze") + " fichas. La lista ya no se puede cambiar.", icon: "question", confirmButtonText: "Guardar la lista" }, { op: "congelar" }, pilot);
      else if (pilot.hasAttribute("data-pilot-remove")) askPilot({ title: "Quitar la revisión", text: "La ficha vuelve a como estaba en el piloto. Lo que se corrigió en sus datos no se devuelve.", input: "text", inputLabel: "Motivo", inputAttributes: { maxlength: "300" }, confirmButtonText: "Quitar", inputValidator: function (value) { return String(value || "").trim().length < 5 ? "Escribe el motivo en pocas palabras." : undefined; } }, { op: "quitar", id: pilot.getAttribute("data-pilot-remove") }, pilot);
      else {
        if (pilot.hasAttribute("data-pilot-state")) pilotFilters.elements.pl_estado.value = pilot.getAttribute("data-pilot-state");
        else { pilotFilters.elements.pl_q.value = ""; pilotFilters.elements.pl_grupo.value = ""; }
        refreshPilot(1);
      }
      return;
    }
    var undo = target.closest("[data-cpph-building-undo]");
    if (undo) { undoBuilding(undo); return; }
    var again = target.closest("[data-cpph-again]");
    if (again) { registerAgain(again); return; }
    var edit = target.closest("[data-cpph-edit]");
    if (edit) { openForm(edit.getAttribute("data-cpph-edit"), edit); return; }
    var fund = target.closest("[data-cpph-fund]");
    if (fund) { addToFund(fund); return; }
    if (target.closest("[data-cpph-close]") || target.id === "cpph-dialog") { closeDialog(); return; }
    var state = target.closest("[data-cpph-state]");
    if (state) {
      var filters = document.querySelector("[data-cpph-list-filters]");
      if (filters && filters.elements.pp_estado) filters.elements.pp_estado.value = state.getAttribute("data-cpph-state");
      refreshList(1);
      return;
    }
    // Píldoras de Historial de puntos (tipo) y Fondo PPH (protagonista).
    var pill = target.closest("[data-cpph-pill]");
    if (pill) {
      var pillForm = document.querySelector("[data-cpph-list-filters]");
      var field = pillForm && pillForm.elements[pill.getAttribute("data-cpph-pill")];
      if (field) field.value = pill.getAttribute("data-cpph-value") || "";
      refreshList(1);
      return;
    }
    var page = target.closest("[data-cpph-list-page]");
    if (page) { refreshList(parseInt(page.getAttribute("data-cpph-list-page"), 10)); return; }
    if (target.closest("[data-cpph-list-clear]")) {
      var form = document.querySelector("[data-cpph-list-filters]");
      if (form) FILTERS.forEach(function (name) { if (form.elements[name]) form.elements[name].value = ""; });
      refreshList(1);
    }
  });
  document.addEventListener("submit", function (event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (form.matches("[data-cpph-list-filters]")) { event.preventDefault(); refreshList(1); }
    else if (form.matches("[data-pilot-filters]")) { event.preventDefault(); refreshPilot(1); }
    else if (form.matches("[data-pilot-form]")) { event.preventDefault(); submitPilot(form); }
    else if (form.matches("[data-pilot-start]")) { event.preventDefault(); savePilot({ op: "empezar", dia: form.elements.dia.value }, event.submitter); }
    else if (form.matches("[data-pilot-hours]")) { event.preventDefault(); savePilot({ op: "horas", dia: form.elements.dia.value, horas: form.elements.horas.value }, event.submitter); }
    else if (form.matches("[data-cpph-form]")) { event.preventDefault(); submitForm(form); }
    else if (form.matches("[data-cpph-buildings-form]")) {
      event.preventDefault();
      saveBuildings({ decision: "ubicar", claves: JSON.stringify(markedBuildings(form).map(function (box) { return box.value; })), id_barrio: form.elements.id_barrio.value, fuente: form.elements.fuente.value, motivo: form.elements.motivo.value }, event.submitter, form);
    }
  });
  document.addEventListener("input", function (event) {
    if (event.target instanceof Element && event.target.matches("[data-cpph-phone]")) checkPhone(event.target);
    // Cambiar un dato es corregirlo con lo que dijo el aliado: queda marcado como confirmado.
    if (event.target instanceof Element && event.target.matches("[data-pilot-value]")) {
      var box = event.target.closest("[data-pilot-field]"), prefers = box.querySelector("[value=prefiere_no_informar]");
      if (event.target.value !== box.getAttribute("data-was")) box.querySelector("[value=confirmado]").checked = event.target.value !== "";
      if (prefers && event.target.value !== "") prefers.checked = false;
    }
  });
  // Familiar, Amistad, Funcionario… (ClubPphService::CARGOS_SIN_COPROPIEDAD) no trabajan en una propiedad horizontal:
  // se ocultan sus campos y dejan de ser obligatorios; el servidor tampoco los pide ni los guarda.
  function syncBuilding(select) {
    var form = select.closest("form");
    var without = [];
    try { without = JSON.parse(form.getAttribute("data-cpph-sin-copropiedad") || "[]"); } catch (error) { without = []; }
    var building = without.indexOf(select.value) === -1;
    form.querySelectorAll("[data-cpph-building-field]").forEach(function (label) { label.hidden = !building; });
    form.querySelectorAll("[data-cpph-building]").forEach(function (input) { input.required = building; });
  }
  document.addEventListener("change", function (event) {
    var target = event.target;
    var pilotForm = target instanceof Element && target.closest("[data-pilot-form]");
    if (pilotForm) {
      showError(pilotForm, "");
      if (target.name === "resultado") { syncPilot(pilotForm); if (target.getAttribute("data-next")) pilotForm.elements.proxima.value = target.getAttribute("data-next"); }
      if (target.type === "checkbox" && target.checked) target.closest("[data-pilot-field]").querySelectorAll("input[type=checkbox]").forEach(function (box) { if (box !== target) box.checked = false; });
      return;
    }
    var buildings = target instanceof Element && target.closest("[data-cpph-buildings-form]");
    if (buildings) { syncBuildings(buildings); return; }
    // El aviso de "Completa: …" se va en cuanto la persona corrige algo.
    var changed = target instanceof Element && target.closest("[data-cpph-form]");
    if (changed) { var errorBox = changed.querySelector("[data-cpph-error]"); if (errorBox && !errorBox.hidden) showError(changed, ""); }
    if (target instanceof Element && target.matches("[data-cpph-cargo]")) { syncBuilding(target); return; }
    // ¿Lo refirió otro aliado? (burbujas Sí/No): con Sí se pide la tarjeta de quien lo refirió.
    if (!(target instanceof Element) || !target.matches("[data-cpph-referred]")) return;
    var box = target.closest("form").querySelector("[data-cpph-referrer]");
    if (!box) return;
    var yes = target.value === "Si" && target.checked;
    box.hidden = !yes;
    var input = box.querySelector("input");
    input.required = yes;
    if (!yes) input.value = "";
  });
  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape" && document.getElementById("cpph-dialog")) closeDialog();
  });
})();
