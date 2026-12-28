# 7. Estado real

Al 27 de diciembre de 2026.

## Terminado

- Las fases 1 a 42 están en el servidor, en el panel y en Reportes (API 1.51.0).
- Los 23 módulos de Activación están en prueba con una sola persona: comprobado en producción ese día. Nadie más los ve todavía.

## Probado y no probado

| Nivel | Qué cubre |
|---|---|
| **Probado de forma automática** | Reglas y cálculos de todos los módulos nuevos |
| **Recorrido en la copia local** | Fases 5 a 7 y 13 a 36, con datos ficticios |
| **Medido con datos reales** | Fases 37 a 41, con la copia del 9 de diciembre |
| **Mirado en producción** | Cada fase al instalarla, sin guardar nada |
| **Usado de verdad** | Solo un informe al propietario, enviado a una persona del equipo |
| **Sin probar** | El uso diario del equipo, el envío real de cada mensaje, muchas personas a la vez y la conexión de Gestión Financiera |

## Límites que no son errores

- Lo que no se registró antes no se puede recuperar: los traslados viejos sin historial, los portales antes del 30 de julio de 2026 y la calidad de las captaciones anteriores al 27 de diciembre.
- Las pérdidas de venta no tienen causa hasta que se active «Cierre de ventas».
- Los ingresos recuperados dicen «pendiente» hasta que Gestión Financiera entregue los cobros.
- Con la revisión de publicidad activa y sin autorizaciones registradas, no sale ninguna publicidad.
- Un barrio sin ruta todavía impide registrar el inmueble. El documento pedía crear una tarea para asignarla.

## Requiere corrección

Salieron al documentar. Tres se corrigieron en la fase 42 ([resumen](1-resumen.md)) y los cuatro de prioridad alta, del 2 al 5, el 27 de diciembre (abajo). Quedan 14:

| # | Qué pasa | Dónde | Prioridad |
|---|---|---|---|
| 1 | Muchas rutas antiguas de la API de Reportes responden sin clave. Antes de cerrarlas hay que identificar quién las usa | `reportes/backend/index.php` | Crítica |
| 6 | Los plazos propios de Recaptación y de «Arriendo o venta» no se usan: toma los de Captación y Arriendo | `CommercialSlaService.php:166` | Media |
| 7 | Un retoque «Arrendado» o «Vendido» despublica sin el permiso de despublicar y sin avisar al propietario | `CommercialSignService.php:357` | Media |
| 8 | Si no se pudo pegar un aviso, el inmueble queda como si el propietario no quisiera aviso | `CommercialSignService.php:341` | Media |
| 9 | En fincas, el formulario muestra dos valores por m²: uno por el terreno y otro por lo construido | `PropertyChecks.php:88` | Media |
| 10 | El banner queda en uso al subirlo, antes de pulsar Guardar | `CommercialSettingsService.php:836` | Media |
| 11 | Si se atrasa la cola, los envíos masivos atrasados quedan todos a la misma hora | `CampaignEngine::holdOutsideHours` | Media |
| 12 | Dos aliados del Club registrados a la vez podrían quedar con la misma tarjeta | `ClubPphService.php:531` | Media |
| 13 | Inicio dice «60 días» fijo, aunque el plazo se cambia en Configuración | `CommercialDashboardView.php:2179` | Baja |
| 14 | El video dice «opcional», pero publicar lo exige | `CommercialPropertyMediaView.php:43` | Baja |
| 15 | El enlace a Reportes del Plan estratégico no firma quién entra | `StrategicPlanView.php:71` | Baja |
| 16 | `CommercialPropertyBuildingTest` tiene dos errores desde antes de estas fases | `tests/Unit` | Baja |
| 17 | En celular, Mis tareas, el registro de Avisos en fachada y Mis solicitudes de destacado se corren hacia los lados | Comprobado en la copia local | Baja |
| 18 | 17 revisiones de navegador están desactualizadas desde antes de estas fases | `tools/check-*.cjs` | Media |

Los números 6 a 15 salen de leer el código: falta comprobarlos en pantalla antes de corregirlos.

### Corregidos el 27 de diciembre

Tienen prueba automática y se recorrieron en la copia local.

| # | Qué pasaba | Cómo quedó |
|---|---|---|
| 2 | En Todas las tareas y en Mis tareas › Todas una vencida salía «0 / 30 días · OK» | Muestran el mismo plazo que Abiertas, y el filtro «¿Va a tiempo?» también funciona ahí. Lo cerrado y lo postergado no sale vencido |
| 3 | Al responder se podía cambiar el estado sin el permiso | Sin el permiso «Cambiar el estado comercial de la tarea» no sale la lista. Si se pide por fuera, se rechaza antes de guardar la respuesta o escribirle al cliente |
| 4 | Un inmueble podía pasar a Público sin las revisiones | Al elegir Público en Cambiar estado se abre Publicar inmueble, con sus revisiones. También si se cae un cierre. Pide el permiso de publicar |
| 5 | Pagar los reportes en el Consolidado no cerraba su cuenta de cobro | La cuenta queda pagada cuando están pagados todos sus reportes. Las cuentas que ya habían quedado así antes no cambian solas: se marcan en Reportes › Cuentas de cobro |

**Por confirmar con el negocio:** en el simulador de ingreso neto, con algunas pólizas la prima del canon podría descontarse dos veces (`CommercialNetIncomeSimulator.php:107`). Hay que compararlo con un caso real antes de cambiarlo.

## Riesgos

| Riesgo | Qué hacer |
|---|---|
| Activar todos los módulos a la vez | Activarlos de a uno, con una semana entre los que cambian el trabajo diario |
| Activar la revisión de publicidad sin autorizaciones | Registrar primero las autorizaciones con su prueba |
| Activar excepciones de precio con el rango de hoy | Esperar a que gerencia decida: 588 de 1.051 precios quedarían fuera del rango |
| Decidir ventas por revisar sin comprobar | Cambia las metas: hacerlo solo con soporte |
| Cambiar rutas en producción para probar | Vale para todo el equipo: probar en la copia local |
| Una regla que se cambia en un solo proyecto | Seguir la tabla de copias de [procesos y lógica](2-procesos-y-logica.md) |
| Claves que quedaron a la vista mientras se instalaba | Cambiar la del servidor y la de la base que usa Reportes |

## Configuración que falta

Está en [Qué debo activar o crear](8-que-activar-o-crear.md).
