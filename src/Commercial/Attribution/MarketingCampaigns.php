<?php

declare(strict_types=1);

namespace SCM\Commercial\Attribution;

use SCM\Commercial\Medios\MedioCatalog;
use SCM\Commercial\Tools\UtmLinkBuilder;
use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Catálogo de campañas (wp_scm_mkt_campaigns). Cada campaña tiene un identificador que no cambia (CMP-0001) y un código corto
 * que se pone en los mensajes («Ref. VENTAMAR27») y, como utm_campaign, en los enlaces. Cada cambio es una fila nueva: la
 * versión vigente es la última y las anteriores quedan como historial. Reportes lee la tabla (CampanasMercadeo).
 */
final class MarketingCampaigns
{
  public const TYPES = ['pagada' => 'Pagada', 'organica' => 'Sin pauta'];
  public const LINES = ['arriendo' => 'Arriendo', 'venta' => 'Venta', 'todas' => 'Arriendo y venta'];
  public const AUDIENCES = ['propietario' => 'Propietarios', 'arrendatario' => 'Arrendatarios', 'comprador' => 'Compradores'];
  private const FIELDS = ['codigo', 'nombre', 'desde', 'hasta', 'tipo', 'estrategia', 'medios', 'linea', 'audiencias', 'responsable', 'presupuesto', 'activa', 'nota'];

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db, private Settings $settings)
  {
    $this->table = $db->table('scm_mkt_campaigns');
  }

  /** Lo vigente de cada campaña, de la más nueva a la más vieja. @return array<string,array<string,mixed>> campana => fila + version */
  public function all(): array
  {
    $this->prepare();
    $out = [];
    foreach ($this->db->getResults("SELECT * FROM `{$this->table}` ORDER BY id") as $row) {
      $id = (string) $row['campana'];
      $row['medios'] = self::list($row['medios']);
      $row['audiencias'] = self::list($row['audiencias']);
      $row['presupuesto'] = (int) $row['presupuesto'];
      $row['activa'] = (int) $row['activa'] === 1;
      $out[$id] = $row + ['version' => ($out[$id]['version'] ?? 0) + 1];
    }
    return array_reverse($out, true);
  }

  /** Campañas que se pueden elegir: campana => «nombre (código)». @return array<string,string> */
  public function options(bool $activeOnly = true): array
  {
    $out = [];
    foreach ($this->all() as $id => $row) if ($row['activa'] || !$activeOnly) $out[$id] = $row['nombre'] . ' (' . $row['codigo'] . ')';
    return $out;
  }

  /** Lo mismo que ofrece el Generador UTM: nombre y utm_campaign. @return list<array{label:string,value:string}> */
  public function utmOptions(): array
  {
    return array_values(array_map(static fn(array $row): array => ['label' => (string) $row['nombre'], 'value' => UtmLinkBuilder::slug((string) $row['codigo'])], array_filter($this->all(), static fn(array $row): bool => $row['activa'])));
  }

  /**
   * Crea la campaña (sin campana) o deja su versión siguiente.
   * @param array<string,mixed> $input @return string El identificador.
   */
  public function save(array $input, string $employee, int $now): string
  {
    $current = $this->all();
    $id = AttributionInput::text($input, 'campana', 20);
    if ($id !== '' && !isset($current[$id])) throw new \InvalidArgumentException('Esa campaña ya no existe.');
    $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', AttributionInput::text($input, 'codigo', 40)));
    if (preg_match('/^(?=.*[A-Z])[A-Z0-9]{4,20}$/', $code) !== 1) throw new \InvalidArgumentException('El código va de 4 a 20 letras y números, con al menos una letra. Ejemplo: VENTAMAR27.');
    foreach ($current as $other => $row) {
      if ($other !== $id && $row['codigo'] === $code) throw new \InvalidArgumentException('Ese código ya es de «' . $row['nombre'] . '».');
    }
    // El código ya está en anuncios y mensajes: si cambiara, esos contactos se quedarían sin campaña.
    if ($id !== '' && $current[$id]['codigo'] !== $code) throw new \InvalidArgumentException('El código no se cambia porque ya puede estar en anuncios. Crea otra campaña.');
    $name = AttributionInput::text($input, 'nombre', 120);
    if (mb_strlen($name, 'UTF-8') < 4) throw new \InvalidArgumentException('Escribe el nombre de la campaña.');
    [$from, $to] = [AttributionInput::day($input, 'desde'), AttributionInput::day($input, 'hasta')];
    if ($from === '') throw new \InvalidArgumentException('Elige desde cuándo va la campaña.');
    if ($to !== '' && $to < $from) throw new \InvalidArgumentException('La fecha final no puede ser anterior a la inicial.');
    $type = AttributionInput::choice($input, 'tipo', self::TYPES, 'Elige si la campaña es pagada o sin pauta.');
    $line = AttributionInput::choice($input, 'linea', self::LINES, 'Elige si es de arriendo, de venta o de las dos.');
    $catalog = array_column((new MedioCatalog($this->db, $this->settings))->all(), 'nombre', 'slug');
    $medios = array_values(array_intersect(AttributionInput::many($input, 'medios'), array_map('strval', array_keys($catalog))));
    if ($medios === []) throw new \InvalidArgumentException('Elige al menos un medio donde sale la campaña.');
    $audiences = array_values(array_intersect(AttributionInput::many($input, 'audiencias'), array_keys(self::AUDIENCES)));
    if ($audiences === []) throw new \InvalidArgumentException('Elige a quién va dirigida.');
    $responsible = AttributionInput::text($input, 'responsable', 40);
    if ($responsible === '' || $this->db->getVar('SELECT nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE id_empleado = ? LIMIT 1', [$responsible]) === null) throw new \InvalidArgumentException('Elige quién responde por la campaña.');
    $row = [
      'codigo' => $code, 'nombre' => $name, 'desde' => $from, 'hasta' => $to, 'tipo' => $type, 'estrategia' => AttributionInput::text($input, 'estrategia', 300), 'medios' => (string) json_encode($medios), 'linea' => $line,
      'audiencias' => (string) json_encode($audiences), 'responsable' => $responsible, 'presupuesto' => max(0, AttributionInput::money($input, 'presupuesto') ?? 0), 'activa' => AttributionInput::text($input, 'activa', 2) === '0' ? 0 : 1, 'nota' => AttributionInput::text($input, 'nota', 300),
    ];
    if ($id !== '') {
      $before = array_intersect_key($current[$id], array_flip(self::FIELDS));
      $before = array_merge($before, ['medios' => (string) json_encode($before['medios']), 'audiencias' => (string) json_encode($before['audiencias']), 'activa' => $before['activa'] ? 1 : 0]);
      if (array_diff_assoc(array_map('strval', array_diff_key($row, ['nota' => 1])), array_map('strval', $before)) === []) throw new \InvalidArgumentException('No cambiaste nada de la campaña.');
      if ($row['nota'] === '') throw new \InvalidArgumentException('Escribe por qué la cambias.');
    } else {
      $id = sprintf('CMP-%04d', count($current) + 1);
    }
    $this->db->insert($this->table, ['campana' => $id] + $row + ['id_empleado' => $employee, 'fecha' => $now]);
    return $id;
  }

  public function prepare(): void
  {
    if ($this->ready) return;
    AttributionInput::table($this->db, $this->table, "campana VARCHAR(20) NOT NULL, codigo VARCHAR(20) NOT NULL, nombre VARCHAR(120) NOT NULL, desde CHAR(10) NOT NULL, hasta VARCHAR(10) NOT NULL DEFAULT '', tipo VARCHAR(12) NOT NULL,"
      . " estrategia VARCHAR(300) NOT NULL DEFAULT '', medios TEXT NOT NULL, linea VARCHAR(12) NOT NULL, audiencias VARCHAR(120) NOT NULL, responsable VARCHAR(40) NOT NULL, presupuesto BIGINT NOT NULL DEFAULT 0, activa TINYINT NOT NULL DEFAULT 1,"
      . " nota VARCHAR(300) NOT NULL DEFAULT '', id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL", 'KEY scm_mkt_campaigns_id (campana, id)');
    $this->ready = true;
  }

  /** @return list<string> */
  private static function list(mixed $raw): array
  {
    $list = json_decode((string) $raw, true);
    return is_array($list) ? array_values(array_map('strval', $list)) : [];
  }
}
