/*
 * Herramientas › Inteligencia inmobiliaria › Mapa de barrios 3D (CommercialPropertyMapView, datos de PropertyMapService).
 *
 * Mapa de Cartagena en 3D con MapLibre GL (código abierto, sin llave) sobre el mapa base de OpenFreeMap (OpenStreetMap):
 *  - cada barrio o corregimiento (public/assets/data/cartagena-barrios.geojson, Observatorio IDACCC, CC BY 4.0) se pinta
 *    más fuerte entre más inmuebles tiene;
 *  - en su centro, una columna apilada con un color por categoría (arriendo públicos, arrendados, venta, arriendo o venta):
 *    la altura es el número de inmuebles;
 *  - cada inmueble es un punto de su color (los que no tienen coordenadas, en el centro de su barrio, como aproximados);
 *  - los edificios del mapa base en 3D al acercarse.
 * Al tocar un barrio o su columna, el panel de la derecha muestra sus cifras y sus inmuebles con su ficha (el popup de
 * Inmuebles, data-commercial-property-detail, sin salir de aquí). La librería se carga solo al abrir la pestaña.
 */
(function () {
  "use strict";

  var LIB_JS = "https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.js";
  var LIB_CSS = "https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.css";
  var STYLE = "https://tiles.openfreemap.org/styles/positron";
  var START = { center: [-75.515, 10.392], zoom: 12.15, pitch: 60, bearing: -18 };
  var COLUMN_RADIUS = 210; // metros
  var COLUMN_HEIGHT = 1800; // metros de la columna del barrio con más inmuebles
  var MONTHS = ["ene", "feb", "mar", "abr", "may", "jun", "jul", "ago", "sep", "oct", "nov", "dic"];
  var libPromise = null;
  var geoCache = {};
  var instances = [];

  function esc(value) {
    return String(value == null ? "" : value).replace(/[&<>"']/g, function (ch) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[ch];
    });
  }

  function fold(value) {
    return String(value || "").toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/[^a-z0-9]+/g, " ").trim();
  }

  function number(value) {
    return Number(value || 0).toLocaleString("es-CO");
  }

  function loadLibrary() {
    if (window.maplibregl) return Promise.resolve(window.maplibregl);
    if (libPromise) return libPromise;
    libPromise = new Promise(function (resolve, reject) {
      if (!document.querySelector('link[data-maplibre-css]')) {
        var link = document.createElement("link");
        link.rel = "stylesheet"; link.href = LIB_CSS; link.setAttribute("data-maplibre-css", "");
        document.head.appendChild(link);
      }
      var script = document.createElement("script");
      script.src = LIB_JS; script.async = true;
      script.onload = function () { window.maplibregl ? resolve(window.maplibregl) : reject(new Error("MapLibre no cargó")); };
      script.onerror = function () { libPromise = null; reject(new Error("MapLibre no cargó")); };
      document.head.appendChild(script);
    });
    return libPromise;
  }

  function loadGeo(url) {
    if (!geoCache[url]) {
      geoCache[url] = fetch(url, { credentials: "same-origin" }).then(function (response) {
        if (!response.ok) throw new Error("No se pudo leer el mapa de barrios");
        return response.json();
      }).catch(function (error) { delete geoCache[url]; throw error; });
    }
    return geoCache[url];
  }

  // --- Geometría -------------------------------------------------------------------------------------------------
  function polygonsOf(geometry) {
    if (!geometry) return [];
    return geometry.type === "MultiPolygon" ? geometry.coordinates : [geometry.coordinates];
  }

  function inRing(x, y, ring) {
    var inside = false;
    for (var i = 0, j = ring.length - 1; i < ring.length; j = i++) {
      var xi = ring[i][0], yi = ring[i][1], xj = ring[j][0], yj = ring[j][1];
      if ((yi > y) !== (yj > y) && x < (xj - xi) * (y - yi) / ((yj - yi) || 1e-12) + xi) inside = !inside;
    }
    return inside;
  }

  function ringCentroid(ring) {
    var area = 0, cx = 0, cy = 0;
    for (var i = 0, j = ring.length - 1; i < ring.length; j = i++) {
      var cross = ring[j][0] * ring[i][1] - ring[i][0] * ring[j][1];
      area += cross; cx += (ring[j][0] + ring[i][0]) * cross; cy += (ring[j][1] + ring[i][1]) * cross;
    }
    if (Math.abs(area) < 1e-14) return { point: ring[0], area: 0 };
    return { point: [cx / (3 * area), cy / (3 * area)], area: Math.abs(area / 2) };
  }

  function bboxOf(points) {
    var box = [Infinity, Infinity, -Infinity, -Infinity];
    points.forEach(function (p) { box[0] = Math.min(box[0], p[0]); box[1] = Math.min(box[1], p[1]); box[2] = Math.max(box[2], p[0]); box[3] = Math.max(box[3], p[1]); });
    return box;
  }

  /** Punto dentro del barrio para su columna: el centro de su polígono mayor o, si cae fuera (forma de C), el punto de una rejilla dentro más cercano a él. */
  function anchorOf(polygons) {
    var best = null;
    polygons.forEach(function (polygon) {
      var c = ringCentroid(polygon[0]);
      if (!best || c.area > best.area) best = { area: c.area, point: c.point, ring: polygon[0] };
    });
    if (!best) return null;
    if (inRing(best.point[0], best.point[1], best.ring)) return best.point;
    var box = bboxOf(best.ring), pick = null, distance = Infinity;
    for (var i = 1; i < 12; i++) {
      for (var j = 1; j < 12; j++) {
        var x = box[0] + (box[2] - box[0]) * i / 12, y = box[1] + (box[3] - box[1]) * j / 12;
        if (!inRing(x, y, best.ring)) continue;
        var d = Math.pow(x - best.point[0], 2) + Math.pow(y - best.point[1], 2);
        if (d < distance) { distance = d; pick = [x, y]; }
      }
    }
    return pick || best.ring[0];
  }

  function circle(center, meters, steps) {
    var ring = [], dx = meters / (111320 * Math.cos(center[1] * Math.PI / 180)), dy = meters / 110540;
    for (var i = 0; i <= steps; i++) {
      var angle = (i % steps) / steps * Math.PI * 2;
      ring.push([center[0] + dx * Math.cos(angle), center[1] + dy * Math.sin(angle)]);
    }
    return [ring];
  }

  /** Posición fija alrededor del centro del barrio para los inmuebles sin coordenadas (espiral, sin azar). */
  function spiral(center, index) {
    var angle = index * 2.399963, radius = 35 + 18 * Math.sqrt(index);
    return [center[0] + radius * Math.cos(angle) / (111320 * Math.cos(center[1] * Math.PI / 180)), center[1] + radius * Math.sin(angle) / 110540];
  }

  // --- Datos -----------------------------------------------------------------------------------------------------
  /** Grupos del mapa: cada barrio del GeoJSON y, para lo que queda fuera, una zona por el barrio escrito (Turbaco…). */
  function buildGroups(geo, rows) {
    var groups = {}, order = [];
    (geo.features || []).forEach(function (feature) {
      var p = feature.properties || {}, polygons = polygonsOf(feature.geometry);
      var all = []; polygons.forEach(function (polygon) { all = all.concat(polygon[0]); });
      groups[p.codigo] = { key: p.codigo, name: p.nombre, area: p.localidad || (p.corregimiento ? "Corregimiento" : ""), polygon: true, anchor: anchorOf(polygons), bbox: all.length ? bboxOf(all) : null };
      order.push(p.codigo);
    });
    var zones = {};
    rows.forEach(function (row) {
      if (row.n) { row.g = groups[row.n] ? row.n : ""; return; }
      if (row.y === null || row.y === undefined) { row.g = ""; return; }
      var key = "zona:" + (fold(row.b) || "sin-barrio");
      if (!zones[key]) zones[key] = { key: key, name: row.b || "Sin barrio", area: "Fuera de los barrios de Cartagena", polygon: false, points: [] };
      zones[key].points.push([row.x, row.y]);
      row.g = key;
    });
    Object.keys(zones).forEach(function (key) {
      var zone = zones[key], sx = 0, sy = 0;
      zone.points.forEach(function (p) { sx += p[0]; sy += p[1]; });
      zone.anchor = [sx / zone.points.length, sy / zone.points.length];
      zone.bbox = bboxOf(zone.points);
      groups[key] = zone; order.push(key);
    });
    // Los inmuebles sin coordenadas van alrededor del centro de su barrio (aproximados).
    var spread = {};
    rows.forEach(function (row) {
      row.lng = row.x; row.lat = row.y; row.approx = false;
      if ((row.y === null || row.y === undefined) && row.g && groups[row.g] && groups[row.g].anchor) {
        spread[row.g] = (spread[row.g] || 0) + 1;
        var point = spiral(groups[row.g].anchor, spread[row.g]);
        row.lng = point[0]; row.lat = point[1]; row.approx = true;
      }
    });
    return { groups: groups, order: order };
  }

  function visibleRows(state) {
    return state.rows.filter(function (row) {
      return state.categories[row.k] && (!state.mine || row.m);
    });
  }

  function aggregate(state) {
    var counts = {};
    visibleRows(state).forEach(function (row) {
      if (!row.g) return;
      var c = counts[row.g] || (counts[row.g] = { total: 0, by: {} });
      c.total++; c.by[row.k] = (c.by[row.k] || 0) + 1;
    });
    return counts;
  }

  // --- Panel -----------------------------------------------------------------------------------------------------
  function stackBar(state, by, total) {
    if (!total) return "";
    return '<span class="flex h-2 w-full rounded-full overflow-hidden bg-surface-container" aria-hidden="true">' + Object.keys(state.categoryInfo).map(function (key) {
      var value = by[key] || 0;
      return value ? '<span style="width:' + (value / total * 100).toFixed(2) + "%;background:" + esc(state.categoryInfo[key].color) + '"></span>' : "";
    }).join("") + "</span>";
  }

  function renderSummary(state) {
    var counts = aggregate(state), keys = Object.keys(counts).sort(function (a, b) { return counts[b].total - counts[a].total; });
    var html = '<div><h2 class="text-sm font-bold text-on-surface">Barrios con más inmuebles</h2><p class="text-[11px] text-secondary mt-0.5">' + number(keys.length) + (keys.length === 1 ? " barrio o zona" : " barrios y zonas") + ' con inmuebles. Toca uno en la lista o en el mapa para ver su detalle.</p></div>';
    if (!keys.length) return html + '<div class="p-6 rounded-2xl bg-surface-container-low text-center space-y-1"><span class="material-symbols-outlined text-[32px] text-secondary" aria-hidden="true">location_off</span><p class="text-xs font-semibold text-on-surface">No hay inmuebles con estos filtros.</p></div>';
    html += '<ol class="space-y-1.5">';
    keys.slice(0, 40).forEach(function (key, index) {
      var group = state.groups[key], c = counts[key];
      html += '<li><button type="button" class="w-full text-left px-3 py-2 rounded-xl hover:bg-surface-container-low transition-colors cursor-pointer space-y-1.5" data-property-map-group="' + esc(key) + '">'
        + '<span class="flex items-center justify-between gap-2"><span class="text-xs font-semibold text-on-surface truncate"><span class="text-secondary">' + (index + 1) + '.</span> ' + esc(group.name) + (group.polygon ? "" : ' <span class="text-[10px] font-normal text-secondary">(fuera de Cartagena)</span>') + '</span><span class="px-2 py-0.5 rounded-full bg-inverse-surface text-on-secondary text-[11px] font-bold">' + number(c.total) + "</span></span>"
        + stackBar(state, c.by, c.total) + "</button></li>";
    });
    return html + "</ol>" + (keys.length > 40 ? '<p class="text-[11px] text-secondary">Y ' + number(keys.length - 40) + " más: búscalos por nombre o tócalos en el mapa.</p>" : "");
  }

  function untilText(time) {
    if (!time) return "";
    var date = new Date(time * 1000);
    return "Contrato hasta " + MONTHS[date.getMonth()] + " " + date.getFullYear();
  }

  function renderDetail(state, key) {
    var group = state.groups[key];
    if (!group) return renderSummary(state);
    var rows = visibleRows(state).filter(function (row) { return row.g === key; });
    var by = {}; rows.forEach(function (row) { by[row.k] = (by[row.k] || 0) + 1; });
    var rentPublic = by.arriendo || 0, leased = by.arrendado || 0;
    var html = '<button type="button" class="inline-flex items-center gap-1 text-xs font-semibold text-primary hover:underline cursor-pointer" data-property-map-back><span class="material-symbols-outlined text-[16px]" aria-hidden="true">arrow_back</span>Todos los barrios</button>'
      + '<div><div class="flex items-center gap-2 flex-wrap"><h2 class="text-base font-bold text-on-surface">' + esc(group.name) + '</h2><span class="px-2.5 py-0.5 rounded-full bg-primary-container text-on-surface text-[11px] font-bold">' + number(rows.length) + (rows.length === 1 ? " inmueble" : " inmuebles") + "</span></div>"
      + (group.area ? '<p class="text-[11px] text-secondary mt-0.5">' + esc(group.area) + "</p>" : "") + "</div>";
    html += '<ul class="space-y-1.5">' + Object.keys(state.categoryInfo).map(function (cat) {
      return '<li class="flex items-center justify-between gap-2 text-xs"><span class="flex items-center gap-2 text-on-surface"><span class="w-2.5 h-2.5 rounded-full" style="background:' + esc(state.categoryInfo[cat].color) + '" aria-hidden="true"></span>' + esc(state.categoryInfo[cat].label) + '</span><span class="font-bold text-on-surface">' + number(by[cat] || 0) + "</span></li>";
    }).join("") + "</ul>" + stackBar(state, by, rows.length);
    if (rentPublic + leased > 0 && state.categories.arriendo && state.categories.arrendado) {
      html += '<p class="text-[11px] text-secondary rounded-xl bg-surface-container-low p-3">En arriendo: <strong class="text-on-surface">' + number(leased) + "</strong> arrendados y <strong class=\"text-on-surface\">" + number(rentPublic) + "</strong> disponibles (" + Math.round(leased / (rentPublic + leased) * 100) + " % ocupado).</p>";
    }
    Object.keys(state.categoryInfo).forEach(function (cat) {
      var list = rows.filter(function (row) { return row.k === cat; });
      if (!list.length) return;
      html += '<section class="space-y-1"><h3 class="text-[11px] font-bold uppercase tracking-wider text-secondary flex items-center gap-1.5"><span class="w-2 h-2 rounded-full" style="background:' + esc(state.categoryInfo[cat].color) + '" aria-hidden="true"></span>' + esc(state.categoryInfo[cat].label) + "</h3><ul class=\"divide-y divide-surface-container\">";
      list.slice(0, 80).forEach(function (row) {
        var meta = [row.t, row.k === "arrendado" ? untilText(row.h) : row.p].filter(Boolean).join(" · ");
        html += '<li class="py-1.5 flex items-start justify-between gap-2"><span class="min-w-0"><button type="button" class="font-bold text-primary hover:underline cursor-pointer text-xs" data-commercial-property-detail="' + esc(row.c) + '" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información y las fotos del inmueble.">#' + esc(row.c) + "</button>"
          + (meta ? ' <span class="text-[11px] text-secondary">' + esc(meta) + "</span>" : "")
          + (row.f ? '<span class="block text-[11px] text-secondary truncate">' + esc(row.f) + "</span>" : "") + "</span>"
          + (row.o ? '<span class="shrink-0 px-2 py-0.5 rounded-full bg-surface-container text-[10px] font-semibold text-on-surface" title="El contrato sigue entregado, pero el inmueble está publicado">También publicado</span>' : "")
          + (row.approx ? '<span class="shrink-0 px-2 py-0.5 rounded-full bg-surface-container text-[10px] font-semibold text-secondary" title="No tiene coordenadas: se muestra en el centro del barrio">Aprox.</span>' : "") + "</li>";
      });
      if (list.length > 80) html += '<li class="py-1.5 text-[11px] text-secondary">Y ' + number(list.length - 80) + " más.</li>";
      html += "</ul></section>";
    });
    return html;
  }

  function renderPanel(state) {
    state.panel.innerHTML = state.selected ? renderDetail(state, state.selected) : renderSummary(state);
  }

  function renderCounts(state) {
    var totals = {};
    state.rows.forEach(function (row) { if (!state.mine || row.m) totals[row.k] = (totals[row.k] || 0) + 1; });
    state.section.querySelectorAll("[data-property-map-count]").forEach(function (node) {
      node.textContent = number(totals[node.getAttribute("data-property-map-count")] || 0);
    });
  }

  function renderOptions(state) {
    var counts = aggregate(state), options = state.section.querySelector("[data-property-map-options]");
    if (!options) return;
    options.innerHTML = state.order.filter(function (key) { return counts[key]; }).map(function (key) {
      return '<option value="' + esc(state.groups[key].name) + '">' + esc(number(counts[key].total) + " inmuebles") + "</option>";
    }).join("");
  }

  // --- Mapa ------------------------------------------------------------------------------------------------------
  function barriosData(state, geo, counts) {
    var max = 1;
    Object.keys(counts).forEach(function (key) { if (state.groups[key].polygon) max = Math.max(max, counts[key].total); });
    return {
      type: "FeatureCollection",
      features: (geo.features || []).map(function (feature) {
        var key = feature.properties.codigo, c = counts[key];
        return { type: "Feature", geometry: feature.geometry, properties: { codigo: key, nombre: feature.properties.nombre, total: c ? c.total : 0, nivel: c ? c.total / max : 0 } };
      }),
    };
  }

  function columnsData(state, counts) {
    var max = 1, features = [];
    Object.keys(counts).forEach(function (key) { max = Math.max(max, counts[key].total); });
    var unit = COLUMN_HEIGHT / max;
    Object.keys(counts).forEach(function (key) {
      var group = state.groups[key];
      if (!group || !group.anchor) return;
      var shape = circle(group.anchor, COLUMN_RADIUS, 20), base = 0;
      Object.keys(state.categoryInfo).forEach(function (cat) {
        var value = counts[key].by[cat] || 0;
        if (!value) return;
        var top = base + Math.max(value * unit, 30);
        features.push({ type: "Feature", geometry: { type: "Polygon", coordinates: shape }, properties: { g: key, k: cat, color: state.categoryInfo[cat].color, base: base, top: top } });
        base = top;
      });
    });
    return { type: "FeatureCollection", features: features };
  }

  function pointsData(state) {
    return {
      type: "FeatureCollection",
      features: visibleRows(state).filter(function (row) { return row.lat !== null && row.lat !== undefined; }).map(function (row) {
        return { type: "Feature", geometry: { type: "Point", coordinates: [row.lng, row.lat] }, properties: { c: row.c, k: row.k, g: row.g, color: state.categoryInfo[row.k].color, approx: row.approx ? 1 : 0 } };
      }),
    };
  }

  function refreshMap(state) {
    if (!state.map || !state.mapReady) return;
    var counts = aggregate(state);
    state.map.getSource("barrios").setData(barriosData(state, state.geo, counts));
    state.map.getSource("columnas").setData(columnsData(state, counts));
    state.map.getSource("inmuebles").setData(pointsData(state));
  }

  function refreshAll(state) {
    renderCounts(state);
    renderOptions(state);
    renderPanel(state);
    refreshMap(state);
  }

  function select(state, key, fly) {
    if (state.map && state.mapReady && state.selected && state.groups[state.selected] && state.groups[state.selected].polygon) {
      state.map.setFeatureState({ source: "barrios", id: state.selected }, { selected: false });
    }
    state.selected = key && state.groups[key] ? key : "";
    renderPanel(state);
    if (!state.map || !state.mapReady) return;
    var group = state.groups[state.selected];
    if (group && group.polygon) state.map.setFeatureState({ source: "barrios", id: state.selected }, { selected: true });
    if (group && fly && group.bbox) {
      stopRotation(state);
      state.map.fitBounds([[group.bbox[0], group.bbox[1]], [group.bbox[2], group.bbox[3]]], { padding: 70, maxZoom: 15.2, pitch: state.threeD ? 60 : 0, bearing: state.map.getBearing(), duration: 1400 });
    }
  }

  function tooltip(state, key) {
    var group = state.groups[key], c = aggregate(state)[key];
    if (!group) return "";
    var lines = Object.keys(state.categoryInfo).map(function (cat) {
      var value = c ? c.by[cat] || 0 : 0;
      return value ? '<span style="display:flex;align-items:center;gap:6px"><span style="width:8px;height:8px;border-radius:9999px;background:' + esc(state.categoryInfo[cat].color) + '"></span>' + esc(state.categoryInfo[cat].label) + ": <b>" + number(value) + "</b></span>" : "";
    }).join("");
    return '<div style="font:12px/1.45 inherit;color:#0b2e67"><b style="font-size:13px">' + esc(group.name) + "</b><br>" + (c ? lines : "Sin inmuebles") + "</div>";
  }

  function pointPopup(state, code) {
    var row = state.byCode[code];
    if (!row) return "";
    var info = state.categoryInfo[row.k];
    var meta = row.k === "arrendado" ? untilText(row.h) : row.p;
    return '<div style="font:12px/1.45 inherit;color:#0b2e67;min-width:190px">'
      + '<span style="display:inline-flex;align-items:center;gap:6px;font-weight:700"><span style="width:9px;height:9px;border-radius:9999px;background:' + esc(info.color) + '"></span>' + esc(info.label) + "</span>"
      + '<div style="margin-top:4px"><b>#' + esc(row.c) + "</b> " + esc(row.t) + (row.b ? " · " + esc(row.b) : "") + "</div>"
      + (meta ? "<div>" + esc(meta) + "</div>" : "")
      + (row.f ? '<div style="color:#4b5d8c">' + esc(row.f) + "</div>" : "")
      + (row.approx ? '<div style="color:#4b5d8c;font-size:11px">Ubicación aproximada: centro del barrio.</div>' : "")
      + '<button type="button" class="mt-2 inline-flex items-center gap-1 px-3 py-1.5 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold cursor-pointer" data-commercial-property-detail="' + esc(row.c) + '"><span class="material-symbols-outlined text-[15px]" aria-hidden="true">visibility</span>Ver ficha</button></div>';
  }

  function stopRotation(state) {
    if (!state.rotating) return;
    state.rotating = false;
    if (state.rotateFrame) cancelAnimationFrame(state.rotateFrame);
    var button = state.section.querySelector("[data-property-map-rotate]");
    if (button) button.setAttribute("aria-pressed", "false");
  }

  function startRotation(state) {
    if (!state.map || !state.mapReady) return;
    state.rotating = true;
    var button = state.section.querySelector("[data-property-map-rotate]");
    if (button) button.setAttribute("aria-pressed", "true");
    var step = function () {
      if (!state.rotating || !document.contains(state.section)) return;
      state.map.setBearing(state.map.getBearing() + 0.12);
      state.rotateFrame = requestAnimationFrame(step);
    };
    state.rotateFrame = requestAnimationFrame(step);
  }

  function setPitch(state, threeD) {
    state.threeD = threeD;
    var button = state.section.querySelector("[data-property-map-pitch]"), label = state.section.querySelector("[data-property-map-pitch-label]");
    if (button) button.setAttribute("aria-pressed", threeD ? "true" : "false");
    if (label) label.textContent = threeD ? "Ver en 2D" : "Ver en 3D";
    if (!state.map || !state.mapReady) return;
    if (!threeD) stopRotation(state);
    state.map.setLayoutProperty("columnas", "visibility", threeD ? "visible" : "none");
    state.map.easeTo({ pitch: threeD ? START.pitch : 0, bearing: threeD ? state.map.getBearing() : 0, duration: 900 });
  }

  function firstSymbolLayer(map) {
    var layers = map.getStyle().layers || [];
    for (var i = 0; i < layers.length; i++) if (layers[i].type === "symbol") return layers[i].id;
    return undefined;
  }

  function buildMap(state, maplibregl) {
    var loading = state.section.querySelector("[data-property-map-loading]");
    var failed = state.section.querySelector("[data-property-map-failed]");
    var fail = function () {
      if (state.mapReady) return;
      if (loading) loading.classList.add("hidden");
      if (failed) { failed.classList.remove("hidden"); failed.classList.add("flex"); }
    };
    var map;
    try {
      map = new maplibregl.Map({
        container: state.canvas, style: STYLE, center: START.center, zoom: START.zoom, pitch: START.pitch, bearing: START.bearing,
        maxPitch: 75, antialias: true, cooperativeGestures: false,
        attributionControl: { compact: true, customAttribution: "Barrios: IDACCC · Cartagena Cómo Vamos (CC BY 4.0)" },
      });
    } catch (error) {
      fail();
      return;
    }
    state.map = map;
    map.addControl(new maplibregl.NavigationControl({ visualizePitch: true }), "top-right");
    map.addControl(new maplibregl.FullscreenControl(), "top-right");
    map.on("error", function () { fail(); });
    ["mousedown", "touchstart", "wheel"].forEach(function (type) { map.getCanvas().addEventListener(type, function () { stopRotation(state); }, { passive: true }); });

    map.on("load", function () {
      state.mapReady = true;
      if (loading) loading.classList.add("hidden");
      var counts = aggregate(state), labels = firstSymbolLayer(map);
      map.addSource("barrios", { type: "geojson", data: barriosData(state, state.geo, counts), promoteId: "codigo" });
      map.addLayer({ id: "barrios-relleno", type: "fill", source: "barrios", paint: {
        "fill-color": ["interpolate", ["linear"], ["get", "nivel"], 0, "#eef0f5", 0.05, "#dfe3ec", 0.35, "#b8c0d3", 1, "#7d88a6"],
        "fill-opacity": ["case", ["boolean", ["feature-state", "selected"], false], 0.7, ["boolean", ["feature-state", "hover"], false], 0.6, ["==", ["get", "total"], 0], 0.25, 0.5],
      } }, labels);
      map.addLayer({ id: "barrios-borde", type: "line", source: "barrios", paint: {
        "line-color": ["case", ["boolean", ["feature-state", "selected"], false], "#0b2e67", "#4b5d8c"],
        "line-width": ["case", ["boolean", ["feature-state", "selected"], false], 3, 0.7],
        "line-opacity": ["case", ["boolean", ["feature-state", "selected"], false], 1, 0.45],
      } }, labels);
      // Edificios del mapa base (OpenMapTiles) en 3D al acercarse.
      if (map.getSource("openmaptiles")) {
        map.addLayer({ id: "edificios-3d", type: "fill-extrusion", source: "openmaptiles", "source-layer": "building", minzoom: 14.5, paint: {
          "fill-extrusion-color": "#dde3ee",
          "fill-extrusion-height": ["interpolate", ["linear"], ["zoom"], 14.5, 0, 15.5, ["coalesce", ["get", "render_height"], 8]],
          "fill-extrusion-base": ["coalesce", ["get", "render_min_height"], 0],
          "fill-extrusion-opacity": 0.75,
        } }, labels);
      }
      map.addSource("columnas", { type: "geojson", data: columnsData(state, counts) });
      map.addLayer({ id: "columnas", type: "fill-extrusion", source: "columnas", paint: {
        // Al acercarse, las columnas bajan y se aclaran para dejar ver cada inmueble y los edificios.
        "fill-extrusion-color": ["get", "color"],
        "fill-extrusion-base": ["interpolate", ["linear"], ["zoom"], 12, ["get", "base"], 14, ["*", ["get", "base"], 0.3], 15.5, ["*", ["get", "base"], 0.08]],
        "fill-extrusion-height": ["interpolate", ["linear"], ["zoom"], 12, ["get", "top"], 14, ["*", ["get", "top"], 0.3], 15.5, ["*", ["get", "top"], 0.08]],
        "fill-extrusion-opacity": ["interpolate", ["linear"], ["zoom"], 12.5, 0.92, 14.2, 0.6, 15.3, 0.15], "fill-extrusion-vertical-gradient": true,
      } });
      map.addSource("inmuebles", { type: "geojson", data: pointsData(state) });
      map.addLayer({ id: "inmuebles", type: "circle", source: "inmuebles", paint: {
        "circle-color": ["get", "color"],
        "circle-radius": ["interpolate", ["linear"], ["zoom"], 10, 1.6, 13, 3.5, 16, 7.5],
        "circle-stroke-color": "#ffffff", "circle-stroke-width": ["interpolate", ["linear"], ["zoom"], 10, 0.3, 14, 1.2],
        "circle-opacity": ["case", ["==", ["get", "approx"], 1], 0.6, 0.95],
        "circle-pitch-alignment": "map",
      } });

      var hoverTip = new maplibregl.Popup({ closeButton: false, closeOnClick: false, offset: 12, maxWidth: "260px" });
      var hovered = "";
      var clearHover = function () {
        if (hovered && state.groups[hovered] && state.groups[hovered].polygon) map.setFeatureState({ source: "barrios", id: hovered }, { hover: false });
        hovered = ""; hoverTip.remove(); map.getCanvas().style.cursor = "";
      };
      map.on("mousemove", function (event) {
        var hits = map.queryRenderedFeatures(event.point, { layers: ["inmuebles", "columnas", "barrios-relleno"] });
        if (!hits.length) { clearHover(); return; }
        map.getCanvas().style.cursor = "pointer";
        if (hits[0].layer.id === "inmuebles") { clearHover(); map.getCanvas().style.cursor = "pointer"; return; }
        var key = hits[0].layer.id === "columnas" ? hits[0].properties.g : hits[0].properties.codigo;
        if (key !== hovered) {
          if (hovered && state.groups[hovered] && state.groups[hovered].polygon) map.setFeatureState({ source: "barrios", id: hovered }, { hover: false });
          hovered = key;
          if (state.groups[key] && state.groups[key].polygon) map.setFeatureState({ source: "barrios", id: key }, { hover: true });
          hoverTip.setHTML(tooltip(state, key));
        }
        hoverTip.setLngLat(event.lngLat).addTo(map);
      });
      map.getCanvas().addEventListener("mouseleave", clearHover);
      map.on("click", function (event) {
        var hits = map.queryRenderedFeatures(event.point, { layers: ["inmuebles", "columnas", "barrios-relleno"] });
        if (!hits.length) return;
        stopRotation(state);
        if (hits[0].layer.id === "inmuebles") {
          clearHover();
          new maplibregl.Popup({ offset: 10, maxWidth: "280px" }).setLngLat(hits[0].geometry.coordinates).setHTML(pointPopup(state, hits[0].properties.c)).addTo(map);
          select(state, hits[0].properties.g, false);
          return;
        }
        select(state, hits[0].layer.id === "columnas" ? hits[0].properties.g : hits[0].properties.codigo, true);
      });
      if (!state.threeD) setPitch(state, false);
      if (state.selected) select(state, state.selected, true);
    });
  }

  // --- Arranque --------------------------------------------------------------------------------------------------
  function init(section) {
    if (section.hasAttribute("data-property-map-ready")) return;
    section.setAttribute("data-property-map-ready", "1");
    var script = section.querySelector("[data-property-map-data]");
    var payload = {};
    try { payload = JSON.parse(script ? script.textContent : "{}") || {}; } catch (error) { payload = {}; }
    var state = {
      section: section, canvas: section.querySelector("[data-property-map-canvas]"), panel: section.querySelector("[data-property-map-panel]"),
      rows: payload.rows || [], categoryInfo: payload.categories || {}, categories: {}, mine: false, selected: "", threeD: true,
      map: null, mapReady: false, rotating: false, byCode: {},
    };
    Object.keys(state.categoryInfo).forEach(function (key) { state.categories[key] = true; });
    state.rows.forEach(function (row) { state.byCode[row.c] = row; });
    instances = instances.filter(function (other) {
      if (document.contains(other.section)) return true;
      if (other.map) { try { other.map.remove(); } catch (error) { /* ya se quitó */ } }
      return false;
    });
    instances.push(state);

    section.addEventListener("click", function (event) {
      var category = event.target.closest("[data-property-map-category]");
      if (category) {
        var key = category.getAttribute("data-property-map-category");
        state.categories[key] = !state.categories[key];
        category.setAttribute("aria-pressed", state.categories[key] ? "true" : "false");
        refreshAll(state);
        return;
      }
      var group = event.target.closest("[data-property-map-group]");
      if (group) { select(state, group.getAttribute("data-property-map-group"), true); return; }
      if (event.target.closest("[data-property-map-back]")) { select(state, "", false); return; }
      if (event.target.closest("[data-property-map-pitch]")) { setPitch(state, !state.threeD); return; }
      if (event.target.closest("[data-property-map-rotate]")) { state.rotating ? stopRotation(state) : startRotation(state); return; }
      if (event.target.closest("[data-property-map-reset]")) {
        stopRotation(state);
        Object.keys(state.categories).forEach(function (key) { state.categories[key] = true; });
        section.querySelectorAll("[data-property-map-category]").forEach(function (node) { node.setAttribute("aria-pressed", "true"); });
        state.mine = false;
        var owner = section.querySelector("[data-property-map-owner]"); if (owner) owner.value = "";
        var search = section.querySelector("[data-property-map-search]"); if (search) search.value = "";
        select(state, "", false);
        refreshAll(state);
        setPitch(state, true);
        if (state.map && state.mapReady) state.map.flyTo({ center: START.center, zoom: START.zoom, pitch: START.pitch, bearing: START.bearing, duration: 1400 });
      }
    });
    var ownerSelect = section.querySelector("[data-property-map-owner]");
    if (ownerSelect) ownerSelect.addEventListener("change", function () { state.mine = ownerSelect.value === "mine"; refreshAll(state); });
    var searchInput = section.querySelector("[data-property-map-search]");
    if (searchInput) {
      var go = function () {
        var wanted = fold(searchInput.value);
        if (!wanted) return;
        var counts = aggregate(state), match = "";
        state.order.forEach(function (key) { if (!match && fold(state.groups[key].name) === wanted) match = key; });
        if (!match) state.order.forEach(function (key) { if (!match && counts[key] && fold(state.groups[key].name).indexOf(wanted) >= 0) match = key; });
        if (match) select(state, match, true);
      };
      searchInput.addEventListener("change", go);
      searchInput.addEventListener("keydown", function (event) { if (event.key === "Enter") { event.preventDefault(); go(); } });
    }

    loadGeo(payload.geojson).then(function (geo) {
      if (!document.contains(section)) return;
      state.geo = geo;
      var built = buildGroups(geo, state.rows);
      state.groups = built.groups; state.order = built.order;
      renderCounts(state); renderOptions(state); renderPanel(state);
      return loadLibrary().then(function (maplibregl) {
        if (document.contains(section)) buildMap(state, maplibregl);
      }).catch(function () {
        var loading = section.querySelector("[data-property-map-loading]"), failed = section.querySelector("[data-property-map-failed]");
        if (loading) loading.classList.add("hidden");
        if (failed) { failed.classList.remove("hidden"); failed.classList.add("flex"); }
      });
    }).catch(function () {
      state.panel.innerHTML = '<p class="text-xs text-error" role="alert">No se pudo leer el mapa de barrios. Vuelve a abrir la pestaña.</p>';
      var loading = section.querySelector("[data-property-map-loading]"), failed = section.querySelector("[data-property-map-failed]");
      if (loading) loading.classList.add("hidden");
      if (failed) { failed.classList.remove("hidden"); failed.classList.add("flex"); }
    });
  }

  function scan() {
    document.querySelectorAll("[data-commercial-property-map]:not([data-property-map-ready])").forEach(init);
  }

  scan();
  new MutationObserver(scan).observe(document.body, { childList: true, subtree: true });
})();
