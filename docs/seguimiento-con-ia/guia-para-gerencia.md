# Seguimiento comercial con IA: guía para gerencia

**SKC SuCasa Inmobiliaria · Panel comercial · Diciembre de 2026**

> Esta guía explica, sin lenguaje técnico, qué se va a construir en el panel comercial, para qué sirve y cómo cambia el trabajo de cada persona. El detalle técnico para el equipo de desarrollo está en [plan-de-implementacion.md](plan-de-implementacion.md) y la presentación en [presentacion-seguimiento-con-ia.pptx](presentacion-seguimiento-con-ia.pptx).
>
> **Estado: propuesta. Todavía no se ha construido nada.**

---

## 1. En una frase

El panel va a vigilar solo, en horario laboral, que cada cliente que busca arriendo reciba a tiempo su primera llamada, su cotización y su seguimiento. Si algo se atrasa, avisa primero al consultor/a y después al supervisor, con una sugerencia de la IA sobre qué hacer. Además, vamos a saber con datos **por qué** se gana o se pierde cada cliente y **en qué barrios** hay demanda que no estamos atendiendo.

## 2. Por qué lo necesitamos

- **Se pierden clientes por demora.** Hoy nadie se entera de que una tarea lleva horas sin respuesta hasta que ya es tarde. El cliente le escribe a otra inmobiliaria.
- **No sabemos con certeza por qué perdemos.** El motivo de cierre es una lista sencilla. No distingue entre «arrendó con otra inmobiliaria», «arrendó directo con el propietario» o «no sabemos qué pasó». Por eso las cifras de pérdida no son confiables.
- **El barrio se mezcla.** Hoy la tarea guarda un solo barrio. No se separa el barrio del inmueble que vio el cliente en el anuncio del barrio donde realmente quiere vivir. Así no sabemos dónde falta inventario.
- **La opinión del cliente no llega directo.** Lo que sabemos del cliente lo cuenta el mismo consultor/a que lo atendió.

**Referencia anual del documento de política:** 3.091 tareas de arriendo y 292 entregas aprobadas, cerca del 9,5 %. El objetivo operativo es llegar a 309 entregas, cerca del 10 %. Lo que se propone aquí apunta a ese número sin cambiar las metas ni la forma de pagar.

## 3. Las cuatro mejoras

### Mejora 1: Barrios bien separados

Cada solicitud guardará cinco datos distintos sobre barrios:

| Dato | Ejemplo | Para qué sirve |
|---|---|---|
| **Barrio del anuncio** | El cliente llamó por un apartamento en Manga | Saber qué anuncio atrajo la consulta |
| **Barrios que pide** | Quiere vivir en Manga o en Crespo | Medir la demanda real |
| **Barrios que sugiere el sistema** | El sistema propone Castillogrande y Pie de la Popa, donde sí hay inmuebles de su presupuesto | Encontrar alternativas para no perder al cliente |
| **Barrios que el cliente acepta** | Acepta ver Castillogrande | Ampliar las opciones de colocación |
| **Barrio donde terminó arrendando** | Arrendó en Crespo con otra inmobiliaria | Saber dónde estamos perdiendo |

- Un cliente puede pedir varios barrios y se cuenta **una sola vez** en los informes.
- Existe la opción **«Sin preferencia»**.
- Con esto, gerencia y Captación podrán ver **dónde piden y no tenemos inmuebles**, para salir a captar allí.

### Mejora 2: Cierres y postergaciones con resultados claros

Al cerrar una tarea, el consultor/a primero dice **qué pasó**:

| Código | Resultado |
|---|---|
| R01 | Arrendó con SKC |
| R02 | Arrendó directamente con el propietario |
| R03 | Arrendó con otra inmobiliaria |
| R04 | Arrendó, pero no dijo con quién |
| R05 | Desistió sin arrendar |
| R06 | No se logró contactar |
| R07 | La aseguradora rechazó el estudio |
| R08 | No se sabe aún qué pasó (va a revisión, **no** cuenta como pérdida) |
| A01 / A02 | Era un duplicado o se trasladó (no cuenta como pérdida) |

