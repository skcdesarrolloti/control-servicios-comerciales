<?php

declare(strict_types=1);

namespace SCM\Commercial\Mandates;

/**
 * ANEXO 3 del contrato de mandato: «Declaración sobre la titularidad del inmueble, legitimación, autorización,
 * garantías e indemnidad». Se agrega solo cuando algún propietario del mandato no es «Propietario pleno»
 * (MandateFields::QUALITIES); si todos lo son, el bloque queda vacío y el contrato no lo muestra.
 *
 * En las plantillas de eSignatures va como el campo {{anexo_titularidad}} (Markdown, como {{tabla_propietarios}}),
 * en su propia línea, antes de la casilla final de aceptación.
 */
final class MandateTitleAnnex
{
  public const KEY = 'anexo_titularidad';
  public const FULL_OWNER = 'Propietario pleno';

  /**
   * Propietarios del mandato que no son propietarios plenos.
   * @param array<string,mixed> $post
   * @return list<array{nombre:string,documento:string,calidad:string}>
   */
  public static function owners(array $post): array
  {
    $count = max(1, min(6, (int) ($post['cantidad_propietarios'] ?? 1)));
    $owners = [];
    for ($i = 1; $i <= $count; $i++) {
      $quality = MandateFields::quality(trim((string) ($post['calidad_' . $i] ?? '')));
      $name = trim((string) ($post['nombre_' . $i] ?? ''));
      // Sin calidad elegida (mandatos anteriores) se toma como propietario pleno.
      if ($quality === '' || $quality === self::FULL_OWNER) {
        continue;
      }
      $owners[] = [
        'nombre' => $name,
        'documento' => MandateDocument::document((string) ($post['tipo_documento_' . $i] ?? ''), trim((string) ($post['documento_' . $i] ?? ''))),
        'calidad' => $quality,
      ];
    }
    return $owners;
  }

  /** @param array<string,mixed> $post */
  public static function applies(array $post): bool
  {
    return self::owners($post) !== [];
  }

  /** Markdown del anexo, o '' si todos los propietarios son plenos. @param array<string,mixed> $post */
  public static function markdown(array $post): string
  {
    $owners = self::owners($post);
    if ($owners === []) {
      return '';
    }
    $cell = static fn(string $text): string => $text === '' ? MandateSignature::NOT_APPLICABLE : str_replace(['|', "\n", "\r"], ['/', ' ', ' '], $text);
    $md = [
      '# **ANEXO 3**',
      '**DECLARACIÓN SOBRE LA TITULARIDAD DEL INMUEBLE, LEGITIMACIÓN, AUTORIZACIÓN, GARANTÍAS E INDEMNIDAD.**',
      '',
      '| Mandante | Documento | Calidad |',
      '| --- | --- | --- |',
    ];
    foreach ($owners as $owner) {
      $md[] = '| ' . $cell($owner['nombre']) . ' | ' . $cell($owner['documento']) . ' | ' . $cell($owner['calidad']) . ' |';
    }
    $md[] = '';
    foreach (self::PARAGRAPHS as $paragraph) {
      $md[] = $paragraph;
      $md[] = '';
    }
    return rtrim(implode("\n", $md));
  }

