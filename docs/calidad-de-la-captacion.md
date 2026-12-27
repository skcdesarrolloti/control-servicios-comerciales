# Calidad de la captación

Fase 36 (documento 316 v3, «API y KPI»). Mide con qué calidad entra cada captación nueva. En prueba: Configuración › Seguimiento y calidad › Activación › **Calidad de la captación** (`ModuleActivation::CAPTATION_QUALITY`).

No frena publicar, no cambia comisiones y no le escribe a nadie.

## Cómo funciona

1. Al publicar por primera vez un inmueble, el panel guarda **cómo entró**: ficha, precio frente al sector, datos que le faltaban, fotos, video y mandato. Se guarda siempre, aunque el módulo esté en prueba, porque después no se puede reconstruir.
2. En **Inmuebles › Calidad de la captación** cada área comprueba lo suyo, con lo que había ese día:

| Criterio | Puntos | Quién |
|---|---|---|
| Disponibilidad | 25 | Captación |
| Precio sustentado | 25 | Captación |
| Ficha completa | 20 | Captación |
| Demanda o estrategia | 15 | Mercadeo |
| Material de promoción | 15 | Mercadeo |

3. Se aprueba con los cinco evaluados y **85 puntos o más**. Un «No cumple» vale cero y cuenta como evaluado; un pendiente no deja aprobar.

## Reglas

- «Cumple» y «No cumple» piden decir cómo se comprobó. El soporte es opcional, salvo en un precio que entró sin con qué compararlo: ahí es obligatorio.
- En arriendo y venta cada operación se evalúa por aparte.
- Lo que se corrige se agrega; lo anterior no se borra.
- Las recaptaciones no salen en la lista, porque la meta cuenta solo las nuevas.
- Las captaciones publicadas antes de instalar esta fase no se evalúan: no se guardó cómo entraron. El indicador empieza con 2027.
- La demanda la consulta Mercadeo en el Mapa de demanda y escribe lo que encontró. El panel todavía no la llena sola.

## Permisos

Pestaña **Calidad de la captación** y dos acciones: `calidad_captacion` y `calidad_mercadeo`. Quien no ve todo el equipo, solo ve sus captaciones.

## El indicador

Lo cuenta **solo Reportes** (`reportes/captaciones/calidad`, API 1.47.0) y lo lee Gestión Financiera, que guarda las metas. Incluye cuántas se publicaron bien al primer intento y qué dato falla más. Ver `reportes/backend/docs/calidad-de-la-captacion.md`.

## Dónde está

- `src/Commercial/Quality/CaptationQuality.php`, `src/Views/CaptationQualityView.php`, `public/assets/js/commercial-captation-quality.js`.
- Tablas `wp_scm_captation_entries` y `wp_scm_captation_quality`: solo agregan filas.
- Criterios: `resources/captaciones/calidad.json`, copia igual en Reportes (`backend/captacion_calidad.json`).
- La foto se toma en `CommercialPropertyOperationService::publish`.

Copia local: `db-local/seed-calidad.sql` y `capturador/fase36.cjs`. Pruebas: `tests/Unit/CaptationQualityTest.php` y, en Reportes, `tests/CaptacionCalidadTest.php`.
