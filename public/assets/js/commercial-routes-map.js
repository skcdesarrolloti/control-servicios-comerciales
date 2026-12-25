/**
 * Mapa de cobertura › Analizar por › Rutas de avisos › Editar rutas (RouteCatalog y RouteChanges). Se elige una ruta y se tocan
 * los barrios que van en ella; nada se guarda hasta revisar qué inmuebles y avisos cambian y escribir el motivo.
 * commercial-property-map.js lo abre en lugar del mapa y recibe las rutas como quedaron.
 */
(function () {
  "use strict";
  var FIELD = "w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface";
  var PRIMARY = "inline-flex items-center justify-center gap-2 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed";
  var PLAIN = "inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container border border-outline-variant/40 text-on-surface text-xs font-semibold cursor-pointer";
  var CARD = "bg-surface-container-lowest rounded-3xl border border-surface-container shadow-xs";
  var GREY = "#E3E6EE";
  var current = null;

  function runtime() { var app = document.getElementById("scm-app"); try { return JSON.parse((app && app.getAttribute("data-scm-runtime")) || "{}") || {}; } catch (_error) { return {}; } }
  function esc(text) { return String(text == null ? "" : text).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; }); }
  function fold(text) { return String(text || "").toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, ""); }
  function plural(n, one, many) { return n + " " + (n === 1 ? one : many); }
  function icon(name) { return '<span class="material-symbols-outlined text-[18px]" aria-hidden="true">' + name + "</span>"; }
  function post(action, values) {
    var config = runtime(), body = new FormData();
    body.set("action", action); body.set("nonce", config.nonce || "");
    Object.keys(values || {}).forEach(function (key) { body.set(key, values[key]); });
    return fetch(config.ajaxUrl || "api.php", { method: "POST", body: body, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta. Intenta de nuevo."); }).then(function (json) {
        if (!response.ok || !json.success) throw new Error((json.data && json.data.message) || "No se pudo completar.");
        return json.data;
      });
    });
  }
  function toast(type, text) { window.Swal.fire({ toast: true, position: "top-end", icon: type, title: text, showConfirmButton: false, timer: type === "success" ? 4500 : 5500 }); }

  // --- Datos ---------------------------------------------------------------------------------------------------------
  function load(state, data) {
    state.data = data;
    state.byId = {}; state.inPolygon = {}; state.routes = {};
    data.rutas.forEach(function (route) { state.routes[route.id] = route; });
    data.barrios.forEach(function (row) { state.byId[row.id] = row; if (row.poligono) (state.inPolygon[row.poligono] = state.inPolygon[row.poligono] || []).push(row); });
    Object.keys(state.draft).forEach(function (id) { if (!state.byId[id] || state.byId[id].ruta === state.draft[id]) delete state.draft[id]; });
    if (!state.routes[state.brush] && state.brush !== 0) state.brush = data.rutas.length ? data.rutas[0].id : 0;
  }
  function routeOf(state, row) { return Object.prototype.hasOwnProperty.call(state.draft, row.id) ? state.draft[row.id] : row.ruta; }
  function label(name) { return /^ruta\b/i.test(name) ? name : "Ruta " + name; }
  function routeName(state, id) { return id && state.routes[id] ? label(state.routes[id].nombre) : "Sin ruta"; }
  function pending(state) { return state.data.barrios.filter(function (row) { return !row.ruta && !row.fuera; }); }
  function drafts(state) { return Object.keys(state.draft).map(Number); }
  function otherRoute(state) { return state.data.barrios.filter(function (row) { return row.otras.length; }); }
  function reviewCount(state) { return state.data.repetidos.length + state.data.ubicaciones.length + otherRoute(state).length; }
  function chip(state, id) {
    var route = state.routes[id];
    return '<span class="inline-flex items-center gap-1.5 whitespace-nowrap"><span class="w-3 h-3 rounded shrink-0" style="background:' + (route ? esc(route.color) : GREY) + '" aria-hidden="true"></span>' + esc(routeName(state, id)) + "</span>";
  }

  function paint(state, id) {
    var row = state.byId[id];
    if (!row) return;
    if (Object.prototype.hasOwnProperty.call(state.draft, id)) { delete state.draft[id]; refresh(state); return; }
    if (row.ruta === state.brush) { toast("info", row.nombre + (state.brush ? " ya va en la " + routeName(state, state.brush) + ". Para quitarla, elige «Sin ruta»." : " ya está sin ruta.")); return; }
    state.draft[id] = state.brush;
    refresh(state);
  }

  // --- Mapa ----------------------------------------------------------------------------------------------------------
  function polygonInfo(state, key) {
    var rows = state.inPolygon[key] || [], ids = [], changed = false;
    rows.forEach(function (row) { var id = routeOf(state, row); if (id && ids.indexOf(id) < 0) ids.push(id); if (id !== row.ruta) changed = true; });
    return { color: !rows.length ? "#F4F5F9" : !ids.length ? GREY : ids.length > 1 ? "#5b6478" : state.routes[ids[0]].color, text: ids.map(function (id) { return state.routes[id].nombre; }).join("·"), changed: changed };
  }
  function shapes(state) {
    return { type: "FeatureCollection", features: state.host.geo.features.map(function (feature) {
      var info = polygonInfo(state, feature.properties.codigo);
      return { type: "Feature", geometry: feature.geometry, properties: { codigo: feature.properties.codigo, color: info.color, changed: info.changed ? 1 : 0, op: info.text ? 0.75 : 0.6 } };
    }) };
  }
  function labels(state) {
    return { type: "FeatureCollection", features: state.host.geo.features.map(function (feature) {
      return { type: "Feature", geometry: { type: "Point", coordinates: state.anchors[feature.properties.codigo] }, properties: { t: polygonInfo(state, feature.properties.codigo).text } };
    }).filter(function (feature) { return feature.properties.t; }) };
  }
  /** Los barrios que el mapa oficial no dibuja van con un punto, si el catálogo dice dónde quedan. */
  function points(state) {
    return { type: "FeatureCollection", features: state.data.barrios.filter(function (row) { return !row.poligono && row.lat !== null && !row.fuera; }).map(function (row) {
      var id = routeOf(state, row);
      return { type: "Feature", geometry: { type: "Point", coordinates: [row.lng, row.lat] }, properties: { id: row.id, color: id ? state.routes[id].color : GREY, changed: id !== row.ruta ? 1 : 0, t: row.nombre + (id ? " (" + state.routes[id].nombre + ")" : "") } };
    }) };
  }
  function drawMap(state) {
    if (!state.ready) return;
    state.map.getSource("rutas").setData(shapes(state));
    state.map.getSource("rutas-texto").setData(labels(state));
    state.map.getSource("rutas-puntos").setData(points(state));
  }
  function mount(state) {
    var canvas = state.box.querySelector("[data-routes-canvas]"), note = state.box.querySelector("[data-routes-loading]");
    var fail = function () { if (state.ready) return; note.hidden = false; note.textContent = "No se pudo cargar el mapa. Puedes seguir con las listas de la derecha."; };
    state.host.library().then(function (maplibregl) {
      var map = state.map = new maplibregl.Map({ container: canvas, style: state.host.style, center: state.host.start.center, zoom: state.host.start.zoom, attributionControl: { compact: true, customAttribution: "Barrios: MIDAS, Alcaldía de Cartagena" } });
      map.addControl(new maplibregl.NavigationControl({ showCompass: false }), "top-right");
      map.addControl(new maplibregl.FullscreenControl(), "top-right");
      map.on("error", fail);
      map.on("load", function () {
        state.ready = true; note.hidden = true;
        map.addSource("rutas", { type: "geojson", data: shapes(state) });
        map.addLayer({ id: "rutas-relleno", type: "fill", source: "rutas", paint: { "fill-color": ["get", "color"], "fill-opacity": ["get", "op"] } });
        map.addLayer({ id: "rutas-borde", type: "line", source: "rutas", paint: { "line-color": ["case", ["==", ["get", "changed"], 1], "#0b1c3f", "#ffffff"], "line-width": ["case", ["==", ["get", "changed"], 1], 3.5, 1.2] } });
        map.addSource("rutas-puntos", { type: "geojson", data: points(state) });
        map.addLayer({ id: "rutas-puntos", type: "circle", source: "rutas-puntos", paint: { "circle-color": ["get", "color"], "circle-radius": 8, "circle-stroke-color": ["case", ["==", ["get", "changed"], 1], "#0b1c3f", "#ffffff"], "circle-stroke-width": ["case", ["==", ["get", "changed"], 1], 3, 2] } });
        map.addSource("rutas-texto", { type: "geojson", data: labels(state) });
        map.addLayer({ id: "rutas-texto", type: "symbol", source: "rutas-texto", layout: { "text-field": ["get", "t"], "text-font": ["Noto Sans Bold"], "text-size": ["interpolate", ["linear"], ["zoom"], 11, 11, 15, 18], "text-allow-overlap": ["step", ["zoom"], false, 12.6, true] }, paint: { "text-color": "#0b1c3f", "text-halo-color": "#ffffff", "text-halo-width": 1.8 } });
        map.addLayer({ id: "rutas-puntos-texto", type: "symbol", source: "rutas-puntos", layout: { "text-field": ["get", "t"], "text-font": ["Noto Sans Regular"], "text-size": 11, "text-offset": [0, 1.3], "text-anchor": "top" }, paint: { "text-color": "#0b1c3f", "text-halo-color": "#ffffff", "text-halo-width": 1.5 } });
        var tip = new maplibregl.Popup({ closeButton: false, closeOnClick: false, offset: 12, maxWidth: "260px" });
        var names = {}; state.host.geo.features.forEach(function (feature) { names[feature.properties.codigo] = feature.properties.nombre; });
        map.on("mousemove", function (event) {
          if (state.placing) { tip.remove(); map.getCanvas().style.cursor = "crosshair"; return; }
          var hit = map.queryRenderedFeatures(event.point, { layers: ["rutas-puntos", "rutas-relleno"] })[0];
          map.getCanvas().style.cursor = hit ? "pointer" : "";
          if (!hit) { tip.remove(); return; }
          var rows = hit.layer.id === "rutas-puntos" ? [state.byId[hit.properties.id]] : state.inPolygon[hit.properties.codigo] || [];
          tip.setLngLat(event.lngLat).setHTML('<div style="font:12px/1.5 inherit;color:#0b2e67">' + (rows.length ? rows.map(function (row) { return "<b>" + esc(row.nombre) + "</b> · " + esc(routeName(state, routeOf(state, row))) + (row.avisos ? " · " + plural(row.avisos, "aviso", "avisos") : ""); }).join("<br>") : "<b>" + esc(names[hit.properties.codigo]) + "</b><br>No está en el catálogo") + "</div>").addTo(map);
        });
        map.getCanvas().addEventListener("mouseleave", function () { tip.remove(); });
        map.on("click", function (event) {
          if (state.placing) { place(state, event.lngLat); return; }
          var hit = map.queryRenderedFeatures(event.point, { layers: ["rutas-puntos", "rutas-relleno"] })[0];
          if (!hit) return;
          if (hit.layer.id === "rutas-puntos") { paint(state, hit.properties.id); return; }
          var rows = state.inPolygon[hit.properties.codigo] || [];
          if (!rows.length) { toast("info", names[hit.properties.codigo] + " no está en el catálogo. Créalo en Configuración › Ubicaciones."); return; }
          if (rows.length === 1) { paint(state, rows[0].id); return; }
          tip.remove();
          if (state.choice) state.choice.remove();
          state.choice = new maplibregl.Popup({ offset: 8, maxWidth: "280px" }).setLngLat(event.lngLat).setHTML('<div style="font:12px/1.4 inherit;color:#0b2e67"><b>Aquí hay ' + rows.length + " barrios del catálogo. ¿Cuál?</b>" + rows.map(function (row) { return '<button type="button" class="mt-1.5 w-full text-left ' + PLAIN + '" data-routes-paint="' + row.id + '">' + esc(row.nombre) + " · " + esc(routeName(state, routeOf(state, row))) + "</button>"; }).join("") + "</div>").addTo(map);
        });
      });
    }).catch(fail);
  }
  function flyTo(state, row) {
    if (!state.ready) return;
    var feature = row.poligono ? state.host.geo.features.filter(function (item) { return item.properties.codigo === row.poligono; })[0] : null;
    if (feature) {
      var all = []; state.host.polygonsOf(feature.geometry).forEach(function (polygon) { all = all.concat(polygon[0]); });
      var b = state.host.bboxOf(all); state.map.fitBounds([[b[0], b[1]], [b[2], b[3]]], { padding: 110, maxZoom: 15, duration: 900 });
    } else if (row.lat !== null) state.map.flyTo({ center: [row.lng, row.lat], zoom: 14, duration: 900 });
    else toast("info", row.nombre + " no tiene una ubicación válida en el catálogo.");
  }

  // --- Panel ---------------------------------------------------------------------------------------------------------
  function nameButton(row) { return '<button type="button" class="font-bold text-on-surface text-xs hover:text-primary hover:underline cursor-pointer text-left" data-routes-fly="' + row.id + '">' + esc(row.nombre) + "</button>" + (row.ciudad && !/^cartagena/.test(fold(row.ciudad)) ? ' <span class="text-[11px] text-secondary">' + esc(row.ciudad) + "</span>" : ""); }
  function empty(text) { return '<div class="p-6 rounded-2xl bg-surface-container-low text-center space-y-1"><span class="material-symbols-outlined text-[32px] text-primary" aria-hidden="true">task_alt</span><p class="text-xs text-secondary">' + text + "</p></div>"; }
  function select(state, row) {
    var chosen = Object.prototype.hasOwnProperty.call(state.draft, row.id) ? state.draft[row.id] : "";
    return '<select class="px-2 py-1.5 rounded-xl bg-surface-container-lowest border border-outline-variant/40 text-xs text-on-surface" data-routes-choose="' + row.id + '" aria-label="Ruta de ' + esc(row.nombre) + '"><option value="">Otra ruta…</option>' + state.data.rutas.map(function (route) { return '<option value="' + route.id + '"' + (route.id === chosen ? " selected" : "") + ">" + esc(label(route.nombre)) + "</option>"; }).join("") + "</select>";
  }
  function quick(state, row, id, label) {
    var on = state.draft[row.id] === id;
    return '<button type="button" class="' + (on ? "inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-inverse-surface text-on-secondary text-xs font-semibold cursor-pointer" : PLAIN) + '" aria-pressed="' + on + '" data-routes-accept="' + row.id + '" data-route="' + id + '">' + (on ? icon("check") : "") + chip(state, id) + (label ? ' <span class="font-normal opacity-80">' + label + "</span>" : "") + "</button>";
  }
  function agreed(state) { return pending(state).filter(function (row) { var s = state.data.sugerencias[row.id]; return s && s.gerencia && s.gerencia === s.cerca && !Object.prototype.hasOwnProperty.call(state.draft, row.id); }); }

  function pendingPanel(state) {
    var term = fold(state.query), all = pending(state), rows = all.filter(function (row) { return !term || fold(row.nombre + " " + row.ciudad).indexOf(term) >= 0; }), same = agreed(state), out = state.data.barrios.filter(function (row) { return row.fuera; });
    // Primero los que ya tienen avisos o inmuebles esperando.
    rows.sort(function (a, b) { return b.avisos - a.avisos || b.publicados - a.publicados || a.nombre.localeCompare(b.nombre, "es"); });
    return '<p class="text-[11px] text-secondary">Las sugerencias no se aplican solas. «Gerencia» es la propuesta del 23 de diciembre; «Cercanía», el barrio con ruta más próximo en línea recta.</p>'
      + (same.length ? '<button type="button" class="w-full ' + PRIMARY + '" data-routes-agree>' + icon("done_all") + "Marcar " + plural(same.length, "barrio en que las dos coinciden", "barrios en que las dos coinciden") + "</button>" : "")
      + '<input type="search" class="' + FIELD + '" placeholder="Buscar barrio" aria-label="Buscar barrio sin ruta" data-routes-search value="' + esc(state.query) + '">'
      + (rows.length ? '<ul class="divide-y divide-surface-container">' + rows.map(function (row) {
        var s = state.data.sugerencias[row.id] || {}, options = "";
        if (s.gerencia) options += quick(state, row, s.gerencia, s.gerencia === s.cerca ? "Coinciden" : "Gerencia");
        if (s.cerca && s.cerca !== s.gerencia) options += quick(state, row, s.cerca, "Cercanía");
        var why = [s.nota ? "Gerencia: " + s.nota : "", s.cerca_de ? "Más cerca: " + s.cerca_de + " · " + String(s.km).replace(".", ",") + " km" : ""].filter(Boolean).join(". ");
        return '<li class="py-3 space-y-1.5" data-routes-pending="' + row.id + '"><div class="flex items-start justify-between gap-2"><div>' + nameButton(row) + (row.publicados ? '<span class="block text-[11px] text-on-surface font-semibold">' + plural(row.publicados, "inmueble publicado", "inmuebles publicados") + (row.avisos ? ", " + plural(row.avisos, "con aviso", "con aviso") : "") + "</span>" : "") + "</div>"
          + '<button type="button" class="text-[11px] text-secondary hover:underline cursor-pointer shrink-0" data-routes-outside="' + row.id + '">Fuera de cobertura</button></div>'
          + (why ? '<p class="text-[11px] text-secondary">' + esc(why) + "</p>" : '<p class="text-[11px] text-secondary">Sin sugerencia: confirma dónde queda.</p>') + '<div class="flex flex-wrap gap-1.5">' + options + select(state, row) + "</div></li>";
      }).join("") + "</ul>" : empty(all.length ? "Ningún barrio coincide con la búsqueda." : "Todos los barrios tienen ruta."))
      + (out.length ? '<details class="rounded-xl bg-surface-container-low px-3 py-2"><summary class="text-xs font-semibold text-on-surface cursor-pointer">Fuera de cobertura (' + out.length + ")</summary>" + out.map(function (row) { return '<div class="flex items-center justify-between gap-2 py-1.5">' + nameButton(row) + '<button type="button" class="' + PLAIN + '" data-routes-inside="' + row.id + '">Volver a incluir</button></div>'; }).join("") + "</details>" : "");
  }

  function changesPanel(state) {
    var ids = drafts(state);
    if (!ids.length) return empty("Elige una ruta arriba y toca los barrios en el mapa. Aquí verás los cambios antes de guardar.");
    return '<ul class="divide-y divide-surface-container">' + ids.map(function (id) { return state.byId[id]; }).sort(function (a, b) { return a.nombre.localeCompare(b.nombre, "es"); }).map(function (row) {
      return '<li class="py-2.5 flex items-center justify-between gap-2"><div>' + nameButton(row) + '<p class="text-[11px] text-secondary flex items-center gap-1.5 flex-wrap mt-0.5">' + chip(state, row.ruta) + '<span class="material-symbols-outlined text-[14px]" aria-label="pasa a">arrow_forward</span><strong class="text-on-surface">' + chip(state, state.draft[row.id]) + "</strong></p></div>"
        + '<button type="button" class="w-8 h-8 rounded-full bg-surface-container-low hover:bg-surface-container text-secondary flex items-center justify-center cursor-pointer" data-routes-drop="' + row.id + '" data-scm-tip="Quitar" data-scm-tip-detail="Deja este barrio como estaba." aria-label="Quitar el cambio de ' + esc(row.nombre) + '">' + icon("undo") + "</button></li>";
    }).join("") + "</ul>";
  }

  function reviewPanel(state) {
    var html = "", block = function (title, text, items) { return items.length ? '<section class="space-y-1.5"><h3 class="text-xs font-bold text-on-surface">' + title + " (" + items.length + ')</h3><p class="text-[11px] text-secondary">' + text + '</p><ul class="divide-y divide-surface-container">' + items.join("") + "</ul></section>" : ""; };
    html += block("Inmuebles que van por otra ruta", "La ruta del inmueble no es la de su barrio. Puede ser a propósito.", otherRoute(state).map(function (row) {
      return '<li class="py-2.5 space-y-1.5" data-routes-other="' + row.id + '">' + nameButton(row) + ' <span class="text-[11px] text-secondary">· ' + esc(routeName(state, row.ruta)) + '</span><p class="text-[11px] text-secondary">' + row.otras.slice(0, 6).map(function (item) { return "#" + esc(item[0]) + " va por la " + esc(label(item[1])); }).join(", ") + (row.otras.length > 6 ? " y " + (row.otras.length - 6) + " más" : "") + '</p><button type="button" class="' + PLAIN + '" data-routes-align="' + row.id + '">Pasar a la ' + esc(routeName(state, row.ruta)) + "</button></li>";
    }));
    html += block("Barrios repetidos", "Al unirlos queda uno solo, con los inmuebles de los dos.", state.data.repetidos.map(function (pair, index) {
      var rows = pair.ids.map(function (id) { return state.byId[id]; });
      return '<li class="py-2.5 space-y-1.5" data-routes-repeated="' + index + '"><p class="text-xs text-on-surface">' + rows.map(function (row) { return nameButton(row) + ' <span class="text-[11px] text-secondary">(registro ' + row.id + ", " + plural(row.inmuebles, "inmueble", "inmuebles") + ")</span>"; }).join(" y ") + "</p>" + (pair.seguro ? "" : '<p class="text-[11px] text-secondary">Se parecen, pero hay que confirmar que sean el mismo.</p>') + '<button type="button" class="' + PLAIN + '" data-routes-merge="' + index + '">Unir</button></li>';
    }));
    html += block("Ubicación por corregir", "Con el punto equivocado no se puede sugerir una ruta.", state.data.ubicaciones.map(function (item) {
      var row = state.byId[item.id];
      return '<li class="py-2.5 space-y-1.5" data-routes-location="' + row.id + '">' + nameButton(row) + '<p class="text-[11px] text-secondary">' + esc(item.motivo) + '</p><div class="flex flex-wrap gap-1.5"><button type="button" class="' + PLAIN + '" data-routes-place="' + row.id + '">Marcar en el mapa</button>' + (row.poligono ? '<button type="button" class="' + PLAIN + '" data-routes-center="' + row.id + '">Usar el centro del barrio</button>' : "") + "</div></li>";
    }));
    return html || empty("No hay nada por revisar.");
  }

  function routesPanel(state) {
    var counts = {}; state.data.barrios.forEach(function (row) { counts[routeOf(state, row)] = (counts[routeOf(state, row)] || 0) + 1; });
    return '<ul class="divide-y divide-surface-container">' + state.data.rutas.map(function (route) {
      return '<li class="py-2.5 flex items-center justify-between gap-2" data-routes-route="' + route.id + '"><div class="min-w-0"><p class="text-xs font-bold text-on-surface">' + chip(state, route.id) + ' <span class="font-normal text-secondary">· ' + plural(counts[route.id] || 0, "barrio", "barrios") + " · " + plural(route.avisos, "aviso", "avisos") + '</span></p><p class="text-[11px] ' + (route.responsable && !route.responsable.activo ? "text-error font-semibold" : "text-secondary") + ' truncate">' + (route.responsable ? esc(route.responsable.nombre) + (route.responsable.activo ? "" : " ya no está activo") : "Sin responsable") + "</p></div>"
        + '<button type="button" class="' + PLAIN + ' shrink-0" data-routes-owner="' + route.id + '">' + (route.responsable ? "Cambiar" : "Asignar") + "</button></li>";
    }).join("") + '</ul><p class="text-[11px] text-secondary">Los avisos son los publicados que llevan aviso, por la ruta de cada inmueble. Las rutas se crean en Configuración › Ubicaciones.</p>';
  }

  function refresh(state) {
    var box = state.box, count = drafts(state).length, tabs = [["cambios", "Cambios", count], ["sin", "Sin ruta", pending(state).length], ["revisar", "Por revisar", reviewCount(state)], ["rutas", "Rutas", state.data.rutas.length]];
    box.querySelector("[data-routes-brushes]").innerHTML = state.data.rutas.concat([{ id: 0, nombre: "", color: GREY }]).map(function (route) {
      var on = route.id === state.brush;
      return '<button type="button" class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full text-xs font-semibold cursor-pointer transition-colors ' + (on ? "bg-inverse-surface text-on-secondary" : "bg-surface-container text-on-surface hover:bg-surface-container-high") + '" aria-pressed="' + on + '" data-routes-brush="' + route.id + '"><span class="w-3 h-3 rounded" style="background:' + esc(route.color) + '" aria-hidden="true"></span>' + (route.id ? esc(label(route.nombre)) : "Sin ruta") + "</button>";
    }).join("");
    box.querySelector("[data-routes-hint]").innerHTML = state.placing ? "Toca en el mapa dónde queda <strong>" + esc(state.byId[state.placing].nombre) + '</strong>. <button type="button" class="font-semibold text-primary hover:underline cursor-pointer" data-routes-place-cancel>Cancelar</button>'
      : state.brush ? "Toca los barrios que van en la <strong>" + esc(routeName(state, state.brush)) + "</strong>. Tócalo otra vez para dejarlo como estaba." : "Toca los barrios que quedan <strong>sin ruta</strong>.";
    box.querySelector("[data-routes-tabs]").innerHTML = tabs.map(function (tab) {
      var on = tab[0] === state.tab;
      return '<button type="button" role="tab" aria-selected="' + on + '" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-semibold cursor-pointer transition-colors ' + (on ? "bg-inverse-surface text-on-secondary" : "bg-surface-container text-on-surface hover:bg-surface-container-high") + '" data-routes-tab="' + tab[0] + '">' + tab[1] + ' <span class="opacity-80">' + tab[2] + "</span></button>";
    }).join("");
    var body = box.querySelector("[data-routes-body]"), top = body.scrollTop, focused = document.activeElement && document.activeElement.matches && document.activeElement.matches("[data-routes-search]");
    body.innerHTML = { cambios: changesPanel, sin: pendingPanel, revisar: reviewPanel, rutas: routesPanel }[state.tab](state);
    body.scrollTop = top;
    if (focused) { var search = body.querySelector("[data-routes-search]"); if (search) { search.focus(); search.setSelectionRange(search.value.length, search.value.length); } }
    var bar = box.querySelector("[data-routes-bar]");
    bar.style.display = count ? "" : "none";
    box.querySelector("[data-routes-count]").textContent = plural(count, "cambio sin guardar", "cambios sin guardar");
    drawMap(state);
  }

  // --- Guardar -------------------------------------------------------------------------------------------------------
  function reasonField(example) { return '<label class="block text-xs font-bold text-on-surface">Motivo *<input name="motivo" maxlength="300" autocomplete="off" class="mt-1.5 ' + FIELD + '" placeholder="' + esc(example) + '"></label>'; }
  function send(state, values, title, html, button, prepare) {
    return window.Swal.fire({
      title: title, width: 600, html: '<div class="space-y-4 text-left" data-routes-form>' + html + "</div>", showCancelButton: true, confirmButtonText: button, cancelButtonText: "Cancelar", confirmButtonColor: "#735c00", focusConfirm: false, showLoaderOnConfirm: true,
      allowOutsideClick: function () { return !window.Swal.isLoading(); },
      didOpen: function (popup) { popup.addEventListener("input", function () { window.Swal.resetValidationMessage(); }); if (prepare) prepare(popup); },
      preConfirm: function () {
        var body = Object.assign({}, values);
        window.Swal.getPopup().querySelectorAll("[data-routes-form] [name]").forEach(function (field) { if (field.type === "checkbox" || field.type === "radio") { if (field.checked) body[field.name] = field.value; } else body[field.name] = field.value; });
        if (String(body.motivo || "").trim().length < 5) { window.Swal.showValidationMessage("Escribe el motivo en pocas palabras."); return false; }
        return post("commercial_routes_save", body).catch(function (error) { window.Swal.showValidationMessage(error.message); return false; });
      },
    }).then(function (answer) {
      if (!answer.isConfirmed || !answer.value) return false;
      if (values.op === "rutas" && !values.alinear) state.draft = {};
      load(state, answer.value.editor); state.host.saved(answer.value.mapa); refresh(state);
      toast("success", answer.value.message);
      return true;
    });
  }

  function summaryHtml(state, summary, aligning) {
    var rows = summary.cambios.map(function (item) {
      return '<tr class="border-t border-surface-container"><td class="py-1.5 pr-2 font-semibold text-on-surface">' + esc(item.nombre) + '</td><td class="py-1.5 pr-2">' + (item.antes === item.ruta ? chip(state, item.ruta) : chip(state, item.antes) + " → " + chip(state, item.ruta)) + '</td><td class="py-1.5 text-right">' + item.inmuebles + '</td><td class="py-1.5 text-right">' + item.avisos + "</td></tr>";
    }).join("");
    var others = []; summary.cambios.forEach(function (item) { item.otras.forEach(function (other) { others.push("#" + other.codigo + " (" + item.nombre + ", va por la " + label(other.ruta) + ")"); }); });
    return '<div class="max-h-56 overflow-y-auto"><table class="w-full text-xs text-secondary"><thead><tr class="text-[11px]"><th class="text-left pb-1">Barrio</th><th class="text-left pb-1">Ruta</th><th class="text-right pb-1">Inmuebles</th><th class="text-right pb-1">Avisos</th></tr></thead><tbody>' + rows + "</tbody></table></div>"
      + (summary.rutas.length ? '<div class="rounded-2xl bg-surface-container-low p-3 space-y-1 text-xs"><p class="font-bold text-on-surface">Así quedan las rutas</p>' + summary.rutas.map(function (route) { return '<p class="flex items-center justify-between gap-2 text-secondary">' + chip(state, route.id) + "<span>" + (route.barrios_antes === route.barrios_despues ? "" : route.barrios_antes + " → <strong class=\"text-on-surface\">" + route.barrios_despues + "</strong> barrios · ") + route.antes + (route.antes === route.despues ? "" : ' → <strong class="text-on-surface">' + route.despues + "</strong>") + " avisos</span></p>"; }).join("") + "</div>" : "")
      + (others.length && !aligning ? '<label class="flex items-start gap-2 text-xs text-on-surface rounded-2xl bg-surface-container-low p-3 cursor-pointer"><input type="checkbox" name="otras" value="1" class="mt-0.5 accent-primary"><span><strong>Pasar también ' + plural(others.length, "inmueble que hoy va", "inmuebles que hoy van") + ' por otra ruta.</strong><span class="block text-secondary mt-0.5">' + esc(others.slice(0, 8).join(", ")) + (others.length > 8 ? " y " + (others.length - 8) + " más" : "") + "</span></span></label>" : "")
      + '<p class="text-[11px] text-secondary">Los avisos y retoques ya registrados conservan la ruta de ese día. Se puede deshacer desde el Historial.</p>';
  }
  function review(state, changes, aligning) {
    var values = { op: "rutas", cambios: JSON.stringify(changes) };
    if (aligning) { values.otras = "1"; values.alinear = "1"; }
    var ask = function () { return post("commercial_routes_preview", values); };
    var button = state.box.querySelector("[data-routes-save]"); button.disabled = true;
    ask().then(function (data) {
      return send(state, values, aligning ? "¿Pasar estos inmuebles?" : "Revisa antes de guardar", '<div data-routes-summary class="space-y-3">' + summaryHtml(state, data.resumen, aligning) + "</div>" + reasonField("Por ejemplo: queda de paso en ese recorrido"), "Guardar");
    }).catch(function (error) { window.Swal.fire({ icon: "error", title: "No se pudo revisar", text: error.message }); }).then(function () { button.disabled = false; });
  }

  function place(state, lngLat) {
    var row = state.byId[state.placing];
    savePoint(state, row, lngLat.lat, lngLat.lng, "Punto marcado en el mapa").then(function (done) { if (done) { state.placing = 0; refresh(state); } });
  }
  function savePoint(state, row, lat, lng, how) {
    return send(state, { op: "ubicacion", id: row.id, lat: lat, lng: lng }, "¿Guardar aquí " + esc(row.nombre) + "?", '<p class="text-xs text-secondary">' + esc(how) + ": " + lat.toFixed(5) + ", " + lng.toFixed(5) + ". Cambia el punto del barrio en el catálogo. Los inmuebles conservan el suyo.</p>" + reasonField("Por ejemplo: verificado en el mapa de la Alcaldía"), "Guardar");
  }
  function owner(state, id) {
    var route = state.routes[id];
    send(state, { op: "responsable", ruta: id }, "Responsable de la " + esc(label(route.nombre)), '<p class="text-xs text-secondary">Es quien responde por los avisos de la ruta. No cambia el consultor/a de los inmuebles.</p><label class="block text-xs font-bold text-on-surface">Responsable<select name="persona" class="mt-1.5 ' + FIELD + '"><option value="">Sin responsable</option>' + state.data.personas.map(function (person) { return '<option value="' + esc(person.id) + '"' + (route.responsable && route.responsable.id === person.id ? " selected" : "") + ">" + esc(person.nombre) + "</option>"; }).join("") + "</select></label>" + reasonField("Por ejemplo: recorre esta ruta desde enero"), "Guardar");
  }
  function merge(state, index) {
    var rows = state.data.repetidos[index].ids.map(function (id) { return state.byId[id]; }).slice(0, 2);
    // Queda, por defecto, el que tiene ruta; si no, el escrito con tilde.
    var first = rows[1].ruta && !rows[0].ruta ? 1 : (rows[0].nombre === fold(rows[0].nombre) || !/[^\u0000-\u007f]/.test(rows[0].nombre)) && /[^\u0000-\u007f]/.test(rows[1].nombre) ? 1 : 0;
    send(state, { op: "unir" }, "Unir barrios repetidos", '<p class="text-xs text-secondary">El otro registro sale del catálogo y sus inmuebles toman el nombre y la ruta del que queda. Las tareas, llamadas y avisos de antes no cambian.</p><fieldset class="space-y-2"><legend class="text-xs font-bold text-on-surface mb-1.5">¿Cuál queda? *</legend>'
      + rows.map(function (row, i) { return '<label class="flex items-start gap-2 text-xs text-on-surface rounded-2xl bg-surface-container-low p-3 cursor-pointer"><input type="radio" name="queda" value="' + row.id + '"' + (i === first ? " checked" : "") + ' class="mt-0.5 accent-primary"><span><strong>' + esc(row.nombre) + '</strong><span class="block text-secondary">Registro ' + row.id + " · " + esc(routeName(state, row.ruta)) + " · " + plural(row.inmuebles, "inmueble", "inmuebles") + "</span></span></label>"; }).join("") + '<input type="hidden" name="sobra" value="' + rows[1 - first].id + '"></fieldset>' + reasonField("Por ejemplo: es República del Líbano, verificado con su dirección"), "Unir", function (popup) {
      popup.addEventListener("change", function (event) { if (event.target.name === "queda") popup.querySelector("[name=sobra]").value = String(Number(event.target.value) === rows[0].id ? rows[1].id : rows[0].id); });
    });
  }
  function coverage(state, row, out) {
    send(state, { op: "cobertura", id: row.id, fuera: out ? "1" : "" }, out ? "¿" + esc(row.nombre) + " está fuera de cobertura?" : "¿Volver a incluir " + esc(row.nombre) + "?", '<p class="text-xs text-secondary">' + (out ? "Deja de salir entre los barrios sin ruta. No borra el barrio ni sus inmuebles." : "Vuelve a la lista de barrios sin ruta.") + "</p>" + reasonField(out ? "Por ejemplo: es otro municipio y no lo atendemos" : "Por ejemplo: ya hay inmuebles allí"), "Guardar");
  }
  function history(state) {
    post("commercial_routes_history", {}).then(function (data) {
      window.Swal.fire({
        title: "Historial de rutas", width: 720, showConfirmButton: false, showCloseButton: true,
        html: data.historial.length ? '<div class="text-left divide-y divide-surface-container">' + data.historial.map(function (item) {
          return '<div class="py-3 flex items-start justify-between gap-3 text-xs" data-routes-batch="' + esc(item.lote) + '"><div class="min-w-0"><p class="text-secondary">' + esc(item.fecha + " · " + item.quien) + (item.vuelta ? " · Se deshizo un cambio" : "") + "</p>" + item.lineas.slice(0, 5).map(function (line) { return '<p class="font-semibold text-on-surface">' + esc(line) + "</p>"; }).join("") + (item.lineas.length > 5 ? '<p class="text-secondary">y ' + (item.lineas.length - 5) + " más</p>" : "")
            + '<p class="text-secondary">' + esc(item.motivo) + (item.inmuebles ? ". " + plural(item.inmuebles, "inmueble cambió", "inmuebles cambiaron") : "") + "</p></div>"
            + (item.vuelta ? "" : item.deshecho ? '<span class="shrink-0 px-2.5 py-1 rounded-full bg-surface-container text-secondary font-semibold">Deshecho</span>' : '<button type="button" class="shrink-0 ' + PLAIN + '" data-routes-undo="' + esc(item.lote) + '">Deshacer</button>') + "</div>";
        }).join("") + "</div>" : '<p class="text-sm text-secondary">Todavía no se ha cambiado ninguna ruta.</p>',
        didOpen: function (popup) { popup.addEventListener("click", function (event) { var button = event.target.closest("[data-routes-undo]"); if (button) send(state, { op: "deshacer", lote: button.getAttribute("data-routes-undo") }, "¿Deshacer este cambio?", '<p class="text-xs text-secondary">Los barrios y los inmuebles que cambiaron en ese guardado vuelven a como estaban. Lo que se movió después no se toca.</p>' + reasonField("Por ejemplo: se asignó por error"), "Deshacer"); }); },
      });
    }).catch(function (error) { window.Swal.fire({ icon: "error", title: "No se pudo abrir", text: error.message }); });
  }

  // --- Arranque ------------------------------------------------------------------------------------------------------
  function frame() {
    return '<div class="' + CARD + ' p-6 space-y-4"><div class="flex flex-wrap items-start justify-between gap-3"><div class="flex items-start gap-3"><span class="scm-head-icon w-11 h-11 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[22px]" aria-hidden="true">edit_road</span></span><div><h2 class="text-lg font-bold text-on-surface">Editar rutas de avisos</h2><p class="text-xs text-secondary mt-0.5">Elige una ruta y toca sus barrios. Nada cambia hasta que lo revisas y lo guardas. Vale para todo el equipo.</p></div></div>'
      + '<div class="flex flex-wrap gap-2"><button type="button" class="' + PLAIN + '" data-routes-history>' + icon("history") + 'Historial</button><button type="button" class="' + PLAIN + '" data-routes-close>' + icon("arrow_back") + "Volver al mapa</button></div></div>"
      + '<div class="flex flex-wrap gap-2" role="group" aria-label="Ruta para pintar" data-routes-brushes></div><p class="text-xs text-secondary" role="status" data-routes-hint></p></div>'
      + '<div class="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_400px] gap-4"><div class="relative ' + CARD + ' overflow-hidden" style="height:min(74vh,720px);min-height:420px"><div class="w-full h-full" data-routes-canvas role="region" aria-label="Mapa para asignar barrios a rutas"></div><p class="absolute inset-x-0 top-4 text-center text-xs text-secondary" data-routes-loading>Cargando el mapa…</p></div>'
      + '<div class="' + CARD + ' p-4 flex flex-col gap-3" style="height:min(74vh,720px);min-height:420px"><div class="flex flex-wrap gap-1.5" role="tablist" data-routes-tabs></div><div class="flex-1 min-h-0 overflow-y-auto space-y-3 pr-1" data-routes-body></div>'
      + '<div class="flex items-center justify-between gap-2 pt-3 border-t border-surface-container" data-routes-bar style="display:none"><p class="text-xs font-semibold text-on-surface" data-routes-count></p><div class="flex gap-2"><button type="button" class="' + PLAIN + '" data-routes-discard>Descartar</button><button type="button" class="' + PRIMARY + '" data-routes-save>Revisar y guardar</button></div></div></div></div>';
  }
  function leave(state) {
    var go = function () { state.draft = {}; state.placing = 0; state.host.close(); };
    if (!drafts(state).length) { go(); return; }
    window.Swal.fire({ icon: "warning", title: "Hay cambios sin guardar", text: "Si vuelves al mapa, se pierden.", showCancelButton: true, confirmButtonText: "Salir sin guardar", cancelButtonText: "Seguir editando", confirmButtonColor: "#735c00" }).then(function (answer) { if (answer.isConfirmed) go(); });
  }
  function bind(state) {
    var act = {
      brush: function (value) { state.brush = Number(value); state.placing = 0; }, tab: function (value) { state.tab = value; state.query = ""; state.box.querySelector("[data-routes-body]").scrollTop = 0; },
      drop: function (value) { delete state.draft[value]; }, discard: function () { state.draft = {}; }, "place-cancel": function () { state.placing = 0; },
      agree: function () { agreed(state).forEach(function (row) { state.draft[row.id] = state.data.sugerencias[row.id].gerencia; }); },
      accept: function (value, node) { var id = Number(node.getAttribute("data-route")); if (state.draft[value] === id) delete state.draft[value]; else state.draft[value] = id; },
      place: function (value) { state.placing = Number(value); if (state.byId[value].lat !== null) flyTo(state, state.byId[value]); state.box.scrollIntoView({ behavior: "smooth", block: "start" }); },
    };
    var open = {
      paint: function (value) { if (state.choice) state.choice.remove(); paint(state, Number(value)); }, fly: function (value) { flyTo(state, state.byId[value]); }, close: function () { leave(state); }, history: function () { history(state); }, owner: function (value) { owner(state, Number(value)); }, merge: function (value) { merge(state, Number(value)); },
      outside: function (value) { coverage(state, state.byId[value], true); }, inside: function (value) { coverage(state, state.byId[value], false); },
      center: function (value) { var row = state.byId[value], at = state.anchors[row.poligono]; savePoint(state, row, at[1], at[0], "Centro del barrio en el mapa oficial"); },
      align: function (value) { review(state, [{ id: Number(value), antes: state.byId[value].ruta, ruta: state.byId[value].ruta }], true); },
      save: function () { review(state, drafts(state).map(function (id) { return { id: id, antes: state.byId[id].ruta, ruta: state.draft[id] }; }), false); },
    };
    state.box.addEventListener("click", function (event) {
      var node = event.target.closest("button");
      if (!node || node.disabled || !state.data) { if (node && node.hasAttribute("data-routes-close")) state.host.close(); return; }
      Array.prototype.some.call(node.attributes, function (attribute) {
        var name = attribute.name.replace("data-routes-", "");
        if (attribute.name.indexOf("data-routes-") !== 0) return false;
        if (act[name]) { act[name](attribute.value, node); refresh(state); return true; }
        if (open[name]) { open[name](attribute.value); return true; }
        return false;
      });
    });
    state.box.addEventListener("input", function (event) { if (event.target.matches("[data-routes-search]")) { state.query = event.target.value; refresh(state); } });
    state.box.addEventListener("change", function (event) {
      if (!event.target.matches("[data-routes-choose]")) return;
      var id = event.target.getAttribute("data-routes-choose");
      if (event.target.value) state.draft[id] = Number(event.target.value); else delete state.draft[id];
      refresh(state);
    });
  }
  window.addEventListener("beforeunload", function (event) { if (current && document.contains(current.box) && !current.box.hidden && drafts(current).length) { event.preventDefault(); event.returnValue = ""; } });

  window.SCMRoutesEditor = {
    post: post,
    /** @param host lo que presta commercial-property-map.js: geo, library, style, start, geometría, saved(mapa) y close() */
    open: function (box, host) {
      var state = box.scmRoutes;
      if (!state) {
        state = box.scmRoutes = { box: box, draft: {}, brush: -1, tab: "sin", query: "", placing: 0, anchors: {}, ready: false, data: null };
        box.innerHTML = frame();
        bind(state);
        host.geo.features.forEach(function (feature) { state.anchors[feature.properties.codigo] = host.anchorOf(host.polygonsOf(feature.geometry)); });
      }
      state.host = host; current = state;
      var body = box.querySelector("[data-routes-body]");
      if (!state.data) body.innerHTML = '<p class="text-xs text-secondary">Cargando los barrios…</p>';
      post("commercial_routes_load", {}).then(function (data) {
        load(state, data.editor); refresh(state);
        if (state.map) state.map.resize(); else mount(state);
      }).catch(function (error) { body.innerHTML = '<p class="text-xs text-error" role="alert">' + esc(error.message) + "</p>"; });
    },
  };
})();
