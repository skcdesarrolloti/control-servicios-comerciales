/*
 * Herramientas › Inteligencia inmobiliaria › Mapa de cobertura (CommercialPropertyMapView, datos de PropertyMapService).
 *
 * Mapa de Cartagena en 3D con MapLibre GL (código abierto, sin llave) sobre el mapa base de OpenFreeMap (OpenStreetMap):
 *  - cada barrio, centro poblado o desarrollo urbanístico (public/assets/data/cartagena-barrios.geojson: territorios 2025 de
 *    MIDAS con sus viviendas DANE 2018) se pinta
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
  // Arranca en 2D (de frente); el botón «Ver en 3D» inclina el mapa y levanta las columnas.
  var START = { center: [-75.515, 10.405], zoom: 11.9, pitch: 0, bearing: 0 };
  var TILT = { pitch: 60, bearing: -18 };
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
      groups[p.codigo] = { key: p.codigo, name: p.nombre, area: p.localidad || "", kind: p.tipo || "Barrio", viviendas: Number(p.viviendas) || 0, hogares: Number(p.hogares) || 0, personas: Number(p.personas) || 0, polygon: true, anchor: anchorOf(polygons), bbox: all.length ? bboxOf(all) : null };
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

  // --- Rutas de avisos (RouteCatalog) ----------------------------------------------------------------------------
  /** Las rutas de cada barrio del mapa. Un polígono puede tener varios barrios del catálogo y, por eso, más de una ruta. */
  function applyRoutes(state) {
    var info = state.routesConfig;
    state.routeById = {};
    if (info) info.rutas.forEach(function (route) { state.routeById[route.id] = route; });
    state.order.forEach(function (key) {
      var group = state.groups[key], ids = [];
      if (info && group.polygon) (info.poligonos[key] || []).forEach(function (item) { if (item[2] && ids.indexOf(item[2]) < 0) ids.push(item[2]); });
      else if (info && info.zonas[fold(group.name)]) ids.push(info.zonas[fold(group.name)]);
      group.routes = ids.sort(function (a, b) { return a - b; });
    });
  }

  function routeLabel(name) { return /^ruta\b/i.test(name) ? name : "Ruta " + name; }

  function routeNames(state, group) {
    return group.routes.map(function (id) { return routeLabel(state.routeById[id].nombre); }).join(" y ");
  }

  function routeColor(state, group) {
    if (!group.routes.length) return "#E3E6EE";
    if (state.compare && state.compare.color(group.routes[0])) return state.compare.color(group.routes[0]);
    return group.routes.length > 1 ? "#5b6478" : state.routeById[group.routes[0]].color;
  }

  /** El número de la ruta en el centro de cada barrio: el color nunca va solo. */
  function routeLabels(state) {
    return { type: "FeatureCollection", features: state.metric !== "rutas" ? [] : state.order.filter(function (key) { return state.groups[key].polygon && state.groups[key].routes.length && inScope(state, key); }).map(function (key) {
      var group = state.groups[key];
      return { type: "Feature", geometry: { type: "Point", coordinates: group.anchor }, properties: { t: group.routes.map(function (id) { return state.routeById[id].nombre; }).join("·") } };
    }) };
  }

  /** Cuántos barrios del catálogo lleva cada ruta; en 0, los que no tienen, los mismos del editor. */
  function routeBarrios(info) {
    var barrios = { 0: Number(info.sin_ruta) || 0 };
    Object.keys(info.poligonos).forEach(function (key) { info.poligonos[key].forEach(function (item) { if (item[2]) barrios[item[2]] = (barrios[item[2]] || 0) + 1; }); });
    Object.keys(info.zonas).forEach(function (name) { barrios[info.zonas[name]] = (barrios[info.zonas[name]] || 0) + 1; });
    return barrios;
  }

  /** Los inmuebles con los demás filtros, sin mirar la ruta elegida: cada ruta cuenta lo suyo aunque se esté viendo otra. */
  function rowsOfAllRoutes(state) {
    var chosen = state.route; state.route = "";
    var rows = visibleRows(state);
    state.route = chosen;
    return rows;
  }

  function routesOf(state, row) { return row.g ? state.groups[row.g].routes : []; }

  /** Cómo va cada ruta (commercial-routes-compare.js): le entrega lo que pasa los filtros y vuelve a pintar cuando se pide otra cifra. */
  function compareRoutes(state) {
    var box = state.section.querySelector("[data-property-map-routes-compare]"), on = state.metric === "rutas" && !!box && !!window.SCMRoutesCompare;
    if (box) box.hidden = !on;
    if (!on) return;
    if (!state.compare) state.compare = window.SCMRoutesCompare.mount(box, { panel: state.panel, post: window.SCMRoutesEditor.post, label: routeLabel }, function () { refreshAll(state); });
    var info = state.routesConfig, rows = rowsOfAllRoutes(state), shown = {}, barrios = routeBarrios(info);
    rows.forEach(function (row) { shown[row.c] = true; });
    var everything = rows.length === state.rows.length;
    state.compare.update({
      rutas: info.rutas, elegida: state.route, barrios: barrios, sinRuta: barrios[0], rows: rows, all: state.rows, categories: state.categoryInfo, mean: meterStats,
      demanda: !!state.demandConfig, demandaEquipo: !!(state.demandConfig && state.demandConfig.equipo), anios: state.demandConfig ? state.demandConfig.anios : [],
      routesOf: function (row) { return routesOf(state, row); },
      routesOfPolygon: function (key) { return state.groups[key] ? state.groups[key].routes : []; },
      signs: Object.keys(info.avisos || {}).filter(function (code) { return state.byCode[code] ? shown[code] : everything; }).map(function (code) {
        var sign = info.avisos[code], row = state.byCode[code];
        return { codigo: code, ruta: sign[0], estado: sign[1], dias: sign[2], plazo: sign[3], barrio: row ? row.b : "" };
      }),
    });
  }

  function routesPanel(state) {
    var info = state.routesConfig, counts = {}, barrios = routeBarrios(info), without = barrios[0];
    rowsOfAllRoutes(state).forEach(function (row) { routesOf(state, row).forEach(function (id) { counts[id] = (counts[id] || 0) + 1; }); });
    var signs = function (id) { return state.compare ? state.compare.signs(id) : 0; };
    var card = state.route && state.compare ? state.compare.card(state.route, function (id, attrs, head, body) { return accordion(state, id, attrs, head, body); }) : "";
    return (state.compare ? state.compare.paintField() : "") + card + '<section class="space-y-3 pb-4 border-b border-surface-container" data-property-map-routes-panel><div><h2 class="text-sm font-bold text-on-surface">Rutas de avisos</h2><p class="text-[11px] text-secondary mt-0.5">Toca una para ver solo sus barrios. Los inmuebles son los de los filtros.</p></div>'
      + '<ul class="space-y-1">' + info.rutas.map(function (route) {
        var on = String(route.id) === state.route;
        return '<li><button type="button" class="w-full text-left px-3 py-2 rounded-xl cursor-pointer transition-colors flex items-center gap-3 ' + (on ? "bg-surface-container" : "hover:bg-surface-container-low") + '" data-property-map-route-pick="' + route.id + '" aria-pressed="' + on + '"><span class="w-3.5 h-3.5 rounded shrink-0" style="background:' + esc(route.color) + '" aria-hidden="true"></span>'
          + '<span class="min-w-0 flex-1"><span class="block text-xs font-bold text-on-surface">' + esc(routeLabel(route.nombre)) + '</span><span class="block text-[11px] text-secondary truncate">' + (route.responsable ? esc(route.responsable.nombre) + (route.responsable.activo ? "" : " (inactivo)") : "Sin responsable") + "</span></span>"
          + '<span class="text-right text-[11px] text-secondary whitespace-nowrap"><strong class="text-on-surface">' + number(barrios[route.id] || 0) + "</strong> barrios<br>" + number(counts[route.id] || 0) + " inmuebles<br>" + number(signs(route.id)) + (signs(route.id) === 1 ? " aviso" : " avisos") + "</span></button></li>";
      }).join("") + "</ul>"
      + (without ? '<button type="button" class="w-full text-left px-3 py-2 rounded-xl bg-surface-container-low hover:bg-surface-container text-xs text-on-surface cursor-pointer" data-property-map-route-pick="sin" aria-pressed="' + (state.route === "sin") + '"><strong>' + number(without) + "</strong> " + (without === 1 ? "barrio no tiene" : "barrios no tienen") + " ruta</button>" : "")
      + (info.editar ? '<button type="button" class="w-full inline-flex items-center justify-center gap-2 px-4 py-2 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold cursor-pointer" data-property-map-routes-edit><span class="material-symbols-outlined text-[18px]" aria-hidden="true">edit_road</span>Editar rutas</button>' : "") + "</section>";
  }

  /** El editor (commercial-routes-map.js) ocupa el lugar del mapa y devuelve las rutas como quedaron. */
  function editRoutes(state, on) {
    var box = state.section.querySelector("[data-property-map-routes-editor]");
    if (!box || !window.SCMRoutesEditor) return;
    box.hidden = !on;
    state.section.querySelectorAll('[data-property-map-cover], [data-property-map-routes-compare], [data-property-map-unlocated], [aria-label="Filtros del mapa"]').forEach(function (node) { node.style.display = on ? "none" : ""; });
    if (!on) { if (state.map) state.map.resize(); return; }
    stopRotation(state);
    window.SCMRoutesEditor.open(box, {
      geo: state.geo, library: loadLibrary, style: STYLE, start: START, polygonsOf: polygonsOf, anchorOf: anchorOf, bboxOf: bboxOf,
      saved: function (map) { state.routesConfig.rutas = map.rutas; state.routesConfig.poligonos = map.poligonos; state.routesConfig.zonas = map.zonas; state.routesConfig.avisos = map.avisos; state.routesConfig.sin_ruta = map.sin_ruta; applyRoutes(state); refreshAll(state); },
      close: function () { editRoutes(state, false); state.section.scrollIntoView({ behavior: "smooth", block: "start" }); },
    });
    box.scrollIntoView({ behavior: "smooth", block: "start" });
  }

  /** El inmueble cumple la categoría, el consultor/a, el tipo y la destinación (sin mirar el barrio). */
  function rowMatches(state, row, anyCategory) {
    if (!anyCategory && !state.categories[row.k]) return false;
    if (state.owner === "mine" && !row.m) return false;
    // Una persona por su id_funcionario (el nombre del inmueble puede ser el de antes de un traslado).
    if (state.owner.indexOf("e:") === 0 && row.e !== state.owner.slice(2)) return false;
    if (state.destination && row.d !== state.destination) return false;
    return !state.typeCount || !!state.types[row.t];
  }

  function scoped(state) {
    return state.barrioCount > 0 || state.localidad !== "" || state.route !== "";
  }

  /** El barrio o zona entra en los barrios y la localidad elegidos. */
  function inScope(state, key) {
    var group = state.groups[key];
    if (!group) return false;
    if (state.barrioCount && !state.barrios[key]) return false;
    if (state.route && (state.route === "sin" ? group.routes.length > 0 : group.routes.indexOf(Number(state.route)) < 0)) return false;
    return !state.localidad || group.area === state.localidad;
  }

  function visibleRows(state) {
    return state.rows.filter(function (row) {
      return rowMatches(state, row) && (row.g ? inScope(state, row.g) : !scoped(state));
    });
  }

  /** Barrios (con polígono) de los elegidos sin ningún inmueble con estos filtros, por localidad y nombre. */
  function absent(state, counts) {
    return state.order.filter(function (key) {
      return state.groups[key].polygon && inScope(state, key) && !counts[key];
    }).sort(function (a, b) {
      var ga = state.groups[a], gb = state.groups[b];
      return (ga.area || "~").localeCompare(gb.area || "~", "es") || ga.name.localeCompare(gb.name, "es");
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

  // --- Resumen: valor por m² y distribución --------------------------------------------------------------------
  /**
   * Estadística de la Calculadora de mercado (PricePerMeter / commercial-calculators.js): con 4 o más valores se quitan
   * los que salen de 1,5 veces el rango intercuartílico; promedio y mediana de los que quedan.
   */
  function meterStats(values) {
    var sorted = values.slice().sort(function (a, b) { return a - b; });
    var quantile = function (list, q) {
      var pos = (list.length - 1) * q, base = Math.floor(pos), next = list[base + 1] !== undefined ? list[base + 1] : list[base];
      return list[base] + (pos - base) * (next - list[base]);
    };
    var kept = sorted;
    if (sorted.length >= 4) {
      var p25 = quantile(sorted, 0.25), p75 = quantile(sorted, 0.75), iqr = p75 - p25;
      kept = sorted.filter(function (value) { return value >= p25 - 1.5 * iqr && value <= p75 + 1.5 * iqr; });
    }
    if (!kept.length) return { n: 0, out: sorted.length, mean: 0, median: 0, sd: null, cv: null };
    var avg = kept.reduce(function (sum, value) { return sum + value; }, 0) / kept.length;
    // Desviación estándar de la muestra (n − 1) y coeficiente de variación (desviación ÷ promedio): con uno solo no hay.
    var sd = kept.length > 1 ? Math.sqrt(kept.reduce(function (sum, value) { return sum + (value - avg) * (value - avg); }, 0) / (kept.length - 1)) : null;
    return { n: kept.length, out: sorted.length - kept.length, mean: avg, median: quantile(kept, 0.5), sd: sd, cv: sd !== null && avg ? sd / avg * 100 : null };
  }

  function money(value) {
    return "$ " + Math.round(value).toLocaleString("es-CO");
  }

  /**
   * Valor por m² y canon promedio de arriendo (públicos y arrendados) y valor por m² de venta; arriendo o venta cuenta en
   * arriendo y en venta. El canon no aplica a la venta: en Venta solo sale el de los que están en arriendo o venta.
   */
  var METER_GROUPS = [
    { key: "arriendo", label: "Arriendo · públicos", field: "r2", cats: ["arriendo", "arriendo_venta"], color: "#1E3C76", unit: "/ m² al mes", canonCats: ["arriendo", "arriendo_venta"], canonLabel: "Canon promedio" },
    { key: "arrendado", label: "Arriendo · arrendados", field: "r2", cats: ["arrendado"], color: "#D9674E", unit: "/ m² al mes", canonCats: ["arrendado"], canonLabel: "Canon promedio (del contrato)" },
    { key: "venta", label: "Venta", field: "v2", cats: ["venta", "arriendo_venta"], color: "#C9A227", unit: "/ m²", canonCats: ["arriendo_venta"], canonLabel: "Canon de los de arriendo o venta" },
  ];

  /** Acordeón del panel: se abre y se cierra, y queda como estaba al cambiar los filtros o el barrio. */
  function accordion(state, id, attrs, head, body) {
    return '<details class="group rounded-xl bg-surface-container-low" data-property-map-accordion="' + esc(id) + '" ' + attrs + (state.open[id] ? " open" : "") + ">"
      + '<summary class="list-none [&::-webkit-details-marker]:hidden flex items-center justify-between gap-2 px-3 py-2 cursor-pointer select-none rounded-xl hover:bg-surface-container">' + head
      + '<span class="material-symbols-outlined text-[18px] text-secondary transition-transform group-open:rotate-180" aria-hidden="true">expand_more</span></summary>'
      + '<div class="px-3 pb-2.5 pt-0.5 space-y-1.5">' + body + "</div></details>";
  }

  /**
   * Qué tan cierta es la cifra por su coeficiente de variación: hasta 15 % los valores son parecidos y el promedio es
   * confiable; hasta 30 %, aceptable; más, están muy dispersos y el promedio dice poco.
   */
  var PRECISION = [
    { max: 15, label: "Precisa", css: "bg-primary/10 text-primary", text: "los valores son parecidos: el promedio es confiable" },
    { max: 30, label: "Aceptable", css: "bg-surface-container-high text-on-surface", text: "hay diferencias: úsalo con cuidado" },
    { max: Infinity, label: "Dispersa", css: "bg-error-container text-on-error-container", text: "valores muy distintos: el promedio dice poco" },
  ];

  function precisionOf(cv) {
    if (cv === null || cv === undefined) return null;
    for (var i = 0; i < PRECISION.length; i++) if (cv <= PRECISION[i].max) return PRECISION[i];
    return null;
  }

  function statLine(label, stats, unit) {
    if (!stats.n) return '<div class="flex items-baseline justify-between gap-2 text-[11px]"><span class="text-secondary">' + esc(label) + '</span><span class="text-secondary">Sin datos</span></div>';
    var precision = precisionOf(stats.cv);
    return '<div class="text-[11px]" data-property-map-stat><div class="flex items-baseline justify-between gap-2"><span class="text-secondary">' + esc(label) + '</span><strong class="text-on-surface whitespace-nowrap">' + esc(money(stats.mean)) + ' <span class="text-[10px] font-semibold text-secondary">' + esc(unit) + "</span></strong></div>"
      + '<p class="text-[10px] text-secondary">Promedio de ' + number(stats.n) + (stats.n === 1 ? " inmueble" : " inmuebles") + " · mediana " + esc(money(stats.median)) + (stats.out ? " · " + number(stats.out) + (stats.out === 1 ? " atípico fuera" : " atípicos fuera") : "") + "</p>"
      + (precision
        ? '<p class="text-[10px] text-secondary flex items-center justify-between gap-2 flex-wrap"><span>Desviación ' + esc(money(stats.sd)) + " · coeficiente " + stats.cv.toLocaleString("es-CO", { maximumFractionDigits: 1 }) + ' %</span><span class="px-1.5 py-0.5 rounded-full text-[10px] font-semibold ' + precision.css + '" title="' + esc(precision.text) + '">' + precision.label + "</span></p>"
        : '<p class="text-[10px] text-secondary">Desviación y coeficiente: hace falta más de un inmueble.</p>') + "</div>";
  }

  /** Valor por m² y canon de unas filas, por grupo (públicos, arrendados, venta), con desviación y coeficiente. */
  function groupStatsHtml(rows) {
    var html = "";
    METER_GROUPS.forEach(function (group) {
      var inGroup = rows.filter(function (row) { return group.cats.indexOf(row.k) >= 0 || group.canonCats.indexOf(row.k) >= 0; });
      if (!inGroup.length) return;
      var stats = meterStats(rows.filter(function (row) { return group.cats.indexOf(row.k) >= 0 && row[group.field]; }).map(function (row) { return row[group.field]; }));
      var canon = meterStats(rows.filter(function (row) { return group.canonCats.indexOf(row.k) >= 0 && row.cn; }).map(function (row) { return row.cn; }));
      html += '<div class="space-y-1"><p class="text-[11px] font-semibold text-on-surface flex items-center gap-1.5"><span class="w-2 h-2 rounded-full" style="background:' + group.color + '" aria-hidden="true"></span>' + esc(group.label) + ' <span class="font-normal text-secondary">· ' + number(inGroup.length) + "</span></p>"
        + statLine("Valor por m²", stats, group.unit) + (group.key === "venta" && !canon.n ? "" : statLine(group.canonLabel, canon, "/ mes")) + "</div>";
    });
    return html || '<p class="text-[11px] text-secondary">Sin datos de precio.</p>';
  }

  function meterBlock(state, rows) {
    var results = {}, canons = {};
    var html = '<div class="space-y-2" data-property-map-meters><h3 class="text-[11px] font-bold uppercase tracking-wider text-secondary">Precio por m² y canon</h3>';
    METER_GROUPS.forEach(function (group) {
      var values = rows.filter(function (row) { return group.cats.indexOf(row.k) >= 0 && row[group.field]; }).map(function (row) { return row[group.field]; });
      var stats = meterStats(values);
      var canon = meterStats(rows.filter(function (row) { return group.canonCats.indexOf(row.k) >= 0 && row.cn; }).map(function (row) { return row.cn; }));
      results[group.key] = stats; canons[group.key] = canon;
      var head = '<span class="flex items-center gap-2 text-xs text-on-surface min-w-0"><span class="w-2.5 h-2.5 rounded-full shrink-0" style="background:' + group.color + '" aria-hidden="true"></span>' + esc(group.label) + "</span>"
        + '<span class="ml-auto text-right">' + (stats.n ? '<span class="text-sm font-bold text-on-surface whitespace-nowrap">' + esc(money(stats.mean)) + ' <span class="text-[10px] font-semibold text-secondary">' + esc(group.unit) + "</span></span>" : '<span class="text-[11px] text-secondary">Sin datos</span>')
        + (group.key !== "venta" && canon.n ? '<span class="block text-[10px] text-secondary whitespace-nowrap">canon ' + esc(money(canon.mean)) + " / mes</span>" : "") + "</span>";
      var body = statLine("Valor por m²", stats, group.unit) + (group.key === "venta" && !canon.n ? "" : statLine(group.canonLabel, canon, "/ mes"));
      html += accordion(state, "m-" + group.key, 'data-property-map-meter="' + group.key + '"', head, body);
    });
    var asked = results.arriendo, leased = results.arrendado;
    if (asked.n && leased.n) {
      var gap = Math.round((asked.mean / leased.mean - 1) * 100);
      html += '<p class="text-[11px] text-secondary">Los públicos piden <strong class="text-on-surface">' + Math.abs(gap) + " % " + (gap >= 0 ? "más" : "menos") + "</strong> por m² que lo que pagan los arrendados"
        + (canons.arriendo.n && canons.arrendado.n ? "; en canon, " + Math.abs(Math.round((canons.arriendo.mean / canons.arrendado.mean - 1) * 100)) + " % " + (canons.arriendo.mean >= canons.arrendado.mean ? "más" : "menos") : "") + ".</p>";
    }
    return html + "</div>";
  }

  /** Cuántos inmuebles por valor (tipo de inmueble o destinación), con su barra y porcentaje; los más chicos en «Otros». */
  function distributionBlock(state, rows, field, title, attr) {
    var counts = {}, total = rows.length;
    rows.forEach(function (row) { var key = row[field] || "Sin dato"; counts[key] = (counts[key] || 0) + 1; });
    var keys = Object.keys(counts).sort(function (a, b) { return counts[b] - counts[a] || a.localeCompare(b, "es"); });
    if (keys.length > 7) {
      var rest = keys.slice(6).reduce(function (sum, key) { return sum + counts[key]; }, 0);
      keys = keys.slice(0, 6); counts["Otros"] = rest; keys.push("Otros");
    }
    var html = '<div class="space-y-1" ' + attr + '><h3 class="text-[11px] font-bold uppercase tracking-wider text-secondary">' + esc(title) + '</h3>';
    if (!total) return html + '<p class="text-[11px] text-secondary">Sin inmuebles.</p></div>';
    html += '<p class="text-[10px] text-secondary">Toca cada uno para ver su valor por m² y su canon, con la desviación y el coeficiente.</p>';
    var shown = {}; keys.forEach(function (key) { shown[key] = true; });
    keys.forEach(function (key) {
      var percent = counts[key] / total * 100, id = field + "-" + key;
      var subset = rows.filter(function (row) { var value = row[field] || "Sin dato"; return key === "Otros" && !shown[value] ? true : value === key; });
      html += '<details class="group" data-property-map-accordion="' + esc(id) + '" data-property-map-dist="' + esc(key) + '"' + (state.open[id] ? " open" : "") + ">"
        + '<summary class="list-none [&::-webkit-details-marker]:hidden cursor-pointer select-none rounded-lg px-1.5 py-1 hover:bg-surface-container-low"><div class="flex items-center justify-between gap-2 text-xs"><span class="flex items-center gap-1 text-on-surface min-w-0"><span class="material-symbols-outlined text-[16px] text-secondary transition-transform group-open:rotate-90" aria-hidden="true">chevron_right</span><span class="truncate">' + esc(key) + '</span></span><span class="text-on-surface whitespace-nowrap"><strong>' + number(counts[key]) + '</strong> <span class="text-[10px] text-secondary">' + Math.round(percent) + " %</span></span></div>"
        + '<span class="block h-1.5 rounded-full bg-surface-container mt-1" aria-hidden="true"><span class="block h-1.5 rounded-full bg-primary" style="width:' + percent.toFixed(1) + '%"></span></span></summary>'
        + '<div class="mt-1.5 mb-2 ml-2.5 pl-2.5 border-l-2 border-surface-container space-y-2">' + groupStatsHtml(subset) + "</div></details>";
    });
    return html + '</div>';
  }

  function insights(state, rows) {
    return meterBlock(state, rows) + distributionBlock(state, rows, "t", "Por tipo de inmueble", "data-property-map-types-chart") + distributionBlock(state, rows, "d", "Por destinación", "data-property-map-destinations-chart");
  }

  // --- Marcas de clase por barrio (Sturges) y estrategia --------------------------------------------------------
  /*
   * Para cada territorio con viviendas DANE se miran dos poblaciones: arriendo públicos (arriendo y arriendo o venta) y
   * arrendados (contrato vigente). De cada una: cantidad, valor por m² promedio y canon promedio. Un barrio entra en las
   * marcas de clase si alcanza su muestra mínima (población finita: n = N·Z²·p·q ÷ (e²·(N − 1) + Z²·p·q), N = viviendas,
   * p = q = 0,5, confianza y error de Configuración). Las clases son de igual ancho con la regla de Sturges
   * (k = 1 + 3,322·log10 n) y la marca de clase es el punto medio de cada una.
   */
  var METRICS = {
    cantidad: { label: "Cantidad de inmuebles", short: "Cantidad", money: false },
    m2: { label: "Valor por m² promedio", short: "Valor por m²", money: true, unit: " / m²" },
    canon: { label: "Canon promedio", short: "Canon promedio", money: true, unit: " / mes" },
  };
  var POPULATIONS = { pub: "Arriendo · públicos", arr: "Arriendo · arrendados" };
  var STRATEGIES = {
    precios: { label: "Revisar precios", color: "#D9674E", text: "Lo publicado está al menos una clase por encima de lo que se arrienda: ajustar precios." },
    captar: { label: "Captar más", color: "#2E8B6A", text: "Se arrienda mucho y hay poca oferta: captar inmuebles aquí." },
    promocion: { label: "Impulsar promoción", color: "#C9A227", text: "Hay oferta publicada y poco se arrienda: reforzar promoción." },
    sostener: { label: "Sostener", color: "#7D88A6", text: "Oferta y salida en equilibrio." },
    explorar: { label: "Explorar", color: "#9B7FD1", text: "Sin inmuebles en arriendo: zona por abrir." },
  };
  /** Barrios con inmuebles en el mapa (sin «Analizar por»): de verde claro a verde oscuro según cuántos tienen. */
  var GREEN = ["#B7E4C7", "#52B788", "#1B7F4B"];
  var CLASS_RAMP = ["#DCE6F7", "#9DB5E3", "#5B7FC4", "#1E3C76", "#0B2E67"];

  function sampleSize(population, config) {
    if (!population) return 0;
    var z = Number(config.z) || 1.6449, e = (Number(config.error) || 20) / 100;
    return Math.ceil(population * z * z * 0.25 / (e * e * (population - 1) + z * z * 0.25));
  }

  function mean(values) {
    var list = values.filter(function (value) { return value > 0; });
    if (!list.length) return null;
    var stats = meterStats(list);
    return stats.n ? stats.mean : null;
  }

  /*
   * Lo encendido en las píldoras manda también aquí (SKC 2.2.2): con solo Venta no se dice nada con datos de arriendo.
   * La estrategia compara lo publicado en arriendo con lo arrendado, así que necesita las dos; arriendo o venta suma si
   * está encendido.
   */
  function salesOnly(state) {
    var on = state.categories;
    return !on.arriendo && !on.arrendado && !!(on.venta || on.arriendo_venta);
  }

  /** Por qué no se puede calcular el análisis con las píldoras encendidas; "" = se puede. */
  function analysisBlocked(state, metric, pop) {
    var on = state.categories;
    if (metric === "estrategia") {
      if (salesOnly(state)) return "Diagnóstico de ventas pendiente: todavía no hay ventas cerradas suficientes para comparar, y no se reemplazan con cánones de arriendo.";
      return on.arriendo && on.arrendado ? "" : "Para la estrategia deja encendidas «Arriendo · públicos» y «Arriendo · arrendados».";
    }
    if (pop === "arr" ? on.arrendado : on.arriendo || on.arriendo_venta) return "";
    return salesOnly(state) ? "Las marcas de clase son de arriendo. En venta mira el valor por m² del resumen." : "Enciende «" + POPULATIONS[pop] + "» para ver sus marcas de clase.";
  }

  function todayText() {
    return new Date().toLocaleDateString("es-CO", { timeZone: "America/Bogota", day: "numeric", month: "short", year: "numeric" });
  }

  /** Participación de arrendados: arrendados ÷ todo lo de arriendo encendido. No es la ocupación del barrio. */
  function leasedShareHtml(state, by) {
    var on = state.categories, open = by.arriendo || 0, both = by.arriendo_venta || 0, leased = by.arrendado || 0, total = open + both + leased;
    if (!on.arriendo || !on.arrendado || !total) return "";
    return '<p class="text-[11px] text-secondary rounded-xl bg-surface-container-low p-3" data-property-map-share>Arrendados: <strong class="text-on-surface">' + number(leased) + " de " + number(total) + " (" + Math.round(leased / total * 100) + " %)</strong> de nuestros inmuebles en arriendo de este barrio, al " + esc(todayText()) + ". Los demás están publicados: " + number(open) + " en arriendo"
      + (on.arriendo_venta ? " y " + number(both) + " en arriendo o venta" : "; no cuenta los de arriendo o venta, que están apagados") + ". No es la ocupación del barrio.</p>";
  }

  /** Estadística de cada territorio con viviendas (dentro de todos los filtros, también las píldoras). */
  function territoryStats(state) {
    var out = {}, config = state.stats;
    state.order.forEach(function (key) {
      var group = state.groups[key];
      if (!group.polygon || !group.viviendas || !inScope(state, key)) return;
      out[key] = { key: key, min: sampleSize(group.viviendas, config), pub: { rows: [] }, arr: { rows: [] } };
    });
    state.rows.forEach(function (row) {
      if (!row.g || !out[row.g] || !rowMatches(state, row)) return;
      if (row.k === "arrendado") out[row.g].arr.rows.push(row);
      else if (row.k === "arriendo" || row.k === "arriendo_venta") out[row.g].pub.rows.push(row);
    });
    Object.keys(out).forEach(function (key) {
      var item = out[key];
      ["pub", "arr"].forEach(function (pop) {
        var side = item[pop];
        side.n = side.rows.length;
        side.m2 = mean(side.rows.map(function (row) { return row.r2 || 0; }));
        side.canon = mean(side.rows.map(function (row) { return row.cn || 0; }));
        side.ok = item.min > 0 && side.n >= item.min;
      });
      item.total = item.pub.n + item.arr.n;
      item.okTotal = item.min > 0 && item.total >= item.min;
      item.ocupacion = item.total ? item.arr.n / item.total * 100 : null;
    });
    return out;
  }

  function metricValue(item, pop, metric) {
    var side = item[pop];
    return metric === "cantidad" ? side.n : side[metric];
  }

  /** Clases de igual ancho (Sturges) con los barrios representativos: rango, marca de clase y frecuencias. */
  function sturges(stats, pop, metric) {
    var values = [];
    Object.keys(stats).forEach(function (key) {
      var item = stats[key], value = metricValue(item, pop, metric);
      if (item[pop].ok && value !== null && value !== undefined && (metric === "cantidad" || value > 0)) values.push({ key: key, value: value });
    });
    var n = values.length;
    if (!n) return { n: 0, k: 0, classes: [], values: values };
    var k = Math.max(1, Math.ceil(1 + 3.322 * Math.log10(n)));
    var low = Math.min.apply(null, values.map(function (v) { return v.value; })), high = Math.max.apply(null, values.map(function (v) { return v.value; }));
    if (high === low) k = 1;
    var width = k === 1 ? 0 : (high - low) / k, classes = [];
    for (var i = 0; i < k; i++) {
      var lo = low + i * width, hi = i === k - 1 ? high : low + (i + 1) * width;
      classes.push({ index: i + 1, lo: lo, hi: hi, mark: (lo + hi) / 2, keys: [] });
    }
    values.forEach(function (v) { classes[classOf(classes, v.value) - 1].keys.push(v.key); });
    var cumulative = 0;
    classes.forEach(function (c) { c.f = c.keys.length; c.pct = c.f / n * 100; cumulative += c.f; c.cum = cumulative; c.cumPct = cumulative / n * 100; });
    return { n: n, k: k, low: low, high: high, width: width, classes: classes, values: values };
  }

  /** Clase (1…k) de un valor; los que quedan fuera del rango van a la primera o a la última. */
  function classOf(classes, value) {
    if (!classes.length) return 0;
    for (var i = 0; i < classes.length; i++) if (value < classes[i].hi || i === classes.length - 1) return i + 1;
    return classes.length;
  }

  function classColor(index, k) {
    if (k <= 1) return CLASS_RAMP[3];
    var t = (index - 1) / (k - 1) * (CLASS_RAMP.length - 1), base = Math.floor(t), mix = t - base;
    var a = CLASS_RAMP[base], b = CLASS_RAMP[Math.min(base + 1, CLASS_RAMP.length - 1)];
    var channel = function (hex, at) { return parseInt(hex.slice(at, at + 2), 16); };
    var out = [1, 3, 5].map(function (at) { return Math.round(channel(a, at) + (channel(b, at) - channel(a, at)) * mix).toString(16).padStart(2, "0"); });
    return "#" + out.join("");
  }

  function formatMetric(metric, value) {
    if (value === null || value === undefined) return "—";
    return METRICS[metric].money ? money(value) : number(Math.round(value));
  }

  /**
   * Estrategia del barrio: Explorar (sin arriendo), Revisar precios (el valor por m² de lo publicado cae al menos una
   * clase por encima del de lo arrendado, en la escala de clases de los públicos), Captar más (muchos arrendados),
   * Impulsar promoción (pocos arrendados y oferta publicada) o Sostener.
   */
  function strategyOf(item, priceScale, config) {
    if (!item.total) return "explorar";
    if (priceScale.classes.length && item.pub.m2 && item.arr.m2 && classOf(priceScale.classes, item.pub.m2) - classOf(priceScale.classes, item.arr.m2) >= 1) return "precios";
    if (item.ocupacion >= Number(config.ocupacion_alta)) return "captar";
    if (item.ocupacion < Number(config.ocupacion_baja) && item.pub.n > 0) return "promocion";
    return "sostener";
  }

  /** Lo que el mapa y el panel necesitan del modo «Analizar por» elegido. */
  function analysis(state) {
    if (!state.metric || !state.geo) return null;
    var stats = territoryStats(state), result = { stats: stats, metric: state.metric, pop: state.population, blocked: analysisBlocked(state, state.metric, state.population) };
    if (result.blocked) return result;
    result.priceScale = sturges(stats, "pub", "m2");
    if (state.metric === "estrategia") {
      result.strategy = {};
      Object.keys(stats).forEach(function (key) { result.strategy[key] = strategyOf(stats[key], result.priceScale, state.stats); });
    } else {
      result.dist = sturges(stats, state.population, state.metric);
    }
    return result;
  }

  /** Color del barrio en el modo de análisis ('' = el color normal). */
  function analysisColor(result, key) {
    if (!result || result.blocked) return "";
    var item = result.stats[key];
    if (!item) return "";
    if (result.strategy) return STRATEGIES[result.strategy[key]].color;
    var dist = result.dist, side = item[result.pop];
    if (!side.n) return "#F1F2F6";
    if (!side.ok) return "#C9CDD8";
    var value = metricValue(item, result.pop, result.metric);
    if (value === null || (result.metric !== "cantidad" && !(value > 0))) return "#C9CDD8";
    return classColor(classOf(dist.classes, value), dist.k);
  }

  function legendHtml(state, result) {
    var swatchOf = function (background) { return '<span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:' + background + ';flex:none"></span>'; };
    var row = function (background, text) { return '<div style="display:flex;align-items:center;gap:6px;margin-top:3px">' + swatchOf(background) + "<span>" + text + "</span></div>"; };
    if (!result || result.blocked) {
      // Sin «Analizar por» (o sin con qué calcularlo): verde los barrios con inmuebles (más oscuro, más inmuebles).
      return '<p style="font-weight:700;margin:0 0 6px">Barrios</p>'
        + (state.presence === "sin" ? "" : row("linear-gradient(90deg," + GREEN.join(",") + ")", "Con inmuebles (más oscuro, más inmuebles)"))
        + (state.presence === "con" ? "" : row("#EBA28F", "Sin presencia"));
    }
    var html = '<p style="font-weight:700;margin:0 0 6px">' + esc(result.strategy ? "Estrategia por barrio" : METRICS[result.metric].short + " · " + POPULATIONS[result.pop]) + "</p>";
    var swatch = function (color) { return '<span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:' + color + ';flex:none"></span>'; };
    var line = function (color, text) { return '<div style="display:flex;align-items:center;gap:6px;margin-top:3px">' + swatch(color) + "<span>" + text + "</span></div>"; };
    if (result.strategy) {
      var counts = {};
      Object.keys(result.strategy).forEach(function (key) { counts[result.strategy[key]] = (counts[result.strategy[key]] || 0) + 1; });
      Object.keys(STRATEGIES).forEach(function (key) { html += line(STRATEGIES[key].color, esc(STRATEGIES[key].label) + " · <b>" + number(counts[key] || 0) + "</b>"); });
      return html;
    }
    result.dist.classes.forEach(function (c) {
      html += line(classColor(c.index, result.dist.k), "Clase " + c.index + ": " + esc(formatMetric(result.metric, c.lo)) + " – " + esc(formatMetric(result.metric, c.hi)) + " · marca <b>" + esc(formatMetric(result.metric, c.mark)) + "</b> · f " + c.f);
    });
    html += line("#C9CDD8", "Muestra insuficiente") + line("#F1F2F6", "Sin inmuebles");
    return html;
  }

  function renderLegend(state, result) {
    var legend = state.section.querySelector("[data-property-map-legend]");
    if (!legend) return;
    legend.innerHTML = state.metric === "rutas" && state.compare && state.compare.legend() ? state.compare.legend() : state.metric === "rutas" ? '<p style="font-weight:700;margin:0 0 6px">Rutas de avisos</p><div style="display:grid;grid-template-columns:repeat(2,auto);gap:3px 12px">' + state.routesConfig.rutas.concat([{ nombre: "", color: "#E3E6EE" }]).map(function (route) {
      return '<span style="display:flex;align-items:center;gap:6px"><span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:' + esc(route.color) + ';flex:none"></span>' + (route.nombre ? esc(routeLabel(route.nombre)) : "Sin ruta") + "</span>";
    }).join("") + "</div>" : legendHtml(state, result);
    legend.classList.remove("hidden");
  }

  function barrioChip(state, key, extra) {
    return '<button type="button" class="px-2.5 py-1 rounded-full bg-surface-container hover:bg-surface-container-high text-on-surface text-[11px] font-semibold cursor-pointer" data-property-map-group="' + esc(key) + '">' + esc(state.groups[key].name) + (extra ? ' <span class="text-secondary font-normal">' + esc(extra) + "</span>" : "") + "</button>";
  }

  /** Tabla de frecuencias (clase, rango, marca, f, %, acumulada) o los grupos de la estrategia. */
  function classTableHtml(state, result) {
    if (result.blocked) {
      return '<section class="pb-4 border-b border-surface-container" data-property-map-classes data-property-map-blocked><h2 class="text-sm font-bold text-on-surface">' + esc(result.metric === "estrategia" ? "Estrategia por barrio" : "Marcas de clase · " + METRICS[result.metric].short) + '</h2><p class="mt-2 text-[11px] text-on-surface rounded-xl bg-surface-container-low p-3">' + esc(result.blocked) + "</p></section>";
    }
    var config = state.stats, stats = result.stats, keys = Object.keys(stats);
    var withData = keys.filter(function (key) { return result.strategy ? true : stats[key][result.pop].n > 0; });
    var note = '<p class="text-[11px] text-secondary">Muestra mínima por barrio con ' + number(config.confianza) + ' % de confianza y ' + String(config.error).replace(".", ",") + ' % de error sobre sus viviendas DANE 2018 (Configuración › Herramientas).</p>';
    if (result.strategy) {
      var html = '<section class="space-y-3 pb-4 border-b border-surface-container" data-property-map-classes><div><h2 class="text-sm font-bold text-on-surface">Estrategia por barrio</h2>' + note + '</div>';
      Object.keys(STRATEGIES).forEach(function (code) {
        var list = keys.filter(function (key) { return result.strategy[key] === code; }).sort(function (a, b) { return stats[b].total - stats[a].total || state.groups[a].name.localeCompare(state.groups[b].name, "es"); });
        html += '<div class="space-y-1.5" data-property-map-strategy="' + code + '"><p class="text-xs font-bold text-on-surface flex items-center gap-2"><span class="w-2.5 h-2.5 rounded-full" style="background:' + STRATEGIES[code].color + '" aria-hidden="true"></span>' + esc(STRATEGIES[code].label) + ' <span class="px-2 py-0.5 rounded-full bg-surface-container text-[10px]">' + number(list.length) + '</span></p><p class="text-[11px] text-secondary">' + esc(STRATEGIES[code].text) + '</p>'
          + (list.length ? '<div class="flex flex-wrap gap-1.5">' + list.slice(0, code === "explorar" ? 30 : 60).map(function (key) { return barrioChip(state, key, stats[key].okTotal || code === "explorar" ? "" : "·"); }).join("") + (code === "explorar" && list.length > 30 ? '<span class="text-[11px] text-secondary">y ' + number(list.length - 30) + " más</span>" : "") + "</div>" : "") + "</div>";
      });
      return html + '<p class="text-[11px] text-secondary">«·» = el barrio aún no alcanza su muestra mínima: tómalo como indicio.</p></section>';
    }
    var dist = result.dist, metric = result.metric;
    var html2 = '<section class="space-y-3 pb-4 border-b border-surface-container" data-property-map-classes><div><h2 class="text-sm font-bold text-on-surface">Marcas de clase · ' + esc(METRICS[metric].short) + '</h2><p class="text-[11px] text-secondary mt-0.5">' + esc(POPULATIONS[result.pop]) + ": " + number(dist.n) + " de " + number(withData.length) + ' barrios con inmuebles alcanzan su muestra mínima.</p>' + note + "</div>";
    if (!dist.n) return html2 + '<div class="p-4 rounded-2xl bg-surface-container-low text-center"><p class="text-xs font-semibold text-on-surface">Ningún barrio alcanza todavía su muestra mínima con estos filtros.</p><p class="text-[11px] text-secondary mt-1">Abre un barrio para ver cuántos inmuebles le faltan.</p></div></section>';
    html2 += '<p class="text-[11px] text-secondary">Sturges: k = 1 + 3,322 · log(' + number(dist.n) + ") = <strong class=\"text-on-surface\">" + dist.k + (dist.k === 1 ? " clase" : " clases") + "</strong>. Rango: " + esc(formatMetric(metric, dist.low)) + " – " + esc(formatMetric(metric, dist.high)) + (dist.k > 1 ? " · amplitud " + esc(formatMetric(metric, dist.width)) : "") + ".</p>";
    html2 += '<div class="overflow-x-auto"><table class="w-full text-[11px]"><thead class="text-secondary"><tr><th class="text-left py-1 pr-1">Clase</th><th class="text-left py-1 pr-1">Rango</th><th class="text-right py-1 pr-1">Marca</th><th class="text-right py-1 pr-1">f</th><th class="text-right py-1 pr-1">%</th><th class="text-right py-1">F</th></tr></thead><tbody>';
    dist.classes.forEach(function (c) {
      html2 += '<tr class="border-t border-surface-container" data-property-map-class="' + c.index + '"><td class="py-1 pr-1"><span class="inline-flex items-center gap-1.5 font-semibold text-on-surface"><span class="w-2.5 h-2.5 rounded-sm" style="background:' + classColor(c.index, dist.k) + '" aria-hidden="true"></span>' + c.index + '</span></td><td class="py-1 pr-1 whitespace-nowrap">' + esc(formatMetric(metric, c.lo)) + " – " + esc(formatMetric(metric, c.hi)) + '</td><td class="py-1 pr-1 text-right font-bold text-on-surface whitespace-nowrap">' + esc(formatMetric(metric, c.mark)) + '</td><td class="py-1 pr-1 text-right">' + c.f + '</td><td class="py-1 pr-1 text-right">' + Math.round(c.pct) + '</td><td class="py-1 text-right">' + c.cum + "</td></tr>";
    });
    html2 += "</tbody></table></div>";
    dist.classes.forEach(function (c) {
      if (!c.keys.length) return;
      html2 += '<div class="space-y-1"><p class="text-[11px] font-bold text-secondary">Clase ' + c.index + " · marca " + esc(formatMetric(metric, c.mark)) + '</p><div class="flex flex-wrap gap-1.5">' + c.keys.map(function (key) { return barrioChip(state, key, formatMetric(metric, metricValue(stats[key], result.pop, metric))); }).join("") + "</div></div>";
    });
    return html2 + "</section>";
  }

  /** En el detalle del barrio: viviendas DANE, muestra mínima y en qué clase cae cada dato. */
  function territoryHtml(state, key) {
    var group = state.groups[key];
    if (!group || !group.polygon || !group.viviendas) return "";
    var all = territoryStats(state), stats = all[key];
    if (!stats) return "";
    var config = state.stats;
    var html = '<section class="space-y-2 rounded-2xl border border-surface-container p-3" data-property-map-territory><h3 class="text-[11px] font-bold uppercase tracking-wider text-secondary">Estadística del barrio</h3>'
      + '<p class="text-[11px] text-secondary">' + esc(group.kind) + " · DANE 2018: <strong class=\"text-on-surface\">" + number(group.viviendas) + "</strong> viviendas, " + number(group.hogares) + " hogares, " + number(group.personas) + " personas.</p>"
      + '<p class="text-[11px] text-secondary">Muestra mínima: <strong class="text-on-surface">' + number(stats.min) + "</strong> inmuebles (" + number(config.confianza) + " % de confianza, " + String(config.error).replace(".", ",") + " % de error)." + (salesOnly(state) ? "" : " Inmuebles en arriendo por cada 1.000 viviendas: <strong class=\"text-on-surface\">" + (stats.total / group.viviendas * 1000).toLocaleString("es-CO", { maximumFractionDigits: 1 }) + "</strong>.") + "</p>";
    var scales = {};
    ["pub", "arr"].forEach(function (pop) { Object.keys(METRICS).forEach(function (metric) { scales[pop + metric] = sturges(all, pop, metric); }); });
    ["pub", "arr"].forEach(function (pop) {
      if (analysisBlocked(state, "m2", pop)) return;
      var side = stats[pop], body = "";
      Object.keys(METRICS).forEach(function (metric) {
        var value = metricValue(stats, pop, metric), scale = scales[pop + metric];
        var mark = side.ok && scale.classes.length && value !== null && (metric === "cantidad" || value > 0) ? scale.classes[classOf(scale.classes, value) - 1] : null;
        body += '<div class="flex items-baseline justify-between gap-2 text-[11px]"><span class="text-secondary">' + esc(METRICS[metric].short) + '</span><span class="text-right"><strong class="text-on-surface">' + esc(formatMetric(metric, value)) + "</strong>" + (mark ? '<span class="block text-[10px] text-secondary">clase ' + mark.index + " · marca " + esc(formatMetric(metric, mark.mark)) + "</span>" : "") + "</span></div>";
      });
      var head = '<span class="text-xs font-bold text-on-surface">' + esc(POPULATIONS[pop]) + ' <span class="font-normal text-secondary">· ' + number(side.n) + "</span></span>"
        + '<span class="ml-auto px-2 py-0.5 rounded-full text-[10px] font-semibold ' + (side.ok ? "bg-primary/10 text-primary" : "bg-error-container text-on-error-container") + '">' + (side.ok ? "Representativo" : "Faltan " + number(Math.max(0, stats.min - side.n))) + "</span>";
      html += '<div class="rounded-xl bg-surface-container-low p-2.5 space-y-1" data-property-map-population-stats="' + pop + '"><div class="flex items-center justify-between gap-2">' + head + "</div>" + body + "</div>";
    });
    var blocked = analysisBlocked(state, "estrategia");
    if (blocked) return html + '<p class="text-[11px] text-on-surface rounded-xl p-2 bg-surface-container-low" data-property-map-blocked>' + esc(blocked) + "</p></section>";
    var strategy = strategyOf(stats, scales.pubm2, config);
    html += '<p class="text-[11px] rounded-xl p-2" style="background:' + STRATEGIES[strategy].color + '22"><strong class="text-on-surface">Estrategia: ' + esc(STRATEGIES[strategy].label) + "</strong>" + (stats.ocupacion !== null ? " · " + number(stats.arr.n) + " de " + number(stats.total) + " arrendados (" + Math.round(stats.ocupacion) + " %)" : "") + ". " + esc(STRATEGIES[strategy].text) + (stats.okTotal ? "" : " Aún no alcanza su muestra mínima: tómalo como indicio.") + "</p>";
    return html + "</section>";
  }

  function renderAbsent(state, counts) {
    var keys = absent(state, counts);
    var html = '<div><h2 class="text-sm font-bold text-on-surface">Barrios sin presencia</h2><p class="text-[11px] text-secondary mt-0.5">' + number(keys.length) + (keys.length === 1 ? " barrio" : " barrios") + ' sin inmuebles con estos filtros, en rojo en el mapa. Toca uno para verlo.</p></div>';
    if (!keys.length) return html + '<div class="p-6 rounded-2xl bg-surface-container-low text-center space-y-1"><span class="material-symbols-outlined text-[32px] text-primary" aria-hidden="true">task_alt</span><p class="text-xs font-semibold text-on-surface">Hay inmuebles en todos los barrios elegidos.</p></div>';
    var area = null;
    keys.forEach(function (key) {
      var group = state.groups[key], label = group.area || "Sin localidad";
      if (label !== area) {
        html += (area === null ? "" : "</ul>") + '<h3 class="text-[11px] font-bold uppercase tracking-wider text-secondary pt-1">' + esc(label) + '</h3><ul class="flex flex-wrap gap-1.5">';
        area = label;
      }
      html += '<li><button type="button" class="px-2.5 py-1 rounded-full bg-[#F7DED6] hover:bg-[#F2C4B8] text-on-surface text-[11px] font-semibold cursor-pointer" data-property-map-group="' + esc(key) + '">' + esc(group.name) + "</button></li>";
    });
    return html + "</ul>";
  }

  function renderSummary(state) {
    var counts = aggregate(state);
    if (state.presence === "sin") return renderAbsent(state, counts);
    var classes = state.metric === "rutas" ? routesPanel(state) : (state.result ? classTableHtml(state, state.result) : "");
    var keys = Object.keys(counts).sort(function (a, b) { return counts[b].total - counts[a].total; });
    var missing = absent(state, counts).length;
    var notice = missing ? '<button type="button" class="w-full flex items-center justify-between gap-2 px-3 py-2 rounded-xl bg-[#F7DED6] hover:bg-[#F2C4B8] text-left cursor-pointer" data-property-map-show-absent><span class="flex items-center gap-2 text-xs font-semibold text-on-surface"><span class="material-symbols-outlined text-[18px] text-error" aria-hidden="true">location_off</span>' + number(missing) + (missing === 1 ? " barrio sin presencia" : " barrios sin presencia") + '</span><span class="text-[11px] font-semibold text-primary">Ver cuáles</span></button>' : "";
    var rows = visibleRows(state);
    var html = classes + notice + '<section class="space-y-4 pb-4 border-b border-surface-container" data-property-map-insights><div><h2 class="text-sm font-bold text-on-surface">Resumen</h2><p class="text-[11px] text-secondary mt-0.5">' + number(rows.length) + (rows.length === 1 ? ' inmueble' : ' inmuebles') + ' con los filtros elegidos.</p></div>' + insights(state, rows) + '</section>'
      + '<div><h2 class="text-sm font-bold text-on-surface">Barrios con más inmuebles</h2><p class="text-[11px] text-secondary mt-0.5">' + number(keys.length) + (keys.length === 1 ? " barrio o zona" : " barrios y zonas") + ' con inmuebles. Toca uno en la lista o en el mapa para ver su detalle.</p></div>';
    if (!keys.length) return html + '<div class="p-6 rounded-2xl bg-surface-container-low text-center space-y-1"><span class="material-symbols-outlined text-[32px] text-secondary" aria-hidden="true">location_off</span><p class="text-xs font-semibold text-on-surface">No hay inmuebles con estos filtros.</p></div>';
    html += '<ol class="space-y-1.5">';
    keys.slice(0, 40).forEach(function (key, index) {
      var group = state.groups[key], c = counts[key];
      html += '<li><button type="button" class="w-full text-left px-3 py-2 rounded-xl hover:bg-surface-container-low transition-colors cursor-pointer space-y-1.5" data-property-map-group="' + esc(key) + '">'
        + '<span class="flex items-center justify-between gap-2"><span class="text-xs font-semibold text-on-surface truncate"><span class="text-secondary">' + (index + 1) + '.</span> ' + esc(group.name) + (group.polygon ? "" : ' <span class="text-[10px] font-normal text-secondary">(fuera de Cartagena)</span>') + '</span><span class="px-2 py-0.5 rounded-full bg-inverse-surface text-on-secondary text-[11px] font-bold">' + number(c.total) + "</span></span>"
        + stackBar(state, c.by, c.total) + "</button></li>";
    });
    return html + "</ol>" + (keys.length > 40 ? '<p class="text-[11px] text-secondary">Y ' + number(keys.length - 40) + " más: elígelos en Barrios o tócalos en el mapa.</p>" : "");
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
    var html = '<button type="button" class="inline-flex items-center gap-1 text-xs font-semibold text-primary hover:underline cursor-pointer" data-property-map-back><span class="material-symbols-outlined text-[16px]" aria-hidden="true">arrow_back</span>Volver al resumen</button>'
      + '<div><div class="flex items-center gap-2 flex-wrap"><h2 class="text-base font-bold text-on-surface">' + esc(group.name) + '</h2><span class="px-2.5 py-0.5 rounded-full bg-primary-container text-on-surface text-[11px] font-bold">' + number(rows.length) + (rows.length === 1 ? " inmueble" : " inmuebles") + "</span></div>"
      + (group.area ? '<p class="text-[11px] text-secondary mt-0.5">' + esc(group.area) + "</p>" : "")
      + (state.routesConfig ? '<p class="text-[11px] text-secondary mt-0.5" data-property-map-group-route>' + (group.routes.length ? "<strong class=\"text-on-surface\">" + esc(routeNames(state, group)) + "</strong>" + (group.routes.length === 1 && state.routeById[group.routes[0]].responsable ? " · " + esc(state.routeById[group.routes[0]].responsable.nombre) : "") : "Sin ruta de avisos") + "</p>" : "") + "</div>";
    html += '<ul class="space-y-1.5">' + Object.keys(state.categoryInfo).map(function (cat) {
      return '<li class="flex items-center justify-between gap-2 text-xs"><span class="flex items-center gap-2 text-on-surface"><span class="w-2.5 h-2.5 rounded-full" style="background:' + esc(state.categoryInfo[cat].color) + '" aria-hidden="true"></span>' + esc(state.categoryInfo[cat].label) + '</span><span class="font-bold text-on-surface">' + number(by[cat] || 0) + "</span></li>";
    }).join("") + "</ul>" + stackBar(state, by, rows.length);
    if (!rows.length) html += '<p class="text-[11px] text-on-surface rounded-xl bg-[#F7DED6] p-3">Sin presencia: no hay inmuebles con estos filtros en este barrio.</p>';
    html += leasedShareHtml(state, by);
    html += territoryHtml(state, key);
    if (rows.length) html += '<section class="space-y-4" data-property-map-insights>' + insights(state, rows) + '</section>';
    Object.keys(state.categoryInfo).forEach(function (cat) {
      var list = rows.filter(function (row) { return row.k === cat; });
      if (!list.length) return;
      var items = '<ul class="divide-y divide-surface-container">';
      list.slice(0, 80).forEach(function (row) {
        var meta = [row.t, row.k === "arrendado" ? untilText(row.h) : row.p].filter(Boolean).join(" · ");
        items += '<li class="py-1.5 flex items-start justify-between gap-2"><span class="min-w-0"><button type="button" class="font-bold text-primary hover:underline cursor-pointer text-xs" data-commercial-property-detail="' + esc(row.c) + '" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información y las fotos del inmueble.">#' + esc(row.c) + "</button>"
          + (meta ? ' <span class="text-[11px] text-secondary">' + esc(meta) + "</span>" : "")
          + (row.f ? '<span class="block text-[11px] text-secondary truncate">' + esc(row.f) + "</span>" : "") + "</span>"
          + (row.o ? '<span class="shrink-0 px-2 py-0.5 rounded-full bg-surface-container text-[10px] font-semibold text-on-surface" title="El contrato sigue entregado, pero el inmueble está publicado">También publicado</span>' : "")
          + (row.approx ? '<span class="shrink-0 px-2 py-0.5 rounded-full bg-surface-container text-[10px] font-semibold text-secondary" title="No tiene coordenadas: se muestra en el centro del barrio">Aprox.</span>' : "") + "</li>";
      });
      if (list.length > 80) items += '<li class="py-1.5 text-[11px] text-secondary">Y ' + number(list.length - 80) + " más.</li>";
      var head = '<span class="flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-secondary"><span class="w-2 h-2 rounded-full" style="background:' + esc(state.categoryInfo[cat].color) + '" aria-hidden="true"></span>' + esc(state.categoryInfo[cat].label) + '</span><span class="ml-auto px-2 py-0.5 rounded-full bg-inverse-surface text-on-secondary text-[11px] font-bold">' + number(list.length) + "</span>";
      html += accordion(state, "l-" + cat, 'data-property-map-list="' + esc(cat) + '"', head, items + "</ul>");
    });
    return html;
  }

  function renderPanel(state) {
    state.panel.innerHTML = state.selected ? renderDetail(state, state.selected) : renderSummary(state);
  }

  function renderCounts(state) {
    var totals = {};
    // Cada píldora cuenta lo de su categoría con los demás filtros, aunque esté apagada.
    state.rows.forEach(function (row) {
      if (rowMatches(state, row, true) && (row.g ? inScope(state, row.g) : !scoped(state))) totals[row.k] = (totals[row.k] || 0) + 1;
    });
    state.section.querySelectorAll("[data-property-map-count]").forEach(function (node) {
      node.textContent = number(totals[node.getAttribute("data-property-map-count")] || 0);
    });
  }

  /** Opciones de Barrios (todos los barrios y zonas, con cuántos inmuebles tienen) y de Localidad: salen del mapa. */
  function renderOptions(state) {
    var totals = {};
    state.rows.forEach(function (row) { if (row.g) totals[row.g] = (totals[row.g] || 0) + 1; });
    var barrios = state.section.querySelector("[data-property-map-barrios]");
    if (barrios) {
      barrios.innerHTML = state.order.slice().sort(function (a, b) { return state.groups[a].name.localeCompare(state.groups[b].name, "es"); }).map(function (key) {
        var group = state.groups[key], total = totals[key] || 0;
        return '<option value="' + esc(key) + '" data-detail="' + esc((total ? number(total) + (total === 1 ? " inmueble" : " inmuebles") : "Sin inmuebles") + (group.area ? " · " + group.area : "")) + '">' + esc(group.name) + "</option>";
      }).join("");
      if (window.SCMMultiSelect) window.SCMMultiSelect.refresh(barrios);
    }
    var localidad = state.section.querySelector("[data-property-map-localidad]");
    if (localidad) {
      var areas = {};
      state.order.forEach(function (key) { if (state.groups[key].area) areas[state.groups[key].area] = true; });
      // Primero las localidades; al final los corregimientos y lo que queda fuera de Cartagena.
      var last = function (area) { return /^Localidad/.test(area) ? 0 : 1; };
      Object.keys(areas).sort(function (a, b) { return last(a) - last(b) || a.localeCompare(b, "es"); }).forEach(function (area) {
        var option = document.createElement("option"); option.value = area; option.textContent = area; localidad.appendChild(option);
      });
    }
  }

  function readMulti(select) {
    var out = {}, count = 0;
    if (select) Array.prototype.forEach.call(select.selectedOptions, function (option) { out[option.value] = true; count++; });
    return { set: out, count: count };
  }

  /** Lleva el mapa a los barrios elegidos (o a la localidad). */
  function fitScope(state) {
    if (!state.map || !state.mapReady || !scoped(state)) return;
    var box = [Infinity, Infinity, -Infinity, -Infinity];
    state.order.forEach(function (key) {
      var b = state.groups[key].bbox;
      if (!b || !inScope(state, key)) return;
      box = [Math.min(box[0], b[0]), Math.min(box[1], b[1]), Math.max(box[2], b[2]), Math.max(box[3], b[3])];
    });
    if (box[0] === Infinity) return;
    stopRotation(state);
    state.map.fitBounds([[box[0], box[1]], [box[2], box[3]]], { padding: 60, maxZoom: 15.2, pitch: state.threeD ? TILT.pitch : 0, bearing: state.map.getBearing(), duration: 1200 });
  }

  // --- Mapa ------------------------------------------------------------------------------------------------------
  function barriosData(state, geo, counts) {
    var max = 1;
    Object.keys(counts).forEach(function (key) { if (state.groups[key].polygon) max = Math.max(max, counts[key].total); });
    return {
      type: "FeatureCollection",
      features: (geo.features || []).map(function (feature) {
        var key = feature.properties.codigo, c = counts[key], inside = inScope(state, key), total = c ? c.total : 0;
        // Opacidad base: fuera de lo elegido casi no se ve; sin presencia, en rojo claro si se piden.
        // Sin presencia en rojo: siempre al pedirlos, y también de entrada (sin «Analizar por», que pinta los suyos).
        var none = inside && !total && (state.presence === "sin" || (state.presence !== "con" && (!state.result || state.result.blocked)));
        var op = !inside ? 0.04 : (none ? (state.presence === "sin" ? 0.7 : 0.5) : (!total ? (state.presence === "con" ? 0.04 : 0.22) : 0.5));
        // Con «Analizar por», el color de su clase (o de su estrategia).
        var fc = !none && inside ? analysisColor(state.result, key) : "";
        if (fc) op = 0.72;
        if (state.metric === "rutas") { none = false; fc = inside ? routeColor(state, state.groups[key]) : ""; op = !inside ? 0.04 : (state.groups[key].routes.length ? 0.75 : 0.6); }
        return { type: "Feature", geometry: feature.geometry, properties: { codigo: key, nombre: feature.properties.nombre, total: total, nivel: c ? total / max : 0, sin: none ? 1 : 0, fc: fc, op: op, lo: inside ? 0.45 : 0.12 } };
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
    state.map.getSource("rutas-numero").setData(routeLabels(state));
    // Pintado por rutas, los puntos solo salen al acercarse: taparían los colores.
    state.map.setLayerZoomRange("inmuebles", state.metric === "rutas" ? 13.4 : 0, 24);
    // Barrios sin presencia: solo los barrios en rojo, sin columnas ni puntos.
    var absentMode = state.presence === "sin";
    state.map.setLayoutProperty("inmuebles", "visibility", absentMode ? "none" : "visible");
    state.map.setLayoutProperty("columnas", "visibility", absentMode || !state.threeD ? "none" : "visible");
  }

  /** Demanda es otro mapa (assets/mapa-demanda): se muestra en lugar de este y los filtros de inmuebles se esconden. */
  function demandMode(state) {
    var box = state.section.querySelector("[data-property-map-demand]"), on = state.metric === "demanda";
    if (!box || !window.SCMDemandMap || on === state.demand) return on && !!box;
    state.demand = on;
    state.section.querySelector("[data-property-map-demand-note]").hidden = !on;
    state.section.querySelectorAll("[data-property-map-cover], [data-property-map-routes-compare], [data-property-map-unlocated]").forEach(function (node) { node.style.display = on ? "none" : ""; });
    state.section.querySelectorAll("[data-property-map-category], [data-property-map-barrios], [data-property-map-types], [data-property-map-owner], [data-property-map-route], [data-property-map-destination], [data-property-map-localidad], [data-property-map-presence], [data-property-map-population], [data-property-map-pitch], [data-property-map-rotate], [data-property-map-reset]").forEach(function (node) {
      node.disabled = on;
      (node.closest("label") || node).style.display = on ? "none" : "";
    });
    if (on) { stopRotation(state); window.SCMDemandMap.show(box, state.demandConfig, state.geojson); } else { window.SCMDemandMap.hide(box); if (state.map) state.map.resize(); }
    return on;
  }

  function refreshAll(state) {
    if (demandMode(state)) return;
    state.result = state.presence === "sin" || state.metric === "rutas" ? null : analysis(state);
    compareRoutes(state);
    renderLegend(state, state.result);
    renderCounts(state);
    renderPanel(state);
    refreshMap(state);
  }

  function readFilters(state) {
    var section = state.section, value = function (selector) { var node = section.querySelector(selector); return node ? node.value : ""; };
    var barrios = readMulti(section.querySelector("[data-property-map-barrios]")), types = readMulti(section.querySelector("[data-property-map-types]"));
    state.barrios = barrios.set; state.barrioCount = barrios.count;
    state.types = types.set; state.typeCount = types.count;
    state.owner = value("[data-property-map-owner]");
    state.localidad = value("[data-property-map-localidad]");
    state.presence = value("[data-property-map-presence]");
    state.route = value("[data-property-map-route]");
    state.destination = value("[data-property-map-destination]");
    state.metric = value("[data-property-map-metric]");
    state.population = value("[data-property-map-population]") || "pub";
    var population = section.querySelector("[data-property-map-population]");
    if (population) population.disabled = !state.metric || state.metric === "estrategia" || state.metric === "demanda" || state.metric === "rutas";
  }

  /** Quita Barrios, Localidad y Presencia (los demás filtros siguen) y vuelve a pintar todo. */
  function clearPlaceFilters(state) {
    var section = state.section, barrios = section.querySelector("[data-property-map-barrios]");
    if (barrios) {
      Array.prototype.forEach.call(barrios.options, function (option) { option.selected = false; });
      if (window.SCMMultiSelect) window.SCMMultiSelect.refresh(barrios);
    }
    section.querySelectorAll("[data-property-map-localidad], [data-property-map-presence], [data-property-map-route]").forEach(function (single) { single.value = ""; });
    readFilters(state);
    refreshAll(state);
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
      state.map.fitBounds([[group.bbox[0], group.bbox[1]], [group.bbox[2], group.bbox[3]]], { padding: 70, maxZoom: 15.2, pitch: state.threeD ? TILT.pitch : 0, bearing: state.map.getBearing(), duration: 1400 });
    }
  }

  function tooltip(state, key) {
    var group = state.groups[key], c = aggregate(state)[key];
    if (!group) return "";
    var lines = Object.keys(state.categoryInfo).map(function (cat) {
      var value = c ? c.by[cat] || 0 : 0;
      return value ? '<span style="display:flex;align-items:center;gap:6px"><span style="width:8px;height:8px;border-radius:9999px;background:' + esc(state.categoryInfo[cat].color) + '"></span>' + esc(state.categoryInfo[cat].label) + ": <b>" + number(value) + "</b></span>" : "";
    }).join("");
    return '<div style="font:12px/1.45 inherit;color:#0b2e67"><b style="font-size:13px">' + esc(group.name) + "</b><br>" + (state.metric === "rutas" ? "<b>" + (group.routes.length ? esc(routeNames(state, group)) : "Sin ruta") + "</b><br>" + (group.routes.length && state.compare && state.compare.value(group.routes[0]) ? esc(state.compare.value(group.routes[0])) + " en la ruta<br>" : "") : "") + (c ? lines : "Sin presencia con estos filtros") + "</div>";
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
    if (!state.threeD) setPitch(state, true);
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
    state.map.setLayoutProperty("columnas", "visibility", threeD && state.presence !== "sin" ? "visible" : "none");
    state.map.easeTo({ pitch: threeD ? TILT.pitch : 0, bearing: threeD ? (state.map.getBearing() || TILT.bearing) : 0, duration: 900 });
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
        attributionControl: { compact: true, customAttribution: "Barrios: MIDAS, Alcaldía de Cartagena · Viviendas: DANE, Censo 2018" },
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
        "fill-color": ["case", ["==", ["get", "sin"], 1], "#EBA28F", ["!=", ["get", "fc"], ""], ["get", "fc"], [">", ["get", "total"], 0], ["interpolate", ["linear"], ["get", "nivel"], 0, GREEN[0], 0.35, GREEN[1], 1, GREEN[2]], "#eef0f5"],
        "fill-opacity": ["case", ["boolean", ["feature-state", "selected"], false], 0.75, ["boolean", ["feature-state", "hover"], false], 0.6, ["get", "op"]],
      } }, labels);
      map.addLayer({ id: "barrios-borde", type: "line", source: "barrios", paint: {
        "line-color": ["case", ["boolean", ["feature-state", "selected"], false], "#0b2e67", "#4b5d8c"],
        "line-width": ["case", ["boolean", ["feature-state", "selected"], false], 3, 0.7],
        "line-opacity": ["case", ["boolean", ["feature-state", "selected"], false], 1, ["get", "lo"]],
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
      map.addLayer({ id: "columnas", type: "fill-extrusion", source: "columnas", layout: { visibility: state.threeD ? "visible" : "none" }, paint: {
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

      map.addSource("rutas-numero", { type: "geojson", data: routeLabels(state) });
      map.addLayer({ id: "rutas-numero", type: "symbol", source: "rutas-numero", layout: { "text-field": ["get", "t"], "text-font": ["Noto Sans Bold"], "text-size": ["interpolate", ["linear"], ["zoom"], 11, 11, 15, 18], "text-allow-overlap": ["step", ["zoom"], false, 12.6, true] },
        paint: { "text-color": "#0b1c3f", "text-halo-color": "#ffffff", "text-halo-width": 1.8 } });
      if (state.metric === "rutas") map.setLayerZoomRange("inmuebles", 13.4, 24);

      var hoverTip = new maplibregl.Popup({ closeButton: false, closeOnClick: false, offset: 12, maxWidth: "260px" });
      var hovered = "";
      var clearHover = function () {
        if (hovered && state.groups[hovered] && state.groups[hovered].polygon) map.setFeatureState({ source: "barrios", id: hovered }, { hover: false });
        hovered = ""; hoverTip.remove(); map.getCanvas().style.cursor = "";
      };
      map.on("mousemove", function (event) {
        if (state.placing) { clearHover(); map.getCanvas().style.cursor = "crosshair"; return; }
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
        if (state.placing) { placeAt(state, event.lngLat, maplibregl); return; }
        var hits = map.queryRenderedFeatures(event.point, { layers: ["inmuebles", "columnas", "barrios-relleno"] });
        if (!hits.length) return;
        stopRotation(state);
        if (hits[0].layer.id === "inmuebles") {
          clearHover();
          new maplibregl.Popup({ offset: 10, maxWidth: "280px" }).setLngLat(hits[0].geometry.coordinates).setHTML(pointPopup(state, hits[0].properties.c)).addTo(map);
          select(state, hits[0].properties.g, false);
          return;
        }
        var picked = hits[0].layer.id === "columnas" ? hits[0].properties.g : hits[0].properties.codigo;
        // Otro barrio fuera de los elegidos: se quitan los filtros de lugar (Barrios, Localidad, Presencia) y se abre.
        if (!inScope(state, picked)) clearPlaceFilters(state);
        select(state, picked, true);
      });
      if (state.selected) select(state, state.selected, true);
    });
  }

  // --- Ubicar un inmueble sin coordenadas ---------------------------------------------------------------------
  function runtime() {
    var app = document.getElementById("scm-app");
    try { return JSON.parse((app && app.getAttribute("data-scm-runtime")) || "{}") || {}; } catch (error) { return {}; }
  }

  /** Barrio (código) que contiene el punto, con los polígonos del mapa. */
  function locateClient(state, lng, lat) {
    var found = "";
    (state.geo.features || []).some(function (feature) {
      return polygonsOf(feature.geometry).some(function (polygon) {
        if (!inRing(lng, lat, polygon[0])) return false;
        for (var i = 1; i < polygon.length; i++) if (inRing(lng, lat, polygon[i])) return false;
        found = feature.properties.codigo;
        return true;
      });
    });
    return found;
  }

  function placingBanner(state, text, done) {
    var banner = state.section.querySelector("[data-property-map-placing]"), label = state.section.querySelector("[data-property-map-placing-text]");
    if (!banner) return;
    banner.classList.toggle("hidden", !text); banner.classList.toggle("flex", !!text);
    if (label) label.textContent = text || "";
    var cancel = banner.querySelector("[data-property-map-place-cancel]");
    if (cancel) cancel.hidden = !!done;
    if (done) window.setTimeout(function () { if (!state.placing) placingBanner(state, ""); }, 3500);
  }

  function stopPlacing(state, message) {
    state.placing = "";
    if (state.placeMarker) { state.placeMarker.remove(); state.placeMarker = null; }
    if (state.placePopup) { state.placePopup.remove(); state.placePopup = null; }
    if (state.map) state.map.getCanvas().style.cursor = "";
    placingBanner(state, message || "", !!message);
  }

  function startPlacing(state, code) {
    if (!state.map || !state.mapReady) return;
    stopRotation(state);
    if (state.threeD) setPitch(state, false);
    stopPlacing(state);
    state.placing = code;
    state.map.getCanvas().style.cursor = "crosshair";
    placingBanner(state, "Toca en el mapa dónde está el inmueble #" + code + ". Acerca el mapa para ser preciso.");
    state.canvas.scrollIntoView({ behavior: "smooth", block: "center" });
  }

  function placeAt(state, lngLat, maplibregl) {
    var code = state.placing, key = locateClient(state, lngLat.lng, lngLat.lat), group = state.groups[key];
    if (state.placeMarker) state.placeMarker.remove();
    if (state.placePopup) state.placePopup.remove();
    state.placeMarker = new maplibregl.Marker({ color: "#735c00" }).setLngLat(lngLat).addTo(state.map);
    state.placePopup = new maplibregl.Popup({ offset: 30, closeButton: false, closeOnClick: false, maxWidth: "260px" }).setLngLat(lngLat)
      .setHTML('<div style="font:12px/1.45 inherit;color:#0b2e67"><b>¿Guardar aquí el inmueble #' + esc(code) + '?</b><br>' + (group ? "Barrio " + esc(group.name) : "Fuera de los barrios de Cartagena")
        + '<div style="display:flex;gap:6px;margin-top:8px"><button type="button" class="px-3 py-1.5 rounded-xl bg-primary text-white hover:bg-primary/90 text-xs font-semibold cursor-pointer" data-property-map-place-save data-lat="' + lngLat.lat + '" data-lng="' + lngLat.lng + '">Guardar aquí</button>'
        + '<button type="button" class="px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container text-on-surface text-xs font-semibold cursor-pointer" data-property-map-place-again>Otro punto</button></div></div>')
      .addTo(state.map);
  }

  /** El inmueble con su nueva ubicación (o su barrio del mapa): en qué barrio o zona cuenta y dónde va su punto. */
  function placeRow(state, code, data) {
    var row = state.byCode[code];
    if (!row || !state.groups) return;
    if (data.barrio_catalogo) row.b = data.barrio_catalogo;
    if (data.latitud !== null && data.latitud !== undefined) { row.y = row.lat = data.latitud; row.x = row.lng = data.longitud; row.approx = false; }
    row.n = data.barrio || "";
    if (row.n && state.groups[row.n]) row.g = row.n;
    else if (row.y !== null && row.y !== undefined) {
      var zone = "zona:" + (fold(row.b) || "sin-barrio");
      if (!state.groups[zone]) { state.groups[zone] = { key: zone, name: row.b || "Sin barrio", area: "Fuera de los barrios de Cartagena", polygon: false, routes: [], anchor: [row.x, row.y], bbox: [row.x, row.y, row.x, row.y] }; state.order.push(zone); }
      row.g = zone;
    } else row.g = "";
    // Sin coordenadas pero con barrio del mapa: en el centro de su barrio, aproximado.
    if ((row.y === null || row.y === undefined) && row.g && state.groups[row.g].anchor) { row.lng = state.groups[row.g].anchor[0]; row.lat = state.groups[row.g].anchor[1]; row.approx = true; }
  }

  /** Quita el inmueble de la lista de sin ubicación y actualiza su conteo. */
  function dropUnlocated(state, code) {
    var item = state.section.querySelector('[data-property-map-unlocated-item="' + code + '"]');
    if (item) item.remove();
    var left = state.section.querySelectorAll("[data-property-map-unlocated-item]").length, count = state.section.querySelector("[data-property-map-unlocated-count]");
    if (count) count.textContent = number(left);
    if (!left) { var text = state.section.querySelector("[data-property-map-unlocated-text]"); if (text) text.textContent = "Todos los inmuebles tienen su ubicación."; }
  }

  // --- Guía del mapa ---------------------------------------------------------------------------------------------
  function toggleGuide(state, open) {
    var guide = state.section.querySelector("[data-property-map-guide]");
    if (!guide) return;
    guide.classList.toggle("hidden", !open); guide.classList.toggle("flex", open);
    document.documentElement.style.overflow = open ? "hidden" : "";
    if (open) { var close = guide.querySelector("[data-property-map-guide-close]"); if (close) close.focus(); }
    else { var button = state.section.querySelector("[data-property-map-guide-open]"); if (button) button.focus(); }
  }

  function guideShow(state, key) {
    var guide = state.section.querySelector("[data-property-map-guide]");
    if (!guide) return;
    guide.querySelectorAll("[data-property-map-guide-tab]").forEach(function (tab) {
      var on = tab.getAttribute("data-property-map-guide-tab") === key;
      tab.setAttribute("aria-selected", on ? "true" : "false");
      ["bg-inverse-surface", "text-on-secondary"].forEach(function (name) { tab.classList.toggle(name, on); });
      ["bg-surface-container", "text-on-surface", "hover:bg-surface-container-high"].forEach(function (name) { tab.classList.toggle(name, !on); });
    });
    guide.querySelectorAll("[data-property-map-guide-pane]").forEach(function (pane) { pane.hidden = pane.getAttribute("data-property-map-guide-pane") !== key; });
  }

  // --- Barrio del catálogo para un inmueble sin ubicación -----------------------------------------------------
  function assignPanel(state) {
    return state.section.querySelector("[data-property-map-assign-panel]");
  }

  /** Ciudad, ruta, código postal y si trae coordenadas el barrio elegido. */
  function assignMeta(state) {
    var panel = assignPanel(state);
    if (!panel) return;
    var select = panel.querySelector("[data-property-map-assign-select]"), option = select.selectedOptions[0], meta = panel.querySelector("[data-property-map-assign-meta]");
    panel.querySelector("[data-property-map-assign-save]").disabled = !select.value;
    meta.textContent = select.value && option ? [option.dataset.ciudad, option.dataset.ruta ? "Ruta " + option.dataset.ruta : "Sin ruta", option.dataset.postal ? "Código postal " + option.dataset.postal : "", option.dataset.ubicado === "1" ? "Con coordenadas en el catálogo" : "Sin coordenadas en el catálogo: después márcalo con Ubicar"].filter(Boolean).join(" · ") : "";
  }

  function assignStatus(state, text) {
    var status = state.section.querySelector("[data-property-map-assign-status]");
    if (!status) return;
    status.textContent = text || "";
    status.classList.toggle("hidden", !text);
  }

  /** Abre el catálogo para el inmueble, con su barrio de ahora ya elegido si está en el catálogo. */
  function openAssign(state, button) {
    var panel = assignPanel(state);
    if (!panel) return;
    if (state.placing) stopPlacing(state);
    var code = button.getAttribute("data-property-map-assign"), current = fold(button.getAttribute("data-barrio"));
    panel.setAttribute("data-code", code);
    panel.querySelector("[data-property-map-assign-code]").textContent = "#" + code;
    var select = panel.querySelector("[data-property-map-assign-select]");
    select.value = "";
    if (current) Array.prototype.some.call(select.options, function (option) { if (option.value && fold(option.getAttribute("data-name")) === current) { select.value = option.value; return true; } return false; });
    assignStatus(state, "");
    panel.classList.remove("hidden");
    assignMeta(state);
    panel.scrollIntoView({ behavior: "smooth", block: "nearest" });
    select.focus();
  }

  function closeAssign(state) {
    var panel = assignPanel(state);
    if (panel) { panel.classList.add("hidden"); panel.removeAttribute("data-code"); }
  }

  function saveAssign(state, button) {
    var panel = assignPanel(state), code = panel ? panel.getAttribute("data-code") : "", select = panel ? panel.querySelector("[data-property-map-assign-select]") : null;
    if (!code || !select || !select.value || button.disabled) return;
    var config = runtime(), form = new FormData(), label = button.innerHTML;
    button.disabled = true; button.textContent = "Guardando…";
    form.set("action", "commercial_property_neighborhood_assign"); form.set("nonce", config.nonce || "");
    form.set("codigo", code); form.set("barrio_id", select.value);
    fetch(config.ajaxUrl || "api.php", { method: "POST", body: form, credentials: "same-origin" }).then(function (response) { return response.json(); }).then(function (json) {
      if (!json || !json.success) throw new Error((json && json.data && json.data.message) || "No se pudo guardar el barrio.");
      var data = json.data;
      placeRow(state, code, data);
      if ((data.latitud !== null && data.latitud !== undefined) || data.barrio) dropUnlocated(state, code);
      else {
        // Quedó con el barrio, pero sin coordenadas: sigue en la lista con su nombre nuevo para marcarlo con Ubicar.
        var item = state.section.querySelector('[data-property-map-unlocated-item="' + code + '"]');
        var name = item && item.querySelector("[data-property-map-unlocated-name]"), assign = item && item.querySelector("[data-property-map-assign]");
        if (name) name.textContent = " · " + data.barrio_catalogo;
        if (assign) assign.setAttribute("data-barrio", data.barrio_catalogo);
      }
      button.disabled = false; button.innerHTML = label;
      closeAssign(state);
      assignStatus(state, data.message || "Barrio guardado.");
      if (state.groups) refreshAll(state);
    }).catch(function (error) {
      button.disabled = false; button.innerHTML = label;
      assignStatus(state, error.message);
    });
  }

  function savePlace(state, button) {
    var code = state.placing, config = runtime(), form = new FormData();
    if (!code || button.disabled) return;
    button.disabled = true; button.textContent = "Guardando…";
    form.set("action", "commercial_property_location_save"); form.set("nonce", config.nonce || "");
    form.set("codigo", code); form.set("latitud", button.getAttribute("data-lat")); form.set("longitud", button.getAttribute("data-lng"));
    fetch(config.ajaxUrl || "api.php", { method: "POST", body: form, credentials: "same-origin" }).then(function (response) { return response.json(); }).then(function (json) {
      if (!json || !json.success) throw new Error((json && json.data && json.data.message) || "No se pudo guardar la ubicación.");
      var data = json.data;
      placeRow(state, code, data);
      dropUnlocated(state, code);
      stopPlacing(state, data.message || "Ubicación guardada.");
      refreshAll(state);
    }).catch(function (error) {
      button.disabled = false; button.textContent = "Guardar aquí";
      placingBanner(state, error.message);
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
      rows: payload.rows || [], categoryInfo: payload.categories || {}, categories: {}, stats: payload.stats || {}, demandConfig: payload.demanda || null, routesConfig: payload.rutas || null, routeById: {}, route: "", destination: "", compare: null, geojson: payload.geojson, demand: false, metric: "", population: "pub", result: null, owner: "", types: {}, typeCount: 0, barrios: {}, barrioCount: 0, localidad: "", presence: "", selected: "", threeD: false, open: {},
      map: null, mapReady: false, rotating: false, byCode: {}, placing: "", placeMarker: null, placePopup: null,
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
      var locate = event.target.closest("[data-property-map-locate]");
      if (locate) {
        if (!state.mapReady) { placingBanner(state, "El mapa todavía no ha cargado."); return; }
        startPlacing(state, locate.getAttribute("data-property-map-locate"));
        return;
      }
      if (event.target.closest("[data-property-map-place-cancel]")) { stopPlacing(state); return; }
      if (event.target.closest("[data-property-map-place-again]")) {
        if (state.placeMarker) { state.placeMarker.remove(); state.placeMarker = null; }
        if (state.placePopup) { state.placePopup.remove(); state.placePopup = null; }
        return;
      }
      if (event.target.closest("[data-property-map-guide-open]")) { toggleGuide(state, true); return; }
      var guideTab = event.target.closest("[data-property-map-guide-tab]");
      if (guideTab) { guideShow(state, guideTab.getAttribute("data-property-map-guide-tab")); return; }
      if (event.target.closest("[data-property-map-guide-close]") || event.target.matches("[data-property-map-guide]")) { toggleGuide(state, false); return; }
      var assign = event.target.closest("[data-property-map-assign]");
      if (assign) { openAssign(state, assign); return; }
      if (event.target.closest("[data-property-map-assign-cancel]")) { closeAssign(state); return; }
      var assignSave = event.target.closest("[data-property-map-assign-save]");
      if (assignSave) { saveAssign(state, assignSave); return; }
      var placeSave = event.target.closest("[data-property-map-place-save]");
      if (placeSave) { savePlace(state, placeSave); return; }
      if (event.target.closest("[data-property-map-routes-edit]")) { editRoutes(state, true); return; }
      var routePick = event.target.closest("[data-property-map-route-pick]");
      if (routePick) {
        var routeSelect = section.querySelector("[data-property-map-route]"), chosen = routePick.getAttribute("data-property-map-route-pick");
        routeSelect.value = routeSelect.value === chosen ? "" : chosen;
        readFilters(state); state.selected = ""; refreshAll(state);
        if (state.route) fitScope(state); else if (state.map && state.mapReady) state.map.flyTo({ center: START.center, zoom: START.zoom, duration: 900 });
        return;
      }
      var group = event.target.closest("[data-property-map-group]");
      if (group) { select(state, group.getAttribute("data-property-map-group"), true); return; }
      if (event.target.closest("[data-property-map-back]")) { select(state, "", false); return; }
      if (event.target.closest("[data-property-map-pitch]")) { setPitch(state, !state.threeD); return; }
      if (event.target.closest("[data-property-map-rotate]")) { state.rotating ? stopRotation(state) : startRotation(state); return; }
      if (event.target.closest("[data-property-map-show-absent]")) {
        var presenceSelect = section.querySelector("[data-property-map-presence]");
        if (presenceSelect) presenceSelect.value = "sin";
        state.presence = "sin";
        refreshAll(state);
        return;
      }
      if (event.target.closest("[data-property-map-reset]")) {
        stopRotation(state);
        Object.keys(state.categories).forEach(function (key) { state.categories[key] = true; });
        section.querySelectorAll("[data-property-map-category]").forEach(function (node) { node.setAttribute("aria-pressed", "true"); });
        section.querySelectorAll("[data-property-map-barrios], [data-property-map-types]").forEach(function (multi) {
          Array.prototype.forEach.call(multi.options, function (option) { option.selected = false; });
          if (window.SCMMultiSelect) window.SCMMultiSelect.refresh(multi);
        });
        section.querySelectorAll("[data-property-map-owner], [data-property-map-route], [data-property-map-destination], [data-property-map-localidad], [data-property-map-presence], [data-property-map-metric]").forEach(function (single) { single.value = ""; });
        var populationSelect = section.querySelector("[data-property-map-population]"); if (populationSelect) populationSelect.value = "pub";
        readFilters(state);
        select(state, "", false);
        refreshAll(state);
        setPitch(state, false);
        if (state.map && state.mapReady) state.map.flyTo({ center: START.center, zoom: START.zoom, pitch: START.pitch, bearing: START.bearing, duration: 1400 });
      }
    });
    // Escape cierra la guía.
    document.addEventListener("keydown", function (event) {
      var guide = section.querySelector("[data-property-map-guide]");
      if (event.key === "Escape" && guide && !guide.classList.contains("hidden")) toggleGuide(state, false);
    });
    // Los acordeones del panel recuerdan si se dejaron abiertos (el panel se vuelve a pintar con cada filtro).
    section.addEventListener("toggle", function (event) {
      var node = event.target;
      if (node && node.matches && node.matches("[data-property-map-accordion]")) state.open[node.getAttribute("data-property-map-accordion")] = node.open;
    }, true);
    section.addEventListener("change", function (event) {
      if (event.target.matches("[data-property-map-assign-select]")) assignMeta(state);
    });
    // Filtros: Barrios y Tipo en burbujas (scm-multiselect.js), Localidad, Consultor/a y Presencia.
    section.addEventListener("change", function (event) {
      if (!event.target.closest("[data-property-map-barrios], [data-property-map-types], [data-property-map-owner], [data-property-map-route], [data-property-map-destination], [data-property-map-localidad], [data-property-map-presence], [data-property-map-metric], [data-property-map-population]")) return;
      readFilters(state);
      if (event.target.matches("[data-property-map-barrios]")) {
        var keys = Object.keys(state.barrios);
        state.selected = keys.length === 1 ? keys[0] : "";
      } else if (state.selected && !inScope(state, state.selected)) {
        state.selected = "";
      }
      refreshAll(state);
      if (state.selected) select(state, state.selected, true);
      else if (event.target.matches("[data-property-map-barrios], [data-property-map-localidad], [data-property-map-route]")) fitScope(state);
    });


    loadGeo(payload.geojson).then(function (geo) {
      if (!document.contains(section)) return;
      state.geo = geo;
      var built = buildGroups(geo, state.rows);
      state.groups = built.groups; state.order = built.order;
      applyRoutes(state);
      renderCounts(state); renderOptions(state); renderPanel(state); renderLegend(state, state.result);
      if ((state.demandConfig && state.demandConfig.abrir) || (state.routesConfig && state.routesConfig.abrir)) { readFilters(state); refreshAll(state); }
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
