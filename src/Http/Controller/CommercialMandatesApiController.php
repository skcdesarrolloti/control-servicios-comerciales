<?php

declare(strict_types=1);

namespace SCM\Http\Controller;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialTicketsRepository;
use SCM\Commercial\Mandates\ClosingSheetsListing;
use SCM\Commercial\Mandates\CommercialMandateFormService;
use SCM\Commercial\Mandates\CommercialMandatesRepository;
use SCM\Commercial\Mandates\CommercialMandatesService;
use SCM\Commercial\Mandates\MandateSignature;
use SCM\Commercial\Studies\CommercialStudiesRepository;
use SCM\Core\Csrf;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Response\JsonResponse;
use SCM\Views\CommercialClosingSheetsView;
use SCM\Views\CommercialMandateFormView;
use SCM\Views\CommercialMandatesView;

/**
 * Contratos de mandato en el panel: la pestaña (listado y popup), la ventana del popup de la tarea (Gestión operativa ›
 * Contrato de mandato), el formulario de crear y editar, el envío a firma y los buscadores del formulario.
 * Valida la vista y su alcance, que la tarea sea de la persona (como estudios) y las acciones mandato_crear y
 * mandato_enviar_firma (también en el servicio).
 */
final class CommercialMandatesApiController
{
  private Database $db;
  private Settings $settings;
  private CommercialAccessPolicy $policy;
  private CommercialMandatesService $service;
  private CommercialMandateFormService $form;
  private CommercialTicketsRepository $tickets;
  private Csrf $csrf;
  /** @var array<int|string,mixed> */
  private array $defaultCargos;

  /** @param array<string,mixed> $config */
  public function __construct(Database $db, Settings $settings, Csrf $csrf, array $config, ?CommercialMandatesService $service = null, ?CommercialMandateFormService $form = null)
  {
    $this->db = $db;
    $this->settings = $settings;
    $this->csrf = $csrf;
    $adminCargos = is_array($config['dashboard_admin_cargos'] ?? null) ? $config['dashboard_admin_cargos'] : ['11', '12', '13', '14'];
    $this->defaultCargos = is_array($config['commercial_employee_cargos'] ?? null) ? $config['commercial_employee_cargos'] : ['1', '6', '9', '10', '11', '12', '13', '14', '17'];
    $this->policy = new CommercialAccessPolicy($settings, $db, $adminCargos);
    $this->service = $service ?? new CommercialMandatesService($db, $this->policy);
    $this->form = $form ?? new CommercialMandateFormService($db, $this->policy, null, MandateSignature::fromConfig($config));
    $this->tickets = new CommercialTicketsRepository($db);
  }

  /** @param array<string,mixed> $input */
  private function guarded(array $input, callable $work): never
  {
    if (!$this->csrf->verify('commercial_nonce', (string) ($input['nonce'] ?? ''), false)) {
      JsonResponse::error('Verificación de seguridad fallida.', 403);
    }
    try {
      JsonResponse::success($work());
    } catch (\InvalidArgumentException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\PDOException $exception) {
      throw $exception;
    } catch (\RuntimeException $exception) {
      JsonResponse::error($exception->getMessage(), 403);
    }
  }

  // ── Pestaña Mandatos ───────────────────────────────

  /** @param array<string,mixed> $input */
  public function list(array $input): never
  {
    $this->guarded($input, fn(): array => ['html' => CommercialMandatesView::results($this->service->listing($input))]);
  }

  /** Hojas de cierre / Mis cierres (filtros, estados y páginas). @param array<string,mixed> $input */
  public function closingList(array $input): never
  {
    $this->guarded($input, fn(): array => ['html' => CommercialClosingSheetsView::results((new ClosingSheetsListing($this->db, $this->policy))->listing($input))]);
  }

  /** @param array<string,mixed> $input */
  public function view(array $input): never
  {
    $this->guarded($input, fn(): array => ['html' => CommercialMandatesView::viewer($this->openable((int) ($input['id'] ?? 0)), (string) ($input['vista'] ?? ''))]);
  }

  /** Mandato que la persona puede abrir. */
  private function openable(int $id): int
  {
    $mandate = $this->service->repository()->find($id);
    if ($mandate === null) {
      throw new \InvalidArgumentException('El mandato no existe.');
    }
    if (!$this->service->canOpen($mandate)) {
      throw new \RuntimeException('No tienes permiso para ver este mandato.');
    }
    return $id;
  }

  // ── Popup de la tarea ──────────────────────────────

