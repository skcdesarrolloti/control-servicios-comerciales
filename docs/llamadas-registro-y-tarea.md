# Llamadas: del registro a la tarea

Actividades comerciales › Llamadas (`CommercialCallsService`, `CommercialCallsView`, `commercial-calls.js`). Cada llamada es una solicitud con su propio **medio** y su **fecha y hora**: así se mide cuántos contactos y cuántas tareas trae cada medio.

## Qué es obligatorio

| Campo | Registrar llamada | Crear tarea |
|---|---|---|
| Celular, nombre, país | Sí | Nombre y celular |
| Correo | Sí | No |
| Fecha, hora, motivo, medio (tarjeta si es Club PPH) | Sí | El medio sale de la llamada |
| Arriendo/venta/captación: tipo de inmueble, destinación, barrio | Sí (con código vienen del inmueble; si le sirve cualquier zona, «Sin preferencia») | Sí |
| Arriendo/venta: ¿pregunta por un código? (y el código si dice Sí), ¿cuenta con presupuesto? (y el valor si dice Sí) | Sí | El presupuesto sí |
| Arriendo/venta: **uso** y al menos un **factor importante** | Sí | Sí |
| Arriendo/venta: **¿Para qué lo quiere?** (propósito), comisionista, cliente inmediato (y mes) | Sí | El propósito sí |
| Descripción | No | Resumen sí |

**Cliente inmediato** tiene Sí, No y **Por confirmar** (2026-12-22). El llenado con IA ya no pone Sí por defecto: si el cliente no dijo cuándo lo necesita queda Por confirmar, y Reportes no lo cuenta como inmediato.

**¿Es comisionista?** funciona igual desde el 2026-12-23: Sí, No y **Por confirmar**. El llenado con IA solo pone Sí o No si el cliente lo dijo, y no cambia lo que ya respondió la persona. Los «No» de antes pueden ser del llenado automático: no prueban que se haya preguntado. Desde la fase 16 cada respuesta guarda cómo se supo: ver `comisionistas-y-llamadas.md`.

**¿Para qué ofrece el inmueble?** (captación) se guarda en `modalidad_oferta`, en la llamada y en la tarea, además de la frase de la descripción. Las tareas de precaptación la toman de su categoría.

Uso y factores solo salen en arriendo y venta: en captación y avalúo no aplican (describen lo que busca un cliente). En avalúo quedan tipo, destinación y barrio, opcionales.

El presupuesto es lo que dice el cliente: nunca se copia del precio del inmueble.

Al guardar con algo sin llenar, arriba sale la lista de lo que falta y cada campo queda en rojo con su mensaje (`showMissing` en `commercial-calls.js`), en la llamada y en la tarea.

## Presupuesto

Si el cliente dice que cuenta con presupuesto se pide el **máximo** (`presupuesto`, obligatorio), el **mínimo** si dio un rango (`presupuesto_minimo`) y, solo en arriendo, si ese valor **incluye la administración** (`incluye_administracion`: Si, No o No sabe). El mínimo no puede pasar del máximo.

La respuesta queda como dato en `tiene_presupuesto` (Si o No, en la llamada y en la tarea), además de la nota de la descripción. Reportes la entrega a Gestión Financiera. Las llamadas anteriores no la tienen: si su descripción trae la nota que escribe el formulario, Reportes la lee como No.

## ¿Busca ese mismo tipo y barrio?

Sale cuando la solicitud lleva el código de un inmueble (`busca_como_anuncio`: Si, No o No sabe; opcional). Con **Si**, el barrio del inmueble pasa a `barrios_pedidos` y el tipo cuenta como pedido por el cliente, aquí (ficha) y en Reportes. Sin respuesta siguen siendo solo los del anuncio.

Las dos columnas se crean con `php bin/add-call-fields.php --aplicar`. Mientras no existan, el panel guarda lo demás igual.

## Otros barrios que le sirven

En arriendo y venta, la llamada y la tarea permiten marcar varios barrios del catálogo en **Otros barrios que le sirven** (`otros_barrios[]`), también cuando el barrio de la solicitud es el del inmueble consultado y queda fijo. Es opcional.

