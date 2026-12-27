# 8. Qué debo activar o crear

## Lo que tiene fecha: antes del 1 de enero de 2027

1. Activar **Recuperaciones de Mercadeo** para todos y dar su permiso, con alcance de todo el equipo, al cargo de Mercadeo. Si no, el total de 2027 queda incompleto.
2. Activar **Cierre de ventas** para todos. Si no, las ventas perdidas de 2027 seguirán sin causa.

Pruébalos antes con un caso: ver el [manual](4-manual-de-pruebas.md), fases 10 y 25.

## Plantillas de WhatsApp

**Las fases 1 a 42 no dejan ninguna plantilla por crear.** Las dos nuevas ya las creaste:

| Plantilla | Para qué | Estado |
|---|---|---|
| `scm_propietario_informe_promocion_v1` | Informe al propietario | Creada; ya salió un mensaje real |
| `scm_propietario_confirmar_inmueble_v1` | Lo mismo, si todavía no hay cifras | Creada |

Estas son de trabajos anteriores. El panel ya las usa y **no me consta que estén aprobadas**. Búscalas en Meta por su nombre; si alguna falta, el documento trae el cuerpo, los ejemplos, la dirección fija y la de muestra.

| Plantilla | Cuándo sale | Texto y ejemplos |
|---|---|---|
| `scm_seguimiento_alerta_v1`, `scm_seguimiento_escalamiento_v1` | Alertas de seguimiento | [alertas-de-seguimiento.md](../alertas-de-seguimiento.md) |
| `scm_encuesta_calidad_v1` | Encuesta de atención | [encuesta-de-calidad.md](../encuesta-de-calidad.md) |
| `scm_tarea_comercial_postergada_v1`, `scm_tarea_comercial_cerrada_v1` | Al postergar o cerrar | [plantillas-whatsapp-tareas-comerciales.md](../plantillas-whatsapp-tareas-comerciales.md), 9 y 10 |
| `scm_cotizacion_autorizacion_funcionario_v1`, `scm_cotizacion_autorizacion_respuesta_v1` | Cotizar con menos de 3 inmuebles | El mismo, 17 y 18 |
| `scm_inmueble_precio_atipico_funcionario_v1`, `scm_inmueble_precio_atipico_respuesta_v1` | Precio fuera del rango. Las usa la fase 35 | [plantillas-whatsapp-inmuebles.md](../plantillas-whatsapp-inmuebles.md) |
| `scm_propietario_solicitud_funcionario_v1` | Respuesta del propietario al consultor/a | El mismo, 4 |
| `scm_mandato_revision_propietario_v1`, `scm_mandato_respuesta_propietario_v1` | Contrato de mandato | [mandatos.md](../mandatos.md) |
| `scm_pph_registrado_funcionario_v1` | Registro de un aliado | [club-pph.md](../club-pph.md) |

Si una falta, el correo sale igual y solo deja de llegar el WhatsApp.

## Módulos por activar

En **Configuración › Seguimiento y calidad › Activación**. Todos están en prueba contigo. Orden sugerido:

