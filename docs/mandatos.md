# Contratos de mandato en el panel comercial

El mandato ya se hace completo en el panel: crear, editar, revisión del propietario y firma digital (eSignatures). Los
formularios de WordPress (`formularios/`) siguen funcionando sobre la misma tabla mientras se dejan de usar.

## Flujo en la tarea

Tarea → cotización → estudio de aseguradora → cierre → **contrato de mandato** → hoja de cierre. En el popup de la tarea,
**Gestión operativa › Contrato de mandato** muestra los mandatos de la tarea (los creados desde ella, los de sus estudios y
los de su inmueble) con su revisión y sus acciones:

1. **Nuevo mandato**: el formulario por pasos (contrato y propietarios, inmueble, valores, garantías, condiciones). Trae
   el inmueble de la tarea o del estudio aprobado y su propietario; enlaza el estudio aprobado.
   - Cada propietario y la copropiedad preguntan **"¿Ya está registrado?"** (como `formularios/comun/js/propietario_registrado.js`):
     **Sí, buscarlo** muestra el buscador y carga su ficha (si se cambia un dato, también se actualiza en la ficha);
     **No, es nuevo** deja los datos en blanco y se registra al guardar. Si el documento escrito ya existe, avisa y
     ofrece **Usar ese propietario** (al guardar nunca se duplica un documento). Los datos se ven después de elegir.
   - **País** obligatorio: se toma de la ficha sin importar mayúsculas ni tildes ("Estados unidos" = "Estados Unidos")
     o por su indicativo; sin país, Colombia.
2. **Revisión del propietario** (opcional): se le envía el contrato (correo y WhatsApp); deja observaciones o lo aprueba.
3. **Hoja de cierre**: botón **Crear hoja de cierre** / **Hoja de cierre #N** en cada mandato (Mandatos, Mis mandatos y
   la ventana de mandatos de la tarea) y en Gestión operativa de la tarea (solo si la tarea ya tiene mandato). Se hace en
   el panel inmobiliario; ver **Hoja de cierre** más abajo.
4. **Editar**: corrige lo que pidió el propietario. Si ya estaba enviado a firma y la hoja de cierre sigue aprobada,
   actualiza el contrato en eSignatures; si no, queda para **Reenviar a firma**.
5. **Enviar a firma**: solo cuando **la hoja de cierre está aprobada** (`Aprobada`, o `Realizada` si ya tiene contrato
   de arrendamiento). Si falta, cada mandato lo dice ("Para enviar a firma falta") y el servidor no lo envía
   (`CommercialMandatesService::signBlockers`). La revisión del propietario no es obligatoria: si no la aprobó, solo se
   advierte (`reviewNotice`). Crea el contrato en eSignatures o modifica el mismo.
   **Reenviar a firma** solo aparece cuando hay cambios que no llegaron a eSignatures (`firma_pendiente` en
   `scm_mandato_revision`).
   **Editar** un mandato ya enviado a firma actualiza solo ese mismo contrato en eSignatures (los firmantes conservan su
   enlace; solo se les reenvía si cambió su correo o celular). Si la hoja de cierre no está aprobada, queda para
   **Reenviar a firma**. Los mandatos enviados por Make (antes del panel) no tienen `id_esignatures`: editar no los
   actualiza y el mensaje lo dice; con **Reenviar a firma** se envía uno nuevo y el anterior se anula a mano en eSignatures.
   Al modificar el mismo contrato, los campos de texto se actualizan solos (siguen como `{{campo}}` en el texto), pero las
   tablas (`tabla_propietarios`, `tabla_acuerdos`) quedaron escritas en el texto al crearlo. Por eso se reemplazan ahí
   (`POST contracts/{id}/content`, `MandateSignature::refreshTables`) y se comprueba que quedaron. Si no se puede, se crea
   un contrato nuevo y se anula el anterior.
   **ANEXO 3 (titularidad)**: si algún propietario no es *Propietario pleno* (nudo propietario, poseedor, tenedor,
   usufructuario, leasing, apoderado, herencia…), el contrato lleva el anexo «Declaración sobre la titularidad del
   inmueble, legitimación, autorización, garantías e indemnidad» (`MandateTitleAnnex`), con una tabla de quiénes no son
   propietarios plenos y su calidad. Va en el campo `{{anexo_titularidad}}` (Markdown, como las tablas), en su propia
   línea antes de la casilla final «Por la presente reconozco…»; si todos son plenos, el campo queda vacío y no se ve.
   Cada plantilla de eSignatures debe tener ese campo (Configuración › Contratos de mandato › insertar campo): mientras
   una no lo tenga, el panel no lo envía y esa plantilla sale sin anexo. El formulario avisa del anexo al elegir la calidad.
