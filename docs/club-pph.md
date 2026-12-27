# Club PPH en el panel comercial

El Club PPH sale de WordPress y del formulario `actores/club-pph/registro.php` y queda en el panel:

- **Actividades comerciales › Registrar › Club PPH**: abre la pestaña con el formulario de registro (`?tab=club_pph&abrir=registrar`).
- **Actividades comerciales › Registros › Club PPH**: todos los aliados del equipo (antes `mi-cuenta/club-pph`).
- **Mi portafolio › Mis Club PPH**: solo los aliados a cargo de la persona (`id_empleado` exacto), también para administradores.
- **Registros › Historial de puntos PPH, Premios otorgados PPH y Fondo PPH**: las páginas del menú `mi-cuenta/menu-pph`. También se abren desde las pestañas de la parte de arriba del Club PPH.
- **Configuración › Actividades comerciales › Club PPH**: el sistema de puntos (antes `mi-cuenta/configuracion-pph`).

## Qué hace

- **Registrar aliado** (permiso `pph_registrar`). Las reglas son las del formulario anterior (`ClubPphRepository::create`):
  - asigna la siguiente tarjeta de bienvenida;
  - el aliado queda Bronce, activo y sin tarjeta física;
  - el teléfono no se puede repetir.
  - Familiar, Amistad y Funcionario (`ClubPphService::CARGOS_SIN_COPROPIEDAD`) no trabajan en una propiedad horizontal: el formulario (registro y edición) oculta "Propiedad horizontal donde trabaja" y su barrio, el servidor no los pide y los guarda vacíos. El listado muestra "No aplica".
  - Si lo refirió otro aliado (por su tarjeta), ese aliado suma un referido y recibe los puntos de `cantidad_por_referido` de `wp_jet_cct_puntos_pph`, multiplicados por su membresía (plata, oro o platino). Esos puntos quedan en `wp_jet_cct_historial_puntos_pph`.
  - El consultor/a es quien registra. Quien ve todo el equipo puede elegir otro.
  - Se guarda el `id_empleado` real de `wp_jet_cct_funcionarios`. El formulario anterior guardaba el ID de usuario de WordPress.
- **Listado**:
  - Filtros: búsqueda (nombre, tarjeta, teléfono, documento o propiedad horizontal), cargo, mes de cumpleaños, consultor/a y fecha de registro.
  - Pastillas: Activos, Inactivos, Sin tarjeta, Interesados en el fondo, En el fondo e Información incompleta.
  - Totales de aliados y de puntos acumulados.
  - El teléfono abre WhatsApp.
- **Editar** y **Agregar al fondo** (permiso `pph_editar`): solo los aliados propios, o todos si el cargo ve el equipo.
  - Editar cambia los datos, si está activo, si tiene la tarjeta física, el interés en el fondo y las observaciones.
- **Aviso de aliado nuevo** (`pph_registrado`, en **Configuración › Notificaciones internas › Club PPH**):
  - Al consultor/a del aliado, por correo y WhatsApp, cuando lo registra otra persona.
  - A los marcados, por el canal elegido: de entrada solo correo.

## Qué le falta a la ficha (fase 26)

Respuesta a «SKC Red 04 · Calidad del Club PPH», punto 1. En prueba: Configuración › Seguimiento y calidad › Activación › **Ficha del Club PPH** (`ModuleActivation::PPH`).

**La alerta de antes** («Información incompleta», versión 1) es una marca guardada: `informacion_completa` distinta de «Si». Nace en «No» al registrar al aliado y nada en el panel la cambia, ni completar la ficha. No mira ningún dato. Se conserva como está: con ella se armó la lista inicial del piloto (221 fichas el 26-dic-2026).

**La regla nueva** (versión 2, `AllyFile`, `resources/club-pph/ficha.json`, copia igual en Reportes: `backend/club_pph_ficha.json`) sale si falta o está mal escrito un dato que el formulario pide como obligatorio:

| Grupo | Datos | ¿Causa la alerta? |
| --- | --- | --- |
| Indispensable | Nombre, cargo, teléfono, propiedad horizontal y su barrio | Sí |
| Sin respuesta | Sexo, cumpleaños, barrio y municipio donde vive | Sí |
| Opcional | Correo y documento | No |
| Aparte | Tarjeta física | No |

