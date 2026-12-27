# 2. Procesos y lógica

El detalle de cada regla está en el documento del módulo, en `docs/`. Aquí está lo que cambió y cómo se conecta.

## Antes y ahora

| Proceso | Antes | Ahora | Documento |
|---|---|---|---|
| Cambiar el precio de un inmueble | Se perdía el valor anterior | Cada cambio queda con fecha y persona | `inmuebles-editar-actualizar-publicar.md` |
| Lo que busca el cliente | Texto suelto en la tarea | Ficha con cada dato, su importancia y su historial | `ficha-del-cliente.md` |
| De dónde llegó el cliente | Un solo dato, el medio | Dónde nos conoció y por dónde escribió, sin cambiar el medio | `origen-y-canal.md` |
| Vencimiento de un inmueble | El consultor/a llamaba si se acordaba | El sistema prepara un informe, Mercadeo lo aprueba y el propietario responde | `avisos-a-propietarios.md` |
| Cerrar una captación | Se cerraba sin decir con qué inmueble | Pide el inmueble o la otra tarea; un traslado se acepta o se devuelve | `captaciones-por-revisar.md` |
| Cerrar una venta | Sin motivo | «¿Qué pasó con el cliente?», como en arriendo | `motivos-cierre-y-desistimiento.md` |
| Marcar Vendido | Se podía contar como venta nuestra | Solo es nuestra si está registrada, y confirmada si tiene soporte | `ventas-por-revisar.md` |
| Cambiar la ruta de un barrio | Barrio por barrio, sin historial | Sobre el mapa, con vista previa, motivo y deshacer | `rutas-de-avisos.md` |
| Saber qué avisos atender | Revisar la lista a mano | Lista diaria con todos los motivos y un correo | `avisos-por-resolver.md` |
| Enviar publicidad | Salía a todos: los permisos nacen en «sí» | Con el módulo activo, solo a quien autorizó y dejó prueba | `revision-antes-de-enviar.md` |
| Publicar un inmueble | Pedía los campos obligatorios | Avisa lo que no cuadra y pide corregirlo o explicarlo | `avisos-al-llenar-el-inmueble.md` |
| Precio fuera del rango | Gerencia autorizaba con un comentario | Razón, soporte, otra persona que aprueba y fecha límite | `excepciones-de-precio.md` |
| Captación nueva | Solo se contaba | Se evalúan cinco criterios con lo que había al publicar | `calidad-de-la-captacion.md` |

## Reglas que valen en todo

- **Lo que falta se dice.** Nunca se muestra cero cuando el dato no se conoce.
- **Casi todas las tablas nuevas solo agregan filas.** Corregir es una fila nueva; lo anterior queda.
- **Cada cifra se calcula en un solo lugar.** Lo que cuenta Reportes no se vuelve a calcular en el panel.
- **Al propietario solo le escribe el panel**, y nada sale sin aprobación.
- **La meta de captación cuenta solo las nuevas**, no las recaptaciones.
- **Las fotos y los videos sí renuevan el plazo** de actualización del inmueble.
- **El código del inmueble manda** sobre el número interno (`PropertyIdentity`).

## Reglas con copia en los dos proyectos

Si una cambia, hay que cambiarla en los dos. Las pruebas de Reportes comparan las que son archivo.

| Regla | Panel | Reportes |
|---|---|---|
| Medios y canales | `resources/medios/equivalencias.json` | `medios_equivalencias.json` |
| Motivos de cierre | `ClosureCatalog` | `MotivosCatalogo.php` |
| Calificación | `resources/calificacion/reglas.json` | `calificacion_reglas.json` |
| Ficha del Club | `resources/club-pph/ficha.json` | `club_pph_ficha.json` |
| Calidad de la captación | `resources/captaciones/calidad.json` | `captacion_calidad.json` |
| Terreno de los lotes | `LandState` | `TerrenoOfrecido.php` |
| Estado de un aviso | `SignState` | `ReporteAvisosEnFachada.php` |
| Permisos de contacto | `ContactPermissions`, `ContactRestrictions`, `MagazinePreference` | `PermisosContacto.php` |
| Mapa de barrios | `cartagena-barrios.geojson` | `barrios_poligonos.geojson` |

