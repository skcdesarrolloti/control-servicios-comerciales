# Inmuebles: editar, actualizar y publicar

> **Hecho el 2026-11-29** (ver README, "Editar, actualizar y publicar inmueble"). Lo de abajo queda como referencia de lo que hacían los formularios de WordPress. Pendiente solo lo de la sección "Por probar en el servidor".

## Por probar en el servidor

- Los correos de actualizar y publicar salen por `shared-notifications` (en el fixture local no hay cola): revisar que lleguen al propietario, al consultor/a y a los marcados en Notificaciones internas › Inmuebles (Inmueble actualizado / Inmueble publicado). Hay que marcar ahí a quienes recibían `comercial_correo`.
- Dar en Configurar permisos "Actualizar inmueble" y "Publicar inmueble" a los cargos que corresponda (son opcionales). "Editar inmueble" lo tienen quienes ya podían ingresar inmuebles.
- Crear en Meta las 3 plantillas de `docs/plantillas-whatsapp-inmuebles.md` (`scm_inmueble_publicado_propietario_v2` con encabezado de documento, `scm_inmueble_actualizado_propietario_v1`, `scm_inmueble_movimiento_funcionario_v1`). Los WhatsApp ya están activos: llegan cuando Meta las apruebe.
- Abrir `https://sucasainmobiliaria.com.co/dashboard-comercial/public/terminos-promocion.php` una vez para que se genere el PDF de términos (necesita el Gotenberg/Chromium del servidor, como las cotizaciones).
- Puntos PPH: confirmar con un inmueble del Club PPH que el aliado, el fondo y el aliado fundador (703) suman como en WordPress.


Estado al 2026-11-29. Viene de los formularios de JetFormBuilder **Editar inmueble**, **Actualizar inmueble** y **Publicar inmueble** de WordPress (los JSON se pasaron en el chat). **Despublicar inmueble** ya está hecho (commit `7111bec`, `CommercialPropertyUnpublishService`) y sirve de modelo para lo que sigue: servicio propio, acciones `*_form` / acción en `CommercialActionRouter`, permiso opcional en `CommercialAccessPolicy`, evento en `CommercialInternalNotifications` y popup con el estilo del panel.

## Decisiones del usuario (2026-11-29)

- Publicar cierra la tarea como WordPress: `estado` Cerrado + `estado_comercial` Captado o Recaptado (si el inmueble estaba en borrador).
- El consultor/a del inmueble solo se cambia en Editar/Actualizar con el permiso `inmueble_transferir`; sin él, el campo sale bloqueado.
- Publicar exige la foto de portada; si falta, avisa y no publica.

## Lo que ya existe y se reutiliza

- Formulario de ingreso: `CommercialPropertyEntryService` + `CommercialPropertyEntryView` + `public/assets/js/commercial-property-entry.js` (6 pasos, pickers de propietario/barrio/copropiedad, IA, autoguardado, fotos y video en el paso 6).
- `CommercialPropertyEntryService::save()` ya hace lo de `funcion-agregar-inmueble` (post, metas, taxonomías, CCT, relaciones 941/658), así que ese hook **no** hace falta en ninguno de los tres.
- `draftDefaults($code)` hoy solo devuelve `presenta-aviso` y `punto_referencia` → hay que ampliarlo (ver Editar).
- Portales: no se llama al hook `portales`; `portales-sucasa` sincroniza solo leyendo el estado del inmueble.

## 1. Editar inmueble (en borrador)

**Dónde:** tarjeta del listado de Inmuebles (solo `En borrador`) y desde la tarea (botón Ingresar inmueble cuando ya hay borrador).

**Qué hace en WordPress:** `insert_post` con `post_status: keep-current` (no cambia el estado), mismos campos que el ingreso; actualiza el CCT `inmuebles` (incluye `id_propietario` e `id_funcionario`); relaciones 941 (empleado → post) y 658 (propietario → inmueble); hook `funcion-agregar-inmueble`; luego va a fotos. **No envía correos ni historial.**

