<?php

declare(strict_types=1);

namespace SCM\Http\Controller;

use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\Pph\AllyFile;
use SCM\Commercial\Pph\ClubPphRecordsService;
use SCM\Commercial\Pph\ClubPphService;
use SCM\Core\Csrf;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Http\Response\JsonResponse;
use SCM\Views\CommercialClubPphView;
use SCM\Views\CommercialClubPphPilotView;

/**
 * Club PPH (Registrar › Club PPH, Registros › Club PPH y Mis Club PPH): listados (aliados, historial de puntos, premios y fondo), formulario, registro, edición, teléfono
 * repetido y agregar al fondo. El servicio valida la vista, su alcance, la subpestaña registrar (Registrar aliado) y las
 * acciones pph_registrar y pph_editar.
 */
final class CommercialPphApiController
{
  private CommercialAccessPolicy $policy;
  private ClubPphService $service;

  /** @param array<string,mixed> $config */
  public function __construct(Database $db, Settings $settings, private Csrf $csrf, array $config, ?ClubPphService $service = null)
  {
    $adminCargos = is_array($config['dashboard_admin_cargos'] ?? null) ? $config['dashboard_admin_cargos'] : ['11', '12', '13', '14'];
    $this->policy = new CommercialAccessPolicy($settings, $db, $adminCargos);
    $this->service = $service ?? new ClubPphService($db, $this->policy, $settings);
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

  /** @param array<string,mixed> $input */
  public function list(array $input): never
  {
    $section = (string) ($input['subtab'] ?? '');
    $this->guarded($input, fn(): array => ['html' => ClubPphRecordsService::handles($section)
      ? CommercialClubPphView::records($this->service->records()->listing($section, $input))
      : CommercialClubPphView::results($this->service->listing($input))]);
  }

  /** Formulario vacío (registrar) o del aliado (editar). @param array<string,mixed> $input */
  public function form(array $input): never
  {
    $this->guarded($input, function () use ($input): array {
      if (!$this->policy->canView(ClubPphService::VIEW)) throw new \RuntimeException('No tienes permiso para ver el Club PPH.');
      $id = (int) ($input['id'] ?? 0);
      if ($id > 0) {
        $row = $this->service->find($id);
        if ($row === null) throw new \InvalidArgumentException('El aliado ya no existe.');
        if (!$this->service->canEdit($row)) throw new \RuntimeException('No tienes permiso para editar este aliado.');
        return ['html' => CommercialClubPphView::form($this->service->options(), $row, $this->service->checksFiles() ? AllyFile::evaluate($row, time(), $this->service->answersOf($id)) : null)];
      }
      if (!$this->service->canRegister()) throw new \RuntimeException('No tienes permiso para registrar aliados del Club PPH.');
      return ['html' => CommercialClubPphView::form($this->service->options())];
    });
  }

  /** @param array<string,mixed> $input */
  public function save(array $input): never
  {
    $this->guarded($input, function () use ($input): array {
      $id = (int) ($input['id'] ?? 0);
      return $id > 0 ? ['message' => $this->service->update($id, $input)] : $this->service->register($input);
    });
  }

  /** @param array<string,mixed> $input */
  public function phone(array $input): never
  {
    $this->guarded($input, function () use ($input): array {
      if (!$this->policy->canView(ClubPphService::VIEW)) throw new \RuntimeException('No tienes permiso para ver el Club PPH.');
      return ['exists' => $this->service->phoneExists((string) ($input['telefono'] ?? ''), (int) ($input['except'] ?? 0))];
    });
  }

  /** Conjuntos por ubicar: dice en qué barrio quedan, o lo quita. @param array<string,mixed> $input */
  public function buildingsSave(array $input): never
  {
    $this->guarded($input, function () use ($input): array {
      $message = $this->service->placeBuildings($input);
      return ['message' => $message, 'html' => CommercialClubPphView::buildings($this->service->buildings())];
    });
  }

  /** Piloto de revisión: la lista. @param array<string,mixed> $input */
  public function pilotList(array $input): never
  {
    $this->guarded($input, fn(): array => ['html' => CommercialClubPphPilotView::board($this->service->pilot($input))]);
  }

  /** La ventana para revisar a un aliado. Abrirla no cuenta como revisión. @param array<string,mixed> $input */
  public function pilotForm(array $input): never
  {
    $this->guarded($input, fn(): array => ['html' => CommercialClubPphPilotView::form($this->service->pilotForm((int) ($input['id'] ?? 0)))]);
  }

  /** @param array<string,mixed> $input */
  public function pilotSave(array $input): never
  {
    $this->guarded($input, fn(): array => ['message' => $this->service->pilotSave($input)]);
  }

  /** @param array<string,mixed> $input */
  public function fund(array $input): never
  {
    $this->guarded($input, fn(): array => ['message' => $this->service->addToFund((int) ($input['id'] ?? 0))]);
  }
}