Después elige **el motivo principal**. Son 24 motivos agrupados en: inventario, precio, atención, inmueble o propietario, requisitos, decisión personal, y contacto y zona.

**Reglas importantes:**
- Para decir que el cliente arrendó por fuera se necesita **una prueba**, por ejemplo un mensaje del cliente. El silencio no es prueba.
- Si el cliente no dice con qué inmobiliaria arrendó, queda «No informado». No se obliga a inventar.
- El cliente **nunca** ve los datos internos: ni pruebas, ni el nombre de la competencia, ni la opinión del supervisor.

Al **postergar** una tarea se pide el motivo (15 opciones, por ejemplo «Mudanza futura» o «Busca codeudor»), una **fecha para retomar**, un responsable y la próxima acción. Si la tarea se posterga dos veces seguidas sin avance, el supervisor recibe un aviso. Si el cliente pidió que no lo contacten más, el panel bloquea nuevos contactos.

### Mejora 3: Seguimiento automático con IA (la principal)

El panel revisa cada 5 minutos, aunque nadie lo tenga abierto, cinco controles de cada tarea de arriendo. Cuenta **solo horas laborales**: lunes a viernes de 8 a 12 y de 2 a 6, sábados de 8 a 12, sin domingos ni festivos.

| Control | El reloj arranca cuando… | Aviso preventivo al consultor/a | Plazo límite | Aviso al supervisor |
|---|---|---|---|---|
| **Asignación** | Llega la solicitud | De inmediato, si no tiene dueño | 5 minutos | 5 minutos |
| **Primera gestión** | Se crea la tarea | 30 minutos | 1 hora | 2 horas |
| **Primera cotización** | Se crea la tarea | 1 hora | 2 horas | 4 horas |
| **Seguimiento** | Se envía la primera cotización | 6 horas | 8 horas | 16 horas |
| **Estancamiento** | Último avance real | 12 horas | 16 horas | 16 horas |

Todos estos tiempos los podrá cambiar gerencia desde el panel.

**Qué cuenta como avance:** una llamada o mensaje real del consultor/a, una cotización enviada, una respuesta del cliente, una cita confirmada, una visita, un estudio o un contrato.

**Qué no cuenta:** abrir la tarea, escribir una nota genérica, cambiar de responsable o un mensaje automático del sistema.

**Ejemplo de lo que verá el consultor/a:**
> «La oferta se envió hace 6 horas hábiles. Quedan 2 horas para retomar. Confirma si el canon y el barrio se ajustan a la búsqueda. Registra la respuesta o el próximo paso.»

**Ejemplo de lo que verá el supervisor:**
> «Se cumplieron 16 horas hábiles sin avance. Hay dos intentos y ninguna respuesta registrada. Revisa el canal, la disponibilidad del inmueble y si conviene ofrecer una alternativa antes de insistir.»

#### Qué hace la IA y qué no

| La IA **sí** | La IA **no** |
|---|---|
| Resume en qué va la tarea | Escribe ni envía mensajes a clientes |
| Identifica el obstáculo probable | Reasigna tareas |
| Propone la siguiente acción | Cierra tareas |
| Prepara un borrador de mensaje para que el consultor/a lo revise | Sanciona ni descuenta comisiones |
| Sugiere barrios alternativos | Decide nada por una persona |

- **El aviso sale aunque la IA falle.** Si la IA no responde, el panel muestra una instrucción fija y marca «Análisis pendiente».
- **La IA solo recibe lo necesario:** fechas, etapas y tipos de gestión. Nunca teléfonos, documentos ni datos privados.

#### Trato justo

