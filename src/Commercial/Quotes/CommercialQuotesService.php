<?php

declare(strict_types=1);

namespace SCM\Commercial\Quotes;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialSettingsService;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Commercial\CommercialTaskTools;
use SCM\Commercial\PropertyUpdateState;
use SCM\Commercial\PropertySearchFilters;
use SCM\Core\Auth;
use SCM\Core\Settings;
use SCM\Support\PublicQuoteAccess;

/**
 * Cotizaciones de inmuebles: se crean desde el popup de la tarea, eligiendo varios inmuebles públicos (los que tienen la
 * actualización vencida no se pueden cotizar hasta actualizarlos), se envían al cliente por correo y WhatsApp con un
 * enlace público y se listan en Actividades comerciales › Cotizaciones (y Mis cotizaciones). Reemplaza el formulario
 * JetFormBuilder "Crear cotización de inmuebles" y la página /cotizacion-de-inmuebles/ de WordPress, con una diferencia:
 * el historial del inmueble queda uno por inmueble, no uno con todos.
 */
final class CommercialQuotesService
{
  public const VIEW = 'cotizaciones';
  public const ACTION = 'cotizacion_crear';
  public const SETTING = 'commercial_quotes';
  public const TYPES = ['Arriendo', 'Venta'];
  public const MAX_PROPERTIES = 20;
  /** Menos de estos inmuebles requiere autorización de gerencia (AUTHORIZE_ACTION). */
  public const MIN_PROPERTIES = 3;
  public const AUTHORIZE_ACTION = 'cotizacion_autorizar';
  /** Caracteres mínimos del motivo para cotizar menos de MIN_PROPERTIES. */
  public const MIN_REASON = 15;
  /** Similares al inmueble consultado: precio entre 20 % menos y 20 % más, y cuántos se sugieren. */
  public const SIMILAR_RANGE = 0.2;
  public const SIMILAR_LIMIT = 6;
  public const PER_PAGE = 24;
  public const LIST_PER_PAGE = 25;
  public const DEFAULT_NOTES = 'Esta cotización es informativa: los precios, las condiciones y la disponibilidad de los inmuebles pueden cambiar sin previo aviso hasta la firma del contrato. La información de cada inmueble la entrega su propietario y SKC SuCasa Inmobiliaria la presenta de buena fe. Nuestra gestión es de medio y no de resultado.';
  /** Entre ** y ** va en negrita en la vista y el PDF (QuotePdf::noteHtml). */
  public const DEFAULT_RENT_NOTE = 'Al tomar en arriendo un inmueble con SKC SuCasa Inmobiliaria, el arrendatario paga **un 20 % más IVA** sobre el valor del canon por derechos de contrato. **El contrato es por un mínimo de 12 meses.**';

  private CommercialQuotesRepository $repository;
  private Settings $settings;
  private CommercialAccessPolicy $policy;
  private ?CommercialQuotesNotifier $notifier;
  private ?QuotePdf $pdfs;
  private QuoteAuthorizationRepository $authorizations;
  /** @var array<string,array{alerta:int,vencido:int}>|null */
  private ?array $limits = null;

  /** @param QuotePdf|null $pdfs PDF guardado de cada cotización; por defecto, en storage/uploads/cotizaciones. */
  public function __construct(CommercialQuotesRepository $repository, Settings $settings, CommercialAccessPolicy $policy, ?CommercialQuotesNotifier $notifier = null, ?QuotePdf $pdfs = null, ?QuoteAuthorizationRepository $authorizations = null)
  {
    $this->repository = $repository;
    $this->settings = $settings;
    $this->policy = $policy;
    $this->notifier = $notifier;
    $this->pdfs = $pdfs ?? QuotePdf::fromRuntime();
    $this->authorizations = $authorizations ?? new QuoteAuthorizationRepository($repository->database());
  }

  // ── Configuración ───────────────────────────────────

  /** @return array{notas:string,nota_arriendo:string} Textos que el negocio cambia en Configuración › Actividades comerciales › Cotizaciones. */
  public static function settingsFrom(Settings $settings): array
  {
    $raw = $settings->get(self::SETTING, []);
    $raw = is_array($raw) ? $raw : [];
    return [
      'notas' => array_key_exists('notas', $raw) ? trim((string) $raw['notas']) : self::DEFAULT_NOTES,
      'nota_arriendo' => array_key_exists('nota_arriendo', $raw) ? trim((string) $raw['nota_arriendo']) : self::DEFAULT_RENT_NOTE,
    ];
  }

  /** @param array<string,mixed> $data */
  public static function saveSettings(Settings $settings, array $data, int $userId): void
  {
    $clean = [];
    foreach (['notas' => 'Las notas de la cotización', 'nota_arriendo' => 'La nota de arriendo'] as $key => $label) {
      $text = trim(str_replace("\r\n", "\n", (string) ($data[$key] ?? '')));
      if (mb_strlen($text, 'UTF-8') > 3000) {
        throw new \InvalidArgumentException($label . ' no puede pasar de 3.000 caracteres.');
      }
      $clean[$key] = strip_tags($text);
    }
    $settings->set(self::SETTING, $clean, $userId);
    $settings->refresh();
  }

  // ── Formulario en la tarea ──────────────────────────

  public function authorizeCreate(): void
  {
    if (!$this->policy->canAct(self::ACTION) || !$this->policy->canAct('ver_ticket')) {
      throw new \RuntimeException('No tienes permiso para crear cotizaciones de inmuebles.');
    }
  }

  /** @return array<string,mixed> */
  public function formData(int $ticketPk): array
  {
    $this->authorizeCreate();
    $task = $this->quotableTask($ticketPk);
    $topic = mb_strtolower(trim((string) ($task['tema_ayuda'] ?? '')), 'UTF-8');
    $previous = [];
    foreach ($this->repository->forTask($ticketPk) as $row) {
      $previous[] = $this->listRow($row);
    }
    $requests = [];
    foreach ($this->authorizations->forTask($ticketPk) as $row) {
      if ((string) $row['estado'] !== QuoteAuthorizationRepository::APPROVED) {
        $requests[] = $this->requestRow($row);
      }
    }
    return [
      'ticket_pk' => $ticketPk,
      'asunto' => trim((string) ($task['asunto'] ?? '')),
      'cliente' => trim((string) ($task['solicitante'] ?? '')),
      'email' => trim((string) ($task['correo_solicitante'] ?? '')),
      'celular' => trim((string) ($task['celular_wsp'] ?? '')) ?: trim((string) ($task['celular_solicitante'] ?? '')),
      'tipo' => str_contains($topic, 'venta') && !str_contains($topic, 'arriendo') ? 'Venta' : (str_contains($topic, 'arriendo') ? 'Arriendo' : ''),
      'options' => $this->propertyOptions(),
      'previous' => $previous,
      'solicitudes' => $requests,
      'consultado' => self::taskProperty($task),
      'max' => self::MAX_PROPERTIES,
      'min' => self::MIN_PROPERTIES,
      'puede_autorizar' => $this->canAuthorize(),
    ];
  }

