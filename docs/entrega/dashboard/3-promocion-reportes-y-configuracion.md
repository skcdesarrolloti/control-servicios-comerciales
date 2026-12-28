# Dashboard Comercial · Parte 3: Promoción, Reportes, Notificaciones, Club PPH, Configuración y tareas automáticas
Escrito leyendo el código el 27 de diciembre de 2026. No se consultó la base de datos ni el servidor: lo que depende de ellos dice «Sin comprobar».

**Cómo leer las tablas**

- Las tablas de la base van con el prefijo lógico `wp_`. La cola de mensajes `skc_notification_queue` y las del panel de portales (`integrations`, `properties`, `portal_contracts`…) no llevan prefijo.
- «Ajustes del panel» es una sola fila JSON de `wp_jet_cct_confi_sistema` (`funcion = control_servicios_comerciales_config`). Entre comillas invertidas va la clave dentro de esa fila.
- «Fila compartida» es una fila propia de `wp_jet_cct_confi_sistema` que también leen otras aplicaciones.
- «Permiso» es la acción que pide el servidor, además de poder abrir la pantalla. «—» es que basta con abrirla.
- **En prueba** marca lo que depende de Configuración › Seguimiento y calidad › Activación (`ModuleActivation`). El código los hace nacer en prueba; en qué estado está hoy cada uno: Sin comprobar.
- Los cargos con «Acceso total administrativo» ven todas las pantallas y pueden todas las acciones, salvo lo que esté en prueba con otra persona.

**Contenido:** 1. Promoción · 2. Reportes e informes · 3. Notificaciones · 4. Club PPH · 5. Configuración · 6. Tareas automáticas
# 1. Promoción
Es una pestaña que se marca en Permisos (`promocion`, no viene por defecto). Cada pantalla es una subpestaña con su propio permiso. El menú las agrupa en Resultados, Portales inmobiliarios y Piezas y material. Campañas y resultados y Segmentos se marcan aparte.
## 1.1 Analítica web
**Para qué sirve.** Muestra las visitas al sitio de la empresa: cuántas son, de qué campañas y medios llegan y qué páginas e inmuebles se ven. **Quién la ve.** Subpestaña `analitica_web`. No se limita a lo propio: son datos del sitio.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Aviso de estado | Dice hasta cuándo están procesadas las visitas, si faltan o si se está recalculando | Estado del resumen y ajuste `promotion_tracker_schema` | «Incompleto» si hay visitas sin resumir y la última procesada es del último día del rango o anterior. Al abrir procesa hasta 5.000 visitas pendientes | — |
| Filtros Desde y Hasta · Filtros Campaña y Medio | Rango de fechas<br>Limitan todo lo de la pantalla | `wp_scm_tracker_daily` y nombres de `wp_jet_cct_tracker_camps` | Por defecto 30 días; máximo 366. Nunca pasa de hoy. Los cambios se aplican con «Aplicar»<br>Ofrecen lo visto en los últimos 12 meses. El medio es el de la lista única de Medios | — |
| Visitas | Total del rango | `wp_scm_tracker_daily` | `SUM(hits)` sin robots (`bot = 0`) ni internas (`internal = 0`) | — |
| Visitantes únicos | Personas distintas | `wp_scm_tracker_daily_visitors` | `COUNT(DISTINCT visitor_hash)`. La huella es HMAC-SHA256 de la IP; sin IP, del navegador | — |
| Visitas de usuarios registrados | Visitas con sesión en el sitio y su parte del total | `wp_scm_tracker_daily` | `SUM(hits)` con `registered = 1`; % = registradas × 100 ÷ visitas | — |
| Campañas con visitas | Cuántas campañas trajeron visitas | `wp_scm_tracker_daily` | `COUNT(DISTINCT camp_slug)` sin `general`, `inmueble_view` ni `event_click` | — |
| Nota de lo que no se cuenta | Cuántas son de robots y cuántas internas | `wp_scm_tracker_daily` | Cada excluida cuenta una vez: un robot interno va con los robots. % sobre el total registrado | — |
| Gráfica Visitas por día | Barras por día, máximo y «Ver datos» | `wp_scm_tracker_daily` | `SUM(hits)` por fecha; los días sin visitas salen en cero | — |
| Campañas · Medios | Los 10 primeros, con visitas y únicos | `daily` y `daily_visitors` | Orden por visitas. Un medio que no está en la lista dice «Sin reconocer» | — |
| Páginas más vistas · Sitios de referencia · Países · Ciudades · Inmuebles más vistos | Los 10 primeros con sus visitas | `wp_scm_tracker_daily_top` (`dim` = page, referrer, country, city, object) | `SUM(hits)` por valor | — |
| Composición de la audiencia | Barras de registrados y visitantes | Mismos indicadores | Registrados ÷ visitas; el resto son visitantes | — |
| Calidad del tráfico | Visitas por persona y barras | Mismos indicadores | Visitas ÷ visitantes únicos, con un decimal | — |
| Campaña y canal · Inmuebles por campaña · Ubicación por campaña | Los 15 primeros cruces | `daily`, `daily_visitors` y `daily_top` | No incluyen las visitas normales del sitio | — |
| Registros (botón Cargar registros) | Cada visita: fecha, campaña, medio, página, referencia y ubicación | `wp_jet_cct_tracker_logs` | Solo a pedido, hasta 90 días y 25 por página, de la más nueva a la más vieja | — |
| Columnas IP y Navegador | Se agregan a los registros | `wp_jet_cct_tracker_logs` | Sin el permiso no llegan al navegador | `promocion_ver_ip` |

Las visitas las recibe `public/tracker-hit.php`: solo acepta llamadas del sitio y de los dominios propios, saca país y ciudad de un servicio externo por IP (máximo 0,8 segundos) y agrega las campañas nuevas al catálogo. El sitio no registra clics, por eso no hay sección de eventos.

Código: `src/Views/Promotion/AnalyticsView.php`, `src/Commercial/Promotion/Analytics/*.php`, `public/tracker-hit.php`, `public/assets/js/commercial-promotion.js`
## 1.2 Actividad de portales
**Para qué sirve.** Muestra quién entra a los portales de clientes, propietarios, arrendatarios y Club PPH, y qué menús usa. **Quién la ve.** Subpestaña `actividad_portales`. Es de todos los usuarios de los portales.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Filtros Desde y Hasta · Filtro Tipo de actor · Filtros Portal y Menú · Filtro Usuario o nombre | Rango<br>11 tipos fijos (Club PPH, Cliente, Propietario, Arrendatario…)<br>Coincidencia exacta<br>Busca a una persona | `tipo_actor` de las dos tablas<br>`wp_jet_cct_accesos_portal`<br>Las dos tablas | 30 días por defecto, máximo 366<br>Lo guardado se traduce a esa lista; lo demás es «Otros» y lo vacío «Sin clasificar»<br>Ofrecen lo que hubo en el rango. No filtran las sesiones<br>Usuario exacto o comienzo del nombre | — |
| Accesos a menús | Total y último acceso | `wp_jet_cct_accesos_portal` | `COUNT(*)` por `creado_en` en el rango | — |
| Usuarios únicos | Personas con al menos un acceso | `wp_jet_cct_accesos_portal` | Usuarios distintos | — |
| Usuarios con ingreso · Sesiones acumuladas | Personas cuyo último ingreso cae en el rango<br>Total histórico de esas personas | `wp_jet_cct_sesiones` | Filas con `fecha` en el rango (una por usuario y tipo de actor)<br>`SUM(cantidad_sesiones)`: no es solo del rango | — |
| Gráfica Accesos por día | Barras por día | `wp_jet_cct_accesos_portal` | `COUNT(*)` por día | — |
| Por portal y menú · Por tipo de actor · Usuarios con más accesos · con más sesiones | Los 20 más usados<br>Accesos, usuarios y sesiones<br>Los 12 primeros de cada uno | `wp_jet_cct_accesos_portal`<br>Las dos tablas<br>Una tabla cada uno | Accesos y usuarios distintos<br>Orden por accesos + sesiones<br>Orden por cantidad y, si empatan, por fecha | — |
| Últimos accesos · Columnas IP y Navegador | Fecha, portal, actor, usuario, menú y ruta<br>Se agregan a los últimos accesos | `wp_jet_cct_accesos_portal` | 25 por página<br>Sin el permiso no se consultan | Columnas IP y Navegador: `promocion_ver_ip` |

Código: `src/Views/Promotion/PortalActivityView.php`, `src/Commercial/Promotion/PortalActivityRepository.php`
## 1.3 Destacados en portales
**Para qué sirve.** Administra los destacados de todo el equipo: activar lo que se pidió, repartir cupos, liberar y llevar la promoción Premium. Se abre desde Inmuebles › Destacados; en Promoción solo sale para quien no tiene el menú Inmuebles. **Quién la ve.** Subpestaña `destacados_portales` de Promoción. Sin `destacados_administrar` es «Solo consulta».

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Barra de secciones | Por activar, Inmuebles destacados, Mis inmuebles destacados, Mis solicitudes de destacado, Cupos por persona, Historial y Premium | Las consultas de cada sección | Cada cargo ve solo las suyas | — |
| Llenar cupos libres | Corre el agente con IA persona por persona | Mismo proceso que `bin/highlight-agent.php` | Pide destacados con los cupos libres de cada persona | `destacados_administrar` |
| Filtros | Buscar, Portal, Persona, Desde y Hasta (historial) y Estado (Premium) | — | Buscan por código, barrio, ciudad, tipo o persona | — |
| Por retirar del portal | Lo que se liberó aquí y sigue destacado allá, con «Ya lo quité» y «Dejarlo destacado» | `wp_skc_destacado_solicitudes`, estado por retirar | Hasta confirmarlo sigue ocupando el cupo | `destacados_administrar` |
| Píldoras por portal y aviso de Finca Raíz | Cuántas hay por activar en cada portal y hasta cuándo | `wp_skc_destacado_solicitudes` | Finca Raíz renueva el día 29; lo que no se use se pierde | — |
| Tabla Por activar | Inmueble, portal y duración, razón, oportunidad o negociable, quién lo pidió y enlace al anuncio | Solicitudes, `wp_jet_cct_inmuebles` y tablas del panel de portales | `estado = pendiente`, portal aún sin activar e inmueble Público. Primero Finca Raíz, de la más vieja a la más nueva; 25 por página | — |
| Marcar como destacado (uno o varios) | Deja activo el destacado, descuenta el cupo y avisa | Solicitudes, `wp_jet_cct_inmuebles` y `wp_jet_cct_inmuebles_destacados` | En la acción por varios no se eligen los que no están publicados en ese portal | `destacados_administrar` |
| Inmuebles destacados | Portales activos, de quién es el cupo, hasta cuándo, desde cuándo y veces destacado | `wp_jet_cct_inmuebles` y su historial | Inmueble Público con algún portal en «Si». Vence en la fecha de activación + días del portal; Proppit no vence | — |
| Liberar | Quita el destacado antes de tiempo y avisa a quien tenía el cupo | Las mismas tablas | Finca Raíz y Ciencuadras no devuelven el cupo; Proppit sí, cuando se confirma el retiro | `destacados_administrar` |
| Comparar con Proppit | Se pega la lista de Proppit, dice qué falta aquí y permite registrarlo | Lista pegada contra `wp_jet_cct_inmuebles` | Solo Proppit: sus cupos son a la vez | `destacados_administrar` |
| Tarjetas de cupos: Límite general, Asignados, Usados, Pendientes, Disponibles asignados, Sin asignar y Excedidos | Suma de todos los portales | `wp_jet_cct_confi_sistema`, `wp_jet_cct_funcionarios`, historial y solicitudes | Disponible = asignado − usado − pendiente, nunca menos de 0. Excedido = usado + pendiente − asignado. Sin asignar = límite − asignados. En portales con cupo mensual, usado son las activaciones desde la última renovación | — |
| Tarjeta de cada portal | Barra de asignados sobre el límite, usados, pendientes, disponibles, libres y lo que queda en el portal | Lo mismo y `portal_contracts` | % = asignados ÷ límite; sin límite, (usados + pendientes) ÷ asignados | — |
| Editar límites generales · Tabla Cupos por persona | Abre Configuración › Inmuebles › Cupos de destacados<br>Asignados, usados, pendientes, disponibles y exceso | `wp_jet_cct_funcionarios` | Solo administradores<br>Personas activas de nueve cargos fijos en el código | Editar límites generales: Acceso total |
| Botón Cupos | Cambia los cupos de una persona | `wp_jet_cct_funcionarios` | De 0 a 10.000 por portal; con límite general, la suma no puede pasarlo | `destacados_administrar` |
| Historial | Cada vez que un inmueble quedó destacado | `wp_jet_cct_inmuebles_destacados` | Del más nuevo al más viejo | — |
| Premium: lista · Marcar o Retirar Premium | Inmueble, estrato, consultor/a, estado y reportes<br>Cambia el inmueble y su publicación en la web | `wp_jet_cct_inmuebles`<br>`promocion_premium` y meta `inmueble-premium` | Solo públicos de estrato 4, 5 y 6<br>Queda en `wp_jet_cct_historial_del_inmueble` | Marcar o Retirar Premium: `destacados_administrar` |
| Reportes de actividad Premium | Lista las 100 actividades más nuevas y registra otra | `wp_jet_cct_reportes_comerciales` | Tipos: Promoción premium, Visita, Otras actividades y Retoque. Observación de 10 a 3.000 caracteres. Se guarda con valor 0, así que no se cobra | Registrar: `destacados_administrar` |

Reglas de los portales, fijas en el código:

