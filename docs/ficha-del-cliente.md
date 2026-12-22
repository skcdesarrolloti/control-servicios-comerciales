# Ficha del cliente (en prueba desde el 2026-12-22)

Botón **Ficha del cliente** en la ventana de una tarea abierta de arriendo o venta. Dice qué busca el cliente y qué tan
importante es cada dato: Obligatorio, Lo prefiere, Le da igual, No aplica o Por confirmar.

- **Quién la ve:** solo los administradores hasta que se marque el permiso «Ficha del cliente» (`ficha_cliente`) para un cargo en Permisos. Así se prueba antes de dársela al equipo.
- No es obligatoria ni bloquea nada. Lo que no se sepa queda Por confirmar, nunca en cero.
- Lo que la tarea ya decía (barrios, presupuesto) sale propuesto. Lo del anuncio por el que preguntó, no: no es lo que pide.
- Los barrios y el presupuesto que se guardan pasan también a la tarea, de donde los toman Sugerir barrios y Cotizar. El tipo y la destinación solo si la tarea no vino por un anuncio.
- Cada guardado con cambios deja una nota interna y su historial, y cuenta como actividad de la tarea.

Código: `ClientRequirements` (`src/Commercial/Requirements/`), `commercial-client-requirements.js`, acciones `commercial_ticket_requirements` y `commercial_ticket_requirements_save`. Tabla `wp_scm_client_requirements`: se crea sola y solo se le agregan filas (la última de cada dato es la vigente). La lee Reportes (`DemandaRequisitos.php`), que copia `PURCHASE_TERMS`: si cambia aquí, cambiarlo allá.
