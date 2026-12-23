/*
 * Genera public/assets/data/cartagena-barrios.geojson (Inteligencia inmobiliaria › Mapa de cobertura) desde MIDAS, el
 * Mapa Interactivo Digital de Asuntos del Suelo de la Alcaldía de Cartagena (https://midas.cartagena.gov.co):
 *
 *  - Territorios oficiales 2025 de la Secretaría de Planeación (WFS map=division_politica): barrios, centros poblados y
 *    desarrollos urbanísticos (Serena del Mar, Barcelona de Indias, Karibana…). No se superponen.
 *  - Censo Nacional de Población y Vivienda DANE 2018 por manzana (WFS map=dane, capa Dane_Manzanas_Censo_2018):
 *    tvivienda (total de viviendas), tp16_hog (hogares) y tp27_perso (personas), sumados en el territorio que contiene
 *    el centro de cada manzana. Es el mismo «Total viviendas (DANE 2018)» de la infografía por barrio de MIDAS
 *    (Pie de la Popa = 2.085).
 *
 * Uso: node tools/build-cartagena-territorios.cjs   (descarga todo; tarda alrededor de un minuto)
 * Al regenerarlo, copiarlo a reportes/backend/barrios_poligonos.geojson y subir BarriosMapa::VERSION_MAPA.
 * Cada territorio queda con: codigo, nombre, tipo, localidad, ucg, viviendas, hogares, personas.
 */
const fs = require("node:fs");
const path = require("node:path");

const WFS = "https://midas.cartagena.gov.co:2053/cgi-bin/mapserv.exe";
const OUT = path.join(__dirname, "..", "public", "assets", "data", "cartagena-barrios.geojson");
const LAYERS = [
  ["division_politica", "Division_Politica_Territorios_Barrios", "Barrio", "b"],
  ["division_politica", "Division_Politica_Territorios_Centros_Poblados", "Centro poblado", "cp"],
  ["division_politica", "Division_Politica_Territorios_Desarrollos_Urbanisticos", "Desarrollo urbanístico", "du"],
];
const LOCALIDADES = {
  "historica y del caribe norte": "Localidad Histórica y del Caribe Norte",
  "de la virgen y turistica": "Localidad de la Virgen y Turística",
  "industrial y de la bahia": "Localidad Industrial y de la Bahía",
};
const SMALL = new Set(["de", "del", "la", "las", "los", "el", "y", "e"]);
const ROMAN = /^(i|ii|iii|iv|v|vi|vii|viii|ix|x|xi|xii|xiii|xxiii)$/;

function fold(text) {
  return String(text || "").normalize("NFD").replace(/[̀-ͯ]/g, "").toLowerCase().trim();
}

/** «PIE DE LA POPA» → «Pie de la Popa»; respeta números romanos y siglas entre paréntesis. */
function title(text) {
  return String(text || "").toLowerCase().split(/(\s+|-|\()/).map(function (word, index) {
    if (!word.trim() || word === "-" || word === "(") return word;
    if (ROMAN.test(word)) return word.toUpperCase();
    if (index > 0 && SMALL.has(word)) return word;
    return word.charAt(0).toUpperCase() + word.slice(1);
  }).join("").replace(/\(com (\d+)\)/i, "(Comuna $1)");
}

async function getFeatures(map, layer, properties) {
  const url = WFS + "?map=" + map + "&SERVICE=WFS&VERSION=1.0.0&REQUEST=GetFeature&TYPENAME=" + layer + (properties ? "&PROPERTYNAME=" + properties : "");
  const response = await fetch(url);
  if (!response.ok) throw new Error(layer + ": HTTP " + response.status);
  const xml = await response.text();
  if (xml.includes("ServiceException")) throw new Error(layer + ": " + xml.replace(/\s+/g, " ").slice(0, 300));
  return xml.split("<gml:featureMember>").slice(1);
}

function field(xml, key) {
  const match = xml.match(new RegExp("<ms:" + key + ">([^<]*)</ms:" + key + ">"));
  return match ? match[1].trim() : "";
}

function polygons(xml) {
  const ring = function (text) {
    return text.trim().split(/\s+/).map(function (pair) {
      const [x, y] = pair.split(",").map(Number);
      return [Math.round(x * 1e5) / 1e5, Math.round(y * 1e5) / 1e5];
    });
  };
  const out = [];
  xml.split("<gml:Polygon").slice(1).forEach(function (part) {
    const outer = part.match(/<gml:outerBoundaryIs>[\s\S]*?<gml:coordinates>([^<]*)<\/gml:coordinates>/);
    if (!outer) return;
    const rings = [ring(outer[1])];
    for (const inner of part.matchAll(/<gml:innerBoundaryIs>[\s\S]*?<gml:coordinates>([^<]*)<\/gml:coordinates>/g)) rings.push(ring(inner[1]));
    out.push(rings);
  });
  return out;
}

/** Douglas-Peucker: quita puntos que se desvían menos de ~2 m, para que el archivo pese poco en el navegador. */
const TOLERANCE = 0.00002;
function simplify(ring) {
  if (ring.length <= 8) return ring;
  const keep = new Array(ring.length).fill(false);
  // El anillo cierra en su primer punto: se parte primero en el punto más lejano a él.
  let far = 1, best = -1;
  for (let i = 1; i < ring.length - 1; i++) { const d = Math.hypot(ring[i][0] - ring[0][0], ring[i][1] - ring[0][1]); if (d > best) { best = d; far = i; } }
  keep[0] = keep[far] = keep[ring.length - 1] = true;
  const stack = [[0, far], [far, ring.length - 1]];
  while (stack.length) {
    const [first, last] = stack.pop();
    const [x1, y1] = ring[first], [x2, y2] = ring[last];
    const dx = x2 - x1, dy = y2 - y1, len = Math.hypot(dx, dy) || 1e-12;
    let max = 0, index = -1;
    for (let i = first + 1; i < last; i++) {
      const d = Math.abs(dy * ring[i][0] - dx * ring[i][1] + x2 * y1 - y2 * x1) / len;
      if (d > max) { max = d; index = i; }
    }
    if (max > TOLERANCE && index > 0) { keep[index] = true; stack.push([first, index], [index, last]); }
  }
  const out = ring.filter(function (_, i) { return keep[i]; });
  return out.length >= 4 ? out : ring;
}

function inRing(x, y, ring) {
  let inside = false;
  for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
    const [xi, yi] = ring[i], [xj, yj] = ring[j];
    if ((yi > y) !== (yj > y) && x < (xj - xi) * (y - yi) / ((yj - yi) || 1e-12) + xi) inside = !inside;
  }
  return inside;
}

