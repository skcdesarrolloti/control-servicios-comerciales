/**
 * Mapa de cobertura › Analizar por › Rutas de avisos: cómo va cada ruta. La tabla que las compara (avisos, precios, inmuebles y
 * demanda), con qué cifra se pinta el mapa y los avisos por atender de la ruta elegida. commercial-property-map.js entrega lo
 * que pasa los filtros; aquí solo se cuenta y se dibuja.
 *
 * Son dos rutas distintas: los inmuebles, los precios y la demanda van por la ruta del barrio; los avisos, por la del inmueble,
 * que es la que se recorre (RouteCatalog::signs, con la regla de SignState). Lo que falta dice «Sin dato», nunca cero.
 */
(function () {
  "use strict";
  /** Con menos inmuebles el promedio se muestra, pero no pinta el mapa ni se ordena como los demás. */
  var FEW = 5;
  var RAMP = ["#C9DAF5", "#97B5E8", "#6088D0", "#2F57A0", "#0B2E67"];
  var NO_DATA = "#D5CFC0";
  var GROUPS = { k: "Negocio", t: "Tipo de inmueble", d: "Destinación" };
  var LINES = { arriendo: { label: "Arriendo", cats: ["arriendo", "arriendo_venta"] }, venta: { label: "Venta", cats: ["venta", "arriendo_venta"] } };
  var STATES = ["vencido", "atrasado", "alerta", "nuevo", "ok", "sin_fecha"];
  var FIELD = "px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-xs text-on-surface";

  function esc(value) { return String(value == null ? "" : value).replace(/[&<>"']/g, function (ch) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[ch]; }); }
  function number(value, digits) { return Number(value || 0).toLocaleString("es-CO", { maximumFractionDigits: digits || 0 }); }
  function plural(count, one, many) { return number(count) + " " + (count === 1 ? one : many); }
  function icon(name) { return '<span class="material-symbols-outlined text-[16px]" aria-hidden="true">' + name + "</span>"; }

  /** Lo que la persona eligió ver; queda mientras no salga del mapa. */
  function view() {
    var today = new Date();
    // En los primeros meses todavía hay pocas búsquedas del año: se empieza por el anterior.
    return { tab: "avisos", group: "k", line: "arriendo", year: today.getFullYear() - (today.getMonth() < 3 ? 1 : 0), sort: "", down: true, paint: "", demand: {} };
  }

  /**
   * Lo de cada ruta. input: rutas; rows (los inmuebles con los filtros) y all (todos); routesOf(row); signs [{ruta, estado, dias,
   * plazo}]; barrios {ruta: cuántos}; sinRuta; mean(lista). Devuelve {id: bolsa, 0: sin ruta, todas: el total}.
   */
  function bags(input) {
    var out = {}, bag = function (id) { return out[id] || (out[id] = { id: id, barrios: 0, rows: [], all: [], signs: [], states: {} }); };
    input.rutas.forEach(function (route) { bag(route.id).barrios = input.barrios[route.id] || 0; });
    bag(0).barrios = input.sinRuta; bag("todas");
    [["rows", input.rows], ["all", input.all]].forEach(function (pair) {
      pair[1].forEach(function (row) {
        var ids = input.routesOf(row);
        (ids.length ? ids : [0]).forEach(function (id) { bag(id)[pair[0]].push(row); });
        out.todas[pair[0]].push(row);
      });
    });
    input.signs.forEach(function (sign) {
      [bag(sign.ruta), out.todas].forEach(function (item) { item.signs.push(sign); item.states[sign.estado] = (item.states[sign.estado] || 0) + 1; });
    });
    Object.keys(out).forEach(function (id) { if (id !== "todas") out.todas.barrios += out[id].barrios; });
    return out;
  }

  function count(value, sub) { return { value: value, text: number(value), sub: sub || "" }; }

  function average(input, bag, field, cats, unit) {
    var stats = input.mean(bag.rows.filter(function (row) { return cats.indexOf(row.k) >= 0 && row[field] > 0; }).map(function (row) { return row[field]; }));
    if (!stats.n) return { value: null, text: "Sin dato", sub: "" };
    return { value: Math.round(stats.mean), text: "$ " + number(stats.mean), few: stats.n < FEW, sub: stats.n < FEW ? "Muy pocos: " + stats.n : "de " + plural(stats.n, "inmueble", "inmuebles") + (stats.cv > 30 ? " · dispersos" : ""), unit: unit };
  }

  /** Las columnas de una pestaña. cell(bolsa) = {value, text, sub, few}; value null no pinta ni ordena. */
  function columns(state, tab) {
    var input = state.input, sum = function (bag, keys) { return keys.reduce(function (total, key) { return total + (bag.states[key] || 0); }, 0); };
    if (tab === "avisos") {
      var list = [
        { id: "avisos", label: "Avisos", cell: function (bag) { return count(bag.signs.length); } },
        { id: "ok", label: "Al día", cell: function (bag) { return count(sum(bag, ["ok"])); } },
        { id: "alerta", label: "Por vencer", tip: "Les faltan 10 días o menos para el retoque.", cell: function (bag) { return count(sum(bag, ["alerta"])); } },
        { id: "vencido", label: "Vencidos", bad: true, tip: "Ya pasó su plazo de retoque.", cell: function (bag) { return count(sum(bag, ["vencido"])); } },
        { id: "colocar", label: "Sin colocar", bad: true, tip: "El propietario quiere aviso y todavía no está puesto.", cell: function (bag) { var late = sum(bag, ["atrasado"]); return count(sum(bag, ["nuevo", "atrasado"]), late ? plural(late, "atrasado", "atrasados") : ""); } },
        { id: "sin_vencer", label: "Sin vencer", tip: "De los avisos puestos, cuántos no se han vencido.", cell: function (bag) {
          var good = sum(bag, ["ok", "alerta"]), placed = good + sum(bag, ["vencido"]);
          return placed ? { value: good / placed * 100, text: number(good / placed * 100) + " %", sub: number(good) + " de " + number(placed) } : { value: null, text: "Sin dato", sub: "" };
        } },
        { id: "mes", label: "Retoques al mes", tip: "Los que salen en promedio, según el plazo de cada aviso puesto.", cell: function (bag) {
          return count(Math.round(bag.signs.reduce(function (total, sign) { return total + (sign.estado === "nuevo" || sign.estado === "atrasado" || !sign.plazo ? 0 : 30 / sign.plazo); }, 0)));
        } },
      ];
      if (sum(input.bags.todas, ["sin_fecha"])) list.splice(5, 0, { id: "sin_fecha", label: "Sin fecha", tip: "Están puestos, pero no se sabe desde cuándo.", cell: function (bag) { return count(sum(bag, ["sin_fecha"])); } });
      return list;
    }
    if (tab === "precios") return [
      { id: "r_pub", label: "Arriendo por m²", tip: "Lo que piden los publicados en arriendo.", cell: function (bag) { return average(input, bag, "r2", ["arriendo", "arriendo_venta"]); } },
      { id: "c_pub", label: "Canon publicado", cell: function (bag) { return average(input, bag, "cn", ["arriendo", "arriendo_venta"]); } },
      { id: "r_arr", label: "Arrendado por m²", tip: "Lo que pagan los que ya están arrendados.", cell: function (bag) { return average(input, bag, "r2", ["arrendado"]); } },
      { id: "c_arr", label: "Canon arrendado", cell: function (bag) { return average(input, bag, "cn", ["arrendado"]); } },
      { id: "v_pub", label: "Venta por m²", cell: function (bag) { return average(input, bag, "v2", ["venta", "arriendo_venta"]); } },
    ];
    if (tab === "inmuebles") {
      var field = state.view.group, order = {}, name = function (value) { return field === "k" ? input.categories[value].label : value; };
      input.bags.todas.rows.forEach(function (row) { var key = row[field] || "Sin dato"; order[key] = (order[key] || 0) + 1; });
      var keys = field === "k" ? Object.keys(input.categories) : Object.keys(order).sort(function (a, b) { return order[b] - order[a] || a.localeCompare(b, "es"); });
      var top = keys.length > 6 ? keys.slice(0, 5) : keys, share = function (bag, test) {
        var total = bag.rows.length, own = bag.rows.filter(test).length;
        return count(own, total ? number(own / total * 100) + " %" : "");
      };
      var cols = [{ id: "barrios", label: "Barrios", cell: function (bag) { return count(bag.barrios); } }, { id: "inmuebles", label: "Inmuebles", cell: function (bag) { return count(bag.rows.length); } }].concat(top.map(function (key) {
        return { id: field + ":" + key, label: name(key), cell: function (bag) { return share(bag, function (row) { return (row[field] || "Sin dato") === key; }); } };
      }));
      if (top.length < keys.length) cols.push({ id: field + ":otros", label: "Otros", cell: function (bag) { return share(bag, function (row) { return top.indexOf(row[field] || "Sin dato") < 0; }); } });
      return cols;
    }
    var line = state.view.line, data = demandOf(state, line), offered = function (bag) { return bag.all.filter(function (row) { return LINES[line].cats.indexOf(row.k) >= 0; }).length; };
    var searches = function (bag) { return data && data.rutas ? data.rutas[bag.id] || 0 : null; };
    var missing = { value: null, text: "Sin dato", sub: "" };
    return [
      { id: "busquedas", label: "Búsquedas", tip: "Clientes que buscan en un solo barrio, y ese barrio es de la ruta.", cell: function (bag) { var value = searches(bag); return value === null ? missing : count(value, data.rutas.todas ? number(value / data.rutas.todas * 100, 1) + " %" : ""); } },
      { id: "publicados", label: "Publicados hoy", cell: function (bag) { return count(offered(bag)); } },
      { id: "por_publicado", label: "Búsquedas por publicado", tip: "Entre más alto, más clientes para lo que tenemos: conviene captar.", cell: function (bag) { var value = searches(bag), own = offered(bag); return value === null || !own ? missing : { value: value / own, text: number(value / own, 1), sub: own < FEW ? "Muy pocos publicados" : "", few: own < FEW }; } },
    ];
  }

  function demandOf(state, line) { return state.view.demand[line + "-" + state.view.year] || null; }

  /** Las búsquedas por barrio, como las cuenta Reportes; changed() las reparte (shareDemand). */
  function loadDemand(state, line) {
    var key = line + "-" + state.view.year, year = state.view.year;
    if (state.view.demand[key]) return;
    state.view.demand[key] = { cargando: true };
    state.tools.post("commercial_demand_map", { line: line, year: year }).then(function (data) {
      state.view.demand[key] = { territorios: data.demanda.territorios, total: Number((data.demanda.base || {}).busquedas) || 0 };
    }).catch(function (error) { state.view.demand[key] = { error: error.message }; }).then(function () { state.changed(); });
  }

  /** Cada búsqueda va a la ruta de su barrio. Son las que piden un solo barrio: se pueden sumar sin repetir. */
  function shareDemand(state) {
    Object.keys(state.view.demand).forEach(function (key) {
      var data = state.view.demand[key], routes = { todas: 0 };
      if (!data.territorios) return;
      data.territorios.forEach(function (zone) {
        var ids = state.input.routesOfPolygon(zone.id_poligono), own = Number(zone.busquedas) || 0;
        (ids.length ? ids : [0]).forEach(function (id) { routes[id] = (routes[id] || 0) + own; });
        routes.todas += own;
      });
      data.rutas = routes;
    });
  }

  function tabsOf(state) { return [["avisos", "Avisos", "signpost"], ["precios", "Precios", "sell"], ["inmuebles", "Inmuebles", "home_work"]].concat(state.input.demanda ? [["demanda", "Demanda", "person_search"]] : []); }

  /** La columna con la que se pinta el mapa y en qué pestaña está. */
  function painted(state) {
    if (!state.view.paint) return null;
    var parts = state.view.paint.split("|"), found = columns(state, parts[0]).filter(function (column) { return column.id === parts[1]; })[0];
    return found ? { tab: parts[0], column: found } : null;
  }

  /** Hasta cinco grupos con el mismo número de rutas, para que una muy grande no deje a las demás iguales. */
  function scale(state) {
    var chosen = painted(state);
    if (!chosen) return null;
    var cells = state.input.rutas.map(function (route) { return { id: route.id, cell: chosen.column.cell(state.input.bags[route.id]) }; });
    var valid = cells.filter(function (item) { return item.cell.value !== null && !item.cell.few; }).sort(function (a, b) { return a.cell.value - b.cell.value; });
    var different = valid.map(function (item) { return item.cell.text; }).filter(function (text, index, all) { return all.indexOf(text) === index; });
    var size = Math.min(RAMP.length, different.length), classes = [], colors = {};
    valid.forEach(function (item, index) {
      var last = classes[classes.length - 1], position = size === different.length ? different.indexOf(item.cell.text) : Math.floor(index * size / valid.length);
      // Dos rutas con la misma cifra llevan el mismo color.
      if (last && last.to.text === item.cell.text) { last.ids.push(item.id); return; }
      if (last && last.position === position) { last.to = item.cell; last.ids.push(item.id); return; }
      classes.push({ position: position, from: item.cell, to: item.cell, ids: [item.id] });
    });
    classes.forEach(function (item, index) { item.color = RAMP[classes.length === 1 ? 2 : Math.round(index * (RAMP.length - 1) / (classes.length - 1))]; item.ids.forEach(function (id) { colors[id] = item.color; }); });
    return { label: chosen.column.label, column: chosen.column, classes: classes, colors: colors, missing: cells.length > valid.length };
  }

  function legend(state) {
    var info = state.scale, line = function (color, text) { return '<div style="display:flex;align-items:center;gap:6px;margin-top:3px"><span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:' + color + ';flex:none"></span><span>' + text + "</span></div>"; };
    return '<p style="font-weight:700;margin:0 0 6px">' + esc(info.label) + " · por ruta</p>" + info.classes.slice().reverse().map(function (item) { return line(item.color, esc(item.from.text === item.to.text ? item.from.text : item.from.text + " a " + item.to.text)); }).join("")
      + (info.missing ? line(NO_DATA, "Sin dato o muy pocos") : "") + line("#E3E6EE", "Sin ruta");
  }

  function cellHtml(column, bag) {
    var cell = column.cell(bag), quiet = cell.value === null || cell.few || cell.value === 0;
    return '<td class="px-3 py-2.5 text-right whitespace-nowrap"><span class="' + (quiet ? "text-secondary" : "font-bold " + (column.bad ? "text-error" : "text-on-surface")) + '">' + esc(cell.text) + "</span>" + (cell.sub ? '<span class="block text-[11px] text-secondary">' + esc(cell.sub) + "</span>" : "") + "</td>";
  }

  function notes(state) {
    var tab = state.view.tab, tail = "Los inmuebles van por la ruta de su barrio. Siguen los filtros de arriba.";
    if (tab === "avisos") return "Son los inmuebles publicados que llevan aviso, por la ruta de cada inmueble, que es la que se recorre. Siguen los filtros de arriba. Los plazos son los de Avisos en fachada.";
    if (tab === "precios") return "El promedio deja fuera los valores atípicos. Con menos de " + FEW + " inmuebles dice «Muy pocos» y no pinta el mapa; «dispersos» quiere decir que los valores son muy distintos entre sí. " + tail;
    if (tab === "inmuebles") return tail;
    var data = demandOf(state, state.view.line);
    if (!data || data.cargando || data.error) return "";
    return "De " + plural(data.total, "búsqueda", "búsquedas") + (state.input.demandaEquipo ? "" : " de tus tareas") + " en " + state.view.year + ", " + number(data.rutas.todas) + " piden un solo barrio y ese barrio está en el mapa: son las que se reparten. Las demás aceptan varios barrios, quedan fuera o no dicen dónde. No cambian con los filtros de arriba.";
  }

  function render(state) {
    var box = state.box, input = state.input, current = state.view, tabs = tabsOf(state);
    if (current.tab === "demanda") loadDemand(state, current.line);
    var cols = columns(state, current.tab), sorted = cols.filter(function (column) { return column.id === current.sort; })[0];
    var routes = input.rutas.slice();
    if (sorted) routes.sort(function (a, b) {
      var x = sorted.cell(input.bags[a.id]), y = sorted.cell(input.bags[b.id]), low = function (cell) { return cell.value === null || cell.few ? 1 : 0; };
      return low(x) - low(y) || (current.down ? y.value - x.value : x.value - y.value);
    });
    var data = current.tab === "demanda" ? demandOf(state, current.line) : null;
    var pick = function (name, options, value, label) { return '<label class="inline-flex items-center gap-2 text-xs font-bold text-on-surface">' + label + '<select class="' + FIELD + '" data-routes-view="' + name + '">' + options.map(function (item) { return '<option value="' + esc(item[0]) + '"' + (String(item[0]) === String(value) ? " selected" : "") + ">" + esc(item[1]) + "</option>"; }).join("") + "</select></label>"; };
    var years = (input.anios || []).map(function (year) { return [year, year]; });
    var controls = current.tab === "inmuebles" ? pick("group", Object.keys(GROUPS).map(function (key) { return [key, GROUPS[key]]; }), current.group, "Ver por")
      : current.tab === "demanda" ? pick("line", Object.keys(LINES).map(function (key) { return [key, LINES[key].label]; }), current.line, "Línea") + pick("year", years, current.year, "Año") : "";
    var row = function (id, name, color, kind) {
      var on = kind === "ruta" && String(id) === state.input.elegida;
      return '<tr class="border-t border-surface-container ' + (kind === "todas" ? "bg-surface-container-low" : on ? "bg-surface-container" : "") + '" data-routes-row="' + id + '"><th scope="row" class="px-3 py-2.5 text-left font-bold text-on-surface whitespace-nowrap sticky left-0 ' + (kind === "todas" ? "bg-surface-container-low" : on ? "bg-surface-container" : "bg-surface-container-lowest") + '">'
        + (kind === "todas" ? esc(name) : '<button type="button" class="inline-flex items-center gap-2 font-bold hover:text-primary hover:underline cursor-pointer" data-property-map-route-pick="' + (id || "sin") + '" aria-pressed="' + on + '"><span class="w-3 h-3 rounded shrink-0" style="background:' + esc(color) + '" aria-hidden="true"></span>' + esc(name) + "</button>") + "</th>"
        + cols.map(function (column) { return cellHtml(column, input.bags[id]); }).join("") + "</tr>";
    };
    var left = box.querySelector("[data-routes-table]") ? box.querySelector("[data-routes-table]").scrollLeft : 0;
    box.innerHTML = '<div class="bg-surface-container-lowest p-6 rounded-3xl border border-surface-container shadow-xs space-y-4">'
      + '<div class="flex flex-wrap items-start justify-between gap-4"><div class="flex items-start gap-3"><span class="scm-head-icon w-11 h-11 rounded-2xl bg-primary/10 text-primary flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[22px]" aria-hidden="true">table_chart</span></span><div><h2 class="text-base font-bold text-on-surface">Cómo va cada ruta</h2><p class="text-xs text-secondary mt-0.5">Toca una ruta para verla sola en el mapa, o el título de una columna para ordenar.</p></div></div>'
      + "</div>"
      + '<div class="flex flex-wrap items-center justify-between gap-3"><div class="flex flex-wrap gap-2" role="tablist" aria-label="Qué comparar">' + tabs.map(function (tab) {
        var on = tab[0] === current.tab;
        return '<button type="button" role="tab" aria-selected="' + on + '" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold cursor-pointer transition-colors ' + (on ? "bg-inverse-surface text-on-secondary" : "bg-surface-container text-on-surface hover:bg-surface-container-high") + '" data-routes-view-tab="' + tab[0] + '">' + icon(tab[2]) + tab[1] + "</button>";
      }).join("") + '</div><div class="flex flex-wrap gap-3">' + controls + "</div></div>"
      + (data && data.error ? '<div class="p-8 rounded-2xl bg-surface-container-low text-center space-y-2" role="alert"><span class="material-symbols-outlined text-[32px] text-error" aria-hidden="true">cloud_off</span><p class="text-xs font-semibold text-on-surface">' + esc(data.error) + '</p><button type="button" class="px-4 py-2 rounded-xl bg-primary text-white text-xs font-semibold cursor-pointer" data-routes-view-retry>Intentar de nuevo</button></div>'
        : data && data.cargando ? '<div class="p-8 rounded-2xl bg-surface-container-low text-center space-y-2" role="status" data-routes-loading-demand><span class="material-symbols-outlined text-[32px] text-primary animate-spin" aria-hidden="true">progress_activity</span><p class="text-xs font-semibold text-on-surface">Contando las búsquedas de cada ruta…</p><p class="text-[11px] text-secondary">Puede tardar unos segundos.</p></div>'
        : '<div class="overflow-x-auto rounded-2xl border border-surface-container" data-routes-table tabindex="0" role="region" aria-label="Comparación de las rutas"><table class="w-full text-xs"><thead><tr class="bg-surface-container-low text-secondary"><th scope="col" class="px-3 py-2.5 text-left font-semibold sticky left-0 bg-surface-container-low">Ruta</th>' + cols.map(function (column) {
          var on = column.id === current.sort;
          return '<th scope="col" class="px-3 py-2.5 text-right font-semibold" aria-sort="' + (on ? (current.down ? "descending" : "ascending") : "none") + '"><button type="button" class="inline-flex items-center gap-1 cursor-pointer text-right hover:text-on-surface ' + (on ? "text-on-surface font-bold" : "") + '" data-routes-sort="' + esc(column.id) + '"' + (column.tip ? ' data-scm-tip="' + esc(column.label) + '" data-scm-tip-detail="' + esc(column.tip) + '"' : "") + ">" + esc(column.label) + (on ? icon(current.down ? "arrow_downward" : "arrow_upward") : "") + "</button></th>";
        }).join("") + "</tr></thead><tbody>" + routes.map(function (route) { return row(route.id, state.tools.label(route.nombre), route.color, "ruta"); }).join("") + row(0, "Sin ruta", "#E3E6EE", "sin") + row("todas", "Todas", "", "todas") + "</tbody></table></div>")
      + '<p class="text-[11px] text-secondary" data-routes-notes>' + esc(notes(state)) + "</p></div>";
    if (left) box.querySelector("[data-routes-table]").scrollLeft = left;
  }

  /** Con qué se pinta el mapa. Va en el panel, junto al mapa, para ver el cambio. */
  function paintField(state) {
    return '<label class="block text-xs font-bold text-on-surface">Pintar el mapa por<select class="mt-1.5 block w-full ' + FIELD + '" data-routes-view="paint"><option value="">Cada ruta con su color</option>' + tabsOf(state).map(function (tab) {
      return '<optgroup label="' + esc(tab[1]) + '">' + columns(state, tab[0]).map(function (column) { var id = tab[0] + "|" + column.id; return '<option value="' + esc(id) + '"' + (id === state.view.paint ? " selected" : "") + ">" + esc(column.label) + "</option>"; }).join("") + "</optgroup>";
    }).join("") + "</select></label>";
  }

  function dayText(sign) {
    var left = sign.plazo - sign.dias;
    if (sign.estado === "vencido") return left === 0 ? "Vence hoy" : "Vencido hace " + plural(-left, "día", "días");
    if (sign.estado === "atrasado") return "Sin colocar, con " + plural(-left, "día", "días") + " de atraso";
    return "Vence en " + plural(left, "día", "días");
  }

  /** Lo de la ruta elegida, en el panel: sus cifras y los avisos por atender, primero los más atrasados. */
  function card(state, id, accordion) {
    var bag = state.input.bags[id === "sin" ? 0 : id], route = state.input.rutas.filter(function (item) { return String(item.id) === String(id); })[0];
    if (!bag) return "";
    var todo = bag.signs.filter(function (sign) { return ["vencido", "atrasado", "alerta"].indexOf(sign.estado) >= 0; }).sort(function (a, b) { return STATES.indexOf(a.estado) - STATES.indexOf(b.estado) || (b.dias - b.plazo) - (a.dias - a.plazo); });
    var line = function (column) { var cell = column.cell(bag); return '<li class="flex items-baseline justify-between gap-2 text-xs"><span class="text-secondary">' + esc(column.label) + '</span><strong class="' + (column.bad && cell.value ? "text-error" : "text-on-surface") + '">' + esc(cell.text) + (cell.sub ? ' <span class="font-normal text-[11px] text-secondary">' + esc(cell.sub) + "</span>" : "") + "</strong></li>"; };
    var items = todo.slice(0, 60).map(function (sign) {
      return '<li class="py-1.5 text-[11px]"><button type="button" class="font-bold text-primary hover:underline cursor-pointer text-xs" data-commercial-property-detail="' + esc(sign.codigo) + '" data-scm-tip="Ficha" data-scm-tip-detail="Ver toda la información y las fotos del inmueble.">#' + esc(sign.codigo) + "</button>" + (sign.barrio ? ' <span class="text-secondary">' + esc(sign.barrio) + "</span>" : "") + '<span class="block ' + (sign.estado === "alerta" ? "text-secondary" : "text-error font-semibold") + '">' + dayText(sign) + "</span></li>";
    }).join("");
    return '<section class="space-y-3 pb-4 border-b border-surface-container" data-routes-card><div><h2 class="text-base font-bold text-on-surface">' + esc(route ? state.tools.label(route.nombre) : "Sin ruta") + '</h2><p class="text-[11px] text-secondary">' + (route ? (route.responsable ? esc(route.responsable.nombre) : "Sin responsable") + " · " : "") + plural(bag.barrios, "barrio", "barrios") + " · " + plural(bag.rows.length, "inmueble", "inmuebles") + "</p></div>"
      + '<ul class="space-y-1">' + columns(state, "avisos").map(line).join("") + "</ul>"
      + (todo.length ? accordion("r-avisos", "data-routes-todo", '<span class="text-xs font-bold text-on-surface">Avisos por atender</span><span class="ml-auto px-2 py-0.5 rounded-full bg-inverse-surface text-on-secondary text-[11px] font-bold">' + number(todo.length) + "</span>", '<ul class="divide-y divide-surface-container">' + items + "</ul>" + (todo.length > 60 ? '<p class="text-[11px] text-secondary">Y ' + number(todo.length - 60) + " más.</p>" : ""))
        : '<p class="text-[11px] text-secondary">' + (bag.signs.length ? "No hay avisos por atender." : "No tiene avisos.") + "</p>") + "</section>";
  }

  window.SCMRoutesCompare = {
    NO_DATA: NO_DATA,
    /** tools: panel (donde va paintField), post(acción, valores) y label(ruta). changed() vuelve a pintar el mapa y la tabla. */
    mount: function (box, tools, changed) {
      var state = { box: box, tools: tools, view: view(), input: null, scale: null, changed: changed };
      box.addEventListener("click", function (event) {
        var tab = event.target.closest("[data-routes-view-tab]"), sort = event.target.closest("[data-routes-sort]");
        if (tab) { state.view.tab = tab.getAttribute("data-routes-view-tab"); state.view.sort = ""; render(state); box.querySelector('[data-routes-view-tab="' + state.view.tab + '"]').focus(); }
        if (sort) { var id = sort.getAttribute("data-routes-sort"); state.view.down = state.view.sort === id ? !state.view.down : true; state.view.sort = id; render(state); }
        if (event.target.closest("[data-routes-view-retry]")) { delete state.view.demand[state.view.line + "-" + state.view.year]; render(state); }
      });
      var pick = function (event) {
        var field = event.target.closest("[data-routes-view]");
        if (!field) return;
        var name = field.getAttribute("data-routes-view");
        state.view[name] = name === "year" ? Number(field.value) : field.value;
        if (name === "group") { state.view.sort = ""; if (/^inmuebles\|[ktd]:/.test(state.view.paint)) state.view.paint = ""; }
        // Se abre la pestaña de la cifra elegida, para ver los números de lo que se pinta.
        if (name === "paint" && field.value) state.view.tab = field.value.split("|")[0];
        changed();
        var again = (tools.panel.contains(field) || name === "paint" ? tools.panel : box).querySelector('[data-routes-view="' + name + '"]'); if (again) again.focus({ preventScroll: true });
      };
      box.addEventListener("change", pick); tools.panel.addEventListener("change", pick);
      return {
        update: function (input) { input.bags = bags(input); state.input = input; shareDemand(state); if (/^demanda\|/.test(state.view.paint)) loadDemand(state, state.view.line); state.scale = scale(state); render(state); },
        color: function (id) { return state.scale ? state.scale.colors[id] || NO_DATA : ""; },
        legend: function () { return state.scale ? legend(state) : ""; },
        value: function (id) { return state.scale ? state.scale.label + ": " + state.scale.column.cell(state.input.bags[id]).text : ""; },
        signs: function (id) { return state.input.bags[id] ? state.input.bags[id].signs.length : 0; },
        paintField: function () { return paintField(state); },
        card: function (id, accordion) { return card(state, id, accordion); },
      };
    },
  };
})();
