<?php

declare(strict_types=1);

namespace SCM\Commercial;

use PDO;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Support\EmailTemplate;

final class CommercialPropertyEntryService
{
  /** Evento de Notificaciones internas que recibe la copia del inmueble ingresado desde una tarea. */
  public const INTERNAL_EVENT = 'inmueble_ingresado';
  private array $columns = [];
  private ?array $catalogs = null;

  public function __construct(private Database $db, private CommercialAccessPolicy $policy, private array $config = []) {}

  /** @var array<string,array{0:string,1:string}> Lo que cambió en el último writeProperty (PropertyChangeLog::diff). */
  private array $lastChanges = [];

  /** @return array<string,array{0:string,1:string}> */
  public function lastChanges(): array
  {
    return $this->lastChanges;
  }

  /** Terreno ofrecido y datos por tipo, si a esta persona ya le salen (ModuleActivation::PROPERTY_DATA). */
  public function typeData(): ?PropertyData\PropertyTypeData
  {
    return !empty($this->config['datos_tipo']) ? new PropertyData\PropertyTypeData($this->db) : null;
  }

  /** Excepciones de precio (en prueba): el paso del valor por m² explica el cálculo y también sale al actualizar. */
  public function priceExceptions(): bool
  {
    return !empty($this->config['excepciones_precio']);
  }

  /** Avisos de datos que no cuadran, si a esta persona ya le salen (ModuleActivation::PROPERTY_CHECKS). */
  public function checks(): ?PropertyChecks\PropertyChecksService
  {
    return !empty($this->config['avisos_formulario']) ? new PropertyChecks\PropertyChecksService($this->db, $this) : null;
  }

  /** Lo que ya se sabe del terreno y de los datos del tipo, para el formulario. @return array{0:array<string,mixed>,1:array<string,array<string,mixed>>} */
  public function typeDataSaved(int $code): array
  {
    $data = $this->typeData();
    $property = $data === null || $code <= 0 ? null : \SCM\Support\PropertyIdentity::find($this->db, $code);
    if ($data === null || $property === null) return [[], []];
    $land = $data->landRows([(string) $code])[(string) $code] ?? [];
    return [PropertyData\LandState::resolve(\SCM\Commercial\Tools\MarketStatsService::number($property['area_terreno'] ?? '') ?: null, PropertyData\PropertyTypeData::prices($property), $land), $data->values([(string) $code])[(string) $code] ?? []];
  }

  /**
   * Nombres visibles de los campos: los del export de JetFormBuilder vienen sin tildes, con "Ticket" y etiquetas
   * repetidas ("Inicio"/"Final"). Se corrigen aquí (no en el JSON, que regenera tools/import-property-entry-form.cjs).
   */
  public const LABELS = [
    'tipo_captacion'=>'Tipo de captación', 'codigo_anterior'=>'Código anterior', 'id_ticket'=>'Tarea',
    'titulo'=>'Título', 'descripcion'=>'Descripción', 'destinacion'=>'Destinación',
    'area_construida'=>'Área construida (m²)', 'area_terreno'=>'Área del terreno (m²)', 'tiene_deposito'=>'¿Tiene depósito?',
    'habitaciones'=>'Habitaciones', 'banos'=>'Baños', 'parqueaderos'=>'Parqueaderos', 'piso'=>'Piso',
    'precio_arriendo'=>'Precio de arriendo', 'precio_venta'=>'Precio de venta', 'precio_administracion'=>'Precio de administración',
    'ano_construccion'=>'Año de construcción', 'avaluo_catastral'=>'Avalúo catastral', 'fecha_avaluo'=>'Fecha del avalúo',
    'matricula_inmobiliaria'=>'Matrícula inmobiliaria',
    'pais'=>'País', 'direccion_completa'=>'Dirección completa', 'direccion_fisica'=>'Dirección física', 'codigo_postal'=>'Código postal',
    'tipo_apartamento'=>'Tipo de apartamento',
    'horario-mudanza-inicio-1'=>'Mudanzas: inicio de la franja 1', 'horario-mudanza-final-1'=>'Mudanzas: fin de la franja 1',
    'horario-mudanza-inicio-2_copy'=>'Mudanzas: inicio de la franja 2', 'horario-mudanza-final-2'=>'Mudanzas: fin de la franja 2',
    'horario-mudanza-inicio-sabado'=>'Mudanzas: inicio el sábado', 'horario-mudanza-final-sabado'=>'Mudanzas: fin el sábado',
    'horario-zonas-inicio'=>'Zonas comunes: inicio', 'horario-zonas-final'=>'Zonas comunes: fin',
    'horario-gym-inicio'=>'Gimnasio: inicio', 'horario-gym-final'=>'Gimnasio: fin',
    'horario-piscina-inicio'=>'Piscina: inicio', 'horario-piscina-final'=>'Piscina: fin',
    'horario-canchas-inicio'=>'Canchas: inicio', 'horario-canchas-final'=>'Canchas: fin',
    'ubicacion_llaves'=>'Ubicación de las llaves', 'contacto_llaves'=>'Persona que tiene las llaves', 'telefono_llaves'=>'Teléfono de esa persona',
    'donde_llaves'=>'¿Dónde se encuentran las llaves?',
    'datos_adicionales_per'=>'Información adicional', 'tipo_vehiculo_per'=>'Tipo de vehículo', 'tipo_embarcacion_per'=>'Tipo de embarcación',
    'tipo_tecnologia_per'=>'Tipo de tecnología',
  ];

  /** Títulos visibles de las secciones del export (se conservan los originales en el JSON). */
  public const SECTIONS = [
    'Describe el inmueble'=>'Título y descripción', 'Cuéntanos sobre el inmueble'=>'Oferta y tipo de inmueble',
    'Algunos Detalles de tu inmueble'=>'Características del inmueble', 'zonas sociales'=>'Zonas sociales',
    'Datos de llamada'=>'Llaves del inmueble',
  ];

  /** Búsqueda y registro de la copropiedad (propiedad horizontal). */
  public function buildings(): CommercialPropertyBuildingService
  {
    return new CommercialPropertyBuildingService($this->db, $this);
  }

  /**
   * Otros inmuebles con la misma referencia catastral (sin espacios, puntos ni guiones), sin contar el código que se
   * está completando: el formulario avisa para no registrar dos veces el mismo inmueble.
   * @return list<array{codigo:string,estado:string,direccion:string,barrio:string}>
   */
  public function cadastralMatches(int $taskId, string $reference, int $exceptCode = 0): array
  {
    $this->task($taskId);
    $key = (string) preg_replace('/[\s.\-]+/', '', mb_strtoupper(trim(mb_substr($reference, 0, 60))));
    if (strlen($key) < 5) return [];
    $rows = $this->db->getResults('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE REPLACE(REPLACE(REPLACE(UPPER(referencia_catastral), \' \', \'\'), \'.\', \'\'), \'-\', \'\') = ? AND codigo <> ? LIMIT 5', [$key, (string) $exceptCode]);
    return array_map(static fn(array $row): array => ['codigo'=>(string) $row['codigo'], 'estado'=>trim((string) ($row['estado'] ?? '')), 'direccion'=>trim((string) ($row['direccion'] ?? $row['direccion_completa'] ?? '')), 'barrio'=>trim((string) ($row['barrio'] ?? ''))], $rows);
  }

  /** Precios y avalúo: se escriben con separador de miles y se guardan solo con dígitos. */
  public const MONEY = ['precio_arriendo', 'precio_venta', 'precio_administracion', 'avaluo_catastral'];

  /** Avalúo catastral ya sin separadores de miles: solo dígitos (con decimales opcionales) y mayor que 0. */
  public static function validAppraisal(string $value): bool
  {
    return preg_match('/^\d+(\.\d+)?$/D', $value) === 1 && (float) $value > 0;
  }
  /** Metas del post con la fecha (timestamp) del último cambio del precio (arriendo o venta) y del avalúo catastral. */
  public const PRICE_CHANGED_META = 'fecha-cambio-precio';
  public const APPRAISAL_CHANGED_META = 'fecha-cambio-avaluo';

  /** Campos de la copropiedad que se repiten en todos sus inmuebles: zonas sociales y horarios. */
  public const BUILDING_FIELDS = ['zonas_sociales', 'horario-mudanza-inicio-1', 'horario-mudanza-final-1', 'horario-mudanza-inicio-2_copy', 'horario-mudanza-final-2',
    'horario-mudanza-inicio-sabado', 'horario-mudanza-final-sabado', 'horario-zonas-inicio', 'horario-zonas-final', 'horario-gym-inicio', 'horario-gym-final',
    'horario-piscina-inicio', 'horario-piscina-final', 'horario-canchas-inicio', 'horario-canchas-final'];

  /**
   * Horarios que se guardan en la copropiedad (wp_jet_cct_copropiedades): campo del formulario => columna. Las columnas
   * se crean con bin/add-building-schedule-fields.php; mientras no existan, los horarios salen del último inmueble.
   */
  public const BUILDING_SCHEDULES = [
    'horario-mudanza-inicio-1'=>'horario_mudanza_inicio_1', 'horario-mudanza-final-1'=>'horario_mudanza_final_1',
    'horario-mudanza-inicio-2_copy'=>'horario_mudanza_inicio_2', 'horario-mudanza-final-2'=>'horario_mudanza_final_2',
    'horario-mudanza-inicio-sabado'=>'horario_mudanza_inicio_sabado', 'horario-mudanza-final-sabado'=>'horario_mudanza_final_sabado',
    'horario-zonas-inicio'=>'horario_zonas_inicio', 'horario-zonas-final'=>'horario_zonas_final',
    'horario-gym-inicio'=>'horario_gym_inicio', 'horario-gym-final'=>'horario_gym_final',
    'horario-piscina-inicio'=>'horario_piscina_inicio', 'horario-piscina-final'=>'horario_piscina_final',
    'horario-canchas-inicio'=>'horario_canchas_inicio', 'horario-canchas-final'=>'horario_canchas_final',
  ];

  /** Horarios habituales de las copropiedades en Colombia: llenan lo que la copropiedad todavía no tiene. */
  public const DEFAULT_SCHEDULES = [
    'horario-mudanza-inicio-1'=>'08:00', 'horario-mudanza-final-1'=>'12:00', 'horario-mudanza-inicio-2_copy'=>'14:00', 'horario-mudanza-final-2'=>'17:00',
    'horario-mudanza-inicio-sabado'=>'08:00', 'horario-mudanza-final-sabado'=>'12:00', 'horario-zonas-inicio'=>'08:00', 'horario-zonas-final'=>'22:00',
    'horario-gym-inicio'=>'05:00', 'horario-gym-final'=>'22:00', 'horario-piscina-inicio'=>'09:00', 'horario-piscina-final'=>'19:00',
    'horario-canchas-inicio'=>'07:00', 'horario-canchas-final'=>'21:00',
  ];

