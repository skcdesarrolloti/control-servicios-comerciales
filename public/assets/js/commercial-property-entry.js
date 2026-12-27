(function () {
  "use strict";
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  function control(form, name) { return form.elements.namedItem(name) || form.elements.namedItem(name + "[]"); }
  function value(node) { return node && node.multiple ? Array.from(node.selectedOptions, function (option) { return option.value; }) : (node ? node.value : ""); }
  // Precios con separador de miles (18.000.000) mientras se escriben; el servidor guarda solo los dígitos.
  function money(text) {
    var parts = String(text || "").replace(/[^\d,]/g, "").split(","), whole = parts[0].replace(/^0+(?=\d)/, "");
    return whole.replace(/\B(?=(\d{3})+(?!\d))/g, ".") + (parts.length > 1 ? "," + parts.slice(1).join("").slice(0, 2) : "");
  }
  function formatMoney(node) {
    var raw = String(node.value || ""), focused = document.activeElement === node;
    // Un valor puesto por la IA o un borrador anterior (1500000.5) trae el decimal con punto; al escribir, el punto es de miles.
    if (!focused && /^\d+\.\d{1,2}$/.test(raw)) raw = raw.replace(".", ",");
    var formatted = money(raw);
    if (formatted === node.value) return;
    var caret = focused ? node.selectionStart : 0;
    var digitsBefore = raw.slice(0, caret).replace(/[^\d,]/g, "").length;
    node.value = formatted;
    if (!focused) return;
    var position = 0, seen = 0;
    while (position < formatted.length && seen < digitsBefore) { if (/[\d,]/.test(formatted[position])) seen++; position++; }
    node.setSelectionRange(position, position);
  }
  function matches(groups, data) {
    return groups.some(function (clauses) {
      return clauses.every(function (clause) {
        var actual = [].concat(data[clause.field] || "").map(String);
        var expected = String(clause.value || "").split(",").map(function (item) { return item.trim(); });
        var included = actual.some(function (item) { return expected.indexOf(item) !== -1; });
        return ["not_one_of", "not_equal"].indexOf(clause.operator) !== -1 ? !included : included;
      });
    });
  }
  function collect(form, definition) {
    var data = { modo_ingreso: value(control(form, "modo_ingreso")) };
    definition.fields.forEach(function (field) { data[field.name] = value(control(form, field.name)); });
    Object.keys(definition.derived).forEach(function (name) {
      data[name] = "";
      definition.derived[name].some(function (group) { if (!matches(group.when, data)) return false; data[name] = group.value; return true; });
    });
    data.edad_inmueble = data.ano_construccion ? new Date().getFullYear() - Number(data.ano_construccion) : "";
    return data;
  }
  function step(root, index) {
    var previous = root._step;
    var last = root.querySelectorAll("[data-entry-panel]").length - 1;
    root._step = Math.max(0, Math.min(last, Number(index)));
    root.querySelectorAll("[data-entry-panel]").forEach(function (panel) { panel.hidden = Number(panel.dataset.entryPanel) !== root._step; });
    root.querySelectorAll("[data-entry-tab]").forEach(function (button) { button.setAttribute("aria-current", Number(button.dataset.entryTab) === root._step ? "step" : "false"); });
    root.querySelector("[data-entry-prev]").hidden = root._step === 0;
    root.querySelector("[data-entry-next]").hidden = root._step === last;
    root.querySelector("[data-property-submit]").hidden = root._step !== last;
    root.querySelector("[data-entry-progress]").textContent = ["Datos del inmueble","Detalles y condiciones","Ubicación del inmueble","Características seleccionables","Título y descripción","Fotos, galería y video","Revisión del precio por m²"][root._step] || "";
    if (previous !== root._step) root.closest(".commercial-entry-shell").scrollTop = 0;
    // Al mostrarse la pestaña, sus textos largos toman su alto (oculta, el alto no se puede medir).
    root.querySelectorAll('[data-entry-panel="' + root._step + '"] textarea').forEach(autosize);
  }
  // Título y Fotos (pestañas 5 y 6) se abren cuando Datos, Detalles, Ubicación y Características están completas.
  var LOCKED_FROM = 4;
  function pendingPanel(root) {
    for (var index = 0; index < LOCKED_FROM; index++) {
      var panel = root.querySelector('[data-entry-panel="' + index + '"]'); if (!panel) continue;
      // La copropiedad es opcional (también en propiedad horizontal): no bloquea Título ni Fotos.
      if (Array.from(panel.querySelectorAll("input,select,textarea")).some(function (node) { return node.willValidate && !node.validity.valid; })) return panel;
    }
    return null;
  }
  // Punto rojo en cada pestaña con cuántos datos obligatorios le faltan (y cuáles, en el tooltip).
  function pendingFields(root, index) {
    var panel = root.querySelector('[data-entry-panel="' + index + '"]'), names = [];
    if (!panel || root.querySelector("form")._propertySaved) return names;
    Array.from(panel.querySelectorAll("input,select,textarea")).forEach(function (node) {
      if (!node.willValidate || node.validity.valid) return;
      var label = node.classList.contains("cpe-barrio-native") ? "Barrio" : node.classList.contains("cpe-owner-native") ? "Propietario" : node.getAttribute("aria-label") || fieldLabel(root, node.name.replace(/\[\]$/, ""));
      if (names.indexOf(label) === -1) names.push(label);
    });
    var media = panel.querySelector("[data-media-embedded]");
    if (media && media._media && !media._busy) { try { window.commercialPropertyMedia.validate(media); } catch (exception) { names.push(exception.message.replace(/\.$/, "")); } }
    return names;
  }
  function tabLocks(root) {
    var locked = !!pendingPanel(root);
    root.querySelectorAll("[data-entry-tab]").forEach(function (button) {
      var lock = locked && Number(button.dataset.entryTab) >= LOCKED_FROM, missing = pendingFields(root, button.dataset.entryTab), badge = button.querySelector("[data-entry-pending]");
      button.classList.toggle("is-locked", lock);
      button.setAttribute("aria-disabled", lock ? "true" : "false");
      if (badge) { badge.hidden = !missing.length; badge.textContent = missing.length ? String(missing.length) : ""; }
      button.classList.toggle("has-pending", !!missing.length);
      var tip = (lock ? "Completa primero Datos, Detalles, Ubicación y Características." : "") + (missing.length ? (lock ? " " : "") + "Falta" + (missing.length > 1 ? "n " + missing.length + " datos" : " 1 dato") + ": " + missing.join(", ") + "." : "");
      if (tip) { button.title = tip; button.setAttribute("aria-description", tip); } else { button.removeAttribute("title"); button.removeAttribute("aria-description"); }
    });
    return locked;
  }
  // Los textos largos (descripción, observaciones) crecen con lo escrito en vez de mostrar barra de desplazamiento.
  function autosize(node) {
    if (!node || node.tagName !== "TEXTAREA" || node.closest("[data-entry-smart]") || !node.offsetParent) return;
    node.style.height = "auto";
    node.style.height = (node.scrollHeight + 2) + "px";
  }
  document.addEventListener("input", function (event) { if (event.target.closest && event.target.closest("[data-commercial-property-entry]")) autosize(event.target); });
  function syncChoices(root) {
    var form = root.querySelector("form");
    root.querySelectorAll("[data-choice-group]").forEach(function (group) {
      var select = control(form, group.dataset.choiceGroup), selected = [].concat(value(select));
      group.querySelectorAll("[data-choice-value]").forEach(function (button) { button.setAttribute("aria-pressed", selected.indexOf(button.dataset.choiceValue) !== -1 ? "true" : "false"); button.disabled = select.disabled; });
      var count = root.querySelector('[data-feature-count="' + group.dataset.choiceGroup + '"]');
      if (count) count.textContent = selected.length + " seleccionadas";
    });
  }
  // Avalúo catastral: el valor real, solo números y mayor que 0 (ni 0, ni 0000, ni letras). Igual que validAppraisal del servidor.
  function appraisalValidity(node) {
    var digits = String(node.value || "").replace(/[$\s.]/g, "").replace(",", ".");
    var ok = /^\d+(\.\d+)?$/.test(digits) && Number(digits) > 0;
    node.setCustomValidity(ok || !node.value.trim() ? "" : "Escribe el avalúo catastral: solo números y mayor que 0 (no se acepta 0, 0000 ni letras).");
  }
  document.addEventListener("input", function (event) { if (event.target.name === "avaluo_catastral") appraisalValidity(event.target); }, true);
  function invalidField(root, container) {
    container.querySelectorAll('[name="avaluo_catastral"]').forEach(appraisalValidity);
    var invalid = Array.from(container.querySelectorAll("input,select,textarea")).find(function (node) { return node.willValidate && !node.validity.valid; });
    if (!invalid) return false;
    step(root, invalid.closest("[data-entry-panel]").dataset.entryPanel);
    var details = invalid.closest("details"); if (details) details.open = true;
    // El aviso sale debajo del campo que falta (el recuadro general queda al final del formulario y no se veía).
    if (invalid.classList.contains("cpe-barrio-native")) {
      var place = root.querySelector("[data-barrio-search]"); error(root, "Busca el barrio o regístralo.", place); if (place && place.offsetParent) place.focus();
    } else if (invalid.classList.contains("cpe-owner-native")) {
      var search = root.querySelector("[data-owner-search]"); error(root, "Busca el propietario o regístralo.", search); if (search && search.offsetParent) search.focus();
    } else if (invalid.classList.contains("cpe-native-choice")) {
      var group = invalid.parentElement.querySelector("[data-choice-group]"); error(root, "Completa " + invalid.getAttribute("aria-label") + ".", group); group.querySelector("button").focus();
    } else {
      error(root, invalid.validity.valueMissing ? "Completa " + fieldLabel(root, invalid.name) + "." : invalid.validationMessage || "Revisa " + fieldLabel(root, invalid.name) + ".", invalid); invalid.focus();
    }
    return true;
  }
  // Características comunes (CommercialPropertyEntryService::neighborhoodSuggestions): los alrededores son del barrio y
  // se marcan solos los comunes; las internas y externas solo llevan una pista si son comunes en inmuebles del mismo
  // tipo (nunca se marcan solas); las zonas sociales salen de la copropiedad, no del barrio.
  async function neighborhood(root) {
    var form = root.querySelector("form");
    var values = {barrio:value(control(form,"barrio")),ciudad:value(control(form,"ciudad")),pais:value(control(form,"pais")),tipo_inmueble:value(control(form,"tipo_inmueble"))};
    var key = JSON.stringify(values);
    if (key === root._neighborhoodKey) return;
    root._neighborhoodKey = key;
    if (root._neighborhoodRequest) root._neighborhoodRequest.abort();
    root.querySelectorAll("[data-choice-suggestion]").forEach(function (badge) { badge.hidden = true; });
    root.querySelectorAll("[data-apply-suggestions]").forEach(function (button) { button.hidden = true; });
    root._suggestions = {};
    var status = root.querySelector("[data-neighborhood-status] span:not(.material-symbols-outlined)");
    if (!values.barrio) { status.textContent = "Elige un barrio en Ubicación para ver los alrededores comunes de la zona. Las selecciones que ya hiciste se conservan."; return; }
    status.textContent = "Consultando lo que se sabe de " + values.barrio + "…";
    var abort = new AbortController(); root._neighborhoodRequest = abort;
    try {
      var data = new FormData(); Object.keys(values).forEach(function (name) { data.set(name,values[name]); }); data.set("ticket_pk", control(form,"ticket_pk").value); data.set("action","commercial_property_neighborhood"); data.set("nonce",runtime.nonce || ""); withScope(data);
      var response = await fetch(runtime.ajaxUrl || "api.php", {method:"POST",body:data,credentials:"same-origin",signal:abort.signal}); var payload = await response.json();
      if (!response.ok || !payload.success) throw new Error(payload.data && payload.data.message || "No se pudieron consultar las sugerencias.");
      if (key !== root._neighborhoodKey) return;
      var result = payload.data, common = result.common || {}, base = result.with_values || {};
      root._suggestions = common;
      var kind = (result.tipo || "inmuebles").toLowerCase();
      root.querySelectorAll("[data-choice-group]").forEach(function (group) {
        var name = group.dataset.choiceGroup, found = common[name] || {};
        group.querySelectorAll("[data-choice-value]").forEach(function (button) {
          var badge = button.querySelector("[data-choice-suggestion]"), count = found[button.dataset.choiceValue];
          if (!badge) return;
          badge.hidden = !count;
          badge.textContent = !count ? "" : name === "alrededores" ? "Común en el barrio" : "Común en " + kind;
          badge.title = count ? "Lo tienen " + count + " de " + base[name] + (name === "alrededores" ? " inmuebles de " : " " + kind + " de ") + values.barrio : "";
        });
        var apply = group.querySelector("[data-apply-suggestions]"); if (apply) apply.hidden = name !== "alrededores" || !Object.keys(found).length;
      });
      var notes = [];
      var around = control(form, "alrededores"), aroundCommon = common.alrededores || {};
      if (around && !around.selectedOptions.length) {
        var marked = 0;
        Array.from(around.options).forEach(function (option) { if (aroundCommon[option.value]) { option.selected = true; marked++; } });
        if (marked) { syncChoices(root); autosave(root); notes.push("Marcamos " + marked + " alrededores comunes en " + values.barrio + "; quita los que no apliquen."); }
      }
      var hints = Object.keys(common.interiores || {}).length + Object.keys(common.exteriores || {}).length;
      if (hints) notes.push("En las características internas y externas, «Común en " + kind + "» es solo una pista: marca únicamente las que tenga este inmueble.");
      status.textContent = result.sample_size ? (notes.join(" ") || "No hay alrededores comunes registrados en " + values.barrio + ". Elige las características del catálogo.") : "Aún no hay inmuebles registrados en " + values.barrio + ". Elige las características del catálogo.";
    } catch (exception) { if (exception.name !== "AbortError") status.textContent = exception.message + " Puedes seleccionar las características manualmente."; }
  }
  function refresh(root) {
    var form = root.querySelector("form"), definition = root._definition;
    // El borrador y el llenado inteligente marcan opciones sin evento: las burbujas (scm-multiselect.js) se vuelven a pintar.
    if (window.SCMMultiSelect) form.querySelectorAll("select[multiple]").forEach(window.SCMMultiSelect.refresh);
    [["departamento", "pais"], ["ciudad", "departamento"], ["barrio", "ciudad"]].forEach(function (pair) {
      var select = control(form, pair[0]), parent = value(control(form, pair[1]));
      Array.from(select.options).forEach(function (option) {
        var hidden = !!option.value && (!parent || option.dataset[pair[1]] !== parent || (pair[0] === "barrio" && option.dataset.pais !== value(control(form, "pais"))));
        option.hidden = hidden; option.disabled = hidden;
        if (hidden && option.selected) select.value = "";
      });
    });
    var neighborhood = control(form, "barrio").selectedOptions[0];
    control(form, "ruta").value = neighborhood ? neighborhood.dataset.ruta_asignada || "" : "";
    // Al cambiar de barrio, sus coordenadas y código postal llenan los del inmueble (se pueden ajustar después).
    var picked = neighborhood && neighborhood.value ? neighborhood.value + "|" + (neighborhood.dataset.ciudad || "") : "";
    if (root._barrioValue === undefined) root._barrioValue = picked; // el barrio con el que abre no cambia lo guardado
    if (picked !== root._barrioValue) {
      if (neighborhood && neighborhood.value) ["latitud", "longitud", "codigo_postal"].forEach(function (name) { var node = control(form, name); if (node && neighborhood.dataset[name]) node.value = neighborhood.dataset[name]; });
      root._barrioValue = picked;
    }
    barrioSync(root);
    // La copropiedad solo se pide si pertenece a propiedad horizontal.
    var buildingBlock = root.querySelector("[data-building-block]");
    if (buildingBlock) buildingBlock.hidden = value(control(form, "pertenece_regimen")) !== "Si";
    form.querySelectorAll("[data-money]").forEach(formatMoney);
    var data = collect(form, definition);
    control(form, "edad_inmueble").value = data.edad_inmueble;
    var reserved = data.modo_ingreso === "adelantado";
    root.querySelector("[data-property-reserved]").hidden = !reserved;
    control(form, "codigo_adelantado").required = reserved;
    control(form, "codigo_adelantado").disabled = !reserved;
    definition.fields.forEach(function (field) {
      var container = root.querySelector('[data-property-field="' + field.name + '"]');
      var visible = (!field.reserved_only || reserved) && field.when.every(function (group) { return matches(group, data); });
      container.hidden = !visible;
      var node = container.querySelector("input,select,textarea");
      // ¿Presenta aviso? lo calcula el servidor según el aviso registrado: se muestra bloqueado.
      node.disabled = !visible || !!form._propertySaved || field.name === "presenta-aviso" || node.hasAttribute("data-locked");
      node.required = visible && field.required;
    });
    scheduleDefaults(root);
    tabLocks(root);
    // Los datos según el tipo (commercial-property-data.js) se muestran con el tipo, el negocio y el área ya leídos.
    root.dispatchEvent(new CustomEvent("cpe:refresh", { bubbles: true, detail: data }));
    root.querySelectorAll(".cpe-section:not([data-pd-entry]):not([data-checks-summary])").forEach(function (section) { section.hidden = !Array.from(section.querySelectorAll("[data-property-field]")).some(function (field) { return !field.hidden; }); });
    syncChoices(root);
    var media = root.querySelector("[data-media-embedded]");
    if (media && media._media) {
      var label = control(form,"tipo_inmueble").selectedOptions[0];
      // Mínimo de fotos de galería: locales, lotes y bodegas 6, los demás 12 (CommercialPropertyMediaService::galleryLimits);
      // un inmueble que ya tenía menos se puede guardar con las que tiene.
      var minimum = label && /^(local|lote|bodega)s?$/i.test(label.textContent.trim()) ? 6 : 12, existing = media._media.baseline_gallery || 0;
      if (existing > 0) minimum = Math.min(minimum, existing);
      if (media._media.min_gallery !== minimum) window.commercialPropertyMedia.setMinimum(media,minimum);
    }
    smartKnown(root);
  }
  // Autoguardado en el panel (scm-form-drafts.js, por tarea y código; con copia en este equipo si se cae la conexión):
  // lo escrito se recupera en cualquier equipo. Las fotos no se guardan aquí (siguen en el formulario hasta guardar).
  var SKIP = ["request_id", "ticket_pk", "id_ticket", "ruta", "edad_inmueble", "presenta-aviso", "codigo_adelantado"];
  function draftKey(root) {
    var form = root.querySelector("form"), linked = root.querySelector("[data-property-linked-code]");
    var operation = form.querySelector("[data-property-operation]");
    return "scm-property-entry:" + control(form, "ticket_pk").value + ":" + (operation ? operation.value + "-" : "") + (linked ? linked.value : "nuevo");
  }
  function snapshot(root) {
    var form = root.querySelector("form"), data = {};
    Array.from(form.elements).forEach(function (node) {
      if (!node.name || node.type === "file" || node.type === "hidden" || SKIP.indexOf(node.name.replace(/\[\]$/, "")) !== -1) return;
      data[node.name] = node.multiple ? Array.from(node.selectedOptions, function (option) { return option.value; }) : node.value;
    });
    var owner = control(form, "id_propietario"), picked = owner && owner.selectedOptions[0];
    var buildingId = root.querySelector("[data-building-id]");
    // El mismo barrio puede existir en varias ciudades: se guarda también su ciudad para recuperar el correcto.
    var barrio = control(form, "barrio"), barrioOption = barrio && barrio.selectedOptions[0];
    data.__barrio = barrioOption && barrioOption.value ? { value: barrioOption.value, ciudad: barrioOption.dataset.ciudad || "" } : null;
    data.__building = buildingId && buildingId.value ? { id: buildingId.value, nombre: root.querySelector("[data-building-name]").textContent, meta: root.querySelector("[data-building-meta]").textContent } : null;
    return { saved: Date.now(), values: data, owner: picked && picked.value ? { id: picked.value, label: picked.textContent } : null, owner_card: owner && owner.value ? { nombre: root.querySelector("[data-owner-name]").textContent, meta: root.querySelector("[data-owner-meta]").textContent } : null };
  }
  function serverKey(root) { return draftKey(root).replace(/^scm-property-entry:/, ""); }
  function forgetDraft(root) {
    try { window.localStorage.removeItem(draftKey(root)); } catch (_error) {}
    if (window.SCMDrafts) window.SCMDrafts.remove("inmueble", serverKey(root));
  }
  function autosave(root) {
    window.clearTimeout(root._autosaveTimer);
    root._autosaveTimer = window.setTimeout(function () {
      if (root.querySelector("form")._propertySaved) return;
      var status = root.querySelector("[data-autosave-status]");
      if (window.SCMDrafts) { window.SCMDrafts.save("inmueble", serverKey(root), snapshot(root), function (text) { if (status) status.textContent = text; }); return; }
      try { window.localStorage.setItem(draftKey(root), JSON.stringify(snapshot(root))); } catch (_error) { return; }
      if (status) status.textContent = "Guardado automáticamente en este equipo · " + new Date().toLocaleTimeString("es-CO", { hour: "2-digit", minute: "2-digit" });
    }, 600);
  }
  async function restore(root) {
    var draft = null;
    if (window.SCMDrafts) { var found = await window.SCMDrafts.load("inmueble", serverKey(root)); if (found) draft = found.data; }
    // Borradores anteriores, que solo estaban en este equipo.
    if (!draft) { try { draft = JSON.parse(window.localStorage.getItem(draftKey(root)) || "null"); } catch (_error) {} }
    // Si la persona ya empezó a escribir mientras llegaba el borrador, no se le cambia lo que escribió.
    if (!draft || !draft.values || Date.now() - draft.saved > 30 * 864e5 || root._dirty || !root.isConnected) return;
    var form = root.querySelector("form");
    if (draft.owner) {
      var owner = control(form, "id_propietario");
      Array.from(owner.options).forEach(function (option) { if (option.value) option.remove(); });
      owner.add(new Option(draft.owner.label, draft.owner.id, true, true));
      var picker = root.querySelector("[data-owner-picker]");
      if (picker && draft.owner_card) { picker.querySelector("[data-owner-name]").textContent = draft.owner_card.nombre; picker.querySelector("[data-owner-meta]").textContent = draft.owner_card.meta; ownerView(picker, "selected"); }
    }
    // Primero el modo y la ubicación (de ellos dependen otros campos), después el resto.
    var names = Object.keys(draft.values).sort(function (a, b) { var first = ["modo_ingreso","pais","departamento","ciudad","barrio"]; return (first.indexOf(a) + 1 || 99) - (first.indexOf(b) + 1 || 99); });
    var building = draft.values.__building, buildingPicker = root.querySelector("[data-building-picker]");
    if (building && buildingPicker) {
      root.querySelector("[data-building-id]").value = building.id;
      buildingPicker.querySelector("[data-building-name]").textContent = building.nombre; buildingPicker.querySelector("[data-building-meta]").textContent = building.meta;
      buildingView(buildingPicker, "selected");
    }
    names.forEach(function (name) {
      if (name === "id_propietario" || name === "__building" || name === "__barrio") return;
      var node = form.elements.namedItem(name);
      if (!node || node instanceof RadioNodeList || node.hasAttribute("data-locked")) return;
      var savedBarrio = draft.values.__barrio;
      if (name === "barrio" && savedBarrio) {
        var exact = Array.from(node.options).find(function (option) { return option.value === savedBarrio.value && (option.dataset.ciudad || "") === savedBarrio.ciudad; });
        if (exact) { exact.selected = true; refresh(root); return; }
      }
      if (node.multiple) Array.from(node.options).forEach(function (option) { option.selected = draft.values[name].indexOf(option.value) !== -1; });
      else node.value = draft.values[name];
      if (["modo_ingreso","pais","departamento","ciudad","barrio"].indexOf(name) !== -1) refresh(root);
    });
    refresh(root);
    // El barrio y el tipo llegan sin evento: se consultan los comunes del barrio (pistas y alrededores).
    neighborhood(root);
    var chooser = root.querySelector("[data-entry-start-choices]");
    if (chooser) { chooser.hidden = true; root.querySelector("[data-entry-body]").hidden = false; }
    root._dirty = true;
    var notice = document.createElement("div");
    notice.className = "cpe-restored"; notice.setAttribute("role", "status"); notice.setAttribute("data-entry-restored", "");
    var text = document.createElement("span"); text.textContent = "Recuperamos lo que llevabas (" + new Date(draft.saved).toLocaleString("es-CO", { dateStyle: "short", timeStyle: "short" }) + "). Las fotos hay que volver a agregarlas.";
    var discard = document.createElement("button"); discard.type = "button"; discard.className = "csg-secondary"; discard.textContent = "Empezar de nuevo"; discard.setAttribute("data-entry-discard", "");
    notice.append(text, discard);
    root.querySelector(".cpe-steps").before(notice);
  }
  window.initCommercialPropertyEntry = function (root) {
    root._definition = JSON.parse(root.dataset.propertyDefinition);
    window.initCommercialPropertyMedia(root.querySelector("[data-media-embedded]"));
    refresh(root);
    // Código adelantado o inmueble que se actualiza: ya trae barrio y tipo, así que los comunes se consultan de una vez.
    neighborhood(root);
    restore(root);
    var entryForm = root.querySelector("form");
    entryForm.addEventListener("input", function (event) { if (event.target.matches("[data-money]")) formatMoney(event.target); });
    ["input", "change"].forEach(function (type) {
      // Los puntos rojos de las pestañas se ponen al día mientras se escribe (la multimedia, cuando termina de preparar las fotos).
      entryForm.addEventListener(type, function () { window.clearTimeout(root._pendingTimer); root._pendingTimer = window.setTimeout(function () { tabLocks(root); }, type === "change" ? 600 : 150); });
      entryForm.addEventListener(type, function (event) { if (!event.isTrusted || event.target.matches("[data-owner-search],[data-owner-field],[data-feature-search]")) return; root._dirty = true; autosave(root); });
    });
    root.addEventListener("click", function (event) {
      if (event.target.closest("[data-choice-value]")) { root._dirty = true; autosave(root); }
      if (event.target.closest("[data-entry-discard]")) {
        forgetDraft(root);
        root._dirty = false;
        // Vuelve a cargar el formulario vacío desde la tarea.
        var pk = control(entryForm, "ticket_pk").value, reopen = document.createElement("button"), operation = entryForm.querySelector("[data-property-operation]");
        reopen.type = "button"; reopen.hidden = true; reopen.setAttribute("data-commercial-task-form", "property"); reopen.setAttribute("data-ticket-pk", Number(pk) > 0 ? pk : "");
        if (operation) { reopen.setAttribute("data-property-operation", operation.value); reopen.setAttribute("data-property-code", control(entryForm, "codigo_operacion").value); }
        root.append(reopen); reopen.click();
      }
    });
    step(root,0);
    // Código adelantado vinculado a la tarea: trae la multimedia que ya tenga, como al escribir el código.
    var linked = root.querySelector("[data-property-linked-code]");
    if (linked && Number(linked.value) > 0) window.commercialPropertyMedia.loadDraft(root.querySelector("[data-media-embedded]"),Number(linked.value));
    root.addEventListener("click", function (event) {
      var tab = event.target.closest("[data-entry-tab]");
      if (tab) {
        // Pestaña bloqueada: se lleva al primer campo que falta, con su aviso.
        var pending = Number(tab.dataset.entryTab) >= LOCKED_FROM && pendingPanel(root);
        if (!pending || !invalidField(root, pending)) step(root,tab.dataset.entryTab);
      }
      if (event.target.closest("[data-entry-prev]")) step(root,root._step - 1);
      if (event.target.closest("[data-entry-next]")) {
        if (!invalidField(root,root.querySelector('[data-entry-panel="' + root._step + '"]'))) {
          var before = root._step + 1 >= LOCKED_FROM && pendingPanel(root);
          if (!before || !invalidField(root, before)) step(root,root._step + 1);
        }
      }
      var button = event.target.closest("[data-choice-value]");
      if (button) { var group = button.closest("[data-choice-group]"), select = control(root.querySelector("form"),group.dataset.choiceGroup); if (select.disabled) return; if (select.multiple) Array.from(select.options).forEach(function (option) { if (option.value === button.dataset.choiceValue) option.selected = !option.selected; }); else select.value = button.dataset.choiceValue; select.dispatchEvent(new Event("change",{bubbles:true})); }
      var apply = event.target.closest("[data-apply-suggestions]");
      if (apply) { var choiceGroup = apply.closest("[data-choice-group]"), node = control(root.querySelector("form"),choiceGroup.dataset.choiceGroup), suggestions = root._suggestions[choiceGroup.dataset.choiceGroup] || {}; Array.from(node.options).forEach(function (option) { if (suggestions[option.value]) option.selected = true; }); syncChoices(root); }
    });
  };
  // near: el campo que falta; el aviso va justo debajo de él en vez del recuadro del final del formulario.
  function error(root, text, near) {
    root.querySelectorAll("[data-field-error]").forEach(function (old) { old.remove(); });
    var node = root.querySelector("[data-property-error]");
    if (text && near && near.offsetParent) {
      node.textContent = ""; node.hidden = true;
      var message = document.createElement("p"); message.className = "csg-error cpe-field-error"; message.setAttribute("role", "alert"); message.dataset.fieldError = ""; message.textContent = text;
      (near.closest("label.cpe-search") || near).after(message);
      return;
    }
    node.textContent = text; node.hidden = !text;
    if (text) node.scrollIntoView({ block: "nearest" });
  }
  // Al corregir el campo, el aviso de debajo se quita.
  ["input", "change"].forEach(function (type) {
    document.addEventListener(type, function (event) {
      var root = event.target.closest && event.target.closest("[data-commercial-property-entry]");
      if (!root || !event.isTrusted) return;
      root.querySelectorAll("[data-field-error]").forEach(function (old) { old.remove(); });
      tabLocks(root);
      // Un horario que se cambia a mano ya no es el habitual: la copropiedad no lo reemplaza.
      if (event.target.dataset && event.target.dataset.scheduleDefault) delete event.target.dataset.scheduleDefault;
    });
  });
  // IA (CommercialPropertyAssistant): llenado inteligente en Características y título/descripción antes de las fotos.
  function formValues(root) {
    var form = root.querySelector("form"), data = new FormData();
    Array.from(form.elements).forEach(function (node) {
      if (!node.name || node.type === "file" || node.disabled) return;
      if (node.multiple) Array.from(node.selectedOptions).forEach(function (option) { data.append(node.name, option.value); });
      else data.append(node.name, node.value);
    });
    return data;
  }
  function postData(action, data) {
    data.set("action", action); data.set("nonce", runtime.nonce || "");
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: data, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (payload) {
        if (!response.ok || !payload.success) throw new Error(payload.data && payload.data.message || "La IA no respondió. Intenta de nuevo.");
        return payload.data;
      });
    });
  }
  function fieldLabel(root, name) {
    var label = root.querySelector('[data-property-field="' + name + '"] > label');
    return label ? label.childNodes[0].textContent.replace(" *", "").trim() : name;
  }
  // Llenado inteligente: lo que ya tiene el formulario y lo que falta, para dictar solo eso.
  var SMART_FIELDS = ["tipo_oferta", "tipo_inmueble", "destinacion", "barrio", "estrato", "pertenece_regimen", "habitaciones", "banos", "area_construida", "area_privada", "area_terreno", "piso", "tiene_parqueadero", "parqueaderos", "tiene_deposito", "tiene_vigilancia", "amoblado", "ano_construccion", "precio_arriendo", "precio_venta", "precio_administracion", "interiores", "exteriores", "alrededores", "zonas_sociales"];
  // Ejemplos de Características: solo lo que tiene el inmueble (sin precios ni áreas), según su tipo.
  var SMART_EXAMPLES = {
    lote: "Ej.: Esquinero, plano, con agua y luz, árboles, cerca de la avenida principal y de colegios.",
    local: "Ej.: Baño, vitrina a la calle, cortina metálica, aire acondicionado, cerca de bancos y centros comerciales.",
    bodega: "Ej.: Oficina, baño, portón para camiones, zona de cargue, vigilancia, cerca de la vía principal.",
    oficina: "Ej.: Baño privado, aire acondicionado, ascensor, recepción, cerca de bancos y restaurantes.",
    casa: "Ej.: Patio, terraza, cocina integral, garaje, árboles, cerca de parques, colegios y supermercados.",
    apartamento: "Ej.: Piscina, gimnasio, canchas, salón social, zona BBQ, cine, balcón, cocina integral, cerca de parques."
  };
  function smartText(node) {
    if (node.multiple) return node.selectedOptions.length ? node.selectedOptions.length + "" : "";
    if (node.tagName === "SELECT") return node.value && node.selectedOptions[0] ? node.selectedOptions[0].textContent.trim() : "";
    return String(node.value || "").trim();
  }
  // Cada pestaña con llenado inteligente (Datos, Detalles, Características) muestra lo de sus propios campos.
  function smartKnown(root) {
    root.querySelectorAll("[data-entry-smart]").forEach(function (smart) { smartKnownBox(root, smart); });
  }
  function smartKnownBox(root, smart) {
    var box = smart.querySelector("[data-entry-smart-known]"), panel = smart.closest("[data-entry-panel]"); if (!box || !panel) return;
    var form = root.querySelector("form"), have = [], missing = [];
    SMART_FIELDS.forEach(function (name) {
      var node = control(form, name), container = panel.querySelector('[data-property-field="' + name + '"]');
      if (!node || !container || container.hidden) return;
      var text = smartText(node), label = fieldLabel(root, name);
      if (!text) missing.push(label);
      else have.push(node.multiple ? label + " (" + text + ")" : label + ": " + text);
    });
    var haveNode = box.querySelector("[data-entry-smart-have]"), missingNode = box.querySelector("[data-entry-smart-missing]");
    haveNode.replaceChildren(); missingNode.replaceChildren();
    if (have.length) { var a = document.createElement("strong"); a.textContent = "Ya tenemos: "; haveNode.append(a, have.join(" · ")); }
    if (missing.length) { var b = document.createElement("strong"); b.textContent = "Falta (díctalo): "; missingNode.append(b, missing.join(", ")); }
    else if (have.length) missingNode.textContent = "Ya están todos los datos principales; dicta solo si quieres agregar algo.";
    if (!smart.hasAttribute("data-entry-smart-examples")) return;
    var type = control(form, "tipo_inmueble"), label = type && type.selectedOptions[0] && type.value ? type.selectedOptions[0].textContent.trim().toLowerCase() : "";
    var key = Object.keys(SMART_EXAMPLES).find(function (word) { return label.indexOf(word) !== -1; }) || "apartamento";
    var area = smart.querySelector("[data-entry-smart-text]"); if (area) area.placeholder = SMART_EXAMPLES[key];
  }
  function smartStatus(box, text, state) { var status = box.querySelector("[data-entry-smart-status],[data-entry-write-status]"); status.textContent = text; status.dataset.state = state || ""; }
  async function smartFill(root, box) {
    var text = box.querySelector("[data-entry-smart-text]").value.trim(), button = box.querySelector("[data-entry-smart-fill]"), scope = box.dataset.entrySmartScope || "";
    if (text.length < (scope ? 4 : 15)) { smartStatus(box, scope ? "Dicta lo que tiene el inmueble (por ejemplo piscina, canchas, árboles, cine)." : "Dicta o escribe lo que falta del inmueble (por ejemplo habitaciones, baños, área y sus características).", "error"); return; }
    var form = root.querySelector("form"), data = formValues(root);
    data.set("texto", text);
    if (scope) data.set("alcance", scope);
    button.disabled = true; smartStatus(box, "Leyendo cómo es el inmueble…", "");
    try {
      var result = await postData("commercial_property_ai_fill", data), filled = [], added = 0;
      // Primero lo que cambia qué campos se ven (oferta, tipo, propiedad horizontal), luego el resto.
      var order = ["tipo_oferta", "tipo_inmueble", "destinacion", "pertenece_regimen"];
      Object.keys(result.campos || {}).sort(function (a, b) { return (order.indexOf(a) + 1 || 99) - (order.indexOf(b) + 1 || 99); }).forEach(function (name) {
        var node = control(form, name), incoming = result.campos[name];
        if (!node || node.disabled || node.readOnly) return;
        // Lo que ya está lleno no se cambia: las características se suman y los demás campos solo se llenan si están vacíos.
        if (node.multiple) { var before = node.selectedOptions.length; Array.from(node.options).forEach(function (option) { if ([].concat(incoming).indexOf(option.value) !== -1) option.selected = true; }); if (node.selectedOptions.length === before) return; added += node.selectedOptions.length - before; }
        else { if (String(node.value || "").trim() !== "") return; node.value = incoming; if (node.matches("[data-money]")) formatMoney(node); }
        filled.push(fieldLabel(root, name));
        refresh(root);
      });
      syncChoices(root); root._dirty = true; autosave(root); neighborhood(root);
      var differences = result.diferencias || [], message = filled.length ? "Listo: se llenaron " + filled.join(", ") + (added ? " (" + added + " características nuevas)" : "") + ". Revisa cada sección." : "No había nada nuevo para llenar en lo que escribiste.";
      if (differences.length) message += " No cambiamos lo que ya estaba lleno: " + differences.join("; ") + ". Si lo dictado es lo correcto, corrígelo a mano.";
      smartStatus(box, message, differences.length || !filled.length ? "warn" : "");
    } catch (exception) { smartStatus(box, exception.message, "error"); }
    finally { button.disabled = false; }
  }
  async function writeTexts(root, box) {
    var button = box.querySelector("[data-entry-write-run]"), form = root.querySelector("form");
    button.disabled = true; smartStatus(box, "Escribiendo el título y la descripción…", "");
    try {
      var result = await postData("commercial_property_ai_write", formValues(root));
      var title = control(form, "titulo"), text = control(form, "descripcion");
      root._writeUndo = { titulo: title.value, descripcion: text.value };
      title.value = result.titulo; text.value = result.descripcion; autosize(text);
      box.querySelector("[data-entry-write-undo]").hidden = !(root._writeUndo.titulo || root._writeUndo.descripcion);
      box.dataset.remaining = result.restantes;
      box.querySelector("[data-entry-write-label]").textContent = "Generar otra versión";
      root._dirty = true; autosave(root);
      smartStatus(box, result.restantes ? "Listo. Edítalos si quieres. Te quedan " + result.restantes + " de 5 versiones." : "Listo. Era la última versión con IA: ajústalos a mano si hace falta.", "");
      button.disabled = !result.restantes;
    } catch (exception) { smartStatus(box, exception.message, "error"); button.disabled = Number(box.dataset.remaining) <= 0; }
  }
  var Recognition = window.SpeechRecognition || window.webkitSpeechRecognition, listening = null;
  function dictate(box, button) {
    var area = box.querySelector("[data-entry-smart-text]");
    if (listening) { listening.stop(); return; }
    if (!Recognition) { smartStatus(box, "Este navegador no permite dictar. Usa Chrome o Edge, o escribe el texto.", "error"); return; }
    if (document.featurePolicy && typeof document.featurePolicy.allowsFeature === "function" && !document.featurePolicy.allowsFeature("microphone")) { smartStatus(box, "El servidor del panel tiene bloqueado el micrófono (Permissions-Policy).", "error"); return; }
    var recognition = new Recognition(), base = area.value.trim();
    recognition.lang = "es-CO"; recognition.continuous = true; recognition.interimResults = true;
    recognition.onresult = function (event) {
      var finalText = "", interim = "";
      for (var i = 0; i < event.results.length; i++) { if (event.results[i].isFinal) finalText += event.results[i][0].transcript + " "; else interim += event.results[i][0].transcript; }
      area.value = (base ? base + " " : "") + finalText.trim();
      smartStatus(box, interim ? "Escuchando: " + interim : "Escuchando… habla con normalidad.", "");
    };
    recognition.onerror = function (event) { smartStatus(box, { "not-allowed": "El micrófono está bloqueado: revisa el permiso del sitio y recarga.", "no-speech": "No se escuchó nada. Pulsa Dictar y habla cerca del micrófono.", "audio-capture": "No se encontró un micrófono." }[event.error] || "No se pudo dictar (" + event.error + ").", event.error === "aborted" ? "" : "error"); };
    recognition.onend = function () { listening = null; button.setAttribute("aria-pressed", "false"); button.classList.remove("is-recording"); button.querySelector("[data-entry-dictate-label]").textContent = "Dictar"; };
    try { recognition.start(); } catch (_error) { smartStatus(box, "No se pudo iniciar el micrófono.", "error"); return; }
    listening = recognition; button.setAttribute("aria-pressed", "true"); button.classList.add("is-recording"); button.querySelector("[data-entry-dictate-label]").textContent = "Detener";
    smartStatus(box, "Escuchando… habla con normalidad.", "");
  }
  document.addEventListener("click", function (event) {
    var smart = event.target.closest("[data-entry-smart]"), write = event.target.closest("[data-entry-write]");
    var root = (smart || write) && (smart || write).closest("[data-commercial-property-entry]");
    if (!root) return;
    if (smart && event.target.closest("[data-entry-smart-fill]")) smartFill(root, smart);
    if (smart && event.target.closest("[data-entry-dictate]")) dictate(smart, event.target.closest("[data-entry-dictate]"));
    if (write && event.target.closest("[data-entry-write-run]")) writeTexts(root, write);
    if (write && event.target.closest("[data-entry-write-undo]") && root._writeUndo) {
      var form = root.querySelector("form");
      control(form, "titulo").value = root._writeUndo.titulo; control(form, "descripcion").value = root._writeUndo.descripcion;
      event.target.closest("[data-entry-write-undo]").hidden = true; autosave(root);
    }
  });

  // Copropiedad (propiedad horizontal): buscar por nombre o NIT o registrar con los datos básicos (CommercialPropertyBuildingService).
  function buildingView(picker, mode) {
    picker.querySelector("[data-building-selected]").hidden = mode !== "selected";
    picker.querySelector("[data-building-finder]").hidden = mode !== "finder";
    picker.querySelector("[data-building-form]").hidden = mode !== "form";
  }
  function pickBuilding(picker, building) {
    var root = picker.closest("[data-commercial-property-entry]"), form = root.querySelector("form");
    root.querySelector("[data-building-id]").value = building.id;
    picker.querySelector("[data-building-name]").textContent = building.nombre;
    picker.querySelector("[data-building-meta]").textContent = ["NIT " + building.nit, building.administrador, building.contacto].filter(function (part) { return part && part !== "NIT "; }).join(" · ");
    picker.querySelector("[data-building-results]").replaceChildren(); picker.querySelector("[data-building-search]").value = "";
    buildingView(picker, "selected"); error(root, "");
    // El nombre del conjunto sale de la copropiedad si aún está vacío.
    var complex = control(form, "nombre_del_conjunto"); if (complex && !complex.value.trim()) complex.value = building.nombre;
    root._dirty = true; autosave(root);
    fillFromBuilding(root, building);
  }
  // Horarios habituales (CommercialPropertyEntryService::DEFAULT_SCHEDULES) de entrada en cuanto se ven; quedan marcados
  // para que los de la copropiedad elegida los reemplacen mientras nadie los haya cambiado a mano.
  function scheduleDefaults(root) {
    var form = root.querySelector("form"), defaults;
    if (form._propertySaved) return;
    try { defaults = JSON.parse(root.dataset.scheduleDefaults || "{}"); } catch (_error) { return; }
    Object.keys(defaults).forEach(function (name) {
      var node = control(form, name), container = root.querySelector('[data-property-field="' + name + '"]');
      if (!node || node.disabled || !container || container.hidden || node.value) return;
      node.value = defaults[name]; node.dataset.scheduleDefault = "1";
    });
  }
  // Lo que ya dejó otro inmueble de la copropiedad (zonas sociales y horarios) llena lo que está vacío.
  function fillFromBuilding(root, building) {
    var form = root.querySelector("form"), linked = root.querySelector("[data-property-linked-code]");
    post("commercial_property_building_profile", { ticket_pk: control(form, "ticket_pk").value, id_copropiedad: building.id, codigo: linked ? linked.value : 0 }).then(function (data) {
      var filled = [];
      Object.keys(data.values || {}).forEach(function (name) {
        var node = control(form, name), incoming = data.values[name];
        if (!node) return;
        if (node.multiple) {
          if (node.selectedOptions.length) return;
          Array.from(node.options).forEach(function (option) { option.selected = [].concat(incoming).indexOf(option.value) !== -1; });
          if (node.selectedOptions.length) filled.push(name);
        } else if (!node.value || (node.dataset.scheduleDefault === "1" && node.value !== incoming)) { node.value = incoming; delete node.dataset.scheduleDefault; filled.push(name); }
      });
      if (!filled.length) return;
      refresh(root); autosave(root);
      var status = root.querySelector("[data-property-save-status]");
      status.textContent = data.message || "Llenamos los horarios de " + building.nombre + ". Revísalos por si cambiaron.";
    }).catch(function () {});
  }
  async function saveBuilding(picker) {
    var box = picker.querySelector("[data-building-error]"), button = picker.querySelector("[data-building-save]"), values = { ticket_pk: picker.dataset.ticketPk };
    box.hidden = true;
    var missing = Array.from(picker.querySelectorAll("[data-building-required]")).find(function (node) { return !node.value.trim(); });
    if (missing) { box.textContent = "Completa " + missing.closest("div").querySelector("label").textContent.replace(" *", "") + "."; box.hidden = false; missing.focus(); return; }
    var email = picker.querySelector('[data-building-field="correo"]'); if (email && !email.checkValidity()) { box.textContent = "Escribe un correo válido."; box.hidden = false; email.focus(); return; }
    picker.querySelectorAll("[data-building-field]").forEach(function (node) { values[node.dataset.buildingField] = node.value.trim(); });
    button.disabled = true;
    try {
      var data = await post("commercial_property_building_save", values);
      pickBuilding(picker, data.building);
      picker.querySelectorAll("[data-building-field]").forEach(function (node) { node.value = ""; });
      picker.closest("[data-commercial-property-entry]").querySelector("[data-property-save-status]").textContent = data.message || "";
      picker.querySelector("[data-building-change]").focus();
    } catch (exception) { box.textContent = exception.message; box.hidden = false; }
    finally { button.disabled = false; }
  }
  document.addEventListener("click", function (event) {
    var picker = event.target.closest("[data-building-picker]");
    if (!picker) return;
    if (event.target.closest("[data-building-change]")) { buildingView(picker, "finder"); picker.querySelector("[data-building-search]").focus(); return; }
    if (event.target.closest("[data-building-cancel]")) { buildingView(picker, picker.closest("[data-commercial-property-entry]").querySelector("[data-building-id]").value ? "selected" : "finder"); return; }
    if (event.target.closest("[data-building-save]")) { saveBuilding(picker); return; }
    if (event.target.closest("[data-building-new]")) {
      var text = picker.querySelector("[data-building-search]").value.trim();
      if (text) picker.querySelector(/^\d[\d.\-\s]{4,}$/.test(text) ? '[data-building-field="nit"]' : '[data-building-field="copropiedad"]').value = text;
      buildingView(picker, "form"); picker.querySelector('[data-building-field="copropiedad"]').focus(); return;
    }
    var result = event.target.closest("[data-building-result]");
    if (result) pickBuilding(picker, result._building);
  });
  document.addEventListener("input", function (event) {
    if (!event.target.matches("[data-building-search]")) return;
    var picker = event.target.closest("[data-building-picker]"), list = picker.querySelector("[data-building-results]"), query = event.target.value.trim();
    window.clearTimeout(picker._timer);
    if (query.length < 3) { list.replaceChildren(); return; }
    picker._timer = window.setTimeout(function () {
      post("commercial_property_building_search", { ticket_pk: picker.dataset.ticketPk, q: query }).then(function (data) {
        if (event.target.value.trim() !== query) return;
        list.replaceChildren();
        (data.items || []).forEach(function (building) {
          var item = document.createElement("li"), button = document.createElement("button"), name = document.createElement("strong"), meta = document.createElement("span");
          button.type = "button"; button.className = "cpe-owner-result"; button.setAttribute("data-building-result", ""); button._building = building;
          name.textContent = building.nombre; meta.textContent = [building.nit ? "NIT " + building.nit : "", building.administrador].filter(Boolean).join(" · ");
          button.append(name, meta); item.append(button); list.append(item);
        });
        if (!list.children.length) { var empty = document.createElement("li"); empty.className = "csg-help"; empty.textContent = "No hay copropiedades con ese nombre o NIT. Regístrala con el botón de abajo."; list.append(empty); }
      }).catch(function (exception) { list.replaceChildren(); var item = document.createElement("li"); item.className = "csg-help"; item.textContent = exception.message; list.append(item); });
    }, 300);
  });
  document.addEventListener("keydown", function (event) {
    var picker = event.key === "Enter" && event.target.closest("[data-building-picker]");
    if (!picker || event.target.matches("button")) return;
    event.preventDefault();
    if (event.target.matches("[data-building-field]")) saveBuilding(picker);
  });

  // Referencia catastral repetida: avisa qué inmuebles ya la tienen (no bloquea; puede ser una recaptación).
  document.addEventListener("change", function (event) {
    if (event.target.name !== "referencia_catastral") return;
    var root = event.target.closest("[data-commercial-property-entry]"), box = root && root.querySelector("[data-cadastral-warning]");
    if (!box) return;
    var form = root.querySelector("form"), reference = event.target.value.trim(), linked = root.querySelector("[data-property-linked-code]");
    box.hidden = true; box.replaceChildren();
    if (reference.replace(/[\s.\-]/g, "").length < 5) return;
    post("commercial_property_cadastral_check", { ticket_pk: control(form, "ticket_pk").value, referencia: reference, codigo: linked ? linked.value : (control(form, "codigo_adelantado").value || 0) }).then(function (data) {
      if (event.target.value.trim() !== reference || !(data.items || []).length) return;
      var icon = document.createElement("span"); icon.className = "material-symbols-outlined"; icon.setAttribute("aria-hidden", "true"); icon.textContent = "warning";
      var text = document.createElement("span");
      text.textContent = "Esta referencia catastral ya está registrada en " + data.items.map(function (item) { return "el inmueble #" + item.codigo + [item.estado, item.direccion, item.barrio].filter(Boolean).map(function (part) { return " · " + part; }).join(""); }).join("; ") + ". Revisa que no sea el mismo inmueble (si es una recaptación, usa el código anterior).";
      box.append(icon, text); box.hidden = false;
    }).catch(function () {});
  });

  // Barrio: buscar entre los de la ciudad elegida o registrarlo (CommercialPropertyNeighborhoodService, sin duplicar).
  function plain(text) { return String(text || "").normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/\s+/g, " ").trim().toLowerCase(); }
  function barrioView(picker, mode) {
    picker._mode = mode;
    picker.querySelector("[data-barrio-selected]").hidden = mode !== "selected";
    picker.querySelector("[data-barrio-finder]").hidden = mode !== "finder";
    picker.querySelector("[data-barrio-form]").hidden = mode !== "form";
  }
  function barrioSync(root) {
    var picker = root.querySelector("[data-barrio-picker]");
    if (!picker) return;
    var form = root.querySelector("form"), option = control(form, "barrio").selectedOptions[0], city = value(control(form, "ciudad"));
    var search = picker.querySelector("[data-barrio-search]");
    search.disabled = !city; search.placeholder = city ? "Busca el barrio en " + city : "Elige primero la ciudad";
    picker.querySelector("[data-barrio-new]").disabled = !city;
    if (option && option.value) {
      picker.querySelector("[data-barrio-name]").textContent = option.textContent;
      picker.querySelector("[data-barrio-meta]").textContent = [option.dataset.ciudad, option.dataset.ruta_asignada ? "Ruta " + option.dataset.ruta_asignada : "", option.dataset.codigo_postal ? "Código postal " + option.dataset.codigo_postal : ""].filter(Boolean).join(" · ");
      // Si la persona abrió el buscador o el registro, se respeta (recalcular el formulario no lo cierra).
      if (!picker._mode || picker._mode === "selected") barrioView(picker, "selected");
    } else if (picker._mode !== "form") {
      // Buscador abierto porque aún no hay barrio (no porque la persona lo pidió): al llegar uno (borrador,
      // cambio de ciudad) se muestra seleccionado.
      barrioView(picker, "finder"); picker._mode = "";
    }
  }
  function cityOptions(root) {
    return Array.from(control(root.querySelector("form"), "barrio").options).filter(function (option) { return option.value && !option.hidden; });
  }
  function parseCoords(text) {
    var match = /@(-?\d+(?:\.\d+)?),\s*(-?\d+(?:\.\d+)?)/.exec(text) || /!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/.exec(text) || /[?&](?:q|query|ll)=(-?\d+(?:\.\d+)?),\s*(-?\d+(?:\.\d+)?)/.exec(text) || /^\s*(-?\d+(?:\.\d+)?)\s*[,;\s]\s*(-?\d+(?:\.\d+)?)\s*$/.exec(text);
    if (!match) return null;
    var lat = Number(match[1]), lng = Number(match[2]);
    return Math.abs(lat) <= 90 && Math.abs(lng) <= 180 && (lat || lng) ? { lat: lat, lng: lng } : null;
  }
  function coordsHelp(picker) {
    var coords = parseCoords(picker.querySelector("[data-barrio-coords]").value), help = picker.querySelector("[data-barrio-coords-help]");
    help.textContent = coords ? "Latitud " + coords.lat.toFixed(6) + " · Longitud " + coords.lng.toFixed(6) : "Ejemplo: 10.4236, -75.5478";
    return coords;
  }
  async function saveBarrio(picker) {
    var root = picker.closest("[data-commercial-property-entry]"), form = root.querySelector("form"), box = picker.querySelector("[data-barrio-error]"), button = picker.querySelector("[data-barrio-save]");
    box.hidden = true;
    var name = picker.querySelector('[data-barrio-field="barrio"]'), route = picker.querySelector('[data-barrio-field="ruta_asignada"]'), coords = coordsHelp(picker);
    var problem = name.value.trim().length < 3 ? [name, "Escribe el nombre del barrio."] : (!route.value ? [route, "Elige la ruta del barrio."] : (!coords ? [picker.querySelector("[data-barrio-coords]"), "Pega el enlace de Google Maps, escribe latitud y longitud o usa tu ubicación."] : null));
    if (problem) { box.textContent = problem[1]; box.hidden = false; problem[0].focus(); return; }
    button.disabled = true;
    try {
      var data = await post("commercial_property_neighborhood_save", { ticket_pk: picker.dataset.ticketPk, pais: value(control(form, "pais")), departamento: value(control(form, "departamento")), ciudad: value(control(form, "ciudad")), barrio: name.value.trim(), ruta_asignada: route.value, latitud: coords.lat, longitud: coords.lng, codigo_postal: picker.querySelector('[data-barrio-field="codigo_postal"]').value.trim() });
      var select = control(form, "barrio"), saved = data.neighborhood, option = Array.from(select.options).find(function (item) { return item.value === saved.value && item.dataset.ciudad === saved.ciudad; });
      if (!option) {
        option = new Option(saved.label, saved.value);
        ["pais", "departamento", "ciudad", "ruta_asignada", "latitud", "longitud", "codigo_postal"].forEach(function (key) { option.dataset[key] = saved[key] || ""; });
        select.add(option);
      }
      select.value = saved.value;
      picker.querySelectorAll("[data-barrio-field],[data-barrio-coords]").forEach(function (node) { node.value = ""; });
      barrioView(picker, "selected");
      select.dispatchEvent(new Event("change", { bubbles: true }));
      root._dirty = true; autosave(root);
      root.querySelector("[data-property-save-status]").textContent = data.message || "";
      picker.querySelector("[data-barrio-change]").focus();
    } catch (exception) { box.textContent = exception.message; box.hidden = false; }
    finally { button.disabled = false; }
  }
  document.addEventListener("click", function (event) {
    var picker = event.target.closest("[data-barrio-picker]");
    if (!picker) return;
    var root = picker.closest("[data-commercial-property-entry]");
    if (event.target.closest("[data-barrio-change]")) { barrioView(picker, "finder"); picker.querySelector("[data-barrio-search]").focus(); return; }
    if (event.target.closest("[data-barrio-cancel]")) { barrioView(picker, value(control(root.querySelector("form"), "barrio")) ? "selected" : "finder"); return; }
    if (event.target.closest("[data-barrio-save]")) { saveBarrio(picker); return; }
    if (event.target.closest("[data-barrio-locate]")) {
      var help = picker.querySelector("[data-barrio-coords-help]");
      if (!navigator.geolocation) { help.textContent = "Este equipo no permite tomar la ubicación: pega el enlace de Google Maps."; return; }
      help.textContent = "Tomando tu ubicación…";
      navigator.geolocation.getCurrentPosition(function (position) { picker.querySelector("[data-barrio-coords]").value = position.coords.latitude.toFixed(7) + ", " + position.coords.longitude.toFixed(7); coordsHelp(picker); },
        function () { help.textContent = "No se pudo tomar la ubicación. Permite el acceso o pega el enlace de Google Maps."; }, { enableHighAccuracy: true, timeout: 15000 });
      return;
    }
    if (event.target.closest("[data-barrio-new]")) {
      var options = cityOptions(root), routes = [];
      (options.length ? options : Array.from(control(root.querySelector("form"), "barrio").options)).forEach(function (option) { var route = option.dataset.ruta_asignada; if (route && routes.indexOf(route) === -1) routes.push(route); });
      routes.sort(function (a, b) { return a.localeCompare(b, "es", { numeric: true }); });
      var routeSelect = picker.querySelector('[data-barrio-field="ruta_asignada"]');
      routeSelect.replaceChildren(new Option("Selecciona la ruta", ""));
      routes.forEach(function (route) { routeSelect.add(new Option(route, route)); });
      picker.querySelector('[data-barrio-field="barrio"]').value = picker.querySelector("[data-barrio-search]").value.trim();
      picker.querySelector("[data-barrio-city-note]").textContent = "Queda en el catálogo de barrios de " + value(control(root.querySelector("form"), "ciudad")) + " y seleccionado para este inmueble.";
      barrioView(picker, "form"); picker.querySelector('[data-barrio-field="barrio"]').focus();
      return;
    }
    var result = event.target.closest("[data-barrio-result]");
    if (result) {
      var select = control(root.querySelector("form"), "barrio");
      select.value = result.dataset.barrioResult;
      picker.querySelector("[data-barrio-results]").replaceChildren(); picker.querySelector("[data-barrio-search]").value = "";
      barrioView(picker, "selected");
      select.dispatchEvent(new Event("change", { bubbles: true }));
      root._dirty = true; autosave(root);
    }
  });
  document.addEventListener("input", function (event) {
    var picker = event.target.closest("[data-barrio-picker]");
    if (!picker) return;
    if (event.target.matches("[data-barrio-coords]")) { coordsHelp(picker); return; }
    if (!event.target.matches("[data-barrio-search]")) return;
    var root = picker.closest("[data-commercial-property-entry]"), list = picker.querySelector("[data-barrio-results]"), needle = plain(event.target.value);
    list.replaceChildren();
    if (needle.length < 2) return;
    var found = cityOptions(root).filter(function (option) { return plain(option.textContent).indexOf(needle) !== -1; });
    found.sort(function (a, b) { return (plain(a.textContent).indexOf(needle) === 0 ? 0 : 1) - (plain(b.textContent).indexOf(needle) === 0 ? 0 : 1) || a.textContent.localeCompare(b.textContent, "es"); });
    found.slice(0, 20).forEach(function (option) {
      var item = document.createElement("li"), button = document.createElement("button"), name = document.createElement("strong"), meta = document.createElement("span");
      button.type = "button"; button.className = "cpe-owner-result"; button.setAttribute("data-barrio-result", option.value);
      name.textContent = option.textContent; meta.textContent = option.dataset.ruta_asignada ? "Ruta " + option.dataset.ruta_asignada : "";
      button.append(name, meta); item.append(button); list.append(item);
    });
    if (!found.length) { var empty = document.createElement("li"); empty.className = "csg-help"; empty.textContent = "No hay un barrio con ese nombre en esta ciudad. Regístralo con el botón de abajo."; list.append(empty); }
  });
  document.addEventListener("keydown", function (event) {
    var picker = event.key === "Enter" && event.target.closest("[data-barrio-picker]");
    if (!picker || event.target.matches("button")) return;
    event.preventDefault();
    if (event.target.matches("[data-barrio-search]")) { var first = picker.querySelector("[data-barrio-result]"); if (first) first.click(); }
    else saveBarrio(picker);
  });

  // Propietario: buscar por nombre o documento o registrarlo (CommercialPropertyOwnerService), como en el mandato.
  // Editar, actualizar o publicar desde el listado: cada petición del formulario lleva su inmueble y operación.
  function withScope(data) {
    var operation = document.querySelector("[data-property-entry-form] [data-property-operation]");
    if (operation) { data.set("operacion", operation.value); data.set("codigo_operacion", operation.form.elements.namedItem("codigo_operacion").value); }
    return data;
  }
  function post(action, values) {
    var data = new FormData(); Object.keys(values).forEach(function (name) { data.set(name, values[name]); });
    data.set("action", action); data.set("nonce", runtime.nonce || ""); withScope(data);
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: data, credentials: "same-origin" }).then(function (response) {
      return response.json().then(function (payload) {
        if (!response.ok || !payload.success) { var failure = new Error(payload.data && payload.data.message || "No se pudo completar la acción."); failure.data = payload.data || {}; throw failure; }
        return payload.data;
      });
    });
  }
  // No se publicó por el valor por m²: tarjeta con el estado de la revisión y, de cada precio, el m² del inmueble, el del
  // sector y la variación (sin muestras), en vez del mensaje de error largo.
  function priceBlocked(root, form, review) {
    var el = function (tag, className, text) { var node = document.createElement(tag); if (className) node.className = className; if (text !== undefined) node.textContent = text; return node; };
    var returned = review.estado === "devuelta";
    // Excepciones de precio: aquí mismo se corrige o se pide la revisión con su soporte. Al actualizar, todavía no se ha guardado nada.
    var ask = review.excepcion || null, updating = !!ask && ask.operacion === "actualizar", waiting = !!ask && ask.pedida;
    var card = el("section", "cpe-price-blocked" + (returned ? " is-returned" : ""));
    card.setAttribute("role", "alert");
    var head = el("div", "cpe-price-blocked-head");
    var icon = el("span", "material-symbols-outlined cpe-price-blocked-icon", returned ? "edit_note" : "hourglass_top"); icon.setAttribute("aria-hidden", "true");
    var titles = el("div");
    titles.append(el("h3", "", returned ? "Gerencia lo envió a actualizar" : ask && !waiting ? "El precio se sale del rango" : "El inmueble quedó en revisión de gerencia"),
      el("p", "", ask ? (updating ? "El cambio no se guardó" : "No se publicó") + ": su valor por m² se sale del rango permitido (" + review.limite + "). " + (review.aviso ? review.aviso + " " : "") + (waiting ? "Ya pediste la revisión: te avisamos cuando respondan." : "Corrige el dato o, si el precio es real, pide la revisión con su soporte. La aprueba otra persona.") : returned ? "No se publicó: corrige el precio o el área con Editar inmueble y vuelve a publicarlo." : "No se publicó porque su valor por m² se sale del rango permitido (" + review.limite + "). Ya avisamos a gerencia: si lo autoriza, se publica sola y te llega el aviso."));
    head.append(icon, titles, el("span", "cpe-price-blocked-pill", "Revisión #" + review.id));
    card.append(head);
    if (returned && review.respuesta) {
      var note = el("p", "cpe-price-blocked-note"); note.append(el("b", "", (review.revisor || "Gerencia") + ": "), document.createTextNode("«" + review.respuesta + "»")); card.append(note);
    }
    (review.modos || []).forEach(function (mode) {
      var row = el("div", "cpe-price-blocked-mode");
      row.append(el("p", "cpe-price-blocked-mode-title", mode.modo + " · " + mode.precio));
      var grid = el("div", "cpe-price-blocked-grid");
      [["Valor m² del inmueble", mode.m2, ""], ["Valor m² del sector", mode.sector, mode.scope], ["Variación", mode.variacion, mode.atipico ? "Fuera del rango" : "Dentro del rango"]].forEach(function (tile, index) {
        var box = el("div", "cpe-price-blocked-tile" + (index === 2 && mode.atipico ? " is-out" : ""));
        box.append(el("span", "", tile[0]), el("strong", "", tile[1])); if (tile[2]) box.append(el("small", "", tile[2]));
        grid.append(box);
      });
      row.append(grid); card.append(row);
    });
    card.append(el("p", "cpe-price-blocked-area", review.area + (updating ? ". El inmueble sigue publicado con los datos de antes." : ". Los datos y las fotos ya quedaron guardados.")));
    var actions = el("div", "cpe-price-blocked-actions");
    if (ask && !waiting) {
      var request = el("button", "csg-primary", "Pedir la revisión"); request.type = "button";
      request.dataset.priceException = review.id; request.dataset.priceExceptionModes = JSON.stringify(ask.modos || []); actions.append(request);
    }
    if (updating) {
      var fix = el("button", "csg-secondary", "Volver al formulario"); fix.type = "button";
      fix.addEventListener("click", function () { root.querySelector("[data-property-result]").hidden = true; form.hidden = false; root._dirty = true; if (window.SCMPropertyGoTo) window.SCMPropertyGoTo(root, "precio_" + ((ask.modos[0] || {}).clave || "venta")); });
      actions.append(fix);
    } else if (ask && !(Number(control(form, "ticket_pk").value) > 0)) {
      var edit = el("button", "csg-secondary", "Corregir el dato"); edit.type = "button"; edit.dataset.commercialPropertyOperation = "editar"; edit.dataset.propertyCode = form.elements.namedItem("codigo_operacion").value; actions.append(edit);
    }
    if (review.url) { var link = el("a", "csg-secondary", "Ver la revisión"); link.href = review.url; actions.append(link); }
    var pk = control(form, "ticket_pk").value, back = el("button", ask && !waiting ? "csg-secondary" : "csg-primary"); back.type = "button";
    if (Number(pk) > 0) { back.textContent = "Volver a la tarea"; back.setAttribute("data-commercial-return-case", pk); }
    else { back.textContent = "Cerrar"; back.setAttribute("data-commercial-close-property-form", ""); }
    actions.append(back); card.append(actions);
    form.hidden = true;
    var result = root.querySelector("[data-property-result]"); result.replaceChildren(card); result.hidden = false;
    result.scrollIntoView({ block: "nearest" }); root._dirty = false;
  }
  function ownerView(picker, mode) {
    picker.querySelector("[data-owner-selected]").hidden = mode !== "selected";
    picker.querySelector("[data-owner-finder]").hidden = mode !== "finder";
    picker.querySelector("[data-owner-form]").hidden = mode !== "form";
  }
  function pickOwner(picker, owner) {
    var root = picker.closest("[data-commercial-property-entry]"), select = control(root.querySelector("form"), "id_propietario");
    Array.from(select.options).forEach(function (option) { if (option.value) option.remove(); });
    select.add(new Option(owner.label, owner.id, true, true));
    select.dispatchEvent(new Event("change", { bubbles: true }));
    picker.querySelector("[data-owner-name]").textContent = owner.nombre;
    picker.querySelector("[data-owner-meta]").textContent = [owner.documento, owner.celular, owner.correo].filter(Boolean).join(" · ");
    picker.querySelector("[data-owner-results]").replaceChildren();
    picker.querySelector("[data-owner-search]").value = "";
    ownerView(picker, "selected"); error(root, "");
    if (root._definition) { root._dirty = true; autosave(root); }
  }
  function ownerField(picker, name) { return picker.querySelector('[data-owner-field="' + name + '"]'); }
  function ownerRefresh(picker) {
    var juridica = /^jur[ií]dica$/i.test(ownerField(picker, "tipo_persona").value);
    picker.querySelector("[data-owner-legal]").hidden = !juridica;
    // Departamentos del país elegido (si el país no tiene ninguno en el catálogo, se dejan todos).
    var country = ownerField(picker, "indicativo").selectedOptions[0], states = ownerField(picker, "departamento");
    var countryName = country && country.value ? (country.dataset.pais || "").toLowerCase() : "";
    var hasStates = !!countryName && Array.from(states.options).some(function (option) { return (option.dataset.pais || "").toLowerCase() === countryName; });
    Array.from(states.options).forEach(function (option) { if (option.value) option.hidden = hasStates && (option.dataset.pais || "").toLowerCase() !== countryName; });
    if (states.selectedOptions[0] && states.selectedOptions[0].hidden) states.value = "";
    var state = states.value, city = ownerField(picker, "ciudad");
    Array.from(city.options).forEach(function (option) { if (option.value) option.hidden = !!state && option.dataset.departamento !== state; });
    if (city.selectedOptions[0] && city.selectedOptions[0].hidden) city.value = "";
  }
  async function saveOwner(picker) {
    var box = picker.querySelector("[data-owner-error]"), button = picker.querySelector("[data-owner-save]"), values = { ticket_pk: picker.dataset.ticketPk };
    box.hidden = true;
    var missing = Array.from(picker.querySelectorAll("[data-owner-required]")).find(function (node) { return !node.closest("[hidden]") && !node.value.trim(); });
    if (missing) { box.textContent = "Completa " + missing.closest("div").querySelector("label").textContent.replace(" *", "") + "."; box.hidden = false; missing.focus(); return; }
    var email = ownerField(picker, "correo"); if (!email.checkValidity()) { box.textContent = "Escribe un correo válido."; box.hidden = false; email.focus(); return; }
    picker.querySelectorAll("[data-owner-field]").forEach(function (node) { if (!node.closest("[hidden]")) values[node.dataset.ownerField] = node.value.trim(); });
    button.disabled = true;
    try {
      var data = await post("commercial_property_owner_save", values);
      pickOwner(picker, data.owner); picker.querySelector("[data-owner-change]").focus();
      picker.querySelectorAll("[data-owner-field]").forEach(function (node) { node.value = node.dataset.default || ""; });
      var status = picker.closest("[data-commercial-property-entry]").querySelector("[data-property-save-status]"); if (status) status.textContent = data.message || "";
    } catch (exception) { box.textContent = exception.message; box.hidden = false; }
    finally { button.disabled = false; }
  }
  document.addEventListener("click", function (event) {
    var picker = event.target.closest("[data-owner-picker]");
    if (!picker) return;
    if (event.target.closest("[data-owner-change]")) { ownerView(picker, "finder"); picker.querySelector("[data-owner-search]").focus(); return; }
    if (event.target.closest("[data-owner-cancel]")) { ownerView(picker, control(picker.closest("form"), "id_propietario").value ? "selected" : "finder"); return; }
    if (event.target.closest("[data-owner-save]")) { saveOwner(picker); return; }
    if (event.target.closest("[data-owner-new]")) {
      // Lo que se buscó llena el nombre o el documento del registro.
      var text = picker.querySelector("[data-owner-search]").value.trim();
      if (text) ownerField(picker, /\d{4,}/.test(text) ? "documento" : "nombre").value = text;
      ownerView(picker, "form"); ownerRefresh(picker); ownerField(picker, "tipo_persona").focus(); return;
    }
    var result = event.target.closest("[data-owner-result]");
    if (result) pickOwner(picker, result._owner);
  });
  // Enter dentro del propietario no envía el formulario del inmueble: en el registro guarda el propietario.
  document.addEventListener("keydown", function (event) {
    var picker = event.key === "Enter" && event.target.closest("[data-owner-picker]");
    if (!picker || event.target.matches("button")) return;
    event.preventDefault();
    if (event.target.matches("[data-owner-field]")) saveOwner(picker);
  });
  document.addEventListener("input", function (event) {
    if (!event.target.matches("[data-owner-search]")) return;
    var picker = event.target.closest("[data-owner-picker]"), list = picker.querySelector("[data-owner-results]"), query = event.target.value.trim();
    window.clearTimeout(picker._timer);
    if (query.length < 3) { list.replaceChildren(); return; }
    picker._timer = window.setTimeout(function () {
      post("commercial_property_owner_search", { ticket_pk: picker.dataset.ticketPk, q: query }).then(function (data) {
        if (event.target.value.trim() !== query) return;
        list.replaceChildren();
        (data.items || []).forEach(function (owner) {
          var item = document.createElement("li"), button = document.createElement("button"), name = document.createElement("strong"), meta = document.createElement("span");
          button.type = "button"; button.className = "cpe-owner-result"; button.setAttribute("data-owner-result", ""); button._owner = owner;
          name.textContent = owner.nombre; meta.textContent = [owner.documento, owner.celular].filter(Boolean).join(" · ");
          button.append(name, meta); item.append(button); list.append(item);
        });
        if (!list.children.length) { var empty = document.createElement("li"); empty.className = "csg-help"; empty.textContent = "No hay propietarios con ese nombre o documento. Regístralo con el botón de abajo."; list.append(empty); }
      }).catch(function (exception) { list.replaceChildren(); var item = document.createElement("li"); item.className = "csg-help"; item.textContent = exception.message; list.append(item); });
    }, 300);
  });
  // Uso del suelo: muestra el nombre del PDF elegido.
  document.addEventListener("change", function (event) {
    var file = event.target.closest("[data-entry-file]");
    if (!file) return;
    var chosen = event.target.files && event.target.files[0];
    file.classList.toggle("has-file", !!chosen);
    file.querySelector("[data-entry-file-name]").textContent = chosen ? chosen.name : "Seleccionar el PDF";
  });
  document.addEventListener("change", function (event) {
    var picker = event.target.closest("[data-owner-picker]");
    if (picker && event.target.matches("[data-owner-field]")) ownerRefresh(picker);
  });

  // Ingresar desde cero: deja la pregunta inicial y muestra el formulario.
  document.addEventListener("click", function (event) {
    var start = event.target.closest("[data-entry-start]");
    if (!start) return;
    var root = start.closest("[data-commercial-property-entry]");
    root.querySelector("[data-entry-start-choices]").hidden = true;
    root.querySelector("[data-entry-body]").hidden = false;
    var first = root.querySelector("[data-entry-tab]"); if (first) first.focus();
  });
  document.addEventListener("change", function (event) {
    var root = event.target.closest("[data-commercial-property-entry]");
    if (root && root._definition) refresh(root);
    if (root && ["pais","departamento","ciudad","barrio","tipo_inmueble"].indexOf(event.target.name) !== -1) neighborhood(root);
    if (root && event.target.name === "modo_ingreso") { window.commercialPropertyMedia.resetDraft(root.querySelector("[data-media-embedded]")); refresh(root); }
    if (root && event.target.name === "codigo_adelantado") {
      var media = root.querySelector("[data-media-embedded]");
      window.commercialPropertyMedia.resetDraft(media);
      if (Number(event.target.value) > 0) window.commercialPropertyMedia.loadDraft(media,Number(event.target.value));
    }
  });
  document.addEventListener("input", function (event) {
    var root = event.target.closest("[data-commercial-property-entry]");
    if (root && event.target.name === "ano_construccion") refresh(root);
    if (root && event.target.matches("[data-feature-search]")) { var group = event.target.closest("[data-choice-group]"), needle = event.target.value.normalize("NFD").replace(/[\u0300-\u036f]/g,"").toLowerCase(); group.querySelectorAll("[data-choice-value]").forEach(function (button) { button.hidden = button.dataset.choiceValue.normalize("NFD").replace(/[\u0300-\u036f]/g,"").toLowerCase().indexOf(needle) === -1; }); group.querySelector("[data-feature-empty]").hidden = Array.from(group.querySelectorAll("[data-choice-value]")).some(function (button) { return !button.hidden; }); }
  });
  document.addEventListener("submit", async function (event) {
    var form = event.target;
    if (!form.matches("[data-property-entry-form]")) return;
    event.preventDefault();
    if (form._saving) return;
    var root = form.closest("[data-commercial-property-entry]");
    refresh(root); error(root, "");
    if (!form._propertySaved && invalidField(root,form)) return;
    var pending = form.querySelector("[data-operation-required]");
    if (!form._propertySaved && pending && !pending.value) { step(root,0); error(root,"Elige qué se actualizó del inmueble."); pending.focus(); return; }
    var operationNode = form.querySelector("[data-property-operation]"), operation = operationNode ? operationNode.value : "";
    var media = root.querySelector("[data-media-embedded]");
    try { window.commercialPropertyMedia.validate(media); } catch (exception) { step(root,media.closest("[data-entry-panel]").dataset.entryPanel); error(root,exception.message); return; }
    var data = new FormData(form); data.set("action", "commercial_property_entry_save"); data.set("nonce", runtime.nonce || "");
    var controls = Array.from(form.querySelectorAll("input,select,textarea,button")).concat(Array.from(root.querySelectorAll("[data-commercial-return-case]"))), disabled = controls.map(function (node) { return node.disabled; });
    var button = form.querySelector("[data-property-submit]");
    if (!button.dataset.label) button.dataset.label = button.textContent.trim();
    form._saving = true; controls.forEach(function (node) { node.disabled = true; }); button.textContent = "Guardando…";
    // Loader de la marca durante todo el guardado (datos → fotos y video → publicación), para saber cuándo terminó.
    var heading = {publicar:"Publicando el inmueble", actualizar:"Actualizando el inmueble", editar:"Guardando los cambios"}[operation] || "Guardando el inmueble";
    var loading = function (detail, icon) { if (window.SCMLoader) window.SCMLoader.show({ title: heading, detail: detail, icon: icon || "image" }); };
    var loaderFailed = false;
    loading(form._propertySaved ? "Los datos ya están guardados. Seguimos con lo que faltó." : "Guardando los datos del inmueble. No cierres esta ventana.");
    try {
      var payload;
      if (!form._propertySaved) {
        var response = await fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: data, credentials: "same-origin" });
        payload = await response.json();
        if (!response.ok || !payload.success) { var refused = new Error(payload.data && payload.data.message || "No se pudo guardar el inmueble."); refused.data = payload.data; throw refused; }
        form._propertySaved = payload.data;
        // Los datos ya quedaron en el servidor: el autoguardado de este equipo ya no hace falta.
        forgetDraft(root);
      }
      root.querySelector("[data-property-save-status]").textContent = "Datos guardados. Guardando fotos y video…";
      if (!form._mediaSaved) loading("Datos guardados. Subiendo la portada, la galería y el video…");
      if (!form._mediaSaved) { await window.commercialPropertyMedia.save(media,form._propertySaved.id_inmueble); form._mediaSaved = true; }
      payload = {data:form._propertySaved};
      root._operationSaved = true;
      var done = "Inmueble #" + payload.data.id_inmueble + " guardado con su portada, galería y video. La tarea quedó por publicar.";
      if (operation === "publicar") {
        root.querySelector("[data-property-save-status]").textContent = "Fotos guardadas. Publicando el inmueble…";
        loading("Datos y fotos guardados. Publicando el inmueble en la página web…");
        var ownerAnswer = form.elements.namedItem("solicitud_respuesta");
        done = (await post("commercial_property_publish", { ticket_pk: 0, solicitud_respuesta: ownerAnswer ? ownerAnswer.value : "" })).message;
      } else if (operation) done = form._propertySaved.message + " Fotos y video guardados.";
      form.hidden = true;
      var result = root.querySelector("[data-property-result]"); result.replaceChildren();
      var text = document.createElement("p"); text.textContent = done; result.append(text);
      var pk = control(form, "ticket_pk").value;
      var back = document.createElement("button"); back.type = "button"; back.className = "csg-primary";
      if (Number(pk) > 0) { back.textContent = "Volver a la tarea"; back.setAttribute("data-commercial-return-case", pk); }
      else { back.textContent = "Cerrar"; back.setAttribute("data-commercial-close-property-form", ""); }
      result.append(back);
      result.hidden = false; result.scrollIntoView({ block: "nearest" }); root._dirty = false;
      root.dispatchEvent(new CustomEvent("scm:task-updated", { bubbles: true, detail: { ticketPk: data.get("ticket_pk") } }));
    } catch (exception) {
      if (form._propertySaved) root._operationSaved = true;
      if (exception.data && exception.data.checks) root.dispatchEvent(new CustomEvent("cpe:checks", { bubbles: true, detail: exception.data.checks }));
      if (exception.data && exception.data.price_review && exception.data.price_review.id) {
        error(root, ""); priceBlocked(root, form, exception.data.price_review);
        root.dispatchEvent(new CustomEvent("scm:task-updated", { bubbles: true, detail: { ticketPk: data.get("ticket_pk") } }));
        return;
      }
      var failure = (form._propertySaved ? "El inmueble #" + form._propertySaved.id_inmueble + " ya tiene sus datos guardados. " + (form._mediaSaved ? "Revisa lo que falta y vuelve a intentar." : "Reintenta la multimedia sin crear otro registro.") + " " : "") + (exception.message || "No se pudo guardar el inmueble.");
      error(root, failure);
      // Que quede claro que no terminó (ni se publicó): el loader pasa a error con el mismo mensaje.
      if (window.SCMLoader) { window.SCMLoader.fail((operation === "publicar" ? "El inmueble no se publicó. " : "") + failure); loaderFailed = true; }
    }
    finally {
      if (!loaderFailed && window.SCMLoader) window.SCMLoader.hide(); controls.forEach(function (node, index) { node.disabled = form._propertySaved && !media.contains(node) && node.matches("input,select,textarea") ? true : disabled[index]; }); button.textContent = form._propertySaved ? (form._mediaSaved && operation === "publicar" ? "Reintentar publicación" : "Reintentar multimedia") : (button.dataset.label || "Guardar inmueble"); form._saving = false; }
  });
})();
