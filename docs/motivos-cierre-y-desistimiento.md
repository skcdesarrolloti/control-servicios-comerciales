# Motivos de cierre, desistimiento y postergación

Toda tarea comercial que se cierra, se desiste o se posterga lleva un **motivo elegido de una lista**. El motivo es interno: sirve para las estadísticas y el cliente no lo ve (él recibe solo la observación escrita). Las listas se editan en **Configuración › Seguimiento y calidad › Motivos** (`CommercialTaskReasons`).

## Arriendo: ¿qué pasó con el cliente?

En las tareas de **Arriendo** y **Arriendo o venta**, Cerrar tarea no pide el estado: pregunta **¿Qué pasó con el cliente?** y muestra solo lo que aplica. El estado sale de la respuesta (`ClosureCatalog`, `TaskClosures`). Venta tiene el mismo formulario **en prueba** (abajo); captación y avalúo siguen con el cierre de siempre.

| Respuesta | Queda como | Qué pide |
| --- | --- | --- |
| Arrendó con nosotros | Entregado | Que la tarea tenga un estudio aprobado |
| Arrendó directo con el propietario | Desistido | Motivo, quién lo dice, cómo lo confirmó y el soporte |
| Arrendó con otra inmobiliaria | Desistido | Lo mismo y con cuál (si lo dijo) |
| Arrendó, pero no dijo con quién | Desistido | Lo mismo, sin inmobiliaria |
| Ya no va a arrendar | Desistido | Motivo y quién lo dice |
| No logramos contactarlo | Cerrado | Al menos un intento de contacto en la tarea |
| La aseguradora rechazó el estudio | Rechazado | Que la tarea tenga un estudio rechazado |
| No sabemos qué pasó | Cerrado | Qué se intentó averiguar y qué falta |
| Está repetida / Sigue en otra tarea | Duplicado / Trasladado | El número de la otra tarea |

- **Soporte:** un mensaje del cliente, una gestión registrada de esta misma tarea o un archivo adjunto. Sin soporte se puede cerrar, pero queda **por confirmar**.
- **Motivos:** todos los que ya había (*Motivos de desistimiento*, WordPress y *Motivos de cierre*), cada uno en su categoría, más los que faltaban (barrio sin oferta, codeudor, demoras nuestras…). «Encontró otro inmueble» va en *Excepción* y nunca se toma como arriendo directo. Con *Motivo desconocido* (el cliente no quiso o no pudo decirlo) no se pregunta quién lo dijo, sino qué se intentó para saberlo.
- **El cliente pidió que no lo contactemos más:** no se le envía el aviso del cierre.
- Todo esto es interno; al cliente solo le llega la observación.

- **Lo dijo el cliente** (en prueba: Configuración › Activación › **Soporte de retomas y motivos**): hay que decir con qué se sabe (mensaje, gestión o archivo). Sin soporte se puede cerrar y queda **por confirmar**. Además se puede elegir **otro motivo que influyó**: va aparte y no cambia el principal.

**Postergar** en arriendo pide además qué se hará al retomarla y si la pausa se habló con el cliente. De ahí salen tres clases de retoma (lo que pide cada una está en la misma prueba):

| Respuesta | Clase | Qué pide |
| --- | --- | --- |
| Sí, el cliente lo pidió o estuvo de acuerdo | Acordada | Con qué se sabe |
| No, es una pausa nuestra | Interna | Su motivo; queda quién la hizo |
| No hemos podido hablarlo con el cliente | Reintento | Una fecha dentro de los próximos 5 días hábiles, para que no esconda la tarea | A la segunda postergación seguida sin avance se avisa a los marcados en *Tarea de arriendo sin atender a tiempo*.

Cada cierre y postergación deja una fila en `wp_scm_task_closures` (se crea sola) con códigos fijos: resultado (R01–R08, A01, A02), motivo (M00–M24) y postergación (P01–P15). Los códigos no cambian aunque se edite el texto de la lista. Un estudio rechazado o desistido que cierra la tarea también queda ahí. Las que el acta de entrega del panel inmobiliario cierra solas (Entregado) cuentan como *Arrendó con nosotros*. En **Reportes › Motivos de cierre** salen **¿Qué pasó con los clientes de arriendo?** y la lista **Por confirmar**.

## Venta: el mismo formulario, en prueba

Se apaga, se prueba con una persona o se activa para todos en **Configuración › Seguimiento y calidad › Activación › Cierre de ventas** (`ModuleActivation::SALES`). Decide quien opera la tarea: a los demás, cerrar y postergar una venta les funciona como antes.

