# Control de Servicios Comerciales

Panel PHP para consultar y gestionar tickets por `estado_comercial`, administrar la visibilidad y las acciones por cargo, y operar el calendario del equipo comercial.

## Alcance

- Tickets abiertos, postergados y cerrados.
- Las 23 categorías comerciales definidas en `CommercialStatusCatalog`.
- Búsqueda por ticket, asunto, solicitante, responsable e inmueble.
- Cambio de estado y reasignación con registro en el historial del ticket.
- Análisis con asistente MiniMax desde el popup de cada tarea, usando tarea, inmueble, historial, respuestas, seguimientos, notas y la gestión operativa de la tarea (cotizaciones, estudios de aseguradora, contratos de mandato y hoja de cierre, solo lo que el cargo puede ver): ubica la tarea en su etapa del flujo y propone el siguiente paso. Los análisis se guardan de forma compacta, con máximo 3 por tarea y máximo 1 nuevo por día.
- Permisos de vistas y acciones por cargo, persistidos en `wp_jet_cct_confi_sistema` bajo `control_servicios_comerciales_config`.
- Guía de estados comerciales.
- Calendario limitado por defecto a:
  - Cargo 9: Consultor de Arriendo.
  - Cargo 10: Consultor de Venta.
  - Cargo 17: Proveedor de Servicios de Consultoría Comercial Inmobiliaria.
- Login compartido con las demás aplicaciones que usan `wp_jet_cct_funcionarios` y la sesión `scm_sess`.
- Autologin opcional mediante enlace HMAC con expiración corta.

## Requisitos

- PHP 8.2 o superior.
- Extensiones `pdo_mysql`, `json`, `fileinfo` y `mbstring`.
- MySQL/MariaDB con acceso a las tablas JetEngine existentes.
- Composer para instalar dependencias de desarrollo.

## Instalación

1. Instala las dependencias:

   ```bash
   composer install --no-dev --optimize-autoloader
   ```

2. Copia `.env.example` como `.env` y completa todos los valores requeridos.

3. Configura el document root del sitio en `public/`.

4. Da permisos de escritura al proceso PHP únicamente sobre `storage/data`, `storage/logs` y `storage/uploads`.

## Estilos locales del login y dashboard

Ambas pantallas cargan `public/assets/css/tailwind.css` desde el mismo servidor, sin depender de `cdn.tailwindcss.com`. El CSS compilado se incluye en el repositorio y debe subirse junto con los archivos PHP; el servidor de producción no necesita Node.js.

Si se agregan o cambian clases de Tailwind en PHP o JavaScript, regenera el archivo antes de desplegar:

```bash
npm ci
npm run build:css
```

La configuración compartida está en `tailwind.config.cjs` y la entrada en `resources/css/tailwind.css`. Se incluyen las clases de las vistas PHP y de los elementos creados por JavaScript. Usa nombres de clase completos en las condiciones; evita construirlos concatenando fragmentos. La URL del CSS usa su fecha de modificación para renovar la caché al actualizarlo.

Las fuentes de Google, Font Awesome y SweetAlert siguen usando sus proveedores externos; este cambio elimina la dependencia externa de Tailwind.

## Añadir aviso

**Actividades comerciales → Añadir aviso** permite elegir primero **Aviso nuevo** o **Retoque de aviso**. La vista `anadir_aviso` y la acción `registrar_aviso` se administran desde **Configurar permisos**; los cargos con una configuración explícita deben tener habilitados ambos permisos. Los administradores conservan acceso total.

El formulario consulta la tarea por su número interno (`_ID`), valida que esté asignada al funcionario y comprueba su relación con el inmueble. En aviso nuevo, el barrio se elige del catálogo y determina la ruta. En retoque, barrio, ruta, tipo y categoría se obtienen del inmueble. La fecha, el funcionario y la sucursal proceden del servidor. La evidencia requiere entre una y tres fotografías de hasta 10 MB, respetando también `UPLOAD_MAX_BYTES` y los límites de PHP (`upload_max_filesize`, `post_max_size`, `max_file_uploads`). Para admitir tres archivos de 10 MB, configura al menos `upload_max_filesize=10M`, `post_max_size=32M` y `max_file_uploads=3`.

Las opciones de tipo de inmueble (`783`), categoría (`784`), promocionado por (`161`) y motivo (`940`) se consultan en `wp_jet_post_types`, filtrando `status='glossary'`. En esta instalación, `meta_fields` contiene las opciones `value`/`label` serializadas en PHP. Se deserializan sin permitir clases y se conserva la diferencia entre el valor guardado y la etiqueta mostrada. La misma fuente se usa para mostrar y validar los campos al guardar.

La ubicación GPS es obligatoria en ambos tipos. Se conserva la estructura del plugin `ubicacion-inmuebles`: historial en `wp_skc_ubicacion_inmuebles_mapa` y enlace en `wp_jet_cct_inmuebles.ubicacion_google_maps`. Se guardan los registros en `wp_jet_cct_retoques`, metadatos WordPress, historial del inmueble y respuesta del ticket. El retoque también actualiza el ticket a **En proceso / Retocando**. Cuando sí se pegó aviso, genera el reporte correspondiente con la regla original: para el empleado `2038`, `valor_aviso`; para los demás, `(valor_transporte / 2) / factor_prestacional`. Estos valores se consultan en `wp_jet_cct_confi_sistema`, nunca en el navegador. Un aviso nuevo conserva el comportamiento original, sin generar ese reporte de pago.

Los correos al funcionario y a administración se guardan en la cola compartida existente, con `project_code=control-servicios-comerciales`, `source_module=commercial_signs` y una clave única por aviso/destinatario. `SIGN_NOTIFICATION_EMAILS` permite ajustar los destinatarios administrativos. No se ejecutan envíos directos. El registro, la ubicación, los historiales y la cola se confirman en una transacción; si falla algún paso, se revierten. Las tablas implicadas deben usar InnoDB. No se invocan los antiguos hooks desde este panel para evitar duplicar sus efectos.

Si no se pegó aviso por **Arrendado**, **Vendido** o **No quiere promocion**, se conserva la despublicación y su historial en la base de datos actual: estado del inmueble en el CCT, metadatos WordPress y registro de despublicación. El panel externo anterior se retiró; este flujo no usa otra conexión de base de datos ni requiere configuración adicional de portales.

La tabla auxiliar `wp_scm_commercial_sign_requests` se crea al primer registro (requiere permiso `CREATE` en ese momento) y guarda la solicitud única para evitar duplicados. Los reintentos del mismo envío reutilizan su aviso, fotografías, contador y correos. Las instalaciones que ya tengan esta tabla siguen funcionando sin migraciones: las columnas antiguas de sincronización quedan sin uso.

La verificación aislada del módulo usa `phpunit --filter CommercialSignServiceTest`. La prueba de navegador usa la base SQLite de `tests/Fixtures/commercial-signs.php`, archivos de prueba en `output/` y la cola local; no escribe registros de producción ni envía correos. Inicia `php -S 127.0.0.1:8771 -t .` y ejecuta `node tools/check-commercial-signs.cjs` con Playwright disponible. `SCM_PLAYWRIGHT_MODULE` y `SCM_BROWSER_CHANNEL` permiten seleccionar el módulo y el navegador instalados.

## Registro desde una tarea

En el detalle de cada tarea, **Gestión Operativa** incluye **Aviso nuevo** e **Ingresar inmueble**. Ambas acciones abren el formulario dentro del mismo modal y permiten volver a la tarea. El aviso toma el número interno de la tarea y el código del inmueble, consulta sus datos y conserva el GPS y la evidencia obligatorios. La acción de aviso requiere la vista **Añadir aviso**, **Registrar avisos nuevos y retoques** y acceso al detalle de la tarea.

Los botones de inmueble y cotización dependen además del tema de la tarea (`CommercialTaskTools`, fijo en el código): **Aviso nuevo** en Captacion, Recaptacion, Retoque y Ruta; **Ingresar inmueble** en Captacion y Recaptacion; **Multimedia del inmueble** en Captacion, Recaptacion y Actualizacion; **Cotizar inmuebles** en Arriendo, Venta y Arriendo o venta. Avaluo y Retencion de contrato solo tienen los botones generales (Responder, Nota interna, Seguimiento, Postergar, Reasignar y Cerrar), que salen en todos los temas. El servidor rechaza abrir o guardar esos formularios desde una tarea de otro tema.

Los botones generales (`CommercialApiController`) avisan siempre, sin casillas, y nunca cambian `estado_administrativo`:

