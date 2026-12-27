# Dashboard Comercial · Parte 1: Inicio, tareas y clientes

Qué hace cada pantalla del trabajo diario con clientes, de dónde salen sus datos y con qué regla se calculan. Todo se leyó en el código el 27 de diciembre de 2026.

## Cómo leer las tablas

- **Tablas de datos**: se escriben sin el prefijo de la base (`jet_cct_tickets` es `wp_jet_cct_tickets`; `scm_task_closures` es `wp_scm_task_closures`). Las del calendario (`calendario_actividades` y otras) no llevan prefijo.
- **Permiso**: entre comillas va el nombre de la acción o de la pestaña en Configuración › Permisos del panel. «El de la pestaña» quiere decir que basta con poder abrirla.
- **Alcance**: *solo lo suyo* o *todo el equipo*. Se elige por cargo y pestaña. «Lo suyo» se compara siempre con el número de empleado exacto (`id_empleado`); si no se sabe quién es la persona, no se muestra nada.
- **Mi portafolio** (`?portafolio=1`): la misma pantalla con solo lo de la persona, también para quien ve todo el equipo. Solo reduce lo visible.
- **En prueba**: la función depende de Configuración › Seguimiento y calidad › Activación. Mientras está en prueba le sale a una sola persona. Todos los módulos nacen así; en qué estado está hoy cada uno se ve en esa pantalla, no en el código.
- **Día hábil**: lunes a sábado, sin festivos de Colombia, en hora de Bogotá (`ColombiaBusinessCalendar`).

### Reglas de permisos que valen en todas las pantallas
| Regla | Detalle |
|---|---|
| Cargos administradores | Ven todas las pestañas, todas las acciones y todo el equipo. Se eligen en Permisos; si no hay ninguno guardado, valen los de la configuración del servidor |
| Cargo sin permisos guardados | Recibe todo, menos lo que hay que marcar a mano (`OPT_IN_VIEWS`, `OPT_IN_ACTIONS`, `OPT_IN_SUBVIEWS`) |
| Pestañas que hay que marcar | Promoción, Reportes e informes, Encuestas de calidad, Captaciones por revisar y Búsquedas por calificar |
| Todas las tareas | No se marca: la ve quien tiene «todo el equipo» en Abiertas, Postergadas y Cerradas a la vez |
| Mis tareas | Siempre personal, también para administradores |
| Ver una tarea de otra persona | Hace falta «todo el equipo» en Inicio, Abiertas, Postergadas o Cerradas |

Código: `src/Commercial/CommercialAccessPolicy.php`, `src/Commercial/ModuleActivation.php`, `src/Support/ColombiaBusinessCalendar.php`.

## 1. Encabezado, menú y navegación

**Para qué sirve.** Está fijo arriba en todas las pantallas. Lleva a cada módulo y muestra los conteos y los avisos rápidos.

**Quién lo ve.** Todos. Cada entrada sale solo si el cargo puede abrir esa pestaña y subpestaña. Quien no tiene ninguna ve «Acceso denegado».

### 1.1 Barra superior
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Logo «Dashboard Comercial» | Vuelve a la página principal | — | — | Todos |
| Plan estratégico | Abre objetivos, metas, tareas y campañas | — | Va en el encabezado y no en Herramientas | Pestaña Herramientas y subpestaña «Plan estratégico» |
| Ver guía | Abre en otra pestaña el manual, en la guía de la pantalla actual | Dirección del manual en la configuración del servidor | Lleva un enlace firmado con la persona, válido 12 horas. Si no hay dirección configurada, no sale | Todos |
| Configuración | Menú con siete grupos: Permisos del panel, Notificaciones internas, Actividades comerciales, Seguimiento y calidad, Inmuebles, Herramientas y Promoción | — | Cada grupo abre una ventana con sus secciones en pestañas | Solo cargos administradores |
| Campana | Últimas 12 tareas creadas: número, estado comercial, asunto, cliente y hace cuánto. Un clic abre la tarea | `jet_cct_tickets` | Tareas de los temas comerciales, de la más nueva a la más vieja (`fecha`; si falta, `cct_created`). El número es cuántas hay en esa lista (máximo 12): no son «sin leer» y no baja al abrirlas | Con «todo el equipo» en Inicio salen las de todos, con el responsable; si no, solo las suyas |
| Campana › Ver todas las tareas | Abre Tareas abiertas o Mis tareas | — | Según el alcance en Inicio | Todos |
| Menú de la persona | Nombre y cargo | `jet_cct_cargos` | — | Todos |
| Mi gestión | Mi perfil, Mis políticas (con las pendientes de leer), Mis funciones, Mis ejecuciones y presupuestos | Se documentan en otra parte | Son ventanas sobre la pantalla actual y solo muestran lo propio | Todos |
| Mi gestión › Mi calificación | Promedio de lo que opinan los clientes de su atención | `scm_surveys` | Solo sale a quien ya está siendo calificado con la encuesta | Automático |
| Accesos rápidos | Mis tareas, Mi calendario, Mis reportes | — | — | El de cada pestaña |
| Cerrar sesión | Termina la sesión | — | — | Todos |

### 1.2 Menú principal
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Inicio | Abre el Centro de control | — | — | Pestaña Inicio |
| Calendario | Mi calendario, Calendario equipo y Vencimientos | — | — | Pestaña Calendario y cada subpestaña |
| Actividades comerciales › Mi portafolio | Mis tareas, inmuebles, destacados, precaptaciones, cotizaciones, estudios, mandatos, cierres, Club PPH y avisos | Conteos de `jet_cct_tickets` y `jet_cct_inmuebles` | El número de Mis tareas son sus tareas **abiertas**, porque la pantalla abre ahí | El de cada pestaña |
| Mi portafolio › Pendientes | Mis alertas, Mis captaciones por revisar, Mis búsquedas por calificar, Inmuebles por vencer y Avisos pendientes | — | Abren con el filtro de pendientes puesto | El de cada pestaña |
| Actividades › Registrar | Llamadas, Añadir precaptación, Club PPH y Añadir aviso | — | — | La pestaña y su acción de registrar |
| Actividades › Registros | Precaptaciones, Cotizaciones, Estudios, Mandatos, Hojas de cierre, Avisos y Club PPH del equipo | — | Solo sale a quien ve todo el equipo; los demás ya lo tienen en Mi portafolio | Alcance de equipo en cada pestaña |
| Actividades › Actualizaciones y Avisos en fachada | Entradas por estado: al día, en alerta, vencidos; retoques vencidos, por vencer, nuevos sin colocar | — | «Avisos por resolver» sale con su conteo solo si el módulo aplica a la persona (en prueba) | Pestañas Actualizaciones y Avisos |
| Actividades › Gestión de tareas | Abiertas, Postergadas, Cerradas y Todas con su conteo; Alertas, Captaciones por revisar, Búsquedas por calificar, Encuestas y Calendario de vencimientos | `jet_cct_tickets` | Cada conteo respeta el alcance del cargo en esa pestaña | El de cada pestaña |
| Por tema de ayuda | Cada tema con su total y, al lado, sus estados comerciales con cuántas hay | `jet_cct_tickets` | Tareas **abiertas** agrupadas por `tema_ayuda` y `estado_comercial`, de mayor a menor | Pestaña Abiertas |
| Inmuebles, Promoción, Reportes e informes, Notificaciones, Herramientas | Sus subpestañas, con conteos en Inmuebles | Se documentan en otras partes | — | El de cada pestaña |
| Reportes gerenciales | Abre el tablero de Reportes en otra pestaña | — | El enlace se firma al hacer clic y vale 10 minutos | «Reportes gerenciales» |
| Menú del celular | Las mismas secciones en acordeón, una abierta a la vez | — | Mismos permisos que en el computador | Los mismos |

**Temas comerciales.** Todo el módulo de tareas trabaja con estos temas: Avalúo, Actualización, Captación, Recaptación, Arriendo, Venta, Arriendo o venta, Ruta, Retoque y Retención de contrato. También entran las tareas sin tema que tengan estado comercial.

**Al abrir cualquier pantalla.** Si es día hábil y ya son las 7:00 a. m., el panel revisa las tareas postergadas cuya fecha para retomar llegó y las devuelve a «Nuevo» (como mucho una vez cada 10 minutos; también lo hace una tarea programada del servidor).

Código: `src/Views/CommercialDashboardView.php` (`render`, `renderTabs`, `mobileNavSections`, `portfolioLinks`), `src/Controllers/CommercialDashboardController.php`, `src/Commercial/CommercialTicketsRepository.php` (`scopedNavigation`, `topicStatusHierarchy`), `src/Support/ManualLink.php`, `public/assets/js/commercial-dashboard.js`, `public/assets/js/commercial-my-space.js`.

## 2. Inicio

**Para qué sirve.** Es el Centro de control: dice qué está atrasado o por vencer y lleva directo a resolverlo.

**Quién la ve.** Pestaña «Inicio». Con *solo lo suyo*, todas las cifras son de la persona; con *todo el equipo*, son del equipo. Los filtros de las listas no cambian estas cifras.

### 2.1 Encabezado de la pantalla
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Saludo y fecha | Nombre de la persona y fecha de hoy | Sesión | — | El de la pestaña |
| Aviso de Pendientes (N) | Abre la ventana de tareas atrasadas | Las tres tarjetas | Tareas atrasadas + inmuebles en alerta y vencidos + avisos con retoque vencido, por vencer y nuevos atrasados. Si la suma es cero, no sale | El de la pestaña |
| Cupos de destacados (N) | Abre la ventana de cupos | `jet_cct_funcionarios` (cupos por portal), `skc_destacado_solicitudes` | Cupos sin asignar de la persona, sumando los portales | Pestaña Inmuebles y «Solicitar destacados» |
| Auditar Atrasados (N) | Abre el panel lateral con las atrasadas por persona | `jet_cct_tickets` | Ver 2.4 | El de la pestaña |
| Ir a Gestión de Tareas | Abre Tareas abiertas | — | — | El de la pestaña |

