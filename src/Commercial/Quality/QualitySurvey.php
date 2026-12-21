<?php

declare(strict_types=1);

namespace SCM\Commercial\Quality;

use SCM\Commercial\Calls\CommercialCallsNotifier;
use SCM\Commercial\Closures\ClosureCatalog;
use SCM\Commercial\CommercialStatusCatalog;
use SCM\Core\Database;
use SCM\Surveys\SurveyEngine;

/**
 * La encuesta de atención en las tareas de arriendo: se pregunta al cliente cuando la tarea se posterga o se cierra (también
 * al desistir) y su versión se compara con lo que registró el consultor/a, que queda congelado al capturarla. El envío, la
 * respuesta, la revisión y las notas son del motor compartido con el panel inmobiliario (SCM\Surveys). La envía el cron
 * (bin/follow-up-worker.php) en horario laboral.
 *
 * Adaptado de Calidad.php (paquete de ingeniería del 21 de diciembre de 2026).
 */
final class QualitySurvey
{
  public const PANEL = 'comercial';

  /** Resultado del cierre => lo que se compara. Un rechazo de la aseguradora o no lograr contacto no dicen qué decidió el cliente. */
  private const RESULT_MAP = ['R01' => 'skc', 'R02' => 'directo', 'R03' => 'otra', 'R04' => 'externo', 'R05' => 'desiste'];

  private SurveyEngine $engine;

  public function __construct(private Database $db)
  {
    $this->engine = new SurveyEngine($db, self::PANEL);
  }

  /** Familia del motivo, para compararla con la respuesta del cliente. */
  public static function family(string $code): string
  {
    $category = ClosureCatalog::REASONS[$code][0] ?? '';
    if ($code === 'M13') return 'inventario';
    return match ($category) {
      'inventario', 'precio', 'requisitos', 'personal' => $category,
      'atencion' => 'servicio',
      'inmueble' => 'propietario',
      default => $code === ClosureCatalog::OTHER ? 'otro' : 'desconocido',
    };
  }

  /**
   * Deja lista la encuesta de un cierre o una postergación que ya se guardó. No se encuesta por tareas repetidas o que siguen
   * en otra, ni a quien pidió que no lo contacten; el consultor/a no elige a quién.
   * @param array<string,mixed> $task La tarea como estaba antes.
   * @param array<string,mixed> $closure Fila de TaskClosures.
   */
  public function capture(array $task, array $closure, int $now): bool
  {
    if (!ClosureCatalog::applies($task) || (int) ($closure['no_contactar'] ?? 0) === 1 || in_array($closure['resultado'] ?? '', ClosureCatalog::LINKED, true)) {
      return false;
    }
    $pause = $closure['accion'] === 'postergacion';
    $id = (int) $task['_ID'];
    return $this->engine->capture($pause ? 'postergacion' : 'cierre', [
      'ref' => $id, 'numero' => (string) $id, 'audiencia' => 'cliente', 'empleado' => trim((string) ($task['id_empleado'] ?? '')),
      'correo' => (string) ($task['correo_solicitante'] ?? ''), 'celular' => CommercialCallsNotifier::clientPhone($task),
    ], [
      'resultado' => $pause ? 'pausa' : (self::RESULT_MAP[(string) $closure['resultado']] ?? 'desconocido'),
      'motivo' => $pause ? 'desconocido' : self::family((string) ($closure['motivo_codigo'] ?? '')),
      'pausa' => $pause ? (string) ($closure['pausa_acordada'] ?? 'desconocido') : '',
      'texto' => trim(($pause ? 'Postergada' : (ClosureCatalog::RESULTS[(string) $closure['resultado']][0] ?? '')) . ((string) ($closure['motivo'] ?? '') !== '' ? ' · ' . $closure['motivo'] : '')),
      'alertas' => $this->lateAlerts($id),
    ], $now);
  }

  /** Envía las que están listas; si la tarea se reabrió o volvió de la pausa, no se envía. */
  public function dispatch(CommercialCallsNotifier $notifier, int $now): int
  {
    return $this->engine->dispatch(function (array $survey, string $reference) use ($notifier): bool {
      $task = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [(int) $survey['id_registro']]);
      return $task !== null && self::stillApplies($task, (string) $survey['momento']) && $notifier->surveyInvitation((int) $survey['id_registro'], $task, $reference, (int) $survey['id']);
    }, $now);
  }

  /** @param array<string,mixed> $task */
  private static function stillApplies(array $task, string $moment): bool
  {
    $commercial = (string) ($task['estado_comercial'] ?? '');
    $general = (string) ($task['estado'] ?? '');
    return $moment === 'postergacion' ? CommercialStatusCatalog::isPostponed($commercial, $general) : CommercialStatusCatalog::isClosed($commercial, $general);
  }

  private function lateAlerts(int $task): int
  {
    try {
      return (int) $this->db->getVar('SELECT COUNT(*) FROM `' . $this->db->table('scm_followup_incidents') . "` WHERE `id_tarea` = ? AND `nivel` >= 2 AND `estado` <> 'falsa_alarma'", [$task]);
    } catch (\Throwable) {
      // Si las alertas nunca han corrido, su tabla no existe.
      return 0;
    }
  }
}
