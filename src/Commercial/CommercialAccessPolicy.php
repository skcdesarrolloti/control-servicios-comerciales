<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;

final class CommercialAccessPolicy
{
  public const VIEWS = [
    'inicio' => 'Inicio',
    'calendario' => 'Calendario comercial',
    'llamadas' => 'Llamadas',
    'precaptacion' => 'Precaptación',
    'cotizaciones' => 'Cotizaciones de inmuebles',
    'estudios' => 'Estudios de aseguradora',
    'mandatos' => 'Contratos de mandato',
    'cierres' => 'Hojas de cierre',
    'club_pph' => 'Club PPH',
    'anadir_aviso' => 'Añadir aviso',
    'inmuebles' => 'Inmuebles',
    'abiertos' => 'Tareas abiertas',
    'postergados' => 'Tareas postergadas',
    'cerrados' => 'Tareas cerradas',
    'mis_tickets' => 'Mis tareas',
    'seguimiento' => 'Alertas de seguimiento',
    'calidad' => 'Encuestas de calidad',
    'captaciones_revisar' => 'Captaciones por revisar',
    'por_calificar' => 'Búsquedas por calificar',
    'todas' => 'Todas las tareas',
    'actualizaciones' => 'Actualizaciones de inmuebles',
    'avisos' => 'Avisos en fachada',
    'reportes_comerciales' => 'Reportes e informes',
    'promocion' => 'Promoción',
    'notificaciones' => 'Notificaciones comerciales',
    'herramientas' => 'Herramientas',
  ];