- **Responder**: la respuesta queda en el historial y le llega al cliente por correo y WhatsApp. Solo puede mantener el estado o pasarlo a otro estado activo (postergar y cerrar tienen su botón). Su botón **Ver respuestas guía** abre la ventana de guías con el estado elegido en la lista. Encima del mensaje, **Inmueble #código** agrega el enlace de la ficha del inmueble de la tarea (`/inmuebles/inmueble-código`), **Otro inmueble** pide otro código y **Enlace web** pide una dirección `https://`, ambos en un popup propio del panel (`askLink`, no `prompt` ni SweetAlert) que se cierra sin cerrar la tarea. La **ficha del inmueble** siempre es la interna (`data-commercial-property-detail`, `commercial_property_detail`), en la tarea, avisos y calendario; el enlace a la página web solo está dentro de la ficha («Ver en la página web»). Sin la vista Inmuebles, la ficha se abre desde una tarea que la persona ve y que es de ese inmueble (`ticket_pk`), o si el inmueble está a su cargo (`id_funcionario`); en ese caso la ficha no muestra destacados ni portales, porque solicitar, cancelar y liberar cupo piden la vista Inmuebles. Detalles & Contacto muestra el SLA real de la tarea (`CommercialSlaService::decorateTicket`). Cerrar la tarea va solo en Gestión Operativa (el pie de la ventana solo la cierra). En Detalles & Contacto, el botón **WhatsApp** abre el chat con el mismo número al que salen los avisos (`celular_wsp` o el celular, con su `indicativo`, `CommercialCallsNotifier::phone`). En la **cronología**, cada respuesta, seguimiento o nota tiene **Editar** (hasta 2 veces, dentro de la tarjeta, queda marcada «Editada» y no se le reenvía al cliente) y **Eliminar** (confirmación del panel y una nota interna de constancia con quién, cuándo y qué decía, que no se edita ni se borra). Solo su autor (`id_empleado` exacto) o un administrador, con el permiso `historial_editar`; los mensajes del cliente no se tocan (`CommercialTimelineEditor`, `commercial_timeline_edit` / `commercial_timeline_delete`). Editar necesita los campos `veces_editada` y `fecha_edicion`: `php bin/add-timeline-edit-fields.php --aplicar`. Los enlaces de inmuebles de los mensajes abren la ficha interna.
- **Nota interna**: solo para el equipo; no avisa a nadie.
- **Seguimiento**: revisión interna de la tarea (coordinación ↔ consultor/a: qué pasó, en qué va), con evidencias. El cliente no lo recibe ni lo ve en su enlace. Si lo registra otra persona, le llega al consultor/a asignado por correo y WhatsApp (`scm_tarea_comercial_seguimiento_v1`), más las copias de Notificaciones internas.
- **Postergar**: pide el motivo y la fecha para retomar: cualquiera desde mañana, sin tope (`fecha_retomar`, creada con `php bin/add-task-resume-field.php --aplicar`). Hasta ese día sale en el calendario de vencimientos (**Tareas postergadas por retomar**); ese día a las 7:00 a. m. hora Colombia (si es domingo o festivo, el siguiente día hábil) vuelve sola a **Nuevo** en `estado` y `estado_comercial` (no toca `estado_administrativo`), con una nota interna y un correo a su responsable, para que no se acumulen postergadas (`CommercialPostponedResumer`: cron diario `0 12 * * * /usr/bin/php /home/u350704768/public_html/dashboard-comercial/bin/resume-postponed-tasks.php` (12:00 UTC = 7:00 a. m. Colombia; el script revisa la hora de Colombia, domingos y festivos) y, de respaldo, al abrir el panel). Al cliente le llegan correo y WhatsApp (`scm_tarea_comercial_postergada_v1`). **Activar** borra la fecha. Las postergadas de antes, sin fecha, se reparten una sola vez con `php bin/schedule-postponed-tasks.php` (muestra el plan) y `--aplicar`: días hábiles entre dentro de un mes y dentro de 50 días (30 a 50 días, para no gastar el cupo de postergadas largas), por responsable y la más antigua primero, con nota interna (`CommercialPostponedScheduler`). Si se corre otra vez, también reparte de nuevo las que él había programado y siguen postergadas, y vuelve a postergar las que por esa fecha regresaron a Nuevo desde hoy (o `--desde=AAAA-MM-DD`) sin que un funcionario las haya tocado (no toca las que puso un consultor/a). Para deshacer el reparto y dejarlas sin fecha (se pondrá más adelante): `php bin/unschedule-postponed-tasks.php` (muestra cuántas) y `--aplicar`: las que volvieron a Nuevo por el reparto y nadie tocó regresan a Postergado sin fecha, y las que el reparto programó quedan sin fecha.
- **Reasignar**: el motivo es obligatorio; al nuevo responsable le llegan WhatsApp y correo.
- **Cerrar Tarea**: resultado final y observación; al cliente le llegan correo y WhatsApp (`scm_tarea_comercial_cerrada_v1`), salvo en Duplicado y Trasladado.

Cada lista de estado comercial muestra solo el significado del estado elegido (`CommercialStatusCatalog::descriptions`) y un botón **Guía de estados** que abre la ventana de guías en ese estado.

**Guías** (botón de Gestión Operativa, Responder y la guía de cada lista de estado) abre una ventana encima de la tarea (el JS la pasa al `<body>`; cerrarla no cierra la tarea): al elegir un estado muestra qué significa y sus **respuestas guía** (las de ese estado y las que no tienen estado), con buscador. Son las de la categoría Comercial de la tabla `jet_cct_respuesta_de_ticket` (la del Gestor de Respuestas de WordPress; `CommercialReplyGuides`); las demás categorías no se tocan. **Usar esta respuesta** la pone en Responder. Quien tiene el permiso **Respuestas guía** (`respuestas_guia_editar`, opcional por cargo en Permisos › Tareas) las crea, edita y elimina ahí mismo (`commercial_reply_guide_save` / `commercial_reply_guide_delete`, eliminar pide confirmación); también se editan en **Configuración › Actividades comerciales › Respuestas guía**.

**Ingresar inmueble** requiere **Ver detalle de la tarea** y la nueva acción **Ingresar inmuebles desde una tarea** en **Configurar permisos**. Los cargos con permisos explícitos deben habilitar esa acción. Se aplica la misma restricción de tareas asignadas que en las demás gestiones; los administradores mantienen su alcance general.

El formulario unifica los dos exports JetFormBuilder proporcionados en `resources/forms/property-entry.json`: **Nuevo inmueble** genera un código WordPress; **Completar un código adelantado** conserva el código de un inmueble existente, en borrador y asignado al funcionario (o gestionado por un administrador). No permite sobrescribir inmuebles publicados ni códigos de otros funcionarios sin acceso administrativo. Conserva los 98 campos, agrupados en secciones, y sus condiciones para recaptación, propiedad horizontal, precios, horarios, Club PPH, RNT y permutas. Las etiquetas y valores proceden de los glosarios serializados y consultas CCT en `wp_jet_post_types`; las opciones de oferta, tipo y destinación proceden de las taxonomías WordPress correspondientes. Los catálogos de ubicación conservan la dependencia país → departamento → ciudad → barrio; el barrio determina la ruta. El servidor vuelve a validar las opciones y condiciones, y calcula la antigüedad sin confiar en valores enviados por el navegador.

Se conservan los efectos de `funcion-agregar-inmueble` y `crear-reporte-captacion`: post y metadatos WordPress, registro CCT del inmueble, relaciones `941` con el funcionario y `658` con el propietario, datos del aliado PPH cuando corresponde y respuesta en el historial de la tarea. También se guarda el historial del inmueble y, para recaptaciones, su registro CCT. Referencia catastral, estrato y procedencia se guardan en sus columnas propias. El estado del inmueble queda **En borrador** y la tarea pasa a **En proceso / Por publicar**, vinculada al código y al ID CCT generados. El número de tarea, funcionario, sucursal, fecha y relaciones se resuelven en el servidor. La subida opcional del uso del suelo acepta un PDF de hasta 6 MB; las fotografías continúan en el flujo existente enlazado al terminar el registro.

**Editar, actualizar y publicar inmueble** (`CommercialPropertyOperationService`), como los formularios "Editar inmueble", "Actualizar inmueble" y "Publicar inmueble" de JetFormBuilder: abren el mismo formulario de Ingresar inmueble con todo lo guardado (`CommercialPropertyEntryService::savedValues`: metadatos del post, CCT y términos) y lo guardan con `writeProperty` (lo del hook `funcion-agregar-inmueble`), sin tocar la fecha de captación, la sucursal ni la tarea. Desde el listado, cada tarjeta muestra **Editar** y **Publicar** (en borrador) o **Actualizar** (públicos); el formulario se abre sin tarea con `operacion` y `codigo_operacion` (`scopeFromInput` → `property_scope`), que también usan sus buscadores y las fotos. Permisos: `inmueble_editar` (sale de `ingresar_inmueble`), `inmueble_actualizar` e `inmueble_publicar` (opcionales); sin alcance de todo el equipo, solo los propios. El consultor/a asignado solo se cambia con `inmueble_transferir` (`CommercialPropertyTransfer`, con su historial de traslado).
- **Editar**: también desde la tarea (si el borrador vinculado ya tiene su información, Ingresar inmueble abre Editar). No cambia el estado ni avisa.
- **Actualizar**: qué se actualizó (glosario 514), información adicional y evidencia; `fecha-actualizado`, `actualizaciones` + 1, `observacion_actualizacion`, `actualizado_por`; historial "Actualizado", `jet_cct_actualizaciones` y, si viene `id_actualizacion`, la solicitud de actualización en Actualizado. Avisa al propietario, al consultor/a y a **Notificaciones internas › Inmuebles › Inmueble actualizado**.
- **Publicar**: se guardan los datos y las fotos y después `commercial_property_publish` exige la portada y publica: post `publish`, `estado` Publico, `fecha-publicado`, `publicado-portales` = Si, `destinador-portales` = 1, CCT Publico con `fecha_publicacion`; la tarea de la captación queda Cerrada como Captado (Nueva) o Recaptado; historial "Publicado"; el mensaje de la tarea al propietario (hook `crear-reporte-publicacion`) y, si llegó por el Club PPH y aún no dio puntos, los puntos del aliado según su membresía, su historial y el fondo solidario (hook `asignar-puntos-efectivo-inmueble`, aliado fundador del fondo 703). Avisa al propietario, al consultor/a y a **Notificaciones internas › Inmuebles › Inmueble publicado**.
- **Avisos** (`docs/plantillas-whatsapp-inmuebles.md`): al publicar y al actualizar, correo y WhatsApp al propietario (salvo que bloqueó el canal) y al consultor/a asignado, a quien ingresó el inmueble (su historial de captación) y a Notificaciones internas (a estos, de entrada solo por correo; el WhatsApp se enciende en su canal); quien lo hace no recibe su WhatsApp. Al publicar, el propietario recibe el PDF de **términos y condiciones** (`PromotionTermsPdf`, con el membrete en cada hoja, servido en `public/terminos-promocion.php`) como documento del WhatsApp y adjunto al correo.

