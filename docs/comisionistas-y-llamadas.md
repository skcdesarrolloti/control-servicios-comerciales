# Comisionistas y llamadas unidas con su tarea

Fase 16. Responde «SKC · 2.2 Vínculo histórico entre Llamadas y tareas» y «Llamadas · Validación de contactos e intermediarios antes de publicar».
Nada bloquea a nadie, no se cambian registros de antes y no se deduce que alguien es comisionista por cuántas veces llama.

## Qué cambia en el panel

- **La llamada guarda cómo se supo** si es comisionista (`BrokerMarks`, tabla `wp_scm_broker_marks`, se crea sola). Cada respuesta es una fila y vale la última:

| Fuente | Qué es | ¿Cuenta como confirmado? |
| --- | --- | --- |
| `declaracion` | Lo dijo el cliente y la persona lo marcó | Sí |
| `verificacion` | Alguien lo comprobó (mensaje, perfil, convenio u otra forma) y escribió qué vio | Sí, con su fecha |
| `automatico` | Lo leyó la IA y nadie lo tocó | No |
| `sin_respuesta` | Por confirmar | No |

- **Editar llamada** muestra lo que se sabe y, con el permiso **Comisionistas** (`comisionista_verificar`), deja corregirlo. Lo comprobado solo cambia con otra comprobación. Vale para esa llamada: no pasa a otras del mismo celular.
- **La tarea avisa** «Es comisionista» y qué se puede compartir: la ficha pública y la visita acompañada.
- **Borrar una llamada** ligada por mismo interés deja una nota interna en su tarea.
- El aviso y la corrección nacen **en prueba** (Configuración › Seguimiento y calidad › Activación › Comisionistas). La fuente se guarda para todos desde que se instala: no se ve y no cambia nada.

Lo de antes: un **Si** sale como dicho por el cliente; un **No** sale sin confirmar, porque lo ponía solo el formulario.

## Lo que ya había y lo que faltaba

| Control | Estado | Dónde | Qué se hizo o falta |
| --- | --- | --- | --- |
| Celular, país, nombre y correo obligatorios, repetidos en el servidor | Operativo | Registrar llamada, `CommercialCallsService::validated` | — |
| Pregunta de comisionista en arriendo, venta y «Arriendo o venta» | Operativo | Registrar llamada | — |
| Llenado con IA sin suponer | Operativo desde la fase 13 | `CommercialCallsSmartFill::FIXED` | Queda «Por confirmar» y no cambia lo que respondió la persona |
| Fuente y fecha de la respuesta | Faltaba | `wp_scm_broker_marks` | Hecho, en prueba |
| Mismo celular con y sin 57 | Operativo | `CommercialCallsRepository::phoneClause`, compara los últimos 10 números | — |
| Teléfono compartido con correos distintos | Operativo | Historial del contacto | No junta personas: cada llamada guarda su nombre, su correo y su respuesta |
| Coincidencia solo por correo | Ausente | — | Dos celulares con el mismo correo son dos contactos. No se propone juntarlos solos |
| Mismo interés por varios medios | Operativo | «¿Qué es esta solicitud?» | Una tarea, varias llamadas, cada una con su medio |
| Dirección y propietario en lo que ve el cliente | Operativo | Cotización y vista pública de la tarea | No salen |
| Dirección, propietario y llaves en la ficha interna | Parcial | Ficha del inmueble | Las ve quien puede abrir esa ficha. No se separa por cargo: es una decisión de gerencia |
| Convenio vigente con alcance por inmueble | Ausente | — | Propuesta. Hoy solo se anota que hay un convenio |
| Incidentes, restricción, vencimiento y reversión | Ausente | — | Propuesta. No se construye sin que gerencia defina quién decide y con qué evidencia |

## Casos de aceptación

| Caso | Resultado |
| --- | --- |
| Mismo interesado por varios portales | Una búsqueda y varias llamadas |
| Dos búsquedas del mismo anuncio | Dos búsquedas, un inmueble, atención normal |
| Teléfono familiar con correos distintos | No se juntan ni heredan la respuesta |
| Teléfono con y sin 57 | Mismo contacto y una sola ficha de cliente |
| IA sin respuesta | Por confirmar |
| Llamada sin fecha | Sale con `estado_fecha` y sin afirmar que fue posterior |
| El mismo contrato en dos tareas | Una entrega: `id_contrato` se repite |
| Consultor o equipo piden las llamadas | 403 |
| Convenio vigente o vencido, incidentes | No aplica: no existen todavía |

Pruebas: `tests/Unit/BrokerMarksTest.php`, y en Reportes `tests/LlamadasVinculadasTest.php`. En la copia local: `db-local/seed-llamadas.sql` y `capturador/fase16.cjs`.

## Con datos reales

De enero a noviembre de 2026, en arriendo, salen los 18 clientes y las 36 búsquedas del documento de gerencia. Ninguno está confirmado como comisionista. En 12, la segunda tarea se abrió con la misma llamada de la primera: la herramienta de antes lo permitía y la llamada quedaba apuntando solo a la última. Desde noviembre de 2026 una llamada abre una sola tarea (`assertTaskPossible`). El detalle de cada caso está en `reportes/backend/docs/llamadas-vinculadas.md`.

## En Reportes (API 1.33.0)

`reportes/tickets/conversion/detalle` con `incluir_llamadas=1` (solo gerencia) y `recurrentes=1`. Ver `reportes/backend/docs/llamadas-vinculadas.md`.
