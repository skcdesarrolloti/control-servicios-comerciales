# 7. Estado real

Al 30 de diciembre de 2026.

## Terminado

- Las fases 1 a 42 están en el servidor, en el panel y en Reportes (API 1.51.0).
- Lo pedido después de las 42 fases está en el código y en prueba: presupuesto y búsqueda de la llamada, descartes con motivo y aprobación, quién recomendó cada caso y publicaciones con referencia propia. En Reportes, API 1.52.0 a 1.54.0: **sus archivos se suben a mano**.
- Gestión Financiera ya tiene el cierre mensual de competencia, la entrega de cobros recuperados y el control de descartes. Falta usarlos con datos reales.
- Los 23 módulos de Activación están en prueba con una sola persona: comprobado en producción el 27 de diciembre; después se agregaron Descartes de llamadas y Quién recomendó. Nadie más los ve todavía.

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
- Los ingresos recuperados dicen «pendiente» hasta que Gestión Financiera entregue los cobros. La pantalla para entregarlos ya existe.
- Con la revisión de publicidad activa y sin autorizaciones registradas, no sale ninguna publicidad.
- Un barrio sin ruta todavía impide registrar el inmueble. El documento pedía crear una tarea para asignarla.

## Requiere corrección

| # | Qué pasa | Dónde | Prioridad |
|---|---|---|---|
| 1 | Muchas rutas antiguas de la API de Reportes responden sin clave. Primero hay que ver quién las usa: `php tools/api_accesos.php` en el servidor lo lista. Después, `REPORTES_API_MODO` en `exigir` | `reportes/backend/ApiClaves.php` | Crítica |
| 17 | En celular, Mis tareas, el registro de Avisos en fachada y Mis solicitudes de destacado se corren hacia los lados. No se pudo repetir con las pantallas de prueba: hace falta la copia local con datos | Vistas del panel | Baja |
| 18 | 12 revisiones de navegador siguen desactualizadas (y 3 no se corrieron el 30 de diciembre: editor de actores y las dos de notificaciones): calendario, promoción, avisos, editor de fotos, ingreso y video del inmueble, herramientas, plan estratégico, cotizaciones, estudios y las dos de precaptación | `tools/check-*.cjs` | Media |

### Corregidos el 30 de diciembre

Tienen prueba automática, salvo los marcados con *. No se han mirado en producción.

| # | Qué pasaba | Cómo quedó |
|---|---|---|
| 6 | Recaptación y «Arriendo o venta» usaban el plazo de Captación y de Arriendo | Cada tema usa el suyo. Con lo configurado hoy, «Arriendo o venta» pasa de 5 a **3 días** |
| 7 | Un retoque «Arrendado» o «Vendido» despublicaba sin el permiso | Sin el permiso, el retoque se guarda, el inmueble sigue publicado y se avisa al consultor/a y a los marcados. Hoy les aplica a los cargos 9 y 10, que registran avisos y no despublican. Al propietario no se le escribe: lo decide Gerencia |
| 8 | Si no se podía pegar el aviso, quedaba como si el propietario no lo quisiera | Solo cambia si se pegó o si el motivo es «No quiere promoción» |
| 9* | En fincas salían dos valores por m² | El resumen usa el área construida, la misma de la revisión de precio, y el otro dice «por m² de terreno» |
| 10 | El banner quedaba en uso al subirlo | Queda en uso al pulsar Guardar |
| 11 | Los envíos masivos atrasados quedaban todos a la misma hora | Conservan los lotes y el máximo al día de su campaña |
| 12* | Dos aliados a la vez podían quedar con la misma tarjeta | El segundo espera su turno |
| 13* | Inicio decía «60 días» fijo | Dice «por vencer, según el plazo de cada negocio» |
| 14* | El video decía «opcional» | Dice «obligatorio para publicar» |
| 15 | El enlace a Reportes del Plan estratégico no firmaba | Pasa por la página que firma, con su año y su actividad |
| 16 | `CommercialPropertyBuildingTest` tenía dos errores | Pasa |
| Nuevo | El retoque rápido del editor de fotos fallaba siempre («i is not defined») | Funciona: comprobado en el navegador |

De las revisiones de navegador quedaron al día las de reportes y campañas.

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
