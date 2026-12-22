/*
 * Selección múltiple con burbujas para todo el panel: cada <select multiple> visible se muestra como las opciones
 * elegidas en burbujas (con × para quitarlas) y un buscador para agregar más. El <select> original sigue en el
 * formulario (oculto pero válido para reportValidity), así que los formularios lo envían y leen igual que antes.
 * Se salta los que ya tienen su propia interfaz: ocultos (tarjetas del ingreso del inmueble, precaptación), Select2
 * del calendario o con data-no-chips.
 * Cada <option> puede traer data-chip (texto corto de su burbuja; el completo queda de tooltip) y data-detail (segunda
 * línea en la lista, que también se busca). Con data-close-on-pick la lista se cierra al elegir.
 * Con data-allow-create el buscador ofrece «Agregar …» cuando lo escrito no está en la lista (sin tildes ni mayúsculas),
 * así nunca se repite una opción; el servidor debe aceptar y crear el valor nuevo.
 * Con data-empty="…" cambia el texto de cuando no hay coincidencias (una lista que se busca en el servidor dice «Buscando…»).
 * Con data-max="1" se elige una sola (la nueva reemplaza a la anterior).
 */
(function () {
  "use strict";
  if (window.SCMMultiSelect) return;
  var counter = 0;

  function plain(text) { return String(text || "").normalize("NFD").replace(/[̀-ͯ]/g, "").toLowerCase().trim(); }

  function skip(select) {
    if (select.dataset.scmMs || select.hasAttribute("data-no-chips") || select.hidden) return true;
    if (select.classList.contains("cpe-native-choice") || select.classList.contains("select2-hidden-accessible") || select.hasAttribute("data-select2-id")) return true;
    if (select.closest("[data-no-chips], #commercial-calendar, .scm-calendar, .fc")) return true;
    return window.getComputedStyle(select).display === "none";
  }

  function enhance(select) {
    if (skip(select)) return;
    var id = "scm-ms-" + (++counter);
    select.dataset.scmMs = id;
    var box = document.createElement("div");
    box.className = "scm-ms";
    box.innerHTML = '<div class="scm-ms-field"><ul class="scm-ms-chips" aria-live="polite"></ul>' +
      '<input type="text" class="scm-ms-input" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="' + id + '-list" autocomplete="off"></div>' +
      '<ul class="scm-ms-list" id="' + id + '-list" role="listbox" aria-multiselectable="true" hidden></ul>';
    select.insertAdjacentElement("afterend", box);
    select.classList.add("scm-ms-native");
    select.tabIndex = -1;
    select.setAttribute("aria-hidden", "true");
    var chips = box.querySelector(".scm-ms-chips"), input = box.querySelector(".scm-ms-input"), list = box.querySelector(".scm-ms-list");
    var label = select.id ? document.querySelector('label[for="' + CSS.escape(select.id) + '"]') : null;
    if (label) { input.id = id + "-input"; label.setAttribute("for", input.id); select.dataset.scmMsLabel = select.id; }
    input.setAttribute("aria-label", label ? label.textContent.trim() : "Seleccionar opciones");
    var active = -1;
    var creatable = select.hasAttribute("data-allow-create");

    function options() { return Array.prototype.filter.call(select.options, function (option) { return option.value !== "" && !option.disabled; }); }
    function changed() { select.dispatchEvent(new Event("input", { bubbles: true })); select.dispatchEvent(new Event("change", { bubbles: true })); }
    // Con data-max="N" no se eligen más de N: la nueva reemplaza a la más antigua (data-max="1", una sola).
    function setSelected(option, on) {
      option.selected = on;
      var max = Number(select.getAttribute("data-max")) || 0;
      if (on && max > 0) {
        var others = options().filter(function (item) { return item.selected && item !== option; });
        while (others.length >= max) others.shift().selected = false;
      }
      render(); changed();
    }

    function render() {
      chips.replaceChildren();
      options().filter(function (option) { return option.selected; }).forEach(function (option) {
        var chip = document.createElement("li"), remove = document.createElement("button");
        chip.className = "scm-ms-chip";
        chip.textContent = option.dataset.chip || option.textContent.trim();
        if (option.dataset.chip) chip.title = option.textContent.trim();
        remove.type = "button"; remove.className = "scm-ms-remove"; remove.textContent = "×";
        remove.setAttribute("aria-label", "Quitar " + option.textContent.trim());
        remove.disabled = select.disabled;
        remove.addEventListener("click", function (event) { event.stopPropagation(); setSelected(option, false); input.focus(); });
        chip.append(remove); chips.append(chip);
      });
      var count = options().filter(function (option) { return option.selected; }).length;
      input.placeholder = count ? (select.getAttribute("data-max") === "1" ? "Cambiar…" : creatable ? "Buscar o escribir otra…" : "Agregar otra…") : (select.dataset.placeholder || (creatable ? "Buscar o escribir una nueva…" : "Buscar y seleccionar…"));
      input.disabled = select.disabled;
      box.classList.toggle("is-disabled", select.disabled);
      if (!list.hidden) fill();
    }

    function fill() {
      var term = plain(input.value), items = options().filter(function (option) { return !option.selected && (!term || plain(option.textContent + " " + (option.dataset.detail || "")).indexOf(term) !== -1); });
      list.replaceChildren();
      var typed = input.value.trim().replace(/\s+/g, " "), same = typed ? options().filter(function (option) { return plain(option.textContent) === term || plain(option.value) === term; })[0] : null;
      if (creatable && typed && same && same.selected) {
        var already = document.createElement("li"); already.className = "scm-ms-empty";
        already.textContent = "«" + same.textContent.trim() + "» ya está agregada.";
        list.append(already);
      }
      var create = null;
      if (creatable && typed && !same) {
        create = document.createElement("li");
        create.className = "scm-ms-option scm-ms-create"; create.id = id + "-new"; create.setAttribute("role", "option"); create.setAttribute("aria-selected", "false");
        create.textContent = "Agregar «" + typed + "»";
        create.addEventListener("mousedown", function (event) { event.preventDefault(); });
        create.addEventListener("click", function () { add(typed); });
        create._create = typed;
      }
      if (!items.length && !list.children.length && !create) {
        var empty = document.createElement("li"); empty.className = "scm-ms-empty";
        empty.textContent = options().length && options().every(function (option) { return option.selected; }) ? "Ya elegiste todas las opciones." : (select.dataset.empty || "Sin coincidencias.");
        list.append(empty);
      }
      items.forEach(function (option, index) {
        var item = document.createElement("li");
        item.className = "scm-ms-option"; item.id = id + "-opt-" + index; item.setAttribute("role", "option"); item.setAttribute("aria-selected", "false");
        item.textContent = option.textContent.trim();
        if (option.dataset.detail) { var detail = document.createElement("small"); detail.className = "scm-ms-detail"; detail.textContent = option.dataset.detail; item.append(detail); }
        item.addEventListener("mousedown", function (event) { event.preventDefault(); });
        item.addEventListener("click", function () { pick(item); if (list.hidden) input.blur(); else input.focus(); });
        item._option = option;
        list.append(item);
      });
      if (create) list.append(create);
      highlight(Math.min(active, items.length - 1));
    }
    function add(name) {
      var option = document.createElement("option");
      option.value = name; option.textContent = name;
      select.append(option);
      input.value = ""; setSelected(option, true); input.focus(); open();
    }
    function pick(item) { if (item._create) add(item._create); else { input.value = ""; setSelected(item._option, true); if (select.hasAttribute("data-close-on-pick")) close(); else open(); } }
    function highlight(index) {
      var items = list.querySelectorAll(".scm-ms-option");
      active = items.length ? Math.max(0, index) : -1;
      items.forEach(function (item, i) { item.classList.toggle("is-active", i === active); });
      if (active >= 0) { input.setAttribute("aria-activedescendant", items[active].id); reveal(items[active]); }
      else input.removeAttribute("aria-activedescendant");
    }
    // Solo se desplaza la lista: scrollIntoView movía también el modal que la contiene (y lo dejaba corrido sin poder cerrarlo).
    function reveal(item) {
      if (item.offsetTop < list.scrollTop) list.scrollTop = item.offsetTop;
      else if (item.offsetTop + item.offsetHeight > list.scrollTop + list.clientHeight) list.scrollTop = item.offsetTop + item.offsetHeight - list.clientHeight;
    }
    function open() { if (select.disabled) return; list.hidden = false; input.setAttribute("aria-expanded", "true"); box.classList.add("is-open"); active = 0; fill(); place(); }
    // Dentro de un modal con scroll la lista no debe quedar cortada: se abre hacia arriba si abajo no cabe y se ajusta su alto.
    function place() {
      var field = box.querySelector(".scm-ms-field").getBoundingClientRect();
      var top = 0, bottom = window.innerHeight;
      for (var node = box.parentElement; node && node !== document.body; node = node.parentElement) {
        var style = window.getComputedStyle(node);
        if (/(auto|scroll|hidden|clip)/.test(style.overflowY)) {
          var rect = node.getBoundingClientRect();
          top = Math.max(top, rect.top); bottom = Math.min(bottom, rect.bottom);
        }
      }
      var below = bottom - field.bottom - 12, above = field.top - top - 12;
      var up = below < 200 && above > below;
      box.classList.toggle("is-up", up);
      list.style.maxHeight = Math.max(120, Math.min(240, up ? above : below)) + "px";
    }
    function close() { list.hidden = true; input.setAttribute("aria-expanded", "false"); box.classList.remove("is-open"); input.value = ""; }

    box.querySelector(".scm-ms-field").addEventListener("click", function () { input.focus(); open(); });
    input.addEventListener("focus", open);
    input.addEventListener("input", function () { active = 0; open(); });
    input.addEventListener("blur", function () { window.setTimeout(close, 120); });
    input.addEventListener("keydown", function (event) {
      var items = list.querySelectorAll(".scm-ms-option");
      if (event.key === "ArrowDown") { event.preventDefault(); if (list.hidden) open(); else highlight(Math.min(active + 1, items.length - 1)); }
      else if (event.key === "ArrowUp") { event.preventDefault(); highlight(Math.max(active - 1, 0)); }
      else if (event.key === "Enter") { if (!list.hidden && items[active]) { event.preventDefault(); pick(items[active]); } }
      else if (event.key === "Escape") { if (!list.hidden) { event.preventDefault(); event.stopPropagation(); close(); } }
      else if (event.key === "Backspace" && input.value === "") {
        var chosen = options().filter(function (option) { return option.selected; });
        if (chosen.length) setSelected(chosen[chosen.length - 1], false);
      }
    });
    // Otros scripts cambian la selección (autoguardado, llenado inteligente, reset del formulario): se vuelve a pintar.
    select.addEventListener("change", function () { box.classList.remove("is-invalid"); render(); });
    if (select.form) select.form.addEventListener("reset", function () { window.setTimeout(render, 0); });
    new MutationObserver(render).observe(select, { childList: true, subtree: true, attributes: true, attributeFilter: ["disabled"] });
    select.addEventListener("invalid", function () { box.classList.add("is-invalid"); input.focus(); });
    select._scmMsRender = render;
    render();
  }

  function scan(root) {
    (root || document).querySelectorAll("select[multiple]").forEach(enhance);
  }

  window.SCMMultiSelect = { enhance: enhance, scan: scan, refresh: function (select) { if (select && select._scmMsRender) select._scmMsRender(); } };
  var pending = false;
  new MutationObserver(function () {
    if (pending) return;
    pending = true;
    window.requestAnimationFrame(function () { pending = false; scan(document); });
  }).observe(document.documentElement, { childList: true, subtree: true });
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", function () { scan(document); });
  else scan(document);
})();
