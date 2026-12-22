# Plantillas de WhatsApp de inmuebles (publicar y actualizar)

Las envía `CommercialPropertyOperationService` al publicar o actualizar un inmueble desde el panel. Van por `shared-notifications`, siempre activas, con los nombres fijos en el código (`TEMPLATE_OWNER`, `TEMPLATE_STAFF`, idioma `es_CO`): llegan en cuanto Meta apruebe cada plantilla.

Créalas en **Meta Business Suite → Administrador de WhatsApp → Plantillas de mensajes → Crear plantilla**, en la misma cuenta que usa el panel. Para las tres:

- Categoría **Utilidad**.
- Idioma **Spanish (COL)** (`es_CO`).
- Tipo de variable **Número**.
- Pie de página `SKC SuCasa Inmobiliaria`.
- Un botón **Ir al sitio web** con URL **Dinámica** (el inmueble). En **URL del sitio web** va todo lo que está antes de `{{1}}`, y el panel completa el final con el código del inmueble. En **URL de muestra** va la URL completa. Deja sin marcar **Permite que Meta use el seguimiento de enlaces**.

Las dos plantillas del propietario llevan además un segundo botón **Ir al sitio web** con URL **Estática**: `Entrar a mi menú de propietario`, con `https://sucasainmobiliaria.com.co/propietario/`. El panel no le manda datos a ese botón: Meta lo envía tal cual.

Si Meta dice "La categoría no coincide" y recomienda Marketing, el cuerpo suena a promoción (por ejemplo "sin costo", "promoción comercial" o la lista de servicios). Esa plantilla será rechazada como Utilidad. Cancela y deja el texto como una confirmación de lo que pasó con el inmueble, como los cuerpos de abajo.

Quién recibe cada aviso:

- **Propietario:** correo y WhatsApp, salvo que haya bloqueado el canal en su ficha.
- **Funcionarios** (siempre por correo y WhatsApp):
  - el consultor/a asignado;
  - quien ingresó el inmueble, tomado de su historial de captación.
- **Marcados en Notificaciones internas:** **Configuración › Notificaciones internas › Inmuebles** (Inmueble publicado / Inmueble actualizado). De entrada les llega solo el correo. Si quieres que también les llegue el WhatsApp, enciéndelo en "Las copias llegan por" de ese aviso.
- Quien publica o actualiza no recibe su propio WhatsApp.

## 1. `scm_inmueble_publicado_propietario_v2`

Para el propietario, al publicarse su inmueble. La `_v1` fue rechazada por Meta (29 nov 2026) con el texto anterior; esta es la `_v2`, más corta y solo de confirmación.

**Encabezado:** en "Muestra de contenido multimedia" elige **Documento** y sube como ejemplo el PDF de términos y condiciones (`https://sucasainmobiliaria.com.co/dashboard-comercial/public/terminos-promocion.php`). El panel envía ese PDF (`terminos-y-condiciones-skc-sucasa-inmobiliaria.pdf`), con el membrete en cada hoja. Se arma con `PromotionTermsPdf` a partir de la página de términos de la web.

```text
Hola *{{1}}.*

Le confirmamos que su inmueble *#{{2}}* fue publicado hoy en nuestra página web.

Adjuntamos los términos y condiciones del servicio contratado con SKC SuCasa Inmobiliaria.

*Su consultor/a asignado es* {{3}}.

Puede consultar el estado de su inmueble en su menú de propietario con su número de documento.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos:

- `{{1}}` Luis Prada
- `{{2}}` 84016
- `{{3}}` Jocabeth Cantillo · Correo: jocabeth@ejemplo.com · Celular: 3001234567

Botón 1 `Ver mi inmueble` (dinámico):

- URL del sitio web: `https://sucasainmobiliaria.com.co/inmuebles/inmueble-`
- URL de muestra: `https://sucasainmobiliaria.com.co/inmuebles/inmueble-84016`

Botón 2 `Entrar a mi menú de propietario` (estático): `https://sucasainmobiliaria.com.co/propietario/`