- Mismos códigos con su texto: *Compró directo con el propietario*, *Compró con otra inmobiliaria*, *Compró, pero no dijo con quién*, *Ya no va a comprar*, *No logramos contactarlo*, *No sabemos qué pasó*, repetida y sigue en otra tarea (`ClosureCatalog::results`).
- **Compró con nosotros no se marca aquí:** se usa *Marcar inmueble vendido*, que la cuenta en las metas.
- Motivos propios: *No le aprobaron el crédito* (M25) y *Decidió arrendar en vez de comprar* (M26). Pausas propias: *Esperando respuesta del banco* (P16) y *Tiene que vender primero su inmueble* (P17). No se ofrecen codeudor, aseguradora ni *Decidió comprar*, salvo que la empresa los tenga en su lista.
- `canon_final` guarda aquí el precio que pagó. Las ventas no envían encuesta de atención.
- **Reportes › Motivos de cierre** muestra también *¿Qué pasó con los clientes de venta?*

Las ventas que se cierran o postergan con el formulario de siempre también dejan su fila en `wp_scm_task_closures`, con el motivo y la fecha que ya se piden y sin resultado (`TaskClosures::plain`). Corregir la fecha de retoma cambia esa misma fila (`version`, `editado`), no crea otra.

## Control mensual

Está en Reportes gerenciales › **Motivos de cierre** (`reportes/tickets/control-cierres`, `ControlCierres.php`), por línea y mes:

| Medida | Meta | Cumple |
| --- | --- | --- |
| Cierres con motivo | 100 % | Un motivo concreto registrado por el equipo |
| Postergaciones con fecha válida | 100 % | Fecha posterior al evento, y acordada con el cliente con su soporte o pausa nuestra. Un reintento no cuenta como acuerdo. Reportes trae las tres clases por separado |
| Clientes perdidos sin causa sustentada | Máximo 5 % | El motivo lo dijo el cliente, con un soporte, o la aseguradora, o el cliente lo confirmó en la encuesta |

Lo que no se puede comprobar dice **Pendiente**, nunca cero: también lo de antes de que se pidiera el soporte (fase 15). En venta, la fecha y la causa quedan pendientes hasta que el formulario esté activo para todos.

## Las listas

| Lista | Cuándo se pide | Dónde queda |
| --- | --- | --- |
| Motivos de cierre | Cerrar tarea con cualquier resultado menos Desistido (Finalizado, Rechazado, Duplicado, Trasladado…) | `motivo_cierre` y `fecha_cierre` de la tarea |
| **Motivos de desistimiento** | Todo desistimiento de un negocio de arriendo o de venta (ver abajo) | `motivo_cierre` y `fecha_cierre` de la tarea |
| Motivos de postergación | Postergar tarea | `motivo_postergacion` de la tarea |
| Motivos de rechazo de estudio | Estudio rechazado por la aseguradora | `motivo_rechazo` del estudio |
| Motivos de cierre de precaptación | Cerrar una precaptación contactada que no merece tarea (antes fija en el código) | `closure_reason` del proceso de la precaptación |

Motivos de desistimiento de entrada: Encontró otro inmueble · Recibió una mejor oferta económica · Se cansó de esperar · Tuvo dificultades con los requisitos contractuales · Encontró problemas en el inmueble · Perdió interés por falta de seguimiento · Cambió su decisión por circunstancias personales · El cliente desistió · El propietario desistió · Otro.

Al desistir se ofrecen además, antes de *Otro*, todas las opciones de la lista de WordPress *Razón de desistir* (glosario 1463, la del panel inmobiliario): Arrendatario desistio, Propietario desistio, No aprobado por aseguradora, Documentacion incompleta, No pago de valores iniciales, No hubo acuerdo económico, No hubo acuerdo en condiciones del contrato, Inmueble no apto para entrega, Falta de respuesta del cliente, Falta de acuerdo en reparaciones, Demora operativa, Error operativo / registro duplicado y Motivo personal del cliente (`CommercialTaskReasons::desistOptions`). Si se agrega una opción a esa lista en WordPress, aparece sola. *Cambio de inmueble* sale solo en Desistir negocio.

Motivos de cierre conserva todas sus opciones, incluidas *El cliente desistió* y *El propietario desistió*.

### Categorías

Los motivos de cierre, desistimiento y postergación se eligen agrupados por categoría (`ReasonCategories`), en arriendo, venta y captación, y también al desistir un estudio o su negocio. **Reportes › Motivos de cierre** los suma por categoría y muestra la de cada motivo.

