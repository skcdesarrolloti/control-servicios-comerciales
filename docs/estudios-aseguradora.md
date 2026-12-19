# Estudios de aseguradora

Reemplaza los formularios JetFormBuilder **Agregar estudio de aseguradora** y **Respuesta estudio de aseguradora** y la página de WordPress `/estudio-aseguradora/?id_estudio=`. Guarda en la misma tabla `jet_cct_estudios_aseguradoras`, así que los estudios anteriores se ven y se responden igual, y el panel inmobiliario y la hoja de cierre los siguen leyendo.

## Dónde se usa

- **Popup de la tarea › Gestión operativa › Estudio de aseguradora**. Sale en las tareas de *Arriendo* y *Arriendo o venta*, y en cualquier tarea que ya tenga estudios (con su cantidad en el botón). Desde ahí:
  - **Nuevo estudio**: aseguradora (CCT `aseguradoras`), número de solicitud, valor del canon y datos del cliente (salen de la tarea);
  - **Registrar respuesta** (mientras esté *Esperando respuesta* o *Aplazado*);
  - **Editar** (salvo desistidos); en un estudio aprobado también se quitan y se agregan documentos;
  - **Copiar enlace del cliente**, para compartirlo si el cliente lo pide;
  - el inmueble del estudio abre su **ficha interna** (la misma de la tarea; desde ella, *Ver en la página web*);
  - cada documento se abre en un popup dentro del panel;
  - **Desistir negocio** (estudio aprobado que todavía no se entrega);
  - **Ver estudio** (popup con la vista interna).
- **Actividades comerciales › Registros › Estudios** (todo el equipo o solo lo suyo, según el alcance del cargo) y **Mi portafolio › Mis estudios** (siempre solo lo de la persona). Pestañas por estado con su cantidad, búsqueda, aseguradora, consultor/a y fechas. Columna **Inmueble** (código, tipo, dirección, barrio y estado; el código abre la ficha interna). Cada fila tiene **Responder** (mientras espera respuesta o está aplazado y la persona puede abrir la tarea: abre un popup encima del listado con el mismo formulario de respuesta de la tarea, `commercial_study_respond_form`; al guardar se cierra y se recarga la tabla, sin salir de la pestaña), **Ver**, **Enlace** (copia el enlace del cliente), el enlace a la tarea y **Desistir negocio** cuando aplica.
- La ficha se abre sin la vista Inmuebles si la persona puede abrir ese estudio (el suyo, el de una tarea que ve o cualquiera si ve todo el equipo en Estudios) y el inmueble es el del estudio (`study_id` en `commercial_property_detail`).
- **`public/estudio.php`**:
  - `?e=<enlace firmado>`: el cliente, sin sesión. Va en el correo y en el WhatsApp y vence al año (`PublicStudyAccess`). Muestra el estado explicado, el avance (enviado → respuesta → entrega), los datos del estudio y su consultor/a asignado. No muestra llaves, propietario, casos ni Drive.
  - `?id=<estudio>`: el funcionario con la sesión del panel. Además ve los datos internos (llaves, caso de entrega, contrato, mandato, documentos o el Drive de los estudios anteriores y el enlace del cliente).
  - `?d=<enlace firmado de documentos>`: los documentos de la aprobación. Va en `anexos_entrega` del caso de entrega, así el botón **Ver documentos** del panel inmobiliario los muestra (antes abría el Drive). No vence y no abre la vista del estudio. Tiene la lista a un lado y un visor al otro: cada documento se ve en la misma página, sin salir del caso. El visor dibuja los PDF con PDF.js (`public/assets/vendor/pdfjs`, pdfjs-dist 4.10.38 legacy, Apache-2.0) porque el celular y la tablet no muestran un PDF dentro de un iframe (salía una carita triste); las imágenes se ven directo y sin JavaScript queda el iframe. Cada documento tiene un botón **Abrir** de tamaño táctil, aparte de la tarjeta, que lo abre en otra pestaña con un solo toque (antes era un ↗ pequeño encima de la tarjeta y en pantalla táctil se tocaba la tarjeta). Con `&ver=asegurable` (o `servicios`, `arrendatario`) abre en ese documento: así lo usa **Ver asegurable** del caso de entrega en el panel inmobiliario (`scm-admin.js`); los estudios anteriores siguen abriendo la página de WordPress. Lo abre quien hizo el estudio, quien puede abrir su tarea o quien ve todo el equipo en Estudios.
  - Los botones "Ver estudio aseguradora" de la cronología y del caso de entrega ya abren esta vista, no la de WordPress.

