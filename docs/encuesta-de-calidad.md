# Encuesta de atención

Cuando se posterga o se cierra una tarea de arriendo (desistir es una forma de cerrar), el cliente recibe un enlace para contar cómo le fue. Su versión se compara con lo que se registró y se suma a la calificación de quien lo atendió. El panel inmobiliario usa el mismo sistema para sus casos (`docs/encuestas-atencion.md` de ese proyecto).

## Probarla y activarla

**Configuración › Seguimiento y calidad › Encuestas de atención.** Cada panel tiene la suya:

| Estado | Qué hace |
|---|---|
| Apagada | No se le envía a nadie |
| **En prueba** (así nace, con el `id_empleado` 1) | Solo por lo que atiende la persona elegida. El aviso de revisión le llega solo a ella, puede ver y revisar sus propias encuestas y se puede repetir con el mismo celular |
| Activa para todos | Por lo que atiende todo el equipo, desde el momento de guardar: lo anterior no se encuesta |

Ahí también se elige en qué momentos se pregunta, hasta dos preguntas propias de Sí o No por momento y cuántas respuestas hacen falta para mostrar la nota de una persona (10 al inicio). Las preguntas propias no mandan una encuesta a revisión.

La prueba de las **alertas de seguimiento** es aparte, en la pestaña **Activación** del mismo popup.

## Cuándo se envía

| Pasa esto | ¿Se envía? |
|---|---|
| Se posterga una tarea de arriendo | Sí |
| Se cierra con cualquier resultado, también si arrendó con nosotros | Sí |
| Se cierra desde el estudio (rechazado o desistido) | Sí |
| Está repetida o sigue en otra tarea | No |
| El cliente pidió que no lo contacten | No |
| Tareas de venta, captación o avalúo | No |

- La envía el cron de las alertas (`bin/follow-up-worker.php`), en horario laboral y unos 10 minutos después.
- Va por correo y WhatsApp, salvo el canal que el cliente tenga bloqueado.
- A la misma persona, una sola cada 7 días entre los dos paneles (en prueba no hay ese límite). El enlace vence a los 7 días y se responde una vez.
- Si antes de enviarla la tarea se reabrió o volvió de la pausa, no se envía.
- El consultor/a no elige a quién se le envía, no ve la respuesta y no la puede cambiar.

## Qué pregunta

Cómo califica la atención (de Excelente a Muy mala), cómo va su búsqueda, qué influyó más en su decisión, si le respondimos a tiempo, si las opciones eran acordes, si estuvimos pendientes, cómo influyó la atención y un comentario opcional. Al postergar pregunta además si acordó la pausa.

## Encuestas de calidad (`?tab=calidad`)

Actividades comerciales › **Encuestas de calidad**, para gerencia y gerencia comercial. Hay que marcarla en Permisos. Muestra lo que se registró al lado de lo que respondió el cliente, y en rojo lo que no coincide o es una queja.

Pasa a **Por revisar** si algo no coincide, si la nota es Mala o Muy mala, si señala la atención, si responde «No» a alguna pregunta fija, si sigue buscando en una tarea cerrada o si la tarea tuvo alertas vencidas. Quien revisa concluye *Sí hubo una falla nuestra*, *No hubo falla* o *No se puede saber*, con una nota. Esa conclusión no queda en la tarea ni cambia pagos.

**Calificación del equipo** suma las respuestas de los dos paneles por funcionario y por tipo de persona: nota de 1 a 5, si respondimos a tiempo y si se resolvió. Sin las respuestas mínimas no se muestra nota. No responder es «sin respuesta» y no la baja.

- Cada funcionario ve su propio promedio en su menú, **Mi calificación**, sin saber quién respondió ni qué escribió. Solo sale a quien ya se le está calificando.
- El responsable de la tarea nunca ve la respuesta de su cliente, aunque tenga la pestaña (salvo en prueba).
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

1. En Configuración déjala **En prueba** con tu nombre.
2. Crea una tarea de arriendo a tu cargo, con **tu** celular y correo como cliente, y ciérrala o postérgala.
3. En unos 10 a 15 minutos, en horario laboral, llega la encuesta. El correo llega aunque la plantilla de WhatsApp no esté aprobada.
4. Respóndela distinto de lo que registraste y mírala en **Encuestas de calidad**.

## En el código

`src/Surveys/` es **igual** en los dos paneles (también `public/assets/css/public-survey.css`): un cambio se copia tal cual en el otro, y las pruebas fallan si difieren.

| Archivo | Qué hace |
|---|---|
| `src/Surveys/SurveyCatalog.php` | Momentos, a quién se le pregunta y las preguntas |
| `src/Surveys/SurveySettings.php` | Estado, prueba y preguntas propias (fila `encuestas_atencion_{panel}` de `wp_jet_cct_confi_sistema`) |
| `src/Surveys/SurveyEngine.php` | Envío, respuesta, revisión y notas (tabla `wp_scm_surveys`, se crea sola) |
| `src/Surveys/SurveyAccess.php`, `SurveyPage.php` | Enlace firmado y página de la encuesta |
| `src/Commercial/Quality/QualitySurvey.php` | Lo propio de aquí: qué se registró en la tarea y por dónde se envía |
| `src/Views/CommercialQualityView.php` | Encuestas de calidad y calificación |

No se guarda el correo ni el celular en la encuesta: solo una huella para el límite de 7 días. La primera versión guardaba en `wp_scm_quality_surveys`; esa tabla ya no se usa y sus enlaces dejan de servir.

Reportes gerenciales aún no lee estas respuestas: la ruta `reportes/tickets/calidad` se hace en ese proyecto.