**Por hacer:**
- [ ] `draftDefaults()` → cargar **todos** los valores guardados (post meta + CCT + taxonomías `gestion`, `tipo-de-inmueble`, `destinacion`), con el mapa inverso de `fields_map` (`valor-arriendo` → `precio_arriendo`, `caracteristicas-internas` → `interiores`, `cedula-catastral` → `referencia_catastral`, `nombre-conjuto` → `nombre_del_conjunto`, horarios, llaves, permuta, etc.). Las listas (interiores, exteriores, alrededores, zonas sociales) vienen serializadas.
- [ ] Modo `editar` en el formulario: título "Editar inmueble #X", no reservar código, guardar sobre el mismo post sin tocar `post_status` ni `estado`.
- [ ] Permitir cambiar **Propietario** (picker actual) y **Consultor/a** (`id_empleado` → CCT `id_funcionario` y relación 941). Cambiar consultor/a solo con permiso (¿`inmueble_transferir`?).
- [ ] Botón en la tarjeta (`renderPropertyCards`, `data-commercial-property-edit`) que abra el mismo popup; acción nueva o reutilizar `commercial_property_entry_form` con `codigo`.
- [ ] Permiso: subir con el de ingresar inmueble; sin alcance de equipo, solo los propios.
- [ ] Autoguardado: la clave `scm-property-entry:{ticket}:{codigo}` ya distingue por código.
- [ ] Pruebas: precarga de todos los campos, que no cambie el estado, cambio de propietario/consultor/a, permisos.

## 2. Actualizar inmueble (públicos)

**Dónde:** tarjeta del listado (solo públicos).

**Campos extra del formulario de WordPress:** `observacion_actualizacion` (motivo, glosario 514), `evidencia_texto` (información adicional), `evidencia_imagen`, `id_actualizacion` (si viene de una solicitud de actualización), `actualizaciones` (contador), `consultor-asignado` / `correo-consultor-asignado`.

**Qué hace en WordPress:**
1. Post (`publish`): todos los campos + `fecha-actualizado`, `actualizaciones` (+1), `observacion_actualizacion`, `actualizado-por-nombre`, `actualizado_por` (`id_empleado`).
2. Historial: `tipo_reporte` = **Actualizado**, observación "El inmueble ha sido actualizado.".
3. `jet_cct_actualizaciones`: id_inmueble, fecha, actualizaciones, observacion_actualizacion, empleado, id_empleado, evidencia_texto, evidencia_imagen, categoria_publicacion (tipo_oferta), tipo_publicacion (tipo_inmueble), destinacion_publicacion.
4. CCT `inmuebles`: todos los campos + `fecha_actualizacion`, `id_propietario`, `id_funcionario`.
5. Si `id_actualizacion` > 0: `jet_cct_solicitudes_actualizacion` → `estado` = Actualizado, `fecha_actualizacion`.
   En el panel, las solicitudes pendientes del propietario se ven y se responden en el mismo formulario (`solicitud_respuesta`): actualizar y despublicar atienden las de actualización y precio, despublicar también las de retiro y publicar las de publicar de nuevo; la respuesta va en el correo de esa acción. Al editar un borrador solo quedan atendidas si se escribe la respuesta.
6. Relaciones 941/658 y `funcion-agregar-inmueble` (ya cubierto por `save()`).
7. Correos "Inmueble #X actualizado": propietario, `comercial_correo` (fijo en WP → aquí evento interno `inmueble_actualizado`) y consultor/a asignado.

**Historial de cambios (2026-12-22):** al ingresar, editar, actualizar, publicar o vender, `PropertyChangeLog` guarda en
`wp_scm_property_changes` (se crea sola) cada precio o característica que cambia, con el valor anterior, el nuevo, quién y
desde dónde. Lo anterior a esa fecha no se reconstruye. Los cambios salen también en el historial del inmueble.

**Las fotos y los videos también renuevan el plazo** (decisión del usuario, 2026-12-22, confirmada el 2026-12-23 aunque un
documento de gerencia pedía lo contrario): cualquier motivo de actualización cuenta. También cuando se cambian desde
**Multimedia del inmueble** en una tarea o al publicar el video en YouTube, si el inmueble está publicado y algo cambió de verdad
(`CommercialPropertyMediaService::renew`): queda «Actualizado» en su historial, pero no suma en `jet_cct_actualizaciones`, que
alimenta la compensación.

**Código con dos fichas:** `php bin/fix-duplicate-property-row.php` lista los repetidos y, con `--codigo=… --aplicar`,
respalda y borra la ficha que sobra (107370 en diciembre de 2026).

**Por hacer:**
- [ ] `CommercialPropertyUpdateService` (o modo `actualizar` del ingreso) con los pasos de arriba en una transacción.
- [ ] Formulario precargado (mismo `draftDefaults` ampliado) + paso/bloque final con motivo (glosario 514), información adicional y evidencia (como Despublicar).
- [ ] Permiso opcional `inmueble_actualizar` (ACTIONS + OPT_IN_ACTIONS + grupo 'Inmuebles y avisos'), validado en servidor; sin alcance de equipo solo los propios.
- [ ] Evento `inmueble_actualizado` en el grupo `inmuebles` de `CommercialInternalNotifications`.
- [ ] Correos con `EmailQueue`: al propietario con `contactLine` ("Su consultor/a asignado es …") y botón al menú de propietario; cierre "Construimos confianza, protegemos su patrimonio.".
- [ ] Pruebas: contador, registros de actualización e historial, solicitud de actualización, correos, permisos.