| Cupo | Dura | Se renueva |
| --- | --- | --- |
| Finca Raíz · Asciende tu anuncio | 24 horas | Día 29 |
| Finca Raíz · Gold y Black | 30 días | Día 29 |
| Ciencuadras · Ascendido | 24 horas | Día 4 |
| Ciencuadras · Destacado | 30 días | Día 4 |
| Proppit · Superdestacado | No vence | Cupos a la vez |
| Mercado Libre | Sin regla en el código | Cupos a la vez; el agente no lo llena |

Código: `src/Views/Promotion/HighlightsAdminView.php`, `src/Commercial/CommercialHighlightsAdmin.php`, `CommercialHighlights.php`, `CommercialHighlightPeriod.php`, `CommercialPortalListings.php`, `docs/destacados-agente.md`
## 1.4 Dashboard portales
**Para qué sirve.** Es una puerta al panel de portales, donde se revisa la publicación en Finca Raíz, Ciencuadras, Mercado Libre y Proppit. **Quién la ve.** Subpestaña `dashboard_portales`. No hay datos de la empresa en esta pantalla.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Abrir el panel de portales | Abre ese panel en otra pestaña | Dirección fija en el código | Se entra con el usuario y la contraseña de funcionario; aquí no hay datos | — |

Código: `src/Views/Promotion/HighlightsAdminView.php` (`dashboard`)
## 1.5 Material POP
**Para qué sirve.** Lleva el inventario de souvenirs, merchandising y premios del Club PPH: existencias, entregas con foto y cada movimiento. **Quién la ve.** Subpestaña `material_pop`. Es de toda la empresa.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Unidades disponibles · Productos activos | Suma de existencias<br>Activos y total registrado | `wp_marketing_inventory_products` | `SUM(quantity)` de los productos activos<br>`active = 1` | — |
| Stock bajo · Agotados | Productos en su mínimo<br>Productos sin unidades | Misma tabla | Activo, mínimo mayor que 0, cantidad ≤ mínimo y mayor que 0<br>Activo y cantidad = 0 | — |
| Valor del inventario | Dinero en existencias | Misma tabla | `SUM(quantity × price)` de activos con precio | `pop_ver_costos` |
| Sección Existencias | Tarjeta por producto con estado, mínimo, SKU, origen, precio y puntos | Misma tabla | Filtros Buscar y Estado (activos, stock bajo, agotados, archivados, todos) | Precio: `pop_ver_costos` |
| Agregar o Editar producto | Nombre, categoría, SKU, unidad, cantidad inicial, mínimo, precio, puntos, imagen y descripción | Misma tabla | La categoría sale de Configuración. La casilla del Club PPH deja iguales los dos inventarios | `pop_gestionar` |
| Ajustar existencias | Suma o resta con motivo y fotos | `…_products`, `…_movements`, `…_evidence` | No deja bajar de 0. Motivo de hasta 500 caracteres y hasta 5 fotos | `pop_gestionar` |
| Archivar o Reactivar | Saca o devuelve el producto a la lista | `…_products` y `…_movements` | Pide motivo y confirmación | `pop_anular` |
| Nueva entrega | Quién recibe, productos, fotos y observaciones | `…_deliveries`, `…_delivery_items`, `…_movements` | Si un producto no alcanza, no se descuenta ninguno | `pop_gestionar` |
| Sección Entregas | Fecha, destinatario, productos, origen, fotos y estado | `…_deliveries` | Las 150 más nuevas. Filtros: texto, fechas, producto, origen y estado | — |
| Anular entrega | Devuelve las existencias | Mismas tablas | Pide motivo. Las importadas del Club PPH no se anulan aquí | `pop_anular` |
| Sección Movimientos | Cambio y saldo antes y después | `…_movements` | Los 200 más nuevos. Filtros: texto, fechas, producto, origen y tipo | — |
| Sincronizar PPH | Trae productos y premios entregados | `wp_jet_cct_inventario_pph`, `wp_jet_cct_recompensas_pph` | También se hace sola al abrir la pantalla | `pop_gestionar` |
| Alerta de stock bajo | Correo a los marcados | Notificaciones internas, `pop_stock_bajo` | Sale al cruzar el mínimo o llegar a 0; una vez por producto al día | — |

`…` es `wp_marketing_inventory`. Una API (`public/inventory-api.php`) deja que un formulario externo consulte productos y registre entregas con un token.

Código: `src/Views/Promotion/MaterialPopView.php`, `src/Commercial/Promotion/Pop/*.php`
## 1.6 Redes sociales
**Para qué sirve.** Muestra los resultados de Instagram, Facebook, YouTube y TikTok, y de la publicidad en Meta. **Quién la ve.** Subpestaña `redes_sociales`. Es de las cuentas de la empresa.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Pestañas · Rango y atajos · Comparación | Instagram, Facebook, Publicidad en Meta, YouTube y TikTok<br>Desde, Hasta, 30 días, desde el año pasado y 90 días con datos<br>«% vs anterior» en los indicadores | Último dato de cada red<br>La misma red | Abre en Instagram<br>90 días por defecto hasta el último dato; máximo 731<br>(actual − anterior) × 100 ÷ máximo entre 1 y el anterior; el periodo anterior dura lo mismo | — |
| Instagram y Facebook: Seguidores | Al cierre del rango | `wp_marketing_social_daily_stats` | Último valor mayor que 0 | — |
| Alcance (Instagram) o Visualizaciones (Facebook) · Interacciones y Tasa de interacción · Visitas al perfil, Publicaciones y Clics al sitio web | Cuánta gente lo vio<br>Respuesta del público<br>Totales del rango | Instagram: `wp_marketing_social_posts`; Facebook: cifras diarias | Meta ya no entrega el alcance de Facebook; por eso se usan visualizaciones<br>Me gusta + comentarios + compartidos + guardados; tasa = interacciones × 100 ÷ alcance o visualizaciones<br>Sumas | — |
| Gráficas por periodo | Alcance e interacciones, en dos gráficas | Cifras diarias | Por día hasta 45 días, por semana hasta 550 y por mes en adelante | — |
| Publicaciones destacadas y realizadas · Audiencia | Las 8 con más interacciones y todas por mes, con detalle y enlace<br>Edad, género, ciudades y países | `wp_marketing_social_posts`<br>`wp_marketing_social_audience` | Hasta 1.000<br>Última foto; 10 valores por grupo | — |
| Publicidad: Impresiones, Alcance, Clics y CTR | Resultado de los anuncios | `wp_marketing_social_ads_stats` | CTR = clics × 100 ÷ impresiones. Si el rango no se sincronizó igual, usa el último con actividad y lo dice | — |
| Publicidad: Inversión, CPC y CPM | Lo que costó | Misma tabla | CPC = inversión ÷ clics | `redes_ver_inversion` |
| Campañas y Anuncios | Lista con estado, objetivo y acciones | Misma tabla | Orden por gasto | Gasto: `redes_ver_inversion` |
| YouTube: 8 indicadores | Vistas, vistas con interés, horas, duración promedio, % visto, suscriptores netos, interacciones y videos | `wp_marketing_youtube_daily_stats` | Horas = minutos ÷ 60; promedios ponderados por vistas; netos = ganados − perdidos | — |
| YouTube: formato, descubrimiento y audiencia · YouTube: videos | Fuentes, búsquedas, países, dispositivos y suscripción<br>Los 8 más vistos y todos por mes | `wp_marketing_youtube_breakdowns`<br>`wp_marketing_youtube_videos` | Del rango exacto o del último guardado<br>Vistas del periodo o, si no hay, las públicas | — |
| TikTok | Vistas, me gusta, comentarios, compartidos, interacciones y videos | `wp_marketing_tiktok_videos` | Son acumulados de hoy de los videos publicados en el rango | — |
| Sincronizar este rango | Trae los datos de la red | API de cada red | Una sincronización a la vez | `redes_sincronizar` |
| Conectar, Reconectar o Desconectar | YouTube y TikTok | `wp_marketing_youtube_connections`, `wp_marketing_tiktok_connections` | Desconectar conserva las estadísticas y pide confirmación | `redes_sincronizar` |

Código: `src/Views/Promotion/SocialView.php`, `src/Commercial/Promotion/Social/**`, `bin/social-sync.php`
## 1.7 Campañas y resultados (en prueba)
**Para qué sirve.** Dice qué campañas hay, cuánto costaron según sus facturas y qué clientes y negocios dejaron. **Quién la ve.** Subpestaña `atribucion`, que se marca en Permisos. La pantalla se ve aunque el módulo esté en prueba; lo que está en prueba es anotar la campaña en la tarea y reconocerla en las llamadas.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Pestaña Campañas | Nombre, versión, referencia, vigencia, medios, público, responsable y presupuesto | `wp_scm_mkt_campaigns` | Vale la última fila de cada campaña; las anteriores quedan como historial | — |
| Nueva campaña o Editar | Formulario completo | Misma tabla | Código de 4 a 20 letras y números, único, que después no se cambia. Al editar pide el motivo | `atribucion_gestionar` |
| Pestaña Gasto: tarjetas · Líneas de gasto | Gasto del año, Asignado, Pagado sin usar y Por asignar<br>Mes, soporte, campaña, valor y reparto | `wp_scm_mkt_costs` | Con campaña: asignado = valor × días usados ÷ días contratados (sin días, todo). Sin usar = valor − asignado. Sin campaña, todo queda por asignar<br>Documento y línea no se repiten | — |
| Registrar, Corregir o Anular gasto | Una línea por línea de factura | Misma tabla | Sin soporte no entra. Un gasto no es negativo: para eso está el Ajuste. Corregir anula la anterior con su motivo | `atribucion_gestionar` |
| Pegar varias | Importa filas de una hoja de cálculo | Misma tabla | Hasta 300 filas; entran todas o ninguna y las repetidas se saltan | `atribucion_gestionar` |
| Resultados: filtros | Año, mes, línea, público y campaña | — | Desde 2024 | — |
| Oportunidades, Calificadas, Negocios cerrados y Gasto con soporte | Totales del periodo | Reportes, ruta `reportes/mercadeo/campanas` | Los calcula solo Reportes; el panel no cuenta nada | — |
| Tablas Por campaña, Cómo llegaron, Por medio, Cuántas calificadas terminan en negocio y Mes por mes | Detalle | Reportes | Cuenta para la campaña del primer contacto comprobable. Lo que falta trae su motivo, no cero | — |

Los contactos por campaña se reconocen solos una vez por hora cuando la llamada trae «Ref. CÓDIGO» o un enlace con `utm_campaign`, y se guardan en `wp_scm_mkt_events`. Mira las llamadas de los últimos 7 días.

Código: `src/Views/Promotion/AttributionView.php`, `src/Commercial/Attribution/*.php`, `docs/campanas-y-atribucion.md`
## 1.8 Segmentos (en prueba)
**Para qué sirve.** Guarda reglas para encontrar grupos de personas y dice cuántas las cumplen hoy. Nunca muestra quiénes son ni envía nada. **Quién la ve.** Subpestaña `segmentos`. En prueba solo le sale a la persona elegida, ni siquiera a los administradores.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Lista | Nombre, regla en palabras, versión, fecha, dueño y estado | `wp_scm_segments` | Vale la última versión. Estados: Borrador, Pausado y Archivado | — |
| Ver cuántos son · A quiénes no y por qué | Personas distintas, con documento, por verificar y a cuántas se les puede escribir<br>Motivos y datos que faltan | Reportes, `reportes/mercadeo/red-referidos/segmentos/consulta`<br>Reportes | Se calcula en el momento. Menos de 5 personas no se muestra. Una regla pausada no se consulta<br>Quien no tiene el dato no entra en la cuenta | — |
| Nuevo, Editar y Copiar | Grupos, barrio, ruta, conjunto, negocio, tipo, uso, estrato, área, valor, recencia, historial, medio y finalidad | Catálogo de Reportes | Los grupos se suman; lo demás se cumple a la vez. Reportes revisa la regla antes de guardar | `segmentos_gestionar` |
| Pausar, Reactivar y Archivar | Cambia el estado | `wp_scm_segments` | Lo hace el dueño o un administrador. Pausar y archivar piden motivo | `segmentos_gestionar` |

Código: `src/Views/Promotion/SegmentsView.php`, `src/Commercial/Segments/*.php`, `docs/segmentos.md`
## 1.9 Banco de piezas
**Para qué sirve.** Guarda las artes de marca con su estado, responsables, canales e impacto. **Quién la ve.** Subpestaña `banco_piezas`. Es de toda la empresa.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Total cargadas, Aprobadas, Implementadas y Pendientes · Coherencia visual | Conteos<br>Promedio de cumplimiento de marca | `wp_marketing_brand_assets` | Solo activas. Pendientes = diseñada + en revisión + por ajustar. % implementadas = implementadas ÷ total<br>Promedio de `brand_compliance` sin contar los ceros | — |
| Piezas por canal y por categoría · Mejor resultado | Barras<br>Las 5 con más impacto | Misma tabla | Una pieza puede estar en varios canales<br>Vistas + alcance + clics × 5 + contactos × 50 + referidos × 75 + captaciones × 100 | — |
| Filtros | Texto, categoría, estado, canal, fechas y visibilidad | — | Muestra las 250 más nuevas | — |
| Tarjeta y Ver detalles | Vista previa, indicadores, fechas, responsables y publicaciones | `wp_marketing_brand_assets`, `…_posts`, `wp_marketing_social_posts` | Con publicaciones vinculadas muestra las cifras de Meta; si no, las escritas a mano | — |
| Descargar | Baja el archivo | `storage/branding-assets` por `public/piece-file.php` | Valida sesión y permiso de la pantalla | — |
| Subir o Editar pieza | Formulario completo | `wp_marketing_brand_assets` | Hasta 50 MB o lo que acepte el servidor | `piezas_gestionar` |
| Vincular publicaciones | Une piezas con publicaciones | `wp_marketing_brand_asset_posts` | Una publicación va con una sola pieza; hasta 1.000 | `piezas_gestionar` |
| Archivar o Restaurar | Saca o devuelve la pieza | `wp_marketing_brand_assets` | Pide confirmación | `piezas_archivar` |

