# Respuesta a Gestión Financiera: qué API usar

Reportes gerenciales **1.29.0**, en producción desde el 23 de diciembre de 2026. Responde los documentos 2.1 a 2.4, 1.1, 7A y el informe al propietario.

- **Base:** `https://sucasainmobiliaria.com.co/reportesgerenciales/index.php?route=…`
- **Acceso:** el mismo token que Gestión Financiera ya usa (`X-Reportes-Token`), con `rol=gerencia`.
- **Documentación viva:** `route=api/docs`. Versión: `route=api/version`.

## 1. Lo que hay que hacer en Gestión Financiera

1. Agregar a `ReportesApi::RUTAS` (y a `USOS`) las rutas que se vayan a consumir. Todas son `GET`:

| Ruta | Para qué | Pedido |
| --- | --- | --- |
| `reportes/tickets/control-cierres` | Cierres con motivo, postergaciones con fecha válida y pérdidas sin causa | 2.3A |
| `barrios/poligonos` | Mapa oficial de Cartagena en GeoJSON | 2.4A.1 |
| `reportes/negocios/cerrados` | Valor contratado por m² | 2.4B.1 |
| `reportes/oferta/promocion` | Renovaciones, retiros y respuestas de los propietarios | Promoción |
| `reportes/demanda/caracterizacion` | Qué piden los clientes, por mes | 2.1 |
| `reportes/demanda/oferta` | Si había oferta y si se atendió a tiempo, por mes | 2.2 |
| `reportes/mercadeo/origenes`, `reportes/mercadeo/medios` | De dónde llega cada cliente y el catálogo de medios | 1.1 y 2.2 |
| `reportes/tickets/motivos` | Motivos de cierre con su código, y el catálogo de códigos | 2.3 |
| `presupuestos/metas-aprobadas` | Metas aprobadas, con versiones | 1.1 |

2. Avisar cuáles quedaron en uso, para anotarlas también en Reportes y que ningún cambio las dañe.
3. Pulsar **Actualizar informes y consultores**: las cuatro cifras del informe ya llegan y `OwnerReport.php` las lee sin cambios.

## 2. Respuesta por documento

| Pedido | Estado | Dónde |
| --- | --- | --- |
| Informe al propietario: interesados, toques, cotizaciones y visitas | **Disponible** | `reportes/oferta/cobertura` con `incluir_inmuebles=1`, en `inmuebles[].promocion` |
| 2.1 Requisitos del cliente | **Disponible** | `reportes/tickets/conversion/detalle`, en `filas[].demanda`. Faltan el municipio de cada barrio, la fecha de cada consulta y cómo estaba la ficha del inmueble ese día |
| 2.2 Cliente anónimo y primer contacto | **Disponible** | En el mismo detalle: `id_cliente_anonimo` y `medio_primer_contacto` |
| 2.2.2 Mapa único de demanda y conciliación territorial | **Disponible desde la 1.35.0** | `reportes/demanda/territorio`, `incluir_ubicacion=1` en el detalle y el componente de `public/assets/mapa-demanda/` del panel. Ver `docs/mapa-de-demanda.md` |
| 2.1 Ficha y calificación (tope ampliado, para qué compra, sector, prioridad, qué falta y necesidad única) | **Disponible desde la 1.34.0** | En el mismo detalle (`calificacion`, `id_necesidad`, `operacion`, `demanda.atributos`) y en `reportes/demanda/caracterizacion`. Ver `docs/demanda-ficha-cliente.md` de Reportes |
| 2.2 Llamadas de cada tarea, comisionistas y contactos con dos búsquedas | **Disponible desde la 1.32.0** | En el mismo detalle: `incluir_llamadas=1` (solo gerencia) y `recurrentes=1`. Ver `docs/llamadas-vinculadas.md` de Reportes |
| 2.2 Oferta al solicitar | **Disponible** | En el mismo detalle: `oferta_al_solicitar` |
| 2.3 Resultado de la búsqueda y código de la causa | **Disponible** | En el mismo detalle: `resultado_busqueda` y `cierre.codigo_principal`, con los códigos de `MarketUnmet::CAUSES`. `MarketUnmet` los lee sin cambios |
| 2.3A.1 Eventos únicos | **Disponible** | `reportes/tickets/control-cierres`, en `eventos[]` |
| 2.3A.2 Pérdidas sin causa sustentada | **Disponible** | La misma ruta, en `lineas[].total.perdidas` y `desenlaces[]` |
| 2.4A.1 Geometría | **Disponible** | `barrios/poligonos` |
| 2.4B.1 Valor contratado por m² | **Disponible** | `reportes/negocios/cerrados` |
| Campañas y origen de negocios (decisión 1 de gerencia) | **Disponible desde la 1.36.0** | `reportes/mercadeo/campanas`. Ver `docs/campanas-y-atribucion.md` |
| 2.4A.2 y 2.4B.2 Pilotos | **Se pueden medir** | Con la misma ruta, cuando haya campañas y gasto registrados en el panel |
| 1.1 Oportunidades, cupos y metas | **Disponible** | `reportes/mercadeo/oportunidades`, `reportes/portales/cupos`, `presupuestos/metas-aprobadas` |
| 7A.1 Resultados de portales por operación | **Disponible** | `reportes/portales/resultados&tema=Arriendo` (o `Venta`) y `por_operacion` |
| 7A.2 Estado de carga por portal y mes | **Disponible** | La misma ruta, en `portales[].carga` |
| 7A.3 Filtrar anuncios por operación | **Disponible** | `reportes/portales/anuncios&operacion=arriendo` (`venta` o `sin_identificar`) y `totales` |