**Revisión del valor por m² al publicar** (`CommercialPriceReview`, pedido de gerencia): el formulario de publicar muestra en Precios el valor por m² del inmueble frente al promedio de la Calculadora de mercado (mismo tipo en su barrio o, con pocas muestras, en su ruta; en propiedad horizontal, sobre el área privada). Si la variación pasa del máximo (Configuración › Inmuebles › Revisión de precio m², 15 % de entrada) y no hay autorización para ese precio y área, no se publica: queda en **Inmuebles › Precios atípicos por m²** y avisa a los marcados en Notificaciones internas, que con el permiso `inmueble_precio_atipico` ven las muestras y autorizan, envían a actualizar o citan al consultor/a. Detalle en `docs/inmuebles-editar-actualizar-publicar.md` y plantillas en `docs/plantillas-whatsapp-inmuebles.md`.

**Despublicar inmueble** (tarjeta del inmueble en Inmuebles, solo públicos; permiso opcional `inmueble_despublicar` y, sin alcance de todo el equipo, solo los suyos). Como el formulario "Despublicar inmueble" de JetFormBuilder (`CommercialPropertyUnpublishService`, acciones `commercial_property_unpublish_form` y `commercial_property_unpublish`): estado (Arrendado, Desistido, Ocupado, Vendido o Vetado), motivo (glosario 343), información adicional y foto de evidencia opcional. Actualiza el post (`estado`, `fecha-actualizado`, `fecha-despublicado`, `actualizaciones` + 1, `actualizado-por-nombre`, `actualizado_por` con el `id_empleado`, `observacion-despublicacion` y `publicado-portales` = No), el CCT del inmueble, el historial (Despublicado) y `jet_cct_despublicaciones`, y avisa por correo al propietario (con su consultor/a y el acceso a su menú de propietario), al consultor/a del inmueble y a los marcados en **Notificaciones internas › Inmuebles › Inmueble despublicado**. No se ejecuta el hook `portales`: las sincronizaciones automáticas de `portales-sucasa` (Fincaraíz, Ciencuadras…) leen el estado del inmueble y lo retiran solas.

**Destacados: cupos libres y agente con IA** (`docs/destacados-agente.md`). Una solicitud pendiente de un inmueble que ya no está público no ocupa cupo y se cancela sola (estado `cancelada`, con constancia). Quien activa los destacados (`destacados_administrar`) puede **Destacar ya** desde el popup, con su cupo y sin pasar por Por activar (`commercial_highlight_now`). El agente (`CommercialHighlightsAgent`, cron `bin/highlight-agent.php --aplicar` de lunes a viernes) llena con IA los cupos libres de cada persona con sus propios inmuebles públicos, a su nombre, y le manda un resumen por correo y WhatsApp (`scm_destacados_agente_funcionario_v1`) con copia a *Notificaciones internas › Solicitudes de destacado del agente IA*. También se corre con el botón **Llenar cupos libres** de Inmuebles › Destacados en portales (persona por persona). No llena Mercado Libre ni los cupos de quien activa los destacados.

**IA en Ingresar inmueble.** El formulario tiene seis pasos: Datos, Detalles, Ubicación, Características, **Título y descripción** y Fotos y video; el título y la descripción van al final para escribirlos con todo lo demás ya lleno. `CommercialPropertyAssistant` usa la misma IA que el llenado inteligente de llamadas (MiniMax, `MINIMAX_API_KEY`):
- **Llenado inteligente** (paso Características): el funcionario dicta o escribe cómo es el inmueble y la IA llena tipo, oferta, destinación, espacios, áreas, precios, sí/no y características, solo con valores de los catálogos (lo demás se descarta). Para los alrededores y las zonas sociales también conoce lo más común en los inmuebles del barrio. Acción `commercial_property_ai_fill`.
- **Escribir con IA** (paso Título y descripción): escribe el título (máx. 80 caracteres) y la descripción con los datos del formulario en palabras (sin propietario, referencia catastral, direcciones ni datos internos) y, como referencia de estilo, títulos de inmuebles publicados en el mismo barrio o ciudad. Hasta **5 versiones por tarea** (contadas en el servidor por sesión; un intento fallido no cuenta) y **Volver a la versión anterior**. Acción `commercial_property_ai_write`.
La IA no inventa datos y todo queda editable antes de guardar. Tipo de apartamento también se elige con tarjetas.

**Ajustes del formulario.** Tipo de oferta y Destinación se eligen con tarjetas de íconos, como el tipo de inmueble. **¿Presenta aviso?** no lo elige el funcionario: el servidor lo marca «Sí» solo si el código ya tiene su aviso nuevo registrado (`CommercialPropertyEntryService::signInstalled`: `presenta_aviso = Si` en el inmueble o un registro en Avisos con `pego_aviso = Si`) y se muestra bloqueado; un inmueble registrado antes de montar el aviso queda en «No». Colombia, Bolívar y Cartagena van de primeros en sus listas (Colombia ya elegida) y el uso del suelo se sube en una zona para el PDF. El formulario se **autoguarda en el equipo** (localStorage, por tarea y código, sin las fotos) y al volver a abrirlo ofrece lo recuperado o **Empezar de nuevo**; cerrar la ventana o volver a la tarea con cambios sin guardar pide confirmación. En Captación y Recaptación la tarea ya no muestra **Multimedia del inmueble** aparte (va dentro del formulario); en Actualización sigue.

**Copropiedad y referencia catastral.** Si el inmueble pertenece a propiedad horizontal, el formulario ofrece la copropiedad, **opcional** al ingresar, editar, actualizar o publicar (no se frena el proceso si no se tienen sus datos; sin ella se guarda con el nombre del conjunto escrito): se busca por nombre o NIT (como en el mandato) o se registra con los datos básicos de la hoja de cierre (nombre, NIT, administrador, celular y correo; dirección y cuenta bancaria opcionales) en `wp_jet_cct_copropiedades` (`CommercialPropertyBuildingService`, acciones `commercial_property_building_search` y `commercial_property_building_save`). El mismo NIT (sin puntos ni dígito de verificación) o el mismo nombre reutilizan la existente. Al guardar, el inmueble queda enlazado (`id_copropiedad` en sus metadatos y en `jet_cct_inmuebles` si tiene la columna) y, si el nombre del conjunto estaba vacío, toma el de la copropiedad. Al escribir la **referencia catastral**, el formulario avisa (sin bloquear) si otro inmueble ya la tiene, comparándola sin espacios, puntos ni guiones (`cadastralMatches`, acción `commercial_property_cadastral_check`).

**Lo que ya se sabe del barrio y la copropiedad.** Cada inmueble registrado sirve para el siguiente. Al elegir la copropiedad, las zonas sociales y los horarios (mudanza, zonas comunes, gimnasio, piscina y canchas) vacíos se llenan con los del último inmueble de esa copropiedad (`buildingProfile`, acción `commercial_property_building_profile`; enlazado por `id_copropiedad` o, en los anteriores, por el nombre del conjunto). Al elegir el barrio, si aún no hay alrededores marcados, se marcan los que tiene al menos la mitad de los inmuebles del barrio que los registraron (`with_values` de las sugerencias). En ambos casos el formulario avisa de dónde salió y se puede corregir. Las características internas y externas siguen como sugerencias, sin marcarse.

**Barrio.** Se busca entre los barrios de la ciudad elegida (sin importar tildes ni mayúsculas) y, si no existe, se registra ahí mismo con su ruta (las de los barrios de esa ciudad), su ubicación (enlace de Google Maps, latitud y longitud escritas o la ubicación del equipo) y su código postal (`CommercialPropertyNeighborhoodService`, acción `commercial_property_neighborhood_save`, en `wp_jet_cct_barrios` con `cct_author_id` del funcionario). El mismo nombre en la misma ciudad no se duplica: se usa el existente. Al elegir el barrio se llenan la ruta, la latitud, la longitud y el código postal del inmueble (se pueden ajustar).

**Propietario.** El campo no carga todos los propietarios: muestra el de la tarea y permite **Cambiar**, buscar por nombre o documento (mínimo 3 caracteres; el documento también por sus dígitos) o **Registrar propietario nuevo** con los campos del formulario "Añadir propietario" de JetFormBuilder (tipo de persona, nombre, tipo de documento, documento sin puntos, expedición, sexo, representante legal si es jurídica, país con su indicativo, celular, correo, dirección, departamento, ciudad y cumpleaños opcional). `CommercialPropertyOwnerService` guarda la fila en `wp_jet_cct_propietarios` como el hook `registro-propietario-v1` (`nombre_juridico`/`documento_juridico` en "No aplica" para persona natural, cumpleaños como marca de tiempo, país tomado del indicativo, sucursal del funcionario y `cct_author_id` con su `id_empleado`). Un documento ya registrado no se duplica: se usa esa ficha sin modificarla. Buscar y registrar (`commercial_property_owner_search`, `commercial_property_owner_save`) exigen el permiso y la tarea del formulario. Los propietarios solo se registran en Propietarios (ya no se crean usuarios de WordPress). El propietario nuevo recibe el correo de bienvenida del hook, encolado en shared-notifications (`source_module=propietarios`, uno por propietario): plantilla del panel, firma del representante legal de la sucursal (si la tiene), "Su consultor/a asignado es" con quien lo registró, el acceso a su menú de propietario (`CommercialPropertyOwnerService::OWNER_PORTAL`, usuario y contraseña: su número de documento, como indica el bot de WhatsApp) y el botón de la revista. Un documento que ya estaba registrado no recibe otra bienvenida.

