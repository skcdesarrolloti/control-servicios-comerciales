# Origen y canal de cada tarea

El medio que se guarda mezcla dos cosas. «Finca Raíz» dice **dónde nos conoció** la persona (origen) y «WhatsApp», **por dónde escribió** (canal). Desde el 22 de diciembre de 2026 se leen por separado, sin cambiar ningún registro.

## Qué significa cada medio

- La lista inicial está en `resources/medios/equivalencias.json` (matriz de los 52 medios más los nombres que escriben otras aplicaciones). Reportes tiene una copia igual, `backend/medios_equivalencias.json`; su prueba avisa si dejan de ser iguales. **Si se cambia una, se cambia la otra.**
- Un administrador la corrige en **Configuración › Promoción › Medios › Origen y canal › Cambiar**, con el motivo. Cada cambio es una fila nueva de `wp_scm_medio_equivalences` y vale la última. Aplica también a lo anterior, porque solo cambia cómo se lee.
- Un medio que no dice el origen queda «por confirmar». No se supone.
- No usar «Unir con…» para esto: esa acción sí reescribe los registros.

## Corregir una tarea

Botón **Origen y canal** en tareas abiertas de arriendo, venta, captación y recaptación. Pide cómo se sabe y el motivo. Guarda en `wp_scm_task_origins` (una fila por corrección), deja nota interna y actualiza la fecha de la tarea. El medio de la tarea no cambia, porque lo heredan el estudio, el cierre y el contrato.

**En prueba:** el botón solo lo ven los administradores hasta que se dé el permiso «Origen y canal» a un cargo o a una persona.

Las dos tablas se crean solas al usarlas por primera vez. No hay pasos en el servidor aparte de subir los archivos.

## Dónde se ve

- Reportes › Gestión comercial › **De dónde llegan**.
- API: `reportes/mercadeo/medios` (catálogo), `reportes/mercadeo/origenes` (resumen), y los campos `medio`, `medio_primer_contacto`, `origen`, `canal_contacto` e `id_cliente_anonimo` en `reportes/tickets/conversion/detalle`.

## Lo que no hace todavía

No dice qué trajo Mercadeo: la campaña, la estrategia y el área que generó el contacto no se registran. Se decide después.
