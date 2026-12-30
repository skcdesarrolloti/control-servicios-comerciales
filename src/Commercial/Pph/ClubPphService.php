<?php

declare(strict_types=1);

namespace SCM\Commercial\Pph;

use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\Contact\ContactRestrictions;
use SCM\Commercial\Contact\MagazinePreference;
use SCM\Commercial\ModuleActivation;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\SharedNotificationsBridge;

/**
 * Club PPH en el panel: registro de aliados (antes actores/club-pph/registro.php, ClubPphRepository::create), el listado
 * Registros › Club PPH (antes la página mi-cuenta/club-pph de WordPress) y Mi portafolio › Mis Club PPH.
 *
 * Mismas reglas que el formulario anterior: tarjeta de bienvenida siguiente a la última, aliado nuevo Bronce y activo,
 * teléfono único y, si lo refirió otro aliado, los puntos por referido según su membresía (wp_jet_cct_puntos_pph) con su
 * línea en el historial de puntos. Diferencia: el consultor/a se guarda con su id_empleado real (wp_jet_cct_funcionarios),
 * no con el ID de usuario de WordPress, para que Mis Club PPH filtre exacto.
 */
final class ClubPphService
{
  public const VIEW = 'club_pph';
  public const EVENT = 'pph_registrado';
  public const TEMPLATE_STAFF = 'scm_pph_registrado_funcionario_v1';
  public const PER_PAGE = 25;
  private const CARD_LOCK = 'scm_pph_tarjeta';
  public const CARGOS = ['Asistente', 'Conserje', 'Electricista', 'Jardinero', 'Personal de limpieza', 'Plomero', 'Portero', 'Recepcionista', 'Tecnico de mantenimiento', 'Familiar', 'Amistad', 'Funcionario'];
  /**
   * Cargos que no trabajan en una propiedad horizontal (vínculos personales o del equipo): no se les pide la
   * propiedad horizontal ni su barrio, ni en el navegador ni aquí. Los demás de CARGOS sí trabajan en una.
   */
  public const CARGOS_SIN_COPROPIEDAD = ['Familiar', 'Amistad', 'Funcionario'];
  public const SEXOS = ['Masculino', 'Femenino'];
  /** Pastillas del listado: clave => [texto, condición]. */
  public const STATES = [
    'activos' => ['Activos', "TRIM(COALESCE(`activo`, '')) = 'Si'"],
    'inactivos' => ['Inactivos', "TRIM(COALESCE(`activo`, '')) <> 'Si'"],
    'sin_tarjeta' => ['Sin tarjeta', "TRIM(COALESCE(`tiene_tarjeta`, '')) <> 'Si'"],
    'interesados' => ['Interesados en el fondo', "TRIM(COALESCE(`interesado_fondo`, '')) = 'Si' AND TRIM(COALESCE(`pertenece_fondo`, '')) <> 'Si'"],
    'fondo' => ['En el fondo', "TRIM(COALESCE(`pertenece_fondo`, '')) = 'Si'"],
    'incompletos' => ['Información incompleta', "TRIM(COALESCE(`informacion_completa`, '')) <> 'Si'"],
  ];
  public const MONTHS = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

  private ?bool $checks = null;
  /** @var array<int,array<string,array{0:string,1:string}>>|null */
  private ?array $answers = null;
  /** @var callable(string|list<string>,string,string,array<string,mixed>):void */
  private $enqueue;
  /** @var callable(string,string,list<array<string,mixed>>,array<string,mixed>):void */
  private $whatsapp;

  public function __construct(private Database $db, private CommercialAccessPolicy $policy, private Settings $settings, ?callable $enqueue = null, ?callable $whatsapp = null)
  {
    $this->enqueue = $enqueue ?? [new EmailQueue($db), 'enqueue'];
    $this->whatsapp = $whatsapp ?? static function (string $phone, string $template, array $components, array $options) use ($db): void {
      $bridge = new SharedNotificationsBridge($db);
      $queue = $bridge->queue();
      if ($queue !== null) $queue->enqueueWhatsAppOfficialTemplate($phone, $template, $components, $options + ['project_code' => $bridge->projectCode(), 'created_by' => 'control-servicios-comerciales']);
    };
  }

  private function table(string $name = 'jet_cct_club_pph'): string
  {
    return $this->db->table($name);
  }

  /**
   * Secciones de consulta del Club PPH que el cargo puede abrir (SUBVIEWS['club_pph'], en su orden). Registrar aliado no
   * es una sección: es su propia página, desde el menú Registrar.
   * @return list<string>
   */
  public function sections(): array
  {
    return array_values(array_filter(array_keys(CommercialAccessPolicy::SUBVIEWS[self::VIEW]), fn(string $key): bool => $key !== 'registrar' && $this->policy->canSubview(self::VIEW, $key) && ($key !== 'conjuntos' || $this->canPlaceBuildings()) && ($key !== 'piloto' || $this->canPilot())));
  }

  /** Lo que confirmó o prefirió no decir un aliado en el piloto. @return array<string,array{0:string,1:string}> */
  public function answersOf(int $ally): array
  {
    $this->answers ??= (new AllyPilot($this->db))->answers();
    return $this->answers[$ally] ?? [];
  }

  // ── Piloto de revisión ──────────────────────────────

  public function canPilot(): bool
  {
    return ModuleActivation::includes(Auth::employeeId(), ModuleActivation::scope($this->settings, ModuleActivation::PILOT)) && $this->policy->canSubview(self::VIEW, 'piloto');
  }

