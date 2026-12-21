<?php

declare(strict_types=1);

namespace SCM\Http\Controller;

use SCM\Commercial\Profile\CommercialBudgetReport;
use SCM\Commercial\Profile\StaffProfileRepository;
use SCM\Core\Auth;
use SCM\Core\Csrf;
use SCM\Core\Database;
use SCM\Http\Response\JsonResponse;

/**
 * Menú del usuario (clic en el nombre): Mi perfil, Mis políticas, Mis funciones y Mis ejecuciones y presupuestos.
 * Son consultas personales que tiene todo funcionario, como «Mi gestión» del panel inmobiliario: no se configuran por
 * cargo y cada endpoint responde solo con lo del `id_empleado` de la sesión (nunca acepta otro id del navegador).
 * Si no se sabe quién es la persona no se muestra nada.
 */
final class CommercialProfileApiController
{
  private StaffProfileRepository $profiles;
  /** @var \Closure():CommercialBudgetReport */
  private \Closure $budgets;

  /** @param (\Closure():CommercialBudgetReport)|null $budgets */
  public function __construct(private Database $db, private Csrf $csrf, ?StaffProfileRepository $profiles = null, ?\Closure $budgets = null)
  {
    $this->profiles = $profiles ?? new StaffProfileRepository($db);
    $this->budgets = $budgets ?? static fn(): CommercialBudgetReport => CommercialBudgetReport::remote();
  }

  /** El `id_empleado` real de la sesión; vacío si no se sabe quién es. */
  private function me(): string
  {
    $id = trim(Auth::employeeId());
    if ($id !== '' || Auth::userId() <= 0) {
      return $id;
    }
    return trim((string) $this->db->getVar('SELECT `id_empleado` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE `_ID` = ? LIMIT 1', [Auth::userId()]));
  }

  /** @param array<string,mixed> $input @param callable(string):array<string,mixed> $work */
  private function guarded(array $input, callable $work): never
  {
    if (!Auth::isLoggedIn() || !$this->csrf->verify('commercial_nonce', (string) ($input['nonce'] ?? ''), false)) {
      JsonResponse::error('Verificación de seguridad fallida.', 403);
    }
    $me = $this->me();
    if ($me === '') {
      JsonResponse::error('Tu usuario no tiene un funcionario asociado.', 403);
    }
    try {
      JsonResponse::success($work($me));
    } catch (\DomainException $exception) {
      JsonResponse::error($exception->getMessage(), 422);
    } catch (\RuntimeException $exception) {
      error_log('[mi-perfil] ' . $exception->getMessage());
      JsonResponse::error($exception->getMessage(), 502);
    }
  }

  /** @param array<string,mixed> $input */
  public function profile(array $input): never
  {
    $this->guarded($input, function (string $me): array {
      $data = $this->profiles->profile($me);
      if ($data === null) {
        throw new \DomainException('No se encontró un funcionario asociado a tu usuario.');
      }
      return $data;
    });
  }

  /** @param array<string,mixed> $input */
  public function policies(array $input): never
  {
    $this->guarded($input, fn(string $me): array => ['cargos' => $this->profiles->cargoNames($me), 'politicas' => $this->profiles->policies($me)]);
  }

  /** @param array<string,mixed> $input */
  public function policy(array $input): never
  {
    $this->guarded($input, function (string $me) use ($input): array {
      $record = $this->profiles->policy((int) ($input['id'] ?? 0), $me);
      if ($record === null) {
        throw new \DomainException('Esta política no está asignada a tu cargo o ya no está vigente.');
      }
      return ['record' => $record];
    });
  }

  /** @param array<string,mixed> $input */
  public function policyConfirm(array $input): never
  {
    $this->guarded($input, function (string $me) use ($input): array {
      $date = $this->profiles->confirmRead((int) ($input['id'] ?? 0), $me, Auth::user());
      return ['confirmed_at' => $date, 'message' => 'Lectura confirmada.'];
    });
  }

  /** @param array<string,mixed> $input */
  public function functions(array $input): never
  {
    $this->guarded($input, fn(string $me): array => ['cargos' => $this->profiles->cargoNames($me), 'funciones' => $this->profiles->functions($me)]);
  }

  /**
   * Mi calificación: el promedio de las encuestas de atención de los dos paneles, sin decir quién respondió qué.
   * @param array<string,mixed> $input
   */
  public function score(array $input): never
  {
    $this->guarded($input, fn(string $me): array => (new \SCM\Surveys\SurveyEngine($this->db, \SCM\Commercial\Quality\QualitySurvey::PANEL))->own($me, time()));
  }

  /** @param array<string,mixed> $input */
  public function budget(array $input): never
  {
    $this->guarded($input, function (string $me) use ($input): array {
      $period = CommercialBudgetReport::period($input);
      return ($this->budgets)()->build($me, $period['year'], $period['month'], $this->profiles->cargoScope($me)['own']) + $period;
    });
  }

  /**
   * «Ver detalles» de una actividad de Mis ejecuciones y presupuestos: sus registros y desgloses, siempre del
   * funcionario de la sesión.
   * @param array<string,mixed> $input
   */
  public function budgetDetail(array $input): never
  {
    $this->guarded($input, function (string $me) use ($input): array {
      $period = CommercialBudgetReport::period($input);
      return ($this->budgets)()->detail(CommercialBudgetReport::detailType($input), (string) ($input['tipo_valor'] ?? ''), $me, $period['year'], $period['month']);
    });
  }
}
