# Segmentos: reglas para encontrar grupos de personas

Respuesta a «SKC Red de referidos 03», punto 2 (fase 31). En prueba: Configuración › Seguimiento y calidad › Activación › **Segmentos** (`ModuleActivation::SEGMENTS`). Mientras esté en prueba, la pestaña no le sale a nadie más, tampoco a los administradores.

**Promoción › Segmentos** (subpestaña `segmentos`; crear y cambiar pide `segmentos_gestionar`; las dos se marcan en Permisos). Mercadeo guarda la regla (qué son de nosotros, en qué barrio, con qué inmueble) y consulta cuántas personas la cumplen hoy y a cuántas se les puede escribir.

- **Se guarda la regla, no las personas.** Cada consulta se calcula de nuevo en Reportes (`reportes/backend/RedSegmentos.php`). El panel no cuenta nada ni recibe nombres, teléfonos ni documentos.
- **No envía nada** ni crea una lista de envío.
- **Los grupos se unen; lo demás se cumple todo**, y las condiciones del barrio y del inmueble en un mismo inmueble.
- A quien le falta un dato no entra, y la respuesta dice a cuántos.
- Menos de 5 personas no se muestra.

## Versiones y estados

Tabla `wp_scm_segments`: solo se agregan filas y vale la última de cada segmento.

| Estado | Qué se puede hacer |
| --- | --- |
| Borrador | Consultar, editar, copiar |
| Pausado | No se consulta hasta reactivarlo. Pide motivo |
| Archivado | Sale de la lista; su historial queda |

- Lo cambia quien lo creó o un administrador; los demás pueden copiarlo.
- Si alguien lo cambió mientras otra persona lo tenía abierto, la copia vieja no se guarda ni se consulta.
- Antes de guardar, Reportes revisa la regla. Si el catálogo de condiciones cambia de versión, las reglas viejas piden revisarse.
- Lo que Gestión Financiera guarda en el navegador no se trae solo: alguien arma aquí la regla.

## Qué se puede pedir

Los 17 grupos (cuatro salen «falta el dato»), barrio, ruta, conjunto, relación con el barrio, negocio, tipo, uso, estrato, área, canon, precio de venta o presupuesto, llamadas recientes, historial, medio y para qué se les escribiría. El catálogo lo entrega Reportes: una condición nueva se agrega allá, en `SegmentRules::KEYS` y en `SegmentsView::form`.

Necesita `REPORTES_API_TOKEN` en el `.env` (el mismo de los avisos a propietarios).