  public const ACTIONS = [
    'ver_ticket' => 'Ver detalle de la tarea (sin esto no puede abrirla ni hacer nada en ella)',
    'responder' => 'Responder al cliente desde la tarea (le llega por correo y WhatsApp)',
    'agregar_nota' => 'Agregar notas internas a la tarea (no las ve el cliente)',
    'seguimiento' => 'Registrar seguimientos de la tarea (revisión interna entre coordinación y consultor/a)',
    'postergar' => 'Postergar tareas con fecha para retomar',
    'activar' => 'Activar tareas postergadas o cerradas',
    'cerrar' => 'Cerrar tareas',
    'cambiar_estado' => 'Cambiar el estado comercial de la tarea',
    'reasignar' => 'Trasladar tareas a otro funcionario',
    'seguimiento_supervisar' => 'Alertas de seguimiento: marcarlas como revisadas o como falsa alarma (supervisión; nunca las de sus propias tareas)',
    'ficha_cliente' => 'Ficha del cliente: ver y editar lo que busca (tipo, barrios, presupuesto, habitaciones, plazo…) desde la tarea',
    'calificacion_exceptuar' => 'Ficha del cliente: dejar calificada una búsqueda aunque falte un dato, con su motivo',
    'ofertas_compra' => 'Ofertas de compra: registrar en la tarea de venta cuánto ofreció el cliente y qué respondió el propietario',
    'recuperacion_registrar' => 'Recuperaciones de Mercadeo: anotar en una tarea perdida o postergada qué se hizo para recuperar al cliente',
    'origen_corregir' => 'Origen y canal: corregir en la tarea dónde nos conoció el cliente y por dónde escribió, con motivo (el medio registrado no cambia)',
    'tarea_editar_datos' => 'Editar datos de la tarea: asunto, descripción, tema, prioridad y datos del cliente (nombre, correo, celular y país, que también corrigen su llamada y la ficha del cliente; cambiar el responsable además pide Trasladar tareas)',
    'tarea_agendar' => 'Agendar eventos de la tarea en el calendario comercial: citas con el cliente y eventos internos de cualquier categoría (además necesita la pestaña Calendario)',
    'calendario_crear_pasado' => 'Calendario: crear eventos en horas o días ya pasados (para registrar lo que se hizo sin agendarlo; al cliente no se le avisa)',
    'tarea_analisis' => 'Análisis de la tarea con IA: generar y eliminar resúmenes ejecutivos',
    'tarea_exportar' => 'Exportar a CSV las tareas de la vista',
    'respuestas_guia_editar' => 'Respuestas guía: crear, editar y eliminar las respuestas comerciales desde la tarea',
    'historial_editar' => 'Historial de la tarea: editar (hasta 2 veces) y eliminar sus propias respuestas, seguimientos y notas',
    'enviar_notificacion' => 'Enviar notificaciones comerciales',
    'eliminar_notificacion' => 'Eliminar notificaciones comerciales (solo administradores)',
    'editar_actor' => 'Editar datos de actores y registros relacionados',
    'llamadas_crear' => 'Registrar llamadas y nuevas solicitudes de un contacto',
    'llamadas_editar' => 'Editar llamadas (sin tarea también el medio y si merece tarea)',
    'llamadas_tarea' => 'Crear tarea desde una llamada',
    'comisionista_verificar' => 'Comisionistas: corregir en la llamada si el cliente lo es y cómo se sabe (lo dijo o se comprobó)',
    'descarte_aprobar' => 'Descartes: aprobar o devolver los de otras personas (sin respuesta, excepciones y visitas pedidas)',
    'llamadas_eliminar' => 'Borrar llamadas sin tarea registradas por error',
    'cotizacion_crear' => 'Crear y enviar cotizaciones de inmuebles desde una tarea',
    'cotizacion_autorizar' => 'Autorizar cotizaciones con menos de 3 inmuebles (gerencia); quien lo tiene también las envía sin pedir autorización',
    'estudio_crear' => 'Estudios de aseguradora: crear y editar desde una tarea',
    'estudio_responder' => 'Estudios de aseguradora: registrar la respuesta (aprobar crea el caso de entrega y el contrato por entregar)',
    'estudio_desistir' => 'Estudios de aseguradora: desistir el negocio de un estudio aprobado',
    'mandato_crear' => 'Mandatos: crear y editar el contrato de mandato (desde la tarea o la pestaña Mandatos)',
    'mandato_inmueble_arrendado' => 'Mandatos: hacer el mandato de un inmueble ya arrendado desde su tarjeta, sin tarea ni hoja de cierre (por ejemplo, cuando cambió el propietario)',
    'mandato_enviar_firma' => 'Mandatos: enviar el contrato a firma digital (eSignatures)',
    'mandato_enviar_revision' => 'Mandatos: enviar el contrato al propietario para que lo revise antes de la firma',
    'mandato_responder_observaciones' => 'Mandatos: responder y marcar resueltas las observaciones del propietario',
    'mandato_hoja_cierre' => 'Mandatos: abrir y crear la hoja de cierre (se hace en el panel inmobiliario, con los permisos de cada cargo allá)',
    'precaptacion_crear' => 'Registrar precaptaciones',
    'precaptacion_editar' => 'Editar resultados de precaptación',
    'precaptacion_ticket' => 'Crear tarea desde precaptación',
    'precaptacion_catalogos' => 'Crear barrios e inmobiliarias',
    'pph_registrar' => 'Club PPH: registrar aliados nuevos (avisa al consultor/a y a Notificaciones internas)',
    'pph_conjuntos' => 'Club PPH: decir en qué barrio queda un conjunto (vale para todo el equipo y para Reportes)',
    'pph_revisar' => 'Club PPH: revisar las fichas del piloto, anotar el resultado y sus horas (corregir un dato pide también editar aliados)',
    'pph_editar' => 'Club PPH: editar aliados, activarlos o desactivarlos y agregarlos al fondo (los suyos, o todos si ve el equipo)',
    'registrar_aviso' => 'Registrar avisos nuevos y retoques',
    'ingresar_inmueble' => 'Ingresar inmuebles desde una tarea',
    'inmueble_multimedia' => 'Inmuebles: subir y ordenar fotos, limpiar imágenes y crear el video del inmueble desde la tarea',
    'destacados_gestionar' => 'Inmuebles: solicitar destacados en portales, cancelar sus solicitudes y liberar cupos',
    'inmueble_cambiar_estado' => 'Inmuebles: cambiar el estado del inmueble (público, en cierre, arrendado…) en el CCT y en la web',
    'inmueble_ver_historial' => 'Inmuebles: ver el historial consolidado del inmueble (casos, contratos, cobros, revisiones) y su PDF',
    'inmueble_transferir' => 'Inmuebles: transferir el inmueble a otro funcionario',
    'captacion_revisar' => 'Captaciones por revisar: ligar el inmueble, indicar la otra tarea o decir que no hay nada que corregir',
    'propietario_avisar' => 'Avisos a propietarios: preguntarles si su inmueble sigue disponible (correo y WhatsApp) y registrar lo que respondan por teléfono',
    'propietario_aprobar' => 'Avisos a propietarios: aprobar o devolver los informes antes de que les lleguen y revisar después cómo va cada inmueble (los de todo el equipo)',
    'venta_revisar' => 'Ventas por revisar: decir si la venta fue nuestra o de otros, agregar su soporte, registrar las que faltan y anular (cambia las metas)',
    'terreno_validar' => 'Lotes y datos por completar: validar el terreno que corresponde al precio, con su documento',
    'calidad_captacion' => 'Calidad de la captación: evaluar por Captación la disponibilidad, el precio y la ficha',
    'calidad_mercadeo' => 'Calidad de la captación: evaluar por Mercadeo la demanda y el material de promoción',
    'inmueble_despublicar' => 'Inmuebles: despublicar un inmueble público (arrendado, vendido, desistido, ocupado o vetado) con su motivo y evidencia',
    'inmueble_editar' => 'Inmuebles: editar un inmueble en borrador desde el listado',
    'inmueble_eliminar_adelantado' => 'Inmuebles: eliminar códigos adelantados que nunca se publicaron, con su motivo (los suyos, o todos si ve Inmuebles del equipo)',
    'inmueble_eliminar' => 'Inmuebles: eliminar un inmueble en borrador, ya con su información, que nunca se publicó, con su motivo (los suyos, o todos si ve Inmuebles del equipo)',
    'inmueble_actualizar' => 'Inmuebles: actualizar un inmueble público (avisa al propietario)',
    'inmueble_publicar' => 'Inmuebles: publicar un inmueble en borrador (cierra su tarea y avisa al propietario)',
    'inmueble_precio_atipico' => 'Inmuebles: revisar los inmuebles con precio por m² atípico (gerencia): ver sus muestras, autorizar la publicación, enviarlos a actualizar o citar al consultor/a',
    'mercado_vista_completa' => 'Calculadora de mercado: estadística completa y tabla de inmuebles',
    'aseo_vista_interna' => 'Calculadora de aseo: costos, márgenes, utilidades y PDF internos',
    'segmentos_gestionar' => 'Segmentos: crear, cambiar y pausar los propios (los de todos, solo administradores)',
    'referido_verificar' => 'Quién recomendó: verificar, dejar en conflicto o quitar el aliado que anotó otra persona',
    'atribucion_gestionar' => 'Campañas y resultados: crear y cambiar campañas y registrar, corregir o anular su gasto',
    'zonas_homologar' => 'Mapa de demanda: decir en qué barrio queda una zona que no está en el mapa (vale para todo el equipo y para Reportes)',
    'rutas_editar' => 'Rutas de avisos: cambiar la ruta de los barrios y su responsable, unir barrios repetidos y corregir su ubicación (vale para todo el equipo)',
    'rentabilidad_equipo' => 'Inteligencia inmobiliaria: ver los inmuebles sin avalúo catastral de todo el equipo y el resumen por consultor/a (sin esto, solo los suyos)',
    'destacados_administrar' => 'Promoción: activar solicitudes de destacado, asignar cupos por persona, liberar y marcar Premium',
    'promocion_ver_ip' => 'Promoción: ver IP y navegador en logs y actividad de portales',
    'pop_gestionar' => 'Material POP: crear y editar productos, ajustar existencias y registrar entregas',
    'pop_anular' => 'Material POP: anular entregas y archivar o reactivar productos',
    'pop_ver_costos' => 'Material POP: ver y editar precios y el valor del inventario',
    'redes_ver_inversion' => 'Redes sociales: ver la inversión en publicidad, el costo por clic y el CPM',
    'redes_sincronizar' => 'Redes sociales: sincronizar y conectar o desconectar YouTube y TikTok',
    'piezas_gestionar' => 'Banco de piezas: subir y editar piezas y vincular publicaciones',
    'piezas_archivar' => 'Banco de piezas: archivar y restaurar piezas',
    'fichas_gestionar' => 'Fichas de funcionarios: subir, reemplazar y quitar la imagen que llega a los clientes',
    'videos_editar' => 'Videos de inmuebles: cambiar el diseño de la portada y las imágenes de cierre',
    'videos_publicar_youtube' => 'Videos de inmuebles: publicar en el canal de YouTube de la empresa el video creado en el estudio o uno ya hecho',
    'banner_editar' => 'Banner y revista: cambiar el banner de los correos y el link de la revista',
    'contacto_gestionar' => 'Gestionar contacto: registrar y quitar bajas y pausas de publicidad (vale en todas las listas)',
    'campanas_enviar' => 'Envíos masivos: crear, enviar, pausar, reanudar, reintentar y cancelar',
    'campanas_eliminar' => 'Envíos masivos: eliminar envíos terminados o cancelados con su historial (además de enviar)',
    'plantillas_editar' => 'Plantillas de correo: crear, editar, duplicar y archivar',
    'plan_estrategico_editar' => 'Plan estratégico: crear, editar y eliminar gestiones, objetivos, metas, tareas y campañas',
    'reportes_pagar' => 'Reportes comerciales: marcar reportes y cuentas de cobro como pagados',
    'reportes_editar_valor' => 'Reportes comerciales: corregir el valor de reportes sin exportar',
    'reportes_crear_manual' => 'Reportes comerciales: crear reportes manuales para un funcionario',
    'avisos_pagar' => 'Reportes de avisos: marcar como pagados los reportes exportados',
    'avisos_eliminar' => 'Reportes de avisos: eliminar reportes no pagados (con motivo)',
    'reportes_gerenciales' => 'Reportes gerenciales: ver el enlace al tablero de reportes gerenciales (abre en otra pestaña)',
  ];