## 3. Publicar inmueble (borradores)

**Dónde:** tarjeta del listado (solo `En borrador`), con el formulario precargado para revisar y botón **Publicar inmueble**.

**Qué hace en WordPress:**
1. Post → `publish`, todos los campos + `fecha-publicado`; metas `estado` = Publico, `publicado-portales` = Si, `destinador-portales` = 1.
2. Tarea (solo si estaba En borrador): `tipo_captacion` Nueva → `estado` Cerrado + `estado_comercial` **Captado**; Recaptacion → Cerrado + **Recaptado**; `fecha_actualizacion`. ⚠️ AGENTS.md dice no cambiar `estado_administrativo` sin pedirlo: confirmar con el usuario si aquí sí se cierra (el formulario de WP lo hace).
3. Historial: `tipo_reporte` = **Publicado**, "El inmueble ha sido publicado." (con `id_ticket`).
4. CCT `inmuebles`: todos los campos + `estado` = Publico, `fecha_publicacion`, portada, galería, video, uso_suelo, inventario_inmueble.
5. Relaciones 941/658 y `funcion-agregar-inmueble` (cubierto).
6. Hook `crear-reporte-publicacion` (solo si estaba En borrador) — **falta su código**.
7. Hook `asignar-puntos-efectivo-inmueble` — **falta su código**.
8. Correos "Inmueble #X publicado": propietario (plantilla "Inmueble publicado" del JSON, con su consultor/a y cómo lo promocionamos), `comercial_correo` (→ evento interno `inmueble_publicado`) y consultor/a (`correo_empleado`).

**Por hacer:**
- [ ] **Pedir al usuario el código de los hooks `crear-reporte-publicacion` y `asignar-puntos-efectivo-inmueble`.**
- [ ] Confirmar el cierre de la tarea (punto 2).
- [ ] `CommercialPropertyPublishService` con lo de arriba; validar que tenga portada/fotos antes de publicar.
- [ ] Permiso opcional `inmueble_publicar`, evento `inmueble_publicado`, botón en tarjeta (`data-commercial-property-publish`).
- [ ] Pasar la plantilla del correo al propietario a `EmailTemplate` con "consultor/a" (no "consultor"/"asesor") y "SKC SuCasa Inmobiliaria".
- [ ] Pruebas: estado y metas, cierre de tarea Captado/Recaptado, historial, correos, permisos.

### Inmuebles recibidos: «Por publicar» (2026-12-18)

Cuando el panel inmobiliario registra el acta de recibo (o el recibo con la aseguradora) sin cesión, el inmueble que estaba
Arrendado u Ocupado queda **Por publicar** (CCT `inmuebles.estado` y meta `estado`, con `por-publicar-origen` = Recibido)
y sale en **Inmuebles › Pendientes por publicar**. Ahí el área comercial decide: **Publicar** (abre el formulario para
revisar datos, fotos y video) o cambiar el estado (por ejemplo, No publicar). «Por publicar» es un estado de
republicación (`CommercialPropertyEntryService::REPUBLISH_PENDING_STATES`): al publicarlo no se vuelve a preguntar el
tipo de captación, no se cierra otra vez la tarea de captación ni se le da la bienvenida al propietario, y el historial
dice que se publicó de nuevo después de recibirse. Uno vendido, desistido, vetado o No publicar no cambia al recibirse.

### Revisión del valor por m² antes de publicar (gerencia, 2026-12-14)

En prueba, la autorización pide explicación con soporte, otra persona y fecha: ver `excepciones-de-precio.md`.

Pedido de gerencia: quien publica ve la revisión del valor por m² y el inmueble no se publica si su variación pasa del máximo (15 % de entrada, Configuración › Inmuebles › Revisión de precio m²). Se calcula con la Calculadora de mercado (`MarketStatsService`):

