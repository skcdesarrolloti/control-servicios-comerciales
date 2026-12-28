(function () {
  "use strict";

  var root = document.getElementById("scm-app");
  if (!root) return;

  var runtime = {};
  try {
    runtime = JSON.parse(root.getAttribute("data-scm-runtime") || "{}");
  } catch (_error) {}

  var apiUrl = runtime.ajaxUrl || "api.php";
  var nonce = runtime.nonce || "";
  var ticketsPanel = root.querySelector("[data-commercial-tickets-panel]");
  var calendarPanel = root.querySelector("[data-commercial-calendar-panel]");
  var tabsNav = root.querySelector("[data-commercial-tabs]");
  var globalFilter = root.querySelector("[data-commercial-global-filter-form]");
  var caseModal = document.getElementById("commercial-case-modal");
  var caseContent = caseModal && caseModal.querySelector("[data-commercial-case-content]");
  var advisoryModal = null;
  var advisoryQueueActive = false;
  // Popup del Inicio desde el que se abrió «Actualizar inmueble»: se vuelve a mostrar al cerrar el formulario sin guardar
  // (si se guardó, la página se recarga y el popup se abre solo con los datos al día).
  var reopenAdvisoryKey = "";
  var currentCasePk = "";
  var lastFocused = null;
  var listRequest = null;
  // El loader de la marca lo abrió una carga del listado (filtrar inmuebles): solo esa lo cierra.
  var listLoaderShown = false;
  var PROPERTIES_LOADER = { title: "Buscando inmuebles", detail: "Estamos aplicando los filtros. Puede tardar unos segundos." };
  var detailRequest = null;
  var actionMap = {
    reply: "commercial_ticket_reply",
    note: "commercial_ticket_note",
    follow_up: "commercial_ticket_follow_up",
    contact: "commercial_ticket_contact",
    postpone: "commercial_ticket_postpone",
    resume_date: "commercial_ticket_resume_date",
    activate: "commercial_ticket_activate",
    close: "commercial_ticket_close",
    sold: "commercial_ticket_mark_sold",
    status: "commercial_ticket_status",
    reassign: "commercial_ticket_reassign",
    edit: "commercial_ticket_edit",
  };

  function loadingMarkup() {
    return (
      '<div class="w-full py-28 flex flex-col items-center justify-center text-center p-8">' +
        '<div class="relative w-16 h-16 mb-4 flex items-center justify-center">' +
          '<div class="absolute inset-0 rounded-2xl bg-gradient-to-tr from-[#F8CF4A]/30 to-[#1E3C76]/20 animate-pulse"></div>' +
          '<div class="w-14 h-14 rounded-2xl bg-gradient-to-br from-[#061D49] to-[#1E3C76] flex items-center justify-center shadow-lg text-white">' +
            '<span class="material-symbols-outlined text-[28px] text-[#F8CF4A]">task_alt</span>' +
          '</div>' +
        '</div>' +
        '<h3 class="text-base font-bold text-[#061D49]">Cargando información de la tarea…</h3>' +
        '<p class="text-xs text-secondary/70 mt-1 max-w-sm">Obteniendo expediente comercial, historial de gestiones y opciones disponibles</p>' +
        '<div class="sicv-search-modal__progress mt-5"><span></span><span></span><span></span></div>' +
      '</div>'
    );
  }

  function notify(type, message) {
    if (window.Swal && typeof window.Swal.fire === "function") {
      window.Swal.fire({
        toast: true,
        position: "top-end",
        icon: type,
        title: message,
        showConfirmButton: false,
        timer: type === "success" ? 2600 : 5000,
        timerProgressBar: true,
      });
      return;
    }
    window.alert(message);
  }

  // Historial del inmueble desde su tarjeta: el informe consolidado del panel inmobiliario (commercial_property_history).
  // Solo se muestra la respuesta del último inmueble que se abrió: si se cierra y se abre otro, la que llega tarde se descarta.
  var propertyDetailTurn = 0;
  var propertyHistoryTurn = 0;

  function openPropertyHistory(code) {
    var modal = document.getElementById("commercial-property-history-modal");
    var content = modal && modal.querySelector("[data-commercial-property-history-content]");
    var pdfBtn = modal && modal.querySelector("[data-commercial-property-history-pdf]");
    if (!code || !modal || !content) return;
    content.innerHTML = '<div class="flex items-center justify-center py-28 text-secondary gap-3"><span class="w-3 h-3 rounded-full bg-primary animate-ping"></span><p class="text-sm font-medium">Cargando el historial del inmueble #' + escapeHtml(code) + "…</p></div>";
    var turn = ++propertyHistoryTurn;
    if (pdfBtn) { pdfBtn.disabled = true; pdfBtn.setAttribute("data-code", code); }
    setStandaloneModal(modal, true);
    request("commercial_property_history", { codigo: code })
      .then(function (res) {
        if (turn !== propertyHistoryTurn) return;
        if (res && res.pedido !== undefined && String(res.pedido) !== String(code)) throw new Error("La respuesta no es del inmueble #" + code + ". Vuelve a abrirlo.");
        content.innerHTML = (res && res.html) || "";
        if (window.scmPropertyHistoryBind) window.scmPropertyHistoryBind(content);
        if (pdfBtn) pdfBtn.disabled = false;
      })
      .catch(function (err) {
        if (turn !== propertyHistoryTurn) return;
        notify("error", (err && err.message) || "No se pudo cargar el historial del inmueble.");
        setStandaloneModal(modal, false);
      });
  }

  function downloadPropertyHistoryPdf(button) {
    var code = button.getAttribute("data-code") || "";
    if (!code) return;
    var body = new FormData();
    body.set("action", "commercial_property_history_pdf");
    body.set("nonce", nonce);
    body.set("codigo", code);
    if (window.SCMLoader) window.SCMLoader.show({ title: "Generando el PDF", detail: "Preparamos el historial del inmueble #" + code + ". Puede tardar unos segundos.", icon: "pdf" });
    fetch(apiUrl, { method: "POST", credentials: "same-origin", body: body })
      .then(function (response) {
        if (!response.ok || (response.headers.get("Content-Type") || "").indexOf("application/pdf") !== 0) {
          return response.json().catch(function () { return null; }).then(function (json) {
            throw new Error((json && json.data && json.data.message) || "No se pudo generar el PDF.");
          });
        }
        var match = /filename="([^"]+)"/.exec(response.headers.get("Content-Disposition") || "");
        return response.blob().then(function (blob) {
          var url = URL.createObjectURL(blob);
          var link = document.createElement("a");
          link.href = url;
          link.download = match ? match[1] : "historial-inmueble-" + code + ".pdf";
          document.body.appendChild(link);
          link.click();
          link.remove();
          window.setTimeout(function () { URL.revokeObjectURL(url); }, 60000);
          if (window.SCMLoader) window.SCMLoader.hide();
        });
      })
      .catch(function (err) {
        if (window.SCMLoader) window.SCMLoader.fail((err && err.message) || "No se pudo generar el PDF.");
        else notify("error", (err && err.message) || "No se pudo generar el PDF.");
      });
  }

  // Transferir el inmueble a otro funcionario (commercial_property_transfer), como el formulario "Transferir inmueble".
  function openPropertyTransferPopup(button) {
    var code = button.getAttribute("data-commercial-property-transfer") || "";
    var currentId = button.getAttribute("data-current-id") || "";
    var currentName = button.getAttribute("data-current-name") || "Sin asignar";
    if (!code || !window.Swal) return;
    window.Swal.fire({ title: "Cargando funcionarios…", didOpen: function () { window.Swal.showLoading(); }, allowOutsideClick: false, showConfirmButton: false });
    request("commercial_property_transfer_options", { codigo: code })
      .then(function (res) {
        var options = ((res && res.funcionarios) || []).filter(function (item) { return item.id !== currentId; }).map(function (item) {
          return '<option value="' + escapeHtml(item.id) + '">' + escapeHtml(item.name) + "</option>";
        }).join("");
        return window.Swal.fire({
          title: "Transferir inmueble #" + code,
          html:
            '<div style="text-align:left;display:grid;gap:12px;font-size:14px">' +
              '<p style="margin:0;color:#475569">Asignado ahora a <strong>' + escapeHtml(currentName) + "</strong>. " +
              "Quien lo reciba queda como responsable en el inmueble, en la web y en su historial.</p>" +
              '<label style="display:grid;gap:4px;font-weight:600">¿Transferir a?' +
                '<select id="scm-property-transfer-select" class="swal2-select" style="margin:0;width:100%;font-size:14px"><option value="">Selecciona una opción</option>' + options + "</select></label>" +
            "</div>",
          showCancelButton: true,
          confirmButtonText: "Transferir inmueble",
          cancelButtonText: "Cancelar",
          focusConfirm: false,
          showLoaderOnConfirm: true,
          allowOutsideClick: function () { return !window.Swal.isLoading(); },
          preConfirm: function () {
            var target = (document.getElementById("scm-property-transfer-select") || {}).value || "";
            if (!target) {
              window.Swal.showValidationMessage("Selecciona a la persona que recibe el inmueble.");
              return false;
            }
            return request("commercial_property_transfer", { codigo: code, id_empleado: target })
              .catch(function (err) {
                window.Swal.showValidationMessage((err && err.message) || "No se pudo transferir el inmueble.");
                return false;
              });
          },
        });
      })
      .then(function (result) {
        if (!result || !result.isConfirmed || !result.value) return;
        notify("success", result.value.message || "Inmueble transferido.");
        window.setTimeout(function () { window.location.reload(); }, 900);
      })
      .catch(function (err) {
        window.Swal.close();
        notify("error", (err && err.message) || "No se pudieron cargar los funcionarios.");
      });
  }

  // Cambiar estado del inmueble desde su tarjeta: actualiza el CCT y el post type (commercial_property_change_status).
  function propertyStatusLabel(state) {
    return state === "Publico" ? "Público" : state;
  }

  function openPropertyStatusPopup(button) {
    var code = button.getAttribute("data-commercial-property-status") || "";
    var current = button.getAttribute("data-current") || "";
    // Dejarlo Público es publicarlo: abre el mismo formulario de Publicar inmueble, con sus revisiones.
    var canPublish = button.getAttribute("data-can-publish") === "1";
    var states = [];
    try { states = JSON.parse(button.getAttribute("data-states") || "[]"); } catch (e) { states = []; }
    if (!code || !states.length || !window.Swal) return;
    var options = states.map(function (state) {
      return '<option value="' + escapeHtml(state) + '"' + (state === current ? " disabled" : "") + ">" +
        escapeHtml(propertyStatusLabel(state)) + (state === current ? " (actual)" : "") + "</option>";
    }).join("");
    window.Swal.fire({
      title: "Cambiar estado del inmueble #" + code,
      html:
        '<div style="text-align:left;display:grid;gap:12px;font-size:14px">' +
          '<p style="margin:0;color:#475569">Estado actual: <strong>' + escapeHtml(propertyStatusLabel(current) || "Sin estado") + "</strong>. " +
          "El cambio se guarda en el inmueble y en la web (solo los públicos se ven en el sitio).</p>" +
          '<label style="display:grid;gap:4px;font-weight:600">Nuevo estado' +
            '<select id="scm-property-status-select" class="swal2-select" style="margin:0;width:100%;font-size:14px"><option value="">Selecciona…</option>' + options + "</select></label>" +
          '<label style="display:grid;gap:4px;font-weight:600">Observación <span style="font-weight:400;color:#64748b">(opcional, queda en el historial)</span>' +
            '<textarea id="scm-property-status-note" class="swal2-textarea" rows="3" maxlength="1000" style="margin:0;width:100%;font-size:14px"></textarea></label>' +
        "</div>",
      showCancelButton: true,
      confirmButtonText: "Guardar estado",
      cancelButtonText: "Cancelar",
      focusConfirm: false,
      showLoaderOnConfirm: true,
      allowOutsideClick: function () { return !window.Swal.isLoading(); },
      preConfirm: function () {
        var state = (document.getElementById("scm-property-status-select") || {}).value || "";
        var note = (document.getElementById("scm-property-status-note") || {}).value || "";
        if (!state) {
          window.Swal.showValidationMessage("Elige el nuevo estado.");
          return false;
        }
        if (state === "Publico") {
          if (canPublish) return { publish: true };
          window.Swal.showValidationMessage("No se puede dejar Público desde aquí: se hace con «Publicar inmueble», que pide su permiso y la información completa.");
          return false;
        }
        return request("commercial_property_change_status", { codigo: code, estado: state, observacion: note })
          .catch(function (err) {
            window.Swal.showValidationMessage((err && err.message) || "No se pudo cambiar el estado.");
            return false;
          });
      },
    }).then(function (result) {
      if (!result.isConfirmed || !result.value) return;
      if (result.value.publish) {
        notify("info", "Revisa la información y publícalo desde este formulario.");
        openPropertyOperation("publicar", code, button);
        return;
      }
      notify("success", (result.value && result.value.message) || "Estado actualizado.");
      window.setTimeout(function () { window.location.reload(); }, 900);
    });
  }

  // Despublicar inmueble (CommercialPropertyUnpublishService): estado, motivo, información adicional y evidencia, con
  // el diseño de los popups del panel. Los portales lo retiran solos en su próxima sincronización.
  var UNPUBLISH_ICONS = { Arrendado: "key", Vendido: "sell", Desistido: "do_not_disturb_on", Ocupado: "person_pin_circle", Vetado: "block" };
  function openPropertyUnpublish(button) {
    var code = button.getAttribute("data-commercial-property-unpublish") || "";
    if (!code || button.disabled) return;
    button.disabled = true;
    request("commercial_property_unpublish_form", { codigo: code }).then(function (data) {
      var previous = document.querySelector("[data-commercial-unpublish-dialog]");
      if (previous) previous.remove();
      var dialog = document.createElement("div");
      dialog.className = "fixed inset-0 z-[80] flex items-center justify-center p-3 sm:p-6 bg-[#061D49]/55 backdrop-blur-sm";
      dialog.setAttribute("data-commercial-unpublish-dialog", "");
      dialog.setAttribute("role", "dialog"); dialog.setAttribute("aria-modal", "true"); dialog.setAttribute("aria-labelledby", "scm-unpublish-title");
      var states = (data.estados || []).map(function (state, index) {
        return '<label class="cursor-pointer"><input type="radio" name="estado" value="' + escapeHtml(state) + '" class="peer sr-only"' + (index === 0 ? " required" : "") + '>' +
          '<span class="flex flex-col items-center gap-1 px-3 py-3 rounded-2xl border border-surface-container bg-white text-xs font-semibold text-on-surface peer-checked:border-primary peer-checked:ring-1 peer-checked:ring-primary peer-checked:bg-[#fff8e1] peer-checked:text-primary peer-focus-visible:ring-2 peer-focus-visible:ring-primary transition-colors">' +
          '<span class="material-symbols-outlined text-[22px]">' + (UNPUBLISH_ICONS[state] || "unpublished") + "</span>" + escapeHtml(state) + "</span></label>";
      }).join("");
      var reasons = (data.motivos || []).map(function (item) { return '<option value="' + escapeHtml(item.value) + '">' + escapeHtml(item.label) + "</option>"; }).join("");
      var agencies = (data.inmobiliarias || []).map(function (name) { return '<option value="' + escapeHtml(name) + '">' + escapeHtml(name) + "</option>"; }).join("");
      var field = "w-full rounded-xl bg-surface-container-low border border-outline-variant/40 px-3 py-2.5 text-sm text-on-surface focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary outline-none";
      dialog.innerHTML =
        '<form class="bg-white w-full max-w-lg rounded-3xl shadow-modal border border-surface-container overflow-hidden flex flex-col max-h-[92vh]" data-unpublish-form>' +
          '<header class="px-6 pt-6 pb-4 flex items-start gap-3 border-b border-surface-container">' +
            '<span class="w-11 h-11 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined">unpublished</span></span>' +
            '<div class="min-w-0"><h3 class="text-base font-bold text-[#061D49]" id="scm-unpublish-title">Despublicar inmueble #' + escapeHtml(code) + '</h3>' +
            '<p class="text-xs text-secondary mt-1 leading-relaxed">Sale del sitio web y los portales lo retiran en su próxima sincronización. Se avisa al propietario y al consultor/a del inmueble.</p></div></header>' +
          '<div class="px-6 py-5 space-y-4 overflow-y-auto">' +
            // Lo que pidió el propietario y su respuesta (CommercialOwnerRequestsView::answerBlock, ya escapado en el servidor).
            (data.solicitudes_html || "") +
            '<fieldset><legend class="text-xs font-bold text-on-surface mb-2">¿Cómo queda el inmueble? *</legend><div class="grid grid-cols-3 sm:grid-cols-5 gap-2">' + states + "</div></fieldset>" +
            '<label class="block text-xs font-bold text-on-surface">Motivo de la despublicación *<select name="motivo" required class="mt-1.5 ' + field + '"><option value="">Selecciona el motivo</option>' + reasons + "</select></label>" +
            // Arrendado, Vendido o un motivo que dice que fue con otra inmobiliaria: con cuál (opcional; si no está, se escribe y queda en el catálogo).
            '<div data-unpublish-agency hidden><label for="scm-unpublish-agency" class="block text-xs font-bold text-on-surface">¿Con qué inmobiliaria? <span class="font-normal text-secondary">(opcional)</span></label>' +
            '<select id="scm-unpublish-agency" name="inmobiliaria" multiple data-allow-create data-max="1" data-close-on-pick data-placeholder="Busca o escribe la inmobiliaria…" disabled class="mt-1.5 ' + field + '">' + agencies + "</select>" +
            '<p class="text-[11px] text-secondary mt-1">Si no está en la lista, escríbela y elige «Agregar». Si el propietario no lo dijo, déjalo vacío.</p></div>' +
            '<label class="block text-xs font-bold text-on-surface">Información adicional <span class="font-normal text-secondary">(opcional)</span><textarea name="informacion" rows="3" maxlength="2000" class="mt-1.5 ' + field + '" placeholder="Evidencia o razón de la despublicación"></textarea></label>' +
            '<label class="block text-xs font-bold text-on-surface">Evidencia <span class="font-normal text-secondary">(opcional · JPG o PNG)</span><input type="file" name="evidencia" accept="image/jpeg,image/png" class="mt-1.5 ' + field + '"></label>' +
            '<p class="text-xs text-rose-700 font-semibold" role="alert" data-unpublish-error hidden></p>' +
          "</div>" +
          '<footer class="px-6 py-3.5 bg-surface-container-low border-t border-surface-container flex items-center justify-end gap-2">' +
            '<button type="button" class="px-4 py-2 rounded-xl bg-white border border-surface-container hover:bg-surface-container text-on-surface text-xs font-semibold cursor-pointer" data-unpublish-cancel>Cancelar</button>' +
            '<button type="submit" class="px-5 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold shadow-sm flex items-center gap-1.5 cursor-pointer disabled:opacity-60" data-unpublish-submit><span class="material-symbols-outlined text-[15px]">unpublished</span><span>Despublicar</span></button>' +
          "</footer></form>";
      document.body.appendChild(dialog);
      var form = dialog.querySelector("[data-unpublish-form]"), error = dialog.querySelector("[data-unpublish-error]");
      var close = function () { dialog.remove(); if (document.contains(button)) button.focus(); };
      var agencyBox = form.querySelector("[data-unpublish-agency]"), agencyStates = data.estados_inmobiliaria || [], agencyPattern = new RegExp(data.patron_inmobiliaria || "$^");
      var syncAgency = function () {
        var state = form.querySelector('input[name="estado"]:checked'), reason = form.elements.motivo;
        var text = reason && reason.value ? reason.value.normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase() : "";
        var active = (state && agencyStates.indexOf(state.value) !== -1) || (text !== "" && agencyPattern.test(text));
        agencyBox.hidden = !active;
        agencyBox.querySelector("select").disabled = !active;
      };
      form.addEventListener("change", function (event) { if (event.target.name === "estado" || event.target.name === "motivo") syncAgency(); });
      dialog.addEventListener("click", function (event) { if (event.target === dialog || event.target.closest("[data-unpublish-cancel]")) close(); });
      dialog.addEventListener("keydown", function (event) { if (event.key === "Escape") { event.preventDefault(); event.stopPropagation(); close(); } });
      form.addEventListener("submit", function (event) {
        event.preventDefault();
        error.hidden = true;
        if (!form.reportValidity()) return;
        var submit = form.querySelector("[data-unpublish-submit]"), body = new FormData(form);
        body.set("codigo", code);
        submit.disabled = true;
        request("commercial_property_unpublish", body).then(function (result) {
          var fromUpdates = !!button.closest("[data-commercial-property-rows]");
          close();
          notify("success", result.message || "Inmueble despublicado.");
          // Desde Actualizaciones solo se recarga la lista, con los filtros que había.
          if (fromUpdates) { loadPropertyUpdates(); return; }
          window.setTimeout(function () { window.location.reload(); }, 900);
        }).catch(function (err) { error.textContent = err.message || "No se pudo despublicar."; error.hidden = false; submit.disabled = false; });
      });
      var first = form.querySelector('input[name="estado"]'); if (first) first.focus();
    }).catch(function (err) { notify("error", err.message || "No se pudo abrir el formulario."); })
      .then(function () { button.disabled = false; });
  }

  // Destacar y liberar desde la tarjeta del inmueble (CommercialHighlights): popups con el diseño de Despublicar.
  function highlightDialog(name, html) {
    var previous = document.querySelector("[data-commercial-highlight-dialog]");
    if (previous) previous.remove();
    var dialog = document.createElement("div");
    dialog.className = "fixed inset-0 z-[80] flex items-center justify-center p-3 sm:p-6 bg-[#061D49]/55 backdrop-blur-sm";
    dialog.setAttribute("data-commercial-highlight-dialog", name);
    dialog.setAttribute("role", "dialog"); dialog.setAttribute("aria-modal", "true"); dialog.setAttribute("aria-labelledby", "scm-highlight-title");
    dialog.innerHTML = html;
    document.body.appendChild(dialog);
    return dialog;
  }

  function highlightHeader(icon, title, detail) {
    return '<header class="px-6 pt-6 pb-4 flex items-start gap-3 border-b border-surface-container">' +
      '<span class="w-11 h-11 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined">' + icon + "</span></span>" +
      '<div class="min-w-0"><h3 class="text-base font-bold text-[#061D49]" id="scm-highlight-title">' + escapeHtml(title) + "</h3>" +
      '<p class="text-xs text-secondary mt-1 leading-relaxed">' + escapeHtml(detail) + "</p></div></header>";
  }

  function highlightBind(dialog, button, submit) {
    var form = dialog.querySelector("form"), error = dialog.querySelector("[data-highlight-error]");
    var close = function () { dialog.remove(); if (document.contains(button)) button.focus(); };
    dialog.addEventListener("click", function (event) { if (event.target === dialog || event.target.closest("[data-highlight-cancel]")) close(); });
    dialog.addEventListener("keydown", function (event) { if (event.key === "Escape") { event.preventDefault(); event.stopPropagation(); close(); } });
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      error.hidden = true;
      if (!form.reportValidity()) return;
      var send = form.querySelector("[data-highlight-submit]");
      send.disabled = true;
      submit(new FormData(form)).then(function (result) {
        close();
        notify("success", (result && result.message) || "Listo.");
        window.setTimeout(function () { window.location.reload(); }, 900);
      }).catch(function (err) { error.textContent = (err && err.message) || "No se pudo completar."; error.hidden = false; send.disabled = false; });
    });
    var first = form.querySelector("input:not([disabled]), select"); if (first) first.focus();
  }

  function highlightPortalState(portal) {
    if (portal.active) return "Ya está destacado aquí";
    if (portal.pending) return "Tiene una solicitud pendiente";
    if (!portal.assigned) return "No tienes cupos asignados";
    if (portal.limit && portal.portal_in_use >= portal.limit) return "Límite general lleno (" + portal.portal_in_use + " de " + portal.limit + ")";
    if (portal.portal_free === 0) return "El portal no tiene cupos libres";
    if (!portal.available) return "Sin cupos libres";
    return "";
  }

  function openHighlightDialog(button) {
    var code = button.getAttribute("data-commercial-highlight-open") || "";
    if (!code || button.disabled) return;
    button.disabled = true;
    request("commercial_highlight_options", { codigo: code }).then(function (data) {
      var totals = data.totals || {};
      var stat = function (value, label, tone) {
        return '<div class="p-3 rounded-2xl ' + tone + ' text-center"><span class="block text-2xl font-bold">' + (Number(value) || 0) + '</span><span class="text-[11px] font-semibold uppercase tracking-wide">' + label + "</span></div>";
      };
      var free = 0;
      var portals = (data.portals || []).map(function (portal) {
        var reason = highlightPortalState(portal);
        if (!reason) free += 1;
        return '<label class="' + (reason ? "cursor-not-allowed" : "cursor-pointer") + '"><input type="radio" name="portal" value="' + escapeHtml(portal.key) + '" class="peer sr-only" required' + (reason ? " disabled" : "") + ">" +
          '<span class="flex items-center justify-between gap-3 px-3.5 py-2.5 rounded-2xl border border-surface-container bg-white text-xs peer-checked:border-primary peer-checked:ring-1 peer-checked:ring-primary peer-checked:bg-[#fff8e1] peer-focus-visible:ring-2 peer-focus-visible:ring-primary peer-disabled:opacity-55 transition-colors">' +
            '<span class="min-w-0"><span class="block font-bold text-on-surface">' + escapeHtml(portal.label) + "</span>" +
            '<span class="block text-[11px] text-secondary">' + (Number(portal.assigned) || 0) + " cupos · " + (Number(portal.used) || 0) + " usados · " + (Number(portal.pending) || 0) + " pendientes" + (reason ? " · " + escapeHtml(reason) : "") + "</span>" +
            (portal.note ? '<span class="block text-[11px] text-secondary">' + escapeHtml(portal.note) + "</span>" : "") + "</span>" +
            '<span class="shrink-0 px-2.5 py-0.5 rounded-full text-[11px] font-bold ' + (reason ? "bg-surface-container text-secondary" : "bg-inverse-surface text-on-secondary") + '">' + (Number(portal.available) || 0) + " sin asignar</span>" +
          "</span></label>";
      }).join("");
      var reasons = (data.reasons || []).map(function (item) { return '<option value="' + escapeHtml(item.value) + '">' + escapeHtml(item.label) + "</option>"; }).join("");
      var field = "w-full rounded-xl bg-surface-container-low border border-outline-variant/40 px-3 py-2.5 text-sm text-on-surface focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary outline-none";
      var blocked = !data.publico ? "Solo se puede destacar un inmueble público. Este está en estado " + (data.estado || "sin estado") + "." : (!free ? "No tienes cupos sin asignar en ningún portal para este inmueble." : "");
      var dialog = highlightDialog("destacar",
        '<form class="bg-white w-full max-w-xl rounded-3xl shadow-modal border border-surface-container overflow-hidden flex flex-col max-h-[92vh]">' +
          highlightHeader("star", "Destacar inmueble #" + code, "Elige el portal y la razón. Se descuenta uno de tus cupos y el encargado lo activa en el portal.") +
          '<div class="px-6 py-5 space-y-4 overflow-y-auto">' +
            '<div class="grid grid-cols-3 gap-2" data-highlight-totals>' +
              stat(totals.assigned, "Tus cupos", "bg-surface-container text-on-surface") +
              stat(totals.in_use, "Asignados", "bg-surface-container-low text-on-surface") +
              stat(totals.available, "Sin asignar", "bg-primary/10 text-primary") +
            "</div>" +
            '<p class="text-[11px] text-secondary -mt-2">Asignados: cupos usados y solicitudes pendientes. Sin asignar: los que aún puedes usar.</p>' +
            (blocked ? '<p class="text-xs font-semibold text-on-surface bg-surface-container-low rounded-xl p-3 border border-surface-container">' + escapeHtml(blocked) + "</p>" : "") +
            '<fieldset><legend class="text-xs font-bold text-on-surface mb-2">Portal *</legend><div class="grid gap-2">' + portals + "</div></fieldset>" +
            '<label class="block text-xs font-bold text-on-surface">Razón *<select name="razon" required class="mt-1.5 ' + field + '"><option value="">Selecciona la razón</option>' + reasons + "</select></label>" +
            '<div class="flex flex-wrap gap-4 text-xs font-semibold text-on-surface">' +
              '<label class="inline-flex items-center gap-2 cursor-pointer"><input type="checkbox" name="oportunidad" value="Si" class="rounded border-outline-variant text-primary focus:ring-primary"> Es una oportunidad</label>' +
              '<label class="inline-flex items-center gap-2 cursor-pointer"><input type="checkbox" name="negociable" value="Si" class="rounded border-outline-variant text-primary focus:ring-primary"> El precio es negociable</label>' +
            "</div>" +
            // Quien activa los destacados puede dejarlo activo de una vez (commercial_highlight_now), sin pasar por Por activar.
            (data.can_activate ? '<label class="flex items-start gap-2.5 p-3 rounded-2xl bg-surface-container-low border border-surface-container text-xs cursor-pointer"><input type="checkbox" name="ya" value="Si" class="mt-0.5 rounded border-outline-variant text-primary focus:ring-primary" data-highlight-now>' +
              '<span><span class="block font-bold text-on-surface">Ya lo destaqué en el portal</span><span class="block text-secondary">Queda activo de una vez con tu cupo, sin pasar por Por activar.</span></span></label>' : "") +
            '<p class="text-xs text-rose-700 font-semibold" role="alert" data-highlight-error hidden></p>' +
          "</div>" +
          '<footer class="px-6 py-3.5 bg-surface-container-low border-t border-surface-container flex items-center justify-end gap-2">' +
            '<button type="button" class="px-4 py-2 rounded-xl bg-white border border-surface-container hover:bg-surface-container text-on-surface text-xs font-semibold cursor-pointer" data-highlight-cancel>Cancelar</button>' +
            '<button type="submit" class="px-5 py-2 rounded-xl bg-primary hover:bg-primary/90 text-white text-xs font-semibold shadow-sm flex items-center gap-1.5 cursor-pointer disabled:opacity-60" data-highlight-submit' + (blocked ? " disabled" : "") + '><span class="material-symbols-outlined text-[15px]">star</span><span data-highlight-submit-label>Solicitar destacado</span></button>' +
          "</footer></form>");
      var now = dialog.querySelector("[data-highlight-now]");
      if (now) now.addEventListener("change", function () { dialog.querySelector("[data-highlight-submit-label]").textContent = now.checked ? "Destacar ya" : "Solicitar destacado"; });
      highlightBind(dialog, button, function (body) {
        var payload = { codigo: code, portal: body.get("portal") || "", razon: body.get("razon") || "", oportunidad: body.get("oportunidad") || "No", negociable: body.get("negociable") || "No" };
        return request(body.get("ya") === "Si" ? "commercial_highlight_now" : "commercial_highlight_request", payload);
      });
    }).catch(function (err) { notify("error", (err && err.message) || "No se pudieron cargar tus cupos."); })
      .then(function () { button.disabled = false; });
  }

  function openReleaseDialog(button) {
    var code = button.getAttribute("data-commercial-release-highlight") || "";
    var portals = [];
    try { portals = JSON.parse(button.getAttribute("data-portals") || "[]"); } catch (e) { portals = []; }
    if (!code || !portals.length) return;
    var option = function (value, label, checked) {
      return '<label class="cursor-pointer"><input type="radio" name="portal" value="' + escapeHtml(value) + '" class="peer sr-only" required' + (checked ? " checked" : "") + ">" +
        '<span class="flex items-center gap-2 px-3.5 py-2.5 rounded-2xl border border-surface-container bg-white text-xs font-semibold text-on-surface peer-checked:border-rose-500 peer-checked:ring-1 peer-checked:ring-rose-500 peer-checked:bg-rose-50 peer-focus-visible:ring-2 peer-focus-visible:ring-primary transition-colors">' +
        '<span class="material-symbols-outlined text-[18px] text-amber-600">star</span>' + escapeHtml(label) + "</span></label>";
    };
    var options = portals.map(function (portal) { return option(portal.key, portal.label, portals.length === 1); }).join("") +
      (portals.length > 1 ? option("todos", "Todos los portales (" + portals.length + ")", false) : "");
    var dialog = highlightDialog("liberar",
      '<form class="bg-white w-full max-w-md rounded-3xl shadow-modal border border-surface-container overflow-hidden flex flex-col max-h-[92vh]">' +
        highlightHeader("star_half", "Liberar destacado del inmueble #" + code, "Esto no lo quita del portal: se avisa al encargado para que lo retire. En Proppit el cupo vuelve cuando se confirme que se quitó allá; en Finca Raíz y Ciencuadras ya se gastó al activarlo y vuelve cuando se renueve el plan.") +
        '<div class="px-6 py-5 space-y-4 overflow-y-auto">' +
          '<fieldset><legend class="text-xs font-bold text-on-surface mb-2">¿Qué portal liberas? *</legend><div class="grid gap-2">' + options + "</div></fieldset>" +
          '<p class="text-xs text-rose-700 font-semibold" role="alert" data-highlight-error hidden></p>' +
        "</div>" +
        '<footer class="px-6 py-3.5 bg-surface-container-low border-t border-surface-container flex items-center justify-end gap-2">' +
          '<button type="button" class="px-4 py-2 rounded-xl bg-white border border-surface-container hover:bg-surface-container text-on-surface text-xs font-semibold cursor-pointer" data-highlight-cancel>Cancelar</button>' +
          '<button type="submit" class="px-5 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold shadow-sm flex items-center gap-1.5 cursor-pointer disabled:opacity-60" data-highlight-submit><span class="material-symbols-outlined text-[15px]">star_half</span><span>Liberar destacado</span></button>' +
        "</footer></form>");
    highlightBind(dialog, button, function (body) {
      return request("commercial_highlight_release", { codigo: code, portal: body.get("portal") || "" });
    });
  }

  // Por activar › Por retirar: lo liberado aquí que sigue destacado en el portal.
  function openHighlightRemoved(button) {
    var code = button.getAttribute("data-code") || "", portal = button.getAttribute("data-portal") || "", keep = button.getAttribute("data-action") === "dejar";
    var dialog = highlightDialog("retirado", highlightAdminForm(keep ? "undo" : "done", keep ? "Dejar destacado el inmueble #" + code : "El inmueble #" + code + " ya no está destacado",
      keep ? "Sigue destacado en " + portal + "." : "Confirma solo si ya lo quitaste en " + portal + ".",
      '<p class="text-sm text-on-surface leading-relaxed">' + (keep ? "Vuelve a contar como destacado, con el cupo de quien lo tenía." : "El cupo queda libre para otro inmueble. Esto no lo quita del portal: hazlo allá primero.") + "</p>",
      keep ? "Dejarlo destacado" : "Ya lo quité", keep ? "undo" : "done"));
    highlightBind(dialog, button, function () { return request("commercial_highlight_removed", { request_id: button.getAttribute("data-highlight-removed") || "", accion: keep ? "dejar" : "quitado" }); });
  }

  // Inmuebles › Destacados en portales (HighlightsAdminView): activar solicitudes, cupos por persona, Premium y reportes.
  // Copia de portales-sucasa panel/src/pages/property-highlights.js con los popups de Destacar.
  var highlightCancel = '<button type="button" class="px-4 py-2 rounded-xl bg-white border border-surface-container hover:bg-surface-container text-on-surface text-xs font-semibold cursor-pointer" data-highlight-cancel>Cancelar</button>';
  var highlightField = "w-full rounded-xl bg-surface-container-low border border-outline-variant/40 px-3 py-2.5 text-sm text-on-surface focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary outline-none";

  function highlightAdminForm(icon, title, detail, body, submitLabel, submitIcon, wide) {
    return '<form class="bg-white w-full ' + (wide ? "max-w-2xl" : "max-w-md") + ' rounded-3xl shadow-modal border border-surface-container overflow-hidden flex flex-col max-h-[92vh]">' +
      highlightHeader(icon, title, detail) +
      '<div class="px-6 py-5 space-y-4 overflow-y-auto">' + body + '<p class="text-xs text-rose-700 font-semibold" role="alert" data-highlight-error hidden></p></div>' +
      '<footer class="px-6 py-3.5 bg-surface-container-low border-t border-surface-container flex items-center justify-end gap-2">' + highlightCancel +
      (submitLabel ? '<button type="submit" class="px-5 py-2 rounded-xl bg-primary hover:bg-primary/90 text-white text-xs font-semibold shadow-sm flex items-center gap-1.5 cursor-pointer disabled:opacity-60" data-highlight-submit><span class="material-symbols-outlined text-[15px]">' + submitIcon + "</span><span>" + escapeHtml(submitLabel) + "</span></button>" : "") +
      "</footer></form>";
  }

  function openHighlightComplete(button) {
    var id = button.getAttribute("data-highlight-admin-complete") || "";
    var code = button.getAttribute("data-code") || "", portal = button.getAttribute("data-portal") || "", who = button.getAttribute("data-requester") || "quien lo pidió";
    var dialog = highlightDialog("activar", highlightAdminForm("star", "Marcar como destacado el inmueble #" + code,
      "Confirma solo si ya lo activaste en " + portal + ".",
      '<p class="text-sm text-on-surface leading-relaxed">Se descuenta un cupo de <strong>' + escapeHtml(who) + "</strong>, el inmueble queda destacado en <strong>" + escapeHtml(portal) + "</strong> y se les avisa a quien lo pidió y al propietario. Esto no lo activa en el portal: hazlo allá primero.</p>",
      "Marcar como destacado", "star"));
    highlightBind(dialog, button, function () { return request("commercial_highlight_complete", { request_id: id }); });
  }

  // Por activar: elegir varias solicitudes ya activadas en el portal y marcarlas de una vez (una petición por solicitud,
  // con las mismas validaciones y avisos que al marcarlas una por una).
  function highlightBulkChecks(all) {
    return Array.prototype.slice.call(root.querySelectorAll("[data-highlight-bulk]" + (all ? "" : ":checked")));
  }

  function refreshHighlightBulk() {
    var button = root.querySelector("[data-highlight-bulk-complete]");
    if (!button) return;
    var chosen = highlightBulkChecks(false).length, every = highlightBulkChecks(true).length;
    button.disabled = !chosen;
    button.querySelector("[data-highlight-bulk-label]").textContent = chosen ? "Marcar " + chosen + (chosen === 1 ? " como destacado" : " como destacados") : "Marcar elegidos como destacados";
    var all = root.querySelector("[data-highlight-bulk-all]");
    if (all) { all.checked = every > 0 && chosen === every; all.indeterminate = chosen > 0 && chosen < every; }
  }

  function openHighlightBulk(button) {
    var items = highlightBulkChecks(false).map(function (input) { return { id: input.value, code: input.getAttribute("data-code") || "", portal: input.getAttribute("data-portal") || "" }; });
    if (!items.length) return;
    var list = items.map(function (item) { return "<li><strong>#" + escapeHtml(item.code) + "</strong> en " + escapeHtml(item.portal) + "</li>"; }).join("");
    var dialog = highlightDialog("activar-varios", highlightAdminForm("done_all", "Marcar " + items.length + (items.length === 1 ? " inmueble" : " inmuebles") + " como destacados",
      "Confirma solo si ya los activaste todos en su portal.",
      '<div data-highlight-bulk-body class="space-y-3 text-sm text-on-surface"><p>Se descuenta un cupo de quien pidió cada uno y se les avisa a esa persona y al propietario. Esto no los activa en el portal: hazlo allá primero.</p><ul class="list-disc pl-5 max-h-48 overflow-y-auto text-xs space-y-1">' + list + "</ul></div>",
      "Marcar como destacados", "done_all", true));
    var form = dialog.querySelector("form"), done = false;
    var close = function () { dialog.remove(); if (done) window.location.reload(); else if (document.contains(button)) button.focus(); };
    dialog.addEventListener("click", function (event) { if (event.target === dialog || event.target.closest("[data-highlight-cancel]")) close(); });
    dialog.addEventListener("keydown", function (event) { if (event.key === "Escape") { event.preventDefault(); close(); } });
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      var send = form.querySelector("[data-highlight-submit]");
      if (!send || send.disabled) return;
      send.disabled = true;
      var loader = window.SCMLoader, ok = 0, failed = [];
      items.reduce(function (chain, item, index) {
        return chain.then(function () {
          if (loader) loader.show({ title: "Marcando destacados", detail: (index + 1) + " de " + items.length + ": #" + item.code + " en " + item.portal + ". No cierres esta ventana.", icon: "image" });
          return sendRequest("commercial_highlight_complete", { request_id: item.id }).then(function () { ok += 1; }).catch(function (err) { failed.push("#" + item.code + " en " + item.portal + ": " + ((err && err.message) || "no se pudo")); });
        });
      }, Promise.resolve()).then(function () {
        if (loader) loader.hide();
        done = ok > 0;
        dialog.querySelector("[data-highlight-bulk-body]").innerHTML = '<p class="p-3 rounded-2xl bg-primary/10 text-primary font-semibold">' + ok + (ok === 1 ? " quedó destacado." : " quedaron destacados.") + "</p>" +
          (failed.length ? '<div><p class="font-semibold">No se pudieron marcar:</p><ul class="list-disc pl-5 text-xs space-y-1 mt-1">' + failed.map(function (text) { return "<li>" + escapeHtml(text) + "</li>"; }).join("") + "</ul></div>" : "");
        send.remove();
        var cancel = dialog.querySelector("[data-highlight-cancel]"); cancel.textContent = "Cerrar"; cancel.focus();
      });
    });
    var first = form.querySelector("[data-highlight-submit]"); if (first) first.focus();
  }

  root.addEventListener("change", function (event) {
    if (event.target.matches("[data-highlight-bulk-all]")) highlightBulkChecks(true).forEach(function (input) { input.checked = event.target.checked; });
    if (event.target.matches("[data-highlight-bulk-all], [data-highlight-bulk]")) refreshHighlightBulk();
  });

  // Inmuebles destacados › Comparar con Proppit: se pegan los códigos que el portal muestra superdestacados, se compara y se
  // registran los que faltan (sin avisos a nadie). Lo que ya no está en el portal solo se informa: se libera desde la lista.
  function openHighlightCompare(button) {
    var portal = button.getAttribute("data-highlight-portal-compare") || "";
    var dialog = highlightDialog("comparar", highlightAdminForm("compare_arrows", "Comparar con Proppit",
      "Encuentra los superdestacados que se activaron allá y aquí no están.",
      '<div data-highlight-compare-body class="space-y-3 text-sm text-on-surface"><p>En Proppit abre <strong>Propiedades</strong>, filtra Estado por <strong>Superdestacadas</strong>, copia la lista completa (todas las páginas) y pégala aquí. También sirven solo los códigos, separados por comas o espacios.</p>' +
        '<label class="block"><span class="block text-xs font-semibold text-secondary mb-1">Superdestacadas de Proppit</span><textarea name="codigos" rows="8" required class="w-full rounded-xl border border-surface-container bg-white px-3 py-2 text-xs"></textarea></label></div>',
      "Comparar", "compare_arrows", true));
    var form = dialog.querySelector("form"), error = dialog.querySelector("[data-highlight-error]"), body = dialog.querySelector("[data-highlight-compare-body]");
    var send = form.querySelector("[data-highlight-submit]"), pasted = "", missing = 0, done = false;
    var close = function () { dialog.remove(); if (done) window.location.reload(); else if (document.contains(button)) button.focus(); };
    var item = function (text, codes) {
      return codes.length ? '<div><p class="font-semibold">' + codes.length + " " + escapeHtml(text) + '</p><p class="text-xs text-secondary break-words">' + escapeHtml(codes.join(", ")) + "</p></div>" : "";
    };
    dialog.addEventListener("click", function (event) { if (event.target === dialog || event.target.closest("[data-highlight-cancel]")) close(); });
    dialog.addEventListener("keydown", function (event) { if (event.key === "Escape") { event.preventDefault(); close(); } });
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      if (send.disabled) return;
      send.disabled = true;
      error.hidden = true;
      var registering = missing > 0;
      if (!registering) pasted = form.elements.codigos.value;
      var loader = window.SCMLoader;
      if (loader) loader.show({ title: registering ? "Registrando destacados" : "Comparando con Proppit", detail: "No cierres esta ventana.", icon: "image" });
      sendRequest(registering ? "commercial_highlight_portal_register" : "commercial_highlight_portal_compare", { portal: portal, codigos: pasted }).then(function (data) {
        if (loader) loader.hide();
        if (registering) {
          done = true;
          body.innerHTML = '<p class="p-3 rounded-2xl bg-primary/10 text-primary font-semibold">Se registraron ' + (data.registered || []).length + " destacados.</p>" + item("no se registraron:", data.skipped || []);
        } else {
          missing = (data.missing || []).length;
          body.innerHTML = '<p class="p-3 rounded-2xl bg-primary/10 text-primary font-semibold">Proppit: ' + data.in_portal + " superdestacados. Aquí ya están " + data.matching + ".</p>" +
            item("faltan aquí y se pueden registrar:", data.missing || []) + item("tienen una solicitud pendiente: márcalos en Por activar.", data.pending || []) +
            item("están aquí, pero no en la lista de Proppit: si ya no están allá, libéralos.", data.extra || []) + item("no son inmuebles públicos: revísalos en Proppit.", data.unknown || []) +
            (missing ? '<p class="text-xs text-secondary">Al registrarlos quedan con el cupo de su consultor/a y con constancia en el historial. No se le avisa a nadie.</p>' : "");
        }
        if (missing && !registering) { send.disabled = false; send.lastElementChild.textContent = "Registrar " + missing; send.focus(); return; }
        send.remove();
        var cancel = dialog.querySelector("[data-highlight-cancel]"); cancel.textContent = "Cerrar"; cancel.focus();
      }).catch(function (err) { if (loader) loader.hide(); error.textContent = (err && err.message) || "No se pudo completar."; error.hidden = false; send.disabled = false; });
    });
    form.elements.codigos.focus();
  }

  // Llenar cupos libres (Inmuebles › Destacados en portales): el agente de destacados persona por persona, cada una en su
  // propia petición para no pasar el tiempo de una petición web con la IA (CommercialHighlightsAgent::start/runPerson).
  function openHighlightAgent(button) {
    var dialog = highlightDialog("agente", highlightAdminForm("auto_awesome", "Llenar cupos libres",
      "El agente pide destacados con los cupos libres de cada persona.",
      '<ul class="text-sm text-on-surface leading-relaxed list-disc pl-5 space-y-1.5" data-highlight-agent-body>' +
        "<li>Cancela las solicitudes de inmuebles que ya no están públicos o que no están en ese portal, y devuelve esos cupos.</li>" +
        "<li>Quita la marca de los destacados que ya cumplieron su tiempo en Finca Raíz y Ciencuadras.</li>" +
        "<li>Con los cupos libres de cada persona, la IA elige <strong>sus propios inmuebles</strong> públicos (con foto, publicados en ese portal, sin destacar ni pedir) y escribe por qué. Los que duran un día los reparte en el mes.</li>" +
        "<li>Las solicitudes quedan en Por activar a nombre de quien tiene el cupo, y a cada uno le llega un correo y un WhatsApp con la lista.</li>" +
        "<li>Los cupos de quien activa (Finca Raíz Black) los llena con los mejores inmuebles de todo el equipo. No usa Mercado Libre.</li></ul>",
      "Llenar cupos", "auto_awesome", true));
    var form = dialog.querySelector("form"), error = dialog.querySelector("[data-highlight-error]");
    var close = function () { dialog.remove(); if (document.contains(button)) button.focus(); };
    var done = false;
    dialog.addEventListener("click", function (event) {
      if (event.target === dialog || event.target.closest("[data-highlight-cancel]")) { close(); if (done) window.location.reload(); }
    });
    dialog.addEventListener("keydown", function (event) { if (event.key === "Escape") { event.preventDefault(); close(); if (done) window.location.reload(); } });
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      var send = form.querySelector("[data-highlight-submit]");
      if (!send || send.disabled) return;
      send.disabled = true;
      error.hidden = true;
      var loader = window.SCMLoader;
      var show = function (title, detail) { if (loader) loader.show({ title: title, detail: detail, icon: "ai" }); };
      var results = [], cancelled = 0, expired = 0;
      show("Revisando los cupos libres", "Cancelamos lo que ya no está público y vemos quién tiene cupos. No cierres esta ventana.");
      sendRequest("commercial_highlight_agent_start", {}).then(function (data) {
        cancelled = Number(data.cancelled) || 0;
        expired = Number(data.expired) || 0;
        var people = data.people || [];
        return people.reduce(function (chain, person, index) {
          return chain.then(function () {
            show("El agente está eligiendo inmuebles", "Persona " + (index + 1) + " de " + people.length + ": " + person.nombre + " (" + person.cupos + " cupos libres). No cierres esta ventana.");
            return sendRequest("commercial_highlight_agent_person", { id_empleado: person.id })
              .then(function (row) { results.push(row); })
              .catch(function (err) { results.push({ nombre: person.nombre, creadas: 0, fallidas: 0, omitida: (err && err.message) || "No se pudo." }); });
          });
        }, Promise.resolve());
      }).then(function () {
        if (loader) loader.hide();
        done = true;
        var total = results.reduce(function (sum, row) { return sum + (Number(row.creadas) || 0); }, 0);
        var rows = results.map(function (row) {
          var detail = row.omitida ? escapeHtml(row.omitida) : (Number(row.creadas) || 0) + " solicitudes" + (row.fallidas ? " · " + row.fallidas + " no se pudieron" : "") + (row.ia ? " · eligió la IA" : " · orden calculado");
          return '<li class="flex items-start justify-between gap-3 py-2 border-b border-surface-container last:border-0"><span class="font-semibold">' + escapeHtml(row.nombre || "") + '</span><span class="text-secondary text-right">' + detail + "</span></li>";
        }).join("");
        dialog.querySelector("[data-highlight-agent-body]").outerHTML =
          '<div class="space-y-3 text-sm text-on-surface"><p class="p-3 rounded-2xl bg-primary/10 text-primary font-semibold">' +
            (total ? "Se pidieron " + total + " destacados. Quedan en Por activar." : "No había cupos libres por llenar.") +
            (cancelled ? " Se cancelaron solas " + cancelled + " solicitudes que ya no se pueden activar." : "") +
            (expired ? " Se quitó la marca de " + expired + " destacados que ya habían terminado en el portal." : "") + "</p>" +
            (rows ? '<ul class="text-xs">' + rows + "</ul>" : "") + "</div>";
        send.remove();
        var cancel = dialog.querySelector("[data-highlight-cancel]"); cancel.textContent = "Cerrar"; cancel.focus();
      }).catch(function (err) {
        if (loader) loader.hide();
        error.textContent = (err && err.message) || "No se pudo correr el agente.";
        error.hidden = false;
        send.disabled = false;
      });
    });
  }

  function openHighlightQuotas(button) {
    var id = button.getAttribute("data-highlight-admin-quotas") || "", name = button.getAttribute("data-name") || "";
    var quotas = {};
    try { quotas = JSON.parse(button.getAttribute("data-quotas") || "{}") || {}; } catch (e) { quotas = {}; }
    var rows = Object.keys(quotas).map(function (key) {
      var q = quotas[key] || {};
      return '<label class="flex items-center justify-between gap-3 px-3.5 py-2.5 rounded-2xl border border-surface-container bg-white">' +
        '<span class="min-w-0"><span class="block text-xs font-bold text-on-surface">' + escapeHtml(q.label || key) + '</span><span class="block text-[11px] text-secondary">En uso: ' + (Number(q.in_use) || 0) + "</span></span>" +
        '<input type="number" min="0" max="10000" step="1" required name="cupos[' + escapeHtml(key) + ']" value="' + (Number(q.assigned) || 0) + '" data-in-use="' + (Number(q.in_use) || 0) + '" class="w-20 shrink-0 text-right rounded-xl bg-surface-container-low border border-outline-variant/40 px-3 py-2 text-sm text-on-surface focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary outline-none"></label>';
    }).join("");
    var dialog = highlightDialog("cupos", highlightAdminForm("group", "Cupos de " + name,
      "Cuántos inmuebles puede tener destacados al mismo tiempo en cada portal.",
      '<div class="grid gap-2 sm:grid-cols-2">' + rows + '</div><p class="text-[11px] text-secondary" data-quota-warning></p>',
      "Guardar cupos", "save", true));
    var warning = dialog.querySelector("[data-quota-warning]");
    dialog.addEventListener("input", function () {
      var below = Array.prototype.filter.call(dialog.querySelectorAll("input[data-in-use]"), function (input) { return Number(input.value) < Number(input.getAttribute("data-in-use")); });
      warning.textContent = below.length ? "Atención: en " + below.length + (below.length === 1 ? " portal queda" : " portales quedan") + " con menos cupos que los que ya están en uso. No se quita ningún destacado, pero no podrá pedir más hasta liberar." : "";
    });
    highlightBind(dialog, button, function (body) { body.set("id_empleado", id); return request("commercial_highlight_quotas_save", body); });
  }

  function openHighlightPremium(button) {
    var code = button.getAttribute("data-highlight-admin-premium") || "", on = button.getAttribute("data-enable") === "Si";
    var dialog = highlightDialog("premium", highlightAdminForm("workspace_premium", (on ? "Marcar Premium" : "Retirar Premium") + " · #" + code,
      on ? "El inmueble sale como Premium también en la web." : "El inmueble vuelve a Estándar también en la web.",
      '<p class="text-sm text-on-surface leading-relaxed">' + (on ? "Solo pueden ser Premium los inmuebles públicos de estratos 4, 5 y 6. Queda en el historial del inmueble." : "Se conservan sus reportes y queda en el historial del inmueble.") + "</p>",
      on ? "Marcar Premium" : "Retirar Premium", on ? "workspace_premium" : "remove_moderator"));
    highlightBind(dialog, button, function () { return request("commercial_highlight_premium", { codigo: code, activo: on ? "Si" : "No" }); });
  }

  function openHighlightReports(button) {
    var code = button.getAttribute("data-highlight-admin-reports") || "";
    if (!code || button.disabled) return;
    button.disabled = true;
    request("commercial_highlight_premium_reports", { codigo: code }).then(function (data) {
      var rows = (data.rows || []).map(function (row) {
        return '<li class="p-3 rounded-2xl border border-surface-container bg-white space-y-1"><div class="flex flex-wrap items-center justify-between gap-2 text-[11px]"><span class="px-2 py-0.5 rounded-full bg-surface-container font-semibold text-on-surface">' + escapeHtml(row.tipo) + '</span><span class="text-secondary">' + escapeHtml(String(row.fecha || "").split("-").reverse().join("/")) + " · " + escapeHtml(row.funcionario) + '</span></div><p class="text-xs text-on-surface whitespace-pre-line">' + escapeHtml(row.observacion) + "</p></li>";
      }).join("");
      var canAdd = data.can_add && data.es_premium;
      var types = (data.tipos || []).map(function (t) { return '<option value="' + escapeHtml(t) + '">' + escapeHtml(t) + "</option>"; }).join("");
      var today = new Date(); today = today.getFullYear() + "-" + String(today.getMonth() + 1).padStart(2, "0") + "-" + String(today.getDate()).padStart(2, "0");
      var form = canAdd ? '<fieldset class="space-y-3 p-4 rounded-2xl bg-surface-container-low"><legend class="text-xs font-bold text-on-surface px-1">Registrar actividad</legend>' +
          '<div class="grid gap-3 sm:grid-cols-2"><label class="block text-xs font-bold text-on-surface">Tipo *<select name="tipo" required class="mt-1.5 ' + highlightField + '"><option value="">Selecciona</option>' + types + "</select></label>" +
          '<label class="block text-xs font-bold text-on-surface">Fecha *<input type="date" name="fecha" required max="' + today + '" value="' + today + '" class="mt-1.5 ' + highlightField + '"></label></div>' +
          '<label class="block text-xs font-bold text-on-surface">Observación *<textarea name="observacion" required minlength="10" maxlength="3000" rows="3" class="mt-1.5 ' + highlightField + '" placeholder="Qué se hizo y con qué resultado"></textarea></label></fieldset>'
        : (data.es_premium ? "" : '<p class="text-xs text-secondary">Solo se registran reportes de los inmuebles Premium.</p>');
      var dialog = highlightDialog("reportes", highlightAdminForm("fact_check", "Reportes del inmueble #" + (data.codigo || code),
        (data.rows || []).length + " actividades registradas · " + (Number(data.visitas) || 0) + " visitas.",
        form + (rows ? '<ul class="space-y-2">' + rows + "</ul>" : '<p class="text-xs text-secondary">Aún no tiene reportes.</p>'),
        canAdd ? "Registrar reporte" : "", "add", true));
      if (canAdd) {
        highlightBind(dialog, button, function (body) { body.set("codigo", code); return request("commercial_highlight_premium_report_add", body); });
      } else {
        var close = function () { dialog.remove(); if (document.contains(button)) button.focus(); };
        dialog.addEventListener("click", function (event) { if (event.target === dialog || event.target.closest("[data-highlight-cancel]")) close(); });
        dialog.addEventListener("keydown", function (event) { if (event.key === "Escape") { event.preventDefault(); close(); } });
        dialog.querySelector("form").addEventListener("submit", function (event) { event.preventDefault(); });
        var cancel = dialog.querySelector("[data-highlight-cancel]"); cancel.textContent = "Cerrar"; cancel.focus();
      }
    }).catch(function (err) { notify("error", (err && err.message) || "No se pudieron cargar los reportes."); })
      .then(function () { button.disabled = false; });
  }

  function escapeHtml(value) {
    return String(value || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#039;");
  }

  function assistantList(items, bulletColor) {
    if (!Array.isArray(items) || !items.length) {
      return '<p class="text-xs text-secondary/70 italic py-1">Sin hallazgos registrados.</p>';
    }
    var bullet = bulletColor || "bg-[#1E3C76]";
    return (
      '<ul class="space-y-1.5">' +
      items
        .map(function (item) {
          return (
            '<li class="flex items-start gap-2 text-xs text-on-surface leading-relaxed">' +
            '<span class="w-1.5 h-1.5 rounded-full mt-1.5 shrink-0 ' +
            bullet +
            '"></span>' +
            '<span>' +
            escapeHtml(item) +
            "</span>" +
            "</li>"
          );
        })
        .join("") +
      "</ul>"
    );
  }

  function assistantText(value) {
    if (value === null || typeof value === "undefined") return "";
    if (Array.isArray(value)) {
      return value.map(assistantText).filter(Boolean).join(" · ");
    }
    if (typeof value === "object") {
      return Object.keys(value).map(function (key) {
        var text = assistantText(value[key]);
        return text ? key + ": " + text : "";
      }).filter(Boolean).join(" · ");
    }
    var text = String(value || "").trim();
    return text.toLowerCase() === "array" ? "" : text;
  }

  function assistantCard(title, content, icon, colorTheme) {
    if (!content) return "";
    var themes = {
      client: { bg: "bg-surface-container-low/70", border: "border-surface-container", iconColor: "text-[#1E3C76]", titleColor: "text-[#061D49]" },
      status: { bg: "bg-blue-50/50", border: "border-blue-100", iconColor: "text-[#1E3C76]", titleColor: "text-[#061D49]" },
      risks: { bg: "bg-rose-50/50", border: "border-rose-100", iconColor: "text-rose-600", titleColor: "text-rose-900" },
      opps: { bg: "bg-emerald-50/50", border: "border-emerald-100", iconColor: "text-emerald-600", titleColor: "text-emerald-900" },
      recs: { bg: "bg-sky-50/50", border: "border-sky-100", iconColor: "text-[#1E3C76]", titleColor: "text-[#061D49]" },
      steps: { bg: "bg-amber-50/50", border: "border-amber-100", iconColor: "text-amber-600", titleColor: "text-amber-900" },
      missing: { bg: "bg-surface-container-low", border: "border-surface-container", iconColor: "text-secondary", titleColor: "text-on-surface" },
    };
    var t = themes[colorTheme] || themes.client;
    return (
      '<div class="p-4 rounded-2xl ' + t.bg + ' border ' + t.border + ' shadow-sm flex flex-col gap-2.5">' +
        '<div class="flex items-center gap-2">' +
          (icon ? '<span class="material-symbols-outlined text-[18px] ' + t.iconColor + '">' + icon + '</span>' : '') +
          '<h4 class="text-xs font-bold uppercase tracking-wider ' + t.titleColor + '">' + escapeHtml(title) + '</h4>' +
        '</div>' +
        '<div class="text-xs text-on-surface leading-relaxed">' + content + '</div>' +
      '</div>'
    );
  }

  function assistantLoadingMarkup() {
    return (
      '<div class="p-8 sm:p-14 flex flex-col items-center justify-center text-center">' +
        '<div class="relative w-24 h-24 mb-6 flex items-center justify-center">' +
          '<div class="absolute inset-0 rounded-3xl bg-gradient-to-tr from-[#F8CF4A]/30 to-[#1E3C76]/20 animate-pulse"></div>' +
          '<div class="w-20 h-20 rounded-2xl bg-gradient-to-br from-[#061D49] to-[#1E3C76] flex items-center justify-center shadow-xl text-white">' +
            '<span class="material-symbols-outlined text-[36px] text-[#F8CF4A] sicv-ai-icon-rotate">auto_awesome</span>' +
          '</div>' +
          '<span class="absolute -bottom-2 -right-2 w-8 h-8 rounded-full bg-[#F8CF4A] text-[#061D49] flex items-center justify-center font-bold text-xs shadow-md border-2 border-white">IA</span>' +
        '</div>' +
        '<span class="text-[11px] font-bold uppercase tracking-widest text-amber-700 bg-amber-50 px-3 py-1 rounded-full border border-amber-200 mb-3">Asistente Inteligente SuCasa</span>' +
        '<h2 class="text-xl sm:text-2xl font-bold text-[#061D49] tracking-tight">Analizando tarea comercial…</h2>' +
        '<p class="text-xs sm:text-sm text-secondary max-w-md mt-2 leading-relaxed">Estoy evaluando el historial reciente, estado del cliente, características del inmueble, riesgos, oportunidades y generando recomendaciones. Puede tardar hasta un minuto: no cierres esta ventana.</p>' +
        '<div class="sicv-search-modal__progress mt-6"><span></span><span></span><span></span></div>' +
        // Aviso de espera: aparece a los 15 s (analyzeCase) para que nadie cierre la ventana creyendo que se colgó.
        '<div class="hidden mt-6 max-w-md w-full flex items-start gap-2.5 text-left px-4 py-3 rounded-2xl bg-amber-50 border border-amber-200" data-assistant-wait role="status" aria-live="polite">' +
          '<span class="material-symbols-outlined text-[20px] text-amber-700 animate-spin flex-shrink-0" aria-hidden="true">progress_activity</span>' +
          '<div class="min-w-0">' +
            '<p class="text-xs font-bold text-amber-900" data-assistant-wait-title>Aún se está generando el análisis…</p>' +
            '<p class="text-[11px] text-amber-800 mt-0.5 leading-relaxed" data-assistant-wait-text>La IA sigue trabajando. Espera a que termine para ver el resultado; aparecerá aquí solo.</p>' +
            '<p class="text-[11px] font-semibold text-amber-700 mt-1" data-assistant-wait-time></p>' +
          '</div>' +
        '</div>' +
      '</div>'
    );
  }

  // Muestra cuánto lleva la espera del asistente: desde los 15 s el aviso de "aún se está generando" y desde los 45 s
  // que ya casi termina. Devuelve la función que lo detiene.
  function startAssistantWait() {
    var started = Date.now();
    var interval = window.setInterval(function () {
      var box = document.querySelector("[data-assistant-wait]");
      if (!box) return;
      var seconds = Math.floor((Date.now() - started) / 1000);
      if (seconds < 15) return;
      box.classList.remove("hidden");
      var time = box.querySelector("[data-assistant-wait-time]");
      if (time) time.textContent = "Tiempo de espera: " + seconds + " s";
      if (seconds >= 45) {
        var title = box.querySelector("[data-assistant-wait-title]");
        var text = box.querySelector("[data-assistant-wait-text]");
        if (title) title.textContent = "Ya casi termina…";
        if (text) text.textContent = "Esta tarea tiene bastante información y la IA se está tomando más tiempo. No cierres esta ventana: el análisis aparecerá aquí cuando esté listo.";
      }
    }, 1000);
    return function () { window.clearInterval(interval); };
  }

  // Mensaje claro cuando el análisis falla fuera de la IA: tiempo agotado del servidor (502/504/524, página HTML en vez
  // de JSON), sin conexión o cortado por el navegador. Los errores que explica el servidor se muestran tal cual.
  function assistantErrorMessage(error) {
    var status = error && error.status ? Number(error.status) : 0;
    if (error && error.name === "AbortError") return "La IA tardó demasiado en responder. Intenta de nuevo en un momento; si la tarea tiene un historial muy largo, puede tardar más.";
    if ([502, 503, 504, 520, 522, 524].indexOf(status) >= 0 || /gateway|time-?out|timed out|tiempo de espera/i.test(String(error && error.message || ""))) {
      return "El servidor cortó la espera antes de que la IA terminara. Intenta de nuevo en un momento.";
    }
    if (error instanceof TypeError || !error || !error.message) return "No fue posible conectar con el panel. Revisa tu conexión e intenta de nuevo.";
    return error.message;
  }

  function assistantErrorMarkup(message) {
    return (
      '<div class="p-8 sm:p-12 flex flex-col items-center justify-center text-center">' +
        '<div class="w-14 h-14 rounded-2xl bg-rose-50 text-rose-600 flex items-center justify-center mb-4 border border-rose-200">' +
          '<span class="material-symbols-outlined text-[32px]">error</span>' +
        '</div>' +
        '<h3 class="text-base font-bold text-on-surface">No se pudo generar el análisis</h3>' +
        '<p class="text-xs text-secondary mt-2 max-w-sm leading-relaxed">' + escapeHtml(message || "Inténtalo nuevamente en unos momentos.") + '</p>' +
        '<button type="button" class="mt-6 px-4 py-2 bg-surface-container hover:bg-surface-container-high text-on-surface rounded-xl text-xs font-semibold transition-colors cursor-pointer" data-commercial-close-assistant>' +
          'Cerrar' +
        '</button>' +
      '</div>'
    );
  }

  function assistantAnalysisMarkup(analysis) {
    analysis = analysis || {};
    var summary = escapeHtml(analysis.resumen || "Sin resumen ejecutivo generado.");
    var clientText = assistantText(analysis.cliente);
    var statusText = assistantText(analysis.estado_actual);
    var clientHtml = clientText ? '<p class="text-xs text-on-surface">' + escapeHtml(clientText) + '</p>' : '';
    var statusHtml = statusText ? '<p class="text-xs text-on-surface font-medium">' + escapeHtml(statusText) + '</p>' : '';
    var modelName = escapeHtml(analysis.model || "MiniMax / IA");
    var author = escapeHtml(analysis.created_by ? ("Guardado por " + analysis.created_by) : "Generado por IA");
    var dateLabel = escapeHtml(analysis.created_label || analysis.generated_at || "");

    var suggestedMessage = analysis.mensaje_sugerido ? String(analysis.mensaje_sugerido).trim() : "";
    var suggestedBlock = "";
    if (suggestedMessage) {
      suggestedBlock =
        '<div class="col-span-1 md:col-span-2 bg-[#061D49]/5 border border-[#1E3C76]/20 rounded-2xl p-5 relative overflow-hidden commercial-assistant-suggested" data-purpose="suggested-message-card">' +
          '<div class="flex flex-wrap items-center justify-between gap-3 mb-3">' +
            '<div class="flex items-center gap-2">' +
              '<span class="material-symbols-outlined text-[20px] text-[#1E3C76]">mark_chat_unread</span>' +
              '<h4 class="text-xs font-bold uppercase tracking-wider text-[#061D49]">Mensaje Sugerido para el Cliente</h4>' +
            '</div>' +
            '<div class="flex items-center gap-2">' +
              '<button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-white hover:bg-surface-container text-on-surface border border-surface-container text-xs font-semibold shadow-sm transition-colors cursor-pointer" data-commercial-copy-assistant-message>' +
                '<span class="material-symbols-outlined text-[15px] text-secondary">content_copy</span>' +
                '<span>Copiar</span>' +
              '</button>' +
              '<button type="button" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-[#061D49] hover:bg-[#1E3C76] text-white text-xs font-semibold shadow-sm transition-all cursor-pointer" data-commercial-use-assistant-message>' +
                '<span class="material-symbols-outlined text-[15px] text-[#F8CF4A]">reply</span>' +
                '<span>Usar en respuesta</span>' +
              '</button>' +
            '</div>' +
          '</div>' +
          '<blockquote class="text-xs sm:text-sm text-on-surface bg-white/80 p-4 rounded-xl border border-surface-container/80 leading-relaxed font-normal italic">' +
            escapeHtml(suggestedMessage) +
          '</blockquote>' +
        '</div>';
    }

    return (
      '<!-- Modal Header -->' +
      '<div class="px-6 py-4 bg-gradient-to-r from-[#061D49] to-[#1E3C76] text-white flex items-center justify-between shrink-0">' +
        '<div class="flex items-center gap-3">' +
          '<div class="w-10 h-10 rounded-xl bg-white/10 flex items-center justify-center text-[#F8CF4A] border border-white/15">' +
            '<span class="material-symbols-outlined text-[22px]">auto_awesome</span>' +
          '</div>' +
          '<div>' +
            '<div class="flex items-center gap-2">' +
              '<h3 class="text-base font-bold text-white tracking-tight" id="commercial-analysis-title">Diagnóstico Estratégico Comercial</h3>' +
              '<span class="text-[10px] font-bold uppercase tracking-wider bg-[#F8CF4A] text-[#061D49] px-2 py-0.5 rounded-full font-mono">' + modelName + '</span>' +
            '</div>' +
            '<p class="text-xs text-white/70 mt-0.5">' + author + (dateLabel ? ' · ' + dateLabel : '') + '</p>' +
          '</div>' +
        '</div>' +
        '<button type="button" class="w-9 h-9 rounded-full bg-white/10 hover:bg-white/20 text-white flex items-center justify-center transition-colors cursor-pointer" data-commercial-close-assistant aria-label="Cerrar análisis">' +
          '<span class="material-symbols-outlined text-[20px]">close</span>' +
        '</button>' +
      '</div>' +

      '<!-- Modal Body -->' +
      '<div class="p-6 overflow-y-auto space-y-5 flex-1">' +
        '<!-- Executive Summary Banner -->' +
        '<div class="rounded-2xl p-5 bg-gradient-to-br from-amber-500/10 via-amber-100/30 to-[#1E3C76]/5 border border-amber-200/80 shadow-sm">' +
          '<div class="flex items-center gap-2 mb-2">' +
            '<span class="material-symbols-outlined text-[20px] text-amber-600">psychology</span>' +
            '<h4 class="text-xs font-bold uppercase tracking-wider text-amber-900">Resumen Ejecutivo del Caso</h4>' +
          '</div>' +
          '<p class="text-xs sm:text-sm text-on-surface leading-relaxed">' + summary + '</p>' +
        '</div>' +

        '<!-- 2-Col Findings Grid -->' +
        '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">' +
          (clientHtml ? assistantCard("Cliente", clientHtml, "person", "client") : "") +
          (statusHtml ? assistantCard("Estado Comercial", statusHtml, "info", "status") : "") +
          assistantCard("Riesgos Detectados", assistantList(analysis.riesgos, "bg-rose-500"), "warning", "risks") +
          assistantCard("Oportunidades Comerciales", assistantList(analysis.oportunidades, "bg-emerald-500"), "trending_up", "opps") +
          assistantCard("Recomendaciones de Acción", assistantList(analysis.recomendaciones, "bg-[#1E3C76]"), "lightbulb", "recs") +
          assistantCard("Próximos Pasos Sugeridos", assistantList(analysis.proximos_pasos, "bg-amber-500"), "check_circle", "steps") +
          (Array.isArray(analysis.datos_faltantes) && analysis.datos_faltantes.length ? assistantCard("Datos Faltantes", assistantList(analysis.datos_faltantes, "bg-secondary/60"), "help", "missing") : "") +
          suggestedBlock +
        '</div>' +
      '</div>' +

      '<!-- Modal Footer -->' +
      '<div class="px-6 py-3.5 bg-surface-container-low border-t border-surface-container flex items-center justify-between shrink-0">' +
        '<span class="text-xs text-secondary/70">Análisis asistido con IA para toma de decisiones ágil</span>' +
        '<button type="button" class="px-4 py-2 bg-surface-container-high hover:bg-surface-container-highest text-on-surface rounded-xl text-xs font-semibold transition-colors cursor-pointer" data-commercial-close-assistant>' +
          'Cerrar Ventana' +
        '</button>' +
      '</div>'
    );
  }

  function analysisListMarkup(ticketPk, analyses) {
    analyses = Array.isArray(analyses) ? analyses : [];
    if (!analyses.length) {
      return '<div class="py-4 text-center text-secondary/70 text-xs"><p>Aún no hay análisis guardados con IA.</p></div>';
    }
    return analyses
      .map(function (analysis) {
        analysis = analysis || {};
        var id = escapeHtml(analysis.id || "");
        var label = escapeHtml(analysis.created_label || analysis.generated_at || "Sin fecha");
        var summary = String(analysis.resumen || "Análisis guardado");
        var shortSummary = escapeHtml(summary.length > 70 ? summary.slice(0, 69) + "…" : summary);
        var author = escapeHtml(analysis.created_by || "Sistema");
        var json = escapeHtml(JSON.stringify(analysis));
        return (
          '<div class="flex items-center justify-between p-3 bg-surface-container-low/80 hover:bg-[#EBF1FB]/60 rounded-xl border border-surface-container transition-colors text-xs">' +
          '<button type="button" class="flex-1 text-left cursor-pointer" data-commercial-open-analysis data-analysis-json="' +
          json +
          '">' +
          '<strong class="block font-semibold text-[#061D49]">' +
          label +
          "</strong>" +
          '<span class="block text-secondary text-[11px] line-clamp-1 mt-0.5">' +
          shortSummary +
          "</span>" +
          '<small class="text-[10px] text-secondary/70 mt-0.5 block">' +
          author +
          "</small>" +
          "</button>" +
          '<button type="button" class="p-1.5 text-secondary/70 hover:text-rose-600 rounded-lg transition-colors cursor-pointer" data-commercial-delete-analysis data-ticket-pk="' +
          escapeHtml(ticketPk || currentCasePk || "") +
          '" data-analysis-id="' +
          id +
          '" title="Eliminar análisis"><span class="material-symbols-outlined text-[16px]">delete</span></button>' +
          "</div>"
        );
      })
      .join("");
  }

  function updateAnalysisList(analyses) {
    if (!caseContent) return;
    var wrap = caseContent.querySelector("[data-commercial-saved-analyses]");
    var list = wrap && wrap.querySelector("[data-commercial-analysis-list]");
    var count = wrap && wrap.querySelector("[data-commercial-analysis-count]");
    if (!wrap || !list) return;
    var ticketPk = wrap.getAttribute("data-ticket-pk") || currentCasePk || "";
    analyses = Array.isArray(analyses) ? analyses : [];
    list.innerHTML = analysisListMarkup(ticketPk, analyses);
    if (count) count.textContent = analyses.length + "/3";
  }

  function analysisModal() {
    return caseContent ? caseContent.querySelector("[data-commercial-analysis-modal]") : null;
  }

  function setAnalysisModal(open, html) {
    var modal = analysisModal();
    if (!modal) return;
    var content = modal.querySelector("[data-commercial-analysis-modal-content]");
    if (typeof html === "string" && content) content.innerHTML = html;
    modal.hidden = !open;
    modal.classList.toggle("open", open);
    if (open) {
      var close = modal.querySelector("[data-commercial-close-assistant]");
      if (close) close.focus({ preventScroll: true });
    }
  }

  function parseAnalysisButton(button) {
    try {
      return JSON.parse(button.getAttribute("data-analysis-json") || "{}");
    } catch (_error) {
      return {};
    }
  }

  function confirmAnalysisDelete() {
    if (window.Swal && typeof window.Swal.fire === "function") {
      return window.Swal.fire({
        icon: "warning",
        title: "¿Eliminar análisis?",
        text: "Se quitará de esta tarea y podrás generar otro si no supera el límite diario.",
        showCancelButton: true,
        confirmButtonText: "Eliminar",
        cancelButtonText: "Cancelar",
        confirmButtonColor: "#b4232c",
      }).then(function (result) { return !!result.isConfirmed; });
    }
    return Promise.resolve(window.confirm("¿Eliminar este análisis?"));
  }

  function documentRowMarkup(accept) {
    return (
      '<div class="commercial-ticket-document-row scm-ticket-document-row">' +
      '<label><span>Título del documento</span><input type="text" name="documento_nombre[]" placeholder="Ej: soporte, cédula, autorización…"></label>' +
      '<label><span>Documento</span><input type="file" name="documento[]" accept="' + escapeHtml(accept || "image/jpeg,image/png,application/pdf,application/msword,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/zip,application/x-rar-compressed,text/html,text/plain,text/csv") + '"></label>' +
      '<button type="button" class="commercial-secondary-btn commercial-remove-ticket-document" data-remove-ticket-document>Quitar</button>' +
      "</div>"
    );
  }

  function renderPastedFiles(zone, input) {
    var list = zone.querySelector("[data-scm-paste-list]");
    if (!list) return;
    list.innerHTML = "";
    Array.prototype.forEach.call(input.files || [], function (file) {
      var item = document.createElement("li");
      item.textContent = file.name;
      list.appendChild(item);
    });
  }

  function handlePasteEvidence(event) {
    if (event.defaultPrevented) return;
    var zone = event.target && event.target.closest ? event.target.closest("[data-scm-paste-evidence]") : null;
    if (!zone || !caseModal || !caseModal.contains(zone)) return;
    var clipboard = event.clipboardData || window.clipboardData;
    var items = clipboard && clipboard.items ? clipboard.items : [];
    var files = [];
    for (var i = 0; i < items.length; i++) {
      if (items[i] && /^image\//i.test(items[i].type || "")) {
        var pasted = items[i].getAsFile();
        if (pasted) {
          var ext = (pasted.type || "image/png").split("/").pop() || "png";
          files.push(new File([pasted], "captura-pegada-" + Date.now() + "-" + i + "." + ext, { type: pasted.type || "image/png" }));
        }
      }
    }
    if (!files.length) {
      zone.classList.add("is-error");
      var empty = zone.querySelector("[data-scm-paste-list]");
      if (empty) empty.innerHTML = "<li>No se encontró una imagen en el portapapeles.</li>";
      return;
    }
    var form = zone.closest("form");
    var inputName = zone.getAttribute("data-file-input-name") || "evidencia[]";
    var input = form ? form.querySelector('input[type="file"][name="' + inputName + '"]') : null;
    if (!input || typeof DataTransfer === "undefined") {
      zone.classList.add("is-error");
      var unsupported = zone.querySelector("[data-scm-paste-list]");
      if (unsupported) unsupported.innerHTML = "<li>Tu navegador no permitió adjuntar la captura pegada.</li>";
      return;
    }
    var transfer = new DataTransfer();
    Array.prototype.forEach.call(input.files || [], function (file) { transfer.items.add(file); });
    files.forEach(function (file) { transfer.items.add(file); });
    input.files = transfer.files;
    zone.classList.remove("is-error");
    zone.classList.add("has-files");
    renderPastedFiles(zone, input);
    event.preventDefault();
  }

  // Lo que guarda y avisa (acciones de la tarea con sus adjuntos, cambios del inmueble) muestra el loader de la marca.
  var SAVING = "Guardamos la acción y enviamos los avisos. No cierres esta ventana.";
  var LOADERS = {
    commercial_ticket_reply: { title: "Enviando la respuesta", detail: "Guardamos la respuesta con sus adjuntos y se la enviamos al cliente. No cierres esta ventana.", icon: "image" },
    commercial_ticket_note: { title: "Guardando la nota", detail: SAVING, icon: "pdf" },
    commercial_ticket_follow_up: { title: "Guardando el seguimiento", detail: SAVING, icon: "pdf" },
    commercial_ticket_contact: { title: "Registrando la gestión", detail: "Guardamos la gestión en la tarea.", icon: "pdf" },
    commercial_ticket_postpone: { title: "Postergando la tarea", detail: SAVING, icon: "pdf" },
    commercial_ticket_resume_date: { title: "Guardando la fecha para retomar", detail: SAVING, icon: "pdf" },
    commercial_ticket_activate: { title: "Retomando la tarea", detail: SAVING, icon: "pdf" },
    commercial_ticket_close: { title: "Cerrando la tarea", detail: SAVING, icon: "pdf" },
    commercial_ticket_mark_sold: { title: "Registrando la venta", detail: "Guardamos la venta, pasamos el inmueble a Vendido y cerramos la tarea. No cierres esta ventana.", icon: "pdf" },
    commercial_ticket_status: { title: "Cambiando el estado", detail: SAVING, icon: "pdf" },
    commercial_ticket_reassign: { title: "Trasladando la tarea", detail: SAVING, icon: "pdf" },
    commercial_ticket_edit: { title: "Guardando la tarea", detail: SAVING, icon: "pdf" },
    commercial_property_transfer: { title: "Trasladando el inmueble", detail: "Asignamos el inmueble al nuevo consultor/a y enviamos los avisos.", icon: "image" },
    commercial_property_change_status: { title: "Cambiando el estado del inmueble", detail: "Guardamos el nuevo estado del inmueble. No cierres esta ventana.", icon: "image" },
    commercial_property_unpublish: { title: "Despublicando el inmueble", detail: "Retiramos el inmueble de la página web. No cierres esta ventana.", icon: "image" },
    commercial_highlight_request: { title: "Solicitando el destacado", detail: "Guardamos la solicitud del destacado. No cierres esta ventana.", icon: "image" },
    commercial_highlight_now: { title: "Destacando el inmueble", detail: "Lo dejamos activo con tu cupo y avisamos. No cierres esta ventana.", icon: "image" },
  };

  function request(action, input, signal) {
    if (LOADERS[action] && window.SCMLoader) return window.SCMLoader.run(LOADERS[action], function () { return sendRequest(action, input, signal); });
    return sendRequest(action, input, signal);
  }

  function sendRequest(action, input, signal) {
    var body = input instanceof FormData ? input : new FormData();
    if (!(input instanceof FormData)) {
      Object.keys(input || {}).forEach(function (key) { body.append(key, input[key]); });
    }
    body.set("action", action);
    body.set("nonce", nonce);
    return fetch(apiUrl, {
      method: "POST",
      credentials: "same-origin",
      body: body,
      signal: signal,
      headers: { "X-Requested-With": "XMLHttpRequest" },
    }).then(function (response) {
      return response.text().then(function (text) {
        var json = null;
        try {
          json = text ? JSON.parse(text) : null;
        } catch (_error) {
          var clean = String(text || "").replace(/<[^>]*>/g, " ").replace(/\s+/g, " ").trim();
          var htmlError = new Error(clean ? clean.slice(0, 220) : "El servidor devolvió una respuesta vacía.");
          htmlError.status = response.status;
          throw htmlError;
        }
        if (!response.ok || !json || !json.success) {
          var error = new Error((json && json.data && json.data.message) || "La operación no pudo completarse.");
          error.status = response.status; error.data = json && json.data;
          throw error;
        }
        return json.data || {};
      });
    });
  }

  function activeTab() {
    var params = new URLSearchParams(window.location.search);
    var urlTab = params.get("tab");
    if (urlTab) return urlTab;
    var active = root.querySelector("[data-commercial-tab].active");
    if (active) return active.getAttribute("data-commercial-tab") || "inicio";
    if (root.querySelector("[data-commercial-advisory-modal]")) return "inicio";
    return "inicio";
  }

  // Las herramientas y las secciones de Promoción son pestañas propias (?tab=simulador_ingreso_neto, ?tab=analitica_web)
  // dentro de su grupo del menú (CommercialAccessPolicy::SUBVIEWS de herramientas y promocion).
  function topTabFor(tab) {
    // El Plan estratégico es de Herramientas (permiso y endpoints), pero su botón va en el encabezado.
    if (tab === "plan_estrategico") return "plan_estrategico";
    if (["simulador_ingreso_neto", "ganancia_ocasional", "calculadora_mercado", "calculadora_aseo", "calculadora_rentabilidad", "mapa_barrios", "inteligencia_inmobiliaria", "generador_utm"].indexOf(tab) >= 0) return "herramientas";
    // Destacados en portales es de Promoción (permiso), pero se abre desde Inmuebles › Destacados si el cargo tiene ese menú.
    if (tab === "destacados_portales") return root.querySelector('[data-commercial-dropdown-trigger="inmuebles"]') ? "inmuebles" : "promocion";
    if (["atribucion", "segmentos", "analitica_web", "actividad_portales", "destacados_portales", "dashboard_portales", "material_pop", "redes_sociales", "banco_piezas", "fichas_funcionarios", "videos_inmuebles", "banner_revista"].indexOf(tab) >= 0) return "promocion";
    if (["enviar_notificaciones", "campanas", "plantillas_correo", "bajas"].indexOf(tab) >= 0) return "notificaciones";
    if (["mis_reportes", "reportes_consolidado", "cuentas_cobro", "mis_reportes_avisos", "reportes_avisos", "comisiones_arriendo", "presupuesto_resultado", "videos_youtube", "motivos_cierre"].indexOf(tab) >= 0) return "reportes_comerciales";
    // Tareas, llamadas, precaptación, avisos y actualizaciones van dentro del menú Actividades comerciales.
    return ["abiertos", "postergados", "cerrados", "mis_tickets", "todas", "llamadas", "precaptacion", "cotizaciones", "estudios", "mandatos", "cierres", "club_pph", "anadir_aviso", "actualizaciones", "avisos", "seguimiento", "captaciones_revisar", "por_calificar", "calidad"].indexOf(tab) >= 0 ? "comerciales" : tab;
  }

  function setActiveTab(tab) {
    var topTab = topTabFor(tab);
    root.querySelectorAll("[data-commercial-tab]").forEach(function (link) {
      var isActive = link.getAttribute("data-commercial-tab") === topTab;
      link.classList.toggle("active", isActive);
      if (isActive) link.setAttribute("aria-current", "page");
      else link.removeAttribute("aria-current");
    });
  }

  function setVisiblePanel(tab) {
    if (ticketsPanel) ticketsPanel.classList.add("active");
    if (calendarPanel) calendarPanel.classList.toggle("active", tab === "calendario");
    setActiveTab(tab);
    if (tab === "calendario") {
      root.dispatchEvent(new CustomEvent("scm:refresh-active-tab"));
      if (typeof window.initCalendarPanel === "function") {
        window.initCalendarPanel(ticketsPanel || root);
      }
    } else if (tab === "actualizaciones" || tab === "avisos") {
      window.setTimeout(initHomeControls, 0);
    }
  }

  function refreshAdvisoryModalRef() {
    advisoryModal = root.querySelector("[data-commercial-advisory-modal].open") || root.querySelector("[data-commercial-advisory-modal]");
    return advisoryModal;
  }

  function advisoryModalForTrigger(trigger) {
    var key = trigger && trigger.getAttribute ? (trigger.getAttribute("data-commercial-open-advisory") || "") : "";
    if (key) {
      var modals = root.querySelectorAll("[data-commercial-advisory-modal]");
      for (var index = 0; index < modals.length; index += 1) {
        if (modals[index].getAttribute("data-commercial-advisory-modal") === key) return modals[index];
      }
    }
    return refreshAdvisoryModalRef();
  }

  function showAdvisoryModal(open, trigger, continueQueue) {
    var modal = open
      ? (trigger && trigger.matches && trigger.matches("[data-commercial-advisory-modal]") ? trigger : advisoryModalForTrigger(trigger))
      : (trigger && trigger.matches && trigger.matches("[data-commercial-advisory-modal]") ? trigger : refreshAdvisoryModalRef());
    if (!modal) return;
    if (open) {
      root.querySelectorAll("[data-commercial-advisory-modal].open").forEach(function (item) {
        if (item !== modal) {
          item.classList.remove("open");
          item.setAttribute("aria-hidden", "true");
        }
      });
    }
    modal.classList.toggle("open", open);
    modal.setAttribute("aria-hidden", open ? "false" : "true");
    document.body.classList.toggle("commercial-modal-open", open || !!document.querySelector(".commercial-modal.open"));
    if (open) {
      advisoryQueueActive = !!(trigger && trigger.matches && trigger.matches("[data-commercial-advisory-modal]") && trigger.getAttribute("data-auto-open") === "1");
      lastFocused = trigger && trigger.matches && trigger.matches("[data-commercial-advisory-modal]") ? document.activeElement : (trigger || document.activeElement);
      var close = modal.querySelector("[data-commercial-close-advisory]");
      if (close) close.focus({ preventScroll: true });
    } else if (lastFocused && typeof lastFocused.focus === "function" && document.contains(lastFocused)) {
      lastFocused.focus({ preventScroll: true });
    }
    if (!open && continueQueue) {
      window.setTimeout(function () { openNextAdvisoryModal(modal); }, 220);
    } else if (!open) {
      advisoryQueueActive = false;
    }
  }

  function maybeAutoOpenAdvisory() {
    if (activeTab() !== "inicio") return;
    if (root.querySelector(".commercial-modal.open")) return;
    window.setTimeout(function () { openNextAdvisoryModal(null); }, 300);
  }

  function openNextAdvisoryModal(current) {
    if (activeTab() !== "inicio") return;
    var modals = Array.prototype.slice.call(root.querySelectorAll('[data-commercial-advisory-modal][data-auto-open="1"]'));
    if (!modals.length) return;
    var start = current ? modals.indexOf(current) : -1;
    for (var index = start + 1; index < modals.length; index += 1) {
      if (modals[index].getAttribute("data-opened") === "1") continue;
      modals[index].setAttribute("data-opened", "1");
      showAdvisoryModal(true, modals[index]);
      return;
    }
    advisoryQueueActive = false;
  }

  function normalizedUrl(value) {
    return new URL(value || window.location.href, window.location.href);
  }

  function updateHistory(url, replace) {
    var next = url.pathname + url.search;
    if (replace) window.history.replaceState({ commercial: true }, "", next);
    else window.history.pushState({ commercial: true }, "", next);
  }

  // Los módulos que llegan por AJAX (Promoción) piden su script con data-commercial-module-script; se carga una sola vez.
  function loadModuleScripts(container) {
    if (!container) return;
    container.querySelectorAll("[data-commercial-module-script]").forEach(function (node) {
      var src = node.getAttribute("data-commercial-module-script") || "";
      if (!src || document.querySelector('script[data-commercial-module-src="' + src.replace(/"/g, "") + '"]')) return;
      var script = document.createElement("script");
      script.src = src;
      script.defer = true;
      script.setAttribute("data-commercial-module-src", src);
      document.body.appendChild(script);
    });
  }

  function loadTickets(url, options) {
    options = options || {};
    var nextUrl = normalizedUrl(url);
    var tab = nextUrl.searchParams.get("tab") || "inicio";
    if (!ticketsPanel) return Promise.resolve();
    if (listRequest) listRequest.abort();
    listRequest = new AbortController();
    var thisRequest = listRequest;
    // options.loader: {title, detail} muestra el loader de la marca (filtrar inmuebles puede tardar).
    if (options.loader && window.SCMLoader) {
      window.SCMLoader.show(Object.assign({ icon: "search" }, options.loader));
      listLoaderShown = true;
    }
    ticketsPanel.classList.add("is-loading");
    ticketsPanel.setAttribute("aria-busy", "true");
    setVisiblePanel(tab);

    var data = new FormData();
    [
      "tab",
      "subtab",
      "estado",
      "mis_bucket",
      "portafolio",
      "busqueda",
      "id_empleado",
      "ticket_id",
      "solicitante",
      "celular",
      "correo",
      "inmueble",
      "barrio",
      "medio",
      "prioridad",
      "tema",
      "seguimiento",
      "encargado_seguimiento",
      "fecha_seguimiento_desde",
      "fecha_seguimiento_hasta",
      "sin_actualizar",
      "estado_administrativo",
      "codigo",
      "gestion",
      "tipo",
      "ruta",
      "estado_actualizacion",
      "estado_aviso",
      "fecha_desde",
      "fecha_hasta",
      "sla_filter",
      "orden",
      "property_subtab",
      "precaptaciones_estado_contacto", "precaptaciones_agenda", "precaptaciones_pendientes", "precaptaciones_funcionario", "precaptaciones_id", "abrir",
      "tipo_inmueble",
      "tipo_negocio",
      "estado_solicitud", "tipo_solicitud",
      "ciudad",
      "id_funcionario",
      "page",
      "pr_desde", "pr_hasta", "pr_campana", "pr_medio", "pr_actor", "pr_proyecto", "pr_menu", "pr_q", "pr_pag",
      "pr_vista", "pr_estado", "pr_categoria", "pr_canal", "pr_visibilidad", "pr_producto", "pr_origen", "pr_tipo", "tpl_archivadas", "pr_red",
    ].forEach(function (key) {
      data.append(key, nextUrl.searchParams.get(key) || "");
    });
    // El resto de los filtros de la dirección también (Inmuebles: destinación, destacados, estado y características);
    // sin esto se perdían al filtrar sin recargar la página.
    var listed = {};
    data.forEach(function (_value, key) { listed[key] = true; });
    nextUrl.searchParams.forEach(function (value, key) {
      if (!listed[key]) data.append(key, value);
    });
    return request("commercial_tickets_filter", data, listRequest.signal)
      .then(function (response) {
        ticketsPanel.innerHTML = response.html || "";
        globalFilter = root.querySelector("[data-commercial-global-filter-form]");
        if (response.tabs_html) {
          if (tabsNav) tabsNav.outerHTML = response.tabs_html;
          tabsNav = root.querySelector("[data-commercial-tabs]");
        }
        globalFilter = root.querySelector("[data-commercial-global-filter-form]");
        setVisiblePanel(tab);
        if (options.history !== false) updateHistory(nextUrl, !!options.replace);
        maybeAutoOpenAdvisory();
        initHomeControls();
        loadModuleScripts(ticketsPanel);
        if (typeof window.initCommercialNotifications === "function") {
          window.initCommercialNotifications(ticketsPanel);
        }
        if (tab === "calendario" || ticketsPanel.querySelector("[data-scm-calendar-panel]")) {
          if (typeof window.initCalendarPanel === "function") {
            window.initCalendarPanel(ticketsPanel);
          } else {
            document.dispatchEvent(new CustomEvent("scm:init-calendar", { detail: { target: ticketsPanel } }));
          }
        }
        if (options.focus) {
          var heading = ticketsPanel.querySelector("h2");
          if (heading) {
            heading.setAttribute("tabindex", "-1");
            heading.focus({ preventScroll: true });
          }
        }
      })
      .catch(function (error) {
        if (error.status === 403 && error.data && error.data.page_denied && error.data.html) {
          ticketsPanel.innerHTML = error.data.html;
          globalFilter = null;
          if (options.history !== false) updateHistory(nextUrl, !!options.replace);
          var heading = ticketsPanel.querySelector("h2");
          if (heading) { heading.setAttribute("tabindex", "-1"); heading.focus({ preventScroll: true }); }
        } else if (error.name !== "AbortError") notify("error", error.message);
      })
      .finally(function () {
        // Si otra búsqueda reemplazó a esta, el loader y el estado de carga son de la nueva.
        if (thisRequest !== listRequest) return;
        ticketsPanel.classList.remove("is-loading");
        ticketsPanel.removeAttribute("aria-busy");
        if (listLoaderShown && window.SCMLoader) window.SCMLoader.hide();
        listLoaderShown = false;
      });
  }

  function showCaseModal(open) {
    if (!caseModal) return;
    caseModal.classList.toggle("open", open);
    caseModal.setAttribute("aria-hidden", open ? "false" : "true");
    document.body.classList.toggle("commercial-modal-open", open || !!document.querySelector(".commercial-modal.open"));
    if (!open) {
      currentCasePk = "";
      setGuidesModal(false);
      if (detailRequest) detailRequest.abort();
      if (lastFocused && typeof lastFocused.focus === "function") lastFocused.focus();
      reopenAdvisory();
    }
  }

  function reopenAdvisory() {
    var key = reopenAdvisoryKey;
    reopenAdvisoryKey = "";
    if (!key) return;
    var modal = root.querySelector('[data-commercial-advisory-modal="' + key + '"]');
    if (modal && !modal.classList.contains("open")) showAdvisoryModal(true, modal);
  }

  // Ingresar inmueble con cambios sin guardar: cerrar la ventana o volver a la tarea pide confirmación (lo escrito
  // queda en el autoguardado de commercial-property-entry.js y se recupera al volver a abrir el formulario).
  /** Hay una acción de Gestión operativa abierta en la ventana de la tarea o un formulario de la tarea desplegado. */
  function caseHasOpenWork() {
    if (!caseContent) return false;
    // Solo el detalle de la tarea trae la pila de formularios; cualquier otra cosa en la ventana es una acción abierta.
    var stack = caseContent.querySelector("[data-commercial-workflow-stack]");
    if (!stack) return !caseContent.hasAttribute("aria-busy");
    return !stack.hidden;
  }
  function leaveEntryForm(action) {
    var entry = caseContent && caseContent.querySelector("[data-commercial-property-entry]");
    if (!entry || !entry._dirty) { action(); return; }
    confirmInPanel({
      tone: "primary",
      icon: "edit_note",
      title: "¿Salir sin guardar el inmueble?",
      text: "Lo que llevas queda guardado en este equipo y se recupera cuando vuelvas a abrir el formulario de este inmueble.",
      confirm: "Salir",
    }).then(function (ok) { if (ok) action(); });
  }

  // Abre una tarea en su ventana del panel. Las páginas en iframe del mismo panel (Precaptación) la piden con postMessage
  // ({type: "scm-open-task", pk}) en vez de abrirla en otra pestaña.
  window.SCMOpenCase = function (ticketPk) {
    var pk = String(ticketPk || "");
    if (!caseModal || !/^[1-9][0-9]{0,17}$/.test(pk)) return false;
    currentCasePk = pk;
    lastFocused = document.activeElement;
    showCaseModal(true);
    loadCase(pk, false);
    return true;
  };
  window.addEventListener("message", function (event) {
    if (event.origin !== window.location.origin || !event.data || event.data.type !== "scm-open-task") return;
    window.SCMOpenCase(event.data.pk);
  });
  // La hoja de cierre (commercial-mandates.js) recarga la tarea abierta al cerrar su ventana si se guardó algo.
  window.SCMCommercialReloadCase = function (ticketPk) {
    if (caseModal && caseModal.classList.contains("open")) loadCase(String(ticketPk), true);
  };
  function loadCase(ticketPk, preserveFocus) {
    if (!caseContent || !ticketPk) return Promise.resolve();
    if (detailRequest) detailRequest.abort();
    detailRequest = new AbortController();
    if (!preserveFocus) caseContent.innerHTML = loadingMarkup();
    caseContent.setAttribute("aria-busy", "true");
    return request("commercial_ticket_detail", { ticket_pk: ticketPk }, detailRequest.signal)
      .then(function (response) {
        caseContent.innerHTML = response.html || "";
        caseContent.removeAttribute("aria-busy");
        var firstAction = caseContent.querySelector("[data-commercial-open-workflow]");
        if (!preserveFocus && firstAction) firstAction.focus({ preventScroll: true });
      })
      .catch(function (error) {
        if (error.name === "AbortError") return;
        caseContent.removeAttribute("aria-busy");
        // Al recargar la tarea abierta (p. ej. después de trasladarla) sin permiso para verla, se cierra con el aviso.
        if (preserveFocus && error.status === 403) {
          showCaseModal(false);
          notify("info", error.message);
          return;
        }
        // Con el diseño del panel y su botón de cerrar (si la tarea no existe, reintentar no sirve: solo se cierra).
        var missing = error.status === 404 || /no existe/i.test(error.message || "");
        caseContent.innerHTML =
          '<div class="relative w-full py-16 px-8 flex flex-col items-center justify-center text-center">' +
            '<button type="button" class="absolute top-4 right-4 w-8 h-8 rounded-full bg-surface-container hover:bg-surface-container-high text-secondary hover:text-on-surface flex items-center justify-center transition-all cursor-pointer" data-commercial-close-case aria-label="Cerrar"><span class="material-symbols-outlined text-[20px]">close</span></button>' +
            '<div class="w-14 h-14 mb-4 rounded-2xl bg-primary/10 text-primary flex items-center justify-center"><span class="material-symbols-outlined text-[28px]">' + (missing ? "search_off" : "error") + '</span></div>' +
            '<h3 class="text-base font-bold text-on-surface">No pudimos abrir la tarea</h3>' +
            '<p class="text-xs text-secondary mt-1 max-w-sm" data-commercial-case-error-text></p>' +
            '<div class="mt-5 flex gap-2">' +
              '<button type="button" class="px-4 py-2 rounded-xl text-xs font-semibold text-secondary hover:text-on-surface bg-surface-container hover:bg-surface-container-high transition-colors cursor-pointer" data-commercial-close-case>Cerrar</button>' +
              (missing ? '' : '<button type="button" class="px-4 py-2 rounded-xl text-xs font-semibold bg-primary text-white hover:opacity-90 transition-colors cursor-pointer" data-commercial-retry-case>Reintentar</button>') +
            '</div>' +
          '</div>';
        var paragraph = caseContent.querySelector("[data-commercial-case-error-text]");
        if (paragraph) paragraph.textContent = error.message;
      });
  }

  function refreshDeliveries(button) {
    var card = button.closest("[data-commercial-deliveries]");
    if (!card || button.disabled) return;
    button.disabled = true;
    request("commercial_ticket_deliveries", { ticket_pk: button.getAttribute("data-ticket-pk") || currentCasePk }).then(function (response) {
      var holder = document.createElement("div");
      holder.innerHTML = response.html || "";
      var fresh = holder.firstElementChild;
      if (fresh && document.contains(card)) card.replaceWith(fresh);
    }).catch(function (error) {
      button.disabled = false;
      notify("error", error.message || "No se pudo actualizar los avisos.");
    });
  }

  function openCase(button) {
    if (!caseModal) return;
    currentCasePk = button.getAttribute("data-commercial-open-case") || "";
    if (!currentCasePk) return;
    lastFocused = button;
    showCaseModal(true);
    loadCase(currentCasePk, false);
  }

  // Editar, actualizar o publicar un inmueble con el formulario interno del panel (sin tarea), en la ventana de tareas.
  function openPropertyOperation(operation, code, focusEl) {
    if (!caseModal || !operation || !code) return;
    var opener = document.createElement("button");
    opener.setAttribute("data-commercial-task-form", "property");
    opener.setAttribute("data-property-operation", operation);
    opener.setAttribute("data-property-code", code);
    lastFocused = focusEl || document.activeElement; currentCasePk = "";
    showCaseModal(true);
    loadTaskForm(opener);
  }

  function loadTaskForm(button) {
    // Editar, actualizar o publicar desde el listado de Inmuebles: el formulario del inmueble sin tarea.
    var operation = button.getAttribute("data-property-operation") || "";
    var ticketPk = button.getAttribute("data-ticket-pk") || (operation ? "" : currentCasePk);
    var kind = button.getAttribute("data-commercial-task-form");
    var propertyCode = button.getAttribute("data-property-code") || "";
    if ((!ticketPk && !operation) || !caseContent) return;
    if (detailRequest) detailRequest.abort();
    detailRequest = new AbortController();
    caseContent.innerHTML = loadingMarkup();
    caseContent.setAttribute("aria-busy", "true");
    var action = kind === "sign" ? "commercial_task_sign_form" : (kind === "media" ? "commercial_property_media_form" : (kind === "quote" ? "commercial_quote_form" : (kind === "study" ? "commercial_study_form" : (kind === "mandate" ? "commercial_mandate_task" : "commercial_property_entry_form"))));
    var params = { ticket_pk: ticketPk || 0, id_inmueble: propertyCode };
    if (operation) { params.operacion = operation; params.codigo_operacion = propertyCode; }
    request(action, params, detailRequest.signal).then(function (response) {
      caseContent.innerHTML = response.html || "";
      caseContent.removeAttribute("aria-busy");
      var sign = caseContent.querySelector("[data-commercial-signs]");
      if (sign && typeof window.initCommercialTaskSign === "function") window.initCommercialTaskSign(sign);
      var property = caseContent.querySelector("[data-commercial-property-entry]");
      if (property && typeof window.initCommercialPropertyEntry === "function") window.initCommercialPropertyEntry(property);
      var media = caseContent.querySelector("[data-commercial-property-media]");
      if (media && typeof window.initCommercialPropertyMedia === "function") window.initCommercialPropertyMedia(media);
      var quote = caseContent.querySelector("[data-cqt-task]");
      if (quote && typeof window.initCommercialQuoteForm !== "function") throw new Error("Actualiza la página para cargar la versión actual del formulario.");
      if (quote) window.initCommercialQuoteForm(quote);
      if ((property && typeof window.initCommercialPropertyEntry !== "function") || (media && typeof window.initCommercialPropertyMedia !== "function")) throw new Error("Actualiza la página para cargar la versión actual del formulario.");
      var heading = caseContent.querySelector("h1");
      if (heading) { heading.setAttribute("tabindex", "-1"); heading.focus({ preventScroll: true }); }
    }).catch(function (error) {
      if (error.name === "AbortError") return;
      caseContent.removeAttribute("aria-busy");
      var panel = document.createElement("div"); panel.className = "csg commercial-entry-shell";
      var heading = document.createElement("h1"); heading.textContent = "No se pudo abrir el formulario";
      var message = document.createElement("p"); message.className = "csg-error"; message.setAttribute("role", "alert"); message.textContent = error.message;
      var retry = document.createElement("button"); retry.type = "button"; retry.className = "csg-primary"; retry.textContent = "Reintentar";
      retry.setAttribute("data-commercial-task-form", kind); retry.setAttribute("data-ticket-pk", ticketPk); retry.setAttribute("data-property-code", propertyCode);
      if (operation) retry.setAttribute("data-property-operation", operation);
      var back = document.createElement("button"); back.type = "button"; back.className = "csg-secondary";
      if (ticketPk) { back.textContent = "Volver a la tarea"; back.setAttribute("data-commercial-return-case", ticketPk); }
      else { back.textContent = "Cerrar"; back.setAttribute("data-commercial-close-property-form", ""); }
      panel.append(heading, message, retry, back); caseContent.replaceChildren(panel);
    });
  }

  // Código adelantado: reserva el código del inmueble (post + CCT), lo vincula a la tarea y vuelve a abrirla con
  // Aviso nuevo y "Completar inmueble #código" listos.
  function reserveAdvanceCode(button) {
    var ticketPk = button.getAttribute("data-ticket-pk") || currentCasePk;
    if (!ticketPk || button.disabled) return;
    confirmInPanel({
      tone: "primary",
      icon: "pin",
      title: "¿Reservar un código adelantado?",
      text: "Se crea el código del inmueble en borrador y queda vinculado a esta tarea. Con él puedes registrar el aviso nuevo ahora y completar la información del inmueble después.",
      confirm: "Reservar código",
    }).then(function (ok) {
      if (!ok || !document.contains(button)) return;
      button.disabled = true;
      return request("commercial_property_reserve_code", { ticket_pk: ticketPk }).then(function (response) {
        notify("success", response.message || "Código adelantado reservado.");
        root.dispatchEvent(new CustomEvent("scm:task-updated", { detail: { ticketPk: ticketPk } }));
        loadCase(ticketPk, false);
      });
    }).catch(function (error) {
      button.disabled = false;
      notify("error", error.message || "No se pudo reservar el código adelantado.");
    });
  }

  // Códigos adelantados (Inmuebles): Continuar ingreso y Aviso nuevo abren el formulario de su tarea, en la ventana de
  // la tarea (con «Volver a la tarea»), igual que desde la tarea.
  function openAdvanceTaskForm(button) {
    var kind = button.getAttribute("data-commercial-property-advance");
    var ticketPk = button.getAttribute("data-ticket-pk") || "";
    if (!caseModal || !ticketPk || (kind !== "property" && kind !== "sign")) return;
    var opener = document.createElement("button");
    opener.setAttribute("data-commercial-task-form", kind);
    opener.setAttribute("data-ticket-pk", ticketPk);
    if (kind === "property") opener.setAttribute("data-property-code", button.getAttribute("data-property-code") || "");
    lastFocused = button; currentCasePk = ticketPk;
    showCaseModal(true);
    loadTaskForm(opener);
  }

  // Eliminar código adelantado (captación desistida): pide el motivo, saca el código del inventario y deja la tarea sin
  // inmueble. Desde la tarea vuelve a abrirla; desde Inmuebles recarga el listado.
  function discardAdvanceCode(button) {
    var code = button.getAttribute("data-commercial-property-discard") || "";
    var ticketPk = button.getAttribute("data-ticket-pk") || "";
    if (!code || button.disabled) return;
    // Un inmueble en borrador que ya tiene su información (Pendientes por publicar).
    var entered = button.getAttribute("data-property-entered") === "1";
    confirmInPanel(entered ? {
      icon: "delete",
      title: "¿Eliminar el inmueble #" + code + "?",
      text: "Úsalo cuando el inmueble no se va a publicar. Sale del inventario con su información y sus fotos, y si tiene tarea, queda sin inmueble. El motivo queda en el historial.",
      confirm: "Eliminar inmueble",
      reason: { label: "Motivo", placeholder: "Ej.: está repetido o el propietario ya no lo va a promocionar" },
    } : {
      icon: "delete",
      title: "¿Eliminar el código adelantado #" + code + "?",
      text: "Úsalo cuando la captación se desistió. El código sale del inventario y la tarea queda sin inmueble (si se retoma, puedes reservar otro). Los avisos ya registrados con el código se conservan y el motivo queda en el historial.",
      confirm: "Eliminar código",
      reason: { label: "Motivo", placeholder: "Ej.: el propietario desistió de la captación" },
    }).then(function (reason) {
      if (!reason || !document.contains(button)) return;
      button.disabled = true;
      return request("commercial_property_discard_code", { codigo: code, motivo: reason }).then(function (response) {
        notify("success", response.message || (entered ? "Inmueble eliminado." : "Código adelantado eliminado."));
        if (ticketPk && currentCasePk === ticketPk && caseModal && caseModal.contains(button)) {
          root.dispatchEvent(new CustomEvent("scm:task-updated", { detail: { ticketPk: ticketPk } }));
          loadCase(ticketPk, false);
          return;
        }
        var card = button.closest("[data-commercial-property-card]");
        if (card) card.remove();
        window.setTimeout(function () { window.location.reload(); }, 900);
      });
    }).catch(function (error) {
      button.disabled = false;
      notify("error", error.message || (entered ? "No se pudo eliminar el inmueble." : "No se pudo eliminar el código adelantado."));
    });
  }

  root.addEventListener("scm:task-updated", function () { loadTickets(window.location.href, { history: false, focus: false }); });
  // Un módulo (Promoción) pide abrir otra pantalla del panel sin recargar la página: detail.url y detail.replace.
  root.addEventListener("scm:load-tab", function (event) {
    var detail = (event && event.detail) || {};
    loadTickets(detail.url || window.location.href, { history: detail.url ? true : false, replace: !!detail.replace, focus: false });
  });

  function closeWorkflows() {
    if (!caseContent) return;
    var stack = caseContent.querySelector("[data-commercial-workflow-stack]");
    caseContent.querySelectorAll("[data-commercial-workflow-form]").forEach(function (form) { form.hidden = true; });
    caseContent.querySelectorAll("[data-commercial-open-workflow]").forEach(function (button) {
      button.classList.remove("active");
      button.removeAttribute("aria-pressed");
    });
    if (stack) stack.hidden = true;
  }

  // Un estado de cierre elegido en Responder (Desistido, Vendido…) abre Cerrar tarea con ese resultado y el mensaje escrito:
  // el cierre necesita su propio flujo (aviso de cierre al cliente y a Notificaciones internas).
  function openCloseFromReply(select, status) {
    select.selectedIndex = 0;
    if (!caseContent) return;
    var closeForm = caseContent.querySelector('[data-commercial-workflow-form="close"]');
    if (!closeForm) return;
    var replyForm = select.closest("[data-commercial-workflow-form]");
    var replyText = replyForm ? replyForm.querySelector('textarea[name="respuesta"]') : null;
    var closeText = closeForm.querySelector('textarea[name="observacion"]');
    if (replyText && closeText && replyText.value.trim() !== "" && closeText.value.trim() === "") closeText.value = replyText.value;
    var closeButton = caseContent.querySelector('[data-commercial-open-workflow="close"]');
    if (closeButton) {
      openWorkflow(closeButton);
    } else {
      closeWorkflows();
      var stack = caseContent.querySelector("[data-commercial-workflow-stack]");
      if (stack) stack.hidden = false;
      closeForm.hidden = false;
      scrollWorkflowIntoView(closeForm);
    }
    var closeSelect = closeForm.querySelector("[data-commercial-status-select]");
    if (closeSelect) {
      closeSelect.value = status;
      closeSelect.dispatchEvent(new Event("change", { bubbles: true }));
    }
    if (closeText) closeText.focus({ preventScroll: true });
  }

  function openWorkflow(button) {
    if (!caseContent) return;
    var key = button.getAttribute("data-commercial-open-workflow") || "";
    var form = caseContent.querySelector('[data-commercial-workflow-form="' + key + '"]');
    var stack = caseContent.querySelector("[data-commercial-workflow-stack]");
    if (!form || !stack) return;
    closeWorkflows();
    stack.hidden = false;
    form.hidden = false;
    button.classList.add("active");
    button.setAttribute("aria-pressed", "true");
    var field = form.querySelector("textarea, select, input:not([type=hidden])");
    if (field) field.focus({ preventScroll: true });
    scrollWorkflowIntoView(form);
  }

  // Al abrir Responder, Seguimiento, Cerrar, Activar… la ventana sube hasta el formulario aunque se haya bajado por el
  // historial: lleva el inicio del formulario arriba del contenedor que hace scroll (no solo "lo más cerca").
  function scrollWorkflowIntoView(form) {
    window.requestAnimationFrame(function () {
      var scroller = form.parentElement;
      while (scroller && scroller !== document.body) {
        var overflow = window.getComputedStyle(scroller).overflowY;
        if ((overflow === "auto" || overflow === "scroll") && scroller.scrollHeight > scroller.clientHeight) break;
        scroller = scroller.parentElement;
      }
      if (!scroller || scroller === document.body) {
        window.scrollTo({ top: Math.max(0, form.getBoundingClientRect().top + window.pageYOffset - 16), behavior: "smooth" });
        return;
      }
      var top = form.getBoundingClientRect().top - scroller.getBoundingClientRect().top + scroller.scrollTop - 16;
      scroller.scrollTo({ top: Math.max(0, top), behavior: "smooth" });
    });
  }

  // Ventana de guías de la tarea (CommercialTicketModalView::guidesModal): al elegir un estado muestra qué significa y
  // sus respuestas guía; "Usar" pone el texto en Responder y, con permiso, se crean, editan y eliminan ahí mismo.
  // La ventana llega dentro de la tarea; se pasa al <body> para quedar centrada encima (el fondo difuminado de la tarea
  // la encerraría) y para que un clic en ella no cierre la tarea. La de una tarea anterior se descarta.
  var guidesPortal = null;
  function guidesModal() {
    var fresh = caseContent ? caseContent.querySelector("[data-commercial-guides-modal]") : null;
    if (fresh) {
      if (guidesPortal && guidesPortal !== fresh) guidesPortal.remove();
      guidesPortal = fresh;
      document.body.appendChild(fresh);
    }
    return guidesPortal && guidesPortal.isConnected ? guidesPortal : null;
  }

  function guideKey(value) {
    return String(value || "").toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/\s+/g, " ").trim();
  }

  function filterGuides(modal) {
    if (!modal) return;
    var select = modal.querySelector("[data-commercial-guides-state]");
    var option = select ? select.options[select.selectedIndex] : null;
    var state = select ? select.value : "";
    var label = option ? option.getAttribute("data-label") || "" : "";
    var title = modal.querySelector("[data-commercial-guides-meaning-title]");
    var meaning = modal.querySelector("[data-commercial-guides-meaning-text]");
    if (title) title.textContent = label;
    if (meaning) meaning.textContent = option ? option.getAttribute("data-help") || "" : "";
    var search = modal.querySelector("[data-commercial-guide-search]");
    var query = guideKey(search ? search.value : "");
    var visible = 0;
    modal.querySelectorAll("[data-commercial-guide]").forEach(function (card) {
      var cardState = card.getAttribute("data-estado") || "";
      var show = (!state || cardState === state || cardState === "") && (!query || guideKey(card.textContent).indexOf(query) !== -1);
      card.hidden = !show;
      if (show) visible++;
    });
    var count = modal.querySelector("[data-commercial-guides-count]");
    if (count) count.textContent = visible + (visible === 1 ? " respuesta guía" : " respuestas guía") + (state ? " para " + label : "") + (query ? " con «" + search.value.trim() + "»" : "");
    var empty = modal.querySelector("[data-commercial-guides-empty]");
    if (empty) empty.hidden = visible > 0;
  }

  // Pestañas de la ventana de guías: Respuestas guía y Estados comerciales (todas las tarjetas de estados).
  function showGuidesTab(modal, tab) {
    modal.querySelectorAll("[data-commercial-guides-tab]").forEach(function (button) {
      var active = button.getAttribute("data-commercial-guides-tab") === tab;
      button.setAttribute("aria-selected", active ? "true" : "false");
      ["bg-inverse-surface", "text-on-secondary"].forEach(function (name) { button.classList.toggle(name, active); });
      ["bg-surface-container", "text-on-surface", "hover:bg-surface-container-high"].forEach(function (name) { button.classList.toggle(name, !active); });
    });
    modal.querySelectorAll("[data-commercial-guides-pane]").forEach(function (pane) {
      // La clase hidden también, porque el panel de respuestas es flex y el atributo solo no lo oculta.
      var off = pane.getAttribute("data-commercial-guides-pane") !== tab;
      pane.hidden = off;
      pane.classList.toggle("hidden", off);
    });
  }

  function setGuidesModal(open, state) {
    var modal = guidesModal();
    if (!modal) return;
    modal.hidden = !open;
    modal.classList.toggle("open", open);
    modal.classList.toggle("hidden", !open);
    modal.classList.toggle("flex", open);
    if (!open) {
      var editor = modal.querySelector("[data-commercial-guide-editor]");
      if (editor) editor.hidden = true;
      return;
    }
    showGuidesTab(modal, "respuestas");
    var select = modal.querySelector("[data-commercial-guides-state]");
    if (select && typeof state === "string") {
      select.value = state;
      if (select.value !== state) select.value = "";
    }
    filterGuides(modal);
    if (select) select.focus({ preventScroll: true });
  }

  function openGuideEditor(modal, card) {
    var editor = modal.querySelector("[data-commercial-guide-editor]");
    if (!editor) return;
    var select = modal.querySelector("[data-commercial-guides-state]");
    var stateKey = card ? card.getAttribute("data-estado") || "" : (select ? select.value : "");
    editor.reset();
    editor.elements.id.value = card ? card.getAttribute("data-id") || "" : "";
    var match = Array.prototype.find.call(editor.elements.estado.options, function (option) { return stateKey !== "" && option.getAttribute("data-key") === stateKey; });
    editor.elements.estado.value = match ? match.value : "";
    if (card) {
      editor.elements.situacion.value = card.getAttribute("data-situacion") || "";
      editor.elements.respuesta.value = ((card.querySelector("[data-commercial-guide-text]") || {}).textContent || "").trim();
    }
    var editorTitle = editor.querySelector("[data-commercial-guide-editor-title]");
    if (editorTitle) editorTitle.textContent = card ? "Editar: " + (card.getAttribute("data-situacion") || "respuesta guía") : "Nueva respuesta guía";
    var message = editor.querySelector("[data-commercial-guide-editor-message]");
    if (message) message.textContent = "";
    editor.hidden = false;
    editor.scrollIntoView({ behavior: "smooth", block: "nearest" });
    editor.elements[card ? "respuesta" : "situacion"].focus({ preventScroll: true });
  }

  function replaceGuideCards(modal, html) {
    var list = modal.querySelector("[data-commercial-guides-list]");
    if (list) list.innerHTML = html || "";
    filterGuides(modal);
  }

  function saveGuide(editor) {
    var modal = guidesModal();
    var message = editor.querySelector("[data-commercial-guide-editor-message]");
    var submit = editor.querySelector('button[type="submit"]');
    if (message) message.textContent = "";
    if (submit) submit.disabled = true;
    request("commercial_reply_guide_save", {
      id: editor.elements.id.value,
      estado: editor.elements.estado.value,
      situacion: editor.elements.situacion.value,
      respuesta: editor.elements.respuesta.value,
      estado_actual: modal ? modal.getAttribute("data-current-status") || "" : ""
    }).then(function (response) {
      editor.hidden = true;
      if (modal) replaceGuideCards(modal, response.html);
      notify("success", response.message || "Respuesta guía guardada.");
    }).catch(function (error) {
      if (message) message.textContent = error.message;
    }).finally(function () {
      if (submit) submit.disabled = false;
    });
  }

  function deleteGuide(card) {
    var modal = guidesModal();
    var situation = card.getAttribute("data-situacion") || "esta respuesta";
    var run = function () {
      request("commercial_reply_guide_delete", { id: card.getAttribute("data-id") || "", estado_actual: modal ? modal.getAttribute("data-current-status") || "" : "" })
        .then(function (response) {
          if (modal) replaceGuideCards(modal, response.html);
          notify("success", response.message || "Respuesta guía eliminada.");
        })
        .catch(function (error) { notify("error", error.message); });
    };
    if (window.Swal && typeof window.Swal.fire === "function") {
      window.Swal.fire({
        title: "¿Eliminar la respuesta guía?",
        text: "«" + situation + "» se borra para todo el equipo y no se puede deshacer.",
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Sí, eliminar",
        cancelButtonText: "Cancelar",
        confirmButtonColor: "#e11d48"
      }).then(function (result) { if (result.isConfirmed) run(); });
    } else if (window.confirm("¿Eliminar la respuesta guía «" + situation + "»? No se puede deshacer.")) {
      run();
    }
  }

  // Enlace público de un inmueble (el mismo de la ficha de la tarea y las cotizaciones).
  function propertyUrl(code) {
    return "https://sucasainmobiliaria.com.co/inmuebles/inmueble-" + encodeURIComponent(code);
  }

  // Botones «Otro inmueble» y «Enlace web» de Responder: piden el dato en un popup propio del panel
  // (mismo diseño que la ventana de guías, encima de la tarea) y devuelven el enlace listo, o "" si se cancela.
  function askLink(kind) {
    var property = kind === "property";
    var check = function (value) {
      value = String(value || "").trim();
      if (property) return /^[A-Za-z0-9_-]+$/.test(value) ? "" : "Escribe solo el código del inmueble (números o letras, sin espacios).";
      return /^https?:\/\/\S+\.\S+$/i.test(value) ? "" : "La dirección debe empezar con https:// y no llevar espacios.";
    };
    var previous = document.querySelector("[data-commercial-link-dialog]");
    if (previous) previous.remove();
    var opener = document.activeElement;
    var dialog = document.createElement("div");
    dialog.className = "fixed inset-0 z-[80] flex items-center justify-center p-3 sm:p-6 bg-[#061D49]/55 backdrop-blur-sm";
    dialog.setAttribute("data-commercial-link-dialog", kind);
    dialog.setAttribute("role", "dialog");
    dialog.setAttribute("aria-modal", "true");
    dialog.setAttribute("aria-labelledby", "commercial-link-dialog-title");
    dialog.innerHTML =
      '<form class="bg-white w-full max-w-md rounded-3xl shadow-modal border border-surface-container overflow-hidden" role="document" novalidate>' +
        '<header class="px-6 pt-5 pb-4 border-b border-surface-container flex items-start gap-3">' +
          '<span class="w-10 h-10 rounded-2xl bg-[#EBF1FB] text-[#1E3C76] flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[20px]">' + (property ? "add_home_work" : "link") + '</span></span>' +
          '<div class="min-w-0 flex-1">' +
            '<p class="text-[11px] font-bold uppercase tracking-wider text-[#1E3C76]">Enlace para la respuesta</p>' +
            '<h3 class="text-base font-bold text-[#061D49] leading-tight" id="commercial-link-dialog-title">' + (property ? "Otro inmueble" : "Enlace web") + '</h3>' +
            '<p class="text-xs text-secondary mt-0.5">' + (property ? "Se agrega el enlace de su ficha en la página web." : "Se agrega tal cual, para que el cliente la abra.") + '</p>' +
          '</div>' +
          '<button type="button" class="w-8 h-8 rounded-full bg-surface-container hover:bg-surface-container-high text-secondary hover:text-on-surface flex items-center justify-center cursor-pointer transition-colors" data-commercial-link-cancel aria-label="Cerrar"><span class="material-symbols-outlined text-[18px]">close</span></button>' +
        '</header>' +
        '<div class="px-6 py-5 space-y-2">' +
          '<label class="block text-xs font-semibold text-on-surface" for="commercial-link-dialog-input">' + (property ? "Código del inmueble" : "Dirección web") + '</label>' +
          '<input id="commercial-link-dialog-input" type="text" autocomplete="off" inputmode="' + (property ? "text" : "url") + '" placeholder="' + (property ? "Ej: 12345" : "https://…") + '" value="' + (property ? "" : "https://") + '" class="w-full text-sm rounded-xl border border-surface-container focus:border-[#1E3C76] focus:ring focus:ring-[#1E3C76]/20 p-2.5 outline-none transition">' +
          '<p class="text-[11px] text-secondary truncate" data-commercial-link-preview>' + (property ? "Escribe el código para ver el enlace." : "Pega la dirección completa de la página.") + '</p>' +
          '<p class="text-xs font-medium text-rose-600" data-commercial-link-error aria-live="polite"></p>' +
        '</div>' +
        '<footer class="px-6 py-3.5 bg-surface-container-low border-t border-surface-container flex items-center justify-end gap-2">' +
          '<button type="button" class="px-4 py-2 rounded-xl bg-white border border-surface-container hover:bg-surface-container text-on-surface text-xs font-semibold transition-colors cursor-pointer" data-commercial-link-cancel>Cancelar</button>' +
          '<button type="submit" class="px-5 py-2 rounded-xl bg-[#061D49] hover:bg-[#1E3C76] text-white text-xs font-semibold shadow-sm flex items-center gap-1.5 transition-colors cursor-pointer"><span class="material-symbols-outlined text-[15px]">add_link</span><span>Insertar enlace</span></button>' +
        '</footer>' +
      '</form>';
    document.body.appendChild(dialog);
    var form = dialog.querySelector("form");
    var input = dialog.querySelector("input");
    var error = dialog.querySelector("[data-commercial-link-error]");
    var preview = dialog.querySelector("[data-commercial-link-preview]");
    input.focus();
    if (!property) input.setSelectionRange(input.value.length, input.value.length);
    return new Promise(function (resolve) {
      var finish = function (url) {
        dialog.remove();
        if (opener && typeof opener.focus === "function" && document.contains(opener)) opener.focus();
        resolve(url);
      };
      dialog.addEventListener("click", function (event) {
        if (event.target === dialog || event.target.closest("[data-commercial-link-cancel]")) finish("");
      });
      // Escape cierra solo este popup, no la tarea.
      dialog.addEventListener("keydown", function (event) {
        if (event.key !== "Escape") return;
        event.preventDefault();
        event.stopPropagation();
        finish("");
      });
      input.addEventListener("input", function () {
        error.textContent = "";
        if (property) {
          var code = input.value.trim();
          preview.textContent = code && !check(code) ? "Se agrega: " + propertyUrl(code) : "Escribe el código para ver el enlace.";
        }
      });
      form.addEventListener("submit", function (event) {
        event.preventDefault();
        var value = input.value.trim();
        var problem = check(value);
        if (problem) {
          error.textContent = problem;
          input.focus();
          return;
        }
        finish(property ? propertyUrl(value) : value);
      });
    });
  }
  function insertLinkInReply(button, url) {
    var form = button.closest("form");
    var textarea = form ? form.querySelector('textarea[name="respuesta"]') : null;
    if (url && textarea) insertTextAtCursor(textarea, url);
  }

  // Clics de la ventana de guías; devuelve true si el clic era suyo.
  function handleGuidesClick(event) {
    var modal = guidesModal();
    var opener = event.target.closest("[data-commercial-open-guides]");
    if (opener) {
      event.preventDefault();
      // Desde un formulario abre en el estado elegido en su lista; "Mantener" o el botón Guías, en el de la tarea.
      var state = modal ? modal.getAttribute("data-current-status") || "" : "";
      var openerForm = opener.closest("form");
      var statusSelect = openerForm ? openerForm.querySelector("[data-commercial-status-select]") : null;
      if (statusSelect && statusSelect.value !== "__keep__") state = guideKey(statusSelect.value);
      setGuidesModal(true, state);
      return true;
    }
    if (!modal || !modal.contains(event.target)) return false;
    if (event.target === modal || event.target.closest("[data-commercial-close-guides]")) {
      setGuidesModal(false);
      return true;
    }
    var tab = event.target.closest("[data-commercial-guides-tab]");
    if (tab) {
      showGuidesTab(modal, tab.getAttribute("data-commercial-guides-tab"));
      return true;
    }
    var pick = event.target.closest("[data-commercial-guides-pick]");
    if (pick) {
      // Un estado de la lista abre sus respuestas guía.
      showGuidesTab(modal, "respuestas");
      var pickSelect = modal.querySelector("[data-commercial-guides-state]");
      if (pickSelect) {
        pickSelect.value = pick.getAttribute("data-commercial-guides-pick") || "";
        if (pickSelect.value !== pick.getAttribute("data-commercial-guides-pick")) pickSelect.value = "";
      }
      filterGuides(modal);
      return true;
    }
    var card = event.target.closest("[data-commercial-guide]");
    var more = event.target.closest("[data-commercial-guide-more]");
    if (more && card) {
      var fullText = card.querySelector("[data-commercial-guide-text]");
      var expanded = more.getAttribute("aria-expanded") === "true";
      if (fullText) fullText.classList.toggle("line-clamp-3", expanded);
      more.setAttribute("aria-expanded", expanded ? "false" : "true");
      more.textContent = expanded ? "Ver más" : "Ver menos";
      return true;
    }
    if (event.target.closest("[data-commercial-use-guide]") && card) {
      event.preventDefault();
      var replyForm = caseContent.querySelector('[data-commercial-workflow-form="reply"]');
      var replyButton = caseContent.querySelector('[data-commercial-open-workflow="reply"]');
      if (replyForm && replyForm.hidden && replyButton) openWorkflow(replyButton);
      var area = replyForm ? replyForm.querySelector('textarea[name="respuesta"]') : null;
      var text = ((card.querySelector("[data-commercial-guide-text]") || {}).textContent || "").trim();
      if (area && text) {
        // Si ya hay algo escrito, la respuesta guía se agrega al final.
        area.value = area.value.trim() ? area.value.replace(/\s+$/, "") + "\n\n" + text : text;
        area.dispatchEvent(new Event("input", { bubbles: true }));
        setGuidesModal(false);
        area.focus({ preventScroll: false });
        notify("success", "Respuesta guía cargada: ajústala antes de enviar.");
      }
      return true;
    }
    if (event.target.closest("[data-commercial-guide-new]")) {
      openGuideEditor(modal, null);
      return true;
    }
    if (event.target.closest("[data-commercial-guide-edit]") && card) {
      openGuideEditor(modal, card);
      return true;
    }
    if (event.target.closest("[data-commercial-guide-cancel]")) {
      var editor = modal.querySelector("[data-commercial-guide-editor]");
      if (editor) editor.hidden = true;
      return true;
    }
    if (event.target.closest("[data-commercial-guide-delete]") && card) {
      deleteGuide(card);
      return true;
    }
    return true;
  }

  // La ventana de guías vive en el <body>: sus eventos se escuchan en el documento, no en la tarea.
  document.addEventListener("click", function (event) { handleGuidesClick(event); });
  document.addEventListener("change", function (event) {
    if (event.target.closest && event.target.closest("[data-commercial-guides-state]")) filterGuides(guidesModal());
  });
  document.addEventListener("input", function (event) {
    if (event.target.closest && event.target.closest("[data-commercial-guide-search]")) filterGuides(guidesModal());
  });
  document.addEventListener("submit", function (event) {
    var editor = event.target.closest && event.target.closest("[data-commercial-guide-editor]");
    if (!editor) return;
    event.preventDefault();
    saveGuide(editor);
  });

  // Cronología de la tarea: editar (hasta 2 veces) y eliminar entradas propias (CommercialTimelineEditor).
  function timelinePayload(entry, extra) {
    var feed = entry.closest('[data-purpose="timeline-feed"]');
    var payload = { ticket_pk: (feed && feed.getAttribute("data-ticket-pk")) || currentCasePk, tipo: entry.getAttribute("data-type") || "", id: entry.getAttribute("data-id") || "" };
    Object.keys(extra || {}).forEach(function (key) { payload[key] = extra[key]; });
    return payload;
  }

  function toggleTimelineEditor(entry, open) {
    var editor = entry.querySelector("[data-commercial-timeline-editor]");
    var text = entry.querySelector("[data-commercial-timeline-text]");
    if (!editor) return;
    editor.hidden = !open;
    if (text) text.hidden = open;
    var message = editor.querySelector("[data-commercial-timeline-message]");
    if (message) message.textContent = "";
    if (!open) {
      editor.reset();
      return;
    }
    var area = editor.querySelector("textarea");
    if (area) {
      area.focus();
      area.setSelectionRange(area.value.length, area.value.length);
    }
  }

  function saveTimelineEntry(editor) {
    var entry = editor.closest("[data-commercial-timeline-entry]");
    var area = editor.querySelector("textarea");
    var message = editor.querySelector("[data-commercial-timeline-message]");
    var submit = editor.querySelector('button[type="submit"]');
    if (!entry || !area) return;
    if (!area.value.trim()) {
      if (message) message.textContent = "Escribe el texto de la entrada.";
      area.focus();
      return;
    }
    if (submit) submit.disabled = true;
    request("commercial_timeline_edit", timelinePayload(entry, { texto: area.value }))
      .then(function (response) {
        notify("success", response.message || "Entrada editada.");
        return loadCase(currentCasePk, true);
      })
      .catch(function (error) {
        if (message) message.textContent = error.message;
      })
      .finally(function () {
        if (submit && document.contains(submit)) submit.disabled = false;
      });
  }

  // Confirmación con el diseño del panel (encima de la tarea; Escape o el fondo la cancelan sin cerrar la tarea).
  // tone "primary": confirmación de una acción que no borra nada (con el color del panel en vez del rojo).
  function confirmInPanel(options) {
    var primary = options.tone === "primary";
    var previous = document.querySelector("[data-commercial-confirm-dialog]");
    if (previous) previous.remove();
    var opener = document.activeElement;
    var dialog = document.createElement("div");
    dialog.className = "fixed inset-0 z-[80] flex items-center justify-center p-3 sm:p-6 bg-[#061D49]/55 backdrop-blur-sm";
    dialog.setAttribute("data-commercial-confirm-dialog", "");
    dialog.setAttribute("role", "alertdialog");
    dialog.setAttribute("aria-modal", "true");
    dialog.setAttribute("aria-labelledby", "commercial-confirm-title");
    dialog.innerHTML =
      '<div class="bg-white w-full max-w-md rounded-3xl shadow-modal border border-surface-container overflow-hidden" role="document">' +
        '<div class="px-6 pt-6 pb-5 flex items-start gap-3">' +
          '<span class="w-10 h-10 rounded-2xl ' + (primary ? "bg-primary/10 text-primary" : "bg-rose-50 text-rose-600") + ' flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[20px]">' + escapeHtml(options.icon || "delete") + '</span></span>' +
          '<div class="min-w-0">' +
            '<h3 class="text-base font-bold text-[#061D49] leading-tight" id="commercial-confirm-title">' + escapeHtml(options.title || "¿Confirmas?") + '</h3>' +
            '<p class="text-xs text-secondary mt-1.5 leading-relaxed">' + escapeHtml(options.text || "") + '</p>' +
            (options.quote ? '<blockquote class="mt-3 px-3 py-2 rounded-xl bg-surface-container-low border border-surface-container text-xs text-secondary line-clamp-3">' + escapeHtml(options.quote) + '</blockquote>' : "") +
            (options.reason ? '<label class="block mt-3 text-xs font-bold text-on-surface">' + escapeHtml(options.reason.label || "Motivo") +
              '<textarea rows="3" maxlength="1000" class="mt-1.5 w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-xs font-normal text-on-surface focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary" placeholder="' + escapeHtml(options.reason.placeholder || "") + '" data-commercial-confirm-reason></textarea></label>' +
              '<p class="mt-1 text-[11px] text-rose-600" data-commercial-confirm-error hidden></p>' : "") +
          '</div>' +
        '</div>' +
        '<footer class="px-6 py-3.5 bg-surface-container-low border-t border-surface-container flex items-center justify-end gap-2">' +
          '<button type="button" class="px-4 py-2 rounded-xl bg-white border border-surface-container hover:bg-surface-container text-on-surface text-xs font-semibold transition-colors cursor-pointer" data-commercial-confirm-cancel>Cancelar</button>' +
          '<button type="button" class="px-5 py-2 rounded-xl ' + (primary ? "bg-primary hover:bg-primary/90" : "bg-rose-600 hover:bg-rose-700") + ' text-white text-xs font-semibold shadow-sm flex items-center gap-1.5 transition-colors cursor-pointer" data-commercial-confirm-ok><span class="material-symbols-outlined text-[15px]">' + escapeHtml(options.icon || "delete") + '</span><span>' + escapeHtml(options.confirm || "Confirmar") + '</span></button>' +
        '</footer>' +
      '</div>';
    document.body.appendChild(dialog);
    var ok = dialog.querySelector("[data-commercial-confirm-ok]");
    // Con options.reason el diálogo pide el motivo (obligatorio) y la promesa devuelve ese texto en vez de true.
    var reasonField = dialog.querySelector("[data-commercial-confirm-reason]");
    (reasonField || ok).focus();
    return new Promise(function (resolve) {
      var finish = function (value) {
        dialog.remove();
        if (opener && typeof opener.focus === "function" && document.contains(opener)) opener.focus();
        resolve(value);
      };
      dialog.addEventListener("click", function (event) {
        if (event.target.closest("[data-commercial-confirm-ok]")) {
          if (!reasonField) { finish(true); return; }
          var reason = reasonField.value.trim();
          var error = dialog.querySelector("[data-commercial-confirm-error]");
          if (reason.length < 5) {
            error.textContent = "Escribe el motivo (mínimo 5 caracteres).";
            error.hidden = false;
            reasonField.focus();
            return;
          }
          finish(reason);
        }
        else if (event.target === dialog || event.target.closest("[data-commercial-confirm-cancel]")) finish(false);
      });
      dialog.addEventListener("keydown", function (event) {
        if (event.key !== "Escape") return;
        event.preventDefault();
        event.stopPropagation();
        finish(false);
      });
    });
  }

  function deleteTimelineEntry(entry) {
    var text = entry.querySelector("[data-commercial-timeline-text]");
    var labels = { respuesta: "la respuesta al cliente", seguimiento: "el seguimiento", nota: "la nota interna" };
    var label = labels[entry.getAttribute("data-type") || ""] || "la entrada";
    confirmInPanel({
      title: "¿Eliminar " + label + "?",
      text: "Se quita del historial de la tarea y queda una nota interna de constancia con quién la eliminó y qué decía." + (entry.getAttribute("data-type") === "nota" ? "" : " El cliente ya recibió este mensaje: no se le avisa."),
      quote: text ? text.textContent.trim() : "",
      confirm: "Sí, eliminar"
    }).then(function (confirmed) {
      if (!confirmed) return;
      request("commercial_timeline_delete", timelinePayload(entry))
        .then(function (response) {
          notify("success", response.message || "Entrada eliminada.");
          return loadCase(currentCasePk, true);
        })
        .catch(function (error) { notify("error", error.message); });
    });
  }

  // Clics de la cronología; devuelve true si el clic era suyo.
  function handleTimelineClick(event) {
    var entry = event.target.closest("[data-commercial-timeline-entry]");
    if (!entry) return false;
    if (event.target.closest("[data-commercial-timeline-edit]")) {
      event.preventDefault();
      var editor = entry.querySelector("[data-commercial-timeline-editor]");
      toggleTimelineEditor(entry, !!(editor && editor.hidden));
      return true;
    }
    if (event.target.closest("[data-commercial-timeline-cancel]")) {
      event.preventDefault();
      toggleTimelineEditor(entry, false);
      return true;
    }
    if (event.target.closest("[data-commercial-timeline-delete]")) {
      event.preventDefault();
      deleteTimelineEntry(entry);
      return true;
    }
    return false;
  }

  function submitWorkflow(form) {
    var key = form.getAttribute("data-commercial-workflow-form") || "";
    var action = actionMap[key];
    if (!action) return;
    var submit = form.querySelector('button[type="submit"]');
    var message = form.querySelector(".commercial-form-message");
    var originalText = submit ? submit.textContent : "";
    if (submit) {
      submit.disabled = true;
      submit.innerHTML = '<i class="fas fa-circle-notch fa-spin" aria-hidden="true"></i> Guardando…';
    }
    if (message) message.textContent = "Procesando la acción…";
    request(action, new FormData(form))
      .then(function (response) {
        notify("success", response.message || "Acción guardada.");
        // Ninguna acción cierra la ventana de la tarea: se recarga con el resultado (estado, historial, botones) y
        // la lista de detrás se actualiza. Solo se cierra si, tras trasladarla, la persona ya no puede verla.
        var ticketPk = currentCasePk || String((form.querySelector('[name="ticket_pk"]') || {}).value || "");
        return Promise.all([loadCase(ticketPk, true), loadTickets(window.location.href, { history: false })]);
      })
      .catch(function (error) {
        if (message) message.textContent = error.message;
        notify("error", error.message);
      })
      .finally(function () {
        if (submit && document.contains(submit)) {
          submit.disabled = false;
          submit.textContent = originalText;
        }
      });
  }

  function homeControlPanel(name) {
    return root.querySelector('[data-commercial-home-control-panel="' + name + '"]');
  }

  function setStandaloneModal(modal, open) {
    if (!modal) return;
    modal.classList.toggle("open", open);
    modal.setAttribute("aria-hidden", open ? "false" : "true");
    document.body.classList.toggle("commercial-modal-open", open || !!document.querySelector(".commercial-modal.open"));
  }

  function safeJsonFromAttr(element, attr) {
    try {
      return JSON.parse(element.getAttribute(attr) || "{}");
    } catch (_error) {
      return {};
    }
  }

  function propertyInfoMarkup(info) {
    info = info || {};
    function row(label, value) {
      return "<div><span>" + escapeHtml(label) + "</span><strong>" + escapeHtml(value || "-") + "</strong></div>";
    }
    return (
      '<header class="commercial-property-modal-head"><span>Ficha técnica</span><h2>Inmueble ' + escapeHtml(info.codigo || "") + "</h2></header>" +
      '<div class="commercial-property-modal-grid">' +
      '<section><h3>Resumen del inmueble</h3>' +
      row("Arriendo", info.val_arr) + row("Venta", info.val_ven) + row("Administración", info.val_adm) +
      row("Tipo", info.tipo_inmueble) + row("Barrio", info.barrio) + row("Dirección", info.dir_full) +
      row("Área privada", (info.area_priv || "-") + " m²") + row("Área construida", (info.area_cons || "-") + " m²") + row("Hab / Baños", (info.habs || "-") + " / " + (info.banos || "-")) +
      "</section>" +
      '<section><h3>Propietario</h3>' +
      row("Nombre", info.prop_nombre) + row("Email", info.prop_email) + row("Celular", info.prop_cel) +
      "</section>" +
      '<section><h3>Gestión de llaves</h3>' +
      row("Ubicación", info.llaves_ubi) + row("En dónde", info.llaves_donde) + row("Contacto", info.llaves_contacto) + row("Teléfono", info.llaves_tel) +
      "</section>" +
      "</div>"
    );
  }

  function signDetailMarkup(row) {
    row = row || {};
    var maps = row.maps_url ? '<a class="commercial-control-btn commercial-control-btn--primary" target="_blank" rel="noopener" href="' + escapeHtml(row.maps_url) + '">Ver en Google Maps</a>' : "";
    var property = row.codigo ? '<button type="button" class="commercial-control-btn" data-commercial-property-detail="' + escapeHtml(row.codigo) + '" data-property-origin="avisos">Ficha del inmueble</button>' : "";
    var stateClass = /venc|atras/i.test(row.estado || "") ? "danger" : (/alert/i.test(row.estado || "") ? "warning" : "success");
    function rowItem(label, value) {
      return "<div><span>" + escapeHtml(label) + "</span><strong>" + escapeHtml(value || "-") + "</strong></div>";
    }
    return (
      '<header class="commercial-property-modal-head commercial-sign-modal-head"><span>Detalle del aviso</span><h2>Inmueble ' + escapeHtml(row.codigo || "") + "</h2></header>" +
      '<section class="commercial-sign-detail-summary commercial-sign-detail-summary--' + stateClass + '">' +
      '<div><span>Estado actual</span><strong>' + escapeHtml(row.estado || "-") + '</strong></div>' +
      '<p>' + escapeHtml((row.dias || 0) + " de " + (row.max || 0) + " días · " + (row.origen || "fecha base") + (row.fecha ? " · " + row.fecha : "")) + '</p>' +
      '</section>' +
      '<div class="commercial-sign-detail-grid">' +
      rowItem("Funcionario", row.funcionario) +
      rowItem("Celular funcionario", row.celular_funcionario) +
      rowItem("Tipo", row.tipo) +
      rowItem("Gestión", row.gestion) +
      rowItem("Fecha base", row.fecha) +
      rowItem("Barrio", row.barrio) +
      rowItem("Ruta", row.ruta) +
      rowItem("Dirección", row.direccion) +
      rowItem("Punto de referencia", row.punto_referencia) +
      "</div>" +
      (maps || property ? '<footer class="commercial-control-actions">' + maps + property + "</footer>" : "")
    );
  }

  // Los filtros de Actualizaciones y Avisos quedan en la dirección: Actualizar, Despublicar y demás acciones recargan
  // la pestaña (o la página) y así vuelven con los mismos filtros, que el servidor marca en el formulario.
  function syncControlFiltersUrl(form) {
    if (!form || !window.history || typeof window.history.replaceState !== "function") return;
    var url;
    try { url = new URL(window.location.href); } catch (_e) { return; }
    Array.prototype.forEach.call(form.elements, function (field) {
      if (!field.name || field.disabled || field.type === "submit" || field.type === "button") return;
      var value = String(field.value || "").trim();
      if (value) url.searchParams.set(field.name, value);
      else url.searchParams.delete(field.name);
    });
    url.searchParams.delete("page");
    if (url.href !== window.location.href) window.history.replaceState(window.history.state, "", url.href);
  }

  function loadPropertyUpdates() {
    var form = root.querySelector("[data-commercial-property-control]");
    var rows = root.querySelector("[data-commercial-property-rows]");
    var total = root.querySelector("[data-commercial-property-total]");
    var stats = root.querySelector("[data-commercial-property-stats]");
    if (!form || !rows) return;
    syncControlFiltersUrl(form);
    rows.innerHTML = '<tr><td colspan="6" class="py-8 text-center text-secondary font-body-sm">Cargando inmuebles…</td></tr>';
    request("commercial_property_updates", new FormData(form))
      .then(function (response) {
        rows.innerHTML = response.html || "";
        if (total) total.textContent = (response.total || 0) + " inmuebles";
        if (stats) {
          var s = response.stats || {};
          stats.textContent = "Al día: " + (s.ok || 0) + " · Alerta: " + (s.alerta || 0) + " · Vencidos: " + (s.vencido || 0);
        }
      })
      .catch(function (error) {
        rows.innerHTML = '<tr><td colspan="6" class="py-8 text-center text-error font-body-sm">' + escapeHtml(error.message) + "</td></tr>";
      });
  }

  function loadSignsControl() {
    var form = root.querySelector("[data-commercial-sign-control]");
    var rows = root.querySelector("[data-commercial-sign-rows]");
    var total = root.querySelector("[data-commercial-sign-total]");
    if (!form || !rows) return;
    syncControlFiltersUrl(form);
    var data = new FormData(form);
    data.set("mode", form.getAttribute("data-mode") || "maintenance");
    rows.innerHTML = '<div class="py-8 text-center text-secondary font-body-sm">Cargando avisos…</div>';
    request("commercial_signs_control", data)
      .then(function (response) {
        rows.innerHTML = response.html || "";
        if (total) total.textContent = (response.total || 0) + " avisos";
      })
      .catch(function (error) {
        rows.innerHTML = '<div class="py-8 text-center text-error font-body-sm">' + escapeHtml(error.message) + "</div>";
      });
  }

  function initHomeControls() {
    var homeControls = root.querySelector("[data-commercial-home-controls]");
    if (!homeControls) return;
    var updatesPanel = homeControlPanel("updates");
    var signsPanel = homeControlPanel("signs");
    var tab = activeTab();
    if (updatesPanel && (updatesPanel.classList.contains("active") || !signsPanel || tab === "actualizaciones")) {
      updatesPanel.classList.add("active");
      loadPropertyUpdates();
    }
    if (signsPanel && (signsPanel.classList.contains("active") || !updatesPanel || tab === "avisos")) {
      signsPanel.classList.add("active");
      loadSignsControl();
    }
  }

  function analyzeCase(button) {
    if (!caseContent) return;
    var ticketPk = button.getAttribute("data-ticket-pk") || currentCasePk || "";
    if (!ticketPk) return;
    if (button.disabled) return;
    // Se guarda el contenido tal cual (ícono + texto) para devolverlo igual; con textContent se colaba "auto_awesome".
    var originalHtml = button.innerHTML;
    button.disabled = true;
    button.innerHTML = '<span class="material-symbols-outlined text-[16px] animate-spin" aria-hidden="true">progress_activity</span><span>Analizando…</span>';
    setAnalysisModal(true, assistantLoadingMarkup());
    var stopWait = startAssistantWait();
    // La IA responde dentro de la solicitud: si el servidor o la red se quedan colgados, se corta a los 110 s con aviso.
    var controller = typeof AbortController === "function" ? new AbortController() : null;
    var timer = controller ? window.setTimeout(function () { controller.abort(); }, 110000) : 0;
    request("commercial_ticket_analyze", { ticket_pk: ticketPk }, controller ? controller.signal : undefined)
      .then(function (response) {
        updateAnalysisList(response.analyses || []);
        setAnalysisModal(true, assistantAnalysisMarkup(response.analysis || {}));
        notify("success", response.message || "Análisis guardado.");
      })
      .catch(function (error) {
        var message = assistantErrorMessage(error);
        setAnalysisModal(true, assistantErrorMarkup(message));
        notify("error", message);
      })
      .finally(function () {
        if (timer) window.clearTimeout(timer);
        stopWait();
        if (document.contains(button)) {
          button.disabled = false;
          button.innerHTML = originalHtml;
        }
      });
  }

  function assistantSuggestedText(button) {
    var suggested = button.closest(".commercial-assistant-suggested") || button.closest("[data-purpose='suggested-message-card']");
    if (!suggested) return "";
    var block = suggested.querySelector("blockquote") || suggested.querySelector("p");
    return block ? block.textContent.trim() : "";
  }

  function useAssistantMessage(button) {
    if (!caseContent) return;
    var text = assistantSuggestedText(button);
    if (!text) return;
    var replyButton = caseContent.querySelector('[data-commercial-open-workflow="reply"]');
    var replyForm = caseContent.querySelector('[data-commercial-workflow-form="reply"]');
    if (!replyButton || !replyForm) {
      notify("error", "No tienes disponible la acción Responder para esta tarea.");
      return;
    }
    openWorkflow(replyButton);
    var textarea = replyForm.querySelector('textarea[name="respuesta"]');
    if (textarea) {
      textarea.value = text;
      textarea.dispatchEvent(new Event("input", { bubbles: true }));
      textarea.focus({ preventScroll: true });
    }
    setAnalysisModal(false);
    notify("success", "Mensaje sugerido cargado en Responder.");
  }

  function insertTextAtCursor(textarea, textToInsert) {
    if (!textarea) return;
    textarea.focus();
    var start = textarea.selectionStart;
    var end = textarea.selectionEnd;
    var value = textarea.value || "";
    if (typeof start === "number" && typeof end === "number") {
      var before = value.substring(0, start);
      var after = value.substring(end);
      var leadingSep = (before.length > 0 && !/\s$/.test(before)) ? " " : "";
      var trailingSep = (after.length > 0 && !/^\s/.test(after)) ? " " : "";
      var fullInsert = leadingSep + textToInsert + trailingSep;
      textarea.value = before + fullInsert + after;
      var newPos = start + fullInsert.length;
      textarea.setSelectionRange(newPos, newPos);
    } else {
      textarea.value += (textarea.value ? " " : "") + textToInsert;
    }
    textarea.dispatchEvent(new Event("input", { bubbles: true }));
  }

  function deleteAnalysis(button) {
    var ticketPk = button.getAttribute("data-ticket-pk") || currentCasePk || "";
    var analysisId = button.getAttribute("data-analysis-id") || "";
    if (!ticketPk || !analysisId) return;
    confirmAnalysisDelete().then(function (confirmed) {
      if (!confirmed) return;
      button.disabled = true;
      request("commercial_ticket_analysis_delete", { ticket_pk: ticketPk, analysis_id: analysisId })
        .then(function (response) {
          updateAnalysisList(response.analyses || []);
          setAnalysisModal(false);
          notify("success", response.message || "Análisis eliminado.");
        })
        .catch(function (error) {
          notify("error", error.message);
        })
        .finally(function () {
          if (document.contains(button)) button.disabled = false;
        });
    });
  }

  // origin "cotizacion": desde el buscador de la cotización (CommercialApiController::canOpenPropertyFromQuote).
  function openPropertyDetail(propCode, ticketPk, studyId, origin) {
    if (!propCode) return;
    var propModal = document.getElementById("commercial-property-detail-modal");
    var propContainer = propModal && propModal.querySelector("[data-commercial-property-detail-container]");
    if (propModal && propContainer) {
      propContainer.innerHTML = '<div class="flex items-center justify-center py-28 text-secondary gap-3"><span class="w-3 h-3 rounded-full bg-[#1E3C76] animate-ping"></span><p class="font-body-md text-sm font-medium">Cargando información del inmueble…</p></div>';
      setStandaloneModal(propModal, true);
      var turn = ++propertyDetailTurn;
      request("commercial_property_detail", { codigo: propCode, ticket_pk: ticketPk || "", study_id: studyId || "", origen: origin || "" })
        .then(function (res) {
          if (turn !== propertyDetailTurn) return;
          if (res && res.pedido !== undefined && String(res.pedido) !== String(propCode).trim()) throw new Error("La respuesta no es del inmueble #" + propCode + ". Vuelve a abrirlo.");
          if (res && res.html) {
            propContainer.innerHTML = res.html;
          }
        })
        .catch(function (err) {
          if (turn !== propertyDetailTurn) return;
          notify("error", (err && err.message) || "Error al cargar la ficha del inmueble.");
          setStandaloneModal(propModal, false);
        });
    }
  }

  root.addEventListener("click", function (event) {
    var tab = event.target.closest("[data-commercial-tab]");
    var filterLink = event.target.closest("[data-commercial-filter-link]");
    var globalClear = event.target.closest("[data-commercial-global-clear]");
    var openButton = event.target.closest("[data-commercial-open-case]");
    var openAdvisory = event.target.closest("[data-commercial-open-advisory]");
    var controlTab = event.target.closest("[data-commercial-home-control-tab]");
    var signTab = event.target.closest("[data-commercial-sign-tab]");
    var controlClear = event.target.closest("[data-commercial-control-clear]");
    var propertyInfo = event.target.closest("[data-commercial-property-info]");
    var signDetail = event.target.closest("[data-commercial-sign-detail]");
    var closeProperty = event.target.closest("[data-commercial-close-property]");
    var closeSignDetail = event.target.closest("[data-commercial-close-sign-detail]");
    var copyTable = event.target.closest("[data-commercial-copy-table]");
    if (event.target && event.target.matches && event.target.matches("#commercial-property-modal")) {
      setStandaloneModal(event.target, false);
      return;
    }
    if (event.target && event.target.matches && event.target.matches("#commercial-sign-detail-modal")) {
      setStandaloneModal(event.target, false);
      return;
    }
    if (event.target && event.target.matches && event.target.matches("#commercial-property-detail-modal")) {
      setStandaloneModal(event.target, false);
      return;
    }
    if (controlTab) {
      event.preventDefault();
      var panelName = controlTab.getAttribute("data-commercial-home-control-tab") || "updates";
      root.querySelectorAll("[data-commercial-home-control-tab]").forEach(function (button) { button.classList.toggle("active", button === controlTab); });
      root.querySelectorAll("[data-commercial-home-control-panel]").forEach(function (panel) { panel.classList.toggle("active", panel.getAttribute("data-commercial-home-control-panel") === panelName); });
      if (panelName === "updates") loadPropertyUpdates();
      if (panelName === "signs") loadSignsControl();
      return;
    }
    if (signTab) {
      event.preventDefault();
      var mode = signTab.getAttribute("data-commercial-sign-tab") || "maintenance";
      var activeClasses = ["bg-inverse-surface", "text-on-secondary", "shadow-sm"];
      var inactiveClasses = ["bg-surface-container", "hover:bg-surface-container-high", "text-on-surface"];
      root.querySelectorAll("[data-commercial-sign-tab]").forEach(function (button) {
        var isCurrent = button === signTab;
        button.classList.toggle("active", isCurrent);
        activeClasses.forEach(function (cls) { button.classList.toggle(cls, isCurrent); });
        inactiveClasses.forEach(function (cls) { button.classList.toggle(cls, !isCurrent); });
      });
      var signForm = root.querySelector("[data-commercial-sign-control]");
      if (signForm) signForm.setAttribute("data-mode", mode);
      loadSignsControl();
      return;
    }
    if (controlClear) {
      event.preventDefault();
      var controlForm = controlClear.closest("form");
      if (controlForm) {
        Array.prototype.forEach.call(controlForm.elements, function (field) {
          if (!field.name) return;
          if (field.tagName === "SELECT") field.selectedIndex = 0;
          else if (field.type !== "hidden") field.value = "";
        });
        if (controlForm.matches("[data-commercial-property-control]")) loadPropertyUpdates();
        if (controlForm.matches("[data-commercial-sign-control]")) loadSignsControl();
      }
      return;
    }
    if (propertyInfo) {
      event.preventDefault();
      var propertyModal = document.getElementById("commercial-property-modal");
      var propertyContent = propertyModal && propertyModal.querySelector("[data-commercial-property-modal-content]");
      if (propertyContent) propertyContent.innerHTML = propertyInfoMarkup(safeJsonFromAttr(propertyInfo, "data-commercial-property-info"));
      setStandaloneModal(propertyModal, true);
      return;
    }
    if (signDetail) {
      event.preventDefault();
      var signModal = document.getElementById("commercial-sign-detail-modal");
      var signContent = signModal && signModal.querySelector("[data-commercial-sign-detail-content]");
      if (signContent) signContent.innerHTML = signDetailMarkup(safeJsonFromAttr(signDetail, "data-commercial-sign-detail"));
      setStandaloneModal(signModal, true);
      return;
    }
    if (closeProperty) {
      event.preventDefault();
      setStandaloneModal(document.getElementById("commercial-property-modal"), false);
      return;
    }
    if (closeSignDetail) {
      event.preventDefault();
      setStandaloneModal(document.getElementById("commercial-sign-detail-modal"), false);
      return;
    }
    var propertyDetailBtn = event.target.closest("[data-commercial-property-detail]");
    if (propertyDetailBtn) {
      event.preventDefault();
      var propCode = propertyDetailBtn.getAttribute("data-commercial-property-detail") || "";
      openPropertyDetail(propCode, propertyDetailBtn.getAttribute("data-ticket-pk") || "", propertyDetailBtn.getAttribute("data-study-id") || "", propertyDetailBtn.getAttribute("data-property-origin") || "");
      return;
    }
    var closePropDetail = event.target.closest("[data-commercial-close-property-detail]");
    if (closePropDetail) {
      event.preventDefault();
      setStandaloneModal(document.getElementById("commercial-property-detail-modal"), false);
      return;
    }
    var videoPoster = event.target.closest("[data-sicv-video-open]");
    if (videoPoster) {
      event.preventDefault();
      var embedUrl = videoPoster.getAttribute("data-embed") || "";
      var videoFrame = videoPoster.closest(".sicv-video__frame");
      if (embedUrl && videoFrame) {
        var vIframe = document.createElement("iframe");
        vIframe.src = embedUrl;
        vIframe.title = "Video del inmueble";
        vIframe.className = "w-full h-full border-0 rounded-2xl";
        vIframe.allow = "accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share";
        vIframe.allowFullscreen = true;
        videoFrame.replaceChildren(vIframe);
        vIframe.focus();
      }
      return;
    }
    var historyBtn = event.target.closest("[data-commercial-property-history]");
    if (historyBtn) {
      event.preventDefault();
      openPropertyHistory(historyBtn.getAttribute("data-commercial-property-history") || "");
      return;
    }
    if (event.target.closest("[data-commercial-close-property-history]") || (event.target.matches && event.target.matches("#commercial-property-history-modal"))) {
      event.preventDefault();
      setStandaloneModal(document.getElementById("commercial-property-history-modal"), false);
      return;
    }
    var historyPdfBtn = event.target.closest("[data-commercial-property-history-pdf]");
    if (historyPdfBtn) {
      event.preventDefault();
      downloadPropertyHistoryPdf(historyPdfBtn);
      return;
    }
    var transferBtn = event.target.closest("[data-commercial-property-transfer]");
    if (transferBtn) {
      event.preventDefault();
      openPropertyTransferPopup(transferBtn);
      return;
    }
    var discardBtn = event.target.closest("[data-commercial-property-discard]");
    if (discardBtn) {
      event.preventDefault();
      discardAdvanceCode(discardBtn);
      return;
    }
    var advanceBtn = event.target.closest("[data-commercial-property-advance]");
    if (advanceBtn && caseModal) {
      event.preventDefault();
      openAdvanceTaskForm(advanceBtn);
      return;
    }
    var operationBtn = event.target.closest("[data-commercial-property-operation]");
    if (operationBtn && caseModal) {
      event.preventDefault();
      // Desde un popup del Inicio (inmuebles sin avalúo): el formulario se abre en la ventana de tareas, encima, y al
      // cerrarlo vuelve el popup.
      var fromAdvisory = operationBtn.closest("[data-commercial-advisory-modal]");
      if (fromAdvisory) {
        showAdvisoryModal(false, fromAdvisory, false);
        reopenAdvisoryKey = fromAdvisory.getAttribute("data-commercial-advisory-modal") || "";
      }
      openPropertyOperation(operationBtn.getAttribute("data-commercial-property-operation"), operationBtn.getAttribute("data-property-code"), operationBtn);
      return;
    }
    // Enlaces "Actualizar" del calendario (PropertyUpdateState::updateUrl): dentro del panel abren el formulario aquí
    // mismo, sin otra pestaña. Los que piden otra pestaña (data-scm-new-tab, p. ej. desde una cotización) se respetan.
    var updateLink = event.target.closest('a[href*="actualizar_inmueble="]');
    if (updateLink && caseModal && !updateLink.hasAttribute("data-scm-new-tab") && !event.ctrlKey && !event.metaKey && !event.shiftKey) {
      var updateCode = "";
      try { updateCode = new URL(updateLink.href, window.location.href).searchParams.get("actualizar_inmueble") || ""; } catch (_e) {}
      if (/^[1-9][0-9]{0,17}$/.test(updateCode)) {
        event.preventDefault();
        openPropertyOperation("actualizar", updateCode, updateLink);
        return;
      }
    }
    var unpublishBtn = event.target.closest("[data-commercial-property-unpublish]");
    if (unpublishBtn) {
      event.preventDefault();
      openPropertyUnpublish(unpublishBtn);
      return;
    }
    var statusBtn = event.target.closest("[data-commercial-property-status]");
    if (statusBtn) {
      event.preventDefault();
      openPropertyStatusPopup(statusBtn);
      return;
    }
    var highlightBtn = event.target.closest("[data-commercial-highlight-open]");
    if (highlightBtn) {
      event.preventDefault();
      openHighlightDialog(highlightBtn);
      return;
    }
    var releaseBtn = event.target.closest("[data-commercial-release-highlight]");
    if (releaseBtn) {
      event.preventDefault();
      openReleaseDialog(releaseBtn);
      return;
    }
    var highlightAgent = event.target.closest("[data-highlight-agent-run]");
    if (highlightAgent) {
      event.preventDefault();
      openHighlightAgent(highlightAgent);
      return;
    }
    var highlightRemoved = event.target.closest("[data-highlight-removed]");
    if (highlightRemoved) { event.preventDefault(); openHighlightRemoved(highlightRemoved); return; }
    var highlightCompare = event.target.closest("[data-highlight-portal-compare]");
    if (highlightCompare) { event.preventDefault(); openHighlightCompare(highlightCompare); return; }
    var highlightBulk = event.target.closest("[data-highlight-bulk-complete]");
    if (highlightBulk) { event.preventDefault(); openHighlightBulk(highlightBulk); return; }
    var highlightAdmin = event.target.closest("[data-highlight-admin-complete], [data-highlight-admin-quotas], [data-highlight-admin-premium], [data-highlight-admin-reports]");
    if (highlightAdmin) {
      event.preventDefault();
      if (highlightAdmin.hasAttribute("data-highlight-admin-complete")) openHighlightComplete(highlightAdmin);
      else if (highlightAdmin.hasAttribute("data-highlight-admin-quotas")) openHighlightQuotas(highlightAdmin);
      else if (highlightAdmin.hasAttribute("data-highlight-admin-premium")) openHighlightPremium(highlightAdmin);
      else openHighlightReports(highlightAdmin);
      return;
    }

    var cancelReqBtn = event.target.closest("[data-commercial-cancel-highlight-request]");
    if (cancelReqBtn) {
      event.preventDefault();
      var reqId = cancelReqBtn.getAttribute("data-commercial-cancel-highlight-request") || "";
      if (!reqId) return;
      var confirmCancel = function () {
        request("commercial_highlight_cancel_request", { request_id: reqId })
          .then(function (res) {
            notify("success", (res && res.message) || "Solicitud cancelada exitosamente.");
            window.location.reload();
          })
          .catch(function (err) {
            notify("error", (err && err.message) || "Error al cancelar la solicitud.");
          });
      };
      if (window.Swal) {
        Swal.fire({
          title: "¿Cancelar solicitud?",
          text: "La solicitud de destacado será eliminada.",
          icon: "warning",
          showCancelButton: true,
          confirmButtonText: "Sí, cancelar",
          cancelButtonText: "Volver",
          confirmButtonColor: "#ef4444"
        }).then(function (result) {
          if (result.isConfirmed) confirmCancel();
        });
      } else if (confirm("¿Deseas cancelar esta solicitud de destacado?")) {
        confirmCancel();
      }
      return;
    }

    var galleryThumb = event.target.closest("[data-commercial-gallery-thumb]");
    if (galleryThumb) {
      event.preventDefault();
      var thumbSrc = galleryThumb.getAttribute("data-commercial-gallery-thumb");
      var gallerySec = galleryThumb.closest("[data-commercial-property-gallery]");
      var featuredImg = gallerySec && gallerySec.querySelector("[data-commercial-gallery-featured]");
      if (featuredImg && thumbSrc) {
        featuredImg.src = thumbSrc;
        gallerySec.querySelectorAll("[data-commercial-gallery-thumb]").forEach(function (btn) {
          var isCurrent = btn === galleryThumb;
          btn.classList.toggle("border-primary", isCurrent);
          btn.classList.toggle("ring-2", isCurrent);
          btn.classList.toggle("ring-primary/30", isCurrent);
          btn.classList.toggle("border-transparent", !isCurrent);
          btn.classList.toggle("opacity-75", !isCurrent);
        });
      }
      return;
    }
    if (copyTable) {
      event.preventDefault();
      var table = document.getElementById(copyTable.getAttribute("data-commercial-copy-table") || "");
      if (table && navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(table.innerText || "").then(function () { notify("success", "Tabla copiada."); });
      }
      return;
    }
    var bellBtn = event.target.closest("#btn-notifications-bell");
    if (bellBtn) {
      event.preventDefault();
      var notifDropdown = document.getElementById("scm-notifications-dropdown");
      if (notifDropdown) {
        var isHidden = notifDropdown.classList.contains("hidden");
        notifDropdown.classList.toggle("hidden", !isHidden);
        bellBtn.setAttribute("aria-expanded", isHidden ? "true" : "false");
      }
      return;
    }

    var closeNotifBtn = event.target.closest("[data-commercial-close-notifications]");
    if (closeNotifBtn) {
      event.preventDefault();
      var notifDropdown = document.getElementById("scm-notifications-dropdown");
      if (notifDropdown) {
        notifDropdown.classList.add("hidden");
        var bell = document.getElementById("btn-notifications-bell");
        if (bell) bell.setAttribute("aria-expanded", "false");
      }
      return;
    }

    var ddTrigger = event.target.closest("[data-commercial-dropdown-trigger]");
    if (ddTrigger) {
      event.preventDefault();
      var ddContainer = ddTrigger.closest("[data-commercial-dropdown]");
      var ddKey = ddTrigger.getAttribute("data-commercial-dropdown-trigger") || (ddContainer && ddContainer.getAttribute("data-commercial-dropdown")) || "";
      var ddMenu = ddContainer ? ddContainer.querySelector("[data-commercial-dropdown-menu]") : root.querySelector('[data-commercial-dropdown-menu="' + ddKey + '"]');
      if (ddMenu) {
        var isOpen = ddMenu.classList.contains("is-open");
        root.querySelectorAll("[data-commercial-dropdown-menu].is-open").forEach(function (m) {
          if (m !== ddMenu) m.classList.remove("is-open");
        });
        root.querySelectorAll("[data-commercial-dropdown].is-open").forEach(function (d) {
          if (d !== ddContainer) d.classList.remove("is-open");
        });
        root.querySelectorAll("[data-commercial-subflyout].is-open, [data-commercial-subgroup].is-open").forEach(function (sf) {
          sf.classList.remove("is-open");
        });
        ddMenu.classList.toggle("is-open", !isOpen);
        if (ddContainer) ddContainer.classList.toggle("is-open", !isOpen);
        ddTrigger.setAttribute("aria-expanded", !isOpen ? "true" : "false");
      }
      return;
    }

    var subTrigger = event.target.closest("[data-commercial-subflyout-trigger]") || event.target.closest("[data-commercial-subgroup]");
    if (subTrigger && !event.target.closest("a")) {
      var subGroup = subTrigger.closest("[data-commercial-subgroup]");
      var flyout = subGroup ? subGroup.querySelector("[data-commercial-subflyout]") : null;
      if (flyout) {
        event.preventDefault();
        event.stopPropagation();
        var isSubOpen = flyout.classList.contains("is-open");
        var parentMenu = subGroup.closest("[data-commercial-dropdown-menu]");
        if (parentMenu) {
          parentMenu.querySelectorAll("[data-commercial-subflyout].is-open").forEach(function (f) {
            if (f !== flyout) f.classList.remove("is-open");
          });
          parentMenu.querySelectorAll("[data-commercial-subgroup].is-open").forEach(function (sg) {
            if (sg !== subGroup) sg.classList.remove("is-open");
          });
        }
        flyout.classList.toggle("is-open", !isSubOpen);
        subGroup.classList.toggle("is-open", !isSubOpen);
        return;
      }
    }

    if (tab) {
      event.preventDefault();
      var notifDropdown = document.getElementById("scm-notifications-dropdown");
      if (notifDropdown) notifDropdown.classList.add("hidden");
      root.querySelectorAll("[data-commercial-dropdown-menu].is-open, [data-commercial-dropdown].is-open, [data-commercial-subflyout].is-open, [data-commercial-subgroup].is-open").forEach(function (m) {
        m.classList.remove("is-open");
      });
      root.querySelectorAll("[data-commercial-dropdown-trigger]").forEach(function (btn) {
        btn.setAttribute("aria-expanded", "false");
      });
      // Paginación y limpiar filtros dentro del listado de inmuebles: también con loader.
      loadTickets(tab.href, { focus: true, loader: tab.closest("[data-commercial-properties-panel]") ? PROPERTIES_LOADER : null });
      return;
    }
    if (filterLink) {
      event.preventDefault();
      if (filterLink.closest("[data-commercial-advisory-modal]")) showAdvisoryModal(false);
      var rawHref = filterLink.getAttribute("href") || "";
      if (rawHref.charAt(0) === "#") {
        var target = document.querySelector(rawHref);
        if (rawHref === "#commercial-signs-panel") {
          var signsTab = root.querySelector('[data-commercial-home-control-tab="signs"]');
          if (signsTab) signsTab.click();
        } else if (rawHref === "#commercial-property-updates-panel") {
          var updatesTab = root.querySelector('[data-commercial-home-control-tab="updates"]');
          if (updatesTab) updatesTab.click();
        }
        target = document.querySelector(rawHref);
        if (target) target.scrollIntoView({ behavior: "smooth", block: "start" });
        return;
      }
      loadTickets(filterLink.href, { focus: false, loader: filterLink.closest("[data-commercial-properties-panel]") ? PROPERTIES_LOADER : null });
      return;
    }
    if (globalClear) {
      event.preventDefault();
      loadTickets(globalClear.href, { focus: false });
      return;
    }
    if (openButton) {
      event.preventDefault();
      var notifDropdown = document.getElementById("scm-notifications-dropdown");
      if (notifDropdown) notifDropdown.classList.add("hidden");
      openCase(openButton);
      return;
    }
    if (openAdvisory) {
      event.preventDefault();
      showAdvisoryModal(true, openAdvisory);
    }
  });

  document.addEventListener("click", function (event) {
    if (!event.target.closest('[data-commercial-dropdown="notifications"]')) {
      var notifDropdown = document.getElementById("scm-notifications-dropdown");
      if (notifDropdown && !notifDropdown.classList.contains("hidden")) {
        notifDropdown.classList.add("hidden");
        var bell = document.getElementById("btn-notifications-bell");
        if (bell) bell.setAttribute("aria-expanded", "false");
      }
    }
    if (!event.target.closest("[data-commercial-dropdown]")) {
      root.querySelectorAll("[data-commercial-dropdown-menu].is-open, [data-commercial-dropdown].is-open, [data-commercial-subflyout].is-open, [data-commercial-subgroup].is-open").forEach(function (m) {
        m.classList.remove("is-open");
      });
      root.querySelectorAll("[data-commercial-dropdown-trigger]").forEach(function (btn) {
        btn.setAttribute("aria-expanded", "false");
      });
    }
  });

  root.addEventListener("submit", function (event) {
    var propertyControlForm = event.target.closest("[data-commercial-property-control]");
    if (propertyControlForm) {
      event.preventDefault();
      loadPropertyUpdates();
      return;
    }
    var signControlForm = event.target.closest("[data-commercial-sign-control]");
    if (signControlForm) {
      event.preventDefault();
      loadSignsControl();
      return;
    }
    var globalForm = event.target.closest("[data-commercial-global-filter-form]");
    if (globalForm) {
      event.preventDefault();
      var globalUrl = normalizedUrl(globalForm.action);
      var currentTab = (globalForm.querySelector('[name="tab"]') || {}).value || activeTab();
      globalUrl.searchParams.set("tab", currentTab === "calendario" ? "abiertos" : currentTab);
      new FormData(globalForm).forEach(function (value, key) {
        if (key === "tab") return;
        if (String(value).trim() === "") globalUrl.searchParams.delete(key);
        else globalUrl.searchParams.set(key, String(value));
      });
      globalUrl.searchParams.delete("estado");
      globalUrl.searchParams.delete("page");
      loadTickets(globalUrl.href, { focus: false });
      return;
    }
    var propertiesFilterForm = event.target.closest("[data-commercial-properties-filter-form]");
    if (propertiesFilterForm) {
      event.preventDefault();
      var propUrl = normalizedUrl(propertiesFilterForm.action);
      propUrl.searchParams.set("tab", "inmuebles");
      new FormData(propertiesFilterForm).forEach(function (value, key) {
        if (key === "tab") return;
        if (String(value).trim() === "") propUrl.searchParams.delete(key);
        else propUrl.searchParams.set(key, String(value));
      });
      propUrl.searchParams.delete("page");
      loadTickets(propUrl.href, { focus: false, loader: PROPERTIES_LOADER });
      return;
    }
    var filterForm = event.target.closest("[data-commercial-filter-form]");
    if (!filterForm) return;
    event.preventDefault();
    var url = normalizedUrl(filterForm.action);
    new FormData(filterForm).forEach(function (value, key) {
      if (String(value).trim() === "") url.searchParams.delete(key);
      else url.searchParams.set(key, String(value));
    });
    url.searchParams.delete("page");
    loadTickets(url.href, { focus: false });
  });

  root.addEventListener("change", function (event) {
    // Ordenar (barra de la tabla de tareas): recarga el listado al elegir.
    var sortForm = event.target.closest("[data-commercial-sort-form]");
    if (sortForm && event.target.matches('select[name="orden"]')) {
      sortForm.requestSubmit();
      return;
    }
    var form = event.target.closest("[data-commercial-global-filter-form]");
    if (form && event.target.matches('select[name="id_empleado"]')) {
      form.requestSubmit();
    }
    var propForm = event.target.closest("[data-commercial-properties-filter-form]");
    if (propForm && event.target.tagName === "SELECT") {
      propForm.requestSubmit();
    }
  });

  if (caseModal) {
    caseModal.addEventListener("click", function (event) {
      if (event.target && event.target.matches && event.target.matches("[data-commercial-analysis-modal]")) {
        setAnalysisModal(false);
        return;
      }
      // Un clic en el fondo nunca cierra la tarea (ni sus acciones): se sale con la X o con Volver a la tarea.
      if (event.target === caseModal) return;
      if (event.target.closest("[data-commercial-close-case]")) {
        leaveEntryForm(function () { showCaseModal(false); });
        return;
      }
      if (handleTimelineClick(event)) return;
      var workflowButton = event.target.closest("[data-commercial-open-workflow]");
      var taskFormButton = event.target.closest("[data-commercial-task-form]");
      if (taskFormButton) { loadTaskForm(taskFormButton); return; }
      var reserveButton = event.target.closest("[data-commercial-reserve-code]");
      if (reserveButton) { reserveAdvanceCode(reserveButton); return; }
      // Formulario abierto desde el listado de Inmuebles: al cerrarlo, si se guardó algo, se recarga el listado.
      if (event.target.closest("[data-commercial-close-property-form]")) {
        leaveEntryForm(function () {
          var entry = caseContent && caseContent.querySelector("[data-commercial-property-entry]");
          var changed = !!(entry && entry._operationSaved);
          showCaseModal(false);
          if (changed) window.location.reload();
        });
        return;
      }
      var returnToCase = event.target.closest("[data-commercial-return-case]");
      if (returnToCase) { leaveEntryForm(function () { loadCase(returnToCase.getAttribute("data-commercial-return-case"), false); }); return; }
      if (workflowButton) {
        openWorkflow(workflowButton);
        return;
      }
      // Avisos enviados: vuelve a pedir el estado de la cola sin recargar la tarea.
      var deliveriesButton = event.target.closest("[data-commercial-deliveries-refresh]");
      if (deliveriesButton) {
        event.preventDefault();
        refreshDeliveries(deliveriesButton);
        return;
      }
      var assistantButton = event.target.closest("[data-commercial-assistant]");
      if (assistantButton) {
        event.preventDefault();
        analyzeCase(assistantButton);
        return;
      }
      var openAnalysis = event.target.closest("[data-commercial-open-analysis]");
      if (openAnalysis) {
        event.preventDefault();
        setAnalysisModal(true, assistantAnalysisMarkup(parseAnalysisButton(openAnalysis)));
        return;
      }
      var deleteAnalysisButton = event.target.closest("[data-commercial-delete-analysis]");
      if (deleteAnalysisButton) {
        event.preventDefault();
        deleteAnalysis(deleteAnalysisButton);
        return;
      }
      if (event.target.closest("[data-commercial-close-assistant]")) {
        setAnalysisModal(false);
        return;
      }
      var copyAssistant = event.target.closest("[data-commercial-copy-assistant-message]");
      if (copyAssistant) {
        event.preventDefault();
        var text = assistantSuggestedText(copyAssistant);
        if (text && navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text).then(function () { notify("success", "Mensaje sugerido copiado."); });
        }
        return;
      }
      var copyGeneric = event.target.closest("[data-commercial-copy]");
      if (copyGeneric) {
        event.preventDefault();
        var copyText = copyGeneric.getAttribute("data-commercial-copy") || "";
        if (copyText && navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(copyText).then(function () { notify("success", "Copiado al portapapeles: " + copyText); });
        }
        return;
      }
      var useAssistant = event.target.closest("[data-commercial-use-assistant-message]");
      if (useAssistant) {
        event.preventDefault();
        useAssistantMessage(useAssistant);
        return;
      }
      if (event.target.closest("[data-commercial-close-workflow]")) {
        closeWorkflows();
        return;
      }
      var insertPropertyBtn = event.target.closest("[data-commercial-insert-property]");
      if (insertPropertyBtn) {
        event.preventDefault();
        var propCode = insertPropertyBtn.getAttribute("data-commercial-insert-property") || "";
        if (propCode) insertLinkInReply(insertPropertyBtn, propertyUrl(propCode));
        return;
      }
      var insertCustomPropBtn = event.target.closest("[data-commercial-insert-custom-property]");
      if (insertCustomPropBtn) {
        event.preventDefault();
        askLink("property").then(function (url) { insertLinkInReply(insertCustomPropBtn, url); });
        return;
      }
      var insertLinkBtn = event.target.closest("[data-commercial-insert-link]");
      if (insertLinkBtn) {
        event.preventDefault();
        askLink("web").then(function (url) { insertLinkInReply(insertLinkBtn, url); });
        return;
      }
      var addDocument = event.target.closest("[data-add-ticket-document]");
      if (addDocument) {
        event.preventDefault();
        var form = addDocument.closest("form");
        var docsWrap = form ? form.querySelector("[data-ticket-documents]") : null;
        if (docsWrap) docsWrap.insertAdjacentHTML("beforeend", documentRowMarkup(addDocument.getAttribute("data-document-accept") || ""));
        return;
      }
      var removeDocument = event.target.closest("[data-remove-ticket-document]");
      if (removeDocument) {
        event.preventDefault();
        var row = removeDocument.closest(".commercial-ticket-document-row, .scm-ticket-document-row");
        if (row) row.remove();
        return;
      }
      if (event.target.closest("[data-commercial-retry-case]")) loadCase(currentCasePk, false);
      // Actualizar (junto a la X): vuelve a traer la tarea sin cerrar el popup; el ícono gira hasta que llega.
      var refreshCase = event.target.closest("[data-commercial-refresh-case]");
      if (refreshCase && !refreshCase.disabled) {
        refreshCase.disabled = true;
        var refreshIcon = refreshCase.querySelector(".material-symbols-outlined");
        if (refreshIcon) refreshIcon.classList.add("animate-spin");
        loadCase(currentCasePk, true).then(function () {
          // Si la tarea no se pudo traer, el popup muestra el error con Reintentar y este botón ya no está.
          refreshCase.disabled = false;
          if (refreshIcon) refreshIcon.classList.remove("animate-spin");
        });
      }
    });
    // Marcar inmueble vendido: al elegir el inmueble, el valor arranca en su precio publicado (se corrige al real).
    caseModal.addEventListener("change", function (event) {
      var property = event.target.closest("[data-commercial-sale-property]");
      if (!property) return;
      var value = property.form && property.form.querySelector("[data-commercial-sale-value]");
      var chosen = property.options[property.selectedIndex];
      var price = Number(chosen ? chosen.getAttribute("data-sale-price") || 0 : 0);
      if (value && (value.value.trim() === "" || value.getAttribute("data-auto") === "1")) {
        value.value = price > 0 ? price.toLocaleString("es-CO") : "";
        value.setAttribute("data-auto", "1");
      }
    });
    caseModal.addEventListener("input", function (event) {
      if (event.target.matches("[data-commercial-sale-value]")) event.target.removeAttribute("data-auto");
    });
    // Guía del estado elegido bajo cada lista de estado comercial.
    caseModal.addEventListener("change", function (event) {
      var reasonBox = event.target.closest("[data-commercial-reason-box]");
      if (reasonBox && event.target.matches("select")) syncOtherReason(reasonBox);
      var select = event.target.closest("[data-commercial-status-select]");
      if (!select) return;
      var chosen = select.options[select.selectedIndex];
      var closeStatus = chosen ? chosen.getAttribute("data-commercial-close-status") : "";
      if (closeStatus) {
        openCloseFromReply(select, closeStatus);
        return;
      }
      // Tarea de venta: cerrar como Vendido se hace con Marcar inmueble vendido (registra la venta para las metas).
      var soldButton = caseContent ? caseContent.querySelector('[data-commercial-open-workflow="sold"]') : null;
      if (soldButton && select.value === "Vendido" && select.closest('[data-commercial-workflow-form="close"]')) {
        select.value = "Finalizado";
        select.dispatchEvent(new Event("change", { bubbles: true }));
        openWorkflow(soldButton);
        notify("info", "Para cerrar como Vendido, registra la venta: así cuenta en las metas.");
        return;
      }
      var box = select.parentElement;
      var help = box ? box.querySelector("[data-commercial-status-help-text]") : null;
      var option = select.options[select.selectedIndex];
      var helpName = box ? box.querySelector("[data-commercial-status-help-name]") : null;
      if (help && option) help.textContent = option.getAttribute("data-help") || "";
      if (helpName && option) helpName.textContent = option.getAttribute("data-label") || option.textContent.trim();
      // Cerrar tarea: Desistido pide un motivo de desistimiento (arriendo o venta); los demás resultados, uno de cierre.
      // La lista que no aplica queda oculta y desactivada, así no se envía ni se exige.
      var closeForm = select.closest('[data-commercial-workflow-form="close"]');
      if (closeForm) {
        var desisted = select.value === "Desistido";
        closeForm.querySelectorAll("[data-commercial-reason-for]").forEach(function (box) {
          var active = (box.getAttribute("data-commercial-reason-for") === "desistido") === desisted;
          box.hidden = !active;
          var field = box.querySelector("select");
          if (field) field.disabled = !active;
          syncOtherReason(box);
        });
      }
    });
    // «Otro» en el motivo de cierre, de desistimiento o de postergación: pide escribirlo (máximo cinco palabras; el servidor lo limpia y,
    // si es nuevo, lo agrega a la lista). Oculto y desactivado si no se eligió Otro o si su lista no aplica.
    function syncOtherReason(box) {
      var select = box.querySelector("select");
      var other = box.querySelector("[data-commercial-reason-other]");
      if (!select || !other) return;
      var input = other.querySelector("input");
      var active = !select.disabled && select.value.trim().toLowerCase() === "otro";
      other.hidden = !active;
      input.disabled = !active;
      input.required = active;
      if (active && document.activeElement === select) input.focus({ preventScroll: true });
      syncAgency(box);
    }
    // «¿Con qué inmobiliaria?» (opcional): solo con un motivo que dice que el negocio se hizo con otra («Vendió con otra
    // inmobiliaria», «Arrendó con otro»…), marcado por el servidor (data-agency) o escrito en «Otro». El patrón es el de
    // CompetitorAgencies::PATTERN, sobre el texto en minúsculas y sin tildes.
    function syncAgency(box) {
      var agency = box.querySelector("[data-commercial-reason-agency]");
      var select = box.querySelector("select");
      if (!agency || !select) return;
      var field = agency.querySelector("select");
      var option = select.options[select.selectedIndex];
      var other = box.querySelector("[data-commercial-reason-other] input");
      var written = other && !other.disabled ? other.value.normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase() : "";
      var pattern = new RegExp(agency.getAttribute("data-commercial-agency-pattern") || "$^");
      var active = !select.disabled && !!((option && option.hasAttribute("data-agency")) || (written && pattern.test(written)));
      agency.hidden = !active;
      field.disabled = !active;
    }
    caseModal.addEventListener("input", function (event) {
      var otherReason = event.target.closest("[data-commercial-reason-other]");
      if (otherReason) syncAgency(otherReason.closest("[data-commercial-reason-box]"));
      var input = event.target.closest("[data-commercial-max-words]");
      if (!input) return;
      var max = Number(input.getAttribute("data-commercial-max-words")) || 5;
      var words = input.value.trim().split(/\s+/).filter(Boolean).length;
      input.setCustomValidity(words > max ? "Escribe el motivo en máximo " + max + " palabras." : "");
    });
    caseModal.addEventListener("submit", function (event) {
      var timelineEditor = event.target.closest("[data-commercial-timeline-editor]");
      if (timelineEditor) {
        event.preventDefault();
        saveTimelineEntry(timelineEditor);
        return;
      }
      var form = event.target.closest("[data-commercial-workflow-form]");
      if (!form) return;
      event.preventDefault();
      submitWorkflow(form);
    });
  }

  document.addEventListener("paste", handlePasteEvidence);

  // Editar datos de la tarea: cambiar el responsable es un traslado y pide el motivo.
  document.addEventListener("change", function (event) {
    var employee = event.target.closest("[data-commercial-edit-employee]");
    if (!employee) return;
    var reason = employee.form && employee.form.querySelector("[data-commercial-edit-reason]");
    if (!reason) return;
    var changed = employee.value !== "" && employee.value !== (employee.getAttribute("data-current") || "");
    reason.hidden = !changed;
    var text = reason.querySelector("textarea");
    if (text) text.required = changed;
  });

  var permissionModal = document.getElementById("commercial-permissions-modal");
  var permissionOpen = document.getElementById("commercial-open-permissions");
  var permissionForm = document.getElementById("commercial-permissions-form");
  function setPermissionModal(open) {
    if (!permissionModal) return;
    permissionModal.classList.toggle("open", open);
    permissionModal.setAttribute("aria-hidden", open ? "false" : "true");
    document.body.classList.toggle("commercial-modal-open", open || !!document.querySelector(".commercial-modal.open"));
    if (open) {
      lastFocused = document.activeElement;
      var close = permissionModal.querySelector("[data-commercial-close-permissions]");
      if (close) close.focus();
    } else if (lastFocused && typeof lastFocused.focus === "function") lastFocused.focus();
  }
  if (permissionOpen) permissionOpen.addEventListener("click", function () { setPermissionModal(true); });
  if (permissionModal) {
    permissionModal.addEventListener("click", function (event) {
      if (event.target === permissionModal || event.target.closest("[data-commercial-close-permissions]")) setPermissionModal(false);
    });
  }
  // Pestañas de la configuración de accesos: muestran una sección y ocultan sus hermanas (todas siguen en el formulario).
  function showPermissionTab(tab, attribute) {
    var key = tab.getAttribute(attribute);
    tab.parentElement.querySelectorAll("[" + attribute + "]").forEach(function (button) {
      button.setAttribute("aria-selected", button === tab ? "true" : "false");
    });
    var panel = attribute === "data-perm-pane-tab" ? "data-perm-pane" : "data-perm-section";
    var owner = tab.closest("[data-cargo]");
    permissionForm.querySelectorAll("[" + panel + "]").forEach(function (section) {
      if (section.parentElement.closest("[data-cargo]") !== owner) return;
      section.hidden = section.getAttribute(panel) !== key;
    });
  }
  if (permissionForm) {
    var cargoSelect = permissionForm.querySelector("[data-commercial-permissions-cargo]");
    if (cargoSelect) {
      cargoSelect.addEventListener("change", function () {
        permissionForm.querySelectorAll("[data-cargo]").forEach(function (panel) {
          panel.hidden = panel.getAttribute("data-cargo") !== cargoSelect.value;
        });
      });
    }
    permissionForm.addEventListener("click", function (event) {
      var paneTab = event.target.closest("[data-perm-pane-tab]");
      if (paneTab) { showPermissionTab(paneTab, "data-perm-pane-tab"); return; }
      var sectionTab = event.target.closest("[data-perm-section-tab]");
      if (sectionTab) { showPermissionTab(sectionTab, "data-perm-section-tab"); return; }
      var toggle = event.target.closest("[data-commercial-permissions-toggle]");
      if (!toggle) return;
      var scope = toggle.closest("[data-perm-section]");
      if (!scope) return;
      var checked = toggle.getAttribute("data-checked") === "true";
      scope.querySelectorAll('input[type="checkbox"][name^="permissions["]').forEach(function (checkbox) {
        if (!checkbox.disabled) checkbox.checked = checked;
      });
      scope.querySelectorAll("[data-perm-subviews]").forEach(function (list) { list.classList.toggle("opacity-50", !checked); });
    });
    // Aviso: el cargo ve listas de tareas sin "Ver detalle de la tarea" (las ve pero no puede abrirlas).
    function updateTicketWarning(cargoPanel) {
      var warning = cargoPanel && cargoPanel.querySelector("[data-perm-ticket-warning]");
      if (!warning) return;
      var admin = cargoPanel.querySelector('input[name="admin_cargos[]"]');
      var views = (warning.getAttribute("data-task-views") || "").split(",");
      var seesTasks = views.some(function (view) {
        var input = cargoPanel.querySelector('[data-perm-view-input][value="' + view + '"]');
        return input && input.checked;
      });
      var detail = cargoPanel.querySelector('input[name$="[actions][]"][value="ver_ticket"]');
      warning.hidden = !!(admin && admin.checked) || !seesTasks || !!(detail && detail.checked);
    }
    // Acceso total: el cargo puede todo, así que se ven todas las pestañas y acciones marcadas (y bloqueadas).
    // Lo que tenía guardado queda en data-perm-saved: es lo que se guarda y lo que vuelve si se quita el acceso total.
    function permissionInputs(cargoPanel) {
      return cargoPanel.querySelectorAll('[data-perm-section] input[name^="permissions["]:not([type="hidden"])');
    }
    function setAdminLook(cargoPanel, on) {
      if (!cargoPanel) return;
      permissionInputs(cargoPanel).forEach(function (input) {
        if (input.value === "eliminar_notificacion") { input.checked = on; return; }
        if (on) {
          if (!input.hasAttribute("data-perm-saved")) input.setAttribute("data-perm-saved", input.checked ? "1" : "0");
          input.checked = input.type === "radio" ? input.value === "all" : true;
        } else if (input.hasAttribute("data-perm-saved")) {
          input.checked = input.getAttribute("data-perm-saved") === "1";
          input.removeAttribute("data-perm-saved");
        }
      });
      cargoPanel.querySelectorAll("[data-perm-section]").forEach(function (section) {
        section.querySelectorAll("[data-perm-view-groups], [data-perm-action-groups]").forEach(function (list) {
          list.classList.toggle("opacity-60", on);
          list.classList.toggle("pointer-events-none", on);
          list.setAttribute("aria-disabled", on ? "true" : "false");
        });
        section.querySelectorAll("[data-commercial-permissions-toggle]").forEach(function (button) { button.disabled = on; button.classList.toggle("opacity-50", on); });
      });
      cargoPanel.querySelectorAll("[data-perm-subviews]").forEach(function (list) {
        var view = list.closest("[data-perm-view]").querySelector("[data-perm-view-input]");
        list.classList.toggle("opacity-50", !(view && view.checked));
      });
      cargoPanel.querySelectorAll("[data-perm-admin-note]").forEach(function (note) { note.hidden = !on; });
    }
    // Resumen en el encabezado del cargo: cuántas pestañas y acciones tiene permitidas (o "Todo" con acceso total).
    function updatePermissionSummary(cargoPanel) {
      var summary = cargoPanel && cargoPanel.querySelector("[data-perm-summary]");
      if (!summary) return;
      var admin = cargoPanel.querySelector('input[name="admin_cargos[]"]');
      if (admin && admin.checked) { summary.textContent = "Todo permitido · acceso total"; return; }
      var views = cargoPanel.querySelectorAll("[data-perm-view-input]");
      var actions = cargoPanel.querySelectorAll('input[name$="[actions][]"]:not([disabled])');
      var count = function (list) { return Array.prototype.filter.call(list, function (input) { return input.checked; }).length; };
      summary.textContent = count(views) + " de " + views.length + " pestañas · " + count(actions) + " de " + actions.length + " acciones";
    }
    permissionForm.querySelectorAll('input[name="admin_cargos[]"]:checked').forEach(function (admin) {
      setAdminLook(admin.closest("[data-cargo]"), true);
    });
    permissionForm.querySelectorAll("[data-cargo]").forEach(updatePermissionSummary);
    permissionForm.addEventListener("click", function (event) {
      if (event.target.closest("[data-commercial-permissions-toggle]")) {
        updateTicketWarning(event.target.closest("[data-cargo]"));
        updatePermissionSummary(event.target.closest("[data-cargo]"));
      }
    });
    permissionForm.addEventListener("change", function (event) {
      updateTicketWarning(event.target.closest("[data-cargo]"));
      if (event.target.matches("[data-perm-view-input]")) {
        var subviews = event.target.closest("[data-perm-view]").querySelector("[data-perm-subviews]");
        if (subviews) subviews.classList.toggle("opacity-50", !event.target.checked);
      }
      if (event.target.matches('input[name="admin_cargos[]"]')) {
        setAdminLook(event.target.closest('[data-cargo]'), event.target.checked);
        updateTicketWarning(event.target.closest("[data-cargo]"));
      }
      var master = event.target.closest(".commercial-permission-master");
      if (master && event.target.matches('input[name="admin_cargos[]"]')) {
        master.classList.toggle("is-checked", event.target.checked);
      }
      updatePermissionSummary(event.target.closest("[data-cargo]"));
    });
    permissionForm.addEventListener("submit", function (event) {
      event.preventDefault();
      var submit = permissionForm.querySelector('button[type="submit"]');
      var message = permissionForm.querySelector("[data-commercial-permissions-message]");
      if (submit) submit.disabled = true;
      if (message) message.textContent = "Guardando configuración…";
      // Con acceso total se guarda lo que el cargo tenía debajo, no las casillas marcadas solo para mostrarlo.
      var adminPanels = Array.prototype.map.call(permissionForm.querySelectorAll('input[name="admin_cargos[]"]:checked'), function (admin) { return admin.closest("[data-cargo]"); });
      adminPanels.forEach(function (panel) { setAdminLook(panel, false); });
      var formData = new FormData(permissionForm);
      adminPanels.forEach(function (panel) { setAdminLook(panel, true); });
      request("commercial_permissions_save", formData)
        .then(function (response) {
          if (message) message.textContent = response.message || "Configuración guardada.";
          notify("success", "Permisos y cargos visibles actualizados.");
        })
        .catch(function (error) {
          if (message) message.textContent = error.message;
          notify("error", error.message);
        })
        .finally(function () { if (submit) submit.disabled = false; });
    });
  }

  root.addEventListener("click", function (event) {
    var modal = event.target.closest("[data-commercial-advisory-modal]");
    if (!modal) return;
    if (event.target === modal || event.target.closest("[data-commercial-close-advisory]")) {
      event.preventDefault();
      showAdvisoryModal(false, modal, advisoryQueueActive);
    }
  });

  document.addEventListener("keydown", function (event) {
    if (event.key !== "Escape") return;
    var modal = analysisModal();
    var guides = guidesModal();
    if (guides && guides.classList.contains("open")) setGuidesModal(false);
    else if (modal && modal.classList.contains("open")) setAnalysisModal(false);
    else if (document.getElementById("commercial-property-history-modal") && document.getElementById("commercial-property-history-modal").classList.contains("open")) setStandaloneModal(document.getElementById("commercial-property-history-modal"), false);
    // La ficha del inmueble se abre encima de la tarea y de los avisos: Escape la cierra primero.
    else if (document.getElementById("commercial-property-detail-modal") && document.getElementById("commercial-property-detail-modal").classList.contains("open")) setStandaloneModal(document.getElementById("commercial-property-detail-modal"), false);
    else if (document.getElementById("commercial-property-modal") && document.getElementById("commercial-property-modal").classList.contains("open")) setStandaloneModal(document.getElementById("commercial-property-modal"), false);
    else if (document.getElementById("commercial-sign-detail-modal") && document.getElementById("commercial-sign-detail-modal").classList.contains("open")) setStandaloneModal(document.getElementById("commercial-sign-detail-modal"), false);
    else if (document.getElementById("commercial-property-detail-modal") && document.getElementById("commercial-property-detail-modal").classList.contains("open")) setStandaloneModal(document.getElementById("commercial-property-detail-modal"), false);
    else if (caseModal && caseModal.classList.contains("open")) { if (!caseHasOpenWork()) leaveEntryForm(function () { showCaseModal(false); }); }
    else if (refreshAdvisoryModalRef() && advisoryModal.classList.contains("open")) showAdvisoryModal(false, advisoryModal, advisoryQueueActive);
    else if (permissionModal && permissionModal.classList.contains("open")) setPermissionModal(false);
    var drawer = document.getElementById("side-drawer");
    if (drawer && !drawer.classList.contains("translate-x-full")) drawer.classList.add("translate-x-full");
  });

  // Handle drawer open / close
  function openDrawer(open) {
    var drawer = document.getElementById("side-drawer");
    if (!drawer) return;
    if (open) {
      drawer.classList.remove("translate-x-full");
    } else {
      drawer.classList.add("translate-x-full");
    }
  }

  document.addEventListener("click", function (event) {
    if (event.target.closest("#btn-open-drawer") || event.target.closest("#btn-open-drawer-header")) {
      event.preventDefault();
      openDrawer(true);
      return;
    }
    var drawer = document.getElementById("side-drawer");
    if (drawer && !drawer.classList.contains("translate-x-full")) {
      if (!event.target.closest("#side-drawer") && !event.target.closest("#btn-open-drawer") && !event.target.closest("#btn-open-drawer-header") && !event.target.closest("[onclick*='side-drawer']")) {
        openDrawer(false);
      }
    }
  });

  // Export visible table to CSV
  function exportVisibleTableToCsv(filename) {
    var table = document.getElementById("commercial-tickets-table") || root.querySelector("table");
    if (!table) return;
    var rows = Array.from(table.querySelectorAll("tr"));
    var csvContent = "\uFEFF";
    rows.forEach(function (row) {
      var cols = Array.from(row.querySelectorAll("th, td"));
      if (cols.length === 0) return;
      var rowData = cols.map(function (col) {
        var text = col.innerText.replace(/(\r\n|\n|\r)/gm, " ").replace(/\s+/g, " ").trim();
        return '"' + text.replace(/"/g, '""') + '"';
      });
      csvContent += rowData.join(";") + "\r\n";
    });
    var blob = new Blob([csvContent], { type: "text/csv;charset=utf-8;" });
    var link = document.createElement("a");
    var url = URL.createObjectURL(blob);
    link.setAttribute("href", url);
    link.setAttribute("download", filename || "reporte_tareas_comerciales.csv");
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
  }

  document.addEventListener("click", function (event) {
    if (event.target.closest("#btn-export-csv") || event.target.closest("#btn-export-report")) {
      event.preventDefault();
      exportVisibleTableToCsv("reporte_tareas_" + new Date().toISOString().slice(0, 10) + ".csv");
      notify("success", "Reporte descargado correctamente en formato CSV.");
    }
  });

  loadModuleScripts(ticketsPanel);
  window.addEventListener("popstate", function () {
    var url = normalizedUrl(window.location.href);
    loadTickets(url.href, { history: false, focus: true });
  });
  if (activeTab() === "calendario" || root.querySelector("[data-scm-calendar-panel]")) {
    window.setTimeout(function () {
      setVisiblePanel("calendario");
      if (typeof window.initCalendarPanel === "function") {
        window.initCalendarPanel(root);
      }
    }, 0);
  }
  if (activeTab() === "inicio") {
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", maybeAutoOpenAdvisory);
    } else {
      window.setTimeout(maybeAutoOpenAdvisory, 50);
    }
  }
  if (root.querySelector("[data-commercial-home-controls]") || activeTab() === "actualizaciones" || activeTab() === "avisos") {
    window.setTimeout(initHomeControls, 0);
  }
  // Enlace de un aviso (?abrir_tarea=ID, StaffTaskLink::openUrl): la tarea se abre en su ventana apenas carga el panel.
  // Se quita de la dirección para que recargar o filtrar no la vuelva a abrir.
  (function openLinkedTask() {
    var url = new URL(window.location.href);
    var pk = url.searchParams.get("abrir_tarea") || "";
    if (!caseModal || !/^[1-9][0-9]{0,17}$/.test(pk)) return;
    url.searchParams.delete("abrir_tarea");
    window.history.replaceState(window.history.state, "", url.pathname + url.search + url.hash);
    currentCasePk = pk;
    lastFocused = document.activeElement;
    showCaseModal(true);
    loadCase(pk, false);
  })();
  // Enlace "Actualizar inmueble" (?actualizar_inmueble=CÓDIGO, PropertyUpdateState::updateUrl): abre el formulario
  // interno del inmueble al cargar el panel (antes iba al formulario de WordPress).
  (function openLinkedPropertyUpdate() {
    var url = new URL(window.location.href);
    var code = url.searchParams.get("actualizar_inmueble") || "";
    if (!caseModal || !/^[1-9][0-9]{0,17}$/.test(code)) return;
    url.searchParams.delete("actualizar_inmueble");
    window.history.replaceState(window.history.state, "", url.pathname + url.search + url.hash);
    openPropertyOperation("actualizar", code, document.activeElement);
  })();
})();