## 2. `scm_inmueble_actualizado_propietario_v1`

Para el propietario, al actualizarse su inmueble (ya publicado). `{{3}}` es lo que se actualizó (el motivo y la información adicional del formulario). Sin encabezado.

```text
Hola *{{1}}.*

Le confirmamos que actualizamos la información de su inmueble *#{{2}}* en nuestra página web y en los portales inmobiliarios.

*Se actualizó:* {{3}}.

*Su consultor/a asignado es* {{4}}.

Si algún dato no coincide con su inmueble, comuníquese con su consultor/a. Puede consultar la información de su inmueble en su menú de propietario; su usuario y contraseña son su número de documento.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos:

- `{{1}}` Luis Prada
- `{{2}}` 84016
- `{{3}}` Precio. El propietario bajó el canon
- `{{4}}` Jocabeth Cantillo · Correo: jocabeth@ejemplo.com · Celular: 3001234567

Botón 1 `Ver mi inmueble` (dinámico):

- URL del sitio web: `https://sucasainmobiliaria.com.co/inmuebles/inmueble-`
- URL de muestra: `https://sucasainmobiliaria.com.co/inmuebles/inmueble-84016`

Botón 2 `Entrar a mi menú de propietario` (estático): `https://sucasainmobiliaria.com.co/propietario/`

## 3. `scm_inmueble_movimiento_funcionario_v1`

Para los funcionarios (consultor/a asignado, quien ingresó el inmueble y, si se encendió su WhatsApp, los marcados en Notificaciones internas) al publicar o actualizar. Sin encabezado.

```text
Hola *{{1}}.*

El inmueble *#{{2}}* del propietario *{{3}}* fue *{{4}}* por {{5}}.

*Detalle:* {{6}}.

Consulta el inmueble desde el botón.

*Construimos confianza, protegemos su patrimonio.*
```

Variables:

- `{{1}}`: primer nombre de quien recibe.
- `{{4}}`: `publicado` o `actualizado`.
- `{{6}}`: al publicar, cómo quedó: `Publicado en la página web y los portales; la tarea #1686 quedó cerrada como Captado`. Al actualizar, qué se actualizó.

Ejemplos:

- `{{1}}` Jocabeth
- `{{2}}` 84016
- `{{3}}` Luis Prada
- `{{4}}` publicado
- `{{5}}` Royner Guardo
- `{{6}}` Publicado en la página web y los portales; la tarea #1686 quedó cerrada como Captado

Botón `Ver inmueble`:

- URL del sitio web: `https://sucasainmobiliaria.com.co/inmuebles/inmueble-`
- URL de muestra: `https://sucasainmobiliaria.com.co/inmuebles/inmueble-84016`

## 4. `scm_propietario_solicitud_funcionario_v1`

Para el consultor/a del inmueble (siempre) y, si se encendió su WhatsApp, los marcados en **Notificaciones internas › Inmuebles › Solicitud de un propietario**, cuando el propietario hace una solicitud desde su menú (actualizar, cambiar el precio, publicar de nuevo o retirar). La envía `CommercialOwnerRequestNotifier`. Sin encabezado.

```text
Hola *{{1}}.*

El propietario *{{2}}* envió una solicitud de *{{3}}* para el inmueble *#{{4}}*.

*Detalle:* {{5}}.

Atiéndela desde el panel con el botón: al actualizar, publicar o despublicar el inmueble queda atendida.

*Construimos confianza, protegemos su patrimonio.*
```

Variables:

- `{{1}}`: primer nombre de quien recibe.
- `{{3}}`: el tipo, en minúsculas: `actualización`, `cambio de precio`, `publicar de nuevo` o `retirar de la promoción`.
- `{{5}}`: el precio pedido (si es cambio de precio) y el mensaje del propietario.

Ejemplos:

- `{{1}}` Laura
- `{{2}}` Ana Propietaria
- `{{3}}` cambio de precio
- `{{4}}` 86577
- `{{5}}` Precio pedido: $ 2.300.000. El edificio subió la administración