  /** Acciones que un cargo sin configurar no recibe por defecto: hay que marcarlas. */
  public const OPT_IN_ACTIONS = ['terreno_validar', 'calidad_captacion', 'calidad_mercadeo', 'atribucion_gestionar', 'referido_verificar', 'segmentos_gestionar', 'seguimiento_supervisar', 'ficha_cliente', 'calificacion_exceptuar', 'origen_corregir', 'recuperacion_registrar', 'pph_conjuntos', 'pph_revisar', 'contacto_gestionar', 'ofertas_compra', 'captacion_revisar', 'propietario_avisar', 'propietario_aprobar', 'venta_revisar', 'editar_actor', 'tarea_editar_datos', 'mercado_vista_completa', 'aseo_vista_interna', 'rentabilidad_equipo', 'zonas_homologar', 'rutas_editar', 'promocion_ver_ip', 'destacados_administrar', 'plan_estrategico_editar', 'pop_gestionar', 'pop_anular', 'pop_ver_costos', 'redes_ver_inversion', 'redes_sincronizar', 'piezas_gestionar', 'piezas_archivar', 'fichas_gestionar', 'videos_editar', 'videos_publicar_youtube', 'banner_editar', 'campanas_enviar', 'campanas_eliminar', 'plantillas_editar', 'reportes_pagar', 'reportes_editar_valor', 'reportes_crear_manual', 'avisos_pagar', 'avisos_eliminar', 'reportes_gerenciales', 'respuestas_guia_editar', 'inmueble_cambiar_estado', 'inmueble_ver_historial', 'inmueble_transferir', 'inmueble_despublicar', 'inmueble_actualizar', 'inmueble_publicar', 'calendario_crear_pasado', 'llamadas_eliminar', 'comisionista_verificar', 'descarte_aprobar', 'cotizacion_autorizar', 'inmueble_precio_atipico', 'inmueble_eliminar'];

  /**
   * Vistas que un cargo sin configurar no recibe por defecto: hay que marcarlas en Permisos. Los cargos con acceso total
   * administrativo las ven siempre.
   */
  public const OPT_IN_VIEWS = ['promocion', 'reportes_comerciales', 'calidad', 'captaciones_revisar', 'por_calificar'];

  /**
   * Subpestañas que un cargo sin configurar no recibe con su pestaña: hay que marcarlas en Permisos. Presupuesto y
   * resultado muestra metas y ejecución de todos (gerencia); cada persona ve las suyas en Mis ejecuciones y presupuestos.
   */
  public const OPT_IN_SUBVIEWS = ['reportes_comerciales' => ['presupuesto_resultado', 'videos_youtube', 'motivos_cierre'], 'inmuebles' => ['avisos_propietario', 'ventas_revisar', 'datos_tipo', 'calidad_captacion'], 'promocion' => ['atribucion', 'segmentos'], 'club_pph' => ['conjuntos', 'piloto'], 'notificaciones' => ['bajas']];