- **Área**: en propiedad horizontal (RPH, `pertenece_copropiedad` = Si) se usa el **área privada**, también en casas, locales u oficinas; sin área privada, la regla del tipo. La calculadora de mercado usa la misma regla (copia de `control-servicios-inmobiliarios/src/Modules/Tools/MarketStatsService.php`: cambiarla también allá).
- **Muestras**: mismo tipo de inmueble y negocio en su barrio, **amoblado solo con amoblados y sin amoblar solo con los que no lo están** (también en la ruta; su precio no es comparable, pedido de gerencia 2026-12-16), **solo públicos o en cierre** (`CommercialPriceReview::SAMPLE_STATES`: Publico, En cierre, En proceso de cierre; nunca arrendados, vendidos, ocupados ni borradores, pedido de gerencia 2026-12-14), sin el inmueble mismo y sin los atípicos del mercado (1,5 × rango intercuartílico, como «Excluir atípicos»). Con menos de las muestras mínimas (3), se usa la ruta del barrio; si aun así no alcanzan, se publica sin revisión.
- **Referencia**: el precio promedio por m²; variación = valor del inmueble / promedio − 1, por encima o por debajo. En Arriendo/Venta se revisan los dos precios.
- **Formulario de publicar** (y de editar un borrador, solo informativo: lo que bloquea es publicar): último paso propio, **Revisión de precio** (después de Fotos y video), que se recalcula al escribir (`commercial_property_price_check`): resumen de características (tipo, negocio, barrio, propiedad horizontal, área usada, estrato, habitaciones, baños, parqueadero, antigüedad), valor por m² del inmueble, **valor por m² del sector** (promedio del barrio o su ruta) y la variación. La mediana, el rango y el listado de muestras no viajan al navegador: son solo de gerencia (decisión del usuario, 2026-12-14).
- **Al publicar** (`CommercialPropertyOperationService::publish` → `CommercialPriceReview::guardPublish`): si se sale del rango y no hay autorización para ese mismo precio y área (huella), no se publica, queda la revisión en `scm_property_price_reviews` y se avisa a los marcados en Notificaciones internas › «Inmueble con precio por m² atípico por revisar» (correo con el detalle solo a ellos; el consultor/a y quien publicó reciben aparte un correo con el valor por m² del inmueble, el del sector y la variación; WhatsApp `scm_inmueble_precio_atipico_funcionario_v1` con el enlace firmado a la revisión). Otro intento con el mismo precio no repite el aviso.
- **Inmuebles › Precios atípicos por m²** (subpestaña `precios_atipicos`; quien no ve todo el equipo, solo las de sus inmuebles o las que intentó publicar): el inmueble, su valor por m² frente al promedio, la mediana, el rango, y el historial. La mediana, el rango y las muestras solo los ve quien tiene `inmueble_precio_atipico` (gerencia); el consultor/a y quien publicó ven el valor por m² del inmueble, el del sector y la variación. Con el permiso `inmueble_precio_atipico` (gerencia): **Autorizar y publicar** (el inmueble se publica en ese momento, sin que nadie vuelva a darle Publicar, y salen los avisos de publicación al propietario, al consultor/a, a quien lo ingresó y a Notificaciones internas; si le falta algo para publicarse, como la portada o el video, la autorización queda, el aviso dice qué faltó y se publica después desde Inmuebles), **Enviar a actualizar** o **Citar al consultor/a** (fecha y hora; sigue pendiente), siempre con comentario. El consultor/a y quien intentó publicarlo reciben la decisión por correo y WhatsApp (`scm_inmueble_precio_atipico_respuesta_v1`). En el listado de muestras, cada inmueble tiene **Actualizar** (gerencia): con un comentario, avisa a su consultor/a por correo y WhatsApp (evento «Muestra del precio por m² enviada a actualizar», copia a los marcados) que revise el precio o el área; queda en el historial de la revisión y la muestra se marca «Enviado el dd/mm». Gerencia también puede **Recalcular** una revisión pendiente o enviada a actualizar (`commercial_price_review_recalculate`): la vuelve a comparar con los datos actuales del inmueble y las reglas de hoy; si sigue fuera del rango actualiza sus valores y, si ya quedó dentro, pasa a Corregidos y el inmueble se publica normal (queda en el historial, sin avisos). Cuando no deja publicar, el formulario muestra una tarjeta (no un mensaje de error): en revisión de gerencia o enviado a actualizar, con el valor por m² del inmueble, el del sector y la variación de cada precio, y el botón a la revisión. Si después se publica dentro del rango, la revisión queda **Corregida**.
## Al terminar cada uno

- `npm run build:css` si hay clases nuevas; `php tools/lint.php`, PHPUnit (`.vendor-test-junction/bin/phpunit`; el único fallo conocido es `CommercialStatusCatalogTest`), PHPStan (base de 74 errores), `tools/check-commercial-property-entry.cjs` (puerto 8771).
- Documentar en README.md (junto a "Despublicar inmueble") y hacer commit + push a `main`.

## Otros pendientes del ingreso

- Probar la IA con la `MINIMAX_API_KEY` real; el límite de 5 versiones es por sesión.
- La columna `id_copropiedad` del CCT de inmuebles puede no existir en producción (ver `docs/cct-agregar-columnas.md`).
- Los barrios nuevos no tienen mapeo a portales.
- Tildes del catálogo (Balcon, Jardin) se corrigen en WordPress.
- Revisión de los 98 campos por parte del usuario.