Los correos administrativos y del funcionario se encolan en `skc_notification_queue`, con `source_module=commercial_property_entries`, usando el worker compartido. Es un solo correo a quien ingresó el inmueble, con copia a los marcados en Configuración › Notificaciones internas › Inmueble ingresado desde una tarea (mientras no haya nadie marcado, a `PROPERTY_ENTRY_NOTIFICATION_EMAILS`), con enlaces para revisarlo en Pendientes por publicar, abrir la tarea y ver su página. La tabla auxiliar `wp_scm_property_entry_requests` guarda una solicitud única por envío y se crea al primer registro (permiso `CREATE` requerido en ese momento). Los registros de negocio, historiales, relaciones y mensajes se confirman en una transacción; los reintentos del mismo envío no crean duplicados. La corrección no usa el panel externo retirado anteriormente.

Para regenerar la definición a partir de una actualización de los exports, usa `node tools/import-property-entry-form.cjs <anadir-inmueble.json> <anadir-inmueble-por-codigo-adelantado.json>`. El importador extrae definiciones y mapas; no ejecuta HTML ni scripts de los archivos de origen. Los nombres visibles de campos y secciones (tildes, "Tarea" en vez de "Ticket", horarios con su nombre) se corrigen en `CommercialPropertyEntryService::LABELS` y `SECTIONS`, no en el JSON, para que sobrevivan a una nueva importación. Las pruebas del flujo usan SQLite y catálogos de prueba, sin crear inmuebles ni enviar mensajes en producción: `phpunit --filter CommercialPropertyEntryTest` y, con el servidor local de pruebas en el puerto `8771`, `node tools/check-commercial-property-entry.cjs`.

## Herramientas

El menú **Herramientas** del encabezado agrupa calculadoras para el equipo comercial. Como en el panel inmobiliario, cada herramienta es su propia pestaña: `?tab=simulador_ingreso_neto` y `?tab=ganancia_ocasional` (`CommercialAccessPolicy::normalizeToolTab`; los enlaces anteriores `?tab=herramientas&subtab=preaprobado` y los permisos guardados con la clave `preaprobado` siguen funcionando). Requiere la vista **Herramientas** y la herramienta habilitada en **Configurar permisos**; los cargos con configuración explícita deben habilitarlas.

**Simulador de ingreso neto del propietario** calcula lo que le queda al propietario cada mes y el crédito preaprobado al que accede, para mostrarle que puede ponerse al día con servicios públicos, administración o reparaciones sin sacar dinero de su bolsillo. Cada inmueble se simula con las tarifas de SuCasa, con la misma lógica del plugin *Calculadora de comisión, garantía inmobiliaria y seguro de servicios públicos* (`herramientas/calculadora-seguros-comisiones`): comisión sobre el canon total (canon + administración) más IVA, garantía con una aseguradora (El Libertador, Sura, Zurich…), pólizas de Berkley o Seguros Mundial y seguro de servicios públicos (hasta 4 cuotas sin intereses; desde 5, financiado con `tasa_prestamo_garantias_servicios`). Las tarifas se leen de sus filas de `wp_jet_cct_confi_sistema` (`iva`, `tasa_administracion_arriendo`, `tasa_*_seguro`, `tasa_*_servicios`, `tasa_berkley`, `tasa_seguros_mundial` y sus gastos de expedición) y el cálculo está en `CommercialNetIncomeSimulator` (PHP) y en `commercial-tools.js`. Hay un solo cálculo: con un propietario registrado se busca por cédula o NIT en los contratos Entregado o Por entregar (documento del contrato, propietarios del mandato 1 a 6 y ficha del propietario); además se cargan sus inmuebles registrados sin contrato (`jet_cct_inmuebles.id_propietario`, con `precio_arriendo` y `precio_administracion`; si la administración está incluida, el canon es el precio menos la administración; los vendidos, desistidos o vetados no cuentan), que se simulan como inmuebles nuevos, y si no tiene contratos sus datos salen de la ficha del propietario. Cada contrato llena el simulador con su canon, la administración del mandato, los meses de vigencia que le quedan, la tasa de comisión que resulta del mandato (comisión con IVA ÷ (canon + administración)) y sus coberturas (garantía y seguro de servicios); el consultor completa lo que falte, como el valor asegurado. La póliza de servicios públicos del mandato cubre todo el contrato y se paga una sola vez en `pago_servicios` cuotas desde `inicio_contrato` (`precio_mes_servicios` es el valor de cada cuota, `precio_anual_servicios` la prima y `precio_garantia_sevicios` el valor asegurado): si ya pasaron esas cuotas está pagada y no se descuenta; si no, el contrato llega con su valor asegurado y sus cuotas y se indica cuántas lleva; sin fecha de inicio se avisa que no se puede saber. Sin mandato se usan la tasa y las coberturas por defecto. Los contratos Por entregar se cargan sin canon ni datos del mandato: el consultor escribe canon y administración y se simulan como un inmueble de un propietario no registrado (sin el mínimo del 15 %); el PDF no se genera mientras algún inmueble no tenga canon. Cada contrato traído del propietario registrado descuenta como mínimo el `no_mandate_deduction` (15 %) de su canon: si la simulación da menos, la diferencia aparece como «Ajuste al descuento mínimo» en pantalla; en el PDF no se le muestra al propietario y va dentro de «Otros descuentos». La póliza de servicios públicos siempre sale en el detalle: en $0 si ya se pagó o si el inmueble no la tiene, y en ese caso con el aviso «Sin póliza de servicios públicos: este contrato no cumple las condiciones para la aprobación del crédito» (`CommercialOwnerPreapprovalService::NO_SERVICES_POLICY`). Los inmuebles agregados a mano no tienen este mínimo. Ingreso neto mensual = canon − comisión − garantía − (seguro + intereses) / 12 − otros, el promedio de los próximos 12 meses: cada cuota de la póliza se descuenta en su mes (1 pago en el mes 1, 2 cuotas en los meses 1 y 2…; de la póliza del mandato que va pagando, solo las que le faltan) y cada inmueble muestra la tabla «Lo que recibe mes a mes» (`CommercialOwnerPreapprovalService::policyInstallments` y `months`), que en el PDF suma todos los inmuebles; crédito preaprobado = ingreso neto de todos los inmuebles × los meses de política (`income_months`, 3 por defecto), la regla del liquidador de créditos de Control de Servicios Inmobiliarios. Nombre, cédula o NIT, celular y correo del propietario son obligatorios. La sección de lo que puede resolver con el crédito primero pregunta si el propietario necesita algo; solo si responde que sí se diligencia cuánto necesita para cada uso (servicios, administración, reparaciones, otros), se ve si el crédito lo cubre y sale en el PDF. Todo es editable y no se registra nada. Cada inmueble lleva la duración del contrato en meses (12 por defecto; se avisa si es menor de 12) y el plazo máximo estimado es la duración del contrato más largo menos el margen (`term_margin_months`). La configuración del crédito se lee, sin modificar, de `owner_credit_settings` en `control_servicios_config`. **Copiar mensaje para WhatsApp** arma el texto para el propietario. **Ver PDF para el propietario** envía los valores al servidor, que recalcula la simulación (`CommercialOwnerPreapprovalService::estimate`) y genera el PDF con el diseño de las actas de revisión de servicios públicos del panel inmobiliario (`CommercialOwnerPreapprovalPdf`, `ticket-completion-document.css`, `public-services-document.css` y `owner-preapproval-document.css`): membrete actual, ingreso neto y crédito preaprobado, detalle por inmueble con sus unidades (mes, meses de la póliza), lo que recibe mes a mes, lo que puede resolver con el crédito (si aplica), las condiciones enumeradas para aprobar el crédito (`CommercialOwnerPreapprovalService::CONDITIONS`) y el aviso de que no es una aprobación. Cierra con «Atentamente,» y el nombre, cargo, celular y correo del funcionario de la sesión (`CommercialOwnerPreapprovalService::signer`). El PDF se muestra primero en una vista previa dentro del panel y desde ahí se descarga.

El PDF se convierte con Chromium mediante `HtmlPdfRenderer`, igual que en el panel inmobiliario: en producción con el servicio Gotenberg del VPS (`SCM_GOTENBERG_URL`, `SCM_GOTENBERG_USERNAME`, `SCM_GOTENBERG_PASSWORD`; requiere la extensión cURL) o, si no está configurado, con un Chromium, Chrome o Edge local (`SCM_CHROMIUM_BIN` si no está en una ruta estándar). Verifica la configuración con `php bin/check-pdf-service.php`.

**Calculadora de ganancia ocasional** estima el impuesto por la venta de un inmueble: 15 % de ganancia ocasional si se poseyó 2 años o más y no es giro ordinario (con la exención de vivienda de 5.000 UVT del art. 311-1 E.T.), o renta ordinaria con la tasa que indique el consultor. La UVT es editable y debe actualizarse cada año (`CommercialToolsView::UVT`).

Pruebas: `phpunit --filter CommercialOwnerPreapprovalTest` y, con el servidor local en el puerto `8771`, `node tools/check-commercial-tools.cjs`.

## Notificaciones comerciales