  public const SUBVIEWS = [
    'inmuebles' => [
      'publicos' => 'Inmuebles públicos',
      'pendientes' => 'Pendientes por publicar',
      'negocio_desistido' => 'Negocio desistido',
      'adelantados' => 'Códigos adelantados',
      'solicitudes_propietario' => 'Solicitudes del propietario',
      'avisos_propietario' => 'Avisos a propietarios',
      'ventas_revisar' => 'Ventas por revisar',
      'datos_tipo' => 'Lotes y datos por completar',
      'calidad_captacion' => 'Calidad de la captación',
      'precios_atipicos' => 'Precios atípicos por m²',
      'no_publicos' => 'Inmuebles no públicos',
      'todos' => 'Todos los inmuebles',
      'destacados' => 'Inmuebles destacados',
      'mis_solicitudes' => 'Mis solicitudes de destacado',
      'mis_inmuebles' => 'Mis inmuebles',
    ],
    'calendario' => [
      'mine' => 'Mi calendario',
      'team' => 'Calendario del equipo',
      'due' => 'Vencimientos',
    ],
    'herramientas' => [
      'simulador_ingreso_neto' => 'Simulador de ingreso neto del propietario',
      'ganancia_ocasional' => 'Calculadora de ganancia ocasional',
      'calculadora_mercado' => 'Calculadora de mercado',
      'calculadora_aseo' => 'Calculadora de aseo',
      'generador_utm' => 'Generador UTM',
      'plan_estrategico' => 'Plan estratégico',
      'calculadora_rentabilidad' => 'Inteligencia inmobiliaria: oportunidades de renta',
      'mapa_barrios' => 'Inteligencia inmobiliaria: mapa de cobertura',
    ],
    // Precaptación: el formulario, el listado del equipo y las de la persona son páginas propias (como Avisos en fachada).
    'precaptacion' => [
      'registrar' => 'Añadir precaptación',
      'listado' => 'Precaptaciones',
      'mias' => 'Mis precaptaciones',
    ],
    // Club PPH: el formulario de registro es su propia página (como Añadir precaptación); aliados y las páginas que antes
    // estaban en el menú menu-pph de WordPress.
    'club_pph' => [
      'registrar' => 'Registrar aliado',
      'aliados' => 'Aliados',
      'historial' => 'Historial de puntos',
      'premios' => 'Premios otorgados',
      'fondo' => 'Fondo PPH',
      'conjuntos' => 'Conjuntos por ubicar',
      'piloto' => 'Piloto de revisión',
    ],
    'reportes_comerciales' => [
      'mis_reportes' => 'Mis reportes',
      'reportes_consolidado' => 'Consolidado de reportes',
      'cuentas_cobro' => 'Cuentas de cobro',
      'mis_reportes_avisos' => 'Mis reportes de avisos',
      'reportes_avisos' => 'Reportes de avisos',
      'comisiones_arriendo' => 'Comisiones de arriendo',
      'presupuesto_resultado' => 'Presupuesto y resultado',
      'videos_youtube' => 'Videos en YouTube',
      'motivos_cierre' => 'Motivos de cierre y desistimiento',
    ],
    // Promoción (traída por fases de dashboard-marketing): cada subpestaña se agrega cuando ya funciona.
    'promocion' => [
      'analitica_web' => 'Analítica web',
      'actividad_portales' => 'Actividad de portales',
      'destacados_portales' => 'Destacados en portales',
      'dashboard_portales' => 'Dashboard portales',
      'material_pop' => 'Material POP',
      'redes_sociales' => 'Redes sociales',
      'atribucion' => 'Campañas y resultados',
      'segmentos' => 'Segmentos',
      'banco_piezas' => 'Banco de piezas',
      'fichas_funcionarios' => 'Fichas de funcionarios',
      'videos_inmuebles' => 'Videos de inmuebles',
      'banner_revista' => 'Banner y revista',
    ],
    // Notificaciones: el envío uno a uno, las campañas masivas (traídas de dashboard-marketing) y sus plantillas de correo.
    'notificaciones' => [
      'enviar_notificaciones' => 'Enviar notificaciones',
      'campanas' => 'Envíos masivos',
      'plantillas_correo' => 'Plantillas de correo',
      'bajas' => 'Bajas y pausas',
    ],
  ];

  /**
   * Grupos del menú cuyas subpestañas son pestañas propias (?tab=generador_utm, ?tab=analitica_web) y clave de la entrada
   * donde queda la subpestaña al normalizar.
   */
  public const TAB_GROUPS = [
    'herramientas' => 'herramienta',
    'promocion' => 'promocion_sub',
    'notificaciones' => 'notif_sub',
    'reportes_comerciales' => 'reporte_sub',
  ];

  /** Grupos del menú del encabezado, en el mismo orden, para la configuración de accesos. */
  public const VIEW_GROUPS = [
    'General' => ['inicio', 'calendario'],
    'Actividades comerciales' => ['llamadas', 'precaptacion', 'cotizaciones', 'estudios', 'mandatos', 'cierres', 'club_pph', 'anadir_aviso', 'actualizaciones', 'avisos', 'abiertos', 'mis_tickets', 'postergados', 'cerrados', 'seguimiento', 'captaciones_revisar', 'por_calificar', 'calidad', 'reportes_comerciales'],
    'Inventario' => ['inmuebles'],
    'Promoción' => ['promocion'],
    'Comunicación y herramientas' => ['notificaciones', 'herramientas'],
  ];

  /**
   * Pestañas con alcance configurable por cargo: [solo lo suyo, todo el equipo]. Por defecto cada cargo ve solo lo
   * suyo; el acceso total administrativo ve todo el equipo en todas.
   */
  public const SCOPED_VIEWS = [
    'inicio' => ['Solo sus tareas e indicadores', 'Indicadores de todo el equipo'],
    'calendario' => ['Solo sus vencimientos', 'Vencimientos de todo el equipo'],
    'llamadas' => ['Solo sus llamadas (asignadas o registradas por la persona)', 'Llamadas de todo el equipo'],
    'precaptacion' => ['Solo sus precaptaciones', 'Precaptaciones de todo el equipo'],
    'cotizaciones' => ['Solo sus cotizaciones', 'Cotizaciones de todo el equipo'],
    'estudios' => ['Solo sus estudios', 'Estudios de todo el equipo'],
    'mandatos' => ['Solo sus mandatos', 'Mandatos de todo el equipo'],
    'cierres' => ['Solo sus hojas de cierre', 'Hojas de cierre de todo el equipo'],
    'club_pph' => ['Solo sus aliados', 'Aliados de todo el equipo'],
    'seguimiento' => ['Solo las alertas de sus tareas', 'Alertas de todo el equipo'],
    'captaciones_revisar' => ['Solo las de sus tareas', 'Captaciones de todo el equipo'],
    'por_calificar' => ['Solo las de sus tareas', 'Búsquedas de todo el equipo'],
    'actualizaciones' => ['Solo sus inmuebles', 'Inmuebles de todo el equipo'],
    'avisos' => ['Solo sus avisos', 'Avisos de todo el equipo'],
    'abiertos' => ['Solo sus tareas', 'Tareas de todo el equipo'],
    'postergados' => ['Solo sus tareas', 'Tareas de todo el equipo'],
    'cerrados' => ['Solo sus tareas', 'Tareas de todo el equipo'],
    'inmuebles' => ['Solo los suyos en destacados, negocio desistido y avisos a propietarios (sin Todos los inmuebles)', 'Todo el equipo: destacados, negocio desistido, avisos a propietarios y Todos los inmuebles'],
    'notificaciones' => ['Solo sus contactos y su informe', 'Todos los destinatarios e informes'],
  ];

