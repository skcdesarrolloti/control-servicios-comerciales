/*
 * Escenas del video del inmueble, dibujadas en Canvas 2D a 1080 × 1920 (9:16): portada con el diseño de la marca sobre
 * la foto de portada, las fotos con acercamiento suave y transiciones, y el cierre (imagen de Configuración o tarjeta
 * con el contacto del consultor/a). Los tiempos y los estilos de transición vienen de creator-pieces-marketing
 * (src/model.js y server/video.js); allá los arma FFmpeg con xfade, aquí se dibujan en el navegador.
 */
(function () {
  "use strict";
  var W = 1080, H = 1920, NAVY = "#0b2a5b", ORANGE = "#f47c20";
  var COVER_SECONDS = 4, CLOSING_SECONDS = 4.5, TRANSITION = 0.6;
  var DISPLAY = "SCM Video Display", SANS = "SCM Video Sans";
  var STYLES = {
    variada: ["slidedown", "slideleft", "fade", "slideup", "circleopen", "slideright", "smoothleft", "wipedown"],
    alegre: ["slideleft", "zoomin", "circleopen", "slideup", "coverright", "radial", "slideright", "coverleft", "slidedown"],
    encantadora: ["fade", "smoothleft", "smoothup", "fade", "smoothright", "circleopen", "smoothdown"],
    clasica: ["slidedown"],
  };
  var script = document.currentScript && document.currentScript.src;
  var base = script ? new URL("../", script).href : "assets/";
  var fontsReady = null, logoReady = null;

  function clamp(value) { return Math.max(0, Math.min(1, value)); }
  function ease(value) { value = clamp(value); return value < 0.5 ? 4 * value * value * value : 1 - Math.pow(-2 * value + 2, 3) / 2; }
  function surface() { var node = document.createElement("canvas"); node.width = W; node.height = H; return node; }
  // Un <video> no tiene naturalWidth: su tamaño real es videoWidth (con width daría 0 y no se pintaría nada).
  function size(image) { return { w: image.videoWidth || image.naturalWidth || image.width, h: image.videoHeight || image.naturalHeight || image.height }; }
  function coverRect(image, width, height) {
    var s = size(image), scale = Math.max(width / s.w, height / s.h);
    return { x: (width - s.w * scale) / 2, y: (height - s.h * scale) / 2, w: s.w * scale, h: s.h * scale };
  }
  function containRect(image, width, height) {
    var s = size(image), scale = Math.min(width / s.w, height / s.h);
    return { x: (width - s.w * scale) / 2, y: (height - s.h * scale) / 2, w: s.w * scale, h: s.h * scale };
  }
  function font(ctx, family, weight, px) { ctx.font = weight + " " + px + 'px "' + family + '", sans-serif'; }
  // Reduce el tamaño hasta que el texto quepa en el ancho: los tipos largos (APARTAESTUDIO) no se salen de la pieza.
  function fitSize(ctx, text, maxWidth, px, family, weight) {
    for (; px > 14; px -= 2) { font(ctx, family, weight, px); if (ctx.measureText(text).width <= maxWidth) break; }
    return px;
  }

  function loadImage(src) {
    return new Promise(function (resolve, reject) {
      var image = new Image();
      image.onload = function () { resolve(image); };
      image.onerror = function () { reject(new Error("No se pudo cargar una imagen del video.")); };
      image.src = src;
    });
  }
  function loadFonts() {
    if (!fontsReady) {
      fontsReady = Promise.all([[DISPLAY, "fonts/bebas-neue.ttf", "400"], [SANS, "fonts/poppins-semibold.ttf", "600"], [SANS, "fonts/poppins-bold.ttf", "700"]].map(function (entry) {
        var face = new FontFace(entry[0], "url(" + base + entry[1] + ")", { weight: entry[2] });
        return face.load().then(function (loaded) { document.fonts.add(loaded); });
      })).catch(function (error) { fontsReady = null; throw error; });
    }
    return fontsReady;
  }
  function loadLogo() {
    if (!logoReady) logoReady = loadImage(base + "img/sucasa-logo-video.png").catch(function (error) { logoReady = null; throw error; });
    return logoReady;
  }

  function polygon(ctx, points, color) {
    ctx.beginPath(); ctx.moveTo(points[0][0], points[0][1]);
    points.slice(1).forEach(function (point) { ctx.lineTo(point[0], point[1]); });
    ctx.closePath(); ctx.fillStyle = color; ctx.fill();
  }
  function line(ctx, from, to, color, width) {
    ctx.beginPath(); ctx.moveTo(from[0], from[1]); ctx.lineTo(to[0], to[1]); ctx.strokeStyle = color; ctx.lineWidth = width; ctx.stroke();
  }
  // Esquinas de la pieza: triángulos azules y naranjas, líneas finas y la rejilla de puntos de la marca.
  function corners(ctx) {
    polygon(ctx, [[0, 0], [128, 0], [0, 108]], NAVY);
    line(ctx, [0, 152], [114, 40], ORANGE, 5);
    line(ctx, [0, 220], [186, 0], NAVY, 3);
    polygon(ctx, [[0, 1468], [348, 1920], [0, 1920]], NAVY);
    polygon(ctx, [[0, 1592], [252, 1920], [0, 1920]], ORANGE);
    line(ctx, [0, 1424], [382, 1920], ORANGE, 4);
    polygon(ctx, [[1080, 1480], [1080, 1920], [642, 1920]], NAVY);
    line(ctx, [1080, 1428], [588, 1920], ORANGE, 4);
    ctx.fillStyle = ORANGE;
    for (var row = 0; row < 6; row++) for (var col = 0; col < 5; col++) { ctx.beginPath(); ctx.arc(912 + col * 30, 1658 + row * 34, 4, 0, Math.PI * 2); ctx.fill(); }
  }
  // Línea con el rombo naranja: crece desde el centro según progress.
  function divider(ctx, y, progress) {
    var reach = 157 * ease(progress);
    if (reach <= 0) return;
    line(ctx, [500 - reach, y], [500, y], NAVY, 3);
    line(ctx, [580, y], [580 + reach, y], NAVY, 3);
    ctx.save(); ctx.translate(540, y); ctx.rotate(Math.PI / 4); ctx.fillStyle = ORANGE; ctx.fillRect(-11, -11, 22, 22); ctx.restore();
  }
  function logoAt(ctx, logo, y, width) {
    var s = size(logo), height = width * s.h / s.w;
    ctx.drawImage(logo, (W - width) / 2, y, width, height);
  }
  function band(ctx, text, top, px, progress, minWidth, design) {
    font(ctx, DISPLAY, "400", px);
    var width = Math.min(1000, Math.max(minWidth, ctx.measureText(text).width + 150)), shown = width * ease(progress);
    if (shown <= 0) return;
    ctx.save();
    ctx.beginPath(); ctx.rect((W - shown) / 2, top, shown, 153); ctx.clip();
    ctx.fillStyle = design.band; ctx.fillRect((W - width) / 2, top, width, 153);
    var shade = ctx.createLinearGradient(0, top, 0, top + 153);
    shade.addColorStop(0, "rgba(255,255,255,0.12)"); shade.addColorStop(1, "rgba(0,0,0,0.06)");
    ctx.fillStyle = shade; ctx.fillRect((W - width) / 2, top, width, 153);
    ctx.globalAlpha = ease((progress - 0.4) / 0.6);
    ctx.fillStyle = design.bandText; ctx.textAlign = "center"; ctx.textBaseline = "alphabetic";
    ctx.fillText(text, W / 2, top + 76 + px * 0.35);
    ctx.restore();
  }
  // Fondo de la portada y de la tarjeta de cierre: la foto aclarada, más blanca arriba para que el logo resalte.
  function hazeLayer(photo, haze) {
    var node = surface(), ctx = node.getContext("2d");
    ctx.fillStyle = "#f3f5f9"; ctx.fillRect(0, 0, W, H);
    if (photo) { var rect = coverRect(photo, W, H); ctx.drawImage(photo, rect.x, rect.y, rect.w, rect.h); }
    ctx.fillStyle = "rgba(255,255,255," + haze + ")"; ctx.fillRect(0, 0, W, H);
    var top = ctx.createLinearGradient(0, 0, 0, H * 0.42);
    top.addColorStop(0, "rgba(255,255,255,0.9)"); top.addColorStop(1, "rgba(255,255,255,0)");
    ctx.fillStyle = top; ctx.fillRect(0, 0, W, H * 0.42);
    return node;
  }
  // Foto de una escena: completa sobre un fondo desenfocado de ella misma, o llenando la pantalla.
  function photoLayer(photo, fill) {
    var node = surface(), ctx = node.getContext("2d"), rect = coverRect(photo, W, H);
    if (fill) { ctx.drawImage(photo, rect.x, rect.y, rect.w, rect.h); return node; }
    ctx.filter = "blur(42px)";
    ctx.drawImage(photo, rect.x - 80, rect.y - 80, rect.w + 160, rect.h + 160);
    ctx.filter = "none";
    ctx.fillStyle = "rgba(11,42,91,0.28)"; ctx.fillRect(0, 0, W, H);
    var inner = containRect(photo, W, H);
    ctx.shadowColor = "rgba(0,0,0,0.35)"; ctx.shadowBlur = 40;
    ctx.drawImage(photo, inner.x, inner.y, inner.w, inner.h);
    return node;
  }
  function zoomed(ctx, layer, zoom) {
    var w = W * zoom, h = H * zoom;
    ctx.drawImage(layer, (W - w) / 2, (H - h) / 2, w, h);
  }

  // Medidas de la portada: el grupo (líneas, tipo y franja) queda centrado y se encoge con el tipo.
  function coverLayout(ctx, type, deal, center) {
    var typePx = fitSize(ctx, type, 900, 470, DISPLAY, "400"), dealPx = fitSize(ctx, deal, 860, 150, DISPLAY, "400");
    var cap = typePx * 0.7, top = center - (cap + 303) / 2;
    return { typePx: typePx, dealPx: dealPx, top: top, baseline: top + 62 + cap, band: top + 98 + cap, bottom: top + 303 + cap };
  }
  function drawCover(ctx, scene, t) {
    zoomed(ctx, scene.haze, 1 + 0.05 * t / scene.seconds);
    // Con marco de Configuración (PNG con logo y adornos del mes) se reemplazan las esquinas y el logo de la marca.
    if (scene.frame) ctx.drawImage(scene.frame, 0, 0, W, H);
    else { corners(ctx); logoAt(ctx, scene.logo, 212, 410); }
    var layout = scene.layout, enter = ease(t / 0.8), design = scene.design;
    divider(ctx, layout.top, t / 0.7);
    ctx.save();
    ctx.globalAlpha = enter;
    ctx.translate(W / 2, layout.baseline); ctx.scale(1.06 - 0.06 * enter, 1.06 - 0.06 * enter);
    font(ctx, DISPLAY, "400", layout.typePx); ctx.fillStyle = design.type; ctx.textAlign = "center"; ctx.textBaseline = "alphabetic";
    ctx.fillText(scene.type, 0, 0);
    ctx.restore();
    band(ctx, scene.deal, layout.band, layout.dealPx, (t - 0.3) / 0.7, 710, design);
    divider(ctx, layout.bottom, (t - 0.5) / 0.7);
    if (scene.details) {
      ctx.save(); ctx.globalAlpha = ease((t - 0.9) / 0.6);
      fitSize(ctx, scene.details, 620, 40, SANS, "600"); ctx.fillStyle = design.type; ctx.textAlign = "center";
      ctx.fillText(scene.details, W / 2, layout.bottom + 92);
      ctx.restore();
    }
  }
  function drawPhoto(ctx, scene, t) {
    var progress = t / scene.seconds;
    zoomed(ctx, scene.layer, scene.index % 2 ? 1.08 - 0.07 * progress : 1.01 + 0.07 * progress);
  }
  // Video del recorrido: el cuadro actual, llenando la pantalla o completo sobre un fondo desenfocado de él mismo.
  // Mientras el video busca otro punto (o aún no tiene cuadro) se repite el último pintado, sin parpadeos.
  function drawClip(ctx, scene) {
    var video = scene.video;
    if (video.readyState < 2 || video.seeking || !video.videoWidth) {
      if (scene.last) ctx.drawImage(scene.last, 0, 0); else { ctx.fillStyle = NAVY; ctx.fillRect(0, 0, W, H); }
      return;
    }
    if (!scene.last) scene.last = surface();
    paintClip(scene.last.getContext("2d"), scene);
    ctx.drawImage(scene.last, 0, 0);
  }
  function paintClip(ctx, scene) {
    var video = scene.video;
    var rect = coverRect(video, W, H);
    if (scene.fill) { ctx.drawImage(video, rect.x, rect.y, rect.w, rect.h); return; }
    // Desenfoque barato: el cuadro en miniatura estirado (un filtro blur por cuadro es muy lento a 1080 × 1920).
    var small = scene.small.getContext("2d"), mini = coverRect(video, scene.small.width, scene.small.height);
    small.drawImage(video, mini.x, mini.y, mini.w, mini.h);
    ctx.imageSmoothingQuality = "high"; ctx.drawImage(scene.small, 0, 0, W, H);
    ctx.fillStyle = "rgba(11,42,91,0.3)"; ctx.fillRect(0, 0, W, H);
    var inner = containRect(video, W, H);
    ctx.drawImage(video, inner.x, inner.y, inner.w, inner.h);
  }
  function drawClosing(ctx, scene, t) {
    if (scene.image) { zoomed(ctx, scene.image, 1 + 0.03 * t / scene.seconds); return; }
    zoomed(ctx, scene.haze, 1.04);
    corners(ctx);
    logoAt(ctx, scene.logo, 212, 410);
    var enter = ease(t / 0.8);
    ctx.save(); ctx.globalAlpha = enter; ctx.fillStyle = NAVY; ctx.textAlign = "center";
    fitSize(ctx, "¿TE INTERESA", 900, 200, DISPLAY, "400"); ctx.fillText("¿TE INTERESA", W / 2, 760);
    fitSize(ctx, "ESTE INMUEBLE?", 900, 200, DISPLAY, "400"); ctx.fillText("ESTE INMUEBLE?", W / 2, 935);
    ctx.restore();
    band(ctx, "AGENDA TU VISITA", 985, 130, (t - 0.3) / 0.7, 760, scene.design);
    ctx.save(); ctx.globalAlpha = ease((t - 0.7) / 0.6); ctx.textAlign = "center";
    // Solo la línea comercial (funcionario con id_cargo = 1): ahí llegan todos los clientes.
    var contact = scene.contact || {}, y = 1200;
    if (contact.phone) { fitSize(ctx, contact.phone, 640, 84, SANS, "700"); ctx.fillStyle = ORANGE; ctx.fillText(contact.phone, W / 2, y + 90); y += 90; }
    fitSize(ctx, "sucasainmobiliaria.com.co", 560, 34, SANS, "600"); ctx.fillStyle = NAVY; ctx.fillText("sucasainmobiliaria.com.co", W / 2, Math.max(y + 80, 1440));
    ctx.restore();
  }
  function drawScene(ctx, scene, t) {
    ctx.save();
    ctx.fillStyle = "#fff"; ctx.fillRect(0, 0, W, H);
    if (scene.kind === "cover") drawCover(ctx, scene, t);
    else if (scene.kind === "photo") drawPhoto(ctx, scene, t);
    else if (scene.kind === "clip") drawClip(ctx, scene);
    else drawClosing(ctx, scene, t);
    ctx.restore();
  }

  // Une dos escenas: a sale y b entra (progress de 0 a 1). Equivalentes a las transiciones xfade de FFmpeg.
  function composite(ctx, a, b, kind, progress) {
    var e = ease(progress), r;
    ctx.save();
    switch (kind) {
      case "slideleft": ctx.drawImage(a, -W * e, 0); ctx.drawImage(b, W * (1 - e), 0); break;
      case "slideright": ctx.drawImage(a, W * e, 0); ctx.drawImage(b, -W * (1 - e), 0); break;
      case "slideup": ctx.drawImage(a, 0, -H * e); ctx.drawImage(b, 0, H * (1 - e)); break;
      case "slidedown": ctx.drawImage(a, 0, H * e); ctx.drawImage(b, 0, -H * (1 - e)); break;
      case "coverleft": ctx.drawImage(a, 0, 0); ctx.drawImage(b, W * (1 - e), 0); break;
      case "coverright": ctx.drawImage(a, 0, 0); ctx.drawImage(b, -W * (1 - e), 0); break;
      case "smoothleft": case "smoothright": case "smoothup": case "smoothdown":
        var dx = { smoothleft: -1, smoothright: 1 }[kind] || 0, dy = { smoothup: -1, smoothdown: 1 }[kind] || 0;
        ctx.drawImage(a, dx * W * 0.25 * e, dy * H * 0.25 * e);
        ctx.globalAlpha = e; ctx.drawImage(b, -dx * W * 0.25 * (1 - e), -dy * H * 0.25 * (1 - e)); break;
      case "circleopen":
        ctx.drawImage(a, 0, 0); ctx.beginPath(); ctx.arc(W / 2, H / 2, e * Math.hypot(W / 2, H / 2), 0, Math.PI * 2); ctx.clip(); ctx.drawImage(b, 0, 0); break;
      case "radial":
        ctx.drawImage(a, 0, 0); ctx.beginPath(); ctx.moveTo(W / 2, H / 2); r = Math.hypot(W, H);
        ctx.arc(W / 2, H / 2, r, -Math.PI / 2, -Math.PI / 2 + e * Math.PI * 2); ctx.closePath(); ctx.clip(); ctx.drawImage(b, 0, 0); break;
      case "wipedown": ctx.drawImage(a, 0, 0); ctx.beginPath(); ctx.rect(0, 0, W, H * e); ctx.clip(); ctx.drawImage(b, 0, 0); break;
      case "zoomin":
        ctx.globalAlpha = 1; ctx.drawImage(b, 0, 0);
        ctx.globalAlpha = 1 - e; var grow = 1 + 0.45 * e; ctx.drawImage(a, (W - W * grow) / 2, (H - H * grow) / 2, W * grow, H * grow); break;
      default: ctx.drawImage(a, 0, 0); ctx.globalAlpha = e; ctx.drawImage(b, 0, 0);
    }
    ctx.restore();
  }

  function transitionsFor(style) {
    if (STYLES[style]) return STYLES[style];
    // "Sorpresa": todas las transiciones en otro orden cada vez.
    var pool = Object.keys(STYLES).reduce(function (all, key) { return all.concat(STYLES[key]); }, []).filter(function (item, index, list) { return list.indexOf(item) === index; });
    for (var i = pool.length - 1; i > 0; i--) { var j = Math.floor(Math.random() * (i + 1)), swap = pool[i]; pool[i] = pool[j]; pool[j] = swap; }
    return pool;
  }

  function color(value, fallback) { return /^#[0-9a-f]{6}$/i.test(String(value || "")) ? value : fallback; }

  /**
   * Arma el video: options = {cover, photos[], clip (HTMLVideoElement), clipFirst, type, deal, details, fill, seconds,
   * clipStart, clipEnd, style, closingImage, contact, design: {frame (imagen), type, band, bandText, haze (0–95), height (35–65)}}.
   * Devuelve {total, draw(ctx, t), sync(t, playing), stop()}: draw pinta el instante t (segundos) en un lienzo de
   * 1080 × 1920 y sync pone el video del recorrido en ese instante (reproduciéndolo o detenido).
   */
  function build(options) {
    return Promise.all([loadFonts(), loadLogo()]).then(function (loaded) {
      var logo = loaded[1], measure = surface().getContext("2d"), given = options.design || {};
      var design = { type: color(given.type, NAVY), band: color(given.band, ORANGE), bandText: color(given.bandText, "#ffffff") };
      var haze = hazeLayer(options.cover || options.photos[0] || null, Math.max(0, Math.min(95, given.haze == null ? 72 : Number(given.haze))) / 100);
      var center = H * Math.max(35, Math.min(65, given.height == null ? 50 : Number(given.height))) / 100;
      var type = String(options.type || "INMUEBLE").toUpperCase(), deal = String(options.deal || "EN VENTA").toUpperCase();
      var scenes = [{ kind: "cover", seconds: COVER_SECONDS, haze: haze, logo: logo, frame: given.frame || null, design: design, type: type, deal: deal, details: options.details || "", layout: coverLayout(measure, type, deal, center) }];
      var photos = options.photos.map(function (photo, index) { return { kind: "photo", index: index, seconds: options.seconds, layer: photoLayer(photo, options.fill) }; });
      var clip = [];
      if (options.clip) {
        var small = document.createElement("canvas"); small.width = 54; small.height = 96;
        // Recorte: solo el tramo elegido (desde clipStart hasta clipEnd, en segundos del video original).
        var from = Math.max(0, Math.min(options.clip.duration, Number(options.clipStart) || 0));
        var to = Math.max(from, Math.min(options.clip.duration, Number(options.clipEnd) || options.clip.duration));
        clip.push({ kind: "clip", seconds: Math.max(1.5, to - from), offset: from, video: options.clip, fill: options.fill, small: small });
      }
      scenes = scenes.concat(options.clipFirst === false ? photos.concat(clip) : clip.concat(photos));
      var closing = null;
      if (options.closingImage) { closing = surface(); var rect = coverRect(options.closingImage, W, H); closing.getContext("2d").drawImage(options.closingImage, rect.x, rect.y, rect.w, rect.h); }
      scenes.push({ kind: "closing", seconds: CLOSING_SECONDS, image: closing, haze: haze, logo: logo, design: design, contact: options.contact });
      var start = 0, transitions = transitionsFor(options.style);
      scenes.forEach(function (scene, index) {
        scene.start = start; start += scene.seconds - TRANSITION;
        // El cierre siempre entra con un fundido, como en la app de piezas.
        scene.transition = index === scenes.length - 1 ? "fade" : transitions[(index - 1 + transitions.length) % transitions.length];
      });
      var total = scenes[scenes.length - 1].start + CLOSING_SECONDS, bufferA = surface(), bufferB = surface();
      var clipScene = scenes.find(function (scene) { return scene.kind === "clip"; });
      return {
        total: total,
        // Dónde queda el video del recorrido: start/end en segundos del video final y visible, el primer instante ya sin transición.
        clip: clipScene ? { start: clipScene.start, end: clipScene.start + clipScene.seconds, visible: clipScene.start + TRANSITION } : null,
        sync: function (t, playing) {
          scenes.forEach(function (scene) {
            if (scene.kind !== "clip") return;
            var video = scene.video, local = t - scene.start;
            if (local < 0 || local >= scene.seconds) { if (!video.paused) video.pause(); return; }
            local = Math.min(local + scene.offset, Math.max(0, video.duration - 0.05));
            if (playing) {
              if (video.paused) { video.currentTime = local; video.play().catch(function () {}); }
              else if (Math.abs(video.currentTime - local) > 0.3) video.currentTime = local;
            } else {
              if (!video.paused) video.pause();
              if (Math.abs(video.currentTime - local) > 0.04) video.currentTime = local;
            }
          });
        },
        stop: function () { scenes.forEach(function (scene) { if (scene.kind === "clip" && !scene.video.paused) scene.video.pause(); }); },
        draw: function (ctx, t) {
          t = Math.max(0, Math.min(total - 0.001, t));
          var index = 0;
          while (index + 1 < scenes.length && scenes[index + 1].start <= t) index++;
          var scene = scenes[index], previous = scenes[index - 1];
          if (previous && t < scene.start + TRANSITION) {
            drawScene(bufferA.getContext("2d"), previous, t - previous.start);
            drawScene(bufferB.getContext("2d"), scene, t - scene.start);
            ctx.fillStyle = "#fff"; ctx.fillRect(0, 0, W, H);
            composite(ctx, bufferA, bufferB, scene.transition, (t - scene.start) / TRANSITION);
          } else drawScene(ctx, scene, t - scene.start);
        },
      };
    });
  }
  function duration(photos, seconds, clip) { var parts = photos + (clip ? 1 : 0); return COVER_SECONDS + photos * seconds + (clip || 0) + CLOSING_SECONDS - (parts + 1) * TRANSITION; }

  window.SCMPropertyVideoScenes = { WIDTH: W, HEIGHT: H, build: build, duration: duration, loadImage: loadImage, styles: Object.keys(STYLES) };
})();