6. Al firmar todos, eSignatures avisa al panel: el mandato queda **Firmado** con su PDF.

Lo mismo se hace desde **Registros › Mandatos** (y Nuevo mandato sin tarea, escribiendo el código del inmueble).

## Mandato de un inmueble ya arrendado (sin todo el proceso)

Cuando el inmueble ya tiene contrato de arrendamiento y hay que hacerle el mandato (por ejemplo, **cambió el
propietario**), no se pasa por tarea, cotización, estudio ni hoja de cierre:

- La tarjeta del inmueble (Inmuebles) muestra el botón **Mandato de inmueble arrendado** si el inmueble tiene un contrato
  en `wp_jet_cct_contratos_arrendamiento` que está o estuvo activo: `Entregado`, `Vigente`, `Por recibir`, `Recibido` o
  `Finalizado` (`CommercialMandatesRepository::LEASE_STATES`). `Por entregar` no cuenta: ese negocio sigue en curso y va
  con su hoja de cierre.
- Abre el mismo formulario con el inmueble fijo, sus datos, su **propietario actual** (por eso primero se hace el cambio
  de propietario) y el canon y la administración del contrato.
- Al guardar, el mandato queda marcado con ese contrato (`contrato_arriendo` en `scm_mandato_revision`, columna que se
  crea sola) y el panel lleva a **Mis mandatos** con ese mandato. Ahí se puede enviar al propietario (opcional) y
  **enviar a firma sin hoja de cierre** (`signBlockers`); los listados dicen "Inmueble ya arrendado · contrato #N" y no
  ofrecen crear hoja de cierre. El historial del inmueble lo anota.
- Permiso: **Mandatos: hacer el mandato de un inmueble ya arrendado** (`mandato_inmueble_arrendado`), que tienen por
  defecto los cargos con *crear y editar el contrato de mandato*; se puede quitar en Permisos. El servidor revisa el
  permiso y el contrato de arrendamiento al abrir el formulario y al guardar.
- Si el mandato ya se hizo con **Nuevo mandato** (sin el botón de la tarjeta), el listado y la tarea muestran
  **Ya arrendado: sin hoja de cierre** cuando el inmueble tiene uno de esos contratos, el mandato no está firmado y no
  tiene hoja de cierre empezada (`commercial_mandate_mark_leased`, `CommercialMandateFormService::markLeased`). Pide
  confirmación, lo marca con el contrato, anota el historial del inmueble y deja enviarlo a firma. Con la hoja de cierre
  ya empezada se sigue con ella.

El formulario es copia de `formularios/crear-mandato` (mismos campos y cálculos: comisión, garantía inmobiliaria,
garantía de servicios con préstamo en más de 4 cuotas, cláusula penal, Berkley y Seguros mundial). El servidor recalcula
el crédito de la garantía (`MandateCalculator`) y lo guarda en `wp_jet_cct_creditos`, como el formulario de WordPress.

## Configuración en el servidor

- `.env` del panel: `ESIGNATURES_TOKEN` (el token secreto de eSignatures) y `ESIGNATURES_TEST=false`. Lo leen el panel y
  los formularios de WordPress (`formularios/comun/conexion.php`).
- Webhook de eSignatures (panel de eSignatures › API): `https://sucasainmobiliaria.com.co/dashboard-comercial/public/esignatures-webhook.php`.
  El de WordPress (`/formularios/comun/webhook_esignatures.php`) también sirve: los dos actualizan la misma tabla.
  Los avisos de contratos que no son mandatos y traen `metadata` `inventario:ID` o `acta:ID` (inventario y acta de entrega
  del panel de servicios inmobiliarios) se reenvían con su firma a `{INMOBILIARIO_URL}/esignatures-webhook.php`; para eso el
  webhook de la cuenta debe ser el de este panel (no el de WordPress) y `INMOBILIARIO_URL` debe estar en el `.env`.
