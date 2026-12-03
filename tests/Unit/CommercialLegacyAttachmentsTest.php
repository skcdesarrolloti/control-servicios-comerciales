<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\Calls\PublicTaskData;
use SCM\Commercial\LegacyAttachmentIds;
use SCM\Core\Database;
use SCM\Views\CommercialTicketModalView;
use Tests\Fixtures\CommercialCallsDatabase;

/**
 * Historial de tareas contestadas desde el panel viejo: sus imágenes son ID de adjunto de WordPress y sus documentos,
 * URL de wp-content/uploads. Se deben ver en el popup y en la vista pública. Y la fecha para retomar de una postergada.
 */
final class CommercialLegacyAttachmentsTest extends TestCase
{
  private Database $db;
  private array $previousSession;

  protected function setUp(): void
  {
    $this->previousSession = $_SESSION ?? [];
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialCallsDatabase.php';
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->db = CommercialCallsDatabase::create();
    $this->db->pdo()->exec('CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, guid TEXT)');
    $this->db->insert('wp_posts', ['ID' => 152964, 'post_type' => 'attachment', 'guid' => 'https://sucasainmobiliaria.com.co/wp-content/uploads/jet-form-builder/abc/2026/11/Screenshot_452.png']);
    $this->db->insert('wp_posts', ['ID' => 23766, 'post_type' => 'attachment', 'guid' => 'https://sucasainmobiliaria.com.co/wp-content/uploads/2024/03/foto-1.jpg']);
    $this->db->insert('wp_posts', ['ID' => 23767, 'post_type' => 'attachment', 'guid' => 'https://sucasainmobiliaria.com.co/wp-content/uploads/2024/03/foto-2.jpg']);
    $this->db->insert('wp_posts', ['ID' => 500, 'post_type' => 'page', 'guid' => 'https://sucasainmobiliaria.com.co/?page_id=500']);
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 101, 'scm_employee_id' => '101', 'scm_user_cargo' => '13', 'scm_user' => 'Consultora Uno'];
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
  }

  public function testWordPressAttachmentIdsBecomeTheirUrls(): void
  {
    self::assertSame([152964], LegacyAttachmentIds::ids('152964'));
    self::assertSame([23766, 23767], LegacyAttachmentIds::ids('23766,23767'));
    self::assertSame([23766], LegacyAttachmentIds::ids(serialize(['23766'])));
    self::assertNull(LegacyAttachmentIds::ids('https://panel.test/public/file.php?n=a.jpg&s=b'), 'Una URL queda igual.');
    self::assertNull(LegacyAttachmentIds::ids(''));

    $rows = LegacyAttachmentIds::resolve($this->db, [
      ['image' => '152964'],
      ['image' => '23766,23767,999'],
      ['image' => 'https://otra.test/x.jpg'],
      ['image' => '500'],
    ], 'image');
    self::assertSame(['https://sucasainmobiliaria.com.co/wp-content/uploads/jet-form-builder/abc/2026/11/Screenshot_452.png'], unserialize($rows[0]['image']));
    self::assertSame(['https://sucasainmobiliaria.com.co/wp-content/uploads/2024/03/foto-1.jpg', 'https://sucasainmobiliaria.com.co/wp-content/uploads/2024/03/foto-2.jpg'], unserialize($rows[1]['image']), 'Un ID que ya no existe se descarta.');
    self::assertSame('https://otra.test/x.jpg', $rows[2]['image']);
    self::assertSame('', $rows[3]['image'], 'Solo adjuntos, no otras entradas de WordPress.');
  }

  public function testTheTimelineShowsOldPanelImagesAndDocumentsWithTheirRealUrls(): void
  {
    $documents = serialize([['nombre_archivo' => 'DATOS PARA INGRESAR INFORMACION', 'archivo' => 'https://sucasainmobiliaria.com.co/wp-content/uploads/jet-form-builder/abc/2026/11/REQUISITOS.jpeg']]);
    $timeline = LegacyAttachmentIds::resolve($this->db, [
      ['_ID' => 1, 'type' => 'respuesta', 'nombre' => 'Roberto', 'message' => 'Se contacta al propietario', 'image' => '152964', 'documents' => $documents, 'fecha' => 1796000000],
    ], 'image');
    $html = CommercialTicketModalView::render(['ticket' => ['_ID' => 900, 'estado_comercial' => 'Mostrando'], 'timeline' => $timeline], CommercialCallsDatabase::policy($this->db), []);
    self::assertStringContainsString('<img src="https://sucasainmobiliaria.com.co/wp-content/uploads/jet-form-builder/abc/2026/11/Screenshot_452.png"', $html);
    self::assertStringContainsString('href="https://sucasainmobiliaria.com.co/wp-content/uploads/jet-form-builder/abc/2026/11/REQUISITOS.jpeg"', $html, 'El documento abre su URL real.');
    self::assertStringNotContainsString('legacy-file.php', $html, 'Nunca una página que este panel no tiene.');
  }

  public function testTheTaskShowsItsOwnAttachments(): void
  {
    $ticket = LegacyAttachmentIds::resolve($this->db, [['_ID' => 900, 'estado_comercial' => 'Nuevo', 'imagenes' => '23766', 'registro_fotografico' => 'https://drive.google.com/drive/folders/abc']], 'imagenes')[0];
    $html = CommercialTicketModalView::render(['ticket' => $ticket, 'timeline' => []], CommercialCallsDatabase::policy($this->db), []);
    self::assertStringContainsString('data-commercial-task-attachments', $html);
    self::assertStringContainsString('<img src="https://sucasainmobiliaria.com.co/wp-content/uploads/2024/03/foto-1.jpg"', $html);
    self::assertStringContainsString('href="https://drive.google.com/drive/folders/abc"', $html);
    $plain = CommercialTicketModalView::render(['ticket' => ['_ID' => 900, 'estado_comercial' => 'Nuevo'], 'timeline' => []], CommercialCallsDatabase::policy($this->db), []);
    self::assertStringNotContainsString('data-commercial-task-attachments', $plain, 'Sin adjuntos, nada.');
  }

  public function testThePublicViewAlsoShowsOldPanelImages(): void
  {
    $this->db->insert('wp_jet_cct_historial_del_ticket', ['id_ticket' => '900', 'nombre' => 'Roberto', 'respuesta' => 'Le comparto la foto', 'imagen' => '23766,23767', 'cct_status' => 'publish']);
    $history = PublicTaskData::history($this->db, ['_ID' => 900, 'id_ticket' => '900']);
    self::assertSame(['https://sucasainmobiliaria.com.co/wp-content/uploads/2024/03/foto-1.jpg', 'https://sucasainmobiliaria.com.co/wp-content/uploads/2024/03/foto-2.jpg'], $history[0]['images']);
  }

  public function testAPostponedTaskShowsItsResumeDateAndCanGetOneWithoutPostponingAgain(): void
  {
    $policy = CommercialCallsDatabase::policy($this->db);
    $without = CommercialTicketModalView::render(['ticket' => ['_ID' => 900, 'estado' => 'En proceso', 'estado_comercial' => 'Postergado'], 'timeline' => []], $policy, []);
    self::assertStringContainsString('Sin fecha para retomar', $without);
    self::assertMatchesRegularExpression('/data-commercial-open-workflow="resume_date">.*?Poner fecha<\/button>/s', $without);
    self::assertMatchesRegularExpression('/data-commercial-workflow-form="resume_date".*?name="fecha_retomar" required min="\d{4}-\d{2}-\d{2}" value=""/s', $without);

    $at = (new \DateTimeImmutable('+10 days 08:00', new \DateTimeZone('America/Bogota')));
    $with = CommercialTicketModalView::render(['ticket' => ['_ID' => 900, 'estado' => 'En proceso', 'estado_comercial' => 'Postergado', 'fecha_retomar' => (string) $at->getTimestamp()], 'timeline' => []], $policy, []);
    self::assertStringContainsString('Postergada hasta el <strong class="text-[#061D49]">' . \SCM\Http\Controller\CommercialApiController::longDate($at), $with);
    self::assertStringContainsString('Cambiar fecha</button>', $with);
    self::assertStringContainsString('value="' . $at->format('Y-m-d') . '"', $with);

    $open = CommercialTicketModalView::render(['ticket' => ['_ID' => 900, 'estado_comercial' => 'Mostrando'], 'timeline' => []], $policy, []);
    self::assertStringNotContainsString('data-commercial-workflow-form="resume_date"', $open, 'Solo en las postergadas.');

    $routes = new \ReflectionMethod(\SCM\Http\Api\CommercialActionRouter::class, 'controllerMethod');
    self::assertSame('resumeDateSet', $routes->invoke(null, 'commercial_ticket_resume_date'));
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/CommercialApiController.php');
    preg_match('/function resumeDateSet\(.*?\n  \}/s', $source, $method);
    self::assertStringContainsString("authorize('postergar'", $method[0], 'El servidor valida el permiso.');
    self::assertStringContainsString('authorizeTicketScope', $method[0]);
    self::assertStringContainsString('isPostponed', $method[0]);
    self::assertStringNotContainsString('clientNotice', $method[0], 'No avisa al cliente.');
    self::assertStringContainsString('saveNote', $method[0], 'Deja una nota interna.');
  }
}