  /** La lista del piloto. @param array<string,mixed> $input @return array<string,mixed> */
  public function pilot(array $input): array
  {
    if (!$this->canPilot()) throw new \RuntimeException('No tienes permiso para ver el piloto del Club PPH.');
    $team = $this->seesTeam();
    $mine = (string) ($input['portafolio'] ?? '') === '1' || !$team;
    $me = trim(Auth::employeeId());
    $pilot = new AllyPilot($this->db);
    $board = $pilot->board($input, $mine ? $me : null, time());
    $can = $this->policy->canAct(AllyPilot::ACTION);
    $magazine = new MagazinePreference($this->db, $this->settings);
    foreach ($board['filas'] ?? [] as $i => $item) $board['filas'][$i]['revista'] = $item['fila'] !== null ? $magazine->of($item['fila']) : null;
    $hours = $can && $board['guardada'] ? array_values(array_filter($pilot->hours(), static fn(array $row): bool => $team || $row['id_empleado'] === $me)) : [];
    return $board + ['mine' => $mine, 'portafolio' => (string) ($input['portafolio'] ?? '') === '1', 'puede' => $can, 'equipo' => $team, 'yo' => $me, 'contactos' => $this->policy->canAct(ContactRestrictions::ACTION) && ContactRestrictions::enabled($this->settings, $me),
      'horas' => array_map(static fn(array $row): array => $row + ['quien' => $pilot->employee($row['id_empleado'])], array_slice($hours, 0, 40))];
  }

  /** Lo que necesita la ventana de una revisión. @return array<string,mixed> */
  public function pilotForm(int $id): array
  {
    $row = $this->pilotAlly($id);
    $pilot = new AllyPilot($this->db);
    $hit = (new ContactRestrictions($this->db))->against($row, 'llamada');
    return ['fila' => $row, 'ficha' => AllyFile::evaluate($row, time(), $pilot->answers()[$id] ?? []), 'historial' => $pilot->history($id), 'corrige' => $this->canEdit($row), 'freno' => $hit !== null && $hit['todo'] ? $hit['texto'] : '', 'barrios' => $this->options()['barrios'], 'yo' => trim(Auth::employeeId())];
  }

  /** @param array<string,mixed> $input op y sus datos */
  public function pilotSave(array $input): string
  {
    if (!$this->canPilot() || !$this->policy->canAct(AllyPilot::ACTION)) throw new \RuntimeException('No tienes permiso para el piloto del Club PPH.');
    $me = trim(Auth::employeeId());
    if ($me === '') throw new \RuntimeException('No se pudo identificar tu usuario de funcionario.');
    $pilot = new AllyPilot($this->db);
    $text = ContactRestrictions::reader($input);
    $op = $text('op', 12);
    if (in_array($op, ['congelar', 'empezar', 'confirmar'], true) && !$this->seesTeam()) throw new \RuntimeException('Eso lo hace quien ve los aliados de todo el equipo.');
    return match ($op) {
      'congelar' => $pilot->freeze($me, time()),
      'empezar' => $pilot->start($text('dia', 10), $me, time()),
      'revisar' => $this->review($pilot, $input, $me),
      'quitar' => $pilot->remove((int) $this->pilotAlly((int) $text('id', 12))['_ID'], $text('motivo', 300), $me, time()),
      'horas' => $pilot->addHours($text('dia', 10), $text('horas', 6), $me, time()),
      'confirmar' => $pilot->confirmHours((int) $text('id', 12), $me, time()),
      default => throw new \InvalidArgumentException('Operación no válida.'),
    };
  }

  /** @param array<string,mixed> $input */
  private function review(AllyPilot $pilot, array $input, string $me): string
  {
    $row = $this->pilotAlly((int) ($input['id'] ?? 0));
    if ($pilot->saved(ContactRestrictions::reader($input)('token', 40))) return 'Ya estaba guardada.';
    ['revision' => $review, 'cambios' => $changes] = $pilot->prepare($row, $input, time());
    if ($changes !== []) {
      if (!$this->canEdit($row)) throw new \RuntimeException('No tienes permiso para corregir la ficha de este aliado.');
      if (isset($changes['telefono']) && $this->phoneExists($changes['telefono'], (int) $row['_ID'])) throw new \InvalidArgumentException('Ese teléfono ya está en otra ficha del Club. Si es la misma persona, elige «' . AllyPilot::RESULTS['repetida'][0] . '».');
    }
    $pilot->transaction(function () use ($pilot, $review, $changes, $row, $me): void {
      if ($changes !== []) $this->db->update($this->table(), $changes + ['cct_modified' => date('Y-m-d H:i:s')], ['_ID' => (int) $row['_ID']]);
      $pilot->add($review, $me, time());
    });
    return 'Revisión guardada.' . ($changes !== [] ? ' Se corrigió en la ficha: ' . AllyFile::sentence(array_keys($changes), 12) . '.' : '');
  }

  /** El aliado, si esta persona lo puede revisar. @return array<string,mixed> */
  private function pilotAlly(int $id): array
  {
    if (!$this->canPilot() || !$this->policy->canAct(AllyPilot::ACTION)) throw new \RuntimeException('No tienes permiso para revisar las fichas del piloto.');
    $row = $this->find($id);
    if ($row === null) throw new \InvalidArgumentException('El aliado ya no existe.');
    if (!$this->seesTeam() && (trim(Auth::employeeId()) === '' || trim((string) $row['id_empleado']) !== trim(Auth::employeeId()))) throw new \RuntimeException('Este aliado lo tiene a cargo otra persona.');
    return $row;
  }

