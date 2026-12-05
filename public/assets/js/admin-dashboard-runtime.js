(function () {
  "use strict";
  var core = window.SCMAdminCore;
  if (!core) {
    console.error("SCMAdminCore no esta disponible.");
    return;
  }
  var parseRuntime = core.parseRuntime;
  var escHtml = core.escHtml;
  var scmNotify = core.scmNotify;
  var bindTabs = core.bindTabs;
  var findRootFromNode = core.findRootFromNode;
  var getCaseModal = core.getCaseModal;
  var openIframeModal = core.openIframeModal;
  var closeCaseModal = core.closeCaseModal;
  var openPropertyLocationEditor = core.openPropertyLocationEditor;
  var openPropertyLocationStandaloneEditor = core.openPropertyLocationStandaloneEditor;
  var renderTicketDocumentRow = core.renderTicketDocumentRow;
  var renderTicketDocumentFields = core.renderTicketDocumentFields;
  var renderPasteEvidenceBox = core.renderPasteEvidenceBox || function () { return ""; };
  var renderNotifyTargets = core.renderNotifyTargets;
  function notifyCalendarAppointment(root, appointments) {
    var helper = window.SCMAdminCore && window.SCMAdminCore.notifyCalendarAppointment;
    if (typeof helper === "function") {
      return helper(root, appointments);
    }
    console.warn("SCM calendar cita notify: helper no disponible.");
    return Promise.resolve({ queued: 0, skipped: Array.isArray(appointments) ? appointments.length : 0, error: "Helper no disponible" });
  }

  function showCalendarNotificationResult(result) {
    result = result || {};
    var queued = Number(result.queued || 0);
    var skipped = Number(result.skipped || 0);
    var error = String(result.error || "").trim();
    var errors = Array.isArray(result.errors) ? result.errors.filter(Boolean) : [];
    if (queued > 0) {
      showToast("success", queued + " notificación" + (queued === 1 ? "" : "es") + " WhatsApp encolada" + (queued === 1 ? "" : "s") + ".");
      return;
    }
    if (error || errors.length) {
      showToast("error", error || errors[0] || "No se pudieron encolar las notificaciones WhatsApp.");
      return;
    }
    if (skipped > 0) {
      showToast("warning", "No se encoló WhatsApp: revisa si el ticket/funcionario tiene celular.");
    }
  }
  var getLlavesDetailPayload = core.getLlavesDetailPayload;
  var getConsultorEntregaDetailPayload = core.getConsultorEntregaDetailPayload;
  var openStandaloneDetail = core.openStandaloneDetail;
  function initRoot(root) {
    if (!root || root.dataset.scmInit === "1") {
      return;
    }

    var runtime = parseRuntime(root);
    if (!runtime) {
      return;
    }

    root.dataset.scmInit = "1";

    bindTabs(root, runtime);

    // ── Guide modal (new tabbed version) ────────────────────────────
    var guideBtn = root.querySelector("#scm-open-guide");
    var guideModal = document.getElementById("scm-guide-modal");
    var guideClose = document.getElementById("scm-close-guide");

    function openGuideModal() {
      if (!guideModal) return;
      guideModal.classList.add("open");
      guideModal.setAttribute("aria-hidden", "false");
    }
    function closeGuideModal() {
      if (!guideModal) return;
      guideModal.classList.remove("open");
      guideModal.setAttribute("aria-hidden", "true");
    }

    if (guideBtn) {
      guideBtn.addEventListener("click", function () {
        openGuideModal();
        // Load active CRUD pane on first open
        var activePane = guideModal.querySelector(".scm-go-pane.active");
        if (activePane) {
          var paneId = activePane.id;
          if (paneId === "scm-go-pane-correspondencias") scmGoLoad("gcd");
          else if (paneId === "scm-go-pane-respuestas") scmGoLoad("grt");
          else if (paneId === "scm-go-pane-articulos") scmGoLoad("gac");
        }
      });
    }
    if (guideClose) {
      guideClose.addEventListener("click", closeGuideModal);
    }
    if (guideModal) {
      guideModal.addEventListener("click", function (e) {
        if (e.target === guideModal) closeGuideModal();
      });
    }

    var caseModal = getCaseModal(root);
    if (caseModal) {
      caseModal.addEventListener("click", function (e) {
        if (e.target === caseModal) {
          e.preventDefault();
        }
      });
    }

    document.addEventListener("keydown", function (e) {
      if (e.key !== "Escape") {
        return;
      }
      var openModal = root.querySelector("#scm-case-modal.open");
      if (openModal || root.querySelector("#scm-admin-ticket-modal.open")) {
        e.preventDefault();
      }
    });

    var ajaxUrl = runtime.ajaxUrl || "";
    var nonce = runtime.nonce || "";
    var config = runtime.config || {};
    var actions = runtime.actions || {};

    var actionMant = actions.mant || "";
    var actionSeg = actions.seg || "";
    var actionNote = actions.nota || "";
    var actionTicketResponse = actions.ticket_response || "";
    var actionCotizacionResponse = actions.cotizacion_response || "";
    var actionPostponeTicket = actions.postpone_ticket || "";
    var actionStatusTickets = actions.status_tickets || "";
    var actionMyTickets = actions.my_tickets || "";
    var actionCotizacionesMantenimiento =
      actions.cotizaciones_mantenimiento || "";
    var actionDeleteCotizacion = actions.delete_cotizacion || "";
    var actionActivateTicket = actions.activate_ticket || "";
    var actionCloseTicket = actions.close_ticket || "";
    var actionContactsUpdate = actions.contacts_update || "";
    var actionSavePropertyLocation = actions.save_property_location || "";
    var actionTrasladarCaso = actions.trasladar_caso || "";
    var actionContratosArrendamiento = actions.contratos_arrendamiento || "";
    var actionContratoRecibido = actions.contrato_recibido || "";
    var actionContratosArrendamientoFallback =
      actions.preventivas_pendientes || "";
    var actionCrearTicketAdministrativo =
      actions.crear_ticket_administrativo || "";
    var actionDashboardPermissionsRead =
      actions.dashboard_permissions_read || "";
    var actionDashboardPermissionsSave =
      actions.dashboard_permissions_save || "";
    var actionAdminNotificationsRecipients =
      actions.admin_notifications_recipients || "";
    var actionAdminNotificationsSend = actions.admin_notifications_send || "";
    var actionAdminNotificationsImport =
      actions.admin_notifications_import || "";
    var actionAdminDueCalendar = actions.admin_due_calendar || "";
    var actionAdminDueCase = actions.admin_due_case || "";
    var actionAdminDueSettingsSave = actions.admin_due_settings_save || "";
    var calendarAppUrl = String(
      (config && config.calendar_app_url) || "",
    ).replace(/\/+$/, "");
    var calendarApiUrl = String(
      (config && config.calendar_api_url) || "",
    );

    function buildCalendarUrl(path) {
      var cleanPath = String(path || "").trim();
      if (!cleanPath) {
        cleanPath = "/";
      }
      if (/^https?:\/\//i.test(cleanPath)) {
        return cleanPath;
      }
      if (cleanPath.charAt(0) !== "/") {
        cleanPath = "/" + cleanPath;
      }
      return calendarAppUrl + cleanPath;
    }

    function openCalendarPath(path, title) {
      openIframeModal(buildCalendarUrl(path), title || "Calendario", false);
    }

    function initCalendarPanel(target) {
      var scope = target && target.querySelectorAll ? target : root;
      var panels = [];
      if (target && target.matches && target.matches("[data-scm-calendar-panel]")) {
        panels = [target];
      } else {
        panels = Array.prototype.slice.call(scope.querySelectorAll("[data-scm-calendar-panel]"));
      }
      panels.forEach(initSingleCalendarPanel);
    }
    window.initCalendarPanel = initCalendarPanel;
    document.addEventListener("scm:init-calendar", function (ev) {
      initCalendarPanel(ev && ev.detail ? ev.detail.target : null);
    });

    function initSingleCalendarPanel(panel) {
      if (!panel || panel.getAttribute("data-scm-calendar-init") === "1") {
        return;
      }
      panel.setAttribute("data-scm-calendar-init", "1");
      var panelAppUrl = String(panel.getAttribute("data-calendar-app-url") || "").replace(/\/+$/, "");
      var panelApiUrl = String(panel.getAttribute("data-calendar-api-url") || "");
      if (panelAppUrl) calendarAppUrl = panelAppUrl;
      if (panelApiUrl) calendarApiUrl = panelApiUrl;
      var calendarMode = String(panel.getAttribute("data-calendar-mode") || "team").trim();
      var calendarView = String(panel.getAttribute("data-calendar-view") || "month").trim();
      var isDueCalendar = calendarView === "pending";
      var lockCurrentEmployee = panel.getAttribute("data-calendar-lock-current") === "1" || calendarMode === "personal";

      var filterForm = panel.querySelector("[data-scm-calendar-filters]");
      var layerFilterForm = panel.querySelector("[data-scm-calendar-layer-filters]");
      var dueSettingsForm = panel.querySelector("[data-scm-calendar-due-settings]");
      var dueTypeFilterForm = panel.querySelector("[data-scm-calendar-due-type-filter]");
      var dueBreakdownWrap = panel.querySelector("[data-scm-calendar-due-breakdown]");
      var eventsWrap = panel.querySelector("[data-scm-calendar-events]");
      var pendingInlineWrap = panel.querySelector("[data-scm-calendar-pending-inline]");
      var monthGrid = panel.querySelector("[data-scm-calendar-grid]");
      var titleEl = panel.querySelector("[data-scm-calendar-title]");
      var dayTitleEl = panel.querySelector("[data-scm-calendar-day-title]");
      var daySubtitleEl = panel.querySelector("[data-scm-calendar-day-subtitle]");
      var spinner = panel.querySelector("[data-scm-calendar-spinner]");
      var totalEl = panel.querySelector("[data-scm-calendar-total]");
      var pendingEl = panel.querySelector("[data-scm-calendar-pending]");
      var doneEl = panel.querySelector("[data-scm-calendar-done]");
      var todayEl = panel.querySelector("[data-scm-calendar-today]");
      var dueNavCountEl = root.querySelector("[data-scm-calendar-due-nav-count]");
      var pendingActionCountEl = panel.querySelector("[data-scm-calendar-pending-action-count]");
      var upcomingWrap = panel.querySelector("[data-scm-calendar-upcoming]");
      var upcomingAllBtn = panel.querySelector("[data-scm-calendar-upcoming-all]");
      var showAllUpcoming = false;
      var allowedCargos = String(panel.getAttribute("data-calendar-allowed-cargos") || "").split(",").map(function (v) { return v.trim(); }).filter(Boolean);
      var allowedEmployees = parseCalendarEmployees(panel.getAttribute("data-calendar-employees-json") || "[]");
      var currentCalendarEmployeeId = String(panel.getAttribute("data-calendar-current-employee-id") || "").trim();
      if (!allowedEmployees.length && Array.isArray(config.calendar_allowed_funcionarios)) {
        allowedEmployees = config.calendar_allowed_funcionarios;
      }
      if (!currentCalendarEmployeeId && config.calendar_current_employee_id) {
        currentCalendarEmployeeId = String(config.calendar_current_employee_id || "").trim();
      }
      var allowedEmployeeIds = {};
      var categories = [];
      var allCalendarCategories = [];
      var categoriesById = {};
      var currentMonth = startOfMonth(new Date());
      var selectedDay = toDateKey(new Date());
      var calendarEventsRaw = [];
      var calendarEvents = [];
      var calendarDueAllEvents = [];
      var calendarDueSummaryGroups = [];
      var calendarPendingRows = [];
      var calendarDueStats = null;
      var calendarDueSettings = {};
      var popupAgendaRequestId = 0;
      var pendingActionRequestId = 0;
      var ticketCacheByEmployee = {};
      var calendarNativeCaseCache = {};
      var calendarNativeCasePromiseByTicket = {};
      var calendarContractCache = {};
      var holidayCache = {};
      var calendarBootstrapPromise = null;
      var calendarDisplayMode = "month";
      var weekSlotSelection = null;
      var weekQuickPopover = null;
      var WEEK_SLOT_MINUTES = 15;
      var LAST_MINUTE_OF_DAY = 24 * 60 - 1;
      var WEEK_DEFAULT_EVENT_MINUTES = 30;
      var WEEK_DAY_START_MINUTES = 0;
      var WEEK_DAY_END_MINUTES = 24 * 60;

      panel.querySelectorAll("[data-scm-calendar-open-path]").forEach(function (btn) {
        btn.addEventListener("click", function () {
          openCalendarPath(btn.getAttribute("data-scm-calendar-open-path") || "/", btn.getAttribute("data-iframe-title") || "Calendario");
        });
      });

      rebuildAllowedEmployeeMap();

      function calendarApi(action, payload, method) {
        var options = {
          method: method || (payload ? "POST" : "GET"),
          credentials: "same-origin",
        };
        options.headers = { "X-SCM-Nonce": nonce };
        if (payload) {
          options.headers["Content-Type"] = "application/json";
          options.body = JSON.stringify(payload);
        }
        return fetch(calendarApiUrl + encodeURIComponent(action), options).then(function (r) {
          return r.text().then(function (body) {
            try {
              var json = JSON.parse(body);
              if (json && !json.success && json.data && json.data.error_detail) {
                json.message = (json.message || "Error del calendario.") + " Detalle: " + json.data.error_detail + (json.data.error_id ? " (Referencia: " + json.data.error_id + ")" : "");
              }
              return json;
            } catch (err) {
              var responseError = new Error("No se pudo confirmar la respuesta del calendario (HTTP " + r.status + "). Revisa si el elemento ya aparece en el calendario antes de volver a guardarlo.");
              responseError.calendarResponseInvalid = true;
              throw responseError;
            }
          });
        });
      }

      function dashboardAjax(action, payload) {
        var fd = new FormData();
        fd.set("action", action || "");
        fd.set("nonce", nonce);
        Object.keys(payload || {}).forEach(function (key) {
          fd.set(key, payload[key]);
        });
        return fetch(ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" })
          .then(function (response) { return response.json(); })
          .then(function (json) {
            if (!json || !json.success) {
              throw new Error((json && json.data && json.data.message) || "No se pudo completar la solicitud.");
            }
            return json.data || {};
          });
      }

      // Alias de las utilidades del tablero administrativo que reutiliza el motor del calendario.
      var dashboardAction = dashboardAjax;

      function dashboardDueTotal(rows) {
        return (Array.isArray(rows) ? rows : []).filter(function (row) {
          return String((row && row.estado) || "").toLowerCase() === "vencido";
        }).length;
      }

      function elevateDashboardDueCaseModal() {}

      function parseCalendarEmployees(raw) {
        try {
          var parsed = JSON.parse(raw || "[]");
          return Array.isArray(parsed) ? parsed : [];
        } catch (err) {
          return [];
        }
      }

      function rebuildAllowedEmployeeMap() {
        allowedEmployeeIds = {};
        allowedEmployees.forEach(function (employee) {
          var id = getEmployeeId(employee);
          if (id) allowedEmployeeIds[id] = true;
        });
      }

      function getEmployeeId(row) {
        return String((row && (row.id_empleado || row.id || row._ID || row.funcionario_id)) || "").trim();
      }

      function getEventEmployeeId(row) {
        return String((row && (row.id_empleado || row.funcionario_id || row.empleado_id)) || "").trim();
      }

      function employeeDisplayLabel(row, fallbackId) {
        fallbackId = String(fallbackId || "").trim();
        var raw = String((row && (row.nombre || row.name || row.empleado || row.funcionario || row.label || row.nombre_empleado)) || fallbackId || "Funcionario").trim();
        raw = raw.replace(/^\s*\d+\s*[-–]\s*/u, "");
        raw = raw.replace(/\s*\(\s*\d+\s*\)\s*$/u, "");
        raw = raw.replace(/\s+ID\s+\d+\s*$/iu, "");
        return raw || "Funcionario";
      }

      function getCategoryId(row) {
        return String((row && (row.id_categoria || row.categoria_id)) || "").trim();
      }

      function calendarItemKind(row) {
        var raw = String((row && (row.tipo_item || row.tipo || row.kind || "")) || "").toLowerCase().trim();
        if (!raw && row && row.source_table) {
          var source = String(row.source_table || "").toLowerCase();
          if (source.indexOf("tareas") !== -1) raw = "tarea";
          if (source.indexOf("recordatorios") !== -1) raw = "recordatorio";
        }
        if (raw === "task") return "tarea";
        if (raw === "reminder") return "recordatorio";
        return raw === "tarea" || raw === "recordatorio" ? raw : "evento";
      }

      function calendarItemKindLabel(row) {
        var kind = calendarItemKind(row);
        if (kind === "tarea") return "Tarea";
        if (kind === "recordatorio") return "Recordatorio";
        return "Evento";
      }

      function dueTypeKey(rowOrType) {
        var raw = typeof rowOrType === "string"
          ? rowOrType
          : String((rowOrType && rowOrType.tipo_vencimiento) || "");
        return String(raw || "otros").toLowerCase().replace(/[^a-z0-9_-]+/g, "_") || "otros";
      }

      function dueTypeTheme(rowOrType) {
        var key = dueTypeKey(rowOrType);
        var themes = {
          preventiva_sin_enviar: { color: "#2563eb", bg: "#eff6ff", text: "#1d4ed8", border: "#bfdbfe" },
          ticket_preventiva_sin_cita: { color: "#0f766e", bg: "#ecfdf5", text: "#0f766e", border: "#99f6e4" },
          preventiva_cita_sin_realizar: { color: "#7c3aed", bg: "#f5f3ff", text: "#6d28d9", border: "#ddd6fe" },
          cotizacion_sin_enviar: { color: "#f59e0b", bg: "#fffbeb", text: "#92400e", border: "#fde68a" },
          cotizacion_enviada_sin_respuesta: { color: "#dc2626", bg: "#fef2f2", text: "#b91c1c", border: "#fecaca" },
          preventiva_pendiente: { color: "#0891b2", bg: "#ecfeff", text: "#0e7490", border: "#a5f3fc" },
          servicios_publicos_pendientes: { color: "#0284c7", bg: "#f0f9ff", text: "#0369a1", border: "#bae6fd" },
          tarea_atrasada: { color: "#dc2626", bg: "#fef2f2", text: "#b91c1c", border: "#fecaca" },
          tarea_por_vencer: { color: "#f59e0b", bg: "#fffbeb", text: "#92400e", border: "#fde68a" },
          tarea_seguimiento: { color: "#2563eb", bg: "#eff6ff", text: "#1d4ed8", border: "#bfdbfe" },
          actualizacion_inmueble: { color: "#7c3aed", bg: "#f5f3ff", text: "#6d28d9", border: "#ddd6fe" },
          aviso_retoque: { color: "#0f766e", bg: "#ecfdf5", text: "#0f766e", border: "#99f6e4" },
          aviso_nuevo: { color: "#0891b2", bg: "#ecfeff", text: "#0e7490", border: "#a5f3fc" },
          precaptacion_llamada: { color: "#ea580c", bg: "#fff7ed", text: "#9a3412", border: "#fed7aa" },
        };
        var theme = themes[key] || { color: "#475569", bg: "#f8fafc", text: "#334155", border: "#cbd5e1" };
        if (typeof rowOrType !== "string" && rowOrType && rowOrType.color) {
          theme = Object.assign({}, theme, { color: String(rowOrType.color || theme.color) });
        }
        return Object.assign({ key: key }, theme);
      }

      function dueTypeStyleAttr(theme) {
        theme = theme || dueTypeTheme("");
        return '--due-color:' + escHtml(theme.color) + ';--due-bg:' + escHtml(theme.bg) + ';--due-text:' + escHtml(theme.text) + ';--due-border:' + escHtml(theme.border) + ';';
      }

      function calendarItemIsDone(row) {
        var estado = String((row && row.estado) || "").toLowerCase().trim();
        return estado === "si" || estado === "realizada" || estado === "finalizado" || estado === "enviado" || estado === "cancelada" || estado === "cancelado";
      }

      function calendarItemStatusLabel(row) {
        var estado = String((row && row.estado) || "").toLowerCase().trim();
        var kind = calendarItemKind(row);
        if (kind === "tarea") {
          if (estado === "realizada") return "Realizada";
          if (estado === "cancelada") return "Cancelada";
          if (estado === "en_proceso") return "En proceso";
          return "Pendiente";
        }
        if (kind === "recordatorio") {
          if (estado === "finalizado") return "Finalizado";
          if (estado === "enviado") return "Enviado";
          if (estado === "cancelado") return "Cancelado";
          if (estado === "programado") return "Programado";
          return "Pendiente";
        }
        if (estado === "cancelado") return "Cancelado";
        return calendarItemIsDone(row) ? "Realizado" : "Pendiente";
      }

      function fillEmployeeOptions(selects, rows, firstLabel) {
        selects.forEach(function (select) {
          var current = lockCurrentEmployee
            ? (currentCalendarEmployeeId || select.value || (rows.length ? getEmployeeId(rows[0]) : ""))
            : (select.value || currentCalendarEmployeeId || "");
          if (current && !rows.some(function (row) { return getEmployeeId(row) === current; })) {
            current = lockCurrentEmployee ? current : (rows.length ? getEmployeeId(rows[0]) : "");
          }
          select.innerHTML = '<option value="">' + (lockCurrentEmployee ? "Mi calendario" : firstLabel) + "</option>";
          rows.forEach(function (row) {
            var id = getEmployeeId(row);
            var name = employeeDisplayLabel(row, id);
            if (!id) return;
            var option = document.createElement("option");
            option.value = id;
            option.textContent = name || "Funcionario";
            select.appendChild(option);
          });
          var hasCurrentOption = Array.prototype.slice.call(select.options || []).some(function (option) {
            return option.value === current;
          });
          if (lockCurrentEmployee && current && !hasCurrentOption) {
            var currentOption = document.createElement("option");
            currentOption.value = current;
            currentOption.textContent = "Funcionario actual";
            select.appendChild(currentOption);
          }
          if (current) select.value = current;
          if (lockCurrentEmployee) {
            select.disabled = true;
            select.setAttribute("aria-disabled", "true");
            select.setAttribute("title", "Este calendario se carga con el funcionario de tu sesión.");
          }
        });
      }

      function applyCalendarEmployeeOptions(rows, currentEmployeeId) {
        rows = Array.isArray(rows) ? rows : [];
        if (!rows.length) {
          return;
        }
        allowedEmployees = rows;
        if (currentEmployeeId) {
          currentCalendarEmployeeId = String(currentEmployeeId || "").trim();
        }
        rebuildAllowedEmployeeMap();
        fillEmployeeOptions(
          Array.prototype.slice.call(panel.querySelectorAll("[data-scm-calendar-filter-employees]")),
          allowedEmployees,
          lockCurrentEmployee ? "Mi calendario" : "Todo el equipo",
        );
        enforceLockedEmployeeFilter();
      }

      function enforceLockedEmployeeFilter() {
        if (!lockCurrentEmployee || !filterForm || !currentCalendarEmployeeId) return;
        var employeeField = filterForm.querySelector('[name="id_empleado"]');
        if (employeeField) {
          employeeField.value = currentCalendarEmployeeId;
        }
      }

      function fillCategoryOptions(select, rows, firstLabel) {
        if (!select) return;
        var current = select.value || "";
        select.innerHTML = '<option value="">' + firstLabel + "</option>";
        rows.forEach(function (row) {
          var id = String(row.id || row._ID || row.id_categoria || "").trim();
          var name = String(row.nombre || row.categoria || id).trim();
          if (!id) return;
          var option = document.createElement("option");
          option.value = id;
          option.textContent = name;
          select.appendChild(option);
        });
        if (current) select.value = current;
      }

      function calendarCategoryLabel(row) {
        return String((row && (row.nombre || row.categoria || row.name || row.id || row._ID || row.id_categoria)) || "").trim();
      }

      function isAdministrativeCalendarCategory(row) {
        var name = normalizeText(calendarCategoryLabel(row));
        if (!name) return false;
        var commercialTerms = [
          "comercial",
          "captacion",
          "captado",
          "recaptado",
          "prospect",
          "mostrando",
          "contactado",
          "entregado",
          "por publicar",
          "publicar",
          "en cierre",
          "en busqueda",
          "venta",
          "banco",
          "aseguradora",
        ];
        if (commercialTerms.some(function (term) { return name.indexOf(term) !== -1; })) return false;
        var adminTerms = [
          "administr",
          "preventiva",
          "correctiva",
          "revision",
          "mantenimiento",
          "servicio",
          "cita",
          "inspeccion",
          "contrato",
          "inmueble",
          "pendiente",
          "visita",
          "recibo",
        ];
        return adminTerms.some(function (term) { return name.indexOf(term) !== -1; });
      }

      function calendarAdminCategories() {
        return categories;
      }

      function formatDateTime(value) {
        var raw = String(value || "").replace("T", " ");
        if (!raw) return "-";
        return raw.replace(/^(\d{4})-(\d{2})-(\d{2})\s+(\d{2}:\d{2}).*$/, "$3/$2/$1 $4");
      }

      function datePartFromDateTime(value) {
        return String(value || "").replace("T", " ").slice(0, 10);
      }

      function timePartFromDateTime(value) {
        var match = String(value || "").replace("T", " ").match(/\s(\d{2}:\d{2})/);
        return match ? match[1] : "";
      }

      function toDateKey(date) {
        return date.getFullYear() + "-" + String(date.getMonth() + 1).padStart(2, "0") + "-" + String(date.getDate()).padStart(2, "0");
      }

      function eventDateKey(row) {
        return String(row && row.fecha_inicio ? row.fecha_inicio : "").slice(0, 10);
      }

      function startOfMonth(date) {
        return new Date(date.getFullYear(), date.getMonth(), 1);
      }

      function endOfMonth(date) {
        return new Date(date.getFullYear(), date.getMonth() + 1, 0);
      }

      function monthLabel(date) {
        return date.toLocaleDateString("es-CO", { month: "long", year: "numeric" });
      }

      function monthRange(date) {
        return { from: toDateKey(startOfMonth(date)), to: toDateKey(endOfMonth(date)) };
      }

      function dateFromKey(value) {
        var parts = String(value || "").slice(0, 10).split("-");
        if (parts.length !== 3) return null;
        var date = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
        return Number.isNaN(date.getTime()) ? null : date;
      }

      function startOfWeek(date) {
        var d = new Date(date || new Date());
        var weekday = d.getDay();
        d.setDate(d.getDate() + (weekday === 0 ? -6 : 1 - weekday));
        d.setHours(0, 0, 0, 0);
        return d;
      }

      function weekRange(date) {
        var start = startOfWeek(date || new Date());
        return { from: toDateKey(start), to: toDateKey(addDays(start, 6)) };
      }

      function dayRange(date) {
        var key = toDateKey(date || new Date());
        return { from: key, to: key };
      }

      function activeCalendarRange() {
        if (calendarDisplayMode === "day") {
          return dayRange(dateFromKey(selectedDay) || currentMonth || new Date());
        }
        if (calendarDisplayMode === "week") {
          return weekRange(dateFromKey(selectedDay) || currentMonth || new Date());
        }
        return monthRange(currentMonth);
      }

      function weekLabel(date) {
        var start = startOfWeek(date || new Date());
        var end = addDays(start, 6);
        var sameMonth = start.getMonth() === end.getMonth() && start.getFullYear() === end.getFullYear();
        if (sameMonth) {
          return String(start.getDate()).padStart(2, "0") + " - " + String(end.getDate()).padStart(2, "0") + " de " +
            end.toLocaleDateString("es-CO", { month: "long", year: "numeric" });
        }
        return start.toLocaleDateString("es-CO", { day: "2-digit", month: "long" }).replace(/\./g, "") +
          " - " + end.toLocaleDateString("es-CO", { day: "2-digit", month: "long", year: "numeric" }).replace(/\./g, "");
      }

      function dayViewLabel(date) {
        var d = date || new Date();
        return d.toLocaleDateString("es-CO", { day: "2-digit", month: "long", year: "numeric" }).replace(/\./g, "");
      }

      function timeFromMinutes(minutes) {
        minutes = Math.max(0, Math.min(23 * 60 + 59, Number(minutes) || 0));
        var hour = Math.floor(minutes / 60);
        var minute = minutes % 60;
        return String(hour).padStart(2, "0") + ":" + String(minute).padStart(2, "0");
      }

      function displayHourFromMinutes(minutes) {
        var hour = Math.floor((Number(minutes) || 0) / 60);
        var suffix = hour >= 12 ? "PM" : "AM";
        var displayHour = hour % 12 || 12;
        return displayHour + " " + suffix;
      }

      function calendarDayTitle(value) {
        var parts = String(value || "").slice(0, 10).split("-");
        if (parts.length !== 3) return value || "Selecciona un dia";
        var date = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
        if (Number.isNaN(date.getTime())) return value || "Selecciona un dia";
        return capitalizeFirst(date.toLocaleDateString("es-CO", {
          weekday: "long",
          day: "2-digit",
          month: "short",
        }).replace(/\./g, ""));
      }

      function shortMonthLabel(value) {
        var parts = String(value || "").slice(0, 10).split("-");
        if (parts.length !== 3) return "";
        var date = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
        if (Number.isNaN(date.getTime())) return "";
        return date.toLocaleDateString("es-CO", { month: "short" }).replace(/\./g, "").slice(0, 3).toUpperCase();
      }

      function capitalizeFirst(value) {
        value = String(value || "");
        return value ? value.charAt(0).toUpperCase() + value.slice(1) : "";
      }

      function addDays(date, days) {
        var d = new Date(date);
        d.setDate(d.getDate() + days);
        return d;
      }

      function nextMonday(date) {
        var d = new Date(date);
        var diff = (8 - d.getDay()) % 7;
        d.setDate(d.getDate() + diff);
        return d;
      }

      function easterSunday(year) {
        var a = year % 19;
        var b = Math.floor(year / 100);
        var c = year % 100;
        var d = Math.floor(b / 4);
        var e = b % 4;
        var f = Math.floor((b + 8) / 25);
        var g = Math.floor((b - f + 1) / 3);
        var h = (19 * a + b - d - g + 15) % 30;
        var i = Math.floor(c / 4);
        var k = c % 4;
        var l = (32 + 2 * e + 2 * i - h - k) % 7;
        var m = Math.floor((a + 11 * h + 22 * l) / 451);
        var month = Math.floor((h + l - 7 * m + 114) / 31);
        var day = ((h + l - 7 * m + 114) % 31) + 1;
        return new Date(year, month - 1, day);
      }

      function addHoliday(map, date, name) {
        map[toDateKey(date)] = name;
      }

      function colombiaHolidays(year) {
        if (holidayCache[year]) return holidayCache[year];
        var map = {};
        addHoliday(map, new Date(year, 0, 1), "Año Nuevo");
        addHoliday(map, nextMonday(new Date(year, 0, 6)), "Reyes Magos");
        addHoliday(map, nextMonday(new Date(year, 2, 19)), "San José");
        addHoliday(map, new Date(year, 4, 1), "Día del Trabajo");
        addHoliday(map, nextMonday(new Date(year, 5, 29)), "San Pedro y San Pablo");
        addHoliday(map, new Date(year, 6, 20), "Independencia de Colombia");
        addHoliday(map, new Date(year, 7, 7), "Batalla de Boyacá");
        addHoliday(map, nextMonday(new Date(year, 7, 15)), "Asunción de la Virgen");
        addHoliday(map, nextMonday(new Date(year, 9, 12)), "Día de la Raza");
        addHoliday(map, nextMonday(new Date(year, 10, 1)), "Todos los Santos");
        addHoliday(map, nextMonday(new Date(year, 10, 11)), "Independencia de Cartagena");
        addHoliday(map, new Date(year, 11, 8), "Inmaculada Concepción");
        addHoliday(map, new Date(year, 11, 25), "Navidad");
        var easter = easterSunday(year);
        addHoliday(map, addDays(easter, -3), "Jueves Santo");
        addHoliday(map, addDays(easter, -2), "Viernes Santo");
        addHoliday(map, nextMonday(addDays(easter, 39)), "Ascensión del Señor");
        addHoliday(map, nextMonday(addDays(easter, 60)), "Corpus Christi");
        addHoliday(map, nextMonday(addDays(easter, 68)), "Sagrado Corazón");
        holidayCache[year] = map;
        return map;
      }

      function holidayForDateKey(key) {
        var year = parseInt(String(key || "").slice(0, 4), 10);
        if (!year) return "";
        return colombiaHolidays(year)[key] || "";
      }

      function calendarRichTextHtml(value) {
        var html = escHtml(value || "");
        html = html
          .replace(/\r?\n/g, "<br>")
          .replace(/&lt;\/?br\s*\/?&gt;/gi, "<br>")
          .replace(/&lt;b&gt;/gi, "<strong>")
          .replace(/&lt;\/b&gt;/gi, "</strong>")
          .replace(/&lt;strong&gt;/gi, "<strong>")
          .replace(/&lt;\/strong&gt;/gi, "</strong>");
        return html;
      }

      function normalizeText(value) {
        return String(value || "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase();
      }

      function formatDateForMessage(value) {
        var parts = String(value || "").split("-");
        if (parts.length !== 3) return value || "";
        return parts[2] + "/" + parts[1] + "/" + parts[0];
      }

      function formatTimeForMessage(value) {
        var pieces = String(value || "").split(":");
        var hour = parseInt(pieces[0] || "0", 10);
        var minute = pieces[1] || "00";
        if (Number.isNaN(hour)) return value || "";
        var suffix = hour >= 12 ? "p. m." : "a. m.";
        var displayHour = hour % 12 || 12;
        return String(displayHour).padStart(2, "0") + ":" + minute + " " + suffix;
      }

      function buildPreventiveDescription(categoryName, dateValue, startValue, endValue) {
        if (!categoryName || !dateValue || !startValue || !endValue) return "";
        return "Por medio de la presente, le confirmo que he dispuesto de un espacio con el propósito de reunirnos, ya sea de forma presencial o por medios virtuales, a fin de atender cualquier inquietud o asunto pendiente.\n\nEn cumplimiento de " +
          categoryName +
          ", se ha programado una visita y/o reunión, la cual ha quedado agendada para el día " +
          formatDateForMessage(dateValue) +
          ", de " +
          formatTimeForMessage(startValue) +
          " a " +
          formatTimeForMessage(endValue) +
          ". En caso de no ser posible contar con su atención en la fecha indicada, le agradecemos nos lo comunique por este mismo medio con al menos 3 horas de antelación.";
      }

      function buildRescheduleDescription(title, dateValue, startValue, endValue, observation) {
        if (!title || !dateValue || !startValue || !endValue) return "";
        return "Por medio de la presente, se informa que la cita " +
          title +
          " fue reprogramada para el día " +
          formatDateForMessage(dateValue) +
          ", de " +
          formatTimeForMessage(startValue) +
          " a " +
          formatTimeForMessage(endValue) +
          "." +
          (observation ? "\n\nMotivo: " + observation : "");
      }

      function isCalendarAppointmentCategoryName(categoryName) {
        var name = normalizeText(categoryName);
        return name.indexOf("preventiva") !== -1 || name.indexOf("correctiva") !== -1;
      }

      function extractRows(payload) {
        if (Array.isArray(payload)) return payload;
        if (!payload) return [];
        if (Array.isArray(payload.data)) return payload.data;
        if (payload.data && Array.isArray(payload.data.data)) return payload.data.data;
        if (payload.data && Array.isArray(payload.data.eventos)) return payload.data.eventos;
        if (Array.isArray(payload.eventos)) return payload.eventos;
        if (Array.isArray(payload.rows)) return payload.rows;
        return [];
      }

      function filterRowsByAllowedEmployees(rows) {
        if (!Object.keys(allowedEmployeeIds).length) return rows;
        return rows.filter(function (row) {
          return !!allowedEmployeeIds[getEventEmployeeId(row)];
        });
      }

      function activeCalendarScope() {
        if (lockCurrentEmployee) return "mine";
        var checked = layerFilterForm ? layerFilterForm.querySelector('input[name="calendar_scope"]:checked') : null;
        return checked ? String(checked.value || "team") : (calendarMode === "personal" ? "mine" : "team");
      }

      function activeCalendarTypes() {
        if (!layerFilterForm) return ["evento", "recordatorio"];
        return Array.prototype.slice.call(layerFilterForm.querySelectorAll('input[name="item_type"]:checked'))
          .map(function (input) { return String(input.value || "").trim(); })
          .filter(Boolean);
      }

      function activeCalendarStatuses() {
        if (!layerFilterForm) return ["pending", "completed"];
        return Array.prototype.slice.call(layerFilterForm.querySelectorAll('input[name="item_status"]:checked'))
          .map(function (input) { return String(input.value || "").trim(); })
          .filter(Boolean);
      }

      function setEmployeeFilterValue(value) {
        var employeeField = filterForm ? filterForm.querySelector('[name="id_empleado"]') : null;
        if (!employeeField) return;
        employeeField.value = String(value || "");
      }

      function syncCalendarLayerScope() {
        if (!layerFilterForm || !currentCalendarEmployeeId) return;
        var scope = activeCalendarScope();
        if (scope === "mine") {
          setEmployeeFilterValue(currentCalendarEmployeeId);
        } else if (!lockCurrentEmployee && calendarMode !== "personal") {
          var employeeField = filterForm ? filterForm.querySelector('[name="id_empleado"]') : null;
          if (employeeField && String(employeeField.value || "") === currentCalendarEmployeeId) {
            employeeField.value = "";
          }
        }
      }

      function rowMatchesCalendarLayers(row) {
        var types = activeCalendarTypes();
        var statuses = activeCalendarStatuses();
        var kind = calendarItemKind(row);
        var status = calendarItemIsDone(row) ? "completed" : "pending";
        if (types.indexOf(kind) === -1) return false;
        if (statuses.indexOf(status) === -1) return false;
        if (activeCalendarScope() === "mine" && currentCalendarEmployeeId) {
          return getEventEmployeeId(row) === currentCalendarEmployeeId;
        }
        return true;
      }

      function visibleCalendarItemWord(count) {
        var types = activeCalendarTypes();
        if (types.length === 1) {
          if (types[0] === "tarea") return count === 1 ? " tarea" : " tareas";
          if (types[0] === "recordatorio") return count === 1 ? " recordatorio" : " recordatorios";
          return count === 1 ? " evento" : " eventos";
        }
        return count === 1 ? " item" : " items";
      }

      function applyCalendarLayerFilters() {
        if (isDueCalendar) return;
        calendarEvents = calendarEventsRaw.filter(rowMatchesCalendarLayers);
        calendarDueStats = null;
        renderKpis(calendarEvents);
        updateFilterCategories(calendarEventsRaw);
        renderCalendarGrid();
        renderSelectedDay();
        renderUpcoming();
      }

      function updateFilterCategories(rows) {
        var select = filterForm ? filterForm.querySelector("[data-scm-calendar-filter-categories]") : null;
        if (!select) return;
        var current = select.value || "";
        var used = {};
        rows.forEach(function (row) {
          var id = getCategoryId(row);
          if (id) used[id] = true;
        });
        var hasUsed = Object.keys(used).length > 0;
        var available = calendarAdminCategories().filter(function (row) {
          var id = String(row.id || row._ID || row.id_categoria || "").trim();
          return !hasUsed || !!used[id] || id === current;
        });
        fillCategoryOptions(select, available, "Todas");
        if (current) select.value = current;
      }

      function renderKpis(rows) {
        if (isDueCalendar) {
          var dueStats = computeDueStats(rows || calendarEvents);
          var dueTotal = Number(dueStats.total || 0);
          var dueNavTotal = dashboardDueTotal(calendarDueAllEvents, calendarDueSummaryGroups);
          if (totalEl) totalEl.textContent = String(dueTotal);
          if (pendingEl) pendingEl.textContent = String(dueTotal);
          if (doneEl) doneEl.textContent = String(Number(dueStats.vencidos || 0));
          if (todayEl) todayEl.textContent = String(Number(dueStats.hoy || 0));
          if (dueNavCountEl) {
            dueNavCountEl.textContent = String(dueNavTotal);
            dueNavCountEl.hidden = dueNavTotal <= 0;
          }
          return;
        }
        var todayKey = toDateKey(new Date());
        var pending = rows.filter(function (row) { return !calendarItemIsDone(row); }).length;
        // Un evento cancelado no se hizo: no suma como pendiente ni como realizado.
        var done = rows.filter(function (row) { return calendarItemIsDone(row) && String(row.estado || "").toLowerCase().trim() !== "cancelado"; }).length;
        var todayCount = rows.filter(function (row) { return eventDateKey(row) === todayKey; }).length;
        if (totalEl) totalEl.textContent = String(rows.length || 0);
        if (pendingEl) pendingEl.textContent = String(pending || 0);
        if (doneEl) doneEl.textContent = String(done || 0);
        if (todayEl) todayEl.textContent = String(todayCount || 0);
        refreshPendingActionCount();
      }

      // "Sin cerrar" cuenta lo mismo que muestra su popup: los eventos vencidos del funcionario, no los pendientes del mes.
      function refreshPendingActionCount() {
        if (!pendingActionCountEl) return;
        var requestId = ++pendingActionRequestId;
        var apply = function (total) {
          if (requestId !== pendingActionRequestId) return;
          pendingActionCountEl.textContent = String(total);
          pendingActionCountEl.style.display = total > 0 ? "" : "none";
        };
        var employeeId = selectedEmployeeFromFilter();
        if (!employeeId) {
          apply(0);
          return;
        }
        calendarApi("listar_pendientes_vencidos", { id_empleado: employeeId }).then(function (json) {
          apply(json && json.success ? filterRowsByAllowedEmployees(extractRows(json.data || [])).length : 0);
        }).catch(function () { apply(0); });
      }

      function dueCaseAttrsHtml(caseData) {
        caseData = caseData || {};
        var map = dueCaseAttrMap();
        return Object.keys(map).map(function (key) {
          return ' data-' + map[key] + '="' + escHtml(String(caseData[key] || "")) + '"';
        }).join("");
      }

      function dueCaseAttrMap() {
        return {
          ticket: "ticket",
          ticket_pk: "ticket-pk",
          asunto: "asunto",
          estado: "estado",
          admin: "admin",
          prioridad: "prioridad",
          magnitud_caso: "magnitud-caso",
          perturbacion: "perturbacion",
          justificacion_perturbacion: "justificacion-perturbacion",
          valor_bonificacion: "valor-bonificacion",
          area_afectada: "area-afectada",
          resumen_calculo_perturbacion: "resumen-calculo-perturbacion",
          departamento: "departamento",
          tema: "tema",
          contrato: "contrato",
          inmueble: "inmueble",
          id_inmueble_web: "id-inmueble-web",
          id_inmueble_data: "id-inmueble-data",
          barrio: "barrio",
          direccion: "direccion",
          creado: "creado",
          empleado: "empleado",
          empleado_id: "empleado-id",
          propietario: "propietario",
          correo_propietario: "correo-propietario",
          celular_propietario: "celular-propietario",
          indicativo_propietario: "indicativo-propietario",
          arrendatario: "arrendatario",
          correo_arrendatario: "correo-arrendatario",
          celular_arrendatario: "celular-arrendatario",
          indicativo_arrendatario: "indicativo-arrendatario",
          ticket_url: "ticket-url",
          cotizacion_id: "cotizacion-id",
          cotizacion_url: "cotizacion-url",
          cotizacion_order_url: "cotizacion-order-url",
          cotizacion_acta_url: "cotizacion-acta-url",
          cot_estado: "cot-estado",
          id_revision_correctiva: "id-revision-correctiva",
          id_revision_preventiva: "id-revision-preventiva",
          prev_encontro_danos: "prev-encontro-danos",
          preventiva_no_access_count: "preventiva-no-access-count",
          ejecucion: "ejecucion",
          sin_actualizar: "sin-actualizar",
          origen: "origen",
          tab_key: "tab-key",
          status_bucket: "status-bucket",
          admin_ticket_create: "admin-ticket-create",
          ticket_mode: "ticket-mode",
          ticket_title: "ticket-title",
          public_services_review: "public-services-review",
          contract_pk: "contract-id",
          contract_state: "contract-state",
          contract_code: "contract-code",
          id_arrendatario: "id-arrendatario",
          id_propietario: "id-propietario",
          id_sucursal: "id-sucursal",
          id_inventario: "id-inventario",
          registro_fotografico: "registro-fotografico",
          fecha_final_contrato: "fecha-final-contrato",
        };
      }

      function applyDueCaseData(button, caseData) {
        caseData = caseData || {};
        var map = dueCaseAttrMap();
        Object.keys(map).forEach(function (key) {
          if (Object.prototype.hasOwnProperty.call(caseData, key)) {
            button.setAttribute("data-" + map[key], String(caseData[key] || ""));
          }
        });
        var sourceHtml = String(caseData.case_source_html || "").trim();
        if (sourceHtml) {
          var card = button.closest(".scm-ticket-card");
          var source = card ? card.querySelector(".scm-case-source") : null;
          if (source) source.innerHTML = sourceHtml;
        }
      }

      function openDueCase(button) {
        if (!button || typeof window.scmOpenCase !== "function") return;
        if (button.getAttribute("data-scm-due-case-loaded") === "1" || !actionAdminDueCase) {
          window.scmOpenCase(button);
          return;
        }
        var oldText = button.textContent;
        button.disabled = true;
        button.textContent = "Cargando...";
        dashboardAjax(actionAdminDueCase, {
          tipo_vencimiento: button.getAttribute("data-due-type") || "",
          cotizacion_id: button.getAttribute("data-cotizacion-id") || "",
          id_revision_preventiva: button.getAttribute("data-id-revision-preventiva") || "",
          ticket_pk: button.getAttribute("data-ticket-pk") || "",
          ticket: button.getAttribute("data-ticket") || "",
        }).then(function (data) {
          applyDueCaseData(button, data.case || {});
          button.setAttribute("data-scm-due-case-loaded", "1");
          window.scmOpenCase(button);
        }).catch(function (err) {
          showToast("error", err.message || "No se pudo cargar el caso completo.");
        }).finally(function () {
          button.disabled = false;
          button.textContent = oldText || "Ver tarea";
        });
      }

      function dueEventCardHtml(row) {
        return dueRowHtml(row);
      }

      function eventCardHtml(row) {
        if (isDueCalendar) {
          return dueEventCardHtml(row);
        }
        var id = String(row.id || "").trim();
        var ticket = String(row.id_ticket || "").trim();
        var kind = calendarItemKind(row);
        var isEventKind = kind === "evento";
        var isDone = calendarItemIsDone(row);
        var color = String(row.color || "#64748b").trim() || "#64748b";
        var kindLabel = calendarItemKindLabel(row);
        var start = timePartFromDateTime(row.fecha_inicio);
        var end = isEventKind ? timePartFromDateTime(row.fecha_fin) : "";
        var detailAttr = isEventKind
          ? ' data-scm-calendar-view-event data-event-id="' + escHtml(id) + '"'
          : ' data-scm-calendar-view-item data-item-id="' + escHtml(id) + '" data-item-kind="' + escHtml(kind) + '"';
        function iconButton(attrs, icon, label, tone) {
          return '<button type="button" class="w-7 h-7 rounded-md flex items-center justify-center transition-colors cursor-pointer ' + (tone || "text-slate-400 hover:text-slate-800 hover:bg-slate-200/60") + '"' + attrs + ' title="' + escHtml(label) + '" aria-label="' + escHtml(label) + '"><span class="material-symbols-outlined text-[17px]">' + icon + '</span></button>';
        }
        var actions = "";
        if (isEventKind && id) {
          // Realizado o cancelado: solo se ve (clic en el evento) y se abre su tarea; no se edita, traslada ni cancela.
          if (!isDone) {
            actions += iconButton(' data-scm-calendar-complete-event data-event-id="' + escHtml(id) + '"', "check", "Marcar realizado", "text-slate-400 hover:text-emerald-700 hover:bg-emerald-50");
            actions += iconButton(' data-scm-calendar-reschedule-event data-event-id="' + escHtml(id) + '"', "schedule", "Trasladar");
            actions += iconButton(' data-scm-calendar-edit-event data-event-id="' + escHtml(id) + '"', "edit", "Editar");
          }
          if (ticket) actions += iconButton(' data-scm-calendar-view-ticket data-event-id="' + escHtml(id) + '" data-ticket-id="' + escHtml(ticket) + '"', "assignment", "Ver tarea #" + ticket);
          if (!isDone && window.SCMCommercialCalendarForm) {
            actions += iconButton(' data-scm-calendar-cancel-event data-event-id="' + escHtml(id) + '"', "event_busy", "Cancelar evento", "text-slate-400 hover:text-rose-600 hover:bg-rose-50");
          }
        }
        if (kind === "recordatorio" && id && !isDone) {
          actions += iconButton(' data-scm-calendar-send-reminder data-reminder-id="' + escHtml(id) + '"', "check", "Marcar enviado", "text-slate-400 hover:text-emerald-700 hover:bg-emerald-50");
          actions += iconButton(' data-scm-calendar-edit-item data-item-id="' + escHtml(id) + '" data-item-kind="recordatorio"', "edit", "Editar");
          actions += iconButton(' data-scm-calendar-cancel-reminder data-reminder-id="' + escHtml(id) + '"', "close", "Cancelar recordatorio", "text-slate-400 hover:text-rose-600 hover:bg-rose-50");
        }
        var meta = [isEventKind ? "" : kindLabel, categoryNameForRow(row), row.funcionario || row.nombre || "", row.ubicacion || ""].filter(Boolean).join(" · ");

        return '<article class="group flex gap-3 px-2.5 py-2 rounded-lg hover:bg-slate-50">' +
          '<div class="w-10 shrink-0 pt-px text-[12px] leading-4 tabular-nums">' +
          '<span class="block font-medium ' + (isDone ? "text-slate-400" : "text-slate-700") + '">' + escHtml(start || "—") + '</span>' +
          (end ? '<span class="block text-slate-400">' + escHtml(end) + '</span>' : '') +
          '</div>' +
          '<div class="min-w-0 flex-1 border-l-2 pl-3" style="border-color:' + escHtml(color) + '">' +
          '<button type="button" class="block w-full text-left cursor-pointer"' + (id ? detailAttr : ' disabled') + '>' +
          '<span class="block text-[13px] font-medium leading-snug ' + (isDone ? "text-slate-400 line-through" : "text-slate-800 hover:text-[#1E3C76]") + '">' + escHtml(row.titulo || kindLabel) + '</span>' +
          '<span class="block text-xs text-slate-500 truncate">' + escHtml(meta) + (isDone ? " · " + escHtml(calendarItemStatusLabel(row)) : "") + '</span>' +
          '</button>' +
          (actions ? '<div class="flex items-center gap-0.5 mt-1 -ml-1.5 opacity-70 group-hover:opacity-100 transition-opacity">' + actions + '</div>' : '') +
          '</div>' +
          '</article>';
      }

      function upcomingItemHtml(row) {
        var dateKey = eventDateKey(row);
        var color = isDueCalendar ? dueTypeTheme(row).color : (row.color || "#64748b");
        var detail = isDueCalendar
          ? dueTypeLabel(row.tipo_vencimiento)
          : [[timePartFromDateTime(row.fecha_inicio), timePartFromDateTime(row.fecha_fin)].filter(function (value, index, list) { return value && list.indexOf(value) === index; }).join(" – "), categoryNameForRow(row)].filter(Boolean).join(" · ");
        return '<button type="button" class="w-full text-left flex items-center gap-3 px-2.5 py-2 rounded-lg hover:bg-slate-50 cursor-pointer" data-scm-calendar-upcoming-day="' + escHtml(dateKey) + '">' +
          '<div class="w-9 shrink-0 text-center leading-none">' +
          '<span class="block text-[10px] font-medium uppercase text-slate-400">' + escHtml(shortMonthLabel(dateKey) || "") + '</span>' +
          '<span class="block text-base font-semibold text-slate-900 mt-0.5">' + escHtml(String(Number(String(dateKey).slice(8, 10)) || "")) + '</span>' +
          '</div>' +
          '<div class="min-w-0 flex-1">' +
          '<span class="block text-[13px] font-medium text-slate-800 truncate">' + escHtml(row.titulo || (isDueCalendar ? "Vencimiento" : calendarItemKindLabel(row))) + '</span>' +
          '<span class="flex items-center gap-1.5 text-xs text-slate-500 truncate"><i class="w-1.5 h-1.5 rounded-full shrink-0" style="background:' + escHtml(color) + '"></i>' + escHtml(detail) + '</span>' +
          '</div></button>';
      }

      function renderUpcoming() {
        if (!upcomingWrap) return;
        var todayKey = toDateKey(new Date());
        var range = monthRange(currentMonth);
        var rows = gridRows().filter(function (row) {
          var key = eventDateKey(row);
          return key >= todayKey && key >= range.from && key <= range.to;
        }).sort(function (a, b) {
          return String(eventDateKey(a)).localeCompare(String(eventDateKey(b))) || String(a.fecha_inicio || "").localeCompare(String(b.fecha_inicio || ""));
        });
        var visibleRows = showAllUpcoming ? rows : rows.slice(0, 2);
        upcomingWrap.innerHTML = visibleRows.length ? visibleRows.map(upcomingItemHtml).join("") : '<p class="py-6 text-center text-xs text-slate-400">' + (isDueCalendar ? "Nada más por vencer este mes." : "Nada más programado este mes.") + "</p>";
        if (upcomingAllBtn) {
          upcomingAllBtn.hidden = rows.length <= 2;
          upcomingAllBtn.textContent = showAllUpcoming ? "Ver menos" : "Ver todos";
        }
        upcomingWrap.querySelectorAll("[data-scm-calendar-upcoming-day]").forEach(function (btn) {
          btn.addEventListener("click", function () {
            selectedDay = btn.getAttribute("data-scm-calendar-upcoming-day") || selectedDay;
            renderCalendarGrid();
            renderSelectedDay();
          });
        });
      }

      function renderSelectedDay() {
        var dayRows = gridRows().filter(function (row) { return eventDateKey(row) === selectedDay; }).sort(function (a, b) {
          return String(a.fecha_inicio || "").localeCompare(String(b.fecha_inicio || ""));
        });
        var holiday = holidayForDateKey(selectedDay);
        if (dayTitleEl) dayTitleEl.textContent = calendarDayTitle(selectedDay);
        if (daySubtitleEl) daySubtitleEl.textContent = (holiday ? "Festivo: " + holiday + " · " : "") + (dayRows.length ? dayRows.length + (isDueCalendar ? " vencimiento(s)" : visibleCalendarItemWord(dayRows.length)) : (isDueCalendar ? "Sin vencimientos" : "Sin eventos"));
        if (!eventsWrap) return;
        eventsWrap.innerHTML = dayRows.length ? dayRows.map(eventCardHtml).join("") : '<p class="py-10 text-center text-sm text-slate-400">' + (isDueCalendar ? "Nada vence este día." : "No hay nada programado.") + "</p>";
      }

      // El calendario comercial solo deja crear desde una hora antes de la hora actual.
      function isBeforeCreateLimit(day, minutes) {
        var form = window.SCMCommercialCalendarForm;
        return !isDueCalendar && !!(form && form.isBeforeCreateLimit && form.isBeforeCreateLimit(day, minutes));
      }

      // Con el permiso «Calendario: crear eventos en horas pasadas» lo pasado se ve gris pero se puede crear ahí.
      function isCreateBlocked(day, minutes) {
        var form = window.SCMCommercialCalendarForm;
        return isBeforeCreateLimit(day, minutes) && !(form && form.canCreatePast && form.canCreatePast());
      }

      function openCreateEventWithDefaults(defaults) {
        defaults = defaults || {};
        if (isDueCalendar) return;
        if (defaults.date) {
          selectedDay = String(defaults.date || selectedDay).slice(0, 10);
          var parsed = dateFromKey(selectedDay);
          if (parsed) currentMonth = startOfMonth(parsed);
        }
        renderCalendarGrid();
        renderSelectedDay();
        if (allowedEmployees.length) {
          openCreateEventPopup("single", defaults);
          return;
        }
        withPanelLoader(
          function () {
            return calendarBootstrapPromise || loadFuncionariosFallback();
          },
          "Cargando funcionarios",
          "Estamos consultando los funcionarios disponibles.",
        ).then(function () {
          if (!allowedEmployees.length) {
            showToast("error", "No fue posible cargar funcionarios para crear el evento.");
            return;
          }
          openCreateEventPopup("single", defaults);
        });
      }

      function updateCalendarViewButtons() {
        panel.querySelectorAll("[data-scm-calendar-view-mode]").forEach(function (btn) {
          var mode = btn.getAttribute("data-scm-calendar-view-mode") || "month";
          var active = mode === calendarDisplayMode;
          btn.classList.toggle("active", active);
          btn.setAttribute("aria-pressed", active ? "true" : "false");
          ["bg-white", "text-slate-900", "shadow-sm"].forEach(function (cls) { btn.classList.toggle(cls, active); });
          ["text-slate-500", "hover:text-slate-800"].forEach(function (cls) { btn.classList.toggle(cls, !active); });
        });
        panel.classList.toggle("scm-calendar-panel--week", calendarDisplayMode === "week");
        panel.classList.toggle("scm-calendar-panel--day", calendarDisplayMode === "day");
        var kicker = panel.querySelector("[data-scm-calendar-board-kicker]");
        if (kicker) kicker.textContent = calendarDisplayMode === "day" ? "Vista diaria" : (calendarDisplayMode === "week" ? "Vista semanal" : "Vista mensual");
        var weekdaysHeader = panel.querySelector("[data-scm-calendar-weekdays-header]");
        if (weekdaysHeader) {
          weekdaysHeader.style.display = calendarDisplayMode === "month" ? "" : "none";
        }
      }

      // En vencimientos, lo que venció antes del mes visible va en "Atrasados" y no en el día de hoy.
      function isBacklogRow(row) {
        return isDueCalendar && Number((row && row.acumulado_vencido) || 0) > 0;
      }

      function gridRows() {
        return calendarEvents.filter(function (row) { return !isBacklogRow(row); });
      }

      function dueActionsHtml(row) {
        var caseData = row && row.case ? row.case : {};
        var linkClass = "text-[12px] font-medium text-slate-500 hover:text-[#1E3C76] cursor-pointer";
        var links = [];
        if (caseData.ticket_pk) links.push('<button type="button" class="' + linkClass + '" data-commercial-open-case="' + escHtml(caseData.ticket_pk) + '">Ver tarea</button>');
        if (caseData.link_url) links.push('<a class="' + linkClass + '" href="' + escHtml(caseData.link_url) + '" target="_blank" rel="noopener">' + escHtml(caseData.link_label || "Abrir") + '</a>');
        // Comercial: la ficha del inmueble se abre en el panel (commercial-dashboard.js), que trae el botón al portal.
        if (caseData.property_code) links.push('<button type="button" class="' + linkClass + '" data-commercial-property-detail="' + escHtml(caseData.property_code) + '">Ver inmueble</button>');
        else if (caseData.property_url) links.push('<a class="' + linkClass + '" href="' + escHtml(caseData.property_url) + '" target="_blank" rel="noopener">Ver inmueble</a>');
        return links.join('<span class="text-slate-300" aria-hidden="true">·</span>');
      }

      function dueRowHtml(row) {
        var theme = dueTypeTheme(row);
        var overdueDays = Number(row.dias_vencido || 0);
        var status = overdueDays > 0
          ? '<span class="text-rose-600">' + escHtml(String(overdueDays)) + (overdueDays === 1 ? " día vencido" : " días vencido") + '</span>'
          : '<span>Vence ' + escHtml(row.fecha_vencimiento || "") + '</span>';
        var actions = dueActionsHtml(row);
        return '<article class="flex gap-2.5 px-2.5 py-2 rounded-lg hover:bg-slate-50">' +
          '<i class="mt-[7px] w-2 h-2 rounded-full shrink-0" style="background:' + escHtml(theme.color) + '" aria-hidden="true"></i>' +
          '<div class="min-w-0 flex-1">' +
          '<p class="text-[13px] font-medium text-slate-800 truncate" title="' + escHtml(row.titulo || "") + '">' + escHtml(row.titulo || "Vencimiento") + '</p>' +
          '<p class="text-xs text-slate-500 truncate" title="' + escHtml(row.descripcion || "") + '">' + escHtml(row.descripcion || dueTypeLabel(row.tipo_vencimiento)) + '</p>' +
          '<div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 mt-1 text-xs text-slate-500">' + status + (actions ? '<span class="text-slate-300" aria-hidden="true">·</span>' + actions : '') + '</div>' +
          '</div></article>';
      }

      function renderDueBacklog() {
        var wrap = panel.querySelector("[data-scm-calendar-backlog-wrap]");
        var list = panel.querySelector("[data-scm-calendar-backlog]");
        if (!wrap || !list) return;
        var rows = calendarEvents.filter(isBacklogRow);
        wrap.hidden = !rows.length;
        if (!rows.length) {
          list.innerHTML = "";
          return;
        }
        var groups = {};
        rows.forEach(function (row) {
          var type = String(row.tipo_vencimiento || "otros");
          (groups[type] = groups[type] || []).push(row);
        });
        list.innerHTML = Object.keys(groups).sort(function (a, b) { return groups[b].length - groups[a].length; }).map(function (type) {
          var groupRows = groups[type].sort(function (a, b) { return Number(b.dias_vencido || 0) - Number(a.dias_vencido || 0); });
          var shown = groupRows.slice(0, 40);
          return '<details class="group/backlog">' +
            '<summary class="flex items-center gap-2.5 px-4 py-2.5 cursor-pointer list-none hover:bg-slate-50 [&::-webkit-details-marker]:hidden">' +
            '<i class="w-2 h-2 rounded-full shrink-0" style="background:' + escHtml(dueTypeTheme(type).color) + '" aria-hidden="true"></i>' +
            '<span class="flex-1 text-[13px] text-slate-700">' + escHtml(dueTypeLabel(type)) + '</span>' +
            '<span class="text-[13px] font-semibold text-slate-900 tabular-nums">' + groupRows.length + '</span>' +
            '<span class="material-symbols-outlined text-[18px] text-slate-400 transition-transform group-open/backlog:rotate-180">expand_more</span>' +
            '</summary>' +
            '<div class="px-1.5 pb-2 max-h-80 overflow-y-auto">' + shown.map(dueRowHtml).join("") +
            (groupRows.length > shown.length ? '<p class="px-2.5 py-1.5 text-xs text-slate-400">y ' + (groupRows.length - shown.length) + ' más. Revísalos desde su módulo.</p>' : '') +
            '</div></details>';
        }).join("");
      }

      function eventMinutes(row, key) {
        var value = String((row && row[key]) || "").replace("T", " ");
        var match = value.match(/\s(\d{2}):(\d{2})/);
        if (!match) return null;
        return (Number(match[1]) * 60) + Number(match[2]);
      }

      // Los vencimientos sin hora llegan como 08:00 - 18:00: se pintan en la franja "Todo el día".
      function isAllDayRow(row) {
        if (Number((row && row.todo_el_dia) || 0) === 1) return true;
        if (!isDueCalendar) return false;
        return eventMinutes(row, "fecha_inicio") === 8 * 60 && eventMinutes(row, "fecha_fin") === 18 * 60;
      }

      function allDayEvents(dateKey) {
        return gridRows().filter(function (row) {
          return eventDateKey(row) === dateKey && isAllDayRow(row);
        }).sort(function (a, b) {
          return Number(b.dias_vencido || 0) - Number(a.dias_vencido || 0) || String(a.titulo || "").localeCompare(String(b.titulo || ""));
        });
      }

      function eventRange(row) {
        var start = eventMinutes(row, "fecha_inicio");
        if (start === null) return null;
        var end = eventMinutes(row, "fecha_fin");
        var endDate = String(row.fecha_fin || "").slice(0, 10);
        if (endDate && endDate > eventDateKey(row)) {
          end = WEEK_DAY_END_MINUTES;
        } else if (end === null || end <= start) {
          end = start + WEEK_DEFAULT_EVENT_MINUTES;
        }
        return { start: start, end: Math.min(end, WEEK_DAY_END_MINUTES) };
      }

      function timeGridEvents(dateKey) {
        return gridRows().filter(function (row) {
          if (eventDateKey(row) !== dateKey || isAllDayRow(row)) return false;
          var range = eventRange(row);
          return !!range && range.start < WEEK_DAY_END_MINUTES && range.end > WEEK_DAY_START_MINUTES;
        }).sort(function (a, b) {
          var ra = eventRange(a);
          var rb = eventRange(b);
          return ra.start - rb.start || (rb.end - rb.start) - (ra.end - ra.start);
        });
      }

      // Reparte en columnas los eventos que se cruzan, como Google Calendar.
      function layoutTimeGridEvents(rows) {
        var placed = [];
        var cluster = [];
        var columns = [];
        var clusterEnd = -1;
        function closeCluster() {
          cluster.forEach(function (item) { item.cols = columns.length; });
          cluster = [];
          columns = [];
        }
        rows.forEach(function (row) {
          var range = eventRange(row);
          if (cluster.length && range.start >= clusterEnd) closeCluster();
          var col = 0;
          while (col < columns.length && columns[col] > range.start) col += 1;
          columns[col] = range.end;
          var item = { row: row, start: range.start, end: range.end, col: col, cols: 1 };
          cluster.push(item);
          placed.push(item);
          clusterEnd = Math.max(cluster.length > 1 ? clusterEnd : range.end, range.end);
        });
        closeCluster();
        return placed;
      }

      function calendarRowRef(row) {
        return String(calendarEvents.indexOf(row));
      }

      function timeGridItemAttrs(row) {
        if (isDueCalendar) {
          return ' type="button" data-scm-calendar-due-ref="' + escHtml(calendarRowRef(row)) + '"';
        }
        var id = String(row.id || row._ID || row.event_id || "").trim();
        if (!id) return ' type="button" disabled';
        var kind = calendarItemKind(row);
        return kind === "evento"
          ? ' type="button" data-scm-calendar-view-event data-event-id="' + escHtml(id) + '"'
          : ' type="button" data-scm-calendar-view-item data-item-id="' + escHtml(id) + '" data-item-kind="' + escHtml(kind) + '"';
      }

      function timeGridRowColor(row) {
        var color = isDueCalendar ? dueTypeTheme(row).color : row.color;
        return String(color || "#1E3C76").trim() || "#1E3C76";
      }

      function timeGridEventHtml(item, columnIndex) {
        var row = item.row;
        var visibleStart = Math.max(WEEK_DAY_START_MINUTES, item.start);
        var visibleEnd = Math.max(visibleStart + WEEK_SLOT_MINUTES, Math.min(WEEK_DAY_END_MINUTES, item.end));
        var startSlot = Math.floor((visibleStart - WEEK_DAY_START_MINUTES) / WEEK_SLOT_MINUTES);
        var span = Math.max(1, Math.ceil((visibleEnd - visibleStart) / WEEK_SLOT_MINUTES));
        var kind = isDueCalendar ? "vencimiento" : calendarItemKind(row);
        var done = !isDueCalendar && calendarItemIsDone(row);
        var timeLabel = timeFromMinutes(item.start) + (isDueCalendar ? "" : " - " + timeFromMinutes(item.end));
        var title = row.titulo || (isDueCalendar ? "Vencimiento" : calendarItemKindLabel(row));
        var compact = span <= 2;
        return '<button' + timeGridItemAttrs(row) + ' class="scm-calendar-time-event scm-calendar-time-event--' + escHtml(kind) + (compact ? " is-compact" : "") + (done ? " is-done" : "") + '"' +
          ' style="grid-column:' + columnIndex + ';grid-row:' + (startSlot + 3) + ' / span ' + span + ';--event-col:' + item.col + ';--event-cols:' + item.cols + ';--event-color:' + escHtml(timeGridRowColor(row)) + '"' +
          ' title="' + escHtml(title + " · " + timeLabel) + '">' +
          '<strong>' + escHtml(title) + (compact ? '<em>, ' + escHtml(timeLabel) + '</em>' : '') + '</strong>' +
          (compact ? '' : '<em>' + escHtml(timeLabel) + '</em>') +
          '</button>';
      }

      function allDayChipHtml(row) {
        var title = row.titulo || (isDueCalendar ? "Vencimiento" : calendarItemKindLabel(row));
        var overdue = isDueCalendar && Number(row.dias_vencido || 0) > 0;
        return '<button' + timeGridItemAttrs(row) + ' class="scm-calendar-allday-chip' + (overdue ? " is-overdue" : "") + '" style="--event-color:' + escHtml(timeGridRowColor(row)) + '" title="' + escHtml(title + (row.descripcion ? " · " + row.descripcion : "")) + '">' +
          '<span>' + escHtml(title) + '</span></button>';
      }

      function allDayCellHtml(dateKey, columnIndex, limit) {
        var rows = allDayEvents(dateKey);
        var shown = rows.length > limit ? rows.slice(0, limit - 1) : rows;
        var html = '<div class="scm-calendar-allday-cell" style="grid-row:2;grid-column:' + columnIndex + '">';
        html += shown.map(allDayChipHtml).join("");
        if (rows.length > shown.length) {
          html += '<button type="button" class="scm-calendar-allday-more" data-scm-calendar-open-day="' + escHtml(dateKey) + '">' + (rows.length - shown.length) + ' más</button>';
        }
        return html + '</div>';
      }

      function closeDuePopover() {
        var current = panel.querySelector("[data-scm-calendar-due-popover]");
        if (current) current.remove();
        document.removeEventListener("keydown", handleDuePopoverKeydown);
        document.removeEventListener("mousedown", handleDuePopoverOutside, true);
      }

      function handleDuePopoverKeydown(event) {
        if (event.key === "Escape") closeDuePopover();
      }

      function handleDuePopoverOutside(event) {
        var current = panel.querySelector("[data-scm-calendar-due-popover]");
        if (current && !current.contains(event.target) && !(event.target.closest && event.target.closest("[data-scm-calendar-due-ref]"))) closeDuePopover();
      }

      // Tarjeta flotante con el detalle del vencimiento, junto al elemento pulsado.
      function openDuePopover(row, anchor) {
        closeDuePopover();
        if (!row) return;
        var theme = dueTypeTheme(row);
        var overdueDays = Number(row.dias_vencido || 0);
        var status = overdueDays > 0
          ? '<span class="text-rose-600 font-medium">' + overdueDays + (overdueDays === 1 ? " día vencido" : " días vencido") + '</span>'
          : '<span>Pendiente</span>';
        var actions = dueActionsHtml(row);
        var popover = document.createElement("div");
        popover.setAttribute("data-scm-calendar-due-popover", "");
        popover.setAttribute("role", "dialog");
        popover.className = "scm-calendar-due-popover";
        popover.innerHTML = '<div class="flex justify-end -mt-1 -mr-1"><button type="button" class="w-8 h-8 rounded-full flex items-center justify-center text-slate-500 hover:bg-slate-100 cursor-pointer" data-scm-calendar-due-popover-close aria-label="Cerrar"><span class="material-symbols-outlined text-[20px]">close</span></button></div>' +
          '<div class="flex gap-3"><i class="mt-1.5 w-3 h-3 rounded shrink-0" style="background:' + escHtml(theme.color) + '" aria-hidden="true"></i><div class="min-w-0">' +
          '<p class="text-[15px] font-medium text-slate-900 leading-snug">' + escHtml(row.titulo || "Vencimiento") + '</p>' +
          '<p class="text-[13px] text-slate-500 mt-0.5">' + escHtml(calendarDayTitle(eventDateKey(row))) + '</p>' +
          '</div></div>' +
          '<dl class="mt-3 grid grid-cols-[18px_1fr] gap-x-3 gap-y-2 text-[13px] text-slate-700">' +
          '<span class="material-symbols-outlined text-[18px] text-slate-400">sell</span><dd>' + escHtml(dueTypeLabel(row.tipo_vencimiento)) + '</dd>' +
          (row.descripcion ? '<span class="material-symbols-outlined text-[18px] text-slate-400">notes</span><dd>' + escHtml(row.descripcion) + '</dd>' : '') +
          '<span class="material-symbols-outlined text-[18px] text-slate-400">event</span><dd>Vence ' + escHtml(row.fecha_vencimiento || eventDateKey(row)) + ' · ' + status + '</dd>' +
          (row.funcionario ? '<span class="material-symbols-outlined text-[18px] text-slate-400">person</span><dd>' + escHtml(row.funcionario) + '</dd>' : '') +
          '</dl>' +
          (actions ? '<div class="flex flex-wrap items-center gap-x-2 gap-y-1 mt-3 pt-3 border-t border-slate-100">' + actions + '</div>' : '');
        panel.appendChild(popover);
        var rect = anchor.getBoundingClientRect();
        var width = popover.offsetWidth;
        var height = popover.offsetHeight;
        var left = rect.right + 8;
        if (left + width > window.innerWidth - 12) left = rect.left - width - 8;
        left = Math.max(12, Math.min(left, window.innerWidth - width - 12));
        var top = Math.max(12, Math.min(rect.top, window.innerHeight - height - 12));
        popover.style.left = left + "px";
        popover.style.top = top + "px";
        popover.querySelector("[data-scm-calendar-due-popover-close]").addEventListener("click", closeDuePopover);
        popover.addEventListener("click", function (event) {
          if (event.target.closest && event.target.closest("[data-commercial-open-case], a")) window.setTimeout(closeDuePopover, 0);
        });
        window.setTimeout(function () {
          document.addEventListener("keydown", handleDuePopoverKeydown);
          document.addEventListener("mousedown", handleDuePopoverOutside, true);
        }, 0);
      }

      function updateWeekSelection(grid, dateKey, startMinutes, endMinutes) {
        if (!grid) return;
        var min = Math.min(startMinutes, endMinutes);
        var max = Math.max(startMinutes, endMinutes);
        grid.querySelectorAll("[data-scm-calendar-week-slot]").forEach(function (slot) {
          var slotDate = slot.getAttribute("data-date") || "";
          var slotStart = Number(slot.getAttribute("data-start") || 0);
          var slotEnd = Number(slot.getAttribute("data-end") || 0);
          var active = slotDate === dateKey && slotStart < max && slotEnd > min;
          slot.classList.toggle("is-selecting", active);
          slot.classList.toggle("is-selection-start", active && slotStart === min);
          slot.classList.toggle("is-selection-end", active && slotEnd === max);
          if (active && slotStart === min) {
            slot.setAttribute("data-selection-label", timeFromMinutes(min) + " - " + timeFromMinutes(max));
          } else {
            slot.removeAttribute("data-selection-label");
          }
        });
      }

      // Mientras se arrastra en la grilla (día o semana), el tooltip va al final de la selección con su inicio, fin y duración.
      function showSelectionTip(grid, dateKey, startMinutes, endMinutes) {
        if (!grid || !window.SCMTooltip) return;
        var min = Math.min(startMinutes, endMinutes);
        var max = Math.max(startMinutes, endMinutes);
        var last = null;
        grid.querySelectorAll("[data-scm-calendar-week-slot]").forEach(function (slot) {
          if ((slot.getAttribute("data-date") || "") === dateKey && Number(slot.getAttribute("data-end") || 0) === max) last = slot;
        });
        if (!last) return;
        var minutes = max - min;
        var hours = Math.floor(minutes / 60);
        var duration = (hours ? hours + " h" : "") + (hours && minutes % 60 ? " " : "") + (minutes % 60 ? (minutes % 60) + " min" : "");
        window.SCMTooltip.show(last, {
          title: "Inicio " + timeFromMinutes(min) + " · Fin " + timeFromMinutes(max),
          detail: calendarDayTitle(dateKey) + " · " + duration,
          // Fijo mientras se arrastra: el mouse no lo cambia por el de la casilla donde empezó.
          sticky: true,
        });
      }

      function hideSelectionTip() {
        if (window.SCMTooltip) window.SCMTooltip.hide();
      }

      function clearWeekSelection(grid) {
        hideSelectionTip();
        weekSlotSelection = null;
        if (!grid) return;
        grid.querySelectorAll(".is-selecting").forEach(function (slot) {
          slot.classList.remove("is-selecting");
          slot.classList.remove("is-selection-start");
          slot.classList.remove("is-selection-end");
          slot.removeAttribute("data-selection-label");
        });
      }

      function clearActiveWeekSelection() {
        var grid = monthGrid ? monthGrid.querySelector("[data-scm-calendar-week-grid]") : null;
        clearWeekSelection(grid);
      }

      function slotFromEvent(event) {
        return event && event.target && event.target.closest ? event.target.closest("[data-scm-calendar-week-slot]") : null;
      }

      function slotFromPoint(grid, event) {
        if (!grid || !event || !document.elementFromPoint) return null;
        var node = document.elementFromPoint(event.clientX, event.clientY);
        var slot = node && node.closest ? node.closest("[data-scm-calendar-week-slot]") : null;
        return slot && grid.contains(slot) ? slot : null;
      }

      function weekSelectionFromSlot(slot, selection) {
        if (!slot) return null;
        var dateKey = slot.getAttribute("data-date") || selectedDay;
        var slotStart = Number(slot.getAttribute("data-start") || 0);
        var slotEnd = Number(slot.getAttribute("data-end") || 0);
        return weekSelectionFromBoundary(dateKey, slotStart, slotEnd, selection);
      }

      function weekBoundaryFromPoint(grid, event, fallbackDate) {
        if (!grid || !event) return null;
        var slot = slotFromPoint(grid, event) || slotFromEvent(event);
        if (slot && grid.contains(slot)) {
          var rect = slot.getBoundingClientRect();
          var slotStart = Number(slot.getAttribute("data-start") || 0);
          var slotEnd = Number(slot.getAttribute("data-end") || 0);
          var boundary = event.clientY >= rect.bottom ? slotEnd : slotStart;
          return {
            date: slot.getAttribute("data-date") || fallbackDate || selectedDay,
            minutes: boundary,
            slotEnd: slotEnd,
          };
        }

        var firstSlot = grid.querySelector("[data-scm-calendar-week-slot]");
        if (!firstSlot) return null;
        var firstRect = firstSlot.getBoundingClientRect();
        var slotHeight = Math.max(1, firstRect.height);
        var slotIndex = Math.floor((event.clientY - firstRect.top) / slotHeight);
        var maxSlots = Math.floor((WEEK_DAY_END_MINUTES - WEEK_DAY_START_MINUTES) / WEEK_SLOT_MINUTES);
        slotIndex = Math.max(0, Math.min(maxSlots, slotIndex));
        var minutes = WEEK_DAY_START_MINUTES + (slotIndex * WEEK_SLOT_MINUTES);
        return {
          date: fallbackDate || selectedDay,
          minutes: minutes,
          slotEnd: Math.min(minutes + WEEK_SLOT_MINUTES, WEEK_DAY_END_MINUTES),
        };
      }

      function weekSelectionFromBoundary(dateKey, boundaryMinutes, boundarySlotEnd, selection) {
        dateKey = dateKey || selectedDay;
        boundaryMinutes = Number(boundaryMinutes || WEEK_DAY_START_MINUTES);
        boundarySlotEnd = Number(boundarySlotEnd || Math.min(boundaryMinutes + WEEK_SLOT_MINUTES, WEEK_DAY_END_MINUTES));
        var startMinutes = boundaryMinutes;
        var endMinutes = boundarySlotEnd;
        if (selection && selection.date === dateKey) {
          var anchor = Number(selection.start || boundaryMinutes);
          if (selection.dragged) {
            if (boundaryMinutes > anchor) {
              startMinutes = anchor;
              endMinutes = boundaryMinutes;
            } else if (boundaryMinutes < anchor) {
              startMinutes = boundaryMinutes;
              endMinutes = anchor;
            } else {
              startMinutes = anchor;
              endMinutes = Math.min(anchor + WEEK_SLOT_MINUTES, WEEK_DAY_END_MINUTES);
            }
          } else {
            startMinutes = Math.min(anchor, boundaryMinutes);
            endMinutes = Math.max(anchor + WEEK_SLOT_MINUTES, boundarySlotEnd);
          }
          if (selection.start === boundaryMinutes && !selection.dragged) {
            endMinutes = Math.min(selection.start + WEEK_DEFAULT_EVENT_MINUTES, WEEK_DAY_END_MINUTES);
          }
        } else {
          endMinutes = Math.min(startMinutes + WEEK_DEFAULT_EVENT_MINUTES, WEEK_DAY_END_MINUTES);
        }
        if (endMinutes <= startMinutes) endMinutes = Math.min(startMinutes + WEEK_DEFAULT_EVENT_MINUTES, WEEK_DAY_END_MINUTES);
        if (endMinutes <= startMinutes) endMinutes = startMinutes + WEEK_SLOT_MINUTES;
        return { date: dateKey, start: startMinutes, end: endMinutes };
      }

      function weekSelectionRect() {
        var grid = monthGrid ? monthGrid.querySelector("[data-scm-calendar-week-grid]") : null;
        if (!grid) return null;
        var slots = Array.prototype.slice.call(grid.querySelectorAll("[data-scm-calendar-week-slot].is-selecting"));
        if (!slots.length) return null;
        return slots.reduce(function (bounds, slot) {
          var rect = slot.getBoundingClientRect();
          if (!bounds) {
            return {
              left: rect.left,
              top: rect.top,
              right: rect.right,
              bottom: rect.bottom,
            };
          }
          bounds.left = Math.min(bounds.left, rect.left);
          bounds.top = Math.min(bounds.top, rect.top);
          bounds.right = Math.max(bounds.right, rect.right);
          bounds.bottom = Math.max(bounds.bottom, rect.bottom);
          return bounds;
        }, null);
      }

      function placeWeekQuickPopover(popover, sourceEvent) {
        var rect = popover.getBoundingClientRect();
        var selectionRect = weekSelectionRect();
        var fallbackX = sourceEvent && typeof sourceEvent.clientX === "number" ? sourceEvent.clientX : window.innerWidth / 2;
        var fallbackY = sourceEvent && typeof sourceEvent.clientY === "number" ? sourceEvent.clientY : window.innerHeight / 2;
        var left = fallbackX + 12;
        var top = fallbackY - 18;
        if (selectionRect) {
          var rightSide = selectionRect.right + 16;
          var leftSide = selectionRect.left - rect.width - 16;
          if (rightSide + rect.width <= window.innerWidth - 16) {
            left = rightSide;
            top = selectionRect.top;
          } else if (leftSide >= 16) {
            left = leftSide;
            top = selectionRect.top;
          } else {
            left = selectionRect.left;
            top = selectionRect.bottom + 12;
            if (top + rect.height > window.innerHeight - 16) {
              top = selectionRect.top - rect.height - 12;
            }
          }
        }
        left = Math.min(Math.max(16, left), window.innerWidth - rect.width - 16);
        top = Math.min(Math.max(16, top), window.innerHeight - rect.height - 16);
        popover.style.left = left + "px";
        popover.style.top = top + "px";
      }

      function closeWeekQuickPopover(options) {
        options = options || {};
        if (weekQuickPopover && weekQuickPopover.parentNode) {
          weekQuickPopover.parentNode.removeChild(weekQuickPopover);
        }
        weekQuickPopover = null;
        document.removeEventListener("keydown", handleWeekQuickPopoverKeydown);
        document.removeEventListener("mousedown", handleWeekQuickPopoverOutside, true);
        if (!options.preserveSelection) {
          clearActiveWeekSelection();
        }
      }

      function handleWeekQuickPopoverKeydown(event) {
        if (event.key === "Escape") {
          closeWeekQuickPopover();
        }
      }

      function handleWeekQuickPopoverOutside(event) {
        if (!weekQuickPopover || weekQuickPopover.contains(event.target)) return;
        closeWeekQuickPopover();
      }

      function quickCreateEmployeeId() {
        var filterEmployee = filterForm ? filterForm.querySelector('[name="id_empleado"]') : null;
        var preferred = currentCalendarEmployeeId || (filterEmployee && filterEmployee.value) || "";
        if (preferred) return preferred;
        return allowedEmployees.length ? getEmployeeId(allowedEmployees[0]) : "";
      }

      function quickCategoryOptions() {
        return calendarAdminCategories().map(function (row) {
          var id = String(row.id || row._ID || row.id_categoria || "").trim();
          if (!id) return "";
          return '<option value="' + escHtml(id) + '">' + escHtml(calendarCategoryLabel(row) || "Categoria") + "</option>";
        }).join("");
      }

      function createQuickEvent(selection, form) {
        var fd = new FormData(form);
        var title = String(fd.get("titulo") || "").trim();
        var categoryId = String(fd.get("id_categoria") || "").trim();
        var kind = String(fd.get("kind") || "event").trim();
        if (["event", "reminder"].indexOf(kind) === -1) kind = "event";
        var location = String(fd.get("ubicacion") || "").trim();
        var tipoItem = kind === "task" ? "tarea" : (kind === "reminder" ? "recordatorio" : "evento");
        var itemLabel = tipoItem === "tarea" ? "tarea" : (tipoItem === "recordatorio" ? "recordatorio" : "evento");
        var employeeId = quickCreateEmployeeId();
        if (!title) {
          showToast("error", "Escribe un titulo para crear el " + itemLabel + ".");
          return Promise.resolve(false);
        }
        if (!categoryId) {
          showToast("error", "Selecciona una categoria.");
          return Promise.resolve(false);
        }
        if (!employeeId) {
          showToast("error", "No se encontro el funcionario del calendario.");
          return Promise.resolve(false);
        }
        var payload = {
          tipo_item: tipoItem,
          titulo: title,
          descripcion: "",
          ubicacion: location || (kind === "reminder" ? "Recordatorio interno" : (kind === "task" ? "Tarea interna" : "Agenda interna")),
          id_categoria: categoryId,
          fecha_inicio: selection.date + " " + timeFromMinutes(selection.start) + ":00",
          fecha_fin: selection.date + " " + timeFromMinutes(selection.end) + ":00",
          id_empleado: employeeId,
          creado_por: currentCalendarEmployeeId || "",
        };
        if (tipoItem === "tarea") {
          payload.fecha_limite = payload.fecha_fin;
        }
        if (tipoItem === "recordatorio") {
          payload.recordatorio_at = payload.fecha_inicio;
          payload.recordatorio_canal = "whatsapp";
          payload.aviso_minutos_antes = Number(fd.get("aviso_minutos_antes") || 30);
        }
        var submit = form.querySelector('[data-week-quick-save]');
        if (submit) {
          submit.disabled = true;
          submit.textContent = "Guardando...";
        }
        return calendarApi("crear_item_calendario", payload).then(function (json) {
          if ((!json || !json.success) && tipoItem === "evento") {
            return calendarApi("crear_evento", payload);
          }
          return json;
        }).then(function (json) {
          if (!json || !json.success) throw new Error((json && json.message) || "No se pudo crear el " + itemLabel + ".");
          showToast("success", json.message || (itemLabel.charAt(0).toUpperCase() + itemLabel.slice(1) + " creado."));
          if (tipoItem === "recordatorio" && json.data && json.data.aviso_programado === false) {
            showToast("warning", "El recordatorio se guardó, pero no se pudo programar el aviso. " + (json.data.aviso_error || ""), "Aviso pendiente");
          }
          closeWeekQuickPopover();
          return loadEvents();
        }).catch(function (err) {
          showToast(err.calendarResponseInvalid ? "warning" : "error", err.message || "No se pudo crear el " + itemLabel + ".", err.calendarResponseInvalid ? "Guardado sin confirmar" : undefined);
          if (err.calendarResponseInvalid) loadEvents().catch(function () {});
          if (submit) {
            submit.disabled = false;
            submit.textContent = "Guardar";
          }
          return false;
        });
      }

      function openWeekQuickPopover(selection, sourceEvent) {
        if (!selection || isDueCalendar) return;
        closeWeekQuickPopover({ preserveSelection: true });
        var categoryOptions = quickCategoryOptions();
        if (!categoryOptions) {
          openFromWeekSelection(selection);
          return;
        }
        var dateLabel = calendarDayTitle(selection.date);
        var timeLabel = timeFromMinutes(selection.start) + " - " + timeFromMinutes(selection.end);
        var popover = document.createElement("div");
        popover.className = "scm-calendar-week-quick-popover";
        popover.innerHTML = '' +
          '<form class="scm-calendar-week-quick-form" autocomplete="off">' +
          '<div class="scm-calendar-week-quick-top">' +
          '<span class="material-symbols-outlined" aria-hidden="true">drag_handle</span>' +
          '<button type="button" aria-label="Cerrar" data-week-quick-close><span class="material-symbols-outlined">close</span></button>' +
          '</div>' +
          '<input type="hidden" name="kind" value="event" data-week-quick-kind-value>' +
          '<label class="scm-calendar-week-quick-title"><span class="sr-only">Titulo</span><input name="titulo" placeholder="A&ntilde;ade un t&iacute;tulo" required data-week-quick-title-input></label>' +
          '<div class="scm-calendar-week-quick-tabs" aria-label="Tipo">' +
          '<button type="button" class="active" data-week-quick-kind="event">Evento</button>' +
          '<button type="button" data-week-quick-kind="reminder">Recordatorio</button>' +
          '</div>' +
          '<div class="scm-calendar-week-quick-row"><span class="material-symbols-outlined">schedule</span><div><strong>' + escHtml(dateLabel) + '</strong><em>' + escHtml(timeLabel) + '</em></div></div>' +
          '<div class="scm-calendar-week-quick-location" data-week-quick-location-row><span class="material-symbols-outlined">location_on</span><div><input name="ubicacion" placeholder="A&ntilde;adir ubicaci&oacute;n o direcci&oacute;n"><div class="scm-calendar-week-quick-location-presets" aria-label="Ubicaciones r&aacute;pidas"><button type="button" data-week-quick-location="Oficina Manga">Oficina Manga</button> <button type="button" data-week-quick-location="Oficina Corredor">Oficina Corredor</button></div></div></div>' +
          '<label class="scm-calendar-week-quick-category"><span class="material-symbols-outlined">sell</span><select name="id_categoria" required><option value="">Selecciona categoría</option>' + categoryOptions + '</select></label>' +
          '<input type="hidden" name="aviso_minutos_antes" value="30">' +
          '<div class="scm-calendar-week-quick-actions">' +
          '<button type="button" data-week-quick-more>Más opciones</button>' +
          '<button type="submit" data-week-quick-save>Guardar</button>' +
          '</div>' +
          '</form>';
        document.body.appendChild(popover);
        weekQuickPopover = popover;
        placeWeekQuickPopover(popover, sourceEvent);
        var input = popover.querySelector('[name="titulo"]');
        if (input) input.focus();
        function weekQuickKindConfig(kind) {
          if (kind === "task") {
            return {
              className: "is-kind-task",
              placeholder: "Añade el nombre de la tarea",
              saveText: "Guardar tarea",
              hideLocation: true,
            };
          }
          if (kind === "reminder") {
            return {
              className: "is-kind-reminder",
              placeholder: "Añade el recordatorio",
              saveText: "Guardar recordatorio",
              hideLocation: true,
            };
          }
          return {
            className: "is-kind-event",
            placeholder: "Añade un título",
            saveText: "Guardar",
            hideLocation: false,
          };
        }
        function applyWeekQuickKind(kind) {
          var config = weekQuickKindConfig(kind);
          var hidden = popover.querySelector("[data-week-quick-kind-value]");
          var titleInput = popover.querySelector("[data-week-quick-title-input]");
          var locationRow = popover.querySelector("[data-week-quick-location-row]");
          var saveBtn = popover.querySelector("[data-week-quick-save]");
          if (hidden) hidden.value = kind;
          popover.classList.remove("is-kind-event", "is-kind-task", "is-kind-reminder");
          popover.classList.add(config.className);
          if (titleInput) titleInput.placeholder = config.placeholder;
          if (locationRow) locationRow.hidden = !!config.hideLocation;
          if (saveBtn) saveBtn.textContent = config.saveText;
          popover.querySelectorAll("[data-week-quick-kind]").forEach(function (candidate) {
            candidate.classList.toggle("active", (candidate.getAttribute("data-week-quick-kind") || "event") === kind);
          });
        }
        applyWeekQuickKind("event");
        popover.querySelectorAll("[data-week-quick-kind]").forEach(function (btn) {
          btn.addEventListener("click", function () {
            var kind = btn.getAttribute("data-week-quick-kind") || "event";
            applyWeekQuickKind(kind);
          });
        });
        popover.querySelectorAll("[data-week-quick-location]").forEach(function (btn) {
          btn.addEventListener("click", function () {
            var locationInput = popover.querySelector('[name="ubicacion"]');
            if (!locationInput) return;
            locationInput.value = btn.getAttribute("data-week-quick-location") || "";
            locationInput.focus();
          });
        });
        popover.querySelector("[data-week-quick-close]").addEventListener("click", closeWeekQuickPopover);
        popover.querySelector("[data-week-quick-more]").addEventListener("click", function () {
          var selectedKind = popover.querySelector("[data-week-quick-kind-value]");
          var kind = selectedKind ? String(selectedKind.value || "event") : "event";
          closeWeekQuickPopover();
          openCreateEventWithDefaults({
            date: selection.date,
            start: timeFromMinutes(selection.start),
            end: timeFromMinutes(selection.end),
            kind: kind,
          });
        });
        popover.querySelector("form").addEventListener("submit", function (event) {
          event.preventDefault();
          createQuickEvent(selection, event.currentTarget);
        });
        setTimeout(function () {
          document.addEventListener("keydown", handleWeekQuickPopoverKeydown);
          document.addEventListener("mousedown", handleWeekQuickPopoverOutside, true);
        }, 0);
      }

      function openFromWeekSelection(selection) {
        if (!selection) return;
        openCreateEventWithDefaults({
          date: selection.date,
          start: timeFromMinutes(selection.start),
          end: timeFromMinutes(selection.end),
        });
      }

      function bindTimeGridInteractions(grid) {
        if (!grid) return;
        grid.addEventListener("pointerdown", function (event) {
          var slot = slotFromEvent(event);
          if (!slot || !grid.contains(slot)) return;
          event.preventDefault();
          closeWeekQuickPopover();
          selectedDay = slot.getAttribute("data-date") || selectedDay;
          if (isCreateBlocked(selectedDay, Number(slot.getAttribute("data-start") || 0))) {
            weekSlotSelection = null;
            renderSelectedDay();
            showToast("warning", window.SCMCommercialCalendarForm.createLimitMessage, "Horario no disponible");
            return;
          }
          weekSlotSelection = {
            date: selectedDay,
            start: Number(slot.getAttribute("data-start") || 0),
            end: Number(slot.getAttribute("data-end") || 0),
            dragged: false,
            dragging: true,
          };
          updateWeekSelection(grid, weekSlotSelection.date, weekSlotSelection.start, weekSlotSelection.end);
          showSelectionTip(grid, weekSlotSelection.date, weekSlotSelection.start, weekSlotSelection.end);
          if (slot.setPointerCapture && event.pointerId) {
            try { slot.setPointerCapture(event.pointerId); } catch (err) {}
          }
        });
        grid.addEventListener("pointermove", function (event) {
          if (!weekSlotSelection || !weekSlotSelection.dragging || event.buttons === 0) return;
          var boundary = weekBoundaryFromPoint(grid, event, weekSlotSelection.date);
          if (!boundary || boundary.date !== weekSlotSelection.date) return;
          var next = weekSelectionFromBoundary(boundary.date, boundary.minutes, boundary.slotEnd, Object.assign({}, weekSlotSelection, { dragged: true }));
          if (!next) return;
          weekSlotSelection.dragged = true;
          weekSlotSelection.end = next.end;
          updateWeekSelection(grid, next.date, next.start, next.end);
          showSelectionTip(grid, next.date, next.start, next.end);
        });
        grid.addEventListener("pointerup", function (event) {
          var selection = weekSlotSelection;
          if (!selection) return;
          var boundary = selection && selection.dragged ? weekBoundaryFromPoint(grid, event, selection.date) : null;
          var finalSelection = boundary
            ? weekSelectionFromBoundary(boundary.date, boundary.minutes, boundary.slotEnd, selection)
            : weekSelectionFromSlot(slotFromPoint(grid, event) || slotFromEvent(event), selection);
          if (!finalSelection) {
            clearWeekSelection(grid);
            return;
          }
          selectedDay = finalSelection.date || selectedDay;
          renderSelectedDay();
          if (isDueCalendar) {
            clearWeekSelection(grid);
            renderCalendarGrid();
            return;
          }
          updateWeekSelection(grid, finalSelection.date, finalSelection.start, finalSelection.end);
          weekSlotSelection = null;
          openWeekQuickPopover(finalSelection, event);
          // Después de soltar sigue a la vista el inicio y el fin, hasta que se cierre el formulario rápido (clearWeekSelection).
          if (weekQuickPopover) showSelectionTip(grid, finalSelection.date, finalSelection.start, finalSelection.end);
          else hideSelectionTip();
        });
        grid.addEventListener("pointercancel", function () {
          clearWeekSelection(grid);
        });
      }

      var timeGridScroll = { key: "", top: 0 };

      // Semana y día comparten la grilla: encabezado, franja "Todo el día" y horas con scroll propio.
      function renderTimeGrid(days, isDay) {
        if (!monthGrid) return;
        updateCalendarViewButtons();
        closeDuePopover();
        var todayKey = toDateKey(new Date());
        var previousGrid = monthGrid.querySelector("[data-scm-calendar-week-grid]");
        var viewKey = calendarDisplayMode + ":" + toDateKey(days[0]);
        if (previousGrid) timeGridScroll.top = previousGrid.scrollTop;
        var keepScroll = previousGrid && timeGridScroll.key === viewKey;
        timeGridScroll.key = viewKey;
        var slotsCount = (WEEK_DAY_END_MINUTES - WEEK_DAY_START_MINUTES) / WEEK_SLOT_MINUTES;
        var html = '<div class="scm-calendar-time-grid' + (isDay ? ' scm-calendar-time-grid--day' : '') + '" data-scm-calendar-week-grid>';
        html += '<div class="scm-calendar-time-gutter scm-calendar-time-gutter--head" style="grid-row:1;grid-column:1"></div>';
        html += '<div class="scm-calendar-time-gutter scm-calendar-time-gutter--allday" style="grid-row:2;grid-column:1">Todo el día</div>';
        days.forEach(function (date, index) {
          var key = toDateKey(date);
          var classes = "scm-calendar-week-head";
          if (key === todayKey) classes += " is-today";
          if (!isDay && key === selectedDay) classes += " is-selected";
          html += '<button type="button" class="' + classes + '" style="grid-row:1;grid-column:' + (index + 2) + '" ' + (isDay ? 'disabled' : 'data-scm-calendar-open-day="' + escHtml(key) + '" title="Ver el día"') + '>' +
            '<span>' + escHtml(date.toLocaleDateString("es-CO", { weekday: "short" }).replace(/\./g, "")) + '</span>' +
            '<strong>' + String(date.getDate()) + '</strong>' +
            '</button>';
          html += allDayCellHtml(key, index + 2, isDay ? 8 : 3);
        });
        for (var minutes = WEEK_DAY_START_MINUTES; minutes < WEEK_DAY_END_MINUTES; minutes += WEEK_SLOT_MINUTES) {
          var slotRow = (minutes - WEEK_DAY_START_MINUTES) / WEEK_SLOT_MINUTES + 3;
          var slotEnd = minutes + WEEK_SLOT_MINUTES;
          var hourEnd = slotEnd % 60 === 0 ? " is-hour-end" : "";
          html += '<div class="scm-calendar-time-gutter' + hourEnd + '" style="grid-row:' + slotRow + ';grid-column:1">' + (minutes % 60 === 0 && minutes > 0 ? '<span>' + escHtml(displayHourFromMinutes(minutes)) + '</span>' : '') + '</div>';
          days.forEach(function (date, index) {
            var key = toDateKey(date);
            var slotClasses = "scm-calendar-time-slot" + hourEnd;
            if (key === todayKey) slotClasses += " is-today";
            if (isBeforeCreateLimit(key, minutes)) slotClasses += " is-past";
            html += '<button type="button" class="' + slotClasses + '" style="grid-row:' + slotRow + ';grid-column:' + (index + 2) + '" data-scm-calendar-week-slot data-date="' + escHtml(key) + '" data-start="' + String(minutes) + '" data-end="' + String(slotEnd) + '" aria-label="' + escHtml(calendarDayTitle(key) + " " + timeFromMinutes(minutes)) + '"></button>';
          });
        }
        var now = new Date();
        days.forEach(function (date, index) {
          var key = toDateKey(date);
          layoutTimeGridEvents(timeGridEvents(key)).forEach(function (item) {
            html += timeGridEventHtml(item, index + 2);
          });
          if (key === todayKey) {
            var nowMinutes = now.getHours() * 60 + now.getMinutes();
            var pct = ((nowMinutes - WEEK_DAY_START_MINUTES) / (WEEK_DAY_END_MINUTES - WEEK_DAY_START_MINUTES)) * 100;
            html += '<div class="scm-calendar-now-line" style="grid-column:' + (index + 2) + ';grid-row:3 / span ' + slotsCount + ';--now-top:' + pct.toFixed(3) + '%" aria-hidden="true"></div>';
          }
        });
        html += '</div>';
        monthGrid.innerHTML = html;
        var grid = monthGrid.querySelector("[data-scm-calendar-week-grid]");
        if (keepScroll) {
          grid.scrollTop = timeGridScroll.top;
        } else {
          var hasToday = days.some(function (date) { return toDateKey(date) === todayKey; });
          // Arranca en la primera cita visible (o la hora actual si es antes); sin citas, a las 7 a. m.
          var focusMinutes = hasToday ? now.getHours() * 60 - 60 : 7 * 60;
          var timed = [];
          days.forEach(function (date) { timed = timed.concat(timeGridEvents(toDateKey(date))); });
          if (timed.length) {
            var firstStart = Math.min.apply(null, timed.map(function (row) { return eventRange(row).start; })) - 30;
            focusMinutes = hasToday ? Math.min(focusMinutes, firstStart) : firstStart;
          }
          focusMinutes = Math.max(0, Math.min(focusMinutes, hasToday ? focusMinutes : 7 * 60));
          var focusSlot = grid.querySelector('[data-scm-calendar-week-slot][data-start="' + String(Math.max(0, Math.floor(focusMinutes / 60) * 60)) + '"]');
          var head = grid.querySelector(".scm-calendar-time-gutter--allday");
          if (focusSlot) grid.scrollTop = Math.max(0, focusSlot.offsetTop - (head ? head.offsetTop + head.offsetHeight : 0));
        }
        bindTimeGridInteractions(grid);
      }

      function renderWeekGrid() {
        var base = dateFromKey(selectedDay) || currentMonth || new Date();
        var start = startOfWeek(base);
        if (titleEl) titleEl.textContent = weekLabel(base);
        var days = [];
        for (var dayIndex = 0; dayIndex < 7; dayIndex += 1) {
          days.push(addDays(start, dayIndex));
        }
        renderTimeGrid(days, false);
      }

      function renderDayGrid() {
        var date = dateFromKey(selectedDay) || currentMonth || new Date();
        if (titleEl) titleEl.textContent = dayViewLabel(date);
        renderTimeGrid([date], true);
      }

      function renderMonthGrid() {
        if (!monthGrid) return;
        updateCalendarViewButtons();
        if (titleEl) titleEl.textContent = monthLabel(currentMonth);
        var first = startOfMonth(currentMonth);
        var start = new Date(first);
        var weekday = first.getDay();
        start.setDate(first.getDate() + (weekday === 0 ? -6 : 1 - weekday));
        var todayKey = toDateKey(new Date());
        var rows = gridRows();
        var canCreate = !isDueCalendar && !!panel.querySelector('[data-scm-calendar-open-create][data-calendar-mode="single"]');
        var html = '<div class="grid grid-cols-7 border-t border-l border-slate-100 rounded-lg overflow-hidden">';
        for (var i = 0; i < 42; i += 1) {
          var cellDate = new Date(start);
          cellDate.setDate(start.getDate() + i);
          var key = toDateKey(cellDate);
          var holiday = holidayForDateKey(key);
          var dayEvents = rows.filter(function (row) { return eventDateKey(row) === key; }).sort(function (a, b) {
            return String(a.fecha_inicio || "").localeCompare(String(b.fecha_inicio || ""));
          });
          var isCurrentMonth = cellDate.getMonth() === currentMonth.getMonth();
          var isToday = key === todayKey;
          var isSelected = key === selectedDay;

          var cellClasses = "group min-h-[118px] p-1 flex flex-col gap-0.5 border-r border-b border-slate-100 cursor-pointer outline-none transition-colors focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[#1E3C76]/40 ";
          cellClasses += isSelected ? "bg-[#1E3C76]/[0.04] " : (isCurrentMonth ? "bg-white hover:bg-slate-50/70 " : "bg-slate-50/50 ");

          html += '<div role="button" tabindex="0" class="' + cellClasses + '" data-scm-calendar-day="' + escHtml(key) + '" aria-label="' + escHtml(calendarDayTitle(key) + (dayEvents.length ? ", " + dayEvents.length + (isDueCalendar ? " vencimientos" : " elementos") : "")) + '"' + (isSelected ? ' aria-current="date"' : '') + '>';
          html += '<div class="flex items-center justify-between h-6 px-0.5">';
          var numberClass = isToday
            ? "bg-[#1E3C76] text-white"
            : (isSelected ? "bg-slate-200 text-slate-900" : (isCurrentMonth ? "text-slate-700" : "text-slate-300"));
          html += '<span class="w-6 h-6 rounded-full flex items-center justify-center text-xs font-medium tabular-nums ' + numberClass + '">' + String(cellDate.getDate()) + '</span>';
          if (canCreate && !isCreateBlocked(key, LAST_MINUTE_OF_DAY)) {
            html += '<button type="button" class="w-6 h-6 rounded-md flex items-center justify-center text-slate-400 hover:text-slate-800 hover:bg-slate-200/70 opacity-0 group-hover:opacity-100 focus:opacity-100 transition-opacity cursor-pointer" data-scm-calendar-add-day="' + escHtml(key) + '" title="Nuevo evento este día" aria-label="Nuevo evento el ' + escHtml(calendarDayTitle(key)) + '"><span class="material-symbols-outlined text-[16px]">add</span></button>';
          }
          html += '</div>';
          if (holiday) {
            html += '<span class="px-1 text-[10px] text-rose-500 truncate" title="' + escHtml(holiday) + '">' + escHtml(holiday) + '</span>';
          }
          dayEvents.slice(0, 3).forEach(function (row) {
            var color = isDueCalendar ? dueTypeTheme(row).color : (row.color || "#64748b");
            var done = !isDueCalendar && calendarItemIsDone(row);
            var time = isDueCalendar ? "" : timePartFromDateTime(row.fecha_inicio);
            html += '<span class="flex items-center gap-1.5 px-1 py-[2px] rounded text-[12px] leading-4 min-w-0 ' + (done ? "text-slate-400 line-through" : "text-slate-700") + '" title="' + escHtml((time ? time + " · " : "") + (row.titulo || "")) + '">' +
              '<i class="w-1.5 h-1.5 rounded-full shrink-0" style="background:' + escHtml(color) + '"></i>' +
              (time ? '<span class="hidden lg:inline text-slate-400 tabular-nums shrink-0">' + escHtml(time) + '</span>' : '') +
              '<span class="truncate">' + escHtml(row.titulo || (isDueCalendar ? dueTypeLabel(row.tipo_vencimiento) : calendarItemKindLabel(row))) + '</span></span>';
          });
          if (dayEvents.length > 3) {
            html += '<span class="px-1 text-[11px] font-medium text-slate-500">' + (dayEvents.length - 3) + ' más</span>';
          }
          html += '</div>';
        }
        html += '</div>';
        monthGrid.innerHTML = html;
        function selectDay(cell) {
          selectedDay = cell.getAttribute("data-scm-calendar-day") || selectedDay;
          renderCalendarGrid();
          renderSelectedDay();
        }
        monthGrid.querySelectorAll("[data-scm-calendar-day]").forEach(function (cell) {
          cell.addEventListener("click", function (event) {
            if (event.target.closest("[data-scm-calendar-add-day]")) return;
            selectDay(cell);
          });
          cell.addEventListener("keydown", function (event) {
            if (event.key === "Enter" || event.key === " ") {
              event.preventDefault();
              selectDay(cell);
            }
          });
          if (canCreate && !isCreateBlocked(cell.getAttribute("data-scm-calendar-day"), LAST_MINUTE_OF_DAY)) {
            cell.addEventListener("dblclick", function () {
              openCreateEventWithDefaults({ date: cell.getAttribute("data-scm-calendar-day") || selectedDay });
            });
          }
        });
        monthGrid.querySelectorAll("[data-scm-calendar-add-day]").forEach(function (btn) {
          btn.addEventListener("click", function (event) {
            event.stopPropagation();
            openCreateEventWithDefaults({ date: btn.getAttribute("data-scm-calendar-add-day") || selectedDay });
          });
        });
      }

      function renderCalendarGrid() {
        if (!monthGrid) return;
        if (calendarDisplayMode === "day") {
          renderDayGrid();
          return;
        }
        if (calendarDisplayMode === "week") {
          renderWeekGrid();
          return;
        }
        renderMonthGrid();
      }

      function renderEvents(payload) {
        calendarEventsRaw = filterRowsByAllowedEmployees(extractRows(payload));
        applyCalendarLayerFilters();
      }

      function applyDueSettings(settings) {
        if (settings) calendarDueSettings = settings;
        if (!dueSettingsForm || !settings) return;
        Array.prototype.slice.call(dueSettingsForm.querySelectorAll("[data-scm-due-setting]")).forEach(function (input) {
          if (Object.prototype.hasOwnProperty.call(settings, input.name)) {
            input.value = String(settings[input.name] || input.value || "");
          }
        });
      }

      function activeDueTypes() {
        if (!dueTypeFilterForm) return [];
        return Array.prototype.slice.call(dueTypeFilterForm.querySelectorAll('input[name="due_type"]:checked'))
          .map(function (input) { return String(input.value || "").trim(); })
          .filter(Boolean);
      }

      function filterDueRows(rows) {
        rows = Array.isArray(rows) ? rows : [];
        var active = activeDueTypes();
        if (!active.length) return [];
        return rows.filter(function (row) {
          return active.indexOf(String(row.tipo_vencimiento || "")) !== -1;
        });
      }

      function computeDueStats(rows) {
        rows = Array.isArray(rows) ? rows : [];
        var todayKey = toDateKey(new Date());
        var stats = { total: rows.length, vencidos: 0, hoy: 0 };
        rows.forEach(function (row) {
          var type = String(row.tipo_vencimiento || "");
          if (type) stats[type] = Number(stats[type] || 0) + 1;
          if (String(row.estado || "").toLowerCase() === "vencido") stats.vencidos += 1;
          if (String(row.fecha_vencimiento || "").slice(0, 10) === todayKey) stats.hoy += 1;
        });
        return stats;
      }

      function dueTypeLabel(type) {
        var configured = config && config.calendar_due_types && config.calendar_due_types[type];
        if (configured && configured.label) return String(configured.label);
        return type || "Vencimientos";
      }

      function renderDueBreakdown(rows) {
        if (!dueBreakdownWrap) return;
        rows = Array.isArray(rows) ? rows : [];
        if (!rows.length) {
          dueBreakdownWrap.innerHTML = '<div class="scm-empty scm-empty-cards">No hay vencimientos con los filtros activos en este mes.</div>';
          return;
        }
        var groups = {};
        rows.forEach(function (row) {
          var type = String(row.tipo_vencimiento || "otros");
          if (!groups[type]) groups[type] = [];
          groups[type].push(row);
        });
        dueBreakdownWrap.innerHTML = Object.keys(groups).map(function (type) {
          var groupRows = groups[type].slice().sort(function (a, b) {
            return String(a.fecha_vencimiento || "").localeCompare(String(b.fecha_vencimiento || ""));
          });
          var items = groupRows.slice(0, 12).map(function (row) {
            var caseData = row && row.case ? row.case : {};
            var canOpen = String(caseData.case_source_html || "").trim() !== "";
            return '<div class="scm-calendar-due-breakdown-row scm-ticket-card">' +
              '<strong>' + escHtml(row.fecha_vencimiento || "-") + "</strong>" +
              '<span>' + escHtml(row.titulo || "Vencimiento") + "</span>" +
              '<em>' + escHtml(row.estado || "Pendiente") + "</em>" +
              (canOpen ? '<button type="button" class="scm-case-work-btn scm-calendar-due-breakdown-case" data-scm-due-open-case data-due-type="' + escHtml(row.tipo_vencimiento || "") + '"' + dueCaseAttrsHtml(caseData) + '>Ver tarea</button>' : "") +
              '<div class="scm-case-source" aria-hidden="true" style="display:none;">' + String(caseData.case_source_html || "") + "</div>" +
              "</div>";
          }).join("");
          var more = groupRows.length > 12 ? '<p class="scm-calendar-due-breakdown-more">+' + String(groupRows.length - 12) + " adicionales</p>" : "";
          return '<article class="scm-calendar-due-breakdown-group"><header><span>' + escHtml(dueTypeLabel(type)) + '</span><strong>' + String(groupRows.length) + '</strong></header><div class="scm-calendar-due-breakdown-list">' + items + "</div>" + more + "</article>";
        }).join("");
      }

      function applyDueFilters() {
        calendarEvents = filterDueRows(calendarDueAllEvents);
        calendarDueStats = computeDueStats(calendarEvents);
        renderKpis(calendarEvents);
        renderCalendarGrid();
        renderSelectedDay();
        renderUpcoming();
        renderDueBreakdown(calendarEvents);
        renderDueBacklog();
      }

      function dueSettingValue(settings, key, fallback) {
        var value = Number(settings && settings[key] ? settings[key] : fallback);
        return Number.isFinite(value) && value > 0 ? value : fallback;
      }

      function dueSettingsModalHtml(settings) {
        settings = settings || {};
        return '<form class="scm-calendar-due-settings-form scm-calendar-due-settings-form--modal" data-scm-calendar-due-settings-modal autocomplete="off">' +
          '<label class="scm-field"><span>Cotizaciones sin enviar</span><input class="input input-bordered input-sm scm-input" type="number" min="1" max="120" name="cotizaciones_sin_enviar_dias" data-scm-due-setting value="' + escHtml(dueSettingValue(settings, "cotizaciones_sin_enviar_dias", 3)) + '"><small>Días desde la creación.</small></label>' +
          '<label class="scm-field"><span>Tareas sin cita preventiva</span><input class="input input-bordered input-sm scm-input" type="number" min="1" max="120" name="tickets_preventivos_sin_cita_dias" data-scm-due-setting value="' + escHtml(dueSettingValue(settings, "tickets_preventivos_sin_cita_dias", 3)) + '"><small>Días desde que se crea la tarea preventiva.</small></label>' +
          '<label class="scm-field"><span>Preventivas sin enviar</span><input class="input input-bordered input-sm scm-input" type="number" min="1" max="120" name="preventivas_dias" data-scm-due-setting value="' + escHtml(dueSettingValue(settings, "preventivas_dias", 3)) + '"><small>Días desde que se crea la revisión preventiva.</small></label>' +
          '<label class="scm-field"><span>Cotizaciones enviadas sin respuesta</span><input class="input input-bordered input-sm scm-input" type="number" min="1" max="180" name="cotizaciones_enviadas_sin_respuesta_dias" data-scm-due-setting value="' + escHtml(dueSettingValue(settings, "cotizaciones_enviadas_sin_respuesta_dias", 10)) + '"><small>Días desde el envío.</small></label>' +
          "</form>";
      }

      function collectDueSettingsFromPopup(popup) {
        var payload = {};
        Array.prototype.slice.call((popup || document).querySelectorAll("[data-scm-due-setting]")).forEach(function (input) {
          var value = Number(input.value || 0);
          if (!Number.isFinite(value) || value <= 0) {
            value = Number(input.getAttribute("value") || 1);
          }
          payload[input.name] = String(Math.max(1, Math.round(value)));
        });
        return payload;
      }

      function openDueSettingsModal() {
        if (!window.Swal || !actionAdminDueSettingsSave) {
          showToast("error", "La configuración de vencimientos no está disponible.");
          return;
        }
        var settingsPromise = Object.keys(calendarDueSettings || {}).length
          ? Promise.resolve({ settings: calendarDueSettings })
          : dashboardAjax(actionAdminDueCalendar, monthRange(currentMonth));
        settingsPromise.then(function (data) {
          var settings = data.settings || calendarDueSettings || {};
          window.Swal.fire({
            title: "Días de vencimiento",
            html: dueSettingsModalHtml(settings),
            width: 980,
            showCancelButton: true,
            confirmButtonText: "Guardar configuración",
            cancelButtonText: "Cerrar",
            buttonsStyling: false,
            customClass: {
              popup: "scm-calendar-swal-popup scm-calendar-due-settings-swal",
              confirmButton: "scm-btn-primary",
              cancelButton: "scm-btn-secondary",
            },
            preConfirm: function () {
              var popup = window.Swal.getPopup();
              var payload = collectDueSettingsFromPopup(popup);
              return dashboardAjax(actionAdminDueSettingsSave, payload).catch(function (err) {
                window.Swal.showValidationMessage(err.message || "No se pudo guardar la configuración.");
                return false;
              });
            },
          }).then(function (result) {
            if (!result.isConfirmed || !result.value) return;
            applyDueSettings(result.value.settings || {});
            showToast("success", result.value.message || "Configuración guardada.");
            loadEvents();
          });
        }).catch(function (err) {
          showToast("error", err.message || "No se pudo cargar la configuración.");
        });
      }

      function renderDueCalendar(payload) {
        payload = payload || {};
        calendarDueAllEvents = extractRows(payload.eventos || payload.items || payload);
        calendarDueSummaryGroups = Array.isArray(payload.summary_groups) ? payload.summary_groups : [];
        calendarEvents = filterDueRows(calendarDueAllEvents);
        calendarDueStats = computeDueStats(calendarEvents);
        applyDueSettings(payload.settings || {});
        applyDueFilters();
      }

      function loadDueCalendar() {
        if (!actionAdminDueCalendar) {
          if (monthGrid) monthGrid.innerHTML = '<div class="scm-calendar-loading">La consulta de vencimientos no está disponible.</div>';
          return Promise.resolve();
        }
        if (spinner) spinner.classList.add("active");
        var range = activeCalendarRange();
        var dueFilters = { fecha_inicio: range.from, fecha_fin: range.to, include_summary: "1" };
        var dueEmployeeField = dueTypeFilterForm ? dueTypeFilterForm.querySelector("[data-scm-calendar-due-employee]") : null;
        if (dueEmployeeField && dueEmployeeField.value) dueFilters.id_empleado = dueEmployeeField.value;
        return dashboardAjax(actionAdminDueCalendar, dueFilters)
          .then(function (data) {
            renderDueCalendar(data || {});
            if (data && Array.isArray(data.failed_sources) && data.failed_sources.length) {
              showToast("warning", "No se pudieron calcular algunos vencimientos (" + data.failed_sources.join(", ") + "). Se muestran los demás.");
            }
          })
          .catch(function (err) {
            calendarEvents = [];
            calendarDueAllEvents = [];
            calendarDueSummaryGroups = [];
            calendarDueStats = null;
            renderKpis(calendarEvents);
            renderUpcoming();
            renderDueBreakdown(calendarEvents);
            if (monthGrid) monthGrid.innerHTML = '<div class="scm-calendar-loading">No se pudieron cargar los vencimientos.</div>';
            if (eventsWrap) eventsWrap.innerHTML = '<div class="scm-empty scm-empty-cards">No se pudieron cargar vencimientos administrativos.</div>';
            showToast("error", err.message || "No se pudieron cargar vencimientos.");
          })
          .finally(function () {
            if (spinner) spinner.classList.remove("active");
          });
      }

      function loadEvents() {
        if (isDueCalendar) {
          return loadDueCalendar();
        }
        if (spinner) spinner.classList.add("active");
        enforceLockedEmployeeFilter();
        syncCalendarLayerScope();
        var range = activeCalendarRange();
        var filters = { pagina: 1, limite: 500, fecha_inicio: range.from, fecha_fin: range.to };
        var selectedEmployeeId = "";
        var scope = activeCalendarScope();
        if (filterForm) {
          var employeeField = filterForm.querySelector('[name="id_empleado"]');
          var categoryField = filterForm.querySelector('[name="id_categoria"]');
          selectedEmployeeId = employeeField ? String(employeeField.value || "").trim() : "";
          if (scope === "mine") {
            if (!selectedEmployeeId && currentCalendarEmployeeId) {
              selectedEmployeeId = currentCalendarEmployeeId;
            }
            if (!selectedEmployeeId && employeeField && employeeField.value) {
              selectedEmployeeId = String(employeeField.value).trim();
            }
            if (!selectedEmployeeId && allowedEmployees.length > 0) {
              selectedEmployeeId = getEmployeeId(allowedEmployees[0]);
            }
            if (selectedEmployeeId) {
              currentCalendarEmployeeId = selectedEmployeeId;
              if (employeeField) employeeField.value = selectedEmployeeId;
            }
          }
          if (selectedEmployeeId) filters.id_empleado = selectedEmployeeId;
          if (categoryField && categoryField.value) filters.id_categoria = categoryField.value;
        }
        if (!selectedEmployeeId && scope !== "team") {
          if (allowedEmployees.length > 0) {
            selectedEmployeeId = getEmployeeId(allowedEmployees[0]);
            currentCalendarEmployeeId = selectedEmployeeId;
            if (filterForm) {
              var ef = filterForm.querySelector('[name="id_empleado"]');
              if (ef) ef.value = selectedEmployeeId;
            }
            filters.id_empleado = selectedEmployeeId;
          } else {
            calendarEvents = [];
            calendarEventsRaw = [];
            renderKpis(calendarEvents);
            if (monthGrid) monthGrid.innerHTML = '<div class="scm-calendar-loading">Selecciona un funcionario para ver su calendario.</div>';
            if (eventsWrap) eventsWrap.innerHTML = '<div class="scm-empty scm-empty-cards">Este apartado funciona por calendario de funcionario, no como calendario general.</div>';
            if (spinner) spinner.classList.remove("active");
            return Promise.resolve();
          }
        }
        function loadLegacyEvents() {
          return calendarApi("filtrar_eventos_admin", filters).then(function (json) {
            if (!json || !json.success) throw new Error((json && json.message) || "No se pudieron cargar eventos.");
            return json.data || [];
          });
        }
        return calendarApi("listar_items_calendario", Object.assign({}, filters, { tipos_item: ["evento", "recordatorio"] }))
          .then(function (json) {
            if (!json || !json.success) {
              var loadError = new Error((json && json.message) || "No se pudieron cargar items.");
              loadError.calendarBackendError = !!(json && json.data && json.data.error_code);
              throw loadError;
            }
            return extractRows(json.data || json);
          })
          .catch(function (err) {
            if (err.calendarBackendError) throw err;
            return loadLegacyEvents();
          })
          .then(function (rows) {
            renderEvents(rows || []);
          })
          .catch(function (err) {
            if (monthGrid) monthGrid.innerHTML = '<div class="scm-calendar-loading">No se pudo cargar el calendario.</div>';
            if (eventsWrap) eventsWrap.innerHTML = '<div class="scm-empty scm-empty-cards">No se pudieron cargar eventos.</div>';
            showToast("error", err.message || "No se pudieron cargar eventos.", "No se pudo cargar el calendario");
          })
          .finally(function () {
            if (spinner) spinner.classList.remove("active");
          });
      }

      function selectedEmployeeFromFilter() {
        var field = filterForm ? filterForm.querySelector('[name="id_empleado"]') : null;
        return field ? String(field.value || "").trim() : "";
      }

      function employeeDisplayName(employeeId) {
        employeeId = String(employeeId || "").trim();
        var employee = allowedEmployees.find(function (row) { return getEmployeeId(row) === employeeId; });
        if (!employee) return "Funcionario";
        return employeeDisplayLabel(employee, employeeId);
      }

      function employeeOptionHtml(row, selected) {
        var id = getEmployeeId(row);
        if (!id) return "";
        var name = employeeDisplayLabel(row, id);
        return '<option value="' + escHtml(id) + '"' + (selected && id === selected ? " selected" : "") + '>' + escHtml(name || "Funcionario") + "</option>";
      }

      function employeeMultiPickerHtml(preselectedEmployee) {
        var hiddenChecks = allowedEmployees.map(function (row) {
          var id = getEmployeeId(row);
          if (!id) return "";
          var checked = preselectedEmployee && id === preselectedEmployee ? " checked" : "";
          return '<input type="checkbox" name="empleados_multi" value="' + escHtml(id) + '"' + checked + ' hidden data-calendar-employee-check>';
        }).join("");
        var options = allowedEmployees.map(function (row) {
          return employeeOptionHtml(row, "");
        }).join("");
        return '<div class="scm-calendar-employee-picker" data-calendar-employee-picker>' +
          '<select class="select select-bordered select-sm scm-select scm-calendar-employee-search" data-calendar-employee-add-select><option value="">Buscar funcionario...</option>' + options + '</select>' +
          '<div class="scm-calendar-selected-employees" data-calendar-selected-employees></div>' +
          '<div class="scm-calendar-employee-options" hidden>' + hiddenChecks + '</div>' +
          '<small>Busca un funcionario y se agregar&aacute; abajo como seleccionado.</small>' +
          '</div>';
      }

      function selectedEmployeesFromPopup(form) {
        if (!form) return [];
        var multi = form.querySelector("[data-calendar-employee-picker]");
        if (multi) {
          return Array.prototype.slice.call(form.querySelectorAll("[data-calendar-employee-check]:checked")).map(function (input) {
            return input.value;
          }).filter(Boolean);
        }
        var select = form.querySelector('[name="empleados"]');
        return Array.prototype.slice.call(select ? select.selectedOptions : []).map(function (opt) { return opt.value; }).filter(Boolean);
      }

      function currentMonthEventsForEmployee(employeeId) {
        return calendarEvents.filter(function (row) { return getEventEmployeeId(row) === String(employeeId); }).sort(function (a, b) {
          return String(a.fecha_inicio || "").localeCompare(String(b.fecha_inicio || ""));
        });
      }

      function fetchEmployeeMonthEvents(employeeId) {
        employeeId = String(employeeId || "").trim();
        if (!employeeId) return Promise.resolve([]);
        var rows = currentMonthEventsForEmployee(employeeId);
        if (rows.length) return Promise.resolve(rows);
        var range = monthRange(currentMonth);
        return calendarApi("filtrar_eventos_admin", {
          pagina: 1,
          limite: 120,
          fecha_inicio: range.from,
          fecha_fin: range.to,
          id_empleado: employeeId,
        }).then(function (json) {
          if (!json || !json.success) return [];
          return filterRowsByAllowedEmployees(extractRows(json.data || [])).filter(function (row) {
            return getEventEmployeeId(row) === employeeId;
          }).sort(function (a, b) {
            return String(a.fecha_inicio || "").localeCompare(String(b.fecha_inicio || ""));
          });
        }).catch(function () {
          return [];
        });
      }

      function agendaRowsHtml(rows, emptyText) {
        if (!rows.length) return '<div class="scm-calendar-popup-agenda-empty">' + escHtml(emptyText || "Sin eventos visibles este mes.") + '</div>';
        return rows.slice(0, 12).map(function (row) {
          return '<div class="scm-calendar-popup-agenda-item"><strong>' + escHtml(formatDateTime(row.fecha_inicio)) + '</strong><span>' + escHtml(row.titulo || "Evento") + '</span></div>';
        }).join("");
      }

      function popupEmployeeAgendaHtml(employeeId) {
        if (!employeeId) return '<div class="scm-calendar-popup-agenda-empty">Selecciona un funcionario para ver su agenda del mes.</div>';
        return agendaRowsHtml(currentMonthEventsForEmployee(employeeId));
      }

      function updatePopupAgenda(agenda, employeeIds, isMultiple) {
        if (!agenda) return;
        employeeIds = (employeeIds || []).filter(Boolean);
        if (!employeeIds.length) {
          agenda.innerHTML = '<div class="scm-calendar-popup-agenda-empty">Selecciona funcionario para ver su agenda del mes.</div>';
          return;
        }
        var requestId = ++popupAgendaRequestId;
        agenda.innerHTML = '<div class="scm-calendar-popup-agenda-empty">Cargando agenda...</div>';
        Promise.all(employeeIds.map(fetchEmployeeMonthEvents)).then(function (allRows) {
          if (requestId !== popupAgendaRequestId) return;
          if (isMultiple) {
            agenda.innerHTML = employeeIds.map(function (employeeId, index) {
              var openAttr = index === 0 ? " open" : "";
              return '<details class="scm-calendar-agenda-accordion"' + openAttr + '><summary>' + escHtml(employeeDisplayName(employeeId)) + '<span>' + (allRows[index] || []).length + ' evento(s)</span></summary><div>' + agendaRowsHtml(allRows[index] || []) + '</div></details>';
            }).join("");
          } else {
            agenda.innerHTML = agendaRowsHtml(allRows[0] || []);
          }
        });
      }

      function popupDateLabel(dateKey) {
        var parts = String(dateKey || "").slice(0, 10).split("-");
        if (parts.length !== 3) return "Selecciona una fecha";
        var date = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
        if (Number.isNaN(date.getTime())) return "Selecciona una fecha";
        return date.toLocaleDateString("es-CO", { day: "2-digit", month: "short", year: "numeric" });
      }

      function popupTimeMinutes(value) {
        var parts = String(value || "").split(":");
        if (parts.length < 2) return null;
        var hour = Number(parts[0]);
        var minute = Number(parts[1]);
        if (Number.isNaN(hour) || Number.isNaN(minute)) return null;
        return (hour * 60) + minute;
      }

      function popupRowsForDate(rows, dateKey) {
        dateKey = String(dateKey || "").slice(0, 10);
        return (rows || []).filter(function (row) { return eventDateKey(row) === dateKey; }).sort(function (a, b) {
          return String(a.fecha_inicio || "").localeCompare(String(b.fecha_inicio || ""));
        });
      }

      function popupRowOverlaps(row, startValue, endValue) {
        var start = popupTimeMinutes(startValue);
        var end = popupTimeMinutes(endValue);
        var rowStart = popupTimeMinutes(timePartFromDateTime(row && row.fecha_inicio));
        var rowEnd = popupTimeMinutes(timePartFromDateTime(row && row.fecha_fin));
        if (start === null || end === null || rowStart === null || rowEnd === null) return false;
        return start < rowEnd && end > rowStart;
      }

      function ticketLabel(ticket) {
        if (!ticket) return "";
        var id = String(ticket._ID || ticket.id_ticket || ticket.id || "").trim();
        if (String(ticket.departamento || "").trim() === "Servicio al cliente") {
          return "Tarea #" + id + " - Solicitante: " + String(ticket.solicitante || "").trim();
        }
        return "Tarea #" + id + " - Contrato #" + String(ticket.contrato || "-").trim() + " - Inmueble #" + String(ticket.inmueble || "-").trim();
      }

      function loadTicketsForEmployee(employeeId) {
        employeeId = String(employeeId || "").trim();
        if (!employeeId) return Promise.resolve([]);
        if (ticketCacheByEmployee[employeeId]) return Promise.resolve(ticketCacheByEmployee[employeeId]);
        return calendarApi("obtener_tickets_funcionario", { id_empleado: employeeId }).then(function (json) {
          var rows = json && json.success ? extractRows(json.data || []) : [];
          ticketCacheByEmployee[employeeId] = rows;
          return rows;
        }).catch(function () {
          ticketCacheByEmployee[employeeId] = [];
          return [];
        });
      }

      function loadTicketsForEmployees(employeeIds) {
        employeeIds = (employeeIds || []).filter(Boolean);
        if (!employeeIds.length) return Promise.resolve([]);
        return Promise.all(employeeIds.map(loadTicketsForEmployee)).then(function (groups) {
          var seen = {};
          var rows = [];
          groups.forEach(function (group) {
            (group || []).forEach(function (ticket) {
              var id = String(ticket._ID || ticket.id_ticket || ticket.id || "").trim();
              if (!id || seen[id]) return;
              seen[id] = true;
              rows.push(ticket);
            });
          });
          return rows;
        });
      }

      function renderTicketSelector(select, rows, query) {
        if (!select) return;
        query = normalizeText(query || "");
        var current = select.value || "";
        var filtered = (rows || []).filter(function (ticket) {
          if (!query) return true;
          return normalizeText(ticketLabel(ticket) + " " + (ticket.direccion || "") + " " + (ticket.solicitante || "")).indexOf(query) !== -1;
        }).slice(0, 500);
        select.innerHTML = '<option value="">Sin tarea relacionada</option>' + filtered.map(function (ticket) {
          var id = String(ticket._ID || ticket.id_ticket || ticket.id || "").trim();
          return id ? '<option value="' + escHtml(id) + '">' + escHtml(ticketLabel(ticket)) + "</option>" : "";
        }).join("");
        if (current) select.value = current;
      }

      function calendarContractValue(row, keys) {
        for (var i = 0; i < keys.length; i += 1) {
          var value = String((row && row[keys[i]]) || "").trim();
          if (value) return value;
        }
        return "";
      }

      function calendarContractLabel(row) {
        var label = calendarContractValue(row, ["label"]);
        if (label) return label;
        var contract = calendarContractValue(row, ["contrato", "id"]);
        var property = calendarContractValue(row, ["inmueble", "id_inmueble"]);
        var tenant = calendarContractValue(row, ["arrendatario", "propietario"]);
        var parts = ["Contrato #" + (contract || "-")];
        if (property) parts.push("Inmueble #" + property);
        if (tenant) parts.push(tenant);
        return parts.join(" - ");
      }

      function calendarContractLocation(row) {
        var location = calendarContractValue(row, ["location", "direccion"]);
        if (location) return location;
        var contract = calendarContractValue(row, ["contrato", "id"]);
        var property = calendarContractValue(row, ["inmueble", "id_inmueble"]);
        return ["Contrato #" + (contract || "-"), property ? "Inmueble #" + property : ""].filter(Boolean).join(" - ");
      }

      function loadCalendarContracts(query) {
        var actionName = actionContratosArrendamiento || actionContratosArrendamientoFallback;
        if (!actionName) return Promise.resolve([]);
        query = String(query || "").trim();
        var cacheKey = normalizeText(query || "_all");
        if (calendarContractCache[cacheKey]) return Promise.resolve(calendarContractCache[cacheKey]);
        var payload = {
          bucket: "todos",
          sca_page: "1",
          sca_per_page: "100",
          sca_query: query,
          calendar_picker: "1",
        };
        if (!actionContratosArrendamiento && actionContratosArrendamientoFallback) {
          payload.pending_scope = "contratos_arrendamiento";
        }
        return dashboardAjax(actionName, payload).then(function (data) {
          var rows = Array.isArray(data.items) ? data.items : [];
          calendarContractCache[cacheKey] = rows;
          return rows;
        });
      }

      function renderCalendarContractSelector(select, rows, selectedValue) {
        if (!select) return;
        selectedValue = String(selectedValue || select.value || "").trim();
        select.innerHTML = '<option value="">Selecciona inmueble o direcci&oacute;n</option>' + (rows || []).map(function (row) {
          var id = calendarContractValue(row, ["id", "_ID", "contrato"]);
          return id ? '<option value="' + escHtml(id) + '">' + escHtml(calendarContractLabel(row)) + "</option>" : "";
        }).join("");
        if (selectedValue) select.value = selectedValue;
      }

      function categoryNameFromSelect(select) {
        if (!select || select.selectedIndex < 0) return "";
        var option = select.options[select.selectedIndex];
        return option ? String(option.textContent || "").trim() : "";
      }

      function validateCalendarEventTimes(dateValue, startValue, endValue) {
        if (!dateValue || !startValue || !endValue) return "Debes ingresar fecha, hora de inicio y hora de fin.";
        var start = new Date(dateValue + "T" + startValue);
        var end = new Date(dateValue + "T" + endValue);
        var now = new Date();
        if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime())) return "Debes ingresar fechas y horas validas.";
        if (end < start) return "La hora de finalizacion no puede ser menor que la hora de inicio.";
        var startDay = new Date(start.getFullYear(), start.getMonth(), start.getDate());
        var today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
        if (startDay < today) return "No puedes seleccionar una fecha pasada.";
        if (end < now) return "No puedes seleccionar una hora de finalizacion pasada.";
        var startHour = start.getHours() + start.getMinutes() / 60;
        var endHour = end.getHours() + end.getMinutes() / 60;
        if (startHour < 8 || startHour > 21) return "La hora de inicio debe estar entre las 8:00 a. m. y las 9:00 p. m.";
        if (endHour < 8 || endHour > 21) return "La hora de finalizacion debe estar entre las 8:00 a. m. y las 9:00 p. m.";
        return "";
      }

      function estadoAdministrativoOptionsHtml() {
        return [
          "En espera de respuesta",
          "Por inspeccionar",
          "Inspeccionado",
          "Cotizado",
          "En ejecucion por inmobiliaria",
          "En ejecucion por propietario",
          "En ejecucion por arrendatario",
          "En ejecucion por copropiedad",
        ].map(function (value) {
          return '<option value="' + escHtml(value) + '">' + escHtml(value) + "</option>";
        }).join("");
      }

      function categoryNameForRow(row) {
        var id = getCategoryId(row);
        return String((row && row.categoria) || (id && categoriesById[id] && (categoriesById[id].nombre || categoriesById[id].categoria)) || "Sin categoria").trim();
      }

      function employeeNameForRow(row) {
        return String((row && (row.funcionario || row.nombre_empleado || row.nombre)) || employeeDisplayName(getEventEmployeeId(row)) || "Funcionario").trim();
      }

      function uniqueReportRows(rows) {
        var seen = {};
        return (rows || []).filter(function (row) {
          var key = String(row.id || row._ID || "").trim();
          if (!key) {
            key = [
              getEventEmployeeId(row),
              eventDateKey(row),
              row.fecha_inicio || "",
              row.titulo || "",
              row.id_ticket || "",
            ].join("|");
          }
          if (seen[key]) return false;
          seen[key] = true;
          return true;
        });
      }

      function countReportGroups(rows, labelFn) {
        var map = {};
        (rows || []).forEach(function (row) {
          var label = String(labelFn(row) || "Sin dato").trim() || "Sin dato";
          if (!map[label]) map[label] = { label: label, count: 0, rows: [] };
          map[label].count += 1;
          map[label].rows.push(row);
        });
        return Object.keys(map).map(function (key) { return map[key]; }).sort(function (a, b) {
          return b.count - a.count || a.label.localeCompare(b.label);
        });
      }

      function reportGroupListHtml(title, groups, emptyText) {
        if (!groups.length) {
          return '<section class="scm-calendar-report-section"><h4>' + escHtml(title) + '</h4><div class="scm-calendar-report-empty">' + escHtml(emptyText) + '</div></section>';
        }
        var max = groups.reduce(function (acc, item) { return Math.max(acc, item.count); }, 1);
        return '<section class="scm-calendar-report-section"><h4>' + escHtml(title) + '</h4>' + groups.map(function (item) {
          var width = Math.max(8, Math.round((item.count / max) * 100));
          return '<div class="scm-calendar-report-bar"><div><span>' + escHtml(item.label) + '</span><strong>' + item.count + '</strong></div><i style="width:' + width + '%"></i></div>';
        }).join("") + '</section>';
      }

      function reportModernGroupListHtml(title, subtitle, icon, groups, emptyText) {
        if (!groups.length) {
          return '<section class="scm-calendar-report-modern-panel"><div class="scm-calendar-report-modern-panel-head"><h4><span class="material-symbols-outlined" aria-hidden="true">' + escHtml(icon) + '</span>' + escHtml(title) + '</h4><small>' + escHtml(subtitle) + '</small></div><div class="scm-calendar-report-modern-empty">' + escHtml(emptyText) + '</div></section>';
        }
        var max = groups.reduce(function (acc, item) { return Math.max(acc, item.count); }, 1);
        return '<section class="scm-calendar-report-modern-panel"><div class="scm-calendar-report-modern-panel-head"><h4><span class="material-symbols-outlined" aria-hidden="true">' + escHtml(icon) + '</span>' + escHtml(title) + '</h4><small>' + escHtml(subtitle) + '</small></div><div class="scm-calendar-report-modern-bars">' + groups.map(function (item, index) {
          var width = Math.max(10, Math.round((item.count / max) * 100));
          return '<div class="scm-calendar-report-modern-bar" style="--bar-width:' + width + '%;--bar-dot:' + escHtml(index % 3 === 0 ? "#0f1e36" : (index % 3 === 1 ? "#f59e0b" : "#515f7a")) + '"><div><span>' + escHtml(item.label) + '</span><strong>' + item.count + ' evento' + (item.count === 1 ? "" : "s") + '</strong></div><i><b></b></i></div>';
        }).join("") + '</div></section>';
      }

      function reportEventsListHtml(rows) {
        if (!rows.length) {
          return '<section class="scm-calendar-report-section scm-calendar-report-events-section"><h4>Eventos creados</h4><div class="scm-calendar-report-empty">No hay eventos creados con esos filtros.</div></section>';
        }
        return '<section class="scm-calendar-report-section scm-calendar-report-events-section"><h4>Cu&aacute;les eventos se crearon</h4><div class="scm-calendar-report-events">' + rows.map(function (row) {
          var ticket = String(row.id_ticket || "").trim();
          var created = eventCreatedValue(row);
          return '<article class="scm-calendar-report-event">' +
            '<div><strong>' + escHtml(row.titulo || "Evento") + '</strong><span>Creado: ' + escHtml(created ? formatDateTime(created) : "Sin fecha") + '</span></div>' +
            '<p><b>Programado:</b> ' + escHtml(formatDateTime(row.fecha_inicio)) + (row.fecha_fin ? " - " + escHtml(formatDateTime(row.fecha_fin)) : "") + ' <b>Categor&iacute;a:</b> ' + escHtml(categoryNameForRow(row)) + ' <b>Funcionario:</b> ' + escHtml(employeeNameForRow(row)) + (ticket ? ' <b>Tarea:</b> #' + escHtml(ticket) : "") + '</p>' +
            '</article>';
        }).join("") + '</div></section>';
      }

      function reportModernEventsListHtml(rows) {
        if (!rows.length) {
          return '<section class="scm-calendar-report-modern-events"><div class="scm-calendar-report-modern-panel-head"><h4><span class="material-symbols-outlined" aria-hidden="true">event_note</span>Eventos creados hoy</h4><small>Sin registros para los filtros</small></div><div class="scm-calendar-report-modern-empty">No hay eventos creados con esos filtros.</div></section>';
        }
        return '<section class="scm-calendar-report-modern-events"><div class="scm-calendar-report-modern-panel-head"><h4><span class="material-symbols-outlined" aria-hidden="true">event_note</span>Eventos creados hoy</h4><small>Mostrando ' + rows.length + ' registro' + (rows.length === 1 ? "" : "s") + ' correspondiente' + (rows.length === 1 ? "" : "s") + ' a los filtros</small></div><div class="scm-calendar-report-modern-table">' + rows.map(function (row) {
          var ticket = String(row.id_ticket || "").trim();
          var created = eventCreatedValue(row);
          var done = String(row.estado || "").toLowerCase() === "si";
          var employee = employeeNameForRow(row);
          var category = categoryNameForRow(row);
          return '<article class="scm-calendar-report-modern-row">' +
            '<div><strong>' + escHtml(timePartFromDateTime(row.fecha_inicio) || "--:--") + '</strong><span>' + (ticket ? "#" + escHtml(ticket) : escHtml(String(row.id || row._ID || "EV"))) + '</span></div>' +
            '<div><strong>' + escHtml(row.titulo || "Evento") + '</strong><span>' + escHtml(formatDateTime(row.fecha_inicio)) + (row.fecha_fin ? " - " + escHtml(formatDateTime(row.fecha_fin)) : "") + '</span></div>' +
            '<div><span class="scm-calendar-report-avatar">' + escHtml(calendarInitialsFromName(employee)) + '</span><small>' + escHtml(employee) + '</small></div>' +
            '<div><em>' + escHtml(category) + '</em></div>' +
            '<div><b class="' + (done ? "is-done" : "is-pending") + '">' + (done ? "Realizada" : "Pendiente") + '</b><small>Creado: ' + escHtml(created ? formatDateTime(created) : "Sin fecha") + '</small></div>' +
            '</article>';
        }).join("") + '</div></section>';
      }

      function eventCreatedValue(row) {
        return String(row && (row.creado_en || row.created_at || row.cct_created || row.fecha_creacion || row.fecha_registro || row.created || "")).trim();
      }

      function eventCreatedKey(row) {
        return eventCreatedValue(row).slice(0, 10);
      }

      function reportScopeEmployeeIds(filters) {
        var selectedEmployee = String((filters && filters.id_empleado) || "").trim();
        if (selectedEmployee) return [selectedEmployee];
        return allowedEmployees.map(getEmployeeId).filter(Boolean);
      }

      function reportCategoryOptionsHtml(current) {
        current = String(current || "");
        return '<option value="">Todas las categor&iacute;as</option>' + calendarAdminCategories().map(function (row) {
          var id = String(row.id || row._ID || row.id_categoria || "").trim();
          var name = calendarCategoryLabel(row) || id;
          return id ? '<option value="' + escHtml(id) + '"' + (id === current ? " selected" : "") + '>' + escHtml(name) + "</option>" : "";
        }).join("");
      }

      function reportEmployeeOptionsHtml(current) {
        current = String(current || "");
        return '<option value="">Todos los funcionarios visibles</option>' + allowedEmployees.map(function (row) {
          return employeeOptionHtml(row, current);
        }).join("");
      }

      function calendarReportShellHtml(defaultDate, defaultEmployee, defaultCategory) {
        return '<div class="scm-calendar-report-shell scm-calendar-report-modern-shell">' +
          '<header class="scm-calendar-report-modern-head"><div class="scm-calendar-report-modern-title"><span class="material-symbols-outlined" aria-hidden="true">analytics</span><div><h3>Informe del d&iacute;a <em>En vivo</em></h3><p>Resumen integral de actividades inmobiliarias y asignaci&oacute;n operativa</p></div></div><div class="scm-calendar-report-modern-head-actions"><span><i class="material-symbols-outlined" aria-hidden="true">calendar_today</i><b data-calendar-report-date-badge>' + escHtml(defaultDate) + '</b></span><button type="button" data-calendar-report-close aria-label="Cerrar"><i class="material-symbols-outlined" aria-hidden="true">close</i></button></div></header>' +
          '<div class="scm-calendar-report-modern-body">' +
          '<form class="scm-calendar-report-filters" data-calendar-report-filters autocomplete="off">' +
          '<label><span>Creado el d&iacute;a</span><input class="input input-bordered input-sm scm-input" type="date" name="creado_en" value="' + escHtml(defaultDate) + '"></label>' +
          '<label><span>Funcionario</span><select class="select select-bordered select-sm scm-select" name="id_empleado">' + reportEmployeeOptionsHtml(defaultEmployee) + '</select></label>' +
          '<label><span>Categor&iacute;a</span><select class="select select-bordered select-sm scm-select" name="id_categoria">' + reportCategoryOptionsHtml(defaultCategory) + '</select></label>' +
          '<button type="submit" class="scm-btn-primary btn btn-primary"><span class="material-symbols-outlined" aria-hidden="true">filter_alt</span>Aplicar</button>' +
          '</form>' +
          '<div data-calendar-report-content><div class="scm-calendar-report-loading">Cargando informe...</div></div>' +
          '</div><footer class="scm-calendar-report-modern-foot"><button type="button" class="scm-calendar-modern-btn scm-calendar-modern-btn--soft" data-calendar-report-close>Cerrar</button><button type="button" class="scm-calendar-modern-btn scm-calendar-modern-btn--orange" data-calendar-report-refresh><span class="material-symbols-outlined" aria-hidden="true">sync</span>Actualizar datos</button></footer>' +
          '</div>';
      }

      function fetchCalendarReportPage(employeeId, page, limit) {
        return calendarApi("filtrar_eventos_admin", {
          pagina: page,
          limite: limit,
          id_empleado: employeeId,
        }).then(function (json) {
          var rows = json && json.success ? extractRows(json.data || []) : [];
          var total = json && json.data && typeof json.data.total !== "undefined" ? parseInt(json.data.total, 10) : rows.length;
          return { rows: rows, total: Number.isNaN(total) ? rows.length : total };
        }).catch(function () {
          return { rows: [], total: 0 };
        });
      }

      function loadCalendarReportRows(filters) {
        filters = filters || {};
        var createdKey = String(filters.creado_en || toDateKey(new Date())).slice(0, 10);
        var categoryId = String(filters.id_categoria || "").trim();
        var ids = reportScopeEmployeeIds(filters);
        if (!ids.length) return Promise.resolve([]);
        var limit = 500;
        return Promise.all(ids.map(function (employeeId) {
          return fetchCalendarReportPage(employeeId, 1, limit).then(function (first) {
            var pages = Math.min(20, Math.max(1, Math.ceil((first.total || first.rows.length) / limit)));
            if (pages <= 1) return first.rows;
            var requests = [];
            for (var page = 2; page <= pages; page += 1) {
              requests.push(fetchCalendarReportPage(employeeId, page, limit));
            }
            return Promise.all(requests).then(function (rest) {
              var rows = first.rows.slice();
              rest.forEach(function (item) { rows = rows.concat(item.rows || []); });
              return rows;
            });
          });
        })).then(function (groups) {
          var rows = [];
          groups.forEach(function (group) {
            rows = rows.concat(group || []);
          });
          return uniqueReportRows(filterRowsByAllowedEmployees(rows)).filter(function (row) {
            if (eventCreatedKey(row) !== createdKey) return false;
            if (categoryId && getCategoryId(row) !== categoryId) return false;
            return true;
          }).sort(function (a, b) {
            return String(eventCreatedValue(b) || "").localeCompare(String(eventCreatedValue(a) || ""));
          });
        });
      }

      function calendarReportHtml(rowsToday, filters) {
        rowsToday = rowsToday || [];
        filters = filters || {};
        var selectedEmployee = String(filters.id_empleado || "").trim();
        var employee = allowedEmployees.find(function (row) { return getEmployeeId(row) === selectedEmployee; });
        var categoryId = String(filters.id_categoria || "").trim();
        var categoryLabel = categoryId && categoriesById[categoryId] ? String(categoriesById[categoryId].nombre || categoriesById[categoryId].categoria || categoryId) : "Todas las categorias";
        var pendingRows = rowsToday.filter(function (row) { return String(row.estado || "").toLowerCase() !== "si"; });
        var doneRows = rowsToday.filter(function (row) { return String(row.estado || "").toLowerCase() === "si"; });
        var scheduledTodayRows = rowsToday.filter(function (row) { return eventDateKey(row) === String(filters.creado_en || "").slice(0, 10); });
        var categoryGroups = countReportGroups(rowsToday, categoryNameForRow);
        var employeeGroups = countReportGroups(rowsToday, employeeNameForRow);
        var scopeLabel = employee ? (employee.nombre || employee.funcionario || selectedEmployee) : "Todos los funcionarios visibles";
        return '<div class="scm-calendar-report-modal scm-calendar-report-modern-modal">' +
          '<div class="scm-calendar-report-modern-summary"><span>Filtros activos:</span><b>Fecha: ' + escHtml(filters.creado_en || toDateKey(new Date())) + '</b><b>Funcionario: ' + escHtml(scopeLabel) + '</b><b>Categor&iacute;a: ' + escHtml(categoryLabel) + '</b></div>' +
          '<div class="scm-calendar-report-modern-kpis">' +
          '<div><span>Creados</span><strong>' + rowsToday.length + '</strong><small>Total</small></div>' +
          '<div><span>Categor&iacute;as</span><strong>' + categoryGroups.length + '</strong><small>Activas</small></div>' +
          '<div><span>Equipo</span><strong>' + employeeGroups.length + '</strong><small>Asignados</small></div>' +
          '<div><span>Mismo d&iacute;a</span><strong>' + scheduledTodayRows.length + '</strong><small>Urgente</small></div>' +
          '<div class="is-warning"><span>Pendientes</span><strong>' + pendingRows.length + '</strong><small>Atenci&oacute;n</small></div>' +
          '<div class="is-ok"><span>Realizadas</span><strong>' + doneRows.length + '</strong><small>' + (rowsToday.length ? Math.round((doneRows.length / rowsToday.length) * 100) : 0) + '% OK</small></div>' +
          '</div>' +
          '<div class="scm-calendar-report-modern-columns">' +
          reportModernGroupListHtml("Eventos por categoria", categoryGroups.length + " tipologia" + (categoryGroups.length === 1 ? "" : "s"), "pie_chart", categoryGroups, "Sin categorias para hoy.") +
          reportModernGroupListHtml("Carga por funcionario", "Operaciones del dia", "badge", employeeGroups, "Sin funcionarios para hoy.") +
          '</div>' +
          reportModernEventsListHtml(rowsToday) +
          '</div>';
      }

      function openCalendarReport() {
        if (!window.Swal || typeof window.Swal.fire !== "function") {
          showToast("error", "No esta disponible el popup de informe.");
          return;
        }
        var defaultDate = toDateKey(new Date());
        var defaultEmployee = selectedEmployeeFromFilter();
        var defaultCategory = filterForm && filterForm.querySelector('[name="id_categoria"]') ? filterForm.querySelector('[name="id_categoria"]').value : "";
        window.Swal.fire({
          title: "",
          html: calendarReportShellHtml(defaultDate, defaultEmployee, defaultCategory),
          width: 980,
          customClass: { popup: "scm-calendar-swal-popup scm-calendar-report-swal scm-calendar-report-modern-swal" },
          showConfirmButton: false,
          showCancelButton: false,
          didOpen: function () {
            var popup = window.Swal.getPopup();
            var form = popup ? popup.querySelector("[data-calendar-report-filters]") : null;
            var content = popup ? popup.querySelector("[data-calendar-report-content]") : null;
            var dateBadge = popup ? popup.querySelector("[data-calendar-report-date-badge]") : null;
            function currentReportFilters() {
              if (!form) return { creado_en: defaultDate, id_empleado: defaultEmployee, id_categoria: defaultCategory };
              var fd = new FormData(form);
              return {
                creado_en: fd.get("creado_en") || defaultDate,
                id_empleado: fd.get("id_empleado") || "",
                id_categoria: fd.get("id_categoria") || "",
              };
            }
            function renderReport() {
              var filters = currentReportFilters();
              if (dateBadge) dateBadge.textContent = String(filters.creado_en || defaultDate);
              if (content) content.innerHTML = '<div class="scm-calendar-report-loading">Cargando informe por fecha de creaci&oacute;n...</div>';
              loadCalendarReportRows(filters).then(function (rows) {
                if (content) content.innerHTML = calendarReportHtml(rows, filters);
              }).catch(function () {
                if (content) content.innerHTML = '<div class="scm-calendar-report-empty">No se pudo cargar el informe del d&iacute;a.</div>';
              });
            }
            if (form) {
              form.addEventListener("submit", function (e) {
                e.preventDefault();
                renderReport();
              });
              form.querySelectorAll("input, select").forEach(function (field) {
                field.addEventListener("change", renderReport);
              });
            }
            if (popup) {
              popup.querySelectorAll("[data-calendar-report-close]").forEach(function (btn) {
                btn.addEventListener("click", function () { window.Swal.close(); });
              });
              popup.querySelectorAll("[data-calendar-report-refresh]").forEach(function (btn) {
                btn.addEventListener("click", renderReport);
              });
            }
            renderReport();
          },
        });
      }

      function calendarEventById(id) {
        id = String(id || "").trim();
        if (!id) return null;
        return calendarEvents.concat(calendarPendingRows).find(function (row) {
          return String(row.id || row._ID || row.event_id || "").trim() === id;
        }) || null;
      }

      function calendarItemById(id, kind) {
        id = String(id || "").trim();
        kind = String(kind || "").trim();
        if (!id) return null;
        return calendarEvents.concat(calendarPendingRows).find(function (row) {
          var rowId = String(row.id || row._ID || row.event_id || "").trim();
          return rowId === id && (!kind || calendarItemKind(row) === kind);
        }) || null;
      }

      function calendarEventByTicket(ticketId) {
        ticketId = String(ticketId || "").trim();
        if (!ticketId) return null;
        return calendarEvents.concat(calendarPendingRows).find(function (row) {
          return String(row.id_ticket || row.ticket || "").trim() === ticketId;
        }) || null;
      }

      function compactCalendarActionMessage(message) {
        message = String(message || "").trim();
        if (normalizeText(message).indexOf("reporte comercial") !== -1) {
          return "El calendario no permite cerrar este evento hasta completar el reporte comercial asociado.";
        }
        return message;
      }

      function confirmCalendarStateChange(options) {
        options = options || {};
        var action = String(options.action || "").trim();
        var payload = options.payload || {};
        var title = String(options.title || "Actualizar item").trim();
        var text = String(options.text || "Confirma la actualización.").trim();
        var confirmButtonText = String(options.confirmButtonText || "Confirmar").trim();
        var successMessage = String(options.successMessage || "Item actualizado.").trim();
        if (!action) {
          showToast("error", "No se encontró la acción del calendario.");
          return;
        }
        function runRequest() {
          return calendarApi(action, payload).then(function (json) {
            if (!json || !json.success) throw new Error((json && json.message) || "No se pudo actualizar el item.");
            return json;
          });
        }
        if (!window.Swal || typeof window.Swal.fire !== "function") {
          if (!window.confirm(text)) return;
          runRequest()
            .then(function (json) {
              showToast("success", json.message || successMessage);
              loadEvents();
            })
            .catch(function (err) {
              showToast("error", compactCalendarActionMessage(err && err.message) || "No se pudo actualizar el item.");
            });
          return;
        }
        window.Swal.fire({
          title: title,
          text: text,
          icon: "question",
          showCancelButton: true,
          confirmButtonText: confirmButtonText,
          cancelButtonText: "Cerrar",
          customClass: { popup: "scm-calendar-swal-popup scm-calendar-state-swal" },
          preConfirm: function () {
            window.Swal.showLoading();
            return runRequest().catch(function (err) {
              window.Swal.showValidationMessage(compactCalendarActionMessage(err && err.message) || "No se pudo actualizar el item.");
              return false;
            });
          },
        }).then(function (result) {
          if (!result.isConfirmed || !result.value) return;
          showToast("success", result.value.message || successMessage);
          loadEvents();
        });
      }

      function completeCalendarTask(taskId) {
        var row = calendarItemById(taskId, "tarea") || {};
        var title = String(row.titulo || "esta tarea").trim();
        confirmCalendarStateChange({
          action: "actualizar_tarea_estado",
          payload: { id_tarea: taskId, estado: "realizada" },
          title: "Marcar tarea realizada",
          text: "¿Quieres marcar \"" + title + "\" como realizada?",
          confirmButtonText: "Marcar realizada",
          successMessage: "Tarea marcada como realizada.",
        });
      }

      function updateCalendarReminderState(reminderId, estado) {
        estado = estado === "cancelado" ? "cancelado" : "enviado";
        var row = calendarItemById(reminderId, "recordatorio") || {};
        var title = String(row.titulo || "este recordatorio").trim();
        confirmCalendarStateChange({
          action: "actualizar_recordatorio_estado",
          payload: { id_recordatorio: reminderId, estado: estado },
          title: estado === "cancelado" ? "Cancelar recordatorio" : "Marcar recordatorio enviado",
          text: estado === "cancelado"
            ? "¿Quieres cancelar \"" + title + "\"?"
            : "¿Quieres marcar \"" + title + "\" como enviado?",
          confirmButtonText: estado === "cancelado" ? "Cancelar recordatorio" : "Marcar enviado",
          successMessage: estado === "cancelado" ? "Recordatorio cancelado." : "Recordatorio marcado como enviado.",
        });
      }

      function calendarDetailValue(row, keys) {
        for (var i = 0; i < keys.length; i += 1) {
          var value = row && row[keys[i]];
          if (value !== undefined && value !== null && String(value).trim() !== "") {
            return String(value).trim();
          }
        }
        return "";
      }

      function calendarDetailFieldHtml(label, value, wide) {
        value = String(value || "").trim();
        if (!value) return "";
        return '<div' + (wide ? ' class="is-wide"' : "") + '><small>' + escHtml(label) + '</small><strong>' + escHtml(value) + '</strong></div>';
      }

      function calendarInitialsFromName(name) {
        var parts = String(name || "").trim().split(/\s+/).filter(Boolean);
        if (!parts.length) return "SK";
        if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
        return (parts[0].charAt(0) + parts[parts.length - 1].charAt(0)).toUpperCase();
      }

      function calendarDetailCardHtml(icon, label, value, wide, extraHtml) {
        value = String(value || "").trim();
        icon = String(icon || "").trim();
        if (!value && !extraHtml) return "";
        return '<div class="scm-calendar-detail-info-card' + (wide ? " is-wide" : "") + (!icon ? " is-avatar-card" : "") + '">' +
          '<span class="scm-calendar-detail-icon material-symbols-outlined" aria-hidden="true">' + escHtml(icon) + '</span>' +
          '<div class="scm-calendar-detail-info-body"><small>' + escHtml(label) + '</small>' +
          (value ? '<strong>' + escHtml(value) + '</strong>' : "") +
          (extraHtml || "") +
          '</div></div>';
      }

      // Detalle del evento con el diseño del panel (encabezado claro, datos en tarjetas, tokens del panel). Un evento realizado
      // o cancelado ya pasó: solo se ve, con su resultado, y se puede abrir su tarea; no se edita, traslada ni cancela.
      function calendarEventDetailHtml(row) {
        var eventId = String(row.id || row._ID || row.event_id || "").trim();
        var ticket = String(row.id_ticket || row.ticket || "").trim();
        var estado = String(row.estado || "").toLowerCase().trim();
        var isCancelled = estado === "cancelado";
        var isDone = estado === "si" || isCancelled;
        var title = String(row.titulo || row.title || "Evento").trim();
        var location = calendarDetailValue(row, ["ubicacion", "lugar", "direccion"]);
        var description = calendarDetailValue(row, ["descripcion", "detalle"]);
        var result = isDone ? calendarDetailValue(row, ["observacion"]) : "";
        var employee = employeeNameForRow(row);
        var category = categoryNameForRow(row);
        var color = /^#[0-9a-f]{6}$/i.test(String(row.color || "")) ? String(row.color) : "#1e3c76";
        var start = String(row.fecha_inicio || row.fecha || row.start || "");
        var end = String(row.fecha_fin || row.end || "");
        var day = datePartFromDateTime(start);
        var dayLabel = day ? new Date(day + "T12:00:00").toLocaleDateString("es-CO", { weekday: "long", day: "numeric", month: "long", year: "numeric" }) : "";
        var hours = [timePartFromDateTime(start), timePartFromDateTime(end)].filter(Boolean).join(" – ");
        var status = isCancelled ? ["is-cancelled", "event_busy", "Cancelado"] : (isDone ? ["is-done", "task_alt", "Realizado"] : ["is-pending", "schedule", "Pendiente"]);
        function item(icon, label, valueHtml, wide) {
          return '<div class="scm-evd-item' + (wide ? " is-wide" : "") + '"><span class="scm-evd-item-icon material-symbols-outlined" aria-hidden="true">' + icon + '</span><div><small>' + escHtml(label) + "</small>" + valueHtml + "</div></div>";
        }
        var taskButton = ticket ? '<button type="button" class="scm-evd-btn scm-evd-btn--soft" data-scm-calendar-view-ticket data-event-id="' + escHtml(eventId) + '" data-ticket-id="' + escHtml(ticket) + '"><span class="material-symbols-outlined" aria-hidden="true">assignment</span>Ver tarea #' + escHtml(ticket) + "</button>" : "";
        var actions = "";
        if (eventId && !isDone) {
          actions = '<button type="button" class="scm-evd-btn scm-evd-btn--success" data-scm-calendar-complete-event data-event-id="' + escHtml(eventId) + '"><span class="material-symbols-outlined" aria-hidden="true">check_circle</span>Marcar realizado</button>' +
            '<button type="button" class="scm-evd-btn scm-evd-btn--soft" data-scm-calendar-reschedule-event data-event-id="' + escHtml(eventId) + '"><span class="material-symbols-outlined" aria-hidden="true">event_repeat</span>Trasladar</button>' +
            '<button type="button" class="scm-evd-btn scm-evd-btn--soft" data-scm-calendar-edit-event data-event-id="' + escHtml(eventId) + '"><span class="material-symbols-outlined" aria-hidden="true">edit</span>Editar</button>' +
            (window.SCMCommercialCalendarForm ? '<button type="button" class="scm-evd-btn scm-evd-btn--danger" data-scm-calendar-cancel-event data-event-id="' + escHtml(eventId) + '"><span class="material-symbols-outlined" aria-hidden="true">event_busy</span>Cancelar</button>' : "");
        }
        return '<div class="scm-evd">' +
          '<header class="scm-evd-head" style="--evd-color:' + escHtml(color) + '">' +
          '<div class="scm-evd-eyebrow"><span>Evento del calendario</span><span class="scm-evd-status ' + status[0] + '"><span class="material-symbols-outlined" aria-hidden="true">' + status[1] + "</span>" + status[2] + "</span></div>" +
          "<h3>" + escHtml(title) + "</h3>" +
          '<button type="button" class="scm-evd-close" data-scm-calendar-close aria-label="Cerrar" title="Cerrar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>' +
          "</header>" +
          '<section class="scm-evd-body">' +
          '<div class="scm-evd-grid">' +
          item("calendar_today", "Fecha", "<strong>" + escHtml(dayLabel || formatDateTime(start)) + "</strong>" + (hours ? "<span>" + escHtml(hours) + "</span>" : "")) +
          item("category", "Categoría", '<strong class="scm-evd-category"><i style="background:' + escHtml(color) + '"></i>' + escHtml(category || "Sin categoría") + "</strong>") +
          item("person", "Funcionario", "<strong>" + escHtml(employee || "—") + "</strong>") +
          (ticket ? item("assignment", "Tarea", "<strong>#" + escHtml(ticket) + "</strong>") : item("location_on", "Ubicación", "<strong>" + escHtml(location || "—") + "</strong>")) +
          (ticket && location ? item("location_on", "Ubicación", "<strong>" + escHtml(location) + "</strong>", true) : "") +
          "</div>" +
          (description ? '<div class="scm-evd-note"><small>Descripción</small><p>' + calendarRichTextHtml(description) + "</p></div>" : "") +
          (result ? '<div class="scm-evd-note ' + (isCancelled ? "is-cancelled" : "is-done") + '"><small>' + (isCancelled ? "Motivo de la cancelación" : "Resultado") + "</small><p>" + calendarRichTextHtml(result) + "</p></div>" : "") +
          (isDone ? '<p class="scm-evd-readonly"><span class="material-symbols-outlined" aria-hidden="true">lock</span>' + (isCancelled ? "Evento cancelado" : "Evento realizado") + ": solo se puede ver" + (ticket ? " y abrir su tarea." : ".") + "</p>" : "") +
          "</section>" +
          '<footer class="scm-evd-foot"><div>' + actions + "</div><div>" + taskButton +
          '<button type="button" class="scm-evd-btn scm-evd-btn--dark" data-scm-calendar-close>Cerrar</button></div></footer>' +
          "</div>";
      }

      function cssCalendarAttrValue(value) {
        value = String(value || "");
        if (window.CSS && typeof window.CSS.escape === "function") {
          return window.CSS.escape(value);
        }
        return value.replace(/\\/g, "\\\\").replace(/"/g, '\\"');
      }

      // En el panel comercial el caso relacionado es una tarea: se abre su modal de gestión.
      function openCommercialTaskModal(ticketId) {
        ticketId = String(ticketId || "").trim();
        if (!/^\d+$/.test(ticketId) || !document.getElementById("commercial-case-modal")) return false;
        if (window.Swal && typeof window.Swal.isVisible === "function" && window.Swal.isVisible()) window.Swal.close();
        var opener = document.createElement("button");
        opener.type = "button";
        opener.hidden = true;
        opener.setAttribute("data-commercial-open-case", ticketId);
        root.appendChild(opener);
        opener.click();
        opener.remove();
        return true;
      }

      function openLoadedNativeTicket(ticketId) {
        ticketId = String(ticketId || "").trim();
        if (!ticketId || typeof window.scmOpenCase !== "function") return false;
        var selectors = [
          '.scm-btn-case[data-ticket-pk="' + cssCalendarAttrValue(ticketId) + '"]',
          '.scm-btn-case[data-ticket="' + cssCalendarAttrValue(ticketId) + '"]',
        ];
        for (var i = 0; i < selectors.length; i += 1) {
          var btn = root.querySelector(selectors[i]) || document.querySelector(selectors[i]);
          if (btn) {
            window.scmOpenCase(btn);
            window.setTimeout(elevateDashboardDueCaseModal, 30);
            return true;
          }
        }
        return false;
      }

      function openNativeCaseFromCalendarCaseData(caseData, ticketId) {
        caseData = caseData || {};
        if (typeof window.scmOpenCase !== "function") return false;
        var sourceHtml = String(caseData.case_source_html || caseData.caseSourceHtml || "").trim();
        if (!sourceHtml) return false;
        ticketId = String(ticketId || caseData.ticket_pk || caseData.ticket || caseData.id_ticket || "").trim();
        var proxyCard = document.createElement("article");
        proxyCard.className = "scm-ticket-card";
        proxyCard.hidden = true;
        var proxyButton = document.createElement("button");
        proxyButton.type = "button";
        proxyButton.className = "scm-btn-case";
        var proxySource = document.createElement("div");
        proxySource.className = "scm-case-source";
        proxySource.innerHTML = sourceHtml;
        proxyCard.appendChild(proxyButton);
        proxyCard.appendChild(proxySource);
        root.appendChild(proxyCard);
        if (typeof dashboardApplyDueCaseData === "function") {
          dashboardApplyDueCaseData(proxyButton, Object.assign({}, caseData, {
            ticket_pk: caseData.ticket_pk || ticketId,
            ticket: caseData.ticket || caseData.id_ticket || ticketId,
          }));
        } else {
          proxyButton.setAttribute("data-ticket-pk", ticketId);
          proxyButton.setAttribute("data-ticket", String(caseData.ticket || caseData.id_ticket || ticketId));
          proxyButton.setAttribute("data-asunto", String(caseData.asunto || caseData.titulo || caseData.title || "Caso de servicios inmobiliarios"));
          proxyButton.setAttribute("data-estado", String(caseData.estado || caseData.estado_ticket || ""));
          proxyButton.setAttribute("data-admin", String(caseData.admin || caseData.estado_administrativo || ""));
          proxyButton.setAttribute("data-departamento", String(caseData.departamento || caseData.area || ""));
          proxyButton.setAttribute("data-direccion", String(caseData.direccion || caseData.direccion_inmueble || ""));
        }
        window.scmOpenCase(proxyButton);
        window.setTimeout(elevateDashboardDueCaseModal, 30);
        window.setTimeout(function () { proxyCard.remove(); }, 800);
        return true;
      }

      function openNativeCaseFromCalendarTicket(ticket, ticketId) {
        if (!ticket) return false;
        return openNativeCaseFromCalendarCaseData({
          case_source_html: ticket.case_source_html || ticket.caseSourceHtml || "",
          ticket_pk: ticket.ticket_pk || ticket._ID || ticket.id_ticket || ticket.id || ticketId,
          ticket: ticket.id_ticket || ticket.ticket || ticket.id || ticketId,
          asunto: ticket.asunto || ticket.titulo || ticket.title || "Caso de servicios inmobiliarios",
          estado: ticket.estado || ticket.estado_ticket || "",
          admin: ticket.admin || ticket.estado_administrativo || "",
          creado: ticket.creado || ticket.fecha_creacion || ticket.created_at || "",
          empleado: ticket.funcionario || ticket.empleado || ticket.nombre_empleado || "",
          empleado_id: ticket.id_empleado || ticket.id_funcionario || "",
          categoria: ticket.categoria || ticket.tipo_pqrs || ticket.tema_ayuda || ticket.tipo || "",
          departamento: ticket.departamento || ticket.area || "",
          solicitante: ticket.solicitante || ticket.nombre_solicitante || ticket.cliente || "",
          descripcion: ticket.descripcion || ticket.observacion || ticket.detalle || ticket.solicitud || "",
          contrato: ticket.contrato || ticket.id_contrato || "",
          inmueble: ticket.inmueble || ticket.id_inmueble || ticket.id_inmueble_web || "",
          direccion: ticket.direccion || ticket.direccion_inmueble || "",
          barrio: ticket.barrio || "",
        }, ticketId);
      }

      function calendarNativeCaseDueType(row) {
        var raw = String((row && (row.tipo_vencimiento || row.due_type || row.dueType || row.vencimiento_tipo)) || "").trim();
        if (raw) return raw;
        if (row && (row.id_ticket || row.ticket)) return "calendar_ticket";
        var category = normalizeText(categoryNameForRow(row || {}));
        var title = normalizeText((row && (row.titulo || row.title)) || "");
        if (category.indexOf("preventiva") !== -1 || title.indexOf("preventiva") !== -1) {
          return "preventiva_cita_sin_realizar";
        }
        return "ticket_preventiva_sin_cita";
      }

      function loadNativeCalendarCase(ticketId, eventRow) {
        ticketId = String(ticketId || "").trim();
        if (!ticketId || !actionAdminDueCase) return Promise.reject(new Error("No esta configurada la carga del caso completo."));
        if (calendarNativeCaseCache[ticketId]) return Promise.resolve(calendarNativeCaseCache[ticketId]);
        if (calendarNativeCasePromiseByTicket[ticketId]) return calendarNativeCasePromiseByTicket[ticketId];
        var payload = {
          tipo_vencimiento: calendarNativeCaseDueType(eventRow || {}),
          ticket_pk: ticketId,
          id_ticket: ticketId,
          ticket: ticketId,
        };
        ["cotizacion_id", "id_cotizacion", "id_revision_preventiva", "revision_id"].forEach(function (key) {
          if (eventRow && eventRow[key]) payload[key] = eventRow[key];
        });
        calendarNativeCasePromiseByTicket[ticketId] = dashboardAction(actionAdminDueCase, payload)
          .then(function (data) {
            var caseData = data && data.case ? data.case : data;
            if (!caseData || !String(caseData.case_source_html || "").trim()) {
              throw new Error("No se pudo cargar el popup completo del caso.");
            }
            calendarNativeCaseCache[ticketId] = caseData;
            return caseData;
          })
          .finally(function () {
            delete calendarNativeCasePromiseByTicket[ticketId];
          });
        return calendarNativeCasePromiseByTicket[ticketId];
      }

      function ticketIdFromRow(ticket) {
        return String((ticket && (ticket._ID || ticket.id_ticket || ticket.id || ticket.ticket_pk)) || "").trim();
      }

      function findTicketInRows(ticketId, rows) {
        ticketId = String(ticketId || "").trim();
        return (rows || []).find(function (ticket) {
          return ticketIdFromRow(ticket) === ticketId || String(ticket.id_ticket || "").trim() === ticketId;
        }) || null;
      }

      function calendarTicketDetailHtml(ticket, eventRow, ticketId) {
        ticket = ticket || {};
        ticketId = String(ticketId || ticketIdFromRow(ticket) || "").trim();
        var description = calendarDetailValue(ticket, ["descripcion", "observacion", "detalle", "solicitud"]);
        var eventTitle = eventRow ? String(eventRow.titulo || eventRow.title || "").trim() : "";
        var eventId = eventRow ? String(eventRow.id || eventRow._ID || eventRow.event_id || "").trim() : "";
        var ticketTitle = ticketId ? "Caso #" + ticketId : (ticketIdFromRow(ticket) ? ticketLabel(ticket) : "Caso");
        return '<div class="scm-calendar-native-detail scm-calendar-ticket-native-detail">' +
          '<div class="scm-case-calendar-event-mini-head"><span>Detalle del caso</span><strong>' + escHtml(ticketTitle) + '</strong></div>' +
          '<div class="scm-case-calendar-event-mini-grid">' +
          calendarDetailFieldHtml("Ticket", ticketId ? "#" + ticketId : "", false) +
          calendarDetailFieldHtml("Solicitante", calendarDetailValue(ticket, ["solicitante", "nombre_solicitante", "cliente"]), false) +
          calendarDetailFieldHtml("Contrato", calendarDetailValue(ticket, ["contrato", "id_contrato"]), false) +
          calendarDetailFieldHtml("Inmueble", calendarDetailValue(ticket, ["inmueble", "id_inmueble", "id_inmueble_web"]), false) +
          calendarDetailFieldHtml("Departamento", calendarDetailValue(ticket, ["departamento", "area"]), false) +
          calendarDetailFieldHtml("Categoria", calendarDetailValue(ticket, ["categoria", "tipo_pqrs", "tema_ayuda", "tipo"]), false) +
          calendarDetailFieldHtml("Estado", calendarDetailValue(ticket, ["estado", "estado_ticket"]), false) +
          calendarDetailFieldHtml("Estado administrativo", calendarDetailValue(ticket, ["estado_administrativo", "admin"]), false) +
          calendarDetailFieldHtml("Funcionario", calendarDetailValue(ticket, ["funcionario", "empleado", "nombre_empleado"]) || (eventRow ? employeeNameForRow(eventRow) : ""), false) +
          calendarDetailFieldHtml("Direccion", calendarDetailValue(ticket, ["direccion", "direccion_inmueble"]), true) +
          (eventTitle ? calendarDetailFieldHtml("Evento relacionado", eventTitle, true) : "") +
          "</div>" +
          (description ? '<div class="scm-case-calendar-event-mini-description"><small>Descripci&oacute;n</small><p>' + calendarRichTextHtml(description) + "</p></div>" : "") +
          (!ticketIdFromRow(ticket) ? '<p class="scm-calendar-native-note">No encontr&eacute; el caso cargado en esta vista; te muestro la informaci&oacute;n disponible desde el calendario.</p>' : "") +
          (eventId ? '<div class="scm-case-calendar-event-mini-actions"><button type="button" class="scm-calendar-action-btn scm-calendar-action-btn--ghost" data-scm-calendar-view-event data-event-id="' + escHtml(eventId) + '">Ver evento relacionado</button></div>' : "") +
          "</div>";
      }

      function bindCalendarNativePopupActions(eventRow, options, state) {
        options = options || {};
        state = state || { navigating: false };
        var popup = window.Swal && window.Swal.getPopup ? window.Swal.getPopup() : null;
        if (!popup) return;
        popup.addEventListener("click", function (event) {
          var eventBtn = event.target && event.target.closest ? event.target.closest("[data-scm-calendar-view-event]") : null;
          if (eventBtn) {
            event.preventDefault();
            var viewEventId = eventBtn.getAttribute("data-event-id") || "";
            state.navigating = true;
            window.Swal.close();
            window.setTimeout(function () { openCalendarEventDetailPopup(viewEventId, { returnTo: options.returnTo }); }, 50);
            return;
          }
          var ticketBtn = event.target && event.target.closest ? event.target.closest("[data-scm-calendar-view-ticket]") : null;
          if (ticketBtn) {
            event.preventDefault();
            var ticketId = ticketBtn.getAttribute("data-ticket-id") || "";
            var ticketEventId = ticketBtn.getAttribute("data-event-id") || (eventRow ? String(eventRow.id || eventRow._ID || eventRow.event_id || "") : "");
            state.navigating = true;
            var openedNative = openCalendarTicketDetailPopup(ticketId, ticketEventId, {
              returnTo: function () { openCalendarEventDetailPopup(ticketEventId, { returnTo: options.returnTo }); },
            });
            if (openedNative) state.navigating = false;
            return;
          }
          var completeBtn = event.target && event.target.closest ? event.target.closest("[data-scm-calendar-complete-event]") : null;
          if (completeBtn) {
            event.preventDefault();
            var completeId = completeBtn.getAttribute("data-event-id") || "";
            state.navigating = true;
            window.Swal.close();
            window.setTimeout(function () {
              openCompleteEventPopup(completeId, {
                returnTo: function () { openCalendarEventDetailPopup(completeId, { returnTo: options.returnTo }); },
              });
            }, 50);
            return;
          }
          var cancelEventBtn = event.target && event.target.closest ? event.target.closest("[data-scm-calendar-cancel-event]") : null;
          if (cancelEventBtn) {
            event.preventDefault();
            var cancelId = cancelEventBtn.getAttribute("data-event-id") || "";
            var cancelRow = calendarEventById(cancelId) || {};
            state.navigating = true;
            window.Swal.close();
            window.setTimeout(function () {
              window.SCMCommercialCalendarForm.cancel({
                eventId: cancelId,
                title: cancelRow.titulo || "",
                returnTo: function () { openCalendarEventDetailPopup(cancelId, { returnTo: options.returnTo }); },
                onSaved: function () { loadEvents(); },
              });
            }, 50);
            return;
          }
          var rescheduleBtn = event.target && event.target.closest ? event.target.closest("[data-scm-calendar-reschedule-event]") : null;
          if (rescheduleBtn) {
            event.preventDefault();
            var rescheduleId = rescheduleBtn.getAttribute("data-event-id") || "";
            state.navigating = true;
            window.Swal.close();
            window.setTimeout(function () {
              openRescheduleEventPopup(rescheduleId, {
                returnTo: function () { openCalendarEventDetailPopup(rescheduleId, { returnTo: options.returnTo }); },
              });
            }, 50);
            return;
          }
          var editBtn = event.target && event.target.closest ? event.target.closest("[data-scm-calendar-edit-event]") : null;
          if (editBtn) {
            event.preventDefault();
            var editId = editBtn.getAttribute("data-event-id") || "";
            state.navigating = true;
            window.Swal.close();
            window.setTimeout(function () {
              openCalendarEditPopup(editId, "evento", {
                returnTo: function () { openCalendarEventDetailPopup(editId, { returnTo: options.returnTo }); },
              });
            }, 50);
            return;
          }
          var closeBtn = event.target && event.target.closest ? event.target.closest("[data-scm-calendar-close]") : null;
          if (closeBtn) {
            event.preventDefault();
            window.Swal.close();
          }
        });
      }

      function openCalendarEditPopup(itemId, kind, options) {
        options = options || {};
        if (!window.Swal || typeof window.Swal.fire !== "function") return;
        var row = calendarItemById(itemId, kind);
        if (!row || (kind !== "evento" && kind !== "recordatorio")) {
          showToast("error", "No encontre el elemento para editar.");
          return;
        }
        var isReminder = kind === "recordatorio";
        if (isReminder && calendarItemIsDone(row)) {
          showToast("error", "Solo se pueden editar recordatorios pendientes.");
          return;
        }
        var categoryId = getCategoryId(row);
        var categoryOptions = calendarAdminCategories().map(function (category) {
          var id = String(category.id || category._ID || category.id_categoria || "").trim();
          return id ? '<option value="' + escHtml(id) + '"' + (id === categoryId ? ' selected' : '') + '>' + escHtml(calendarCategoryLabel(category) || "Categoria") + '</option>' : "";
        }).join("");
        if (categoryId && categoryOptions.indexOf('value="' + escHtml(categoryId) + '"') === -1) {
          categoryOptions += '<option value="' + escHtml(categoryId) + '" selected>' + escHtml(row.categoria || "Categoria actual") + '</option>';
        }
        var dateValue = datePartFromDateTime(row.recordatorio_at || row.fecha_inicio);
        var timeValue = timePartFromDateTime(row.recordatorio_at || row.fecha_inicio);
        var noticeMinutes = Number(row.meta && row.meta.aviso_minutos_antes !== undefined ? row.meta.aviso_minutos_antes : 0);
        var html = '<div class="scm-calendar-create-shell"><div class="scm-calendar-create-head"><div class="scm-calendar-create-title"><strong>Editar ' + (isReminder ? 'recordatorio' : 'evento') + '</strong></div></div>' +
          '<form class="scm-calendar-popup-form scm-calendar-create-form" data-scm-calendar-edit-form autocomplete="off"><div class="scm-calendar-create-main">' +
          '<label class="scm-seg-field scm-calendar-field-full"><span>T&iacute;tulo</span><input class="input input-bordered input-sm scm-input" name="titulo" required value="' + escHtml(row.titulo || "") + '"></label>' +
          '<label class="scm-seg-field scm-calendar-field-full"><span>Descripci&oacute;n</span><textarea class="textarea textarea-bordered textarea-sm scm-textarea" name="descripcion" rows="3">' + escHtml(isReminder ? (row.mensaje || row.descripcion || "") : (row.descripcion || "")) + '</textarea></label>' +
          (isReminder
            ? '<div class="scm-calendar-create-row scm-calendar-date-row"><label class="scm-seg-field"><span>Fecha</span><input class="input input-bordered input-sm scm-input" type="date" name="fecha" required value="' + escHtml(dateValue) + '"></label><label class="scm-seg-field"><span>Hora del recordatorio</span><input class="input input-bordered input-sm scm-input" type="time" name="hora" required value="' + escHtml(timeValue) + '"></label></div>' +
              '<label class="scm-seg-field scm-calendar-field-full"><span>Aviso por WhatsApp (minutos antes)</span><input class="input input-bordered input-sm scm-input" type="number" name="aviso_minutos_antes" min="0" max="1440" step="1" required value="' + escHtml(noticeMinutes) + '"></label>'
            : '<label class="scm-seg-field scm-calendar-field-full"><span>Ubicaci&oacute;n</span><input class="input input-bordered input-sm scm-input" name="ubicacion" value="' + escHtml(row.ubicacion || "") + '"></label>' +
              '<label class="scm-seg-field scm-calendar-field-full"><span>Categor&iacute;a</span><select class="select select-bordered select-sm scm-select" name="id_categoria" required>' + categoryOptions + '</select></label>') +
          '</div></form></div>';
        window.Swal.fire({
          title: "",
          html: html,
          width: 720,
          customClass: { popup: "scm-calendar-swal-popup scm-calendar-native-swal scm-calendar-edit-swal" },
          showCancelButton: true,
          confirmButtonText: "Guardar cambios",
          cancelButtonText: "Cerrar",
          preConfirm: function () {
            var popup = window.Swal.getPopup();
            var form = popup && popup.querySelector("[data-scm-calendar-edit-form]");
            if (!form || !form.reportValidity()) return false;
            var fd = new FormData(form);
            var payload = { titulo: String(fd.get("titulo") || "").trim(), descripcion: String(fd.get("descripcion") || "") };
            if (isReminder) {
              payload.id_recordatorio = itemId;
              payload.recordatorio_at = String(fd.get("fecha") || "") + " " + String(fd.get("hora") || "") + ":00";
              payload.aviso_minutos_antes = Number(fd.get("aviso_minutos_antes"));
            } else {
              payload.id = itemId;
              payload.ubicacion = String(fd.get("ubicacion") || "").trim();
              payload.id_categoria = String(fd.get("id_categoria") || "");
            }
            window.Swal.showLoading();
            return calendarApi(isReminder ? "actualizar_recordatorio" : "actualizar_evento", payload).then(function (json) {
              if (!json || !json.success) throw new Error((json && json.message) || "No se pudieron guardar los cambios.");
              return json;
            }).catch(function (err) {
              window.Swal.showValidationMessage(err.message || "No se pudieron guardar los cambios.");
              return false;
            });
          },
        }).then(function (result) {
          if (!result.isConfirmed || !result.value) {
            if (typeof options.returnTo === "function") window.setTimeout(options.returnTo, 80);
            return;
          }
          showToast("success", result.value.message || "Cambios guardados.");
          var data = result.value.data || {};
          if (isReminder && data.aviso_programado === false) showToast("error", "El recordatorio se guardo, pero no se pudo programar el aviso por WhatsApp.", "Aviso pendiente");
          loadEvents();
        });
      }

      function openCalendarItemDetailPopup(itemId, kind) {
        if (!window.Swal || typeof window.Swal.fire !== "function") {
          showToast("error", "No esta disponible el detalle del calendario.");
          return;
        }
        if (kind !== "tarea" && kind !== "recordatorio") return;
        var row = calendarItemById(itemId, kind);
        if (!row) {
          showToast("error", "No encontre el elemento seleccionado.");
          return;
        }
        var label = calendarItemKindLabel(row);
        var description = calendarDetailValue(row, ["descripcion", "detalle", "mensaje"]);
        var dateLabel = kind === "recordatorio" ? "Aviso programado" : "Inicio";
        var dateValue = kind === "recordatorio" ? (row.recordatorio_at || row.fecha_inicio) : row.fecha_inicio;
        var html = '<div class="scm-calendar-event-detail-modern">' +
          '<header class="scm-calendar-event-detail-head"><div><span>Detalle de ' + escHtml(label.toLowerCase()) + '</span></div>' +
          '<h3>' + escHtml(row.titulo || label) + '</h3>' +
          '<button type="button" class="scm-calendar-modern-close" data-scm-calendar-close aria-label="Cerrar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></header>' +
          '<section class="scm-calendar-event-detail-body"><div class="scm-calendar-detail-info-grid">' +
          calendarDetailCardHtml("schedule", dateLabel, formatDateTime(dateValue), false) +
          (kind === "tarea" ? calendarDetailCardHtml("event", "Limite", formatDateTime(row.fecha_limite || row.fecha_fin), false) : "") +
          calendarDetailCardHtml("task_alt", "Estado", calendarItemStatusLabel(row), false) +
          calendarDetailCardHtml("category", "Categoria", categoryNameForRow(row), false) +
          calendarDetailCardHtml("person", "Funcionario", employeeNameForRow(row), false) +
          calendarDetailCardHtml("location_on", "Ubicacion", row.ubicacion || "", true) +
          (kind === "recordatorio" ? calendarDetailCardHtml("notifications", "Canal", row.recordatorio_canal || row.canal || "", false) : "") +
          '</div>' + (description ? '<div class="scm-calendar-detail-description"><div><span>Descripci&oacute;n</span></div><p>' + calendarRichTextHtml(description) + '</p></div>' : "") +
          '</section><footer class="scm-calendar-event-detail-foot"><div>' +
          (kind === "recordatorio" && !calendarItemIsDone(row) ? '<button type="button" class="scm-calendar-modern-btn scm-calendar-modern-btn--soft" data-scm-calendar-edit-item data-item-id="' + escHtml(itemId) + '" data-item-kind="recordatorio">Editar recordatorio</button>' : "") +
          '</div><button type="button" class="scm-calendar-modern-btn scm-calendar-modern-btn--dark" data-scm-calendar-close>Cerrar</button></footer></div>';
        window.Swal.fire({
          title: "",
          html: html,
          width: 720,
          customClass: { popup: "scm-calendar-swal-popup scm-calendar-native-swal scm-calendar-event-detail-swal" },
          showConfirmButton: false,
          didOpen: function () {
            var popup = window.Swal.getPopup();
            if (!popup) return;
            popup.querySelectorAll("[data-scm-calendar-close]").forEach(function (button) {
              button.addEventListener("click", function () { window.Swal.close(); });
            });
            popup.querySelectorAll("[data-scm-calendar-edit-item]").forEach(function (button) {
              button.addEventListener("click", function () {
                window.Swal.close();
                window.setTimeout(function () { openCalendarEditPopup(itemId, kind); }, 50);
              });
            });
          },
        });
      }

      function openCalendarEventDetailPopup(eventId, options) {
        options = options || {};
        if (!window.Swal || typeof window.Swal.fire !== "function") {
          showToast("error", "No esta disponible el detalle del evento.");
          return;
        }
        var row = calendarEventById(eventId);
        if (!row) {
          showToast("error", "No encontre el evento seleccionado.");
          return;
        }
        var state = { navigating: false };
        window.Swal.fire({
          title: "",
          html: calendarEventDetailHtml(row),
          width: 720,
          customClass: { popup: "scm-calendar-swal-popup scm-calendar-native-swal scm-calendar-event-detail-swal" },
          showConfirmButton: false,
          showCancelButton: false,
          didOpen: function () { bindCalendarNativePopupActions(row, options, state); },
        }).then(function () {
          if (!state.navigating && typeof options.returnTo === "function") {
            window.setTimeout(options.returnTo, 80);
          }
        });
      }

      function openCalendarTicketDetailPopup(ticketId, eventId, options) {
        options = options || {};
        ticketId = String(ticketId || "").trim();
        if (!ticketId) {
          showToast("warning", "Este evento no tiene tarea relacionada.");
          return true;
        }
        if (openCommercialTaskModal(ticketId)) return true;
        if (openLoadedNativeTicket(ticketId)) return true;
        var eventRow = calendarEventById(eventId) || calendarEventByTicket(ticketId) || {};
        var employeeId = getEventEmployeeId(eventRow) || selectedEmployeeFromFilter();
        var cachedGroups = Object.keys(ticketCacheByEmployee).map(function (key) {
          return ticketCacheByEmployee[key] || [];
        });
        var cachedTickets = Array.prototype.concat.apply([], cachedGroups);
        var cachedTicket = findTicketInRows(ticketId, cachedTickets);
        if (openNativeCaseFromCalendarTicket(cachedTicket, ticketId)) return true;
        showToast("info", "Cargando la tarea...");
        var loadTickets = employeeId ? loadTicketsForEmployee(employeeId) : Promise.resolve([]);
        loadTickets.then(function (rows) {
          var ticket = findTicketInRows(ticketId, rows) || findTicketInRows(ticketId, cachedTickets);
          if (openNativeCaseFromCalendarTicket(ticket, ticketId)) return null;
          return loadNativeCalendarCase(ticketId, eventRow).then(function (caseData) {
            if (!openNativeCaseFromCalendarCaseData(caseData, ticketId)) {
              throw new Error("No se pudo abrir el popup completo del caso.");
            }
            return null;
          });
        }).catch(function (err) {
          showToast("error", (err && err.message) || "No se pudo abrir el caso completo.");
          if (typeof options.returnTo === "function") {
            window.setTimeout(options.returnTo, 80);
          }
        });
        return true;
      }

      function openRescheduleEventPopup(eventId, options) {
        options = options || {};
        if (!window.Swal || typeof window.Swal.fire !== "function") {
          showToast("error", "No esta disponible el popup para trasladar eventos.");
          return;
        }
        var row = calendarEventById(eventId);
        if (!row) {
          showToast("error", "No encontre el evento seleccionado.");
          return;
        }
        var title = String(row.titulo || row.title || "Evento #" + eventId).trim();
        var categoryName = categoryNameForRow(row);
        var dateValue = datePartFromDateTime(row.fecha_inicio) || selectedDay || toDateKey(new Date());
        var startValue = timePartFromDateTime(row.fecha_inicio);
        var endValue = timePartFromDateTime(row.fecha_fin);
        var ticket = String(row.id_ticket || "").trim();
        var location = String(row.ubicacion || row.lugar || row.direccion || "").trim();
        // Panel comercial: los eventos internos de la tarea (contrato, llaves) no son citas con el cliente.
        var rowMeta = row.meta || {};
        var citaDefault = !!ticket && rowMeta.tipo !== "evento";
        var html = '<form class="scm-calendar-reschedule-modern scm-calendar-reschedule-form" autocomplete="off">' +
          '<header class="scm-calendar-reschedule-head">' +
          '<div class="scm-calendar-reschedule-title"><span class="scm-calendar-reschedule-icon material-symbols-outlined" aria-hidden="true">update</span><div><h3>Trasladar evento <em>Reprogramaci&oacute;n</em></h3><p>Ajuste de fecha, ventana horaria y sincronizaci&oacute;n con tarea operativo</p></div></div>' +
          '<button type="button" class="scm-calendar-modern-close" data-scm-calendar-reschedule-cancel aria-label="Cerrar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>' +
          '</header>' +
          '<section class="scm-calendar-reschedule-body">' +
          '<div class="scm-calendar-reschedule-summary">' +
          '<div><strong>' + escHtml(title) + '</strong><span>' + escHtml(categoryName) + (ticket ? " / Cita tecnica" : "") + (location ? ' <i>&bull;</i> ' + escHtml(location) : "") + '</span></div>' +
          '<p><small>Ventana original</small><b>' + escHtml(formatDateTime(row.fecha_inicio || "")) + (row.fecha_fin ? " - " + escHtml(timePartFromDateTime(row.fecha_fin)) : "") + '</b></p>' +
          '</div>' +
          '<div class="scm-calendar-reschedule-grid">' +
          '<label><span><i class="material-symbols-outlined" aria-hidden="true">event_repeat</i>Nueva fecha</span><input type="date" name="fecha" required value="' + escHtml(dateValue) + '"></label>' +
          '<label><span><i class="material-symbols-outlined" aria-hidden="true">schedule</i>Hora inicio</span><input type="time" name="hora_inicio" required value="' + escHtml(startValue) + '"></label>' +
          '<label><span><i class="material-symbols-outlined" aria-hidden="true">hourglass_bottom</i>Hora fin</span><input type="time" name="hora_fin" required value="' + escHtml(endValue) + '"></label>' +
          '</div>' +
          '<label class="scm-calendar-reschedule-field"><span><i class="material-symbols-outlined" aria-hidden="true">location_away</i>¿Es cita presencial?<small>Impacta agenda del equipo de campo</small></span><select name="es_cita"><option value="si"' + (citaDefault ? " selected" : "") + '>Si, requiere presencia en el inmueble</option><option value="no"' + (!citaDefault ? " selected" : "") + '>No, coordinaci&oacute;n remota / tarea interna</option></select></label>' +
          '<label class="scm-calendar-reschedule-field"><span><i class="material-symbols-outlined" aria-hidden="true">edit_note</i>Motivo del traslado<b>Requerido para auditor&iacute;a</b></span><textarea name="observacion" rows="3" required placeholder="Explica claramente por qu&eacute; se traslada este evento..."></textarea></label>' +
          '<label class="scm-calendar-reschedule-field scm-calendar-reschedule-message-field" data-scm-calendar-message-field><span><i class="material-symbols-outlined" aria-hidden="true">mark_chat_unread</i>Mensaje para la tarea / cliente<button type="button" data-scm-calendar-template-default>Plantilla por defecto</button></span><textarea name="descripcion" rows="4" placeholder="Este texto se enviar&aacute; al proceso de la tarea si el evento est&aacute; relacionado."></textarea></label>' +
          '<p class="scm-calendar-reschedule-note"><span class="material-symbols-outlined" aria-hidden="true">notifications_active</span>Si es una cita vinculada a tarea, este texto se enviar&aacute; autom&aacute;ticamente como actualizaci&oacute;n por correo y WhatsApp institucional.</p>' +
          '</section>' +
          '<footer class="scm-calendar-reschedule-foot">' +
          '<button type="button" class="scm-calendar-modern-btn scm-calendar-modern-btn--soft" data-scm-calendar-reschedule-cancel><span class="material-symbols-outlined" aria-hidden="true">arrow_back</span>Cancelar</button>' +
          '<div><button type="submit" class="scm-calendar-modern-btn scm-calendar-modern-btn--orange"><span class="material-symbols-outlined" aria-hidden="true">schedule_send</span>Guardar traslado</button></div>' +
          '</footer>' +
          '</form>';
        window.Swal.fire({
          title: "",
          html: html,
          width: 760,
          customClass: { popup: "scm-calendar-swal-popup scm-calendar-reschedule-swal scm-calendar-reschedule-modern-swal" },
          showCancelButton: true,
          confirmButtonText: "Guardar traslado",
          cancelButtonText: "Cerrar",
          focusConfirm: false,
          didOpen: function () {
            var popup = window.Swal.getPopup();
            var form = popup ? popup.querySelector(".scm-calendar-reschedule-form") : null;
            if (!form) return;
            var dateInput = form.querySelector('[name="fecha"]');
            var startInput = form.querySelector('[name="hora_inicio"]');
            var endInput = form.querySelector('[name="hora_fin"]');
            var citaSelect = form.querySelector('[name="es_cita"]');
            var observationInput = form.querySelector('[name="observacion"]');
            var descriptionInput = form.querySelector('[name="descripcion"]');
            var messageField = form.querySelector("[data-scm-calendar-message-field]");
            function syncMessageVisibility() {
              var showMessage = !!(citaSelect && citaSelect.value === "si");
              if (messageField) messageField.hidden = !showMessage;
              if (!showMessage && descriptionInput) {
                descriptionInput.value = "";
                descriptionInput.setAttribute("data-auto-calendar-text", "0");
              }
            }
            function maybeAutofillRescheduleDescription() {
              if (!descriptionInput || !dateInput || !startInput || !endInput) return;
              if (!ticket || !isCalendarAppointmentCategoryName(categoryName) || (citaSelect && citaSelect.value !== "si")) return;
              if (descriptionInput.value && descriptionInput.getAttribute("data-auto-calendar-text") !== "1") return;
              descriptionInput.value = buildRescheduleDescription(title, dateInput.value, startInput.value, endInput.value, observationInput ? observationInput.value.trim() : "");
              descriptionInput.setAttribute("data-auto-calendar-text", "1");
            }
            [dateInput, startInput, endInput, citaSelect, observationInput].forEach(function (field) {
              if (field) field.addEventListener("input", maybeAutofillRescheduleDescription);
              if (field) field.addEventListener("change", maybeAutofillRescheduleDescription);
            });
            if (descriptionInput) {
              descriptionInput.addEventListener("input", function () {
                descriptionInput.setAttribute("data-auto-calendar-text", "0");
              });
            }
            if (citaSelect) citaSelect.addEventListener("change", syncMessageVisibility);
            form.addEventListener("submit", function (event) {
              event.preventDefault();
              window.Swal.clickConfirm();
            });
            form.querySelectorAll("[data-scm-calendar-reschedule-cancel]").forEach(function (btn) {
              btn.addEventListener("click", function () { window.Swal.clickCancel(); });
            });
            var restoreTemplateBtn = form.querySelector("[data-scm-calendar-template-default]");
            if (restoreTemplateBtn && descriptionInput) {
              restoreTemplateBtn.addEventListener("click", function () {
                descriptionInput.value = buildRescheduleDescription(title, dateInput ? dateInput.value : dateValue, startInput ? startInput.value : startValue, endInput ? endInput.value : endValue, observationInput ? observationInput.value.trim() : "");
                descriptionInput.setAttribute("data-auto-calendar-text", "1");
                descriptionInput.focus();
              });
            }
            syncMessageVisibility();
            maybeAutofillRescheduleDescription();
          },
          preConfirm: function () {
            var popup = window.Swal.getPopup();
            var form = popup ? popup.querySelector(".scm-calendar-reschedule-form") : null;
            if (!form) {
              window.Swal.showValidationMessage("No se encontro el formulario.");
              return false;
            }
            var fd = new FormData(form);
            var date = String(fd.get("fecha") || "");
            var start = String(fd.get("hora_inicio") || "");
            var end = String(fd.get("hora_fin") || "");
            var err = validateCalendarEventTimes(date, start, end);
            if (err) {
              window.Swal.showValidationMessage(err);
              return false;
            }
            var observation = String(fd.get("observacion") || "").trim();
            if (!observation) {
              window.Swal.showValidationMessage("Escribe el motivo del traslado.");
              return false;
            }
            var payload = {
              id_evento: eventId,
              fecha_inicio: date + " " + start + ":00",
              fecha_fin: date + " " + end + ":00",
              observacion: observation,
              es_cita: String(fd.get("es_cita") || "no"),
              descripcion: String(fd.get("descripcion") || "").trim(),
            };
            if (ticket && payload.es_cita === "si" && !payload.descripcion) {
              payload.descripcion = buildRescheduleDescription(title, date, start, end, observation);
            }
            window.Swal.showLoading();
            return calendarApi("trasladar_evento", payload).then(function (json) {
              if (!json || !json.success) throw new Error((json && json.message) || "No se pudo trasladar el evento.");
              if (ticket && payload.es_cita === "si") {
                json._scmCitaNotificationAppointments = [{
                  id_ticket: ticket,
                  id_empleado: getEventEmployeeId(row) || selectedEmployeeFromFilter(),
                  categoria: categoryName,
                  titulo: title,
                  fecha_inicio: payload.fecha_inicio,
                  fecha_fin: payload.fecha_fin,
                  ubicacion: String(row.ubicacion || row.lugar || row.direccion || "").trim(),
                  // Con tiempo de transporte el evento empieza a la hora de salida: al cliente se le avisa la de la cita.
                  transporte_minutos: Number(rowMeta.transporte_minutos || 0),
                  es_cita: "si",
                }];
              }
              return json;
            }).catch(function (err2) {
              window.Swal.showValidationMessage(err2.message || "No se pudo trasladar el evento.");
              return false;
            });
          },
        }).then(function (result) {
          if (!result.isConfirmed || !result.value) {
            if (typeof options.returnTo === "function") window.setTimeout(options.returnTo, 80);
            return;
          }
          showToast("success", result.value.message || "Evento trasladado.");
          if (Array.isArray(result.value._scmCitaNotificationAppointments) && result.value._scmCitaNotificationAppointments.length) {
            notifyCalendarAppointment(root, result.value._scmCitaNotificationAppointments)
              .then(showCalendarNotificationResult);
          }
          loadEvents();
        });
      }

      function openCompleteEventPopup(eventId, options) {
        options = options || {};
        // Si el evento exige reporte comercial se cierra con su propio formulario.
        var reportForm = window.SCMCommercialCalendarForm;
        if (reportForm && !options.reportChecked) {
          var continueNormally = function () {
            options.reportChecked = true;
            openCompleteEventPopup(eventId, options);
          };
          reportForm.prepareReport(eventId).then(function (report) {
            if (!report || !report.habilitado) {
              continueNormally();
              return;
            }
            var reportRow = calendarItemById(eventId, "evento") || {};
            reportForm.openReport({ eventId: eventId, report: report, title: reportRow.titulo || "", returnTo: options.returnTo, onSaved: function () { loadEvents(); } });
          }).catch(continueNormally);
          return;
        }
        if (!window.Swal || typeof window.Swal.fire !== "function") {
          showToast("error", "No esta disponible el popup para marcar eventos.");
          return;
        }
        var row = calendarEventById(eventId) || {};
        var title = String(row.titulo || row.title || "Evento #" + eventId).trim();
        var ticket = String(row.id_ticket || "").trim();
        var categoryName = categoryNameForRow(row);
        var html = '<form class="scm-calendar-complete-modern scm-calendar-complete-form" autocomplete="off">' +
          '<header class="scm-calendar-complete-head">' +
          '<div class="scm-calendar-complete-title"><span class="material-symbols-outlined" aria-hidden="true">done</span><div><h3>Marcar evento realizado <em>Confirmaci&oacute;n</em></h3><p>Control de tareas y registro en bit&aacute;cora</p></div></div>' +
          '<button type="button" class="scm-calendar-modern-close" data-scm-calendar-complete-cancel aria-label="Cerrar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>' +
          '</header>' +
          '<section class="scm-calendar-complete-body">' +
          '<article class="scm-calendar-complete-summary">' +
          '<div><span class="scm-calendar-complete-status"><i></i>En progreso</span>' + (ticket ? '<small>Tarea #' + escHtml(ticket) + '</small>' : "") + '</div>' +
          '<h4>' + escHtml(title) + '</h4>' +
          '<p><span class="material-symbols-outlined" aria-hidden="true">calendar_today</span>' + escHtml(formatDateTime(row.fecha_inicio || "")) + '<span class="material-symbols-outlined" aria-hidden="true">person</span>' + escHtml(employeeNameForRow(row)) + '<b>' + escHtml(categoryName) + '</b></p>' +
          '</article>' +
          '<label class="scm-calendar-complete-field"><span><i class="material-symbols-outlined" aria-hidden="true">chat</i>Observaci&oacute;n de cierre<small>Requerido para auditor&iacute;a</small></span><textarea name="observacion" rows="4" required placeholder="Ingresa notas o comentarios finales del evento...">Realizado</textarea><em>Texto predeterminado</em></label>' +
          '<p class="scm-calendar-complete-note"><span class="material-symbols-outlined" aria-hidden="true">info</span>Este texto se guardar&aacute; por defecto. Si tienes informaci&oacute;n adicional, puedes ampliarlo antes de guardar.</p>' +
          '<label class="scm-calendar-complete-sync"><input type="checkbox" checked disabled><span>Notificar actualizaci&oacute;n y registrar en bit&aacute;cora de actividad</span><b>Auto-sync</b></label>' +
          '</section>' +
          '<footer class="scm-calendar-complete-foot"><button type="button" class="scm-calendar-modern-btn scm-calendar-modern-btn--soft" data-scm-calendar-complete-cancel>Cerrar</button><button type="submit" class="scm-calendar-modern-btn scm-calendar-modern-btn--yellow"><span class="material-symbols-outlined" aria-hidden="true">done</span>Marcar realizado</button></footer>' +
          '</form>';
        window.Swal.fire({
          title: "",
          html: html,
          width: 680,
          customClass: { popup: "scm-calendar-swal-popup scm-calendar-complete-swal scm-calendar-complete-modern-swal" },
          showCancelButton: true,
          confirmButtonText: "Marcar realizado",
          cancelButtonText: "Cerrar",
          focusConfirm: false,
          didOpen: function () {
            var popup = window.Swal.getPopup();
            var form = popup ? popup.querySelector(".scm-calendar-complete-form") : null;
            if (!form) return;
            form.addEventListener("submit", function (event) {
              event.preventDefault();
              window.Swal.clickConfirm();
            });
            form.querySelectorAll("[data-scm-calendar-complete-cancel]").forEach(function (btn) {
              btn.addEventListener("click", function () { window.Swal.clickCancel(); });
            });
          },
          preConfirm: function () {
            var popup = window.Swal.getPopup();
            var form = popup ? popup.querySelector(".scm-calendar-complete-form") : null;
            var observation = form ? String(new FormData(form).get("observacion") || "").trim() : "";
            if (!observation) {
              window.Swal.showValidationMessage("La observación es obligatoria.");
              return false;
            }
            window.Swal.showLoading();
            return calendarApi("cambiar_estado", {
              id_evento: eventId,
              observacion: observation,
            }).then(function (json) {
              if (!json || !json.success) throw new Error((json && json.message) || "No se pudo marcar el evento como realizado.");
              return json;
            }).catch(function (err) {
              window.Swal.showValidationMessage(compactCalendarActionMessage(err && err.message) || "No se pudo marcar el evento como realizado.");
              return false;
            });
          },
        }).then(function (result) {
          if (!result.isConfirmed || !result.value) {
            if (typeof options.returnTo === "function") window.setTimeout(options.returnTo, 80);
            return;
          }
          showToast("success", result.value.message || "Evento marcado como realizado.");
          loadEvents();
        });
      }

      function pendingEventRowsHtml(rows, modern, toClose) {
        if (!rows.length) {
          return modern
            ? '<div class="scm-calendar-pending-modern-empty"><span class="material-symbols-outlined" aria-hidden="true">task_alt</span><strong>Sin compromisos vencidos</strong><p>Este funcionario no tiene eventos pendientes vencidos.</p></div>'
            : '<div class="scm-calendar-report-empty">Este funcionario no tiene eventos pendientes vencidos.</div>';
        }
        if (!modern) {
          return '<div class="scm-calendar-report-events scm-calendar-pending-events">' + rows.map(function (row) {
            var legacyId = String(row.id || row._ID || row.event_id || "").trim();
            var legacyTicket = String(row.id_ticket || "").trim();
            return '<article class="scm-calendar-report-event scm-calendar-pending-event-card">' +
              '<div class="scm-calendar-pending-event-head"><strong>' + escHtml(row.titulo || "Evento") + '</strong><span>' + escHtml(formatDateTime(row.fecha_inicio)) + (row.fecha_fin ? " - " + escHtml(formatDateTime(row.fecha_fin)) : "") + '</span></div>' +
              '<p class="scm-calendar-pending-event-meta"><b>Categor&iacute;a:</b> ' + escHtml(categoryNameForRow(row)) + ' <b>Funcionario:</b> ' + escHtml(employeeNameForRow(row)) + (legacyTicket ? ' <b>Tarea:</b> #' + escHtml(legacyTicket) : "") + '</p>' +
              '<div class="scm-calendar-event-actions scm-calendar-pending-event-actions">' +
              (legacyId ? '<button type="button" class="scm-calendar-action-btn scm-calendar-action-btn--ghost" data-scm-calendar-view-event data-event-id="' + escHtml(legacyId) + '">Ver evento</button>' : "") +
              (legacyTicket ? '<button type="button" class="scm-calendar-action-btn scm-calendar-action-btn--ghost" data-scm-calendar-view-ticket data-event-id="' + escHtml(legacyId) + '" data-ticket-id="' + escHtml(legacyTicket) + '">Ver tarea</button>' : "") +
              (legacyId ? '<button type="button" class="scm-calendar-action-btn scm-calendar-action-btn--primary" data-scm-calendar-complete-event data-event-id="' + escHtml(legacyId) + '">Marcar realizado</button>' : "") +
              '</div>' +
              '</article>';
          }).join("") + '</div>';
        }
        return '<div class="scm-calendar-pending-modern-list">' + rows.map(function (row) {
          var id = String(row.id || row._ID || row.event_id || "").trim();
          var ticket = String(row.id_ticket || "").trim();
          return '<article class="scm-calendar-pending-modern-event">' +
            '<div class="scm-calendar-pending-modern-event-head"><div><span>' + escHtml(toClose ? "Sin marcar" : (row.fecha_fin ? "Vence: " + formatDateTime(row.fecha_fin) : "Pendiente")) + '</span>' + (ticket ? '<em>#TSK-' + escHtml(ticket) + '</em>' : "") + '</div><strong>' + escHtml(row.fecha_fin ? (toClose ? "Termin\u00f3: " : "Limite: ") + formatDateTime(row.fecha_fin) : formatDateTime(row.fecha_inicio)) + '</strong></div>' +
            '<h4>' + escHtml(row.titulo || "Evento") + '</h4>' +
            '<p><span class="material-symbols-outlined" aria-hidden="true">location_on</span>' + escHtml(calendarDetailValue(row, ["ubicacion", "lugar", "direccion"]) || categoryNameForRow(row)) + ' <i>&bull;</i> Funcionario: ' + escHtml(employeeNameForRow(row)) + '</p>' +
            '<div class="scm-calendar-pending-modern-actions">' +
            (id && toClose ? '<button type="button" class="scm-calendar-modern-btn scm-calendar-modern-btn--success" data-scm-calendar-complete-event data-event-id="' + escHtml(id) + '">Marcar realizado</button>' : "") +
            (id ? '<button type="button" class="scm-calendar-modern-btn scm-calendar-modern-btn--soft" data-scm-calendar-reschedule-event data-event-id="' + escHtml(id) + '">Reprogramar</button>' : "") +
            (id && window.SCMCommercialCalendarForm ? '<button type="button" class="scm-calendar-modern-btn scm-calendar-modern-btn--soft" data-scm-calendar-cancel-event data-event-id="' + escHtml(id) + '">Cancelar</button>' : "") +
            (id ? '<button type="button" class="scm-calendar-modern-btn scm-calendar-modern-btn--orange" data-scm-calendar-view-event data-event-id="' + escHtml(id) + '">Gestionar evento<span class="material-symbols-outlined" aria-hidden="true">chevron_right</span></button>' : "") +
            (ticket ? '<button type="button" class="scm-calendar-action-btn scm-calendar-action-btn--ghost" data-scm-calendar-view-ticket data-event-id="' + escHtml(id) + '" data-ticket-id="' + escHtml(ticket) + '">Ver tarea</button>' : "") +
            '</div>' +
            '</article>';
        }).join("") + '</div>';
      }

      function pendingEventsShellHtml(employeeName) {
        return '<div class="scm-calendar-pending-modern-shell">' +
          '<header class="scm-calendar-pending-modern-head"><div><span class="material-symbols-outlined" aria-hidden="true">warning</span><div><h3>Eventos pendientes <em data-calendar-pending-only style="display:none">Urgente</em></h3><p>Control de compromisos vencidos o pendientes de resoluci&oacute;n inmediata</p></div></div><button type="button" data-calendar-pending-close aria-label="Cerrar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></header>' +
          '<section class="scm-calendar-pending-modern-body">' +
          '<div class="scm-calendar-pending-modern-officer"><span>' + escHtml(calendarInitialsFromName(employeeName)) + '</span><div><small>Funcionario asignado</small><strong>' + escHtml(employeeName) + '</strong><em>Eventos vencidos sin realizar</em></div><b data-calendar-pending-count>Validando pendientes...</b></div>' +
          '<div class="scm-calendar-pending-modern-alert" data-calendar-pending-only style="display:none"><span class="material-symbols-outlined" aria-hidden="true">error</span><div><strong>Atenci&oacute;n requerida</strong><p>Se encontraron compromisos no concretados que superaron el plazo establecido de entrega o informe de firma.</p></div></div>' +
          '<div><h4 class="scm-calendar-pending-modern-title">Detalle de compromisos</h4><div data-calendar-pending-content><div class="scm-calendar-report-loading">Cargando pendientes...</div></div></div>' +
          '<div data-calendar-to-close style="display:none"><h4 class="scm-calendar-pending-modern-title">Por marcar realizado</h4><p class="scm-cal-hint">Ya pas&oacute; su hora y siguen en plazo. No cuentan como vencidos.</p><div data-calendar-to-close-list></div></div>' +
          '<p class="scm-calendar-pending-modern-note" data-calendar-pending-only style="display:none">Una vez gestionados los eventos vencidos, el sistema actualizar&aacute; autom&aacute;ticamente el balance general del funcionario en el informe diario.</p>' +
          '</section><footer class="scm-calendar-pending-modern-foot"><span><i class="material-symbols-outlined" aria-hidden="true">dashboard</i> SKC SuCasa Inmobiliaria &bull; Calendario operativo</span><button type="button" class="scm-calendar-modern-btn scm-calendar-modern-btn--orange" data-calendar-pending-close>Cerrar</button></footer>' +
          '</div>';
      }

      function openPendingEventsPopup() {
        if (!window.Swal || typeof window.Swal.fire !== "function") {
          showToast("error", "No esta disponible el popup de pendientes.");
          return;
        }
        var employeeId = selectedEmployeeFromFilter();
        if (!employeeId) {
          showToast("warning", "Selecciona un funcionario para ver sus eventos pendientes.");
          return;
        }
        var employeeName = employeeDisplayName(employeeId);
        var reopenPendingPopup = function () { openPendingEventsPopup(); };
        window.Swal.fire({
          title: "",
          html: pendingEventsShellHtml(employeeName),
          width: 920,
          customClass: { popup: "scm-calendar-swal-popup scm-calendar-pending-swal scm-calendar-pending-modern-swal" },
          showConfirmButton: false,
          showCancelButton: false,
          didOpen: function () {
            var popup = window.Swal.getPopup();
            var content = popup ? popup.querySelector("[data-calendar-pending-content]") : null;
            var countBadge = popup ? popup.querySelector("[data-calendar-pending-count]") : null;
            Promise.all([
              calendarApi("listar_pendientes_vencidos", { id_empleado: employeeId }),
              calendarApi("listar_por_cerrar", { id_empleado: employeeId }).catch(function () { return null; }),
            ])
              .then(function (results) {
                var json = results[0];
                if (!json || !json.success) throw new Error((json && json.message) || "No se pudieron cargar pendientes.");
                var rows = filterRowsByAllowedEmployees(extractRows(json.data || []));
                var toCloseRows = results[1] && results[1].success ? filterRowsByAllowedEmployees(extractRows(results[1].data || [])) : [];
                calendarPendingRows = rows.concat(toCloseRows);
                var toCloseWrap = popup ? popup.querySelector("[data-calendar-to-close]") : null;
                if (toCloseWrap && toCloseRows.length) {
                  toCloseWrap.querySelector("[data-calendar-to-close-list]").innerHTML = pendingEventRowsHtml(toCloseRows, true, true);
                  toCloseWrap.style.display = "";
                }
                if (countBadge) countBadge.textContent = rows.length ? rows.length + " evento" + (rows.length === 1 ? "" : "s") + " requieren gestion" : "Sin eventos vencidos";
                if (content) content.innerHTML = pendingEventRowsHtml(rows, true);
                if (popup) popup.querySelectorAll("[data-calendar-pending-only]").forEach(function (node) { node.style.display = rows.length ? "" : "none"; });
              })
              .catch(function (err) {
                if (content) content.innerHTML = '<div class="scm-calendar-report-empty">No se pudieron cargar los pendientes: ' + escHtml(err.message || "Error") + '</div>';
            });
            if (popup) {
              popup.addEventListener("click", function (event) {
                var closeBtn = event.target && event.target.closest ? event.target.closest("[data-calendar-pending-close]") : null;
                if (closeBtn) {
                  event.preventDefault();
                  window.Swal.close();
                  return;
                }
                var eventViewBtn = event.target && event.target.closest ? event.target.closest("[data-scm-calendar-view-event]") : null;
                if (eventViewBtn) {
                  event.preventDefault();
                  var viewId = eventViewBtn.getAttribute("data-event-id") || "";
                  window.Swal.close();
                  openCalendarEventDetailPopup(viewId, { returnTo: reopenPendingPopup });
                  return;
                }
                var ticketViewBtn = event.target && event.target.closest ? event.target.closest("[data-scm-calendar-view-ticket]") : null;
                if (ticketViewBtn) {
                  event.preventDefault();
                  openCalendarTicketDetailPopup(
                    ticketViewBtn.getAttribute("data-ticket-id") || "",
                    ticketViewBtn.getAttribute("data-event-id") || "",
                    { returnTo: reopenPendingPopup },
                  );
                  return;
                }
                var rescheduleBtn = event.target && event.target.closest ? event.target.closest("[data-scm-calendar-reschedule-event]") : null;
                if (rescheduleBtn) {
                  event.preventDefault();
                  var rescheduleId = rescheduleBtn.getAttribute("data-event-id") || "";
                  window.Swal.close();
                  openRescheduleEventPopup(rescheduleId, { returnTo: reopenPendingPopup });
                  return;
                }
                var cancelPendingBtn = event.target && event.target.closest ? event.target.closest("[data-scm-calendar-cancel-event]") : null;
                if (cancelPendingBtn) {
                  event.preventDefault();
                  var cancelPendingId = cancelPendingBtn.getAttribute("data-event-id") || "";
                  var cancelPendingRow = calendarPendingRows.find(function (item) { return String(item.id || item._ID || "") === cancelPendingId; }) || {};
                  window.Swal.close();
                  window.SCMCommercialCalendarForm.cancel({ eventId: cancelPendingId, title: cancelPendingRow.titulo || "", returnTo: reopenPendingPopup, onSaved: function () { loadEvents(); reopenPendingPopup(); } });
                  return;
                }
                var completeBtn = event.target && event.target.closest ? event.target.closest("[data-scm-calendar-complete-event]") : null;
                if (completeBtn) {
                  event.preventDefault();
                  var id = completeBtn.getAttribute("data-event-id") || "";
                  window.Swal.close();
                  openCompleteEventPopup(id, { returnTo: reopenPendingPopup });
                }
              });
            }
          },
        });
      }

      function renderPendingInline(rows) {
        rows = rows || [];
        calendarEvents = rows;
        renderKpis(calendarEvents);
        if (!pendingInlineWrap) return;
        pendingInlineWrap.innerHTML = pendingEventRowsHtml(rows);
      }

      function loadPendingInline() {
        if (spinner) spinner.classList.add("active");
        enforceLockedEmployeeFilter();
        var employeeId = selectedEmployeeFromFilter();
        if (!employeeId) {
          calendarEvents = [];
          renderKpis(calendarEvents);
          if (pendingInlineWrap) {
            pendingInlineWrap.innerHTML = '<div class="scm-calendar-loading">Selecciona un funcionario para ver vencimientos.</div>';
          }
          if (spinner) spinner.classList.remove("active");
          return Promise.resolve();
        }
        if (pendingInlineWrap) {
          pendingInlineWrap.innerHTML = '<div class="scm-calendar-loading">Cargando vencimientos...</div>';
        }
        return calendarApi("listar_pendientes_vencidos", { id_empleado: employeeId })
          .then(function (json) {
            if (!json || !json.success) throw new Error((json && json.message) || "No se pudieron cargar vencimientos.");
            renderPendingInline(filterRowsByAllowedEmployees(extractRows(json.data || [])));
          })
          .catch(function (err) {
            calendarEvents = [];
            renderKpis(calendarEvents);
            if (pendingInlineWrap) {
              pendingInlineWrap.innerHTML = '<div class="scm-calendar-report-empty">No se pudieron cargar los vencimientos: ' + escHtml(err.message || "Error") + '</div>';
            }
            showToast("error", err.message || "No se pudieron cargar vencimientos.");
          })
          .finally(function () {
            if (spinner) spinner.classList.remove("active");
          });
      }

      function openCreateEventPopup(mode, defaults) {
        mode = mode === "multiple" ? "multiple" : "single";
        defaults = defaults || {};
        // Comercial usa un solo formulario corto (commercial-calendar-form.js).
        if (window.SCMCommercialCalendarForm) {
          window.SCMCommercialCalendarForm.open({
            multiple: mode === "multiple",
            kind: defaults.kind === "reminder" ? "recordatorio" : (defaults.kind === "cita" ? "cita" : "evento"),
            date: String(defaults.date || selectedDay || toDateKey(new Date())).slice(0, 10),
            start: String(defaults.start || "").slice(0, 5),
            end: String(defaults.end || "").slice(0, 5),
            title: String(defaults.title || "").trim(),
            employeeId: selectedEmployeeFromFilter(),
            lockEmployee: lockCurrentEmployee && mode !== "multiple",
            onSaved: function () { loadEvents(); },
          });
          return;
        }
        var preselectedEmployee = selectedEmployeeFromFilter();
        var employeeOptions = allowedEmployees.map(function (row) { return employeeOptionHtml(row, preselectedEmployee); }).join("");
        var categoryOptions = calendarAdminCategories().map(function (row) {
          var id = String(row.id || row._ID || row.id_categoria || "").trim();
          var name = calendarCategoryLabel(row) || id;
          return id ? '<option value="' + escHtml(id) + '">' + escHtml(name) + "</option>" : "";
        }).join("");
        var employeesControl = mode === "multiple"
          ? employeeMultiPickerHtml(preselectedEmployee)
          : '<select class="select select-bordered select-sm scm-select" name="empleados" required><option value="">Selecciona funcionario</option>' + employeeOptions + "</select>";
        var ticketFieldsHtml = "";
        var defaultDateValue = String(defaults.date || selectedDay || toDateKey(new Date())).slice(0, 10);
        var defaultStartValue = String(defaults.start || "").slice(0, 5);
        var defaultEndValue = String(defaults.end || "").slice(0, 5);
        var defaultKind = String(defaults.kind || "event").trim();
        if (["event", "reminder"].indexOf(defaultKind) === -1) defaultKind = "event";
        var defaultTitleValue = String(defaults.title || "").trim();
        var defaultKindConfig = defaultKind === "reminder"
          ? {
            label: "Recordatorio",
            title: "Crear recordatorio",
            subtitle: "Avisos internos, seguimientos y alertas programadas",
            icon: "notifications_active",
            titleLabel: "Nombre del recordatorio",
            titlePlaceholder: "Ej: Recordar llamar al propietario",
            categoryLabel: "Tipo de recordatorio",
            descriptionLabel: "Detalle del recordatorio",
            descriptionPlaceholder: "Agrega el contexto que debe recordarse.",
            recurrenceLabel: "Recordatorio recurrente / m&uacute;ltiples fechas",
          }
          : (defaultKind === "task" ? {
            label: "Tarea",
            title: "Crear tarea",
            subtitle: "Pendientes operativos con responsable y fecha l&iacute;mite",
            icon: "task_alt",
            titleLabel: "Nombre de la tarea",
            titlePlaceholder: "Ej: Revisar documentos del caso",
            categoryLabel: "Tipo de tarea",
            descriptionLabel: "Notas de la tarea",
            descriptionPlaceholder: "Agrega instrucciones o contexto para completar la tarea.",
            recurrenceLabel: "Tarea recurrente / m&uacute;ltiples fechas",
          } : {
            label: "Operativo",
            title: mode === "multiple" ? "Crear evento m&uacute;ltiple" : "Crear evento en calendario",
            subtitle: "Programaci&oacute;n de visitas, captaciones, aval&uacute;os y reuniones comerciales",
            icon: "calendar_month",
            titleLabel: "T&iacute;tulo del evento",
            titlePlaceholder: "Ej: Visita apartamento en Manga",
            categoryLabel: "Categor&iacute;a",
            descriptionLabel: "Descripci&oacute;n del evento",
            descriptionPlaceholder: "Agrega notas visibles para el equipo.",
            recurrenceLabel: "Evento recurrente / m&uacute;ltiples fechas",
          });
        // Los textos de configuración traen entidades HTML; se decodifican porque luego pasan por escHtml.
        var entityDecoder = document.createElement("textarea");
        Object.keys(defaultKindConfig).forEach(function (key) {
          if (key === "recurrenceLabel" || typeof defaultKindConfig[key] !== "string") return;
          entityDecoder.innerHTML = defaultKindConfig[key];
          defaultKindConfig[key] = entityDecoder.value;
        });
        var defaultDate = escHtml(defaultDateValue);
        var defaultStart = escHtml(defaultStartValue);
        var defaultEnd = escHtml(defaultEndValue);
        var locationFieldsHtml = defaultKind === "event" ? '<section class="scm-calendar-location-section scm-calendar-field-full">' +
          '<div class="scm-calendar-section-heading"><span>Ubicaci&oacute;n del evento</span></div>' +
          '<div class="scm-calendar-location-fields">' +
          '<label class="scm-seg-field"><span>Ubicaci&oacute;n</span><select class="select select-bordered select-sm scm-select" name="ubicacion_tipo" data-calendar-location-type><option value="">Selecciona ubicaci&oacute;n</option><option value="oficina_corredor">Oficina Corredor</option><option value="oficina_manga">Oficina Manga</option><option value="otra">Otra direcci&oacute;n</option></select></label>' +
          '<label class="scm-seg-field scm-calendar-location-address"><span>Direcci&oacute;n de la visita</span><input class="input input-bordered input-sm scm-input" name="ubicacion" data-calendar-location-input placeholder="Selecciona una ubicaci&oacute;n para completar este campo"></label>' +
          "</div></section>" : "";
        var html = '<div class="scm-calendar-create-shell scm-calendar-create-shell--' + escHtml(defaultKind) + '">' +
          '<div class="scm-calendar-create-head">' +
          '<div class="scm-calendar-create-icon" aria-hidden="true"><span class="material-symbols-outlined">' + escHtml(defaultKindConfig.icon) + '</span></div>' +
          '<div class="scm-calendar-create-title"><strong>' + escHtml(defaultKindConfig.title) + '</strong><span>' + escHtml(defaultKindConfig.subtitle) + '</span></div>' +
          '<span class="scm-calendar-create-badge">' + escHtml(defaultKindConfig.label) + '</span>' +
          '</div>' +
          '<form class="scm-calendar-popup-form scm-calendar-create-form" autocomplete="off">' +
          '<div class="scm-calendar-create-main">' +
          '<div class="scm-calendar-create-row scm-calendar-create-row--top">' +
          '<label class="scm-seg-field"><span>' + escHtml(defaultKindConfig.titleLabel) + ' <b>*</b></span><input class="input input-bordered input-sm scm-input" name="titulo" required value="' + escHtml(defaultTitleValue) + '" placeholder="' + escHtml(defaultKindConfig.titlePlaceholder) + '"></label>' +
          '<label class="scm-seg-field"><span>' + escHtml(defaultKindConfig.categoryLabel) + ' <b>*</b></span><select class="select select-bordered select-sm scm-select" name="id_categoria" required><option value="">Selecciona categor&iacute;a</option>' + categoryOptions + '</select></label>' +
          '</div>' +
          locationFieldsHtml +
          '<label class="scm-seg-field scm-calendar-field-full"><span>Funcionario responsable <b>*</b></span>' + employeesControl + '</label>' +
          '<div class="scm-calendar-create-row scm-calendar-date-row">' +
          '<label class="scm-seg-field"><span>Fecha</span><input class="input input-bordered input-sm scm-input" type="date" name="fecha" required value="' + defaultDate + '"></label>' +
          '<label class="scm-seg-field"><span>Hora inicio</span><input class="input input-bordered input-sm scm-input" type="time" name="hora_inicio" required value="' + defaultStart + '"></label>' +
          '<label class="scm-seg-field"><span>Hora fin</span><input class="input input-bordered input-sm scm-input" type="time" name="hora_fin" required value="' + defaultEnd + '"></label>' +
          '</div>' +
          (defaultKind === "reminder" ? '<label class="scm-seg-field scm-calendar-field-full"><span>Aviso por WhatsApp</span><select class="select select-bordered select-sm scm-select" name="aviso_minutos_antes"><option value="0">A la hora del recordatorio</option><option value="5">5 minutos antes</option><option value="15">15 minutos antes</option><option value="30" selected>30 minutos antes</option><option value="60">1 hora antes</option></select></label>' : "") +
          '<label class="scm-seg-field scm-calendar-field-full"><span>' + escHtml(defaultKindConfig.descriptionLabel) + '</span><textarea class="textarea textarea-bordered textarea-sm scm-textarea" name="descripcion" rows="3" placeholder="' + escHtml(defaultKindConfig.descriptionPlaceholder) + '"></textarea></label>' +
          '<div class="scm-calendar-recurrence scm-calendar-field-full" data-calendar-recurrence>' +
          '<label class="scm-calendar-recurrence-toggle"><input type="checkbox" name="es_recurrente" value="1" data-calendar-recurrence-toggle><span>' + defaultKindConfig.recurrenceLabel + '</span><em data-calendar-recurrence-badge>Inactivo</em></label>' +
          '<div class="scm-calendar-recurrence-body" data-calendar-recurrence-body hidden>' +
          '<label class="scm-seg-field"><span>Frecuencia</span><select class="select select-bordered select-sm scm-select" name="tipo_recurrencia" data-calendar-recurrence-type><option value="diario">Diario</option><option value="semanal">Semanal</option><option value="personalizado">Personalizado</option></select></label>' +
          '<label class="scm-seg-field" data-calendar-recurrence-end><span>Fecha l&iacute;mite de recurrencia</span><input class="input input-bordered input-sm scm-input" type="date" name="fecha_fin_recurrencia"></label>' +
          '<div class="scm-calendar-week-picker" data-calendar-week-picker hidden><span>D&iacute;as de la semana</span><label><input type="checkbox" value="1" name="dias_semana"> Lun</label><label><input type="checkbox" value="2" name="dias_semana"> Mar</label><label><input type="checkbox" value="3" name="dias_semana"> Mi&eacute;</label><label><input type="checkbox" value="4" name="dias_semana"> Jue</label><label><input type="checkbox" value="5" name="dias_semana"> Vie</label><label><input type="checkbox" value="6" name="dias_semana"> S&aacute;b</label><label><input type="checkbox" value="0" name="dias_semana"> Dom</label></div>' +
          '<div class="scm-calendar-custom-dates" data-calendar-custom-dates hidden><div data-calendar-custom-rows></div><button type="button" class="scm-case-work-btn" data-calendar-add-custom-date>Agregar fecha personalizada</button></div>' +
          '<small>Se programar&aacute;n las fechas generadas respetando la configuraci&oacute;n del rango.</small>' +
          '</div></div>' +
          ticketFieldsHtml +
          '</div>' +
          '<aside class="scm-calendar-availability-panel">' +
          '<div class="scm-calendar-availability-head"><div><span>Disponibilidad en vivo</span><strong data-calendar-availability-name>' + escHtml(preselectedEmployee ? employeeDisplayName(preselectedEmployee) : "Selecciona funcionario") + '</strong></div><em data-calendar-availability-count>0 asignados</em></div>' +
          '<div class="scm-calendar-availability-date">Agenda programada para el <strong data-calendar-availability-date>' + escHtml(popupDateLabel(defaultDate)) + '</strong></div>' +
          '<div class="scm-calendar-popup-agenda"><div data-scm-calendar-popup-agenda>' + popupEmployeeAgendaHtml(preselectedEmployee) + '</div></div>' +
          '<div class="scm-calendar-availability-status is-free" data-calendar-availability-status><strong>Franja horaria disponible</strong><span>Selecciona funcionario, fecha y hora para validar cruces.</span></div>' +
          '<button type="button" class="scm-calendar-full-agenda-btn" data-calendar-open-full-agenda><span class="material-symbols-outlined">calendar_month</span> Ver calendario completo del funcionario</button>' +
          '</aside></form></div>';
        if (!window.Swal || typeof window.Swal.fire !== "function") {
          showToast("error", "No esta disponible el popup para crear eventos.");
          return;
        }
        window.Swal.fire({
          title: "",
          html: html,
          width: 1120,
          customClass: {
            popup: "scm-calendar-swal-popup scm-calendar-create-swal",
          },
          showCloseButton: true,
          showCancelButton: true,
          confirmButtonText: "+ Crear " + (defaultKind === "task" ? "tarea" : (defaultKind === "reminder" ? "recordatorio" : "evento")),
          cancelButtonText: "Cancelar",
          focusConfirm: false,
          didOpen: function () {
            var popup = window.Swal.getPopup();
            if (!popup) return;
            var employeesSelect = popup.querySelector('[name="empleados"]');
            var employeePicker = popup.querySelector("[data-calendar-employee-picker]");
            var employeeAddSelect = popup.querySelector("[data-calendar-employee-add-select]");
            var selectedEmployeesWrap = popup.querySelector("[data-calendar-selected-employees]");
            var agenda = popup.querySelector("[data-scm-calendar-popup-agenda]");
            var categorySelect = popup.querySelector('[name="id_categoria"]');
            var dateInput = popup.querySelector('[name="fecha"]');
            var startInput = popup.querySelector('[name="hora_inicio"]');
            var endInput = popup.querySelector('[name="hora_fin"]');
            var locationTypeSelect = popup.querySelector("[data-calendar-location-type]");
            var contractSelect = popup.querySelector("[data-calendar-contract-select]");
            var contractStatus = popup.querySelector("[data-calendar-contract-status]");
            var recurrenceToggle = popup.querySelector("[data-calendar-recurrence-toggle]");
            var recurrenceBody = popup.querySelector("[data-calendar-recurrence-body]");
            var recurrenceType = popup.querySelector("[data-calendar-recurrence-type]");
            var recurrenceBadge = popup.querySelector("[data-calendar-recurrence-badge]");
            var recurrenceEndWrap = popup.querySelector("[data-calendar-recurrence-end]");
            var weekPicker = popup.querySelector("[data-calendar-week-picker]");
            var customDatesWrap = popup.querySelector("[data-calendar-custom-dates]");
            var customRows = popup.querySelector("[data-calendar-custom-rows]");
            var addCustomDateBtn = popup.querySelector("[data-calendar-add-custom-date]");
            var availabilityName = popup.querySelector("[data-calendar-availability-name]");
            var availabilityCount = popup.querySelector("[data-calendar-availability-count]");
            var availabilityDate = popup.querySelector("[data-calendar-availability-date]");
            var availabilityStatus = popup.querySelector("[data-calendar-availability-status]");
            var openFullAgendaBtn = popup.querySelector("[data-calendar-open-full-agenda]");
            var locationInput = popup.querySelector('[name="ubicacion"]');
            var descriptionInput = popup.querySelector('[name="descripcion"]');
            var relatedTicketSelect = popup.querySelector("[data-calendar-related-ticket]");
            var ticketFieldWrap = popup.querySelector("[data-calendar-ticket-field]");
            var citaFieldWrap = popup.querySelector("[data-calendar-cita-field]");
            var citaSelect = popup.querySelector('[name="es_cita"]');
            var ticketSelect = popup.querySelector("[data-calendar-ticket-select]");
            var adminStateWrap = popup.querySelector("[data-calendar-admin-state]");
            var adminStateSelect = popup.querySelector('[name="estado_administrativo"]');
            var currentTicketRows = [];
            var currentContractRows = [];
            function canUseSelect2() {
              return !!(window.jQuery && window.jQuery.fn && window.jQuery.fn.select2);
            }
            function destroyTicketSelect2() {
              if (!ticketSelect || !canUseSelect2()) return;
              var $ticket = window.jQuery(ticketSelect);
              if ($ticket.data("select2")) {
                $ticket.select2("destroy");
              }
            }
            function initTicketSelect2() {
              if (!ticketSelect || !canUseSelect2() || !isTicketRelated()) return;
              var $ticket = window.jQuery(ticketSelect);
              if ($ticket.data("select2")) return;
              $ticket.select2({
                width: "100%",
                dropdownParent: window.jQuery(popup),
                placeholder: "Buscar tarea por número, inmueble o solicitante",
                allowClear: true,
              });
            }
            function selectedEmployees() {
              return selectedEmployeesFromPopup(popup.querySelector(".scm-calendar-popup-form"));
            }
            function updateSelectedEmployeeChips() {
              if (!employeePicker || !selectedEmployeesWrap) return;
              var selected = selectedEmployees();
              if (!selected.length) {
                selectedEmployeesWrap.innerHTML = '<span class="scm-calendar-selected-empty">Sin funcionarios seleccionados</span>';
                return;
              }
              selectedEmployeesWrap.innerHTML = selected.map(function (employeeId) {
                return '<button type="button" class="scm-calendar-selected-chip" data-calendar-remove-employee="' + escHtml(employeeId) + '">' +
                  '<span>' + escHtml(employeeDisplayName(employeeId)) + '</span><b aria-hidden="true">&times;</b>' +
                  '</button>';
              }).join("");
            }
            function selectedTicket() {
              var value = ticketSelect ? String(ticketSelect.value || "").trim() : "";
              if (!value) return null;
              return currentTicketRows.find(function (ticket) {
                return String(ticket._ID || ticket.id_ticket || ticket.id || "").trim() === value;
              }) || null;
            }
            function selectedContract() {
              var value = contractSelect ? String(contractSelect.value || "").trim() : "";
              if (!value) return null;
              return currentContractRows.find(function (row) {
                return calendarContractValue(row, ["id", "_ID", "contrato"]) === value;
              }) || null;
            }
            function setContractStatus(message, isError) {
              if (!contractStatus) return;
              contractStatus.textContent = message || "";
              contractStatus.classList.toggle("is-error", !!isError);
            }
            function destroyContractSelect2() {
              if (!contractSelect || !canUseSelect2()) return;
              var $contract = window.jQuery(contractSelect);
              if ($contract.data("select2")) {
                $contract.select2("destroy");
              }
            }
            function initContractSelect2() {
              if (!contractSelect || !canUseSelect2()) return;
              var $contract = window.jQuery(contractSelect);
              if ($contract.data("select2")) return;
              $contract.select2({
                width: "100%",
                dropdownParent: window.jQuery(popup),
                placeholder: "Seleccionar contrato",
                allowClear: true,
                ajax: {
                  delay: 250,
                  transport: function (params, success, failure) {
                    loadCalendarContracts(params && params.data ? params.data.term : "").then(function (rows) {
                      currentContractRows = rows || [];
                      success({
                        results: currentContractRows.map(function (row) {
                          return {
                            id: calendarContractValue(row, ["id", "_ID", "contrato"]),
                            text: calendarContractLabel(row),
                          };
                        }).filter(function (row) { return row.id; }),
                      });
                    }).catch(failure);
                    return { abort: function () {} };
                  },
                  processResults: function (data) {
                    return data || { results: [] };
                  },
                },
              });
            }
            function applySelectedContract(force) {
              var row = selectedContract();
              if (!row) {
                if (locationInput && force) {
                  locationInput.value = "";
                  locationInput.setAttribute("data-auto-calendar-location", "1");
                }
                setContractStatus("Selecciona un inmueble para cargar la ubicación.", false);
                return;
              }
              var location = calendarContractLocation(row);
              if (locationInput && (force || !locationInput.value || locationInput.getAttribute("data-auto-calendar-location") === "1")) {
                locationInput.value = location;
                locationInput.setAttribute("data-auto-calendar-location", "1");
              }
              setContractStatus(calendarContractLabel(row), false);
            }
            function refreshContractOptions(query, selectedValue) {
              if (!contractSelect) return Promise.resolve();
              destroyContractSelect2();
              contractSelect.disabled = true;
              renderCalendarContractSelector(contractSelect, [], selectedValue);
              setContractStatus("Cargando contratos...", false);
              return loadCalendarContracts(query).then(function (rows) {
                currentContractRows = rows || [];
                renderCalendarContractSelector(contractSelect, currentContractRows, selectedValue);
                contractSelect.disabled = false;
                initContractSelect2();
                if (!currentContractRows.length) {
                  setContractStatus("No se encontraron contratos con ese filtro.", true);
                } else {
                  setContractStatus("Busca y selecciona el inmueble dentro del listado.", false);
                }
                applySelectedContract(false);
              }).catch(function (err) {
                currentContractRows = [];
                renderCalendarContractSelector(contractSelect, [], "");
                contractSelect.disabled = false;
                initContractSelect2();
                setContractStatus((err && err.message) || "No se pudieron cargar los contratos.", true);
              });
            }
            function isTicketRelated() {
              return relatedTicketSelect && relatedTicketSelect.value === "si";
            }
            function applyLocationType(force) {
              if (!locationInput) return;
              var type = locationTypeSelect ? String(locationTypeSelect.value || "") : "";
              var quickLocations = {
                oficina_corredor: "Oficina Corredor",
                oficina_manga: "Oficina Manga"
              };
              if (!type) {
                locationInput.readOnly = true;
                locationInput.placeholder = "Selecciona una ubicación para completar este campo";
                if (force || locationInput.getAttribute("data-auto-calendar-location") === "1") {
                  locationInput.value = "";
                }
                locationInput.setAttribute("data-auto-calendar-location", "1");
                return;
              }
              if (quickLocations[type]) {
                locationInput.readOnly = true;
                locationInput.placeholder = "";
                locationInput.value = quickLocations[type];
                locationInput.setAttribute("data-auto-calendar-location", "1");
                return;
              }
              locationInput.readOnly = false;
              locationInput.placeholder = "Escribe la dirección o punto de encuentro";
              if (force || locationInput.getAttribute("data-auto-calendar-location") === "1") {
                locationInput.value = "";
              }
              locationInput.setAttribute("data-auto-calendar-location", "0");
            }
            function maybeAutofillTitleAndLocation(force) {
              var ticket = isTicketRelated() ? selectedTicket() : null;
              if (locationInput && ticket && ticket.direccion && (force || !locationInput.value || locationInput.getAttribute("data-auto-calendar-location") === "1")) {
                locationInput.value = ticket.direccion;
                locationInput.setAttribute("data-auto-calendar-location", "1");
              }
            }
            function applyRelatedTicketVisibility() {
              var related = isTicketRelated();
              if (ticketFieldWrap) ticketFieldWrap.hidden = !related;
              if (citaFieldWrap) citaFieldWrap.hidden = !related;
              if (!related) {
                if (ticketSelect) ticketSelect.value = "";
                destroyTicketSelect2();
                if (citaSelect) citaSelect.value = "";
              } else if (citaSelect && !citaSelect.value) {
                citaSelect.value = "si";
              }
              if (related) initTicketSelect2();
              applyTicketStateVisibility();
            }
            function applyTicketStateVisibility() {
              var ticket = isTicketRelated() ? selectedTicket() : null;
              var showAdmin = !!ticket;
              if (adminStateWrap) adminStateWrap.hidden = !showAdmin;
              if (!showAdmin && adminStateSelect) adminStateSelect.value = "";
              applyCitaAdminState();
            }
            function isAutoCalendarDescription() {
              if (!descriptionInput) return false;
              var value = String(descriptionInput.value || "").trim();
              return descriptionInput.getAttribute("data-auto-calendar-text") === "1" ||
                value.indexOf("Por medio de la presente") === 0 ||
                value.indexOf("En cumplimiento de") !== -1;
            }
            function clearAutoCalendarDescription() {
              if (!descriptionInput) return;
              if (!descriptionInput.value || isAutoCalendarDescription()) {
                descriptionInput.value = "";
              }
              descriptionInput.setAttribute("data-auto-calendar-text", "0");
            }
            function applyCitaAdminState() {
              if (!adminStateSelect) return;
              if (isTicketRelated() && citaSelect && citaSelect.value === "si") {
                adminStateSelect.value = "Por inspeccionar";
                adminStateSelect.setAttribute("data-forced-cita", "1");
                adminStateSelect.classList.add("is-forced-cita");
                adminStateSelect.title = "Cuando es cita, el estado administrativo queda Por inspeccionar.";
                return;
              }
              adminStateSelect.removeAttribute("data-forced-cita");
              adminStateSelect.classList.remove("is-forced-cita");
              adminStateSelect.removeAttribute("title");
            }
            function refreshTickets() {
              if (mode !== "single") return;
              var selected = selectedEmployees();
              destroyTicketSelect2();
              if (ticketSelect) ticketSelect.innerHTML = '<option value="">Cargando tareas...</option>';
              loadTicketsForEmployees(selected).then(function (rows) {
                currentTicketRows = rows || [];
                renderTicketSelector(ticketSelect, currentTicketRows, "");
                initTicketSelect2();
                maybeAutofillTitleAndLocation(false);
              });
            }
            function refreshAgenda() {
              if (!agenda) return;
              var selected = selectedEmployees();
              var dateValue = dateInput ? String(dateInput.value || "") : "";
              var startValue = startInput ? String(startInput.value || "") : "";
              var endValue = endInput ? String(endInput.value || "") : "";
              if (availabilityDate) availabilityDate.textContent = popupDateLabel(dateValue);
              if (availabilityName) {
                availabilityName.textContent = selected.length === 1
                  ? employeeDisplayName(selected[0])
                  : (selected.length ? selected.length + " funcionarios seleccionados" : "Selecciona funcionario");
              }
              if (!selected.length) {
                if (availabilityCount) availabilityCount.textContent = "0 asignados";
                agenda.innerHTML = '<div class="scm-calendar-popup-agenda-empty">Selecciona funcionario para ver su agenda del d&iacute;a.</div>';
                if (availabilityStatus) {
                  availabilityStatus.className = "scm-calendar-availability-status is-free";
                  availabilityStatus.innerHTML = '<strong>Franja horaria disponible</strong><span>Selecciona funcionario, fecha y hora para validar cruces.</span>';
                }
                return;
              }
              var requestId = ++popupAgendaRequestId;
              agenda.innerHTML = '<div class="scm-calendar-popup-agenda-empty">Cargando disponibilidad...</div>';
              Promise.all(selected.map(fetchEmployeeMonthEvents)).then(function (allRows) {
                if (requestId !== popupAgendaRequestId) return;
                var totalDayRows = 0;
                var hasOverlap = false;
                var htmlRows = "";
                selected.forEach(function (employeeId, index) {
                  var dayRows = popupRowsForDate(allRows[index] || [], dateValue);
                  totalDayRows += dayRows.length;
                  hasOverlap = hasOverlap || dayRows.some(function (row) { return popupRowOverlaps(row, startValue, endValue); });
                  if (mode === "multiple") {
                    htmlRows += '<details class="scm-calendar-agenda-accordion"' + (index === 0 ? " open" : "") + '><summary>' + escHtml(employeeDisplayName(employeeId)) + '<span>' + dayRows.length + ' evento(s)</span></summary><div>' + agendaRowsHtml(dayRows, "Sin eventos visibles para esta fecha.") + '</div></details>';
                  } else {
                    htmlRows += agendaRowsHtml(dayRows, "Sin eventos visibles para esta fecha.");
                  }
                });
                if (availabilityCount) availabilityCount.textContent = totalDayRows + " asignado" + (totalDayRows === 1 ? "" : "s");
                agenda.innerHTML = htmlRows || '<div class="scm-calendar-popup-agenda-empty">Sin eventos visibles para esta fecha.</div>';
                if (availabilityStatus) {
                  if (hasOverlap) {
                    availabilityStatus.className = "scm-calendar-availability-status is-busy";
                    availabilityStatus.innerHTML = '<strong>Cruce de horario detectado</strong><span>Revisa la agenda antes de crear el evento.</span>';
                  } else if (startValue && endValue && dateValue) {
                    availabilityStatus.className = "scm-calendar-availability-status is-free";
                    availabilityStatus.innerHTML = '<strong>Franja horaria disponible</strong><span>No existen cruces de horario para el bloque de ' + escHtml(startValue) + ' a ' + escHtml(endValue) + '.</span>';
                  } else {
                    availabilityStatus.className = "scm-calendar-availability-status is-free";
                    availabilityStatus.innerHTML = '<strong>Franja horaria disponible</strong><span>Completa fecha y hora para validar la franja.</span>';
                  }
                }
              });
            }
            function maybeAutofillPreventiveDescription() {
              if (!categorySelect || !dateInput || !startInput || !endInput || !descriptionInput) return;
              var selectedOption = categorySelect.options[categorySelect.selectedIndex];
              var categoryName = selectedOption ? selectedOption.textContent : "";
              if (!isCalendarAppointmentCategoryName(categoryName)) return;
              if (relatedTicketSelect && relatedTicketSelect.value !== "si") {
                relatedTicketSelect.value = "si";
                applyRelatedTicketVisibility();
              }
              if (citaSelect && !citaSelect.value) {
                citaSelect.value = "si";
              }
              applyCitaAdminState();
              if (isTicketRelated() && citaSelect && citaSelect.value === "no") {
                clearAutoCalendarDescription();
                return;
              }
              maybeAutofillTitleAndLocation(false);
              if (!dateInput.value || !startInput.value || !endInput.value) return;
              if (descriptionInput.value && descriptionInput.getAttribute("data-auto-calendar-text") !== "1") return;
              descriptionInput.value = buildPreventiveDescription(categoryName, dateInput.value, startInput.value, endInput.value);
              descriptionInput.setAttribute("data-auto-calendar-text", "1");
            }
            function customDateRowHtml() {
              var defaultDate = dateInput ? dateInput.value : "";
              var defaultStart = startInput ? startInput.value : "";
              var defaultEnd = endInput ? endInput.value : "";
              return '<div class="scm-calendar-custom-date-row">' +
                '<input class="input input-bordered input-sm scm-input" type="date" name="custom_fecha" value="' + escHtml(defaultDate) + '">' +
                '<input class="input input-bordered input-sm scm-input" type="time" name="custom_hora_inicio" value="' + escHtml(defaultStart) + '">' +
                '<input class="input input-bordered input-sm scm-input" type="time" name="custom_hora_fin" value="' + escHtml(defaultEnd) + '">' +
                '<button type="button" class="scm-case-work-btn" data-calendar-remove-custom-date>Quitar</button>' +
                '</div>';
            }
            function refreshRecurrenceUi() {
              var active = !!(recurrenceToggle && recurrenceToggle.checked);
              if (recurrenceBody) recurrenceBody.hidden = !active;
              if (recurrenceBadge) recurrenceBadge.textContent = active ? "Activo" : "Inactivo";
              var type = recurrenceType ? recurrenceType.value : "diario";
              if (recurrenceEndWrap) recurrenceEndWrap.hidden = !active || type === "personalizado";
              if (weekPicker) weekPicker.hidden = !active || type !== "semanal";
              if (customDatesWrap) customDatesWrap.hidden = !active || type !== "personalizado";
              if (active && type === "personalizado" && customRows && !customRows.children.length) {
                customRows.insertAdjacentHTML("beforeend", customDateRowHtml());
              }
            }
            function employeeMonthRows(employeeId, monthDate) {
              var range = monthRange(monthDate);
              return calendarApi("filtrar_eventos_admin", {
                pagina: 1,
                limite: 180,
                fecha_inicio: range.from,
                fecha_fin: range.to,
                id_empleado: employeeId,
              }).then(function (json) {
                if (!json || !json.success) return [];
                return filterRowsByAllowedEmployees(extractRows(json.data || [])).filter(function (row) {
                  return getEventEmployeeId(row) === String(employeeId);
                }).sort(function (a, b) {
                  return String(a.fecha_inicio || "").localeCompare(String(b.fecha_inicio || ""));
                });
              }).catch(function () {
                return [];
              });
            }
            function renderEmployeeMonthOverlay(shell, employeeId, employeeName, monthDate) {
              if (!shell) return;
              var titleNode = shell.querySelector("[data-calendar-employee-month-title]");
              var grid = shell.querySelector("[data-calendar-employee-month-grid]");
              var doneCount = shell.querySelector("[data-calendar-employee-month-done]");
              var pendingCount = shell.querySelector("[data-calendar-employee-month-pending]");
              if (titleNode) titleNode.textContent = capitalizeFirst(monthLabel(monthDate));
              if (grid) grid.innerHTML = '<div class="scm-case-calendar-empty">Cargando calendario...</div>';
              employeeMonthRows(employeeId, monthDate).then(function (rows) {
                var done = rows.filter(function (row) { return String(row.estado || "").toLowerCase() === "si"; }).length;
                var pending = rows.length - done;
                if (doneCount) doneCount.textContent = String(done);
                if (pendingCount) pendingCount.textContent = String(pending);
                if (!grid) return;
                var first = startOfMonth(monthDate);
                var start = new Date(first);
                var weekday = first.getDay();
                start.setDate(first.getDate() + (weekday === 0 ? -6 : 1 - weekday));
                var todayKey = toDateKey(new Date());
                var htmlRows = "";
                for (var i = 0; i < 42; i += 1) {
                  var cellDate = new Date(start);
                  cellDate.setDate(start.getDate() + i);
                  var key = toDateKey(cellDate);
                  var holiday = holidayForDateKey(key);
                  var dayRows = rows.filter(function (row) { return eventDateKey(row) === key; });
                  var classes = "scm-case-calendar-day" + (cellDate.getMonth() !== monthDate.getMonth() ? " is-muted" : "") + (key === todayKey ? " is-today" : "") + (holiday ? " is-holiday" : "");
                  htmlRows += '<div class="' + classes + '">' +
                    '<div class="scm-case-calendar-day-head"><span class="scm-case-calendar-day-number">' + String(cellDate.getDate()) + '</span>' +
                    (dayRows.length ? '<span class="scm-case-calendar-day-events-count">' + dayRows.length + ' evento(s)</span>' : "") + '</div>' +
                    (holiday ? '<span class="scm-case-calendar-day-holiday">' + escHtml(holiday) + '</span>' : "");
                  if (dayRows.length) {
                    dayRows.slice(0, 2).forEach(function (row) {
                      var isDone = String(row.estado || "").toLowerCase() === "si";
                      htmlRows += '<div class="scm-case-calendar-day-pill' + (isDone ? " is-done" : "") + '"><strong>' + escHtml(timePartFromDateTime(row.fecha_inicio) || "--:--") + '</strong><span>' + escHtml(row.titulo || "Evento") + '</span></div>';
                    });
                    if (dayRows.length > 2) htmlRows += '<span class="scm-case-calendar-day-more">+' + (dayRows.length - 2) + ' m&aacute;s</span>';
                  } else {
                    htmlRows += '<span class="scm-case-calendar-day-free">Disponible</span>';
                  }
                  htmlRows += "</div>";
                }
                grid.innerHTML = htmlRows;
              });
            }
            function openEmployeeMonthOverlay() {
              var selected = selectedEmployees();
              if (!selected.length) {
                showToast("warning", "Selecciona un funcionario para ver su calendario.");
                return;
              }
              var employeeId = selected[0];
              var employeeName = employeeDisplayName(employeeId);
              var selectedDateValue = dateInput && dateInput.value ? dateInput.value : toDateKey(new Date());
              var parts = selectedDateValue.split("-");
              var overlayMonth = parts.length === 3 ? new Date(Number(parts[0]), Number(parts[1]) - 1, 1) : new Date(new Date().getFullYear(), new Date().getMonth(), 1);
              var existing = popup.querySelector("[data-calendar-employee-month-overlay]");
              if (existing) existing.remove();
              var overlay = document.createElement("div");
              overlay.className = "scm-calendar-employee-month-overlay";
              overlay.setAttribute("data-calendar-employee-month-overlay", "1");
              overlay.innerHTML = '<div class="scm-calendar-employee-month-backdrop" data-calendar-employee-month-close></div>' +
                '<div class="scm-calendar-employee-month-modal">' +
                '<button type="button" class="scm-case-calendar-event-mini-close" data-calendar-employee-month-close aria-label="Cerrar calendario">&times;</button>' +
                '<div class="scm-case-calendar-month-shell" data-calendar-employee-month-shell>' +
                '<div class="scm-case-calendar-modal-head"><span class="scm-case-calendar-modal-icon" aria-hidden="true"></span><div><h3>Calendario del funcionario</h3><p>Funcionario asignado: <strong>' + escHtml(employeeName) + '</strong></p></div><span class="scm-case-calendar-modal-badge">Vista Operativa Mensual</span></div>' +
                '<div class="scm-case-calendar-toolbar"><button type="button" class="scm-case-calendar-nav" data-calendar-employee-month-prev aria-label="Mes anterior">&lsaquo;</button><div class="scm-case-calendar-heading"><span>' + escHtml(employeeName) + '</span><strong data-calendar-employee-month-title>' + escHtml(capitalizeFirst(monthLabel(overlayMonth))) + '</strong><small>Eventos y festivos de Colombia</small></div><button type="button" class="scm-case-calendar-nav" data-calendar-employee-month-next aria-label="Mes siguiente">&rsaquo;</button><div class="scm-case-calendar-top-actions"><span class="scm-case-calendar-stat is-done"><b data-calendar-employee-month-done>0</b> Realizados</span><span class="scm-case-calendar-stat is-pending"><b data-calendar-employee-month-pending>0</b> Pendientes</span></div></div>' +
                '<div class="scm-case-calendar-weekdays"><span>Lu</span><span>Ma</span><span>Mi</span><span>Ju</span><span>Vi</span><span>Sa</span><span>Do</span></div>' +
                '<div class="scm-case-calendar-grid" data-calendar-employee-month-grid><div class="scm-case-calendar-empty">Cargando calendario...</div></div>' +
                '<div class="scm-case-calendar-foot"><span>Revisi&oacute;n preventiva: 45 min por visita</span></div>' +
                '</div></div>';
              popup.appendChild(overlay);
              var shell = overlay.querySelector("[data-calendar-employee-month-shell]");
              renderEmployeeMonthOverlay(shell, employeeId, employeeName, overlayMonth);
              overlay.addEventListener("click", function (event) {
                if (event.target && event.target.closest("[data-calendar-employee-month-close]")) {
                  event.preventDefault();
                  overlay.remove();
                }
              });
              var prev = overlay.querySelector("[data-calendar-employee-month-prev]");
              var next = overlay.querySelector("[data-calendar-employee-month-next]");
              if (prev) prev.addEventListener("click", function () {
                overlayMonth = new Date(overlayMonth.getFullYear(), overlayMonth.getMonth() - 1, 1);
                renderEmployeeMonthOverlay(shell, employeeId, employeeName, overlayMonth);
              });
              if (next) next.addEventListener("click", function () {
                overlayMonth = new Date(overlayMonth.getFullYear(), overlayMonth.getMonth() + 1, 1);
                renderEmployeeMonthOverlay(shell, employeeId, employeeName, overlayMonth);
              });
            }
            if (employeesSelect) {
              employeesSelect.addEventListener("change", function () {
                refreshAgenda();
                refreshTickets();
              });
            }
            if (employeePicker) {
              employeePicker.querySelectorAll("[data-calendar-employee-check]").forEach(function (input) {
                input.addEventListener("change", updateSelectedEmployeeChips);
              });
              if (employeeAddSelect) {
                if (canUseSelect2()) {
                  window.jQuery(employeeAddSelect).select2({
                    width: "100%",
                    dropdownParent: window.jQuery(popup),
                    placeholder: "Buscar funcionario...",
                    allowClear: true,
                  });
                }
                employeeAddSelect.addEventListener("change", function () {
                  var id = String(employeeAddSelect.value || "");
                  if (!id) return;
                  var input = Array.prototype.slice.call(employeePicker.querySelectorAll("[data-calendar-employee-check]")).find(function (candidate) {
                    return String(candidate.value || "") === id;
                  });
                  if (input) input.checked = true;
                  employeeAddSelect.value = "";
                  if (canUseSelect2()) window.jQuery(employeeAddSelect).val("").trigger("change.select2");
                  updateSelectedEmployeeChips();
                  refreshAgenda();
                  refreshTickets();
                });
              }
              if (selectedEmployeesWrap) {
                selectedEmployeesWrap.addEventListener("click", function (event) {
                  var btn = event.target && event.target.closest ? event.target.closest("[data-calendar-remove-employee]") : null;
                  if (!btn) return;
                  event.preventDefault();
                  var id = String(btn.getAttribute("data-calendar-remove-employee") || "");
                  var input = Array.prototype.slice.call(employeePicker.querySelectorAll("[data-calendar-employee-check]")).find(function (candidate) {
                    return String(candidate.value || "") === id;
                  });
                  if (input) {
                    input.checked = false;
                    updateSelectedEmployeeChips();
                    refreshAgenda();
                    refreshTickets();
                  }
                });
              }
            }
            if (ticketSelect) {
              ticketSelect.addEventListener("change", function () {
                maybeAutofillTitleAndLocation(true);
                applyTicketStateVisibility();
                maybeAutofillPreventiveDescription();
              });
            }
            if (relatedTicketSelect) {
              relatedTicketSelect.addEventListener("change", function () {
                applyRelatedTicketVisibility();
                maybeAutofillTitleAndLocation(true);
                maybeAutofillPreventiveDescription();
              });
            }
            if (citaSelect) {
              citaSelect.addEventListener("change", function () {
                if (citaSelect.value === "no") {
                  clearAutoCalendarDescription();
                }
                applyCitaAdminState();
                maybeAutofillPreventiveDescription();
              });
            }
            if (adminStateSelect) {
              adminStateSelect.addEventListener("change", applyCitaAdminState);
            }
            if (locationInput) {
              locationInput.addEventListener("input", function () {
                locationInput.setAttribute("data-auto-calendar-location", "0");
              });
            }
            if (locationTypeSelect) {
              locationTypeSelect.addEventListener("change", function () {
                applyLocationType(true);
              });
            }
            if (contractSelect) {
              contractSelect.addEventListener("change", function () {
                applySelectedContract(true);
              });
              if (canUseSelect2()) {
                window.jQuery(contractSelect).on("select2:select", function () {
                  applySelectedContract(true);
                }).on("select2:clear", function () {
                  applySelectedContract(true);
                });
              }
            }
            [categorySelect, dateInput, startInput, endInput].forEach(function (field) {
              if (field) field.addEventListener("change", function () {
                maybeAutofillTitleAndLocation(false);
                maybeAutofillPreventiveDescription();
                refreshAgenda();
              });
            });
            if (openFullAgendaBtn) {
              openFullAgendaBtn.addEventListener("click", function () {
                openEmployeeMonthOverlay();
              });
            }
            if (recurrenceToggle) recurrenceToggle.addEventListener("change", refreshRecurrenceUi);
            if (recurrenceType) recurrenceType.addEventListener("change", refreshRecurrenceUi);
            if (addCustomDateBtn && customRows) {
              addCustomDateBtn.addEventListener("click", function () {
                customRows.insertAdjacentHTML("beforeend", customDateRowHtml());
              });
              customRows.addEventListener("click", function (e) {
                var removeBtn = e.target && e.target.closest ? e.target.closest("[data-calendar-remove-custom-date]") : null;
                if (removeBtn) {
                  var row = removeBtn.closest(".scm-calendar-custom-date-row");
                  if (row) row.remove();
                }
              });
            }
            if (descriptionInput) {
              descriptionInput.addEventListener("input", function () {
                descriptionInput.setAttribute("data-auto-calendar-text", "0");
              });
            }
            refreshAgenda();
            refreshTickets();
            applyRelatedTicketVisibility();
            applyLocationType(false);
            updateSelectedEmployeeChips();
            refreshRecurrenceUi();
            maybeAutofillTitleAndLocation(false);
            maybeAutofillPreventiveDescription();
          },
          willClose: function () {
            if (!(window.jQuery && window.jQuery.fn && window.jQuery.fn.select2)) return;
            var popup = window.Swal.getPopup();
            ["[data-calendar-ticket-select]", "[data-calendar-contract-select]", "[data-calendar-employee-add-select]"].forEach(function (selector) {
              var select = popup ? popup.querySelector(selector) : null;
              if (!select) return;
              var $select = window.jQuery(select);
              if ($select.data("select2")) {
                $select.select2("destroy");
              }
            });
          },
          preConfirm: function () {
            var popup = window.Swal.getPopup();
            var form = popup ? popup.querySelector(".scm-calendar-popup-form") : null;
            if (!form) {
              window.Swal.showValidationMessage("No se encontro el formulario.");
              return false;
            }
            var selected = selectedEmployeesFromPopup(form);
            if (!selected.length) {
              window.Swal.showValidationMessage("Selecciona al menos un funcionario.");
              return false;
            }
            var fd = new FormData(form);
            var relatedTicket = mode === "single" && fd.get("relacionado_ticket") === "si";
            var isCita = relatedTicket ? String(fd.get("es_cita") || "") : "";
            var locationType = String(fd.get("ubicacion_tipo") || "");
            if (!locationType && defaultKind === "event") {
              window.Swal.showValidationMessage("Selecciona una ubicacion.");
              return false;
            }
            if (locationType === "contrato" && !String(fd.get("contrato_arrendamiento") || "").trim()) {
              window.Swal.showValidationMessage("Selecciona un inmueble para cargar la ubicacion.");
              return false;
            }
            var rawTitle = String(fd.get("titulo") || "").trim();
            var rawLocation = String(fd.get("ubicacion") || "").trim();
            if (!rawTitle || !String(fd.get("id_categoria") || "").trim() || (defaultKind === "event" && !rawLocation)) {
              window.Swal.showValidationMessage(defaultKind === "event" ? "Titulo, ubicacion y categoria son obligatorios." : "Titulo y categoria son obligatorios.");
              return false;
            }
            var tipoItem = defaultKind === "reminder" ? "recordatorio" : (defaultKind === "task" ? "tarea" : "evento");
            var basePayload = {
              tipo_item: tipoItem,
              titulo: rawTitle,
              descripcion: fd.get("descripcion") || "",
              ubicacion: rawLocation || (defaultKind === "reminder" ? "Recordatorio interno" : (defaultKind === "task" ? "Tarea interna" : "")),
              id_categoria: fd.get("id_categoria") || "",
              creado_por: currentCalendarEmployeeId || "",
            };
            if (tipoItem === "recordatorio") {
              basePayload.recordatorio_canal = "whatsapp";
              basePayload.aviso_minutos_antes = Number(fd.get("aviso_minutos_antes") || 0);
            }
            if (mode === "single") {
              basePayload.id_ticket = relatedTicket ? fd.get("id_ticket") || "" : "";
              basePayload.es_cita = isCita;
              basePayload.estado_administrativo = relatedTicket ? (isCita === "si" ? "Por inspeccionar" : fd.get("estado_administrativo") || "") : "";
            }
            var recurrent = fd.get("es_recurrente") === "1";
            var recurrenceTypeValue = String(fd.get("tipo_recurrencia") || "diario");
            var eventsToCreate = [];
            function makePayload(dateValue, startValue, endValue) {
              var payload = Object.assign({}, basePayload, {
                fecha_inicio: dateValue + " " + startValue + ":00",
                fecha_fin: dateValue + " " + endValue + ":00",
              });
              if (tipoItem === "tarea") {
                payload.fecha_limite = payload.fecha_fin;
              }
              if (tipoItem === "recordatorio") {
                payload.recordatorio_at = payload.fecha_inicio;
              }
              return payload;
            }
            function addValidatedPayload(dateValue, startValue, endValue) {
              var err = validateCalendarEventTimes(dateValue, startValue, endValue);
              if (err) return err;
              eventsToCreate.push(makePayload(dateValue, startValue, endValue));
              return "";
            }
            if (recurrent && recurrenceTypeValue === "personalizado") {
              var customRowsList = Array.prototype.slice.call(form.querySelectorAll(".scm-calendar-custom-date-row"));
              if (!customRowsList.length) {
                window.Swal.showValidationMessage("Agrega al menos una fecha personalizada.");
                return false;
              }
              for (var customIndex = 0; customIndex < customRowsList.length; customIndex += 1) {
                var row = customRowsList[customIndex];
                var customDate = row.querySelector('[name="custom_fecha"]');
                var customStart = row.querySelector('[name="custom_hora_inicio"]');
                var customEnd = row.querySelector('[name="custom_hora_fin"]');
                var customError = addValidatedPayload(customDate ? customDate.value : "", customStart ? customStart.value : "", customEnd ? customEnd.value : "");
                if (customError) {
                  window.Swal.showValidationMessage(customError);
                  return false;
                }
              }
            } else {
              var baseDate = String(fd.get("fecha") || "");
              var baseStart = String(fd.get("hora_inicio") || "");
              var baseEnd = String(fd.get("hora_fin") || "");
              var baseError = validateCalendarEventTimes(baseDate, baseStart, baseEnd);
              if (baseError) {
                window.Swal.showValidationMessage(baseError);
                return false;
              }
              if (!recurrent) {
                eventsToCreate.push(makePayload(baseDate, baseStart, baseEnd));
              } else {
                var endRecurrence = String(fd.get("fecha_fin_recurrencia") || "");
                if (!endRecurrence) {
                  window.Swal.showValidationMessage("Debes seleccionar una fecha fin para la recurrencia.");
                  return false;
                }
                var current = new Date(baseDate + "T00:00:00");
                var endDate = new Date(endRecurrence + "T00:00:00");
                if (Number.isNaN(endDate.getTime()) || endDate < current) {
                  window.Swal.showValidationMessage("La fecha fin de recurrencia no puede ser menor a la fecha de inicio.");
                  return false;
                }
                var selectedDays = fd.getAll("dias_semana").map(function (value) { return parseInt(value, 10); });
                if (recurrenceTypeValue === "semanal" && !selectedDays.length) {
                  window.Swal.showValidationMessage("Selecciona al menos un dia de la semana.");
                  return false;
                }
                while (current <= endDate) {
                  var shouldAdd = recurrenceTypeValue === "diario" || selectedDays.indexOf(current.getDay()) !== -1;
                  if (shouldAdd) {
                    eventsToCreate.push(makePayload(toDateKey(current), baseStart, baseEnd));
                  }
                  current = addDays(current, 1);
                }
                if (!eventsToCreate.length) {
                  window.Swal.showValidationMessage("No se generaron eventos con la configuracion seleccionada.");
                  return false;
                }
              }
            }
            return Promise.resolve().then(function () {
              window.Swal.showLoading();
              var citaNotificationAppointments = [];
              if (tipoItem === "evento" && mode === "single" && relatedTicket && isCita === "si") {
                var notificationCategoryName = categoryNameFromSelect(form.querySelector('[name="id_categoria"]')) || fd.get("id_categoria") || "cita";
                eventsToCreate.forEach(function (eventPayload) {
                  selected.forEach(function (employeeId) {
                    citaNotificationAppointments.push(Object.assign({}, eventPayload, {
                      id_ticket: basePayload.id_ticket,
                      id_empleado: employeeId,
                      categoria: notificationCategoryName,
                      titulo: basePayload.titulo,
                      ubicacion: basePayload.ubicacion,
                      es_cita: "si",
                    }));
                  });
                });
              }
              var request;
              if (tipoItem === "evento") {
                var sendEvents = function (extra) {
                  return selected.length > 1 || eventsToCreate.length > 1
                    ? calendarApi("crear_eventos", Object.assign({ eventos: eventsToCreate, empleados: selected }, extra))
                    : calendarApi("crear_evento", Object.assign({}, eventsToCreate[0], { id_empleado: selected[0] }, extra));
                };
                request = sendEvents({}).then(function (json) {
                  var blocked = json && !json.success && ((json.data && json.data.bloqueado_vencidos) || /vencidos sin realizar/i.test(String(json.message || "")));
                  if (!blocked) return json;
                  var ok = window.confirm(String(json.message || "El funcionario tiene eventos vencidos sin realizar.") + "\n\n¿Deseas crear el evento de todas formas? Quedará registrado el bloqueo.");
                  return ok ? sendEvents({ permitir_vencidos: "1" }) : json;
                });
              } else {
                var itemPayloads = [];
                eventsToCreate.forEach(function (eventPayload) {
                  selected.forEach(function (employeeId) {
                    itemPayloads.push(Object.assign({}, eventPayload, { id_empleado: employeeId }));
                  });
                });
                request = Promise.all(itemPayloads.map(function (payload) {
                  return calendarApi("crear_item_calendario", payload);
                })).then(function (responses) {
                  var failed = responses.find(function (json) { return !json || !json.success; });
                  if (failed) return failed;
                  return {
                    success: true,
                    message: tipoItem === "tarea" ? "Tarea creada." : "Recordatorio creado.",
                    data: responses.map(function (json) { return json && json.data ? json.data : json; }),
                  };
                });
              }
              return request.then(function (json) {
                if (!json || !json.success) throw new Error((json && json.message) || "No se pudo crear el item.");
                json._scmCitaNotificationAppointments = citaNotificationAppointments;
                return json;
              });
            }).catch(function (err) {
              window.Swal.showValidationMessage(err.message || "No se pudo crear el item.");
              return false;
            });
          },
        }).then(function (result) {
          if (!result.isConfirmed || !result.value) return;
          showToast("success", result.value.message || "Evento creado.");
          if (Array.isArray(result.value._scmCitaNotificationAppointments) && result.value._scmCitaNotificationAppointments.length) {
            notifyCalendarAppointment(root, result.value._scmCitaNotificationAppointments)
              .then(showCalendarNotificationResult);
          }
          loadEvents();
        });
      }

      function loadFuncionariosFallback() {
        if (allowedEmployees.length) return Promise.resolve(allowedEmployees);
        if (Array.isArray(config.calendar_allowed_funcionarios) && config.calendar_allowed_funcionarios.length) {
          applyCalendarEmployeeOptions(config.calendar_allowed_funcionarios, config.calendar_current_employee_id || "");
          return Promise.resolve(allowedEmployees);
        }
        return calendarApi("listar_funcionarios").then(function (json) {
          var rows = json && json.success && Array.isArray(json.data) ? json.data : [];
          if (allowedCargos.length) {
            rows = rows.filter(function (row) { return allowedCargos.indexOf(String(row.id_cargo || "").trim()) !== -1; });
          }
          applyCalendarEmployeeOptions(rows, currentCalendarEmployeeId);
          return allowedEmployees;
        });
      }

      if (isDueCalendar) {
        loadEvents();
      } else {
        calendarBootstrapPromise = Promise.all([loadFuncionariosFallback(), calendarApi("listar_categorias")]).then(function (results) {
          var funcionarios = Array.isArray(results[0]) ? results[0] : [];
          allCalendarCategories = results[1] && results[1].success && Array.isArray(results[1].data) ? results[1].data : [];
          categoriesById = {};
          allCalendarCategories.forEach(function (row) {
            var id = String(row.id || row._ID || row.id_categoria || "").trim();
            if (id) categoriesById[id] = row;
          });
          applyCalendarEmployeeOptions(funcionarios, currentCalendarEmployeeId);
          applyCalendarCategoryWhitelist();
        }).catch(function (err) {
          showToast("error", (err && err.message) || "No se pudieron cargar los funcionarios del calendario.");
        }).finally(loadEvents);
      }

      // Como opciones solo salen las categorías habilitadas para comercial (vacío = todas);
      // los eventos existentes conservan el nombre de su categoría.
      function applyCalendarCategoryWhitelist() {
        var allowedCategoryIds = Array.isArray(runtime.calendarCategoryIds) ? runtime.calendarCategoryIds.map(String) : [];
        categories = allowedCategoryIds.length
          ? allCalendarCategories.filter(function (row) {
            return allowedCategoryIds.indexOf(String(row.id || row._ID || row.id_categoria || "").trim()) !== -1;
          })
          : allCalendarCategories.slice();
        fillCategoryOptions(panel.querySelector("[data-scm-calendar-filter-categories]"), calendarAdminCategories(), "Todas las categorías");
      }

      // Configuración → Calendario comercial avisa cuando cambian las categorías habilitadas.
      document.addEventListener("scm:calendar-categories-changed", function (event) {
        if (!panel.isConnected) return;
        var ids = event && event.detail && Array.isArray(event.detail.category_ids) ? event.detail.category_ids : [];
        runtime.calendarCategoryIds = ids;
        applyCalendarCategoryWhitelist();
        loadEvents();
      });

      if (!isDueCalendar) {
        var reminderRefreshTimer = window.setInterval(function () {
          if (!panel.isConnected) {
            window.clearInterval(reminderRefreshTimer);
            return;
          }
          if (!document.hidden && panel.offsetParent !== null) loadEvents();
        }, 60000);
      }

      if (filterForm) {
        filterForm.addEventListener("submit", function (e) {
          e.preventDefault();
          syncCalendarLayerScope();
          loadEvents();
        });
        filterForm.querySelectorAll("select, input").forEach(function (field) {
          if (layerFilterForm && layerFilterForm.contains(field)) return;
          field.addEventListener("change", loadEvents);
        });
      }

      if (layerFilterForm) {
        layerFilterForm.addEventListener("change", function (event) {
          var field = event.target;
          var name = field && field.name ? String(field.name) : "";
          if (name === "calendar_scope") {
            syncCalendarLayerScope();
            loadEvents();
            return;
          }
          applyCalendarLayerFilters();
        });
      }

      var clearBtn = panel.querySelector("[data-scm-calendar-clear]");
      if (clearBtn && filterForm) {
        clearBtn.addEventListener("click", function () {
          filterForm.reset();
          enforceLockedEmployeeFilter();
          syncCalendarLayerScope();
          loadEvents();
        });
      }
      var refreshBtn = panel.querySelector("[data-scm-calendar-refresh]");
      if (refreshBtn) refreshBtn.addEventListener("click", loadEvents);

      if (dueSettingsForm) {
        dueSettingsForm.addEventListener("submit", function (e) {
          e.preventDefault();
          if (!actionAdminDueSettingsSave) {
            showToast("error", "La configuración de vencimientos no está disponible.");
            return;
          }
          var payload = {};
          Array.prototype.slice.call(dueSettingsForm.querySelectorAll("[data-scm-due-setting]")).forEach(function (input) {
            payload[input.name] = input.value;
          });
          if (spinner) spinner.classList.add("active");
          dashboardAjax(actionAdminDueSettingsSave, payload)
            .then(function (data) {
              applyDueSettings(data.settings || {});
              showToast("success", data.message || "Configuración guardada.");
              loadEvents();
            })
            .catch(function (err) {
              showToast("error", err.message || "No se pudo guardar la configuración.");
            })
            .finally(function () {
              if (spinner) spinner.classList.remove("active");
            });
        });
      }

      if (dueTypeFilterForm) {
        dueTypeFilterForm.addEventListener("change", function (event) {
          // El funcionario se filtra en el servidor; los tipos, sobre lo ya cargado.
          if (event.target && event.target.hasAttribute("data-scm-calendar-due-employee")) {
            loadDueCalendar();
            return;
          }
          applyDueFilters();
        });
      }

      panel.addEventListener("scm:open-due-settings", function () {
        openDueSettingsModal();
      });

      var reportBtn = panel.querySelector("[data-scm-calendar-open-report]");
      if (reportBtn) reportBtn.addEventListener("click", openCalendarReport);
      var pendingEventsBtn = panel.querySelector("[data-scm-calendar-open-pending]");
      if (pendingEventsBtn) pendingEventsBtn.addEventListener("click", openPendingEventsPopup);

      root.addEventListener("scm:dashboard-filter-options-loaded", function (event) {
        var detail = (event && event.detail) || {};
        if (Array.isArray(detail.calendar_allowed_funcionarios) && detail.calendar_allowed_funcionarios.length) {
          applyCalendarEmployeeOptions(
            detail.calendar_allowed_funcionarios,
            detail.calendar_current_employee_id || "",
          );
        }
      });

      panel.addEventListener("click", function (e) {
        var dueCaseBtn = e.target && e.target.closest ? e.target.closest("[data-scm-due-open-case]") : null;
        if (dueCaseBtn && panel.contains(dueCaseBtn) && typeof window.scmOpenCase === "function") {
          e.preventDefault();
          openDueCase(dueCaseBtn);
          return;
        }
        var dueRefBtn = e.target && e.target.closest ? e.target.closest("[data-scm-calendar-due-ref]") : null;
        if (dueRefBtn && panel.contains(dueRefBtn)) {
          e.preventDefault();
          openDuePopover(calendarEvents[Number(dueRefBtn.getAttribute("data-scm-calendar-due-ref"))], dueRefBtn);
          return;
        }
        var openDayBtn = e.target && e.target.closest ? e.target.closest("[data-scm-calendar-open-day]") : null;
        if (openDayBtn && panel.contains(openDayBtn)) {
          e.preventDefault();
          selectedDay = openDayBtn.getAttribute("data-scm-calendar-open-day") || selectedDay;
          currentMonth = startOfMonth(dateFromKey(selectedDay) || new Date());
          if (calendarDisplayMode === "day") {
            renderCalendarGrid();
          } else {
            calendarDisplayMode = "day";
            loadEvents();
          }
          renderSelectedDay();
          return;
        }
        var eventViewBtn = e.target && e.target.closest ? e.target.closest("[data-scm-calendar-view-event]") : null;
        if (eventViewBtn && panel.contains(eventViewBtn)) {
          e.preventDefault();
          openCalendarEventDetailPopup(eventViewBtn.getAttribute("data-event-id") || "");
          return;
        }
        var ticketViewBtn = e.target && e.target.closest ? e.target.closest("[data-scm-calendar-view-ticket]") : null;
        if (ticketViewBtn && panel.contains(ticketViewBtn)) {
          e.preventDefault();
          openCalendarTicketDetailPopup(
            ticketViewBtn.getAttribute("data-ticket-id") || "",
            ticketViewBtn.getAttribute("data-event-id") || "",
          );
          return;
        }
        var itemViewBtn = e.target && e.target.closest ? e.target.closest("[data-scm-calendar-view-item]") : null;
        if (itemViewBtn && panel.contains(itemViewBtn)) {
          e.preventDefault();
          openCalendarItemDetailPopup(itemViewBtn.getAttribute("data-item-id") || "", itemViewBtn.getAttribute("data-item-kind") || "");
          return;
        }
        var eventEditBtn = e.target && e.target.closest ? e.target.closest("[data-scm-calendar-edit-event]") : null;
        if (eventEditBtn && panel.contains(eventEditBtn)) {
          e.preventDefault();
          openCalendarEditPopup(eventEditBtn.getAttribute("data-event-id") || "", "evento");
          return;
        }
        var itemEditBtn = e.target && e.target.closest ? e.target.closest("[data-scm-calendar-edit-item]") : null;
        if (itemEditBtn && panel.contains(itemEditBtn)) {
          e.preventDefault();
          openCalendarEditPopup(itemEditBtn.getAttribute("data-item-id") || "", itemEditBtn.getAttribute("data-item-kind") || "");
          return;
        }
        var cancelEventBtn = e.target && e.target.closest ? e.target.closest("[data-scm-calendar-cancel-event]") : null;
        if (cancelEventBtn && panel.contains(cancelEventBtn) && window.SCMCommercialCalendarForm) {
          e.preventDefault();
          var cancelEventId = cancelEventBtn.getAttribute("data-event-id") || "";
          window.SCMCommercialCalendarForm.cancel({ eventId: cancelEventId, title: (calendarEventById(cancelEventId) || {}).titulo || "", onSaved: function () { loadEvents(); } });
          return;
        }
        var completeBtn = e.target && e.target.closest ? e.target.closest("[data-scm-calendar-complete-event]") : null;
        if (completeBtn && panel.contains(completeBtn)) {
          e.preventDefault();
          openCompleteEventPopup(completeBtn.getAttribute("data-event-id") || "");
          return;
        }
        var completeTaskBtn = e.target && e.target.closest ? e.target.closest("[data-scm-calendar-complete-task]") : null;
        if (completeTaskBtn && panel.contains(completeTaskBtn)) {
          e.preventDefault();
          completeCalendarTask(completeTaskBtn.getAttribute("data-task-id") || "");
          return;
        }
        var sendReminderBtn = e.target && e.target.closest ? e.target.closest("[data-scm-calendar-send-reminder]") : null;
        if (sendReminderBtn && panel.contains(sendReminderBtn)) {
          e.preventDefault();
          updateCalendarReminderState(sendReminderBtn.getAttribute("data-reminder-id") || "", "enviado");
          return;
        }
        var cancelReminderBtn = e.target && e.target.closest ? e.target.closest("[data-scm-calendar-cancel-reminder]") : null;
        if (cancelReminderBtn && panel.contains(cancelReminderBtn)) {
          e.preventDefault();
          updateCalendarReminderState(cancelReminderBtn.getAttribute("data-reminder-id") || "", "cancelado");
          return;
        }
        var rescheduleBtn = e.target && e.target.closest ? e.target.closest("[data-scm-calendar-reschedule-event]") : null;
        if (!rescheduleBtn || !panel.contains(rescheduleBtn)) return;
        e.preventDefault();
        openRescheduleEventPopup(rescheduleBtn.getAttribute("data-event-id") || "");
      });

      var prevBtn = panel.querySelector("[data-scm-calendar-prev]");
      var nextBtn = panel.querySelector("[data-scm-calendar-next]");
      var todayBtn = panel.querySelector("[data-scm-calendar-today-btn]");
      var viewModeBtns = panel.querySelectorAll("[data-scm-calendar-view-mode]");
      if (upcomingAllBtn) {
        upcomingAllBtn.addEventListener("click", function () {
          showAllUpcoming = !showAllUpcoming;
          renderUpcoming();
        });
      }
      if (prevBtn) {
        prevBtn.addEventListener("click", function () {
          if (calendarDisplayMode === "day") {
            var prevSingleBase = dateFromKey(selectedDay) || currentMonth || new Date();
            var prevSingleDay = addDays(prevSingleBase, -1);
            selectedDay = toDateKey(prevSingleDay);
            currentMonth = startOfMonth(prevSingleDay);
          } else if (calendarDisplayMode === "week") {
            var prevBase = dateFromKey(selectedDay) || currentMonth || new Date();
            var prevDay = addDays(prevBase, -7);
            selectedDay = toDateKey(prevDay);
            currentMonth = startOfMonth(prevDay);
          } else {
            currentMonth = new Date(currentMonth.getFullYear(), currentMonth.getMonth() - 1, 1);
            selectedDay = toDateKey(currentMonth);
          }
          loadEvents();
        });
      }
      if (nextBtn) {
        nextBtn.addEventListener("click", function () {
          if (calendarDisplayMode === "day") {
            var nextSingleBase = dateFromKey(selectedDay) || currentMonth || new Date();
            var nextSingleDay = addDays(nextSingleBase, 1);
            selectedDay = toDateKey(nextSingleDay);
            currentMonth = startOfMonth(nextSingleDay);
          } else if (calendarDisplayMode === "week") {
            var nextBase = dateFromKey(selectedDay) || currentMonth || new Date();
            var nextDay = addDays(nextBase, 7);
            selectedDay = toDateKey(nextDay);
            currentMonth = startOfMonth(nextDay);
          } else {
            currentMonth = new Date(currentMonth.getFullYear(), currentMonth.getMonth() + 1, 1);
            selectedDay = toDateKey(currentMonth);
          }
          loadEvents();
        });
      }
      if (todayBtn) {
        todayBtn.addEventListener("click", function () {
          currentMonth = startOfMonth(new Date());
          selectedDay = toDateKey(new Date());
          loadEvents();
        });
      }
      viewModeBtns.forEach(function (btn) {
        btn.addEventListener("click", function () {
          var requestedMode = btn.getAttribute("data-scm-calendar-view-mode") || "month";
          var nextMode = requestedMode === "day" ? "day" : (requestedMode === "week" ? "week" : "month");
          if (nextMode === calendarDisplayMode) return;
          calendarDisplayMode = nextMode;
          var parsed = dateFromKey(selectedDay) || currentMonth || new Date();
          currentMonth = startOfMonth(parsed);
          updateCalendarViewButtons();
          loadEvents();
        });
      });
      panel.querySelectorAll("[data-scm-calendar-open-create]").forEach(function (btn) {
        btn.addEventListener("click", function () {
          var mode = btn.getAttribute("data-calendar-mode") || "single";
          var kind = btn.getAttribute("data-calendar-kind") || "event";
          if (allowedEmployees.length) {
            openCreateEventPopup(mode, { date: selectedDay, kind: kind });
            return;
          }
          withPanelLoader(
            function () {
              return calendarBootstrapPromise || loadFuncionariosFallback();
            },
            "Cargando funcionarios",
            "Estamos consultando los funcionarios disponibles.",
          ).then(function () {
            if (!allowedEmployees.length) {
              showToast("error", "No fue posible cargar funcionarios para crear el evento.");
              return;
            }
            openCreateEventPopup(mode, { date: selectedDay, kind: kind });
          });
        });
      });
    }

    function setListLoading(cardsEl, isLoading, label) {
      if (!cardsEl) {
        return;
      }
      var wrap = cardsEl.closest ? cardsEl.closest(".scm-cards-wrap") : null;
      if (!wrap) {
        return;
      }
      var loader = wrap.querySelector(".scm-list-loader");
      if (!loader) {
        loader = document.createElement("div");
        loader.className = "scm-list-loader";
        loader.setAttribute("role", "status");
        loader.setAttribute("aria-live", "polite");
        loader.innerHTML =
          '<div class="scm-list-loader-card">' +
          '<span class="scm-list-loader-dots" aria-hidden="true"><i></i><i></i><i></i></span>' +
          '<strong></strong>' +
          "<small>Espera un momento mientras actualizamos la vista.</small>" +
          "</div>";
        wrap.appendChild(loader);
      }
      var title = loader.querySelector("strong");
      if (title) {
        title.textContent = label || "Cargando tareas...";
      }
      wrap.classList.toggle("scm-list-is-loading", !!isLoading);
      loader.classList.toggle("active", !!isLoading);
      cardsEl.setAttribute("aria-busy", isLoading ? "true" : "false");
    }

    function showToast(type, message, title) {
      scmNotify(type, message, title);
    }

    function withPanelLoader(work) {
      try {
        return Promise.resolve(typeof work === "function" ? work() : work);
      } catch (error) {
        return Promise.reject(error);
      }
    }

    function initAdminNotificationsPanel(forceReload) {
      var panel = root.querySelector("[data-scm-admin-notifications]");
      if (!panel || !actionAdminNotificationsRecipients || !actionAdminNotificationsSend) {
        return Promise.resolve();
      }
      var searchForm = panel.querySelector("[data-admin-notif-search]");
      var importForm = panel.querySelector("[data-admin-notif-import]");
      var importWrap = panel.querySelector("[data-admin-notif-import-wrap]");
      var importFileInput = panel.querySelector("[data-admin-notif-import-file]");
      var importClearBtn = panel.querySelector("[data-admin-notif-import-clear]");
      var importResultEl = panel.querySelector("[data-admin-notif-import-result]");
      var sendForm = panel.querySelector("[data-admin-notif-send]");
      var typeSelect = panel.querySelector("[data-admin-notif-type]");
      var queryInput = panel.querySelector("[data-admin-notif-query]");
      var contractStatusWrap = panel.querySelector("[data-admin-notif-contract-status-wrap]");
      var contractExtraWraps = panel.querySelectorAll("[data-admin-notif-contract-extra-wrap]");
      var contractStatusSelect = panel.querySelector("[data-admin-notif-contract-status]");
      var inmuebleSimiInput = panel.querySelector("[data-admin-notif-inmueble-simi]");
      var contractNumberInput = panel.querySelector("[data-admin-notif-contract-number]");
      var sendType = panel.querySelector("[data-admin-notif-send-type]");
      var sendQuery = panel.querySelector("[data-admin-notif-send-query]");
      var sendContractStatus = panel.querySelector("[data-admin-notif-send-contract-status]");
      var sendInmuebleSimi = panel.querySelector("[data-admin-notif-send-inmueble-simi]");
      var sendContractNumber = panel.querySelector("[data-admin-notif-send-contract-number]");
      var sendImportPayload = panel.querySelector("[data-admin-notif-import-payload]");
      var recipientsEl = panel.querySelector("[data-admin-notif-recipients]");
      var paginationEl = panel.querySelector("[data-admin-notif-pagination]");
      var totalEl = panel.querySelector("[data-admin-notif-total]");
      var listTitle = panel.querySelector("[data-admin-notif-list-title]");
      var selectedCountEl = panel.querySelector("[data-admin-notif-selected-count]");
      var selectVisibleBtn = panel.querySelector("[data-admin-notif-select-visible]");
      var allFiltered = panel.querySelector("[data-admin-notif-all-filtered]");
      var sendFilteredBtn = panel.querySelector("[data-admin-notif-send-filtered]");
      var subjectWrap = panel.querySelector("[data-admin-notif-subject-wrap]");
      var subjectInput = panel.querySelector("[data-admin-notif-subject]");
      var messageFieldWrap = panel.querySelector(".scm-admin-notif-message-field");
      var messageInput = panel.querySelector("[data-admin-notif-message]");
      var emailTemplateSelect = panel.querySelector("[data-admin-notif-email-template]");
      var whatsappTemplateWrap = panel.querySelector("[data-admin-notif-whatsapp-template-wrap]");
      var whatsappTemplateSelect = panel.querySelector("[data-admin-notif-whatsapp-template]");
      var previewEl = panel.querySelector("[data-admin-notif-preview]");
      var smsCounter = panel.querySelector("[data-admin-notif-sms-counter]");
      var submitBtn = panel.querySelector("[data-admin-notif-submit]");
      var spinner = panel.querySelector("[data-admin-notif-spinner]");
      var resultEl = panel.querySelector("[data-admin-notif-result]");
      var composerModal = panel.querySelector("[data-admin-notif-modal]");
      var composerTitle = panel.querySelector("#scm-admin-notif-modal-title");
      var composerDescription = panel.querySelector("[data-admin-notif-modal-description]");
      var channelGroup = panel.querySelector(".scm-admin-notif-channel-group");
      var closeComposerBtn = panel.querySelector("[data-admin-notif-close-composer]");
      var closeConfirmModal = panel.querySelector("[data-admin-notif-confirm]");
      var closeConfirmAcceptBtn = panel.querySelector("[data-admin-notif-confirm-accept]");
      var closeConfirmCancelBtn = panel.querySelector("[data-admin-notif-confirm-cancel]");
      if (!searchForm || !sendForm || !typeSelect || !recipientsEl) {
        return Promise.resolve();
      }

      if (panel.dataset.scmAdminNotificationsInit === "1" && !forceReload) {
        return Promise.resolve();
      }
      panel.dataset.scmAdminNotificationsInit = "1";

      var selected = new Set();
      var currentPage = 1;
      var composerDirty = false;
      var subjectDirty = false;
      var composerChannelMode = "";
      var importedPayload = {};

      var channelNames = {
        email: "Email",
        sms: "SMS",
        whatsapp: "WhatsApp",
      };

      function currentType() {
        return typeSelect ? String(typeSelect.value || "propietarios") : "propietarios";
      }

      function currentQuery() {
        return queryInput ? String(queryInput.value || "").trim() : "";
      }

      function supportsContractStatus(type) {
        return /^(propietarios|arrendatarios|copropiedades)/.test(String(type || ""));
      }

      function resetImportState(clearFile) {
        importedPayload = {};
        if (sendImportPayload) {
          sendImportPayload.value = "";
        }
        if (importResultEl) {
          importResultEl.textContent = "";
          importResultEl.classList.remove("is-error", "is-success");
        }
        if (clearFile && importFileInput) {
          importFileInput.value = "";
        }
      }

      function currentContractStatus() {
        if (!contractStatusSelect || !supportsContractStatus(currentType())) {
          return "";
        }
        return String(contractStatusSelect.value || "").trim();
      }

      function currentInmuebleSimi() {
        if (!inmuebleSimiInput || !supportsContractStatus(currentType())) {
          return "";
        }
        return String(inmuebleSimiInput.value || "").trim();
      }

      function currentContractNumber() {
        if (!contractNumberInput || !supportsContractStatus(currentType())) {
          return "";
        }
        return String(contractNumberInput.value || "").trim();
      }

      function selectedMessageTemplateOption() {
        return whatsappTemplateSelect && whatsappTemplateSelect.options
          ? whatsappTemplateSelect.options[whatsappTemplateSelect.selectedIndex]
          : null;
      }

      function messageTemplateAllowedForType(option, type) {
        if (!option) {
          return false;
        }
        var actors = String(option.getAttribute("data-actors") || "")
          .split(",")
          .map(function (value) {
            return value.trim();
          })
          .filter(Boolean);
        return actors.length === 0 || actors.indexOf(String(type || currentType())) !== -1;
      }

      function filterMessageTemplateOptions() {
        if (!whatsappTemplateSelect || !whatsappTemplateSelect.options) {
          return;
        }
        var type = currentType();
        var firstAllowed = null;
        Array.prototype.slice.call(whatsappTemplateSelect.options).forEach(function (option) {
          var allowed = messageTemplateAllowedForType(option, type);
          option.disabled = !allowed;
          option.hidden = !allowed;
          if (allowed && !firstAllowed) {
            firstAllowed = option;
          }
        });
        var current = selectedMessageTemplateOption();
        if (current && current.disabled && firstAllowed) {
          whatsappTemplateSelect.value = firstAllowed.value;
          subjectDirty = false;
        }
      }

      function syncEmailTemplateFromMessageTemplate() {
        if (!emailTemplateSelect) {
          return;
        }
        var option = selectedMessageTemplateOption();
        if (!option) {
          return;
        }
        var emailTemplate = option.getAttribute("data-email-template") || emailTemplateSelect.value || "";
        emailTemplateSelect.value = emailTemplate;
        emailTemplateSelect.setAttribute("data-subject", option.getAttribute("data-email-subject") || "");
        emailTemplateSelect.setAttribute("data-message", option.getAttribute("data-email-message") || "");
        emailTemplateSelect.setAttribute("data-preview-template", option.getAttribute("data-email-preview-template") || "{{mensaje}}");
        emailTemplateSelect.setAttribute("data-requires-message", option.getAttribute("data-email-requires-message") || "0");
        emailTemplateSelect.setAttribute("data-message-only", option.getAttribute("data-email-message-only") || "0");
        emailTemplateSelect.setAttribute("data-template-html", option.getAttribute("data-email-template-html") || "1");
        emailTemplateSelect.setAttribute("data-template-fixed", option.getAttribute("data-email-template-fixed") || "0");
        emailTemplateSelect.setAttribute("data-template-full", option.getAttribute("data-email-template-full") || "0");
        if (subjectInput && !subjectDirty) {
          subjectInput.value = option.getAttribute("data-email-subject") || subjectInput.value || "";
        }
      }

      function senderProfile() {
        var signature = panel.getAttribute("data-admin-notif-sender-signature") || "";
        var name = panel.getAttribute("data-admin-notif-sender-name") || "Funcionario";
        var cargo = panel.getAttribute("data-admin-notif-sender-cargo") || "Control Servicios Inmobiliarios";
        var phone = panel.getAttribute("data-admin-notif-sender-phone") || "";
        var signatureLine = [name, cargo, phone ? "Cel. " + phone : ""].filter(Boolean).join(" - ");
        return {
          name: name,
          cargo: cargo,
          phone: phone,
          signature: signature || "Atentamente,\n" + signatureLine,
          signatureLine: signatureLine,
        };
      }

      function smsPrefix() {
        return panel.getAttribute("data-admin-notif-sms-prefix") || "SKC SuCasa Inmobiliaria ";
      }

      function setLoading(isLoading) {
        panel.classList.toggle("is-loading", !!isLoading);
        if (spinner) {
          spinner.classList.toggle("active", !!isLoading);
        }
        if (submitBtn) {
          submitBtn.disabled = !!isLoading;
        }
      }

      function markComposerDirty() {
        composerDirty = true;
      }

      function updateComposerMode() {
        var mode = String(composerChannelMode || "").trim().toLowerCase();
        var isChannelMode = !!mode;
        var label = channelNames[mode] || "notificación";
        if (composerModal) {
          composerModal.classList.toggle("is-channel-specific", isChannelMode);
          composerModal.setAttribute("data-admin-notif-channel-mode", mode);
        }
        if (channelGroup) {
          channelGroup.hidden = isChannelMode;
        }
        if (composerTitle) {
          composerTitle.textContent = isChannelMode ? "Enviar notificación por " + label : "Enviar notificación";
        }
        if (composerDescription) {
          composerDescription.textContent = isChannelMode
            ? "Vista dedicada para " + label + ". Revisa el mensaje y la vista previa antes de encolar."
            : "Prepara el mensaje, elige canales y revisa la vista previa antes de encolar. Si hay texto escrito, el cierre pide confirmación.";
        }
      }

      function openComposer() {
        if (!composerModal) {
          return;
        }
        updateComposerMode();
        composerModal.hidden = false;
        composerModal.classList.add("is-open");
        document.body.classList.add("scm-admin-notif-modal-open");
        syncContext();
        setTimeout(function () {
          if (messageInput && !(messageFieldWrap && messageFieldWrap.hidden)) {
            messageInput.focus();
          } else if (whatsappTemplateSelect && !(whatsappTemplateWrap && whatsappTemplateWrap.hidden)) {
            whatsappTemplateSelect.focus();
          } else if (subjectInput && subjectWrap && subjectWrap.style.display !== "none") {
            subjectInput.focus();
          }
        }, 30);
      }

      function hideCloseConfirm() {
        if (!closeConfirmModal) {
          return;
        }
        closeConfirmModal.hidden = true;
        closeConfirmModal.classList.remove("is-open");
      }

      function showCloseConfirm() {
        if (!closeConfirmModal) {
          return false;
        }
        closeConfirmModal.hidden = false;
        closeConfirmModal.classList.add("is-open");
        setTimeout(function () {
          if (closeConfirmCancelBtn) {
            closeConfirmCancelBtn.focus();
          }
        }, 20);
        return true;
      }

      function performCloseComposer() {
        if (!composerModal) {
          return;
        }
        hideCloseConfirm();
        composerModal.hidden = true;
        composerModal.classList.remove("is-open");
        composerChannelMode = "";
        updateComposerMode();
        document.body.classList.remove("scm-admin-notif-modal-open");
      }

      function closeComposer(force) {
        if (!composerModal) {
          return;
        }
        if (!force && composerDirty && showCloseConfirm()) {
          return;
        }
        performCloseComposer();
      }

      function useAllFilteredAndOpen() {
        if (allFiltered) {
          allFiltered.checked = true;
        }
        selected.clear();
        updateVisibleChecks();
        markComposerDirty();
        syncContext();
        openComposer();
      }

      function openComposerForChannel(channel) {
        var wanted = String(channel || "").trim().toLowerCase();
        composerChannelMode = wanted;
        var changed = false;
        panel.querySelectorAll("[data-admin-notif-channel]").forEach(function (input) {
          var shouldCheck = String(input.value || "").toLowerCase() === wanted;
          if (input.checked !== shouldCheck) {
            changed = true;
          }
          input.checked = shouldCheck;
        });
        if (allFiltered) {
          allFiltered.checked = false;
        }
        if (changed) {
          markComposerDirty();
        }
        syncContext();
        openComposer();
      }

      function syncContext() {
        if (sendType) {
          sendType.value = currentType();
        }
        if (sendQuery) {
          sendQuery.value = currentQuery();
        }
        if (sendContractStatus) {
          sendContractStatus.value = currentContractStatus();
        }
        if (sendInmuebleSimi) {
          sendInmuebleSimi.value = currentInmuebleSimi();
        }
        if (sendContractNumber) {
          sendContractNumber.value = currentContractNumber();
        }
        updateComposerMode();
        if (contractStatusWrap) {
          var canFilterContracts = supportsContractStatus(currentType());
          contractStatusWrap.hidden = !canFilterContracts;
          contractStatusWrap.classList.toggle("is-hidden", !canFilterContracts);
          if (!canFilterContracts && contractStatusSelect) {
            contractStatusSelect.value = "";
          }
        }
        contractExtraWraps.forEach(function (wrap) {
          var canFilterContracts = supportsContractStatus(currentType());
          wrap.hidden = !canFilterContracts;
          wrap.classList.toggle("is-hidden", !canFilterContracts);
        });
        if (importWrap) {
          var canImport = supportsContractStatus(currentType());
          importWrap.hidden = !canImport;
          importWrap.classList.toggle("is-hidden", !canImport);
        }
        if (sendImportPayload) {
          sendImportPayload.value = JSON.stringify(importedPayload || {});
        }
        if (selectedCountEl) {
          selectedCountEl.textContent =
            allFiltered && allFiltered.checked
              ? String(totalEl ? totalEl.textContent || "todos" : "todos")
              : String(selected.size);
        }
        panel.querySelectorAll("[data-admin-notif-type-shortcut]").forEach(function (btn) {
          btn.classList.toggle(
            "active",
            btn.getAttribute("data-admin-notif-type-shortcut") === currentType(),
          );
        });
        var emailChecked = !!panel.querySelector(
          '[data-admin-notif-channel][value="email"]:checked',
        );
        var whatsappChecked = !!panel.querySelector(
          '[data-admin-notif-channel][value="whatsapp"]:checked',
        );
        var templateVisible = emailChecked || whatsappChecked;
        filterMessageTemplateOptions();
        syncEmailTemplateFromMessageTemplate();
        if (subjectWrap) {
          subjectWrap.style.display = emailChecked ? "" : "none";
        }
        if (whatsappTemplateWrap) {
          whatsappTemplateWrap.hidden = !templateVisible;
          whatsappTemplateWrap.classList.toggle("is-hidden", !templateVisible);
        }
        updateMessageVisibility();
        updateSmsCounter();
        updatePreview();
      }

      function previewMessage(value) {
        var sender = senderProfile();
        return String(value || "")
          .replace(/\{\{nombre\}\}/g, "Nombre del destinatario")
          .replace(/\{\{correo\}\}/g, "correo@ejemplo.com")
          .replace(/\{\{celular\}\}/g, "+573001112233")
          .replace(/\{\{tipo_actor\}\}/g, currentType())
          .replace(/\{\{rol_persona\}\}/g, "Rol")
          .replace(/\{\{funcionario\}\}/g, sender.name)
          .replace(/\{\{cargo_funcionario\}\}/g, sender.cargo)
          .replace(/\{\{celular_funcionario\}\}/g, sender.phone || "Sin celular registrado")
          .replace(/\{\{firma_funcionario\}\}/g, sender.signature)
          .replace(/\{\{firma_funcionario_linea\}\}/g, sender.signatureLine)
          .replace(/\{\{canon_excel\}\}/g, "$1.850.000")
          .replace(/\{\{valor_canon\}\}/g, "$1.850.000")
          .replace(/\{\{canon\}\}/g, "$1.850.000")
          .replace(/\{\{contrato_excel\}\}/g, "700")
          .replace(/\{\{inmueble_simi_excel\}\}/g, "10578")
          .replace(/\{\{mes_excel\}\}/g, "Agosto 2026")
          .replace(/\{\{direccion_excel\}\}/g, "DG 49 #51-66 Apto 1")
          .replace(/\{\{detalle_excel\}\}/g, "Canon: $1.850.000\nContrato: #700\nInmueble SIMI: 10578\nPeriodo: Agosto 2026")
          .replace(/\{\{mes_excel_linea\}\}/g, "<br>Periodo: <strong>Agosto 2026</strong>")
          .replace(/\{\{direccion_excel_linea\}\}/g, "<br>Dirección: <strong>DG 49 #51-66 Apto 1</strong>");
      }

      function stripHtml(value) {
        var div = document.createElement("div");
        div.innerHTML = String(value || "").replace(/<script[\s\S]*?>[\s\S]*?<\/script>/gi, "");
        return (div.textContent || div.innerText || "").trim();
      }

      function safePreviewHtml(value) {
        return String(value || "")
          .replace(/<script[\s\S]*?>[\s\S]*?<\/script>/gi, "")
          .replace(/<style[\s\S]*?>[\s\S]*?<\/style>/gi, "")
          .replace(/\son[a-z]+\s*=\s*(['"]).*?\1/gi, "")
          .replace(/\s(href|src)\s*=\s*(['"])\s*javascript:[\s\S]*?\2/gi, "");
      }

      function escAttr(value) {
        return escHtml(value).replace(/"/g, "&quot;");
      }

      function isFullEmailHtml(value) {
        return /<!doctype\s+html|<html[\s>]|<body[\s>]/i.test(String(value || ""));
      }

      function selectedTemplateBody() {
        if (!emailTemplateSelect) {
          return "{{mensaje}}";
        }
        var option = emailTemplateSelect.options
          ? emailTemplateSelect.options[emailTemplateSelect.selectedIndex]
          : emailTemplateSelect;
        return option ? option.getAttribute("data-preview-template") || "{{mensaje}}" : "{{mensaje}}";
      }

      function selectedEmailOption() {
        if (!emailTemplateSelect) {
          return null;
        }
        return emailTemplateSelect.options
          ? emailTemplateSelect.options[emailTemplateSelect.selectedIndex]
          : emailTemplateSelect;
      }

      function emailBannerUrl() {
        return panel.getAttribute("data-admin-notif-email-banner") || "https://sucasainmobiliaria.com.co/wp-content/uploads/2026/06/banner-sitio-web.png";
      }

      function wrapEmailPreviewHtml(title, contentHtml) {
        return (
          '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>' +
          escHtml(title || "Notificacion") +
          '</title></head><body style="margin:0;padding:0;background:#f8fafc;font-family:Arial,sans-serif;">' +
          '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f8fafc;"><tr><td align="center" style="padding:24px 10px;">' +
          '<table role="presentation" width="700" cellpadding="0" cellspacing="0" border="0" style="max-width:700px;width:100%;background:#fff;border-radius:10px;overflow:hidden;border:1px solid #e2e8f0;">' +
          '<tr><td style="padding:0;"><img src="' +
          escAttr(emailBannerUrl()) +
          '" alt="Su Casa Inmobiliaria" style="display:block;width:100%;height:auto;border:0;"></td></tr>' +
          '<tr><td style="background:#f59120;height:8px;font-size:0;line-height:0;">&nbsp;</td></tr>' +
          '<tr><td style="padding:34px 30px;text-align:left;color:#334155;">' +
          '<h3 style="color:#061d49;font-size:22px;margin:0 0 22px;text-align:center;">' +
          escHtml(title || "Notificacion") +
          "</h3>" +
          contentHtml +
          '</td></tr><tr><td style="background:#0f172a;text-align:center;font-size:14px;padding:22px 20px;color:#cbd5e1;">' +
          '<p style="margin:0 0 6px;color:#fff;font-weight:700;">Una empresa para lograr sus sue&ntilde;os.</p>' +
          '<p style="margin:0;color:#94a3b8;">&copy; Su Casa Inmobiliaria</p>' +
          "</td></tr></table></td></tr></table></body></html>"
        );
      }

      function renderEmailPreviewHtml() {
        var rawMessage = messageInput ? String(messageInput.value || "") : "";
        var slotMessage = selectedTemplateUsesImportedDetail()
          ? importedDetailPreview()
          : rawMessage;
        var template = selectedTemplateBody();
        var hasSlot = template.indexOf("{{mensaje}}") !== -1 || template.indexOf("{{custom_message}}") !== -1;
        var option = selectedEmailOption();
        var isFullTemplate = !!(option && option.getAttribute("data-template-full") === "1");
        var isFixedTemplate = !!(option && option.getAttribute("data-template-fixed") === "1");
        var messageForEmail = template !== stripHtml(template)
          ? safePreviewHtml(slotMessage !== stripHtml(slotMessage) ? slotMessage : escHtml(slotMessage).replace(/\n/g, "<br>"))
          : slotMessage;
        var body = hasSlot
          ? template
              .replace(/\{\{mensaje\}\}/g, messageForEmail || "Mensaje escrito por el funcionario.")
              .replace(/\{\{custom_message\}\}/g, messageForEmail || "Mensaje escrito por el funcionario.")
          : (isFixedTemplate || isFullTemplate || isFullEmailHtml(template) ? template : slotMessage || template || "Mensaje escrito por el funcionario.");
        body = previewMessage(body);
        if (body === stripHtml(body)) {
          body = escHtml(body).replace(/\n/g, "<br>");
        }
        body = safePreviewHtml(body);
        return isFullEmailHtml(body)
          ? body
          : wrapEmailPreviewHtml(subjectInput ? subjectInput.value : "Notificacion", body);
      }

      function selectedEmailNeedsMessage() {
        var option = selectedEmailOption();
        if (!option) {
          return true;
        }
        var explicit = option.getAttribute("data-requires-message");
        if (explicit === "0" || explicit === "1") {
          return explicit === "1";
        }
        var template = option.getAttribute("data-preview-template") || "";
        return template.indexOf("{{mensaje}}") !== -1 || template.indexOf("{{custom_message}}") !== -1;
      }

      function selectedWhatsappNeedsMessage() {
        var option = selectedMessageTemplateOption();
        var mode = option ? option.getAttribute("data-template-mode") || "name_message_signature" : "name_message_signature";
        return mode === "name_message_signature" && !selectedTemplateUsesImportedDetail();
      }

      function hasImportedRecipients() {
        return importedPayload && Object.keys(importedPayload).length > 0;
      }

      function selectedTemplateUsesImportedDetail() {
        var option = selectedMessageTemplateOption();
        if (!option || !hasImportedRecipients()) {
          return false;
        }
        return String(option.value || "") === "scm_propietario_arriendo_consignado_v1";
      }

      function importedDetailPreview() {
        return "Canon: $1.850.000\nContrato: #700\nInmueble SIMI: 10578\nPeriodo: Agosto 2026";
      }

      function messageRequiredForCurrentSelection() {
        var emailChecked = !!panel.querySelector(
          '[data-admin-notif-channel][value="email"]:checked',
        );
        var smsChecked = !!panel.querySelector(
          '[data-admin-notif-channel][value="sms"]:checked',
        );
        var whatsappChecked = !!panel.querySelector(
          '[data-admin-notif-channel][value="whatsapp"]:checked',
        );
        return smsChecked || (emailChecked && selectedEmailNeedsMessage() && !selectedTemplateUsesImportedDetail()) || (whatsappChecked && selectedWhatsappNeedsMessage());
      }

      function updateMessageVisibility() {
        if (!messageFieldWrap) {
          return;
        }
        var shouldShow = messageRequiredForCurrentSelection();
        messageFieldWrap.hidden = !shouldShow;
        messageFieldWrap.classList.toggle("is-hidden", !shouldShow);
      }

      function renderWhatsappPreviewText() {
        var rawMessage = messageInput ? String(messageInput.value || "") : "";
        var name = "Nombre del destinatario";
        var template = "Hola {{1}}.\n\n{{2}}";
        var option = selectedMessageTemplateOption();
        var mode = option ? option.getAttribute("data-template-mode") || "name_message_signature" : "name_message_signature";
        if (option) {
          template = option.getAttribute("data-template-body") || template;
        }
        var sender = senderProfile();
        var signature = sender.signatureLine || "Funcionario - Control Servicios Inmobiliarios";
        if (mode === "name_signature") {
          return template
            .replace(/\{\{1\}\}/g, name)
            .replace(/\{\{2\}\}/g, signature)
            .replace(/\{\{3\}\}/g, previewMessage(rawMessage || "Mensaje escrito por el funcionario."));
        }
        var messagePreview = selectedTemplateUsesImportedDetail()
          ? importedDetailPreview()
          : previewMessage(rawMessage || "Mensaje escrito por el funcionario.");
        return template
          .replace(/\{\{1\}\}/g, name)
          .replace(/\{\{2\}\}/g, messagePreview)
          .replace(/\{\{3\}\}/g, signature);
      }

      function updatePreview() {
        if (!previewEl || !messageInput || previewEl.hidden) {
          return;
        }
        var channels = Array.prototype.slice.call(
          panel.querySelectorAll("[data-admin-notif-channel]:checked"),
        ).map(function (input) {
          return String(input.value || "");
        });
        if (channels.length === 0) {
          previewEl.innerHTML =
            '<strong>Vista previa</strong><p>Selecciona al menos un canal para ver el mensaje.</p>';
          return;
        }
        var rawMessage = messageInput ? String(messageInput.value || "") : "";
        var smsText = smsPrefix() + previewMessage(stripHtml(rawMessage));
        var smsClass = smsText.length > 160 ? " is-over" : "";
        var cards = channels.map(function (channel) {
          if (channel === "email") {
            var emailHtml = renderEmailPreviewHtml();
            return (
              '<article class="scm-admin-notif-preview-card is-email">' +
              "<h5>Email / HTML</h5>" +
              '<iframe class="scm-admin-notif-email-frame" sandbox srcdoc="' +
              escAttr(emailHtml) +
              '"></iframe>' +
              "</article>"
            );
          }
          if (channel === "sms") {
            return (
              '<article class="scm-admin-notif-preview-card is-sms' +
              smsClass +
              '">' +
              "<h5>SMS</h5>" +
              '<p class="scm-admin-notif-preview-text">' +
              escHtml(smsText || smsPrefix() + "Mensaje escrito por el funcionario.") +
              "</p>" +
              "<small>" +
              smsText.length +
              "/160 caracteres incluyendo la marca.</small>" +
              "</article>"
            );
          }
          return (
            '<article class="scm-admin-notif-preview-card is-whatsapp">' +
            "<h5>WhatsApp oficial</h5>" +
            '<p class="scm-admin-notif-preview-text">' +
            escHtml(renderWhatsappPreviewText()).replace(/\n/g, "<br>") +
            "</p>" +
            "</article>"
          );
        }).join("");
        previewEl.innerHTML = '<strong>Vista previa por canal</strong><div>' + cards + "</div>";
      }

      function updateVisibleChecks() {
        recipientsEl.querySelectorAll("[data-admin-notif-recipient]").forEach(function (input) {
          input.checked = selected.has(String(input.value || ""));
        });
      }

      function updateSmsCounter() {
        if (!smsCounter || !messageInput) {
          return;
        }
        var value = String(messageInput.value || "");
        var smsText = smsPrefix() + previewMessage(stripHtml(value));
        var smsChecked = !!panel.querySelector(
          '[data-admin-notif-channel][value="sms"]:checked',
        );
        smsCounter.hidden = !smsChecked;
        smsCounter.textContent = smsText.length + "/160 SMS con marca incluida";
        smsCounter.classList.toggle("is-over", smsChecked && smsText.length > 160);
      }

      function loadRecipients(page) {
        currentPage = page || 1;
        var fd = new FormData();
        fd.append("action", actionAdminNotificationsRecipients);
        fd.append("nonce", nonce);
        fd.append("type", currentType());
        fd.append("q", currentQuery());
        fd.append("contract_status", currentContractStatus());
        fd.append("inmueble_simi", currentInmuebleSimi());
        fd.append("contract_number", currentContractNumber());
        fd.append("page", String(currentPage));
        recipientsEl.innerHTML =
          '<div class="scm-admin-notif-empty"><strong>Cargando destinatarios...</strong><span>Un momento mientras actualizamos la lista.</span></div>';
        setLoading(true);
        return fetch(ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" })
          .then(function (response) {
            return response.json();
          })
          .then(function (json) {
            if (!json || !json.success) {
              throw new Error(
                (json && json.data && json.data.message) ||
                  "No se pudieron cargar los destinatarios.",
              );
            }
            var data = json.data || {};
            recipientsEl.innerHTML = data.html || "";
            if (paginationEl) {
              paginationEl.innerHTML = data.pagination || "";
            }
            if (totalEl) {
              totalEl.textContent = String(data.total || 0);
            }
            if (listTitle) {
              listTitle.textContent = data.type_label || typeSelect.options[typeSelect.selectedIndex].text || "";
            }
            updateVisibleChecks();
            syncContext();
          })
          .catch(function (err) {
            recipientsEl.innerHTML =
              '<div class="scm-admin-notif-empty is-error"><strong>No se pudo cargar.</strong><span>' +
              escHtml(err.message || "Error desconocido") +
              "</span></div>";
            showToast("error", err.message || "No se pudieron cargar los destinatarios.");
          })
          .finally(function () {
            setLoading(false);
          });
      }

      function importRecipientsFromFile() {
        if (!importForm || !importFileInput || !actionAdminNotificationsImport) {
          showToast("error", "La importacion no esta disponible.");
          return;
        }
        if (!supportsContractStatus(currentType())) {
          showToast("warning", "Este destinatario no se cruza por contrato o inmueble.");
          return;
        }
        if (!importFileInput.files || importFileInput.files.length === 0) {
          showToast("warning", "Selecciona un archivo Excel o CSV.");
          return;
        }
        var fd = new FormData(importForm);
        fd.set("action", actionAdminNotificationsImport);
        fd.set("nonce", nonce);
        fd.set("type", currentType());
        recipientsEl.innerHTML =
          '<div class="scm-admin-notif-empty"><strong>Importando archivo...</strong><span>Estamos cruzando contrato e inmueble SIMI.</span></div>';
        if (paginationEl) {
          paginationEl.innerHTML = "";
        }
        if (importResultEl) {
          importResultEl.textContent = "Importando y cruzando datos...";
          importResultEl.classList.remove("is-error", "is-success");
        }
        setLoading(true);
        fetch(ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" })
          .then(function (response) {
            return response.json();
          })
          .then(function (json) {
            if (!json || !json.success) {
              throw new Error(
                (json && json.data && json.data.message) ||
                  "No se pudo importar el archivo.",
              );
            }
            var data = json.data || {};
            importedPayload = data.payload || {};
            selected.clear();
            Object.keys(importedPayload).forEach(function (id) {
              selected.add(String(id));
            });
            if (allFiltered) {
              allFiltered.checked = false;
            }
            recipientsEl.innerHTML = data.html || "";
            if (paginationEl) {
              paginationEl.innerHTML =
                '<span class="scm-admin-notif-page-info">Importados seleccionados: ' +
                String(data.matched || 0) +
                "</span>";
            }
            if (totalEl) {
              totalEl.textContent = String(data.matched || 0);
            }
            if (listTitle && data.type_label) {
              listTitle.textContent = data.type_label + " importados";
            }
            if (importResultEl) {
              importResultEl.textContent = data.message || "Archivo importado.";
              importResultEl.classList.add((data.matched || 0) > 0 ? "is-success" : "is-error");
            }
            updateVisibleChecks();
            syncContext();
            showToast((data.matched || 0) > 0 ? "success" : "warning", data.message || "Archivo importado.");
          })
          .catch(function (err) {
            importedPayload = {};
            recipientsEl.innerHTML =
              '<div class="scm-admin-notif-empty is-error"><strong>No se pudo importar.</strong><span>' +
              escHtml(err.message || "Error desconocido") +
              "</span></div>";
            if (importResultEl) {
              importResultEl.textContent = err.message || "Error desconocido.";
              importResultEl.classList.add("is-error");
            }
            syncContext();
            showToast("error", err.message || "No se pudo importar el archivo.");
          })
          .finally(function () {
            setLoading(false);
          });
      }

      if (!panel.dataset.scmAdminNotificationsEvents) {
        panel.dataset.scmAdminNotificationsEvents = "1";

        panel.querySelectorAll("[data-admin-notif-open-channel]").forEach(function (btn) {
          btn.addEventListener("click", function () {
            openComposerForChannel(btn.getAttribute("data-admin-notif-open-channel") || "");
          });
        });
        if (closeComposerBtn) {
          closeComposerBtn.addEventListener("click", function () {
            closeComposer(false);
          });
        }
        if (closeConfirmAcceptBtn) {
          closeConfirmAcceptBtn.addEventListener("click", function () {
            performCloseComposer();
          });
        }
        if (closeConfirmCancelBtn) {
          closeConfirmCancelBtn.addEventListener("click", hideCloseConfirm);
        }
        if (closeConfirmModal) {
          closeConfirmModal.addEventListener("click", function (event) {
            var shouldCancel = event.target && event.target.closest
              ? !!event.target.closest("[data-admin-notif-confirm-cancel], .scm-admin-notif-confirm-backdrop")
              : false;
            if (shouldCancel) {
              hideCloseConfirm();
            }
          });
        }

        searchForm.addEventListener("submit", function (event) {
          event.preventDefault();
          resetImportState(false);
          selected.clear();
          if (allFiltered) {
            allFiltered.checked = false;
          }
          syncContext();
          loadRecipients(1);
        });

        panel.querySelector("[data-admin-notif-clear]")?.addEventListener("click", function () {
          resetImportState(true);
          if (queryInput) {
            queryInput.value = "";
          }
          if (contractStatusSelect) {
            contractStatusSelect.value = "";
          }
          if (inmuebleSimiInput) {
            inmuebleSimiInput.value = "";
          }
          if (contractNumberInput) {
            contractNumberInput.value = "";
          }
          selected.clear();
          if (allFiltered) {
            allFiltered.checked = false;
          }
          syncContext();
          loadRecipients(1);
        });

        typeSelect.addEventListener("change", function () {
          resetImportState(true);
          selected.clear();
          if (allFiltered) {
            allFiltered.checked = false;
          }
          syncContext();
          loadRecipients(1);
        });

        if (contractStatusSelect) {
          contractStatusSelect.addEventListener("change", function () {
            resetImportState(false);
            selected.clear();
            if (allFiltered) {
              allFiltered.checked = false;
            }
            syncContext();
            loadRecipients(1);
          });
        }
        [inmuebleSimiInput, contractNumberInput].forEach(function (input) {
          if (!input) {
            return;
          }
          input.addEventListener("input", function () {
            syncContext();
          });
        });

        panel.querySelectorAll("[data-admin-notif-type-shortcut]").forEach(function (btn) {
          btn.addEventListener("click", function () {
            var nextType = btn.getAttribute("data-admin-notif-type-shortcut") || "";
            if (!nextType || !typeSelect) {
              return;
            }
            typeSelect.value = nextType;
            selected.clear();
            if (allFiltered) {
              allFiltered.checked = false;
            }
            syncContext();
            loadRecipients(1);
          });
        });

        recipientsEl.addEventListener("change", function (event) {
          var input = event.target && event.target.closest
            ? event.target.closest("[data-admin-notif-recipient]")
            : null;
          if (!input) {
            return;
          }
          var value = String(input.value || "");
          if (input.checked) {
            selected.add(value);
          } else {
            selected.delete(value);
          }
          if (allFiltered && selected.size > 0) {
            allFiltered.checked = false;
          }
          syncContext();
        });

        if (selectVisibleBtn) {
          selectVisibleBtn.addEventListener("click", function () {
            var visible = Array.prototype.slice.call(
              recipientsEl.querySelectorAll("[data-admin-notif-recipient]"),
            );
            var shouldSelect = visible.some(function (input) {
              return !input.checked;
            });
            visible.forEach(function (input) {
              input.checked = shouldSelect;
              var value = String(input.value || "");
              if (shouldSelect) {
                selected.add(value);
              } else {
                selected.delete(value);
              }
            });
            if (allFiltered && selected.size > 0) {
              allFiltered.checked = false;
            }
            syncContext();
          });
        }

        if (sendFilteredBtn) {
          sendFilteredBtn.addEventListener("click", useAllFilteredAndOpen);
        }
        if (importForm) {
          importForm.addEventListener("submit", function (event) {
            event.preventDefault();
            importRecipientsFromFile();
          });
        }
        if (importClearBtn) {
          importClearBtn.addEventListener("click", function () {
            resetImportState(true);
            selected.clear();
            if (allFiltered) {
              allFiltered.checked = false;
            }
            syncContext();
            loadRecipients(1);
          });
        }

        if (paginationEl) {
          paginationEl.addEventListener("click", function (event) {
            var btn = event.target && event.target.closest
              ? event.target.closest("[data-admin-notif-page]")
              : null;
            if (!btn || btn.disabled) {
              return;
            }
            event.preventDefault();
            loadRecipients(parseInt(btn.getAttribute("data-admin-notif-page") || "1", 10));
          });
        }

        panel.querySelectorAll("[data-admin-notif-channel]").forEach(function (input) {
          input.addEventListener("change", function () {
            markComposerDirty();
            syncContext();
          });
        });
        if (emailTemplateSelect) {
          emailTemplateSelect.addEventListener("change", function () {
            var option = selectedEmailOption();
            if (messageInput && option) {
              messageInput.placeholder = option.getAttribute("data-template-full") === "1"
                ? "Esta plantilla ya trae un diseno HTML completo. Escribe solo si tambien enviaras SMS o WhatsApp."
                : option.getAttribute("data-message-only") === "1"
                ? "Escribe solo el mensaje que va dentro de la plantilla..."
                : "Edita el contenido de la plantilla...";
            }
            markComposerDirty();
            syncContext();
          });
        }
        panel.querySelector("[data-admin-notif-clear-message]")?.addEventListener("click", function () {
          if (messageInput) {
            messageInput.value = "";
            messageInput.focus();
          }
          markComposerDirty();
          updateSmsCounter();
          updatePreview();
        });
        panel.querySelector("[data-admin-notif-preview-toggle]")?.addEventListener("click", function (event) {
          if (!previewEl) {
            return;
          }
          previewEl.hidden = !previewEl.hidden;
          event.target.textContent = previewEl.hidden ? "Ver vista previa" : "Ocultar vista previa";
          updatePreview();
        });
        panel.querySelector("[data-admin-notif-copy-message]")?.addEventListener("click", function () {
          var value = messageInput ? String(messageInput.value || "") : "";
          if (value === "") {
            showToast("warning", "No hay mensaje para copiar.");
            return;
          }
          if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(value).then(function () {
              showToast("success", "Mensaje copiado.");
            }).catch(function () {
              showToast("warning", "No fue posible copiar automaticamente.");
            });
          } else {
            showToast("warning", "Tu navegador no permite copiar automaticamente.");
          }
        });
        if (whatsappTemplateSelect) {
          whatsappTemplateSelect.addEventListener("change", function () {
            subjectDirty = false;
            markComposerDirty();
            syncContext();
          });
        }
        if (messageInput) {
          messageInput.addEventListener("input", function () {
            markComposerDirty();
            updateSmsCounter();
            updatePreview();
          });
        }
        if (subjectInput) {
          subjectInput.addEventListener("input", function () {
            subjectDirty = true;
            markComposerDirty();
            updatePreview();
          });
        }
        if (allFiltered) {
          allFiltered.addEventListener("change", function () {
            if (allFiltered.checked) {
              selected.clear();
              updateVisibleChecks();
            }
            markComposerDirty();
            syncContext();
          });
        }

        sendForm.addEventListener("submit", function (event) {
          event.preventDefault();
          syncContext();
          var useAll = !!(allFiltered && allFiltered.checked);
          if (!useAll && selected.size === 0) {
            showToast("error", "Selecciona destinatarios o activa todos los filtrados.");
            return;
          }
          var fd = new FormData(sendForm);
          fd.set("action", actionAdminNotificationsSend);
          fd.set("nonce", nonce);
          fd.set("type", currentType());
          fd.set("q", currentQuery());
          fd.set("contract_status", currentContractStatus());
          fd.set("inmueble_simi", currentInmuebleSimi());
          fd.set("contract_number", currentContractNumber());
          fd.set("import_payload", JSON.stringify(importedPayload || {}));
          fd.set("all_filtered", useAll ? "1" : "0");
          if (!useAll) {
            selected.forEach(function (id) {
              fd.append("ids[]", id);
            });
          }
          setLoading(true);
          if (resultEl) {
            resultEl.textContent = "Encolando notificaciones...";
            resultEl.classList.remove("is-error");
          }
          fetch(ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" })
            .then(function (response) {
              return response.json();
            })
            .then(function (json) {
              if (!json || !json.success) {
                throw new Error(
                  (json && json.data && json.data.message) ||
                    "No se pudo encolar la notificacion.",
                );
              }
              var data = json.data || {};
              var msg = data.message || "Notificacion encolada.";
              if (resultEl) {
                resultEl.textContent = msg;
                resultEl.classList.remove("is-error");
              }
              composerDirty = false;
              showToast((data.queued || 0) > 0 ? "success" : "warning", msg);
            })
            .catch(function (err) {
              if (resultEl) {
                resultEl.textContent = err.message || "Error desconocido.";
                resultEl.classList.add("is-error");
              }
              showToast("error", err.message || "No se pudo encolar la notificacion.");
            })
            .finally(function () {
              setLoading(false);
            });
        });
      }

      syncContext();
      if (!panel.dataset.scmAdminNotificationsLoaded || forceReload) {
        panel.dataset.scmAdminNotificationsLoaded = "1";
        return loadRecipients(currentPage);
      }
      return Promise.resolve();
    }

    function bindDashboardPermissions() {
      var permConfig = runtime.dashboardPermissions || {};
      if (!permConfig.canManage) {
        return;
      }
      var openBtn = root.querySelector("#scm-open-permissions");
      var modal = root.querySelector("#scm-permissions-modal");
      var closeBtn = root.querySelector("#scm-close-permissions");
      var form = root.querySelector("#scm-permissions-form");
      var msg = root.querySelector("#scm-permissions-msg");
      if (!openBtn || !modal || !form) {
        return;
      }

      function openModal() {
        modal.classList.add("open");
        modal.setAttribute("aria-hidden", "false");
        refreshCardState(form);
      }
      function closeModal() {
        modal.classList.remove("open");
        modal.setAttribute("aria-hidden", "true");
      }
      function collectPermissions() {
        var permissions = {};
        form
          .querySelectorAll('input[type="checkbox"][name^="permissions["]')
          .forEach(function (input) {
            var match = input.name.match(/^permissions\[([^\]]+)\]/);
            var cargo = match ? match[1] : "";
            if (!cargo) return;
            if (!permissions[cargo]) permissions[cargo] = [];
            if (input.checked) permissions[cargo].push(input.value);
          });
        return permissions;
      }
      function setMessage(text, isError) {
        if (!msg) return;
        msg.textContent = text || "";
        msg.classList.toggle("error", !!isError);
      }
      function refreshCardState(scope) {
        var target = scope || form;
        target.querySelectorAll(".scm-permissions-check").forEach(function (label) {
          var input = label.querySelector('input[type="checkbox"]');
          label.classList.toggle("is-checked", !!(input && input.checked));
        });
        var cards = [];
        if (target.classList && target.classList.contains("scm-permission-card")) {
          cards.push(target);
        }
        target.querySelectorAll(".scm-permission-card").forEach(function (card) {
          cards.push(card);
        });
        cards.forEach(function (card) {
          var checks = Array.prototype.slice.call(
            card.querySelectorAll('.scm-permissions-check input[type="checkbox"]')
          );
          var allChecked = checks.length > 0 && checks.every(function (input) {
            return input.checked;
          });
          var btn = card.querySelector("[data-scm-perm-all]");
          if (btn) {
            btn.textContent = allChecked ? "Quitar todo" : "Todo";
          }
        });
      }

      openBtn.addEventListener("click", openModal);
      if (closeBtn) closeBtn.addEventListener("click", closeModal);
      modal.addEventListener("click", function (event) {
        if (event.target === modal) closeModal();
      });
      form.addEventListener("change", function (event) {
        var input = event.target;
        if (input && input.matches && input.matches('.scm-permissions-check input[type="checkbox"]')) {
          refreshCardState(input.closest(".scm-permission-card") || form);
        }
      });
      form.addEventListener("click", function (event) {
        var btn = event.target && event.target.closest
          ? event.target.closest("[data-scm-perm-all]")
          : null;
        if (!btn) {
          return;
        }
        var card = btn.closest(".scm-permission-card");
        if (!card) {
          return;
        }
        var checks = Array.prototype.slice.call(
          card.querySelectorAll('.scm-permissions-check input[type="checkbox"]')
        );
        var shouldCheck = checks.some(function (input) {
          return !input.checked;
        });
        checks.forEach(function (input) {
          input.checked = shouldCheck;
        });
        btn.textContent = shouldCheck ? "Quitar todo" : "Todo";
        refreshCardState(card);
      });
      form.addEventListener("submit", function (event) {
        event.preventDefault();
        if (!ajaxUrl || !actionDashboardPermissionsSave) {
          setMessage("No esta disponible la accion de guardado.", true);
          return;
        }
        var submitBtn = form.querySelector('button[type="submit"]');
        if (submitBtn) submitBtn.disabled = true;
        setMessage("Guardando permisos...", false);
        var fd = new FormData();
        fd.append("action", actionDashboardPermissionsSave);
        fd.append("nonce", nonce);
        fd.append("permissions", JSON.stringify(collectPermissions()));
        fetch(ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" })
          .then(function (r) {
            return r.json();
          })
          .then(function (json) {
            if (!json || !json.success) {
              throw new Error(
                (json && json.data && json.data.message) ||
                  "No se pudieron guardar los permisos.",
              );
            }
            setMessage(
              (json.data && json.data.message) || "Permisos guardados.",
              false,
            );
            showToast("success", "Permisos de pestañas guardados.");
          })
          .catch(function (err) {
            setMessage(err && err.message ? err.message : "Error al guardar.", true);
            showToast("error", err && err.message ? err.message : "Error al guardar.");
          })
          .finally(function () {
            if (submitBtn) submitBtn.disabled = false;
        });
      });
    }

    bindDashboardPermissions();

    function bindPublicPqrSettingsShortcut() {
      var openBtn = root.querySelector("#scm-open-pqr-settings");
      var modal = root.querySelector("#scm-pqr-settings-modal");
      if (!openBtn || !modal) {
        return;
      }
      var closeBtn = modal.querySelector("#scm-close-pqr-settings");

      function initSelects() {
        if (!(window.jQuery && window.jQuery.fn && window.jQuery.fn.select2)) {
          return;
        }
        var $ = window.jQuery;
        modal.querySelectorAll("select.scm-select").forEach(function (selectEl) {
          var $select = $(selectEl);
          if ($select.data("select2")) {
            return;
          }
          $select.select2({
            width: "100%",
            closeOnSelect: !selectEl.multiple,
            dropdownParent: $(modal),
            placeholder: selectEl.multiple ? "Buscar y seleccionar..." : "Seleccionar...",
            allowClear: !selectEl.multiple,
          });
        });
      }

      function openModal() {
        modal.classList.add("open");
        modal.setAttribute("aria-hidden", "false");
        initSelects();
      }

      function closeModal() {
        modal.classList.remove("open");
        modal.setAttribute("aria-hidden", "true");
      }

      function setMessage(form, text, isError) {
        var msg = form.querySelector(
          ".scm-public-pqr-corresponsable-msg, .scm-notif-responsable-msg"
        );
        if (!msg) {
          return;
        }
        msg.textContent = text || "";
        msg.classList.toggle("error", !!isError);
      }

      openBtn.addEventListener("click", openModal);
      if (closeBtn) {
        closeBtn.addEventListener("click", closeModal);
      }
      modal.addEventListener("click", function (event) {
        if (event.target === modal) {
          closeModal();
        }
      });

      modal.addEventListener("submit", function (event) {
        var form = event.target;
        if (!form || !form.classList || !form.classList.contains("scm-dashboard-pqr-config-form")) {
          return;
        }
        event.preventDefault();
        var isCorresponsable = form.classList.contains("scm-public-pqr-corresponsable-form");
        var action = isCorresponsable
          ? actions.guardar_corresponsable_pqr_publico || "scm_guardar_corresponsable_pqr_publico"
          : actions.notif_responsable_pqr || "scm_guardar_notif_responsable_pqr";
        var btn = form.querySelector('button[type="submit"]');
        if (btn) btn.disabled = true;
        setMessage(form, "Guardando...", false);

        var fd = new FormData(form);
        fd.append("action", action);
        fd.append("nonce", nonce);

        fetch(ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" })
          .then(function (r) {
            return r.json();
          })
          .then(function (json) {
            if (!json || !json.success) {
              throw new Error(
                (json && json.data && json.data.message) ||
                  (isCorresponsable
                    ? "No se pudo guardar el corresponsable."
                    : "No se pudo guardar la notificacion.")
              );
            }
            setMessage(form, (json.data && json.data.message) || "Configuracion guardada.", false);
            showToast("success", "Configuracion guardada.");
          })
          .catch(function (err) {
            setMessage(form, err && err.message ? err.message : "No se pudo guardar.", true);
            showToast("error", err && err.message ? err.message : "No se pudo guardar.");
          })
          .finally(function () {
            if (btn) btn.disabled = false;
          });
      });
    }

    bindPublicPqrSettingsShortcut();

    function ticketAdminDatalist(id, values) {
      return (
        '<datalist id="' +
        escHtml(id) +
        '">' +
        values
          .map(function (value) {
            return '<option value="' + escHtml(value) + '"></option>';
          })
          .join("") +
        "</datalist>"
      );
    }

    function ticketAdminSelectOptions(values, selected, placeholder) {
      selected = String(selected || "");
      var html = placeholder
        ? '<option value="">' + escHtml(placeholder) + "</option>"
        : "";
      values.forEach(function (value) {
        html +=
          '<option value="' +
          escHtml(value) +
          '"' +
          (value === selected ? " selected" : "") +
          ">" +
          escHtml(value) +
          "</option>";
      });
      return html;
    }

    function adminTicketEmployeeOptions(selectedId) {
      var funcionarios =
        runtime && Array.isArray(runtime.funcionarios)
          ? runtime.funcionarios
          : [];
      var html = '<option value="">Seleccionar responsable</option>';
      funcionarios.forEach(function (func) {
        var id = String((func && func.id) || "").trim();
        var label = String((func && func.label) || id).trim();
        if (!id) return;
        html +=
          '<option value="' +
          escHtml(id) +
          '"' +
          (id === selectedId ? " selected" : "") +
          ">" +
          escHtml(label) +
          "</option>";
      });
      return html;
    }

    function ensureAdminTicketModal() {
      var modal = root.querySelector("#scm-admin-ticket-modal");
      if (modal) {
        return modal;
      }
      modal = document.createElement("div");
      modal.id = "scm-admin-ticket-modal";
      modal.className = "scm-admin-ticket-modal";
      modal.setAttribute("aria-hidden", "true");
      modal.innerHTML =
        '<div class="scm-admin-ticket-dialog" role="dialog" aria-modal="true" aria-labelledby="scm-admin-ticket-title">' +
        '<div class="scm-case-submodal-head">' +
        '<div><h4 class="scm-case-submodal-title" id="scm-admin-ticket-title">Crear tarea</h4><p class="scm-case-submodal-meta">Tarea administrativa desde contrato</p></div>' +
        '<button type="button" class="scm-case-submodal-close" data-admin-ticket-close aria-label="Cerrar">&times;</button>' +
        "</div>" +
        '<div class="scm-admin-ticket-body"></div>' +
        "</div>";
      root.appendChild(modal);
      modal.addEventListener("click", function (e) {
        if (e.target.closest("[data-admin-ticket-close]")) {
          closeAdminTicketModal();
        } else if (e.target === modal) {
          e.preventDefault();
        }
      });
      return modal;
    }

    function closeAdminTicketModal() {
      var modal = root.querySelector("#scm-admin-ticket-modal");
      if (!modal) return;
      modal.classList.remove("open");
      modal.setAttribute("aria-hidden", "true");
      document.body.classList.remove("scm-modal-open");
    }

    function contractDataset(btn, key) {
      return String((btn && btn.dataset && btn.dataset[key]) || "").trim();
    }

    function openAdminTicketModal(btn) {
      if (!btn) return;
      if (!actionCrearTicketAdministrativo) {
        showToast("error", "Accion de crear tarea no configurada.");
        return;
      }
      var mode = contractDataset(btn, "ticketMode") || "administrativo";
      var isPreventiva = mode === "preventiva";
      var modal = ensureAdminTicketModal();
      var title = modal.querySelector(".scm-case-submodal-title");
      var meta = modal.querySelector(".scm-case-submodal-meta");
      var body = modal.querySelector(".scm-admin-ticket-body");
      var contractCode = contractDataset(btn, "contractCode");
      var inmueble = contractDataset(btn, "inmueble");
      var direccion = contractDataset(btn, "direccion");
      var defaultEmpleado = contractDataset(btn, "defaultEmpleadoId");
      var defaultTema = isPreventiva ? "Revision preventiva" : "";
      var defaultDepartamento = isPreventiva ? "Servicio al arrendatario" : "";
      var defaultPrioridad = isPreventiva ? "Prioridad urgente" : "";
      var defaultAsunto = isPreventiva ? "REVISION PREVENTIVA" : "";
      var defaultDescripcion = isPreventiva
        ? "Se crea esta tarea para coordinar y documentar la revision preventiva anual del inmueble conforme a la fecha de inicio del contrato de arrendamiento."
        : "";
      var evidenceFields = isPreventiva
        ? ""
        : '<label class="scm-seg-field"><span>Imagenes / evidencias</span><input type="file" name="imagen[]" accept="image/jpeg,image/png,image/gif,image/webp,image/bmp,image/heic,image/heif,image/tiff" multiple></label>' +
          renderPasteEvidenceBox("imagen[]") +
          renderTicketDocumentFields();

      if (title) {
        title.textContent = contractDataset(btn, "ticketTitle") || "Crear tarea";
      }
      if (meta) {
        meta.textContent =
          "Contrato " +
          (contractCode || contractDataset(btn, "contractPk") || "-") +
          (inmueble ? " | Inmueble " + inmueble : "");
      }
      if (!body) return;

      var deptOptions = [
        "Servicio al cliente",
        "Servicio al propietario",
        "Servicio al arrendatario",
        "Servicio a la copropiedad",
      ];
      var topicOptions = [
        "Mantenimiento",
        "Revision preventiva",
        "Entrega de inmuebles",
        "Recibo de inmuebles",
        "Procesos juridicos",
        "Solicitud contractual",
        "Solicitud de servicios publicos",
        "Retencion de contrato",
        "Otros servicios",
        "Contable y tributaria",
        "Certificaciones tributarias",
      ];
      var priorityOptions = [
        "Prioridad urgente",
        "Prioridad alta",
        "Prioridad media",
        "Prioridad baja",
      ];
      var solicitanteField = isPreventiva
        ? '<input type="hidden" name="solicitante_tipo" value="arrendatario">' +
          '<div class="scm-admin-ticket-fixed"><span>Solicitante</span><strong>Arrendatario</strong></div>'
        : '<label class="scm-seg-field"><span>Solicitante</span><select name="solicitante_tipo"><option value="arrendatario">Arrendatario</option><option value="propietario" selected>Propietario</option></select></label>';

      function adminTicketHiddenField(name, value) {
        return (
          '<input type="hidden" name="' +
          escHtml(name) +
          '" value="' +
          escHtml(value) +
          '">'
        );
      }

      function adminTicketHiddenFields(fields) {
        return fields
          .map(function (field) {
            return adminTicketHiddenField(field[0], field[1]);
          })
          .join("");
      }

      function adminTicketPreviewItem(label, value) {
        return (
          '<div class="scm-admin-ticket-preview-item"><span>' +
          escHtml(label) +
          "</span><strong>" +
          escHtml(value || "-") +
          "</strong></div>"
        );
      }

      var commonTicketHiddenFields = adminTicketHiddenFields([
        ["ticket_mode", mode],
        ["contract_pk", contractDataset(btn, "contractPk")],
        ["id_contrato", contractDataset(btn, "contractPk")],
        ["id_inmueble", contractDataset(btn, "idInmueble")],
        ["id_arrendatario", contractDataset(btn, "idArrendatario")],
        ["id_propietario", contractDataset(btn, "idPropietario")],
        ["id_sucursal", contractDataset(btn, "idSucursal")],
        ["id_inventario", contractDataset(btn, "idInventario")],
        ["fecha_final_contrato", contractDataset(btn, "fechaFinalContrato")],
      ]);

      if (isPreventiva) {
        body.innerHTML =
          '<form class="scm-admin-ticket-form scm-admin-ticket-form--preview" method="post" enctype="multipart/form-data" autocomplete="off">' +
          commonTicketHiddenFields +
          adminTicketHiddenFields([
            ["solicitante_tipo", "arrendatario"],
            ["prioridad", defaultPrioridad],
            ["departamento", defaultDepartamento],
            ["tema_ayuda", defaultTema],
            ["contrato", contractCode],
            ["inmueble", inmueble],
            ["direccion", direccion],
            ["barrio", contractDataset(btn, "barrio")],
            ["registro_fotografico", contractDataset(btn, "registroFotografico")],
            ["propietario", contractDataset(btn, "propietario")],
            ["correo_propietario", contractDataset(btn, "correoPropietario")],
            ["celular_propietario", contractDataset(btn, "celularPropietario")],
            ["arrendatario", contractDataset(btn, "arrendatario")],
            ["correo_arrendatario", contractDataset(btn, "correoArrendatario")],
            ["celular_arrendatario", contractDataset(btn, "celularArrendatario")],
            ["asunto", defaultAsunto],
            ["descripcion", defaultDescripcion],
          ]) +
          '<div class="scm-admin-ticket-summary scm-admin-ticket-summary--locked">' +
          '<span><b>Contrato:</b> ' +
          escHtml(contractCode || "-") +
          "</span>" +
          '<span><b>Inmueble:</b> ' +
          escHtml(inmueble || "-") +
          "</span>" +
          '<span><b>Direccion:</b> ' +
          escHtml(direccion || "-") +
          "</span>" +
          "</div>" +
          '<section class="scm-admin-ticket-section scm-admin-ticket-section--locked">' +
          '<h5 class="scm-admin-ticket-section-title">Datos fijos de la preventiva</h5>' +
          '<p class="scm-admin-ticket-preview-note">Estos datos se generan automaticamente para revision preventiva y no se pueden modificar desde este apartado.</p>' +
          '<div class="scm-admin-ticket-preview-grid">' +
          adminTicketPreviewItem("Prioridad", defaultPrioridad) +
          adminTicketPreviewItem("Departamento", defaultDepartamento) +
          adminTicketPreviewItem("Tema de ayuda", defaultTema) +
          adminTicketPreviewItem("Solicitante", "Arrendatario") +
          adminTicketPreviewItem("Contrato", contractCode) +
          adminTicketPreviewItem("Inmueble", inmueble) +
          adminTicketPreviewItem("Direccion", direccion) +
          adminTicketPreviewItem("Barrio", contractDataset(btn, "barrio")) +
          adminTicketPreviewItem("Propietario", contractDataset(btn, "propietario")) +
          adminTicketPreviewItem("Arrendatario", contractDataset(btn, "arrendatario")) +
          adminTicketPreviewItem("Correo propietario", contractDataset(btn, "correoPropietario")) +
          adminTicketPreviewItem("Correo arrendatario", contractDataset(btn, "correoArrendatario")) +
          "</div>" +
          "</section>" +
          '<section class="scm-admin-ticket-section">' +
          '<h5 class="scm-admin-ticket-section-title">Responsable</h5>' +
          '<div class="scm-admin-ticket-responsible-row">' +
          '<label class="scm-seg-field"><span>Funcionario responsable</span><select name="id_empleado" required>' +
          adminTicketEmployeeOptions(defaultEmpleado) +
          "</select></label>" +
          "</div>" +
          "</section>" +
          renderNotifyTargets(["solicitante"], ["arrendatario", "empleado"]) +
          '<div class="scm-seg-actions"><button type="submit" class="scm-btn-primary">Crear tarea</button><span class="scm-seg-msg" aria-live="polite"></span></div>' +
          "</form>";
      } else {
      body.innerHTML =
        '<form class="scm-admin-ticket-form" method="post" enctype="multipart/form-data" autocomplete="off">' +
        '<input type="hidden" name="ticket_mode" value="' +
        escHtml(mode) +
        '">' +
        '<input type="hidden" name="contract_pk" value="' +
        escHtml(contractDataset(btn, "contractPk")) +
        '">' +
        '<input type="hidden" name="id_contrato" value="' +
        escHtml(contractDataset(btn, "contractPk")) +
        '">' +
        '<input type="hidden" name="id_inmueble" value="' +
        escHtml(contractDataset(btn, "idInmueble")) +
        '">' +
        '<input type="hidden" name="id_arrendatario" value="' +
        escHtml(contractDataset(btn, "idArrendatario")) +
        '">' +
        '<input type="hidden" name="id_propietario" value="' +
        escHtml(contractDataset(btn, "idPropietario")) +
        '">' +
        '<input type="hidden" name="id_sucursal" value="' +
        escHtml(contractDataset(btn, "idSucursal")) +
        '">' +
        '<input type="hidden" name="id_inventario" value="' +
        escHtml(contractDataset(btn, "idInventario")) +
        '">' +
        '<input type="hidden" name="fecha_final_contrato" value="' +
        escHtml(contractDataset(btn, "fechaFinalContrato")) +
        '">' +
        '<div class="scm-admin-ticket-summary">' +
        '<span><b>Contrato:</b> ' +
        escHtml(contractCode || "-") +
        "</span>" +
        '<span><b>Inmueble:</b> ' +
        escHtml(inmueble || "-") +
        "</span>" +
        '<span><b>Direccion:</b> ' +
        escHtml(direccion || "-") +
        "</span>" +
        "</div>" +
        '<section class="scm-admin-ticket-section">' +
        '<h5 class="scm-admin-ticket-section-title">Informacion de la tarea</h5>' +
        '<div class="scm-admin-ticket-grid">' +
        '<label class="scm-seg-field"><span>Responsable</span><select name="id_empleado" required>' +
        adminTicketEmployeeOptions(defaultEmpleado) +
        "</select></label>" +
        '<label class="scm-seg-field"><span>Prioridad</span><select name="prioridad" required>' +
        ticketAdminSelectOptions(priorityOptions, defaultPrioridad, "Selecciona prioridad") +
        "</select></label>" +
        '<label class="scm-seg-field"><span>Departamento</span><select name="departamento" required>' +
        ticketAdminSelectOptions(deptOptions, defaultDepartamento, "Selecciona departamento") +
        "</select></label>" +
        '<label class="scm-seg-field"><span>Tema de ayuda</span><select name="tema_ayuda" required>' +
        ticketAdminSelectOptions(topicOptions, defaultTema, "Selecciona tema") +
        "</select></label>" +
        solicitanteField +
        "</div>" +
        "</section>" +
        '<section class="scm-admin-ticket-section">' +
        '<h5 class="scm-admin-ticket-section-title">Inmueble y contrato</h5>' +
        '<div class="scm-admin-ticket-grid">' +
        '<label class="scm-seg-field"><span>Contrato</span><input name="contrato" value="' +
        escHtml(contractCode) +
        '"></label>' +
        '<label class="scm-seg-field"><span>Inmueble</span><input name="inmueble" value="' +
        escHtml(inmueble) +
        '"></label>' +
        '<label class="scm-seg-field"><span>Direccion</span><input name="direccion" value="' +
        escHtml(direccion) +
        '"></label>' +
        '<label class="scm-seg-field"><span>Barrio</span><input name="barrio" value="' +
        escHtml(contractDataset(btn, "barrio")) +
        '"></label>' +
        '<label class="scm-seg-field"><span>Registro fotografico</span><input name="registro_fotografico" value="' +
        escHtml(contractDataset(btn, "registroFotografico")) +
        '"></label>' +
        "</div>" +
        "</section>" +
        '<section class="scm-admin-ticket-section">' +
        '<h5 class="scm-admin-ticket-section-title">Propietario</h5>' +
        '<div class="scm-admin-ticket-grid scm-admin-ticket-grid--contact">' +
        '<label class="scm-seg-field"><span>Propietario</span><input name="propietario" value="' +
        escHtml(contractDataset(btn, "propietario")) +
        '"></label>' +
        '<label class="scm-seg-field"><span>Correo propietario</span><input name="correo_propietario" type="email" value="' +
        escHtml(contractDataset(btn, "correoPropietario")) +
        '"></label>' +
        '<label class="scm-seg-field"><span>Celular propietario</span><input name="celular_propietario" value="' +
        escHtml(contractDataset(btn, "celularPropietario")) +
        '"></label>' +
        "</div>" +
        "</section>" +
        '<section class="scm-admin-ticket-section">' +
        '<h5 class="scm-admin-ticket-section-title">Arrendatario</h5>' +
        '<div class="scm-admin-ticket-grid scm-admin-ticket-grid--contact">' +
        '<label class="scm-seg-field"><span>Arrendatario</span><input name="arrendatario" value="' +
        escHtml(contractDataset(btn, "arrendatario")) +
        '"></label>' +
        '<label class="scm-seg-field"><span>Correo arrendatario</span><input name="correo_arrendatario" type="email" value="' +
        escHtml(contractDataset(btn, "correoArrendatario")) +
        '"></label>' +
        '<label class="scm-seg-field"><span>Celular arrendatario</span><input name="celular_arrendatario" value="' +
        escHtml(contractDataset(btn, "celularArrendatario")) +
        '"></label>' +
        "</div>" +
        "</section>" +
        '<label class="scm-seg-field"><span>Asunto</span><input name="asunto" required value="' +
        escHtml(defaultAsunto) +
        '"></label>' +
        '<label class="scm-seg-field"><span>Descripcion</span><textarea name="descripcion" rows="6" required>' +
        escHtml(defaultDescripcion) +
        "</textarea></label>" +
        evidenceFields +
        renderNotifyTargets(
          isPreventiva ? ["solicitante"] : [],
          isPreventiva ? ["arrendatario", "empleado"] : null
        ) +
        '<div class="scm-seg-actions"><button type="submit" class="scm-btn-primary">Crear tarea</button><span class="scm-seg-msg" aria-live="polite"></span></div>' +
        "</form>";
      }

      modal.classList.add("open");
      modal.setAttribute("aria-hidden", "false");
      document.body.classList.add("scm-modal-open");
      var firstInput = body.querySelector('select[name="id_empleado"]');
      if (firstInput && firstInput.focus) {
        firstInput.focus();
      }
    }

    function closeCaseSubmodalForNode(node) {
      var modal = node && node.closest ? node.closest(".scm-case-modal") : null;
      if (!modal) {
        modal = root.querySelector("#scm-case-modal.open");
      }
      if (modal) {
        var sub = modal.querySelector(".scm-case-submodal.open");
        if (sub) {
          sub.classList.remove("open");
          sub.setAttribute("aria-hidden", "true");
        }
      }
      var standalone =
        node && node.closest
          ? node.closest(".scm-standalone-detail-modal")
          : root.querySelector(".scm-standalone-detail-modal.open");
      if (standalone) {
        standalone.classList.remove("open");
        standalone.setAttribute("aria-hidden", "true");
        document.body.classList.remove("scm-modal-open");
      }
    }

    function cssAttrValue(value) {
      value = String(value || "");
      if (window.CSS && typeof window.CSS.escape === "function") {
        return window.CSS.escape(value);
      }
      return value.replace(/\\/g, "\\\\").replace(/"/g, '\\"');
    }

    function reopenCaseFromUpdatedCard(ticketPk) {
      ticketPk = String(ticketPk || "").trim();
      if (!ticketPk) {
        return false;
      }
      var modal = root.querySelector("#scm-case-modal.open");
      if (!modal) {
        return false;
      }
      var btn = root.querySelector(
        '.scm-btn-case[data-ticket-pk="' + cssAttrValue(ticketPk) + '"]',
      );
      if (btn) {
        window.scmOpenCase(btn);
        return true;
      }
      closeCaseModal(modal);
      showToast(
        "success",
        "Cambios guardados. El caso ya no aparece en el filtro actual.",
      );
      return false;
    }

    function refreshCaseAfterSave(ticketPk, fromNode) {
      closeCaseSubmodalForNode(fromNode);
      var openModal = root.querySelector("#scm-case-modal.open");
      if (
        openModal &&
        openModal.dataset &&
        openModal.dataset.caseKind === "public-pqr"
      ) {
        closeCaseModal(openModal);
        refreshActiveTab();
        return;
      }
      var refreshed = refreshActiveTab();
      if (!refreshed || typeof refreshed.then !== "function") {
        reopenCaseFromUpdatedCard(ticketPk);
        return;
      }
      refreshed.then(function () {
        reopenCaseFromUpdatedCard(ticketPk);
      }).catch(function () {
        reopenCaseFromUpdatedCard(ticketPk);
      });
    }

    function finishActivateTicket(ticketPk, triggerNode, caseBtn) {
      var isPublicPqr = (caseBtn && caseBtn.dataset && caseBtn.dataset.caseKind === "public-pqr");
      var openModal = root.querySelector("#scm-case-modal.open");
      if (openModal) {
        closeCaseModal(openModal);
      }
      return refreshActiveTab().then(function () {
        showToast("success", isPublicPqr ? "Solicitud activada." : "Tarea activada.");
        if (triggerNode && triggerNode.focus) {
          triggerNode.focus();
        }
      });
    }

    function submitActivateTicket(caseBtn, motivo, triggerNode) {
      var ticketPk = String(caseBtn && caseBtn.dataset.ticketPk ? caseBtn.dataset.ticketPk : "").trim();
      if (!ticketPk) {
        showToast("error", "No se encontro la tarea.");
        return Promise.resolve();
      }
      if (!actionActivateTicket) {
        showToast("error", "Accion de activacion no configurada.");
        return Promise.resolve();
      }

      var fd = new FormData();
      fd.append("action", actionActivateTicket);
      fd.append("nonce", nonce);
      fd.append("ticket_pk", ticketPk);
      fd.append("motivo", motivo);

      if (triggerNode) {
        triggerNode.disabled = true;
      }
      return fetch(ajaxUrl, {
        method: "POST",
        body: fd,
        credentials: "same-origin",
      })
        .then(function (r) {
          return r.json();
        })
        .then(function (json) {
          if (!json || !json.success) {
            throw new Error(
              (json && json.data && json.data.message) ||
                "No se pudo activar la tarea.",
            );
          }
          return finishActivateTicket(ticketPk, triggerNode, caseBtn);
        })
        .catch(function (err) {
          showToast("error", err.message || "No se pudo activar la tarea.");
        })
        .finally(function () {
          if (triggerNode) {
            triggerNode.disabled = false;
          }
        });
    }

    function openActivateTicketPrompt(caseBtn, triggerNode) {
      if (!caseBtn) {
        showToast("error", "No se encontro la tarea.");
        return;
      }
      var isPublicPqr = (caseBtn.dataset.caseKind || "") === "public-pqr";
      if (window.Swal && typeof window.Swal.fire === "function") {
        window.Swal.fire({
          title: isPublicPqr ? "Activar solicitud" : "Activar tarea",
          input: "textarea",
          inputLabel: "Mensaje de activacion",
          inputPlaceholder: isPublicPqr
            ? "Escribe el mensaje o motivo para activar la solicitud"
            : "Escribe el mensaje o motivo para activar la tarea",
          inputAttributes: { "aria-label": "Mensaje de activacion" },
          showCancelButton: true,
          allowOutsideClick: false,
          allowEscapeKey: false,
          confirmButtonText: "Activar",
          cancelButtonText: "Cancelar",
          confirmButtonColor: "#1f4f99",
          inputValidator: function (value) {
            return String(value || "").trim()
              ? undefined
              : "El mensaje es obligatorio.";
          },
        }).then(function (result) {
          if (!result || !result.isConfirmed) {
            return;
          }
          submitActivateTicket(
            caseBtn,
            String(result.value || "").trim(),
            triggerNode,
          );
        });
        return;
      }

      var motivo = window.prompt("Mensaje para activar la tarea:");
      if (motivo === null) {
        return;
      }
      motivo = String(motivo || "").trim();
      if (!motivo) {
        showToast("error", "El mensaje es obligatorio.");
        return;
      }
      submitActivateTicket(caseBtn, motivo, triggerNode);
    }

    function refreshActiveTab() {
      var activePanel = root.querySelector(".scm-tab-panel.active");
      var panelId = activePanel ? activePanel.id : "";
      var activeKey = panelId.replace("scm-panel-", "");
      if (activeKey === "mis-tickets") {
        activeKey = "mis_tickets";
      } else if (activeKey === "cotizaciones-mantenimiento") {
        activeKey = "cotizaciones_mantenimiento";
      } else if (activeKey === "preventivas-pendientes") {
        activeKey = "preventiva";
      } else if (activeKey === "servicios-publicos-pendientes") {
        activeKey = "servicios_publicos_pendientes";
      } else if (activeKey === "actividades-administrativas" && activePanel) {
        var activeAdministrativePanel = activePanel.querySelector(
          ".scm-admin-activity-panel.active",
        );
        activeKey = administrativeActivityKeyFromPanelId(
          activeAdministrativePanel ? activeAdministrativePanel.id : "",
        );
      }
      if (activeKey === "mant" && form) {
        return doFetch(new FormData(form));
      } else if (activeKey === "calendario_actividades") {
        initCalendarPanel();
        var calendarRefresh = root.querySelector(
          "#scm-panel-calendario-actividades [data-scm-calendar-refresh]",
        );
        if (calendarRefresh) {
          calendarRefresh.click();
        }
        return Promise.resolve();
      } else if (tabFetchers[activeKey]) {
        return tabFetchers[activeKey].fetchTab(
          new FormData(tabFetchers[activeKey].form),
        );
      } else if (activeKey === "abiertos" && activePanel) {
        var openPanel = activePanel.querySelector(
          ".scm-open-topic-panel.active",
        );
        var openKey = openPanel
          ? openPanel.getAttribute("data-open-topic") || ""
          : "";
        if (openKey === "mant" && form) {
          return doFetch(new FormData(form));
        }
        if (openKey && tabFetchers[openKey]) {
          return tabFetchers[openKey].fetchTab(
            new FormData(tabFetchers[openKey].form),
          );
        }
      } else if (
        (activeKey === "postergados" || activeKey === "cerrados") &&
        activePanel
      ) {
        var statusPanel = activePanel.querySelector(
          ".scm-status-topic-panel.active",
        );
        var statusKey = statusPanel
          ? statusPanel.getAttribute("data-status-key") || ""
          : "";
        if (statusKey && tabFetchers[statusKey]) {
          return tabFetchers[statusKey].fetchTab(
            new FormData(tabFetchers[statusKey].form),
          );
        }
      } else if (activeKey === "pqr-publico" && activePanel) {
        var publicPqrForm = activePanel.querySelector(
          "form.scm-public-pqr-filter-form",
        );
        if (publicPqrForm) {
          publicPqrForm.dispatchEvent(
            new Event("submit", { bubbles: true, cancelable: true }),
          );
        }
      }
      return Promise.resolve();
    }

    root.addEventListener("scm:refresh-active-tab", function () {
      refreshActiveTab();
    });

    root.addEventListener("scm:case-action-saved", function (event) {
      var detail = event && event.detail ? event.detail : {};
      refreshCaseAfterSave(detail.ticketPk || "", detail.fromNode || root);
    });

    function administrativeActivityKeyFromPanelId(panelId) {
      if (panelId === "scm-panel-cotizaciones-mantenimiento") {
        return "cotizaciones_mantenimiento";
      }
      if (panelId === "scm-panel-calendario-actividades") {
        return "calendario_actividades";
      }
      if (panelId === "scm-panel-admin-notificaciones") {
        return "notificaciones";
      }
      if (panelId === "scm-panel-preventivas-pendientes") {
        return "preventivas_pendientes";
      }
      if (panelId === "scm-panel-servicios-publicos-pendientes") {
        return "servicios_publicos_pendientes";
      }
      if (panelId === "scm-panel-reportes-administrativos-pendientes") {
        return "reportes_administrativos_pendientes";
      }
      return "";
    }

    function bogotaTodayDate() {
      try {
        var formatter = new Intl.DateTimeFormat("en-CA", {
          timeZone: "America/Bogota",
          year: "numeric",
          month: "2-digit",
          day: "2-digit",
        });
        var parts = {};
        formatter.formatToParts(new Date()).forEach(function (part) {
          if (part.type !== "literal") {
            parts[part.type] = part.value;
          }
        });
        if (parts.year && parts.month && parts.day) {
          return parts.year + "-" + parts.month + "-" + parts.day;
        }
      } catch (err) {}
      return new Date().toISOString().slice(0, 10);
    }

    function refreshAfterContractReceived(button) {
      var contractPanel = button.closest
        ? button.closest("[data-scm-contracts]")
        : null;
      if (contractPanel) {
        root.dispatchEvent(new CustomEvent("scm:contracts-refresh"));
        return Promise.resolve();
      }
      var preventivePanel = button.closest
        ? button.closest("#scm-panel-preventivas-pendientes")
        : null;
      if (preventivePanel) {
        var sppForm = root.querySelector("#scm-form-preventiva") || root.querySelector("#spp_form");
        if (sppForm) {
          sppForm.dispatchEvent(
            new Event("submit", { bubbles: true, cancelable: true }),
          );
          return Promise.resolve();
        }
      }
      var utilitiesPanel = button.closest
        ? button.closest("#scm-panel-servicios-publicos-pendientes")
        : null;
      if (utilitiesPanel) {
        var rspForm = root.querySelector("#rsp_form");
        if (rspForm) {
          rspForm.dispatchEvent(
            new Event("submit", { bubbles: true, cancelable: true }),
          );
          return Promise.resolve();
        }
      }
      return refreshActiveTab();
    }

    function submitContractReceived(button, fechaRecibo) {
      if (!ajaxUrl || !actionContratoRecibido) {
        showToast("error", "Accion no disponible.");
        return Promise.resolve();
      }
      var contractId = button.getAttribute("data-contract-id") || "";
      if (!contractId) {
        showToast("error", "No se encontro el contrato.");
        return Promise.resolve();
      }
      var originalText = button.textContent;
      button.disabled = true;
      button.textContent = "Guardando...";
      var fd = new FormData();
      fd.append("action", actionContratoRecibido);
      fd.append("nonce", nonce);
      fd.append("contract_id", contractId);
      fd.append("fecha_recibo", fechaRecibo);
      return fetch(ajaxUrl, {
        method: "POST",
        body: fd,
        credentials: "same-origin",
      })
        .then(function (r) {
          return r.json();
        })
        .then(function (json) {
          if (!json || !json.success) {
            throw new Error(
              (json && json.data && json.data.message) ||
                "No se pudo marcar el contrato como recibido.",
            );
          }
          showToast(
            "success",
            (json.data && json.data.message) ||
              "Contrato marcado como recibido.",
          );
          return refreshAfterContractReceived(button);
        })
        .catch(function (err) {
          showToast(
            "error",
            err && err.message
              ? err.message
              : "No se pudo marcar el contrato como recibido.",
          );
        })
        .finally(function () {
          button.disabled = false;
          button.textContent = originalText;
        });
    }

    function openContractReceivedPrompt(button) {
      var code = button.getAttribute("data-contract-code") || "";
      if (window.Swal && typeof window.Swal.fire === "function") {
        window.Swal.fire({
          title: "Contrato recibido",
          text: code ? "Contrato " + code : "Selecciona la fecha de recibo.",
          input: "date",
          inputLabel: "Fecha de recibo",
          inputValue: bogotaTodayDate(),
          showCancelButton: true,
          allowOutsideClick: false,
          allowEscapeKey: false,
          confirmButtonText: "Marcar recibido",
          cancelButtonText: "Cancelar",
          confirmButtonColor: "#10b981",
          inputValidator: function (value) {
            return String(value || "").trim()
              ? undefined
              : "La fecha de recibo es obligatoria.";
          },
        }).then(function (result) {
          if (!result || !result.isConfirmed) {
            return;
          }
          submitContractReceived(button, String(result.value || "").trim());
        });
        return;
      }
      var fecha = window.prompt("Fecha de recibo (AAAA-MM-DD):", bogotaTodayDate());
      if (fecha === null) {
        return;
      }
      fecha = String(fecha || "").trim();
      if (!fecha) {
        showToast("error", "La fecha de recibo es obligatoria.");
        return;
      }
      submitContractReceived(button, fecha);
    }

    function updateKPI(id, val) {
      var el = root.querySelector("#" + id);
      if (el) {
        el.textContent = val;
      }
    }

    function toNumber(value) {
      if (typeof value === "number" && isFinite(value)) {
        return value;
      }
      var parsed = parseFloat(String(value || "0").replace(/[^0-9.-]/g, ""));
      return isFinite(parsed) ? parsed : 0;
    }

    function normalizeMetrics(input) {
      var total = Math.max(0, Math.round(toNumber(input.total)));
      var abiertos = Math.max(0, Math.round(toNumber(input.abiertos)));
      var cerrados = Math.max(0, Math.round(toNumber(input.cerrados)));
      var slaVencido = Math.max(0, Math.round(toNumber(input.sla_vencido)));
      var slaRiesgo = Math.max(0, Math.round(toNumber(input.sla_riesgo)));
      var conCotizacion = Math.max(
        0,
        Math.round(toNumber(input.con_cotizacion)),
      );
      var sinCotizacion = Math.max(
        0,
        Math.round(toNumber(input.sin_cotizacion)),
      );
      var conRevision = Math.max(0, Math.round(toNumber(input.con_revision)));
      var sinRevision = Math.max(0, Math.round(toNumber(input.sin_revision)));

      if (total <= 0) {
        total = abiertos + cerrados;
      }
      if (total <= 0) {
        total = conCotizacion + sinCotizacion;
      }
      if (total <= 0) {
        total = conRevision + sinRevision;
      }

      var slaEnTiempo = Math.max(0, abiertos - slaRiesgo - slaVencido);

      return {
        total: total,
        abiertos: abiertos,
        cerrados: cerrados,
        sla_vencido: slaVencido,
        sla_riesgo: slaRiesgo,
        sla_en_tiempo: slaEnTiempo,
        con_cotizacion: conCotizacion,
        sin_cotizacion: sinCotizacion,
        con_revision: conRevision,
        sin_revision: sinRevision,
        avg_first_h: toNumber(input.avg_first_h),
        avg_close_h: toNumber(input.avg_close_h),
        avg_stale_h: toNumber(input.avg_stale_h),
        mes_actualizados: Math.max(
          0,
          Math.round(toNumber(input.mes_actualizados)),
        ),
        mes_cerrados: Math.max(0, Math.round(toNumber(input.mes_cerrados))),
        mes_seguimientos: Math.max(
          0,
          Math.round(toNumber(input.mes_seguimientos)),
        ),
        con_revision_entrega: Math.max(
          0,
          Math.round(toNumber(input.con_revision_entrega)),
        ),
        sin_revision_entrega: Math.max(
          0,
          Math.round(toNumber(input.sin_revision_entrega)),
        ),
        con_inventario: Math.max(0, Math.round(toNumber(input.con_inventario))),
        sin_inventario: Math.max(0, Math.round(toNumber(input.sin_inventario))),
        con_cita: Math.max(0, Math.round(toNumber(input.con_cita))),
        sin_cita: Math.max(0, Math.round(toNumber(input.sin_cita))),
        con_revision_recibo: Math.max(
          0,
          Math.round(toNumber(input.con_revision_recibo)),
        ),
        sin_revision_recibo: Math.max(
          0,
          Math.round(toNumber(input.sin_revision_recibo)),
        ),
        danos_si: Math.max(0, Math.round(toNumber(input.danos_si))),
        danos_no: Math.max(0, Math.round(toNumber(input.danos_no))),
        estado_nuevo: Math.max(0, Math.round(toNumber(input.estado_nuevo))),
        estado_en_proceso: Math.max(
          0,
          Math.round(toNumber(input.estado_en_proceso)),
        ),
        por_categoria:
          input &&
          typeof input.por_categoria === "object" &&
          input.por_categoria
            ? input.por_categoria
            : {},
        web:
          input && typeof input.web === "object" && input.web
            ? input.web
            : {
                total: 0,
                abiertos: 0,
                en_proceso: 0,
                cerrados: 0,
                por_estado_comercial: {},
                por_estado_administrativo: {},
              },
        seg_por_funcionario:
          input &&
          typeof input.seg_por_funcionario === "object" &&
          input.seg_por_funcionario
            ? input.seg_por_funcionario
            : {},
        abiertos_por_funcionario:
          input &&
          typeof input.abiertos_por_funcionario === "object" &&
          input.abiertos_por_funcionario
            ? input.abiertos_por_funcionario
            : {},
        actualizados_por_funcionario:
          input &&
          typeof input.actualizados_por_funcionario === "object" &&
          input.actualizados_por_funcionario
            ? input.actualizados_por_funcionario
            : {},
      };
    }

    function renderBars(container, rows, unitSuffix) {
      if (!container) {
        return;
      }

      var max = 0;
      rows.forEach(function (row) {
        if (row.value > max) {
          max = row.value;
        }
      });
      if (max <= 0) {
        max = 1;
      }

      container.innerHTML = "";
      rows.forEach(function (row) {
        var item = document.createElement("div");
        item.className = "scm-bar-item";

        var head = document.createElement("div");
        head.className = "scm-bar-head";

        var label = document.createElement("span");
        label.textContent = row.label;

        var value = document.createElement("strong");
        value.textContent =
          unitSuffix === "h"
            ? row.value.toFixed(1) + "h"
            : String(Math.round(row.value));

        head.appendChild(label);
        head.appendChild(value);

        var track = document.createElement("div");
        track.className = "scm-bar-track";

        var fill = document.createElement("div");
        fill.className = "scm-bar-fill " + (row.cls || "");
        fill.style.width = Math.max(5, (row.value / max) * 100) + "%";

        track.appendChild(fill);
        item.appendChild(head);
        item.appendChild(track);
        container.appendChild(item);
      });
    }

    function renderMetricsCharts(metrics, catKey) {
      var total = Math.max(1, metrics.total);

      var totalEl = root.querySelector("#scm-metrics-total");
      if (totalEl) {
        totalEl.textContent = String(metrics.total);
      }

      var abiertosEl = root.querySelector("#scm-metric-abiertos");
      if (abiertosEl) {
        abiertosEl.textContent = String(metrics.abiertos);
      }

      var cerradosEl = root.querySelector("#scm-metric-cerrados");
      if (cerradosEl) {
        cerradosEl.textContent = String(metrics.cerrados);
      }

      var donut = root.querySelector("#scm-chart-estado-ring");
      var donutCenter = root.querySelector("#scm-chart-estado-center");
      if (donut) {
        var openPct = Math.max(
          0,
          Math.min(100, (metrics.abiertos / total) * 100),
        );
        donut.style.background =
          "conic-gradient(var(--scm-metric-open) 0 " +
          openPct.toFixed(2) +
          "%, var(--scm-metric-closed) " +
          openPct.toFixed(2) +
          "% 100%)";
      }
      if (donutCenter) {
        donutCenter.textContent = String(metrics.total);
      }

      renderBars(
        root.querySelector("#scm-chart-sla"),
        [
          { label: "En tiempo", value: metrics.sla_en_tiempo, cls: "success" },
          { label: "En riesgo", value: metrics.sla_riesgo, cls: "warning" },
          { label: "Vencidos", value: metrics.sla_vencido, cls: "danger" },
        ],
        "",
      );

      var flujoRows;
      if (catKey === "entrega") {
        flujoRows = [
          {
            label: "Con revision de entrega",
            value: metrics.con_revision_entrega,
            cls: "success",
          },
          {
            label: "Sin revision de entrega",
            value: metrics.sin_revision_entrega,
            cls: "warning",
          },
          {
            label: "Con inventario",
            value: metrics.con_inventario,
            cls: "accent",
          },
          {
            label: "Sin inventario",
            value: metrics.sin_inventario,
            cls: "neutral",
          },
        ];
      } else if (catKey === "preventiva") {
        flujoRows = [
          {
            label: "Con cotizacion",
            value: metrics.con_cotizacion,
            cls: "accent",
          },
          {
            label: "Sin cotizacion",
            value: metrics.sin_cotizacion,
            cls: "neutral",
          },
          {
            label: "Con revision",
            value: metrics.con_revision,
            cls: "success",
          },
          {
            label: "Sin revision",
            value: metrics.sin_revision,
            cls: "warning",
          },
          { label: "Con danos", value: metrics.danos_si, cls: "danger" },
          { label: "Sin danos", value: metrics.danos_no, cls: "success" },
        ];
      } else if (catKey === "recibo") {
        flujoRows = [
          { label: "Con cita", value: metrics.con_cita, cls: "accent" },
          { label: "Sin cita", value: metrics.sin_cita, cls: "neutral" },
          {
            label: "Con revision de recibo",
            value: metrics.con_revision_recibo,
            cls: "success",
          },
          {
            label: "Sin revision de recibo",
            value: metrics.sin_revision_recibo,
            cls: "warning",
          },
        ];
      } else if (
        catKey === "contable" ||
        catKey === "certificaciones" ||
        catKey === "contractual"
      ) {
        flujoRows = [
          { label: "Nuevo", value: metrics.estado_nuevo, cls: "accent" },
          {
            label: "En proceso",
            value: metrics.estado_en_proceso,
            cls: "warning",
          },
        ];
      } else {
        flujoRows = [
          {
            label: "Con cotizacion",
            value: metrics.con_cotizacion,
            cls: "accent",
          },
          {
            label: "Sin cotizacion",
            value: metrics.sin_cotizacion,
            cls: "neutral",
          },
          {
            label: "Con revision",
            value: metrics.con_revision,
            cls: "success",
          },
          {
            label: "Sin revision",
            value: metrics.sin_revision,
            cls: "warning",
          },
        ];
      }
      renderBars(root.querySelector("#scm-chart-flujo"), flujoRows, "");

      renderBars(
        root.querySelector("#scm-chart-tiempos"),
        [
          {
            label: "Primera gestion",
            value: metrics.avg_first_h,
            cls: "accent",
          },
          { label: "Cierre", value: metrics.avg_close_h, cls: "success" },
          {
            label: "Desactualizacion",
            value: metrics.avg_stale_h,
            cls: "warning",
          },
        ],
        "h",
      );

      renderBars(
        root.querySelector("#scm-chart-produccion"),
        [
          {
            label: "Actualizados",
            value: metrics.mes_actualizados,
            cls: "accent",
          },
          { label: "Cerrados", value: metrics.mes_cerrados, cls: "success" },
          {
            label: "Seguimientos",
            value: metrics.mes_seguimientos,
            cls: "warning",
          },
        ],
        "",
      );

      var categorias = metrics.por_categoria || {};
      var categoriasRows = Object.keys(categorias).map(function (label) {
        return {
          label: label,
          value: Math.max(0, Math.round(toNumber(categorias[label]))),
          cls: "neutral",
        };
      });
      renderBars(
        root.querySelector("#scm-chart-categorias"),
        categoriasRows,
        "",
      );

      renderBars(
        root.querySelector("#scm-chart-seg-funcionario"),
        Object.keys(metrics.seg_por_funcionario || {}).map(function (name) {
          return {
            label: name,
            value: Math.max(
              0,
              Math.round(toNumber((metrics.seg_por_funcionario || {})[name])),
            ),
            cls: "accent",
          };
        }),
        "",
      );

      renderBars(
        root.querySelector("#scm-chart-actualizados-funcionario"),
        Object.keys(metrics.actualizados_por_funcionario || {}).map(
          function (name) {
            return {
              label: name,
              value: Math.max(
                0,
                Math.round(
                  toNumber((metrics.actualizados_por_funcionario || {})[name]),
                ),
              ),
              cls: "warning",
            };
          },
        ),
        "",
      );

      renderBars(
        root.querySelector("#scm-chart-abiertos-funcionario"),
        Object.keys(metrics.abiertos_por_funcionario || {}).map(
          function (name) {
            return {
              label: name,
              value: Math.max(
                0,
                Math.round(
                  toNumber((metrics.abiertos_por_funcionario || {})[name]),
                ),
              ),
              cls: "neutral",
            };
          },
        ),
        "",
      );
    }

    function renderGuardianMetrics(webMetrics) {
      webMetrics = webMetrics || {};
      renderBars(
        root.querySelector("#scm-chart-web"),
        [
          {
            label: "Total Guardian",
            value: Math.max(0, Math.round(toNumber(webMetrics.total))),
            cls: "accent",
          },
          {
            label: "Abiertos",
            value: Math.max(0, Math.round(toNumber(webMetrics.abiertos))),
            cls: "success",
          },
          {
            label: "En proceso",
            value: Math.max(0, Math.round(toNumber(webMetrics.en_proceso))),
            cls: "warning",
          },
          {
            label: "Cerrados",
            value: Math.max(0, Math.round(toNumber(webMetrics.cerrados))),
            cls: "danger",
          },
        ],
        "",
      );

      var webComercial = webMetrics.por_estado_comercial || {};
      renderBars(
        root.querySelector("#scm-chart-web-comercial"),
        Object.keys(webComercial).map(function (label) {
          return {
            label: label,
            value: Math.max(0, Math.round(toNumber(webComercial[label]))),
            cls: "accent",
          };
        }),
        "",
      );

      var webAdmin = webMetrics.por_estado_administrativo || {};
      renderBars(
        root.querySelector("#scm-chart-web-admin"),
        Object.keys(webAdmin).map(function (label) {
          return {
            label: label,
            value: Math.max(0, Math.round(toNumber(webAdmin[label]))),
            cls: "warning",
          };
        }),
        "",
      );
    }

    function toggleKpiVisibility(id, visible) {
      var el = root.querySelector("#" + id);
      if (!el || !el.parentElement) {
        return;
      }
      el.parentElement.style.display = visible ? "" : "none";
    }

    function applyRevisionKpiVisibility(
      prefix,
      conRevisionRaw,
      sinRevisionRaw,
    ) {
      var conRevision = Math.max(0, Math.round(toNumber(conRevisionRaw)));
      var sinRevision = Math.max(0, Math.round(toNumber(sinRevisionRaw)));
      var showOnlyConRevision = conRevision > 0 && sinRevision === 0;
      var showOnlySinRevision = sinRevision > 0 && conRevision === 0;
      var showMagnitude = !showOnlySinRevision;

      toggleKpiVisibility(prefix + "kpi-sin-prev", !showOnlyConRevision);
      toggleKpiVisibility(prefix + "kpi-magnitud-critico", showMagnitude);
      toggleKpiVisibility(prefix + "kpi-magnitud-alto", showMagnitude);
      toggleKpiVisibility(prefix + "kpi-magnitud-medio", showMagnitude);
      toggleKpiVisibility(prefix + "kpi-magnitud-bajo", showMagnitude);
    }

    function applyBinaryFilterKpiVisibility(prefix, filterValue, conSuffix, sinSuffix) {
      var normalized = String(filterValue || "").trim().toLowerCase();
      var showCon = true;
      var showSin = true;

      if (normalized === "has") {
        showSin = false;
      } else if (normalized === "none") {
        showCon = false;
      }

      toggleKpiVisibility(prefix + "kpi-" + conSuffix, showCon);
      toggleKpiVisibility(prefix + "kpi-" + sinSuffix, showSin);
    }

    function applyCotizacionDependentFilters(scope, cotizacionSelect) {
      if (!scope || !cotizacionSelect) {
        return;
      }
      var show = String(cotizacionSelect.value || "").trim().toLowerCase() === "has";
      var cotizacionId = cotizacionSelect.id || "";
      scope
        .querySelectorAll(".scm-cotizacion-dependent")
        .forEach(function (field) {
          var target = field.getAttribute("data-cotizacion-dependent-for") || "";
          if (target && cotizacionId && target !== cotizacionId) {
            return;
          }
          field.style.display = show ? "" : "none";
          if (!show) {
            field.querySelectorAll("select, input").forEach(function (input) {
              input.value = "";
              if (input.dispatchEvent) {
                input.dispatchEvent(new Event("change", { bubbles: true }));
              }
            });
          }
        });
    }

    function updateInlineCotizacionResponseFields(scope) {
      if (!scope) {
        return;
      }
      var select = scope.querySelector("select[name='estado_cotizacion']");
      if (!select) {
        return;
      }
      var value = String(select.value || "").trim().toLowerCase();
      var motivoWrap = scope.querySelector(".scm-cotizacion-motivo");
      var financiacionWrap = scope.querySelector(".scm-cotizacion-financiacion");
      if (motivoWrap) {
        motivoWrap.style.display = value === "desaprobada" ? "" : "none";
      }
      if (financiacionWrap) {
        financiacionWrap.style.display = value === "aprobada" ? "" : "none";
      }
    }

    function getCategoryMetricSet(baseMetrics, key) {
      var details =
        baseMetrics &&
        typeof baseMetrics.detalle_por_categoria === "object" &&
        baseMetrics.detalle_por_categoria
          ? baseMetrics.detalle_por_categoria
          : {};
      var row = details[key] || details.mantenimiento || {};
      return normalizeMetrics({
        total: row.total,
        abiertos: row.abiertos,
        cerrados: row.cerrados,
        sla_vencido: row.sla_vencido,
        sla_riesgo: row.sla_riesgo,
        con_cotizacion: row.con_cotizacion,
        sin_cotizacion: row.sin_cotizacion,
        con_revision: row.con_revision,
        sin_revision: row.sin_revision,
        avg_first_h: row.avg_first_h,
        avg_close_h: row.avg_close_h,
        avg_stale_h: row.avg_stale_h,
        mes_actualizados: row.mes_actualizados,
        mes_cerrados: row.mes_cerrados,
        mes_seguimientos: row.mes_seguimientos,
        con_revision_entrega: row.con_revision_entrega,
        sin_revision_entrega: row.sin_revision_entrega,
        con_inventario: row.con_inventario,
        sin_inventario: row.sin_inventario,
        con_cita: row.con_cita,
        sin_cita: row.sin_cita,
        con_revision_recibo: row.con_revision_recibo,
        sin_revision_recibo: row.sin_revision_recibo,
        danos_si: row.danos_si,
        danos_no: row.danos_no,
        estado_nuevo: row.estado_nuevo,
        estado_en_proceso: row.estado_en_proceso,
        seg_por_funcionario: row.seg_por_funcionario,
        abiertos_por_funcionario: row.abiertos_por_funcionario,
        actualizados_por_funcionario: row.actualizados_por_funcionario,
        por_categoria: baseMetrics.por_categoria || {},
      });
    }

    function readInitialMetrics() {
      var panel = root.querySelector("#scm-panel-metricas");
      if (!panel) {
        return null;
      }
      var raw = panel.getAttribute("data-scm-metrics") || "";
      if (!raw) {
        return null;
      }
      try {
        return JSON.parse(raw);
      } catch (err) {
        console.error("SCM metrics parse error:", err);
        return null;
      }
    }

    var activeMetricCategory = "mantenimiento";
    function updateMetricsFromAjax(data) {
      if (!initialMetrics) {
        return;
      }
      if (!initialMetrics.detalle_por_categoria) {
        initialMetrics.detalle_por_categoria = {};
      }
      initialMetrics.detalle_por_categoria.mantenimiento = {
        label: "Mantenimiento",
        total: data.kpi_total,
        abiertos: data.kpi_abiertos,
        cerrados: data.kpi_cerrados,
        sla_vencido: data.kpi_vencidos,
        sla_riesgo: data.kpi_en_riesgo,
        con_cotizacion: data.kpi_con_cotz,
        sin_cotizacion: data.kpi_sin_cotz,
        con_revision: data.kpi_con_prev,
        sin_revision: data.kpi_sin_prev,
        avg_first_h: data.kpi_avg_first_h,
        avg_close_h: data.kpi_avg_close_h,
        avg_stale_h: data.kpi_avg_stale_h,
        mes_actualizados: data.kpi_mes_actualizados,
        mes_cerrados: data.kpi_mes_cerrados,
        mes_seguimientos: data.kpi_mes_seguimientos,
        seg_por_funcionario: data.kpi_seg_por_funcionario || {},
        abiertos_por_funcionario: data.kpi_abiertos_por_funcionario || {},
        actualizados_por_funcionario:
          data.kpi_actualizados_por_funcionario || {},
      };
      initialMetrics.por_categoria =
        data.kpi_por_categoria || initialMetrics.por_categoria || {};
      renderMetricsCharts(
        getCategoryMetricSet(initialMetrics, activeMetricCategory),
        activeMetricCategory,
      );
    }

    var initialMetrics = readInitialMetrics();
    if (initialMetrics) {
      var initialCategoryMetrics = getCategoryMetricSet(
        initialMetrics,
        activeMetricCategory,
      );
      renderMetricsCharts(initialCategoryMetrics, activeMetricCategory);
      renderGuardianMetrics(initialMetrics.web || {});
      applyRevisionKpiVisibility(
        "scm-",
        initialCategoryMetrics.con_revision,
        initialCategoryMetrics.sin_revision,
      );
      var metricTabsWrap = root.querySelector("#scm-metric-tabs");
      if (metricTabsWrap) {
        function showMetricsPane(name) {
          name = name === "guardian" ? "guardian" : "operativas";
          root.querySelectorAll("[data-scm-metrics-pane]").forEach(function (pane) {
            pane.classList.toggle(
              "active",
              pane.getAttribute("data-scm-metrics-pane") === name,
            );
          });
        }
        metricTabsWrap
          .querySelectorAll("[data-scm-metric-cat]")
          .forEach(function (btn) {
            btn.addEventListener("click", function () {
              showMetricsPane("operativas");
              activeMetricCategory =
                btn.getAttribute("data-scm-metric-cat") || "mantenimiento";
              metricTabsWrap
                .querySelectorAll("[data-scm-metric-cat], [data-scm-metric-panel]")
                .forEach(function (b) {
                  b.classList.remove("active");
                });
              btn.classList.add("active");
              var activeCategoryMetrics = getCategoryMetricSet(
                initialMetrics,
                activeMetricCategory,
              );
              renderMetricsCharts(activeCategoryMetrics, activeMetricCategory);
              applyRevisionKpiVisibility(
                "scm-",
                activeCategoryMetrics.con_revision,
                activeCategoryMetrics.sin_revision,
              );
            });
          });
        metricTabsWrap
          .querySelectorAll("[data-scm-metric-panel]")
          .forEach(function (btn) {
            btn.addEventListener("click", function () {
              metricTabsWrap
                .querySelectorAll("[data-scm-metric-cat], [data-scm-metric-panel]")
                .forEach(function (b) {
                  b.classList.remove("active");
                });
              btn.classList.add("active");
              showMetricsPane(btn.getAttribute("data-scm-metric-panel") || "guardian");
              renderGuardianMetrics(initialMetrics.web || {});
            });
          });
      }
    }

    var revisionPrefixes = [
      "scm-",
      "scm-entrega-",
      "scm-preventiva-",
      "scm-recibo-",
      "scm-contable-",
      "scm-certificaciones-",
      "scm-contractual-",
    ];
    revisionPrefixes.forEach(function (prefix) {
      var conEl = root.querySelector("#" + prefix + "kpi-con-prev");
      var sinEl = root.querySelector("#" + prefix + "kpi-sin-prev");
      if (!conEl || !sinEl) {
        return;
      }
      applyRevisionKpiVisibility(prefix, conEl.textContent, sinEl.textContent);
    });

    applyBinaryFilterKpiVisibility(
      "scm-",
      root.querySelector("#scm_cotizacion")
        ? root.querySelector("#scm_cotizacion").value
        : "",
      "con-cotz",
      "sin-cotz",
    );

    var form = root.querySelector("#scm-form");
    var tbody = root.querySelector("#scm-tbody");
    var pagination = root.querySelector("#scm-pagination");
    var spinner = root.querySelector("#scm-spinner");
    var clearBtn = root.querySelector("#scm-clear");

    function setMantPage(page) {
      if (!form) {
        return;
      }
      var pageInput = form.querySelector("#scm_page");
      if (pageInput) {
        pageInput.value = String(page);
      }
    }

    function doFetch(fd) {
      if (!form || !tbody || !ajaxUrl || !actionMant) {
        return Promise.resolve();
      }

      fd.append("action", actionMant);
      fd.append("nonce", nonce);
      fd.append("config", JSON.stringify(config));

      if (spinner) {
        spinner.classList.add("active");
      }
      setListLoading(tbody, true, "Cargando tareas...");
      form.classList.add("scm-loading");

      return fetch(ajaxUrl, {
        method: "POST",
        body: fd,
        credentials: "same-origin",
      })
        .then(function (r) {
          return r.json();
        })
        .then(function (json) {
          if (!json || !json.success) {
            return;
          }
          var d = json.data || {};
          tbody.innerHTML = d.tbody || "";
          if (pagination) {
            pagination.innerHTML = d.pagination || "";
          }
          if (tbody) {
            tbody.scrollIntoView({ behavior: "smooth", block: "start" });
          }

          updateKPI("scm-kpi-total", d.kpi_total || "0");
          updateKPI("scm-kpi-sin-cotz", d.kpi_sin_cotz || "0");
          updateKPI("scm-kpi-con-cotz", d.kpi_con_cotz || "0");
          updateKPI("scm-kpi-sin-prev", d.kpi_sin_prev || "0");
          updateKPI("scm-kpi-con-prev", d.kpi_con_prev || "0");
          updateKPI("scm-kpi-abiertos", d.kpi_abiertos || "0");
          updateKPI("scm-kpi-cerrados", d.kpi_cerrados || "0");
          updateKPI("scm-kpi-vencidos", d.kpi_vencidos || "0");
          updateKPI("scm-kpi-riesgo", d.kpi_en_riesgo || "0");
          updateKPI("scm-kpi-avg-first", d.kpi_avg_first_h || "-");
          updateKPI("scm-kpi-avg-close", d.kpi_avg_close_h || "-");
          updateKPI("scm-kpi-avg-stale", d.kpi_avg_stale_h || "-");
          updateKPI("scm-kpi-magnitud-critico", d.kpi_magnitud_critico || "0");
          updateKPI("scm-kpi-magnitud-alto", d.kpi_magnitud_alto || "0");
          updateKPI("scm-kpi-magnitud-medio", d.kpi_magnitud_medio || "0");
          updateKPI("scm-kpi-magnitud-bajo", d.kpi_magnitud_bajo || "0");
          updateKPI("scm-kpi-header-count", d.kpi_total || "0");
          applyRevisionKpiVisibility("scm-", d.kpi_con_prev, d.kpi_sin_prev);
          applyBinaryFilterKpiVisibility(
            "scm-",
            form && form.querySelector("#scm_cotizacion")
              ? form.querySelector("#scm_cotizacion").value
              : "",
            "con-cotz",
            "sin-cotz",
          );
          updateMetricsFromAjax(d);
        })
        .catch(function (err) {
          console.error("SCM error:", err);
        })
        .finally(function () {
          if (spinner) {
            spinner.classList.remove("active");
          }
          setListLoading(tbody, false);
          form.classList.remove("scm-loading");
        });
    }

    if (form) {
      form.addEventListener("submit", function (e) {
        e.preventDefault();
        setMantPage(1);
        doFetch(new FormData(form));
      });
      var perPageSelect = form.querySelector("#scm_per_page");
      var cotizacionSelect = form.querySelector("#scm_cotizacion");
      if (perPageSelect) {
        perPageSelect.addEventListener("change", function () {
          setMantPage(1);
          doFetch(new FormData(form));
        });
      }
      if (cotizacionSelect) {
        cotizacionSelect.addEventListener("change", function () {
          setMantPage(1);
          applyCotizacionDependentFilters(form, cotizacionSelect);
          applyBinaryFilterKpiVisibility(
            "scm-",
            cotizacionSelect.value,
            "con-cotz",
            "sin-cotz",
          );
          doFetch(new FormData(form));
        });
        applyCotizacionDependentFilters(form, cotizacionSelect);
      }
      form
        .querySelectorAll(
          ".scm-cotizacion-dependent select, .scm-cotizacion-dependent input",
        )
        .forEach(function (field) {
          field.addEventListener("change", function () {
            setMantPage(1);
            doFetch(new FormData(form));
          });
        });
      form.querySelectorAll("select.scm-select").forEach(function (select) {
        if (
          select === cotizacionSelect ||
          select === perPageSelect ||
          (select.closest && select.closest(".scm-cotizacion-dependent"))
        ) {
          return;
        }
        select.addEventListener("change", function () {
          setMantPage(1);
          doFetch(new FormData(form));
        });
      });
    }

    if (clearBtn && form) {
        clearBtn.addEventListener("click", function () {
        form.querySelectorAll("select").forEach(function (s) {
          s.selectedIndex = 0;
        });
        form
          .querySelectorAll("input[type='text'], input[type='date']")
          .forEach(function (i) {
            i.value = "";
          });
          setMantPage(1);
          applyBinaryFilterKpiVisibility("scm-", "", "con-cotz", "sin-cotz");
          if (cotizacionSelect) {
            applyCotizacionDependentFilters(form, cotizacionSelect);
          }
          doFetch(new FormData(form));
        });
      }

    if (pagination && form) {
      pagination.addEventListener("click", function (e) {
        var pageBtn =
          e.target && e.target.closest
            ? e.target.closest(".scm-page-btn:not(.scm-page-btn-generic)")
            : null;
        if (
          !pageBtn ||
          pageBtn.disabled ||
          pageBtn.getAttribute("aria-disabled") === "true"
        ) {
          return;
        }
        e.preventDefault();
        e.stopPropagation();
        setMantPage(pageBtn.getAttribute("data-page") || "1");
        doFetch(new FormData(form));
      });
    }

    root.querySelectorAll(".scm-classify-magnitude").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var type = btn.getAttribute("data-revision-type") || "correctiva";
        var oldText = btn.textContent;
        btn.disabled = true;
        btn.textContent = "Clasificando...";
        classifyMagnitude(
          type,
          function () {
            var tabKey = btn.getAttribute("data-tab-key") || "";
            if (tabKey && tabFetchers[tabKey]) {
              tabFetchers[tabKey].fetchTab(
                new FormData(tabFetchers[tabKey].form),
              );
            } else if (form) {
              setMantPage(1);
              doFetch(new FormData(form));
            }
          },
          function () {
            btn.textContent = oldText;
            btn.disabled = false;
          },
        );
      });
    });

    root.addEventListener("click", function (e) {
      var addTicketDocBtn =
        e.target && e.target.closest
          ? e.target.closest("[data-add-ticket-document]")
          : null;
      if (addTicketDocBtn) {
        e.preventDefault();
        var form = addTicketDocBtn.closest("form");
        var docsWrap = form ? form.querySelector("[data-ticket-documents]") : null;
        var firstRow = docsWrap
          ? docsWrap.querySelector(".scm-ticket-document-row")
          : null;
        if (docsWrap && firstRow) {
          var clone = firstRow.cloneNode(true);
          clone.querySelectorAll("input").forEach(function (input) {
            input.value = "";
          });
          docsWrap.appendChild(clone);
        } else if (docsWrap) {
          docsWrap.insertAdjacentHTML("beforeend", renderTicketDocumentRow());
        }
        return;
      }

      var removeTicketDocBtn =
        e.target && e.target.closest
          ? e.target.closest("[data-remove-ticket-document]")
          : null;
      if (removeTicketDocBtn) {
        e.preventDefault();
        var row = removeTicketDocBtn.closest(".scm-ticket-document-row");
        if (row) {
          row.remove();
        }
        return;
      }

      var extLink =
        e.target && e.target.closest ? e.target.closest("a[href]") : null;
      if (
        extLink &&
        extLink.closest(".scm-case-modal") &&
        extLink.getAttribute("target") !== "_blank" &&
        /^https?:\/\//i.test(extLink.getAttribute("href") || "")
      ) {
        e.preventDefault();
        openIframeModal(
          extLink.href,
          (extLink.textContent || "").trim() || extLink.getAttribute("href"),
        );
        return;
      }

      var adminTicketBtn =
        e.target && e.target.closest
          ? e.target.closest("[data-scm-open-admin-ticket]")
          : null;
      if (adminTicketBtn) {
        e.preventDefault();
        openAdminTicketModal(adminTicketBtn);
        return;
      }

      var contractReceivedBtn =
        e.target && e.target.closest
          ? e.target.closest("[data-scm-mark-contract-received]")
          : null;
      if (contractReceivedBtn) {
        e.preventDefault();
        openContractReceivedPrompt(contractReceivedBtn);
        return;
      }

      var iframeBtn =
        e.target && e.target.closest
          ? e.target.closest("[data-scm-open-iframe]")
          : null;
      if (iframeBtn) {
        e.preventDefault();
        openIframeModal(
          iframeBtn.dataset.iframeUrl || "",
          iframeBtn.dataset.iframeTitle || "",
          iframeBtn.hasAttribute("data-scm-compact-iframe"),
        );
        return;
      }

      var activateTicketBtn =
        e.target && e.target.closest
          ? e.target.closest("[data-scm-activate-ticket]")
          : null;
      if (activateTicketBtn) {
        e.preventDefault();
        var activateCard = activateTicketBtn.closest(".scm-ticket-card");
        var activateCaseBtn = activateCard
          ? activateCard.querySelector(".scm-btn-case")
          : null;
        if (!activateCaseBtn) {
          var activeModal = activateTicketBtn.closest(".scm-case-modal");
          var activeTicketPk = activeModal ? activeModal.dataset.ticketPk || "" : "";
          activateCaseBtn = activeTicketPk
            ? root.querySelector(
                '.scm-btn-case[data-ticket-pk="' +
                  cssAttrValue(activeTicketPk) +
                  '"]',
              )
            : null;
        }
        if (!activateCaseBtn) {
          showToast("error", "No se encontro la tarea.");
          return;
        }
        openActivateTicketPrompt(activateCaseBtn, activateTicketBtn);
        return;
      }

      var cardConsultorBtn =
        e.target && e.target.closest
          ? e.target.closest("[data-scm-open-card-consultor]")
          : null;
      var locationEditorBtn =
        e.target && e.target.closest
          ? e.target.closest("[data-scm-open-location-editor]")
          : null;
      if (locationEditorBtn) {
        e.preventDefault();
        var parentCaseModal = locationEditorBtn.closest(".scm-case-modal");
        if (parentCaseModal) {
          var activeTicketPk = parentCaseModal.dataset.ticketPk || "";
          var activeCaseBtn = activeTicketPk
            ? root.querySelector(
                '.scm-btn-case[data-ticket-pk="' +
                  cssAttrValue(activeTicketPk) +
                  '"]',
              )
            : null;
          if (activeCaseBtn) {
            openPropertyLocationEditor(parentCaseModal, activeCaseBtn);
          }
          return;
        }
        var standaloneModal = locationEditorBtn.closest(
          ".scm-standalone-detail-modal",
        );
        if (standaloneModal) {
          var standaloneTicketPk = standaloneModal.dataset.ticketPk || "";
          var standaloneCaseBtn = standaloneTicketPk
            ? root.querySelector(
                '.scm-btn-case[data-ticket-pk="' +
                  cssAttrValue(standaloneTicketPk) +
                  '"]',
              )
            : null;
          if (standaloneCaseBtn) {
            openPropertyLocationStandaloneEditor(root, standaloneCaseBtn);
          }
          return;
        }
      }
      if (cardConsultorBtn) {
        e.preventDefault();
        var consultorCard = cardConsultorBtn.closest(".scm-ticket-card");
        var consultorCaseBtn = consultorCard
          ? consultorCard.querySelector(".scm-btn-case")
          : null;
        if (!consultorCaseBtn) {
          return;
        }
        var consultorRoot = findRootFromNode(cardConsultorBtn) || root;
        openStandaloneDetail(
          consultorRoot,
          Object.assign(getConsultorEntregaDetailPayload(consultorCaseBtn), {
            caseBtn: consultorCaseBtn,
          }),
        );
        return;
      }

      var cardLlavesBtn =
        e.target && e.target.closest
          ? e.target.closest("[data-scm-open-card-llaves]")
          : null;
      if (cardLlavesBtn) {
        e.preventDefault();
        var llavesCard = cardLlavesBtn.closest(".scm-ticket-card");
        var llavesCaseBtn = llavesCard
          ? llavesCard.querySelector(".scm-btn-case")
          : null;
        if (!llavesCaseBtn) {
          return;
        }
        var llavesRoot = findRootFromNode(cardLlavesBtn) || root;
        openStandaloneDetail(
          llavesRoot,
          Object.assign(getLlavesDetailPayload(llavesCaseBtn), {
            caseBtn: llavesCaseBtn,
          }),
        );
        return;
      }

      var caseBtn =
        e.target && e.target.closest ? e.target.closest(".scm-btn-case") : null;
      if (caseBtn) {
        e.preventDefault();
        window.scmOpenCase(caseBtn);
        return;
      }

      var historyPager =
        e.target && e.target.closest
          ? e.target.closest(".scm-history-page-btn")
          : null;
      if (historyPager) {
        e.preventDefault();
        var targetId = historyPager.getAttribute("data-target") || "";
        var pagerScope =
          historyPager.closest(".scm-case-modal") ||
          historyPager.closest(".scm-case-main") ||
          root;
        var list = targetId ? pagerScope.querySelector("#" + targetId) : null;
        if (!list) {
          return;
        }

        var items = list.querySelectorAll(".scm-case-history-item[data-page]");
        if (!items.length) {
          return;
        }

        var totalPages = 1;
        items.forEach(function (it) {
          var p = parseInt(it.getAttribute("data-page") || "1", 10);
          if (p > totalPages) {
            totalPages = p;
          }
        });

        var current = parseInt(
          list.getAttribute("data-current-page") || "1",
          10,
        );
        var dir = historyPager.getAttribute("data-dir") || "next";
        var next = dir === "prev" ? current - 1 : current + 1;
        if (next < 1) {
          next = 1;
        }
        if (next > totalPages) {
          next = totalPages;
        }
        if (next === current) {
          return;
        }

        list.setAttribute("data-current-page", String(next));
        items.forEach(function (it) {
          var p = parseInt(it.getAttribute("data-page") || "1", 10);
          it.style.display = p === next ? "" : "none";
        });

        var status = pagerScope.querySelector(
          '.scm-history-page-status[data-target="' + targetId + '"]',
        );
        if (status) {
          var total = parseInt(status.getAttribute("data-total") || "0", 10);
          if (total <= 0) {
            total = items.length;
          }
          var perPage = parseInt(
            status.getAttribute("data-per-page") || "10",
            10,
          );
          if (perPage <= 0) {
            perPage = 10;
          }
          var start = (next - 1) * perPage + 1;
          var end = Math.min(total, next * perPage);
          status.textContent =
            "Mostrando " +
            String(start) +
            "-" +
            String(end) +
            " de " +
            String(total) +
            " | Pagina " +
            String(next) +
            " de " +
            String(totalPages);
        }

        var pagerBtns = pagerScope.querySelectorAll(
          '.scm-history-page-btn[data-target="' + targetId + '"]',
        );
        pagerBtns.forEach(function (b) {
          var bDir = b.getAttribute("data-dir") || "next";
          b.disabled =
            (bDir === "prev" && next <= 1) ||
            (bDir === "next" && next >= totalPages);
        });

        return;
      }

      var btn =
        e.target && e.target.closest ? e.target.closest(".scm-page-btn") : null;
      if (!btn || !form) {
        return;
      }
      if (btn.classList && btn.classList.contains("scm-page-btn-generic")) {
        return;
      }
      // Solo manejar botones de paginación del panel de Mantenimiento
      var mantPanel = root.querySelector("#scm-panel-mant");
      if (mantPanel && !mantPanel.contains(btn)) {
        return;
      }
      e.preventDefault();
      if (btn.disabled) {
        return;
      }
      setMantPage(btn.getAttribute("data-page") || "1");
      doFetch(new FormData(form));
    });

    // Generic tab fetchers
    var tabFetchers = {};
    function updateGenericKPI(tabKey, suffix, value) {
      var el = root.querySelector("#scm-" + tabKey + "-kpi-" + suffix);
      if (el) {
        el.textContent = value;
      }
    }

    function classifyMagnitude(revisionType, afterDone, afterFinally) {
      var fd = new FormData();
      fd.append(
        "action",
        (actions && actions.classify_magnitude) || "scm_clasificar_magnitud",
      );
      fd.append("nonce", nonce);
      fd.append("revision_type", revisionType || "correctiva");

      fetch(ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" })
        .then(function (r) {
          return r.json();
        })
        .then(function (json) {
          if (!json || !json.success) {
            throw new Error(
              (json && json.data && json.data.message) ||
                "No se pudo clasificar.",
            );
          }
          if (typeof afterDone === "function") {
            afterDone(json.data || {});
          }
        })
        .catch(function (err) {
          showToast("error", "No se pudo clasificar la magnitud: " + (err.message || "error"));
        })
        .finally(function () {
          if (typeof afterFinally === "function") {
            afterFinally();
          }
        });
    }

    function makeTabFetcher(tabKey, action) {
      var tabForm = root.querySelector("#scm-form-" + tabKey);
      var tabCards = root.querySelector("#scm-cards-" + tabKey);
      var tabPagination = root.querySelector("#scm-pagination-" + tabKey);
      var tabCount = root.querySelector("#scm-" + tabKey + "-count");
      var tabSpinner = root.querySelector("#scm-spinner-" + tabKey);
      var tabClear = root.querySelector("#scm-clear-" + tabKey);
      var pageInput = tabForm
        ? tabForm.querySelector("input[name$='page']")
        : null;
      var tabCotizacionSelect = tabForm
        ? tabForm.querySelector("[name$='cotizacion']")
        : null;
      var tabPanel = tabCards
        ? tabCards.closest(".scm-open-topic-panel") ||
          tabCards.closest(".scm-admin-activity-panel") ||
          tabCards.closest(".scm-tab-panel")
        : null;

      if (!tabForm || !tabCards || !ajaxUrl || !action) {
        return null;
      }

      function fetchTab(fd) {
        fd.append("action", action);
        fd.append("nonce", nonce);
        fd.append("config", JSON.stringify(config));

        if (tabSpinner) {
          tabSpinner.classList.add("active");
        }
        setListLoading(tabCards, true, "Cargando tareas...");
        tabForm.classList.add("scm-loading");

        return fetch(ajaxUrl, {
          method: "POST",
          body: fd,
          credentials: "same-origin",
        })
          .then(function (r) {
            return r.json();
          })
          .then(function (json) {
            if (!json || !json.success) {
              return;
            }
            var d = json.data || {};
            tabCards.innerHTML = d.cards || "";
            if (tabPagination) {
              tabPagination.innerHTML = d.pagination || "";
            }
            if (tabCount) {
              tabCount.textContent = d.count || "0";
            }
            if (tabPanel) {
              tabPanel.setAttribute("data-scm-loaded", "1");
            }
            updateGenericKPI(tabKey, "total", d.kpi_total || "0");
            if (tabKey === "cotizaciones_mantenimiento") {
              updateGenericKPI(tabKey, "enviadas", d.kpi_enviadas || "0");
              updateGenericKPI(
                tabKey,
                "no-enviadas",
                d.kpi_no_enviadas || "0",
              );
              updateGenericKPI(tabKey, "aprobadas", d.kpi_aprobadas || "0");
              updateGenericKPI(
                tabKey,
                "desaprobadas",
                d.kpi_desaprobadas || "0",
              );
            }
            updateGenericKPI(tabKey, "con-cotz", d.kpi_con_cotz || "0");
            updateGenericKPI(tabKey, "sin-cotz", d.kpi_sin_cotz || "0");
            updateGenericKPI(tabKey, "con-prev", d.kpi_con_prev || "0");
            updateGenericKPI(tabKey, "sin-prev", d.kpi_sin_prev || "0");
            if (tabKey === "entrega") {
              updateGenericKPI(
                tabKey,
                "con-rev-entrega",
                d.kpi_con_rev_entrega || "0",
              );
              updateGenericKPI(
                tabKey,
                "sin-rev-entrega",
                d.kpi_sin_rev_entrega || "0",
              );
              updateGenericKPI(
                tabKey,
                "con-inventario",
                d.kpi_con_inventario || "0",
              );
              updateGenericKPI(
                tabKey,
                "sin-inventario",
                d.kpi_sin_inventario || "0",
              );
            }
            if (tabKey === "recibo") {
              updateGenericKPI(tabKey, "con-cita", d.kpi_con_cita || "0");
              updateGenericKPI(tabKey, "sin-cita", d.kpi_sin_cita || "0");
              updateGenericKPI(
                tabKey,
                "con-rev-recibo",
                d.kpi_con_rev_recibo || "0",
              );
              updateGenericKPI(
                tabKey,
                "sin-rev-recibo",
                d.kpi_sin_rev_recibo || "0",
              );
            }
            if (
              ["contractual", "contable", "certificaciones"].includes(tabKey)
            ) {
              updateGenericKPI(tabKey, "nuevo", d.kpi_nuevo || "0");
              updateGenericKPI(tabKey, "en-proceso", d.kpi_en_proceso || "0");
            }
            updateGenericKPI(tabKey, "avg-first", d.kpi_avg_first_h || "-");
            updateGenericKPI(tabKey, "avg-stale", d.kpi_avg_stale_h || "-");
            updateGenericKPI(
              tabKey,
              "magnitud-critico",
              d.kpi_magnitud_critico || "0",
            );
            updateGenericKPI(
              tabKey,
              "magnitud-alto",
              d.kpi_magnitud_alto || "0",
            );
            updateGenericKPI(
              tabKey,
              "magnitud-medio",
              d.kpi_magnitud_medio || "0",
            );
            updateGenericKPI(
              tabKey,
              "magnitud-bajo",
              d.kpi_magnitud_bajo || "0",
            );
            updateGenericKPI(tabKey, "danos-si", d.kpi_danos_si || "0");
            updateGenericKPI(tabKey, "danos-no", d.kpi_danos_no || "0");
            applyRevisionKpiVisibility(
              "scm-" + tabKey + "-",
              d.kpi_con_prev,
              d.kpi_sin_prev,
            );
            applyBinaryFilterKpiVisibility(
              "scm-" + tabKey + "-",
              tabForm.querySelector("[name$='cotizacion']")
                ? tabForm.querySelector("[name$='cotizacion']").value
                : "",
              "con-cotz",
              "sin-cotz",
            );
          })
          .catch(function (err) {
            console.error("SCM " + tabKey + " error:", err);
          })
          .finally(function () {
            if (tabSpinner) {
              tabSpinner.classList.remove("active");
            }
            setListLoading(tabCards, false);
            tabForm.classList.remove("scm-loading");
          });
      }

      tabForm.addEventListener("submit", function (e) {
        e.preventDefault();
        if (pageInput) {
          pageInput.value = "1";
        }
        fetchTab(new FormData(tabForm));
      });

      var tabCotizacionSelect = tabForm.querySelector("[name$='cotizacion']");
      if (tabCotizacionSelect) {
        tabCotizacionSelect.addEventListener("change", function () {
          if (pageInput) {
            pageInput.value = "1";
          }
          applyCotizacionDependentFilters(tabForm, tabCotizacionSelect);
          applyBinaryFilterKpiVisibility(
            "scm-" + tabKey + "-",
            tabCotizacionSelect.value,
            "con-cotz",
            "sin-cotz",
          );
          fetchTab(new FormData(tabForm));
        });
      }
      tabForm
        .querySelectorAll(
          ".scm-cotizacion-dependent select, .scm-cotizacion-dependent input",
        )
        .forEach(function (field) {
          field.addEventListener("change", function () {
            if (pageInput) {
              pageInput.value = "1";
            }
            fetchTab(new FormData(tabForm));
          });
        });
      tabForm.querySelectorAll("select.scm-select").forEach(function (select) {
        if (
          select === tabCotizacionSelect ||
          (select.closest && select.closest(".scm-cotizacion-dependent"))
        ) {
          return;
        }
        select.addEventListener("change", function () {
          if (pageInput) {
            pageInput.value = "1";
          }
          fetchTab(new FormData(tabForm));
        });
      });

      if (tabClear) {
        tabClear.addEventListener("click", function () {
          tabForm.querySelectorAll("select").forEach(function (s) {
            s.selectedIndex = 0;
          });
          tabForm
            .querySelectorAll("input[type='text'], input[type='date']")
            .forEach(function (i) {
              i.value = "";
            });
          if (pageInput) {
            pageInput.value = "1";
          }
          applyBinaryFilterKpiVisibility(
            "scm-" + tabKey + "-",
            "",
            "con-cotz",
            "sin-cotz",
          );
          if (tabCotizacionSelect) {
            applyCotizacionDependentFilters(tabForm, tabCotizacionSelect);
          }
          fetchTab(new FormData(tabForm));
        });
      }

      applyBinaryFilterKpiVisibility(
        "scm-" + tabKey + "-",
        tabCotizacionSelect ? tabCotizacionSelect.value : "",
        "con-cotz",
        "sin-cotz",
      );
      if (tabCotizacionSelect) {
        applyCotizacionDependentFilters(tabForm, tabCotizacionSelect);
      }

      if (tabPagination) {
        tabPagination.addEventListener("click", function (e) {
          var pageBtn =
            e.target && e.target.closest
              ? e.target.closest(".scm-page-btn-generic")
              : null;
          if (!pageBtn || pageBtn.disabled) {
            return;
          }
          e.preventDefault();
          e.stopPropagation();
          if (pageInput) {
            pageInput.value = String(pageBtn.getAttribute("data-page") || "1");
          }
          fetchTab(new FormData(tabForm));
        });
      }

      return { fetchTab: fetchTab, form: tabForm };
    }

    function makeStatusFetcher(statusPanel) {
      var statusKey = statusPanel
        ? statusPanel.getAttribute("data-status-key") || ""
        : "";
      var bucket = statusPanel
        ? statusPanel.getAttribute("data-status-bucket") || ""
        : "";
      var topic = statusPanel
        ? statusPanel.getAttribute("data-status-topic") || ""
        : "";
      var tabForm = statusKey
        ? root.querySelector("#scm-form-" + statusKey)
        : null;
      var tabCards = statusKey
        ? root.querySelector("#scm-status-cards-" + statusKey)
        : null;
      var tabPagination = statusKey
        ? root.querySelector("#scm-status-pagination-" + statusKey)
        : null;
      var tabCount = statusKey
        ? root.querySelector("#scm-" + statusKey + "-count")
        : null;
      var tabSpinner = statusKey
        ? root.querySelector("#scm-spinner-" + statusKey)
        : null;
      var tabClear = statusKey
        ? root.querySelector("#scm-clear-" + statusKey)
        : null;
      var pageInput = tabForm
        ? tabForm.querySelector("input[name$='page']")
        : null;
      var tabCotizacionSelect = tabForm
        ? tabForm.querySelector("[name$='cotizacion']")
        : null;

      if (
        !statusKey ||
        !tabForm ||
        !tabCards ||
        !ajaxUrl ||
        !actionStatusTickets
      ) {
        return null;
      }

      function fetchTab(fd) {
        fd.append("action", actionStatusTickets);
        fd.append("nonce", nonce);
        fd.append("config", JSON.stringify(config));
        fd.append("bucket", bucket);
        fd.append("topic", topic);

        if (tabSpinner) {
          tabSpinner.classList.add("active");
        }
        setListLoading(tabCards, true, "Cargando vista...");
        tabForm.classList.add("scm-loading");

        return fetch(ajaxUrl, {
          method: "POST",
          body: fd,
          credentials: "same-origin",
        })
          .then(function (r) {
            return r.json();
          })
          .then(function (json) {
            if (!json || !json.success) {
              throw new Error(
                (json && json.data && json.data.message) ||
                  "No se pudo cargar la vista.",
              );
            }
            var d = json.data || {};
            tabCards.innerHTML = d.cards || "";
            if (tabPagination) {
              tabPagination.innerHTML = d.pagination || "";
            }
            if (tabCount) {
              tabCount.textContent = d.count || d.kpi_total || "0";
            }
            if (statusPanel) {
              statusPanel.setAttribute("data-scm-loaded", "1");
            }
          })
          .catch(function (err) {
            console.error("SCM status tareas error:", err);
            showToast("error", err.message || "No se pudo cargar la vista.");
          })
          .finally(function () {
            if (tabSpinner) {
              tabSpinner.classList.remove("active");
            }
            setListLoading(tabCards, false);
            tabForm.classList.remove("scm-loading");
          });
      }

      tabForm.addEventListener("submit", function (e) {
        e.preventDefault();
        if (pageInput) {
          pageInput.value = "1";
        }
        fetchTab(new FormData(tabForm));
      });

      if (tabClear) {
        tabClear.addEventListener("click", function () {
          tabForm.querySelectorAll("select").forEach(function (s) {
            s.selectedIndex = 0;
          });
          tabForm
            .querySelectorAll("input[type='text'], input[type='date']")
            .forEach(function (i) {
              if (!i.readOnly) {
                i.value = "";
              }
            });
          if (pageInput) {
            pageInput.value = "1";
          }
          if (tabCotizacionSelect) {
            applyCotizacionDependentFilters(tabForm, tabCotizacionSelect);
          }
          fetchTab(new FormData(tabForm));
        });
      }

      if (tabCotizacionSelect) {
        tabCotizacionSelect.addEventListener("change", function () {
          if (pageInput) {
            pageInput.value = "1";
          }
          applyCotizacionDependentFilters(tabForm, tabCotizacionSelect);
          fetchTab(new FormData(tabForm));
        });
        applyCotizacionDependentFilters(tabForm, tabCotizacionSelect);
      }
      tabForm
        .querySelectorAll(
          ".scm-cotizacion-dependent select, .scm-cotizacion-dependent input",
        )
        .forEach(function (field) {
          field.addEventListener("change", function () {
            if (pageInput) {
              pageInput.value = "1";
            }
            fetchTab(new FormData(tabForm));
          });
        });
      tabForm.querySelectorAll("select.scm-select").forEach(function (select) {
        if (
          select === tabCotizacionSelect ||
          (select.closest && select.closest(".scm-cotizacion-dependent"))
        ) {
          return;
        }
        select.addEventListener("change", function () {
          if (pageInput) {
            pageInput.value = "1";
          }
          fetchTab(new FormData(tabForm));
        });
      });

      if (tabPagination) {
        tabPagination.addEventListener("click", function (e) {
          var pageBtn =
            e.target && e.target.closest
              ? e.target.closest(".scm-page-btn")
              : null;
          if (!pageBtn || pageBtn.disabled) {
            return;
          }
          e.preventDefault();
          e.stopPropagation();
          if (pageInput) {
            pageInput.value = String(pageBtn.getAttribute("data-page") || "1");
          }
          fetchTab(new FormData(tabForm));
        });
      }

      return { fetchTab: fetchTab, form: tabForm };
    }

    root.querySelectorAll(".scm-status-topic-panel").forEach(function (panel) {
      var statusFetcher = makeStatusFetcher(panel);
      if (statusFetcher) {
        tabFetchers[panel.getAttribute("data-status-key") || ""] =
          statusFetcher;
      }
    });

    root
      .querySelectorAll(".scm-status-bucket[data-status-bucket]")
      .forEach(function (bucketWrap) {
      var tabs = bucketWrap.querySelectorAll(".scm-status-topic-tab");
      var panels = bucketWrap.querySelectorAll(".scm-status-topic-panel");
      tabs.forEach(function (tab) {
        tab.addEventListener("click", function () {
          var target = tab.getAttribute("data-status-target") || "";
          tabs.forEach(function (item) {
            item.classList.toggle(
              "active",
              item.getAttribute("data-status-target") === target,
            );
          });
          panels.forEach(function (panel) {
            panel.classList.toggle(
              "active",
              panel.getAttribute("data-status-key") === target,
            );
          });
          loadStatusPanelIfNeeded(
            bucketWrap.querySelector(
              '.scm-status-topic-panel[data-status-key="' + target + '"]',
            ),
          );
        });
      });
    });

    function initContractsPanel() {
      var wrap = root.querySelector("[data-scm-contracts]");
      if (
        !wrap ||
        (!actionContratosArrendamiento && !actionContratosArrendamientoFallback)
      ) {
        return;
      }

      function activePanel() {
        return wrap.querySelector(".scm-contract-panel.active");
      }

      function fetchContracts(panel) {
        if (!panel) {
          return Promise.resolve();
        }
        var bucket = panel.getAttribute("data-contract-panel") || "";
        var form = panel.querySelector("form.sca_form");
        var table = panel.querySelector("[data-contract-table]");
        var pagination = panel.querySelector("[data-contract-pagination]");
        var countEl = panel.querySelector("[data-contract-count]");
        var spinner = panel.querySelector(".scm-spinner");
        if (!bucket || !form || !table) {
          return Promise.resolve();
        }
        function buildRequest(actionName, asFallback) {
          var fd = new FormData(form);
          fd.append("action", actionName);
          fd.append("nonce", nonce);
          fd.append("bucket", bucket);
          if (asFallback) {
            fd.append("pending_scope", "contratos_arrendamiento");
          }
          return fd;
        }

        function requestContracts(actionName, asFallback) {
          return fetch(ajaxUrl, {
            method: "POST",
            body: buildRequest(actionName, asFallback),
            credentials: "same-origin",
          }).then(function (r) {
            return r.json();
          });
        }

        if (spinner) spinner.classList.add("active");
        form.classList.add("scm-loading");
        var primaryAction =
          actionContratosArrendamiento || actionContratosArrendamientoFallback;
        var primaryIsFallback = !actionContratosArrendamiento;
        return requestContracts(primaryAction, primaryIsFallback)
          .then(function (json) {
            if (!json || !json.success) {
              var message =
                (json && json.data && json.data.message) ||
                "No se pudieron cargar los contratos.";
              if (
                actionContratosArrendamientoFallback &&
                actionContratosArrendamientoFallback !== primaryAction &&
                /desconocid/i.test(message)
              ) {
                return requestContracts(
                  actionContratosArrendamientoFallback,
                  true,
                );
              }
              throw new Error(
                message,
              );
            }
            return json;
          })
          .then(function (json) {
            if (!json || !json.success) {
              throw new Error(
                (json && json.data && json.data.message) ||
                  "No se pudieron cargar los contratos.",
              );
            }
            var data = json.data || {};
            table.innerHTML = data.table_html || "";
            if (pagination) {
              pagination.innerHTML = data.pagination_html || "";
            }
            if (countEl) {
              countEl.textContent = data.count || "0";
            }
            var headerCount = root.querySelector("#sca-kpi-count");
            if (headerCount) {
              headerCount.textContent = data.count || "0";
            }
            panel.setAttribute("data-scm-loaded", "1");
          })
          .catch(function (err) {
            showToast(
              "error",
              err && err.message
                ? err.message
                : "No se pudieron cargar los contratos.",
            );
          })
          .finally(function () {
            if (spinner) spinner.classList.remove("active");
            form.classList.remove("scm-loading");
          });
      }

      function loadActiveContracts(force) {
        var panel = activePanel();
        if (!panel) {
          return Promise.resolve();
        }
        if (!force && panel.getAttribute("data-scm-loaded") === "1") {
          return Promise.resolve();
        }
        return fetchContracts(panel);
      }

      wrap.querySelectorAll(".scm-contract-tab").forEach(function (tab) {
        tab.addEventListener("click", function () {
          var bucket = tab.getAttribute("data-contract-bucket") || "";
          wrap.querySelectorAll(".scm-contract-tab").forEach(function (item) {
            item.classList.toggle(
              "active",
              item.getAttribute("data-contract-bucket") === bucket,
            );
          });
          wrap.querySelectorAll(".scm-contract-panel").forEach(function (panel) {
            panel.classList.toggle(
              "active",
              panel.getAttribute("data-contract-panel") === bucket,
            );
          });
          loadActiveContracts(false);
        });
      });

      wrap.querySelectorAll("form.sca_form").forEach(function (form) {
        form.addEventListener("submit", function (e) {
          e.preventDefault();
          var page = form.querySelector('input[name="sca_page"]');
          if (page) page.value = "1";
          fetchContracts(form.closest(".scm-contract-panel"));
        });
      });

      wrap.addEventListener("click", function (e) {
        var clear = e.target.closest("[data-contract-clear]");
        if (clear) {
          e.preventDefault();
          var panel = clear.closest(".scm-contract-panel");
          var form = panel ? panel.querySelector("form.sca_form") : null;
          if (form) {
            form
              .querySelectorAll("input[type='text'], input[type='date']")
              .forEach(function (input) {
                input.value = "";
              });
            form.querySelectorAll("select").forEach(function (select) {
              select.selectedIndex = 0;
            });
            var page = form.querySelector('input[name="sca_page"]');
            if (page) page.value = "1";
          }
          fetchContracts(panel);
          return;
        }

        var pageBtn = e.target.closest(".scm-page-btn-contracts");
        if (pageBtn && !pageBtn.disabled) {
          e.preventDefault();
          var pagePanel = pageBtn.closest(".scm-contract-panel");
          var pageForm = pagePanel ? pagePanel.querySelector("form.sca_form") : null;
          var pageInput = pageForm
            ? pageForm.querySelector('input[name="sca_page"]')
            : null;
          if (pageInput) {
            pageInput.value = String(pageBtn.getAttribute("data-page") || "1");
          }
          fetchContracts(pagePanel);
        }
      });

      var contractsMainTab = root.querySelector(
        '.scm-tab[data-tab="scm-panel-contratos-arrendamiento"]',
      );
      if (contractsMainTab) {
        contractsMainTab.addEventListener("click", function () {
          window.setTimeout(function () {
            loadActiveContracts(false);
          }, 0);
        });
      }

      root.addEventListener("scm:contracts-refresh", function () {
        loadActiveContracts(true);
      });

      if (
        root.querySelector("#scm-panel-contratos-arrendamiento.active")
      ) {
        loadActiveContracts(false);
      }
    }

    initContractsPanel();

    function submitCotizacionAction(formData, action, errorMessage) {
      if (!ajaxUrl || !action) {
        showToast("error", "Accion no disponible.");
        return Promise.resolve();
      }
      formData.append("action", action);
      formData.append("nonce", nonce);
      return fetch(ajaxUrl, {
        method: "POST",
        body: formData,
        credentials: "same-origin",
      })
        .then(function (r) {
          return r.json();
        })
        .then(function (json) {
          if (!json || !json.success) {
            throw new Error(
              (json && json.data && json.data.message) || errorMessage,
            );
          }
          var message =
            (json.data && json.data.message) || "Accion realizada.";
          showToast("success", message);
          return refreshActiveTab();
        })
        .catch(function (err) {
          showToast("error", err.message || errorMessage);
        });
    }

    root.addEventListener("click", function (e) {
      var ordersBtn =
        e.target && e.target.closest
          ? e.target.closest("[data-scm-view-cotizacion-orders]")
          : null;
      if (ordersBtn) {
        e.preventDefault();
        var card = ordersBtn.closest(".scm-cotizacion-card");
        var source = card ? card.querySelector(".scm-cotizacion-orders-source") : null;
        if (window.Swal) {
          window.Swal.fire({
            title: "Ordenes de la cotizacion",
            html: source ? source.innerHTML : "Sin ordenes registradas.",
            width: 780,
            confirmButtonText: "Cerrar",
          });
        } else {
          showToast("info", source ? source.textContent : "Sin ordenes registradas.");
        }
        return;
      }

      var responseBtn =
        e.target && e.target.closest
          ? e.target.closest("[data-scm-cotizacion-response-standalone]")
          : null;
      if (responseBtn) {
        e.preventDefault();
        var ticketPk = responseBtn.getAttribute("data-ticket-pk") || "";
        if (!ticketPk) {
          showToast("error", "No se encontro la tarea de la cotizacion.");
          return;
        }
        if (!window.Swal) {
          showToast("error", "No se pudo abrir el popup de respuesta.");
          return;
        }
        window.Swal.fire({
          title: "Responder cotizacion",
          html:
            '<label class="scm-seg-field"><span>Respuesta</span><select id="swal-cot-estado" class="select select-bordered select-sm scm-select"><option value="">Elige una respuesta</option><option value="Aprobada">Aprobada</option><option value="Desaprobada">Desaprobada</option></select></label>' +
            '<label class="scm-seg-field" id="swal-cot-motivo-wrap" style="display:none;"><span>Motivo</span><select id="swal-cot-motivo" class="select select-bordered select-sm scm-select"><option value="">Elige un motivo</option><option value="Por costo">Por costo</option><option value="Ejecucción por cuenta propia">Ejecucción por cuenta propia</option></select></label>' +
            '<label class="scm-seg-field" id="swal-cot-fin-wrap" style="display:none;"><span>Financiacion</span><select id="swal-cot-fin" class="select select-bordered select-sm scm-select"><option value="">No aplica / sin respuesta</option><option value="Si">Si</option><option value="No">No</option></select></label>' +
            '<label class="scm-seg-field"><span>Observaciones</span><textarea id="swal-cot-observacion" class="textarea textarea-bordered" rows="5">Ninguna</textarea></label>',
          width: 620,
          showCancelButton: true,
          allowOutsideClick: false,
          allowEscapeKey: false,
          confirmButtonText: "Guardar y enviar",
          cancelButtonText: "Cancelar",
          didOpen: function () {
            var estado = document.getElementById("swal-cot-estado");
            var motivoWrap = document.getElementById("swal-cot-motivo-wrap");
            var finWrap = document.getElementById("swal-cot-fin-wrap");
            if (estado) {
              estado.addEventListener("change", function () {
                var isNo = estado.value === "Desaprobada";
                var isYes = estado.value === "Aprobada";
                if (motivoWrap) motivoWrap.style.display = isNo ? "" : "none";
                if (finWrap) finWrap.style.display = isYes ? "" : "none";
              });
            }
          },
          preConfirm: function () {
            var estado = document.getElementById("swal-cot-estado");
            var motivo = document.getElementById("swal-cot-motivo");
            if (!estado || !estado.value) {
              window.Swal.showValidationMessage("Elige una respuesta.");
              return false;
            }
            if (estado.value === "Desaprobada" && (!motivo || !motivo.value)) {
              window.Swal.showValidationMessage("Elige el motivo.");
              return false;
            }
            return true;
          },
        }).then(function (res) {
          if (!res.isConfirmed) return;
          var fd = new FormData();
          fd.append("ticket_pk", ticketPk);
          fd.append("estado", document.getElementById("swal-cot-estado").value || "");
          fd.append("motivo", document.getElementById("swal-cot-motivo").value || "");
          fd.append("financiacion", document.getElementById("swal-cot-fin").value || "");
          fd.append(
            "observacion",
            document.getElementById("swal-cot-observacion").value || "Ninguna",
          );
          fd.append("notify_recipients_present", "1");
          fd.append("notify_recipients[]", "none");
          submitCotizacionAction(
            fd,
            actionCotizacionResponse,
            "Error enviando respuesta de cotizacion.",
          );
        });
        return;
      }

      var deleteBtn =
        e.target && e.target.closest
          ? e.target.closest("[data-scm-delete-cotizacion]")
          : null;
      if (deleteBtn) {
        e.preventDefault();
        var cotizacionId = deleteBtn.getAttribute("data-cotizacion-id") || "";
        if (!cotizacionId || !window.Swal) {
          showToast("error", "No se pudo abrir el formulario.");
          return;
        }
        window.Swal.fire({
          title: "Eliminar cotizacion",
          html:
            '<label class="scm-seg-field"><span>Motivo</span><select id="swal-del-motivo" class="select select-bordered select-sm scm-select"><option value="">Elige una opcion</option><option value="Por costo">Por costo</option><option value="Ejecucción por cuenta propia">Ejecucción por cuenta propia</option><option value="Duplicada">Duplicada</option><option value="Error de registro">Error de registro</option></select></label>' +
            '<label class="scm-seg-field"><span>Observaciones a la cotizacion</span><textarea id="swal-del-observacion" class="textarea textarea-bordered" rows="5" placeholder="Por si tiene una observacion con respecto a la cotizacion presentada."></textarea></label>',
          icon: "warning",
          showCancelButton: true,
          allowOutsideClick: false,
          allowEscapeKey: false,
          confirmButtonText: "Eliminar cotizacion",
          cancelButtonText: "Cancelar",
          preConfirm: function () {
            var motivo = document.getElementById("swal-del-motivo");
            if (!motivo || !motivo.value) {
              window.Swal.showValidationMessage("Selecciona el motivo.");
              return false;
            }
            return true;
          },
        }).then(function (res) {
          if (!res.isConfirmed) return;
          var fd = new FormData();
          fd.append("id_cotizacion", cotizacionId);
          fd.append("motivo", document.getElementById("swal-del-motivo").value || "");
          fd.append(
            "observacion",
            document.getElementById("swal-del-observacion").value || "",
          );
          submitCotizacionAction(
            fd,
            actionDeleteCotizacion,
            "Error eliminando cotizacion.",
          );
        });
      }
    });

    var genericTabKeys = [
      { key: "entrega", action: actions.entrega || "" },
      { key: "preventiva", action: actions.preventiva || "" },
      { key: "recibo", action: actions.recibo || "" },
      { key: "contable", action: actions.contable || "" },
      { key: "certificaciones", action: actions.certificaciones || "" },
      { key: "contractual", action: actions.contractual || "" },
      { key: "mis_tickets", action: actionMyTickets || "" },
      {
        key: "cotizaciones_mantenimiento",
        action: actionCotizacionesMantenimiento || "",
      },
    ];

    genericTabKeys.forEach(function (t) {
      if (t.action) {
        var f = makeTabFetcher(t.key, t.action);
        if (f) {
          tabFetchers[t.key] = f;
        }
      }
    });

    // Seguimiento form
    function loadPanelOnce(panel, fetcherKey) {
      if (!panel || !fetcherKey || !tabFetchers[fetcherKey]) {
        return Promise.resolve();
      }
      if (panel.getAttribute("data-scm-loaded") === "1") {
        return Promise.resolve();
      }
      if (panel.getAttribute("data-scm-loading") === "1") {
        return Promise.resolve();
      }
      var fetcher = tabFetchers[fetcherKey];
      if (!fetcher || !fetcher.form) {
        return Promise.resolve();
      }
      panel.setAttribute("data-scm-loading", "1");
      return fetcher
        .fetchTab(new FormData(fetcher.form))
        .finally(function () {
          panel.setAttribute("data-scm-loading", "0");
        });
    }

    function loadOpenTopicPanelIfNeeded(panel) {
      if (!panel) {
        return Promise.resolve();
      }
      var key = panel.getAttribute("data-open-topic") || "";
      if (!key || key === "mant") {
        return Promise.resolve();
      }
      return loadPanelOnce(panel, key);
    }

    function loadStatusPanelIfNeeded(panel) {
      if (!panel) {
        return Promise.resolve();
      }
      return loadPanelOnce(panel, panel.getAttribute("data-status-key") || "");
    }

    function loadActiveLazyPanel() {
      var activePanel = root.querySelector(".scm-tab-panel.active");
      if (!activePanel) {
        return Promise.resolve();
      }
      if (activePanel.id === "scm-panel-abiertos") {
        return loadOpenTopicPanelIfNeeded(
          activePanel.querySelector(".scm-open-topic-panel.active"),
        );
      }
      if (
        activePanel.id === "scm-panel-postergados" ||
        activePanel.id === "scm-panel-cerrados"
      ) {
        return loadStatusPanelIfNeeded(
          activePanel.querySelector(".scm-status-topic-panel.active"),
        );
      }
      if (activePanel.id === "scm-panel-mis-tickets") {
        return loadPanelOnce(activePanel, "mis_tickets");
      }
      if (activePanel.id === "scm-panel-cotizaciones-mantenimiento") {
        return loadPanelOnce(activePanel, "cotizaciones_mantenimiento");
      }
      if (activePanel.id === "scm-panel-actividades-administrativas") {
        var activeAdministrativePanel = activePanel.querySelector(
          ".scm-admin-activity-panel.active",
        );
        var administrativeKey = administrativeActivityKeyFromPanelId(
          activeAdministrativePanel ? activeAdministrativePanel.id : "",
        );
        if (
          activeAdministrativePanel &&
          administrativeKey === "cotizaciones_mantenimiento"
        ) {
          return loadPanelOnce(activeAdministrativePanel, administrativeKey);
        }
        if (
          activeAdministrativePanel &&
          administrativeKey === "calendario_actividades"
        ) {
          initCalendarPanel();
        }
        if (
          activeAdministrativePanel &&
          administrativeKey === "notificaciones"
        ) {
          return initAdminNotificationsPanel(false);
        }
      }
      return Promise.resolve();
    }

    root.querySelectorAll(".scm-admin-activity-tab").forEach(function (tab) {
      tab.addEventListener("click", function () {
        var target = tab.getAttribute("data-admin-activity-target") || "";
        var parentPanel = tab.closest("#scm-panel-actividades-administrativas");
        if (!target || !parentPanel) {
          return;
        }
        parentPanel
          .querySelectorAll(".scm-admin-activity-tab")
          .forEach(function (item) {
            item.classList.toggle("active", item === tab);
          });
        parentPanel
          .querySelectorAll(".scm-admin-activity-panel")
          .forEach(function (panel) {
            panel.classList.toggle("active", panel.id === target);
          });
        window.setTimeout(loadActiveLazyPanel, 0);
      });
    });

    root.querySelectorAll(".scm-open-topic-tab").forEach(function (tab) {
      tab.addEventListener("click", function () {
        window.setTimeout(loadActiveLazyPanel, 0);
      });
    });

    root.querySelectorAll(".scm-tab[data-tab]").forEach(function (tab) {
      tab.addEventListener("click", function () {
        window.setTimeout(loadActiveLazyPanel, 0);
      });
    });

    loadActiveLazyPanel();

    root.addEventListener("submit", function (e) {
      var segForm = e.target;
      if (
        !segForm ||
        !segForm.classList ||
        !segForm.classList.contains("scm-seg-form")
      ) {
        return;
      }
      e.preventDefault();

      var btn = segForm.querySelector("button[type='submit']");
      var msg = segForm.querySelector(".scm-seg-msg");
      var estadoCotizacion = segForm.querySelector("select[name='estado_cotizacion']");
      var motivoCotizacion = segForm.querySelector("select[name='motivo_cotizacion']");
      if (
        estadoCotizacion &&
        estadoCotizacion.value === "Desaprobada" &&
        motivoCotizacion &&
        !motivoCotizacion.value
      ) {
        if (msg) {
          msg.textContent = "Elige el motivo de la desaprobacion.";
          msg.classList.add("error");
        }
        showToast("error", "Elige el motivo de la desaprobacion.");
        motivoCotizacion.focus();
        return;
      }
      if (btn) {
        btn.disabled = true;
      }
      if (msg) {
        msg.textContent = "Guardando...";
        msg.classList.remove("error");
      }

      var fd = new FormData(segForm);
      fd.append("action", actionSeg);
      fd.append("nonce", nonce);

      fetch(ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" })
        .then(function (r) {
          return r.json();
        })
        .then(function (json) {
          if (!json || !json.success) {
            var errText =
              json && json.data
                ? json.data.message || json.data
                : "No se pudo guardar.";
            throw new Error(errText);
          }
          if (msg) {
            msg.textContent =
              json.data && json.data.message
                ? json.data.message
                : "Seguimiento guardado.";
            msg.classList.remove("error");
          }
          segForm.reset();
          updateInlineCotizacionResponseFields(segForm);
          showToast(
            "success",
            json.data && json.data.message
              ? json.data.message
              : "Seguimiento guardado.",
          );
          refreshCaseAfterSave(fd.get("ticket_pk"), segForm);
        })
        .catch(function (err) {
          if (msg) {
            msg.textContent =
              err && err.message ? err.message : "Error guardando seguimiento.";
            msg.classList.add("error");
          }
          showToast(
            "error",
            err && err.message ? err.message : "Error guardando seguimiento.",
          );
        })
        .finally(function () {
          if (btn) {
            btn.disabled = false;
          }
        });
    });

    root.addEventListener("change", function (e) {
      var target = e.target;
      if (
        target &&
        target.matches &&
        target.matches("select[name='estado_cotizacion']")
      ) {
        updateInlineCotizacionResponseFields(
          target.closest("[data-scm-cotizacion-response-fields]") ||
            target.closest(".scm-seg-form"),
        );
      }
    });

    root.addEventListener("submit", function (e) {
      var noteForm = e.target;
      if (
        !noteForm ||
        !noteForm.classList ||
        !noteForm.classList.contains("scm-note-form")
      ) {
        return;
      }
      e.preventDefault();

      var btn = noteForm.querySelector("button[type='submit']");
      var msg = noteForm.querySelector(".scm-seg-msg");
      if (btn) {
        btn.disabled = true;
      }
      if (msg) {
        msg.textContent = "Guardando...";
        msg.classList.remove("error");
      }

      var fd = new FormData(noteForm);
      fd.append("action", actionNote);
      fd.append("nonce", nonce);

      fetch(ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" })
        .then(function (r) {
          return r.json();
        })
        .then(function (json) {
          if (!json || !json.success) {
            var errText =
              json && json.data
                ? json.data.message || json.data
                : "No se pudo guardar.";
            throw new Error(errText);
          }
          if (msg) {
            msg.textContent =
              json.data && json.data.message
                ? json.data.message
                : "Nota guardada.";
            msg.classList.remove("error");
          }
          noteForm.reset();
          showToast(
            "success",
            json.data && json.data.message
              ? json.data.message
              : "Nota guardada.",
          );
          refreshCaseAfterSave(fd.get("ticket_pk"), noteForm);
        })
        .catch(function (err) {
          if (msg) {
            msg.textContent =
              err && err.message ? err.message : "Error guardando nota.";
            msg.classList.add("error");
          }
          showToast(
            "error",
            err && err.message ? err.message : "Error guardando nota.",
          );
        })
        .finally(function () {
          if (btn) {
            btn.disabled = false;
          }
        });
    });

    function bindCasePostForm(e, formClass, actionName, fallbackMessage) {
      var postForm = e.target;
      if (
        !postForm ||
        !postForm.classList ||
        !postForm.classList.contains(formClass)
      ) {
        return false;
      }
      e.preventDefault();
      var btn = postForm.querySelector("button[type='submit']");
      var msg = postForm.querySelector(".scm-seg-msg");
      if (btn) btn.disabled = true;
      if (msg) {
        msg.textContent = "Enviando...";
        msg.classList.remove("error");
      }

      var fd = new FormData(postForm);
      fd.append("action", actionName);
      fd.append("nonce", nonce);
      fetch(ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" })
        .then(function (r) {
          return r.json();
        })
        .then(function (json) {
          if (!json || !json.success) {
            var errText =
              json && json.data
                ? json.data.message || json.data
                : fallbackMessage;
            throw new Error(errText);
          }
          if (msg) {
            msg.textContent =
              json.data && json.data.message ? json.data.message : "Guardado.";
          }
          postForm.reset();
          showToast(
            "success",
            json.data && json.data.message ? json.data.message : "Guardado.",
          );
          refreshCaseAfterSave(fd.get("ticket_pk"), postForm);
        })
        .catch(function (err) {
          if (msg) {
            msg.textContent =
              err && err.message ? err.message : fallbackMessage;
            msg.classList.add("error");
          }
          showToast(
            "error",
            err && err.message ? err.message : fallbackMessage,
          );
        })
        .finally(function () {
          if (btn) btn.disabled = false;
        });
      return true;
    }

    // Ninguno ↔ otros destinatarios: exclusión mutua en cualquier fieldset de notificaciones
    root.addEventListener("change", function (e) {
      var input = e.target;
      if (!input || input.name !== "notify_recipients[]") return;
      var fieldset = input.closest(".scm-notify-targets");
      if (!fieldset) return;
      if (input.value === "none" && input.checked) {
        fieldset
          .querySelectorAll('input[name="notify_recipients[]"]')
          .forEach(function (cb) {
            if (cb !== input) cb.checked = false;
          });
      } else if (input.value !== "none" && input.checked) {
        var noneInput = fieldset.querySelector(
          'input[name="notify_recipients[]"][value="none"]',
        );
        if (noneInput) noneInput.checked = false;
      }
    });

    root.addEventListener("submit", function (e) {
      var adminForm = e.target;
      if (
        !adminForm ||
        !adminForm.classList ||
        !adminForm.classList.contains("scm-admin-ticket-form")
      ) {
        return;
      }
      e.preventDefault();

      var btn = adminForm.querySelector("button[type='submit']");
      var msg = adminForm.querySelector(".scm-seg-msg");
      if (btn) btn.disabled = true;
      if (msg) {
        msg.textContent = "Creando tarea...";
        msg.classList.remove("error");
      }

      var fd = new FormData(adminForm);
      fd.append("action", actionCrearTicketAdministrativo);
      fd.append("nonce", nonce);

      fetch(ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" })
        .then(function (r) {
          return r.json();
        })
        .then(function (json) {
          if (!json || !json.success) {
            throw new Error(
              (json && json.data && json.data.message) ||
                "No se pudo crear la tarea.",
            );
          }
          var data = json.data || {};
          var okMsg = data.message || "Tarea creada correctamente.";
          if (msg) {
            msg.textContent = okMsg;
            msg.classList.remove("error");
          }
          showToast("success", okMsg);
          closeAdminTicketModal();

          var active = root.querySelector(".scm-tab-panel.active");
          var activeAdministrativePanel = active
            ? active.querySelector(".scm-admin-activity-panel.active")
            : null;
          var activePanelId =
            (activeAdministrativePanel && activeAdministrativePanel.id) ||
            (active && active.id) ||
            "";
          if (activePanelId === "scm-panel-preventivas-pendientes") {
            var sppForm = root.querySelector("#spp_form");
            if (sppForm) {
              sppForm.dispatchEvent(
                new Event("submit", { bubbles: true, cancelable: true }),
              );
            }
          }
          if (activePanelId === "scm-panel-contratos-arrendamiento") {
            root.dispatchEvent(new CustomEvent("scm:contracts-refresh"));
          }
        })
        .catch(function (err) {
          if (msg) {
            msg.textContent =
              err && err.message ? err.message : "No se pudo crear la tarea.";
            msg.classList.add("error");
          }
          showToast(
            "error",
            err && err.message ? err.message : "No se pudo crear la tarea.",
          );
        })
        .finally(function () {
          if (btn) btn.disabled = false;
        });
    });

    root.addEventListener("submit", function (e) {
      if (
        bindCasePostForm(
          e,
          "scm-contact-update-form",
          actionContactsUpdate,
          "Error actualizando contactos.",
        )
      ) {
        return;
      }
      if (
        bindCasePostForm(
          e,
          "scm-property-location-form",
          actionSavePropertyLocation,
          "Error guardando ubicacion del inmueble.",
        )
      ) {
        return;
      }
      if (
        bindCasePostForm(
          e,
          "scm-close-ticket-form",
          actionCloseTicket,
          "Error cerrando tarea.",
        )
      ) {
        return;
      }
      if (
        bindCasePostForm(
          e,
          "scm-postpone-ticket-form",
          actionPostponeTicket,
          "Error postergando tarea.",
        )
      ) {
        return;
      }
      if (
        bindCasePostForm(
          e,
          "scm-ticket-response-form",
          actionTicketResponse,
          "Error enviando respuesta.",
        )
      ) {
        return;
      }
      if (
        bindCasePostForm(
          e,
          "scm-cotizacion-response-form",
          actionCotizacionResponse,
          "Error enviando respuesta de cotizacion.",
        )
      ) {
        return;
      }
      bindCasePostForm(
        e,
        "scm-trasladar-form",
        actionTrasladarCaso,
        "Error trasladando caso.",
      );
    });

    if (root.querySelector("[data-scm-calendar-panel]")) {
      initCalendarPanel(root);
    }
  }

  var rootSelector = "#scm-app[data-scm-runtime], #scm-app.scm-wrap[data-scm-runtime]";
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", function () {
      document.querySelectorAll(rootSelector).forEach(initRoot);
    });
  } else {
    document.querySelectorAll(rootSelector).forEach(initRoot);
  }
})();