### 2.2 Tarjetas con indicador circular
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Tareas Atrasadas | Anillo con el % al día, atrasadas sobre abiertas y etiqueta «% Atraso» | `jet_cct_tickets`; plazos en `jet_cct_confi_sistema`, fila `control_tickets_sla_config` | Atrasada = días hábiles desde la última gestión **mayores** que el plazo de su tema. % al día = redondeo((abiertas − atrasadas) ÷ abiertas × 100); % atraso = redondeo(atrasadas ÷ abiertas × 100). Sin abiertas, 0 | El de la pestaña |
| Botones de la tarjeta | Ver desglose por consultor/a, Ver aviso, Gestionar ahora | — | «Gestionar ahora» abre las abiertas fuera de plazo | El de la pestaña |
| Actualización Inmuebles | Anillo con el % vigente; al día, en alerta y vencidos; total de fichas | `jet_cct_inmuebles` | Solo inmuebles públicos. Días corridos desde `fecha_actualizacion`; si falta, `fecha_publicacion`, `cct_modified` o `cct_created`. Vencido si los días ≥ plazo; en alerta si ≥ plazo de alerta. % = redondeo(al día ÷ públicos × 100) | El de la pestaña |
| Botones de la tarjeta | Filtrar críticos (en alerta), Ver aviso, Auditar inmuebles | — | Llevan a Actualizaciones | Al abrir, la pestaña Actualizaciones |
| Avisos en Fachada | Anillo con el % óptimo; retoques vencidos, avisos por vencer y nuevos sin colocar | `jet_cct_inmuebles`; plazos en `jet_cct_confi_sistema` | Inmuebles públicos con `desea_aviso` = sí. Regla única `SignState` (abajo). % = redondeo(sin novedad ÷ total con aviso × 100) | El de la pestaña |
| Botones de la tarjeta | Logística motorizada, Ver aviso, Ver rutas operativas | — | Llevan a Avisos en fachada | Al abrir, la pestaña Avisos |

**Plazo de atención por tema.** La última gestión es la **más reciente** de `fecha_actualizacion`, `cct_modified`, `fecha` y `cct_created`. Valores de fábrica, en días hábiles (se cambian en Configuración › Seguimiento y calidad):

| Tema | Vence después de |
|---|---|
| Arriendo, Venta, Arriendo o venta, Ruta | 2 |
| Avalúo, Actualización | 5 |
| Captación (y Recaptación, que usa siempre la de Captación) | 7 |
| Retoque | 8 |
| Un tema sin regla | 5 |

**Plazo de actualización de inmuebles** (días corridos, de fábrica; alerta / vencido): arriendo 80 / 90, venta 110 / 120, arriendo y venta 100 / 110. Los textos fijos de Inicio dicen «60 días», que no es ninguno de estos plazos.

**Estado de un aviso.** Sin colocar: atrasado si pasaron más de 5 días desde la captación. Colocado: retoque vencido a los 45 días (arriendo), 60 (venta) o 70 (los dos), contados desde el último retoque o la colocación; por vencer desde 10 días antes. Los valores se cambian en Configuración.

### 2.3 Precaptaciones, avisos del día y accesos
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Actividad de precaptaciones | Por llamar, Sin respuesta, Llamadas vencidas y Tareas por crear; debajo, hoy, por vencer en 24 horas, en seguimiento, cerradas y convertidas | `jet_cct_precaptaciones`, `scm_precaptacion_proceso`, `scm_precaptacion_gestiones` | Cuenta por estado del proceso. Vencida = la próxima llamada ya pasó. Cada cifra abre el listado con ese filtro | Pestaña Precaptación, con su propio alcance |
| Ver pendientes (N) | Abre la ventana de pendientes de precaptación | Las mismas | Ver sección 5 | El mismo |
| Avisos de lo Pendiente | Tres bloques: Atención de clientes, Actualización de inmuebles y Avisos en fachada, con «Ver popup» y el botón para gestionar | Las tres tarjetas | Si no hay nada pendiente dice «Todo el módulo comercial se encuentra al día» | El de la pestaña |
| Accesos rápidos | Tareas Abiertas y Mis Tareas con su conteo, Actualizar Inmuebles y Avisos en Fachada | `jet_cct_tickets` | Los cuatro salen siempre. Si el cargo no tiene esa pestaña, al abrirla le dice acceso denegado | El de la pestaña |

### 2.4 Panel lateral «Auditoría: Tareas Atrasadas»
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Meta de cumplimiento | Compara el % al día con una meta del 85 % | Tarjeta de tareas | Desviación = máximo(0, 85 − % al día). La meta de 85 está fija en el código | El de la pestaña |
| Filtrado | Dice qué filtros de la lista están puestos y deja quitarlos | — | Solo desde las listas de tareas | Alcance de equipo |
| Distribución por consultor/a | Cada persona con cuántas tiene atrasadas y «Ver cartera» | `jet_cct_tickets` | Agrupa las atrasadas por `id_empleado`, de más a menos | El de la pestaña |
| Acción operativa sugerida | Un texto fijo | — | No sale de ningún dato | El de la pestaña |
| Gestionar Todo | Abre las abiertas fuera de plazo | — | — | El de la pestaña |

### 2.5 Ventanas que se abren solas

Al entrar a Inicio se abren una tras otra las que tengan algo pendiente; al cerrar una sale la siguiente. Vuelven a salir en la próxima entrada mientras siga el pendiente.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Tareas atrasadas de atención | % de cumplimiento, atrasadas, al día y total | Tarjeta de tareas | Se abre si hay al menos una atrasada | El de la pestaña |
| Inmuebles por actualizar | Vencidos, en alerta y al día | Tarjeta de inmuebles | Se abre si hay vencidos o en alerta | El de la pestaña |
| Estado de avisos en fachada | Retoque vencido, por vencer y nuevos atrasados | Tarjeta de avisos | Se abre si hay alguno | El de la pestaña |
| Pendientes de precaptación | Resumen por estado y por responsable | Precaptación | Se abre si hay pendientes | Pestaña Precaptación |
| Cupos de destacados | Tus cupos, asignados y sin asignar, y cuántos quedan por portal | `jet_cct_funcionarios`, `jet_cct_inmuebles`, `skc_destacado_solicitudes` | Disponibles por portal = asignados − usados − pendientes, sin pasar de lo que quede libre en el portal. Se abre si queda alguno | Pestaña Inmuebles y «Solicitar destacados» |
| Inmuebles sin avalúo catastral | Lista de inmuebles públicos con `avaluo_catastral` vacío o cero, por consultor/a | `jet_cct_inmuebles` | Sin ese dato no salen en Oportunidades de renta | Subpestaña «Oportunidades de renta»; de todo el equipo con «rentabilidad del equipo» |
| Pendientes por publicar | Código, inmueble, estado y consultor/a; botón de ficha | `jet_cct_inmuebles` | Borradores que no han salido al portal | Subpestaña «Pendientes por publicar» |
| Negocio desistido | Inmuebles que volvieron a borrador, con el motivo | `jet_cct_inmuebles`, `jet_cct_estudios_aseguradoras` | Motivo del último estudio desistido de ese inmueble | Subpestaña «Negocio desistido» |
| Solicitudes del propietario | Lo que pidieron los propietarios y espera respuesta | Solicitudes del propietario | Total de las pendientes | Subpestaña «Solicitudes del propietario» |
| Precios atípicos por m² | Diferencia en % con el promedio y desde cuándo | Revisiones de precio | Las pendientes de revisar | Subpestaña «Precios atípicos por m²» |

En las cuatro últimas, quien ve Inmuebles de todo el equipo recibe el total del equipo repartido por consultor/a; los demás, solo lo suyo.

Código: `src/Views/CommercialDashboardView.php` (`renderHome` y las que llama), `src/Views/CommercialHomePropertyPendingView.php`, `src/Commercial/CommercialHomePropertyPending.php`, `src/Precaptacion/HomeView.php`, `src/Commercial/CommercialTicketsRepository.php` (`homeDashboard`), `src/Commercial/CommercialSlaService.php`, `src/Commercial/PropertyUpdateState.php`, `src/Commercial/Signs/SignState.php`, `src/Commercial/CommercialHighlights.php`.

## 3. Calendario comercial

**Para qué sirve.** Agenda citas con clientes, eventos y recordatorios, y muestra en un solo mes todo lo que vence. Usa el mismo motor y las mismas tablas que el panel inmobiliario.

**Quién la ve.** Pestaña «Calendario comercial» y cada subpestaña. Mi calendario es siempre personal. Calendario del equipo da la agenda de los funcionarios de los cargos configurados. Sin ese permiso, de otra persona solo se sabe si está ocupada. Vencimientos tiene su propio alcance.

### 3.1 Mi calendario y Calendario del equipo
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Sin cerrar (N) | Eventos que ya pasaron y siguen sin marcarse | `calendario_actividades` | Con eventos sin cerrar desde hace más de 2 días, al crear otro sale una advertencia. Se puede crear de todas formas, y queda anotado en `registro_bloqueos` | El de la subpestaña |
| Informe del día | Ventana con los eventos **creados** ese día: creados, categorías, equipo, del mismo día, pendientes y realizados; listas por categoría y por funcionario | `calendario_actividades` | Realizadas % = redondeo(realizados ÷ creados × 100). Filtros: día, funcionario y categoría. Un evento cancelado cuenta como pendiente en este informe | El de la subpestaña |
| Recordatorio | Aviso por WhatsApp a la persona | `calendario_recordatorios` | A la hora, o 15, 30 o 60 minutos antes | Mi calendario |
| Para varios | El mismo evento para varios funcionarios | `calendario_actividades` | — | «Calendario del equipo» |
| Nuevo evento | Abre el formulario único (3.2) | — | — | El de la subpestaña |
| Hoy, anterior y siguiente; Mes, Semana, Día | Cambian el rango visible | — | En semana y día se puede arrastrar para elegir la hora | El de la subpestaña |
| Pendientes, realizados y hoy | Conteo de lo que se ve | Eventos cargados | — | El de la subpestaña |
| Filtros | Funcionario (en el equipo), categoría, Equipo / Solo yo, eventos, recordatorios, pendientes y realizados | `categorias_calendario` | Se aplican al cambiar. Solo salen las categorías comerciales o de ambos paneles (`calendario_categorias_panel`) | El de la subpestaña |
| Panel del día y Próximos | Eventos del día elegido y los que siguen | Los mismos | — | El de la subpestaña |

