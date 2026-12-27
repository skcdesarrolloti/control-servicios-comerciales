# Excepciones de precio

Fase 35 (documento 316 v3, §7 y «Servidor»). Amplía la revisión del valor por m² que ya existía (`CommercialPriceReview`, ver `inmuebles-editar-actualizar-publicar.md`). En prueba: Configuración › Seguimiento y calidad › Activación › **Excepciones de precio** (`ModuleActivation::PRICE_EXCEPTIONS`).

## Qué cambia

| Antes | Ahora, para quien está en prueba |
|---|---|
| Al salirse del rango se le avisaba a gerencia de una vez | Primero se corrige el dato o se **pide la revisión**. A gerencia se le avisa cuando llega la explicación |
| Gerencia autorizaba con un comentario | Hace falta la razón, cómo cambia el precio y un **soporte** (PDF, JPG o PNG) |
| Podía autorizarse uno mismo | Lo aprueba **otra persona**: nunca quien lo pidió, quien lo intentó publicar ni el consultor/a del inmueble |
| La autorización no vencía | Vale hasta la fecha que elige quien aprueba (90 días de entrada, un año como máximo) |
| Valía mientras no cambiaran el precio ni el área | Tampoco vale si cambian el tipo, el barrio, el amoblado o la propiedad horizontal |
| El precio nuevo de un inmueble ya público no se revisaba | Se revisa al guardar Actualizar. Si se sale del rango no se guarda y el inmueble sigue público con los datos de antes |

En el paso **Revisión de precio** se dice cómo sale el número (precio ÷ área usada), con cuántos inmuebles se comparó y botones para ir al área, al precio o a la ubicación. Nunca dice cuáles inmuebles: eso es de gerencia. El paso también sale al actualizar.

Si en el barrio no alcanzan los parecidos y se compara con la ruta, dice «Sin base suficiente en el barrio»: la ruta solo orienta.

## Reglas

- Las razones son tres: tiene algo que lo hace valer más, tiene algo que lo hace valer menos, o es por una condición del negocio. La razón debe ir para el mismo lado que la diferencia.
- En arriendo y venta se explica cada precio que se sale del rango.
- Lo que ya estaba público no se toca. Actualizar otra cosa no lo frena, y tampoco un precio que lo acerca al rango.
- Si lo devuelven, se puede corregir o pedirlo otra vez con otro soporte.
- Lo autorizado antes de este módulo no tiene fecha y sigue valiendo.
- Un dato que se contradice (`PropertyChecks`, «corregir») no admite excepción: se revisa antes que el precio.
- El ±15 % se incluye. Un −15 % exacto se frenaba por un decimal; se corrigió para todos.

## Dónde está

- `src/Commercial/PriceReview/PriceExceptions.php`: razones, vigencia y la tabla `wp_scm_price_exceptions`, que solo agrega filas (`solicitud`, `autorizada`, `devuelta`). `clave` es única: un doble clic no repite la solicitud.
- `CommercialPriceReview`: `guardPublish` y `guardUpdate` frenan en el servidor; `requestException` guarda la solicitud y avisa; `resolve` valida quién aprueba y la fecha. En `datos` de la revisión quedan `excepcion`, `operacion`, `marca` y, al actualizar, `propuesta`.
- `commercial_price_exception_request` (API), `commercial-price-review.js` (popup) y `CommercialPriceReviewView` (Precios atípicos).
- Permisos: el mismo de antes, `inmueble_precio_atipico`. Plantillas de WhatsApp: las mismas dos.

## Cuánto pesa la regla (públicos del 9 de diciembre de 2026)

Son 1.051 precios de 949 inmuebles, comparados solo con los públicos.

| Regla | Fuera de ±15 % | Dentro | Sin base |
|---|---|---|---|
| Actual: promedio, 3 parecidos en el barrio o la ruta | 588 | 317 | 146 |
| Propuesta: mediana, 5 parecidos del mismo barrio, uso, estrato, amoblado y área de 80 % a 120 % | 34 | 25 | 992 |

De los 588, 208 se compararon con la ruta. Por eso la regla no se cambió: con la propuesta casi ningún precio tendría con qué compararse. Falta que Gerencia decida. Si se activa para todos con la regla actual, más de la mitad de los precios que se publiquen podrían necesitar aprobación.

## Probar en la copia local

`db-local/seed-precio-excepciones.sql` y `capturador/fase35.cjs`: publica fuera del rango, pide la revisión, comprueba que quien la pidió no puede aprobarla, la aprueba otra persona y cambia el precio de un inmueble público. Pruebas: `tests/Unit/PriceExceptionsTest.php` y `CommercialPropertyOperationTest`.
