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
    return '<tr data-category-notify-row hidden><td colspan="7" class="px-2 pb-2"><div class="bg-surface-container-low rounded-xl p-2 border border-surface-container">' +
      '<input type="search" data-category-notify-filter class="w-full sm:w-72 mb-2 px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" placeholder="Buscar funcionario" aria-label="Buscar funcionario">' +
      (checks ? '<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-0.5 max-h-48 overflow-y-auto">' + checks + "</div>" : '<p class="text-xs text-secondary">No hay funcionarios activos.</p>') +
      "</div></td></tr>";
  }

  function categoryNotifyLabel(count) {
    return count ? count + (count === 1 ? " funcionario" : " funcionarios") : "Nadie más";
  }

  // Panel de cada categoría (fila compartida calendario_categorias_panel): comercial y ambos salen en el calendario comercial;
  // inmobiliario y ambos, en el del panel inmobiliario.
  var CATEGORY_PANELS = [["ambos", "Ambos"], ["comercial", "Comercial"], ["inmobiliario", "Inmobiliario"]];
  // Cobra transporte (CalendarReportCategories): al finalizar, el evento pide reporte comercial y se puede cobrar transporte;
  // "con inmueble" exige el inmueble para cobrar. Solo del panel comercial.
  var CATEGORY_CHARGES = [["no", "No"], ["reporte", "Sí"], ["inmueble", "Sí, con inmueble"]];

  function categoryRowHtml(row) {
    var id = String(row.id || "");
    var events = Number(row.eventos || 0);
    var panel = String(row.panel || "ambos");
    var notifyCount = notifyIds(row).filter(function (employeeId) {
      return calendarEmployees.some(function (employee) { return String(employee.id) === employeeId; });
    }).length;
    return '<tr data-category-row data-id="' + esc(id) + '">' +
      '<td class="py-1.5 px-2"><select data-field="panel" class="px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" aria-label="Panel">' +
      CATEGORY_PANELS.map(function (option) { return '<option value="' + option[0] + '"' + (option[0] === panel ? " selected" : "") + ">" + option[1] + "</option>"; }).join("") + "</select></td>" +
      '<td class="py-1.5 px-2"><input type="color" data-field="color" value="' + esc(/^#[0-9a-fA-F]{6}$/.test(String(row.color || "")) ? row.color : "#1e3c76") + '" class="w-8 h-8 rounded border border-outline-variant/40 cursor-pointer" aria-label="Color"></td>' +
      '<td class="py-1.5 px-2"><input data-field="nombre" value="' + esc(row.nombre || "") + '" maxlength="100" required class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" aria-label="Nombre"></td>' +
      '<td class="py-1.5 px-2"><select data-field="cobro" class="px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" aria-label="Cobra transporte">' +
      CATEGORY_CHARGES.map(function (option) { return '<option value="' + option[0] + '"' + (option[0] === String(row.cobro || "no") ? " selected" : "") + ">" + option[1] + "</option>"; }).join("") + "</select></td>" +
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
        var categories = settings.categories || [];
        calendarEmployees = settings.employees || [];
        var citaCategory = String(settings.cita_category_id || "");
        var cargos = (data.settings.cargo_options || []).map(function (row) {
          return { id: String(row.id), label: row.name, hint: "(" + row.total + ")" };
        });
        var selectedCargos = (data.settings.cargo_ids || []).map(String);
        return '<form data-config-form class="text-left space-y-4">' +
          "<section>" + '<h4 class="text-sm font-bold text-on-surface mb-1">Categorías del calendario</h4>' +
          intro("<strong>Panel</strong> dice dónde se usa cada categoría: <strong>Comercial</strong> solo en este panel, <strong>Inmobiliario</strong> solo en el administrativo y <strong>Ambos</strong> en los dos (hay eventos que sirven a los dos). Cada panel ofrece al crear y agendar solo las suyas y las de ambos. Nombres, colores, panel y <strong>Notificar a</strong> son compartidos con el panel administrativo: al crear un evento se avisa por correo al responsable y a los funcionarios de Notificar a de su categoría. Una categoría con eventos no se puede eliminar. <strong>Cobra transporte</strong> (solo de este panel): <strong>Sí</strong> pide el reporte comercial al finalizar el evento y deja cobrar transporte; <strong>Sí, con inmueble</strong> además exige el inmueble para cobrar; <strong>No</strong> se finaliza sin reporte.") +
          (categories.length ? "" : '<p class="text-sm text-rose-700 mb-2">No se pudieron consultar las categorías del calendario.</p>') +
          '<div class="max-h-[34vh] overflow-y-auto border border-surface-container rounded-xl"><table class="w-full text-sm text-left"><thead><tr class="text-[11px] uppercase tracking-wider text-secondary border-b border-surface-container"><th class="py-2 px-2">Panel</th><th class="py-2 px-2">Color</th><th class="py-2 px-2">Nombre</th><th class="py-2 px-2">Cobra transporte</th><th class="py-2 px-2">Notificar a</th><th class="py-2 px-2 text-right">Eventos</th><th></th></tr></thead><tbody data-category-rows class="divide-y divide-surface-container">' +
          categories.map(function (row) { return categoryRowHtml(row); }).join("") +
          "</tbody></table></div>" +
          '<button type="button" data-category-add class="mt-2 px-3 py-1.5 rounded-lg bg-[#1E3C76] text-white text-xs font-semibold">Agregar categoría</button>' +
          "</section><section>" + '<h4 class="text-sm font-bold text-on-surface mb-1">Cita con cliente</h4>' +
          '<label class="block text-sm text-on-surface">Categoría que se elige sola al agendar una cita<select name="cita_category_id" class="mt-1 w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm"><option value="0">Buscar la llamada "Cita con cliente"</option>' +
          categories.map(function (row) { return '<option value="' + esc(row.id) + '"' + (String(row.id) === citaCategory ? " selected" : "") + ">" + esc(row.nombre) + "</option>"; }).join("") +
          "</select></label>" +
          "</section><section>" + '<h4 class="text-sm font-bold text-on-surface mb-1">Cargos de los funcionarios del calendario</h4>' +
          intro("Los funcionarios activos de estos cargos aparecen en Mi calendario, Calendario equipo y al agendar desde una tarea.") +
          checkboxGrid("cargo_ids", cargos, function (id) { return selectedCargos.indexOf(id) !== -1; }) +
          "</section></form>";
      },
      collect: function (form) {
        var values = function (name, onlyChecked) {
          return Array.prototype.slice.call(form.querySelectorAll('[name="' + name + '"]' + (onlyChecked ? ":checked" : ""))).map(function (input) { return input.value; });
        };
        var rows = Array.prototype.slice.call(form.querySelectorAll("[data-category-row]")).map(function (row) {
          var panel = row.querySelector('[data-field="panel"]').value;
          return {
            id: row.getAttribute("data-id") || "",
            nombre: row.querySelector('[data-field="nombre"]').value,
            color: row.querySelector('[data-field="color"]').value,
            panel: panel,
            cobro: row.querySelector('[data-field="cobro"]').value,
            comercial: panel !== "inmobiliario",
            notificar: Array.prototype.slice.call(row.nextElementSibling.querySelectorAll("[data-category-notify]:checked")).map(function (input) { return input.value; }),
          };
        });
        if (!rows.some(function (row) { return row.comercial; })) throw new Error("Deja al menos una categoría para el panel comercial (Comercial o Ambos).");
        if (!values("cargo_ids", true).length) throw new Error("Selecciona al menos un cargo.");
        var existing = function (list) { return list.filter(Boolean); };
        return {
          category_ids: existing(rows.filter(function (row) { return row.comercial; }).map(function (row) { return row.id; })),
          available_category_ids: existing(rows.map(function (row) { return row.id; })),
          cargo_ids: values("cargo_ids", true),
          categories: rows,
          deleted_category_ids: (form.getAttribute("data-deleted-categories") || "").split(",").filter(Boolean),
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
    // Zonas lejanas del reporte comercial (CalendarTransportZones): donde toca tomar moto, el valor por trayecto de la zona
    // reemplaza al transporte normal al cerrar la cita. El servidor pone el valor; el navegador solo elige la zona.
    transporte_zonas: {
      title: "Transporte por zona",
      html: function (settings) {
        var money = function (value) { return "$" + Number(value || 0).toLocaleString("es-CO"); };
        var barrios = settings.barrios || [];
        // Repetidos en varias ciudades llevan la ciudad para distinguirlos.
        var counts = {};
        barrios.forEach(function (row) { counts[row.nombre] = (counts[row.nombre] || 0) + 1; });
        function barrioCount(n) { return n === 1 ? "1 barrio" : n + " barrios"; }
        function card(zone) {
          var picked = (zone.barrios || []).map(String);
          return '<div data-zone-row data-id="' + esc(zone.id || "") + '" class="rounded-3xl border border-surface-container bg-surface-container-lowest p-4 space-y-4">' +
            '<div class="flex items-start gap-3">' +
            '<span class="shrink-0 w-10 h-10 rounded-2xl bg-primary/10 text-primary inline-flex items-center justify-center"><span class="material-symbols-outlined text-[22px]" aria-hidden="true">two_wheeler</span></span>' +
            '<div class="flex-1 min-w-0 grid grid-cols-1 sm:grid-cols-[minmax(0,1fr)_11rem] gap-3">' +
            '<label class="block text-xs font-semibold text-secondary">Nombre de la zona<input data-field="nombre" value="' + esc(zone.nombre || "") + '" maxlength="80" required placeholder="Ej.: Zona norte" class="mt-1 block w-full px-3 py-2.5 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm font-semibold text-on-surface"></label>' +
            '<label class="block text-xs font-semibold text-secondary">Valor por trayecto<span class="relative mt-1 block"><span class="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-secondary" aria-hidden="true">$</span><input data-field="valor" type="number" min="1" max="1000000" step="1" required placeholder="0" value="' + esc(zone.valor ? String(zone.valor) : "") + '" class="block w-full pl-7 pr-3 py-2.5 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-right font-semibold text-on-surface"></span></label>' +
            "</div>" +
            '<button type="button" data-zone-remove title="Quitar zona" aria-label="Quitar zona" data-scm-tip="Quitar zona" data-scm-tip-detail="Se borra al guardar; los reportes ya hechos no cambian." class="shrink-0 mt-5 w-9 h-9 inline-flex items-center justify-center rounded-xl text-secondary hover:bg-error/10 hover:text-error"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">delete</span></button>' +
            "</div>" +
            '<div class="flex flex-wrap gap-2 text-xs">' +
            '<span class="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-surface-container text-on-surface">Un trayecto <strong data-zone-one>' + (zone.valor ? money(zone.valor) : "—") + "</strong></span>" +
            '<span class="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-surface-container text-on-surface">Ida y vuelta <strong data-zone-round>' + (zone.valor ? money(zone.valor * 2) : "—") + "</strong></span>" +
            '<span class="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-inverse-surface text-on-secondary"><span data-zone-count>' + barrioCount(picked.length) + "</span></span>" +
            "</div>" +
            '<label class="block text-xs font-semibold text-secondary">Barrios de la zona<span class="block font-normal mt-0.5">Escribe para buscar en Ubicaciones; un barrio va en una sola zona.</span><select multiple data-field="barrios" class="mt-2 w-full">' +
            barrios.map(function (row) {
              return '<option value="' + esc(String(row.id)) + '"' + (picked.indexOf(String(row.id)) !== -1 ? " selected" : "") + ">" + esc(row.nombre + (counts[row.nombre] > 1 && row.ciudad ? " (" + row.ciudad + ")" : "")) + "</option>";
            }).join("") + "</select></label></div>";
        }
        var zones = settings.zones || [];
        return '<form data-config-form class="text-left space-y-3">' +
          intro("Zonas donde el transporte normal no alcanza (hay que tomar moto: zona norte, Mamonal, zonas industriales…). Cada zona agrupa <strong>barrios de Ubicaciones</strong> y tiene su valor por trayecto; un barrio va en una sola zona. " +
            "Al finalizar una cita con reporte comercial, si el inmueble es de uno de esos barrios la zona se elige sola; la persona dice si fue un trayecto o ida y vuelta, y la zona queda escrita en el reporte para quien paga. " +
            "El transporte normal es de <strong>" + money(settings.base) + "</strong> por trayecto (Inmuebles › Avisos en fachada).") +
          (barrios.length ? "" : '<p class="text-sm text-rose-700">No se pudieron consultar los barrios de Ubicaciones.</p>') +
          '<div data-zone-rows class="space-y-3">' + zones.map(card).join("") + "</div>" +
          '<div data-zone-empty class="' + (zones.length ? "hidden " : "flex ") + 'flex-col items-center gap-2 text-center text-sm text-secondary px-4 py-8 rounded-3xl border border-surface-container bg-surface-container-lowest"><span class="material-symbols-outlined text-[32px] text-primary" aria-hidden="true">two_wheeler</span>Sin zonas lejanas: al cerrar la cita solo se ofrece el transporte normal.</div>' +
          '<button type="button" data-zone-add class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-xl bg-primary text-white text-sm font-semibold"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">add</span>Agregar zona</button>' +
          "<template data-zone-template>" + card({}) + "</template></form>";
      },
      bind: function (pane) {
        var body = pane.querySelector("[data-zone-rows]");
        var empty = pane.querySelector("[data-zone-empty]");
        var sync = function () { var has = body.querySelectorAll("[data-zone-row]").length > 0; empty.classList.toggle("hidden", has); empty.classList.toggle("flex", !has); };
        pane.querySelector("[data-zone-add]").addEventListener("click", function () {
          body.insertAdjacentHTML("beforeend", pane.querySelector("[data-zone-template]").innerHTML);
          sync();
          var rows = body.querySelectorAll("[data-zone-row]");
          rows[rows.length - 1].querySelector('[data-field="nombre"]').focus();
        });
        body.addEventListener("click", function (event) {
          var remove = event.target.closest("[data-zone-remove]");
          if (!remove) return;
          var row = remove.closest("[data-zone-row]");
          var name = row.querySelector('[data-field="nombre"]').value || "esta zona";
          if (row.getAttribute("data-id") && !window.confirm("¿Quitar " + name + "? Los reportes ya guardados no cambian. Se aplica al guardar.")) return;
          row.remove();
          sync();
        });
        body.addEventListener("input", function (event) {
          if (!event.target.matches('[data-field="valor"]')) return;
          var value = Number(event.target.value || 0);
          var row = event.target.closest("[data-zone-row]");
          row.querySelector("[data-zone-one]").textContent = value > 0 ? "$" + value.toLocaleString("es-CO") : "—";
          row.querySelector("[data-zone-round]").textContent = value > 0 ? "$" + (value * 2).toLocaleString("es-CO") : "—";
        });
        body.addEventListener("change", function (event) {
          if (!event.target.matches('[data-field="barrios"]')) return;
          event.target.closest("[data-zone-row]").querySelector("[data-zone-count]").textContent = event.target.selectedOptions.length === 1 ? "1 barrio" : event.target.selectedOptions.length + " barrios";
        });
      },
      collect: function (form) {
        var owner = {};
        var zones = Array.prototype.map.call(form.querySelectorAll("[data-zone-rows] [data-zone-row]"), function (row) {
          var name = row.querySelector('[data-field="nombre"]').value.trim();
          var select = row.querySelector('[data-field="barrios"]');
          var barrios = Array.prototype.filter.call(select.options, function (option) { return option.selected; }).map(function (option) {
            if (owner[option.value] && owner[option.value] !== name) throw new Error("El barrio " + option.textContent + " está en " + owner[option.value] + " y en " + name + ": déjalo en una sola zona.");
            owner[option.value] = name;
            return option.value;
          });
          return { id: row.getAttribute("data-id") || "", nombre: name, valor: row.querySelector('[data-field="valor"]').value, barrios: barrios };
        });
        return { zones: zones };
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
    // Alertas de seguimiento (FollowUpPolicy): plazos de arriendo y de venta en minutos de horario laboral y las franjas del horario.
    seguimiento: {
      title: "Alertas de seguimiento",
      html: function (settings) {
        var hours = settings.horario || {};
        function windowRow(day, index, label) {
          var pair = (hours[day] || [])[index] || ["", ""];
          function time(part, value) { return '<input type="time" class="px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" name="horario:' + day + ":" + index + ":" + part + '" value="' + esc(value) + '" aria-label="' + esc(label) + (part ? " hasta" : " desde") + '">'; }
          return '<tr><td class="py-2 px-2 font-medium text-on-surface">' + esc(label) + '</td><td class="py-2 px-2 text-right">' + time(0, pair[0]) + '</td><td class="py-2 px-2 text-right">' + time(1, pair[1]) + "</td></tr>";
        }
        return '<form data-config-form class="text-left space-y-4">' +
          intro("Cuánto puede tardar la atención de una tarea de <strong>arriendo</strong> o de <strong>venta</strong>, en <strong>minutos de horario laboral</strong>. Cada negocio tiene sus tiempos. Primero avisa al consultor/a, después marca la tarea como vencida y por último avisa a los marcados en Notificaciones internas › Tarea de arriendo o venta sin atender a tiempo. Captación y recaptación tienen las suyas, más abajo. Avalúo no tiene.") +
          (settings.lineas || [{ key: "arriendo", title: "Arriendo", rules: settings.rules || [] }]).map(function (line) {
            return '<h4 class="text-sm font-bold text-on-surface">' + esc(line.title) + "</h4>" + tableHtml(["Control", "Aviso previo", "Límite", "Avisa a supervisión"], line.rules.map(function (rule) {
              return '<tr><td class="py-2 px-2"><span class="block font-medium text-on-surface">' + esc(rule.title) + '</span><span class="block text-[11px] text-secondary">' + esc(rule.help) + "</span></td>" +
                rule.limits.map(function (value, index) { return '<td class="py-2 px-2 text-right">' + numberField("plazo:" + rule.key + ":" + index + ":" + line.key, value, index ? 1 : 0, 60000) + "</td>"; }).join("") + "</tr>";
            }));
          }).join("") +
          '<p class="text-[11px] text-secondary">60 = 1 hora · 480 = un día de trabajo · 0 en Aviso previo = sin aviso previo.</p>' +
          '<h4 class="text-sm font-bold text-on-surface">Captación y recaptación</h4>' +
          intro("Cuando algo queda en <strong>Captaciones por revisar</strong> se avisa al consultor/a. Si pasa este tiempo sin resolverse, se avisa a los marcados en Notificaciones internas › Captación por revisar sin resolver. Una cita sin cumplir les llega de una vez.") +
          tableHtml(["Plazo", "Horas laborales"], ['<tr><td class="py-2 px-2 font-medium text-on-surface">Para resolverla</td><td class="py-2 px-2 text-right">' + numberField("captacion_horas", settings.captacion_horas || 16, 1, 240) + "</td></tr>"]) +
          '<h4 class="text-sm font-bold text-on-surface">Horario laboral</h4>' +
          intro("Domingos y festivos no cuentan. Deja una franja vacía si no se trabaja.") +
          tableHtml(["Días", "Desde", "Hasta"], [windowRow("semana", 0, "Lunes a viernes, mañana"), windowRow("semana", 1, "Lunes a viernes, tarde"), windowRow("sabado", 0, "Sábado")]) + "</form>";
      },
      collect: function (form) {
        var limits = { arriendo: {}, venta: {} }, hours = { semana: [], sabado: [] }, windows = {}, captation = 0;
        form.querySelectorAll("input[name]").forEach(function (input) {
          var parts = input.name.split(":");
          if (parts[0] === "plazo") {
            var line = limits[parts[3] || "arriendo"] = limits[parts[3] || "arriendo"] || {};
            (line[parts[1]] = line[parts[1]] || [])[Number(parts[2])] = Number(input.value);
          }
          else if (parts[0] === "captacion_horas") captation = Number(input.value);
          else (windows[parts[1] + ":" + parts[2]] = windows[parts[1] + ":" + parts[2]] || [])[Number(parts[3])] = input.value;
        });
        Object.keys(windows).forEach(function (key) {
          var pair = windows[key];
          if (!pair[0] && !pair[1]) return;
          if (!pair[0] || !pair[1]) throw new Error("Completa las dos horas de cada franja o déjala vacía.");
          hours[key.split(":")[0]].push(pair);
        });
        return { plazos: limits.arriendo, plazos_venta: limits.venta, horario: hours, captacion_horas: captation };
      },
    },
    // Encuestas de atención (SCM\Surveys\SurveySettings, igual en el panel inmobiliario): cuándo se activa, con quién se prueba,
    // en qué momentos pregunta y las preguntas propias.
    encuestas: {
      title: "Encuestas de atención",
      html: function (settings) {
        var field = "px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface";
        var help = { apagada: "No se le envía a nadie.", prueba: "Para ensayar: solo reciben la encuesta los clientes del funcionario que elijas abajo. A los demás no les llega nada.", activa: "La reciben los clientes de todo el equipo, desde que guardes." };
        return '<form data-config-form class="text-left space-y-4">' +
          intro("El cliente cuenta cómo fue su atención, por correo y WhatsApp. Las respuestas se ven en <strong>Encuestas de calidad</strong>; quien atendió no las ve. El panel inmobiliario tiene su propia activación.") +
          '<div class="grid grid-cols-1 sm:grid-cols-3 gap-2" role="radiogroup" aria-label="Estado de la encuesta">' + Object.keys(settings.modos || {}).map(function (mode) {
            return '<label class="flex items-start gap-2 p-3 rounded-2xl border border-surface-container bg-surface-container-lowest cursor-pointer"><input type="radio" name="modo" value="' + esc(mode) + '"' + (settings.modo === mode ? " checked" : "") + ' class="mt-1"><span><strong class="block text-sm text-on-surface">' + esc(settings.modos[mode]) + '</strong><span class="text-[11px] text-secondary">' + esc(help[mode] || "") + "</span></span></label>";
          }).join("") + "</div>" +
          '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3"><label class="block text-xs font-semibold text-secondary" data-survey-trial>¿Con qué funcionario se ensaya?<select name="prueba" class="mt-1 w-full font-normal ' + field + '"><option value="">Selecciona</option>' + (settings.funcionarios || []).map(function (person) {
            return '<option value="' + esc(person.id) + '"' + (person.id === settings.prueba ? " selected" : "") + ">" + esc(person.nombre || "Funcionario " + person.id) + "</option>";
          }).join("") + '</select></label><label class="block text-xs font-semibold text-secondary">Respuestas para mostrar la nota de una persona<input type="number" name="minimo" min="1" max="200" required value="' + esc(settings.minimo) + '" class="mt-1 w-full font-normal ' + field + '"></label></div>' +
          '<h4 class="text-sm font-bold text-on-surface">Cuándo se pregunta</h4>' + (settings.momentos || []).map(function (moment) {
            var inputs = "";
            for (var i = 0; i < settings.max_preguntas; i++) inputs += '<input type="text" maxlength="140" data-survey-question value="' + esc((moment.preguntas || [])[i] || "") + '" aria-label="Pregunta propia ' + (i + 1) + '" placeholder="Pregunta propia de Sí o No (opcional)" class="w-full ' + field + '">';
            return '<section class="p-4 rounded-2xl border border-surface-container bg-surface-container-lowest space-y-3" data-survey-moment="' + esc(moment.clave) + '"><label class="flex items-start gap-2 cursor-pointer"><input type="checkbox" data-survey-active' + (moment.activo ? " checked" : "") + ' class="mt-1"><span><strong class="block text-sm text-on-surface">' + esc(moment.nombre) + '</strong><span class="text-[11px] text-secondary">' + esc(moment.ayuda) + "</span></span></label>" + inputs + "</section>";
          }).join("") + "</form>";
      },
      bind: function (pane) {
        function sync() {
          var mode = pane.querySelector('[name="modo"]:checked');
          var trial = pane.querySelector("[data-survey-trial]");
          if (trial) trial.style.display = mode && mode.value === "prueba" ? "" : "none";
        }
        pane.addEventListener("change", sync);
        sync();
      },
      collect: function (form) {
        var mode = form.querySelector('[name="modo"]:checked');
        if (!mode) throw new Error("Elige si la encuesta está apagada, en prueba o activa.");
        var moments = {};
        form.querySelectorAll("[data-survey-moment]").forEach(function (section) {
          moments[section.getAttribute("data-survey-moment")] = {
            activo: section.querySelector("[data-survey-active]").checked,
            preguntas: Array.prototype.map.call(section.querySelectorAll("[data-survey-question]"), function (input) { return input.value.trim(); }).filter(Boolean),
          };
        });
        return { modo: mode.value, prueba: form.querySelector('[name="prueba"]').value, minimo: Number(form.querySelector('[name="minimo"]').value), momentos: moments };
      },
    },
    // Qué vale como autorización para recibir publicidad, los límites y el responsable de datos (ContactPolicy).
    permisos_publicidad: {
      title: "Permisos de publicidad",
      html: function (settings) {
        var field = "px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface";
        var numbers = { campanas_mes: ["Campañas al mes por persona", "Máximo que recibe en 30 días."], dias_entre: ["Días entre una campaña y otra", "Antes de eso no recibe otra."], dias_pausa: ["Días de pausa si no responde", "Lo que se propone al anotar «No responde», y cuando dos mensajes no le llegan."], dias_rne: ["Días que dura una consulta del RNE", "Después hay que volver a consultar el Registro de Números Excluidos."] };
        return '<form data-config-form class="text-left space-y-4">' +
          intro("Decide gerencia. Se usa en los <strong>Envíos masivos</strong> con la revisión antes de enviar (Seguimiento y calidad › Activación).") +
          '<section class="p-4 rounded-2xl border border-surface-container bg-surface-container-lowest space-y-2"><h4 class="text-sm font-bold text-on-surface">Qué vale como prueba de que la persona aceptó</h4>' + Object.keys(settings.catalogo || {}).map(function (key) {
            var none = key === "verbal";
            return '<label class="flex items-start gap-2 text-sm text-on-surface"><input type="checkbox" name="pruebas" value="' + esc(key) + '" class="mt-1"' + ((settings.pruebas || []).indexOf(key) >= 0 ? " checked" : "") + (none ? " disabled" : "") + "><span>" + esc(settings.catalogo[key]) + (none ? '<span class="block text-[11px] text-secondary">Se puede anotar, pero nunca vale: no se podría demostrar.</span>' : "") + "</span></label>";
          }).join("") + "</section>" +
          '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">' + Object.keys(numbers).map(function (key) {
            var limit = (settings.limites || {})[key] || [1, 999];
            return '<label class="block text-xs font-semibold text-secondary">' + numbers[key][0] + '<input type="number" name="' + key + '" required min="' + limit[0] + '" max="' + limit[1] + '" value="' + esc(settings[key]) + '" class="mt-1 w-full font-normal ' + field + '"><span class="block mt-1 font-normal text-[11px]">' + numbers[key][1] + "</span></label>";
          }).join("") + "</div>" +
          '<label class="block text-xs font-semibold text-secondary">Responsable de protección de datos<select name="responsable" class="mt-1 w-full font-normal ' + field + '"><option value="">Sin definir</option>' + (settings.funcionarios || []).map(function (person) {
            var id = String(person.id_empleado || person.id || "");
            return '<option value="' + esc(id) + '"' + (id === settings.responsable ? " selected" : "") + ">" + esc(person.nombre || person.name || "Funcionario " + id) + "</option>";
          }).join("") + '</select><span class="block mt-1 font-normal text-[11px]">Recibe cada solicitud de datos personales y sus recordatorios.</span></label></form>';
      },
      collect: function (form) {
        var out = { pruebas: Array.prototype.map.call(form.querySelectorAll('[name="pruebas"]:checked'), function (box) { return box.value; }), responsable: form.querySelector('[name="responsable"]').value };
        ["campanas_mes", "dias_entre", "dias_pausa", "dias_rne"].forEach(function (name) { out[name] = form.querySelector('[name="' + name + '"]').value; });
        return out;
      },
    },
    // Alertas de seguimiento, avisos a propietarios y controles de captación (ModuleActivation): apagada, en prueba con una
    // persona o activa para todos, como las encuestas.
    activacion: {
      title: "Activación",
      html: function (settings) {
        var field = "px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface";
        var first = settings.primer_envio;
        return '<form data-config-form class="text-left space-y-4">' +
          intro("Cada función se prueba primero con una persona y después se activa para todo el equipo. Se cambian por separado. Al activar las alertas o la captación, solo avisan de lo que pase desde ese momento. Las encuestas tienen su propia pestaña.") +
          (settings.modulos || []).map(function (module) {
            var name = "modo:" + module.clave;
            return '<section class="p-4 rounded-2xl border border-surface-container bg-surface-container-lowest space-y-3" data-activation="' + esc(module.clave) + '" data-activation-mode="' + esc(module.modo) + '">' +
              '<div><h4 class="text-sm font-bold text-on-surface">' + esc(module.nombre) + '</h4><p class="text-[11px] text-secondary">' + esc(module.ayuda) + (module.cambio ? " Último cambio: " + esc(module.cambio) + "." : "") + "</p></div>" +
              '<div class="grid grid-cols-1 sm:grid-cols-3 gap-2" role="radiogroup" aria-label="' + esc(module.nombre) + '">' + Object.keys(settings.modos || {}).map(function (mode) {
                return '<label class="flex items-start gap-2 p-3 rounded-2xl border border-surface-container bg-surface-container-low cursor-pointer"><input type="radio" name="' + esc(name) + '" value="' + esc(mode) + '"' + (module.modo === mode ? " checked" : "") + ' class="mt-1"><span><strong class="block text-sm text-on-surface">' + esc(settings.modos[mode]) + '</strong><span class="block text-[11px] leading-snug text-secondary">' + esc(module.textos[mode] || "") + "</span></span></label>";
              }).join("") + "</div>" +
              '<div data-activation-trial><label class="block text-xs font-semibold text-secondary">¿Con quién se prueba?<select name="prueba:' + esc(module.clave) + '" class="mt-1 w-full sm:w-1/2 font-normal ' + field + '"><option value="">Selecciona</option>' + (settings.funcionarios || []).map(function (person) {
                return '<option value="' + esc(person.id) + '"' + (person.id === module.prueba ? " selected" : "") + ">" + esc(person.nombre || "Funcionario " + person.id) + "</option>";
              }).join("") + "</select></label></div>" +
              (module.clave === "propietarios" && settings.informes === false ? '<p class="p-3 rounded-xl bg-error-container text-sm text-on-error-container" role="alert" data-activation-missing>Falta la clave REPORTES_API_TOKEN en el .env del panel. Sin ella no llegan las cifras de Reportes y no sale ningún mensaje.</p>' : "") +
              (module.clave === "propietarios" && !settings.aprueban ? '<p class="p-3 rounded-xl bg-primary/10 text-sm text-on-surface" role="note" data-activation-approvers>Falta elegir a quién se le avisa que hay informes por aprobar: Notificaciones internas › Informes a propietarios por aprobar o por revisar.</p>' : "") +
              (module.clave === "propietarios" ? '<div data-activation-confirm><label class="flex items-start gap-2 p-3 rounded-xl bg-error-container text-sm text-on-error-container cursor-pointer"><input type="checkbox" name="confirma_propietarios" value="1" class="mt-1"><span>Confirmo que desde ahora lo que se apruebe les llega a los propietarios.' +
                (first ? " Mensajes que quedarían por aprobar en la primera revisión: " + esc(first.mensajes) + " (inmuebles: " + esc(first.inmuebles) + ")." : "") + " Un mensaje enviado no se puede retirar.</span></label></div>" : "") + "</section>";
          }).join("") + "</form>";
      },
      bind: function (pane) {
        function sync() {
          pane.querySelectorAll("[data-activation]").forEach(function (section) {
            var chosen = section.querySelector('input[type="radio"]:checked');
            var mode = chosen ? chosen.value : "";
            section.querySelector("[data-activation-trial]").style.display = mode === "prueba" ? "" : "none";
            var confirm = section.querySelector("[data-activation-confirm]");
            if (!confirm) return;
            var ask = mode === "activa" && section.getAttribute("data-activation-mode") !== "activa";
            confirm.style.display = ask ? "" : "none";
            if (!ask) confirm.querySelector("input").checked = false;
          });
        }
        pane.addEventListener("change", sync);
        sync();
      },
      collect: function (form) {
        var modules = {};
        var confirmed = form.querySelector('[name="confirma_propietarios"]').checked;
        form.querySelectorAll("[data-activation]").forEach(function (section) {
          var key = section.getAttribute("data-activation");
          var name = section.querySelector("h4").textContent;
          var chosen = section.querySelector('input[type="radio"]:checked');
          if (!chosen) throw new Error("Elige si «" + name + "» está apagada, en prueba o activa.");
          var person = section.querySelector("select").value;
          if (chosen.value === "prueba" && !person) throw new Error("Elige con quién se prueba «" + name + "».");
          if (key === "propietarios" && chosen.value === "activa" && section.getAttribute("data-activation-mode") !== "activa" && !confirmed) throw new Error("Marca la confirmación para escribirles a los propietarios.");
          modules[key] = { modo: chosen.value, prueba: person };
        });
        return { modulos: modules, confirma_propietarios: confirmed };
      },
      // Lo guardado pasa a ser el punto de partida: si se sigue cambiando sin cerrar, la confirmación se vuelve a pedir bien.
      after: function (settings) {
        (settings.modulos || []).forEach(function (module) {
          var section = document.querySelector('[data-activation="' + module.clave + '"]');
          if (!section) return;
          section.setAttribute("data-activation-mode", module.modo);
          section.dispatchEvent(new Event("change", { bubbles: true }));
        });
      },
    },
    // Motivos de cierre, de desistimiento, de postergación y de rechazo de estudio (CommercialTaskReasons): se eligen de la lista y cada uno
    // queda en su columna para las estadísticas.
    motivos: {
      title: "Motivos y listas",
      html: function (settings) {
        var lists = settings.lists || {};
        var titles = settings.titles || {};
        var categories = settings.categorias || { opciones: {}, elegidas: {} };
        // Cerrar, desistir y postergar: cada motivo lleva su categoría. «Otro» no: es para escribir uno nuevo.
        function categoryField(list, value) {
          var options = categories.opciones[list];
          if (!options || String(value || "").trim().toLowerCase() === "otro") return "";
          var current = (categories.elegidas[list] || {})[value] || "otros";
          return '<select data-reason-category aria-label="Categoría del motivo" class="w-36 sm:w-52 shrink-0 px-2 py-1.5 rounded-xl bg-surface-container-low border border-outline-variant/40 text-xs text-on-surface">' + Object.keys(options).map(function (key) {
            return '<option value="' + esc(key) + '"' + (key === current ? " selected" : "") + ">" + esc(options[key]) + "</option>";
          }).join("") + "</select>";
        }
        function line(list, value) {
          return '<li class="flex items-center gap-2" data-reason-row><input class="flex-1 min-w-0 px-3 py-1.5 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface" type="text" maxlength="80" value="' + esc(value || "") + '" placeholder="Nombre del motivo" aria-label="Motivo">' + categoryField(list, value) +
            '<button type="button" class="w-8 h-8 shrink-0 rounded-lg text-secondary hover:text-rose-700 hover:bg-rose-50 flex items-center justify-center" data-reason-remove title="Quitar motivo" data-scm-tip="Quitar motivo" data-scm-tip-detail="Lo quita de la lista. Las tareas que ya lo tienen lo conservan."><span class="material-symbols-outlined text-[18px]" aria-hidden="true">delete</span></button></li>';
        }
        return '<form data-config-form class="text-left space-y-4">' +
          intro("Lo que se elige al <strong>cerrar</strong>, <strong>desistir</strong> o <strong>postergar</strong> una tarea, al registrar un <strong>estudio rechazado</strong>, al cerrar una <strong>precaptación</strong> y, al registrar una llamada de arriendo o venta, el <strong>propósito del cliente</strong> (para qué quiere el inmueble), el <strong>uso</strong> y los <strong>factores importantes</strong>. Con <strong>Otro</strong> se escribe el motivo (máximo 5 palabras) y, si es nuevo, se agrega aquí. Desistir un negocio de arriendo o de venta (cerrar como Desistido, estudio desistido o Desistir negocio) usa siempre los <strong>Motivos de desistimiento</strong>, junto con los de la lista «Razón de desistir» de WordPress. Queda en su propia columna para las estadísticas (Reportes › Motivos de cierre) y el cliente no lo ve: él recibe solo lo que se escribe. Cambiar el nombre de un motivo no cambia las tareas que ya lo tienen. En cerrar, desistir y postergar cada motivo lleva su <strong>categoría</strong>: así salen agrupados y se suman en el reporte, también los anteriores.") +
          Object.keys(titles).map(function (key) {
            var title = titles[key] || [key, ""];
            return '<section class="bg-surface-container-lowest p-4 rounded-2xl border border-surface-container" data-reason-list="' + esc(key) + '">' +
              '<div class="flex flex-wrap items-start justify-between gap-2 mb-3"><div><h4 class="text-sm font-bold text-on-surface">' + esc(title[0]) + '</h4><p class="text-[11px] text-secondary">' + esc(title[1]) + "</p></div>" +
              '<button type="button" class="inline-flex items-center gap-1 px-3 py-1.5 rounded-xl bg-surface-container hover:bg-surface-container-high text-xs font-semibold text-on-surface" data-reason-add><span class="material-symbols-outlined text-[16px]" aria-hidden="true">add</span>Agregar motivo</button></div>' +
              '<ul class="space-y-2 max-h-[30vh] overflow-y-auto pr-1">' + (lists[key] || []).map(function (value) { return line(key, value); }).join("") + "</ul>" +
              "<template data-reason-template>" + line(key, "") + "</template></section>";
          }).join("") + "</form>";
      },
      bind: function (pane) {
        pane.addEventListener("click", function (event) {
          var add = event.target.closest("[data-reason-add]");
          if (add) {
            var box = add.closest("[data-reason-list]");
            var list = box.querySelector("ul");
            list.insertAdjacentHTML("beforeend", box.querySelector("[data-reason-template]").innerHTML);
            list.lastElementChild.querySelector("input").focus();
            return;
          }
          var remove = event.target.closest("[data-reason-remove]");
          if (remove) {
            var form = remove.closest("form");
            remove.closest("[data-reason-row]").remove();
            if (form) form.dispatchEvent(new Event("input", { bubbles: true }));
          }
        });
      },
      collect: function (form) {
        var lists = {}, categories = {};
        form.querySelectorAll("[data-reason-list]").forEach(function (box) {
          var values = Array.prototype.map.call(box.querySelectorAll("[data-reason-row] input"), function (input) { return input.value.trim(); }).filter(Boolean);
          if (!values.length) throw new Error("Agrega al menos un motivo en " + box.querySelector("h4").textContent + ".");
          lists[box.getAttribute("data-reason-list")] = values;
          box.querySelectorAll("[data-reason-row]").forEach(function (row) {
            var select = row.querySelector("[data-reason-category]"), name = row.querySelector("input").value.trim(), list = box.getAttribute("data-reason-list");
            if (select && name) (categories[list] = categories[list] || {})[name] = select.value;
          });
        });
        return { lists: lists, categorias: categories };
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
          })) +
          '<section class="mt-4"><h4 class="text-sm font-bold text-on-surface mb-1">Cobran por aviso</h4>' +
          intro("Solo los marcados generan reporte de pago: cada retoque con aviso pegado se les paga a <strong>Valor pagado por aviso</strong> y lo cobran con una cuenta de cobro desde <strong>Mis reportes de avisos</strong>. A los demás el retoque no les genera reporte.") +
          '<input type="search" class="w-full px-3 py-2 mb-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-sm" placeholder="Buscar funcionario" data-per-sign-filter>' +
          checkboxGrid("per_sign", (settings.employees || []).map(function (row) { return { id: row.id, label: row.nombre || row.id, hint: row.correo || "" }; }), function (id) { return (settings.per_sign || []).indexOf(String(id)) !== -1; }) +
          "</section></form>";
      },
      bind: function (pane) {
        var filter = pane.querySelector("[data-per-sign-filter]");
        if (!filter) return;
        filter.addEventListener("input", function () {
          var term = filter.value.trim().toLowerCase();
          pane.querySelectorAll('input[name="per_sign"]').forEach(function (box) { box.closest("label").hidden = term !== "" && box.closest("label").textContent.toLowerCase().indexOf(term) < 0; });
        });
      },
      collect: function (form) {
        var values = {};
        form.querySelectorAll("input[name]:not([type=checkbox]):not([type=search])").forEach(function (input) { values[input.name] = input.value; });
        return { values: values, per_sign: Array.from(form.querySelectorAll('input[name="per_sign"]:checked')).map(function (box) { return box.value; }) };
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
          '<p class="text-sm text-secondary mb-3 text-left">Aparecen al final de cada cotización que reciben los clientes, bajo <strong>Notas a la presente cotización</strong>. Déjalos vacíos para no mostrarlos. Lo que escribas entre dos asteriscos sale en negrita: <code>**20 % más IVA**</code>.</p>' +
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
          })) +
          '<label class="mt-4 flex items-center justify-between gap-4 p-4 rounded-2xl border border-surface-container bg-surface-container-lowest"><span class="text-sm font-medium text-on-surface">Días para volver a revisar el inmueble<span class="block text-[11px] text-secondary font-normal">Desde que el propietario recibe su informe. Es también lo que se le promete en el informe.</span></span>' + numberField("revision", settings.revision, 1, 90) + "</label></form>";
      },
      collect: function (form) {
        var limits = {};
        form.querySelectorAll('input[name*=":"]').forEach(function (input) {
          var parts = input.name.split(":");
          limits[parts[1]] = limits[parts[1]] || {};
          limits[parts[1]][parts[0]] = Number(input.value);
        });
        return { limits: limits, revision: form.querySelector('[name="revision"]').value };
      },
    },
    precio_m2: {
      title: "Revisión del valor por m²",
      html: function (settings) {
        return '<form data-config-form class="text-left">' +
          intro("Antes de publicar un inmueble se compara su valor por m² con el promedio de la Calculadora de mercado (mismo tipo en su barrio o, con pocas muestras, en su ruta). En propiedad horizontal se usa el área privada. Si la diferencia pasa la <strong>variación máxima</strong>, por encima o por debajo, no se publica y queda en <strong>Inmuebles › Precios atípicos</strong> para que gerencia lo revise. Quién recibe el aviso se elige en Notificaciones internas.") +
          tableHtml(["Valor", ""], [
            '<tr><td class="py-2 px-2 font-medium text-on-surface">Variación máxima (%)</td><td class="py-2 px-2 text-right">' + numberField("variacion", settings.variacion, 1, 100) + "</td></tr>",
            '<tr><td class="py-2 px-2 font-medium text-on-surface">Muestras mínimas para comparar<span class="block text-[11px] text-secondary font-normal">Con menos inmuebles parecidos no se revisa y se publica normal.</span></td><td class="py-2 px-2 text-right">' + numberField("muestras", settings.muestras, 1, 50) + "</td></tr>",
          ]) + "</form>";
      },
      collect: function (form) {
        return { variacion: form.querySelector('[name="variacion"]').value, muestras: form.querySelector('[name="muestras"]').value };
      },
    },
    destacados: {
      title: "Cupos de destacados",
      html: function (settings) {
        return '<form data-config-form class="text-left">' +
          intro("Cupos contratados en cada portal (usados más solicitudes pendientes de todo el equipo). En Finca Raíz y Ciencuadras son los del mes del plan; en Proppit, los que pueden estar destacados a la vez. Al llegar al límite nadie puede pedir otro en ese portal. 0 = sin límite general; cada persona sigue limitada por sus propios cupos.") +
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
    // Inteligencia inmobiliaria (Herramientas): fórmulas del libro Presupuesto promoción 2027.
    rentabilidad: {
      title: "Inteligencia inmobiliaria",
      html: function (settings) {
        return '<form data-config-form class="text-left">' +
          intro("En arriendo, el valor comercial del inmueble se infiere del avalúo catastral (avalúo ÷ porcentaje) y la <strong>renta ajustada</strong> descuenta el factor de ajuste del canon. En arriendo o venta no se infiere: se usa el precio de venta ofertado.") +
          tableHtml(["Valor", ""], [
            '<tr><td class="py-2 px-2 font-medium text-on-surface">Avalúo catastral frente al valor comercial (%)<span class="block text-[11px] text-secondary font-normal">80 = el avalúo es el 80 % del valor comercial.</span></td><td class="py-2 px-2 text-right">' + numberField("inferencia", settings.inferencia, 1, 100, 0.01) + "</td></tr>",
            '<tr><td class="py-2 px-2 font-medium text-on-surface">Factor de ajuste del canon (%)<span class="block text-[11px] text-secondary font-normal">Descuento sobre el canon para la renta ajustada.</span></td><td class="py-2 px-2 text-right">' + numberField("descuento", settings.descuento, 0, 99, 0.01) + "</td></tr>",
          ]) +
          '<h4 class="text-sm font-bold text-on-surface mt-5">Mapa de cobertura</h4>' +
          intro("Muestra mínima de cada barrio para que su dato sea representativo: n = N·Z²·p·q ÷ (e²·(N − 1) + Z²·p·q), con N las viviendas del barrio (DANE 2018, como MIDAS). Los barrios que no la alcanzan quedan fuera de las marcas de clase. La parte de lo nuestro en arriendo que está arrendada define la estrategia de cada barrio.") +
          tableHtml(["Valor", ""], [
            '<tr><td class="py-2 px-2 font-medium text-on-surface">Nivel de confianza<span class="block text-[11px] text-secondary font-normal">Qué tan seguro quieres estar del dato del barrio.</span></td><td class="py-2 px-2 text-right"><select name="confianza" class="px-2 py-1 rounded-lg border border-outline-variant/40 text-sm">' + [80, 85, 90, 95, 99].map(function (value) { return '<option value="' + value + '"' + (Number(settings.confianza) === value ? " selected" : "") + ">" + value + " %</option>"; }).join("") + "</select></td></tr>",
            '<tr><td class="py-2 px-2 font-medium text-on-surface">Margen de error (%)<span class="block text-[11px] text-secondary font-normal">Con 20 %, Pie de la Popa (2.085 viviendas) pide 17 inmuebles al 90 %.</span></td><td class="py-2 px-2 text-right">' + numberField("error", settings.error, 1, 50, 0.5) + "</td></tr>",
            '<tr><td class="py-2 px-2 font-medium text-on-surface">Muchos arrendados, desde (%)<span class="block text-[11px] text-secondary font-normal">Desde aquí el barrio es «Captar más»: se arrienda mucho.</span></td><td class="py-2 px-2 text-right">' + numberField("ocupacion_alta", settings.ocupacion_alta, 1, 100, 1) + "</td></tr>",
            '<tr><td class="py-2 px-2 font-medium text-on-surface">Pocos arrendados, menos de (%)<span class="block text-[11px] text-secondary font-normal">Por debajo, con oferta publicada, es «Impulsar promoción».</span></td><td class="py-2 px-2 text-right">' + numberField("ocupacion_baja", settings.ocupacion_baja, 0, 99, 1) + "</td></tr>",
          ]) + "</form>";
      },
      collect: function (form) {
        var value = function (name) { return form.querySelector('[name="' + name + '"]').value; };
        return { inferencia: value("inferencia"), descuento: value("descuento"), confianza: value("confianza"), error: value("error"), ocupacion_alta: value("ocupacion_alta"), ocupacion_baja: value("ocupacion_baja") };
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
    // Inmuebles › Ubicaciones: barrios, rutas, ciudades, departamentos y países (antes el Gestor de ubicaciones de
    // WordPress, mismas tablas jet_cct_*). Cada cambio se guarda al confirmarlo (sin botón Guardar).
    ubicaciones: {
      title: "Ubicaciones",
      manage: true,
      wide: true,
      html: function () { return '<div class="text-left space-y-3" data-ubi-root></div>'; },
      bind: function (pane, settings) { bindUbicaciones(pane, settings); },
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
  // Renombrar y unir reescriben registros; el origen y el canal no.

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
    var equivalence = function (row) {
      var data = (settings.equivalencias || {})[row.nombre];
      if (!data) return "";
      var origin = (settings.origenes || {})[data.origen], channel = (settings.canales || {})[data.canal];
      return '<span class="block text-on-surface">' + (origin ? esc(origin) : '<span class="text-secondary">Origen por confirmar</span>') + (channel ? ' <span class="text-secondary">· ' + esc(channel) + "</span>" : "") + "</span>" +
        '<span class="block text-[11px] leading-snug text-secondary">' + esc((settings.decisiones || {})[data.decision] || "") + (data.nota ? ". " + esc(data.nota) : "") + '</span><button type="button" class="mt-1 text-[11px] font-semibold text-primary hover:underline" data-medios-equivalence="' + esc(row.nombre) + '">Cambiar</button>';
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
      '<th class="py-2 px-2">Medio</th><th class="py-2 px-2">Origen y canal</th><th class="py-2 px-2">Valor UTM</th><th class="py-2 px-2">Alias</th><th class="py-2 px-2 text-right">Registros</th><th class="py-2 px-2"></th></tr></thead><tbody class="divide-y divide-surface-container">' +
      medios.map(function (row) {
        var actions = ready ? Object.keys(MEDIOS_ACTIONS).map(function (action) {
          var text = action === "toggle" ? (row.activo ? "Desactivar" : "Activar") : MEDIOS_ACTIONS[action];
          var tone = action === "toggle" && row.activo ? "bg-rose-50 text-rose-700 hover:bg-rose-100" : "";
          return button('data-medios-action="' + action + '" data-id="' + esc(String(row.id)) + '"', text, tone);
        }).join(" ") : "";
        return '<tr data-medio-row="' + esc(row.nombre) + '"' + (row.activo ? "" : ' class="opacity-60"') + '><td class="py-2 px-2 font-medium text-on-surface">' + esc(row.nombre) +
          (row.activo ? "" : ' <span class="text-[10px] font-bold uppercase text-secondary">inactivo</span>') + "</td>" +
          '<td class="py-2 px-2 text-xs">' + equivalence(row) + "</td>" +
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
      var equal = event.target.closest("[data-medios-equivalence]");
      if (equal) {
        var name = equal.getAttribute("data-medios-equivalence");
        var now = (state.settings.equivalencias || {})[name] || {};
        var list = function (attr, label, help, options, chosen) {
          return '<label class="block"><span class="block text-xs font-semibold text-on-surface mb-1">' + label + '</span><select class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" ' + attr + '><option value="">Este medio no lo dice</option>' + Object.keys(options || {}).map(function (key) {
            return '<option value="' + esc(key) + '"' + (key === chosen ? " selected" : "") + ">" + esc(options[key]) + "</option>";
          }).join("") + '</select><span class="block mt-1 text-[11px] text-secondary">' + help + "</span></label>";
        };
        openPanel("Origen y canal de «" + name + "»", '<p class="text-sm text-secondary">Los registros no cambian. Esto dice cómo se cuentan en los informes, también los anteriores.</p>' +
          list("data-eq-origin", "Origen", "Dónde nos conoce la persona.", state.settings.origenes, now.origen) + list("data-eq-channel", "Canal", "Por dónde nos escribe o llama.", state.settings.canales, now.canal) +
          '<label class="block"><span class="block text-xs font-semibold text-on-surface mb-1">Por qué se cambia</span><input class="w-full px-2 py-1.5 rounded-lg border border-outline-variant/40 text-sm" type="text" maxlength="300" data-eq-note></label>', "Guardar", function (box) {
          return { op: "equivalence", nombre: name, origen: box.querySelector("[data-eq-origin]").value, canal: box.querySelector("[data-eq-channel]").value, nota: box.querySelector("[data-eq-note]").value };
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

  // ---- Ubicaciones (copia adaptada del Gestor de ubicaciones de WordPress: snippet WPCode 88227) ----
  var UBI_TYPES = [
    ["barrios", "Barrios", "location_city", "Nuevo barrio"],
    ["rutas", "Rutas", "route", "Nueva ruta"],
    ["ciudades", "Ciudades", "apartment", "Nueva ciudad"],
    ["departamentos", "Departamentos", "map", "Nuevo departamento"],
    ["paises", "Países", "public", "Nuevo país"],
  ];
  var UBI_FIELD = 'class="w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface focus:outline-none focus:ring-2 focus:ring-primary/30"';

  function ubiLabel(type, row) {
    return { barrios: row.barrio, rutas: "Ruta " + row.ruta, ciudades: row.ciudad, departamentos: row.departamento, paises: row.pais }[type] || "";
  }

  function ubiInput(label, name, value, extra) {
    return '<label class="block"><span class="block text-[11px] font-semibold text-secondary mb-1">' + esc(label) + "</span>" +
      '<input ' + UBI_FIELD + ' name="' + esc(name) + '" value="' + esc(value == null ? "" : String(value)) + '"' + (extra || "") + "></label>";
  }

  function ubiSelect(label, name, options, selected, empty) {
    return '<label class="block"><span class="block text-[11px] font-semibold text-secondary mb-1">' + esc(label) + "</span>" +
      "<select " + UBI_FIELD + ' name="' + esc(name) + '">' + (empty ? '<option value="">' + esc(empty) + "</option>" : "") +
      options.map(function (option) {
        return '<option value="' + esc(option[0]) + '"' + (String(option[0]) === String(selected) ? " selected" : "") + ">" + esc(option[1]) + "</option>";
      }).join("") + "</select></label>";
  }

  function ubiEditorFields(type, row, data) {
    if (type === "barrios") {
      var city = (data.ciudades || []).filter(function (c) { return c.ciudad === row.ciudad && (!row.pais || c.pais === row.pais); })[0];
      return '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">' +
        ubiInput("Nombre del barrio *", "barrio", row.barrio, ' maxlength="80" required') +
        ubiSelect("Ciudad *", "ciudad_id", (data.ciudades || []).map(function (c) { return [c.id, c.ciudad + " · " + [c.departamento, c.pais].filter(Boolean).join(", ")]; }), city ? city.id : "", "Elige la ciudad") +
        ubiSelect("Ruta asignada", "ruta_asignada", (data.rutas || []).map(function (r) { return [r.ruta, "Ruta " + r.ruta]; }), row.ruta_asignada || "", "Sin ruta") +
        ubiInput("Código postal", "codigo_postal", row.codigo_postal, ' inputmode="numeric" maxlength="10"') +
        ubiInput("Latitud", "latitud", row.latitud, ' inputmode="decimal" placeholder="10.4236"') +
        ubiInput("Longitud", "longitud", row.longitud, ' inputmode="decimal" placeholder="-75.5478"') + "</div>" +
        (row.inmuebles ? '<p class="text-[11px] text-secondary mt-2">Lo usan ' + esc(String(row.inmuebles)) + " inmueble(s). Si cambias el nombre, esos inmuebles conservan el nombre anterior.</p>" : "");
    }
    if (type === "rutas") {
      var current = String(row.ruta || "");
      var barrios = (data.barrios || []).slice().sort(function (a, b) {
        var ra = a.ruta_asignada === current && current ? 0 : (a.ruta_asignada ? 2 : 1);
        var rb = b.ruta_asignada === current && current ? 0 : (b.ruta_asignada ? 2 : 1);
        return ra - rb || a.barrio.localeCompare(b.barrio, "es");
      });
      return ubiInput("Nombre de la ruta *", "ruta", row.ruta, ' maxlength="40" required') +
        '<div class="mt-3"><div class="flex flex-wrap items-center justify-between gap-2 mb-1"><span class="text-[11px] font-semibold text-secondary">Barrios de esta ruta (primero los que no tienen ruta)</span>' +
        '<input type="search" class="px-3 py-1.5 rounded-xl bg-surface-container-low border border-outline-variant/40 text-xs" placeholder="Buscar barrio" data-ubi-route-filter aria-label="Buscar barrio"></div>' +
        '<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-1 max-h-[32vh] overflow-y-auto p-1 rounded-xl border border-surface-container bg-surface-container-lowest">' +
        barrios.map(function (b) {
          var mine = current !== "" && b.ruta_asignada === current;
          return '<label class="flex items-center gap-2 px-2 py-1 rounded-lg text-xs cursor-pointer hover:bg-surface-container-low" data-ubi-route-item="' + esc((b.barrio + " " + b.ciudad).toLowerCase()) + '">' +
            '<input type="checkbox" name="barrios" value="' + esc(String(b.id)) + '"' + (mine ? " checked" : "") + ' class="rounded text-primary">' +
            '<span class="text-on-surface">' + esc(b.barrio) + ' <small class="text-secondary">' + esc(b.ciudad || "") + (b.ruta_asignada && !mine ? " · ruta " + esc(b.ruta_asignada) : "") + "</small></span></label>";
        }).join("") + "</div>" +
        '<p class="text-[11px] text-secondary mt-1">Marcar un barrio que está en otra ruta lo pasa a esta.</p></div>';
    }
    if (type === "ciudades") {
      var dept = (data.departamentos || []).filter(function (d) { return d.departamento === row.departamento && d.pais === row.pais; })[0];
      return '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">' + ubiInput("Nombre de la ciudad *", "ciudad", row.ciudad, ' maxlength="80" required') +
        ubiSelect("Departamento *", "departamento_id", (data.departamentos || []).map(function (d) { return [d.id, d.departamento + " · " + d.pais]; }), dept ? dept.id : "", "Elige el departamento") + "</div>";
    }
    if (type === "departamentos") {
      var country = (data.paises || []).filter(function (p) { return p.pais === row.pais; })[0];
      return '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">' + ubiInput("Nombre del departamento *", "departamento", row.departamento, ' maxlength="80" required') +
        ubiSelect("País *", "pais_id", (data.paises || []).map(function (p) { return [p.id, p.pais]; }), country ? country.id : "", "Elige el país") + "</div>";
    }
    return '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">' + ubiInput("Nombre del país *", "pais", row.pais, ' maxlength="80" required') +
      ubiInput("Código telefónico", "codigo", row.codigo, ' maxlength="5" placeholder="+57"') + "</div>";
  }

  function ubiRowCells(type, row) {
    var td = '<td class="py-2 px-3 align-top">';
    var muted = function (value) { return value ? esc(value) : '<span class="text-secondary">—</span>'; };
    if (type === "barrios") {
      return td + '<span class="font-semibold text-on-surface">' + esc(row.barrio) + "</span>" + (row.inmuebles ? '<span class="block text-[11px] text-secondary">' + esc(String(row.inmuebles)) + " inmueble(s)</span>" : "") + "</td>" +
        td + '<span class="block text-on-surface">' + muted(row.ciudad) + '</span><span class="block text-[11px] text-secondary">' + esc([row.departamento, row.pais].filter(Boolean).join(", ")) + "</span></td>" +
        td + (row.ruta_asignada ? '<span class="inline-flex px-2.5 py-0.5 rounded-full bg-primary/10 text-primary text-xs font-bold">' + esc(row.ruta_asignada) + "</span>" : '<span class="text-xs text-secondary">Sin ruta</span>') + "</td>";
    }
    if (type === "rutas") {
      return td + '<span class="font-bold text-primary text-base">' + esc(row.ruta) + "</span></td>" +
        td + (row.barrios.length ? '<div class="flex flex-wrap gap-1">' + row.barrios.map(function (b) {
          return '<span class="inline-flex items-center gap-1 pl-2.5 pr-1 py-0.5 rounded-full bg-surface-container text-xs text-on-surface">' + esc(b.nombre) +
            '<button type="button" class="w-5 h-5 inline-flex items-center justify-center rounded-full hover:bg-surface-container-high text-secondary" data-ubi-unassign="' + esc(String(b.id)) + '" data-name="' + esc(b.nombre) + '" data-route="' + esc(row.ruta) + '" title="Quitar de la ruta" aria-label="Quitar ' + esc(b.nombre) + ' de la ruta"><span class="material-symbols-outlined text-[14px]">close</span></button></span>';
        }).join("") + "</div>" : '<span class="text-xs text-secondary">Sin barrios asignados</span>') + "</td>";
    }
    if (type === "ciudades") return td + '<span class="font-semibold text-on-surface">' + esc(row.ciudad) + "</span></td>" + td + muted(row.departamento) + "</td>" + td + muted(row.pais) + "</td>" + td + '<span class="text-xs text-secondary">' + esc(String(row.usos)) + "</span></td>";
    if (type === "departamentos") return td + '<span class="font-semibold text-on-surface">' + esc(row.departamento) + "</span></td>" + td + muted(row.pais) + "</td>" + td + '<span class="text-xs text-secondary">' + esc(String(row.usos)) + "</span></td>";
    return td + '<span class="font-semibold text-on-surface">' + esc(row.pais) + "</span></td>" + td + muted(row.codigo) + "</td>" + td + '<span class="text-xs text-secondary">' + esc(String(row.usos)) + "</span></td>";
  }

  var UBI_HEADERS = {
    barrios: ["Barrio", "Ubicación", "Ruta"],
    rutas: ["Ruta", "Barrios asignados"],
    ciudades: ["Ciudad", "Departamento", "País", "Barrios"],
    departamentos: ["Departamento", "País", "En uso"],
    paises: ["País", "Código", "En uso"],
  };

  function ubiSearchText(type, row) {
    if (type === "rutas") return (row.ruta + " " + row.barrios.map(function (b) { return b.nombre; }).join(" ")).toLowerCase();
    return Object.keys(row).map(function (key) { return typeof row[key] === "string" ? row[key] : ""; }).join(" ").toLowerCase();
  }

  function bindUbicaciones(pane, initial) {
    var root = pane.querySelector("[data-ubi-root]");
    var state = { data: initial || {}, tab: "barrios", query: "", editing: null, confirming: null, busy: false, flash: "" };

    function render() {
      var data = state.data;
      if (!data.ready) {
        root.innerHTML = '<p class="text-sm text-secondary">Las tablas de ubicaciones no existen en esta base.</p>';
        return;
      }
      var type = state.tab;
      var meta = UBI_TYPES.filter(function (t) { return t[0] === type; })[0];
      var html = intro("Catálogo de ubicaciones que usan los formularios de inmuebles, mandatos, avisos y precaptación. Cambiar el nombre de una ciudad, departamento o país lo cambia también en los barrios y ciudades que lo usan.") +
        '<div class="flex flex-wrap gap-1.5">' + UBI_TYPES.map(function (t) {
          var active = t[0] === type;
          return '<button type="button" data-ubi-tab="' + t[0] + '" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-semibold cursor-pointer transition-colors ' + (active ? "bg-inverse-surface text-on-secondary" : "bg-surface-container text-on-surface hover:bg-surface-container-high") + '">' +
            '<span class="material-symbols-outlined text-[16px]" aria-hidden="true">' + t[2] + "</span>" + esc(t[1]) + ' <span class="opacity-70">' + (data[t[0]] || []).length + "</span></button>";
        }).join("") + "</div>" +
        '<div class="flex flex-wrap items-center gap-2 p-3 rounded-2xl bg-surface-container-lowest border border-surface-container">' +
        '<input type="search" data-ubi-search value="' + esc(state.query) + '" placeholder="Buscar en ' + esc(meta[1].toLowerCase()) + '" aria-label="Buscar" class="flex-1 min-w-[180px] px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm">' +
        '<button type="button" data-ubi-new class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white text-sm font-semibold cursor-pointer"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">add</span>' + esc(meta[3]) + "</button></div>" +
        (state.flash ? '<p class="flex items-center gap-1.5 px-3 py-2 rounded-xl bg-primary/10 text-primary text-sm font-semibold" role="status" data-ubi-flash><span class="material-symbols-outlined text-[18px]" aria-hidden="true">check_circle</span>' + esc(state.flash) + "</p>" : "") +
        '<div data-ubi-panel>' + panelHtml() + "</div>";
      html += '<div data-ubi-table>' + tableBody() + "</div>";
      root.innerHTML = html;
      var focus = root.querySelector("[data-ubi-panel] input[name], [data-ubi-panel] [data-ubi-confirm-go]");
      if (focus && (state.editing || state.confirming)) focus.focus();
    }

    function tableBody() {
      var type = state.tab;
      var meta = UBI_TYPES.filter(function (t) { return t[0] === type; })[0];
      var rows = state.data[type] || [];
      var query = state.query.trim().toLowerCase();
      var visible = query ? rows.filter(function (row) { return ubiSearchText(type, row).indexOf(query) !== -1; }) : rows;
      if (!visible.length) {
        return '<div class="flex flex-col items-center gap-2 py-10 rounded-2xl bg-surface-container-lowest border border-surface-container text-secondary"><span class="material-symbols-outlined text-[32px]" aria-hidden="true">' + meta[2] + '</span><p class="text-sm">' + (query ? "No hay resultados para esa búsqueda." : "No hay registros todavía.") + "</p></div>";
      }
      return '<div class="rounded-2xl border border-surface-container bg-surface-container-lowest overflow-hidden"><div class="max-h-[50vh] overflow-y-auto"><table class="w-full text-sm text-left"><thead class="sticky top-0 bg-surface-container-low"><tr class="text-[11px] uppercase tracking-wider text-secondary">' +
          UBI_HEADERS[type].map(function (h) { return '<th class="py-2 px-3">' + esc(h) + "</th>"; }).join("") + '<th class="py-2 px-3 text-right">Acciones</th></tr></thead><tbody class="divide-y divide-surface-container">' +
          visible.map(function (row) {
            return '<tr class="hover:bg-surface-container-low">' + ubiRowCells(type, row) +
              '<td class="py-2 px-3 align-top text-right whitespace-nowrap">' +
              '<button type="button" data-ubi-edit="' + esc(String(row.id)) + '" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-primary hover:bg-primary/10" title="Editar" aria-label="Editar ' + esc(ubiLabel(type, row)) + '"><span class="material-symbols-outlined text-[18px]">edit</span></button>' +
              '<button type="button" data-ubi-delete="' + esc(String(row.id)) + '" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-error hover:bg-error-container" title="Eliminar" aria-label="Eliminar ' + esc(ubiLabel(type, row)) + '"><span class="material-symbols-outlined text-[18px]">delete</span></button>' +
              "</td></tr>";
          }).join("") + "</tbody></table></div></div>";
    }

    function panelHtml() {
      var type = state.tab;
      if (state.editing) {
        var row = state.editing.row || {};
        var meta = UBI_TYPES.filter(function (t) { return t[0] === type; })[0];
        return '<form data-ubi-form class="p-4 rounded-2xl bg-surface-container-lowest border border-primary/30 space-y-3" novalidate>' +
          '<div class="flex items-center gap-2"><span class="w-8 h-8 rounded-lg bg-primary/10 text-primary inline-flex items-center justify-center"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">' + meta[2] + '</span></span>' +
          '<h4 class="text-sm font-bold text-on-surface">' + esc(row.id ? "Editar " + ubiLabel(type, row) : meta[3]) + "</h4></div>" +
          ubiEditorFields(type, row, state.data) +
          '<p class="hidden text-sm text-error" data-ubi-error></p>' +
          '<div class="flex justify-end gap-2"><button type="button" data-ubi-cancel class="px-4 py-2 rounded-xl bg-surface-container text-on-surface text-sm font-semibold">Cancelar</button>' +
          '<button type="submit" class="px-4 py-2 rounded-xl bg-primary text-white text-sm font-semibold"' + (state.busy ? " disabled" : "") + ">" + (state.busy ? "Guardando…" : "Guardar") + "</button></div></form>";
      }
      if (state.confirming) {
        var c = state.confirming;
        return '<div class="p-4 rounded-2xl bg-error-container/40 border border-error/30 space-y-3" role="alertdialog">' +
          '<p class="text-sm text-on-surface">' + c.text + "</p>" +
          '<p class="hidden text-sm text-error" data-ubi-error></p>' +
          '<div class="flex justify-end gap-2"><button type="button" data-ubi-cancel class="px-4 py-2 rounded-xl bg-surface-container text-on-surface text-sm font-semibold">Cancelar</button>' +
          '<button type="button" data-ubi-confirm-go class="px-4 py-2 rounded-xl bg-error text-white text-sm font-semibold"' + (state.busy ? " disabled" : "") + ">" + esc(state.busy ? "Procesando…" : c.button) + "</button></div></div>";
      }
      return "";
    }

    function showError(message) {
      var box = root.querySelector("[data-ubi-error]");
      if (!box) return;
      box.textContent = message;
      box.classList.remove("hidden");
    }

    function send(payload, after) {
      state.busy = true;
      var panel = root.querySelector("[data-ubi-panel] button[type=submit], [data-ubi-confirm-go]");
      if (panel) { panel.disabled = true; panel.textContent = "Guardando…"; }
      request("commercial_settings_save", { section: "ubicaciones", payload: JSON.stringify(payload) }).then(function (data) {
        state.busy = false;
        state.data = (data.settings || {}).ubicaciones || state.data;
        state.editing = null;
        state.confirming = null;
        state.flash = data.message || "Cambios guardados.";
        render();
        if (after) after();
      }).catch(function (error) {
        state.busy = false;
        if (panel) { panel.disabled = false; panel.textContent = state.confirming ? state.confirming.button : "Guardar"; }
        showError(error.message || "No se pudo guardar.");
      });
    }

    function find(id) {
      return (state.data[state.tab] || []).filter(function (row) { return String(row.id) === String(id); })[0];
    }

    root.addEventListener("click", function (event) {
      var target = event.target.closest("button");
      if (!target || state.busy) return;
      state.flash = "";
      if (target.hasAttribute("data-ubi-tab")) {
        state.tab = target.getAttribute("data-ubi-tab");
        state.query = "";
        state.editing = state.confirming = null;
        return render();
      }
      if (target.hasAttribute("data-ubi-new")) {
        state.confirming = null;
        state.editing = { row: {} };
        return render();
      }
      if (target.hasAttribute("data-ubi-edit")) {
        state.confirming = null;
        state.editing = { row: find(target.getAttribute("data-ubi-edit")) || {} };
        render();
        return root.scrollIntoView({ block: "start", behavior: "smooth" });
      }
      if (target.hasAttribute("data-ubi-cancel")) {
        state.editing = state.confirming = null;
        return render();
      }
      if (target.hasAttribute("data-ubi-delete")) {
        var row = find(target.getAttribute("data-ubi-delete"));
        if (!row) return;
        var extra = "";
        if (state.tab === "rutas" && row.barrios.length) extra = " Sus " + row.barrios.length + " barrio(s) quedarán sin ruta.";
        if (state.tab === "barrios" && row.inmuebles) extra = " Lo usan " + row.inmuebles + " inmueble(s), que conservarán el nombre del barrio.";
        if (row.usos) extra = " Todavía se usa en " + row.usos + " registro(s): no se podrá eliminar hasta cambiarlos.";
        state.editing = null;
        state.confirming = { payload: { op: "delete", tipo: state.tab, id: row.id, confirm: true }, button: "Eliminar", text: "¿Eliminar <strong>" + esc(ubiLabel(state.tab, row)) + "</strong> permanentemente?" + esc(extra) };
        render();
        return root.scrollIntoView({ block: "start", behavior: "smooth" });
      }
      if (target.hasAttribute("data-ubi-unassign")) {
        state.editing = null;
        state.confirming = { payload: { op: "unassign", id: Number(target.getAttribute("data-ubi-unassign")) }, button: "Quitar de la ruta", text: "¿Quitar <strong>" + esc(target.getAttribute("data-name")) + "</strong> de la ruta " + esc(target.getAttribute("data-route")) + "? El barrio queda sin ruta." };
        render();
        return root.scrollIntoView({ block: "start", behavior: "smooth" });
      }
      if (target.hasAttribute("data-ubi-confirm-go") && state.confirming) send(state.confirming.payload);
    });

    root.addEventListener("submit", function (event) {
      if (!event.target.matches("[data-ubi-form]")) return;
      event.preventDefault();
      if (state.busy || !state.editing) return;
      var form = event.target;
      var fields = {};
      Array.prototype.forEach.call(form.querySelectorAll("input[name]:not([type=checkbox]), select[name]"), function (input) { fields[input.name] = input.value; });
      if (state.tab === "rutas") fields.barrios = Array.prototype.map.call(form.querySelectorAll('input[name="barrios"]:checked'), function (box) { return Number(box.value); });
      send({ op: "save", tipo: state.tab, id: (state.editing.row || {}).id || 0, fields: fields });
    });

    root.addEventListener("input", function (event) {
      if (event.target.matches("[data-ubi-search]")) {
        state.query = event.target.value;
        root.querySelector("[data-ubi-table]").innerHTML = tableBody();
      } else if (event.target.matches("[data-ubi-route-filter]")) {
        var term = event.target.value.trim().toLowerCase();
        root.querySelectorAll("[data-ubi-route-item]").forEach(function (item) { item.hidden = term !== "" && item.getAttribute("data-ubi-route-item").indexOf(term) === -1; });
      }
    });

    render();
  }

  // Grupos del menú Configuración (los mismos del menú principal): cada uno abre un solo popup con una pestaña por
  // sección. Una entrada que no es grupo (Notificaciones internas) abre su sección sola, sin pestañas.
  var groups = {
    actividades: { title: "Actividades comerciales", tabs: [["calendario", "Calendario"], ["transporte_zonas", "Transporte por zona"], ["cotizaciones", "Cotizaciones"], ["estudios", "Estudios"], ["mandatos", "Contratos de mandato"], ["respuestas", "Respuestas guía"], ["club_pph", "Club PPH"]] },
    // Lo que mide la atención al cliente: plazos, alertas, motivos de cierre, encuesta y activación de lo nuevo.
    atencion: { title: "Seguimiento y calidad", tabs: [["tiempos", "Tiempos de atención"], ["seguimiento", "Alertas de seguimiento"], ["motivos", "Motivos y listas"], ["encuestas", "Encuestas de atención"], ["activacion", "Activación"]] },
    inmuebles: { title: "Inmuebles", tabs: [["avisos", "Avisos en fachada"], ["actualizaciones", "Actualizaciones"], ["precio_m2", "Revisión de precio m²"], ["destacados", "Cupos de destacados"], ["ubicaciones", "Ubicaciones"]] },
    herramientas: { title: "Herramientas", tabs: [["aseo", "Calculadora de aseo"], ["rentabilidad", "Inteligencia inmobiliaria"], ["utm", "Generador UTM"], ["plan", "Plan estratégico"]] },
    promocion: { title: "Promoción", tabs: [["medios", "Medios"], ["analitica", "Analítica web"], ["permisos_publicidad", "Permisos de publicidad"], ["material_pop", "Material POP"]] },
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
    var escGuard = null;
    var statusTimer = 0;

    function setDirty(value) {
      dirty = value;
      var badge = window.Swal.getPopup() && window.Swal.getPopup().querySelector("[data-config-dirty]");
      if (badge) badge.hidden = !value;
    }

    // El cargador de SweetAlert no se ve con los botones del panel: el propio botón Guardar muestra que está guardando.
    function setSaving(popup, on) {
      var confirm = window.Swal.getConfirmButton();
      popup.classList.toggle("is-saving", on);
      popup.querySelector("[data-config-body]").setAttribute("aria-busy", on ? "true" : "false");
      if (confirm) confirm.innerHTML = on ? '<span class="scm-config-spinner" aria-hidden="true"></span>Guardando…' : "Guardar";
    }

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
      setDirty(false);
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
          // El popup no tiene scroll propio (lo tiene el contenido): si algo lo corre, el encabezado con la X y los botones
          // quedan fuera de la vista. Se devuelve arriba.
          popup.addEventListener("scroll", function () { if (popup.scrollTop) popup.scrollTop = 0; });
          // Aviso flotante sobre los botones (se ve aunque el contenido esté desplazado) y marca de cambios sin guardar.
          var actions = popup.querySelector(".swal2-actions");
          actions.insertAdjacentHTML("afterbegin", '<span data-config-dirty class="scm-config-dirty" hidden><span class="scm-config-dirty-dot" aria-hidden="true"></span>Cambios sin guardar</span>' +
            '<div data-config-status class="scm-config-toast" role="status" aria-live="polite" hidden><span class="material-symbols-outlined scm-config-toast-icon" aria-hidden="true">check_circle</span>' +
            '<span class="scm-config-toast-copy"><strong>Guardado</strong><span data-config-status-text></span></span>' +
            '<button type="button" data-config-status-close class="scm-config-toast-close" title="Cerrar aviso" aria-label="Cerrar aviso"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></div>');
          render(popup, first, prepared);
          var body = popup.querySelector("[data-config-body]");
          var status = popup.querySelector("[data-config-status]");
          status.querySelector("[data-config-status-close]").addEventListener("click", function () { status.hidden = true; });
          var markDirty = function () { if (current && !current.section.manage) { setDirty(true); status.hidden = true; } };
          // Cerrar con la X, Cancelar o Esc con cambios sin guardar: se pregunta antes de descartarlos.
          var guard = function (event) {
            if (!dirty || window.confirm("Hay cambios sin guardar. ¿Cerrar sin guardar?")) return;
            event.preventDefault();
            event.stopImmediatePropagation();
          };
          popup.addEventListener("click", function (event) { if (event.target.closest(".swal2-close, .swal2-cancel")) guard(event); }, true);
          escGuard = function (event) {
            // Esc dentro de una lista abierta (selección múltiple) solo la cierra.
            if (event.key !== "Escape" || !window.Swal.isVisible() || (event.target.closest && event.target.closest(".scm-ms.is-open"))) return;
            guard(event);
          };
          window.addEventListener("keydown", escGuard, true);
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
            setDirty(false);
            status.hidden = true;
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
          // Guardar no cierra el popup: mientras guarda, el botón gira y el contenido queda bloqueado; al terminar sale el
          // aviso flotante y se puede seguir cambiando esta u otra pestaña.
          var popup = window.Swal.getPopup();
          var status = popup.querySelector("[data-config-status]");
          status.hidden = true;
          setSaving(popup, true);
          return request("commercial_settings_save", { section: saving.key, payload: JSON.stringify(payload) }).then(function (data) {
            data = data || {};
            if (saving.section.after) saving.section.after((data.settings || {})[saving.key] || {});
            if (current === saving) setDirty(false);
            setSaving(popup, false);
            status.querySelector("[data-config-status-text]").textContent = data.message || "Configuración guardada.";
            status.hidden = false;
            window.clearTimeout(statusTimer);
            statusTimer = window.setTimeout(function () { status.hidden = true; }, 5000);
            return false;
          }).catch(function (error) {
            setSaving(popup, false);
            window.Swal.showValidationMessage(error.message || "No se pudo guardar la configuración.");
            return false;
          });
        },
        willClose: function () {
          if (escGuard) window.removeEventListener("keydown", escGuard, true);
          window.clearTimeout(statusTimer);
        },
      });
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

  // Atajo a una sección desde una vista (p. ej. «Editar límites generales» en Promoción › Destacados en portales › Cupos
  // por persona abre Cupos de destacados). Solo lo ven los administradores, igual que el menú.
  document.addEventListener("click", function (event) {
    var item = event.target.closest && event.target.closest("[data-commercial-config-open]");
    if (!item) return;
    var action = item.getAttribute("data-commercial-config-open");
    if (!sections[action] && !groups[action]) return;
    event.preventDefault();
    openConfig(action);
  });
})();