- Estados: sin dato, mal escrito, anotado sin confirmar, no aplica. «Confirmado» y «Prefiere no decirlo» salen del piloto de revisión: confirmado vale mientras el dato no cambie, y quien prefiere no decir un dato no queda con la alerta, salvo en lo indispensable.
- A Familiar, Amistad y Funcionario no se les pide la propiedad horizontal.
- Teléfono de Colombia: diez números, celular (3…) o fijo (60…). Cumpleaños: entre 14 y 100 años (criterio propio, por confirmar): hay fichas con la fecha del registro.
- Un cambio de regla es una versión nueva con su fecha, y va en los dos archivos. Los casos de prueba están en el mismo archivo.

El listado escondía el cumpleaños de quien nació antes de 1970 (su marca de tiempo es negativa). Por eso parecía que faltaba. Ya sale, también al editar.

### Conjuntos por ubicar

Subpestaña `conjuntos` (se marca en Permisos; pide ver todo el equipo) y permiso `pph_conjuntos` para decidir. Lista los conjuntos que en las fichas salen con varios barrios, con uno que no está en el directorio o con el nombre de otro barrio (Parque Heredia sale casi siempre como Ternera). Una persona elige el barrio, dice cómo lo comprobó y por qué. No cambia ninguna ficha: es una fila nueva en `wp_scm_pph_buildings` y vale la última; quitarla también es una fila. Vale para todo el equipo y para Reportes, aunque el módulo esté en prueba.

## Piloto de revisión (fase 29)

Respuesta a «SKC Red 04», puntos 2 y 3. En prueba: Activación › **Piloto del Club PPH** (`ModuleActivation::PILOT`). Subpestaña `piloto` y permiso `pph_revisar` (los dos se marcan en Permisos); corregir un dato pide también `pph_editar`. Sin ver todo el equipo, solo salen los aliados propios.

1. **La lista** (`wp_scm_pph_cohort`): las fichas con la marca de antes y altas hasta el 26-dic-2026 cuyo conjunto o barrio dice Parque Heredia, Manga o Castillogrande. Se guarda una vez y no cambia.
2. **Desde cuándo cuenta** (`wp_scm_pph_pilot_log`): lo pone quien ve todo el equipo. Se puede cambiar mientras no haya revisiones. Antes de esa fecha no se revisa.
3. **Revisar** (`wp_scm_pph_reviews`, solo se agregan filas). Abrir la ventana no cuenta. Vale la última; quien la hizo la puede quitar.

| Resultado | Qué pide |
| --- | --- |
| Quedó al día | Cada dato obligatorio confirmado, corregido o «prefiere no decirlo»; si trabaja ahí; por dónde se le encuentra; cómo se habló y dónde quedó |
| Falta algo | Qué falta y cuándo se vuelve a intentar |
| No se pudo contactar | Qué se intentó y cuándo se vuelve a intentar |
| Es la misma persona de otra ficha | La tarjeta de la otra. Las dos fichas se conservan |
| Ya no está en el Club | Cómo se supo. No lo inactiva: eso se hace en Editar |

- Qué confirmó queda con una huella del dato, no con el dato.
- Dónde trabaja y por dónde se le encuentra valen hasta la próxima revisión (se proponen 180 días; criterio propio, por confirmar).
- **Horas**: cada persona anota las suyas y otra, que vea todo el equipo, las confirma. Cambiarlas quita la confirmación.
- El panel no calcula indicadores: los cuenta solo Reportes (`backend/ClubPphPiloto.php`, `docs/club-pph.md`). Un cambio de columnas o de resultados va en los dos.

### Revista Esencia Inmobiliaria

Es una finalidad aparte (`ContactRestrictions::MAGAZINE`): aceptar ofertas no es aceptar la revista, ni al revés. Se registra con **Gestionar contacto** («Quiere la revista Esencia» o «No quiere la revista Esencia»), con prueba, fecha, versión del texto, medio y formato (digital, impresa o las dos). Los estados salen de `MagazinePreference`: sin decisión, la quiere, no la quiere o retiró su autorización. No cambia puntos, beneficios ni referidos.

