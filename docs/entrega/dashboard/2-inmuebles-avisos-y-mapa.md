# Dashboard Comercial · Parte 2: Inmuebles, avisos en fachada, mapa y herramientas
Documento técnico y funcional, hecho leyendo el código del panel el 27 de diciembre de 2026. Dice qué hay en cada pantalla, de dónde sale cada dato y con qué regla se calcula.
## Cómo leer este documento
- **Tablas.** Van con su nombre lógico. En la base de datos llevan delante el prefijo de WordPress (`wp_`). Las `jet_cct_*` las comparten varios sistemas; las `scm_*` son del panel y se crean solas.
- **Ficha web.** Es la publicación del inmueble en WordPress: `posts` y sus datos en `postmeta`. Su número es el código del inmueble.
- **Código e interno.** El código (`codigo`) es el que ve la gente. El interno (`_ID`) es el de la fila. El código de un inmueble puede ser el interno de otro: siempre se busca primero por código (`PropertyIdentity::find`).
- **Permiso.** Se da por cargo en Configurar permisos. Hay tres: la pestaña, la subpestaña y la acción. «Se marca aparte» quiere decir que un cargo nuevo no lo recibe solo. Los cargos con acceso total los tienen todos.
- **Alcance.** Cada pestaña dice si el cargo ve «solo lo suyo» o «todo el equipo». Lo suyo se filtra por el número de funcionario (`id_funcionario` del inmueble = `id_empleado` de la persona). Si no se sabe quién es, no se muestra nada.
- **En prueba.** Depende de Configuración › Seguimiento y calidad › Activación (`ModuleActivation`): apagado, en prueba con una persona o activo para todos. En qué estado está hoy cada módulo en el servidor: **Sin comprobar** (es una configuración, no está en el código).
### Reglas que se repiten
| Regla | Cómo es en el código |
|---|---|
| Estados públicos | `Publico`, `Publicado` |
| Estados pendientes por publicar | `En borrador`, `Borrador`, `Por publicar`, `Pendiente por publicar`, `Pendiente` |
| Estados no públicos | `Arrendado`, `Vendido`, `Desistido`, `Ocupado`, `En cierre`, `Vetado`, `No publicar`, `En proceso de cierre` |
| Código adelantado | Está en `En borrador` (o `Código adelantado`) y todavía no tiene tipo de inmueble |
| Última actualización | El primer dato que haya: `fecha_actualizacion`, `fecha_publicacion`, `cct_modified`, `cct_created` |
| Plazo de actualización | Días = (hoy − última actualización) ÷ 86.400 segundos, sin decimales. **Vencido** si días ≥ plazo; **por vencer** si días ≥ alerta; si no, **al día** |
| Plazos de entrada (alerta / vence) | Arriendo 80 / 90 días; venta 110 / 120; arriendo o venta 100 / 110. Se cambian en Configuración › Inmuebles › Actualizaciones (`commercial_property_update_limits`) |
| Total del arriendo | Canon + administración + IVA. El IVA es 19 % del canon y solo se suma si la destinación es comercial y el propietario es responsable de IVA (ficha web, `responsable-iva`) |
| Área para el valor por m² | En propiedad horizontal, la privada. Si no la tiene: casa, oficina, local, bodega, apartaestudio, consultorio, edificio, finca y hotel usan la construida; apartamento, la privada o, si falta, la construida; lote y casa lote, la del terreno (`MarketStatsService::area`) |

# 1. Inmuebles
Menú **Inmuebles** (`?tab=inmuebles`). Cada entrada es su propia vista, con su título, su descripción y sus filtros. El menú muestra al lado de cada una cuántos hay; si un conteo no se puede calcular, el menú sale sin él. La pestaña se da con el permiso **Inmuebles**. Al entrar sin elegir vista abre Públicos para los cargos con acceso total y Mis inmuebles para los demás.
## 1.1 Piezas comunes de los listados
Las usan Públicos, Pendientes, Negocio desistido, Códigos adelantados, No públicos, Todos, Destacados y Mis inmuebles.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Encabezado con conteo | Nombre de la vista, qué contiene y cuántos inmuebles hay | `jet_cct_inmuebles` | `COUNT(*)` con los mismos filtros de la lista | La subpestaña |
| Buscar | Código, dirección, barrio, ciudad, propietario, arrendatario, copropiedad o tipo | `jet_cct_inmuebles` y `jet_cct_propietarios` | Contiene el texto. También busca nombre, razón social y documento del propietario en su tabla | La subpestaña |
| Tipo, negocio, destinación, ciudad y barrio | Filtros exactos | Valores que ya existen en `jet_cct_inmuebles` | Igual al valor elegido | La subpestaña |
| Destacado | Todos, cualquier portal, con solicitud pendiente, no destacados, Premium, por portal o por producto | Columnas de destacado de `jet_cct_inmuebles` y `skc_destacado_solicitudes` | Destacado = tiene `Si` en `destacado`, `promocion_premium` o en algún producto | La subpestaña |
| Video | Con o sin video de YouTube | Columna `video` y `postmeta` `video_del_inmueble` | Basta que esté en uno de los dos | La subpestaña |
| Actualización | Vencidos, por vencer o al día | Fechas de `jet_cct_inmuebles` | La regla del plazo. Solo sale en Públicos, Destacados, Todos y Mis inmuebles, y solo cuenta los públicos | La subpestaña |
| Funcionario | Inmuebles de una persona | `jet_cct_inmuebles` y nombre en `jet_cct_funcionarios` | `id_funcionario` exacto | Sale en Públicos, Pendientes y No públicos para todos; en las demás, solo con todo el equipo. En Mis inmuebles nunca |
| Características del inmueble | Precio desde y hasta, área desde y hasta, habitaciones, baños, parqueaderos, estrato, antigüedad, amoblado, permuta, depósito, vigilancia, negociable, turístico, tipo de apartamento y piso | `jet_cct_inmuebles`; turístico y tipo de apartamento, en `postmeta` (`tiene-rnt`, `tipo-apartamento`) | Habitaciones, baños y parqueaderos son «N o más». El precio se compara con el del negocio elegido; sin negocio, con cualquiera de los dos. Los de permuta solo salen con Venta o Arriendo/Venta | La subpestaña |
| Ordenar | Destacados primero (de entrada), recientes, más actualizados, vencidos primero, por código o por precio | `jet_cct_inmuebles` | Vencidos primero = última actualización + plazo, de menor a mayor; los no públicos van al final. Sin precio, también al final | La subpestaña |
| Filtrar, limpiar, conteo y páginas | Aplica o quita los filtros; «Mostrando X de Y»; si no hay nada, Restablecer filtros | La misma consulta | 24 inmuebles por página. Limpiar deja la misma vista | La subpestaña |
| Tarjetas | Una por inmueble. Ver la sección 2.1 | `jet_cct_inmuebles` y tablas relacionadas | — | La subpestaña |

Código: `src/Views/CommercialDashboardView.php` (`renderPropertiesPage`, `renderPropertyFeatureFilters`), `src/Commercial/CommercialPropertiesRepository.php`, `src/Commercial/PropertySearchFilters.php`, `src/Commercial/PropertyUpdateState.php`.
## 1.2 Inmuebles públicos
Los inmuebles activos en la página web. La ve quien tenga la subpestaña `publicos`; muestra los de todos, aunque el cargo solo vea lo suyo en otras vistas.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Listado y filtros | Las piezas comunes | `jet_cct_inmuebles` | Estado `Publico` o `Publicado` | `inmuebles.publicos` |
| Ver Portal Web | Abre la página de inmuebles de la empresa en otra pestaña | — | Enlace fijo | `inmuebles.publicos` |

Código: los de la sección 1.1.
## 1.3 Pendientes por publicar
Inmuebles en borrador o por volver a publicar. La ve quien tenga la subpestaña `pendientes`; muestra los de todos.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Listado y filtros | Las piezas comunes, sin el filtro Actualización | `jet_cct_inmuebles` | Los cinco estados pendientes | `inmuebles.pendientes` |
| «Por publicar» | Inmuebles recibidos del arrendatario | Los deja el panel inmobiliario al registrar el acta de recibo | Se publican de nuevo o se les cambia el estado. No se vuelve a cerrar su tarea | `inmueble_publicar` |
| Nota de precio atípico | En la tarjeta: en qué va la revisión | `scm_property_price_reviews` | Solo si la última revisión está pendiente o devuelta | La subpestaña |
| Popup al entrar al Inicio | Avisa cuántos hay por publicar, por consultor/a. Hay uno igual para Negocio desistido, Solicitudes del propietario y Precios atípicos | La misma lista | Con todo el equipo, los de todos; si no, solo los propios | `inmuebles.pendientes` |

Código: los de la sección 1.1, `src/Commercial/CommercialHomePropertyPending.php` y `src/Views/CommercialHomePropertyPendingView.php`.
## 1.4 Negocio desistido
Inmuebles que volvieron a borrador porque se cayó el negocio de su estudio. La ve quien tenga `negocio_desistido`; sin todo el equipo, solo los suyos.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Listado | Las piezas comunes | `jet_cct_inmuebles` y `jet_cct_estudios_aseguradoras` | Está en un estado pendiente y tiene un estudio con contrato `Desistido`, o un estudio que volvió a esperar respuesta con su razón. Un estudio que se desistió antes de aprobarse no cuenta | `inmuebles.negocio_desistido` |
| Aviso en la tarjeta | Fecha, número de estudio y motivo | `razon_desistido` del estudio | Los del último estudio desistido | La subpestaña |
| Publicar | Vuelve a publicarlo; al hacerlo sale de la lista | Formulario del inmueble | Ver la sección 3.8 | `inmueble_publicar` |
| Despublicar | Si el propietario ya no sigue, lo cierra con su estado y motivo | Ver la sección 2.6 | Es el único borrador que se puede despublicar | `inmueble_despublicar` |

Código: `CommercialPropertiesRepository::desistedSql` e `isDesistedDraft`.
## 1.5 Códigos adelantados
Códigos reservados antes de tener la información del inmueble, para poder pegar el aviso. La ve quien tenga `adelantados`; sin todo el equipo, solo los suyos.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Listado | Los más recientes primero | `jet_cct_inmuebles` | En borrador y sin tipo de inmueble | `inmuebles.adelantados` |
| Aviso en la tarjeta | Desde cuándo está, su tarea y si ya tiene aviso nuevo | `cct_created`, `id_ticket` y `jet_cct_retoques` | Aviso nuevo = hay un registro con `tipo_aviso` = `Nuevo` para ese código | La subpestaña |
| Continuar ingreso | Abre el formulario desde su tarea | Formulario del inmueble | Solo si el código tiene tarea | `ver_ticket` e `ingresar_inmueble` |
| Aviso nuevo | Abre el registro del aviso | Añadir aviso | Solo si tiene tarea y no hay aviso nuevo | `ver_ticket`, pestaña `anadir_aviso` y `registrar_aviso` |
| Eliminar código | Lo saca del inventario | Ver la sección 2.7 | Solo si nunca se publicó | `inmueble_eliminar_adelantado`; los suyos, o todos con todo el equipo |