### 3.2 Formulario de cita, evento o recordatorio
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Tipo, título, categoría, responsable, fecha, hora y duración | Datos del evento | `categorias_calendario`, `jet_cct_funcionarios` | Se puede crear desde una hora antes de la hora actual. Un evento de una tarea sí puede ir en hora pasada | «Crear eventos en horas o días ya pasados» para los demás |
| Tarea relacionada | Une el evento con una tarea abierta | `jet_cct_tickets` | En arriendo y venta no se agenda nada hasta que la tarea tenga cotización | «Agendar eventos de la tarea» |
| Tiempo de transporte | El evento empieza antes en la agenda | — | Al cliente se le avisa la hora de la cita | Desde la tarea |
| Ubicación | Lugar, con las dos oficinas como atajo | — | Desde una tarea es solo barrio y ciudad: la dirección nunca le llega al cliente | — |
| Inmuebles de la visita | De 1 a 3 inmuebles de la tarea | Cotizaciones de la tarea | Vienen marcados al finalizar | Desde la tarea |
| Más opciones | Descripción, estado comercial de la tarea y repetición (diaria o por días, hasta una fecha) | — | Agendar desde la tarea no cambia su estado; desde el calendario se puede elegir otro. El estado administrativo nunca cambia | — |
| Trasladar | Nueva fecha con observación | `calendario_actividades` | Si es una cita, queda en el historial de la tarea y se avisa al cliente | Evento propio, creado por la persona o «Calendario del equipo» |
| Finalizar | Pide qué se hizo | `calendario_actividades` | Si el cargo llena reporte comercial, abre el reporte (3.3) | El mismo |
| Cancelar | Pide el motivo | `calendario_actividades`, `jet_cct_historial_del_ticket` | Queda como «Cancelado»: no es realizado ni pendiente y no cobra transporte. No se puede si ya tiene reporte | El mismo |

### 3.3 Reporte comercial al finalizar
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Tarea, tipo de reporte e inmuebles | Tipos: Visita, Llaves, Aviso u Otras actividades. Hasta 5 inmuebles | `jet_cct_tickets`, cotizaciones, inmuebles | El inmueble es obligatorio solo si se cobra transporte. En captación basta la dirección visitada | Cargos marcados en Permisos (fila `calendario_reportes_comerciales_cargos`) |
| ¿Deseas cobrar transporte? | No, un trayecto, ida y vuelta o zona lejana | `jet_cct_confi_sistema`, fila `valor_transporte`; zonas en Configuración | Un trayecto = valor; ida y vuelta = valor × 2; en zona lejana, el valor de esa zona. Lo calcula el servidor | — |
| ¿Qué se hizo? | Texto libre | — | Al menos 15 caracteres sin contar «Realizado» ni la puntuación | — |
| Al guardar | Crea el reporte sin pagar y una entrada en el historial de cada inmueble | `jet_cct_reportes_comerciales`, `jet_cct_historial_del_inmueble` | Un evento solo tiene un reporte | — |

### 3.4 Vencimientos
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| En total, vencidos y vencen hoy | Conteo del mes | Los ocho tipos de abajo | Vencido = el día del vencimiento es anterior a hoy | «Vencimientos» |
| Funcionario | Filtra por persona | `jet_cct_funcionarios` | — | «Vencimientos de todo el equipo» |
| Tareas atrasadas y por vencer | Cada tarea abierta en su día límite | `jet_cct_tickets` | Última gestión + plazo del tema, en días hábiles | Siempre |
| Seguimientos programados | El día y la hora del seguimiento | `jet_cct_tickets.fecha_seguimiento` | Solo tareas abiertas | Siempre |
| Tareas postergadas por retomar | El día para retomar | `jet_cct_tickets.fecha_retomar` | — | Siempre |
| Actualizaciones de inmuebles | El día en que vence la actualización | `jet_cct_inmuebles` | Referencia + plazo del negocio | Pestaña Actualizaciones |
| Retoques de aviso y avisos nuevos | El día en que toca retocar o instalar | `jet_cct_inmuebles` | Reglas de `SignState` | Pestaña Avisos |
| Llamadas de precaptación | La próxima llamada programada | `scm_precaptacion_gestiones` | — | Pestaña Precaptación |
| Atrasados de meses anteriores | Lo que venció antes del mes y sigue pendiente | Los mismos | Se acumula en el día de hoy para no perderlo de vista | «Vencimientos» |

Si una de las fuentes falla, se muestran las demás y el error queda en el registro del servidor.

Código: `src/Views/CommercialDashboardView.php` (`renderCalendarPage`), `src/Commercial/CommercialCalendarService.php`, `src/Commercial/Calendar/CommercialCalendarApi.php`, `CalendarStore.php`, `CalendarCommercialReport.php`, `public/calendar-api.php`, `public/assets/js/admin-dashboard-runtime.js`, `commercial-calendar-form.js`, `commercial-calendar-schedule.js`.

## 4. Llamadas

**Para qué sirve.** Registra cada contacto con su medio y su hora, y de ahí se crea la tarea. Así se sabe cuántos contactos y cuántas tareas trae cada medio.

**Quién la ve.** Pestaña «Llamadas». Con *solo lo suyo* salen las asignadas a la persona y las que registró; con *todo el equipo*, todas.

### 4.1 Listado
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Registrar llamada | Abre el formulario | — | — | «Registrar llamadas» |
| Filtros | Buscar, medio, motivo, estado, comisionista, inmediato, mes, responsable, desde, hasta y aliado Club PPH | `jet_cct_cct_llamadas`, `jet_cct_club_pph` | El responsable solo sale a quien ve todo el equipo | El de la pestaña |
| Filtro «¿Qué aviso vio?» | Se sabe cuál o falta saber cuál | `scm_call_signs` | Solo llamadas cuyo medio es un aviso. En prueba | Módulo «Aviso que vio el cliente» |
| Píldoras Llamadas, Pendientes de crear tarea y Con tarea | Conteo y filtro | `jet_cct_cct_llamadas` | Cuentan **personas distintas**, no llamadas: mismo celular = mismos últimos 10 dígitos. Pendiente = merece tarea y no la tiene | El de la pestaña |
| Píldoras Comisionistas y Para más adelante | Conteo y filtro | La misma | `comisionista` = Si; `cliente_inmediato` = No | El de la pestaña |
| Clientes dados por Club PPH | Conteo | La misma | Medio = Club PPH | El de la pestaña |
| Tabla | Una fila por persona, con su solicitud más reciente: fecha y hora, contacto, motivo, medio, responsable y tarea. 24 por página | `jet_cct_cct_llamadas`, `jet_cct_tickets` | Si la persona tiene más solicitudes, un botón abre su historial | El de la pestaña |
| Etiquetas de la fila | Comisionista (y si está comprobado), «Para» el mes, «Mismo interés», bajas de publicidad, qué aviso vio | `scm_broker_marks`, `scm_contact_restrictions`, `scm_call_signs` | «Mismo interés» = la llamada está ligada a una tarea que no creó | El de la pestaña |
| Crear tarea | Abre el formulario de la tarea; si hay varias solicitudes, pregunta de cuál | — | Una llamada marcada «No merece tarea» solo lo dice: primero hay que editarla | «Crear tarea desde una llamada» |
| Historial del contacto | Todas sus solicitudes y tareas, con editar, borrar y nueva solicitud | `jet_cct_cct_llamadas`, `jet_cct_tickets` | Hasta 100 de cada una, por celular | El de la pestaña |
| Editar llamada | Corrige los datos | — | Ver 4.3 | «Editar llamadas» |
| Gestionar contacto | Registra que no quiere publicidad o pide pausa | `scm_contact_restrictions` | En prueba | «Gestionar contacto» |
| Nueva solicitud | Otra llamada del mismo contacto | — | — | «Registrar llamadas» |
| Borrar llamada | La elimina, con confirmación | `jet_cct_cct_llamadas` | Solo sin tarea, si la tarea ya no existe o si está ligada por mismo interés. Queda una copia en el registro del servidor | «Borrar llamadas sin tarea» |

### 4.2 Registrar llamada
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Llenado inteligente | Se dicta, se pega el texto o se adjuntan capturas del chat y la IA llena el formulario | Servicio de IA configurado | Deja «Por confirmar» lo que el cliente no dijo. Las capturas no se guardan | «Registrar llamadas» |
| Contacto | Celular, nombre, correo, país, WhatsApp y usuario | `jet_cct_cct_llamadas` | Celular de 7 a 15 dígitos, nombre, correo y país son obligatorios | El mismo |
| Medio | Por dónde llegó | Catálogo de medios | Con Club PPH pide la tarjeta de un aliado activo y queda ligado para sus puntos | El mismo |
| ¿Qué aviso vio? | Código del aviso o por qué no se sabe | `scm_sign_periods`, `scm_call_signs` | Solo si el medio es un aviso. Dice si estaba puesto ese día. Es aparte del inmueble por el que pregunta y nunca se deduce. En prueba | Módulo «Aviso que vio el cliente» |
| ¿Qué es esta solicitud? | Lo mismo de la tarea abierta o una solicitud diferente | `jet_cct_tickets` | Sale si el celular tiene una tarea sin cerrar. «Lo mismo» liga la llamada, deja una nota interna en la tarea y marca actividad, sin crear otra | El mismo |
| Fecha, hora y motivo | De la solicitud | Listas de temas | Obligatorios | El mismo |
| ¿Pregunta por un inmueble con código? | Trae tipo, destinación, uso y barrio del inmueble | `jet_cct_inmuebles` | Obligatorio en arriendo y venta. El precio del inmueble nunca se copia al presupuesto | El mismo |
| Tipo, destinación y barrio | Lo que busca u ofrece | Listas y `jet_cct_barrios` | Obligatorios en arriendo, venta y captación. Vale «Sin preferencia» | El mismo |
| Otros barrios que le sirven | Hasta 15 | Columna `barrios_pedidos` | «Sin preferencia» reemplaza a los demás | El mismo |
| Presupuesto | Máximo, mínimo y, en arriendo, si incluye administración | Columnas `presupuesto`, `presupuesto_minimo`, `incluye_administracion` | El mínimo no puede pasar del máximo | El mismo |
| Uso, factores importantes y ¿para qué lo quiere? | Datos de quien busca | Listas de Configuración › Motivos y listas | Obligatorios en arriendo y venta. Con «Otro» se escribe cuál y queda en la lista | El mismo |
| ¿Es comisionista? y ¿cliente inmediato? | Sí, No o Por confirmar | Columnas `comisionista`, `cliente_inmediato` | Con «No» inmediato se pide el mes | El mismo |
| ¿Para qué ofrece el inmueble? | Arriendo, venta o los dos | Columna `modalidad_oferta` | Solo en captación | El mismo |
| Descripción | Se arma sola con lo elegido | — | Si la persona la escribe, se respeta | El mismo |
| ¿Merece tarea? y Asignar a | Si se crea tarea y para quién | `jet_cct_funcionarios` | Con «Sí» abre enseguida el formulario de la tarea y, en arriendo y venta, registra al cliente en la tabla de clientes si no existe | El mismo |