Código: `src/Views/Promotion/BrandAssetsView.php`, `src/Commercial/Promotion/Pieces/*.php`
## 1.10 Fichas de funcionarios
**Para qué sirve.** Guarda la imagen de presentación de cada funcionario, que va en el WhatsApp con el que el cliente conoce a su consultor/a. **Quién la ve.** Subpestaña `fichas_funcionarios`. Muestra a todos los funcionarios activos.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Buscador y resumen | Filtra por nombre o correo y dice cuántos tienen ficha | `wp_jet_cct_funcionarios` | Con ficha ÷ activos, como conteo | — |
| Tarjeta | Imagen, nombre y correo | Columna `ficha` | Sin ficha se envía el banner de los correos | — |
| Subir, Reemplazar o Quitar | Cambia la imagen | Columna `ficha` | JPG, PNG o WebP. El archivo anterior no se borra: un mensaje en cola puede necesitarlo | `fichas_gestionar` |

Código: `src/Views/Promotion/StaffCardsView.php`, `src/Commercial/Promotion/StaffCardService.php`
## 1.11 Videos de inmuebles
**Para qué sirve.** Define la portada y el cierre de los videos que crean los consultores/as. Aplica a los videos nuevos. **Quién la ve.** Subpestaña `videos_inmuebles`. Sin el permiso se ve, pero no se cambia.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Marco de la portada | PNG transparente de 1080 × 1920 | Ajustes del panel, `video_inmuebles` | Sin marco usa el logo y las esquinas de la marca | `videos_editar` |
| Colores · Aclarado y altura del texto | Tipo de inmueble, franja y texto de la franja<br>Dos barras | `video_inmuebles` | Color hexadecimal<br>Aclarado de 0 a 95 % (72); altura de 35 a 65 % (50) | `videos_editar` |
| Cierre general y por tipo | Imagen final del video | `video_inmuebles` y los tipos de WordPress | Cada tipo usa el general si no tiene uno propio. Sin imagen sale una tarjeta con el celular comercial | `videos_editar` |
| Guardar | Deja en uso lo que se subió | `video_inmuebles` | Las imágenes se suben al elegirlas, pero solo se usan al guardar | `videos_editar` |

Publicar el video en YouTube se hace desde el estudio del inmueble con `videos_publicar_youtube` (ver 2.8).

Código: `src/Views/Promotion/PromotionSettingsView.php`, `src/Commercial/CommercialPropertyVideoService.php`, `docs/publicar-videos-youtube.md`
## 1.12 Banner y revista
**Para qué sirve.** Cambia la imagen superior de los correos, el enlace de la revista y la imagen de despedida del acta de recibo. **Quién la ve.** Subpestaña `banner_revista`. Sin el permiso se ve, pero no se cambia.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Imagen del banner | Sube la imagen o recibe su dirección | Fila compartida `banner` | JPG, PNG o WebP; dirección `https`. **Al subir el archivo queda en uso de una vez**, sin esperar a Guardar. Vacío no lo borra | `banner_editar` |
| Link de la revista | Edición que se enlaza en los correos | Fila compartida `link_revista` | Dirección `https` o vacío | `banner_editar` |
| Acta de hasta pronto | Imagen para arrendatario y propietario al recibir el inmueble | Fila compartida `acta_hasta_pronto`, que usa el panel inmobiliario | Se conserva al guardar (corregido en la fase 42: antes se borraba). Si quedó vacía, hay que volver a subirla | `banner_editar` |

Código: `src/Views/Promotion/PromotionView.php`, `PromotionSettingsView.php`, `src/Commercial/CommercialSettingsService.php`
# 2. Reportes e informes
Es una pestaña que se marca en Permisos (`reportes_comerciales`). Mis reportes y Mis reportes de avisos son siempre personales; las demás son de todo el equipo. Presupuesto y resultado, Videos en YouTube y Motivos de cierre se marcan aparte.

**Regla común de los reportes comerciales.** Cada uno es una fila de `wp_jet_cct_reportes_comerciales`: sin exportar (`exportado` distinto de Si), en cobro (exportado y sin pagar) o pagado (`fue_pagado = Si`). Los de valor $0 sin exportar no salen: son registro de la actividad.
## 2.1 Mis reportes
**Para qué sirve.** Cada persona ve sus reportes por cobrar, crea su cuenta de cobro y sigue el pago. **Quién la ve.** Subpestaña `mis_reportes`. Solo lo propio, por `id_empleado` exacto, también para administradores.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Píldoras Sin exportar, En cobro, Pagados, Mis cuentas de cobro y Arriendos por cobrar | Conteos y cambio de lista | `wp_jet_cct_reportes_comerciales`, `wp_jet_cct_cuentas_cobro`, contratos | Los conteos no cambian con los filtros. Mis cuentas no lleva número | — |
| Reportes y Total · Filtros | Cantidad y suma de la lista<br>Consecutivo, tipo, tarea, inmueble, desde y hasta | Reportes comerciales | `SUM(valor)` de lo filtrado<br>Los de texto buscan que contenga | — |
| Aviso de plazo | Hasta cuándo enviar la cuenta | Fecha del reporte | El límite es el sábado de esa semana (fijo). Después sale «Fuera de plazo»: se puede cobrar, pero queda marcada | — |
| Tabla | Consecutivo, fecha, tipo, tarea, inmueble, valor y observación | Reportes comerciales | Si el reporte no trae inmueble, muestra el de su tarea y lo dice | Abrir la tarea: `ver_ticket`; la ficha: pestaña Inmuebles |
| Crear cuenta de cobro | Une los reportes marcados, los pasa a En cobro y baja PDF y Excel | `wp_jet_cct_cuentas_cobro` | Número `CCO-000000`. Solo propios, sin exportar ni pagar; un reporte no queda en dos cuentas. Total = suma. Avisa a los marcados | — |
| Mis cuentas de cobro | Número, fecha, periodo, reportes, total y estado; Ver, PDF y Excel | `wp_jet_cct_cuentas_cobro` | Solo las `CCO-` que no son `CCO-AV-` | — |
| Arriendos por cobrar | Primeros arriendos que captó, con botón Cobrar | Ver 2.6 | 2 % de canon + administración | — |

Código: `public/assets/js/commercial-reports.js`, `src/Commercial/Reports/CommercialReportsService.php`, `CommercialBillingDocument.php`, `CommercialBillingNotifier.php`, `src/Http/Controller/CommercialReportsApiController.php`
## 2.2 Consolidado de reportes
**Para qué sirve.** Reúne los reportes de todo el equipo para revisarlos, corregir valores y pagarlos. **Quién la ve.** Subpestaña `reportes_consolidado`.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Píldoras Sin exportar, Pendientes de pago y Pagados | Conteos del equipo | `wp_jet_cct_reportes_comerciales` | Misma regla de estados | — |
| Reportes y Total · Filtros | Suma de lo filtrado, de todas las páginas<br>Los de Mis reportes y Funcionario | Misma tabla | `SUM(valor)`; la tabla muestra 40 por página<br>El funcionario es exacto | — |
| Valor editable | Corrige el valor en la tabla | Misma tabla | Solo si está sin exportar | `reportes_editar_valor` |
| Marcar como pagados | Paga los marcados | Misma tabla y `wp_jet_cct_cuentas_cobro` | Deben estar exportados y sin pagar. La cuenta de cobro queda pagada cuando están pagados todos sus reportes | `reportes_pagar` |
| Marcar todos pagados | Paga todos los que cumplen los filtros, no solo la página | Las mismas tablas | Pide confirmación; no se puede deshacer. También cierra las cuentas de cobro completas | `reportes_pagar` |
| Crear reporte manual | Funcionario, tipo, fecha, tarea, inmueble, valor y qué se hizo | Misma tabla e historial del inmueble | Valor de $1 a $1.000.000; fecha no futura; en Visita, Llaves y Aviso pide el inmueble; mínimo 15 caracteres y no solo «Realizado». Sugiere un trayecto, ida y vuelta y las zonas lejanas | `reportes_crear_manual` |

Código: los de 2.1 y `src/Commercial/Reports/CommercialManualReport.php`
## 2.3 Cuentas de cobro
**Para qué sirve.** Muestra las cuentas que crearon los funcionarios, para revisarlas y pagarlas completas. **Quién la ve.** Subpestaña `cuentas_cobro`. Son de todo el equipo.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Pendiente de pago y Pagado | Dinero de todas las cuentas | `wp_jet_cct_cuentas_cobro` | Suma de `total_general`. No cambia con los filtros | — |
| Filtros | Número, funcionario, desde, hasta y estado | — | Por fecha de creación | — |
| Tabla | Número, fecha, funcionario, periodo, reportes, total y estado | Cuentas y `wp_jet_cct_funcionarios` | «Fuera de plazo» si se creó después del sábado del reporte más viejo | — |
| Ver, PDF y Excel · Marcar cuentas como pagadas | Detalle y archivos, con Descargar o Compartir<br>Paga la cuenta y todos sus reportes | Cuenta y sus reportes<br>Las dos tablas | Se arman al pedirlos<br>Una cuenta de otro panel se ignora | Marcar cuentas como pagadas: `reportes_pagar` |

Código: los de 2.1
## 2.4 Mis reportes de avisos
**Para qué sirve.** Quien cobra por aviso ve sus retoques por cobrar y crea su cuenta. **Quién la ve.** Subpestaña `mis_reportes_avisos`. Solo lo propio.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Píldoras y resumen | Sin exportar, En cobro, Pagados y Mis cuentas; cantidad y total | `wp_jet_cct_reportes_avisos` | Aquí los conteos sí cambian con los filtros | — |
| Filtros | Inmueble, desde y hasta | — | Código exacto | — |
| Tabla y Ver aviso | Consecutivo, fecha, tarea, inmueble, valor, observación y la foto del aviso | `wp_jet_cct_reportes_avisos`, `wp_jet_cct_retoques` | Muestra también el enlace público y el mapa | — |
| Crear cuenta de cobro | Como en Mis reportes | `wp_jet_cct_cuentas_cobro` | Número `CCO-AV-000000`. No marca fuera de plazo | — |

Solo generan reporte los retoques con aviso pegado de las personas marcadas en Configuración › Inmuebles › Avisos en fachada.

Código: `src/Commercial/Reports/CommercialSignReportsService.php`, `public/assets/js/commercial-reports.js`
## 2.5 Reportes de avisos
**Para qué sirve.** Reúne los retoques por pagar de todo el equipo y sus cuentas. **Quién la ve.** Subpestaña `reportes_avisos`.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Píldoras | Sin exportar, Pendientes de pago, Pagados y Cuentas de cobro | `wp_jet_cct_reportes_avisos` | 40 por página | — |
| Filtros | Funcionario, inmueble, desde y hasta | — | Exactos | — |
| Exportar y marcar pagados | Paga los marcados y baja un Excel | Reportes de avisos | Pide el nombre de quien autoriza (120 caracteres). Si con eso se paga toda una cuenta, la cuenta queda pagada | `avisos_pagar` |
| Eliminar | Borra reportes sin pagar | Reportes de avisos | Pide motivo y confirmación; deja constancia en el historial del inmueble | `avisos_eliminar` |
| Cuentas de cobro | Igual que 2.3, solo `CCO-AV-` | `wp_jet_cct_cuentas_cobro` | Pagar una cuenta paga sus reportes | `avisos_pagar` |

Código: los de 2.4
## 2.6 Comisiones de arriendo
**Para qué sirve.** Controla la comisión de quien captó un inmueble cuando se arrienda por primera vez. **Quién la ve.** Subpestaña `comisiones_arriendo`, de todo el equipo. Cada persona ve y cobra las suyas en Mis reportes.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Píldoras Por cobrar, Cobrados y Ya pagados | Estado de cada arriendo | `wp_jet_cct_contratos_arrendamiento`, `wp_jet_cct_inmuebles`, `wp_jet_cct_reportes_comerciales` | Primer contrato = no hay otro anterior del inmueble que no sea desistido. Solo entregados desde el 2 de diciembre de 2026, más uno anterior autorizado en el código | — |
| Arriendos y Total | Cantidad y suma | Lo mismo | Comisión = redondeo de (canon + administración) × 2 ÷ 100. Sin canon en el contrato usa el precio publicado | — |
| Filtros · Tabla | Inmueble y captador<br>Inmueble, contrato, entrega, captador, tarea, canon, comisión y reporte | Lo mismo | El captador es el consultor/a actual del inmueble (`id_funcionario`) | — |
| Marcar inmuebles ya pagados o Ya pagado · Quitar marca | Evita cobrar dos veces<br>Vuelve a ofrecerlo | Ajustes del panel, `comisiones_arriendo_pagadas` | Recibe varios códigos y una nota de hasta 300 caracteres<br>Pide confirmación | `reportes_pagar` |
| Cobrar (en Mis reportes) | Crea el reporte con el valor del sistema | `wp_jet_cct_reportes_comerciales` | Tipo Captacion, con su `id_contrato`. Un cobro a la vez | — |