Código: `CommercialPropertyEntryService::reserve` y `discardAdvanceCode`.
## 1.6 Solicitudes del propietario
Lo que piden los propietarios desde su menú o al responder un aviso. La ve quien tenga `solicitudes_propietario`; sin todo el equipo, solo las de sus inmuebles.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Pendientes y Atendidas | Píldoras con su conteo | `jet_cct_solicitudes_actualizacion` | Pendiente = estado `Esperando actualizacion`; todo lo demás está atendido | `inmuebles.solicitudes_propietario` |
| Buscar y tipo | Código, propietario o mensaje. Tipo: Actualización, Cambio de precio, Publicar de nuevo o Retirar de la promoción | `tipo_solicitud` y `mensaje` | Sin tipo se toma como Actualización; si el mensaje empieza con el tipo entre corchetes, se usa ese | La subpestaña |
| Tabla | Número y fecha, inmueble y estado, propietario, qué pide y precio pedido, consultor/a, atender o estado | Cruza con `jet_cct_inmuebles`, `jet_cct_propietarios` y `jet_cct_funcionarios` | Hasta 200 filas. Las pendientes, de la más vieja a la más nueva | La subpestaña |
| Atender | Ventana con lo que pide y las salidas posibles | — | Las salidas dependen de lo que pide, del estado del inmueble y de los permisos | La subpestaña |
| Actualizar el inmueble / Editar el borrador | Abren el formulario | Formulario del inmueble | Si pide actualización o precio: actualizar si está público, editar si está en borrador | `inmueble_actualizar` / `inmueble_editar` |
| Publicar / Despublicar el inmueble | Abren el formulario o la ventana de la sección 2.6 | — | Publicar, si lo pide y no está público. Despublicar, si pide otra cosa y está público o en Negocio desistido | `inmueble_publicar` / `inmueble_despublicar` |
| Solo responder | Escribe la respuesta y cierra | `jet_cct_solicitudes_actualizacion` | Le llega por correo y la ve en su menú. No cambia el inmueble | La subpestaña |

Al actualizar, publicar o despublicar un inmueble, sus solicitudes del propietario quedan atendidas solas. La respuesta que se escriba en ese formulario va en el mismo correo de la acción. Al editar un borrador solo se cierran si se escribe respuesta. Código: `src/Commercial/CommercialOwnerRequests.php`, `src/Commercial/CommercialOwnerRequestNotifier.php`, `src/Views/CommercialOwnerRequestsView.php`, `public/assets/js/commercial-owner-requests.js`.
## 1.7 Avisos a propietarios — en prueba
Antes de que venza la actualización, el propietario recibe un informe de promoción y dice si el inmueble sigue disponible. Aquí se aprueban los informes y se ve qué respondieron. La ve quien tenga `avisos_propietario` (se marca aparte); sin todo el equipo, los de sus inmuebles. Quien aprueba ve los de todos en Por aprobar y Por revisar.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Aviso «En prueba» o «Apagados» | Dice a quién le llegan los mensajes | `ModuleActivation::OWNERS` | En prueba todo le llega a una persona y nunca al propietario; las respuestas no crean solicitudes del propietario | La subpestaña |
| Por aprobar | Informes listos que no han salido | `scm_owner_approvals` | Se preparan solos al entrar en alerta. Un vencido hay que pedirlo | La subpestaña |
| Por revisar | Informes cuyos días prometidos ya pasaron | `scm_owner_reviews` | 15 días de entrada desde que el mensaje salió de la cola (1 a 90, configurable) | La subpestaña |
| Respondieron | Ya contestaron | `scm_owner_notices` | `respondido` > 0 y no ha terminado | La subpestaña |
| Por llamar / Esperando respuesta | No han contestado | `scm_owner_notices` | Por llamar: más de 6 días desde el envío. Esperando: 6 días o menos. A los 3 días sale un recordatorio | La subpestaña |
| Sin avisar | Por vencer o vencidos sin aviso | `jet_cct_inmuebles` | Dice por qué no se puede, si es el caso | La subpestaña |
| Terminados | Se actualizaron o se retiraron | `scm_owner_notices` | Los de los últimos 90 días | La subpestaña |
| Buscar y consultor/a | Código, propietario o barrio; y persona | Las mismas tablas | El filtro de persona sale solo con todo el equipo | La subpestaña |
| Tabla | Inmueble y precio, propietario, vence (o resultado, o revisar desde), aviso y cómo salió, respuesta, consultor/a y qué hacer | `scm_owner_notices`, `jet_cct_inmuebles`, `jet_cct_propietarios`, cola de mensajes | Vence = última actualización + plazo. El estado de cada envío se lee de la cola | La subpestaña |
| Calificación de la gestión | Nota de 1 a 5 y comentario | `scm_owner_notices` | Solo la ve quien tiene todo el equipo. Una nota de 2 o menos envía un correo interno | Todo el equipo |
| Pedir aprobación | Prepara el informe de un inmueble | `scm_owner_approvals` | No deja si está al día, si ya se avisó por ese vencimiento, si tiene una solicitud del propietario pendiente, si pidió no recibir avisos o si no hay correo ni celular | `propietario_avisar` |
| Revisar y aprobar | Muestra el mensaje completo; botones **Aprobar y enviar** y **Devolver** | Informe del momento | Se aprueba una versión. Si cambian las cifras, el precio, los portales o las propuestas, hay que aprobarla otra vez. Devolver pide el motivo y le avisa al consultor/a | `propietario_aprobar` |
| Hacer revisión | Compara lo que decía el informe con lo de hoy | `scm_owner_reviews` y Reportes | Se elige: va bien, mejorar el anuncio, dar más visibilidad, revisar el precio u otra cosa. Queda en el historial del inmueble | `propietario_aprobar` |
| Registrar respuesta | Guarda lo que dijo por teléfono | `scm_owner_notices` | No cambia el inmueble ni crea una solicitud del propietario | `propietario_avisar` |
| Actualizar o Despublicar | La acción que pide la respuesta | Formulario o ventana | Despublicar si dijo que se arrendó, se vendió o lo suspende | `inmueble_actualizar` o `inmueble_despublicar` |
| Ver informe y PDF | El informe enviado o el que saldría hoy | Reportes y el panel | Sin las cifras de Reportes no sale ningún mensaje | La subpestaña |

**Qué lleva el informe.** Personas interesadas, veces ofrecido, visitas y conversaciones; portales donde está; valor por m² frente a los parecidos (variación = valor ÷ promedio − 1); tiempo en promoción frente a la mediana de 5 o más parecidos; fotos y video; por qué no se concretó; una lectura y hasta tres propuestas. Las cifras de actividad las calcula **Reportes** (`reportes/oferta/cobertura`). Lo que no se puede asegurar dice «Por confirmar», nunca cero. Un precio se menciona si se aleja más de 10 % del promedio. Se propone renovar fotos con menos de 10. **Reglas de envío.** Un solo mensaje por propietario y consultor/a, aunque tenga varios inmuebles. No se le escribe dos veces por el mismo vencimiento ni más de una vez cada 3 días en forma automática. Se respeta el bloqueo de correo o WhatsApp de su ficha. Código: `src/Commercial/OwnerNotices/`, `src/Views/CommercialOwnerNoticesView.php`, `src/Views/OwnerReportView.php`, `public/confirmar-inmueble.php`, `public/informe-inmueble.php`, `bin/follow-up-worker.php`. Detalle: `docs/avisos-a-propietarios.md`.
## 1.8 Ventas por revisar
De cada «Vendido» dice si la venta fue nuestra, de otros o falta confirmarla. La ve quien tenga `ventas_revisar` (se marca aparte); sin todo el equipo, las suyas.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Por revisar | Lo que falta aclarar | `jet_cct_inmuebles_vendidos`, `jet_cct_tickets`, `jet_cct_despublicaciones` | Venta registrada sin soporte, repetida, sin valor, o cuyo inmueble o tarea no dicen Vendido; tarea cerrada como Vendido sin venta; inmueble despublicado como Vendido sin venta. Último año | `inmuebles.ventas_revisar` |
| Vendidas por nosotros | Ventas confirmadas | `jet_cct_inmuebles_vendidos` y `scm_sale_reviews` | Está registrada y no tiene ningún problema de los anteriores | La subpestaña |
| Vendidas por otros / Anuladas o sin venta | Las del propietario o de otra inmobiliaria, y las descartadas | `scm_sale_reviews` | Si el motivo de la despublicación ya dice que la vendió otro, pasa sola | La subpestaña |
| Buscar, consultor/a y tabla | Filtros por código, tarea, barrio o persona. Columnas: inmueble y tarea, fecha, valor, qué falta o qué se sabe, consultor/a y botón | Las mismas tablas | Hasta 200 filas, de la más nueva a la más vieja. El filtro de persona, solo con todo el equipo | La subpestaña |
| La vendimos nosotros | Registra la venta | `jet_cct_inmuebles_vendidos` | Pide inmueble, valor, fecha (hasta dos años atrás), soporte y confirmación. Se le acredita al responsable de la tarea o, sin tarea, al consultor/a del inmueble. **Cuenta en las metas** | `venta_revisar` |
| Es nuestra: agregar el soporte | Guarda promesa o escritura, o su número y notaría | `scm_sale_reviews` | Solo si la venta ya está registrada | `venta_revisar` |
| La vendió otra persona / No se vendió / Todavía no se sabe | Dice si fue el propietario u otra inmobiliaria (con cuál), o guarda una nota | `scm_sale_reviews` y catálogo de inmobiliarias | No cuentan en las metas. Las dos últimas piden una nota de 10 letras o más | `venta_revisar` |
| Anular la venta | La saca de las metas | `jet_cct_inmuebles_vendidos` | Pide motivo y confirmación. La fila completa queda copiada en la revisión | `venta_revisar` |

Ninguna respuesta cambia el estado de la tarea ni el del inmueble. Código: `src/Commercial/Sales/SaleReviews.php`, `src/Views/CommercialSaleReviewsView.php`, `public/assets/js/commercial-sale-reviews.js`.
## 1.9 Lotes y datos por completar — en prueba
Dice qué terreno corresponde al precio de cada lote y qué datos le faltan a cada inmueble público según su tipo. Solo avisa: no frena publicar. La ve quien tenga `datos_tipo` (se marca aparte) y esté incluido en Activación › Lotes y datos por tipo; sin todo el equipo, los suyos.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Terreno por validar | Lotes, casas lote y fincas sin terreno validado | `jet_cct_inmuebles` (`area_terreno`) y `scm_property_land` | Primero los que no tienen área | `inmuebles.datos_tipo` |
| Faltan datos | Inmuebles con algún dato vacío | `jet_cct_inmuebles` y `scm_property_type_data` | «No» y cero son respuestas; lo vacío falta. También avisa si el área privada es mayor que la construida | La subpestaña |
| Completos y Todos | Los que no tienen faltantes, y todos los públicos | Las mismas tablas | — | La subpestaña |
| Filtros y tabla | Buscar, tipo, dato que falta y consultor/a. Columnas: área de la ficha, precio y valor por m² y terreno; o qué falta y qué ya tiene | Las mismas tablas | Hasta 100 filas; dice cuántas hay en total. «Dato que falta» solo sale en Faltan datos | La subpestaña |
| Ventana: terreno | A qué parte corresponde el precio (todo el lote, una parte, varios lotes o falta confirmarlo), área total y ofrecida, si el precio es por todo o por m², con qué se sabe y nota | `scm_property_land` | Una parte no puede ser mayor que el lote. En un conjunto, lo ofrecido no puede ser menor que el lote. Con arriendo y venta se puede decir distinto para cada uno | La subpestaña |
| Validar | Da por comprobada la medida | `scm_property_land` | Pide escritura, certificado de tradición, predial o plano; «lo dijo el propietario» no alcanza. Deja de valer si cambian el área o el precio | `terreno_validar` (se marca aparte) |
| Ventana: datos del tipo | Frente, altura libre, entrada para camiones, ascensor, administración incluida | `scm_property_type_data` | «No aplica» pide el motivo. Ascensor y entrada para camiones marcados en las características cuentan como «Sí» | La subpestaña |

