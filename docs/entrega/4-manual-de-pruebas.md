# 4. Manual de pruebas

Cada prueba dice qué necesitas, los pasos y qué debe pasar. La misma guía está en [PDF](Guia-de-pruebas.pdf). Marca el resultado en la [lista de comprobación](6-lista-de-comprobacion.md).

## Antes de empezar

- **Empieza en la copia local.** Ahí los datos son ficticios y nada le llega a un cliente. Cómo encenderla: [Qué debo activar o crear](8-que-activar-o-crear.md).
- **En producción**, los módulos en prueba solo te salen a ti. Usa casos reales y fíjate en «¿Cambia datos?».
- **Para cada fase hay datos listos.** `db-local/LEEME.md` dice qué archivo recargar.

| Usuario de la copia | Cargo | Para probar |
|---|---|---|
| `demo` (Laura Demo) | Gerente | Todo; los módulos en prueba son suyos |
| `carlos` | Consultor/a | Que no vea ni cambie lo que no le toca |

## En todas las pruebas revisa también

| Caso | Qué hacer | Debe pasar |
|---|---|---|
| Campo vacío | Guardar sin llenar lo obligatorio | Dice qué falta y no guarda |
| Dato extremo | Un número enorme, cero o una fecha pasada | Lo rechaza o avisa |
| Texto largo o con comillas | Pegarlo en una nota | Se guarda y se ve igual |
| Doble clic en Guardar | Pulsar dos veces rápido | Guarda una sola vez |
| Sesión cerrada | Salir en otra pestaña y guardar | Pide entrar de nuevo y no pierde lo escrito |
| Sin permiso | Repetir con `carlos` | No ve la opción o le dice que no puede |
| Celular | Abrir la misma pantalla | Nada se sale de la pantalla |

## Fase 1. Historial de precio y características

**Objetivo.** Comprobar que cada cambio del inmueble queda guardado.

| | |
|---|---|
| Ruta | Inmuebles › Públicos › Editar |
| Necesitas | Permiso para editar inmuebles. |
| Datos en la copia local | Cualquier inmueble 70001 a 70016 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Media |
| Ya se probó | Pendiente de recorrer; las reglas tienen pruebas automáticas |

1. Abre un inmueble público y cambia el precio.
2. Guarda.
3. Abre el historial del inmueble.

**Debe pasar:** El historial muestra el precio de antes, el nuevo, la fecha y quién lo cambió.

**Caso difícil:** Guardar sin cambiar nada no debe agregar una fila.

**Datos:** `wp_scm_property_changes` solo agrega filas.

## Fase 2. Ficha del cliente

**Objetivo.** Guardar lo que busca el cliente sin perder lo anterior.

| | |
|---|---|
| Ruta | Tarea de arriendo o venta › Ficha del cliente |
| Necesitas | Permiso «Ficha del cliente». |
| Datos en la copia local | Tareas 5251 a 5258 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Alta |
| Ya se probó | Aprobada en la copia local |

1. Abre la tarea y toca Ficha del cliente.
2. Llena tipo, barrios y presupuesto.
3. Guarda y vuelve a abrir.
4. Cambia el presupuesto y guarda otra vez.

**Debe pasar:** Se ve lo último guardado y el historial conserva lo anterior.

**Caso difícil:** Un tope ampliado menor que el presupuesto se rechaza.

**Datos:** `wp_scm_client_requirements`: una fila nueva por cada cambio.

## Fase 3. Origen y canal

**Objetivo.** Corregir de dónde llegó el cliente sin tocar el medio.

| | |
|---|---|
| Ruta | Tarea › Origen y canal |
| Necesitas | Permiso «Origen y canal: corregir». |
| Datos en la copia local | Tareas 5231 a 5240 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Media |
| Ya se probó | Pendiente de recorrer; las reglas tienen pruebas automáticas |

1. Abre Origen y canal.
2. Elige dónde nos conoció y por dónde escribió.
3. Escribe el motivo y guarda.

**Debe pasar:** La tarea muestra el origen corregido y el medio registrado sigue igual.

**Caso difícil:** Sin motivo no deja guardar.

**Datos:** `wp_scm_task_origins`; el campo `medio` no cambia.

## Fase 4. Ofertas de compra