No se guarda dos veces la misma llamada (mismo celular, motivo y medio) en 60 segundos.

### 4.3 Editar llamada y crear tarea
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Datos del contacto | Nombre, correo, celular y país | `jet_cct_cct_llamadas` | Si ya tiene tarea, también se corrigen la tarea y la ficha del cliente | «Editar llamadas»; con tarea, además «Editar datos de la tarea» |
| Medio y ¿merece tarea? | Se corrigen si se registraron mal | La misma | Solo sin tarea. Con la tarea que creó quedan fijos | «Editar llamadas» |
| ¿Es comisionista? | Lo que se sabe, cómo se supo y la corrección | `scm_broker_marks` | Fuentes: lo dijo el cliente, se comprobó, lo leyó la IA o sin respuesta. Lo comprobado solo cambia con otra comprobación. Vale para esa llamada y no bloquea nada. En prueba | «Comisionistas» |
| ¿Qué aviso vio? | Se completa o se corrige | `scm_call_signs` | Cada respuesta es una fila nueva y vale la última | «Editar llamadas» |
| Crear tarea | Solicitante, responsable, prioridad, tema, inmueble, barrios, presupuesto, asunto y resumen | `jet_cct_tickets`, `jet_cct_historial_del_inmueble` | Nace en «Nuevo», hereda el medio y el aliado, y una llamada crea una sola tarea. Avisa por correo y WhatsApp. Si había una precaptación con el mismo celular o correo, queda «Convertida a tarea» | «Crear tarea desde una llamada» |

Código: `src/Views/CommercialCallsView.php`, `src/Commercial/Calls/` (`CommercialCallsService`, `CommercialCallsRepository`, `CommercialCallsSmartFill`, `BrokerMarks`, `CallSigns`, `CommercialCallsNotifier`), `public/assets/js/commercial-calls.js`. Más detalle: `docs/llamadas-registro-y-tarea.md`, `docs/comisionistas-y-llamadas.md`, `docs/aviso-de-origen.md`.

## 5. Precaptación

**Para qué sirve.** Registra las oportunidades de captación que se ven en la calle (letreros, porterías) y lleva las llamadas al propietario hasta que se vuelve tarea o se cierra.

**Quién la ve.** Pestaña «Precaptación» con tres subpestañas: Añadir precaptación, Precaptaciones (el listado del equipo, solo con ese alcance) y Mis precaptaciones (siempre personal: las que registró o tiene a cargo).

### 5.1 Añadir precaptación
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Inmueble | Origen, aliado Club PPH, tipo y categoría | Glosarios, `jet_cct_club_pph` | Origen, tipo y categoría son obligatorios. Con origen Club PPH se pide el aliado | «Registrar precaptaciones» |
| Ubicación | Barrio, dirección y punto de referencia | `jet_cct_barrios` | La ruta se toma del barrio. Se puede agregar un barrio nuevo | Crear barrios: «Crear barrios e inmobiliarias» |
| Contacto | Tipo, nombre, país, celular, teléfono, quién lo promociona y competencia | `jet_cct_inmobiliarias` | Celular obligatorio, de 7 a 15 dígitos. Si lo promociona una inmobiliaria, hay que decir cuál | «Registrar precaptaciones» |
| Evidencias | Una o dos fotos y observaciones | `jet_cct_precaptaciones` | Al menos una foto | El mismo |
| Guardar | Crea el registro a cargo de la persona | `jet_cct_precaptaciones` | No deja repetir el mismo celular, país y dirección | El mismo |

### 5.2 Listado
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Guía, Pendientes y Exportar CSV | Paso a paso, ventana de pendientes y descarga | — | — | El de la subpestaña |
| Total precaptaciones | Cuántas hay con los filtros | `jet_cct_precaptaciones` | — | El de la subpestaña |
| Sin información / Pendientes | Las que faltan por gestionar y su % del listado | La misma y `scm_precaptacion_proceso` | Sin tarea, sin cerrar y en Por llamar, No contestó, En seguimiento o Pendiente de crear tarea, o con razón «Sin información» | El de la subpestaña |
| Duplicadas identificadas | Las marcadas como duplicadas | `razones` | — | El de la subpestaña |
| Conversión a tarea | % que terminó en tarea | Las mismas | con tarea ÷ total × 100, con un decimal | El de la subpestaña |
| Píldoras de estado | Por llamar, No contestó, Contactado, En seguimiento, Pendiente de crear tarea, Cerrada y Convertida | `scm_precaptacion_proceso`, `scm_precaptacion_gestiones` | Manda la tarea vinculada; después el proceso; en registros viejos se lee lo escrito, sin inventar llamadas | El de la subpestaña |
| Filtros | Buscar, estado, agenda, tipo y barrio; en «Más filtros», fechas, celular, tarea, ruta, categoría y otros | `jet_cct_precaptaciones` | En el listado del equipo hay además funcionario, competencia, origen, razón y seguimiento | El de la subpestaña |
| Tabla | Evidencia, fechas, funcionario, barrio, tipo, categoría, resultado, razón y tarea | Las mismas | De la más nueva a la más vieja | El de la subpestaña |
| Detalles | Ficha completa con el historial de gestiones | `scm_precaptacion_gestiones` | — | El de la subpestaña |
| Editar | ¿Llamó o solo corrige datos?, ¿contestó?, ¿merece tarea, seguir llamando o no avanza?, próxima llamada, notas y datos del contacto | `scm_precaptacion_proceso`, `scm_precaptacion_gestiones` | A la tercera llamada seguida sin respuesta se cierra sola. «No avanza» pide motivo (lista de Configuración) | «Editar resultados de precaptación»; propia o con alcance de equipo |
| Crear tarea | Formulario de la tarea de captación | `jet_cct_tickets` | Solo en «Pendiente de crear tarea». La tarea de una precaptación propia queda para la misma persona | «Crear tarea desde precaptación» |
| Trasladar | Otra persona la llama, con motivo | `scm_precaptacion_proceso` | Solo abiertas y sin tarea. Quien la registró la sigue viendo como suya | «Editar resultados de precaptación» |
| Duplicada y Sin información | Marcan el registro | `jet_cct_precaptaciones` | — | Administradores |

### 5.3 Ventana «Pendientes de precaptación»
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Seis tarjetas | Por llamar, No contestó, Por determinar, En seguimiento, Tarea por crear y Llamadas vencidas | Precaptaciones abiertas | Por contactar = por llamar + no contestó; por determinar = contactado + en seguimiento. Cada una filtra el listado | El de la subpestaña |
| Sin próxima llamada | Cuántas en No contestó o En seguimiento no tienen fecha | `next_contact_at` | — | El de la subpestaña |
| Por responsable | Tabla con cada persona y sus pendientes | Las mismas | De más a menos; marca a los retirados | El de la subpestaña |
| Vincular captaciones hechas desde Llamadas | Une precaptaciones con tareas del mismo celular o correo | `jet_cct_tickets` | Solo tareas creadas después de la precaptación, una por tarea | Administradores |
| Repartir pendientes de retirados y Redistribuir | Pasa pendientes a otras personas | `scm_precaptacion_proceso` | Las de arriendo a consultores/as de arriendo y las de venta a los de venta, a quien tenga menos | Administradores |
| Depurar años anteriores | Cierra lo abierto de antes del 1 de enero de 2026 | La misma | Conserva el historial y se puede reabrir | Administradores |

Código: `src/Precaptacion/` (`PageView`, `FormView`, `LegacyPanel`, `Workflow`, `ManagementHistory`, `Repository`, `TaskMatcher`, `Module`), `public/precaptacion-api.php`, `public/assets/js/precaptacion.js`.

## 6. Tareas

**Para qué sirve.** Es la lista de todos los negocios en curso y terminados, y la ventana donde se atiende cada uno.

**Quién la ve.** Una pestaña por etapa: «Tareas abiertas», «Tareas postergadas» y «Tareas cerradas», cada una con su alcance. «Mis tareas» es siempre personal. «Todas las tareas» solo la ve quien tiene todo el equipo en las tres. Sin la acción «Ver detalle de la tarea» se ve la lista, pero no se abre ninguna.

### 6.1 En qué etapa cae cada tarea

Datos: `jet_cct_tickets`, columnas `estado_comercial`, `estado` y `estado_administrativo`.

| Etapa | Estados comerciales | Regla |
|---|---|---|
| Abiertas | Nuevo, Contactado, Prospectación, Prospectado, En búsqueda, Mostrando, En estudio, En cierre, Aprobado, Por publicar, Pendiente colocar aviso, En actividad comercial, En ruta, Retocando, Aplazado | Además, el estado general debe ser Nuevo o En proceso, y el administrativo no puede ser Postergado |
| Postergadas | Postergado | O el estado general o el administrativo dicen Postergado, y no está cerrada |
| Cerradas | Cerrado, Desistido, Rechazado, Trasladado, Finalizado, Duplicado, Entregado, Captado, Recaptado, Vendido | O el estado general dice Cerrado |
| Todas y Mis tareas › Todas | Cualquiera de los anteriores | — |

El panel nunca cambia el estado administrativo.

### 6.2 Lista de tareas