## Qué hace cada paso

| Paso | Estudio | Tarea comercial | Además |
| --- | --- | --- | --- |
| Nuevo estudio | `Esperando respuesta`, con creador, sucursal, cliente, `medio` de la tarea | `En estudio` / `En proceso` | Historial de la tarea. Correo y WhatsApp al cliente. Correo a quien lo hizo y a *Estudio enviado a una aseguradora* |
| Aplazado | `faltante` (obligatorio) | Sigue `En estudio` (pendiente de documentos, no postergada) | Al cliente le llega lo que falta |
| Esperando respuesta (desde Aplazado) | De nuevo en estudio | `En estudio` | Aviso al cliente |
| Rechazado | Observación opcional para el cliente | `Rechazado` / `Cerrado` | |
| Desistido | Motivo de desistimiento (Configuración › Motivos más el glosario 1463) + observación | `Desistido` / `Cerrado`, con ese motivo en `motivo_cierre` | Si se deja abierta, vuelve a `En estudio` |
| Aprobado | Inmueble, llaves, fecha posible de entrega, documentos, `estado_contrato = Por entregar`, caso y contrato | `Aprobado` / `En proceso` | Ver **Aprobación** |

Todas las respuestas avisan al cliente (correo y WhatsApp), a quien hizo el estudio y a los marcados en *Respuesta de un estudio (todos los estados)*. Solo el **Aprobado** avisa además al responsable de las entregas y a los marcados en *Estudio aprobado (solo aprobados)*, con el enlace al **caso de entrega en el panel inmobiliario**, donde se atiende (ver **Aprobación**). A los funcionarios les llega por correo (uno solo, con copias) y por WhatsApp (cada uno con su enlace a la tarea, plantilla `scm_tarea_comercial_movimiento_v1`); quien hizo el estudio y el responsable de las entregas, siempre por los dos, y los marcados, por los canales elegidos en Notificaciones internas. Quien registra la respuesta no recibe el WhatsApp de lo suyo. `estado_administrativo` de la tarea comercial nunca se toca.

### Aprobación

En una transacción, lo mismo que hacía el formulario de WordPress:

- **Documentos** (en lugar del enlace de Drive): el consultor/a sube el **asegurable** (PDF, uno), los **recibos de servicios públicos** (PDF, JPG o PNG, hasta 6) y el **documento del arrendatario** (PDF, JPG o PNG, hasta 4). Los tres son obligatorios. Se guardan como archivos firmados del panel (`StoredFileService`, `public/file.php`) y su lista en JSON en la columna `documentos` del estudio. Si la aprobación falla, se borran los archivos subidos.
- **Caso de entrega** en `tickets`: *Entrega de inmuebles* · *REVISION ANTES DE LA OCUPACION*, prioridad urgente, con propietario, llaves, consultor/a de la entrega (quien aprueba), fecha posible y el enlace de los documentos (`anexos_entrega`). Se asigna al **responsable de las entregas**.
- **Contrato** en `contratos_arrendamiento`: `No asignado`, `Por entregar`, con aseguradora, solicitud, servicios públicos, medio y los datos del inmueble.
- **Inmueble** (CCT y post de WordPress): `En proceso de cierre`, con `id_estudio_aseguradora` e `id_contrato_arrendamiento`.
- Historial del caso de entrega, de la tarea y del inmueble.
- Correo al responsable de las entregas y a *Estudio aprobado: caso de entrega creado*. Correo al propietario avisando la revisión antes de la ocupación.
- Los avisos de la aprobación abren el **caso de entrega en el panel inmobiliario** (`ServicesCaseLink`, base `INMOBILIARIO_URL`), no la tarea comercial: el correo (uno solo, con copias) con el botón **Ver caso de entrega** (`?scm_case=<caso>`, sin autologin) y **Ver estudio**; el WhatsApp del responsable y de los marcados con la plantilla de caso asignado del panel inmobiliario, `scm_caso_asignado_v1` (ya aprobada; seis variables: nombre, número del caso, `Revisión antes de la ocupación (estudio #57 aprobado): Apartamento en Manga (código 9001)`, `Entrega de inmuebles`, `No asignado` y el responsable), con el enlace individual firmado que inicia su sesión allá (`?scm_case=CASO.VENCE.funcionario.ID_EMPLEADO.FIRMA`, la misma firma que `PublicCaseAccess::staffReference` del inmobiliario). Se firma con `INMOBILIARIO_APP_SECRET` o, sin él, con `APP_SECRET`: debe ser igual al `APP_SECRET` del panel inmobiliario.

