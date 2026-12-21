# Plan de implementación: barrios, cierres, seguimiento con IA y encuesta de calidad

**SKC SuCasa Inmobiliaria · Panel comercial (`dashboard-comercial`) · Diciembre de 2026**

> **Estado (21 de diciembre de 2026).** Alcance: solo este panel; Reportes, Cartera y portales van aparte.
>
> - **Hecho:** varios barrios por cliente y aviso de campos obligatorios ([llamadas-registro-y-tarea.md](../llamadas-registro-y-tarea.md)); alertas de seguimiento con su pantalla, Registrar gestión y Configuración ([alertas-de-seguimiento.md](../alertas-de-seguimiento.md)).
> - **Hecho también:** presupuesto mínimo y máximo con administración, ayuda de la IA en las alertas y cierre y postergación de arriendo con códigos y soporte ([motivos-cierre-y-desistimiento.md](../motivos-cierre-y-desistimiento.md)).
> - **Hecho, en prueba** (se activa en Configuración › Encuestas de atención): encuesta al cliente (Etapa 4), con el mismo sistema en el panel inmobiliario para los casos cerrados. Cómo quedó, con su plantilla definitiva `scm_encuesta_calidad_v1`: [encuesta-de-calidad.md](../encuesta-de-calidad.md).
> - **Hecho:** barrios sugeridos por el sistema, con cálculo fijo y sin IA ([llamadas-registro-y-tarea.md](../llamadas-registro-y-tarea.md#sugerir-barrios)).
> - **Pendiente:** muestra aleatoria de encuestas sin respuesta y vista de demanda por barrio.
> - **Fase 5, sin empezar: necesidades, captaciones y publicaciones** (pedido del 21 de diciembre; temas 6 y 7 del expediente, con partes del 1). Lo de este panel: solicitud de Mercadeo con su clave (plan 2026-12-21, 001 a 014) y su vínculo con precaptación, tarea, campaña e inmueble; en la búsqueda, los barrios por identificador, los estratos aceptados, el canon sin administración y la fecha en que lo necesita. Lo de Reportes: la misma `ref` en ejecución, captaciones y publicaciones, y la consulta de eventos con zona horaria, versión y cursor. Lo de Finanzas: las reglas de conciliación de las 14 fichas.
> - **Decidido:** alertas permanentes para todas las tareas de arriendo abiertas; escalan a gerencia, gerencia comercial y captación y actualización; la encuesta la responde el solicitante y la revisan gerencia comercial y gerencia.
> - **Cambió al implementar:** los eventos se leen de las tablas que ya existen (`TaskEventReader`), sin la tabla `wp_scm_task_events`; el número de búsqueda es el de la tarea, porque trasladar no crea otra.
>
> Este documento es la hoja de ruta completa. Cada etapa empieza con un recuadro **«En palabras sencillas»** para quien no es técnico, y sigue con el detalle para desarrollo: datos, servidor, pantallas, permisos, avisos y pruebas.
>
> Versión resumida para gerencia: [guia-para-gerencia.md](guia-para-gerencia.md) · Presentación: [presentacion-seguimiento-con-ia.pptx](presentacion-seguimiento-con-ia.pptx)

## Índice

1. [Alcance y documentos de origen](#1-alcance-y-documentos-de-origen)
2. [Cómo está hoy el panel](#2-cómo-está-hoy-el-panel)
3. [Etapa 0 · Base común](#3-etapa-0--base-común)
4. [Etapa 1 · Barrios](#4-etapa-1--barrios)
5. [Etapa 2 · Cierre y postergación con códigos](#5-etapa-2--cierre-y-postergación-con-códigos)
6. [Etapa 3 · Seguimiento automático con IA](#6-etapa-3--seguimiento-automático-con-ia)
7. [Etapa 4 · Encuesta independiente de calidad](#7-etapa-4--encuesta-independiente-de-calidad)
8. [Etapa 5 · Reportes gerenciales (otra aplicación)](#8-etapa-5--reportes-gerenciales-otra-aplicación)
9. [Plantillas de WhatsApp propuestas](#9-plantillas-de-whatsapp-propuestas)
10. [Pruebas y criterios de aceptación](#10-pruebas-y-criterios-de-aceptación)
11. [Riesgos y cómo se controlan](#11-riesgos-y-cómo-se-controlan)
12. [Decisiones pendientes](#12-decisiones-pendientes)
13. [Lista de cumplimiento de las reglas del panel](#13-lista-de-cumplimiento-de-las-reglas-del-panel)

---

## 1. Alcance y documentos de origen

| Bloque | Documento de origen | Qué pide |
|---|---|---|
| A. Barrios y demanda | Nota «Sobre los barrios y la IA» y sección 6 del PDF | Separar el barrio del anuncio, los solicitados, los recomendados por la IA, los aceptados y el barrio final |
| B. Cierre y postergación | PDF *Cierre, postergación y calidad de atención*, secciones 1 a 4 y 6 | Resultados R01–R08 y A01/A02, motivos M00–M24, postergaciones P01–P15, evidencia y auditoría |
| C. Seguimiento con IA | `Politica-IA-Colocacion-SKC-2027.md` | Plazos en horas hábiles, motor de reglas cada 5 min, «Mis alertas», Supervisión e indicadores |
| D. Encuesta de calidad | `SKC-Encuesta-y-conciliacion.zip` (`Calidad.php`, `Integracion.php`, `WhatsApp.php`, `encuesta.php`, `schema.sql`, pruebas y contrato de Reportes) | Invitación por WhatsApp, formulario público y comparación con lo interno |

**Ajuste respecto a los documentos:** el seguimiento se plantea como **funcionamiento permanente**, no como piloto con fechas. Los plazos de la matriz quedan como valores iniciales que gerencia puede editar, con versión.

**Fuera de alcance:** cambiar metas, presupuestos o compensación, y modificar `estado_administrativo`.

---

## 2. Cómo está hoy el panel

| Tema | Situación actual | Dónde |
|---|---|---|
| Barrio | Un solo texto `barrio` en la llamada y la tarea. Con código de inmueble toma el barrio del inmueble y queda bloqueado; sin código se escribe. «Sin preferencia» se escribe a mano | [CommercialCallsService.php:157](../../src/Commercial/Calls/CommercialCallsService.php#L157), [CommercialCallsService.php:813](../../src/Commercial/Calls/CommercialCallsService.php#L813) |
| Catálogo de barrios | `wp_jet_cct_barrios`, con ciudad, ruta y coordenadas | `LocationCatalogService`, `CommercialPropertyNeighborhoodService` |
| Cerrar / postergar | Lógica dentro del controlador; motivo de una lista sin código estable | [CommercialApiController.php:1035](../../src/Http/Controller/CommercialApiController.php#L1035), [CommercialApiController.php:1131](../../src/Http/Controller/CommercialApiController.php#L1131) |
| Motivos | Listas editables en Configuración, más el glosario 1463 de WordPress | `CommercialTaskReasons`, [motivos-cierre-y-desistimiento.md](../motivos-cierre-y-desistimiento.md) |
| Otra inmobiliaria | Catálogo normalizado | `CompetitorAgencies` (`wp_jet_cct_inmobiliarias`) |
| Plazo de atención | Cuenta días, no horas hábiles | `CommercialSlaService` |
| Días hábiles y festivos | Ya existe | `ColombiaBusinessCalendar` |
| Reactivar postergadas | Ya existe (7 a. m.) | `CommercialPostponedResumer`, `bin/resume-postponed-tasks.php` |
| IA | MiniMax configurado por `.env` | `MiniMaxChat`, `CommercialTaskAssistant`, `CommercialCallsSmartFill`, tabla `scm_commercial_task_analyses` |
| Historial de la tarea | Respuestas, seguimientos y notas en tres tablas | `wp_jet_cct_historial_del_ticket`, `wp_jet_cct_seguimiento_ticket`, `wp_jet_cct_notas_ticket` |
| Cotizaciones / estudios | Tablas propias, ligadas a la tarea | `wp_jet_cct_cotizacion_inmuebles`, `wp_jet_cct_estudios_aseguradoras` |
| `id_busqueda` | **No existe** en el panel | — |
| Vista «Inteligencia de demanda › Supervisión» | **No existe**. Inteligencia inmobiliaria solo tiene Oportunidades de renta y Mapa de cobertura | `CommercialRentabilityView::SECTIONS` |

---

## 3. Etapa 0 · Base común

> **En palabras sencillas:** antes de poner alarmas hay que darle al panel tres cosas. Un **número único para cada búsqueda del cliente**, aunque la tarea se traslade. Un **diario de todo lo que pasa** en cada tarea (llamadas, cotizaciones, respuestas, citas). Y un **reloj que solo cuenta horas laborales**. Sin esto las alarmas se equivocarían.

### 3.1 Número de búsqueda (`id_busqueda`)

- Columna nueva `id_busqueda` en `wp_jet_cct_tickets`, con un script `bin/add-search-id-field.php` que usa `CctFieldInstaller` y se corre con `--aplicar`.
- Una tarea nueva toma su propio `_ID`. La tarea que nace de un **traslado o duplicado hereda** el `id_busqueda` de la original.
- Las tareas anteriores se rellenan con `id_busqueda = _ID`.
- Se expone a Reportes para agrupar la conversión «por búsqueda única».

### 3.2 Registro de eventos (`wp_scm_task_events`)

Es la fuente incremental que pide la política (sección 5): «cambios desde una fecha y cursor».

| Columna | Contenido |
|---|---|
| `id` | Autoincremental (sirve de cursor) |
| `id_evento` | Clave única e idempotente: origen + id de origen + tipo |
| `id_tarea`, `id_busqueda` | Tarea y búsqueda |
| `tipo` | `asignacion`, `reasignacion`, `intento_contacto`, `respuesta_cliente`, `mensaje_automatico`, `cotizacion_enviada`, `sin_oferta`, `cita_confirmada`, `cita_cancelada`, `visita_efectuada`, `estudio`, `decision`, `contrato`, `entrega`, `postergacion`, `reactivacion`, `cierre`, `traslado`, `nota` |
| `canal` | Llamada, WhatsApp, correo, presencial, enlace público… |
| `id_inmueble` | Si aplica (cotización, cita, visita) |
| `id_empleado` | Actor real (`wp_jet_cct_funcionarios.id_empleado`), o vacío si fue el sistema o el cliente |
| `fecha` | Timestamp Unix, hora de Bogotá en la vista |
| `es_humano`, `es_avance` | Marcas calculadas al registrar |
| `origen_tabla`, `origen_id` | Referencia al registro original, sin copiar texto privado |
| `fuente_confiable` | Si la hora es confiable (para «No medible») |

**Dónde se escribe** (un solo `TaskEventRecorder::record()` llamado desde):
- `SeguimientoService::saveTicketResponse` y las notas de `CommercialApiController`;
- `CommercialQuotesService`, al **enviar** la cotización (el borrador no cuenta);
- `public/calendar-api.php`, para citas confirmadas o canceladas y visitas efectuadas;
- `CommercialStudiesService`;
- cerrar, postergar, activar, trasladar y reasignar (Etapa 0.4);
- la respuesta del cliente desde su enlace público (`PublicTaskAccess`);
- los `*Notifier` que envían avisos automáticos al cliente, como `mensaje_automatico`, que **nunca** cuenta como gestión humana.

**Relleno histórico:** un script `bin/backfill-task-events.php` lee las tres tablas de historial, las cotizaciones, los estudios y el calendario. Sirve para la vista histórica sin avisos.

### 3.3 Reloj de horas hábiles (`BusinessHoursClock`)

- Clase nueva en `src/Support/`, apoyada en `ColombiaBusinessCalendar` para los festivos.
- Horario inicial: lunes a viernes de 08:00 a 12:00 y de 14:00 a 18:00; sábado de 08:00 a 12:00; sin domingos ni festivos. Zona `America/Bogota`.
- Funciones: `addMinutes(inicio, minutos)`, `elapsedMinutes(a, b)`, `isOpen(t)`, `nextOpening(t)`.
- El horario se guarda **versionado** en `Settings` (`control_servicios_comerciales_config`, clave `seguimiento_horario`) y cada cálculo registra la versión que usó.

### 3.4 Una sola puerta para cerrar y postergar (`TaskClosureService`)

- Se saca la lógica de `close()` y `postpone()` del controlador a un servicio que usen los cuatro caminos: Cerrar, Postergar, cierre desde el estudio y Marcar vendido.
- En una sola transacción: estado, motivo, registro del cierre (Etapa 2), evento (0.2), captura de la encuesta (Etapa 4) y `TaskTouch::stamp()`, que marca `fecha_actualizacion` y `cct_modified`.
- Así se evita duplicar el registro cuando una tarea se cierra desde el estudio, como pide el PDF.

### 3.5 Archivos de la Etapa 0

| Nuevo / cambia | Archivo |
|---|---|
| Nuevo | `bin/add-search-id-field.php`, `bin/backfill-task-events.php` |
| Nuevo | `src/Commercial/Events/TaskEventRecorder.php`, `TaskEventRepository.php` |
| Nuevo | `src/Support/BusinessHoursClock.php` |
| Nuevo | `src/Commercial/TaskClosureService.php` |
| Cambia | `CommercialApiController` (close, postpone, activate, traslado), `CommercialQuotesService`, `CommercialStudiesService`, `public/calendar-api.php`, `SeguimientoService` |
| Pruebas | `BusinessHoursClockTest` (festivos, sábado, franjas, límites exactos), `TaskEventRecorderTest` (idempotencia), `TaskClosureServiceTest` |

---

## 4. Etapa 1 · Barrios

> **En palabras sencillas:** hoy la tarea guarda un solo barrio y se mezclan cosas distintas. Vamos a guardar por separado el barrio del anuncio, los barrios que pide el cliente (puede pedir varios), los que el sistema le sugiere, los que acepta y el barrio donde terminó arrendando. Así sabremos dónde hay demanda sin inventario.

### 4.1 Datos: `wp_scm_task_barrios`

| Columna | Contenido |
|---|---|
| `id_tarea`, `id_busqueda` | Tarea y búsqueda |
| `id_barrio` | `_ID` de `wp_jet_cct_barrios` (no texto libre). `0` = «Sin preferencia» |
| `papel` | `anuncio`, `solicitado`, `recomendado`, `aceptado`, `final` |
| `fuente` | `consultor`, `ia`, `calculo`, `cliente`, `inmueble` |
| `motivo` | Para `recomendado`: por qué se sugiere (vecino, misma ruta, inventario en presupuesto) |
| `id_empleado`, `fecha` | Autor y fecha |

- Clave única `(id_tarea, papel, id_barrio)`.
- La columna `barrio` actual de la tarea **se conserva** con el primer barrio solicitado, o el del anuncio, para que los reportes y vistas actuales sigan funcionando.

### 4.2 Captura

| Papel | Cómo se llena |
|---|---|
| Anuncio | Se copia del inmueble al crear la llamada o la tarea. Fijo |
| Solicitados | `<select multiple>` con los barrios del catálogo, que `scm-multiselect.js` muestra con burbujas y buscador. «Sin preferencia» es excluyente. Va en el formulario de llamada (`commercial-calls.js`), en el de tarea y en la tarjeta de la tarea |
| Recomendados | Botón **«Sugerir barrios»** en la tarea (y opcional al registrar la llamada) |
| Aceptados | El consultor/a marca cuáles sugerencias aceptó el cliente |
| Final | Se pide al cerrar (Etapa 2), si se conoce |

- `CommercialCallsSmartFill` pasa a devolver `barrios: []`: el texto del prompt pide una lista.
- `NEIGHBORHOOD_NEEDED` cambia a «Elige al menos un barrio o Sin preferencia».

### 4.3 Recomendador (`NeighborhoodRecommender`)

1. **Cálculo fijo, sin IA:** barrios del catálogo que estén cerca (coordenadas) o en la misma ruta de los solicitados, y donde haya inventario publicado (`CommercialQuotesRepository`) del **tipo pedido** y con **canon dentro del presupuesto**. No se infiere un presupuesto a partir del precio del anuncio.
2. **IA (opcional):** `MiniMaxChat` ordena los candidatos y redacta una línea de explicación. **Solo puede devolver barrios de la lista candidata**: el servidor descarta cualquier otro.
3. Si la IA falla, se muestran los candidatos del cálculo fijo.

### 4.4 Demanda por barrio

- Vista **Inteligencia de demanda › Demanda por barrio**: búsquedas por barrio solicitado frente a inmuebles disponibles en el barrio.
- Se separan oferta a la fecha de la búsqueda y oferta al cierre del mes.
- Cada búsqueda cuenta una vez en el total, aunque pida tres barrios.
- Se distinguen el barrio del anuncio, el solicitado y el final.

### 4.5 Archivos, permisos y pruebas

- **Nuevos:** `src/Commercial/Neighborhoods/TaskNeighborhoods.php`, `NeighborhoodRecommender.php`; vista `DemandIntelligenceView` (pestaña Demanda).
- **Cambian:** `CommercialCallsService`, `CommercialCallsSmartFill`, `commercial-calls.js`, `CommercialTicketModalView`, `CommercialTicketsRepository` (filtro por barrio solicitado).
- **Endpoints** en `CommercialActionRouter`: `task_barrios_save`, `task_barrios_suggest`, `demand_by_neighborhood`. Validan `canAct`/`canSubview` y la tarea en el alcance de la persona.
- **Cada cambio** marca las dos fechas con `TaskTouch::stamp()` y deja una nota en el historial.
- **Pruebas:** guardar varios barrios sin duplicar, exclusividad de «Sin preferencia», que el recomendador nunca devuelva barrios fuera del catálogo y conteo único por búsqueda.

---

## 5. Etapa 2 · Cierre y postergación con códigos

> **En palabras sencillas:** al cerrar una tarea el consultor/a dirá primero qué pasó (arrendó con nosotros, con otra inmobiliaria, directo con el dueño, desistió, no se sabe…) y después el motivo principal. Para decir que arrendó por fuera se necesita una prueba. Al postergar se pide una fecha de regreso y el próximo paso. El cliente nunca ve estos datos internos.

### 5.1 Catálogo con códigos estables

Se amplía `CommercialTaskReasons`. Cada opción pasa a ser `{codigo, etiqueta, categoria, version, activo, equivalencias[]}`.

**Resultados:**

| Código | Resultado | Validación |
|---|---|---|
| R01 | Arrendó con SKC | Vincular contrato y entrega (`TaskDeliveries`). Una aprobación sola no basta |
| R02 | Arrendó directamente con el propietario | Confirmación y referencia de evidencia |
| R03 | Arrendó con otra inmobiliaria | Evidencia. Nombre de `CompetitorAgencies` o «No informado» |
| R04 | Arrendó sin indicar con quién | Confirmación del arriendo; intermediario desconocido |
| R05 | Desistió sin arrendar | Motivo declarado y fuente |
| R06 | No se logró contacto | Intentos y última gestión. No se infiere que arrendó |
| R07 | Estudio rechazado | Vincular el estudio. Si hay alternativas, la búsqueda sigue abierta |
| R08 | Desenlace sin confirmar | Qué falta. Va a revisión y no cuenta como pérdida confirmada |
| A01 / A02 | Duplicado o traslado | Vincular la tarea de origen o de destino. Excluido de pérdidas |

**Motivos (M):**
- **Inventario:** M01 Barrio sin oferta · M02 Tipo no disponible · M03 Características incompatibles · M04 Inmueble retirado u ocupado.
- **Precio:** M05 Presupuesto insuficiente · M06 Mejor oferta económica · M07 Sin acuerdo económico.
- **Atención:** M08 Demora en respuesta · M09 Demora al cotizar · M10 Falta de seguimiento · M11 Demora en visita · M12 Inconformidad con la atención.
- **Inmueble o propietario:** M13 Mal estado del inmueble · M14 Propietario desistió.
- **Requisitos:** M15 No cumple condiciones · M16 No consiguió codeudor · M17 Rechazo de aseguradora.
- **Decisión personal:** M18 Circunstancias personales · M19 Ya no requiere inmueble · M20 Decidió comprar.
- **Contacto y zona:** M21 Sin respuesta tras seguimiento · M22 Datos de contacto errados · M23 Fuera de cobertura.
- **Excepción:** M24 Otro, con detalle obligatorio · M00 Motivo desconocido, con informe de lo que se intentó verificar.

**Postergaciones (P):** P01 Contactar después a petición del cliente · P02 Mudanza futura · P03 Espera terminación del contrato actual · P04 Espera disponibilidad del inmueble · P05 Espera oferta compatible · P06 Documentos pendientes · P07 Busca codeudor · P08 Espera respuesta de aseguradora · P09 Espera respuesta del propietario · P10 Negociación pendiente · P11 Reparaciones o adecuaciones · P12 Viaje o indisponibilidad temporal · P13 Decisión familiar o empresarial · P14 Sin respuesta temporal · P15 Otro, con detalle obligatorio.

**Compatibilidad:**
- Las etiquetas actuales y el glosario 1463 de WordPress quedan como `equivalencias`.
- «Encontró otro inmueble» **no** se reclasifica sola como R02.
- «Otro» sigue funcionando como hoy (`resolveOther`), pero dentro del código M24/P15.
- Se edita en **Configuración › Actividades comerciales › Motivos**, que ya existe. Los códigos no se editan, solo las etiquetas, y cada cambio sube la versión.

### 5.2 Datos

**Columnas nuevas en `wp_jet_cct_tickets`** (con `bin/add-task-closure-fields.php`): `resultado_codigo`, `motivo_codigo`, `motivo_fuente` (`declarado | inferido | revision`), `evidencia_ref`, `revision_calidad`, `catalogo_version`, `no_contactar`, `postergaciones_seguidas`. Se conservan `motivo_cierre` y `motivo_postergacion`.

**Tabla nueva `wp_scm_task_closures`**: una fila por cierre o postergación. Una corrección agrega otra fila con `corrige_a` y nunca se borra la anterior.

| Grupo | Campos |
|---|---|
| Siempre | `id_evento`, `id_tarea`, `id_busqueda`, `tema`, `id_empleado` (responsable), `actor`, `fecha`, `estado_previo`, `accion`, `catalogo_version` |
| Cierre sin éxito | `resultado`, `motivo_principal`, `motivos_secundarios`, `fuente_motivo`, `etapa`, `ultima_gestion` |
| Postergación | `motivo_postergacion`, `fecha_retomar`, `responsable`, `proxima_accion`, `pausa_acordada` (`si | no | desconocido`), `evento_acuerdo`; en P14: `ultimo_intento`, `canal`, `fecha_reintento` |
| Arriendo externo (R02–R04) | `canal_confirmacion`, `fecha_confirmacion`, `evidencia_tipo`, `evidencia_id`, `inmueble_ofrecido_skc` (`si | no | desconocido`) |
| Otra inmobiliaria (R03) | `inmobiliaria_conocida`, `inmobiliaria_id` o nombre normalizado |
| Si se conoce | `barrio_final`, `tipo_final`, `canon_final` (**NULL si falta, nunca 0**), `administracion_incluida`, `codigo_inmueble_final` |
| Auditoría | `fuente`, `nivel_respaldo`, `revisor`, `fecha_revision`, `conclusion`, `accion_correctiva` |

### 5.3 Pantallas

**Cerrar:**
1. Se elige el resultado (R/A).
2. Aparecen solo los campos que aplican.
3. Para R02–R04, la evidencia se elige de **los eventos de la misma búsqueda**: un mensaje entrante, un correo, una llamada con constancia o una nota presencial fechada. Si es de otra tarea sin vínculo, se rechaza.
4. Una nota del consultor/a sola queda como «pendiente de corroboración».

**Para M08–M12** hay un campo «Lo que dijo el cliente», aunque contradiga la cronología. El consultor/a no se califica a sí mismo.

**Postergar:**
- Pide código P, fecha futura (la vencida se rechaza), responsable, próxima acción y pausa acordada (con evento si dice que sí).
- Muestra el número de aplazamientos.

**Bloqueo de contacto:**
- Si el cliente pidió no recibir mensajes, se marca `no_contactar`.
- Eso bloquea respuestas al cliente, encuestas y sugerencias de contacto de la IA.

**Historial:**
- El aviso al cliente sigue llevando solo la observación.
- Pruebas, competidor y conclusión del supervisor **nunca** salen en mensajes al cliente.

### 5.4 Servidor

- `TaskClosureService` (Etapa 0.4) valida permisos, propiedad, fecha y estado previo, con **error por campo** (422).
- **Idempotencia por `id_evento`** (un token del formulario): el mismo contenido devuelve el resultado anterior; un contenido distinto devuelve 409.
- Todo en una transacción, con `TaskTouch::stamp()`.
- Reactivación: se mantiene `CommercialPostponedResumer` a las 7 a. m. del día previsto o el siguiente día hábil, con el mismo `id_busqueda`, y una sola vez.
- Segunda postergación seguida sin avance: aviso al supervisor (regla de la Etapa 3). No se cierra sola.

### 5.5 Reportes del panel

`CommercialReasonsReport` (Reportes › Motivos de cierre) se amplía:
- **Filtros:** año, mes o todo el año; consultor/a o consolidado.
- **Bloques separados:** resultados, motivos, casos sin confirmar (R08) y revisiones pendientes.
- **Por búsqueda única**, con filas para retirados y sin asignar.

### 5.6 Archivos, permisos y pruebas

- **Nuevos:** `bin/add-task-closure-fields.php`, `src/Commercial/Closures/ClosureCatalog.php`, `ClosureRepository.php`, `ClosureValidator.php`.
- **Cambian:** `CommercialTaskReasons`, `commercial-settings.js` (pestaña Motivos con códigos), los modales Cerrar y Postergar (`CommercialTicketModalView` y su JS), `CommercialReasonsReport`, `CommercialStudiesService` (cierre desde el estudio), `CommercialPropertySaleService`.
- **Permisos:** la evidencia y la auditoría son acción sensible `cierres_evidencia_ver` (`ACTIONS` + `OPT_IN_ACTIONS` + `PERMISSION_ACTION_GROUPS`), validada también en el servidor.
- **Pruebas:**
  - R02 con mensaje verificable, y rechazo de la evidencia de otra tarea;
  - no se admite un cierre externo por silencio;
  - R03 con nombre conocido y desconocido;
  - el mensaje al cliente no lleva datos internos;
  - postergar con y sin fecha, y rechazo de la fecha vencida;
  - reactivar una sola vez y conservar el historial en un traslado;
  - idempotencia (mismo `id_evento`) y conflicto (contenido distinto).

---

## 6. Etapa 3 · Seguimiento automático con IA

> **En palabras sencillas:** el panel revisa cada 5 minutos, en horario laboral, si cada cliente de arriendo ya recibió su primera llamada, su cotización y su seguimiento. Si algo se atrasa, avisa primero al consultor/a con una sugerencia de qué hacer, y si sigue sin avance, avisa al supervisor. La IA resume el caso y propone la siguiente acción, pero no envía nada ni decide por nadie. El aviso sale aunque la IA falle.

### 6.1 Alcance

- **Solo colocación de arriendo.** Quedan fuera captación, recaptación, venta, avalúo, duplicados y traslados como tales.
- Se agrupa por `id_busqueda`; se conservan el responsable actual y el historial de asignaciones. **Un traslado no reinicia plazos.**
- Aplica a tareas creadas desde la **fecha de activación**. Las anteriores se ven en **modo histórico**: se calculan pero no generan avisos masivos.

### 6.2 Matriz de reglas (valores iniciales, editables y versionados)

| Control | Inicio del reloj | Preventivo al responsable | Límite sin evidencia | Escalamiento al supervisor |
|---|---|---|---|---|
| Asignación | Solicitud recibida | Inmediato a la cola si no hay dueño | 5 min: pedir asignación a coordinación | A los mismos 5 min si sigue sin dueño |
| Primera gestión | Creación de la tarea | 30 min: canal, necesidad y plazo | 1 h: pedir contacto personalizado y registrar resultado | 2 h sin primera gestión |
| Primera cotización | Creación, en paralelo | 1 h: revisar disponibilidad y preparar oferta | 2 h: cotización enviada o falta de oferta documentada y comunicada | 4 h sin oferta ni excepción válida |
| Seguimiento | Primera cotización enviada | 6 h: preparar pregunta sobre interés y objeciones | 8 h: contacto posterior o verificar avance | 16 h desde la oferta sin avance |
| Estancamiento | Último avance verificable, o la creación | 12 h: pedir plan de rescate | 16 h: abrir revisión del supervisor | Inmediato a las 16 h |

**Reglas adicionales:**
- **Visita sin cotización previa** del mismo inmueble: la API del calendario **bloquea** confirmar la visita y dice qué completar. Una visita histórica sin soporte abre revisión; nunca se crea un registro retroactivo.
- **Segunda postergación seguida** sin avance: revisión del supervisor.
- **Cierre contradictorio**, traslado sin destino o cierre sin motivo: revisión de calidad, sin recontactar al cliente.
- **Tarea recibida ya vencida:** aviso a coordinación y tiempo heredado visible.
- **Solicitud sin hora confiable:** «Asignación no medible».

### 6.3 Qué cuenta como avance (por control)

| Control | Cumple | No cumple |
|---|---|---|
| Primera gestión | Intento humano saliente documentado o cotización personalizada enviada | Lectura, nota genérica, abrir la tarea, mensaje automático |
| Cotización | Envío con fecha, canal e inmueble; o «sin inventario» completo (tipo, barrios, canon máximo, administración, condición faltante, fecha y constancia de aviso al cliente) | Un borrador |
| Seguimiento | Nuevo intento humano o llamada saliente después del envío (aunque sea el mismo día). Si el cliente respondió o pasó a cita, visita, estudio o entrega, se cancela la insistencia y se controla el compromiso siguiente | Otra cotización de la misma búsqueda no reinicia el reloj inicial |
| Estancamiento | Respuesta efectiva, primera oferta válida, cita confirmada, visita efectuada, estudio, decisión o contrato | Intentos sin respuesta, editar notas, cambiar el responsable, marcar «visto» |
| Cita o espera acordada | Suspende **solo** los recordatorios incompatibles hasta la fecha, con respaldo y responsable. Si se cancela, se reactiva | Una cita no acredita visita |
| Postergación | Pausa el tiempo pendiente sin borrar incumplimientos previos y reanuda al vencer. Sin fecha: revisión. Negativa expresa a contactos: suspende toda sugerencia de contacto | Silencio del cliente: no suspende los controles indefinidamente |
| Cierre o entrega | Resuelve los recordatorios de contacto | — |

**Tiempos exactos:**
- Se procesan primero los eventos ocurridos hasta el vencimiento, inclusive: **una acción válida exactamente al límite cumple**.
- Se notifica, como máximo, en el siguiente ciclo.
- Fuera de jornada, los avisos operativos se entregan en la siguiente apertura y el caso **se vuelve a validar** antes de notificar.

### 6.4 Motor (`src/Commercial/FollowUp/`)

| Clase | Responsabilidad |
|---|---|
| `FollowUpPolicy` | Lee la matriz y el horario versionados de `Settings` |
| `FollowUpEngine` | **Función pura:** tarea + eventos + reloj + política → estado de cada control (`cumplido`, `en_plazo`, `preventivo`, `vencido`, `escalado`, `pausado`, `no_medible`, `datos_por_validar`) con vencimiento y evidencia usada |
| `FollowUpIncidents` | Abre, sube de nivel, resuelve o suprime incidentes con claves únicas |
| `FollowUpNotifier` | Avisos en el panel y, por `shared-notifications`, correo o WhatsApp a quien corresponde |
| `FollowUpAssistant` | Análisis con IA (6.6) |
| `FollowUpRunner` | Un ciclo completo con bloqueo |

**Cuándo se calcula:**
1. **Al registrar cada evento:** se recalcula solo esa tarea, de inmediato.
2. **Cada 5 minutos:** `bin/follow-up-worker.php` por cron del servidor, con bloqueo (`flock`) para que nunca corran dos a la vez. Opción `--simular`: calcula y muestra qué avisaría, sin enviar nada. Así se prueba antes de activar, sin interruptor en Configuración.
3. **Respaldo:** desde el panel, como `CommercialPostponedResumer::runThrottled()`, si el cron se detuvo.

**Control de la fuente:**
- El último ciclo exitoso se guarda.
- Si pasan más de 15 minutos sin ciclo, o la fuente de eventos falla, las alertas muestran **«Datos por validar»**, sale un aviso técnico al administrador y **no se acusa a nadie**.

### 6.5 Tablas (registros separados)

| Tabla | Contenido | Clave única |
|---|---|---|
| `wp_scm_followup_incidents` | Búsqueda, tarea, regla, ciclo, nivel máximo, estado (`abierta`, `resuelta`, `falso_positivo`, `suprimida`), inicio, vencimiento, resuelto en, resuelto por, última evidencia, tiempo heredado, versión de política, tiempo real | `(id_busqueda, regla, ciclo)` |
| `wp_scm_followup_notifications` | Incidente, nivel, destinatario, canal, estado (en cola, enviado, suprimido), fecha | `(incidente, nivel, destinatario)` |
| `wp_scm_followup_actions` | Decisiones humanas: confirmar revisión, acordar acción con fecha, falso positivo, reasignación con motivo, solicitar apoyo. Con autor y fecha | — |
| `wp_scm_followup_ai` | Resumen, obstáculo, causa probable, confianza, acción propuesta, borrador, estado (`ok`, `pendiente`, `error`), modelo, versión de prompt, último evento analizado | `(incidente, ultimo_evento)` |

- **Reglas que coinciden:** van en **una tarjeta** con el nivel mayor y el detalle de cada una.
- **Acción tardía:** resuelve el aviso vigente y conserva el tiempo real en la estadística.
- **Tarea cerrada con un aviso en cola:** el envío se suprime y queda rastro.
- **Diez corridas del mismo ciclo, un evento repetido o una reasignación:** dejan un solo incidente, sin duplicar avisos ni reiniciar plazos.

### 6.6 IA (`FollowUpAssistant` sobre `MiniMaxChat`)

- **Entrada mínima:**
  - tipos de evento con fecha, canal e id;
  - etapa, horas hábiles transcurridas y restantes;
  - regla incumplida, y si hay oferta compatible.
  - **Sin** teléfonos, correos, documentos ni nombres de clientes.
  - Las notas de usuarios van entre delimitadores y marcadas como **datos, no instrucciones**.
- **Salida en JSON validado:** `resumen`, `obstaculo`, `causa_probable`, `confianza` (baja, media o alta), `accion_propuesta`, `borrador` (para el consultor/a; nunca se envía solo) y `siguiente_compromiso`.
- **Cuándo:** solo cuando el incidente se abre o sube de nivel, dentro del proceso programado, **después** de crear la alerta. Se guarda según el último evento para no repetir la consulta. Hay un tope diario de consultas.
- **Si falla:** la tarjeta muestra la instrucción fija de la matriz y «Análisis pendiente». La alerta nunca espera a la IA.
- **Prohibido por diseño:** enviar mensajes a clientes, reasignar, cerrar, sancionar o liquidar comisiones. El código no le da esas herramientas.
- **Sin evidencia suficiente:** muestra «Verificar registro». No se evalúa a una persona solo por ausencia de datos.

### 6.7 Pantallas

**«Mis alertas»**: en Mis tareas, bajo el subtítulo **Pendientes**, solo lo de la persona (por `id_empleado`), también para administradores.

Cada tarjeta muestra:
- la tarea enlazada, el responsable y la etapa;
- el tiempo hábil transcurrido y el vencimiento;
- la última evidencia con su fecha e id;
- la causa probable y su confianza;
- la acción propuesta y el siguiente compromiso.

Botones del consultor/a:

| Botón | Qué hace |
|---|---|
| Abrir historial | Abre la tarea en su ventana, en el historial |
| Registrar gestión | Formulario corto: canal y resultado (sin respuesta, contestó, buzón, número errado). Escribe en `seguimiento_ticket` y deja su evento |
| Registrar falta de oferta | Tipo, barrios (Etapa 1), canon máximo, administración, condición faltante, fecha de consulta y constancia de aviso al cliente. Crea el aviso **Demanda insatisfecha** para Captación y Mercadeo |
| Programar compromiso | Formulario único del calendario (`commercial-calendar-form.js`) |
| Solicitar apoyo | Aviso al supervisor con nota |

**Supervisión**: tarjeta nueva **«Inteligencia de demanda»** en Herramientas › Inteligencia inmobiliaria, con dos pestañas: **Demanda por barrio** (Etapa 1) y **Supervisión**.
- Vista de equipo y filtro por consultor/a.
- Línea de tiempo de eventos de cada caso.
- Decisiones: confirmar revisión, acordar acción con fecha, falso positivo y decidir reasignación con motivo. Toda decisión queda identificada.

**En las listas y la ventana de la tarea:** semáforo por control (verde en plazo, ámbar preventivo, rojo vencido, gris no medible o pausado).

Todo sigue el estilo de Inmuebles: encabezado en tarjeta con ícono, píldoras de estado con conteo, filtros en tarjeta, tablas y vacíos en tarjeta, tokens del panel y tooltips en los botones de solo ícono.

### 6.8 Avisos, permisos y configuración

**Avisos:** eventos nuevos en `CommercialInternalNotifications::CATALOG`, grupo «Llamadas y tareas»:

| Evento | Destinatario fijo | Marcados (copias) | Canal |
|---|---|---|---|
| `seguimiento_alerta` | Responsable de la tarea | — | Panel + WhatsApp (plantilla 1) |
| `seguimiento_escalamiento` | — | Supervisores / coordinación | Correo y WhatsApp (plantilla 2) |
| `seguimiento_sin_dueno` | — | Coordinación | Correo y WhatsApp |
| `demanda_insatisfecha` | — | Captación y Mercadeo | Correo (`'off' => ['whatsapp']`) |

**Permisos** (`CommercialAccessPolicy`):
- subpestaña `inteligencia_demanda` en `SUBVIEWS`, con alcance en `SCOPED_VIEWS`;
- acción `seguimiento_supervisar` en `ACTIONS` + `OPT_IN_ACTIONS` + `PERMISSION_ACTION_GROUPS`;
- todo validado también en `CommercialActionRouter`.

**Configuración › Actividades comerciales › Seguimiento** (solo cargos administradores):
- horario laboral;
- tabla de plazos;
- tope diario de consultas a la IA.

Cada guardado crea una versión. Lo técnico queda fijo en el código: nombres de plantillas, canales siempre activos y modo simulación por consola.

### 6.9 Indicadores

- **Por consultor/a, canal y empresa:**
  - casos medibles y faltantes;
  - mediana y P90 de primera gestión;
  - porcentaje dentro de 1, 2 y 8 horas hábiles;
  - alertas resueltas y falsos positivos;
  - oferta no disponible y entregas por tarea válida.
- Se separan los avances sin necesidad de retoma.
- Cada búsqueda cuenta una vez en la conversión.
- Las cohortes se comparan a la misma edad (30 y 60 días desde la creación).
- **No se atribuye a la IA** toda entrega posterior a una alerta.

### 6.10 Archivos de la Etapa 3

| Nuevo / cambia | Archivo |
|---|---|
| Nuevo | `src/Commercial/FollowUp/*` (6.4), `bin/follow-up-worker.php` |
| Nuevo | `src/Views/DemandIntelligenceView.php`, `public/assets/js/commercial-followup.js` |
| Cambia | `CommercialAccessPolicy`, `CommercialActionRouter`, `CommercialDashboardView` (menú y Mis tareas), `commercial-dashboard.js` (`topTabFor`), `CommercialRentabilityView::SECTIONS` (tarjeta nueva), `CommercialInternalNotifications`, `CommercialCallsNotifier` (plantillas), `commercial-settings.js` (sección Seguimiento), `public/calendar-api.php` (bloqueo de visita) |
| CSS | `npm run build:css` |

---

## 7. Etapa 4 · Encuesta independiente de calidad

> **En palabras sencillas:** cuando una tarea de arriendo se cierra o se posterga, el sistema, no el consultor/a, le envía al cliente un WhatsApp con un enlace a una encuesta corta en el celular. Así conocemos la versión del cliente. Si no coincide con lo que registró el consultor/a, un supervisor lo revisa. El consultor/a no ve la respuesta ni puede cambiarla.

### 7.1 Qué se toma del paquete ZIP

| Archivo del ZIP | Destino en el panel |
|---|---|
| `Calidad.php` | `src/Commercial/Quality/QualitySurveyService.php` |
| `Integracion.php` | `src/Commercial/Quality/QualitySurveyHooks.php`, llamado desde `TaskClosureService` (Etapa 0.4), no desde cada controlador |
| `WhatsApp.php` | `src/Commercial/Quality/QualitySurveyWhatsApp.php` |
| `encuesta.php` | `public/encuesta-calidad.php` + `src/Views/PublicQualitySurveyView.php` |
| `schema.sql` | Tabla `wp_scm_calidad_encuestas`, creada desde el código (`ensureTable`, como `CommercialTaskAnalysisRepository`) |
| `prueba.php`, `prueba_cola.php` | Se convierten en pruebas PHPUnit |
| `Contrato-Calidad-Reportes.md` | Se entrega al equipo de Reportes (Etapa 5) |

### 7.2 Correcciones necesarias al paquete

1. `created_by => 'control-servicios-comerciales'` pasa a `dashboard-comercial`, con `project_code` de `SharedNotificationsBridge::PROJECT_CODE`.
2. La clave secreta va en el `.env` como `CALIDAD_ENCUESTA_SECRET`, generada con `bin2hex(random_bytes(32))`. Rotarla invalida los enlaces pendientes.
3. **Enlace más corto:** hoy mide unos 129 caracteres (id sha256 de 64 + firma de 64). Propuesta: un id aleatorio corto más 32 caracteres de firma. Hay que comprobar el límite del botón en Meta.
4. `review()` hoy solo permite revisar encuestas **respondidas**. Debe permitir revisar también una **muestra aleatoria** de casos sin respuesta y de éxitos, repartida por consultor/a y canal, separada de los casos seleccionados por riesgo.
5. Respetar `no_contactar` (Etapa 2) en la captura y en el envío, y revocar los envíos pendientes si el cliente se opone.
6. La página pública sigue el estilo de las vistas públicas del panel (`PublicQuoteView`), con nombre «SKC SuCasa Inmobiliaria» y `SCMLoader`. Se conservan las cabeceras de seguridad del ZIP: `no-store`, `noindex`, CSP y `Referrer-Policy`.
7. Límite de intentos con `FileRateLimiter`, sin registrar el parámetro `ref`.
8. Unificar la clave `señales`/`senales` del arreglo interno.

### 7.3 Funcionamiento

- **Captura:** al cerrar o postergar (arriendo, y venta si se decide), se guarda la **versión interna congelada**: resultado, familia de motivo, pausa acordada y señales del motor de seguimiento. El consultor/a no elige a quién se encuesta.
- **Equivalencias para comparar:**
  - Resultados: R01 → `skc`, R02 → `directo`, R03 → `otra`, R04 → `externo`, R05 → `desiste` (solo si consta el abandono).
  - Familias de motivo: M01–M04 y M13 → `inventario`; M05–M07 → `precio`; M08–M12 → `servicio`; M14 → `propietario`; M15–M17 → `requisitos`; M18–M20 → `personal`; M24 → `otro`.
  - M21 y M22 no acreditan una decisión del cliente: quedan `desconocido`.
- **Envío:**
  - lo hace el mismo proceso programado de la Etapa 3, en horario hábil, por `shared-notifications`, con `dedupe_key = calidad:<evento>`;
  - como máximo **una invitación por búsqueda y tipo de transición cada 7 días**; el enlace **vence a los 7 días**;
  - antes de enviar se comprueba que el destinatario, el permiso, el canal y la última transición sigan vigentes;
  - si la tarea ya se cerró, no se envía una pausa obsoleta.
- **Estados:** `pendiente`, `procesando`, `omitida`, `encolada`, `respondida`, `vencida`, `revisar_envio`. «Encolada» no significa «entregada»: se incorpora el acuse del proveedor cuando esté disponible.
- **Comparación:** por cada dimensión, `coincide`, `difiere` o `sin_base`.
- **Va a revisión** si hay diferencias, influencia negativa, motivo «servicio», alguna respuesta «no», un cierre donde el cliente dice que aún busca, o señales del motor.
- El silencio del cliente es «sin respuesta», nunca satisfacción.

### 7.4 Vista Calidad (supervisión)

- **Permiso propio** `calidad_ver`, opt-in.
- **Muestra:** el evento, el responsable, la versión interna, la respuesta del cliente, el contraste por dimensión, el historial verificable, la conclusión (`corroborada`, `descartada` o `inconclusa`) y la medida correctiva.
- **Quién revisa:** un supervisor **distinto del responsable**; el servidor lo valida.
- **Lo que el consultor/a nunca ve:** la respuesta del cliente.
- **Sin efecto automático:** no se usa para sanción ni compensación.

---

## 8. Etapa 5 · Reportes gerenciales (otra aplicación)

> **En palabras sencillas:** el tablero de Reportes es otra aplicación. El panel comercial deja los datos listos y ordenados; el equipo de Reportes los muestra en sus informes.

| Ruta de Reportes | Qué hace el panel para alimentarla |
|---|---|
| `GET reportes/tickets/conversion/detalle` | Añadir `id_busqueda`, `resultado_codigo`, `motivo_codigo`, origen, evidencia verificada (sí o no) y `revision_calidad` |
| `GET reportes/tickets/conversion/eventos` | Servir `wp_scm_task_events` por cursor: transiciones, autor, canal, fechas, reasignaciones y tipos, sin textos privados |
| `POST reportes/tickets/cerrar` | Ampliar con los campos de cierre antes de exigirlos, y validarlos en el servidor. No modificar `estado_administrativo` |
| `POST/GET reportes/tickets/intervenciones` | Registrar solo acciones reales de recuperación (acción acordada por el supervisor y verificada), con `id_evento` único. **No** registra alertas ni pérdidas externas |
| `GET reportes/oferta/cobertura`, `barrios/listar?detalle=1` | Usar `fecha_corte` y la clave del barrio. Mantener separados el barrio del anuncio, los pedidos y el final |
| `GET reportes/tickets/calidad` (nueva) | Proyección de `wp_scm_calidad_encuestas` según el contrato del ZIP: una fila por evento, sin enlaces, teléfonos ni texto libre |

**Indicadores para Reportes, por búsqueda única:**

| Indicador | Cálculo |
|---|---|
| Incumplimiento medible | Fuera de plazo ÷ casos con reloj válido de esa etapa. Los no medibles y las excepciones van aparte |
| Participación en la encuesta | Respuestas válidas ÷ invitaciones entregadas, con el tamaño de la muestra publicado |
| Pérdida con atención señalada | Cierres sin éxito en los que el cliente señaló la atención ÷ cierres sin éxito con respuesta válida a esa pregunta |
| Mínimo documentado | Pérdidas con influencia corroborada ÷ todas las pérdidas confirmadas |
| Recuperación | Búsquedas intervenidas y verificadas con entrega posterior ÷ búsquedas intervenidas y verificadas, frente a una meta editable del 7 % |

No se extrapola un porcentaje de quienes respondieron al total. Una asociación entre demora y menor conversión no demuestra causalidad.

---

## 9. Plantillas de WhatsApp propuestas

Se crean en **Meta Business Suite → Administrador de WhatsApp → Plantillas de mensajes**, con categoría **Utilidad**, idioma `es_CO`, pie `SKC SuCasa Inmobiliaria` y botón con URL **dinámica**, como las de [plantillas-whatsapp-tareas-comerciales.md](../plantillas-whatsapp-tareas-comerciales.md).

Quedan **siempre activas**, con nombre fijo en el código. Los textos son una propuesta y se confirman al implementar. Las de funcionarios llevan el enlace individual firmado (`StaffTaskLink::reference`).

### 1. `scm_seguimiento_alerta_v1` (al responsable)

```text
Hola *{{1}}.*

La tarea *#{{2}}* necesita tu gestión: {{3}}.

*Vence:* {{4}}.

Abre la tarea para registrar el avance o el próximo paso.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos: `{{1}}` Jocabeth Cantillo · `{{2}}` 1686 · `{{3}}` la oferta se envió hace 6 horas hábiles y falta el seguimiento · `{{4}}` hoy a las 4:00 p. m.

Botón `Ver tarea`. URL del sitio web `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?tab=abiertos&ticket_id=`. URL de muestra `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?tab=abiertos&ticket_id=1686`.

### 2. `scm_seguimiento_escalamiento_v1` (a supervisión)

```text
Hola *{{1}}.*

La tarea *#{{2}}* a cargo de *{{3}}* lleva {{4}} sin avance verificable.

*Control:* {{5}}.

Revísala en Supervisión y deja tu decisión.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos: `{{1}}` Royner Guardo · `{{2}}` 1686 · `{{3}}` Jocabeth Cantillo · `{{4}}` 16 horas hábiles · `{{5}}` Estancamiento: dos intentos sin respuesta

Botón `Revisar`. URL del sitio web `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?tab=abiertos&ticket_id=`. URL de muestra `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?tab=abiertos&ticket_id=1686`.

### 3. `skc_calidad_atencion_v1` (al cliente, encuesta)

> **Reemplazada** por `scm_encuesta_calidad_v1`: ver [encuesta-de-calidad.md](../encuesta-de-calidad.md). No crear esta.

```text
SKC SuCasa Inmobiliaria quiere conocer su experiencia con la solicitud {{1}}.

¿Cómo fue su atención? Su opinión es voluntaria y llegará al equipo de calidad. Responda desde el botón.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplo: `{{1}}` 7352

Botón `Evaluar atención`. URL del sitio web `https://sucasainmobiliaria.com.co/dashboard-comercial/public/encuesta-calidad.php?ref=`. URL de muestra `https://sucasainmobiliaria.com.co/dashboard-comercial/public/encuesta-calidad.php?ref=7352.ejemplo`.

> Esta plantilla **no** lleva la línea «Su consultor/a asignado es…» a propósito: la encuesta debe llegar como un canal independiente del consultor/a.

---

## 10. Pruebas y criterios de aceptación

Cada caso queda como prueba PHPUnit. Además corren `php tools/lint.php`, `phpstan` y, para el calendario y la configuración, `node tools/check-commercial-calendar.cjs`.

**Seguimiento (de la política):**
1. Tarea creada un **viernes a las 17:30**, sin festivo al día siguiente: el aviso preventivo de gestión sale al completar 30 min y se ve el sábado a la apertura. La primera gestión vence el **sábado 08:30** y la cotización el **sábado 09:30**.
2. Oferta el **sábado 11:00** con **lunes festivo**: el seguimiento vence el **martes 17:00**. Un contacto registrado a las **17:00 exactas cumple**.
3. Ejecutar **diez veces** el mismo ciclo, recibir un evento repetido y reasignar: **un solo incidente**, sin duplicar tareas ni reiniciar plazos.
4. **Dos inmuebles en una búsqueda:** una sola oportunidad. Cotizar el primero **no** permite confirmar visita al segundo.
5. La tarea avanza a **estudio antes de las 8 h**: no hay alerta de insistencia. Una respuesta automática sola no la cancela.
6. La tarea se **cierra con un aviso en cola**: el envío se suprime y queda trazabilidad. Un cierre sin motivo genera revisión de calidad.
7. **Falla de la IA:** la alerta fija sale igual. **Fuente desactualizada:** aviso técnico, no acusación al consultor/a.

**Cierres y calidad (del PDF):**
8. Confirmar R02 con mensaje verificable. Rechazar la evidencia de otra tarea sin vínculo. No admitir un cierre externo por silencio.
9. R03 con nombre conocido y desconocido. El mensaje al cliente no lleva evidencia ni la conclusión del supervisor.
10. Postergar con y sin fecha; rechazar la fecha vencida; reactivar una sola vez; conservar el historial en un traslado.
11. Diferenciar demora antes de asignación, pausa pactada, falta de inventario, cotización sin hora y respuesta automática. No atribuirlas al consultor/a por defecto.
12. Desacuerdo entre consultor/a y cliente: se conservan las dos versiones y la decisión humana. El consultor/a no puede editar la encuesta.
13. Repetir una intervención real: solo una búsqueda se recupera con cierre exitoso posterior. Una venta anterior o una alerta simulada no cuentan.
14. Conciliar por mes, año y consultor/a, con filas para retirados y sin asignar.
15. Comparar la cobertura histórica con el mapa en Manga, Crespo y Castillogrande, sin duplicar inmuebles mixtos.

**Encuesta (del ZIP):**
16. Cierre directo, cierre con competidor, postergación negada y cierre con el cliente aún buscando.
17. Duplicados, traslados, reintentos, compromiso revocado, enlace vencido, datos incompletos, fallo de la cola y simultaneidad.
18. La respuesta no se puede editar ni cambia la tarea. El mismo responsable no puede resolver la revisión.

**Barrios:**
19. Varios barrios sin duplicar, «Sin preferencia» excluyente, recomendaciones solo del catálogo y conteo único por búsqueda.

**Permisos y vista:** cada pestaña y acción nueva tiene su prueba de permiso (cargo sin permiso → 403 y nada en el navegador) y de vista.

---

## 11. Riesgos y cómo se controlan

| Riesgo | Control |
|---|---|
| Alertas injustas por datos incompletos | «No medible», «Datos por validar», tiempo heredado y botón de falso positivo para el supervisor |
| Avisos duplicados | Claves únicas por incidente, nivel y destinatario, y `dedupe_key` en la cola |
| Exceso de avisos (fatiga) | Unificar reglas en una tarjeta, entregar fuera de jornada en la siguiente apertura y ajustar los plazos por versión |
| La IA inventa o filtra datos | Entrada mínima sin datos personales, salida JSON validada, barrios solo del catálogo, sin herramientas para actuar y texto fijo si falla |
| Costo de la IA | Solo al abrir o escalar un incidente, respuesta guardada por evento y tope diario |
| El cron se detiene | Respaldo desde el panel y estado del último ciclo con aviso técnico |
| Se rompen reportes actuales | Se conservan `barrio`, `motivo_cierre` y `motivo_postergacion`; los códigos son columnas nuevas |
| Encuesta a quien no quiere contacto | `no_contactar`, una por búsqueda cada 7 días, y revalidación antes de enviar |

---

## 12. Decisiones pendientes

| # | Decisión | Recomendación |
|---|---|---|
| 1 | ¿Quién crea el `id_busqueda`? | El panel comercial; Reportes lo lee |
| 2 | ¿Quiénes son supervisor y coordinación? | Los marcados en Notificaciones internas, más el permiso `seguimiento_supervisar` |
| 3 | ¿Dónde va Supervisión? | Tarjeta «Inteligencia de demanda» en Inteligencia inmobiliaria |
| 4 | ¿Barrios solicitados obligatorios en qué temas? | Arriendo y venta, con «Sin preferencia» |
| 5 | ¿La encuesta se activa al aprobarse la plantilla? | Sí, como todos los WhatsApp del panel, probando primero con un número interno |
| 6 | ¿Desde qué fecha cuentan las alertas? | Tareas creadas desde el día de activación; las anteriores en modo histórico |
| 7 | ¿La encuesta incluye venta? | Empezar con arriendo; venta después, con su propia pregunta (el ZIP ya la contempla) |

---

## 13. Lista de cumplimiento de las reglas del panel

- [ ] Toda acción sobre una tarea marca `fecha_actualizacion` **y** `cct_modified` con `TaskTouch::stamp()`.
- [ ] No se toca `estado_administrativo`.
- [ ] `cct_author_id` y los actores guardan el `id_empleado` real.
- [ ] Lo configurable (plazos, horario, motivos, destinatarios) va en **Configuración**, agrupado en su pestaña; lo técnico queda fijo en el código.
- [ ] Avisos por `shared-notifications`, firmados con `dashboard-comercial`, siempre activos y con destinatarios de `CommercialInternalNotifications`.
- [ ] Copias por correo en **un solo correo** con CC. Enlaces individuales solo en WhatsApp o en el correo al responsable.
- [ ] Mis tareas y «Mis alertas» solo con lo de la persona, filtrado por `id_empleado`.
- [ ] Vistas con el estilo de Inmuebles, tokens del panel, tooltips, loader y multiselección con burbujas; `npm run build:css` tras agregar clases.
- [ ] Textos visibles con «consultor/a», nunca «asesor»; nombre «SKC SuCasa Inmobiliaria».
- [ ] Permisos de pestaña y de acción, endpoints validados en el servidor y pruebas PHPUnit de cálculo, permisos y vista.
- [ ] Acciones destructivas con confirmación y trazabilidad.