  /**
   * Lo que ya se sabe de la copropiedad para llenar el formulario: los horarios guardados en la copropiedad; si no los
   * tiene, los del último inmueble registrado con ella (enlazado por id_copropiedad o, en los anteriores, con el mismo
   * nombre del conjunto), que también da las zonas sociales; y lo que falte, con los horarios habituales.
   * @return array{source:string,values:array<string,string|list<string>>,message:string}
   */
  public function buildingProfile(int $taskId, int $buildingId, int $exceptCode = 0): array
  {
    $this->task($taskId);
    $building = $this->buildings()->find($buildingId);
    if ($building === null) throw new \InvalidArgumentException('No se encontró la copropiedad.');
    $values = []; $sources = [];
    $row = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_copropiedades') . '` WHERE `_ID` = ? LIMIT 1', [$buildingId]) ?: [];
    foreach (self::BUILDING_SCHEDULES as $field => $column) if (($time = self::time((string) ($row[$column] ?? ''))) !== '') $values[$field] = $time;
    if ($values !== []) $sources[] = 'los horarios guardados en ' . $building['nombre'];
    $meta = $this->db->table('postmeta');
    $posts = array_map('intval', $this->db->getCol('SELECT post_id FROM `' . $meta . '` WHERE meta_key=? AND meta_value=? AND post_id<>? ORDER BY post_id DESC LIMIT 10', ['id_copropiedad', (string) $buildingId, $exceptCode]));
    if ($posts === [] && $building['nombre'] !== '') {
      $posts = array_map('intval', $this->db->getCol('SELECT post_id FROM `' . $meta . '` WHERE meta_key=? AND LOWER(TRIM(meta_value))=? AND post_id<>? ORDER BY post_id DESC LIMIT 10', [self::definition()['post_map']['nombre_del_conjunto'] ?? 'nombre-conjuto', mb_strtolower(trim($building['nombre'])), $exceptCode]));
    }
    $postMap = self::definition()['post_map']; $options = $this->options(); $source = '';
    foreach ($posts as $post) {
      $found = [];
      foreach (self::BUILDING_FIELDS as $field) {
        $raw = $this->meta($post, (string) ($postMap[$field] ?? $field));
        if ($field === 'zonas_sociales') {
          $allowed = array_column($options['zonas_sociales'] ?? [], 'value');
          $list = array_values(array_unique(array_filter(self::featureValues($raw), static fn(string $value): bool => in_array($value, $allowed, true))));
          if ($list !== []) $found[$field] = $list;
        } elseif (($time = self::time($raw)) !== '') {
          $found[$field] = $time;
        }
      }
      if ($found === []) continue;
      // Lo guardado en la copropiedad manda sobre el inmueble anterior; de este se toma lo que falte.
      $added = array_diff_key($found, $values);
      $values += $added;
      if ($added !== []) {
        $source = 'inmueble #' . $post;
        $sources[] = (isset($added['zonas_sociales']) ? 'las zonas sociales' . (count($added) > 1 ? ' y los horarios' : '') : 'los horarios') . ' del inmueble #' . $post;
      }
      break;
    }
    $defaults = array_diff_key(self::DEFAULT_SCHEDULES, $values);
    $values += $defaults;
    if ($defaults !== []) $sources[] = 'los horarios habituales de una copropiedad' . (count($defaults) < count(self::DEFAULT_SCHEDULES) ? ' en lo que faltaba' : '');
    $last = (string) array_pop($sources);
    $message = 'Llenamos ' . ($sources !== [] ? implode(', ', $sources) . ' y ' : '') . $last . '. Revísalos y ajústalos si son distintos: al guardar el inmueble quedan en la copropiedad.';
    return ['source'=>$source, 'values'=>$values, 'message'=>$message];
  }

  /** Hora HH:MM válida (de "08:00" o "08:00:00"), o vacío. */
  private static function time(string $raw): string
  {
    $time = substr(trim($raw), 0, 5);
    return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) ? $time : '';
  }

  /**
   * Los horarios del inmueble quedan en su copropiedad (los que se llenaron; los vacíos no borran lo guardado), para
   * que el siguiente inmueble del conjunto los traiga. Solo las columnas que existan (bin/add-building-schedule-fields.php).
   * @param array<string,mixed> $data
   */
  private function saveBuildingSchedules(array $data, string $now): void
  {
    if (($data['id_copropiedad'] ?? '') === '') return;
    $columns = $this->columns('jet_cct_copropiedades'); $row = [];
    foreach (self::BUILDING_SCHEDULES as $field => $column) if (in_array($column, $columns, true) && ($time = self::time((string) ($data[$field] ?? ''))) !== '') $row[$column] = $time;
    if ($row === []) return;
    if (in_array('cct_modified', $columns, true)) $row['cct_modified'] = $now;
    $this->update('jet_cct_copropiedades', $row, ['_ID'=>(int) $data['id_copropiedad']]);
  }

  /** Copropiedad que ya tiene el código adelantado (para abrir el formulario con ella). */
  public function draftBuilding(int $code): int
  {
    return $code > 0 ? (int) $this->meta($code, 'id_copropiedad') : 0;
  }

  /** Búsqueda y registro del propietario del formulario. */
  public function owners(): CommercialPropertyOwnerService
  {
    return new CommercialPropertyOwnerService($this->db, $this);
  }

  public static function definition(): array
  {
    static $definition;
    if ($definition !== null) return $definition;
    $definition = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/forms/property-entry.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach ($definition['fields'] as &$field) {
      $field['label'] = self::LABELS[$field['name']] ?? $field['label'];
      $field['section'] = self::SECTIONS[$field['section']] ?? $field['section'];
    }
    unset($field);
    return $definition;
  }

  /**
   * Editar, actualizar y publicar usan el mismo formulario de ingreso sobre un inmueble que ya existe (formularios
   * "Editar inmueble", "Actualizar inmueble" y "Publicar inmueble" de JetFormBuilder). Editar y publicar son de
   * inmuebles en borrador; actualizar, de los públicos. Desde el listado de Inmuebles cada una pide su permiso.
   */
  public const OPERATIONS = [
    'editar' => ['action'=>'inmueble_editar', 'verb'=>'editar', 'draft'=>true],
    'actualizar' => ['action'=>'inmueble_actualizar', 'verb'=>'actualizar', 'draft'=>false],
    'publicar' => ['action'=>'inmueble_publicar', 'verb'=>'publicar', 'draft'=>true],
  ];
  public const PUBLISHED_STATES = ['Publico', 'Público', 'Publicado'];

  /**
   * ¿Se puede publicar un inmueble en este estado? Los borradores (primera publicación) y los no públicos (arrendado,
   * vendido, desistido…), que se vuelven a publicar cuando quedan disponibles otra vez. Un público ya está publicado.
   */
  public static function canPublishState(string $state): bool
  {
    $state = trim($state);
    return $state === '' || self::isDraftState($state) || self::isRepublishState($state);
  }

  /**
   * Inmuebles que ya estuvieron publicados y esperan volver a promoción: «Por publicar» es el que deja el panel inmobiliario
   * al recibir un inmueble (acta de recibo sin cesión). Sale en Inmuebles › Pendientes por publicar, donde se publica de
   * nuevo o se le cambia el estado (por ejemplo, No publicar).
   */
  public const REPUBLISH_PENDING_STATES = ['Por publicar'];

  /** Estado no público o por volver a publicar: publicarlo es volver a publicarlo (su tarea de captación ya se cerró la primera vez). */
  public static function isRepublishState(string $state): bool
  {
    return in_array(trim($state), CommercialPropertiesRepository::STATUSES_NON_PUBLIC, true) || in_array(trim($state), self::REPUBLISH_PENDING_STATES, true);
  }

  /**
   * Formulario abierto desde el listado de Inmuebles (sin tarea): el código y la operación llegan en cada petición del
   * formulario (y de sus buscadores y fotos) y el controlador los pasa como property_scope. Nunca reemplaza una tarea.
   * @param array<string,mixed> $input
   * @return array{property_scope?:array{code:int,operation:string}}
   */
  public static function scopeFromInput(array $input): array
  {
    if ((int) ($input['ticket_pk'] ?? 0) > 0) return [];
    $operation = is_string($input['operacion'] ?? null) ? $input['operacion'] : '';
    $code = (int) filter_var($input['codigo_operacion'] ?? 0, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'default'=>0]]);
    return isset(self::OPERATIONS[$operation]) && $code > 0 ? ['property_scope'=>['code'=>$code,'operation'=>$operation]] : [];
  }

  /** @return array{code:int,operation:string}|array{} */
  public function scope(): array
  {
    $scope = $this->config['property_scope'] ?? null;
    return is_array($scope) && isset(self::OPERATIONS[$scope['operation'] ?? '']) && (int) ($scope['code'] ?? 0) > 0 ? ['code'=>(int) $scope['code'], 'operation'=>(string) $scope['operation']] : [];
  }

  /**
   * El inmueble sobre el que se edita, actualiza o publica, con los permisos validados: desde una tarea (solo editar),
   * el de la tarea; desde el listado, el permiso de la operación y, sin alcance de todo el equipo, solo los propios.
   * $authorized: publicar al autorizar gerencia un precio por m² atípico: basta inmueble_precio_atipico, aunque no tenga
   * inmueble_publicar (publish() exige igual la autorización de esa revisión para ese mismo precio y área).
   * @return array{post:array<string,mixed>,cct:array<string,mixed>,state:string,assigned:string,task:?array<string,mixed>,task_id:int}
   */
  public function operationProperty(string $operation, int $code, int $taskId = 0, bool $authorized = false): array
  {
    $config = self::OPERATIONS[$operation] ?? null;
    if ($config === null) throw new \InvalidArgumentException('Operación del inmueble inválida.');
    $task = null;
    if ($authorized && $operation === 'publicar' && $taskId === 0) {
      if (!$this->policy->canView('inmuebles') || !$this->policy->canAct('inmueble_precio_atipico')) throw new CommercialSignAccessDenied('No tienes permiso para autorizar precios atípicos.');
    } elseif ($taskId > 0) {
      if ($operation !== 'editar') throw new CommercialSignAccessDenied('Desde la tarea solo se edita el inmueble.');
      $task = $this->task($taskId);
      if ($this->linkedCode($task) !== $code) throw new CommercialSignAccessDenied('El inmueble no pertenece a esta tarea.');
    } elseif (!$this->policy->canView('inmuebles') || !$this->policy->canAct($config['action'])) {
      throw new CommercialSignAccessDenied('No tienes permiso para ' . $config['verb'] . ' inmuebles.');
    }
    $post = $code > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table('posts') . '` WHERE ID=? AND post_type=? AND post_status<>?' . $this->lock(), [$code,'inmuebles','trash']) : null;
    if (!$post) throw new \InvalidArgumentException('No se encontró el inmueble #' . $code . '.');
    $cct = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo=? LIMIT 1' . $this->lock(), [$code]) ?? [];
    $state = trim($this->meta($code, 'estado')) ?: trim((string) ($cct['estado'] ?? ''));
    $valid = $operation === 'publicar' ? self::canPublishState($state) : ($config['draft'] ? ($state === '' || self::isDraftState($state)) : in_array($state, self::PUBLISHED_STATES, true));
    if (!$valid) throw new \InvalidArgumentException($operation === 'publicar' ? 'Solo se publican inmuebles en borrador o no públicos: el #' . $code . ' está en "' . $state . '".' : ($config['draft'] ? 'Solo se editan inmuebles en borrador: el #' . $code . ' está en "' . $state . '".' : 'Solo se actualizan inmuebles públicos: el #' . $code . ' está en "' . ($state ?: 'sin estado') . '".'));
    $assigned = trim($this->meta($code, 'id_empleado')) ?: trim((string) ($cct['id_funcionario'] ?? $post['post_author'] ?? ''));
    // Con el permiso de la operación, cualquier inmueble (no solo los propios); el consultor/a no cambia (solo con Transferir).
    $linkedTask = $taskId > 0 ? $taskId : $this->linkedTask($code);
    return ['post'=>$post, 'cct'=>$cct, 'state'=>$state, 'assigned'=>$assigned, 'task'=>$task, 'task_id'=>$linkedTask];
  }