Código: `src/Commercial/Reports/CommercialRentCommissionService.php`
## 2.7 Presupuesto y resultado
**Para qué sirve.** Muestra metas y ejecución de toda la empresa o de una persona, con las mismas cifras de Reportes gerenciales. **Quién la ve.** Subpestaña `presupuesto_resultado`, que se marca en Permisos (gerencia). Cada persona ve lo suyo en su menú, en Mis ejecuciones y presupuestos.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Filtros Año, Mes de corte y Funcionario | Qué se consulta | Reportes, `presupuestos/list` | Desde 2020 hasta 4 años adelante; los años futuros solo traen metas | — |
| Actualizar | Vuelve a preguntar a Reportes | — | Sin esto, las cifras se guardan 10 minutos | — |
| Actividades con meta y Cumplidas en el mes | Conteos | Reportes | Cumplida = 100 % o más | — |
| Cumplimiento del mes, Acumulado y Avance del año | Promedios | Reportes | Promedio simple de los % de cada actividad; cada una cuenta hasta 200 %. Año = lo ejecutado hasta el corte ÷ la meta de los 12 meses | — |
| Pestaña Resumen del mes | Tarjeta por actividad y cumplimiento de tareas, inmuebles, avisos nuevos y retoques | Reportes: `ejecucion/mensual`, `ejecucion/funcionario-mensual`, `ejecucion/snapshot-mes` e `historial` | % = ejecutado × 100 ÷ meta. La oferta es un inventario: no se suma, se toma la del cierre del mes | — |
| Pestaña Ejecución anual · Pestaña Ejecución mensual | Acumulado y año, por actividad<br>Mes a mes | Lo mismo | Suma de enero al mes de corte. Es la que abre primero<br>Verde desde 100 %, amarillo desde 80 % y rojo por debajo | — |
| Pestaña Presupuesto | Metas de cada mes | `presupuestos/list` | Solo metas mayores que 0 de las cuatro áreas comerciales | — |
| Pestaña Comparativa anual | El acumulado contra 1, 2 o 3 años anteriores | Lo mismo por año | Hasta el mismo mes de corte | — |
| Pendientes por entregar | Estudios aprobados sin contrato entregado, con días y valor | `reportes/estudios-aseguradoras` | Del más viejo al más nuevo | — |
| Filtro de área y buscador | Arrendamientos, Ventas, Captación y Promoción | — | Una actividad con meta en dos áreas se separa solo si el detalle cuadra; si no, lo dice | — |
| Ver detalles | Registros y desglose por tipo, barrio, medio y otros | `ejecucion/mensual` con detalle | Si los registros no cuadran con lo ejecutado, ese mes no se muestra. No trae teléfonos | — |

Código: `src/Commercial/Profile/CommercialBudgetReport.php`, `BudgetReportCache.php`, `public/assets/js/commercial-budget-views.js`
## 2.8 Videos en YouTube
**Para qué sirve.** Cuenta los videos que el panel publicó en el canal, por día y por persona. **Quién la ve.** Subpestaña `videos_youtube`, que se marca en Permisos. De todo el equipo.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Videos publicados, Días con videos y Funcionarios que publicaron | Conteos | `wp_scm_youtube_publicaciones` | Una fila por video; un reintento no se cuenta dos veces | — |
| Filtros | Desde, hasta y funcionario | — | Por defecto, el mes en curso | — |
| Por día · Por funcionario · Videos | Cuántos y quién; % del total<br>Fecha, inmueble, título, funcionario, origen y enlace | Misma tabla | % = suyos × 100 ÷ total<br>Los subidos directamente en YouTube Studio no aparecen | — |

Código: `src/Commercial/Promotion/Social/Sync/YouTubePublicationLog.php`, `public/assets/js/commercial-reports.js`
## 2.9 Motivos de cierre y desistimiento
**Para qué sirve.** Dice por qué se cierran, se desisten y se postergan los negocios, y por qué se rechazan los estudios. **Quién la ve.** Subpestaña `motivos_cierre`, que se marca en Permisos. De todo el equipo.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Filtros | Desde, hasta, negocio, resultado y funcionario | — | Por defecto, desde el 1 de enero | — |
| Tareas cerradas · Desistidas · Cerradas sin motivo | Cierres del rango<br>Cuántas y su %<br>Cuántas no lo dicen | `wp_jet_cct_tickets`<br>`motivo_cierre` | Por `fecha_cierre`; las viejas sin ese dato, por su última actividad<br>Desistidas × 100 ÷ cerradas<br>Cerradas − con motivo | — |
| Postergadas hoy | Las que siguen postergadas | `motivo_postergacion` | No depende de las fechas | — |
| ¿Qué pasó con los clientes de arriendo y de venta? | Resultados, % y lista Por confirmar | `wp_scm_task_closures` | Los que siguen en otra tarea se cuentan aparte. Desde Por confirmar se abre la tarea | — |
| ¿Por qué desisten?, Demás cierres y Postergadas | Por categoría y por motivo, con % y negocio | `wp_jet_cct_tickets` y categorías de Configuración | % sobre las que sí tienen motivo | — |
| Por resultado · Por funcionario | Con y sin motivo; cerradas, desistidas y motivo que más se repite | Misma tabla | — | — |
| Estudios rechazados y desistidos | Motivos y % | `wp_jet_cct_estudios_aseguradoras` | Por la última modificación en el rango | — |

Código: `src/Commercial/Reports/CommercialReasonsReport.php`, `docs/motivos-cierre-y-desistimiento.md`
## 2.10 Botón Reportes gerenciales
**Para qué sirve.** Abre el tablero de Reportes gerenciales en otra pestaña, con la persona ya identificada. **Quién la ve.** Quien tenga el permiso; sale al final del menú Reportes e informes.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Reportes gerenciales | Firma quién entra y lo lleva al informe del año en curso | `id_empleado` de la sesión | La firma dura 10 minutos y se hace al hacer clic. Reportes decide qué ve cada cargo. Sin la clave compartida, el enlace va sin firma | `reportes_gerenciales` |

Código: `public/reportes-gerenciales.php`, `src/Support/ReportesGerencialesLink.php`
# 3. Notificaciones
## 3.1 Enviar notificaciones
**Para qué sirve.** Envía WhatsApp, correo o SMS a personas elegidas y muestra en qué quedó cada mensaje. **Quién la ve.** Subpestaña `enviar_notificaciones`. Con «solo lo suyo», una persona ve sus contactos (los que creó o tiene en sus inmuebles y contratos), sus envíos y su informe.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Categorías | Propietarios y arrendatarios activos y no activos, Copropiedades y Club PPH, con su total | `wp_jet_cct_propietarios`, `…arrendatarios`, `…copropiedades`, `…club_pph` | Activo = contrato Entregado. No activo = contrato Recibido y ninguno Entregado | — |
| Buscador y filtros · Selección | Nombre, documento, correo o celular; estado del contrato, inmueble y contrato<br>Uno, la página o todos los resultados | Las mismas y contratos | — | — |
| Ventana de envío | Canales, plantilla, asunto, archivo, mensaje, firma y vista previa | Funcionario de la sesión | Mensaje de hasta 700 caracteres; SMS de 160 con el prefijo de la empresa. Hace falta nombre, cargo y celular propios | `enviar_notificacion` |
| «Es un aviso que la persona espera» | Deja pasar por correo y SMS a quien pidió no recibir publicidad | `wp_scm_contact_restrictions` | Por WhatsApp no: la plantilla es de Marketing | `enviar_notificacion` |
| Quién se salta | Bajas, bloqueos y permisos en «no» | Restricciones y columnas `permite_*` | Un número equivocado o una persona fallecida no recibe nada | — |
| Resultado | Encolados, sin datos válidos, por preferencias y con error | `skc_notification_queue` | Cuenta mensajes por canal | — |
| Cola de notificaciones | Estado de cada mensaje y su contenido | `skc_notification_queue` | 20 por página; filtro por estado | — |
| Eliminar notificación | La retira de la cola y conserva la auditoría | Misma tabla | Si estaba pendiente, se cancela | Acceso total |
| Informe por funcionario | Una fila por autor con cantidades por canal y estado; Descargar CSV | Misma tabla | Filtros por fecha e ID; incluye eliminados | — |
| Editar datos del actor | Corrige a la persona y los registros elegidos, comparando antes y después | Tabla del actor y relacionadas | Nada se guarda hasta confirmar la comparación | `editar_actor` |
| Gestionar contacto (en prueba) | Registra una baja, una pausa o una autorización | Ver 3.4 | — | `contacto_gestionar` |

Esta pantalla **no** pide autorización con prueba, ni consulta excluidos, ni espera el horario de los envíos masivos: el mensaje queda listo para salir de una vez.

Código: `src/Views/CommercialNotificationsView.php`, `src/Commercial/CommercialNotificationsService.php`, `CommercialActorEditor.php`, `public/assets/js/commercial-notifications.js`
## 3.2 Envíos masivos
**Para qué sirve.** Envía a listas completas por correo, SMS o WhatsApp, por lotes, y suma el informe de cada campaña. **Quién la ve.** Subpestaña `campanas`. Es de toda la empresa: un envío llega a la lista completa, no solo a los contactos propios.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Campañas · Mensajes enviados y En cola · Correos abiertos | Cuántas hay, sus envíos y los que no tienen campaña<br>Totales<br>% de aperturas | `wp_jet_cct_campaign_config` y la cola<br>`skc_notification_queue`<br>`wp_jet_cct_email_tracking` | Agrupa por `utm_campaign`<br>Enviados = `sent`; en cola = pendientes, en proceso y en pausa<br>Correos con al menos una apertura × 100 ÷ correos con seguimiento | — |
| Tabla Campañas y Ver campaña | Suma de envíos, visitas al sitio e inmuebles vistos | Cola, aperturas y `wp_scm_tracker_*` | Las visitas salen de la Analítica web, sin robots ni internas | — |
| Tabla Envíos y Ver informe | Estado, enviados, fallidos, en cola, abiertos, por lista y últimos 25 fallidos | Lo mismo | Terminada = activa y sin nada en cola | — |
| Nuevo envío · 1 A quién | Campaña, canal, tipo de mensaje y listas con filtro | 16 listas de la base | Tipos: Informativa, Promocional, Marketing, Notificación y Revista Esencia. Por WhatsApp siempre cuenta como Marketing | `campanas_enviar` |
| Nuevo envío · 2 Qué mensaje | Plantilla, asunto y mensaje con variables | `wp_jet_cct_plantillas` | Asunto de 200; correo de 5.000; WhatsApp de 700; SMS de 160 con prefijo | `campanas_enviar` |
| Nuevo envío · 3 Cuándo | Lotes, minutos y máximo por día | — | 200 cada 15 minutos y 1.000 al día. Límites: 1 a 1.000, 1 a 1.440 y 1 a 20.000 | `campanas_enviar` |
| Vista previa | Cuántos reciben, cuántos se saltan y por qué, y desde y hasta cuándo saldría | Listas, cola y restricciones | Una persona, un correo o un celular recibe una sola vez cada envío por canal | `campanas_enviar` |
| Enviarme una prueba | Correo de prueba a quien prepara el envío | Su correo | Solo por correo | `campanas_enviar` |
| Programar envío | Encola los mensajes | `skc_notification_queue` | Pide confirmación. Un lugar de espera a la vez por envío | `campanas_enviar` |
| Pausar, Reanudar, Reintentar fallidos, Cancelar, Excluir, Asignar y Renombrar | Control del envío | Cola, `…campaign_config`, `…campaign_exclusions` | Al reanudar o reintentar se vuelven a revisar bajas y permisos | `campanas_enviar` |
| Eliminar | Borra el envío y su historial | Las mismas | Solo si no queda nada por salir | `campanas_enviar` y `campanas_eliminar` |

**Horario (siempre, para todos los envíos masivos).** Lunes a viernes de 7:00 a 19:00 y sábados de 8:00 a 15:00; nunca domingos ni festivos. Va fijo en el código por la Ley 2300 de 2023. Cada cinco minutos se corre lo que haya quedado fuera.

**Revisión antes de enviar (en prueba).** Aplica a los envíos de publicidad de la persona en prueba o, activa, a todos. Los de tipo Notificación no pasan por aquí.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Autorización comprobada | Salta a quien no la tiene | `wp_scm_contact_permissions` | Debe valer para ese celular o correo, ese medio y ese tipo de mensaje, con una prueba que gerencia acepta. Los `permite_*` no prueban nada | — |
| Registro de Números Excluidos | Baja los que faltan por consultar y recibe los que aparecieron | `wp_scm_rne_checks` | Lo consulta una persona en la CRC, hasta 10.000. El libre vale 30 días; el excluido, hasta otra consulta. Un resultado con datos de otro grupo no se guarda | `campanas_enviar` |
| Límites | Salta a quien ya recibió mucho | Cola de los últimos meses | Hasta 2 campañas en 30 días, 15 días entre una y otra, no la misma por otro medio en 7 días, ni si dos mensajes fallaron en 90 días | — |
| Vigencia de la lista | Obliga a recalcular | Firma de lo calculado | Vale 24 horas y solo para ese mismo mensaje y persona | — |
| Barrido de la cola | Cancela lo que ya no debe salir | Cola | Cada cinco minutos, al reanudar y al reintentar | — |