**Objetivo.** Registrar cuánto ofreció un comprador y qué respondió el propietario.

| | |
|---|---|
| Ruta | Tarea de venta › Ofertas de compra |
| Necesitas | Permiso «Ofertas de compra». |
| Datos en la copia local | Tareas de venta 5221 a 5224 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Media |
| Ya se probó | Pendiente de recorrer; las reglas tienen pruebas automáticas |

1. Agrega una oferta con su valor.
2. Registra la respuesta del propietario.

**Debe pasar:** La oferta queda con su respuesta y sale en el historial.

**Caso difícil:** En una tarea de arriendo la opción no sale.

**Datos:** `wp_scm_purchase_offers`.

## Fase 5. Avisos a propietarios

**Objetivo.** Preguntar al propietario si su inmueble sigue disponible.

| | |
|---|---|
| Ruta | Inmuebles › Avisos a propietarios |
| Necesitas | Módulo «Avisos a propietarios» en prueba contigo. Permiso «Avisos a propietarios». |
| Datos en la copia local | Inmueble 70205 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Crítica |
| Ya se probó | Aprobada en la copia local |

1. Busca un inmueble Sin avisar.
2. Pide el informe.
3. Apruébalo.
4. Abre el enlace que te llega y responde.

**Debe pasar:** El mensaje te llega a ti, no al propietario. La respuesta se ve en la lista.

**Caso difícil:** Pedir dos veces el mismo inmueble no manda dos mensajes.

**Datos:** `wp_scm_owner_notices`. En prueba no se crea la solicitud del propietario.

## Fase 6. Captaciones por revisar

**Objetivo.** Que ninguna captación se cierre sin decir con qué inmueble.

| | |
|---|---|
| Ruta | Actividades › Gestión de tareas › Captaciones por revisar |
| Necesitas | Módulo «Controles de captación» en prueba contigo. Permiso «Captaciones por revisar». |
| Datos en la copia local | Tareas 5201 a 5212 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Alta |
| Ya se probó | Aprobada en parte: abre sin errores en la copia local; las reglas, con pruebas automáticas |

1. Cierra una captación como Captado: pide el inmueble.
2. Cierra otra como Duplicado: pide la otra tarea.
3. Traslada una y pide a la otra persona que la acepte o la devuelva.

**Debe pasar:** Lo que falte sale en la lista con su motivo.

**Caso difícil:** Escribe un código que no existe: no deja guardar.

**Datos:** `wp_scm_captation_*`. La meta cuenta solo las nuevas, nunca las recaptaciones.

## Fase 7. Metas aprobadas

**Objetivo.** Tener las metas con su versión y quién las aprobó.

| | |
|---|---|
| Ruta | Reportes gerenciales › Presupuestos › Metas aprobadas |
| Necesitas | Entrar como administrador. |
| Datos en la copia local | Año 2027 |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Media |
| Ya se probó | Aprobada en parte: abre sin errores en la copia local; las reglas, con pruebas automáticas |

1. Abre Metas aprobadas de 2027.
2. Revisa qué metas faltan.

**Debe pasar:** Las que no están cargadas dicen «sin meta», no cero.

**Caso difícil:** Una sesión de consultor/a no puede aprobar.

**Datos:** Cada aprobación es una versión nueva.

## Fase 8. Cifras del informe al propietario

**Objetivo.** Que el informe traiga cifras reales.

| | |
|---|---|
| Ruta | Inmuebles › Avisos a propietarios › Ver informe |
| Necesitas | `REPORTES_API_TOKEN` en el .env. |
| Datos en la copia local | Inmueble 70205 |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Alta |
| Ya se probó | Aprobada en la copia local |

1. Abre un informe.
2. Compara interesados, cotizaciones y visitas con las tareas del inmueble.

**Debe pasar:** Las cifras coinciden. Lo que no se sabe dice «Por confirmar».

**Caso difícil:** Si Reportes no responde, no sale ningún mensaje.

**Datos:** Solo lectura.

## Fase 9. Respuesta del propietario

**Objetivo.** Que el propietario responda y califique.

| | |
|---|---|
| Ruta | Enlace del mensaje (celular) |
| Necesitas | Haber aprobado un informe en prueba. |
| Datos en la copia local | Inmueble 70205 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Alta |
| Ya se probó | Pendiente de recorrer; las reglas tienen pruebas automáticas |

