<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Commercial\FollowUp\FollowUpPolicy;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Configuración › Seguimiento y calidad › Activación: si las alertas de seguimiento, los avisos a propietarios y los
 * controles de captación están apagados, en prueba con una persona o activos para todos, como las encuestas de atención.
 * Nacen en prueba.
 *
 * Los módulos lo leen con scope(): '' = todo el equipo, un id_empleado = solo esa persona y OFF = nadie. Cambiar de estado
 * vuelve a empezar la cuenta: lo que se acumuló antes no sale de una vez.
 */
final class ModuleActivation
{
  public const SETTING = 'commercial_activacion';
  public const OFF = 'apagada';
  public const TRIAL = 'prueba';
  public const ACTIVE = 'activa';
  public const MODES = [self::OFF => 'Apagada', self::TRIAL => 'En prueba', self::ACTIVE => 'Activa para todos'];
  public const DEFAULT_EMPLOYEE = '1';

  public const FOLLOW_UP = 'seguimiento';
  public const OWNERS = 'propietarios';
  public const CAPTATION = 'captacion';
  public const SALES = 'ventas';
  public const MARKET = 'muestras_m2';
  public const PROOFS = 'soportes';
  public const BROKERS = 'comisionistas';
  public const QUALIFICATION = 'calificacion';
  public const DEMAND_MAP = 'mapa_demanda';
  public const CAMPAIGNS = 'campanas';
  public const ROUTES = 'rutas';
  public const SIGNS = 'avisos';
  public const SIGN_ORIGIN = 'aviso_origen';
  public const RECOVERY = 'recuperacion';
  public const PPH = 'club_pph';
  public const CONTACT = 'bajas';
  public const GATE = 'revision_envios';
  public const PILOT = 'piloto_pph';
  public const SEGMENTS = 'segmentos';
  public const PROPERTY_DATA = 'datos_tipo';
  public const PROPERTY_CHECKS = 'avisos_formulario';
  public const PRICE_EXCEPTIONS = 'excepciones_precio';
  public const CAPTATION_QUALITY = 'calidad_captacion';
  public const DISCARDS = 'descartes';
  public const REFERRALS = 'referidos';
  /** módulo => [nombre, qué hace, qué pasa en cada estado] */
  public const MODULES = [
    self::FOLLOW_UP => ['Alertas de seguimiento', 'Avisa cuando un cliente de arriendo o venta se queda sin atender.', [
      self::OFF => 'No se revisa ninguna tarea ni se avisa a nadie.',
      self::TRIAL => 'Solo se revisan las tareas de esa persona y solo ella recibe los avisos.',
      self::ACTIVE => 'Se revisan las tareas de todo el equipo. Avisa al consultor/a y después a supervisión.',
    ]],
    self::OWNERS => ['Avisos a propietarios', 'Prepara el informe de cada inmueble antes de que venza. Mercadeo lo aprueba y entonces le llega al propietario por correo y WhatsApp, con la pregunta de si sigue disponible.', [
      self::OFF => 'No se le escribe a nadie. Quien ya recibió el mensaje todavía puede responder.',
      self::TRIAL => 'Los mensajes le llegan a esa persona, nunca al propietario, y las respuestas no crean solicitudes.',
      self::ACTIVE => 'Lo que se apruebe les llega a los propietarios y sus respuestas crean la solicitud.',
    ]],
    self::CAPTATION => ['Controles de captación', 'Pide con qué inmueble se cierra cada captación y avisa de las que hay que revisar.', [
      self::OFF => 'Las tareas se cierran, se postergan y se trasladan como antes, sin avisos. La lista se sigue viendo.',
      self::TRIAL => 'Las reglas nuevas y los avisos son solo para esa persona. A los demás no les cambia nada.',
      self::ACTIVE => 'Las reglas nuevas y los avisos son para todo el equipo.',
    ]],
    self::SALES => ['Cierre de ventas', 'Al cerrar o postergar una tarea de venta pregunta qué pasó con el cliente, como en arriendo, y al marcar un inmueble vendido pide el soporte de la venta.', [
      self::OFF => 'Las tareas de venta se cierran y se postergan como antes.',
      self::TRIAL => 'El formulario nuevo le sale solo a esa persona. A los demás no les cambia nada.',
      self::ACTIVE => 'El formulario nuevo le sale a todo el equipo.',
    ]],
    self::PROOFS => ['Soporte de retomas y motivos', 'Al postergar o cerrar una tarea de arriendo o de venta pide con qué se sabe lo que dijo el cliente. Sin haber hablado con él, la fecha es un reintento de pocos días.', [
      self::OFF => 'Se posterga y se cierra como antes, sin pedir el soporte.',
      self::TRIAL => 'Solo se le pide a esa persona. A los demás no les cambia nada.',
      self::ACTIVE => 'Se le pide a todo el equipo.',
    ]],
    self::BROKERS => ['Comisionistas', 'En la tarea avisa cuando quien busca es comisionista y qué se le puede compartir. Al editar la llamada deja decir cómo se sabe. No bloquea a nadie.', [
      self::OFF => 'La llamada guarda si es comisionista, como antes, sin avisos.',
      self::TRIAL => 'El aviso y la corrección le salen solo a esa persona. A los demás no les cambia nada.',
      self::ACTIVE => 'El aviso le sale a todo el equipo y la corrección a los cargos con ese permiso.',
    ]],
    self::QUALIFICATION => ['Calificación de búsquedas', 'En las tareas de arriendo y de venta dice qué falta saber del cliente para calificarlo. No frena ninguna gestión.', [
      self::OFF => 'La ficha se llena como antes y en la tarea no sale qué falta. La lista se sigue viendo.',
      self::TRIAL => 'El aviso le sale solo a esa persona. A los demás no les cambia nada.',
      self::ACTIVE => 'El aviso les sale a todos los cargos que tienen la ficha del cliente.',
    ]],
    self::DEMAND_MAP => ['Mapa de demanda', 'En el Mapa de cobertura agrega «Demanda · búsquedas únicas»: en qué barrios buscan los clientes. Los demás modos del mapa no cambian.', [
      self::OFF => 'El mapa se ve como antes.',
      self::TRIAL => 'Solo le sale a esa persona, si su cargo tiene el Mapa de cobertura.',
      self::ACTIVE => 'Les sale a todos los cargos con el Mapa de cobertura. Quien no ve las tareas de todo el equipo, solo ve sus clientes.',
    ]],
    self::ROUTES => ['Rutas en el mapa', 'En el Mapa de cobertura agrega «Rutas de avisos»: qué ruta lleva cada barrio, con su color y su responsable. Quien tiene el permiso las cambia ahí mismo, con motivo e historial.', [
      self::OFF => 'El mapa se ve como antes. Las rutas se cambian en Configuración › Ubicaciones.',
      self::TRIAL => 'Solo le sale a esa persona. Ojo: si cambia una ruta, el cambio vale para todo el equipo.',
      self::ACTIVE => 'Les sale a todos los cargos con el Mapa de cobertura. Las cambian solo los que tienen «Rutas de avisos: editar».',
    ]],
    self::SIGNS => ['Control de avisos', 'En Avisos en fachada agrega «Avisos por resolver»: qué avisos están vencidos, sin colocar, sin fecha o en otra ruta. Cada día le escribe a Mercadeo lo pendiente y a Gerencia un resumen por ruta.', [
      self::OFF => 'La lista no sale y no se le escribe a nadie. Avisos en fachada sigue igual.',
      self::TRIAL => 'La lista le sale solo a esa persona y los dos correos le llegan solo a ella.',
      self::ACTIVE => 'La lista les sale a los cargos con Avisos en fachada: quien no ve todo el equipo, solo ve sus inmuebles. Los correos les llegan a los que marques en Notificaciones internas.',
    ]],
    self::DISCARDS => ['Descartes de llamadas', 'Si una llamada de arriendo o venta no merece tarea, pide el motivo y su soporte. Si falta algo, queda pendiente. Algunos motivos los aprueba otra persona.', [
      self::OFF => 'Se marca «No merece tarea» como antes, sin pedir el motivo. Lo registrado se conserva.',
      self::TRIAL => 'Solo se le pide a esa persona. Ojo: si registra que alguien no quiere mensajes, el bloqueo es real.',
      self::ACTIVE => 'Se le pide a todo el que registre llamadas. Aprueban los cargos con «Descartes: aprobar» en Permisos.',
    ]],
    self::REFERRALS => ['Quién recomendó', 'En las tareas de arriendo, venta y captación deja anotar qué aliado del Club PPH recomendó al cliente o el inmueble. Otra persona lo verifica. No cambia el medio, los puntos ni la atención, y no le escribe a nadie.', [
      self::OFF => 'No se anota nada nuevo. Lo verificado sigue contando en los informes.',
      self::TRIAL => 'El botón le sale solo a esa persona. Para verificar hace falta otra: actívalo para todos cuando quieras probar eso.',
      self::ACTIVE => 'Lo anotan los cargos con «Origen y canal» y lo verifican los que tienen «Quién recomendó: verificar».',
    ]],
    self::SIGN_ORIGIN => ['Aviso que vio el cliente', 'Si una llamada llegó por un aviso en fachada, pregunta cuál vio. Si no se sabe, se anota por qué y se puede completar después.', [
      self::OFF => 'La llamada se registra como antes. El historial de cuándo estuvo puesto cada aviso se sigue guardando.',
      self::TRIAL => 'Solo se le pregunta a esa persona. A los demás no les cambia nada.',
      self::ACTIVE => 'Se le pregunta a todo el que registre llamadas.',
    ]],
    self::CAMPAIGNS => ['Campañas y origen', 'Reconoce en las llamadas la referencia de una campaña y deja anotar en la tarea, en «Origen y canal», por cuál llegó el cliente. No cambia el medio ni la atención.', [
      self::OFF => 'No se reconocen campañas. Lo registrado se sigue viendo en Promoción.',
      self::TRIAL => 'Las referencias se reconocen en todas las llamadas, pero la campaña solo la puede anotar esa persona.',
      self::ACTIVE => 'La puede anotar cada cargo con permiso para corregir el origen.',
    ]],
    self::RECOVERY => ['Recuperaciones de Mercadeo', 'En una tarea perdida o postergada, Mercadeo anota qué hizo para recuperar al cliente. Con eso se sabe después qué negocios volvieron por esa gestión y cuánto ingresó. No cambia la tarea.', [
      self::OFF => 'No se anota nada nuevo. Lo registrado se conserva.',
      self::TRIAL => 'El botón le sale solo a esa persona. Mientras tanto, los ingresos recuperados salen pendientes en los informes.',
      self::ACTIVE => 'El botón les sale a los cargos con ese permiso. Los ingresos se cuentan desde el día en que se activa: para tener el año completo, actívalo a más tardar el 1 de enero.',
    ]],
    self::PPH => ['Ficha del Club PPH', 'En cada aliado dice qué dato le falta o está mal escrito y cuáles son opcionales, en vez de una marca que no miraba ningún dato. También deja ubicar los conjuntos escritos con varios barrios. No le escribe a nadie.', [
      self::OFF => 'El listado se ve como antes, con la marca «Información incompleta».',
      self::TRIAL => 'Solo le sale a esa persona. Ojo: si ubica un conjunto en un barrio, vale para todo el equipo.',
      self::ACTIVE => 'Les sale a todos los cargos con el Club PPH. Los conjuntos, solo a los que tienen «Conjuntos por ubicar».',
    ]],
    self::PILOT => ['Piloto del Club PPH', 'La lista de aliados por revisar: con cada uno se confirma o se corrige su ficha, dónde trabaja y por dónde se le encuentra, y queda anotado cómo terminó. No le escribe a nadie ni cambia puntos o beneficios.', [
      self::OFF => 'La lista no sale. Lo revisado se conserva.',
      self::TRIAL => 'La lista le sale solo a esa persona. Ojo: lo que corrija cambia la ficha del aliado, y lo que revise cuenta en los indicadores.',
      self::ACTIVE => 'Les sale a los cargos con «Piloto de revisión» en Permisos. Quien no ve todo el equipo, solo ve sus aliados.',
    ]],
    self::CONTACT => ['Bajas de publicidad', 'Deja registrar una sola vez a quien no quiere publicidad, pide una pausa o tiene un número equivocado. Vale en los envíos masivos y en Notificaciones, en todas las listas. No le escribe a nadie.', [
      self::OFF => 'No se registran bajas nuevas. Las que ya están se siguen respetando.',
      self::TRIAL => 'Solo las registra esa persona. Ojo: lo que registre se respeta en los envíos de todo el equipo.',
      self::ACTIVE => 'Las registran los cargos con «Gestionar contacto».',
    ]],
    self::GATE => ['Revisión antes de enviar', 'Los envíos masivos de publicidad solo salen a quien autorizó recibirla y dejó prueba, no está en el Registro de Números Excluidos y no ha recibido demasiado. Los avisos de servicio no cambian.', [
      self::OFF => 'Los envíos salen como antes: solo se respetan las bajas y los permisos de cada lista, que nacen en «sí».',
      self::TRIAL => 'Solo se revisan los envíos que prepare esa persona. Los de los demás salen como antes.',
      self::ACTIVE => 'Se revisan los envíos de todos. Mientras no haya autorizaciones registradas, ninguna publicidad sale.',
    ]],
    self::SEGMENTS => ['Segmentos', 'En Promoción, Mercadeo guarda reglas para encontrar grupos de personas (qué son de nosotros, en qué barrio, con qué inmueble) y ve cuántas hay hoy y a cuántas se les puede escribir. Solo totales: no muestra quiénes son ni envía nada.', [
      self::OFF => 'La pestaña no sale. Las reglas guardadas se conservan.',
      self::TRIAL => 'La pestaña le sale solo a esa persona.',
      self::ACTIVE => 'Les sale a los cargos con «Segmentos» en Permisos. Las guardan solo los que tienen «Segmentos: crear y cambiar».',
    ]],
    self::PROPERTY_DATA => ['Lotes y datos por tipo', 'En el formulario del inmueble pregunta a qué parte del lote corresponde el precio y datos como frente, altura o ascensor. En Inmuebles agrega la lista de lo que falta. Solo avisa: no frena publicar ni retira inmuebles.', [
      self::OFF => 'El formulario y la lista quedan como antes. Lo guardado se conserva y le sigue llegando a Gestión Financiera.',
      self::TRIAL => 'Las preguntas y la lista le salen solo a esa persona.',
      self::ACTIVE => 'Las preguntas le salen a todo el equipo. La lista, a los cargos con «Lotes y datos por completar» en Permisos; validar el terreno pide además su permiso.',
    ]],
    self::PROPERTY_CHECKS => ['Avisos al llenar el inmueble', 'En el formulario del inmueble avisa si un dato no cuadra: un área o un precio raros, el punto del mapa lejos del barrio o un texto que dice otra cosa. Los borradores se guardan siempre.', [
      self::OFF => 'El formulario queda como antes, sin avisos.',
      self::TRIAL => 'Los avisos le salen solo a esa persona. Para publicar o actualizar debe corregirlos o decir por qué están bien.',
      self::ACTIVE => 'Los avisos le salen a todo el equipo. Para publicar o actualizar hay que corregirlos o decir por qué están bien.',
    ]],
    self::PRICE_EXCEPTIONS => ['Excepciones de precio', 'Si un precio real se sale del rango, quien publica explica por qué y sube un soporte. Lo aprueba otra persona, hasta una fecha. También revisa el precio nuevo de un inmueble que ya está público.', [
      self::OFF => 'La revisión de precio queda como antes: gerencia autoriza con un comentario.',
      self::TRIAL => 'Solo se le pide a esa persona cuando publica o actualiza. Ojo: lo que pida lo debe aprobar otra, aunque tenga el permiso.',
      self::ACTIVE => 'Se le pide a todo el equipo. Lo aprueban los cargos que revisan los precios atípicos, nunca quien lo pidió ni el consultor/a del inmueble.',
    ]],
    self::CAPTATION_QUALITY => ['Calidad de la captación', 'En Inmuebles agrega la lista de captaciones nuevas para comprobar cinco cosas de cómo entraron: Captación tres y Mercadeo dos. Con eso se mide el mes. No frena publicar ni cambia comisiones.', [
      self::OFF => 'La lista no sale. Lo que había al publicar cada captación se sigue guardando.',
      self::TRIAL => 'La lista le sale solo a esa persona. Ojo: lo que evalúe cuenta en el indicador del mes.',
      self::ACTIVE => 'Les sale a los cargos con «Calidad de la captación» en Permisos. Cada área evalúa lo suyo.',
    ]],
    self::MARKET => ['Muestras del valor por m²', 'En Precios atípicos dice qué muestras se pueden comparar y por qué, y trae avisos de otras inmobiliarias. No cambia el límite ni lo que se publica.', [
      self::OFF => 'Precios atípicos y la Calculadora de mercado se ven como antes.',
      self::TRIAL => 'Solo las ve esa persona, si su cargo revisa los precios atípicos o tiene la vista completa de la calculadora.',
      self::ACTIVE => 'Las ven todos los cargos que revisan los precios atípicos o tienen la vista completa de la calculadora.',
    ]],
  ];

