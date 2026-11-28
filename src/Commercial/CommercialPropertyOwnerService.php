<?php

declare(strict_types=1);

namespace SCM\Commercial;

use PDO;
use SCM\Core\Auth;
use SCM\Core\Database;

/**
 * Propietario del inmueble en Ingresar inmueble: se busca por nombre o documento (como en el mandato) o se registra
 * con los campos del formulario "Añadir propietario" de JetFormBuilder y la lógica del hook
 * `registro-propietario-v1` (fila en `wp_jet_cct_propietarios`). Un documento ya registrado nunca se duplica: se
 * devuelve esa ficha para usarla.
 */
final class CommercialPropertyOwnerService
{
  /** Glosarios del formulario "Añadir propietario". */
  public const GLOSSARY_PERSON_TYPE = 272;
  public const GLOSSARY_DOCUMENT_TYPE = 1;
  public const GLOSSARY_SEX = 1047;

  /** @var array<string,list<string>> */
  private array $columns = [];

  public function __construct(private Database $db, private CommercialPropertyEntryService $entry) {}

  /**
   * Propietarios por nombre o documento (mínimo 3 caracteres), solo para quien puede ingresar el inmueble de la tarea.
   * @return list<array{id:string,nombre:string,documento:string,celular:string,correo:string,label:string}>
   */
  public function search(int $taskId, string $query): array
  {
    $this->entry->task($taskId);
    $query = trim(mb_substr($query, 0, 80));
    if (mb_strlen($query, 'UTF-8') < 3) return [];
    $like = '%' . $query . '%';
    $digits = (string) preg_replace('/\D/', '', $query);
    $sql = 'SELECT `_ID`, nombre, documento, celular, correo FROM `' . $this->db->table('jet_cct_propietarios') . '` WHERE nombre LIKE ? OR documento LIKE ?';
    $params = [$like, $like];
    // Los documentos guardados pueden tener puntos o guiones: también se buscan por sus dígitos.
    if (strlen($digits) >= 4) { $sql .= ' OR REPLACE(REPLACE(REPLACE(documento, \'.\', \'\'), \'-\', \'\'), \' \', \'\') LIKE ?'; $params[] = '%' . $digits . '%'; }
    return array_map([self::class, 'summary'], $this->db->getResults($sql . ' ORDER BY nombre ASC LIMIT 15', $params));
  }

  /** @return array{id:string,nombre:string,documento:string,celular:string,correo:string,label:string}|null */
  public function find(int $id): ?array
  {
    if ($id <= 0) return null;
    $row = $this->db->getRow('SELECT `_ID`, nombre, documento, celular, correo FROM `' . $this->db->table('jet_cct_propietarios') . '` WHERE `_ID` = ? LIMIT 1', [$id]);
    return $row ? self::summary($row) : null;
  }

  /**
   * Opciones del registro: tipo de persona, tipo de documento y sexo (glosarios), países con su indicativo y
   * departamentos y ciudades (los mismos catálogos de la ubicación del inmueble).
   * @return array<string,list<array<string,string>>>
   */
  public function options(): array
  {
    $catalogs = $this->entry->options();
    $countries = [];
    $paises = $this->db->table('jet_cct_paises');
    if (in_array('codigo', $this->columns('jet_cct_paises'), true)) {
      foreach ($this->db->getResults('SELECT pais, codigo FROM `' . $paises . '` ORDER BY pais ASC') as $row) {
        if (trim((string) $row['codigo']) !== '') $countries[] = ['value'=>trim((string) $row['codigo']), 'label'=>trim((string) $row['pais']), 'pais'=>trim((string) $row['pais'])];
      }
    }
    return [
      'tipo_persona' => $this->glossary(self::GLOSSARY_PERSON_TYPE),
      'tipo_documento' => $this->glossary(self::GLOSSARY_DOCUMENT_TYPE),
      'sexo' => $this->glossary(self::GLOSSARY_SEX),
      'indicativo' => $countries,
      'departamento' => array_map(static fn(array $row): array => ['value'=>$row['value'], 'label'=>$row['label'], 'pais'=>(string) ($row['pais'] ?? '')], $catalogs['departamento'] ?? []),
      'ciudad' => array_map(static fn(array $row): array => ['value'=>$row['value'], 'label'=>$row['label'], 'departamento'=>(string) ($row['departamento'] ?? '')], $catalogs['ciudad'] ?? []),
    ];
  }

