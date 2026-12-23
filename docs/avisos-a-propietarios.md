# Avisos a propietarios (en prueba desde el 2026-12-22)

Antes de que venza la actualización de un inmueble público, el panel le pregunta al propietario, por **correo y WhatsApp**, si sigue disponible y con las mismas condiciones. El propietario responde desde un enlace, sin usuario ni contraseña.

## En prueba y cómo activarlo

Se cambia en **Configuración › Seguimiento y calidad › Activación** (`ModuleActivation`): apagado, en prueba con una persona o activo para todos. Nace en prueba con el `id_empleado` 1. En prueba:

- los automáticos son solo de los inmuebles de esa persona;
- **todos** los mensajes, también los que se envían a mano con **Avisar**, le llegan a ella y nunca al propietario;
- las respuestas se guardan, pero no crean solicitudes ni quedan en el historial.

Para activarlo hay que marcar la confirmación, que dice cuántos mensajes saldrían en la primera revisión. Lo de la prueba no cuenta como avisado. Apagado no sale ningún mensaje, pero quien ya lo recibió todavía puede responder y sus respuestas se siguen viendo. El primer día salen los que ya están en alerta (con los datos del 9 de diciembre, unos 50 mensajes); después, unos 5 al día.

`php bin/owner-notices.php --todos` muestra a quién se le escribiría, sin enviar nada.

## Cuándo se escribe

- **Automático**, al entrar en alerta según **Configuración › Inmuebles › Actualizaciones** (10 días antes de vencer). Lo hace `bin/follow-up-worker.php`, en horario laboral: no necesita otro cron.
- **A mano**, con **Avisar**, para los que ya vencieron: no salen solos, para no escribirles a todos de una vez.
- Una sola vez por propietario, inmueble y vencimiento (llave única de la tabla).
- Un propietario con varios inmuebles por vencer del mismo consultor/a recibe **un solo mensaje**, y no más de un automático cada 3 días.
- No se escribe si el inmueble tiene una solicitud del propietario sin atender, por un canal que tenga bloqueado en su ficha (`bloqueo_*` o `permite_aviso_*` en 0) ni si marcó «No quiero recibir más estos recordatorios».

## Qué pasa después

| El propietario responde | Se crea la solicitud | El consultor/a |
|---|---|---|
| Sigue disponible y todo está igual | Actualización | Actualiza el inmueble |
| Sigue disponible, pero algo cambió | Actualización, o Cambio de precio si escribió uno | Hace el cambio |
| Ya no está disponible | Retirar de la promoción | Lo despublica |
| Prefiero que me llamen | Actualización | Lo llama |

- La respuesta **no cambia el inmueble**. Le llega al consultor/a como cualquier solicitud del propietario (si respondió por varios inmuebles, un solo aviso).
- A los 3 días sin respuesta pasa a **Por llamar**. **Registrar respuesta** guarda lo que dijo por teléfono, sin crear solicitud.
- El aviso termina solo cuando el inmueble se actualiza (*renovado*) o deja de estar público (*retirado*).

## Dónde se ve

**Inmuebles › Avisos a propietarios**: Respondieron, Por llamar, Esperando respuesta, Sin avisar y Terminados. Hay que marcar en Permisos la subpestaña y, para avisar y registrar respuestas, la acción «Avisos a propietarios». Cada uno ve los de sus inmuebles; con Inmuebles de todo el equipo, todos.

Página del propietario: `public/confirmar-inmueble.php`, con enlace firmado que vence a los 45 días. No muestra la dirección ni datos personales.

## Plantilla de WhatsApp: `scm_propietario_confirmar_inmueble_v1`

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