Botón `Atender solicitud` (URL dinámica, el número de la solicitud):

- URL del sitio web: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/?tab=inmuebles&property_subtab=solicitudes_propietario&solicitud=`
- URL de muestra: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/?tab=inmuebles&property_subtab=solicitudes_propietario&solicitud=35`

## PDF de términos y condiciones

- Lo genera `PromotionTermsPdf` (Chromium, hoja carta, membrete `resources/assets/membrete-sucasa.jpg` en cada hoja, estilos en `public/assets/css/terms-document.css`).
- Se guarda en `storage/uploads/terminos/` y se sirve en `public/terminos-promocion.php`, que es la dirección que descarga Meta.
- Va adjunto al correo de "Inmueble publicado" y como documento en el WhatsApp. Si en algún momento no se puede generar, el enlace abre la página de términos de la web.
- El texto es el de la página de términos de la web (versión 4.0, 27 de noviembre de 2026). Si cambia la página, se actualizan `VERSION`, `UPDATED` y `sections()` en `src/Commercial/PromotionTermsPdf.php`, y el PDF se vuelve a generar solo.

## Destacados: solicitud, liberación y activación

Las envía `CommercialHighlights`. Son plantillas fijas en el código y siempre están activas. Quien hace la acción no recibe su propio aviso.

- **Solicitud** (botón **Destacar** de la tarjeta del inmueble): llega a los marcados en **Configuración › Notificaciones internas › Inmuebles › Solicitud de destacado en un portal** (el encargado de destacados).
- **Liberación** (botón **Liberar destacado** de la tarjeta, o **Liberar** en Inmuebles › Destacados en portales): llega siempre a quien tenía el cupo y a los marcados en **Destacado liberado**.
- **Activación** (**Marcar como destacado** en Inmuebles › Destacados en portales): llega siempre a quien lo pidió y a los marcados en **Destacado activado** (de entrada sin WhatsApp para los marcados). El propietario recibe un correo.
- De entrada, los marcados de solicitud y liberación reciben correo y WhatsApp.

Meta clasificó la primera redacción como **Marketing**. Esta versión está escrita como gestión interna (solicitud, estado, registro), sin palabras promocionales, para que pase como **Utilidad**. Las variables y su orden no cambiaron.

Crea las tres plantillas con estas opciones:

- Categoría **Utilidad**.
- Idioma **Spanish (COL)** (`es_CO`).
- Variables de tipo **Número**.
- Pie de página `SKC SuCasa Inmobiliaria`.
- Un botón **Ir al sitio web** con URL **Dinámica**: la URL fija es `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir={{1}}` y el panel completa `{{1}}` con el enlace firmado de cada persona (`StaffPanelLink`). Al tocarlo **inicia su sesión** si no la tiene y abre la vista de la plantilla; si el enlace venció (30 días), pasa por el login y vuelve a la misma vista. Los permisos del cargo siguen mandando.

### `scm_destacado_solicitado_funcionario_v1`

Botón `Ver solicitud` (dinámico, abre Inmuebles › Destacados en portales › Por activar): URL fija `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir={{1}}`. URL de muestra: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir=destacados_pendientes.1767225600.1234.9f2c7a1e5b3d8f6a0c4e2b7d9a1f3c5e7b9d0f2a4c6e8b1d3f5a7c9e0b2d4f6a8`.

```text
Hola {{1}}, se registró una solicitud interna que requiere tu gestión.

*Tipo:* Destacado en portal
*Código del inmueble:* {{2}} ({{3}})
*Portal:* {{4}}
*Motivo:* {{5}}
*Solicitado por:* {{6}}

Para completarla, haz el ajuste en el portal y marca la solicitud como atendida en el panel.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos:

