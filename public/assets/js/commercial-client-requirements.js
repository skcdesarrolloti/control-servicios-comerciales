(function () {
  "use strict";
  // Ficha del cliente en la tarea: qué busca y qué tan importante es cada dato (SCM\Commercial\Requirements\ClientRequirements).
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var FIELD = "w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface font-normal disabled:opacity-50";
  var WITH_VALUE = ["obligatorio", "deseable", "confirmado"];

  function esc(text) { var node = document.createElement("span"); node.textContent = String(text == null ? "" : text); return node.innerHTML.replace(/"/g, "&quot;"); }
  function send(action, body) {
    body.set("action", action);
    body.set("nonce", runtime.nonce || "");
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta del servidor."); }).then(function (payload) {
        if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo completar la operación.");
        return payload.data || {};
      });
    });
  }
  function money(value) { var digits = String(value == null ? "" : value).replace(/\D/g, ""); return digits.replace(/\B(?=(\d{3})+(?!\d))/g, "."); }
  function options(list, chosen) {
    return list.map(function (name) { return '<option value="' + esc(name) + '"' + (chosen.indexOf(name) >= 0 ? " selected" : "") + ">" + esc(name === "Si" ? "Sí" : name) + "</option>"; }).join("");
  }
  function input(part, value, label, extra) { return '<input type="text" inputmode="numeric" autocomplete="off" data-req-part="' + part + '" value="' + esc(value) + '" aria-label="' + esc(label) + '" placeholder="' + esc(part === "min" ? "Mínimo" : part === "max" ? "Máximo" : "") + '" class="' + FIELD + '"' + (extra || "") + ">"; }

  function pick(part, list, chosen, label, blank) {
    return '<select data-req-part="' + part + '" aria-label="' + esc(label) + '" class="' + FIELD + '"><option value="">' + esc(blank) + "</option>" + list.map(function (item) { return '<option value="' + esc(item[0]) + '"' + (item[0] === chosen ? " selected" : "") + ">" + esc(item[1]) + "</option>"; }).join("") + "</select>";
  }
  function other(part, value, label) { return '<input type="text" maxlength="80" autocomplete="off" data-req-part="' + part + '" value="' + esc(value) + '" aria-label="' + esc(label) + '" placeholder="' + esc(label) + '" class="mt-2 ' + FIELD + '" hidden>'; }

  function sectorSelect(value, sectors) {
    var chosen = value ? value.codigo || "otra" : "";
    return '<select id="req-sector_economico" data-req-part="codigo" class="' + FIELD + '"><option value="">Selecciona</option>' + Object.keys(sectors.secciones).map(function (letter) {
      return '<optgroup label="' + esc(sectors.secciones[letter]) + '">' + sectors.divisiones.filter(function (item) { return item.seccion === letter; }).map(function (item) { return '<option value="' + item.codigo + '"' + (item.codigo === chosen ? " selected" : "") + ">" + esc(item.nombre) + " (" + item.codigo + ")</option>"; }).join("") + "</optgroup>";
    }).join("") + '<option value="otra"' + (chosen === "otra" ? " selected" : "") + ">Otra</option></select>" + other("detalle", (value && value.detalle) || "", "¿Cuál actividad?");
  }

  function control(field, data) {
    var value = field.valor, id = "req-" + field.clave, rent = data.arriendo;
    if (field.tipo === "sector") return sectorSelect(value, data.sectores);
    if (field.tipo === "finalidad") return pick("valor", field.opciones.map(function (name) { return [name, name]; }), value || "", field.nombre, "Selecciona") + other("otro", "", "¿Para qué? Hasta 5 palabras");
    if (field.tipo === "flexibilidad") {
      value = value || {};
      return pick("respuesta", [["Fijo", "No, ese es su límite"], ["Ampliable", "Sí, podría pagar más"]], value.respuesta || "", field.nombre, "Selecciona") +
        '<div data-req-ceiling class="mt-2" hidden>' + input("tope", money(value.tope), "Hasta cuánto en total", " data-req-money").replace('placeholder=""', 'placeholder="Hasta cuánto en total"') + '<span class="block mt-1 text-[11px] leading-snug text-secondary">El total que aceptaría, no cuánto más' + (rent ? ". Con la misma administración del presupuesto" : "") + ".</span></div>";
    }
    if (field.tipo === "opcion") return '<select id="' + id + '" data-req-value class="' + FIELD + '"><option value="">Selecciona</option>' + options(field.opciones, value ? [value] : []) + "</select>";
    if (field.tipo === "lista") return '<select id="' + id + '" data-req-value multiple data-placeholder="Buscar y agregar…" class="' + FIELD + '">' + options(field.opciones, value || []) + "</select>";
    if (field.tipo === "fecha") return '<input id="' + id + '" type="date" data-req-value value="' + esc(value || "") + '" class="' + FIELD + '">';
    if (field.tipo === "entero") return '<input id="' + id + '" type="number" min="0" max="50" step="1" data-req-value value="' + esc(value == null ? "" : value) + '" class="' + FIELD + '">';
    value = value || {};
    if (field.tipo === "rango") return '<div class="grid grid-cols-2 gap-2">' + input("min", value.min, field.nombre + ", mínimo") + input("max", value.max, field.nombre + ", máximo") + '</div><div class="mt-2">' + pick("clase", data.clases_area.map(function (name) { return [name, "Área " + name.toLowerCase()]; }), value.clase || "", "Qué área", "¿Privada o construida? No sabe") + "</div>";
    return '<div class="grid grid-cols-2 gap-2">' + input("min", money(value.min), "Presupuesto mínimo", " data-req-money") + input("max", money(value.max), "Presupuesto máximo", " data-req-money") + "</div>" +
      (rent ? '<select data-req-part="administracion" aria-label="¿Incluye la administración?" class="mt-2 ' + FIELD + '"><option value="">¿Incluye la administración?</option>' + [["Si", "Incluye la administración"], ["No", "Sin administración"], ["No sabe", "No sabe si la incluye"]].map(function (item) { return '<option value="' + item[0] + '"' + (value.administracion === item[0] ? " selected" : "") + ">" + item[1] + "</option>"; }).join("") + "</select>" : "");
  }

  function row(field, data) {
    return '<div class="grid grid-cols-1 sm:grid-cols-[180px_1fr_160px] gap-2 sm:gap-3 items-start py-3 border-t border-surface-container" data-req-row="' + esc(field.clave) + '" data-req-type="' + esc(field.tipo) + '">' +
      '<div><label class="block text-sm font-semibold text-on-surface" for="req-' + esc(field.clave) + '">' + esc(field.nombre) + "</label>" + (field.detalle ? '<span class="block text-[11px] leading-snug text-secondary">' + esc(field.detalle) + "</span>" : "") + "</div>" +
      "<div>" + control(field, data) + '<div class="mt-1 text-[11px] text-secondary" data-req-off hidden>No se pregunta en este caso.</div></div>' +
      '<select data-req-state aria-label="' + esc(field.nombre) + ': qué tan importante es" class="' + FIELD + '">' + Object.keys(field.estados || data.estados).map(function (state) { return '<option value="' + state + '"' + (state === field.estado ? " selected" : "") + ">" + esc((field.estados || data.estados)[state]) + "</option>"; }).join("") + "</select></div>";
  }

  // Si ya se puede calificar la búsqueda y, si no, qué falta. Se vuelve a calcular en el servidor al guardar.
  function status(data) {
    var item = data.calificacion;
    if (!item) return "";
    var pending = item.estado === "pendiente";
    return '<section class="p-4 rounded-2xl border border-surface-container ' + (pending ? "bg-primary/10" : "bg-surface-container-low") + '" data-req-status="' + esc(item.estado) + '"><h3 class="flex items-center gap-2 text-sm font-bold text-on-surface"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">' + (pending ? "pending_actions" : "task_alt") + "</span>" + esc(item.nombre) + "</h3>" +
      (item.faltan.length ? '<p class="mt-1 text-xs text-on-surface">Falta saber: <strong>' + esc(item.faltan.join(", ")) + "</strong>" + (item.desde ? ". Pendiente desde el " + esc(item.desde) : "") + ".</p>" : '<p class="mt-1 text-xs text-on-surface">' + (item.completa ? "Se sabe todo lo que se pregunta en este caso." : "Se sabe lo necesario. Lo demás ayuda a buscarle mejor.") + "</p>") +
      (item.faltan.indexOf("Si arrienda o compra") >= 0 ? '<p class="mt-1 text-xs text-secondary">El tema de la tarea dice «Arriendo o venta». Cámbialo en Editar datos cuando el cliente lo defina.</p>' : "") +
      (item.excepcion ? '<p class="mt-1 text-xs text-secondary">' + esc(item.excepcion) + "</p>" : "") +
      (pending && data.puede_exceptuar ? '<details class="mt-2"><summary class="cursor-pointer text-xs font-semibold text-primary">Calificarla aunque falte algo</summary><textarea data-req-exception rows="2" maxlength="300" aria-label="Por qué se puede calificar así" placeholder="Por qué se puede calificar así. Queda como nota interna." class="mt-2 ' + FIELD + '"></textarea></details>' : "") + "</section>";
  }

  // El cliente arrendaría o compraría: cada operación lleva su tarea, y aquí se dice que es la misma necesidad.
  function need(data) {
    var item = data.necesidad;
    if (!item || (!item.opciones.length && !item.tarea)) return "";
    var list = item.opciones.slice();
    if (item.tarea && !list.some(function (option) { return option.id === item.tarea; })) list.unshift({ id: item.tarea, texto: "#" + item.tarea });
    return '<section class="p-4 rounded-2xl border border-surface-container bg-surface-container-lowest"><h3 class="flex items-center gap-2 text-sm font-bold text-on-surface"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">link</span>¿Le sirve arrendar o comprar?</h3><p class="mt-1 mb-2 text-xs text-secondary">Este cliente tiene otra tarea de ' + (data.arriendo ? "compra" : "arriendo") + ". Si busca lo mismo en las dos, únelas para contarlo una sola vez.</p>" +
      '<select data-req-need aria-label="La misma necesidad que otra tarea" class="' + FIELD + '"><option value="0">No, son dos necesidades diferentes</option>' + list.map(function (option) { return '<option value="' + option.id + '"' + (option.id === item.tarea ? " selected" : "") + ">Es la misma que la tarea " + esc(option.texto) + "</option>"; }).join("") + "</select></section>";
  }

  function markup(data) {
    var groups = [];
    data.campos.forEach(function (field) { if (groups.indexOf(field.grupo) < 0) groups.push(field.grupo); });
    var icons = { "Qué busca": "search", "Cuánto y cuándo": "payments", "Cómo lo quiere": "tune" };
    return '<div class="space-y-4 text-left" data-client-requirements>' +
      '<p class="text-xs text-secondary">Llena solo lo que dijo el cliente. Lo que no sepas déjalo <strong>Por confirmar</strong>.' + (data.anuncio ? " Preguntó por el inmueble #" + esc(data.anuncio) + ": sus datos no son lo que pide el cliente." : "") + "</p>" + status(data) +
      groups.map(function (group) {
        return '<section class="p-4 rounded-2xl border border-surface-container bg-surface-container-lowest"><h3 class="flex items-center gap-2 pb-2 text-sm font-bold text-on-surface"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">' + (icons[group] || "tune") + "</span>" + esc(group) + "</h3>" +
          data.campos.filter(function (field) { return field.grupo === group; }).map(function (field) { return row(field, data); }).join("") + "</section>";
      }).join("") + need(data) +
      (data.historial.length ? '<details class="p-4 rounded-2xl border border-surface-container bg-surface-container-lowest"><summary class="cursor-pointer text-sm font-bold text-on-surface">Historial de cambios (' + data.historial.length + ")</summary>" + data.historial.map(function (item) {
        return '<p class="py-2 border-t border-surface-container text-xs text-secondary"><strong class="text-on-surface">' + esc(item.dato) + ":</strong> " + (item.antes ? esc(item.antes) + " → " : "") + esc(item.ahora) + '<span class="block">' + esc(item.fecha) + " · " + esc(item.quien) + "</span></p>";
      }).join("") + "</details>" : "") + "</div>";
  }

  function read(node) {
    var type = node.getAttribute("data-req-type");
    if (["rango", "presupuesto", "flexibilidad", "finalidad", "sector"].indexOf(type) >= 0) {
      var parts = {};
      node.querySelectorAll("[data-req-part]").forEach(function (item) { parts[item.getAttribute("data-req-part")] = item.value.trim(); });
      return parts;
    }
    var field = node.querySelector("[data-req-value]");
    return type === "lista" ? Array.prototype.map.call(field.selectedOptions, function (option) { return option.value; }) : field.value.trim();
  }
  function empty(value) {
    if (Array.isArray(value)) return value.length === 0;
    if (typeof value === "object") return !(value.min || value.max || value.respuesta || value.valor || value.codigo);
    return value === "";
  }

  // Escribir un dato que estaba sin valor lo pasa a «Lo prefiere»; marcar que le da igual o que no aplica apaga el campo.
  function sync(node, typed) {
    var state = node.querySelector("[data-req-state]");
    var value = read(node), hidden = node.hasAttribute("data-req-skip");
    if (typed && !hidden && WITH_VALUE.indexOf(state.value) < 0 && !empty(value)) state.value = state.querySelector('[value="confirmado"]') ? "confirmado" : "deseable";
    var off = hidden || state.value === "sin_preferencia" || state.value === "no_aplica";
    state.disabled = hidden;
    node.querySelector("[data-req-off]").hidden = !hidden;
    var show = function (selector, visible) { var item = node.querySelector(selector); if (item) item.hidden = !visible; };
    show("[data-req-ceiling]", value.respuesta === "Ampliable");
    show('[data-req-part="detalle"]', value.codigo === "otra");
    show('[data-req-part="otro"]', value.valor === "Otro");
    node.querySelectorAll("[data-req-value],[data-req-part]").forEach(function (item) { item.disabled = off; });
    var box = node.querySelector(".scm-ms");
    if (box) box.style.opacity = off ? ".5" : "";
  }

  // Lo que no se pregunta según el tipo, la destinación o para qué compra se apaga (las reglas llegan del servidor en «solo»).
  function applicable(popup, data) {
    var said = function (key) {
      var node = popup.querySelector('[data-req-row="' + key + '"]');
      if (!node || WITH_VALUE.indexOf(node.querySelector("[data-req-state]").value) < 0) return "";
      var value = read(node);
      return typeof value === "object" ? value.valor || "" : value;
    };
    data.campos.forEach(function (field) {
      var only = field.solo, node = popup.querySelector('[data-req-row="' + field.clave + '"]');
      if (!only || !node) return;
      var type = said("tipo_inmueble"), use = said("destinacion");
      var skip = (type && ((only.tipos && only.tipos.indexOf(type) < 0) || only.no_tipos.indexOf(type) >= 0)) || (only.destinaciones && use && only.destinaciones.indexOf(use) < 0) || only.no_propositos.indexOf(said("finalidad_compra")) >= 0;
      node.toggleAttribute("data-req-skip", Boolean(skip));
      sync(node, false);
    });
  }

  function bind(popup, data) {
    popup.querySelectorAll("[data-req-row]").forEach(function (node) { sync(node, false); });
    applicable(popup, data);
    // El aviso de error se quita al escribir y no al salir del campo: si no, el botón se mueve justo al hacer clic en Guardar.
    popup.addEventListener("input", function (event) {
      window.Swal.resetValidationMessage();
      if (event.target.hasAttribute("data-req-money")) event.target.value = money(event.target.value);
      var node = event.target.closest("[data-req-row]");
      if (node && !event.target.hasAttribute("data-req-state")) sync(node, true);
    });
    popup.addEventListener("change", function (event) {
      var node = event.target.closest("[data-req-row]");
      if (node) { sync(node, !event.target.hasAttribute("data-req-state")); applicable(popup, data); }
    });
  }

  function save(task) {
    var card = {};
    var popup = window.Swal.getPopup();
    popup.querySelectorAll("[data-req-row]").forEach(function (node) {
      card[node.getAttribute("data-req-row")] = { estado: node.querySelector("[data-req-state]").value, valor: read(node) };
    });
    var body = new FormData();
    body.set("ticket_pk", task);
    body.set("ficha", JSON.stringify(card));
    var need = popup.querySelector("[data-req-need]"), exception = popup.querySelector("[data-req-exception]");
    if (need) body.set("necesidad", need.value);
    if (exception && exception.value.trim()) body.set("excepcion", exception.value.trim());
    return send("commercial_ticket_requirements_save", body).catch(function (error) { window.Swal.showValidationMessage(error.message); return false; });
  }

  function open(button) {
    if (!window.Swal) return;
    var task = button.getAttribute("data-commercial-requirements");
    var body = new FormData();
    body.set("ticket_pk", task);
    button.disabled = true;
    if (window.SCMLoader) window.SCMLoader.show({ title: "Abriendo la ficha", detail: "Buscando lo que el cliente ya dijo." });
    send("commercial_ticket_requirements", body).then(function (data) {
      if (window.SCMLoader) window.SCMLoader.hide();
      return window.Swal.fire({
        title: "Ficha del cliente", html: markup(data), width: 860, focusConfirm: false, showCancelButton: true, confirmButtonText: "Guardar ficha", cancelButtonText: "Cerrar", confirmButtonColor: "#735c00", showLoaderOnConfirm: true,
        didOpen: function (popup) { bind(popup, data); }, preConfirm: function () { return save(task); },
      });
    }).then(function (answer) {
      if (!answer.isConfirmed) return;
      if (window.SCMCommercialReloadCase) window.SCMCommercialReloadCase(task);
      // Desde Búsquedas por calificar, la lista se vuelve a pedir: la tarea pudo cambiar de grupo.
      var list = document.querySelector('[data-commercial-qualification] [data-commercial-filter-link][aria-current="true"]');
      if (list) list.click();
      window.Swal.fire({ toast: true, position: "top-end", icon: "success", title: answer.value.message, showConfirmButton: false, timer: 5000 });
    }).catch(function (error) {
      if (window.SCMLoader) window.SCMLoader.hide();
      window.Swal.fire({ icon: "error", title: "No se pudo abrir la ficha", text: error.message });
    }).finally(function () { button.disabled = false; });
  }

  document.addEventListener("click", function (event) {
    var button = event.target.closest && event.target.closest("[data-commercial-requirements]");
    if (button) open(button);
  });
})();
