(function () {
  "use strict";
  // Ofertas de compra de la tarea (SCM\Commercial\CommercialPurchaseOffers): la oferta del cliente y lo que respondió el propietario.
  var app = document.getElementById("scm-app");
  if (!app) return;
  var runtime = {};
  try { runtime = JSON.parse(app.getAttribute("data-scm-runtime") || "{}"); } catch (_error) {}
  var FIELD = "mt-1 w-full px-3 py-2 rounded-xl bg-surface-container-low border border-outline-variant/40 text-sm text-on-surface font-normal";

  function esc(text) { var node = document.createElement("span"); node.textContent = String(text == null ? "" : text); return node.innerHTML.replace(/"/g, "&quot;"); }
  function money(value) { return "$ " + Number(value || 0).toLocaleString("es-CO"); }
  function send(action, body) {
    body.set("action", action);
    body.set("nonce", runtime.nonce || "");
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: body, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { throw new Error("No se pudo procesar la respuesta del servidor."); }).then(function (payload) {
        if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || "No se pudo completar la operación.");
        return payload.data || {};
      });
    });
  }
  function label(text, control, part) { return '<label class="block text-xs font-semibold text-secondary"' + (part ? ' data-offer-part="' + part + '"' : "") + ">" + text + control + "</label>"; }
  function select(name, options) {
    return '<select data-offer="' + name + '" class="' + FIELD + '">' + options.map(function (item) { return '<option value="' + esc(item[0]) + '"' + (item[2] ? " disabled" : "") + ">" + esc(item[1]) + "</option>"; }).join("") + "</select>";
  }
  function markup(data) {
    var open = data.ofertas.filter(function (offer) { return offer.abierta; });
    var steps = Object.keys(data.pasos).filter(function (key) { return key === "presentada" || open.length; }).map(function (key) { return [key, data.pasos[key].nombre]; });
    var history = data.ofertas.map(function (offer) {
      return '<div class="p-3 rounded-2xl border border-surface-container text-sm" data-offer-item><div class="flex flex-wrap items-center justify-between gap-2"><strong class="text-on-surface">Inmueble #' + esc(offer.codigo) + (offer.valor ? " · " + money(offer.valor) : "") + '</strong><span class="px-2 py-0.5 rounded-full bg-surface-container text-xs font-semibold text-on-surface">' + esc(offer.estado) + "</span></div>" +
        offer.pasos.map(function (step) { return '<p class="mt-1 text-xs text-secondary">' + esc(step.fecha) + " · " + esc(step.paso) + (step.valor ? " " + money(step.valor) : "") + (step.detalle ? ". " + esc(step.detalle) : "") + " · " + esc(step.quien) + "</p>"; }).join("") + "</div>";
    }).join("");
    return '<div class="space-y-3 text-left" data-purchase-offers>' + history +
      (data.inmuebles.length ? '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">' +
        label("¿Qué pasó? *", select("paso", steps)) +
        label("Fecha *", '<input type="date" data-offer="fecha" max="' + esc(data.hoy) + '" value="' + esc(data.hoy) + '" class="' + FIELD + '">') +
        label("Inmueble *", select("codigo", data.inmuebles.map(function (item) { return [item.codigo, "#" + item.codigo + " · " + item.titulo + (item.disponible ? "" : " (vendido)"), !item.disponible]; })), "nueva") +
        label("Oferta *", select("oferta", open.map(function (offer) { return [offer.id, "#" + offer.codigo + (offer.valor ? " · " + money(offer.valor) : "")]; })), "respuesta") +
        label("Valor en pesos *", '<input type="text" inputmode="numeric" data-offer="valor" class="' + FIELD + '" placeholder="Ej.: 350.000.000">', "valor") +
        label("Cómo paga", select("forma_pago", [["", "Por confirmar"]].concat(data.formas_pago.map(function (item) { return [item, item]; }))), "nueva") + "</div>" +
        label("Detalle", '<input type="text" maxlength="500" data-offer="detalle" class="' + FIELD + '" placeholder="Condiciones, plazo o por qué">') +
        '<p class="text-xs text-secondary">No cierra la tarea ni marca el inmueble vendido.</p>'
        : '<p class="p-3 rounded-2xl border border-surface-container text-sm text-secondary">Cotiza primero el inmueble: la oferta se registra sobre el de la tarea o uno cotizado.</p>') + "</div>";
  }
  function parts(popup, data) {
    var step = popup.querySelector('[data-offer="paso"]');
    if (!step) return;
    var show = { nueva: step.value === "presentada", respuesta: step.value !== "presentada", valor: data.pasos[step.value].valor };
    popup.querySelectorAll("[data-offer-part]").forEach(function (node) { node.classList.toggle("hidden", !show[node.getAttribute("data-offer-part")]); });
  }
  function save(task) {
    var body = new FormData();
    body.set("ticket_pk", task);
    window.Swal.getPopup().querySelectorAll("[data-offer]").forEach(function (item) { body.set(item.getAttribute("data-offer"), item.value.trim()); });
    return send("commercial_ticket_offer_save", body).catch(function (error) { window.Swal.showValidationMessage(error.message); return false; });
  }
  function open(button) {
    if (!window.Swal) return;
    var task = button.getAttribute("data-commercial-purchase-offers");
    var body = new FormData();
    body.set("ticket_pk", task);
    button.disabled = true;
    send("commercial_ticket_offers", body).then(function (data) {
      return window.Swal.fire({
        title: "Ofertas de compra", html: markup(data), width: 680, focusConfirm: false, showCancelButton: true, showConfirmButton: data.inmuebles.length > 0, confirmButtonText: "Guardar", cancelButtonText: "Cerrar", confirmButtonColor: "#735c00", showLoaderOnConfirm: true,
        didOpen: function (popup) {
          parts(popup, data);
          popup.addEventListener("input", function (event) {
            window.Swal.resetValidationMessage();
            if (event.target.getAttribute("data-offer") === "paso") parts(popup, data);
            if (event.target.getAttribute("data-offer") === "valor") {
              var digits = event.target.value.replace(/\D/g, "");
              event.target.value = digits ? Number(digits).toLocaleString("es-CO") : "";
            }
          });
        },
        preConfirm: function () { return save(task); },
      });
    }).then(function (answer) {
      if (!answer.isConfirmed) return;
      if (window.SCMCommercialReloadCase) window.SCMCommercialReloadCase(task);
      window.Swal.fire({ toast: true, position: "top-end", icon: "success", title: answer.value.message, showConfirmButton: false, timer: 3500 });
    }).catch(function (error) {
      window.Swal.fire({ icon: "error", title: "No se pudieron abrir las ofertas", text: error.message });
    }).finally(function () { button.disabled = false; });
  }
  document.addEventListener("click", function (event) {
    var button = event.target.closest && event.target.closest("[data-commercial-purchase-offers]");
    if (button) open(button);
  });
})();
