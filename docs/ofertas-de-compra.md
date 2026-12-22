# Ofertas de compra (en prueba desde el 2026-12-22)

Botón **Ofertas de compra** en las tareas de venta abiertas. Registra cuánto ofreció el cliente por un inmueble (el de la tarea o uno cotizado) y qué respondió el propietario: contraoferta, cambio de la oferta, aceptada, rechazada o retirada.

- **Quién lo ve:** solo los administradores hasta que se marque el permiso «Ofertas de compra» (`ofertas_compra`) en Permisos.
- Cada paso es una fila nueva de `wp_scm_purchase_offers`, que se crea sola. Nada se edita ni se borra. Deja nota interna y actualiza la fecha de la tarea.
- No cierra la tarea ni marca el inmueble vendido: eso sigue en «Marcar inmueble vendido».
- Si la fecha no es hoy se guarda sin hora, y Reportes lo sabe.
- Rechazada y Retirada terminan la oferta; una Aceptada todavía se puede retirar.

Reportes la lee como evento `oferta_compra` (`backend/docs/oferta-y-seguimiento.md`). Las gestiones que se anotan con **Registrar gestión** (`ContactLog`) y los inmuebles del reporte de cada visita (`CalendarCommercialReport`, «Inmuebles mostrados: #…») también se leen allá: **si cambia el texto de esas notas, cambiarlo en `DemandaArriendo::tipoHistorial` e `inmueblesMostrados`**.