  /**
   * ¿A esta persona le sale qué le falta a cada ficha? (Configuración › Activación › Ficha del Club PPH). Sin eso, la alerta
   * sigue siendo la marca de siempre.
   */
  public function checksFiles(): bool
  {
    return $this->checks ??= ModuleActivation::includes(Auth::employeeId(), ModuleActivation::scope($this->settings, ModuleActivation::PPH));
  }

  /** Conjuntos por ubicar: lo que se decide vale para todos los aliados, así que pide ver los de todo el equipo. */
  public function canPlaceBuildings(): bool
  {
    return $this->checksFiles() && $this->seesTeam() && $this->policy->canSubview(self::VIEW, 'conjuntos');
  }

  /** @return array<string,mixed> */
  public function buildings(): array
  {
    if (!$this->canPlaceBuildings()) throw new \RuntimeException('No tienes permiso para ver los conjuntos por ubicar.');
    return (new AllyBuildings($this->db))->view() + ['puede' => $this->policy->canAct(AllyBuildings::ACTION)];
  }

  /** @param array<string,mixed> $input */
  public function placeBuildings(array $input): string
  {
    if (!$this->canPlaceBuildings() || !$this->policy->canAct(AllyBuildings::ACTION)) throw new \RuntimeException('No tienes permiso para decir en qué barrio queda un conjunto.');
    $me = trim(Auth::employeeId());
    if ($me === '') throw new \RuntimeException('No se pudo identificar tu usuario de funcionario.');
    return (new AllyBuildings($this->db))->save($input, $me, time());
  }

  /** Registrar › Club PPH: la página del formulario (subpestaña registrar) y la acción pph_registrar. */
  public function canRegister(): bool
  {
    return $this->policy->canSubview(self::VIEW, 'registrar') && $this->policy->canAct('pph_registrar');
  }

  /** ¿Puede abrir el listado de aliados (para el enlace "Ver aliados" de la página de registro)? */
  public function canListAllies(): bool
  {
    return $this->policy->canSubview(self::VIEW, 'aliados');
  }

  /** Aliados a cargo de la persona (id_empleado exacto), para la píldora de la página de registro. */
  public function mineCount(): int
  {
    $me = trim(Auth::employeeId());
    return $me === '' ? 0 : (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->table() . '` WHERE TRIM(COALESCE(`id_empleado`, \'\')) = ?', [$me]);
  }

  public function seesTeam(): bool
  {
    return $this->policy->canSeeAll(self::VIEW);
  }

  /** Historial de puntos, Premios otorgados y Fondo PPH. */
  public function records(): ClubPphRecordsService
  {
    return new ClubPphRecordsService($this->db, $this->policy);
  }

  // ── Listado ─────────────────────────────────────────

  /**
   * @param array<string,mixed> $input
   * @return array{rows:list<array<string,mixed>>,total:int,puntos:int,page:int,per_page:int,filters:array<string,string>,estados:array<string,int>,mine:bool,team:bool,can_register:bool,checks:bool,marca_anterior:int}
   */
  public function listing(array $input): array
  {
    if (!$this->policy->canSubview(self::VIEW, 'aliados')) throw new \RuntimeException('No tienes permiso para ver los aliados del Club PPH.');
    $team = $this->policy->canSeeAll(self::VIEW);
    $mine = (string) ($input['portafolio'] ?? '') === '1' || !$team;
    $clean = static fn(string $key): string => mb_substr(trim((string) ($input[$key] ?? '')), 0, 120);
    $date = static fn(string $key): string => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $clean($key)) === 1 ? $clean($key) : '';
    $filters = [
      'q' => $clean('pp_q'),
      'estado' => isset(self::STATES[$clean('pp_estado')]) ? $clean('pp_estado') : '',
      'empleado' => $mine ? '' : $clean('pp_empleado'),
      'cargo' => in_array($clean('pp_cargo'), self::CARGOS, true) ? $clean('pp_cargo') : '',
      'mes' => isset(self::MONTHS[(int) $clean('pp_mes')]) ? (string) (int) $clean('pp_mes') : '',
      'desde' => $date('pp_desde'),
      'hasta' => $date('pp_hasta'),
      'falta' => $this->checksFiles() && isset(AllyFile::required()[$clean('pp_falta')]) ? $clean('pp_falta') : '',
    ];
    $employee = $mine ? trim(Auth::employeeId()) : null;
    $page = max(1, (int) ($input['pp_pag'] ?? 1));
    [$where, $args] = $this->where($filters, $employee);
    // La regla de la ficha se calcula aquí y no en SQL: es una sola, la misma que lee Reportes.
    $incomplete = null;
    $oldMark = 0;
    if ($this->checksFiles()) {
      $now = time();
      $missing = [];
      foreach ($this->db->getResults('SELECT * FROM `' . $this->table() . '` WHERE ' . $where, $args) as $row) $missing[(int) $row['_ID']] = AllyFile::evaluate($row, $now, $this->answersOf((int) $row['_ID']))['faltan'];
      if ($filters['falta'] !== '') {
        $missing = array_filter($missing, static fn(array $fields): bool => in_array($filters['falta'], $fields, true));
        $where .= ' AND ' . self::inIds(array_keys($missing));
      }
      $incomplete = self::inIds(array_keys(array_filter($missing)));
      $oldMark = (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->table() . '` WHERE ' . $where . ' AND ' . self::STATES['incompletos'][1], $args);
    }
    $counts = ['' => (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->table() . '` WHERE ' . $where, $args)];
    foreach (self::STATES as $key => [, $condition]) {
      if ($key === 'incompletos' && $incomplete !== null) $condition = $incomplete;
      if ($filters['estado'] === $key) $selected = $condition;
      $counts[$key] = (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->table() . '` WHERE ' . $where . ' AND ' . $condition, $args);
    }
    if (isset($selected)) $where .= ' AND ' . $selected;
    $total = (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->table() . '` WHERE ' . $where, $args);
    $points = (int) $this->db->getVar('SELECT COALESCE(SUM(`total_puntos` + 0), 0) FROM `' . $this->table() . '` WHERE ' . $where, $args);
    $rows = $this->db->getResults('SELECT * FROM `' . $this->table() . '` WHERE ' . $where . ' ORDER BY `_ID` DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $args);
    return [
      'rows' => array_map(fn(array $row): array => $this->summary($row), $rows), 'total' => $total, 'puntos' => $points, 'page' => $page, 'per_page' => self::PER_PAGE,
      'filters' => $filters, 'estados' => $counts, 'mine' => $mine, 'team' => $team, 'can_register' => $this->canRegister(),
      'checks' => $this->checksFiles(), 'marca_anterior' => $oldMark,
    ];
  }

