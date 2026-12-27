# Bajas y pausas de publicidad (fase 27)

Respuesta a «SKC Red de referidos 03», punto 3. En prueba: Configuración › Seguimiento y calidad › Activación › **Bajas de publicidad** (`ModuleActivation::CONTACT`). No le escribe a nadie.

## Qué hace

**Gestionar contacto** (permiso `contacto_gestionar`, se marca en Permisos) se abre desde Llamadas, desde Notificaciones y desde **Notificaciones › Bajas y pausas** (subpestaña `bajas`, también se marca en Permisos). Busca a la persona por su celular, correo o documento completo en propietarios, arrendatarios, codeudores, copropiedades, clientes, contactos, suscriptores, Club PPH y llamadas. Quien registra marca cuáles registros son de esa persona: el sistema no une a nadie por parecido. Si no está en ninguna lista, se guarda con el dato escrito.

| Qué pasó | Qué frena |
| --- | --- |
| No quiere publicidad · Retira su autorización | La publicidad: toda, o solo unos medios o mensajes |
| Pide que eliminemos sus datos · Falleció · Restricción especial · Dato compartido o en duda | Todo lo que se escribe desde Notificaciones |
| Número o correo equivocado | Todo, pero solo a ese celular o a ese correo |
| No por ahora · No responde | La publicidad, hasta la fecha. Propone 90 días (por confirmar con gerencia) |

## Reglas

- **Una sola fuente:** tabla `wp_scm_contact_restrictions` (`ContactRestrictions`). Solo se agregan filas; quitar es otra fila.
- **Vale en todas las listas** donde esté el mismo celular, correo o documento, y se suman: si una persona tiene dos, valen las dos.
- **Nada la borra sola:** ni una llamada nueva, ni importar otra lista, ni cambiar el módulo a apagado. Una pausa cumplida pasa a «Por revisar» y sigue frenando hasta que alguien la quite.
- **Quitar una negativa** pide que la persona haya vuelto a autorizar y dónde quedó la prueba.
- **Al registrarla** se cancelan los mensajes de publicidad que estaban por salir. También se revisa al terminar de programar un envío y al reintentar los fallidos.
- **Al cerrar una tarea** con «pidió que no lo contacten más» queda registrada (si a quien cierra ya le aplica el módulo).
- En los registros del servidor no quedan nombres, celulares ni correos.

## Dónde se respeta

- **Envíos masivos:** la vista previa dice cuántos salen «Con baja o en pausa». El tipo de mensaje «Notificación» se toma como aviso de servicio: solo lo frena lo que frena todo.
- **Enviar notificaciones:** se omiten, y la lista dice quién tiene una restricción. Si es un aviso que la persona espera (su contrato, su inmueble o una respuesta) se marca la casilla y sale por correo o SMS. Por WhatsApp no, porque la plantilla de ese módulo es de Marketing.

## Límites

- Los mensajes automáticos de servicio (cotizaciones, contratos, avisos a propietarios, respuestas de una tarea) no se frenan, salvo a un número equivocado o a quien falleció (fase 28).
- El panel inmobiliario no hace envíos de publicidad y no lee esta tabla.
- Para «Llamadas» solo se avisa: nada impide marcar.
- El trámite de eliminar los datos, la prueba de autorización, el Registro de Números Excluidos y la frecuencia: [revisión antes de enviar](revision-antes-de-enviar.md).
- Los permisos `permite_*` de las listas nacen en «sí» y no prueban una autorización.
