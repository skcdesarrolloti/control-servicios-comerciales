/**
 * Avisos en fachada › Avisos por resolver: pasar un inmueble a la ruta de su barrio (commercial_routes_save, con su motivo y su
 * historial), decir que va por otra a propósito o volver a revisarlo (commercial_sign_control_accept). El servidor valida todo. Delegado: sirve con el listado recargado.
 */
(function () {
  "use strict";
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  function esc(text) { var node = document.createElement("span"); node.textContent = String(text || ""); return node.innerHTML; }

  function send(action, values) {
    var data = new FormData();
    data.set("action", action); data.set("nonce", runtime.nonce || "");
    Object.keys(values).forEach(function (key) { data.set(key, values[key]); });
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: data, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta. Intenta de nuevo."); }).then(function (json) {
        if (!response.ok || !json.success) throw new Error((json.data && json.data.message) || "No se pudo guardar.");
        return json.data;
      });
    }).catch(function (error) { window.Swal.showValidationMessage(error.message); return false; });
  }

  /** Historial del aviso: cuándo estuvo puesto (SignPeriods). También sale en Registros › Avisos. */
  function openHistory(code) {
    var load = function () {
      var data = new FormData();
      data.set("action", "commercial_sign_periods"); data.set("nonce", runtime.nonce || ""); data.set("codigo", code);
      return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: data, credentials: "same-origin" }).then(function (response) {
        return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta. Intenta de nuevo."); }).then(function (json) {
          if (!response.ok || !json.success) throw new Error((json.data && json.data.message) || "No se pudo abrir el historial.");
          return json.data;
        });
      });
    };
    load().then(function (data) {
      window.Swal.fire({ title: "Aviso del #" + code, width: 560, showConfirmButton: false, showCloseButton: true, html: data.html });
    }).catch(function (error) { window.Swal.fire({ icon: "error", title: "No se pudo abrir", text: error.message }); });
  }

  document.addEventListener("click", function (event) {
    var past = event.target.closest("[data-sign-history]");
    if (past && window.Swal) { openHistory(past.getAttribute("data-sign-history")); return; }
    var accept = event.target.closest("[data-sign-control-accept]"), revert = event.target.closest("[data-sign-control-revert]"), move = event.target.closest("[data-sign-control-move]"), button = accept || revert || move;
    if (!button || !window.Swal) return;
    var code = button.getAttribute(accept ? "data-sign-control-accept" : revert ? "data-sign-control-revert" : "data-sign-control-move"), label = button.getAttribute("data-label"), route = button.getAttribute("data-route");
    window.Swal.fire({
      title: accept ? "¿Por qué va por otra ruta?" : move ? "¿Pasar el #" + code + " a la " + label + "?" : "¿Volver a revisar el #" + code + "?", showCancelButton: true, confirmButtonText: accept ? "Guardar" : move ? "Pasar" : "Volver a revisar", cancelButtonText: "Cancelar", confirmButtonColor: "#735c00", showLoaderOnConfirm: true,
      html: move ? '<p class="text-xs text-secondary">Es la ruta de su barrio. Solo cambia este inmueble, queda en el historial de rutas y se puede deshacer en el mapa.</p>' : accept ? '<p class="text-xs text-secondary">El #' + esc(code) + ": " + esc(button.getAttribute("data-text")) + ". No cambia ninguna ruta: solo deja de salir como pendiente.</p>" : '<p class="text-xs text-secondary">Sale otra vez en «Ruta por corregir».</p>',
      input: accept || move ? "text" : undefined, inputValue: move ? "Pasa a la ruta de su barrio" : "", inputPlaceholder: "Por ejemplo: queda de paso en ese recorrido", inputAttributes: { maxlength: "300", "aria-label": "Motivo" },
      preConfirm: function (note) {
        return move ? send("commercial_routes_save", { op: "rutas", cambios: JSON.stringify([{ id: Number(button.getAttribute("data-barrio")), antes: Number(route), ruta: Number(route) }]), otras: "1", solo: code, motivo: note || "" })
          : send("commercial_sign_control_accept", { codigo: code, aceptar: accept ? "1" : "0", nota: accept ? note : "" });
      },
    }).then(function (answer) {
      if (!answer.isConfirmed) return;
      window.Swal.fire({ toast: true, position: "top-end", icon: "success", title: answer.value.message, showConfirmButton: false, timer: 4500 });
      var here = document.querySelector('[data-sign-control] [data-commercial-filter-link][aria-current="true"]');
      if (here) here.click(); else window.location.reload();
    });
  });
})();
