# Aviso que vio el cliente e historial de cada aviso (fase 23)

## En la llamada

En prueba con una persona: Configuración › Seguimiento y calidad › Activación › **Aviso que vio el cliente**.

Si el medio es **Aviso** o **Aviso señuelo**, el formulario pregunta **¿Qué aviso vio?**:

- Se busca por código, barrio o punto de referencia entre los avisos puestos hoy. Si ya no está puesto, se escribe su código.
- No tiene que ser el inmueble por el que pregunta. Si es el mismo, hay un enlace para marcarlo; nunca se marca solo.
- Al elegirlo dice si ese aviso estaba puesto el día de la llamada.
- Si no se sabe cuál, se elige por qué: falta preguntarle, no sabe el código, no recuerda dónde o vio varios.

Se completa o se corrige en **Editar llamada**, aunque la llamada ya tenga tarea o nunca la tenga. En el listado, el filtro **¿Qué aviso vio?** muestra las que faltan.

Tabla `wp_scm_call_signs`: cada respuesta es una fila nueva y vale la última.

| estado | Qué quiere decir |
|---|---|
| `confirmado` | Se sabe cuál y estaba puesto ese día |
| `por_comprobar` | Se dijo cuál, pero el registro no dice que ese día estuviera puesto |
| `pendiente` | No se sabe cuál (`motivo`) |
| `anulado` | El medio se corrigió y ya no es un aviso |

`clase` separa `fachada` de `senuelo`. `ruta`, `ruta_barrio`, `barrio` y `negocio` son los de ese día. El motivo de la llamada (arriendo, venta, captación) sigue en la llamada. Las llamadas de antes no se llenan solas.

## Historial del aviso

En Avisos registrados y en Avisos por resolver, el botón **Historial del aviso** dice cuándo estuvo puesto, por qué ruta iba y cuántos días lleva.

Tabla `wp_scm_sign_periods`, una fila por tramo:

- `ciclo`: el mismo aviso físico. Un retoque no lo reinicia; ponerlo de nuevo después de retirarlo, sí.
- `inicio`: `instalado`, `reactivado` (el inmueble volvió a publicarse) o `cambio` (de ruta, barrio o negocio).
- `fin`: `retirado` (no lo quiere, se arrendó o se vendió), `suspendido` (dejó de estar publicado y puede volver) o `cambio`. `hasta = 0`: sigue puesto.
- `desde_fiable` y `hasta_fiable`: 0 si no se sabe el día. Si lo primero que hay es un retoque, el aviso ya estaba puesto desde antes. Si nadie anotó cuándo se quitó, llega hasta la última vez que se vio.
- `ruta` es la del inmueble y `ruta_barrio` la de su barrio en ese tiempo. Antes de esta fase, `ruta_barrio` no se sabe y va vacía.
- Los tramos de un inmueble no se cruzan: sus días se pueden sumar.

Lo de antes se arma una vez, en la primera corrida, con el registro de avisos y las despublicaciones. Desde ahí `bin/follow-up-worker.php` anota los cambios cada 15 minutos, a toda hora y aunque el módulo esté apagado: lo que no se anota se pierde.

## Resultados por ruta y mes

Los cuenta solo Reportes, con esta tabla, la de las llamadas, la de avisos por resolver y la de cambios de ruta: `reportes/avisos-en-fachada/rendimiento` (`backend/AvisosFachada.php`, `backend/docs/avisos-en-fachada.md`). Un cambio de columnas o de valores va en los dos.

## Probar en la copia local

`db-local/seed-avisos.sql`, `php capturador/avisos-revisar.php` y `node capturador/fase23.cjs CARPETA`.