- `barrio` sigue siendo uno solo: el del inmueble o el que se escogió.
- `barrios_pedidos` (llamada y tarea) guarda lo que el cliente pide o acepta, separado por comas. Sin código incluye el barrio de la solicitud; con código, solo los otros, porque el del inmueble es el del anuncio y no una preferencia.
- **Sin preferencia** va sola: reemplaza a los demás.
- Se ven en la ventana de la tarea (*Barrios que pide el cliente*) y el filtro Barrio de las tareas también los busca.

## Sugerir barrios

En la ventana de las tareas de arriendo y venta abiertas, **Sugerir barrios** (`NeighborhoodSuggester`, permiso Responder) propone hasta 5 barrios para ofrecerle al cliente. Es un cálculo, sin IA.

- **Cuáles:** los del catálogo a 3 km o menos en línea recta de los que pide, o en su misma ruta, con inmuebles publicados y con la actualización al día, del tipo y destinación que busca y dentro de su presupuesto. Si el presupuesto incluye la administración, se suma al canon.
- **Desde dónde:** los barrios que pide el cliente. Si no ha dicho ninguno, el del inmueble por el que preguntó, y se avisa. Con «Sin preferencia», donde haya más opciones.
- **Qué se guarda:** cada barrio sugerido y lo que respondió el cliente (*Lo acepta*, *No le sirve* o *No respondió*), por dónde, quién lo registró y cuándo (`wp_scm_neighborhood_suggestions`, se crea sola). Solo lo aceptado pasa a **Barrios que pide el cliente**; con «Sin preferencia» no cambia.
- Queda como *Gestión registrada* en las notas internas, así que también cuenta como contacto para las alertas de seguimiento.
- No le escribe al cliente: el mensaje se copia y lo envía el consultor/a.
- Necesita que los barrios tengan coordenadas o ruta en **Configuración › Inmuebles › Ubicaciones**. Sin coordenadas en el catálogo se usan las de sus inmuebles.

## Listas editables: propósito, uso y factores

En Configuración › Seguimiento y calidad › ** Motivos y listas** (`CommercialTaskReasons`). En todas, con **Otro** se escribe cuál (hasta 5 palabras) y queda en la lista.

- **Propósito del cliente** (`proposito`): Para vivir, Para su negocio u oficina, Inversión para arrendarlo, Inversión para revender. Columna `proposito` de la llamada y de la tarea, para contar qué tipo de cliente trae cada medio.
- **Usos del inmueble** (`uso`): empezó con el glosario 292 de WordPress (Familiar, Habitar, Inversion, Renta, Establecimiento de negocio), que no se toca porque lo usan los inmuebles. Columna `uso`.
- **Factores importantes** (`factores`): empezó con el glosario 293. Columnas `factores_importantes` (llamada) y `factores` (tarea).

## Cliente que vuelve por otro medio

Si el celular tiene una tarea comercial abierta, el formulario pregunta **¿Qué es esta solicitud?**:

- **Lo mismo de la tarea #N** (por ejemplo, también lo vio en otro portal): la llamada queda con su medio y su hora, ligada a esa tarea (`id_ticket`), sin crear otra. La solicitud se copia de la tarea, la tarea recibe una nota interna («El cliente volvió a contactarse por … con el mismo interés») y marca su actividad (`TaskTouch`). En el listado y el historial sale con la etiqueta **Mismo interés**; se distingue de la llamada que creó la tarea porque la tarea guarda en `id_llamada` la que la creó. Su medio se puede corregir y se puede borrar sin tocar la tarea.
- **Una solicitud diferente**: crea su propia tarea, como siempre.

Las tareas cerradas no cuentan: con todo cerrado, la llamada nueva sigue el flujo normal.

## En el servidor

`php bin/add-call-fields.php --aplicar` crea `barrio` y `proposito` en `cct_llamadas`, `proposito` en `tickets` y, en los dos, `barrios_pedidos`, `presupuesto_minimo`, `incluye_administracion` y `modalidad_oferta` (respalda antes; no toca lo que ya existe). Mientras falten, el panel funciona igual pero no guarda esos datos.
