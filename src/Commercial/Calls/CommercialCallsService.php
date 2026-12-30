<?php

declare(strict_types=1);

namespace SCM\Commercial\Calls;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\CommercialTaskReasons;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Commercial\Medios\MedioCatalog;
use SCM\Commercial\Medios\MedioResolver;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Reglas del módulo Llamadas (Actividades comerciales).
 *
 * - El medio se elige al registrar la llamada. Mientras no tenga tarea se puede corregir (si se registró mal), igual que si
 *   merece o no tarea; con tarea queda fijo porque la tarea ya lo heredó. Si la persona vuelve por otro medio es otra
 *   solicitud: una llamada nueva, con su medio y su tarea, que queda en el historial del contacto.
 * - Si viene del Club PPH se pide la tarjeta del aliado. Aliado y tarjeta quedan en la llamada y en la tarea, con
 *   `bandera` = No, que es como el proceso de puntos sabe que ese cliente dado todavía no sumó.
 * - La tarea hereda el medio de su llamada y una llamada solo crea una tarea.
 * El registro de cliente replica la acción "registro-cliente" del formulario anterior (Arriendo, Venta, Arriendo o venta).
 */
final class CommercialCallsService
{
  public const VIEW = 'llamadas';
  public const PER_PAGE = 24;
  public const PPH_MEDIO = 'Club PPH';

  public const CLIENT_TOPICS = ['Arriendo' => 'Cliente para arriendo', 'Venta' => 'Cliente para venta', 'Arriendo o venta' => 'Cliente para arriendo - venta'];
  private const LISTING_TOPICS = ['Captacion', 'Recaptacion'];
  private const DEFAULT_PRIORITY = 'Prioridad comercial';
  private const DUPLICATE_SECONDS = 60;

  private Database $db;
  private Settings $settings;
  private CommercialAccessPolicy $policy;
  private CommercialCallsRepository $repository;
  private MedioCatalog $medios;
  /** @var array<string,mixed> */
  private array $config;
  private ?CommercialCallsNotifier $notifier;

  /** @param array<string,mixed> $config */
  public function __construct(Database $db, Settings $settings, CommercialAccessPolicy $policy, array $config, ?CommercialCallsNotifier $notifier = null)
  {
    $this->db = $db;
    $this->settings = $settings;
    $this->policy = $policy;
    $this->config = $config;
    $this->repository = new CommercialCallsRepository($db);
    $this->medios = new MedioCatalog($db, $settings);
    $this->notifier = $notifier;
  }

  private ?\SCM\Commercial\Contact\ContactRestrictions $contacts = null;

  /** ¿Le sale «Gestionar contacto» y quién tiene una baja o una pausa? */
  public function managesContacts(): bool
  {
    return $this->policy->canAct(\SCM\Commercial\Contact\ContactRestrictions::ACTION) && \SCM\Commercial\Contact\ContactRestrictions::enabled($this->settings, $this->me());
  }

  /** «No quiere publicidad · solo WhatsApp», o vacío. @param array<string,mixed> $row celular y email */
  public function contactLabel(array $row): string
  {
    return ($this->contacts ??= new \SCM\Commercial\Contact\ContactRestrictions($this->db))->label($row);
  }

  /** El `id_empleado` real de la sesión; vacío si no se sabe quién es. */
  public function me(): string
  {
    $id = trim(Auth::employeeId());
    if ($id !== '' || Auth::userId() <= 0) {
      return $id;
    }
    return trim((string) $this->db->getVar('SELECT `id_empleado` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE `_ID` = ? LIMIT 1', [Auth::userId()]));
  }

  public function seesTeam(): bool
  {
    return $this->policy->canSeeAll(self::VIEW);
  }

  public function pphMedio(): string
  {
    return $this->medios->canonical(self::PPH_MEDIO);
  }

  /**
   * @param array<string,mixed> $input
   * @return array{filters:array<string,string>,page:int,per_page:int,total:int,counts:array<string,int>,rows:list<array<string,mixed>>}
   */
  public function listing(array $input): array
  {
    $filters = [];
    foreach (['q', 'medio', 'tema', 'estado', 'empleado', 'desde', 'hasta', 'tarjeta', 'comisionista', 'inmediato', 'mes'] as $key) {
      $value = $input['ll_' . $key] ?? '';
      $filters[$key] = is_scalar($value) ? mb_substr(trim((string) $value), 0, 120) : '';
    }
    $page = max(1, (int) ($input['ll_pag'] ?? 1));
    $team = $this->seesTeam();
    // Qué aviso vio, solo para quien ya lo anota (CallSigns).
    $signs = CallSigns::enabled($this->settings, $this->me()) ? new CallSigns($this->db, $this->settings) : null;
    $wanted = is_scalar($input['ll_aviso'] ?? null) ? (string) $input['ll_aviso'] : '';
    $filters['aviso'] = $signs !== null && in_array($wanted, ['con', 'falta'], true) ? $wanted : '';
    // Por qué no lleva tarea, solo para quien ya lo registra (CallDiscards).
    $discards = $this->asksDiscard() ? new CallDiscards($this->db) : null;
    $wanted = is_scalar($input['ll_descarte'] ?? null) ? (string) $input['ll_descarte'] : '';
    $filters['descarte'] = $discards !== null && in_array($wanted, ['pendientes', 'aprobar', 'visitas', 'vencidos', 'validados', 'historicos'], true) ? $wanted : '';
    $result = $this->repository->search($filters + ($discards !== null && $filters['descarte'] !== '' ? ['descarte_sql' => $discards->filter($filters['descarte'], time())] : []) + ($signs !== null && $filters['aviso'] !== '' ? ['aviso_sql' => $signs->filter($filters['aviso'])] : []), $team ? null : $this->me(), $page, self::PER_PAGE, $this->pphMedio());
    $taskIds = array_map(static fn(array $row): string => trim((string) ($row['id_ticket'] ?? '')), $result['rows']);
    $tasks = $this->repository->taskStatuses($taskIds);
    $origins = $this->repository->taskOrigins($taskIds);
    $names = $this->repository->employeeNames();
    $me = $this->me();
    $marks = $this->marks(array_map(static fn(array $row): int => (int) $row['_ID'], $result['rows']));
    $signMedios = $signs !== null ? $signs->medios() : [];
    $seen = $signs !== null ? $signs->last(array_map(static fn(array $row): int => (int) $row['_ID'], $result['rows'])) : [];
    $reasons = $discards !== null ? $discards->last(array_map(static fn(array $row): int => (int) $row['_ID'], $result['rows'])) : [];
    $rows = array_map(function (array $row) use ($tasks, $origins, $names, $me, $team, $marks, $signMedios, $seen, $discards, $reasons): array {
      $task = self::taskId($row);
      return [
        'descarte' => $discards !== null ? CallDiscards::describe($row, $reasons[(int) $row['_ID']] ?? null, time()) : null,
        'aviso' => isset($signMedios[trim((string) ($row['medio'] ?? ''))]) ? CallSigns::describe($seen[(int) $row['_ID']] ?? null) : null,
        'id' => (int) $row['_ID'],
        'fecha' => self::dateLabel($row['fecha'] ?? 0),
        'hora' => self::timeLabel($row['fecha'] ?? 0),
        'cliente' => (string) ($row['cliente'] ?? ''),
        'celular' => (string) ($row['celular'] ?? ''),
        'email' => (string) ($row['email'] ?? ''),
        'tema' => (string) ($row['tema_ayuda'] ?? ''),
        'tipo' => (string) ($row['tipo_inmueble'] ?? ''),
        'inmueble' => (string) ($row['id_inmueble'] ?? ''),
        'medio' => (string) ($row['medio'] ?? ''),
        'aliado' => (string) ($row['nombre_pph'] ?? ''),
        'tarjeta' => (string) ($row['tarjeta_pph'] ?? ''),
        'responsable' => $names[trim((string) ($row['id_empleado'] ?? ''))] ?? '',
        'merece' => (string) ($row['merece_ticket'] ?? ''),
        'comisionista' => trim((string) ($row['comisionista'] ?? '')) === 'Si',
        'comisionista_fuente' => BrokerMarks::describe($row, $marks[(int) $row['_ID']] ?? null)['fuente'],
        'mas_adelante' => trim((string) ($row['cliente_inmediato'] ?? '')) === 'No',
        'mes' => trim((string) ($row['mes_inmueble'] ?? '')),
        'tarea' => $task,
        'tarea_estado' => $task > 0 ? ($tasks[(string) $task] ?? '') : '',
        // La llamada puede apuntar a una tarea que ya se eliminó: entonces no se ofrece abrirla.
        'tarea_existe' => $task > 0 && array_key_exists((string) $task, $tasks),
        'ligada' => self::linkedTo($task, (int) $row['_ID'], $origins),
        'editable' => $this->policy->canAct('llamadas_editar') && $this->canAccess($row, $me, $team),
        // Se borra si no tiene tarea o si su tarea ya se eliminó (quedó huérfana).
        'borrable' => $this->policy->canAct('llamadas_eliminar') && ($task === 0 || !array_key_exists((string) $task, $tasks) || self::linkedTo($task, (int) $row['_ID'], $origins)) && $this->canAccess($row, $me, $team),
        'solicitudes' => (int) ($row['_solicitudes'] ?? 1),
      ];
    }, $result['rows']);
    return ['filters' => $filters, 'page' => $page, 'per_page' => self::PER_PAGE, 'total' => $result['total'], 'counts' => $result['counts'], 'rows' => $rows];
  }

  /** @return array<string,mixed> Listas de los formularios y filtros. */
  public function options(): array
  {
    $glossary = fn(int $id): array => array_column($this->repository->glossary($id), 'value');
    $topics = self::callTopics($glossary(816) ?: CommercialTicketsRepository::COMMERCIAL_TOPICS);
    return [
      'temas' => $topics,
      'tipos' => $glossary(783),
      'destinaciones' => $glossary(785),
      // Uso y factores: listas de Configuración › Motivos y listas (empezaron con los glosarios 292 y 293, que no se tocan).
      'usos' => CommercialTaskReasons::options($this->settings, 'uso'),
      'factores' => CommercialTaskReasons::options($this->settings, 'factores'),
      'meses' => $glossary(270),
      'prioridades' => $glossary(447) ?: [self::DEFAULT_PRIORITY],
      'paises' => $this->repository->countries(),
      'medios' => array_column($this->medios->active(), 'nombre'),
      'medios_filtro' => array_column($this->medios->all(), 'nombre'),
      'funcionarios' => (new CommercialTicketsRepository($this->db))->ticketEmployees($this->commercialCargos()),
      'pph_medio' => $this->pphMedio(),
      'barrios' => (new CommercialTicketsRepository($this->db))->neighborhoodOptions(),
      'propositos' => CommercialTaskReasons::options($this->settings, self::PURPOSE_LIST),
    ];
  }

  public const NEIGHBORHOOD_NEEDED = 'Escribe el barrio (si le sirve cualquier zona, escribe «Sin preferencia»).';

  /** Barrio de quien no tiene preferencia: le sirve cualquier zona. */
  public const ANY_NEIGHBORHOOD = 'Sin preferencia';

  /** Barrios que se pueden guardar como pedidos en una solicitud. */
  public const MAX_NEIGHBORHOODS = 15;