- `{{1}}` Laura
- `{{2}}` 84016
- `{{3}}` Apartamento en Cabecera
- `{{4}}` Finca Raíz · Destacado Gold
- `{{5}}` Ubicación · Oportunidad: Sí · Negociable: No (en Meta, como ejemplo, basta `Ubicación`)
- `{{6}}` Jocabeth Cantillo · Correo: jocabeth@ejemplo.com · Celular: 3001234567

### `scm_destacado_liberado_funcionario_v1`

Botón `Ver registro` (dinámico, abre Inmuebles › Destacados en portales › Historial): URL fija `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir={{1}}`. URL de muestra: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir=destacados_historial.1767225600.1234.9f2c7a1e5b3d8f6a0c4e2b7d9a1f3c5e7b9d0f2a4c6e8b1d3f5a7c9e0b2d4f6a8`.

```text
Hola {{1}}, se actualizó el estado de un cupo asignado en un portal.

*Código del inmueble:* {{2}} ({{3}})
*Portal:* {{4}}
*Nuevo estado:* Cupo liberado
*Registrado por:* {{5}}

Si te corresponde, haz el retiro en el portal para que el registro coincida en los dos sistemas.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos:

- `{{1}}` Laura
- `{{2}}` 84016
- `{{3}}` Apartamento en Cabecera
- `{{4}}` Finca Raíz · Destacado Gold, Proppit
- `{{5}}` Jocabeth Cantillo · Correo: jocabeth@ejemplo.com · Celular: 3001234567

### `scm_destacado_activado_funcionario_v1`

Botón `Ver estado` (dinámico, abre Mis inmuebles con la píldora Destacados): URL fija `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir={{1}}`. URL de muestra: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir=mis_destacados.1767225600.1234.9f2c7a1e5b3d8f6a0c4e2b7d9a1f3c5e7b9d0f2a4c6e8b1d3f5a7c9e0b2d4f6a8`.

```text
Hola {{1}}, tu solicitud interna fue atendida.

*Código del inmueble:* {{2}} ({{3}})
*Portal:* {{4}}
*Nuevo estado:* Activo, descontado de tus cupos
*Atendida por:* {{5}}

Si ya no lo necesitas, puedes liberar el cupo desde la tarjeta del inmueble en el panel.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos:

- `{{1}}` Jocabeth
- `{{2}}` 84016
- `{{3}}` Apartamento en Cabecera
- `{{4}}` Finca Raíz · Destacado Gold
- `{{5}}` Laura Gómez · Correo: laura@ejemplo.com · Celular: 3007654321

### `scm_destacados_agente_funcionario_v1`

La envía el agente de destacados (`CommercialHighlightsAgent`, `docs/destacados-agente.md`) cuando pide destacados con los cupos libres de una persona, desde el cron o desde el botón **Llenar cupos libres**. Va una por persona y por corrida, no una por solicitud:

- a **quien tiene los cupos**, siempre: su botón abre *Inmuebles › Mis solicitudes de destacado*;
- a los marcados en **Configuración › Notificaciones internas › Solicitudes de destacado del agente IA** (el encargado de destacados), si sus copias van por WhatsApp (de entrada sí): su botón abre *Inmuebles › Destacados en portales › Por activar*.

Mismas opciones que las tres anteriores (Utilidad, `es_CO`, pie `SKC SuCasa Inmobiliaria`, botón de URL dinámica).

Botón `Ver solicitudes` (dinámico): URL fija `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir={{1}}`. URL de muestra: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir=destacados_mis_solicitudes.1767225600.1234.9f2c7a1e5b3d8f6a0c4e2b7d9a1f3c5e7b9d0f2a4c6e8b1d3f5a7c9e0b2d4f6a8`.

```text
Hola {{1}}, se registraron solicitudes internas de destacado con los cupos disponibles de {{2}}.

*Solicitudes registradas:* {{3}}
*Inmuebles y portal:* {{4}}

Quedan pendientes de activar en el portal. Si alguna no corresponde, puedes cancelarla en el panel y el cupo queda disponible.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos:

