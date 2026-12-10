# Publicar en YouTube el video del inmueble

El estudio de video del inmueble (**Video del inmueble**, desde la multimedia de la tarea o del inmueble) publica el
video en el canal de YouTube de la empresa apenas termina de crearse. Hace lo mismo que se hacía a mano en YouTube Studio:

| En YouTube Studio | Lo que hace el panel |
| --- | --- |
| Subir el archivo | Sube el MP4 creado (vertical, queda como **Short**) |
| Título | `CASA EN VENTA EN BLAS DE LEZO CARTAGENA CÓDIGO 152945` (tipo, negocio, barrio, ciudad y código); se puede editar antes de crear |
| Descripción | Texto del inmueble, enlace a su ficha, teléfono de la línea comercial, firma y etiquetas (#inmobiliaria #bienesraices #cartagena #venta/#arriendo); editable |
| Miniatura | La portada del video (tipo, negocio y datos del inmueble) |
| Listas | La lista general (la que dice «SuCasa») y la del negocio («Venta», «Arriendo» o las dos) |
| Audiencia | «No es contenido para niños» |
| Visibilidad | Público |

Al terminar, el enlace (`https://youtube.com/shorts/…`) queda guardado en el campo **Video del inmueble**.

## Quién lo ve

Solo los cargos con el permiso **Videos de inmuebles: publicar en el canal de YouTube de la empresa el video creado en el
estudio** (Permisos › Promoción). Se marca a mano: ningún cargo lo recibe por defecto. Sin el permiso, el paso
«Publicar en YouTube» no aparece y el servidor rechaza la subida.

**Por ahora (mientras se prueba con el canal real) solo publican los cargos con acceso total y los de gerencia** (cargo
con «gerente» o «gerencia» en el nombre), aunque el permiso se marque a otro cargo
(`CommercialAccessPolicy::MANAGEMENT_ONLY_ACTIONS`). Para abrirlo a los cargos marcados, se quita de esa lista.

El paso trae la casilla **Publicarlo en el canal apenas termine de crearse** marcada. Si el inmueble ya tenía video en
YouTube viene desmarcada, para no repetirlo. Si se desmarca, después de crear el video queda el botón
**Publicar en YouTube**.

**Video hecho en otro lado:** junto al campo **Video del inmueble** (Multimedia) está el botón **Subir un video ya hecho a
YouTube** (solo para quien puede publicar). Abre el estudio con solo la portada, que va de miniatura, y el paso de YouTube.
También en el estudio normal, el campo **¿El video ya está hecho en otro lado? Súbelo aquí sin crearlo**
recibe un MP4, MOV o WebM de hasta 1 GB. Se ve en el resultado y con **Publicar en YouTube** sube igual que uno creado en el
estudio: mismo título y descripción automáticos (editables), la portada del estudio como miniatura, sus listas y el
enlace guardado en el inmueble. Si no es vertical o dura más de 3 minutos, YouTube lo deja como video normal (no Short).

## Puesta en marcha (una sola vez)

La conexión con el canal ya existe para las estadísticas de **Promoción › Redes sociales**. Solo hay que darle permiso
para subir videos:

1. **Google Cloud Console** (el mismo proyecto de `GOOGLE_YOUTUBE_CLIENT_ID`):
   - En *APIs y servicios › Biblioteca*, revisa que **YouTube Data API v3** esté habilitada.
   - En *Pantalla de consentimiento de OAuth › Permisos (scopes)*, agrega `.../auth/youtube.upload` y `.../auth/youtube`.
   - Si la app está en modo **Prueba**, la cuenta que conecta el canal debe estar en *Usuarios de prueba*, y Google vence
     la autorización a los 7 días. Para que no venza hay que **publicar la app** (pasar a *En producción*). Como los
     permisos de YouTube son sensibles, Google pide verificarla.
   - En *Credenciales › (el cliente OAuth) › URI de redireccionamiento autorizados*, agrega
     `https://sucasainmobiliaria.com.co/dashboard-comercial/public/social-callback.php` (puede quedar también la de
     `dashboard-marketing`). Si el `.env` del servidor tiene `GOOGLE_YOUTUBE_REDIRECT_URI` con la dirección de
     `dashboard-marketing/youtube/callback`, bórrala: sin esa variable el panel usa `APP_URL/social-callback.php`.
     Lo mismo para TikTok (`TIKTOK_REDIRECT_URI`, en su consola de desarrolladores).
2. **En el panel:** Promoción › Redes sociales › YouTube › **Desconectar** y **Conectar** de nuevo con la cuenta dueña
   del canal «Sucasa Inmobiliaria Cartagena Colombia». Acepta **todos** los permisos, incluido «Administrar tus videos de
   YouTube».
3. **Permisos:** por ahora no hace falta: solo publican acceso total y gerencia (ver «Quién lo ve»).
4. **Listas del canal:** deben existir listas cuyo nombre contenga «SuCasa», «Venta» y «Arriendo». Ya existen
   (Sucasa Inmobiliaria, Arriendo, Venta).

Mientras falte el paso 2, el estudio muestra en el paso «Publicar en YouTube» qué falta y no deja publicar.

## Límites y avisos

- **Cuota de Google:** 100 subidas al día por proyecto. Cada miniatura y cada lista usan además 50 unidades de las 10.000
  diarias, así que alcanza para unos 60 videos al día con miniatura y dos listas.
- **Miniatura:** YouTube solo la acepta cuando terminó de procesar el Short. El panel espera hasta 90 segundos. Si no
  alcanza, el video queda publicado, se avisa y la miniatura se pone luego en YouTube Studio.
- **Auditoría de la API:** si Google deja privados los videos subidos desde un proyecto no auditado, el panel lo avisa al
  terminar y el video se pasa a público en YouTube Studio. Para quitar esa restricción se pide la auditoría en el
  formulario *YouTube API Services – Audit and Quota Extension*.
- El video viaja en partes de 4 MB: el navegador las manda al panel y el panel a YouTube. El archivo no se guarda en el
  servidor. Si se corta la conexión, cada parte se reintenta tres veces. Cerrar la ventana a mitad de la subida pide
  confirmación.