**Qué se pide a cada tipo** (`resources/inmuebles/datos-por-tipo.json`): lote, terreno y frente; bodega, frente, altura y entrada para camiones; local, frente; apartamento, apartaestudio, oficina y consultorio, piso y ascensor. A todos: barrio, estrato, destinación y precio. Habitaciones y amoblado no se piden en inmuebles comerciales, salvo hotel. Código: `src/Commercial/PropertyData/PropertyTypeData.php`, `LandState.php`, `src/Views/CommercialPropertyDataView.php`, `public/assets/js/commercial-property-data.js`.
## 1.10 Calidad de la captación — en prueba
Evalúa con qué entró cada captación nueva. No frena publicar ni cambia comisiones. La ve quien tenga `calidad_captacion` (se marca aparte) y esté incluido en Activación; sin todo el equipo, las suyas.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Foto de entrada | Guarda cómo estaba el inmueble al publicarse por primera vez | `scm_captation_entries` | Ficha, precio frente al sector, datos que faltaban, fotos, video, largo de la descripción y mandato. Se guarda siempre, aunque el módulo esté en prueba | Automático |
| Falta Captación / Falta Mercadeo | Les falta un criterio de esa área | `scm_captation_quality` | Solo captaciones `Nueva`. En arriendo y venta, una fila por cada negocio | `inmuebles.calidad_captacion` |
| Aprobadas y No aprobadas | Las cinco evaluadas | `scm_captation_quality` | Aprobada = cinco criterios evaluados y **85 puntos o más** | La subpestaña |
| Filtros y tabla | Buscar, mes de entrada y consultor/a. Columnas: inmueble, entrada, criterios, puntos, consultor/a y botón | Las mismas tablas | Puntos = suma de los criterios que cumplen. Hasta 100 filas | La subpestaña |
| Criterios de Captación | Disponibilidad (25), precio sustentado (25), ficha completa (20) | `resources/captaciones/calidad.json` | «Cumple» y «No cumple» piden decir cómo se comprobó (10 letras o más). Un precio que entró sin con qué comparar pide soporte | Acción `calidad_captacion` |
| Criterios de Mercadeo y soporte | Demanda o estrategia (15), material de promoción (15). El soporte es PDF, JPG o PNG | El mismo archivo | Igual. La demanda se escribe a mano. El soporte es opcional, salvo el caso anterior | `calidad_mercadeo` |

El indicador del mes lo cuenta **solo Reportes** (`reportes/captaciones/calidad`). Código: `src/Commercial/Quality/CaptationQuality.php`, `src/Views/CaptationQualityView.php`, `public/assets/js/commercial-captation-quality.js`.
## 1.11 Precios atípicos por m²
Inmuebles que no se publicaron porque su valor por m² se sale del rango del mercado. La ve quien tenga `precios_atipicos`. Con todo el equipo o con el permiso de gerencia se ven todas; los demás, las de sus inmuebles o las que intentaron publicar.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Pendientes, Enviados a actualizar, Autorizados, Corregidos y Buscar | Píldoras con su conteo; busca por código, barrio, consultor/a o quien lo publicó | `scm_property_price_reviews` | Las pendientes salen todas; las demás, las de los últimos 90 días. Hasta 100 por estado | `inmuebles.precios_atipicos` |
| Tarjeta de la revisión | Inmueble, intentos, consultor/a, quién lo intentó, área usada y variación máxima | La misma tabla | La foto se guarda al intentar publicar | La subpestaña |
| Valor del inmueble, del sector y variación | Los tres números de cada negocio | `jet_cct_inmuebles` | Valor por m² = precio ÷ área. **Variación = (valor ÷ promedio − 1) × 100** | La subpestaña |
| Mediana, rango habitual y número de muestras | Estadística de gerencia | Las muestras | Rango habitual = promedio ± 1 desviación | `inmueble_precio_atipico` |
| Tabla de muestras | Inmueble, barrio, estado, precio, área, valor por m² y diferencia | `jet_cct_inmuebles` | Mismo tipo y negocio en el barrio; amoblado solo con amoblado; estados `Publico`, `En cierre` o `En proceso de cierre`; sin el mismo inmueble | `inmueble_precio_atipico` |
| Autorizar y publicar | Publica con ese precio | `CommercialPropertyOperationService::publish` | Vale mientras no cambien el precio ni el área. Si falta algo para publicar, la autorización queda y dice qué falta | `inmueble_precio_atipico` |
| Enviar a actualizar / Citar al consultor/a | Lo devuelve, o guarda fecha y hora de una reunión | La misma tabla | Piden comentario y avisan por correo y WhatsApp. Con la cita la revisión sigue pendiente | `inmueble_precio_atipico` |
| Enviar a actualizar una muestra | Le pide al consultor/a de esa muestra revisar su precio o área | Historial de la revisión | — | `inmueble_precio_atipico` |
| Recalcular | Vuelve a comparar con los datos de hoy | `jet_cct_inmuebles` | Dice qué muestras salieron, entraron o cambiaron. Si queda dentro del rango, pasa a Corregidos | `inmueble_precio_atipico` |
| Editar, Actualizar o Publicar | Abre el formulario | Formulario del inmueble | Según el estado | `inmueble_editar`, `inmueble_actualizar` o `inmueble_publicar` |
| Historial de la revisión | Cada paso, con quién y cuándo | La misma tabla | — | La subpestaña |

**Cómo se decide si es atípico.** Se quitan las muestras extremas: con 4 o más, las que salen de 1,5 veces el rango entre el 25 % y el 75 %. Con las que quedan se saca el promedio. Si hay menos del mínimo (3 de entrada) se compara con la ruta del barrio; si tampoco alcanzan, se publica sin revisión. Es atípico si la variación, por encima o por debajo, pasa del máximo (**15 %** de entrada; un 15 % exacto pasa). Los dos números se cambian en Configuración › Inmuebles › Revisión de precio m².
### Excepciones de precio — en prueba
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Pedir la revisión | Explica por qué el precio es ese | `scm_price_exceptions` | Pide la razón (vale más, vale menos o condición del negocio), una explicación de 20 letras o más y un soporte. La razón debe ir para el mismo lado que la diferencia | El consultor/a del inmueble o quien lo intentó publicar |
| Por qué el precio es ese | Razón, explicación, soporte y hasta cuándo vale | `scm_price_exceptions` | — | La subpestaña |
| Autorizar con fecha | Pide hasta cuándo vale | `scm_price_exceptions` | 90 días de entrada, un año como máximo. **Nunca la aprueba quien la pidió, quien lo intentó publicar ni el consultor/a del inmueble** | `inmueble_precio_atipico` |
| Precio nuevo de un inmueble público | Se revisa al guardar Actualizar | `guardUpdate` | Si se sale del rango no se guarda. Un precio que se acerca al rango sí pasa | `inmueble_actualizar` |

La autorización también deja de valer si cambian el tipo, el barrio, el amoblado o la propiedad horizontal.
### Muestras del valor por m² — en prueba
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Comparación directa | Dice si cada muestra se compara o por qué no | Las muestras de la revisión | Mismo barrio y área entre **80 % y 120 %** de la del inmueble | `inmueble_precio_atipico` |
| Avisos | Muestra insuficiente, referencia de otras zonas, inmuebles sin área, terreno y construcción aparte | Las mismas muestras | Solo informan: no cambian el promedio ni el ±15 % | `inmueble_precio_atipico` |
| Canon, administración y ocupación al mes | Los tres por separado, en arriendo | `precio_admin` | Ocupación = canon + administración, antes de impuestos. Lo que falta dice «Sin dato» | `inmueble_precio_atipico` |
| Muestras de otras inmobiliarias | Ver la sección 6.4 | `scm_market_samples` | No entran al promedio | `inmueble_precio_atipico` |

Código: `src/Commercial/PriceReview/`, `src/Views/CommercialPriceReviewView.php`, `src/Views/MarketSamplesView.php`, `public/assets/js/commercial-price-review.js`.
## 1.12 Inmuebles no públicos
Inmuebles arrendados, vendidos o inactivos. La ve quien tenga `no_publicos`; muestra los de todos.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Listado, filtros y Estado | Las piezas comunes y un filtro propio por estado | `jet_cct_inmuebles` | Los ocho estados no públicos | `inmuebles.no_publicos` |

Código: los de la sección 1.1.
## 1.13 Todos los inmuebles y Mis inmuebles
**Todos** es el inventario completo en cualquier estado; solo sale con Inmuebles de todo el equipo. **Mis inmuebles** muestra siempre los de la persona, también a los administradores.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Píldoras por estado | Una por estado con su conteo, y Todos | `jet_cct_inmuebles` | Cuenta con los filtros puestos, menos el estado. Los códigos adelantados van en su píldora **Adelantados** | `inmuebles.todos` o `inmuebles.mis_inmuebles` |
| Píldora Destacados | Los que tienen algún destacado activo, en cualquier estado | Columnas de destacado | La regla de destacado de la sección 1.1 | La subpestaña |
| Píldora Precio atípico | Borradores con la revisión abierta | `scm_property_price_reviews` | Su última revisión está pendiente o devuelta. Solo sale si hay alguno | La subpestaña |
| Listado, filtros y orden | Las piezas comunes. En Mis inmuebles, la píldora Destacados muestra además la barra de la sección 1.14 | `jet_cct_inmuebles` | Mis inmuebles: `id_funcionario` = `id_empleado` de la persona | La subpestaña |

Código: `CommercialPropertiesRepository` (`myStatusCounts`, `myFeaturedCount`, `myAtypicalCount`).
## 1.14 Inmuebles destacados
Inmuebles con destacado activo o Premium en los portales. La ve quien tenga `destacados`; sin todo el equipo, solo los suyos.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Barra de destacados | Pasa de una página de destacados a otra: Por activar, Inmuebles destacados, los míos, mis solicitudes, Cupos por persona, Historial y Premium | — | Las del equipo solo salen con Promoción › Destacados en portales | Cada página, el suyo |
| Listado y filtros | Las piezas comunes | `jet_cct_inmuebles` | La regla de destacado | `inmuebles.destacados` |
| Productos | Mercado Libre; Proppit Superdestacado; Ciencuadras Ascendido y Destacado; Finca Raíz Asciende tu anuncio, Gold y Black | Una columna por producto | `Si` en la columna | La subpestaña |

La administración de destacados (activar, cupos, historial, Premium y el agente) es de Promoción y va en otra parte de este documento. Código: `src/Commercial/CommercialHighlights.php`, `CommercialHighlightPeriod.php`, `src/Views/Promotion/HighlightsAdminView.php`.
## 1.15 Mis solicitudes de destacado
Los cupos de la persona en cada portal y lo que pidió. La ve quien tenga `mis_solicitudes`; siempre son las propias.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Tus cupos, Asignados, Sin asignar | Totales de la persona | `jet_cct_funcionarios` y `skc_destacado_solicitudes` | Asignados = usados + pendientes | `inmuebles.mis_solicitudes` |
| Tarjeta por portal | Cupos, usados, pendientes y sin asignar | Las mismas tablas | Sin asignar = cupos − usados − pendientes, sin pasar del límite general ni de lo que queda en el portal. Finca Raíz y Ciencuadras cuentan lo activado desde la última renovación (día 29 y día 4); Proppit, los que siguen activos | La subpestaña |
| Todas, Por activar, Ya destacadas y Portal | Píldoras con su conteo y filtro por portal | `skc_destacado_solicitudes` | Estado `pendiente` o `destacado` | La subpestaña |
| Tarjeta de cada solicitud de destacado | Inmueble, precio, motivo, oportunidad, negociable, fechas y Ver ficha | La misma tabla y `jet_cct_inmuebles` | Hasta 150. «Cancelada» = el inmueble dejó de estar público | La subpestaña |
| Cancelar | Cancela una pendiente | `skc_destacado_solicitudes` | Pide confirmación y el cupo queda libre | `destacados_gestionar` |

