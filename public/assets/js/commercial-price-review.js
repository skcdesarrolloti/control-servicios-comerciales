/**
 * Revisión del valor por m² (CommercialPriceReview):
 *  - Publicar inmueble: el recuadro "Revisión del valor por m²" de la sección Precios se recalcula al cambiar el precio,
 *    el área, el tipo, el barrio o la propiedad horizontal (commercial_property_price_check). Solo muestra el valor por m²
 *    y la variación (el promedio y las muestras son de gerencia). Solo informa: el servidor
 *    vuelve a revisar al publicar y, si se sale del rango sin autorización, no publica.
 *  - Inmuebles › Precios atípicos: autorizar, enviar a actualizar o citar al consultor/a abre un popup con el comentario
 *    (y la fecha de la reunión) y lo envía (commercial_price_review_resolve). Delegado: sirve con el listado recargado.
 *  - Excepciones de precio (PriceExceptions, en prueba): el recuadro dice cómo se calcula y lleva al dato, y «Pedir la revisión»
 *    abre el popup donde quien publica explica el precio y sube el soporte (commercial_price_exception_request).
 */
(function () {
  "use strict";
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var FIELDS = ["tipo_oferta", "tipo_inmueble", "barrio", "area_construida", "area_privada", "area_terreno", "precio_venta", "precio_arriendo"];
  // Solo para el resumen de características del paso Revisión de precio.
  var EXTRA = ["estrato", "habitaciones", "banos", "tiene_parqueadero", "antiguedad_inmueble"];
  var money = new Intl.NumberFormat("es-CO", { style: "currency", currency: "COP", maximumFractionDigits: 0 });

  function esc(value) {
    return String(value == null ? "" : value).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; });
  }

  function percent(value) {
    var n = Number(value) || 0;
    return (n > 0 ? "+" : n < 0 ? "−" : "") + Math.abs(n).toLocaleString("es-CO", { maximumFractionDigits: 1 }) + " %";
  }

  async function post(values) {
    var data = new FormData();
    Object.keys(values).forEach(function (name) {
      var value = values[name];
      if (Array.isArray(value)) value.forEach(function (item) { data.append(name + "[]", item); });
      else data.set(name, value);
    });
    data.set("nonce", runtime.nonce || "");
    var response = await fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: data, credentials: "same-origin" });
    var payload;
    try { payload = await response.json(); } catch (_error) { throw new Error("No se pudo procesar la respuesta. Intenta de nuevo."); }
    if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo completar la acción.");
    return payload.data || {};
  }

  // ---- Publicar: revisión en vivo -------------------------------------------------------------------------------------

  function formValues(form) {
    var code = form.querySelector('[name="codigo_operacion"]');
    var operation = form.querySelector("[data-property-operation]"), task = form.querySelector('[name="ticket_pk"]');
    var editing = operation && operation.value === "editar", updating = operation && operation.value === "actualizar";
    var values = { action: "commercial_property_price_check", operacion: editing ? "editar" : updating ? "actualizar" : "publicar", codigo_operacion: code ? code.value : "", ticket_pk: editing && task ? task.value : "0" };
    FIELDS.concat(EXTRA).forEach(function (name) {
      var field = form.querySelector('[name="' + name + '"]');
      if (field && field.tagName === "SELECT" && field.selectedIndex > 0) values[name] = field.options[field.selectedIndex].text.trim();
      else if (field) values[name] = field.value;
    });
    // tipo_inmueble, tipo_oferta y barrio van con su valor (el servidor los traduce), no con el texto.
    ["tipo_oferta", "tipo_inmueble", "barrio"].forEach(function (name) { var field = form.querySelector('[name="' + name + '"]'); if (field) values[name] = field.value; });
    var regime = form.querySelector('[name="pertenece_regimen[]"]') || form.querySelector('[name="pertenece_regimen"]');
    if (regime) values.pertenece_regimen = Array.prototype.filter.call(regime.options || [], function (option) { return option.selected; }).map(function (option) { return option.value; });
    // Amoblado: se compara solo con inmuebles iguales (amoblados con amoblados).
    var furnished = form.querySelector('[name="amoblado[]"]') || form.querySelector('[name="amoblado"]');
    if (furnished) values.amoblado = furnished.multiple ? Array.prototype.filter.call(furnished.options, function (option) { return option.selected; }).map(function (option) { return option.value; }) : furnished.value;
    return values;
  }

  // Cómo sale el número y a dónde ir a corregirlo. Dice con cuántos inmuebles se comparó, nunca cuáles.
  function explain(check, mode) {
    var area = Number(check.area).toLocaleString("es-CO", { maximumFractionDigits: 2 }) + " m²";
    var text = money.format(mode.precio) + " ÷ " + area + " (" + String(check.area_label).toLowerCase() + ") = " + money.format(mode.m2) + " por m².";
    var base = mode.ruta ? "<b>Sin base suficiente en el barrio.</b> Se comparó con " + esc(mode.parecidos) + " de " + esc(mode.scope) + ": solo orienta."
      : "Se comparó con el promedio de " + esc(mode.parecidos) + (Number(mode.parecidos) === 1 ? " inmueble parecido" : " inmuebles parecidos") + " en " + esc(mode.scope) + ".";
    return '<p class="csg-help" data-price-check-how>' + esc(text) + " " + base + "</p>";
  }
  function goButtons(check) {
    var area = check.rph ? "area_privada" : /terreno/i.test(check.area_label) ? "area_terreno" : "area_construida";
    var list = [[area, "Ir al área"]].concat((check.modes || []).filter(function (mode) { return mode.atypical; }).map(function (mode) { return ["precio_" + mode.modo.toLowerCase(), "Ir al precio de " + mode.modo.toLowerCase()]; }), [["barrio", "Ir a la ubicación"]]);
    return '<div class="cpe-price-check-go">' + list.map(function (item) { return '<button type="button" class="csg-secondary" data-price-go="' + esc(item[0]) + '">' + esc(item[1]) + "</button>"; }).join("") + "</div>";
  }

  function renderCheck(box, check) {
    var body = box.querySelector("[data-price-check-body]");
    if (!check.checked) {
      box.dataset.state = "none";
      body.innerHTML = '<p class="csg-help">' + esc(check.reason || "No hay con qué comparar todavía.") + "</p>";
      return;
    }
    var form = box.closest("form"), operation = form && form.querySelector("[data-property-operation]"), updating = operation && operation.value === "actualizar";
    box.dataset.state = check.atypical ? "atypical" : "ok";
    var limit = Number(check.limit) || 0;
    var status = check.atypical
      ? '<p class="cpe-price-check-status"><span class="material-symbols-outlined" aria-hidden="true">error</span><span><b>Fuera del rango (máximo ±' + esc(limit.toLocaleString("es-CO")) + " %).</b> Si publicas así, el inmueble no se publica y pasa a revisión de gerencia (Inmuebles › Precios atípicos). Revisa el precio y el área" + (check.rph ? " privada" : "") + " antes de publicar.</span></p>"
      : '<p class="cpe-price-check-status"><span class="material-symbols-outlined" aria-hidden="true">check_circle</span><span>Dentro del rango del mercado (máximo ±' + esc(limit.toLocaleString("es-CO")) + " %).</span></p>";
    if (check.explica && check.atypical) status = '<p class="cpe-price-check-status"><span class="material-symbols-outlined" aria-hidden="true">error</span><span><b>Fuera del rango (máximo ±' + esc(limit.toLocaleString("es-CO")) + " %).</b> Revisa el área: si registras 50 m² en vez de 100 m², el valor por m² se duplica. Si el precio es real, " + (updating ? "al guardar" : "al publicar") + " podrás pedir la revisión con su soporte.</span></p>" + goButtons(check);
    var modes = (check.modes || []).map(function (mode) {
      if (!mode.enough) return '<div class="cpe-price-check-mode"><strong>' + esc(mode.modo) + "</strong>Sin muestras suficientes para comparar.</div>";
      return '<div class="cpe-price-check-mode"><strong>' + esc(mode.modo) + ": " + esc(money.format(mode.precio)) + "</strong>" +
        "Valor m² del inmueble: <b>" + esc(money.format(mode.m2)) + "</b><br>" +
        "Valor m² del sector: <b>" + esc(money.format(mode.sector)) + "</b> <small>(" + esc(mode.scope) + ")</small><br>" +
        'Variación: <span class="' + (mode.atypical ? "is-out" : "is-in") + '">' + esc(percent(mode.variation)) + "</span>" + (check.explica ? explain(check, mode) : "") + "</div>";
    }).join("");
    var features = (check.features || []).map(function (row) { return "<div><span>" + esc(row.label) + "</span><strong>" + esc(row.value) + "</strong></div>"; }).join("");
    body.innerHTML = status + (features ? '<div class="cpe-price-check-features" aria-label="Características del inmueble">' + features + "</div>" : "") + '<p class="csg-help">' + esc(check.area_label) + ": " + esc(Number(check.area).toLocaleString("es-CO", { maximumFractionDigits: 2 })) + " m²" + (check.rph ? " (propiedad horizontal)" : "") + "</p>" + '<div class="cpe-price-check-modes">' + modes + "</div>";
  }

  function refreshCheck(box) {
    var form = box.closest("form");
    if (!form) return;
    clearTimeout(box._timer);
    box._timer = setTimeout(function () {
      var serial = (box._serial || 0) + 1;
      box._serial = serial;
      post(formValues(form)).then(function (check) {
        if (box._serial === serial) renderCheck(box, check);
      }).catch(function (error) {
        if (box._serial !== serial) return;
        box.dataset.state = "none";
        box.querySelector("[data-price-check-body]").innerHTML = '<p class="csg-help">' + esc(error.message) + "</p>";
      });
    }, 500);
  }

  function watchedField(target) {
    if (!target || !target.name) return false;
    var name = target.name.replace(/\[\]$/, "");
    return name === "pertenece_regimen" || name === "amoblado" || FIELDS.indexOf(name) >= 0 || EXTRA.indexOf(name) >= 0;
  }

  ["input", "change"].forEach(function (type) {
    document.addEventListener(type, function (event) {
      if (!watchedField(event.target)) return;
      var form = event.target.closest && event.target.closest("[data-property-entry-form]");
      var box = form && form.querySelector("[data-price-check]");
      if (box) refreshCheck(box);
    }, true);
  });

  // El formulario llega por AJAX: la primera revisión sale cuando aparece el recuadro.
  function scan(root) {
    (root.querySelectorAll ? root.querySelectorAll("[data-price-check]:not([data-price-check-ready])") : []).forEach(function (box) {
      box.setAttribute("data-price-check-ready", "1");
      refreshCheck(box);
    });
    // El enlace del aviso abre una revisión puntual (pa_id): se lleva a la vista.
    var selected = root.querySelector ? root.querySelector("[data-price-review-selected]:not([data-price-review-shown])") : null;
    if (selected) { selected.setAttribute("data-price-review-shown", "1"); selected.scrollIntoView({ block: "start", behavior: "smooth" }); }
  }
  new MutationObserver(function (mutations) {
    mutations.forEach(function (mutation) { mutation.addedNodes.forEach(function (node) { if (node.nodeType === 1) scan(node); }); });
  }).observe(document.body, { childList: true, subtree: true });
  scan(document);

  // ---- Precios atípicos: decisión -------------------------------------------------------------------------------------

  var TEXTS = {
    autorizar: { title: "Autorizar la publicación", icon: "verified", comment: "¿Por qué se autoriza este precio? *", placeholder: "Por ejemplo: tiene vista al mar y remodelación completa; el propietario no baja el precio.", help: "El inmueble se publica enseguida con este precio y esta área, y salen los avisos de publicación (propietario, consultor/a y Notificaciones internas). Si le falta algo para publicarse, queda autorizado y le avisamos al consultor/a.", submit: "Autorizar y publicar" },
    actualizar: { title: "Enviar a actualizar", icon: "edit_note", comment: "¿Qué debe actualizar el consultor/a? *", placeholder: "Por ejemplo: el área privada parece mal escrita; confirma con el certificado de tradición. O ajusta el canon con el propietario.", help: "El inmueble sigue sin publicar hasta que corrijan el precio o el área y vuelva a quedar dentro del rango.", submit: "Enviar a actualizar" },
    muestra: { title: "Enviar la muestra a actualizar", icon: "edit_note", comment: "¿Qué debe revisar el consultor/a de este inmueble? *", placeholder: "Por ejemplo: el canon está muy por encima del sector; confirma el precio con el propietario y el área privada.", help: "Este inmueble es una de las muestras del sector y su valor por m² no cuadra. Le avisamos a su consultor/a para que revise el precio o el área con el propietario y lo actualice.", note: "Le llega al consultor/a de ese inmueble por correo y WhatsApp (copia a los marcados en Notificaciones internas) y queda en el historial de la revisión.", submit: "Enviar a actualizar" },
    reunion: { title: "Citar al consultor/a", icon: "groups", comment: "¿Qué se va a revisar en la reunión? *", placeholder: "Por ejemplo: revisar con el avalúo y las muestras del barrio antes de hablar con el propietario.", help: "La revisión sigue pendiente: después de la reunión, autoriza o envía a actualizar.", submit: "Citar" },
  };
  var current = { id: 0, decision: "", sample: "" };

  // Excepciones de precio: por cada precio fuera del rango, la razón y cómo cambia el precio; y un soporte.
  function askException(button) {
    var modes = [];
    try { modes = JSON.parse(button.getAttribute("data-price-exception-modes") || "[]"); } catch (_error) {}
    var id = button.getAttribute("data-price-exception"), input = "w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary transition-all";
    var dialog = document.createElement("dialog");
    dialog.className = "rounded-3xl p-0 w-[min(560px,92vw)] border border-surface-container shadow-xl backdrop:bg-inverse-surface/40";
    dialog.setAttribute("data-price-exception-dialog", ""); dialog.setAttribute("aria-label", "Pedir la revisión del precio");
    dialog.innerHTML = '<form method="dialog" class="p-6 space-y-4" novalidate><div class="flex items-start gap-3"><div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined" aria-hidden="true">fact_check</span></div><div><h2 class="text-base font-bold text-on-surface">Pedir la revisión del precio</h2><p class="text-xs text-secondary">Revisión #' + esc(id) + (button.getAttribute("data-price-exception-label") ? " · " + esc(button.getAttribute("data-price-exception-label")) : "") + '</p></div></div><p class="text-xs text-secondary">Solo si el precio es real. Si hay un error en el precio o en el área, corrígelo. Lo aprueba otra persona, no quien lo pide.</p>' +
      modes.map(function (mode) {
        return '<fieldset class="rounded-2xl border border-outline-variant/40 p-4 space-y-3"><legend class="px-1 text-xs font-bold text-on-surface">' + esc(mode.modo) + ": " + esc(mode.variacion) + (mode.sentido === "mas" ? " por encima" : " por debajo") + ' del sector</legend><label class="block text-xs font-bold text-on-surface">¿Por qué? *<select name="categoria_' + esc(mode.clave) + '" class="mt-1.5 ' + input + '"><option value="">Selecciona</option>' +
          (mode.razones || []).map(function (reason) { return '<option value="' + esc(reason.clave) + '" data-example="' + esc(reason.ejemplo) + '">' + esc(reason.nombre) + "</option>"; }).join("") + '</select></label><label class="block text-xs font-bold text-on-surface">Explica qué tiene y cómo cambia el precio *<textarea name="explicacion_' + esc(mode.clave) + '" rows="3" maxlength="1000" class="mt-1.5 ' + input + '"></textarea></label></fieldset>';
      }).join("") +
      '<label class="block text-xs font-bold text-on-surface">Soporte *<input type="file" name="soporte" accept="application/pdf,image/jpeg,image/png" class="mt-1.5 ' + input + '"><span class="block mt-1 font-normal text-secondary">Avalúo, fotos, mensaje del propietario u otro documento que lo demuestre. PDF, JPG o PNG.</span></label><p class="text-xs text-error" role="alert" data-price-exception-error hidden></p><div class="flex justify-end gap-2"><button type="button" data-price-review-cancel class="px-4 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold border border-outline-variant/30 cursor-pointer">Cancelar</button><button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold cursor-pointer"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">send</span>Pedir la revisión</button></div></form>';
    document.body.append(dialog);
    dialog.addEventListener("close", function () { dialog.remove(); });
    var form = dialog.querySelector("form"), error = dialog.querySelector("[data-price-exception-error]");
    form.addEventListener("change", function (event) {
      error.hidden = true;
      if (!/^categoria_/.test(event.target.name || "")) return;
      var option = event.target.selectedOptions[0]; form.elements.namedItem(event.target.name.replace("categoria_", "explicacion_")).placeholder = option && option.dataset.example || "";
    });
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      var values = { action: "commercial_price_exception_request", id: id }, file = form.elements.namedItem("soporte").files[0], missing = "";
      modes.forEach(function (mode) {
        values["categoria_" + mode.clave] = form.elements.namedItem("categoria_" + mode.clave).value; values["explicacion_" + mode.clave] = form.elements.namedItem("explicacion_" + mode.clave).value.trim();
        if (!missing && !values["categoria_" + mode.clave]) missing = "Elige la razón del precio de " + mode.clave + ".";
        if (!missing && values["explicacion_" + mode.clave].length < 20) missing = "Explica con más detalle el precio de " + mode.clave + ": qué tiene y cómo cambia el precio.";
      });
      if (!missing && !file) missing = "Sube el soporte.";
      if (missing) { error.textContent = missing; error.hidden = false; return; }
      values.soporte = file; error.hidden = true;
      var submit = form.querySelector('[type="submit"]'); submit.disabled = true;
      var job = function () { return post(values); };
      (window.SCMLoader ? window.SCMLoader.run({ title: "Pidiendo la revisión", detail: "Subimos el soporte y le avisamos a gerencia.", icon: "pdf" }, job) : job()).then(function (data) {
        dialog.close();
        var blocked = button.closest(".cpe-price-blocked");
        if (blocked) {
          var done = document.createElement("p"); done.className = "cpe-price-blocked-note"; done.setAttribute("role", "status"); done.textContent = data.message;
          blocked.querySelector(".cpe-price-blocked-head").after(done); button.remove();
          done.scrollIntoView({ block: "nearest" });
          return;
        }
        var root = document.querySelector("[data-commercial-price-reviews]"), pill = root && root.querySelector('[data-price-review-state="pendiente"]');
        if (pill) pill.click(); else window.location.reload();
      }).catch(function (problem) { error.textContent = problem.message; error.hidden = false; }).finally(function () { submit.disabled = false; });
    });
    dialog.showModal();
    var first = form.querySelector("select"); if (first) first.focus();
  }
  var NOTE = "Le llega al consultor/a y a quien intentó publicarlo por correo y WhatsApp, y queda en el historial de la revisión.";

  document.addEventListener("click", function (event) {
    var ask = event.target.closest && event.target.closest("[data-price-exception]");
    if (ask) { askException(ask); return; }
    var go = event.target.closest && event.target.closest("[data-price-go]");
    if (go) { if (window.SCMPropertyGoTo) window.SCMPropertyGoTo(go.closest("[data-commercial-property-entry]"), go.dataset.priceGo); return; }
    var button = event.target.closest && event.target.closest("[data-price-review-decision]");
    if (button) {
      var root = button.closest("[data-commercial-price-reviews]");
      var dialog = root && root.querySelector("[data-price-review-dialog]");
      if (!dialog) return;
      current = { id: Number(button.getAttribute("data-review-id")) || 0, decision: button.getAttribute("data-price-review-decision"), sample: button.getAttribute("data-review-sample") || "" };
      var text = TEXTS[current.decision];
      var form = dialog.querySelector("[data-price-review-form]");
      form.reset();
      form.elements.namedItem("decision").value = current.decision;
      dialog.querySelector("[data-price-review-title]").textContent = text.title;
      dialog.querySelector("[data-price-review-icon]").textContent = text.icon;
      dialog.querySelector("[data-price-review-label]").textContent = "Revisión #" + current.id + " · " + (button.getAttribute("data-review-label") || "");
      dialog.querySelector("[data-price-review-help]").textContent = text.help;
      dialog.querySelector("[data-price-review-comment-label]").textContent = text.comment;
      dialog.querySelector("[data-price-review-submit]").textContent = text.submit;
      form.elements.namedItem("comentario").placeholder = text.placeholder;
      var meeting = dialog.querySelector("[data-price-review-meeting]");
      // La fecha solo para citar al consultor/a (con style: la clase del campo no deja que hidden lo oculte).
      meeting.style.display = current.decision === "reunion" ? "block" : "none";
      // Excepciones de precio: lo autorizado vale hasta una fecha.
      current.until = button.hasAttribute("data-review-until") && current.decision === "autorizar";
      var until = dialog.querySelector("[data-price-review-until]"); until.style.display = current.until ? "block" : "none";
      if (current.decision === "autorizar" && button.hasAttribute("data-review-updating")) {
        dialog.querySelector("[data-price-review-title]").textContent = "Autorizar el precio nuevo"; dialog.querySelector("[data-price-review-submit]").textContent = "Autorizar";
        dialog.querySelector("[data-price-review-help]").textContent = "El inmueble sigue público con los datos de antes. Al autorizar, el consultor/a puede guardar la actualización con este precio y esta área.";
      }
      var note = dialog.querySelector("[data-price-review-note]");
      if (note) note.textContent = text.note || NOTE;
      form.elements.namedItem("reunion").required = current.decision === "reunion";
      dialog.querySelector("[data-price-review-error]").hidden = true;
      dialog.showModal();
      (current.decision === "reunion" ? form.elements.namedItem("reunion") : form.elements.namedItem("comentario")).focus();
      return;
    }
    // Recalcular con los datos y las muestras de hoy; el listado se abre en el estado en que quedó, con la revisión.
    var recalc = event.target.closest && event.target.closest("[data-price-review-recalculate]");
    if (recalc) {
      if (recalc.disabled) return;
      recalc.disabled = true;
      var reviews = recalc.closest("[data-commercial-price-reviews]");
      var job = function () { return post({ action: "commercial_price_review_recalculate", id: recalc.getAttribute("data-review-id") }); };
      var running = window.SCMLoader ? window.SCMLoader.run({ title: "Recalculando la revisión", detail: "Comparamos con los datos actuales del inmueble y las muestras de hoy.", icon: "refresh" }, job) : job();
      Promise.resolve(running).then(function (data) {
        var pill = reviews && reviews.querySelector('[data-price-review-state="' + (data && data.estado || "") + '"]');
        if (pill) pill.click(); else window.location.reload();
      }).catch(function (err) { if (window.SCMLoader) window.SCMLoader.fail(err.message); else window.alert(err.message); }).finally(function () { recalc.disabled = false; });
      return;
    }
    var cancel = event.target.closest && event.target.closest("[data-price-review-cancel]");
    if (cancel) { var open = cancel.closest("dialog"); if (open) open.close(); }
  });

  document.addEventListener("submit", function (event) {
    var form = event.target.closest && event.target.closest("[data-price-review-form]");
    if (!form) return;
    event.preventDefault();
    var dialog = form.closest("dialog");
    var error = dialog.querySelector("[data-price-review-error]");
    var comment = String(form.elements.namedItem("comentario").value || "").trim();
    var meeting = String(form.elements.namedItem("reunion").value || "");
    if (current.decision === "reunion" && !meeting) { error.textContent = "Elige la fecha y la hora de la reunión."; error.hidden = false; return; }
    var until = String(form.elements.namedItem("vigencia").value || "");
    if (current.until && !until) { error.textContent = "Elige hasta cuándo vale."; error.hidden = false; return; }
    if (comment.length < 3) { error.textContent = "Escribe el comentario: le llega al consultor/a."; error.hidden = false; return; }
    var submit = form.querySelector('[type="submit"]');
    submit.disabled = true;
    var work = current.decision === "muestra"
      ? function () { return post({ action: "commercial_price_review_sample", id: String(current.id), muestra: current.sample, comentario: comment }); }
      : function () { return post({ action: "commercial_price_review_resolve", id: String(current.id), decision: current.decision, comentario: comment, reunion: meeting, vigencia: current.until ? until : "" }); };
    var run = window.SCMLoader ? window.SCMLoader.run({ title: TEXTS[current.decision].title, detail: "Guardamos la decisión y le avisamos al consultor/a.", icon: "pdf" }, work) : work();
    Promise.resolve(run).then(function () {
      dialog.close();
      var root = dialog.closest("[data-commercial-price-reviews]");
      var active = root && root.querySelector('[data-commercial-filter-link][aria-current="true"]');
      if (active) active.click(); else window.location.reload();
    }).catch(function (err) {
      error.textContent = err.message;
      error.hidden = false;
    }).finally(function () { submit.disabled = false; });
  });
})();
