# Alertas de seguimiento de arriendo y venta

El panel revisa cada 5 minutos, en horario laboral, si cada cliente que busca en arriendo o quiere comprar ya recibió su primer contacto, su cotización o propuesta y su seguimiento. Si algo se atrasa avisa primero al consultor/a y, si sigue igual, a supervisión. Fase 2 del plan de [seguimiento-con-ia](seguimiento-con-ia/plan-de-implementacion.md).

Son permanentes y cubren todas las tareas abiertas de **arriendo** (`Arriendo` y `Arriendo o venta`) y de **venta** (`Venta`, compradores), cada negocio con sus tiempos. Captación y recaptación tienen sus propios controles ([captaciones-por-revisar.md](captaciones-por-revisar.md)); avalúo no entra.

> **En prueba.** Se apagan, se prueban con una persona o se activan para todos en **Configuración › Seguimiento y calidad › Activación** (`ModuleActivation`). Nacen en prueba con el `id_empleado` 1: el cron solo revisa las tareas a cargo de esa persona y todos los avisos, también los de supervisión, le llegan solo a ella. Al cambiar de estado vuelve a empezar la cuenta: no sale de una vez lo que se acumuló.

## Qué se controla

Minutos de horario laboral: lunes a viernes de 8 a 12 y de 14 a 18, sábado de 8 a 12, sin domingos ni festivos (`BusinessHoursClock`).

| Control | Desde cuándo cuenta | Aviso previo | Límite | Pasa a supervisión |
|---|---|---|---|---|
| Asignación | Se crea la tarea y nadie la tiene | — | 5 min | 5 min |
| Primera gestión | Se crea la tarea | 30 min | 1 h | 2 h |
| Primera cotización | Se crea la tarea | 1 h | 2 h | 4 h |
| Seguimiento | Primera cotización | 6 h | 8 h | 16 h |
| Sin avance | Último avance comprobable | 12 h | 16 h | 16 h |

**Venta.** Los tiempos son los del piloto de compradores del documento del jefe (01-Temas/03: «gestión, propuesta, retoma y estancamiento a 1 h, 4 h, 16 h y 32 h»). La intervención de cada control es la de su tabla de políticas, y los avisos previos van en la misma proporción que en arriendo.

| Control | Desde cuándo cuenta | Aviso previo | Límite | Pasa a supervisión |
|---|---|---|---|---|
| Asignación | Se crea la tarea y nadie la tiene | — | 5 min | 5 min |
| Primera gestión | Se crea la tarea | 30 min | 1 h | 2 h |
| Primera propuesta | Se crea la tarea | 2 h | 4 h | 8 h |
| Seguimiento | Primera propuesta | 12 h | 16 h | 24 h |
| Negocio estancado | Último avance comprobable | 24 h | 32 h | 32 h |

Los dos se cambian por separado en **Configuración › Seguimiento y calidad › Alertas de seguimiento**. En venta, la propuesta es la cotización de inmuebles enviada desde la tarea, y el mensaje de seguimiento habla de precio y forma de pago en vez de canon.

- Una acción hecha justo en el límite cumple.
- Trasladar la tarea no reinicia ningún plazo: la alerta pasa al nuevo responsable.
- Postergada, el tiempo no corre; al volver, sigue desde donde iba. Una cita por venir detiene Seguimiento y Sin avance.
- Con el estudio aprobado se deja de medir: sigue la entrega.

## Qué cuenta

| Cuenta como contacto | Cuenta como avance | No cuenta |
|---|---|---|
| Responderle al cliente desde la tarea | Respuesta del cliente | Notas internas |
| Gestión registrada (llamada, WhatsApp, correo, presencial) | Primera cotización | Mensajes automáticos y la bienvenida |
| Cotización enviada | Cita, visita | Abrir la tarea o cambiar de responsable |
| Sin oferta compatible, ya informada al cliente | Estudio y su respuesta | Repetir intentos sin respuesta (para Sin avance) |

Lo que se hace por fuera del panel (una llamada, un WhatsApp desde el celular) hay que registrarlo en la tarea; si no, la alerta sale aunque sí se haya atendido.

