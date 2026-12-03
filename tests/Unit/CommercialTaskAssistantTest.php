<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialTaskAssistant;
use SCM\Commercial\MiniMaxChat;

final class CommercialTaskAssistantTest extends TestCase
{
  public function testTemplatePlaceholdersAreNotSentNorShown(): void
  {
    self::assertSame('La cliente Katoen Natie busca oficinas.', CommercialTaskAssistant::stripNoise('La cliente Katoen Natie-${solicitante} busca oficinas.'));
    self::assertSame('Hola, Suad.', CommercialTaskAssistant::stripNoise('Hola, {{1}} Suad.'));
  }

  public function testWordsFromOtherAlphabetsAreRemoved(): void
  {
    self::assertSame('Hola, Suad. hemos remitido las propuestas P8 y P9.', CommercialTaskAssistant::stripNoise('Hola, Suad. 가치 hemos remitido las propuestas P8 y P9.'));
    self::assertSame('Ubicación, área y precio.', CommercialTaskAssistant::stripNoise('Ubicación, área 价值 y precio.'));
  }

  public function testStageFollowsTheOperationalRecordsOfTheTask(): void
  {
    self::assertSame('Sin cotización', CommercialTaskAssistant::operationalContext([])['etapa']);

    $quote = ['_ID' => 12, 'tipo' => 'Arriendo', 'inmuebles' => serialize(['84016', '152715']), 'destinatario' => 'Ana Pérez', 'cct_created' => '2026-11-20 10:00:00'];
    $quoted = CommercialTaskAssistant::operationalContext(['cotizaciones' => [$quote]]);
    self::assertSame('Cotización enviada', $quoted['etapa']);
    self::assertSame(['84016', '152715'], $quoted['cotizaciones'][0]['inmuebles']);
    self::assertSame('20/11/2026', $quoted['cotizaciones'][0]['fecha']);

    $study = ['_ID' => 7, 'aseguradora' => 'El Libertador', 'estado' => 'En estudio', 'faltante' => 'Certificado laboral'];
    $studying = CommercialTaskAssistant::operationalContext(['cotizaciones' => [$quote], 'estudios' => [$study]]);
    self::assertSame('Estudio de aseguradora en curso', $studying['etapa']);
    self::assertSame('Certificado laboral', $studying['estudios_aseguradora'][0]['faltante']);

    $approved = ['estado' => 'Aprobado'] + $study;
    self::assertSame('Estudio aprobado', CommercialTaskAssistant::operationalContext(['estudios' => [$approved]])['etapa']);
    self::assertSame('Estudio de aseguradora en curso', CommercialTaskAssistant::operationalContext(['estudios' => [['estado_contrato' => 'Desistido'] + $approved]])['etapa']);

    $mandate = ['_ID' => 3, 'estado' => 'Enviado', 'rev_firma_pendiente' => 1, 'rev_pendientes' => 2];
    $withMandate = CommercialTaskAssistant::operationalContext(['estudios' => [$approved], 'mandatos' => [$mandate]]);
    self::assertSame('Contrato de mandato', $withMandate['etapa']);
    self::assertSame('sí', $withMandate['contratos_mandato'][0]['firma_pendiente']);
    self::assertSame('2', $withMandate['contratos_mandato'][0]['observaciones_pendientes']);

    $closing = CommercialTaskAssistant::operationalContext(['mandatos' => [$mandate], 'hoja_cierre' => ['id' => 9, 'estado' => 'En revisión']]);
    self::assertSame('Hoja de cierre (En revisión)', $closing['etapa']);
  }

  public function testWhatTheRoleCannotSeeIsFlaggedNotGuessed(): void
  {
    $context = CommercialTaskAssistant::operationalContext(['ocultos' => ['contratos de mandato']]);
    self::assertSame(['contratos de mandato'], $context['sin_acceso']);
    self::assertArrayNotHasKey('contratos_mandato', $context);
  }

  /** @return array{ticket:array<string,mixed>,timeline:list<array<string,mixed>>} */
  private function longTask(int $entries = 100): array
  {
    $timeline = [];
    for ($i = $entries; $i >= 1; $i--) {
      $timeline[] = ['type' => 'seguimiento', 'nombre' => 'Ana', 'actor_id' => '55', 'actor_email' => 'ana@x.co', '_timestamp' => 1764000000 + $i * 3600, 'message' => "Entrada {$i} " . str_repeat('texto largo ', 400)];
    }
    return [
      'ticket' => ['_ID' => 9, 'id_ticket' => 'T-9', 'solicitante' => 'Laura', 'descripcion' => 'Busca apartamento en Manga', 'cct_author_id' => '12', 'token_publico' => 'abc', 'id_empleado' => '55', 'scm_sla_label' => 'A tiempo', 'scm_sla_percent' => 40, '_scm_inmueble_url' => 'https://x', 'estado_comercial' => 'Mostrando'],
      'timeline' => $timeline,
    ];
  }

