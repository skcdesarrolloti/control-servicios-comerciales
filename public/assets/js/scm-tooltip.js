/**
 * Tooltips de toda la app: aparecen al instante, grandes, al pasar el mouse, al llegar con el teclado o al tocar en el
 * celular. Reemplazan el title del navegador, que tarda, es pequeño y no sale en pantallas táctiles.
 *
 * - data-scm-tip="Nombre" y opcional data-scm-tip-detail="Qué hace": tooltip con título y explicación.
 * - title="…": se convierte solo al pasar el mouse (el title se quita para que no salgan dos).
 * - Botón o enlace con solo ícono y aria-label: el aria-label es el tooltip.
 * - data-no-scm-tip en un elemento o un contenedor lo deja sin tooltip.
 * Delegado en document: sirve también para lo que se carga después.
 * API: SCMTooltip.show(el, {title, detail, duration}) para avisos cortos junto a un elemento (p. ej. "Captura pegada").
 * Con {sticky: true} el tooltip no lo cambia el mouse ni el foco hasta SCMTooltip.hide() (p. ej. al arrastrar en el calendario).
 */
(function () {
  "use strict";
  if (window.SCMTooltip) return;

  var tip = null;
  var current = null;
  var timer = 0;
  var sticky = false;
  var ICON_CLASSES = ".material-symbols-outlined, .material-symbols-rounded, .material-icons, svg";
  var CLICKABLE = "button, a, [role='button'], summary";

  function build() {
    if (tip) return tip;
    tip = document.createElement("div");
    tip.className = "scm-tooltip";
    tip.setAttribute("role", "tooltip");
    tip.id = "scm-tooltip";
    tip.hidden = true;
    tip.innerHTML = '<strong class="scm-tooltip-title"></strong><span class="scm-tooltip-detail"></span>';
    return tip;
  }

  // Dentro de una ventana nativa abierta con showModal() lo del body queda debajo: el tooltip va dentro de ella.
  function place(el) {
    var host = document.body;
    var open = document.querySelectorAll("dialog[open]");
    for (var i = open.length - 1; i >= 0; i--) {
      var modal = false;
      try { modal = open[i].matches(":modal"); } catch (_error) { modal = false; }
      if (modal) { host = open[i]; break; }
    }
    if (el.parentNode !== host) host.appendChild(el);
  }

  /** Texto visible del elemento sin contar los íconos. */
  function visibleText(el) {
    var text = "";
    var walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
      var node = walker.currentNode;
      if (node.parentElement && node.parentElement.closest(ICON_CLASSES)) continue;
      text += node.nodeValue;
    }
    return text.trim();
  }

  /** El texto del tooltip de un elemento, o null si no lleva. */
  function textOf(el) {
    if (el.closest("[data-no-scm-tip]")) return null;
    // El title de un iframe (Precaptación, Promoción…) es para lectores de pantalla: no es un botón y cubre toda la vista.
    if (el.matches("iframe, frame, object, embed")) return null;
    var title = el.getAttribute("title");
    if (title && title.trim() !== "") {
      el.setAttribute("data-scm-tip", title.trim());
      el.removeAttribute("title");
    }
    var tipText = el.getAttribute("data-scm-tip");
    if (tipText) return { title: tipText, detail: el.getAttribute("data-scm-tip-detail") || "" };
    var label = el.getAttribute("aria-label");
    if (label && el.matches(CLICKABLE) && visibleText(el) === "") return { title: label.trim(), detail: "" };
    return null;
  }

  function targetOf(event) {
    var el = event.target && event.target.closest ? event.target.closest("[data-scm-tip], [title], " + CLICKABLE.split(", ").map(function (s) { return s + "[aria-label]"; }).join(", ")) : null;
    if (!el || el === document.body || el === document.documentElement || (tip && tip.contains(el))) return null;
    return textOf(el) ? el : null;
  }

  function position(target) {
    var rect = target.getBoundingClientRect();
    var box = tip.getBoundingClientRect();
    var gap = 8;
    var margin = 8;
    var below = rect.top - box.height - gap < margin;
    var top = below ? rect.bottom + gap : rect.top - box.height - gap;
    var left = rect.left + rect.width / 2 - box.width / 2;
    left = Math.max(margin, Math.min(left, window.innerWidth - box.width - margin));
    tip.style.top = Math.round(top) + "px";
    tip.style.left = Math.round(left) + "px";
    // La flecha apunta al centro del elemento aunque la etiqueta se corra para no salirse de la pantalla.
    tip.style.setProperty("--scm-tip-arrow", Math.round(rect.left + rect.width / 2 - left) + "px");
    tip.classList.toggle("is-below", below);
  }

  function show(target, options) {
    var text = options && options.title ? { title: options.title, detail: options.detail || "" } : textOf(target);
    if (!text) return;
    place(build());
    window.clearTimeout(timer);
    timer = 0;
    if (current && current !== target) current.removeAttribute("aria-describedby");
    current = target;
    sticky = !!(options && options.sticky);
    tip.querySelector(".scm-tooltip-title").textContent = text.title;
    var detailEl = tip.querySelector(".scm-tooltip-detail");
    detailEl.textContent = text.detail;
    detailEl.hidden = text.detail === "";
    tip.hidden = false;
    tip.style.top = "-9999px";
    tip.style.left = "-9999px";
    position(target);
    target.setAttribute("aria-describedby", "scm-tooltip");
    if (options && options.duration) timer = window.setTimeout(hide, options.duration);
  }

  function hide() {
    sticky = false;
    window.clearTimeout(timer);
    timer = 0;
    if (current) current.removeAttribute("aria-describedby");
    current = null;
    if (tip) tip.hidden = true;
  }

  document.addEventListener("pointerover", function (event) {
    if (event.pointerType === "touch" || sticky) return;
    var target = targetOf(event);
    if (target && target !== current) show(target);
  });
  document.addEventListener("pointerout", function (event) {
    if (event.pointerType === "touch" || !current || timer || sticky) return;
    if (event.relatedTarget && current.contains(event.relatedTarget)) return;
    if (current.contains(event.target)) hide();
  });
  document.addEventListener("focusin", function (event) {
    if (sticky) return;
    var target = targetOf(event);
    var byKeyboard = true;
    try { byKeyboard = !!target && target.matches(":focus-visible"); } catch (_error) { byKeyboard = !!target; }
    if (target && byKeyboard) show(target);
  });
  document.addEventListener("focusout", function (event) {
    if (current && current.contains(event.target) && !timer && !sticky) hide();
  });
  // En el celular no hay "pasar el mouse": al tocar se muestra un momento.
  document.addEventListener("touchstart", function (event) {
    var target = targetOf(event);
    if (!target) { if (!timer) hide(); return; }
    show(target, Object.assign({ duration: 2200 }, textOf(target)));
  }, { passive: true });
  document.addEventListener("click", function (event) {
    // Al abrir la acción el tooltip ya no hace falta (en el celular y en los avisos se deja el momento de lectura).
    if (current && !timer && !sticky && current.contains(event.target)) hide();
  });
  window.addEventListener("scroll", hide, true);
  window.addEventListener("resize", hide);
  document.addEventListener("keydown", function (event) { if (event.key === "Escape") hide(); });

  window.SCMTooltip = { show: show, hide: hide };
})();