## 3. Las tres rutas nuevas

### `reportes/tickets/control-cierres` (2.3A)

`linea` (`arriendo` o `venta`; sin ella, las dos), `year`, `month_from`, `month_to`, `id_empleado`. `incluir_eventos=0` da solo el resumen y `ejemplos=1`, un caso anónimo de cada tipo.

- `lineas[].total` y `por_mes[]`: `cierres`, `postergaciones` y `perdidas`, cada uno con su `estado`: `con_datos`, `sin_base` o `pendiente`. Con los dos últimos el porcentaje es `null`; no lo convierta en cero.
- `fiable_desde` dice desde cuándo existe cada dato. En arriendo, los eventos se guardan desde el 21 de diciembre.
- En venta, la fecha de retoma y la causa saldrán `pendiente` hasta que el formulario nuevo se active para todo el equipo.
- `codigo_principal` usa los códigos del panel (M00 a M26). Sus nombres están en `catalogo.motivos` de `reportes/tickets/motivos`.

### `barrios/poligonos` (2.4A.1)

GeoJSON en WGS84, longitud y latitud, con los 205 territorios oficiales de la Alcaldía (MIDAS, 2025). `geometria=0` da solo la correspondencia.

- `features[].properties.barrio_ids` son los identificadores de `barrios/listar&detalle=1`.
- `sin_poligono[]` trae los 38 nombres del directorio que no están en el mapa y por qué. `aproximados[]`, los que no sirven para conteos exactos.

### `reportes/negocios/cerrados` (2.4B.1)

`linea`, `tipo`, `year`, `month_from`, `month_to`, `id_empleado`. `incluir_negocios=0` da solo los resúmenes y `ejemplos=1`, un negocio anónimo por línea.

- Una fila por contrato entregado o venta. `canon_mensual` va sin administración; `administracion` y `precio_venta`, aparte.
- El canon es el pactado (hoja de cierre) y el área, la del mandato firmado. No use el canon de hoy del contrato: cambia con cada incremento anual.
- `id_poligono` une cada negocio con el mapa.
- **Para comprobar la lectura:** 2026 trae 156 contratos entregados, los 156 con valor por m², y una mediana de $20.615 (corte del 23 de diciembre). La única venta registrada no tiene área comprobable.
- Desde la 1.31.0, cada negocio trae `atribucion`, `datos_faltantes`, `id_cierre` y, en ventas, `confirmada`. `ventas_por_conciliar` trae las que dicen Vendido sin una venta nuestra registrada: no suman en ningún total.
- `id_negocio` es la clave común con `ejecucion/mensual` (`tipo=Numero de negocios`) y con `resultado_busqueda` del detalle, que ahora trae también `fecha_ejecucion`. Para acreditar una venta en un corte, use esa fecha y no el estado de la tarea.

