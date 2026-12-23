# Avisos a propietarios (en prueba desde el 2026-12-22)

Antes de que venza la actualización de un inmueble público, el panel le pregunta al propietario, por **correo y WhatsApp**, si sigue disponible y con las mismas condiciones. El propietario responde desde un enlace, sin usuario ni contraseña.

Desde la fase 9 el mensaje lleva el **informe de promoción** de su inmueble. Es el único mensaje de este tipo que recibe: Gestión Financiera prepara su informe para uso interno, pero no lo envía (decisión de la inmobiliaria, 22-dic-2026).

## Mercadeo aprueba antes de enviar

Ningún mensaje le llega al propietario sin que alguien lo apruebe (fase 14, decisión de gerencia).

1. **Se prepara solo** cuando el inmueble entra en alerta y queda en **Por aprobar**. Un vencido se pide a mano con **Pedir aprobación**.
2. **Revisar y aprobar** muestra el mensaje completo, con las cifras de ese momento. Si el propietario tiene varios inmuebles por vencer con el mismo consultor/a, es un solo mensaje y se aprueba completo.
3. **Aprobar y enviar** lo envía enseguida. Si la cola no responde, queda aprobado y sale en la próxima corrida.
4. **Devolver** pide el motivo. Le llega un correo al consultor/a y el inmueble vuelve a **Sin avisar** con lo que hay que corregir. No vuelve solo: hay que pedirlo de nuevo.

- Se aprueba **una versión**. Si cambian las cifras, el precio, los portales o las propuestas, sube la versión y hay que aprobarla otra vez. Que pasen los días no es un cambio. Al propietario le llega la que se aprobó y queda guardado quién aprobó cuál.
- Justo antes de enviar se vuelve a revisar que el inmueble siga público, vencido o por vencer, del mismo propietario, sin una solicitud pendiente y con un canal permitido. Si no, el informe se anula.
- El **recordatorio** de los 3 días lleva el mismo informe aprobado: no pide otra aprobación.
- Aprueba quien tenga el permiso **Avisos a propietarios: aprobar**, junto con la subpestaña. Ve los de todo el equipo en **Por aprobar** y **Por revisar**, aunque en lo demás solo vea lo suyo.
- **Notificaciones internas › Informes a propietarios por aprobar o por revisar**: un solo correo al día a los marcados, si hay algo pendiente. En prueba le llega a la persona de la prueba.

Código: `OwnerReportApprovals` (tabla `wp_scm_owner_approvals`) y `OwnerReportNotifier`. La huella de la versión es `OwnerReport::fingerprint`.

## La revisión de los 15 días

El informe le promete al propietario revisar los resultados. A los 15 días de que el mensaje **salió de verdad**, el inmueble aparece en **Por revisar**: se compara lo que decía el informe con lo de hoy y se anota qué se va a hacer. Queda en el historial del inmueble.

- Los días se cambian en **Configuración › Inmuebles › Actualizaciones** y son los mismos que dice el informe.
- Cuenta desde que el correo o el WhatsApp salió de la cola. Preparar, aprobar, descargar el PDF o un envío fallido no la crean, y un reintento no crea otra.
- Se cancela si el inmueble deja de estar público, cambia de propietario o él pide no recibir más avisos. Que se actualice no la cancela. Si sale otro informe del mismo inmueble, la anterior queda sustituida.
- No le escribe al propietario y no es una tarea de cliente: no sale en Todas las tareas ni cambia sus cifras.

Código: `OwnerReportReviews` (tabla `wp_scm_owner_reviews`). Reportes lee las dos tablas: `informe_aprobacion` e `informe_revision` en `reportes/oferta/cobertura`, y los totales en `reportes/oferta/promocion` (API 1.30.0).

## En prueba y cómo activarlo

Se cambia en **Configuración › Seguimiento y calidad › Activación** (`ModuleActivation`): apagado, en prueba con una persona o activo para todos. Nace en prueba con el `id_empleado` 1. En prueba:

- los automáticos son solo de los inmuebles de esa persona;
- **todos** los mensajes que se aprueben, también los que se piden a mano, le llegan a ella y nunca al propietario;
- las respuestas se guardan, pero no crean solicitudes ni quedan en el historial.