1. Abre el enlace en el celular.
2. Descarga el PDF.
3. Responde «Cambió el precio» y califica.

**Debe pasar:** La respuesta llega al panel y el PDF sale con membrete.

**Caso difícil:** Un enlace alterado o vencido no abre.

**Datos:** El consultor/a nunca ve la calificación.

## Fase 10. Cierre de ventas y retomas

**Objetivo.** Saber por qué se perdió cada venta y cada arriendo.

| | |
|---|---|
| Ruta | Tarea › Cerrar o Postergar |
| Necesitas | Módulo «Cierre de ventas» en prueba contigo. |
| Datos en la copia local | Tareas 5221 a 5224 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Crítica |
| Ya se probó | Aprobada en la copia local |

1. Cierra una tarea de venta.
2. Responde «¿Qué pasó con el cliente?».
3. Posterga otra con fecha.
4. Corrige la fecha de retoma.

**Debe pasar:** El motivo queda guardado. Corregir la fecha cambia la misma fila.

**Caso difícil:** Sin motivo no deja cerrar.

**Datos:** `wp_scm_task_closures`: una fila por cierre o postergación.

## Fase 11. Valor contratado por m²

**Objetivo.** Ver por barrio lo que de verdad se firmó.

| | |
|---|---|
| Ruta | Reportes gerenciales › Valor contratado por m² |
| Necesitas | Entrar a Reportes desde el botón del panel. |
| Datos en la copia local | Año 2026 |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Media |
| Ya se probó | Pendiente de recorrer; las reglas tienen pruebas automáticas |

1. Abre el informe.
2. Filtra un barrio y un tipo.
3. Abre un negocio y compáralo con su hoja de cierre.

**Debe pasar:** El canon es el de la hoja de cierre y el área la del mandato.

**Caso difícil:** Un barrio con pocos negocios lo dice y no promedia.

**Datos:** Solo lectura.

## Fase 13. Correcciones del mapa y las muestras

**Objetivo.** Que el mapa respete los filtros.

| | |
|---|---|
| Ruta | Mapa de cobertura; Inmuebles › Precios atípicos |
| Necesitas | Permiso del Mapa de cobertura. |
| Datos en la copia local | Barrio Manga |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Media |
| Ya se probó | Aprobada en parte: las muestras, en la copia local; el mapa se revisó en producción al instalarla |

1. Marca solo Arriendo y abre Manga.
2. Marca solo Venta.
3. En Precios atípicos toca Recalcular.

**Debe pasar:** Las cifras cambian con el filtro. Con solo Venta no sale nada de arriendo.

**Caso difícil:** Sin inmuebles en el filtro dice que no hay datos.

**Datos:** Solo lectura.

## Fase 14. Aprobar y revisar el informe

**Objetivo.** Que nada le llegue al propietario sin aprobación.

| | |
|---|---|
| Ruta | Inmuebles › Avisos a propietarios › Por aprobar |
| Necesitas | Permiso «Avisos a propietarios: aprobar». |
| Datos en la copia local | Inmueble 70205 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Crítica |
| Ya se probó | Aprobada en la copia local |

1. Devuelve un informe con un motivo.
2. Pídelo de nuevo y apruébalo.
3. A los 15 días, registra la revisión.

**Debe pasar:** Devuelto no sale. Aprobado sale una vez. La revisión aparece en su fecha.

**Caso difícil:** Si cambian las cifras, hay que aprobar otra vez.

**Datos:** `wp_scm_owner_approvals` y `wp_scm_owner_reviews`.

## Fase 15. Ventas por revisar

**Objetivo.** Separar las ventas nuestras de las de otros.

| | |
|---|---|
| Ruta | Inmuebles › Ventas por revisar |
| Necesitas | Permiso «Ventas por revisar». |
| Datos en la copia local | Tareas 5221 a 5223, inmuebles 70221 a 70225 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Crítica |
| Ya se probó | Aprobada en la copia local |

1. Abre un caso Por revisar.
2. Di si la venta fue nuestra o de otra persona.
3. Si fue nuestra, sube el soporte.

**Debe pasar:** El caso pasa a su grupo y los conteos cambian.

