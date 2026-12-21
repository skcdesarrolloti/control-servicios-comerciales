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

## Clientes sin un inmueble que les sirva (necesidades para Mercadeo)

Una tarea de **arriendo** o de **venta** que pasa a **En busqueda**, o en la que el consultor/a usa *Registrar gestión › No hay oferta compatible*, es una necesidad para Mercadeo (`SCM\Commercial\Marketing\DemandNeeds`, tabla `wp_scm_demand_needs`, una fila por tarea; tema 6 del expediente). `bin/follow-up-worker.php` la detecta en la siguiente revisión (cada 5 minutos, en horario laboral) y:

1. **Avisa** una sola vez a los marcados en **Configuración › Notificaciones internas › Cliente sin un inmueble que le sirva** (gerencia y Mercadeo): un correo para todos y un WhatsApp a cada uno, con lo que busca el cliente. El consultor/a no lo recibe.
2. **La lista** en **Plan de Mercadeo › Clientes sin un inmueble que les sirva**, agrupada por lo que buscan (tipo, negocio y barrios), con cuántos clientes lo piden.
3. **Agregar al plan** crea el número siguiente (015, 016…) con esa descripción y se guarda de una vez; la tabla del plan muestra cuántos clientes busca cada número. Cuando Mercadeo consigue el inmueble, marca ese número en el Origen de Mercadeo de la captación.

La necesidad se cierra sola si la tarea se cierra o sale de la búsqueda. Mientras las alertas de seguimiento estén en prueba (`FollowUpTrial::EMPLOYEE`), solo cuentan las tareas de esa persona y el aviso le llega solo a ella.

### Plantilla de WhatsApp: `scm_demanda_sin_oferta_v1`

Categoría **Utilidad**, idioma `es_CO`, sin encabezado, pie `SKC SuCasa Inmobiliaria`, botón con URL dinámica.

```text
Hola *{{1}}.*

En la tarea *#{{2}}*, a cargo de *{{3}}*, no tenemos un inmueble que le sirva al cliente.

*Busca:* {{4}}.

Revísala para agregarla al plan de Mercadeo.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos: `{{1}}` Royner Guardo · `{{2}}` 1686 · `{{3}}` Jocabeth Cantillo · `{{4}}` Apartamento en arriendo · Manga, Crespo · Hasta $2.500.000

Botón `Ver tarea`. URL del sitio web `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?tab=abiertos&ticket_id=`. URL de muestra `https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?tab=abiertos&ticket_id=1686`.
