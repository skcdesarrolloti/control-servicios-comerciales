<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Notificaciones internas del panel comercial: qué funcionarios reciben copia de cada aviso. Misma idea de
 * control-servicios-inmobiliarios (`internal_admin_notifications`, internalNotificationActionCatalog y
 * src/Support/InternalNotificationRecipients.php), con su propia lista porque cada panel guarda su configuración aparte.
 *
 * Para que un módulo nuevo avise a funcionarios internos: agregar su evento a CATALOG y pedir los destinatarios con
 * recipients() o emails(), sin correos fijos en el código. El evento aparece solo en Configuración › Notificaciones internas.
 *
 * Cada evento ofrece los canales de su `channel` (Correo, WhatsApp) y en Configuración se elige por cuál llegan las copias.
 * De entrada van marcados todos los que ofrece, salvo los de `off` (por ejemplo, el WhatsApp de inmuebles a los marcados).
 * Al consultor/a, al responsable o a quien hizo el movimiento les llega siempre por los dos: esto solo toca a las copias.
 */
final class CommercialInternalNotifications
{
  public const SETTING = 'internal_admin_notifications';
  public const CHANNELS_SETTING = 'internal_admin_notifications_channels';
  public const CHANNELS = ['correo' => 'Correo', 'whatsapp' => 'WhatsApp'];