Código: `src/Views/Campaigns/CampaignsView.php`, `src/Commercial/Campaigns/*.php`, `src/Commercial/Contact/{SendingGate,ExcludedNumbers,ContactPolicy}.php`, `src/Http/Controller/CampaignApiController.php`, `docs/revision-antes-de-enviar.md`
## 3.3 Plantillas de correo
**Para qué sirve.** Guarda los correos diseñados que usan los envíos masivos. **Quién la ve.** Subpestaña `plantillas_correo`.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Lista | Nombre, asunto, fecha y tamaño; Ver abre la vista previa | `wp_jet_cct_plantillas`, tipo email | Se pueden ver también las archivadas | — |
| Nueva o Editar | Nombre, asunto y HTML con vista previa | Misma tabla | Nombre único de 150, asunto de 200 y HTML de 300 KB. Se quitan scripts y formularios | `plantillas_editar` |
| Duplicar, Archivar o Reactivar | Copia o retira | Misma tabla | Nada se borra; archivar pide confirmación | `plantillas_editar` |

Las plantillas de WhatsApp se crean en Meta y su nombre va en el código.

Código: `src/Views/Campaigns/EmailTemplatesView.php`, `src/Commercial/Campaigns/CampaignTemplates.php`
## 3.4 Bajas y pausas (registrar está en prueba)
**Para qué sirve.** Dice quién no quiere publicidad, quién la autorizó con prueba y quién pidió algo sobre sus datos. Vale en todas las listas. **Quién la ve.** Subpestaña `bajas`, que se marca en Permisos. Es de toda la empresa. Lo registrado se respeta aunque el módulo esté apagado.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Píldoras · Filtros | No reciben publicidad, Por revisar, Autorizaron, Solicitudes de datos y Quitadas<br>Nombre, celular, correo o documento, y qué pasó | `wp_scm_contact_restrictions`, `…_permissions`, `wp_scm_data_requests` | Por revisar = pausas cumplidas y datos en duda; siguen frenando<br>25 por página | — |
| Registrar | Busca a la persona en 9 listas y guarda qué pasó, cómo se supo y el detalle | Propietarios, arrendatarios, codeudores, copropiedades, clientes, contactos, suscriptores, Club PPH y llamadas | Quien registra marca cuáles registros son de ella; el sistema no une por parecido. Cancela lo que estaba por salir | `contacto_gestionar` |
| Motivos de publicidad · Motivos con fecha · Motivos que frenan todo · Número o correo equivocado | No quiere publicidad y Retira su autorización<br>No por ahora y No responde<br>Pide eliminar sus datos, Falleció, Restricción especial y Dato en duda<br>Frena solo ese dato | — | Frenan toda la publicidad o solo algunos medios o mensajes<br>Frenan la publicidad; al cumplirse la fecha pasan a Por revisar<br>También frenan los avisos de servicio de Notificaciones<br>Ningún módulo del panel le escribe a ese dato, ni a quien falleció | `contacto_gestionar` |
| Autorizó publicidad · Quiere o no quiere la revista | Guarda la autorización o la negativa | `wp_scm_contact_permissions` | Pide medio, tipo de mensaje, prueba, día y dónde quedó. La revista es aparte de las ofertas | `contacto_gestionar` |
| Quitar · Anular autorización | Levanta una restricción<br>Deja de valer | Mismas tablas<br>`wp_scm_contact_permissions` | Si la persona dijo que no, pide la prueba de su nueva autorización<br>Pide motivo; queda en el historial | `contacto_gestionar` |

En las tres tablas solo se agregan filas.

Código: `src/Views/ContactRestrictionsView.php`, `src/Commercial/Contact/{ContactBoard,ContactRestrictions,ContactPermissions,MagazinePreference}.php`, `public/assets/js/commercial-contact.js`, `docs/bajas-y-pausas.md`
## 3.5 Solicitudes de datos personales (registrar está en prueba)
**Para qué sirve.** Lleva las peticiones de eliminar, corregir o conocer datos, con radicado y plazo. Está en la píldora Solicitudes de datos. **Quién la ve.** Los mismos de Bajas y pausas.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Tabla · Plazos | Radicado, persona, qué pidió, fecha límite y estado<br>Fecha límite | `wp_scm_data_requests`<br>Ley 1581 de 2012 | Radicado `DP-año-número`. En plazo, Por vencer (3 días hábiles o menos), Vencida o Respondida<br>Consulta: 10 días hábiles y 5 de prórroga. Corregir o eliminar: 15 y 8. El sábado cuenta como hábil | — |
| Prórroga | Una sola vez y antes de vencer | Misma tabla | Pide motivo y confirmar que ya se le informó | `contacto_gestionar` |
| Responder | Decisión, respuesta, medio y prueba | Misma tabla | Cierra el radicado. El panel no borra datos ni le escribe a la persona | `contacto_gestionar` |
| Correos | Al abrir y un recordatorio diario | Responsable de datos y marcados en `datos_solicitud` | No llevan los datos de quien pidió. En prueba, solo a esa persona | — |

Código: `src/Commercial/Contact/DataRequests.php`, `src/Views/ContactRestrictionsView.php`
# 4. Club PPH
Pestaña `club_pph`. Con «solo lo suyo» (y siempre en Mis Club PPH) cada persona ve sus aliados por `id_empleado` exacto. Conjuntos por ubicar y Piloto se marcan aparte.
## 4.1 Registrar aliado
**Para qué sirve.** Inscribe a un portero, conserje u otra persona que refiere inmuebles y clientes. **Quién la ve.** Subpestaña `registrar` y la acción `pph_registrar`.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Aliados a tu cargo | Conteo propio | `wp_jet_cct_club_pph` | Por `id_empleado` | `pph_registrar` |
| Datos personales · Contacto y propiedad horizontal | Nombre, cargo, sexo, cumpleaños, documento, barrio y municipio<br>País, teléfono, correo, propiedad y su barrio | Misma tabla y listas del sistema | El documento es opcional<br>Teléfono de 7 a 15 números y sin repetir. A Familiar, Amistad y Funcionario no se les pide la propiedad | `pph_registrar` |
| Vinculación | Consultor/a, si lo refirió otro aliado y si quiere el fondo | Misma tabla | Otro consultor/a solo lo elige quien ve todo el equipo. El que refiere debe estar activo | `pph_registrar` |
| Registrar aliado | Crea la ficha y avisa | `wp_jet_cct_club_pph`, `wp_jet_cct_historial_puntos_pph` | Tarjeta = la mayor + 1. Nace Bronce, activo y sin tarjeta física. Puntos a quien refirió = puntos por referido × multiplicador de su membresía, hacia arriba | `pph_registrar` |

Código: `src/Views/CommercialClubPphView.php` (`registerPage`), `src/Commercial/Pph/ClubPphService.php`
## 4.2 Aliados
**Para qué sirve.** Lista los aliados, con sus puntos y lo que le falta a su ficha. **Quién la ve.** Subpestaña `aliados`; se limita a lo propio según el alcance.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Píldoras · Aliados y puntos acumulados | Activos, Inactivos, Sin tarjeta, Interesados en el fondo, En el fondo e Información incompleta<br>Totales de la lista | `wp_jet_cct_club_pph` | Cuentan con los demás filtros<br>`SUM(total_puntos)` | — |
| Filtros | Texto, cargo, mes de cumpleaños, consultor/a y fechas | — | Consultor/a solo con todo el equipo | — |
| Le falta (en prueba) | Filtra por un dato que falta | `resources/club-pph/ficha.json` | Indispensables: nombre, cargo, teléfono, propiedad y su barrio. También cuentan sexo, cumpleaños, barrio y municipio. Correo, documento y tarjeta física no | — |
| Tabla | Tarjeta, aliado, contacto, propiedad, consultor/a, membresía y puntos | Misma tabla | 25 por página. El teléfono abre WhatsApp | — |
| Editar | Cambia la ficha, si está activo, la tarjeta, el fondo y observaciones | Misma tabla | Los suyos, o todos con todo el equipo | `pph_editar` |
| Agregar al fondo | Lo pasa a «En el fondo» | Misma tabla | Guarda la fecha de ingreso | `pph_editar` |

Apagado el módulo, «Información incompleta» es una marca vieja que no mira ningún dato.

Código: `src/Commercial/Pph/ClubPphService.php`, `AllyFile.php`, `public/assets/js/commercial-pph.js`
## 4.3 Historial de puntos, Premios otorgados y Fondo PPH
**Para qué sirve.** Tres consultas: cómo ganó puntos cada aliado, qué premios reclamó y qué se aportó al fondo. **Quién la ve.** Subpestañas `historial`, `premios` y `fondo`; se limitan a los aliados propios según el alcance.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Historial: píldoras y tabla · Historial: filtros | Cliente, Inmueble, Referido y Aviso; fecha, puntos, inmueble y tarea<br>Texto, efectivo, inmueble, tarea, consultor/a y fechas | `wp_jet_cct_historial_puntos_pph` | Marca si fue efectivo | Abrir la tarea: `ver_ticket` |
| Premios | Fecha, aliado, premio, cantidad y puntos | `wp_jet_cct_recompensas_pph` | — | — |
| Fondo: píldoras y tabla | Aliado y Fundador; cantidad y cuenta de cobro | `wp_jet_cct_fondo_pph` | La cuenta es un PDF firmado que guarda WordPress | — |
| Totales · Acumulado en el fondo | Movimientos y suma<br>Saldo | Cada tabla<br>`fondo_pph` de `wp_jet_cct_puntos_pph` | `SUM(cantidad)`; en premios `SUM(puntos)`<br>Solo con todo el equipo | — |

Son de consulta: aquí no se entregan premios ni se registran aportes.

Código: `src/Commercial/Pph/ClubPphRecordsService.php`
## 4.4 Conjuntos por ubicar (en prueba)
**Para qué sirve.** Una persona dice en qué barrio queda un conjunto que los aliados escribieron distinto. No cambia ninguna ficha. **Quién la ve.** Subpestaña `conjuntos`, con todo el equipo y el módulo Ficha del Club PPH.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Conteos | Por ubicar, ubicados y conjuntos en total | `wp_jet_cct_club_pph`, `wp_scm_pph_buildings` | Agrupa por nombre sin tildes ni mayúsculas | — |
| Tabla por ubicar | Conjunto, aliados, barrio en las fichas y por qué revisarlo | Lo mismo y `wp_jet_cct_barrios` | Sale si lleva el nombre de otro barrio, tiene varios barrios o uno fuera del directorio | — |
| Ubicar | Barrio, cómo se comprobó y motivo | `wp_scm_pph_buildings` | Hasta 100 a la vez. Vale para todo el equipo y para Reportes | `pph_conjuntos` |
| Quitar | Devuelve el conjunto a por ubicar | Misma tabla | Es otra fila; pide motivo | `pph_conjuntos` |

Código: `src/Commercial/Pph/AllyBuildings.php`
## 4.5 Piloto de revisión (en prueba)
**Para qué sirve.** Lista fija de fichas de tres sectores para confirmarlas una por una. **Quién la ve.** Subpestaña `piloto` y el módulo Piloto. Sin todo el equipo, solo los aliados propios.

| Componente | Qué muestra o hace | De dónde salen los datos | Cómo se calcula o qué regla aplica | Permiso |
| --- | --- | --- | --- | --- |
| Guardar la lista | Congela las fichas incompletas de Parque Heredia, Manga y Castillogrande | `wp_scm_pph_cohort` | Altas hasta el 26 de diciembre de 2026. Una sola vez; gerencia habla de 221. Si ya se guardó: Sin comprobar | `pph_revisar` y todo el equipo |
| Fecha de inicio | Desde cuándo cuentan los 30 días | `wp_scm_pph_pilot_log` | Se cambia solo mientras no haya revisiones | `pph_revisar` y todo el equipo |
| Píldoras y filtros | Por revisar, Falta algo, No se pudo contactar, Toca volver a revisar, Resueltas y Todas; texto y grupo | Las tres tablas | Vale la última revisión | — |
| Tabla | Aliado, propiedad, qué falta hoy, última revisión y revista Esencia | Lo mismo y bajas | Avisa «No contactar» si tiene una restricción total | — |
| Revisar | Resultado, dato por dato, dónde trabaja, por dónde se le encuentra y nota | `wp_scm_pph_reviews` | Resultados: al día, falta algo, no se contactó, repetida o ya no está. Propone volver en 180 o 7 días. Abrir la ventana no cuenta | `pph_revisar`; corregir: también `pph_editar` |
| Horas dedicadas | Cada quien anota las suyas y otra persona las confirma | `wp_scm_pph_pilot_log` | De 0 a 12 por día | `pph_revisar`; confirmar: todo el equipo |
| Contacto | Abre Gestionar contacto | Ver 3.4 | — | `contacto_gestionar` |

Los indicadores del piloto los cuenta solo Reportes.

Código: `src/Views/CommercialClubPphPilotView.php`, `src/Commercial/Pph/AllyPilot.php`, `docs/club-pph.md`
# 5. Configuración
Se abre desde el menú **Configuración** del encabezado, solo para cargos con acceso total. Cada entrada abre un popup con pestañas. Se guarda pestaña por pestaña y avisa si hay cambios sin guardar. Medios y Ubicaciones guardan cada acción al confirmarla. Contratos de mandato solo enlaza al editor. Todas piden **Acceso total**, así que esa columna no se repite.

Código común: `src/Views/CommercialDashboardView.php` (`#commercial-config-menu`), `public/assets/js/commercial-settings.js`, `src/Commercial/CommercialSettingsService.php`
## 5.1 Permisos del panel
**Para qué sirve.** Dice qué ve y qué hace cada cargo.