La pestaña **Notificaciones** reutiliza la búsqueda, filtros por contrato y preferencias del módulo inmobiliario. Incluye propietarios activos, propietarios no activos, arrendatarios activos, arrendatarios no activos, copropiedades y Club PPH. Activos significa que tienen al menos un contrato Entregado; no activos significa que tienen un contrato Recibido y ningún contrato Entregado. Esta clasificación se valida al buscar, contar, seleccionar todos y enviar. No incluye proveedores ni selección desde archivos SIMI.

En **Configurar permisos** se puede habilitar la vista **Notificaciones comerciales** y la acción **Enviar notificaciones comerciales** por cargo. Los cargos con acceso total ven todos los contactos y envíos. Los demás solo ven contactos creados por su `id_empleado`, contactos relacionados por `id_propietario`, `id_arrendatario` o `id_copropiedad` con inmuebles/contratos asignados al funcionario y miembros de Club PPH con su `id_empleado`. La misma restricción se aplica en el servidor al buscar, seleccionar todos y enviar. Su cola solo muestra sus propios envíos.

Los mensajes van a `skc_notification_queue` con `project_code=control-servicios-comerciales` y `source_module=commercial_notifications`. Los procesa el worker global existente; no hay envíos directos ni un cron nuevo. Se respetan bloqueos por canal y preferencias de notificaciones; WhatsApp también respeta `permite_marketing_whatsapp`. El identificador del envío y un bloqueo de MySQL/MariaDB impiden duplicados ante reintentos.

La cola muestra **Creada por** (nombre, cargo al crear e `id_empleado`) y **Ver mensaje**, que consulta el texto/HTML realmente guardado, asunto, plantilla, adjunto disponible, fechas de creación/envío y último error. El correo se muestra en un iframe sin permisos de scripts. La autoría identifica al funcionario que solicitó el envío; el transporte lo ejecuta el worker. Se registra también el ID interno de usuario para nuevos mensajes. Los históricos conservan la autoría que ya tenían en `meta_json`; cuando falta se muestran como **Sin autor registrado**.

**Eliminar notificaciones comerciales (solo administradores)** figura en Configurar permisos y está ligado a **Acceso Total Administrativo**. No se puede delegar individualmente y se valida también en la API. Eliminar retira el mensaje de la cola mediante metadatos de auditoría: conserva contenido, autor, intentos y clave de deduplicación, y registra quién eliminó y cuándo. Un pendiente pasa a cancelado con una actualización atómica compatible con el claim del worker; uno en procesamiento no se permite eliminar. Un enviado conserva su estado y no se retira del destinatario. No se requieren nuevas tablas ni migraciones.

**Informe por funcionario** muestra una sola fila por `id_empleado`, con columnas de cantidades de WhatsApp, Correo y SMS, total, estados y eliminados. Conserva una sola fila aunque cambien el nombre o cargo históricos del funcionario y muestra su identidad registrada más recientemente. Permite filtrar por ID y fechas de creación (días completos de Colombia). Incluye los eliminados en el total; la columna Eliminados se solapa con los estados. Cada mensaje por canal cuenta una vez. Los administradores consultan todos los autores del módulo y los demás solo sus registros, incluso al manipular filtros. **Descargar CSV** exporta el mismo resultado agrupado con protección ante fórmulas de hoja de cálculo.

**Editar datos** aparece junto a cada destinatario para los cargos con **Editar datos de actores y registros relacionados**. Este permiso está habilitado por defecto para administradores; se puede delegar desde Configurar permisos y conserva el alcance del destinatario. Solo admite documento/NIT, nombre, correo, celular e indicativo. Para personas jurídicas se edita la razón social y NIT cuando existen, conservando los datos del representante. Copropiedades usa `copropiedad`, `nit` y `contacto`; Club PPH usa `telefono` como celular.

**País / indicativo** muestra el nombre del país y su código (por ejemplo, Colombia (+57)) desde el catálogo `jet_cct_paises`. Los países que comparten indicativo se muestran juntos, porque el actor guarda únicamente el código telefónico. Abrir el selector conserva el valor existente; los códigos sin país registrado siguen disponibles. Si falta el catálogo, se ofrece Colombia (+57). Tanto los datos actuales como la comparación muestran el país cuando se conoce. Los registros relacionados se organizan en acordeones por categoría marcada, cerrados inicialmente, con cantidades y selección individual. La comparación usa los mismos acordeones; el registro principal permanece visible.

Al abrir el editor se muestran los inmuebles, contratos de mandato, arrendamientos y cierres vinculados al actor, con ID, código o contrato, estado, dirección y datos actuales cuando están disponibles. Cada grupo indica cuántos registros contiene y permite marcarlos en conjunto o individualmente. **Ver cómo quedarán los datos** abre la comparación incluso sin editar: muestra todos los registros seleccionados con valores actuales y finales, resalta los campos que cambiarán e identifica los registros sin cambios. **Guardar cambios** aparece en el pie del editor únicamente al abrir la comparación y se oculta al volver a editar; se habilita después de revisar y marcar la confirmación, siempre que existan cambios seleccionados. Cambiar la selección obliga a confirmar nuevamente. Solo se escriben y auditan registros con cambios. Revisa todos los estados, incluidos cerrados e históricos. Solo actualiza columnas existentes y relacionadas por IDs del actor; no modifica IDs, propietarios de registros, preferencias de mensajería, información financiera ni PDFs emitidos. En mandatos respeta los seis bloques de titulares y las empresas jurídicas; los mandatos antiguos de un solo titular se resuelven por su ID principal. Si los IDs coinciden ambiguamente con otro actor, muestra la advertencia y bloquea la propagación para evitar modificar datos ajenos; sigue disponible la edición del registro principal. El JavaScript de notificaciones usa una URL versionada por el contenido del archivo para invalidar la caché al desplegar cambios.

La revisión guarda un token de un solo uso en la sesión, vinculado al usuario y válido por 15 minutos. La confirmación usa esa revisión del servidor, valida nuevamente permisos y alcance, bloquea las filas y compara sus versiones completas antes de escribir. Ante cambios concurrentes o errores revierte todas las escrituras. Las tablas deben usar InnoDB. La primera confirmación crea automáticamente `wp_scm_commercial_actor_changes` (respetando el prefijo de la instalación), donde registra funcionario, fecha, actor y valores anteriores/finales de todos los registros elegidos. La cuenta de base de datos necesita permiso de creación para esa tabla de auditoría.

Los botones superiores de WhatsApp, Correo, SMS y Todos los canales abren el editor en un popup para la selección masiva. Cada contacto tiene los mismos cuatro botones para un envío individual, sin alterar la selección masiva. La vista previa cambia por canal: el correo usa `EmailTemplate::render`, incluido el banner configurado, igual que el HTML encolado. WhatsApp incluye saludo y firma automática (nombre, cargo y celular reales del funcionario).

La confirmación de envío usa un popup con destinatarios y canales, permite volver al mensaje y muestra el progreso del encolado. Al terminar, otro popup informa mensajes encolados, sin datos válidos, omitidos por preferencias y con error, y permite abrir la cola. Los errores conservan el editor; encolado indica pendiente de envío, no entrega confirmada.

Las URLs directas de secciones sin permiso muestran una página HTTP 403 con el mensaje «No tienes permiso para entrar a esta página» y el botón «Ir al inicio». La navegación interna muestra la misma vista al recibir una denegación del servidor. El bloqueo ocurre antes de cargar los datos de la sección. El botón vuelve a la entrada del dashboard; si Inicio está deshabilitado para ese cargo, la entrada abre su primera sección permitida.

Las cuatro plantillas son `scm_marketing_generica_texto_v1`, `scm_marketing_generica_imagen_v1`, `scm_marketing_generica_documento_v1` y `scm_marketing_generica_video_v1`. Se requiere registrarlas y obtener aprobación en Meta antes del primer envío. El cuerpo conserva los parámetros de nombre, mensaje y firma, con «Atentamente,» antes de `{{3}}` y sin la frase de consultas.

Los botones individuales y las casillas del popup se deshabilitan si falta un destino válido: Email requiere correo y WhatsApp/SMS requieren celular. Todos los canales activa únicamente los disponibles. Para una selección manual, los botones masivos se habilitan si algún contacto dispone del canal. La selección de todos los resultados puede abarcar otras páginas; el servidor vuelve a comprobar cada destino y omite los inválidos por canal sin interrumpir los demás, informando la cantidad omitida.

SMS tiene un límite de aplicación de 160 caracteres, incluido el prefijo `SKC SuCasa Inmobiliaria `. Se verifica antes de enviar en navegador y servidor. El contador muestra la codificación GSM-7/Unicode y una estimación de segmentos, contando dos unidades para caracteres GSM extendidos y pares sustitutos Unicode. La estimación no sustituye la facturación del proveedor. SMS utiliza el prefijo y el mensaje escrito; el saludo y firma extensos corresponden a WhatsApp y Email.

Los contactos se consultan al abrir cada categoría, con paginación de 20. No se recalculan estadísticas de las seis categorías en cada búsqueda ni se consultan contratos por cada fila. El navegador guarda las consultas por categoría/filtros/página durante 60 segundos; Actualizar renueva los datos. Las búsquedas obsoletas se cancelan y el servidor siempre vuelve a validar destinatarios y preferencias al enviar.

Los encabezados aceptan JPG/PNG, PDF y MP4. Los límites son 5 MB para imágenes, 100 MB para documentos y 16 MB para videos, sujetos al límite `UPLOAD_MAX_BYTES` de la app y a `upload_max_filesize`/`post_max_size` de PHP. Los archivos se guardan en `storage/uploads` y se sirven mediante `public/file.php` con firma HMAC, sin acceso por nombre solamente. El correo incluye un enlace firmado al archivo. El servidor debe poder servir esos enlaces por HTTPS al worker y a Meta.

