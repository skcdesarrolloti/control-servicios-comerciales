(function () {
  "use strict";
  var body = document.body;
  var createForm = document.getElementById("precap-create-form");
  var normalize = function (text) { return text.normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase(); };
  window.PrecapUI = {
    fire: function (options) {
      return new Promise(function (resolve) {
        var dialog = document.getElementById("precap-notice");
        dialog.querySelector("h2").textContent = options.title || "Confirmar acción";
        dialog.querySelector("[data-precap-notice-text]").textContent = options.text || "";
        dialog.querySelector("[data-precap-notice-cancel]").hidden = !options.showCancelButton;
        dialog.querySelector("[data-precap-notice-confirm]").textContent = options.confirmButtonText || "Aceptar";
        dialog.returnValue = "cancel";
        dialog.addEventListener("close", function done() { dialog.removeEventListener("close", done); resolve({isConfirmed:dialog.returnValue === "confirm"}); });
        dialog.showModal();
      });
    },
    confirm: async function (text) { return (await this.fire({title:"Confirmar acción",text:text,showCancelButton:true,confirmButtonText:"Confirmar"})).isConfirmed; }
  };
  // Todas las peticiones de Precaptación. Si la sesión cambió con la página abierta (se cerró y la misma persona volvió a
  // entrar), el servidor responde 403 con un token nuevo (Module::verify): se pone en la página y se reintenta una vez, así
  // no se pierde lo escrito.
  window.PrecapFetch = async function (url, options) {
    var data = options && options.body;
    if (data instanceof FormData) data.set("empleado", body.dataset.precapEmpleado || "");
    var response = await fetch(url, options);
    if (response.status !== 403 || !(data instanceof FormData)) return response;
    var answer = null;
    try { answer = await response.clone().json(); } catch (error) { return response; }
    var nonce = answer && answer.data && answer.data.nonce;
    if (!nonce) return response;
    body.dataset.precapNonce = nonce;
    document.querySelectorAll('input[name="nonce"]').forEach(function (input) { input.value = nonce; });
    document.querySelectorAll("[data-nonce]").forEach(function (node) { node.dataset.nonce = nonce; });
    data.set("nonce", nonce);
    return fetch(url, options);
  };
  function picker(select) {
    var wrapper = document.createElement("div"); wrapper.className = "precap-picker";
    select.before(wrapper); wrapper.appendChild(select); select.classList.add("precap-native-select"); select.tabIndex = -1;
    var trigger = document.createElement("button"); trigger.type = "button"; trigger.className = "precap-picker-trigger";
    trigger.setAttribute("aria-haspopup", "dialog"); trigger.setAttribute("aria-expanded", "false");
    trigger.setAttribute("aria-labelledby", "precap-label-" + select.id.replace("precap-", ""));
    var popup = document.createElement("div"); popup.className = "precap-picker-popup"; popup.hidden = true; popup.setAttribute("role", "dialog"); popup.setAttribute("aria-label", "Seleccionar opción"); popup.id = select.id + "-options";
    trigger.setAttribute("aria-controls", popup.id);
    var search = document.createElement("input"); search.type = "search"; search.placeholder = "Buscar por nombre o código…"; search.setAttribute("aria-label", "Buscar opciones");
    var list = document.createElement("div"); list.className = "precap-picker-list";
    popup.append(search, list); wrapper.append(trigger, popup);
    function render() {
      var selected = Array.from(select.selectedOptions).filter(function (option) { return option.value; });
      trigger.textContent = selected.length ? selected.map(function (option) { return option.text; }).join(", ") : "Selecciona una opción";
      trigger.classList.toggle("has-selection", selected.length > 0);
      list.replaceChildren();
      var options = Array.from(select.options).filter(function (option) { return option.value && normalize(option.text).includes(normalize(search.value)); });
      options.slice(0, 100).forEach(function (option) {
        var button = document.createElement("button"); button.type = "button"; button.className = "precap-picker-option";
        button.textContent = (select.multiple ? (option.selected ? "☑ " : "☐ ") : "") + option.text;
        button.setAttribute("aria-pressed", String(option.selected));
        button.addEventListener("click", function () {
          if (select.multiple) option.selected = !option.selected; else select.value = option.value;
          select.dispatchEvent(new Event("change", {bubbles:true}));
          render(); if (!select.multiple) { popup.hidden = true; trigger.setAttribute("aria-expanded", "false"); trigger.focus(); }
        });
        list.appendChild(button);
      });
      if (!options.length) {
        var empty = document.createElement("p"); empty.textContent = "No hay coincidencias. Prueba otra búsqueda."; list.appendChild(empty);
        if (select.dataset.precapAddDialog) {
          var add = document.createElement("button");
          add.type = "button"; add.className = "precap-picker-add";
          add.textContent = select.dataset.precapAddDialog === "precap-add-barrio" ? "Añadir barrio" : "Añadir inmobiliaria";
          add.addEventListener("click", function () {
            popup.hidden = true; trigger.setAttribute("aria-expanded", "false");
            openCatalogDialog(select.dataset.precapAddDialog, search.value);
          });
          list.appendChild(add);
        }
      }
      if (options.length > 100) { var hint = document.createElement("p"); hint.textContent = "Hay " + options.length + " opciones. Escribe para afinar la búsqueda."; list.appendChild(hint); }
    }
    trigger.addEventListener("click", function () { var opening = popup.hidden; document.querySelectorAll(".precap-picker-popup").forEach(function (item) { item.hidden = true; item.previousElementSibling.setAttribute("aria-expanded", "false"); }); popup.hidden = !opening; trigger.setAttribute("aria-expanded", String(opening)); search.value = ""; render(); if (opening) search.focus(); });
    search.addEventListener("input", render);
    popup.addEventListener("keydown", function (event) {
      if (event.key === "Enter" && event.target === search) { event.preventDefault(); list.querySelector("button")?.click(); }
      if (event.key === "Escape") { event.preventDefault(); event.stopPropagation(); popup.hidden = true; trigger.setAttribute("aria-expanded", "false"); trigger.focus(); }
      if (["ArrowDown", "ArrowUp"].includes(event.key)) { event.preventDefault(); var items = [search].concat(Array.from(list.querySelectorAll("button"))); var index = items.indexOf(document.activeElement); items[(index + (event.key === "ArrowDown" ? 1 : -1) + items.length) % items.length].focus(); }
    });
    select.addEventListener("change", render); render();
  }
  function openCatalogDialog(id, initialName) {
    var dialog = document.getElementById(id);
    if (!dialog) return;
    var form = dialog.querySelector("[data-precap-catalog]");
    if (form && initialName) {
      var field = form.elements[form.dataset.precapCatalog];
      if (field && !field.value) {
        field.value = initialName;
        field.dispatchEvent(new Event("input", {bubbles:true}));
      }
    }
    dialog.showModal();
  }
  document.querySelectorAll("[data-precap-picker]").forEach(picker);
  // Añadir precaptación tiene el diseño de Añadir aviso: todas las secciones a la vista, y al guardar se señala el primer
  // campo que falta (en el orden del formulario), con su nombre.
  function fieldLabel(field) {
    var container = field.closest(".precap-field");
    var label = container && container.querySelector(".precap-group-label, label:not(.precap-chip)");
    return label ? label.textContent.replace(/\s*\*\s*$/, "").trim() : "dato obligatorio";
  }
  function validateForm() {
    var message = createForm.querySelector("[data-precap-message]");
    var invalid = Array.from(createForm.querySelectorAll("input[name],select[name],textarea[name]")).find(function (field) { return !field.disabled && !field.checkValidity(); });
    if (!invalid) { message.classList.remove("error"); return true; }
    message.textContent = "Revisa el campo: " + fieldLabel(invalid);
    message.classList.add("error");
    var target = invalid;
    if (invalid.matches("[data-precap-picker]")) target = invalid.parentElement.querySelector(".precap-picker-trigger");
    else if (invalid.classList.contains("scm-ms-native") && invalid.nextElementSibling) target = invalid.nextElementSibling.querySelector(".scm-ms-input") || invalid;
    (invalid.closest(".precap-field") || target).scrollIntoView({block:"center"});
    target.focus({preventScroll:true});
    return false;
  }
  function conditionalFields() {
    if (!createForm) return;
    var origin = createForm.elements.origen.value;
    var contactType = createForm.elements.tipo_contacto;
    var otherContact = createForm.elements.tipo_contacto_otro;
    if (contactType && otherContact) {
      var customContact = normalize(contactType.value) === "otro";
      otherContact.hidden = !customContact;
      otherContact.disabled = !customContact;
      otherContact.required = customContact;
      if (!customContact) otherContact.value = "";
    }
    var promoter = createForm.elements["promocionado_por[]"] || createForm.elements.promocionado_por;
    var values = promoter && promoter.selectedOptions ? Array.from(promoter.selectedOptions).map(function (option) { return option.value; }) : [promoter ? promoter.value : ""];
    var agency = values.some(function (value) { return value.toLowerCase().includes("mobiliaria"); });
    [["id_pph", origin === "Club PPH"], ["competencia", agency]].forEach(function (entry) {
      var container = createForm.querySelector('[data-precap-conditional="' + entry[0] + '"]');
      if (!container) return;
      container.hidden = !entry[1];
      // Solo los campos que se envían: el buscador del selector y el de las burbujas no son obligatorios.
      container.querySelectorAll("input[name],select[name]").forEach(function (field) {
        field.disabled = !entry[1];
        field.required = entry[1];
        if (window.SCMMultiSelect) window.SCMMultiSelect.refresh(field);
      });
    });
  }
  async function send(form, action, extra) {
    var button = form.querySelector('button[type="submit"]');
    var message = form.querySelector("[data-precap-message]");
    var data = new FormData(form);
    if (action === "precaptacion_create" && form.elements.tipo_contacto_otro && !form.elements.tipo_contacto_otro.disabled && form.elements.tipo_contacto_otro.value.trim() !== "") {
      data.set("tipo_contacto", form.elements.tipo_contacto_otro.value.trim());
      data.delete("tipo_contacto_otro");
    }
    data.set("action", action);
    data.set("nonce", body.dataset.precapNonce);
    Object.keys(extra || {}).forEach(function (key) { data.set(key, extra[key]); });
    button.disabled = true;
    message.classList.remove("error");
    message.textContent = "Guardando…";
    var loader = null;
    try {
      if (action === "precaptacion_create") {
        message.textContent = "Comprimiendo fotografías…";
        loader = window.SCMLoader;
        if (loader) loader.show({ title: "Guardando la precaptación", detail: "Comprimiendo las fotografías…", icon: "image" });
        data.delete("fotos[]");
        var photos = Array.from(form.elements["fotos[]"].files);
        for (var photo of photos) {
          var optimized = await compressPhoto(photo);
          if (optimized.size > 10 * 1024 * 1024) throw new Error("La foto " + photo.name + " sigue superando 10 MB. Guárdala como JPG o selecciona una imagen más pequeña.");
          data.append("fotos[]", optimized, optimized.name);
        }
        message.textContent = "Subiendo fotografías y guardando…";
        if (loader) loader.show({ title: "Guardando la precaptación", detail: "Subiendo las fotografías y guardando. No cierres esta ventana.", icon: "image" });
      }
      var response = await window.PrecapFetch(body.dataset.precapApi, {method:"POST", body:data, credentials:"same-origin"});
      var result = await response.json();
      if (!response.ok || !result.success) throw new Error(result.data && result.data.message || "No se pudo guardar.");
      message.textContent = result.data.message;
      return result.data;
    } catch (error) {
      message.classList.add("error");
      message.textContent = error.message;
      return null;
    } finally { button.disabled = false; if (loader) loader.hide(); }
  }
  function activeLocationValue(form, name) {
    var control = form.querySelector('[data-precap-location-control="' + name + '"]');
    if (!control) return "";
    var input = control.querySelector("[data-precap-location-input]:not(:disabled)");
    var select = control.querySelector("[data-precap-location-select]:not(:disabled)");
    return (input || select)?.value || "";
  }
  function toggleLocationMode(button) {
    var control = button.closest("[data-precap-location-control]");
    if (!control) return;
    var input = control.querySelector("[data-precap-location-input]");
    var select = control.querySelector("[data-precap-location-select]");
    var opening = input.disabled;
    input.disabled = !opening; input.hidden = !opening; input.required = opening;
    select.disabled = opening; select.hidden = opening; select.required = !opening;
    button.setAttribute("aria-expanded", String(opening));
    button.textContent = opening ? "Escoger de lista" : (button.dataset.precapLocationAdd === "pais" ? "Agregar país" : "Agregar ciudad");
    if (opening) { input.value = select.value && !Array.from(select.options).some(function (option) { return option.value === select.value && !option.hidden; }) ? select.value : ""; input.focus(); }
    else { input.value = ""; select.focus(); }
    updateCityOptions(control.closest("form"));
    scheduleCatalogLookup(control.closest("form"));
  }
  function updateCityOptions(form) {
    if (!form || form.dataset.precapCatalog !== "barrio") return;
    var country = activeLocationValue(form, "pais");
    var citySelect = form.querySelector("[data-precap-city-select]");
    if (!citySelect || citySelect.disabled) return;
    var current = citySelect.value;
    Array.from(citySelect.options).forEach(function (option) {
      if (!option.value) { option.hidden = false; return; }
      option.hidden = country !== "" && option.dataset.country !== "" && normalize(option.dataset.country) !== normalize(country);
    });
    if (current && citySelect.selectedOptions[0]?.hidden) citySelect.value = "";
  }
  async function lookupCatalog(form) {
    if (!form || form.dataset.precapCatalog !== "barrio") return;
    var status = form.querySelector('[data-precap-catalog-status="barrio"]');
    if (!status) return;
    var name = (form.elements.barrio?.value || "").trim();
    if (!name) { status.textContent = ""; status.className = ""; return; }
    var data = new FormData(form);
    data.set("action", "precaptacion_catalog_lookup");
    data.set("nonce", body.dataset.precapNonce);
    data.set("kind", "barrio");
    data.set("pais", activeLocationValue(form, "pais"));
    data.set("ciudad", activeLocationValue(form, "ciudad"));
    status.className = "is-checking";
    status.textContent = "Verificando si el barrio ya existe...";
    try {
      var response = await window.PrecapFetch(body.dataset.precapApi, {method:"POST", body:data, credentials:"same-origin"});
      var result = await response.json();
      if (!response.ok || !result.success) throw new Error(result.data?.message || "No se pudo verificar el barrio.");
      if (result.data.exists) {
        var found = result.data.option || {};
        status.className = "is-existing";
        status.textContent = "Este barrio ya existe" + (found.ciudad || found.pais ? " en " + [found.ciudad, found.pais].filter(Boolean).join(", ") : "") + ". Al guardar se seleccionará ese registro.";
      } else {
        status.className = "is-new";
        status.textContent = "No existe todavía con ese país y ciudad. Puedes crearlo al guardar.";
      }
    } catch (error) {
      status.className = "is-error";
      status.textContent = error.message;
    }
  }
  var catalogLookupTimers = new WeakMap();
  function scheduleCatalogLookup(form) {
    if (!form || form.dataset.precapCatalog !== "barrio") return;
    clearTimeout(catalogLookupTimers.get(form));
    catalogLookupTimers.set(form, setTimeout(function () { lookupCatalog(form); }, 350));
  }
  async function compressPhoto(file) {
    // Keep animation and formats that the browser cannot decode as supplied.
    if (!/^image\/(jpeg|jpg|png|webp|bmp|x-ms-bmp)$/i.test(file.type)) return file;
    var url = URL.createObjectURL(file);
    try {
      var image = new Image(); image.src = url; await image.decode();
      var ratio = Math.min(1, 1920 / Math.max(image.naturalWidth, image.naturalHeight));
      var canvas = document.createElement("canvas");
      canvas.width = Math.max(1, Math.round(image.naturalWidth * ratio));
      canvas.height = Math.max(1, Math.round(image.naturalHeight * ratio));
      var context = canvas.getContext("2d", {alpha:false});
      if (!context) return file;
      context.fillStyle = "#fff"; context.fillRect(0, 0, canvas.width, canvas.height);
      context.drawImage(image, 0, 0, canvas.width, canvas.height);
      var blob = await new Promise(function (resolve) { canvas.toBlob(resolve, "image/jpeg", 0.82); });
      canvas.width = canvas.height = 0;
      // Never enlarge a file that was already optimized.
      if (!blob || blob.size >= file.size) return file;
      return new File([blob], file.name.replace(/\.[^.]+$/, "") + ".jpg", {type:"image/jpeg",lastModified:file.lastModified});
    } catch (error) { return file; }
    finally { URL.revokeObjectURL(url); }
  }
  document.addEventListener("click", function (event) {
    if (!event.target.closest(".precap-picker")) document.querySelectorAll(".precap-picker-popup").forEach(function (item) { item.hidden = true; item.previousElementSibling.setAttribute("aria-expanded", "false"); });
    var collapse = event.target.closest("[data-precap-collapse]");
    if (collapse) {
      var filterForm = collapse.closest("form");
      var expanded = collapse.getAttribute("aria-expanded") === "true";
      collapse.setAttribute("aria-expanded", String(!expanded));
      collapse.textContent = expanded ? "Más filtros ⌄" : "Menos filtros ⌃";
      filterForm.querySelector(".precaptaciones__filtros-grid").hidden = expanded;
    }
    var exportButton = event.target.closest("[data-precap-export]");
    var contactTab = event.target.closest("[data-precap-contact-filter]");
    if (event.target.closest("[data-precaptaciones-clear-filters]")) document.querySelectorAll("[data-precap-contact-filter]").forEach(function (tab) { var active = tab.dataset.precapContactFilter === ""; tab.classList.toggle("is-active", active); tab.setAttribute("aria-pressed", String(active)); });
    if (contactTab) { var contactFilter = document.querySelector('[name="precaptaciones_estado_contacto"]'); contactFilter.value = contactTab.dataset.precapContactFilter; contactFilter.dispatchEvent(new Event("change", {bubbles:true})); }
    if (exportButton) exportCsv(exportButton);
    var open = event.target.closest("[data-precap-open]");
    if (open) {
      openCatalogDialog(open.dataset.precapOpen);
    }
    var locationAdd = event.target.closest("[data-precap-location-add]");
    if (locationAdd) toggleLocationMode(locationAdd);
    var close = event.target.closest("[data-precap-close]");
    if (close) close.closest("dialog").close();
  });
  document.addEventListener("change", function (event) {
    var catalogForm = event.target.closest("[data-precap-catalog]");
    if (catalogForm && event.target.matches("[data-precap-catalog-check]")) {
      updateCityOptions(catalogForm);
      scheduleCatalogLookup(catalogForm);
    }
    if (event.target.name === "precaptaciones_estado_contacto") document.querySelectorAll("[data-precap-contact-filter]").forEach(function (tab) { var active = tab.dataset.precapContactFilter === event.target.value; tab.classList.toggle("is-active", active); tab.setAttribute("aria-pressed", String(active)); });
    if (!event.target.matches("[data-precap-page-size]")) return;
    var panel = event.target.closest("[data-precaptaciones-panel]");
    panel.dataset.perPage = event.target.value;
    panel.querySelector("[data-precaptaciones-filters]").dispatchEvent(new Event("submit", {bubbles:true,cancelable:true}));
  });
  async function exportCsv(button) {
    var panel = button.closest("[data-precaptaciones-panel]");
    var data = new FormData(panel.querySelector("[data-precaptaciones-filters]"));
    data.set("action", "precaptaciones_exportar");
    data.set("nonce", body.dataset.precapNonce);
    data.set("mode", panel.dataset.mode);
    var status = panel.querySelector("[data-precaptaciones-status]");
    button.disabled = true;
    if (window.SCMLoader) window.SCMLoader.show({ title: "Exportando el listado", detail: "Preparamos el archivo con las precaptaciones filtradas.", icon: "pdf" });
    try {
      var response = await window.PrecapFetch(body.dataset.precapApi, {method:"POST",body:data,credentials:"same-origin"});
      if (!response.ok || !response.headers.get("content-type").includes("text/csv")) throw new Error("No se pudo exportar el listado. Recarga la página e inténtalo de nuevo.");
      var url = URL.createObjectURL(await response.blob());
      var link = document.createElement("a");
      link.href = url; link.download = "precaptaciones.csv";
      document.body.appendChild(link); link.click(); link.remove();
      setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
      status.textContent = "";
    } catch (error) { status.textContent = error.message; status.classList.add("is-error"); }
    finally { button.disabled = false; if (window.SCMLoader) window.SCMLoader.hide(); }
  }
  document.addEventListener("input", function (event) {
    var catalogForm = event.target.closest("[data-precap-catalog]");
    if (catalogForm && event.target.matches("[data-precap-catalog-check]")) {
      updateCityOptions(catalogForm);
      scheduleCatalogLookup(catalogForm);
    }
    var search = event.target.closest("[data-precap-search]");
    if (!search) return;
    var select = document.getElementById(search.dataset.precapSearch);
    if (select) Array.from(select.options).forEach(function (option) { option.hidden = !option.selected && !option.text.toLowerCase().includes(search.value.toLowerCase()); });
  });
  if (createForm) {
    createForm.addEventListener("change", conditionalFields);
    createForm.addEventListener("submit", async function (event) {
      event.preventDefault();
      if (!validateForm()) return;
      var photos = createForm.elements["fotos[]"].files;
      if (photos.length > 2 || Array.from(photos).some(function (photo) { return photo.size > 30 * 1024 * 1024; })) {
        var message = createForm.querySelector("[data-precap-message]");
        message.classList.add("error");
        message.textContent = "Adjunta una o dos fotografías de hasta 30 MB cada una. Las comprimiremos antes de subirlas.";
        return;
      }
      var result = await send(createForm, "precaptacion_create");
      if (result) {
        createForm.reset();
        createForm.elements["fotos[]"].dispatchEvent(new Event("change"));
        conditionalFields();
        createForm.querySelectorAll("[data-precap-picker]").forEach(function (select) { select.dispatchEvent(new Event("change")); });
        createForm.querySelector("[data-precap-message]").textContent = "";
        // Añadir precaptación es su propia página: al guardar se muestra el aviso con Mis precaptaciones y Registrar otra.
        var success = document.querySelector("[data-precap-success]");
        if (success) {
          success.querySelector("[data-precap-success-title]").textContent = "Precaptación #" + result.id + " registrada";
          success.querySelector("[data-precap-success-text]").textContent = (result.message || "Precaptación registrada correctamente.") + " Quedó a tu cargo para llamar al contacto y registrar el resultado.";
          createForm.hidden = true;
          success.hidden = false;
          success.scrollIntoView({block:"start"});
          success.querySelector("[data-precap-success-title]").focus();
          var count = document.querySelector("[data-precap-mine-count]");
          var current = count ? parseInt(count.textContent.replace(/\D/g, ""), 10) : NaN;
          if (count && !isNaN(current)) count.textContent = (current + 1).toLocaleString("es-CO") + " a tu cargo";
        }
      }
    });
    document.addEventListener("click", function (event) {
      if (!event.target.closest("[data-precap-again]")) return;
      document.querySelector("[data-precap-success]").hidden = true;
      createForm.hidden = false;
      createForm.scrollIntoView({block:"start"});
      var first = createForm.querySelector('[data-precap-section="0"] .precap-picker-trigger, [data-precap-section="0"] input');
      if (first) first.focus();
    });
    conditionalFields();
    createForm.elements["fotos[]"].addEventListener("change", function () {
      var preview = createForm.querySelector("[data-precap-photo-preview]");
      preview.querySelectorAll("img").forEach(function (img) { URL.revokeObjectURL(img.src); }); preview.replaceChildren();
      Array.from(this.files).slice(0, 2).forEach(function (file) { var item = document.createElement("div"); item.className = "csg-preview"; var image = document.createElement("img"); image.src = URL.createObjectURL(file); image.alt = file.name; var name = document.createElement("span"); name.textContent = file.name; item.append(image, name); preview.appendChild(item); });
    });
  }
  document.querySelectorAll("[data-precap-catalog]").forEach(function (form) {
    updateCityOptions(form);
    form.addEventListener("submit", async function (event) {
      event.preventDefault();
      var kind = form.dataset.precapCatalog;
      var result = await send(form, "precaptacion_catalog_create", {kind:kind});
      if (!result || !createForm) return;
      var target = kind === "barrio" ? createForm.elements.barrio : createForm.elements["competencia[]"];
      if (target) {
        var option = Array.from(target.options).find(function (item) { return item.value === result.option.value; });
        if (!option) { option = new Option(result.option.label, result.option.value); target.appendChild(option); }
        if (kind === "barrio") target.value = result.option.value; else option.selected = true;
        target.dispatchEvent(new Event("change", {bubbles:true}));
        if (window.SCMMultiSelect) window.SCMMultiSelect.refresh(target);
      }
      createForm.querySelector("[data-precap-message]").classList.remove("error");
      createForm.querySelector("[data-precap-message]").textContent = result.message;
      form.closest("dialog").close();
    });
  });

  // «Ver tarea»: la abre el panel en la ventana de la tarea (commercial-dashboard.js, SCMOpenCase). Fuera del panel, el
  // enlace sigue en esta misma pestaña.
  document.addEventListener('click', function (event) {
    var link = event.target.closest('[data-precap-open-task]');
    if (!link || event.ctrlKey || event.metaKey || event.shiftKey) return;
    var parentPanel = null;
    try { parentPanel = window.parent !== window && typeof window.parent.SCMOpenCase === 'function' ? window.parent : null; } catch (_error) { parentPanel = null; }
    if (!parentPanel) return;
    event.preventDefault();
    window.parent.postMessage({type: 'scm-open-task', pk: link.dataset.precapOpenTask}, window.location.origin);
  });

  // Trasladar una precaptación a otra persona (LegacyPanel::render_transfer_modal → Module::transfer).
  document.addEventListener('submit', async function (event) {
    var form = event.target.closest('[data-precap-transfer-form]');
    if (!form) return;
    event.preventDefault();
    var button = form.querySelector('[type="submit"]');
    var message = form.querySelector('[data-precaptaciones-form-message]');
    button.disabled = true;
    message.className = 'precaptaciones-precap-modal__message';
    message.textContent = '';
    try {
      var response = await window.PrecapFetch(body.dataset.precapApi, {method:'POST', credentials:'same-origin', body:new FormData(form)});
      var payload = await response.json();
      if (!response.ok || !payload.success) throw new Error(payload.data && payload.data.message || 'No se pudo trasladar la precaptación.');
      await window.PrecapUI.fire({icon:'success', title:'Precaptación trasladada', text:payload.data.message});
      var modal = form.closest('.precaptaciones-precap-modal');
      modal.hidden = true;
      document.body.classList.remove('precaptaciones-precap-modal-open');
      document.querySelector('[data-precaptaciones-filters]').dispatchEvent(new Event('submit', {bubbles:true, cancelable:true}));
    } catch (error) {
      message.className = 'precaptaciones-precap-modal__message is-error';
      message.textContent = error.message;
    } finally {
      button.disabled = false;
    }
  });
  // Pendientes por contactar y por determinar: aquí se abre con el botón del encabezado (al entrar al panel sale en el Inicio).
  var pendingDialog = document.querySelector("[data-precap-pending]");
  async function pendingPost(action, extra) {
    var data = new FormData();
    data.set("action", action);
    data.set("nonce", body.dataset.precapNonce || "");
    data.set("mode", pendingDialog.dataset.precapPendingMode || "mis");
    Object.keys(extra || {}).forEach(function (key) { data.set(key, extra[key]); });
    var response = await window.PrecapFetch(body.dataset.precapApi, {method:"POST", credentials:"same-origin", body:data});
    var payload = await response.json();
    if (!response.ok || !payload.success) throw new Error(payload.data && payload.data.message || "No se pudo consultar los pendientes.");
    return payload.data;
  }
  async function refreshPending() {
    var target = pendingDialog.querySelector("[data-precap-pending-body]");
    target.setAttribute("aria-busy", "true");
    try {
      var result = await pendingPost("precaptaciones_pendientes");
      target.innerHTML = result.html;
      pendingDialog.dataset.precapPendingTotal = String(result.total);
      document.querySelectorAll("[data-precap-pending-count]").forEach(function (badge) { badge.textContent = Number(result.total).toLocaleString("es-CO"); });
    } catch (error) { /* Se conserva el resumen que ya se mostraba. */ }
    finally { target.removeAttribute("aria-busy"); }
  }
  function applyPendingFilter(spec) {
    var panel = document.querySelector("[data-precaptaciones-panel]");
    var form = panel && panel.querySelector("[data-precaptaciones-filters]");
    if (!form) return;
    var cut = spec.indexOf(":");
    var kind = spec.slice(0, cut), value = spec.slice(cut + 1);
    var set = function (name, val) { var field = form.elements[name]; if (field) { field.value = val; if (window.SCMMultiSelect && field.multiple) window.SCMMultiSelect.refresh(field); } };
    ["precaptaciones_estado_contacto", "precaptaciones_agenda", "precaptaciones_pendientes", "precaptaciones_funcionario", "precaptaciones_id"].forEach(function (name) { set(name, ""); });
    if (kind === "estado") set("precaptaciones_estado_contacto", value);
    if (kind === "agenda") set("precaptaciones_agenda", value);
    if (kind === "pendientes") set("precaptaciones_pendientes", "1");
    if (kind === "funcionario") { set("precaptaciones_funcionario", value); set("precaptaciones_pendientes", "1"); }
    pendingDialog.close();
    form.elements.precaptaciones_estado_contacto.dispatchEvent(new Event("change", {bubbles:true}));
    panel.scrollIntoView({block:"start", behavior:"smooth"});
  }
  // Acciones masivas del resumen (solo administradores): van en tandas hasta terminar, con el loader de la marca.
  var BULK = {
    purge: {
      action: "precaptaciones_depurar_antiguas", done: "closed", title: "Marcar como no efectivas", working: "Depurando precaptaciones antiguas",
      ask: function (n) { return "Se cerrarán " + n + " precaptaciones abiertas registradas antes del 1 de enero de 2026, con el motivo «No efectiva: registro anterior a 2026». Las que ya tienen tarea no se tocan. Cada una conserva su historial y se puede reabrir después. ¿Continuar?"; },
      confirm: function (n) { return "Sí, marcar " + n; },
      ok: function (n) { return n + " precaptaciones quedaron como no efectivas."; },
      left: " no se pudieron cerrar y deben revisarse una por una."
    },
    link: {
      action: "precaptaciones_vincular_tareas", done: "linked", title: "Vincular captaciones hechas desde Llamadas", working: "Vinculando precaptaciones con su tarea",
      ask: function (n) { return n + " precaptaciones tienen una tarea de captación creada desde Llamadas con su mismo celular o correo. Quedarán «Convertida a tarea», con esa tarea vinculada y una nota en su historial. ¿Continuar?"; },
      confirm: function (n) { return "Sí, vincular " + n; },
      ok: function (n) { return n + " precaptaciones quedaron vinculadas con su tarea."; },
      left: " no se pudieron vincular."
    },
    reassign: {
      action: "precaptaciones_repartir_retirados", done: "moved", title: "Repartir pendientes de retirados", working: "Repartiendo precaptaciones",
      ask: function (n) { return "Las " + n + " precaptaciones abiertas de funcionarios retirados pasarán a consultores/as activos: las de arriendo a los de arriendo y las de venta a los de venta, siempre a quien tenga menos pendientes. Cada cambio queda en el historial. ¿Continuar?"; },
      confirm: function (n) { return "Sí, repartir " + n; },
      ok: function (n) { return n + " precaptaciones quedaron con su nuevo responsable."; },
      left: " no se pudieron repartir porque no hay consultor/a activo de ese negocio; asígnalas una por una."
    }
  };
  async function runBulk(kind, button, extra) {
    var spec = typeof kind === "string" ? BULK[kind] : kind;
    var count = Number(button.dataset.count || "0").toLocaleString("es-CO");
    var answer = await window.PrecapUI.fire({icon: "warning", title: spec.title, showCancelButton: true, cancelButtonText: "Cancelar", confirmButtonText: spec.confirm(count), text: spec.ask(count)});
    if (!answer.isConfirmed) return;
    var done = 0, result = null;
    button.disabled = true;
    try {
      do {
        if (window.SCMLoader) window.SCMLoader.show({title: spec.working, detail: done.toLocaleString("es-CO") + " de " + count + " listas. No cierres esta ventana.", icon: "pdf"});
        result = await pendingPost(spec.action, extra);
        done += Number(result[spec.done] || 0);
      } while (Number(result.remaining || 0) > 0 && Number(result[spec.done] || 0) > 0);
      if (window.SCMLoader) window.SCMLoader.hide();
      var rest = Number(result.remaining || 0) + Number(result.skipped || 0);
      await window.PrecapUI.fire({icon: "success", title: "Listo", text: spec.ok(done.toLocaleString("es-CO")) + (rest > 0 ? " " + rest.toLocaleString("es-CO") + spec.left : "")});
    } catch (error) {
      if (window.SCMLoader) window.SCMLoader.hide();
      await window.PrecapUI.fire({icon: "error", title: "No se completó", text: (done ? done.toLocaleString("es-CO") + " quedaron listas. " : "") + error.message});
    } finally {
      button.disabled = false;
      if (!pendingDialog.open) pendingDialog.showModal();
      await refreshPending();
      var form = document.querySelector("[data-precaptaciones-filters]");
      if (form) form.dispatchEvent(new Event("submit", {bubbles:true, cancelable:true}));
    }
  }
  if (pendingDialog) {
    // Se abre con el botón Pendientes; solo al entrar al panel se abre por su cuenta (Inicio, HomeView).
    document.addEventListener("click", function (event) {
      if (event.target.closest("[data-precap-pending-open]")) { pendingDialog.showModal(); refreshPending(); return; }
      if (!pendingDialog.contains(event.target)) return;
      if (event.target === pendingDialog || event.target.closest("[data-precap-pending-close]")) { pendingDialog.close(); return; }
      var filter = event.target.closest("[data-precap-pending-filter]");
      if (filter) { applyPendingFilter(filter.dataset.precapPendingFilter); return; }
      var purge = event.target.closest("[data-precap-purge-old]");
      if (purge) { runBulk("purge", purge); return; }
      var link = event.target.closest("[data-precap-link-tasks]");
      if (link) { runBulk("link", link); return; }
      var reassign = event.target.closest("[data-precap-reassign-retired]");
      if (reassign) { runBulk("reassign", reassign); return; }
      var from = event.target.closest("[data-precap-reassign-from]");
      if (from) {
        var form = pendingDialog.querySelector("[data-precap-reassign-form]");
        if (!form) return;
        form.elements.de.value = from.dataset.precapReassignFrom;
        form.scrollIntoView({block: "center", behavior: "smooth"});
        form.elements.para.focus();
      }
    });
    document.addEventListener("submit", function (event) {
      var form = event.target.closest("[data-precap-reassign-form]");
      if (!form) return;
      event.preventDefault();
      var option = form.elements.de.selectedOptions[0];
      if (!option) return;
      var scope = form.elements.cuales.value;
      var count = Number(scope === "por_contactar" ? option.dataset.contact : scope === "por_determinar" ? option.dataset.decide : option.dataset.total) || 0;
      var who = option.textContent.replace(/\s*\([\d.,]+\)\s*$/, "");
      var target = form.elements.para.value ? form.elements.para.selectedOptions[0].textContent.replace(/^Todas a /, "") : "";
      var button = form.querySelector('[type="submit"]');
      button.dataset.count = String(count);
      runBulk({
        action: "precaptaciones_redistribuir", done: "moved", title: "Redistribuir pendientes", working: "Redistribuyendo precaptaciones",
        ask: function (n) { return "Hasta " + n + " precaptaciones de " + who + " (" + form.elements.cuales.selectedOptions[0].textContent.toLowerCase() + ") pasarán " + (target ? "a " + target : "a consultores/as activos: las de arriendo a los de arriendo y las de venta a los de venta, a quien tenga menos pendientes") + ". Cada cambio queda en el historial. ¿Continuar?"; },
        confirm: function () { return "Sí, redistribuir"; },
        ok: function (n) { return n + " precaptaciones quedaron con su nuevo responsable."; },
        left: " no se pudieron pasar (no hay consultor/a activo de ese negocio o ya tienen tarea); asígnalas una por una."
      }, button, {de: form.elements.de.value, cuales: scope, para: form.elements.para.value});
    });
  }
  // Guía de uso del módulo.
  document.addEventListener("click", function (event) {
    var guide = document.querySelector("[data-precap-guide]");
    if (!guide) return;
    if (event.target.closest("[data-precap-guide-open]")) { guide.showModal(); return; }
    if (event.target === guide || event.target.closest("[data-precap-guide-close]")) guide.close();
  });
})();