  /** @return array{tipos_inmueble:list<string>,barrios:list<string>,ciudades:list<string>,destinaciones:list<string>,estratos:list<string>,tipos_permuta:list<string>} */
  public function propertyOptions(): array
  {
    return $this->repository->options();
  }

  /** Si la persona autoriza cotizaciones con menos de MIN_PROPERTIES inmuebles (gerencia). */
  public function canAuthorize(): bool
  {
    return $this->policy->canAct(self::AUTHORIZE_ACTION);
  }

  /** Código del inmueble por el que preguntó el cliente (el de la llamada que creó la tarea), o vacío. @param array<string,mixed> $task */
  public static function taskProperty(array $task): string
  {
    $code = trim((string) ($task['id_inmueble'] ?? ''));
    return preg_match('/^[A-Za-z0-9_-]{1,40}$/D', $code) === 1 && $code !== '0' ? $code : '';
  }

  /**
   * Inmuebles públicos para elegir, con su foto, precio y si se pueden cotizar.
   * @param array<string,mixed> $input
   * @return array{items:list<array<string,mixed>>,total:int,page:int,pages:int,vencidos:int}
   */
  public function searchProperties(array $input): array
  {
    $this->authorizeCreate();
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';
    $type = in_array($text('tipo'), self::TYPES, true) ? $text('tipo') : '';
    // "Arriendo o venta" del buscador manda; si no se eligió, sale lo del tipo de cotización.
    $business = isset(PropertySearchFilters::BUSINESS[$text('negocio')]) ? $text('negocio') : '';
    $features = PropertySearchFilters::withoutSwapUnless(PropertySearchFilters::allowsSwap($business, $type), PropertySearchFilters::clean($input));
    $rows = $this->repository->candidates(['q' => $text('q'), 'tipo' => $business === '' ? $type : '', 'negocio' => $business, 'tipo_inmueble' => $text('tipo_inmueble'), 'barrio' => $text('barrio'), 'ciudad' => $text('ciudad'), 'destinacion' => $text('destinacion')]
      + $features);
    $min = self::amount($text('precio_min'));
    $max = self::amount($text('precio_max'));
    $hideExpired = $text('ocultar_vencidos') === '1';
    $items = [];
    $expired = 0;
    foreach ($rows as $row) {
      $item = QuoteComparison::normalize($row, in_array($business, ['Arriendo', 'Venta'], true) ? $business : ($type !== '' ? $type : 'Arriendo'));
      if (($min > 0 && $item['precio'] < $min) || ($max > 0 && ($item['precio'] <= 0 || $item['precio'] > $max))) {
        continue;
      }
      $state = PropertyUpdateState::evaluate($row, $this->limits());
      if ($state['status'] === 'vencido') {
        $expired++;
        if ($hideExpired) {
          continue;
        }
      }
      $items[] = $item + ['row' => $row, 'estado_actualizacion' => $state, 'id_inmueble' => (int) ($row['_ID'] ?? 0)];
    }
    $sort = $text('orden');
    if ($sort !== '' && $sort !== 'recientes') {
      usort($items, static function (array $a, array $b) use ($sort): int {
        if ($sort === 'area') {
          return $b['area'] <=> $a['area'];
        }
        $pa = $a['precio'] > 0 ? $a['precio'] : PHP_FLOAT_MAX;
        $pb = $b['precio'] > 0 ? $b['precio'] : PHP_FLOAT_MAX;
        return $sort === 'precio_desc' ? ($b['precio'] <=> $a['precio']) : ($pa <=> $pb);
      });
    }
    $total = count($items);
    $pages = max(1, (int) ceil($total / self::PER_PAGE));
    $page = min($pages, max(1, (int) $text('pagina')));
    return ['items' => $this->cards(array_slice($items, ($page - 1) * self::PER_PAGE, self::PER_PAGE)), 'total' => $total, 'page' => $page, 'pages' => $pages, 'vencidos' => $expired];
  }

  /**
   * El inmueble por el que preguntó el cliente y los parecidos para sugerir junto a él: mismo negocio, tipo de inmueble y
   * ciudad, precio entre SIMILAR_RANGE menos y más, públicos y con la actualización al día; primero los del mismo barrio y
   * luego los de precio más cercano. Sin inmueble consultado, base null y sin sugerencias.
   * @return array{base:array<string,mixed>|null,items:list<array<string,mixed>>}
   */
  public function similarProperties(int $ticketPk, string $type): array
  {
    $this->authorizeCreate();
    $task = $this->quotableTask($ticketPk);
    $code = self::taskProperty($task);
    $row = $code !== '' ? ($this->repository->propertiesByCodes([$code])[0] ?? null) : null;
    if ($row === null) {
      return ['base' => null, 'items' => []];
    }
    $type = in_array($type, self::TYPES, true) ? $type : (str_contains(mb_strtolower((string) ($row['tipo_negocio'] ?? ''), 'UTF-8'), 'venta') && !str_contains(mb_strtolower((string) ($row['tipo_negocio'] ?? ''), 'UTF-8'), 'arriendo') ? 'Venta' : 'Arriendo');
    $base = QuoteComparison::normalize($row, $type);
    $state = PropertyUpdateState::evaluate($row, $this->limits());
    $baseItem = $base + ['row' => $row, 'estado_actualizacion' => $state, 'id_inmueble' => (int) ($row['_ID'] ?? 0)];
    $baseCard = $this->cards([$baseItem])[0];
    // El consultado se muestra siempre, pero solo se puede agregar si está público y al día (como en el buscador).
    $baseCard['quotable'] = $baseCard['quotable'] && CommercialQuotesRepository::isQuotable($row);
    $baseCard['publico'] = CommercialQuotesRepository::isQuotable($row);

    $filters = ['tipo' => $type, 'tipo_inmueble' => trim((string) ($row['tipo_inmueble'] ?? '')), 'ciudad' => trim((string) ($row['ciudad'] ?? ''))];
    $barrio = mb_strtolower(trim((string) ($row['barrio'] ?? '')), 'UTF-8');
    $price = (float) $base['precio'];
    $items = [];
    foreach ($this->repository->candidates($filters) as $candidate) {
      if (trim((string) $candidate['codigo']) === $code) {
        continue;
      }
      $item = QuoteComparison::normalize($candidate, $type);
      if ($price > 0 && ($item['precio'] <= 0 || abs($item['precio'] - $price) > $price * self::SIMILAR_RANGE)) {
        continue;
      }
      $candidateState = PropertyUpdateState::evaluate($candidate, $this->limits());
      if ($candidateState['status'] === 'vencido') {
        continue;
      }
      $items[] = $item + ['row' => $candidate, 'estado_actualizacion' => $candidateState, 'id_inmueble' => (int) ($candidate['_ID'] ?? 0),
        'mismo_barrio' => $barrio !== '' && mb_strtolower(trim((string) ($candidate['barrio'] ?? '')), 'UTF-8') === $barrio];
    }
    usort($items, static fn(array $a, array $b): int => [$b['mismo_barrio'], abs($a['precio'] - $price)] <=> [$a['mismo_barrio'], abs($b['precio'] - $price)]);
    return ['base' => $baseCard, 'items' => $this->cards(array_slice($items, 0, self::SIMILAR_LIMIT))];
  }