Verificación aislada, sin contactos ni envíos reales:

```bash
php tools/check-commercial-notifications.php
```

Para revisar la interfaz con datos ficticios, genera `output/notifications-preview.html` con `php tools/preview-commercial-notifications.php` y sirve el repositorio localmente en `127.0.0.1:8769`. La prueba opcional `tools/check-commercial-notifications-ui.cjs` usa Playwright/Edge y comprueba vista previa, encabezados, selección, cola, API y diseño móvil. Su API de pruebas funciona solo en el servidor CLI local con una base SQLite en memoria.

Para revisar historial, informe y permisos de eliminación usa `php tools/preview-commercial-notifications.php --audit` y `php tools/preview-commercial-notifications.php --audit --admin`. Generan vistas independientes de usuario y administrador. `tools/check-commercial-notifications-audit-ui.cjs` verifica estas pantallas y las nuevas rutas de API. Los fixtures se reconstruyen por petición; la persistencia de eliminación se comprueba en `CommercialNotificationsAuditTest`.

La misma vista de administrador incluye datos ficticios de los cuatro tipos de actor y sus relaciones. `tools/check-commercial-actor-editor-ui.cjs` verifica edición, comparación por titular y sin editar, selección individual, confirmación explícita, guardado, permisos/CSRF y móvil. Agrega `--shell` a la generación de la vista y al verificador para probar también con el dashboard completo, sus scripts y la URL versionada del JavaScript. `CommercialActorEditorTest` prueba persistencia, exclusiones, comparación sin cambios, auditoría, personas jurídicas, alcance, tokens, referencias ambiguas y rollback completo con SQLite en memoria. La API local conserva los tokens en una sesión de pruebas; reconstruye los datos por petición y nunca edita actores reales.

## Calendario comercial

Usa el mismo motor y la misma API de `calendario-actividades` que el panel administrativo (`CALENDAR_API_URL`), con contenido comercial:

- **Mi calendario / Calendario equipo**: eventos y recordatorios con vista mes/semana/día, creación simple, múltiple y recurrente, edición, traslado, cierre, pendientes vencidos e informe del día. Las tareas del calendario ya no existen en la API, por eso no hay capa ni botón de "Tarea".
- **Categorías y funcionarios**: se eligen en **Configuración → Calendario comercial** (settings `commercial_calendar_categories`, vacío = todas, y `commercial_calendar_cargos`; sin este último se usa `CALENDAR_ALLOWED_CARGOS`). Los eventos existentes conservan su categoría.
- **Vencimientos**: `commercial_calendar_due` (`CommercialCalendarService`) arma tareas atrasadas y por vencer según el SLA por tema (días hábiles de Colombia), seguimientos programados (`fecha_seguimiento`), actualizaciones de inmuebles, retoques y avisos nuevos, y llamadas de precaptación. Cada tipo exige la vista correspondiente; lo vencido antes del mes visible se acumula en el día de hoy.
- **Desde la tarea**: la tarjeta **Agenda comercial** del popup trabaja siempre con el funcionario asignado a la tarea: **Agendar cita de la tarea** crea solo citas vinculadas (`id_ticket`) en su agenda, sin pedir responsable ni cambiar los estados de la tarea, con las categorías Cita con cliente, Precaptación en campo y Captación (por nombre, `TASK_CATEGORY_PATTERNS` en `commercial-calendar-form.js`) y el título `<Categoría> · Tarea #n · Solicitante`; **Ver agenda** abre la semana del calendario propio (con flechas y Hoy) y, a quien tiene Calendario del equipo, también una pestaña con el del asignado; **Pendientes** muestra los eventos vencidos del asignado. Las citas encolan WhatsApp al funcionario y al solicitante (`commercial_calendar_cita_notify`).

Prueba de navegador con SQLite aislado y la API del calendario simulada:

```powershell
php -S 127.0.0.1:8769 -t .
node tools/check-commercial-calendar.cjs RUTA_A_NODE_MODULES
```

## Configuración

El menú **Configuración** del encabezado (solo cargos administradores) reúne toda la configuración del panel, como en el panel administrativo. Tiene seis entradas, agrupadas como el menú principal; cada grupo abre un solo popup con una pestaña por sección (`groups` en `commercial-settings.js`). Cada sección se carga y guarda con `commercial_settings_load` / `commercial_settings_save` (`CommercialSettingsService`):

| Entrada | Pestañas | Dónde se guarda |
|---|---|---|
| Permisos del panel | Vistas, subvistas, acciones y cargos visibles | `commercial_permissions`, `commercial_admin_cargos`, `commercial_employee_cargos` |
| Notificaciones internas | Quién recibe copia de cada aviso (llamadas, precaptación, cotizaciones, inmuebles, stock bajo de Material POP) y si le llega por correo, WhatsApp o los dos | `internal_admin_notifications`, `internal_admin_notifications_channels` |
| Actividades comerciales | Calendario (categorías y cargos) · Transporte por zona (zonas lejanas del reporte comercial: barrios de Ubicaciones y valor por trayecto) · Tiempos de atención · Cotizaciones (notas que ve el cliente) | `commercial_calendar_*`; `commercial_transport_zones`; `control_tickets_sla_config` (compartido con los informes de tareas); `commercial_quotes` |
| Inmuebles | Avisos en fachada · Actualizaciones · Cupos de destacados | Filas `dia-retoque-*`, `dias-atraso-aviso-nuevo`, `valor_aviso`, `valor_transporte`, `factor_prestacional`; `commercial_property_update_limits`; filas de cada portal |
| Herramientas | Calculadora de aseo · Generador UTM · Plan estratégico | Filas de la calculadora; `commercial_utm_catalog`; tablas del Gestor Estratégico |
| Promoción | Medios · Analítica web · Material POP · Banner y revista | `scm_medios`; `promotion_analytics_config`; `commercial_pop_config`; filas `banner` y `link_revista` |

Solo se configura lo que el negocio cambia. Lo técnico es fijo en el código: nombres e idioma de las plantillas de WhatsApp (`CommercialCallsNotifier::TEMPLATE_*`), los canales de los avisos de tareas y del calendario (siempre activos), las cuentas de cobro comerciales (siempre habilitadas, día límite sábado) y no contar robots ni visitas internas en la analítica.

## Autologin firmado

El autologin está desactivado por defecto. Para habilitarlo configura:

```dotenv
AUTO_LOGIN_ENABLED=true
AUTO_LOGIN_SECRET=un-secreto-aleatorio-de-al-menos-32-caracteres
AUTO_LOGIN_TTL=300
```

El enlace debe incluir `auto_user`, `auto_expires` y `auto_signature`. La firma es:

```text
hex(HMAC-SHA256("usuario|expira", AUTO_LOGIN_SECRET))
```

`auto_expires` es una marca Unix futura que no puede exceder `AUTO_LOGIN_TTL`. El funcionario también debe estar activo en `wp_jet_cct_funcionarios`.

## Asistente MiniMax

Para habilitar el botón **Analizar con asistente** en el popup de tareas comerciales, configura:

```dotenv
MINIMAX_API_KEY=tu-api-key
MINIMAX_BASE_URL=https://api.minimax.io/v1
MINIMAX_MODEL=MiniMax-M3
MINIMAX_TIMEOUT=45
```

La API key se usa únicamente desde PHP; nunca se expone al navegador.

Los análisis quedan almacenados en `wp_scm_commercial_task_analyses` (respetando el prefijo configurado en `DB_PREFIX`). La tabla se crea automáticamente cuando se usa el asistente por primera vez.

## Seguridad

- Las credenciales y secretos solo viven en `.env`, que está ignorado por Git.
- Las operaciones mutables requieren sesión, CSRF y permiso de acción por cargo.
- Los cambios de estado y responsable registran una entrada en `wp_jet_cct_historial_del_ticket`.
- La configuración comercial usa una fila separada de la aplicación inmobiliaria.
- `AUTH_ALLOW_LEGACY_PASSWORDS=true` debe usarse solo mientras existan contraseñas heredadas sin hash.

## Verificación

```bash
php -l public/index.php
php -l public/api.php
php -l src/Commercial/CommercialTaskAssistant.php
node --check public/assets/js/commercial-dashboard.js
```

Para verificar todos los archivos PHP:

```powershell
Get-ChildItem -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName }
```

## Actividades comerciales: Llamadas

El menú **Actividades comerciales → Llamadas** reemplaza los formularios "Añadir/Actualizar control de llamada" y "Crear ticket comercial con llamadas", sobre las mismas tablas (`jet_cct_cct_llamadas`, `jet_cct_tickets`). Cada llamada es una solicitud con su propio medio: al editar solo se corrigen los datos personales del contacto, y lo demás no se lee de la petición (solo se puede completar un medio vacío en llamadas antiguas). Código y presupuesto aplican a Arriendo, Venta y Arriendo o venta; el precio, a Captación y Recaptación. Si la persona vuelve por otro medio se usa **Nueva solicitud**, y el historial del contacto agrupa sus solicitudes por celular. Con medio Club PPH se pide la tarjeta del aliado; aliado y tarjeta quedan en la llamada y en la tarea, con `bandera` = No. Una llamada que merece tarea abre el formulario de la tarea en el mismo popup, y la tarea hereda el medio. Los correos y WhatsApp siempre se envían (las plantillas son fijas en el código) y salen por shared-notifications; las copias internas se eligen en **Configuración › Notificaciones internas**. Prueba de navegador: `tests/Fixtures/commercial-calls.php` en 127.0.0.1:8774 y `node tools/check-commercial-calls.cjs RUTA_A_NODE_MODULES`.

### Conversación con el cliente y avisos