  public const CATALOG = [
    'llamadas' => [
      'label' => 'Llamadas y tareas',
      'items' => [
        'llamada_tarea_creada' => ['label' => 'Tarea creada desde una llamada', 'description' => 'Copia del aviso de la tarea nueva. El responsable asignado la recibe siempre.', 'channel' => 'Correo y WhatsApp'],
        'llamada_respuesta_cliente' => ['label' => 'El cliente respondió una tarea', 'description' => 'Copia del mensaje que el cliente escribe desde su enlace. El responsable lo recibe siempre.', 'channel' => 'Correo y WhatsApp'],
        'tarea_respuesta_funcionario' => ['label' => 'Respuesta enviada al cliente', 'description' => 'Copia de la respuesta que un funcionario le envía al cliente desde la tarea. El responsable la recibe siempre que responde otra persona; nadie recibe aviso de lo que responde él mismo.', 'channel' => 'Correo y WhatsApp'],
        'tarea_seguimiento_registrado' =>['label' => 'Seguimiento registrado en una tarea', 'description' => 'Copia del seguimiento que se registra en una tarea. El responsable lo recibe siempre que lo registra otra persona; nadie recibe aviso de lo que registra él mismo.', 'channel' => 'Correo y WhatsApp'],
        'tarea_postergada' => ['label' => 'Tarea postergada', 'description' => 'Hasta qué fecha y el motivo. El responsable lo recibe siempre que la posterga otra persona; nadie recibe aviso de lo que hace él mismo.', 'channel' => 'Correo y WhatsApp'],
        'tarea_cerrada' => ['label' => 'Tarea cerrada', 'description' => 'El resultado del cierre (también Duplicado y Trasladado) y la observación. El responsable lo recibe siempre que la cierra otra persona; nadie recibe aviso de lo que hace él mismo.', 'channel' => 'Correo y WhatsApp'],
        'tarea_reabierta' => ['label' => 'Tarea reabierta', 'description' => 'Una tarea postergada o cerrada que vuelve a gestión, con su estado y el motivo. El responsable lo recibe siempre que la reabre otra persona; nadie recibe aviso de lo que hace él mismo.', 'channel' => 'Correo y WhatsApp'],
        'seguimiento_escalamiento' => ['label' => 'Tarea de arriendo o venta sin atender a tiempo', 'description' => 'Marca a gerencia, gerencia comercial y captación y actualización: reciben la tarea cuando el consultor/a no contactó, no cotizó o no hizo seguimiento a tiempo, o cuando nadie la tiene asignada. El consultor/a recibe siempre sus avisos por correo y WhatsApp.', 'channel' => 'Correo y WhatsApp'],
        'captacion_por_revisar' => ['label' => 'Captación por revisar sin resolver', 'description' => 'Marca a gerencia comercial y captación: una tarea de captación quedó sin inmueble, sin la otra tarea, sin fecha para retomarla, con una cita sin cumplir o con un traslado sin aceptar, y nadie lo corrigió a tiempo. El consultor/a recibe siempre su aviso antes, por correo y WhatsApp.', 'channel' => 'Correo y WhatsApp'],
        'encuesta_por_revisar' => ['label' => 'Encuesta de un cliente por revisar', 'description' => 'Marca a gerencia comercial y gerencia: el cliente respondió algo distinto de lo que se registró o señaló una falla en la atención. El correo no trae sus respuestas: se ven en Encuestas de calidad. El responsable de la tarea nunca lo recibe.', 'channel' => 'Correo'],
      ],
    ],
    'precaptacion' => [
      'label' => 'Precaptación',
      'items' => [
        'precaptacion_creada' => ['label' => 'Precaptación registrada', 'description' => 'Aviso de una precaptación nueva. Mientras no marques a nadie sigue llegando a los correos de siempre.', 'channel' => 'Correo'],
        'precaptacion_tarea_creada' => ['label' => 'Tarea creada desde una precaptación', 'description' => 'Copia del aviso de la tarea nueva. El responsable asignado la recibe siempre.', 'channel' => 'Correo y WhatsApp'],
      ],
    ],
    'cotizaciones' => [
      'label' => 'Cotizaciones de inmuebles',
      'items' => [
        'cotizacion_creada' => ['label' => 'Cotización enviada a un cliente', 'description' => 'Copia del correo con la cotización, los inmuebles y el enlace. Quien la hizo la recibe siempre.', 'channel' => 'Correo'],
        'cotizacion_autorizacion' => ['label' => 'Cotización con menos de 3 inmuebles por autorizar', 'description' => 'Marca a gerencia: recibe la solicitud con los inmuebles y el motivo, y la autoriza o la rechaza en Cotizaciones. Quien la pidió recibe siempre la respuesta por correo y WhatsApp; los marcados, copia de la respuesta.', 'channel' => 'Correo y WhatsApp'],
      ],
    ],
    'estudios' => [
      'label' => 'Estudios de aseguradora',
      'items' => [
        'estudio_creado' => ['label' => 'Estudio enviado a una aseguradora', 'description' => 'Copia del aviso del estudio nuevo. Quien lo hizo lo recibe siempre.', 'channel' => 'Correo'],
        'estudio_respondido' => ['label' => 'Respuesta de un estudio (todos los estados)', 'description' => 'Cada respuesta de la aseguradora: aplazado, aprobado, rechazado o desistido. Quien hizo el estudio la recibe siempre por correo y WhatsApp.', 'channel' => 'Correo y WhatsApp'],
        'estudio_aprobado' => ['label' => 'Estudio aprobado (solo aprobados)', 'description' => 'Solo cuando la aseguradora aprueba: inmueble, llaves, fecha posible de entrega y el caso de entrega creado. El responsable de las entregas lo recibe siempre por correo y WhatsApp.', 'channel' => 'Correo y WhatsApp'],
        'estudio_negocio_desistido' => ['label' => 'Negocio desistido desde un estudio', 'description' => 'El inmueble vuelve a borrador y el caso de entrega se cierra. Quien hizo el estudio, el responsable de la entrega y el consultor/a del inmueble lo reciben siempre (el consultor/a también por WhatsApp). El propietario no recibe aviso.', 'channel' => 'Correo'],
      ],
    ],
    'mandatos' => [
      'label' => 'Contratos de mandato',
      'items' => [
        'mandato_revision_enviada' => ['label' => 'Mandato enviado al propietario para revisión', 'description' => 'Copia del envío del contrato al propietario antes de la firma. Quien lo envía y quien creó el mandato la reciben siempre.', 'channel' => 'Correo'],
        'mandato_observaciones' => ['label' => 'Observación del propietario en un mandato', 'description' => 'El propietario pidió un cambio en una sección del contrato. Quien creó el mandato lo recibe siempre. Por WhatsApp, cada uno con su enlace al mandato.', 'channel' => 'Correo y WhatsApp'],
        'mandato_aprobado' => ['label' => 'Mandato aprobado por el propietario', 'description' => 'El propietario revisó y aprobó el contrato: ya puede enviarse a firma. Quien creó el mandato lo recibe siempre. Por WhatsApp, cada uno con su enlace al mandato.', 'channel' => 'Correo y WhatsApp'],
      ],
    ],
    'inmuebles' => [
      'label' => 'Inmuebles',
      'items' => [
        'inmueble_ingresado' => ['label' => 'Inmueble ingresado desde una tarea', 'description' => 'Un solo correo con el inmueble, el propietario y los enlaces para revisarlo antes de publicarlo y abrir la tarea. Quien lo ingresó lo recibe siempre; los marcados, en copia. Mientras no marques a nadie sigue llegando a los correos de siempre.', 'channel' => 'Correo'],
        'aviso_registrado' => ['label' => 'Aviso en fachada registrado', 'description' => 'Aviso nuevo o retoque con el inmueble, si se pegó el aviso y el motivo. Quien lo registró lo recibe siempre. Mientras no marques a nadie sigue llegando a los correos de siempre.', 'channel' => 'Correo'],
        'avisos_por_resolver' => ['label' => 'Avisos en fachada por resolver', 'description' => 'Marca a mercadeo: un correo al día con los retoques vencidos, los avisos sin colocar, los que no tienen fecha y los que van por otra ruta. Solo sale si hay algo pendiente. El propietario no recibe nada.', 'channel' => 'Correo'],
        'avisos_resumen' => ['label' => 'Resumen diario de avisos en fachada', 'description' => 'Marca a gerencia: un correo al día con lo pendiente de cada ruta, lo que lleva más de un día sin atender y las rutas sin responsable.', 'channel' => 'Correo'],
        'inmueble_actualizado' => ['label' => 'Inmueble actualizado', 'description' => 'Qué se actualizó y quién lo hizo. El propietario, el consultor/a del inmueble y quien lo ingresó lo reciben siempre; nadie recibe el WhatsApp de lo que hace él mismo.', 'channel' => 'Correo y WhatsApp', 'off' => ['whatsapp']],
        'inmueble_publicado' => ['label' => 'Inmueble publicado', 'description' => 'Inmueble publicado y quién lo publicó. El propietario (con los términos y condiciones en PDF), el consultor/a del inmueble y quien lo ingresó lo reciben siempre; nadie recibe el WhatsApp de lo que hace él mismo.', 'channel' => 'Correo y WhatsApp', 'off' => ['whatsapp']],
        'inmueble_precio_atipico' => ['label' => 'Inmueble con precio por m² atípico por revisar', 'description' => 'Marca a gerencia: cuando un inmueble no se publica porque su valor por m² se sale del rango del mercado, recibe la revisión con sus muestras y en Inmuebles › Precios atípicos la autoriza, la envía a actualizar o cita al consultor/a. El consultor/a y quien intentó publicarlo reciben copia del correo y siempre la decisión por correo y WhatsApp; los marcados, copia de la decisión.', 'channel' => 'Correo y WhatsApp'],
        'inmueble_muestra_actualizar' => ['label' => 'Muestra del precio por m² enviada a actualizar', 'description' => 'Cuando gerencia, revisando un precio atípico, envía a actualizar un inmueble de las muestras (su precio o su área no cuadran con el sector). El consultor/a de ese inmueble lo recibe siempre por correo y WhatsApp; los marcados, copia.', 'channel' => 'Correo y WhatsApp', 'off' => ['whatsapp']],
        'inmueble_despublicado' => ['label' => 'Inmueble despublicado', 'description' => 'Estado, motivo y quién lo despublicó. El propietario y el consultor/a del inmueble lo reciben siempre.', 'channel' => 'Correo'],
        'propietario_informes' => ['label' => 'Informes a propietarios por aprobar o por revisar', 'description' => 'Marca a mercadeo: un solo correo al día con los informes que esperan aprobación y los inmuebles que ya hay que volver a revisar. Para aprobarlos, su cargo necesita el permiso «Avisos a propietarios: aprobar». Al consultor/a le llega siempre el informe que le devuelven.', 'channel' => 'Correo'],
        'propietario_inconforme' => ['label' => 'Propietario que calificó mal la gestión', 'description' => 'Marca a gerencia y mercadeo: un propietario calificó la promoción de su inmueble como deficiente o muy deficiente. Reciben su comentario y su celular para llamarlo. El consultor/a del inmueble nunca lo recibe.', 'channel' => 'Correo'],
        'inmueble_vendido' => ['label' => 'Inmueble vendido', 'description' => 'Venta registrada desde una tarea de venta: inmueble, cliente, valor y a quién se le acredita. El responsable de la tarea la recibe siempre que la registra otra persona. El propietario no recibe aviso.', 'channel' => 'Correo'],
        'destacado_solicitado' => ['label' => 'Solicitud de destacado en un portal', 'description' => 'Inmueble, portal, razón y quién lo pidió, para activarlo en el portal. Llega a los marcados (el encargado de destacados), por correo y WhatsApp; nadie recibe el de su propia solicitud.', 'channel' => 'Correo y WhatsApp'],
        'destacado_liberado' => ['label' => 'Destacado liberado', 'description' => 'Inmueble y portales liberados, para retirarlo del portal. Quien tenía el cupo lo recibe siempre (correo y WhatsApp) cuando lo libera otra persona.', 'channel' => 'Correo y WhatsApp'],
        'destacados_agente' => ['label' => 'Solicitudes de destacado del agente IA', 'description' => 'Resumen de lo que pidió el agente de destacados con los cupos libres de cada persona: inmueble, portal, razón y por qué lo eligió, y las solicitudes que se cancelaron solas porque el inmueble dejó de estar público. Quien tiene el cupo lo recibe siempre por correo y WhatsApp; los marcados (el encargado de destacados), en copia, para activarlas.', 'channel' => 'Correo y WhatsApp'],
        'destacado_activado' => ['label' => 'Destacado activado', 'description' => 'Inmueble, portal y quién lo activó en Inmuebles › Destacados en portales. Quien lo pidió lo recibe siempre por correo y WhatsApp, y el propietario recibe un correo; los marcados reciben la copia.', 'channel' => 'Correo y WhatsApp', 'off' => ['whatsapp']],
        'propietario_solicitud' => ['label' => 'Solicitud de un propietario', 'description' => 'Lo que pide el propietario desde su menú: actualización, cambio de precio, publicar de nuevo o retirar el inmueble. El consultor/a del inmueble la recibe siempre por correo y WhatsApp.', 'channel' => 'Correo y WhatsApp', 'off' => ['whatsapp']],
      ],
    ],
    'privacidad' => [
      'label' => 'Protección de datos',
      'items' => [
        'datos_solicitud' => ['label' => 'Solicitud de datos personales', 'description' => 'Alguien pidió eliminar, corregir o conocer sus datos: llega el radicado y hasta cuándo se responde, y se recuerda cada día cuando falta poco. El responsable de datos lo recibe siempre (Configuración › Promoción › Permisos de publicidad).', 'channel' => 'Correo'],
      ],
    ],
    'club_pph' => [
      'label' => 'Club PPH',
      'items' => [
        'pph_registrado' => ['label' => 'Aliado registrado en el Club PPH', 'description' => 'Nombre, tarjeta, propiedad horizontal y quién lo registró. El consultor/a del aliado lo recibe siempre que lo registra otra persona.', 'channel' => 'Correo y WhatsApp', 'off' => ['whatsapp']],
      ],
    ],
    'reportes' => [
      'label' => 'Reportes y cuentas de cobro',
      'items' => [
        'cuenta_cobro_comercial' => ['label' => 'Cuenta de cobro de reportes comerciales', 'description' => 'Un funcionario creó su cuenta de cobro desde Mis reportes: número, total, período y cuántos reportes incluye. El WhatsApp abre esa cuenta en Reportes › Cuentas de cobro. Quien la creó no recibe aviso de lo suyo.', 'channel' => 'Correo y WhatsApp'],
        'cuenta_cobro_avisos' => ['label' => 'Cuenta de cobro de reportes de avisos', 'description' => 'Un funcionario creó su cuenta de cobro desde Mis reportes de avisos: número, total, período y cuántos reportes incluye. El WhatsApp abre esa cuenta en Reportes de avisos › Cuentas de cobro. Quien la creó no recibe aviso de lo suyo.', 'channel' => 'Correo y WhatsApp'],
      ],
    ],
    'promocion' => [
      'label' => 'Promoción',
      'items' => [
        'pop_stock_bajo' => ['label' => 'Material POP con stock bajo', 'description' => 'Cuando una entrega o un ajuste deja un producto en su stock mínimo o lo agota (una vez por producto al día).', 'channel' => 'Correo'],
      ],
    ],
  ];