- Columna `id_ticket` del mandato (tarea de donde se creó): `php bin/add-mandate-task-field.php --aplicar`. Sin ella, la
  tarea encuentra sus mandatos por el estudio y el inmueble.
- Plantillas, título, roles y representante legal están fijos en `MandateSignature` (como `esignatures_config.php`).
  Título como lo enviaba Make: `CONTRATO DE MANDATO #<mandato> PARA LA ADMINISTRACION DEL INMUEBLE #<código>`.
- **Contract owner** en eSignatures: quien creó el mandato (`assigned_user_email`, su correo). Debe ser usuario de la cuenta
  de eSignatures; si no lo es, el contrato se envía igual, sin dueño (queda en el log).

## Hoja de cierre

No es una copia: el panel comercial abre las páginas del panel inmobiliario (`control-servicios-inmobiliarios`) en una
ventana propia, con `embed=1` (sin su barra superior). Esas páginas crean, revisan los servicios, aprueban, editan,
desisten e imprimen la hoja. Así se comparten con el panel inmobiliario, y lo que se cambie allá se ve aquí sin tocar
este panel:

- los permisos de cada cargo para la hoja (*Añadir* / *Editar hoja de cierre*, revisión de servicios, aprobar, desistir),
  que se marcan en **Permisos del panel inmobiliario**;
- las políticas de la lista de chequeo y los archivos obligatorios (**Configuración hoja de cierre** de allá);
- **Notificaciones internas** de allá (*Hoja de cierre creada*, *por responder*, *respondida*, *Negocio desistido*) y sus
  plantillas de WhatsApp;
- la carpeta de documentos, el borrador automático y el estado que se refleja en el mandato (`estado_hoja_cierre`,
  `id_hoja_cierre`), que es lo que exige **Enviar a firma**.

**Listados:** **Registros › Hojas de cierre** (todo el equipo, con filtro por consultor/a) y **Mi portafolio › Mis cierres**
(las hojas que hizo la persona, por `id_empleado` exacto). Tienen pestañas por estado, búsqueda por hoja, mandato,
inmueble, dirección, propietario o arrendatario, la **tarea** relacionada (abre su ventana) y los botones **Abrir hoja**,
**Editar** y **Desistir** (solo en los estados que lo permiten allá) e **Imprimir**. Editar abre el formulario de la hoja;
Desistir e Imprimir abren la hoja y pulsan allí su botón, así que aplican los permisos del panel inmobiliario. Es la vista `cierres` de Permisos, con alcance
*solo sus hojas* o *todo el equipo* (`ClosingSheetsListing`, solo lectura de `wp_jet_cct_cierres`).

Cómo funciona (`MandateClosingSheet`, `public/hoja-cierre.php?mandato=ID`):

- `?mandato=ID`: revisa que la persona pueda abrir ese mandato (`canOpen`) y tenga la acción `mandato_hoja_cierre`;
- `?numero=HOJA` (desde los listados): la hoja debe ser de la persona, salvo que vea todo el equipo en `cierres`;
- sin hoja, o si la última está **Desistida**: `hoja-cierre.php?id_contrato=<mandato>` (lo demás lo toma del mandato);
- con hoja: `hoja-cierre-ver.php?numero=<hoja>`, desde donde se revisa, aprueba, edita o desiste;
- al guardar allá, la página avisa (`scm-closing-sheet-saved`) y, al cerrar la ventana, se actualiza el listado o la tarea.

Los dos paneles están en el mismo dominio y usan la misma sesión (cookie `scm_sess`), así que no se vuelve a iniciar
sesión. Si la ventana pide iniciar sesión, se entra una vez con el mismo usuario. Va en el `.env`:
`INMOBILIARIO_URL=https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public`.

## Revisión del propietario

- **Actividades comerciales › Registros › Mandatos** (y **Mi portafolio › Mis mandatos**): todos los mandatos de
  `wp_jet_cct_contrato_mandato`, con el estado del mandato (No enviado / Enviado a firma / Firmado) y el de la revisión
  del propietario. **Ver** abre el mandato en un popup.
