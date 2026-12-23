<?php

declare(strict_types=1);

namespace SCM\Commercial\PriceReview;

use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\CommercialPropertyEntryService;
use SCM\Commercial\MarketSamples\MarketSamples;
use SCM\Commercial\MarketSamples\SampleRules;
use SCM\Commercial\Tools\MarketStatsService;
use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\SharedNotificationsBridge;
use SCM\Support\StaffPanelLink;

/**
 * Revisión del valor por m² antes de publicar un inmueble (pedido de gerencia, 2026-12-14).
 *
 * Al publicar se calcula el valor por m² del inmueble (en propiedad horizontal, sobre el área privada) y se compara con el
 * promedio de la Calculadora de mercado para el mismo tipo de inmueble en su barrio (con pocas muestras, en su ruta), sin
 * el inmueble mismo y sin los atípicos del mercado. Si la variación pasa del máximo (Configuración › Inmuebles › Revisión
 * de precio m², 15 % de entrada) el inmueble no se publica: queda una revisión en Inmuebles › Precios atípicos, que llega a
 * los marcados en Notificaciones internas (gerencia). Ellos ven el inmueble con sus muestras y deciden: autorizar (y con
 * eso se publica enseguida, con sus avisos de publicación), enviarlo a actualizar o citar al consultor/a a una reunión. El consultor/a y quien intentó
 * publicarlo reciben siempre la decisión por correo y WhatsApp. La autorización vale mientras no cambien el precio ni el
 * área (huella); si después se publica dentro del rango, la revisión queda Corregida.
 */
final class CommercialPriceReview
{
  public const SETTING = 'commercial_property_price_review';
  /** variacion: máximo en % (por encima o por debajo del promedio); muestras: mínimo de inmuebles para comparar. */
  public const DEFAULTS = ['variacion' => 15, 'muestras' => 3];
  public const EVENT = 'inmueble_precio_atipico';
  /** Una muestra que gerencia envía a actualizar: al consultor/a de ese inmueble y copia a los marcados. */
  public const EVENT_SAMPLE = 'inmueble_muestra_actualizar';
  /** A los marcados (gerencia): la revisión pendiente, con el botón a la revisión (StaffPanelLink, firmado). */
  public const TEMPLATE_REQUEST = 'scm_inmueble_precio_atipico_funcionario_v1';
  /** Al consultor/a y a quien intentó publicarlo: la decisión, firmada por quien la tomó. */
  public const TEMPLATE_ANSWER = 'scm_inmueble_precio_atipico_respuesta_v1';
  public const DECISIONS = ['autorizar' => 'Autorizar la publicación', 'actualizar' => 'Enviar a actualizar', 'reunion' => 'Citar al consultor/a'];
  /**
   * Muestras: solo inmuebles que están en el mercado (públicos o en cierre), nunca arrendados, vendidos, ocupados, en
   * borrador ni retirados (pedido de gerencia, 2026-12-14).
   */
  public const SAMPLE_STATES = ['Publico', 'En cierre', 'En proceso de cierre'];
  /** Tope de muestras guardadas por modo en la revisión. */
  private const MAX_ITEMS = 80;

  private PriceReviewRepository $reviews;
  /** @var callable(string|list<string>,string,string,array<string,mixed>):void */
  private $mail;
  /** @var callable(string,string,list<array<string,mixed>>,array<string,mixed>):void */
  private $whatsapp;
  /** @var array<string,string> */
  private array $routes = [];

  public function __construct(private Database $db, private Settings $settings, ?callable $mail = null, ?callable $whatsapp = null)
  {
    $this->reviews = new PriceReviewRepository($db);
    $this->mail = $mail ?? [new EmailQueue($db), 'enqueue'];
    $this->whatsapp = $whatsapp ?? static function (string $phone, string $template, array $components, array $options) use ($db): void {
      $bridge = new SharedNotificationsBridge($db);
      $queue = $bridge->queue();
      if ($queue !== null) $queue->enqueueWhatsAppOfficialTemplate($phone, $template, $components, $options + ['project_code' => $bridge->projectCode(), 'created_by' => 'control-servicios-comerciales']);
    };
  }

  /**
   * Alcance de Precios atípicos: quien ve Inmuebles de todo el equipo o revisa los precios (gerencia) ve todas (null);
   * los demás, las de sus inmuebles o las que intentaron publicar (su id_empleado; vacío = nada).
   */
  public static function scopeFor(?\SCM\Commercial\CommercialAccessPolicy $policy): ?string
  {
    if (!$policy instanceof \SCM\Commercial\CommercialAccessPolicy || $policy->canSeeAll('inmuebles') || $policy->canAct('inmueble_precio_atipico')) return null;
    return trim(Auth::employeeId());
  }

  public function repository(): PriceReviewRepository
  {
    return $this->reviews;
  }

  /** @return array{variacion:float,muestras:int} */
  public static function settingsFrom(?Settings $settings): array
  {
    try {
      $raw = $settings ? $settings->get(self::SETTING, []) : [];
    } catch (\Throwable) {
      $raw = [];
    }
    $raw = is_array($raw) ? $raw : [];
    $variation = is_numeric($raw['variacion'] ?? null) ? (float) $raw['variacion'] : (float) self::DEFAULTS['variacion'];
    $samples = is_numeric($raw['muestras'] ?? null) ? (int) $raw['muestras'] : self::DEFAULTS['muestras'];
    return ['variacion' => max(1.0, min(100.0, $variation)), 'muestras' => max(1, min(50, $samples))];
  }

  /** @param array<string,mixed> $data */
  public static function saveSettings(Settings $settings, array $data, int $userId): string
  {
    $variation = str_replace(',', '.', trim((string) ($data['variacion'] ?? '')));
    $samples = trim((string) ($data['muestras'] ?? ''));
    if (!is_numeric($variation) || (float) $variation < 1 || (float) $variation > 100) throw new \InvalidArgumentException('La variación máxima va de 1 % a 100 %.');
    if (!ctype_digit($samples) || (int) $samples < 1 || (int) $samples > 50) throw new \InvalidArgumentException('Las muestras mínimas van de 1 a 50 inmuebles.');
    $settings->set(self::SETTING, ['variacion' => round((float) $variation, 2), 'muestras' => (int) $samples], $userId);
    $settings->refresh();
    return 'Revisión del valor por m² guardada.';
  }

  /** @return array<string,mixed>|null Fila del inmueble en jet_cct_inmuebles. */
  public function property(int $code): ?array
  {
    return $code > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo = ? LIMIT 1', [(string) $code]) : null;
  }