Código: `CommercialDashboardView::renderUserHighlightRequests`, `CommercialHighlights::quotas`.
## 1.16 Actualizaciones de inmuebles
Control de inmuebles públicos al día, en alerta o vencidos (`?tab=actualizaciones`). La ve quien tenga la pestaña `actualizaciones`; sin todo el equipo, los suyos. En Mi portafolio se llama **Inmuebles por vencer** y abre con el filtro Pendientes.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Total y Al día · Alerta · Vencidos | Cuántos cumplen los filtros y cuántos hay de cada estado | `jet_cct_inmuebles` | Solo públicos, con la regla del plazo. Los tres conteos no cambian con el filtro de estado | `actualizaciones` |
| Código, gestión, funcionario y estado | Filtros | La misma tabla | Funcionario solo con todo el equipo. Arriendo o Venta excluyen los que son de las dos cosas. Pendientes = vencidos y en alerta | `actualizaciones` |
| Tabla | Código, funcionario, gestión, estado, «días / plazo» y acciones | La misma tabla y `jet_cct_funcionarios` | Orden por barrio, ruta y código | `actualizaciones` |
| Actualizar, Ficha y Despublicar | Abren el formulario, la ficha o la ventana de despublicar | Secciones 2.2, 2.6 y 3 | La ficha, sin todo el equipo, solo la de sus inmuebles | `inmueble_actualizar`, `actualizaciones` e `inmueble_despublicar` |

Código: `CommercialDashboardView::renderOperationalControls` y `renderPropertyUpdateRows`, `CommercialTicketsRepository::propertyUpdateControl`.
# 2. La tarjeta del inmueble y sus acciones
Las acciones de la tarjeta sirven sobre **cualquier inmueble** que el cargo pueda ver, no solo los propios. La excepción es eliminar, que pide ser el consultor/a del inmueble o tener todo el equipo. Ninguna cambia el consultor/a, salvo Transferir.
## 2.1 La tarjeta
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Foto, código, título y dirección | Portada, número, «Tipo en barrio» y dirección | `foto_portada`, `posts` y `jet_cct_inmuebles` | Sin foto dice «Sin fotografía» | La vista |
| Etiquetas | Estado, precio atípico, negocio, destinación, Premium y portales con destacado | `jet_cct_inmuebles` y `scm_property_price_reviews` | «Solicitado» si hay una solicitud de destacado sin activar | La vista |
| Precio | Arriendo al mes y venta | `precio_arriendo`, `precio_admin`, `precio_venta` | El arriendo es el **total** (canon + administración + IVA si aplica). La venta no suma administración | La vista |
| Características y consultor/a | Habitaciones, baños, área, parqueaderos, estrato y nombre de quien lo tiene | `jet_cct_inmuebles` y `jet_cct_funcionarios` | Área construida o, si falta, privada. El nombre actual; si no está, el guardado en el inmueble | La vista |
| Última actualización | Fecha y si está al día, por vencer o vencido | `jet_cct_inmuebles` | La regla del plazo; la píldora solo sale en los públicos | La vista |
| Historial / Transferir | Todo lo que se ha hecho, o pasarlo a otra persona | Secciones 2.3 y 2.4 | — | `inmueble_ver_historial` / `inmueble_transferir` |
| Mandato de inmueble arrendado | Abre el contrato de mandato sin tarea ni hoja de cierre | `jet_cct_contratos_arrendamiento` | Solo si tiene contrato de arrendamiento | Pestaña `mandatos`, `mandato_crear` y `mandato_inmueble_arrendado` |
| Continuar ingreso, Aviso nuevo y Eliminar | Del código adelantado o del borrador | Secciones 1.5 y 2.7 | — | Los de esas secciones |
| Editar / Actualizar | Abren el formulario | Sección 3 | Editar, solo en `En borrador`. Actualizar, solo públicos | `inmueble_editar` / `inmueble_actualizar` |
| Publicar | Formulario | Ver la sección 3.8 | En borrador, «Por publicar» o no público. Un código adelantado no se publica sin su información | `inmueble_publicar` |
| Despublicar / Cambiar estado | Abren su ventana | Secciones 2.5 y 2.6 | Despublicar, si está público o en Negocio desistido | `inmueble_despublicar` / `inmueble_cambiar_estado` |
| Destacar | Pide destacarlo en un portal | `skc_destacado_solicitudes` | Público y sin destacado activo. Pide portal y razón, y descuenta un cupo. Quien administra destacados puede marcar «Ya lo destaqué en el portal» | `destacados_gestionar` |
| Liberar destacado | Quita el destacado de un portal o de todos | Las mismas tablas | No lo quita del portal: avisa al encargado. En Finca Raíz y Ciencuadras el cupo ya se gastó | `destacados_gestionar` |
| Texto para WhatsApp y Ficha | Copia el texto de arriendo o de venta; abre la ficha | `jet_cct_inmuebles` | Si falta el precio, el texto queda sin acción y dice qué falta | La vista |

Código: `CommercialDashboardView::renderPropertyCards`, `src/Commercial/PropertyWhatsAppText.php`, `public/assets/js/commercial-dashboard.js`, `commercial-property-whatsapp.js`.
## 2.2 La ficha
Ventana con toda la información del inmueble. La abre quien ve Inmuebles y, con sus límites, quien llega desde una tarea, un estudio, una cotización, Actualizaciones o Avisos.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Encabezado, fotos y video | Código, tipo, estado, negocio, texto para WhatsApp y Ver en la página web; galería y recorrido de YouTube | `jet_cct_inmuebles`, `posts` y `video` | El video va cerrado hasta abrirlo | Poder ver el inmueble |
| Condiciones comerciales | Canon, venta, administración, negocio, IVA y total mensual | `jet_cct_inmuebles` y ficha web | La fórmula del total del arriendo; dice qué suma | El mismo |
| Ficha técnica | Espacios, áreas, estrato, edad, copropiedad, matrícula, referencia catastral y uso del suelo | `jet_cct_inmuebles`; lo vacío se completa con la ficha web | El área de terreno sale si la tiene o si su tipo la pide | El mismo |
| Ubicación | Ciudad, barrio, dirección, dirección física, punto de referencia y mapa | `jet_cct_inmuebles` | — | El mismo |
| Contactos y llaves | Consultor/a, propietario con documento, celular y correo, arrendatario y dónde están las llaves | `jet_cct_funcionarios`, `jet_cct_propietarios` y `jet_cct_inmuebles` | Las llaves, solo si hay algún dato | El mismo |
| Destacados en portales | Activos, pendientes e historial | `skc_destacado_solicitudes` y `jet_cct_inmuebles_destacados` | Solo consulta. Últimos 20 movimientos | Pestaña Inmuebles |
| Características y descripción | Interiores, exteriores, zonas sociales, alrededores y texto | `jet_cct_inmuebles` y sus catálogos | — | El mismo |

Código: `CommercialPropertiesRepository::propertyDetail`, `CommercialDashboardView::renderPropertyDetailModalContent`.
## 2.3 Historial del inmueble
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Línea de tiempo | Todo en orden, de lo más nuevo a lo más viejo | 14 tablas (abajo) | Hasta 300 movimientos | `inmueble_ver_historial` |
| Secciones por fuente y contratos | Cada una con su conteo; arrendamientos y mandatos aparte | Las mismas | Hasta 80 por sección y 120 contratos | `inmueble_ver_historial` |
| Registros por confirmar | Los que apuntan a este inmueble por un número y a otro por el otro | Las mismas | No se cuentan ni se corrigen solos | `inmueble_ver_historial` |
| PDF | Descarga el historial con membrete | El mismo contenido | — | `inmueble_ver_historial` |

Fuentes: `jet_cct_historial_del_inmueble`, `jet_cct_gestiones_cobro`, `jet_cct_tickets`, `jet_cct_contratos_arrendamiento`, `jet_cct_contrato_mandato`, `jet_cct_cierres`, `jet_cct_revisiones_servicios`, `jet_cct_revision_preventiva`, `jet_cct_revision_correctiva`, `jet_cct_cotizacion_mantenimiento`, `jet_cct_estudios_aseguradoras`, `jet_cct_actualizaciones`, `jet_cct_cct_llamadas` y `jet_cct_recaptaciones`. Código: `src/Commercial/CommercialPropertyHistory.php`, `src/Support/PropertyIdentity.php`, `src/Support/PropertyHistoryReport.php`.
## 2.4 Transferir
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| ¿Transferir a? y Guardar | Cambia el consultor/a | `jet_cct_funcionarios`, `jet_cct_inmuebles`, `postmeta`, `jet_rel_941` | Solo a personal activo de los cargos comerciales. Cambia también la ficha web y queda «Traslado» en el historial | `inmueble_transferir` |

Es la única forma de cambiar el consultor/a: Editar, Actualizar y Publicar no lo cambian. Código: `src/Commercial/CommercialPropertyTransfer.php`.
## 2.5 Cambiar estado
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Nuevo estado y observación | Público, En borrador, En cierre, En proceso de cierre, Ocupado, Arrendado, Vendido, Desistido, Vetado o No publicar | Lista fija | No deja elegir el actual. La observación es opcional | `inmueble_cambiar_estado` |
| Guardar estado | Cambia el inmueble y la ficha web | `jet_cct_inmuebles` y `postmeta` (`estado`) | Queda «Cambio de estado» en el historial. Al elegir Público no guarda: abre Publicar inmueble, con sus revisiones y su permiso. Al pasarlo a Arrendado o Vendido **solo cambia el estado**: no pide motivo ni avisa al propietario. Para eso está Despublicar | `inmueble_cambiar_estado` |

Código: `CommercialPropertiesRepository::changeStatus`.
## 2.6 Despublicar
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Solicitudes del propietario | Las que se cierran con esta acción y la respuesta | `jet_cct_solicitudes_actualizacion` | Solo si hay | `inmueble_despublicar` |
| Estado y motivo | Arrendado, Desistido, Ocupado, Vendido o Vetado; y el motivo del catálogo | Lista fija y glosario 343 de WordPress | Los dos son obligatorios | `inmueble_despublicar` |
| ¿Con qué inmobiliaria? | Busca o agrega una | `jet_cct_inmobiliarias` | Opcional. Sale en Arrendado y Vendido, o si el motivo habla de otra inmobiliaria | `inmueble_despublicar` |
| Información adicional y evidencia | Texto y foto | — | Opcionales; JPG o PNG | `inmueble_despublicar` |
| Guardar | Lo retira | `jet_cct_inmuebles`, `postmeta`, `jet_cct_despublicaciones`, `jet_cct_historial_del_inmueble` | Avisa por correo al propietario, al consultor/a y a los marcados. Los portales lo quitan en su próxima sincronización | `inmueble_despublicar` |

