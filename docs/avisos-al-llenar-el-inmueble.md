# Avisos al llenar el inmueble (fase 34 · SKC 3.1.6, puntos 1 a 6)

**En prueba** con una persona: Configuración › Seguimiento y calidad › Activación › «Avisos al llenar el inmueble». A los demás el formulario no les cambia. No crea permisos ni plantillas.

## Qué hace

Mientras se llena el formulario (Ingresar, Editar, Actualizar o Publicar), el panel revisa si un dato no cuadra y lo dice **debajo del campo**. En Detalles muestra **Así se leería publicado**: el precio en letras, el valor por m² y cuánto se paga al mes, sin sumar dos veces la administración. En el último paso, **Datos que no cuadran** reúne lo pendiente.

| Clase | Qué se hace |
|---|---|
| **Corregir** | Se contradice o no puede ser: los precios al revés, 0 parqueaderos si dice que tiene, el punto del mapa fuera de la región, 2,5 baños. |
| **Confirmar** | Es raro, pero puede ser cierto. Se marca «Está bien así» y se dice por qué. |

- Al **ingresar** o **editar** un borrador nada frena: se guarda y queda anotado.
- Al **publicar** o **actualizar** un inmueble público hay que corregir o confirmar todo.
- Lo confirmado vale para ese valor. Si el dato cambia, se vuelve a preguntar.
- La regla está en el servidor. También se revisa si se publica sin pasar por el formulario.
- Si gerencia ya autorizó el precio, solo frena lo que hay que corregir.

## Qué revisa

- **Áreas:** muy pequeñas o muy grandes para el tipo, la privada mayor que la construida, un cambio de más del doble o de menos de la mitad.
- **Precios:** arriendo y venta al revés o iguales, fuera de lo normal para el tipo, arriendo y venta que no guardan proporción, un cambio grande frente a lo guardado, la administración o el avalúo mayores que el precio.
- **Datos:** habitaciones, baños y parqueaderos; antigüedad frente al año; estrato comercial en vivienda; características que dicen lo contrario de la ficha.
- **Ubicación:** punto fuera de la región o a más de 1 km del barrio. El punto que el formulario pone solo no se cuenta como error.
- **Repetidos:** otra ficha con la misma matrícula, o con la misma dirección física en el barrio.
- **Texto:** el título y la descripción frente al negocio, el área, el precio, las habitaciones, los baños, si es amoblado, el parqueadero y el barrio. Cita las palabras exactas.
- **Fotos:** si se elige dos veces la misma, queda una y lo dice.

Los rangos están en `resources/inmuebles/revision-formulario.json`; un cambio lleva una versión nueva. No son precios de mercado: solo señalan errores de digitación. El precio por m² lo sigue revisando Precios atípicos.

## Lo que se midió antes

Con los 949 inmuebles públicos de la copia del 9 de diciembre de 2026: 223 tendrían algún aviso (23 %) y 15, algo por corregir. Lo más común: el avalúo igual o mayor que el precio (53), vigilancia (43) o parqueadero (27) en las características y no en la ficha, y un área distinta en la descripción (30). Ejemplo: el 33669, una bodega de 1,2 m² en la ficha y 2.540 en el texto.

## Dónde queda

`wp_scm_property_checks`: una fila por intento, con lo que salió, lo que se confirmó y por qué, quién, cuándo y si frenó. Solo agrega filas. Se crea sola.

Código: `src/Commercial/PropertyChecks/` (`PropertyChecks`, las reglas; `PropertyTextReader`, el texto; `MoneyWords`, los precios en letras; `PropertyChecksService`, la base) y `public/assets/js/commercial-property-checks.js`.

## Lo que no cambió

- El video sigue siendo obligatorio para publicar.
- Un barrio sin ruta sigue sin dejar guardar.
- Las fotos y los videos siguen renovando el plazo.

## Cómo probarlo

1. Entrar con la persona en prueba y abrir un borrador con **Publicar**.
2. Escribir un arriendo de 300.000.000: sale el aviso debajo del precio.
3. En el último paso, marcar «Está bien así» y decir por qué, o corregirlo.
4. Entrar con otra persona: el formulario está como antes.

En la copia local: `seed-avisos-formulario.sql` y `capturador/fase34.cjs`.