### Desistir el negocio

Copia de `ClosingSheetDesist::desist` del panel inmobiliario (el JetForm *Desistir negocio*). Pide motivo (el glosario 1463 *Razón de desistir*, como el panel inmobiliario, más los **Motivos de desistimiento** de Configuración › Actividades comerciales › Motivos), observación opcional y confirmación:

- el contrato `No asignado` queda `Desistido` (con su historial);
- el inmueble vuelve a `En borrador`;
- el estudio queda `Aprobado` con `estado_contrato = Desistido`;
- el caso de entrega se cierra (`Cerrado`, `estado_administrativo = Desistido`, como el formulario);
- la tarea comercial queda `Desistido` / `Cerrado`, con el motivo elegido en `motivo_cierre` y su `fecha_cierre` (Reportes › Motivos de cierre).

Con **Cambio de inmueble** el estudio vuelve a *Esperando respuesta* y la tarea a *En estudio*, para aprobarlo con otro inmueble. Si el contrato ya tiene número, se desiste en *Contratos de arrendamiento* del panel inmobiliario (**Marcar desistido**). La hoja de cierre pasa a *Desistida* sola (sincronización del panel inmobiliario). Avisa a quien hizo el estudio, al responsable de la entrega y a *Negocio desistido desde un estudio*.

## Mejoras frente a los formularios de WordPress

- Un estudio ya respondido no se vuelve a aprobar: el formulario creaba otro caso y otro contrato cada vez que se enviaba.
- Solo se aprueban inmuebles públicos o en borrador **y con propietario** (sin propietario el formulario aprobaba sin crear nada).
- Todo en una transacción: si algo falla, no queda nada a medias.
- El responsable del caso de entrega se elige en Configuración (estaba fijo en el formulario, también en el texto del caso) y los avisos internos en Notificaciones internas (eran correos fijos).
- Quien responde ya no reemplaza a quien hizo el estudio (`id_empleado`).
- Aplazado deja la tarea abierta *En estudio*: antes la mandaba a postergadas.
- El historial de la tarea dice qué pasó (el formulario lo dejaba vacío) y los enlaces ya no van a la página de tickets anterior.
- El cliente recibe WhatsApp además del correo, y un enlace propio para seguir su estudio.
- Los documentos se suben al panel en lugar de pegar un enlace de Drive (que podía quedar privado o vacío), son obligatorios y se ven dentro del panel y en el caso de entrega.
- Al editar, si ya hay caso y contrato, se les corrige también aseguradora y número de solicitud.

## Puesta en marcha

- Crear la columna de documentos: `php bin/add-study-documents-field.php` (muestra el plan) y `php bin/add-study-documents-field.php --aplicar`. Mientras no exista, el panel no deja aprobar estudios y dice qué correr.

## Configuración

- **Configuración › Actividades comerciales › Estudios**: responsable de las entregas. Sin elegir, se usa quien atendió la última entrega creada desde un estudio.
- **Configuración › Notificaciones internas › Estudios de aseguradora**: estudio enviado, respuesta, aprobado y negocio desistido.
- Las plantillas de WhatsApp (11 y 12) están en `docs/plantillas-whatsapp-tareas-comerciales.md`, siempre activas.

## Permisos

- Pestaña **Estudios de aseguradora** (`estudios`), grupo Actividades comerciales, con alcance *Solo sus estudios* / *Estudios de todo el equipo*.
- Acciones (grupo *Estudios de aseguradora*): `estudio_crear` (crear y editar), `estudio_responder`, `estudio_desistir`. Los cargos sin configurar las tienen; en los cargos con permisos ya guardados hay que marcarlas.

## Pendiente

- **Crear mandato** desde el estudio aprobado (botón en Gestión operativa): fase siguiente.

## Pruebas

`tests/Unit/CommercialStudiesTest.php` y el recorrido en navegador `node tools/check-commercial-studies.cjs <node_modules>` con `php -S 127.0.0.1:8776 -t .`.
