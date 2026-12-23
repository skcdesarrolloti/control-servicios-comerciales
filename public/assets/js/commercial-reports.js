/*
 * Reportes comerciales: Mis reportes, Consolidado y Cuentas de cobro. Mismo flujo que Reportes administrativos del panel
 * inmobiliario (control-servicios-inmobiliarios/public/assets/js/admin-administrative-reports.js).
 * Mis reportes de avisos y Reportes de avisos: flujo del plugin reportes-avisos (assets/js y shortcodes reporte_empleado
 * y reporte_admin): exportar a Excel marca exportados; pagar pide quién autoriza y entrega el Excel del pago.
 * Informes: Videos en YouTube y Motivos de cierre y desistimiento (CommercialReasonsReport).
 */
(function () {
  "use strict";

  var app = document.getElementById("scm-app");
  if (!app) return;
  var core = window.SCMAdminCore || {};
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}") || {}; } catch (error) { runtime = {}; }

  // Mismo diseño que las vistas de Inmuebles (CommercialDashboardView::renderPropertiesPage): tarjetas, píldoras y tokens del panel.
  var CARD = "bg-surface-container-lowest rounded-2xl border border-surface-container shadow-xs";
  var INPUT = "w-full px-3 py-2 rounded-xl border border-outline-variant/40 bg-surface-container-low text-on-surface text-xs focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary transition-all";
  var PRIMARY = "inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold shadow-xs transition-all cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed";
  var GHOST = "inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-surface-container-low hover:bg-surface-container text-on-surface text-[11px] font-semibold border border-outline-variant/30 transition-all cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed";
  var CHECK = "w-4 h-4 rounded border-outline-variant accent-[#1E3C76] cursor-pointer";
  var LABELS = {
    no_exportados: "Sin exportar", en_cobro: "En cobro", pagados: "Pagados", cuentas: "Mis cuentas de cobro",
    sin_exportar: "Sin exportar", no_pagados: "Pendientes de pago", exportados: "En cobro", cuentas_avisos: "Cuentas de cobro",
    arriendos: "Arriendos por cobrar", por_cobrar: "Por cobrar", cobrados: "Cobrados", ya_pagados: "Ya pagados",
  };
  var STATE_ICONS = {
    no_exportados: "pending_actions", en_cobro: "hourglass_top", pagados: "paid", cuentas: "request_quote",
    sin_exportar: "pending_actions", no_pagados: "hourglass_top", exportados: "hourglass_top", cuentas_avisos: "request_quote",
    arriendos: "key", por_cobrar: "key", cobrados: "receipt_long", ya_pagados: "verified",
  };

  // Clases escritas completas para que Tailwind las incluya al compilar.
  var ICON_SIZES = { 15: "text-[15px]", 16: "text-[16px]", 17: "text-[17px]", 18: "text-[18px]", 20: "text-[20px]", 22: "text-[22px]", 32: "text-[32px]" };
  function icon(name, size) {
    return '<span class="material-symbols-outlined ' + (ICON_SIZES[size] || ICON_SIZES[16]) + '" aria-hidden="true">' + name + "</span>";
  }

  function esc(value) {
    return typeof core.escHtml === "function" ? core.escHtml(value) : String(value == null ? "" : value).replace(/[&<>"']/g, function (ch) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[ch];
    });
  }

  function notify(type, message) {
    if (typeof core.scmNotify === "function") core.scmNotify(type, message);
    else window.alert(message);
  }

  function money(value) {
    return "$" + Number(value || 0).toLocaleString("es-CO");
  }

  function date(ts) {
    return Number(ts) > 0 ? new Date(Number(ts) * 1000).toLocaleDateString("es-CO") : "";
  }

  function body(action, fields) {
    var form = new FormData();
    form.set("action", action);
    form.set("nonce", runtime.nonce || "");
    Object.keys(fields || {}).forEach(function (key) { form.set(key, fields[key]); });
    return form;
  }

  function post(action, fields) {
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body(action, fields), credentials: "same-origin" })
      .then(function (response) { return response.json(); })
      .then(function (json) {
        if (!json || !json.success) throw new Error((json && json.data && json.data.message) || "No se pudo completar la solicitud.");
        return json.data || {};
      });
  }

  // PDF y Excel de una cuenta de cobro: se generan una vez por cuenta y se guardan en memoria, para verlos, descargarlos
  // o compartirlos sin volver a pedirlos al servidor.
  var accountFiles = {};
  function accountFile(action, id, fallbackName) {
    var key = action + ":" + id;
    if (accountFiles[key]) return Promise.resolve(accountFiles[key]);
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body(action, { id: id }), credentials: "same-origin" }).then(function (response) {
      if (/json/.test(response.headers.get("Content-Type") || "")) {
        return response.json().then(function (json) { throw new Error((json && json.data && json.data.message) || "No se pudo generar el archivo."); });
      }
      if (!response.ok) throw new Error("No se pudo generar el archivo.");
      var match = /filename="([^"]+)"/.exec(response.headers.get("Content-Disposition") || "");
      return response.blob().then(function (blob) {
        var pdf = /\.pdf$/i.test(match ? match[1] : fallbackName);
        accountFiles[key] = { blob: new Blob([blob], { type: pdf ? "application/pdf" : "application/vnd.ms-excel" }), name: match ? match[1] : fallbackName, pdf: pdf };
        return accountFiles[key];
      });
    });
  }

  function saveFile(file) {
    var link = document.createElement("a");
    link.href = URL.createObjectURL(file.blob);
    link.download = file.name;
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.setTimeout(function () { URL.revokeObjectURL(link.href); }, 4000);
  }

  // Compartir el archivo (WhatsApp, correo…) con el menú del teléfono o del navegador, si lo permite.
  function shareable(file) {
    if (!navigator.share || !navigator.canShare || typeof File !== "function") return null;
    var shared = new File([file.blob], file.name, { type: file.blob.type });
    return navigator.canShare({ files: [shared] }) ? shared : null;
  }

  function shareFile(file) {
    var shared = shareable(file);
    if (!shared) { saveFile(file); return; }
    navigator.share({ files: [shared], title: file.name }).catch(function (error) {
      if (error && error.name !== "AbortError") notify("error", "No se pudo compartir; se descargará el archivo.");
      if (error && error.name !== "AbortError") saveFile(file);
    });
  }

  function loading(pdf, detail) {
    var loader = window.SCMLoader;
    if (loader) loader.show({ icon: pdf ? "pdf" : undefined, title: pdf ? "Generando PDF" : "Generando Excel", detail: detail || "Preparando la cuenta de cobro." });
    return loader;
  }

  // Ver el PDF o el Excel dentro del panel antes de decidir si descargarlo o compartirlo.
  function previewAccountFile(action, id, fallbackName) {
    var pdf = /\.pdf$/.test(fallbackName);
    var loader = loading(pdf);
    accountFile(action, id, fallbackName).then(function (file) {
      return (file.pdf ? Promise.resolve("") : file.blob.text()).then(function (text) {
        if (loader) loader.hide();
        var url = file.pdf ? URL.createObjectURL(file.blob) : "";
        var frame = file.pdf
          ? '<iframe src="' + url + '#view=FitH" title="' + esc(file.name) + '" class="w-full h-[70vh] rounded-xl border border-surface-container bg-surface-container-low"></iframe>'
          : '<iframe sandbox="" srcdoc="' + esc(text.replace(/^﻿/, "")) + '" title="' + esc(file.name) + '" class="w-full h-[60vh] rounded-xl border border-surface-container bg-white"></iframe>';
        var canShare = !!shareable(file);
        return window.Swal.fire({
          title: file.name,
          width: 980,
          html: '<div class="text-left space-y-2">' + frame + (file.pdf ? '<p class="text-xs text-secondary">Si tu navegador no muestra el PDF aquí, descárgalo para verlo.</p>' : "") + "</div>",
          showCloseButton: true,
          showCancelButton: true,
          showDenyButton: canShare,
          confirmButtonText: "Descargar",
          denyButtonText: "Compartir",
          cancelButtonText: "Cerrar",
          customClass: { popup: "scm-calendar-swal-popup" },
          didClose: function () { if (url) URL.revokeObjectURL(url); },
        }).then(function (result) {
          if (result.isConfirmed) saveFile(file);
          else if (result.isDenied) shareFile(file);
        });
      });
    }).catch(function (error) {
      if (loader) loader.fail(error.message);
      else notify("error", error.message);
    });
  }

  // Descarga un archivo que el servidor genera al hacer la acción (exportar o pagar reportes de avisos).
  function postDownload(action, fields, fallbackName, detail) {
    var loader = window.SCMLoader;
    if (loader) loader.show({ title: "Generando Excel", detail: detail });
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body(action, fields), credentials: "same-origin" }).then(function (response) {
      if (/json/.test(response.headers.get("Content-Type") || "")) {
        return response.json().then(function (json) { throw new Error((json && json.data && json.data.message) || "No se pudo generar el archivo."); });
      }
      if (!response.ok) throw new Error("No se pudo generar el archivo.");
      var match = /filename="([^"]+)"/.exec(response.headers.get("Content-Disposition") || "");
      return response.blob().then(function (blob) {
        var link = document.createElement("a");
        link.href = URL.createObjectURL(blob);
        link.download = match ? match[1] : fallbackName;
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(function () { URL.revokeObjectURL(link.href); }, 2000);
        if (loader) loader.hide();
      });
    }).catch(function (error) {
      if (loader) loader.hide();
      throw error;
    });
  }

  function signRow(item, options) {
    return '<tr class="hover:bg-surface-container-low/60 transition-colors" data-report-row="' + item.id + '" data-valor="' + Number(item.valor) + '">' +
      (options.select ? td('<input type="checkbox" class="' + CHECK + '" data-report-check value="' + item.id + '" aria-label="Seleccionar reporte ' + item.id + '">') : "") +
      td('<span class="font-semibold text-primary">#' + item.id + "</span>") + td(esc(date(item.fecha))) +
      (options.employee ? td(esc(item.funcionario)) : "") +
      td(item.id_ticket ? "#" + esc(item.id_ticket) : DASH) + td(item.id_inmueble ? esc(item.id_inmueble) : DASH) +
      td('<strong class="font-semibold">' + money(item.valor) + "</strong>") +
      td('<span class="text-secondary">' + esc(item.observacion) + "</span>", "min-w-[220px]") +
      td(item.id_aviso ? '<button type="button" class="' + GHOST + '" data-sign-evidence="' + item.id + '">' + icon("photo_library", 15) + "Ver aviso</button>" : DASH) + "</tr>";
  }

  // Evidencia del aviso en una ventana del panel (antes abría la página vieja mi-cuenta/aviso en otra pestaña).
  function openSignEvidence(id) {
    post("commercial_sign_reports_evidence", { id: id }).then(function (data) {
      showSign("Aviso del reporte #" + data.reporte.id, data.aviso, "Este reporte no tiene el aviso guardado (reportes anteriores al panel).");
    }).catch(function (error) { notify("error", error.message); });
  }

  // La misma ventana desde la tarea: el botón «Ver aviso nuevo» y cada entrada del historial que dejó un aviso.
  document.addEventListener("click", function (event) {
    var target = event.target.closest && event.target.closest("[data-commercial-sign-view]");
    if (!target) return;
    event.preventDefault();
    post("commercial_task_sign_view", { ticket_pk: target.getAttribute("data-ticket-pk") || 0, id: target.getAttribute("data-commercial-sign-view") || 0 }).then(function (data) {
      showSign("Aviso " + (data.aviso.tipo || "").toLowerCase() + " #" + data.aviso.id, data.aviso, "");
    }).catch(function (error) { notify("error", error.message); });
  });

  // La misma ventana desde Avisos registrados y Mis avisos (CommercialSignRegistryView).
  document.addEventListener("click", function (event) {
    var target = event.target.closest && event.target.closest("[data-commercial-registry-sign]");
    if (!target) return;
    event.preventDefault();
    post("commercial_sign_registry_view", { id: target.getAttribute("data-commercial-registry-sign") || 0, portafolio: target.getAttribute("data-portafolio") || "" }).then(function (data) {
      showSign("Aviso " + (data.aviso.tipo || "").toLowerCase() + " #" + data.aviso.id, data.aviso, "");
    }).catch(function (error) { notify("error", error.message); });
  });

  function showSign(title, sign, emptyText) {
      var rows = sign ? [["Aviso", "#" + sign.id + " · " + sign.tipo], ["Fecha", date(sign.fecha)], ["Funcionario", sign.creador], ["Inmueble", sign.id_inmueble], ["Barrio", sign.barrio], ["Ruta", sign.ruta], ["Punto de referencia", sign.punto_referencia], ["Tipo y categoría", [sign.tipo_inmueble, sign.categoria].filter(Boolean).join(" · ")], ["¿Pegó aviso?", sign.pego_aviso + (sign.razon ? " · " + sign.razon : "")]] : [];
      window.Swal.fire({
        title: title,
        width: 860,
        showConfirmButton: false,
        showCloseButton: true,
        customClass: { popup: "scm-calendar-swal-popup" },
        html: sign ? '<div class="text-left space-y-4"><dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-2 text-sm">' + rows.filter(function (row) { return row[1]; }).map(function (row) {
          return '<div><dt class="text-[11px] font-semibold uppercase tracking-wider text-secondary">' + esc(row[0]) + '</dt><dd class="text-on-surface">' + esc(row[1]) + "</dd></div>";
        }).join("") + "</dl>" +
          (sign.fotos.length ? '<div class="grid grid-cols-2 sm:grid-cols-3 gap-3">' + sign.fotos.map(function (url, index) {
            return '<button type="button" class="block rounded-xl overflow-hidden border border-surface-container bg-surface-container-low cursor-zoom-in" data-sign-photo="' + esc(url) + '"><img class="w-full h-40 object-cover" src="' + esc(url) + '" alt="Evidencia ' + (index + 1) + '" loading="lazy"></button>';
          }).join("") + "</div>" : '<p class="text-sm text-secondary">El aviso no tiene fotos guardadas.</p>') +
          (sign.publico ? '<div class="flex flex-wrap gap-2"><a class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-primary text-white text-sm font-semibold" href="' + esc(sign.publico) + '" target="_blank" rel="noopener noreferrer">' + icon("open_in_new", 16) + 'Abrir página pública</a><button type="button" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-surface-container text-on-surface text-sm font-semibold" data-sign-copy="' + esc(sign.publico) + '">' + icon("link", 16) + "Copiar enlace</button></div>" : "") +
          (sign.mapa ? '<a class="inline-flex items-center gap-1.5 text-sm font-semibold text-primary underline" href="' + esc(sign.mapa) + '" target="_blank" rel="noopener noreferrer">' + icon("location_on", 16) + "Ver ubicación en Google Maps</a>" : "") + "</div>"
          : '<p class="text-sm text-secondary text-left">' + esc(emptyText) + "</p>",
        didOpen: function (popup) {
          popup.addEventListener("click", function (event) {
            var copy = event.target.closest("[data-sign-copy]");
            if (copy) {
              navigator.clipboard.writeText(copy.getAttribute("data-sign-copy")).then(function () { copy.lastChild.textContent = "Enlace copiado"; }, function () { window.prompt("Copia el enlace del aviso:", copy.getAttribute("data-sign-copy")); });
              return;
            }
            var photo = event.target.closest("[data-sign-photo]");
            if (!photo) return;
            var image = photo.querySelector("img"), open = image.classList.contains("h-40");
            image.classList.toggle("h-40", !open); image.classList.toggle("object-cover", !open); image.classList.toggle("object-contain", open);
            photo.classList.toggle("col-span-full", open);
          });
        },
      });
  }

  function confirmAction(title, text, confirmLabel) {
    return window.Swal.fire({ title: title, text: text, icon: "question", showCancelButton: true, confirmButtonText: confirmLabel, cancelButtonText: "Cancelar" }).then(function (result) { return result.isConfirmed; });
  }

  // Estados como "Mis inmuebles por estado": píldoras con su conteo.
  function statesHtml(states, counts, current) {
    return '<nav class="bg-surface-container-lowest p-space-sm rounded-2xl shadow-sm flex flex-wrap items-center gap-2" role="tablist" aria-label="Estado de los reportes">' + states.map(function (state) {
      var active = state === current;
      var count = counts && counts[state] !== undefined ? Number(counts[state]).toLocaleString("es-CO") : "";
      return '<button type="button" role="tab" aria-selected="' + active + '" data-report-state="' + state + '" class="flex items-center gap-2 px-space-md py-2 rounded-xl font-label-md text-label-md transition-all cursor-pointer ' + (active ? "bg-inverse-surface text-on-secondary shadow-sm" : "bg-surface-container hover:bg-surface-container-high text-on-surface") + '">' +
        icon(STATE_ICONS[state] || "label", 17) + "<span>" + LABELS[state] + "</span>" +
        (count !== "" ? '<span class="px-2 py-0.5 rounded-full text-label-sm ' + (active ? "bg-primary-container text-on-surface font-bold" : "bg-surface-container-lowest text-secondary") + '">' + count + "</span>" : "") + "</button>";
    }).join("") + "</nav>";
  }

  function metric(iconName, label, value, tone) {
    return '<div class="' + CARD + ' p-5 flex items-center gap-4"><div class="w-11 h-11 rounded-2xl flex items-center justify-center shrink-0 ' + (tone || "bg-primary/10 text-primary") + '">' + icon(iconName, 22) + '</div><div><span class="block text-xs font-medium text-secondary">' + label + '</span><strong class="block text-xl font-bold text-on-surface">' + value + "</strong></div></div>";
  }

  function summaryHtml(summary, noun) {
    return '<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">' + metric("receipt_long", noun || "Reportes", Number(summary.count || 0).toLocaleString("es-CO")) + metric("payments", "Total", money(summary.total), "bg-emerald-100 text-emerald-800") + "</div>";
  }

  function emptyHtml(message) {
    return '<div class="' + CARD + ' rounded-3xl p-12 text-center space-y-3"><div class="w-16 h-16 rounded-2xl bg-surface-container text-secondary flex items-center justify-center mx-auto">' + icon("receipt_long", 32) + '</div><h3 class="text-base font-bold text-on-surface">' + esc(message) + '</h3><p class="text-xs text-secondary max-w-md mx-auto">Cambia el estado o limpia los filtros para ver otros resultados.</p></div>';
  }

  function tableHtml(headers, rows, empty, noun) {
    if (!rows.length) return emptyHtml(empty);
    return '<div class="space-y-3">' + (noun ? '<div class="text-xs text-secondary font-medium px-1">Mostrando <strong>' + rows.length + "</strong> " + noun + "</div>" : "") +
      '<div class="' + CARD + ' overflow-hidden"><div class="overflow-x-auto"><table class="w-full text-xs text-left text-on-surface"><thead class="bg-surface-container-low"><tr class="text-[11px] uppercase tracking-wider text-secondary">' +
      headers.map(function (header) { return '<th class="py-3 px-4 font-semibold whitespace-nowrap">' + header + "</th>"; }).join("") + '</tr></thead><tbody class="divide-y divide-surface-container">' + rows.join("") + "</tbody></table></div></div></div>";
  }

  var LATE_BADGE = '<span class="ml-1.5 px-2 py-0.5 rounded-full bg-error-container text-on-error-container text-[11px] font-semibold whitespace-nowrap">Fuera de plazo</span>';
  var DASH = '<span class="text-secondary">—</span>';

  function deadlineLabel(day) {
    return new Date(day + "T12:00:00").toLocaleDateString("es-CO", { weekday: "long", day: "numeric", month: "long" });
  }

  function td(content, extra) {
    return '<td class="py-3 px-4 align-middle ' + (extra || "whitespace-nowrap") + '">' + content + "</td>";
  }

  function checkAll(kind) {
    return '<input type="checkbox" class="' + CHECK + '" data-check-all="' + kind + '" aria-label="Seleccionar todos">';
  }

  // La tarea abre en su ventana del panel (data-commercial-open-case) y el inmueble en su ficha (data-commercial-property-detail),
  // como en Llamadas; el servidor vuelve a validar el permiso al abrir.
  var LINK = "font-semibold text-primary hover:underline cursor-pointer";
  function taskCell(item, options) {
    if (!item.id_ticket) return DASH;
    return options.can_task ? '<button type="button" class="' + LINK + '" data-commercial-open-case="' + esc(item.id_ticket) + '" title="Abrir la tarea #' + esc(item.id_ticket) + '">#' + esc(item.id_ticket) + "</button>" : "#" + esc(item.id_ticket);
  }

  function propertyCell(item, options) {
    if (!item.id_inmueble) return DASH;
    var label = esc(item.id_inmueble) + (item.inmueble_de_tarea ? ' <span class="text-[10px] font-medium text-secondary">(de la tarea)</span>' : "");
    return options.can_property ? '<button type="button" class="' + LINK + '" data-commercial-property-detail="' + esc(item.id_inmueble) + '"' + (item.id_ticket ? ' data-ticket-pk="' + esc(item.id_ticket) + '"' : "") + ' title="Ver la ficha del inmueble ' + esc(item.id_inmueble) + '">' + label + "</button>" : label;
  }

  function reportRow(item, options) {
    return '<tr class="hover:bg-surface-container-low/60 transition-colors" data-report-row="' + item.id + '" data-valor="' + Number(item.valor) + '" data-late="' + (item.fuera_plazo ? 1 : 0) + '">' +
      (options.select ? td('<input type="checkbox" class="' + CHECK + '" data-report-check value="' + item.id + '" aria-label="Seleccionar reporte ' + item.id + '">') : "") +
      td('<span class="font-semibold text-primary">#' + item.id + "</span>") + td(esc(date(item.fecha)) + (item.fuera_plazo ? LATE_BADGE : "")) +
      td('<span class="px-2 py-0.5 rounded-full bg-surface-container text-on-surface text-[11px] font-semibold">' + esc(item.tipo) + "</span>") +
      (options.employee ? td(esc(item.funcionario)) : "") +
      td(taskCell(item, options)) + td(propertyCell(item, options)) +
      td(options.edit ? '<input class="' + INPUT.replace("w-full", "w-28") + ' text-right" inputmode="numeric" data-report-value value="' + Number(item.valor) + '" aria-label="Valor del reporte ' + item.id + '">' : '<strong class="font-semibold">' + money(item.valor) + "</strong>") +
      td('<span class="text-secondary">' + esc(item.observacion) + "</span>", "min-w-[220px]") + "</tr>";
  }

  // Filtros en tarjeta, como los de Inmuebles: Filtrar y Limpiar al final.
  function filtersHtml(fields) {
    return '<form data-report-filters class="' + CARD + ' p-5"><div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-8 gap-3 items-end">' + fields.map(function (field) {
      var control = field.options
        ? '<select class="' + INPUT + '" name="' + field.name + '"><option value="">Todos</option>' + field.options.map(function (option) { return '<option value="' + esc(option.id) + '">' + esc(option.nombre) + "</option>"; }).join("") + "</select>"
        : '<input class="' + INPUT + '" name="' + field.name + '" type="' + (field.type || "text") + '"' + (field.type === "date" ? "" : ' placeholder="' + field.label + '"') + ">";
      return '<label class="flex flex-col gap-1"><span class="text-[11px] font-semibold text-secondary">' + field.label + "</span>" + control + "</label>";
    }).join("") +
      '<div class="flex items-center gap-2"><button type="submit" class="flex-1 ' + PRIMARY + '">' + icon("filter_list") + "<span>Filtrar</span></button>" +
      '<button type="button" data-report-clear class="px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-secondary text-xs font-semibold transition-all cursor-pointer border border-outline-variant/30" title="Limpiar filtros" aria-label="Limpiar filtros">' + icon("restart_alt") + "</button></div></div></form>";
  }

  function actionBar(action, label, iconName, extra) {
    return '<div class="' + CARD + ' p-4 flex flex-wrap items-center justify-between gap-3"><span class="inline-flex items-center gap-2 text-xs text-secondary font-medium">' + icon("checklist", 18) + '<span data-report-selection>Sin selección</span></span>' +
      '<div class="flex flex-wrap items-center gap-2">' + (extra || "") + (action ? '<button type="button" class="' + PRIMARY + '" data-report-action="' + action + '" disabled>' + icon(iconName) + "<span>" + label + "</span></button>" : "") + "</div></div>";
  }

  // Eliminar va aparte del botón principal y en rojo: es una acción destructiva.
  var DANGER = "inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-error-container text-on-error-container hover:bg-error hover:text-white text-xs font-semibold transition-all cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed";
  function deleteButton() {
    return '<button type="button" class="' + DANGER + '" data-report-action="sign-delete" disabled>' + icon("delete") + "<span>Eliminar</span></button>";
  }

  function statusBadge(paid) {
    return paid ? '<span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[11px] font-semibold">Pagada</span>' : '<span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[11px] font-semibold">Pendiente</span>';
  }

  function accountRows(items, select, employee) {
    return items.map(function (account) {
      return '<tr class="hover:bg-surface-container-low/60 transition-colors">' + (select ? td(account.pagada ? "" : '<input type="checkbox" class="' + CHECK + '" data-account-check value="' + account.id + '" aria-label="Seleccionar cuenta ' + esc(account.numero) + '">') : "") +
        td('<span class="font-semibold text-primary">' + esc(account.numero) + "</span>") + td(esc(account.fecha)) + (employee ? td(esc(account.funcionario)) : "") + td(esc(account.fecha_inicio) + " a " + esc(account.fecha_fin)) + td(String(account.cantidad)) + td('<strong class="font-semibold">' + money(account.total) + "</strong>") +
        td(statusBadge(account.pagada) + (account.fuera_plazo ? LATE_BADGE : "")) +
        td('<div class="flex items-center gap-1.5"><button type="button" class="' + GHOST + '" data-account-open="' + account.id + '">' + icon("visibility", 15) + 'Ver</button><button type="button" class="' + GHOST + '" data-account-pdf="' + account.id + '" data-numero="' + esc(account.numero) + '">' + icon("picture_as_pdf", 15) + 'PDF</button><button type="button" class="' + GHOST + '" data-account-excel="' + account.id + '" data-numero="' + esc(account.numero) + '">' + icon("table_view", 15) + "Excel</button></div>") + "</tr>";
    });
  }

  // Comisión por primer arriendo (CommercialRentCommissionService): una fila por contrato.
  function rentRow(item, options) {
    var base = money(item.canon) + (item.administracion ? " + " + money(item.administracion) + " adm." : "");
    var action = "";
    if (options.charge) {
      action = item.motivo ? '<span class="text-[11px] text-error">' + esc(item.motivo) + "</span>" : '<button type="button" class="' + PRIMARY + '" data-rent-charge="' + item.contrato + '" data-valor="' + Number(item.valor) + '" data-inmueble="' + esc(item.id_inmueble) + '">' + icon("request_quote") + "<span>Cobrar</span></button>";
    } else if (options.mark && item.estado === "por_cobrar") {
      action = '<button type="button" class="' + GHOST + '" data-rent-mark="' + esc(item.id_inmueble) + '" title="La comisión de este inmueble ya se pagó: dejará de ofrecerse para cobrar">' + icon("verified", 15) + "Ya pagado</button>";
    } else if (item.motivo) {
      action = '<span class="text-[11px] text-secondary">' + esc(item.motivo) + "</span>";
    }
    return '<tr class="hover:bg-surface-container-low/60 transition-colors" data-rent-row="' + item.contrato + '">' +
      td(propertyCell(item, options) + (item.inmueble ? '<span class="block text-[11px] text-secondary">' + esc(item.inmueble) + "</span>" : "")) +
      td("#" + item.contrato) + td(esc(item.entregado)) + (options.employee ? td(esc(item.funcionario) || DASH) : "") +
      td(taskCell(item, options)) + td(esc(base)) + td('<strong class="font-semibold">' + money(item.valor) + "</strong>") +
      (options.employee && item.reporte ? td('<span class="font-semibold text-primary">#' + item.reporte + "</span>") : options.employee ? td(DASH) : "") +
      td(action, "min-w-[160px]") + "</tr>";
  }

  function pagerHtml(data) {
    if (!(data.pages > 1)) return "";
    return '<div class="flex items-center justify-end gap-2"><button type="button" class="' + GHOST + '" data-report-page="' + (data.page - 1) + '"' + (data.page <= 1 ? " disabled" : "") + ">" + icon("chevron_left", 15) + 'Anterior</button><span class="text-xs text-secondary font-medium px-2">Página ' + data.page + " de " + data.pages + '</span><button type="button" class="' + GHOST + '" data-report-page="' + (data.page + 1) + '"' + (data.page >= data.pages ? " disabled" : "") + ">Siguiente" + icon("chevron_right", 15) + "</button></div>";
  }

  var ACCOUNT_HEADERS = ["N° cuenta", "Fecha", "Período", "Reportes", "Total", "Estado", "Acciones"];

  function boot(root) {
    if (root.getAttribute("data-report-ready") === "1") return;
    root.setAttribute("data-report-ready", "1");
    var sub = root.getAttribute("data-sub");
    var content = root.querySelector("[data-report-content]");
    var state = { mis_reportes: "no_exportados", mis_reportes_avisos: "no_exportados", reportes_avisos: "no_pagados", comisiones_arriendo: "por_cobrar" }[sub] || "sin_exportar";
    var page = 1;
    var filters = {};
    // El aviso de cuenta de cobro creada (CommercialBillingNotifier, StaffPanelLink) llega con ?tab=…&rc_estado=…&rc_cuenta=ID:
    // abre ese estado y, al cargar, la cuenta. Solo la primera vez y si la dirección es de esta subpestaña.
    var openOnLoad = 0;
    var query = new URLSearchParams(window.location.search);
    if (query.get("tab") === sub) {
      if (sub === "reportes_avisos" && query.get("rc_estado") === "cuentas_avisos") state = "cuentas_avisos";
      openOnLoad = Number(query.get("rc_cuenta")) || 0;
    }

    function checked(selector) {
      return Array.prototype.slice.call(root.querySelectorAll(selector + ":checked"));
    }

    function setCount(total, noun) {
      var badge = root.querySelector("[data-report-count]");
      if (!badge) return;
      badge.textContent = Number(total || 0).toLocaleString("es-CO") + " " + noun;
      badge.hidden = false;
    }

    function refreshSelection() {
      var buttons = root.querySelectorAll("[data-report-action]");
      var label = root.querySelector("[data-report-selection]");
      if (!buttons.length || !label) return;
      var boxes = checked("[data-report-check], [data-account-check]");
      var total = boxes.reduce(function (sum, box) { var row = box.closest("[data-report-row]"); return sum + (row ? Number(row.getAttribute("data-valor")) : 0); }, 0);
      buttons.forEach(function (button) { button.disabled = !boxes.length; });
      label.textContent = boxes.length ? boxes.length + " seleccionado(s)" + (total ? " · " + money(total) : "") : "Sin selección";
    }

    var OWN_STATES = ["no_exportados", "en_cobro", "pagados", "cuentas", "arriendos"];

    function renderOwn(data) {
      if (state === "arriendos") {
        var rentTotal = data.arriendos.reduce(function (sum, item) { return sum + (item.motivo ? 0 : Number(item.valor)); }, 0);
        content.innerHTML = statesHtml(OWN_STATES, data.counts, state) +
          '<div class="flex items-start gap-3 p-4 rounded-2xl bg-tertiary-fixed/40 border border-tertiary-fixed text-sm text-on-surface">' + icon("key", 20) + "<p>Inmuebles que captaste y se arrendaron <strong>por primera vez</strong>. Te corresponde el <strong>" + Number(data.rent_percent) + " % del canon más la administración</strong>. Pulsa <strong>Cobrar</strong> y el reporte quedará en Sin exportar para tu próxima cuenta de cobro." + (rentTotal ? " Total por cobrar: <strong>" + money(rentTotal) + "</strong>." : "") + "</p></div>" +
          tableHtml(["Inmueble", "Contrato", "Entregado", "Tarea", "Canon", "Comisión", ""], data.arriendos.map(function (item) { return rentRow(item, { charge: true, can_task: data.can_task, can_property: data.can_property }); }), "No tienes arriendos por cobrar.", "arriendos");
        setCount(data.arriendos.length, "arriendos");
        return;
      }
      if (state === "cuentas") {
        content.innerHTML = statesHtml(OWN_STATES, data.counts, state) + tableHtml(ACCOUNT_HEADERS, accountRows(data.accounts, false, false), "Todavía no tienes cuentas de cobro.", "cuentas");
        setCount(data.accounts.length, "cuentas");
        return;
      }
      var canBill = state === "no_exportados";
      content.innerHTML = statesHtml(OWN_STATES, data.counts, state) + summaryHtml(data.summary) +
        filtersHtml([{ name: "consecutivo", label: "Consecutivo" }, { name: "tipo", label: "Tipo" }, { name: "ticket", label: "Tarea" }, { name: "inmueble", label: "Inmueble" }, { name: "desde", label: "Desde", type: "date" }, { name: "hasta", label: "Hasta", type: "date" }]) +
        (state === "no_exportados" ? '<div class="flex items-start gap-3 p-4 rounded-2xl bg-tertiary-fixed/40 border border-tertiary-fixed text-sm text-on-surface" data-report-deadline>' + icon("event", 20) + "<p>Envía tu cuenta a gerencia a más tardar el <strong>" + esc(deadlineLabel(data.deadline)) + "</strong>." + (data.items.some(function (item) { return item.fuera_plazo; }) ? ' <span class="text-error font-medium">Tienes reportes fuera de plazo: puedes cobrarlos, pero la cuenta quedará marcada.</span>' : "") + "</p></div>" : "") +
        (canBill && data.items.length ? actionBar("create", "Crear cuenta de cobro", "request_quote") : "") +
        tableHtml((canBill ? [checkAll("report")] : []).concat(["Consecutivo", "Fecha", "Tipo", "Tarea", "Inmueble", "Valor", "Observación"]), data.items.map(function (item) { return reportRow(item, { select: canBill, can_task: data.can_task, can_property: data.can_property }); }), "No hay reportes en este estado.", "reportes");
      setCount(data.summary.count, "reportes");
      restoreFilters();
    }

    function renderConsolidated(data) {
      var canPay = state === "no_pagados" && data.can_pay;
      var canEdit = state === "sin_exportar" && data.can_edit;
      content.innerHTML = statesHtml(["sin_exportar", "no_pagados", "pagados"], data.counts, state) + summaryHtml(data.summary) +
        filtersHtml([{ name: "consecutivo", label: "Consecutivo" }, { name: "funcionario", label: "Funcionario", options: data.employees }, { name: "tipo", label: "Tipo" }, { name: "ticket", label: "Tarea" }, { name: "inmueble", label: "Inmueble" }, { name: "desde", label: "Desde", type: "date" }, { name: "hasta", label: "Hasta", type: "date" }]) +
        (canPay && data.items.length ? actionBar("pay", "Marcar como pagados", "paid", payAllButton(data.summary)) : "") +
        tableHtml((canPay ? [checkAll("report")] : []).concat(["Consecutivo", "Fecha", "Tipo", "Funcionario", "Tarea", "Inmueble", "Valor", "Observación"]), data.items.map(function (item) { return reportRow(item, { select: canPay, edit: canEdit, employee: true, can_task: data.can_task, can_property: data.can_property }); }), "No hay reportes en este estado.", "reportes") +
        pagerHtml(data);
      setCount(data.summary.count, "reportes");
      restoreFilters();
    }

    // Todos los pendientes de pago con los filtros actuales, de todas las páginas (no solo los 40 visibles).
    function payAllButton(summary) {
      return '<button type="button" class="' + PRIMARY.replace("bg-primary text-white hover:bg-primary/90", "bg-inverse-surface text-on-secondary hover:bg-inverse-surface/90") + '" data-report-pay-all data-count="' + Number(summary.count || 0) + '" data-total="' + Number(summary.total || 0) + '">' + icon("done_all") + "<span>Marcar todos pagados (" + Number(summary.count || 0).toLocaleString("es-CO") + ")</span></button>";
    }

    function payAll(button) {
      var count = Number(button.getAttribute("data-count"));
      var hasFilters = Object.keys(filters).length > 0;
      window.Swal.fire({
        title: "Marcar todos como pagados",
        text: "Se marcarán como pagados los " + count.toLocaleString("es-CO") + " reporte(s) pendientes de pago" + (hasFilters ? " que cumplen los filtros" : "") + ", de todas las páginas, por " + money(button.getAttribute("data-total")) + ". No se puede deshacer.",
        icon: "warning", showCancelButton: true, confirmButtonText: "Marcar todos pagados", cancelButtonText: "Cancelar",
      }).then(function (result) {
        if (!result.isConfirmed) return null;
        button.disabled = true;
        return post("commercial_reports_pay_all", Object.assign({}, filters, { confirm: "1" })).then(function (data) {
          notify("success", data.message);
          page = 1;
          return load();
        });
      }).catch(function (error) { button.disabled = false; notify("error", error.message); });
    }

    function renderAccounts(data) {
      content.innerHTML = '<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">' + metric("hourglass_top", "Pendiente de pago", money(data.totals.pendiente), "bg-amber-100 text-amber-800") + metric("paid", "Pagado", money(data.totals.pagado), "bg-emerald-100 text-emerald-800") + "</div>" +
        filtersHtml([{ name: "numero", label: "N° cuenta" }, { name: "funcionario", label: "Funcionario" }, { name: "desde", label: "Desde", type: "date" }, { name: "hasta", label: "Hasta", type: "date" }, { name: "estado", label: "Estado", options: [{ id: "pendiente", nombre: "Pendiente" }, { id: "pagada", nombre: "Pagada" }] }]) +
        (data.can_pay && data.items.length ? actionBar("pay-accounts", "Marcar cuentas como pagadas", "paid") : "") +
        tableHtml((data.can_pay ? [checkAll("account")] : []).concat(["N° cuenta", "Fecha", "Funcionario", "Período", "Reportes", "Total", "Estado", "Acciones"]), accountRows(data.items, data.can_pay, true), "No hay cuentas de cobro comerciales.", "cuentas");
      setCount(data.items.length, "cuentas");
      restoreFilters();
    }

    // Mis reportes de avisos: con los que se van a cobrar se crea la cuenta de cobro (PDF y Excel), como en Mis reportes.
    var OWN_SIGN_STATES = ["no_exportados", "exportados", "pagados", "cuentas"];
    function renderOwnSigns(data) {
      if (state === "cuentas") {
        content.innerHTML = statesHtml(OWN_SIGN_STATES, data.counts, state) + tableHtml(ACCOUNT_HEADERS, accountRows(data.accounts, false, false), "Todavía no tienes cuentas de cobro de avisos.", "cuentas");
        setCount(data.accounts.length, "cuentas");
        return;
      }
      var canBill = state === "no_exportados";
      content.innerHTML = statesHtml(OWN_SIGN_STATES, data.counts, state) + summaryHtml(data.summary) +
        filtersHtml([{ name: "inmueble", label: "Inmueble" }, { name: "desde", label: "Desde", type: "date" }, { name: "hasta", label: "Hasta", type: "date" }]) +
        (canBill && data.items.length ? actionBar("sign-account", "Crear cuenta de cobro", "request_quote") : "") +
        tableHtml((canBill ? [checkAll("report")] : []).concat(["Consecutivo", "Fecha", "Tarea", "Inmueble", "Valor", "Observación", "Aviso"]), data.items.map(function (item) { return signRow(item, { select: canBill }); }), canBill ? "No tienes reportes de avisos pendientes por cobrar." : "No hay reportes de avisos en este estado.", "reportes");
      setCount(data.summary.count, "reportes");
      restoreFilters();
    }

    // Reportes de avisos del equipo: las cuentas de cobro se pagan completas; los exportados antes de las cuentas se
    // marcan pagados con el nombre de quien autoriza.
    var TEAM_SIGN_STATES = ["sin_exportar", "no_pagados", "pagados", "cuentas_avisos"];
    function renderTeamSigns(data) {
      if (state === "cuentas_avisos") {
        content.innerHTML = statesHtml(TEAM_SIGN_STATES, {}, state) +
          '<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">' + metric("hourglass_top", "Pendiente de pago", money(data.totals.pendiente), "bg-amber-100 text-amber-800") + metric("paid", "Pagado", money(data.totals.pagado), "bg-emerald-100 text-emerald-800") + "</div>" +
          filtersHtml([{ name: "numero", label: "N° cuenta" }, { name: "funcionario", label: "Funcionario", options: data.employees }, { name: "desde", label: "Desde", type: "date" }, { name: "hasta", label: "Hasta", type: "date" }, { name: "estado", label: "Estado", options: [{ id: "pendiente", nombre: "Pendiente" }, { id: "pagada", nombre: "Pagada" }] }]) +
          (data.can_pay && data.items.length ? actionBar("sign-pay-accounts", "Marcar cuentas como pagadas", "paid") : "") +
          tableHtml((data.can_pay ? [checkAll("account")] : []).concat(["N° cuenta", "Fecha", "Funcionario", "Período", "Reportes", "Total", "Estado", "Acciones"]), accountRows(data.items, data.can_pay, true), "No hay cuentas de cobro de avisos.", "cuentas");
        setCount(data.items.length, "cuentas");
        restoreFilters();
        return;
      }
      var canPay = state === "no_pagados" && data.can_pay;
      var canDelete = state !== "pagados" && data.can_delete;
      var select = canPay || canDelete;
      content.innerHTML = statesHtml(TEAM_SIGN_STATES, data.counts, state) + summaryHtml(data.summary) +
        filtersHtml([{ name: "funcionario", label: "Funcionario", options: data.employees }, { name: "inmueble", label: "Inmueble" }, { name: "desde", label: "Desde", type: "date" }, { name: "hasta", label: "Hasta", type: "date" }]) +
        (select && data.items.length ? actionBar(canPay ? "sign-pay" : "", "Exportar y marcar pagados", "paid", canDelete ? deleteButton() : "") : "") +
        tableHtml((select ? [checkAll("report")] : []).concat(["Consecutivo", "Fecha", "Funcionario", "Tarea", "Inmueble", "Valor", "Observación", "Aviso"]), data.items.map(function (item) { return signRow(item, { select: select, employee: true }); }), "No hay reportes de avisos en este estado.", "reportes") +
        pagerHtml(data);
      setCount(data.summary.count, "reportes");
      restoreFilters();
    }

    // Comisiones de arriendo del equipo: por cobrar, cobrados y ya pagados; marcar los ya pagados para que no se cobren dos veces.
    function renderRent(data) {
      var marking = data.can_mark;
      var intro = '<div class="flex items-start gap-3 p-4 rounded-2xl bg-tertiary-fixed/40 border border-tertiary-fixed text-sm text-on-surface">' + icon("info", 20) + "<p>Contratos entregados desde el <strong>" + esc(deadlineLabel(data.start)) + "</strong> que son el <strong>primer arriendo</strong> del inmueble (sin contratos anteriores que no sean desistidos). El captador cobra el <strong>" + Number(data.percent) + " % del canon más la administración</strong> desde Mis reportes. No se ofrecen los inmuebles con un reporte de arriendo o entrega anterior ni los marcados como ya pagados.</p></div>";
      var markForm = marking ? '<form data-rent-mark-form class="' + CARD + ' p-5 space-y-3"><div class="flex items-center gap-2 text-sm font-semibold text-on-surface">' + icon("verified", 18) + "Marcar inmuebles con la comisión ya pagada</div>" +
        '<p class="text-xs text-secondary">Escribe los códigos (separados por coma o espacio). Esos inmuebles no se ofrecerán para cobrar aunque se arrienden después. Sirve para los que se pagaron por fuera del panel o antes.</p>' +
        '<div class="grid grid-cols-1 md:grid-cols-[1fr_1fr_auto] gap-3 items-end"><label class="flex flex-col gap-1"><span class="text-[11px] font-semibold text-secondary">Códigos de inmueble</span><input class="' + INPUT + '" name="codigos" placeholder="Ej.: 51165, 7704" autocomplete="off" required></label>' +
        '<label class="flex flex-col gap-1"><span class="text-[11px] font-semibold text-secondary">Nota (opcional)</span><input class="' + INPUT + '" name="nota" maxlength="300" placeholder="Ej.: pagado en la cuenta de octubre" autocomplete="off"></label>' +
        '<button type="submit" class="' + PRIMARY + '">' + icon("verified") + "<span>Marcar ya pagados</span></button></div></form>" : "";
      var table = tableHtml(["Inmueble", "Contrato", "Entregado", "Captador", "Tarea", "Canon", "Comisión", "Reporte", state === "por_cobrar" ? (marking ? "Acción" : "") : "Detalle"], data.items.map(function (item) { return rentRow(item, { employee: true, mark: marking, can_task: data.can_task, can_property: data.can_property }); }), state === "por_cobrar" ? "No hay comisiones de arriendo por cobrar." : "No hay arriendos en este estado.", "arriendos");
      var marks = state === "ya_pagados" && data.marks.length ? '<div class="space-y-3"><div class="text-xs text-secondary font-medium px-1">Inmuebles marcados como ya pagados: <strong>' + data.marks.length + "</strong></div>" + tableHtml(["Inmueble", "Marcado", "Por", "Nota", ""], data.marks.map(function (mark) {
        return '<tr class="hover:bg-surface-container-low/60 transition-colors">' + td(propertyCell({ id_inmueble: mark.codigo }, data)) + td(esc(String(mark.fecha || "").slice(0, 10))) + td(esc(mark.por)) + td('<span class="text-secondary">' + esc(mark.nota) + "</span>", "min-w-[200px]") +
          td(marking ? '<button type="button" class="' + GHOST + '" data-rent-unmark="' + esc(mark.codigo) + '" title="Quitar la marca: el inmueble se volverá a ofrecer si es su primer arriendo">' + icon("undo", 15) + "Quitar marca</button>" : "") + "</tr>";
      }), "") + "</div>" : "";
      content.innerHTML = statesHtml(["por_cobrar", "cobrados", "ya_pagados"], data.counts, state) + summaryHtml(data.summary, "Arriendos") + intro +
        filtersHtml([{ name: "inmueble", label: "Inmueble" }, { name: "funcionario", label: "Captador", options: data.employees }]) + markForm + table + marks;
      setCount(data.summary.count, "arriendos");
      restoreFilters();
    }

    // Videos en YouTube: los que el panel publicó en el canal, por día y por funcionario (YouTubePublicationLog).
    function dayLabel(day) {
      return new Date(day + "T12:00:00").toLocaleDateString("es-CO", { weekday: "short", day: "numeric", month: "short", year: "numeric" });
    }
    function renderYoutube(data) {
      var chip = function (person) { return '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-surface-container text-on-surface text-[11px] font-semibold whitespace-nowrap">' + esc(person.nombre) + ' <span class="text-secondary">· ' + Number(person.total) + "</span></span>"; };
      var section = function (iconName, title) { return '<h2 class="flex items-center gap-2 text-sm font-bold text-on-surface px-1">' + icon(iconName, 18) + esc(title) + "</h2>"; };
      var dayRows = data.by_day.map(function (day) {
        return '<tr class="hover:bg-surface-container-low/60 transition-colors">' + td('<span class="font-semibold">' + esc(dayLabel(day.fecha)) + "</span>") + td('<strong class="text-base">' + Number(day.total) + "</strong>") + td('<div class="flex flex-wrap gap-1.5">' + day.por.map(chip).join("") + "</div>", "min-w-[260px]") + "</tr>";
      });
      var peopleRows = data.by_employee.map(function (person) {
        return '<tr class="hover:bg-surface-container-low/60 transition-colors">' + td('<span class="font-semibold">' + esc(person.nombre) + "</span>") + td('<strong class="text-base">' + Number(person.total) + "</strong>") + td('<span class="text-secondary">' + (data.total ? Math.round(person.total * 100 / data.total) : 0) + " %</span>") + "</tr>";
      });
      var videoRows = data.items.map(function (item) {
        return '<tr class="hover:bg-surface-container-low/60 transition-colors">' + td(esc(item.fecha.slice(0, 16))) + td('<span class="font-semibold">' + esc(item.codigo) + "</span>") + td(esc(item.titulo), "min-w-[260px]") + td(esc(item.funcionario)) +
          td('<span class="px-2 py-0.5 rounded-full bg-surface-container text-on-surface text-[11px] font-semibold">' + esc(item.origen) + "</span>") +
          td('<a class="' + LINK + ' inline-flex items-center gap-1" href="' + esc(item.url) + '" target="_blank" rel="noopener">' + icon("open_in_new", 15) + "Ver</a>") + "</tr>";
      });
      content.innerHTML = '<div class="grid grid-cols-1 sm:grid-cols-3 gap-4">' + metric("smart_display", "Videos publicados", Number(data.total).toLocaleString("es-CO")) + metric("calendar_month", "Días con videos", Number(data.days).toLocaleString("es-CO")) + metric("group", "Funcionarios que publicaron", Number(data.people).toLocaleString("es-CO")) + "</div>" +
        filtersHtml([{ name: "desde", label: "Desde", type: "date" }, { name: "hasta", label: "Hasta", type: "date" }, { name: "funcionario", label: "Funcionario", options: data.employees }]) +
        '<div class="flex items-start gap-3 p-4 rounded-2xl bg-tertiary-fixed/40 border border-tertiary-fixed text-sm text-on-surface">' + icon("info", 20) + "<p>Del <strong>" + esc(dayLabel(data.from)) + "</strong> al <strong>" + esc(dayLabel(data.to)) + "</strong>. Cuenta los videos que se publicaron desde el panel (estudio de video o video ya hecho) desde que se lleva este registro; los subidos directamente en YouTube Studio no aparecen.</p></div>" +
        section("calendar_month", "Por día") + tableHtml(["Día", "Videos", "Quién los subió"], dayRows, "No se publicaron videos en estas fechas.", "días") +
        (peopleRows.length ? section("group", "Por funcionario") + tableHtml(["Funcionario", "Videos", "Del total"], peopleRows, "") : "") +
        (videoRows.length ? section("smart_display", "Videos") + tableHtml(["Fecha", "Inmueble", "Título", "Funcionario", "Origen", "YouTube"], videoRows, "", "videos") : "");
      var form = content.querySelector("[data-report-filters]");
      restoreFilters();
      form.elements.desde.value = data.from; form.elements.hasta.value = data.to;
      if (data.funcionario) form.elements.funcionario.value = data.funcionario;
      setCount(data.total, "videos");
    }

    // Motivos de cierre y desistimiento (CommercialReasonsReport): por qué se cierran, desisten y postergan las tareas y
    // por qué se rechazan o desisten los estudios, por negocio, resultado y funcionario.
    function renderReasons(data) {
      var groups = Object.keys(data.grupos || {});
      var section = function (iconName, title, help) {
        return '<div class="px-1"><h2 class="flex items-center gap-2 text-sm font-bold text-on-surface">' + icon(iconName, 18) + esc(title) + "</h2>" + (help ? '<p class="text-xs text-secondary mt-0.5">' + esc(help) + "</p>" : "") + "</div>";
      };
      var count = function (value) { return Number(value || 0).toLocaleString("es-CO"); };
      var share = function (percent) {
        return '<div class="flex items-center gap-2 min-w-[120px]"><div class="flex-1 h-1.5 rounded-full bg-surface-container overflow-hidden"><div class="h-full rounded-full bg-primary" style="width:' + Math.max(0, Math.min(100, Number(percent) || 0)) + '%"></div></div><span class="text-secondary w-9 text-right">' + Number(percent || 0) + " %</span></div>";
      };
      var groupCells = function (item) {
        return groups.map(function (key) { var value = item.grupos ? item.grupos[key] : 0; return td(value ? count(value) : DASH); }).join("");
      };
      var groupHeaders = groups.map(function (key) { return esc(data.grupos[key]); });
      var reasonRows = function (items, withResults) {
        return items.map(function (item) {
          var results = withResults ? Object.keys(item.resultados || {}).map(function (name) {
            return '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-surface-container text-on-surface text-[11px] font-semibold whitespace-nowrap">' + esc(name) + ' <span class="text-secondary">· ' + count(item.resultados[name]) + "</span></span>";
          }).join(" ") : "";
          return '<tr class="hover:bg-surface-container-low/60 transition-colors">' + td('<span class="block font-semibold">' + esc(item.motivo) + '</span><span class="block text-[11px] text-secondary">' + esc(item.categoria || "") + "</span>", "min-w-[220px]") + td('<strong class="text-base">' + count(item.total) + "</strong>") + td(share(item.porcentaje)) +
            (withResults ? td('<div class="flex flex-wrap gap-1.5">' + results + "</div>", "min-w-[160px]") : "") + groupCells(item) + "</tr>";
        });
      };
      // Primero por categoría (ReasonCategories), para ver de un vistazo qué pesa más.
      var categories = function (list) {
        var items = (data.categorias || {})[list] || [];
        if (!items.length) return "";
        return '<div class="' + CARD + ' p-4 grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-x-8 gap-y-3" data-reason-categories="' + list + '">' + items.map(function (item) {
          return '<div class="text-xs"><div class="flex items-baseline justify-between gap-3"><span class="font-semibold text-on-surface">' + esc(item.categoria) + '</span><strong class="text-base text-on-surface">' + count(item.total) + "</strong></div>" + share(item.porcentaje) + "</div>";
        }).join("") + "</div>";
      };
      var summary = data.resumen || {};
      var desistShare = summary.cerradas ? Math.round(summary.desistidas * 100 / summary.cerradas) : 0;
      var resultRows = (data.resultados || []).map(function (item) {
        return '<tr class="hover:bg-surface-container-low/60 transition-colors">' + td('<span class="font-semibold">' + esc(item.resultado) + "</span>") + td('<strong class="text-base">' + count(item.total) + "</strong>") + td(count(item.con_motivo)) +
          td(item.sin_motivo ? '<span class="text-error font-semibold">' + count(item.sin_motivo) + "</span>" : DASH) + "</tr>";
      });
      var peopleRows = (data.funcionarios || []).map(function (person) {
        return '<tr class="hover:bg-surface-container-low/60 transition-colors">' + td('<span class="font-semibold">' + esc(person.nombre) + "</span>") + td('<strong class="text-base">' + count(person.cerradas) + "</strong>") + td(count(person.desistidas)) + td(share(person.porcentaje)) +
          td(person.principal ? esc(person.principal) : DASH, "min-w-[220px]") + "</tr>";
      });
      var studyRows = function (items) {
        return items.map(function (item) { return '<tr class="hover:bg-surface-container-low/60 transition-colors">' + td('<span class="font-semibold">' + esc(item.motivo) + "</span>", "min-w-[200px]") + td('<strong class="text-base">' + count(item.total) + "</strong>") + td(share(item.porcentaje)) + "</tr>"; });
      };
      var studies = data.estudios || { rechazo: [], desistimiento: [] };
      content.innerHTML = '<div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">' +
        metric("task_alt", "Tareas cerradas", count(summary.cerradas)) +
        metric("block", "Desistidas", count(summary.desistidas) + ' <span class="text-xs font-medium text-secondary">' + desistShare + " % de las cerradas</span>", "bg-error-container text-on-error-container") +
        metric("help", "Cerradas sin motivo", count(summary.sin_motivo), "bg-tertiary-fixed text-on-surface") +
        metric("schedule", "Postergadas hoy", count(summary.postergadas), "bg-surface-container text-on-surface") + "</div>" +
        filtersHtml([
          { name: "desde", label: "Cerradas desde", type: "date" }, { name: "hasta", label: "Hasta", type: "date" },
          { name: "negocio", label: "Negocio", options: groups.map(function (key) { return { id: key, nombre: data.grupos[key] }; }) },
          { name: "resultado", label: "Resultado", options: (data.results || []).map(function (name) { return { id: name, nombre: name }; }) },
          { name: "funcionario", label: "Funcionario", options: data.employees || [] },
        ]) +
        (data.ready ? "" : '<div class="flex items-start gap-3 p-4 rounded-2xl bg-error-container/60 border border-error-container text-sm text-on-surface">' + icon("warning", 20) + "<p>La base todavía no guarda el motivo de cierre en su columna: falta correr <strong>php bin/add-task-reason-fields.php --aplicar</strong> en el servidor. Mientras tanto el motivo queda solo en el historial de cada tarea.</p></div>") +
        '<div class="flex items-start gap-3 p-4 rounded-2xl bg-tertiary-fixed/40 border border-tertiary-fixed text-sm text-on-surface">' + icon("info", 20) + "<p>Tareas cerradas del <strong>" + esc(dayLabel(data.from)) + "</strong> al <strong>" + esc(dayLabel(data.to)) + "</strong>. " +
        "Los motivos se eligen al cerrar, desistir o postergar (Configuración › Seguimiento y calidad › Motivos). Las cerradas <strong>sin motivo</strong> son de antes de que el panel lo pidiera o se cerraron fuera del panel. Las postergadas son las que siguen postergadas hoy.</p></div>" +
        [["arriendo", "real_estate_agent"], ["venta", "sell"]].map(function (line) {
          var clients = data[line[0]];
          if (!clients || clients.total + clients.aparte === 0) return "";
          return section(line[1], "¿Qué pasó con los clientes de " + line[0] + "?", "Lo que se responde al cerrar. " + (clients.aparte ? count(clients.aparte) + " que siguen en otra tarea no se cuentan aquí." : "")) +
            tableHtml(["Qué pasó", "Clientes", "Del total"], clients.resultados.map(function (item) {
              return '<tr class="hover:bg-surface-container-low/60 transition-colors">' + td('<span class="font-semibold">' + esc(item.nombre) + "</span>", "min-w-[220px]") + td('<strong class="text-base">' + count(item.total) + "</strong>") + td(share(item.porcentaje)) + "</tr>";
            }), "No hay cierres de " + line[0] + " en estas fechas.") +
            (clients.por_confirmar.length ? section("help", "Por confirmar", "Cerradas sin soporte o sin saber qué pasó: confírmalas con el cliente antes de contarlas como negocios perdidos.") +
              tableHtml(["Tarea", "Lo que se marcó", "Qué falta"], clients.por_confirmar.map(function (item) {
                return '<tr class="hover:bg-surface-container-low/60 transition-colors">' + td('<button type="button" class="font-semibold text-primary hover:underline" data-commercial-open-case="' + Number(item.tarea) + '">#' + Number(item.tarea) + "</button>") + td(esc(item.nombre), "min-w-[180px]") + td(esc(item.detalle), "min-w-[240px]") + "</tr>";
              }), "") : "");
        }).join("") +
        section("block", "¿Por qué desisten los negocios?", "Tareas cerradas como Desistido, de arriendo, venta o captación, por su motivo de desistimiento.") + categories("desistimiento") +
        tableHtml(["Motivo", "Tareas", "Del total"].concat(groupHeaders), reasonRows(data.desistimiento || [], false), "No hay tareas desistidas con motivo en estas fechas.", "motivos") +
        section("task_alt", "Motivos de los demás cierres", "Finalizado, Rechazado, Vendido, Duplicado y los demás resultados.") + categories("cierre") +
        tableHtml(["Motivo", "Tareas", "Del total", "Resultado"].concat(groupHeaders), reasonRows(data.cierre || [], true), "No hay otros cierres con motivo en estas fechas.", "motivos") +
        section("fact_check", "Por resultado", "Cuántas tareas se cerraron con cada resultado y cuántas quedaron sin motivo.") +
        tableHtml(["Resultado", "Tareas", "Con motivo", "Sin motivo"], resultRows, "No se cerraron tareas en estas fechas.") +
        section("group", "Por funcionario", "Tareas que cerró cada responsable, cuántas desistieron y el motivo de desistimiento que más se le repite.") +
        tableHtml(["Funcionario", "Cerradas", "Desistidas", "Desistidas del total", "Motivo de desistimiento más frecuente"], peopleRows, "No se cerraron tareas en estas fechas.") +
        section("schedule", "Postergadas hoy, por motivo", "Tareas que siguen postergadas, por el motivo con que se postergaron (no depende de las fechas).") + categories("postergacion") +
        tableHtml(["Motivo", "Tareas", "Del total"].concat(groupHeaders), reasonRows(data.postergacion || [], false), "No hay tareas postergadas con motivo.", "motivos") +
        section("verified_user", "Estudios de aseguradora", "Estudios de arriendo rechazados por la aseguradora y desistidos (también los negocios desistidos después de aprobar), por su última modificación en estas fechas.") +
        '<div class="grid grid-cols-1 xl:grid-cols-2 gap-4"><div class="space-y-2"><h3 class="text-xs font-bold text-secondary uppercase tracking-wider px-1">Rechazados</h3>' + tableHtml(["Motivo del rechazo", "Estudios", "Del total"], studyRows(studies.rechazo || []), "No hay estudios rechazados con motivo en estas fechas.") + "</div>" +
        '<div class="space-y-2"><h3 class="text-xs font-bold text-secondary uppercase tracking-wider px-1">Desistidos</h3>' + tableHtml(["Motivo del desistimiento", "Estudios", "Del total"], studyRows(studies.desistimiento || []), "No hay estudios desistidos en estas fechas.") + "</div></div>";
      var form = content.querySelector("[data-report-filters]");
      restoreFilters();
      form.elements.desde.value = data.from; form.elements.hasta.value = data.to;
      if (data.negocio) form.elements.negocio.value = data.negocio;
      if (data.resultado) form.elements.resultado.value = data.resultado;
      if (data.funcionario) form.elements.funcionario.value = data.funcionario;
      setCount(summary.cerradas, "cerradas");
    }

    function chargeRent(button) {
      confirmAction("Cobrar comisión de arriendo", "Se creará un reporte por " + money(button.getAttribute("data-valor")) + " del inmueble " + button.getAttribute("data-inmueble") + ". Quedará en Sin exportar para tu cuenta de cobro.", "Cobrar").then(function (ok) {
        if (!ok) return null;
        button.disabled = true;
        return post("commercial_rent_commission_charge", { contrato: button.getAttribute("data-rent-charge") }).then(function (data) {
          notify("success", data.message);
          return load();
        });
      }).catch(function (error) { button.disabled = false; notify("error", error.message); });
    }

    function markRent(codes, note) {
      return confirmAction("Marcar como ya pagado", "La comisión de " + codes + " quedará como ya pagada y no se ofrecerá para cobrar. Puedes quitar la marca después.", "Marcar ya pagado").then(function (ok) {
        if (!ok) return null;
        return post("commercial_rent_commission_mark", { codigos: codes, nota: note || "", confirm: "1" }).then(function (data) {
          notify("success", data.message);
          return load();
        });
      }).catch(function (error) { notify("error", error.message); });
    }

    function restoreFilters() {
      var form = content.querySelector("[data-report-filters]");
      if (!form) return;
      Object.keys(filters).forEach(function (name) { if (form.elements[name]) form.elements[name].value = filters[name]; });
    }

    function load() {
      content.setAttribute("aria-busy", "true");
      content.classList.add("opacity-60");
      var action = { mis_reportes: "commercial_reports_own", reportes_consolidado: "commercial_reports_consolidated", mis_reportes_avisos: "commercial_sign_reports_own", reportes_avisos: state === "cuentas_avisos" ? "commercial_sign_reports_accounts" : "commercial_sign_reports_team", comisiones_arriendo: "commercial_rent_commissions", videos_youtube: "commercial_youtube_videos_report", motivos_cierre: "commercial_reasons_report" }[sub] || "commercial_reports_accounts";
      var fields = Object.assign({}, filters, { state: state === "cuentas" || state === "arriendos" ? "no_exportados" : state, page: page });
      return post(action, fields).then(function (data) {
        if (sub === "mis_reportes") renderOwn(data);
        else if (sub === "reportes_consolidado") renderConsolidated(data);
        else if (sub === "mis_reportes_avisos") renderOwnSigns(data);
        else if (sub === "reportes_avisos") renderTeamSigns(data);
        else if (sub === "comisiones_arriendo") renderRent(data);
        else if (sub === "videos_youtube") renderYoutube(data);
        else if (sub === "motivos_cierre") renderReasons(data);
        else renderAccounts(data);
        if (openOnLoad) {
          openAccount(openOnLoad);
          openOnLoad = 0;
          var url = new URL(window.location.href);
          url.searchParams.delete("rc_cuenta");
          window.history.replaceState(window.history.state, "", url.pathname + url.search + url.hash);
        }
      }).catch(function (error) {
        content.innerHTML = '<div class="' + CARD + ' rounded-3xl p-10 text-center space-y-2"><span class="material-symbols-outlined text-[32px] text-error" aria-hidden="true">error</span><p class="text-sm font-semibold text-on-surface">' + esc(error.message) + "</p></div>";
      }).finally(function () { content.removeAttribute("aria-busy"); content.classList.remove("opacity-60"); });
    }

    // Reporte manual (Consolidado, permiso reportes_crear_manual): para lo que no pasó por el calendario. Mismas reglas
    // que al cerrar un evento: decir qué se hizo y, en visitas, el inmueble. El servidor vuelve a validar todo.
    function openManual(button) {
      var label = button.innerHTML;
      button.disabled = true;
      button.innerHTML = '<span class="scm-config-spinner" aria-hidden="true"></span>Abriendo…';
      post("commercial_reports_manual_options", {}).then(function (options) {
        button.disabled = false;
        button.innerHTML = label;
        var FIELD = "mt-1 block w-full px-3 py-2.5 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface font-normal focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary";
        var LABEL = "block text-xs font-semibold text-secondary";
        var chips = [];
        if (Number(options.base) > 0) {
          chips.push(["Un trayecto", Number(options.base)]);
          chips.push(["Ida y vuelta", Number(options.base) * 2]);
        }
        (options.zonas || []).forEach(function (zone) { chips.push([zone.nombre + " · ida y vuelta", Number(zone.valor) * 2]); });
        var html = '<form data-manual-report class="text-left space-y-4" autocomplete="off" novalidate>' +
          '<div class="flex items-start gap-3 p-3 rounded-2xl bg-surface-container-low text-xs text-secondary">' + icon("info", 18) + "<p>Para lo que no pasó por el calendario. Queda en <strong>Sin exportar</strong> del funcionario.</p></div>" +
          '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">' +
          '<label class="' + LABEL + '">Funcionario <span class="text-error">*</span><select name="id_empleado" required class="' + FIELD + '"><option value="">Elige…</option>' +
          (options.employees || []).map(function (employee) { return '<option value="' + esc(employee.id) + '">' + esc(employee.nombre) + "</option>"; }).join("") + "</select></label>" +
          '<label class="' + LABEL + '">Tipo de reporte <span class="text-error">*</span><select name="tipo_reporte" required class="' + FIELD + '">' +
          (options.types || []).map(function (type) { return '<option value="' + esc(type) + '">' + esc(type) + "</option>"; }).join("") + "</select></label>" +
          '<label class="' + LABEL + '">Fecha de la actividad <span class="text-error">*</span><input type="date" name="fecha" required max="' + esc(options.today) + '" value="' + esc(options.today) + '" class="' + FIELD + '"></label>' +
          '<label class="' + LABEL + '">Tarea <span class="font-normal">(opcional)</span><input name="id_ticket" inputmode="numeric" placeholder="Ej.: 11593" class="' + FIELD + '"></label>' +
          '<label class="' + LABEL + ' sm:col-span-2">Inmueble <span data-manual-property-required class="text-error">*</span><input name="id_inmueble" inputmode="numeric" placeholder="Código del inmueble, ej.: 101517" class="' + FIELD + '"><span data-manual-property-hint class="block mt-1 font-normal">Obligatorio en visitas, llaves y avisos.</span></label>' +
          "</div>" +
          '<div><label class="' + LABEL + '">Valor <span class="text-error">*</span><span class="relative mt-1 block"><span class="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-secondary" aria-hidden="true">$</span><input name="valor" type="number" min="1" max="1000000" step="1" required placeholder="0" class="block w-full pl-7 pr-3 py-2.5 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm font-semibold text-on-surface focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary"></span></label>' +
          (chips.length ? '<div class="flex flex-wrap gap-2 mt-2">' + chips.map(function (chip) {
            return '<button type="button" data-manual-value="' + chip[1] + '" class="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-surface-container text-on-surface text-xs hover:bg-surface-container-high">' + esc(chip[0]) + " <strong>" + money(chip[1]) + "</strong></button>";
          }).join("") + "</div>" : "") + "</div>" +
          '<label class="' + LABEL + '">¿Qué se hizo? <span class="text-error">*</span><textarea name="observacion" rows="3" maxlength="1000" required placeholder="Ej.: Visita al apto con el cliente; le gustó y pidió cotizar." class="' + FIELD + '"></textarea><span class="block mt-1 font-normal">Quien paga necesita saberlo: no basta “Realizado”.</span></label>' +
          "</form>";
        return window.Swal.fire({
          title: '<span class="scm-config-eyebrow">Reportes comerciales</span><span class="scm-config-heading">Crear reporte manual</span>',
          html: html,
          width: 720,
          showCloseButton: true,
          closeButtonHtml: '<span class="material-symbols-outlined text-[20px]">close</span>',
          closeButtonAriaLabel: "Cerrar",
          showCancelButton: true,
          reverseButtons: true,
          confirmButtonText: "Crear reporte",
          cancelButtonText: "Cancelar",
          focusConfirm: false,
          customClass: { popup: "scm-calendar-swal-popup scm-config-popup" },
          didOpen: function () {
            var form = window.Swal.getPopup().querySelector("[data-manual-report]");
            var syncType = function () {
              var visit = ["Visita", "Llaves", "Aviso"].indexOf(form.elements.tipo_reporte.value) !== -1;
              form.querySelector("[data-manual-property-required]").hidden = !visit;
              form.querySelector("[data-manual-property-hint]").textContent = visit ? "Obligatorio en visitas, llaves y avisos." : "Opcional en este tipo de reporte.";
            };
            form.elements.tipo_reporte.addEventListener("change", syncType);
            syncType();
            form.addEventListener("click", function (event) {
              var chip = event.target.closest("[data-manual-value]");
              if (!chip) return;
              form.elements.valor.value = chip.getAttribute("data-manual-value");
              form.elements.valor.focus();
            });
            form.elements.id_empleado.focus();
          },
          preConfirm: function () {
            var form = window.Swal.getPopup().querySelector("[data-manual-report]");
            var data = {};
            new FormData(form).forEach(function (value, key) { data[key] = String(value).trim(); });
            var problem = !data.id_empleado ? "Elige el funcionario del reporte." :
              !data.fecha ? "Indica la fecha de la actividad." :
              !(Number(data.valor) >= 1) ? "Indica el valor del reporte." :
              ["Visita", "Llaves", "Aviso"].indexOf(data.tipo_reporte) !== -1 && !data.id_inmueble ? "En un reporte de " + data.tipo_reporte.toLowerCase() + " indica el código del inmueble." :
              data.observacion.replace(/realizad[oa]s?/gi, "").replace(/[\s.,;:!?¡¿\-–—_()"'“”]+/g, " ").trim().length < 15 ? "Cuenta qué se hizo en la actividad (al menos 15 caracteres, no solo “Realizado”)." : "";
            if (problem) {
              window.Swal.showValidationMessage(problem);
              return false;
            }
            var confirm = window.Swal.getConfirmButton();
            confirm.innerHTML = '<span class="scm-config-spinner" aria-hidden="true"></span>Creando…';
            return post("commercial_reports_manual_create", data).catch(function (error) {
              confirm.innerHTML = "Crear reporte";
              window.Swal.showValidationMessage(error.message);
              return false;
            });
          },
        }).then(function (result) {
          if (!result.isConfirmed || !result.value) return null;
          notify("success", result.value.message);
          state = "sin_exportar";
          page = 1;
          return load();
        });
      }).catch(function (error) {
        button.disabled = false;
        button.innerHTML = label;
        notify("error", error.message);
      });
    }

    // Las cuentas de avisos (CCO-AV-) tienen sus propios endpoints y filas de reportes de avisos.
    var SIGN_SUB = sub === "mis_reportes_avisos" || sub === "reportes_avisos";
    var ACCOUNT_ACTION = SIGN_SUB ? "commercial_sign_reports_account" : "commercial_reports_account";

    function openAccount(id) {
      post(ACCOUNT_ACTION, { id: id }).then(function (data) {
        var account = data.account;
        window.Swal.fire({
          title: "Cuenta " + account.numero,
          width: 860,
          showConfirmButton: false,
          showCloseButton: true,
          customClass: { popup: "scm-calendar-swal-popup" },
          didOpen: function (popup) {
            popup.addEventListener("click", function (event) {
              var target = event.target.closest("[data-popup-pdf], [data-popup-excel]");
              if (!target) return;
              var pdf = target.hasAttribute("data-popup-pdf");
              window.Swal.close();
              previewAccountFile(ACCOUNT_ACTION + (pdf ? "_pdf" : "_excel"), account.id, "cuenta_cobro_" + account.numero + (pdf ? ".pdf" : ".xls"));
            });
          },
          html: '<div class="text-left space-y-3"><div class="flex flex-wrap items-center justify-between gap-2"><p class="text-sm text-secondary">' + esc(account.funcionario) + " · " + esc(account.fecha_inicio) + " a " + esc(account.fecha_fin) + " · <strong>" + money(account.total) + "</strong> · " + statusBadge(account.pagada) + "</p>" +
            '<div class="flex items-center gap-1.5"><button type="button" class="' + GHOST + '" data-popup-pdf>' + icon("picture_as_pdf", 15) + 'PDF</button><button type="button" class="' + GHOST + '" data-popup-excel>' + icon("table_view", 15) + "Excel</button></div></div>" +
            (SIGN_SUB
              ? tableHtml(["Consecutivo", "Fecha", "Tarea", "Inmueble", "Valor", "Observación", "Aviso"], account.reportes.map(function (item) { return signRow(item, {}); }), "Sin reportes.")
              : tableHtml(["Consecutivo", "Fecha", "Tipo", "Tarea", "Inmueble", "Valor", "Observación"], account.reportes.map(function (item) { return reportRow(item, {}); }), "Sin reportes.")) + "</div>",
        });
      }).catch(function (error) { notify("error", error.message); });
    }

    // Al crear la cuenta se descargan solos el PDF y el Excel, para compartirlos de una; el aviso que sigue permite verlos,
    // volver a descargarlos (si el navegador frenó la descarga) o compartirlos.
    function accountCreated(data) {
      var loader = window.SCMLoader;
      if (loader) loader.show({ icon: "pdf", title: "Generando PDF y Excel", detail: "Preparando los archivos de la cuenta " + data.numero + "." });
      var failed = [];
      var get = function (kind, extension, label, delay) {
        return accountFile(ACCOUNT_ACTION + "_" + kind, data.id, "cuenta_cobro_" + data.numero + extension).then(function (file) {
          window.setTimeout(function () { saveFile(file); }, delay);
        }, function () { failed.push(label); });
      };
      return Promise.all([get("pdf", ".pdf", "PDF", 0), get("excel", ".xls", "Excel", 700)]).then(function () {
        if (loader) loader.hide();
        var done = failed.length === 0 ? "Se descargaron el PDF y el Excel." : failed.length === 1 ? "Se descargó el " + (failed[0] === "PDF" ? "Excel" : "PDF") + "; el " + failed[0] + " no se pudo generar, inténtalo desde Mis cuentas de cobro." : "No se pudieron generar los archivos; descárgalos desde Mis cuentas de cobro.";
        var button = function (attr, iconName, label) {
          return '<button type="button" class="' + GHOST + '" ' + attr + '="' + data.id + '">' + icon(iconName, 15) + label + "</button>";
        };
        return window.Swal.fire({
          icon: "success",
          title: "Cuenta " + data.numero + " creada",
          html: '<div class="space-y-3"><p class="text-sm text-secondary">' + esc(data.message || "") + " " + esc(done) + '</p><div class="flex flex-wrap justify-center gap-2">' +
            button("data-created-pdf", "picture_as_pdf", "Ver PDF") + button("data-created-excel", "table_view", "Ver Excel") + "</div></div>",
          confirmButtonText: "Listo",
          didOpen: function (popup) {
            popup.addEventListener("click", function (event) {
              var target = event.target.closest("[data-created-pdf], [data-created-excel]");
              if (!target) return;
              var pdf = target.hasAttribute("data-created-pdf");
              window.Swal.close();
              previewAccountFile(ACCOUNT_ACTION + (pdf ? "_pdf" : "_excel"), data.id, "cuenta_cobro_" + data.numero + (pdf ? ".pdf" : ".xls"));
            });
          },
        });
      });
    }

    function runSignAction(type, boxes, total) {
      var ids = JSON.stringify(boxes.map(function (box) { return box.value; }));
      var summary = boxes.length + " reporte(s) por " + money(total);
      if (type === "sign-delete") {
        window.Swal.fire({
          title: "Eliminar reportes de avisos", text: "Se eliminarán " + summary + ". No se puede deshacer; quedará constancia en el historial de cada inmueble.", icon: "warning",
          input: "text", inputLabel: "Motivo", inputAttributes: { maxlength: "300", autocomplete: "off" },
          showCancelButton: true, confirmButtonText: "Eliminar", cancelButtonText: "Cancelar", confirmButtonColor: "#ba1a1a",
          inputValidator: function (value) { return value && value.trim() ? undefined : "Escribe el motivo para eliminar los reportes."; },
        }).then(function (result) {
          if (!result.isConfirmed) return null;
          return post("commercial_sign_reports_delete", { ids: ids, motivo: result.value.trim(), confirm: "1" }).then(function (data) {
            notify("success", data.message);
            return load();
          });
        }).catch(function (error) { notify("error", error.message); });
        return;
      }
      if (type === "sign-account") {
        confirmAction("Crear cuenta de cobro", "Se incluirán " + summary + ". Después no se podrán cambiar. Se descargarán el PDF y el Excel para compartirlos.", "Crear cuenta").then(function (ok) {
          if (!ok) return null;
          return post("commercial_sign_reports_account_create", { ids: ids }).then(function (data) {
            state = "cuentas";
            load();
            return accountCreated(data);
          });
        }).catch(function (error) { notify("error", error.message); });
        return;
      }
      if (type === "sign-pay-accounts") {
        confirmAction("Pagar cuentas de cobro", "Se pagarán " + boxes.length + " cuenta(s) de avisos y todos sus reportes.", "Marcar pagadas").then(function (ok) {
          if (!ok) return null;
          return post("commercial_sign_reports_pay_accounts", { ids: ids }).then(function (data) {
            notify("success", data.message);
            return load();
          });
        }).catch(function (error) { notify("error", error.message); });
        return;
      }
      window.Swal.fire({
        title: "Marcar como pagados", text: "Se pagarán " + summary + " y se descargará el Excel del pago.", icon: "question",
        input: "text", inputLabel: "Nombre de quien autoriza el pago", inputAttributes: { maxlength: "120", autocomplete: "off" },
        showCancelButton: true, confirmButtonText: "Pagar y exportar", cancelButtonText: "Cancelar",
        inputValidator: function (value) { return value && value.trim() ? undefined : "Escribe el nombre de quien autoriza el pago."; },
      }).then(function (result) {
        if (!result.isConfirmed) return null;
        return postDownload("commercial_sign_reports_pay", { ids: ids, autorizado: result.value.trim() }, "pago_reportes_avisos.xls", "Registrando el pago de los reportes de avisos.").then(function () {
          notify("success", "Reportes de avisos marcados como pagados.");
          return load();
        });
      }).catch(function (error) { notify("error", error.message); });
    }

    function runAction(type) {
      var boxes = checked("[data-report-check], [data-account-check]");
      if (!boxes.length) return;
      if (type === "sign-account" || type === "sign-pay-accounts" || type === "sign-pay" || type === "sign-delete") {
        runSignAction(type, boxes, boxes.reduce(function (sum, box) { var row = box.closest("[data-report-row]"); return sum + (row ? Number(row.getAttribute("data-valor")) : 0); }, 0));
        return;
      }
      var ids = JSON.stringify(boxes.map(function (box) { return box.value; }));
      var total = boxes.reduce(function (sum, box) { var row = box.closest("[data-report-row]"); return sum + (row ? Number(row.getAttribute("data-valor")) : 0); }, 0);
      var late = boxes.filter(function (box) { var row = box.closest("[data-report-row]"); return row && row.getAttribute("data-late") === "1"; }).length;
      var config = {
        create: ["Crear cuenta de cobro", "Se incluirán " + boxes.length + " reporte(s) por " + money(total) + ". Después no se podrán cambiar. Se descargarán el PDF y el Excel para compartirlos." + (late ? " " + late + " reporte(s) están fuera de plazo y la cuenta quedará marcada." : ""), "Crear cuenta", "commercial_reports_account_create"],
        pay: ["Marcar como pagados", "Se marcarán " + boxes.length + " reporte(s) como pagados por " + money(total) + ".", "Marcar pagados", "commercial_reports_pay_reports"],
        "pay-accounts": ["Pagar cuentas de cobro", "Se pagarán " + boxes.length + " cuenta(s) y todos sus reportes.", "Marcar pagadas", "commercial_reports_pay_accounts"],
      }[type];
      confirmAction(config[0], config[1], config[2]).then(function (ok) {
        if (!ok) return null;
        return post(config[3], { ids: ids }).then(function (data) {
          // Al crear la cuenta de cobro se va a Mis cuentas de cobro y se descargan su PDF y su Excel.
          if (type === "create") {
            state = "cuentas";
            page = 1;
            load();
            return accountCreated(data);
          }
          notify("success", data.message);
          return load();
        });
      }).catch(function (error) { notify("error", error.message); });
    }

    root.addEventListener("click", function (event) {
      var target = event.target.closest("button");
      if (!target) return;
      if (target.hasAttribute("data-report-clear")) {
        filters = {};
        page = 1;
        load();
      } else if (target.hasAttribute("data-report-state")) {
        state = target.getAttribute("data-report-state");
        page = 1;
        load();
      } else if (target.hasAttribute("data-report-page")) {
        page = Number(target.getAttribute("data-report-page"));
        load();
      } else if (target.hasAttribute("data-rent-charge")) {
        chargeRent(target);
      } else if (target.hasAttribute("data-rent-mark")) {
        markRent(target.getAttribute("data-rent-mark"), "");
      } else if (target.hasAttribute("data-rent-unmark")) {
        var code = target.getAttribute("data-rent-unmark");
        confirmAction("Quitar marca", "El inmueble " + code + " se volverá a ofrecer para cobrar si es su primer arriendo.", "Quitar marca").then(function (ok) {
          if (!ok) return null;
          return post("commercial_rent_commission_unmark", { codigo: code }).then(function (data) { notify("success", data.message); return load(); });
        }).catch(function (error) { notify("error", error.message); });
      } else if (target.hasAttribute("data-report-manual")) {
        openManual(target);
      } else if (target.hasAttribute("data-report-pay-all")) {
        payAll(target);
      } else if (target.hasAttribute("data-report-action")) {
        runAction(target.getAttribute("data-report-action"));
      } else if (target.hasAttribute("data-sign-evidence")) {
        openSignEvidence(target.getAttribute("data-sign-evidence"));
      } else if (target.hasAttribute("data-account-open")) {
        openAccount(target.getAttribute("data-account-open"));
      } else if (target.hasAttribute("data-account-pdf")) {
        previewAccountFile(ACCOUNT_ACTION + "_pdf", target.getAttribute("data-account-pdf"), "cuenta_cobro.pdf");
      } else if (target.hasAttribute("data-account-excel")) {
        previewAccountFile(ACCOUNT_ACTION + "_excel", target.getAttribute("data-account-excel"), "cuenta_cobro.xls");
      }
    });
    root.addEventListener("change", function (event) {
      if (event.target.matches("[data-check-all]")) {
        var selector = event.target.getAttribute("data-check-all") === "account" ? "[data-account-check]" : "[data-report-check]";
        root.querySelectorAll(selector).forEach(function (box) { box.checked = event.target.checked; });
      }
      if (event.target.matches("[data-report-check], [data-account-check], [data-check-all]")) refreshSelection();
      if (event.target.matches("[data-report-value]")) {
        var row = event.target.closest("[data-report-row]");
        post("commercial_reports_value", { id: row.getAttribute("data-report-row"), valor: event.target.value }).then(function (data) {
          row.setAttribute("data-valor", data.valor);
          event.target.value = data.valor;
          notify("success", data.message);
        }).catch(function (error) {
          event.target.value = row.getAttribute("data-valor");
          notify("error", error.message);
        });
      }
    });
    root.addEventListener("submit", function (event) {
      if (event.target.matches("[data-rent-mark-form]")) {
        event.preventDefault();
        markRent(event.target.elements.codigos.value.trim(), event.target.elements.nota.value.trim());
        return;
      }
      if (!event.target.matches("[data-report-filters]")) return;
      event.preventDefault();
      filters = {};
      new FormData(event.target).forEach(function (value, key) { if (value) filters[key] = value; });
      page = 1;
      load();
    });
    load();
  }

  function scan() {
    app.querySelectorAll("[data-commercial-reports]").forEach(boot);
  }

  new MutationObserver(scan).observe(app, { childList: true, subtree: true });
  scan();
})();