**Caso difícil:** Una venta nuestra sin soporte queda sin confirmar.

**Datos:** `wp_scm_sale_reviews`. Cambia las metas: hazlo solo con casos reales comprobados.

## Fase 15. Retomas y motivos con soporte

**Objetivo.** Saber cómo se comprobó lo que dijo el cliente.

| | |
|---|---|
| Ruta | Tarea › Postergar |
| Necesitas | Módulo «Soporte de retomas y motivos» en prueba contigo. |
| Datos en la copia local | Tarea 5224 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Alta |
| Ya se probó | Aprobada en la copia local |

1. Posterga diciendo que lo pidió el cliente: pide el soporte.
2. Posterga con «No hemos podido hablarlo».

**Debe pasar:** Sin haber hablado, la fecha es de 5 días hábiles como máximo.

**Caso difícil:** Una fecha más lejana se rechaza.

**Datos:** `soporte_tipo` y `soporte_id` en `wp_scm_task_closures`.

## Fase 16. Comisionistas

**Objetivo.** Avisar qué se le puede compartir a un comisionista.

| | |
|---|---|
| Ruta | Llamadas › Editar; Tarea |
| Necesitas | Módulo «Comisionistas» en prueba. Permiso «Comisionistas: corregir». |
| Datos en la copia local | Tareas 5231 a 5240 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Media |
| Ya se probó | Aprobada en la copia local |

1. Edita una llamada y marca que es comisionista.
2. Di cómo se sabe.
3. Abre su tarea.

**Debe pasar:** La tarea avisa que solo se comparte la ficha pública.

**Caso difícil:** Sin decir cómo se sabe no queda confirmado.

**Datos:** `wp_scm_broker_marks`. No pasa a otras llamadas del mismo celular.

## Fase 17. Búsquedas por calificar

**Objetivo.** Ver qué falta saber de cada cliente.

| | |
|---|---|
| Ruta | Actividades › Gestión de tareas › Búsquedas por calificar |
| Necesitas | Módulo «Calificación de búsquedas» en prueba. |
| Datos en la copia local | Tareas 5251 a 5258 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Alta |
| Ya se probó | Aprobada en la copia local |

1. Abre la lista.
2. Llena la ficha de una búsqueda.
3. Agrega un próximo paso con fecha.

**Debe pasar:** La tarea deja de decir qué falta y pasa a calificada.

**Caso difícil:** Calificar aunque falte algo pide motivo y permiso.

**Datos:** La primera calificación se conserva.

## Fase 18. Mapa de demanda

**Objetivo.** Ver en qué barrios buscan los clientes.

| | |
|---|---|
| Ruta | Mapa de cobertura › Analizar por › Demanda |
| Necesitas | Módulo «Mapa de demanda» en prueba. |
| Datos en la copia local | Noviembre de 2026 |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Media |
| Ya se probó | Aprobada en la copia local |

1. Elige Demanda.
2. Abre un barrio.
3. Mira las zonas pendientes por ubicar.

**Debe pasar:** Las búsquedas del mapa y las pendientes suman la base.

**Caso difícil:** Una zona amplia o de otro municipio no se pinta: sale aparte.

**Datos:** Ubicar una zona vale para todo el equipo (`wp_scm_zone_equivalences`).

## Fase 19. Campañas y resultados

**Objetivo.** Saber cuánto costó y qué trajo cada campaña.

| | |
|---|---|
| Ruta | Promoción › Campañas y resultados |
| Necesitas | Permiso «Campañas y resultados». Una factura. |
| Datos en la copia local | Tareas 5401 a 5418 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Alta |
| Ya se probó | Aprobada en la copia local |

1. Crea una campaña con su referencia.
2. Registra el gasto con su soporte.
3. Mira los resultados.

**Debe pasar:** El gasto suma solo si tiene soporte.

**Caso difícil:** Sin gasto o sin meta, el indicador dice por qué y no muestra cero.

**Datos:** `wp_scm_mkt_campaigns`, `_costs` y `_events`: nada se borra.

## Fase 20. Rutas en el mapa

**Objetivo.** Cambiar la ruta de un barrio con historial.