  public function testContextSentToTheAiIsBounded(): void
  {
    $context = CommercialTaskAssistant::using(static fn(): string => '')->buildContext($this->longTask());
    $json = (string) json_encode($context, JSON_UNESCAPED_UNICODE);

    self::assertLessThan(30000, mb_strlen($json), 'Un historial largo no puede mandar cientos de miles de caracteres.');
    self::assertLessThanOrEqual(CommercialTaskAssistant::MAX_TIMELINE, count($context['actividad']));
    self::assertStringStartsWith('Entrada 100 ', $context['actividad'][0]['mensaje'], 'Va lo más reciente.');
    self::assertLessThanOrEqual(CommercialTaskAssistant::TIMELINE_MESSAGE_CHARS, mb_strlen($context['actividad'][0]['mensaje']));
    self::assertSame(100, $context['conteo_actividad']['total']);
    self::assertSame(count($context['actividad']), $context['conteo_actividad']['enviadas']);
    self::assertArrayNotHasKey('correo_autor', $context['actividad'][0]);

    self::assertSame(['id_ticket' => 'T-9', 'solicitante' => 'Laura', 'descripcion' => 'Busca apartamento en Manga', 'scm_sla_label' => 'A tiempo', 'estado_comercial' => 'Mostrando'], $context['tarea'], 'Sin campos técnicos.');
  }

  public function testAnalysisReadsJsonWrappedInThinkingAndFences(): void
  {
    $answer = "<think>El cliente {quiere} algo…</think>\n```json\n{\"resumen\":\"Cliente activo.\",\"riesgos\":[\"Sin respuesta\"],\"proximos_pasos\":\"- Llamar\\n- Enviar cotización\"}\n```";
    $analysis = CommercialTaskAssistant::using(static fn(): string => $answer)->analyze($this->longTask(3));

    self::assertSame('Cliente activo.', $analysis['resumen']);
    self::assertSame(['Sin respuesta'], $analysis['riesgos']);
    self::assertSame(['Llamar', 'Enviar cotización'], $analysis['proximos_pasos']);
  }

  public function testTruncatedAnswerKeepsWhatArrivedComplete(): void
  {
    $cut = '{"resumen":"Cliente busca arriendo.","estado_actual":"Cotización enviada","riesgos":["Precio alto","Poca resp';
    $analysis = CommercialTaskAssistant::using(static fn(): string => $cut)->analyze($this->longTask(2));

    self::assertSame('Cliente busca arriendo.', $analysis['resumen']);
    self::assertSame('Cotización enviada', $analysis['estado_actual']);
    self::assertSame(['Precio alto'], $analysis['riesgos']);
  }

  public function testBrokenAnswerIsAskedAgainOnceAndThenFailsClearly(): void
  {
    $calls = 0;
    $analysis = CommercialTaskAssistant::using(static function () use (&$calls): string {
      return ++$calls === 1 ? '{"resumen":' : '{"resumen":"Segundo intento."}';
    })->analyze($this->longTask(1));
    self::assertSame(2, $calls);
    self::assertSame('Segundo intento.', $analysis['resumen']);

    $calls = 0;
    try {
      CommercialTaskAssistant::using(static function () use (&$calls): string { $calls++; return '{"otra":'; })->analyze($this->longTask(1));
      self::fail('Una respuesta sin nada útil no se guarda.');
    } catch (\RuntimeException $exception) {
      self::assertSame(2, $calls);
      self::assertStringContainsString('no se guardó ningún análisis', $exception->getMessage());
    }
  }

  public function testPlainTextAnswerBecomesTheSummary(): void
  {
    $text = 'La tarea sigue abierta y el cliente espera la cotización del apartamento en Manga.';
    self::assertSame(['resumen' => $text], CommercialTaskAssistant::parseAnswer('<think>pienso</think>' . $text));
    self::assertNull(CommercialTaskAssistant::parseAnswer('<think>solo razonamiento sin cerrar'));
  }

  public function testJsonDecodingIsRobust(): void
  {
    self::assertSame(['a' => 1], MiniMaxChat::decodeJson('Aquí está: {"a":1} listo.'));
    self::assertSame(['a' => ['x', 'y']], MiniMaxChat::decodeJson('{"a":["x","y"],"b":"sin cerr'));
    self::assertSame(['a' => 'con } llave'], MiniMaxChat::decodeJson('<think>{no}</think>{"a":"con } llave"}'));
    self::assertNull(MiniMaxChat::decodeJson('sin json'));
  }

  public function testProviderErrorsAreExplainedInSpanish(): void
  {
    self::assertStringContainsString('demasiadas solicitudes', MiniMaxChat::httpMessage(429));
    self::assertStringContainsString('clave de acceso', MiniMaxChat::httpMessage(401));
    self::assertStringContainsString('tardó demasiado', MiniMaxChat::httpMessage(504));
    self::assertStringContainsString('no está disponible', MiniMaxChat::httpMessage(503));
    self::assertStringContainsString('(context too long)', MiniMaxChat::httpMessage(400, 'context too long'));
  }

  public function testTheTimeoutIsTheTotalBudgetWithinTheWebRequest(): void
  {
    self::assertSame(55, (new MiniMaxChat('k', 'https://x', 'm', 300))->timeout());
    self::assertSame(10, (new MiniMaxChat('k', 'https://x', 'm', 1))->timeout());
  }
}