  /**
   * Tarjetas del buscador: el inmueble normalizado con su foto, si se puede cotizar y sus enlaces.
   * @param list<array<string,mixed>> $items Con `row` (la fila del inmueble) y `estado_actualizacion`.
   * @return list<array<string,mixed>>
   */
  private function cards(array $items): array
  {
    $photos = $this->photos(array_map(static fn(array $item): array => $item['row'], $items), false);
    $cards = [];
    foreach ($items as $item) {
      $row = $item['row'];
      unset($item['row']);
      $cards[] = $item + [
        'foto' => $photos[$item['codigo']][0] ?? '',
        'quotable' => $item['estado_actualizacion']['status'] !== 'vencido',
        'url_actualizar' => PropertyUpdateState::updateUrl($row),
        'url_portal' => self::portalUrl($item['codigo']),
      ];
    }
    return $cards;
  }

  /**
   * Crea la cotización, deja un historial por inmueble y el de la tarea, y la envía al cliente. Con menos de
   * MIN_PROPERTIES inmuebles no se crea: queda como solicitud de autorización para gerencia (requestAuthorization), salvo
   * que quien la hace tenga el permiso de autorizarlas; en los dos casos se pide el motivo.
   * @param array<string,mixed> $input
   * @return array<string,mixed>
   */
  public function create(int $ticketPk, array $input): array
  {
    $this->authorizeCreate();
    $task = $this->quotableTask($ticketPk);
    $draft = $this->validate($task, $input);
    $reason = '';
    if (count($draft['codigos']) < self::MIN_PROPERTIES) {
      $reason = $this->reason($input);
      if (!$this->canAuthorize()) {
        return $this->requestAuthorization($ticketPk, $draft, $reason);
      }
    }
    $advisor = $this->advisor(trim(Auth::employeeId()));
    if ($advisor === null) {
      throw new \RuntimeException('Tu usuario no está vinculado a un funcionario: no se puede crear la cotización.');
    }
    $result = $this->persist($ticketPk, $task, $draft, $advisor, $reason !== '' ? ['nombre' => $advisor['nombre'], 'motivo' => $reason, 'propia' => true] : null);
    // Si la tarea tenía una solicitud pendiente, la cotización que se acaba de enviar la reemplaza.
    foreach ($this->authorizations->forTask($ticketPk) as $request) {
      if ((string) $request['estado'] === QuoteAuthorizationRepository::PENDING) {
        $this->authorizations->resolve((int) $request['id'], QuoteAuthorizationRepository::CANCELLED, ['revisado' => date('Y-m-d H:i:s'), 'respuesta' => 'Se envió la cotización #' . $result['id'] . ' en su lugar.', 'id_cotizacion' => $result['id']]);
      }
    }
    return $result + ['pendiente' => false];
  }

  /**
   * Revisa lo que llenó el consultor/a: tipo, cliente, contacto y que cada inmueble esté público y al día. Sirve al crear y
   * al autorizar una solicitud (los inmuebles pudieron cambiar mientras gerencia respondía). El inmueble consultado
   * (taskProperty), si va en la cotización, pasa al primer lugar.
   * @param array<string,mixed> $task
   * @param array<string,mixed> $input
   * @return array{tipo:string,cliente:string,email:string,celular:string,observaciones:string,codigos:list<string>,filas:list<array<string,mixed>>,consultado:string}
   */
  private function validate(array $task, array $input): array
  {
    $text = static fn(string $key, int $max = 200): string => is_scalar($input[$key] ?? null) ? mb_substr(trim(strip_tags((string) $input[$key])), 0, $max, 'UTF-8') : '';
    $type = $text('tipo');
    if (!in_array($type, self::TYPES, true)) {
      throw new \InvalidArgumentException('Elige si la cotización es de arriendo o de venta.');
    }
    $client = $text('cliente', 120);
    if ($client === '') {
      throw new \InvalidArgumentException('Escribe el nombre del cliente.');
    }
    $email = $text('email', 160);
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
      throw new \InvalidArgumentException('El correo del cliente no es válido.');
    }
    $phone = (string) preg_replace('/[^0-9+]/', '', $text('celular', 30));
    if ($email === '' && $phone === '') {
      throw new \InvalidArgumentException('Escribe el correo o el celular del cliente para enviarle la cotización.');
    }
    $notes = is_scalar($input['observaciones'] ?? null) ? mb_substr(trim(strip_tags((string) $input['observaciones'])), 0, 2000, 'UTF-8') : '';

