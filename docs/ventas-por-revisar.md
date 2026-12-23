# Ventas por revisar

**Inmuebles › Ventas por revisar** dice, de cada «Vendido», si la venta fue nuestra, de otro o falta confirmarla (fase 15, decisión de gerencia). Que una tarea o un inmueble digan Vendido no prueba que la venta sea nuestra.

## De dónde salen

| Caso | Por qué está | Clave |
| --- | --- | --- |
| Venta registrada | Le falta el soporte, está repetida, no tiene valor, o su inmueble o su tarea dicen otra cosa | `v{_ID}` |
| Tarea cerrada como Vendido | No hay una venta registrada | `t{tarea}` |
| Inmueble despublicado como Vendido | No hay una venta registrada | `i{código}` |

Si el motivo de la despublicación es *Vendido de forma directa* o *por otra inmobiliaria*, ya se sabe que no fue nuestra y pasa solo a **Vendidas por otros**. *Vendido por la inmobiliaria* sin venta registrada queda por revisar. Se revisa lo del último año y cada venta sale una sola vez.

## Qué se puede responder

- **La vendimos nosotros:** pide inmueble, valor, fecha y soporte. Registra la venta en `jet_cct_inmuebles_vendidos`, que es lo que cuentan las metas, y se la acredita al responsable de la tarea o, sin tarea, al consultor/a del inmueble.
- **Es nuestra, agregar el soporte:** promesa o escritura en PDF o foto, o su número y notaría.
- **La vendió otra persona:** el propietario, otra inmobiliaria (con cuál) o no se sabe.
- **No se vendió** y **Todavía no se sabe**, con una nota.
- **Anular la venta:** pide el motivo y confirmarlo. Deja de contar en las metas y la fila completa queda guardada.

Ninguna respuesta cambia el estado de la tarea ni el del inmueble. Todo queda en `wp_scm_sale_reviews` con quién lo dijo y cuándo.

## Quién lo ve

La subpestaña y la acción **Ventas por revisar** se marcan en Permisos. La acción cambia las metas: dársela solo a quien las controla. Sin ver todo el equipo, cada uno ve las suyas.

Al **Marcar inmueble vendido** se pide el soporte de la venta. Está en prueba con **Cierre de ventas** (Configuración › Activación). Si todavía no lo hay, la venta se registra igual y queda por revisar.

## Reportes

`reportes/negocios/cerrados` (API 1.31.0) entrega de cada venta si está confirmada, de dónde llegó el cliente y qué dato falta. Las de otros y las pendientes van en `ventas_por_conciliar` y no suman en ningún total. `id_negocio` es la misma clave en esa ruta, en `ejecucion/mensual` y en `resultado_busqueda` del detalle.

Código: `src/Commercial/Sales/SaleReviews.php`; en Reportes, `backend/VentasConciliadas.php`. Las claves y las reglas van iguales en los dos.
