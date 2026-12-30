# Quién recomendó

El medio «Referido» dice que alguien recomendó a SuCasa, pero no quién. Pedido en `SKC-12-59-Conciliacion-referidos`. En prueba: `ModuleActivation::REFERRALS`.

## Cómo se usa

1. En una tarea de arriendo, venta, captación o recaptación (también cerrada), botón **Quién recomendó**.
2. Se elige al aliado del Club PPH, qué era de SuCasa **cuando recomendó**, qué día, cómo se sabe y dónde se ve. Queda **por verificar**. Si la tarea ya tenía un aliado, sale solo como pista.
3. **Otra persona** lo verifica, lo deja en conflicto o lo quita. Las que faltan están en Promoción › Campañas y resultados › **Referidos por verificar**.

Cambiar el aliado lo devuelve a «por verificar». Quien lo anotó nunca lo verifica.

## Reglas

- Nunca se deduce por nombre, teléfono, barrio, parentesco ni por quién invitó a quién al Club.
- Si quien recomendó no está en el Club PPH, hay que registrarlo antes: Gestión Financiera cuenta por el número de aliado.
- No cambia el medio, el origen, los puntos ni la atención. No le escribe a nadie.
- Los 18 papeles son la numeración 5.2 de Gestión Financiera (`cartera/app/Services/market_actors.php`).

## Permisos

Anotar: `origen_corregir`. Verificar: `referido_verificar` (hay que marcarlo).

## Datos

`wp_scm_task_referrals` se crea sola. Solo se agregan filas y vale la última de cada tarea. La lee Reportes en `backend/ReferidosVerificados.php`: **un cambio de columnas, de estados o de papeles va en los dos.**

`reportes/mercadeo/origenes` agrega:

- `referidos_verificados`: lo que lee Gestión Financiera. No viene si nadie ha revisado casos del período; vacío es que se revisó y ninguno quedó comprobado.
- `referidos_conciliacion`: verificados, por verificar, en conflicto y sin evidencia, que suman el total.
- `referidos_detalle` con `detalle=referidos`: un caso por fila, con sus números y sin datos personales.

## Cuadre del 30 de diciembre de 2026

| | Casos | Con resultado | Verificados |
| --- | ---: | ---: | ---: |
| Propietarios (inmuebles) | 279 | 233 captados | 0 |
| Arriendo | 202 | 44 entregas | 0 |
| Venta | 26 | 0 | 0 |

Los 279 inmuebles son 277 tareas: dos trajeron dos inmuebles. En ninguna de las tareas con medio «Referido» de 2026 hay un aliado guardado, así que todo empieza sin evidencia y hay que revisarlo a mano.
