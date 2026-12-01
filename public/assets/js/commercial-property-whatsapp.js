/**
 * Botón "Texto para WhatsApp" de la tarjeta de Inmuebles y de la ficha (CommercialDashboardView::renderPropertyWhatsAppButton).
 * Los textos llegan armados del servidor (PropertyWhatsAppText) en data-whatsapp-texts: con uno solo se copia al
 * instante; con arriendo y venta se elige en un menú pequeño. Si el navegador no deja copiar, se abre una ventana con el
 * texto y el botón Copiar. Delegado en document: sirve para las tarjetas y fichas que se cargan después.
 */
(function () {
  "use strict";
  if (window.SCMPropertyWhatsApp) return;

  var menu = null;
  var DESCRIPTIONS = {
    arriendo: "Canon, administración y total para el cliente.",
    venta: "Valor comercial para el cliente."
  };

  function esc(value) {
    return String(value == null ? "" : value).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  function itemsOf(button) {
    try {
      var items = JSON.parse(button.getAttribute("data-whatsapp-texts") || "[]");
      return Array.isArray(items) ? items : [];
    } catch (_error) {
      return [];
    }
  }

  function notify(target, title, detail) {
    if (window.SCMTooltip && target && document.body.contains(target)) {
      window.SCMTooltip.show(target, { title: title, detail: detail, duration: 2200 });
    }
  }

  function fallbackCopy(text) {
    var area = document.createElement("textarea");
    area.value = text;
    area.setAttribute("readonly", "");
    area.style.position = "fixed";
    area.style.opacity = "0";
    document.body.appendChild(area);
    area.select();
    var ok = false;
    try { ok = document.execCommand("copy"); } catch (_error) { ok = false; }
    area.remove();
    return ok;
  }

  function copy(text) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text).then(function () { return true; }, function () { return fallbackCopy(text); });
    }
    return Promise.resolve(fallbackCopy(text));
  }

  function closeMenu() {
    if (menu) { menu.remove(); menu = null; }
  }

  /** Ventana con el texto para copiarlo a mano cuando el navegador no deja usar el portapapeles. */
  function openPopup(item) {
    closeMenu();
    var overlay = document.createElement("div");
    overlay.className = "fixed inset-0 z-[80] flex items-center justify-center p-4 bg-inverse-surface/60 backdrop-blur-sm";
    overlay.setAttribute("role", "dialog");
    overlay.setAttribute("aria-modal", "true");
    overlay.setAttribute("data-commercial-whatsapp-popup", "");
    overlay.innerHTML =
      '<div class="bg-surface-container-lowest rounded-3xl border border-surface-container shadow-2xl w-full max-w-md p-6 space-y-4">' +
        '<div class="flex items-start gap-3">' +
          '<span class="w-10 h-10 rounded-xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined">chat</span></span>' +
          '<div class="min-w-0 flex-1"><h3 class="font-bold text-on-surface">' + esc(item.label) + '</h3>' +
          '<p class="text-xs text-secondary">Cópialo y pégalo en WhatsApp para responder al cliente.</p></div>' +
          '<button type="button" class="w-8 h-8 rounded-full bg-surface-container hover:bg-surface-container-high text-on-surface flex items-center justify-center cursor-pointer" data-whatsapp-close aria-label="Cerrar"><span class="material-symbols-outlined text-[18px]">close</span></button>' +
        '</div>' +
        '<textarea readonly rows="10" class="w-full rounded-xl bg-surface-container-low border border-outline-variant/40 p-3 text-sm text-on-surface" data-whatsapp-text>' + esc(item.text) + '</textarea>' +
        '<div class="flex justify-end gap-2">' +
          '<button type="button" class="px-4 py-2 rounded-xl bg-surface-container hover:bg-surface-container-high text-on-surface text-sm font-semibold cursor-pointer" data-whatsapp-close>Cerrar</button>' +
          '<button type="button" class="px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-sm font-semibold cursor-pointer flex items-center gap-1" data-whatsapp-copy><span class="material-symbols-outlined text-[16px]">content_copy</span><span>Copiar</span></button>' +
        '</div>' +
      '</div>';
    document.body.appendChild(overlay);
    var area = overlay.querySelector("[data-whatsapp-text]");
    area.focus();
    area.select();
    overlay.addEventListener("click", function (event) {
      if (event.target === overlay || event.target.closest("[data-whatsapp-close]")) { overlay.remove(); return; }
      var copyButton = event.target.closest("[data-whatsapp-copy]");
      if (!copyButton) return;
      area.select();
      copy(item.text).then(function (ok) {
        notify(copyButton, ok ? "Copiado" : "No se pudo copiar", ok ? "Pégalo en WhatsApp." : "Selecciona el texto y cópialo a mano.");
      });
    });
    overlay.addEventListener("keydown", function (event) { if (event.key === "Escape") overlay.remove(); });
  }

  function run(button, item) {
    closeMenu();
    copy(item.text).then(function (ok) {
      if (ok) notify(button, "Copiado", "Pégalo en WhatsApp.");
      else openPopup(item);
    });
  }

  /** Menú pequeño para elegir arriendo o venta, junto al botón. */
  function openMenu(button, items) {
    closeMenu();
    menu = document.createElement("div");
    menu.className = "fixed z-[80] w-64 bg-surface-container-lowest rounded-2xl border border-surface-container shadow-lg p-1.5";
    menu.setAttribute("role", "menu");
    menu.setAttribute("data-commercial-whatsapp-menu", "");
    menu.innerHTML = items.map(function (item, index) {
      var disabled = !item.text;
      return '<button type="button" role="menuitem" class="w-full flex items-start gap-2.5 p-2 rounded-xl text-left ' +
        (disabled ? 'opacity-50 cursor-not-allowed' : 'hover:bg-surface-container-low cursor-pointer') + '" data-whatsapp-index="' + index + '"' + (disabled ? ' aria-disabled="true"' : '') + '>' +
        '<span class="w-8 h-8 rounded-lg bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">' + (item.kind === 'venta' ? 'sell' : 'key') + '</span></span>' +
        '<span class="min-w-0"><span class="block text-sm font-semibold text-on-surface">' + esc(item.label) + '</span>' +
        '<span class="block text-xs text-secondary">' + esc(disabled ? item.missing : (DESCRIPTIONS[item.kind] || "")) + '</span></span>' +
      '</button>';
    }).join("");
    document.body.appendChild(menu);
    var rect = button.getBoundingClientRect();
    var box = menu.getBoundingClientRect();
    var top = rect.bottom + 6;
    if (top + box.height > window.innerHeight - 8) top = Math.max(8, rect.top - box.height - 6);
    var left = Math.max(8, Math.min(rect.right - box.width, window.innerWidth - box.width - 8));
    menu.style.top = Math.round(top) + "px";
    menu.style.left = Math.round(left) + "px";
    menu.addEventListener("click", function (event) {
      var entry = event.target.closest("[data-whatsapp-index]");
      if (!entry || entry.getAttribute("aria-disabled") === "true") return;
      var item = items[Number(entry.getAttribute("data-whatsapp-index"))];
      if (item) run(button, item);
    });
  }

  document.addEventListener("click", function (event) {
    var button = event.target.closest ? event.target.closest("[data-commercial-property-whatsapp]") : null;
    if (!button) {
      if (menu && !menu.contains(event.target)) closeMenu();
      return;
    }
    event.preventDefault();
    event.stopPropagation();
    var items = itemsOf(button);
    var ready = items.filter(function (item) { return !!item.text; });
    if (button.getAttribute("aria-disabled") === "true" || ready.length === 0) {
      notify(button, "Texto para WhatsApp", button.getAttribute("data-scm-tip-detail") || "Falta el precio del inmueble.");
      return;
    }
    if (items.length === 1) { run(button, items[0]); return; }
    if (menu) { closeMenu(); return; }
    openMenu(button, items);
  });
  document.addEventListener("keydown", function (event) { if (event.key === "Escape") closeMenu(); });
  window.addEventListener("scroll", closeMenu, true);
  window.addEventListener("resize", closeMenu);

  window.SCMPropertyWhatsApp = { copy: copy, openPopup: openPopup };
})();
