# Motivos de cierre, desistimiento y postergación

Toda tarea comercial que se cierra, se desiste o se posterga lleva un **motivo elegido de una lista**. El motivo es interno: sirve para las estadísticas y el cliente no lo ve (él recibe solo la observación escrita). Las listas se editan en **Configuración › Actividades comerciales › Motivos** (`CommercialTaskReasons`).

## Las listas

| Lista | Cuándo se pide | Dónde queda |
| --- | --- | --- |
| Motivos de cierre | Cerrar tarea con cualquier resultado menos Desistido (Finalizado, Rechazado, Duplicado, Trasladado…) | `motivo_cierre` y `fecha_cierre` de la tarea |
| **Motivos de desistimiento** | Todo desistimiento de un negocio de arriendo o de venta (ver abajo) | `motivo_cierre` y `fecha_cierre` de la tarea |
| Motivos de postergación | Postergar tarea | `motivo_postergacion` de la tarea |
| Motivos de rechazo de estudio | Estudio rechazado por la aseguradora | `motivo_rechazo` del estudio |

Motivos de desistimiento de entrada: Encontró otro inmueble · Recibió una mejor oferta económica · Se cansó de esperar · Tuvo dificultades con los requisitos contractuales · Encontró problemas en el inmueble · Perdió interés por falta de seguimiento · Cambió su decisión por circunstancias personales · El propietario desistió · Otro.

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

Si ya se guardaron listas en Configuración › Motivos, la de cierre conserva lo guardado (por ejemplo *El cliente desistió*): conviene quitar de ahí los motivos de desistir, que ahora van en su propia lista.
