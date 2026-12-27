/**
 * Avisos al llenar el inmueble (PropertyChecks): mientras se escribe, pregunta al servidor qué no cuadra (commercial_property_checks) y
 * lo dice junto al campo. Al final reúne lo que hay que corregir o confirmar. La regla está solo en el servidor, que la vuelve a
 * aplicar al guardar y al publicar.
 */
(function () {
  "use strict";
  var app = document.getElementById("scm-app"), runtime = {};
  try { runtime = JSON.parse((app && app.getAttribute("data-scm-runtime")) || "{}"); } catch (_error) {}
  function make(tag, className, text) { var node = document.createElement(tag); if (className) node.className = className; if (text !== undefined) node.textContent = text; return node; }
  function icon(name) { var node = make("span", "material-symbols-outlined", name); node.setAttribute("aria-hidden", "true"); return node; }

  function container(root, name) {
    return root.querySelector('[data-property-field="' + name + '"]') || (name.indexOf("dt_") === 0 ? root.querySelector('[data-pd-field="' + name.slice(3) + '"]') : null);
  }
  function goTo(root, name) {
    var box = container(root, name), panel = box && box.closest("[data-entry-panel]");
    if (!panel) return;
    root.querySelector('[data-entry-tab="' + panel.dataset.entryPanel + '"]').click();
    var section = box.closest("details"); if (section) section.open = true;
    var node = box.querySelector("input:not([type=hidden]):not([tabindex='-1']),select:not([tabindex='-1']),textarea,button");
    if (node) node.focus({ preventScroll: true });
    box.scrollIntoView({ block: "center", behavior: "smooth" });
  }

  window.SCMPropertyGoTo = goTo;

  /** Lo que ya se marcó se conserva mientras el dato sea el mismo. */
  function remember(root) {
    var kept = root._checksKept || (root._checksKept = {});
    root.querySelectorAll("[data-check-card]").forEach(function (card) {
      var ok = card.querySelector("[data-check-ok]");
      if (ok) kept[card.dataset.checkCard] = { ok: ok.checked, por: card.querySelector("[data-check-why]").value };
    });
    return kept;
  }

  function card(root, check, kept, stops) {
    var ask = check.nivel === "revisar", key = check.codigo + "|" + check.valor, saved = kept[key] || { ok: !!check.confirmado, por: check.confirmado || "" };
    var node = make("div", "cpe-check-card" + (ask ? "" : " is-fix"));
    node.dataset.checkCard = key;
    var head = make("div", "cpe-check-head"), words = make("div");
    words.append(make("strong", "", check.texto), make("p", "csg-help", check.ayuda));
    head.append(icon(ask ? "help" : "error"), words);
    if (check.campos.some(function (name) { return container(root, name); })) {
      var fix = make("button", "csg-secondary", "Ir al dato"); fix.type = "button"; fix.dataset.checkGo = check.campos.filter(function (name) { return container(root, name); })[0]; head.append(fix);
    }
    node.append(head);
    if (!ask) { if (stops) node.append(make("p", "csg-help", "Hay que corregirlo para seguir.")); return node; }
    var row = make("div", "cpe-check-answer"), label = make("label", "cpe-check-ok"), ok = make("input"), why = make("input"), value = make("input");
    ok.type = "checkbox"; ok.name = "rv_ok_" + check.codigo; ok.value = "1"; ok.checked = saved.ok; ok.dataset.checkOk = "";
    label.append(ok, make("span", "", "Está bien así"));
    why.type = "text"; why.name = "rv_por_" + check.codigo; why.maxLength = 300; why.value = saved.por; why.placeholder = "¿Por qué está bien?"; why.setAttribute("aria-label", "Por qué está bien: " + check.texto); why.dataset.checkWhy = ""; why.hidden = !saved.ok; why.required = saved.ok;
    value.type = "hidden"; value.name = "rv_valor_" + check.codigo; value.value = check.valor;
    row.append(label, why, value);
    node.append(row);
    return node;
  }

  function paint(root, data) {
    var kept = remember(root), list = data.avisos || [];
    root._checks = data;
    root.querySelectorAll("[data-check-note]").forEach(function (old) { old.remove(); });
    list.forEach(function (check) {
      var box = container(root, check.campos[0]);
      if (!box || (kept[check.codigo + "|" + check.valor] || {}).ok || check.confirmado) return;
      var note = make("p", "cpe-check-note" + (check.nivel === "revisar" ? "" : " is-fix"));
      note.dataset.checkNote = check.codigo; note.setAttribute("role", "status");
      note.append(icon(check.nivel === "revisar" ? "help" : "error"), make("span", "", check.texto + " " + check.ayuda));
      box.append(note);
    });
    var summary = root.querySelector("[data-checks-summary]"), rows = data.resumen || [];
    if (summary) {
      summary.hidden = !rows.length;
      var body = summary.querySelector("[data-checks-summary-body]"); body.replaceChildren();
      rows.forEach(function (row) { var item = make("div"); item.append(make("strong", "", row.titulo), make("p", "csg-help", row.texto)); body.append(item); });
    }
    var end = root.querySelector("[data-checks-list]");
    if (!end) return;
    var cards = end.querySelector("[data-checks-cards]"); cards.replaceChildren();
    list.slice().sort(function (a, b) { return (a.nivel === "revisar") - (b.nivel === "revisar"); }).forEach(function (check) { cards.append(card(root, check, kept, data.frena)); });
    end.hidden = !list.length;
    end.querySelector("[data-checks-help]").textContent = data.frena ? "Corrige lo que esté mal. Lo que esté bien, confírmalo y di por qué: solo se pregunta una vez." : "Como borrador se guarda igual. Antes de publicar habrá que corregirlo o confirmarlo.";
  }

  function values(form) {
    var data = new FormData();
    new FormData(form).forEach(function (value, name) { if (!(value instanceof File) && name.indexOf("rv_") !== 0) data.append(name, value); });
    return data;
  }

  function ask(root) {
    var form = root.querySelector("[data-property-entry-form]"), type = form && form.elements.namedItem("tipo_inmueble");
    if (!type || !type.value || form._saving || form._propertySaved) return;
    var data = values(form), turn = root._checksTurn = (root._checksTurn || 0) + 1;
    data.set("action", "commercial_property_checks"); data.set("nonce", runtime.nonce || "");
    fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: data, credentials: "same-origin" }).then(function (response) { return response.json(); }).then(function (payload) {
      // Una respuesta atrasada no pisa a la última.
      if (turn === root._checksTurn && payload && payload.success) paint(root, payload.data);
    }).catch(function () {});
  }
  function later(root, wait) { window.clearTimeout(root._checksTimer); root._checksTimer = window.setTimeout(function () { ask(root); }, wait); }
  function rootOf(target) { var root = target && target.closest && target.closest("[data-commercial-property-entry]"); return root && root.querySelector("[data-checks-list]") ? root : null; }

  document.addEventListener("cpe:refresh", function (event) { var root = rootOf(event.target); if (root) later(root, 700); });
  ["input", "change"].forEach(function (type) {
    document.addEventListener(type, function (event) {
      var root = rootOf(event.target);
      if (!root) return;
      if (event.target.matches("[data-check-ok]")) { var why = event.target.closest("[data-check-card]").querySelector("[data-check-why]"); why.hidden = !event.target.checked; why.required = event.target.checked; if (event.target.checked && type === "change") why.focus(); return; }
      if (event.target.matches("[data-check-why]")) return;
      later(root, type === "change" ? 500 : 1100);
    });
  });
  document.addEventListener("click", function (event) {
    var root = rootOf(event.target);
    if (!root) return;
    var go = event.target.closest("[data-check-go]");
    if (go) { goTo(root, go.dataset.checkGo); return; }
    if (event.target.closest("[data-choice-value]")) later(root, 500);
  });
  // El servidor no dejó publicar o actualizar: se muestra la lista con lo que falta.
  document.addEventListener("cpe:checks", function (event) {
    var root = rootOf(event.target);
    if (!root) return;
    var known = (root._checks && root._checks.avisos) || [], fresh = event.detail || [];
    paint(root, { avisos: fresh.concat(known.filter(function (check) { return !fresh.some(function (other) { return other.codigo === check.codigo; }); })), resumen: (root._checks && root._checks.resumen) || [], frena: true });
    var list = root.querySelector("[data-checks-list]"), panel = list.closest("[data-entry-panel]");
    root.querySelector('[data-entry-tab="' + panel.dataset.entryPanel + '"]').click();
    list.scrollIntoView({ block: "start", behavior: "smooth" });
  });
})();
