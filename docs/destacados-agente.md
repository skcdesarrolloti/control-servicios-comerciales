# Destacados: cupos que no se usaban y agente con IA

Diagnóstico del 21-dic-2026: de 218 cupos repartidos solo 54 estaban activos. Las causas eran estas:

- Desde el 17-nov nadie activaba las solicitudes en Promoción › Destacados en portales.
- 8 solicitudes eran de inmuebles ya arrendados y seguían ocupando cupo.
- Varias personas no pedían destacados.

## 1. Solicitudes de inmuebles que dejaron de estar públicos

- Una solicitud pendiente de un inmueble que ya no está **Público** (arrendado, vendido, desistido…) **no ocupa cupo**. Tampoco sale en *Por activar* ni cuenta para el límite general del portal (`CommercialHighlights::publicSql`).
- El agente la **cancela sola** (`CommercialHighlights::cancelNonPublic`):
  - Queda en estado `cancelada`, con `completado_por_nombre` = Sistema. No se borra.
  - Deja la constancia en el historial del inmueble.
  - Quita la marca de solicitado si no le queda ninguna otra.
  - En *Mis solicitudes de destacado* sale como **Cancelada**.
- `portales-sucasa` y `gestor-destacados` solo miran `pendiente`, así que no les afecta.

## 2. Destacar ya (quien activa los destacados)

Quien tiene el permiso **Administrar destacados** (`destacados_administrar`) ve en el popup *Destacar* la casilla **Ya lo destaqué en el portal**. Con ella marcada, el inmueble queda activo de una vez con su propio cupo y sin pasar por *Por activar* (`commercial_highlight_now`, `CommercialHighlights::highlightNow`).

Avisa como una activación: a los marcados y al propietario. No envía el aviso de solicitud.

## 3. Agente de destacados

`bin/highlight-agent.php` (`CommercialHighlightsAgent`). Corre de lunes a viernes por cron y hace esto:

1. Cancela las solicitudes de inmuebles que ya no están públicos.
2. Revisa los cupos libres de cada persona activa con cupos (`CommercialHighlights::quotas`, la misma cuenta del popup). Hay dos excepciones:
   - **Mercado Libre** no se llena: ya no se usa (`SKIPPED_PORTALS`).
   - **No toma los cupos de quien activa los destacados** (cargo con `destacados_administrar` o de acceso total). Esa persona los usa con *Destacar ya*.
3. Busca **solo los inmuebles de esa persona** (`id_funcionario`) que cumplan todo esto:
   - estén públicos y tengan foto de portada;
   - no estén destacados en ningún portal ni tengan una solicitud pendiente;
   - no hayan tenido movimiento de destacado en los últimos 30 días (pedido, cancelado o liberado).
4. Les da un puntaje con estos datos:
   - días publicado (hasta 35 puntos);
   - precio por m² por debajo de la mediana del sector (hasta 25 puntos). El sector es el mismo negocio y tipo en el barrio, o en la ciudad si el barrio tiene menos de 3 inmuebles. Una diferencia de más del 60 % se toma como un dato mal cargado y no se usa.
   - oportunidad (15 puntos) y negociable (10 puntos);
   - nunca destacado (10 puntos), o sin destacar hace más de 90 días (5 puntos);
   - fotos retocadas en los últimos 60 días (5 puntos).
5. **La IA** (MiniMax, `MINIMAX_API_KEY`) recibe los mejores candidatos (hasta 40) y los cupos por portal. Elige cuál va a cada portal y escribe la razón (Precio, Ubicación, Fotos, Oportunidad o Rotación) y por qué.
   - Solo se aceptan elecciones válidas: un inmueble de la lista, un portal con cupo y cada inmueble en un solo portal.
   - Lo que la IA no llene, o todo si la IA no responde, se completa con el orden calculado.
   - En ese caso, Finca Raíz Black y Gold toman primero los inmuebles de mayor valor (estrato alto o precio alto dentro de su negocio).
6. Crea cada solicitud **a nombre de quien tiene el cupo**, con las mismas validaciones y el mismo candado que una solicitud del panel. Oportunidad y negociable se toman del inmueble, y el porqué queda en el historial del inmueble.
7. Avisa a cada persona lo que se pidió a su nombre y lo que se le canceló solo:
   - **un correo**, con copia a los marcados en **Configuración › Notificaciones internas › Solicitudes de destacado del agente IA** (el encargado de destacados, para activarlas);
   - **un WhatsApp** (`scm_destacados_agente_funcionario_v1`, plantilla en `docs/plantillas-whatsapp-inmuebles.md`) para la persona, siempre, y para los marcados si sus copias van por WhatsApp. El botón abre, con su sesión, sus solicitudes o *Por activar*. Si solo hubo cancelaciones, va solo el correo.
   - No se envía un aviso por cada solicitud.

Si una solicitud no conviene, la persona la cancela en *Inmuebles › Mis solicitudes de destacado* y el cupo queda libre. El agente no vuelve a proponer ese inmueble en 30 días.

### Botón «Llenar cupos libres»

En *Promoción › Destacados en portales*, quien tiene **Administrar destacados** ve el botón **Llenar cupos libres**. Hace lo mismo que el cron, en el momento y con la IA del servidor:

1. Cancela lo que ya no está público y dice a quiénes hay que llenarles cupos (`commercial_highlight_agent_start`).
2. Va persona por persona (`commercial_highlight_agent_person`), cada una en su propia petición, para no pasar el tiempo de una petición web mientras la IA elige. El loader muestra en quién va.
3. Al final muestra cuántas solicitudes pidió para cada persona y si eligió la IA o el orden calculado.

Se puede usar las veces que se quiera: solo llena cupos libres.

### Uso

```bash
php bin/highlight-agent.php                  # muestra lo que haría (consulta la IA, no cambia nada)
php bin/highlight-agent.php --sin-ia         # igual, con el orden calculado
php bin/highlight-agent.php --solo-cancelar  # solo las solicitudes de inmuebles no públicos (agregar --aplicar)
php bin/highlight-agent.php --aplicar        # lo hace
```

Cron (lunes a viernes, 7:30 a. m. hora Colombia):

```
30 12 * * 1-5 /usr/bin/php /home/u350704768/public_html/dashboard-comercial/bin/highlight-agent.php --aplicar
```

### Para que los cupos se muevan

El agente solo pide destacados: alguien tiene que activarlos en el portal. Quien los activa necesita lo siguiente:

- En **Configuración › Permisos**, su cargo con la subpestaña *Promoción › Destacados en portales* y la acción *Administrar destacados*.
- Estar marcado en **Notificaciones internas** en *Solicitud de destacado en un portal* y en *Solicitudes de destacado del agente IA*.