(async function () {
  const territories = [];
  for (const [map, layer, tipo, prefix] of LAYERS) {
    const features = await getFeatures(map, layer);
    features.forEach(function (xml) {
      const polys = polygons(xml);
      if (!polys.length) return;
      let box = [Infinity, Infinity, -Infinity, -Infinity];
      polys.forEach(function (polygon) { polygon[0].forEach(function ([x, y]) { box = [Math.min(box[0], x), Math.min(box[1], y), Math.max(box[2], x), Math.max(box[3], y)]; }); });
      territories.push({
        codigo: prefix + field(xml, "gid"),
        nombre: title(field(xml, "nom_territorio")),
        tipo: tipo,
        localidad: LOCALIDADES[fold(field(xml, "localidad"))] || field(xml, "localidad"),
        ucg: field(xml, "cod_ucg"),
        polys: polys, box: box, viviendas: 0, hogares: 0, personas: 0,
      });
    });
    console.log(layer + ": " + features.length);
  }
  const blocks = await getFeatures("dane", "Dane_Manzanas_Censo_2018", "latitud,longitud,tvivienda,tp16_hog,tp27_perso");
  let outside = 0;
  blocks.forEach(function (xml) {
    const x = parseFloat(field(xml, "longitud")), y = parseFloat(field(xml, "latitud"));
    const territory = territories.find(function (t) {
      return x >= t.box[0] && x <= t.box[2] && y >= t.box[1] && y <= t.box[3] && t.polys.some(function (p) {
        return inRing(x, y, p[0]) && !p.slice(1).some(function (hole) { return inRing(x, y, hole); });
      });
    });
    if (!territory) { outside++; return; }
    territory.viviendas += parseFloat(field(xml, "tvivienda")) || 0;
    territory.hogares += parseFloat(field(xml, "tp16_hog")) || 0;
    territory.personas += parseFloat(field(xml, "tp27_perso")) || 0;
  });
  console.log("Manzanas DANE: " + blocks.length + " (" + outside + " fuera de los territorios, zona rural)");
  const geojson = {
    type: "FeatureCollection",
    attribution: "Territorios 2025: MIDAS, Alcaldía de Cartagena (Secretaría de Planeación). Viviendas, hogares y personas: DANE, Censo Nacional de Población y Vivienda 2018, por manzana (como la infografía por barrio de MIDAS).",
    features: territories.map(function (t) {
      return {
        type: "Feature",
        properties: { codigo: t.codigo, nombre: t.nombre, tipo: t.tipo, localidad: t.localidad, ucg: t.ucg, viviendas: Math.round(t.viviendas), hogares: Math.round(t.hogares), personas: Math.round(t.personas) },
        geometry: (function (polys) { return polys.length === 1 ? { type: "Polygon", coordinates: polys[0] } : { type: "MultiPolygon", coordinates: polys }; })(t.polys.map(function (p) { return p.map(simplify); })),
      };
    }),
  };
  fs.writeFileSync(OUT, JSON.stringify(geojson));
  const check = territories.find(function (t) { return t.nombre === "Pie de la Popa"; });
  console.log("Escrito " + OUT + " (" + territories.length + " territorios). Pie de la Popa: " + (check ? Math.round(check.viviendas) : "?") + " viviendas.");
})().catch(function (error) { console.error(error); process.exit(1); });