| Orden | Módulo | Antes de activarlo |
|---|---|---|
| 1 | Cierre de ventas | Cerrar y postergar una venta. **Antes del 1 de enero** |
| 2 | Recuperaciones de Mercadeo | Registrar una y dar el permiso. **Antes del 1 de enero** |
| 3 | Avisos al llenar el inmueble | Publicar un inmueble con un aviso |
| 4 | Alertas de seguimiento | Una semana recibiéndolas tú |
| 5 | Soporte de retomas y motivos | Postergar con y sin soporte |
| 6 | Calificación de búsquedas | Dar el permiso de la ficha del cliente |
| 7 | Control de avisos | Completar las fechas y marcar quién recibe los correos |
| 8 | Aviso que vio el cliente | Registrar dos llamadas |
| 9 | Controles de captación | Cerrar una captación y aceptar un traslado |
| 10 | Lotes y datos por tipo | Que gerencia diga quién valida el terreno |
| 11 | Calidad de la captación | Dar sus dos permisos |
| 12 | Comisionistas | Dar el permiso para corregir |
| 13 | Mapa de demanda, Rutas en el mapa, Muestras del valor por m² | Mirarlos; decidir quién cambia rutas |
| 14 | Ficha del Club PPH y Piloto del Club PPH | Guardar la lista inicial y la fecha de inicio |
| 15 | Bajas de publicidad | Dar «Gestionar contacto» a quien atiende |
| 16 | Campañas y origen, Segmentos | Una campaña con su factura |
| 17 | Avisos a propietarios | Que gerencia diga quién aprueba. **Al activarlo se les escribe a los propietarios** |
| 18 | Excepciones de precio | **Esperar** la decisión de gerencia sobre el rango |
| 19 | Revisión antes de enviar | **Esperar** a tener autorizaciones registradas |

Las **Encuestas de atención** se activan aparte, en su propia pestaña.

## Permisos por dar

En **Configuración › Permisos**, según el cargo. La lista completa está en [procesos y lógica](2-procesos-y-logica.md).

| A quién | Permisos |
|---|---|
| Consultor/a | Ficha del cliente, Ofertas de compra, Avisos a propietarios (pedir) |
| Mercadeo | Recuperaciones, Calidad por Mercadeo, Campañas, Segmentos, Origen y canal, Aprobar informes si gerencia lo decide |
| Captación | Captaciones por revisar, Calidad por Captación |
| Gerencia | Ventas por revisar, Calificar con excepción, Validar terreno, Rutas de avisos |
| Atención | Gestionar contacto, Comisionistas |

Es una propuesta: tú decides.

## Notificaciones internas

En **Configuración › Notificaciones internas**, marca quién recibe cada una:

- Avisos en fachada por resolver (Mercadeo) y Resumen diario de avisos (Gerencia).
- Informes a propietarios por aprobar o por revisar.
- Propietario que calificó mal la gestión.
- Captación por revisar sin resolver.
- Solicitud de datos personales.
- Inmueble con precio por m² atípico por revisar.

## Imagen del acta

En **Promoción › Banner y revista**, vuelve a subir la imagen del **Acta de hasta pronto**: hoy está vacía en producción. El error que la borraba ya se corrigió.

## En el servidor

Falta un solo comando. Pone la fecha a los avisos que no la tienen. El primero solo muestra; el segundo guarda:

```text
php bin/completar-fechas-avisos.php
php bin/completar-fechas-avisos.php --aplicar
```

Los avisos vencidos subirán de 65 a unos 83. Avísale a tu jefe antes: no empeoraron, es que ahora se ven.

La tarea automática `bin/follow-up-worker.php`, cada 5 minutos, ya está programada.

## Claves del .env

| Clave | Para qué | Estado |
|---|---|---|
| `REPORTES_API_TOKEN` | Cifras del informe al propietario | Puesta: el informe trae cifras |
| `REPORTES_ENLACE_SECRET` | Botón Reportes gerenciales | Puesta: el botón entra |
| `MINIMAX_API_KEY` | Ayuda con IA | Sin comprobar en esta entrega |

Las fases 32 a 42 no agregan claves. **Cambia** la clave del servidor y la de la base de datos que usa Reportes: quedaron a la vista mientras se instalaba. Al cambiar la de la base, actualiza también `config.php` de Reportes.

## Datos para probar

En la copia local (`C:\Workspace\desarrollo-skc\db-local`) cada fase tiene sus casos ficticios. El [manual](4-manual-de-pruebas.md) dice cuáles usa cada prueba. Enciéndela con:

```powershell
pwsh -NoProfile -File C:\Workspace\desarrollo-skc\db-local\local.ps1 iniciar
```

El panel queda en `http://127.0.0.1:8201`. El usuario está en `db-local\run\CREDENCIALES-demo.txt`. Ahí nada sale a clientes.
