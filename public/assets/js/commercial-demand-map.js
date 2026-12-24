/**
 * Mapa de cobertura › Analizar por › Demanda · búsquedas únicas. Monta el componente de assets/mapa-demanda con los datos del
 * panel (DemandMap) y deja decir dónde queda una zona que no está en el mapa (ZoneEquivalences). commercial-property-map.js
 * cambia entre este mapa y los demás modos, que siguen igual.
 */
(function () {
  "use strict";
  var FIELD = "w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface";

  function runtime() { var app = document.getElementById("scm-app"); try { return JSON.parse((app && app.getAttribute("data-scm-runtime")) || "{}") || {}; } catch (_error) { return {}; } }
  function esc(text) { var node = document.createElement("span"); node.textContent = String(text == null ? "" : text); return node.innerHTML.replace(/"/g, "&quot;"); }
  function post(action, values) {
    var config = runtime(), body = new FormData();
    body.set("action", action); body.set("nonce", config.nonce || "");
    Object.keys(values).forEach(function (key) { body.set(key, values[key]); });
    return fetch(config.ajaxUrl || "api.php", { method: "POST", body: body, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta. Intenta de nuevo."); }).then(function (json) {
        if (!response.ok || !json.success) throw new Error((json.data && json.data.message) || "No se pudo completar.");
        return json.data;
      });
    });
  }

  /** Los filtros van en la dirección con los nombres que usa Gestión Financiera, para poder volver al mismo corte. */
  function remember(filters) {
    var url = new URL(window.location.href);
    url.searchParams.set("analizar", "demanda");
    [["line", filters.linea], ["year", filters.anio], ["month", filters.mes], ["month_to", filters.mes_hasta], ["geoRange", filters.rango]].forEach(function (pair) { url.searchParams.set(pair[0], pair[1]); });
    window.history.replaceState(window.history.state, "", url);
  }
  function forget() {
    var url = new URL(window.location.href);
    ["analizar", "line", "year", "month", "month_to", "geoRange"].forEach(function (key) { url.searchParams.delete(key); });
    window.history.replaceState(window.history.state, "", url);
  }

  function options(map) { return Object.keys(map).map(function (key) { return '<option value="' + esc(key) + '">' + esc(map[key]) + "</option>"; }).join(""); }

  /** Qué es esa zona, con su fuente y su motivo. No cambia tareas ni inmuebles. */
  function resolve(config, map, zone, reload) {
    if (!window.Swal) return;
    var places = map.territorios().map(function (item) { return '<option value="' + esc(item.id) + '">' + esc(item.nombre) + (item.localidad ? " · " + esc(item.localidad) : "") + "</option>"; }).join("");
    window.Swal.fire({
      title: "¿Dónde queda " + zone.nombre + "?", width: 560, showCancelButton: true, confirmButtonText: "Guardar", cancelButtonText: "Cancelar", confirmButtonColor: "#735c00", focusConfirm: false, showLoaderOnConfirm: true,
      html: '<div class="space-y-3 text-left" data-zone-form><p class="text-xs text-secondary">Vale para todas las búsquedas que digan «' + esc(zone.nombre) + "», también en Reportes y en Gestión Financiera. No cambia ninguna tarea y se puede revertir." + (zone.observados.length ? " Su anuncio está en <strong>" + esc(zone.observados.map(function (item) { return item.nombre; }).join(", ")) + "</strong>." : "") + "</p>"
        + '<label class="block text-xs font-bold text-on-surface">Qué es *<select name="decision" class="mt-1.5 ' + FIELD + '"><option value="">Selecciona</option>' + options(config.decisiones) + "</select></label>"
        + '<label class="block text-xs font-bold text-on-surface" data-zone-for="barrio" style="display:none">Barrio del mapa *<select name="id_poligono" class="mt-1.5 ' + FIELD + '"><option value="">Selecciona</option>' + places + "</select></label>"
        + '<label class="block text-xs font-bold text-on-surface" data-zone-for="otro_municipio" style="display:none">Municipio *<input name="municipio" maxlength="60" autocomplete="off" class="mt-1.5 ' + FIELD + '"></label>'
        + '<label class="block text-xs font-bold text-on-surface">Cómo lo sabes *<select name="fuente" class="mt-1.5 ' + FIELD + '"><option value="">Selecciona</option>' + options(config.fuentes) + "</select></label>"
        + '<label class="block text-xs font-bold text-on-surface">Motivo *<input name="motivo" maxlength="300" autocomplete="off" class="mt-1.5 ' + FIELD + '" placeholder="Por ejemplo: el conjunto queda en ese barrio"></label></div>',
      didOpen: function (popup) {
        popup.addEventListener("input", function () { window.Swal.resetValidationMessage(); });
        popup.querySelector("[name=decision]").addEventListener("change", function (event) { popup.querySelectorAll("[data-zone-for]").forEach(function (node) { node.style.display = node.getAttribute("data-zone-for") === event.target.value ? "" : "none"; }); });
      },
      preConfirm: function () {
        var values = { nombre: zone.nombre };
        window.Swal.getPopup().querySelectorAll("[data-zone-form] [name]").forEach(function (field) { values[field.name] = field.value; });
        return post("commercial_zone_save", values).catch(function (error) { window.Swal.showValidationMessage(error.message); return false; });
      },
    }).then(function (answer) {
      if (!answer.isConfirmed) return;
      window.Swal.fire({ toast: true, position: "top-end", icon: "success", title: answer.value.message, showConfirmButton: false, timer: 4500 });
      reload();
    });
  }

  /** Lo que ya se decidió, para revisarlo o revertirlo. */
  function history(config, map) {
    post("commercial_zone_history", {}).then(function (data) {
      window.Swal.fire({
        title: "Zonas revisadas", width: 680, showConfirmButton: false, showCloseButton: true,
        html: data.historial.length ? '<div class="text-left divide-y divide-surface-container">' + data.historial.map(function (item) {
          return '<div class="py-3 flex items-start justify-between gap-3 text-xs"><div><p class="font-bold text-on-surface">' + esc(item.nombre) + " → " + esc(item.decision) + '</p><p class="text-secondary">' + esc([item.fuente, item.motivo].filter(Boolean).join(". ")) + '</p><p class="text-secondary">' + esc(item.fecha + " · " + item.quien) + "</p></div>"
            + (item.vigente ? '<button type="button" class="shrink-0 px-3 py-1.5 rounded-xl bg-surface-container-low hover:bg-surface-container border border-outline-variant/30 text-xs font-semibold cursor-pointer" data-zone-revert="' + esc(item.nombre) + '">Revertir</button>' : "") + "</div>";
        }).join("") + "</div>" : '<p class="text-sm text-secondary">Todavía no se ha revisado ninguna.</p>',
        didOpen: function (popup) {
          popup.addEventListener("click", function (event) {
            var button = event.target.closest("[data-zone-revert]");
            if (!button) return;
            var name = button.getAttribute("data-zone-revert");
            window.Swal.fire({ title: "¿Revertir " + name + "?", input: "text", inputLabel: "Motivo", inputAttributes: { maxlength: "300" }, showCancelButton: true, confirmButtonText: "Revertir", cancelButtonText: "Cancelar", confirmButtonColor: "#735c00", showLoaderOnConfirm: true,
              preConfirm: function (reason) { return post("commercial_zone_save", { nombre: name, decision: "revertida", motivo: reason || "" }).catch(function (error) { window.Swal.showValidationMessage(error.message); return false; }); },
            }).then(function (answer) { if (answer.isConfirmed) { map.actualizar(); window.Swal.fire({ toast: true, position: "top-end", icon: "success", title: answer.value.message, showConfirmButton: false, timer: 4500 }); } });
          });
        },
      });
    }).catch(function (error) { window.Swal.fire({ icon: "error", title: "No se pudo abrir", text: error.message }); });
  }

  window.SCMDemandMap = {
    /** Muestra el mapa en su caja; la primera vez lo monta. @param config lo de DemandMap en CommercialPropertyMapView */
    show: function (box, config, geometry) {
      box.hidden = false;
      if (box.scmDemandMap) { box.scmDemandMap.ajustar(); remember(box.scmDemandMap.filtros()); return; }
      var stage = box.querySelector("[data-demand-map-stage]"), map, fresh = "";
      map = window.SKCMapaDemanda.montar(stage, {
        geometria: geometry, filtros: config.filtros, anios: config.anios, alCambiar: remember,
        leer: function (filters) {
          var values = { line: filters.linea, year: filters.anio, month: filters.mes, month_to: filters.mes_hasta, tipo: filters.tipo, nuevo: fresh };
          fresh = "";
          return post("commercial_demand_map", values).then(function (data) { return data.demanda; });
        },
        alResolver: config.homologar ? function (zone, reload) { resolve(config, map, zone, function () { fresh = "1"; reload(); }); } : null,
      });
      box.scmDemandMap = map;
      remember(map.filtros());
      box.addEventListener("click", function (event) { if (event.target.closest("[data-demand-map-history]")) history(config, { actualizar: function () { fresh = "1"; map.actualizar(); } }); });
    },
    hide: function (box) { if (!box.hidden) forget(); box.hidden = true; },
  };
})();
