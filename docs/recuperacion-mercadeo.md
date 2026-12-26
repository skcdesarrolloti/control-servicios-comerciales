# Recuperaciones de Mercadeo (fase 25)

Respuesta a «SKC 2.3B · Ingreso recuperado atribuible a Mercadeo». En prueba: `ModuleActivation::RECOVERY` (Configuración › Seguimiento y calidad › Activación › **Recuperaciones de Mercadeo**).

## Qué se hace en el panel

En una tarea de arriendo o de venta que **se cerró perdida o se postergó**, quien tenga el permiso `recuperacion_registrar` ve el botón **Recuperación de Mercadeo**. Elige qué hizo con el cliente entre lo suyo que ya está en la tarea: una gestión registrada, un mensaje o una cotización. Si no hay nada, primero va **Registrar gestión**.

- El soporte es siempre suyo, de esa tarea y posterior a cuando se perdió. La fecha que vale es la de la gestión, no la de cuando se anotó.
- El responsable de la tarea no puede anotarla: retomar lo suyo es su trabajo normal.
- «Quitar» pide el motivo y no borra: agrega otra fila.
- No cambia el estado de la tarea ni le llega nada al cliente.

Código: `src/Commercial/Recovery/MarketingRecoveries.php`, `public/assets/js/commercial-task-recovery.js`. Tabla `wp_scm_marketing_recoveries` (se crea con el primer uso):

| `accion` | Qué es |
| --- | --- |
| `registro` | Una intervención: tarea, cierre que la originó (`id_cierre`), `gestion` (llamada, mensaje, propuesta), `evidencia_tipo` (nota, historial, cotizacion), `evidencia_id`, quién y cuándo |
| `anulacion` | Se quitó la intervención `id_anula`, con su `motivo` |
| `alcance` | El módulo pasó a `activa`, `prueba` o `apagada`. Reportes cuenta desde la última `activa` |

## Qué cuenta y cuánto ingresó

Lo cuenta **solo Reportes** (`backend/RecuperacionMercadeo.php`, `docs/control-cierres.md`): comprueba que después de la intervención la búsqueda se reactivó y terminó en contrato entregado o venta registrada, y suma lo que Gestión Financiera reporte como cobrado de ese negocio. El panel no hace esa cuenta. Un cambio de columnas o de valores va en los dos.

## Para que haya una cifra

1. **Activar el módulo para todos.** En prueba, los ingresos salen pendientes. Para que un año salga completo hay que activarlo a más tardar el 1 de enero.
2. **Dar el permiso** «Recuperaciones de Mercadeo» al cargo de Mercadeo, con alcance para ver las tareas de todo el equipo.
3. **Que Gestión Financiera entregue los cobros** por contrato y por venta. Hoy solo tiene totales del mes.

Por confirmar con gerencia: que la búsqueda tenga 90 días para reactivarse después de la intervención.
