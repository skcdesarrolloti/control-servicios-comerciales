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
    { key: "anual", label: "Ejecución anual", icon: "bar_chart", hint: "El mes, lo acumulado del año y el año completo por actividad" },
    { key: "mensual", label: "Ejecución mensual", icon: "calendar_view_month", hint: "Ejecutado y meta de cada actividad mes a mes" },
    { key: "presupuesto", label: "Presupuesto", icon: "request_quote", hint: "Las metas asignadas para cada mes del año" },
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
    var text = Math.round(Number(value || 0)).toLocaleString("es-CO");
    return money ? "$" + text : text;
  }

  // Tarjetas y celdas angostas: los valores en pesos en millones ($144 M); el completo va en el tooltip.
  function short(value, money) {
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

  function name(activity) {
    return '<span class="font-semibold text-on-surface">' + esc(activity.name) + "</span>" +
      (activity.stock ? " " + badge("Inventario", "muted") : "") + (activity.is_money ? " " + badge("Valor", "code") : "") +
      (activity.available === false ? '<span class="block text-[10px] text-error">Reportes no entregó toda la ejecución</span>' : "");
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

  function summaryHtml(data) {
    var month = data.month;
    return indicatorsHtml(data) + (data.activities.length ? '<p class="text-[11px] font-semibold uppercase tracking-wider text-secondary mb-2">Metas de ' + esc(MONTHS[month - 1].toLowerCase()) + "</p>" : "") +
      '<div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3">' + data.activities.map(function (a) {
      var money = !!a.is_money;
      var mediums = a.by_medium;
      return '<article class="' + CARD + ' p-5" data-bv-item data-bv-text="' + esc(fold(a.name)) + '"><div class="flex items-start justify-between gap-3 mb-3"><h4 class="text-sm font-bold text-on-surface">' + esc(a.name) + '</h4><div class="flex gap-1">' + (a.stock ? badge("Inventario", "muted") : "") + (money ? badge("Valor", "code") : badge("Cantidad", "muted")) + "</div></div>" +
        (a.available === false ? '<p class="text-[11px] text-error mb-2">Reportes no entregó toda la ejecución; las cifras pueden estar incompletas.</p>' : "") +
        figureHtml(MONTHS[month - 1], a.month || {}, money) +
        (mediums && mediums.length ? '<div class="mt-3"><p class="text-[11px] font-semibold uppercase tracking-wider text-secondary mb-1.5">Por medio en ' + MONTHS[month - 1].toLowerCase() + '</p><div class="flex flex-wrap gap-1.5">' + mediums.map(function (m) {
          return '<span class="px-2 py-0.5 rounded-full text-[11px] bg-surface-container text-on-surface">' + esc(m.name) + " <strong>" + Number(m.total).toLocaleString("es-CO") + "</strong></span>";
        }).join("") + "</div></div>" : "") + "</article>";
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
      '<th colspan="3" class="' + TH + ' text-center border-l border-surface-container">' + esc(month) + '</th><th colspan="3" class="' + TH + ' text-center border-l border-surface-container">Acumulado ene–' + esc(SHORT[data.month - 1].toLowerCase()) + '</th><th colspan="3" class="' + TH + ' text-center border-l border-surface-container">Año completo ' + esc(data.year) + "</th></tr><tr>" +
      ["Meta", "Ejecutado", "%", "Meta", "Ejecutado", "%", "Meta", "Ejecutado", "Avance"].map(function (label, index) {
        return '<th class="' + TH + " text-right" + (index % 3 === 0 ? " border-l border-surface-container" : "") + '">' + label + "</th>";
      }).join("") + "</tr></thead>";
    var rows = data.activities.map(function (a) {
      var money = !!a.is_money;
      return '<tr data-bv-item data-bv-text="' + esc(fold(a.name)) + '" class="hover:bg-surface-container-low/60"><td class="py-2 px-3 sticky left-0 bg-surface-container-lowest min-w-[200px]">' + name(a) + "</td>" +
        cells(a.month, money, false) + cells(a.accumulated, money, false) + cells(a.year, money, true) + "</tr>";
    }).join("");
    var indicators = data.indicators || [];
    if (indicators.length) {
      rows += sectionRow("Indicadores de cumplimiento", 10) + indicators.map(function (i) {
        var month = indicatorFigures({ total: i.total, done: i.done, pct: i.pct });
        var acc = indicatorFigures(i.accumulated);
        return '<tr data-bv-item data-bv-text="' + esc(fold(i.name)) + '" class="hover:bg-surface-container-low/60"><td class="py-2 px-3 sticky left-0 bg-surface-container-lowest min-w-[200px]">' + indicatorName(i) + "</td>" +
          cells(month, false, false) + cells(acc, false, false) + cells(acc, false, true) + "</tr>";
      }).join("");
    }
    return '<div class="' + CARD + ' overflow-x-auto"><table class="w-full text-xs text-on-surface">' + head + '<tbody class="divide-y divide-surface-container">' + rows + "</tbody></table></div>" +
      '<p class="text-[11px] text-secondary mt-2">Acumulado: de enero al mes de corte. Año completo: la meta de los 12 meses frente a lo ejecutado hasta ' + esc(month.toLowerCase()) + ". En las actividades de inventario (oferta) se toma el valor al cierre del mes, no la suma." +
      (indicators.length ? " En los indicadores de cumplimiento la meta es el total al cierre de cada mes (se busca el 100 %) y lo ejecutado, lo que cumple; el acumulado y el año suman los cierres de enero al mes de corte." : "") + "</p>";
  }

  // --- Ejecución mensual: mes a mes por actividad -------------------------------------------------------------------
  function monthlyHtml(data) {
    var head = '<thead class="bg-surface-container-low text-[11px] text-secondary uppercase tracking-wider"><tr><th class="' + TH + ' text-left sticky left-0 bg-surface-container-low">Actividad</th>' +
      SHORT.map(function (label, index) { return '<th class="' + TH + " text-center" + (index + 1 === data.month ? " text-primary" : "") + '">' + label + "</th>"; }).join("") +
      '<th class="' + TH + ' text-center border-l border-surface-container">' + (data.month < 12 ? "A " + SHORT[data.month - 1].toLowerCase() : "Total") + "</th></tr></thead>";
    var rows = data.activities.map(function (a) {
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
    }).join("");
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
    var rows = data.activities.map(function (a) {
      var money = !!a.is_money;
      var targets = a.targets || {};
      var tds = "";
      for (var m = 1; m <= 12; m++) {
        var value = Number(targets[m] || 0);
        tds += '<td class="py-2 px-3 text-right whitespace-nowrap' + (m === data.month ? " bg-primary/5 font-semibold" : "") + (value ? "" : " text-secondary") + '"' + (value && money ? ' title="' + esc(number(value, money)) + '"' : "") + ">" + (value ? short(value, money) : "—") + "</td>";
      }
      return '<tr data-bv-item data-bv-text="' + esc(fold(a.name)) + '"><td class="py-2 px-3 sticky left-0 bg-surface-container-lowest min-w-[200px]">' + name(a) + "</td>" + tds +
        '<td class="py-2 px-3 text-right whitespace-nowrap font-bold border-l border-surface-container">' + number(a.year && a.year.target, money) + "</td></tr>";
    }).join("");
    return '<div class="' + CARD + ' overflow-x-auto"><table class="w-full text-xs text-on-surface">' + head + '<tbody class="divide-y divide-surface-container">' + rows + "</tbody></table></div>" +
      '<p class="text-[11px] text-secondary mt-2">Metas cargadas en Reportes para ' + esc(data.year) + ". En las de inventario (oferta), el año es la meta del último mes.</p>";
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
      employee: "", employees: [], me: "", tab: options.tab || "resumen", data: null, term: "",
    };
    var team = !!options.team;
    root.innerHTML = '<form class="' + CARD + ' p-4 flex flex-wrap items-end gap-3 mb-4" data-bv-form>' +
      '<label class="flex flex-col gap-1 text-[11px] font-semibold text-secondary">Año<select class="' + INPUT + ' w-28" name="year"></select></label>' +
      '<label class="flex flex-col gap-1 text-[11px] font-semibold text-secondary">Mes de corte<select class="' + INPUT + ' w-40" name="month"></select></label>' +
      (team ? '<label class="flex flex-col gap-1 text-[11px] font-semibold text-secondary min-w-[240px] flex-1 sm:flex-none">Funcionario<select class="' + INPUT + ' sm:w-72" name="empleado" data-no-chips><option value="">Toda la empresa</option></select></label>' : "") +
      '<button type="submit" class="' + PRIMARY + '">' + icon("filter_alt", 15) + "Filtrar</button>" +
      (team ? '<button type="button" class="' + GHOST + '" data-bv-refresh title="Volver a consultar Reportes (las cifras se guardan unos minutos)">' + icon("refresh", 15) + "Actualizar</button>" : "") +
      '<p class="text-[11px] text-secondary basis-full" data-bv-note>' + esc(options.note || "Las mismas cifras del Reporte funcionario de Reportes.") + "</p></form>" +
      '<div data-bv-result></div>';
    var form = root.querySelector("[data-bv-form]");
    var result = root.querySelector("[data-bv-result]");

    function fillSelects() {
      var years = [];
      for (var y = state.maxYear; y >= state.maxYear - 3; y--) years.push(y);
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

    function draw() {
      var data = state.data;
      var activities = data.activities || [];
      if (!activities.length && !(data.indicators || []).length) {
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
        '<div role="tabpanel" data-bv-panel>' + RENDER[state.tab](data) + "</div>" +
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
      load(true);
    });
    result.addEventListener("click", function (event) {
      var tab = event.target.closest("[data-bv-tab]");
      if (!tab || !state.data) return;
      state.tab = tab.getAttribute("data-bv-tab");
      result.querySelectorAll("[data-bv-tab]").forEach(function (button) { button.setAttribute("aria-selected", button === tab ? "true" : "false"); });
      result.querySelector("[data-bv-panel]").innerHTML = RENDER[state.tab](state.data);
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
  app.querySelectorAll("[data-commercial-budget-results]").forEach(function (section) {
    var content = section.querySelector("[data-report-content]");
    if (content) mount(content, { action: "commercial_budget_results", team: true, tab: "anual", note: "Toda la empresa suma las metas de todos los funcionarios y toma la ejecución general de cada actividad, como «Toda la empresa» en Reportes." });
  });
})();