En Envíos masivos, el tipo **Revista Esencia Inmobiliaria** exige esa autorización cuando la revisión antes de enviar está activa. «Impresa» no autoriza a enviarla por un mensaje.

## Historial, premios y fondo

Cada sección es una subpestaña de `club_pph` (`CommercialAccessPolicy::SUBVIEWS`), así que en **Permisos** se puede quitar una sección a un cargo. Todas usan el mismo alcance que los aliados: sin ver el equipo (y en Mis Club PPH), solo los movimientos de sus aliados, por la tarjeta de los aliados con su `id_empleado`.

- **Historial de puntos** (`wp_jet_cct_historial_puntos_pph`):
  - Pastillas por tipo: Cliente, Inmueble, Referido y Aviso.
  - Filtros: aliado o tarjeta, efectivo, inmueble, tarea, consultor/a y fechas.
  - El inmueble abre su ficha y la tarea abre su ventana dentro del panel (no la página de tickets anterior).
- **Premios otorgados** (`wp_jet_cct_recompensas_pph`): premio, cantidad y puntos reclamados. Filtros: aliado, tarjeta o premio, consultor/a y fechas.
- **Fondo PPH** (`wp_jet_cct_fondo_pph`):
  - Pastillas por protagonista: Aliado o Fundador.
  - Total de los aportes filtrados y, para quien ve el equipo, lo acumulado en el fondo (`fondo_pph` de `wp_jet_cct_puntos_pph`).
  - Los aportes de aliados descargan su cuenta de cobro firmada (`wp-content/uploads/pph_docs_firmados/`), con el loader de la marca.

## Configuración de puntos

**Configuración › Actividades comerciales › Club PPH** edita la primera fila de `wp_jet_cct_puntos_pph`. Es la misma fila que usaba WordPress, y de ella salen los puntos por referido del registro. Grupos:

- Factores constantes.
- Puntos a otorgar.
- Aumento según categoría.
- Rangos entre membresías (deben subir: Bronce < Plata < Oro).
- Préstamos del fondo.

Lo acumulado en el fondo no se edita aquí.

Las cuentas contables del fondo solidario (`gasto_por_bonificacion` y `obligacion_fondo_ahorro`) siguen en la página de WordPress: su lista sale de una consulta de JetEngine que no está en el código.

## Plantilla de WhatsApp

Créala en Meta con:
- Categoría **Utilidad**.
- Idioma **Spanish (COL)**.
- Variables de tipo **Número**.
- Pie de página `SKC SuCasa Inmobiliaria`.
- Sin seguimiento de enlaces.

### `scm_pph_registrado_funcionario_v1`

```text
Hola *{{1}}.*

Se registró un nuevo aliado en el Club PPH: *{{2}}*, con la tarjeta *#{{3}}*.

*Propiedad horizontal:* {{4}}.

*Registrado por:* {{5}}.

Puedes ver sus datos en el panel comercial desde el botón.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos:

- `{{1}}` Jocabeth
- `{{2}}` Deivis Puello Payares
- `{{3}}` 13158
- `{{4}}` Punta Alta Alto Faro (si el cargo es Familiar, Amistad o Funcionario, que no trabajan en una propiedad horizontal: `No aplica (Familiar)`)
- `{{5}}` Royner Guardo

Botón **Ir al sitio web**, URL **Dinámica**, texto `Ver aliado`:

- URL del sitio web: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/?tab=club_pph&pp_q={{1}}`
- URL de muestra: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/?tab=club_pph&pp_q=13158`

## Pendiente (siguientes fases)

Acciones de WordPress que faltan. Sus formularios son popups que se cargan aparte; para traerlos hace falta guardar esas páginas o abrirlas en el navegador.

- Fondo PPH:
  - transferir puntos al fondo;
  - reclamar fondo;
  - validación para préstamo.
- Rifa PPH (`mi-cuenta/rifa-pph`).
- Cuentas contables del fondo solidario en la configuración.
- Realizar tarjeta, cumpleaños, autorización de imagen y subir firma.
- Añadir aviso con aliado. Ya existe **Añadir aviso** en el panel.
