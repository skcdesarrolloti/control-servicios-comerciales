/*
 * Estudio de video del inmueble (Fotos y video del ingreso y Multimedia del inmueble). Toma los datos del inmueble del
 * formulario o del servidor, arma la portada, las fotos y el cierre con SCMPropertyVideoScenes y graba el MP4 en el
 * navegador con MediaRecorder: no usa servicios externos. Flujo adaptado de creator-pieces-marketing (src/video.js).
 */
(function () {
  "use strict";
  var app = document.getElementById("scm-app"), active = null, runtime = {};
  if (!app) return;
  try { runtime = JSON.parse(app.dataset.scmRuntime || "{}"); } catch (_error) {}
  var MAX_PHOTOS = 20, MAX_CLIP_SECONDS = 180, MIN_CLIP_SECONDS = 1.5;
  // Qué va entre la portada y el cierre: fotos, el video del recorrido o los dos (como en la app de piezas).
  var MODES = [["photos", "Solo fotos"], ["video", "Solo el video del inmueble"], ["video_photos", "Video y luego fotos"], ["photos_video", "Fotos y luego video"]];
  var DEALS = ["EN VENTA", "EN ARRIENDO", "EN ARRIENDO Y VENTA"];

  function plain(text) { return String(text || "").normalize("NFD").replace(/[̀-ͯ]/g, "").toLowerCase(); }
  function dealFor(text) {
    var value = plain(text);
    if (value.indexOf("arriendo") >= 0 && value.indexOf("venta") >= 0) return DEALS[2];
    return value.indexOf("arriendo") >= 0 ? DEALS[1] : DEALS[0];
  }
  function esc(value) { return String(value == null ? "" : value).replace(/[&<>"']/g, function (ch) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[ch]; }); }
  function seconds(value) { return value.toFixed(1).replace(".", ",") + " s"; }
  function clock(value) { var whole = Math.max(0, Math.floor(value)); return Math.floor(whole / 60) + ":" + String(whole % 60).padStart(2, "0"); }
  // MP4 primero (H.264 + AAC), que aceptan WhatsApp, Instagram y TikTok; WebM solo si el navegador no graba MP4.
  function recorderType() {
    if (!window.MediaRecorder) return "";
    return ["video/mp4;codecs=avc1.640028,mp4a.40.2", "video/mp4;codecs=avc1,mp4a.40.2", "video/mp4", "video/webm;codecs=vp9,opus", "video/webm"].find(function (type) { return MediaRecorder.isTypeSupported(type); }) || "";
  }

  window.openCommercialPropertyVideo = function (root, mode) {
    if (active) { active.focus(); return; }
    var scenes = window.SCMPropertyVideoScenes;
    var opener = document.activeElement, media = root._media, draft = root._videoDraft || {};
    // Fotos agregadas desde el equipo solo para el video: no se guardan en la galería y siguen ahí si se vuelve a abrir.
    var extras = draft.extras || [];
    var candidates = (media.portada ? [media.portada] : []).concat(media.galeria, extras).filter(function (item, index, list) { return item && list.indexOf(item) === index; });
    var selected = (draft.selected || candidates.slice(0, MAX_PHOTOS)).filter(function (item) { return candidates.indexOf(item) >= 0; });
    var entry = root.closest("[data-commercial-property-entry]");
    var dialog = document.createElement("dialog"); dialog.className = "cpv-dialog";
    dialog.setAttribute("aria-labelledby", "cpv-heading");
    dialog.innerHTML = '<header><div class="cpv-head"><span class="scm-head-icon" aria-hidden="true"><span class="material-symbols-outlined">movie</span></span><div><span class="cpv-eyebrow">SUCASA · VIDEO STUDIO</span><h2 id="cpv-heading">Video del inmueble</h2><p>Portada con los datos del inmueble, tus fotos o el video del recorrido y el cierre de la empresa. Revisa y pulsa <strong>Crear video</strong>.</p></div></div><button type="button" class="csg-secondary" data-close aria-label="Cerrar creador de videos"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></header>' +
      '<div class="cpv-layout"><section class="cpv-settings" aria-label="Configurar video">' +
      '<div class="cpv-step"><span>1</span><div><h3>Portada</h3><p data-cover-note>Se arma sola con la foto de portada y los datos del inmueble, que no se cambian aquí. Solo se escribe lo que le falte al inmueble.</p></div></div>' +
      '<div class="cpv-fields"><label>Tipo de inmueble *<select data-option="type_id" required><option value="">Selecciona el tipo</option></select></label><label>Negocio<select data-option="deal">' + DEALS.map(function (deal) { return "<option>" + deal + "</option>"; }).join("") + '</select></label>' +
      '<label>Ciudad *<select data-option="city" required><option value="">Selecciona la ciudad</option></select></label>' +
      '<label>Barrio *<input data-option="barrio" list="cpv-barrios" required autocomplete="off" placeholder="Escribe para buscar"><datalist id="cpv-barrios" data-barrios></datalist></label>' +
      '<label>Código *<input data-option="code" maxlength="12" required inputmode="numeric" placeholder="Ej. 12345"></label>' +
      '<div class="cpv-reserve" data-reserve-box hidden><p>Este inmueble aún no tiene código: genéralo ahora para ponerlo en la portada. Queda reservado en borrador y vinculado a la tarea, y el formulario guarda la información con ese código.</p><button type="button" class="csg-secondary" data-reserve-code><span class="material-symbols-outlined" aria-hidden="true">pin</span> Generar código del inmueble</button></div></div>' +
      '<div class="cpv-step" data-create-only><span>2</span><div><h3>Contenido</h3><p>Lo que va entre la portada y el cierre. Si el inmueble ya tiene un video del recorrido, súbelo aquí.</p></div></div>' +
      '<div class="cpv-fields" data-create-only><label>Contenido del video<select data-option="mode">' + MODES.map(function (mode) { return '<option value="' + mode[0] + '">' + mode[1] + "</option>"; }).join("") + '</select></label>' +
      '<label data-clip-field hidden>Video del recorrido<input type="file" data-clip accept="video/mp4,video/quicktime,video/webm,.mp4,.mov,.m4v,.webm"><small data-clip-note>MP4, MOV o WebM. Después eliges qué parte va (hasta 3 minutos) y si lleva su sonido.</small></label>' +
      '<div class="cpv-wide cpv-trim" data-clip-trim hidden><div class="cpv-trim-head"><strong>Recorte del video</strong><span data-trim-summary></span></div>' +
      '<div class="cpv-wide cpv-trim-view"><video data-trim-video muted playsinline preload="auto" aria-label="Cuadro del recorte"></video><button type="button" class="csg-secondary" data-trim-play><i class="fa-solid fa-play" aria-hidden="true"></i> <span>Ver el tramo</span></button></div>' +
      '<label>Desde <b data-trim-from-text>0:00</b><input type="range" data-trim="start" min="0" max="0" step="0.1" value="0" aria-label="Inicio del recorte"></label>' +
      '<label>Hasta <b data-trim-to-text>0:00</b><input type="range" data-trim="end" min="0" max="0" step="0.1" value="0" aria-label="Fin del recorte"></label>' +
      '<label class="cpv-wide">Sonido del video<select data-option="clip_sound"><option value="0">Quitar el sonido</option><option value="1">Conservar el sonido (la música baja mientras suena)</option></select></label></div></div>' +
      '<div data-photos-step><div class="cpv-step"><span>3</span><div><h3>Fotos <small data-photo-count></small></h3><p>Van todas las de la galería en su orden. Quita las que no quieras o cámbialas de lugar con las flechas.</p></div></div><div class="cpv-picker" data-picker></div><div class="cpv-add-photos"><label class="csg-secondary"><i class="fa-solid fa-plus" aria-hidden="true"></i> Agregar fotos<input type="file" data-extra-photos accept="image/jpeg,image/png,image/webp" multiple hidden></label><small>Desde tu equipo o pegando con Ctrl + V. Solo van en este video: no se guardan en la galería del inmueble.</small></div></div>' +
      '<div class="cpv-step" data-create-only><span data-style-number>4</span><div><h3>Estilo y música</h3><p>Ya viene listo; cámbialo solo si quieres otro ritmo o canción.</p></div></div>' +
      '<div class="cpv-fields" data-create-only><label>Transiciones<select data-option="style"><option value="variada">Variadas</option><option value="alegre">Alegres y dinámicas</option><option value="encantadora">Suaves</option><option value="clasica">Clásica (hacia abajo)</option><option value="sorpresa">Sorpresa</option></select></label>' +
      '<label>Tiempo por foto<select data-option="seconds"><option value="2">2 segundos · ágil</option><option value="3" selected>3 segundos · recomendado</option><option value="4">4 segundos</option><option value="5">5 segundos</option><option value="6">6 segundos · pausado</option></select></label>' +
      '<label>Cierre<select data-option="closing"><option value="image" data-closing-image>Imagen de la empresa</option><option value="card">Tarjeta con el contacto comercial</option></select></label>' +
      '<label class="cpv-wide">Música<select data-option="music"><option value="none">Sin música</option><option value="own">Mi canción (subir archivo)</option></select></label>' +
      '<label class="cpv-wide" data-own-music hidden>Tu canción<input type="file" data-audio accept="audio/mpeg,audio/mp4,audio/wav,audio/x-m4a,audio/aac,audio/ogg,.mp3,.m4a,.wav,.aac,.ogg"><small>Usa una canción que puedas publicar.</small></label>' +
      '<div class="cpv-wide cpv-music-preview"><audio controls preload="none" data-music-preview aria-label="Escuchar la canción elegida"></audio><button type="button" class="csg-secondary" data-music-random>Otra al azar del estilo</button></div></div>' +
      // Publicar en el canal de YouTube: solo aparece a quien tiene el permiso (el servidor no manda nada a los demás).
      '<div data-youtube-step hidden><div class="cpv-step"><span data-youtube-number>5</span><div><h3><i class="fa-brands fa-youtube" aria-hidden="true"></i> Publicar en YouTube</h3><p data-youtube-note></p></div></div>' +
      '<div class="cpv-fields"><label class="cpv-wide cpv-check" data-create-only><input type="checkbox" data-youtube-auto> Publicarlo en el canal apenas termine de crearse</label>' +
      '<label class="cpv-wide">Título en YouTube<input data-youtube-title maxlength="100" autocomplete="off"></label>' +
      '<label class="cpv-wide">Descripción<textarea data-youtube-description rows="7" maxlength="4800"></textarea></label>' +
      '<label class="cpv-wide">¿El video ya está hecho en otro lado? Súbelo aquí sin crearlo<input type="file" data-youtube-file accept="video/mp4,video/quicktime,video/webm,video/x-m4v,.mp4,.mov,.m4v,.webm"><small>Se publica con este título y descripción, la portada como miniatura y sus listas. MP4, MOV o WebM de hasta 1 GB; si no es vertical o dura más de 3 minutos, YouTube lo deja como video normal y no como Short.</small></label></div></div>' +
      '</section><aside class="cpv-preview-panel"><div class="cpv-preview-heading"><strong>Vista previa</strong><span data-duration></span></div>' +
      '<div class="cpv-stage"><canvas width="' + scenes.WIDTH + '" height="' + scenes.HEIGHT + '" data-canvas aria-label="Vista previa del video"></canvas><div class="cpv-stage-wait" data-wait role="status"><div class="scm-loader-ring"><span class="scm-loader-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="13" height="14" rx="2"/><path d="m16 10 5-3v10l-5-3"/></svg></span></div><strong>Preparando el video</strong><span>Cargando las fotos del inmueble…</span></div></div>' +
      '<div class="cpv-playbar" data-create-only><button type="button" class="csg-secondary" data-play disabled><i class="fa-solid fa-play" aria-hidden="true"></i> <span>Reproducir</span></button><input type="range" min="0" max="1000" value="80" step="1" data-seek aria-label="Momento del video"></div>' +
      '<div class="cpv-output" data-output hidden><video controls playsinline preload="metadata" aria-label="Video generado del inmueble"></video><a class="csg-primary" data-download><i class="fa-solid fa-download" aria-hidden="true"></i> Descargar video</a><button type="button" class="csg-secondary" data-youtube-publish hidden><i class="fa-brands fa-youtube" aria-hidden="true"></i> Publicar en YouTube</button><div class="cpv-youtube" data-youtube-result hidden></div><p data-output-note></p></div></aside></div>' +
      '<footer><div><p data-status role="status" aria-live="polite">Preparando el estudio…</p><progress data-progress max="100" value="0" hidden aria-label="Progreso del video"></progress><p class="cpv-error" data-error role="alert" hidden></p></div><button type="button" class="csg-secondary" data-cancel hidden>Detener</button><button type="button" class="csg-primary" data-generate disabled><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Crear video</button></footer>';
    document.body.append(dialog); active = dialog; dialog.showModal();
    var q = function (selector) { return dialog.querySelector(selector); };
    var canvas = q("[data-canvas]"), ctx = canvas.getContext("2d");
    var warning = "", info = { closing: { general: "", tipos: {} }, cover: {}, music: [], contact: {}, property: null, catalogs: { tipos: [], ciudades: [], barrios: [] } }, clip = { key: "", video: null, url: "" }, ownSong = "";
    var photos = new Map(), urls = [], plan = null, planKey = "", building = null, playing = null, recording = null, outputUrl = null, cursor = 0.08, music = { key: "", buffer: null }, audio = null;

    function error(text) { q("[data-error]").hidden = !text; q("[data-error]").textContent = text || ""; }
    function status(text) { q("[data-status]").textContent = text; }
    function option(name) { return q('[data-option="' + name + '"]').value.trim(); }
    function typeLabel() { var select = q('[data-option="type_id"]'), chosen = select.selectedOptions[0]; return select.value && chosen ? chosen.textContent.trim() : ""; }
    function options() { return { type_id: option("type_id"), type: typeLabel(), city: option("city"), barrio: option("barrio"), deal: option("deal"), location: [option("barrio"), option("city")].filter(Boolean).join(", "), code: option("code"), mode: option("mode"), style: option("style"), seconds: Number(option("seconds")), fill: true, closing: option("closing"), music: option("music"), clip_sound: option("clip_sound"), clip_range: clipRange() }; }
    function usesPhotos() { return option("mode") !== "video"; }
    function usesClip() { return option("mode") !== "photos"; }
    function busy() { return !!recording || publishing; }
    var publishing = false, lastBlob = null, readyFile = null;
    // Subir un video ya hecho (botón junto al campo Video del inmueble): solo la portada, que va de miniatura, y YouTube.
    var uploadOnly = !!(mode && mode.upload);
    if (uploadOnly) {
      dialog.querySelectorAll("[data-create-only]").forEach(function (node) { node.hidden = true; });
      q("#cpv-heading").textContent = "Subir video a YouTube";
      q("#cpv-heading + p").textContent = "Para un video hecho en otro lado: elige el archivo, revisa el título y la descripción y pulsa Publicar en YouTube.";
      q("[data-cover-note]").textContent = "Va como miniatura del video en YouTube. Se arma sola con la foto de portada y los datos del inmueble.";
      var fileLabel = q("[data-youtube-file]").closest("label"); fileLabel.firstChild.textContent = "Video a publicar";
      fileLabel.parentNode.insertBefore(fileLabel, q("[data-youtube-title]").closest("label"));
    }
    // Recorte del video del recorrido: dos controles (desde / hasta) entre 1,5 s y 3 minutos.
    function trimNodes() { return [q('[data-trim="start"]'), q('[data-trim="end"]')]; }
    function clipRange() { if (!clip.video) return null; var nodes = trimNodes(); return { start: Number(nodes[0].value), end: Number(nodes[1].value) }; }
    function clipLength() { var range = clipRange(); return range ? range.end - range.start : 0; }
    function trimText() {
      var range = clipRange();
      q("[data-clip-trim]").hidden = !range || !usesClip();
      if (!range) return;
      q("[data-trim-from-text]").textContent = clock(range.start); q("[data-trim-to-text]").textContent = clock(range.end);
      q("[data-trim-summary]").textContent = "Van " + seconds(range.end - range.start) + " de " + clock(clip.video.duration);
    }
    function resetTrim(duration) {
      var nodes = trimNodes(), top = Math.floor(duration * 10) / 10;
      nodes.forEach(function (node) { node.max = String(top); });
      nodes[0].value = "0"; nodes[1].value = String(Math.min(top, MAX_CLIP_SECONDS));
    }
    function trimMoved(which) {
      var nodes = trimNodes(), top = Number(nodes[1].max), start = Number(nodes[0].value), end = Number(nodes[1].value);
      if (which === "start") {
        if (end - start < MIN_CLIP_SECONDS) { end = Math.min(top, start + MIN_CLIP_SECONDS); start = Math.max(0, Math.min(start, end - MIN_CLIP_SECONDS)); }
        if (end - start > MAX_CLIP_SECONDS) end = start + MAX_CLIP_SECONDS;
      } else {
        if (end - start < MIN_CLIP_SECONDS) { start = Math.max(0, end - MIN_CLIP_SECONDS); end = Math.min(top, Math.max(end, start + MIN_CLIP_SECONDS)); }
        if (end - start > MAX_CLIP_SECONDS) start = end - MAX_CLIP_SECONDS;
      }
      nodes[0].value = String(start); nodes[1].value = String(end);
      trimText(); changed(false, which);
    }
    // Sonido del video: pasa por el AudioContext para grabarse con la música; si se quita, el video va silenciado.
    function clipSound() { return option("clip_sound") === "1"; }
    function clipAudio(context) {
      if (!clip.video) return null;
      clip.video.muted = !clipSound();
      if (!clipSound()) { if (clip.gain) clip.gain.disconnect(); return null; }
      if (!clip.gain) { clip.gain = context.createGain(); context.createMediaElementSource(clip.video).connect(clip.gain); }
      clip.gain.disconnect();
      return clip.gain;
    }
    function updateControls() {
      var count = usesPhotos() ? selected.length : 0, clipSeconds = usesClip() && clip.video ? clipLength() : 0;
      trimText();
      var total = scenes.duration(count, Number(option("seconds")), clipSeconds);
      q("[data-duration]").textContent = uploadOnly ? "Miniatura" : [count ? count + " fotos" : "", clipSeconds ? "video de " + seconds(clipSeconds) : "", seconds(total)].filter(Boolean).join(" · ");
      q("[data-photo-count]").textContent = "· " + selected.length + " de " + Math.min(candidates.length, MAX_PHOTOS);
      q("[data-photos-step]").hidden = uploadOnly || !usesPhotos(); q("[data-clip-field]").hidden = !usesClip();
      q("[data-style-number]").textContent = usesPhotos() ? "4" : "3";
      q("[data-youtube-number]").textContent = uploadOnly ? "2" : usesPhotos() ? "5" : "4";
      q("[data-youtube-publish]").hidden = !lastBlob || !youtubeReady() || busy();
      q("[data-generate]").disabled = busy() || !plan; q("[data-generate]").hidden = uploadOnly;
      q("[data-play]").disabled = busy() || !plan;
      q("[data-cancel]").hidden = !busy();
      dialog.querySelectorAll(".cpv-settings input,.cpv-settings select,.cpv-settings textarea,.cpv-settings button,[data-seek]").forEach(function (node) { node.disabled = busy() || node.hasAttribute("data-locked"); });
    }

    // Datos de la portada: lo que tiene el formulario (aunque no se haya guardado) y, si no, lo guardado del inmueble.
    function field(name) {
      var node = entry && entry.querySelector('[name="' + name + '"]');
      if (!node) return { value: "", label: "" };
      if (node.tagName === "SELECT") { var chosen = node.selectedOptions[0]; return { value: node.value, label: chosen && node.value ? chosen.textContent.trim() : "" }; }
      return { value: node.value.trim(), label: node.value.trim() };
    }
    function typeId() { return option("type_id") || field("tipo_inmueble").value || String((info.property || {}).tipo_id || ""); }
    // Listas de la portada (las mismas del ingreso): tipos, ciudades y los barrios de la ciudad elegida.
    function same(a, b) { return plain(a).trim() === plain(b).trim(); }
    function ensureOption(select, value, label) {
      if (!value || Array.prototype.some.call(select.options, function (item) { return item.value === value; })) return;
      var item = document.createElement("option"); item.value = value; item.textContent = label || value; select.append(item);
    }
    function fillCatalogs() {
      var types = q('[data-option="type_id"]'), cities = q('[data-option="city"]');
      info.catalogs.tipos.forEach(function (type) { ensureOption(types, type.id, type.name); });
      info.catalogs.ciudades.forEach(function (city) { ensureOption(cities, city, city); });
    }
    function fillBarrios() {
      var city = option("city"), list = q("[data-barrios]"); list.replaceChildren();
      info.catalogs.barrios.filter(function (item) { return !city || !item.ciudad || same(item.ciudad, city); }).forEach(function (item) {
        var entry = document.createElement("option"); entry.value = item.name; list.append(entry);
      });
    }
    function knownBarrio() {
      var city = option("city"), name = option("barrio");
      return !info.catalogs.barrios.length || info.catalogs.barrios.some(function (item) { return same(item.name, name) && (!item.ciudad || !city || same(item.ciudad, city)); });
    }
    function prefill() {
      var saved = info.property || {}, type = field("tipo_inmueble").label || saved.tipo || "";
      var deal = field("tipo_oferta").label || saved.negocio || "";
      var barrio = field("barrio").label || saved.barrio || "", city = field("ciudad").label || saved.ciudad || "";
      var code = media.id_inmueble || field("codigo_adelantado").value || field("codigo_operacion").value || saved.codigo || "";
      // El tipo se busca por su id y, si no, por su nombre (inmuebles guardados con otro catálogo).
      var typeIdValue = field("tipo_inmueble").value || String(saved.tipo_id || "");
      var byName = info.catalogs.tipos.find(function (item) { return same(item.name, type); });
      if (!info.catalogs.tipos.some(function (item) { return item.id === typeIdValue; }) && byName) typeIdValue = byName.id;
      ensureOption(q('[data-option="type_id"]'), typeIdValue, type);
      var cityValue = (info.catalogs.ciudades.find(function (item) { return same(item, city); }) || city);
      ensureOption(q('[data-option="city"]'), cityValue, cityValue);
      // La portada es del inmueble: lo que ya trae queda bloqueado (también sobre un borrador anterior) y solo se
      // escribe lo que le falte.
      var own = { type_id: typeIdValue, deal: deal ? dealFor(deal) : "", city: cityValue, barrio: barrio, code: code ? String(code) : "" };
      var values = Object.assign({}, draft.options || {}, Object.keys(own).reduce(function (acc, key) { if (own[key]) acc[key] = own[key]; return acc; }, {}));
      if (values.type_id === typeIdValue && type) values.type = type;
      ["type_id", "city"].forEach(function (key) { if (values[key]) ensureOption(q('[data-option="' + key + '"]'), values[key], key === "type_id" ? values.type || values[key] : values[key]); });
      Object.keys(values).forEach(function (key) { var node = q('[data-option="' + key + '"]'); if (node && values[key] !== undefined && values[key] !== "") node.value = typeof values[key] === "boolean" ? (values[key] ? "1" : "0") : values[key]; });
      Object.keys(own).forEach(function (key) {
        var node = q('[data-option="' + key + '"]'), locked = !!own[key] && node.value === own[key];
        node.toggleAttribute("data-locked", locked); node.disabled = locked;
        if (locked) node.closest("label").title = "Dato del inmueble: se cambia en su ficha.";
      });
      fillBarrios(); reserveSetup();
      if (!draft.options) q('[data-option="music"]').value = info.music.length ? (info.music.find(function (item) { return item.default; }) || info.music[0]).url : "none";
      musicChanged();
    }
    // Canciones de public/assets/audio/musica agrupadas por estilo, con su reproductor para escucharlas antes.
    function fillMusic() {
      var select = q('[data-option="music"]'), styles = {};
      info.music.forEach(function (song) { (styles[song.style] = styles[song.style] || []).push(song); });
      Object.keys(styles).forEach(function (style) {
        var group = document.createElement("optgroup"); group.label = style;
        styles[style].forEach(function (song) { var item = document.createElement("option"); item.value = song.url; item.textContent = song.name; group.append(item); });
        select.insertBefore(group, select.querySelector('option[value="none"]'));
      });
    }
    function song() { return info.music.find(function (item) { return item.url === option("music"); }) || null; }
    function musicChanged() {
      var choice = option("music"), file = q("[data-audio]").files[0], player = q("[data-music-preview]");
      q("[data-own-music]").hidden = choice !== "own";
      q("[data-music-random]").hidden = !song();
      if (ownSong) { URL.revokeObjectURL(ownSong); ownSong = ""; }
      if (choice === "own" && file) ownSong = URL.createObjectURL(file);
      var url = choice === "own" ? ownSong : (song() ? song().url : "");
      player.hidden = !url;
      if (url && player.getAttribute("src") !== url) player.src = url;
      if (!url) { player.pause(); player.removeAttribute("src"); }
    }
    // Ingreso desde cero (Nuevo inmueble · generar código): el código se crea al guardar, pero la portada lo necesita
    // antes. Se reserva el código adelantado de la tarea (como «Generar código adelantado») y el formulario pasa a
    // completar ese código, sin perder lo que ya se llenó ni las fotos.
    function canReserve() {
      var mode = entry && entry.querySelector('[name="modo_ingreso"]');
      return !!mode && mode.value === "nuevo" && !root._scope && Number(media.ticket_pk) > 0 && !Number(media.id_inmueble) && !option("code");
    }
    function reserveSetup() { q("[data-reserve-box]").hidden = !canReserve(); }
    q("[data-reserve-code]").addEventListener("click", async function () {
      var button = this; if (button.disabled || !canReserve()) return;
      button.disabled = true; error(""); status("Generando el código del inmueble…");
      try {
        var result = await request("commercial_property_reserve_code"), code = String(result.id_inmueble || "");
        if (!Number(code)) throw new Error("No se pudo generar el código del inmueble.");
        var mode = entry.querySelector('[name="modo_ingreso"]'), reserved = entry.querySelector('[name="codigo_adelantado"]');
        mode.value = "adelantado"; mode.dispatchEvent(new Event("change", { bubbles: true }));
        // El código queda fijo: es el de la tarea. Las fotos ya elegidas se conservan y se suben a este código al guardar.
        reserved.value = code; reserved.readOnly = true; reserved.setAttribute("data-property-linked-code", "");
        mode.querySelectorAll("option").forEach(function (item) { item.disabled = item.value !== "adelantado"; });
        root._media.id_inmueble = Number(code); media = root._media;
        var input = q('[data-option="code"]'); input.value = code; input.disabled = true; input.setAttribute("data-locked", ""); input.closest("label").title = "Código reservado para este inmueble.";
        q("[data-reserve-box]").hidden = true;
        status("Código #" + code + " generado y vinculado a la tarea. Ya puedes crear el video.");
        root.dispatchEvent(new CustomEvent("scm:task-updated", { bubbles: true }));
        rebuild();
      } catch (exception) { error(exception.message); status("No se pudo generar el código."); button.disabled = false; }
    });
    q('[data-option="code"]').addEventListener("input", reserveSetup);
    function designFrame() { return info.cover && info.cover.marco ? info.cover.marco : ""; }
    function closingUrl() { return info.closing.tipos[typeId()] || info.closing.general || ""; }

    async function request(action, fields, binary) {
      var form = new FormData(); form.set("action", action); form.set("nonce", runtime.nonce || ""); form.set("ticket_pk", media.ticket_pk); form.set("id_inmueble", media.id_inmueble);
      if (root._scope) { form.set("operacion", root._scope.operacion); form.set("codigo_operacion", root._scope.codigo_operacion); }
      Object.keys(fields || {}).forEach(function (key) { form.set(key, fields[key]); });
      var response = await fetch(runtime.ajaxUrl || "api.php", { method: "POST", credentials: "same-origin", body: form });
      if (binary && response.ok && (response.headers.get("Content-Type") || "").indexOf("image/") === 0) return response.blob();
      var payload; try { payload = await response.json(); } catch (_error) { throw new Error("El servidor no devolvió una respuesta válida."); }
      if (!response.ok || !payload.success) throw new Error(payload.data && payload.data.message || "No se pudo preparar el video.");
      return payload.data;
    }
    // Las fotos guardadas llegan por el panel (mismo origen) para poder grabarlas desde el lienzo.
    async function photo(item) {
      var key = item.file ? item.url : "id:" + item.id;
      if (!photos.has(key)) {
        photos.set(key, (async function () {
          var url = item.url;
          if (!item.file) { url = URL.createObjectURL(await request("commercial_property_video_photo", { attachment: item.id }, true)); urls.push(url); }
          return scenes.loadImage(url);
        })().catch(function (exception) { photos.delete(key); throw exception; }));
      }
      return photos.get(key);
    }
    async function closingImage(config) {
      var url = config.closing === "image" ? closingUrl() : "";
      if (!url) return null;
      if (!photos.has(url)) photos.set(url, scenes.loadImage(url).catch(function (exception) { photos.delete(url); throw exception; }));
      return photos.get(url);
    }

    async function frameImage() {
      var url = designFrame();
      if (!url) return null;
      if (!photos.has(url)) photos.set(url, scenes.loadImage(url).catch(function (exception) { photos.delete(url); throw exception; }));
      return photos.get(url);
    }
    // Video del recorrido: se lee en el navegador (sin subirlo) y se pinta cuadro a cuadro sin su sonido.
    function loadClip() {
      var file = q("[data-clip]").files[0];
      if (!usesClip()) return Promise.resolve(null);
      if (!file) return Promise.reject(new Error("Sube el video del recorrido o elige «Solo fotos»."));
      var key = file.name + ":" + file.size + ":" + file.lastModified;
      if (clip.key === key && clip.video) return Promise.resolve(clip.video);
      if (clip.url) URL.revokeObjectURL(clip.url);
      if (clip.gain) clip.gain.disconnect();
      if (clip.video) clip.video.pause();
      var video = document.createElement("video"), url = URL.createObjectURL(file);
      video.muted = true; video.playsInline = true; video.preload = "auto"; video.src = url;
      clip = { key: key, video: null, url: url };
      return new Promise(function (resolve, reject) {
        video.onloadeddata = function () {
          if (!isFinite(video.duration) || video.duration <= 0) { reject(new Error("No se pudo leer la duración del video.")); return; }
          video.addEventListener("seeked", function () { if (!playing && !recording) render(cursor * (plan ? plan.total : 0)); });
          clip.video = video; resetTrim(video.duration); trimText();
          var viewer = q("[data-trim-video]"); viewer.src = url; viewer.currentTime = 0;
          resolve(video);
        };
        video.onerror = function () { reject(new Error("Este navegador no puede leer el video (puede ser HEVC de iPhone). Conviértelo a MP4 H.264 o grábalo en «Más compatible».")); };
      });
    }

    function render(t) { if (plan) plan.draw(ctx, t); }
    function seekTo(fraction) { cursor = Math.max(0, Math.min(1, fraction)); q("[data-seek]").value = Math.round(cursor * 1000); if (plan) { plan.sync(cursor * plan.total, false); render(cursor * plan.total); } }
    // Rehace el video cuando cambia algo; una reconstrucción vieja no pisa a la más reciente.
    function keyNow() {
      var clipFile = q("[data-clip]").files[0];
      return JSON.stringify([options(), selected.map(function (item) { return item.id || item.url; }), closingUrl(), designFrame(), clipFile ? clipFile.name + clipFile.size + clipFile.lastModified : ""]);
    }
    function rebuild() {
      var config = options(), key = keyNow();
      if (key === planKey && plan) return Promise.resolve(plan);
      planKey = key;
      q("[data-wait]").hidden = false;
      var chosen = usesPhotos() ? selected : [];
      if (plan) plan.stop();
      var current = building = Promise.all([Promise.all(chosen.map(function (item) { return photo(item).catch(function () { return null; }); })), media.portada ? photo(media.portada).catch(function () { return null; }) : Promise.resolve(null), closingImage(config).catch(function () { return null; }), frameImage().catch(function () { return null; }), loadClip()]).then(function (loaded) {
        // Una foto que no carga (archivo borrado en WordPress) se salta: el video sale con las demás y se avisa.
        var images = loaded[0].filter(Boolean), missing = loaded[0].length - images.length;
        if (usesPhotos() && !images.length) throw new Error(chosen.length ? "No se pudo cargar ninguna de las fotos elegidas. Revisa la galería del inmueble." : "Elige al menos una foto o cambia el contenido a «Solo el video».");
        warning = missing ? (missing === 1 ? "Una foto no se pudo cargar y no va en el video." : missing + " fotos no se pudieron cargar y no van en el video.") : "";
        var cover = info.cover || {};
        // El recorte se lee ahora: un video recién cargado acaba de poner sus límites.
        var range = clipRange() || {};
        return scenes.build({ cover: loaded[1] || images[0], photos: images, clip: loaded[4], clipStart: range.start, clipEnd: range.end, clipFirst: config.mode !== "photos_video", type: config.type || "Inmueble", deal: config.deal, details: [config.location, config.code ? "Cód. " + config.code.replace(/^#/, "") : ""].filter(Boolean).join(" · "), fill: config.fill, seconds: config.seconds, style: config.style, closingImage: loaded[2], contact: config.closing === "card" || !loaded[2] ? info.contact : null,
          design: { frame: loaded[3], type: cover.color_tipo, band: cover.color_franja, bandText: cover.color_texto_franja, haze: cover.aclarado, height: cover.altura } });
      }).then(function (built) {
        if (current !== building) return plan;
        plan = built; planKey = keyNow(); error(warning); seekTo(cursor); return plan;
      }).catch(function (exception) {
        if (current === building) { plan = null; planKey = ""; error(exception.message); }
        return null;
      }).finally(function () { if (current === building) { q("[data-wait]").hidden = true; updateControls(); } });
      updateControls();
      return current;
    }
    var timer = null;
    // Cualquier cambio (fotos, estilo, música, cierre…) vuelve la vista previa al inicio. Los de estilo y música
    // (autoplay) la reproducen de una vez desde el principio para ver cómo queda; al elegir o mover fotos solo vuelve
    // a reproducirse si ya estaba sonando.
    // Al mover el recorte (focus «start» o «end») la vista previa se para en ese punto del video.
    function changed(autoplay, focus) {
      var wasPlaying = !!playing || autoplay === true;
      stopPreview(); clearTimeout(timer);
      cursor = 0; q("[data-seek]").value = 0;
      timer = setTimeout(function () {
        rebuild().then(function (built) {
          if (!built || recording) return;
          if (focus && built.clip) seekTo((focus === "end" ? built.clip.end - 0.1 : built.clip.visible) / built.total);
          else seekTo(0);
          if (wasPlaying && !playing) q("[data-play]").click();
        });
      }, 180);
      updateControls();
    }

    function renderPicker() {
      var picker = q("[data-picker]"); picker.replaceChildren();
      if (!candidates.length) { var empty = document.createElement("p"); empty.className = "cpv-empty"; empty.textContent = "El inmueble aún no tiene fotos en la galería. Agrégalas con el botón de abajo o usa solo el video."; picker.append(empty); }
      selected.concat(candidates.filter(function (item) { return selected.indexOf(item) < 0; })).forEach(function (item) {
        var position = selected.indexOf(item), card = document.createElement("div"), image = document.createElement("img"), toggle = document.createElement("label"), checkbox = document.createElement("input");
        card.className = "cpv-photo" + (position >= 0 ? " is-selected" : "");
        image.alt = ""; image.loading = "lazy"; if (window.commercialPropertyMedia && window.commercialPropertyMedia.showImage) window.commercialPropertyMedia.showImage(root, image, item); else image.src = item.url;
        checkbox.type = "checkbox"; checkbox.checked = position >= 0;
        checkbox.setAttribute("aria-label", (position >= 0 ? "Quitar del video la foto " + (position + 1) : "Agregar foto al video"));
        checkbox.addEventListener("change", function () {
          if (checkbox.checked && selected.length >= MAX_PHOTOS) { checkbox.checked = false; error("El video admite hasta " + MAX_PHOTOS + " fotos."); return; }
          error(""); if (checkbox.checked) selected.push(item); else selected.splice(selected.indexOf(item), 1);
          renderPicker(); changed();
        });
        toggle.className = "cpv-photo-check"; toggle.append(checkbox);
        var badge = document.createElement("span"); badge.className = "cpv-photo-number"; badge.textContent = position >= 0 ? String(position + 1) : "";
        card.append(image, toggle, badge);
        if (media.portada === item || extras.indexOf(item) >= 0) { var tag = document.createElement("span"); tag.className = "cpv-photo-tag" + (media.portada === item ? "" : " is-extra"); tag.textContent = media.portada === item ? "Portada" : "Agregada"; card.append(tag); }
        if (position >= 0) {
          var moves = document.createElement("div"); moves.className = "cpv-photo-moves";
          [["←", -1, "antes"], ["→", 1, "después"]].forEach(function (move) {
            var button = document.createElement("button"); button.type = "button"; button.textContent = move[0];
            button.setAttribute("aria-label", "Mover la foto " + (position + 1) + " " + move[2]);
            button.disabled = position + move[1] < 0 || position + move[1] >= selected.length;
            button.addEventListener("click", function () { selected.splice(position + move[1], 0, selected.splice(position, 1)[0]); renderPicker(); changed(); });
            moves.append(button);
          });
          card.append(moves);
        }
        picker.append(card);
      });
      updateControls();
    }

    async function musicBuffer(context) {
      var choice = option("music"), file = q("[data-audio]").files[0];
      if (choice === "none" || (choice === "own" && !file) || (choice !== "own" && !song())) return null;
      var key = choice === "own" ? "own:" + file.name + ":" + file.size + ":" + file.lastModified : choice;
      if (music.key !== key) {
        var data = choice === "own" ? await file.arrayBuffer() : await (await fetch(choice, { credentials: "same-origin" })).arrayBuffer();
        music = { key: key, buffer: await context.decodeAudioData(data) };
      }
      return music.buffer;
    }
    // Música de fondo: entra suave, se repite si es corta, baja en el último segundo y, si el video del recorrido
    // conserva su sonido (duck = [inicio, fin] en segundos del video final), queda bajita mientras suena.
    function startMusic(context, buffer, target, from, total, duck) {
      var source = context.createBufferSource(), gain = context.createGain(), now = context.currentTime;
      source.buffer = buffer; source.loop = true;
      function level(t) {
        var value = 0.4;
        if (duck) {
          if (t >= duck[0] && t <= duck[1]) value = 0.08;
          else if (t > duck[0] - 0.5 && t < duck[0]) value = 0.4 - 0.32 * (t - (duck[0] - 0.5)) / 0.5;
          else if (t > duck[1] && t < duck[1] + 0.5) value = 0.08 + 0.32 * (t - duck[1]) / 0.5;
        }
        if (t > total - 1.2) value = Math.min(value, 0.4 * Math.max(0, (total - t) / 1.2));
        return Math.max(0.0001, value);
      }
      var first = from + 0.6, points = [first].concat(duck ? [duck[0] - 0.5, duck[0], duck[1], duck[1] + 0.5] : [], [total - 1.2, total]);
      gain.gain.setValueAtTime(0.0001, now);
      points.filter(function (t) { return t >= first && t <= total; }).sort(function (a, b) { return a - b; }).forEach(function (t) { gain.gain.linearRampToValueAtTime(level(t), now + t - from); });
      source.connect(gain).connect(target); source.start(now, from % buffer.duration);
      return source;
    }
    function stopPreview() {
      if (!playing) return;
      cancelAnimationFrame(playing.frame); if (playing.source) try { playing.source.stop(); } catch (_error) {}
      if (plan) plan.stop();
      playing = null;
      q("[data-play] span").textContent = "Reproducir"; q("[data-play] i").className = "fa-solid fa-play";
    }
    q("[data-play]").addEventListener("click", async function () {
      if (playing) { stopPreview(); return; }
      trimStop();
      var built = await rebuild(); if (!built) return;
      var from = cursor >= 0.999 ? 0 : cursor * built.total, session = playing = { frame: 0, source: null };
      q("[data-play] span").textContent = "Pausar"; q("[data-play] i").className = "fa-solid fa-pause";
      q("[data-music-preview]").pause();
      try {
        audio = audio || new AudioContext(); await audio.resume();
        var buffer = await musicBuffer(audio);
        if (playing !== session) return;
        if (buffer) session.source = startMusic(audio, buffer, audio.destination, from, built.total, duckRange(built));
      } catch (_error) { /* La vista previa sigue sin música. */ }
      try { var voice = clipAudio(audio); if (voice) voice.connect(audio.destination); } catch (_error) { /* Sigue sin el sonido del video. */ }
      var start = performance.now() - from * 1000;
      (function tick(now) {
        if (playing !== session) return;
        var t = (now - start) / 1000;
        if (t >= built.total) { seekTo(1); stopPreview(); return; }
        cursor = t / built.total; q("[data-seek]").value = Math.round(cursor * 1000); built.sync(t, true); render(t);
        session.frame = requestAnimationFrame(tick);
      })(performance.now());
    });
    q("[data-seek]").addEventListener("input", function (event) { stopPreview(); seekTo(Number(event.target.value) / 1000); });
    function duckRange(built) { return clipSound() && built.clip ? [built.clip.start, built.clip.end] : null; }

    // Grabación: el lienzo se pinta en tiempo real y MediaRecorder lo guarda con la música. Si la pestaña se oculta,
    // el navegador deja de pintar: se pausa la grabación y la música, y sigue al volver.
    async function record() {
      var type = recorderType();
      if (!type || !canvas.captureStream) throw new Error("Este navegador no puede crear videos. Usa Chrome o Edge actualizados.");
      var built = await rebuild(); if (!built) throw new Error("Revisa las fotos del video.");
      stopPreview(); q("[data-music-preview]").pause();
      audio = audio || new AudioContext(); await audio.resume();
      var buffer = await musicBuffer(audio).catch(function () { throw new Error("No se pudo leer la canción. Prueba con otro archivo MP3 o M4A."); });
      var stream = canvas.captureStream(30), destination = null, voice = clipAudio(audio);
      if (buffer || voice) { destination = audio.createMediaStreamDestination(); destination.stream.getAudioTracks().forEach(function (track) { stream.addTrack(track); }); }
      var recorder = new MediaRecorder(stream, { mimeType: type, videoBitsPerSecond: 10000000, audioBitsPerSecond: 160000 });
      var chunks = [], session = recording = { recorder: recorder, cancelled: false, frame: 0 };
      updateControls();
      return new Promise(function (resolve, reject) {
        var elapsed = 0, last = 0, source = null;
        function visibility() {
          if (recorder.state === "inactive") return;
          if (document.hidden) { recorder.pause(); audio.suspend(); built.stop(); status("Grabación en pausa: vuelve a esta pestaña para continuar."); }
          else { last = performance.now(); recorder.resume(); audio.resume(); }
        }
        function finish() { built.stop(); if (voice) voice.disconnect(); document.removeEventListener("visibilitychange", visibility); cancelAnimationFrame(session.frame); if (source) try { source.stop(); } catch (_error) {} stream.getTracks().forEach(function (track) { track.stop(); }); }
        recorder.ondataavailable = function (event) { if (event.data && event.data.size) chunks.push(event.data); };
        recorder.onerror = function () { finish(); reject(new Error("El navegador no pudo grabar el video. Intenta de nuevo.")); };
        recorder.onstop = function () { finish(); if (session.cancelled) reject(new Error("")); else resolve(new Blob(chunks, { type: type.split(";")[0] })); };
        document.addEventListener("visibilitychange", visibility);
        built.sync(0, true); built.draw(ctx, 0);
        recorder.start(1000);
        if (voice) voice.connect(destination);
        if (buffer) source = startMusic(audio, buffer, destination, 0, built.total, duckRange(built));
        last = performance.now();
        (function tick(now) {
          if (recording !== session || recorder.state === "inactive") return;
          if (!document.hidden && recorder.state === "recording") {
            elapsed += Math.max(0, now - last) / 1000; last = now;
            var progress = Math.min(100, Math.round(elapsed / built.total * 100));
            q("[data-progress]").value = progress; status("Creando tu video… " + progress + " %. Mantén esta pestaña abierta.");
            if (elapsed >= built.total) { built.draw(ctx, built.total); recorder.stop(); return; }
            built.sync(elapsed, true); built.draw(ctx, elapsed);
          }
          session.frame = requestAnimationFrame(tick);
        })(performance.now());
      });
    }
    q("[data-generate]").addEventListener("click", async function () {
      if (busy()) return;
      error(""); q("[data-output]").hidden = true;
      // El código y la ubicación siempre salen en la portada.
      var missingField = [["type_id", "Escoge el tipo de inmueble."], ["city", "Escoge la ciudad del inmueble."], ["barrio", "Escoge el barrio del inmueble."], ["code", "Escribe el código del inmueble."]].find(function (item) { return !option(item[0]); });
      if (missingField) { error(missingField[1]); q('[data-option="' + missingField[0] + '"]').focus(); return; }
      if (!knownBarrio()) { error("Escoge un barrio de la lista de " + option("city") + "."); q('[data-option="barrio"]').focus(); return; }
      if (usesClip() && !q("[data-clip]").files[0]) { error("Sube el video del recorrido o elige «Solo fotos»."); return; }
      if (option("music") === "own" && !q("[data-audio]").files[0]) { error("Elige tu canción o cambia la música."); return; }
      q("[data-progress]").hidden = false; q("[data-progress]").value = 0; status("Preparando el video…");
      try {
        var blob = await record();
        if (outputUrl) URL.revokeObjectURL(outputUrl);
        outputUrl = URL.createObjectURL(blob);
        var mp4 = blob.type.indexOf("mp4") >= 0, name = "inmueble-" + (option("code") || media.id_inmueble || media.ticket_pk) + (mp4 ? ".mp4" : ".webm");
        q("[data-output] video").src = outputUrl; q("[data-download]").hidden = false; q("[data-download]").href = outputUrl; q("[data-download]").download = name;
        q("[data-output-note]").textContent = mp4 ? "Descárgalo para publicarlo en WhatsApp, Instagram, TikTok o YouTube." : "Este navegador solo graba WebM. Para un MP4 crea el video en Chrome o Edge actualizados.";
        q("[data-output]").hidden = false; status("Tu video está listo. Revísalo y descárgalo.");
        q("[data-output]").scrollIntoView({ block: "nearest", behavior: "smooth" });
        lastBlob = blob; q("[data-youtube-result]").hidden = true;
        autoPublish = youtubeReady() && q("[data-youtube-auto]").checked;
      } catch (exception) {
        if (exception.message) { error(exception.message); status("No se pudo crear el video."); } else status("Grabación detenida.");
      } finally { recording = null; q("[data-progress]").hidden = true; seekTo(cursor); updateControls(); }
      if (autoPublish) { autoPublish = false; publish(); }
    });
    var autoPublish = false;

    // YouTube: el video se manda por partes al panel, que las pasa a una subida reanudable del canal (el archivo no se
    // guarda en el servidor). Al final van la portada como miniatura, las listas y el enlace queda en el inmueble.
    // Si el inmueble ya tiene enlace de video (guardado o escrito en el formulario) no se publica otro: se duplicaría.
    function videoField() { return root.querySelector('[name="video_del_inmueble"]') || (entry && entry.querySelector('[name="video_del_inmueble"]')); }
    function hasVideo() { var field = videoField(); return !!((info.youtube && info.youtube.existing) || (field && field.value.trim())); }
    var EXISTING_NOTE = "Este inmueble ya tiene su video en YouTube (enlace en «Video del inmueble»): no se publica otro para no duplicarlo en el canal. Si hay que cambiarlo, quita primero ese enlace, guarda y vuelve a abrir.";
    function youtubeReady() { return !!(info.youtube && info.youtube.ready) && !hasVideo(); }
    function youtubeSetup() {
      var yt = info.youtube, saved = (draft.youtube || {});
      q("[data-youtube-step]").hidden = !yt;
      if (!yt) return;
      var ready = youtubeReady();
      var note = ready ? "Sube el video como Short público al canal" + (yt.channel ? " «" + yt.channel + "»" : "") + ", con la portada como miniatura y en sus listas de Venta o Arriendo. El enlace queda guardado en el inmueble." : yt.ready && hasVideo() ? EXISTING_NOTE : yt.message;
      q("[data-youtube-note]").textContent = note;
      q("[data-youtube-title]").value = saved.title || yt.title || ""; q("[data-youtube-description]").value = saved.description || yt.description || "";
      q("[data-youtube-auto]").checked = ready && (saved.auto !== undefined ? saved.auto : true);
      ["[data-youtube-auto]", "[data-youtube-title]", "[data-youtube-description]", "[data-youtube-file]"].forEach(function (selector) { q(selector).toggleAttribute("data-locked", !ready); });
      updateControls();
    }
    function wait(ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); }
    // Miniatura: la portada ya armada (tipo, negocio y datos), en JPEG de menos de 2 MB como pide YouTube.
    async function coverThumbnail() {
      if (!plan) return null;
      var surface = document.createElement("canvas"); surface.width = scenes.WIDTH; surface.height = scenes.HEIGHT;
      plan.draw(surface.getContext("2d"), 2.6);
      for (var quality of [0.88, 0.75, 0.6]) {
        var blob = await new Promise(function (resolve) { surface.toBlob(resolve, "image/jpeg", quality); });
        if (blob && blob.size < 2 * 1024 * 1024) return blob;
      }
      return null;
    }
    // Tipo del archivo para YouTube: el del navegador o, si no lo trae (pasa con .mov en Windows), el de la extensión.
    function videoMime(blob) {
      var type = (blob.type || "").toLowerCase(), name = (blob.name || "").toLowerCase();
      if (type.indexOf("quicktime") >= 0 || /\.mov$/.test(name)) return "video/quicktime";
      if (type.indexOf("webm") >= 0 || /\.webm$/.test(name)) return "video/webm";
      if (type.indexOf("mp4") >= 0 || type.indexOf("m4v") >= 0 || /\.(mp4|m4v)$/.test(name)) return "video/mp4";
      return "";
    }
    // Video hecho en otro lado: se revisa en la vista del resultado y se publica igual que uno creado aquí.
    function readyMadeVideo() {
      var input = q("[data-youtube-file]"), file = input.files && input.files[0];
      if (!file || busy()) return;
      error("");
      if (!videoMime(file)) { input.value = ""; error("Elige un video MP4, MOV o WebM."); return; }
      if (file.size > 1024 * 1024 * 1024) { input.value = ""; error("El video pesa más de 1 GB: YouTube no lo recibe desde aquí."); return; }
      if (outputUrl) URL.revokeObjectURL(outputUrl);
      outputUrl = URL.createObjectURL(file); lastBlob = file; readyFile = file;
      q("[data-output] video").src = outputUrl; q("[data-download]").hidden = true;
      q("[data-output-note]").textContent = "Video subido: " + file.name + ". Revísalo y pulsa Publicar en YouTube.";
      q("[data-youtube-result]").hidden = true; q("[data-output]").hidden = false;
      status(youtubeReady() ? "Video listo para publicar en YouTube." : "YouTube no está listo para publicar.");
      q("[data-output]").scrollIntoView({ block: "nearest", behavior: "smooth" });
      updateControls();
    }
    // Miniatura: YouTube la acepta cuando termina de procesar el Short (de segundos a minutos). Se pregunta cada 10 s
    // con peticiones cortas; si se cierra la ventana, el video y su enlace ya quedaron y solo falta la miniatura.
    // La portada ya quedó en el servidor (llegó con finish): sigue preguntando aunque se cierre esta ventana, y si se cierra
    // la página, el servidor la pone solo al abrir el estudio otra vez o en la tarea programada de redes.
    async function putThumbnail(token, line, thumbnail) {
      if (!thumbnail) { line.textContent = "YouTube usará un cuadro del video como miniatura."; return; }
      line.textContent = "La portada se pondrá como miniatura cuando YouTube termine de procesar el video (puedes cerrar esta ventana).";
      for (var round = 0; round < 90; round++) {
        await wait(round ? 10000 : 4000);
        try {
          var answer = await request("commercial_property_video_youtube_thumbnail", { token: token });
          if (!answer.done) continue;
          line.textContent = answer.thumbnail ? "Con la portada como miniatura." : answer.warning;
          if (!answer.thumbnail) line.className = "cpv-youtube-warning";
          return;
        } catch (exception) { if (round > 3) break; }
      }
      // Sin respuesta final (o la sesión ya la cerró el servidor): el servidor termina la miniatura por su cuenta.
      line.textContent = "La portada se pondrá como miniatura cuando YouTube termine de procesar el video.";
    }
    async function publish() {
      if (!lastBlob || busy() || !youtubeReady()) return;
      var title = q("[data-youtube-title]").value.trim(), description = q("[data-youtube-description]").value.trim();
      if (!title) { error("Escribe el título del video para YouTube."); q("[data-youtube-title]").focus(); return; }
      publishing = true; updateControls(); error(""); q("[data-youtube-result]").hidden = true;
      var bar = q("[data-progress]"); bar.hidden = false; bar.value = 0; status("Conectando con YouTube…");
      try {
        var mime = videoMime(lastBlob);
        var session = await request("commercial_property_video_youtube_start", { title: title, description: description, size: lastBlob.size, mime: mime, origen: lastBlob === readyFile ? "subido" : "estudio" }), offset = 0;
        while (offset < lastBlob.size) {
          var part = lastBlob.slice(offset, Math.min(lastBlob.size, offset + session.chunk)), answer = null;
          for (var attempt = 1; !answer; attempt++) {
            try { answer = await request("commercial_property_video_youtube_chunk", { token: session.token, offset: offset, chunk: part }); }
            catch (exception) { if (attempt >= 3) throw exception; status("Se cortó la conexión; reintentando…"); await wait(1500 * attempt); }
          }
          offset = answer.offset; bar.value = Math.round(offset / lastBlob.size * 95);
          status("Subiendo a YouTube… " + bar.value + " %. Mantén esta ventana abierta.");
          if (answer.done) break;
        }
        status("Guardando el enlace y agregando el video a sus listas…");
        // finish es corto y se puede repetir sin duplicar las listas; la miniatura va después, sin bloquear.
        var thumbnail = await coverThumbnail(), result = null;
        for (var tries = 1; !result; tries++) {
          try { result = await request("commercial_property_video_youtube_finish", thumbnail ? { token: session.token, thumbnail: thumbnail } : { token: session.token }); }
          catch (exception) { if (tries >= 3) throw exception; await wait(3000 * tries); }
        }
        bar.value = 100; info.youtube.existing = result.url; lastBlob = null; q("[data-youtube-file]").value = "";
        var box = q("[data-youtube-result]"); box.replaceChildren();
        var heading = document.createElement("strong"); heading.textContent = "Publicado en YouTube";
        var link = document.createElement("a"); link.href = result.url; link.target = "_blank"; link.rel = "noopener"; link.textContent = result.url;
        box.append(heading, link);
        var details = [result.playlists.length ? "Listas: " + result.playlists.join(", ") + "." : "", "El enlace quedó guardado en el inmueble."].filter(Boolean).join(" ");
        [details].concat(result.warnings || []).forEach(function (text, index) { var line = document.createElement("p"); line.textContent = text; if (index) line.className = "cpv-youtube-warning"; box.append(line); });
        var thumbLine = document.createElement("p"); box.append(thumbLine);
        box.hidden = false;
        putThumbnail(session.token, thumbLine, thumbnail);
        // El campo «Video del inmueble» del formulario abierto toma el enlace nuevo, para que al guardar no se pierda.
        var field = videoField();
        if (field) { field.value = result.url; field.dispatchEvent(new Event("input", { bubbles: true })); field.dispatchEvent(new Event("change", { bubbles: true })); }
        youtubeSetup();
        status((result.warnings || []).length ? "Publicado en YouTube, con avisos." : "Listo: el video quedó publicado en YouTube.");
        var done = "Video publicado en YouTube: el enlace quedó en «Video del inmueble». " + (result.warnings || []).join(" ");
      } catch (exception) {
        error(exception.message || "No se pudo publicar en YouTube."); status("No se pudo publicar en YouTube. Puedes intentarlo de nuevo.");
      } finally { publishing = false; bar.hidden = true; updateControls(); }
      if (done) handOff(done.trim());
    }
    // Publicado el video, el estudio se cierra solo y lleva al último paso del ingreso (Fotos y video), con el enlace
    // ya puesto y el botón para guardar o publicar el inmueble a la vista. La miniatura sigue en segundo plano.
    var handedOff = false;
    function handOff(text) {
      handedOff = true;
      if (dialog.open) dialog.close();
      if (window.commercialPropertyMedia && window.commercialPropertyMedia.notice) window.commercialPropertyMedia.notice(root, text);
      var field = videoField(), submit = entry && entry.querySelector("[data-property-submit]");
      if (entry) {
        var tabs = entry.querySelectorAll("[data-entry-tab]"), last = tabs[tabs.length - 1];
        if (last && last.getAttribute("aria-current") !== "step") last.click();
      }
      (field || root).scrollIntoView({ block: "center", behavior: "smooth" });
      if (submit && !submit.hidden) submit.focus({ preventScroll: true });
    }
    q("[data-youtube-publish]").addEventListener("click", publish);
    q("[data-youtube-file]").addEventListener("change", readyMadeVideo);
    q("[data-cancel]").addEventListener("click", function () { if (recording) { recording.cancelled = true; if (recording.recorder.state !== "inactive") recording.recorder.stop(); } });

    q('[data-option="music"]').addEventListener("change", musicChanged);
    q("[data-audio]").addEventListener("change", function () { musicChanged(); changed(true); });
    q("[data-clip]").addEventListener("change", function () { changed(true); });
    // Vista del recorte: muestra el cuadro donde queda cada barra y «Ver el tramo» lo reproduce de inicio a fin.
    var trimViewer = q("[data-trim-video]"), trimEnd = 0;
    function trimShow(at) { trimStop(); if (isFinite(at)) trimViewer.currentTime = at; }
    function trimStop() { trimEnd = 0; trimViewer.pause(); q("[data-trim-play] span").textContent = "Ver el tramo"; q("[data-trim-play] i").className = "fa-solid fa-play"; }
    trimViewer.addEventListener("timeupdate", function () { if (trimEnd && trimViewer.currentTime >= trimEnd) { trimStop(); trimViewer.currentTime = trimEnd; } });
    q("[data-trim-play]").addEventListener("click", function () {
      var range = clipRange(); if (!range) return;
      if (trimEnd) { trimStop(); return; }
      stopPreview(); trimEnd = range.end; trimViewer.currentTime = range.start; trimViewer.play().catch(function () {});
      q("[data-trim-play] span").textContent = "Detener"; q("[data-trim-play] i").className = "fa-solid fa-pause";
    });
    trimNodes().forEach(function (node) { node.addEventListener("input", function () { trimMoved(node.dataset.trim); trimShow(Number(trimNodes()[node.dataset.trim === "end" ? 1 : 0].value)); }); });
    q("[data-extra-photos]").addEventListener("change", function (event) {
      var files = Array.prototype.filter.call(event.target.files || [], function (file) { return /^image\//.test(file.type); }), room = MAX_PHOTOS - selected.length;
      event.target.value = "";
      if (!files.length) return;
      files.forEach(function (file, index) {
        var item = { id: 0, file: file, url: URL.createObjectURL(file) };
        extras.push(item); candidates.push(item);
        if (index < room) selected.push(item);
      });
      error(files.length > room ? "El video admite hasta " + MAX_PHOTOS + " fotos: las que no cupieron quedaron sin marcar." : "");
      if (option("mode") === "video") q('[data-option="mode"]').value = "video_photos";
      renderPicker(); changed();
    });
    q('[data-option="city"]').addEventListener("change", function () { fillBarrios(); if (!knownBarrio()) q('[data-option="barrio"]').value = ""; });
    q("[data-music-random]").addEventListener("click", function () {
      var current = song(); if (!current) return;
      var others = info.music.filter(function (item) { return item.style === current.style && item.url !== current.url; });
      if (!others.length) return;
      q('[data-option="music"]').value = others[Math.floor(Math.random() * others.length)].url; musicChanged(); changed(true);
    });
    // Las listas (estilo, música, cierre, tipo…) reproducen la vista previa desde el inicio; lo que se escribe (barrio,
    // código) solo la vuelve al inicio, para no arrancarla con cada letra.
    dialog.querySelectorAll("[data-option]").forEach(function (node) { if (node.tagName === "SELECT") node.addEventListener("change", function () { changed(true); }); else node.addEventListener("input", function () { changed(); }); });
    function close() { if (recording && !window.confirm("El video se está creando. ¿Cerrar y detenerlo?")) return; if (publishing && !window.confirm("El video se está subiendo a YouTube. ¿Cerrar y dejar la publicación a medias?")) return; if (dialog.open) dialog.close(); }
    q("[data-close]").addEventListener("click", close);
    dialog.addEventListener("cancel", function (event) { event.preventDefault(); close(); });
    dialog.addEventListener("close", function () {
      root._videoDraft = { selected: selected.slice(), options: options(), extras: extras, youtube: info.youtube ? { title: q("[data-youtube-title]").value, description: q("[data-youtube-description]").value, auto: q("[data-youtube-auto]").checked } : draft.youtube };
      if (recording) { recording.cancelled = true; if (recording.recorder.state !== "inactive") recording.recorder.stop(); }
      stopPreview(); clearTimeout(timer); observer.disconnect();
      urls.forEach(function (url) { URL.revokeObjectURL(url); }); if (outputUrl) URL.revokeObjectURL(outputUrl);
      if (plan) plan.stop(); if (clip.url) URL.revokeObjectURL(clip.url); if (ownSong) URL.revokeObjectURL(ownSong); q("[data-music-preview]").pause();
      if (audio) audio.close().catch(function () {});
      dialog.remove(); active = null; if (opener && opener.isConnected && !handedOff) opener.focus();
    });
    var observer = new MutationObserver(function () { if (!root.isConnected && dialog.open) dialog.close(); }); observer.observe(document.body, { childList: true, subtree: true });

    if (!candidates.length) q('[data-option="mode"]').value = "video";
    renderPicker();
    if (!scenes) { error("No se cargó el creador de videos. Recarga la página."); return; }
    request("commercial_property_video_config").then(function (config) {
      info = { closing: config.closing || { general: "", tipos: {} }, cover: config.cover || {}, music: config.music || [], contact: config.contact || {}, property: config.property || null, catalogs: config.catalogs || { tipos: [], ciudades: [], barrios: [] }, youtube: config.youtube || null };
      info.closing.tipos = info.closing.tipos || {};
      fillMusic(); fillCatalogs();
      prefill(); youtubeSetup();
      var hasImage = !!closingUrl(), choice = q("[data-closing-image]");
      choice.disabled = !hasImage; choice.textContent = hasImage ? "Imagen de la empresa" : "Imagen de la empresa (no configurada)";
      if (!hasImage) q('[data-option="closing"]').value = "card";
      if (uploadOnly) status(info.youtube && info.youtube.ready ? "Elige el video en el paso 2." : "YouTube no está listo para publicar.");
      else status(recorderType() ? "Revisa la vista previa y pulsa Crear video. Tarda lo mismo que dura el video." : "Este navegador no puede crear videos. Usa Chrome o Edge actualizados.");
      return rebuild();
    }).catch(function (exception) { error(exception.message); status("No se pudo preparar el estudio."); q("[data-wait]").hidden = true; });
  };
})();