- **Página del mandato** `public/mandato.php`:
  - `?m=<enlace firmado>`: la ve el **propietario** sin iniciar sesión. Lee el contrato por secciones (propietarios,
    inmueble, copropiedad, servicios, canon y comisión, garantías, condiciones), deja **observaciones** en la sección que
    deba cambiar (o un comentario general) y, cuando todo está correcto, **aprueba** el contrato. El enlace vence a los
    120 días.
  - `?id=<mandato>`: la ve el **equipo** con la sesión del panel. Muestra lo mismo, más el enlace del propietario
    (Copiar), **Enviar al propietario por correo y WhatsApp**, la respuesta a cada observación (y marcarla resuelta) y el
    enlace al panel para editarlo o enviarlo a firma.
- **Contrato completo**: la página siempre muestra el contrato completo (cláusulas y anexos) tal como se enviará a firma,
  lleno con los datos del mandato (`MandateContractText`). El texto se lee de la plantilla vigente en eSignatures
  (`GET /api/templates/{id}/content`) y se guarda una hora en `storage/data/mandatos-plantillas/`; si eSignatures no
  responde, se usa la última copia o la de `resources/mandatos/` (`por-defecto.md`, `berkley.md`, `seguros-mundial.md`).
  Cambiar el texto en eSignatures basta: en máximo una hora se ve aquí.
- La página del propietario **es el contrato completo**: los datos ya están en el Anexo 1, así que no se repiten en
  tarjetas. Debajo, **Observaciones**: el propietario elige la sección (propietarios, inmueble, copropiedad, servicios,
  canon y comisión, garantías, condiciones o comentario general) y escribe; las respuestas salen ahí mismo. Si una
  plantilla no se pudiera leer, la página vuelve a mostrar los datos por secciones.

## Editar las plantillas (Configuración › Actividades comerciales › Contratos de mandato)

Solo administradores. La pestaña tiene **Abrir el editor de plantillas**, que abre `public/plantillas-mandato.php` en otra
pestaña: un **editor visual** como el de eSignatures (hoja, negrita, cursiva, títulos, alineación, tablas con filas y
columnas, **Insertar campo** como etiqueta verde, deshacer, y **Ver código** para el Markdown). Lee el texto vigente de
las tres plantillas (Por defecto, Berkley, Seguros mundial) y guarda la que se está viendo (`MandateTemplateEditor`,
`POST /api/templates/{id}/content`; sección `plantillas_mandato` de Configuración):
- `mandate-template-editor.js` pasa el Markdown de eSignatures a la hoja y de vuelta sin perder las marcas `{"…"}` de
  cada línea (alineación, casilla de aceptación) ni las tablas; probado ida y vuelta con las tres plantillas reales.
- **Vista previa con datos vacíos** muestra cómo queda en la página del propietario.
- Al guardar: hay que confirmar que aplica a todos los contratos nuevos; si la plantilla cambió en eSignatures desde que
  se abrió, no se guarda; un `{{campo}}` que el panel no llena se rechaza; quitar campos pide confirmarlo.
- La versión anterior queda en `storage/data/mandatos-plantillas/historial/` (quién y cuándo, últimas 30) y se puede
  cargar de nuevo en el editor; la copia de la página del mandato se renueva de una vez.
- Los contratos ya enviados a firma no cambian.
- En el panel, cada mandato tiene **Revisión del propietario**, **Ver contrato** y **Vista pública** (lo que ve el
  propietario con su enlace: `mandato.php?id=…&como=propietario`, sin marcarlo como visto ni dejar escribir); el popup
  cambia entre las tres vistas.
- La aprobación guarda una huella del contenido: si el mandato cambia después, queda en **"Cambió después de aprobar"** y
  hay que enviárselo otra vez. No se puede aprobar con observaciones pendientes.
- La revisión es opcional: se puede enviar a firma sin ella (el panel solo lo advierte). Lo obligatorio es la hoja de
  cierre aprobada, que los formularios de WordPress (`formularios/enviar-mandato`) no validan: conviene dejar de usarlos.

## Enlace para el listado de mandatos de WordPress (mientras se migra)

Botón **"Revisión del propietario"** en el listado de JetEngine (`%_ID%` es el id del mandato):

```
https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?tab=mandatos&abrir_mandato=%_ID%
```

