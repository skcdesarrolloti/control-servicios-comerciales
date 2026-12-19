# Llamadas: del registro a la tarea

Actividades comerciales › Llamadas (`CommercialCallsService`, `CommercialCallsView`, `commercial-calls.js`). Cada llamada es una solicitud con su propio **medio** y su **fecha y hora**: así se mide cuántos contactos y cuántas tareas trae cada medio.

## Qué es obligatorio

| Campo | Registrar llamada | Crear tarea |
|---|---|---|
| Celular, nombre, país | Sí | Nombre y celular |
| Correo | Sí | No |
| Fecha, hora, motivo, medio (tarjeta si es Club PPH) | Sí | El medio sale de la llamada |
| Arriendo/venta/captación: tipo de inmueble, destinación, barrio | Sí (con código vienen del inmueble; si le sirve cualquier zona, «Sin preferencia») | Sí |
| Arriendo/venta: ¿pregunta por un código?, ¿cuenta con presupuesto? (y el valor si dice Sí) | Sí | El presupuesto sí |
| Arriendo/venta: **¿Para qué lo quiere?** (propósito), comisionista, cliente inmediato (y mes) | Sí | El propósito sí |
| Uso, factores importantes, descripción | No | No |

El presupuesto es lo que dice el cliente: nunca se copia del precio del inmueble.

## Propósito del cliente

Lista «Propósito del cliente» de Configuración › Actividades comerciales › Motivos (`CommercialTaskReasons`, lista `proposito`): Para vivir, Para su negocio u oficina, Inversión para arrendarlo, Inversión para revender, Otro. Con **Otro** se escribe cuál (hasta 5 palabras) y queda en la lista. Se guarda en `proposito` de la llamada y de la tarea, para contar qué tipo de cliente trae cada medio. *Uso* sigue siendo el dato del inmueble (glosario 292, compartido con los inmuebles).

## Cliente que vuelve por otro medio

Si el celular tiene una tarea comercial abierta, el formulario pregunta **¿Qué es esta solicitud?**:

- **Lo mismo de la tarea #N** (por ejemplo, también lo vio en otro portal): la llamada queda con su medio y su hora, ligada a esa tarea (`id_ticket`), sin crear otra. La solicitud se copia de la tarea, la tarea recibe una nota interna («El cliente volvió a contactarse por … con el mismo interés») y marca su actividad (`TaskTouch`). En el listado y el historial sale con la etiqueta **Mismo interés**; se distingue de la llamada que creó la tarea porque la tarea guarda en `id_llamada` la que la creó. Su medio se puede corregir y se puede borrar sin tocar la tarea.
- **Una solicitud diferente**: crea su propia tarea, como siempre.

Las tareas cerradas no cuentan: con todo cerrado, la llamada nueva sigue el flujo normal.

## En el servidor

`php bin/add-call-fields.php --aplicar` crea `barrio` y `proposito` en `cct_llamadas` y `proposito` en `tickets` (respalda antes; no toca lo que ya existe). Mientras falten, el panel funciona igual pero no guarda esos datos.