  /**
   * Barrios que pidió o acepta quien busca en arriendo o venta (columna barrios_pedidos, separados por coma): el barrio de la
   * solicitud y los otros que le sirven. El barrio de un inmueble con código no se cuenta solo, porque es el del anuncio y no
   * una preferencia. «Sin preferencia» reemplaza a los demás.
   * @param array<string,mixed> $input otros_barrios[]: nombres del catálogo de barrios
   * @param list<string> $catalog
   */
  public static function requestedNeighborhoods(array $input, string $main, bool $fromProperty, array $catalog, string $saved = ''): string
  {
    $any = MedioResolver::key(self::ANY_NEIGHBORHOOD);
    if (!$fromProperty && MedioResolver::key($main) === $any) {
      return self::ANY_NEIGHBORHOOD;
    }
    $allowed = [$any => self::ANY_NEIGHBORHOOD];
    foreach (array_merge($catalog, self::neighborhoodList($saved)) as $name) {
      $allowed += [MedioResolver::key((string) $name) => trim((string) $name)];
    }
    $chosen = !$fromProperty && $main !== '' ? [MedioResolver::key($main) => $main] : [];
    $others = $input['otros_barrios'] ?? [];
    foreach (is_array($others) ? $others : [$others] as $value) {
      $value = is_scalar($value) ? trim((string) $value) : '';
      if ($value === '') {
        continue;
      }
      $key = MedioResolver::key($value);
      if (!isset($allowed[$key])) {
        throw new \InvalidArgumentException('El barrio «' . mb_substr($value, 0, 60) . '» no está en la lista: elige los otros barrios del buscador.');
      }
      if ($key === $any) {
        return self::ANY_NEIGHBORHOOD;
      }
      $chosen += [$key => $allowed[$key]];
    }
    if (count($chosen) > self::MAX_NEIGHBORHOODS) {
      throw new \InvalidArgumentException('Elige máximo ' . self::MAX_NEIGHBORHOODS . ' barrios; si le sirve cualquiera, marca «Sin preferencia».');
    }
    return implode(', ', $chosen);
  }

  /** @return list<string> Los barrios de la columna barrios_pedidos. */
  public static function neighborhoodList(mixed $saved): array
  {
    return array_values(array_unique(array_filter(array_map('trim', explode(',', is_scalar($saved) ? (string) $saved : '')), static fn(string $name): bool => $name !== '')));
  }

  /**
   * Los otros barrios que se marcan en el formulario: los pedidos sin el barrio de la solicitud (que va en su campo), salvo
   * que ese sea el del inmueble.
   * @return list<string>
   */
  public static function otherNeighborhoods(mixed $saved, string $main, bool $fromProperty): array
  {
    $key = MedioResolver::key($main);
    return array_values(array_filter(self::neighborhoodList($saved), static fn(string $name): bool => $fromProperty || MedioResolver::key($name) !== $key));
  }

  /** Cuando el cliente no dijo si lo necesita ya o más adelante. Reportes no lo cuenta como inmediato ni como «más adelante». */
  public const UNCONFIRMED = 'Por confirmar';

  /** Lista de Configuración › Motivos con el propósito del cliente (para qué quiere el inmueble). */
  public const PURPOSE_LIST = 'proposito';

  /**
   * Para qué quiere el inmueble quien busca en arriendo o venta (lista «Propósito del cliente»).
   * @param array<string,mixed> $input
   */
  private function purpose(array $input, string $saved = ''): string
  {
    return $this->listed(self::PURPOSE_LIST, $input, 'proposito', $saved);
  }

  /**
   * Opción de una lista de Configuración › Motivos y listas (propósito, uso): la elegida o, con «Otro», lo escrito en
   * {campo}_otro, que se agrega a la lista (CommercialTaskReasons::resolveOther). Un valor ya guardado sigue valiendo
   * aunque haya salido de la lista.
   * @param array<string,mixed> $input
   */
  private function listed(string $list, array $input, string $field, string $saved = ''): string
  {
    $value = is_scalar($input[$field] ?? null) ? trim((string) $input[$field]) : '';
    $options = CommercialTaskReasons::options($this->settings, $list);
    if ($value === '' || (!in_array($value, $options, true) && !CommercialTaskReasons::isOther($value) && $value !== $saved)) {
      CommercialTaskReasons::pick($this->settings, $list, '');
    }
    return CommercialTaskReasons::resolveOther($this->settings, $list, $value, $input[$field . '_otro'] ?? '', $options, Auth::userId());
  }

  /**
   * Factores importantes marcados (al menos uno): los de la lista, los ya guardados y, con «Otro», lo escrito en
   * factores_otro, que se agrega a la lista.
   * @param array<string,mixed> $input
   * @param list<string> $saved
   * @return list<string>
   */
  private function factorsFrom(array $input, string $field, array $saved = []): array
  {
    $options = CommercialTaskReasons::options($this->settings, 'factores');
    $picked = array_values(array_unique(array_filter(array_map(static fn($value): string => is_scalar($value) ? trim((string) $value) : '', (array) ($input[$field] ?? [])), static fn(string $value): bool => $value !== '')));
    $out = [];
    foreach ($picked as $value) {
      if (CommercialTaskReasons::isOther($value)) {
        $out[] = CommercialTaskReasons::resolveOther($this->settings, 'factores', $value, $input['factores_otro'] ?? '', $options, Auth::userId());
      } elseif (in_array($value, $options, true) || in_array($value, $saved, true)) {
        $out[] = $value;
      }
    }
    if ($out === []) {
      CommercialTaskReasons::pick($this->settings, 'factores', '');
    }
    return array_values(array_unique($out));
  }

  /**
   * Tareas abiertas del contacto (las cerradas no cuentan): si vuelve por otro medio, se pregunta si es lo mismo que ya
   * pidió o una solicitud diferente.
   * @return list<array<string,mixed>>
   */
  public function openTasks(string $digits): array
  {
    if (strlen($digits) < 7) {
      return [];
    }
    return array_values(array_filter($this->repository->contactTasks($digits), static fn(array $task): bool => !CommercialStatusCatalog::isClosed((string) ($task['estado_comercial'] ?? ''), (string) ($task['estado'] ?? ''))));
  }

  /** Lo que llega al navegador de cada tarea abierta del contacto para elegir: número, tema, estado y responsable. @return list<array<string,mixed>> */
  public function openTaskChoices(string $digits): array
  {
    $names = $this->repository->employeeNames();
    return array_map(static fn(array $task): array => [
      'id' => (int) $task['_ID'], 'tema' => (string) ($task['tema_ayuda'] ?? ''), 'estado' => (string) ($task['estado_comercial'] ?? ''),
      'medio' => (string) ($task['medio'] ?? ''), 'responsable' => $names[trim((string) ($task['id_empleado'] ?? ''))] ?? '',
    ], $this->openTasks($digits));
  }

  /**
   * Respuesta a «¿Qué es esta solicitud?» cuando el contacto tiene tareas abiertas: la tarea si es lo mismo que ya pidió,
   * null si es una solicitud diferente (o si no tiene tareas abiertas).
   * @param array<string,mixed> $input
   * @return array<string,mixed>|null
   */
  private function sameRequestTask(array $input, string $digits): ?array
  {
    $open = $this->openTasks($digits);
    if ($open === []) {
      return null;
    }
    $choice = is_scalar($input['misma_tarea'] ?? null) ? trim((string) $input['misma_tarea']) : '';
    if ($choice === '') {
      throw new \InvalidArgumentException('Este contacto tiene la tarea #' . (int) $open[0]['_ID'] . ' abierta: indica si es lo mismo que ya pidió o una solicitud diferente.');
    }
    if ($choice === self::NEW_REQUEST) {
      return null;
    }
    foreach ($open as $task) {
      if ((int) $task['_ID'] === (int) $choice) {
        return $this->repository->task((int) $choice);
      }
    }
    throw new \InvalidArgumentException('Esa tarea ya no está abierta. Elige otra vez qué es esta solicitud.');
  }

  /** Valor de «¿Qué es esta solicitud?» para una solicitud diferente (crea su propia tarea). */
  public const NEW_REQUEST = 'nueva';

  /** Lo que queda en la descripción cuando el cliente aún no tiene presupuesto. */
  public const NO_BUDGET_NOTE = 'Presupuesto: aún no lo tiene definido, consultar.';

  /**
   * ¿El cliente cuenta con presupuesto? (solo arriendo y venta). Sí: se exige el valor. No: no se guarda valor y la
   * descripción dice que aún no lo tiene definido. Sin respuesta pero con valor cuenta como Sí.
   * @param array<string,mixed> $input
   * @return array{0:string,1:string} Presupuesto y descripción.
   */
  private static function budget(array $input, string $description, bool $offer): array
  {
    if (!$offer) {
      return ['', $description];
    }
    $amount = self::amount(is_scalar($input['presupuesto'] ?? null) ? (string) $input['presupuesto'] : '');
    $amount = $amount === '0' ? '' : $amount;
    $answer = is_scalar($input['tiene_presupuesto'] ?? null) ? trim((string) $input['tiene_presupuesto']) : '';
    if ($answer === '' && $amount !== '') {
      $answer = 'Si';
    }
    if ($answer === 'No') {
      $note = str_contains($description, self::NO_BUDGET_NOTE) ? '' : self::NO_BUDGET_NOTE;
      return ['', trim($description . ($description !== '' && $note !== '' ? "\n" : '') . $note)];
    }
    if ($answer !== 'Si') {
      throw new \InvalidArgumentException('Indica si el cliente cuenta con presupuesto.');
    }
    if ($amount === '') {
      throw new \InvalidArgumentException('Escribe el presupuesto del cliente.');
    }
    return [$amount, $description];
  }

  /**
   * La respuesta a «¿El cliente cuenta con presupuesto?» como dato (tiene_presupuesto), no solo en la descripción: Reportes la
   * entrega a Gestión Financiera. budget() ya exigió la respuesta y, con Sí, el valor.
   */
  private static function budgetAnswer(string $amount, bool $offer): string
  {
    return $offer ? ($amount !== '' ? 'Si' : 'No') : '';
  }

  /** Quien pregunta por un inmueble con código: si busca ese mismo tipo y barrio, o solo le llamó la atención ese anuncio. */
  public const AD_MATCH = ['Si', 'No', 'No sabe'];

  /**
   * ¿Busca ese mismo tipo y barrio? (busca_como_anuncio). Es opcional: sin respuesta, el tipo y el barrio siguen siendo los del
   * anuncio y no cuentan como pedidos por el cliente. Con Si, el barrio del inmueble pasa también a barrios_pedidos.
   * @param array<string,mixed> $input
   */
  private static function adMatch(array $input, bool $fromProperty, string $saved = ''): string
  {
    $value = is_scalar($input['busca_como_anuncio'] ?? null) ? trim((string) $input['busca_como_anuncio']) : $saved;
    if (!$fromProperty || $value === '') {
      return '';
    }
    if (!in_array($value, self::AD_MATCH, true)) {
      throw new \InvalidArgumentException('Indica si el cliente busca ese mismo tipo y barrio.');
    }
    return $value;
  }

  /** Lo que respondió el cliente sobre la administración: si el presupuesto que dio ya la incluye. Solo en arriendo. */
  public const ADMIN_FEE = ['Si', 'No', 'No sabe'];