Código: `src/Commercial/CommercialPropertyUnpublishService.php`.
## 2.7 Eliminar
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Eliminar código adelantado | Lo saca del inventario | `posts`, `jet_cct_inmuebles`, `jet_rel_941` | Solo si nunca se publicó. Sus avisos se conservan | `inmueble_eliminar_adelantado` |
| Eliminar inmueble | Un borrador con su información | Las mismas | Nunca publicado y sin negocio desistido. Se guarda una copia de la fila en la ficha web y se cierra su revisión de precio | `inmueble_eliminar` (se marca aparte) |
| Motivo | Texto obligatorio | — | 5 letras o más. Queda en el historial y en una nota de la tarea | El de la acción |

La ficha web va a la papelera y la tarea queda sin inmueble, lista para reservar otro código. Código: `CommercialPropertyEntryService::discardAdvanceCode`.
# 3. El formulario del inmueble
Un solo formulario sirve para cuatro cosas. Los campos salen de `resources/forms/property-entry.json`; cada uno se muestra según la oferta, el tipo y la destinación.

| Operación | Desde dónde | En qué estado | Permiso |
|---|---|---|---|
| Ingresar | Desde la tarea | Código nuevo o adelantado | `ingresar_inmueble` y `ver_ticket` |
| Editar | Tarjeta, tarea o Solicitudes del propietario | En borrador | `inmueble_editar`; desde la tarea, `ingresar_inmueble` |
| Actualizar | Tarjeta, Actualizaciones, Avisos a propietarios, Oportunidades de renta | Público | `inmueble_actualizar` |
| Publicar | Tarjeta o Precios atípicos | En borrador, «Por publicar» o no público | `inmueble_publicar` |

En las tablas de los pasos, la columna Permiso es la de la operación.
## 3.1 Antes del primer paso
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Generar código adelantado / Ingresar desde cero | Reserva el código para pegar el aviso primero, o abre los pasos | `posts` y `jet_cct_inmuebles` | Solo si la tarea no tiene inmueble. El código queda «En borrador» y ligado a la tarea | `ingresar_inmueble` |
| Autoguardado y pasos con pendientes | Conserva lo escrito y dice qué falta en cada paso | Navegador de la persona | Una copia por tarea y código | El de la operación |

## 3.2 Paso 1 · Datos
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Solicitudes del propietario y consultor/a | Las pendientes que esa acción cierra, con su respuesta; y el consultor/a, sin poder cambiarlo | `jet_cct_solicitudes_actualizacion` y ficha web | No salen al ingresar. El consultor/a se cambia con Transferir | El de la operación |
| ¿Qué se actualizó?, información y evidencia | Solo al actualizar | Glosario 514 | La primera es obligatoria | `inmueble_actualizar` |
| Tipo de captación y código anterior | Nueva o Recaptación | Glosario | El código anterior solo en recaptación. No se cambian al actualizar ni al publicar de nuevo | El de la operación |
| Propietario | Busca por nombre o documento, o registra uno nuevo | `jet_cct_propietarios` | Obligatorio | El de la operación |
| Oferta, tipo y destinación | Tarjetas para elegir | Términos de WordPress | Definen qué se pide después | El de la operación |
| Llenado inteligente | Dicta o escribe y la IA llena | Servicio de IA del panel | Solo al ingresar en este paso. No cambia lo que ya está lleno | `ingresar_inmueble` |

## 3.3 Paso 2 · Detalles
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Propiedad horizontal y copropiedad | Sí o No; busca o registra la copropiedad | `jet_cct_copropiedades` | La copropiedad es opcional y trae horarios y zonas sociales | El de la operación |
| Áreas | Construida, privada y de terreno | — | La privada solo en propiedad horizontal; la de terreno solo en los tipos que la llevan | El de la operación |
| Espacios | Habitaciones, baños, parqueadero, depósito, vigilancia y piso | — | Según el tipo | El de la operación |
| Precios | Arriendo, venta, administración y responsable de IVA | — | Según la oferta. El IVA se pregunta solo en destinación comercial | El de la operación |
| Año, antigüedad, avalúo, referencia y matrícula | Datos legales | — | El avalúo es obligatorio y mayor que cero. Avisa si la referencia catastral ya está en otro inmueble | El de la operación |
| Estrato, procedencia, amoblado y aviso | Datos comerciales | Glosarios | La procedencia es el medio de la tarea y no se cambia. «¿Presenta aviso?» lo calcula el sistema | El de la operación |
| Horarios, llaves, RNT, Club PPH y permutas | Datos adicionales | Glosarios y `jet_cct_club_pph` | El aliado se pide si la procedencia es Club PPH; las permutas, si hay venta | El de la operación |
| Uso del suelo | PDF | Archivos | Opcional, hasta 6 MB | El de la operación |
| **Datos según el tipo de inmueble** — en prueba | Terreno que corresponde al precio, frente, altura, entrada para camiones, ascensor y administración incluida | `scm_property_land` y `scm_property_type_data` | Muestra solo lo del tipo elegido. No frena guardar: lo que queda a medias es un pendiente. Desde aquí nunca se valida el terreno | El de la operación |
| **Así se leería publicado** — en prueba | Precio en letras, valor por m² y cuánto se paga al mes | Lo escrito en el formulario | Valor por m² = precio ÷ área. Al mes = canon + administración + IVA de 19 % sobre el canon. Si la administración ya venía incluida, no la suma dos veces. En fincas usa el área del terreno, mientras que la revisión de precio usa la construida | El de la operación |

## 3.4 Paso 3 · Ubicación y paso 4 · Características
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| País, departamento, ciudad, barrio y ruta | Listas ligadas entre sí; la ruta se llena sola | `jet_cct_barrios` (`ruta_asignada`) y catálogos | El barrio debe ser de la ciudad elegida. **Un barrio sin ruta no deja guardar** | El de la operación |
| Registrar barrio nuevo | Nombre, ruta, ubicación y código postal | `jet_cct_barrios` | Queda para todo el equipo y en el historial de rutas | El de la operación |
| Direcciones, conjunto, punto de referencia y coordenadas | Datos del lugar | — | Las coordenadas son opcionales | El de la operación |
| Características y tipo de apartamento | Internas, externas, alrededores y zonas sociales, con buscador; loft, dúplex o penthouse | Catálogos de características y glosario | Sugiere las comunes del barrio. El tipo, solo en apartamentos | El de la operación |

## 3.5 Paso 5 · Título y descripción y paso 6 · Fotos y video
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Escribir con IA | Propone título y descripción con lo ya lleno | Servicio de IA del panel | Tiene un número limitado de versiones | El de la operación |
| Portada y galería | Sube, ordena y edita fotos | Archivos de WordPress | JPG o PNG, hasta 1 MB. Mínimo 12 fotos (6 en locales, lotes y bodegas) y máximo 30. A un inmueble que ya tenía menos se le pide conservar las que tenía | El de la operación |
| Crear video con fotos / Subir un video a YouTube | Arma un video vertical, o publica uno en el canal | Fotos del inmueble | — | El de la operación; para YouTube, `videos_publicar_youtube` |
| Video del inmueble | Enlace de YouTube | `video_del_inmueble` | El campo dice «opcional», pero **para publicar es obligatorio** | El de la operación |

## 3.6 Paso 7 · Revisión de precio y Datos que no cuadran
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Revisión del valor por m² | Características, valor del inmueble, del sector y variación | `jet_cct_inmuebles` | La regla de la sección 1.11. Sale al publicar y al editar; al actualizar, solo con Excepciones de precio. Al editar solo informa | El de la operación |
| Cómo sale el número e «Ir al dato» — en prueba | Precio ÷ área, con cuántos se comparó, y botones al área, al precio o a la ubicación | El mismo cálculo | Nunca dice cuáles inmuebles: eso es de gerencia. Los botones salen fuera del rango | El de la operación |
| Pedir la revisión — en prueba | Abre la excepción | `scm_price_exceptions` | Ver la sección 1.11 | El de la operación |
| **Datos que no cuadran** — en prueba | Lista de lo que hay que corregir o confirmar, y un aviso junto a cada campo | `scm_property_checks` y `resources/inmuebles/revision-formulario.json` | **Corregir**: no puede ser. **Confirmar**: es raro; se marca «Está bien así» y se dice por qué | El de la operación |

**Qué revisa «Datos que no cuadran».**

| Tema | Regla |
|---|---|
| Corregir siempre | Arriendo igual o mayor que la venta; habitaciones, baños o parqueaderos con decimales; dice que tiene parqueadero y la cantidad es 0; punto del mapa fuera de la región |
| Áreas | Fuera del rango del tipo (apartamento 25 a 700 m², bodega 30 a 30.000…); privada mayor que construida; cambio al doble o a la mitad |
| Precios | Fuera del rango del tipo; venta menor de 40 o mayor de 1.200 veces el arriendo; cambio al doble o a la mitad; administración igual o mayor que el arriendo; avalúo igual o mayor que la venta |
| Datos | Vivienda con estrato comercial; sin habitaciones o sin baños; más de 15; antigüedad que no cuadra con el año |
| Ubicación y repetidos | Punto a más de 1 km del barrio; otra ficha con la misma matrícula o la misma dirección en el barrio |
| Características y texto | Dice que no tiene algo y está marcado; el título o la descripción no coinciden con negocio, área, precio, espacios, amoblado, parqueadero o barrio |

Al ingresar o editar nada frena. Al publicar o actualizar hay que resolver todo. Lo confirmado vale para ese valor: si cambia, se vuelve a preguntar. La regla está en el servidor. Código: `src/Commercial/PropertyChecks/`, `public/assets/js/commercial-property-checks.js`.
## 3.7 Qué pasa al guardar
| Operación | Qué cambia | Dónde queda |
|---|---|---|
| Ingresar | Crea o completa el inmueble en borrador. La tarea pasa a «En proceso» y «Por publicar» | `posts`, `postmeta`, `jet_cct_inmuebles`, `jet_cct_historial_del_inmueble` («Captación»), `jet_cct_historial_del_ticket`; en recaptación, `jet_cct_recaptaciones` |
| Editar | Guarda y sigue en borrador. No envía correos, salvo que se responda al propietario | `jet_cct_inmuebles` y `postmeta` |
| Actualizar | Pone `fecha_actualizacion` en hoy, suma una actualización y atiende las solicitudes del propietario. Avisa por correo y WhatsApp al propietario y al equipo | `jet_cct_actualizaciones` e historial («Actualizado») |
| Todas | Cada precio o característica que cambia, con el valor de antes, el nuevo, quién y desde dónde | `scm_property_changes` |

Cambiar las fotos o el video de un inmueble publicado también renueva el plazo de actualización. Un doble clic no guarda dos veces (`scm_property_entry_requests`).
## 3.8 Qué pasa al publicar
1. Revisa «Datos que no cuadran» (en prueba) y el valor por m². Si algo frena, no se publica.
2. Exige foto de portada, tipo de inmueble y enlace del video.
3. Pone el inmueble y la ficha web en **Público**. La fecha de publicación es la de la primera vez y no cambia al publicar de nuevo; en ese caso el plazo empieza hoy.
4. Si es la primera vez, cierra la tarea: Nueva queda **Captado** y Recaptación, **Recaptado**. Si estaba arrendado, vendido o recibido, no toca la tarea.
5. Si llegó por el Club PPH y no se habían dado, suma los puntos al aliado (`jet_cct_club_pph`, `jet_cct_historial_puntos_pph`, `jet_cct_historial_fondos_pph`).
6. Guarda cómo entró la captación (sección 1.10).
7. Avisa por correo y WhatsApp al propietario, al consultor/a, a quien lo ingresó y a los marcados en Notificaciones internas.