| | |
|---|---|
| Ruta | Mapa de cobertura › Analizar por › Rutas de avisos |
| Necesitas | Módulo «Rutas en el mapa» en prueba. Permiso «Rutas de avisos: cambiar». |
| Datos en la copia local | 248 barrios de prueba |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Crítica |
| Ya se probó | Aprobada en la copia local |

1. Elige un barrio y otra ruta.
2. Mira la vista previa.
3. Escribe el motivo y guarda.
4. Deshaz el cambio.

**Debe pasar:** Pasan los inmuebles que seguían la ruta. Deshacer deja todo como estaba.

**Caso difícil:** Las sugerencias nunca se aplican solas.

**Datos:** `wp_scm_route_changes`. En producción el cambio vale para todos: prueba primero en la copia local.

## Fase 21. Cómo va cada ruta

**Objetivo.** Comparar las rutas.

| | |
|---|---|
| Ruta | Mapa de cobertura › Rutas de avisos › Cómo va cada ruta |
| Necesitas | Igual que la anterior. |
| Datos en la copia local | Inmuebles 72001 en adelante |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Media |
| Ya se probó | Aprobada en la copia local |

1. Baja a la tabla.
2. Cambia «Pintar el mapa por».
3. Filtra por destinación.

**Debe pasar:** Los avisos de las rutas suman el total de Avisos en fachada.

**Caso difícil:** Con menos de 5 inmuebles no promedia.

**Datos:** Solo lectura.

## Fase 22. Avisos por resolver

**Objetivo.** Ver qué avisos piden trabajo hoy.

| | |
|---|---|
| Ruta | Avisos en fachada › Avisos por resolver |
| Necesitas | Módulo «Control de avisos» en prueba. |
| Datos en la copia local | Inmuebles 72001 en adelante |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Alta |
| Ya se probó | Aprobada en la copia local |

1. Abre la lista y filtra por motivo.
2. Pasa un inmueble a la ruta de su barrio.
3. Revisa el correo del día.

**Debe pasar:** Lo resuelto sale de la lista. Llega un solo correo al día.

**Caso difícil:** Un aviso puesto sin fecha no cuenta como al día.

**Datos:** `wp_scm_sign_incidents`: no duplica motivos.

## Fase 23. Aviso que vio el cliente

**Objetivo.** Saber qué aviso trajo la llamada.

| | |
|---|---|
| Ruta | Llamadas › Registrar (medio: aviso) |
| Necesitas | Módulo «Aviso que vio el cliente» en prueba. |
| Datos en la copia local | Inmuebles 72001 en adelante |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Alta |
| Ya se probó | Aprobada en la copia local |

1. Registra una llamada que llegó por un aviso.
2. Elige cuál vio.
3. Registra otra en la que no sabe y di por qué.

**Debe pasar:** La primera queda con su aviso y la segunda pendiente.

**Caso difícil:** Con otro medio no se pregunta.

**Datos:** `wp_scm_call_signs`: vale la última respuesta. El medio no cambia.

## Fase 24. Rendimiento de los avisos

**Objetivo.** Contar llamadas y negocios por aviso.

| | |
|---|---|
| Ruta | API de Reportes: `reportes/avisos-en-fachada/rendimiento` |
| Necesitas | Token de gerencia. La pantalla la hace Gestión Financiera. |
| Datos en la copia local | Marzo y abril de 2026 |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Media |
| Ya se probó | Aprobada en la copia local |

1. Consulta un mes cerrado.
2. Compara con el listado de avisos.

**Debe pasar:** Lo que no se puede saber sale vacío con su motivo.

**Caso difícil:** Sin token responde 401.

**Datos:** Solo lectura.

## Fase 25. Recuperaciones de Mercadeo

**Objetivo.** Anotar qué hizo Mercadeo para recuperar un cliente.

| | |
|---|---|
| Ruta | Tarea perdida o postergada › Recuperación de Mercadeo |
| Necesitas | Módulo «Recuperaciones de Mercadeo». Permiso. Una tarea que no sea tuya. |
| Datos en la copia local | Tarea 5607 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Crítica |
| Ya se probó | Aprobada en la copia local |

1. Abre la tarea perdida de otra persona.
2. Toca Recuperación de Mercadeo.
3. Di qué hiciste y elige el soporte.

**Debe pasar:** Queda registrada con tu nombre.