- Las tres listas (cerrar, desistir y postergar) usan las ocho del documento «Cierre, postergación y calidad de atención»: Inventario · Precio · Atención · Inmueble o propietario · Requisitos · Decisión personal · Contacto y zona · Excepción.
- **Excepción** junta *Otro*, *Motivo desconocido* y los que dicen qué pasó en vez de por qué (*Encontró otro inmueble*, *Negocio realizado*, *Inmueble vendido*, *Tarea duplicada*, *Trasladada…*, *Error operativo / registro duplicado*, *Cambio de inmueble*…).
- Los motivos conocidos ya traen la suya. Uno nuevo, también el escrito con «Otro», queda en **Excepción** hasta que se le elija una en **Configuración › Motivos y listas**. Lo que se había elegido con las categorías anteriores pasa solo a la del documento que le corresponde.
- El reporte la calcula al leer: cambiar la categoría de un motivo reclasifica también lo anterior.

### Otro: escribir el motivo

En **todas** las listas (al cerrar con cualquier resultado, al cerrar como Desistido, al postergar, al responder un estudio como desistido o rechazado, en Desistir negocio y al cerrar una precaptación), elegir **Otro** abre el campo *¿Cuál es el motivo?* (obligatorio, máximo 5 palabras). El servidor lo limpia (`CommercialTaskReasons::resolveOther`): quita símbolos y espacios de más y deja solo la primera letra en mayúscula («  YA no   le interesa. » → «Ya no le interesa»). Si ya existe una opción igual, sin importar mayúsculas, tildes ni signos (también las del glosario de WordPress), se usa esa; si no, se agrega a su lista de Configuración, antes de *Otro*, para elegirla la próxima vez. La tarea, el estudio o la precaptación quedan con el motivo escrito, no con «Otro».

## Dónde se desiste un negocio

1. **Cerrar tarea → resultado Desistido** (venta, arriendo o cualquier tarea). Al elegir Desistido, el formulario cambia la lista a *Motivo del desistimiento*. También desde Responder, eligiendo Desistido en *Cerrar tarea*.
2. **Estudio de aseguradora → Respuesta Desistido** (arriendo, antes de aprobar). Pide el motivo de desistimiento; si se cierra la tarea, queda Desistido con ese motivo. Si se deja abierta, vuelve a *En estudio* para otro estudio.
3. **Estudio aprobado → Desistir negocio** (arriendo, después de aprobar y antes de entregar). Contrato *No asignado* desistido, inmueble a *En borrador* (sale en Inmuebles › Negocio desistido), caso de entrega y hoja de cierre desistidos, mandato en firma anulado y la tarea Desistido con el motivo elegido. *Cambio de inmueble* es una opción fija que no cierra nada: el estudio vuelve a esperar respuesta para aprobarlo con otro inmueble.

Un contrato que ya tiene número se desiste en el panel inmobiliario (*Contratos de arrendamiento › Marcar desistido*), con su glosario *Razón de desistir* (1463).

Ninguna otra acción cierra una tarea: Responder y cambiar el estado solo mueven entre estados activos, y el calendario nunca la cierra. La venta se cierra con *Marcar inmueble vendido* (motivo fijo *Inmueble vendido*) y el estudio rechazado con *Estudio rechazado por la aseguradora*.

## Estadísticas: Reportes › Informes › Motivos de cierre y desistimiento

Subpestaña `motivos_cierre` (`CommercialReasonsReport`). Se marca en Permisos (no la reciben todos) y muestra todo el equipo. Filtros: fechas de cierre (por defecto desde el 1 de enero), negocio (Arriendo, Venta, Arriendo o venta, Captación y otros), resultado y funcionario.

- **¿Por qué desisten los negocios?**: tareas Desistido por motivo, con su parte del total y cuántas de cada negocio.
- **Motivos de los demás cierres**, con su resultado.
- **Por resultado**: cuántas se cerraron con cada resultado y cuántas sin motivo (las cerradas antes de que el panel pidiera el motivo).
- **Por funcionario**: cerradas, desistidas y el motivo de desistimiento que más se le repite.
- **Postergadas hoy, por motivo**.
- **Estudios de aseguradora**: rechazos y desistimientos por motivo.

## En el servidor

Correr `php bin/add-task-reason-fields.php --aplicar` (crea `motivo_cierre`, `fecha_cierre` y `motivo_postergacion` en tickets y `motivo_rechazo` en estudios; no toca lo que ya existe). Sin `fecha_cierre`, el reporte cuenta los cierres por la última actividad de la tarea.