  /**
   * Revisión del valor por m² de un inmueble (fila del CCT o lo que trae el formulario).
   * @param array<string,mixed> $property
   * @return array{checked:bool,atypical:bool,limit:float,min_samples:int,rph:bool,area:float,area_label:string,tipo:string,barrio:string,fingerprint:string,reason:string,modes:list<array<string,mixed>>}
   */
  public function evaluate(array $property, string $code = ''): array
  {
    $config = self::settingsFrom($this->settings);
    $area = MarketStatsService::area($property);
    $private = MarketStatsService::number($property['area_privada'] ?? '');
    $rph = MarketStatsService::isRph($property['pertenece_copropiedad'] ?? '');
    // Amoblado se compara solo con amoblados y sin amoblar solo con sin amoblar: su precio no es comparable.
    $furnished = MarketStatsService::isYes($property['amoblado'] ?? '');
    $label = $area > 0 && $area === $private ? 'Área privada' : ($area > 0 && $area === MarketStatsService::number($property['area_terreno'] ?? '') ? 'Área del terreno' : 'Área construida');
    $type = trim((string) ($property['tipo_inmueble'] ?? ''));
    $barrio = trim((string) ($property['barrio'] ?? ''));
    $prices = PricePerMeter::prices($property);
    $out = ['checked' => false, 'atypical' => false, 'limit' => $config['variacion'], 'min_samples' => $config['muestras'], 'rph' => $rph, 'area' => $area, 'area_label' => $label,
      'tipo' => $type, 'barrio' => $barrio, 'amoblado' => $furnished, 'fingerprint' => PricePerMeter::fingerprint($prices, $area), 'reason' => '', 'modes' => [],
      'area_construida' => MarketStatsService::number($property['area_construida'] ?? '')];
    if ($type === '') return ['reason' => 'Elige el tipo de inmueble para revisar el valor por m².'] + $out;
    if ($prices === []) return ['reason' => 'Escribe el precio para revisar el valor por m².'] + $out;
    if ($area <= 0) return ['reason' => 'Escribe el área' . ($rph ? ' privada' : '') . ' para revisar el valor por m².'] + $out;

    foreach ($prices as $mode => $price) {
      $m2 = $price / $area;
      [$items, $scope, $withoutArea] = $this->comparables($type, $barrio, $mode, $code, $config['muestras'], $furnished);
      // Primero las del mismo barrio y área parecida (SampleRules): si se llega al tope guardado, no se pierden esas.
      $direct = static fn(array $item): int => SampleRules::reasons((string) $item['barrio'], (float) $item['area'], $barrio, $area) === [] ? 0 : 1;
      usort($items, static fn(array $a, array $b): int => $direct($a) <=> $direct($b));
      [$kept, $excluded] = PricePerMeter::withoutOutliers($items);
      $stats = PricePerMeter::stats(array_column($kept, 'm2'));
      $enough = $stats['n'] >= $config['muestras'];
      $variation = $enough ? PricePerMeter::variation($m2, $stats['mean']) : 0.0;
      $atypical = $enough && abs($variation) > $config['variacion'];
      $out['checked'] = $out['checked'] || $enough;
      $out['atypical'] = $out['atypical'] || $atypical;
      $out['modes'][] = ['modo' => $mode, 'precio' => $price, 'm2' => $m2, 'scope' => $scope, 'enough' => $enough, 'variation' => round($variation, 2), 'atypical' => $atypical,
        'stats' => array_map(static fn(float|int $v): float|int => is_float($v) ? round($v, 2) : $v, $stats), 'excluded' => count($excluded),
        'sin_area' => $withoutArea, 'administracion' => $mode === 'Arriendo' ? self::fee($property['precio_admin'] ?? null) : null,
        'items' => array_slice(array_merge(array_map(static fn(array $i): array => $i + ['excluido' => false], $kept), array_map(static fn(array $i): array => $i + ['excluido' => true], $excluded)), 0, self::MAX_ITEMS)];
    }
    if (!$out['checked']) $out['reason'] = 'No hay ' . $config['muestras'] . ' o más inmuebles parecidos (' . $type . ($furnished ? ' amoblado' : ' sin amoblar') . ($barrio !== '' ? ' en ' . $barrio . ' o su ruta' : '') . ') para comparar: se publica sin revisión del valor por m².';
    return $out;
  }

  /**
   * Revisión en vivo del formulario de publicar: lo que trae el formulario sobre lo guardado del inmueble, sin las muestras
   * (el listado de inmuebles solo lo ve quien revisa o tiene la vista completa de la Calculadora de mercado).
   * @param array<string,mixed> $input
   * @return array<string,mixed>
   */
  public function evaluateForm(int $code, array $input): array
  {
    $property = $this->property($code) ?? [];
    $derived = CommercialPropertyEntryService::derived($input);
    if (trim((string) ($derived['tipo_inmueble_1'] ?? '')) !== '') $property['tipo_inmueble'] = $derived['tipo_inmueble_1'];
    if (trim((string) ($derived['tipo_oferta_1'] ?? '')) !== '') $property['tipo_negocio'] = $derived['tipo_oferta_1'];
    if (is_scalar($input['barrio'] ?? null) && trim((string) $input['barrio']) !== '') $property['barrio'] = trim((string) $input['barrio']);
    foreach (['precio_venta', 'precio_arriendo'] as $field) {
      if (array_key_exists($field, $input) && is_scalar($input[$field])) $property[$field] = (string) PricePerMeter::money($input[$field]);
    }
    foreach (['area_construida', 'area_privada', 'area_terreno'] as $field) {
      if (array_key_exists($field, $input) && is_scalar($input[$field])) $property[$field] = (string) PricePerMeter::area($input[$field]);
    }
    if (array_key_exists('amoblado', $input)) {
      $value = $input['amoblado'];
      $property['amoblado'] = MarketStatsService::isYes(is_array($value) ? array_map('strval', $value) : (is_scalar($value) ? (string) $value : '')) ? 'Si' : 'No';
    }
    if (array_key_exists('pertenece_regimen', $input)) {
      $value = $input['pertenece_regimen'];
      $property['pertenece_copropiedad'] = (is_array($value) ? in_array('Si', array_map('strval', $value), true) : trim((string) $value) === 'Si') ? 'Si' : 'No';
    }
    $check = $this->evaluate($property, (string) $code);
    // A quien publica: el valor por m² del inmueble, el de su sector (promedio) y la variación; las muestras, solo gerencia.
    $check['modes'] = array_map(static fn(array $mode): array => array_intersect_key($mode, array_flip(['modo', 'precio', 'm2', 'enough', 'variation', 'atypical', 'scope'])) + ['sector' => (float) ($mode['stats']['mean'] ?? 0)], $check['modes']);
    $check['features'] = self::features($property, $input);
    $check['summary'] = $check['checked'] ? self::publicSummary($check) : '';
    // Sin muestras no se dice cuántas ni dónde se buscaron: eso es de gerencia.
    if (!$check['checked'] && $check['reason'] !== '' && str_starts_with($check['reason'], 'No hay ')) $check['reason'] = 'No hay suficientes inmuebles parecidos para comparar: se publica sin revisión del valor por m².';
    return $check;
  }

