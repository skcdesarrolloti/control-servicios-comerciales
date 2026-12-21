# Origen de Mercadeo en las captaciones

Para saber cuáles inmuebles del plan de Mercadeo (la lista 001 a 014) se consiguen gracias a Mercadeo, cada tarea de **captación** o **recaptación** guarda si el inmueble viene de Mercadeo, con qué número del plan, por qué campaña y quién de Mercadeo lo consiguió (`SCM\Commercial\Marketing\MarketingOrigin`).

## Quién lo marca y cuándo es obligatorio

- **Solo Mercadeo**, desde la ventana de la tarea: botón **Origen de Mercadeo** en *Avanzar el negocio*. Necesita el permiso **Origen de Mercadeo** (`mercadeo_origen`, en Permisos › Tareas), que no se da solo: hay que marcarlo a los cargos de Mercadeo.
- Pregunta **¿El inmueble viene de Mercadeo?** Si la respuesta es *No*, no pide nada más. Si es *Sí*, son obligatorios el **número del plan** y la **persona de Mercadeo**; la **campaña** es opcional.
- Todos los que abren la tarea ven lo marcado en la tarjeta del cliente («Origen de Mercadeo»). Cada cambio queda como nota interna en el historial y marca las dos fechas de la tarea (`TaskTouch::stamp`).
- El consultor/a no lo llena ni lo ve al crear la tarea.

## Dónde se configura

**Configuración › Promoción › Plan de Mercadeo**:

- **Números del plan:** de entrada 001 a 014, cada uno con su descripción (qué inmueble busca). Se agregan números nuevos y se desactivan los que ya se consiguieron o salieron del plan; las tareas que ya tienen uno desactivado lo conservan.
- **Personas de Mercadeo:** solo ellas salen para elegir quién consiguió el inmueble.
- **Campañas:** las mismas del **Generador UTM** (Configuración › Herramientas › Generador UTM).

## Dónde queda

Cuatro columnas de `wp_jet_cct_tickets`: `mercadeo_origen` (Si/No), `mercadeo_ficha` (número del plan), `mercadeo_campana` (valor de la campaña del Generador UTM) y `mercadeo_gestor` (`id_empleado` de la persona de Mercadeo). Reportes puede leerlas para llenar `origen.solicitud_mercadeo`, `origen.id_campana` y `origen.gestor_mercadeo` de `reportes/captaciones/eventos`, que hoy salen pendientes.

## En el servidor

1. `php bin/add-marketing-origin-fields.php --aplicar` (crea las cuatro columnas; sin ellas el formulario avisa que faltan y no guarda).
2. En Permisos, marcar **Origen de Mercadeo** a los cargos de Mercadeo.
3. En Configuración › Promoción › Plan de Mercadeo, escribir qué busca cada número y marcar a las personas de Mercadeo.