  /**
   * Una persona sin "todo el equipo" (y Mis Club PPH) solo ve sus aliados por id_empleado exacto; sin id_empleado, nada.
   * @param array<string,string> $filters
   * @return array{0:string,1:list<string>}
   */
  private function where(array $filters, ?string $employee): array
  {
    $where = ['1=1'];
    $args = [];
    if ($employee !== null) {
      $where[] = 'TRIM(`id_empleado`) = ?';
      $args[] = $employee !== '' ? $employee : '__nadie__';
    } elseif ($filters['empleado'] !== '') {
      $where[] = 'TRIM(`id_empleado`) = ?';
      $args[] = $filters['empleado'];
    }
    if ($filters['q'] !== '') {
      $like = '%' . $filters['q'] . '%';
      $where[] = '(`nombre` LIKE ? OR `telefono` LIKE ? OR `tarjeta_bienvenida` LIKE ? OR `nombre_copropiedad` LIKE ? OR `barrio_copropiedad` LIKE ? OR `documento` LIKE ?)';
      array_push($args, $like, $like, $like, $like, $like, $like);
    }
    if ($filters['cargo'] !== '') {
      $where[] = 'TRIM(`cargo`) = ?';
      $args[] = $filters['cargo'];
    }
    if ($filters['desde'] !== '') {
      $where[] = '(`fecha` + 0) >= ?';
      $args[] = (string) strtotime($filters['desde'] . ' 00:00:00');
    }
    if ($filters['hasta'] !== '') {
      $where[] = '(`fecha` + 0) <= ?';
      $args[] = (string) strtotime($filters['hasta'] . ' 23:59:59');
    }
    if ($filters['mes'] !== '') {
      // El cumpleaños es una marca de tiempo: el mes se saca en PHP para que la consulta sirva en MySQL y en las pruebas.
      $ids = [];
      foreach ($this->db->getResults('SELECT `_ID`, `cumpleanos` FROM `' . $this->table() . "` WHERE `cumpleanos` <> '' AND `cumpleanos` <> '0'") as $row) {
        $stamp = (int) $row['cumpleanos'];
        if ($stamp !== 0 && (int) date('n', $stamp) === (int) $filters['mes']) $ids[] = (int) $row['_ID'];
      }
      $where[] = self::inIds($ids);
    }
    return [implode(' AND ', $where), $args];
  }

  /** @param list<int> $ids */
  private static function inIds(array $ids): string
  {
    return $ids === [] ? '1=0' : '`_ID` IN (' . implode(',', $ids) . ')';
  }

  /** @param array<string,mixed> $row @return array<string,mixed> */
  private function summary(array $row): array
  {
    $text = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
    // Quien nació antes de 1970 tiene la marca de tiempo negativa: solo el cero es «sin fecha».
    $day = static fn(string $key): string => ((int) ($row[$key] ?? 0)) !== 0 ? date('d/m/Y', (int) $row[$key]) : '';
    return [
      'id' => (int) $row['_ID'], 'fecha' => $day('fecha'), 'tarjeta' => $text('tarjeta_bienvenida'), 'nombre' => $text('nombre'), 'cargo' => $text('cargo'),
      'telefono' => $text('telefono'), 'indicativo' => $text('indicativo'), 'copropiedad' => $text('nombre_copropiedad'), 'barrio' => $text('barrio_copropiedad'),
      'consultor' => $text('empleado'), 'id_empleado' => $text('id_empleado'), 'membresia' => $text('membresia') ?: 'Bronce', 'puntos' => (int) ($row['total_puntos'] ?? 0),
      'puntos_fondo' => (int) ($row['puntos_fondo'] ?? 0), 'cumpleanos' => $day('cumpleanos'), 'observaciones' => $text('observaciones'),
      'activo' => $text('activo') === 'Si', 'tiene_tarjeta' => $text('tiene_tarjeta') === 'Si', 'fondo' => $text('pertenece_fondo') === 'Si',
      'interesado' => $text('interesado_fondo') === 'Si', 'completa' => $text('informacion_completa') === 'Si', 'referidos' => (int) ($row['total_referidos'] ?? 0),
      'can_edit' => $this->canEdit($row), 'correo' => $text('correo'), 'ficha' => $this->checksFiles() ? AllyFile::evaluate($row, time(), $this->answersOf((int) $row['_ID'])) : null,
    ];
  }

