<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\TimelineDuplicates;

/** Cerrar, Postergar, Activar y los seguimientos de antes quedaron en dos tablas: la cronología muestra una entrada. */
final class TimelineDuplicatesTest extends TestCase
{
  public function testStatusNoticesKeepTheClientReplyAndFollowUpsKeepTheFollowUp(): void
  {
    $timeline = [
      ['_ID' => 1, 'type' => 'respuesta', 'message' => 'Tarea cerrada: se cierra tarea por falta de respuesta del cliente', '_timestamp' => 1000, 'image' => 'https://x.test/a.jpg', 'documents' => ''],
      ['_ID' => 2, 'type' => 'seguimiento', 'message' => 'Tarea cerrada: se cierra tarea por falta de respuesta del cliente', '_timestamp' => 1000, 'image' => 'https://x.test/a.jpg', 'documents' => ''],
      ['_ID' => 3, 'type' => 'respuesta', 'message' => '<p>Llamé al propietario</p>', '_timestamp' => 900, 'image' => '', 'documents' => 'a:1:{i:0;a:1:{s:7:"archivo";s:16:"https://x.test/d";}}'],
      ['_ID' => 4, 'type' => 'seguimiento', 'message' => 'Llamé al  propietario', '_timestamp' => 901, 'image' => '', 'documents' => ''],
      ['_ID' => 5, 'type' => 'respuesta', 'message' => 'Llamé al propietario', '_timestamp' => 500, 'image' => '', 'documents' => ''],
      ['_ID' => 6, 'type' => 'nota', 'message' => 'Tarea cerrada: se cierra tarea por falta de respuesta del cliente', '_timestamp' => 1000],
    ];
    $result = TimelineDuplicates::collapse($timeline);
    self::assertSame([1, 4, 5, 6], array_column($result, '_ID'), 'Cierre: queda la respuesta; seguimiento: queda el seguimiento; lo de otro momento y las notas no se tocan.');
    self::assertSame($timeline[2]['documents'], $result[1]['documents'], 'El seguimiento toma los documentos de su copia.');
    self::assertTrue(TimelineDuplicates::isStatusNotice('Ticket postergado: vuelve en enero'));
    self::assertTrue(TimelineDuplicates::isStatusNotice('Tarea activada: el cliente respondió'));
    self::assertFalse(TimelineDuplicates::isStatusNotice('La tarea cerrada ayer'));
  }

  public function testTheClientNeverSeesTheCopyOfAnInternalFollowUp(): void
  {
    $history = [
      ['respuesta' => 'Llamé al propietario', 'fecha' => '900'],
      ['respuesta' => 'Tarea postergada: vuelve en enero', 'fecha' => '1000'],
      ['respuesta' => 'Le envío las fotos', 'fecha' => '1100'],
    ];
    $followUps = [
      ['observacion' => 'Llamé al propietario', 'fecha' => '902'],
      ['observacion' => 'Tarea postergada: vuelve en enero', 'fecha' => '1000'],
    ];
    self::assertSame(['Tarea postergada: vuelve en enero', 'Le envío las fotos'], array_column(TimelineDuplicates::withoutFollowUpCopies($history, $followUps), 'respuesta'));
  }

  public function testFollowUpEvidenceHoldsImagesAndDocuments(): void
  {
    self::assertSame(['image' => 'https://x.test/a.jpg', 'documents' => ''], TimelineDuplicates::splitEvidence('https://x.test/a.jpg'));
    $split = TimelineDuplicates::splitEvidence(serialize(['https://x.test/a.jpg', 'https://x.test/b.jpg', ['archivo' => 'https://x.test/c.pdf', 'nombre_archivo' => 'Contrato']]));
    self::assertSame(['https://x.test/a.jpg', 'https://x.test/b.jpg'], unserialize($split['image']));
    self::assertSame([['archivo' => 'https://x.test/c.pdf', 'nombre_archivo' => 'Contrato']], unserialize($split['documents']));
  }

  public function testTheInternalFollowUpIsNoLongerSavedAsAClientReply(): void
  {
    $parameter = (new \ReflectionMethod(\SCM\Modules\ServiciosInmobiliarios\SeguimientoService::class, 'save'))->getParameters()[12];
    self::assertSame('clientHistory', $parameter->getName());
    self::assertTrue($parameter->getDefaultValue(), 'El flujo heredado sigue igual.');
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/CommercialApiController.php');
    self::assertSame(1, preg_match('/function followUp\(.*?workflow->save\([^;]*?uploadedDocuments\(\),\s*\'\',\s*\'\',\s*\'\',\s*false\s*\)/s', $source), 'Seguimiento: sin copia en el historial del cliente.');
    $workflow = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Modules/ServiciosInmobiliarios/Concerns/WorkflowCommandsConcern.php');
    self::assertStringContainsString('$histSaved = $clientHistory && $this->insertHistorial(', $workflow);
  }
}
