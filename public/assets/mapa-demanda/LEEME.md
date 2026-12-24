# Mapa de demanda: componente

Búsquedas únicas por barrio, en 2D y 3D. Dos archivos sin dependencias del panel comercial: `mapa-demanda.js` y `mapa-demanda.css`.
Lo usan igual el Mapa de cobertura del panel comercial y quien lo copie. Versión 1.0.0, 24-dic-2026.

Solo muestra cifras, filtros y explicaciones. No propone estrategias, no crea tareas y no guarda nada.

## Cómo se monta

```html
<link rel="stylesheet" href="mapa-demanda.css">
<div id="mapa-demanda"></div>
<script src="mapa-demanda.js"></script>
<script>
  var mapa = SKCMapaDemanda.montar(document.getElementById("mapa-demanda"), {
    // Su servidor pide reportes/demanda/territorio con el token y devuelve el JSON tal cual.
    leer: function (f) { return fetch("/finanzas/mercados/demanda-territorio?" + new URLSearchParams({ line: f.linea, year: f.anio, month: f.mes, month_to: f.mes_hasta, tipo: f.tipo })).then(function (r) { if (!r.ok) throw new Error("Consulta pendiente"); return r.json(); }); },
    geometria: "/finanzas/mercados/barrios-poligonos",
    filtros: { line: "arriendo", year: 2026, month: 0, month_to: 11, geoRange: "all" },
    alCambiar: function (f) { /* guardar los filtros en la dirección */ }
  });
</script>
```

| Opción | Para qué |
| --- | --- |
| `leer(filtros)` | Obligatoria. Devuelve una promesa con la respuesta de `reportes/demanda/territorio` |
| `geometria` | Obligatoria. Dirección, objeto o función con el GeoJSON de `barrios/poligonos` (`id_poligono`) o el del panel (`codigo`) |
| `filtros` | Con los nombres del enlace (`line`, `year`, `month`, `month_to`, `geoRange`) o los propios (`linea`, `anio`, `mes`, `mes_hasta`, `rango`, `tipo`). Lo que no sirva se cambia por el valor de entrada |
| `anios` | Años que se pueden elegir |
| `alCambiar(filtros)` | Avisa cada cambio de filtro o de rango |
| `alResolver(zona, recargar)` | Si se da, cada zona pendiente muestra «Decir dónde queda». El panel lo usa; en otro lado puede faltar |
| `maplibre`, `estilo`, `atribucion` | Para servir la librería y el mapa base desde otro lugar |

Devuelve `actualizar(filtros)`, `filtros()`, `datos()`, `territorios()`, `ajustar()` (al volver a mostrarlo) y `quitar()`.

## Datos

- **Cifras:** `GET reportes/demanda/territorio` (`tema`, `year`, `month_from`, `month_to`, `tipo`, `rol`, `id_empleado`). Usa `base`, `bandas`, `territorios`, `pendientes`, `alternativas`, `tipos`, `capa`, `corte`, `generado` y `oferta_corte`. El componente no vuelve a calcularlas.
- **Polígonos:** `GET barrios/poligonos`, capa MIDAS 2025. El cruce es por `id_poligono`, nunca por nombre. Un barrio con varias partes es uno solo.
- **Rangos:** `unmatched`, `lt1`, `1to3`, `gte3` y `all`. Cambiar de rango o de 2D a 3D no pide datos ni cambia los totales.

## Seguridad

- El token de Reportes va solo de servidor a servidor. Nunca en el navegador ni en la dirección.
- Su servidor revisa la sesión y el permiso en cada consulta. Para un consultor/a pida `rol=consultor` e `id_empleado`.
- Sin sesión responda 401 y sin permiso 403: el componente muestra el mensaje del error y deja la pantalla como estaba.
- No use un marco (`iframe`) del panel ni comparta sus cookies.

## Librerías, licencias y atribuciones

| Qué | Licencia | Atribución |
| --- | --- | --- |
| MapLibre GL JS 4.7.1, desde unpkg.com | BSD de 3 cláusulas | No la pide en pantalla |
| Mapa base OpenFreeMap (estilo Positron), sin llave | Datos de OpenStreetMap: ODbL | «OpenFreeMap © OpenMapTiles, datos de OpenStreetMap». La pone el mapa: no quitarla |
| Territorios 2025 | MIDAS, Alcaldía de Cartagena (Secretaría de Planeación) | «Barrios: MIDAS, Alcaldía de Cartagena» |

Si la página tiene política de seguridad de contenido (CSP), permita `unpkg.com` en `script-src` y `style-src`, `tiles.openfreemap.org` en `connect-src` e `img-src`, y `blob:` en `worker-src`. O sirva los archivos usted con `maplibre` y `estilo`.

## Estilos

Todo va bajo `.smd`. Los colores se cambian con variables: `--smd-texto`, `--smd-suave`, `--smd-fondo`, `--smd-fondo2`, `--smd-linea`, `--smd-fuerte`, `--smd-acento` y `--smd-radio`.