### `reportes/mercadeo/campanas` (decisión 1, desde la 1.36.0)

`year`, `month_from`, `month_to`, `linea`, `publico`, `medio`, `campana`. Solo `rol=gerencia`; los demás reciben 403. Solo agregados.

- `totales`, `campanas[]`, `grupos[]`, `medios[]`, `cohortes[]`, `gasto` y `cobertura`. Los `grupos` suman las oportunidades; los de `por_publico` no se suman, porque un negocio puede tener propietario y comprador.
- `indicadores.*` trae `valor` y `motivo`. `valor: null` es que falta la base: no lo muestre como cero.
- `por_mes_origen` y `por_mes_cierre` son dos cuentas distintas. No las sume.
- `gasto.asignado + ocioso + pendiente + compartido = total`.
- Empieza el 24 de diciembre de 2026: antes no se registraban campañas y todo sale por medio.
- Ejemplo: `{"campana":"CMP-0001","tipo":"pagada","oportunidades":14,"calificadas":12,"cierres":2,"gasto":{"asignado":600000},"indicadores":{"costo_por_calificada":{"valor":50000,"motivo":null},"costo_por_cierre":{"valor":300000,"motivo":null},"rentabilidad":{"valor":null,"motivo":"Falta el ingreso neto de SKC por negocio"}}}`

**Cambió la calificación** (decisión 5): `calificacion.version_reglas` es 2 en el detalle y en la caracterización, y `calificada_en` dice cuándo quedó calificada por primera vez. En propietarios, `criterio` pasó de `propuesto_v1` a `gerencia_v2` y exige contacto, responsable y próximo paso con fecha: el número de calificadas baja. La autorización del propietario no se registra en la tarea y no se exige.

## 4. Diferencias con lo que pedían los documentos

1. **Al propietario solo le escribe el panel comercial.** Gestión Financiera puede preparar y guardar su PDF, pero no debe enviarlo: el propietario recibiría dos mensajes por lo mismo. Las respuestas se leen en `inmuebles[].promocion.aviso_al_propietario` y en `reportes/oferta/promocion`. Desde la 1.30.0 también salen ahí la aprobación (`informe_aprobacion`) y la revisión de los 15 días (`informe_revision`).
2. **Actualizar las fotos o el video sí renueva el plazo del inmueble.** Los documentos pedían que no; la inmobiliaria lo confirmó el 23 de diciembre.
3. **`toques` casi siempre saldrá en `null`** donde hubo interés, hasta que el equipo use **Registrar gestión** en las tareas. `null` es «no se puede asegurar», no cero.
4. **Visualizaciones por portal:** los portales no las entregan solos. Hay que descargarlas y cargarlas en el panel de portales.

## 5. Decisiones que se necesitan

1. ¿Quién crea las campañas y registra sus facturas en el panel? Ya se puede: Promoción › Campañas y resultados.
2. ¿Está bien que un reintento sin hablar con el cliente sea máximo de 5 días hábiles? Las tres clases de retoma ya salen separadas (`por_clase`), como pidió gerencia.
3. ¿Quién confirma las ventas en Inmuebles › Ventas por revisar? Ahí están la tarea 5840 (lote 64395) y la venta de agosto, que solo necesita su soporte.
4. ¿Quién de Mercadeo aprueba los informes a propietarios y hace la revisión de los 15 días? El panel ya pide la aprobación de cada versión antes de enviar.
5. ¿Cuál es la meta de oportunidades calificadas y de dónde sale el ingreso neto de SKC por negocio? Sin eso no hay eficacia ni rentabilidad.
6. ¿Se mantiene el recordatorio al propietario que no responde en 3 días? Lleva el mismo informe ya aprobado.
7. ¿Quién comprueba si alguien es comisionista? El permiso ya existe y no bloquea a nadie. Los convenios con alcance por inmueble y las restricciones por incidentes no se construyeron: falta definir quién decide, con qué evidencia y cuándo vencen.
8. ¿Todo consultor/a debe ver el teléfono del propietario y dónde están las llaves en la ficha interna? Hoy los ve quien puede abrir la ficha.
9. Aprobar las metas de 2027 y dar el valor del contrato de Ciencuadras.