  private Database $db;
  private Settings $settings;

  public function __construct(Database $db, Settings $settings)
  {
    $this->db = $db;
    $this->settings = $settings;
  }

  /** @return list<string> */
  public static function events(): array
  {
    $out = [];
    foreach (self::CATALOG as $group) {
      array_push($out, ...array_keys($group['items']));
    }
    return $out;
  }

  /** @return array<string,list<string>> evento => id_empleado de quienes reciben copia */
  public function settings(): array
  {
    $raw = $this->settings->get(self::SETTING, []);
    return self::clean(is_array($raw) ? $raw : []);
  }

  /**
   * @param array<string,mixed> $raw evento => id_empleado marcados
   * @param array<string,mixed>|null $channels evento => {correo: bool, whatsapp: bool}; null deja los que había
   */
  public function save(array $raw, ?array $channels = null): void
  {
    $this->settings->set(self::SETTING, self::clean($raw), Auth::userId());
    if ($channels !== null) {
      $out = [];
      foreach (self::events() as $event) {
        foreach (self::offered($event) as $channel) {
          $out[$event][$channel] = filter_var(((array) ($channels[$event] ?? []))[$channel] ?? false, FILTER_VALIDATE_BOOLEAN);
        }
      }
      $this->settings->set(self::CHANNELS_SETTING, $out, Auth::userId());
    }
    $this->settings->refresh();
  }