  /** @return array{modo:string,prueba:string,cambio:int,por:string} */
  public static function state(Settings $settings, string $module): array
  {
    if (!isset(self::MODULES[$module])) throw new \LogicException('Módulo sin activación: ' . $module);
    $stored = $settings->get(self::SETTING, []);
    $saved = is_array($stored) && is_array($stored[$module] ?? null) ? $stored[$module] : [];
    return [
      'modo' => isset(self::MODES[$saved['modo'] ?? '']) ? (string) $saved['modo'] : self::TRIAL,
      'prueba' => trim((string) ($saved['prueba'] ?? '')) ?: self::DEFAULT_EMPLOYEE,
      'cambio' => (int) ($saved['cambio'] ?? 0),
      'por' => trim((string) ($saved['por'] ?? '')),
    ];
  }

  /** A quién aplica: '' = a todos, un id_empleado = solo a esa persona, OFF = a nadie. */
  public static function scope(Settings $settings, string $module): string
  {
    $state = self::state($settings, $module);
    return match ($state['modo']) {
      self::ACTIVE => '',
      self::TRIAL => $state['prueba'],
      default => self::OFF,
    };
  }

  /** Si con ese alcance entra lo de esa persona. */
  public static function includes(string $employee, string $scope): bool
  {
    return $scope === '' || ($scope !== self::OFF && trim($employee) === $scope);
  }

