/*
 * Mapa de demanda: búsquedas únicas por barrio, en 2D y 3D (SKC 2.2.2). Componente suelto, sin librerías propias del panel:
 * lo usan igual el Mapa de cobertura del panel comercial y Gestión Financiera. Contrato, licencias y ejemplo: LEEME.md.
 *
 *   var mapa = SKCMapaDemanda.montar(nodo, { leer: function (filtros) { return Promise }, geometria: url | objeto | función });
 *
 * Solo muestra cifras y explicaciones: no propone estrategias ni crea tareas. Las cifras son las de
 * reportes/demanda/territorio y no se vuelven a calcular aquí; cambiar de rango o de 2D a 3D no pide datos ni cambia totales.
 */
(function (raiz) {
  "use strict";

  var MAPLIBRE = { js: "https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.js", css: "https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.css" };
  var ESTILO = "https://tiles.openfreemap.org/styles/positron";
  var ATRIBUCION = "Barrios: MIDAS, Alcaldía de Cartagena";
  var INICIO = { center: [-75.515, 10.405], zoom: 11.7 };
  var INCLINADO = { pitch: 58, bearing: -18 };
  var RADIO = 210, ALTURA = 1800;
  // Los códigos son los de geoRange; los colores, los del mapa de Gestión Financiera.
  var RANGOS = [["unmatched", "Sin coincidencia", "#e1e8ed"], ["lt1", "Menos del 1 %", "#95d9d1"], ["1to3", "Del 1 % a menos del 3 %", "#289997"], ["gte3", "3 % o más", "#075576"], ["all", "Todos", ""]];
  var FUENTES = [["declarada", "Lo dijo el cliente", "#16a34a"], ["notas", "Por notas, sin confirmar", "#e5bd3b"], ["anuncio", "Por el anuncio que vio", "#7c93c8"]];
  var ESTADOS = { sector_pendiente: "Sector por revisar", zona_amplia: "Zona amplia", otro_municipio: "Otro municipio", ambiguo: "Ambiguo", sin_geometria: "Sin polígono" };
  var MESES = ["Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio", "Julio", "Agosto", "Septiembre", "Octubre", "Noviembre", "Diciembre"];
  var libreria = null;

  function esc(v) { return String(v == null ? "" : v).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; }); }
  function num(v) { return Number(v || 0).toLocaleString("es-CO", { useGrouping: true }); }
  function pct(v) { return v == null ? "—" : Number(v).toLocaleString("es-CO", { maximumFractionDigits: 1 }) + " %"; }
  function plural(n, uno, varios) { return num(n) + " " + (n === 1 ? uno : varios); }
  function color(rango) { for (var i = 0; i < RANGOS.length; i++) if (RANGOS[i][0] === rango) return RANGOS[i][2]; return ""; }
  function fecha(iso) { var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || ""); return m ? m[3] + "/" + m[2] + "/" + m[1] : ""; }

  function cargarLibreria(origen) {
    if (raiz.maplibregl) return Promise.resolve(raiz.maplibregl);
    return libreria || (libreria = new Promise(function (listo, falla) {
      var hoja = document.createElement("link"); hoja.rel = "stylesheet"; hoja.href = origen.css; document.head.appendChild(hoja);
      var guion = document.createElement("script"); guion.src = origen.js; guion.async = true;
      guion.onload = function () { raiz.maplibregl ? listo(raiz.maplibregl) : falla(new Error("MapLibre no cargó")); };
      guion.onerror = function () { libreria = null; falla(new Error("MapLibre no cargó")); };
      document.head.appendChild(guion);
    }));
  }

  // --- Geometría: un punto dentro del polígono más grande de cada barrio, para su columna -----------------------------
  function partes(g) { return !g ? [] : (g.type === "MultiPolygon" ? g.coordinates : [g.coordinates]); }
  function dentro(x, y, anillo) {
    var si = false;
    for (var i = 0, j = anillo.length - 1; i < anillo.length; j = i++) {
      var a = anillo[i], b = anillo[j];
      if ((a[1] > y) !== (b[1] > y) && x < (b[0] - a[0]) * (y - a[1]) / ((b[1] - a[1]) || 1e-12) + a[0]) si = !si;
    }
    return si;
  }
  function centro(poligonos) {
    var mejor = null;
    poligonos.forEach(function (p) {
      var area = 0, cx = 0, cy = 0, r = p[0];
      for (var i = 0, j = r.length - 1; i < r.length; j = i++) { var z = r[j][0] * r[i][1] - r[i][0] * r[j][1]; area += z; cx += (r[j][0] + r[i][0]) * z; cy += (r[j][1] + r[i][1]) * z; }
      if (Math.abs(area) > 1e-14 && (!mejor || Math.abs(area) > mejor.area)) mejor = { area: Math.abs(area), punto: [cx / (3 * area), cy / (3 * area)], anillo: r };
    });
    if (!mejor || dentro(mejor.punto[0], mejor.punto[1], mejor.anillo)) return mejor ? mejor.punto : null;
    var c = caja([mejor.anillo]), elegido = mejor.anillo[0], lejos = Infinity;
    for (var m = 1; m < 12; m++) for (var n = 1; n < 12; n++) {
      var x = c[0] + (c[2] - c[0]) * m / 12, y = c[1] + (c[3] - c[1]) * n / 12, d = Math.pow(x - mejor.punto[0], 2) + Math.pow(y - mejor.punto[1], 2);
      if (d < lejos && dentro(x, y, mejor.anillo)) { lejos = d; elegido = [x, y]; }
    }
    return elegido;
  }
  function caja(anillos) {
    var c = [Infinity, Infinity, -Infinity, -Infinity];
    anillos.forEach(function (r) { r.forEach(function (p) { c = [Math.min(c[0], p[0]), Math.min(c[1], p[1]), Math.max(c[2], p[0]), Math.max(c[3], p[1])]; }); });
    return c;
  }
  function columna(p) {
    var r = [], dx = RADIO / (111320 * Math.cos(p[1] * Math.PI / 180)), dy = RADIO / 110540;
    for (var i = 0; i <= 20; i++) { var a = (i % 20) / 20 * Math.PI * 2; r.push([p[0] + dx * Math.cos(a), p[1] + dy * Math.sin(a)]); }
    return [r];
  }
  /** Los polígonos, vengan de barrios/poligonos (id_poligono) o del archivo del panel (codigo). */
  function leerGeometria(geo) {
    var out = {};
    ((geo && geo.features) || []).forEach(function (f) {
      var p = f.properties || {}, id = String(p.id_poligono || p.codigo || f.id || "");
      if (!id || !f.geometry) return;
      var ps = partes(f.geometry);
      out[id] = { id: id, nombre: p.nombre || id, localidad: p.localidad || "", geometry: f.geometry, centro: centro(ps), caja: caja(ps.map(function (x) { return x[0]; })) };
    });
    return out;
  }

  // --- Filtros ----------------------------------------------------------------------------------------------------------
  /** Lo que llega de una dirección (line, year, month, month_to, geoRange) o de quien lo monta, revisado. */
  function filtrosDe(x, anios) {
    x = x || {};
    var entero = function (v) { return /^\d{1,4}$/.test(String(v == null ? "" : v)) ? Number(v) : null; };
    var hoy = new Date(), anio = entero(x.anio != null ? x.anio : x.year), mes = entero(x.mes != null ? x.mes : x.month), hasta = entero(x.mes_hasta != null ? x.mes_hasta : x.month_to);
    if (anios.indexOf(anio) < 0) anio = anios.indexOf(hoy.getFullYear()) >= 0 ? hoy.getFullYear() : anios[0];
    var tope = anio === hoy.getFullYear() ? hoy.getMonth() + 1 : 12, rango = x.rango || x.geoRange;
    mes = mes >= 1 && mes <= 12 ? Math.min(mes, tope) : 0;
    return {
      linea: (x.linea || x.line) === "venta" ? "venta" : "arriendo", anio: anio, mes: mes, mes_hasta: mes || (hasta >= 1 && hasta <= 12 ? Math.min(hasta, tope) : tope),
      rango: RANGOS.some(function (r) { return r[0] === rango; }) ? rango : "all", tipo: typeof x.tipo === "string" ? x.tipo.slice(0, 60) : "",
    };
  }

  // --- Montaje ----------------------------------------------------------------------------------------------------------
  function montar(nodo, opciones) {
    var o = opciones || {}, ahora = new Date().getFullYear(), anios = o.anios || [ahora, ahora - 1, ahora - 2];
    var e = { filtros: filtrosDe(o.filtros, anios), datos: null, geo: null, elegido: "", tresD: false, mapa: null, listo: false, vez: 0, quitado: false };
    nodo.classList.add("smd");
    nodo.innerHTML = '<div class="smd-caja"><div class="smd-filtros" data-smd-filtros></div><div class="smd-pildoras" role="group" aria-label="Rango de participación" data-smd-rangos></div></div>'
      + '<div data-smd-cifras class="smd-cifras" role="status" aria-live="polite"></div><div class="smd-error" role="alert" data-smd-error hidden></div>'
      + '<div class="smd-cuerpo"><div class="smd-caja smd-mapa"><div class="smd-lienzo" data-smd-lienzo role="region" aria-label="Mapa de demanda por barrio"></div><div class="smd-leyenda" data-smd-leyenda hidden></div><div class="smd-aviso" data-smd-aviso>Cargando la demanda…</div></div>'
      + '<aside class="smd-caja smd-panel" data-smd-panel aria-live="polite"></aside></div><p class="smd-nota" data-smd-pie></p>';
    var q = function (s) { return nodo.querySelector("[data-smd-" + s + "]"); };

    function terreno(id) { return e.geo && e.geo[id]; }
    function visibles() { return e.datos.territorios.filter(function (t) { return t.busquedas > 0 && (e.filtros.rango === "all" || t.banda === e.filtros.rango); }); }

    function pintarFiltros() {
      var f = e.filtros, tope = f.anio === ahora ? new Date().getMonth() + 1 : 12, opcion = function (v, t, a) { return '<option value="' + esc(v) + '"' + (String(v) === String(a) ? " selected" : "") + ">" + esc(t) + "</option>"; };
      var meses = MESES.slice(0, tope), tipos = (e.datos && e.datos.tipos) || [];
      if (f.tipo && !tipos.some(function (t) { return t.tipo === f.tipo; })) tipos = [{ tipo: f.tipo }].concat(tipos);
      q("filtros").innerHTML = '<label>Qué buscan<select data-smd-f="linea">' + opcion("arriendo", "Arrendar", f.linea) + opcion("venta", "Comprar", f.linea) + "</select></label>"
        + '<label>Año<select data-smd-f="anio">' + anios.map(function (a) { return opcion(a, a, f.anio); }).join("") + "</select></label>"
        + '<label>Mes<select data-smd-f="mes">' + opcion(0, "Todo el año", f.mes) + meses.map(function (m, i) { return opcion(i + 1, m, f.mes); }).join("") + "</select></label>"
        + (f.mes ? "" : '<label>Hasta<select data-smd-f="mes_hasta">' + meses.map(function (m, i) { return opcion(i + 1, m, f.mes_hasta); }).join("") + "</select></label>")
        + '<label>Tipo de inmueble<select data-smd-f="tipo">' + opcion("", "Todos", f.tipo) + tipos.map(function (t) { return opcion(t.tipo, t.tipo + (t.busquedas ? " (" + num(t.busquedas) + ")" : ""), f.tipo); }).join("") + "</select></label>"
        + '<button type="button" class="smd-boton smd-lado" data-smd-3d aria-pressed="' + e.tresD + '">' + (e.tresD ? "Ver en 2D" : "Ver en 3D") + '</button><button type="button" class="smd-boton suave" data-smd-limpiar>Limpiar</button>';
    }

    function pintarRangos() {
      var b = e.datos.bandas, total = { zonas: 0, busquedas: e.datos.base.ubicadas };
      ["lt1", "1to3", "gte3"].forEach(function (k) { total.zonas += b[k].zonas; });
      q("rangos").innerHTML = RANGOS.map(function (r) {
        var x = r[0] === "all" ? total : b[r[0]];
        return '<button type="button" data-smd-rango="' + r[0] + '" aria-pressed="' + (e.filtros.rango === r[0]) + '">' + (r[2] ? '<i style="background:' + r[2] + '"></i>' : "") + esc(r[1]) + " <small>" + plural(x.zonas, "zona", "zonas") + " · " + num(x.busquedas) + "</small></button>";
      }).join("");
    }

    function pintarCifras() {
      var b = e.datos.base, dato = function (t, v, d) { return "<div><span>" + t + "</span><strong>" + num(v) + "</strong><span>" + d + "</span></div>"; };
      q("cifras").innerHTML = dato("Búsquedas únicas", b.busquedas, e.filtros.linea === "venta" ? "De compra: un traslado es la misma" : "De arriendo: un traslado es la misma")
        + dato("Con una sola zona", b.zona_unica, num(b.ubicadas) + " en el mapa y " + num(b.pendientes) + " por ubicar") + dato("Con alternativas", b.con_alternativas, "Aceptan varios barrios: van aparte") + dato("Sin zona", b.sin_zona, b.sin_preferencia ? num(b.sin_preferencia) + " dijeron que cualquiera" : "No se sabe qué barrio");
    }

    function fuentesHtml(f, total) {
      return '<span class="smd-barra" aria-hidden="true">' + FUENTES.map(function (x) { return f[x[0]] ? '<i style="width:' + (f[x[0]] / total * 100).toFixed(2) + "%;background:" + x[2] + '"></i>' : ""; }).join("") + "</span>";
    }
    function fila(t, v, c) { return '<div class="smd-fila"><span>' + (c ? '<i style="background:' + c + '"></i>' : "") + t + "</span><strong>" + v + "</strong></div>"; }

    function fichaHtml(id) {
      var t = e.datos.territorios.filter(function (x) { return x.id_poligono === id; })[0], g = terreno(id), base = e.datos.base.zona_unica;
      var h = '<button type="button" class="smd-volver" data-smd-volver>← Volver a la lista</button><div><h2>' + esc((t && t.nombre) || (g && g.nombre) || "") + '</h2><p class="smd-nota">' + esc((t && t.localidad) || (g && g.localidad) || "") + "</p></div>";
      if (!t || !t.busquedas) {
        h += '<p>Sin demanda identificada en este período. No significa que nadie lo busque: ' + num(e.datos.base.pendientes) + " búsquedas todavía no se pueden ubicar.</p>";
        return h + (t ? "<div>" + (t.en_alternativas ? fila("En búsquedas con varios barrios", num(t.en_alternativas)) : "") + fila("Nuestros inmuebles hoy", num(t.oferta_hoy)) + "</div>" : "");
      }
      h += "<div>" + fila("Búsquedas", num(t.busquedas)) + fila("Participación", num(t.busquedas) + " de " + num(base) + " (" + pct(t.participacion_pct) + ")") + "</div>";
      h += "<div><h3>De dónde se sabe</h3>" + FUENTES.map(function (x) { return fila(x[1], num(t.fuentes[x[0]]), x[2]); }).join("") + "</div>";
      if (t.tipos.length) h += "<div><h3>Qué buscan más</h3>" + t.tipos.map(function (x) { return fila(esc(x.tipo), num(x.busquedas)); }).join("") + "</div>";
      h += "<div><h3>Con nosotros</h3>" + fila(e.filtros.linea === "venta" ? "Ventas registradas de estas búsquedas" : "Contratos entregados de estas búsquedas", num(t.cierres_vinculados)) + fila("Inmuebles publicados hoy, " + fecha(e.datos.oferta_corte), num(t.oferta_hoy)) + (t.en_alternativas ? fila("También en búsquedas con varios barrios", num(t.en_alternativas)) : "") + "</div>";
      h += '<p class="smd-nota">Los inmuebles son los de hoy, no los del período: no se restan de las búsquedas.</p>';
      var otros = t.nombres.filter(function (n) { return n.estado !== "coincidencia_exacta"; });
      if (otros.length) h += '<p class="smd-nota">Incluye lo escrito como: ' + otros.map(function (n) { return esc(n.texto_original) + (n.estado === "aproximada" ? " (aproximado)" : n.estado === "observada" ? " (por la ubicación del anuncio)" : ""); }).join(", ") + ".</p>";
      return h;
    }

    function pendientesHtml() {
      var p = e.datos.pendientes, b = e.datos.base;
      var h = "<div><h2>Sin coincidencia</h2><p class=\"smd-nota\">" + plural(b.pendientes, "búsqueda", "búsquedas") + " de " + num(b.zona_unica) + " con una zona que no se puede dibujar. Cuentan en la base: no tener polígono no es no tener demanda.</p></div>";
      if (!p.length) return h + "<p>Todas las zonas están ubicadas.</p>";
      return h + p.map(function (x, i) {
        return '<article class="smd-pendiente" data-smd-pendiente="' + esc(x.nombre) + '"><header><span>' + esc(x.nombre) + "</span><span>" + num(x.busquedas) + '</span></header><span class="smd-etiqueta">' + esc(ESTADOS[x.estado] || x.estado) + (x.estado === "otro_municipio" && x.municipio.nombre && x.municipio.nombre !== x.nombre ? ": " + esc(x.municipio.nombre) : "") + "</span>"
          + (x.motivo ? '<p class="smd-nota">' + esc(x.motivo) + ".</p>" : "") + '<p class="smd-nota">' + FUENTES.filter(function (f) { return x.fuentes[f[0]]; }).map(function (f) { return f[1] + ": " + num(x.fuentes[f[0]]); }).join(" · ")
          + (x.observados.length ? ". Su anuncio está en " + x.observados.map(function (z) { return esc(z.nombre); }).join(", ") : "") + "</p>" + (o.alResolver ? '<button type="button" class="smd-boton suave" style="justify-self:start" data-smd-resolver="' + i + '">Decir dónde queda</button>' : "") + "</article>";
      }).join("");
    }

    function listaHtml() {
      var v = visibles(), n = v.reduce(function (s, t) { return s + t.busquedas; }, 0), nombre = RANGOS.filter(function (r) { return r[0] === e.filtros.rango; })[0][1];
      var h = "<div><h2>" + (e.filtros.rango === "all" ? "Dónde buscan" : esc(nombre)) + '</h2><p class="smd-nota">' + plural(v.length, "zona", "zonas") + " · " + plural(n, "búsqueda", "búsquedas") + ". Toca una para ver su detalle.</p></div>";
      if (!v.length) return h + "<p>No hay búsquedas ubicadas en este rango.</p>";
      h += '<ol class="smd-lista">' + v.slice(0, 60).map(function (t) { return '<li><button type="button" data-smd-ir="' + esc(t.id_poligono) + '"><b>' + esc(t.nombre) + "</b><em>" + num(t.busquedas) + " · " + pct(t.participacion_pct) + "</em>" + fuentesHtml(t.fuentes, t.busquedas) + "</button></li>"; }).join("") + "</ol>" + (v.length > 60 ? '<p class="smd-nota">Y ' + num(v.length - 60) + " más: tócalas en el mapa.</p>" : "");
      if (e.filtros.rango !== "all") return h;
      var sin = v.filter(function (t) { return !t.oferta_hoy; });
      if (sin.length) h += "<details><summary>" + plural(sin.length, "zona con búsquedas y sin inmuebles nuestros hoy", "zonas con búsquedas y sin inmuebles nuestros hoy") + '</summary><p class="smd-nota">' + sin.map(function (t) { return esc(t.nombre) + " (" + num(t.busquedas) + ")"; }).join(" · ") + "</p></details>";
      if (e.datos.alternativas_total) h += "<details><summary>" + plural(e.datos.alternativas_total, "grupo de alternativas", "grupos de alternativas") + '</summary><p class="smd-nota">' + e.datos.alternativas.slice(0, 30).map(function (a) { return esc(a.lugares.join(" o ")) + " (" + num(a.busquedas) + ")"; }).join(" · ") + "</p></details>";
      return h + '<p class="smd-nota">' + num(e.datos.sin_demanda_identificada) + " de " + num(e.datos.capa.territorios) + " territorios no tienen demanda identificada en este período.</p>";
    }

    function pintarPanel() { q("panel").innerHTML = e.elegido ? fichaHtml(e.elegido) : (e.filtros.rango === "unmatched" ? pendientesHtml() : listaHtml()); q("panel").scrollTop = 0; }

    /** meses_cerrados_hasta es el primer día del mes abierto: el último cerrado es el anterior. */
    function cerrado() {
      var m = /^(\d{4})-(\d{2})/.exec((e.datos.corte && e.datos.corte.meses_cerrados_hasta) || "");
      if (!m) return "";
      var d = new Date(Number(m[1]), Number(m[2]) - 2, 1);
      return MESES[d.getMonth()].toLowerCase() + " de " + d.getFullYear();
    }

    function pintarLeyenda() {
      q("leyenda").hidden = false;
      q("leyenda").innerHTML = "<b>Participación en las " + num(e.datos.base.zona_unica) + " búsquedas con una zona</b>" + RANGOS.slice(1, 4).map(function (r) { return '<span><i style="background:' + r[2] + '"></i>' + r[1] + "</span>"; }).join("") + '<span><i style="background:#f3f5f8"></i>Sin demanda identificada</span>' + (e.tresD ? "<span>La altura es el número de búsquedas</span>" : "");
      q("pie").textContent = "Datos de Reportes al " + fecha(e.datos.generado) + (cerrado() ? ". Meses cerrados hasta " + cerrado() + "; lo de después es provisional" : "") + ". Capa " + e.datos.capa.nombre + ", versión " + e.datos.capa.version + ". Mapa base: OpenFreeMap © OpenStreetMap.";
    }

    // --- Mapa -----------------------------------------------------------------------------------------------------------
    function capas() {
      var por = {}, max = 1, areas = [], torres = [];
      e.datos.territorios.forEach(function (t) { por[t.id_poligono] = t; max = Math.max(max, t.busquedas); });
      Object.keys(e.geo).forEach(function (id) {
        var g = e.geo[id], t = por[id], n = t ? t.busquedas : 0, si = n > 0 && (e.filtros.rango === "all" || t.banda === e.filtros.rango);
        areas.push({ type: "Feature", geometry: g.geometry, properties: { id: id, color: si ? color(t.banda) : "#f3f5f8", op: si ? 0.78 : (e.filtros.rango === "all" ? 0.35 : 0.08), linea: si || e.filtros.rango === "all" ? 0.6 : 0.15 } });
        if (si && g.centro) torres.push({ type: "Feature", geometry: { type: "Polygon", coordinates: columna(g.centro) }, properties: { id: id, color: color(t.banda), alto: Math.max(ALTURA * n / max, 40) } });
      });
      return { areas: { type: "FeatureCollection", features: areas }, torres: { type: "FeatureCollection", features: torres } };
    }

    function pintarMapa() {
      if (!e.listo) return;
      var c = capas();
      e.mapa.getSource("smd-areas").setData(c.areas);
      e.mapa.getSource("smd-torres").setData(c.torres);
      e.mapa.setLayoutProperty("smd-torres", "visibility", e.tresD ? "visible" : "none");
    }

    function globo(id) {
      var t = e.datos.territorios.filter(function (x) { return x.id_poligono === id; })[0], g = terreno(id);
      return '<div style="font:12px/1.45 inherit;color:#0b1c30"><b>' + esc(g.nombre) + "</b><br>" + (t && t.busquedas ? plural(t.busquedas, "búsqueda", "búsquedas") + " · " + pct(t.participacion_pct) : "Sin demanda identificada") + "</div>";
    }

    function construir(lib) {
      if (e.mapa || e.quitado) return;
      var m = e.mapa = new lib.Map({ container: q("lienzo"), style: o.estilo || ESTILO, center: INICIO.center, zoom: INICIO.zoom, maxPitch: 75, attributionControl: { compact: true, customAttribution: o.atribucion || ATRIBUCION } });
      m.addControl(new lib.NavigationControl({ visualizePitch: true }), "top-right");
      m.addControl(new lib.FullscreenControl(), "top-right");
      m.on("error", function () { if (!e.listo) sinMapa(); });
      m.on("load", function () {
        var antes = (m.getStyle().layers || []).filter(function (l) { return l.type === "symbol"; })[0], c = capas(), marcada = "";
        m.addSource("smd-areas", { type: "geojson", data: c.areas, promoteId: "id" });
        m.addLayer({ id: "smd-areas", type: "fill", source: "smd-areas", paint: { "fill-color": ["get", "color"], "fill-opacity": ["case", ["boolean", ["feature-state", "encima"], false], 0.92, ["get", "op"]] } }, antes && antes.id);
        m.addLayer({ id: "smd-bordes", type: "line", source: "smd-areas", paint: { "line-color": ["case", ["boolean", ["feature-state", "elegido"], false], "#0c2d62", "#5b6b8c"], "line-width": ["case", ["boolean", ["feature-state", "elegido"], false], 3, 0.7], "line-opacity": ["case", ["boolean", ["feature-state", "elegido"], false], 1, ["get", "linea"]] } }, antes && antes.id);
        m.addSource("smd-torres", { type: "geojson", data: c.torres });
        m.addLayer({ id: "smd-torres", type: "fill-extrusion", source: "smd-torres", layout: { visibility: e.tresD ? "visible" : "none" }, paint: { "fill-extrusion-color": ["get", "color"], "fill-extrusion-height": ["interpolate", ["linear"], ["zoom"], 12, ["get", "alto"], 14.5, ["*", ["get", "alto"], 0.3]], "fill-extrusion-opacity": 0.92 } });
        e.listo = true;
        q("aviso").hidden = true;
        var aviso = new lib.Popup({ closeButton: false, closeOnClick: false, offset: 12 });
        var quien = function (ev) { var h = m.queryRenderedFeatures(ev.point, { layers: e.tresD ? ["smd-torres", "smd-areas"] : ["smd-areas"] }); return h.length ? h[0].properties.id : ""; };
        var soltar = function () { if (marcada) m.setFeatureState({ source: "smd-areas", id: marcada }, { encima: false }); marcada = ""; aviso.remove(); m.getCanvas().style.cursor = ""; };
        m.on("mousemove", function (ev) {
          var id = quien(ev);
          if (!id) { soltar(); return; }
          if (id !== marcada) { soltar(); marcada = id; m.setFeatureState({ source: "smd-areas", id: id }, { encima: true }); aviso.setHTML(globo(id)); m.getCanvas().style.cursor = "pointer"; }
          aviso.setLngLat(ev.lngLat).addTo(m);
        });
        m.getCanvas().addEventListener("mouseleave", soltar);
        m.on("click", function (ev) { var id = quien(ev); if (id) elegir(id, false); });
        if (e.elegido) elegir(e.elegido, true);
        if (e.tresD) m.easeTo({ pitch: INCLINADO.pitch, bearing: INCLINADO.bearing, duration: 0 });
      });
    }
    function sinMapa() { q("aviso").hidden = false; q("aviso").innerHTML = "No se pudo cargar el mapa. La lista de al lado sigue disponible."; }

    function elegir(id, volar) {
      if (e.listo && e.elegido) e.mapa.setFeatureState({ source: "smd-areas", id: e.elegido }, { elegido: false });
      e.elegido = id && terreno(id) ? id : "";
      pintarPanel();
      if (!e.listo || !e.elegido) return;
      e.mapa.setFeatureState({ source: "smd-areas", id: e.elegido }, { elegido: true });
      var c = terreno(e.elegido).caja;
      if (volar) e.mapa.fitBounds([[c[0], c[1]], [c[2], c[3]]], { padding: 90, maxZoom: 14.5, pitch: e.tresD ? INCLINADO.pitch : 0, duration: 1000 });
    }

    // --- Datos ----------------------------------------------------------------------------------------------------------
    function avisar() { if (o.alCambiar) o.alCambiar(Object.assign({}, e.filtros)); }
    function repintar() { pintarFiltros(); pintarRangos(); pintarCifras(); pintarLeyenda(); pintarPanel(); pintarMapa(); }

    function pedir() {
      var vez = ++e.vez;
      q("error").hidden = true;
      if (!e.listo) { q("aviso").hidden = false; q("aviso").textContent = "Cargando la demanda…"; }
      nodo.setAttribute("aria-busy", "true");
      var geo = e.geo ? Promise.resolve(e.geo) : Promise.resolve(typeof o.geometria === "function" ? o.geometria() : o.geometria).then(function (g) { return typeof g === "string" ? fetch(g, { credentials: "same-origin" }).then(function (r) { if (!r.ok) throw new Error("No se pudo leer el mapa de barrios."); return r.json(); }) : g; }).then(leerGeometria);
      return Promise.all([Promise.resolve(o.leer(Object.assign({}, e.filtros))), geo]).then(function (r) {
        // Si cambiaron los filtros mientras tanto, vale la última consulta.
        if (vez !== e.vez || e.quitado) return;
        if (!r[0] || !r[0].base || !r[0].territorios) throw new Error("Reportes no entregó la demanda por barrio.");
        e.datos = r[0]; e.geo = r[1];
        nodo.removeAttribute("aria-busy");
        repintar();
        return cargarLibreria(o.maplibre || MAPLIBRE).then(construir).catch(sinMapa);
      }).catch(function (error) {
        if (vez !== e.vez || e.quitado) return;
        nodo.removeAttribute("aria-busy");
        q("error").hidden = false;
        q("error").textContent = (error && error.message) || "No se pudo leer la demanda. Intenta de nuevo.";
        if (!e.datos) { q("aviso").textContent = "Sin datos para mostrar."; q("panel").innerHTML = ""; }
      });
    }

    function alCambio(ev) {
      var c = ev.target.closest("[data-smd-f]");
      if (!c) return;
      var x = Object.assign({}, e.filtros); x[c.getAttribute("data-smd-f")] = c.value;
      if (c.getAttribute("data-smd-f") === "anio") x.mes_hasta = 12;
      if (c.getAttribute("data-smd-f") === "mes" && !Number(c.value)) x.mes_hasta = 12;
      e.filtros = filtrosDe(x, anios); e.elegido = "";
      pintarFiltros(); avisar(); pedir();
    }
    function alClic(ev) {
      var t = ev.target, b;
      if ((b = t.closest("[data-smd-rango]"))) { e.filtros.rango = b.getAttribute("data-smd-rango"); elegir("", false); repintar(); avisar(); return; }
      if ((b = t.closest("[data-smd-ir]"))) { elegir(b.getAttribute("data-smd-ir"), true); return; }
      if (t.closest("[data-smd-volver]")) { elegir("", false); return; }
      if (t.closest("[data-smd-3d]")) { e.tresD = !e.tresD; if (e.datos) repintar(); if (e.listo) e.mapa.easeTo({ pitch: e.tresD ? INCLINADO.pitch : 0, bearing: e.tresD ? INCLINADO.bearing : 0, duration: 800 }); return; }
      if (t.closest("[data-smd-limpiar]")) { e.filtros = filtrosDe({}, anios); e.elegido = ""; pintarFiltros(); avisar(); pedir(); if (e.listo) e.mapa.flyTo({ center: INICIO.center, zoom: INICIO.zoom, duration: 900 }); return; }
      if ((b = t.closest("[data-smd-resolver]"))) o.alResolver(e.datos.pendientes[Number(b.getAttribute("data-smd-resolver"))], pedir);
    }
    nodo.addEventListener("change", alCambio);
    nodo.addEventListener("click", alClic);
    pintarFiltros();
    pedir();

    return {
      filtros: function () { return Object.assign({}, e.filtros); },
      datos: function () { return e.datos; },
      territorios: function () { return e.geo ? Object.keys(e.geo).map(function (id) { return { id: id, nombre: e.geo[id].nombre, localidad: e.geo[id].localidad }; }).sort(function (a, b) { return a.nombre.localeCompare(b.nombre, "es"); }) : []; },
      actualizar: function (filtros) { e.filtros = filtrosDe(Object.assign({}, e.filtros, filtros || {}), anios); pintarFiltros(); return pedir(); },
      ajustar: function () { if (e.mapa) e.mapa.resize(); },
      quitar: function () { e.quitado = true; nodo.removeEventListener("change", alCambio); nodo.removeEventListener("click", alClic); if (e.mapa) e.mapa.remove(); nodo.innerHTML = ""; nodo.classList.remove("smd"); },
    };
  }

  var api = { montar: montar, filtrosDe: filtrosDe, leerGeometria: leerGeometria, version: "1.0.0" };
  if (typeof module === "object" && module.exports) module.exports = api;
  else raiz.SKCMapaDemanda = api;
})(typeof window !== "undefined" ? window : this);