Para activarlo hay que marcar la confirmación, que dice cuántos mensajes quedarían por aprobar en la primera revisión. Lo de la prueba no cuenta como avisado. Apagado no sale ningún mensaje, pero quien ya lo recibió todavía puede responder y sus respuestas se siguen viendo. El primer día quedan por aprobar los que ya están en alerta (con los datos del 9 de diciembre, unos 50 mensajes); después, unos 5 al día.

`php bin/owner-notices.php --todos` muestra a quién se le escribiría, sin enviar nada.

## El informe de promoción

| Qué muestra | De dónde sale |
|---|---|
| Personas interesadas, veces que lo ofrecimos, visitas y conversaciones | `reportes/oferta/cobertura` (API 1.25.0). El panel no las recalcula |
| Portales donde está publicado y desde cuándo, destacados activos | La misma consulta |
| Precio por m² frente a los parecidos | El cálculo de Precios atípicos, solo con las muestras mínimas de Configuración › Inmuebles › Revisión de precio m² |
| Tiempo en promoción frente a los parecidos | Mismo tipo y modalidad, con 5 o más inmuebles |
| Fotos y video | La ficha del inmueble |
| Por qué no se concretó | Motivo de cierre de las tareas que preguntaron por él, por categoría |
| Nuestra lectura y qué le proponemos | Reglas de `OwnerReport`: dos acciones y la nueva revisión, a los días de Configuración |

- Una cifra que no se puede asegurar dice **Por confirmar**, nunca cero. Las conversaciones se omiten si no quedaron registradas (dependen de **Registrar gestión**).
- Nunca sugiere una rebaja. No lleva dirección, datos de clientes ni textos de tareas.
- Es una foto: se guarda con el aviso (columna `informe`) y el propietario siempre ve lo que se le envió. El período es de hasta 180 días, desde que empezó el ciclo.
- Las visualizaciones de los portales no están: ellos no las entregan solos.
- **Sin las cifras no sale ningún mensaje.** Si Reportes falla se usa el corte guardado de menos de un día; si no hay, se intenta en la próxima corrida. Hace falta `REPORTES_API_TOKEN` en el `.env` del panel, el mismo de Reportes; si falta, la pestaña Activación lo dice.
- El PDF lleva el membrete. El propietario lo baja de su enlace y el equipo, de **Ver informe** en el listado (`public/informe-inmueble.php`), donde también se revisa el que saldría hoy antes de enviarlo.

Código: `OwnerReportSource` (las cifras), `OwnerReportBuilder` (lo que agrega el panel), `OwnerReport` (qué se dice) y `OwnerReportView` (página, popup y PDF).

## Cuándo se escribe

Siempre después de que se apruebe:

- **Automático**: se prepara al entrar en alerta según **Configuración › Inmuebles › Actualizaciones** (10 días antes de vencer). Lo hace `bin/follow-up-worker.php`, en horario laboral: no necesita otro cron.
- **A mano**, con **Pedir aprobación**, para los que ya vencieron: no se preparan solos, para no escribirles a todos de una vez.
- Una sola vez por propietario, inmueble y vencimiento (llave única de la tabla).
- Un propietario con varios inmuebles por vencer del mismo consultor/a recibe **un solo mensaje**, y no más de un automático cada 3 días.
- No se escribe si el inmueble tiene una solicitud del propietario sin atender, por un canal que tenga bloqueado en su ficha (`bloqueo_*` o `permite_aviso_*` en 0) ni si marcó «No quiero recibir más estos recordatorios».

## Qué pasa después

| El propietario responde | Se crea la solicitud | El consultor/a |
|---|---|---|
| Sigue disponible y todo está igual | Actualización | Actualiza el inmueble |
| Sigue disponible, pero algo cambió | Actualización, o Cambio de precio si escribió uno | Hace el cambio |
| Quiero revisar el precio con un especialista | Cambio de precio, con la comparación por m² | Le lleva el análisis |
| Ya se arrendó o se vendió (directamente, con otra inmobiliaria o con SKC SuCasa) | Retirar de la promoción | Lo despublica con su motivo |
| Quiero suspender la promoción por un tiempo | Retirar de la promoción | Lo confirma y lo despublica |
| Ya no está disponible por otra razón | Retirar de la promoción | Lo despublica |
| Prefiero que me llamen | Actualización | Lo llama |

- La respuesta **no cambia el inmueble**. Le llega al consultor/a como cualquier solicitud del propietario (si respondió por varios inmuebles, un solo aviso).
- A los 3 días sin respuesta sale **un recordatorio**, con el mismo enlace. A los 6 días pasa a **Por llamar**. **Registrar respuesta** guarda lo que dijo por teléfono, sin crear solicitud.
- El aviso termina solo cuando el inmueble se actualiza (*renovado*) o deja de estar público (*retirado*).

