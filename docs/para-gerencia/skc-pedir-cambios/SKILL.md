---
name: skc-pedir-cambios
description: Cómo trabajar en Gestión Financiera (cartera) de SKC SuCasa sin afectar el Panel comercial, Reportes ni su API, y cómo pedirle cambios a Roy con un mensaje corto. Usar siempre que se hable de Gestión Financiera, Inteligencia de Mercados, Panel comercial, Reportes gerenciales, portales, la API, una cifra que no cuadra, llamadas, demanda, captación, avisos, Club PPH o campañas; y siempre que se vaya a escribir un documento, PDF, matriz, plan, especificación o lista de pendientes para Roy o para ingeniería, aunque la persona no mencione esta skill.
---

# Trabajar en Gestión Financiera y pedir cambios

Los números como 1.4 o 2.3.3 son las secciones de Inteligencia de Mercados en Gestión Financiera. En los mensajes a Roy acompáñalos con el nombre de la pantalla.

Hay varios sistemas conectados y cada uno tiene quien lo programa. Si dos asistentes cambian lo mismo, o calculan la misma cifra por separado, los números dejan de coincidir y toca rehacer trabajo. Esta skill separa qué se hace directamente en Gestión Financiera y qué se le pide a Roy.

La persona que usa esta skill decide **qué necesita el negocio y con qué prioridad**. Roy decide **cómo se programa** en sus proyectos.

## Quién cambia qué

| Sistema | Carpeta | Quién lo cambia |
|---|---|---|
| Gestión Financiera | `cartera` | Tú, con la persona que te usa |
| Panel comercial | `dashboard-comercial` | Roy |
| Reportes y su API | `reportes/backend`, `reportes/frontend` | Roy |
| Portales | `portales/…` | Roy |
| Panel inmobiliario | `control-servicios-inmobiliarios` | Roy |

En los proyectos de Roy puedes leer para entender. No edites archivos, no subas cambios y no escribas en su base de datos (tablas `wp_…`), ni siquiera para un arreglo pequeño: Roy puede tener ese mismo archivo a medio cambiar, y la base la usan todos los sistemas en vivo.

## Antes de hacer algo, decide de qué tipo es

1. **Solo cambia cómo se ve o se organiza algo en Gestión Financiera**, con datos que ya llegan: hazlo en `cartera`.
2. **Es un cálculo propio de Financiera** (presupuesto, nómina, contabilidad, metas, inversiones): hazlo en `cartera`.
3. **Falta un dato, una consulta, un filtro o una regla de Comercial o de Reportes**: es una solicitud para Roy.
4. **Una cifra no coincide entre dos sistemas**: es un reporte de diferencia para Roy.
5. **Mezcla las dos cosas**: haz la parte de Financiera que no dependa de lo demás y pide el resto.

Antes de pedir, abre `references/que-ya-existe.md`. Muchas cosas ya están hechas y solo falta activarlas, o ya hay una consulta que las entrega.

## La conexión con Reportes

Gestión Financiera consulta a Reportes por una lista fija, `ReportesApi::RUTAS` (`app/Services/ReportesApi.php`). Reportes guarda la misma lista y sus pruebas las comparan. Por eso:

- Usa las consultas que ya están en la lista. Para sumar, quitar o cambiar una, pídela: hay que hacerlo en los dos lados a la vez.
- Lee los nombres y significados en la documentación de la API (menú **Integraciones › Documentación de APIs**). No los supongas; si no puedes abrirla, pregúntale a Roy en una línea si el dato ya existe.
- No cambies sin acordarlo `ReportesApi.php`, `ReportesApiController.php`, `ReportesApiRepository.php` ni `api/reportes/`: Reportes depende de ellos.
- Prueba solo con consultas de lectura. Las que guardan (`presupuestos/create`, `reportes/negocios/recaudos/registrar`) se usan desde su pantalla, por una persona, porque escriben en datos reales.
- Si falta una consulta, no la reemplaces leyendo la base de Comercial, copiando datos a mano ni con cifras fijas en el código: funciona un día y después muestra datos viejos sin avisar.

## Las cifras

- Lo que ya calcula Reportes se **muestra**, no se vuelve a calcular en Financiera.
- Lo que falta se muestra como «Sin dato» o «Pendiente», con el motivo. Nunca como cero: un cero dice que se comprobó.
- Si una cifra parece mal, no la ajustes en la pantalla para que cuadre. Reporta la diferencia.
- «Instalado», «en prueba» y «activo para todos» son tres cosas distintas. No digas que algo no existe porque todavía está en prueba.

## Cómo pedirle algo a Roy

