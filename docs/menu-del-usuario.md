# Menú del usuario (Mi gestión)

Al dar clic en el nombre (arriba a la derecha) se abre el menú del usuario, como en el panel inmobiliario:

| Entrada | Qué muestra |
| --- | --- |
| Mi perfil | Datos de la persona (correo, celular, documento, sucursal), su cargo con el perfil del cargo (misión, KPIs, competencias…) y los cargos que tiene a cargo. |
| Mis políticas | Las políticas vigentes de su cargo, primero las que faltan por confirmar, con filtros (Por confirmar, Leídas, Todas), buscador, **Leer** y **Leí y entiendo**. El menú muestra cuántas faltan. |
| Mis funciones | Las funciones del cargo agrupadas por frecuencia, con buscador. |
| Mis presupuestos | Metas y ejecución del mes y del año, con las cifras del Reporte funcionario de Reportes. |
| Mi calificación | Promedio de las encuestas de atención de los dos paneles (30 días, 90 días y un año), con cuántos respondieron, a tiempo y resuelto. Nunca quién respondió ni los comentarios. Solo sale a quien ya se le está calificando: mientras la encuesta está en prueba, a esa persona. |

Debajo van accesos rápidos a Mis tareas, Mi calendario y Mis reportes (si el cargo tiene esas pestañas) y **Cerrar sesión**.
Todo se abre en popups sobre la vista actual; `?mi_vista=perfil|politicas|funciones|presupuestos` abre el popup al cargar.

## Permisos

Son consultas personales que tiene todo funcionario (como Mi gestión del panel inmobiliario): no se configuran por
cargo. Los endpoints (`commercial_me_*`, `CommercialProfileApiController`) responden solo con lo del `id_empleado` de la
sesión, nunca aceptan otro id, y si no se sabe quién es la persona no muestran nada.

## De dónde salen los datos

- Perfil, políticas y funciones: los CCT del Gestor organizacional (`funcionarios`, `cargos`, `areas_organizacion`,
  `politicas`, `funciones`). Se administran solo en el panel inmobiliario; aquí no se editan.
- «Leí y entiendo» se guarda en `wp_gpo_politica_lecturas`, la misma tabla del panel inmobiliario: una lectura
  confirmada en un panel queda confirmada en el otro. Una versión nueva de la política pide confirmarla otra vez.
- Mis presupuestos: la API de Reportes (`presupuestos/list`, `ejecucion/funcionario-mensual`,
  `ejecucion/snapshot-mes` para la oferta inmobiliaria y `ejecucion/mensual` con detalle). Como en el Reporte
  funcionario:
  - no aparecen las actividades retiradas (llamadas recibidas en Arriendo y en Venta);
  - «Numero de miembros vinculados» se muestra como «Numero de Miembros Vinculados al Fondo PPH»;
  - las llamadas recibidas y las tareas asignadas traen el conteo del mes por medio.

## Código

| Pieza | Archivo | Origen en el panel inmobiliario |
| --- | --- | --- |
| Perfil, políticas, funciones y lecturas | `src/Commercial/Profile/StaffProfileRepository.php`, `StaffHtmlSanitizer.php` | `OrganizationRepository`, `OrganizationPolicies`, `LegalHtmlSanitizer` |
| Presupuestos | `src/Commercial/Profile/CommercialBudgetReport.php` | `src/Modules/Metrics/EmployeeBudgetReport.php` |
| Endpoints | `src/Http/Controller/CommercialProfileApiController.php` (rutas en `CommercialActionRouter::PROFILE_ACTIONS`) | `HandlesOrganizationManager` |
| Menú y popups | `CommercialDashboardView::USER_MENU`, `public/assets/js/commercial-my-space.js` | `includes/header.php`, `organization-manager.js` |
| Pruebas | `tests/Unit/CommercialMySpaceTest.php`; navegador con `tests/Fixtures/commercial-my-space.php` | |
