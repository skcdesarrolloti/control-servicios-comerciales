# Rutas de avisos en el mapa (fase 20)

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

## Por decidir

Quién valida las rutas y si cada una tendrá un responsable fijo (falta la respuesta de gerencia).