  /** «en prueba con el funcionario 1», para el resultado del cron. */
  public static function describe(Settings $settings, string $module): string
  {
    $state = self::state($settings, $module);
    return mb_strtolower(self::MODES[$state['modo']]) . ($state['modo'] === self::TRIAL ? ' con el funcionario ' . $state['prueba'] : '');
  }

  /** @return array<string,mixed> Lo que pinta la pantalla de Configuración. */
  public static function view(Database $db, Settings $settings, int $now): array
  {
    $people = $names = [];
    foreach ($db->getResults('SELECT `id_empleado`, `nombre`, `activo` FROM `' . $db->table('jet_cct_funcionarios') . '` ORDER BY `nombre`') as $row) {
      $id = trim((string) $row['id_empleado']);
      if ($id === '') continue;
      $names[$id] = trim((string) $row['nombre']);
      if ((string) $row['activo'] === 'Si') $people[] = ['id' => $id, 'nombre' => $names[$id]];
    }
    $modules = [];
    foreach (self::MODULES as $key => [$title, $help, $texts]) {
      $state = self::state($settings, $key);
      $modules[] = ['clave' => $key, 'nombre' => $title, 'ayuda' => $help, 'textos' => $texts, 'modo' => $state['modo'], 'prueba' => $state['prueba'],
        'cambio' => $state['cambio'] > 0 ? date('d/m/Y', $state['cambio']) . ($state['por'] !== '' ? ' por ' . ($names[$state['por']] ?? 'el funcionario ' . $state['por']) : '') : ''];
    }
    // Cuántos mensajes quedarían por aprobar en la primera revisión: es lo que hay que saber antes de activarlo.
    $first = null;
    try {
      $groups = (new OwnerNotices\OwnerNotices($db, $settings, only: ''))->due($now);
      $first = ['mensajes' => count($groups), 'inmuebles' => array_sum(array_map('count', $groups))];
    } catch (\Throwable $exception) {
      error_log('[activacion] ' . $exception->getMessage());
    }
    return ['modos' => self::MODES, 'modulos' => $modules, 'funcionarios' => $people, 'primer_envio' => $first, 'informes' => OwnerNotices\OwnerReportSource::configured(),
      'aprueban' => count((new CommercialInternalNotifications($db, $settings))->emails(OwnerNotices\OwnerReportNotifier::EVENT))];
  }

