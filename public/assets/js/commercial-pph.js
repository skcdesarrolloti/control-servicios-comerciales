(function () {
  "use strict";
  // Club PPH: Registros › Club PPH y Mis Club PPH (aliados, historial de puntos, premios y fondo: filtros, estados y páginas) y la ventana del formulario para registrar
  // o editar un aliado. Registrar › Club PPH abre la pestaña con ?abrir=registrar y el formulario sale solo.
  // El panel reemplaza su contenido al navegar: todo va por delegación.
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var FILTERS = ["pp_q", "pp_estado", "pp_empleado", "pp_cargo", "pp_mes", "pp_desde", "pp_hasta", "pp_tipo", "pp_efectivo", "pp_inmueble", "pp_tarea", "pp_actor"];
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
  function openForm(id, button) {
    returnFocus = button || document.activeElement;
    if (button) button.disabled = true;
    request("commercial_pph_form", { id: id || "" }).then(function (result) {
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
  function submitForm(form) {
    var required = Array.prototype.find.call(form.querySelectorAll("[required]"), function (field) { return !field.closest("[hidden]") && !String(field.value || "").trim(); });
    if (required) {
      var label = required.closest("label");
      showError(form, "Completa: " + (label ? label.querySelector("span").textContent.replace("*", "").trim() : "los campos obligatorios") + ".");
      required.focus();
      return;
    }
    if (form.querySelector("[data-cpph-phone-error]:not([hidden])")) { showError(form, "Este número ya está registrado en el Club PPH."); return; }
    var button = form.querySelector("[data-cpph-submit]");
    button.disabled = true;
    showError(form, "");
    request("commercial_pph_save", new FormData(form)).then(function (result) {
      closeDialog();
      notify("success", result.message || "Aliado guardado.");
      refreshList(form.elements.id ? listPage : 1);
    }).catch(function (error) { showError(form, error.message); }).finally(function () { button.disabled = false; });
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

  document.addEventListener("click", function (event) {
    var target = event.target;
    if (!(target instanceof Element)) return;
    var newButton = target.closest("[data-cpph-new]");
    if (newButton) { openForm("", newButton); return; }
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
    else if (form.matches("[data-cpph-form]")) { event.preventDefault(); submitForm(form); }
  });
  document.addEventListener("input", function (event) {
    if (event.target instanceof Element && event.target.matches("[data-cpph-phone]")) checkPhone(event.target);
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
    if (target instanceof Element && target.matches("[data-cpph-cargo]")) { syncBuilding(target); return; }
    if (!(target instanceof Element) || !target.matches("[data-cpph-referred]")) return;
    var box = target.closest("form").querySelector("[data-cpph-referrer]");
    if (!box) return;
    box.hidden = target.value !== "Si";
    var input = box.querySelector("input");
    input.required = target.value === "Si";
    if (target.value !== "Si") input.value = "";
  });
  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape" && document.getElementById("cpph-dialog")) closeDialog();
  });

  // Registrar › Club PPH: la pestaña llega con el formulario pedido (también al navegar dentro del panel).
  function autoOpen() {
    var page = document.querySelector("[data-cpph-autoopen]");
    if (!page) return;
    page.removeAttribute("data-cpph-autoopen");
    openForm("", null);
  }
  autoOpen();
  new MutationObserver(autoOpen).observe(document.body, { childList: true, subtree: true });
})();