  /** Tarea con la que se ingresó el inmueble (0 si no tiene). */
  public function linkedTask(int $code): int
  {
    $raw = trim($this->meta($code, 'id-ticket')) ?: trim((string) $this->db->getVar('SELECT id_ticket FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo=? LIMIT 1', [$code]));
    return ctype_digit($raw) ? (int) $raw : 0;
  }

  /** ¿Ya se ingresó la información del inmueble? Un código adelantado recién reservado aún no tiene tipo de inmueble. */
  public function isEntered(int $code): bool
  {
    return $code > 0 && trim((string) $this->db->getVar('SELECT tipo_inmueble FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo=? LIMIT 1', [$code])) !== '';
  }

  /**
   * Todo lo guardado del inmueble con los nombres de los campos del formulario (lo inverso de post_map y cct_map):
   * el metadato del post; si no está, la columna del CCT; los tipos (oferta, inmueble, destinación) de sus términos.
   * @return array<string,string|list<string>>
   */
  public function savedValues(int $code): array
  {
    if ($code <= 0) return [];
    $definition = self::definition();
    $meta = [];
    foreach ($this->db->getResults('SELECT meta_key, meta_value FROM `' . $this->db->table('postmeta') . '` WHERE post_id=? ORDER BY meta_id', [$code]) as $row) $meta[(string) $row['meta_key']] = (string) $row['meta_value'];
    $cct = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo=? LIMIT 1', [$code]) ?? [];
    $title = (string) $this->db->getVar('SELECT post_title FROM `' . $this->db->table('posts') . '` WHERE ID=?', [$code]);
    $values = [];
    foreach ($definition['fields'] as $field) {
      $name = $field['name']; $key = (string) ($definition['post_map'][$name] ?? '');
      if (in_array($field['type'], ['media'], true) || in_array($name, ['id_ticket','presenta-aviso'], true)) continue;
      if ($key === 'post_title') $raw = str_starts_with($title, 'Código adelantado') ? '' : $title;
      elseif (str_starts_with($key, 'jet_tax__')) $raw = (string) $this->db->getVar('SELECT tt.term_id FROM `' . $this->db->table('term_relationships') . '` r JOIN `' . $this->db->table('term_taxonomy') . '` tt ON tt.term_taxonomy_id=r.term_taxonomy_id WHERE r.object_id=? AND tt.taxonomy=? LIMIT 1', [$code, $field['taxonomy']]);
      elseif ($key !== '' && $key !== 'ID' && isset($meta[$key]) && $meta[$key] !== '') $raw = $meta[$key];
      elseif ($name === 'id_propietario') $raw = $meta['id_propietario'] ?? (string) ($cct['id_propietario'] ?? '');
      // El aliado PPH se guarda solo como metadato del post (id_pph): sin esto, editar o publicar de nuevo lo pedía otra vez.
      elseif ($name === 'id_pph') $raw = $meta['id_pph'] ?? '';
      else { $column = (string) ($definition['cct_map'][$name] ?? ''); $raw = $column !== '' && $column !== '_ID' ? (string) ($cct[$column] ?? '') : ''; }
      $decoded = @unserialize($raw, ['allowed_classes'=>false]);
      $list = is_array($decoded) ? array_values(array_filter(array_map(static fn($item): string => is_scalar($item) ? trim((string) $item) : '', $decoded), static fn(string $item): bool => $item !== '')) : null;
      if (self::multiple($field)) $values[$name] = array_values(array_unique($list ?? self::featureValues($raw)));
      else $values[$name] = $list !== null ? (string) ($list[0] ?? '') : trim($raw);
      if (in_array($field['type'], ['time'], true)) $values[$name] = substr((string) $values[$name], 0, 5);
    }
    return $values;
  }

  /** Tarea de la herramienta: ingresar el inmueble (ingresar_inmueble) o su multimedia (inmueble_multimedia). */
  public function task(int $id, string $action = 'ingresar_inmueble'): array
  {
    // Desde el listado de Inmuebles no hay tarea: el inmueble del formulario hace sus veces (permiso de la operación).
    if ($id <= 0 && ($scope = $this->scope()) !== []) {
      $property = $this->operationProperty($scope['operation'], $scope['code']);
      return ['_ID'=>0, 'id_inmueble'=>(string) $scope['code'], 'id_inmueble_data'=>(int) ($property['cct']['_ID'] ?? 0), 'id_propietario'=>(string) ($property['cct']['id_propietario'] ?? ''), 'medio'=>'', 'asunto'=>''];
    }
    if (!$this->policy->canAct('ver_ticket') || !$this->policy->canAct($action)) throw new CommercialSignAccessDenied($action === 'inmueble_multimedia' ? 'No tienes permiso para la multimedia del inmueble.' : 'No tienes permiso para ingresar inmuebles desde las tareas.');
    $task = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE _ID = ?' . $this->lock(), [$id]);
    if (!$task) throw new \InvalidArgumentException('No se encontró la tarea.');
    $repository = new CommercialTicketsRepository($this->db);
    if (!$this->policy->canSeeAllTasks() && !$repository->ticketMatchesEmployeeFilter($id, $repository->currentEmployeeTicketFilter())) throw new CommercialSignAccessDenied('Esta tarea no está asignada a tu usuario.');
    return $task;
  }

  private function decode($raw): array
  {
    $value = @unserialize((string) $raw, ['allowed_classes'=>false]);
    return is_array($value) ? $value : [];
  }

  private function columns(string $name): array
  {
    if (!isset($this->columns[$name])) {
      $table = $this->db->table($name);
      $this->columns[$name] = $this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? array_column($this->db->getResults('PRAGMA table_info(`' . $table . '`)'), 'name')
        : $this->db->getCol('SHOW COLUMNS FROM `' . $table . '`');
    }
    return $this->columns[$name];
  }