Abre el panel en Mandatos con el popup de ese mandato (pide iniciar sesión si hace falta y vuelve ahí). Alternativa sin
el panel alrededor: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/mandato.php?id=%_ID%`.

## Permisos

- Vista **Contratos de mandato** (`mandatos`), con alcance: solo sus mandatos (por `id_empleado`) o todo el equipo.
  Los cargos ya configurados en Permisos deben marcarla.
- Acciones (grupo **Contratos de mandato**): `mandato_crear` (crear y editar), `mandato_enviar_revision`,
  `mandato_responder_observaciones`, `mandato_enviar_firma` y `mandato_hoja_cierre` (abrir y crear la hoja de cierre;
  lo que cada cargo puede hacer dentro de la hoja lo deciden los permisos del panel inmobiliario).

## Avisos

- Al propietario (cada uno de los del mandato, salvo que haya bloqueado el canal en su ficha): correo y WhatsApp con el
  enlace.
- Al equipo (**Configuración › Notificaciones internas › Contratos de mandato**; quien creó el mandato siempre):
  `mandato_revision_enviada`, `mandato_observaciones` y `mandato_aprobado`.

### Plantilla de WhatsApp (crear en Meta)

- **Nombre:** `scm_mandato_revision_propietario_v1`
- **Idioma:** Español (Colombia) `es_CO` · **Categoría:** Utilidad
- **Cuerpo:**

```
Hola {{1}}, preparamos el contrato de mandato #{{2}} de su inmueble {{3}} para que lo revise antes de la firma digital.

Si algo debe cambiar, puede dejar sus observaciones en el enlace; si todo está correcto, puede aprobarlo ahí mismo.

*Su consultor/a asignado es* {{4}}.

*Construimos confianza, protegemos su patrimonio.*
```

- **Ejemplos:** `{{1}}` Lilia Granados · `{{2}}` 629 · `{{3}}` Cll 30 No 19-30 (código 28355) ·
  `{{4}}` Monica Acuña Barrios · Correo: skconsultorinmobiliario@gmail.com · Celular: 3107545514
- **Botón** de URL dinámica, texto **"Revisar contrato"**:
  - URL: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/mandato.php?m={{1}}`
  - Muestra: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/mandato.php?m=629.1795000000.3f6c1a9e0b7d4c2a8e5f1b3d7a9c0e2f4b6d8a1c3e5f7092b4d6f8a0c2e4b6d8`

### Plantilla de WhatsApp al consultor/a (crear en Meta)

Cuando el propietario deja una observación o aprueba el contrato, le llega a quien creó el mandato (y a los elegidos en
**Notificaciones internas › Contratos de mandato**), además del correo. Cada uno recibe su enlace individual firmado
(`PublicMandateAccess::staffLink`): inicia su sesión y abre el mandato en el panel (`index.php?mandato=…`).

- **Nombre:** `scm_mandato_respuesta_propietario_v1`
- **Idioma:** Español (Colombia) `es_CO` · **Categoría:** Utilidad
- **Cuerpo:**

```
Hola {{1}}, el propietario {{2}} respondió la revisión del contrato de mandato #{{3}} del inmueble {{4}}.

Detalle: {{5}}.

Ábrelo en el panel para revisarlo y continuar con la firma.

*Construimos confianza, protegemos su patrimonio.*
```

- **Ejemplos:** `{{1}}` Monica · `{{2}}` Ana Leyda Blanco Ortega · `{{3}}` 648 ·
  `{{4}}` Cra 80 # 15-164 torre 10 apto 139 (código 152289) ·
  `{{5}}` Dejó una observación en Canon y comisión: «El canon acordado es 1.700.000»
  (o: `Aprobó el contrato. Ya puede enviarse a firma`)
- **Botón** de URL dinámica, texto **"Abrir mandato"**:
  - URL: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?mandato={{1}}`
  - Muestra: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?mandato=648.1795000000.123.3f6c1a9e0b7d4c2a8e5f1b3d7a9c0e2f4b6d8a1c3e5f7092b4d6f8a0c2e4b6d8`

## Tablas propias (se crean solas al primer uso)

- `wp_scm_mandato_revision`: envíos al propietario, primera vez que lo abrió y aprobación (con la huella).
- `wp_scm_mandato_observaciones`: observaciones del propietario por sección y la respuesta del equipo.

## Formularios de WordPress (`formularios/`)

Ya no tienen contraseñas en el código: `comun/conexion.php` toma la base de datos (DB_*) y `ESIGNATURES_TOKEN` del
`.env` del panel (`public_html/dashboard-comercial/.env`). Cuando el equipo deje de usarlos, se pueden apagar.
