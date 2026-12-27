# 5. Regresión e integración

## Qué se corrió el 27 de diciembre de 2026

| Prueba | Resultado |
|---|---|
| Pruebas automáticas del panel | 1.398 pruebas y 12.057 comprobaciones sin error en 126 archivos. `CommercialPropertyBuildingTest` tiene 2 errores que ya existían antes de estas fases y `ContactRestrictionsTest` pasa con un aviso |
| Pruebas automáticas de Reportes | 55 archivos, 1.050 comprobaciones, sin fallas |
| Sintaxis del panel (`tools/lint.php`) | Sin errores |
| Análisis del código (`phpstan`) | 58 observaciones, las mismas de antes |
| Recorridos en navegador, copia local | 29 recorridos de las fases 5 a 7 y 13 a 36, sin fallas al terminar |
| Todas las vistas del menú, copia local | Como gerente, 87 vistas en computador y en celular; como consultor/a, 43. Ninguna da error |
| Revisiones de navegador que ya existían (`tools/check-*.cjs`) | 7 de 24 pasan: accesos, llamadas, captaciones, alertas, mapa, eventos de la tarea y sesión cerrada. 17 fallan; ver abajo |
| Producción | La API responde la 1.51.0. Las rutas nuevas de gerencia piden acceso (401) |

**Fallas que salieron al recorrer.** Cinco recorridos fallaron la primera vez por los datos de prueba: quedaban restos de otra fase, y la fase 27 necesita apagada la revisión de la 28. El fondo del Club falló porque a la API local le faltaba fijar su codificación; en producción responde bien. Se corrigieron los datos y la configuración de la copia, y al repetirlos pasaron.

**Las 17 revisiones viejas que fallan.** Se corrieron también sobre el código del 21 de diciembre, antes de estas fases: las mismas 17 ya fallaban, y 15 lo hacen en la misma línea. Las otras dos (campañas y promoción) se detenían antes porque hay pestañas nuevas, y se pusieron al día. Están desactualizadas: esperan menús o campos que ya cambiaron. Por eso **no sirven para asegurar** cotizaciones, estudios, precaptación, calendario, avisos ni reportes: esos quedan por probar a mano.

**No se corrió:** una prueba de carga con muchos usuarios a la vez, el envío real de todos los mensajes, ni los módulos con el equipo.

## Revisión rápida después de cada instalación

Unos 15 minutos. Hazla en producción, solo mirando.

| # | Revisa | Debe pasar | Prioridad |
|---|---|---|---|
| 1 | Entrar al panel | Abre Inicio sin errores | Crítica |
| 2 | Tareas abiertas y una tarea | Carga la lista y la ventana | Crítica |
| 3 | Inmuebles públicos y una ficha | El código, el barrio y el precio coinciden | Crítica |
| 4 | Ficha del 12237 | Es la de Crespo | Crítica |
| 5 | Formulario de editar inmueble | Abre y recorre los pasos sin guardar | Alta |
| 6 | Llamadas | Abre la lista y el formulario | Alta |
| 7 | Cotizaciones y Estudios | Abren | Alta |
| 8 | Calendario | Muestra las citas de la semana | Alta |
| 9 | Mapa de cobertura | Pinta los barrios y responde a los filtros | Media |
| 10 | Reportes gerenciales | Entra sin pedir clave | Alta |
| 11 | Configuración › Activación | Cada módulo sigue como estaba | Crítica |
| 12 | El mismo recorrido en el celular | Nada se sale de la pantalla | Media |

## Seguridad

| Prueba | Cómo | Debe pasar | Estado |
|---|---|---|---|
| Entrar sin sesión | Llamar una API del panel sin entrar | Responde 401 | Aprobada, copia local |
| Petición sin su token | Repetir una acción con el token cambiado | Responde 403 | Aprobada, automática (Club) |
| Consultor/a en una vista ajena | Entrar como `carlos` a las rutas | No la ve ni la cambia | Aprobada, copia local |
| Datos personales en la API sin sesión | Club, fondo y cotizaciones | Solo totales | Aprobada, copia local |
| Enlace del propietario alterado | Cambiar una letra | Responde 403 y no abre | Aprobada, copia local |
| Rutas nuevas de gerencia sin token | Abrirlas en el navegador | Responden 401 | Aprobada, producción |
| Documentos y pruebas de los dos proyectos | Abrirlos en el navegador | Responden 403 | Aprobada, producción. Los de Reportes se podían abrir: se cerraron el 27 de diciembre |
| Resto de rutas antiguas de la API | Abrirlas sin token | Muchas todavía responden | **Requiere corrección**: ver el [estado real](7-estado-real.md) |

## Velocidad

| Consulta | Medido | Dónde |
|---|---|---|
| Historia de ventas | 4 segundos (antes 35) | Copia con datos reales |
| Segmentos | 1,5 segundos | Producción |
| Campañas, un año | 10 a 17 segundos la primera vez; 0,2 después | Producción |
| Rendimiento de avisos, un año | 12 segundos la primera vez | Producción |
| Revisión de avisos por resolver | 0,2 segundos con 228 inmuebles | Copia local |

## Datos y persistencia

- Guardar, cerrar y volver a abrir: el dato debe seguir igual. Se comprobó en los recorridos de las fases 14 a 36 que guardan.
- Repetir una petición no debe duplicar. Se comprobó en propietarios (pedir dos veces) y en el proceso diario (correrlo dos veces).
- Deshacer una ruta y revertir una zona deja todo como estaba. Aprobada en la copia local.

## Dos personas a la vez

| Caso | Debe pasar | Estado |
|---|---|---|
| Dos aprueban el mismo informe | Sale una sola vez | Pendiente de probar con dos sesiones |
| Dos cambian la misma ruta | El segundo ve que cambió y revisa otra vez | Pendiente de probar con dos sesiones |
| Una respuesta tardía de otra ficha | No reemplaza la ficha abierta | Aprobada, copia local |
| Dos registros del Club al mismo tiempo | Tarjetas distintas | **Riesgo**: podrían repetir el número |

## Comunicación entre sistemas

| Une | Cómo se prueba | Estado |
|---|---|---|
| Panel y Reportes | Botón Reportes gerenciales e informe al propietario | Aprobada en producción |
| Panel y cola de mensajes | Aprobar un informe en prueba | Aprobada: un informe real salió por correo y WhatsApp a una persona del equipo |
| Panel e inmobiliario | Cambiar un inmueble y verlo en el otro | Pendiente |
| Reportes y Gestión Financiera | Que consuma las rutas nuevas | Pendiente: lo conecta ese equipo |
| Cobros de Gestión Financiera | Que los entregue en `recaudos/registrar` | Pendiente: falta decir quién los entrega |

## Cómo correr todo otra vez

En `C:\Workspace\desarrollo-skc\db-local` está la copia con datos ficticios. `LEEME.md` explica qué datos carga cada fase. Las pruebas automáticas del panel se corren desde su carpeta:

```powershell
.vendor-test-junction/bin/phpunit
```
