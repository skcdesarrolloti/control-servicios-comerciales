// Documentos del estudio (estudio.php?d=): lista y visor en la misma página.
// Los celulares y tablets no muestran un PDF dentro de un iframe (sale una carita triste o lo descargan): el visor dibuja
// cada página con PDF.js (assets/vendor/pdfjs), igual en computador, tablet y celular. Las imágenes se muestran directo.
// Si la vista previa falla, queda el botón para abrir el documento en otra pestaña.
(function () {
  "use strict";
  var visor = document.querySelector("[data-ps-visor]");
  if (!visor) return;
  var MAX_PAGES = 40;
  var pdfjsPromise = null;
  var token = 0;
  var lastWidth = 0;
  var currentLink = null;

  function library() {
    if (!pdfjsPromise) {
      pdfjsPromise = import(visor.getAttribute("data-pdfjs")).then(function (pdfjs) {
        pdfjs.GlobalWorkerOptions.workerSrc = visor.getAttribute("data-pdfjs-worker");
        return pdfjs;
      });
    }
    return pdfjsPromise;
  }

  function openButton(url) {
    var a = document.createElement("a");
    a.className = "ps-visor-open";
    a.href = url;
    a.target = "_blank";
    a.rel = "noopener noreferrer";
    a.textContent = "Abrir documento ↗";
    return a;
  }

  function notice(text, url) {
    var box = document.createElement("div");
    box.className = "ps-visor-msg";
    var p = document.createElement("p");
    p.textContent = text;
    box.appendChild(p);
    if (url) box.appendChild(openButton(url));
    return box;
  }

  function renderPage(pdf, number, my) {
    return pdf.getPage(number).then(function (page) {
      if (my !== token) return;
      var width = Math.max(240, visor.clientWidth - 24);
      var base = page.getViewport({ scale: 1 });
      var ratio = Math.min(window.devicePixelRatio || 1, 2);
      var viewport = page.getViewport({ scale: (width / base.width) * ratio });
      var canvas = document.createElement("canvas");
      canvas.className = "ps-visor-page";
      canvas.width = Math.floor(viewport.width);
      canvas.height = Math.floor(viewport.height);
      canvas.style.width = Math.floor(viewport.width / ratio) + "px";
      canvas.setAttribute("role", "img");
      canvas.setAttribute("aria-label", "Página " + number + " de " + pdf.numPages);
      visor.appendChild(canvas);
      return page.render({ canvasContext: canvas.getContext("2d"), viewport: viewport }).promise;
    });
  }

  function show(link) {
    var url = link.getAttribute("href");
    var kind = link.getAttribute("data-ps-kind") || "other";
    var my = ++token;
    currentLink = link;
    lastWidth = visor.clientWidth;
    visor.scrollTop = 0;
    visor.replaceChildren();
    if (kind === "image") {
      var img = new Image();
      img.className = "ps-visor-img";
      img.alt = (link.querySelector("span") || link).textContent || "Documento";
      img.onerror = function () {
        if (my === token) visor.replaceChildren(notice("No se pudo mostrar la imagen.", url));
      };
      img.src = url;
      visor.appendChild(img);
      return;
    }
    if (kind !== "pdf") {
      // Otros archivos (Word, Excel…): el navegador no los muestra; se ofrece abrirlos.
      visor.appendChild(notice("Este tipo de archivo no tiene vista previa.", url));
      return;
    }
    visor.appendChild(notice("Cargando documento…"));
    library()
      .then(function (pdfjs) {
        return pdfjs.getDocument({ url: url, isEvalSupported: false }).promise;
      })
      .then(function (pdf) {
        if (my !== token) return;
        visor.replaceChildren();
        var pages = Math.min(pdf.numPages, MAX_PAGES);
        var chain = Promise.resolve();
        for (var number = 1; number <= pages; number++) {
          chain = chain.then(renderPage.bind(null, pdf, number, my));
        }
        return chain.then(function () {
          if (my === token && pdf.numPages > pages) {
            visor.appendChild(notice("Se muestran las primeras " + pages + " de " + pdf.numPages + " páginas.", url));
          }
        });
      })
      .catch(function () {
        if (my === token) visor.replaceChildren(notice("No se pudo mostrar la vista previa de este documento.", url));
      });
  }

  document.addEventListener("click", function (event) {
    var link = event.target.closest("a[data-ps-doc]");
    if (!link) return;
    event.preventDefault();
    document.querySelectorAll(".ps-viewer .ps-docs li.is-current").forEach(function (item) {
      item.classList.remove("is-current");
    });
    link.parentElement.classList.add("is-current");
    show(link);
    // En pantallas angostas el visor queda debajo de la lista: se lleva la vista hasta él.
    if (window.matchMedia("(max-width: 760px)").matches) visor.scrollIntoView({ behavior: "smooth", block: "start" });
  });

  // Al girar la tablet o cambiar el ancho, las páginas se vuelven a dibujar al nuevo tamaño.
  var resizeTimer = 0;
  window.addEventListener("resize", function () {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(function () {
      if (currentLink && Math.abs(visor.clientWidth - lastWidth) > 40) show(currentLink);
    }, 300);
  });

  var first = document.querySelector(".ps-docs li.is-current a[data-ps-doc]") || document.querySelector("a[data-ps-doc]");
  if (first) show(first);
})();