  /** Subpestañas de todo el equipo: solo las abre quien tiene el alcance «todo el equipo» de su pestaña (SCOPED_VIEWS). */
  public const TEAM_SUBVIEWS = ['inmuebles' => ['todos']];

  /** Alcance fijo de las pestañas y subpestañas que no se configura. */
  public const SCOPES = [
    'calendario.mine' => 'Su agenda',
    'calendario.team' => 'Agenda del equipo',
    'reportes_comerciales.mis_reportes' => 'Solo sus reportes',
    'reportes_comerciales.reportes_consolidado' => 'Reportes de todo el equipo',
    'reportes_comerciales.cuentas_cobro' => 'Cuentas de todo el equipo',
    'reportes_comerciales.mis_reportes_avisos' => 'Solo sus reportes de avisos',
    'reportes_comerciales.reportes_avisos' => 'Reportes de avisos de todo el equipo',
    'reportes_comerciales.comisiones_arriendo' => 'Primeros arriendos de todo el equipo',
    'reportes_comerciales.presupuesto_resultado' => 'Metas y ejecución de toda la empresa y de cada funcionario',
    'reportes_comerciales.videos_youtube' => 'Videos que publicó todo el equipo',
    'reportes_comerciales.motivos_cierre' => 'Tareas y estudios de todo el equipo',
    'anadir_aviso' => 'Formulario de registro',
    'mis_tickets' => 'Siempre sus tareas, también para administradores',
    'calidad' => 'Respuestas de los clientes de todo el equipo (gerencia y gerencia comercial), menos las de sus propias tareas',
    'todas' => 'Tareas de todo el equipo: solo con todo el equipo en Abiertas, Postergadas y Cerradas',
    'inmuebles.publicos' => 'Todo el inventario',
    'inmuebles.pendientes' => 'Todo el inventario',
    'inmuebles.no_publicos' => 'Todo el inventario',
    'inmuebles.todos' => 'Todo el inventario (solo con Inmuebles de todo el equipo)',
    'inmuebles.mis_solicitudes' => 'Sus solicitudes',
    'inmuebles.mis_inmuebles' => 'Solo sus inmuebles',
    'precaptacion.registrar' => 'Formulario de registro',
    'precaptacion.mias' => 'Siempre sus precaptaciones, también para administradores',
    'club_pph.registrar' => 'Formulario de registro',
  ];

  /**
   * Pestañas que no se marcan en Permisos: las ve quien tiene «todo el equipo» en todas sus pestañas de origen. Todas las
   * tareas junta Abiertas, Postergadas y Cerradas del equipo, así que solo la ve quien ya ve esas tres del equipo.
   */
  public const DERIVED_VIEWS = ['todas' => ['abiertos', 'postergados', 'cerrados']];

  /** Pestañas de tareas: ver todo el equipo en alguna permite abrir cualquier tarea comercial. */
  private const TASK_VIEWS = ['inicio', 'abiertos', 'postergados', 'cerrados'];

  /** Pestañas con la lista de tareas: sin "Ver detalle de la tarea" el cargo las ve pero no puede abrir ninguna. */
  public const TASK_LIST_VIEWS = ['abiertos', 'postergados', 'cerrados', 'mis_tickets', 'todas'];

  /**
   * Acciones separadas después de guardar permisos: un cargo guardado antes de que existieran conserva lo que ya podía
   * hacer (la acción o la vista de la que salieron, `view:`) hasta que se vuelvan a guardar sus permisos.
   */
  private const INHERITED_ACTIONS = [
    'tarea_agendar' => ['view:calendario'],
    'tarea_analisis' => ['ver_ticket'],
    'tarea_exportar' => ['view:abiertos', 'view:postergados', 'view:cerrados', 'view:mis_tickets'],
    'inmueble_multimedia' => ['ingresar_inmueble'],
    'inmueble_editar' => ['ingresar_inmueble'],
    'inmueble_eliminar_adelantado' => ['ingresar_inmueble'],
    'destacados_gestionar' => ['view:inmuebles'],
    'mandato_inmueble_arrendado' => ['mandato_crear'],
  ];

  /**
   * Subpestañas separadas después de guardar permisos: un cargo cuyas subpestañas se guardaron antes de que existieran
   * la recibe si tenía la acción de la que salió, hasta que se vuelvan a guardar sus permisos (`subviews_known`).
   */
  private const INHERITED_SUBVIEWS = [
    'club_pph.registrar' => 'pph_registrar',
    'inmuebles.adelantados' => 'ingresar_inmueble',
    // El Mapa de cobertura salió de Inteligencia inmobiliaria: lo recibe quien ya tenía Oportunidades de renta.
    'herramientas.mapa_barrios' => 'subview:calculadora_rentabilidad',
  ];

  /**
   * Páginas de entrada de Herramientas que agrupan herramientas (?tab=inteligencia_inmobiliaria): no tienen permiso propio,
   * las ve quien tenga alguna de las suyas.
   */
  public const TOOL_HUBS = ['inteligencia_inmobiliaria' => ['calculadora_rentabilidad', 'mapa_barrios']];

  /** Claves anteriores de las herramientas: los permisos guardados y los enlaces viejos siguen funcionando. */
  private const LEGACY_TOOLS = ['preaprobado' => 'simulador_ingreso_neto'];

  /**
   * Cada herramienta es su propia pestaña (?tab=simulador_ingreso_neto), igual que las vistas del panel inmobiliario;
   * "Herramientas" es solo el grupo del menú y el permiso. Devuelve la entrada con tab=herramientas y la herramienta en
   * `herramienta`. Acepta el formato anterior (?tab=herramientas&subtab=preaprobado). Hoy normaliza todos los grupos de
   * TAB_GROUPS (también Promoción); se conserva el nombre porque lo usan los dos controladores y las pruebas.
   * @param array<string,mixed> $input
   * @return array<string,mixed>
   */
  public static function normalizeToolTab(array $input): array
  {
    return self::normalizeTabGroup($input);
  }