  /**
   * Registra el propietario como el hook `registro-propietario-v1`. Si el documento ya existe, devuelve esa ficha
   * sin cambiarla (el formulario de WordPress tampoco deja registrar un documento repetido).
   * @param array<string,mixed> $input
   * @return array{owner:array{id:string,nombre:string,documento:string,celular:string,correo:string,label:string},created:bool,message:string}
   */
  public function register(int $taskId, array $input): array
  {
    $this->entry->task($taskId);
    $v = static fn(string $key): string => trim(strip_tags((string) (is_scalar($input[$key] ?? null) ? $input[$key] : '')));
    $options = $this->options();
    $data = [
      'tipo_persona'=>$v('tipo_persona'), 'nombre'=>$v('nombre'), 'tipo_documento'=>$v('tipo_documento'),
      // Sin puntos ni espacios, como pide el formulario original ("No colocar puntos en el documento").
      'documento'=>(string) preg_replace('/[\s.,]+/', '', $v('documento')), 'expedicion'=>$v('expedicion'),
      'indicativo'=>$v('indicativo'), 'celular'=>(string) preg_replace('/\D/', '', $v('celular')), 'correo'=>mb_strtolower($v('correo')),
      'direccion'=>$v('direccion'), 'departamento'=>$v('departamento'), 'ciudad'=>$v('ciudad'), 'sexo'=>$v('sexo'),
    ];
    $labels = ['tipo_persona'=>'el tipo de persona', 'nombre'=>'el nombre', 'tipo_documento'=>'el tipo de documento', 'documento'=>'el documento', 'expedicion'=>'el lugar de expedición',
      'indicativo'=>'el país', 'celular'=>'el celular', 'correo'=>'el correo', 'direccion'=>'la dirección', 'departamento'=>'el departamento', 'ciudad'=>'la ciudad', 'sexo'=>'el sexo'];
    foreach ($labels as $key => $label) {
      if ($data[$key] === '') throw new \InvalidArgumentException('Escribe ' . $label . ' del propietario.');
      if (mb_strlen($data[$key]) > 255) throw new \InvalidArgumentException('Revisa ' . $label . ' del propietario: es demasiado largo.');
    }
    foreach (['tipo_persona','tipo_documento','sexo','indicativo','departamento','ciudad'] as $key) {
      if (!in_array($data[$key], array_column($options[$key], 'value'), true)) throw new \InvalidArgumentException('Elige una opción válida en ' . $labels[$key] . ' del propietario.');
    }
    if (!filter_var($data['correo'], FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Escribe un correo válido del propietario.');
    if (strlen($data['celular']) < 7 || strlen($data['celular']) > 15) throw new \InvalidArgumentException('Escribe un celular válido del propietario.');
    $juridica = in_array(mb_strtolower($data['tipo_persona']), ['juridica', 'jurídica'], true);
    $data['nombre_juridico'] = $juridica ? $v('representante_legal') : 'No aplica';
    $data['documento_juridico'] = $juridica ? (string) preg_replace('/[\s.,]+/', '', $v('documento_legal')) : 'No aplica';
    if ($juridica && ($data['nombre_juridico'] === '' || $data['documento_juridico'] === '')) throw new \InvalidArgumentException('Escribe el nombre y el documento del representante legal.');
    $data['pais'] = (string) (array_values(array_filter($options['indicativo'], static fn(array $row): bool => $row['value'] === $data['indicativo']))[0]['pais'] ?? '');
    $birthday = $v('cumpleanos');
    if ($birthday !== '') {
      if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $birthday) || date('Y-m-d', (int) strtotime($birthday)) !== $birthday || $birthday > date('Y-m-d')) throw new \InvalidArgumentException('Revisa la fecha de cumpleaños del propietario.');
      $data['cumpleanos'] = (string) strtotime($birthday);
    }

    $existing = $this->byDocument($data['documento']);
    if ($existing !== null) return ['owner'=>$existing, 'created'=>false, 'message'=>'Ese documento ya estaba registrado a nombre de ' . $existing['nombre'] . ': quedó seleccionado como propietario.'];

    $employee = $this->db->getRow('SELECT id_empleado, id_sucursal FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE `_ID` = ?', [Auth::userId()]);
    if (!$employee || trim((string) $employee['id_empleado']) === '') throw new \RuntimeException('No se pudo identificar al funcionario.');
    $now = date('Y-m-d H:i:s');
    // cct_author_id con el id_empleado real (no el _ID de la sesión); la sucursal es la del funcionario, como id_sucursal del formulario.
    $row = ['cct_status'=>'publish', 'cct_author_id'=>(string) $employee['id_empleado'], 'cct_created'=>$now, 'cct_modified'=>$now, 'sucursal'=>(string) ($employee['id_sucursal'] ?? '')] + $data;
    $table = $this->db->table('jet_cct_propietarios');
    $this->db->insert($table, array_intersect_key($row, array_flip($this->columns('jet_cct_propietarios'))));
    $owner = $this->find((int) $this->db->lastInsertId());
    if ($owner === null) throw new \RuntimeException('No se pudo registrar el propietario.');
    return ['owner'=>$owner, 'created'=>true, 'message'=>'Propietario ' . $owner['nombre'] . ' registrado y seleccionado.'];
  }

