<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Core\Settings;

/**
 * Regla «actualizar solo las fotos no renueva el plazo» (PropertyUpdateState::renews). Cambia qué inmuebles quedan
 * vencidos y no se pueden cotizar, así que nace en prueba con una persona: para los demás las fotos siguen renovando,
 * como siempre. Se activa para todos en Configuración › Inmuebles › Actualizaciones, igual que la encuesta de atención.
 */
final class PropertyPhotoTerm
{
  public const OFF = 'apagada';
  public const TRIAL = 'prueba';
  public const ACTIVE = 'activa';
  public const MODES = [self::OFF => 'Apagada', self::TRIAL => 'En prueba', self::ACTIVE => 'Activa para todos'];
  public const DEFAULT_TRIAL_EMPLOYEE = '1';
  private const SETTING = 'commercial_property_photo_term';

  private function __construct(public readonly string $mode, public readonly string $trial) {}

  public static function load(?Settings $settings): self
  {
    try {
      $saved = $settings?->get(self::SETTING, []);
    } catch (\Throwable) {
      $saved = [];
    }
    $saved = is_array($saved) ? $saved : [];
    $trial = trim((string) ($saved['prueba'] ?? ''));
    return new self(isset(self::MODES[$saved['modo'] ?? '']) ? (string) $saved['modo'] : self::TRIAL, $trial !== '' ? $trial : self::DEFAULT_TRIAL_EMPLOYEE);
  }

  /** ¿Se le aplica a lo que actualiza esta persona? */
  public function appliesTo(string $employeeId): bool
  {
    return $this->mode === self::ACTIVE || ($this->mode === self::TRIAL && trim($employeeId) === $this->trial);
  }

  /** ¿Una actualización con este motivo, hecha por esta persona, empieza el plazo de nuevo? */
  public function renews(string $reason, string $employeeId): bool
  {
    return PropertyUpdateState::renews($reason) || !$this->appliesTo($employeeId);
  }

  /** @param array<string,mixed> $input @param list<string> $employees Funcionarios activos. */
  public static function save(Settings $settings, array $input, array $employees, int $userId): void
  {
    $mode = is_scalar($input['modo'] ?? null) ? (string) $input['modo'] : '';
    if (!isset(self::MODES[$mode])) throw new \InvalidArgumentException('Elige si la regla de las fotos está apagada, en prueba o activa.');
    $trial = is_scalar($input['prueba'] ?? null) ? trim((string) $input['prueba']) : '';
    if ($mode === self::TRIAL && !in_array($trial, $employees, true)) throw new \InvalidArgumentException('Elige con qué funcionario se prueba la regla de las fotos.');
    $settings->set(self::SETTING, ['modo' => $mode, 'prueba' => $trial !== '' ? $trial : self::load($settings)->trial], $userId);
  }
}
