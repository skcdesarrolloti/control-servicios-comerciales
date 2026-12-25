# Rutas de avisos en el mapa (fases 20 y 21)

En prueba con una persona: Configuración › Seguimiento y calidad › Activación › **Rutas en el mapa**. En prueba solo esa persona las ve y las cambia, pero **lo que cambie vale para todo el equipo**.

## Dónde está

Herramientas › Inteligencia inmobiliaria › Mapa de cobertura:

- **Analizar por › Rutas de avisos** (o `?tab=mapa_barrios&analizar=rutas`): cada barrio toma el color de su ruta, con su número. En gris, los que no tienen.
- **Ruta**: filtro que también sirve con los demás modos del mapa.
- **Editar rutas** (permiso `rutas_editar`, en Permisos › Herramientas): el editor.

## El editor

1. Se elige una ruta y se tocan los barrios. Los cambios quedan con borde oscuro y sin guardar.
2. **Revisar y guardar** dice cuántos inmuebles y avisos se mueven y cómo quedan las rutas. Pide el motivo.
3. **Historial** muestra cada guardado y lo deshace completo. Si algo de ese guardado cambió después, no lo deshace a medias: dice qué cambió.

Pestañas:

- **Sin ruta**: los barrios pendientes, con la ruta que propuso gerencia el 23 de diciembre de 2026 (`resources/rutas/propuestas.json`) y la del barrio con ruta más cercano según el catálogo. Ninguna se aplica sola. «Fuera de cobertura» saca de la lista un barrio que no se atiende.
- **Por revisar**: inmuebles publicados que van por otra ruta, barrios repetidos (Líbano y Libano) y ubicaciones equivocadas del catálogo.
- **Rutas**: cuántos barrios y avisos lleva cada una y quién responde por ella.

Los barrios que el mapa oficial no dibuja (Turbaco, Pradera…) salen con un punto. Si un mismo dibujo tiene varios barrios del catálogo, pregunta cuál.

## Qué cambia y qué no

- La ruta del barrio es `wp_jet_cct_barrios.ruta_asignada`; la del inmueble, `wp_jet_cct_inmuebles.ruta` y su ficha web (`postmeta` `ruta`).
- Al cambiar la del barrio pasan los inmuebles que iban por la de antes o no tenían. Los publicados que van por otra solo pasan si se marca la casilla.
- Quitarle la ruta a un barrio no se la quita a sus inmuebles.
- No cambian los avisos y retoques registrados, las tareas, las llamadas ni la fecha de actualización del inmueble.
- Al unir dos barrios, el que sobra sale del catálogo y sus inmuebles toman el nombre y la ruta del otro. No deja si el que sobra está en una zona de transporte.

## Historial

Tabla `wp_scm_route_changes`, se crea sola con el primer cambio y solo se le agregan filas. `tipo`: `inicial` (cómo estaba cada barrio al empezar: antes de esa fecha no se sabe desde cuándo), `ruta`, `responsable`, `ubicacion`, `cobertura` y `union`. `lote` agrupa un guardado y `deshace` dice cuál lote revierte. Los cambios hechos en Configuración › Ubicaciones y los barrios nuevos también quedan (`origen`); desde ahí no se mueven los inmuebles.

## Cómo va cada ruta (fase 21)

Debajo del mapa, en el mismo modo (`commercial-routes-compare.js`). La ve quien ve las rutas; no hace falta el permiso de editarlas.

- **Avisos**: al día, por vencer, vencidos, sin colocar (y cuántos atrasados), qué parte no se ha vencido y cuántos retoques salen al mes según el plazo de cada uno.
- **Precios**: valor por m² y canon de lo publicado y de lo arrendado, y venta por m². Es el mismo promedio del resumen del mapa (sin atípicos). Con menos de 5 inmuebles dice «Muy pocos» y no pinta.
- **Inmuebles**: por negocio, tipo o destinación.
- **Demanda**: búsquedas de Reportes (`reportes/demanda/territorio`), solo si la persona tiene el mapa de demanda. Se reparten las que piden un solo barrio del mapa. De enero a marzo abre en el año anterior.

**Pintar el mapa por** está en el panel, junto al mapa: hasta cinco colores con igual número de rutas; dos rutas con la misma cifra llevan el mismo. El filtro **Destinación** es nuevo y sirve en todos los modos de inmuebles.

Son dos rutas distintas:

- Los inmuebles, los precios y la demanda van por la ruta del **barrio** (`ruta_asignada`).
- Los avisos van por la ruta del **inmueble** (`ruta`), que es la que se recorre. Así suman lo mismo que Avisos en fachada.

Los plazos y el estado de cada aviso salen de `src/Commercial/Signs/SignState.php`, la misma regla de Avisos en fachada. Un aviso puesto sin fecha dice «Sin fecha»: no se cuenta como al día.

Datos de prueba: `db-local/seed-avisos.cjs`; recorrido: `db-local/capturador/fase21.cjs`.

## Por decidir

Quién valida las rutas y si cada una tendrá un responsable fijo (falta la respuesta de gerencia).
