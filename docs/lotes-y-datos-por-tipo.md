# Lotes y datos por tipo de inmueble (fase 33 · SKC 3.1.9.5)

**En prueba** con una persona: Configuración › Seguimiento y calidad › Activación › «Lotes y datos por tipo». Solo avisa: no frena publicar, no retira inmuebles y no cambia el precio por m² que ya usa el panel.

## Qué guarda

El área de terreno sigue en la ficha (`area_terreno`), donde ya estaba. Lo nuevo es lo que la ficha no decía:

| Tabla | Qué trae |
|---|---|
| `wp_scm_property_land` | A qué parte del lote corresponde el precio: todo, una parte, varios lotes o por confirmar. Área total y ofrecida, si el precio es por todo o por m², documento, quién y cuándo. `operacion` vacía vale para arriendo y venta. |
| `wp_scm_property_type_data` | Frente, altura libre, entrada para camiones, ascensor y administración incluida. `no_aplica` lleva su motivo. |

Las dos solo agregan filas y vale la última. Se crean solas la primera vez.

## Reglas

- **Validado** solo si alguien con el permiso `terreno_validar` lo comprobó en escritura, certificado de tradición, predial o plano. Lo que dijo el propietario no alcanza.
- Si después cambia el precio o el área de la ficha, deja de estar validado (`huella`). No se borra nada.
- El área de la ficha, la construida, la descripción y las fotos nunca lo activan.
- Una parte no puede ser mayor que el lote. En un conjunto, el total queda en el lote que lleva el precio y en los demás dice con cuál va.
- Si arriendo y venta ofrecen partes distintas, cada una lleva la suya y la medida común queda sin validar.
- «1.875» son mil ochocientos setenta y cinco; «1.875,5» y «492,14» también se leen bien.
- «No» y cero son respuestas. Lo vacío es lo que falta.
- El ascensor y la entrada para camiones marcados en las características cuentan como «Sí». No marcarlos no es un «No».

Qué se pide a cada tipo: `resources/inmuebles/datos-por-tipo.json`. Los casos que cumplen igual el panel y Reportes: `resources/inmuebles/terreno-casos.json` (copia en `reportes/backend/terreno_casos.json`).

## Dónde se usa

- **Formulario del inmueble › Detalles › Datos según el tipo de inmueble.** Muestra solo lo del tipo elegido y avisa junto al campo. Lo que queda a medias se guarda como pendiente. Nunca valida.
- **Inmuebles › Lotes y datos por completar** (`datos_tipo`, se marca en Permisos). Sin alcance de equipo, cada quien ve los suyos.
- **Reportes** `reportes/oferta/cobertura?incluir_inmuebles=1` (API 1.46.0): ver `reportes/backend/docs/lotes-y-datos-por-tipo.md`.

## Los 22 lotes de venta de la solicitud

Revisado en producción el 27 de diciembre de 2026. **Los 22 tienen el área en su ficha**; el 9 de diciembre solo faltaba el 93013. No se veía porque la ficha la leía sin mostrarla y Reportes no la entregaba. Las dos cosas quedaron corregidas, para todos. Ninguno se validó: hay que comprobarlos con su documento.

| Código | Ficha (m²) | Lo que halló Gerencia | Comparación |
|---|---:|---|---|
| 53042 | 492,14 | 492,14 | Igual |
| 93013 | 420,8 | 420,8 | Igual. Se completó después del 9 de diciembre |
| 84367 | 864 | 864 | Igual |
| 68379 | 200 | 200 | Igual |
| 63058 | 495 | 495 | Igual |
| 53372 | 1.872 | 1.875 | **Distinto.** El precio es exacto con 1.872: $ 85.000 por m² |
| 53390 | 2.886 | 2.886 | Igual. $ 85.000 por m² exactos |
| 152732 | 4.100 | 4.100 o 2.050 | La venta es exacta con 4.100: $ 1.850.000 por m². Falta saber si el arriendo es por 2.050 |
| 67123 y 67143 | 3.225 y 2.192 | 5.417 entre los dos | Suman 5.417. Cada uno tiene su propio precio, al mismo valor por m² |
| 54655 y 54670 | 1.804 cada uno | 3.608 con el vecino | Suman 3.608. Cada uno a $ 850.000 por m² |
| 87843 | 300 | Frente y fondo | Comprobar |
| 55315 | 24.745 | Frente y fondo | Comprobar |
| 55307 | 1.591 | Linderos desiguales | Comprobar |
| 81905 | 13.150 | Solo una distancia | Comprobar |
| 81237 | 5.182 | Sin superficie | Comprobar |
| 76795 | 5.318 | Sin superficie | Comprobar |
| 74428 | 10.380.357 | Sin superficie | El precio es exacto: $ 4.000 por m² |
| 73508 | 2.000 | Sin superficie | Comprobar |
| 63217 | 2.902 | Sin superficie | Comprobar |
| 49299 | 98 | Sin superficie | Comprobar |

Conciliación del corte, igual a la de la solicitud: 43 lotes en venta, 8 en arriendo y 49 distintos; sin área genérica, 22 en venta y 1 en arriendo.

Otros por revisar: la finca 50051 no tiene área y la finca 47656 dice 13,42 m² por $ 7.879 millones; parece que está en hectáreas.

## Lo que no se puede reconstruir

- Qué parte se ofrecía antes de esta fase: nunca se guardó.
- Frente, altura, entrada para camiones y administración incluida: empiezan a guardarse ahora.
- El ascensor se toma de las características cuando está marcado; si no lo está, no se sabe.

## Comprobarlo

`tests/Unit/PropertyTypeDataTest.php`, `reportes/backend/tests/TerrenoOfrecidoTest.php` y, en la copia local, `seed-lotes.sql` con `capturador/fase33.cjs`.
