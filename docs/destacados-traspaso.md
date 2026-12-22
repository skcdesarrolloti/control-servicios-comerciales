# Destacados: todo lo hecho (21 y 22 de diciembre de 2026)

Resumen para continuar el trabajo en otra PC. El detalle del funcionamiento está en [destacados-agente.md](destacados-agente.md). La plantilla de WhatsApp está en [plantillas-whatsapp-inmuebles.md](plantillas-whatsapp-inmuebles.md#scm_destacados_agente_funcionario_v1).

## 1. Por qué se hizo

Diagnóstico del 21-dic-2026: de 218 cupos repartidos solo había **54 activos**. Las causas:

- **Desde el 17-nov nadie activaba solicitudes.** Daniela, que aprueba y marca los destacados, no tenía permiso en el panel. Tiene dos cuentas: la **3**, de cargo 1, que es la que usa en el panel, y la **1443**, de cargo 6.
- **Nadie estaba marcado** en Notificaciones internas para los avisos de destacados.
- **8 solicitudes pendientes eran de inmuebles arrendados** y seguían ocupando cupo.
- Varias personas no pedían destacados.

## 2. Decisiones del usuario

- Primero se cancelaron las solicitudes de inmuebles arrendados.
- **El agente crea las solicitudes directamente**, sin pedir confirmación.
- Las solicitudes van **a nombre del dueño de los cupos** y solo con **sus propios inmuebles** (`id_funcionario`).
- **Mercado Libre ya no se usa** y el agente no lo llena.
- Los cupos de Daniela (Finca Raíz Black) quedan a su nombre. Ella los usa con **Destacar ya**, sin solicitud, porque es quien aprueba y marca. El agente no los toca.
- Se agregó un botón para correr el agente desde el panel y un WhatsApp para las solicitudes que crea el agente.

## 3. Qué se construyó (código)

### Solicitudes de inmuebles no públicos

- Si el inmueble deja de estar **Público** (estados `Publico`, `Público` o `Publicado`), su solicitud pendiente **no ocupa cupo**, no sale en *Por activar* y no cuenta para el límite del portal (`CommercialHighlights::publicSql`).
- `CommercialHighlights::cancelNonPublic()` las pasa al estado nuevo **`cancelada`**, con `completado_por_nombre = 'Sistema'`. No se borran.
  - Deja la constancia en el historial del inmueble.
  - Quita `marcado_destacado` si no le queda otra pendiente.
  - En *Mis solicitudes* sale la insignia «Cancelada».
- `portales-sucasa` y `gestor-destacados` solo miran `pendiente`, así que no les afecta.

### Código de inmueble repetido

- Algunos códigos están **duplicados** en `wp_jet_cct_inmuebles` (por ejemplo, 107370).
- `CommercialHighlights::onePropertySql()` cruza solo con el `MIN(_ID)` del código.
- Los activos se cuentan con `COUNT(DISTINCT codigo)`. Antes una solicitud contaba doble y le quitaba un cupo a quien la pidió.

### Destacar ya

- En el popup *Destacar* está la casilla **«Ya lo destaqué en el portal»** (`data-highlight-now`). La acción es `commercial_highlight_now` (`CommercialHighlights::highlightNow`).
- Exige el permiso `destacados_administrar`.
- Avisa como una activación, no como una solicitud.

### Agente: `src/Commercial/CommercialHighlightsAgent.php` y `bin/highlight-agent.php`

1. Cancela las solicitudes de inmuebles no públicos.
2. Calcula los cupos libres de cada persona (`CommercialHighlights::quotas`). Se salta Mercado Libre (`SKIPPED_PORTALS`) y a quien aprueba los destacados (cargo con `destacados_administrar` o con acceso total, según `CommercialAccessPolicy::cargoCanAct`).
3. Busca candidatos que cumplan todo esto:
   - que sean de la persona y estén públicos;
   - que tengan foto;
   - que no tengan un portal activo ni una solicitud pendiente;
   - que no tengan movimiento de destacado en los últimos 30 días (`COOLDOWN_DAYS`).
4. Les da un puntaje:

   | Criterio | Puntos |
   |---|---|
   | Días publicado | hasta 35 |
   | Precio por m² bajo la mediana del sector (si se aleja más del 60 %, se toma como dato malo y no cuenta) | hasta 25 |
   | Oportunidad | 15 |
   | Negociable | 10 |
   | Nunca destacado | 10 |
   | Sin destacar hace más de 90 días | 5 |
   | Fotos retocadas en los últimos 60 días | 5 |

5. **IA MiniMax** (`MINIMAX_API_KEY`, solo en el `.env` del servidor):
   - Recibe hasta 40 candidatos y elige el portal y la razón.
   - Su respuesta se valida antes de usarla.
   - Lo que la IA no llena se completa con el orden calculado. Finca Raíz Black y Gold toman primero los inmuebles de mayor valor.
6. Crea cada solicitud con el mismo candado y las mismas validaciones que una del panel. El porqué queda en el historial del inmueble con el texto «La pidió el agente de destacados».
7. Avisa una vez por persona y por corrida, no una vez por solicitud:
   - **Correo** a la persona, con copia a los marcados en el evento `destacados_agente`.
   - **WhatsApp** `scm_destacados_agente_funcionario_v1`:
     - A la persona le llega siempre, con un botón a *Mis solicitudes de destacado* (`StaffPanelLink`, destino `destacados_mis_solicitudes`).
     - A los marcados les llega con un botón a *Por activar* (`destacados_pendientes`).
     - Si solo hubo cancelaciones, va solo el correo.

Comandos:

```bash
php bin/highlight-agent.php                  # simula y consulta la IA (no cambia nada)
php bin/highlight-agent.php --sin-ia         # simula con el orden calculado
php bin/highlight-agent.php --solo-cancelar  # solo cancelaciones (agregar --aplicar)
php bin/highlight-agent.php --aplicar        # lo hace de verdad
```

> **Ojo:** en local, `bootstrap/app.php` se conecta a la **base de producción** (remota). Correr `--aplicar` desde la PC escribe en producción.

### Botón «Llenar cupos libres»

- Está en *Promoción › Destacados en portales* y solo lo ve quien tiene `destacados_administrar`. Los demás ven «Solo consulta».
- Corre lo mismo que el cron, con la IA del servidor:
  - `commercial_highlight_agent_start` cancela y devuelve las personas con cupos libres;
  - después, `commercial_highlight_agent_person` corre una vez por persona, en peticiones separadas para no pasar el límite de tiempo de la petición web.
- Muestra el loader `SCMLoader` con el ícono `ai`, el nombre de la persona en curso y un resumen al final.

### Archivos tocados

| Archivo | Cambio |
|---|---|
| `src/Commercial/CommercialHighlights.php` | `CANCELLED`, `PUBLIC_STATES`, `cancelNonPublic`, `highlightNow`, `publicSql`, `onePropertySql`, `request(..., $note, $notify)` |
| `src/Commercial/CommercialHighlightsAdmin.php` | Por activar y uso: solo públicos, sin duplicados |
| `src/Commercial/CommercialHighlightsAgent.php` | **nuevo**: el agente completo |
| `bin/highlight-agent.php` | **nuevo**: script del cron |
| `src/Commercial/CommercialAccessPolicy.php` | `cargoCanAct(cargo, acción)` |
| `src/Commercial/CommercialInternalNotifications.php` | evento `destacados_agente` (correo y WhatsApp) |
| `src/Support/StaffPanelLink.php` | destino `destacados_mis_solicitudes` |
| `src/Http/Controller/CommercialApiController.php` | `highlightNow`, `highlightAgentStart`, `highlightAgentPerson`, `can_activate` |
| `src/Http/Api/CommercialActionRouter.php` | las 3 acciones nuevas |
| `public/assets/js/commercial-dashboard.js` | casilla «Ya lo destaqué», `openHighlightAgent` |
| `src/Views/Promotion/HighlightsAdminView.php` | botón «Llenar cupos libres» |
| `src/Views/CommercialDashboardView.php` | insignia «Cancelada» |
| `tests/Unit/CommercialHighlightsAgentTest.php` | **nuevo**: 10 pruebas |
| `docs/destacados-agente.md`, `docs/plantillas-whatsapp-inmuebles.md`, `README.md` | documentación |

### Commits en `main`

- `fe06ba8`: no públicos, Destacar ya y el agente.
- `a27c7e2`: respaldo de los permisos antes de dárselos a Daniela.
- `c88879a`: arreglo de los códigos duplicados y respaldo del paso de los cupos Black.
- `7553228`: el botón «Llenar cupos libres» y el WhatsApp.

## 4. Qué se hizo en producción (datos)

- **Se cancelaron las 8 solicitudes de arrendados**: ids 291, 292, 308, 311, 404, 406, 421 y 423.
- **Permisos del cargo 1** (Daniela, cuenta 3): vistas Inmuebles y Promoción, las acciones `destacados_gestionar` y `destacados_administrar`, Promoción › `destacados_portales` e Inmuebles › `destacados` y `mis_solicitudes`. Respaldo: `docs/respaldos/destacados-permisos-daniela-2026-12-21.json`.
- **Notificaciones internas**: la cuenta 3 quedó marcada en `destacado_solicitado`, `destacado_liberado` y `destacados_agente`.
- **Los 25 cupos Black** pasaron de la cuenta 1443 a la 3. La 3 tiene 24 libres; la 1443 tiene 1 usado de 0 asignados. Respaldo: `docs/respaldos/destacados-cupos-black-daniela-2026-12-21.json`.
- **Primera corrida real** (21-dic), con el orden calculado, sin IA, desde local:
  - **111 solicitudes**: Jocabeth 35, Kellys 7, Mónica 35, Nancy 31 y Roberto 3.
  - La de Mónica en Gold falló por el código duplicado 107370. Se corrigió y se creó a mano (id 542).
  - Quedaron llenos todos los portales, salvo los Black de Daniela.
  - Salieron 6 correos con copia a sucasacomercial@gmail.com.
- **Cron montado por el usuario en hPanel** (21-dic):
  ```
  30 12 * * 1-5 /usr/bin/php /home/u350704768/public_html/dashboard-comercial/bin/highlight-agent.php --aplicar
  ```
  Corre de lunes a viernes a las 7:30 a. m., hora de Colombia. No hay SSH para revisarlo; se comprueba en la base de datos (ver la sección 6).
- **Plantilla de WhatsApp** `scm_destacados_agente_funcionario_v1`: el usuario la creó en Meta el 21-dic. En el código ya está siempre activa.

## 5. Pendiente / por revisar

- [ ] **Que Meta apruebe** `scm_destacados_agente_funcionario_v1`. Mientras no esté aprobada, la cola marca el WhatsApp como fallido y el correo sale igual.
- [ ] Confirmar que el **servidor tiene el código de `main`** (incluido el commit `7553228`) y que el `.env` del servidor tiene **`MINIMAX_API_KEY`**. Sin la clave, el agente usa el orden calculado.
- [ ] Revisar que **el cron sí corre**. Después de un día hábil, debe haber una corrida nueva en el historial o en la cola.
- [ ] **Probar el WhatsApp** cuando Meta apruebe la plantilla:
  1. Cancelar o liberar una solicitud de prueba.
  2. Tocar «Llenar cupos libres».
  3. Comprobar que el WhatsApp llega al dueño del cupo y a Daniela.

  Hoy no hay cupos libres fuera de los Black de Daniela, así que el primer WhatsApp real saldrá cuando se libere alguno.
- [ ] Ver si Daniela está usando **Destacar ya** con sus 24 cupos Black libres. El agente no los llena.
- [ ] Ver si se están **activando las 111 solicitudes** en *Por activar*. El agente solo las pide; alguien tiene que activarlas en el portal.

## 6. Cómo comprobar en la base

- **Cola de envíos:** tabla `skc_notification_queue`, **sin** prefijo `wp_`. Filtrar por `project_code = 'dashboard-comercial'` y `source_module` que empiece por `inmuebles-destacados-agente`. Por ejemplo, `inmuebles-destacados-agente-whatsapp` es el WhatsApp.
- **Corridas del agente:** buscar en `wp_jet_cct_historial_del_inmueble` el texto «La pidió el agente de destacados».
- **Cancelaciones automáticas:** filas de `wp_skc_destacado_solicitudes` con `estado = 'cancelada'` y `completado_por_nombre = 'Sistema'`.

## 7. Verificación usada

```bash
php tools/lint.php
.vendor-test-junction/bin/phpunit
.vendor-test-junction/bin/phpstan analyse --memory-limit=1G   # unos 46 errores que ya existían, ninguno de destacados
npm run build:css                                              # si se agregan clases de Tailwind
```

- `tools/check-commercial-access-ui.cjs` pasa.
- `check-commercial-calendar.cjs` falla en «El mes ofrece crear en días ya pasados». Es un problema anterior, ajeno a destacados.
- Playwright vive en `control-servicios-inmobiliarios/node_modules`. En esta PC se usó `channel: 'msedge'` porque no había Chromium.

## 8. Notas para seguir

- Los cambios a destacados se hacen en este panel. Si se copia lógica de `portales-sucasa` (`WordPressHighlightService` y `WordPressHighlightAdminService`), se deja una nota con el archivo de origen. Diferencia deliberada: aquí, un límite general de 0 significa «sin límite».
- `docs/respaldos/llamadas-marcadas-no-merece-2026-11-28.json` ya estaba modificado antes de este trabajo y **no** es de destacados. No se ha incluido en ningún commit.