  /** Texto del anexo (entregado por el área jurídica). */
  private const PARAGRAPHS = [
    'EL MANDANTE, declara, reconoce y acepta expresamente que, respecto del inmueble objeto del presente contrato de mandato, identificado en el ANEXO 1 anteriormente descrito, no ostenta actualmente la titularidad formal del derecho real de dominio que aparece inscrito en el respectivo folio de matrícula inmobiliaria, el cual figura a nombre del referenciado en el mismo anexo. No obstante, manifiesta que cuenta con la legitimación, facultades, autorizaciones y/o derechos contractuales suficientes para entregar el inmueble en administración al ADMINISTRADOR y/o MANDATARIO facultándola para desarrollar las actividades propias del encargo, incluyendo su promoción, comercialización, celebración de contratos de arrendamiento y demás actuaciones necesarias para su explotación y administración.',
    'En virtud de lo anterior, EL MANDANTE manifiesta y garantiza, bajo su exclusiva responsabilidad, que la situación jurídica y registral anteriormente descrita no constituye impedimento alguno para la ejecución del presente mandato ni para la posterior celebración y ejecución de los contratos de arrendamiento que llegaren a suscribirse con terceros, y que dicha circunstancia se encuentra respaldada en alguna de las siguientes situaciones, según corresponda:',
    '**1. AUTORIZACIÓN DEL TITULAR DEL DERECHO REAL DE DOMINIO:** Que cuenta con autorización escrita, expresa, válida y suficiente del propietario o titular inscrito del inmueble para disponer contractualmente de su administración, ofrecerlo en arrendamiento y permitir su ocupación por terceros, autorización que se obliga a mantener vigente durante todo el tiempo que resulte necesario para la ejecución del presente mandato y de los contratos de arrendamiento derivados del mismo.',
    '**2. NEGOCIO JURÍDICO DE COMPRAVENTA PERFECCIONADO:** Que ha celebrado y perfeccionado un negocio jurídico de compraventa respecto del inmueble, encontrándose pendiente únicamente la formalización, inscripción o culminación de los trámites correspondientes para que se materialice el traslado del derecho de dominio a su favor, circunstancia que, según declara, no afecta ni limita las facultades otorgadas a LA MANDATARIA para desarrollar el objeto contractual.',
    '**3. GARANTÍA DE LEGITIMACIÓN Y DISPONIBILIDAD JURÍDICA:** Que garantiza que no existe ni existirá circunstancia, reclamación, oposición, controversia, limitación o actuación de terceros que impida, restrinja o afecte el ejercicio de las facultades conferidas a LA MANDATARIA, la administración del inmueble o la celebración y ejecución de los contratos de arrendamiento que se suscriban con terceros.',
    'En consecuencia, EL MANDANTE asume de manera expresa, irrevocable durante la vigencia de las obligaciones aquí adquiridas y bajo su exclusiva cuenta y riesgo, la responsabilidad por cualquier reclamación, requerimiento, controversia, oposición, acción judicial o extrajudicial, perturbación de la tenencia, reivindicación, discusión sobre la titularidad, falta de autorización o cualquier otra circunstancia relacionada con la titularidad del derecho real de dominio del inmueble o con la legitimación para entregarlo en administración y arrendamiento.',
    'En caso de presentarse cualquiera de las situaciones anteriormente descritas, EL MANDANTE se obliga a:',
    'a) Asumir, por su cuenta y riesgo, la defensa jurídica y extrajudicial de los intereses de LA MANDATARIA y del arrendatario, cuando los hechos tengan origen en la situación jurídica, registral o de legitimación del inmueble que ha sido declarada por EL MANDANTE.',
    'b) Comparecer oportunamente a los procedimientos, reclamaciones o actuaciones que se adelanten, directamente o mediante apoderado de su elección, asumiendo integralmente los honorarios profesionales, gastos judiciales, administrativos y demás costos que se generen con ocasión de dichas controversias.',
    'c) Mantener indemne a SOLUCIONES COMERCIALES Y CONSTRUCTIVAS S.A.S. frente a cualquier perjuicio, daño, condena, reclamación, gasto o erogación que se derive de la falsedad, inexactitud, insuficiencia o incumplimiento de las declaraciones, garantías y obligaciones contenidas en esta declaración, y reembolsar los valores que esta hubiere tenido que asumir por tales conceptos, siempre que exista relación causal con los hechos atribuibles a EL MANDANTE.',
    'd) Adelantar, a su costa, todas las gestiones jurídicas, administrativas y contractuales necesarias para subsanar cualquier situación que pueda comprometer la administración del inmueble o la continuidad de los contratos de arrendamiento celebrados por LA MANDATARIA.',
    'e) Adoptar las medidas necesarias para garantizar que cualquier controversia relacionada con la titularidad, autorización o legitimación sobre el inmueble no afecte injustificadamente la posición contractual, los derechos ni la tenencia legítima del arrendatario, ni comprometa el cumplimiento de las obligaciones asumidas por LA MANDATARIA en virtud del presente contrato.',
    'Con ocasión de lo anterior, EL MANDANTE reconoce que la celebración de la presente declaración se realiza con fundamento en las declaraciones y garantías aquí contenidas, por lo que asume plena responsabilidad.',
  ];
}