  /**
   * ?tab=<subpestaña> de un grupo de TAB_GROUPS queda como tab=<grupo> y la subpestaña en su clave (herramienta,
   * promocion_sub). ?tab=<grupo>&subtab=<clave> también funciona.
   * @param array<string,mixed> $input
   * @return array<string,mixed>
   */
  public static function normalizeTabGroup(array $input): array
  {
    $tab = trim((string) ($input['tab'] ?? ''));
    foreach (self::TAB_GROUPS as $group => $key) {
      $legacy = $group === 'herramientas' ? self::LEGACY_TOOLS : [];
      if (isset(self::SUBVIEWS[$group][$tab]) || isset($legacy[$tab]) || ($group === 'herramientas' && isset(self::TOOL_HUBS[$tab]))) {
        $input[$key] = $legacy[$tab] ?? $tab;
        $input['tab'] = $group;
        return $input;
      }
      if ($tab === $group && trim((string) ($input[$key] ?? '')) === '') {
        $previous = trim((string) ($input['subtab'] ?? ''));
        $input[$key] = $legacy[$previous] ?? $previous;
        return $input;
      }
    }
    return $input;
  }

  /** Grupo de TAB_GROUPS al que pertenece una subpestaña, o '' si no es de ninguno. */
  public static function tabGroupOf(string $tab): string
  {
    foreach (array_keys(self::TAB_GROUPS) as $group) {
      if (isset(self::SUBVIEWS[$group][$tab])) {
        return $group;
      }
    }
    return '';
  }

  /** Vistas que recibe un cargo sin configuración guardada: todas menos las de OPT_IN_VIEWS. @return array<int,string> */
  public static function defaultViews(): array
  {
    return array_values(array_diff(array_keys(self::VIEWS), self::OPT_IN_VIEWS, array_keys(self::DERIVED_VIEWS)));
  }

  private Settings $settings;
  private Database $db;
  /** @var array<int,string> */
  private array $defaultAdminCargos;

  /** @param array<int,string> $adminCargos */
  public function __construct(Settings $settings, Database $db, array $adminCargos)
  {
    $this->settings = $settings;
    $this->db = $db;
    $this->defaultAdminCargos = $this->sanitizeCargoIds($adminCargos);
  }

  public function canManage(): bool
  {
    return in_array(Auth::userCargo(), $this->adminCargoIds(), true);
  }

  /** Si el cargo ve la información de todo el equipo en esa pestaña o solo la suya. */
  public function canSeeAll(string $view): bool
  {
    // Mis tareas es siempre personal, también para administradores (SCOPES['mis_tickets']).
    if ($view === 'mis_tickets') {
      return false;
    }
    if (isset(self::DERIVED_VIEWS[$view])) {
      return $this->canView($view);
    }
    if ($this->canManage()) {
      return true;
    }
    if (!isset(self::SCOPED_VIEWS[$view]) || !$this->canView($view)) {
      return false;
    }
    $cargo = Auth::userCargo();
    return in_array($view, $this->permissions()[$cargo]['scope_all'] ?? [], true);
  }

  /**
   * Alcance de esta petición: Mi portafolio (?portafolio=1) muestra solo lo de la persona aunque su cargo vea todo el
   * equipo. El parámetro únicamente reduce lo visible; nunca da acceso a más.
   * @param array<string,mixed> $input
   */
  public function seesTeam(string $view, array $input): bool
  {
    return $this->canSeeAll($view) && (string) ($input['portafolio'] ?? '') !== '1';
  }

  /** Abrir, editar o vincular una tarea de otro funcionario requiere ver todo el equipo en alguna pestaña de tareas. */
  public function canSeeAllTasks(): bool
  {
    foreach (self::TASK_VIEWS as $view) {
      if ($this->canSeeAll($view)) {
        return true;
      }
    }
    return false;
  }

  public function canView(string $view): bool
  {
    if (!array_key_exists($view, self::VIEWS)) {
      return false;
    }
    if (isset(self::DERIVED_VIEWS[$view])) {
      foreach (self::DERIVED_VIEWS[$view] as $source) {
        if (!$this->canSeeAll($source)) {
          return false;
        }
      }
      return true;
    }
    if ($this->canManage()) {
      return true;
    }
    if (!in_array($view, $this->allowed('views', self::defaultViews()), true)) {
      return false;
    }
    return !isset(self::SUBVIEWS[$view]) || $this->allowedSubviews($view) !== [];
  }

  /** @return array<int,string> */
  public function allowedSubviews(string $view): array
  {
    $defaults = array_keys(self::SUBVIEWS[$view] ?? []);
    if ($this->canManage()) {
      return $defaults;
    }
    $permissions = $this->permissions();
    $allowed = $permissions[Auth::userCargo()]['subviews'][$view] ?? self::defaultSubviews($view);
    // Todos los inmuebles es todo el inventario: solo para quien ve Inmuebles de todo el equipo.
    // (Se mira el alcance guardado y no canSeeAll, que pasa por canView y volvería aquí.)
    if ($view === 'inmuebles' && !in_array('inmuebles', $permissions[Auth::userCargo()]['scope_all'] ?? [], true)) {
      $allowed = array_values(array_diff($allowed, self::TEAM_SUBVIEWS['inmuebles']));
    }
    return $allowed;
  }

  /** Subpestañas que recibe un cargo sin configurar: todas menos las que hay que marcar (OPT_IN_SUBVIEWS). @return array<int,string> */
  public static function defaultSubviews(string $view): array
  {
    return array_values(array_diff(array_keys(self::SUBVIEWS[$view] ?? []), self::OPT_IN_SUBVIEWS[$view] ?? []));
  }

  public function canSubview(string $view, string $subview): bool
  {
    if ($view === 'herramientas' && isset(self::TOOL_HUBS[$subview])) {
      foreach (self::TOOL_HUBS[$subview] as $tool) {
        if ($this->canSubview($view, $tool)) return true;
      }
      return false;
    }
    // En prueba no debe salir en el menú de los demás, tampoco en el de los administradores.
    if ($view === 'promocion' && $subview === 'segmentos' && !ModuleActivation::includes(Auth::employeeId(), ModuleActivation::scope($this->settings, ModuleActivation::SEGMENTS))) return false;
    if ($view === 'inmuebles' && $subview === 'calidad_captacion' && !ModuleActivation::includes(Auth::employeeId(), ModuleActivation::scope($this->settings, ModuleActivation::CAPTATION_QUALITY))) return false;
    if ($view === 'inmuebles' && $subview === 'datos_tipo' && !ModuleActivation::includes(Auth::employeeId(), ModuleActivation::scope($this->settings, ModuleActivation::PROPERTY_DATA))) return false;
    return $this->canView($view) && in_array($subview, $this->allowedSubviews($view), true);
  }