**Caso difícil:** El responsable de la tarea no puede registrarla.

**Datos:** `wp_scm_marketing_recoveries`. El ingreso sale de los cobros reales; sin ellos dice pendiente.

## Fase 26. Ficha del Club PPH

**Objetivo.** Ver qué le falta a cada aliado.

| | |
|---|---|
| Ruta | Club PPH › Aliados |
| Necesitas | Módulo «Ficha del Club PPH» en prueba. |
| Datos en la copia local | Aliados 90001 a 90040 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Media |
| Ya se probó | Aprobada en la copia local |

1. Filtra por «Le falta».
2. Abre una ficha y completa el dato.
3. Abre Conjuntos por ubicar.

**Debe pasar:** El aliado sale del filtro al completarlo.

**Caso difícil:** El correo, el documento y la tarjeta física no causan alerta.

**Datos:** Ubicar un conjunto vale para todos (`wp_scm_pph_buildings`).

## Fase 27. Bajas y pausas de publicidad

**Objetivo.** Que quien no quiere publicidad no la reciba.

| | |
|---|---|
| Ruta | Llamadas, Clientes o Club › Gestionar contacto; Notificaciones › Bajas y pausas |
| Necesitas | Módulo «Bajas de publicidad» en prueba. Permiso «Gestionar contacto». |
| Datos en la copia local | Rosa Ficticia |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Crítica |
| Ya se probó | Aprobada en la copia local |

1. Registra una baja.
2. Búscala en las otras listas.
3. Calcula un envío que la incluya.
4. Quita la baja con su prueba.

**Debe pasar:** Aparece de baja en todas las listas y no entra al envío.

**Caso difícil:** Quitar una negativa sin prueba se rechaza.

**Datos:** `wp_scm_contact_restrictions`. En producción lo registrado vale para todo el equipo.

## Fase 28. Revisión antes de enviar

**Objetivo.** Que la publicidad salga solo a quien la autorizó.

| | |
|---|---|
| Ruta | Notificaciones › Envíos masivos |
| Necesitas | Módulo «Revisión antes de enviar» en prueba. |
| Datos en la copia local | Rosa Ficticia |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Crítica |
| Ya se probó | Aprobada en la copia local |

1. Registra una autorización con su prueba.
2. Cierra la consulta del registro de excluidos.
3. Calcula un envío.
4. Registra una solicitud de datos.

**Debe pasar:** Solo entra quien autorizó. La solicitud queda con radicado y plazo.

**Caso difícil:** Un envío en domingo o festivo se corre al siguiente horario permitido.

**Datos:** `wp_scm_contact_permissions`, `wp_scm_rne_checks` y `wp_scm_data_requests`.

## Fase 29. Piloto del Club y revista Esencia

**Objetivo.** Revisar una lista fija de aliados.

| | |
|---|---|
| Ruta | Club PPH › Piloto de revisión |
| Necesitas | Módulo «Piloto del Club PPH» en prueba. Permiso. Una segunda persona para las horas. |
| Datos en la copia local | Aliados 90001 a 90040 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Alta |
| Ya se probó | Aprobada en la copia local |

1. Guarda la lista inicial.
2. Pon la fecha de inicio.
3. Revisa un aliado y anota el resultado.
4. Pide a otra persona que confirme las horas.

**Debe pasar:** La ficha cuenta al guardar la revisión, no al abrirla.

**Caso difícil:** Sin fecha de inicio no se puede revisar.

**Datos:** La lista inicial se guarda una sola vez y no cambia.

## Fase 30. Red de referidos

**Objetivo.** Saber cuántas personas distintas conocemos.

| | |
|---|---|
| Ruta | Reportes gerenciales › Red de referidos |
| Necesitas | Entrar como administrador. |
| Datos en la copia local | Se carga sola |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Media |
| Ya se probó | Aprobada en la copia local |

1. Abre el informe.
2. Filtra un barrio.
3. Mira a cuántas se les puede escribir.

**Debe pasar:** Una persona con varios papeles cuenta una vez.

**Caso difícil:** Dos dueños con el mismo celular siguen siendo dos personas.

**Datos:** Solo lectura.

## Fase 31. Segmentos

**Objetivo.** Guardar reglas para encontrar grupos.

