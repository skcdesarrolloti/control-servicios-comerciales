(function () {
  "use strict";
  // Cotizaciones de inmuebles: formulario del popup de la tarea, pestaña Cotizaciones / Mis cotizaciones y visor.
  // El panel reemplaza su contenido al navegar: todo se atiende por delegación sobre el documento.
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var LIST_FILTERS = ["cq_q", "cq_tipo", "cq_empleado", "cq_desde", "cq_hasta"];
  var viewerReturn = null;

  function notify(type, message) {
    if (window.Swal) window.Swal.fire({ toast: true, position: "top-end", timer: 3600, showConfirmButton: false, icon: type, title: message });
  }
  function esc(value) {
    return String(value == null ? "" : value).replace(/[&<>"']/g, function (ch) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[ch];
    });
  }
  // Crear la cotización (con sus inmuebles, enlace público y avisos) muestra el loader de la marca.
  var LOADERS = {
    commercial_quote_create: { title: "Creando la cotización", detail: "Armamos la cotización con los inmuebles elegidos, generamos su PDF y se la enviamos al cliente. Puede tardar unos segundos.", icon: "pdf" },
    commercial_quote_authorize: { title: "Respondiendo la solicitud", detail: "Si la autorizas, armamos la cotización, generamos su PDF y se la enviamos al cliente. Puede tardar unos segundos.", icon: "pdf" }
  };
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

  // ── Formulario de la tarea ─────────────────────────
  function state(task) {
    if (!task._cqtSelected) task._cqtSelected = [];
    return task._cqtSelected;
  }
  function max(task) { return parseInt(task.getAttribute("data-max") || "20", 10) || 20; }
  function min(task) { return parseInt(task.getAttribute("data-min") || "3", 10) || 3; }
  function consulted(task) { return task.getAttribute("data-consultado") || ""; }
  function showError(task, message) {
    var box = task.querySelector("[data-cqt-error]");
    if (!box) { notify("error", message); return; }
    box.textContent = message || "";
    box.hidden = !message;
    if (message) box.scrollIntoView({ block: "nearest" });
  }
  function renderTray(task) {
    var selected = state(task);
    var list = task.querySelector("[data-cqt-selected]");
    task.querySelector("[data-cqt-count]").textContent = String(selected.length);
    task.querySelector("[data-cqt-tray-empty]").hidden = selected.length > 0;
    task.querySelector("[data-cqt-send]").disabled = selected.length === 0;
    // Menos del mínimo: se pide el motivo y, sin el permiso de gerencia, el botón pide la autorización.
    var short = selected.length > 0 && selected.length < min(task);
    var reason = task.querySelector("[data-cqt-reason]");
    if (reason) { reason.hidden = !short; reason.querySelector("textarea").required = short; }
    var minNote = task.querySelector("[data-cqt-min]");
    if (minNote) minNote.classList.toggle("is-short", short);
    var label = task.querySelector("[data-cqt-send-label]");
    if (label) label.textContent = short && !task.hasAttribute("data-puede-autorizar") ? "Solicitar autorización a gerencia" : "Crear y enviar cotización";
    list.innerHTML = selected.map(function (item, index) {
      return '<li data-code="' + esc(item.code) + '">' +
        (item.photo ? '<img src="' + esc(item.photo) + '" alt="">' : '<span class="cqt-thumb material-symbols-outlined" aria-hidden="true">apartment</span>') +
        '<span class="cqt-selected-text"><strong>' + (index + 1) + ". " + esc(item.label) + "</strong>" + (item.code === consulted(task) ? '<em class="cqt-tag">Consultado</em>' : "") + "<small>#" + esc(item.code) + " · " + esc(item.price) + "</small></span>" +
        '<button type="button" class="cqt-icon" data-cqt-remove="' + esc(item.code) + '" aria-label="Quitar ' + esc(item.label) + '"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></li>';
    }).join("");
    syncCards(task);
  }
  function syncCards(task) {
    var codes = state(task).map(function (item) { return item.code; });
    task.querySelectorAll("[data-cqt-prop]").forEach(function (card) {
      var button = card.querySelector("[data-cqt-toggle]");
      if (!button) return;
      var on = codes.indexOf(card.getAttribute("data-code")) >= 0;
      card.classList.toggle("is-selected", on);
      button.setAttribute("aria-pressed", on ? "true" : "false");
      button.querySelector("span:last-child").textContent = on ? "Agregado" : "Agregar";
      button.querySelector(".material-symbols-outlined").textContent = on ? "check" : "add";
    });
  }
  function toggle(task, card) {
    var selected = state(task);
    var code = card.getAttribute("data-code");
    var index = selected.findIndex(function (item) { return item.code === code; });
    if (index >= 0) selected.splice(index, 1);
    else if (selected.length >= max(task)) { showError(task, "Puedes cotizar hasta " + max(task) + " inmuebles a la vez."); return; }
    else {
      var entry = { code: code, label: card.getAttribute("data-label"), price: card.getAttribute("data-price"), photo: card.getAttribute("data-photo") };
      // El inmueble por el que preguntó el cliente va siempre de primero.
      if (code === consulted(task)) selected.unshift(entry); else selected.push(entry);
    }
    showError(task, "");
    renderTray(task);
  }
  // Permuta solo para venta: con "Arriendo o venta" elegido, si incluye venta; si no, según el tipo de cotización
  // (PropertySearchFilters::allowsSwap). Oculta queda deshabilitada y no se envía.
  function syncSwap(task, form) {
    var type = task.querySelector("[data-cqt-type]");
    var business = form.querySelector("[data-cqt-business]");
    var chosen = business ? business.value : "";
    var sale = chosen ? (chosen === "Venta" || chosen === "Arriendo/Venta") : (type ? type.value === "Venta" : false);
    form.querySelectorAll("[data-cqt-swap]").forEach(function (box) {
      box.style.display = sale ? "" : "none";
      box.querySelectorAll("select").forEach(function (select) {
        select.disabled = !sale;
        if (!sale) select.value = "";
      });
    });
  }
  // "Más filtros": abre o cierra los filtros extra y cuenta en el botón los que están puestos.
  function toggleMore(task, open) {
    var more = task.querySelector("[data-cqt-more]");
    var button = task.querySelector("[data-cqt-more-toggle]");
    if (!more || !button) return;
    more.hidden = !open;
    button.setAttribute("aria-expanded", open ? "true" : "false");
    button.querySelector("[data-cqt-more-label]").textContent = open ? "Menos filtros" : "Más filtros";
    if (open) { var first = more.querySelector("input, select"); if (first) first.focus(); }
  }
  function countMore(task) {
    var more = task.querySelector("[data-cqt-more]");
    var badge = task.querySelector("[data-cqt-more-count]");
    if (!more || !badge) return;
    var active = Array.prototype.filter.call(more.querySelectorAll("input, select"), function (field) {
      return !field.disabled && String(field.value || "").trim() !== "";
    }).length;
    badge.textContent = String(active);
    badge.hidden = active === 0;
  }
  function search(task, page) {
    var form = task.querySelector("[data-cqt-search]");
    var holder = task.querySelector("[data-cqt-results]");
    syncSwap(task, form);
    countMore(task);
    var data = new FormData(form);
    var type = task.querySelector("[data-cqt-type]");
    data.set("tipo", type ? type.value : "");
    data.set("ticket_pk", task.getAttribute("data-ticket-pk"));
    data.set("pagina", String(page || 1));
    ["precio_min", "precio_max"].forEach(function (name) { data.set(name, String(data.get(name) || "").replace(/\D/g, "")); });
    holder.setAttribute("aria-busy", "true");
    return request("commercial_quote_properties", data).then(function (result) {
      holder.innerHTML = result.html || "";
      syncCards(task);
    }).catch(function (error) {
      holder.innerHTML = '<p class="cqt-error"></p>';
      holder.querySelector("p").textContent = error.message;
    }).finally(function () { holder.removeAttribute("aria-busy"); });
  }
  // El inmueble por el que preguntó el cliente y sus similares: se cargan con el tipo de cotización y el consultado entra
  // solo a la bandeja (marcado) la primera vez, si se puede cotizar.
  function loadSimilar(task) {
    var holder = task.querySelector("[data-cqt-similar]");
    if (!holder) return;
    var type = task.querySelector("[data-cqt-type]");
    holder.setAttribute("aria-busy", "true");
    request("commercial_quote_similar", { ticket_pk: task.getAttribute("data-ticket-pk"), tipo: type ? type.value : "" }).then(function (result) {
      holder.innerHTML = result.html || "";
      if (result.agregable && !task._cqtAutoAdded && !state(task).some(function (item) { return item.code === result.base; })) {
        task._cqtAutoAdded = true;
        var card = Array.prototype.find.call(holder.querySelectorAll("[data-cqt-prop]"), function (node) { return node.getAttribute("data-code") === result.base; });
        if (card) { toggle(task, card); return; }
      }
      syncCards(task);
    }).catch(function (error) {
      holder.innerHTML = '<p class="cqt-error"></p>';
      holder.querySelector("p").textContent = error.message;
    }).finally(function () { holder.removeAttribute("aria-busy"); });
  }
  function create(task, form) {
    var selected = state(task);
    if (!selected.length) { showError(task, "Elige al menos un inmueble para cotizar."); return; }
    // El motivo (menos del mínimo) se revisa antes que el formulario: así sale el mensaje del panel y no el del navegador.
    var reasonField = task.querySelector("[data-cqt-reason] textarea");
    if (selected.length < min(task) && reasonField && reasonField.value.trim().length < 15) {
      showError(task, "Cotizar menos de " + min(task) + " inmuebles requiere autorización de gerencia: escribe el motivo (mínimo 15 caracteres) o agrega más inmuebles.");
      reasonField.focus();
      return;
    }
    if (!form.reportValidity()) return;
    var send = task.querySelector("[data-cqt-send]");
    var data = new FormData(form);
    selected.forEach(function (item) { data.append("inmuebles[]", item.code); });
    send.disabled = true;
    send.setAttribute("aria-busy", "true");
    showError(task, "");
    request("commercial_quote_create", data).then(function (result) {
      notify("success", result.message || "Cotización creada.");
      var holder = task.parentElement;
      holder.innerHTML = result.html || "";
      var heading = holder.querySelector("h1");
      if (heading) heading.focus({ preventScroll: true });
      app.dispatchEvent(new CustomEvent("scm:task-updated", { detail: { ticketPk: data.get("ticket_pk"), quoted: !result.pendiente } }));
    }).catch(function (error) {
      showError(task, error.message);
      send.disabled = false;
    }).finally(function () { send.removeAttribute("aria-busy"); });
  }
  function formatMoney(field) {
    var digits = field.value.replace(/\D/g, "").replace(/^0+(?=\d)/, "").slice(0, 13);
    field.value = digits ? "$ " + digits.replace(/\B(?=(\d{3})+(?!\d))/g, ".") : "";
  }

  window.initCommercialQuoteForm = function (task) {
    if (!task || task._cqtReady) return;
    task._cqtReady = true;
    renderTray(task);
    loadSimilar(task);
    search(task, 1);
  };

  // ── Listado ────────────────────────────────────────
  function listValues(page) {
    var form = document.querySelector("[data-cqt-list-filters]");
    var values = {};
    if (form) {
      LIST_FILTERS.forEach(function (name) { if (form.elements[name]) values[name] = form.elements[name].value; });
      if (form.elements.portafolio) values.portafolio = form.elements.portafolio.value;
    }
    values.cq_pag = String(page || 1);
    return values;
  }
  function refreshList(page) {
    var holder = document.querySelector("[data-cqt-list]");
    if (!holder) return;
    var values = listValues(page);
    holder.setAttribute("aria-busy", "true");
    request("commercial_quotes_list", values).then(function (result) {
      holder.innerHTML = result.html || "";
      var url = new URL(window.location.href);
      LIST_FILTERS.concat("cq_pag").forEach(function (name) {
        if (values[name] && !(name === "cq_pag" && values[name] === "1")) url.searchParams.set(name, values[name]);
        else url.searchParams.delete(name);
      });
      window.history.replaceState(window.history.state, "", url);
    }).catch(function (error) { notify("error", error.message); }).finally(function () { holder.removeAttribute("aria-busy"); });
  }

  // ── Autorizaciones de gerencia ─────────────────────
  // Cotizaciones con menos del mínimo: píldoras por estado y, para gerencia, Autorizar o Rechazar con su comentario.
  function authState() {
    var active = document.querySelector('[data-cqt-auth-state][aria-pressed="true"]');
    return active ? active.getAttribute("data-cqt-auth-state") : "pendiente";
  }
  function authBase(stateValue) {
    var data = { ca_estado: stateValue || authState() };
    var form = document.querySelector("[data-cqt-list-filters]");
    if (form && form.elements.portafolio) data.portafolio = form.elements.portafolio.value;
    return data;
  }
  function refreshAuth(stateValue) {
    var holder = document.querySelector("[data-cqt-auth-list]");
    if (!holder) return;
    holder.setAttribute("aria-busy", "true");
    request("commercial_quote_authorizations", authBase(stateValue)).then(function (result) {
      holder.innerHTML = result.html || "";
    }).catch(function (error) { notify("error", error.message); }).finally(function () { holder.removeAttribute("aria-busy"); });
  }
  async function answerAuth(button) {
    var approve = button.getAttribute("data-decision") === "autorizar";
    var id = button.getAttribute("data-cqt-authorize");
    if (!window.Swal) return;
    var answer = await window.Swal.fire({
      title: approve ? "¿Autorizar la solicitud #" + id + "?" : "Rechazar la solicitud #" + id,
      text: approve ? "La cotización se crea a nombre del consultor/a y se le envía al cliente por correo y WhatsApp." : "Le avisamos al consultor/a con tu motivo para que agregue más inmuebles.",
      input: "textarea",
      inputLabel: approve ? "Comentario (opcional)" : "Motivo del rechazo",
      inputAttributes: { maxlength: "1000" },
      showCancelButton: true,
      confirmButtonText: approve ? "Autorizar y enviar" : "Rechazar",
      cancelButtonText: "Cancelar",
      inputValidator: function (value) { if (!approve && String(value || "").trim().length < 10) return "Escribe el motivo (mínimo 10 caracteres)."; }
    });
    if (!answer.isConfirmed) return;
    var data = authBase("pendiente");
    data.id = id;
    data.decision = approve ? "autorizar" : "rechazar";
    data.respuesta = String(answer.value || "").trim();
    button.disabled = true;
    request("commercial_quote_authorize", data).then(function (result) {
      notify("success", result.message || "Solicitud respondida.");
      var holder = document.querySelector("[data-cqt-auth-list]");
      if (holder) holder.innerHTML = result.html || "";
      if (approve) refreshList(1);
    }).catch(function (error) { notify("error", error.message); button.disabled = false; });
  }

  // Al llegar desde el aviso de una solicitud, la pantalla va a esa fila resaltada.
  function focusAuthTarget() {
    var target = document.querySelector("[data-cqt-auth-target]");
    if (target && !target._cqtSeen) { target._cqtSeen = true; target.scrollIntoView({ block: "center" }); }
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", focusAuthTarget); else focusAuthTarget();

  // ── Visor ──────────────────────────────────────────
  function closeViewer() {
    var viewer = document.getElementById("cqt-viewer");
    if (!viewer) return;
    viewer.remove();
    if (viewerReturn && document.contains(viewerReturn)) viewerReturn.focus();
  }
  function openViewer(button) {
    var data = { id: button.getAttribute("data-cqt-view") };
    if (button.getAttribute("data-ticket-pk")) data.ticket_pk = button.getAttribute("data-ticket-pk");
    viewerReturn = button;
    button.disabled = true;
    request("commercial_quote_view", data).then(function (result) {
      closeViewer();
      var viewer = document.createElement("div");
      viewer.id = "cqt-viewer";
      viewer.className = "cqt-viewer";
      viewer.setAttribute("role", "dialog");
      viewer.setAttribute("aria-modal", "true");
      viewer.setAttribute("aria-labelledby", "cqt-viewer-title");
      viewer.innerHTML = result.html || "";
      document.body.appendChild(viewer);
      var close = viewer.querySelector("[data-cqt-viewer-close]");
      if (close) close.focus();
    }).catch(function (error) { notify("error", error.message); }).finally(function () { button.disabled = false; });
  }
  function copy(text) {
    var done = function () { notify("success", "Enlace copiado."); };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done).catch(function () { window.prompt("Copia el enlace:", text); });
    } else {
      window.prompt("Copia el enlace:", text);
    }
  }

  // ── Delegación ─────────────────────────────────────
  // Solo cuenta como clic en el fondo si también se presionó ahí: seleccionar texto (copiar, borrar) y soltar afuera no cierra.
  var pressedOn = null;
  document.addEventListener("mousedown", function (event) { pressedOn = event.target; }, true);
  document.addEventListener("click", function (event) {
    var target = event.target;
    if (!(target instanceof Element)) return;
    var view = target.closest("[data-cqt-view]");
    if (view) { event.preventDefault(); openViewer(view); return; }
    var copyButton = target.closest("[data-cqt-copy]");
    if (copyButton) { event.preventDefault(); copy(copyButton.getAttribute("data-cqt-copy")); return; }
    if (target.closest("[data-cqt-viewer-close]") || (target.id === "cqt-viewer" && pressedOn === target)) { closeViewer(); return; }
    if (target.id === "cqt-viewer") return;
    var task = target.closest("[data-cqt-task]");
    if (task) {
      var moreButton = target.closest("[data-cqt-more-toggle]");
      if (moreButton) { toggleMore(task, moreButton.getAttribute("aria-expanded") !== "true"); return; }
      var toggleButton = target.closest("[data-cqt-toggle]");
      if (toggleButton) { toggle(task, toggleButton.closest("[data-cqt-prop]")); return; }
      var remove = target.closest("[data-cqt-remove]");
      if (remove) {
        var code = remove.getAttribute("data-cqt-remove");
        task._cqtSelected = state(task).filter(function (item) { return item.code !== code; });
        renderTray(task);
        return;
      }
      var pageButton = target.closest("[data-cqt-page]");
      if (pageButton) {
        search(task, parseInt(pageButton.getAttribute("data-cqt-page"), 10)).then(function () {
          var results = task.querySelector("[data-cqt-results]");
          if (results) results.scrollIntoView({ block: "start", behavior: "smooth" });
        });
        return;
      }
    }
    var authButton = target.closest("[data-cqt-authorize]");
    if (authButton) { event.preventDefault(); answerAuth(authButton); return; }
    var authPill = target.closest("[data-cqt-auth-state]");
    if (authPill) {
      document.querySelectorAll("[data-cqt-auth-state]").forEach(function (pill) { pill.setAttribute("aria-pressed", pill === authPill ? "true" : "false"); });
      refreshAuth(authPill.getAttribute("data-cqt-auth-state"));
      return;
    }
    var listPage = target.closest("[data-cqt-list-page]");
    if (listPage) { refreshList(parseInt(listPage.getAttribute("data-cqt-list-page"), 10)); return; }
    if (target.closest("[data-cqt-list-clear]")) {
      var form = document.querySelector("[data-cqt-list-filters]");
      if (form) LIST_FILTERS.forEach(function (name) { if (form.elements[name]) form.elements[name].value = ""; });
      refreshList(1);
    }
  });
  document.addEventListener("submit", function (event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (form.matches("[data-cqt-list-filters]")) { event.preventDefault(); refreshList(1); return; }
    var task = form.closest("[data-cqt-task]");
    if (!task) return;
    event.preventDefault();
    if (form.matches("[data-cqt-search]")) search(task, 1);
    else if (form.matches("[data-cqt-create]")) create(task, form);
  });
  document.addEventListener("reset", function (event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches("[data-cqt-search]")) return;
    var task = form.closest("[data-cqt-task]");
    if (task) window.setTimeout(function () { search(task, 1); }, 0);
  });
  document.addEventListener("change", function (event) {
    var field = event.target;
    if (!(field instanceof Element)) return;
    var task = field.closest("[data-cqt-task]");
    if (!task) return;
    if (field.matches("[data-cqt-type]")) loadSimilar(task);
    if (field.matches("[data-cqt-type]") || (field.closest("[data-cqt-search]") && field.tagName === "SELECT") || field.matches("[name=ocultar_vencidos]")) search(task, 1);
  });
  document.addEventListener("input", function (event) {
    if (event.target instanceof Element && event.target.matches("[data-cqt-money]")) formatMoney(event.target);
  });
  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape" && document.getElementById("cqt-viewer")) { event.stopPropagation(); closeViewer(); }
  }, true);
})();
