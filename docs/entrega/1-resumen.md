# 1. Resumen

## En pocas palabras

Se hicieron 41 fases de construcción y una de cierre. Todas están instaladas en el servidor. Casi todo lo que cambia el trabajo del equipo está **en prueba**: lo ve una sola persona hasta que se active.

| Proyecto | Creados | Modificados | Eliminados | Versión |
|---|---|---|---|---|
| Dashboard Comercial | 189 | 144 | 0 | `main` |
| Reportes, API | 76 | 28 | 0 | De 1.16 a 1.51.0 |
| Reportes, pantallas | 36 | 15 | 0 | `main` |

La lista completa está en el [anexo](anexo-archivos.md). Las cuentas van desde el 21 de diciembre e incluyen los ajustes de destacados del día 22.

## Fases

| Fase | Qué se hizo | Dónde se ve | Estado |
|---|---|---|---|
| 1 | Historial de precio y características, urgencia «Por confirmar» y modalidad de captación | Inmuebles, Llamadas | Activa |
| 2 | Ficha del cliente con historial | Tarea | Activa, con permiso |
| 3 | Origen y canal separados del medio | Tarea y Reportes | Activa, con permiso |
| 4 | Oferta que había al pedir, seguimiento y ofertas de compra | Tarea de venta y Reportes | Activa, con permiso |
| 5 | Avisos a propietarios | Inmuebles | En prueba |
| 6 | Captaciones por revisar | Seguimiento | En prueba |
| 7 | Cupos de portales y metas con versiones | Reportes | Activa |
| 8 | Cifras del informe al propietario | API | Activa |
| 9 | Informe al propietario con sus respuestas y calificación | Enlace del propietario | En prueba |
| 10 | Cierres y retomas; cierre de ventas | Tarea y Reportes | Arriendo activo, venta en prueba |
| 11 | Mapa oficial y valor contratado por m² | Reportes | Activa |
| 12 | Se unió a la 19 | — | — |
| 13 | Correcciones del mapa, muestras y comisionistas | Mapa, Precios atípicos | Activa |
| 14 | Aprobación del informe y revisión a los 15 días | Inmuebles | En prueba |
| 15 | Ventas por revisar, retomas y motivos con soporte | Inmuebles y Tarea | Lista con permiso; soporte en prueba |
| 16 | Comisionistas | Llamadas y Tarea | En prueba |
| 17 | Búsquedas por calificar | Seguimiento | En prueba |
| 18 | Mapa de demanda | Mapa de cobertura | En prueba |
| 19 | Campañas y resultados | Promoción | En prueba |
| 20 y 21 | Rutas en el mapa y cómo va cada ruta | Mapa de cobertura | En prueba |
| 22 | Avisos por resolver | Avisos en fachada | En prueba |
| 23 | Aviso que vio el cliente e historial de cada aviso | Llamadas y Avisos | Pregunta en prueba; historial activo |
| 24 | Rendimiento de los avisos | API | Activa |
| 25 | Recuperaciones de Mercadeo | Tarea | En prueba |
| 26 | Ficha del Club PPH y conjuntos por ubicar | Club PPH | En prueba |
| 27 | Bajas y pausas de publicidad | Notificaciones | En prueba; lo registrado vale para todos |
| 28 | Revisión antes de enviar y solicitudes de datos | Notificaciones | En prueba; el horario de ley vale para todos |
| 29 | Piloto del Club y revista Esencia | Club PPH | En prueba |
| 30 | Red de referidos | Reportes | Activa |
| 31 | Segmentos | Promoción | En prueba |
| 32 | El inmueble correcto en fichas y botones | Los dos paneles | Activa |
| 33 | Lotes y datos por tipo | Inmuebles | En prueba |
| 34 | Avisos al llenar el inmueble | Formulario del inmueble | En prueba |
| 35 | Excepciones de precio | Publicar y Precios atípicos | En prueba |
| 36 | Calidad de la captación | Inmuebles | En prueba |
| 37 | Amoblado al cierre | API y Reportes | Activa |
| 38 | Ventas con su publicación y su soporte | API | Activa |
| 39 y 40 | Historia del inmueble antes del retiro | API | Activa |
| 41 | Demanda validada y respuesta sobre el traslado | API y documento | Activa |
| 42 | Documentación, guía y prueba completa | Esta carpeta | Hecha |

## Errores corregidos

| Error | Consecuencia | Fase |
|---|---|---|
| El código de un inmueble podía ser el número interno de otro | La ficha o un botón podían usar otro inmueble | 32 |
| El historial unía casos por un número de contrato equivocado | Salían casos de otros inmuebles, también en el portal del propietario y en el bot | 32 |
| El fondo del Club y las cotizaciones entregaban datos personales sin sesión | Cualquiera con la dirección podía verlos | 26 y 27 |
| El mapa no respetaba los filtros | Con solo Venta salían datos de arriendo | 13 |
| Un precio exactamente 15 % por debajo se frenaba | No se podía publicar aunque cumplía | 35 |
| Un aviso puesto sin fecha se daba por al día | Los vencidos se veían menos de lo que son | 22 |
| La venta de enero salía en 12 y no en 11 | Se leía una llamada vieja | 18 |
| Con un solo mes del rango, la demanda sumaba el año completo | Salían 28 búsquedas de más | 41 |
| Guardar Banner y revista borraba la imagen del acta | Los correos de recibo quedaban sin ella | 42 |
| Un envío masivo iniciado tarde juntaba lotes a las 7:00 | Podía pasar del máximo diario | 42 |
| «Ver ficha» de la Calculadora de mercado mandaba el número interno | Podía abrir otro inmueble | 42 |
| Los documentos y las pruebas de Reportes se podían abrir desde internet | Cualquiera con la dirección podía leerlos | 42 |

## Optimizaciones

- Buscar barrios en el texto es cinco veces más rápido (fase 18).
- Las cifras de 35 segundos de la historia de ventas bajaron a unos 4, con los mismos resultados (fase 40).
- Los segmentos responden en 1,5 segundos (fase 31).
- Campañas y rendimiento de avisos tardan de 10 a 17 segundos la primera vez y menos de un segundo después, porque se guardan un rato.
