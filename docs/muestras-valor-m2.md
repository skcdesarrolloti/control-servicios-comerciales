# Muestras del valor por m²

Ayuda a gerencia a leer una alerta de **Inmuebles › Precios atípicos** (documento SKC 2.4D): qué muestras se pueden comparar de verdad, por qué las demás no, y avisos de otras inmobiliarias para tener más con qué comparar.

> **En prueba.** Se cambia en **Configuración › Seguimiento y calidad › Activación › Muestras del valor por m²** (`ModuleActivation::MARKET`). Nace en prueba con el `id_empleado` 1.

**No cambia ninguna regla.** El límite de ±15 %, el promedio con que se calcula y lo que se bloquea al publicar siguen igual (`CommercialPriceReview`). Esto solo explica.

## Qué se compara directamente

Mismo tipo, misma modalidad (y amoblado con amoblado), **mismo barrio** y área entre **80 % y 120 %** de la del inmueble (`SampleRules`). Cada muestra dice «Se compara» o el motivo por el que no.

- Con menos muestras que el mínimo de Configuración dice **Muestra insuficiente**: la variación es una alerta, no confirma el precio ni pide subirlo o bajarlo.
- Si hay muestras de otros barrios dice **Referencia de otras zonas** y cuántas.
- En arriendo separa canon, administración y ocupación al mes, antes de impuestos.
- **Recalcular** dice en el historial qué muestras salieron y por qué, cuáles entraron y cuáles cambiaron de valor. Así se sabe si
  cambió el inmueble o con qué se compara. Empieza el 2026-12-23: los recálculos anteriores no lo guardaron.
- Una muestra **En cierre** sirve (públicos o en cierre, desde el 2026-12-14). Al pasar a Arrendado, Vendido o Retirado, sale.
- En lotes avisa que el valor es solo del suelo, y cuánto hay construido aparte.
- Lo que no está registrado dice «Sin dato». Nunca se toma como cero ni se reemplaza.

Casos de aceptación del 2.4D (`MarketSamplesTest`): 153091, 153060, 153074 y 153111 dan 2, 0, 0 y 0. Una revisión anterior muestra la administración, el estrato y el parqueadero de sus muestras después de **Recalcular**.

La tolerancia de 80 % a 120 % es la de la prueba. Antes de usarla para decidir qué se publica hay que validarla por tipo con más casos.

## Muestras de otras inmobiliarias

El bloque está en Precios atípicos (permiso `inmueble_precio_atipico`) y en la Calculadora de mercado (`mercado_vista_completa`). Se ven aparte y no entran al promedio. **Son precios de anuncios, no de contratos.**

| Fuente | Cómo |
|---|---|
| Metrocuadrado | Se lee sola, por barrio. Hasta 50 avisos: los primeros que muestra el portal |
| Araújo & Segovia | Se lee sola, por barrio. Apartamentos, casas, locales y oficinas |
| Asesorar | Se lee sola, por barrio. Las primeras 3 páginas |
| ACR | Se lee sola, por barrio. Solo venta |
| Inverfin | Se lee sola, las primeras 4 páginas. Solo venta, sin lotes: no publica el área del terreno |
| Fincaraíz | Solo el enlace, y se puede agregar a mano. Sus términos prohíben scraping, bots y extracción masiva |
| Ciencuadras | Solo el enlace. Sus términos prohíben extraer sus datos, también a mano |
| Properati, Mercado Libre | Solo el enlace. No dejan leer |

Revisado el 23 de diciembre de 2026. **No agregar un lector para los que lo prohíben sin permiso escrito del portal**: SuCasa publica ahí. Los que se leen se piden sin sesión, de a una página por sitio y sin imitar a un navegador; si un sitio no deja leer, se respeta.

- Solo se buscan con el botón **Buscar más muestras**, nunca al publicar. Una fuente leída hace menos de 7 días no se vuelve a pedir; una que falló, sí.
- No se cuentan las repetidas: nuestros propios inmuebles (también los que ya no son públicos) ni el mismo aviso en dos sitios. Se reconocen por barrio, área (±1 m²) y precio, solo o con la administración incluida.
- Un aviso que no se ha vuelto a ver en 60 días ya no se usa.
- Al quitar una muestra se escribe por qué. Queda guardado quién la quitó, y no vuelve aunque el sitio la siga mostrando.

## En el código

`src/Commercial/MarketSamples/`: `SampleRules` (reglas), `MarketSampleSources` (direcciones y lectores), `MarketSampleHttp` (lectura) y `MarketSamples` (servicio). Vista `MarketSamplesView`, script `commercial-market-samples.js`, acción `commercial_market_samples`. Tablas `wp_scm_market_samples` y `wp_scm_market_searches`, que se crean solas.

Probado desde el servidor el 23 de diciembre de 2026 con las cuatro alertas abiertas: todas las fuentes respondieron y trajeron 92 avisos nuevos; solo uno se compara directamente (lote en Boston). Un barrio que el sitio no tiene sale con 0 avisos (Asesorar, en esos cuatro).

Si un sitio cambia su página, la fuente sale en rojo con «Cambió su formato»: hay que ajustar su lector en `MarketSampleSources`. La idea de los lectores viene de `gestion-avaluatoria`.

## Falta

- Permiso escrito de Fincaraíz y Ciencuadras, si se quieren leer solos.