## Cómo califica la gestión

Al final puede calificarla de Excelente a Muy deficiente, con un comentario. Es opcional y vale la primera nota de cada envío.

- **Deficiente o Muy deficiente** envía un correo a los marcados en **Notificaciones internas › Propietario que calificó mal la gestión**, con su comentario y su celular, para llamarlo. En prueba le llega solo a la persona de la prueba.
- El consultor/a del inmueble no recibe ese correo ni ve la nota; en el listado la ve quien tiene Inmuebles de todo el equipo. En Reportes, solo gerencia.

## Dónde se ve

**Inmuebles › Avisos a propietarios**: Por aprobar, Por revisar, Respondieron, Por llamar, Esperando respuesta, Sin avisar y Terminados. Hay que marcar en Permisos la subpestaña y, para pedir la aprobación y registrar respuestas, la acción «Avisos a propietarios»; para aprobar, «Avisos a propietarios: aprobar». Cada uno ve los de sus inmuebles; con Inmuebles de todo el equipo, todos.

Página del propietario: `public/confirmar-inmueble.php`, con enlace firmado que vence a los 45 días. No muestra la dirección ni datos personales.

## Plantilla de WhatsApp: `scm_propietario_informe_promocion_v1`

La del informe. Categoría **Utilidad**, idioma `es_CO`, variables de tipo **Número**, sin encabezado, pie `SKC SuCasa Inmobiliaria`. También la usa el recordatorio.

```text
Hola *{{1}}.*

Le compartimos el informe de promoción de su inmueble.

*Inmueble:* {{2}}.
*Actividad:* {{3}}.
*Fecha límite para confirmar sus datos:* {{4}}.

Con el botón puede ver el informe completo y decirnos si sigue disponible, si algo cambió o si prefiere que lo llamemos.

*Su consultor/a asignado es* {{5}}.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos:

- `{{1}}` Luis Prada
- `{{2}}` #84016 · Apartamento en Manga
- `{{3}}` 2 personas interesadas · ofrecido 3 veces a clientes · 1 visita · publicado en 2 portales
- `{{4}}` 15 de enero de 2027
- `{{5}}` Jocabeth Cantillo · Correo: jocabeth@ejemplo.com · Celular: 3001234567

Botón `Ver informe` (URL dinámica):

- URL del sitio web: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/confirmar-inmueble.php?c=`
- URL de muestra: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/confirmar-inmueble.php?c=35.1801872000.9f2c7a1e5b3d8f6a0c4e2b7d9a1f3c5e7b9d0f2a4c6e8b1d3f5a7c9e0b2d4f6a`

## Plantilla de WhatsApp: `scm_propietario_confirmar_inmueble_v1`

Solo se usa si Reportes todavía no tiene cifras de ese inmueble.

Categoría **Utilidad**, idioma `es_CO`, variables de tipo **Número**, sin encabezado, pie `SKC SuCasa Inmobiliaria`.

```text
Hola *{{1}}.*

Estamos verificando los datos registrados de su inmueble y necesitamos su confirmación.

*Inmueble:* {{2}}.
*Fecha límite:* {{3}}.
*Precio registrado:* {{4}}.

Con el botón puede decirnos si los datos siguen iguales, si algo cambió o si prefiere que lo llamemos.

*Su consultor/a asignado es* {{5}}.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos:

- `{{1}}` Luis Prada
- `{{2}}` #84016 · Apartamento en Manga (con varios: `#84016, #84017 y 3 más`)
- `{{3}}` 15 de enero de 2027
- `{{4}}` Canon $ 1.800.000 (con varios: `el de cada inmueble está en el enlace`)
- `{{5}}` Jocabeth Cantillo · Correo: jocabeth@ejemplo.com · Celular: 3001234567

Botón `Confirmar datos` (URL dinámica):

- URL del sitio web: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/confirmar-inmueble.php?c=`
- URL de muestra: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/confirmar-inmueble.php?c=35.1801872000.9f2c7a1e5b3d8f6a0c4e2b7d9a1f3c5e7b9d0f2a4c6e8b1d3f5a7c9e0b2d4f6a`

El consultor/a recibe la respuesta con la plantilla que ya existe, `scm_propietario_solicitud_funcionario_v1`.