Es la misma pantalla en las cinco pestañas; cambian la etapa y el alcance.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Exportar Vista y botón de descarga de la tabla | Bajan un CSV | La tabla en pantalla | Solo las filas de la **página visible** (24), no todo el resultado | «Exportar a CSV las tareas de la vista» |
| Ver mis atrasadas (N) | En Mis tareas, filtra las suyas fuera de plazo | `jet_cct_tickets` | Solo en la etapa Abiertas y si hay alguna | El de la pestaña |
| Auditar Atrasados (N) | Abre el panel lateral por consultor/a (sección 2.4) | Las mismas tareas de la lista | Respeta los filtros puestos, menos «¿Va a tiempo?» | El de la pestaña |
| Etapas de Mis tareas | Abiertas, Postergadas, Cerradas y Todas, con su conteo | `jet_cct_tickets` | — | «Mis tareas» |
| Embudo por estado | «Todos» y cada estado comercial con cuántas hay | `jet_cct_tickets` | Cuenta con los filtros puestos. Un estado en cero no sale. Una tarea que está en la etapa por su estado general se cuenta como Postergado o Cerrado | El de la pestaña |
| Búsqueda rápida | Número, asunto, descripción, cliente, contacto, consultor/a, inmueble, dirección, barrio, tema, medio o prioridad | `jet_cct_tickets` | Un celular se encuentra aunque tenga espacios, guiones o 57 | El de la pestaña |
| ID Tarea, Tema de ayuda, Tipo Gestión (medio) | Filtros exactos; el número acepta parte del código | La misma | Sin tema elegido, solo los temas comerciales | El de la pestaña |
| Responsable | Filtra por consultor/a | `jet_cct_funcionarios` | — | Alcance de equipo en esa pestaña |
| Zona / Barrio | Barrio de la tarea | `jet_cct_barrios`, `jet_cct_inmuebles` | Encuentra también las que piden ese barrio entre varios y las que tienen un inmueble allí | El de la pestaña |
| ¿Va a tiempo? | Fuera de plazo o a tiempo | Plazos por tema | Solo actúa en Abiertas; en las demás etapas no filtra | El de la pestaña |
| Opciones avanzadas | Solicitante, correo, celular y fechas | `jet_cct_tickets` | Las fechas son las de creación | El de la pestaña |
| Restablecer y Aplicar Filtros | Limpian o aplican | — | — | El de la pestaña |
| Ordenar | Más urgentes (abiertas), actividad más reciente, más tiempo sin actividad, creadas primero o últimas, próximas a retomar (postergadas) | `jet_cct_tickets` | De fábrica: las abiertas, primero las atrasadas y las de más días; las demás, por actividad | El de la pestaña |
| Tabla | Número y prioridad, tarea y cliente, responsable, inmueble y zona, estado comercial, plazo y acciones | `jet_cct_tickets`, `jet_cct_inmuebles` | Barrio, dirección y tipo se completan con el inmueble si la tarea no los tiene | El de la pestaña |
| Columna «¿Va a tiempo?» en abiertas | Días usados de los que tiene | Plazos por tema | Vencido si los días superan el plazo; Por vencer desde el 80 % del plazo; si no, OK | El de la pestaña |
| Columna «¿Va a tiempo?» en postergadas | Hasta cuándo y cuántos días faltan | `fecha_retomar` | Sin fecha dice «Sin fecha para retomar» | El de la pestaña |
| Columna «¿Va a tiempo?» en Todas | Cerrado o Postergado; en las que siguen abiertas dice «0 / 30 días · OK» | — | En Todas y en Mis tareas › Todas **no se calcula el plazo**: ese dato no sirve para saber si una abierta está atrasada. Para eso, usar Abiertas | El de la pestaña |
| Acciones | WhatsApp al cliente y abrir la tarea | — | — | Abrir: «Ver detalle de la tarea» |
| Páginas | 24 tareas por página | — | — | El de la pestaña |

**Plazo por tema: dos casos.** El cálculo usa la primera regla cuyo nombre esté contenido en el tema. Por eso Recaptación toma siempre el plazo de Captación, y «Arriendo o venta», el de Arriendo, aunque en Configuración se les ponga otro.

Código: `src/Views/CommercialDashboardView.php` (`renderTickets` y las que llama), `src/Commercial/CommercialTicketsRepository.php`, `src/Commercial/CommercialStatusCatalog.php`, `src/Commercial/CommercialSlaService.php`.

### 6.3 Ventana de la tarea: encabezado y datos

La ventana no usa pestañas: a la izquierda van los datos y los botones, y a la derecha, los formularios y la cronología.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Etiquetas | Número, estado comercial, estado general, medio, prioridad y tema | `jet_cct_tickets` | — | «Ver detalle de la tarea» |
| Asunto, descripción y adjuntos | Lo que pidió el cliente | La misma | — | El mismo |
| Es comisionista | Aviso con qué se le puede compartir: la ficha pública y la visita acompañada | `jet_cct_cct_llamadas`, `scm_broker_marks` | Manda lo comprobado; después, lo que dijo el cliente; de último, lo que leyó la IA. En prueba | Módulo «Comisionistas» |
| Por calificar. Falta saber… | Lo que falta para calificar la búsqueda | `scm_client_requirements` y la tarea | Ver 6.6. En prueba | «Ficha del cliente» |
| Barrios y presupuesto del cliente | Lo que pide o acepta y su rango | `barrios_pedidos`, `presupuesto`, `presupuesto_minimo` | Solo si los dijo | El mismo |
| Ficha del inmueble | Abre la ficha interna | `jet_cct_inmuebles` | Si la tarea tiene código | El mismo |
| Creación, última actividad y tiempo transcurrido | Fechas de la tarea | `fecha`, `fecha_actualizacion` | Transcurrido = días corridos desde que se creó | El mismo |
| Cliente | Nombre, correo y celular con copiar y WhatsApp | `jet_cct_tickets` | Usa el número de WhatsApp si lo dio, con su indicativo | El mismo |
| Consultor/a responsable | Quién la tiene | La misma | — | El mismo |
| ¿Va a tiempo? | Barra con el día en que va | Plazos por tema | A tiempo, Por vencer (desde el día de alerta configurado) o Fuera de plazo. Cerrada o postergada no cuenta | El mismo |
| Traslado por aceptar | En captación, aceptar o devolver el traslado | `scm_captation_handoffs` | Decide solo quien la recibió; mientras tanto responde quien la entregó. En prueba | Módulo «Controles de captación» |

### 6.4 Ventana de la tarea: atender al cliente
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Responder | Mensaje al cliente con archivos y enlaces de inmuebles | `jet_cct_historial_del_ticket` | Le llega por correo y WhatsApp. Puede cambiar el estado, solo entre estados abiertos; para cerrar abre el formulario de cierre | «Responder al cliente» |
| Registrar gestión | Lo que se hizo por fuera del panel: canal (llamada, WhatsApp, correo, presencial) y resultado, o que no hay oferta compatible | `jet_cct_notas_ticket` | Si el cliente respondió, el detalle es obligatorio. «Sin oferta» exige haberle avisado. Detiene las alertas y marca actividad. El cliente no lo ve | «Responder al cliente» |
| Seguimiento | Revisión interna entre coordinación y consultor/a, con archivos | `jet_cct_seguimiento_ticket` | Le llega al responsable y a los marcados en Notificaciones internas, no al cliente | «Registrar seguimientos» |
| Nota interna | Texto privado | `jet_cct_notas_ticket` | — | «Agregar notas internas» |
| Recuperación de Mercadeo | Ver 6.9 | `scm_marketing_recoveries` | En prueba | «Recuperaciones de Mercadeo» |
| Guías | Respuestas comerciales listas para usar, primero las del estado de la tarea | `jet_cct_respuesta_de_ticket`, categoría Comercial | — | Verlas: quien abre la tarea. Usarlas: Responder. Cambiarlas: «Respuestas guía» |

### 6.5 Ventana de la tarea: avanzar el negocio

Cada botón sale solo en los temas donde sirve.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Aviso nuevo o Ver aviso nuevo | Registra el aviso en fachada | Registro de avisos | Captación, recaptación, retoque y ruta, con un código de inmueble. Uno por tarea | Pestaña «Añadir aviso» y «Registrar avisos» |
| Ingresar, completar o editar inmueble | Formulario del inmueble, con código adelantado | `jet_cct_inmuebles` | Captación y recaptación | «Ingresar inmuebles» |
| Eliminar código | Quita un código adelantado sin información, con motivo | `jet_cct_inmuebles` | Solo si nunca se publicó | «Eliminar códigos adelantados» |
| Multimedia del inmueble | Fotos y video | `jet_cct_inmuebles` | Botón aparte en actualización; en captación va dentro del formulario | «Subir y ordenar fotos» |
| Origen y canal | Ver 6.7 | `scm_task_origins` | Abiertas de arriendo, venta, captación y recaptación | «Origen y canal» |
| Ficha del cliente | Ver 6.6 | `scm_client_requirements` | Abiertas de arriendo y venta | «Ficha del cliente» |
| Sugerir barrios | Hasta 5 barrios cercanos con inmuebles que le sirven, y qué respondió el cliente | `jet_cct_barrios`, `jet_cct_inmuebles`, `scm_neighborhood_suggestions` | A 3 km o menos o en la misma ruta; del tipo, destinación y presupuesto; publicados y con la actualización al día. No usa IA ni escribe al cliente | «Responder al cliente» |
| Cotizar inmuebles | Ver sección 7 | `jet_cct_cotizacion_inmuebles` | Arriendo y venta. Deja de salir cuando hay estudio aprobado o mandato | «Crear y enviar cotizaciones» |
| Estudio de aseguradora | Ver sección 8 | `jet_cct_estudios_aseguradoras` | Arriendo, cuando ya hay cotización o estudios | Cualquiera de las tres acciones de estudios |
| Ofertas de compra | Ver 6.8 | `scm_purchase_offers` | Venta abierta | «Ofertas de compra» |
| Cierre del negocio (n/4) | Etapas: estudio aprobado, mandato creado, hoja de cierre aprobada y mandato firmado | Estudios, mandatos y cierres | Sale desde que hay un estudio y se habilita con el estudio aprobado o un mandato | Pestaña «Contratos de mandato» |
| Agenda comercial | Agendar evento, ver agenda y eventos pendientes de cerrar | `calendario_actividades` | En arriendo y venta pide cotización | Pestaña Calendario; agendar: «Agendar eventos de la tarea» |
| Asistente con IA | Resumen de la tarea y siguientes pasos | `scm_commercial_task_analyses` | Hasta 3 guardados por tarea; si ya hay uno de hoy, lo reutiliza. Solo lee lo que el cargo puede ver | «Análisis de la tarea con IA» |

### 6.6 Ficha del cliente y calificación

**En prueba** el aviso de lo que falta (Activación › Calificación de búsquedas). La ficha depende solo del permiso.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Qué busca | Tipo, destinación, para qué compra, sector económico y barrios | `scm_client_requirements` y la tarea | Cada dato lleva su importancia: obligatorio, lo prefiere, le da igual, no aplica o por confirmar | «Ficha del cliente» |
| Cuánto y cuándo | Presupuesto, si puede ampliarlo, fecha de mudanza o plazo de compra, forma de pago y crédito | Las mismas | La fecha de mudanza es de arriendo; plazo, pago y crédito, de venta | El mismo |
| Cómo lo quiere | Habitaciones, baños, parqueaderos, área, estratos, amoblado y características | Las mismas | — | El mismo |
| Guardar | Cada cambio es una fila nueva | `scm_client_requirements` | Deja nota interna y marca actividad. Barrios y presupuesto pasan también a la tarea | El mismo |
| Misma necesidad | Dice si otra tarea del cliente es la misma búsqueda (arrendaría o compraría) | La misma | Así Reportes no la cuenta dos veces al sumar | El mismo |
| Calificarla aunque falte algo | Excepción con su motivo | La misma | Solo cubre lo que falta ese día | «Dejar calificada una búsqueda» |
| Historial de cambios | Quién cambió qué y cuándo | La misma | — | El mismo |

