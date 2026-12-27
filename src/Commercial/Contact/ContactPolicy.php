<?php

declare(strict_types=1);

namespace SCM\Commercial\Contact;

use SCM\Core\Settings;

/**
 * Configuración › Promoción › Permisos de publicidad: qué prueba vale como autorización, cada cuánto se le puede escribir a una
 * persona, cuánto dura una consulta del Registro de Números Excluidos (RNE) y quién responde las solicitudes de datos.
 *
 * Los límites son internos, propuestos por gerencia, no plazos de ley. Los de ley van fijos en el código: el horario de los
 * mensajes (Ley 2300 de 2023, artículos 3 y 5: CampaignEngine) y los plazos de respuesta (Ley 1581 de 2012: DataRequests).
 */
final class ContactPolicy
{
  public const SETTING = 'commercial_contact_policy';
  /** Qué prueba quedó de que la persona aceptó. */
  public const PROOFS = [
    'escrito' => 'Un escrito firmado',
    'formulario' => 'Un formulario web donde aceptó la política de datos',
    'correo' => 'Un correo de la persona',
    'mensaje' => 'Un mensaje de WhatsApp o SMS de la persona',
    'grabacion' => 'Una llamada grabada',
    'verbal' => 'Lo dijo, pero no quedó prueba',
  ];
  public const DEFAULTS = ['pruebas' => ['escrito', 'formulario', 'correo', 'mensaje', 'grabacion'], 'campanas_mes' => 2, 'dias_entre' => 15, 'dias_pausa' => 90, 'dias_rne' => 30, 'responsable' => ''];
  /** Mínimo y máximo de cada número. */
  public const LIMITS = ['campanas_mes' => [1, 10], 'dias_entre' => [1, 90], 'dias_pausa' => [7, 365], 'dias_rne' => [1, 90]];

  /** @return array{pruebas:list<string>,campanas_mes:int,dias_entre:int,dias_pausa:int,dias_rne:int,responsable:string} */
  public static function from(Settings $settings): array
  {
    $saved = $settings->get(self::SETTING, []);
    $saved = is_array($saved) ? $saved : [];
    $out = self::DEFAULTS;
    if (is_array($saved['pruebas'] ?? null)) $out['pruebas'] = array_values(array_intersect(array_keys(self::PROOFS), $saved['pruebas']));
    foreach (self::LIMITS as $key => [$min, $max]) if (isset($saved[$key])) $out[$key] = max($min, min($max, (int) $saved[$key]));
    $out['responsable'] = trim((string) ($saved['responsable'] ?? ''));
    return $out;
  }

  /**
   * @param array<string,mixed> $input
   * @throws \InvalidArgumentException Con lo que está mal.
   */
  public static function save(Settings $settings, array $input, int $userId): string
  {
    $proofs = array_values(array_intersect(array_keys(self::PROOFS), is_array($input['pruebas'] ?? null) ? $input['pruebas'] : []));
    if ($proofs === []) throw new \InvalidArgumentException('Marca al menos una prueba que valga como autorización.');
    if (in_array('verbal', $proofs, true)) throw new \InvalidArgumentException('Sin una prueba no se puede demostrar la autorización: quita «' . self::PROOFS['verbal'] . '».');
    $clean = ['pruebas' => $proofs, 'responsable' => mb_substr(trim(is_scalar($input['responsable'] ?? null) ? (string) $input['responsable'] : ''), 0, 40)];
    foreach (self::LIMITS as $key => [$min, $max]) {
      $value = is_scalar($input[$key] ?? null) ? (string) $input[$key] : '';
      if (!ctype_digit($value) || (int) $value < $min || (int) $value > $max) throw new \InvalidArgumentException('Revisa los números: cada uno tiene su mínimo y su máximo.');
      $clean[$key] = (int) $value;
    }
    $settings->set(self::SETTING, $clean, $userId);
    return 'Permisos de publicidad guardados.';
  }
}