  /**
   * @param array<string,mixed> $input modulos (clave => modo, prueba) y confirma_propietarios
   * @return string Qué cambió.
   * @throws \InvalidArgumentException Con lo que falta o está mal.
   */
  public static function save(Database $db, Settings $settings, array $input, string $employee, int $userId, int $now): string
  {
    $settings->refresh();
    $sent = is_array($input['modulos'] ?? null) ? $input['modulos'] : [];
    $next = $changed = [];
    foreach (self::MODULES as $key => [$title]) {
      $current = self::state($settings, $key);
      $own = is_array($sent[$key] ?? null) ? $sent[$key] : null;
      // Lo que no llega se queda como estaba.
      if ($own === null) {
        $next[$key] = $current;
        continue;
      }
      $mode = is_string($own['modo'] ?? null) ? $own['modo'] : '';
      if (!isset(self::MODES[$mode])) throw new \InvalidArgumentException('Elige si «' . $title . '» está apagada, en prueba o activa.');
      $trial = is_scalar($own['prueba'] ?? null) ? trim((string) $own['prueba']) : '';
      if ($mode === self::TRIAL && ($trial === '' || $db->getVar('SELECT 1 FROM `' . $db->table('jet_cct_funcionarios') . "` WHERE TRIM(`id_empleado`) = ? AND `activo` = 'Si' LIMIT 1", [$trial]) === null)) {
        throw new \InvalidArgumentException('Elige con qué funcionario se prueba «' . $title . '».');
      }
      if ($mode !== self::TRIAL) $trial = $current['prueba'];
      if ($mode === $current['modo'] && $trial === $current['prueba']) {
        $next[$key] = $current;
        continue;
      }
      if ($key === self::OWNERS && $mode === self::ACTIVE && !filter_var($input['confirma_propietarios'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        throw new \InvalidArgumentException('Confirma que desde ahora se les escribe a los propietarios.');
      }
      $next[$key] = ['modo' => $mode, 'prueba' => $trial, 'cambio' => $now, 'por' => trim($employee)];
      $changed[$key] = $title . ': ' . mb_strtolower(self::MODES[$mode]);
    }
    if ($changed === []) return 'No hubo cambios.';

    $recoveries = isset($changed[self::RECOVERY]) ? (new Recovery\MarketingRecoveries($db))->prepare() : null;
    $pdo = $db->pdo();
    $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
      $settings->set(self::SETTING, $next, $userId);
      // Vuelve a empezar la cuenta, también si se apagó y se enciende igual que estaba.
      if (isset($changed[self::FOLLOW_UP]) && $next[self::FOLLOW_UP]['modo'] !== self::OFF) {
        $stored = $settings->get(FollowUpPolicy::SETTING, []);
        $settings->set(FollowUpPolicy::SETTING, ['desde' => $now, 'solo' => self::scope($settings, self::FOLLOW_UP)] + (is_array($stored) ? $stored : []), $userId);
      }
      $recoveries?->mark($next[self::RECOVERY]['modo'], trim($employee), $now);
      if (isset($changed[self::CAPTATION])) $settings->set(Captation\CaptationReview::SETTING, ['desde' => 0, 'solo' => ''], $userId);
      if ($owns) $pdo->commit();
    } catch (\Throwable $exception) {
      if ($owns) $pdo->rollBack();
      $settings->refresh();
      throw $exception;
    }
    $settings->refresh();
    return 'Guardado. ' . implode('. ', $changed) . '.';
  }
}
