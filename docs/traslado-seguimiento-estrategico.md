# Respuesta: traslado de Seguimiento de los Objetivos Estratégicos

Responde «Traslado 01» y «Traslado 02» del 27 de diciembre de 2026. **No se trasladó nada**: los documentos piden acordar antes y no autorizan la migración. El código de Gestión Financiera solo se leyó.

## Qué hay hoy

| | |
|---|---|
| Entradas de origen | Consultores, Inteligencia de Mercados, Supervisión y Objetivos estratégicos (`DashboardSidebarMenuBuilder.php`) |
| Punto de entrada en Comercial | El botón **Plan estratégico** del encabezado, que ya existe con gestiones, objetivos, metas, tareas y campañas (`src/Commercial/Strategy`) |
| Identidad | Los dos sistemas usan el `id_empleado` de Funcionarios. Comercial ya firma enlaces de 10 minutos para Reportes; no se pasan claves en la dirección |
| Permisos | Comercial valida en el servidor cada vista, acción y descarga, por cargo |
| Entorno de prueba | Copia local con datos ficticios de los dos paneles, la API y Reportes. Gestión Financiera no está montada ahí |

## Por bloque

| Bloque | Disponible y reutilizable | Cambio necesario | Dependencia | Responsable | Cómo se devuelve |
|---|---|---|---|---|---|
| Consultores | Alcance por persona, PDF con membrete, sesión | Traer evaluaciones guardadas con sus versiones | Tabla `finanzas_informe_asesor_mes` | Los dos equipos | El origen queda en lectura |
| Demanda 2.1 a 2.4 | Todas las cifras ya salen de la API | Ninguno de cálculo; mover las pantallas | API de Reportes | Comercial | Volver al enlace anterior |
| Oferta 3.1 Inventario | `reportes/oferta/cobertura` y `reportes/captaciones/calidad` | Mover las pantallas | Metas, en Financiera | Los dos equipos | Volver al enlace anterior |
| Oferta 3.2 Necesidades | Mapa de demanda y cobertura | Guardar la referencia de la necesidad de origen | Definir su identificador | Gerencia | No reemplaza nada |
| Oferta 3.3 Captación y fidelización | Club PPH, red de referidos y segmentos | Ninguno; beneficios sigue en pausa | Decisión de Gerencia | Comercial | — |
| Oferta 3.4 Valoración | Calculadora de mercado, muestras por m² y excepciones de precio | Ninguno | Regla de comparación por decidir | Gerencia | — |
| Acciones de Mercadeo | Avisos a propietarios y avisos por resolver | Pasar el tablero de promoción y sus casos | Tabla `finanzas_promocion_control` | Los dos equipos | Copia del contenido por área antes de moverlo |
| Objetivos estratégicos | — | Se queda con acceso propio: muestra presupuesto | Permiso por área | Financiera | — |
| Supervisión | Alcance de equipo | Mantener sus restricciones | — | Financiera | — |

## Lo que hay que resolver antes de leer en paralelo

1. **Se escribe al consultar.** Abrir el tablero de promoción crea su fila si no existe y, en vivo, guarda el corte del día (`PromotionBoard::__construct` y `run`). Dos sistemas abiertos a la vez guardarían dos veces. Primero hay que separar leer de guardar.
2. **Todo el tablero está en un solo campo por área** (`contenido`). Dos personas en sistemas distintos podrían pisarse. Mientras dure el paso debe haber **un solo sistema que escriba**.
3. **Quién manda en cada dato.** Propuesta: Comercial, en inmuebles, tareas, personas, campañas y envíos; Reportes, en todos los cálculos; Financiera, en presupuestos, metas, recaudos y compensación.
4. **Un solo emisor.** Los mensajes a clientes y propietarios salen únicamente de Comercial.

## Orden propuesto

1. Cerrar Demanda: activar en Comercial la ficha del cliente y el cierre de ventas. Sin eso las causas seguirán vacías.
2. Prueba de solo lectura: una pantalla de Demanda dentro del Plan estratégico, con datos de la API y la copia de prueba.
3. Gerencia compara las dos pantallas con el mismo corte, área, persona y línea.
4. Pasar una entrada por vez, con copia recuperable y conteos antes y después. Repetir el paso no debe duplicar filas.
5. Redirigir el enlace anterior solo cuando sean iguales. El origen no se borra.

## Pruebas pedidas

| Prueba | Estado |
|---|---|
| Consultor propio y acceso ajeno negado, también en PDF y direcciones directas | Se cumple en Comercial. En lo trasladado se prueba cuando exista |
| Una persona con varios papeles no se repite en una campaña | Se cumple: la red de referidos une por documento o vínculo comprobado |
| Una baja vale en todas las listas | Se cumple (Bajas de publicidad) |
| Crespo 108352: no compararlo consigo mismo ni estimar sin parecidos | Se cumple. Con la copia del 9 de diciembre tiene 360 m² y no hay otro apartamento público en Crespo entre 288 y 432 m²: 0. Las muestras del valor por m² (en prueba) lo avisan; el promedio de la revisión al publicar sí mira otras áreas |
| UTM, Envíos masivos y Campañas en un solo catálogo | Se cumple: el catálogo es Promoción › Campañas y resultados. Las campañas pasadas de Esencia no se reasignan por fecha |

## Lo que falta decidir

- Quién coordina el traslado por cada lado y qué día se hace la prueba de lectura.
- Si Oferta queda con las cuatro entradas del documento 02, que reemplaza las siete del 01.
- Si las metas siguen editándose solo en Gestión Financiera.