  /**
   * Mínimo del presupuesto (opcional) y si incluye la administración (arriendo). El máximo es la columna presupuesto de
   * siempre. Sin presupuesto definido no se guarda nada; en venta la administración no aplica.
   * @param array<string,mixed> $input
   * @return array{presupuesto_minimo:string,incluye_administracion:string}
   */
  private static function budgetDetail(array $input, string $maximum, string $topic): array
  {
    if ($maximum === '') {
      return ['presupuesto_minimo' => '', 'incluye_administracion' => ''];
    }
    $minimum = self::amount(is_scalar($input['presupuesto_minimo'] ?? null) ? (string) $input['presupuesto_minimo'] : '');
    $minimum = $minimum === '0' ? '' : $minimum;
    if ($minimum !== '' && (int) $minimum > (int) $maximum) {
      throw new \InvalidArgumentException('El presupuesto mínimo no puede ser mayor que el máximo.');
    }
    $fee = is_scalar($input['incluye_administracion'] ?? null) ? trim((string) $input['incluye_administracion']) : '';
    $rent = str_contains($topic, 'Arriendo');
    if ($rent && !in_array($fee, self::ADMIN_FEE, true)) {
      throw new \InvalidArgumentException('Indica si el presupuesto del cliente incluye la administración.');
    }
    return ['presupuesto_minimo' => $minimum, 'incluye_administracion' => $rent ? $fee : ''];
  }

  /** «Entre $1.500.000 y $2.500.000, con administración incluida». Vacío sin presupuesto. @param array<string,mixed> $row */
  public static function budgetLabel(array $row): string
  {
    $maximum = self::money(trim((string) ($row['presupuesto'] ?? '')));
    if ($maximum === '' || $maximum === '0') {
      return '';
    }
    $minimum = self::money(trim((string) ($row['presupuesto_minimo'] ?? '')));
    $fee = ['Si' => ', con administración incluida', 'No' => ', sin administración'][trim((string) ($row['incluye_administracion'] ?? ''))] ?? '';
    return ($minimum !== '' && $minimum !== $maximum ? 'Entre $' . $minimum . ' y $' . $maximum : 'Hasta $' . $maximum) . $fee;
  }

  /**
   * Motivos de una llamada: el glosario de temas hasta antes de "Entrega de inmuebles" (lo de ahí para abajo es de otras
   * áreas) y sin Actualización. El glosario no se modifica porque lo usan otros formularios.
   * @param list<string> $topics
   * @return list<string>
   */
  private static function callTopics(array $topics): array
  {
    $out = [];
    foreach ($topics as $topic) {
      $key = MedioResolver::key($topic);
      if (str_starts_with($key, MedioResolver::key('Entrega'))) {
        break;
      }
      if ($key !== MedioResolver::key('Actualizacion')) {
        $out[] = $topic;
      }
    }
    return $out;
  }

  /** @return array<int,string> */
  private function commercialCargos(): array
  {
    $raw = $this->settings->get('commercial_employee_cargos', null);
    $source = is_array($raw) && $raw !== [] ? $raw : (is_array($this->config['commercial_employee_cargos'] ?? null) ? $this->config['commercial_employee_cargos'] : ['1', '6', '9', '10', '11', '12', '13', '14', '17']);
    return array_values(array_filter(array_map(static fn($id): string => trim((string) $id), $source), static fn(string $id): bool => $id !== ''));
  }

  /**
   * Datos del formulario: llamada a editar, o una nueva con el contacto de una solicitud anterior (sin el medio).
   * @param array<string,mixed> $input
   * @return array<string,mixed>
   */
  public function formData(array $input): array
  {
    $id = (int) ($input['id'] ?? 0);
    if ($id > 0) {
      $this->requireAct('llamadas_editar', 'No tienes permiso para editar llamadas.');
      $call = $this->accessible($id);
      return ['mode' => 'edit', 'call' => $call, 'factores' => [], 'can_repeat' => $this->policy->canAct('llamadas_crear'), 'can_correct' => $this->correctable($call), 'can_correct_merit' => self::taskId($call) === 0, 'can_fix_contact' => $this->canFixTaskContact($call), 'task_id' => self::taskId($call), 'broker' => $this->brokerData($call), 'aviso' => $this->signData($call), 'descarte' => $this->discardFields($call)];
    }
    $this->requireAct('llamadas_crear', 'No tienes permiso para registrar llamadas.');
    $call = ['id_empleado' => $this->me(), 'fecha' => time(), 'indicativo' => '57'];
    $from = (int) ($input['desde_llamada'] ?? 0);
    $deserved = false;
    if ($from > 0) {
      $source = $this->accessible($from);
      foreach (['cliente', 'email', 'celular', 'indicativo', 'celular_wsp', 'usuario_wsp'] as $field) {
        $call[$field] = $source[$field] ?? '';
      }
      $deserved = $this->contactDeservedTask(CommercialCallsRepository::digits((string) ($source['celular'] ?? '')));
    }
    return ['mode' => $from > 0 ? 'repeat' : 'new', 'call' => $call, 'factores' => [], 'can_repeat' => false, 'deserved' => $deserved, 'aviso' => $this->signData(null), 'descarte' => $this->asksDiscard() ? ['tema' => '', 'fila' => null, 'puede' => true] : null];
  }

  /**
   * Si es comisionista y cómo se sabe. Null si no aplica o si a esta persona aún no le sale (BrokerMarks::enabled).
   * @param array<string,mixed> $call
   * @return array{texto:string,detalle:string,puede:bool}|null
   */
  private function brokerData(array $call): ?array
  {
    if (!isset(self::CLIENT_TOPICS[trim((string) ($call['tema_ayuda'] ?? ''))]) || !BrokerMarks::enabled($this->settings, $this->me())) {
      return null;
    }
    $id = (int) $call['_ID'];
    $mark = $this->marks([$id])[$id] ?? null;
    $known = BrokerMarks::describe($call, $mark);
    $detail = '';
    if ($mark !== null && $mark['valor'] === $known['valor']) {
      $who = $this->repository->employeeNames()[trim((string) $mark['id_empleado'])] ?? '';
      $detail = self::dateLabel($mark['fecha']) . ($who !== '' ? ' · ' . $who : '') . (trim((string) $mark['nota']) !== '' ? ' · ' . $mark['nota'] : '');
    }
    return ['texto' => $known['texto'], 'detalle' => $detail, 'puede' => $this->policy->canAct(BrokerMarks::ACTION)];
  }

  /** Si a esta persona ya se le pide por qué la llamada no lleva tarea. */
  public function asksDiscard(): bool
  {
    return CallDiscards::enabled($this->settings, $this->me());
  }

  /**
   * Lo que necesitan los campos del descarte en el formulario. Null si no aplica. Lo validado solo se cambia reabriéndolo.
   * @param array<string,mixed> $call
   * @return array{tema:string,fila:array<string,mixed>|null,puede:bool}|null
   */
  private function discardFields(array $call): ?array
  {
    $topic = trim((string) ($call['tema_ayuda'] ?? ''));
    if (!$this->asksDiscard() || !CallDiscards::applies($topic) || self::taskId($call) > 0) {
      return null;
    }
    $row = (new CallDiscards($this->db))->last([(int) $call['_ID']])[(int) $call['_ID']] ?? null;
    return ['tema' => $topic, 'fila' => $row, 'puede' => $row === null || $row['estado'] !== CallDiscards::VALID];
  }

  /**
   * El descarte de una llamada con su historial.
   * @param array<string,mixed> $input id
   * @return array<string,mixed>
   */
  public function discard(array $input): array
  {
    $call = $this->accessible((int) ($input['id'] ?? 0));
    if (!$this->asksDiscard() || !CallDiscards::applies((string) ($call['tema_ayuda'] ?? ''))) {
      throw new \RuntimeException('No tienes permiso para ver este descarte.');
    }
    $history = (new CallDiscards($this->db))->history((int) $call['_ID']);
    $me = $this->me();
    $row = $history[0] ?? null;
    return [
      'call' => $call, 'fila' => $row, 'historial' => $history, 'nombres' => $this->repository->employeeNames(), 'estado' => CallDiscards::describe($call, $row, time()),
      'editar' => $this->policy->canAct('llamadas_editar') && self::taskId($call) === 0,
      'aprobar' => $this->policy->canAct(CallDiscards::APPROVE) && $row !== null && $row['estado'] === CallDiscards::PENDING && $row['espera'] === 'aprobacion' && !in_array($me, [trim((string) $row['decide']), trim((string) ($call['id_empleado'] ?? ''))], true),
      'corregir' => $row !== null && (int) $row['vence'] > 0 && (int) $row['resuelta'] === 0 && ($this->policy->canAct('llamadas_editar') || $this->policy->canAct(CallDiscards::APPROVE)),
    ];
  }

  /**
   * Aprobar, devolver, marcar la corrección como hecha o reabrir (la llamada vuelve a merecer tarea; no crea otra solicitud).
   * @param array<string,mixed> $input id, operacion y razon
   * @return array{message:string}
   */
  public function discardAct(array $input): array
  {
    $me = $this->requireMe();
    if (!$this->asksDiscard()) {
      throw new \RuntimeException('No tienes permiso para cambiar descartes.');
    }
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim(strip_tags((string) $input[$key])) : '';
    $operation = $text('operacion');
    if ($operation === 'reabrir' || ($operation === 'resolver' && !$this->policy->canAct(CallDiscards::APPROVE))) {
      $this->requireAct('llamadas_editar', 'No tienes permiso para cambiar esta llamada.');
    }
    $discards = new CallDiscards($this->db);
    $discards->prepare();
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $call = $this->accessible((int) ($input['id'] ?? 0), true);
      if ($operation === 'reabrir') {
        $this->assertTaskPossible($call);
        if (trim((string) ($call['merece_ticket'] ?? '')) !== 'No') {
          throw new \InvalidArgumentException('Esta llamada ya merece tarea.');
        }
        if (mb_strlen($text('razon'), 'UTF-8') < 10) {
          throw new \InvalidArgumentException('Escribe por qué se reabre.');
        }
        $discards->reopen((int) $call['_ID'], mb_substr($text('razon'), 0, 400, 'UTF-8'), $me, time());
        $data = ['merece_ticket' => 'Si', 'cct_modified' => date('Y-m-d H:i:s')];
        if (trim((string) ($call['id_cliente'] ?? '')) === '') {
          $data['id_cliente'] = (string) $this->ensureClient((int) $call['_ID'], $call, $me);
        }
        $this->repository->update((int) $call['_ID'], $data);
        $message = 'Reabierta: ya puedes crear su tarea.';
      } else {
        $message = $discards->act($call, $operation, $text('razon'), $me, $this->policy, time());
      }
      $pdo->commit();
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
    return ['message' => $message];
  }

  /**
   * Guarda por qué no lleva tarea; si es un duplicado de una solicitud con tarea abierta, la llamada queda ligada a esa tarea.
   * @param array<string,mixed> $call Como queda la llamada, con su _ID.
   * @param array<string,mixed> $input
   * @return array{estado:string,falta:string,tarea:int}
   */
  private function saveDiscard(CallDiscards $discards, array $call, array $input, string $me): array
  {
    $result = $discards->save($call, $input, $me, time());
    if ($result['tarea'] > 0) {
      $id = (int) $call['_ID'];
      $this->repository->update($id, ['merece_ticket' => 'Si', 'id_ticket' => (string) $result['tarea'], 'id_cliente' => (string) $this->ensureClient($id, $call, $me)]);
      $discards->reopen($id, 'Es la misma solicitud de la tarea #' . $result['tarea'] . '.', $me, time());
      $this->noteReturn($result['tarea'], $id, $call);
    }
    return $result;
  }