  /** @return array{id:string,nombre:string,documento:string,celular:string,correo:string,label:string}|null */
  private function byDocument(string $document): ?array
  {
    $wanted = self::normalizeDocument($document);
    $digits = (string) preg_replace('/\D/', '', $wanted);
    if (strlen($digits) < 4) return null;
    $rows = $this->db->getResults('SELECT `_ID`, nombre, documento, celular, correo FROM `' . $this->db->table('jet_cct_propietarios') . '` WHERE REPLACE(REPLACE(REPLACE(documento, \'.\', \'\'), \'-\', \'\'), \' \', \'\') LIKE ? ORDER BY `_ID`', ['%' . $digits . '%']);
    foreach ($rows as $row) if (self::normalizeDocument((string) $row['documento']) === $wanted) return self::summary($row);
    return null;
  }

  /** Igual que normalizar_doc() de formularios/comun/propietarios.php (y CommercialMandateFormService). */
  public static function normalizeDocument(string $document): string
  {
    $doc = strtoupper((string) preg_replace('/[\s.,]+/', '', trim($document)));
    return str_replace('-', '', (string) preg_replace('/-\d$/', '', $doc));
  }

  /** @param array<string,mixed> $row @return array{id:string,nombre:string,documento:string,celular:string,correo:string,label:string} */
  private static function summary(array $row): array
  {
    $s = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
    return ['id'=>$s('_ID'), 'nombre'=>$s('nombre'), 'documento'=>$s('documento'), 'celular'=>$s('celular'), 'correo'=>$s('correo'),
      'label'=>$s('nombre') . ($s('documento') !== '' ? ' · ' . $s('documento') : '')];
  }

  /** @return list<array{value:string,label:string}> */
  private function glossary(int $id): array
  {
    $raw = $this->db->getVar('SELECT meta_fields FROM `' . $this->db->table('jet_post_types') . '` WHERE id = ? AND status = ?', [$id, 'glossary']);
    $items = @unserialize((string) $raw, ['allowed_classes'=>false]);
    $out = [];
    foreach (is_array($items) ? $items : [] as $item) {
      if (is_array($item) && is_scalar($item['value'] ?? null)) $out[] = ['value'=>(string) $item['value'], 'label'=>(string) (is_scalar($item['label'] ?? null) ? $item['label'] : $item['value'])];
    }
    return $out;
  }

  /** @return list<string> */
  private function columns(string $name): array
  {
    if (!isset($this->columns[$name])) {
      $table = $this->db->table($name);
      try {
        $this->columns[$name] = $this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
          ? array_column($this->db->getResults('PRAGMA table_info(`' . $table . '`)'), 'name')
          : $this->db->getCol('SHOW COLUMNS FROM `' . $table . '`');
      } catch (\Throwable) { $this->columns[$name] = []; }
    }
    return array_map('strval', $this->columns[$name]);
  }
}
