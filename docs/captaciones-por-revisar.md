# Captaciones por revisar

Controles de las tareas de **captación** y **recaptación**: con qué inmueble se cierran, qué pasa con las repetidas, quién responde por una trasladada y qué se está quedando quieto. Fase 6 del plan de datos para Mercadeo.

**La meta cuenta solo las captaciones nuevas** (decisión de Dirección, 22-dic-2026). Las recaptaciones van aparte. Las cifras oficiales ya lo hacían así; aquí se cuida que cada tarea quede cerrada con el resultado que es.

> **En prueba.** Se cambia en **Configuración › Seguimiento y calidad › Activación** (`ModuleActivation`): apagado, en prueba con una persona o activo para todos. Nace en prueba con el `id_empleado` 1: las reglas nuevas para cerrar, postergar y trasladar y los avisos son solo para esa persona. A los demás todo les funciona como antes. Al cambiar de estado, lo que ya estaba en la lista no avisa. Apagado, la lista se sigue viendo y corrigiendo.

## Qué cambia al trabajar la tarea

| Al… | Se pide |
|---|---|
| Cerrar como **Captado** | El código del inmueble: publicado, nuevo y que ninguna otra tarea lo haya captado |
| Cerrar como **Recaptado** | El código de un inmueble que es recaptación |
| Cerrar como **Duplicado** | El número de la captación original |
| Cerrar como **Trasladado** | El número de la tarea donde sigue |
| **Postergar** | Además de la fecha y el motivo, qué se hará al retomarla (interno) |
| **Trasladar** | Quien la recibe la acepta o la devuelve con el motivo. Hasta que la acepte, responde quien la entregó |

Publicar un inmueble desde el panel sigue cerrando su tarea sola: ahí no hay que escribir nada. En un traslado, la tarea pasa de una vez a la lista de quien la recibe, porque si no, no podría verla ni aceptarla.

## La lista

**Actividades comerciales › Captaciones por revisar** (todo el equipo) y **Mi portafolio › Pendientes › Mis captaciones por revisar** (las de la persona). Se calcula al abrirla con los datos de la tarea, así que cada cosa se quita sola cuando se corrige. Entran las tareas abiertas y las creadas desde el 1 de enero de 2026.

| Qué | Cuándo sale |
|---|---|
| Captada sin inmueble | Cerrada como Captado o Recaptado y sin inmueble ligado. Si el mensaje al propietario mencionó un código, lo propone |
| Publicada, pero no figura captada | El inmueble se publicó y la tarea quedó con otro resultado |
| Estados que no coinciden | Cerrada con un estado comercial abierto, o al revés |
| Repetida o trasladada sin la otra tarea | Duplicado o Trasladado sin decir cuál es la otra |
| Traslado sin aceptar | Quien la recibió no ha respondido |
| Cita sin cumplir | La cita pasó hace un día hábil o más y no se marcó como realizada |
| Pasó la fecha para retomarla / Postergada sin fecha | Postergadas sin un compromiso vigente |
| Sin próximo paso | Abierta, sin cita por venir y pasada de su tiempo de atención (Configuración › Tiempos de atención) |

Acciones (permiso `captacion_revisar`): **Ligar inmueble** (si no figuraba captada, además la cierra como Captado o Recaptado según el inmueble; pide el permiso de cerrar), **Indicar la otra tarea** y **No hay que corregir**, con el porqué, que decide otra persona y no el responsable. Todo queda como nota interna; al propietario no se le avisa.

## Avisos

Salen desde `bin/follow-up-worker.php` (el mismo cron de las alertas), en horario laboral. Primero al consultor/a y, si pasan 16 horas laborales sin resolverse, a los marcados en **Notificaciones internas › Captación por revisar sin resolver**. Una cita sin cumplir va a los dos de una vez. Una sola alerta por tarea y motivo. El plazo se cambia en **Configuración › Seguimiento y calidad › Alertas de seguimiento**.

Usan las plantillas de WhatsApp de las alertas de seguimiento (`scm_seguimiento_alerta_v1` y `scm_seguimiento_escalamiento_v1`, en [alertas-de-seguimiento.md](alertas-de-seguimiento.md)): no hay que crear ninguna.

## Ponerlo en marcha

1. Subir el panel. Las tablas `wp_scm_captation_log`, `wp_scm_captation_handoffs` y `wp_scm_captation_reviews` se crean solas.
2. En Permisos, marcar la pestaña **Captaciones por revisar** y la acción a quien vaya a corregir (los administradores ya la ven).
3. Para que alerte por postergadas hace falta la columna `fecha_retomar` (`php bin/add-task-resume-field.php --aplicar`).
4. Marcar en Notificaciones internas a gerencia comercial y captación antes de activarlo a todos.

## Lo que encontró con los datos reales

Copia local del 9 de diciembre, tareas creadas entre enero y noviembre de 2026: 568 oportunidades de 559 tareas (9 son inmuebles adicionales de tareas con más de uno). 441 captadas: **403 nuevas**, 5 recaptaciones y 33 sin inmueble; en 17 de esas 33 el mensaje al propietario dice cuál es. 53 de las 54 abiertas o pausadas no tienen próximo paso.

## Falta decidir

Qué es una **oportunidad calificada**. Reportes usa un criterio propuesto (inmueble identificable, modalidad y tarea creada) que no está aprobado. Los documentos piden además que Captación la acepte, con fecha y responsable.

## En el código

| Archivo | Qué hace |
|---|---|
| `src/Commercial/Captation/CaptationClosing.php` | Con qué se cierra, y ligar el inmueble |
| `src/Commercial/Captation/CaptationHandoff.php` | Aceptar o devolver un traslado |
| `src/Commercial/Captation/CaptationReview.php` | La lista, las correcciones y los avisos |
| `src/Commercial/Captation/CaptationTables.php` | Las tres tablas (Reportes las lee en `MercadeoOportunidades`) |
| `src/Views/CommercialCaptationReviewView.php`, `public/assets/js/commercial-captation.js` | Vista y formularios |

Reportes: **Gestión comercial › Seguimiento de captación** y `reportes/mercadeo/oportunidades` (API 1.23.0). Pruebas: `tests/Unit/CaptationReviewTest.php` y `tools/check-commercial-captation.cjs`.