## Base de datos

Las tablas nuevas empiezan por `wp_scm_` y se crean solas la primera vez que se usa el módulo.

| Tema | Tablas | Fase |
|---|---|---|
| Cambios del inmueble | `wp_scm_property_changes` | 1 |
| Ficha del cliente y calificación | `wp_scm_client_requirements` | 2 y 17 |
| Origen | `wp_scm_task_origins`, `wp_scm_medio_equivalences` | 3 |
| Ofertas de compra | `wp_scm_purchase_offers` | 4 |
| Avisos a propietarios | `wp_scm_owner_notices`, `wp_scm_owner_approvals`, `wp_scm_owner_reviews` | 5, 9 y 14 |
| Captaciones | `wp_scm_captation_reviews`, `_handoffs`, `_log` | 6 |
| Cierres y retomas | `wp_scm_task_closures` (ya existía, con columnas nuevas) | 10 y 15 |
| Ventas por revisar | `wp_scm_sale_reviews` | 15 |
| Comisionistas | `wp_scm_broker_marks` | 16 |
| Zonas del mapa | `wp_scm_zone_equivalences` | 18 |
| Campañas | `wp_scm_mkt_campaigns`, `wp_scm_mkt_costs`, `wp_scm_mkt_events` | 19 |
| Rutas | `wp_scm_route_changes` | 20 |
| Avisos en fachada | `wp_scm_sign_incidents`, `wp_scm_sign_periods`, `wp_scm_call_signs` | 22 y 23 |
| Recuperaciones | `wp_scm_marketing_recoveries` | 25 |
| Club PPH | `wp_scm_pph_buildings`, `wp_scm_pph_cohort`, `wp_scm_pph_reviews`, `wp_scm_pph_pilot_log` | 26 y 29 |
| Contacto | `wp_scm_contact_restrictions`, `wp_scm_contact_permissions`, `wp_scm_rne_checks`, `wp_scm_data_requests` | 27 y 28 |
| Segmentos | `wp_scm_segments` | 31 |
| Lotes y datos por tipo | `wp_scm_property_land`, `wp_scm_property_type_data` | 33 |
| Revisión del formulario | `wp_scm_property_checks` | 34 |
| Excepciones de precio | `wp_scm_price_exceptions` | 35 |
| Calidad de la captación | `wp_scm_captation_entries`, `wp_scm_captation_quality` | 36 |
| Muestras del valor por m² | `wp_scm_market_samples`, `wp_scm_market_searches` | 13 |

Las tablas de JetEngine (`wp_jet_cct_*`) se siguen usando igual. `estado_administrativo` de las tareas no se cambió.

**Cuidado con las consultas:** las tablas no tienen todas la misma codificación. Comparar columnas de texto entre ellas con JOIN puede fallar; se consulta por aparte y se une en PHP.

## API de Reportes

Pasó de la versión 1.16.0 a la 1.51.0. `route=api/docs` describe cada ruta, sus filtros y su respuesta.

