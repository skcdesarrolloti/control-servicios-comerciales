# Mapa de demanda (fase 18, en prueba desde el 2026-12-24)

Responde «SKC · 2.2.2 Un solo mapa de cobertura y demanda» y «Conciliación territorial de la demanda».

Herramientas › Inteligencia inmobiliaria › Mapa de cobertura › **Analizar por › Demanda · búsquedas únicas**. Muestra en qué barrios
buscan los clientes, en 2D y 3D. Los demás modos siguen igual. Lo ven quienes tienen el Mapa de cobertura, según
Activación › **Mapa de demanda**; quien no ve las tareas de todo el equipo, solo ve sus clientes.

## Una sola cuenta

Las cifras las calcula Reportes en `reportes/demanda/territorio`. El panel las muestra y Gestión Financiera puede leer las mismas.

- Cada búsqueda cuenta una vez: un traslado o varias tareas no la repiten.
- El barrio sale de lo que **dijo el cliente**; si no lo dijo, de lo que nombra **el texto** de la tarea; si tampoco, del **anuncio** por el que preguntó. Los dos últimos son pistas.
- Búsquedas = con una zona + con alternativas + sin zona. Las alternativas van aparte.
- El porcentaje es sobre las de una zona, **también las que no se pueden dibujar**. Los rangos se calculan sin redondear: 1 de 100 ya no es «menos del 1 %».
- «Inmuebles publicados hoy» es la oferta actual. No se resta de las búsquedas.

## Zonas que no están en el mapa

| Estado | Qué pasa |
| --- | --- |
| Coincidencia exacta o nombre equivalente | Se ubica: Bosque es El Bosque, Juan 23 es Juan XXIII |
| Observada | El nombre no está, pero las coordenadas del anuncio caen en un solo barrio, a más de 20 m del borde |
| Zona amplia | «Zona norte»: no se asigna. Si hay coordenadas, se dice en qué barrio está el anuncio |
| Otro municipio | Turbaco (13836): fuera de la capa de Cartagena |
| Ambigua | Sus anuncios caen en barrios distintos |
| Sector por revisar | Pradera, Villa Grande, Contadora…: falta que alguien lo diga |

**Decir dónde queda** (permiso `zonas_homologar`): un barrio del mapa, otro municipio, zona amplia o sin polígono, con su fuente y su
motivo. Vale para todas las búsquedas con ese nombre, también en Reportes, en Gestión Financiera (llega por `barrios/poligonos` como
`aprobada`) y en el mapa de inmuebles. No cambia tareas ni preferencias. **Zonas revisadas** muestra el historial y permite revertir.

## El enlace de Gestión Financiera

`?tab=mapa_barrios&line=arriendo|venta&year=2026&month=0&month_to=11&geoRange=unmatched|lt1|1to3|gte3|all`. Con `geoRange` abre en
Demanda y en ese corte. `month=0` es todo el año hasta `month_to`. Un valor que no sirve se cambia por el de entrada.

## Para llevarlo a Gestión Financiera

La carpeta `public/assets/mapa-demanda/` tiene el componente (dos archivos, sin nada del panel) y `LEEME.md` con el contrato de datos,
las licencias, la seguridad y un ejemplo. Su equipo lo monta: no se modificó Gestión Financiera.

## Qué pidió y qué falta

| Pedido | Estado |
| --- | --- |
| Modo «Demanda · búsquedas únicas», rangos, 2D y 3D, ficha por barrio | Hecho |
| Fuente única, identificadores del territorio y estado por zona | Hecho: `territorio` y `incluir_ubicacion=1` en el detalle |
| Equivalencias revisables con responsable, fecha, fuente y reversión | Hecho |
| Filtros por operación, período y tipo; permisos en el servidor | Hecho |
| Manga: 48 de 74 y solo Venta sin datos de arriendo | Hecho en la fase 13 |
| Modo de contraste entre demanda y cobertura | Después de validar los cortes, como pide el documento |
| Comparar precios por barrio | No va en este mapa. Está en Reportes › Valor contratado por m² y en Precios atípicos |
| Municipios vecinos con polígono | No hay capa: quedan como otro municipio |
| Montarlo en Gestión Financiera y retirar el acceso temporal | Del equipo de Gestión Financiera |

Código: `DemandMap`, `ZoneEquivalences` (`src/Commercial/Tools/`), `CommercialPropertyMapView`, `commercial-demand-map.js`. Acciones
`commercial_demand_map`, `commercial_zone_save` y `commercial_zone_history`. Tabla `wp_scm_zone_equivalences`: se crea sola.