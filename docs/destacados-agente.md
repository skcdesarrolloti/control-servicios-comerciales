# Destacados: cupos que no se usaban y agente con IA

Diagnóstico del 21-dic-2026: de 218 cupos repartidos solo 54 estaban activos. Las causas eran estas:

- Desde el 17-nov nadie activaba las solicitudes en Promoción › Destacados en portales.
- 8 solicitudes eran de inmuebles ya arrendados y seguían ocupando cupo.
- Varias personas no pedían destacados.

## Cupos y duración de cada portal

Visto en las cuentas el 22-dic-2026. Las reglas están en `CommercialHighlightPeriod` y, iguales, en `portales-sucasa` (`app/Services/HighlightPeriod.php`): si cambia un plan, se cambian en los dos.

| Cupo (como se llama en el portal) | Columna en la base | Contratado | Se renueva | Dura |
|---|---|---|---|---|
| Finca Raíz · Asciende tu anuncio | `finca_raiz_silver` | 56 al mes | El 29 | 24 horas |
| Finca Raíz · Destacado Gold | `finca_raiz_gold` | 28 al mes | El 29 | 30 días |
| Finca Raíz · Destacado Black | `finca_raiz_black` | 28 al mes | El 29 | 30 días |
| Ciencuadras · Ascendido | `ciencuadras_ascendidos` | 180 por 3 meses (60 al mes) | El 4 | 1 día |
| Ciencuadras · Destacado | `ciencuadras_destacados` | 180 por 3 meses (60 al mes) | El 4 | 1 mes |
| Proppit · Superdestacado | `proppit_promocionados` | 200 a la vez | No aplica | No vence |

Los nombres salen de `CommercialPropertiesRepository::PORTALS` y, iguales, de `WordPressHighlightService::MARKETS` en `portales-sucasa`. Las columnas de la base no se renombran: las comparten varios sistemas. `finca_raiz_silver` guarda «Asciende tu anuncio» porque el contrato no incluye «Destacado Silver», que en Finca Raíz es otro producto; si algún día se contrata, necesita su propia columna.

- **Finca Raíz y Ciencuadras:** cada activación gasta un cupo del mes, aunque el destacado termine o se libere antes. «Usados» son las activaciones registradas desde la última renovación. Así el agente no vuelve a gastar el mismo cupo cada día con los que duran 24 horas.
- **Proppit:** «Usados» son los que siguen destacados allá, también los que se liberaron aquí y falta quitar. El 22-dic había 93 en el portal y solo 13 registrados aquí: el límite general se dejó en 120 (200 menos los 80 sin registrar).
- **Vencimiento:** `CommercialHighlights::expireFinished` quita la marca de los destacados que ya terminaron en el portal y lo deja en el historial del inmueble con la fecha en que terminó. Corre con el agente y, cada hora, en `portales-sucasa` (`highlights:expire`). No avisa: en el portal no hay nada que retirar. Las marcas que había antes están en `docs/respaldos/destacados-marcas-antes-de-vencer-2026-12-22.json`.
- Lo que se activa en el portal sin marcarlo aquí no cuenta como usado. Para que la cuenta cuadre, hay que marcarlo en *Por activar* o con *Destacar ya*.

## Dónde está todo

Lo de destacados se abre desde **Inmuebles › Destacados en portales** (ya no desde Promoción; ahí solo queda para el cargo que no tiene el menú Inmuebles). Las direcciones no cambiaron (`?tab=destacados_portales&dp_tab=…`) y el permiso sigue siendo el de Promoción › Destacados en portales.

- El menú y la barra que sale arriba de todas esas páginas salen de `HighlightsAdminView::links`: lo del equipo (Por activar, Inmuebles destacados, Cupos por persona, Historial y Premium) para quien lo administra, y lo de cada persona (sus inmuebles destacados y sus solicitudes).
- **Por activar** va por portal, primero Finca Raíz. Muestra hasta cuándo hay para no perder sus cupos, el enlace al anuncio cuando el portal lo informa y un aviso si el inmueble no está publicado allá. Con **Administrar destacados** se eligen varias y se marcan de una vez, después de activarlas en el portal.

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