| Componente | Qué se cambia | Límites y reglas | Dónde se guarda |
| --- | --- | --- | --- |
| Cargo a configurar | Elige el cargo; muestra cuántas personas activas tiene | Solo salen cargos con personas activas | — |
| Acceso total administrativo | Ve todo el panel y administra la configuración | Debe quedar al menos un cargo | `commercial_admin_cargos` |
| Acceso a pestañas | Pestañas y subpestañas, en el orden del menú | Un cargo sin configurar no recibe Promoción, Reportes, Encuestas de calidad, Captaciones por revisar ni Búsquedas por calificar, ni las subpestañas que hay que marcar | `commercial_permissions` |
| Alcance | Solo lo suyo o todo el equipo, en 19 pestañas | Por defecto, solo lo suyo | `commercial_permissions` |
| Acciones | Acciones en 13 grupos | Las sensibles no vienen marcadas. «Eliminar notificaciones» va con el acceso total | `commercial_permissions` |
| Llenar el reporte comercial al cerrar eventos | Qué cargos lo llenan | Es una obligación, no un permiso; la comparte el panel inmobiliario | Fila compartida `calendario_reportes_comerciales_cargos` |
| Cargos en filtros y traslados | Qué cargos salen en filtros, traslados y responsables | Al menos uno | `commercial_employee_cargos` |
| Aviso | Advierte si el cargo ve listas de tareas pero no puede abrirlas | Falta «Ver detalle de la tarea» | — |

Todas las tareas no se marca: sale sola a quien ve todo el equipo en Abiertas, Postergadas y Cerradas.

Código: `src/Commercial/CommercialAccessPolicy.php`, `CommercialDashboardView::renderPermissions`
## 5.2 Actividades comerciales
| Pestaña | Qué se cambia | Límites y reglas | Dónde se guarda |
| --- | --- | --- | --- |
| Calendario: categorías | Panel (comercial, inmobiliario o ambos), color, nombre, si cobra transporte y a quién se notifica | Nombre único de 100 caracteres. Una categoría con eventos no se elimina. Debe quedar al menos una para el comercial | Categorías del calendario compartido, fila `calendario_categorias_panel`, `commercial_calendar_categories` y `commercial_report_categories` |
| Calendario: cita y cargos | Categoría de «Cita con cliente» y cargos que salen en el calendario | Al menos un cargo | `commercial_calendar_cita_category`, `commercial_calendar_cargos` |
| Transporte por zona | Zonas lejanas con sus barrios y su valor por trayecto | Hasta 40 zonas; de $1 a $1.000.000; un barrio va en una sola zona. Los reportes ya hechos no cambian | `commercial_transport_zones` |
| Cotizaciones | Nota de arriendo y notas generales al final de cada cotización | Hasta 3.000 caracteres; vacío no se muestra | `commercial_quotes` |
| Estudios | Responsable de las entregas | Automático: quien atendió la última entrega | `commercial_studies` |
| Contratos de mandato | Enlace al editor de las tres plantillas y últimos cambios | Hasta 300.000 bytes; aplica a contratos nuevos | eSignatures; historial en archivos del panel |
| Respuestas guía | Estado, situación y respuesta | Situación de 255 y respuesta de 5.000; eliminar pide confirmación | `wp_jet_cct_respuesta_de_ticket`, categoría Comercial |
| Club PPH | Factores, puntos por aporte, multiplicadores, rangos de membresía y préstamos del fondo | Cada campo tiene mínimo y máximo. Bronce < Plata < Oro. Las cuentas contables siguen en WordPress | Primera fila de `wp_jet_cct_puntos_pph` |
## 5.3 Seguimiento y calidad
| Pestaña | Qué se cambia | Límites y reglas | Dónde se guarda |
| --- | --- | --- | --- |
| Tiempos de atención | Alerta y vencimiento por tema | Días hábiles, de lunes a sábado. Vencimiento de 1 a 120; la alerta no lo supera. De entrada: arriendo y venta 2 y 2; captación 6 y 7; actualización 4 y 5; retoque 7 y 8 | Fila compartida `control_tickets_sla_config` |
| Alertas de seguimiento | Aviso previo, límite y aviso a supervisión de cinco controles, para arriendo y venta; horas de captación; horario laboral | Minutos laborales, hasta 60.000 y en orden. De entrada en arriendo: asignación 0/5/5, gestión 30/60/120, cotización 60/120/240, seguimiento 360/480/960 y sin avance 720/960/960. Captación de 1 a 240 horas (16). Horario: 8 a 12 y 14 a 18; sábado 8 a 12 | `commercial_follow_up` |
| Motivos y listas | Ocho listas: cierre, desistimiento, postergación, rechazo de estudio, precaptación, propósito, usos y factores; y la categoría de los tres primeros | Hasta 60 por lista y 80 caracteres; ninguna vacía. Cambiar un nombre no cambia las tareas viejas | `commercial_task_reasons`, `commercial_task_reason_categories` |
| Encuestas de atención | Apagada, en prueba o activa; con quién se prueba; respuestas mínimas para mostrar una nota; momentos y preguntas propias | Mínimo de 1 a 200 (10). Dos momentos: cierre y postergación de arriendo. Hasta 2 preguntas propias de 140 caracteres | Fila compartida `encuestas_atencion_comercial` |
| Activación | Estado de 23 módulos | Ver 5.7 | `commercial_activacion` |
## 5.4 Inmuebles
| Pestaña | Qué se cambia | Límites y reglas | Dónde se guarda |
| --- | --- | --- | --- |
| Avisos en fachada: plazos | Días para retocar en arriendo, venta y arriendo o venta, y para instalar uno nuevo | De 1 a 365 (45, 60 y 70) y de 1 a 90 (5) | Filas compartidas `dia-retoque-arriendo`, `dia-retoque-venta`, `dia-retoque-arriendo-venta`, `dias-atraso-aviso-nuevo` |
| Avisos en fachada: valores | Valor por aviso, transporte y factor prestacional | Hasta $100.000.000; factor de 0 a 100 | Filas compartidas `valor_aviso`, `valor_transporte`, `factor_prestacional` |
| Avisos en fachada: quién cobra | Personas a las que un retoque les genera reporte | Solo activos | Fila compartida `avisos_cobran_por_aviso` |
| Actualizaciones | Alerta y vencido por negocio, y días para revisar después del informe al propietario | De 1 a 730 días calendario. De entrada: arriendo 80 y 90, venta 110 y 120, arriendo y venta 100 y 110. Revisión de 1 a 90 (15) | `commercial_property_update_limits`, `commercial_owner_review_days` |
| Revisión de precio m² | Variación máxima y muestras mínimas | De 1 a 100 % (15) y de 1 a 50 (3) | `commercial_property_price_review` |
| Cupos de destacados | Límite de cada portal | De 0 a 10.000; 0 = sin límite | Una fila compartida por portal |
| Ubicaciones | Barrios, rutas, ciudades, departamentos y países | Sin repetidos. Una ciudad, departamento o país en uso no se elimina; un barrio sí, y los inmuebles conservan el nombre | `wp_jet_cct_barrios`, `…rutas`, `…ciudades`, `…departamentos`, `…paises` |
## 5.5 Herramientas
| Pestaña | Qué se cambia | Límites y reglas | Dónde se guarda |
| --- | --- | --- | --- |
| Calculadora de aseo | Salario, auxilio, prestaciones, factor, pasaje, IVA y márgenes; insumos, transporte y tramos de m² | Al menos una fila por tabla. Salario y factor los usan otras aplicaciones | Filas compartidas y opciones `aseo_tramos_m2`, `aseo_transporte`, `aseo_insumos` de WordPress |
| Inteligencia inmobiliaria | Avalúo frente al valor comercial, ajuste del canon, confianza, margen de error y límites de muchos y pocos arrendados | Avalúo de 1 a 100 % (80); ajuste de 0 a 99 % (10); confianza de 80 a 99 % (90); error de 1 a 50 % (20); arrendados 60 y 30 %. Pocos debe ser menor que Muchos | `commercial_rentabilidad` |
| Generador UTM | Campañas que se ofrecen | Hasta 80; nombre de 60; valores sin tildes ni espacios | `commercial_utm_catalog` |
| Plan estratégico | Gestiones, unidades, tipos de campaña, de medio y de mercadeo, frecuencias y actores | Lo que está en uso no se quita; un nombre nuevo pasa a los registros | Tablas del plan en WordPress (`StrategicPlanRepository`) |
## 5.6 Promoción
| Pestaña | Qué se cambia | Límites y reglas | Dónde se guarda |
| --- | --- | --- | --- |
| Medios | Agregar, renombrar, alias, unir, activar o desactivar, y el origen y canal de cada medio | Antes de cambiar dice cuántos registros toca. Renombrar y unir reescriben los registros de 7 tablas, con copia. Un medio no se borra | `wp_scm_medios`, `…_log`, `…_backup` y `wp_scm_medio_equivalences` |
| Medios: valores sin reconocer | Volver alias o reescribir | Los de visitas web solo se pueden volver alias | Lo mismo |
| Analítica web | IPs internas, dominios propios y días de visitas crudas | 0 = no borrar; si no, de 30 a 3.650. Bajar los días pide confirmación. Vale para visitas nuevas | `promotion_analytics_config` |
| Analítica web: unificar campañas | Pasa visitas de un nombre mal escrito al correcto | No se deshace desde aquí; pide un segundo clic | `wp_scm_tracker_*` y visitas crudas |
| Permisos de publicidad | Qué prueba vale, límites y responsable de datos | Campañas al mes de 1 a 10 (2); días entre campañas de 1 a 90 (15); pausa de 7 a 365 (90); consulta de excluidos de 1 a 90 (30). Lo dicho sin prueba nunca vale | `commercial_contact_policy` |
| Material POP | Categorías y API de inventario | Categoría de 2 a 60 caracteres. El token se ve completo una sola vez; solo se guarda su huella | `commercial_pop_config` |
## 5.7 Activación: los 23 módulos
**Para qué sirve.** Cada función nueva se apaga, se prueba con una persona o se activa para todos. Nacen en prueba.

- Se guarda en `commercial_activacion` con el estado, la persona, la fecha y quién lo cambió.
- La persona de prueba debe estar activa. Lo que no se envía queda como estaba.
- Activar **Avisos a propietarios** pide una confirmación y dice cuántos mensajes quedarían por aprobar.
- Cambiar Alertas de seguimiento o Controles de captación vuelve a empezar la cuenta: lo acumulado no sale de una vez.
- Las encuestas tienen su propia activación (5.3).

