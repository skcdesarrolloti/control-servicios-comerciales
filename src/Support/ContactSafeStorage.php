<?php

declare(strict_types=1);

namespace SCM\Support;

use SCM\Commercial\Contact\ContactRestrictions;
use SharedNotifications\Contracts\StorageAdapterInterface;

/**
 * Cola compartida que no deja salir nada, ni un aviso de servicio, a un celular o correo marcado como equivocado o de alguien
 * que falleció: el mensaje se guarda ya cancelado, con el motivo, para que se vea que no salió. Lo demás pasa igual.
 */
final class ContactSafeStorage implements StorageAdapterInterface
{
  public function __construct(private StorageAdapterInterface $inner, private ContactRestrictions $restrictions)
  {
  }

  public function insert(string $table, array $data): int
  {
    try {
      $reason = $this->restrictions->unreachable((string) ($data['destination'] ?? ''), (string) ($data['channel'] ?? ''));
      if ($reason !== '') $data = ['status' => 'cancelled', 'last_error' => $reason . '.'] + $data;
    } catch (\Throwable $exception) {
      // Un aviso de servicio no se pierde porque falle esta consulta.
      error_log('[bajas] cola: ' . $exception->getMessage());
    }
    return $this->inner->insert($table, $data);
  }

  public function ensureSchema(string $queueTable, string $attemptsTable): void
  {
    $this->inner->ensureSchema($queueTable, $attemptsTable);
    // Aquí, junto con las de la cola, y no al encolar: en MySQL crear una tabla cierra la transacción de quien está guardando.
    try {
      $this->restrictions->prepare();
    } catch (\Throwable $exception) {
      error_log('[bajas] cola: ' . $exception->getMessage());
    }
  }

  public function fetchPending(string $table, int $limit, ?string $projectCode = null): array
  {
    return $this->inner->fetchPending($table, $limit, $projectCode);
  }

  public function fetchPendingFair(string $table, int $limit, ?string $projectCode = null, int $perProjectLimit = 5): array
  {
    return $this->inner->fetchPendingFair($table, $limit, $projectCode, $perProjectLimit);
  }

  public function claim(string $table, int $id, int $attempts, string $workerId, string $now): bool
  {
    return $this->inner->claim($table, $id, $attempts, $workerId, $now);
  }

  public function releaseStaleProcessing(string $table, string $now, int $staleMinutes = 15): int
  {
    return $this->inner->releaseStaleProcessing($table, $now, $staleMinutes);
  }

  public function cancelByDedupeKey(string $table, string $dedupeKey, string $now, string $reason): int
  {
    return $this->inner->cancelByDedupeKey($table, $dedupeKey, $now, $reason);
  }

  public function updateById(string $table, int $id, array $data): void
  {
    $this->inner->updateById($table, $id, $data);
  }
}