  /** @return list<string> Canales que ofrece el evento (correo, whatsapp), según su `channel` del catálogo. */
  public static function offered(string $event): array
  {
    $label = '';
    foreach (self::CATALOG as $group) {
      if (isset($group['items'][$event])) $label = (string) $group['items'][$event]['channel'];
    }
    return array_values(array_filter(array_keys(self::CHANNELS), static fn(string $channel): bool => stripos($label, self::CHANNELS[$channel]) !== false));
  }

  /** @return array<string,array<string,bool>> evento => canal => si las copias llegan por ahí (lo guardado o, si no, lo de entrada). */
  public function channels(): array
  {
    $saved = $this->settings->get(self::CHANNELS_SETTING, []);
    $saved = is_array($saved) ? $saved : [];
    $out = [];
    foreach (self::CATALOG as $group) {
      foreach ($group['items'] as $event => $item) {
        foreach (self::offered($event) as $channel) {
          $stored = is_array($saved[$event] ?? null) ? ($saved[$event][$channel] ?? null) : null;
          $out[$event][$channel] = is_bool($stored) ? $stored : !in_array($channel, (array) ($item['off'] ?? []), true);
        }
      }
    }
    return $out;
  }

  /** Si las copias del evento llegan por ese canal (correo o whatsapp). */
  public function sends(string $event, string $channel): bool
  {
    return (bool) ($this->channels()[$event][$channel] ?? false);
  }

