/*
 * Menú del usuario (clic en el nombre, CommercialDashboardView::USER_MENU): Mi perfil, Mis políticas, Mis funciones y
 * Mis presupuestos, en popups propios sobre la vista actual. Misma lógica que el menú del usuario del panel inmobiliario
 * (control-servicios-inmobiliarios/public/assets/js/organization-manager.js › openMyPolicies, openMyFunctions y
 * src/Modules/Metrics/EmployeeBudgetView.php), con el diseño del panel comercial (popup de Configuración y vistas de
 * Inmuebles). Endpoints: CommercialProfileApiController (commercial_me_*), que solo responde con lo de la persona.
 * ?mi_vista=perfil|politicas|funciones|presupuestos abre el popup al cargar.
 */
(function () {
  "use strict";

  var app = document.getElementById("scm-app");
  var trigger = document.getElementById("commercial-user-trigger");
  var menu = document.getElementById("commercial-user-menu");
  if (!app || !trigger || !menu) return;
  var core = window.SCMAdminCore || {};
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}") || {}; } catch (error) { runtime = {}; }

  var CARD = "bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs";
  var INPUT = "w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary transition-all";
  var PRIMARY = "inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed";
  var GHOST = "inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-surface-container-low hover:bg-surface-container text-on-surface text-[11px] font-semibold border border-outline-variant/30 transition-all cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed";
  var MONTHS = ["Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio", "Julio", "Agosto", "Septiembre", "Octubre", "Noviembre", "Diciembre"];
  var TITLES = { perfil: "Mi perfil", politicas: "Mis políticas", funciones: "Mis funciones", presupuestos: "Mis presupuestos" };

  // Clases escritas completas para que Tailwind las incluya al compilar.
  var ICON_SIZES = { 15: "text-[15px]", 16: "text-[16px]", 18: "text-[18px]", 22: "text-[22px]", 32: "text-[32px]" };
  function icon(name, size) {
    return '<span class="material-symbols-outlined ' + (ICON_SIZES[size] || ICON_SIZES[16]) + '" aria-hidden="true">' + name + "</span>";
  }

  function esc(value) {
    return typeof core.escHtml === "function" ? core.escHtml(value) : String(value == null ? "" : value).replace(/[&<>"']/g, function (ch) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[ch];
    });
  }

  function fold(value) {
    return String(value || "").toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "");
  }

  // Aviso dentro del popup: un aviso de SweetAlert reemplazaría el popup y se perdería la lista.
  function notify(type, message) {
    var popup = window.Swal && window.Swal.isVisible() ? window.Swal.getPopup() : null;
    var holder = popup && popup.querySelector("[data-me-flash]");
    if (!holder) {
      if (typeof core.scmNotify === "function") core.scmNotify(type, message);
      return;
    }
    holder.className = "mb-3 px-3 py-2 rounded-xl text-xs font-semibold " + (type === "success" ? "bg-emerald-100 text-emerald-800" : "bg-error-container text-on-error-container");
    holder.textContent = message;
    holder.hidden = false;
    window.clearTimeout(notify.timer);
    notify.timer = window.setTimeout(function () { holder.hidden = true; }, 4000);
  }

  function post(action, fields) {
    var form = new FormData();
    form.set("action", action);
    form.set("nonce", runtime.nonce || "");
    Object.keys(fields || {}).forEach(function (key) { form.set(key, fields[key]); });
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: form, credentials: "same-origin" })
      .then(function (response) { return response.json(); })
      .then(function (json) {
        if (!json || !json.success) throw new Error((json && json.data && json.data.message) || "No se pudo completar la solicitud.");
        return json.data || {};
      });
  }

  function emptyHtml(iconName, title, text) {
    return '<div class="' + CARD + ' rounded-3xl p-10 text-center space-y-3"><div class="w-16 h-16 rounded-2xl bg-surface-container text-secondary flex items-center justify-center mx-auto">' + icon(iconName, 32) + '</div><h3 class="text-base font-bold text-on-surface">' + esc(title) + "</h3>" + (text ? '<p class="text-xs text-secondary max-w-md mx-auto">' + esc(text) + "</p>" : "") + "</div>";
  }

  function loadingHtml(text) {
    return '<p class="text-sm text-secondary py-10 text-center">' + esc(text) + "</p>";
  }

  function errorHtml(message) {
    return '<p class="text-sm text-error py-10 text-center">' + esc(message || "No se pudo cargar la información.") + "</p>";
  }

  function badge(text, tone) {
    var tones = {
      code: "bg-primary/10 text-primary",
      ok: "bg-emerald-100 text-emerald-800",
      pending: "bg-error-container text-on-error-container",
    };
    return text ? '<span class="px-2 py-0.5 rounded-full text-[11px] font-semibold whitespace-nowrap ' + (tones[tone] || "bg-surface-container text-on-surface") + '">' + esc(text) + "</span>" : "";
  }

  // Píldoras con conteo (como los estados de Inmuebles) y buscador sobre las filas [data-me-item].
  function filtersHtml(filters, placeholder) {
    return '<div class="flex flex-wrap items-center gap-2 mb-4">' + (filters.length > 1 ? filters.map(function (f) {
      return '<button type="button" data-me-filter="' + esc(f[0]) + '" aria-pressed="' + (f[3] ? "true" : "false") + '" class="flex items-center gap-2 px-3 py-1.5 rounded-xl text-xs font-semibold transition-all cursor-pointer bg-surface-container hover:bg-surface-container-high text-on-surface aria-pressed:bg-inverse-surface aria-pressed:text-on-secondary aria-pressed:shadow-sm">' +
        esc(f[1]) + '<span class="px-1.5 py-0.5 rounded-full text-[10px] bg-surface-container-lowest text-secondary" data-me-count="' + esc(f[0]) + '">' + f[2] + "</span></button>";
    }).join("") : "") + '<input type="search" class="' + INPUT + ' sm:max-w-[260px] sm:ml-auto" placeholder="' + esc(placeholder || "Buscar…") + '" aria-label="Buscar" data-me-search></div>';
  }

  function bindFilters(root) {
    var pressed = root.querySelector('[data-me-filter][aria-pressed="true"]');
    var current = pressed ? pressed.getAttribute("data-me-filter") : "todas";
    function apply() {
      var term = fold((root.querySelector("[data-me-search]") || {}).value || "");
      var shown = 0;
      root.querySelectorAll("[data-me-item]").forEach(function (item) {
        var ok = (current === "todas" || item.getAttribute("data-state") === current) && (!term || fold(item.textContent).indexOf(term) !== -1);
        item.hidden = !ok;
        if (ok) shown++;
      });
      root.querySelectorAll("[data-me-group]").forEach(function (group) {
        group.hidden = !group.querySelector("[data-me-item]:not([hidden])");
      });
      var empty = root.querySelector("[data-me-empty]");
      if (empty) empty.hidden = shown > 0;
    }
    root.addEventListener("input", function (event) { if (event.target.matches("[data-me-search]")) apply(); });
    root.addEventListener("click", function (event) {
      var chip = event.target.closest("[data-me-filter]");
      if (!chip) return;
      current = chip.getAttribute("data-me-filter");
      root.querySelectorAll("[data-me-filter]").forEach(function (button) { button.setAttribute("aria-pressed", button === chip ? "true" : "false"); });
      apply();
    });
    apply();
    return apply;
  }

  function summary(text) {
    return '<p class="text-xs text-secondary mb-3" data-me-summary>' + text + "</p>";
  }

  // --- Mi perfil -----------------------------------------------------------------------------------------------
  function renderProfile(body, data) {
    var person = data.funcionario || {};
    var cargos = data.cargos || [];
    var initials = String(person.nombre || "").trim().split(/\s+/).slice(0, 2).map(function (part) { return part.charAt(0).toUpperCase(); }).join("");
    var html = '<div class="' + CARD + ' p-5 flex flex-wrap items-center gap-4 mb-4"><div class="w-14 h-14 rounded-2xl bg-primary/10 text-primary flex items-center justify-center text-lg font-bold shrink-0">' + esc(initials) + '</div><div class="min-w-0 flex-1"><h3 class="text-base font-bold text-on-surface">' + esc(person.nombre) + '</h3><p class="text-xs text-secondary">' + esc(cargos.map(function (c) { return c.nombre; }).join(" · ") || "Sin cargo asignado") + (data.areas && data.areas.length ? " · Área " + esc(data.areas.join(", ")) : "") + "</p></div></div>";
    if ((data.datos || []).length) {
      html += '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-4">' + data.datos.map(function (item) {
        return '<div class="' + CARD + ' px-4 py-3"><span class="block text-[11px] font-semibold uppercase tracking-wider text-secondary">' + esc(item.label) + '</span><span class="block text-sm text-on-surface break-words">' + esc(item.value) + "</span></div>";
      }).join("") + "</div>";
    }
    cargos.forEach(function (cargo) {
      html += '<section class="' + CARD + ' p-5 mb-4"><div class="flex items-center gap-2 mb-3"><span class="w-8 h-8 rounded-xl bg-primary/10 text-primary flex items-center justify-center">' + icon("work", 18) + '</span><h4 class="text-sm font-bold text-on-surface">Perfil del cargo · ' + esc(cargo.nombre) + "</h4></div>" +
        ((cargo.perfil || []).length ? '<dl class="space-y-3">' + cargo.perfil.map(function (item) {
          return '<div><dt class="text-[11px] font-semibold uppercase tracking-wider text-secondary">' + esc(item.label) + '</dt><dd class="text-xs text-on-surface whitespace-pre-line mt-0.5">' + esc(item.text) + "</dd></div>";
        }).join("") + "</dl>" : '<p class="text-xs text-secondary">El cargo todavía no tiene su perfil registrado.</p>') + "</section>";
    });
    if ((data.equipo || []).length) {
      html += '<section class="' + CARD + ' p-5"><div class="flex items-center gap-2 mb-3"><span class="w-8 h-8 rounded-xl bg-primary/10 text-primary flex items-center justify-center">' + icon("groups", 18) + '</span><h4 class="text-sm font-bold text-on-surface">Mi equipo</h4></div><div class="flex flex-wrap gap-2">' +
        data.equipo.map(function (cargo) { return badge(cargo.nombre, ""); }).join("") + '</div><p class="text-[11px] text-secondary mt-2">Cargos que tienes a cargo.</p></section>';
    }
    body.innerHTML = html;
  }

  // --- Mis políticas -------------------------------------------------------------------------------------------
  function policyRow(item) {
    return '<div class="' + CARD + ' p-4 flex flex-wrap items-center gap-3" data-me-item data-state="' + (item.leida ? "leida" : "pendiente") + '" data-me-policy="' + esc(item._ID) + '">' +
      '<div class="min-w-0 flex-1"><p class="text-sm font-semibold text-on-surface">' + esc(item.titulo) + '</p><div class="flex flex-wrap gap-1.5 mt-1">' + badge(item.codigo, "code") + badge("Versión " + (item.version || 1), "") + (item.leida ? badge("Leída", "ok") : badge("Por confirmar lectura", "pending")) + "</div>" +
      (item.extracto ? '<p class="text-[11px] text-secondary mt-1.5 line-clamp-2">' + esc(item.extracto) + "</p>" : "") + "</div>" +
      '<div class="flex items-center gap-2 shrink-0"><button type="button" class="' + GHOST + '" data-me-read="' + esc(item._ID) + '">' + icon("menu_book", 15) + "Leer</button>" +
      (item.leida ? "" : '<button type="button" class="' + PRIMARY + '" data-me-confirm="' + esc(item._ID) + '">' + icon("task_alt", 15) + "Leí y entiendo</button>") + "</div></div>";
  }

  function policiesSummary(policies) {
    var pending = policies.filter(function (p) { return !p.leida; }).length;
    return pending
      ? "Tienes <strong>" + pending + "</strong> " + (pending === 1 ? "política" : "políticas") + " por confirmar de " + policies.length + ". Léelas y confirma con «Leí y entiendo»."
      : "Confirmaste la lectura de tus " + policies.length + " políticas. Si alguna cambia de versión, te pediremos confirmarla de nuevo.";
  }

  function renderPolicies(body, data) {
    var policies = (data.politicas || []).slice().sort(function (a, b) {
      if (!a.leida !== !b.leida) return a.leida ? 1 : -1;
      return String(a.titulo || "").localeCompare(String(b.titulo || ""), "es");
    });
    updatePendingBadge(policies);
    if (!policies.length) {
      body.innerHTML = emptyHtml("policy", "No tienes políticas asignadas a tu cargo", "Cuando el Gestor organizacional le asigne políticas a tu cargo aparecerán aquí.");
      return;
    }
    var list = document.createElement("div");
    var detail = document.createElement("div");
    detail.hidden = true;
    var pending = policies.filter(function (p) { return !p.leida; }).length;
    list.innerHTML = summary(policiesSummary(policies)) +
      filtersHtml([["pendiente", "Por confirmar", pending, pending > 0], ["leida", "Leídas", policies.length - pending, false], ["todas", "Todas", policies.length, pending === 0]], "Buscar política…") +
      '<div class="space-y-2">' + policies.map(policyRow).join("") + '<p class="text-xs text-secondary text-center py-6" data-me-empty hidden>Nada coincide con el filtro.</p></div>';
    body.innerHTML = "";
    body.appendChild(list);
    body.appendChild(detail);
    var refresh = bindFilters(list);

    function find(id) {
      return policies.filter(function (p) { return String(p._ID) === String(id); })[0];
    }

    function markRead(id) {
      var item = find(id);
      if (!item || item.leida) return;
      item.leida = "1";
      var row = list.querySelector('[data-me-policy="' + id + '"]');
      if (row) row.outerHTML = policyRow(item);
      var left = policies.filter(function (p) { return !p.leida; }).length;
      var counts = { pendiente: left, leida: policies.length - left };
      Object.keys(counts).forEach(function (key) {
        var count = list.querySelector('[data-me-count="' + key + '"]');
        if (count) count.textContent = counts[key];
      });
      list.querySelector("[data-me-summary]").innerHTML = policiesSummary(policies);
      updatePendingBadge(policies);
      refresh();
    }

    function confirmRead(id, button) {
      button.disabled = true;
      return post("commercial_me_policy_confirm", { id: id }).then(function () {
        notify("success", "Lectura confirmada.");
        markRead(id);
        return true;
      }).catch(function (error) {
        button.disabled = false;
        notify("error", error.message);
        return false;
      });
    }

    // Confirmación en línea: el popup no se cierra ni se pierde la lista.
    function askConfirm(id, holder) {
      var item = find(id) || {};
      holder.innerHTML = '<div class="w-full rounded-xl bg-surface-container-low border border-outline-variant/30 p-3 text-xs text-on-surface">Confirmas que leíste y entiendes la política <strong>«' + esc(item.titulo) + "»</strong> (versión " + esc(item.version || "1") + '). Si cambia de versión se te pedirá confirmarla de nuevo.<div class="flex justify-end gap-2 mt-2"><button type="button" class="' + GHOST + '" data-me-cancel>Cancelar</button><button type="button" class="' + PRIMARY + '" data-me-yes>' + icon("task_alt", 15) + "Sí, leí y entiendo</button></div></div>";
      holder.querySelector("[data-me-cancel]").addEventListener("click", function () {
        if (holder.getAttribute("data-me-detail-actions") !== null) openDetail(id);
        else { var row = list.querySelector('[data-me-policy="' + id + '"]'); if (row) row.outerHTML = policyRow(item); refresh(); }
      });
      holder.querySelector("[data-me-yes]").addEventListener("click", function (event) {
        confirmRead(id, event.currentTarget).then(function (ok) {
          if (ok && holder.getAttribute("data-me-detail-actions") !== null) openDetail(id);
        });
      });
    }

    function openDetail(id) {
      list.hidden = true;
      detail.hidden = false;
      detail.innerHTML = loadingHtml("Abriendo la política…");
      post("commercial_me_policy", { id: id }).then(function (data) {
        var record = data.record || {};
        var known = find(id);
        if (!record.leida && known && known.leida) record.leida = known.leida;
        if (record.leida) markRead(id);
        detail.innerHTML = '<button type="button" class="' + GHOST + ' mb-3" data-me-back>' + icon("arrow_back", 15) + "Volver a mis políticas</button>" +
          '<article class="' + CARD + ' p-5"><h3 class="text-base font-bold text-on-surface">' + esc(record.titulo) + '</h3><div class="flex flex-wrap gap-1.5 mt-1 mb-4">' + badge(record.codigo, "code") + badge("Versión " + (record.version || 1), "") + (record.leida ? badge("Leída", "ok") : badge("Por confirmar lectura", "pending")) + "</div>" +
          '<div class="scm-me-policy-text text-sm text-on-surface leading-relaxed space-y-2">' + (record.html || '<p class="text-secondary">La política no tiene texto.</p>') + "</div></article>" +
          '<div class="flex justify-end gap-2 mt-3" data-me-detail-actions>' + (record.leida ? "" : '<button type="button" class="' + PRIMARY + '" data-me-detail-confirm>' + icon("task_alt", 15) + "Leí y entiendo</button>") + "</div>";
        var confirm = detail.querySelector("[data-me-detail-confirm]");
        if (confirm) confirm.addEventListener("click", function () { askConfirm(id, detail.querySelector("[data-me-detail-actions]")); });
        detail.querySelector("[data-me-back]").addEventListener("click", function () {
          detail.hidden = true;
          list.hidden = false;
        });
      }).catch(function (error) {
        detail.innerHTML = '<button type="button" class="' + GHOST + ' mb-3" data-me-back>' + icon("arrow_back", 15) + "Volver</button>" + errorHtml(error.message);
        detail.querySelector("[data-me-back]").addEventListener("click", function () { detail.hidden = true; list.hidden = false; });
      });
    }

    list.addEventListener("click", function (event) {
      var read = event.target.closest("[data-me-read]");
      if (read) { openDetail(read.getAttribute("data-me-read")); return; }
      var quick = event.target.closest("[data-me-confirm]");
      if (quick) askConfirm(quick.getAttribute("data-me-confirm"), quick.parentNode);
    });
  }

  // --- Mis funciones -------------------------------------------------------------------------------------------
  function renderFunctions(body, data) {
    var functions = data.funciones || [];
    var cargos = data.cargos || [];
    if (!functions.length) {
      body.innerHTML = emptyHtml("checklist", "Tu cargo no tiene funciones registradas", "Cuando el Gestor organizacional le asigne funciones a tu cargo aparecerán aquí.");
      return;
    }
    // Agrupadas por frecuencia (Diaria, Semanal…), en el orden en que aparecen; las que no la tienen van al final.
    var none = "Sin frecuencia definida";
    var groups = {};
    var order = [];
    functions.forEach(function (item) {
      var key = String(item.frecuencia || "").trim() || none;
      if (!groups[key]) { groups[key] = []; order.push(key); }
      groups[key].push(item);
    });
    order.sort(function (a, b) { return (a === none) - (b === none); });
    body.innerHTML = summary((cargos.length ? "Cargo: <strong>" + esc(cargos.join(", ")) + "</strong> · " : "") + functions.length + (functions.length === 1 ? " función" : " funciones") + ".") +
      filtersHtml([["todas", "Todas", functions.length, true]].concat(order.length > 1 ? order.map(function (key) { return [key, key, groups[key].length, false]; }) : []), "Buscar función…") +
      '<div class="space-y-3">' + order.map(function (key) {
        return '<section class="' + CARD + ' p-4" data-me-group><p class="text-[11px] font-bold uppercase tracking-wider text-secondary mb-2">' + esc(key) + '</p><ol class="space-y-1.5 list-decimal pl-5">' + groups[key].map(function (item) {
          return '<li class="text-xs text-on-surface whitespace-pre-line" data-me-item data-state="' + esc(key) + '">' + esc(item.funcion) + "</li>";
        }).join("") + "</ol></section>";
      }).join("") + '<p class="text-xs text-secondary text-center py-6" data-me-empty hidden>Nada coincide con la búsqueda.</p></div>';
    bindFilters(body);
  }

  // --- Mis presupuestos ----------------------------------------------------------------------------------------
  function number(value, money) {
    var text = Math.round(Number(value || 0)).toLocaleString("es-CO");
    return money ? "$" + text : text;
  }

  function pctTone(pct) {
    if (pct === null || pct === undefined) return { bar: "bg-outline-variant", text: "text-secondary" };
    if (pct >= 100) return { bar: "bg-emerald-600", text: "text-emerald-800" };
    if (pct >= 80) return { bar: "bg-amber-500", text: "text-amber-800" };
    return { bar: "bg-error", text: "text-error" };
  }

  function figureHtml(label, figures, money) {
    var pct = figures.pct;
    var tone = pctTone(pct);
    return '<div class="rounded-xl bg-surface-container-low p-3"><div class="flex items-center justify-between gap-2"><span class="text-[11px] font-semibold uppercase tracking-wider text-secondary">' + esc(label) + '</span><strong class="text-sm ' + tone.text + '">' + (pct === null || pct === undefined ? "—" : pct.toLocaleString("es-CO") + " %") + "</strong></div>" +
      '<div class="h-1.5 rounded-full bg-surface-container mt-2 overflow-hidden"><div class="h-full rounded-full ' + tone.bar + '" style="width:' + Math.min(100, Math.max(0, Number(pct || 0))) + '%"></div></div>' +
      '<div class="flex justify-between text-[11px] text-secondary mt-1.5"><span>Ejecutado <strong class="text-on-surface">' + number(figures.done, money) + "</strong></span><span>Meta <strong class=\"text-on-surface\">" + number(figures.target, money) + "</strong></span></div></div>";
  }

  function activityHtml(activity, month) {
    var money = !!activity.is_money;
    var months = activity.months || {};
    var rows = Object.keys(months).map(Number).sort(function (a, b) { return a - b; }).map(function (m) {
      var f = months[m];
      return '<tr><td class="py-1.5 px-3">' + MONTHS[m - 1] + '</td><td class="py-1.5 px-3 text-right">' + number(f.target, money) + '</td><td class="py-1.5 px-3 text-right">' + number(f.done, money) + '</td><td class="py-1.5 px-3 text-right ' + pctTone(f.pct).text + '">' + (f.pct === null ? "—" : f.pct.toLocaleString("es-CO") + " %") + "</td></tr>";
    }).join("");
    var mediums = activity.by_medium;
    return '<article class="' + CARD + ' p-5"><div class="flex items-start justify-between gap-3 mb-3"><h4 class="text-sm font-bold text-on-surface">' + esc(activity.name) + "</h4>" + (money ? badge("Valor", "code") : badge("Cantidad", "")) + "</div>" +
      (activity.available ? "" : '<p class="text-[11px] text-error mb-2">Reportes no entregó toda la ejecución; las cifras pueden estar incompletas.</p>') +
      '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">' + figureHtml(MONTHS[month - 1], activity.month || {}, money) + figureHtml(activity.stock ? "Al cierre del mes" : "Acumulado del año", activity.accumulated || {}, money) + "</div>" +
      (mediums && mediums.length ? '<div class="mt-3"><p class="text-[11px] font-semibold uppercase tracking-wider text-secondary mb-1.5">Por medio en ' + MONTHS[month - 1].toLowerCase() + '</p><div class="flex flex-wrap gap-1.5">' + mediums.map(function (m) {
        return '<span class="px-2 py-0.5 rounded-full text-[11px] bg-surface-container text-on-surface">' + esc(m.name) + ' <strong>' + Number(m.total).toLocaleString("es-CO") + "</strong></span>";
      }).join("") + "</div></div>" : "") +
      '<details class="mt-3"><summary class="text-[11px] font-semibold text-primary cursor-pointer">Ver mes a mes</summary><div class="overflow-x-auto mt-2"><table class="w-full text-[11px] text-on-surface"><thead class="bg-surface-container-low text-secondary uppercase tracking-wider"><tr><th class="py-1.5 px-3 text-left">Mes</th><th class="py-1.5 px-3 text-right">Meta</th><th class="py-1.5 px-3 text-right">Ejecutado</th><th class="py-1.5 px-3 text-right">Cumplimiento</th></tr></thead><tbody class="divide-y divide-surface-container">' + rows + "</tbody></table></div></details></article>";
  }

  function renderBudget(body) {
    var now = new Date();
    var state = { year: now.getFullYear(), month: now.getMonth() + 1, maxYear: now.getFullYear(), maxMonth: now.getMonth() + 1 };
    body.innerHTML = '<form class="' + CARD + ' p-4 flex flex-wrap items-end gap-3 mb-4" data-me-budget-form><label class="flex flex-col gap-1 text-[11px] font-semibold text-secondary">Año<select class="' + INPUT + ' w-28" name="year"></select></label><label class="flex flex-col gap-1 text-[11px] font-semibold text-secondary">Mes<select class="' + INPUT + ' w-40" name="month"></select></label><button type="submit" class="' + PRIMARY + ' py-2">' + icon("filter_alt", 15) + 'Filtrar</button><p class="text-[11px] text-secondary basis-full">Las mismas cifras del Reporte funcionario de Reportes: tus metas del año y lo que llevas ejecutado.</p></form><div data-me-budget-result></div>';
    var form = body.querySelector("[data-me-budget-form]");
    var result = body.querySelector("[data-me-budget-result]");

    function fillSelects() {
      var years = [];
      for (var y = state.maxYear; y >= state.maxYear - 3; y--) years.push(y);
      form.year.innerHTML = years.map(function (y) { return '<option value="' + y + '"' + (y === state.year ? " selected" : "") + ">" + y + "</option>"; }).join("");
      var last = state.year === state.maxYear ? state.maxMonth : 12;
      if (state.month > last) state.month = last;
      form.month.innerHTML = MONTHS.slice(0, last).map(function (name, index) { return '<option value="' + (index + 1) + '"' + (index + 1 === state.month ? " selected" : "") + ">" + name + "</option>"; }).join("");
    }

    function load() {
      var loader = window.SCMLoader;
      result.innerHTML = loadingHtml("Consultando tus presupuestos en Reportes…");
      if (loader) loader.show({ title: "Consultando tus presupuestos", detail: "Reportes está calculando tus metas y tu ejecución. Puede tardar unos segundos." });
      post("commercial_me_budget", { year: state.year, month: state.month }).then(function (data) {
        if (loader) loader.hide();
        state.maxYear = data.current_year || state.maxYear;
        state.maxMonth = data.current_month || state.maxMonth;
        state.year = data.year;
        state.month = data.month;
        fillSelects();
        var activities = data.activities || [];
        if (!activities.length) {
          result.innerHTML = emptyHtml("query_stats", "No tienes presupuestos para " + data.year, "Cuando te asignen metas en Reportes aparecerán aquí con su ejecución.");
          return;
        }
        var monthly = activities.filter(function (a) { return a.month && a.month.pct !== null; });
        var met = monthly.filter(function (a) { return a.month.pct >= 100; }).length;
        result.innerHTML = '<div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mb-4">' +
          stat("flag", "Actividades con meta", activities.length) + stat("task_alt", "Cumplidas en " + MONTHS[data.month - 1].toLowerCase(), met + " de " + monthly.length) +
          stat("trending_up", "Cumplimiento promedio del mes", monthly.length ? (Math.round(monthly.reduce(function (sum, a) { return sum + Math.min(a.month.pct, 200); }, 0) / monthly.length * 10) / 10).toLocaleString("es-CO") + " %" : "—") +
          '</div><div class="space-y-3">' + activities.map(function (a) { return activityHtml(a, data.month); }).join("") + "</div>";
      }).catch(function (error) {
        if (loader) loader.hide();
        result.innerHTML = errorHtml(error.message);
      });
    }

    function stat(iconName, label, value) {
      return '<div class="' + CARD + ' p-4 flex items-center gap-3"><div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0">' + icon(iconName, 22) + '</div><div><span class="block text-[11px] font-medium text-secondary">' + esc(label) + '</span><strong class="block text-base font-bold text-on-surface">' + esc(String(value)) + "</strong></div></div>";
    }

    form.year.addEventListener("change", function () { state.year = Number(form.year.value); fillSelects(); });
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      state.year = Number(form.year.value);
      state.month = Number(form.month.value);
      load();
    });
    fillSelects();
    load();
  }

  // --- Popup ---------------------------------------------------------------------------------------------------
  var LOADERS = {
    perfil: function (body) { return post("commercial_me_profile", {}).then(function (data) { renderProfile(body, data); }); },
    politicas: function (body) { return post("commercial_me_policies", {}).then(function (data) { renderPolicies(body, data); }); },
    funciones: function (body) { return post("commercial_me_functions", {}).then(function (data) { renderFunctions(body, data); }); },
    presupuestos: function (body) { renderBudget(body); return Promise.resolve(); },
  };

  function open(key) {
    if (!LOADERS[key] || !window.Swal) return;
    window.Swal.fire({
      title: '<span class="scm-config-eyebrow">Mi gestión</span><span class="scm-config-heading">' + esc(TITLES[key]) + "</span>",
      html: '<div class="text-left"><p data-me-flash role="status" hidden></p><div data-me-body>' + loadingHtml("Cargando…") + "</div></div>",
      showCloseButton: true,
      closeButtonHtml: '<span class="material-symbols-outlined text-[20px]">close</span>',
      closeButtonAriaLabel: "Cerrar",
      confirmButtonText: "Cerrar",
      width: key === "presupuestos" ? 980 : 820,
      customClass: { popup: "scm-calendar-swal-popup scm-config-popup" },
      didOpen: function () {
        var body = window.Swal.getPopup().querySelector("[data-me-body]");
        LOADERS[key](body).catch(function (error) { body.innerHTML = errorHtml(error.message); });
      },
    });
  }

  // Aviso en el menú de cuántas políticas faltan por confirmar.
  function updatePendingBadge(policies) {
    var pending = (policies || []).filter(function (p) { return !p.leida; }).length;
    menu.querySelectorAll("[data-commercial-me-pending]").forEach(function (node) {
      node.textContent = pending;
      node.classList.toggle("hidden", pending === 0);
      node.title = pending + (pending === 1 ? " política por confirmar" : " políticas por confirmar");
    });
  }

  function setMenu(show) {
    menu.classList.toggle("hidden", !show);
    trigger.setAttribute("aria-expanded", show ? "true" : "false");
  }

  trigger.addEventListener("click", function (event) {
    event.stopPropagation();
    setMenu(menu.classList.contains("hidden"));
  });
  document.addEventListener("click", function (event) {
    if (!menu.classList.contains("hidden") && !menu.contains(event.target) && !trigger.contains(event.target)) setMenu(false);
  });
  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape" && !menu.classList.contains("hidden")) setMenu(false);
  });
  menu.addEventListener("click", function (event) {
    var item = event.target.closest("[data-commercial-me]");
    if (!item) return;
    setMenu(false);
    open(item.getAttribute("data-commercial-me"));
  });

  window.scmCommercialMySpace = { open: open };

  var requested = new URLSearchParams(window.location.search).get("mi_vista");
  if (requested && LOADERS[requested]) open(requested);
  // El conteo de políticas por confirmar se pide sin bloquear la carga del panel.
  window.setTimeout(function () {
    post("commercial_me_policies", {}).then(function (data) { updatePendingBadge(data.politicas || []); }).catch(function () {});
  }, 1500);
})();