  /**
   * Resumen de lo que define el precio, para el paso Revisión de precio: lo escrito en el formulario o lo guardado.
   * @param array<string,mixed> $property @param array<string,mixed> $input
   * @return list<array{label:string,value:string}>
   */
  private static function features(array $property, array $input): array
  {
    $text = static function (string $key) use ($input, $property): string {
      $value = $input[$key] ?? ($property[$key] ?? '');
      if (is_array($value)) $value = implode(', ', array_map('strval', $value));
      return trim(strip_tags((string) $value));
    };
    $area = MarketStatsService::area($property);
    $rows = [
      ['Tipo de inmueble', trim((string) ($property['tipo_inmueble'] ?? ''))],
      ['Negocio', trim((string) ($property['tipo_negocio'] ?? ''))],
      ['Barrio', trim((string) ($property['barrio'] ?? ''))],
      ['Propiedad horizontal', MarketStatsService::isRph($property['pertenece_copropiedad'] ?? '') ? 'Sí' : 'No'],
      ['Amoblado', MarketStatsService::isYes($property['amoblado'] ?? '') ? 'Sí' : 'No'],
      ['Área usada', $area > 0 ? number_format($area, 2, ',', '.') . ' m²' : ''],
      ['Estrato', $text('estrato')],
      ['Habitaciones', $text('habitaciones')],
      ['Baños', $text('banos')],
      ['Parqueadero', $text('tiene_parqueadero')],
      ['Antigüedad', $text('antiguedad_inmueble')],
    ];
    return array_values(array_map(static fn(array $row): array => ['label' => $row[0], 'value' => $row[1]], array_filter($rows, static fn(array $row): bool => $row[1] !== '')));
  }
  /**
   * Antes de publicar: si el valor por m² se sale del rango y no hay una autorización para ese mismo precio y área, deja
   * (o actualiza) la revisión, avisa y no deja publicar.
   * @param array<string,mixed> $actor Quien publica (fila de funcionarios).
   * @return array<string,mixed> La revisión, si deja publicar.
   * @throws PriceReviewRequired
   */
  public function guardPublish(int $code, array $actor): array
  {
    $property = $this->property($code);
    if ($property === null) return ['checked' => false, 'atypical' => false];
    $check = $this->evaluate($property, (string) $code);
    if (!$check['atypical']) return $check;

    $fingerprint = $check['fingerprint'];
    $latest = $this->reviews->latest((string) $code);
    if ($latest !== null && (string) $latest['huella'] === $fingerprint) {
      if ($latest['estado'] === PriceReviewRepository::APPROVED) return $check;
      if ($latest['estado'] === PriceReviewRepository::RETURNED) {
        throw new PriceReviewRequired('El inmueble #' . $code . ' no se publicó: ' . trim((string) $latest['nombre_revisor']) . ' lo envió a actualizar por su valor por m² («' . trim((string) $latest['respuesta']) . '»). Corrige el precio o el área y vuelve a publicarlo.', (int) $latest['id'],
          self::blockDetails((int) $latest['id'], PriceReviewRepository::RETURNED, $check, trim((string) $latest['nombre_revisor']), trim((string) $latest['respuesta'])));
      }
    }

    $actorId = trim((string) ($actor['id_empleado'] ?? ''));
    $actorName = trim((string) ($actor['nombre'] ?? ''));
    $consultant = $this->employee(trim((string) ($property['id_funcionario'] ?? ''))) ?? ['id_empleado' => trim((string) ($property['id_funcionario'] ?? '')), 'nombre' => trim((string) ($property['funcionario'] ?? '')), 'correo' => '', 'celular' => ''];
    $summary = self::publicSummary($check);
    $variation = self::worst($check);
    $snapshot = json_encode($this->describeSamples($check), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $open = $this->reviews->forCode((string) $code, [PriceReviewRepository::PENDING])[0] ?? null;
    $event = ['fecha' => date('Y-m-d H:i:s'), 'quien' => $actorName, 'accion' => 'Intentó publicar', 'detalle' => $summary];
    if ($open !== null) {
      $id = (int) $open['id'];
      $changed = (string) $open['huella'] !== $fingerprint;
      $this->reviews->update($id, ['datos' => $snapshot, 'huella' => $fingerprint, 'resumen' => mb_substr($summary, 0, 500), 'variacion' => $variation, 'tipo' => $check['tipo'], 'barrio' => $check['barrio'],
        'id_publicador' => $actorId, 'nombre_publicador' => $actorName, 'intentos' => (int) $open['intentos'] + 1, 'historial' => self::appendHistory((string) $open['historial'], $event)]);
    } else {
      $changed = true;
      $id = $this->reviews->insert(['codigo' => (string) $code, 'id_consultor' => trim((string) ($consultant['id_empleado'] ?? '')), 'nombre_consultor' => trim((string) ($consultant['nombre'] ?? '')),
        'id_publicador' => $actorId, 'nombre_publicador' => $actorName, 'tipo' => $check['tipo'], 'barrio' => $check['barrio'], 'resumen' => mb_substr($summary, 0, 500), 'variacion' => $variation,
        'huella' => $fingerprint, 'datos' => $snapshot, 'historial' => self::appendHistory('[]', $event)]);
    }
    if ($changed) $this->notifyRequest($id, $code, $check, $consultant, $actor);
    throw new PriceReviewRequired('El inmueble #' . $code . ' no se publicó: su valor por m² se sale del rango permitido (' . $summary . '; máximo ±' . self::percent($check['limit']) . '). Quedó en revisión #' . $id
      . ' (Inmuebles › Precios atípicos) y avisamos a gerencia para que la autorice, la mande a actualizar o cite al consultor/a. También puedes corregir el precio o el área y volver a publicar.', $id,
      self::blockDetails($id, PriceReviewRepository::PENDING, $check));
  }

  /**
   * Para la tarjeta del formulario cuando no deja publicar: el estado de la revisión y, de cada precio, su valor por m², el
   * del sector y la variación (sin muestras). @param array<string,mixed> $check @return array<string,mixed>
   */
  private static function blockDetails(int $id, string $state, array $check, string $reviewer = '', string $answer = ''): array
  {
    $modes = [];
    foreach ($check['modes'] as $mode) {
      if (empty($mode['enough'])) continue;
      $modes[] = ['modo' => (string) $mode['modo'], 'precio' => self::money((float) $mode['precio']), 'm2' => self::money((float) $mode['m2']), 'sector' => self::money((float) $mode['stats']['mean']),
        'scope' => (string) $mode['scope'], 'variacion' => self::signed((float) $mode['variation']), 'atipico' => (bool) $mode['atypical']];
    }
    return ['id' => $id, 'estado' => $state, 'limite' => '±' . self::percent((float) $check['limit']), 'area' => $check['area_label'] . ': ' . number_format((float) $check['area'], 2, ',', '.') . ' m²' . ($check['rph'] ? ' (propiedad horizontal)' : ''),
      'modos' => $modes, 'revisor' => $reviewer, 'respuesta' => $answer, 'url' => StaffPanelLink::openUrl(StaffPanelLink::PRICE_REVIEWS, $id)];
  }

  /** El inmueble se eliminó sin publicarse: su revisión abierta se cierra para que no siga en Precios atípicos. */
  public function markDeleted(int $code, string $actorName, string $reason): void
  {
    foreach ($this->reviews->forCode((string) $code, PriceReviewRepository::OPEN) as $review) {
      $this->reviews->update((int) $review['id'], ['estado' => PriceReviewRepository::FIXED,
        'historial' => self::appendHistory((string) $review['historial'], ['fecha' => date('Y-m-d H:i:s'), 'quien' => $actorName, 'accion' => 'Inmueble eliminado', 'detalle' => $reason])]);
    }
  }

  /** Después de publicar: la autorización usada queda con su fecha y lo pendiente o devuelto, como Corregido. */
  public function markPublished(int $code, string $actorName): void
  {
    $now = date('Y-m-d H:i:s');
    foreach ($this->reviews->forCode((string) $code, [PriceReviewRepository::APPROVED]) as $review) {
      if (trim((string) $review['publicado']) !== '') continue;
      $this->reviews->update((int) $review['id'], ['publicado' => $now, 'historial' => self::appendHistory((string) $review['historial'], ['fecha' => $now, 'quien' => $actorName, 'accion' => 'Publicado con la autorización', 'detalle' => ''])]);
    }
    foreach ($this->reviews->forCode((string) $code, [PriceReviewRepository::PENDING, PriceReviewRepository::RETURNED]) as $review) {
      $this->reviews->update((int) $review['id'], ['estado' => PriceReviewRepository::FIXED, 'publicado' => $now,
        'historial' => self::appendHistory((string) $review['historial'], ['fecha' => $now, 'quien' => $actorName, 'accion' => 'Publicado dentro del rango', 'detalle' => 'Se corrigió el precio o el área.'])]);
    }
  }

  /**
   * Inmuebles › Precios atípicos. $person null = todo el equipo; id_empleado = las de sus inmuebles o las que intentó publicar.
   * @param array<string,mixed> $filters
   * @return array{rows:list<array<string,mixed>>,counts:array<string,int>,estado:string,selected:int,reglas:bool}
   */
  public function listing(array $filters, ?string $person): array
  {
    $state = trim((string) ($filters['estado_revision'] ?? ''));
    if (!isset(PriceReviewRepository::STATES[$state])) $state = PriceReviewRepository::PENDING;
    $selected = (int) ($filters['pa_id'] ?? 0);
    // El enlace del aviso abre esa revisión, esté en el estado que esté.
    if ($selected > 0 && ($review = $this->reviews->find($selected)) !== null && ($person === null || in_array($person, [(string) $review['id_consultor'], (string) $review['id_publicador']], true))) {
      $state = (string) $review['estado'];
    }
    $rows = array_map(static function (array $row): array {
      $data = json_decode((string) ($row['datos'] ?? ''), true);
      $history = json_decode((string) ($row['historial'] ?? ''), true);
      return ['check' => is_array($data) ? $data : [], 'events' => is_array($history) ? $history : []] + $row;
    }, $this->reviews->search($state, $person, trim((string) ($filters['busqueda'] ?? ''))));
    // Reglas del 2.4D y muestras externas: en prueba con una persona (Configuración › Seguimiento y calidad › Activación).
    return ['rows' => $rows, 'counts' => $this->reviews->counts($person), 'estado' => $state, 'selected' => $selected, 'reglas' => MarketSamples::enabledFor($this->settings, Auth::employeeId())];
  }

  public function pendingCount(?string $person): int
  {
    try {
      return $this->reviews->counts($person)[PriceReviewRepository::PENDING];
    } catch (\Throwable $error) {
      error_log('[precio-m2] No se pudieron contar las revisiones: ' . $error->getMessage());
      return 0;
    }
  }

  /**
   * Decisión de quien revisa: autorizar, enviar a actualizar o citar al consultor/a (la reunión la deja pendiente).
   * Al autorizar, $publish publica el inmueble enseguida (CommercialPropertyOperationService::publish con $authorized), con
   * sus avisos de publicación; si no se puede (falta la portada, el video…), la autorización queda y el aviso lo dice.
   * @param array<string,mixed> $reviewer Fila de funcionarios.
   * @param (callable(int):array{message:string})|null $publish
   * @return array{message:string,estado:string,publicado?:bool}
   */
  public function resolve(int $id, string $decision, string $comment, string $meeting, array $reviewer, ?callable $publish = null): array
  {
    if (!isset(self::DECISIONS[$decision])) throw new \InvalidArgumentException('Elige qué hacer con el inmueble.');
    $comment = mb_substr(trim(strip_tags($comment)), 0, 2000);
    if (mb_strlen($comment) < 3) throw new \InvalidArgumentException($decision === 'autorizar' ? 'Escribe por qué se autoriza el precio (queda en la revisión).' : ($decision === 'reunion' ? 'Escribe qué se va a revisar en la reunión.' : 'Escribe qué debe actualizar el consultor/a.'));
    $review = $this->reviews->find($id);
    if ($review === null) throw new \InvalidArgumentException('No se encontró la revisión #' . $id . '.');
    if ($review['estado'] !== PriceReviewRepository::PENDING) throw new \InvalidArgumentException('La revisión #' . $id . ' ya fue resuelta (' . mb_strtolower(PriceReviewRepository::STATES[(string) $review['estado']] ?? (string) $review['estado']) . ').');
    $reviewerId = trim((string) ($reviewer['id_empleado'] ?? ''));
    $reviewerName = trim((string) ($reviewer['nombre'] ?? ''));
    $now = date('Y-m-d H:i:s');
    $code = (string) $review['codigo'];

    if ($decision === 'reunion') {
      $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', trim($meeting)) ?: \DateTimeImmutable::createFromFormat('!Y-m-d H:i', trim($meeting));
      if (!$date) throw new \InvalidArgumentException('Elige la fecha y la hora de la reunión.');
      if ($date->getTimestamp() < time() - 3600) throw new \InvalidArgumentException('La reunión debe ser en una fecha que no haya pasado.');
      $when = $date->format('Y-m-d H:i:s');
      $this->reviews->update($id, ['reunion' => $when, 'reunion_nota' => $comment, 'revisado_por' => $reviewerId, 'nombre_revisor' => $reviewerName,
        'historial' => self::appendHistory((string) $review['historial'], ['fecha' => $now, 'quien' => $reviewerName, 'accion' => 'Citó al consultor/a para el ' . self::dateLabel($when), 'detalle' => $comment])]);
      $text = 'Reunión el ' . self::dateLabel($when) . ' para revisar el precio; el inmueble sigue sin publicar';
      $this->notifyAnswer($review, $text, $comment, $reviewer);
      return ['message' => 'Reunión agendada para el ' . self::dateLabel($when) . '. Le avisamos al consultor/a y a quien intentó publicarlo.', 'estado' => PriceReviewRepository::PENDING];
    }

    $state = $decision === 'autorizar' ? PriceReviewRepository::APPROVED : PriceReviewRepository::RETURNED;
    $action = $decision === 'autorizar' ? 'Autorizó la publicación con este precio' : 'Envió a actualizar';
    if (!$this->reviews->resolve($id, $state, ['revisado_por' => $reviewerId, 'nombre_revisor' => $reviewerName, 'respuesta' => $comment, 'revisado' => $now,
      'historial' => self::appendHistory((string) $review['historial'], ['fecha' => $now, 'quien' => $reviewerName, 'accion' => $action, 'detalle' => $comment])])) {
      throw new \InvalidArgumentException('La revisión #' . $id . ' ya fue resuelta por otra persona.');
    }
    if ($decision !== 'autorizar') {
      $this->notifyAnswer($review, 'Enviado a actualizar: corrija el precio o el área antes de publicarlo', $comment, $reviewer);
      return ['message' => 'Inmueble #' . $code . ' enviado a actualizar. Le avisamos al consultor/a y a quien intentó publicarlo.', 'estado' => $state];
    }
    $published = false; $failure = '';
    if ($publish !== null) {
      try { $publish((int) $code); $published = true; }
      catch (\Throwable $exception) {
        $failure = $exception instanceof \InvalidArgumentException || $exception instanceof \SCM\Commercial\CommercialSignAccessDenied ? $exception->getMessage() : 'No se pudo publicar en este momento.';
        if (!($exception instanceof \InvalidArgumentException)) error_log('[precio-m2] Publicar al autorizar #' . $code . ': ' . $exception->getMessage());
        $fresh = $this->reviews->find($id);
        $this->reviews->update($id, ['historial' => self::appendHistory((string) ($fresh['historial'] ?? '[]'), ['fecha' => date('Y-m-d H:i:s'), 'quien' => $reviewerName, 'accion' => 'No se pudo publicar al autorizar', 'detalle' => $failure])]);
      }
    }
    $text = $published ? 'Autorizada y publicada en la página web y los portales con el precio actual'
      : ($failure !== '' ? 'Autorizada con el precio actual, pero no se pudo publicar (' . rtrim($failure, '.') . '); complete lo que falta y publíquelo desde Inmuebles' : 'Autorizada la publicación con el precio actual; ya se puede publicar');
    $this->notifyAnswer($review, $text, $comment, $reviewer);
    return ['message' => $published
      ? 'Inmueble #' . $code . ' autorizado y publicado. Se enviaron los avisos de publicación y le avisamos al consultor/a y a quien intentó publicarlo.'
      : ($failure !== '' ? 'Precio del inmueble #' . $code . ' autorizado, pero no se pudo publicar: ' . $failure . ' Le avisamos al consultor/a para que complete lo que falta y lo publique.'
        : 'Publicación del inmueble #' . $code . ' autorizada. Le avisamos al consultor/a y a quien intentó publicarlo: ya puede publicarse con este precio.'), 'estado' => $state, 'publicado' => $published];
  }

  /**
   * Recalcular una revisión abierta (pendiente o enviada a actualizar) con los datos actuales del inmueble y las reglas
   * de hoy (muestras, variación máxima). Si sigue fuera del rango, se actualizan sus valores; si ya quedó dentro (o sin
   * muestras para comparar), pasa a Corregidos y el inmueble se publica normal. Queda en el historial; sin avisos.
   * @param array<string,mixed> $actor Fila de funcionarios.
   * @return array{message:string,estado:string}
   */
  public function recalculate(int $id, array $actor): array
  {
    $review = $this->reviews->find($id);
    if ($review === null) throw new \InvalidArgumentException('No se encontró la revisión #' . $id . '.');
    if (!in_array($review['estado'], [PriceReviewRepository::PENDING, PriceReviewRepository::RETURNED], true) || trim((string) $review['publicado']) !== '') {
      throw new \InvalidArgumentException('La revisión #' . $id . ' ya está cerrada: solo se recalculan las pendientes o enviadas a actualizar.');
    }
    $code = (int) $review['codigo'];
    $property = $this->property($code);
    if ($property === null) throw new \InvalidArgumentException('No se encontró el inmueble #' . $code . '.');
    $check = $this->describeSamples($this->evaluate($property, (string) $code));
    $actorName = trim((string) ($actor['nombre'] ?? ''));
    $before = trim((string) $review['resumen']);
    $after = $check['checked'] ? self::publicSummary($check) : (string) $check['reason'];
    $now = date('Y-m-d H:i:s');
    // Qué muestras salieron, entraron o cambiaron de valor: sin eso no se sabe si cambió el inmueble o con qué se compara.
    $old = json_decode((string) $review['datos'], true);
    $changes = $this->sampleChanges(is_array($old) ? $old : [], $check);
    $note = self::changesText($changes);
    $data = ['datos' => json_encode($check, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'huella' => $check['fingerprint'], 'tipo' => $check['tipo'], 'barrio' => $check['barrio'], 'variacion' => self::worst($check)];
    if ($check['checked']) $data['resumen'] = mb_substr($after, 0, 500);
    if ($check['atypical']) {
      $this->reviews->update($id, $data + ['historial' => self::appendHistory((string) $review['historial'], ['fecha' => $now, 'quien' => $actorName, 'accion' => 'Recalculó con los datos y las muestras actuales; sigue fuera del rango', 'detalle' => 'Antes: ' . $before . '. Ahora: ' . $after, 'muestras' => $changes])]);
      return ['message' => 'Revisión #' . $id . ' recalculada: sigue fuera del rango (' . $after . ').' . $note, 'estado' => (string) $review['estado']];
    }
    $this->reviews->update($id, $data + ['estado' => PriceReviewRepository::FIXED, 'historial' => self::appendHistory((string) $review['historial'], ['fecha' => $now, 'quien' => $actorName, 'accion' => 'Recalculó con los datos y las muestras actuales; ya está dentro del rango', 'detalle' => 'Antes: ' . $before . '. Ahora: ' . $after, 'muestras' => $changes])]);
    return ['message' => 'Revisión #' . $id . ' recalculada: ya está dentro del rango (' . $after . '). Pasó a Corregidos y el inmueble se publica normal.' . $note, 'estado' => PriceReviewRepository::FIXED];
  }

  /**
   * Muestras que salieron (con su motivo de hoy), entraron o cambiaron de valor entre dos cálculos de la misma revisión.
   * @param array<string,mixed> $old @param array<string,mixed> $new
   * @return list<array{modo:string,antes:int,ahora:int,salieron:list<array<string,mixed>>,entraron:list<array<string,mixed>>,cambiaron:list<array<string,mixed>>}>
   */
  private function sampleChanges(array $old, array $new): array
  {
    $byMode = static function (array $check): array {
      $out = [];
      foreach ($check['modes'] ?? [] as $mode) {
        $out[(string) $mode['modo']] = [];
        foreach ($mode['items'] ?? [] as $item) if (trim((string) ($item['codigo'] ?? '')) !== '') $out[(string) $mode['modo']][(string) $item['codigo']] = $item;
      }
      return $out;
    };
    [$before, $after] = [$byMode($old), $byMode($new)];
    $line = static fn(array $item): array => ['codigo' => (string) $item['codigo'], 'barrio' => (string) ($item['barrio'] ?? ''), 'area' => round((float) ($item['area'] ?? 0), 2), 'm2' => round((float) ($item['m2'] ?? 0), 2)];
    $out = [];
    foreach ($after as $mode => $items) {
      if (!isset($before[$mode])) continue;
      $gone = array_diff_key($before[$mode], $items);
      $changed = [];
      foreach (array_intersect_key($items, $before[$mode]) as $code => $item) {
        $was = $line($before[$mode][$code]);
        if (abs($was['m2'] - $line($item)['m2']) >= 1) $changed[] = $line($item) + ['m2_antes' => $was['m2']];
      }
      $out[] = ['modo' => (string) $mode, 'antes' => count($before[$mode]), 'ahora' => count($items),
        'salieron' => array_values(array_map(fn(array $item): array => $line($item) + ['motivo' => $this->goneReason($item, (string) $mode, $new)], $gone)),
        'entraron' => array_values(array_map($line, array_diff_key($items, $before[$mode]))), 'cambiaron' => $changed];
    }
    return $out;
  }

  /** Por qué una muestra ya no entra, con lo que tiene hoy su ficha. @param array<string,mixed> $item @param array<string,mixed> $check */
  private function goneReason(array $item, string $mode, array $check): string
  {
    $row = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo = ? LIMIT 1', [(string) $item['codigo']]);
    if ($row === null) return 'ya no está registrado';
    $state = trim((string) ($row['estado'] ?? ''));
    if (!in_array($state, self::SAMPLE_STATES, true)) return 'ahora está ' . ($state !== '' ? $state : 'sin estado');
    if (trim((string) ($row['tipo_inmueble'] ?? '')) !== (string) ($check['tipo'] ?? '')) return 'ahora es ' . (trim((string) ($row['tipo_inmueble'] ?? '')) ?: 'de otro tipo');
    if (MarketStatsService::area($row) <= 0) return 'ya no tiene el área registrada';
    if (MarketStatsService::number($row[$mode === 'Venta' ? 'precio_venta' : 'precio_arriendo'] ?? '') <= 0) return 'ya no tiene precio de ' . mb_strtolower($mode);
    if (MarketStatsService::isYes($row['amoblado'] ?? '') !== !empty($check['amoblado'])) return empty($check['amoblado']) ? 'ahora está amoblado' : 'ya no está amoblado';
    if (trim((string) ($row['barrio'] ?? '')) !== trim((string) ($item['barrio'] ?? ''))) return 'ahora está en ' . (trim((string) ($row['barrio'] ?? '')) ?: 'otro barrio');
    return 'ya hay muestras suficientes más cerca';
  }

  /** @param list<array<string,mixed>> $changes */
  private static function changesText(array $changes): string
  {
    $count = static fn(string $key): int => array_sum(array_map(static fn(array $mode): int => count($mode[$key]), $changes));
    [$gone, $new, $moved] = [$count('salieron'), $count('entraron'), $count('cambiaron')];
    if ($changes === []) return '';
    if ($gone + $new + $moved === 0) return ' Las muestras son las mismas.';
    return ' Muestras: ' . $gone . ($gone === 1 ? ' salió, ' : ' salieron, ') . $new . ($new === 1 ? ' entró y ' : ' entraron y ') . $moved . ($moved === 1 ? ' cambió' : ' cambiaron') . ' de valor. El detalle está en el historial.';
  }

  /**
   * Gerencia, revisando un precio atípico, envía a actualizar un inmueble de las muestras (su precio o su área no cuadran
   * con el sector). Le llega a su consultor/a (correo y WhatsApp, con el enlace firmado a ese inmueble en Mis inmuebles) y
   * a los marcados en copia; queda en el historial de la revisión, que marca la muestra como enviada.
   * @param array<string,mixed> $reviewer Fila de funcionarios.
   * @return array{message:string}
   */
  public function requestSampleUpdate(int $id, string $sampleCode, string $comment, array $reviewer): array
  {
    $comment = mb_substr(trim(strip_tags($comment)), 0, 2000);
    if (mb_strlen($comment) < 3) throw new \InvalidArgumentException('Escribe qué debe revisar el consultor/a del inmueble.');
    $review = $this->reviews->find($id);
    if ($review === null) throw new \InvalidArgumentException('No se encontró la revisión #' . $id . '.');
    $sampleCode = trim($sampleCode);
    $data = json_decode((string) $review['datos'], true);
    $sample = null; $mode = null;
    foreach (is_array($data) ? ($data['modes'] ?? []) : [] as $candidate) {
      foreach ($candidate['items'] ?? [] as $item) {
        if ($sampleCode !== '' && (string) ($item['codigo'] ?? '') === $sampleCode) { $sample = $item; $mode = $candidate; break 2; }
      }
    }
    if ($sample === null || $mode === null) throw new \InvalidArgumentException('El inmueble #' . $sampleCode . ' no está en las muestras de la revisión #' . $id . '.');
    $property = $this->property((int) $sampleCode) ?? [];
    $consultant = $this->employee(trim((string) ($property['id_funcionario'] ?? '')));
    if ($consultant === null) throw new \InvalidArgumentException('El inmueble #' . $sampleCode . ' no tiene consultor/a asignado: asígnalo antes de enviarlo a actualizar.');
    $reviewerId = trim((string) ($reviewer['id_empleado'] ?? ''));
    $reviewerName = trim((string) ($reviewer['nombre'] ?? ''));
    $consultantId = trim((string) $consultant['id_empleado']);
    $consultantName = trim((string) ($consultant['nombre'] ?? ''));
    $mean = (float) ($mode['stats']['mean'] ?? 0);
    $gap = $mean > 0 ? PricePerMeter::variation((float) $sample['m2'], $mean) : 0.0;
    $facts = $mode['modo'] . ' ' . self::money((float) $sample['precio']) . ' con ' . number_format((float) $sample['area'], 2, ',', '.') . ' m²: ' . self::money((float) $sample['m2']) . '/m² frente a ' . self::money($mean) . '/m² del sector (' . self::signed($gap) . ')';
    $decision = 'Actualizar el precio o el área: ' . $facts;

    $now = date('Y-m-d H:i:s');
    $this->reviews->update($id, ['historial' => self::appendHistory((string) $review['historial'], ['fecha' => $now, 'quien' => $reviewerName, 'accion' => 'Envió a actualizar la muestra #' . $sampleCode . ' (' . ($consultantName !== '' ? $consultantName : 'sin consultor/a') . ')', 'detalle' => $comment, 'muestra' => $sampleCode])]);

    $internal = new CommercialInternalNotifications($this->db, $this->settings);
    $e = static fn($value): string => EmailTemplate::e((string) $value);
    $p = static fn(string $html): string => '<p style="margin:0 0 12px;font-size:15px;line-height:1.6;color:#061d49;">' . $html . '</p>';
    $signature = CommercialCallsNotifier::contactLine(['nombre_empleado' => $reviewerName, 'correo_empleado' => (string) ($reviewer['correo'] ?? ''), 'celular_empleado' => (string) ($reviewer['celular'] ?? '')]);
    $body = $p('Hola ' . $e(self::firstName($consultantName)) . ', revisando el valor por m² de otro inmueble del sector, <b>' . $e($reviewerName) . '</b> encontró que el inmueble <b>#' . $e($sampleCode) . '</b> debe actualizarse.')
      . $p('<b>' . $e($facts) . '</b>.') . $p('<b>Comentario:</b> ' . nl2br($e($comment)))
      . $p('Revisa con el propietario el precio y confirma el área' . (MarketStatsService::isRph($property['pertenece_copropiedad'] ?? '') ? ' privada' : '') . '; luego actualiza el inmueble en el panel.')
      . $p('Atentamente,<br>' . $e($signature)) . $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
    $copies = array_filter($internal->emails(self::EVENT_SAMPLE), static fn(string $email): bool => strcasecmp($email, trim((string) ($reviewer['correo'] ?? ''))) !== 0);
    $dedupe = 'precio-m2:' . $id . ':muestra:' . $sampleCode . ':' . md5($comment);
    $this->sendMail(array_merge([trim((string) ($consultant['correo'] ?? ''))], $copies), 'Inmueble #' . $sampleCode . ': actualiza su precio o su área', 'Inmueble por actualizar', $body,
      [['url' => StaffPanelLink::openUrl(StaffPanelLink::PROPERTY_TO_UPDATE, (int) $sampleCode), 'label' => 'Ver el inmueble']], $dedupe . ':correo');
    $people = [$consultantId => $consultant];
    foreach ($internal->recipients(self::EVENT_SAMPLE, 'whatsapp') as $person) {
      if (!isset($people[$person['id']])) $people[$person['id']] = ['id_empleado' => $person['id'], 'nombre' => $person['nombre'], 'celular' => $person['celular']];
    }
    $sent = false;
    foreach ($people as $personId => $person) {
      if ((string) $personId === $reviewerId) continue;
      $this->sendWhatsApp((string) ($person['celular'] ?? ''), self::TEMPLATE_ANSWER, [self::firstName((string) ($person['nombre'] ?? '')), $sampleCode, $decision, $comment, $signature],
        StaffPanelLink::reference(StaffPanelLink::PROPERTY_TO_UPDATE, (string) $personId, null, (int) $sampleCode), $dedupe . ':whatsapp:' . $personId);
      $sent = $sent || (string) $personId === $consultantId;
    }
    return ['message' => 'Inmueble #' . $sampleCode . ' enviado a actualizar. Le avisamos a ' . ($consultantName !== '' ? $consultantName : 'su consultor/a') . ' por correo' . ($sent ? ' y WhatsApp' : '') . '.'];
  }

  /** "Venta: $ 6.500.000/m² frente a $ 5.000.000/m² (+30 %, 8 muestras en Barrio Manga)" de cada modo revisado. @param array<string,mixed> $check */
  public static function summary(array $check): string
  {
    $parts = [];
    foreach ($check['modes'] ?? [] as $mode) {
      if (empty($mode['enough'])) continue;
      $parts[] = $mode['modo'] . ': ' . self::money((float) $mode['m2']) . '/m² frente a ' . self::money((float) $mode['stats']['mean']) . '/m² del mercado (' . self::signed((float) $mode['variation']) . ', ' . (int) $mode['stats']['n'] . ' muestras en ' . $mode['scope'] . ')';
    }
    return implode('; ', $parts);
  }

  /**
   * Lo que ven quien publica y el consultor/a: el valor por m² del inmueble, el de su sector y la variación
   * ("Venta: $ 7.000.000/m² frente a $ 5.000.000/m² del sector, +40 %"). La mediana, el rango y las muestras solo los ve gerencia. @param array<string,mixed> $check
   */
  public static function publicSummary(array $check): string
  {
    $parts = [];
    foreach ($check['modes'] ?? [] as $mode) {
      if (empty($mode['enough'])) continue;
      $parts[] = $mode['modo'] . ': ' . self::money((float) $mode['m2']) . '/m² frente a ' . self::money((float) ($mode['stats']['mean'] ?? $mode['sector'] ?? 0)) . '/m² del sector, ' . self::signed((float) $mode['variation']);
    }
    return implode('; ', $parts);
  }
  public static function money(float $value): string
  {
    return '$ ' . number_format($value, 0, ',', '.');
  }

  public static function percent(float $value): string
  {
    return rtrim(rtrim(number_format($value, 1, ',', '.'), '0'), ',') . ' %';
  }

  public static function signed(float $value): string
  {
    return ($value > 0 ? '+' : ($value < 0 ? '−' : '')) . self::percent(abs($value));
  }

  public static function dateLabel(string $date): string
  {
    $time = strtotime($date);
    if ($time === false) return $date;
    $hour = (int) date('G', $time);
    return date('d/m/Y', $time) . ' a las ' . (($hour % 12) ?: 12) . date(':i', $time) . ($hour < 12 ? ' a. m.' : ' p. m.');
  }

  /** Mayor variación (en valor absoluto, con su signo) entre los modos revisados. @param array<string,mixed> $check */
  private static function worst(array $check): float
  {
    $worst = 0.0;
    foreach ($check['modes'] as $mode) if (!empty($mode['enough']) && abs((float) $mode['variation']) > abs($worst)) $worst = (float) $mode['variation'];
    return round($worst, 2);
  }

  /** @param array<string,mixed> $event */
  private static function appendHistory(string $json, array $event): string
  {
    $history = json_decode($json, true);
    $history = is_array($history) ? $history : [];
    $history[] = $event;
    return json_encode(array_slice($history, -50), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
  }

  /**
   * Muestras de la Calculadora de mercado: mismo tipo en el barrio y, si no alcanzan, en la ruta del barrio. Nunca el
   * inmueble mismo. Amoblado solo con amoblados; sin amoblar, solo con los que no lo están.
   * @return array{0:list<array<string,mixed>>,1:string,2:int} Muestras, dónde se buscaron y cuántos parecidos no tienen área.
   */
  private function comparables(string $type, string $barrio, string $mode, string $code, int $minimum, bool $furnished = false): array
  {
    $scope = static fn(string $label): string => $label . ($furnished ? ' · amoblados' : '');
    $market = new MarketStatsService($this->db);
    $own = static fn(array $result): array => array_values(array_filter($result['items'], static fn(array $item): bool => $code === '' || (string) $item['codigo'] !== $code));
    try {
      $found = $market->analyze(['tipo_inmueble' => $type, 'barrio' => $barrio, 'categoria' => $mode, 'estados' => self::SAMPLE_STATES, 'amoblado' => $furnished ? 'Si' : 'No']);
      $items = $own($found);
      $withoutArea = $found['without_area'];
    } catch (\PDOException $error) {
      // Sin la tabla o sus columnas no hay con qué comparar: se publica sin revisión, pero queda en el registro.
      error_log('[precio-m2] No se pudo consultar el mercado: ' . $error->getMessage());
      return [[], $scope($barrio), 0];
    }
    $label = $barrio !== '' ? $barrio : 'toda la ciudad';
    if ($barrio !== '' && count($items) < $minimum) {
      $route = $this->route($barrio);
      if ($route !== '') {
        $found = $market->analyze(['tipo_inmueble' => $type, 'ruta' => $route, 'categoria' => $mode, 'estados' => self::SAMPLE_STATES, 'amoblado' => $furnished ? 'Si' : 'No']);
        $wider = $own($found);
        if (count($wider) > count($items)) {
          $items = $wider;
          $withoutArea = $found['without_area'];
          $label = 'la ruta ' . $route . ' (pocas en ' . $barrio . ')';
        }
      }
    }
    return [$items, $scope($label), $withoutArea];
  }

  /**
   * Agrega a cada muestra lo que hace falta para leerla (administración, área construida, habitaciones, estrato y
   * parqueadero), tal como está registrado: lo que no está queda vacío. Solo para la revisión que se guarda.
   * @param array<string,mixed> $check @return array<string,mixed>
   */
  private function describeSamples(array $check): array
  {
    $codes = [];
    foreach ($check['modes'] as $mode) foreach ($mode['items'] as $item) if ((string) $item['codigo'] !== '') $codes[] = (string) $item['codigo'];
    $codes = array_values(array_unique($codes));
    if ($codes === []) return $check;
    $rows = [];
    try {
      foreach ($this->db->getResults('SELECT * FROM `' . $this->db->table('jet_cct_inmuebles') . '` WHERE codigo IN (' . implode(',', array_fill(0, count($codes), '?')) . ')', $codes) as $row) $rows[trim((string) $row['codigo'])] = $row;
    } catch (\Throwable $error) {
      error_log('[precio-m2] No se pudo completar el detalle de las muestras: ' . $error->getMessage());
      return $check;
    }
    foreach ($check['modes'] as $m => $mode) {
      foreach ($mode['items'] as $i => $item) {
        $row = $rows[(string) $item['codigo']] ?? null;
        if ($row === null) continue;
        $parking = trim((string) ($row['parqueadero'] ?? ''));
        $check['modes'][$m]['items'][$i] = $item + ['administracion' => $mode['modo'] === 'Arriendo' ? self::fee($row['precio_admin'] ?? null) : null, 'construida' => MarketStatsService::number($row['area_construida'] ?? ''),
          'habitaciones' => trim((string) ($row['habitaciones'] ?? '')), 'estrato' => trim((string) ($row['estrato'] ?? '')), 'parqueadero' => $parking === '' ? '' : (MarketStatsService::isYes($parking) ? 'Si' : 'No'),
          // En propiedad horizontal sin área privada registrada, el valor por m² salió de la construida: hay que decirlo.
          'sin_privada' => MarketStatsService::isRph($row['pertenece_copropiedad'] ?? '') && MarketStatsService::number($row['area_privada'] ?? '') <= 0];
      }
    }
    return $check;
  }

  /** Administración registrada; null si no se sabe (vacía no es cero). */
  private static function fee(mixed $value): ?float
  {
    return trim((string) $value) === '' ? null : MarketStatsService::number($value);
  }

  private function route(string $barrio): string
  {
    if (!isset($this->routes[$barrio])) {
      try {
        $this->routes[$barrio] = trim((string) $this->db->getVar('SELECT ruta_asignada FROM `' . $this->db->table('jet_cct_barrios') . '` WHERE TRIM(barrio) = ? LIMIT 1', [$barrio]));
      } catch (\Throwable) {
        $this->routes[$barrio] = '';
      }
    }
    return $this->routes[$barrio];
  }

  /** @return array<string,mixed>|null */
  private function employee(string $id): ?array
  {
    return $id === '' ? null : $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(id_empleado) = ? LIMIT 1', [$id]);
  }

  /**
   * Revisión nueva (o con otro precio): un solo correo a los marcados en Notificaciones internas, con el consultor/a y quien
   * intentó publicarlo en copia; WhatsApp a cada marcado con su enlace firmado a la revisión.
   * @param array<string,mixed> $check @param array<string,mixed> $consultant @param array<string,mixed> $actor
   */
  private function notifyRequest(int $id, int $code, array $check, array $consultant, array $actor): void
  {
    $internal = new CommercialInternalNotifications($this->db, $this->settings);
    $e = static fn($value): string => EmailTemplate::e((string) $value);
    $p = static fn(string $html): string => '<p style="margin:0 0 12px;font-size:15px;line-height:1.6;color:#061d49;">' . $html . '</p>';
    $actorName = trim((string) ($actor['nombre'] ?? ''));
    $consultantName = trim((string) ($consultant['nombre'] ?? ''));
    $rows = '';
    foreach ($check['modes'] as $mode) {
      $rows .= $p('<b>' . $e($mode['modo']) . ':</b> ' . (!empty($mode['enough'])
        ? $e(self::money((float) $mode['precio'])) . ' · ' . $e(self::money((float) $mode['m2'])) . '/m² frente a un promedio de ' . $e(self::money((float) $mode['stats']['mean'])) . '/m² (' . $e((int) $mode['stats']['n']) . ' muestras en ' . $e($mode['scope']) . '): <b>' . $e(self::signed((float) $mode['variation'])) . '</b>'
        : 'sin muestras suficientes para comparar.'));
    }
    $body = $p('<b>' . $e($actorName) . '</b> intentó publicar el inmueble <b>#' . $code . '</b> (' . $e($check['tipo']) . ($check['barrio'] !== '' ? ' en ' . $e($check['barrio']) : '') . ') y <b>no se publicó</b>: su valor por m² se sale del rango del mercado (máximo ±' . $e(self::percent((float) $check['limit'])) . ').')
      . $p('<b>' . $e($check['area_label']) . ':</b> ' . $e(number_format((float) $check['area'], 2, ',', '.')) . ' m²' . ($check['rph'] ? ' (propiedad horizontal)' : '') . '.') . $rows
      . $p('<b>Consultor/a del inmueble:</b> ' . $e($consultantName !== '' ? $consultantName : 'Sin asignar') . '.')
      . $p('Revisa las muestras y decide: autorizar la publicación con ese precio, enviarlo a actualizar o citar al consultor/a.')
      . $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
    $managers = $internal->emails(self::EVENT);
    $this->sendMail($managers, 'Inmueble #' . $code . ' con precio por m² atípico por revisar', 'Precio por m² por revisar', $body,
      [['url' => StaffPanelLink::openUrl(StaffPanelLink::PRICE_REVIEWS, $id), 'label' => 'Revisar el inmueble']], 'precio-m2:' . $id . ':' . $check['fingerprint'] . ':correo');
    $team = array_values(array_filter([trim((string) ($consultant['correo'] ?? '')), trim((string) ($actor['correo'] ?? ''))], static fn(string $email): bool => !in_array(strtolower($email), array_map('strtolower', $managers), true)));
    $this->sendMail($team, 'Inmueble #' . $code . ' en revisión por su precio por m²', 'Inmueble en revisión',
      $p('El inmueble <b>#' . $code . '</b> no se publicó: su valor por m² se sale del rango permitido (máximo ±' . $e(self::percent((float) $check['limit'])) . ').')
      . $p('<b>' . $e(self::publicSummary($check)) . '</b>' . ($check['rph'] ? ' (sobre el área privada, por ser propiedad horizontal)' : '') . '.')
      . $p('Gerencia lo revisará y les avisaremos su decisión. También pueden corregir el precio o el área y volver a publicarlo.')
      . $p('<b>Construimos confianza, protegemos su patrimonio.</b>'),
      [['url' => StaffPanelLink::openUrl(StaffPanelLink::PRICE_REVIEWS, $id), 'label' => 'Ver la revisión']], 'precio-m2:' . $id . ':' . $check['fingerprint'] . ':correo-equipo');

    $line = CommercialCallsNotifier::contactLine(['nombre_empleado' => $consultantName, 'correo_empleado' => (string) ($consultant['correo'] ?? ''), 'celular_empleado' => (string) ($consultant['celular'] ?? '')]);
    $actorId = trim((string) ($actor['id_empleado'] ?? ''));
    foreach ($internal->recipients(self::EVENT, 'whatsapp') as $person) {
      if ($person['id'] === $actorId) continue;
      $this->sendWhatsApp($person['celular'], self::TEMPLATE_REQUEST, [self::firstName($person['nombre']), (string) $code, self::summary($check), $actorName !== '' ? $actorName : 'el equipo comercial', $line],
        StaffPanelLink::reference(StaffPanelLink::PRICE_REVIEWS, $person['id'], null, $id), 'precio-m2:' . $id . ':' . $check['fingerprint'] . ':whatsapp:' . $person['id']);
    }
  }

  /**
   * Decisión: un solo correo al consultor/a con quien intentó publicar y los marcados en copia (sin quien decidió), y
   * WhatsApp al consultor/a y a quien intentó publicarlo, cada uno con su enlace firmado a la revisión.
   * @param array<string,mixed> $review @param array<string,mixed> $reviewer
   */
  private function notifyAnswer(array $review, string $decision, string $comment, array $reviewer): void
  {
    $internal = new CommercialInternalNotifications($this->db, $this->settings);
    $id = (int) $review['id'];
    $code = (string) $review['codigo'];
    $reviewerId = trim((string) ($reviewer['id_empleado'] ?? ''));
    $reviewerName = trim((string) ($reviewer['nombre'] ?? ''));
    $people = [];
    foreach ([(string) $review['id_consultor'], (string) $review['id_publicador']] as $personId) {
      $person = $this->employee(trim($personId));
      if ($person !== null) $people[trim((string) $person['id_empleado'])] = $person;
    }
    $e = static fn($value): string => EmailTemplate::e((string) $value);
    $p = static fn(string $html): string => '<p style="margin:0 0 12px;font-size:15px;line-height:1.6;color:#061d49;">' . $html . '</p>';
    $body = $p('<b>' . $e($reviewerName) . '</b> revisó el valor por m² del inmueble <b>#' . $e($code) . '</b> (revisión #' . $id . ').')
      . $p('<b>Decisión:</b> ' . $e($decision) . '.') . $p('<b>Comentario:</b> ' . nl2br($e($comment)))
      . $p('<b>Lo que se revisó:</b> ' . $e((string) $review['resumen']) . '.')
      . $p('Atentamente,<br>' . $e(CommercialCallsNotifier::contactLine(['nombre_empleado' => $reviewerName, 'correo_empleado' => (string) ($reviewer['correo'] ?? ''), 'celular_empleado' => (string) ($reviewer['celular'] ?? '')])))
      . $p('<b>Construimos confianza, protegemos su patrimonio.</b>');
    $emails = array_merge(array_map(static fn(array $person): string => trim((string) ($person['correo'] ?? '')), array_values($people)),
      array_filter($internal->emails(self::EVENT), static fn(string $email): bool => strcasecmp($email, trim((string) ($reviewer['correo'] ?? ''))) !== 0));
    $this->sendMail($emails, 'Inmueble #' . $code . ': decisión sobre su precio por m²', 'Revisión del precio por m²', $body,
      [['url' => StaffPanelLink::openUrl(StaffPanelLink::PRICE_REVIEWS, $id), 'label' => 'Ver la revisión']], 'precio-m2:' . $id . ':respuesta:' . md5($decision . $comment) . ':correo');

    $line = CommercialCallsNotifier::contactLine(['nombre_empleado' => $reviewerName, 'correo_empleado' => (string) ($reviewer['correo'] ?? ''), 'celular_empleado' => (string) ($reviewer['celular'] ?? '')]);
    foreach ($people as $personId => $person) {
      if ((string) $personId === $reviewerId) continue;
      $this->sendWhatsApp((string) ($person['celular'] ?? ''), self::TEMPLATE_ANSWER, [self::firstName((string) ($person['nombre'] ?? '')), $code, $decision, $comment, $line],
        StaffPanelLink::reference(StaffPanelLink::PRICE_REVIEWS, (string) $personId, null, $id), 'precio-m2:' . $id . ':respuesta:' . md5($decision . $comment) . ':whatsapp:' . $personId);
    }
  }

  private static function firstName(string $name): string
  {
    return trim((string) strtok(trim($name), ' ')) ?: 'equipo';
  }

  /** @param list<string> $emails @param list<array{url:string,label:string}> $buttons */
  private function sendMail(array $emails, string $subject, string $title, string $body, array $buttons, string $dedupe): void
  {
    $list = [];
    foreach ($emails as $email) {
      $email = trim($email);
      if (filter_var($email, FILTER_VALIDATE_EMAIL) && !isset($list[strtolower($email)])) $list[strtolower($email)] = $email;
    }
    if ($list === []) return;
    $html = str_replace('Su Casa Inmobiliaria', 'SKC SuCasa Inmobiliaria', EmailTemplate::render($title, $body . '<div style="text-align:center;">' . EmailTemplate::buttons($buttons) . '</div>'));
    try {
      ($this->mail)(array_values($list), $subject, $html, ['source_module' => 'inmuebles-precio-m2', 'provider' => 'email_smtp', 'dedupe_key' => $dedupe]);
    } catch (\Throwable $exception) {
      error_log('[precio-m2:correo] ' . $exception->getMessage());
    }
  }

  /** @param list<string> $values */
  private function sendWhatsApp(string $rawPhone, string $template, array $values, string $buttonValue, string $dedupe): void
  {
    $phone = CommercialCallsNotifier::phone($rawPhone, '57');
    if ($phone === '') return;
    $components = [
      ['type' => 'body', 'parameters' => array_map(static fn(string $value): array => ['type' => 'text', 'text' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, 300) ?: '-'], $values)],
      ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $buttonValue]]],
    ];
    try {
      ($this->whatsapp)($phone, $template, $components, ['source_module' => 'inmuebles-precio-m2-whatsapp', 'dedupe_key' => $dedupe, 'priority' => 100, 'template_language' => CommercialCallsNotifier::TEMPLATE_LANGUAGE]);
    } catch (\Throwable $exception) {
      error_log('[precio-m2:whatsapp] ' . $exception->getMessage());
    }
  }

  /** Quien está en sesión (fila de funcionarios por el _ID de la sesión). @return array<string,mixed> */
  public function currentEmployee(): array
  {
    $row = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE `_ID` = ?', [Auth::userId()]);
    if (!$row || trim((string) $row['id_empleado']) === '') throw new \RuntimeException('No se pudo identificar al funcionario.');
    return $row;
  }
}
