(function () {
  "use strict";
  // Gestionar contacto (SCM\Commercial\Contact\ContactRestrictions): registrar o quitar una baja o una pausa de publicidad. Se abre
  // desde Llamadas, Notificaciones y Bajas y pausas con data-contact-manage="lista:id", o vacío para buscar a la persona.
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var FIELD = "mt-1 w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface font-normal";
  var LABEL = "block text-xs font-semibold text-secondary";

  function esc(text) { var node = document.createElement("span"); node.textContent = String(text == null ? "" : text); return node.innerHTML.replace(/"/g, "&quot;"); }
  function send(action, values) {
    var body = new FormData();
    body.set("action", action);
    body.set("nonce", runtime.nonce || "");
    Object.keys(values || {}).forEach(function (key) { body.set(key, values[key]); });
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta del servidor."); }).then(function (payload) {
        if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo completar la operación.");
        return payload.data || {};
      });
    });
  }
  function popup() { return window.Swal.getPopup(); }
  function invalid(error) { window.Swal.showValidationMessage(error.message); return false; }
  function options(items, empty) {
    return '<option value="">' + empty + "</option>" + Object.keys(items).map(function (key) { return '<option value="' + esc(key) + '">' + esc(items[key]) + "</option>"; }).join("");
  }
  function checks(name, items) {
    return Object.keys(items).map(function (key) { return '<label class="inline-flex items-center gap-2 text-sm text-on-surface"><input type="checkbox" name="' + name + '" value="' + esc(key) + '">' + esc(items[key]) + "</label>"; }).join("");
  }
  function done(message) {
    window.Swal.fire({ toast: true, position: "top-end", icon: "success", title: message, showConfirmButton: false, timer: 4500 });
    if (document.querySelector("[data-contact-list]")) refresh(1);
    document.dispatchEvent(new CustomEvent("scm:contact-changed"));
  }

  // ── Registrar ──────────────────────────────────────
  function current(data) {
    if (!data.restricciones.length) return "";
    return '<div class="p-3 rounded-2xl border border-surface-container"><p class="text-sm font-bold text-on-surface">Ya tiene</p>' + data.restricciones.map(function (item) {
      return '<div class="py-2 border-t border-surface-container flex items-start justify-between gap-3 text-xs text-secondary"><span><strong class="text-on-surface text-sm">' + esc(item.texto) + '</strong><span class="block">Desde el ' + esc(item.desde) + (item.hasta ? " hasta el " + esc(item.hasta) : "") + " · " + esc(item.quien) + '</span><span class="block">' + esc(item.detalle) + "</span></span>" +
        '<button type="button" class="shrink-0 px-3 py-1.5 rounded-full bg-surface-container text-on-surface font-semibold cursor-pointer" data-contact-lift="' + esc(item.id) + '" data-contact-consent="' + (item.pide_autorizacion ? "1" : "") + '" data-contact-name="' + esc(item.nombre) + '">Quitar</button></div>';
    }).join("") + "</div>";
  }
  function people(data) {
    if (!data.registros.length) return '<p class="p-3 rounded-2xl bg-surface-container-low text-sm text-secondary">No está en ninguna lista. Se guarda igual con el dato <strong class="text-on-surface">' + esc(data.dato) + "</strong>, por si aparece después.</p>";
    return '<fieldset class="p-3 rounded-2xl border border-surface-container"><legend class="text-xs font-semibold text-secondary px-1">¿Cuáles son de esta persona? *</legend>' + data.registros.map(function (item) {
      return '<label class="flex items-start gap-2 py-1.5 text-sm text-on-surface cursor-pointer"><input type="checkbox" name="registros" value="' + esc(item.ref) + '" class="mt-1" checked><span><strong>' + esc(item.nombre) + '</strong><span class="block text-xs text-secondary">' + esc(item.lista) + (item.veces > 1 ? " (" + item.veces + ")" : "") + " · " + esc(item.datos) + "</span></span></label>";
    }).join("") + '<p class="text-xs text-secondary mt-1">Si un celular lo usan dos personas, desmarca lo que no sea de quien lo pidió.</p></fieldset>';
  }
  function markup(data) {
    return '<div class="space-y-3 text-left" data-contact-form data-token="' + esc(data.token) + '" data-dato="' + esc(data.dato) + '">' + current(data) + people(data) +
      '<label class="' + LABEL + '">¿Qué pasó? *<select name="motivo" class="' + FIELD + '">' + options(Object.keys(data.motivos).reduce(function (out, key) { out[key] = data.motivos[key][0]; return out; }, {}), "Elige una opción") + "</select></label>" +
      '<p class="text-xs text-secondary" data-contact-help hidden></p>' +
      '<fieldset class="p-3 rounded-2xl border border-surface-container space-y-2" data-contact-scope hidden><legend class="text-xs font-semibold text-secondary px-1" data-contact-scope-title>¿Qué no quiere?</legend><div class="space-y-2" data-contact-all>' +
      '<label class="flex items-center gap-2 text-sm text-on-surface"><input type="radio" name="alcance" value="todo" checked>Ninguna publicidad, por ningún medio</label><label class="flex items-center gap-2 text-sm text-on-surface"><input type="radio" name="alcance" value="algunos">Solo algunos medios o mensajes</label></div>' +
      '<div class="space-y-2" data-contact-some hidden><div class="flex flex-wrap gap-x-4 gap-y-1">' + checks("canales", data.canales) + '</div><div class="flex flex-wrap gap-x-4 gap-y-1" data-contact-purposes>' + checks("finalidades", data.finalidades) + '</div><label class="' + LABEL + '" data-contact-format hidden>¿Cómo quiere la revista? *<select name="formato" class="' + FIELD + '">' + options(data.formatos, "Elige una opción") + '</select></label><p class="text-xs text-secondary" data-contact-some-help>Sin marcar un medio, vale para todos.</p></div></fieldset>' +
      '<div data-contact-proof hidden><div class="grid grid-cols-1 sm:grid-cols-2 gap-3"><label class="' + LABEL + '">¿Qué prueba quedó? *<select name="prueba" class="' + FIELD + '">' + options(data.pruebas, "Elige una opción") + '</select></label><label class="' + LABEL + '">¿Qué día autorizó? *<input type="date" name="cuando" max="' + esc(data.hoy) + '" class="' + FIELD + '" value="' + esc(data.hoy) + '"></label></div>' +
      '<label class="' + LABEL + ' mt-3">Versión del texto que aceptó<input name="texto" maxlength="40" autocomplete="off" class="' + FIELD + '" placeholder="Ej.: política de datos 2026"></label></div>' +
      '<div data-contact-received hidden><label class="' + LABEL + '">¿Qué día recibimos la solicitud? *<input type="date" name="recibida" max="' + esc(data.hoy) + '" class="' + FIELD + '" value="' + esc(data.hoy) + '"></label></div>' +
      '<div data-contact-target hidden><label class="' + LABEL + '">Escribe el celular o el correo equivocado *<input name="destino" maxlength="120" autocomplete="off" class="' + FIELD + '" value="' + esc(data.dato) + '"></label></div>' +
      '<div data-contact-until hidden><label class="' + LABEL + '">¿Hasta cuándo? *<input type="date" name="hasta" class="' + FIELD + '" value="' + esc(data.pausa) + '"></label></div>' +
      '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3"><label class="' + LABEL + '" data-contact-source>¿Cómo se supo? *<select name="fuente" class="' + FIELD + '">' + options(data.fuentes, "Elige una opción") + "</select></label>" +
      '<label class="' + LABEL + '"><span data-contact-where>Dónde quedó</span><input name="referencia" maxlength="80" autocomplete="off" class="' + FIELD + '" placeholder="Ej.: tarea 11640"></label></div>' +
      '<label class="' + LABEL + '"><span data-contact-detail>¿Qué dijo o qué pasó? *</span><textarea name="detalle" rows="2" maxlength="300" class="' + FIELD + '" placeholder="Ej.: dijo que no le escriban más por WhatsApp"></textarea></label>' +
      '<p class="text-xs text-secondary" data-contact-note>Vale desde ya en los envíos de todo el equipo. No le llega ningún mensaje a la persona.</p></div>';
  }
  function sync(form, data) {
    var reason = form.querySelector("[name=motivo]").value, info = data.motivos[reason], kind = info ? info[1] : "";
    var help = form.querySelector("[data-contact-help]");
    help.hidden = !info;
    help.textContent = info ? info[2] : "";
    var allows = kind === "permiso", magazine = reason === "esencia_si", asks = kind === "solicitud" || reason === "supresion";
    form.querySelector("[data-contact-scope]").hidden = kind !== "publicidad" && kind !== "pausa" && !allows;
    form.querySelector("[data-contact-scope-title]").textContent = magazine ? "¿Por dónde la quiere? *" : allows ? "¿Qué autorizó? *" : "¿Qué no quiere?";
    form.querySelector("[data-contact-all]").hidden = allows;
    form.querySelector("[data-contact-purposes]").style.display = magazine ? "none" : "";
    // La revista llega por WhatsApp o por correo.
    ["sms", "llamada"].forEach(function (key) { var box = form.querySelector('[name=canales][value=' + key + ']'); box.parentNode.style.display = magazine ? "none" : ""; if (magazine) box.checked = false; });
    form.querySelector("[data-contact-format]").hidden = !magazine && !(allows && form.querySelector('[name=finalidades][value=esencia]').checked);
    form.querySelector("[data-contact-some-help]").textContent = magazine ? "Marca por qué medio la quiere." : allows ? "Marca al menos un medio y un tipo de mensaje." : "Sin marcar un medio, vale para todos.";
    form.querySelector("[data-contact-proof]").hidden = !allows;
    form.querySelector("[data-contact-received]").hidden = !asks;
    form.querySelector("[data-contact-source]").style.display = allows ? "none" : "";
    form.querySelector("[data-contact-where]").textContent = allows ? "Dónde quedó la prueba *" : "Dónde quedó";
    form.querySelector("[data-contact-detail]").textContent = allows ? "Nota" : asks ? "¿Qué pidió, con sus palabras? *" : "¿Qué dijo o qué pasó? *";
    form.querySelector("[data-contact-note]").textContent = allows ? "Una baja o una pausa manda siempre sobre esta autorización. No le llega ningún mensaje a la persona." : kind === "solicitud" ? "Queda con su radicado en Solicitudes de datos. No le llega ningún mensaje a la persona." : "Vale desde ya en los envíos de todo el equipo. No le llega ningún mensaje a la persona.";
    form.querySelector("[data-contact-target]").hidden = kind !== "destino";
    form.querySelector("[data-contact-until]").hidden = kind !== "pausa";
    form.querySelector("[data-contact-some]").hidden = !allows && form.querySelector("[name=alcance]:checked").value !== "algunos";
  }
  function values(form) {
    var marked = function (name) { return JSON.stringify(Array.prototype.map.call(form.querySelectorAll('[name="' + name + '"]:checked'), function (box) { return box.value; })); };
    var out = { token: form.getAttribute("data-token"), dato: form.querySelector("[name=registros]") ? "" : form.getAttribute("data-dato"), registros: marked("registros"), canales: marked("canales"), finalidades: marked("finalidades"), alcance: form.querySelector("[name=alcance]:checked").value };
    ["motivo", "destino", "hasta", "fuente", "referencia", "detalle", "formato", "prueba", "cuando", "texto", "recibida"].forEach(function (name) { out[name] = form.querySelector("[name=" + name + "]").value.trim(); });
    return out;
  }
  function register(data) {
    return window.Swal.fire({
      title: "Gestionar contacto", html: markup(data), width: 640, focusConfirm: false, showCancelButton: true, confirmButtonText: "Guardar", cancelButtonText: "Cerrar", confirmButtonColor: "#735c00", showLoaderOnConfirm: true,
      didOpen: function (box) {
        var form = box.querySelector("[data-contact-form]");
        box.addEventListener("input", function () { window.Swal.resetValidationMessage(); sync(form, data); });
        sync(form, data);
      },
      preConfirm: function () { return send("commercial_contact_save", values(popup().querySelector("[data-contact-form]"))).catch(invalid); },
    }).then(function (answer) { if (answer.isConfirmed) done(answer.value.message); });
  }
  function search() {
    return window.Swal.fire({
      title: "¿De quién se trata?", input: "text", inputLabel: "Celular, correo o documento completo", inputAttributes: { maxlength: "120", autocomplete: "off" }, showCancelButton: true, confirmButtonText: "Buscar", cancelButtonText: "Cancelar", confirmButtonColor: "#735c00", showLoaderOnConfirm: true,
      preConfirm: function (value) { return send("commercial_contact_lookup", { q: value }).catch(invalid); },
    }).then(function (answer) { if (answer.isConfirmed) return register(answer.value); });
  }
  function open(button) {
    if (!window.Swal) return;
    var ref = button.getAttribute("data-contact-manage");
    if (!ref) { search(); return; }
    button.disabled = true;
    send("commercial_contact_lookup", { ref: ref }).then(register).catch(function (error) {
      window.Swal.fire({ icon: "error", title: "No se pudo abrir", text: error.message });
    }).finally(function () { button.disabled = false; });
  }

  // ── Quitar ─────────────────────────────────────────
  function lift(button) {
    var consent = button.getAttribute("data-contact-consent") === "1";
    var sources = { llamada: "En una llamada", whatsapp: "Por WhatsApp", correo: "Por correo", oficina: "En persona", tarea: "En una tarea", escrito: "En un escrito firmado" };
    window.Swal.fire({
      title: "Quitar la restricción", width: 560, focusConfirm: false, showCancelButton: true, confirmButtonText: "Quitar", cancelButtonText: "Cancelar", confirmButtonColor: "#735c00", showLoaderOnConfirm: true,
      html: '<div class="space-y-3 text-left" data-contact-lift-form><p class="text-sm text-secondary">' + esc(button.getAttribute("data-contact-name") || "Esta persona") + (consent ? " dijo que no. Solo se quita si después volvió a autorizarlo." : " vuelve a quedar disponible si no tiene otra restricción.") + "</p>" +
        '<label class="' + LABEL + '">¿Cómo se supo? *<select name="fuente" class="' + FIELD + '">' + options(sources, "Elige una opción") + "</select></label>" +
        '<label class="' + LABEL + '">Dónde quedó la prueba' + (consent ? " *" : "") + '<input name="referencia" maxlength="80" autocomplete="off" class="' + FIELD + '" placeholder="Ej.: tarea 11640"></label>' +
        '<label class="' + LABEL + '">¿Por qué se quita? *<textarea name="detalle" rows="2" maxlength="300" class="' + FIELD + '"></textarea></label>' +
        (consent ? '<label class="flex items-start gap-2 text-sm text-on-surface"><input type="checkbox" name="autoriza" value="1" class="mt-1">La persona volvió a autorizar que le escribamos.</label>' : "") + "</div>",
      didOpen: function (box) { box.addEventListener("input", function () { window.Swal.resetValidationMessage(); }); },
      preConfirm: function () {
        var form = popup().querySelector("[data-contact-lift-form]"), yes = form.querySelector("[name=autoriza]");
        return send("commercial_contact_lift", { id: button.getAttribute("data-contact-lift"), fuente: form.querySelector("[name=fuente]").value, referencia: form.querySelector("[name=referencia]").value, detalle: form.querySelector("[name=detalle]").value, autoriza: yes && yes.checked ? "1" : "" }).catch(invalid);
      },
    }).then(function (answer) { if (answer.isConfirmed) done(answer.value.message); });
  }

  // ── Autorizaciones y solicitudes de datos ──────────
  function ask(title, html, action, fixed, confirm) {
    window.Swal.fire({
      title: title, html: '<div class="space-y-3 text-left" data-contact-ask>' + html + "</div>", width: 560, focusConfirm: false, showCancelButton: true, confirmButtonText: confirm, cancelButtonText: "Cancelar", confirmButtonColor: "#735c00", showLoaderOnConfirm: true,
      didOpen: function (box) { box.addEventListener("input", function () { window.Swal.resetValidationMessage(); }); },
      preConfirm: function () {
        var out = Object.assign({}, fixed);
        popup().querySelectorAll("[data-contact-ask] [name]").forEach(function (field) { out[field.name] = field.type === "checkbox" ? (field.checked ? "1" : "") : field.value.trim(); });
        return send(action, out).catch(invalid);
      },
    }).then(function (answer) { if (answer.isConfirmed) done(answer.value.message); });
  }
  function voidPermission(button) {
    ask("Anular la autorización", '<p class="text-sm text-secondary">Solo si se registró mal. Si la persona se arrepintió, registra que retira su autorización.</p><label class="' + LABEL + '">¿Por qué se anula? *<textarea name="detalle" rows="2" maxlength="300" class="' + FIELD + '"></textarea></label>', "commercial_contact_void", { id: button.getAttribute("data-contact-void") }, "Anular");
  }
  function answerRequest(button) {
    ask("Responder " + button.getAttribute("data-contact-name"), '<label class="' + LABEL + '">¿Qué se decidió? *<select name="decision" class="' + FIELD + '">' + options({ procede: "Se hizo lo que pidió", parcial: "Se hizo una parte", no_procede: "No procede" }, "Elige una opción") + '</select></label><label class="' + LABEL + '">¿Qué se le respondió? *<textarea name="respuesta" rows="3" maxlength="300" class="' + FIELD + '" placeholder="Si no se hizo todo, explica por qué"></textarea></label>' +
      '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3"><label class="' + LABEL + '">¿Por dónde? *<select name="medio" class="' + FIELD + '">' + options({ correo: "Por correo", whatsapp: "Por WhatsApp", escrito: "En un escrito firmado", oficina: "En persona", llamada: "En una llamada" }, "Elige una opción") + '</select></label><label class="' + LABEL + '">Dónde quedó la prueba *<input name="referencia" maxlength="80" autocomplete="off" class="' + FIELD + '"></label></div><p class="text-xs text-secondary">El panel no le escribe a la persona ni borra sus datos: aquí queda lo que ya se hizo.</p>', "commercial_data_request_save", { op: "responder", id: button.getAttribute("data-request-answer") }, "Guardar respuesta");
  }
  function extendRequest(button) {
    ask("Prórroga de " + button.getAttribute("data-contact-name"), '<label class="' + LABEL + '">Motivo de la demora *<textarea name="motivo" rows="2" maxlength="300" class="' + FIELD + '"></textarea></label><label class="flex items-start gap-2 text-sm text-on-surface"><input type="checkbox" name="informada" value="1" class="mt-1">Ya le informamos a la persona el motivo y la nueva fecha.</label><p class="text-xs text-secondary">La ley permite una sola prórroga.</p>', "commercial_data_request_save", { op: "prorroga", id: button.getAttribute("data-request-extend") }, "Guardar prórroga");
  }

  // ── Lista ──────────────────────────────────────────
  function refresh(page) {
    var holder = document.querySelector("[data-contact-list]"), form = document.querySelector("[data-contact-filters]");
    if (!holder || !form) return;
    var filters = { bj_pag: String(page || 1) };
    ["bj_estado", "bj_q", "bj_motivo"].forEach(function (name) { filters[name] = form.elements[name].value; });
    holder.setAttribute("aria-busy", "true");
    send("commercial_contact_list", filters).then(function (result) { holder.innerHTML = result.html || ""; }).catch(function (error) {
      window.Swal.fire({ toast: true, position: "top-end", icon: "error", title: error.message, showConfirmButton: false, timer: 4500 });
    }).finally(function () { holder.removeAttribute("aria-busy"); });
  }

  document.addEventListener("click", function (event) {
    var target = event.target.closest && event.target.closest("[data-contact-manage],[data-contact-lift],[data-contact-void],[data-request-answer],[data-request-extend],[data-contact-state],[data-contact-page-to],[data-contact-clear]");
    if (!target) return;
    if (target.hasAttribute("data-contact-manage")) return open(target);
    if (target.hasAttribute("data-contact-lift")) return lift(target);
    if (target.hasAttribute("data-contact-void")) return voidPermission(target);
    if (target.hasAttribute("data-request-answer")) return answerRequest(target);
    if (target.hasAttribute("data-request-extend")) return extendRequest(target);
    var form = document.querySelector("[data-contact-filters]");
    if (target.hasAttribute("data-contact-page-to")) return refresh(parseInt(target.getAttribute("data-contact-page-to"), 10));
    if (target.hasAttribute("data-contact-state")) form.elements.bj_estado.value = target.getAttribute("data-contact-state");
    else { form.elements.bj_q.value = ""; form.elements.bj_motivo.value = ""; }
    refresh(1);
  });
  document.addEventListener("submit", function (event) {
    if (event.target instanceof HTMLFormElement && event.target.matches("[data-contact-filters]")) { event.preventDefault(); refresh(1); }
  });
})();