  /**
   * La tarea debe ser de la persona, salvo que vea todo el equipo en alguna pestaña de tareas (como estudios).
   * @param array<string,mixed> $input
   */
  private function taskPk(array $input): int
  {
    $pk = (int) ($input['ticket_pk'] ?? 0);
    if ($pk <= 0) {
      return 0;
    }
    if (!$this->policy->canAct('ver_ticket')) {
      throw new \RuntimeException('No tienes permiso para ver tareas.');
    }
    if (!$this->policy->canSeeAllTasks()) {
      $raw = $this->settings->get('commercial_employee_cargos', null);
      $cargos = array_values(array_filter(array_map(static fn($id): string => trim((string) $id), is_array($raw) && $raw !== [] ? $raw : $this->defaultCargos)));
      if (!$this->tickets->ticketMatchesEmployeeFilter($pk, $this->tickets->currentEmployeeTicketFilter($cargos))) {
        throw new \RuntimeException('Esta tarea no está asignada a tu usuario.');
      }
    }
    return $pk;
  }

  /** @return array{task:array<string,mixed>,studies:list<array<string,mixed>>,property:string} */
  private function taskContext(int $pk): array
  {
    $task = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [$pk]);
    if (!is_array($task)) {
      throw new \InvalidArgumentException('La tarea no existe.');
    }
    $studies = (new CommercialStudiesRepository($this->db))->forTask($pk);
    return ['task' => $task, 'studies' => $studies, 'property' => CommercialMandatesRepository::taskProperty($task, $studies)];
  }

  /** @return array{html:string} */
  private function taskPanel(int $pk, string $flash = ''): array
  {
    if (!$this->policy->canView(CommercialMandatesService::VIEW)) {
      throw new \RuntimeException('No tienes permiso para ver los contratos de mandato.');
    }
    $context = $this->taskContext($pk);
    $rows = $this->service->repository()->forTask($pk, array_map(static fn(array $study): int => (int) $study['_ID'], $context['studies']), $context['property'], (string) ($context['task']['cct_created'] ?? ''));
    // Primera etapa del cierre del negocio: el estudio de aseguradora aprobado (no desistido).
    $approved = null;
    foreach ($context['studies'] as $study) {
      if (trim((string) ($study['estado'] ?? '')) === 'Aprobado' && mb_strtolower(trim((string) ($study['estado_contrato'] ?? '')), 'UTF-8') !== 'desistido') {
        $approved = ['id' => (int) $study['_ID'], 'aseguradora' => trim((string) ($study['aseguradora'] ?? '')), 'solicitud' => trim((string) ($study['num_solicitud'] ?? ''))];
        break;
      }
    }
    // Desistir negocio desde la ventana: el estudio aprobado que todavía no se entrega, con el permiso de desistir.
    $desist = 0;
    if ($this->policy->canAct(\SCM\Commercial\Studies\CommercialStudiesService::ACTION_DESIST)) {
      foreach ($context['studies'] as $study) {
        if (\SCM\Commercial\Studies\CommercialStudiesService::desistable($study)) {
          $desist = (int) $study['_ID'];
          break;
        }
      }
    }
    return ['html' => CommercialMandatesView::taskPanel([
      'estudio' => $approved, 'desistir' => $desist,
      'ticket' => $pk, 'asunto' => trim((string) ($context['task']['asunto'] ?? '')),
      'rows' => array_map(fn(array $row): array => $this->service->summary($row), $rows),
      'can_create' => $this->form->canEdit(), 'can_new' => $this->form->canEdit() && $this->taskMandate($pk, $context, $rows) === 0, 'can_sign' => $this->policy->canAct(CommercialMandateFormService::ACTION_SIGN), 'can_closing' => $this->service->canClosing(), 'can_leased' => $this->form->canLeased(), 'can_send' => $this->service->canSend(), 'flash' => $flash,
    ])];
  }

  /** @param array<string,mixed> $input */
  public function task(array $input): never
  {
    $this->guarded($input, function () use ($input): array {
      $pk = $this->taskPk($input);
      if ($pk <= 0) {
        throw new \InvalidArgumentException('Tarea inválida.');
      }
      return $this->taskPanel($pk);
    });
  }

  /**
   * Mandato que ya tiene la tarea (0 si no): el creado desde ella o desde sus estudios, o uno sin firmar de su
   * inmueble. Una tarea tiene un solo mandato: con uno, no se crea otro (se edita ese).
   * @param array{task:array<string,mixed>,studies:list<array<string,mixed>>,property:string}|null $context
   * @param list<array<string,mixed>>|null $rows Mandatos de la tarea (forTask), si ya se leyeron.
   */
  private function taskMandate(int $pk, ?array $context = null, ?array $rows = null): int
  {
    $context ??= $this->taskContext($pk);
    $studies = array_map(static fn(array $study): int => (int) $study['_ID'], $context['studies']);
    $rows ??= $this->service->repository()->forTask($pk, $studies, $context['property'], (string) ($context['task']['cct_created'] ?? ''));
    foreach ($rows as $row) {
      // El de un negocio desistido no cuenta: con otro inmueble se hace otro mandato.
      if (CommercialMandatesRepository::desisted($row)) {
        continue;
      }
      $own = trim((string) ($row['id_ticket'] ?? '')) === (string) $pk || in_array((int) ($row['id_estudio_aseguradora'] ?? 0), $studies, true);
      if ($own || trim((string) ($row['estado'] ?? '')) !== 'Firmado') {
        return (int) $row['_ID'];
      }
    }
    return 0;
  }

  /** Código del inmueble ya arrendado del formulario (arriendo_inmueble), o vacío. @param array<string,mixed> $input */
  private static function leasedCode(array $input): string
  {
    $code = trim((string) ($input['arriendo_inmueble'] ?? ''));
    return preg_match('/^[0-9A-Za-z-]{1,40}$/', $code) === 1 ? $code : '';
  }

  private function assertNoTaskMandate(int $pk): void
  {
    $existing = $pk > 0 ? $this->taskMandate($pk) : 0;
    if ($existing > 0) {
      throw new \InvalidArgumentException('Esta tarea ya tiene el mandato #' . $existing . ': edítalo en vez de crear otro.');
    }
  }

  // ── Formulario ─────────────────────────────────────

  /** @param array<string,mixed> $input */
  public function form(array $input): never
  {
    $this->guarded($input, function () use ($input): array {
      if (!$this->form->canEdit()) {
        throw new \RuntimeException('No tienes permiso para crear o editar mandatos.');
      }
      $pk = $this->taskPk($input);
      $id = (int) ($input['id'] ?? 0);
      $mandate = $id > 0 ? $this->service->repository()->find($this->openable($id)) : null;
      if ($id <= 0) {
        $this->assertNoTaskMandate($pk);
      }
      if ($mandate !== null && trim((string) ($mandate['estado'] ?? '')) === 'Firmado') {
        throw new \InvalidArgumentException('Este mandato ya está firmado: no se puede editar.');
      }
      $studies = [];
      $study = 0;
      $property = '';
      $subtitle = 'Contratos de mandato';
      // Mandato de un inmueble ya arrendado (tarjeta del inmueble): sin tarea ni hoja de cierre.
      $leased = $id <= 0 && $pk <= 0 ? self::leasedCode($input) : '';
      if ($leased !== '') {
        $lease = $this->form->leaseFor($leased);
        $html = CommercialMandateFormView::render($this->form->leaseValues($leased, $lease), $this->form->options(), $this->form->calculator()->parameters(), [
          'id' => 0, 'ticket' => 0, 'estudio' => 0, 'estudios' => [], 'estado' => '', 'volver' => '', 'arriendo' => $leased, 'contrato_arriendo' => (int) $lease['_ID'],
        ]);
        return ['html' => CommercialMandatesView::formPanel($html, 0, 0, 'Inmueble #' . $leased . ' · ya arrendado (contrato de arrendamiento #' . (int) $lease['_ID'] . ')')];
      }
      if ($pk > 0) {
        $context = $this->taskContext($pk);
        $property = $context['property'];
        $subtitle = 'Tarea #' . $pk . (trim((string) ($context['task']['asunto'] ?? '')) !== '' ? ' · ' . trim((string) $context['task']['asunto']) : '');
        foreach ($context['studies'] as $row) {
          $studies[] = ['id' => (int) $row['_ID'], 'label' => '#' . (int) $row['_ID'] . ' · ' . trim((string) ($row['aseguradora'] ?? '')) . ' · ' . trim((string) ($row['estado'] ?? ''))];
          if ($study === 0 && trim((string) ($row['estado'] ?? '')) === 'Aprobado') {
            $study = (int) $row['_ID'];
          }
        }
      }
      $values = $this->form->initialValues($mandate, $property);
      $html = CommercialMandateFormView::render($values, $this->form->options(), $this->form->calculator()->parameters(), [
        'id' => $id, 'ticket' => $pk, 'estudio' => $study, 'estudios' => $studies, 'estado' => (string) ($mandate['estado'] ?? ''), 'volver' => '',
      ]);
      return ['html' => CommercialMandatesView::formPanel($html, $id, $pk, $subtitle)];
    });
  }

  /** @param array<string,mixed> $input */
  public function save(array $input): never
  {
    $this->guarded($input, function () use ($input): array {
      $pk = $this->taskPk($input);
      $id = (int) ($input['id'] ?? 0);
      if ($id <= 0) {
        $this->assertNoTaskMandate($pk);
      }
      // Inmueble ya arrendado: se vuelve a validar el permiso y el contrato, y el mandato queda de ese inmueble.
      $leased = $id <= 0 && $pk <= 0 ? self::leasedCode($input) : '';
      if ($leased !== '') {
        $lease = $this->form->leaseFor($leased);
        $input['id_inmueble'] = $leased;
        $result = $this->form->save($input, null, ['arriendo' => (int) $lease['_ID']]);
        return [
          'message' => 'Se creó el mandato #' . $result['id'] . ' del inmueble #' . $leased . '. Como ya está arrendado, no necesita hoja de cierre: envíaselo al propietario para que lo revise (opcional) y envíalo a firma desde Mis mandatos.',
          'id' => $result['id'],
          'abrir' => 'index.php?tab=mandatos&portafolio=1&ma_q=' . $result['id'],
        ];
      }
      $result = $this->form->save($input, $id > 0 ? $id : null, ['ticket' => $pk, 'estudio' => (int) ($input['id_estudio'] ?? 0)]);
      $message = $id > 0
        ? 'Se guardaron los cambios del mandato #' . $result['id'] . ($result['firma'] ? ' y se actualizó su contrato en eSignatures.' : ($result['reenviar']
          ? '. Ya estaba en firma: el contrato de eSignatures no se actualizó porque la hoja de cierre no está aprobada. Cuando esté listo, usa "Reenviar a firma".'
          : (($result['sin_contrato'] ?? false)
            ? '. Este mandato se envió a firma antes del panel (por Make) y el panel no tiene su contrato de eSignatures: para que los propietarios firmen con estos datos, usa "Reenviar a firma" y anula el contrato anterior en eSignatures.'
            : '.')))
        : 'Se creó el mandato #' . $result['id'] . '. Ahora sigue los pasos de abajo: si quieres, envíaselo al propietario para que lo revise; haz la hoja de cierre y, cuando esté aprobada, envíalo a firma.';
      return ['message' => $message, 'id' => $result['id']] + ($pk > 0 ? $this->taskPanel($pk, $message) : []);
    });
  }

  /** Enviar el enlace de revisión al propietario desde la ventana de la tarea (como en mandato.php). @param array<string,mixed> $input */
  public function sendOwner(array $input): never
  {
    $this->guarded($input, function () use ($input): array {
      $pk = $this->taskPk($input);
      $id = $this->openable((int) ($input['id'] ?? 0));
      $message = $this->service->sendToOwners($id)['message'];
      return ['message' => $message] + ($pk > 0 ? $this->taskPanel($pk, $message) : []);
    });
  }

  /** @param array<string,mixed> $input */
  public function sign(array $input): never
  {
    $this->guarded($input, function () use ($input): array {
      $pk = $this->taskPk($input);
      $id = $this->openable((int) ($input['id'] ?? 0));
      $mandate = $this->service->repository()->find($id) ?? [];
      // sendToSign exige que la hoja de cierre esté aprobada (la revisión del propietario es opcional).
      $result = $this->form->sendToSign($id);
      $message = 'El mandato #' . $id . ' se envió a firma digital' . (trim((string) ($mandate['id_esignatures'] ?? '')) !== '' && $result['contrato'] === trim((string) $mandate['id_esignatures']) ? ' (se actualizó el mismo contrato).' : '.');
      return ['message' => $message] + ($pk > 0 ? $this->taskPanel($pk, $message) : []);
    });
  }

  /** Mandato hecho con Nuevo mandato de un inmueble ya arrendado: se envía a firma sin hoja de cierre. @param array<string,mixed> $input */
  public function markLeased(array $input): never
  {
    $this->guarded($input, function () use ($input): array {
      $pk = $this->taskPk($input);
      $id = $this->openable((int) ($input['id'] ?? 0));
      $result = $this->form->markLeased($id);
      $message = 'Listo: el mandato #' . $id . ' es de un inmueble ya arrendado (contrato de arrendamiento #' . $result['contrato'] . ') y ya se puede enviar a firma sin hoja de cierre.';
      return ['message' => $message] + ($pk > 0 ? $this->taskPanel($pk, $message) : []);
    });
  }

  /** @param array<string,mixed> $input */
  public function search(array $input): never
  {
    $this->guarded($input, function () use ($input): array {
      if (!$this->form->canEdit()) {
        throw new \RuntimeException('No tienes permiso para crear o editar mandatos.');
      }
      $query = mb_substr(trim((string) ($input['q'] ?? '')), 0, 80);
      return ['items' => (string) ($input['tipo'] ?? '') === 'copropiedad' ? $this->form->searchCoOwnerships($query) : $this->form->searchOwners($query)];
    });
  }

  /** @param array<string,mixed> $input */
  public function property(array $input): never
  {
    $this->guarded($input, function () use ($input): array {
      if (!$this->form->canEdit()) {
        throw new \RuntimeException('No tienes permiso para crear o editar mandatos.');
      }
      $values = $this->form->propertyValues(mb_substr(trim((string) ($input['codigo'] ?? '')), 0, 40));
      if ($values === []) {
        throw new \InvalidArgumentException('No encontramos ese inmueble. Revisa el código.');
      }
      return ['campos' => $values];
    });
  }
}