  /**
   * Solo eventos conocidos y una vez cada funcionario.
   * @param array<string,mixed> $raw
   * @return array<string,list<string>>
   */
  private static function clean(array $raw): array
  {
    $out = [];
    foreach (self::events() as $event) {
      $ids = [];
      foreach ((array) ($raw[$event] ?? []) as $id) {
        $id = is_scalar($id) ? trim((string) $id) : '';
        if ($id !== '' && preg_match('/^[0-9]{1,20}$/D', $id) === 1) {
          $ids[$id] = $id;
        }
      }
      if ($ids !== []) {
        $out[$event] = array_values($ids);
      }
    }
    return $out;
  }

  /** @return list<array{id:string,nombre:string,correo:string,celular:string}> Funcionarios activos. */
  public function employees(): array
  {
    $out = [];
    foreach ($this->db->getResults("SELECT `id_empleado`, `nombre`, `correo`, `celular` FROM `" . $this->db->table('jet_cct_funcionarios') . "` WHERE `activo` = 'Si' ORDER BY `nombre` ASC") as $row) {
      $id = trim((string) ($row['id_empleado'] ?? ''));
      if ($id !== '') {
        $out[] = ['id' => $id, 'nombre' => trim((string) ($row['nombre'] ?? '')), 'correo' => trim((string) ($row['correo'] ?? '')), 'celular' => trim((string) ($row['celular'] ?? ''))];
      }
    }
    return $out;
  }

  /**
   * Funcionarios activos marcados en ese evento. Con $channel, solo si las copias del evento van por ese canal.
   * @return list<array{id:string,nombre:string,correo:string,celular:string}>
   */
  public function recipients(string $event, string $channel = ''): array
  {
    if ($channel !== '' && !$this->sends($event, $channel)) return [];
    $selected = array_flip($this->settings()[$event] ?? []);
    return $selected === [] ? [] : array_values(array_filter($this->employees(), static fn(array $employee): bool => isset($selected[$employee['id']])));
  }

  /** @return list<string> Correos de los marcados, si las copias del evento van por correo. */
  public function emails(string $event): array
  {
    $emails = [];
    foreach ($this->recipients($event, 'correo') as $recipient) {
      if (filter_var($recipient['correo'], FILTER_VALIDATE_EMAIL) !== false) {
        $emails[strtolower($recipient['correo'])] = $recipient['correo'];
      }
    }
    return array_values($emails);
  }
}
