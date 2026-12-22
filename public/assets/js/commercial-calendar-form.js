/*
 * Formulario único del calendario comercial: cita con cliente, evento o recordatorio, desde el calendario o desde una tarea.
 * También el cierre de eventos con reporte comercial y el cliente de la API del calendario (public/calendar-api.php).
 */
(function () {
  "use strict";

  var app = document.getElementById("scm-app");
  var core = window.SCMAdminCore || {};
  if (!app) return;

  var DURATIONS = [15, 30, 45, 60, 90, 120, 180, 240];
  // Tiempo para llegar a la cita: el evento empieza antes en la agenda, pero al cliente se le avisa la hora de la cita.
  var TRANSPORT_MINUTES = [0, 15, 30, 45, 60, 90, 120];
  var OFFICES = ["Oficina Corredor", "Oficina Manga"];
  // El servidor aplica el mismo límite (CommercialCalendarApi::CREATE_GRACE_MINUTES).
  var CREATE_GRACE_MINUTES = 60;
  var CREATE_LIMIT_MESSAGE = "Solo se puede crear desde una hora antes de la hora actual.";
  var TITLES = { cita: "Nueva cita con cliente", evento: "Nuevo evento", recordatorio: "Nuevo recordatorio" };
  var SUBTITLES = {
    cita: "Queda en la agenda del responsable y avisa al cliente si está vinculada a una tarea.",
    evento: "Visitas, captaciones, reuniones y actividades del equipo comercial.",
    recordatorio: "Aviso por WhatsApp a la persona responsable.",
  };

  function runtime() {
    try {
      return JSON.parse(app.getAttribute("data-scm-runtime") || "{}") || {};
    } catch (error) {
      return {};
    }
  }

  function config() {
    return runtime().config || {};
  }

  function esc(value) {
    if (typeof core.escHtml === "function") return core.escHtml(value);
    return String(value == null ? "" : value).replace(/[&<>"']/g, function (ch) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[ch];
    });
  }

  function notify(type, message, title) {
    if (typeof core.scmNotify === "function") core.scmNotify(type, message, title);
    else window.alert(message);
  }

  function api(action, payload) {
    var current = runtime();
    var options = { method: payload ? "POST" : "GET", credentials: "same-origin", headers: { "X-SCM-Nonce": current.nonce || "" } };
    if (payload) {
      options.headers["Content-Type"] = "application/json";
      options.body = JSON.stringify(payload);
    }
    return fetch(String(config().calendar_api_url || "") + encodeURIComponent(action), options).then(function (response) {
      return response.text().then(function (body) {
        try {
          return JSON.parse(body);
        } catch (error) {
          throw new Error("No se pudo confirmar la respuesta del calendario (HTTP " + response.status + "). Revisa el calendario antes de volver a guardar.");
        }
      });
    });
  }

  function rowsFrom(json) {
    if (!json || !json.success) return [];
    if (Array.isArray(json.data)) return json.data;
    return json.data && Array.isArray(json.data.data) ? json.data.data : [];
  }

  function pad(value) {
    return String(value).padStart(2, "0");
  }

  function dateKey(date) {
    return date.getFullYear() + "-" + pad(date.getMonth() + 1) + "-" + pad(date.getDate());
  }

  function minutesOf(time) {
    var parts = String(time || "").split(":");
    return parts.length >= 2 ? Number(parts[0]) * 60 + Number(parts[1]) : NaN;
  }

  function timeOf(minutes) {
    return pad(Math.floor(minutes / 60)) + ":" + pad(minutes % 60);
  }

  function timeLabel(value) {
    var match = String(value || "").match(/(\d{2}):(\d{2})/);
    return match ? match[1] + ":" + match[2] : "";
  }

  // Con el permiso «Calendario: crear eventos en horas pasadas» los eventos (no los recordatorios) no tienen límite.
  function canCreatePast() {
    return !!config().calendar_can_create_past;
  }

  function createLimit() {
    return new Date(Date.now() - CREATE_GRACE_MINUTES * 60000);
  }

  function isBeforeCreateLimit(day, minutes) {
    var limit = createLimit();
    var limitDay = dateKey(limit);
    if (day !== limitDay) return day < limitDay;
    return minutes < limit.getHours() * 60 + limit.getMinutes();
  }

  function durationLabel(minutes) {
    if (minutes < 60) return minutes + " min";
    var hours = Math.floor(minutes / 60);
    return hours + (hours === 1 ? " hora" : " horas") + (minutes % 60 ? " " + (minutes % 60) + " min" : "");
  }

  function employees() {
    return Array.isArray(config().calendar_allowed_funcionarios) ? config().calendar_allowed_funcionarios : [];
  }

  function employeeName(id) {
    var found = employees().find(function (row) { return String(row.id_empleado || "") === String(id); });
    return found ? String(found.nombre || "Funcionario") : "Funcionario";
  }

  function currentEmployeeId() {
    return String(config().calendar_current_employee_id || "").trim();
  }

  function loadCategories() {
    return api("listar_categorias").then(function (json) {
      var allowed = Array.isArray(runtime().calendarCategoryIds) ? runtime().calendarCategoryIds.map(String) : [];
      var rows = rowsFrom(json);
      return allowed.length ? rows.filter(function (row) { return allowed.indexOf(String(row.id)) !== -1; }) : rows;
    });
  }

  // Desde una tarea se agenda en cualquier categoría del calendario comercial: primero estas (por nombre, sin tildes ni
  // mayúsculas), en este orden, y después las demás. Las tres primeras son citas con el cliente (se le avisa); las demás
  // (elaboración de contrato, búsqueda de llaves y cualquier otra) son eventos internos de la tarea.
  var TASK_CITA_PATTERNS = [/^cita con cliente/, /^precaptacion en campo/, /^captacion/];
  var TASK_INTERNAL_PATTERNS = [/^elaboracion de contrato/, /^manejo de avisos y llaves/];
  // En la tarea la opción se muestra como "Búsqueda de llaves" (taskCategoryLabel).
  var KEYS_PATTERN = /^(manejo de avisos y llaves|busqueda de llaves)/;

  function taskCategories(categories) {
    var picked = [];
    TASK_CITA_PATTERNS.concat(TASK_INTERNAL_PATTERNS).forEach(function (pattern) {
      var match = categories.find(function (row) { return pattern.test(normalized(row.nombre).trim()) && picked.indexOf(row) === -1; });
      if (match) picked.push(match);
    });
    // Además de esas, solo las que piden reporte comercial (Configuración › Calendario, Cobra transporte): las personales
    // (citas médicas, permisos, capacitación…) no son de la tarea.
    return picked.concat(categories.filter(function (row) { return picked.indexOf(row) === -1 && row.cobro && row.cobro !== "no"; }).sort(function (a, b) {
      return String(a.nombre || "").localeCompare(String(b.nombre || ""), "es");
    }));
  }

  function isCitaCategory(name) {
    var text = normalized(name).trim();
    return TASK_CITA_PATTERNS.some(function (pattern) { return pattern.test(text); });
  }

  function isKeysCategory(name) {
    return KEYS_PATTERN.test(normalized(name).trim());
  }

  // En la tarea, "Manejo de avisos y llaves" es la búsqueda de las llaves del inmueble.
  function taskCategoryLabel(name) {
    return isKeysCategory(name) ? "Búsqueda de llaves" : name;
  }

  function hourLabel(minutes) {
    var hours = Math.floor(minutes / 60);
    return (hours % 12 || 12) + ":" + pad(minutes % 60) + (hours < 12 ? " a. m." : " p. m.");
  }

  function transportOf(form) {
    return form.elements.transporte_minutos ? Number(form.elements.transporte_minutos.value || 0) : 0;
  }

  /** Categoría que trae elegida la tarea: en captación (o precaptación), la de captación; en las demás, la cita con cliente. */
  function taskDefaultCategoryId(categories, task) {
    var topic = normalized(task && task.topic ? task.topic : "");
    var pattern = /precaptacion/.test(topic) ? /^precaptacion en campo/ : (/captacion/.test(topic) ? /^captacion/ : null);
    var match = pattern ? categories.find(function (row) { return pattern.test(normalized(row.nombre).trim()); }) : null;
    return match ? String(match.id) : citaCategoryId(categories);
  }

  function citaCategoryId(categories) {
    var configured = String(config().calendar_cita_category_id || "");
    if (configured && categories.some(function (row) { return String(row.id) === configured; })) return configured;
    var match = categories.find(function (row) { return /cita con cliente/i.test(String(row.nombre || "")); });
    return match ? String(match.id) : "";
  }

  function ticketLabel(ticket) {
    return "#" + (ticket.id_ticket || ticket._ID) + (ticket.solicitante ? " · " + ticket.solicitante : "") + (ticket.inmueble ? " · Inmueble " + ticket.inmueble : "");
  }

  function field(label, control, extra) {
    return '<label class="scm-seg-field ' + (extra || "") + '"><span>' + label + "</span>" + control + "</label>";
  }

  function kindSelectorHtml(kinds, selected) {
    if (kinds.length < 2) return "";
    var labels = { cita: "Cita con cliente", evento: "Evento", recordatorio: "Recordatorio" };
    return '<div class="scm-cal-kinds" role="radiogroup" aria-label="Tipo">' + kinds.map(function (kind) {
      return '<label><input type="radio" name="kind" value="' + kind + '"' + (kind === selected ? " checked" : "") + "><span>" + labels[kind] + "</span></label>";
    }).join("") + "</div>";
  }

  function employeeControlHtml(options, selected) {
    if (options.multiple) {
      return '<fieldset class="scm-seg-field scm-cal-span"><span>Funcionarios <b>*</b></span><div class="grid grid-cols-1 sm:grid-cols-2 gap-1.5 max-h-40 overflow-y-auto">' + employees().map(function (row) {
        var id = String(row.id_empleado || "");
        return id ? '<label class="flex items-center gap-2 px-2.5 py-1.5 rounded-lg border border-slate-200 text-sm text-slate-800 cursor-pointer"><input type="checkbox" name="empleados" value="' + esc(id) + '"' + (id === selected ? " checked" : "") + "><span>" + esc(row.nombre || id) + "</span></label>" : "";
      }).join("") + "</div></fieldset>";
    }
    if (options.lockEmployee) {
      return '<input type="hidden" name="id_empleado" value="' + esc(selected) + '">';
    }
    return field("Responsable <b>*</b>", '<select class="scm-select" name="id_empleado" required><option value="">Selecciona</option>' + employees().map(function (row) {
      var id = String(row.id_empleado || "");
      return id ? '<option value="' + esc(id) + '"' + (id === selected ? " selected" : "") + ">" + esc(row.nombre || id) + "</option>" : "";
    }).join("") + "</select>");
  }

  function durationOptionsHtml(current) {
    var values = DURATIONS.slice();
    if (values.indexOf(current) === -1) values.push(current);
    return values.sort(function (a, b) { return a - b; }).map(function (value) {
      return '<option value="' + value + '"' + (value === current ? " selected" : "") + ">" + durationLabel(value) + "</option>";
    }).join("");
  }

  function statusOptionsHtml(current) {
    var list = (Array.isArray(config().commercial_open_statuses) ? config().commercial_open_statuses : []).slice();
    if (current && list.indexOf(current) === -1) list.unshift(current);
    return list.map(function (status) {
      return '<option value="' + esc(status) + '"' + (status === current ? " selected" : "") + ">" + esc(status) + "</option>";
    }).join("");
  }

  // Vincular una tarea a la cita pide "Agendar citas de la tarea" (tarea_agendar); el servidor también lo valida.
  function canLinkTask() {
    var panel = document.querySelector("[data-scm-calendar-panel]");
    return !panel || panel.getAttribute("data-calendar-can-link-task") !== "0";
  }

  function ticketComboHtml() {
    return '<div data-form-ticket>' +
      '<label class="scm-cal-label" for="scm-cal-ticket">Tarea relacionada</label>' +
      '<div class="scm-cal-combo" data-ticket-combo>' +
      '<input type="hidden" name="id_ticket" value="">' +
      '<input id="scm-cal-ticket" type="text" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="scm-cal-ticket-list" placeholder="Cargando tareas…" data-ticket-search>' +
      '<button type="button" class="scm-cal-combo-clear" data-ticket-clear aria-label="Quitar tarea" hidden><span class="material-symbols-outlined" aria-hidden="true">close</span></button>' +
      '<ul id="scm-cal-ticket-list" class="scm-cal-combo-list" role="listbox" data-ticket-list hidden></ul>' +
      '</div><small class="scm-cal-hint" data-form-ticket-hint></small></div>';
  }

  function formHtml(options, categories, state) {
    var task = options.task;
    var start = options.start || "";
    var duration = options.end && minutesOf(options.end) > minutesOf(start) ? minutesOf(options.end) - minutesOf(start) : 60;
    var hasResponsible = !options.multiple && !options.lockEmployee;
    var taskRow = task
      ? '<div><div class="scm-cal-label">Tarea relacionada</div><p class="scm-cal-task"><span class="material-symbols-outlined" aria-hidden="true">link</span>Tarea #' + esc(task.ticket) + (task.requester ? " · " + esc(task.requester) : "") + "</p>" +
        '<small class="scm-cal-hint">Queda en la agenda de ' + esc(task.employee || employeeName(state.employee)) + ", asignado a la tarea.</small></div>"
      : (canLinkTask() ? ticketComboHtml() : "");
    return '<div class="scm-calendar-create-shell scm-cal-shell">' +
      '<div class="scm-cal-head"><strong data-form-title>' + esc(TITLES[state.kind]) + '</strong><span data-form-subtitle>' + esc(SUBTITLES[state.kind]) + "</span></div>" +
      '<form class="scm-calendar-popup-form scm-calendar-create-form scm-cal-form" data-commercial-schedule-form autocomplete="off">' +
      kindSelectorHtml(state.kinds, state.kind) +
      '<div class="scm-cal-grid' + (hasResponsible ? " scm-cal-grid--team" : "") + '">' +
      field("Título <b>*</b>", '<input class="scm-input" name="titulo" required maxlength="255" value="' + esc(options.title || "") + '" placeholder="Se completa con la categoría">', "scm-cal-title") +
      field("Categoría <b>*</b>", '<select class="scm-select" name="id_categoria" required><option value="">Selecciona categoría</option>' + categories.map(function (row) {
        return '<option value="' + esc(row.id) + '">' + esc(task ? taskCategoryLabel(row.nombre) : row.nombre) + "</option>";
      }).join("") + "</select>" + (task ? '<small class="scm-cal-hint" data-form-category-hint></small>' : "")) +
      employeeControlHtml(options, state.employee) +
      "</div>" +
      '<div class="scm-cal-grid scm-cal-grid--3">' +
      field("Fecha", '<input class="scm-input" type="date" name="fecha" required' + (canCreatePast() || options.task ? "" : ' min="' + esc(dateKey(createLimit())) + '"') + ' value="' + esc(options.date) + '">') +
      field(task ? "Hora de la cita" : "Hora", '<input class="scm-input" type="time" name="hora_inicio" required value="' + esc(start) + '">') +
      field("Duración", '<select class="scm-select" name="duracion">' + durationOptionsHtml(duration) + "</select>", "scm-cal-only-event") +
      field("Avisar", '<select class="scm-select" name="aviso_minutos_antes"><option value="0">A la hora</option><option value="15">15 min antes</option><option value="30" selected>30 min antes</option><option value="60">1 hora antes</option></select>', "scm-cal-only-reminder") +
      "</div>" +
      (task ? '<div class="scm-cal-grid">' + field("Tiempo de transporte", '<select class="scm-select" name="transporte_minutos">' + TRANSPORT_MINUTES.map(function (value) {
        return '<option value="' + value + '">' + (value ? durationLabel(value) + " antes" : "Sin tiempo de transporte") + "</option>";
      }).join("") + "</select>") + '<p class="scm-cal-hint" data-form-transport-hint>Si debe salir antes, el evento empieza en la agenda a la hora de salida; al cliente se le avisa la hora de la cita.</p></div>' : "") +
      '<div data-commercial-schedule-agenda aria-live="polite"></div>' +
      '<div class="scm-cal-grid scm-cal-only-event' + (options.multiple ? " scm-cal-grid--solo" : "") + '">' +
      "<div>" +
      // La ubicación de la cita le llega al cliente: desde la tarea es solo barrio y ciudad, nunca la dirección del inmueble (applyTaskCategory).
      field("Ubicación <b>*</b>", '<input class="scm-input" name="ubicacion" value=""' + (task ? ' list="scm-cal-barrios" autocomplete="off" placeholder="Barrio, ciudad"' : ' placeholder="Dirección de la visita o lugar"') + '>') +
      (task ? '<datalist id="scm-cal-barrios"></datalist>' : "") +
      '<div class="scm-cal-chips" data-form-places>' + OFFICES.map(function (place) { return '<button type="button" data-form-place="' + esc(place) + '">' + esc(place) + "</button>"; }).join("") + "</div>" +
      '<small class="scm-cal-hint" data-form-place-hint></small>' +
      "</div>" +
      taskRow +
      "</div>" +
      // Inmuebles de la tarea que se muestran en la visita (1 a 3): quedan en el evento y vienen elegidos al finalizar.
      (task ? '<div class="scm-cal-only-event" data-form-properties hidden>' + field("Inmuebles de la visita", '<select class="scm-select" name="inmuebles" multiple data-close-on-pick data-placeholder="Buscar por código, barrio o propietario" data-form-property-select></select>') +
        '<small class="scm-cal-hint" data-form-properties-hint>Elige los que se van a mostrar; al finalizar vienen marcados y cada uno queda con su historial.</small></div>' : "") +
      '<div class="scm-cal-more"><strong class="scm-cal-more-title">Más opciones</strong><div class="scm-cal-more-body">' +
      field("Descripción", '<textarea class="scm-textarea" name="descripcion" rows="3">' + esc(options.description || "") + "</textarea>") +
      // Agendar desde la tarea no cambia su estado comercial.
      (task ? "" : '<div data-form-status hidden>' + field("Estado comercial de la tarea", '<select class="scm-select" name="estado_comercial">' + statusOptionsHtml("") + "</select>") + "</div>") +
      '<div class="scm-cal-only-repeat"><div class="scm-cal-grid">' +
      field("Repetir", '<select class="scm-select" name="repetir"><option value="">No se repite</option><option value="diario">Todos los días</option><option value="semanal">Algunos días de la semana</option></select>') +
      '<div data-form-repeat-end hidden>' + field("Hasta", '<input class="scm-input" type="date" name="repetir_hasta">') + "</div></div>" +
      '<div class="scm-cal-chips scm-cal-days" data-form-repeat-days hidden>' + [["1", "Lun"], ["2", "Mar"], ["3", "Mié"], ["4", "Jue"], ["5", "Vie"], ["6", "Sáb"], ["0", "Dom"]].map(function (day) {
        return '<label><input type="checkbox" name="dias" value="' + day[0] + '"><span>' + day[1] + "</span></label>";
      }).join("") + "</div></div>" +
      "</div></div></form></div>";
  }

  function selectedEmployees(form, options) {
    if (options.multiple) {
      return Array.prototype.slice.call(form.querySelectorAll('[name="empleados"]:checked')).map(function (input) { return input.value; });
    }
    var value = String(form.elements.id_empleado.value || "");
    return value ? [value] : [];
  }

  function currentKind(form, fallback) {
    var checked = form.querySelector('[name="kind"]:checked');
    return checked ? checked.value : fallback;
  }

  function dayEvents(employeeId, day) {
    return api("filtrar_eventos_admin", { id_empleado: employeeId, fecha_inicio: day, fecha_fin: day, pagina: 1, limite: 60 }).then(rowsFrom);
  }

  function isDone(row) {
    return String((row && row.estado) || "").toLowerCase() === "si";
  }

  // Un evento cancelado no ocupa la agenda: su hora queda libre para agendar otro.
  function isCancelled(row) {
    return String((row && row.estado) || "").toLowerCase() === "cancelado";
  }

  function repeatDates(day, fd) {
    var mode = String(fd.get("repetir") || "");
    if (!mode) return [day];
    var until = String(fd.get("repetir_hasta") || "");
    if (!until || until < day) throw new Error("Indica hasta qué fecha se repite.");
    var weekdays = fd.getAll("dias").map(Number);
    if (mode === "semanal" && !weekdays.length) throw new Error("Selecciona al menos un día de la semana.");
    var dates = [];
    var current = new Date(day + "T00:00:00");
    var last = new Date(until + "T00:00:00");
    while (current <= last) {
      if (mode === "diario" || weekdays.indexOf(current.getDay()) !== -1) dates.push(dateKey(current));
      current.setDate(current.getDate() + 1);
    }
    if (!dates.length) throw new Error("Con esa configuración no queda ninguna fecha.");
    return dates;
  }


  function save(popup, options, state) {
    var form = popup.querySelector("[data-commercial-schedule-form]");
    if (!form.reportValidity()) return Promise.resolve(false);
    var fail = function (message) {
      window.Swal.showValidationMessage(message);
      return Promise.resolve(false);
    };
    var kind = currentKind(form, state.kind);
    var fd = new FormData(form);
    var selected = selectedEmployees(form, options);
    if (!selected.length) return fail("Selecciona quién es el responsable.");
    var day = String(fd.get("fecha") || "");
    var citaMinutes = minutesOf(fd.get("hora_inicio"));
    var transport = kind === "recordatorio" ? 0 : transportOf(form);
    // Con tiempo de transporte el evento empieza a la hora de salida; la duración se cuenta desde la hora de la cita.
    var startMinutes = citaMinutes - transport;
    if (startMinutes < 0) return fail("Con ese tiempo de transporte la salida queda el día anterior. Reduce el tiempo de transporte.");
    var past = isBeforeCreateLimit(day, startMinutes);
    // Un evento de una tarea puede ir en hora pasada (la visita se hizo y no alcanzó a agendarse); el resto, con permiso.
    if (past && (kind === "recordatorio" || (!canCreatePast() && !state.ticketId()))) return fail(CREATE_LIMIT_MESSAGE);
    var endMinutes = citaMinutes + Number(fd.get("duracion") || 60);
    var location = String(fd.get("ubicacion") || "").trim();
    if (kind !== "recordatorio" && !location) return fail("Escribe la ubicación.");
    if (kind !== "recordatorio" && endMinutes >= 24 * 60) return fail("El evento debe terminar el mismo día.");
    var dates;
    try {
      dates = kind === "recordatorio" || !state.ticketId() ? repeatDates(day, fd) : [day];
    } catch (error) {
      return fail(error.message);
    }
    var ticketId = kind === "recordatorio" ? "" : state.ticketId();
    var category = form.elements.id_categoria.options[form.elements.id_categoria.selectedIndex].text;
    // Desde la tarea, lo que no es cita (contrato, llaves y las demás categorías) es evento interno: no se avisa al cliente.
    var isCita = kind === "cita" && !!ticketId && (!options.task || isCitaCategory(category));
    var startText = timeOf(startMinutes) + ":00";
    var endText = timeOf(endMinutes) + ":00";
    var description = String(fd.get("descripcion") || "");
    var meta = { origen: "comercial", modulo: options.task ? "tarea" : "calendario", tipo: options.task && !isCita ? "evento" : kind };
    var shown = kind === "recordatorio" ? [] : fd.getAll("inmuebles").map(String).filter(Boolean);
    if (shown.length > 5) return fail("Elige hasta 5 inmuebles para la visita.");
    if (shown.length) {
      meta.inmuebles = shown;
      description = (description ? description + "\n" : "") + "Inmuebles de la visita: #" + shown.join(", #") + ".";
    }
    if (transport > 0) {
      meta.transporte_minutos = transport;
      meta.hora_cita = timeOf(citaMinutes);
      description = (description ? description + "\n" : "") + "Hora de la cita: " + hourLabel(citaMinutes) + " · salida: " + hourLabel(startMinutes) + " (" + durationLabel(transport) + " de transporte)";
    }
    var base = {
      titulo: String(fd.get("titulo") || "").trim(),
      descripcion: description,
      id_categoria: String(fd.get("id_categoria") || ""),
      meta: meta,
    };
    var request;
    window.Swal.resetValidationMessage();
    return Promise.resolve().then(function () {
      window.Swal.showLoading();
      if (kind === "recordatorio") {
        var reminder = Object.assign({}, base, {
          tipo_item: "recordatorio",
          recordatorio_canal: "whatsapp",
          aviso_minutos_antes: Number(fd.get("aviso_minutos_antes") || 0),
          id_empleado: selected[0],
        });
        if (dates.length > 1) {
          return api("crear_recordatorios", Object.assign(reminder, { fechas: dates.map(function (date) { return date + " " + startText; }) }));
        }
        return api("crear_item_calendario", Object.assign(reminder, { recordatorio_at: day + " " + startText, fecha_inicio: day + " " + startText }));
      }
      var eventBase = Object.assign({}, base, {
        ubicacion: location,
        id_ticket: ticketId,
        es_cita: isCita ? "si" : "no",
        estado_comercial: ticketId ? String(fd.get("estado_comercial") || "") : "",
      });
      var send = function (extra) {
        if (selected.length > 1 || dates.length > 1) {
          return api("crear_eventos", Object.assign({
            eventos: dates.map(function (date) { return Object.assign({}, eventBase, { fecha_inicio: date + " " + startText, fecha_fin: date + " " + endText }); }),
            empleados: selected,
          }, extra));
        }
        return api("crear_evento", Object.assign({}, eventBase, { fecha_inicio: day + " " + startText, fecha_fin: day + " " + endText, id_empleado: selected[0] }, extra));
      };
      request = send({});
      return request.then(function (json) {
        var blocked = json && !json.success && json.data && json.data.bloqueado_vencidos;
        if (!blocked) return json;
        return window.confirm(String(json.message) + "\n\n¿Deseas crearlo de todas formas? Quedará registrado el bloqueo.") ? send({ permitir_vencidos: "1" }) : json;
      });
    }).then(function (json) {
      if (!json || !json.success) throw new Error((json && json.message) || "No se pudo guardar.");
      // Registrado en hora pasada: al cliente no se le avisa (el servidor tampoco le manda el correo).
      json._appointments = isCita && !past ? [{ id_ticket: ticketId, id_empleado: selected[0], categoria: category, titulo: base.titulo, ubicacion: location, lugar_cliente: location, fecha_inicio: day + " " + startText, fecha_fin: day + " " + endText, transporte_minutos: transport, es_cita: "si" }] : [];
      return json;
    }).catch(function (error) {
      window.Swal.hideLoading();
      window.Swal.showValidationMessage((error && error.message) || "No se pudo guardar.");
      return false;
    });
  }

  function afterSave(json, options) {
    notify("success", json.message || "Guardado en el calendario comercial.");
    var data = json.data || {};
    if (data.aviso_programado === false) {
      notify("warning", Number(data.creados || 0) > 1 ? "Los recordatorios se guardaron, pero algún aviso no se pudo programar." : "El recordatorio se guardó, pero no se pudo programar el aviso.", "Aviso pendiente");
    }
    if (json._appointments.length && typeof core.notifyCalendarAppointment === "function") {
      core.notifyCalendarAppointment(app, json._appointments).then(function (result) {
        if (result && Number(result.queued || 0) > 0) notify("success", result.queued + " notificación(es) WhatsApp encolada(s).", "WhatsApp");
        else if (result && (result.error || (result.errors && result.errors.length))) notify("error", result.error || result.errors[0], "WhatsApp");
      });
    }
    if (typeof options.onSaved === "function") options.onSaved(json);
  }

  function normalized(value) {
    return String(value == null ? "" : value).normalize("NFD").replace(/[̀-ͯ]/g, "").toLowerCase();
  }

  function ticketDetail(ticket) {
    return [ticket.inmueble ? "Inmueble " + ticket.inmueble : "", ticket.direccion, ticket.estado_comercial].filter(Boolean).join(" · ");
  }

  /** Buscador de tareas: guarda el _ID en el campo oculto id_ticket y avisa con onChange cuando cambia. */
  function ticketCombo(root, onChange) {
    var MAX_ROWS = 60;
    var PLACEHOLDER = "Buscar por número, cliente o inmueble";
    var hidden = root.querySelector('[name="id_ticket"]');
    var input = root.querySelector("[data-ticket-search]");
    var list = root.querySelector("[data-ticket-list]");
    var clear = root.querySelector("[data-ticket-clear]");
    var scroller = root.closest(".swal2-html-container") || root;
    var rows = [];
    var shown = [];
    var active = -1;

    function selected() {
      return rows.find(function (row) { return String(row._ID) === hidden.value; }) || null;
    }

    function sync() {
      var row = selected();
      input.value = row ? ticketLabel(row) : "";
      clear.hidden = !row;
    }

    function close() {
      list.hidden = true;
      active = -1;
      input.setAttribute("aria-expanded", "false");
      input.removeAttribute("aria-activedescendant");
    }

    function pick(id) {
      var changed = hidden.value !== id;
      hidden.value = id;
      sync();
      close();
      if (changed) onChange();
    }

    function highlight(index) {
      var options = list.querySelectorAll('[role="option"]');
      if (active >= 0 && options[active]) options[active].classList.remove("is-active");
      active = index;
      if (active < 0 || !options[active]) {
        input.removeAttribute("aria-activedescendant");
        return;
      }
      options[active].classList.add("is-active");
      options[active].scrollIntoView({ block: "nearest" });
      input.setAttribute("aria-activedescendant", options[active].id);
    }

    function place() {
      var limit = scroller.getBoundingClientRect();
      var box = input.getBoundingClientRect();
      var below = limit.bottom - box.bottom;
      var above = box.top - limit.top;
      var up = below < 260 && above > below;
      list.classList.toggle("is-up", up);
      list.style.maxHeight = Math.max(120, Math.min(260, (up ? above : below) - 10)) + "px";
    }

    function render(term) {
      var words = normalized(term).split(/\s+/).filter(Boolean);
      var matches = rows.filter(function (row) {
        var text = normalized([row.id_ticket, row._ID, row.solicitante, row.inmueble, row.direccion, row.asunto, row.tema_ayuda, row.estado_comercial].join(" "));
        return words.every(function (word) { return text.indexOf(word) !== -1; });
      });
      shown = matches.slice(0, MAX_ROWS);
      active = -1;
      input.removeAttribute("aria-activedescendant");
      var note = !rows.length ? "No hay tareas abiertas para esta persona." : (!matches.length ? "Sin resultados." : (matches.length > MAX_ROWS ? "Mostrando " + MAX_ROWS + " de " + matches.length + ". Escribe para acotar." : ""));
      list.innerHTML = shown.map(function (row, index) {
        var detail = ticketDetail(row);
        return '<li id="scm-cal-ticket-' + index + '" role="option" aria-selected="' + (String(row._ID) === hidden.value) + '" data-ticket-id="' + esc(row._ID) + '"><strong>#' + esc(row.id_ticket || row._ID) + (row.solicitante ? " · " + esc(row.solicitante) : "") + "</strong>" + (detail ? "<small>" + esc(detail) + "</small>" : "") + "</li>";
      }).join("") + (note ? '<li class="scm-cal-combo-note" role="presentation">' + esc(note) + "</li>" : "");
      list.hidden = false;
      input.setAttribute("aria-expanded", "true");
      place();
    }

    input.addEventListener("focus", function () {
      render("");
      input.select();
    });
    input.addEventListener("click", function () {
      if (list.hidden) render("");
    });
    input.addEventListener("input", function () { render(input.value); });
    input.addEventListener("blur", function () {
      if (!input.value.trim()) pick("");
      else { sync(); close(); }
    });
    input.addEventListener("keydown", function (event) {
      if (event.key === "ArrowDown" || event.key === "ArrowUp") {
        event.preventDefault();
        if (list.hidden) render("");
        if (!shown.length) return;
        var step = event.key === "ArrowDown" ? 1 : -1;
        highlight(active < 0 ? (step > 0 ? 0 : shown.length - 1) : (active + step + shown.length) % shown.length);
      } else if (event.key === "Enter") {
        event.preventDefault();
        if (!list.hidden && active >= 0) pick(String(shown[active]._ID));
      } else if (event.key === "Escape" && !list.hidden) {
        event.preventDefault();
        event.stopPropagation();
        sync();
        close();
      }
    });
    // Evita que el clic en la lista quite el foco antes de elegir.
    list.addEventListener("mousedown", function (event) { event.preventDefault(); });
    list.addEventListener("click", function (event) {
      var option = event.target.closest("[data-ticket-id]");
      if (option) pick(option.getAttribute("data-ticket-id"));
    });
    clear.addEventListener("click", function () { pick(""); });

    return {
      setRows: function (next, message) {
        rows = next;
        input.placeholder = message || PLACEHOLDER;
        if (hidden.value && !selected()) pick("");
        else sync();
      },
      setLoading: function () {
        input.placeholder = "Cargando tareas…";
      },
    };
  }

  function bindForm(popup, options, categories, state) {
    var form = popup.querySelector("[data-commercial-schedule-form]");
    var els = form.elements;
    var titleTouched = !!options.title;
    var agendaRequest = 0;
    var ticketRequest = 0;
    var keysLoaded = false;
    var barriosLoaded = false;
    var tickets = [];
    var comboRoot = popup.querySelector("[data-ticket-combo]");
    var combo = comboRoot ? ticketCombo(comboRoot, onTicket) : null;

    state.ticketId = function () {
      if (options.task) return options.task.pk;
      return els.id_ticket ? String(els.id_ticket.value || "") : "";
    };

    function selectedTicket() {
      var id = state.ticketId();
      return tickets.find(function (row) { return String(row._ID) === id; }) || null;
    }

    function autoTitle() {
      if (titleTouched) return;
      var kind = currentKind(form, state.kind);
      var category = els.id_categoria.selectedIndex > 0 ? els.id_categoria.options[els.id_categoria.selectedIndex].text : "";
      var ticket = options.task ? { number: options.task.ticket, requester: options.task.requester } : (selectedTicket() ? { number: selectedTicket().id_ticket || selectedTicket()._ID, requester: selectedTicket().solicitante } : null);
      if (kind === "recordatorio") return;
      els.titulo.value = ticket
        ? (options.task ? category || "Cita" : (kind === "cita" ? "Cita" : category || "Evento")) + " · Tarea #" + ticket.number + (ticket.requester ? " · " + ticket.requester : "")
        : category;
    }

    // En la tarea: la cita avisa al cliente; los demás eventos no. Con llaves se trae dónde están las del inmueble.
    function applyTaskCategory() {
      if (!options.task) return;
      var category = els.id_categoria.selectedIndex > 0 ? els.id_categoria.options[els.id_categoria.selectedIndex].text : "";
      var cita = !category || isCitaCategory(category);
      var hint = popup.querySelector("[data-form-category-hint]");
      if (hint) hint.textContent = !category ? "" : (cita ? "Se le avisa al cliente por WhatsApp y correo." : "Evento interno de la tarea: no se le avisa al cliente.");
      var confirm = window.Swal.getConfirmButton();
      if (confirm) confirm.textContent = cita ? "Agendar cita" : "Crear evento";
      // Desde la tarea la ubicación es solo barrio y ciudad (le llega al cliente): nunca la dirección del inmueble.
      var place = [options.task.barrio, options.task.barrio ? (options.task.city || "Cartagena") : ""].filter(Boolean).join(", ");
      var placeHint = popup.querySelector("[data-form-place-hint]");
      if (place && !els.ubicacion.value) els.ubicacion.value = place;
      if (placeHint) placeHint.textContent = cita ? "Solo barrio y ciudad: es lo que recibe el cliente, nunca la dirección." : "";
      if (!barriosLoaded) {
        barriosLoaded = true;
        api("barrios", {}).then(function (json) {
          var list = popup.querySelector("#scm-cal-barrios");
          if (list && json && json.success) list.innerHTML = rowsFrom(json).map(function (name) { return '<option value="' + esc(name + ", " + (options.task.city || "Cartagena")) + '"></option>'; }).join("");
        }).catch(function () { barriosLoaded = false; });
      }
      popup.querySelector("[data-form-title]").textContent = cita ? TITLES.cita : "Nuevo evento de la tarea";
      if (isKeysCategory(category) && !keysLoaded) {
        keysLoaded = true;
        api("llaves_tarea", { id_ticket: options.task.pk }).then(function (json) {
          var keys = json && json.success ? json.data : null;
          var lines = keys ? [
            keys.ubicacion ? "Llaves: " + keys.ubicacion : "",
            keys.donde ? "En dónde: " + keys.donde : "",
            keys.contacto || keys.telefono ? "Contacto de llaves: " + [keys.contacto, keys.telefono].filter(Boolean).join(" · ") : "",
          ].filter(Boolean) : [];
          if (hint) hint.textContent = lines.length ? "Llaves del inmueble #" + keys.codigo + ": " + lines.join(" · ") : "El inmueble de la tarea no tiene registrado dónde están las llaves.";
          if (lines.length && els.descripcion.value.indexOf(lines[0]) === -1) els.descripcion.value = (els.descripcion.value ? els.descripcion.value + "\n" : "") + lines.join("\n");
        }).catch(function () { keysLoaded = false; });
      }
    }

    // Inmuebles cotizados o ingresados en la tarea: se eligen los de la visita (ninguno viene marcado de entrada).
    function loadTaskProperties() {
      var box = popup.querySelector("[data-form-properties]");
      if (!options.task || !box) return;
      api("inmuebles_tarea", { id_ticket: options.task.pk }).then(function (json) {
        var rows = json && json.success ? rowsFrom(json) : [];
        if (!rows.length) return;
        var select = box.querySelector("[data-form-property-select]");
        select.innerHTML = rows.map(function (row) {
          return propertyOption(row, false);
        }).join("");
        box.hidden = false;
        if (window.SCMMultiSelect) {
          window.SCMMultiSelect.enhance(select);
          window.SCMMultiSelect.refresh(select);
        }
      }).catch(function () {});
    }

    function refreshTransportHint() {
      var hint = popup.querySelector("[data-form-transport-hint]");
      if (!hint) return;
      var cita = minutesOf(els.hora_inicio.value);
      var transport = transportOf(form);
      hint.textContent = transport > 0 && !isNaN(cita)
        ? "Sale a las " + hourLabel(Math.max(0, cita - transport)) + ": el evento ocupa la agenda desde esa hora. Al cliente se le avisa la hora de la cita, " + hourLabel(cita) + "."
        : "Si debe salir antes, el evento empieza en la agenda a la hora de salida; al cliente se le avisa la hora de la cita.";
    }

    function applyKind(isInitial) {
      var kind = currentKind(form, state.kind);
      popup.querySelector("[data-form-title]").textContent = TITLES[kind];
      popup.querySelector("[data-form-subtitle]").textContent = SUBTITLES[kind];
      form.classList.toggle("is-reminder", kind === "recordatorio");
      // El recordatorio no se vincula a tareas: la elegida antes de cambiar de tipo no le aplica.
      var linkedTicket = kind !== "recordatorio" && !!state.ticketId();
      form.classList.toggle("no-repeat", kind === "cita" || linkedTicket);
      if (els.ubicacion) els.ubicacion.required = kind !== "recordatorio";
      var statusField = popup.querySelector("[data-form-status]");
      if (statusField) statusField.hidden = !linkedTicket;
      var hint = popup.querySelector("[data-form-ticket-hint]");
      if (hint) hint.textContent = kind === "cita" && !state.ticketId() ? "Sin tarea no se avisa al cliente." : "";
      if (kind === "cita" && (!els.id_categoria.value || !isInitial)) {
        var cita = options.task ? taskDefaultCategoryId(categories, options.task) : citaCategoryId(categories);
        if (cita) els.id_categoria.value = cita;
      }
      var confirm = window.Swal.getConfirmButton();
      if (confirm) confirm.textContent = kind === "recordatorio" ? "Crear recordatorio" : (kind === "cita" ? "Agendar cita" : "Crear evento");
      autoTitle();
    }

    function refreshAgenda() {
      var wrap = form.querySelector("[data-commercial-schedule-agenda]");
      var ids = selectedEmployees(form, options);
      var day = els.fecha.value;
      var kind = currentKind(form, state.kind);
      var request = ++agendaRequest;
      if (!ids.length || !day || !els.hora_inicio.value || kind === "recordatorio") {
        wrap.innerHTML = "";
        return;
      }
      var start = timeOf(Math.max(0, minutesOf(els.hora_inicio.value) - transportOf(form)));
      var end = timeOf(Math.min(minutesOf(els.hora_inicio.value) + Number(els.duracion.value || 60), 23 * 60 + 59));
      Promise.all(ids.map(function (id) { return dayEvents(id, day); })).then(function (groups) {
        if (request !== agendaRequest) return;
        var rows = [].concat.apply([], groups);
        var busy = rows.filter(function (row) {
          return !isDone(row) && !isCancelled(row) && timeLabel(row.fecha_inicio) < end && timeLabel(row.fecha_fin || row.fecha_inicio) > start;
        });
        var status = busy.length
          ? '<div class="scm-calendar-availability-status is-busy"><strong>Horario ocupado</strong><span>' + busy.length + " evento(s) se cruzan con " + esc(start) + " - " + esc(end) + ".</span></div>"
          : '<div class="scm-calendar-availability-status is-free"><strong>Horario disponible</strong><span>Sin eventos entre ' + esc(start) + " y " + esc(end) + ".</span></div>";
        var list = rows.slice().sort(function (a, b) { return String(a.fecha_inicio).localeCompare(String(b.fecha_inicio)); }).map(function (row) {
          return '<li><b>' + esc(timeLabel(row.fecha_inicio)) + "</b> " + esc(row.titulo || "Evento") + (isCancelled(row) ? " <em>(cancelado)</em>" : "") + (ids.length > 1 ? ' <em>' + esc(employeeName(row.id_empleado)) + "</em>" : "") + "</li>";
        }).join("");
        wrap.innerHTML = status + (rows.length ? '<details class="scm-cal-day"><summary>Ver agenda del día (' + rows.length + ")</summary><ul>" + list + "</ul></details>" : "");
      }).catch(function () {
        if (request === agendaRequest) wrap.innerHTML = '<p class="scm-cal-hint">No se pudo consultar la agenda.</p>';
      });
    }

    function refreshTickets() {
      if (!combo) return;
      var ids = selectedEmployees(form, options);
      var wrap = popup.querySelector("[data-form-ticket]");
      var request = ++ticketRequest;
      wrap.hidden = options.multiple || ids.length !== 1;
      if (wrap.hidden) {
        tickets = [];
        combo.setRows([]);
        return;
      }
      combo.setLoading();
      api("obtener_tickets_funcionario", { id_empleado: ids[0] }).then(function (json) {
        if (request !== ticketRequest) return;
        tickets = rowsFrom(json);
        combo.setRows(tickets);
      }).catch(function () {
        if (request !== ticketRequest) return;
        tickets = [];
        combo.setRows([], "No se pudieron cargar las tareas");
      });
    }

    function onTicket() {
      var ticket = selectedTicket();
      if (ticket) {
        // La cita avisa al cliente con la ubicación: solo los eventos internos traen la dirección de la tarea.
        if (ticket.direccion && !els.ubicacion.value && currentKind(form, state.kind) !== "cita") els.ubicacion.value = ticket.direccion;
        els.estado_comercial.innerHTML = statusOptionsHtml(ticket.estado_comercial);
      }
      applyKind(true);
    }

    form.addEventListener("change", function (event) {
      var name = event.target.name;
      if (name === "kind") { applyKind(false); refreshAgenda(); }
      if (name === "id_categoria") { autoTitle(); applyTaskCategory(); }
      if (name === "hora_inicio" || name === "transporte_minutos") refreshTransportHint();
      if (name === "id_empleado" || name === "empleados") { refreshTickets(); refreshAgenda(); }
      if (name === "fecha" || name === "hora_inicio" || name === "duracion" || name === "transporte_minutos") refreshAgenda();
      if (name === "repetir") {
        popup.querySelector("[data-form-repeat-end]").hidden = !event.target.value;
        popup.querySelector("[data-form-repeat-days]").hidden = event.target.value !== "semanal";
      }
    });
    els.titulo.addEventListener("input", function () { titleTouched = els.titulo.value.trim() !== ""; });
    form.addEventListener("click", function (event) {
      var place = event.target.closest("[data-form-place]");
      if (place) {
        els.ubicacion.value = place.getAttribute("data-form-place");
      }
    });
    applyKind(true);
    applyTaskCategory();
    loadTaskProperties();
    refreshTransportHint();
    refreshTickets();
    refreshAgenda();
  }

  /**
   * opts: kind (cita|evento|recordatorio), task, date, start, end, title, description, employeeId, lockEmployee, multiple, onSaved.
   */
  function open(options) {
    options = options || {};
    if (!window.Swal) return;
    // Con un día ya pasado seleccionado, el formulario abre en hoy.
    if (!options.date || (!canCreatePast() && options.date < dateKey(createLimit()))) options.date = dateKey(new Date());
    if (!employees().length && !options.lockEmployee) {
      notify("error", "No hay funcionarios habilitados para el calendario comercial.");
      return;
    }
    var canAssign = !!config().calendar_can_assign_others;
    var me = currentEmployeeId();
    var ids = employees().map(function (row) { return String(row.id_empleado || ""); });
    var task = options.task || null;
    var employee = String(options.employeeId || (task && ids.indexOf(task.employeeId) !== -1 ? task.employeeId : "") || (ids.indexOf(me) !== -1 ? me : "") || "");
    if (!task && !canAssign) {
      options.lockEmployee = true;
      options.multiple = false;
      employee = me;
    }
    if (task) {
      // Desde la tarea la cita va siempre en la agenda del funcionario asignado.
      options.lockEmployee = true;
      options.multiple = false;
      employee = String(task.employeeId || me || "");
    }
    if (options.lockEmployee && !employee) employee = me;
    var kinds = options.multiple ? ["evento"] : (task ? ["cita"] : ["evento", "recordatorio"]);
    var state = { kinds: kinds, kind: kinds.indexOf(options.kind) !== -1 ? options.kind : kinds[0], employee: employee, ticketId: function () { return ""; } };
    loadCategories().then(function (categories) {
      if (task) {
        categories = taskCategories(categories);
      }
      if (!categories.length) throw new Error("No hay categorías habilitadas para el calendario comercial. Revisa Configuración › Calendario comercial.");
      return window.Swal.fire({
        title: "",
        html: formHtml(options, categories, state),
        width: 860,
        showCloseButton: true,
        showCancelButton: true,
        confirmButtonText: "Guardar",
        cancelButtonText: "Cancelar",
        focusConfirm: false,
        customClass: { popup: "scm-calendar-swal-popup scm-calendar-create-swal scm-cal-swal" },
        didOpen: function () { bindForm(window.Swal.getPopup(), options, categories, state); },
        preConfirm: function () { return save(window.Swal.getPopup(), options, state); },
      });
    }).then(function (result) {
      if (result && result.isConfirmed && result.value) afterSave(result.value, options);
    }).catch(function (error) {
      notify("error", (error && error.message) || "No se pudo abrir el formulario.");
    });
  }

  // ── Reporte comercial al cerrar ──

  function prepareReport(eventId) {
    return api("preparar_reporte_comercial", { id_evento: eventId }).then(function (json) {
      return json && json.success ? json.data : { habilitado: false };
    });
  }

  // Opción de inmueble para las burbujas: en la lista, código y título con el propietario y la dirección debajo; en la
  // burbuja, solo código y barrio (el texto completo queda de tooltip).
  function propertyOption(row, selected) {
    var code = "#" + (row.codigo || row.id);
    var title = String(row.titulo || "Inmueble");
    var chip = code + " · " + (row.barrio || (title.length > 28 ? title.slice(0, 27) + "…" : title));
    var detail = [row.propietario ? "Propietario: " + row.propietario : "Sin propietario registrado", row.direccion, row.estado && row.estado !== "Publico" ? row.estado : ""].filter(Boolean).join(" · ");
    return '<option value="' + esc(row.id) + '"' + (selected ? " selected" : "") + ' data-chip="' + esc(chip) + '" data-detail="' + esc(detail) + '">' + esc(code + " · " + title) + "</option>";
  }

  // Igual que CalendarCommercialReport::describesActivity: sin "Realizado" ni puntuación quedan al menos 15 caracteres.
  function describesActivity(text) {
    var rest = String(text || "").replace(/(^|[^a-záéíóúñ])realizad[oa]s?(?=$|[^a-záéíóúñ])/gi, "$1").replace(/[\s.,;:!?¡¿\-–—_()"'“”]+/g, " ").trim();
    return rest.length >= 15;
  }

  function transportMoney(value) { return "$" + Number(value || 0).toLocaleString("es-CO"); }

  // Zonas lejanas (Configuración › Transporte por zona): donde toca tomar moto se elige la zona y el trayecto; el valor lo
  // pone el servidor con la configuración.
  function transportQuestionHtml(base, zones) {
    var options = [{ value: "no", label: "No" }];
    if (base > 0) {
      options.push({ value: "ida", label: "Sí, un trayecto · " + transportMoney(base) });
      options.push({ value: "ida_vuelta", label: "Sí, ida y vuelta · " + transportMoney(base * 2) });
    }
    if (zones.length) options.push({ value: "zona", label: "Zona lejana (moto)" });
    return '<fieldset class="scm-seg-field"><span>¿Deseas cobrar transporte? <b>*</b></span><div class="scm-cal-chips scm-cal-days">' + options.map(function (option) {
      return '<label><input type="radio" name="transporte" value="' + option.value + '"><span>' + esc(option.label) + "</span></label>";
    }).join("") + "</div></fieldset>" +
      (zones.length ? '<div data-report-zone hidden>' +
        field("Zona lejana <b>*</b>", '<select class="scm-select" name="zona"><option value="">Selecciona la zona</option>' + zones.map(function (zone) {
          return '<option value="' + esc(zone.id) + '" data-valor="' + esc(String(zone.valor)) + '">' + esc(zone.nombre) + " · " + esc(transportMoney(zone.valor)) + " por trayecto</option>";
        }).join("") + "</select>") +
        '<fieldset class="scm-seg-field"><span>Trayecto <b>*</b></span><div class="scm-cal-chips scm-cal-days">' +
        '<label><input type="radio" name="trayecto" value="ida"><span data-zone-trip="1">Un trayecto</span></label>' +
        '<label><input type="radio" name="trayecto" value="ida_vuelta"><span data-zone-trip="2">Ida y vuelta</span></label></div></fieldset>' +
        '<small class="scm-cal-hint" data-report-zone-hint>La zona queda escrita en el reporte para quien paga.</small></div>' : "");
  }

  function openReport(options) {
    var report = options.report || {};
    var known = {};
    (report.inmuebles || []).forEach(function (row) { known[String(row.id)] = row; });
    var maxProperties = Number(report.max_inmuebles || 5);
    function optionsHtml(selected) {
      selected = selected || [];
      return Object.keys(known).map(function (id) {
        return propertyOption(known[id], selected.indexOf(id) !== -1);
      }).join("");
    }
    window.Swal.fire({
      title: "",
      width: 640,
      showCloseButton: true,
      showCancelButton: true,
      confirmButtonText: "Guardar reporte y finalizar",
      cancelButtonText: "Cancelar",
      focusConfirm: false,
      customClass: { popup: "scm-calendar-swal-popup scm-calendar-create-swal scm-cal-swal" },
      html: '<div class="scm-calendar-create-shell scm-cal-shell"><div class="scm-cal-head"><strong>Finalizar evento #' + esc(options.eventId) + "</strong><span>" + esc(options.title || "") + " · Este evento requiere reporte comercial. Si cancelas, sigue pendiente.</span></div>" +
        '<form class="scm-cal-form" data-commercial-report-form autocomplete="off">' +
        // Evento creado sin tarea: se elige la tarea para traer sus inmuebles y dejar el reporte con ella.
        (Array.isArray(report.tareas) ? field("Tarea", '<select class="scm-select" name="id_ticket" data-report-task><option value="">Sin tarea</option>' + report.tareas.map(function (task) {
          return '<option value="' + esc(task.id) + '">#' + esc(task.id) + " · " + esc([task.solicitante, task.direccion || task.tema].filter(Boolean).join(" · ")) + "</option>";
        }).join("") + "</select>") +
          '<small class="scm-cal-hint" data-report-task-hint>' + (report.tareas.length ? "El evento se creó sin tarea: elige la suya y aparecen sus inmuebles." : "El funcionario no tiene tareas abiertas: busca el inmueble.") + "</small>" : "") +
        field("Tipo de reporte", '<select class="scm-select" name="tipo_reporte">' + (report.tipos_permitidos || []).map(function (type) {
          return '<option value="' + esc(type) + '"' + (type === report.tipo_predeterminado ? " selected" : "") + ">" + esc(type) + "</option>";
        }).join("") + "</select>") +
        (report.solo_tarea
          ? '<small class="scm-cal-hint">Solo los inmuebles de la tarea (cotizados o ingresados).</small>'
          : field("Buscar inmueble", '<input class="scm-input" data-report-search placeholder="Código, propietario, título o dirección">') +
            '<small class="scm-cal-hint" data-report-status>' + (report.evento && report.evento.id_ticket
              ? ((report.inmuebles || []).length ? "Arriba están los inmuebles de la tarea #" + esc(report.evento.id_ticket) + "; busca si es otro." : "La tarea #" + esc(report.evento.id_ticket) + " no tiene inmuebles vinculados: búscalo por código, título o dirección.")
              : "Busca el inmueble por código, propietario, título o dirección. Salen todos, también los arrendados.") + "</small>") +
        field("Inmuebles", '<select class="scm-select" name="id_inmueble" multiple data-close-on-pick data-placeholder="Buscar por código, barrio o propietario" data-report-properties>' + optionsHtml() + "</select>") +
        '<small class="scm-cal-hint">' + (report.captacion ? "Si ya está ingresado, elígelo. Si aún no, deja el inmueble vacío y escribe abajo la dirección visitada." : "Elige todos los que se mostraron en la visita (hasta " + maxProperties + "): cada uno queda con su historial. Obligatorio solo si cobras transporte.") + "</small>" +
        // Captación: el inmueble por captar todavía no existe en el inventario; el transporte se cobra con su dirección.
        (report.captacion ? '<div data-report-capture>' + field("Dirección del inmueble visitado", '<input class="scm-input" name="direccion_captacion" maxlength="200" placeholder="Ej.: Cra 45 #22-10, apto 301, barrio Manga">') +
          '<small class="scm-cal-hint">Para cobrar transporte sin inmueble ingresado: queda escrita en el reporte para quien paga.</small></div>' : "") +
        transportQuestionHtml(Number(report.valor_transporte || 0), report.zonas || []) +
        field("¿Qué se hizo? <b>*</b>", '<textarea class="scm-textarea" name="observacion" rows="3" placeholder="Ej.: Visita al apto con el cliente; le gustó y pidió cotizar. Quedamos de llamar el viernes."></textarea>') +
        '<small class="scm-cal-hint" data-report-result-hint>Cuenta qué pasó (al menos 15 caracteres), se cobre o no transporte: no basta “Realizado”.</small>' +
        "</form></div>",
      didOpen: function () {
        var popup = window.Swal.getPopup();
        var search = popup.querySelector("[data-report-search]");
        var status = popup.querySelector("[data-report-status]");
        var select = popup.querySelector('[name="id_inmueble"]');
        var timer = 0;
        var pickedProperties = function () { return Array.prototype.filter.call(select.options, function (option) { return option.selected; }).map(function (option) { return option.value; }); };
        // Rehace la lista sin perder lo elegido (y la versión con burbujas, si la hay).
        var rebuild = function (selected) {
          select.innerHTML = optionsHtml(selected);
          if (window.SCMMultiSelect) window.SCMMultiSelect.refresh(select);
          select.dispatchEvent(new Event("change"));
        };
        // Los elegidos al agendar la cita vienen marcados; si no, la tarea con un solo inmueble lo trae elegido.
        var scheduled = (report.inmuebles_elegidos || []).map(String).filter(function (id) { return !!known[id]; });
        if (scheduled.length) rebuild(scheduled);
        else if ((report.inmuebles || []).length === 1) rebuild([String(report.inmuebles[0].id)]);
        var captureBox = popup.querySelector("[data-report-capture]");
        if (captureBox) {
          var syncCapture = function () { captureBox.hidden = pickedProperties().length > 0; };
          select.addEventListener("change", syncCapture);
          syncCapture();
        }
        var zoneBox = popup.querySelector("[data-report-zone]");
        var taskSelect = popup.querySelector("[data-report-task]");
        if (taskSelect) {
          var taskHint = popup.querySelector("[data-report-task-hint]");
          taskSelect.addEventListener("change", function () {
            if (!taskSelect.value) return;
            var picked = taskSelect.value;
            taskHint.textContent = "Cargando los inmuebles de la tarea #" + picked + "…";
            api("inmuebles_tarea_reporte", { id_evento: options.eventId, id_ticket: picked }).then(function (json) {
              if (!json || json.success === false) throw new Error((json && json.message) || "No se pudieron traer los inmuebles de la tarea.");
              if (taskSelect.value !== picked) return;
              var rows = rowsFrom(json);
              // Los de la tarea primero; los que ya se habían buscado siguen en la lista.
              var previous = known;
              var current = pickedProperties();
              known = {};
              rows.forEach(function (row) { known[String(row.id)] = row; });
              Object.keys(previous).forEach(function (id) { if (!known[id]) known[id] = previous[id]; });
              rebuild(current.length ? current : (rows.length === 1 ? [String(rows[0].id)] : []));
              taskHint.textContent = rows.length ? rows.length + " inmueble(s) de la tarea #" + picked + " al inicio de la lista." : "La tarea #" + picked + " no tiene inmuebles cotizados ni ingresados: busca el inmueble.";
            }).catch(function (error) { taskHint.textContent = error.message; });
          });
          // Un inmueble ingresado por una captación trae su tarea (el servidor también la vincula al guardar).
          select.addEventListener("change", function () {
            var first = known[pickedProperties()[0]];
            if (taskSelect.value || !first || !first.tarea || !taskSelect.querySelector('option[value="' + first.tarea + '"]')) return;
            taskSelect.value = first.tarea;
            taskHint.textContent = "El inmueble es de la tarea #" + first.tarea + ": el reporte queda con ella.";
          });
          // Captación sin tarea: si el funcionario tiene una sola tarea de captación abierta, viene elegida.
          if (report.tarea_sugerida && taskSelect.querySelector('option[value="' + report.tarea_sugerida + '"]')) {
            taskSelect.value = String(report.tarea_sugerida);
            taskSelect.dispatchEvent(new Event("change"));
          }
        }
        if (zoneBox) {
          var zoneSelect = zoneBox.querySelector('[name="zona"]');
          var syncZone = function () {
            var picked = popup.querySelector('[name="transporte"]:checked');
            zoneBox.hidden = !picked || picked.value !== "zona";
            var option = zoneSelect.options[zoneSelect.selectedIndex];
            var value = option ? Number(option.getAttribute("data-valor") || 0) : 0;
            zoneBox.querySelectorAll("[data-zone-trip]").forEach(function (label) {
              var times = Number(label.getAttribute("data-zone-trip"));
              label.textContent = (times === 1 ? "Un trayecto" : "Ida y vuelta") + (value ? " · " + transportMoney(value * times) : "");
            });
          };
          popup.querySelectorAll('[name="transporte"]').forEach(function (input) { input.addEventListener("change", syncZone); });
          zoneSelect.addEventListener("change", syncZone);
          // El inmueble de un barrio de zona lejana trae la zona elegida (el servidor no acepta otra para ese inmueble).
          var zoneHint = zoneBox.querySelector("[data-report-zone-hint]");
          var propertySelect = popup.querySelector('[name="id_inmueble"]');
          var applyPropertyZone = function () {
            // En una visita a varios inmuebles manda la zona del primero que esté en una.
            var row = pickedProperties().map(function (id) { return known[id]; }).filter(function (item) { return item && item.zona; })[0];
            var zone = row && row.zona ? row.zona : "";
            Array.prototype.forEach.call(zoneSelect.options, function (option) { option.disabled = !!zone && option.value !== "" && option.value !== zone; });
            if (zone) {
              zoneSelect.value = zone;
              var radio = popup.querySelector('[name="transporte"][value="zona"]');
              if (radio) radio.checked = true;
              zoneHint.textContent = "El barrio del inmueble (" + (row.barrio || "") + ") está en esta zona. Queda escrita en el reporte para quien paga.";
            } else {
              zoneHint.textContent = "La zona queda escrita en el reporte para quien paga.";
            }
            syncZone();
          };
          propertySelect.addEventListener("change", applyPropertyZone);
          applyPropertyZone();
        }
        if (!search) return;
        var latest = 0;
        var listText = function (text) {
          select.dataset.empty = text;
          if (window.SCMMultiSelect) window.SCMMultiSelect.refresh(select);
        };
        // pick: desde «Buscar inmueble» el primero queda elegido; escribiendo en «Inmuebles» se elige de la lista.
        var searchFor = function (term, pick) {
          window.clearTimeout(timer);
          var turn = ++latest;
          if (term.length < 2) { listText("Escribe el código, propietario, título o dirección."); return; }
          listText("Buscando…");
          timer = window.setTimeout(function () {
            status.textContent = "Buscando...";
            api("buscar_inmuebles_reporte", { id_evento: options.eventId, termino: term }).then(function (json) {
              if (turn !== latest) return;
              if (!json || json.success === false) throw new Error("No se pudo buscar.");
              var rows = rowsFrom(json);
              var current = pickedProperties();
              rows.forEach(function (row) { known[String(row.id)] = row; });
              select.dataset.empty = "No se encontraron inmuebles con «" + term + "».";
              rebuild(current.length || !pick ? current : (rows[0] ? [String(rows[0].id)] : []));
              status.textContent = rows.length ? rows.length + " inmueble(s) encontrado(s)." : "No se encontraron inmuebles.";
            }).catch(function () {
              if (turn !== latest) return;
              status.textContent = "No se pudo buscar.";
              listText("No se pudo buscar. Intenta de nuevo.");
            });
          }, 300);
        };
        select.dataset.empty = "Escribe el código, propietario, título o dirección.";
        search.addEventListener("input", function () { searchFor(search.value.trim(), true); });
        // El buscador del propio campo «Inmuebles» solo filtraba lo ya cargado: escribir ahí un código decía «Sin
        // coincidencias» aunque el inmueble existiera. Ahora busca en todos, igual que el de arriba.
        popup.addEventListener("input", function (event) {
          var box = select.nextElementSibling;
          if (box && event.target.classList.contains("scm-ms-input") && box.contains(event.target)) searchFor(event.target.value.trim(), false);
        });
      },
      preConfirm: function () {
        var form = window.Swal.getPopup().querySelector("[data-commercial-report-form]");
        if (!form.reportValidity()) return false;
        var fd = new FormData(form);
        var propertyIds = fd.getAll("id_inmueble").map(String).filter(Boolean);
        var propertyId = propertyIds[0] || "";
        if (propertyIds.length > maxProperties) {
          window.Swal.showValidationMessage("Una visita se reporta con hasta " + maxProperties + " inmuebles.");
          return false;
        }
        if (!fd.get("transporte")) {
          window.Swal.showValidationMessage("Indica si deseas cobrar transporte.");
          return false;
        }
        if (fd.get("transporte") === "zona" && (!fd.get("zona") || !fd.get("trayecto"))) {
          window.Swal.showValidationMessage("Elige la zona lejana y si fue un trayecto o ida y vuelta.");
          return false;
        }
        // El inmueble se pide solo si se cobra transporte: no toda cita se cobra.
        var captureAddress = report.captacion && !propertyId ? String(fd.get("direccion_captacion") || "").trim() : "";
        if (fd.get("transporte") !== "no" && ((report.tipos_con_inmueble || ["Visita"]).indexOf(String(fd.get("tipo_reporte"))) !== -1 || report.inmueble_obligatorio) && !propertyId) {
          if (!report.captacion) {
            window.Swal.showValidationMessage("Para cobrar transporte debes seleccionar el inmueble.");
            return false;
          }
          if (captureAddress.length < 6) {
            window.Swal.showValidationMessage("Selecciona el inmueble o, si aún no está ingresado, escribe la dirección del inmueble visitado.");
            var addressInput = form.querySelector('[name="direccion_captacion"]');
            if (addressInput) addressInput.focus();
            return false;
          }
        }
        // Todo reporte cuenta qué se hizo, se cobre o no transporte (igual que en el servidor): no basta "Realizado".
        var result = String(fd.get("observacion") || "").trim();
        if (!describesActivity(result)) {
          window.Swal.showValidationMessage("Cuenta qué se hizo en la actividad (al menos 15 caracteres, no solo “Realizado”).");
          form.querySelector('[name="observacion"]').focus();
          return false;
        }
        window.Swal.showLoading();
        return api("cambiar_estado", {
          id_evento: options.eventId,
          observacion: result,
          reporte: {
            tipo_reporte: String(fd.get("tipo_reporte") || ""),
            transporte: String(fd.get("transporte")),
            zona: fd.get("transporte") === "zona" ? String(fd.get("zona") || "") : "",
            trayecto: fd.get("transporte") === "zona" ? String(fd.get("trayecto") || "") : "",
            id_inmueble: propertyId,
            id_inmuebles: propertyIds,
            direccion_captacion: captureAddress,
            id_ticket: String(fd.get("id_ticket") || ""),
            id_cotizacion: propertyIds.length === 1 && known[propertyId] ? known[propertyId].id_cotizacion : "",
          },
        }).then(function (json) {
          if (!json || !json.success) throw new Error((json && json.message) || "No se pudo finalizar el evento.");
          return json;
        }).catch(function (error) {
          window.Swal.hideLoading();
          window.Swal.showValidationMessage(error.message);
          return false;
        });
      },
    }).then(function (result) {
      if (!result.isConfirmed || !result.value) {
        if (typeof options.returnTo === "function") window.setTimeout(options.returnTo, 80);
        return;
      }
      notify("success", result.value.message || "Evento finalizado.");
      if (typeof options.onSaved === "function") options.onSaved();
    });
  }

  /**
   * Marcar realizado fuera del calendario (popup de la tarea). Igual que openCompleteEventPopup de admin-dashboard-runtime.js:
   * si el evento exige reporte comercial (transporte e inmueble) se cierra con ese formulario; si no, con la observación.
   * options: { eventId, title, onSaved, returnTo }
   */
  function complete(options) {
    options = options || {};
    var eventId = String(options.eventId || "");
    if (!eventId || !window.Swal) return;
    prepareReport(eventId).catch(function () { return { habilitado: false }; }).then(function (report) {
      if (report && report.habilitado) {
        openReport({ eventId: eventId, report: report, title: options.title || "", returnTo: options.returnTo, onSaved: options.onSaved });
        return;
      }
      window.Swal.fire({
        title: "",
        width: 560,
        showCloseButton: true,
        showCancelButton: true,
        confirmButtonText: "Marcar realizado",
        cancelButtonText: "Cancelar",
        focusConfirm: false,
        customClass: { popup: "scm-calendar-swal-popup scm-calendar-create-swal scm-cal-swal" },
        html: '<div class="scm-calendar-create-shell scm-cal-shell"><div class="scm-cal-head"><strong>Marcar realizado el evento #' + esc(eventId) + "</strong><span>" + esc(options.title || "") + "</span></div>" +
          '<form class="scm-cal-form" data-commercial-complete-form autocomplete="off">' +
          field("Observación de cierre <b>*</b>", '<textarea class="scm-textarea" name="observacion" rows="3" required>Realizado</textarea>') +
          "</form></div>",
        preConfirm: function () {
          var form = window.Swal.getPopup().querySelector("[data-commercial-complete-form]");
          var observation = String(new FormData(form).get("observacion") || "").trim();
          if (!observation) {
            window.Swal.showValidationMessage("La observación es obligatoria.");
            return false;
          }
          window.Swal.showLoading();
          return api("cambiar_estado", { id_evento: eventId, observacion: observation }).then(function (json) {
            if (json && json.data && json.data.requiere_reporte) {
              throw new Error("Este evento requiere reporte comercial. Vuelve a intentarlo.");
            }
            if (!json || !json.success) throw new Error((json && json.message) || "No se pudo marcar el evento como realizado.");
            return json;
          }).catch(function (error) {
            window.Swal.hideLoading();
            window.Swal.showValidationMessage(error.message);
            return false;
          });
        },
      }).then(function (result) {
        if (!result.isConfirmed || !result.value) {
          if (typeof options.returnTo === "function") window.setTimeout(options.returnTo, 80);
          return;
        }
        notify("success", result.value.message || "Evento marcado como realizado.");
        if (typeof options.onSaved === "function") options.onSaved();
      });
    });
  }

  /**
   * Cancelar un evento que no se hizo (el cliente canceló o no se sabe si habrá nueva fecha): no queda como realizado ni como
   * pendiente vencido, y en la tarea queda el motivo. Si al final se hace, se traslada. options: { eventId, title, onSaved, returnTo }
   */
  function cancel(options) {
    options = options || {};
    var eventId = String(options.eventId || "");
    if (!eventId || !window.Swal) return;
    var reasons = ["El cliente canceló la cita", "No se sabe si se reprograma", "El cliente no llegó"];
    window.Swal.fire({
      title: "",
      width: 560,
      showCloseButton: true,
      showCancelButton: true,
      confirmButtonText: "Cancelar evento",
      cancelButtonText: "Volver",
      focusConfirm: false,
      customClass: { popup: "scm-calendar-swal-popup scm-calendar-create-swal scm-cal-swal" },
      html: '<div class="scm-calendar-create-shell scm-cal-shell"><div class="scm-cal-head"><strong>Cancelar el evento #' + esc(eventId) + "</strong><span>" + esc(options.title || "") + "</span></div>" +
        '<form class="scm-cal-form" data-commercial-cancel-form autocomplete="off">' +
        '<p class="scm-cal-hint">No queda como realizado ni como pendiente, no pide reporte ni cobra transporte. Sirve también si se marcó realizado por error (salvo que ya tenga reporte comercial). Si después se hace, trasládalo a la nueva fecha.</p>' +
        '<div class="scm-cal-chips">' + reasons.map(function (reason) { return '<button type="button" data-cancel-reason="' + esc(reason) + '">' + esc(reason) + "</button>"; }).join("") + "</div>" +
        field("Motivo <b>*</b>", '<textarea class="scm-textarea" name="motivo" rows="3" required placeholder="Por qué no se hace el evento"></textarea>') +
        "</form></div>",
      didOpen: function () {
        var popup = window.Swal.getPopup();
        popup.addEventListener("click", function (event) {
          var chip = event.target.closest("[data-cancel-reason]");
          if (chip) popup.querySelector('[name="motivo"]').value = chip.getAttribute("data-cancel-reason");
        });
      },
      preConfirm: function () {
        var reason = String(window.Swal.getPopup().querySelector('[name="motivo"]').value || "").trim();
        if (!reason) {
          window.Swal.showValidationMessage("Escribe por qué se cancela el evento.");
          return false;
        }
        window.Swal.showLoading();
        return api("cancelar_evento", { id_evento: eventId, motivo: reason }).then(function (json) {
          if (!json || !json.success) throw new Error((json && json.message) || "No se pudo cancelar el evento.");
          return json;
        }).catch(function (error) {
          window.Swal.hideLoading();
          window.Swal.showValidationMessage(error.message);
          return false;
        });
      },
    }).then(function (result) {
      if (!result.isConfirmed || !result.value) {
        if (typeof options.returnTo === "function") window.setTimeout(options.returnTo, 80);
        return;
      }
      notify("success", result.value.message || "Evento cancelado.");
      if (typeof options.onSaved === "function") options.onSaved();
    });
  }

  window.SCMCommercialCalendarForm = { open: open, cancel: cancel, api: api, rowsFrom: rowsFrom, prepareReport: prepareReport, openReport: openReport, complete: complete, isBeforeCreateLimit: isBeforeCreateLimit, canCreatePast: canCreatePast, createLimitMessage: CREATE_LIMIT_MESSAGE };
})();
