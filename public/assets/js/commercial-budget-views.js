/*
 * Metas y ejecución con las cifras de la API de Reportes (CommercialBudgetReport), con el diseño del panel comercial.
 * Lo usan dos lugares:
 * - Menú del usuario › Mis ejecuciones y presupuestos (commercial-my-space.js): lo de la persona de la sesión
 *   (commercial_me_budget);
 * - Reportes › Presupuesto y resultado (gerencia, subpestaña presupuesto_resultado): toda la empresa o un funcionario
 *   (commercial_budget_results).
 * Las cuatro vistas salen de una sola consulta: Resumen del mes (tarjetas por actividad), Ejecución anual (el mes, lo
 * acumulado y el año completo), Ejecución mensual (mes a mes) y Presupuesto (las metas de cada mes). Equivalen a las
 * pestañas del Reporte funcionario de Reportes (reportes/frontend/src/pages/dashboard/reporteFuncionario/), sin el
 * detalle de registros de cada actividad.
 */
(function () {
  "use strict";

  var app = document.getElementById("scm-app");
  if (!app) return;
  var core = window.SCMAdminCore || {};
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}") || {}; } catch (error) { runtime = {}; }

  var CARD = "bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs";
  var INPUT = "w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary transition-all";
  var PRIMARY = "inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed";
  var GHOST = "inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold border border-outline-variant/30 transition-all cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed";
  var TH = "py-2 px-3 font-semibold whitespace-nowrap";
  var MONTHS = ["Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio", "Julio", "Agosto", "Septiembre", "Octubre", "Noviembre", "Diciembre"];
  var SHORT = ["Ene", "Feb", "Mar", "Abr", "May", "Jun", "Jul", "Ago", "Sep", "Oct", "Nov", "Dic"];
  var TABS = [
    { key: "resumen", label: "Resumen del mes", icon: "dashboard", hint: "Tus cumplimientos del mes y cada actividad con su meta y lo que llevas en el mes (lo acumulado y el año están en Ejecución anual)" },
    { key: "anual", label: "Ejecución anual", icon: "bar_chart", hint: "Lo acumulado de enero al mes de corte y el año completo por actividad" },
    { key: "mensual", label: "Ejecución mensual", icon: "calendar_view_month", hint: "Ejecutado y meta de cada actividad mes a mes" },
    { key: "presupuesto", label: "Presupuesto", icon: "request_quote", hint: "Las metas asignadas para cada mes del año" },
    { key: "comparativa", label: "Comparativa anual", icon: "compare_arrows", hint: "Lo acumulado hasta el mes de corte frente a los mismos meses de años anteriores" },
  ];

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

  // --- Formato --------------------------------------------------------------------------------------------------
  function number(value, money) {
    if (value === null || value === undefined) return "—";
    var text = Math.round(Number(value || 0)).toLocaleString("es-CO");
    return money ? "$" + text : text;
  }

  // Tarjetas y celdas angostas: los valores en pesos en millones ($144 M); el completo va en el tooltip.
  function short(value, money) {
    if (value === null || value === undefined) return "—";
    var amount = Number(value || 0);
    if (!money || Math.abs(amount) < 1000000) return number(amount, money);
    return "$" + (Math.round(amount / 100000) / 10).toLocaleString("es-CO") + " M";
  }

  function pctText(pct) {
    return pct === null || pct === undefined ? "—" : Number(pct).toLocaleString("es-CO") + " %";
  }

  function tone(pct) {
    if (pct === null || pct === undefined) return { bar: "bg-outline-variant", text: "text-secondary", cell: "" };
    if (pct >= 100) return { bar: "bg-emerald-600", text: "text-emerald-800", cell: "bg-emerald-50" };
    if (pct >= 80) return { bar: "bg-amber-500", text: "text-amber-800", cell: "bg-amber-50" };
    return { bar: "bg-error", text: "text-error", cell: "bg-error-container/40" };
  }

  function bar(pct) {
    return '<div class="h-1.5 rounded-full bg-surface-container overflow-hidden"><div class="h-full rounded-full ' + tone(pct).bar + '" style="width:' + Math.min(100, Math.max(0, Number(pct || 0))) + '%"></div></div>';
  }

  function badge(text, kind) {
    var kinds = { code: "bg-primary/10 text-primary", muted: "bg-surface-container text-on-surface" };
    return '<span class="px-2 py-0.5 rounded-full text-[10px] font-semibold whitespace-nowrap ' + (kinds[kind] || kinds.muted) + '">' + esc(text) + "</span>";
  }

  function emptyHtml(iconName, title, text) {
    return '<div class="' + CARD + ' rounded-3xl p-10 text-center space-y-3"><div class="w-16 h-16 rounded-2xl bg-surface-container text-secondary flex items-center justify-center mx-auto">' + icon(iconName, 32) + '</div><h3 class="text-base font-bold text-on-surface">' + esc(title) + "</h3>" + (text ? '<p class="text-xs text-secondary max-w-md mx-auto">' + esc(text) + "</p>" : "") + "</div>";
  }

  function stat(iconName, label, value, detail) {
    return '<div class="' + CARD + ' p-4 flex items-center gap-3"><div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0">' + icon(iconName, 22) + '</div><div class="min-w-0"><span class="block text-[11px] font-medium text-secondary">' + esc(label) + '</span><strong class="block text-base font-bold text-on-surface">' + esc(String(value)) + "</strong>" + (detail ? '<span class="block text-[11px] text-secondary">' + esc(detail) + "</span>" : "") + "</div></div>";
  }

  function average(list) {
    if (!list.length) return null;
    // Un cumplimiento muy alto no tapa a los demás: cada actividad cuenta hasta 200 %.
    return Math.round(list.reduce(function (sum, value) { return sum + Math.min(value, 200); }, 0) / list.length * 10) / 10;
  }

  // Botón «Ver detalles» de una actividad (registros y desgloses). Las de inventario no tienen detalle registro a registro.
  function detailButton(activity, compact) {
    if (activity.stock) return "";
    var attrs = ' data-bv-detail-open data-type="' + esc(activity.name) + '" data-money="' + (activity.is_money ? "1" : "0") + '"';
    return compact
      ? '<button type="button" class="inline-flex items-center justify-center w-7 h-7 rounded-lg bg-primary/10 text-primary hover:bg-primary/20 align-middle ml-1 cursor-pointer"' + attrs + ' data-scm-tip="Ver detalles" data-scm-tip-detail="Los registros de esta actividad y su desglose por tipo de inmueble, destinación, barrio, medio…" aria-label="Ver detalles">' + icon("manage_search", 16) + "</button>"
      : '<button type="button" class="' + GHOST + ' mt-3 w-full justify-center"' + attrs + '>' + icon("manage_search", 15) + "Ver detalles</button>";
  }

  // Una actividad con metas en varias áreas (Captaciones en Arrendamientos y Ventas) es una sola fila: Reportes da la
  // misma ejecución con o sin área y solo separa la meta, que se muestra por área.
  function areaTargets(activity) {
    var areas = activity.areas || [];
    if (areas.length < 2 || activity.part) return "";
    return '<span class="block text-[10px] text-secondary mt-0.5">Meta del año: ' + areas.map(function (x) { return esc(x.name) + " " + number(x.target, activity.is_money); }).join(" · ") + "</span>";
  }

  function name(activity) {
    return '<span class="font-semibold text-on-surface">' + esc(activity.name) + "</span>" + detailButton(activity, true) +
      (activity.stock ? " " + badge("Inventario", "muted") : "") + (activity.is_money ? " " + badge("Valor", "code") : "") + areaTargets(activity) +
      (activity.available === false ? '<span class="block text-[10px] text-error">Reportes no entregó toda la ejecución</span>' : "") +
      (activity.part && !activity.separated ? '<span class="block text-[10px] text-secondary">Reportes no separa esta ejecución por área: va en «juntas»</span>' : "");
  }

  // Actividades agrupadas por área comercial (el servidor ya las entrega en el orden de las áreas).
  function byArea(activities) {
    var groups = [];
    var index = {};
    activities.forEach(function (a) {
      var area = a.area || "Otras actividades";
      if (!(area in index)) { index[area] = groups.length; groups.push({ area: area, items: [] }); }
      groups[index[area]].items.push(a);
    });
    return groups;
  }

  // Filas de una tabla con un subtítulo por área. El subtítulo se oculta si la búsqueda no deja ninguna de sus filas.
  function areaRows(activities, span, rowHtml) {
    return byArea(activities).map(function (g) {
      var text = fold(g.items.map(function (a) { return a.name; }).join(" "));
      return '<tr data-bv-item data-bv-group data-bv-text="' + esc(text) + '"><td colspan="' + span + '" class="py-2 px-3 bg-primary/5 text-[11px] font-bold uppercase tracking-wider text-primary">' + icon("workspaces", 15) + " " + esc(g.area) + ' <span class="font-semibold text-secondary normal-case tracking-normal">· ' + g.items.length + (g.items.length === 1 ? " actividad" : " actividades") + "</span></td></tr>" + g.items.map(rowHtml).join("");
    }).join("");
  }

  // --- Resumen del mes: una tarjeta por actividad -----------------------------------------------------------------
  function figureHtml(label, figures, money) {
    var pct = figures.pct;
    return '<div class="rounded-xl bg-surface-container-low p-3"><div class="flex items-center justify-between gap-2"><span class="text-[11px] font-semibold uppercase tracking-wider text-secondary">' + esc(label) + '</span><strong class="text-sm ' + tone(pct).text + '">' + pctText(pct) + "</strong></div>" +
      '<div class="mt-2">' + bar(pct) + "</div>" +
      '<div class="flex justify-between gap-2 text-[11px] text-secondary mt-1.5 whitespace-nowrap" title="' + esc("Ejecutado " + number(figures.done, money) + " · Meta " + number(figures.target, money)) + '"><span>Ejecutado <strong class="text-on-surface">' + short(figures.done, money) + '</strong></span><span>Meta <strong class="text-on-surface">' + short(figures.target, money) + "</strong></span></div></div>";
  }

  // Indicadores de cumplimiento del mes (tareas, inmuebles y avisos), como en el Reporte funcionario de Reportes.
  var STATE_TONES = {
    ok: "bg-emerald-50 text-emerald-800 border-emerald-600/20",
    warn: "bg-amber-50 text-amber-800 border-amber-500/30",
    bad: "bg-error-container/40 text-error border-error/20",
  };
  function stateChip(item) {
    return '<span class="px-2 py-0.5 rounded-full border text-[11px] ' + (STATE_TONES[item.tone] || STATE_TONES.ok) + '">' + esc(item.label) + " <strong>" + number(item.value) + "</strong></span>";
  }

  // Indicadores como filas de las tablas: «meta» es el total (se busca el 100 %) y «ejecutado» lo que cumple.
  function indicatorFigures(f) {
    return f ? { target: f.total, done: f.done, pct: f.pct } : null;
  }

  function indicatorName(i) {
    return '<span class="font-semibold text-on-surface">' + esc(i.name) + "</span> " + badge("Cumplimiento", "code") +
      (i.available === false ? '<span class="block text-[10px] text-error">Reportes no entregó este indicador</span>' : "");
  }

  var INDICATOR_ICONS ={ tareas: "task_alt", inmuebles: "home_work", avisos_nuevos: "signpost", avisos_retoques: "format_paint" };
  function indicatorsHtml(data) {
    var list = data.indicators || [];
    if (!list.length) return "";
    var monthName = MONTHS[data.month - 1].toLowerCase();
    return '<section class="mb-4"><p class="text-[11px] font-semibold uppercase tracking-wider text-secondary mb-2">Cumplimiento en ' + esc(monthName) + '</p><div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3">' + list.map(function (i) {
      var detail = !i.available ? '<span class="text-error">Reportes no entregó este indicador</span>'
        : i.total > 0 ? esc(i.done_label) + ' <strong class="text-on-surface">' + number(i.done) + '</strong> de <strong class="text-on-surface">' + number(i.total) + "</strong>"
        : "Sin registros en el mes";
      return '<article class="' + CARD + ' p-4" data-bv-item data-bv-text="' + esc(fold(i.name)) + '"><div class="flex items-center gap-3"><div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0">' + icon(INDICATOR_ICONS[i.key] || "fact_check", 22) + '</div><div class="min-w-0 flex-1"><span class="block text-[11px] font-medium text-secondary">' + esc(i.name) + '</span><strong class="block text-base font-bold ' + tone(i.pct).text + '">' + pctText(i.pct) + "</strong></div></div>" +
        '<div class="mt-3">' + bar(i.pct) + '</div><p class="text-[11px] text-secondary mt-1.5">' + detail + "</p>" +
        (i.available && i.total > 0 ? '<div class="flex flex-wrap gap-1.5 mt-2">' + (i.breakdown || []).map(stateChip).join("") + "</div>" : "") +
        "</article>";
    }).join("") + "</div></section>";
  }

  // Pendientes por entregar: estudios aprobados cuyo contrato falta entregar (acumulado), como el Reporte funcionario.
  // Se muestran si la persona (o la empresa) tiene la meta de estudios o si hay alguno pendiente.
  function pendingHtml(data) {
    var p = data.pending_deliveries;
    var hasStudies = (data.activities || []).some(function (a) { return fold(a.name).indexOf("estudios a la aseguradora") === 0; });
    if (!p || (!hasStudies && !p.total)) return "";
    var team = (p.rows || []).some(function (r) { return r.funcionario; });
    var head = '<div class="flex flex-wrap items-center gap-3 mb-3"><div class="w-10 h-10 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0 scm-head-icon">' + icon("local_shipping", 22) + '</div><div class="min-w-0 flex-1"><div class="flex items-center gap-2"><h4 class="text-sm font-bold text-on-surface">Pendientes por entregar</h4><span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-inverse-surface text-on-secondary">' + number(p.total) + "</span></div>" +
      '<p class="text-[11px] text-secondary">Estudios a la aseguradora aprobados cuyo contrato falta entregar, acumulados' + (p.total ? " · Valor " + esc(number(p.value, true)) : "") + ".</p></div></div>";
    var body;
    if (!p.available) body = '<p class="text-xs text-error">Reportes no entregó los pendientes por entregar. Intenta de nuevo en unos minutos.</p>';
    else if (!p.total) body = '<p class="text-xs text-secondary">No hay pendientes por entregar.</p>';
    else body = '<div class="overflow-x-auto rounded-xl border border-surface-container"><table class="w-full text-xs text-on-surface"><thead class="bg-surface-container-low text-[11px] text-secondary uppercase tracking-wider"><tr>' +
      ["Solicitud", "Cliente", "Aseguradora"].concat(team ? ["Funcionario"] : []).concat(["Aprobado", "Días", "Tarea de entrega", "Valor"]).map(function (label, index, all) { return '<th class="' + TH + (index >= all.length - 2 ? " text-right" : " text-left") + '">' + label + "</th>"; }).join("") +
      '</tr></thead><tbody class="divide-y divide-surface-container">' + p.rows.map(function (r) {
        return '<tr data-bv-item data-bv-text="' + esc(fold([r.solicitud, r.cliente, r.aseguradora, r.funcionario, "pendientes por entregar"].join(" "))) + '"><td class="py-2 px-3 whitespace-nowrap">' + esc(r.solicitud || "—") + '</td><td class="py-2 px-3">' + esc(r.cliente || "—") + '</td><td class="py-2 px-3">' + esc(r.aseguradora || "—") + "</td>" +
          (team ? '<td class="py-2 px-3">' + esc(r.funcionario || "—") + "</td>" : "") +
          '<td class="py-2 px-3 whitespace-nowrap">' + esc(r.fecha || "—") + '</td><td class="py-2 px-3 text-right font-semibold">' + number(r.dias) + '</td><td class="py-2 px-3 text-right">' + esc(r.tarea || "—") + '</td><td class="py-2 px-3 text-right whitespace-nowrap">' + number(r.valor, true) + "</td></tr>";
      }).join("") + "</tbody></table></div>";
    return '<section class="' + CARD + ' p-5 mb-4">' + head + body + "</section>";
  }

  function summaryHtml(data) {
    var month = data.month;
    return indicatorsHtml(data) + pendingHtml(data) + byArea(data.activities).map(function (g) {
      return '<section class="mb-4" data-bv-item data-bv-group data-bv-text="' + esc(fold(g.items.map(function (a) { return a.name; }).join(" "))) + '"><p class="text-[11px] font-bold uppercase tracking-wider text-primary mb-2">' + icon("workspaces", 15) + " " + esc(g.area) + ' <span class="font-semibold text-secondary normal-case tracking-normal">· metas de ' + esc(MONTHS[month - 1].toLowerCase()) + "</span></p>" + summaryCards(g.items, month) + "</section>";
    }).join("");
  }

  function summaryCards(activities, month) {
    return '<div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3">' + activities.map(function (a) {
      var money = !!a.is_money;
      var mediums = a.by_medium;
      return '<article class="' + CARD + ' p-5" data-bv-item data-bv-text="' + esc(fold(a.name)) + '"><div class="flex items-start justify-between gap-3 mb-3"><h4 class="text-sm font-bold text-on-surface">' + esc(a.name) + '</h4><div class="flex gap-1">' + (a.stock ? badge("Inventario", "muted") : "") + (money ? badge("Valor", "code") : badge("Cantidad", "muted")) + "</div></div>" +
        (a.available === false ? '<p class="text-[11px] text-error mb-2">Reportes no entregó toda la ejecución; las cifras pueden estar incompletas.</p>' : "") +
        figureHtml(MONTHS[month - 1], a.month || {}, money) +
        (mediums && mediums.length ? '<div class="mt-3"><p class="text-[11px] font-semibold uppercase tracking-wider text-secondary mb-1.5">Por medio en ' + MONTHS[month - 1].toLowerCase() + '</p><div class="flex flex-wrap gap-1.5">' + mediums.map(function (m) {
          return '<span class="px-2 py-0.5 rounded-full text-[11px] bg-surface-container text-on-surface">' + esc(m.name) + " <strong>" + Number(m.total).toLocaleString("es-CO") + "</strong></span>";
        }).join("") + "</div></div>" : "") + detailButton(a, false) + "</article>";
    }).join("") + "</div>";
  }

  // --- Ejecución anual: el mes, lo acumulado y el año completo en una tabla ------------------------------------------
  function sectionRow(title, span) {
    return '<tr><td colspan="' + span + '" class="py-2 px-3 bg-surface-container-low text-[11px] font-semibold uppercase tracking-wider text-secondary">' + esc(title) + "</td></tr>";
  }

  function cells(figures, money, withBar) {
    var pct = figures ? figures.pct : null;
    return '<td class="py-2 px-3 text-right whitespace-nowrap">' + number(figures && figures.target, money) + '</td><td class="py-2 px-3 text-right whitespace-nowrap">' + number(figures && figures.done, money) + "</td>" +
      '<td class="py-2 px-3 text-right whitespace-nowrap font-semibold ' + tone(pct).text + '">' + (withBar ? '<div class="min-w-[90px]">' + pctText(pct) + '<div class="mt-1">' + bar(pct) + "</div></div>" : pctText(pct)) + "</td>";
  }

  function annualHtml(data) {
    var month = MONTHS[data.month - 1];
    var head = '<thead class="bg-surface-container-low text-[11px] text-secondary uppercase tracking-wider"><tr><th rowspan="2" class="' + TH + ' text-left sticky left-0 bg-surface-container-low">Actividad</th>' +
      '<th colspan="3" class="' + TH + ' text-center border-l border-surface-container">Acumulado ene–' + esc(SHORT[data.month - 1].toLowerCase()) + '</th><th colspan="3" class="' + TH + ' text-center border-l border-surface-container">Año completo ' + esc(data.year) + "</th></tr><tr>" +
      ["Meta", "Ejecutado", "%", "Meta", "Ejecutado", "Avance"].map(function (label, index) {
        return '<th class="' + TH + " text-right" + (index % 3 === 0 ? " border-l border-surface-container" : "") + '">' + label + "</th>";
      }).join("") + "</tr></thead>";
    var rows = areaRows(data.activities, 7, function (a) {
      var money = !!a.is_money;
      return '<tr data-bv-item data-bv-text="' + esc(fold(a.name)) + '" class="hover:bg-surface-container-low/60"><td class="py-2 px-3 sticky left-0 bg-surface-container-lowest min-w-[200px]">' + name(a) + "</td>" +
        cells(a.accumulated, money, false) + cells(a.year, money, true) + "</tr>";
    });
    var indicators = data.indicators || [];
    if (indicators.length) {
      rows += sectionRow("Indicadores de cumplimiento", 7) + indicators.map(function (i) {
        var acc = indicatorFigures(i.accumulated);
        return '<tr data-bv-item data-bv-text="' + esc(fold(i.name)) + '" class="hover:bg-surface-container-low/60"><td class="py-2 px-3 sticky left-0 bg-surface-container-lowest min-w-[200px]">' + indicatorName(i) + "</td>" +
          cells(acc, false, false) + cells(acc, false, true) + "</tr>";
      }).join("");
    }
    return '<div class="' + CARD + ' overflow-x-auto"><table class="w-full text-xs text-on-surface">' + head + '<tbody class="divide-y divide-surface-container">' + rows + "</tbody></table></div>" +
      '<p class="text-[11px] text-secondary mt-2">Acumulado: de enero al mes de corte (cámbialo en «Mes de corte»; lo del mes solo está en Resumen del mes). Año completo: la meta de los 12 meses frente a lo ejecutado hasta ' + esc(month.toLowerCase()) + ". En las actividades de inventario (oferta) se toma el valor al cierre del mes, no la suma." +
      (data.activities.some(function (a) { return a.part; }) ? " Las actividades con metas en Arrendamientos y Ventas salen en cada área y también juntas; un registro de «Arriendo/Venta» cuenta en las dos áreas." : "") +
      (indicators.length ? " En los indicadores de cumplimiento la meta es el total al cierre de cada mes (se busca el 100 %) y lo ejecutado, lo que cumple; el acumulado y el año suman los cierres de enero al mes de corte." : "") + "</p>";
  }

  // --- Ejecución mensual: mes a mes por actividad -------------------------------------------------------------------
  function monthlyHtml(data) {
    var head = '<thead class="bg-surface-container-low text-[11px] text-secondary uppercase tracking-wider"><tr><th class="' + TH + ' text-left sticky left-0 bg-surface-container-low">Actividad</th>' +
      SHORT.map(function (label, index) { return '<th class="' + TH + " text-center" + (index + 1 === data.month ? " text-primary" : "") + '">' + label + "</th>"; }).join("") +
      '<th class="' + TH + ' text-center border-l border-surface-container">' + (data.month < 12 ? "A " + SHORT[data.month - 1].toLowerCase() : "Total") + "</th></tr></thead>";
    var rows = areaRows(data.activities, 14, function (a) {
      var money = !!a.is_money;
      var months = a.months || {};
      var targets = a.targets || {};
      var tds = "";
      for (var m = 1; m <= 12; m++) {
        var f = months[m];
        if (f) {
          tds += '<td class="py-1.5 px-2 text-center whitespace-nowrap ' + tone(f.pct).cell + '" title="' + esc(MONTHS[m - 1] + ": ejecutado " + number(f.done, money) + " de " + number(f.target, money) + " (" + pctText(f.pct) + ")") + '"><strong class="block text-[12px] text-on-surface">' + short(f.done, money) + '</strong><span class="block text-[10px] text-secondary">de ' + short(f.target, money) + '</span><span class="block text-[10px] font-semibold ' + tone(f.pct).text + '">' + pctText(f.pct) + "</span></td>";
        } else {
          tds += '<td class="py-1.5 px-2 text-center whitespace-nowrap text-secondary" title="' + esc(MONTHS[m - 1] + ": todavía no ha pasado") + '"><span class="block text-[12px]">—</span><span class="block text-[10px]">meta ' + short(targets[m], money) + "</span></td>";
        }
      }
      var acc = a.accumulated || {};
      tds += '<td class="py-1.5 px-2 text-center whitespace-nowrap border-l border-surface-container ' + tone(acc.pct).cell + '" title="' + esc("Ejecutado " + number(acc.done, money) + " de " + number(acc.target, money)) + '"><strong class="block text-[12px] text-on-surface">' + short(acc.done, money) + '</strong><span class="block text-[10px] text-secondary">de ' + short(acc.target, money) + '</span><span class="block text-[10px] font-semibold ' + tone(acc.pct).text + '">' + pctText(acc.pct) + "</span></td>";
      return '<tr data-bv-item data-bv-text="' + esc(fold(a.name)) + '"><td class="py-2 px-3 sticky left-0 bg-surface-container-lowest min-w-[200px] align-middle">' + name(a) + "</td>" + tds + "</tr>";
    });
    var indicators = data.indicators || [];
    if (indicators.length) {
      rows += sectionRow("Indicadores de cumplimiento (al cierre de cada mes)", 14) + indicators.map(function (i) {
        var tds = "";
        for (var m = 1; m <= 12; m++) {
          var f = (i.months || {})[m];
          if (f && f.total > 0) {
            tds += '<td class="py-1.5 px-2 text-center whitespace-nowrap ' + tone(f.pct).cell + '" title="' + esc(MONTHS[m - 1] + ": " + i.done_label.toLowerCase() + " " + number(f.done) + " de " + number(f.total) + " (" + pctText(f.pct) + ")") + '"><strong class="block text-[12px] text-on-surface">' + number(f.done) + '</strong><span class="block text-[10px] text-secondary">de ' + number(f.total) + '</span><span class="block text-[10px] font-semibold ' + tone(f.pct).text + '">' + pctText(f.pct) + "</span></td>";
          } else {
            tds += '<td class="py-1.5 px-2 text-center whitespace-nowrap text-secondary" title="' + esc(MONTHS[m - 1] + (m > data.month ? ": todavía no ha pasado" : ": sin registros en Reportes")) + '"><span class="block text-[12px]">—</span></td>';
          }
        }
        var acc = i.accumulated || {};
        tds += '<td class="py-1.5 px-2 text-center whitespace-nowrap border-l border-surface-container ' + tone(acc.pct).cell + '"><strong class="block text-[12px] text-on-surface">' + number(acc.done) + '</strong><span class="block text-[10px] text-secondary">de ' + number(acc.total) + '</span><span class="block text-[10px] font-semibold ' + tone(acc.pct).text + '">' + pctText(acc.pct) + "</span></td>";
        return '<tr data-bv-item data-bv-text="' + esc(fold(i.name)) + '"><td class="py-2 px-3 sticky left-0 bg-surface-container-lowest min-w-[200px] align-middle">' + indicatorName(i) + "</td>" + tds + "</tr>";
      }).join("");
    }
    return '<div class="' + CARD + ' overflow-x-auto"><table class="w-full text-xs text-on-surface">' + head + '<tbody class="divide-y divide-surface-container">' + rows + "</tbody></table></div>" +
      '<div class="flex flex-wrap items-center gap-3 text-[11px] text-secondary mt-2"><span>Cada mes: ejecutado, meta y cumplimiento.</span><span class="inline-flex items-center gap-1"><span class="w-3 h-3 rounded bg-emerald-50 border border-emerald-600/30"></span>100 % o más</span><span class="inline-flex items-center gap-1"><span class="w-3 h-3 rounded bg-amber-50 border border-amber-500/30"></span>80 a 99 %</span><span class="inline-flex items-center gap-1"><span class="w-3 h-3 rounded bg-error-container/40 border border-error/30"></span>menos de 80 %</span></div>';
  }

  // --- Presupuesto: las metas de cada mes ---------------------------------------------------------------------------
  function budgetHtml(data) {
    var head = '<thead class="bg-surface-container-low text-[11px] text-secondary uppercase tracking-wider"><tr><th class="' + TH + ' text-left sticky left-0 bg-surface-container-low">Actividad</th>' +
      SHORT.map(function (label, index) { return '<th class="' + TH + " text-right" + (index + 1 === data.month ? " text-primary" : "") + '">' + label + "</th>"; }).join("") +
      '<th class="' + TH + ' text-right border-l border-surface-container">Año</th></tr></thead>';
    var rows = areaRows(data.activities, 14, function (a) {
      var money = !!a.is_money;
      var targets = a.targets || {};
      var tds = "";
      for (var m = 1; m <= 12; m++) {
        var value = Number(targets[m] || 0);
        tds += '<td class="py-2 px-3 text-right whitespace-nowrap' + (m === data.month ? " bg-primary/5 font-semibold" : "") + (value ? "" : " text-secondary") + '"' + (value && money ? ' title="' + esc(number(value, money)) + '"' : "") + ">" + (value ? short(value, money) : "—") + "</td>";
      }
      return '<tr data-bv-item data-bv-text="' + esc(fold(a.name)) + '"><td class="py-2 px-3 sticky left-0 bg-surface-container-lowest min-w-[200px]">' + name(a) + "</td>" + tds +
        '<td class="py-2 px-3 text-right whitespace-nowrap font-bold border-l border-surface-container">' + number(a.year && a.year.target, money) + "</td></tr>";
    });
    return '<div class="' + CARD + ' overflow-x-auto"><table class="w-full text-xs text-on-surface">' + head + '<tbody class="divide-y divide-surface-container">' + rows + "</tbody></table></div>" +
      '<p class="text-[11px] text-secondary mt-2">Metas cargadas en Reportes para ' + esc(data.year) + ". En las de inventario (oferta), el año es la meta del último mes.</p>";
  }

  // --- Ver detalles: registros de una actividad y su desglose ------------------------------------------------------
  // Los registros con que Reportes cuenta la actividad (CommercialBudgetReport::detail), del mes de corte o de lo
  // acumulado del año, agrupados por el campo que se elija (tipo de inmueble, destinación, barrio, medio…).
  var DETAIL_LIMIT = 300;

  function groupRecords(records, key, money) {
    var groups = {};
    records.forEach(function (r) {
      var label = (r.dims && r.dims[key]) || "Sin dato";
      if (!groups[label]) groups[label] = { label: label, count: 0, value: 0 };
      groups[label].count++;
      groups[label].value += Number(r.value || 0);
    });
    var list = Object.keys(groups).map(function (k) { return groups[k]; });
    list.sort(function (a, b) { return money ? b.value - a.value || b.count - a.count : b.count - a.count || b.value - a.value; });
    return list;
  }

  function detailHtml(detail, view, ctx) {
    var data = detail;
    var monthName = MONTHS[data.month - 1];
    var back = '<button type="button" class="' + GHOST + '" data-bv-detail-back>' + icon("arrow_back", 15) + "Volver</button>";
    var head = '<div class="' + CARD + ' rounded-3xl p-6 mb-4"><div class="flex flex-wrap items-start gap-4"><div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0 scm-head-icon">' + icon("manage_search", 22) + '</div><div class="min-w-0 flex-1"><div class="flex flex-wrap items-center gap-2"><h3 class="text-lg font-bold text-on-surface">' + esc(data.name) + "</h3>" + (data.is_money ? badge("Valor", "code") : badge("Cantidad", "muted")) + "</div>" +
      '<p class="text-xs text-secondary mt-1">Detalle de los registros con que Reportes cuenta esta actividad' + (ctx ? " · " + esc(ctx) : "") + ". Elige el periodo y por qué desglosar.</p></div>" + back + "</div></div>";
    if (!data.available) {
      return head + emptyHtml("search_off", "Sin detalle para esta actividad", data.message || "Reportes no entregó el detalle.");
    }
    var monthRecords = data.records.filter(function (r) { return r.month === data.month; });
    var records = view.period === "mes" ? monthRecords : data.records;
    var periods = [["mes", monthName, monthRecords.length], ["acumulado", "Acumulado ene–" + SHORT[data.month - 1].toLowerCase(), data.records.length]];
    var pill = function (active, attrs, label, count) {
      return '<button type="button" ' + attrs + ' class="flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold transition-all cursor-pointer ' + (active ? "bg-inverse-surface text-on-secondary shadow-sm" : "bg-surface-container hover:bg-surface-container-high text-on-surface") + '">' + esc(label) + (count === undefined ? "" : ' <span class="px-1.5 rounded-full text-[10px] ' + (active ? "bg-white/20" : "bg-surface-container-lowest") + '">' + number(count) + "</span>") + "</button>";
    };
    var unmatched = (data.unmatched || []).filter(function (m) { return view.period === "acumulado" || m === data.month; });
    var notice = unmatched.length ? '<p class="text-[11px] text-error mb-3">' + icon("info", 15) + " En " + unmatched.map(function (m) { return MONTHS[m - 1].toLowerCase(); }).join(", ") + " los registros de Reportes no cuadran con lo ejecutado, así que " + (unmatched.length === 1 ? "ese mes no se incluye" : "esos meses no se incluyen") + " en el detalle.</p>" : "";
    var html = head + '<div class="flex flex-wrap items-center gap-2 mb-3"><span class="text-[11px] font-semibold uppercase tracking-wider text-secondary mr-1">Periodo</span>' + periods.map(function (p) { return pill(view.period === p[0], 'data-bv-detail-period="' + p[0] + '"', p[1], p[2]); }).join("") + "</div>" + notice;
    if (!records.length) {
      return html + emptyHtml("inbox", "Sin registros en el periodo", "No hay registros de esta actividad en " + (view.period === "mes" ? monthName.toLowerCase() : "lo que va del año") + ".");
    }
    var dims = data.dimensions || [];
    var dim = dims.filter(function (d) { return d.key === view.dim; })[0] || dims[0];
    var withValue = records.some(function (r) { return r.value !== null && r.value !== undefined; });
    var total = records.length;
    var totalValue = records.reduce(function (sum, r) { return sum + Number(r.value || 0); }, 0);
    if (dim) {
      var groups = groupRecords(records, dim.key, data.is_money);
      html += '<div class="flex flex-wrap items-center gap-2 mb-3"><span class="text-[11px] font-semibold uppercase tracking-wider text-secondary mr-1">Desglosar por</span>' + dims.map(function (d) { return pill(d.key === dim.key, 'data-bv-detail-dim="' + esc(d.key) + '"', d.label); }).join("") + "</div>" +
        '<div class="' + CARD + ' overflow-x-auto mb-4"><table class="w-full text-xs text-on-surface"><thead class="bg-surface-container-low text-[11px] text-secondary uppercase tracking-wider"><tr><th class="' + TH + ' text-left">' + esc(dim.label) + '</th><th class="' + TH + ' text-right">Cantidad</th><th class="' + TH + ' text-left min-w-[160px]">Participación</th>' + (withValue ? '<th class="' + TH + ' text-right">Valor</th>' : "") + "</tr></thead><tbody class=\"divide-y divide-surface-container\">" +
        groups.map(function (g) {
          var share = data.is_money && totalValue ? g.value * 100 / totalValue : g.count * 100 / total;
          share = Math.round(share * 10) / 10;
          return '<tr class="hover:bg-surface-container-low/60"><td class="py-2 px-3 font-semibold">' + esc(g.label) + '</td><td class="py-2 px-3 text-right">' + number(g.count) + '</td><td class="py-2 px-3"><div class="flex items-center gap-2"><div class="flex-1 h-1.5 rounded-full bg-surface-container overflow-hidden"><div class="h-full rounded-full bg-primary" style="width:' + Math.min(100, share) + '%"></div></div><span class="text-[11px] text-secondary w-12 text-right">' + pctText(share) + "</span></div></td>" + (withValue ? '<td class="py-2 px-3 text-right whitespace-nowrap">' + number(g.value, true) + "</td>" : "") + "</tr>";
        }).join("") +
        '<tr class="bg-surface-container-low font-bold"><td class="py-2 px-3">Total</td><td class="py-2 px-3 text-right">' + number(total) + '</td><td class="py-2 px-3"></td>' + (withValue ? '<td class="py-2 px-3 text-right whitespace-nowrap">' + number(totalValue, true) + "</td>" : "") + "</tr></tbody></table></div>";
    }
    // Lista de registros (para mostrarlos si se piden en una reunión).
    var term = fold(view.term);
    var columns = [["fecha", "Fecha"], ["inmueble", "Inmueble"], ["referencia", "Referencia"], ["cliente", "Cliente"]].filter(function (c) { return records.some(function (r) { return r[c[0]]; }); });
    var dimCols = dims.slice(0, 4);
    var filtered = records.filter(function (r) {
      if (!term) return true;
      var text = [r.fecha, r.inmueble, r.referencia, r.cliente, r.direccion, r.observacion].concat(Object.keys(r.dims || {}).map(function (k) { return r.dims[k]; })).join(" ");
      return fold(text).indexOf(term) !== -1;
    });
    var shown = filtered.slice(0, DETAIL_LIMIT);
    html += '<div class="flex flex-wrap items-center gap-2 mb-2"><h4 class="text-sm font-bold text-on-surface">Registros</h4><span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-surface-container">' + number(filtered.length) + '</span><input type="search" class="' + INPUT + ' sm:max-w-[260px] sm:ml-auto" placeholder="Buscar en los registros…" aria-label="Buscar en los registros" data-bv-detail-search value="' + esc(view.term) + '"></div>' +
      '<div class="' + CARD + ' overflow-x-auto"><table class="w-full text-xs text-on-surface"><thead class="bg-surface-container-low text-[11px] text-secondary uppercase tracking-wider"><tr>' + (view.period === "acumulado" ? '<th class="' + TH + ' text-left">Mes</th>' : "") +
      columns.map(function (c) { return '<th class="' + TH + ' text-left">' + c[1] + "</th>"; }).join("") + dimCols.map(function (d) { return '<th class="' + TH + ' text-left">' + esc(d.label) + "</th>"; }).join("") + (withValue ? '<th class="' + TH + ' text-right">Valor</th>' : "") + "</tr></thead><tbody class=\"divide-y divide-surface-container\">" +
      (shown.length ? shown.map(function (r) {
        return '<tr class="hover:bg-surface-container-low/60"' + (r.direccion || r.observacion ? ' title="' + esc([r.direccion, r.observacion].filter(Boolean).join(" · ")) + '"' : "") + ">" + (view.period === "acumulado" ? '<td class="py-2 px-3 whitespace-nowrap">' + SHORT[r.month - 1] + "</td>" : "") +
          columns.map(function (c) { return '<td class="py-2 px-3' + (c[0] === "fecha" ? " whitespace-nowrap" : "") + '">' + esc(r[c[0]] || "—") + "</td>"; }).join("") +
          dimCols.map(function (d) { return '<td class="py-2 px-3">' + esc((r.dims && r.dims[d.key]) || "—") + "</td>"; }).join("") +
          (withValue ? '<td class="py-2 px-3 text-right whitespace-nowrap">' + (r.value === null || r.value === undefined ? "—" : number(r.value, true)) + "</td>" : "") + "</tr>";
      }).join("") : '<tr><td colspan="20" class="py-6 text-center text-secondary">Ningún registro coincide con la búsqueda.</td></tr>') + "</tbody></table></div>" +
      (filtered.length > DETAIL_LIMIT ? '<p class="text-[11px] text-secondary mt-2">Se muestran los primeros ' + DETAIL_LIMIT + " de " + number(filtered.length) + " registros; usa la búsqueda para encontrar uno.</p>" : "");
    return html;
  }

  // --- Comparativa anual: lo acumulado hasta el mes de corte frente a los mismos meses de años anteriores ----------------
  // Cada actividad se busca en cada año por área, nombre y si es valor; un año sin meta de esa actividad sale con «—».
  // Una fila con toda la ejecución (la de una sola área o la de juntas) se compara con la de toda la ejecución del otro
  // año, aunque ese año la meta estuviera en otra área (Captaciones 2025 solo en Arrendamientos ↔ juntas 2026); la
  // parte de un área, solo con la parte de esa área.
  function rowKey(a) { return (a.part ? a.area + "|" : "") + fold(a.name) + "|" + (a.is_money ? "1" : "0"); }

  function variation(current, previous) {
    if (current === null || current === undefined || previous === null || previous === undefined || !previous) return null;
    return Math.round((current - previous) * 1000 / Math.abs(previous)) / 10;
  }

  function variationCell(value, points) {
    if (value === null) return '<td class="py-2 px-3 text-right whitespace-nowrap text-secondary border-l border-surface-container">—</td>';
    var text = (value > 0 ? "+" : "") + Number(value).toLocaleString("es-CO") + (points ? " pts" : " %");
    return '<td class="py-2 px-3 text-right whitespace-nowrap font-semibold border-l border-surface-container ' + (value >= 0 ? "text-emerald-800" : "text-error") + '">' + icon(value >= 0 ? "trending_up" : "trending_down", 15) + " " + text + "</td>";
  }

  function compareCell(figures, money) {
    if (!figures) return '<td class="py-2 px-3 text-right whitespace-nowrap text-secondary border-l border-surface-container" title="Sin meta de esta actividad ese año">—</td>';
    return '<td class="py-2 px-3 text-right whitespace-nowrap border-l border-surface-container" title="' + esc("Ejecutado " + number(figures.done, money) + " · Meta " + number(figures.target, money)) + '"><strong class="block text-[12px] text-on-surface">' + short(figures.done, money) + '</strong><span class="block text-[10px] text-secondary">de ' + short(figures.target, money) + '</span><span class="block text-[10px] font-semibold ' + tone(figures.pct).text + '">' + pctText(figures.pct) + "</span></td>";
  }

  /** @param {Array<{year:number, rows:Array, indicators:Array}>} years del más antiguo al de corte */
  function compareHtml(years, month, choice) {
    var current = years[years.length - 1];
    var previous = years.length > 1 ? years[years.length - 2] : null;
    var maps = years.map(function (y) { var m = {}; y.rows.forEach(function (a) { m[rowKey(a)] = a; }); return m; });
    var span = years.length + 2;
    var pills = '<div class="flex flex-wrap items-center gap-2 mb-3"><span class="text-[11px] font-semibold uppercase tracking-wider text-secondary mr-1">Comparar con</span>' + [1, 2, 3].map(function (n) {
      var active = n === choice;
      return '<button type="button" data-bv-cmp-years="' + n + '" class="px-3 py-1.5 rounded-xl text-xs font-semibold transition-all cursor-pointer ' + (active ? "bg-inverse-surface text-on-secondary shadow-sm" : "bg-surface-container hover:bg-surface-container-high text-on-surface") + '">' + (n === 1 ? "El año anterior" : "Los " + n + " años anteriores") + "</button>";
    }).join("") + "</div>";
    var head = '<thead class="bg-surface-container-low text-[11px] text-secondary uppercase tracking-wider"><tr><th class="' + TH + ' text-left sticky left-0 bg-surface-container-low">Actividad</th>' +
      years.map(function (y) { return '<th class="' + TH + ' text-right border-l border-surface-container' + (y === current ? " text-primary" : "") + '">' + y.year + "</th>"; }).join("") +
      '<th class="' + TH + ' text-right border-l border-surface-container">' + (previous ? "Variación vs " + previous.year : "Variación") + "</th></tr></thead>";
    var body = areaRows(current.rows, span, function (a) {
      var key = rowKey(a);
      var money = !!a.is_money;
      var prev = previous ? maps[years.length - 2][key] : null;
      return '<tr data-bv-item data-bv-text="' + esc(fold(a.name)) + '" class="hover:bg-surface-container-low/60"><td class="py-2 px-3 sticky left-0 bg-surface-container-lowest min-w-[200px]">' + name(a) + "</td>" +
        years.map(function (y, i) { var found = maps[i][key]; return compareCell(found ? found.accumulated : null, money); }).join("") +
        variationCell(variation(a.accumulated && a.accumulated.done, prev && prev.accumulated ? prev.accumulated.done : null), false) + "</tr>";
    });
    var indicators = current.indicators || [];
    if (indicators.length) {
      body += sectionRow("Indicadores de cumplimiento", span) + indicators.map(function (i) {
        var byYear = years.map(function (y) { return (y.indicators || []).filter(function (x) { return x.key === i.key; })[0] || null; });
        var prev = previous ? byYear[years.length - 2] : null;
        var cur = i.accumulated && i.accumulated.pct;
        var prevPct = prev && prev.accumulated ? prev.accumulated.pct : null;
        return '<tr data-bv-item data-bv-text="' + esc(fold(i.name)) + '" class="hover:bg-surface-container-low/60"><td class="py-2 px-3 sticky left-0 bg-surface-container-lowest min-w-[200px]">' + indicatorName(i) + "</td>" +
          byYear.map(function (x) { return compareCell(x && x.accumulated && x.accumulated.total ? indicatorFigures(x.accumulated) : null, false); }).join("") +
          variationCell(cur === null || cur === undefined || prevPct === null || prevPct === undefined ? null : Math.round((cur - prevPct) * 10) / 10, true) + "</tr>";
      }).join("");
    }
    return pills + '<div class="' + CARD + ' overflow-x-auto"><table class="w-full text-xs text-on-surface">' + head + '<tbody class="divide-y divide-surface-container">' + body + "</tbody></table></div>" +
      '<p class="text-[11px] text-secondary mt-2">Cada año: lo ejecutado de enero a ' + esc(MONTHS[month - 1].toLowerCase()) + ", su meta y el cumplimiento. La variación compara lo ejecutado con el año anterior (en los indicadores, la diferencia de cumplimiento en puntos). «—»: ese año no hubo meta de la actividad. En la oferta (inventario) es el valor al cierre del mes. Los indicadores de cumplimiento existen desde febrero de 2026, cuando Reportes empezó a guardar sus fotos diarias.</p>";
  }

  var RENDER = { resumen: summaryHtml, anual: annualHtml, mensual: monthlyHtml, presupuesto: budgetHtml };

  // --- Montaje ------------------------------------------------------------------------------------------------------
  /**
   * @param {HTMLElement} root
   * @param {{action:string, team?:boolean, tab?:string, note?:string}} options
   *   team: muestra el filtro de funcionario (Toda la empresa o uno) y el botón Actualizar.
   */
  function mount(root, options) {
    var now = new Date();
    var state = {
      year: now.getFullYear(), month: now.getMonth() + 1, maxYear: now.getFullYear(), maxMonth: now.getMonth() + 1,
      employee: "", employees: [], me: "", tab: options.tab || "resumen", data: null, term: "", area: "", compareYears: 2, compare: {},
    };
    var team = !!options.team;
    root.innerHTML = '<form class="' + CARD + ' p-4 flex flex-wrap items-end gap-3 mb-4" data-bv-form>' +
      '<label class="flex flex-col gap-1 text-[11px] font-semibold text-secondary">Año<select class="' + INPUT + ' w-28" name="year"></select></label>' +
      '<label class="flex flex-col gap-1 text-[11px] font-semibold text-secondary">Mes de corte<select class="' + INPUT + ' w-40" name="month"></select></label>' +
      (team ? '<label class="flex flex-col gap-1 text-[11px] font-semibold text-secondary min-w-[240px] flex-1 sm:flex-none">Funcionario<select class="' + INPUT + ' sm:w-72" name="empleado" data-no-chips><option value="">Toda la empresa</option></select></label>' : "") +
      '<button type="submit" class="' + PRIMARY + '">' + icon("filter_alt", 15) + "Filtrar</button>" +
      (team ? '<button type="button" class="' + GHOST + '" data-bv-refresh title="Volver a consultar Reportes (las cifras se guardan unos minutos)">' + icon("refresh", 15) + "Actualizar</button>" : "") +
      '<p class="text-[11px] text-secondary basis-full" data-bv-note>' + esc(options.note || "Las mismas cifras del Reporte funcionario de Reportes.") + "</p></form>" +
      '<div data-bv-result></div><div data-bv-detail hidden></div>';
    var form = root.querySelector("[data-bv-form]");
    var result = root.querySelector("[data-bv-result]");
    var detailBox = root.querySelector("[data-bv-detail]");
    var detailView = null;

    function drawDetail() {
      detailBox.innerHTML = detailHtml(detailView.data, detailView, team ? scopeLabel() : "");
    }

    function showDetail(show) {
      detailBox.hidden = !show;
      form.classList.toggle("hidden", show);
      result.hidden = show;
      if (!show) { detailBox.innerHTML = ""; detailView = null; }
      (show ? detailBox : root).scrollIntoView({ block: "start", behavior: "smooth" });
    }

    function openDetail(type, money) {
      var loader = window.SCMLoader;
      var fields = { tipo: type, tipo_valor: money ? "valor" : "cantidad", year: state.year, month: state.month };
      if (team) fields.empleado = state.employee;
      if (loader) loader.show({ title: "Consultando el detalle", detail: "Reportes está buscando los registros de «" + type + "»." });
      return post(options.detailAction, fields).then(function (data) {
        if (loader) loader.hide();
        // Si el mes de corte no tiene registros, abre en lo acumulado.
        var inMonth = (data.records || []).some(function (r) { return r.month === data.month; });
        detailView = { data: data, period: inMonth || !(data.records || []).length ? "mes" : "acumulado", dim: "", term: "" };
        drawDetail();
        showDetail(true);
      }).catch(function (error) {
        if (loader) loader.hide();
        // El error se muestra en el mismo panel: en Mi gestión la vista ya está dentro de una ventana.
        detailView = { data: { name: type, is_money: money, month: state.month, available: false, message: error.message || "No se pudo cargar el detalle." }, period: "mes", dim: "", term: "" };
        drawDetail();
        showDetail(true);
      });
    }

    detailBox.addEventListener("click", function (event) {
      if (!detailView) return;
      if (event.target.closest("[data-bv-detail-back]")) { showDetail(false); return; }
      var period = event.target.closest("[data-bv-detail-period]");
      var dim = event.target.closest("[data-bv-detail-dim]");
      if (period) detailView.period = period.getAttribute("data-bv-detail-period");
      else if (dim) detailView.dim = dim.getAttribute("data-bv-detail-dim");
      else return;
      drawDetail();
    });
    detailBox.addEventListener("input", function (event) {
      if (!detailView || !event.target.matches("[data-bv-detail-search]")) return;
      detailView.term = event.target.value;
      var position = event.target.selectionStart;
      drawDetail();
      var input = detailBox.querySelector("[data-bv-detail-search]");
      if (input) { input.focus(); input.setSelectionRange(position, position); }
    });

    function fillSelects() {
      var years = [];
      for (var y = state.lastYear || state.maxYear; y >= state.maxYear - 3; y--) years.push(y);
      form.year.innerHTML = years.map(function (y) { return '<option value="' + y + '"' + (y === state.year ? " selected" : "") + ">" + y + "</option>"; }).join("");
      var last = state.year === state.maxYear ? state.maxMonth : 12;
      if (state.month > last) state.month = last;
      form.month.innerHTML = MONTHS.slice(0, last).map(function (label, index) { return '<option value="' + (index + 1) + '"' + (index + 1 === state.month ? " selected" : "") + ">" + label + "</option>"; }).join("");
      if (team) {
        form.empleado.innerHTML = '<option value="">Toda la empresa</option>' + state.employees.map(function (e) {
          return '<option value="' + esc(e.id) + '"' + (String(e.id) === String(state.employee) ? " selected" : "") + ">" + esc(e.nombre) + (String(e.id) === String(state.me) ? " (tú)" : "") + "</option>";
        }).join("");
      }
    }

    function scopeLabel() {
      if (!team) return "";
      if (!state.employee) return "Toda la empresa";
      var found = state.employees.filter(function (e) { return String(e.id) === String(state.employee); })[0];
      return found ? found.nombre : "Funcionario " + state.employee;
    }

    // Áreas con metas, en el orden en que llegan (el de Reportes).
    function areaNames() {
      var names = [];
      (state.data.activities || []).forEach(function (a) {
        (a.areas || []).forEach(function (x) { if (names.indexOf(x.name) === -1) names.push(x.name); });
      });
      return names;
    }

    // Filas a mostrar: una actividad con metas en varias áreas (Captaciones en Arrendamientos y Ventas) sale una vez
    // en cada área, con su meta y su ejecución (by_area), y otra vez junta en «Arrendamientos y Ventas · juntas».
    function rows(source) {
      var names = areaNames();
      var list = [];
      ((source || state.data).activities || []).forEach(function (a) {
        var parts = a.by_area || [];
        if (parts.length < 2) { list.push({ rank: names.indexOf(a.area), item: a }); return; }
        parts.forEach(function (x) {
          list.push({ rank: names.indexOf(x.name), item: {
            name: a.name, area: x.name, areas: [{ name: x.name, target: x.year && x.year.target }], part: true, separated: !!x.separated,
            is_money: a.is_money, stock: a.stock, available: a.available, month: x.month, accumulated: x.accumulated, year: x.year, months: x.months, targets: x.targets,
          } });
        });
        var joined = {};
        Object.keys(a).forEach(function (k) { joined[k] = a[k]; });
        joined.area = a.area + " · juntas";
        list.push({ rank: 100, item: joined });
      });
      // Por área, conservando el orden del servidor dentro de cada una.
      return list.map(function (e, i) { e.i = i; return e; }).sort(function (x, y) { return (x.rank < 0 ? 99 : x.rank) - (y.rank < 0 ? 99 : y.rank) || x.i - y.i; }).map(function (e) { return e.item; });
    }

    // Fila de un área: la de una sola área o la parte de esa área (nunca la de juntas).
    function inArea(row, area) {
      var joined = !row.part && (row.by_area || []).length > 1;
      return !joined && (row.areas || []).some(function (x) { return x.name === area; });
    }

    // Los datos con el filtro de área: las filas de esa área (sin las juntas); los indicadores son de todas.
    function view() {
      var all = state.data;
      if (state.area && areaNames().indexOf(state.area) === -1) state.area = "";
      var copy = {};
      Object.keys(all).forEach(function (k) { copy[k] = all[k]; });
      copy.activities = rows().filter(function (a) { return !state.area || inArea(a, state.area); });
      return copy;
    }

    function areaFilterHtml() {
      var names = areaNames();
      if (names.length < 2) return "";
      var pill = function (value, label, count) {
        var active = state.area === value;
        return '<button type="button" data-bv-area="' + esc(value) + '" aria-pressed="' + (active ? "true" : "false") + '" class="flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold transition-all cursor-pointer ' + (active ? "bg-inverse-surface text-on-secondary shadow-sm" : "bg-surface-container hover:bg-surface-container-high text-on-surface") + '">' + esc(label) + ' <span class="px-1.5 rounded-full text-[10px] ' + (active ? "bg-white/20" : "bg-surface-container-lowest") + '">' + number(count) + "</span></button>";
      };
      var all = rows();
      return '<div class="flex flex-wrap items-center gap-2 mb-3"><span class="text-[11px] font-semibold uppercase tracking-wider text-secondary mr-1">' + icon("workspaces", 15) + " Área</span>" + pill("", "Todas", (state.data.activities || []).length) + names.map(function (n) {
        return pill(n, n, all.filter(function (a) { return inArea(a, n); }).length);
      }).join("") + "</div>";
    }

    // Comparativa anual: los años anteriores se piden con la misma consulta (mismo mes de corte, área y funcionario) y
    // se guardan mientras no cambie el filtro.
    function compareKey(year) { return year + "|" + state.month + "|" + (team ? state.employee : ""); }

    function compareYears() {
      var list = [];
      for (var y = state.year - state.compareYears; y < state.year; y++) if (y >= 2020) list.push(y);
      return list;
    }

    function panelHtml() {
      if (state.tab !== "comparativa") return RENDER[state.tab](view());
      var missing = compareYears().filter(function (y) { return !state.compare[compareKey(y)]; });
      if (missing.length) { loadCompare(missing); return '<p class="text-sm text-secondary py-10 text-center">Consultando los años anteriores en Reportes…</p>'; }
      var years = compareYears().map(function (y) { var d = state.compare[compareKey(y)]; return { year: y, rows: areaFilter(rows(d)), indicators: d.indicators || [] }; });
      var current = view();
      years.push({ year: state.year, rows: current.activities, indicators: current.indicators || [] });
      return compareHtml(years, state.month, state.compareYears);
    }

    function areaFilter(list) { return list.filter(function (a) { return !state.area || inArea(a, state.area); }); }

    var comparing = null;
    function loadCompare(years) {
      if (comparing) return;
      var loader = window.SCMLoader;
      if (loader) loader.show({ title: "Consultando años anteriores", detail: "Reportes está calculando lo acumulado de " + years.join(", ") + " hasta " + MONTHS[state.month - 1].toLowerCase() + "." });
      comparing = Promise.all(years.map(function (y) {
        var fields = { year: y, month: state.month };
        if (team) fields.empleado = state.employee;
        return post(options.action, fields).then(function (data) { state.compare[compareKey(y)] = data; });
      })).then(function () {
        comparing = null;
        if (loader) loader.hide();
        var panel = result.querySelector("[data-bv-panel]");
        if (panel && state.tab === "comparativa") { panel.innerHTML = panelHtml(); applySearch(); }
      }).catch(function (error) {
        comparing = null;
        if (loader) loader.hide();
        var panel = result.querySelector("[data-bv-panel]");
        if (panel) panel.innerHTML = '<p class="text-sm text-error py-10 text-center">' + esc(error.message || "No se pudieron cargar los años anteriores.") + "</p>";
      });
    }

    function draw() {
      var data = view();
      var activities = state.area ? data.activities || [] : state.data.activities || [];
      if (!(state.data.activities || []).length && !(data.indicators || []).length) {
        result.innerHTML = emptyHtml("query_stats", team ? "Sin metas para " + scopeLabel().toLowerCase() + " en " + data.year : "No tienes presupuestos para " + data.year, "Cuando se asignen metas en Reportes aparecerán aquí con su ejecución.");
        return;
      }
      var monthPcts = activities.map(function (a) { return a.month && a.month.pct; }).filter(function (p) { return p !== null && p !== undefined; });
      var yearPcts = activities.map(function (a) { return a.year && a.year.pct; }).filter(function (p) { return p !== null && p !== undefined; });
      var accPcts = activities.map(function (a) { return a.accumulated && a.accumulated.pct; }).filter(function (p) { return p !== null && p !== undefined; });
      var met = monthPcts.filter(function (p) { return p >= 100; }).length;
      var monthName = MONTHS[data.month - 1].toLowerCase();
      var avgMonth = average(monthPcts);
      var avgAcc = average(accPcts);
      var avgYear = average(yearPcts);
      var cached = data.cached_at ? new Date(data.cached_at * 1000) : null;
      result.innerHTML = (team ? '<div class="flex flex-wrap items-center gap-2 mb-3"><span class="px-3 py-1 rounded-full text-xs font-semibold bg-primary-container text-on-surface">' + icon(state.employee ? "person" : "apartment", 15) + " " + esc(scopeLabel()) + "</span>" +
        (cached ? '<span class="text-[11px] text-secondary">Consultado en Reportes a las ' + esc(cached.toLocaleTimeString("es-CO", { hour: "2-digit", minute: "2-digit" })) + "</span>" : "") + "</div>" : "") +
        '<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">' +
        stat("flag", "Actividades con meta", activities.length) +
        stat("task_alt", "Cumplidas en " + monthName, met + " de " + monthPcts.length) +
        stat("calendar_month", "Cumplimiento del mes", avgMonth === null ? "—" : pctText(avgMonth), "Acumulado: " + (avgAcc === null ? "—" : pctText(avgAcc))) +
        stat("trending_up", "Avance del año", avgYear === null ? "—" : pctText(avgYear), "Promedio de las actividades") +
        "</div>" +
        '<div class="flex flex-wrap items-center gap-2 mb-3" role="tablist">' + TABS.map(function (t) {
          return '<button type="button" role="tab" data-bv-tab="' + t.key + '" aria-selected="' + (t.key === state.tab ? "true" : "false") + '" title="' + esc(t.hint) + '" class="flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold transition-all cursor-pointer bg-surface-container hover:bg-surface-container-high text-on-surface aria-selected:bg-inverse-surface aria-selected:text-on-secondary aria-selected:shadow-sm">' + icon(t.icon, 15) + esc(t.label) + "</button>";
        }).join("") +
        '<input type="search" class="' + INPUT + ' sm:max-w-[240px] sm:ml-auto" placeholder="Buscar actividad…" aria-label="Buscar actividad" data-bv-search value="' + esc(state.term) + '"></div>' +
        areaFilterHtml() +
        '<div role="tabpanel" data-bv-panel>' + panelHtml() + "</div>" +
        '<p class="text-xs text-secondary text-center py-6" data-bv-empty hidden>Ninguna actividad coincide con la búsqueda.</p>';
      applySearch();
    }

    function applySearch() {
      var term = fold(state.term);
      var shown = 0;
      result.querySelectorAll("[data-bv-item]").forEach(function (item) {
        var ok = !term || (item.getAttribute("data-bv-text") || "").indexOf(term) !== -1;
        item.hidden = !ok;
        if (ok) shown++;
      });
      var empty = result.querySelector("[data-bv-empty]");
      if (empty) empty.hidden = shown > 0;
    }

    function load(refresh) {
      var loader = window.SCMLoader;
      var fields = { year: state.year, month: state.month };
      if (team) { fields.empleado = state.employee; if (refresh) fields.refresh = "1"; }
      var waiting = team && !state.employee ? "Reportes está calculando la ejecución de toda la empresa por actividad. La primera vez puede tardar hasta un minuto." : "Reportes está calculando las metas y la ejecución. Puede tardar unos segundos.";
      result.innerHTML = '<p class="text-sm text-secondary py-10 text-center">Consultando Reportes…</p>';
      if (loader) loader.show({ title: "Consultando presupuestos", detail: waiting });
      return post(options.action, fields).then(function (data) {
        if (loader) loader.hide();
        state.maxYear = data.current_year || state.maxYear;
        state.maxMonth = data.current_month || state.maxMonth;
        state.lastYear = data.last_year || state.maxYear;
        state.year = data.year;
        state.month = data.month;
        if (team) {
          state.employees = data.employees || [];
          state.me = data.me || "";
          state.employee = data.empleado || "";
        }
        state.data = data;
        fillSelects();
        draw();
      }).catch(function (error) {
        if (loader) loader.hide();
        result.innerHTML = '<p class="text-sm text-error py-10 text-center">' + esc(error.message || "No se pudo cargar la información.") + "</p>";
      });
    }

    form.year.addEventListener("change", function () { state.year = Number(form.year.value); fillSelects(); });
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      state.year = Number(form.year.value);
      state.month = Number(form.month.value);
      if (team) state.employee = form.empleado.value;
      load(false);
    });
    var refresh = root.querySelector("[data-bv-refresh]");
    if (refresh) refresh.addEventListener("click", function () {
      state.year = Number(form.year.value);
      state.month = Number(form.month.value);
      state.employee = form.empleado.value;
      state.compare = {};
      load(true);
    });
    result.addEventListener("click", function (event) {
      var opener = event.target.closest("[data-bv-detail-open]");
      if (opener && options.detailAction) {
        openDetail(opener.getAttribute("data-type"), opener.getAttribute("data-money") === "1");
        return;
      }
      var cmp = event.target.closest("[data-bv-cmp-years]");
      if (cmp && state.data) {
        state.compareYears = Number(cmp.getAttribute("data-bv-cmp-years")) || 2;
        result.querySelector("[data-bv-panel]").innerHTML = panelHtml();
        applySearch();
        return;
      }
      var areaPill = event.target.closest("[data-bv-area]");
      if (areaPill && state.data) {
        state.area = areaPill.getAttribute("data-bv-area");
        draw();
        return;
      }
      var tab = event.target.closest("[data-bv-tab]");
      if (!tab || !state.data) return;
      state.tab = tab.getAttribute("data-bv-tab");
      result.querySelectorAll("[data-bv-tab]").forEach(function (button) { button.setAttribute("aria-selected", button === tab ? "true" : "false"); });
      result.querySelector("[data-bv-panel]").innerHTML = panelHtml();
      applySearch();
    });
    result.addEventListener("input", function (event) {
      if (!event.target.matches("[data-bv-search]")) return;
      state.term = event.target.value;
      applySearch();
    });
    fillSelects();
    return load(false);
  }

  window.SCMBudgetViews = { mount: mount };

  // Reportes › Presupuesto y resultado (CommercialDashboardView::renderReportsPage).
  // La pestaña puede llegar después, cuando el menú carga su contenido sin recargar la página (como commercial-reports.js):
  // se vigila el panel y cada sección se monta una sola vez.
  function scan() {
    app.querySelectorAll("[data-commercial-budget-results]").forEach(function (section) {
      var content = section.querySelector("[data-report-content]");
      if (!content || section.hasAttribute("data-bv-mounted")) return;
      section.setAttribute("data-bv-mounted", "1");
      mount(content, { action: "commercial_budget_results", detailAction: "commercial_budget_results_detail", team: true, tab: "anual", note: "Toda la empresa suma las metas de todos los funcionarios y toma la ejecución general de cada actividad, como «Toda la empresa» en Reportes." });
    });
  }

  new MutationObserver(scan).observe(app, { childList: true, subtree: true });
  scan();
})();