  /** Si a esta persona ya se le pregunta qué aviso vio el cliente. */
  public function asksSign(): bool
  {
    return CallSigns::enabled($this->settings, $this->me());
  }

  /**
   * Lo que necesita la pregunta «¿Qué aviso vio?». Null si a esta persona aún no se le pregunta (CallSigns::enabled).
   * @param array<string,mixed>|null $call null en una llamada nueva
   * @return array{medios:list<string>,avisos:list<array{codigo:string,texto:string,detalle:string}>,actual:array{estado:string,codigo:string,texto:string},motivo:string}|null
   */
  private function signData(?array $call): ?array
  {
    if (!CallSigns::enabled($this->settings, $this->me())) {
      return null;
    }
    $signs = new CallSigns($this->db, $this->settings);
    $mark = $call === null ? null : ($signs->last([(int) $call['_ID']])[(int) $call['_ID']] ?? null);
    return ['medios' => array_map('strval', array_keys($signs->medios())), 'avisos' => (new \SCM\Commercial\Signs\SignPeriods($this->db))->standing(), 'actual' => CallSigns::describe($mark), 'motivo' => $mark !== null && $mark['estado'] === CallSigns::PENDING ? (string) $mark['motivo'] : ''];
  }

  /**
   * Si el aviso de ese inmueble estaba puesto el día de la llamada.
   * @param array<string,mixed> $input codigo, fecha y hora, o el id de la llamada
   * @return array{texto:string,seguro:bool}
   */
  public function sign(array $input): array
  {
    if (!CallSigns::enabled($this->settings, $this->me()) || (!$this->policy->canAct('llamadas_crear') && !$this->policy->canAct('llamadas_editar'))) {
      throw new \RuntimeException('No tienes permiso para consultar avisos.');
    }
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';
    $time = (int) $text('id') > 0 ? (int) ($this->accessible((int) $text('id'))['fecha'] ?? 0) : self::callTimestamp($text('fecha'), $text('hora'));
    $read = (new CallSigns($this->db, $this->settings))->read($text('codigo'), $time ?: time());
    return ['texto' => $read['texto'], 'seguro' => $read['seguro']];
  }

  /**
   * De dónde salió cada «comisionista»; vacío si no se puede leer: el listado sigue igual.
   * @param list<int> $ids
   * @return array<int,array<string,mixed>>
   */
  private function marks(array $ids): array
  {
    try {
      return (new BrokerMarks($this->db))->last($ids);
    } catch (\Throwable $exception) {
      error_log('[llamadas:comisionistas] ' . $exception->getMessage());
      return [];
    }
  }

  /**
   * Al editar, el medio se corrige si la llamada no tiene tarea o si solo está ligada a una (mismo interés): esa tarea no
   * heredó su medio. Si merece o no tarea solo se corrige sin tarea. Con la tarea que creó, los dos quedan fijos.
   * @param array<string,mixed> $call
   */
  private function correctable(array $call): bool
  {
    $task = self::taskId($call);
    return $task === 0 || self::linkedTo($task, (int) ($call['_ID'] ?? 0), $this->repository->taskOrigins([(string) $task]));
  }

  /**
   * Nombre, correo, celular y país del cliente: sin tarea los corrige quien edita llamadas; con tarea, como también corrigen
   * la tarea, hace falta además Editar datos de la tarea.
   * @param array<string,mixed> $call
   */
  private function canFixTaskContact(array $call): bool
  {
    return self::taskId($call) === 0 || $this->policy->canAct('tarea_editar_datos');
  }

  /** Si el contacto ya mereció tarea: alguna llamada suya la mereció o ya tiene una tarea. */
  private function contactDeservedTask(string $digits): bool
  {
    if (strlen($digits) < 7) {
      return false;
    }
    foreach ($this->repository->contactCalls($digits) as $call) {
      if (trim((string) ($call['merece_ticket'] ?? '')) === 'Si' || self::taskId($call) > 0) {
        return true;
      }
    }
    return $this->repository->contactTasks($digits) !== [];
  }