| | |
|---|---|
| Ruta | Promoción › Segmentos |
| Necesitas | Módulo «Segmentos» en prueba. Permiso para guardar. |
| Datos en la copia local | Se carga solo |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Media |
| Ya se probó | Aprobada en la copia local |

1. Arma una regla y consúltala.
2. Guárdala, cámbiala y pausa la versión.

**Debe pasar:** Salen totales, nunca nombres. Cada cambio es una versión.

**Caso difícil:** Una regla pausada no se consulta.

**Datos:** `wp_scm_segments` guarda reglas, no personas.

## Fase 32. El inmueble correcto

**Objetivo.** Que la ficha y los botones usen el inmueble pedido.

| | |
|---|---|
| Ruta | Inmuebles › Todos |
| Necesitas | Ninguno especial. Vale para todos. |
| Datos en la copia local | Inmuebles 73501, 73900 y 73902 |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Crítica |
| Ya se probó | Aprobada en la copia local |

1. Busca el 12237 (en la copia, 73501).
2. Abre su ficha y su historial.

**Debe pasar:** La ficha es la de Crespo y el historial trae el contrato 715, no el 827.

**Caso difícil:** Lo que se contradice sale en «Registros por confirmar».

**Datos:** Cambiar el estado o trasladar afecta solo a ese inmueble.

## Fase 33. Lotes y datos por tipo

**Objetivo.** Saber a qué terreno corresponde el precio.

| | |
|---|---|
| Ruta | Inmuebles › Lotes y datos por completar |
| Necesitas | Módulo «Lotes y datos por tipo» en prueba. Permiso para validar. |
| Datos en la copia local | Inmuebles 74001 a 74007 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Alta |
| Ya se probó | Aprobada en la copia local |

1. Abre un lote.
2. Di qué terreno cubre el precio y con qué documento.
3. Cambia el precio del inmueble.

**Debe pasar:** Al cambiar el precio o el área, la validación deja de valer.

**Caso difícil:** «No» y cero son respuestas; vacío es dato que falta.

**Datos:** `wp_scm_property_land` y `wp_scm_property_type_data`.

## Fase 34. Avisos al llenar el inmueble

**Objetivo.** Ver lo que no cuadra antes de publicar.

| | |
|---|---|
| Ruta | Inmuebles › Editar, Actualizar o Publicar |
| Necesitas | Módulo «Avisos al llenar el inmueble» en prueba. |
| Datos en la copia local | Inmueble 74101 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Crítica |
| Ya se probó | Aprobada en la copia local |

1. Escribe un área muy alta: sale un aviso junto al campo.
2. Ve al último paso y mira «Datos que no cuadran».
3. Corrige uno y confirma otro diciendo por qué está bien.

**Debe pasar:** Publica solo cuando todo está corregido o confirmado.

**Caso difícil:** Un borrador se guarda siempre.

**Datos:** `wp_scm_property_checks`. Si el valor cambia, pregunta otra vez.

## Fase 35. Excepciones de precio

**Objetivo.** Permitir un precio raro solo con soporte y aprobación.

| | |
|---|---|
| Ruta | Inmuebles › Publicar; Inmuebles › Precios atípicos |
| Necesitas | Módulo «Excepciones de precio» en prueba. Dos personas. |
| Datos en la copia local | Inmuebles 75101 y 75102 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Crítica |
| Ya se probó | Aprobada en la copia local |

1. Publica con un precio fuera del rango.
2. Elige la razón y sube el soporte.
3. Otra persona lo aprueba hasta una fecha.

**Debe pasar:** Sin aprobación no se publica. Con ella sí, y solo con esos datos.

**Caso difícil:** Quien la pide no la puede aprobar.

**Datos:** `wp_scm_price_exceptions` solo agrega filas.

## Fase 36. Calidad de la captación

**Objetivo.** Medir con qué calidad entra cada captación nueva.

| | |
|---|---|
| Ruta | Inmuebles › Calidad de la captación |
| Necesitas | Módulo «Calidad de la captación» en prueba. Permisos de Captación y de Mercadeo. |
| Datos en la copia local | Inmuebles 76101 y 76102 |
| ¿Cambia datos? | Sí guarda |
| Prioridad | Alta |
| Ya se probó | Aprobada en la copia local |

