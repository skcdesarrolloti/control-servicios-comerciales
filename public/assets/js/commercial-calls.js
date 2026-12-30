(function () {
  "use strict";
  // Actividades comerciales › Llamadas. El panel reemplaza su contenido al navegar: todo se atiende por delegación.
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var lastFocus = null;
  var FILTERS = ["ll_q", "ll_medio", "ll_tema", "ll_estado", "ll_comisionista", "ll_aviso", "ll_descarte", "ll_inmediato", "ll_mes", "ll_empleado", "ll_desde", "ll_hasta", "ll_tarjeta"];

  function notify(type, message) {
    if (window.Swal) window.Swal.fire({ toast: true, position: "top-end", timer: 3200, showConfirmButton: false, icon: type, title: message });
  }
  async function request(action, data) {
    var body = data instanceof FormData ? data : new FormData();
    if (!(data instanceof FormData)) Object.keys(data || {}).forEach(function (key) { body.append(key, data[key]); });
    body.set("action", action);
    body.set("nonce", runtime.nonce || "");
    var response = await fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body, credentials: "same-origin" });
    var payload;
    try { payload = await response.json(); } catch (_error) { throw new Error("No se pudo procesar la respuesta del servidor."); }
    if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo completar la operación.");
    return payload.data || {};
  }
  function modal() { return document.getElementById("commercial-call-modal"); }
  function content() { return document.querySelector("[data-ccl-modal]"); }
  function show(html) {
    var node = modal();
    if (!node) return;
    content().innerHTML = html;
    if (!node.classList.contains("open")) {
      lastFocus = document.activeElement;
      node.classList.add("open");
      document.body.classList.add("commercial-modal-open");
    }
    var first = content().querySelector("input:not([type=hidden]):not([readonly]), select, textarea, button");
    if (first) first.focus();
    syncForm();
    // Nueva solicitud de un contacto conocido: el celular ya viene puesto, así que se revisa de una vez si tiene tareas abiertas.
    var callForm = content().querySelector("[data-ccl-form]");
    if (callForm && value(callForm, "id") === "0" && value(callForm, "celular")) lookupContact(callForm);
  }
  function closeModal() {
    var node = modal();
    if (!node) return;
    stopDictation();
    var smartBox = content().querySelector("[data-ccl-smart]");
    if (smartBox) clearShots(smartBox);
    node.classList.remove("open");
    content().innerHTML = "";
    document.body.classList.remove("commercial-modal-open");
    if (lastFocus && document.contains(lastFocus)) lastFocus.focus();
  }
  function fail(error) {
    var box = content() && content().querySelector("[data-ccl-error]");
    if (box && modal().classList.contains("open")) {
      box.textContent = error.message;
      box.hidden = false;
      box.scrollIntoView({ block: "nearest" });
    } else {
      notify("error", error.message);
    }
  }
  function open(action, data) {
    return request(action, data).then(function (result) { show(result.html || ""); }).catch(fail);
  }

  function filtersForm() { return document.querySelector("[data-ccl-filters]"); }
  function params(page) {
    var form = filtersForm();
    var values = {};
    if (form) FILTERS.forEach(function (name) { if (form.elements[name]) values[name] = form.elements[name].value; });
    values.ll_pag = String(page || 1);
    return values;
  }
  function reflectUrl(values) {
    var url = new URL(window.location.href);
    FILTERS.concat("ll_pag").forEach(function (name) {
      if (values[name] && !(name === "ll_pag" && values[name] === "1")) url.searchParams.set(name, values[name]);
      else url.searchParams.delete(name);
    });
    window.history.replaceState(window.history.state, "", url);
  }
  function refresh(page) {
    var holder = document.querySelector("[data-ccl-results]");
    if (!holder) return Promise.resolve();
    var values = params(page);
    holder.setAttribute("aria-busy", "true");
    return request("commercial_calls_list", values).then(function (result) {
      holder.innerHTML = result.html || "";
      reflectUrl(values);
    }).catch(function (error) { notify("error", error.message); }).finally(function () { holder.removeAttribute("aria-busy"); });
  }

  function value(form, name) { var field = form.elements[name]; return field ? field.value : ""; }
  // Código y presupuesto son de arriendo y venta; el precio, de captación y recaptación.
  function syncTopic(form) {
    var topic = value(form, "tema_ayuda");
    var offer = ["Arriendo", "Venta", "Arriendo o venta"].indexOf(topic) >= 0;
    var listing = topic === "Captacion" || topic === "Recaptacion";
    // Uso y factores describen a quien busca en arriendo o venta: no salen en captación ni en avalúo.
    var visible = { codigo: offer, presupuesto: offer, factores: offer, cliente: offer, captacion: listing, precio: listing, detalle: offer };
    form.querySelectorAll("[data-ccl-topic-field]").forEach(function (node) { node.hidden = !visible[node.getAttribute("data-ccl-topic-field")]; });
    syncOthers(form);
    // Tipo, destinación y barrio: obligatorios en arriendo, venta y captación (con código vienen del inmueble).
    form.querySelectorAll("[data-ccl-needed]").forEach(function (field) {
      // data-ccl-needed="oferta": solo arriendo y venta (código, presupuesto); sin valor, también captación.
      field.required = field.getAttribute("data-ccl-needed") === "oferta" ? offer : offer || listing;
      var mark = field.closest(".ccl-field") && field.closest(".ccl-field").querySelector("[data-ccl-needed-mark]");
      if (mark) mark.hidden = !field.required;
    });
    // Propósito y uso: obligatorios solo para quien busca en arriendo o venta; con «Otro» se escribe cuál.
    form.querySelectorAll("select[data-ccl-other]").forEach(function (select) {
      select.required = offer;
      showOther(form, select.name, offer && select.value === "Otro");
    });
    // Factores importantes: al menos uno en arriendo y venta; con «Otro», cuál.
    var factors = form.querySelector("[data-ccl-factors]");
    if (factors) {
      var boxes = factors.querySelectorAll("input[type=checkbox]");
      var marked = Array.prototype.some.call(boxes, function (box) { return box.checked; });
      if (boxes.length) boxes[0].setCustomValidity(offer && !marked ? "Marca al menos un factor importante." : "");
      showOther(form, "factores", offer && Array.prototype.some.call(boxes, function (box) { return box.checked && box.value === "Otro"; }));
    }
    if (form.elements.oferta) {
      form.elements.oferta.required = listing;
      if (!listing) form.elements.oferta.value = "";
      // Un resumen que ya dice para qué lo ofrece (el de la llamada) se corrige a lo elegido, como hace el servidor.
      var summary = form.elements.descripcion;
      var verb = OFFER_VERBS[value(form, "oferta")];
      if (listing && verb && summary) summary.value = summary.value.replace(/^Ofrece su inmueble para (arrendar o vender|arrendar|vender)(?=[:.])/, "Ofrece su inmueble para " + verb);
    }
    // Captación: solo tipo, destinación y barrio; el uso (y en la llamada, los factores) no se envían.
    if (listing && form.elements.uso) form.elements.uso.value = "";
    if (listing && form.matches("[data-ccl-form]")) {
      form.querySelectorAll('[name="factores_importantes[]"], [name="factores_importantes"]').forEach(function (box) { box.checked = false; });
    }
    // Tipo de cliente (comisionista, inmediato) solo se pide en arriendo y venta; en otros motivos no se envía.
    ["comisionista", "cliente_inmediato"].forEach(function (name) {
      var field = form.elements[name];
      if (!field) return;
      field.required = offer;
      if (!offer) field.value = "";
    });
    // Registrar llamada: primero se pregunta si tiene código; con código se traen sus datos, sin código se llenan a mano.
    var codeBox = form.querySelector("[data-ccl-code-field]");
    if (codeBox && form.elements.tiene_codigo) {
      var hasCode = offer && value(form, "tiene_codigo") === "Si";
      form.elements.tiene_codigo.required = offer;
      form.elements.id_inmueble.required = hasCode;
      codeBox.hidden = !hasCode;
      // Tipo, destinación y demás salen después de elegir el motivo; en arriendo o venta, cuando ya respondió si tiene código (sí o no).
      var details = form.querySelector("[data-ccl-property-fields]");
      if (details) details.hidden = topic === "" || (offer && value(form, "tiene_codigo") === "");
      if (!hasCode && form.elements.id_inmueble.value) {
        form.elements.id_inmueble.value = "";
        lockNeighborhood(form, false);
        var result = form.querySelector("[data-ccl-property-result]");
        if (result) result.hidden = true;
      }
    }
    // Primero se pregunta si cuenta con presupuesto: con Sí se pide el valor; con No queda en la descripción que falta.
    var budgetBoxes = form.querySelectorAll("[data-ccl-budget-field]");
    if (budgetBoxes.length && form.elements.tiene_presupuesto) {
      var hasBudget = offer && value(form, "tiene_presupuesto") === "Si";
      form.elements.tiene_presupuesto.required = offer;
      form.elements.presupuesto.required = hasBudget;
      budgetBoxes.forEach(function (box) { box.hidden = !hasBudget; });
      // La administración solo se pregunta en arriendo.
      var asksFee = hasBudget && topic !== "Venta";
      form.querySelector("[data-ccl-admin-field]").hidden = !asksFee;
      form.elements.incluye_administracion.required = asksFee;
      if (!hasBudget) { form.elements.presupuesto.value = ""; form.elements.presupuesto_minimo.value = ""; }
      if (!asksFee) form.elements.incluye_administracion.value = "";
      var low = Number(value(form, "presupuesto_minimo").replace(/\D/g, "")), high = Number(value(form, "presupuesto").replace(/\D/g, ""));
      form.elements.presupuesto_minimo.setCustomValidity(low && high && low > high ? "El mínimo no puede ser mayor que el máximo." : "");
    }
  }
  function showOther(form, name, shown) {
    var box = form.querySelector('[data-ccl-other-box="' + name + '"]');
    var field = form.elements[name + "_otro"];
    if (box) box.hidden = !shown;
    if (field) field.required = shown;
  }
  var PROPERTY_LABELS = { tipo_inmueble: "tipo", destinacion: "destinación", uso: "uso", barrio: "barrio" };
  // Con inmueble, el barrio es el suyo y queda fijo; sin inmueble se escoge.
  function lockNeighborhood(form, locked) {
    var field = form.elements.barrio;
    if (!field) return;
    field.readOnly = locked;
    if (locked) field.title = "Es el barrio del inmueble";
    else field.removeAttribute("title");
  }

  // Otros barrios que le sirven al cliente. «Sin preferencia» va sola: la última elección manda.
  var ANY_PLACE = "Sin preferencia";
  function othersSelect(form) { return form.querySelector('select[name="otros_barrios[]"]'); }
  function otherPlaces(form) {
    var select = othersSelect(form);
    return select && !select.closest("[hidden]") ? Array.prototype.map.call(select.selectedOptions, function (option) { return option.value; }) : [];
  }
  function keepAnyPlaceAlone(select) {
    var chosen = Array.prototype.filter.call(select.options, function (option) { return option.selected; });
    var any = chosen.filter(function (option) { return option.value === ANY_PLACE; })[0];
    if (any && chosen.length > 1) {
      if (select._anyPlace) any.selected = false;
      else chosen.forEach(function (option) { if (option !== any) option.selected = false; });
      if (window.SCMMultiSelect) window.SCMMultiSelect.refresh(select);
    }
    select._anyPlace = Array.prototype.some.call(select.options, function (option) { return option.selected && option.value === ANY_PLACE; });
  }
  // Si ya dijo que le sirve cualquier barrio no se preguntan otros; con inmueble se aclara que el barrio es el del anuncio.
  function syncOthers(form) {
    var box = form.querySelector("[data-ccl-others]");
    if (!box) return;
    var main = form.elements.barrio;
    var any = !!main && !main.readOnly && lower(main.value).trim() === lower(ANY_PLACE);
    if (any) box.hidden = true;
    othersSelect(form).disabled = any || !!linkedTask(form);
    box.querySelector("[data-ccl-others-hint]").hidden = !(main && main.readOnly);
    // ¿Busca ese mismo tipo y barrio? Solo si el barrio vino del inmueble consultado y busca en arriendo o venta.
    var ad = form.querySelector("[data-ccl-ad-field]");
    if (ad) {
      ad.hidden = !(main && main.readOnly) || ["Arriendo", "Venta", "Arriendo o venta"].indexOf(value(form, "tema_ayuda")) < 0;
      if (ad.hidden) form.elements.busca_como_anuncio.value = "";
    }
  }

  // Llenado inteligente: dictado con el reconocimiento de voz del navegador y la IA del servidor para completar el formulario.
  var Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
  var listening = null;
  // Primero lo que cambia qué campos se ven (motivo, código, presupuesto), luego el resto.
  var SMART_ORDER = ["tema_ayuda", "tiene_codigo", "id_inmueble", "tiene_presupuesto", "presupuesto", "presupuesto_minimo", "incluye_administracion", "precio", "medio", "indicativo", "celular", "cliente", "email", "celular_wsp", "tipo_inmueble", "destinacion", "uso", "barrio", "otros_barrios", "descripcion", "proposito", "comisionista", "cliente_inmediato", "mes_inmueble", "merece_ticket"];

  function smartStatus(box, text, state) {
    var status = box.querySelector("[data-ccl-smart-status]");
    if (!status) return;
    status.textContent = text;
    status.dataset.state = state || "";
  }

  // Capturas del chat (hasta 3): se pegan con Ctrl + V (scm-paste-images.js las pone en el campo), se eligen o se arrastran.
  // Se reducen en el navegador (lado mayor 1600 px, JPG 0,85) antes de subirlas; el servidor no las guarda.
  var MAX_SHOTS = 3;
  var SHOT_SIDE = 1600;
  var shotsByBox = new WeakMap();
  function shotsOf(box) {
    if (!shotsByBox.has(box)) shotsByBox.set(box, []);
    return shotsByBox.get(box);
  }
  function shrinkShot(file) {
    return new Promise(function (resolve, reject) {
      var url = URL.createObjectURL(file);
      var image = new Image();
      image.onload = function () {
        var ratio = Math.min(1, SHOT_SIDE / Math.max(image.naturalWidth, image.naturalHeight));
        var canvas = document.createElement("canvas");
        canvas.width = Math.max(1, Math.round(image.naturalWidth * ratio));
        canvas.height = Math.max(1, Math.round(image.naturalHeight * ratio));
        var context = canvas.getContext("2d", { alpha: false });
        context.fillStyle = "#fff";
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(image, 0, 0, canvas.width, canvas.height);
        URL.revokeObjectURL(url);
        canvas.toBlob(function (blob) {
          canvas.width = canvas.height = 0;
          if (blob) resolve(blob); else reject(new Error("toBlob"));
        }, "image/jpeg", 0.85);
      };
      image.onerror = function () { URL.revokeObjectURL(url); reject(new Error("load")); };
      image.src = url;
    });
  }
  function renderShots(box) {
    var list = box.querySelector("[data-ccl-smart-thumbs]");
    if (!list) return;
    var shots = shotsOf(box);
    list.innerHTML = "";
    shots.forEach(function (shot, index) {
      var item = document.createElement("li");
      var img = document.createElement("img");
      img.src = shot.url;
      img.alt = "Captura " + (index + 1);
      var remove = document.createElement("button");
      remove.type = "button";
      remove.setAttribute("data-ccl-smart-remove", String(index));
      remove.setAttribute("aria-label", "Quitar la captura " + (index + 1));
      remove.innerHTML = '<span class="material-symbols-outlined" aria-hidden="true">close</span>';
      item.appendChild(img);
      item.appendChild(remove);
      list.appendChild(item);
    });
    list.hidden = shots.length === 0;
  }
  function addShots(box, files) {
    var images = Array.prototype.filter.call(files || [], function (file) { return /^image\/(jpeg|png|webp)$/i.test(file.type || ""); });
    var skipped = (files || []).length - images.length;
    var shots = shotsOf(box);
    var room = MAX_SHOTS - shots.length;
    if (!images.length) {
      if (skipped) smartStatus(box, "Solo se aceptan imágenes JPG, PNG o WebP.", "error");
      return Promise.resolve();
    }
    if (room <= 0) { smartStatus(box, "Ya hay " + MAX_SHOTS + " capturas: quita una para agregar otra.", "error"); return Promise.resolve(); }
    var taken = images.slice(0, room);
    return Promise.all(taken.map(function (file) { return shrinkShot(file).catch(function () { return null; }); })).then(function (blobs) {
      var added = 0;
      blobs.forEach(function (blob) {
        if (!blob || shotsOf(box).length >= MAX_SHOTS) return;
        shotsOf(box).push({ blob: blob, url: URL.createObjectURL(blob) });
        added++;
      });
      renderShots(box);
      if (added < blobs.length) smartStatus(box, "No se pudo abrir una de las imágenes. Intenta con otra captura.", "error");
      else if (images.length > room || skipped) smartStatus(box, "Se agregaron " + added + " capturas (máximo " + MAX_SHOTS + ", solo JPG, PNG o WebP).", "warn");
      else smartStatus(box, added === 1 ? "Captura lista. Pulsa Completar formulario." : added + " capturas listas. Pulsa Completar formulario.", "");
    });
  }
  function removeShot(box, index) {
    var shots = shotsOf(box);
    var shot = shots.splice(index, 1)[0];
    if (shot) URL.revokeObjectURL(shot.url);
    renderShots(box);
  }
  function clearShots(box) {
    shotsOf(box).forEach(function (shot) { URL.revokeObjectURL(shot.url); });
    shotsByBox.delete(box);
  }
  function stopDictation() {
    if (listening) listening.stop();
  }
  function toggleDictation(button) {
    var box = button.closest("[data-ccl-smart]");
    var area = box.querySelector("[data-ccl-smart-text]");
    if (listening) { stopDictation(); return; }
    if (!Recognition) {
      smartStatus(box, "Este navegador no permite dictar. Usa Chrome o Edge, o escribe o pega el texto.", "error");
      return;
    }
    // Si la página prohíbe el micrófono (cabecera Permissions-Policy del servidor), el permiso del navegador no basta.
    if (document.featurePolicy && typeof document.featurePolicy.allowsFeature === "function" && !document.featurePolicy.allowsFeature("microphone")) {
      smartStatus(box, "El servidor del panel tiene bloqueado el micrófono (Permissions-Policy). Hay que permitirlo en public/.htaccess.", "error");
      return;
    }
    var recognition = new Recognition();
    recognition.lang = "es-CO";
    recognition.continuous = true;
    recognition.interimResults = true;
    var base = area.value.trim();
    recognition.onresult = function (event) {
      var finalText = "";
      var interim = "";
      for (var i = 0; i < event.results.length; i++) {
        if (event.results[i].isFinal) finalText += event.results[i][0].transcript + " ";
        else interim += event.results[i][0].transcript;
      }
      area.value = (base ? base + " " : "") + finalText.trim();
      smartStatus(box, interim ? "Escuchando: " + interim : "Escuchando… habla con normalidad.", "");
    };
    recognition.onerror = function (event) {
      var messages = {
        "not-allowed": "El micrófono está bloqueado. Revisa el permiso del sitio en el candado de la barra de direcciones y recarga la página.",
        "service-not-allowed": "Este navegador no tiene servicio de dictado (pasa en Brave, Opera o Firefox). Usa Chrome o Edge, o escribe el texto.",
        "audio-capture": "No se encontró un micrófono. Conéctalo o revisa cuál usa el equipo.",
        "network": "El dictado necesita internet y no pudo conectarse. Intenta de nuevo.",
        "no-speech": "No se escuchó nada. Pulsa Dictar y habla cerca del micrófono.",
        "aborted": "Se detuvo el dictado.",
      };
      smartStatus(box, messages[event.error] || "No se pudo dictar (" + event.error + "). Intenta de nuevo o escribe el texto.", event.error === "aborted" ? "" : "error");
    };
    recognition.onend = function () {
      listening = null;
      button.setAttribute("aria-pressed", "false");
      button.classList.remove("is-recording");
      button.querySelector("[data-ccl-dictate-label]").textContent = "Dictar";
      if (box.querySelector("[data-ccl-smart-status]").dataset.state !== "error") smartStatus(box, area.value.trim() ? "Listo. Revisa el texto y pulsa Completar formulario." : "", "");
    };
    try {
      recognition.start();
    } catch (_error) {
      smartStatus(box, "No se pudo iniciar el micrófono. Intenta de nuevo.", "error");
      return;
    }
    listening = recognition;
    button.setAttribute("aria-pressed", "true");
    button.classList.add("is-recording");
    button.querySelector("[data-ccl-dictate-label]").textContent = "Detener";
    smartStatus(box, "Escuchando… habla con normalidad.", "");
  }
  function setField(form, name, val) {
    if (name === "factores_importantes") {
      form.querySelectorAll('[name="factores_importantes[]"]').forEach(function (box) { box.checked = val.indexOf(box.value) >= 0; });
      return true;
    }
    if (name === "otros_barrios") {
      var places = othersSelect(form);
      if (!places) return false;
      Array.prototype.forEach.call(places.options, function (option) { option.selected = val.indexOf(option.value) >= 0; });
      if (window.SCMMultiSelect) window.SCMMultiSelect.refresh(places);
      return true;
    }
    var field = form.elements[name];
    if (!field || field.readOnly || field.disabled) return false;
    field.value = val;
    if (field.hasAttribute("data-ccl-auto-desc")) field.setAttribute("data-ccl-auto-desc", "0");
    if (field.value !== val) return false;
    if (field.matches && field.matches("[data-ccl-money]")) formatMoney(field);
    var label = field.closest(".ccl-field");
    if (label) {
      label.classList.add("ccl-smart-filled");
      window.setTimeout(function () { label.classList.remove("ccl-smart-filled"); }, 2400);
    }
    return true;
  }
  function smartFill(button) {
    var box = button.closest("[data-ccl-smart]");
    var form = button.closest("form");
    var text = box.querySelector("[data-ccl-smart-text]").value.trim();
    stopDictation();
    var shots = shotsOf(box);
    if (!shots.length && text.length < 15) { smartStatus(box, "Dicta o escribe un poco más de lo que dijo el cliente, o pega una captura del chat.", "error"); return; }
    var data = new FormData();
    data.append("texto", text);
    shots.forEach(function (shot, index) { data.append("capturas[]", shot.blob, "captura-" + (index + 1) + ".jpg"); });
    button.disabled = true;
    smartStatus(box, shots.length ? "Leyendo la captura…" : "Leyendo lo que dijo el cliente…", "");
    if (window.SCMLoader) window.SCMLoader.show(shots.length
      ? { icon: "ai", title: "Leyendo la captura…", detail: "La IA está leyendo el chat para completar el formulario. Puede tardar unos segundos." }
      : { icon: "ai", title: "Completando el formulario", detail: "La IA está leyendo lo que dijo el cliente." });
    request("commercial_calls_smart_fill", data).then(function (result) {
      var fields = result.campos || {};
      var touched = false;
      SMART_ORDER.concat(Object.keys(fields)).forEach(function (name, index, all) {
        if (all.indexOf(name) !== index || fields[name] === undefined) return;
        // Lo que ya respondió la persona no se cambia por «Por confirmar».
        if ((name === "comisionista" || name === "cliente_inmediato") && fields[name] === "Por confirmar" && value(form, name)) return;
        if (setField(form, name, fields[name])) {
          touched = true;
          if (name === "comisionista" && form.elements.comisionista_leido) form.elements.comisionista_leido.value = fields[name];
        }
        syncForm();
      });
      if (fields.celular) lookupContact(form);
      if (fields.id_inmueble && form.elements.id_inmueble) lookupProperty(form.elements.id_inmueble);
      var message = touched ? "Se llenó: " + (result.llenados || []).join(", ") + "." : "No se encontraron datos para llenar.";
      if ((result.faltantes || []).length) message += " Falta: " + result.faltantes.join(", ") + ".";
      if (result.aviso) message += " " + result.aviso;
      // Nombre, celular y correo se muestran tal cual para compararlos letra por letra con lo que dijo el cliente.
      if ((result.verificar || []).length) message += " Compara letra por letra: " + result.verificar.join(" · ") + ".";
      smartStatus(box, message + " Revisa todo antes de guardar.", result.aviso ? "warn" : "ok");
      ["cliente", "celular", "email"].forEach(function (name) {
        var field = form.elements[name];
        var label = field && fields[name] && field.closest(".ccl-field");
        if (label) label.classList.add("ccl-smart-check");
      });
    }).catch(function (error) {
      smartStatus(box, error.message, "error");
    }).finally(function () {
      button.disabled = false;
      if (window.SCMLoader) window.SCMLoader.hide();
    });
  }
  function lookupProperty(field) {
    var form = field.form;
    var box = form.querySelector("[data-ccl-property-result]");
    var code = field.value.replace(/\D+/g, "");
    if (!box) return;
    lockNeighborhood(form, false);
    if (!code) { box.hidden = true; return; }
    box.hidden = false;
    box.dataset.state = "";
    box.textContent = "Buscando el inmueble " + code + "…";
    request("commercial_calls_property", { codigo: code, tema: value(form, "tema_ayuda") }).then(function (result) {
      if (field.value.replace(/\D+/g, "") !== code) return;
      var filled = [];
      Object.keys(result.campos || {}).forEach(function (name) {
        var input = form.elements[name];
        if (!input) return;
        input.value = result.campos[name];
        if (input.value === result.campos[name]) filled.push(PROPERTY_LABELS[name] || name);
        if (name === "barrio") lockNeighborhood(form, true);
      });
      box.textContent = result.resumen + (filled.length ? ". Se llenó " + filled.join(", ") + "; revisa y completa lo que falte." : ". No trae datos para llenar: complétalos a mano.");
      box.dataset.state = "ok";
      // Con el barrio del inmueble ya fijo: descripción, asunto y otros barrios.
      syncForm();
    }).catch(function (error) {
      box.textContent = error.message;
      box.dataset.state = "error";
    });
  }
  // Descripción armada con los datos de la solicitud: motivo, inmueble, barrio, código, presupuesto y factores.
  // Lo del tipo de cliente (inmediato, mes, comisionista) ya queda en sus campos y no se repite aquí.
  function lower(text) { return String(text || "").toLocaleLowerCase("es-CO"); }
  function listText(items) {
    return items.length > 1 ? items.slice(0, -1).join(", ") + " y " + items[items.length - 1] : (items[0] || "");
  }
  // Captación: para qué ofrece el inmueble (lo mismo arma el servidor en CommercialCallsService::offerNote).
  var OFFER_VERBS = { "Arriendo": "arrendar", "Venta": "vender", "Arriendo o venta": "arrendar o vender" };
  function composeDescription(form) {
    // Lo mismo de una tarea abierta: la solicitud es la de la tarea y la descripción queda para lo que se quiera anotar.
    if (linkedTask(form)) return "";
    var topic = value(form, "tema_ayuda");
    var kind = lower(value(form, "tipo_inmueble"));
    var destination = lower(value(form, "destinacion"));
    var use = lower(value(form, "uso") === "Otro" ? value(form, "uso_otro").trim() : value(form, "uso"));
    var place = value(form, "barrio");
    var what = (kind || "inmueble") + (destination ? " para " + destination : "") + (use ? " (uso " + use + ")" : "") + (place ? " en " + place : "");
    var parts = [];
    var seeking = { "Arriendo": "Busca en arriendo", "Venta": "Busca para comprar", "Arriendo o venta": "Busca en arriendo o para comprar" }[topic];
    if (seeking) parts.push(seeking + ": " + what + ".");
    else if (topic === "Captacion" || topic === "Recaptacion") parts.push("Ofrece su inmueble para " + (OFFER_VERBS[value(form, "oferta")] || "arrendar o vender") + ": " + what + ".");
    else if (topic) parts.push("Motivo: " + topic + (kind || destination ? ", " + what : "") + ".");
    // En la llamada el código va tras "¿tiene código?"; en la tarea se escribe directo.
    if ((!form.elements.tiene_codigo || value(form, "tiene_codigo") === "Si") && value(form, "id_inmueble")) {
      var found = form.querySelector('[data-ccl-property-result][data-state="ok"]');
      var summary = found ? found.textContent.split(". Se llenó")[0].split(". No trae")[0] : "";
      parts.push("Pregunta por el inmueble " + value(form, "id_inmueble") + (summary ? " (" + summary + ")" : "") + ".");
    }
    if (value(form, "tiene_presupuesto") === "Si" && value(form, "presupuesto")) {
      var fee = { Si: ", con administración incluida", No: ", sin administración" }[value(form, "incluye_administracion")] || "";
      parts.push("Presupuesto: " + (value(form, "presupuesto_minimo") ? "entre $" + value(form, "presupuesto_minimo") + " y " : "") + "$" + value(form, "presupuesto") + fee + ".");
    }
    if (value(form, "precio") && (topic === "Captacion" || topic === "Recaptacion")) parts.push("Precio esperado: $" + value(form, "precio") + ".");
    var purpose = value(form, "proposito") === "Otro" ? value(form, "proposito_otro").trim() : value(form, "proposito");
    if (seeking && purpose) parts.push("Propósito: " + purpose + ".");
    var places = seeking ? otherPlaces(form) : [];
    if (places.indexOf(ANY_PLACE) >= 0) parts.push("Le sirve cualquier barrio.");
    else if (places.length) parts.push("También le sirve en: " + listText(places) + ".");
    var factors = Array.prototype.map.call(form.querySelectorAll('[name="factores_importantes[]"]:checked, [name="factores[]"]:checked'), function (box) { return lower(box.value === "Otro" ? value(form, "factores_otro").trim() : box.value); }).filter(Boolean);
    if (factors.length) parts.push("Le importa: " + listText(factors) + ".");
    return parts.join(" ");
  }
  // Asunto corto de la tarea: "Cliente para arriendo: casa en Laureles · $2.250.000" o "Captación de casa en Laureles".
  function composeSubject(form) {
    var topic = value(form, "tema_ayuda");
    var kind = lower(value(form, "tipo_inmueble")) || "inmueble";
    var place = value(form, "barrio");
    var where = kind + (place ? " en " + place : "");
    var budget = value(form, "tiene_presupuesto") === "Si" && value(form, "presupuesto") ? " · $" + value(form, "presupuesto") : "";
    var seeking = { "Arriendo": "arriendo", "Venta": "compra", "Arriendo o venta": "arriendo o compra" }[topic];
    if (seeking) return "Cliente para " + seeking + ": " + where + budget;
    var offered = { "Arriendo": " para arriendo", "Venta": " para venta", "Arriendo o venta": " para arriendo o venta" }[value(form, "oferta")] || "";
    if (topic === "Recaptacion") return "Recaptación de " + where;
    return topic ? topic + ": " + where : "";
  }
  function autoSubject(form) {
    var field = form.querySelector("[data-ccl-auto-subject]");
    if (field && field.getAttribute("data-ccl-auto-subject") === "1") field.value = composeSubject(form).slice(0, 190);
  }
  function autoDescription(form, force) {
    var area = form.querySelector("[data-ccl-auto-desc]");
    if (!area || (!force && area.getAttribute("data-ccl-auto-desc") !== "1")) return;
    area.value = composeDescription(form);
    if (force) area.setAttribute("data-ccl-auto-desc", "1");
  }

  // Contacto con tarea abierta: ¿es lo mismo que ya pidió (misma_tarea = número de la tarea) o una solicitud diferente?
  function linkedTask(form) {
    var choice = form.elements.misma_tarea;
    return !!(choice && choice.value && choice.value !== "nueva");
  }
  // Lo mismo que ya pidió: se oculta y no se envía la solicitud (se copia de su tarea); el servidor la liga sin crear otra.
  function syncLinked(form) {
    var linked = linkedTask(form);
    form.querySelectorAll("[data-ccl-linked-hide]").forEach(function (box) {
      if (linked) box.hidden = true;
      else if (box.getAttribute("data-ccl-linked-hide") === "1") box.hidden = false;
      box.querySelectorAll("input, select, textarea, button").forEach(function (field) { field.disabled = linked; });
    });
    var submit = form.querySelector('[type="submit"]');
    if (submit && value(form, "id") === "0") submit.textContent = linked ? "Guardar en la tarea #" + form.elements.misma_tarea.value : "Guardar llamada";
  }
  function renderOpenTasks(form, tasks) {
    var box = form.querySelector("[data-ccl-open-tasks]");
    if (!box) return;
    var previous = form.elements.misma_tarea ? form.elements.misma_tarea.value : "";
    box.replaceChildren();
    box.hidden = !tasks.length;
    if (tasks.length) {
      var intro = document.createElement("p");
      var strong = document.createElement("strong");
      strong.textContent = tasks.length === 1 ? "Este contacto tiene una tarea abierta. " : "Este contacto tiene " + tasks.length + " tareas abiertas. ";
      intro.append(strong, "Si volvió por otro medio con el mismo interés (por ejemplo, también lo vio en otro portal), no se crea otra tarea: la llamada queda en su historial con su medio y su hora, y la tarea recibe una nota.");
      var label = document.createElement("label");
      label.className = "ccl-field";
      var caption = document.createElement("span");
      caption.innerHTML = '¿Qué es esta solicitud? <em aria-hidden="true">*</em>';
      var select = document.createElement("select");
      select.name = "misma_tarea";
      select.required = true;
      select.add(new Option("Elige una opción", ""));
      tasks.forEach(function (task) {
        select.add(new Option("Lo mismo de la tarea #" + task.id + " · " + [task.tema, task.estado, task.responsable].filter(Boolean).join(" · "), String(task.id)));
      });
      select.add(new Option("Una solicitud diferente: crear tarea nueva", "nueva"));
      if (previous && Array.prototype.some.call(select.options, function (option) { return option.value === previous; })) select.value = previous;
      label.append(caption, select);
      box.append(intro, label);
    }
    syncForm();
  }

  // ¿Qué aviso vio?: solo si el medio es un aviso. Con uno elegido no se pregunta por qué no se sabe.
  function signSelect(form) { return form.querySelector('select[name="aviso_codigo[]"]'); }
  function syncSign(form) {
    var box = form.querySelector("[data-ccl-sign]");
    if (!box) return;
    var medios = [];
    try { medios = JSON.parse(box.getAttribute("data-medios") || "[]"); } catch (_error) {}
    var medio = form.elements.medio ? form.elements.medio.value : box.getAttribute("data-medio");
    var select = signSelect(form), reason = form.elements.aviso_pendiente, on = medios.indexOf(medio) >= 0;
    box.hidden = !on;
    var chosen = on && select.selectedOptions.length ? select.selectedOptions[0].value : "";
    select.disabled = !on;
    reason.disabled = !on || !!chosen;
    if (chosen) { reason.value = ""; clearMissing(fieldBox(reason)); }
    reason.required = on && !chosen && value(form, "id") === "0";
    // El inmueble por el que pregunta puede ser el del aviso, pero lo dice la persona: nunca se marca solo.
    var code = form.elements.id_inmueble && !form.elements.id_inmueble.disabled ? form.elements.id_inmueble.value.replace(/\D/g, "") : "";
    var same = box.querySelector("[data-ccl-sign-same]"), use = box.querySelector("[data-ccl-sign-use]");
    same.hidden = !on || !code || code === chosen;
    use.textContent = "Vio el aviso del mismo inmueble por el que pregunta (#" + code + ")";
    use.setAttribute("data-ccl-sign-use", code);
  }
  function pickSign(form, code) {
    var select = signSelect(form);
    Array.prototype.forEach.call(select.options, function (option) { option.selected = false; });
    var option = Array.prototype.find.call(select.options, function (item) { return item.value === code; });
    if (!option) { option = new Option("#" + code, code); select.add(option); }
    option.selected = true;
    if (window.SCMMultiSelect) window.SCMMultiSelect.refresh(select);
    syncForm();
    lookupSign(form);
  }
  function lookupSign(form) {
    var select = signSelect(form), result = form.querySelector("[data-ccl-sign-result]");
    var code = select && select.selectedOptions.length ? select.selectedOptions[0].value : "";
    if (!code) { delete result.dataset.state; result.textContent = "Es el aviso que lo hizo llamar, aunque pregunte por otro inmueble. Si ya no está puesto, escribe su código."; return; }
    result.textContent = "Consultando el aviso…";
    request("commercial_calls_sign", { codigo: code, id: value(form, "id") === "0" ? "" : value(form, "id"), fecha: value(form, "fecha"), hora: value(form, "hora") }).then(function (data) {
      result.textContent = data.texto; result.dataset.state = data.seguro ? "ok" : "error";
    }).catch(function (error) { result.textContent = error.message; result.dataset.state = "error"; });
  }

  // Por qué no lleva tarea: sale con «No merece tarea» en arriendo y venta, con los motivos de esa operación y lo que pide cada uno.
  function syncDiscard(form) {
    var box = form.querySelector("[data-ccl-discard-box]");
    if (!box) return;
    var topic = lower(box.getAttribute("data-topic") || value(form, "tema_ayuda"));
    var client = ["arriendo", "venta", "arriendo o venta"].indexOf(topic) >= 0;
    box.hidden = !client || value(form, "merece_ticket") !== "No" || !!linkedTask(form);
    var select = form.elements.descarte_causa;
    if (!select) return;
    Array.prototype.forEach.call(select.options, function (option) {
      var operation = lower(option.getAttribute("data-op") || "");
      option.hidden = option.disabled = !!operation && topic.indexOf(operation) < 0;
    });
    if (select.selectedOptions[0] && select.selectedOptions[0].disabled) select.value = "";
    var others = form.elements["descarte_secundarias[]"];
    var changed = false;
    if (others) Array.prototype.forEach.call(others.options, function (option) {
      var operation = lower(option.getAttribute("data-op") || "");
      var off = option.value === select.value || (!!operation && topic.indexOf(operation) < 0);
      if (option.disabled !== off) { option.disabled = off; changed = true; }
      if (off && option.selected) { option.selected = false; changed = true; }
    });
    if (changed && window.SCMMultiSelect) window.SCMMultiSelect.refresh(others);
    var chosen = select.value ? select.selectedOptions[0] : null;
    box.querySelectorAll("[data-ccl-discard-for]").forEach(function (part) { part.hidden = part.getAttribute("data-ccl-discard-for") !== select.value; });
    var guide = box.querySelector("[data-ccl-discard-guide]");
    guide.hidden = !chosen;
    if (chosen) {
      guide.querySelector("[data-guide]").textContent = chosen.getAttribute("data-guide");
      guide.querySelector("[data-plan]").textContent = chosen.getAttribute("data-plan");
    }
    box.querySelector("[data-ccl-discard-when]").hidden = ["C05", "C06"].indexOf(select.value) < 0;
    var visit = box.querySelector("[data-ccl-discard-visit]");
    visit.hidden = value(form, "descarte_visita") !== "Si";
  }
  function syncForm() {
    var form = content() && content().querySelector("[data-ccl-form]");
    if (form) {
      syncTopic(form);
      syncLinked(form);
      syncSign(form);
      syncDiscard(form);
      autoDescription(form, false);
      var box = form.querySelector("[data-ccl-pph]");
      if (box && form.elements.medio) box.hidden = form.elements.medio.value !== form.getAttribute("data-pph-medio");
      if (box && form.elements.tarjeta_pph) form.elements.tarjeta_pph.required = !box.hidden && value(form, "id") === "0";
      var month = form.querySelector("[data-ccl-month]");
      if (month) {
        month.hidden = value(form, "cliente_inmediato") !== "No";
        form.elements.mes_inmueble.required = !month.hidden;
      }
    }
    var task = content() && content().querySelector("[data-ccl-task-form]");
    if (task) {
      syncTopic(task);
      autoSubject(task);
      autoDescription(task, false);
    }
  }
  function formatMoney(field) {
    var right = field.value.slice(field.selectionStart).replace(/\D/g, "").length;
    var digits = field.value.replace(/\D/g, "").replace(/^0+(?=\d)/, "").slice(0, 15);
    var formatted = digits.replace(/\B(?=(\d{3})+(?!\d))/g, ".");
    field.value = formatted;
    var position = formatted.length;
    for (var seen = 0; position > 0 && seen < right; position--) {
      if (/\d/.test(formatted[position - 1])) seen++;
    }
    field.setSelectionRange(position, position);
  }
  function lookupContact(form) {
    var phone = value(form, "celular").replace(/\D+/g, "");
    var box = form.querySelector("[data-ccl-contact]");
    if (!box || value(form, "id") !== "0" || phone.length < 7) { if (box) box.hidden = true; if (value(form, "id") === "0") renderOpenTasks(form, []); form._lastPhone = ""; return; }
    if (form._lastPhone === phone) return;
    form._lastPhone = phone;
    request("commercial_calls_history", { celular: phone }).then(function (result) {
      if (value(form, "celular").replace(/\D+/g, "") !== phone) return;
      renderOpenTasks(form, result.abiertas || []);
      if (!result.total) { box.hidden = true; return; }
      box.replaceChildren();
      var text = document.createElement("span");
      var open = (result.abiertas || []).length;
      text.textContent = "Este número ya tiene " + result.total + (result.total === 1 ? " solicitud registrada" : " solicitudes registradas")
        + (open ? (open === 1 ? " y una tarea abierta: en Solicitud elige si es lo mismo que ya pidió o algo diferente. Esta llamada queda con su propio medio y su hora." : " y " + open + " tareas abiertas: en Solicitud elige si es lo mismo que ya pidió o algo diferente. Esta llamada queda con su propio medio y su hora.")
          : ". Esta se guardará como una solicitud nueva, con su propio medio.");
      box.append(text);
      var contact = result.contact || {};
      if (contact.cliente) {
        var use = document.createElement("button");
        use.type = "button"; use.className = "ccl-link"; use.textContent = "Usar sus datos";
        use.addEventListener("click", function () {
          ["cliente", "email", "indicativo", "celular_wsp", "usuario_wsp"].forEach(function (name) { if (form.elements[name] && contact[name]) form.elements[name].value = contact[name]; });
        });
        box.append(use);
      }
      var see = document.createElement("button");
      see.type = "button"; see.className = "ccl-link"; see.textContent = "Ver historial";
      see.addEventListener("click", function () { show(result.html); });
      box.append(see);
      box.hidden = false;
    }).catch(function () { box.hidden = true; });
  }
  function lookupCard(form) {
    var field = form.elements.tarjeta_pph;
    var result = form.querySelector("[data-ccl-card-result]");
    if (!field || !result || !field.value.trim()) return;
    request("commercial_calls_card", { tarjeta: field.value }).then(function (partner) {
      result.textContent = "Aliado: " + partner.nombre;
      result.dataset.state = "ok";
    }).catch(function (error) {
      result.textContent = error.message;
      result.dataset.state = "error";
    });
  }
  // Campos obligatorios sin llenar: cada uno queda en rojo con su mensaje y arriba sale la lista de lo que falta. Se revisa
  // campo por campo: form.querySelector(":invalid") devuelve antes el <fieldset> que lo contiene, que no muestra ningún aviso.
  function fieldBox(field) { return field.closest("[data-ccl-factors]") || field.closest(".ccl-field"); }
  function fieldName(box, field) {
    var title = box && box.querySelector("legend, label, span");
    return (title ? title.textContent : field.name).replace(/\*/g, "").trim();
  }
  function clearMissing(box) {
    if (!box || !box.classList.contains("ccl-missing")) return;
    box.classList.remove("ccl-missing");
    var text = box.querySelector("[data-ccl-missing]");
    if (text) text.remove();
    box.querySelectorAll('[aria-invalid="true"]').forEach(function (field) { field.removeAttribute("aria-invalid"); field.removeAttribute("aria-describedby"); });
  }
  function showMissing(form) {
    form.querySelectorAll(".ccl-missing").forEach(clearMissing);
    var bad = Array.prototype.filter.call(form.elements, function (field) { return field.willValidate && !field.validity.valid; });
    var errorBox = form.querySelector("[data-ccl-error]");
    if (!bad.length) return false;
    var names = [];
    bad.forEach(function (field, index) {
      var box = fieldBox(field);
      var name = fieldName(box, field);
      if (names.indexOf(name) < 0) names.push(name);
      if (!box || box.classList.contains("ccl-missing")) return;
      var text = document.createElement("small");
      text.id = "ccl-missing-" + index;
      text.className = "ccl-field-error";
      text.setAttribute("data-ccl-missing", "");
      text.textContent = field.validity.customError ? field.validationMessage
        : !field.validity.valueMissing ? (field.type === "email" ? "Escribe un correo válido." : field.validationMessage)
          : field.tagName === "SELECT" ? "Elige una opción." : "Este dato es obligatorio.";
      box.classList.add("ccl-missing");
      box.append(text);
      field.setAttribute("aria-invalid", "true");
      field.setAttribute("aria-describedby", text.id);
    });
    if (errorBox) {
      errorBox.textContent = (names.length === 1 ? "Falta completar o corregir: " : "Faltan " + names.length + " datos por completar o corregir: ") + names.join(", ") + ".";
      errorBox.hidden = false;
    }
    // Lo escondido no se puede enfocar: se va al primero que se ve; si no hay, queda el aviso de arriba.
    var first = bad.filter(function (field) { return field.getClientRects().length > 0; })[0];
    if (first) {
      first.focus({ preventScroll: true });
      // Solo se desplaza el cuerpo del popup: scrollIntoView movería también la ventana que lo contiene.
      var body = form.querySelector(".ccl-modal-body");
      var target = (fieldBox(first) || first).getBoundingClientRect();
      if (body) body.scrollTop += target.top - body.getBoundingClientRect().top - Math.max(90, body.clientHeight / 3);
    }
    notify("warning", names.length === 1 ? "Falta: " + names[0] : "Faltan " + names.length + " datos obligatorios");
    return true;
  }
  async function submit(form, action, done) {
    var button = form.querySelector('[type="submit"]');
    if (form._saving) return;
    syncForm();
    if (showMissing(form)) return;
    var errorBox = form.querySelector("[data-ccl-error]");
    if (errorBox) errorBox.hidden = true;
    form._saving = true;
    button.disabled = true;
    try {
      done(await request(action, new FormData(form)));
    } catch (error) {
      fail(error);
    } finally {
      form._saving = false;
      button.disabled = false;
    }
  }
  function openTask(id) {
    var trigger = document.createElement("button");
    trigger.type = "button";
    trigger.hidden = true;
    trigger.setAttribute("data-commercial-open-case", String(id));
    document.querySelector("[data-ccl-page]").appendChild(trigger);
    trigger.click();
    trigger.remove();
  }

  // Borrar una llamada sin tarea registrada por error: confirma, borra y deja abierto el historial del contacto si le quedan solicitudes.
  var historyReturn = "";
  function removeCall(button) {
    var id = button.getAttribute("data-ccl-delete");
    var inHistory = !!button.closest("#commercial-call-modal");
    var ask = window.Swal
      ? window.Swal.fire({ title: "¿Borrar la llamada #" + id + "?", text: "Úsalo solo si se registró por error. Se borra del listado, del historial del contacto y de las estadísticas, y no se puede deshacer.", icon: "warning", showCancelButton: true, confirmButtonText: "Sí, borrar", cancelButtonText: "Cancelar", confirmButtonColor: "#ba1a1a" }).then(function (answer) { return answer.isConfirmed; })
      : Promise.resolve(window.confirm("¿Borrar la llamada #" + id + "? No se puede deshacer."));
    ask.then(function (ok) {
      if (!ok) return;
      button.disabled = true;
      return request("commercial_calls_delete", { id: id }).then(function (result) {
        notify("success", result.message);
        refresh(1);
        if (inHistory && result.history) open("commercial_calls_history", { id: result.history });
        else if (inHistory) closeModal();
      });
    }).catch(function (error) {
      button.disabled = false;
      notify("error", error.message);
    });
  }

  document.addEventListener("click", function (event) {
    var sameSign = event.target.closest("[data-ccl-sign-use]");
    if (sameSign) { pickSign(sameSign.closest("form"), sameSign.getAttribute("data-ccl-sign-use")); return; }
    var compose = event.target.closest("[data-ccl-compose]");
    if (compose) {
      var composeForm = compose.closest("form");
      var area = composeForm.querySelector("[data-ccl-auto-desc]");
      var keep = area.getAttribute("data-ccl-auto-desc") === "0" && area.value.trim() !== "" && window.Swal
        ? window.Swal.fire({ title: "¿Reemplazar la descripción?", text: "Se cambia lo que escribiste por una descripción armada con los datos del formulario.", icon: "question", showCancelButton: true, confirmButtonText: "Reemplazar", cancelButtonText: "Cancelar" }).then(function (answer) { return answer.isConfirmed; })
        : Promise.resolve(true);
      keep.then(function (ok) { if (ok) autoDescription(composeForm, true); });
      return;
    }
    var removeShotButton = event.target.closest("[data-ccl-smart-remove]");
    if (removeShotButton) {
      removeShot(removeShotButton.closest("[data-ccl-smart]"), Number(removeShotButton.getAttribute("data-ccl-smart-remove")));
      return;
    }
    var smartButton = event.target.closest("[data-ccl-dictate],[data-ccl-smart-fill]");
    if (smartButton) {
      if (smartButton.hasAttribute("data-ccl-dictate")) toggleDictation(smartButton);
      else smartFill(smartButton);
      return;
    }
    var discard = event.target.closest("[data-ccl-discard]");
    if (discard) return void open("commercial_calls_discard", { id: discard.getAttribute("data-ccl-discard") });
    var target = event.target.closest("[data-ccl-new],[data-ccl-delete],[data-ccl-edit],[data-ccl-repeat],[data-ccl-history],[data-ccl-task],[data-ccl-close],[data-ccl-state],[data-ccl-toggle],[data-ccl-page-to],[data-ccl-clear]");
    if (!target) {
      // Abrir una tarea desde el historial la muestra en su propio modal.
      if (event.target.closest("#commercial-call-modal [data-commercial-open-case]")) closeModal();
      return;
    }
    if (target.hasAttribute("data-ccl-close")) return closeModal();
    if (target.hasAttribute("data-ccl-new")) return void open("commercial_calls_form", {});
    if (target.hasAttribute("data-ccl-delete")) return void removeCall(target);
    // Editar desde el historial vuelve al historial al guardar.
    if (target.hasAttribute("data-ccl-edit")) { historyReturn = target.closest("#commercial-call-modal") && !target.closest("[data-ccl-discard-form]") ? target.getAttribute("data-ccl-edit") : ""; return void open("commercial_calls_form", { id: target.getAttribute("data-ccl-edit") }); }
    if (target.hasAttribute("data-ccl-repeat")) return void open("commercial_calls_form", { desde_llamada: target.getAttribute("data-ccl-repeat") });
    if (target.hasAttribute("data-ccl-history")) return void open("commercial_calls_history", { id: target.getAttribute("data-ccl-history") });
    // Desde la tabla (data-ccl-pick) el servidor pregunta de qué solicitud si hay varias sin tarea.
    if (target.hasAttribute("data-ccl-task")) return void open("commercial_calls_task_form", target.hasAttribute("data-ccl-pick") ? { id: target.getAttribute("data-ccl-task"), elegir: 1 } : { id: target.getAttribute("data-ccl-task") });
    if (target.hasAttribute("data-ccl-state")) {
      var form = filtersForm();
      if (form) { form.elements.ll_estado.value = target.getAttribute("data-ccl-state"); refresh(1); }
      return;
    }
    if (target.hasAttribute("data-ccl-toggle")) {
      var select = filtersForm().elements[target.getAttribute("data-ccl-toggle")];
      var wanted = target.getAttribute("data-value");
      select.value = select.value === wanted ? "" : wanted;
      refresh(1);
      return;
    }
    if (target.hasAttribute("data-ccl-page-to")) return void refresh(Number(target.getAttribute("data-ccl-page-to")));
    if (target.hasAttribute("data-ccl-clear")) {
      filtersForm().reset();
      FILTERS.forEach(function (name) { var field = filtersForm().elements[name]; if (field) field.value = ""; });
      refresh(1);
    }
  });
  document.addEventListener("submit", function (event) {
    if (event.target.matches("[data-ccl-filters]")) { event.preventDefault(); refresh(1); return; }
    if (event.target.matches("[data-ccl-form]")) {
      event.preventDefault();
      var saved = event.target;
      submit(saved, "commercial_calls_save", function (result) {
        notify("success", result.message);
        refresh(1);
        // El barrio escogido pasa a la tarea aunque la tabla de llamadas no tenga esa columna.
        var back = historyReturn;
        historyReturn = "";
        if (result.next === "task") open("commercial_calls_task_form", { id: result.id, barrio: value(saved, "barrio"), otros_barrios: otherPlaces(saved).join(", ") });
        else if (back) open("commercial_calls_history", { id: back });
        else closeModal();
      });
      return;
    }
    if (event.target.matches("[data-ccl-discard-form]")) {
      event.preventDefault();
      var decision = event.target;
      if (event.submitter) decision.elements.operacion.value = event.submitter.value;
      submit(decision, "commercial_calls_discard_act", function (result) {
        notify("success", result.message);
        refresh(1);
        open("commercial_calls_discard", { id: value(decision, "id") });
      });
      return;
    }
    if (event.target.matches("[data-ccl-task-form]")) {
      event.preventDefault();
      submit(event.target, "commercial_calls_task_save", function (result) {
        notify("success", result.message);
        closeModal();
        refresh(1);
        if (result.open) openTask(result.id);
      });
    }
  });
  document.addEventListener("input", function (event) {
    if (event.target.matches("[data-ccl-money]")) formatMoney(event.target);
    if (event.target.closest("[data-ccl-modal]")) clearMissing(fieldBox(event.target));
    var checked = event.target.closest && event.target.closest(".ccl-smart-check");
    if (checked) checked.classList.remove("ccl-smart-check");
    // Si la persona escribe la descripción, deja de armarse sola; si la borra toda, vuelve a armarse.
    if (event.target.matches("[data-ccl-auto-desc]")) event.target.setAttribute("data-ccl-auto-desc", event.target.value.trim() === "" ? "1" : "0");
    if (event.target.matches("[data-ccl-auto-subject]")) event.target.setAttribute("data-ccl-auto-subject", event.target.value.trim() === "" ? "1" : "0");
  });
  document.addEventListener("change", function (event) {
    if (!event.target.closest("[data-ccl-modal]")) return;
    if (event.target.matches("[data-ccl-smart-files]")) {
      // Lo elegido o pegado pasa a la lista de capturas y el campo se vacía para la siguiente.
      var shotInput = event.target;
      var picked = Array.prototype.slice.call(shotInput.files || []);
      shotInput.value = "";
      addShots(shotInput.closest("[data-ccl-smart]"), picked);
      return;
    }
    clearMissing(fieldBox(event.target));
    if (event.target.name === "otros_barrios[]") keepAnyPlaceAlone(event.target);
    // Lo eligió la persona: ya no es solo lo que leyó la IA.
    if (event.target.name === "comisionista" && event.target.form.elements.comisionista_leido) event.target.form.elements.comisionista_leido.value = "";
    syncForm();
    var form = event.target.form;
    if (!form) return;
    if (event.target.name === "celular") lookupContact(form);
    if (event.target.name === "tarjeta_pph") lookupCard(form);
    if (event.target.name === "aviso_codigo[]" || ((event.target.name === "fecha" || event.target.name === "hora") && signSelect(form) && signSelect(form).selectedOptions.length)) lookupSign(form);
    if (event.target.matches("[data-ccl-property-code]")) lookupProperty(event.target);
  });
  // Arrastrar capturas a cualquier parte del recuadro del llenado inteligente.
  ["dragenter", "dragover"].forEach(function (type) {
    document.addEventListener(type, function (event) {
      var drop = event.target.closest && event.target.closest("[data-ccl-smart-drop]");
      if (!drop || !event.dataTransfer || Array.prototype.indexOf.call(event.dataTransfer.types || [], "Files") < 0) return;
      event.preventDefault();
      event.dataTransfer.dropEffect = "copy";
      drop.classList.add("is-dragging");
    });
  });
  document.addEventListener("dragleave", function (event) {
    var drop = event.target.closest && event.target.closest("[data-ccl-smart-drop]");
    if (drop && !drop.contains(event.relatedTarget)) drop.classList.remove("is-dragging");
  });
  document.addEventListener("drop", function (event) {
    var drop = event.target.closest && event.target.closest("[data-ccl-smart-drop]");
    if (!drop || !event.dataTransfer || !event.dataTransfer.files.length) return;
    event.preventDefault();
    drop.classList.remove("is-dragging");
    addShots(drop.closest("[data-ccl-smart]"), Array.prototype.slice.call(event.dataTransfer.files));
  });
  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape" && modal() && modal().classList.contains("open") && !document.querySelector(".swal2-container")) closeModal();
  });
})();