  public function options(): array
  {
    if ($this->catalogs !== null) return $this->catalogs;
    $this->catalogs = [];
    $definitions = [];
    $ids = [];
    foreach (self::definition()['fields'] as $field) {
      if ($field['source'] === 'glossary') $ids[] = $field['glossary'];
      if ($field['source'] === 'generate') $ids[] = (int) explode('|', $field['query'])[0];
    }
    $ids = array_values(array_unique($ids));
    foreach ($this->db->getResults('SELECT id,status,args,meta_fields FROM `' . $this->db->table('jet_post_types') . '` WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $row) $definitions[(int) $row['id']] = $row;
    foreach (self::definition()['fields'] as $field) {
      $choices = [];
      if ($field['source'] === 'glossary') {
        $definition = $definitions[$field['glossary']] ?? [];
        if (($definition['status'] ?? '') === 'glossary') {
          foreach ($this->decode($definition['meta_fields']) as $item) if (is_array($item) && is_scalar($item['value'] ?? null) && is_scalar($item['label'] ?? $item['value'])) $choices[] = ['value'=>(string) $item['value'],'label'=>(string) ($item['label'] ?? $item['value'])];
        }
      } elseif ($field['source'] === 'terms') {
        $choices = $this->db->getResults('SELECT CAST(t.term_id AS CHAR) AS value,t.name AS label FROM `' . $this->db->table('terms') . '` t JOIN `' . $this->db->table('term_taxonomy') . '` tt ON tt.term_id=t.term_id WHERE tt.taxonomy=? ORDER BY t.name', [$field['taxonomy']]);
      } elseif ($field['source'] === 'generate' && $field['name'] === 'id_propietario') {
        // Propietarios: no se cargan todos (son miles); se buscan o se registran (CommercialPropertyOwnerService).
        $choices = [];
      } elseif ($field['source'] === 'generate') {
        [$query, $valueColumn, $labelColumn] = explode('|', $field['query']);
        $definition = $definitions[(int) $query] ?? [];
        $args = $this->decode($definition['args'] ?? '');
        $cct = $args['custom-content-type'] ?? [];
        $name = (string) ($cct['content_type'] ?? '');
        if (($definition['status'] ?? '') === 'query' && preg_match('/^[a-z_]+$/D', $name) && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $valueColumn) && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $labelColumn)) {
          $columns = $this->columns('jet_cct_' . $name);
          if (in_array($valueColumn, $columns, true) && in_array($labelColumn, $columns, true)) {
            $extra = in_array($field['name'], ['pais','departamento','ciudad','barrio'], true) ? array_values(array_intersect(['pais','departamento','ciudad','ruta_asignada','latitud','longitud','codigo_postal'], $columns)) : [];
            $select = '`' . $valueColumn . '` AS value, `' . $labelColumn . '` AS label' . ($extra ? ', `' . implode('`,`', $extra) . '`' : '');
            $where = []; $params = [];
            foreach ($cct['args'] ?? [] as $filter) {
              if (($filter['operator'] ?? '') !== '=' || !in_array($filter['field'] ?? '', $columns, true) || !is_scalar($filter['value'] ?? null) || str_contains((string) $filter['value'], '%')) continue;
              $where[] = '`' . $filter['field'] . '` = ?'; $params[] = $filter['value'];
            }
            $choices = $this->db->getResults('SELECT ' . $select . ' FROM `' . $this->db->table('jet_cct_' . $name) . '`' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY `' . $labelColumn . '`', $params);
          }
        }
      }
      if ($field['source'] !== '') $this->catalogs[$field['name']] = array_map(static fn(array $choice): array => array_merge($choice, ['value'=>(string) $choice['value'], 'label'=>(string) $choice['label']]), $choices);
    }
    // Casi todos los inmuebles son de Cartagena: Colombia, Bolívar y Cartagena van de primeros en su lista.
    foreach (['pais'=>'colombia', 'departamento'=>'bolivar', 'ciudad'=>'cartagena'] as $name => $first) {
      if (!isset($this->catalogs[$name])) continue;
      $starts = static fn(array $choice): bool => str_starts_with(strtr(mb_strtolower(trim($choice['label'])), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u']), $first);
      usort($this->catalogs[$name], static fn(array $a, array $b): int => (int) $starts($b) <=> (int) $starts($a));
    }
    return $this->catalogs;
  }

  /** Mínimo de inmuebles parecidos (mismo barrio y tipo) para decir que una característica interna o externa es común. */
  public const SIMILAR_MIN = 3;

  /**
   * Características comunes en el barrio, cada grupo con su fuente:
   * - alrededores: son del barrio; comunes = las que tiene al menos la mitad de sus inmuebles (se marcan solas).
   * - interiores y exteriores: son de cada inmueble; solo se dicen comunes en los del mismo tipo (al menos la mitad de
   *   SIMILAR_MIN o más) y nunca se marcan solas: son una pista.
   * - zonas sociales: son de la copropiedad (buildingProfile), no del barrio: aquí no se sugieren.
   * groups: cuántos inmuebles tienen cada característica (para la IA y las pruebas); common: las comunes por grupo.
   * @param array<string,mixed> $input barrio, ciudad, pais y, si ya se eligió, tipo_inmueble.
   */
  public function neighborhoodSuggestions(int $taskId, array $input): array
  {
    $this->task($taskId);
    $neighborhood = null;
    foreach ($this->options()['barrio'] ?? [] as $choice) {
      if ($choice['value'] === ($input['barrio'] ?? '') && ($choice['ciudad'] ?? '') === ($input['ciudad'] ?? '') && ($choice['pais'] ?? '') === ($input['pais'] ?? '')) { $neighborhood = $choice; break; }
    }
    if (!$neighborhood) throw new \InvalidArgumentException('Selecciona un barrio válido con su ciudad y país.');
    $columns = $this->columns('jet_cct_inmuebles');
    $where = 'barrio=? AND ciudad=?'; $args = [$neighborhood['value'],$neighborhood['ciudad']];
    if (in_array('pais', $columns, true)) { $where .= ' AND pais=?'; $args[] = $neighborhood['pais']; }
    $typeColumn = in_array('tipo_inmueble', $columns, true) ? ',tipo_inmueble' : '';
    $rows = $this->db->getResults('SELECT interiores,exteriores,alrededores,zonas_sociales' . $typeColumn . ' FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE ' . $where . ' ORDER BY _ID DESC LIMIT 200', $args);
    // Tipo elegido en el formulario (término) → su nombre, que es lo que guarda la tabla de inmuebles.
    $type = '';
    foreach ($this->options()['tipo_inmueble'] ?? [] as $choice) if ($choice['value'] === (string) (is_scalar($input['tipo_inmueble'] ?? null) ? $input['tipo_inmueble'] : '')) $type = $choice['label'];
    $similar = $type === '' ? [] : array_values(array_filter($rows, static fn(array $row): bool => CommercialPropertyNeighborhoodService::normalize((string) ($row['tipo_inmueble'] ?? '')) === CommercialPropertyNeighborhoodService::normalize($type)));
    $groups = []; $withValues = []; $common = [];
    foreach (['interiores','exteriores','alrededores','zonas_sociales'] as $field) {
      $source = $field === 'alrededores' ? $rows : ($field === 'zonas_sociales' ? [] : $similar);
      $counts = []; $allowed = array_column($this->options()[$field] ?? [], 'value'); $withValues[$field] = 0;
      foreach ($source as $row) {
        $found = array_values(array_filter(array_unique(self::featureValues($row[$field] ?? '')), static fn(string $value): bool => in_array($value, $allowed, true)));
        if ($found !== []) $withValues[$field]++;
        foreach ($found as $value) $counts[$value] = ($counts[$value] ?? 0) + 1;
      }
      arsort($counts); $groups[$field] = $counts;
      $enough = $field === 'alrededores' ? $withValues[$field] > 0 : $withValues[$field] >= self::SIMILAR_MIN;
      $needed = (int) max(1, ceil($withValues[$field] / 2));
      $common[$field] = $enough ? array_filter($counts, static fn(int $count): bool => $count >= $needed) : [];
    }
    // with_values: cuántos inmuebles de cada fuente sí registraron el grupo (la base de "común").
    return ['barrio'=>$neighborhood['value'],'tipo'=>$type,'sample_size'=>count($rows),'similar_size'=>count($similar),'groups'=>$groups,'common'=>$common,'with_values'=>$withValues];
  }

  public static function featureValues($raw, int $depth = 0): array
  {
    if ($depth > 5) return [];
    if (is_array($raw)) { $values = []; foreach ($raw as $item) $values = array_merge($values, self::featureValues($item, $depth + 1)); return $values; }
    if (!is_string($raw) || trim($raw) === '' || strlen($raw) > 65536) return [];
    $decoded = @unserialize($raw, ['allowed_classes'=>false]);
    if (is_array($decoded) || (is_string($decoded) && $decoded !== $raw)) return self::featureValues($decoded, $depth + 1);
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) return self::featureValues($decoded, $depth + 1);
    return [trim($raw)];
  }

  public static function multiple(array $field): bool
  {
    // Sí/No (glosario 175) y dónde están las llaves se eligen una sola vez, aunque en JetForm eran casillas: el
    // metadato se sigue guardando como lista de un elemento (ver $checkboxFields en save()).
    return $field['multiple'] && !($field['source'] === 'glossary' && $field['glossary'] === 175) && $field['name'] !== 'donde_llaves';
  }

  public static function matches(array $groups, array $data): bool
  {
    foreach ($groups as $clauses) {
      $match = true;
      foreach ($clauses as $clause) {
        $actual = array_map('strval', (array) ($data[$clause['field']] ?? ''));
        $expected = array_map('trim', explode(',', (string) ($clause['value'] ?? '')));
        $intersects = array_intersect($actual, $expected) !== [];
        $match = $match && (in_array($clause['operator'], ['not_one_of','not_equal'], true) ? !$intersects : $intersects);
      }
      if ($match) return true;
    }
    return false;
  }

  public static function visible(array $field, array $data): bool
  {
    if (($field['reserved_only'] ?? false) && ($data['modo_ingreso'] ?? '') !== 'adelantado') return false;
    foreach ($field['when'] as $groups) if (!self::matches($groups, $data)) return false;
    return true;
  }

  public static function derived(array $data): array
  {
    foreach (self::definition()['derived'] as $name => $groups) {
      $data[$name] = '';
      foreach ($groups as $group) if (self::matches($group['when'], $data)) { $data[$name] = $group['value']; break; }
    }
    $data['edad_inmueble'] = isset($data['ano_construccion']) && is_numeric($data['ano_construccion']) ? (int) date('Y') - (int) $data['ano_construccion'] : '';
    return $data;
  }

  /**
   * Procedencia del inmueble: es el medio con que se creó la tarea y no se cambia en el formulario. Se toma la opción del
   * glosario que coincide con el medio (sin distinguir mayúsculas ni tildes) o, si no hay, el medio tal como está.
   * Vacío solo si la tarea no tiene medio (tareas antiguas): entonces se elige en el formulario.
   */
  public function taskOrigin(array $task): string
  {
    $medio = trim(strip_tags((string) ($task['medio'] ?? '')));
    if ($medio === '') return '';
    $key = static fn(string $text): string => mb_strtolower(trim(strtr($text, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','ñ'=>'n','Ñ'=>'n'])));
    foreach ($this->options()['procedencia'] ?? [] as $choice) if ($key($choice['value']) === $key($medio) || $key($choice['label']) === $key($medio)) return $choice['value'];
    return mb_substr($medio, 0, 120);
  }

  /** Datos de ingreso que no se cambian al actualizar ni al publicar de nuevo (solo al añadir, editar o publicar la primera vez). */
  public const ENTRY_FIXED_ON_UPDATE = ['tipo_captacion', 'codigo_anterior'];

  /**
   * ¿Quedan fijos los datos de ingreso? Al actualizar y al publicar de nuevo un inmueble no público (arrendado,
   * vendido…): su captación ya se definió la primera vez, así que no se vuelve a preguntar el tipo de captación.
   */
  public function entryFixedFor(string $operation, int $code): bool
  {
    if ($operation === 'actualizar') return true;
    if ($operation !== 'publicar' || $code <= 0) return false;
    $state = trim($this->meta($code, 'estado')) ?: trim((string) $this->db->getVar('SELECT estado FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo=? LIMIT 1', [$code]));
    return self::isRepublishState($state);
  }

  /**
   * Los datos de ingreso guardados del inmueble que quedan fijos al actualizar. Uno vacío (inmuebles antiguos) no se
   * fija: se puede completar.
   *
   * @param array<string,mixed> $savedValues savedValues()
   * @return array<string,string>
   */
  public static function entryFixed(array $savedValues): array
  {
    $fixed = [];
    foreach (self::ENTRY_FIXED_ON_UPDATE as $name) {
      $value = $savedValues[$name] ?? '';
      $value = is_array($value) ? (string) ($value[0] ?? '') : trim((string) $value);
      if ($value !== '') $fixed[$name] = $value;
    }
    return $fixed;
  }

  /**
   * El aliado PPH del inmueble queda fijo cuando ya recibió los puntos (punto_pph = Si): al editar, actualizar o
   * publicar de nuevo (p. ej. un inmueble no público que vuelve) no se pide ni se cambia.
   *
   * @param array<string,mixed> $savedValues savedValues()
   * @return array<string,string>
   */
  public function pphFixed(int $code, array $savedValues): array
  {
    $partner = $savedValues['id_pph'] ?? '';
    $partner = is_array($partner) ? (string) ($partner[0] ?? '') : trim((string) $partner);
    if ($code <= 0 || $partner === '' || $partner === '0' || trim((string) ($savedValues['procedencia'] ?? '')) !== 'Club PPH') return [];
    return $this->meta($code, 'punto_pph') === 'Si' ? ['id_pph'=>$partner] : [];
  }

  /**
   * @param string $operation ingresar (desde la tarea) o editar, actualizar y publicar sobre el inmueble $code: estas
   *   completan el mismo inmueble (como un código adelantado) y conservan su procedencia.
   */
  public function validate(int $taskId, array $input, string $operation = 'ingresar', int $code = 0): array
  {
    if ($operation !== 'ingresar') {
      if (!isset(self::OPERATIONS[$operation]) || $code <= 0) throw new \InvalidArgumentException('Operación del inmueble inválida.');
      $input = ['modo_ingreso'=>'adelantado', 'codigo_adelantado'=>$code] + $input;
      $savedValues = $this->savedValues($code);
      $saved = trim((string) ($savedValues['procedencia'] ?? ''));
      $origin = $saved !== '' ? $saved : ($taskId > 0 ? $this->taskOrigin($this->task($taskId)) : '');
      $fixed = ($this->entryFixedFor($operation, $code) ? self::entryFixed($savedValues) : []) + ($saved === 'Club PPH' ? $this->pphFixed($code, $savedValues) : []);
    } else {
      $origin = $this->taskOrigin($this->task($taskId));
      $fixed = [];
    }
    $mode = $input['modo_ingreso'] ?? '';
    if (!in_array($mode, ['nuevo','adelantado'], true)) throw new \InvalidArgumentException('Elige cómo ingresar el inmueble.');
    $data = ['modo_ingreso'=>$mode];
    $options = $this->options();
    foreach (self::definition()['fields'] as $field) {
      $name = $field['name'];
      if ($name === 'id_ticket') { $data[$name] = $operation === 'ingresar' || $taskId > 0 ? $taskId : trim($this->meta($code, 'id-ticket')); continue; }
      if ($field['type'] === 'media') continue;
      // ¿Presenta aviso? no lo elige el funcionario: lo calcula el servidor (más abajo) según el aviso nuevo registrado.
      if ($name === 'presenta-aviso') { $data[$name] = ''; continue; }
      if ($name === 'procedencia' && $origin !== '') { $data[$name] = $origin; continue; }
      if (array_key_exists($name, $fixed)) { $data[$name] = $fixed[$name]; continue; }
      $value = $input[$name] ?? (self::multiple($field) ? [] : '');
      if (self::multiple($field)) {
        if (!is_array($value) || count($value) > 100) throw new \InvalidArgumentException('Selección inválida en ' . $field['label'] . '.');
        foreach ($value as $item) if (!is_scalar($item)) throw new \InvalidArgumentException('Selección inválida.');
        $data[$name] = array_values(array_unique(array_map(static fn($item): string => trim(strip_tags((string) $item)), $value)));
      } else {
        if (!is_scalar($value)) throw new \InvalidArgumentException('Valor inválido en ' . $field['label'] . '.');
        $data[$name] = trim(strip_tags((string) $value));
        // Los precios llegan con separador de miles (18.000.000): se guardan solo con dígitos.
        if (in_array($name, self::MONEY, true)) $data[$name] = str_replace(',', '.', str_replace(['$', ' ', '.'], '', $data[$name]));
        // El avalúo catastral es obligatorio con su valor real: ni 0, ni 0000, ni letras (al ingresar, editar, actualizar o publicar).
        if ($name === 'avaluo_catastral' && !self::validAppraisal($data[$name])) throw new \InvalidArgumentException('Escribe el avalúo catastral del inmueble: solo números y mayor que 0 (no se acepta 0, 0000 ni letras).');
        if (mb_strlen($data[$name]) > ($field['type'] === 'textarea' ? 20000 : 1000)) throw new \InvalidArgumentException('El campo ' . $field['label'] . ' es demasiado largo.');
      }
    }
    $data = self::derived($data);
    $draftCode = $mode === 'adelantado' ? (int) filter_var($input['codigo_adelantado'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'default'=>0]]) : 0;
    $data['operacion'] = $operation;
    $data['presenta-aviso'] = $draftCode > 0 && $this->signInstalled($draftCode) ? 'Si' : 'No';
    // Si el aviso nuevo ya se montó, ¿Desea aviso? es «Sí» y no se cambia (el formulario lo muestra bloqueado).
    if ($data['presenta-aviso'] === 'Si' && array_key_exists('desea_aviso', $data)) $data['desea_aviso'] = 'Si';
    // Propiedad horizontal: la copropiedad es opcional (no se frena el ingreso ni la actualización por no tener sus datos).
    // Si se elige o se registra (CommercialPropertyBuildingService) se enlaza y da el nombre del conjunto.
    $data['id_copropiedad'] = '';
    $buildingId = trim((string) (is_scalar($input['id_copropiedad'] ?? null) ? $input['id_copropiedad'] : ''));
    if (($data['pertenece_regimen'] ?? '') === 'Si' && $buildingId !== '') {
      $building = ctype_digit($buildingId) ? $this->buildings()->find((int) $buildingId) : null;
      if ($building === null) throw new \InvalidArgumentException('La copropiedad elegida ya no existe: búscala de nuevo o deja el campo vacío.');
      $data['id_copropiedad'] = $building['id'];
      if (($data['nombre_del_conjunto'] ?? '') === '') $data['nombre_del_conjunto'] = $building['nombre'];
    }
    foreach ($options['barrio'] ?? [] as $choice) {
      if ($choice['value'] === $data['barrio'] && ($choice['ciudad'] ?? '') === $data['ciudad'] && ($choice['pais'] ?? '') === $data['pais']) { $data['ruta'] = (string) ($choice['ruta_asignada'] ?? ''); break; }
    }
    foreach (self::definition()['fields'] as $field) {
      $name = $field['name'];
      if (!self::visible($field, $data)) { $data[$name] = self::multiple($field) ? [] : ''; continue; }
      $value = $data[$name] ?? '';
      // Editar, actualizar y publicar desde el listado no exigen tarea (hay inmuebles antiguos sin ella).
      if ($field['required'] && $field['type'] !== 'media' && ($value === '' || $value === []) && !($name === 'id_ticket' && $operation !== 'ingresar')) throw new \InvalidArgumentException('Completa ' . $field['label'] . '.');
      if ($value === '' || $value === [] || $name === 'id_ticket') continue;
      if ($name === 'id_propietario') {
        if (!ctype_digit((string) $value) || !$this->db->getVar('SELECT `_ID` FROM `' . $this->db->table('jet_cct_propietarios') . '` WHERE `_ID` = ?', [(int) $value])) throw new \InvalidArgumentException('Busca el propietario o regístralo.');
        continue;
      }
      if ($name === 'procedencia' && $origin !== '') continue;
      if (array_key_exists($name, $fixed)) continue;
      if ($field['source'] !== '') foreach ((array) $value as $item) if (!in_array((string) $item, array_column($options[$name] ?? [], 'value'), true)) throw new \InvalidArgumentException('Selecciona una opción válida en ' . $field['label'] . '.');
      if (in_array($field['type'], ['number','calculated'], true) && (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0 || (float) $value > 1e16)) throw new \InvalidArgumentException('Escribe un número válido en ' . $field['label'] . '.');
      if ($field['type'] === 'time' && !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', (string) $value)) throw new \InvalidArgumentException('Hora inválida en ' . $field['label'] . '.');
      if ($field['type'] === 'date' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string) $value) || date('Y-m-d', strtotime((string) $value) ?: 0) !== $value)) throw new \InvalidArgumentException('Fecha inválida.');
    }
    if (filter_var($data['ano_construccion'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1800,'max_range'=>(int) date('Y')]]) === false) throw new \InvalidArgumentException('Revisa el año de construcción.');
    $neighborhood = null;
    foreach ($options['barrio'] ?? [] as $choice) if ($choice['value'] === $data['barrio'] && ($choice['ciudad'] ?? '') === $data['ciudad'] && ($choice['pais'] ?? '') === $data['pais']) { $neighborhood = $choice; break; }
    if (!$neighborhood) throw new \InvalidArgumentException('El barrio debe corresponder a la ciudad y país seleccionados.');
    foreach (['departamento'=>'pais','ciudad'=>'departamento'] as $field => $parent) {
      $valid = false;
      foreach ($options[$field] ?? [] as $choice) if ($choice['value'] === $data[$field] && ($choice[$parent] ?? '') === $data[$parent]) $valid = true;
      if (!$valid) throw new \InvalidArgumentException('Revisa la relación entre país, departamento y ciudad.');
    }
    $data['ruta'] = (string) ($neighborhood['ruta_asignada'] ?? '');
    if ($data['ruta'] === '') throw new \InvalidArgumentException('El barrio no tiene una ruta configurada.');
    if ($data['latitud'] !== '' || $data['longitud'] !== '') {
      foreach (['latitud'=>90,'longitud'=>180] as $name => $limit) if (!is_numeric($data[$name]) || !is_finite((float) $data[$name]) || abs((float) $data[$name]) > $limit) throw new \InvalidArgumentException('Coordenadas del inmueble inválidas.');
    }
    $data['codigo_adelantado'] = $mode === 'adelantado' ? filter_var($input['codigo_adelantado'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : 0;
    if ($mode === 'adelantado' && !$data['codigo_adelantado']) throw new \InvalidArgumentException('Escribe el código adelantado existente.');
    if ($mode !== 'adelantado') $data['presenta-aviso'] = 'No';
    $data = self::derived($data);
    $data['datos_tipo'] = $this->typeData()?->fromForm($input, $data, (string) $data['codigo_adelantado']);
    return $data;
  }

  private function lock(): string
  {
    return $this->db->pdo()->inTransaction() && $this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
  }

  private function insert(string $name, array $data): int
  {
    $this->db->insert($this->db->table($name), array_intersect_key($data, array_flip($this->columns($name))));
    return (int) $this->db->lastInsertId();
  }

  private function update(string $name, array $data, array $where): void
  {
    $this->db->update($this->db->table($name), array_intersect_key($data, array_flip($this->columns($name))), $where);
  }

  private function meta(int $id, string $key): string
  {
    return (string) $this->db->getVar('SELECT meta_value FROM `' . $this->db->table('postmeta') . '` WHERE post_id=? AND meta_key=? LIMIT 1' . $this->lock(), [$id,$key]);
  }

  private function setMeta(int $id, string $key, $value): void
  {
    $value = is_array($value) ? serialize($value) : (string) $value;
    $exists = $this->db->getVar('SELECT meta_id FROM `' . $this->db->table('postmeta') . '` WHERE post_id=? AND meta_key=? LIMIT 1' . $this->lock(), [$id,$key]);
    if ($exists) $this->db->update($this->db->table('postmeta'), ['meta_value'=>$value], ['post_id'=>$id,'meta_key'=>$key]);
    else $this->db->insert($this->db->table('postmeta'), ['post_id'=>$id,'meta_key'=>$key,'meta_value'=>$value]);
  }

  public function save(int $taskId, array $input, ?callable $storeDocument = null): array
  {
    $this->task($taskId);
    $request = $input['request_id'] ?? '';
    if (!is_string($request) || !preg_match('/^[a-f0-9]{32}$/D', $request)) throw new \InvalidArgumentException('Recarga el formulario antes de guardar.');
    $receipt = $this->db->table('scm_property_entry_requests');
    $mysql = $this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if (!$mysql || !$this->db->getVar('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$receipt])) $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $receipt . '` (request_id VARCHAR(32) PRIMARY KEY,user_id BIGINT NOT NULL,ticket_id BIGINT NOT NULL,property_id BIGINT NOT NULL DEFAULT 0,created_at VARCHAR(19) NOT NULL)' . ($mysql ? ' ENGINE=InnoDB' : ''));
    (new PropertyChangeLog($this->db))->install();
    $this->typeData()?->install();
    $pdo = $this->db->pdo();
    $document = [];
    $pdo->beginTransaction();
    try {
      $existing = $this->db->getRow('SELECT * FROM `' . $receipt . '` WHERE request_id=?', [$request]);
      if ($existing) {
        if ((int) $existing['user_id'] !== Auth::userId() || (int) $existing['ticket_id'] !== $taskId) throw new CommercialSignAccessDenied('La solicitud pertenece a otra tarea o usuario.');
        $pdo->rollBack(); return $this->result((int) $existing['property_id']);
      }
      $this->db->insert($receipt, ['request_id'=>$request,'user_id'=>Auth::userId(),'ticket_id'=>$taskId,'created_at'=>gmdate('Y-m-d H:i:s')]);
      $task = $this->task($taskId);
      $data = $this->validate($taskId, $input);
      $draft = $this->linkedDraftCode($task);
      if ($draft > 0 && (int) $data['codigo_adelantado'] !== $draft) throw new \InvalidArgumentException('Esta tarea tiene vinculado el código adelantado #' . $draft . ': completa la información con ese código.');
      $employee = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE _ID=?', [Auth::userId()]);
      if (!$employee || (string) $employee['id_empleado'] === '') throw new \RuntimeException('No se pudo identificar al funcionario.');
      $owner = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_propietarios') . '` WHERE _ID=?', [$data['id_propietario']]);
      if (!$owner) throw new \InvalidArgumentException('No se encontró el propietario.');
      $branch = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_sucursales') . '` WHERE _ID=?', [$employee['id_sucursal'] ?? '']) ?? [];
      $now = time(); $date = date('Y-m-d H:i:s'); $gmt = gmdate('Y-m-d H:i:s');
      $common = ['cct_status'=>'publish','cct_author_id'=>$employee['id_empleado'],'cct_created'=>$date,'cct_modified'=>$date];
      $code = (int) $data['codigo_adelantado'];
      $property = null;
      if ($code) {
        $post = $this->db->getRow('SELECT * FROM `' . $this->db->table('posts') . '` WHERE ID=? AND post_type=?' . $this->lock(), [$code,'inmuebles']);
        if (!$post || ($post['post_status'] ?? '') === 'trash') throw new \InvalidArgumentException('El código adelantado no corresponde a un inmueble existente.');
        $property = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo=?' . $this->lock(), [$code]);
        $state = trim($this->meta($code, 'estado')) ?: (string) ($property['estado'] ?? '');
        if (!in_array($state, ['','En borrador','Codigo adelantado','Código adelantado'], true)) throw new \InvalidArgumentException('El inmueble ya está gestionado. Solo puedes completar códigos adelantados o en borrador.');
        $assigned = $this->meta($code, 'id_empleado') ?: (string) ($property['id_funcionario'] ?? $post['post_author'] ?? '');
        if (!$this->policy->canManage() && $assigned !== (string) $employee['id_empleado']) throw new CommercialSignAccessDenied('El código adelantado está asignado a otro funcionario.');
        $this->update('posts', ['post_title'=>$data['titulo'],'post_modified'=>$date,'post_modified_gmt'=>$gmt], ['ID'=>$code]);
      } else {
        $code = $this->insert('posts', ['post_author'=>$employee['id_empleado'],'post_date'=>$date,'post_date_gmt'=>$gmt,'post_content'=>'','post_title'=>$data['titulo'],'post_excerpt'=>'','post_status'=>'publish','comment_status'=>'closed','ping_status'=>'closed','post_password'=>'','post_name'=>'','to_ping'=>'','pinged'=>'','post_modified'=>$date,'post_modified_gmt'=>$gmt,'post_content_filtered'=>'','post_parent'=>0,'guid'=>'','menu_order'=>0,'post_type'=>'inmuebles','post_mime_type'=>'','comment_count'=>0]);
        $this->update('posts', ['post_name'=>'inmueble-' . $code,'guid'=>'https://sucasainmobiliaria.com.co/?post_type=inmuebles&p=' . $code], ['ID'=>$code]);
      }
      $data += ['fecha'=>$now,'id_empleado'=>$employee['id_empleado'],'empleado'=>$employee['nombre'],'correo_empleado'=>$employee['correo'] ?? '', 'sucursal'=>$employee['id_sucursal'] ?? '', 'comercial_correo'=>$branch['correo_comercial'] ?? '', 'comercial_celular'=>$branch['celular_comercial'] ?? '', 'inserted_inmuebles'=>$code];
      if ($storeDocument) { $document = $storeDocument(); $data['uso-suelo'] = $document['url'] ?? ''; }
      $propertyId = $this->writeProperty($code, $data, $owner, $employee, $property, $document, (string) $employee['id_empleado'], $taskId);
      if ($data['tipo_captacion'] === 'Recaptacion') $this->insert('jet_cct_recaptaciones', $common + ['fecha'=>$now,'id_inmueble'=>$code,'id_empleado'=>$employee['id_empleado'],'id_ticket'=>$taskId,'empleado'=>$employee['nombre']]);
      $this->update('jet_cct_tickets', TaskTouch::stamp($now) + ['estado'=>'En proceso','estado_comercial'=>'Por publicar','id_inmueble'=>$code,'id_inmueble_data'=>$propertyId,'nombre_empleado'=>$employee['nombre'],'correo_empleado'=>$employee['correo'] ?? ''], ['_ID'=>$taskId]);
      $this->insert('jet_cct_historial_del_ticket', $common + ['fecha'=>$now,'id_ticket'=>$taskId,'id_empleado'=>$employee['id_empleado'],'nombre'=>$employee['nombre'],'correo'=>$employee['correo'] ?? '', 'celular'=>$employee['celular'] ?? '', 'id_inmueble'=>$code,'respuesta'=>'Cordial saludo, Señor (a) ' . EmailTemplate::e((string) $owner['nombre']) . '. Se ha remitido la información del inmueble ' . $code . '. Una vez que la publicidad esté lista, se enviará el código de verificación correspondiente.','fue_editada'=>'Si']);
      $this->insert('jet_cct_historial_del_inmueble', $common + ['fecha'=>$now,'id_ticket'=>$taskId,'id_inmueble'=>$code,'id_empleado'=>$employee['id_empleado'],'funcionario'=>$employee['nombre'],'tipo_reporte'=>'Captación','observacion'=>'Información del inmueble ingresada desde la tarea #' . $taskId . '.']);
      $this->emails($code, $taskId, $employee, $request, $data, $owner);
      $this->db->update($receipt, ['property_id'=>$code], ['request_id'=>$request]);
      $pdo->commit();
      return $this->result($code);
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      if ($document) \SCM\Support\StoredFileService::fromRuntime()->removeImages([$document['url']]);
      $existing = $this->db->getRow('SELECT * FROM `' . $receipt . '` WHERE request_id=?', [$request]);
      if ($existing && (int) $existing['user_id'] === Auth::userId() && (int) $existing['ticket_id'] === $taskId && (int) $existing['property_id'] > 0) return $this->result((int) $existing['property_id']);
      throw $exception;
    }
  }

  /**
   * Escribe el inmueble como el hook funcion-agregar-inmueble: título, metadatos del post, CCT, taxonomías y relaciones
   * 941 (consultor/a) y 658 (propietario). $taskId null = editar, actualizar o publicar: conserva el estado, la fecha de
   * captación y la tarea, y deja como consultor/a a $employee (el asignado, no quien edita).
   * @param array<string,mixed> $data @param array<string,mixed> $owner @param array<string,mixed> $employee
   * @param array<string,mixed>|null $property Fila del CCT si ya existe. @param array{url?:string} $document Uso del suelo nuevo.
   * @param string $origin Desde dónde se escribe (ingresar, editar, actualizar o publicar), para el historial de cambios.
   */
  public function writeProperty(int $code, array $data, array $owner, array $employee, ?array $property, array $document, string $authorId, ?int $taskId = null, string $origin = 'ingresar'): int
  {
    $date = date('Y-m-d H:i:s');
    $entry = $taskId !== null;
    $common = ['cct_status'=>'publish','cct_author_id'=>$authorId,'cct_created'=>$date,'cct_modified'=>$date];
    // Editar, actualizar y publicar no cambian lo del ingreso: fecha de captación, sucursal, tarea y datos comerciales de la sucursal.
    $keep = $entry ? [] : ['fecha','sucursal','id_ticket','comercial_correo','comercial_celular','inserted_inmuebles'];
    $definition = self::definition();
    $checkboxFields = [];
    foreach ($definition['fields'] as $field) if ($field['type'] === 'checkbox') $checkboxFields[] = $field['name'];
    $changed = $this->trackedChanges($code, $data, $definition['post_map']);
    foreach ($definition['post_map'] as $field => $key) {
      if (in_array($key, ['post_title','ID'], true) || $key === '' || str_starts_with($key, 'jet_tax__') || in_array($field, $keep, true)) continue;
      if ($field === 'uso-suelo' && !$document) continue;
      $value = $data[$field] ?? '';
      if (in_array($field, $checkboxFields, true) && !is_array($value)) $value = $value === '' ? [] : [$value];
      $this->setMeta($code, $key, $value);
    }
    if ($entry) foreach ($definition['post_defaults'] as $default) $this->setMeta($code, $default['key'], $default['value']);
    foreach ($changed as $meta) $this->setMeta($code, $meta, (string) time());
    $this->setMeta($code, 'presenta-aviso', $data['presenta-aviso']);
    $this->setMeta($code, 'id_copropiedad', $data['id_copropiedad']);
    $this->saveBuildingSchedules($data, $date);
    $this->update('posts', ['post_title'=>$data['titulo'],'post_modified'=>$date,'post_modified_gmt'=>gmdate('Y-m-d H:i:s')], ['ID'=>$code]);
    $this->setMeta($code, 'id_empleado', $employee['id_empleado']);
    $this->setMeta($code, 'empleado', $employee['nombre']);
    $this->setMeta($code, 'email-empleado', $employee['correo'] ?? '');
    $this->setMeta($code, 'celular-empleado', $employee['celular'] ?? '');
    foreach (['id_propietario'=>'_ID','propietario'=>'nombre','documento-propietario'=>'documento','email-propietario'=>'correo','celular-propietario'=>'celular'] as $meta => $column) $this->setMeta($code, $meta, $owner[$column] ?? '');
    if ($data['procedencia'] === 'Club PPH') {
      $pph = $this->db->getRow('SELECT nombre,tarjeta_bienvenida FROM `' . $this->db->table('jet_cct_club_pph') . '` WHERE _ID=?', [$data['id_pph']]);
      if (!$pph) throw new \InvalidArgumentException('No se encontró el aliado PPH.');
      foreach (['id_pph'=>$data['id_pph'],'tarjeta-pph'=>$pph['tarjeta_bienvenida'],'nombre-pph'=>$pph['nombre']] as $meta => $value) $this->setMeta($code, $meta, $value);
    }
    $cct = [];
    foreach ($definition['cct_map'] as $field => $column) if ($column !== '' && $column !== '_ID' && !in_array($field, $keep, true)) $cct[$column] = is_array($data[$field] ?? '') ? serialize($data[$field]) : ($data[$field] ?? '');
    $cct = array_merge($common, $cct, $entry ? $definition['cct_defaults'] : [], ['codigo'=>$code,'propietario'=>$owner['nombre'],'presenta_aviso'=>$data['presenta-aviso'],'referencia_catastral'=>$data['referencia_catastral'],'estrato'=>$data['estrato'],'procedencia'=>$data['procedencia']], $entry ? ['id_ticket'=>$taskId] : [], $entry ? [] : ['id_funcionario'=>$employee['id_empleado'],'funcionario'=>$employee['nombre']]);
    if (in_array('id_copropiedad', $this->columns('jet_cct_inmuebles'), true)) $cct['id_copropiedad'] = $data['id_copropiedad'];
    $this->lastChanges = PropertyChangeLog::diff($property ?? [], $cct);
    (new PropertyChangeLog($this->db))->record($code, $this->lastChanges, $origin, $authorId);
    if ($property) { $propertyId = (int) $property['_ID']; unset($cct['cct_created']); $this->update('jet_cct_inmuebles', $cct, ['_ID'=>$propertyId]); }
    else $propertyId = $this->insert('jet_cct_inmuebles', $cct);
    // El aviso que se puso con el código adelantado deja aquí su fecha: sin ella el control lo daría siempre por al día.
    if ($data['presenta-aviso'] === 'Si') (new Signs\SignDates($this->db))->complete([(string) $code]);
    if (is_array($data['datos_tipo'] ?? null)) $this->typeData()?->recordForm((string) $code, $data['datos_tipo'], $authorId, time());
    $this->setMeta($code, 'id_inmueble_data', $propertyId);
    $this->taxonomies($code, $data);
    foreach ([941=>$employee['id_empleado'],658=>$owner['_ID']] as $relation => $parent) {
      $table = $this->db->table('jet_rel_' . $relation);
      if (!$this->db->getVar('SELECT _ID FROM `' . $table . '` WHERE parent_object_id=? AND child_object_id=?', [$parent,$code])) $this->insert('jet_rel_' . $relation, ['created'=>$date,'rel_id'=>$relation,'parent_rel'=>0,'parent_object_id'=>$parent,'child_object_id'=>$code]);
    }
    return $propertyId;
  }

  /**
   * Fechas de cambio que hay que marcar: el valor nuevo (en pesos) es distinto del guardado en la meta del post. Un
   * inmueble nuevo con precio o avalúo también las marca (es cuando se registraron). Vacío → vacío no cuenta.
   * @param array<string,mixed> $data @param array<string,string> $postMap
   * @return list<string> Metas de fecha (PRICE_CHANGED_META, APPRAISAL_CHANGED_META).
   */
  private function trackedChanges(int $code, array $data, array $postMap): array
  {
    $number = static fn(mixed $value): float => round(\SCM\Commercial\Tools\MarketStatsService::number(is_scalar($value) ? $value : ''), 2);
    $out = [];
    foreach ([self::PRICE_CHANGED_META => ['precio_arriendo', 'precio_venta'], self::APPRAISAL_CHANGED_META => ['avaluo_catastral']] as $meta => $fields) {
      foreach ($fields as $field) {
        $key = $postMap[$field] ?? '';
        if ($key === '' || !array_key_exists($field, $data)) continue;
        if ($number($this->meta($code, $key)) !== $number($data[$field])) {
          $out[] = $meta;
          break;
        }
      }
    }
    return $out;
  }

  private function taxonomies(int $code, array $data): void
  {
    foreach (self::definition()['fields'] as $field) {
      if ($field['source'] !== 'terms') continue;
      $tt = $this->db->table('term_taxonomy'); $relations = $this->db->table('term_relationships');
      $old = $this->db->getCol('SELECT r.term_taxonomy_id FROM `' . $relations . '` r JOIN `' . $tt . '` t ON t.term_taxonomy_id=r.term_taxonomy_id WHERE r.object_id=? AND t.taxonomy=?', [$code,$field['taxonomy']]);
      foreach ($old as $id) $this->db->delete($relations, ['object_id'=>$code,'term_taxonomy_id'=>$id]);
      $id = (int) $this->db->getVar('SELECT term_taxonomy_id FROM `' . $tt . '` WHERE term_id=? AND taxonomy=?', [$data[$field['name']],$field['taxonomy']]);
      $this->db->insert($relations, ['object_id'=>$code,'term_taxonomy_id'=>$id,'term_order'=>0]);
      foreach (array_unique([...$old,$id]) as $termId) {
        $count = (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $relations . '` r JOIN `' . $this->db->table('posts') . '` p ON p.ID=r.object_id WHERE r.term_taxonomy_id=? AND p.post_status=?', [$termId,'publish']);
        $this->db->update($tt, ['count'=>$count], ['term_taxonomy_id'=>$termId]);
      }
    }
  }

  /**
   * Un solo correo: a quien ingresó el inmueble, con copia (CC) a los marcados en Notificaciones internas (inmueble_ingresado);
   * mientras no haya nadie marcado, a los correos de siempre (PROPERTY_ENTRY_NOTIFICATION_EMAILS). Lleva los enlaces para
   * revisar el inmueble antes de publicarlo (Inmuebles › Pendientes por publicar), abrir la tarea y su página en la web.
   * Se encola dentro de la misma transacción del registro, por eso va directo a la cola compartida.
   * @param array<string,mixed> $data @param array<string,mixed> $owner
   */
  private function emails(int $code, int $taskId, array $employee, string $request, array $data = [], array $owner = []): void
  {
    $copies = $this->entryCopies();
    $recipients = array_merge([(string) ($employee['correo'] ?? '')], $copies);
    $unique = [];
    foreach ($recipients as $email) {
      $email = trim($email);
      if (filter_var($email, FILTER_VALIDATE_EMAIL) && !isset($unique[strtolower($email)])) $unique[strtolower($email)] = $email;
    }
    $list = array_values($unique);
    if ($list === []) return;
    $to = $list[0];
    $cc = array_slice($list, 1);
    $e = static fn($value): string => EmailTemplate::e((string) $value);
    $p = static fn(string $html): string => '<p style="margin:0 0 12px;font-size:15px;line-height:1.6;color:#061d49;">' . $html . '</p>';
    $base = rtrim((string) (defined('SCM_BASE_URL') ? SCM_BASE_URL : ($this->config['base_url'] ?? '')), '/');
    $title = trim((string) ($data['titulo'] ?? ''));
    $ownerName = trim((string) ($owner['nombre'] ?? ''));
    $subject = 'Nuevo inmueble #' . $code . ' por revisar antes de publicar';
    $body = $p('<b>' . $e($employee['nombre'] ?? '') . '</b> ingresó el inmueble <b>#' . $code . '</b> desde la tarea <b>#' . $taskId . '</b>.')
      . ($title !== '' ? $p('<b>Inmueble:</b> ' . $e($title)) : '')
      . ($ownerName !== '' ? $p('<b>Propietario:</b> ' . $e($ownerName)) : '')
      . $p('Quedó <b>pendiente por publicar</b>: revisa la información, las fotos y el video antes de publicarlo.')
      . '<div style="text-align:center;">' . EmailTemplate::buttons([
        ['url'=>$base . '/index.php?tab=inmuebles&subtab=pendientes&busqueda=' . $code, 'label'=>'Revisar antes de publicar'],
        ['url'=>\SCM\Commercial\Calls\CommercialCallsNotifier::panelUrl($taskId), 'label'=>'Ver la tarea'],
        ['url'=>CommercialPropertyOperationService::PROPERTY_URL . $code, 'label'=>'Vista del inmueble en la web'],
      ]) . '</div>'
      . $p('<small>La vista en la web se ve cuando el inmueble esté publicado.</small>')
      . $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
    $html = EmailTemplate::render('Inmueble por revisar', $body);
    $now = gmdate('Y-m-d H:i:s');
    $this->db->insert('skc_notification_queue', ['project_code'=>\SCM\Support\SharedNotificationsBridge::PROJECT_CODE,'source_module'=>'commercial_property_entries','channel'=>'email','provider'=>'email_smtp','destination'=>$to,'destination_name'=>(string) ($employee['nombre'] ?? ''),'subject'=>$subject,'message_html'=>$html,'message_text'=>strip_tags($html),'payload_json'=>json_encode(['cc'=>$cc], JSON_THROW_ON_ERROR),'meta_json'=>json_encode(['cc'=>$cc,'property_entry'=>['id_inmueble'=>$code,'ticket_id'=>$taskId,'request_id'=>$request,'user_id'=>Auth::userId(),'employee_id'=>$employee['id_empleado']]], JSON_THROW_ON_ERROR),'status'=>'pending','priority'=>100,'max_attempts'=>3,'scheduled_at'=>$now,'created_at'=>$now,'updated_at'=>$now,'created_by'=>\SCM\Support\SharedNotificationsBridge::PROJECT_CODE,'dedupe_key'=>'property_entry:' . $request . ':' . $code . ':' . $taskId]);
  }

  /** @return list<string> Copias del aviso de inmueble ingresado (Notificaciones internas o, sin nadie marcado, los de siempre). */
  private function entryCopies(): array
  {
    $fallback = array_values(array_filter(array_map('trim', explode(',', (string) ($this->config['property_entry_notification_emails'] ?? '')))));
    $internal = new CommercialInternalNotifications($this->db, new \SCM\Core\Settings($this->db, true));
    if (!$internal->sends(self::INTERNAL_EVENT, 'correo')) return [];
    return $internal->emails(self::INTERNAL_EVENT) ?: $fallback;
  }

  private function result(int $code): array
  {
    return ['id_inmueble'=>$code,'message'=>'Datos del inmueble #' . $code . ' guardados. La tarea quedó por publicar.'];
  }

  /** Estados de un código adelantado que aún falta completar (la vacía solo cuenta cuando el post no tiene estado). */
  public const DRAFT_STATES = ['En borrador','Codigo adelantado','Código adelantado'];

  public static function isDraftState(string $state): bool
  {
    return in_array(trim($state), self::DRAFT_STATES, true);
  }

  /** Código del inmueble vinculado a la tarea (id_inmueble, o el de su fila CCT id_inmueble_data); 0 si no tiene. */
  public function linkedCode(array $task): int
  {
    $code = trim((string) ($task['id_inmueble'] ?? ''), " \t\n\r\0\x0B\"[]");
    if (ctype_digit($code) && (int) $code > 0) return (int) $code;
    if ((int) ($task['id_inmueble_data'] ?? 0) > 0) return (int) $this->db->getVar('SELECT codigo FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE _ID=?', [(int) $task['id_inmueble_data']]);
    return 0;
  }

  /** Código adelantado en borrador vinculado a la tarea: el formulario lo completa en vez de generar otro código. */
  public function linkedDraftCode(array $task): int
  {
    $code = $this->linkedCode($task);
    if ($code <= 0) return 0;
    $state = trim($this->meta($code, 'estado')) ?: (string) $this->db->getVar('SELECT estado FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo=? LIMIT 1', [$code]);
    return self::isDraftState($state) ? $code : 0;
  }

  /**
   * Los códigos adelantados del formulario de WordPress solo crearon el post: si el de la tarea no tiene fila en
   * jet_cct_inmuebles, la crea con los datos del post (para que el aviso nuevo lo encuentre) y la vincula a la tarea.
   */
  public function ensureDraftRow(array $task): int
  {
    $code = $this->linkedDraftCode($task);
    if ($code <= 0) return 0;
    $table = $this->db->table('jet_cct_inmuebles');
    $propertyId = (int) $this->db->getVar('SELECT _ID FROM `' . $table . '` WHERE codigo=? LIMIT 1', [$code]);
    if ($propertyId <= 0) {
      $post = $this->db->getRow('SELECT * FROM `' . $this->db->table('posts') . '` WHERE ID=? AND post_type=?', [$code,'inmuebles']);
      if (!$post || ($post['post_status'] ?? '') === 'trash') return 0;
      $owner = $this->meta($code, 'id_empleado') ?: (string) ($post['post_author'] ?? '');
      $date = date('Y-m-d H:i:s');
      $propertyId = $this->insert('jet_cct_inmuebles', ['cct_status'=>'publish','cct_author_id'=>$owner,'cct_created'=>$date,'cct_modified'=>$date] + self::definition()['cct_defaults'] + ['codigo'=>$code,'id_funcionario'=>$owner,'funcionario'=>$this->meta($code, 'empleado'),'sucursal'=>$this->meta($code, 'sucursal'),'id_ticket'=>(int) ($task['_ID'] ?? 0),'id_propietario'=>$task['id_propietario'] ?? '']);
      $this->setMeta($code, 'id_inmueble_data', $propertyId);
    }
    if ((int) ($task['_ID'] ?? 0) > 0 && (int) ($task['id_inmueble_data'] ?? 0) !== $propertyId) $this->update('jet_cct_tickets', ['id_inmueble_data'=>$propertyId], ['_ID'=>(int) $task['_ID']]);
    return $code;
  }

  /**
   * ¿Ya se montó el aviso de este código? Sí cuando Aviso nuevo (o un retoque) registró que se pegó: el inmueble queda
   * con presenta_aviso = Si o hay un registro en Avisos con pego_aviso = Si. Si el inmueble se registra antes del aviso, es No.
   */
  public function signInstalled(int $code): bool
  {
    if ($code <= 0) return false;
    if (trim((string) $this->db->getVar('SELECT presenta_aviso FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo=? LIMIT 1', [$code])) === 'Si') return true;
    try {
      return (bool) $this->db->getVar('SELECT `_ID` FROM `' . $this->db->table('jet_cct_retoques') . '` WHERE id_inmueble=? AND pego_aviso=? LIMIT 1', [(string) $code, 'Si']);
    } catch (\Throwable) { return false; }
  }

  /** Lo que el aviso nuevo ya dejó en el código adelantado y el formulario propone al completarlo. */
  public function draftDefaults(int $code): array
  {
    return array_filter($this->savedValues($code) + ['presenta-aviso'=>$this->signInstalled($code) ? 'Si' : 'No'], static fn($value): bool => $value !== '' && $value !== []);
  }

  /** Permiso para eliminar códigos adelantados (CommercialAccessPolicy::ACTIONS). */
  public const DISCARD_ACTION = 'inmueble_eliminar_adelantado';

  /** Permiso para eliminar un inmueble en borrador que ya tiene su información y nunca se publicó. */
  public const DELETE_ACTION = 'inmueble_eliminar';

  /** ¿Se puede eliminar este código? En borrador y nunca publicado (ni el post ni la fecha de publicación del CCT). */
  public static function isDiscardable(string $state, string $postStatus, string $publishedAt): bool
  {
    return (trim($state) === '' || self::isDraftState($state)) && $postStatus !== 'publish' && trim($publishedAt) === '';
  }

  /** ¿Se publicó alguna vez? Por la fecha que deja la publicación en el post o por el historial del inmueble. */
  private function wasPublished(int $code): bool
  {
    return trim($this->meta($code, 'fecha-publicado')) !== ''
      || (bool) $this->db->getVar('SELECT 1 FROM `' . $this->db->table('jet_cct_historial_del_inmueble') . "` WHERE id_inmueble=? AND tipo_reporte IN ('Publicado','Despublicado') LIMIT 1", [$code]);
  }

  /**
   * Eliminar código adelantado (la captación se desistió): el código que nunca se publicó sale del inventario. El post va
   * a la papelera (como en WordPress), su fila CCT y su relación con el funcionario se borran, la tarea queda sin inmueble
   * (si se retoma puede reservar otro) y el motivo queda en el historial del inmueble y en una nota interna de la tarea.
   * Los avisos ya registrados con el código se conservan. También elimina un inmueble en borrador que ya tiene su
   * información (Pendientes por publicar) y no merece publicarse: pide su propio permiso (DELETE_ACTION), guarda la fila
   * CCT en la papelera (meta _scm_inmueble_eliminado) por si hay que recuperarla y cierra su revisión de precio.
   * Lo hace el consultor/a asignado o quien ve Inmuebles del equipo.
   * @return array{id_inmueble:int,tasks:list<int>,message:string}
   */
  public function discardAdvanceCode(int $code, string $reason): array
  {
    $entered = $this->isEntered($code);
    if (!$this->policy->canView('inmuebles') || !$this->policy->canAct($entered ? self::DELETE_ACTION : self::DISCARD_ACTION)) throw new CommercialSignAccessDenied($entered ? 'No tienes permiso para eliminar inmuebles.' : 'No tienes permiso para eliminar códigos adelantados.');
    $reason = trim(preg_replace('/\s+/u', ' ', strip_tags($reason)) ?? '');
    if (mb_strlen($reason) < 5) throw new \InvalidArgumentException('Escribe por qué se elimina el código (por ejemplo, el propietario desistió de la captación).');
    $reason = mb_substr($reason, 0, 1000);
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $post = $code > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table('posts') . '` WHERE ID=? AND post_type=?' . $this->lock(), [$code,'inmuebles']) : null;
      if (!$post || ($post['post_status'] ?? '') === 'trash') throw new \InvalidArgumentException('No se encontró el código #' . $code . ' (puede que ya se haya eliminado).');
      $cct = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo=? LIMIT 1' . $this->lock(), [$code]) ?? [];
      $state = trim($this->meta($code, 'estado')) ?: trim((string) ($cct['estado'] ?? ''));
      // Con la información ingresada el post ya es «publish» aunque siga en borrador: manda si alguna vez se publicó.
      if (!self::isDiscardable($state, $entered ? '' : (string) ($post['post_status'] ?? ''), (string) ($cct['fecha_publicacion'] ?? '')) || ($entered && $this->wasPublished($code))) {
        throw new \InvalidArgumentException('Solo se eliminan ' . ($entered ? 'inmuebles' : 'códigos') . ' en borrador que nunca se publicaron: el #' . $code . ' está en "' . ($state ?: 'sin estado') . '". Cambia su estado o despublícalo.');
      }
      if ($entered && (new CommercialPropertiesRepository($this->db))->isDesistedDraft((string) $code)) throw new \InvalidArgumentException('El inmueble #' . $code . ' tiene un negocio desistido: despublícalo desde Inmuebles › Negocio desistido para conservar su historial.');
      $assigned = trim($this->meta($code, 'id_empleado')) ?: trim((string) ($cct['id_funcionario'] ?? $post['post_author'] ?? ''));
      $me = trim(Auth::employeeId());
      if (!$this->policy->canSeeAll('inmuebles') && ($me === '' || $assigned !== $me)) throw new CommercialSignAccessDenied('El código #' . $code . ' está asignado a otro consultor/a.');
      $employee = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE _ID=?', [Auth::userId()]) ?? [];
      $author = trim((string) ($employee['id_empleado'] ?? '')) ?: $me;
      $name = trim((string) ($employee['nombre'] ?? '')) ?: 'Funcionario ' . $author;
      $now = time(); $date = date('Y-m-d H:i:s');
      $propertyId = (int) ($cct['_ID'] ?? 0);

      // Tareas con este código (por el código o por la fila CCT): quedan sin inmueble.
      $tickets = $this->db->table('jet_cct_tickets');
      $candidates = array_map('intval', $this->db->getCol('SELECT _ID FROM `' . $tickets . '` WHERE TRIM(CAST(id_inmueble AS CHAR)) IN (?,?,?)' . ($propertyId > 0 ? ' OR id_inmueble_data=?' : ''), array_merge([(string) $code, '"' . $code . '"', '[' . $code . ']'], $propertyId > 0 ? [$propertyId] : [])));
      if (($linked = $this->linkedTask($code)) > 0) $candidates[] = $linked;
      $tasks = [];
      foreach (array_unique($candidates) as $taskId) {
        $task = $this->db->getRow('SELECT * FROM `' . $tickets . '` WHERE _ID=?' . $this->lock(), [$taskId]);
        if (!$task || $this->linkedCode($task) !== $code) continue;
        $this->update('jet_cct_tickets', ['id_inmueble'=>'','id_inmueble_data'=>0] + TaskTouch::stamp($now), ['_ID'=>$taskId]);
        $tasks[] = $taskId;
      }

      $this->update('posts', ['post_status'=>'trash','post_modified'=>$date,'post_modified_gmt'=>gmdate('Y-m-d H:i:s')], ['ID'=>$code]);
      $this->setMeta($code, '_wp_trash_meta_status', (string) ($post['post_status'] ?? 'private'));
      $this->setMeta($code, '_wp_trash_meta_time', $now);
      if ($entered) $this->setMeta($code, '_scm_inmueble_eliminado', (string) json_encode($cct, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
      if ($propertyId > 0) $this->db->delete($this->db->table('jet_cct_inmuebles'), ['_ID'=>$propertyId]);
      $this->db->delete($this->db->table('jet_rel_941'), ['child_object_id'=>$code]);

      $common = ['cct_status'=>'publish','cct_author_id'=>$author,'cct_created'=>$date,'cct_modified'=>$date];
      $label = $entered ? 'Inmueble' : 'Código adelantado';
      $trace = $label . ' #' . $code . ' eliminado por ' . $name . ($tasks !== [] ? ' (tarea #' . implode(', #', $tasks) . ')' : '') . '. Motivo: ' . $reason;
      $this->insert('jet_cct_historial_del_inmueble', $common + ['fecha'=>$now,'id_ticket'=>$tasks[0] ?? '','id_inmueble'=>$code,'id_empleado'=>$author,'funcionario'=>$name,'tipo_reporte'=>$label . ' eliminado','observacion'=>$trace]);
      $hasNotes = false;
      try { $hasNotes = $this->columns('jet_cct_notas_ticket') !== []; } catch (\Throwable) {}
      if ($tasks !== [] && $hasNotes) {
        foreach ($tasks as $taskId) $this->insert('jet_cct_notas_ticket', $common + ['id_ticket'=>$taskId,'fecha'=>$now,'nombre'=>$name,'id_empleado'=>$author,'observacion'=>$trace . ' La tarea quedó sin inmueble: si la captación se retoma, se puede reservar otro código.']);
      }
      $pdo->commit();
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $exception;
    }
    // Fuera de la transacción: la tabla de revisiones se crea al usarla y eso la cerraría en MySQL.
    if ($entered) {
      try { (new PriceReview\CommercialPriceReview($this->db, new \SCM\Core\Settings($this->db, true, 'control_servicios_comerciales_config')))->markDeleted($code, $name, $reason); }
      catch (\Throwable $exception) { error_log('[inmueble:eliminado] revisión de precio del #' . $code . ': ' . $exception->getMessage()); }
    }
    return ['id_inmueble'=>$code,'tasks'=>$tasks,'message'=>$label . ' #' . $code . ' eliminado.' . ($tasks !== [] ? ' La tarea #' . implode(', #', $tasks) . ' quedó sin inmueble: si la captación se retoma, puedes reservar otro código.' : '')];
  }

  /**
   * Código adelantado desde la tarea: reserva el código del inmueble (post privado "En borrador", como el formulario
   * "Añadir codigo adelantado" de JetFormBuilder, y además su fila CCT) y lo vincula a la tarea, para poder registrar
   * el aviso nuevo antes de llenar la información del inmueble. Si la tarea ya tiene su código adelantado, lo devuelve.
   */
  public function reserve(int $taskId): array
  {
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $task = $this->task($taskId);
      $linked = $this->linkedCode($task);
      if ($linked > 0) {
        $draft = $this->linkedDraftCode($task);
        if ($draft <= 0) throw new \InvalidArgumentException('La tarea ya tiene vinculado el inmueble #' . $linked . '.');
        $pdo->rollBack();
        return ['id_inmueble'=>$draft,'created'=>false,'message'=>'La tarea ya tiene el código adelantado #' . $draft . '.'];
      }
      $employee = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE _ID=?', [Auth::userId()]);
      if (!$employee || (string) $employee['id_empleado'] === '') throw new \RuntimeException('No se pudo identificar al funcionario.');
      $now = time(); $date = date('Y-m-d H:i:s'); $gmt = gmdate('Y-m-d H:i:s');
      $author = (string) $employee['id_empleado'];
      $common = ['cct_status'=>'publish','cct_author_id'=>$author,'cct_created'=>$date,'cct_modified'=>$date];
      $code = $this->insert('posts', ['post_author'=>$author,'post_date'=>$date,'post_date_gmt'=>$gmt,'post_content'=>'','post_title'=>'Código adelantado','post_excerpt'=>'','post_status'=>'private','comment_status'=>'closed','ping_status'=>'closed','post_password'=>'','post_name'=>'','to_ping'=>'','pinged'=>'','post_modified'=>$date,'post_modified_gmt'=>$gmt,'post_content_filtered'=>'','post_parent'=>0,'guid'=>'','menu_order'=>0,'post_type'=>'inmuebles','post_mime_type'=>'','comment_count'=>0]);
      $this->update('posts', ['post_title'=>'Código adelantado #' . $code,'post_name'=>'inmueble-' . $code,'guid'=>'https://sucasainmobiliaria.com.co/?post_type=inmuebles&p=' . $code], ['ID'=>$code]);
      $propertyId = $this->insert('jet_cct_inmuebles', $common + self::definition()['cct_defaults'] + ['codigo'=>$code,'id_funcionario'=>$author,'funcionario'=>$employee['nombre'],'sucursal'=>$employee['id_sucursal'] ?? '','id_ticket'=>$taskId,'id_propietario'=>$task['id_propietario'] ?? '']);
      foreach (['estado'=>'En borrador','id_empleado'=>$author,'empleado'=>$employee['nombre'],'sucursal'=>$employee['id_sucursal'] ?? '','email-empleado'=>$employee['correo'] ?? '','celular-empleado'=>$employee['celular'] ?? '','presenta-aviso'=>'No','id-ticket'=>$taskId,'id_inmueble_data'=>$propertyId] as $key => $value) $this->setMeta($code, $key, $value);
      $relation = $this->db->table('jet_rel_941');
      if (!$this->db->getVar('SELECT _ID FROM `' . $relation . '` WHERE parent_object_id=? AND child_object_id=?', [$author,$code])) $this->insert('jet_rel_941', ['created'=>$date,'rel_id'=>941,'parent_rel'=>0,'parent_object_id'=>$author,'child_object_id'=>$code]);
      $this->update('jet_cct_tickets', TaskTouch::stamp($now) + ['id_inmueble'=>$code,'id_inmueble_data'=>$propertyId], ['_ID'=>$taskId]);
      $this->insert('jet_cct_historial_del_inmueble', $common + ['fecha'=>$now,'id_ticket'=>$taskId,'id_inmueble'=>$code,'id_empleado'=>$author,'funcionario'=>$employee['nombre'],'tipo_reporte'=>'Código adelantado','observacion'=>'Código adelantado #' . $code . ' reservado desde la tarea #' . $taskId . '.']);
      $pdo->commit();
      return ['id_inmueble'=>$code,'created'=>true,'message'=>'Código adelantado #' . $code . ' reservado y vinculado a la tarea. Ya puedes registrar el aviso nuevo y, después, completar la información del inmueble.'];
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $exception;
    }
  }
}
