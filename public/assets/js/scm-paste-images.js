/**
 * Pegar capturas con Ctrl + V en toda la app: la imagen del portapapeles se adjunta al campo de imagen (evidencia,
 * fotos, portada…) del formulario o la ventana en que la persona está trabajando, como si la hubiera elegido.
 *
 * - Campo elegido: el que tiene el foco o el último que se señaló con el mouse; si no, el único campo de imagen
 *   visible del formulario o de la ventana abierta (con varios, el primero vacío).
 * - Se respeta lo que acepta el campo: si no acepta PNG (las capturas lo son) y sí JPG o WebP, se convierte.
 * - Si el campo acepta varias, la captura se suma a las que ya tenía; si no, la reemplaza.
 * - Dispara input y change: cada formulario muestra su vista previa y valida como si se hubiera elegido el archivo.
 * - Al pasar el mouse por un campo de imagen, el tooltip avisa que se puede pegar (scm-tooltip.js).
 * - No interviene donde ya hay un pegado propio (data-scm-paste-evidence, formularios que lo cancelan), en editores
 *   de texto enriquecido ni cuando se pega texto en un campo de texto.
 */
(function () {
  "use strict";
  if (window.SCMPasteImages) return;

  var MODALS = "dialog[open], [role='dialog'], [aria-modal='true'], .commercial-modal.open, .open[data-commercial-modal], [data-commercial-property-entry]";
  var HINT_TITLE = "Pega una captura con Ctrl + V";
  var HINT_DETAIL = "O pulsa aquí para elegir la imagen desde el equipo.";
  var lastPicked = null;
  var lastPointer = null;
  var pasted = 0; // Consecutivo: dos capturas en el mismo segundo no quedan con el mismo nombre.

  function imageTypesOf(input) {
    var accept = (input.getAttribute("accept") || "").toLowerCase().split(",").map(function (s) { return s.trim(); }).filter(Boolean);
    if (!accept.length || accept.indexOf("image/*") >= 0) return ["*"];
    var types = [];
    accept.forEach(function (type) {
      if (type.indexOf("image/") === 0) types.push(type);
      else if (type === ".png") types.push("image/png");
      else if (type === ".jpg" || type === ".jpeg") types.push("image/jpeg");
      else if (type === ".webp") types.push("image/webp");
    });
    return types;
  }

  function zoneOf(input) {
    if (input.closest("label")) return input.closest("label");
    if (input.id) {
      var label = document.querySelector('label[for="' + (window.CSS && CSS.escape ? CSS.escape(input.id) : input.id) + '"]');
      if (label) return label;
    }
    return input;
  }

  function usable(input) {
    if (input.disabled || input.closest("[data-scm-paste-evidence], [data-no-scm-paste]")) return false;
    if (!imageTypesOf(input).length) return false;
    var zone = zoneOf(input);
    return zone.getClientRects().length > 0 && getComputedStyle(zone).visibility !== "hidden";
  }

  function candidatesIn(scope) {
    return scope ? Array.prototype.filter.call(scope.querySelectorAll('input[type="file"]'), usable) : [];
  }

  function pick(from) {
    // El campo mismo o su recuadro (label) tienen el foco o se acaban de pulsar.
    var direct = null;
    if (from && from.closest) {
      if (from.matches('input[type="file"]')) direct = from;
      else if (from.closest("label")) direct = from.closest("label").querySelector('input[type="file"]');
    }
    if (direct && usable(direct)) return direct;
    var scopes = [];
    if (from && from.closest) {
      if (from.closest("form")) scopes.push(from.closest("form"));
      if (from.closest(MODALS)) scopes.push(from.closest(MODALS));
    }
    // Sin foco en un formulario: la ventana abierta encima de todo, y si no, la página completa.
    var open = document.querySelectorAll(MODALS);
    for (var i = open.length - 1; i >= 0; i--) {
      if (open[i].getClientRects().length) { scopes.push(open[i]); break; }
    }
    scopes.push(document);
    for (var s = 0; s < scopes.length; s++) {
      var list = candidatesIn(scopes[s]);
      if (!list.length) continue;
      if (lastPicked && list.indexOf(lastPicked) >= 0) return lastPicked;
      if (list.length === 1) return list[0];
      if (scopes[s] === document) return null; // Varios campos sueltos en la página: no se adivina.
      return list.filter(function (input) { return !input.files || !input.files.length; })[0] || list[0];
    }
    return null;
  }

  function stamp() {
    var d = new Date();
    var pad = function (n) { return (n < 10 ? "0" : "") + n; };
    return d.getFullYear() + pad(d.getMonth() + 1) + pad(d.getDate()) + "-" + pad(d.getHours()) + pad(d.getMinutes()) + pad(d.getSeconds());
  }

  function extensionOf(type) {
    return ({ "image/jpeg": "jpg", "image/png": "png", "image/webp": "webp", "image/gif": "gif" })[type] || (type.split("/")[1] || "png");
  }

  /** La captura en un tipo que el campo acepte (convierte a JPG o WebP si el campo no acepta PNG). */
  function convert(file, types, index) {
    var name = "captura-" + stamp() + "-" + (++pasted);
    if (types[0] === "*" || types.indexOf(file.type) >= 0) {
      return Promise.resolve(new File([file], name + "." + extensionOf(file.type || "image/png"), { type: file.type || "image/png", lastModified: Date.now() }));
    }
    var target = types.indexOf("image/jpeg") >= 0 || types.indexOf("image/jpg") >= 0 ? "image/jpeg" : (types.indexOf("image/webp") >= 0 ? "image/webp" : types[0]);
    return new Promise(function (resolve, reject) {
      var url = URL.createObjectURL(file);
      var img = new Image();
      img.onload = function () {
        var canvas = document.createElement("canvas");
        canvas.width = img.naturalWidth;
        canvas.height = img.naturalHeight;
        var ctx = canvas.getContext("2d");
        ctx.fillStyle = "#fff"; // JPG no tiene transparencia.
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(img, 0, 0);
        URL.revokeObjectURL(url);
        canvas.toBlob(function (blob) {
          if (!blob) { reject(new Error("convert")); return; }
          resolve(new File([blob], name + "." + extensionOf(blob.type), { type: blob.type, lastModified: Date.now() }));
        }, target, 0.92);
      };
      img.onerror = function () { URL.revokeObjectURL(url); reject(new Error("load")); };
      img.src = url;
    });
  }

  function notice(zone, title, detail) {
    zone.classList.add("scm-paste-flash");
    window.setTimeout(function () { zone.classList.remove("scm-paste-flash"); }, 1800);
    if (window.SCMTooltip) window.SCMTooltip.show(zone, { title: title, detail: detail, duration: 2800 });
  }

  function attach(input, files) {
    var transfer = new DataTransfer();
    if (input.multiple) Array.prototype.forEach.call(input.files || [], function (file) { transfer.items.add(file); });
    (input.multiple ? files : files.slice(0, 1)).forEach(function (file) { transfer.items.add(file); });
    input.files = transfer.files;
    input.dispatchEvent(new Event("input", { bubbles: true }));
    input.dispatchEvent(new Event("change", { bubbles: true }));
    var zone = zoneOf(input);
    var count = input.multiple ? files.length : 1;
    if (zone.scrollIntoView) zone.scrollIntoView({ block: "nearest", behavior: "smooth" });
    notice(zone, count > 1 ? count + " capturas pegadas" : "Captura pegada", input.multiple ? "Se agregó a las imágenes de este campo." : "Quedó como la imagen de este campo.");
  }

  function editable(el) {
    if (!el) return false;
    if (el.isContentEditable) return true;
    if (el.tagName === "TEXTAREA") return true;
    return el.tagName === "INPUT" && /^(text|search|email|url|tel|number|password|)$/i.test(el.type || "");
  }

  document.addEventListener("paste", function (event) {
    if (event.defaultPrevented) return;
    var clipboard = event.clipboardData || window.clipboardData;
    if (!clipboard || typeof DataTransfer === "undefined") return;
    var images = Array.prototype.filter.call(clipboard.files || [], function (file) { return /^image\//i.test(file.type || ""); });
    if (!images.length) return;
    var target = event.target && event.target.nodeType === 1 ? event.target : document.activeElement;
    if (target && target.closest && target.closest("[data-scm-paste-evidence]")) return; // Ya tiene su pegado propio.
    if (target && target.isContentEditable) return; // Editores de texto enriquecido: la imagen es de ellos.
    if (editable(target) && (clipboard.getData("text/plain") || "").trim() !== "") return; // Se pegaba texto.
    var from = target && target !== document.body ? target : lastPointer;
    var input = pick(from);
    if (!input) return;
    event.preventDefault();
    var types = imageTypesOf(input);
    Promise.all(images.map(function (file, index) { return convert(file, types, index); }))
      .then(function (files) { attach(input, files); })
      .catch(function () { notice(zoneOf(input), "No se pudo pegar la captura", "Guárdala como imagen y elígela con el botón."); });
  });

  // El último campo de imagen que se señaló gana si hay varios; el tooltip avisa que se puede pegar.
  function mark(event) {
    var el = event.target && event.target.closest ? event.target : null;
    if (!el) return;
    if (event.type === "pointerdown") lastPointer = el;
    var zone = el.closest('label, input[type="file"]');
    if (!zone) return;
    var input = zone.matches('input[type="file"]') ? zone : zone.querySelector('input[type="file"]') || (zone.htmlFor ? document.getElementById(zone.htmlFor) : null);
    if (!input || !usable(input)) return;
    lastPicked = input;
    // Solo con mouse: en el celular no hay Ctrl + V.
    if (!zone.hasAttribute("data-scm-tip") && !zone.hasAttribute("title") && window.matchMedia && matchMedia("(pointer: fine)").matches) {
      zone.setAttribute("data-scm-tip", HINT_TITLE);
      zone.setAttribute("data-scm-tip-detail", HINT_DETAIL);
    }
  }
  // En captura: se marca antes de que el tooltip busque qué mostrar.
  document.addEventListener("pointerover", mark, true);
  document.addEventListener("pointerdown", mark, true);
  document.addEventListener("focusin", function (event) { if (event.target && event.target.matches && event.target.matches('input[type="file"]') && usable(event.target)) lastPicked = event.target; });

  window.SCMPasteImages = { pick: pick, attach: attach };
})();