**Cuándo queda calificada** (versión 2 de la regla, desde el 24 de diciembre de 2026). Tienen que estar las siete cosas:

1. Si arrienda o compra. Con el tema «Arriendo o venta» todavía falta definirlo.
2. Un celular o un correo válido.
3. Los barrios, o que le da igual.
4. El presupuesto, con un valor. «Le da igual» no sirve aquí.
5. Cuándo lo necesita: fecha de mudanza o plazo de compra.
6. Un responsable.
7. Un próximo paso con fecha: cita sin hacer, llamada programada, recordatorio o fecha para retomar. A una cerrada no se le pide.

Lo demás solo **completa** la ficha. La primera fecha en que se califica se guarda y no se borra. La regla no frena ninguna gestión. Reportes usa una copia del mismo archivo de reglas.

Código: `src/Commercial/Requirements/` (`ClientRequirements`, `Qualification`, `NextSteps`), `resources/calificacion/reglas.json`, `public/assets/js/commercial-client-requirements.js`.

### 6.7 Origen y canal
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Medio registrado | El de la llamada | `jet_cct_tickets.medio` | No cambia nunca aquí | «Origen y canal» |
| Origen y canal | Dónde nos conoció y por dónde escribió | `resources/medios/equivalencias.json`, `scm_medio_equivalences`, `scm_task_origins` | Se leen del medio; si alguien los corrigió, vale la última corrección. Lo que no se sabe queda «por confirmar» | El mismo |
| Corregir | Nuevo origen o canal, cómo se sabe y el motivo | `scm_task_origins` | El motivo tiene al menos 5 letras. Cada corrección es una fila nueva y deja nota interna | El mismo |
| Campaña | Por cuál campaña llegó | Tablas `scm_mkt_*` | En prueba | Módulo «Campañas y origen» |

Código: `src/Commercial/Medios/TaskOrigin.php`, `MedioEquivalences.php`, `public/assets/js/commercial-task-origin.js`. Más detalle: `docs/origen-y-canal.md`.

### 6.8 Ofertas de compra
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Oferta nueva | Inmueble, valor, forma de pago, fecha y detalle | `scm_purchase_offers` | El inmueble es el de la tarea o uno cotizado, sin vender. Valor mínimo, $ 1.000.000 | «Ofertas de compra» |
| Qué pasó con la oferta | Contraoferta, el cliente la cambió, aceptada, rechazada o retirada | La misma | Rechazada y retirada piden el porqué y la terminan. La fecha no puede ser futura ni anterior al paso previo | El mismo |
| Historial | Cada paso con su valor, fecha y quién lo registró | La misma | Nada se edita ni se borra. No cierra la tarea ni marca el inmueble vendido | El mismo |

El permiso nace sin marcar, así que mientras no se dé a un cargo solo lo ven los administradores. Código: `src/Commercial/CommercialPurchaseOffers.php`, `public/assets/js/commercial-purchase-offers.js`.

### 6.9 Recuperaciones de Mercadeo (en prueba)
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Cuándo sale | En tareas de arriendo o venta que se cerraron perdidas o se postergaron | `scm_task_closures` | No sale si arrendó con nosotros, estaba repetida o sigue en otra tarea | «Recuperaciones de Mercadeo» |
| Elegir qué hizo | Una gestión registrada, un mensaje o una cotización **suya** en esa tarea | Notas, historial y `jet_cct_cotizacion_inmuebles` | Posterior a la pérdida y anterior a la reactivación. El responsable de la tarea no puede anotarla | El mismo |
| Quitar | Anula lo propio, con motivo | `scm_marketing_recoveries` | No borra: agrega otra fila | El mismo |

Qué negocios se recuperaron y cuánto ingresó lo cuenta solo Reportes, con los cobros de Gestión Financiera. Código: `src/Commercial/Recovery/MarketingRecoveries.php`, `public/assets/js/commercial-task-recovery.js`.

### 6.10 Estado de la tarea: postergar, trasladar, editar, activar y cerrar
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Postergar | Motivo, fecha para retomar, mensaje al cliente y archivos | `jet_cct_tickets` (`fecha_retomar`, `motivo_postergacion`), `scm_task_closures` | Desde mañana. Ese día a las 7:00 a. m. (o el siguiente hábil) vuelve sola a Nuevo y le llega un correo al responsable. El cliente recibe el mensaje y la fecha | «Postergar tareas» |
| Postergar en arriendo y venta | Además pregunta si la pausa se habló con el cliente y qué se hará al retomarla | `scm_task_closures` | En arriendo siempre; en venta, según el módulo «Cierre de ventas» (en prueba) | El mismo |
| Soporte de la pausa | Con qué se sabe que el cliente la acordó | La misma | En prueba (módulo «Soporte de retomas y motivos»). Si no se ha podido hablar con él, es un reintento de máximo 5 días hábiles | El mismo |
| Cambiar o poner fecha | Corrige la fecha para retomar | `jet_cct_tickets`, `scm_task_closures` | No avisa al cliente; actualiza la misma postergación, con otra versión | El mismo |
| Aviso por postergar varias veces | A la segunda seguida sin avance le avisa a supervisión | Historial de la tarea | Vuelve a cero con una respuesta del cliente, cita, visita, cotización o estudio. Sigue el alcance de las alertas | Automático |
| Trasladar | Nuevo responsable y motivo | `jet_cct_tickets`, `jet_cct_historial_del_ticket` | Avisa al nuevo responsable por correo y WhatsApp y le da al cliente el contacto. En captación, quien la recibe la acepta o la devuelve (en prueba) | «Trasladar tareas» |
| Editar datos | Asunto, descripción, tema, prioridad y datos del cliente | `jet_cct_tickets` | El contacto se corrige también en la llamada y en la ficha del cliente. Cambiar el responsable es un traslado | «Editar datos de la tarea» |
| Activar | Vuelve a un estado abierto, con motivo | `jet_cct_tickets` | Solo en postergadas y cerradas. Avisa al cliente y borra la fecha para retomar | «Activar tareas» |
| Marcar vendido | Inmueble, valor, fecha, comprador y soporte | `jet_cct_inmuebles_vendidos`, `jet_cct_inmuebles`, `scm_sale_reviews` | Tareas de venta abiertas. Acredita la venta al responsable de la tarea, pasa el inmueble a Vendido y cierra la tarea. El soporte se pide en prueba (módulo «Cierre de ventas»); sin él queda en Ventas por revisar | «Cerrar tareas» |
| Cerrar tarea | Resultado, motivo y observación | `jet_cct_tickets`, `scm_task_closures` | Sin formulario nuevo: estado, motivo de la lista y observación. El cliente recibe la observación, salvo en Duplicado y Trasladado | «Cerrar tareas» |
| Cerrar una captación | Captado y Recaptado piden el inmueble; Duplicado y Trasladado, la otra tarea | `scm_captation_log` | En prueba (módulo «Controles de captación») | El mismo |

### 6.11 «¿Qué pasó con el cliente?»

Sale al cerrar una tarea de arriendo, siempre, y de venta, según el módulo «Cierre de ventas» (en prueba). El estado comercial sale de la respuesta. Se guarda una fila en `scm_task_closures` por cada cierre o postergación, también cuando se usa el formulario de siempre.

| Código | Respuesta en arriendo | Respuesta en venta | Queda como | Qué se pide |
|---|---|---|---|---|
| R01 | Arrendó con nosotros | No sale: se usa «Marcar vendido» | Entregado | Un estudio aprobado en la tarea |
| R02 | Arrendó directo con el propietario | Compró directo con el propietario | Desistido | Motivo, canal y soporte |
| R03 | Arrendó con otra inmobiliaria | Compró con otra inmobiliaria | Desistido | Lo anterior y, si la dijo, cuál inmobiliaria |
| R04 | Arrendó, pero no dijo con quién | Compró, pero no dijo con quién | Desistido | Motivo, canal y soporte |
| R05 | Ya no va a arrendar | Ya no va a comprar | Desistido | Motivo y, en prueba, el soporte de lo que dijo |
| R06 | No logramos contactarlo | Igual | Cerrado | Al menos un intento de contacto registrado |
| R07 | La aseguradora rechazó el estudio | No sale | Rechazado | Un estudio rechazado en la tarea |
| R08 | No sabemos qué pasó | Igual | Cerrado | Qué se intentó y qué falta. Queda por confirmar |
| A01 | Está repetida en otra tarea | Igual | Duplicado | El número de la otra tarea |
| A02 | Sigue en otra tarea | Igual | Trasladado | El número de la otra tarea |

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Motivo principal y otro motivo | Lista en ocho categorías: Inventario, Precio, Atención, Inmueble o propietario, Requisitos, Decisión personal, Contacto y zona, y Excepción | Configuración › Motivos y listas y catálogo fijo | Cada motivo tiene un código interno para contarlo igual aunque cambie el texto. «Motivo desconocido» pide qué se intentó | «Cerrar tareas» |
| ¿Quién dice que ese fue el motivo? | Lo dijo el cliente o es lo que creemos | — | Obligatorio | El mismo |
| Soporte | Un mensaje del cliente, una gestión de la tarea en que respondió, un archivo o «No tengo» | `jet_cct_historial_del_ticket`, `jet_cct_notas_ticket` | «No tengo» deja cerrar, pero queda **por confirmar** | El mismo |
| ¿Era un inmueble nuestro?, barrio y valor | Datos opcionales del negocio hecho por fuera | `scm_task_closures` | Si no se sabe el valor queda vacío, nunca en cero | El mismo |
| Observación para el cliente | Lo único que él recibe | `jet_cct_historial_del_ticket` | Lo demás es interno | El mismo |
| Pidió que no lo contacten más | No le sale el aviso del cierre | `scm_contact_restrictions` | Vale en todas las listas si el módulo de bajas le aplica a la persona (en prueba) | El mismo |