| Módulo | Qué hace | Apagada | En prueba (con una persona) | Activa para todos |
| --- | --- | --- | --- | --- |
| **Alertas de seguimiento** (`seguimiento`) | Avisa cuando un cliente de arriendo o venta se queda sin atender. | No se revisa ninguna tarea ni se avisa a nadie. | Solo se revisan las tareas de esa persona y solo ella recibe los avisos. | Se revisan las tareas de todo el equipo. Avisa al consultor/a y después a supervisión. |
| **Avisos a propietarios** (`propietarios`) | Prepara el informe de cada inmueble antes de que venza. Mercadeo lo aprueba y entonces le llega al propietario por correo y WhatsApp, con la pregunta de si sigue disponible. | No se le escribe a nadie. Quien ya recibió el mensaje todavía puede responder. | Los mensajes le llegan a esa persona, nunca al propietario, y las respuestas no crean solicitudes. | Lo que se apruebe les llega a los propietarios y sus respuestas crean la solicitud. |
| **Controles de captación** (`captacion`) | Pide con qué inmueble se cierra cada captación y avisa de las que hay que revisar. | Las tareas se cierran, se postergan y se trasladan como antes, sin avisos. La lista se sigue viendo. | Las reglas nuevas y los avisos son solo para esa persona. A los demás no les cambia nada. | Las reglas nuevas y los avisos son para todo el equipo. |
| **Cierre de ventas** (`ventas`) | Al cerrar o postergar una tarea de venta pregunta qué pasó con el cliente, como en arriendo, y al marcar un inmueble vendido pide el soporte de la venta. | Las tareas de venta se cierran y se postergan como antes. | El formulario nuevo le sale solo a esa persona. A los demás no les cambia nada. | El formulario nuevo le sale a todo el equipo. |
| **Soporte de retomas y motivos** (`soportes`) | Al postergar o cerrar una tarea de arriendo o de venta pide con qué se sabe lo que dijo el cliente. Sin haber hablado con él, la fecha es un reintento de pocos días. | Se posterga y se cierra como antes, sin pedir el soporte. | Solo se le pide a esa persona. A los demás no les cambia nada. | Se le pide a todo el equipo. |
| **Comisionistas** (`comisionistas`) | En la tarea avisa cuando quien busca es comisionista y qué se le puede compartir. Al editar la llamada deja decir cómo se sabe. No bloquea a nadie. | La llamada guarda si es comisionista, como antes, sin avisos. | El aviso y la corrección le salen solo a esa persona. A los demás no les cambia nada. | El aviso le sale a todo el equipo y la corrección a los cargos con ese permiso. |
| **Calificación de búsquedas** (`calificacion`) | En las tareas de arriendo y de venta dice qué falta saber del cliente para calificarlo. No frena ninguna gestión. | La ficha se llena como antes y en la tarea no sale qué falta. La lista se sigue viendo. | El aviso le sale solo a esa persona. A los demás no les cambia nada. | El aviso les sale a todos los cargos que tienen la ficha del cliente. |
| **Mapa de demanda** (`mapa_demanda`) | En el Mapa de cobertura agrega «Demanda · búsquedas únicas»: en qué barrios buscan los clientes. Los demás modos del mapa no cambian. | El mapa se ve como antes. | Solo le sale a esa persona, si su cargo tiene el Mapa de cobertura. | Les sale a todos los cargos con el Mapa de cobertura. Quien no ve las tareas de todo el equipo, solo ve sus clientes. |
| **Rutas en el mapa** (`rutas`) | En el Mapa de cobertura agrega «Rutas de avisos»: qué ruta lleva cada barrio, con su color y su responsable. Quien tiene el permiso las cambia ahí mismo, con motivo e historial. | El mapa se ve como antes. Las rutas se cambian en Configuración › Ubicaciones. | Solo le sale a esa persona. Ojo: si cambia una ruta, el cambio vale para todo el equipo. | Les sale a todos los cargos con el Mapa de cobertura. Las cambian solo los que tienen «Rutas de avisos: editar». |
| **Control de avisos** (`avisos`) | En Avisos en fachada agrega «Avisos por resolver»: qué avisos están vencidos, sin colocar, sin fecha o en otra ruta. Cada día le escribe a Mercadeo lo pendiente y a Gerencia un resumen por ruta. | La lista no sale y no se le escribe a nadie. Avisos en fachada sigue igual. | La lista le sale solo a esa persona y los dos correos le llegan solo a ella. | La lista les sale a los cargos con Avisos en fachada: quien no ve todo el equipo, solo ve sus inmuebles. Los correos les llegan a los que marques en Notificaciones internas. |
| **Aviso que vio el cliente** (`aviso_origen`) | Si una llamada llegó por un aviso en fachada, pregunta cuál vio. Si no se sabe, se anota por qué y se puede completar después. | La llamada se registra como antes. El historial de cuándo estuvo puesto cada aviso se sigue guardando. | Solo se le pregunta a esa persona. A los demás no les cambia nada. | Se le pregunta a todo el que registre llamadas. |
| **Campañas y origen** (`campanas`) | Reconoce en las llamadas la referencia de una campaña y deja anotar en la tarea, en «Origen y canal», por cuál llegó el cliente. No cambia el medio ni la atención. | No se reconocen campañas. Lo registrado se sigue viendo en Promoción. | Las referencias se reconocen en todas las llamadas, pero la campaña solo la puede anotar esa persona. | La puede anotar cada cargo con permiso para corregir el origen. |
| **Recuperaciones de Mercadeo** (`recuperacion`) | En una tarea perdida o postergada, Mercadeo anota qué hizo para recuperar al cliente. Con eso se sabe después qué negocios volvieron por esa gestión y cuánto ingresó. No cambia la tarea. | No se anota nada nuevo. Lo registrado se conserva. | El botón le sale solo a esa persona. Mientras tanto, los ingresos recuperados salen pendientes en los informes. | El botón les sale a los cargos con ese permiso. Los ingresos se cuentan desde el día en que se activa: para tener el año completo, actívalo a más tardar el 1 de enero. |
| **Ficha del Club PPH** (`club_pph`) | En cada aliado dice qué dato le falta o está mal escrito y cuáles son opcionales, en vez de una marca que no miraba ningún dato. También deja ubicar los conjuntos escritos con varios barrios. No le escribe a nadie. | El listado se ve como antes, con la marca «Información incompleta». | Solo le sale a esa persona. Ojo: si ubica un conjunto en un barrio, vale para todo el equipo. | Les sale a todos los cargos con el Club PPH. Los conjuntos, solo a los que tienen «Conjuntos por ubicar». |
| **Piloto del Club PPH** (`piloto_pph`) | La lista de aliados por revisar: con cada uno se confirma o se corrige su ficha, dónde trabaja y por dónde se le encuentra, y queda anotado cómo terminó. No le escribe a nadie ni cambia puntos o beneficios. | La lista no sale. Lo revisado se conserva. | La lista le sale solo a esa persona. Ojo: lo que corrija cambia la ficha del aliado, y lo que revise cuenta en los indicadores. | Les sale a los cargos con «Piloto de revisión» en Permisos. Quien no ve todo el equipo, solo ve sus aliados. |
| **Bajas de publicidad** (`bajas`) | Deja registrar una sola vez a quien no quiere publicidad, pide una pausa o tiene un número equivocado. Vale en los envíos masivos y en Notificaciones, en todas las listas. No le escribe a nadie. | No se registran bajas nuevas. Las que ya están se siguen respetando. | Solo las registra esa persona. Ojo: lo que registre se respeta en los envíos de todo el equipo. | Las registran los cargos con «Gestionar contacto». |
| **Revisión antes de enviar** (`revision_envios`) | Los envíos masivos de publicidad solo salen a quien autorizó recibirla y dejó prueba, no está en el Registro de Números Excluidos y no ha recibido demasiado. Los avisos de servicio no cambian. | Los envíos salen como antes: solo se respetan las bajas y los permisos de cada lista, que nacen en «sí». | Solo se revisan los envíos que prepare esa persona. Los de los demás salen como antes. | Se revisan los envíos de todos. Mientras no haya autorizaciones registradas, ninguna publicidad sale. |
| **Segmentos** (`segmentos`) | En Promoción, Mercadeo guarda reglas para encontrar grupos de personas (qué son de nosotros, en qué barrio, con qué inmueble) y ve cuántas hay hoy y a cuántas se les puede escribir. Solo totales: no muestra quiénes son ni envía nada. | La pestaña no sale. Las reglas guardadas se conservan. | La pestaña le sale solo a esa persona. | Les sale a los cargos con «Segmentos» en Permisos. Las guardan solo los que tienen «Segmentos: crear y cambiar». |
| **Lotes y datos por tipo** (`datos_tipo`) | En el formulario del inmueble pregunta a qué parte del lote corresponde el precio y datos como frente, altura o ascensor. En Inmuebles agrega la lista de lo que falta. Solo avisa: no frena publicar ni retira inmuebles. | El formulario y la lista quedan como antes. Lo guardado se conserva y le sigue llegando a Gestión Financiera. | Las preguntas y la lista le salen solo a esa persona. | Las preguntas le salen a todo el equipo. La lista, a los cargos con «Lotes y datos por completar» en Permisos; validar el terreno pide además su permiso. |
| **Avisos al llenar el inmueble** (`avisos_formulario`) | En el formulario del inmueble avisa si un dato no cuadra: un área o un precio raros, el punto del mapa lejos del barrio o un texto que dice otra cosa. Los borradores se guardan siempre. | El formulario queda como antes, sin avisos. | Los avisos le salen solo a esa persona. Para publicar o actualizar debe corregirlos o decir por qué están bien. | Los avisos le salen a todo el equipo. Para publicar o actualizar hay que corregirlos o decir por qué están bien. |
| **Excepciones de precio** (`excepciones_precio`) | Si un precio real se sale del rango, quien publica explica por qué y sube un soporte. Lo aprueba otra persona, hasta una fecha. También revisa el precio nuevo de un inmueble que ya está público. | La revisión de precio queda como antes: gerencia autoriza con un comentario. | Solo se le pide a esa persona cuando publica o actualiza. Ojo: lo que pida lo debe aprobar otra, aunque tenga el permiso. | Se le pide a todo el equipo. Lo aprueban los cargos que revisan los precios atípicos, nunca quien lo pidió ni el consultor/a del inmueble. |
| **Calidad de la captación** (`calidad_captacion`) | En Inmuebles agrega la lista de captaciones nuevas para comprobar cinco cosas de cómo entraron: Captación tres y Mercadeo dos. Con eso se mide el mes. No frena publicar ni cambia comisiones. | La lista no sale. Lo que había al publicar cada captación se sigue guardando. | La lista le sale solo a esa persona. Ojo: lo que evalúe cuenta en el indicador del mes. | Les sale a los cargos con «Calidad de la captación» en Permisos. Cada área evalúa lo suyo. |
| **Muestras del valor por m²** (`muestras_m2`) | En Precios atípicos dice qué muestras se pueden comparar y por qué, y trae avisos de otras inmobiliarias. No cambia el límite ni lo que se publica. | Precios atípicos y la Calculadora de mercado se ven como antes. | Solo las ve esa persona, si su cargo revisa los precios atípicos o tiene la vista completa de la calculadora. | Las ven todos los cargos que revisan los precios atípicos o tienen la vista completa de la calculadora. |

Código: `src/Commercial/ModuleActivation.php`
## 5.8 Notificaciones internas: los 43 avisos
**Para qué sirve.** Se elige un aviso, se marca qué funcionarios activos reciben copia y por qué canal.

- Se guarda en `internal_admin_notifications` (personas) e `internal_admin_notifications_channels` (canales).
- Lo que dice «siempre» no depende de esta pantalla. Quiénes están marcados hoy: Sin comprobar.
- Las copias por correo van en un solo correo. Se pueden marcar o desmarcar todos los que muestra la búsqueda.

