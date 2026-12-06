/*
 * Agenda comercial dentro de la tarea: agendar citas vinculadas a la tarea en el calendario
 * de actividades (en la agenda del asignado), ver la semana del calendario propio o, con permiso
 * de equipo, la del asignado, y los eventos pendientes por cerrar del asignado.
 * Usa la misma API del calendario que el módulo "Calendario" (Mi calendario / equipo).
 */
(function () {
  "use strict";

  var app = document.getElementById("scm-app");
  var core = window.SCMAdminCore || {};
  if (!app) return;

  var runtime = {};
  try {
    runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}") || {};
  } catch (error) {
    runtime = {};
  }
  var config = runtime.config || {};
  var currentEmployeeId = String(config.calendar_current_employee_id || "").trim();
  // Con "Calendario del equipo" se puede leer la agenda de otro funcionario; sin él, solo la propia.
  var canSeeTeam = !!config.calendar_can_assign_others;
  var employees = Array.isArray(config.calendar_allowed_funcionarios) ? config.calendar_allowed_funcionarios : [];
  var baseUrl = String(runtime.ajaxUrl || "").replace(/\/api\.php$/, "");
  var form = window.SCMCommercialCalendarForm || {};
  var calendarApi = form.api;
  var rowsFrom = form.rowsFrom;

  function esc(value) {
    if (typeof core.escHtml === "function") return core.escHtml(value);
    return String(value == null ? "" : value).replace(/[&<>"']/g, function (ch) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[ch];
    });
  }

  function notify(type, message, title) {
    if (typeof core.scmNotify === "function") {
      core.scmNotify(type, message, title);
      return;
    }
    window.alert(message);
  }

  function pad(value) {
    return String(value).padStart(2, "0");
  }

  function dateKey(date) {
    return date.getFullYear() + "-" + pad(date.getMonth() + 1) + "-" + pad(date.getDate());
  }

  function addDays(date, days) {
    var copy = new Date(date.getTime());
    copy.setDate(copy.getDate() + days);
    return copy;
  }

  function timeLabel(value) {
    var match = String(value || "").match(/(\d{2}):(\d{2})/);
    return match ? match[1] + ":" + match[2] : "";
  }

  function employeeName(id) {
    id = String(id || "");
    var found = employees.find(function (row) { return String(row.id_empleado || "") === id; });
    return found ? String(found.nombre || "Funcionario") : "Funcionario";
  }

  function taskData(card) {
    var data = card ? card.dataset : {};
    return {
      pk: String(data.ticketPk || ""),
      ticket: String(data.ticket || data.ticketPk || ""),
      subject: String(data.asunto || ""),
      topic: String(data.tema || ""),
      requester: String(data.solicitante || ""),
      address: String(data.direccion || ""),
      barrio: String(data.barrio || ""),
      city: String(data.ciudad || ""),
      property: String(data.inmueble || ""),
      employeeId: String(data.empleadoId || ""),
      employee: String(data.empleado || ""),
      commercialStatus: String(data.estadoComercial || ""),
    };
  }

  // La agenda, los pendientes y las citas de la tarea son siempre del funcionario asignado.
  function assigneeId(task) {
    return task.employeeId || "";
  }

  function assigneeName(task) {
    return task.employee || employeeName(task.employeeId);
  }

  function employeeEvents(employeeId, from, to, limit) {
    return calendarApi("filtrar_eventos_admin", {
      id_empleado: employeeId,
      fecha_inicio: from,
      fecha_fin: to,
      pagina: 1,
      limite: limit || 120,
    }).then(rowsFrom);
  }

  function isDone(row) {
    return String((row && row.estado) || "").toLowerCase() === "si";
  }

  // Cancelado: no se hizo (el cliente canceló). No es realizado ni pendiente (CommercialCalendarApi::cancelEvent).
  function isCancelled(row) {
    return String((row && row.estado) || "").toLowerCase() === "cancelado";
  }

  function isClosed(row) {
    return isDone(row) || isCancelled(row);
  }

  // Con tiempo de transporte el evento empieza a la hora de salida; la cita es más tarde.
  function transportText(row) {
    var meta = (row && row.meta) || {};
    var minutes = Number(meta.transporte_minutos || 0);
    return minutes > 0 ? "Salida " + timeLabel(row.fecha_inicio) + " · cita " + String(meta.hora_cita || "") + " (" + minutes + " min de transporte)" : "";
  }

  // Arriendo y venta: sin cotización no se agenda (el servidor también lo valida en CalendarCommercialReport::needsQuote).
  function askQuote(card) {
    var quoteButton = document.querySelector('[data-commercial-task-form="quote"][data-ticket-pk="' + card.getAttribute("data-ticket-pk") + '"]');
    var message = "Cotiza los inmuebles antes de agendar la cita con el cliente: sin cotización la visita no se puede reportar ni finalizar.";
    if (!window.Swal) {
      notify("warning", message, "La tarea no tiene cotización");
      return;
    }
    window.Swal.fire({
      icon: "warning",
      title: "La tarea no tiene cotización",
      text: message,
      showCancelButton: !!quoteButton,
      confirmButtonText: quoteButton ? "Cotizar inmuebles" : "Entendido",
      cancelButtonText: "Cancelar",
    }).then(function (result) {
      if (result && result.isConfirmed && quoteButton) quoteButton.click();
    });
  }

  function openSchedule(card) {
    if (card.getAttribute("data-requiere-cotizacion") === "1") {
      askQuote(card);
      return;
    }
    var task = taskData(card);
    form.open({
      kind: "cita",
      task: task,
      description: "Cita de la tarea comercial #" + task.ticket + (task.subject ? " (" + task.subject + ")" : "") + "." + (task.requester ? "\nSolicitante: " + task.requester + "." : ""),
      date: dateKey(new Date()),
      employeeId: assigneeId(task),
      onSaved: function () {
        refreshCard(card);
        app.dispatchEvent(new CustomEvent("scm:task-updated", { bubbles: true }));
      },
    });
  }

  var WEEKDAYS = ["Lun", "Mar", "Mié", "Jue", "Vie", "Sáb", "Dom"];

  function weekStart(date) {
    var copy = new Date(date.getFullYear(), date.getMonth(), date.getDate());
    copy.setDate(copy.getDate() - ((copy.getDay() + 6) % 7));
    return copy;
  }

  function weekLabel(start) {
    var end = addDays(start, 6);
    var month = function (date) { return date.toLocaleDateString("es-CO", { month: "short" }).replace(".", ""); };
    return start.getDate() + (start.getMonth() !== end.getMonth() ? " " + month(start) : "") + " – " + end.getDate() + " " + month(end) + " " + end.getFullYear();
  }

  /** Calendarios que la persona puede ver desde la tarea: el propio y, con permiso de equipo, el del asignado. */
  function agendaOwners(task) {
    var owners = [];
    if (currentEmployeeId) owners.push({ id: currentEmployeeId, label: "Mi calendario", name: employeeName(currentEmployeeId) });
    var assignee = assigneeId(task);
    if (canSeeTeam && assignee && assignee !== currentEmployeeId) {
      owners.push({ id: assignee, label: assigneeName(task) + " · asignado", name: assigneeName(task) });
    }
    return owners;
  }

  function agendaChipHtml(row, ticketPk) {
    var linked = ticketPk && String(row.id_ticket || "") === String(ticketPk);
    var reminder = String(row.tipo_item || "") === "recordatorio";
    var start = timeLabel(row.fecha_inicio);
    var end = reminder ? "" : timeLabel(row.fecha_fin);
    var time = start + (end && end !== start ? " – " + end : "");
    var meta = [row.categoria, linked ? "Esta tarea" : "", isDone(row) ? "Realizado" : "", isCancelled(row) ? "Cancelado" : ""].filter(Boolean).join(" · ");
    return '<button type="button" class="scm-task-agenda-chip' + (linked ? " is-task" : "") + (isClosed(row) ? " is-done" : "") + '" style="--chip:' + esc(row.color || "#1E3C76") + '" data-agenda-event="' + esc(row.id) + '" aria-label="Ver detalle de ' + esc(row.titulo || "Evento") + '">' +
      '<span class="scm-task-agenda-chip-time">' + esc(time) + (reminder ? " · Recordatorio" : "") + "</span>" +
      "<strong>" + esc(row.titulo || "Evento") + "</strong>" +
      (meta ? "<small>" + esc(meta) + "</small>" : "") +
      "</button>";
  }

  function longDate(value) {
    var parts = String(value || "").slice(0, 10).split("-");
    if (parts.length !== 3) return "";
    return new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2])).toLocaleDateString("es-CO", { weekday: "long", day: "numeric", month: "long", year: "numeric" });
  }

  function eventStatus(row) {
    if (isDone(row)) return { label: "Realizado", tone: "is-done" };
    if (isCancelled(row)) return { label: "Cancelado", tone: "is-done" };
    var end = String(row.fecha_fin || row.fecha_inicio || "").replace(" ", "T");
    return end && new Date(end) < new Date() ? { label: "Vencido sin cerrar", tone: "is-late" } : { label: "Pendiente", tone: "is-open" };
  }

  /** Detalle de un evento dentro de la misma ventana, para no perder la semana (o los pendientes) ni la tarea. */
  function agendaDetailHtml(row, ticketPk, ticketNumber, backLabel) {
    var reminder = String(row.tipo_item || "") === "recordatorio";
    var start = timeLabel(row.fecha_inicio);
    var end = reminder ? "" : timeLabel(row.fecha_fin);
    var linked = ticketPk && String(row.id_ticket || "") === String(ticketPk);
    var status = eventStatus(row);
    var item = function (icon, label, value) {
      return value ? '<div class="scm-task-agenda-detail-row"><span class="material-symbols-outlined" aria-hidden="true">' + icon + "</span><div><small>" + label + "</small><p>" + value + "</p></div></div>" : "";
    };
    return '<button type="button" class="scm-task-agenda-back" data-agenda-back><span class="material-symbols-outlined" aria-hidden="true">arrow_back</span>' + esc(backLabel || "Volver a la semana") + "</button>" +
      '<article class="scm-task-agenda-detail" style="--chip:' + esc(row.color || "#1E3C76") + '">' +
      '<header><span class="scm-task-agenda-detail-cat">' + esc(reminder ? "Recordatorio" : row.categoria || "Evento") + "</span>" +
      "<h4>" + esc(row.titulo || "Evento") + "</h4>" +
      '<span class="scm-task-agenda-detail-status ' + status.tone + '">' + esc(status.label) + "</span>" +
      (linked ? '<span class="scm-task-agenda-detail-status is-task">Esta tarea</span>' : "") + "</header>" +
      '<div class="scm-task-agenda-detail-grid">' +
      item("calendar_today", "Fecha", esc(longDate(row.fecha_inicio))) +
      item("schedule", "Hora", esc(start + (end && end !== start ? " – " + end : ""))) +
      item("directions_car", "Transporte", esc(transportText(row))) +
      item("location_on", "Ubicación", esc(row.ubicacion || "")) +
      item("person", "Funcionario", esc(row.funcionario || employeeName(row.id_empleado))) +
      // id_ticket del evento es el _ID interno: solo se muestra el número visible cuando es esta tarea.
      item("link", "Tarea relacionada", linked ? "Tarea #" + esc(ticketNumber) + " (esta tarea)" : (row.id_ticket && String(row.id_ticket) !== "0" ? "Otra tarea comercial" : "")) +
      "</div>" +
      (String(row.descripcion || "").trim() ? '<div class="scm-task-agenda-detail-desc"><small>Descripción</small><p>' + esc(String(row.descripcion).trim()) + "</p></div>" : "") +
      // El servidor valida que la persona pueda cerrar el evento (el suyo, el que creó o con calendario del equipo).
      // Cancelar también lo que se marcó realizado por error (el servidor lo impide si ya tiene reporte comercial).
      (!reminder && !isCancelled(row) && String(row.titulo || "") !== "Ocupado" ? '<div class="scm-task-agenda-detail-actions">' +
        (isDone(row) ? "" : '<button type="button" class="scm-task-done-btn" data-agenda-complete="' + esc(row.id) + '"><span class="material-symbols-outlined" aria-hidden="true">check_circle</span>Marcar realizado</button>') +
        '<button type="button" class="scm-task-cancel-btn" data-agenda-cancel="' + esc(row.id) + '"><span class="material-symbols-outlined" aria-hidden="true">event_busy</span>Cancelar</button></div>' : "") +
      "</article>";
  }

  function agendaWeekHtml(start, rows, ticketPk) {
    var today = dateKey(new Date());
    var byDay = {};
    rows.forEach(function (row) {
      var key = String(row.fecha_inicio || "").slice(0, 10);
      (byDay[key] = byDay[key] || []).push(row);
    });
    var days = [];
    for (var i = 0; i < 7; i++) {
      var date = addDays(start, i);
      var key = dateKey(date);
      var dayRows = (byDay[key] || []).sort(function (a, b) { return String(a.fecha_inicio).localeCompare(String(b.fecha_inicio)); });
      days.push('<section class="scm-task-agenda-day' + (key === today ? " is-today" : "") + (key < today ? " is-past" : "") + '">' +
        "<header><span>" + WEEKDAYS[i] + "</span><b>" + date.getDate() + "</b></header>" +
        '<div class="scm-task-agenda-day-body">' + (dayRows.length ? dayRows.map(function (row) { return agendaChipHtml(row, ticketPk); }).join("") : '<p class="scm-task-agenda-free">Libre</p>') + "</div></section>");
    }
    return days.join("");
  }

  // Calendario semanal: el propio y, para quien ve el equipo, también el del funcionario asignado a la tarea.
  function openAgenda(card, startAt) {
    if (!window.Swal) return;
    var task = taskData(card);
    var owners = agendaOwners(task);
    if (!owners.length) {
      notify("warning", "Tu usuario no tiene un funcionario vinculado en el calendario comercial.", "Agenda");
      return;
    }
    var state = { owner: owners[0], start: startAt || weekStart(new Date()), request: 0 };
    var tabs = owners.length > 1
      ? '<div class="scm-task-agenda-tabs" role="tablist">' + owners.map(function (owner, index) {
        return '<button type="button" role="tab" aria-selected="' + (index === 0) + '" data-agenda-owner="' + esc(owner.id) + '">' + esc(owner.label) + "</button>";
      }).join("") + "</div>"
      : "";
    window.Swal.fire({
      title: "",
      html: '<div class="scm-task-agenda">' +
        '<div class="scm-task-agenda-head"><div><span class="scm-task-agenda-kicker">Agenda · Tarea #' + esc(task.ticket) + "</span>" +
        "<h3 data-agenda-title></h3></div>" + tabs + "</div>" +
        '<div class="scm-task-agenda-toolbar"><div class="scm-task-agenda-nav">' +
        '<button type="button" data-agenda-move="-1" aria-label="Semana anterior"><span class="material-symbols-outlined" aria-hidden="true">chevron_left</span></button>' +
        '<button type="button" data-agenda-today>Hoy</button>' +
        '<button type="button" data-agenda-move="1" aria-label="Semana siguiente"><span class="material-symbols-outlined" aria-hidden="true">chevron_right</span></button>' +
        '</div><strong data-agenda-range></strong><span class="scm-task-agenda-count" data-agenda-count></span></div>' +
        '<div class="scm-task-agenda-week" data-agenda-week aria-live="polite"></div>' +
        '<div class="scm-task-agenda-detail-wrap" data-agenda-detail hidden></div>' +
        '<div class="scm-task-agenda-foot"><span><i></i>Citas de esta tarea</span>' +
        '<a href="#" target="_blank" rel="noopener" data-agenda-link>Abrir calendario comercial</a></div></div>',
      width: 1080,
      showConfirmButton: false,
      showCloseButton: true,
      customClass: { popup: "scm-calendar-swal-popup scm-task-agenda-swal" },
      didOpen: function () {
        var popup = window.Swal.getPopup();
        var week = popup.querySelector("[data-agenda-week]");
        var count = popup.querySelector("[data-agenda-count]");
        var toolbar = popup.querySelector(".scm-task-agenda-toolbar");
        var detail = popup.querySelector("[data-agenda-detail]");
        var rows = [];
        function showWeek() {
          detail.hidden = true;
          detail.innerHTML = "";
          week.hidden = false;
          toolbar.hidden = false;
        }
        function showDetail(id) {
          var row = rows.find(function (item) { return String(item.id) === String(id); });
          if (!row) return;
          state.lastEvent = String(id);
          state.weekScroll = week.scrollTop;
          detail.innerHTML = agendaDetailHtml(row, task.pk, task.ticket);
          week.hidden = true;
          toolbar.hidden = true;
          detail.hidden = false;
          var back = detail.querySelector("[data-agenda-back]");
          if (back) back.focus();
        }
        function load() {
          var request = ++state.request;
          showWeek();
          rows = [];
          var owner = state.owner;
          popup.querySelector("[data-agenda-title]").textContent = owner.id === currentEmployeeId ? "Mi calendario" : "Calendario de " + owner.name;
          popup.querySelector("[data-agenda-range]").textContent = weekLabel(state.start);
          popup.querySelector("[data-agenda-link]").href = baseUrl + "/index.php?tab=calendario&subtab=" + (owner.id === currentEmployeeId ? "mine" : "team");
          popup.querySelectorAll("[data-agenda-owner]").forEach(function (button) {
            button.setAttribute("aria-selected", String(button.getAttribute("data-agenda-owner") === owner.id));
          });
          count.textContent = "Cargando…";
          week.classList.add("is-loading");
          week.innerHTML = agendaWeekHtml(state.start, [], "");
          employeeEvents(owner.id, dateKey(state.start), dateKey(addDays(state.start, 6)), 300).then(function (loaded) {
            if (request !== state.request) return;
            rows = loaded;
            week.classList.remove("is-loading");
            week.innerHTML = agendaWeekHtml(state.start, rows, task.pk);
            // En pantallas angostas los días van uno debajo del otro: se abre en el de hoy.
            var today = week.querySelector(".scm-task-agenda-day.is-today");
            if (today && window.matchMedia && window.matchMedia("(max-width: 900px)").matches) week.scrollTop = today.offsetTop - week.offsetTop;
            count.textContent = rows.length ? rows.length + (rows.length === 1 ? " evento" : " eventos") : "Semana libre";
          }).catch(function () {
            if (request !== state.request) return;
            week.classList.remove("is-loading");
            count.textContent = "";
            week.innerHTML = '<p class="scm-calendar-popup-agenda-empty">No se pudo consultar la agenda.</p>';
          });
        }
        popup.addEventListener("click", function (event) {
          var target = event.target.closest("[data-agenda-owner],[data-agenda-move],[data-agenda-today],[data-agenda-event],[data-agenda-back],[data-agenda-complete],[data-agenda-cancel]");
          if (!target) return;
          if (target.hasAttribute("data-agenda-cancel")) {
            var cancelled = rows.find(function (item) { return String(item.id) === target.getAttribute("data-agenda-cancel"); }) || {};
            var cancelWeek = state.start;
            cancelEvent(card, cancelled, function () { openAgenda(card, cancelWeek); });
            return;
          }
          if (target.hasAttribute("data-agenda-complete")) {
            var done = rows.find(function (item) { return String(item.id) === target.getAttribute("data-agenda-complete"); }) || {};
            var weekAt = state.start;
            // El cierre usa su propio popup; al terminar o cancelar se vuelve a la misma semana de la agenda.
            completeEvent(card, done, function () { openAgenda(card, weekAt); });
            return;
          }
          if (target.hasAttribute("data-agenda-event")) {
            showDetail(target.getAttribute("data-agenda-event"));
            return;
          }
          if (target.hasAttribute("data-agenda-back")) {
            showWeek();
            week.scrollTop = state.weekScroll || 0;
            var chip = Array.prototype.find.call(week.querySelectorAll("[data-agenda-event]"), function (node) {
              return node.getAttribute("data-agenda-event") === state.lastEvent;
            });
            if (chip) chip.focus({ preventScroll: true });
            return;
          }
          if (target.hasAttribute("data-agenda-owner")) {
            var id = target.getAttribute("data-agenda-owner");
            state.owner = owners.find(function (owner) { return owner.id === id; }) || owners[0];
          } else if (target.hasAttribute("data-agenda-move")) {
            state.start = addDays(state.start, 7 * Number(target.getAttribute("data-agenda-move")));
          } else {
            state.start = weekStart(new Date());
          }
          load();
        });
        load();
      },
    });
  }

  /** Marca realizado un evento de la tarea; con reporte comercial pide transporte e inmueble (SCMCommercialCalendarForm.complete). */
  function completeEvent(card, row, back) {
    if (typeof form.complete !== "function" || !row || !row.id) return;
    form.complete({
      eventId: String(row.id),
      title: row.titulo || "",
      returnTo: back,
      onSaved: function () {
        refreshCard(card);
        app.dispatchEvent(new CustomEvent("scm:task-updated", { bubbles: true }));
        if (typeof back === "function") window.setTimeout(back, 80);
      },
    });
  }

  /** Cancela un evento de la tarea que no se hizo (SCMCommercialCalendarForm.cancel): queda el motivo en la tarea. */
  function cancelEvent(card, row, back) {
    if (typeof form.cancel !== "function" || !row || !row.id) return;
    form.cancel({
      eventId: String(row.id),
      title: row.titulo || "",
      returnTo: back,
      onSaved: function () {
        refreshCard(card);
        app.dispatchEvent(new CustomEvent("scm:task-updated", { bubbles: true }));
        if (typeof back === "function") window.setTimeout(back, 80);
      },
    });
  }

  function pendingRowHtml(row) {
    var meta = [String(row.fecha_inicio || "").slice(0, 16), row.categoria || ""].filter(Boolean).join(" · ");
    return '<div class="scm-task-cita-row is-late">' +
      '<span class="scm-task-cita-title">' + esc(row.titulo || "Evento") + '</span><span class="scm-task-cita-date">' + esc(meta) + "</span>" +
      '<button type="button" class="scm-task-view-btn" data-pending-view="' + esc(row.id) + '" data-scm-tip="Ver" data-scm-tip-detail="Muestra el detalle del evento."><span class="material-symbols-outlined" aria-hidden="true">visibility</span>Ver</button>' +
      '<button type="button" class="scm-task-done-btn is-small" data-agenda-complete="' + esc(row.id) + '"><span class="material-symbols-outlined" aria-hidden="true">check_circle</span>Realizado</button>' +
      '<button type="button" class="scm-task-cancel-btn is-small" data-agenda-cancel="' + esc(row.id) + '" data-scm-tip="Cancelar" data-scm-tip-detail="El evento no se hizo: no queda como realizado ni como pendiente."><span class="material-symbols-outlined" aria-hidden="true">event_busy</span>Cancelar</button></div>';
  }

  /**
   * Eventos vencidos sin cerrar del asignado: se ven, se marcan realizados (con su reporte comercial si lo pide) o se
   * cancelan desde la misma ventana. El servidor valida que la persona pueda cerrarlos.
   */
  function openPending(card) {
    if (!window.Swal) return;
    var task = taskData(card);
    var employeeId = assigneeId(task);
    if (!employeeId) {
      notify("warning", "La tarea no tiene un funcionario asignado.", "Pendientes");
      return;
    }
    var reopen = function () { openPending(card); };
    window.Swal.fire({
      title: "Pendientes de " + assigneeName(task),
      html: '<div data-commercial-pending-body class="text-left space-y-1.5 max-h-[55vh] overflow-y-auto"><p class="scm-calendar-popup-agenda-empty">Cargando eventos vencidos...</p></div>' +
        '<div class="scm-task-agenda-detail-wrap text-left" data-agenda-detail hidden></div>' +
        '<p class="text-xs text-secondary/70 mt-3 text-left" data-commercial-pending-note>Márcalos realizados o cancélalos aquí. Si el evento pide reporte comercial (inmueble y transporte), se llena al marcarlo realizado.</p>',
      width: 760,
      showConfirmButton: false,
      showCloseButton: true,
      customClass: { popup: "scm-calendar-swal-popup scm-task-agenda-swal" },
      didOpen: function () {
        var popup = window.Swal.getPopup();
        var body = popup.querySelector("[data-commercial-pending-body]");
        var detail = popup.querySelector("[data-agenda-detail]");
        var note = popup.querySelector("[data-commercial-pending-note]");
        var rows = [];
        var find = function (id) { return rows.find(function (item) { return String(item.id) === String(id); }) || { id: id }; };
        popup.addEventListener("click", function (event) {
          var target = event.target.closest("[data-pending-view],[data-agenda-back],[data-agenda-complete],[data-agenda-cancel]");
          if (!target) return;
          if (target.hasAttribute("data-pending-view")) {
            detail.innerHTML = agendaDetailHtml(find(target.getAttribute("data-pending-view")), task.pk, task.ticket, "Volver a pendientes");
            body.hidden = true;
            note.hidden = true;
            detail.hidden = false;
          } else if (target.hasAttribute("data-agenda-back")) {
            detail.hidden = true;
            detail.innerHTML = "";
            body.hidden = false;
            note.hidden = false;
          } else if (target.hasAttribute("data-agenda-complete")) {
            completeEvent(card, find(target.getAttribute("data-agenda-complete")), reopen);
          } else {
            cancelEvent(card, find(target.getAttribute("data-agenda-cancel")), reopen);
          }
        });
        calendarApi("listar_pendientes_vencidos", { id_empleado: employeeId }).then(function (json) {
          rows = rowsFrom(json);
          body.innerHTML = rows.length
            ? rows.map(pendingRowHtml).join("")
            : '<p class="scm-calendar-popup-agenda-empty">No tiene eventos vencidos sin cerrar.</p>';
        }).catch(function () {
          body.innerHTML = '<p class="scm-calendar-popup-agenda-empty">No se pudieron consultar los pendientes.</p>';
        });
      },
    });
  }

  // Resumen dentro de la tarjeta: próximas citas de esta tarea y pendientes vencidos del responsable.
  function refreshCard(card) {
    var task = taskData(card);
    var employeeId = assigneeId(task);
    var eventsWrap = card.querySelector("[data-commercial-calendar-task-events]");
    var countEl = card.querySelector("[data-commercial-calendar-pending-count]");
    if (task.pk && eventsWrap) {
      calendarApi("filtrar_eventos", { id_ticket: task.pk }).then(function (json) {
        var rows = rowsFrom(json).sort(function (a, b) { return String(a.fecha_inicio).localeCompare(String(b.fecha_inicio)); });
        card.__taskEvents = rows;
        eventsWrap.innerHTML = rows.length
          ? '<p class="text-[11px] font-bold uppercase tracking-wider text-secondary/70">Citas y eventos pendientes de esta tarea</p>' + rows.slice(0, 4).map(function (row) {
            var transport = transportText(row);
            return '<div class="scm-task-cita-row"><span class="scm-task-cita-title">' + esc(row.titulo || "Cita") + '</span><span class="scm-task-cita-date">' + esc(String(row.fecha_inicio || "").slice(0, 16)) + (transport ? " · " + esc(transport) : "") + "</span>" +
              '<button type="button" class="scm-task-done-btn is-small" data-commercial-calendar-complete="' + esc(row.id) + '" title="Marcar realizado"><span class="material-symbols-outlined" aria-hidden="true">check_circle</span>Realizado</button>' +
              '<button type="button" class="scm-task-cancel-btn is-small" data-commercial-calendar-cancel="' + esc(row.id) + '" data-scm-tip="Cancelar" data-scm-tip-detail="El evento no se hizo: no queda como realizado ni como pendiente."><span class="material-symbols-outlined" aria-hidden="true">event_busy</span>Cancelar</button></div>';
          }).join("")
          : '<p class="text-[11px] text-secondary/70">Esta tarea no tiene citas ni eventos pendientes en el calendario.</p>';
      }).catch(function () {
        eventsWrap.innerHTML = "";
      });
    }
    if (employeeId && countEl) {
      calendarApi("listar_pendientes_vencidos", { id_empleado: employeeId }).then(function (json) {
        var total = rowsFrom(json).length;
        countEl.textContent = String(total);
        countEl.hidden = total <= 0;
      }).catch(function () {
        countEl.hidden = true;
      });
    }
  }

  function initCards(scope) {
    (scope || document).querySelectorAll("[data-commercial-calendar-task]").forEach(function (card) {
      if (card.getAttribute("data-commercial-calendar-ready") === "1") return;
      card.setAttribute("data-commercial-calendar-ready", "1");
      refreshCard(card);
    });
  }

  // Al cotizar desde la tarea ya se puede agendar sin recargar el popup.
  if (app) {
    app.addEventListener("scm:task-updated", function (event) {
      var detail = (event && event.detail) || {};
      if (!detail.quoted || !detail.ticketPk) return;
      document.querySelectorAll('[data-commercial-calendar-task][data-ticket-pk="' + String(detail.ticketPk) + '"]').forEach(function (card) {
        card.setAttribute("data-requiere-cotizacion", "0");
      });
    });
  }

  document.addEventListener("click", function (event) {
    var target = event.target && event.target.closest ? event.target : null;
    if (!target) return;
    var card = target.closest("[data-commercial-calendar-task]");
    if (!card) return;
    var cancelButton = target.closest("[data-commercial-calendar-cancel]");
    var completeButton = target.closest("[data-commercial-calendar-complete]");
    if (cancelButton) {
      event.preventDefault();
      var cancelId = cancelButton.getAttribute("data-commercial-calendar-cancel");
      cancelEvent(card, (card.__taskEvents || []).find(function (row) { return String(row.id) === cancelId; }) || { id: cancelId });
    } else if (completeButton) {
      event.preventDefault();
      var id = completeButton.getAttribute("data-commercial-calendar-complete");
      completeEvent(card, (card.__taskEvents || []).find(function (row) { return String(row.id) === id; }) || { id: id });
    } else if (target.closest("[data-commercial-calendar-schedule]")) {
      event.preventDefault();
      openSchedule(card);
    } else if (target.closest("[data-commercial-calendar-agenda]")) {
      event.preventDefault();
      openAgenda(card);
    } else if (target.closest("[data-commercial-calendar-pending]")) {
      event.preventDefault();
      openPending(card);
    }
  });

  var caseModal = document.getElementById("commercial-case-modal");
  if (caseModal && typeof MutationObserver === "function") {
    new MutationObserver(function () { initCards(caseModal); }).observe(caseModal, { childList: true, subtree: true });
  }
  initCards(document);
})();