  /** @return array<int|string,string> id_empleado => nombre de quienes tienen aliados (filtro Consultor/a). */
  public function consultantsWithAllies(): array
  {
    $out = [];
    foreach ($this->db->getResults('SELECT DISTINCT TRIM(`id_empleado`) AS id, TRIM(`empleado`) AS nombre FROM `' . $this->table() . "` WHERE TRIM(COALESCE(`id_empleado`, '')) <> '' ORDER BY nombre") as $row) {
      if ((string) $row['id'] !== '' && !isset($out[(string) $row['id']])) $out[(string) $row['id']] = (string) $row['nombre'] ?: 'Funcionario ' . $row['id'];
    }
    return $out;
  }

  // ── Formulario ──────────────────────────────────────

  /** @param array<string,mixed> $row */
  public function canEdit(array $row): bool
  {
    if (!$this->policy->canView(self::VIEW) || !$this->policy->canAct('pph_editar')) return false;
    return $this->policy->canSeeAll(self::VIEW) || (trim(Auth::employeeId()) !== '' && trim((string) ($row['id_empleado'] ?? '')) === trim(Auth::employeeId()));
  }

  /** @return array<string,mixed>|null */
  public function find(int $id): ?array
  {
    return $id > 0 ? $this->db->getRow('SELECT * FROM `' . $this->table() . '` WHERE `_ID` = ?', [$id]) : null;
  }

  /**
   * Listas del formulario (las mismas fuentes del formulario anterior: barrios, ciudades y países del sistema).
   * @return array{barrios:list<string>,municipios:list<string>,paises:list<array{value:string,label:string}>,consultores:array<string,string>,choose_consultant:bool}
   */
  public function options(): array
  {
    $column = function (string $table, string $column): array {
      try {
        return array_values(array_filter(array_map(static fn($value): string => trim((string) $value), $this->db->getCol('SELECT DISTINCT `' . $column . '` FROM `' . $this->table($table) . '` ORDER BY `' . $column . '` ASC'))));
      } catch (\PDOException) {
        return [];
      }
    };
    $countries = [];
    try {
      foreach ($this->db->getResults('SELECT `codigo`, `pais` FROM `' . $this->table('jet_cct_paises') . '` ORDER BY `pais` ASC') as $row) {
        $code = trim((string) ($row['codigo'] ?? ''));
        if ($code !== '') $countries[] = ['value' => $code, 'label' => trim((string) ($row['pais'] ?? $code)) . ' (' . $code . ')'];
      }
    } catch (\PDOException) {
    }
    // Colombia de primera (casi todos los aliados son de aquí); el valor guardado sigue siendo el indicativo de la tabla.
    usort($countries, static fn(array $a, array $b): int => (int) self::isColombia($b['value']) <=> (int) self::isColombia($a['value']));
    $choose = $this->policy->canSeeAll(self::VIEW);
    return ['barrios' => $column('jet_cct_barrios', 'barrio'), 'municipios' => $column('jet_cct_ciudades', 'ciudad'), 'paises' => $countries, 'consultores' => $choose ? $this->employees() : [], 'choose_consultant' => $choose];
  }

  /** ¿Es el indicativo de Colombia (57, +57)? Lo que el formulario elige por defecto. */
  public static function isColombia(string $code): bool
  {
    return self::digits($code) === '57';
  }

  /** @return array<string,string> Funcionarios activos: id_empleado => nombre. */
  private function employees(): array
  {
    $out = [];
    foreach ($this->db->getResults('SELECT `id_empleado`, `nombre` FROM `' . $this->table('jet_cct_funcionarios') . "` WHERE `activo` = 'Si' ORDER BY `nombre` ASC") as $row) {
      $id = trim((string) $row['id_empleado']);
      if ($id !== '') $out[$id] = trim((string) $row['nombre']);
    }
    return $out;
  }