## Quién recibe

- **Consultor/a de la tarea:** siempre, por correo y WhatsApp, con su enlace. Si coinciden varios controles, un solo aviso.
- **Supervisión:** los marcados en **Configuración › Notificaciones internas › Tarea de arriendo o venta sin atender a tiempo**. Marcar a gerencia, gerencia comercial y captación y actualización de inmuebles. Un solo correo para todos y un WhatsApp a cada uno.

Los atrasos anteriores a la activación se guardan, pero no se envían. Desde ahí avisa todo lo que empiece a contar, también en tareas viejas.

## Dónde se ve y se usa

- **Actividades comerciales › Alertas de seguimiento** (todo el equipo) y **Mi portafolio › Pendientes › Mis alertas** (solo las de la persona): por vencer, vencidas, en supervisión y atrasos anteriores.
- **Registrar gestión**, en la ventana de la tarea (permiso Responder): lo que se hizo por fuera del panel o que no hay oferta compatible. Queda como nota interna.
- **Revisar**, para supervisión: *Ya la revisé* (la alerta sigue hasta que se atienda) o *Falsa alarma* (se quita). Siempre con una nota, que queda en la tarea. Nadie revisa sus propias tareas.
- **¿Qué hago?**, en cada alerta (permiso *Análisis de la tarea con IA*): la IA dice qué ha pasado, qué frena la tarea, qué hacer ahora y propone un mensaje para copiar. No envía nada ni decide. No recibe teléfonos, correos, enlaces ni el nombre del cliente, y la respuesta se guarda hasta que pase algo nuevo en la tarea. Con el cron, las vencidas la traen ya lista (hasta 60 al día).
- **Configuración › Seguimiento y calidad › Alertas de seguimiento**: plazos de arriendo y de venta, y horario laboral.

Permisos: la pestaña `seguimiento` (solo lo suyo o todo el equipo) y la acción `seguimiento_supervisar`, que hay que marcar. A los cargos que ya tienen permisos guardados hay que marcarles también la pestaña.

## Recuperación comercial (tema 4)

Cuando una alerta ya está **vencida** o **en supervisión** y otra persona (no el responsable) hace algo con el cliente, es una **intervención de recuperación** (`RecoveryInterventions`). Cuenta la primera de cada alerta, entre su límite y el momento en que se resolvió:

| En la tarea | Se envía como |
|---|---|
| Responder al cliente | mensaje |
| Trasladarla a otro consultor/a | reasignación |
| Registrar gestión (llamada, WhatsApp, correo, presencial) | llamada o mensaje |
| Seguimiento | seguimiento |
| Cotización | propuesta |

Lo del propio responsable no cuenta (es su trabajo normal), ni las alertas o avisos. Solo tareas de **Arriendo** o **Venta**: «Arriendo o venta» no la recibe Reportes.

`bin/follow-up-worker.php` la guarda en `wp_scm_recovery_interventions` y la envía a Reportes (`POST reportes/tickets/intervenciones/registrar`, con `REPORTES_API_TOKEN` del `.env`, sin textos ni datos del cliente). Reportes la verifica con el mismo registro de la tarea y la cuenta en la recuperación (meta del 7 %): en arriendo, en los eventos de la búsqueda; en venta, en `recuperacion_mensual`. Si Reportes no responde, se reintenta (hasta 8 veces); si la rechaza (por ejemplo, la tarea ya terminó en Entregado), queda rechazada con el motivo. Sin el token no se envía nada y quedan pendientes.

## Ponerlo en marcha

1. Crear en Meta las dos plantillas de abajo.
2. Marcar a los de supervisión en Notificaciones internas.
3. En Permisos, marcar **Alertas de seguimiento** a los consultores/as y, a supervisión, con todo el equipo y la acción de revisar.
4. Mirar qué avisaría, sin enviar nada: `php bin/follow-up-worker.php --simular --desde=2026-12-14`
5. Programar el cron cada 5 minutos: `*/5 * * * * /usr/bin/php /home/u350704768/public_html/dashboard-comercial/bin/follow-up-worker.php`