R02 a R08 cuentan como lo que pasó con el cliente; A01 y A02 van aparte y no son pérdidas. Código: `src/Commercial/Closures/ClosureCatalog.php`, `TaskClosures.php`, `public/assets/js/commercial-closure.js`. Más detalle: `docs/motivos-cierre-y-desistimiento.md`.

### 6.12 Avisos enviados y cronología
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Avisos enviados | A quién le salió cada correo y WhatsApp: enviado, en cola o sin enviar | Cola de notificaciones | «Enviado» quiere decir que el servidor de correo o Meta lo recibió. Se abre sola si algo falló | «Ver detalle de la tarea» |
| Contadores | Registros, respuestas, seguimientos y notas | Las tres tablas de historial | — | El mismo |
| Cronología | Respuestas, seguimientos y notas, de lo más nuevo a lo más viejo, con adjuntos y el botón «Ver aviso» | `jet_cct_historial_del_ticket`, `jet_cct_seguimiento_ticket`, `jet_cct_notas_ticket` | Hasta 300 entradas. Lo que quedó en dos tablas por la misma acción se ve una vez | El mismo |
| Editar entrada | Corrige el texto propio | Las mismas | Hasta 2 veces; queda marcada «Editada» y no se le reenvía al cliente | «Historial de la tarea»; propia o administrador |
| Eliminar entrada | La borra y deja una nota de constancia | Las mismas | Los mensajes del cliente no se tocan | El mismo |

Código de la ventana: `src/Views/CommercialTicketModalView.php`, `src/Http/Controller/CommercialApiController.php`, `src/Commercial/CommercialTaskTools.php`, `CommercialTimelineEditor.php`, `TaskDeliveries.php`, `CommercialPropertySaleService.php`, `src/Commercial/FollowUp/ContactLog.php`, `src/Commercial/Neighborhoods/NeighborhoodSuggester.php`, `public/assets/js/commercial-dashboard.js`.

## 7. Cotizaciones

**Para qué sirve.** Arma desde la tarea una propuesta con varios inmuebles y la comparación entre ellos, y se la envía al cliente. La pestaña guarda todas las enviadas.

**Quién la ve.** Pestaña «Cotizaciones de inmuebles»: solo las suyas o las de todo el equipo. «Mis cotizaciones» es siempre personal.

### 7.1 Cotizar desde la tarea
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Datos del cliente | Tipo (arriendo o venta), nombre, correo, celular y observaciones | `jet_cct_tickets` | Hace falta correo o celular | «Crear y enviar cotizaciones» |
| Consultado y similares | El inmueble por el que preguntó y hasta 6 parecidos | `jet_cct_inmuebles` | Mismo tipo y ciudad, precio ± 20 %, con la actualización al día; primero los del mismo barrio y después los de precio más cercano | El mismo |
| Buscador y Más filtros | Código, barrio, tipo, ciudad, precio, habitaciones, baños, área, parqueaderos, estrato, antigüedad, permuta, piso y otros | `jet_cct_inmuebles` | Solo inmuebles públicos. Uno con la actualización vencida sale, pero no se puede agregar | El mismo |
| Tarjeta del inmueble | Precio, datos, foto, Agregar y Ver ficha | La misma | «Por vencer» si está en alerta de actualización | El mismo |
| Seleccionados | Lista con el conteo | — | Mínimo 3 y máximo 20 | El mismo |
| Menos de 3 | Pide el motivo (15 letras o más) | `scm_quote_authorizations` | Quien autoriza la envía de una vez; los demás la mandan a gerencia y al cliente no le sale nada hasta la respuesta | Autorizar: «Autorizar cotizaciones con menos de 3 inmuebles» |
| Crear y enviar | Guarda y envía con enlace y PDF | `jet_cct_cotizacion_inmuebles`, historial de la tarea y de cada inmueble | Revisa otra vez que todo esté público y al día | El mismo |
| Cotizaciones y solicitudes de la tarea | Las anteriores, con «Ver» | Las mismas | — | El mismo |

### 7.2 Pestaña Cotizaciones
| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Autorizaciones de gerencia | Pendientes, autorizadas, rechazadas y anuladas de los últimos 30 días, con Autorizar y Rechazar | `scm_quote_authorizations` | Al autorizar, sale sola al cliente a nombre del consultor/a. Quien no autoriza ve solo las suyas | «Autorizar cotizaciones…» para responder |
| Total y este mes | Cuántas hay con los filtros y cuántas desde el día 1 | `jet_cct_cotizacion_inmuebles` | — | El de la pestaña |
| Filtros | Buscar, tipo, consultor/a, desde y hasta | La misma | Consultor/a, solo con alcance de equipo | El de la pestaña |
| Tabla | Número y fecha, cliente, inmuebles (primeros 4), tarea y consultor/a | La misma | 25 por página | El de la pestaña |
| Ver | La cotización como la ve el cliente, con copiar enlace, PDF y abrir | La misma | — | El de la pestaña |

Código: `src/Views/CommercialQuotesView.php`, `src/Commercial/Quotes/` (`CommercialQuotesService`, `CommercialQuotesRepository`, `QuoteComparison`, `QuoteAuthorizationRepository`, `QuotePdf`), `public/cotizacion.php`, `public/assets/js/commercial-quotes.js`.

## 8. Estudios de aseguradora

**Para qué sirve.** Registra el estudio del cliente en la aseguradora y su respuesta. Al aprobarlo, crea el caso de entrega y el contrato de arrendamiento.

**Quién la ve.** Pestaña «Estudios de aseguradora»: solo los suyos o los de todo el equipo. «Mis estudios» es siempre personal.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Nuevo estudio (desde la tarea) | Aseguradora, número de solicitud, canon y datos del cliente | `jet_cct_estudios_aseguradoras` | La tarea pasa a «En estudio» y el cliente recibe un enlace para seguirlo | «Crear y editar» estudios |
| Editar | Corrige los datos y, en los aprobados, los documentos | La misma | No en los desistidos | El mismo |
| Registrar respuesta | Aplazado, Aprobado, Rechazado o Desistido | La misma | Aplazado pide qué falta; Rechazado y Desistido, el motivo. Siempre avisa al cliente | «Registrar la respuesta» |
| Aprobar, por pasos | Inmueble, llaves, fecha posible de entrega y documentos | `jet_cct_estudios_aseguradoras`, `jet_cct_tickets`, `jet_cct_contratos_arrendamiento`, `jet_cct_inmuebles` | Obligatorios: asegurable (1 PDF), recibos de servicios (hasta 6) y documento del arrendatario (hasta 4). Crea el caso de entrega y el contrato «Por entregar», y deja el inmueble en proceso de cierre. Todo o nada | El mismo |
| Desistir negocio | Motivo, observación y confirmación | Las mismas | Solo en aprobados sin entregar. El inmueble vuelve a borrador y se cierra el caso de entrega. Con «Cambio de inmueble» el estudio vuelve a esperar respuesta | «Desistir el negocio» |
| Píldoras de estado | Todos, Esperando respuesta, Aplazado, Aprobado, Entregado, Negocio desistido, Rechazado y Desistido | `jet_cct_estudios_aseguradoras` | Conteo con los demás filtros | El de la pestaña |
| Filtros | Buscar, aseguradora, consultor/a, desde y hasta | La misma | — | El de la pestaña |
| Tabla | Estudio, cliente, aseguradora y canon, inmueble, tarea y consultor/a | La misma | 25 por página | El de la pestaña |
| Responder, Ver y Enlace | Responde sin salir de la lista, abre el estudio y copia el enlace del cliente | — | Responder sale mientras espera respuesta o está aplazado | «Registrar la respuesta» para responder |

Código: `src/Views/CommercialStudiesView.php`, `src/Commercial/Studies/`, `public/estudio.php`, `public/assets/js/commercial-studies.js`. Más detalle: `docs/estudios-aseguradora.md`.

## 9. Contratos de mandato y Hojas de cierre

### 9.1 Contratos de mandato

**Para qué sirve.** Es el contrato con el que el propietario entrega el inmueble en administración: se crea, el propietario lo revisa y se firma en digital.

**Quién la ve.** Pestaña «Contratos de mandato»: solo los suyos o los de todo el equipo. «Mis mandatos» es siempre personal.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Nuevo mandato | Formulario en cinco pasos: contrato y propietarios, inmueble, valores y comisión, garantías y seguros, y condiciones | `jet_cct_contrato_mandato`, `jet_cct_propietarios`, `jet_cct_inmuebles`, `jet_cct_copropiedades` | Una tarea tiene un solo mandato | «Crear y editar el contrato de mandato» |
| Comisión | Se calcula sola | Tasas en `jet_cct_confi_sistema` | Comisión = redondeo((canon + administración) × tasa); IVA = redondeo(comisión × IVA); total = suma de las dos | El mismo |
| Garantías | Por defecto, Berkley o Seguros mundial | Las mismas tasas | Garantía al mes = (canon + administración + IVA del canon) × tasa de la aseguradora | El mismo |
| Prima financiada | Cuota fija, total e intereses | `jet_cct_creditos` | Garantía de servicios en más de 4 cuotas: valor asegurado × tasa. Seguros mundial: ((canon + administración + IVA del canon) × 12 × tasa + expedición) + IVA. Cuota = principal × i(1+i)ⁿ ÷ ((1+i)ⁿ − 1). La recalcula el servidor | El mismo |
| Píldoras de estado | Todos, No enviado, Enviado a firma y Firmado | `jet_cct_contrato_mandato` | — | El de la pestaña |
| Filtros | Buscar y consultor/a | La misma | — | El de la pestaña |
| Tabla | Mandato, propietario, inmueble y canon, revisión y hoja de cierre, consultor/a y lo que falta para firmar | Las mismas, `scm_mandato_revision`, `scm_mandato_observaciones` | 25 por página | El de la pestaña |
| Enviar al propietario | Le llega un enlace para aprobarlo o dejar observaciones | `scm_mandato_revision` | Es opcional. Si los datos cambian después de aprobar, avisa que hay que enviarlo de nuevo | «Enviar el contrato al propietario» |
| Revisión del propietario | Responder y marcar resueltas las observaciones | `scm_mandato_observaciones` | — | «Responder las observaciones» |
| Enviar a firma | Firma digital por correo y celular | Servicio de firma digital | Solo con la hoja de cierre aprobada, o si el inmueble ya está arrendado. Al firmar todos queda «Firmado» con su PDF | «Enviar el contrato a firma digital» |
| Ya arrendado: sin hoja de cierre | Liga el mandato al contrato de arrendamiento que ya existe | `jet_cct_contratos_arrendamiento` | — | «Hacer el mandato de un inmueble ya arrendado» |
| Ventana «Cierre del negocio» | En la tarea, las etapas en orden con sus botones y cuál sigue | Estudio, mandato y hoja | También deja desistir todo el proceso | El de la pestaña y el de cada acción |