Código: `src/Views/CommercialPropertyEntryView.php`, `src/Commercial/CommercialPropertyEntryService.php`, `CommercialPropertyOperationService.php`, `CommercialPropertyMediaService.php`, `PropertyChangeLog.php`, `public/assets/js/commercial-property-entry.js`.
# 4. Avisos en fachada
Los plazos son los que comparten los paneles en `jet_cct_confi_sistema`. La regla está en un solo sitio (`SignState`):

| Caso | Regla |
|---|---|
| Aviso puesto (`presenta_aviso` = Sí) | Cuenta desde el último retoque o, si no hay, desde que se puso. Vence a los 45 días en arriendo, 60 en venta y 70 en arriendo o venta. **Vencido** si días ≥ plazo; **por vencer** si faltan 10 días o menos |
| Aviso por poner | Cuenta desde la captación. **Atrasado** si pasan más de 5 días |
| Puesto sin fecha | No se sabe si está al día. Avisos por resolver y el mapa lo dicen; el panel de la sección 4.2 lo cuenta al día |

Solo cuentan los inmuebles publicados cuyo propietario quiere aviso (`desea_aviso` = Sí).
## 4.1 Añadir aviso
Registra un aviso nuevo o un retoque (`?tab=anadir_aviso`). La ve quien tenga la pestaña `anadir_aviso`; para guardar hace falta `registrar_aviso`.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Aviso nuevo / Retoque de aviso | Elige qué se registra | — | — | `registrar_aviso` |
| Tarea y código | Consulta el inmueble | `jet_cct_tickets` y `jet_cct_inmuebles` | El aviso nuevo exige tarea, y una tarea lleva uno solo. El retoque no la necesita | `registrar_aviso` |
| Barrio, tipo y categoría; ¿pegó aviso? y motivo | Datos del inmueble y resultado de la visita | `jet_cct_barrios` y glosarios | En el retoque los datos se toman del inmueble, y si no lo pegó pide el motivo. La ruta sale del barrio (nuevo) o del inmueble (retoque) | `registrar_aviso` |
| Aviso señuelo y cantidad | Sí o No; de 1 a 1.000 | — | Si no pegó, la cantidad es 0 | `registrar_aviso` |
| Promocionado por e inmobiliarias presentes | Quién más promociona | Glosario 161 y `jet_cct_inmobiliarias` | Se puede agregar una inmobiliaria nueva; no se repite por tildes o mayúsculas | `registrar_aviso` |
| Fotografías y ubicación actual | De 1 a 3 fotos, y el GPS | Archivos y `skc_ubicacion_inmuebles_mapa` | Las fotos son obligatorias; la ubicación, opcional | `registrar_aviso` |
| Guardar aviso | Registra la visita | `jet_cct_retoques`, historial del inmueble y de la tarea | Todo queda junto o no queda nada. Un reintento no lo duplica | `registrar_aviso` |

**Qué más cambia.**
- El aviso nuevo pone `presenta_aviso` = Sí y la fecha del aviso.
- El retoque pone la fecha de retoque y también `fecha_actualizacion`: renueva el plazo de actualización del inmueble. Si trae tarea, la deja «En proceso» y «Retocando».
- Si no se pegó, `presenta_aviso` y `desea_aviso` quedan en No y el inmueble sale del control de avisos.
- Si el motivo es Arrendado, Vendido o No quiere promoción, el retoque **despublica** el inmueble y lo anota en `jet_cct_despublicaciones`.
- A quien cobra por aviso (Configuración › Avisos en fachada) un retoque pegado le crea su reporte de pago en `jet_cct_reportes_avisos`, con el valor `valor_aviso`. Sale un correo a quien lo registró, con copia a los marcados.

Código: `src/Views/CommercialSignView.php`, `src/Commercial/CommercialSignService.php`, `public/assets/js/commercial-signs.js`.
## 4.2 Avisos en fachada · Control de retoques y nuevos
Panel de retoques, avisos nuevos y rutas (`?tab=avisos`). La ve quien tenga la pestaña `avisos`; sin todo el equipo, los de sus inmuebles. En Mi portafolio se llama **Avisos pendientes**.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Retoque de avisos / Avisos nuevos | Los ya puestos y los que faltan por poner: código, funcionario, barrio, gestión, estado, días, mapa y acción | `jet_cct_inmuebles` | La regla de aviso puesto y la de aviso por poner | `avisos` |
| Rutas x barrio, Rutas x ruta y Copiar tabla | Listas agrupadas con dirección, punto de referencia, funcionario, celular y mapa | La misma tabla | Todos los que llevan aviso | `avisos` con todo el equipo |
| Código, gestión, barrio y estado | Filtros | La misma tabla | Pendientes = todo lo que no está al día | `avisos` |
| Detalle | Propietario, llaves, precios, áreas y dirección | La misma tabla | Lo que falta dice «No registrado» o «Consultar CRM» | `avisos` |

Código: `CommercialDashboardView::renderOperationalControls` y `renderSignControlRows`, `CommercialTicketsRepository::signControl`.
## 4.3 Avisos registrados (y Mis avisos)
Los avisos nuevos y retoques registrados (`?tab=avisos&vista=registro`). Mismo permiso; sin todo el equipo o desde Mi portafolio, solo los que registró la persona.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Todos, Avisos nuevos, Retoques | Píldoras con su conteo | `jet_cct_retoques` | Cuentan con los filtros, menos el tipo | `avisos` |
| Filtros | Buscar, código, ¿pegó el aviso?, barrio, ruta, desde, hasta y funcionario | La misma tabla | Funcionario solo con todo el equipo | `avisos` |
| Tabla | Aviso y fecha, inmueble, tarea, ubicación, si lo pegó y por qué, funcionario y acciones | La misma tabla | 30 por página, del más nuevo al más viejo | `avisos` |
| Ver aviso, tarea y ficha | Fotos, ubicación y página pública del aviso; abre la tarea o el inmueble | `jet_cct_retoques` y `skc_ubicacion_inmuebles_mapa` | — | `avisos`; `ver_ticket` para la tarea |
| Historial del aviso — en prueba | Ver la sección 4.5 | `scm_sign_periods` | — | Activación › Aviso que vio el cliente |

Código: `src/Views/CommercialSignRegistryView.php`, `src/Commercial/Signs/CommercialSignRegistry.php`.
## 4.4 Avisos por resolver — en prueba
Una fila por inmueble publicado con todo lo que tiene pendiente (`?tab=avisos&vista=resolver`). La ve quien tenga la pestaña `avisos` y esté incluido en Activación › Control de avisos; sin todo el equipo, los de sus inmuebles.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Rutas sin responsable | Lo dice una vez, arriba | `scm_route_changes` | También cuenta al responsable inactivo | Todo el equipo |
| Todos | Inmuebles con algo pendiente | `jet_cct_inmuebles`, `jet_cct_barrios`, `jet_cct_rutas` | Se calcula en el momento: al corregir, sale solo | `avisos` |
| Vencidos, Sin colocar, Por vencer, Sin fecha | Según el aviso | `jet_cct_inmuebles` | `SignState` | `avisos` |
| Ruta por corregir | El barrio no está en el catálogo o no tiene ruta; el inmueble no tiene ruta o va por otra | Las tres tablas | Un barrio fuera de cobertura no cuenta | `avisos` |
| Falta saber si llevan aviso | La ficha no lo dice | `desea_aviso` vacío | No cuentan como pendientes | `avisos` |
| Van por otra ruta a propósito | Los que alguien aceptó, con su porqué | `scm_sign_incidents` | Si la ruta cambia, vuelven a salir | `avisos` |
| Filtros y tabla | Buscar, ruta y consultor/a. Columnas: inmueble, qué pasa, ruta y responsable, consultor/a y qué hacer | Las mismas tablas | Primero lo más atrasado. Hasta 300 filas. Consultor/a, solo con todo el equipo | `avisos` |
| Registrar retoque o aviso | Abre Añadir aviso con el inmueble puesto | — | — | `registrar_aviso` |
| Pasar a la Ruta X | Cambia la ruta de ese inmueble | `jet_cct_inmuebles` y `scm_route_changes` | Pide motivo y se puede deshacer en el mapa | `rutas_editar` y Rutas en el mapa |
| Es a propósito / Volver a revisar | Acepta que vaya por otra ruta, o lo revierte | `scm_sign_incidents` | Motivo de 8 letras o más | `rutas_editar` y Rutas en el mapa |

`scm_sign_incidents` guarda desde cuándo está cada motivo y cómo terminó: corregida o retirada. Lo que está a tiempo no se guarda. Mercadeo y Gerencia reciben un correo al día, en horario laboral. Al propietario nunca se le escribe. Código: `src/Commercial/Signs/SignControl.php`, `SignControlNotifier.php`, `src/Views/CommercialSignControlView.php`, `public/assets/js/commercial-sign-control.js`.
## 4.5 Historial de cada aviso
Ventana con los períodos en que estuvo puesto el aviso. El historial se guarda siempre; el botón sale a quien tenga el módulo Aviso que vio el cliente (en prueba).

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Días puesto en total | Suma de los tramos | `scm_sign_periods` | Dice «al menos» si alguna fecha no se sabe | `avisos` |
| Tramos | Desde, hasta, cómo empezó y terminó, barrio, ruta y días | La misma tabla | Un retoque no reinicia la cuenta. Un cambio de ruta, barrio o negocio abre otro tramo | `avisos` |

`bin/follow-up-worker.php` anota los cambios cada 15 minutos. Lo de antes se armó una vez con `jet_cct_retoques` y las despublicaciones. Código: `src/Commercial/Signs/SignPeriods.php`, `src/Views/CommercialSignPeriodsView.php`.
# 5. Mapa de cobertura
Herramientas › Inteligencia inmobiliaria › Mapa de cobertura (`?tab=mapa_barrios`). Muestra por barrio los inmuebles públicos y los arrendados. La ve quien tenga la herramienta `mapa_barrios`; muestra los de toda la empresa.
## 5.1 El mapa y sus filtros
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Mapa | Barrios oficiales y un punto por inmueble; en 3D, una columna por barrio | `jet_cct_inmuebles` y `cartagena-barrios.geojson` (MIDAS) | El barrio sale de las coordenadas; sin ellas, del nombre y sus equivalentes. Verde más oscuro = más inmuebles; rojo = sin presencia | `mapa_barrios` |
| Píldoras | Arriendo públicos, arrendados, venta, arriendo o venta, con su conteo | `jet_cct_inmuebles` y `jet_cct_contratos_arrendamiento` | Arrendado = su último contrato está `Entregado` o `Por recibir`. Lo encendido manda en todos los cálculos | `mapa_barrios` |
| Barrios, tipo, localidad, consultor/a y presencia | Filtros | Los mismos datos | Presencia «sin» lista los barrios donde no hay ninguno | `mapa_barrios` |
| Ruta y destinación — en prueba | Filtros | `jet_cct_rutas` y `jet_cct_inmuebles` | Salen con Rutas en el mapa | Activación › Rutas en el mapa |
| Analizar por | Cambia lo que pinta el mapa: cantidad, valor por m², canon, estrategia, rutas o demanda | — | Ver las secciones siguientes | `mapa_barrios` |
| Población, 3D, girar, limpiar y Guía | Públicos o arrendados; botones del mapa | — | Población solo sirve en cantidad, valor por m² y canon | `mapa_barrios` |