- Si al panel le faltan datos o se atrasa, muestra **«Datos por validar»** y no acusa a nadie.
- Si una tarea le llega a un consultor/a ya vencida, se marca como **tiempo heredado** y no se le cobra a quien la recibió.
- La demora en asignar la tarea se mide aparte de la demora del consultor/a.
- Toda decisión queda registrada con nombre y fecha.

### Mejora 4: La voz del cliente (encuesta independiente)

Cuando una tarea de arriendo se cierra o se posterga, el sistema, y **no** el consultor/a, envía al cliente un WhatsApp con un enlace a una encuesta corta:

1. ¿Logró arrendar? ¿Con quién?
2. ¿Qué influyó más en su decisión?
3. ¿Le respondimos a tiempo? ¿Le dimos opciones acordes? ¿Le hicimos el seguimiento?
4. ¿Cómo influyó nuestra atención en su decisión?

- Como máximo **una encuesta por búsqueda y por tipo cada 7 días**. El enlace vence a los 7 días.
- El consultor/a **no ve** la respuesta del cliente y no puede editarla.
- Si lo que dice el cliente no coincide con lo que registró el consultor/a, el caso va a **revisión de un supervisor distinto** del responsable.
- Que el cliente no responda **no** significa que quedó satisfecho.
- Si el cliente pidió que no lo contacten, no se le envía.

## 4. Cómo cambia el día a día

**Consultor/a**
- En **Mis tareas** aparece **«Mis alertas»**: qué tarea necesita atención, cuánto tiempo le queda y qué sugiere la IA.
- Tiene botones directos: registrar gestión, registrar que no hay oferta, programar un compromiso, pedir apoyo y abrir el historial.
- Al cerrar o postergar, el formulario solo pide lo que aplica al resultado elegido.
- Al registrar una llamada, elige varios barrios y ve sugerencias de barrios alternativos.

**Supervisor / coordinación**
- Tiene una vista de **Supervisión** con todo el equipo y un filtro por consultor/a.
- Ve la línea de tiempo de cada caso.
- Decide: confirmar la revisión, acordar una acción con fecha, marcar un **falso positivo** o reasignar con motivo.
- Revisa los casos donde el cliente y el consultor/a no coinciden.

**Gerencia**
- Ve informes por consultor/a, canal y empresa: tiempos de respuesta, alertas resueltas, falsos positivos, casos sin inventario, motivos de pérdida reales y entregas.
- Ve la demanda por barrio frente a la oferta.
- Ajusta los plazos y el horario desde **Configuración**.

**Captación y Mercadeo**
- Reciben un aviso cada vez que un cliente busca algo que no tenemos (tipo, barrio y canon). Es la base para salir a captar.

## 5. Qué vamos a medir

| Indicador | Qué responde |
|---|---|
| Tiempo de primera gestión (mediana y el 10 % más lento) | ¿Qué tan rápido respondemos? |
| Porcentaje atendido dentro de 1, 2 y 8 horas hábiles | ¿Cumplimos los plazos? |
| Alertas resueltas y falsos positivos | ¿Las alertas son útiles o molestan? |
| Casos sin oferta | ¿Dónde nos falta inventario? |
| Entregas por búsqueda válida | ¿Estamos colocando más? |
| Pérdidas por resultado y motivo, con prueba | ¿Por qué perdemos de verdad? |
| Participación en la encuesta y casos donde el cliente señala la atención | ¿Qué opina el cliente? |

Cada búsqueda se cuenta una sola vez. Los casos sin dato se muestran aparte; no se esconden ni se adivinan. Una alerta seguida de una entrega no significa que la alerta causó la entrega: para eso se comparan grupos parecidos.

## 6. Cuidado de los datos

- Las claves de la IA y de WhatsApp están solo en el servidor.
- Cada persona ve solo lo que su cargo permite. Las respuestas de la encuesta y las pruebas solo las ve el equipo autorizado.
- La IA no recibe teléfonos, documentos ni datos privados.
- Nada se borra: las correcciones quedan como registros nuevos, con autor y fecha.

