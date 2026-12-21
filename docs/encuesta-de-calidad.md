# Encuesta de calidad al cliente

Cuando se posterga o se cierra una tarea de arriendo (desistir es una forma de cerrar), el cliente recibe un enlace para contar cómo le fue. Su versión se compara con lo que se registró. Fase 4 del plan de [seguimiento-con-ia](seguimiento-con-ia/plan-de-implementacion.md).

> **En prueba.** Mientras `FollowUpTrial::EMPLOYEE` tenga un `id_empleado` (hoy `1`), solo se encuesta a los clientes de las tareas a cargo de esa persona, y el aviso de revisión le llega solo a ella.

## Cuándo se envía

| Pasa esto | ¿Se envía? |
|---|---|
| Se posterga una tarea de arriendo | Sí |
| Se cierra con cualquier resultado, también si arrendó con nosotros | Sí |
| Se cierra desde el estudio (rechazado o desistido) | Sí |
| Está repetida o sigue en otra tarea | No |
| El cliente pidió que no lo contacten | No |
| Tareas de venta, captación o avalúo | No |

- La envía el mismo cron de las alertas (`bin/follow-up-worker.php`), en horario laboral y unos 10 minutos después de cerrar o postergar.
- Va por correo y WhatsApp, salvo el canal que el cliente tenga bloqueado.
- Una por tarea y tipo cada 7 días. El enlace vence a los 7 días y se responde una sola vez.
- Si antes de enviarla la tarea se reabrió o volvió de la pausa, no se envía.
- El consultor/a no elige a quién se le envía, no ve la respuesta y no la puede cambiar.

## Qué pregunta

Cómo va su búsqueda, qué influyó más en su decisión, si le respondimos a tiempo, si las opciones eran acordes, si estuvimos pendientes, cómo influyó la atención y un comentario opcional. Al postergar pregunta además si acordó la pausa.

## Encuestas de calidad (`?tab=calidad`)

Actividades comerciales › **Encuestas de calidad**, para gerencia y gerencia comercial. Hay que marcarla en Permisos. Muestra lo que se registró al lado de lo que respondió el cliente, y en rojo lo que no coincide o es una queja.

Pasa a **Por revisar** si algo no coincide, si señala la atención, si responde «No» a alguna pregunta, si sigue buscando en una tarea cerrada o si la tarea tuvo alertas vencidas. Quien revisa concluye *Sí hubo una falla nuestra*, *No hubo falla* o *No se puede saber*, con una nota. Esa conclusión no queda en la tarea ni cambia pagos.

- El responsable de la tarea nunca ve la respuesta de su cliente, aunque tenga la pestaña (salvo durante la prueba).
- No responder es «sin respuesta», no satisfacción.
- El aviso por correo a gerencia se marca en **Notificaciones internas › Encuesta de un cliente por revisar**. No trae las respuestas.

## Plantilla de WhatsApp: `scm_encuesta_calidad_v1`

Categoría **Utilidad**, idioma `es_CO`, sin encabezado, pie `SKC SuCasa Inmobiliaria`, botón con URL dinámica. No nombra al consultor/a a propósito: es un canal aparte.

```text
Hola *{{1}}.*

Queremos saber cómo fue su atención en la tarea *#{{2}}*.

Son preguntas cortas. Sus respuestas llegan al equipo de calidad y no las ve su consultor/a. Responder es voluntario.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos: `{{1}}` Luis Prada · `{{2}}` 1686

Botón `Responder encuesta`. URL del sitio web `https://sucasainmobiliaria.com.co/dashboard-comercial/public/encuesta.php?e=`. URL de muestra `https://sucasainmobiliaria.com.co/dashboard-comercial/public/encuesta.php?e=1686.1893456000.ejemplo`.

## Cómo probar

1. Crea una tarea de arriendo a cargo del funcionario 1, con **tu** celular y correo como cliente.
2. Ciérrala o postérgala.
3. En unos 10 a 15 minutos, en horario laboral, llega la encuesta. El correo llega aunque la plantilla de WhatsApp no esté aprobada.
4. Respóndela distinto de lo que registraste y mírala en **Encuestas de calidad**.

## En el código

| Archivo | Qué hace |
|---|---|
| `src/Commercial/Quality/QualitySurvey.php` | Captura, envío, respuesta, comparación y revisión (tabla `wp_scm_quality_surveys`, se crea sola) |
| `src/Support/PublicSurveyAccess.php` | Enlace firmado |
| `public/encuesta.php`, `PublicSurveyPageController`, `PublicSurveyView` | Página del cliente |
| `src/Views/CommercialQualityView.php` | Encuestas de calidad |
| `TaskClosures::record` | Desde donde se captura |

Reportes gerenciales aún no lee estas respuestas: la ruta `reportes/tickets/calidad` se hace en ese proyecto.
