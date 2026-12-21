<?php

declare(strict_types=1);

namespace SCM\Commercial\Marketing;

use SCM\Commercial\CommercialTaskTools;
use SCM\Commercial\Tools\UtmCatalog;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\SchemaInspector;

/**
 * Origen de Mercadeo de una tarea de captación: si el inmueble llegó por Mercadeo, con qué número del plan (la lista de
 * inmuebles que Mercadeo busca, 001 a 014), por qué campaña y quién de Mercadeo lo consiguió. Así Reportes puede atribuirle
 * la captación a Mercadeo (origen.solicitud_mercadeo, origen.id_campana y origen.gestor_mercadeo de CaptacionesEventos).
 *
 * Solo lo marca Mercadeo, desde la tarea (permiso mercadeo_origen). Es obligatorio solo si viene de Mercadeo: el número
 * del plan y la persona; la campaña es opcional. La lista del plan y quiénes son de Mercadeo se configuran en
 * Configuración › Promoción › Plan de Mercadeo; las campañas son las del Generador UTM.
 */
final class MarketingOrigin
{
  public const SETTING = 'commercial_marketing_plan';
  /** Columnas de jet_cct_tickets (bin/add-marketing-origin-fields.php). */
  public const COLUMNS = ['mercadeo_origen', 'mercadeo_ficha', 'mercadeo_campana', 'mercadeo_gestor'];
  public const ANSWERS = ['Si' => 'Sí, viene de Mercadeo', 'No' => 'No viene de Mercadeo'];
  private const MAX_ITEMS = 200;
  private const MAX_CODE = 10;
  private const MAX_DESCRIPTION = 120;

  /** Solo las tareas de captación y recaptación. @param array<string,mixed> $task */
  public static function applies(array $task): bool
  {
    return str_contains(CommercialTaskTools::topicKey((string) ($task['tema_ayuda'] ?? '')), 'captacion');
  }

  /**
   * El plan y las personas de Mercadeo. De entrada, los números 001 a 014 sin descripción y nadie marcado.
   * @return array{fichas:list<array{codigo:string,descripcion:string,activa:bool}>,personas:list<string>}
   */
  public static function plan(Settings $settings): array
  {
    try {
      $raw = $settings->get(self::SETTING, null);
    } catch (\Throwable) {
      $raw = null;
    }
    if (!is_array($raw)) {
      return ['fichas' => array_map(static fn(int $n): array => ['codigo' => sprintf('%03d', $n), 'descripcion' => '', 'activa' => true], range(1, 14)), 'personas' => []];
    }
    $plans = [];
    foreach (is_array($raw['fichas'] ?? null) ? $raw['fichas'] : [] as $row) {
      if (is_array($row) && is_string($row['codigo'] ?? null) && $row['codigo'] !== '') {
        $plans[] = ['codigo' => $row['codigo'], 'descripcion' => (string) ($row['descripcion'] ?? ''), 'activa' => (bool) ($row['activa'] ?? true)];
      }
    }
    $people = array_values(array_filter(array_map('strval', is_array($raw['personas'] ?? null) ? $raw['personas'] : []), 'ctype_digit'));
    return ['fichas' => $plans, 'personas' => $people];
  }

  /** Configuración › Promoción › Plan de Mercadeo: el plan, los marcados y todos los funcionarios activos. @return array<string,mixed> */
  public static function settingsView(Settings $settings, Database $db): array
  {
    try {
      $needs = (new DemandNeeds($db))->overview();
    } catch (\Throwable $exception) {
      error_log('[mercadeo:necesidades] ' . $exception->getMessage());
      $needs = ['abiertas' => [], 'por_ficha' => []];
    }
    return self::plan($settings) + ['funcionarios' => self::employees($db), 'necesidades' => $needs['abiertas'], 'clientes' => $needs['por_ficha']];
  }