Sin el cron no se envía nada. La primera corrida crea la tabla `wp_scm_followup_incidents` y fija la fecha de activación.

## Cómo probar

1. **Los avisos, solo a ti:** `php bin/follow-up-worker.php --probar=TU_ID_EMPLEADO --tarea=1686`. Envía de verdad el correo y el WhatsApp del consultor/a y los de supervisión, con los datos de esa tarea y la palabra PRUEBA, a una sola persona. El WhatsApp necesita las plantillas aprobadas.
2. **Las reglas, sin enviar nada:** `php bin/follow-up-worker.php --simular --desde=2026-12-14`.
3. **La pantalla y la IA:** con el cron activo, entrar a Alertas de seguimiento y tocar **¿Qué hago?** en una alerta. Necesita `MINIMAX_API_KEY` en el `.env` del servidor.
4. **Que se apague:** en una tarea con alerta, usar **Registrar gestión**; en la siguiente revisión (5 minutos) la alerta sale de la lista.



Categoría **Utilidad**, idioma `es_CO`, sin encabezado, pie `SKC SuCasa Inmobiliaria`, botón con URL dinámica.

### `scm_seguimiento_alerta_v1` (al consultor/a)

```text
Hola *{{1}}.*

La tarea *#{{2}}* del cliente *{{3}}* necesita tu gestión.

*Motivo:* {{4}}.
*Límite:* {{5}}

Abre la tarea para atenderla o registrar lo que ya hiciste.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos: `{{1}}` Jocabeth Cantillo · `{{2}}` 1686 · `{{3}}` Luis Prada · `{{4}}` Primera cotización: lleva 1 h y el límite es 2 h de horario laboral · `{{5}}` hoy a las 4:00 p. m.

Botón `Ver tarea`. URL del sitio web `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?tab=abiertos&ticket_id=`. URL de muestra `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?tab=abiertos&ticket_id=1686`.

### `scm_seguimiento_escalamiento_v1` (a supervisión)

```text
Hola *{{1}}.*

La tarea *#{{2}}* del cliente *{{3}}*, a cargo de *{{4}}*, no se ha atendido a tiempo.

*Motivo:* {{5}}.

Revísala con el consultor/a: puede faltar registrar una gestión que sí se hizo.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos: `{{1}}` Royner Guardo · `{{2}}` 1686 · `{{3}}` Luis Prada · `{{4}}` Jocabeth Cantillo · `{{5}}` Primera gestión: lleva 2 h 5 min y el límite es 1 h de horario laboral

Botón `Revisar tarea`. URL del sitio web `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?tab=abiertos&ticket_id=`. URL de muestra `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?tab=abiertos&ticket_id=1686`.

## En el código

| Archivo | Qué hace |
|---|---|
| `src/Support/BusinessHoursClock.php` | Suma y mide horas laborales |
| `src/Commercial/FollowUp/FollowUpPolicy.php` | Plazos de arriendo y de venta y horario, con versión |
| `src/Commercial/FollowUp/FollowUpEngine.php` | Reglas, sin base de datos |
| `src/Commercial/FollowUp/TaskEventReader.php` | Lee contactos, cotizaciones, citas, estudios y postergaciones |
| `src/Commercial/FollowUp/ContactLog.php` | Gestión registrada y sin oferta (notas internas) |
| `src/Commercial/FollowUp/FollowUpIncidents.php` | Una alerta por tarea, control y ciclo |
| `src/Commercial/FollowUp/FollowUpAssistant.php` | Ayuda de la IA (tabla `wp_scm_followup_ai`) |
| `src/Commercial/FollowUp/FollowUpRunner.php` | La revisión completa y la simulación |
| `src/Views/CommercialFollowUpView.php`, `public/assets/js/commercial-follow-up.js` | La pantalla, Revisar y Registrar gestión |
| `bin/follow-up-worker.php` | Cron |

Los contactos se reconocen con las mismas reglas de Reportes (`reportes/backend/DemandaArriendo.php`, `tipoHistorial`), para que las cifras coincidan.
