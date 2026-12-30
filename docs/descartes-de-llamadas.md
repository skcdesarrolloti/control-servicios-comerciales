# Descartes de llamadas

Una llamada de arriendo o venta marcada **No merece tarea** pide el motivo y con qué se sabe. Está **en prueba**: Configuración › Seguimiento y calidad › Activación › *Descartes de llamadas*.

## Cómo queda cada llamada

| Estado | Cuándo |
|---|---|
| Con tarea | Tiene su tarea o quedó con la de la misma solicitud. |
| Pendiente | Falta el motivo, el soporte o la aprobación, o el motivo no cierra la búsqueda. |
| Descarte validado | Motivo que cierra, su soporte y la aprobación si hace falta. |
| Sin causa registrada | Se marcó antes de que existiera el módulo. No se le pone un motivo. |

Si falta algo, la llamada **se guarda igual**: queda pendiente y dice qué falta.

## Motivos

Están en `resources/llamadas/descartes.json`, con su versión, área, plazo y acción. Copia igual en Reportes: `backend/descartes_catalogo.json`.

- **C01 a C08 cierran.** Cada uno pide su soporte: la llamada original, el resultado del dato, el número de recepción…
- **A01 a A05 (arriendo) y V01 a V05 (venta) no cierran.** Dicen qué impidió atenderla y la búsqueda sigue abierta.
- **C01 duplicado:** misma persona (celular o correo), misma operación y misma necesidad (mismo inmueble, o mismo tipo y barrio). Si la original tiene una tarea abierta, la llamada queda con esa tarea.
- **C06 no ser contactado:** el bloqueo queda puesto al guardar en *Bajas y pausas*, con el alcance que pidió. Si solo rechaza la publicidad, la búsqueda sigue abierta.
- **C07 sin respuesta:** tres intentos después de la llamada, en dos días hábiles o más y en horarios distintos (mañana, tarde, después de las 5). Un canal bloqueado no cuenta.
- **C07, C08 y cualquier descarte con visita pedida** los aprueba otra persona, con el permiso *Descartes: aprobar*. Nunca quien lo registró ni el responsable de la llamada.

## Dónde se maneja

- En **Llamadas**, el filtro *Descartes*: pendientes, por aprobar, pidieron visita, corrección vencida, validados y sin causa.
- **Ver descarte** muestra el estado, quién sigue y para cuándo, y el historial. Ahí se aprueba, se devuelve, se marca la corrección como hecha y se reabre.
- Reabrir deja la misma llamada con su fecha y su medio: no crea otra solicitud.

## Qué se guarda

`wp_scm_call_discards`: una fila por cada cambio, con todo el estado; vale la última. Guarda quién decidió, quién aprobó, el estado anterior y la razón. Nada se borra.

No envía mensajes ni avisos. No hay importación masiva de llamadas en el panel: el único camino es el formulario y su API, que validan lo mismo.

## Para comprobarlo

`tests/Unit/CallDiscardsTest.php` tiene los seis casos que pidió Gerencia. En el navegador: `node tools/check-call-discards.cjs` con `php -S 127.0.0.1:8774 -t .`.

## Reportes

`llamadas/estadisticas` trae `control_descartes` y `reportes/llamadas/descartes` el detalle por ID. Reportes lee la tabla (`backend/DescartesLlamadas.php`): una columna, un estado o un motivo nuevo va en los dos.
