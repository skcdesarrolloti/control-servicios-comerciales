# Ficha del cliente y búsquedas por calificar

La ficha está en prueba desde el 2026-12-22 y la calificación desde el 2026-12-23 (fase 17, «SKC · 2.1»).

Botón **Ficha del cliente** en la ventana de una tarea abierta de arriendo o venta. Dice qué busca el cliente y qué tan
importante es cada dato: Obligatorio, Lo prefiere, Le da igual, No aplica o Por confirmar.

- **Quién la ve:** los cargos con el permiso «Ficha del cliente» (`ficha_cliente`). Los administradores, siempre.
- No es obligatoria ni bloquea nada. Lo que no se sepa queda Por confirmar, nunca en cero.
- Lo que la tarea ya decía (tipo, barrio, presupuesto, para qué compra) sale propuesto. Lo del anuncio por el que preguntó, no.
- Los barrios y el presupuesto que se guardan pasan también a la tarea, de donde los toman Sugerir barrios y Cotizar. El tipo y la destinación, solo si la tarea no vino por un anuncio.
- Cada guardado con cambios deja una nota interna y su historial, y cuenta como actividad de la tarea.

## Datos nuevos

| Dato | Cómo se llena |
| --- | --- |
| **¿Puede ampliarlo?** | Fijo, o hasta cuánto **en total**. Siempre mayor que el presupuesto, con la misma administración. No sale de un rango ni de una cotización |
| **Para qué compra** | Solo en compra. Es la misma pregunta de la llamada (`proposito`): al cambiarla aquí cambia en la tarea |
| **Sector económico** | Solo si es para comercio. Lista oficial del DANE (CIIU Rev. 4 A.C., 88 actividades) u otra, escribiéndola |
| **Área privada o construida** | Opcional, junto al área |

Lo que no se pregunta según el caso se apaga: a una bodega no se le piden habitaciones, a una vivienda no se le pide el sector.

## Calificación

Una búsqueda está **calificada** cuando se cumple la regla que aprobó gerencia (versión 2, desde el 24/12/2026):

| El cliente dijo | La tarea tiene |
| --- | --- |
| Si arrienda o compra, en qué barrios o que le da igual, el presupuesto con valor y cuándo lo necesita | Un celular o correo válido, un responsable y un próximo paso con fecha: cita, próxima llamada, retoma o recordatorio |

El tipo, la destinación, las habitaciones, la forma de pago, para qué compra, el sector y el área ya no la frenan: sirven para que quede **completa**.

- Cuenta lo que el cliente dijo en la llamada, en la tarea o en la ficha. «Le da igual» es una respuesta, menos en el presupuesto.
- «No aplica» en algo necesario no lo responde: para eso está **Calificarla aunque falte algo**, con su motivo (permiso `calificacion_exceptuar`). Solo cubre lo que falta ese día.
- **Completa** es otra cosa: se sabe todo lo que se pregunta en ese caso.
- **Desde cuándo:** la primera vez que queda calificada se guarda la fecha y la versión de la regla (campo `calificacion`), al guardar la ficha o en la revisión de cada hora. No se borra aunque después venza el próximo paso: con ella se miden los resultados.
- A una búsqueda cerrada no se le pide el próximo paso.
- Lo pendiente cuenta desde que se creó la tarea, o desde el 23/12/2026 si es de antes.
- Si el tema dice «Arriendo o venta», falta definirlo en Editar datos.

**Dónde se ve:** en la tarea («Por calificar. Falta saber…»), en la ficha y en Actividades comerciales › **Búsquedas por calificar**
(vista `por_calificar`; en Mi portafolio, solo las propias), con qué falta, desde cuándo y qué sigue.

**Activación › Calificación de búsquedas** decide a quién le sale el aviso. Las reglas viven en `resources/calificacion/reglas.json`,
copia igual en Reportes, con los casos que prueban los dos.

**Por confirmar con gerencia:** quién puede calificar con excepción.

## Si le sirve arrendar o comprar

Cada operación sigue en su tarea, con su presupuesto. En la ficha de cualquiera de las dos se dice que es la misma necesidad:
en Reportes cuenta una vez en arriendo, una en compra y una sola al sumar las dos.

Si el cliente cambia de comprar a arrendar, se cambia el tema en Editar datos. Queda la fecha, un corte anterior conserva lo que
buscaba entonces y el presupuesto se pregunta otra vez.

## Los casos que pidió la prueba

| Caso | Resultado | Dónde se prueba |
| --- | --- | --- |
| Anuncio mixto, solo comprador | Compra 1, arriendo 0, sin canon del anuncio | `CalificacionTest` |
| Una necesidad en las dos operaciones | 1 y 1, y 1 al sumar | `CalificacionTest` y copia local |
| Dos tareas, dos barrios y traslado | Una búsqueda | `DemandaRequisitosTest`, `DemandaArriendoTest` |
| Bodega de 120 a 180 m² | Rango válido, habitaciones no aplica | Copia local y pruebas de los dos |
| Sin plazo ni presupuesto | Se guarda y queda pendiente, sin urgencia inventada | `QualificationTest` |
| Cero parqueaderos o sin dato | `0` y `null` | Pruebas de los dos |
| Cambio de compra a arriendo después del corte | El corte anterior sigue en compra | Copia local (`ficha_al`) |
| Repetir el mismo corte | Los mismos totales | `CalificacionTest` |
| Fuente incompleta | `null` y `fiable_desde`, nunca cero | `reportes/demanda/caracterizacion` |

Código: `ClientRequirements`, `Qualification` y `QualificationListing` (`src/Commercial/Requirements/`), `CommercialQualificationView`,
`commercial-client-requirements.js`, acciones `commercial_ticket_requirements` y `commercial_ticket_requirements_save`. Tabla
`wp_scm_client_requirements`: se crea sola y solo se le agregan filas. Además de los datos guarda `operacion`, `necesidad` y
`excepcion`. La lee Reportes (`DemandaRequisitos.php`, `Calificacion.php`, `NecesidadesDemanda.php`).