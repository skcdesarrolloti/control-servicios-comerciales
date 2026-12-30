# Campañas y resultados

De qué campaña llegó cada cliente, cuánto costó y qué negocios dejó. Son las reglas que aprobó gerencia el 24 de diciembre de 2026 (decisión 1). Está en **Promoción › Campañas y resultados**, en prueba (`ModuleActivation::CAMPAIGNS`).

## Cómo se usa

1. **Campañas.** Se crea con su nombre, fechas, medios, a quién va dirigida, responsable, presupuesto aprobado y un **código** corto, por ejemplo `VENTAMAR27`. El código no se cambia después, porque ya está en los anuncios.
2. **La referencia.** El mensaje del anuncio, del QR o de WhatsApp lleva «Ref. VENTAMAR27». Los enlaces llevan `utm_campaign=ventamar27`: el Generador UTM ya ofrece la campaña.
3. **La llamada.** Si el texto que se pega al registrar la llamada trae la referencia o el enlace, el contacto queda unido a la campaña solo (`bin/follow-up-worker.php`, una vez por hora). Si no la trae pero se sabe, se anota en la tarea, en **Origen y canal**, con cuándo fue, cómo se sabe y el motivo.
   - **Publicaciones.** Cada publicación tiene su propia referencia, que no cambia (`IG114086R01`), y pertenece a una sola campaña. Va en el mensaje («Ref. AR27ENE · Pieza IG114086R01») o en el enlace como `utm_content`. Si el texto nombra dos de la misma campaña, no se elige ninguna. Editar después la descripción de la llamada no la borra.
4. **Gasto.** Una línea por cada línea de la factura, o varias pegadas desde la hoja de cálculo. Sin número de soporte no entra. Una factura con varias campañas se parte en varias líneas.
5. **Resultados.** Los calcula Reportes; el panel no cuenta nada.

## Reglas

- **Una oportunidad por necesidad**, aunque el cliente escriba por cuatro portales. Del propietario, una por inmueble y para qué lo ofrece. Tener el mismo teléfono no une a nadie.
- Cuenta para el **primer contacto que se puede comprobar, por la fecha en que ocurrió**, no por la de cuando se escribió. Los demás ayudaron (asistencias).
- Si solo se sabe el medio, la campaña queda sin identificar. **Nunca se deduce del nombre de un portal.**
- Dos primeros contactos que no cuadran van a «Por revisar» y se corrigen en Origen y canal.
- Un negocio cuenta una vez. El mes en que llegó el cliente y el mes en que se cerró van aparte.
- **Gasto:** asignado + sin usar + por asignar = lo que dicen los soportes. En una suscripción se asignan los días de cupo usados; el resto es capacidad pagada sin usar.
- Sin gasto con soporte, los costos salen «Falta el gasto con soporte», nunca en cero. Tampoco hay eficacia (no hay meta de calificadas) ni rentabilidad (falta el ingreso neto por negocio).
- Que un cliente llegara por una campaña no prueba que sin ella no habría llegado.

Ejemplo de control de gerencia: $600.000, 12 calificadas y 2 negocios dan $50.000 por calificada y $300.000 por negocio.

## Quién lo ve

| Qué | Permiso |
| --- | --- |
| Ver la pantalla | Subpestaña `atribucion` de Promoción (hay que marcarla) |
| Crear campañas y registrar gasto | `atribucion_gestionar` |
| Anotar la campaña en una tarea | `origen_corregir`, y según Activación › Campañas y origen |

Los resultados piden `rol=gerencia` a Reportes: con otro rol responde 403. No traen nombres, teléfonos ni tareas.

## Tablas

Se crean solas al usarlas. Nada se borra: cambiar o quitar deja la fila anterior con su motivo.

- `wp_scm_mkt_campaigns`: una fila por versión; vale la última de cada `campana` (CMP-0001).
- `wp_scm_mkt_costs`: `clave` es documento y línea, única entre lo vigente.
- `wp_scm_mkt_pieces`: una fila por versión; vale la última de cada `codigo`.
- `wp_scm_mkt_events`: `pieza` es la publicación, vacía si no se sabe. `evento` es único; volver a leer la misma llamada no repite el contacto.

Reportes las lee en `backend/CampanasMercadeo.php` (`reportes/mercadeo/campanas`): **un cambio de columnas o de valores va en los dos.** El reparto (`CampaignCosts::split`) y `CampanasMercadeo::repartir` son la misma cuenta.

## Lo que falta decidir

- Quién crea las campañas y quién registra el gasto.
- La meta aprobada de oportunidades calificadas, y de dónde sale el ingreso neto de SKC por negocio.
- El contrato o la factura de Ciencuadras, con sus días de cupo.