## 5.2 El panel
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Barrios sin presencia y barrios con más inmuebles | Cuántos no tienen, y los primeros 40 | Los datos del mapa | Con los filtros puestos | `mapa_barrios` |
| Precio por m² y canon | Promedio, mediana, desviación y coeficiente de cada grupo | `jet_cct_inmuebles`; en arrendados, el canon del contrato | Con 4 o más se quitan los atípicos (1,5 veces el rango intercuartil). Coeficiente = desviación ÷ promedio: hasta 15 % Precisa, hasta 30 % Aceptable, más Dispersa | `mapa_barrios` |
| Públicos frente a arrendados | Cuánto más o menos piden | Los mismos | (promedio público ÷ promedio arrendado − 1) × 100 | `mapa_barrios` |
| Por tipo y por destinación | Barras con cantidad y porcentaje | `jet_cct_inmuebles` | Los más pequeños van en «Otros» | `mapa_barrios` |
| Detalle del barrio | Cantidad por grupo, arrendados, viviendas DANE 2018, muestra mínima y sus inmuebles | Los mismos y el censo que trae el mapa | Participación = arrendados ÷ todo lo de arriendo. **No es la ocupación del barrio** | `mapa_barrios` |
| Representativo o «Faltan N» | Si hay suficientes inmuebles | Viviendas del barrio | n = N·Z²·0,25 ÷ (e²·(N − 1) + Z²·0,25). De entrada, 90 % de confianza y 20 % de error (Configuración › Herramientas) | `mapa_barrios` |

## 5.3 Analizar por cantidad, valor por m² o canon
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Color por clase | Más oscuro, más alto. Gris, sin muestra suficiente | Los datos del mapa | Clases de igual ancho: k = 1 + 3,322 · log₁₀ n, redondeado hacia arriba; n = barrios representativos | `mapa_barrios` |
| Tabla de frecuencias | Rango, marca de clase, cantidad, porcentaje y acumulado | Los mismos | Marca de clase = punto medio | `mapa_barrios` |

Con solo Venta encendida no se muestra: estas clases son de arriendo.
## 5.4 Analizar por estrategia
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Explorar | Zona por abrir | Los datos del mapa | No hay inmuebles en arriendo | `mapa_barrios` |
| Revisar precios | Lo publicado está caro | Los mismos | El valor por m² público está una clase o más por encima del arrendado | `mapa_barrios` |
| Captar más | Se arrienda mucho y hay poca oferta | Los mismos | Arrendados ≥ 60 % (configurable) | `mapa_barrios` |
| Impulsar promoción | Hay oferta y poco se arrienda | Los mismos | Arrendados < 30 % (configurable) y hay públicos | `mapa_barrios` |
| Sostener | En equilibrio | Los mismos | Ninguna de las anteriores | `mapa_barrios` |

Se revisan en ese orden. Necesita encendidas las dos píldoras de arriendo. Con solo venta dice «Diagnóstico de ventas pendiente».
## 5.5 Analizar por demanda — en prueba
En qué barrios buscan los clientes. La cuenta la hace **solo Reportes** (`reportes/demanda/territorio`). Sin las tareas de todo el equipo, cada quien ve solo sus clientes.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Qué buscan, año, mes, hasta y tipo | Filtros | Reportes | Desde 2024. El corte queda en la dirección, con los nombres que usa Gestión Financiera | `mapa_barrios` y Activación › Mapa de demanda |
| Rangos | Todos, 3 % o más, del 1 % a menos del 3 %, menos del 1 % y sin coincidencia | Reportes | Porcentaje sobre las búsquedas con una sola zona | El mismo |
| Búsquedas únicas | Total, con una zona, con alternativas y sin zona | Reportes | Cada búsqueda cuenta una vez, aunque tenga varias tareas | El mismo |
| Ficha del barrio | Búsquedas, participación, de dónde salió el barrio, cierres e inmuebles publicados hoy | Reportes | Los inmuebles de hoy no se restan de las búsquedas | El mismo |
| Decir dónde queda / Zonas revisadas | Ubica un nombre que no está en el mapa; muestra el historial y permite revertir | `scm_zone_equivalences` | Pide fuente y motivo. Vale para todo el equipo, Reportes y Gestión Financiera. Solo se agregan filas | `zonas_homologar` (se marca aparte) |

La respuesta de Reportes se guarda 10 minutos. Código: `src/Commercial/Tools/DemandMap.php`, `ZoneEquivalences.php`, `public/assets/mapa-demanda/`, `public/assets/js/commercial-demand-map.js`.
## 5.6 Analizar por rutas de avisos y «Cómo va cada ruta» — en prueba
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Color y lista de rutas | Cada barrio con el color y el número de su ruta (gris, sin ruta); responsable, barrios, inmuebles y avisos de cada una | `jet_cct_barrios` (`ruta_asignada`), `jet_cct_rutas` y `scm_route_changes` | — | `mapa_barrios` y Activación › Rutas en el mapa |
| Pintar el mapa por | Usa una cifra de la tabla como color | La tabla de abajo | Hasta cinco grupos con igual número de rutas | El mismo |
| Tabla › Avisos | Avisos, al día, por vencer, vencidos, sin colocar, sin vencer y retoques al mes | `jet_cct_inmuebles` | Sin vencer = (al día + por vencer) ÷ (esos + vencidos). Retoques al mes = suma de 30 ÷ plazo de cada aviso puesto | El mismo |
| Tabla › Precios | Valor por m² y canon de publicados y arrendados, y venta por m² | Los datos del mapa | Promedio sin atípicos. Con menos de 5 dice «Muy pocos» y no pinta | El mismo |
| Tabla › Inmuebles | Barrios, inmuebles y reparto por negocio, tipo o destinación | Los datos del mapa | Porcentaje sobre los de la ruta | El mismo |
| Tabla › Demanda | Búsquedas, publicados hoy y búsquedas por publicado | Reportes | Búsquedas por publicado = búsquedas ÷ publicados. Solo las que piden un barrio | El mismo, más Mapa de demanda |
| Ficha de la ruta | Sus cifras y los avisos por atender | Los mismos | Primero los más vencidos | El mismo |

Son dos rutas distintas: los inmuebles, los precios y la demanda van por la del **barrio**; los avisos, por la del **inmueble**, que es la que se recorre. Código: `src/Commercial/Routes/RouteCatalog.php`, `public/assets/js/commercial-routes-compare.js`.
## 5.7 Editor de rutas — en prueba
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Pintar barrios | Se elige una ruta y se tocan los barrios | `jet_cct_barrios` | Nada cambia hasta guardar | `rutas_editar` (se marca aparte) |
| Sin ruta y Fuera de cobertura | Barrios pendientes, con dos sugerencias; o saca de la lista uno que no se atiende | `resources/rutas/propuestas.json`, la ruta del barrio más cercano y `scm_route_changes` | Ninguna se aplica sola. Para dejarlo fuera no puede tener ruta | `rutas_editar` |
| Por revisar | Inmuebles por otra ruta, barrios repetidos y ubicaciones por corregir | Las mismas tablas | Un punto es dudoso si queda fuera de la zona, a más de 2 km de su barrio o igual al de otro | `rutas_editar` |
| Rutas | Barrios, avisos y responsable; Asignar o Cambiar | `scm_route_changes` | El responsable debe estar activo | `rutas_editar` |
| Revisar y guardar | Dice cuántos inmuebles y avisos se mueven; pide el motivo | `jet_cct_barrios`, `jet_cct_inmuebles`, `postmeta` | Pasan los inmuebles que seguían la ruta del barrio. Los que van por otra, solo si se marca la casilla | `rutas_editar` |
| Unir barrios repetidos | Deja uno, con los inmuebles de los dos | Las mismas | No deja si son de ciudades distintas o si el que sobra está en una zona de transporte | `rutas_editar` |
| Historial y deshacer | Cada guardado | `scm_route_changes` | Se deshace completo o no se deshace | `rutas_editar` |

No cambia los avisos ya registrados, las tareas ni la fecha de actualización de los inmuebles. Lo que se cambie vale para todo el equipo, aunque el módulo esté en prueba. Código: `src/Commercial/Routes/RouteChanges.php`, `public/assets/js/commercial-routes-map.js`.
## 5.8 Inmuebles sin ubicación
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Lista | Sin coordenadas y con un barrio que no está en el mapa | `jet_cct_inmuebles` | — | `mapa_barrios` |
| Barrio / Ubicar | Le pone un barrio del catálogo, o guarda el punto que se toca | `jet_cct_barrios`, `latitud` y `longitud` | El barrio trae ciudad, ruta, coordenadas y código postal. Los dos quedan en el historial | `inmueble_actualizar`; sin todo el equipo, los suyos |

Código: `src/Commercial/Tools/PropertyLocationService.php`, `PropertyMapService.php`, `src/Views/CommercialPropertyMapView.php`, `public/assets/js/commercial-property-map.js`.
# 6. Herramientas
Cada una es su propia página y se da por aparte en Configurar permisos › Herramientas. No guardan datos de los inmuebles, salvo el mapa y el Plan estratégico.
## 6.1 Simulador de ingreso neto del propietario
Calcula cuánto le queda al propietario cada mes y hasta cuánto podría ser su crédito preaprobado. Permiso: `simulador_ingreso_neto`.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Propietario registrado o no | Busca por cédula o NIT y trae sus contratos, o se escriben los datos | Contratos de arrendamiento, mandatos y propietarios | Nombre, documento, celular y correo son obligatorios en el PDF | La herramienta |
| Canon, duración y administración | Datos de cada inmueble | El contrato o lo escrito | Duración mínima para el crédito: 12 meses | La herramienta |
| Comisión | Porcentaje sobre canon + administración, más IVA | `jet_cct_confi_sistema` (`tasa_administracion_arriendo`, `iva`) | (canon + administración) × tasa, y a eso su IVA | La herramienta |
| Garantía con aseguradora | Se elige la aseguradora | `jet_cct_confi_sistema` | (canon + administración + IVA del canon) × tasa | La herramienta |
| Seguro de servicios públicos | Prima y cuotas | `jet_cct_confi_sistema` | Valor asegurado × tasa. Hasta 4 cuotas sin intereses; desde 5, cuota fija con la tasa de préstamo | La herramienta |
| Berkley y Seguros Mundial | Pólizas sobre el canon anual | `jet_cct_confi_sistema` | Berkley: canon × 12 × tasa + servicios + expedición, hasta 4 cuotas. Mundial: (canon × 12 × tasa + expedición) + IVA, hasta 12. Además se descuenta la prima del canon ÷ 12 como garantía mensual | La herramienta |
| Lo que recibe mes a mes | Tabla de 12 meses | El cálculo | La cuota de la póliza solo pesa en los meses en que se paga | La herramienta |
| Ingreso neto mensual | Total de sus inmuebles | El cálculo | Canon − comisión − garantía − (póliza ÷ 12) − otros. En contratos traídos se descuenta como mínimo el 15 % del canon | La herramienta |
| Crédito preaprobado | Tope de referencia | `owner_credit_settings` | Ingreso neto × meses de política (3 de entrada) | La herramienta |
| Plazo y tasa | Cuotas y tasa estimada | `owner_credit_settings` y la tasa de usura de datos.gov.co | Plazo = contrato más largo − 2 meses. Tasa = la de referencia, sin pasar la usura mensual ((1 + E.A.)^(1/12) − 1) | La herramienta |
| ¿Necesita algo? | Servicios, administración, reparaciones u otros | Lo escrito | Dice si el crédito lo cubre | La herramienta |
| PDF y mensaje para WhatsApp | Lo que se le entrega | El servidor recalcula todo | No es una aprobación del crédito | La herramienta |