| Grupo | Aviso | Qué lleva y a quién le llega siempre | Canales que ofrece a los marcados | Canales marcados de entrada |
| --- | --- | --- | --- | --- |
| Llamadas y tareas | **Tarea creada desde una llamada** (`llamada_tarea_creada`) | Copia del aviso de la tarea nueva. El responsable asignado la recibe siempre. | Correo y WhatsApp | Correo y WhatsApp |
| Llamadas y tareas | **El cliente respondió una tarea** (`llamada_respuesta_cliente`) | Copia del mensaje que el cliente escribe desde su enlace. El responsable lo recibe siempre. | Correo y WhatsApp | Correo y WhatsApp |
| Llamadas y tareas | **Respuesta enviada al cliente** (`tarea_respuesta_funcionario`) | Copia de la respuesta que un funcionario le envía al cliente desde la tarea. El responsable la recibe siempre que responde otra persona; nadie recibe aviso de lo que responde él mismo. | Correo y WhatsApp | Correo y WhatsApp |
| Llamadas y tareas | **Seguimiento registrado en una tarea** (`tarea_seguimiento_registrado`) | Copia del seguimiento que se registra en una tarea. El responsable lo recibe siempre que lo registra otra persona; nadie recibe aviso de lo que registra él mismo. | Correo y WhatsApp | Correo y WhatsApp |
| Llamadas y tareas | **Tarea postergada** (`tarea_postergada`) | Hasta qué fecha y el motivo. El responsable lo recibe siempre que la posterga otra persona; nadie recibe aviso de lo que hace él mismo. | Correo y WhatsApp | Correo y WhatsApp |
| Llamadas y tareas | **Tarea cerrada** (`tarea_cerrada`) | El resultado del cierre (también Duplicado y Trasladado) y la observación. El responsable lo recibe siempre que la cierra otra persona; nadie recibe aviso de lo que hace él mismo. | Correo y WhatsApp | Correo y WhatsApp |
| Llamadas y tareas | **Tarea reabierta** (`tarea_reabierta`) | Una tarea postergada o cerrada que vuelve a gestión, con su estado y el motivo. El responsable lo recibe siempre que la reabre otra persona; nadie recibe aviso de lo que hace él mismo. | Correo y WhatsApp | Correo y WhatsApp |
| Llamadas y tareas | **Tarea de arriendo o venta sin atender a tiempo** (`seguimiento_escalamiento`) | Marca a gerencia, gerencia comercial y captación y actualización: reciben la tarea cuando el consultor/a no contactó, no cotizó o no hizo seguimiento a tiempo, o cuando nadie la tiene asignada. El consultor/a recibe siempre sus avisos por correo y WhatsApp. | Correo y WhatsApp | Correo y WhatsApp |
| Llamadas y tareas | **Captación por revisar sin resolver** (`captacion_por_revisar`) | Marca a gerencia comercial y captación: una tarea de captación quedó sin inmueble, sin la otra tarea, sin fecha para retomarla, con una cita sin cumplir o con un traslado sin aceptar, y nadie lo corrigió a tiempo. El consultor/a recibe siempre su aviso antes, por correo y WhatsApp. | Correo y WhatsApp | Correo y WhatsApp |
| Llamadas y tareas | **Encuesta de un cliente por revisar** (`encuesta_por_revisar`) | Marca a gerencia comercial y gerencia: el cliente respondió algo distinto de lo que se registró o señaló una falla en la atención. El correo no trae sus respuestas: se ven en Encuestas de calidad. El responsable de la tarea nunca lo recibe. | Correo | Correo |
| Precaptación | **Precaptación registrada** (`precaptacion_creada`) | Aviso de una precaptación nueva. Mientras no marques a nadie sigue llegando a los correos de siempre. | Correo | Correo |
| Precaptación | **Tarea creada desde una precaptación** (`precaptacion_tarea_creada`) | Copia del aviso de la tarea nueva. El responsable asignado la recibe siempre. | Correo y WhatsApp | Correo y WhatsApp |
| Cotizaciones de inmuebles | **Cotización enviada a un cliente** (`cotizacion_creada`) | Copia del correo con la cotización, los inmuebles y el enlace. Quien la hizo la recibe siempre. | Correo | Correo |
| Cotizaciones de inmuebles | **Cotización con menos de 3 inmuebles por autorizar** (`cotizacion_autorizacion`) | Marca a gerencia: recibe la solicitud con los inmuebles y el motivo, y la autoriza o la rechaza en Cotizaciones. Quien la pidió recibe siempre la respuesta por correo y WhatsApp; los marcados, copia de la respuesta. | Correo y WhatsApp | Correo y WhatsApp |
| Estudios de aseguradora | **Estudio enviado a una aseguradora** (`estudio_creado`) | Copia del aviso del estudio nuevo. Quien lo hizo lo recibe siempre. | Correo | Correo |
| Estudios de aseguradora | **Respuesta de un estudio (todos los estados)** (`estudio_respondido`) | Cada respuesta de la aseguradora: aplazado, aprobado, rechazado o desistido. Quien hizo el estudio la recibe siempre por correo y WhatsApp. | Correo y WhatsApp | Correo y WhatsApp |
| Estudios de aseguradora | **Estudio aprobado (solo aprobados)** (`estudio_aprobado`) | Solo cuando la aseguradora aprueba: inmueble, llaves, fecha posible de entrega y el caso de entrega creado. El responsable de las entregas lo recibe siempre por correo y WhatsApp. | Correo y WhatsApp | Correo y WhatsApp |
| Estudios de aseguradora | **Negocio desistido desde un estudio** (`estudio_negocio_desistido`) | El inmueble vuelve a borrador y el caso de entrega se cierra. Quien hizo el estudio, el responsable de la entrega y el consultor/a del inmueble lo reciben siempre (el consultor/a también por WhatsApp). El propietario no recibe aviso. | Correo | Correo |
| Contratos de mandato | **Mandato enviado al propietario para revisión** (`mandato_revision_enviada`) | Copia del envío del contrato al propietario antes de la firma. Quien lo envía y quien creó el mandato la reciben siempre. | Correo | Correo |
| Contratos de mandato | **Observación del propietario en un mandato** (`mandato_observaciones`) | El propietario pidió un cambio en una sección del contrato. Quien creó el mandato lo recibe siempre. Por WhatsApp, cada uno con su enlace al mandato. | Correo y WhatsApp | Correo y WhatsApp |
| Contratos de mandato | **Mandato aprobado por el propietario** (`mandato_aprobado`) | El propietario revisó y aprobó el contrato: ya puede enviarse a firma. Quien creó el mandato lo recibe siempre. Por WhatsApp, cada uno con su enlace al mandato. | Correo y WhatsApp | Correo y WhatsApp |
| Inmuebles | **Inmueble ingresado desde una tarea** (`inmueble_ingresado`) | Un solo correo con el inmueble, el propietario y los enlaces para revisarlo antes de publicarlo y abrir la tarea. Quien lo ingresó lo recibe siempre; los marcados, en copia. Mientras no marques a nadie sigue llegando a los correos de siempre. | Correo | Correo |
| Inmuebles | **Aviso en fachada registrado** (`aviso_registrado`) | Aviso nuevo o retoque con el inmueble, si se pegó el aviso y el motivo. Quien lo registró lo recibe siempre. Mientras no marques a nadie sigue llegando a los correos de siempre. | Correo | Correo |
| Inmuebles | **Avisos en fachada por resolver** (`avisos_por_resolver`) | Marca a mercadeo: un correo al día con los retoques vencidos, los avisos sin colocar, los que no tienen fecha y los que van por otra ruta. Solo sale si hay algo pendiente. El propietario no recibe nada. | Correo | Correo |
| Inmuebles | **Resumen diario de avisos en fachada** (`avisos_resumen`) | Marca a gerencia: un correo al día con lo pendiente de cada ruta, lo que lleva más de un día sin atender y las rutas sin responsable. | Correo | Correo |
| Inmuebles | **Inmueble actualizado** (`inmueble_actualizado`) | Qué se actualizó y quién lo hizo. El propietario, el consultor/a del inmueble y quien lo ingresó lo reciben siempre; nadie recibe el WhatsApp de lo que hace él mismo. | Correo y WhatsApp | Correo |
| Inmuebles | **Inmueble publicado** (`inmueble_publicado`) | Inmueble publicado y quién lo publicó. El propietario (con los términos y condiciones en PDF), el consultor/a del inmueble y quien lo ingresó lo reciben siempre; nadie recibe el WhatsApp de lo que hace él mismo. | Correo y WhatsApp | Correo |
| Inmuebles | **Inmueble con precio por m² atípico por revisar** (`inmueble_precio_atipico`) | Marca a gerencia: cuando un inmueble no se publica porque su valor por m² se sale del rango del mercado, recibe la revisión con sus muestras y en Inmuebles › Precios atípicos la autoriza, la envía a actualizar o cita al consultor/a. El consultor/a y quien intentó publicarlo reciben copia del correo y siempre la decisión por correo y WhatsApp; los marcados, copia de la decisión. | Correo y WhatsApp | Correo y WhatsApp |
| Inmuebles | **Muestra del precio por m² enviada a actualizar** (`inmueble_muestra_actualizar`) | Cuando gerencia, revisando un precio atípico, envía a actualizar un inmueble de las muestras (su precio o su área no cuadran con el sector). El consultor/a de ese inmueble lo recibe siempre por correo y WhatsApp; los marcados, copia. | Correo y WhatsApp | Correo |
| Inmuebles | **Inmueble despublicado** (`inmueble_despublicado`) | Estado, motivo y quién lo despublicó. El propietario y el consultor/a del inmueble lo reciben siempre. | Correo | Correo |
| Inmuebles | **Informes a propietarios por aprobar o por revisar** (`propietario_informes`) | Marca a mercadeo: un solo correo al día con los informes que esperan aprobación y los inmuebles que ya hay que volver a revisar. Para aprobarlos, su cargo necesita el permiso «Avisos a propietarios: aprobar». Al consultor/a le llega siempre el informe que le devuelven. | Correo | Correo |
| Inmuebles | **Propietario que calificó mal la gestión** (`propietario_inconforme`) | Marca a gerencia y mercadeo: un propietario calificó la promoción de su inmueble como deficiente o muy deficiente. Reciben su comentario y su celular para llamarlo. El consultor/a del inmueble nunca lo recibe. | Correo | Correo |
| Inmuebles | **Inmueble vendido** (`inmueble_vendido`) | Venta registrada desde una tarea de venta: inmueble, cliente, valor y a quién se le acredita. El responsable de la tarea la recibe siempre que la registra otra persona. El propietario no recibe aviso. | Correo | Correo |
| Inmuebles | **Solicitud de destacado en un portal** (`destacado_solicitado`) | Inmueble, portal, razón y quién lo pidió, para activarlo en el portal. Llega a los marcados (el encargado de destacados), por correo y WhatsApp; nadie recibe el de su propia solicitud. | Correo y WhatsApp | Correo y WhatsApp |
| Inmuebles | **Destacado liberado** (`destacado_liberado`) | Inmueble y portales liberados, para retirarlo del portal. Quien tenía el cupo lo recibe siempre (correo y WhatsApp) cuando lo libera otra persona. | Correo y WhatsApp | Correo y WhatsApp |
| Inmuebles | **Solicitudes de destacado del agente IA** (`destacados_agente`) | Resumen de lo que pidió el agente de destacados con los cupos libres de cada persona: inmueble, portal, razón y por qué lo eligió, y las solicitudes que se cancelaron solas porque el inmueble dejó de estar público. Quien tiene el cupo lo recibe siempre por correo y WhatsApp; los marcados (el encargado de destacados), en copia, para activarlas. | Correo y WhatsApp | Correo y WhatsApp |
| Inmuebles | **Destacado activado** (`destacado_activado`) | Inmueble, portal y quién lo activó en Inmuebles › Destacados en portales. Quien lo pidió lo recibe siempre por correo y WhatsApp, y el propietario recibe un correo; los marcados reciben la copia. | Correo y WhatsApp | Correo |
| Inmuebles | **Solicitud de un propietario** (`propietario_solicitud`) | Lo que pide el propietario desde su menú: actualización, cambio de precio, publicar de nuevo o retirar el inmueble. El consultor/a del inmueble la recibe siempre por correo y WhatsApp. | Correo y WhatsApp | Correo |
| Protección de datos | **Solicitud de datos personales** (`datos_solicitud`) | Alguien pidió eliminar, corregir o conocer sus datos: llega el radicado y hasta cuándo se responde, y se recuerda cada día cuando falta poco. El responsable de datos lo recibe siempre (Configuración › Promoción › Permisos de publicidad). | Correo | Correo |
| Club PPH | **Aliado registrado en el Club PPH** (`pph_registrado`) | Nombre, tarjeta, propiedad horizontal y quién lo registró. El consultor/a del aliado lo recibe siempre que lo registra otra persona. | Correo y WhatsApp | Correo |
| Reportes y cuentas de cobro | **Cuenta de cobro de reportes comerciales** (`cuenta_cobro_comercial`) | Un funcionario creó su cuenta de cobro desde Mis reportes: número, total, período y cuántos reportes incluye. El WhatsApp abre esa cuenta en Reportes › Cuentas de cobro. Quien la creó no recibe aviso de lo suyo. | Correo y WhatsApp | Correo y WhatsApp |
| Reportes y cuentas de cobro | **Cuenta de cobro de reportes de avisos** (`cuenta_cobro_avisos`) | Un funcionario creó su cuenta de cobro desde Mis reportes de avisos: número, total, período y cuántos reportes incluye. El WhatsApp abre esa cuenta en Reportes de avisos › Cuentas de cobro. Quien la creó no recibe aviso de lo suyo. | Correo y WhatsApp | Correo y WhatsApp |
| Promoción | **Material POP con stock bajo** (`pop_stock_bajo`) | Cuando una entrega o un ajuste deja un producto en su stock mínimo o lo agota (una vez por producto al día). | Correo | Correo |

Código: `src/Commercial/CommercialInternalNotifications.php`
# 6. Tareas automáticas
Son scripts de `bin/` que se corren en el servidor. La frecuencia es la que piden el código o los documentos; cuáles están programados hoy y si corren bien: Sin comprobar.
## 6.1 Las que se repiten
| Tarea | Qué hace | Cada cuánto | Regla |
| --- | --- | --- | --- |
| `follow-up-worker.php` | Hace todo lo de la tabla siguiente | Cada 5 minutos | No corre dos veces a la vez. Tiene `--simular` y `--probar` |
| `resume-postponed-tasks.php` | Devuelve a Nuevo las tareas postergadas cuya fecha llegó, con nota interna y correo al responsable | Una vez al día, 7:00 a. m. | Solo días hábiles, de lunes a sábado |
| `highlight-agent.php --aplicar` | Cancela solicitudes que no se pueden activar, vence destacados y pide otros con los cupos libres | Lunes a viernes, 7:30 a. m. | Sin `--aplicar` solo muestra. Si la IA no responde, usa un orden calculado |
| `tracker-rollup.php` · `tracker-rollup.php --purge` | Resume las visitas del sitio y clasifica los medios<br>Borra visitas crudas ya resumidas | Cada 10 minutos<br>Una vez al día, opcional | `--rebuild-from` recalcula<br>Solo si los días son mayores que 0 |
| `social-sync.php` | Trae los últimos 35 días de las redes y completa miniaturas de YouTube | Pensada para tarea programada; frecuencia: Sin comprobar | Si una red falla, las demás siguen |
| `queue-worker.php` | Envía los mensajes de la cola de este panel | Frecuencia: Sin comprobar | Hasta 40 por corrida, máximo 200. El README dice que los envía un proceso global |

**Qué hace `follow-up-worker.php`**

| Paso | Cuándo | Depende de |
| --- | --- | --- |
| Alertas de seguimiento de arriendo y venta | Horario laboral | Alertas de seguimiento |
| Encuestas de atención | Horario laboral | Encuestas |
| Informes a propietarios: preparar, enviar lo aprobado y recordar | Horario laboral | Avisos a propietarios |
| Captaciones por revisar | Horario laboral | Controles de captación |
| Historial de cada aviso en fachada | Cada 15 minutos, a toda hora | Siempre activo |
| Avisos por resolver y sus dos correos del día | Cada 15 minutos, en horario laboral | Control de avisos |
| Cancelar publicidad de quien se dio de baja y correr la que quedó fuera de horario | Siempre, también de noche | Siempre activo |
| Recordar solicitudes de datos por vencer | Una vez al día | Bajas de publicidad |
| Búsquedas calificadas y contactos de campañas | Una vez por hora | Calificación; Campañas |
| Enviar a Reportes las intervenciones de supervisión y preparar la ayuda de la IA | Horario laboral | Alertas de seguimiento |
## 6.2 Las que se corren a mano
Casi todas muestran primero lo que harían y solo cambian con `--aplicar` o `--apply`.

| Script | Qué hace |
| --- | --- |
| `owner-notices.php` | Muestra qué informes a propietarios quedarían por aprobar. No envía |
| `schedule-postponed-tasks.php` y `unschedule-postponed-tasks.php` | Reparten fechas de retoma a las postergadas sin fecha, y lo deshacen |
| `completar-fechas-avisos.php` | Busca la fecha de los avisos puestos que no la tienen |
| `sync-property-staff-names.php` | Pone al día el nombre del consultor/a de cada inmueble; se puede revertir |
| `revisar-cruces-inmuebles.php` | Lista cambios que pudieron quedar en otro inmueble. Solo consulta |
| `fix-duplicate-property-row.php` | Muestra y corrige inmuebles con dos fichas |
| `backfill-property-task-link.php` | Completa la tarea de los inmuebles viejos |
| `medios-normalize.php` · `pop-migrate-images.php` y `pieces-migrate-files.php` · `add-midas-barrios.php` y `add-precaptacion-reasons.php` | Instala la lista única de medios y normaliza los registros; se puede revertir<br>Copian fotos y piezas del panel de marketing anterior<br>Agregan barrios oficiales y motivos de precaptación que falten |
| `cct-add-fields.php` y los demás `add-*-fields.php` o `add-*-field.php` (11) | Crean columnas de llamadas, tareas, cotizaciones, estudios, mandatos, copropiedades, precaptación, propietarios y cronología |
| `check-pdf-service.php` | Comprueba que se puedan generar PDF |
| `migrate-legacy-storage.php` y `migrate-settings-to-database.php` | Copian los archivos del proyecto anterior y pasan a la base los ajustes que estaban en un archivo. Escriben de una vez. Si todavía hacen falta: Sin comprobar |

Código: `bin/*.php`, `src/Commercial/FollowUp/FollowUpRunner.php`, `src/Commercial/Promotion/Analytics/TrackerRollupCommand.php`