  /**
   * Registra una llamada o corrige sus datos personales. Lo demás (medio, fecha, motivo, inmueble, asignación) es de la
   * solicitud y al editar nunca se lee de la petición: si cambia, es una solicitud nueva.
   * @param array<string,mixed> $input
   * @return array{id:int,next:string,message:string}
   */
  public function save(array $input): array
  {
    $id = (int) ($input['id'] ?? 0);
    $this->requireAct($id > 0 ? 'llamadas_editar' : 'llamadas_crear', 'No tienes permiso para guardar esta llamada.');
    $me = $this->requireMe();
    $pdo = $this->db->pdo();
    $nowDeserves = false;
    $synced = [];
    $brokers = new BrokerMarks($this->db);
    try {
      $brokers->prepare();
    } catch (\Throwable $exception) {
      // Sin la tabla la llamada se guarda igual; solo falta la constancia de cómo se supo.
      error_log('[llamadas:comisionistas] ' . $exception->getMessage());
      $brokers = null;
    }
    // Qué aviso vio, si a esta persona ya se le pregunta.
    $signs = CallSigns::enabled($this->settings, $me) ? new CallSigns($this->db, $this->settings) : null;
    $signs?->prepare();
    $discards = $this->preparedDiscards();
    $asksDiscard = $discards !== null && $this->asksDiscard();
    $discard = null;
    $pdo->beginTransaction();
    try {
      $current = null;
      if ($id > 0) {
        $current = $this->accessible($id, true);
      }
      $data = $this->validated($input, $current);
      $now = date('Y-m-d H:i:s');
      $data['cct_modified'] = $now;
      if ($current === null) {
        $digits = CommercialCallsRepository::digits((string) $data['celular']);
        if ($this->repository->recentDuplicate($digits, (string) $data['tema_ayuda'], (string) $data['medio'], date('Y-m-d H:i:s', time() - self::DUPLICATE_SECONDS))) {
          throw new \InvalidArgumentException('Esta llamada ya se registró hace un momento. Revisa el listado antes de volver a guardarla.');
        }
        $data += ['cct_status' => 'publish', 'cct_author_id' => $me, 'cct_created' => $now, 'sucursal' => $this->branchOf($me)];
        $id = $this->repository->insert($data);
        $brokers?->registered($id, (string) ($data['comisionista'] ?? ''), is_scalar($input['comisionista_leido'] ?? null) ? (string) $input['comisionista_leido'] : '', $me, time());
        $signs?->save($id, $data, $input, $me, time(), true);
        if ($data['merece_ticket'] === 'Si' && isset(self::CLIENT_TOPICS[(string) $data['tema_ayuda']])) {
          $clientId = $this->ensureClient($id, $data, $me);
          $this->repository->update($id, ['id_cliente' => (string) $clientId]);
        }
        $linked = self::taskId($data);
        if ($linked > 0) {
          $this->noteReturn($linked, $id, $data);
        }
        if ($asksDiscard && $linked === 0 && $data['merece_ticket'] === 'No' && CallDiscards::applies((string) $data['tema_ayuda'])) {
          $discard = $this->saveDiscard($discards, ['_ID' => $id] + $data, $input, $me);
        }
      } else {
        // Pasar a que sí merece tarea abre su tarea al guardar.
        $nowDeserves = ($data['merece_ticket'] ?? '') === 'Si' && trim((string) ($current['merece_ticket'] ?? '')) !== 'Si';
        $topic = trim((string) ($current['tema_ayuda'] ?? ''));
        if ($nowDeserves && isset(self::CLIENT_TOPICS[$topic]) && trim((string) ($current['id_cliente'] ?? '')) === '') {
          $data['id_cliente'] = (string) $this->ensureClient($id, $data + ['tema_ayuda' => $topic], $me);
        }
        if ($brokers !== null && BrokerMarks::canCorrect($this->policy, $this->settings, $me) && ($broker = $brokers->correct($current, $input, $me, time())) !== null) {
          $data['comisionista'] = $broker;
        }
        $this->repository->update($id, $data);
        $signs?->save($id, $data + $current, $input, $me, time(), false);
        if ($nowDeserves) {
          $discards?->reopen($id, 'Se marcó que sí merece tarea.', $me, time());
        } elseif ($asksDiscard && self::taskId($current) === 0 && trim((string) (($data + $current)['merece_ticket'] ?? '')) === 'No' && CallDiscards::applies($topic)
          // Una llamada de antes no se obliga: solo si se elige el motivo o si acaba de pasar a que no merece.
          && (trim((string) ($current['merece_ticket'] ?? '')) !== 'No' || (is_scalar($input['descarte_causa'] ?? null) && trim((string) $input['descarte_causa']) !== ''))) {
          $discard = $this->saveDiscard($discards, $data + $current, $input, $me);
        }
        // Los datos del cliente corregidos pasan a su tarea (con nota interna) y a su ficha de cliente.
        $synced = (new ContactSync($this->db))->propagate('call', $id, self::taskId($current), ContactSync::fromCall($current), ContactSync::fromCall($data + $current), $me);
      }
      $pdo->commit();
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
    $linked = $current === null ? self::taskId($data) : 0;
    $next = $linked === 0 && ($current === null ? ($data['merece_ticket'] ?? '') === 'Si' : $nowDeserves) && $this->policy->canAct('llamadas_tarea') ? 'task' : 'list';
    $message = $current === null
      ? ($linked > 0 ? 'Llamada registrada en la tarea #' . $linked . ' (mismo interés): no se creó otra tarea.' : 'Llamada registrada.')
      : 'Llamada actualizada.' . ($synced !== [] ? ' También se corrigió ' . implode(', ', $synced) . '.' : '');
    if ($discard !== null) {
      $message .= $discard['tarea'] > 0 ? ' Es la misma solicitud de la tarea #' . $discard['tarea'] . ' y quedó con ella.'
        : ($discard['falta'] !== '' ? ' El descarte queda pendiente. ' . $discard['falta'] : ($discard['estado'] === CallDiscards::VALID ? ' Descarte validado.' : ' La solicitud sigue pendiente: mira en «Ver descarte» quién sigue y para cuándo.'));
    }
    return ['id' => $id, 'next' => $next, 'message' => $message];
  }

  /** Los descartes con su tabla lista; null si no se pudo: la llamada se guarda igual. */
  private function preparedDiscards(): ?CallDiscards
  {
    $discards = new CallDiscards($this->db);
    try {
      $discards->prepare();
    } catch (\Throwable $exception) {
      // A quien ya se le pide la causa no se le guarda un descarte sin ella.
      if ($this->asksDiscard()) {
        throw $exception;
      }
      error_log('[llamadas:descartes] ' . $exception->getMessage());
      return null;
    }
    return $discards;
  }

  /**
   * El cliente volvió por otro medio con el mismo interés de su tarea abierta: la tarea recibe una nota interna con el medio
   * y la hora, y marca su actividad (las dos fechas), porque hay que volver a atenderlo.
   * @param array<string,mixed> $call
   */
  private function noteReturn(int $taskId, int $callId, array $call): void
  {
    $when = self::dateLabel($call['fecha'] ?? 0) . (self::timeLabel($call['fecha'] ?? 0) !== '' ? ' a las ' . self::timeLabel($call['fecha'] ?? 0) : '');
    $this->repository->touchTask($taskId);
    try {
      (new CommercialTicketsRepository($this->db))->addInternalNote($taskId, 'El cliente volvió a contactarse por ' . trim((string) ($call['medio'] ?? '')) . ' el ' . $when . ' con el mismo interés (llamada #' . $callId . ').');
    } catch (\Throwable $exception) {
      // La llamada queda ligada igual; sin la nota solo falta la constancia en el historial de la tarea.
      error_log('[llamadas:mismo-interes] ' . $exception->getMessage());
    }
  }

  /** @param array<string,mixed> $call */
  private function noteDeleted(int $taskId, int $callId, array $call): void
  {
    try {
      (new CommercialTicketsRepository($this->db))->addInternalNote($taskId, 'Se borró la llamada #' . $callId . ' que estaba ligada a esta tarea (' . trim((string) ($call['medio'] ?? '')) . ', ' . self::dateLabel($call['fecha'] ?? 0) . '), registrada por error.');
    } catch (\Throwable $exception) {
      error_log('[llamadas:borrada-nota] ' . $exception->getMessage());
    }
  }

  /**
   * Borra una llamada registrada por error. Solo sin tarea (la tarea ya la heredó) o si su tarea ya se eliminó, y con su permiso; queda en el registro
   * de errores del servidor con todos sus datos, por si hay que recuperarla.
   * @param array<string,mixed> $input
   * @return array{message:string,history:int}
   */
  public function delete(array $input): array
  {
    $this->requireAct('llamadas_eliminar', 'No tienes permiso para borrar llamadas.');
    $me = $this->requireMe();
    $id = (int) ($input['id'] ?? 0);
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $call = $this->accessible($id, true);
      $task = self::taskId($call);
      // Una llamada ligada por mismo interés no creó la tarea: se puede borrar sin tocarla.
      if ($task > 0 && $this->repository->taskStatuses([(string) $task]) !== [] && !self::linkedTo($task, $id, $this->repository->taskOrigins([(string) $task]))) {
        throw new \InvalidArgumentException('Esta llamada ya tiene la tarea #' . $task . ': no se puede borrar.');
      }
      $this->repository->delete($id);
      $pdo->commit();
      // La tarea conserva que esa llamada estuvo ligada a ella.
      if ($task > 0 && $this->repository->task($task) !== null) {
        $this->noteDeleted($task, $id, $call);
      }
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
    error_log('[llamadas:borrada] por ' . $me . ' · ' . json_encode($call, JSON_UNESCAPED_UNICODE));
    // Si el contacto tiene otras solicitudes, su historial sigue abierto con ellas.
    $history = 0;
    $digits = CommercialCallsRepository::digits((string) ($call['celular'] ?? ''));
    if (strlen($digits) >= 7) {
      foreach ($this->repository->contactCalls($digits) as $other) {
        if ($this->canAccess($other, $me, $this->seesTeam())) {
          $history = (int) $other['_ID'];
          break;
        }
      }
    }
    return ['message' => 'Llamada #' . $id . ' borrada.', 'history' => $history];
  }

  /**
   * @param array<string,mixed> $input
   * @param array<string,mixed>|null $current
   * @return array<string,mixed>
   */
  private function validated(array $input, ?array $current): array
  {
    // Con tarea, los datos del cliente también corrigen la tarea: solo quien puede editar los datos de la tarea.
    if ($current !== null && !$this->canFixTaskContact($current)) {
      foreach (['cliente', 'email', 'celular', 'indicativo'] as $field) {
        $input[$field] = (string) ($current[$field] ?? '');
      }
    }
    $options = $this->options();
    $text = static function (string $key, int $max = 190) use ($input): string {
      return is_scalar($input[$key] ?? null) ? mb_substr(trim(strip_tags((string) $input[$key])), 0, $max) : '';
    };
    $choice = static function (string $key, array $allowed, string $label, bool $required = true) use ($text, $current): string {
      $value = $text($key);
      if ($value === '') {
        if ($required) {
          throw new \InvalidArgumentException('Selecciona ' . $label . '.');
        }
        return '';
      }
      // Un valor ya guardado sigue siendo válido aunque haya salido del glosario.
      if ($allowed !== [] && !in_array($value, $allowed, true) && $value !== trim((string) ($current[$key] ?? ''))) {
        throw new \InvalidArgumentException('El valor de ' . $label . ' no es válido.');
      }
      return $value;
    };
    $yesNo = static fn(string $key, string $label): string => $choice($key, ['Si', 'No'], $label);
    // Una llamada antigua sin correo o sin país se puede corregir sin exigirlos.
    $needed = static fn(string $key): bool => $current === null || trim((string) ($current[$key] ?? '')) !== '';

    $cliente = $text('cliente');
    if ($cliente === '') {
      throw new \InvalidArgumentException('Escribe el nombre del contacto.');
    }
    $email = $text('email');
    if ($email === '' ? $needed('email') : filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
      throw new \InvalidArgumentException('Escribe un correo válido.');
    }
    $celular = CommercialCallsRepository::digits($text('celular'));
    if (strlen($celular) < 7 || strlen($celular) > 15) {
      throw new \InvalidArgumentException('Escribe el celular sin indicativo (solo números).');
    }
    $contact = [
      'cliente' => $cliente,
      'email' => $email,
      'celular' => $celular,
      'indicativo' => $choice('indicativo', array_column($options['paises'], 'value'), 'el país', $needed('indicativo')),
      'celular_wsp' => CommercialCallsRepository::digits($text('celular_wsp')),
      'usuario_wsp' => $text('usuario_wsp'),
    ];
    if ($current !== null) {
      $contact += $this->originFields($input, $current, $options);
      // Sin tarea se corrige si merece o no tarea; si viene vacío (llamada antigua sin definir) no cambia.
      if (self::taskId($current) === 0 && $text('merece_ticket') !== '') {
        $contact['merece_ticket'] = $yesNo('merece_ticket', 'si merece tarea');
      }
      return $contact;
    }

    // El contacto ya tiene una tarea abierta y es lo mismo que ya pidió (p. ej. también lo encontró en otro portal): la
    // llamada queda con su medio y su hora, ligada a esa tarea, sin crear otra. La solicitud se copia de la tarea.
    $same = $this->sameRequestTask($input, $celular);
    if ($same !== null) {
      $taskValue = static fn(string $key): string => trim((string) ($same[$key] ?? ''));
      $note = is_scalar($input['descripcion'] ?? null) ? trim(strip_tags((string) $input['descripcion'])) : '';
      return $contact + [
        'tema_ayuda' => $taskValue('tema_ayuda'), 'comisionista' => '', 'cliente_inmediato' => '', 'mes_inmueble' => '',
        'tipo_inmueble' => $taskValue('tipo_inmueble'), 'destinacion' => $taskValue('destinacion'), 'uso' => $taskValue('uso'),
        'id_inmueble' => (int) $taskValue('id_inmueble') > 0 ? $taskValue('id_inmueble') : '', 'barrio' => $taskValue('barrio'), 'barrios_pedidos' => $taskValue('barrios_pedidos'),
        'presupuesto' => $taskValue('presupuesto'), 'tiene_presupuesto' => $taskValue('tiene_presupuesto'), 'busca_como_anuncio' => $taskValue('busca_como_anuncio'), 'presupuesto_minimo' => $taskValue('presupuesto_minimo'), 'incluye_administracion' => $taskValue('incluye_administracion'), 'precio' => '', 'factores_importantes' => $taskValue('factores'), 'proposito' => $taskValue('proposito'),
        'descripcion' => $note !== '' ? $note : 'Mismo interés de la tarea #' . (int) $same['_ID'] . '.',
        'merece_ticket' => 'Si', 'id_empleado' => $taskValue('id_empleado'), 'id_ticket' => (string) (int) $same['_ID'],
      ] + $this->originFields($input, null, $options);
    }

    $topic = $choice('tema_ayuda', $options['temas'], 'el motivo');
    $offer = isset(self::CLIENT_TOPICS[$topic]);
    // Tipo de cliente (comisionista, inmediato) solo aplica a arriendo y venta.
    $immediate = $offer ? $choice('cliente_inmediato', ['Si', 'No', self::UNCONFIRMED], 'si el cliente es inmediato') : '';
    // Arriendo y venta: siempre se responde si pregunta por un inmueble con código; con Sí, el código.
    $code = (int) $text('id_inmueble');
    if ($offer && $yesNo('tiene_codigo', 'si pregunta por un inmueble con código') === 'Si' && $code <= 0) {
      throw new \InvalidArgumentException('Escribe el código del inmueble por el que pregunta.');
    }
    $employee = $this->repository->employee($text('id_empleado'));
    if ($employee === null || ($employee['activo'] ?? '') !== 'Si') {
      throw new \InvalidArgumentException('Selecciona un funcionario activo para asignar la llamada.');
    }
    // En captación la llamada solo lleva tipo, destinación y barrio: sin uso, factores ni precio.
    $listing = in_array($topic, self::LISTING_TOPICS, true);
    $description = is_scalar($input['descripcion'] ?? null) ? trim(strip_tags((string) $input['descripcion'])) : '';
    $offered = $listing ? $choice('oferta', array_keys(self::CLIENT_TOPICS), 'para qué ofrece el inmueble') : '';
    if ($listing) {
      $description = self::offerNote($offered, $description);
    }
    // Uso y factores solo describen a quien busca en arriendo o venta (ni captación ni avalúo).
    $factors = $offer ? $this->factorsFrom($input, 'factores_importantes') : [];
    [$budget, $description] = self::budget($input, $description, $offer);
    // Arriendo, venta y captación: tipo, destinación y barrio son obligatorios (con código vienen del inmueble).
    $detailed = $offer || $listing;
    $ownBarrio = $offer ? $this->propertyNeighborhood((string) $code) : '';
    $barrio = $ownBarrio !== '' ? $ownBarrio : $this->neighborhood('', $text('barrio'));
    if ($detailed && $barrio === '') {
      throw new \InvalidArgumentException(self::NEIGHBORHOOD_NEEDED);
    }
    $adMatch = $offer ? self::adMatch($input, $ownBarrio !== '') : '';
    return $contact + [
      'tema_ayuda' => $topic,
      'comisionista' => $offer ? $choice('comisionista', ['Si', 'No', self::UNCONFIRMED], 'si es comisionista') : '',
      'cliente_inmediato' => $immediate,
      'mes_inmueble' => $immediate === 'No' ? $choice('mes_inmueble', $options['meses'], 'el mes en que necesita el inmueble') : '',
      'proposito' => $offer ? $this->purpose($input) : '',
      'modalidad_oferta' => $offered,
      'tipo_inmueble' => $choice('tipo_inmueble', $options['tipos'], 'el tipo de inmueble', $detailed),
      'destinacion' => $choice('destinacion', $options['destinaciones'], 'la destinación', $detailed),
      'uso' => $offer ? $this->listed('uso', $input, 'uso') : '',
      'id_inmueble' => $offer && $code > 0 ? (string) $code : '',
      'barrio' => $barrio,
      'barrios_pedidos' => $offer ? self::requestedNeighborhoods($input, $barrio, $ownBarrio !== '' && $adMatch !== 'Si', $options['barrios']) : '',
      'busca_como_anuncio' => $adMatch,
      'presupuesto' => $budget,
      'tiene_presupuesto' => self::budgetAnswer($budget, $offer),
    ] + self::budgetDetail($input, $budget, $topic) + [
      'precio' => '',
      'factores_importantes' => implode(', ', $factors),
      'descripcion' => $description,
      'merece_ticket' => $yesNo('merece_ticket', 'si merece tarea'),
      'id_empleado' => trim((string) $employee['id_empleado']),
    ] + $this->originFields($input, null, $options);
  }

  /**
   * Captación: para qué ofrece el inmueble (arriendo, venta o ambos). Va en su columna (modalidad_oferta, bin/add-call-fields.php)
   * y también al inicio de la descripción si no lo dice ya (commercial-calls.js arma la misma frase).
   */
  /** Lo que la llamada anotó en su descripción ("Ofrece su inmueble para arrendar…"), para traerlo a la tarea. */
  public static function offerFrom(string $description): string
  {
    foreach (['Arriendo o venta' => 'arrendar o vender', 'Arriendo' => 'arrendar', 'Venta' => 'vender'] as $offer => $verb) {
      if (preg_match('/Ofrece su inmueble para ' . $verb . '\b/u', $description) === 1) {
        return $offer;
      }
    }
    return '';
  }

  public static function offerNote(string $offer, string $description): string
  {
    $verb = ['Arriendo' => 'arrendar', 'Venta' => 'vender', 'Arriendo o venta' => 'arrendar o vender'][$offer] ?? '';
    if ($verb === '') {
      return $description;
    }
    // Si ya dice para qué lo ofrece (p. ej. la descripción de la llamada en la tarea), se corrige a lo elegido.
    $pattern = '/^Ofrece su inmueble para (arrendar o vender|arrendar|vender)(?=[:.])/u';
    if (preg_match($pattern, $description) === 1) {
      return (string) preg_replace($pattern, 'Ofrece su inmueble para ' . $verb, $description);
    }
    return trim('Ofrece su inmueble para ' . $verb . '. ' . $description);
  }

  /**
   * Medio, fecha y aliado. Al editar, el medio se corrige solo si la llamada no tiene tarea (o si una antigua lo dejó vacío);
   * la fecha nunca cambia. Si deja de ser Club PPH se le quita el aliado; si pasa a serlo, pide la tarjeta.
   * @param array<string,mixed> $input
   * @param array<string,mixed>|null $current
   * @param array<string,mixed> $options
   * @return array<string,mixed>
   */
  private function originFields(array $input, ?array $current, array $options): array
  {
    $out = [];
    $saved = trim((string) ($current['medio'] ?? ''));
    if ($current === null || $saved === '' || $this->correctable($current)) {
      $medio = $this->medios->canonical(is_scalar($input['medio'] ?? null) ? trim((string) $input['medio']) : '');
      if ($medio === '' || ($current !== null && $medio === $saved)) {
        if ($current === null) {
          throw new \InvalidArgumentException('Selecciona el medio por el que llegó el contacto.');
        }
      } elseif (!in_array($medio, $options['medios'], true)) {
        throw new \InvalidArgumentException('El medio seleccionado no está activo.');
      } else {
        if ($current !== null && $saved === $this->pphMedio()) {
          $out += ['id_pph' => '', 'tarjeta_pph' => '', 'nombre_pph' => ''];
          $current['id_pph'] = '';
        }
        $out['medio'] = $saved = $medio;
      }
    }
    if ($current === null) {
      $out['fecha'] = self::callTimestamp(is_scalar($input['fecha'] ?? null) ? (string) $input['fecha'] : '', is_scalar($input['hora'] ?? null) ? (string) $input['hora'] : '');
    }
    $hasPartner = !in_array(trim((string) ($current['id_pph'] ?? '')), ['', '0'], true);
    $card = is_scalar($input['tarjeta_pph'] ?? null) ? trim((string) $input['tarjeta_pph']) : '';
    // Una llamada antigua de Club PPH sin aliado se puede completar, pero no impide corregir los datos personales.
    if ($saved === $this->pphMedio() && !$hasPartner && ($current === null || isset($out['medio']) || $card !== '')) {
      $partner = $this->resolveCard($card);
      $out += ['id_pph' => $partner['id'], 'tarjeta_pph' => $partner['tarjeta'], 'nombre_pph' => $partner['nombre']];
    }
    return $out;
  }

  /**
   * Aliado activo del Club PPH con esa tarjeta.
   * @return array{id:string,nombre:string,tarjeta:string}
   */
  public function resolveCard(string $card): array
  {
    $card = trim($card);
    if ($card === '') {
      throw new \InvalidArgumentException('Escribe la tarjeta del aliado del Club PPH.');
    }
    $matches = $this->repository->cardMatches($card);
    if ($matches === []) {
      throw new \InvalidArgumentException('No encontramos un aliado del Club PPH con esa tarjeta.');
    }
    if (count($matches) > 1) {
      throw new \InvalidArgumentException('Esa tarjeta está asignada a varios aliados. Pide a administración que la corrija antes de registrar la llamada.');
    }
    if (trim((string) ($matches[0]['activo'] ?? '')) !== 'Si') {
      throw new \InvalidArgumentException('El aliado de esa tarjeta está inactivo en el Club PPH.');
    }
    return ['id' => (string) $matches[0]['_ID'], 'nombre' => trim((string) ($matches[0]['nombre'] ?? '')), 'tarjeta' => trim((string) ($matches[0]['tarjeta_bienvenida'] ?? ''))];
  }

  /**
   * Llenado inteligente de Registrar llamada: lo dictado, lo pegado o las capturas del chat (capturas[] de $_FILES, en
   * memoria, nunca se guardan) se vuelven campos del formulario (CommercialCallsSmartFill).
   * @param array<string,mixed> $files
   * @return array<string,mixed>
   */
  public function smartFill(string $text, \SCM\Commercial\MiniMaxChat|\Closure|null $chat = null, array $files = []): array
  {
    if (!$this->policy->canAct('llamadas_crear')) {
      throw new \RuntimeException('No tienes permiso para registrar llamadas.');
    }
    $text = trim(mb_substr($text, 0, 4000));
    $images = CommercialCallsSmartFill::images($files);
    if ($images === [] && mb_strlen($text) < 15) {
      throw new \InvalidArgumentException('Dicta o escribe un poco más de lo que dijo el cliente, o pega una captura del chat.');
    }
    // Los datos de los funcionarios van solo para descartarlos aquí: nunca se envían a la IA.
    return (new CommercialCallsSmartFill($chat ?? \SCM\Commercial\MiniMaxChat::fromConfig($this->config)))->fill($text, $this->options() + ['staff' => $this->repository->staffContacts()], $images);
  }

  /**
   * Datos de un inmueble por su código para llenar la solicitud: tipo, destinación y uso (solo si están en sus listas,
   * porque al guardar se validan contra el glosario). El presupuesto no: es del cliente, no el precio del inmueble.
   * @return array{codigo:string,campos:array<string,string>,resumen:string}
   */
  public function property(string $code, string $topic): array
  {
    if (!$this->policy->canAct('llamadas_crear') && !$this->policy->canAct('llamadas_tarea')) {
      throw new \RuntimeException('No tienes permiso para consultar inmuebles.');
    }
    $code = (string) (int) trim($code);
    $row = $this->findProperty($code);
    if (!is_array($row)) {
      throw new \InvalidArgumentException('No encontramos el inmueble ' . $code . '. Revisa el código o llena los datos a mano.');
    }
    $v = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
    $options = $this->options();
    $match = static function (string $value, array $allowed): string {
      foreach ($allowed as $option) {
        if (MedioResolver::key((string) $option) === MedioResolver::key($value)) {
          return (string) $option;
        }
      }
      return '';
    };
    $fields = [
      'tipo_inmueble' => $match($v('tipo_inmueble'), $options['tipos']),
      'destinacion' => $match($v('destinacion'), $options['destinaciones']),
      'uso' => $match($v('uso'), $options['usos']),
      'barrio' => $v('barrio'),
    ];
    // El presupuesto es del cliente: no se copia del precio del inmueble.
    $place = implode(', ', array_filter([$v('barrio'), $v('ciudad')]));
    $summary = trim(($fields['tipo_inmueble'] ?: ($v('tipo_inmueble') ?: 'Inmueble')) . ' ' . $code . ($place !== '' ? ' · ' . $place : '') . ($v('estado') !== '' ? ' · ' . $v('estado') : ''));
    return ['codigo' => $code, 'campos' => array_filter($fields, static fn(string $value): bool => $value !== ''), 'resumen' => $summary];
  }

  /**
   * Datos para el formulario de la tarea.
   * @return array<string,mixed>
   */
  public function taskData(int $id, string $barrio = '', string $requested = ''): array
  {
    $this->requireAct('llamadas_tarea', 'No tienes permiso para crear tareas desde llamadas.');
    $call = $this->accessible($id);
    $this->assertTaskPossible($call);
    // El barrio: el del inmueble si la llamada tiene código; si no, el de la llamada o el que se escogió al registrarla.
    $call['barrio'] = $this->neighborhood(trim((string) ($call['id_inmueble'] ?? '')), trim((string) ($call['barrio'] ?? '')) ?: $barrio);
    // Los otros barrios que le sirven: los de la llamada o los que se marcaron al registrarla (si aún falta la columna).
    $fromProperty = $this->propertyNeighborhood((string) ($call['id_inmueble'] ?? '')) !== '' && trim((string) ($call['busca_como_anuncio'] ?? '')) !== 'Si';
    $others = self::otherNeighborhoods(trim((string) ($call['barrios_pedidos'] ?? '')) ?: $requested, (string) $call['barrio'], $fromProperty);
    return ['call' => $call, 'otros_barrios' => $others, 'factores' => self::factors($call['factores_importantes'] ?? ''), 'responsable' => $this->repository->employeeNames()[trim((string) ($call['id_empleado'] ?? ''))] ?? '', 'barrios' => $this->options()['barrios']];
  }

  /** @return array<string,mixed>|null El inmueble más reciente con ese código. */
  private function findProperty(string $code): ?array
  {
    $code = (string) (int) trim($code);
    return $code === '0' ? null : $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE CAST(`codigo` AS CHAR) = ? ORDER BY `_ID` DESC LIMIT 1', [$code]);
  }

  /** Barrio de la solicitud: si hay inmueble con barrio manda el suyo; si no, el escogido (texto corto). */
  private function neighborhood(string $code, string $chosen): string
  {
    $own = $this->propertyNeighborhood($code);
    return $own !== '' ? $own : mb_substr(trim(strip_tags($chosen)), 0, 120);
  }

  /** El barrio del inmueble con ese código; vacío sin código o si el inmueble no lo tiene. */
  private function propertyNeighborhood(string $code): string
  {
    $property = (int) trim($code) > 0 ? $this->findProperty($code) : null;
    return is_array($property) ? trim((string) ($property['barrio'] ?? '')) : '';
  }

  /**
   * Crea la tarea de una llamada. El medio, el aliado y el responsable salen de la llamada guardada, nunca de la petición.
   * @param array<string,mixed> $input
   * @return array{id:int,open:bool,message:string}
   */
  public function createTask(array $input): array
  {
    $this->requireAct('llamadas_tarea', 'No tienes permiso para crear tareas desde llamadas.');
    $me = $this->requireMe();
    $id = (int) ($input['id'] ?? 0);
    $discards = $this->preparedDiscards();
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $call = $this->accessible($id, true);
      $this->assertTaskPossible($call);
      // Responsable: el elegido en Asignar a (por defecto el de la llamada); si cambia, la llamada queda con él.
      $chosen = is_scalar($input['id_empleado'] ?? null) && trim((string) $input['id_empleado']) !== '' ? trim((string) $input['id_empleado']) : trim((string) ($call['id_empleado'] ?? ''));
      $employee = $this->repository->employee($chosen);
      if ($employee === null || ($employee['activo'] ?? '') !== 'Si') {
        throw new \InvalidArgumentException('Elige en Asignar a un funcionario activo para la tarea.');
      }
      $assignee = trim((string) $employee['id_empleado']);
      if ($assignee !== trim((string) ($call['id_empleado'] ?? ''))) {
        $this->repository->update($id, ['id_empleado' => $assignee]);
        $call['id_empleado'] = $assignee;
      }
      // Una llamada sin marcar (o marcada que no) a la que se le crea tarea queda como que sí la merecía y, si es de
      // arriendo o venta, registra al cliente como al guardarla (ensureClient no lo duplica: lo busca por celular).
      if (trim((string) ($call['merece_ticket'] ?? '')) !== 'Si') {
        $this->repository->update($id, ['merece_ticket' => 'Si']);
        $discards?->reopen($id, 'Se le creó su tarea.', $me, time());
        $call['merece_ticket'] = 'Si';
        $topic = is_scalar($input['tema_ayuda'] ?? null) ? trim((string) $input['tema_ayuda']) : trim((string) ($call['tema_ayuda'] ?? ''));
        if (isset(self::CLIENT_TOPICS[$topic]) && trim((string) ($call['id_cliente'] ?? '')) === '') {
          $clientId = $this->ensureClient($id, ['celular' => (string) ($call['celular'] ?? ''), 'cliente' => (string) ($call['cliente'] ?? ''), 'email' => (string) ($call['email'] ?? ''), 'indicativo' => (string) ($call['indicativo'] ?? ''), 'tema_ayuda' => $topic], $me);
          $this->repository->update($id, ['id_cliente' => (string) $clientId]);
        }
      }
      $task = $this->taskRow($call, $input, $employee, $me);
      $taskId = $this->repository->insertTask($task);
      $this->repository->update($id, ['id_ticket' => (string) $taskId, 'cct_modified' => $task['cct_modified']]);
      if ((int) ($task['id_inmueble'] ?? 0) > 0) {
        $this->repository->insertPropertyHistory([
          'cct_status' => 'publish', 'cct_author_id' => $me, 'cct_created' => $task['cct_created'], 'cct_modified' => $task['cct_modified'],
          'reporte_realizado_por_his' => $task['id_empleado'], 'fecha_his' => $task['fecha'], 'id_del_inmueble_his' => $task['id_inmueble'],
          'observacion_his' => $task['asunto'], 'id_inmueble' => $task['id_inmueble'], 'funcionario' => $task['nombre_empleado'], 'fecha' => $task['fecha'],
          'observacion' => 'Se ha creado una tarea comercial.', 'id_empleado' => $task['id_empleado'], 'id_ticket' => (string) $taskId,
          'tipo_de_reporte_his' => 'Ticket', 'tipo_reporte' => 'Ticket',
        ]);
      }
      $pdo->commit();
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
    $this->notify($taskId, $task);
    // Si esa captación ya estaba como precaptación (mismo celular o correo), la precaptación queda convertida con esta tarea.
    try {
      (new \SCM\Precaptacion\TaskMatcher($this->db))->linkTask($taskId);
    } catch (\Throwable $exception) {
      error_log('[llamadas:precaptacion] ' . $exception->getMessage());
    }
    $canOpen = $this->policy->canAct('ver_ticket') && ($task['id_empleado'] === $me || $this->policy->canSeeAllTasks());
    return ['id' => $taskId, 'open' => $canOpen, 'message' => 'Tarea #' . $taskId . ' creada.'];
  }

  /**
   * @param array<string,mixed> $call
   * @param array<string,mixed> $input
   * @param array<string,mixed> $employee
   * @return array<string,mixed>
   */
  private function taskRow(array $call, array $input, array $employee, string $me): array
  {
    $options = $this->options();
    $text = static fn(string $key, int $max = 190): string => is_scalar($input[$key] ?? null) ? mb_substr(trim(strip_tags((string) $input[$key])), 0, $max) : '';
    $medio = trim((string) ($call['medio'] ?? ''));
    if ($medio === '') {
      throw new \InvalidArgumentException('Completa el medio de la llamada antes de crear la tarea.');
    }
    $solicitante = $text('solicitante');
    $celular = CommercialCallsRepository::digits($text('celular_solicitante'));
    $asunto = $text('asunto');
    $descripcion = is_scalar($input['descripcion'] ?? null) ? trim(strip_tags((string) $input['descripcion'])) : '';
    if ($solicitante === '' || strlen($celular) < 7 || $asunto === '' || $descripcion === '') {
      throw new \InvalidArgumentException('Completa nombre, celular, asunto y resumen de la tarea.');
    }
    $correo = $text('correo_solicitante');
    if ($correo !== '' && filter_var($correo, FILTER_VALIDATE_EMAIL) === false) {
      throw new \InvalidArgumentException('Escribe un correo válido.');
    }
    $topic = $text('tema_ayuda');
    if (!in_array($topic, $options['temas'], true) && $topic !== trim((string) ($call['tema_ayuda'] ?? ''))) {
      throw new \InvalidArgumentException('Selecciona el tema de la tarea.');
    }
    $offer = isset(self::CLIENT_TOPICS[$topic]);
    // Captación: para qué ofrece el inmueble, en su columna y al inicio del resumen (como en la llamada).
    $offered = '';
    if (in_array($topic, self::LISTING_TOPICS, true)) {
      $offered = $text('oferta');
      if (!isset(self::CLIENT_TOPICS[$offered])) {
        throw new \InvalidArgumentException('Selecciona para qué ofrece el inmueble.');
      }
      $descripcion = self::offerNote($offered, $descripcion);
    }
    $priority = $text('prioridad');
    $priority = in_array($priority, $options['prioridades'], true) ? $priority : self::DEFAULT_PRIORITY;
    $factors = $offer ? $this->factorsFrom($input, 'factores', self::factors($call['factores_importantes'] ?? '')) : [];
    $now = date('Y-m-d H:i:s');
    $hasPartner = !in_array(trim((string) ($call['id_pph'] ?? '')), ['', '0'], true);
    $clientId = $this->repository->clientId($celular);
    $inmueble = (int) $text('id_inmueble');
    [$budget, $descripcion] = self::budget($input, $descripcion, $offer);
    $property = $inmueble > 0 && $offer ? $this->findProperty((string) $inmueble) : null;
    // Arriendo, venta y captación: tipo, destinación y barrio obligatorios, como al registrar la llamada.
    $listing = in_array($topic, self::LISTING_TOPICS, true);
    if (($offer || $listing) && ($text('tipo_inmueble') === '' || $text('destinacion') === '')) {
      throw new \InvalidArgumentException('Selecciona el tipo de inmueble y la destinación.');
    }
    $place = [
      'barrio' => $this->neighborhood($inmueble > 0 && $offer ? (string) $inmueble : '', $text('barrio', 120)),
      'direccion' => is_array($property) ? trim((string) ($property['direccion'] ?? '')) : '',
      'inmueble' => is_array($property) ? (string) $inmueble : '',
    ];
    if (($offer || $listing) && $place['barrio'] === '') {
      throw new \InvalidArgumentException(self::NEIGHBORHOOD_NEEDED);
    }
    if ($offer) {
      $place['proposito'] = $this->purpose($input, trim((string) ($call['proposito'] ?? '')));
      $fromProperty = is_array($property) && trim((string) ($property['barrio'] ?? '')) !== '';
      $adMatch = self::adMatch($input, $fromProperty, trim((string) ($call['busca_como_anuncio'] ?? '')));
      $place += self::budgetDetail($input, $budget, $topic) + ['tiene_presupuesto' => self::budgetAnswer($budget, true), 'busca_como_anuncio' => $adMatch];
      $place['barrios_pedidos'] = self::requestedNeighborhoods($input, $place['barrio'], $fromProperty && $adMatch !== 'Si', $options['barrios'], (string) ($call['barrios_pedidos'] ?? ''));
    }
    return array_filter($place, static fn(string $value): bool => $value !== '') + [
      'cct_status' => 'publish', 'cct_author_id' => $me, 'cct_created' => $now, 'cct_modified' => $now,
      'id_creador' => $me,
      'empleado' => (string) ($employee['nombre'] ?? ''),
      'nombre_empleado' => (string) ($employee['nombre'] ?? ''),
      'correo_empleado' => (string) ($employee['correo'] ?? ''),
      'celular_empleado' => (string) ($employee['celular'] ?? ''),
      'id_empleado' => trim((string) ($employee['id_empleado'] ?? '')),
      'fecha' => time(),
      'solicitante' => $solicitante,
      'correo_solicitante' => $correo,
      'celular_solicitante' => $celular,
      'indicativo' => (string) ($call['indicativo'] ?? ''),
      'celular_wsp' => CommercialCallsRepository::digits($text('celular_wsp')),
      'usuario_wsp' => $text('usuario_wsp'),
      'prioridad' => $priority,
      'tema_ayuda' => $topic,
      'id_inmueble' => $inmueble > 0 && $offer ? (string) $inmueble : '',
      'tipo_inmueble' => $text('tipo_inmueble'),
      'destinacion' => $text('destinacion'),
      'modalidad_oferta' => $offered,
      'uso' => $offer ? $this->listed('uso', $input, 'uso', trim((string) ($call['uso'] ?? ''))) : '',
      'medio' => $medio,
      'precio' => in_array($topic, self::LISTING_TOPICS, true) ? self::amount($text('precio')) : '',
      'presupuesto' => $budget,
      'factores' => implode(', ', $factors),
      'asunto' => $asunto,
      'descripcion' => $descripcion,
      'id_llamada' => (string) $call['_ID'],
      'sucursal' => $this->branchOf($me),
      'id_pph' => $hasPartner ? trim((string) $call['id_pph']) : '',
      'tarjeta_pph' => $hasPartner ? (string) ($call['tarjeta_pph'] ?? '') : '',
      'nombre_pph' => $hasPartner ? (string) ($call['nombre_pph'] ?? '') : '',
      'bandera' => $hasPartner ? 'No' : '',
      'id_solicitante' => $clientId > 0 ? (string) $clientId : '',
      'id_cliente' => $clientId > 0 ? (string) $clientId : '',
      'estado' => 'Nuevo',
      'estado_comercial' => 'Nuevo',
      'departamento' => 'Servicio al cliente',
      'tuvo_seguimiento' => 'No',
      'tuvo_reporte' => 'No',
      'creador_por' => 'Funcionario',
    ];
  }

  /** @param array<string,mixed> $task */
  private function notify(int $taskId, array $task): void
  {
    try {
      $notifier = $this->notifier ?? new CommercialCallsNotifier($this->db, $this->settings);
      $notifier->taskCreated($taskId, $task, $this->repository->branch((string) ($task['sucursal'] ?? '')) ?? []);
    } catch (\Throwable $exception) {
      error_log('[llamadas:notificacion] ' . $exception->getMessage());
    }
  }

  /**
   * Solicitudes del mismo contacto que aún no tienen tarea y a las que esta persona puede crearle una (para escoger de cuál).
   * @return array{contact:string,items:list<array<string,mixed>>}
   */
  public function pendingTasks(int $id): array
  {
    $this->requireAct('llamadas_tarea', 'No tienes permiso para crear tareas desde llamadas.');
    $history = $this->history(['id' => (string) $id]);
    $items = array_values(array_filter($history['items'], static fn(array $item): bool => $item['tipo'] === 'Llamada' && (int) $item['tarea'] === 0 && $item['merece'] !== 'No' && !empty($item['editable'])));
    return ['contact' => (string) ($history['contact']['cliente'] ?? ''), 'items' => $items];
  }

  /**
   * Historial del contacto. A quien solo ve lo suyo, de las solicitudes de otros funcionarios le llega lo justo para saber
   * que ya existen: fecha, medio, motivo, responsable y número de tarea.
   * @param array<string,mixed> $input
   * @return array{digits:string,contact:array<string,string>,items:list<array<string,mixed>>,last_id:int}
   */
  public function history(array $input): array
  {
    $id = (int) ($input['id'] ?? 0);
    if ($id > 0) {
      $digits = CommercialCallsRepository::digits((string) ($this->accessible($id)['celular'] ?? ''));
    } else {
      $this->requireAct('llamadas_crear', 'No tienes permiso para consultar contactos.');
      $digits = CommercialCallsRepository::digits(is_scalar($input['celular'] ?? null) ? (string) $input['celular'] : '');
    }
    if (strlen($digits) < 7) {
      return ['digits' => '', 'contact' => [], 'items' => [], 'last_id' => 0];
    }
    $team = $this->seesTeam();
    $me = $this->me();
    $names = $this->repository->employeeNames();
    $calls = $this->repository->contactCalls($digits);
    $tasks = $this->repository->contactTasks($digits);
    $statuses = [];
    foreach ($tasks as $task) {
      $statuses[(string) $task['_ID']] = (string) ($task['estado_comercial'] ?? '');
    }
    $statuses += $this->repository->taskStatuses(array_map(static fn(array $row): string => trim((string) ($row['id_ticket'] ?? '')), $calls));
    $origins = $this->repository->taskOrigins(array_map(static fn(array $row): string => trim((string) ($row['id_ticket'] ?? '')), $calls));
    $items = [];
    $linked = [];
    $contact = [];
    $lastId = 0;
    foreach ($calls as $call) {
      $task = self::taskId($call);
      if ($task > 0) {
        $linked[$task] = true;
      }
      $mine = $this->canAccess($call, $me, $team);
      if ($mine && $contact === []) {
        $lastId = (int) $call['_ID'];
        foreach (['cliente', 'email', 'indicativo', 'celular_wsp', 'usuario_wsp'] as $field) {
          $contact[$field] = (string) ($call[$field] ?? '');
        }
      }
      $items[] = [
        'tipo' => 'Llamada', 'merece' => trim((string) ($call['merece_ticket'] ?? '')), 'id' => (int) $call['_ID'], 'ts' => (int) ($call['fecha'] ?? 0), 'fecha' => self::dateLabel($call['fecha'] ?? 0), 'hora' => self::timeLabel($call['fecha'] ?? 0),
        'medio' => (string) ($call['medio'] ?? ''), 'tema' => (string) ($call['tema_ayuda'] ?? ''),
        'responsable' => $names[trim((string) ($call['id_empleado'] ?? ''))] ?? '',
        'tarea' => $task, 'tarea_estado' => $statuses[(string) $task] ?? '', 'tarea_existe' => $task > 0 && array_key_exists((string) $task, $statuses),
        'ligada' => self::linkedTo($task, (int) $call['_ID'], $origins),
        'aliado' => $mine ? (string) ($call['nombre_pph'] ?? '') : '',
        'descripcion' => $mine ? (string) ($call['descripcion'] ?? '') : '',
        'propia' => $mine,
        // Igual que en la tabla: quien puede editar la llamada puede crearle su tarea desde el historial.
        'editable' => $mine && $this->policy->canAct('llamadas_editar'),
        'borrable' => $mine && ($task === 0 || !array_key_exists((string) $task, $statuses) || self::linkedTo($task, (int) $call['_ID'], $origins)) && $this->policy->canAct('llamadas_eliminar'),
      ];
    }
    foreach ($tasks as $task) {
      if (!isset($linked[(int) $task['_ID']])) {
        $items[] = [
          'tipo' => 'Tarea sin llamada', 'id' => (int) $task['_ID'], 'ts' => (int) ($task['fecha'] ?? 0), 'fecha' => self::dateLabel($task['fecha'] ?? 0), 'hora' => self::timeLabel($task['fecha'] ?? 0),
          'medio' => (string) ($task['medio'] ?? ''), 'tema' => (string) ($task['tema_ayuda'] ?? ''),
          'responsable' => $names[trim((string) ($task['id_empleado'] ?? ''))] ?? '',
          'tarea' => (int) $task['_ID'], 'tarea_estado' => (string) ($task['estado_comercial'] ?? ''), 'tarea_existe' => true, 'ligada' => false, 'aliado' => '', 'descripcion' => '', 'propia' => false, 'editable' => false, 'borrable' => false,
        ];
      }
    }
    usort($items, static fn(array $a, array $b): int => $b['ts'] <=> $a['ts']);
    return ['digits' => $digits, 'contact' => $contact, 'items' => $items, 'last_id' => $lastId];
  }

  /** @param array<string,mixed> $data */
  private function ensureClient(int $callId, array $data, string $me): int
  {
    $digits = CommercialCallsRepository::digits((string) $data['celular']);
    $existing = $this->repository->clientId($digits);
    if ($existing > 0) {
      return $existing;
    }
    $now = date('Y-m-d H:i:s');
    return $this->repository->insertClient([
      'cct_status' => 'publish', 'cct_author_id' => $me, 'cct_created' => $now, 'cct_modified' => $now,
      'nombre' => $data['cliente'], 'celular' => $digits, 'correo' => $data['email'], 'indicativo' => $data['indicativo'],
      'tipo_cliente' => self::CLIENT_TOPICS[(string) $data['tema_ayuda']], 'id_cliente' => (string) $callId,
    ]);
  }

  /** @param array<string,mixed> $call */
  private function assertTaskPossible(array $call): void
  {
    if (self::taskId($call) > 0) {
      throw new \InvalidArgumentException('Esta llamada ya tiene la tarea #' . self::taskId($call) . '. Si la persona hace otra solicitud, registra una llamada nueva.');
    }
  }

  /** @return array<string,mixed> */
  private function accessible(int $id, bool $lock = false): array
  {
    $call = $id > 0 ? $this->repository->find($id, $lock) : null;
    if ($call === null) {
      throw new \InvalidArgumentException('La llamada no existe.');
    }
    if (!$this->canAccess($call, $this->me(), $this->seesTeam())) {
      throw new \RuntimeException('Esta llamada es de otro funcionario.');
    }
    return $call;
  }

  /** @param array<string,mixed> $call */
  private function canAccess(array $call, string $me, bool $team): bool
  {
    return $team || ($me !== '' && (trim((string) ($call['id_empleado'] ?? '')) === $me || trim((string) ($call['cct_author_id'] ?? '')) === $me));
  }

  private function requireAct(string $action, string $message): void
  {
    if (!$this->policy->canAct($action)) {
      throw new \RuntimeException($message);
    }
  }

  private function requireMe(): string
  {
    $me = $this->me();
    if ($me === '') {
      throw new \InvalidArgumentException('No pudimos identificar tu funcionario. Vuelve a iniciar sesión.');
    }
    return $me;
  }

  private function branchOf(string $employee): string
  {
    return trim((string) ($this->repository->employee($employee)['id_sucursal'] ?? ''));
  }

  /**
   * Si la llamada está ligada a una tarea que no creó ella (el cliente volvió por otro medio con el mismo interés).
   * @param array<int|string,string> $origins taskOrigins()
   */
  private static function linkedTo(int $task, int $callId, array $origins): bool
  {
    $origin = $origins[(string) $task] ?? '';
    return $task > 0 && $origin !== '' && $origin !== (string) $callId;
  }

  /** @param array<string,mixed> $row */
  private static function taskId(array $row): int
  {
    return (int) trim((string) ($row['id_ticket'] ?? ''));
  }

  /** Monto en solo dígitos. Quita los decimales de valores antiguos ("1500000.00"), no los puntos de miles ("1.500.000"). */
  public static function amount(string $value): string
  {
    $value = trim($value);
    if (preg_match('/^(\d+)[.,]\d{1,2}$/', $value, $match) === 1) {
      $value = $match[1];
    }
    return substr((string) preg_replace('/\D+/', '', $value), 0, 15);
  }

  /** Monto para mostrar: 1500000 -> 1.500.000. */
  public static function money(string $value): string
  {
    $digits = self::amount($value);
    return $digits === '' ? '' : strrev(implode('.', str_split(strrev($digits), 3)));
  }

  /** Segundos de tolerancia para una hora "futura" por diferencia del reloj del equipo. */
  private const CLOCK_SKEW = 300;

  /**
   * Momento de la llamada, que cuenta para medir los medios por día y hora. Con hora (HH:MM) se guarda esa hora del día
   * elegido; sin hora, hoy conserva la hora real y un día anterior queda al mediodía (como las llamadas antiguas).
   */
  private static function callTimestamp(string $day, string $hour = ''): int
  {
    $today = (new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota')))->format('Y-m-d');
    $day = trim($day) === '' ? $today : trim($day);
    $hour = trim($hour);
    if ($hour !== '' && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $hour) !== 1) {
      throw new \InvalidArgumentException('Escribe la hora de la llamada (por ejemplo 09:30).');
    }
    if ($hour === '' && $day === $today) {
      return time();
    }
    $timestamp = CommercialCallsRepository::dayTimestamp($day, $hour !== '' ? str_pad($hour, 5, '0', STR_PAD_LEFT) . ':00' : '12:00:00');
    if ($timestamp === null || $day > $today) {
      throw new \InvalidArgumentException('La fecha de la llamada no puede ser futura.');
    }
    if ($timestamp > time() + self::CLOCK_SKEW) {
      throw new \InvalidArgumentException('La hora de la llamada no puede ser futura.');
    }
    return $timestamp;
  }

  /**
   * Hora de la llamada para mostrar ("3:45 p. m."). Vacía si no hay fecha o si es el mediodía exacto con que se guardaban
   * las llamadas de días anteriores registradas sin hora.
   * @param mixed $timestamp
   */
  public static function timeLabel($timestamp): string
  {
    $value = (int) $timestamp;
    if ($value <= 86400) {
      return '';
    }
    $moment = (new \DateTimeImmutable('@' . $value))->setTimezone(new \DateTimeZone('America/Bogota'));
    if ($moment->format('H:i:s') === '12:00:00') {
      return '';
    }
    return $moment->format('g:i') . ((int) $moment->format('G') < 12 ? ' a. m.' : ' p. m.');
  }

  /** @param mixed $timestamp */
  public static function dateLabel($timestamp): string
  {
    $value = (int) $timestamp;
    return $value > 86400 ? (new \DateTimeImmutable('@' . $value))->setTimezone(new \DateTimeZone('America/Bogota'))->format('d/m/Y') : '';
  }

  /**
   * Factores guardados: texto separado por comas, o el arreglo serializado que dejaba el formulario anterior.
   * @param mixed $raw
   * @return list<string>
   */
  public static function factors($raw): array
  {
    $raw = is_scalar($raw) ? trim((string) $raw) : '';
    if ($raw === '') {
      return [];
    }
    $decoded = @unserialize($raw, ['allowed_classes' => false]);
    $list = is_array($decoded) ? $decoded : explode(',', $raw);
    return array_values(array_filter(array_map(static fn($item): string => is_scalar($item) ? trim((string) $item) : '', $list), static fn(string $item): bool => $item !== ''));
  }
}