| Ruta | Qué entrega | Fase |
|---|---|---|
| `reportes/demanda/caracterizacion` | Qué piden los clientes | 2 |
| `reportes/demanda/oferta` | Si había oferta y si se atendió a tiempo | 4 |
| `reportes/demanda/territorio` | Búsquedas por barrio | 18 |
| `reportes/mercadeo/medios`, `reportes/mercadeo/origenes` | Medios y de dónde llegan | 3 |
| `reportes/mercadeo/campanas` | Resultados de campañas | 19 |
| `reportes/mercadeo/red-referidos/resumen` | Personas distintas y segmentos | 30 |
| `reportes/mercadeo/red-referidos/segmentos/catalogo` y `/consulta` | Condiciones y totales de un segmento | 31 |
| `reportes/oferta/promocion` | Renovaciones y respuestas de propietarios | 5 |
| `reportes/oferta/cobertura` | Cifras de cada inmueble, terreno y datos por tipo | 8 y 33 |
| `reportes/portales/origen` | Primer canal de cada búsqueda y su costo | 7 |
| `presupuestos/metas-aprobadas` | Metas con versiones | 7 |
| `reportes/tickets/control-cierres` | Cierres, retomas y recuperaciones | 10 y 25 |
| `barrios/poligonos` | Mapa oficial | 11 |
| `reportes/negocios/cerrados` | Valor contratado, amoblado y ventas | 11, 37 y 38 |
| `reportes/negocios/recaudos` y `/registrar` | Cobros que entrega Gestión Financiera | 25 |
| `reportes/avisos-en-fachada/rendimiento` y `/listar` | Rendimiento y listado de avisos | 24 |
| `reportes/captaciones/calidad` | Calidad de las captaciones | 36 |
| `reportes/ventas/historia` | Historia antes del retiro | 39 y 40 |

**Quién entra:** Gestión Financiera usa el token en `X-Reportes-Token`. Una persona entra con el botón Reportes gerenciales, que firma su sesión por 10 minutos. Un consultor/a solo ve lo suyo. Las rutas nuevas con datos de gestión responden 401 sin acceso.

## Permisos nuevos

Todos nacen apagados y se dan en **Configuración › Permisos**. El servidor los comprueba en cada acción, no solo el menú.

| Permiso | Deja hacer |
|---|---|
| `ficha_cliente` | Ver y editar lo que busca el cliente |
| `calificacion_exceptuar` | Calificar aunque falte un dato, con motivo |
| `ofertas_compra` | Registrar ofertas de compra |
| `origen_corregir` | Corregir origen y canal |
| `comisionista_verificar` | Corregir si el cliente es comisionista |
| `recuperacion_registrar` | Anotar recuperaciones de Mercadeo |
| `captacion_revisar` | Resolver captaciones por revisar |
| `propietario_avisar`, `propietario_aprobar` | Pedir informes; aprobarlos o devolverlos |
| `venta_revisar` | Decidir ventas por revisar. Cambia las metas |
| `terreno_validar` | Validar el terreno de un lote |
| `calidad_captacion`, `calidad_mercadeo` | Evaluar cada parte de la captación |
| `atribucion_gestionar`, `segmentos_gestionar` | Campañas y su gasto; segmentos |
| `zonas_homologar`, `rutas_editar` | Ubicar zonas; cambiar rutas. Valen para todo el equipo |
| `pph_conjuntos`, `pph_revisar` | Ubicar conjuntos; revisar el piloto del Club |
| `contacto_gestionar` | Registrar bajas y pausas |

También hay pestañas que se dan aparte: Avisos a propietarios, Ventas por revisar, Lotes y datos por completar, Calidad de la captación, Campañas y resultados, Segmentos, Bajas y pausas, Conjuntos por ubicar, Piloto de revisión, Captaciones por revisar y Búsquedas por calificar.

## Tareas automáticas

`bin/follow-up-worker.php`, cada 5 minutos, hace casi todo: alertas, encuestas, informes a propietarios, captaciones, avisos en fachada, bajas y solicitudes de datos. Las demás están en [Promoción, reportes y configuración](dashboard/3-promocion-reportes-y-configuracion.md), sección 6.

## Dependencias

| Si falla | Qué pasa |
|---|---|
| Reportes o su token | No sale ningún informe a propietarios; las vistas que lo usan dicen que no hay datos |
| La cola de notificaciones | Los mensajes quedan esperando |
| El proceso de cada 5 minutos | No hay alertas, correos diarios ni historial de avisos |
| La IA (MiniMax) | El destacado automático usa un orden calculado; la ayuda no responde |
| Gestión Financiera no entrega cobros | Los ingresos recuperados dicen «pendiente», no cero |