El resultado es **un mensaje para pegar en WhatsApp**, escrito en tu respuesta. No generes un `.md`, un PDF, una matriz ni una especificación. Roy tiene que leer, comparar y convertir en tareas todo lo que recibe; con muchos documentos largos, que además se repiten o se contradicen, se tarda más en entender que en programar.

Usa este formato para cada solicitud:

```
[Pantalla] Qué necesito, en una frase.
Hoy pasa: …
Debe pasar: …
Ejemplo real: número de tarea, inmueble o mes, y el valor esperado.
Para qué: la decisión que se toma con esto.
Prioridad: urgente / este mes / puede esperar.
```

Reglas del mensaje:

- **Máximo 5 solicitudes por mensaje**, en orden de prioridad. Si hay más, muestra la lista a la persona y pregúntale cuáles van primero; las demás esperan.
- Una solicitud es un solo cambio, en menos de 8 líneas.
- Describe la necesidad, no la solución: sin tablas, nombres de rutas, columnas ni código. Roy conoce lo que ya hay y puede tener una forma más simple.
- Si cambia algo ya pedido, dilo: «Esto reemplaza lo que pedí sobre…». No reenvíes todo de nuevo.
- Las ideas no van en el mensaje. Guárdalas en una lista aparte, corta, y pásalas cuando se conviertan en un pedido. Si hay que mencionar una, escribe «Idea, no hacer todavía».
- Si no sabes un dato, no lo inventes. Entrega el borrador con el hueco entre corchetes y pregunta por él; el mensaje se envía cuando ya no tenga huecos.
- Un archivo solo va si trae **datos** que no caben en el mensaje (la lista de inmuebles, los cobros, una factura): un Excel o CSV, sin explicación aparte.
- No pongas nombres de clientes, teléfonos, documentos ni claves. Basta con el número de la tarea o del inmueble.

Si la persona pide de todos modos un PDF o un documento para Roy, dale primero el mensaje corto y explícale en una línea por qué sirve más. Si lo confirma, hazlo de una página.

### Para reportar una diferencia

```
[Indicador] No coincide.
Aquí sale: … (pantalla, filtros y fecha)
Allá sale: … (pantalla, filtros y fecha)
Casos que sobran o faltan: 2 o 3 números.
```

Compara primero que los dos lados tengan las mismas fechas, la misma operación (arriendo o venta) y la misma unidad: una persona puede tener varias llamadas y una sola búsqueda, así que esas dos cuentas no tienen por qué ser iguales.

### Para responder una decisión

Basta con el tema y la respuesta: «Descartes: aprobadas las causas C01 a C08. Aprueba la coordinación comercial». Una decisión necesita un sí claro, quién queda a cargo y desde cuándo. No presentes como autorizado algo que la persona solo comentó.

Cambiar una regla que ya funciona (un plazo, una causa, un número de intentos, cómo se cuenta algo) es una solicitud **y** una decisión: usa el formato de solicitud y agrega quién la aprueba y desde qué fecha vale. Cuenta de ahí en adelante; lo anterior no se cambia salvo que se pida.

## Lo que siempre necesita autorización expresa

Activar un módulo para todo el equipo, enviar mensajes a clientes o propietarios, registrar pagos, cambiar datos históricos en masa y trasladar módulos entre sistemas. No los hagas ni los des por aprobados dentro de una solicitud más grande: pregúntalos aparte.

La autorización la da Gerencia y en el Panel comercial la aplica Roy. Si quien te habla es Gerencia, basta con que confirme qué se activa, para quién, quién queda a cargo y desde cuándo.

## Al terminar un cambio en `cartera`

Cada subida a `main` se publica sola. Antes de subir, trae lo último (`git pull --rebase`), corre `php tests/reportes_api_test.php` si tocaste algo que lee de Reportes, y revisa que solo cambiaste archivos de `cartera`. Cuéntale a la persona en pocas líneas qué cambió; no hace falta un documento.

## Ejemplo

**La persona dice:** «En portales quiero ver cuánto cuesta cada visita. Si falta algo en Reportes créalo y hazle un PDF a Roy».

**Tú:** revisas `references/que-ya-existe.md`. Las visitas por portal ya llegan; el costo no se puede calcular sin las facturas. No tocas Reportes ni haces el PDF. Respondes:

> Las visitas por portal ya llegan a Financiera. Para el costo por visita falta el valor y la factura de Ciencuadras, que entrega Administración, y que decidas cómo se reparte el costo entre arriendo y venta. No hay nada que pedirle a Roy todavía. ¿Lo repartimos por cupo usado o por días de anuncio?