Código: `src/Commercial/CommercialNetIncomeSimulator.php`, `CommercialOwnerPreapprovalService.php`, `CommercialOwnerPreapprovalPdf.php`, `CommercialCreditUsuryRate.php`, `public/assets/js/commercial-tools.js`.
## 6.2 Calculadora de ganancia ocasional
Estima el impuesto por vender un inmueble. Permiso: `ganancia_ocasional`. Todo se calcula en el navegador y no se guarda.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Contribuyente, UVT y fechas | Datos del vendedor | Lo escrito; la UVT de entrada es $ 52.374 | Años = días ÷ 365,25 | La herramienta |
| Valores | Venta, compra, mejoras, valorizaciones y gastos | Lo escrito | Utilidad = venta − (compra + mejoras + valorizaciones) − gastos, nunca menos de cero | La herramienta |
| Condiciones | Giro ordinario, vivienda y exención | Lo escrito | Renta ordinaria si es giro ordinario o si tiene menos de 2 años | La herramienta |
| Impuesto estimado, Guía y Limpiar | Resultado; definiciones y normas | El cálculo | Ganancia ocasional: (utilidad − exención) × 15 %. Exención: hasta 5.000 UVT si es vivienda y cumple los requisitos. Renta: utilidad × la tasa escrita (35 % sugerido en persona jurídica) | La herramienta |

Código: `CommercialToolsView::occasionalGain`, `commercial-tools.js` (`calculateGain`).
## 6.3 Calculadora de mercado
Precio por m² según los inmuebles registrados. Permiso: `calculadora_mercado`.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Filtros | Ruta, barrio, estrato, tipo, categoría, destinación, habitaciones, edad máxima, parqueadero, depósito y vigilancia | `jet_cct_inmuebles` y `jet_cct_barrios` | Habitaciones es exacto; edad, hasta | La herramienta |
| Estado del inmueble | Casillas con su conteo | `jet_cct_inmuebles` | De entrada: público, arrendado, vendido, ocupado, en cierre y en proceso de cierre | La herramienta |
| Estadística de venta y de arriendo | Muestra, promedio, mediana y límites | `jet_cct_inmuebles` | Valor por m² = precio ÷ área. Límites = promedio ± 1 desviación. Con menos de 5 avisa que la muestra es pequeña | La herramienta |
| Coeficiente, desviación y percentiles | Estadística completa | Los mismos | Coeficiente = desviación ÷ promedio; más de 30 % es dispersión alta | `mercado_vista_completa` (se marca aparte) |
| Tabla de control | Cada inmueble con su valor; se incluye o se excluye. Excluir atípicos, Restablecer, Exportar CSV y Ver ficha | Los mismos | Atípico = fuera de 1,5 veces el rango intercuartil, con 4 o más | `mercado_vista_completa` |

Código: `src/Commercial/Tools/MarketStatsService.php`, `public/assets/js/commercial-calculators.js`.
## 6.4 Muestras de otras inmobiliarias — en prueba
Bloque de la Calculadora de mercado y de Precios atípicos. Son precios de anuncios, no de contratos, y no entran al promedio.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Buscar más muestras | Lee los avisos del barrio | Metrocuadrado, Araújo & Segovia, Asesorar, ACR e Inverfin; quedan en `scm_market_samples` y `scm_market_searches` | Solo con el botón. Una fuente leída hace menos de 7 días no se vuelve a pedir | `mercado_vista_completa` o `inmueble_precio_atipico` |
| Muestras que se comparan | Cuántas, mediana y promedio | `scm_market_samples` | Mismo barrio y área entre 80 % y 120 %. Sin repetidas ni inmuebles nuestros | El mismo |
| Avisos que no se comparan | Con el porqué | La misma tabla | — | El mismo |
| Agregar a mano y quitar | Agrega un aviso o lo quita con motivo | La misma tabla | El que se quita no vuelve | El mismo |
| Portales para mirar | Solo enlaces: Ciencuadras, Properati y Mercado Libre; Fincaraíz, enlace y a mano | — | Sus términos no permiten leerlos | El mismo |

Un aviso que no se ha visto en 60 días ya no se usa. Código: `src/Commercial/MarketSamples/`, `src/Views/MarketSamplesView.php`, `commercial-market-samples.js`.
## 6.5 Calculadora de aseo
Cotiza el servicio de aseo. Permiso: `calculadora_aseo`.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Datos del servicio | Metros, jornada, distancia, dificultad, trabajador, cliente y dirección | Lo escrito | Desde el grado 4 pide visita técnica o fotos | La herramienta |
| Subtotal, IVA y total | Lo que paga el cliente | `jet_cct_confi_sistema` y `options` (`aseo_tramos_m2`, `aseo_transporte`, `aseo_insumos`) | Ver abajo | La herramienta |
| Lo que ve el cliente | Servicio, transporte e insumos | El cálculo | El subtotal repartido según el costo de cada uno | La herramienta |
| Costos y márgenes | Costo directo, precio contratista, utilidades | El cálculo | — | `aseo_vista_interna` (se marca aparte) |
| PDF cliente, inmobiliaria y funcionario | Cotización, y dos con costos | El servidor | Se habilitan después de calcular | La herramienta; los de costos, `aseo_vista_interna` |

**Fórmula.** Mano de obra = horas del tramo × (salario ÷ 240) × (1 + prestaciones) × (1 + recargo de jornada + recargo de dificultad), al mil superior. Transporte: contratista, la mitad de dos pasajes; funcionario, tarifa por distancia × 2. Insumos = m² × costo por m² (× 1,5 desde el grado 5), al mil superior. Precio contratista = costo directo × (1 + margen contratista). **Subtotal = precio contratista ÷ (1 − margen inmobiliaria)**, al mil superior. Total = subtotal + IVA. Recargos: nocturna 35 %, dominical diurna 75 %, dominical nocturna 110 %; dificultad de 0 a 6: 0, 5, 10, 20, 30, 45 y 60 %. Por encima del último tramo se suma una hora por cada 50 m². Código: `src/Commercial/Tools/CleaningCalculator.php`, `CleaningSettings.php`, `CleaningQuotePdf.php`.
## 6.6 Generador UTM
Crea enlaces de campaña para saber de dónde llegan las visitas. Permiso: `generador_utm`.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| URL de destino | A dónde lleva | Lo escrito | Conserva los parámetros y el ancla que ya traía; reemplaza los `utm_*` | La herramienta |
| Medio | Lista única de medios | Configuración › Medios | Va igual en `utm_source` y `utm_medium` | La herramienta |
| Campaña, contenido y término | Datos del enlace | Lo escrito | Minúsculas, sin tildes ni espacios. No deja `general`, `inmueble_view` ni `event_click`. Una campaña ya registrada se envía tal cual | La herramienta |
| Generar y copiar | Arma el enlace y lo copia | — | — | La herramienta |
| Campañas del catálogo y del tracker | Se tocan para usarlas | `commercial_utm_catalog`; `jet_cct_tracker_logs` y `jet_cct_tracker_camps` | La lista del tracker se guarda 15 minutos | La herramienta |

Código: `src/Commercial/Tools/UtmLinkBuilder.php`, `UtmCatalog.php`, `UtmTrackerOptions.php`, `public/assets/js/commercial-utm.js`.
## 6.7 Plan estratégico
El plan de cada año: gestiones, objetivos, metas, tareas del plan y campañas. Permiso para verlo: `plan_estrategico`. Para cambiarlo: `plan_estrategico_editar` (se marca aparte).

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Año del plan | Cambia de año, con cuántos objetivos tiene | `jet_cct_objetivos` | Metas, tareas y campañas toman el año de su objetivo | La herramienta |
| Indicadores: mis tareas pendientes, objetivos, metas, metas vencidas, tareas y campañas | Conteos del año que abren su lista | `jet_cct_objetivos`, `jet_cct_metas`, `jet_cct_tareas`, `jet_cct_campanas` | Pendiente mía = soy responsable y no está Completado. Vencida = fecha límite pasada y no Realizado | La herramienta |
| Pestañas, recorrido y filtros | Mis tareas y Gestiones; de una gestión se baja a objetivos, metas, tareas y campañas. Buscar y filtrar por responsable, estado, gestión, tipo de campaña o medio | Las mismas tablas | Los filtros cambian según la lista | La herramienta |
| Bitácora y resultados | Avances de la tarea o de la campaña | Las mismas tablas | Anota quien es responsable o quien puede editar | La herramienta |
| Nuevo, Editar, Copiar a otro año y Eliminar | Formularios; eliminar pide confirmación | Las mismas tablas | Copiar lleva el objetivo con sus metas | `plan_estrategico_editar` |
| Meta ligada al presupuesto y Actualizar con Reportes | Toma su valor y su avance de Reportes | `plan_estrategico_presupuesto` y Reportes | Realizado al llegar al 100 %; En Proceso con algo ejecutado; si no, Sin realizar | `plan_estrategico_editar` |
| Enlaces del presupuesto y Glosario | Presupuesto y resultado, Reportes gerenciales y definiciones | Configuración › Plan estratégico | — | `presupuesto_resultado` y `reportes_gerenciales`; el glosario, la herramienta |

Código: `src/Views/StrategicPlanView.php`, `src/Commercial/Strategy/`, `public/assets/js/commercial-strategy.js`.
## 6.8 Oportunidades de renta
Cuánto rinde cada inmueble público frente a su avalúo catastral. Está en Inteligencia inmobiliaria. Permiso: `calculadora_rentabilidad`; lista los de toda la empresa.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Rentabilidad desde y hasta, y gestión | Filtros | — | Sin filtro no lista nada | La herramienta |
| Valor comercial | Estimado | Ficha web (`avaluo-catastral`) | Arriendo: avalúo ÷ 80 %. Arriendo o venta: el precio de venta | La herramienta |
| Renta bruta y ajustada | Porcentajes | `precio_arriendo` | Bruta = canon × 12 ÷ valor comercial. Ajustada = canon × (1 − 10 %) × 12 ÷ valor comercial | La herramienta |
| Diferencia frente al avalúo | Porcentaje, en venta | `precio_venta` | Precio ÷ avalúo − 1 | La herramienta |
| Actualización | Última actualización, cambio de precio, cambio de avalúo y fecha del avalúo | `jet_cct_inmuebles` y ficha web | — | La herramienta |
| Tabla | De mayor a menor | Los mismos | En arriendo filtra por la renta ajustada; en venta, por la diferencia. Hasta 500 filas; dice cuántos no se pudieron calcular | La herramienta |
| Sin avalúo catastral | Lista por consultor/a, con Ficha y Actualizar. También sale al entrar al Inicio | Ficha web | Públicos con avalúo vacío o en cero | Los suyos; los de todos con `rentabilidad_equipo` (se marca aparte) |

El 80 % y el 10 % se cambian en Configuración › Herramientas (`commercial_rentabilidad`). Código: `src/Commercial/Tools/RentabilityCalculator.php`, `src/Views/CommercialRentabilityView.php`.
# 7. Qué no se comprobó
- Qué módulos están hoy en prueba y cuáles activos para todos: es una configuración del servidor.
- Qué cargos tienen cada permiso y qué valores hay hoy en los plazos, las tasas y los márgenes. Aquí van los de entrada que trae el código.
- El cálculo interno de lo que entrega Reportes (demanda, informe de promoción, calidad y presupuesto): está en otro proyecto.
- Si las plantillas de WhatsApp están aprobadas y si los envíos llegan. No se abrió ninguna pantalla: todo sale de leer el código.