  /** Resolve the default subtab and reject explicitly denied subtabs before querying data.
   * @param array<string,mixed> $input
   * @return array<string,mixed>
   */
  public function resolveNavigation(string $view, array $input): array
  {
    if (!isset(self::SUBVIEWS[$view])) {
      return $input;
    }
    $key = $view === 'inmuebles' ? 'property_subtab' : (self::TAB_GROUPS[$view] ?? 'subtab');
    $requested = trim((string) ($input[$key] ?? ($view === 'inmuebles' ? ($input['subtab'] ?? '') : '')));
    $allowed = $this->allowedSubviews($view);
    if ($requested === '') {
      $preferred = $view === 'inmuebles' ? ($this->canManage() ? 'publicos' : 'mis_inmuebles') : 'mine';
      if ($view === 'precaptacion') {
        // Enlaces de antes: ?abrir=registrar abría el formulario y ?portafolio=1 era Mis precaptaciones.
        $preferred = (string) ($input['abrir'] ?? '') === 'registrar' ? 'registrar'
          : ((string) ($input['portafolio'] ?? '') !== '1' && $this->canSeeAll('precaptacion') ? 'listado' : 'mias');
      }
      if ($view === 'club_pph') {
        // Registrar › Club PPH de antes (?abrir=registrar) abre el formulario; si no, la primera sección de consulta.
        $sections = array_values(array_diff($allowed, ['registrar']));
        $preferred = (string) ($input['abrir'] ?? '') === 'registrar' || $sections === [] ? 'registrar' : $sections[0];
      }
      $requested = in_array($preferred, $allowed, true) ? $preferred : ($allowed[0] ?? '');
    }
    if (!$this->canSubview($view, $requested)) {
      throw new \RuntimeException('No tienes permiso para entrar a esta subpestaña.');
    }
    $input[$key] = $requested;
    return $input;
  }

  public function userCargoName(): string
  {
    $table = $this->db->table('jet_cct_cargos');
    return trim((string) $this->db->getVar(
      "SELECT `nombre_cargo` FROM `{$table}` WHERE `_ID` = ? LIMIT 1",
      [Auth::userCargo()]
    ));
  }

  public function canAct(string $action): bool
  {
    if ($action === 'eliminar_notificacion') {
      return $this->canManage();
    }
    if (!array_key_exists($action, self::ACTIONS)) {
      return false;
    }
    if ($this->canManage()) {
      return true;
    }
    return in_array($action, $this->allowed('actions', array_values(array_diff(array_keys(self::ACTIONS), self::OPT_IN_ACTIONS))), true);
  }

  /**
   * Si un cargo (no el de la sesión) tiene la acción: lo usan los procesos sin sesión, como el agente de destacados, que
   * no toma los cupos de quien activa los destacados. Misma regla que canAct.
   */
  public function cargoCanAct(string $cargo, string $action): bool
  {
    $cargo = trim($cargo);
    if ($cargo === '' || !array_key_exists($action, self::ACTIONS)) {
      return false;
    }
    if (in_array($cargo, $this->adminCargoIds(), true)) {
      return true;
    }
    $permissions = $this->permissions();
    if (!isset($permissions[$cargo])) {
      return !in_array($action, self::OPT_IN_ACTIONS, true);
    }
    return in_array($action, $permissions[$cargo]['actions'], true);
  }

  /** @return array<string,array{views:array<int,string>,actions:array<int,string>,subviews:array<string,array<int,string>>,scope_all:array<int,string>,actions_known:array<int,string>,subviews_known:array<int,string>}> */
  public function permissions(): array
  {
    $raw = $this->settings->get('commercial_permissions', []);
    return is_array($raw) ? $this->sanitize($raw) : [];
  }

  /** @return array<int,string> */
  public function adminCargoIds(): array
  {
    $raw = $this->settings->get('commercial_admin_cargos', null);
    if (is_array($raw)) {
      $ids = $this->sanitizeCargoIds($raw);
      if ($ids !== []) {
        return $ids;
      }
    }
    return $this->defaultAdminCargos;
  }

  /** @param array<string,mixed> $raw @param array<int|string,mixed> $adminCargos */
  public function save(array $raw, array $adminCargos): void
  {
    if (!$this->canManage()) {
      throw new \RuntimeException('No tienes permisos para cambiar esta configuración.');
    }
    $adminCargoIds = $this->sanitizeCargoIds($adminCargos);
    if ($adminCargoIds === []) {
      throw new \InvalidArgumentException('Selecciona al menos un cargo con acceso total para no dejar el panel sin administradores.');
    }
    // Lo guardado desde el formulario ya decidió cada acción del catálogo actual: ninguna se hereda después.
    foreach ($raw as $cargo => $definition) {
      if (is_array($definition)) {
        $raw[$cargo]['actions_known'] = array_keys(self::ACTIONS);
        $raw[$cargo]['subviews_known'] = array_keys(self::INHERITED_SUBVIEWS);
      }
    }
    $this->settings->set('commercial_permissions', $this->sanitize($raw), Auth::userId());
    $this->settings->set('commercial_admin_cargos', $adminCargoIds, Auth::userId());
    $this->settings->refresh();
  }

  /** Cargos que llenan el reporte comercial al cerrar eventos (Permisos › Acciones › Calendario). @return array<int,string> */
  public function reportCargoIds(): array
  {
    try {
      return \SCM\Commercial\Calendar\CalendarCommercialReport::cargoIds($this->db);
    } catch (\Throwable $exception) {
      error_log('[commercial-permissions] cargos del reporte: ' . $exception->getMessage());
      return [];
    }
  }