  /** @return array<string,mixed>|null */
  private function employee(string $id): ?array
  {
    return $id === '' ? null : $this->db->getRow('SELECT * FROM `' . $this->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ? LIMIT 1', [$id]);
  }

  public static function digits(string $phone): string
  {
    return (string) preg_replace('/\D+/', '', $phone);
  }

  /** ¿Ya hay un aliado con ese teléfono? (sin contar al aliado que se edita). */
  public function phoneExists(string $phone, int $except = 0): bool
  {
    $digits = self::digits($phone);
    if ($digits === '') return false;
    return (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->table() . '` WHERE (TRIM(`telefono`) = ? OR TRIM(`telefono`) = ?) AND `_ID` <> ?', [$digits, trim($phone), $except]) > 0;
  }

  /** @return array<string,mixed>|null Aliado activo por su tarjeta de bienvenida (quién lo refirió). */
  public function allyByCard(string $card): ?array
  {
    $card = trim($card);
    if ($card === '' || preg_match('/^\d{1,10}$/D', $card) !== 1) return null;
    return $this->db->getRow('SELECT * FROM `' . $this->table() . "` WHERE TRIM(`tarjeta_bienvenida`) = ? AND TRIM(COALESCE(`activo`, '')) = 'Si' LIMIT 1", [$card]);
  }

  /**
   * Datos validados del formulario (registro y edición).
   * @param array<string,mixed> $input
   * @return array<string,string|int>
   */
  private function validated(array $input, int $except = 0): array
  {
    $text = static fn(string $key, int $max = 150): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($input[$key] ?? ''))), 0, $max);
    $name = $text('nombre');
    if (mb_strlen($name) < 3) throw new \InvalidArgumentException('Escribe el nombre del aliado.');
    if (!in_array($text('cargo'), self::CARGOS, true)) throw new \InvalidArgumentException('Elige el cargo del aliado.');
    if (!in_array($text('sexo'), self::SEXOS, true)) throw new \InvalidArgumentException('Elige el sexo del aliado.');
    $birthday = $text('cumpleanos', 10);
    $stamp = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $birthday) === 1 ? strtotime($birthday . ' 00:00:00') : false;
    if ($stamp === false || $stamp > time()) throw new \InvalidArgumentException('Escribe una fecha de cumpleaños válida.');
    $building = self::worksInBuilding($text('cargo'));
    $required = ['barrio_residencia' => 'el barrio donde reside', 'municipio' => 'el municipio donde reside']
      + ($building ? ['nombre_copropiedad' => 'la propiedad horizontal donde trabaja', 'barrio_copropiedad' => 'el barrio de la propiedad horizontal'] : []);
    foreach ($required as $key => $label) {
      if ($text($key) === '') throw new \InvalidArgumentException('Escribe ' . $label . '.');
    }
    $country = self::digits($text('indicativo', 8));
    if ($country === '') throw new \InvalidArgumentException('Elige el país del aliado.');
    $phone = self::digits($text('telefono', 30));
    if (strlen($phone) < 7 || strlen($phone) > 15) throw new \InvalidArgumentException('Escribe un número telefónico válido (solo números).');
    if ($this->phoneExists($phone, $except)) throw new \InvalidArgumentException('Este número ya está registrado en el Club PPH.');
    $email = $text('correo', 120);
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) throw new \InvalidArgumentException('Escribe un correo válido o déjalo vacío.');
    return [
      'nombre' => $name, 'cargo' => $text('cargo'), 'sexo' => $text('sexo'), 'cumpleanos' => (int) $stamp, 'barrio_residencia' => $text('barrio_residencia'), 'municipio' => $text('municipio'),
      'indicativo' => $country, 'telefono' => $phone, 'nombre_copropiedad' => $building ? $text('nombre_copropiedad') : '', 'barrio_copropiedad' => $building ? $text('barrio_copropiedad') : '', 'correo' => $email,
      'documento' => self::digits($text('documento', 20)),
    ];
  }

  /** ¿El cargo trabaja en una propiedad horizontal? (Familiar, Amistad y Funcionario no: no se les pide). */
  public static function worksInBuilding(string $cargo): bool
  {
    return !in_array(trim($cargo), self::CARGOS_SIN_COPROPIEDAD, true);
  }

  /** @return array{id:string,nombre:string} Consultor/a del aliado: quien registra, o el elegido si ve todo el equipo. */
  private function consultant(array $input, ?array $current = null): array
  {
    $chosen = trim((string) ($input['id_empleado'] ?? ''));
    if ($this->policy->canSeeAll(self::VIEW) && $chosen !== '') {
      $employee = $this->employee($chosen);
      if ($employee === null || trim((string) ($employee['activo'] ?? '')) !== 'Si') throw new \InvalidArgumentException('Elige un consultor/a activo.');
      return ['id' => $chosen, 'nombre' => trim((string) $employee['nombre'])];
    }
    if ($current !== null) return ['id' => trim((string) ($current['id_empleado'] ?? '')), 'nombre' => trim((string) ($current['empleado'] ?? ''))];
    $me = trim(Auth::employeeId());
    if ($me === '') throw new \RuntimeException('No se pudo identificar tu usuario de funcionario.');
    return ['id' => $me, 'nombre' => trim((string) ($this->employee($me)['nombre'] ?? Auth::user()))];
  }

  /**
   * Registra un aliado nuevo (Registrar › Club PPH).
   * @param array<string,mixed> $input
   * @return array{id:int,tarjeta:int,message:string}
   */
  public function register(array $input): array
  {
    if (!$this->canRegister()) throw new \RuntimeException('No tienes permiso para registrar aliados del Club PPH.');
    $data = $this->validated($input);
    $referred = (string) ($input['fue_referido'] ?? '') === 'Si';
    $referrer = $referred ? $this->allyByCard((string) ($input['tarjeta_referido'] ?? '')) : null;
    if ($referred && $referrer === null) throw new \InvalidArgumentException('Escribe la tarjeta de un aliado activo que lo refirió.');
    if (!in_array((string) ($input['desea_fondo'] ?? ''), ['Si', 'No'], true)) throw new \InvalidArgumentException('Indica si desea pertenecer al fondo.');
    $consultant = $this->consultant($input);
    $today = (string) strtotime('today');
    $now = date('Y-m-d H:i:s');
    $pdo = $this->db->pdo();
    // Una tarjeta por aliado: dos registros a la vez esperan turno para tomar el número.
    $mysql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql && (int) $this->db->getVar('SELECT GET_LOCK(?, 10)', [self::CARD_LOCK]) !== 1) throw new \RuntimeException('Se está registrando otro aliado. Intenta de nuevo en unos segundos.');
    try {
      return $this->registerWithCard($input, $data, $consultant, $referrer, $referred, $today, $now);
    } finally {
      if ($mysql) $this->db->getVar('SELECT RELEASE_LOCK(?)', [self::CARD_LOCK]);
    }
  }

  /**
   * @param array<string,mixed> $input @param array<string,mixed> $data @param array{id:string,nombre:string} $consultant
   * @param array<string,mixed>|null $referrer
   * @return array{id:int,tarjeta:int,message:string}
   */
  private function registerWithCard(array $input, array $data, array $consultant, ?array $referrer, bool $referred, string $today, string $now): array
  {
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $card = (int) $this->db->getVar('SELECT COALESCE(MAX(`tarjeta_bienvenida` + 0), 0) FROM `' . $this->table() . '`') + 1;
      $this->db->insert($this->table(), $data + [
        'cct_status' => 'publish', 'cct_author_id' => trim(Auth::employeeId()), 'cct_created' => $now, 'cct_modified' => $now,
        'fecha' => $today, 'empleado' => $consultant['nombre'], 'id_empleado' => $consultant['id'], 'tarjeta_bienvenida' => (string) $card,
        'total_puntos' => '0', 'tiene_tarjeta' => 'No', 'membresia' => 'Bronce', 'activo' => 'Si', 'total_referidos' => '0',
        'referido_por' => $referrer !== null ? (string) $referrer['_ID'] : '', 'tarjeta_referido' => $referrer !== null ? (string) $referrer['tarjeta_bienvenida'] : '',
        'fue_referido' => $referred ? 'Si' : 'No', 'informacion_completa' => 'No', 'interesado_fondo' => (string) $input['desea_fondo'], 'fecha_actividad' => $today,
        'puntos_fondo' => '0', 'tiene_prestamo' => 'No', 'uso_imagen' => 'No', 'pertenece_fondo' => 'No',
      ]);
      $id = (int) $this->db->lastInsertId();
      $points = $referrer !== null ? $this->rewardReferrer($referrer, (int) $today) : 0;
      $pdo->commit();
    } catch (\Throwable $exception) {
      $pdo->rollBack();
      throw $exception;
    }
    $this->notify($id, $card, $data, $consultant, $referrer);
    return ['id' => $id, 'tarjeta' => $card, 'message' => 'Aliado registrado con la tarjeta #' . $card . ($points > 0 ? '. ' . trim((string) $referrer['nombre']) . ' recibió ' . $points . ' puntos por referirlo.' : '.')];
  }

  /**
   * Puntos al aliado que refirió (ClubPphRepository::applyReferralPoints): la base por referido según su membresía.
   * @param array<string,mixed> $referrer
   */
  private function rewardReferrer(array $referrer, int $date): int
  {
    $config = $this->db->getRow('SELECT * FROM `' . $this->table('jet_cct_puntos_pph') . '` ORDER BY `_ID` ASC LIMIT 1');
    if ($config === null) return 0;
    $base = (float) ($config['cantidad_por_referido'] ?? 0);
    $factor = match (trim((string) ($referrer['membresia'] ?? 'Bronce'))) {
      'Plata' => (float) ($config['porcentaje_plata'] ?? 1),
      'Oro' => (float) ($config['porcentaje_oro'] ?? 1),
      'Platino' => (float) ($config['porcentaje_platino'] ?? 1),
      default => 1.0,
    };
    $points = $factor === 1.0 ? (int) $base : (int) ceil($base * $factor);
    $this->db->update($this->table(), ['total_referidos' => (string) ((int) ($referrer['total_referidos'] ?? 0) + 1), 'total_puntos' => (string) ((int) ($referrer['total_puntos'] ?? 0) + $points)], ['_ID' => (int) $referrer['_ID']]);
    if ($points > 0) {
      $this->db->insert($this->table('jet_cct_historial_puntos_pph'), ['fecha' => (string) $date, 'tipo_punto' => 'Referido', 'cantidad' => (string) $points, 'efectivo' => 'Si', 'id_pph' => (string) $referrer['_ID'], 'tarjeta_pph' => (string) $referrer['tarjeta_bienvenida'], 'nombre' => (string) $referrer['nombre']]);
    }
    return $points;
  }

  /**
   * Edita un aliado: sus datos, si está activo, si tiene la tarjeta física, el interés en el fondo y las observaciones.
   * @param array<string,mixed> $input
   */
  public function update(int $id, array $input): string
  {
    $row = $this->find($id);
    if ($row === null) throw new \InvalidArgumentException('El aliado ya no existe.');
    if (!$this->canEdit($row)) throw new \RuntimeException('No tienes permiso para editar este aliado.');
    $yesNo = static fn(string $key): string => (string) ($input[$key] ?? '') === 'Si' ? 'Si' : 'No';
    $consultant = $this->consultant($input, $row);
    $this->db->update($this->table(), $this->validated($input, $id) + [
      'activo' => $yesNo('activo'), 'tiene_tarjeta' => $yesNo('tiene_tarjeta'), 'interesado_fondo' => $yesNo('interesado_fondo'),
      'observaciones' => mb_substr(trim((string) ($input['observaciones'] ?? '')), 0, 1000), 'empleado' => $consultant['nombre'], 'id_empleado' => $consultant['id'],
      'cct_modified' => date('Y-m-d H:i:s'),
    ], ['_ID' => $id]);
    return 'Datos del aliado #' . trim((string) $row['tarjeta_bienvenida']) . ' guardados.';
  }

  /** Agregar al fondo (antes club-pph/controladores/agregar-club.php). */
  public function addToFund(int $id): string
  {
    $row = $this->find($id);
    if ($row === null) throw new \InvalidArgumentException('El aliado ya no existe.');
    if (!$this->canEdit($row)) throw new \RuntimeException('No tienes permiso para cambiar este aliado.');
    if (trim((string) ($row['pertenece_fondo'] ?? '')) === 'Si') throw new \InvalidArgumentException('El aliado ya pertenece al fondo.');
    $this->db->update($this->table(), ['pertenece_fondo' => 'Si', 'interesado_fondo' => 'Si', 'fecha_fondo' => (string) strtotime('today'), 'cct_modified' => date('Y-m-d H:i:s')], ['_ID' => $id]);
    return trim((string) $row['nombre']) . ' ahora pertenece al fondo PPH.';
  }

  // ── Aviso de aliado nuevo ───────────────────────────

  /**
   * Al consultor/a del aliado (si no lo registró él mismo), por correo y WhatsApp, y a los marcados en
   * Configuración › Notificaciones internas › Club PPH por el canal que se eligió allí.
   * @param array<string,string|int> $data
   * @param array{id:string,nombre:string} $consultant
   * @param array<string,mixed>|null $referrer
   */
  private function notify(int $id, int $card, array $data, array $consultant, ?array $referrer): void
  {
    $actorId = trim(Auth::employeeId());
    $actor = trim((string) ($this->employee($actorId)['nombre'] ?? Auth::user())) ?: 'El equipo comercial';
    $internal = new CommercialInternalNotifications($this->db, $this->settings);
    $people = [];
    if ($consultant['id'] !== '' && $consultant['id'] !== $actorId && ($employee = $this->employee($consultant['id'])) !== null) {
      $people[$consultant['id']] = ['id' => $consultant['id'], 'nombre' => trim((string) $employee['nombre']), 'correo' => trim((string) ($employee['correo'] ?? '')), 'celular' => trim((string) ($employee['celular'] ?? '')), 'mail' => true, 'whatsapp' => true];
    }
    $mail = $internal->sends(self::EVENT, 'correo');
    $whatsapp = $internal->sends(self::EVENT, 'whatsapp');
    foreach ($internal->recipients(self::EVENT) as $person) {
      if ($person['id'] !== $actorId) $people[$person['id']] ??= $person + ['mail' => $mail, 'whatsapp' => $whatsapp];
    }
    if ($people === []) return;
    $e = static fn($value): string => EmailTemplate::e((string) $value);
    $line = static fn(string $label, string $value): string => $value === '' ? '' : '<p style="margin:0 0 6px;"><strong>' . $label . ':</strong> ' . $e($value) . '</p>';
    $url = (defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '') . '/?tab=club_pph&pp_q=' . $card;
    $body = '<p>' . $e($actor) . ' registró un aliado nuevo en el Club PPH.</p>'
      . $line('Aliado', (string) $data['nombre']) . $line('Tarjeta', '#' . $card) . $line('Cargo', (string) $data['cargo'])
      . $line('Propiedad horizontal', trim($data['nombre_copropiedad'] . ' · ' . $data['barrio_copropiedad'], ' ·')) . $line('Teléfono', '+' . $data['indicativo'] . ' ' . $data['telefono'])
      . $line('Consultor/a', $consultant['nombre']) . ($referrer !== null ? $line('Referido por', trim((string) $referrer['nombre']) . ' (tarjeta #' . trim((string) $referrer['tarjeta_bienvenida']) . ')') : '')
      . '<p style="margin:14px 0 0;"><strong>Construimos confianza, protegemos su patrimonio.</strong></p>';
    $html = str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render('Nuevo aliado del Club PPH', $body . '<div style="text-align:center;">' . EmailTemplate::buttons([['url' => $url, 'label' => 'Ver en el Club PPH']]) . '</div>'));
    $subject = 'Nuevo aliado del Club PPH · tarjeta #' . $card;
    // Un solo correo: el consultor/a (si va) como destinatario y los marcados en copia.
    $mails = array_values(array_filter(array_map(static fn(array $person): string => $person['mail'] ? $person['correo'] : '', $people), static fn(string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false));
    if ($mails !== []) {
      try { ($this->enqueue)($mails, $subject, $html, ['source_module' => 'club-pph', 'provider' => 'email_smtp', 'dedupe_key' => 'club-pph:registro:' . $id]); }
      catch (\Throwable $exception) { error_log('[club-pph:correo] ' . $exception->getMessage()); }
    }
    foreach ($people as $person) {
      $phone = $person['whatsapp'] ? CommercialCallsNotifier::phone($person['celular'], '57') : '';
      if ($phone === '') continue;
      $values = [trim((string) strtok($person['nombre'], ' ')) ?: 'equipo', (string) $data['nombre'], (string) $card, (string) $data['nombre_copropiedad'] !== '' ? (string) $data['nombre_copropiedad'] : 'No aplica (' . $data['cargo'] . ')', $actor];
      $components = [
        ['type' => 'body', 'parameters' => array_map(static fn(string $value): array => ['type' => 'text', 'text' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, 180) ?: '-'], $values)],
        ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => (string) $card]]],
      ];
      try { ($this->whatsapp)($phone, self::TEMPLATE_STAFF, $components, ['source_module' => 'club-pph-whatsapp', 'dedupe_key' => 'club-pph:registro:' . $id . ':whatsapp:' . $person['id'], 'priority' => 100, 'template_language' => CommercialCallsNotifier::TEMPLATE_LANGUAGE]); }
      catch (\Throwable $exception) { error_log('[club-pph:whatsapp] ' . $exception->getMessage()); }
    }
  }
}
