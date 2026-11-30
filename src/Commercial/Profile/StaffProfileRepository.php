<?php

declare(strict_types=1);

namespace SCM\Commercial\Profile;

use SCM\Core\Database;

/**
 * Menú del usuario › Mi perfil, Mis políticas y Mis funciones: lo del funcionario de la sesión.
 *
 * Copia de solo lectura de «Mi gestión» del Gestor organizacional del panel inmobiliario
 * (control-servicios-inmobiliarios/src/Modules/OrganizationManager/OrganizationRepository.php: funcionarioByEmployee,
 * cargoScope, presentCargo, management; y OrganizationPolicies.php: present, visibleInManagement, confirmRead, readsFor,
 * ensureSchema). Mantener ambas iguales: las confirmaciones «Leí y entiendo» se guardan en la misma tabla
 * (wp_gpo_politica_lecturas), así que una lectura confirmada en un panel aparece confirmada en el otro.
 * Las políticas, funciones y cargos se administran solo en el panel inmobiliario; aquí no se editan.
 */
final class StaffProfileRepository
{
  /** Perfil del cargo: columna => título (solo se muestran las que tengan texto). Igual que OrganizationRepository::CARGO_PROFILE. */
  public const CARGO_PROFILE = [
    'funcion_principal' => 'Función principal', 'mision_cargo' => 'Misión', 'kpis' => 'KPIs',
    'competencias_tecnicas' => 'Competencias técnicas', 'competencias_blandas' => 'Competencias blandas',
    'requisitos_academicos' => 'Requisitos académicos', 'experiencia_requerida' => 'Experiencia requerida',
    'tipo_contrato' => 'Tipo de contrato', 'modalidad_trabajo' => 'Modalidad de trabajo',
    'valores_institucionales' => 'Valores institucionales', 'beneficios' => 'Beneficios',
  ];
  /** Estados de política que no se muestran al funcionario (OrganizationPolicies::HIDDEN_STATES). */
  private const HIDDEN_STATES = ['Borrador', 'Derogada'];
  /** Datos personales que ve la persona en Mi perfil: columna del CCT funcionarios => título. */
  private const PERSONAL = ['correo' => 'Correo', 'celular' => 'Celular', 'documento' => 'Documento'];

  /** @var array<string,bool> */
  private array $probed = [];

  public function __construct(private Database $db)
  {
  }

  /** Si la tabla (o la columna) existe y se puede leer, sin information_schema (no hay en las pruebas con SQLite). */
  private function readable(string $table, string $column = ''): bool
  {
    $key = $table . '.' . $column;
    if (!array_key_exists($key, $this->probed)) {
      try {
        $this->db->getVar('SELECT ' . ($column !== '' ? "`{$column}`" : '1') . " FROM `{$table}` LIMIT 1");
        $this->probed[$key] = true;
      } catch (\Throwable) {
        $this->probed[$key] = false;
      }
    }
    return $this->probed[$key];
  }

  /** «7, 11;9|6» → [7, 11, 9, 6] sin repetidos. @return list<int> */
  public static function ids(mixed $raw): array
  {
    $values = is_array($raw) ? $raw : (preg_split('/[,\s;|]+/', trim((string) $raw)) ?: []);
    $out = [];
    foreach ($values as $value) {
      $id = is_scalar($value) ? (int) trim((string) $value) : 0;
      if ($id > 0) {
        $out[$id] = $id;
      }
    }
    return array_values($out);
  }

  private function table(string $type): string
  {
    return $this->db->table('jet_cct_' . $type);
  }

  private function readsTable(): string
  {
    return $this->db->table('gpo_politica_lecturas');
  }

  private static function setExpr(string $column): string
  {
    return "REPLACE(REPLACE(REPLACE(COALESCE(`{$column}`, ''), ' ', ''), ';', ','), '|', ',')";
  }

  /** @return array<string,mixed>|null */
  public function funcionario(string $employeeId): ?array
  {
    $employeeId = trim($employeeId);
    $table = $this->table('funcionarios');
    if ($employeeId === '' || !$this->readable($table)) {
      return null;
    }
    return $this->db->getRow("SELECT * FROM `{$table}` WHERE TRIM(COALESCE(`id_empleado`, '')) = ? LIMIT 1", [$employeeId]);
  }