1. Cancela las solicitudes de inmuebles que ya no están públicos, y las que llevan más de 3 días y no están publicadas en ese portal (`cancelUnpublished`), porque no se pueden activar. También quita la marca de los destacados que ya terminaron en el portal.
2. Los que duran un día (Asciende tu anuncio y Ascendidos) los reparte en el mes del plan, para que siempre haya alguno arriba. En los últimos 6 días pide los que falten, porque lo que no se usa se pierde.
   Revisa los cupos libres de cada persona activa con cupos (`CommercialHighlights::quotas`, la misma cuenta del popup). Hay dos excepciones:
   - **Mercado Libre** no se llena: ya no se usa (`SKIPPED_PORTALS`).
   - **Los cupos de quien activa los destacados** (cargo con `destacados_administrar` o de acceso total: los Finca Raíz Black) son de todo el equipo. Se llenan primero, con los inmuebles de mayor valor de cualquier consultor/a, también de quien no tiene cupos. Esa persona puede seguir usando *Destacar ya*.
3. Busca **solo los inmuebles de esa persona** (`id_funcionario`), salvo en los cupos de quien activa, que cumplan todo esto:
   - estén públicos y tengan foto de portada;
   - estén publicados en el portal del cupo, según el panel de portales (`CommercialPortalListings`: lo que publicó el panel o lo que se vio en la última lectura diaria);
   - no estén destacados en ningún portal ni tengan una solicitud pendiente;
   - no hayan tenido movimiento de destacado en los últimos 30 días (pedido, cancelado o liberado).
4. Les da un puntaje con estos datos:
   - días publicado (hasta 35 puntos);
   - precio por m² por debajo de la mediana del sector (hasta 25 puntos). El sector es el mismo negocio y tipo en el barrio, o en la ciudad si el barrio tiene menos de 3 inmuebles. Una diferencia de más del 60 % se toma como un dato mal cargado: no se usa como argumento y resta 20 puntos.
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
8. Cada mañana manda a los marcados en ese mismo aviso **un correo con lo que falta por activar** en cada portal, desde cuándo y hasta cuándo hay para no perder los cupos de Finca Raíz. Si no hay nada pendiente, no llega.

Si una solicitud no conviene, la persona la cancela en *Inmuebles › Mis solicitudes de destacado* y el cupo queda libre. El agente no vuelve a proponer ese inmueble en 30 días.

### Botón «Llenar cupos libres»

En *Inmuebles › Destacados en portales*, quien tiene **Administrar destacados** ve el botón **Llenar cupos libres**. Hace lo mismo que el cron, en el momento y con la IA del servidor:

1. Cancela lo que ya no está público y dice a quiénes hay que llenarles cupos (`commercial_highlight_agent_start`).
2. Va persona por persona (`commercial_highlight_agent_person`), cada una en su propia petición, para no pasar el tiempo de una petición web mientras la IA elige. El loader muestra en quién va.
3. Al final muestra cuántas solicitudes pidió para cada persona y si eligió la IA o el orden calculado.

Se puede usar las veces que se quiera: solo llena cupos libres.

### Liberar y «Por retirar»

Liberar aquí no cambia nada en el portal. En Finca Raíz y Ciencuadras el cupo ya se gastó, así que no vuelve hasta la renovación. En Proppit los cupos son a la vez: el inmueble queda **por retirar** (`por_retirar` en las solicitudes), sigue ocupando el cupo de quien lo tenía y sale arriba en *Por activar*. Quien administra lo quita en Proppit y pulsa **Ya lo quité** (`retirado`, vuelve el cupo) o **Dejarlo destacado**.

Nadie puede pedir más de lo que de verdad queda en el portal: `CommercialHighlights::portalFree` lo saca de los contratos del panel de portales (`portal_contracts`), menos lo activado y pedido después del último cálculo. Sin contrato vigente, no limita.

### Botón «Comparar con Proppit»

En *Inmuebles destacados*. Si alguien activa superdestacados directamente en Proppit, aquí no se descuentan y el agente pide más de los que caben. Se pega la lista de superdestacadas de Proppit y el panel muestra los que faltan aquí, los que tienen una solicitud pendiente (se marcan en *Por activar*), los que aquí figuran y allá no, y los que no son inmuebles públicos.

**Registrar** (`commercial_highlight_portal_register`) deja los que faltan con el cupo de su consultor/a y constancia en el historial, sin avisar a nadie, aunque la persona se pase de sus cupos. No cambia nada en Proppit. Solo existe para Proppit: en Finca Raíz y Ciencuadras cada registro gastaría un cupo del mes y el destacado termina solo.

### Uso

```bash
php bin/highlight-agent.php                  # muestra lo que haría (consulta la IA, no cambia nada)
php bin/highlight-agent.php --sin-ia         # igual, con el orden calculado
php bin/highlight-agent.php --solo-cancelar  # solo las solicitudes de inmuebles no públicos (agregar --aplicar)
php bin/highlight-agent.php --solo-vencer    # solo los destacados que ya terminaron (agregar --aplicar)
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