  /**
   * Guarda los cargos marcados en Permisos. Los cargos sin funcionarios activos no salen en el formulario: se conservan.
   * @param array<int|string,mixed> $checked
   */
  public function saveReportCargoIds(array $checked): void
  {
    if (!$this->canManage()) {
      throw new \RuntimeException('No tienes permisos para cambiar esta configuración.');
    }
    $shown = array_column($this->cargoOptions(), 'id');
    $kept = array_diff($this->reportCargoIds(), $shown);
    $marked = array_intersect($this->sanitizeCargoIds($checked), $shown);
    $author = trim(Auth::employeeId()) !== '' ? trim(Auth::employeeId()) : (string) Auth::userId();
    \SCM\Commercial\Calendar\CalendarCommercialReport::saveCargoIds($this->db, array_merge($kept, $marked), $author);
  }

  /** @return array<int,array{id:string,name:string,total:int}> */
  public function cargoOptions(): array
  {
    $funcionarios = $this->db->table('jet_cct_funcionarios');
    $cargos = $this->db->table('jet_cct_cargos');
    $rows = $this->db->getResults(
      "SELECT TRIM(COALESCE(f.`id_cargo`, '')) AS id,
              COALESCE(NULLIF(TRIM(c.`nombre_cargo`), ''), CONCAT('Cargo ', f.`id_cargo`)) AS name,
              COUNT(*) AS total
         FROM `{$funcionarios}` f
         LEFT JOIN `{$cargos}` c ON CAST(c.`_ID` AS CHAR) = TRIM(f.`id_cargo`)
        WHERE f.`activo` = 'Si' AND TRIM(COALESCE(f.`id_cargo`, '')) <> ''
        GROUP BY TRIM(f.`id_cargo`), c.`nombre_cargo`
        ORDER BY name ASC"
    );

    return array_map(static fn(array $row): array => [
      'id' => (string) ($row['id'] ?? ''),
      'name' => (string) ($row['name'] ?? ''),
      'total' => (int) ($row['total'] ?? 0),
    ], $rows);
  }

  /** @return array<int,string> */
  private function allowed(string $type, array $defaults): array
  {
    $cargo = Auth::userCargo();
    $permissions = $this->permissions();
    if ($cargo === '' || !isset($permissions[$cargo])) {
      return $defaults;
    }
    $values = $permissions[$cargo][$type] ?? [];
    return array_values($values);
  }

  /** @param array<string,mixed> $raw @return array<string,array{views:array<int,string>,actions:array<int,string>,subviews:array<string,array<int,string>>,scope_all:array<int,string>,actions_known:array<int,string>,subviews_known:array<int,string>}> */
  private function sanitize(array $raw): array
  {
    $out = [];
    foreach ($raw as $cargo => $definition) {
      $cargo = trim((string) $cargo);
      if ($cargo === '' || !is_array($definition)) {
        continue;
      }
      $out[$cargo] = [
        'views' => array_values(array_intersect(array_diff(array_keys(self::VIEWS), array_keys(self::DERIVED_VIEWS)), array_map('strval', (array) ($definition['views'] ?? [])))),
        'actions' => array_values(array_intersect(array_keys(self::ACTIONS), array_map('strval', (array) ($definition['actions'] ?? [])))),
        'subviews' => [],
        'scope_all' => [],
        'actions_known' => [],
        'subviews_known' => [],
      ];
      $known = array_values(array_intersect(array_keys(self::ACTIONS), array_map('strval', (array) ($definition['actions_known'] ?? []))));
      $out[$cargo]['actions_known'] = $known;
      foreach (self::INHERITED_ACTIONS as $action => $sources) {
        if (in_array($action, $known, true) || in_array($action, $out[$cargo]['actions'], true)) {
          continue;
        }
        foreach ($sources as $source) {
          $granted = str_starts_with($source, 'view:')
            ? in_array(substr($source, 5), $out[$cargo]['views'], true)
            : in_array($source, $out[$cargo]['actions'], true);
          if ($granted) {
            $out[$cargo]['actions'][] = $action;
            break;
          }
        }
      }
      // El formulario envía scope[vista] = own|all; lo guardado es la lista scope_all.
      $scopeAll = is_array($definition['scope'] ?? null)
        ? array_keys(array_filter($definition['scope'], static fn($value): bool => $value === 'all'))
        : (array) ($definition['scope_all'] ?? []);
      $out[$cargo]['scope_all'] = array_values(array_intersect(array_keys(self::SCOPED_VIEWS), array_map('strval', $scopeAll)));
      foreach (self::SUBVIEWS as $view => $subviews) {
        // Existing configurations inherit their parent permission until subviews are saved.
        $configured = is_array($definition['subviews'] ?? null) && array_key_exists($view, $definition['subviews']);
        $out[$cargo]['subviews'][$view] = $configured
          ? array_values(array_intersect(array_keys($subviews), array_map(static fn($key): string => self::LEGACY_TOOLS[(string) $key] ?? (string) $key, (array) $definition['subviews'][$view])))
          : self::defaultSubviews($view);
      }
      $subviewsKnown = array_values(array_intersect(array_keys(self::INHERITED_SUBVIEWS), array_map('strval', (array) ($definition['subviews_known'] ?? []))));
      foreach (self::INHERITED_SUBVIEWS as $key => $action) {
        [$view, $subview] = explode('.', $key, 2);
        // 'subview:<clave>' hereda de otra subpestaña de la misma vista; si no, de la acción.
        $source = str_starts_with($action, 'subview:') ? in_array(substr($action, 8), $out[$cargo]['subviews'][$view], true) : in_array($action, $out[$cargo]['actions'], true);
        if (!in_array($key, $subviewsKnown, true) && !in_array($subview, $out[$cargo]['subviews'][$view], true) && $source) {
          array_unshift($out[$cargo]['subviews'][$view], $subview);
        }
      }
      $out[$cargo]['subviews_known'] = $subviewsKnown;
    }
    return $out;
  }

  /** @param array<int|string,mixed> $ids @return array<int,string> */
  private function sanitizeCargoIds(array $ids): array
  {
    return array_values(array_unique(array_filter(array_map(
      static fn($id): string => trim((string) $id),
      $ids
    ), static fn(string $id): bool => $id !== '')));
  }

}