  /**
   * @param array<string,mixed> $data fichas (codigo, descripcion, activa) y personas (id_empleado)
   * @throws \InvalidArgumentException Con lo que hay que corregir.
   */
  public static function saveSettings(Settings $settings, Database $db, array $data, int $userId): int
  {
    $plans = [];
    $seen = [];
    foreach (is_array($data['fichas'] ?? null) ? $data['fichas'] : [] as $row) {
      if (!is_array($row)) continue;
      $code = trim((string) ($row['codigo'] ?? ''));
      $description = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($row['descripcion'] ?? ''))) ?? ''), 0, self::MAX_DESCRIPTION);
      if ($code === '' && $description === '') continue;
      if (!preg_match('/^[A-Za-z0-9-]{1,' . self::MAX_CODE . '}$/', $code)) {
        throw new \InvalidArgumentException('Revisa el número «' . $code . '»: solo letras, números o guion, máximo ' . self::MAX_CODE . ' caracteres.');
      }
      if (isset($seen[mb_strtolower($code)])) {
        throw new \InvalidArgumentException('El número ' . $code . ' está repetido.');
      }
      $seen[mb_strtolower($code)] = true;
      $plans[] = ['codigo' => $code, 'descripcion' => $description, 'activa' => !empty($row['activa'])];
    }
    if ($plans === [] || count($plans) > self::MAX_ITEMS) {
      throw new \InvalidArgumentException($plans === [] ? 'Deja al menos un número en el plan.' : 'El plan admite hasta ' . self::MAX_ITEMS . ' números.');
    }
    $valid = array_column(self::employees($db), 'nombre', 'id');
    $people = [];
    foreach (is_array($data['personas'] ?? null) ? $data['personas'] : [] as $id) {
      $id = trim((string) $id);
      if (isset($valid[$id])) $people[$id] = $id;
    }
    $settings->set(self::SETTING, ['fichas' => $plans, 'personas' => array_values($people)], $userId);
    $settings->refresh();
    return count($plans);
  }

  /**
   * Lo que muestra la tarea: lo marcado (con nombres) y, para quien puede marcarlo, las opciones. Si el valor guardado ya no
   * está en las listas (número desactivado, persona que salió), se conserva como opción para no perderlo al guardar.
   * @param array<string,mixed> $task
   * @return array{aplica:bool,listo:bool,valores:array{origen:string,ficha:string,campana:string,gestor:string},textos:array{ficha:string,campana:string,gestor:string},opciones:array{fichas:array<string,string>,campanas:array<string,string>,personas:array<string,string>}}
   */
  public static function view(array $task, Settings $settings, Database $db): array
  {
    $values = [];
    foreach (self::COLUMNS as $column) $values[substr($column, 9)] = trim((string) ($task[$column] ?? ''));
    $options = self::options($settings, $db, $values);
    return [
      'aplica' => self::applies($task),
      'listo' => self::ready($db),
      'valores' => $values,
      'textos' => [
        'ficha' => $values['ficha'] !== '' ? ($options['fichas'][$values['ficha']] ?? $values['ficha']) : '',
        'campana' => $values['campana'] !== '' ? ($options['campanas'][$values['campana']] ?? $values['campana']) : '',
        'gestor' => $values['gestor'] !== '' ? ($options['personas'][$values['gestor']] ?? 'Funcionario ' . $values['gestor']) : '',
      ],
      'opciones' => $options,
    ];
  }

  /**
   * Revisa lo que marcó Mercadeo y devuelve las columnas a guardar y la nota para el historial. No escribe.
   * @param array<string,mixed> $task
   * @param array<string,mixed> $input origen (Si/No), ficha, campana, gestor
   * @return array{datos:array<string,string>,nota:string}
   * @throws \InvalidArgumentException
   */
  public static function prepare(array $task, array $input, Settings $settings, Database $db): array
  {
    if (!self::applies($task)) {
      throw new \InvalidArgumentException('El origen de Mercadeo solo se marca en las tareas de captación.');
    }
    if (!self::ready($db)) {
      throw new \InvalidArgumentException('Faltan los campos de Mercadeo en las tareas. Hay que correr en el servidor: php bin/add-marketing-origin-fields.php --aplicar');
    }
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';
    $origin = $text('origen');
    if (!isset(self::ANSWERS[$origin])) {
      throw new \InvalidArgumentException('Indica si el inmueble viene de Mercadeo.');
    }
    if ($origin === 'No') {
      return ['datos' => ['mercadeo_origen' => 'No', 'mercadeo_ficha' => '', 'mercadeo_campana' => '', 'mercadeo_gestor' => ''], 'nota' => 'Origen de Mercadeo: no viene de Mercadeo.'];
    }
    $current = [];
    foreach (self::COLUMNS as $column) $current[substr($column, 9)] = trim((string) ($task[$column] ?? ''));
    $options = self::options($settings, $db, $current);
    [$plan, $campaign, $person] = [$text('ficha'), $text('campana'), $text('gestor')];
    if (!isset($options['fichas'][$plan])) {
      throw new \InvalidArgumentException('Elige el número del plan de Mercadeo.');
    }
    if (!isset($options['personas'][$person])) {
      throw new \InvalidArgumentException('Elige la persona de Mercadeo que consiguió el inmueble.');
    }
    if ($campaign !== '' && !isset($options['campanas'][$campaign])) {
      throw new \InvalidArgumentException('Elige una campaña de la lista o déjala vacía.');
    }
    $note = 'Origen de Mercadeo: ' . $options['fichas'][$plan] . ' · ' . ($campaign !== '' ? 'campaña ' . $options['campanas'][$campaign] : 'sin campaña') . ' · ' . $options['personas'][$person] . '.';
    return ['datos' => ['mercadeo_origen' => 'Si', 'mercadeo_ficha' => $plan, 'mercadeo_campana' => $campaign, 'mercadeo_gestor' => $person], 'nota' => $note];
  }

  /** Si la tabla de tareas ya tiene las cuatro columnas. */
  public static function ready(Database $db): bool
  {
    try {
      $schema = new SchemaInspector($db);
      $table = $db->table('jet_cct_tickets');
      foreach (self::COLUMNS as $column) {
        if (!$schema->columnExists($table, $column)) return false;
      }
      return true;
    } catch (\Throwable) {
      return false;
    }
  }

  /**
   * @param array{origen?:string,ficha?:string,campana?:string,gestor?:string} $current
   * @return array{fichas:array<string,string>,campanas:array<string,string>,personas:array<string,string>}
   */
  private static function options(Settings $settings, Database $db, array $current): array
  {
    $plan = self::plan($settings);
    $plans = [];
    foreach ($plan['fichas'] as $row) {
      if ($row['activa'] || $row['codigo'] === ($current['ficha'] ?? '')) $plans[$row['codigo']] = $row['codigo'] . ($row['descripcion'] !== '' ? ' · ' . $row['descripcion'] : '');
    }
    $campaigns = [];
    foreach (UtmCatalog::read($settings)['campanas'] as $row) $campaigns[$row['value']] = $row['label'];
    if (($current['campana'] ?? '') !== '' && !isset($campaigns[$current['campana']])) $campaigns[$current['campana']] = $current['campana'];
    $names = array_column(self::employees($db), 'nombre', 'id');
    $people = [];
    foreach ($plan['personas'] as $id) {
      if (isset($names[$id])) $people[$id] = $names[$id];
    }
    if (($current['gestor'] ?? '') !== '' && !isset($people[$current['gestor']])) $people[$current['gestor']] = $names[$current['gestor']] ?? 'Funcionario ' . $current['gestor'];
    asort($people);
    return ['fichas' => $plans, 'campanas' => $campaigns, 'personas' => $people];
  }

  /** @return list<array{id:string,nombre:string}> Funcionarios activos, por nombre. */
  private static function employees(Database $db): array
  {
    try {
      $rows = $db->getResults('SELECT `id_empleado`, `nombre` FROM `' . $db->table('jet_cct_funcionarios') . "` WHERE `activo` = 'Si' ORDER BY `nombre` ASC");
    } catch (\Throwable) {
      return [];
    }
    $out = [];
    foreach ($rows as $row) {
      $id = trim((string) $row['id_empleado']);
      if ($id !== '' && ctype_digit($id)) $out[] = ['id' => $id, 'nombre' => trim((string) $row['nombre']) ?: 'Funcionario ' . $id];
    }
    return $out;
  }
}