`public/tarea.php` es la vista pública de una tarea: el cliente entra con un enlace firmado de 90 días (`PublicTaskAccess`), ve su conversación y escribe. Solo lee la tabla `scm_tarea_mensajes`, así que nunca muestra notas, seguimientos ni el resumen interno. Su mensaje llega al responsable y a las copias de **Configuración › Notificaciones internas**, y aparece en el historial de la tarea. Las plantillas de WhatsApp están en `docs/plantillas-whatsapp-tareas-comerciales.md` y siempre están activas.

## Actividades comerciales: Cotizaciones de inmuebles

Reemplaza el formulario JetFormBuilder "Crear cotización de inmuebles" y la página `/cotizacion-de-inmuebles/?numero=` de WordPress. Se crea desde el popup de la tarea (**Cotizar inmuebles**, acción `cotizacion_crear`): datos del cliente tomados de la tarea, buscador de inmuebles públicos con filtros y fotos, y una bandeja con los elegidos (hasta 20). Un inmueble con la actualización vencida no se puede cotizar hasta actualizarlo: la regla es la misma del control de Actualizaciones (`PropertyUpdateState`, plazos de Configuración › Inmuebles › Actualizaciones) y la tarjeta lleva a **Ir a actualizar**.

Al crearla (`CommercialQuotesService::create`, en una transacción):

- una fila en `jet_cct_cotizacion_inmuebles` con `inmuebles` serializado como lo guardaba JetEngine (el código del inmueble es el ID de su post), así la siguen leyendo el portal del cliente, reportes, destacados y el calendario;
- en esa fila, `url_cotizacion` (enlace firmado de la vista pública) y `url_pdf` (su PDF), para que el portal del cliente y los demás paneles abran la cotización nueva. Son campos del CCT (pestaña Complementarios) creados con `php bin/add-quote-link-fields.php --aplicar` (`--rellenar` llena las cotizaciones anteriores); mientras no existan, el panel no los escribe. En el panel y en la vista pública, el PDF se descarga con el loader de la marca (`SCMLoader`, `scm-loader.js`/`scm-loader.css`) mientras se genera. Las columnas de un CCT se agregan siempre así (`CctFieldInstaller`, `docs/cct-agregar-columnas.md`);
- **un registro de `jet_cct_historial_del_inmueble` por inmueble** (tipo `Cotizacion`, sin datos del cliente porque lo puede ver el propietario);
- el mensaje en el historial de la tarea con el enlace y `id_cotizacion_comercial`; la tarea pasa a **Mostrando** salvo que esté postergada o cerrada (`estado_administrativo` no se toca).

Después se genera el PDF de la cotización con Chromium (`QuotePdf`, `HtmlPdfRenderer` y el Gotenberg del VPS; hoja carta con el membrete completo de la empresa de fondo en cada hoja (`resources/assets/membrete-sucasa.jpg`), cada inmueble con hasta tres fotos, sus ventajas, la comparación en tablas de cuatro inmuebles, observaciones y notas; con más de seis inmuebles, solo la foto de portada). Se guarda en `storage/uploads/cotizaciones/cotizacion-<número>.pdf` con la huella de los datos y del diseño (`.huella`): si después cambia un inmueble o el diseño, se vuelve a generar al pedirlo, así coincide siempre con la vista en línea (si Chromium no responde, se entrega el anterior). La vista y el PDF usan Poppins como el panel (Google Fonts; el PDF cae a Noto Sans si no la descarga).

Luego sale por shared-notifications: correo al cliente con el PDF adjunto (si pesa hasta 15 MB; si no, solo el enlace) y Reply-To al asesor, y WhatsApp con el PDF como documento (plantilla `scm_cotizacion_inmuebles_v1`, en `docs/plantillas-whatsapp-tareas-comerciales.md`), ambos con el enlace firmado de `public/cotizacion.php` (`PublicQuoteAccess`, un año), y correo a quien la hizo con copia a **Configuración › Notificaciones internas › Cotización enviada a un cliente**. Respeta los bloqueos de canal de la ficha del cliente. El mismo enlace con `&formato=pdf` entrega el PDF (lo descarga Meta, el cliente con **Descargar en PDF** y el panel desde el visor); si Chromium no respondió al crearla, se genera en ese momento. `EmailQueue` pasa el `payload` (adjuntos, `reply_to`, `cc`) a la cola.

La vista pública muestra cada inmueble con su galería, datos, descripción y características, sus ventajas frente a los demás y la comparación completa (precio, administración, pago mensual, área, precio por m², habitaciones, baños, parqueaderos, estrato, antigüedad y características, con el mejor marcado; `QuoteComparison`). No muestra dirección, propietario ni llaves. Las notas finales se editan en Configuración › Actividades comerciales › Cotizaciones.

**Actividades comerciales › Cotizaciones** lista las del equipo o las propias según el alcance del cargo (`SCOPED_VIEWS['cotizaciones']`); **Mi portafolio › Mis cotizaciones** (`?portafolio=1`) muestra siempre solo las de la persona. Cada fila abre la cotización en un popup tal como la ve el cliente. Prueba de navegador: `php -S 127.0.0.1:8775 -t .` y `node tools/check-commercial-quotes.cjs RUTA_A_NODE_MODULES`.

## Actividades comerciales: Club PPH

**Registrar › Club PPH** abre el formulario de registro de aliados. Antes estaba en `actores/club-pph/registro.php`. **Registros › Club PPH** y **Mi portafolio › Mis Club PPH** listan los aliados (antes `mi-cuenta/club-pph`). El código está en `ClubPphService`, `CommercialClubPphView`, `CommercialPphApiController` (acciones `commercial_pph_*`) y `commercial-pph.js`.

- Permisos: `pph_registrar` y `pph_editar`.
- Alcance: solo sus aliados o los de todo el equipo, filtrando por `id_empleado` exacto.
- Aviso de aliado nuevo: `pph_registrado`, en Notificaciones internas.
- Secciones (subpestañas `SUBVIEWS['club_pph']`, cada una con permiso propio): Aliados, Historial de puntos, Premios otorgados y Fondo PPH (`ClubPphRecordsService`; antes las páginas del menú `mi-cuenta/menu-pph`). Respetan el mismo alcance: sin ver el equipo, solo los movimientos de sus aliados.
- Configuración de puntos: **Configuración › Actividades comerciales › Club PPH** (`ClubPphPointsConfig`), en la fila de `wp_jet_cct_puntos_pph` que comparten las demás aplicaciones.
- Plantilla de WhatsApp y fases pendientes: `docs/club-pph.md`.

## Actividades comerciales: Precaptación

El menú **Actividades comerciales → Precaptación** integra el panel suministrado en
`precaptacion/precaptaciones/precaptaciones.php`. Su adaptación está en
`src/Precaptacion/LegacyPanel.php`; usa la sesión, base de datos, permisos y cola de
notificaciones de este proyecto y no requiere cargar WordPress.

En **Configuración de Accesos**, habilitar la vista **Precaptación** y las acciones
necesarias: registrar, editar resultados, crear tickets y crear barrios/inmobiliarias.
Los cargos administrativos pueden ver el control completo; los demás solo ven y
modifican sus propias precaptaciones, identificadas por `id_empleado`.

El formulario conserva los campos de `anadir-precaptacion.json`, incluida la evidencia
fotográfica y los campos condicionales de Club PPH y competencia. **Añadir barrio** y
**Añadir inmobiliaria** crean y seleccionan el registro sin abandonar el formulario.
La comparación ignora mayúsculas, tildes y espacios repetidos; para barrios también
compara país y ciudad. Los registros existentes se reutilizan. La creación de catálogos
usa bloqueo por tabla en MySQL para coordinar solicitudes concurrentes de este módulo.

Se reutilizan las tablas CCT existentes de precaptaciones, barrios, inmobiliarias,
funcionarios, países y Club PPH, los glosarios JetEngine y las tablas de tickets e
historial del panel original. Los campos obligatorios de precaptaciones se comprueban
antes de insertar. Los correos se encolan en `shared-notifications`; no se envían desde
la petición HTTP.

Pruebas con SQLite aislado:

```powershell
php .vendor-test-junction/bin/phpunit --filter 'PrecaptacionTest|CommercialAccessPolicyTest'
php -S 127.0.0.1:8770 -t .
# En otra terminal, con Playwright disponible:
node tools/check-precaptacion-ui.cjs RUTA_A_NODE_MODULES
```

La prueba de navegador comprueba registro con fotografías, catálogos, campos
condicionales, permisos, edición y creación de tickets con reintentos. La base de datos
y los archivos de esa prueba se guardan en el directorio temporal, separados del entorno real.

## Multimedia del inmueble desde las tareas

**Crear video con fotos** abre el estudio de video (`commercial-property-video.js` y
`commercial-property-video-scenes.js`, adaptados de `creator-pieces-marketing`). Arma un video vertical
1080 × 1920:

- **Portada**: la foto de portada aclarada con el marco de la marca (o el PNG del mes), el tipo de inmueble en
  grande, la franja con el negocio y, obligatorios, la ubicación y el código. Se llenan solos con el formulario o
  con lo guardado del inmueble.
- **Contenido**: solo fotos, solo el video del recorrido, o los dos en el orden que se elija. Las fotos (hasta
  20) van sin logo, con acercamiento suave y transiciones (variadas, alegres, suaves, clásica o sorpresa). El
  video del recorrido se lee en el navegador (MP4, MOV o WebM, hasta 3 minutos), completo y sin su sonido.
- **Cierre**: la imagen de Promoción › Videos de inmuebles (general o por tipo de inmueble) o una tarjeta con el
  celular comercial (el funcionario activo con `id_cargo` = 1; si hay varios, el de su sucursal).

