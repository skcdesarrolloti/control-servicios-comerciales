/*
 * Borradores de formularios en la base (CommercialFormDrafts, scm_form_drafts): se recuperan en cualquier equipo hasta
 * guardar el registro. El navegador guarda también una copia local por si se cae la conexión; al cargar se usa la más
 * reciente de las dos. Lo usan el ingreso del inmueble (commercial-property-entry.js) y el mandato
 * (commercial-mandate-form.js). Los archivos no se guardan.
 */
(function () {
  "use strict";
  if (window.SCMDrafts) return;
  var app = document.getElementById("scm-app"), runtime = {};
  try { runtime = JSON.parse((app && app.getAttribute("data-scm-runtime")) || "{}"); } catch (_error) {}
  var timers = {};

  function localKey(form, key) { return "scm-draft:" + form + ":" + key; }
  async function request(action, fields) {
    var body = new FormData();
    body.set("action", action); body.set("nonce", runtime.nonce || "");
    Object.keys(fields).forEach(function (name) { body.set(name, fields[name]); });
    var response = await fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body, credentials: "same-origin" });
    var payload = await response.json();
    if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo guardar el borrador.");
    return payload.data || {};
  }
  function stamp(text) { var time = Date.parse(String(text || "").replace(" ", "T")); return isNaN(time) ? 0 : time; }
  function clock(time) { return new Date(time).toLocaleTimeString("es-CO", { hour: "2-digit", minute: "2-digit" }); }

  window.SCMDrafts = {
    /** El borrador más reciente (panel o este equipo): {data, saved (ms), source} o null. */
    load: async function (form, key) {
      var local = null, remote = null;
      try { local = JSON.parse(window.localStorage.getItem(localKey(form, key)) || "null"); } catch (_error) {}
      try {
        var result = await request("commercial_form_draft_load", { formulario: form, clave: key });
        if (result.borrador) remote = { data: result.borrador.datos, saved: stamp(result.borrador.updated_at), source: "panel" };
      } catch (_error) { /* Sin conexión: queda la copia local. */ }
      if (local && local.data && Date.now() - local.saved > 30 * 864e5) local = null;
      if (local) local.source = "equipo";
      if (!remote) return local;
      if (!local) return remote;
      return local.saved > remote.saved + 2000 ? local : remote;
    },
    /** Guarda después de una pausa; onStatus(texto) informa dónde quedó. */
    save: function (form, key, data, onStatus) {
      var id = form + ":" + key, saved = Date.now();
      try { window.localStorage.setItem(localKey(form, key), JSON.stringify({ saved: saved, data: data })); } catch (_error) {}
      if (onStatus) onStatus("Guardando…");
      window.clearTimeout(timers[id]);
      timers[id] = window.setTimeout(function () {
        request("commercial_form_draft_save", { formulario: form, clave: key, datos: JSON.stringify(data) }).then(function () {
          if (onStatus) onStatus("Guardado en el panel · " + clock(Date.now()));
        }).catch(function () {
          if (onStatus) onStatus("Sin conexión: guardado en este equipo · " + clock(saved));
        });
      }, 1500);
    },
    remove: function (form, key) {
      var id = form + ":" + key;
      window.clearTimeout(timers[id]);
      try { window.localStorage.removeItem(localKey(form, key)); } catch (_error) {}
      return request("commercial_form_draft_delete", { formulario: form, clave: key }).catch(function () {});
    },
  };
})();
