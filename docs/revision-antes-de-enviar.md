# Revisión antes de enviar (fase 28)

Respuesta a «SKC Red de referidos 03 y 04». Completa las [bajas y pausas](bajas-y-pausas.md). En prueba: Configuración › Seguimiento y calidad › Activación › **Revisión antes de enviar** (`ModuleActivation::GATE`): en prueba solo se revisan los envíos que prepara esa persona. **Activarla para todos sin autorizaciones registradas detiene toda la publicidad.**

## Qué se revisa

En **Envíos masivos**, menos el tipo «Notificación» (avisos de servicio), solo sale a quien cumple todo (`SendingGate`):

1. No tiene una baja ni una pausa (`ContactRestrictions`, va siempre, con esta revisión o sin ella).
2. Autorizó ese medio y ese tipo de mensaje, con una prueba que gerencia acepta (`ContactPermissions`). Los permisos `permite_*` de las listas no cuentan.
3. No está en el Registro de Números Excluidos (RNE) de la CRC y su consulta sigue vigente (`ExcludedNumbers`).
4. No ha recibido demasiado: hasta 2 campañas en 30 días, 15 días entre una y otra, ni la misma por otro medio en la semana. Si dos mensajes no le llegaron en 90 días, tampoco.

La vista previa dice cuántos se saltan y por qué. Programar exige que la lista se haya calculado para ese mismo mensaje hace menos de 24 horas, y se vuelve a calcular al guardar. Lo que espera en la cola se comprueba cada cinco minutos (`bin/follow-up-worker.php`), al reanudar y al reintentar: a quien retiró su permiso ya no le sale.

## Autorizaciones

**Gestionar contacto › Autorizó recibir publicidad**: medios, tipo de mensaje, prueba, día, versión del texto y dónde quedó. «Lo dijo, pero no quedó prueba» se puede anotar y nunca vale. Una baja manda siempre sobre una autorización. Vale para el celular o el correo de ese momento. Tabla `wp_scm_contact_permissions`: solo se agregan filas; anular es otra fila.

## Registro de Números Excluidos

El panel no se conecta con la CRC. En el paso 3 del envío se descargan los que faltan, una persona los consulta en el portal de la CRC (consulta masiva) y anota **solo los que aparecieron**, con el número del trámite. Si el resultado trae datos de otro grupo, no se guarda. Tabla `wp_scm_rne_checks`. Quien aparece excluido lo sigue estando hasta otra consulta; quien está libre se vuelve a consultar a los 30 días.

## Horario

Fijo en el código y **para todos los envíos masivos**, sin esperar la activación: lunes a viernes de 7:00 a 19:00 y sábados de 8:00 a 15:00; nunca domingos ni festivos ([Ley 2300 de 2023](https://www.funcionpublica.gov.co/eva/gestornormativo/norma.php?i=213990), artículos 3 y 5). Antes permitía los sábados hasta las 19:00 y los festivos. Lo que quede atrasado pasa a la siguiente hora permitida (`CampaignEngine::holdOutsideHours`).

## Solicitudes de datos

**Gestionar contacto › Pide que eliminemos, corregir o saber qué datos tenemos** abre una solicitud con radicado `DP-año-número` (`DataRequests`, tabla `wp_scm_data_requests`, solo se agregan filas). Se ven en Bajas y pausas › Solicitudes de datos.

| Solicitud | Plazo | Prórroga (una sola) |
| --- | --- | --- |
| Saber qué datos tenemos | 10 días hábiles | 5 más |
| Corregir o eliminar | 15 días hábiles | 8 más |

Plazos de la [Ley 1581 de 2012](https://www.funcionpublica.gov.co/eva/gestornormativo/norma.php?i=49981), artículos 14 y 15. Se cuentan desde el día siguiente y con el sábado como hábil, que da una fecha más temprana. La prórroga pide confirmar que ya se le informó a la persona. **El panel no borra ni cambia datos ni le responde a la persona**: guarda qué se decidió, qué se le respondió y la prueba.

Avisa por correo al responsable de datos y a los marcados en Notificaciones internas (`datos_solicitud`), y recuerda una vez al día desde tres días hábiles antes. En prueba, solo a esa persona. El correo no lleva los datos de quien pidió.

## Número equivocado o persona fallecida

Ya no le sale nada de este panel, tampoco los avisos automáticos: `ContactSafeStorage` guarda el mensaje ya cancelado, con el motivo. Cubre lo que se encola con `SharedNotificationsBridge`; el panel inmobiliario no lo lee.

## Configuración

Configuración › Promoción › **Permisos de publicidad** (`ContactPolicy`): qué prueba vale, los límites y el responsable de datos.

## Por confirmar con gerencia

- Qué pruebas valen, los límites (2 al mes, 15 días, 90 de pausa) y los 30 días de la consulta: son propuestas, no plazos de ley.
- Quién es el responsable de protección de datos.
- Quién consulta el RNE y con qué usuario de la CRC.

## Límites

- **Enviar notificaciones** respeta las bajas, pero no pide autorización con prueba ni consulta del RNE.
- Quien marque «Notificación» en un envío masivo se salta la revisión: es solo para avisos que la persona espera.

## Probar en la copia local

`db-local/seed-bajas.sql` y `seed-revision.sql`, después `node capturador/fase28.cjs CARPETA`.