1. Publica una captación nueva.
2. Evalúa los tres puntos de Captación.
3. Evalúa los dos de Mercadeo.

**Debe pasar:** Con 85 puntos o más queda aprobada.

**Caso difícil:** Con un punto pendiente no se aprueba.

**Datos:** Se evalúa lo que había al publicar, no la ficha de hoy.

## Fase 37. Amoblado al cierre

**Objetivo.** Saber si el arriendo se entregó con muebles.

| | |
|---|---|
| Ruta | Reportes gerenciales › Valor contratado por m² |
| Necesitas | Entrar a Reportes. |
| Datos en la copia local | Medido con la copia real del 9 de diciembre |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Media |
| Ya se probó | Aprobada: medida con datos reales del 9 de diciembre |

1. Abre Manga 2025.
2. Compara un negocio con su inventario de entrega.

**Debe pasar:** Dice sí, no, en parte o por confirmar.

**Caso difícil:** El contrato 454 debe salir por confirmar.

**Datos:** Solo lectura.

## Fase 38. Ventas con soporte (API)

**Objetivo.** Que cada venta diga su publicación y qué le falta.

| | |
|---|---|
| Ruta | API de Reportes: `reportes/negocios/cerrados?incluir_publicacion=1` |
| Necesitas | Token de gerencia. |
| Datos en la copia local | Medido con la copia real |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Alta |
| Ya se probó | Aprobada: medida con datos reales del 9 de diciembre |

1. Consulta enero a noviembre de 2026.
2. Busca la referencia 95470.

**Debe pasar:** Sale 1 venta nuestra, sin confirmar porque le falta el soporte.

**Caso difícil:** Una venta externa nunca suma como nuestra.

**Datos:** Solo lectura.

## Fase 39. Quién tuvo el inmueble (API)

**Objetivo.** Ver responsables y fechas antes del retiro.

| | |
|---|---|
| Ruta | API de Reportes: `reportes/ventas/historia` |
| Necesitas | Token de gerencia. |
| Datos en la copia local | Medido con la copia real |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Media |
| Ya se probó | Aprobada: medida con datos reales del 9 de diciembre |

1. Consulta `ref=22620&incluir_eventos=1`.
2. Compara con el historial del inmueble.

**Debe pasar:** Coincide con el historial. Una fecha dudosa lo dice.

**Caso difícil:** Sin token responde 401.

**Datos:** Solo lectura.

## Fase 40. De la cotización a la visita (API)

**Objetivo.** Ver cuántos cotizados llegaron a visita.

| | |
|---|---|
| Ruta | API de Reportes: `reportes/ventas/historia` |
| Necesitas | Token de gerencia. |
| Datos en la copia local | Medido con la copia real |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Media |
| Ya se probó | Aprobada: medida con datos reales del 9 de diciembre |

1. Consulta el 48263.
2. Cuenta sus cotizaciones y visitas en el panel.

**Debe pasar:** 4 cotizaciones y 3 visitas.

**Caso difícil:** Antes del 30 de julio de 2026 los portales salen sin dato.

**Datos:** Solo lectura.

## Fase 41. Demanda comprobada

**Objetivo.** Que el total respete los meses pedidos.

| | |
|---|---|
| Ruta | Reportes gerenciales › Demanda |
| Necesitas | Entrar a Reportes. |
| Datos en la copia local | Medido con la copia real |
| ¿Cambia datos? | No, solo mira |
| Prioridad | Alta |
| Ya se probó | Aprobada: medida con datos reales del 9 de diciembre |

1. Pide enero a noviembre de 2026 en arriendo.
2. Pide solo noviembre.

**Debe pasar:** El primero suma sus once meses. El segundo es menor.

**Caso difícil:** Un mes que no ha empezado dice que está abierto.

**Datos:** Solo lectura.

## La fase 12

Quedó dentro de la 19, por eso no tiene prueba propia.

## Las fases 38, 39 y 40

Son consultas de la API: todavía no tienen pantalla. Las muestra Gestión Financiera cuando las conecte. Para verlas antes hace falta el token de gerencia.

## Si una prueba falla

Anota la fase, el paso, qué esperabas, qué pasó, la hora y el número de la tarea o del inmueble. Agrega un pantallazo sin datos del cliente.