**Promoción › Videos de inmuebles** (menú Promoción, permiso `videos_editar`) cambia el diseño cada mes: marco PNG transparente de la
portada, colores del tipo y de la franja, aclarado de la foto, altura del texto e imágenes de cierre.
**Promoción › Banner y revista** (permiso `banner_editar`) cambia el banner de los correos y el link de la revista.

La música está en `public/assets/audio/musica/<estilo>/` (Alegre, Playas, Romántico, Tropical y SuCasa, de
Pixabay): para agregar una canción se sube el MP3 a la carpeta de su estilo. En el estudio se escucha antes de
elegirla, se puede pedir otra al azar del mismo estilo, subir una propia o crear el video sin música.

El MP4 se graba en el navegador con `MediaRecorder` (H.264/AAC en Chrome y Edge; WebM en navegadores sin MP4),
sin servicios externos: tarda lo que dura el video y se pausa si la pestaña se oculta. Las fotos guardadas
llegan por `commercial_property_video_photo` (mismo origen y solo las del inmueble); la configuración, la música,
el contacto y los datos guardados, por `commercial_property_video_config`. Fuentes Bebas Neue y Poppins (OFL) en
`public/assets/fonts/`.

Publicar un inmueble exige el enlace de su video de YouTube (también lo valida el servidor).

Chequeo de navegador: con `php -S 127.0.0.1:8771 -t .`, `node tools/check-commercial-property-video.cjs`
(`SCM_PLAYWRIGHT_MODULE` apuntando a Playwright; usa `output/video-photos/foto-{0,1,2}.jpg`) graba un MP4 real.

**Ingresar inmueble** reúne datos, detalles, ubicación, características, título y descripción, y fotos/video
en seis secciones de un mismo formulario. **Guardar inmueble** registra los datos
y sube la multimedia seleccionada; si una subida falla, el reintento conserva el código
ya creado. Los códigos adelantados pueden recuperar su multimedia actual antes de guardar.

La tarea tiene un solo botón, **Ingresar inmueble**. Sin inmueble vinculado, primero pregunta:
**Generar código adelantado** o **Ingresar desde cero** (el formulario completo).
**Generar código adelantado** (tareas de captación y recaptación sin inmueble vinculado, mismo permiso
`ingresar_inmueble`) reserva el código antes de llenar el inmueble y vuelve a la tarea, como el formulario
"Añadir codigo adelantado" de JetFormBuilder: crea el post `inmuebles` privado en
"En borrador" (con `id_empleado`, `empleado` y `sucursal`) y además su fila en
`jet_cct_inmuebles`, y lo vincula a la tarea (`id_inmueble` e `id_inmueble_data`). Así el
**Aviso nuevo** se registra con ese código antes de ingresar el inmueble. Con el código en
borrador vinculado, el botón **Ingresar inmueble** pasa a **Completar inmueble #código**:
el formulario abre con ese código fijo, trae su multimedia y lo que dejó el aviso
(¿presenta aviso?, punto de referencia), y el servidor no deja generar otro código para esa tarea.
El borrador se reconoce por el estado del post, así que los códigos adelantados creados en
WordPress (solo post, sin fila CCT) también muestran **Completar inmueble #código**; al abrir
**Aviso nuevo** desde la tarea se les crea su fila en `jet_cct_inmuebles` para que el aviso los encuentre.
Si la captación se desiste, **Eliminar código** (en la tarea, junto a **Completar inmueble #código**, y en la
tarjeta del código; permiso `inmueble_eliminar_adelantado`, que sale de `ingresar_inmueble`) pide el motivo y
saca del inventario el código que nunca se publicó: el post va a la papelera, se borran su fila CCT y su
relación con el funcionario, la tarea queda sin inmueble (puede reservar otro) y el motivo queda en el
historial del inmueble y en una nota interna de la tarea. Los avisos ya registrados se conservan. Cada
quien elimina los suyos; con Inmuebles de todo el equipo, cualquiera.
Un inmueble en borrador **que ya tiene su información** y no se va a publicar se quita con **Eliminar inmueble** en su
tarjeta (Pendientes por publicar, Mis inmuebles…), con su permiso aparte `inmueble_eliminar` (hay que marcarlo en
Permisos). Solo si nunca se publicó y no tiene negocio desistido (ese se despublica). Deja lo mismo que el código
adelantado, guarda su fila CCT en la meta `_scm_inmueble_eliminado` del post en la papelera y cierra su revisión de
precio por m². WordPress vacía la papelera a los 30 días.
El **Inicio** abre un popup por cada lista de Inmuebles con pendientes (`CommercialHomePropertyPending`): por publicar,
negocio desistido, solicitudes del propietario y precios atípicos; del equipo con ese alcance y, si no, solo los propios.
**Inmuebles › Códigos adelantados** lista los códigos en borrador sin la información del inmueble (sin tipo
de inmueble), con **Continuar ingreso** y **Aviso nuevo** (abren el formulario de su tarea) y **Eliminar
código**; sin alcance de equipo, solo los propios. En **Mis inmuebles** tienen su píldora **Adelantados**
y no se repiten en **En borrador**.
Una tarea cerrada no muestra **Cerrar Tarea** (sí **Activar** para reabrirla).
La tarea también muestra **Multimedia del inmueble** cuando ya tiene un inmueble asociado.
Este paso usa el permiso `ingresar_inmueble` y comprueba la asignación de la tarea y
la relación entre tarea, inmueble y adjuntos. Permite portada, galería ordenable y video
HTTPS de YouTube; guarda los IDs de WordPress y los campos del CCT sin invocar `portales`
ni conectar con el antiguo panel externo.

Las características internas, externas, alrededores y zonas sociales se eligen con
tarjetas de iconos, búsqueda y contadores. Al elegir barrio se consultan hasta 200
inmuebles registrados en ese barrio y ciudad para mostrar frecuencias; solo se sugieren
valores existentes en los catálogos. Solo los alrededores (del barrio) y las zonas sociales (de la copropiedad) se marcan solos. El mapa de iconos se adapta de `sucasa-inmuebles-premium` mediante
`tools/import-property-feature-icons.cjs`.

El editor integrado permite tamaño/proporción, calidad JPG, brillo, contraste,
saturación, desenfoque, giros, texto, figuras y marcos, con deshacer/rehacer.
Usa una copia local de Fabric.js (licencia en `public/assets/vendor/FABRIC-LICENSE.txt`).

**SuCasa Studio** añade zoom/ajuste a la ventana, comparación con el original,
recorte, volteos, capas y atajos de deshacer/rehacer. La vista inicial conserva el
backstore del lienzo en pantallas Retina/DPR 2 y 3. La mejora automática ajusta
luminancia, balance de color y nitidez en un Web Worker. El pincel de retoque local
reconstruye zonas pequeñas desde los píxeles vecinos, sin enviar la foto a una API;
funciona mejor en superficies simples y no equivale a inpainting generativo.

El borrado generativo está preparado para [Clipdrop Cleanup](https://clipdrop.co/apis/docs/cleanup).
Para activarlo, configurar `CLIPDROP_API_KEY` en el `.env` del servidor. La clave nunca
se incluye en el navegador. El usuario marca una máscara y pulsa explícitamente
**Eliminar objeto con IA**; solo entonces se envían foto y máscara a Clipdrop.
El endpoint exige sesión, nonce, permiso de ingreso y alcance de la tarea; valida
formatos, dimensiones, tamaños y la imagen devuelta. Las pruebas usan un transporte
simulado y no consumen créditos. El estado sin clave mantiene las herramientas locales.

La [API de imagen de MiniMax](https://platform.minimax.io/docs/guides/image-generation)
documenta generación con referencia de sujeto; no se usa para este borrado por máscara.
La integración existente de MiniMax para tareas continúa independiente.

Prueba de editor: `node tools/check-commercial-editor.cjs`, con la misma fixture local
en `127.0.0.1:8771`. Verifica píxeles visibles al abrir en DPR 2, redimensionado,
retoque sin modificar el exterior de la máscara, mejora, recorte, capas y exportación.

Las imágenes JPG/PNG se envían individualmente, con un máximo de 1 MB y dimensiones
de 500 × 500 a 1700 × 1200. El navegador ajusta las imágenes grandes; el servidor
vuelve a validar el archivo. La galería admite 12 imágenes, o 6 para locales, lotes y
bodegas; conserva el límite superior de galerías históricas ya existentes.

Los archivos públicos se guardan en `../wp-content/uploads` respecto a la carpeta del
proyecto, con registros `attachment`, `_wp_attached_file` y `_wp_attachment_metadata`.
Si WordPress usa otra ubicación, configurar `WORDPRESS_UPLOAD_PATH` y
`WORDPRESS_UPLOAD_URL`. No se carga el núcleo de WordPress ni sus hooks. Quitar una
foto del formulario la retira de la selección; no borra el adjunto de la biblioteca.

Después de actualizar el servidor hay que recargar las pestañas abiertas. Los scripts
usan el hash de su contenido para que el navegador solicite la versión correspondiente.
Si falla la apertura de un formulario, el modal conserva el mensaje del servidor y
ofrece reintentar o volver a la tarea.

Pruebas aisladas: `php .vendor-test-junction/phpunit/phpunit/phpunit --filter
'CommercialPropertyMediaTest|CommercialPropertyEntryTest|CommercialSignServiceTest'`.
Con el servidor PHP en `127.0.0.1:8771`, `node tools/check-commercial-property-entry.cjs`
comprueba además las subidas, redimensionado, persistencia, errores 422 y vista móvil.