## 7. Orden de trabajo

| Etapa | Qué se entrega | Por qué en este orden |
|---|---|---|
| **0. Base** | Número de búsqueda único, registro de gestiones y reloj de horas laborales | Todo lo demás depende de esto |
| **1. Barrios** | Varios barrios por solicitud, sugerencias y demanda por barrio | Empieza a juntar datos de demanda de inmediato |
| **2. Cierres y postergaciones** | Resultados y motivos con código, pruebas y fecha de retorno | Datos confiables de pérdida |
| **3. Seguimiento con IA** | Alertas, «Mis alertas», Supervisión, sugerencias de la IA e indicadores | Necesita las etapas 0 a 2 |
| **4. Encuesta al cliente** | WhatsApp, encuesta en el celular y vista de Calidad | Necesita el nuevo cierre |
| **5. Reportes gerenciales** | Las nuevas cifras en el tablero de Reportes | Lo hace la aplicación de Reportes con los datos que deja el panel |

Cada etapa se prueba con casos de ejemplo antes de publicarla. Por ejemplo: «una tarea creada un viernes a las 5:30 p. m. vence el sábado a las 8:30 a. m.» o «un contacto registrado exactamente al límite cuenta como a tiempo».

## 8. Decisiones que necesitamos de gerencia

| # | Pregunta | Recomendación |
|---|---|---|
| 1 | ¿Quiénes son «supervisor» y «coordinación» para recibir los avisos? | Se marcan en **Configuración › Notificaciones internas**, con un permiso de Supervisión por cargo |
| 2 | ¿Los barrios que pide el cliente son obligatorios? ¿Solo en arriendo o también en venta? | Obligatorios en arriendo y venta, con la opción «Sin preferencia» |
| 3 | ¿Desde qué fecha empiezan a contar las alertas? | Solo para tareas nuevas desde el día en que se active. Las anteriores se ven como histórico, sin avisos |
| 4 | ¿La encuesta por WhatsApp se activa apenas Meta apruebe la plantilla? | Sí, como el resto de avisos del panel, probándola primero con un número interno |
| 5 | ¿Dónde se ve Supervisión? | En **Herramientas › Inteligencia inmobiliaria**, con una tarjeta nueva «Inteligencia de demanda» |
| 6 | ¿El número de búsqueda lo crea el panel comercial? | Sí. Reportes lo lee del panel |

## 9. Glosario

- **Búsqueda:** la necesidad de un cliente, por ejemplo «apartamento en Manga hasta 3 millones». Una búsqueda puede pasar por varias tareas si se traslada.
- **Hora hábil:** hora dentro del horario laboral. Las noches, los domingos y los festivos no cuentan.
- **Gestión:** una acción real del consultor/a hacia el cliente, como una llamada o un mensaje.
- **Avance verificable:** algo que mueve el negocio y queda registrado: respuesta del cliente, cotización, cita, visita, estudio o contrato.
- **Escalamiento:** cuando el aviso pasa del consultor/a al supervisor.
- **Falso positivo:** una alerta que salió pero no correspondía. El supervisor la marca así y sirve para ajustar las reglas.
- **Demanda insatisfecha:** un cliente que busca algo que no tenemos en inventario.

## 10. Documentos de origen

- *Seguimiento automático de colocación en arriendo*, especificación para el ingeniero (`Politica-IA-Colocacion-SKC-2027.md`). Se toma todo menos el carácter de piloto: queda como funcionamiento permanente.
- *Cierre, postergación y calidad de atención*, especificación funcional y técnica (PDF, 19 de diciembre de 2026).
- *Encuesta independiente para cierres y postergaciones*, paquete `SKC-Encuesta-y-conciliacion.zip`.
- Nota «Sobre los barrios y la IA», con los cuatro datos de barrio.
