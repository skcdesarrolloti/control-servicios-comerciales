/*
 * Menú "Configuración" del encabezado comercial. Cada opción abre un popup con su sección:
 * calendario, tiempos de atención, avisos, actualizaciones de inmuebles, cupos de destacados, calculadora de aseo,
 * campañas del Generador UTM, Medios (lista única), Analítica web (Promoción) y catálogos del Plan estratégico.
 * Permisos reutiliza su modal existente. "Medios" es un administrador de lista: cada acción se guarda al confirmarla en un
 * panel interno del mismo popup (sin botón Guardar).
 */
(function () {
  "use strict";

  var app = document.getElementById("scm-app");
  var trigger = document.getElementById("commercial-config-trigger");
  var menu = document.getElementById("commercial-config-menu");
  var core = window.SCMAdminCore || {};
  if (!app || !trigger || !menu) return;

  var runtime = {};
  try {
    runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}") || {};
  } catch (error) {
    runtime = {};
  }
  var config = runtime.config || {};

  function esc(value) {
    if (typeof core.escHtml === "function") return core.escHtml(value);
    return String(value == null ? "" : value).replace(/[&<>"']/g, function (ch) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[ch];
    });
  }

  function notify(type, message) {
    if (typeof core.scmNotify === "function") core.scmNotify(type, message);
    else window.alert(message);
  }

  function request(action, fields) {
    var form = new FormData();
    form.set("action", action);
    form.set("nonce", runtime.nonce || "");
    Object.keys(fields || {}).forEach(function (key) { form.set(key, fields[key]); });
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: form, credentials: "same-origin" })
      .then(function (response) { return response.json(); })
      .then(function (json) {
        if (!json || !json.success) throw new Error((json && json.data && json.data.message) || "No se pudo completar la solicitud.");
        return json.data || {};
      });
  }

  function setMenu(open) {
    menu.classList.toggle("hidden", !open);
    trigger.setAttribute("aria-expanded", open ? "true" : "false");
  }

  trigger.addEventListener("click", function (event) {
    event.stopPropagation();
    setMenu(menu.classList.contains("hidden"));
  });
  document.addEventListener("click", function (event) {
    if (!menu.contains(event.target) && event.target !== trigger) setMenu(false);
  });
  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape") setMenu(false);
  });

  function numberField(name, value, min, max, step) {
    return '<input class="w-24 px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm text-right" type="number" name="' + esc(name) + '" value="' + esc(value == null ? "" : String(value)) + '" min="' + esc(String(min)) + '" max="' + esc(String(max)) + '" step="' + esc(String(step || 1)) + '" required>';
  }

  function tableHtml(headers, rows) {
    return '<div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="text-[11px] uppercase tracking-wider text-secondary border-b border-surface-container">' +
      headers.map(function (header, index) { return '<th class="py-2 px-2' + (index ? " text-right" : "") + '">' + esc(header) + "</th>"; }).join("") +
      '</tr></thead><tbody class="divide-y divide-surface-container">' + rows.join("") + "</tbody></table></div>";
  }

  function intro(text) {
    return '<p class="text-sm text-secondary mb-3 text-left">' + text + "</p>";
  }

  function checkboxGrid(name, items, checked) {
    return '<div class="grid grid-cols-1 sm:grid-cols-2 gap-2 max-h-[34vh] overflow-y-auto">' + items.map(function (item) {
      return '<label class="flex items-center gap-2 px-3 py-2 rounded-xl border border-surface-container bg-white cursor-pointer hover:bg-surface-container-low text-left">' +
        '<input type="checkbox" name="' + esc(name) + '" value="' + esc(item.id) + '"' + (checked(item.id) ? " checked" : "") + ">" +
        (item.color ? '<i class="inline-block w-3 h-3 rounded-full shrink-0" style="background:' + esc(item.color) + '"></i>' : "") +
        '<span class="text-sm text-on-surface">' + esc(item.label) + (item.hint ? ' <small class="text-secondary">' + esc(item.hint) + "</small>" : "") + "</span></label>";
    }).join("") + "</div>";
  }

  // Funcionarios activos para "Notificar a" de cada categoría (los llena la sección Calendario al abrir).
  var calendarEmployees = [];

  function notifyIds(row) {
    return String(row.roles_notificar || "").split(",").map(function (id) { return id.trim(); }).filter(Boolean);
  }

  // Fila desplegable bajo la categoría con los funcionarios que reciben copia de sus avisos (roles_notificar).
  function categoryNotifyRowHtml(row) {
    var selected = notifyIds(row);
    var checks = calendarEmployees.map(function (employee) {
      return '<label class="flex items-center gap-2 px-2 py-1 rounded-lg text-xs cursor-pointer hover:bg-surface-container-low" data-employee-name="' + esc(String(employee.nombre || "").toLowerCase()) + '">' +
        '<input type="checkbox" data-category-notify value="' + esc(employee.id) + '"' + (selected.indexOf(String(employee.id)) !== -1 ? " checked" : "") + ' class="rounded text-primary">' +
        '<span class="text-on-surface">' + esc(employee.nombre) + "</span></label>";
    }).join("");
    return '<tr data-category-notify-row hidden><td colspan="6" class="px-2 pb-2"><div class="bg-surface-container-low rounded-xl p-2 border border-surface-container">' +
      '<input type="search" data-category-notify-filter class="w-full sm:w-72 mb-2 px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" placeholder="Buscar funcionario" aria-label="Buscar funcionario">' +
      (checks ? '<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-0.5 max-h-48 overflow-y-auto">' + checks + "</div>" : '<p class="text-xs text-secondary">No hay funcionarios activos.</p>') +
      "</div></td></tr>";
  }

  function categoryNotifyLabel(count) {
    return count ? count + (count === 1 ? " funcionario" : " funcionarios") : "Nadie más";
  }

  function categoryRowHtml(row, enabled) {
    var id = String(row.id || "");
    var events = Number(row.eventos || 0);
    var notifyCount = notifyIds(row).filter(function (employeeId) {
      return calendarEmployees.some(function (employee) { return String(employee.id) === employeeId; });
    }).length;
    return '<tr data-category-row data-id="' + esc(id) + '">' +
      '<td class="py-1.5 px-2 text-center"><input type="checkbox" name="category_ids" value="' + esc(id) + '"' + (enabled ? " checked" : "") + ' aria-label="Usar en comercial"></td>' +
      '<td class="py-1.5 px-2"><input type="color" data-field="color" value="' + esc(/^#[0-9a-fA-F]{6}$/.test(String(row.color || "")) ? row.color : "#1e3c76") + '" class="w-8 h-8 rounded border border-outline-variant/40 cursor-pointer" aria-label="Color"></td>' +
      '<td class="py-1.5 px-2"><input data-field="nombre" value="' + esc(row.nombre || "") + '" maxlength="100" required class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" aria-label="Nombre"></td>' +
      '<td class="py-1.5 px-2"><button type="button" data-category-notify-toggle aria-expanded="false" class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-surface-container text-xs font-semibold text-on-surface whitespace-nowrap"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">notifications</span><span data-category-notify-count>' + categoryNotifyLabel(notifyCount) + "</span></button></td>" +
      '<td class="py-1.5 px-2 text-right text-xs text-secondary whitespace-nowrap">' + events + "</td>" +
      '<td class="py-1.5 px-2 text-right">' + (events > 0 ? "" : '<button type="button" data-category-remove class="px-2 py-1 rounded-lg text-xs font-semibold text-rose-700 hover:bg-rose-50">Eliminar</button>') + "</td></tr>" +
      categoryNotifyRowHtml(row);
  }
  var sections = {
    calendario: {
      title: "Calendario comercial",
      html: function (settings) {
        var data = { settings: settings };
        var current = (settings.category_ids || []).map(String);
        var categories = settings.categories || [];
        calendarEmployees = settings.employees || [];
        var reportCargos = (settings.report_cargo_ids || []).map(String);
        var citaCategory = String(settings.cita_category_id || "");
        var cargos = (data.settings.cargo_options || []).map(function (row) {
          return { id: String(row.id), label: row.name, hint: "(" + row.total + ")" };
        });
        var selectedCargos = (data.settings.cargo_ids || []).map(String);
        return '<form data-config-form class="text-left space-y-4">' +
          "<section>" + '<h4 class="text-sm font-bold text-on-surface mb-1">Categorías del calendario</h4>' +
          intro("Marca las que se usan en comercial: solo esas salen al crear y agendar. Nombres, colores y <strong>Notificar a</strong> son compartidos con el panel administrativo: al crear un evento se avisa por correo al responsable y a los funcionarios de Notificar a de su categoría. Una categoría con eventos no se puede eliminar.") +
          (categories.length
            ? '<div class="flex gap-2 mb-2"><button type="button" class="px-3 py-1 rounded-lg bg-surface-container text-xs font-semibold" data-toggle-all="category_ids" data-value="1">Marcar todas</button><button type="button" class="px-3 py-1 rounded-lg bg-surface-container text-xs font-semibold" data-toggle-all="category_ids" data-value="0">Quitar todas</button></div>'
            : '<p class="text-sm text-rose-700 mb-2">No se pudieron consultar las categorías del calendario.</p>') +
          '<div class="max-h-[34vh] overflow-y-auto border border-surface-container rounded-xl"><table class="w-full text-sm text-left"><thead><tr class="text-[11px] uppercase tracking-wider text-secondary border-b border-surface-container"><th class="py-2 px-2 text-center">Comercial</th><th class="py-2 px-2">Color</th><th class="py-2 px-2">Nombre</th><th class="py-2 px-2">Notificar a</th><th class="py-2 px-2 text-right">Eventos</th><th></th></tr></thead><tbody data-category-rows class="divide-y divide-surface-container">' +
          categories.map(function (row) { return categoryRowHtml(row, !current.length || current.indexOf(String(row.id)) !== -1); }).join("") +
          "</tbody></table></div>" +
          '<button type="button" data-category-add class="mt-2 px-3 py-1.5 rounded-lg bg-[#1E3C76] text-white text-xs font-semibold">Agregar categoría</button>' +
          "</section><section>" + '<h4 class="text-sm font-bold text-on-surface mb-1">Cita con cliente</h4>' +
          '<label class="block text-sm text-on-surface">Categoría que se elige sola al agendar una cita<select name="cita_category_id" class="mt-1 w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm"><option value="0">Buscar la llamada "Cita con cliente"</option>' +
          categories.map(function (row) { return '<option value="' + esc(row.id) + '"' + (String(row.id) === citaCategory ? " selected" : "") + ">" + esc(row.nombre) + "</option>"; }).join("") +
          "</select></label>" +
          "</section><section>" + '<h4 class="text-sm font-bold text-on-surface mb-1">Cargos que llenan reporte comercial al cerrar</h4>' +
          intro("Se pide al cerrar visitas, captaciones y demás eventos comerciales de funcionarios con estos cargos.") +
          checkboxGrid("report_cargo_ids", (settings.cargo_options || []).map(function (row) { return { id: String(row.id), label: row.name, hint: "(" + row.total + ")" }; }), function (id) { return reportCargos.indexOf(id) !== -1; }) +
          "</section><section>" + '<h4 class="text-sm font-bold text-on-surface mb-1">Cargos de los funcionarios del calendario</h4>' +
          intro("Los funcionarios activos de estos cargos aparecen en Mi calendario, Calendario equipo y al agendar desde una tarea.") +
          checkboxGrid("cargo_ids", cargos, function (id) { return selectedCargos.indexOf(id) !== -1; }) +
          "</section></form>";
      },
      collect: function (form) {
        var values = function (name, onlyChecked) {
          return Array.prototype.slice.call(form.querySelectorAll('[name="' + name + '"]' + (onlyChecked ? ":checked" : ""))).map(function (input) { return input.value; });
        };
        var available = values("category_ids", false);
        var categories = values("category_ids", true);
        if (!categories.length) throw new Error("Selecciona al menos una categoría.");
        if (!values("cargo_ids", true).length) throw new Error("Selecciona al menos un cargo.");
        var rows = Array.prototype.slice.call(form.querySelectorAll("[data-category-row]")).map(function (row) {
          return {
            id: row.getAttribute("data-id") || "",
            nombre: row.querySelector('[data-field="nombre"]').value,
            color: row.querySelector('[data-field="color"]').value,
            comercial: row.querySelector('[name="category_ids"]').checked,
            notificar: Array.prototype.slice.call(row.nextElementSibling.querySelectorAll("[data-category-notify]:checked")).map(function (input) { return input.value; }),
          };
        });
        var existing = function (list) { return list.filter(Boolean); };
        return {
          category_ids: existing(categories),
          available_category_ids: existing(available),
          cargo_ids: values("cargo_ids", true),
          categories: rows,
          deleted_category_ids: (form.getAttribute("data-deleted-categories") || "").split(",").filter(Boolean),
          report_cargo_ids: values("report_cargo_ids", true),
          cita_category_id: form.elements.cita_category_id.value,
        };
      },
      bind: function (popup) {
        var form = popup.querySelector("[data-config-form]");
        var body = popup.querySelector("[data-category-rows]");
        popup.querySelector("[data-category-add]").addEventListener("click", function () {
          body.insertAdjacentHTML("beforeend", categoryRowHtml({ id: "", color: "#1e3c76", nombre: "", eventos: 0 }, true));
          var rows = body.querySelectorAll("[data-category-row]");
          var input = rows[rows.length - 1].querySelector("[data-field='nombre']");
          input.focus();
          input.scrollIntoView({ block: "nearest" });
        });
        body.addEventListener("click", function (event) {
          var toggle = event.target.closest("[data-category-notify-toggle]");
          if (toggle) {
            var detail = toggle.closest("[data-category-row]").nextElementSibling;
            detail.hidden = !detail.hidden;
            toggle.setAttribute("aria-expanded", detail.hidden ? "false" : "true");
            return;
          }
          var button = event.target.closest("[data-category-remove]");
          if (!button) return;
          var row = button.closest("[data-category-row]");
          var name = row.querySelector('[data-field="nombre"]').value || "esta categoría";
          if (!window.confirm("¿Eliminar " + name + "? Se aplica al guardar.")) return;
          var id = row.getAttribute("data-id");
          if (id) form.setAttribute("data-deleted-categories", [form.getAttribute("data-deleted-categories"), id].filter(Boolean).join(","));
          if (row.nextElementSibling && row.nextElementSibling.hasAttribute("data-category-notify-row")) row.nextElementSibling.remove();
          row.remove();
        });
        body.addEventListener("change", function (event) {
          if (!event.target.matches("[data-category-notify]")) return;
          var detail = event.target.closest("[data-category-notify-row]");
          detail.previousElementSibling.querySelector("[data-category-notify-count]").textContent = categoryNotifyLabel(detail.querySelectorAll("[data-category-notify]:checked").length);
        });
        body.addEventListener("input", function (event) {
          if (!event.target.matches("[data-category-notify-filter]")) return;
          var term = event.target.value.trim().toLowerCase();
          event.target.closest("[data-category-notify-row]").querySelectorAll("[data-employee-name]").forEach(function (label) {
            label.classList.toggle("hidden", term !== "" && label.getAttribute("data-employee-name").indexOf(term) < 0);
          });
        });
      },
      after: function (settings) {
        document.dispatchEvent(new CustomEvent("scm:calendar-categories-changed", { detail: { category_ids: settings.category_ids || [] } }));
        runtime.calendarCategoryIds = settings.category_ids || [];
        app.setAttribute("data-scm-runtime", JSON.stringify(runtime));
      },
    },
    // Mismo diseño que Permisos del panel: se elige el aviso (como el cargo) y su tarjeta muestra los funcionarios activos.
    // Todas las tarjetas siguen en el formulario (ocultas), así Guardar envía todos los avisos de una vez.
    notificaciones_internas: {
      title: "Notificaciones internas",
      eyebrow: "Copias de los avisos",
      wide: true,
      html: function (settings) {
        var events = settings.events || {};
        var employees = settings.employees || [];
        var catalog = settings.catalog || {};
        var channels = settings.channels || {};
        var channelLabels = { correo: "Correo", whatsapp: "WhatsApp" };
        var first = "";
        var options = "";
        var cards = "";
        Object.keys(catalog).forEach(function (groupKey) {
          var group = catalog[groupKey];
          options += '<optgroup label="' + esc(group.label) + '">';
          Object.keys(group.items).forEach(function (eventKey) {
            var item = group.items[eventKey];
            var selected = events[eventKey] || [];
            first = first || eventKey;
            options += '<option value="' + esc(eventKey) + '" data-internal-option="' + esc(item.label) + '">' + esc(item.label) + " · " + selected.length + " marcados</option>";
            var checks = employees.map(function (employee) {
              var email = employee.correo ? employee.correo : "Sin correo";
              return '<label class="flex items-start gap-2 p-2 bg-surface-container-lowest rounded-lg text-body-sm cursor-pointer border border-transparent hover:border-surface-container" data-employee-name="' + esc(employee.nombre.toLowerCase()) + '">' +
                '<input type="checkbox" data-event="' + esc(eventKey) + '" value="' + esc(employee.id) + '"' + (selected.indexOf(employee.id) >= 0 ? " checked" : "") + ' class="rounded text-primary mt-0.5">' +
                '<span class="min-w-0"><span class="block font-semibold text-on-surface">' + esc(employee.nombre) + '</span><span class="block text-[11px] text-secondary break-all">' + esc(email) + "</span></span></label>";
            }).join("");
            cards += '<div class="bg-surface-container-low rounded-xl p-space-md border border-surface-container space-y-space-sm" data-internal-event="' + esc(eventKey) + '"' + (eventKey === first ? "" : " hidden") + ">" +
              '<div class="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-surface-container">' +
              '<span class="font-label-md font-semibold text-on-surface">' + esc(item.label) + "</span>" +
              '<span class="font-label-sm text-secondary">' + esc(group.label) + " · " + esc(item.channel) + " · <span data-event-count>" + selected.length + "</span> marcados</span></div>" +
              '<p class="text-[11px] text-secondary">' + esc(item.description) + "</p>" +
              // Por qué canal llegan las copias de los marcados (solo los que ofrece el aviso).
              '<div class="flex flex-wrap items-center gap-2"><span class="font-label-sm text-secondary font-semibold">Las copias llegan por</span>' +
              Object.keys(channels[eventKey] || {}).map(function (channel) {
                return '<label class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-surface-container-lowest border border-surface-container text-body-sm text-on-surface cursor-pointer">' +
                  '<input type="checkbox" data-channel-event="' + esc(eventKey) + '" value="' + esc(channel) + '"' + (channels[eventKey][channel] ? " checked" : "") + ' class="rounded text-primary">' + esc(channelLabels[channel] || channel) + "</label>";
              }).join("") + "</div>" +
              '<div class="flex flex-wrap items-center justify-between gap-2">' +
              '<input type="search" data-employee-filter class="w-full sm:w-72 rounded-lg border border-surface-container bg-surface-container-lowest px-3 py-2 text-body-sm text-on-surface" placeholder="Buscar funcionario" aria-label="Buscar funcionario">' +
              '<span class="flex gap-2">' +
              '<button type="button" class="px-3 py-1 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface text-xs font-semibold cursor-pointer" data-internal-toggle="1">Marcar todos</button>' +
              '<button type="button" class="px-3 py-1 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface text-xs font-semibold cursor-pointer" data-internal-toggle="0">Desmarcar todos</button></span></div>' +
              (employees.length ? '<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">' + checks + "</div>" : '<p class="text-body-sm text-secondary">No hay funcionarios activos.</p>') +
              "</div>";
          });
          options += "</optgroup>";
        });
        return '<form data-config-form class="text-left space-y-space-md">' +
          '<p class="text-[11px] text-secondary">Elige un aviso, marca qué funcionarios reciben copia y por qué canal (correo o WhatsApp). El responsable de cada tarea lo recibe siempre por los dos; los módulos nuevos aparecen aquí con sus avisos.</p>' +
          '<label class="block"><span class="block font-label-sm text-secondary font-semibold pb-1">Aviso a configurar</span>' +
          '<select class="w-full md:w-96 rounded-lg border border-surface-container bg-surface-container-lowest px-3 py-2 text-body-sm text-on-surface" data-internal-select>' + options + "</select></label>" +
          cards + "</form>";
      },
      bind: function (popup) {
        var form = popup.querySelector("[data-config-form]");
        var select = popup.querySelector("[data-internal-select]");
        var refresh = function (card) {
          var count = card.querySelectorAll("[data-event]:checked").length;
          card.querySelector("[data-event-count]").textContent = count;
          var option = select.querySelector('option[value="' + card.getAttribute("data-internal-event") + '"]');
          if (option) option.textContent = option.getAttribute("data-internal-option") + " · " + count + " marcados";
        };
        select.addEventListener("change", function () {
          form.querySelectorAll("[data-internal-event]").forEach(function (card) { card.hidden = card.getAttribute("data-internal-event") !== select.value; });
        });
        form.addEventListener("input", function (event) {
          if (!event.target.matches("[data-employee-filter]")) return;
          var term = event.target.value.trim().toLowerCase();
          event.target.closest("[data-internal-event]").querySelectorAll("[data-employee-name]").forEach(function (label) {
            label.classList.toggle("hidden", term !== "" && label.getAttribute("data-employee-name").indexOf(term) < 0);
          });
        });
        // Marcar o desmarcar todos solo toca a los funcionarios que deja ver la búsqueda.
        form.addEventListener("click", function (event) {
          var toggle = event.target.closest("[data-internal-toggle]");
          if (!toggle) return;
          var card = toggle.closest("[data-internal-event]");
          var checked = toggle.getAttribute("data-internal-toggle") === "1";
          card.querySelectorAll("[data-employee-name]:not(.hidden) [data-event]").forEach(function (input) { input.checked = checked; });
          refresh(card);
          form.dispatchEvent(new Event("change", { bubbles: true }));
        });
        form.addEventListener("change", function (event) {
          if (event.target.matches("[data-event]")) refresh(event.target.closest("[data-internal-event]"));
        });
      },
      collect: function (form) {
        var events = {};
        form.querySelectorAll("[data-event]:checked").forEach(function (input) {
          var key = input.getAttribute("data-event");
          (events[key] = events[key] || []).push(input.value);
        });
        var channels = {};
        form.querySelectorAll("[data-channel-event]").forEach(function (input) {
          var key = input.getAttribute("data-channel-event");
          (channels[key] = channels[key] || {})[input.value] = input.checked;
        });
        return { events: events, channels: channels };
      },
    },
    tiempos: {
      title: "Tiempos de atención de tareas",
      html: function (settings) {
        return '<form data-config-form class="text-left">' +
          intro("Días hábiles (lunes a sábado, sin festivos) desde la última gestión de la tarea. Desde <strong>Alerta</strong> la tarea aparece por vencer y después de <strong>Vencimiento</strong> queda atrasada. Estos tiempos también los usan los informes de tareas.") +
          tableHtml(["Tema", "Alerta (días)", "Vencimiento (días)"], (settings.topics || []).map(function (row) {
            return '<tr><td class="py-2 px-2 font-medium text-on-surface">' + esc(row.topic) + '</td><td class="py-2 px-2 text-right">' + numberField("warning_from:" + row.topic, row.warning_from, 0, 120) + '</td><td class="py-2 px-2 text-right">' + numberField("overdue_after:" + row.topic, row.overdue_after, 1, 120) + "</td></tr>";
          })) + "</form>";
      },
      collect: function (form) {
        var topics = {};
        form.querySelectorAll("input[name]").forEach(function (input) {
          var parts = input.name.split(":");
          topics[parts[1]] = topics[parts[1]] || {};
          topics[parts[1]][parts[0]] = Number(input.value);
        });
        Object.keys(topics).forEach(function (topic) {
          if (topics[topic].warning_from > topics[topic].overdue_after) throw new Error('En "' + topic + '" la alerta no puede ser mayor que el vencimiento.');
        });
        return { topics: topics };
      },
    },
    // Sistema de puntos del Club PPH (antes mi-cuenta/configuracion-pph): primera fila de wp_jet_cct_puntos_pph.
    club_pph: {
      title: "Club PPH",
      html: function (settings) {
        if (!settings.ready) return '<p class="text-sm text-secondary text-left">No se encontró la configuración de puntos del Club PPH (wp_jet_cct_puntos_pph).</p>';
        return '<form data-config-form class="text-left space-y-3">' +
          intro("Puntos, membresías y condiciones del fondo del Club PPH. Se comparten con las demás aplicaciones de SKC SuCasa Inmobiliaria; las cuentas contables del fondo solidario siguen en WordPress.") +
          (settings.groups || []).map(function (group) {
            return '<section class="rounded-xl border border-surface-container bg-surface-container-lowest p-3">' +
              '<h3 class="text-sm font-bold text-on-surface">' + esc(group.title) + '</h3><p class="text-xs text-secondary mb-1">' + esc(group.help) + "</p>" +
              tableHtml(["Concepto", "Valor"], group.fields.map(function (field) {
                return '<tr><td class="py-2 px-2"><span class="block font-medium text-on-surface">' + esc(field.label) + '</span><span class="block text-[11px] text-secondary">' + esc(field.help) + '</span></td><td class="py-2 px-2 text-right">' + numberField(field.key, field.value, field.min, field.max, field.step) + "</td></tr>";
              })) + "</section>";
          }).join("") + "</form>";
      },
      collect: function (form) {
        var values = {};
        form.querySelectorAll("input[name]").forEach(function (input) { values[input.name] = input.value; });
        if (Number(values.limite_bronce) >= Number(values.limite_plata) || Number(values.limite_plata) >= Number(values.limite_oro)) throw new Error("Los rangos de membresía deben subir: Bronce menor que Plata y Plata menor que Oro.");
        return { values: values };
      },
    },
    avisos: {
      title: "Avisos en fachada",
      html: function (settings) {
        return '<form data-config-form class="text-left">' +
          intro("Plazos para retocar e instalar avisos y valores usados al registrar avisos. Se comparten con las demás aplicaciones de SKC SuCasa Inmobiliaria.") +
          tableHtml(["Concepto", "Valor"], (settings.values || []).map(function (row) {
            return '<tr><td class="py-2 px-2 font-medium text-on-surface">' + esc(row.label) + '</td><td class="py-2 px-2 text-right">' + numberField(row.key, row.value, row.min, row.max, row.key === "factor_prestacional" ? "0.0001" : 1) + "</td></tr>";
          })) + "</form>";
      },
      collect: function (form) {
        var values = {};
        form.querySelectorAll("input[name]").forEach(function (input) { values[input.name] = input.value; });
        return { values: values };
      },
    },
    // Textos que ve el cliente al final de su cotización de inmuebles (public/cotizacion.php).
    cotizaciones: {
      title: "Cotizaciones de inmuebles",
      html: function (settings) {
        var area = function (name, label, help, value) {
          return '<label class="block text-left"><span class="block text-sm font-semibold text-on-surface mb-1">' + esc(label) + '</span>' +
            '<span class="block text-xs text-secondary mb-1.5">' + esc(help) + '</span>' +
            '<textarea name="' + esc(name) + '" rows="4" maxlength="3000" class="w-full px-3 py-2 rounded-xl border border-outline-variant bg-surface-container-lowest text-sm text-on-surface focus:outline-none focus:ring-2 focus:ring-primary/30">' + esc(value || "") + "</textarea></label>";
        };
        return '<form data-config-form class="text-left space-y-4">' +
          '<p class="text-sm text-secondary mb-3 text-left">Aparecen al final de cada cotización que reciben los clientes, bajo <strong>Notas a la presente cotización</strong>. Déjalos vacíos para no mostrarlos.</p>' +
          area("nota_arriendo", "Nota para cotizaciones de arriendo", "Solo sale cuando la cotización es de arriendo, antes de las notas generales.", settings.nota_arriendo) +
          area("notas", "Notas generales", "Salen en todas las cotizaciones.", settings.notas) +
          "</form>";
      },
      collect: function (form) {
        return { notas: form.elements.notas.value, nota_arriendo: form.elements.nota_arriendo.value };
      },
    },
    // Estudios de aseguradora: quién recibe el caso de entrega ("Revisión antes de la ocupación") al aprobar un estudio.
    estudios: {
      title: "Estudios de aseguradora",
      html: function (settings) {
        var current = String(settings.responsable_entrega || "");
        var automatic = settings.automatico ? "Automático: quien atendió la última entrega (" + settings.automatico + ")" : "Automático: quien atendió la última entrega";
        var options = '<option value="">' + esc(automatic) + "</option>" + (settings.empleados || []).map(function (row) {
          return '<option value="' + esc(row.id) + '"' + (String(row.id) === current ? " selected" : "") + ">" + esc(row.nombre) + "</option>";
        }).join("");
        return '<form data-config-form class="text-left space-y-4">' +
          '<p class="text-sm text-secondary mb-3 text-left">Al aprobar un estudio se crea el caso de entrega <strong>Revisión antes de la ocupación</strong> y se le asigna a esta persona, que también recibe el aviso por correo. Quién más recibe copia se elige en <strong>Notificaciones internas › Estudios de aseguradora</strong>.</p>' +
          '<label class="block text-left"><span class="block text-sm font-semibold text-on-surface mb-1">Responsable de las entregas</span>' +
          '<select name="responsable_entrega" class="w-full px-3 py-2 rounded-xl border border-outline-variant bg-surface-container-lowest text-sm text-on-surface focus:outline-none focus:ring-2 focus:ring-primary/30">' + options + "</select></label>" +
          "</form>";
      },
      collect: function (form) {
        return { responsable_entrega: form.elements.responsable_entrega.value };
      },
    },
    // Contratos de mandato: el texto de las plantillas de eSignatures se edita en su propia pestaña (plantillas-mandato.php,
    // editor visual); aquí solo el enlace y el historial de cambios.
    mandatos: {
      title: "Contratos de mandato",
      manage: true,
      html: function (settings) {
        if (!settings.ready) return '<p class="text-sm text-rose-700 text-left">' + esc(settings.message || "La firma digital no está configurada.") + "</p>";
        var history = (settings.history || []).map(function (row) {
          return "<li><strong>" + esc(row.tipo) + "</strong> · " + esc(row.fecha) + " · " + esc(row.nombre || row.id_empleado || "") + (row.campos_quitados ? " · quitó {{" + esc(row.campos_quitados) + "}}" : "") + "</li>";
        }).join("");
        return '<div data-config-form class="text-left cmt">' +
          '<div class="cmt-warn"><span class="material-symbols-outlined" aria-hidden="true">gavel</span><p>El <strong>texto legal</strong> de los contratos de mandato (Por defecto, Berkley y Seguros mundial) está en eSignatures. Se edita en un <strong>editor visual</strong>, como el de eSignatures: negrita, títulos, tablas y los campos que se llenan con los datos del mandato. Lo que se guarde aplica a los contratos nuevos.</p></div>' +
          '<p><a class="cmt-open" href="' + esc(settings.url) + '" target="_blank" rel="noopener"><span class="material-symbols-outlined" aria-hidden="true">edit_document</span>Abrir el editor de plantillas</a></p>' +
          (history ? '<div class="cmt-history-box"><h4>Últimos cambios</h4><ul>' + history + "</ul></div>" : '<p class="cmt-help">Todavía no se han hecho cambios desde el panel.</p>') +
          "</div>";
      },
    },
    // Banco de respuestas guía de la categoría Comercial (tabla jet_cct_respuesta_de_ticket, la del plugin "Gestor de
    // Respuestas de Tickets"): salen en Responder del popup de la tarea. Se guarda la lista completa; eliminar pide confirmación.
    respuestas: {
      title: "Respuestas guía",
      wide: true,
      html: function (settings) {
        if (!settings.ready) return '<p class="text-sm text-secondary text-left">La tabla de respuestas guía no existe en esta base.</p>';
        var field = 'class="w-full px-2.5 py-1.5 rounded-lg border border-outline-variant bg-surface-container-lowest text-sm text-on-surface focus:outline-none focus:ring-2 focus:ring-primary/30"';
        function line(row) {
          return '<div class="rounded-xl border border-outline-variant p-3 space-y-2" data-guide-row data-id="' + esc(row.id || "") + '">' +
            '<div class="grid grid-cols-1 sm:grid-cols-[180px_1fr_auto] gap-2 items-end">' +
            '<label class="block"><span class="block text-[11px] font-semibold text-secondary mb-1">Estado de la tarea</span><input ' + field + ' list="commercial-guide-states" maxlength="100" data-field="estado" value="' + esc(row.estado || "") + '" placeholder="Cualquiera"></label>' +
            '<label class="block"><span class="block text-[11px] font-semibold text-secondary mb-1">Situación</span><input ' + field + ' maxlength="255" data-field="situacion" value="' + esc(row.situacion || "") + '" placeholder="Cuándo usar esta respuesta"></label>' +
            '<button type="button" class="px-2.5 py-1.5 rounded-lg text-error hover:bg-error-container text-xs font-semibold" data-guide-remove>Quitar</button></div>' +
            '<label class="block"><span class="block text-[11px] font-semibold text-secondary mb-1">Respuesta</span><textarea ' + field + ' rows="3" maxlength="5000" data-field="respuesta" placeholder="Texto que el consultor/a puede usar al responder">' + esc(row.respuesta || "") + "</textarea></label></div>";
        }
        return '<form data-config-form class="text-left space-y-3">' +
          intro("Qué responder y por qué en cada situación. Salen en <strong>Responder</strong> del popup de la tarea; primero las del estado en que está la tarea. Es el mismo banco del Gestor de Respuestas de WordPress: aquí solo se ven y editan las de la categoría <strong>Comercial</strong>.") +
          '<datalist id="commercial-guide-states">' + (settings.estados || []).map(function (state) { return '<option value="' + esc(state) + '"></option>'; }).join("") + "</datalist>" +
          '<div class="flex flex-wrap items-center justify-between gap-2"><input type="search" ' + field.replace("w-full ", "") + ' data-guide-filter placeholder="Buscar en las respuestas" aria-label="Buscar en las respuestas guía">' +
          '<button type="button" class="px-3 py-1.5 rounded-lg bg-surface-container-low text-on-surface text-xs font-semibold" data-guide-add>Agregar respuesta</button></div>' +
          '<div class="space-y-2 max-h-[55vh] overflow-y-auto pr-1" data-guide-list>' + (settings.rows || []).map(line).join("") + "</div>" +
          "<template data-guide-template>" + line({}) + "</template>" +
          '<label class="hidden items-center gap-2 p-3 rounded-xl bg-error-container text-sm text-on-error-container" data-guide-confirm><input type="checkbox" name="confirm_delete" value="1"><span>Confirmo que se eliminarán <b data-guide-removed-count>0</b> respuesta(s).</span></label>' +
          "</form>";
      },
      bind: function (popup) {
        function refresh() {
          var removed = popup.querySelectorAll('[data-guide-row][data-removed="1"]').length;
          var confirm = popup.querySelector("[data-guide-confirm]");
          if (!confirm) return;
          confirm.classList.toggle("hidden", !removed);
          confirm.classList.toggle("flex", removed > 0);
          popup.querySelector("[data-guide-removed-count]").textContent = String(removed);
          if (!removed) confirm.querySelector("input").checked = false;
        }
        popup.addEventListener("input", function (event) {
          if (!event.target.matches("[data-guide-filter]")) return;
          var query = event.target.value.trim().toLowerCase();
          popup.querySelectorAll("[data-guide-list] [data-guide-row]").forEach(function (row) {
            var text = Array.prototype.map.call(row.querySelectorAll("[data-field]"), function (field) { return field.value; }).join(" ").toLowerCase();
            row.hidden = query !== "" && text.indexOf(query) === -1;
          });
        });
        popup.addEventListener("click", function (event) {
          if (event.target.closest("[data-guide-add]")) {
            var list = popup.querySelector("[data-guide-list]");
            list.insertAdjacentHTML("afterbegin", popup.querySelector("[data-guide-template]").innerHTML);
            list.querySelector("[data-guide-row] [data-field='situacion']").focus();
            return;
          }
          var remove = event.target.closest("[data-guide-remove]");
          if (!remove) return;
          var row = remove.closest("[data-guide-row]");
          if (!row.getAttribute("data-id")) {
            row.remove();
            return;
          }
          // Las guardadas quedan marcadas hasta guardar: se recuperan con "Deshacer".
          var marked = row.getAttribute("data-removed") !== "1";
          row.setAttribute("data-removed", marked ? "1" : "0");
          row.style.opacity = marked ? "0.45" : "";
          row.querySelectorAll("[data-field]").forEach(function (field) { field.disabled = marked; });
          remove.textContent = marked ? "Deshacer" : "Quitar";
          refresh();
        });
      },
      collect: function (form) {
        var rows = Array.prototype.filter.call(form.querySelectorAll("[data-guide-list] [data-guide-row]"), function (row) {
          return row.getAttribute("data-removed") !== "1";
        }).map(function (row) {
          var item = { id: Number(row.getAttribute("data-id") || 0) };
          row.querySelectorAll("[data-field]").forEach(function (field) { item[field.getAttribute("data-field")] = field.value.trim(); });
          return item;
        });
        var removed = form.querySelectorAll('[data-guide-row][data-removed="1"]').length;
        var confirmed = form.querySelector('[name="confirm_delete"]').checked;
        if (removed && !confirmed) throw new Error("Marca la confirmación para eliminar " + removed + " respuesta(s).");
        return { rows: rows, confirm_delete: removed > 0 && confirmed };
      },
    },
    actualizaciones: {
      title: "Actualizaciones de inmuebles",
      html: function (settings) {
        var labels = { arriendo: "Arriendo", venta: "Venta", arriendo_venta: "Arriendo y venta" };
        var limits = settings.limits || {};
        return '<form data-config-form class="text-left">' +
          intro("Días calendario desde la última actualización del inmueble publicado. Desde <strong>Alerta</strong> se marca en alerta y desde <strong>Vencido</strong> como vencido.") +
          tableHtml(["Tipo de negocio", "Alerta (días)", "Vencido (días)"], Object.keys(labels).map(function (type) {
            var row = limits[type] || {};
            return '<tr><td class="py-2 px-2 font-medium text-on-surface">' + esc(labels[type]) + '</td><td class="py-2 px-2 text-right">' + numberField("alerta:" + type, row.alerta, 0, 730) + '</td><td class="py-2 px-2 text-right">' + numberField("vencido:" + type, row.vencido, 1, 730) + "</td></tr>";
          })) + "</form>";
      },
      collect: function (form) {
        var limits = {};
        form.querySelectorAll("input[name]").forEach(function (input) {
          var parts = input.name.split(":");
          limits[parts[1]] = limits[parts[1]] || {};
          limits[parts[1]][parts[0]] = Number(input.value);
        });
        return { limits: limits };
      },
    },
    destacados: {
      title: "Cupos de destacados",
      html: function (settings) {
        return '<form data-config-form class="text-left">' +
          intro("Máximo de inmuebles destacados al mismo tiempo en cada portal.") +
          tableHtml(["Portal", "Cupos"], (settings.portals || []).map(function (row) {
            return '<tr><td class="py-2 px-2 font-medium text-on-surface">' + esc(row.label) + '</td><td class="py-2 px-2 text-right">' + numberField(row.key, row.value, 0, 10000) + "</td></tr>";
          })) + "</form>";
      },
      collect: function (form) {
        var portals = {};
        form.querySelectorAll("input[name]").forEach(function (input) { portals[input.name] = Number(input.value); });
        return { portals: portals };
      },
    },
    // Videos de inmuebles (commercial-property-video.js): Promoción cambia cada mes el diseño de la portada (marco PNG,
    // colores, aclarado y altura del texto) y las imágenes de cierre. Las imágenes se suben al elegirlas y quedan al Guardar.
    video: {
      title: "Videos de inmuebles",
      html: function (settings) {
        function slot(key, label, hint, url, accept) {
          return '<div class="flex gap-3 items-center p-3 rounded-2xl border border-surface-container bg-surface-container-lowest" data-closing-slot="' + esc(key) + '">' +
            '<div class="w-[54px] h-[96px] shrink-0 rounded-xl overflow-hidden bg-surface-container-low border border-outline-variant/40 grid place-items-center">' +
            '<img class="w-full h-full object-cover' + (url ? "" : " hidden") + '" src="' + esc(url) + '" alt="" data-closing-preview><span class="material-symbols-outlined text-secondary' + (url ? " hidden" : "") + '" data-closing-empty>image</span></div>' +
            '<div class="flex-1 min-w-0"><p class="text-sm font-semibold text-on-surface">' + esc(label) + '</p><p class="text-[11px] text-secondary mb-2" data-closing-hint>' + esc(url ? "Imagen configurada." : hint) + "</p>" +
            '<div class="flex flex-wrap gap-2"><label class="px-3 py-1.5 rounded-lg bg-surface-container text-xs font-semibold text-on-surface cursor-pointer hover:bg-surface-container-high">Subir imagen<input class="sr-only" type="file" accept="' + (accept || "image/jpeg,image/png") + '" data-closing-file></label>' +
            '<button type="button" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-secondary hover:text-on-surface' + (url ? "" : " hidden") + '" data-closing-remove>Quitar</button></div>' +
            '<input type="hidden" data-closing-url value="' + esc(url) + '"></div></div>';
        }
        function color(name, label, value) {
          return '<label class="flex items-center gap-2 text-xs font-semibold text-on-surface"><input type="color" class="w-10 h-9 rounded-lg border border-outline-variant/40 bg-surface-container-low cursor-pointer" name="' + name + '" value="' + esc(value) + '">' + esc(label) + "</label>";
        }
        function range(name, label, value, min, max, hint) {
          return '<label class="block text-xs font-semibold text-on-surface">' + esc(label) + ' · <span data-range-value="' + name + '">' + esc(value) + ' %</span><input type="range" class="w-full accent-primary" name="' + name + '" min="' + min + '" max="' + max + '" value="' + esc(value) + '"><span class="block text-[11px] font-normal text-secondary">' + esc(hint) + "</span></label>";
        }
        var types = settings.types || [], byType = settings.tipos || {}, cover = settings.portada || {};
        return '<form data-config-form class="text-left space-y-4">' +
          intro("Diseño del video que crean los consultores desde las fotos o el video del inmueble. Cámbialo cuando renueven la imagen del mes: aplica a los videos nuevos.") +
          '<section class="space-y-3 p-4 rounded-2xl bg-surface-container-low"><h4 class="text-sm font-bold text-on-surface">Portada</h4>' +
          '<p class="text-[11px] text-secondary">La foto de portada del inmueble va de fondo, aclarada; encima, el marco y el tipo de inmueble con la franja del negocio, el barrio y el código.</p>' +
          slot("marco", "Marco de la portada", "Sin marco se usan el logo y las esquinas de la marca. Sube un PNG transparente de 1080 × 1920 px con el logo y los adornos.", cover.marco || "", "image/png") +
          '<div class="grid grid-cols-1 sm:grid-cols-3 gap-3">' + color("color_tipo", "Tipo de inmueble", cover.color_tipo || "#0b2a5b") + color("color_franja", "Franja del negocio", cover.color_franja || "#f47c20") + color("color_texto_franja", "Texto de la franja", cover.color_texto_franja || "#ffffff") + "</div>" +
          '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">' + range("aclarado", "Aclarado de la foto", cover.aclarado == null ? 72 : cover.aclarado, 0, 95, "Más alto, más blanca se ve la foto detrás del texto.") +
          range("altura", "Altura del texto", cover.altura == null ? 50 : cover.altura, 35, 65, "50 % lo deja en el centro; menos lo sube y más lo baja.") + "</div></section>" +
          '<section class="space-y-3"><h4 class="text-sm font-bold text-on-surface">Cierre</h4>' +
          '<p class="text-[11px] text-secondary">Última escena del video: imagen vertical de 1080 × 1920 px (JPG o PNG). Sin imagen, cierra con una tarjeta con el consultor/a y la celular comercial de la empresa.</p>' +
          slot("general", "Cierre general", "Se usa en todos los tipos que no tengan una imagen propia.", settings.general || "") +
          (types.length ? '<details class="rounded-2xl border border-surface-container"><summary class="px-3 py-2 text-sm font-semibold text-on-surface cursor-pointer">Cierre por tipo de inmueble <span class="text-secondary font-normal">(opcional · ' + Object.keys(byType).length + " configurado" + (Object.keys(byType).length === 1 ? "" : "s") + ")</span></summary>" +
            '<div class="grid grid-cols-1 sm:grid-cols-2 gap-2 p-3">' + types.map(function (type) { return slot(type.id, type.name, "Usa el cierre general.", byType[type.id] || ""); }).join("") + "</div></details>" : "") +
          "</section></form>";
      },
      bind: function (pane) {
        pane.querySelectorAll('input[type="range"]').forEach(function (input) {
          input.addEventListener("input", function () { pane.querySelector('[data-range-value="' + input.name + '"]').textContent = input.value + " %"; });
        });
        pane.querySelectorAll("[data-closing-slot]").forEach(function (slot) {
          var input = slot.querySelector("[data-closing-file]"), hint = slot.querySelector("[data-closing-hint]");
          function show(url, text) {
            slot.querySelector("[data-closing-url]").value = url;
            slot.querySelector("[data-closing-preview]").src = url;
            slot.querySelector("[data-closing-preview]").classList.toggle("hidden", !url);
            slot.querySelector("[data-closing-empty]").classList.toggle("hidden", !!url);
            slot.querySelector("[data-closing-remove]").classList.toggle("hidden", !url);
            hint.textContent = text;
            slot.dispatchEvent(new Event("change", { bubbles: true }));
          }
          input.addEventListener("change", function () {
            if (!input.files.length) return;
            hint.textContent = "Subiendo imagen…";
            input.disabled = true;
            request("commercial_settings_video_closing", { closing_image: input.files[0] }).then(function (data) {
              show(data.url, data.message);
            }).catch(function (error) { hint.textContent = error.message; }).finally(function () { input.disabled = false; input.value = ""; });
          });
          slot.querySelector("[data-closing-remove]").addEventListener("click", function () { show("", "Se quitará al pulsar Guardar."); });
        });
      },
      collect: function (form) {
        var data = { general: "", tipos: {}, portada: {} };
        form.querySelectorAll("[data-closing-slot]").forEach(function (slot) {
          var key = slot.getAttribute("data-closing-slot"), url = slot.querySelector("[data-closing-url]").value;
          if (key === "general") data.general = url; else if (key === "marco") data.portada.marco = url; else if (url) data.tipos[key] = url;
        });
        ["color_tipo", "color_franja", "color_texto_franja"].forEach(function (name) { data.portada[name] = form.querySelector('[name="' + name + '"]').value; });
        ["aclarado", "altura"].forEach(function (name) { data.portada[name] = Number(form.querySelector('[name="' + name + '"]').value); });
        return data;
      },
    },
    aseo: {
      title: "Calculadora de aseo",
      html: function (settings) {
        var hints = {
          salario: "Valor compartido: también lo usan actas, reportes administrativos y revisiones.",
          factor_prestacional: "Compartido con Avisos en fachada. Divide la mano de obra para el costo real del funcionario.",
          valor_pasaje_trans: "El auxilio del trabajador es el 50 % de dos pasajes.",
        };
        var globals = (settings.globals || []).map(function (row) {
          return '<label class="block text-left"><span class="block text-xs font-semibold text-on-surface mb-1">' + esc(row.label) + (row.percent ? " (%)" : "") + "</span>" +
            '<input class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" type="text" inputmode="decimal" name="' + esc(row.key) + '" value="' + esc(String(row.value).replace(".", ",")) + '" data-cleaning-global required>' +
            (hints[row.key] || row.percent ? '<span class="block text-[11px] text-secondary mt-1">' + esc(hints[row.key] || "En porcentaje (19 = 19 %).") + "</span>" : "") + "</label>";
        }).join("");
        function table(key, title, note, columns) {
          function line(row) {
            return "<tr data-cleaning-row>" + columns.map(function (column) {
              var value = row[column[1]] == null ? "" : String(row[column[1]]);
              return '<td class="py-1 px-1"><input class="w-full px-2 py-1 rounded-lg border border-outline-variant/40 text-sm" type="text"' + (column[2] ? ' inputmode="decimal"' : "") + ' data-field="' + column[1] + '" value="' + esc(column[2] ? value.replace(".", ",") : value) + '"></td>';
            }).join("") + '<td class="py-1 px-1 text-right"><button type="button" class="px-2 py-1 rounded-lg text-rose-700 hover:bg-rose-50 text-xs font-semibold" data-cleaning-remove-row aria-label="Quitar fila">Quitar</button></td></tr>';
          }
          var empty = {};
          return '<section class="text-left" data-cleaning-table="' + key + '"><div class="flex flex-wrap items-center justify-between gap-2 mb-1"><div><h4 class="text-sm font-bold text-on-surface">' + esc(title) + '</h4><p class="text-[11px] text-secondary">' + esc(note) + "</p></div>" +
            '<button type="button" class="px-3 py-1 rounded-lg bg-surface-container text-xs font-semibold" data-cleaning-add-row>Agregar fila</button></div>' +
            '<div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-[11px] uppercase tracking-wider text-secondary border-b border-surface-container">' +
            columns.map(function (column) { return '<th class="py-2 px-1 text-left">' + esc(column[0]) + "</th>"; }).join("") + "<th></th></tr></thead><tbody>" +
            (settings[key] || []).map(line).join("") + "</tbody></table></div><template data-cleaning-row-template>" + line(empty) + "</template></section>";
        }
        return '<form data-config-form class="text-left space-y-5">' +
          intro("Tarifas y márgenes de la calculadora de aseo. Se guardan en la misma configuración que usan el panel inmobiliario y el plugin de WordPress.") +
          '<section><h4 class="text-sm font-bold text-on-surface mb-2">Variables globales</h4><div class="grid grid-cols-1 sm:grid-cols-2 gap-3">' + globals + "</div></section>" +
          table("insumos", "Insumos", "Costo por unidad y consumo por m².", [["Nombre", "nombre", false], ["Unidad", "unidad", false], ["Costo", "costo", true], ["Consumo / m²", "consumo", true]]) +
          table("transporte", "Tarifas de transporte", "Valor por trayecto: con funcionario se cobra ida y regreso (×2).", [["Rango (km)", "rango", false], ["Valor por trayecto", "valor", true]]) +
          table("tramos", "Tramos de m² y horas", 'Cada área usa el primer tramo cuyo "hasta" la cubre; por encima del último se suma 1 hora cada 50 m².', [["Desde (m²)", "desde", true], ["Hasta (m²)", "hasta", true], ["Horas", "horas", true]]) +
          "</form>";
      },
      bind: function (popup) {
        popup.addEventListener("click", function (event) {
          var add = event.target.closest("[data-cleaning-add-row]");
          if (add) {
            var box = add.closest("[data-cleaning-table]");
            box.querySelector("tbody").insertAdjacentHTML("beforeend", box.querySelector("[data-cleaning-row-template]").innerHTML);
            return;
          }
          var remove = event.target.closest("[data-cleaning-remove-row]");
          if (remove) remove.closest("tr").remove();
        });
      },
      collect: function (form) {
        var data = {};
        form.querySelectorAll("[data-cleaning-global]").forEach(function (input) { data[input.name] = input.value; });
        form.querySelectorAll("[data-cleaning-table]").forEach(function (box) {
          var key = box.getAttribute("data-cleaning-table");
          data[key] = Array.prototype.map.call(box.querySelectorAll("tbody [data-cleaning-row]"), function (row) {
            var item = {};
            row.querySelectorAll("[data-field]").forEach(function (input) { item[input.getAttribute("data-field")] = input.value; });
            return item;
          });
          if (!data[key].length) throw new Error("Agrega al menos una fila en " + box.querySelector("h4").textContent + ".");
        });
        return data;
      },
    },
    // Campañas compartidas del Generador UTM (Herramientas). En dashboard-marketing cada navegador guardaba sus opciones.
    // Medios y fuentes ya no se configuran aquí: el generador usa la lista única de Configuración › Medios.
    utm: {
      title: "Generador UTM",
      lists: [
        ["campanas", "Campañas", "Van en utm_campaign. El nombre es el que ven los funcionarios; el valor es el que queda en el tracker.", false],
      ],
      html: function (settings) {
        function line(row) {
          return '<tr data-utm-row><td class="py-1 px-1"><input class="w-full px-2 py-1 rounded-lg border border-outline-variant/40 text-sm" type="text" maxlength="60" data-field="label" value="' + esc(row.label || "") + '" placeholder="Nombre visible"></td>' +
            '<td class="py-1 px-1"><input class="w-full px-2 py-1 rounded-lg border border-outline-variant/40 text-sm font-mono" type="text" maxlength="100" data-field="value" value="' + esc(row.value || "") + '" placeholder="Se toma del nombre"></td>' +
            '<td class="py-1 px-1 text-right"><button type="button" class="px-2 py-1 rounded-lg text-rose-700 hover:bg-rose-50 text-xs font-semibold" data-utm-remove-row aria-label="Quitar fila">Quitar</button></td></tr>';
        }
        return '<form data-config-form class="text-left space-y-5">' +
          intro("Campañas que ofrece Herramientas › Generador UTM a todo el equipo. Los valores se guardan en minúsculas, sin tildes ni espacios; los repetidos se descartan. El medio del enlace sale de la lista única de <strong>Configuración › Medios</strong>.") +
          this.lists.map(function (list) {
            return '<section class="text-left" data-utm-list="' + list[0] + '" data-required="' + (list[3] ? "1" : "0") + '"><div class="flex flex-wrap items-center justify-between gap-2 mb-1"><div><h4 class="text-sm font-bold text-on-surface">' + esc(list[1]) + '</h4><p class="text-[11px] text-secondary">' + esc(list[2]) + "</p></div>" +
              '<button type="button" class="px-3 py-1 rounded-lg bg-surface-container text-xs font-semibold" data-utm-add-row>Agregar fila</button></div>' +
              '<div class="overflow-x-auto max-h-[30vh] overflow-y-auto"><table class="w-full text-sm"><thead><tr class="text-[11px] uppercase tracking-wider text-secondary border-b border-surface-container"><th class="py-2 px-1 text-left">Nombre visible</th><th class="py-2 px-1 text-left">Valor en la URL</th><th></th></tr></thead><tbody>' +
              (settings[list[0]] || []).map(line).join("") + "</tbody></table></div><template data-utm-row-template>" + line({}) + "</template></section>";
          }).join("") + "</form>";
      },
      bind: function (popup) {
        popup.addEventListener("click", function (event) {
          var add = event.target.closest("[data-utm-add-row]");
          if (add) {
            var box = add.closest("[data-utm-list]");
            box.querySelector("tbody").insertAdjacentHTML("beforeend", box.querySelector("[data-utm-row-template]").innerHTML);
            var rows = box.querySelectorAll("tbody [data-utm-row]");
            rows[rows.length - 1].querySelector("input").focus();
            return;
          }
          var remove = event.target.closest("[data-utm-remove-row]");
          if (remove) remove.closest("tr").remove();
        });
      },
      collect: function (form) {
        var data = {};
        form.querySelectorAll("[data-utm-list]").forEach(function (box) {
          var key = box.getAttribute("data-utm-list");
          data[key] = Array.prototype.map.call(box.querySelectorAll("tbody [data-utm-row]"), function (row) {
            return { label: row.querySelector('[data-field="label"]').value.trim(), value: row.querySelector('[data-field="value"]').value.trim() };
          }).filter(function (item) { return item.label || item.value; });
          if (box.getAttribute("data-required") === "1" && !data[key].length) throw new Error("Agrega al menos una opción en " + box.querySelector("h4").textContent + ".");
        });
        return data;
      },
    },
    // Catálogos de Herramientas › Plan estratégico (las tablas CCT del plugin Gestor Estratégico de WordPress). Cada
    // catálogo se guarda completo: los cambios de nombre pasan a los registros del plan que lo usan, lo que está en uso
    // no se puede quitar y eliminar pide una confirmación.
    plan: {
      title: "Plan estratégico",
      html: function (settings) {
        var input = 'class="w-full px-2 py-1 rounded-lg border border-outline-variant/40 text-sm" type="text"';
        function line(fields, row) {
          var used = Number(row.uso || 0);
          return '<tr data-plan-row data-id="' + esc(row.id || "") + '"><td class="py-1 px-1"><input ' + input + ' maxlength="200" data-field="nombre" value="' + esc(row.nombre || "") + '" placeholder="Nombre"></td>' +
            Object.keys(fields).map(function (field) {
              return '<td class="py-1 px-1"><input ' + input + ' maxlength="2000" data-field="' + esc(field) + '" value="' + esc(row[field] || "") + '" placeholder="' + esc(fields[field]) + '"></td>';
            }).join("") +
            '<td class="py-1 px-1 text-right text-[11px] text-secondary">' + (used ? "En uso: " + used : "") + "</td>" +
            '<td class="py-1 px-1 text-right">' + (used ? "" : '<button type="button" class="px-2 py-1 rounded-lg text-rose-700 hover:bg-rose-50 text-xs font-semibold" data-plan-remove>Quitar</button>') + "</td></tr>";
        }
        return '<form data-config-form class="text-left space-y-3">' +
          intro("Listas que usa <strong>Herramientas › Plan estratégico</strong> (las mismas del Gestor Estratégico de WordPress). Si cambias un nombre, los objetivos, metas y campañas que lo usan quedan con el nombre nuevo. Lo que está en uso no se puede quitar.") +
          Object.keys(settings || {}).map(function (key) {
            var catalog = settings[key] || {};
            var fields = catalog.fields || {};
            return '<details class="text-left rounded-xl border border-surface-container p-3" data-plan-catalog="' + esc(key) + '"><summary class="cursor-pointer text-sm font-bold text-on-surface">' + esc(catalog.label) + ' <span class="text-[11px] font-normal text-secondary">(' + (catalog.rows || []).length + ")</span></summary>" +
              '<div class="flex flex-wrap items-center justify-between gap-2 my-2"><p class="text-[11px] text-secondary">' + esc(catalog.hint || "") + '</p><button type="button" class="px-3 py-1 rounded-lg bg-surface-container text-xs font-semibold" data-plan-add-row>Agregar fila</button></div>' +
              '<div class="overflow-x-auto max-h-[40vh] overflow-y-auto"><table class="w-full text-sm"><thead><tr class="text-[11px] uppercase tracking-wider text-secondary border-b border-surface-container"><th class="py-2 px-1 text-left">Nombre</th>' +
              Object.keys(fields).map(function (field) { return '<th class="py-2 px-1 text-left">' + esc(fields[field]) + "</th>"; }).join("") +
              "<th></th><th></th></tr></thead><tbody>" + (catalog.rows || []).map(function (row) { return line(fields, row); }).join("") + "</tbody></table></div>" +
              "<template data-plan-row-template>" + line(fields, {}) + "</template></details>";
          }).join("") +
          '<label class="hidden items-center gap-2 p-3 rounded-xl bg-rose-50 text-sm text-rose-800" data-plan-confirm><input type="checkbox" name="confirm_delete" value="1"><span>Confirmo que se eliminarán <b data-plan-removed-count>0</b> elemento(s) de los catálogos.</span></label>' +
          "</form>";
      },
      bind: function (popup) {
        function refresh() {
          var removed = popup.querySelectorAll('[data-plan-row][data-removed="1"]').length;
          var confirm = popup.querySelector("[data-plan-confirm]");
          confirm.classList.toggle("hidden", !removed);
          confirm.classList.toggle("flex", removed > 0);
          popup.querySelector("[data-plan-removed-count]").textContent = String(removed);
          if (!removed) confirm.querySelector("input").checked = false;
        }
        popup.addEventListener("click", function (event) {
          var add = event.target.closest("[data-plan-add-row]");
          if (add) {
            var box = add.closest("[data-plan-catalog]");
            box.querySelector("tbody").insertAdjacentHTML("beforeend", box.querySelector("[data-plan-row-template]").innerHTML);
            var rows = box.querySelectorAll("tbody [data-plan-row]");
            rows[rows.length - 1].querySelector("input").focus();
            return;
          }
          var remove = event.target.closest("[data-plan-remove]");
          if (!remove) return;
          var row = remove.closest("[data-plan-row]");
          if (!row.getAttribute("data-id")) {
            row.remove();
            return;
          }
          // Las filas guardadas quedan marcadas hasta guardar: se recuperan con "Deshacer".
          var marked = row.getAttribute("data-removed") !== "1";
          row.setAttribute("data-removed", marked ? "1" : "0");
          row.style.opacity = marked ? "0.45" : "";
          row.querySelectorAll("input").forEach(function (field) { field.disabled = marked; });
          remove.textContent = marked ? "Deshacer" : "Quitar";
          refresh();
        });
      },
      collect: function (form) {
        var data = {};
        form.querySelectorAll("[data-plan-catalog]").forEach(function (box) {
          data[box.getAttribute("data-plan-catalog")] = Array.prototype.filter.call(box.querySelectorAll("tbody [data-plan-row]"), function (row) {
            return row.getAttribute("data-removed") !== "1";
          }).map(function (row) {
            var item = { id: Number(row.getAttribute("data-id") || 0) };
            row.querySelectorAll("[data-field]").forEach(function (field) { item[field.getAttribute("data-field")] = field.value.trim(); });
            return item;
          }).filter(function (item) {
            return item.id || Object.keys(item).some(function (key) { return key !== "id" && item[key]; });
          });
        });
        var removed = form.querySelectorAll('[data-plan-row][data-removed="1"]').length;
        var confirmed = form.querySelector('[name="confirm_delete"]').checked;
        if (removed && !confirmed) throw new Error("Marca la confirmación para eliminar " + removed + " elemento(s).");
        data.confirm_delete = removed > 0 && confirmed;
        return data;
      },
    },
    // Lista única de Medios (tabla scm_medios): registros, glosario de los formularios, Generador UTM y analítica web.
    medios: {
      title: "Medios",
      manage: true,
      html: function (settings) {
        return '<div class="text-left space-y-4" data-medios-root>' + mediosBody(settings) + "</div>";
      },
      bind: function (popup, settings) { bindMedios(popup, settings); },
    },
    // Promoción › Analítica web: IPs internas, retención de visitas crudas y dominios propios. El estado de los
    // resúmenes es solo lectura (lo mueve la tarea programada y la puesta al día al abrir la pantalla). Bajar los días de
    // "Conservar visitas crudas" programa un borrado que no se deshace: pide una confirmación explícita en el mismo popup.
    analitica: {
      title: "Analítica web",
      html: function (settings) {
        var status = settings.status || {};
        var purge = status.last_purge || {};
        var rebuild = status.rebuild || {};
        var number = function (value) { return value == null ? "sin dato" : Number(value).toLocaleString("es-CO"); };
        // dd/mm/aaaa hh:mm de "AAAA-MM-DD HH:MM:SS" (o dd/mm/aaaa de "AAAA-MM-DD").
        var stamp = function (value) {
          var match = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(String(value || ""));
          return match ? match[3] + "/" + match[2] + "/" + match[1] + (match[4] ? " " + match[4] + ":" + match[5] : "") : String(value || "");
        };
        var area = function (name, label, hint, values, placeholder) {
          return '<label class="block text-left"><span class="block text-xs font-semibold text-on-surface mb-1">' + esc(label) + "</span>" +
            '<textarea class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm font-mono" rows="4" name="' + name + '" placeholder="' + esc(placeholder) + '">' + esc((values || []).join("\n")) + "</textarea>" +
            '<span class="block text-[11px] text-secondary mt-1">' + esc(hint) + "</span></label>";
        };
        var rows = [
          ["Última visita resumida", status.last_fecha ? stamp(status.last_fecha) : "Todavía no se ha resumido nada"],
          ["Visitas pendientes por resumir", number(status.pending)],
          ["Última actualización", status.updated_at ? stamp(status.updated_at) : "—"],
          ["Última limpieza de visitas crudas", purge.deleted ? number(purge.deleted) + " visitas del " + stamp(String(purge.first || "").slice(0, 10)) + " al " + stamp(String(purge.last || "").slice(0, 10)) + " (el " + stamp(purge.at) + ")" : "Nunca"],
        ];
        if (rebuild.from) rows.push(["Recálculo en curso", "Desde el " + stamp(rebuild.from) + ", va en el " + stamp(rebuild.next)]);
        var retention = Number(settings.raw_retention_days || 0);
        return '<form data-config-form class="text-left space-y-4" data-analytics-config data-initial-retention="' + esc(String(retention)) + '">' +
          intro("Cómo se cuentan las visitas en Promoción › Analítica web. Los cambios de IPs internas y de dominios propios se aplican a las visitas nuevas; para recalcular meses anteriores, pide a sistemas que recalculen desde una fecha.") +
          '<section class="space-y-3">' + area("internal_ips", "IPs internas (oficina y equipo)", "Una por línea: IP exacta (IPv4 o IPv6), rango CIDR (190.0.0.0/24) o prefijo IPv4 (190.0.0.).", settings.internal_ips, "190.0.0.10\n10.0.0.0/8") +
          area("own_domains", "Dominios propios", "Una por línea. Las visitas que llegan desde ellos cuentan como navegación interna, no como sitio de referencia.", settings.own_domains, "sucasainmobiliaria.com.co") +
          '<label class="block text-left"><span class="block text-xs font-semibold text-on-surface mb-1">Conservar visitas crudas (días)</span>' +
          numberField("raw_retention_days", retention, 0, settings.max_retention_days || 3650) +
          '<span class="block text-[11px] text-secondary mt-1">0 = no borrar nunca. Con un número (mínimo 30), la tarea programada de sistemas borra las visitas ya resumidas más antiguas que eso y deja constancia. Las cifras de esta pantalla no cambian, pero el panel de marketing anterior pierde esas visitas en su propia analítica.</span></label>' +
          '<label class="hidden items-start gap-2 px-3 py-2 rounded-xl border border-red-200 bg-red-50 text-left cursor-pointer" data-retention-confirm><input type="checkbox" class="mt-1" name="confirm_retention"><span class="text-sm text-red-900" data-retention-confirm-text></span></label>' +
          "</section>" +
          '<section><h4 class="text-sm font-bold text-on-surface mb-1">Estado de los resúmenes</h4>' +
          tableHtml(["Dato", "Valor"], rows.map(function (row) {
            return '<tr><td class="py-2 px-2 font-medium text-on-surface">' + esc(row[0]) + '</td><td class="py-2 px-2 text-right" data-analytics-status>' + esc(row[1]) + "</td></tr>";
          })) +
          '<details class="mt-2 text-[11px] text-secondary"><summary class="cursor-pointer">Nota para sistemas</summary>Recalcular: <code>php bin/tracker-rollup.php --rebuild-from=AAAA-MM-DD</code>. Borrar visitas crudas según los días de arriba: <code>php bin/tracker-rollup.php --purge</code>.</details>' +
          "</section></form>";
      },
      bind: function (popup, settings) {
        bindMergeCampaigns(popup, settings);
        var form = popup.querySelector("[data-analytics-config]");
        var days = form.querySelector('[name="raw_retention_days"]');
        // Si deja de ser una reducción, la confirmación ya no aplica: se oculta y se desmarca.
        days.addEventListener("input", function () {
          if (!analyticsRetentionReduces(form)) analyticsRetentionConfirm(form, false);
        });
      },
      collect: function (form) {
        var days = String(form.querySelector('[name="raw_retention_days"]').value || "0").trim();
        if (!/^\d+$/.test(days)) throw new Error("Los días para conservar las visitas crudas deben ser un número entero.");
        if (Number(days) > 0 && Number(days) < 30) throw new Error("Conserva al menos 30 días de visitas crudas, o escribe 0 para no borrar nunca.");
        if (analyticsRetentionReduces(form) && !form.querySelector('[name="confirm_retention"]').checked) {
          analyticsRetentionConfirm(form, true);
          throw new Error("Confirma que entiendes el borrado de visitas crudas antes de guardar.");
        }
        return {
          internal_ips: form.querySelector('[name="internal_ips"]').value,
          own_domains: form.querySelector('[name="own_domains"]').value,
          raw_retention_days: days,
        };
      },
    },
    // Promoción › Material POP: categorías que se ofrecen al crear un producto y la API (la alerta de stock bajo va a quienes
    // se marquen en Notificaciones internas). Las categorías que ya usan productos se pueden quitar de la
    // lista: esos productos las conservan, pero no se ofrecen para productos nuevos.
    material_pop: {
      title: "Material POP",
      html: function (settings) {
        var usage = settings.category_usage || [];
        var listed = usage.filter(function (row) { return row.listed; }).map(function (row) { return row.name; });
        var unlisted = usage.filter(function (row) { return !row.listed && row.products > 0; });
        return '<form data-config-form class="text-left space-y-4">' +
          '<section><h4 class="text-sm font-bold text-on-surface mb-1">Categorías de productos</h4>' +
          intro("Una por línea. Son las que se ofrecen al crear o editar un producto en Promoción › Material POP.") +
          '<textarea class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" rows="5" name="categories" required>' + esc(listed.join("\n")) + "</textarea>" +
          (usage.length ? tableHtml(["Categoría", "Productos"], usage.map(function (row) {
            return '<tr><td class="py-2 px-2 font-medium text-on-surface">' + esc(row.name) + (row.listed ? "" : ' <small class="text-secondary">(fuera de la lista)</small>') + '</td><td class="py-2 px-2 text-right">' + esc(number(row.products)) + "</td></tr>";
          })) : "") +
          (unlisted.length ? '<p class="text-[11px] text-secondary mt-1">Las categorías fuera de la lista siguen en sus productos, pero no se ofrecen para productos nuevos.</p>' : "") +
          "</section>" +
          '<p class="text-[11px] text-secondary">Quién recibe la alerta de stock bajo se elige en Configuración › Notificaciones internas.</p>' +
          popApiHtml(settings) + "</form>";
      },
      bind: function (popup, settings) { bindPopApi(popup, settings); },
      collect: function (form) {
        var categories = String(form.querySelector('[name="categories"]').value || "").split(/\r?\n/).map(function (line) { return line.trim(); }).filter(Boolean);
        if (!categories.length) throw new Error("Deja al menos una categoría de productos.");
        var api = form.querySelector('[name="api_enabled"]').checked;
        if (api && form.getAttribute("data-pop-token") !== "1") throw new Error("Genera el token de la API antes de activarla.");
        return { categories: categories, api_enabled: api };
      },
    },
    // Banner y link de la revista, en las mismas filas de jet_cct_confi_sistema que usaba dashboard-marketing (views/settings.php).
    banner_revista: {
      title: "Banner y revista",
      html: function (settings) {
        return '<form data-config-form class="text-left space-y-4"><section><h4 class="text-sm font-bold text-on-surface mb-1">Imagen del banner</h4>' +
          intro("Es la imagen superior de los correos. Si subes una imagen nueva, se guarda de una vez y se reduce para que el correo no pese.") +
          '<img class="w-full max-h-40 object-contain rounded-xl border border-surface-container mb-2' + (settings.banner ? "" : " hidden") + '" src="' + esc(settings.banner) + '" alt="Banner actual" data-banner-preview>' +
          '<input class="w-full text-sm mb-1" type="file" accept="image/jpeg,image/png,image/webp" data-banner-file>' +
          '<p class="hidden text-sm mb-2" data-banner-status></p>' +
          '<label class="block"><span class="block text-xs font-semibold text-on-surface mb-1">Dirección de la imagen</span><input class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" name="banner_url" value="' + esc(settings.banner) + '" placeholder="https://..."></label></section>' +
          '<section><h4 class="text-sm font-bold text-on-surface mb-1">Link de la revista</h4>' + intro("Edición de la revista que se enlaza desde los correos.") +
          '<input class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" name="link_revista" value="' + esc(settings.link_revista) + '" placeholder="https://..."></section></form>';
      },
      bind: function (popup) {
        var input = popup.querySelector("[data-banner-file]");
        var status = popup.querySelector("[data-banner-status]");
        input.addEventListener("change", function () {
          if (!input.files.length) return;
          status.textContent = "Subiendo imagen…";
          status.className = "text-sm mb-2 text-secondary";
          input.disabled = true;
          request("commercial_settings_banner", { banner_image: input.files[0] }).then(function (data) {
            popup.querySelector('[name="banner_url"]').value = data.url;
            var preview = popup.querySelector("[data-banner-preview]");
            preview.src = data.url;
            preview.classList.remove("hidden");
            status.textContent = data.message;
            status.className = "text-sm mb-2 text-emerald-800";
          }).catch(function (error) {
            status.textContent = error.message;
            status.className = "text-sm mb-2 text-red-700";
          }).finally(function () { input.disabled = false; input.value = ""; });
        });
      },
      collect: function (form) {
        return { banner_url: form.querySelector('[name="banner_url"]').value.trim(), link_revista: form.querySelector('[name="link_revista"]').value.trim() };
      },
    },
  };

  // Configuración › Analítica web › Unificar campañas (dashboard-marketing views/analytics.php): corrige nombres en el historial.
  // Pide un segundo clic porque no se puede deshacer desde aquí.
  function bindMergeCampaigns(popup, settings) {
    var form = popup.querySelector("[data-config-form]");
    var campaigns = settings.campaigns || [];
    if (!form || !campaigns.length) return;
    form.insertAdjacentHTML("beforeend", '<section class="text-left mt-4" data-merge-campaign><h4 class="text-sm font-bold text-on-surface mb-1">Unificar campañas</h4>' +
      intro("Corrige nombres mal escritos: las visitas de la campaña de origen pasan a la de destino, también en los resúmenes. No se puede deshacer desde aquí.") +
      '<div class="grid grid-cols-1 sm:grid-cols-2 gap-2"><label class="block"><span class="block text-xs font-semibold text-on-surface mb-1">Campaña con el nombre mal escrito</span><select class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" data-merge-from><option value="">Selecciona una campaña</option>' +
      campaigns.map(function (row) { return '<option value="' + esc(row.slug) + '">' + esc(row.slug) + " (" + Number(row.hits).toLocaleString("es-CO") + " visitas)</option>"; }).join("") + "</select></label>" +
      '<label class="block"><span class="block text-xs font-semibold text-on-surface mb-1">Nombre correcto</span><input class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" maxlength="120" list="scm-merge-campaigns" data-merge-to placeholder="Una campaña existente o un nombre nuevo"><datalist id="scm-merge-campaigns">' +
      campaigns.map(function (row) { return '<option value="' + esc(row.slug) + '"></option>'; }).join("") + "</datalist></label></div>" +
      '<p class="hidden mt-2 px-3 py-2 rounded-xl border border-red-200 bg-red-50 text-sm text-red-900" data-merge-warning></p>' +
      '<p class="hidden mt-2 text-sm" data-merge-result></p>' +
      '<button type="button" class="mt-2 px-3 py-1 rounded-lg bg-surface-container text-xs font-semibold" data-merge-run>Unificar</button></section>');
    var box = popup.querySelector("[data-merge-campaign]");
    var from = box.querySelector("[data-merge-from]");
    var to = box.querySelector("[data-merge-to]");
    var button = box.querySelector("[data-merge-run]");
    var warning = box.querySelector("[data-merge-warning]");
    var result = box.querySelector("[data-merge-result]");
    var armed = false;
    var disarm = function () {
      armed = false;
      warning.classList.add("hidden");
      button.textContent = "Unificar";
    };
    from.addEventListener("change", disarm);
    to.addEventListener("input", disarm);
    button.addEventListener("click", function () {
      var source = from.value;
      var target = to.value.trim();
      result.classList.add("hidden");
      if (!source || !target) {
        result.textContent = "Elige la campaña y escribe el nombre correcto.";
        result.className = "mt-2 text-sm text-red-700";
        return;
      }
      if (!armed) {
        armed = true;
        warning.textContent = 'Todas las visitas de "' + source + '" quedarán en "' + target + '".';
        warning.classList.remove("hidden");
        button.textContent = "Sí, unificar";
        return;
      }
      button.disabled = true;
      request("commercial_settings_save", { section: "analitica", payload: JSON.stringify({ op: "merge_campaign", from: source, to: target }) }).then(function (data) {
        result.textContent = data.message;
        result.className = "mt-2 text-sm text-emerald-800";
        var option = Array.prototype.find.call(from.options, function (item) { return item.value === source; });
        if (option) option.remove();
        to.value = "";
        disarm();
      }).catch(function (error) {
        result.textContent = error.message;
        result.className = "mt-2 text-sm text-red-700";
        disarm();
      }).finally(function () { button.disabled = false; });
    });
  }

  // ── Configuración › Material POP › API para formularios ─────────────────
  // El token completo solo se ve justo después de generarlo (el servidor guarda su hash). Generar otro deja sin servicio
  // a los formularios que usen el anterior: pide un segundo clic de confirmación en el mismo popup.
  function popApiHtml(settings) {
    var url = settings.api_url || "inventory-api.php";
    var status = settings.api_token_set
      ? "Token activo terminado en …" + esc(settings.api_token_hint) + (settings.api_token_created ? " (generado el " + esc(String(settings.api_token_created).slice(0, 16)) + ")" : "") + "."
      : "Todavía no hay token.";
    var example = 'curl -X POST "' + url + '/deliveries" \\\n  -H "Authorization: Bearer TU_TOKEN" -H "Content-Type: application/json" \\\n' +
      "  -d '{\"external_id\":\"form-0001\",\"nombre\":\"Laura Gómez\",\"documento\":\"1001\",\"producto\":\"LLA-1\",\"cantidad\":2}'";
    return '<section data-pop-api><h4 class="text-sm font-bold text-on-surface mb-1">API para formularios y sistemas externos</h4>' +
      intro("Permite que un formulario (por ejemplo, un webhook de JetFormBuilder) registre entregas y consulte existencias. Las entregas quedan con origen Integración y avisan de stock bajo igual que las del panel.") +
      '<label class="flex items-start gap-2 px-3 py-2 rounded-xl border border-surface-container bg-white cursor-pointer text-left mb-2"><input type="checkbox" class="mt-1" name="api_enabled"' + (settings.api_enabled ? " checked" : "") + '><span class="text-sm text-on-surface">Activar la API</span></label>' +
      '<div class="flex flex-wrap items-center gap-2 mb-2"><span class="text-sm text-on-surface" data-pop-token-status>' + status + "</span>" +
      '<button type="button" class="px-3 py-1 rounded-lg bg-surface-container text-xs font-semibold" data-pop-token-generate>' + (settings.api_token_set ? "Generar otro token" : "Generar token") + "</button></div>" +
      '<div class="hidden mb-2 px-3 py-2 rounded-xl border border-red-200 bg-red-50 text-sm text-red-900" data-pop-token-warning>Los formularios que usan el token actual dejarán de funcionar hasta que les pongas el nuevo. Vuelve a pulsar el botón para confirmar.</div>' +
      '<div class="hidden mb-2" data-pop-token-box><span class="block text-xs font-semibold text-on-surface mb-1">Token nuevo (cópialo ahora, no se vuelve a mostrar)</span>' +
      '<input class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm font-mono" readonly data-pop-token-value></div>' +
      tableHtml(["Uso", "Dirección"], [
        ["Consultar productos (GET)", url + "/products"],
        ["Registrar entrega (POST)", url + "/deliveries"],
      ].map(function (row) {
        return '<tr><td class="py-2 px-2 font-medium text-on-surface">' + esc(row[0]) + '</td><td class="py-2 px-2 text-right font-mono text-[11px] break-all">' + esc(row[1]) + "</td></tr>";
      })) +
      '<details class="mt-2 text-[11px] text-secondary"><summary class="cursor-pointer font-semibold">Campos y ejemplo</summary>' +
      '<p class="mt-1">El token va en el encabezado <code>Authorization: Bearer …</code> o <code>X-Inventory-Token</code>; si el formulario no deja poner encabezados, en un campo <code>token</code> del envío (nunca en la dirección). Acepta JSON o campos de formulario.</p>' +
      '<p class="mt-1"><b>Quién recibe:</b> <code>nombre</code> (obligatorio), <code>documento</code>, <code>tipo</code>, <code>observaciones</code>. <b>Producto:</b> <code>producto</code> (id o SKU) y <code>cantidad</code>, o varios en <code>productos</code>: <code>[{"producto":"LLA-1","cantidad":2}]</code>. <b>Sin duplicados:</b> manda un <code>id_envio</code> o <code>external_id</code> único por envío; si se repite, no se descuenta otra vez. Opcionales: <code>fecha</code> (si falta, el momento del envío) y <code>evidencias</code> (enlaces HTTPS).</p>' +
      '<pre class="mt-1 p-2 rounded-lg bg-surface-container whitespace-pre-wrap break-all font-mono">' + esc(example) + "</pre></details></section>";
  }

  function bindPopApi(popup, settings) {
    var form = popup.querySelector("[data-config-form]");
    var root = popup.querySelector("[data-pop-api]");
    if (!form || !root) return;
    form.setAttribute("data-pop-token", settings && settings.api_token_set ? "1" : "0");
    var button = root.querySelector("[data-pop-token-generate]");
    var warning = root.querySelector("[data-pop-token-warning]");
    var armed = false;
    button.addEventListener("click", function () {
      if (form.getAttribute("data-pop-token") === "1" && !armed) {
        armed = true;
        warning.classList.remove("hidden");
        button.textContent = "Sí, generar otro token";
        return;
      }
      button.disabled = true;
      request("commercial_settings_save", { section: "material_pop", payload: JSON.stringify({ op: "rotate_token" }) }).then(function (data) {
        var token = (data.result || {}).token || "";
        var box = root.querySelector("[data-pop-token-box]");
        var input = root.querySelector("[data-pop-token-value]");
        input.value = token;
        box.classList.remove("hidden");
        warning.classList.add("hidden");
        input.focus();
        input.select();
        form.setAttribute("data-pop-token", "1");
        root.querySelector("[data-pop-token-status]").textContent = "Token activo terminado en …" + token.slice(-4) + ".";
        button.textContent = "Generar otro token";
        armed = false;
      }).catch(function (error) {
        window.Swal.showValidationMessage(error.message || "No se pudo generar el token.");
      }).then(function () { button.disabled = false; });
    });
  }

  // Configuración › Analítica web: ¿los días de "Conservar visitas crudas" bajan (de 0 = nunca, o de un número mayor)?
  function analyticsRetentionReduces(form) {
    var initial = Number(form.getAttribute("data-initial-retention") || 0);
    var days = Number(String(form.querySelector('[name="raw_retention_days"]').value || "0").trim());
    return days > 0 && (initial === 0 || days < initial);
  }

  function analyticsRetentionConfirm(form, show) {
    var box = form.querySelector("[data-retention-confirm]");
    var input = box.querySelector("input");
    var days = String(form.querySelector('[name="raw_retention_days"]').value || "0").trim();
    box.querySelector("[data-retention-confirm-text]").textContent = "Entiendo que se conservan solo los últimos " + days +
      " días de visitas crudas: las más antiguas se borran y no se pueden recuperar. El panel de marketing anterior también las pierde.";
    box.classList.toggle("hidden", !show);
    box.classList.toggle("flex", show);
    if (!show) input.checked = false;
  }

  // ── Configuración › Medios ────────────────────────────────────────────
  var MEDIOS_ACTIONS = { rename: "Renombrar", aliases: "Alias", merge: "Unir con…", toggle: "" };

  function number(value) { return Number(value || 0).toLocaleString("es-CO"); }

  function tableCounts(counts, labels) {
    var parts = Object.keys(counts || {}).filter(function (table) { return Number(counts[table]) > 0; }).map(function (table) {
      return esc((labels || {})[table] || table) + ": " + number(counts[table]);
    });
    return parts.length ? parts.join(" · ") : "Ningún registro";
  }

  function medioOptions(medios, exceptId) {
    return '<option value="">Elige un medio…</option>' + (medios || []).filter(function (row) { return row.id !== exceptId; }).map(function (row) {
      return '<option value="' + esc(String(row.id)) + '">' + esc(row.nombre) + (row.activo ? "" : " (inactivo)") + "</option>";
    }).join("");
  }

  function mediosBody(settings) {
    var medios = settings.medios || [];
    var usage = settings.usage || {};
    var ready = !!settings.ready;
    var unresolved = settings.unresolved || { records: [], variants: [], visits: [] };
    var labels = settings.tables || {};
    var button = function (attrs, text, tone) {
      return '<button type="button" class="px-2 py-1 rounded-lg text-xs font-semibold ' + (tone || "bg-surface-container text-on-surface hover:bg-surface-container-high") + '" ' + attrs + ">" + esc(text) + "</button>";
    };
    var html = '<p class="hidden" data-medios-status role="status" aria-live="polite"></p>' + intro("Una sola lista de medios (cómo llegó el cliente o la visita) para las columnas <strong>medio</strong> de llamadas, tareas, cierres, contratos, estudios y solicitudes, el glosario <strong>Medio de llamada</strong> de los formularios, el Generador UTM y la analítica web. Renombrar o unir cambia los registros con ese nombre exacto y deja el nombre anterior como alias.");
    if (!ready) {
      html += '<p class="text-sm rounded-xl border border-amber-200 bg-amber-50 text-amber-900 px-3 py-2" data-medios-not-ready>La lista todavía no está instalada en la base: pide a sistemas que ejecuten <code>php bin/medios-normalize.php --apply</code>. Mientras tanto se muestra la lista inicial y no se puede editar.</p>';
    }
    if (settings.error) html += '<p class="text-sm text-rose-700">' + esc(settings.error) + "</p>";
    if (settings.analytics_pending) {
      html += '<p class="text-xs rounded-xl border border-sky-200 bg-sky-50 text-sky-900 px-3 py-2" data-medios-analytics-pending>La analítica web aplica los últimos cambios de la lista en la siguiente corrida de la tarea programada (cada pocos minutos).</p>';
    }
    if (ready) {
      html += '<div class="flex flex-wrap items-end gap-2"><label class="flex-1 min-w-[12rem] text-left"><span class="block text-xs font-semibold text-on-surface mb-1">Nuevo medio</span>' +
        '<input class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" type="text" maxlength="60" data-medios-new placeholder="Ej.: Volante"></label>' +
        button("data-medios-add", "Agregar", "bg-inverse-surface text-white hover:bg-inverse-surface/90") + "</div>";
    }
    html += '<section><h4 class="text-sm font-bold text-on-surface mb-1">Lista (' + medios.length + ")</h4>" +
      '<div class="overflow-x-auto max-h-[38vh] overflow-y-auto border border-surface-container rounded-xl"><table class="w-full text-sm text-left"><thead><tr class="text-[11px] uppercase tracking-wider text-secondary border-b border-surface-container bg-surface-container-low">' +
      '<th class="py-2 px-2">Medio</th><th class="py-2 px-2">Valor UTM</th><th class="py-2 px-2">Alias</th><th class="py-2 px-2 text-right">Registros</th><th class="py-2 px-2"></th></tr></thead><tbody class="divide-y divide-surface-container">' +
      medios.map(function (row) {
        var actions = ready ? Object.keys(MEDIOS_ACTIONS).map(function (action) {
          var text = action === "toggle" ? (row.activo ? "Desactivar" : "Activar") : MEDIOS_ACTIONS[action];
          var tone = action === "toggle" && row.activo ? "bg-rose-50 text-rose-700 hover:bg-rose-100" : "";
          return button('data-medios-action="' + action + '" data-id="' + esc(String(row.id)) + '"', text, tone);
        }).join(" ") : "";
        return '<tr data-medio-row="' + esc(row.nombre) + '"' + (row.activo ? "" : ' class="opacity-60"') + '><td class="py-2 px-2 font-medium text-on-surface">' + esc(row.nombre) +
          (row.activo ? "" : ' <span class="text-[10px] font-bold uppercase text-secondary">inactivo</span>') + "</td>" +
          '<td class="py-2 px-2"><code class="text-xs">' + esc(row.slug) + "</code></td>" +
          '<td class="py-2 px-2 text-xs text-secondary">' + esc((row.aliases || []).join(", ")) + "</td>" +
          '<td class="py-2 px-2 text-right">' + number(usage[row.nombre]) + "</td>" +
          '<td class="py-2 px-2 text-right whitespace-nowrap">' + actions + "</td></tr>";
      }).join("") + "</tbody></table></div>" +
      '<p class="text-[11px] text-secondary mt-1">Un medio inactivo no se ofrece en los formularios ni en el Generador UTM, pero sus registros y visitas se siguen reconociendo. Las visitas sin enlace UTM cuentan como «' + esc(settings.direct || "Sin medio (directo)") + "».</p></section>";

    var rawRows = function (items, kind) {
      return items.map(function (item) {
        var where = kind === "visits" ? esc((item.pairs || []).slice(0, 3).join(" | ")) : tableCounts(item.tables, labels);
        var controls = "";
        if (ready) {
          controls = '<select class="px-2 py-1 rounded-lg border border-outline-variant/40 text-xs max-w-[11rem]" data-medios-raw-target>' + medioOptions(medios, null) + "</select> " +
            (kind !== "variants" ? button('data-medios-raw="alias"', "Agregar como alias") + " " : "") +
            (kind !== "visits" ? button('data-medios-raw="rewrite"', "Reescribir registros", "bg-amber-100 text-amber-900 hover:bg-amber-200") : "");
        }
        return '<tr data-medios-raw-row="' + esc(item.value) + '" data-kind="' + kind + '"><td class="py-2 px-2 font-medium text-on-surface">' + esc(item.value) +
          (item.medio ? ' <span class="text-[11px] text-secondary">→ ' + esc(item.medio) + "</span>" : "") + "</td>" +
          '<td class="py-2 px-2 text-right">' + number(item.total) + '</td><td class="py-2 px-2 text-xs text-secondary">' + where + "</td>" +
          '<td class="py-2 px-2 text-right whitespace-nowrap">' + controls + "</td></tr>";
      }).join("");
    };
    var groups = [
      ["records", "En los registros", "Valores que no corresponden a ningún medio. «Agregar como alias» los reconoce sin cambiar los registros; «Reescribir registros» los cambia por el medio elegido."],
      ["variants", "Escritos distinto", "Ya se reconocen (mayúsculas, tildes o alias), pero los registros no tienen el nombre exacto del medio."],
      ["visits", "En las visitas web", "utm_source / utm_medium que no se reconocen (se muestran con su texto en la analítica). Solo se pueden agregar como alias."],
    ];
    var total = groups.reduce(function (sum, group) { return sum + (unresolved[group[0]] || []).length; }, 0);
    html += '<section data-medios-unresolved><h4 class="text-sm font-bold text-on-surface mb-1">Valores sin reconocer (' + total + ")</h4>" +
      (total === 0 ? '<p class="text-sm text-secondary">Todos los valores de los registros y de las visitas corresponden a un medio de la lista.</p>' : groups.map(function (group) {
        var items = unresolved[group[0]] || [];
        if (!items.length) return "";
        return '<div class="mb-3"><p class="text-xs font-semibold text-on-surface">' + esc(group[1]) + '</p><p class="text-[11px] text-secondary mb-1">' + esc(group[2]) + "</p>" +
          '<div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="text-[11px] uppercase tracking-wider text-secondary border-b border-surface-container"><th class="py-2 px-2">Valor</th><th class="py-2 px-2 text-right">Cantidad</th><th class="py-2 px-2">Dónde</th><th class="py-2 px-2"></th></tr></thead><tbody class="divide-y divide-surface-container">' +
          rawRows(items, group[0]) + "</tbody></table></div></div>";
      }).join("")) + "</section>";

    var history = settings.history || [];
    if (history.length) {
      var actionLabels = { seed: "Lista creada", add: "Agregado", rename: "Renombrado", merge: "Unido", activate: "Activado", deactivate: "Desactivado", aliases: "Alias", alias: "Alias", rewrite: "Registros reescritos", normalize: "Normalización", revert: "Revertido", "import": "Importado del glosario" };
      html += '<details class="text-left"><summary class="cursor-pointer text-sm font-bold text-on-surface">Historial de cambios</summary><ul class="mt-2 space-y-1 text-xs text-secondary" data-medios-history>' +
        history.map(function (row) {
          var records = row.detail && row.detail.records ? Object.keys(row.detail.records).reduce(function (sum, key) { return sum + Number(row.detail.records[key] || 0); }, 0) : null;
          return "<li><strong>" + esc(actionLabels[row.action] || row.action) + "</strong> " + esc([row.from, row.to].filter(Boolean).join(" → ")) +
            (records !== null ? " · " + number(records) + " registros" : "") + ' <span class="text-secondary/70">' + esc(row.at) + (row.id_empleado ? " · funcionario " + esc(row.id_empleado) : "") + " · #" + esc(String(row.id)) + "</span></li>";
        }).join("") + "</ul></details>";
    }
    // Panel interno de confirmación (renombrar, alias, unir, desactivar, reescribir): no abre otro popup.
    html += '<div class="hidden fixed inset-0 z-[2000] items-center justify-center bg-slate-900/40 p-4" data-medios-panel role="dialog" aria-modal="true">' +
      '<div class="w-full max-w-md bg-white rounded-2xl shadow-xl p-4 text-left space-y-3" data-medios-panel-box></div></div>';
    return html;
  }

  function bindMedios(popup, initial) {
    var root = popup.querySelector("[data-medios-root]");
    var state = { settings: initial || {} };
    var panel = function () { return root.querySelector("[data-medios-panel]"); };

    function render(settings) {
      state.settings = settings || state.settings;
      root.innerHTML = mediosBody(state.settings);
    }

    // Mensajes dentro del popup (notify abriría otro SweetAlert y cerraría esta lista).
    function status(type, message) {
      var line = root.querySelector("[data-medios-status]");
      line.textContent = message || "";
      line.setAttribute("data-type", type);
      line.className = "text-sm rounded-xl px-3 py-2 " + (type === "error" ? "bg-rose-50 text-rose-800 border border-rose-200" : "bg-emerald-50 text-emerald-800 border border-emerald-200");
    }

    function find(id) {
      return (state.settings.medios || []).filter(function (row) { return String(row.id) === String(id); })[0] || null;
    }

    function op(payload) {
      return request("commercial_settings_save", { section: "medios", payload: JSON.stringify(payload) });
    }

    function closePanel() {
      var box = panel();
      box.classList.add("hidden");
      box.classList.remove("flex");
    }

    // Abre el panel con un cuerpo y un botón de confirmar; onConfirm devuelve la operación a enviar.
    function openPanel(title, body, confirmText, onConfirm, danger) {
      var box = panel();
      box.querySelector("[data-medios-panel-box]").innerHTML = '<h4 class="text-base font-bold text-on-surface">' + esc(title) + "</h4>" + body +
        '<p class="text-sm text-rose-700 hidden" data-medios-panel-error></p><div class="flex justify-end gap-2">' +
        '<button type="button" class="px-3 py-1.5 rounded-lg bg-surface-container text-sm font-semibold" data-medios-panel-cancel>Cancelar</button>' +
        '<button type="button" class="px-3 py-1.5 rounded-lg text-sm font-semibold text-white ' + (danger ? "bg-rose-600 hover:bg-rose-700" : "bg-inverse-surface hover:bg-inverse-surface/90") + '" data-medios-panel-confirm>' + esc(confirmText) + "</button></div>";
      box.classList.remove("hidden");
      box.classList.add("flex");
      var first = box.querySelector("input, textarea, select");
      if (first) first.focus();
      box.querySelector("[data-medios-panel-cancel]").addEventListener("click", closePanel);
      box.querySelector("[data-medios-panel-confirm]").addEventListener("click", function () {
        var error = box.querySelector("[data-medios-panel-error]");
        var payload;
        try {
          payload = onConfirm(box);
        } catch (problem) {
          error.textContent = problem.message;
          error.classList.remove("hidden");
          return;
        }
        var confirm = box.querySelector("[data-medios-panel-confirm]");
        confirm.disabled = true;
        op(payload).then(function (data) {
          closePanel();
          render((data.settings || {}).medios);
          status("success", data.message || "Cambios guardados.");
        }).catch(function (problem) {
          confirm.disabled = false;
          error.textContent = problem.message;
          error.classList.remove("hidden");
        });
      });
    }

    // Cuántos registros cambiarían (por tabla) antes de confirmar.
    function previewHtml(value, verb) {
      return op({ op: "preview", value: value }).then(function (data) {
        var result = data.result || {};
        return '<p class="text-sm text-on-surface" data-medios-preview data-total="' + esc(String(result.total || 0)) + '">' + esc(verb) + " <strong>" + number(result.total) + " registros</strong>" +
          (result.total ? " (" + tableCounts(result.preview, state.settings.tables) + ")" : "") + ".</p>";
      });
    }

    root.addEventListener("click", function (event) {
      var add = event.target.closest("[data-medios-add]");
      if (add) {
        var input = root.querySelector("[data-medios-new]");
        if (!input.value.trim()) { input.focus(); return; }
        add.disabled = true;
        op({ op: "add", nombre: input.value }).then(function (data) {
          render((data.settings || {}).medios);
          status("success", data.message);
        }).catch(function (problem) {
          add.disabled = false;
          status("error", problem.message);
        });
        return;
      }
      var action = event.target.closest("[data-medios-action]");
      if (action) {
        var medio = find(action.getAttribute("data-id"));
        if (!medio) return;
        var kind = action.getAttribute("data-medios-action");
        if (kind === "aliases") {
          openPanel("Alias de «" + medio.nombre + "»", '<p class="text-sm text-secondary">Otras formas en que llega este medio (en los registros o en utm_source / utm_medium), una por línea. Se comparan sin mayúsculas, tildes ni signos.</p>' +
            '<textarea class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm font-mono" rows="6" data-medios-aliases>' + esc((medio.aliases || []).join("\n")) + "</textarea>", "Guardar alias", function (box) {
            return { op: "aliases", id: medio.id, aliases: box.querySelector("[data-medios-aliases]").value.split(/\r?\n/) };
          });
          return;
        }
        if (kind === "toggle" && !medio.activo) {
          op({ op: "toggle", id: medio.id, active: 1 }).then(function (data) {
            render((data.settings || {}).medios);
            status("success", data.message);
          }).catch(function (problem) { status("error", problem.message); });
          return;
        }
        previewHtml(medio.nombre, kind === "toggle" ? "Lo usan" : "Cambiarán").then(function (preview) {
          if (kind === "toggle") {
            openPanel("Desactivar «" + medio.nombre + "»", preview + '<p class="text-sm text-secondary">Deja de ofrecerse en el glosario de los formularios y en el Generador UTM. Los registros no cambian y se sigue reconociendo en la analítica.</p>', "Desactivar", function () {
              return { op: "toggle", id: medio.id, active: 0 };
            }, true);
          } else if (kind === "rename") {
            openPanel("Renombrar «" + medio.nombre + "»", '<label class="block"><span class="block text-xs font-semibold text-on-surface mb-1">Nombre nuevo</span><input class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" type="text" maxlength="60" data-medios-rename value="' + esc(medio.nombre) + '"></label>' +
              preview + '<p class="text-sm text-secondary">Los registros con el nombre exacto «' + esc(medio.nombre) + "» pasan al nombre nuevo, y «" + esc(medio.nombre) + "» queda como alias (los enlaces UTM ya publicados siguen contando).</p>", "Renombrar", function (box) {
              var name = box.querySelector("[data-medios-rename]").value.trim();
              if (!name) throw new Error("Escribe el nombre nuevo.");
              return { op: "rename", id: medio.id, nombre: name };
            }, true);
          } else if (kind === "merge") {
            openPanel("Unir «" + medio.nombre + "» con otro medio", '<label class="block"><span class="block text-xs font-semibold text-on-surface mb-1">Medio que se conserva</span><select class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" data-medios-merge-target>' + medioOptions(state.settings.medios, medio.id) + "</select></label>" +
              preview + '<p class="text-sm text-secondary">«' + esc(medio.nombre) + "» sale de la lista: sus registros pasan al medio elegido y su nombre, valor UTM y alias quedan como alias de ese medio. Queda en el historial.</p>", "Unir", function (box) {
              var target = box.querySelector("[data-medios-merge-target]").value;
              if (!target) throw new Error("Elige el medio que se conserva.");
              return { op: "merge", id: medio.id, target: Number(target) };
            }, true);
          }
        }).catch(function (problem) { status("error", problem.message); });
        return;
      }
      var raw = event.target.closest("[data-medios-raw]");
      if (raw) {
        var row = raw.closest("[data-medios-raw-row]");
        var value = row.getAttribute("data-medios-raw-row");
        var targetId = row.querySelector("[data-medios-raw-target]").value;
        var target = find(targetId);
        if (!target) { status("error", "Elige el medio al que corresponde «" + value + "»."); return; }
        if (raw.getAttribute("data-medios-raw") === "alias") {
          op({ op: "alias_raw", value: value, target: target.id }).then(function (data) {
            render((data.settings || {}).medios);
            status("success", data.message);
          }).catch(function (problem) { status("error", problem.message); });
          return;
        }
        previewHtml(value, "Cambiarán").then(function (preview) {
          openPanel("Reescribir «" + value + "»", preview + '<p class="text-sm text-secondary">Los registros con el valor exacto «' + esc(value) + "» quedan con «" + esc(target.nombre) + "». El valor anterior de cada registro queda guardado en el historial.</p>", "Reescribir registros", function () {
            return { op: "rewrite_raw", value: value, target: target.id };
          }, true);
        }).catch(function (problem) { status("error", problem.message); });
      }
    });
    root.addEventListener("keydown", function (event) {
      if (event.key === "Enter" && event.target.matches("[data-medios-new]")) {
        event.preventDefault();
        root.querySelector("[data-medios-add]").click();
      }
    });
  }

  // Grupos del menú Configuración (los mismos del menú principal): cada uno abre un solo popup con una pestaña por
  // sección. Una entrada que no es grupo (Notificaciones internas) abre su sección sola, sin pestañas.
  var groups = {
    actividades: { title: "Actividades comerciales", tabs: [["calendario", "Calendario"], ["tiempos", "Tiempos de atención"], ["cotizaciones", "Cotizaciones"], ["estudios", "Estudios"], ["mandatos", "Contratos de mandato"], ["respuestas", "Respuestas guía"], ["club_pph", "Club PPH"]] },
    inmuebles: { title: "Inmuebles", tabs: [["avisos", "Avisos en fachada"], ["actualizaciones", "Actualizaciones"], ["destacados", "Cupos de destacados"]] },
    herramientas: { title: "Herramientas", tabs: [["aseo", "Calculadora de aseo"], ["utm", "Generador UTM"], ["plan", "Plan estratégico"]] },
    promocion: { title: "Promoción", tabs: [["medios", "Medios"], ["analitica", "Analítica web"], ["material_pop", "Material POP"], ["banner_revista", "Banner y revista"], ["video", "Videos de inmuebles"]] },
  };

  function loadSection(key) {
    var section = sections[key];
    return request("commercial_settings_load", { section: key }).then(function (data) {
      var settings = (data.settings || {})[key] || {};
      return Promise.resolve(section.prepare ? section.prepare(settings) : settings);
    });
  }

  function tabsHtml(group, active) {
    if (group.tabs.length < 2) return "";
    return '<div class="flex flex-wrap gap-1 p-1 mb-space-md bg-surface-container-low rounded-xl w-fit max-w-full text-left" role="tablist">' + group.tabs.map(function (tab) {
      return '<button type="button" role="tab" aria-selected="' + (tab[0] === active ? "true" : "false") + '" data-config-tab="' + esc(tab[0]) + '" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-secondary hover:text-on-surface aria-selected:bg-inverse-surface aria-selected:text-on-secondary aria-selected:shadow-sm transition-colors cursor-pointer">' + esc(tab[1]) + "</button>";
    }).join("") + "</div>";
  }

  // Encabezado como el de Permisos del panel: rótulo pequeño en mayúsculas y el título.
  function configTitle(group) {
    return '<span class="scm-config-eyebrow">' + esc(group.eyebrow || "Configuración comercial") + '</span><span class="scm-config-heading">' + esc(group.title) + "</span>";
  }

  function openConfig(action) {
    var group = groups[action] || (sections[action] ? { title: sections[action].title, eyebrow: sections[action].eyebrow, tabs: [[action, sections[action].title]] } : null);
    if (!group || !window.Swal) return;
    var first = group.tabs[0][0];
    var wide = group.tabs.some(function (tab) { return sections[tab[0]].manage || sections[tab[0]].wide; });
    var current = null;
    var loading = first;
    var dirty = false;

    // Pinta la sección en un contenedor nuevo: los eventos que le pone bind() se van con ella al cambiar de pestaña.
    function render(popup, key, prepared) {
      var section = sections[key];
      var body = popup.querySelector("[data-config-body]");
      var pane = document.createElement("div");
      pane.setAttribute("data-config-pane", key);
      pane.innerHTML = section.html(prepared);
      body.innerHTML = "";
      body.appendChild(pane);
      pane.querySelectorAll("[data-toggle-all]").forEach(function (button) {
        button.addEventListener("click", function () {
          var value = button.getAttribute("data-value") === "1";
          pane.querySelectorAll('[name="' + button.getAttribute("data-toggle-all") + '"]').forEach(function (input) { input.checked = value; });
        });
      });
      if (section.bind) section.bind(pane, prepared);
      // Las secciones que administran una lista guardan cada acción al confirmarla: no tienen botón Guardar.
      popup.classList.toggle("scm-config-manage", !!section.manage);
      var cancel = window.Swal.getCancelButton();
      if (cancel) cancel.textContent = section.manage ? "Cerrar" : "Cancelar";
      current = { key: key, section: section };
      dirty = false;
    }

    window.Swal.fire({ title: configTitle(group), text: "Cargando configuración...", allowOutsideClick: false, customClass: { popup: "scm-calendar-swal-popup scm-config-popup" }, didOpen: function () { window.Swal.showLoading(); } });
    loadSection(first).then(function (prepared) {
      return window.Swal.fire({
        title: configTitle(group),
        html: '<div data-config-tabs>' + tabsHtml(group, first) + '</div><div data-config-body class="text-left"></div>',
        showCloseButton: true,
        reverseButtons: true,
        closeButtonHtml: '<span class="material-symbols-outlined text-[20px]">close</span>',
        closeButtonAriaLabel: "Cerrar",
        width: wide ? 980 : 760,
        showCancelButton: true,
        confirmButtonText: "Guardar",
        cancelButtonText: "Cancelar",
        customClass: { popup: "scm-calendar-swal-popup scm-config-popup" },
        didOpen: function () {
          var popup = window.Swal.getPopup();
          render(popup, first, prepared);
          var body = popup.querySelector("[data-config-body]");
          var markDirty = function () { if (current && !current.section.manage) dirty = true; };
          body.addEventListener("input", markDirty);
          body.addEventListener("change", markDirty);
          popup.querySelector("[data-config-tabs]").addEventListener("click", function (event) {
            var tab = event.target.closest("[data-config-tab]");
            if (!tab) return;
            var key = tab.getAttribute("data-config-tab");
            if (key === loading) return;
            if (dirty && !window.confirm("Hay cambios sin guardar en esta pestaña. ¿Descartarlos?")) return;
            loading = key;
            current = null;
            window.Swal.resetValidationMessage();
            popup.querySelector("[data-config-tabs]").innerHTML = tabsHtml(group, key);
            body.innerHTML = '<p class="text-sm text-secondary py-8 text-center">Cargando configuración...</p>';
            loadSection(key).then(function (data) {
              if (loading === key) render(popup, key, data);
            }).catch(function (error) {
              if (loading === key) body.innerHTML = '<p class="text-sm text-rose-700 py-8 text-center">' + esc((error && error.message) || "No se pudo cargar la configuración.") + "</p>";
            });
          });
        },
        preConfirm: function () {
          if (!current || current.section.manage) return false;
          var saving = current;
          var form = window.Swal.getPopup().querySelector("[data-config-form]");
          if (!form || !form.reportValidity()) return false;
          var payload;
          try {
            payload = saving.section.collect(form);
          } catch (error) {
            window.Swal.showValidationMessage(error.message);
            return false;
          }
          return request("commercial_settings_save", { section: saving.key, payload: JSON.stringify(payload) }).then(function (data) {
            return { key: saving.key, data: data };
          }).catch(function (error) {
            window.Swal.showValidationMessage(error.message || "No se pudo guardar la configuración.");
            return false;
          });
        },
      });
    }).then(function (result) {
      if (!result || !result.isConfirmed || !result.value) return;
      var section = sections[result.value.key];
      var data = result.value.data || {};
      if (section.after) section.after((data.settings || {})[result.value.key] || {});
      notify("success", data.message || "Configuración guardada.");
    }).catch(function (error) {
      notify("error", (error && error.message) || "No se pudo cargar la configuración.");
    });
  }

  menu.addEventListener("click", function (event) {
    var item = event.target.closest("[data-commercial-config-action]");
    if (!item) return;
    var action = item.getAttribute("data-commercial-config-action");
    setMenu(false);
    // "permissions" abre su modal desde commercial-dashboard.js (id commercial-open-permissions).
    if (action !== "permissions") openConfig(action);
  });
})();
