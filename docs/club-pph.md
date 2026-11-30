# Club PPH en el panel comercial

El Club PPH sale de WordPress y del formulario `actores/club-pph/registro.php` y queda en el panel:

- **Actividades comerciales › Registrar › Club PPH**: abre la pestaña con el formulario de registro (`?tab=club_pph&abrir=registrar`).
- **Actividades comerciales › Registros › Club PPH**: todos los aliados del equipo (antes `mi-cuenta/club-pph`).
- **Mi portafolio › Mis Club PPH**: solo los aliados a cargo de la persona (`id_empleado` exacto), también para administradores.

## Qué hace

- **Registrar aliado** (permiso `pph_registrar`). Las reglas son las del formulario anterior (`ClubPphRepository::create`):
  - asigna la siguiente tarjeta de bienvenida;
  - el aliado queda Bronce, activo y sin tarjeta física;
  - el teléfono no se puede repetir.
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
- `{{4}}` Punta Alta Alto Faro
- `{{5}}` Royner Guardo

Botón **Ir al sitio web**, URL **Dinámica**, texto `Ver aliado`:

- URL del sitio web: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/?tab=club_pph&pp_q={{1}}`
- URL de muestra: `https://sucasainmobiliaria.com.co/dashboard-comercial/public/?tab=club_pph&pp_q=13158`

## Pendiente (siguientes fases)

Opciones de `mi-cuenta/menu-pph` y acciones del listado de WordPress que faltan. Sus formularios son popups que se cargan aparte; para traerlos hace falta guardar esas páginas o abrirlas en el navegador.

- Historial de puntos (`mi-cuenta/historial-de-puntos-pph`).
- Premios otorgados (`mi-cuenta/recompensas-pph`).
- Fondo PPH (`mi-cuenta/fondo-pph`):
  - transferir puntos al fondo;
  - reclamar fondo;
  - validación para préstamo.
- Rifa PPH (`mi-cuenta/rifa-pph`).
- Configuración del sistema de puntos (`mi-cuenta/configuracion-pph`, fila de `wp_jet_cct_puntos_pph`). Iría como pestaña del menú **Configuración**.
- Realizar tarjeta, cumpleaños, autorización de imagen y subir firma.
- Añadir aviso con aliado. Ya existe **Añadir aviso** en el panel.