### 9.2 Hojas de cierre

**Para qué sirve.** Muestra las hojas con los datos finales de cada arriendo y su aprobación. La hoja se hace en el panel inmobiliario, dentro de una ventana de este.

**Quién la ve.** Pestaña «Hojas de cierre»: solo las suyas o las de todo el equipo. «Mis cierres» es siempre personal.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Píldoras de estado | En verificación de servicios, Esperando respuesta, No aprobada, Aprobada, Realizada y Desistida | `jet_cct_cierres` | Conteo con los demás filtros | El de la pestaña |
| Filtros | Buscar y consultor/a | La misma | — | El de la pestaña |
| Tabla | Hoja y mandato, tarea, propietario y arrendatario, inmueble, quién revisó y quién respondió, y consultor/a | La misma | 20 por página | El de la pestaña |
| Abrir, Editar, Imprimir y Desistir | Abren la hoja del panel inmobiliario | — | Editar y desistir, solo en los estados que lo permiten. Allá se aplican los permisos de ese panel | El de la pestaña y los del panel inmobiliario |

Código: `src/Views/CommercialMandatesView.php`, `CommercialMandateFormView.php`, `CommercialClosingSheetsView.php`, `src/Commercial/Mandates/`, `public/mandato.php`, `public/hoja-cierre.php`, `public/assets/js/commercial-mandates.js`, `commercial-mandate-form.js`. Más detalle: `docs/mandatos.md`.

## 10. Control y calidad

### 10.1 Alertas de seguimiento (en prueba)

**Para qué sirve.** Avisa cuando un cliente de arriendo o de venta se queda sin atender, primero al consultor/a y después a supervisión.

**Quién la ve.** Pestaña «Alertas de seguimiento»: las de sus tareas o las de todo el equipo. En prueba solo salen las de una persona, también para quien ve al equipo.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Píldoras | Todas, Por vencer, Vencidas, En supervisión y Atrasos anteriores | `scm_followup_incidents` | «Atrasos anteriores» empezaron antes de activar las alertas: no se avisan ni suman en Todas | El de la pestaña |
| Filtros | Buscar, qué falta y consultor/a | La misma y `jet_cct_tickets` | — | El de la pestaña |
| Tabla | Tarea, qué falta y qué hacer, límite y consultor/a | Las mismas | — | El de la pestaña |
| ¿Qué hago? | La IA resume qué ha pasado y sugiere un mensaje | `scm_followup_ai` | No envía nada | «Análisis de la tarea con IA» |
| Revisar | «Ya la revisé» o «Falsa alarma», con nota | `scm_followup_incidents` | Nadie revisa sus propias tareas | «Alertas de seguimiento: marcarlas como revisadas» y alcance de equipo |

**Plazos de fábrica**, en horario laboral (lunes a viernes de 8 a 12 y de 2 a 6, sábado de 8 a 12). Se cambian en Configuración.

| Control | Cuenta desde | Arriendo: aviso / límite / supervisión | Venta: aviso / límite / supervisión |
|---|---|---|---|
| Asignación | Se crea sin responsable | — / 5 min / 5 min | — / 5 min / 5 min |
| Primera gestión | Se crea la tarea | 30 min / 1 h / 2 h | 30 min / 1 h / 2 h |
| Primera cotización o propuesta | Se crea la tarea | 1 h / 2 h / 4 h | 2 h / 4 h / 8 h |
| Seguimiento | Primera cotización | 6 h / 8 h / 16 h | 12 h / 16 h / 24 h |
| Sin avance o negocio estancado | Último avance comprobable | 12 h / 16 h / 16 h | 24 h / 32 h / 32 h |

Trasladar no reinicia el plazo; postergada, el tiempo no corre. Lo revisa una tarea programada del servidor. Código: `src/Views/CommercialFollowUpView.php`, `src/Commercial/FollowUp/`, `bin/follow-up-worker.php`, `public/assets/js/commercial-follow-up.js`. Más detalle: `docs/alertas-de-seguimiento.md`.

### 10.2 Encuestas de calidad

**Para qué sirve.** Compara lo que cuenta el cliente al postergar o cerrar su tarea de arriendo con lo que registró el consultor/a.

**Quién la ve.** Pestaña «Encuestas de calidad», que hay que marcar (gerencia y gerencia comercial). Son las de todo el equipo, menos las de las tareas propias. Se apaga, se prueba o se activa en Configuración › Seguimiento y calidad › Encuestas de atención, aparte de los demás módulos.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Cuántos respondieron | Respondidas de enviadas y su % | `scm_surveys` | redondeo(respondidas × 100 ÷ enviadas). Lee las últimas 1.000 | El de la pestaña |
| Píldoras | Por revisar, Respondidas, Sin respuesta y Todas | La misma | Por revisar = respondida, marcada para revisión y sin conclusión. Muestra hasta 200 | El de la pestaña |
| Consultor/a | Filtro | `jet_cct_funcionarios` | — | El de la pestaña |
| Encuesta | Lo registrado al lado de cada respuesta, el comentario y si tuvo alertas vencidas | `scm_surveys` | Marca lo que no coincide y lo que es una queja | El de la pestaña |
| Revisar | Sí hubo una falla nuestra, No hubo falla o No se puede saber, con nota | La misma | No queda en la tarea ni cambia pagos | El de la pestaña |
| Calificación del equipo | Nota general, participación, a tiempo; tablas por funcionario y por tipo de persona | La misma, con los dos paneles | Nota = suma de notas ÷ respuestas, de 1 a 5. La de una persona sale desde un mínimo de respuestas (10 de fábrica). Períodos: 30, 90 o 365 días. No responder no baja la nota | El de la pestaña |

Se envía una sola vez cada 7 días por persona y el enlace vence a los 7 días. Código: `src/Views/CommercialQualityView.php`, `src/Surveys/`, `src/Commercial/Quality/QualitySurvey.php`, `public/encuesta.php`. Más detalle: `docs/encuesta-de-calidad.md`.

### 10.3 Captaciones por revisar

**Para qué sirve.** Lista las tareas de captación con algo que no cuadra o que se está quedando quieto, para que la meta cuente bien las captaciones nuevas.

**Quién la ve.** Pestaña «Captaciones por revisar», que hay que marcar: las de sus tareas o las de todo el equipo. La lista es real aunque el módulo esté apagado; lo que está **en prueba** son los avisos y las reglas nuevas para cerrar, postergar y trasladar.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Píldoras por motivo | Todas y cada motivo con cuántas hay | `jet_cct_tickets`, `jet_cct_inmuebles`, `scm_captation_*`, `calendario_actividades` | Se calcula al abrir. Entran las abiertas y las creadas desde el 1 de enero de 2026 | El de la pestaña |
| Filtros | Tarea, propietario o código, y consultor/a | Las mismas | — | El de la pestaña |
| Tabla | Tarea, qué pasa, desde cuándo, consultor/a y qué hacer | Las mismas | — | El de la pestaña |
| Ligar inmueble | Escribe con qué código se captó | `scm_captation_log` | Si no figuraba captada, además la cierra | «Captaciones por revisar»; cerrarla pide «Cerrar tareas» |
| Indicar la otra tarea | Para las repetidas o trasladadas | `scm_captation_log` | — | «Captaciones por revisar» |
| No hay que corregir | La quita de la lista, con el porqué | `scm_captation_reviews` | No lo puede decidir el responsable de la tarea | El mismo |

**Motivos:** captada sin inmueble, publicada pero no figura captada, estados que no coinciden, repetida o trasladada sin la otra tarea, traslado sin aceptar, cita sin cumplir, pasó la fecha para retomarla, postergada sin fecha y sin próximo paso.

Código: `src/Views/CommercialCaptationReviewView.php`, `src/Commercial/Captation/`, `public/assets/js/commercial-captation.js`. Más detalle: `docs/captaciones-por-revisar.md`.

### 10.4 Búsquedas por calificar

**Para qué sirve.** Dice de qué clientes de arriendo y compra falta saber algo, qué es y desde cuándo.

**Quién la ve.** Pestaña «Búsquedas por calificar», que hay que marcar: las de sus tareas o las de todo el equipo. La lista siempre es real; el aviso dentro de la tarea está **en prueba**.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
|---|---|---|---|---|
| Píldoras | Por calificar, Calificadas y Con excepción | `jet_cct_tickets`, `scm_client_requirements`, `jet_cct_cct_llamadas` | Tareas de arriendo y venta sin cerrar, con la regla de 6.6. Se calcula al abrir | El de la pestaña |
| Filtros | Tarea o cliente, qué dato falta (con cuántas) y consultor/a | Las mismas | — | El de la pestaña |
| Tabla | Tarea, qué falta, desde cuándo, qué sigue y consultor/a | Las mismas, `calendario_actividades`, `jet_cct_log_llamadas` | Primero la que lleva más tiempo pendiente. «Qué sigue» es la fecha más cercana entre cita, llamada, recordatorio y retoma. 50 por página | El de la pestaña |
| Llenar ficha y Abrir tarea | Abren la ficha del cliente o la tarea | — | — | «Ficha del cliente» y «Ver detalle de la tarea» |

Código: `src/Views/CommercialQualificationView.php`, `src/Commercial/Requirements/QualificationListing.php`, `NextSteps.php`. Más detalle: `docs/ficha-del-cliente.md`.

## Sin comprobar

- **Estado actual de cada módulo en prueba:** se guarda en la base del panel (Activación) y aquí solo se leyó el código.
- **Plazos, tasas y valores vigentes:** los de este documento son los de fábrica. Si alguien los cambió en Configuración, valen los guardados.
- **Permisos de cada cargo:** se guardan en la base; aquí se describe qué permiso pide cada cosa, no quién lo tiene.
- **Tareas programadas del servidor** (retomar postergadas, alertas, encuestas y avisos): el código existe, pero no se comprobó que estén programadas.
- **Pantallas de la hoja de cierre:** son del panel inmobiliario y no se revisaron.
- **Entrega real de correos, WhatsApp y firma digital:** depende de servicios externos.
