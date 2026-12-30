<?php

declare(strict_types=1);

namespace SCM\Commercial\Attribution;

use SCM\Core\Database;
use SCM\Core\Settings;

/**
 * Publicaciones de cada campaña (wp_scm_mkt_pieces). Cada una tiene una referencia que no cambia y va en utm_content o en el
 * mensaje («Ref. AR27ENE · Pieza IG114086R01»): así se sabe qué publicación exacta trajo al cliente, no solo la campaña.
 * Cada cambio es una fila nueva y vale la última. Reportes la lee (CampanasMercadeo).
 */
final class MarketingPieces
{
  public const NETWORKS = ['instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok', 'youtube' => 'YouTube', 'whatsapp' => 'WhatsApp', 'google' => 'Google', 'portal' => 'Portal inmobiliario', 'web' => 'Página web', 'impreso' => 'Impreso o QR', 'otra' => 'Otra'];
  public const FORMATS = ['imagen' => 'Imagen', 'carrusel' => 'Carrusel', 'video' => 'Video', 'historia' => 'Historia', 'anuncio' => 'Anuncio', 'enlace' => 'Enlace', 'otro' => 'Otro'];
  private const FIELDS = ['codigo', 'campana', 'red', 'cuenta', 'formato', 'publicada', 'tipo', 'linea', 'inmueble', 'objetivo', 'responsable', 'activa'];

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db, private Settings $settings)
  {
    $this->table = $db->table('scm_mkt_pieces');
  }

  /** Lo vigente de cada publicación, de la más nueva a la más vieja. @return array<string,array<string,mixed>> codigo => fila */
  public function all(): array
  {
    $this->prepare();
    $out = [];
    foreach ($this->db->getResults("SELECT * FROM `{$this->table}` ORDER BY id") as $row) $out[(string) $row['codigo']] = ['activa' => (int) $row['activa'] === 1] + $row;
    return array_reverse($out, true);
  }

  /** @param array<string,mixed> $input @return string La referencia. */
  public function save(array $input, string $employee, int $now): string
  {
    $current = $this->all();
    $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', AttributionInput::text($input, 'codigo', 40)));
    $editing = AttributionInput::text($input, 'id', 12) !== '';
    if (preg_match('/^(?=.*[A-Z])(?=.*\d)[A-Z0-9]{5,24}$/', $code) !== 1) throw new \InvalidArgumentException('La referencia va de 5 a 24 letras y números, con las dos cosas. Ejemplo: IG114086R01.');
    if ($editing !== isset($current[$code])) throw new \InvalidArgumentException($editing ? 'La referencia no se cambia porque ya puede estar publicada. Crea otra.' : 'Esa referencia ya es de otra publicación.');
    $campaigns = (new MarketingCampaigns($this->db, $this->settings))->all();
    if (in_array($code, array_column($campaigns, 'codigo'), true)) throw new \InvalidArgumentException('Ese código ya es de una campaña. Usa otro para la publicación.');
    $campaign = AttributionInput::text($input, 'campana', 20);
    if (!isset($campaigns[$campaign])) throw new \InvalidArgumentException('Elige la campaña de esta publicación.');
    if ($editing && (string) $current[$code]['campana'] !== $campaign) throw new \InvalidArgumentException('Una publicación no cambia de campaña. Crea otra.');
    $day = AttributionInput::day($input, 'publicada');
    if ($day === '') throw new \InvalidArgumentException('Elige qué día se publica.');
    $property = AttributionInput::text($input, 'inmueble', 12);
    if ($property !== '' && (!ctype_digit($property) || $this->db->getVar('SELECT `_ID` FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE `codigo` = ? LIMIT 1', [$property]) === null)) throw new \InvalidArgumentException('No hay un inmueble con ese código.');
    $responsible = AttributionInput::text($input, 'responsable', 40);
    if ($responsible === '' || $this->db->getVar('SELECT nombre FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE id_empleado = ? LIMIT 1', [$responsible]) === null) throw new \InvalidArgumentException('Elige quién responde por la publicación.');
    $row = ['codigo' => $code, 'campana' => $campaign, 'red' => AttributionInput::choice($input, 'red', self::NETWORKS, 'Elige dónde se publica.'), 'cuenta' => AttributionInput::text($input, 'cuenta', 80),
      'formato' => AttributionInput::choice($input, 'formato', self::FORMATS, 'Elige el formato.'), 'publicada' => $day, 'tipo' => AttributionInput::choice($input, 'tipo', MarketingCampaigns::TYPES, 'Elige si es pagada o sin pauta.'),
      'linea' => AttributionInput::choice($input, 'linea', MarketingCampaigns::LINES, 'Elige si es de arriendo, de venta o de las dos.'), 'inmueble' => $property, 'objetivo' => AttributionInput::text($input, 'objetivo', 200), 'responsable' => $responsible,
      'activa' => AttributionInput::text($input, 'activa', 2) === '0' ? 0 : 1];
    $note = AttributionInput::text($input, 'nota', 300);
    if ($editing) {
      $before = ['activa' => $current[$code]['activa'] ? 1 : 0] + $current[$code];
      if (array_filter(self::FIELDS, static fn(string $key): bool => (string) $before[$key] !== (string) $row[$key]) === []) throw new \InvalidArgumentException('No cambiaste nada de la publicación.');
      if ($note === '') throw new \InvalidArgumentException('Escribe por qué la cambias.');
    }
    $this->db->insert($this->table, $row + ['nota' => $note, 'id_empleado' => $employee, 'fecha' => $now]);
    return $code;
  }

  public function prepare(): void
  {
    if ($this->ready) return;
    AttributionInput::table($this->db, $this->table, "codigo VARCHAR(24) NOT NULL, campana VARCHAR(20) NOT NULL, red VARCHAR(20) NOT NULL, cuenta VARCHAR(80) NOT NULL DEFAULT '', formato VARCHAR(20) NOT NULL, publicada CHAR(10) NOT NULL, tipo VARCHAR(12) NOT NULL, linea VARCHAR(12) NOT NULL,"
      . " inmueble VARCHAR(12) NOT NULL DEFAULT '', objetivo VARCHAR(200) NOT NULL DEFAULT '', responsable VARCHAR(40) NOT NULL, activa TINYINT NOT NULL DEFAULT 1, nota VARCHAR(300) NOT NULL DEFAULT '', id_empleado VARCHAR(40) NOT NULL DEFAULT '', fecha BIGINT NOT NULL", 'KEY scm_mkt_pieces_code (codigo, id)');
    $this->ready = true;
  }
}
