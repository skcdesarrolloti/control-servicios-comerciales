/**
 * Tooltips del panel: cualquier elemento con data-scm-tip="Nombre" (y opcional data-scm-tip-detail="Qué hace")
 * muestra al instante una etiqueta grande al pasar el mouse, al llegar con el teclado o al tocarlo en el celular.
 * Reemplaza el title del navegador, que tarda, es pequeño y no sale en pantallas táctiles.
 * Funciona en contenido que se carga después (delegado en document).
 */
(function () {
  "use strict";
  if (window.SCMTooltip) return;

  var tip = null;
  var current = null;
  var touchTimer = 0;

  function build() {
    if (tip) return tip;
    tip = document.createElement("div");
    tip.className = "scm-tooltip";
    tip.setAttribute("role", "tooltip");
    tip.id = "scm-tooltip";
    tip.hidden = true;
    tip.innerHTML = '<strong class="scm-tooltip-title"></strong><span class="scm-tooltip-detail"></span>';
    document.body.appendChild(tip);
    return tip;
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
    // La flecha apunta al centro del botón aunque la etiqueta se corra para no salirse de la pantalla.
    tip.style.setProperty("--scm-tip-arrow", Math.round(rect.left + rect.width / 2 - left) + "px");
    tip.classList.toggle("is-below", below);
  }

  function show(target) {
    var title = target.getAttribute("data-scm-tip") || "";
    if (!title) return;
    build();
    current = target;
    tip.querySelector(".scm-tooltip-title").textContent = title;
    var detail = target.getAttribute("data-scm-tip-detail") || "";
    var detailEl = tip.querySelector(".scm-tooltip-detail");
    detailEl.textContent = detail;
    detailEl.hidden = detail === "";
    tip.hidden = false;
    tip.style.top = "-9999px";
    tip.style.left = "-9999px";
    position(target);
    target.setAttribute("aria-describedby", "scm-tooltip");
  }

  function hide() {
    window.clearTimeout(touchTimer);
    touchTimer = 0;
    if (current) current.removeAttribute("aria-describedby");
    current = null;
    if (tip) tip.hidden = true;
  }

  function targetOf(event) {
    return event.target && event.target.closest ? event.target.closest("[data-scm-tip]") : null;
  }

  document.addEventListener("pointerover", function (event) {
    if (event.pointerType === "touch") return;
    var target = targetOf(event);
    if (target && target !== current) show(target);
  });
  document.addEventListener("pointerout", function (event) {
    if (event.pointerType === "touch" || !current) return;
    if (event.relatedTarget && current.contains(event.relatedTarget)) return;
    if (targetOf(event) === current) hide();
  });
  document.addEventListener("focusin", function (event) {
    var target = targetOf(event);
    if (target) show(target);
  });
  document.addEventListener("focusout", function (event) {
    if (targetOf(event) === current) hide();
  });
  // En el celular no hay "pasar el mouse": al tocar se muestra un momento.
  document.addEventListener("touchstart", function (event) {
    var target = targetOf(event);
    if (!target) { hide(); return; }
    show(target);
    window.clearTimeout(touchTimer);
    touchTimer = window.setTimeout(hide, 2200);
  }, { passive: true });
  document.addEventListener("click", function (event) {
    // Al abrir la acción el tooltip ya no hace falta (en el celular se deja el momento de lectura).
    if (current && targetOf(event) === current && !touchTimer) hide();
  });
  window.addEventListener("scroll", hide, true);
  window.addEventListener("resize", hide);
  document.addEventListener("keydown", function (event) { if (event.key === "Escape") hide(); });

  window.SCMTooltip = { show: show, hide: hide };
})();