  /** Cargos propios y los que tienen a cargo. @return array{own:list<int>,managed:list<int>} */
  public function cargoScope(string $employeeId): array
  {
    $own = self::ids($this->funcionario($employeeId)['id_cargo'] ?? '');
    $managed = [];
    foreach ($this->cargos($own) as $cargo) {
      $managed = array_merge($managed, self::ids($cargo['cargos_a_cargo'] ?? ''));
    }
    return ['own' => $own, 'managed' => array_values(array_diff(array_unique($managed), $own))];
  }

  /** @param list<int> $ids @return list<array<string,mixed>> */
  private function cargos(array $ids): array
  {
    $table = $this->table('cargos');
    if ($ids === [] || !$this->readable($table)) {
      return [];
    }
    return $this->db->getResults("SELECT * FROM `{$table}` WHERE `_ID` IN (" . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY `nombre_cargo`', $ids);
  }

  /** @param list<int> $ids @return list<array<string,mixed>> */
  private function byIds(string $type, string $column, array $ids): array
  {
    $table = $this->table($type);
    if ($ids === [] || !$this->readable($table, $column)) {
      return [];
    }
    $clauses = array_fill(0, count($ids), 'FIND_IN_SET(?, ' . self::setExpr($column) . ') > 0');
    return $this->db->getResults("SELECT * FROM `{$table}` WHERE " . implode(' OR ', $clauses) . ' ORDER BY `_ID` DESC', array_map('strval', $ids));
  }

  /** @param array<string,mixed> $cargo @return array<string,mixed> */
  private function presentCargo(array $cargo): array
  {
    $profile = [];
    foreach (self::CARGO_PROFILE as $column => $label) {
      $value = trim((string) ($cargo[$column] ?? ''));
      if ($value !== '') {
        $profile[] = ['label' => $label, 'text' => self::plain($value)];
      }
    }
    return ['id' => (int) $cargo['_ID'], 'nombre' => trim((string) ($cargo['nombre_cargo'] ?? '')), 'perfil' => $profile];
  }

  /** Nombres de las áreas por _ID. @param list<int> $ids @return array<int,string> */
  private function areaNames(array $ids): array
  {
    $table = $this->table('areas_organizacion');
    if ($ids === [] || !$this->readable($table)) {
      return [];
    }
    $out = [];
    foreach ($this->db->getResults("SELECT `_ID`, `nombre` FROM `{$table}` WHERE `_ID` IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $row) {
      $out[(int) $row['_ID']] = trim((string) $row['nombre']);
    }
    return $out;
  }

  private function sucursalName(mixed $id): string
  {
    $table = $this->table('sucursales');
    $id = (int) $id;
    if ($id <= 0 || !$this->readable($table)) {
      return '';
    }
    return trim((string) $this->db->getVar("SELECT `nombre` FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$id]));
  }

  /**
   * Mi perfil: datos de la persona, sus cargos con su perfil y los cargos que tiene a cargo.
   * @return array<string,mixed>|null null si la sesión no corresponde a un funcionario
   */
  public function profile(string $employeeId): ?array
  {
    $person = $this->funcionario($employeeId);
    if ($person === null) {
      return null;
    }
    $scope = $this->cargoScope($employeeId);
    $cargos = $this->cargos($scope['own']);
    $areas = [];
    foreach ($cargos as $cargo) {
      $areas = array_merge($areas, self::ids($cargo['id_area'] ?? ''));
    }
    $data = [];
    foreach (self::PERSONAL as $column => $label) {
      $value = trim((string) ($person[$column] ?? ''));
      if ($value !== '') {
        $data[] = ['label' => $label, 'value' => $value];
      }
    }
    $sucursal = $this->sucursalName($person['id_sucursal'] ?? ($person['sucursal'] ?? 0));
    if ($sucursal !== '') {
      $data[] = ['label' => 'Sucursal', 'value' => $sucursal];
    }
    return [
      'funcionario' => ['nombre' => trim((string) ($person['nombre'] ?? '')), 'id_empleado' => trim((string) $person['id_empleado'])],
      'datos' => $data,
      'areas' => array_values($this->areaNames(array_values(array_unique($areas)))),
      'cargos' => array_map(fn(array $cargo): array => $this->presentCargo($cargo), $cargos),
      'equipo' => array_map(fn(array $cargo): array => ['id' => (int) $cargo['_ID'], 'nombre' => trim((string) ($cargo['nombre_cargo'] ?? ''))], $this->cargos($scope['managed'])),
    ];
  }

  /** Políticas vigentes de los cargos de la persona, con su confirmación de lectura (sin el texto). @return list<array<string,mixed>> */
  public function policies(string $employeeId): array
  {
    $own = $this->cargoScope($employeeId)['own'];
    $rows = array_values(array_filter($this->byIds('politicas', 'id_cargo', $own), [self::class, 'visible']));
    $reads = $this->readsFor(array_map(static fn(array $row): int => (int) $row['_ID'], $rows), $employeeId);
    return array_map(static function (array $row) use ($reads): array {
      $version = max(1, (int) ($row['version'] ?? 1));
      return [
        '_ID' => (int) $row['_ID'],
        'titulo' => trim((string) ($row['titulo'] ?? '')),
        'codigo' => trim((string) ($row['codigo'] ?? '')),
        'version' => (string) $version,
        'extracto' => self::excerpt((string) ($row['politica'] ?? '')),
        'leida' => $reads[(int) $row['_ID']][$version] ?? '',
      ];
    }, $rows);
  }

  /** Funciones de los cargos de la persona. @return list<array{funcion:string,frecuencia:string}> */
  public function functions(string $employeeId): array
  {
    return array_map(static fn(array $row): array => [
      'funcion' => trim((string) ($row['funcion'] ?? '')),
      'frecuencia' => trim((string) ($row['frecuencia'] ?? '')),
    ], $this->byIds('funciones', 'id_cargo', $this->cargoScope($employeeId)['own']));
  }

  /** Nombres de los cargos propios. @return list<string> */
  public function cargoNames(string $employeeId): array
  {
    return array_values(array_filter(array_map(static fn(array $cargo): string => trim((string) ($cargo['nombre_cargo'] ?? '')), $this->cargos($this->cargoScope($employeeId)['own']))));
  }

  /**
   * Política asignada a un cargo de la persona y vigente, lista para leer; null si no le corresponde.
   * @return array<string,mixed>|null
   */
  public function policy(int $id, string $employeeId): ?array
  {
    $table = $this->table('politicas');
    if ($id <= 0 || !$this->readable($table)) {
      return null;
    }
    $row = $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$id]);
    if ($row === null || !self::visible($row) || array_intersect(self::ids($row['id_cargo'] ?? ''), $this->cargoScope($employeeId)['own']) === []) {
      return null;
    }
    $version = max(1, (int) ($row['version'] ?? 1));
    return [
      '_ID' => (int) $row['_ID'],
      'titulo' => trim((string) ($row['titulo'] ?? '')),
      'codigo' => trim((string) ($row['codigo'] ?? '')),
      'version' => (string) $version,
      'html' => self::cleanHtml((string) ($row['politica'] ?? '')),
      'leida' => $this->readsFor([(int) $row['_ID']], $employeeId)[(int) $row['_ID']][$version] ?? '',
    ];
  }

  /** «Leí y entiendo» de la versión vigente. Repetirla no duplica. Devuelve la fecha. Igual que OrganizationPolicies::confirmRead. */
  public function confirmRead(int $id, string $employeeId, string $name): string
  {
    $employeeId = trim($employeeId);
    $policy = $this->policy($id, $employeeId);
    if ($policy === null) {
      throw new \DomainException('Esta política no está asignada a tu cargo o ya no está vigente.');
    }
    $this->ensureReadsTable();
    $args = [$id, (int) $policy['version'], $employeeId];
    $sql = "SELECT `confirmed_at` FROM `{$this->readsTable()}` WHERE `id_politica` = ? AND `version` = ? AND `id_empleado` = ?";
    $existing = $this->db->getVar($sql, $args);
    if ($existing !== null && $existing !== false) {
      return (string) $existing;
    }
    $now = date('Y-m-d H:i:s');
    try {
      $this->db->insert($this->readsTable(), ['id_politica' => $id, 'version' => (int) $policy['version'], 'id_empleado' => $employeeId, 'nombre' => mb_substr($name, 0, 120, 'UTF-8'), 'confirmed_at' => $now]);
    } catch (\Throwable $error) {
      // Doble clic: la llave única ya tiene la confirmación.
      $again = $this->db->getVar($sql, $args);
      if ($again === null || $again === false) {
        throw $error;
      }
      return (string) $again;
    }
    return $now;
  }

  /** Confirmaciones de la persona: _ID => [versión => fecha]. @param list<int> $ids @return array<int,array<int,string>> */
  private function readsFor(array $ids, string $employeeId): array
  {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if ($ids === [] || trim($employeeId) === '' || !$this->readable($this->readsTable())) {
      return [];
    }
    $out = [];
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    foreach ($this->db->getResults("SELECT `id_politica`, `version`, `confirmed_at` FROM `{$this->readsTable()}` WHERE `id_empleado` = ? AND `id_politica` IN ({$placeholders})", array_merge([trim($employeeId)], $ids)) as $row) {
      $out[(int) $row['id_politica']][(int) $row['version']] = (string) $row['confirmed_at'];
    }
    return $out;
  }

  /** La misma tabla que crea el panel inmobiliario; se crea si todavía no existe. */
  private function ensureReadsTable(): void
  {
    if ($this->readable($this->readsTable())) {
      return;
    }
    unset($this->probed[$this->readsTable() . '.']);
    $sqlite = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $this->db->pdo()->exec($sqlite
      ? "CREATE TABLE IF NOT EXISTS `{$this->readsTable()}` (id INTEGER PRIMARY KEY AUTOINCREMENT, id_politica INTEGER NOT NULL, version INTEGER NOT NULL DEFAULT 1, id_empleado TEXT NOT NULL, nombre TEXT NOT NULL DEFAULT '', confirmed_at TEXT NOT NULL, UNIQUE (id_politica, version, id_empleado))"
      : "CREATE TABLE IF NOT EXISTS `{$this->readsTable()}` (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        id_politica BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
        id_empleado VARCHAR(50) NOT NULL, nombre VARCHAR(120) NOT NULL DEFAULT '', confirmed_at DATETIME NOT NULL,
        UNIQUE KEY lectura (id_politica, version, id_empleado)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  }

  /** @param array<string,mixed> $row */
  public static function visible(array $row): bool
  {
    return !in_array(trim((string) ($row['estado'] ?? '')), self::HIDDEN_STATES, true);
  }

  // --- Texto (OrganizationPolicies::cleanHtml, plain, excerpt) -----------------------------------------------------

  public static function plain(string $stored): string
  {
    $text = str_ireplace(['<br>', '<br/>', '<br />', '</p>', '</li>', '</h2>', '</h3>', '</h4>'], "\n", $stored);
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim((string) preg_replace(["/[ \t]+/", "/\n{3,}/"], [' ', "\n\n"], $text));
  }

  public static function excerpt(string $stored, int $length = 220): string
  {
    $text = trim((string) preg_replace('/\s+/u', ' ', self::plain($stored)));
    return mb_strlen($text, 'UTF-8') > $length ? rtrim(mb_substr($text, 0, $length, 'UTF-8')) . '…' : $text;
  }

  /** HTML seguro: el texto plano pasa a párrafos; el HTML se limpia con lista blanca. */
  public static function cleanHtml(string $raw): string
  {
    $raw = trim(str_replace(["\r\n", "\r"], "\n", $raw));
    if ($raw === '') {
      return '';
    }
    if (preg_match('/<\/?(?:p|br|strong|b|em|i|u|s|ul|ol|li|h[1-6]|blockquote|a|div|span)(?=[\s\/>])[^>]*>/i', $raw) !== 1) {
      $paragraphs = preg_split('/\n\s*\n/', $raw) ?: [];
      return implode('', array_map(static fn(string $part): string => '<p>' . nl2br(htmlspecialchars(trim($part), ENT_QUOTES, 'UTF-8'), false) . '</p>', array_filter($paragraphs, static fn(string $part): bool => trim($part) !== '')));
    }
    return StaffHtmlSanitizer::clean($raw);
  }
}
