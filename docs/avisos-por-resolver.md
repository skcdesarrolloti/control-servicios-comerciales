# Avisos por resolver (fase 22)

En prueba con una persona: Configuración › Seguimiento y calidad › Activación › **Control de avisos**.

## La lista

Actividades comerciales › Avisos en fachada › **Avisos por resolver** (`?tab=avisos&vista=resolver`). Una fila por inmueble publicado, con todo lo que tiene pendiente:

| Grupo | Qué es |
|---|---|
| Vencidos | El aviso está puesto y ya pasó su plazo de retoque |
| Sin colocar | El propietario quiere aviso y no está puesto (dice si ya se atrasó) |
| Por vencer | Al retoque le faltan 10 días o menos |
| Sin fecha | Está puesto, pero no se sabe desde cuándo |
| Ruta por corregir | El barrio no tiene ruta o no está en el catálogo, o el inmueble no tiene ruta o va por otra |
| Falta saber si llevan aviso | La ficha no lo dice. No cuentan como pendientes hasta que gerencia diga cuáles deben llevarlo |

- Se calcula con lo que hay en ese momento: al corregir, sale sola.
- Quien no ve los avisos de todo el equipo solo ve los de sus inmuebles.
- **Registrar retoque / aviso** abre el formulario con el inmueble puesto. El aviso nuevo pide además su tarea.
- **Pasar a la Ruta X** (permiso `rutas_editar`): cambia solo ese inmueble, con motivo; queda en el historial de rutas y se deshace en el mapa.
- **Es a propósito** (mismo permiso): dice por qué va por otra ruta y deja de salir. Si la ruta cambia, vuelve.
- Que una ruta no tenga responsable se dice una vez, arriba, y no en cada inmueble.

## Los correos

Los manda `bin/follow-up-worker.php` (el cron de cada 5 minutos), en horario laboral y una vez al día, si hay algo pendiente:

- **Avisos en fachada por resolver** (`avisos_por_resolver`), para Mercadeo: cuántos hay de cada cosa y lo nuevo desde el resumen anterior.
- **Resumen diario de avisos en fachada** (`avisos_resumen`), para Gerencia: lo pendiente de cada ruta, lo que lleva más de un día y las rutas sin responsable.

Se marca a quién en Configuración › Notificaciones internas. En prueba, los dos le llegan solo a esa persona. Nunca se le escribe al propietario.

## Historial

Tabla `wp_scm_sign_incidents`, se crea sola en la primera revisión. Una fila por inmueble, motivo y ciclo (el día desde el que corre el plazo): volver a revisar no duplica. `estado`: abierta, resuelta o aceptada. `cierre`: corregida, o retirada si el inmueble dejó de publicarse o de llevar aviso. Lo que está a tiempo no se guarda. Reportes la va a leer.

## Los avisos sin fecha

Un aviso nuevo se puede registrar en un código adelantado. El inmueble se crea después y se quedaba sin la fecha, así que el control lo daba siempre por al día. Desde esta fase, al ingresar el inmueble toma la fecha del registro (`SignDates`).

Para los que ya estaban así:

```
php bin/completar-fechas-avisos.php
php bin/completar-fechas-avisos.php --aplicar
```

El primero solo muestra; el segundo guarda. Busca en el registro de avisos y, si no está, en la ficha web. Solo llena lo vacío. **Al aplicarlo suben los vencidos** en el panel, en Reportes y en Gestión Financiera, porque se sabe la fecha de avisos que pasaban por al día.

## Probar en la copia local

`db-local/seed-avisos.sql`, después `php capturador/avisos-revisar.php` (la revisión sin esperar el horario) y `node capturador/fase22.cjs CARPETA`.