    $raw = $input['inmuebles'] ?? [];
    $codes = is_array($raw) ? array_map(static fn($code): string => is_scalar($code) ? trim((string) $code) : '', $raw) : CommercialQuotesRepository::codes((string) $raw);
    $codes = array_values(array_unique(array_filter($codes, static fn(string $code): bool => preg_match('/^[A-Za-z0-9_-]{1,40}$/D', $code) === 1)));
    if ($codes === []) {
      throw new \InvalidArgumentException('Elige al menos un inmueble para cotizar.');
    }
    if (count($codes) > self::MAX_PROPERTIES) {
      throw new \InvalidArgumentException('Puedes cotizar hasta ' . self::MAX_PROPERTIES . ' inmuebles a la vez.');
    }
    $consulted = self::taskProperty($task);
    if ($consulted !== '' && in_array($consulted, $codes, true)) {
      $codes = array_merge([$consulted], array_values(array_diff($codes, [$consulted])));
    } else {
      $consulted = '';
    }
    $rows = $this->repository->propertiesByCodes($codes);
    $found = array_map(static fn(array $row): string => trim((string) $row['codigo']), $rows);
    $missing = array_diff($codes, $found);
    if ($missing !== []) {
      throw new \InvalidArgumentException('No encontramos el inmueble ' . implode(', ', $missing) . '.');
    }
    foreach ($rows as $row) {
      $code = trim((string) $row['codigo']);
      if (!CommercialQuotesRepository::isQuotable($row)) {
        throw new \InvalidArgumentException('El inmueble ' . $code . ' no está público y no se puede cotizar.');
      }
      if (PropertyUpdateState::evaluate($row, $this->limits())['status'] === 'vencido') {
        throw new \InvalidArgumentException('El inmueble ' . $code . ' tiene la actualización vencida: actualízalo antes de cotizarlo.');
      }
    }
    return ['tipo' => $type, 'cliente' => $client, 'email' => $email, 'celular' => $phone, 'observaciones' => $notes, 'codigos' => $codes, 'filas' => $rows, 'consultado' => $consulted];
  }

  /** Motivo para cotizar menos de MIN_PROPERTIES inmuebles. @param array<string,mixed> $input */
  private function reason(array $input): string
  {
    $reason = is_scalar($input['motivo_autorizacion'] ?? null) ? mb_substr(trim(strip_tags((string) $input['motivo_autorizacion'])), 0, 1000, 'UTF-8') : '';
    if (mb_strlen($reason, 'UTF-8') < self::MIN_REASON) {
      throw new \InvalidArgumentException('Cotizar menos de ' . self::MIN_PROPERTIES . ' inmuebles requiere autorización de gerencia: escribe el motivo (mínimo ' . self::MIN_REASON . ' caracteres) o agrega más inmuebles.');
    }
    return $reason;
  }

  /** @return array{id:string,nombre:string,correo:string,celular:string,sucursal:string}|null */
  private function advisor(string $employeeId): ?array
  {
    $employee = $this->repository->employee($employeeId);
    if ($employee === null) {
      return null;
    }
    return ['id' => $employeeId, 'nombre' => trim((string) ($employee['nombre'] ?? '')) ?: Auth::user(), 'correo' => trim((string) ($employee['correo'] ?? '')), 'celular' => trim((string) ($employee['celular'] ?? '')), 'sucursal' => trim((string) ($employee['id_sucursal'] ?? ''))];
  }

  /**
   * Guarda la cotización a nombre de $advisor (quien la hizo, aunque la autorice otra persona) y la envía al cliente.
   * @param array<string,mixed> $task
   * @param array{tipo:string,cliente:string,email:string,celular:string,observaciones:string,codigos:list<string>,filas:list<array<string,mixed>>,consultado:string} $draft
   * @param array{id:string,nombre:string,correo:string,celular:string,sucursal:string} $advisor
   * @param array{nombre:string,motivo:string,propia:bool}|null $authorized Con menos de MIN_PROPERTIES: quién la autorizó y por qué.
   * @return array{id:int,url:string,pdf:bool,message:string,enviado:array{correo:bool,whatsapp:bool}}
   */
  private function persist(int $ticketPk, array $task, array $draft, array $advisor, ?array $authorized = null): array
  {
    $codes = $draft['codigos'];
    $type = $draft['tipo'];
    $client = $draft['cliente'];
    $employeeId = $advisor['id'];
    $now = time();
    $stamp = date('Y-m-d H:i:s', $now);
    $common = ['cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $stamp, 'cct_modified' => $stamp];
    $quote = $common + [
      'id_empleado' => $employeeId,
      'creador' => $advisor['nombre'],
      'inmuebles' => serialize($codes),
      'destinatario' => $client,
      'direccion' => '',
      'email' => $draft['email'],
      'celular' => $draft['celular'],
      'fecha' => $now,
      'observaciones' => $draft['observaciones'],
      'sucursal' => $advisor['sucursal'],
      'id_ticket' => (string) $ticketPk,
      'email_creador' => $advisor['correo'],
      'celular_creador' => $advisor['celular'],
      'tipo' => $type,
      'id_cliente' => trim((string) ($task['id_solicitante'] ?? $task['id_cliente'] ?? '')),
      // Columna nueva (bin/add-quote-link-fields.php): sin ella, la vista y el PDF marcan el consultado con la tarea.
      'inmueble_consultado' => $draft['consultado'],
    ];

    $pdo = $this->repository->database()->pdo();
    $pdo->beginTransaction();
    try {
      $id = $this->repository->insertQuote($quote);
      if ($id <= 0) {
        throw new \RuntimeException('No se pudo guardar la cotización.');
      }
      $url = PublicQuoteAccess::url($id);
      // Los enlaces quedan en la cotización para el portal del cliente y los demás paneles (bin/add-quote-link-fields.php).
      $this->repository->updateQuote($id, ['url_cotizacion' => $url, 'url_pdf' => $url . '&formato=pdf']);
      foreach ($codes as $code) {
        // Un registro por inmueble: cada uno queda en su propio historial.
        $this->repository->insertPropertyHistory($common + [
          'id_inmueble' => $code, 'inmuebles_cotizados' => serialize([$code]), 'fecha' => $now, 'tipo_reporte' => 'Cotizacion',
          'observacion' => 'Se ha realizado una cotización en su inmueble (cotización #' . $id . ').', 'funcionario' => $advisor['nombre'], 'id_empleado' => $employeeId,
          'id_ticket' => (string) $ticketPk, 'id_cotizacion' => (string) $id,
        ]);
      }
      $count = count($codes);
      $this->repository->insertTaskHistory($common + [
        'id_ticket' => $ticketPk, 'fecha' => $now, 'nombre' => $advisor['nombre'], 'correo' => $advisor['correo'], 'celular' => $advisor['celular'], 'id_empleado' => $employeeId,
        'respuesta' => 'Cordial saludo, ' . $client . '. Le enviamos la cotización de inmuebles #' . $id . ' con ' . CommercialQuotesNotifier::summary($count, $type)
          . ', con el fin de que la analicemos en forma conjunta y pueda tomar la mejor decisión. Puede verla en: ' . $url,
        'fue_editada' => 'SI', 'id_cotizacion_comercial' => (string) $id,
      ]);
      if ($authorized !== null) {
        $this->repository->insertTaskNote(['cct_author_id' => $authorized['propia'] ? $employeeId : trim(Auth::employeeId())] + $common + [
          'id_ticket' => $ticketPk, 'fecha' => $now, 'nombre' => $authorized['nombre'], 'id_empleado' => $authorized['propia'] ? $employeeId : trim(Auth::employeeId()),
          'observacion' => sprintf('Cotización #%d con %s (menos de %d) autorizada por %s. Motivo: %s', $id, CommercialQuotesNotifier::summary($count, ''), self::MIN_PROPERTIES, $authorized['nombre'], $authorized['motivo']),
        ]);
      }
      $update = ['id_cotizacion_comercial' => (string) $id] + \SCM\Commercial\TaskTouch::stamp($now);
      $previous = trim((string) ($task['estado_comercial'] ?? ''));
      $general = trim((string) ($task['estado'] ?? ''));
      // Como el formulario anterior: la tarea pasa a Mostrando, salvo que esté postergada o cerrada.
      if ($previous !== 'Mostrando' && !CommercialStatusCatalog::isPostponed($previous, $general) && !CommercialStatusCatalog::isClosed($previous, $general)) {
        $update['estado_comercial'] = 'Mostrando';
        $this->repository->insertTaskNote($common + [
          'id_ticket' => $ticketPk, 'fecha' => $now, 'nombre' => $advisor['nombre'], 'id_empleado' => $employeeId,
          'observacion' => sprintf('Estado comercial actualizado de "%s" a "Mostrando".', $previous !== '' ? $previous : 'Sin estado'),
        ]);
      }
      $this->repository->updateTask($ticketPk, $update);
      $pdo->commit();
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }

    // El PDF se genera antes de avisar: va adjunto al correo y como documento en el WhatsApp. Si Chromium no responde,
    // el correo sale con el enlace y el WhatsApp pide el PDF a cotizacion.php, que lo intenta generar de nuevo.
    $pdf = $this->pdfPath($id);
    $sent = ['correo' => false, 'whatsapp' => false];
    if ($this->notifier !== null) {
      $properties = array_map(static fn(array $row): array => QuoteComparison::normalize($row, $type), $draft['filas']);
      try {
        $sent = $this->notifier->quoteCreated($id, $quote, $advisor, $properties, trim((string) ($task['indicativo'] ?? '')) ?: '57', $pdf);
      } catch (\Throwable $exception) {
        error_log('[cotizaciones:aviso] ' . $exception->getMessage());
      }
    }
    // Por dónde le salió al cliente (bin/add-quote-link-fields.php): crear la cotización no es haberla enviado.
    try {
      $this->repository->updateQuote($id, ['envio_correo' => $sent['correo'] ? 'Si' : 'No', 'envio_whatsapp' => $sent['whatsapp'] ? 'Si' : 'No']);
    } catch (\Throwable $exception) {
      error_log('[cotizaciones:envio] ' . $exception->getMessage());
    }
    $channels = array_keys(array_filter($sent));
    return [
      'id' => $id,
      'url' => $url,
      'pdf' => $pdf !== null,
      'enviado' => $sent,
      'message' => 'Cotización #' . $id . ' creada. ' . ($channels === [] ? 'No se pudo enviar al cliente: revisa su correo y celular y comparte el enlace.' : 'Se envió al cliente por ' . implode(' y ', array_map(static fn(string $channel): string => $channel === 'correo' ? 'correo' : 'WhatsApp', $channels)) . ($pdf !== null ? ', con el PDF.' : '.'))
        . ($pdf === null && $this->pdfs !== null ? ' El PDF no se pudo generar ahora; el correo lleva el enlace y el PDF se generará cuando se abra.' : ''),
    ];
  }

  // ── Autorización de gerencia (menos de MIN_PROPERTIES inmuebles) ──

  /**
   * Guarda la solicitud sin crear la cotización ni enviarle nada al cliente, la anota en la tarea y avisa a los marcados en
   * Notificaciones internas (evento cotizacion_autorizacion).
   * @param array{tipo:string,cliente:string,email:string,celular:string,observaciones:string,codigos:list<string>,filas:list<array<string,mixed>>,consultado:string} $draft
   * @return array<string,mixed>
   */
  private function requestAuthorization(int $ticketPk, array $draft, string $reason): array
  {
    foreach ($this->authorizations->forTask($ticketPk) as $request) {
      if ((string) $request['estado'] === QuoteAuthorizationRepository::PENDING) {
        throw new \InvalidArgumentException('Esta tarea ya tiene una solicitud de autorización pendiente (#' . (int) $request['id'] . '). Espera la respuesta de gerencia o agrega más inmuebles para enviar la cotización.');
      }
    }
    $advisor = $this->advisor(trim(Auth::employeeId()));
    if ($advisor === null) {
      throw new \RuntimeException('Tu usuario no está vinculado a un funcionario: no se puede solicitar la autorización.');
    }
    $data = ['tipo' => $draft['tipo'], 'cliente' => $draft['cliente'], 'email' => $draft['email'], 'celular' => $draft['celular'], 'observaciones' => $draft['observaciones'], 'inmuebles' => $draft['codigos']];
    $id = $this->authorizations->insert([
      'id_ticket' => $ticketPk, 'id_empleado' => $advisor['id'], 'nombre_empleado' => $advisor['nombre'], 'cliente' => $draft['cliente'], 'tipo' => $draft['tipo'],
      'inmuebles' => implode(',', $draft['codigos']), 'consultado' => $draft['consultado'], 'motivo' => $reason,
      'datos' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'respuesta' => '',
    ]);
    $now = time();
    $this->repository->insertTaskNote(['cct_status' => 'publish', 'cct_author_id' => $advisor['id'], 'cct_created' => date('Y-m-d H:i:s', $now), 'cct_modified' => date('Y-m-d H:i:s', $now),
      'id_ticket' => $ticketPk, 'fecha' => $now, 'nombre' => $advisor['nombre'], 'id_empleado' => $advisor['id'],
      'observacion' => sprintf('Solicitó autorización a gerencia (#%d) para cotizar %s (%s), menos de %d. Motivo: %s', $id, CommercialQuotesNotifier::summary(count($draft['codigos']), $draft['tipo']), implode(', ', $draft['codigos']), self::MIN_PROPERTIES, $reason),
    ]);
    $this->repository->updateTask($ticketPk, \SCM\Commercial\TaskTouch::stamp($now));
    $notified = 0;
    if ($this->notifier !== null) {
      try {
        $notified = $this->notifier->authorizationRequested($id, $ticketPk, $advisor, $draft, $reason);
      } catch (\Throwable $exception) {
        error_log('[cotizaciones:autorizacion] ' . $exception->getMessage());
      }
    }
    return [
      'id' => 0,
      'solicitud' => $id,
      'pendiente' => true,
      'notificados' => $notified,
      'message' => 'Solicitud #' . $id . ' enviada a gerencia. La cotización no se le ha enviado al cliente: sale sola cuando la autoricen.'
        . ($notified === 0 ? ' Nadie está marcado para recibir el aviso (Configuración › Notificaciones internas): avísale a gerencia que la revise en Cotizaciones.' : ''),
    ];
  }

  /**
   * Gerencia responde una solicitud. Al autorizarla se crea la cotización a nombre de quien la pidió y se envía al cliente;
   * al rechazarla se pide el motivo. En los dos casos queda en la tarea y se le avisa a quien la pidió.
   * @param array<string,mixed> $input decision (autorizar|rechazar) y respuesta.
   * @return array{message:string,id_cotizacion:int,estado:string}
   */
  public function answerAuthorization(int $requestId, array $input): array
  {
    if (!$this->canAuthorize()) {
      throw new \RuntimeException('No tienes permiso para autorizar cotizaciones con menos de ' . self::MIN_PROPERTIES . ' inmuebles.');
    }
    $request = $this->authorizations->find($requestId);
    if ($request === null) {
      throw new \InvalidArgumentException('La solicitud no existe.');
    }
    if ((string) $request['estado'] !== QuoteAuthorizationRepository::PENDING) {
      throw new \InvalidArgumentException('La solicitud #' . $requestId . ' ya está ' . mb_strtolower(QuoteAuthorizationRepository::STATES[(string) $request['estado']] ?? (string) $request['estado'], 'UTF-8') . '.');
    }
    $decision = is_scalar($input['decision'] ?? null) ? (string) $input['decision'] : '';
    if (!in_array($decision, ['autorizar', 'rechazar'], true)) {
      throw new \InvalidArgumentException('Elige si autorizas o rechazas la solicitud.');
    }
    $answer = is_scalar($input['respuesta'] ?? null) ? mb_substr(trim(strip_tags((string) $input['respuesta'])), 0, 1000, 'UTF-8') : '';
    if ($decision === 'rechazar' && mb_strlen($answer, 'UTF-8') < 10) {
      throw new \InvalidArgumentException('Escribe por qué la rechazas (mínimo 10 caracteres): se lo enviamos a quien la pidió.');
    }
    $reviewer = $this->advisor(trim(Auth::employeeId()));
    if ($reviewer === null) {
      throw new \RuntimeException('Tu usuario no está vinculado a un funcionario: no se puede responder la solicitud.');
    }
    $ticketPk = (int) $request['id_ticket'];
    $task = $this->repository->task($ticketPk);
    if ($task === null) {
      throw new \InvalidArgumentException('La tarea #' . $ticketPk . ' ya no existe.');
    }
    $review = ['revisado_por' => $reviewer['id'], 'nombre_revisor' => $reviewer['nombre'], 'revisado' => date('Y-m-d H:i:s'), 'respuesta' => $answer];
    $requester = $this->advisor(trim((string) $request['id_empleado'])) ?? ['id' => trim((string) $request['id_empleado']), 'nombre' => trim((string) $request['nombre_empleado']), 'correo' => '', 'celular' => '', 'sucursal' => ''];
    $quoteId = 0;
    $result = null;
    if ($decision === 'autorizar') {
      $data = json_decode((string) $request['datos'], true);
      // Los inmuebles se revisan de nuevo: si uno dejó de estar público o se venció mientras tanto, no se envía.
      try {
        $draft = $this->validate($task, is_array($data) ? $data : []);
      } catch (\InvalidArgumentException $exception) {
        throw new \InvalidArgumentException('No se puede autorizar: ' . $exception->getMessage() . ' Recházala para que el consultor/a la arme de nuevo.');
      }
      // Primero se marca como autorizada: si dos personas responden a la vez, solo una crea la cotización.
      if (!$this->authorizations->resolve($requestId, QuoteAuthorizationRepository::APPROVED, $review)) {
        throw new \InvalidArgumentException('Otra persona ya respondió la solicitud #' . $requestId . '.');
      }
      try {
        $result = $this->persist($ticketPk, $task, $draft, $requester, ['nombre' => $reviewer['nombre'], 'motivo' => (string) $request['motivo'] . ($answer !== '' ? ' · Gerencia: ' . $answer : ''), 'propia' => false]);
      } catch (\Throwable $exception) {
        $this->authorizations->update($requestId, ['estado' => QuoteAuthorizationRepository::PENDING, 'revisado_por' => '', 'nombre_revisor' => '', 'revisado' => '', 'respuesta' => '']);
        throw $exception;
      }
      $quoteId = $result['id'];
      $this->authorizations->update($requestId, ['id_cotizacion' => $quoteId]);
    } else {
      if (!$this->authorizations->resolve($requestId, QuoteAuthorizationRepository::REJECTED, $review)) {
        throw new \InvalidArgumentException('Otra persona ya respondió la solicitud #' . $requestId . '.');
      }
      $now = time();
      $this->repository->insertTaskNote(['cct_status' => 'publish', 'cct_author_id' => $reviewer['id'], 'cct_created' => date('Y-m-d H:i:s', $now), 'cct_modified' => date('Y-m-d H:i:s', $now),
        'id_ticket' => $ticketPk, 'fecha' => $now, 'nombre' => $reviewer['nombre'], 'id_empleado' => $reviewer['id'],
        'observacion' => sprintf('%s rechazó la solicitud de autorización #%d para cotizar menos de %d inmuebles. Motivo: %s', $reviewer['nombre'], $requestId, self::MIN_PROPERTIES, $answer),
      ]);
      $this->repository->updateTask($ticketPk, \SCM\Commercial\TaskTouch::stamp($now));
    }
    if ($this->notifier !== null) {
      try {
        $this->notifier->authorizationAnswered($requestId, $ticketPk, $requester, $reviewer, $decision === 'autorizar', $answer, $quoteId, $result['enviado'] ?? null);
      } catch (\Throwable $exception) {
        error_log('[cotizaciones:autorizacion] ' . $exception->getMessage());
      }
    }
    return [
      'id_cotizacion' => $quoteId,
      'estado' => $decision === 'autorizar' ? QuoteAuthorizationRepository::APPROVED : QuoteAuthorizationRepository::REJECTED,
      'message' => $result !== null
        ? 'Solicitud #' . $requestId . ' autorizada. ' . $result['message']
        : 'Solicitud #' . $requestId . ' rechazada. Le avisamos a ' . $requester['nombre'] . '.',
    ];
  }

  /**
   * Solicitudes de autorización en la pestaña Cotizaciones. Gerencia (quien puede autorizar) y quien ve al equipo ven las
   * de todos; los demás, y Mis cotizaciones, solo las suyas.
   * @param array<string,mixed> $input
   * @return array{rows:list<array<string,mixed>>,counts:array<string,int>,estado:string,puede_autorizar:bool,objetivo:int,aviso:string}
   */
  public function authorizationListing(array $input): array
  {
    if (!$this->policy->canView(self::VIEW)) {
      throw new \RuntimeException('No tienes permiso para ver las cotizaciones.');
    }
    $state = is_scalar($input['ca_estado'] ?? null) && isset(QuoteAuthorizationRepository::STATES[(string) $input['ca_estado']]) ? (string) $input['ca_estado'] : QuoteAuthorizationRepository::PENDING;
    $mine = (string) ($input['portafolio'] ?? '') === '1';
    $scope = !$mine && ($this->canAuthorize() || $this->seesTeam($input)) ? null : trim(Auth::employeeId());
    $empty = ['rows' => [], 'counts' => array_fill_keys(array_keys(QuoteAuthorizationRepository::STATES), 0), 'estado' => $state, 'puede_autorizar' => $this->canAuthorize(), 'objetivo' => 0, 'aviso' => ''];
    if ($scope === '') {
      return $empty;
    }
    // Desde el aviso (ca_id): abre el estado de esa solicitud y la resalta; si ya se respondió, lo dice.
    $target = is_scalar($input['ca_id'] ?? null) ? (int) $input['ca_id'] : 0;
    $notice = '';
    $request = $target > 0 ? $this->authorizations->find($target) : null;
    if ($request !== null && ($scope === null || trim((string) $request['id_empleado']) === $scope)) {
      $state = (string) $request['estado'];
      if ($state !== QuoteAuthorizationRepository::PENDING) {
        $notice = 'La solicitud #' . $target . ' ya está ' . mb_strtolower(QuoteAuthorizationRepository::STATES[$state] ?? $state, 'UTF-8')
          . (trim((string) $request['nombre_revisor']) !== '' ? ' por ' . trim((string) $request['nombre_revisor']) : '') . ': no hay nada pendiente.';
      }
    } else {
      $target = 0;
    }
    return [
      'rows' => array_map(fn(array $row): array => $this->requestRow($row), $this->authorizations->search($state, $scope)),
      'counts' => $this->authorizations->counts($scope),
      'estado' => $state,
      'puede_autorizar' => $this->canAuthorize() && !$mine,
      'objetivo' => $target,
      'aviso' => $notice,
    ];
  }

  /** @param array<string,mixed> $row @return array<string,mixed> */
  private function requestRow(array $row): array
  {
    $created = strtotime((string) ($row['creado'] ?? '')) ?: 0;
    $reviewed = strtotime((string) ($row['revisado'] ?? '')) ?: 0;
    return [
      'id' => (int) $row['id'],
      'tarea' => (int) $row['id_ticket'],
      'estado' => (string) $row['estado'],
      'consultor' => trim((string) $row['nombre_empleado']),
      'propia' => trim((string) $row['id_empleado']) === trim(Auth::employeeId()),
      'cliente' => trim((string) $row['cliente']),
      'tipo' => trim((string) $row['tipo']),
      'codigos' => array_values(array_filter(explode(',', (string) $row['inmuebles']))),
      'consultado' => trim((string) $row['consultado']),
      'motivo' => trim((string) $row['motivo']),
      'fecha' => $created > 0 ? date('d/m/Y H:i', $created) : '',
      'revisor' => trim((string) $row['nombre_revisor']),
      'respuesta' => trim((string) ($row['respuesta'] ?? '')),
      'revisado' => $reviewed > 0 ? date('d/m/Y H:i', $reviewed) : '',
      'id_cotizacion' => (int) $row['id_cotizacion'],
    ];
  }

  /** La tarea existe y se puede cotizar (arriendo o venta). @return array<string,mixed> */
  private function quotableTask(int $ticketPk): array
  {
    $task = $this->repository->task($ticketPk);
    if ($task === null) {
      throw new \InvalidArgumentException('La tarea no existe.');
    }
    if (!CommercialTaskTools::allowsTask(CommercialTaskTools::QUOTE, $task)) {
      throw new \RuntimeException(CommercialTaskTools::deniedMessage(CommercialTaskTools::QUOTE, $task));
    }
    return $task;
  }

  // ── Listado ─────────────────────────────────────────

  /** @param array<string,mixed> $input */
  public function seesTeam(array $input): bool
  {
    return $this->policy->seesTeam(self::VIEW, $input);
  }

  /**
   * @param array<string,mixed> $input
   * @return array{rows:list<array<string,mixed>>,total:int,mes:int,page:int,per_page:int,filters:array<string,string>,team:bool,mine:bool}
   */
  public function listing(array $input): array
  {
    if (!$this->policy->canView(self::VIEW)) {
      throw new \RuntimeException('No tienes permiso para ver las cotizaciones.');
    }
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? mb_substr(trim((string) $input[$key]), 0, 120, 'UTF-8') : '';
    $filters = ['q' => $text('cq_q'), 'tipo' => in_array($text('cq_tipo'), self::TYPES, true) ? $text('cq_tipo') : '', 'empleado' => $text('cq_empleado'), 'desde' => $text('cq_desde'), 'hasta' => $text('cq_hasta')];
    $team = $this->seesTeam($input);
    $page = max(1, (int) $text('cq_pag'));
    $scope = $team ? null : trim(Auth::employeeId());
    if ($scope === '') {
      // Si no se sabe quién es, no se muestra nada.
      return ['rows' => [], 'total' => 0, 'mes' => 0, 'page' => 1, 'per_page' => self::LIST_PER_PAGE, 'filters' => $filters, 'team' => $team, 'mine' => (string) ($input['portafolio'] ?? '') === '1'];
    }
    if (!$team) {
      $filters['empleado'] = '';
    }
    $result = $this->repository->search($filters, $scope, $page, self::LIST_PER_PAGE);
    return [
      'rows' => array_map(fn(array $row): array => $this->listRow($row), $result['rows']),
      'total' => $result['total'],
      'mes' => $result['mes'],
      'page' => $page,
      'per_page' => self::LIST_PER_PAGE,
      'filters' => $filters,
      'team' => $team,
      'mine' => (string) ($input['portafolio'] ?? '') === '1',
    ];
  }

  /** @return array<string,string> */
  public function creators(): array
  {
    return $this->repository->creators();
  }

  /**
   * Enlace público de una cotización que la persona puede abrir: la suya, cualquiera si ve todo el equipo, o una de una
   * tarea que ya se le validó ($ticketPk > 0).
   */
  public function viewUrl(int $id, int $ticketPk = 0): string
  {
    $quote = $this->repository->find($id);
    if ($quote === null) {
      throw new \InvalidArgumentException('La cotización no existe.');
    }
    $own = trim((string) ($quote['id_empleado'] ?? '')) !== '' && trim((string) $quote['id_empleado']) === trim(Auth::employeeId());
    $ofTask = $ticketPk > 0 && trim((string) ($quote['id_ticket'] ?? '')) === (string) $ticketPk;
    $allowed = $ofTask || ($this->policy->canView(self::VIEW) && ($own || $this->policy->canSeeAll(self::VIEW)));
    if (!$allowed) {
      throw new \RuntimeException('No tienes permiso para ver esta cotización.');
    }
    return PublicQuoteAccess::url($id);
  }

  // ── Vista pública ───────────────────────────────────

  /**
   * Ruta del PDF de la cotización con los datos de hoy: el guardado si sigue al día; si falta o algún inmueble cambió,
   * uno nuevo. Si Chromium no responde, el anterior (aunque esté desactualizado) o null si nunca se pudo generar.
   */
  public function pdfPath(int $id): ?string
  {
    if ($this->pdfs === null || $id < 1) {
      return null;
    }
    $quote = $this->publicData($id);
    if ($quote === null) {
      return null;
    }
    $current = $this->pdfs->current($id, $quote);
    if ($current !== null) {
      return $current;
    }
    try {
      $stored = $this->pdfs->store($id, $quote, PublicQuoteAccess::url($id));
    } catch (\Throwable $exception) {
      error_log('[cotizaciones:pdf] ' . $exception->getMessage());
      $stored = null;
    }
    return $stored ?? $this->pdfs->existing($id);
  }

  /**
   * Todo lo que ve el cliente en su enlace. No incluye datos internos (dirección exacta, propietario, llaves).
   * @return array<string,mixed>|null
   */
  public function publicData(int $id): ?array
  {
    $quote = $this->repository->find($id);
    if ($quote === null) {
      return null;
    }
    $type = in_array(trim((string) ($quote['tipo'] ?? '')), self::TYPES, true) ? trim((string) $quote['tipo']) : 'Arriendo';
    $codes = CommercialQuotesRepository::codes($quote['inmuebles'] ?? '');
    $rows = $this->repository->propertiesByCodes($codes);
    $photos = $this->photos($rows, true);
    // El inmueble por el que preguntó el cliente va marcado. Sin la columna inmueble_consultado (bin/add-quote-link-fields.php)
    // se toma el de la tarea, si va en la cotización.
    $consulted = array_key_exists('inmueble_consultado', $quote) ? trim((string) $quote['inmueble_consultado']) : self::taskProperty($this->repository->task((int) ($quote['id_ticket'] ?? 0)) ?? []);
    $consulted = in_array($consulted, $codes, true) ? $consulted : '';
    $items = [];
    foreach ($rows as $row) {
      $code = trim((string) $row['codigo']);
      $items[] = QuoteComparison::normalize($row, $type) + [
        'fotos' => $photos[$code] ?? [],
        'descripcion' => trim(strip_tags((string) ($row['descripcion'] ?? ''))),
        'copropiedad' => trim((string) ($row['copropiedad'] ?? '')),
        'video' => self::safeUrl((string) ($row['video'] ?? '')),
        'disponible' => CommercialQuotesRepository::isQuotable($row),
        'consultado' => $consulted !== '' && $code === $consulted,
        'url_portal' => self::portalUrl($code),
      ];
    }
    $comparison = QuoteComparison::compare($items, $type);
    foreach ($items as $index => $item) {
      $items[$index]['ventajas'] = $comparison['advantages'][$index] ?? [];
    }
    $employee = $this->repository->employee(trim((string) ($quote['id_empleado'] ?? ''))) ?? [];
    $branch = $this->repository->branch(trim((string) ($quote['sucursal'] ?? ''))) ?? [];
    $settings = self::settingsFrom($this->settings);
    $fecha = (int) ($quote['fecha'] ?? 0);
    return [
      'id' => $id,
      'tipo' => $type,
      'fecha' => $fecha > 0 ? date('d/m/Y', $fecha) : '',
      'cliente' => trim((string) ($quote['destinatario'] ?? '')),
      'observaciones' => trim((string) ($quote['observaciones'] ?? '')),
      'asesor' => [
        'nombre' => trim((string) ($employee['nombre'] ?? '')) ?: trim((string) ($quote['creador'] ?? '')) ?: 'Equipo comercial',
        'correo' => trim((string) ($employee['correo'] ?? '')) ?: trim((string) ($quote['email_creador'] ?? '')),
        'celular' => trim((string) ($employee['celular'] ?? '')) ?: trim((string) ($quote['celular_creador'] ?? '')),
      ],
      'gerente' => ['nombre' => trim((string) ($branch['gerente_comercial'] ?? '')), 'celular' => trim((string) ($branch['celular_ge_comercial'] ?? ''))],
      'inmuebles' => $items,
      'comparacion' => $comparison,
      'notas' => array_values(array_filter([$type === 'Arriendo' ? $settings['nota_arriendo'] : '', $settings['notas']], static fn(string $note): bool => $note !== '')),
    ];
  }

  // ── Apoyo ───────────────────────────────────────────

  /** @param array<string,mixed> $row @return array<string,mixed> */
  private function listRow(array $row): array
  {
    $id = (int) ($row['_ID'] ?? 0);
    $fecha = (int) ($row['fecha'] ?? 0);
    if ($fecha <= 0 && trim((string) ($row['cct_created'] ?? '')) !== '') {
      $fecha = strtotime((string) $row['cct_created']) ?: 0;
    }
    return [
      'id' => $id,
      'fecha' => $fecha > 0 ? date('d/m/Y H:i', $fecha) : '',
      'cliente' => trim((string) ($row['destinatario'] ?? '')),
      'email' => trim((string) ($row['email'] ?? '')),
      'celular' => trim((string) ($row['celular'] ?? '')),
      'tipo' => trim((string) ($row['tipo'] ?? '')),
      'codigos' => CommercialQuotesRepository::codes($row['inmuebles'] ?? ''),
      'tarea' => (int) ($row['id_ticket'] ?? 0),
      'asesor' => trim((string) ($row['creador'] ?? '')),
      'propia' => trim((string) ($row['id_empleado'] ?? '')) !== '' && trim((string) $row['id_empleado']) === trim(Auth::employeeId()),
    ];
  }

  /** @return array<string,array{alerta:int,vencido:int}> */
  private function limits(): array
  {
    return $this->limits ??= CommercialSettingsService::propertyUpdateLimits($this->settings);
  }

  /**
   * Fotos de cada inmueble por código: portada primero y, con $gallery, toda la galería.
   * @param list<array<string,mixed>> $rows
   * @return array<string,list<string>>
   */
  private function photos(array $rows, bool $gallery): array
  {
    $plan = [];
    $ids = [];
    foreach ($rows as $row) {
      $code = trim((string) ($row['codigo'] ?? ''));
      $parts = [trim((string) ($row['foto_portada'] ?? ''))];
      $galleryIds = array_map('trim', explode(',', (string) ($row['galeria'] ?? '')));
      $parts = array_merge($parts, $gallery ? $galleryIds : array_slice($galleryIds, 0, 1));
      $plan[$code] = array_values(array_filter($parts, static fn(string $part): bool => $part !== ''));
      foreach ($plan[$code] as $part) {
        if (ctype_digit($part)) {
          $ids[] = (int) $part;
        }
      }
    }
    $map = $this->repository->mediaUrls($ids);
    $out = [];
    foreach ($plan as $code => $parts) {
      $urls = [];
      foreach ($parts as $part) {
        // El panel y la cotización son https: las fotos de WordPress guardadas con http se piden por https.
        $url = (string) preg_replace('#^http://#i', 'https://', ctype_digit($part) ? ($map[(int) $part] ?? '') : self::safeUrl($part));
        if ($url !== '' && !in_array($url, $urls, true)) {
          $urls[] = $url;
        }
      }
      $out[(string) $code] = $gallery ? $urls : array_slice($urls, 0, 1);
    }
    return $out;
  }

  public static function portalUrl(string $code): string
  {
    return 'https://sucasainmobiliaria.com.co/inmuebles/inmueble-' . rawurlencode($code);
  }

  private static function safeUrl(string $url): string
  {
    $url = trim($url);
    return $url !== '' && filter_var($url, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $url) === 1 ? $url : '';
  }

  private static function amount(string $value): float
  {
    $digits = (string) preg_replace('/\D/', '', $value);
    return $digits === '' ? 0.0 : (float) $digits;
  }
}