- `{{1}}` Jocabeth
- `{{2}}` Jocabeth Cantillo Devoz
- `{{3}}` 35
- `{{4}}` #46061 Finca Raíz · Destacado Gold, #93136 Finca Raíz · Destacado Gold, #72667 Ciencuadras Ascendido y 32 más

## Revisión del valor por m² (precios atípicos)

Al publicar, si el valor por m² del inmueble se sale del rango del mercado (variación máxima de Configuración › Inmuebles › Revisión de precio m², 15 % de entrada), no se publica y queda una revisión en **Inmuebles › Precios atípicos** (`CommercialPriceReview`). Siempre activas; categoría Utilidad, idioma `es_CO`. El correo con el detalle (promedio y muestras) va solo a los marcados en Notificaciones internas › «Inmueble con precio por m² atípico por revisar»; el consultor/a y quien intentó publicarlo reciben aparte un correo con el valor por m² y la variación.

### `scm_inmueble_precio_atipico_funcionario_v1`

A cada marcado (gerencia). Botón `Revisar inmueble` (dinámico, abre esa revisión con su enlace firmado): URL fija `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir={{1}}`. URL de muestra: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir=precios_atipicos-12.1767225600.1234.9f2c7a1e5b3d8f6a0c4e2b7d9a1f3c5e7b9d0f2a4c6e8b1d3f5a7c9e0b2d4f6a8`.

```text
Hola {{1}}, el inmueble *#{{2}}* no se publicó porque su valor por m² se sale del rango del mercado.

*Revisión:* {{3}}.
*Intentó publicarlo:* {{4}}.
*Su consultor/a asignado es* {{5}}.

Revise las muestras y decida si autoriza la publicación, lo envía a actualizar o cita al consultor/a.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos:

- `{{1}}` Gina
- `{{2}}` 84016
- `{{3}}` Venta: $ 7.000.000/m² frente a $ 5.000.000/m² del mercado (+40 %, 8 muestras en Cabecera)
- `{{4}}` Pedro Ruiz
- `{{5}}` Laura Gómez · Correo: laura@ejemplo.com · Celular: 3007654321

### `scm_inmueble_precio_atipico_respuesta_v1`

Al consultor/a del inmueble y a quien intentó publicarlo (nunca a quien decidió). La misma plantilla avisa al consultor/a de una **muestra** que gerencia envía a actualizar desde la revisión: `{{2}}` es el código de la muestra, `{{3}}` «Actualizar el precio o el área: Arriendo $ 1.840.000 con 49,00 m²: $ 37.551/m² frente a $ 30.502/m² del sector (+23,1 %)» y el botón abre ese inmueble en Mis inmuebles (`index.php?ir=inmueble_actualizar-150980.1767225600.1234.9f2c…`). Botón `Ver revisión` (dinámico, abre esa revisión con su enlace firmado): URL fija `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir={{1}}`. URL de muestra: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir=precios_atipicos-12.1767225600.1234.9f2c7a1e5b3d8f6a0c4e2b7d9a1f3c5e7b9d0f2a4c6e8b1d3f5a7c9e0b2d4f6a8`.

```text
Hola {{1}}, se revisó el valor por m² del inmueble *#{{2}}*.

*Decisión:* {{3}}.
*Comentario:* {{4}}.

Atentamente,
{{5}}

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos:

- `{{1}}` Laura
- `{{2}}` 84016
- `{{3}}` Enviado a actualizar: corrija el precio o el área antes de publicarlo (también: «Autorizada y publicada en la página web y los portales con el precio actual», «Autorizada con el precio actual, pero no se pudo publicar (Agregue el enlace del video de YouTube del inmueble antes de publicarlo); complete lo que falta y publíquelo desde Inmuebles» o «Reunión el 16/12/2026 a las 10:00 a. m. para revisar el precio; el inmueble sigue sin publicar»)
- `{{4}}` El área privada parece mal escrita; confirma con el certificado de tradición.
- `{{5}}` Gina Torres · Correo: gina@ejemplo.com · Celular: 3001112233
