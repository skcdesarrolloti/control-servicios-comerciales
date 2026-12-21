<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPropertyUnpublishService;
use SCM\Commercial\CommercialSignAccessDenied;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialDashboardView;
use Tests\Fixtures\CommercialPropertyEntryDatabase;

require_once dirname(__DIR__) . '/Fixtures/CommercialPropertyEntryDatabase.php';
require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';

/** Despublicar inmueble desde el listado, como el formulario "Despublicar inmueble" de JetFormBuilder. */
final class CommercialPropertyUnpublishTest extends TestCase
{
  private Database $db;
  private array $previous;
  /** @var list<array{to:string|list<string>,subject:string,html:string}> */
  private array $mails = [];

  protected function setUp(): void
  {
    $this->previous = $_SESSION ?? [];
    $_SESSION = ['scm_user_id'=>1,'scm_employee_id'=>'101','scm_user_cargo'=>'11','scm_user'=>'Funcionario de prueba'];
    $this->db = CommercialPropertyEntryDatabase::create();
    foreach (['evidencia_texto','evidencia_imagen'] as $column) $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_despublicaciones ADD COLUMN ' . $column . ' TEXT');
    $this->db->insert('wp_jet_post_types', ['id'=>343,'status'=>'glossary','labels'=>serialize(['name'=>'Motivos']),'args'=>serialize([]),'meta_fields'=>serialize([['value'=>'Arrendado por SuCasa','label'=>'Arrendado por SuCasa'],['value'=>'El propietario lo retiró','label'=>'El propietario lo retiró']])]);
    $this->db->insert('wp_posts', ['ID'=>900,'post_type'=>'inmuebles','post_status'=>'publish','post_title'=>'Casa publicada']);
    $this->db->insert('wp_postmeta', ['post_id'=>900,'meta_key'=>'estado','meta_value'=>'Publico']);
    $this->db->insert('wp_postmeta', ['post_id'=>900,'meta_key'=>'actualizaciones','meta_value'=>'2']);
    $this->db->insert('wp_jet_cct_inmuebles', ['codigo'=>'900','estado'=>'Publico','id_funcionario'=>'101','id_propietario'=>'10','tipo_inmueble'=>'Casa','tipo_negocio'=>'Arriendo','destinacion'=>'Vivienda']);
    $this->db->update('wp_jet_cct_funcionarios', ['correo'=>'consultor@example.test','nombre'=>'Funcionario de prueba'], ['_ID'=>1]);
  }

  protected function tearDown(): void { $_SESSION = $this->previous; }

  private function service(): CommercialPropertyUnpublishService
  {
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    return new CommercialPropertyUnpublishService($this->db, new CommercialAccessPolicy($settings, $this->db, ['11']), $settings, function ($to, string $subject, string $html): void { $this->mails[] = compact('to', 'subject', 'html'); });
  }

  private function meta(string $key): string
  {
    return (string) $this->db->getVar('SELECT meta_value FROM wp_postmeta WHERE post_id=900 AND meta_key=? ORDER BY meta_id DESC', [$key]);
  }

  public function testUnpublishesLikeTheWordpressForm(): void
  {
    $options = $this->service()->options();
    self::assertSame(['Arrendado','Desistido','Ocupado','Vendido','Vetado'], $options['estados']);
    self::assertSame('Arrendado por SuCasa', $options['motivos'][0]['value']);

    $result = $this->service()->unpublish('900', ['estado'=>'Arrendado','motivo'=>'Arrendado por SuCasa','informacion'=>'Firmó contrato el lunes.'], static fn(): array => ['url'=>'https://example.test/evidencia.jpg']);
    self::assertSame('Arrendado', $result['estado']);
    self::assertSame(['Arrendado','No','3','Arrendado por SuCasa','101'], [$this->meta('estado'), $this->meta('publicado-portales'), $this->meta('actualizaciones'), $this->meta('observacion-despublicacion'), $this->meta('actualizado_por')]);
    self::assertNotSame('', $this->meta('fecha-despublicado'));
    self::assertSame('Arrendado', $this->db->getVar("SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo='900'"));
    $record = $this->db->getRow("SELECT * FROM wp_jet_cct_despublicaciones WHERE id_inmueble='900'");
    self::assertSame(['Arrendado','Arrendado por SuCasa','Firmó contrato el lunes.','https://example.test/evidencia.jpg','101','Casa','Arriendo','Vivienda','3'], [$record['estado'],$record['observacion_despublicacion'],$record['evidencia_texto'],$record['evidencia_imagen'],$record['id_empleado_dueno'],$record['tipo_publicacion'],$record['categoria_publicacion'],$record['destinacion_publicacion'],$record['actualizaciones']]);
    self::assertSame('Despublicado', $this->db->getVar("SELECT tipo_reporte FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble='900' ORDER BY _ID DESC"));

    $to = array_map(static fn(array $mail) => $mail['to'], $this->mails);
    self::assertContains('owner@example.test', $to, 'El propietario recibe el aviso.');
    self::assertContains(['consultor@example.test'], $to, 'El consultor/a del inmueble recibe el aviso (con los marcados en copia, si hay).');
    $ownerMail = $this->mails[array_search('owner@example.test', $to, true)]['html'];
    self::assertStringContainsString('Su consultor/a asignado es', $ownerMail);
    self::assertStringContainsString('Construimos confianza, protegemos su patrimonio.', $ownerMail);

    $this->expectException(\InvalidArgumentException::class);
    $this->service()->unpublish('900', ['estado'=>'Vendido','motivo'=>'Arrendado por SuCasa']);
  }

  public function testAnswersTheOwnersUpdateRequestInTheSameNotice(): void
  {
    $this->db->pdo()->exec('DROP TABLE IF EXISTS wp_jet_cct_solicitudes_actualizacion');
    $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_solicitudes_actualizacion (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_modified TEXT, fecha_actualizacion INTEGER, mensaje TEXT, id_inmueble TEXT, estado TEXT, id_funcionario TEXT, tipo_solicitud TEXT, respuesta TEXT, id_empleado_atendio TEXT)');
    $this->db->insert('wp_jet_cct_solicitudes_actualizacion', ['mensaje'=>'Ya no está para arriendo.','id_inmueble'=>'900','estado'=>'Esperando actualizacion','id_funcionario'=>'101','tipo_solicitud'=>'actualizacion']);

    $result = $this->service()->unpublish('900', ['estado'=>'Desistido','motivo'=>'El propietario lo retiró','solicitud_respuesta'=>'Listo, <b>ya no</b> se promociona.']);
    self::assertStringContainsString('La solicitud del propietario quedó atendida.', $result['message']);
    self::assertSame(['Retirado','Listo, ya no se promociona.','101'], array_values($this->db->getRow('SELECT estado, respuesta, id_empleado_atendio FROM wp_jet_cct_solicitudes_actualizacion WHERE _ID=1')));
    $owner = array_values(array_filter($this->mails, static fn(array $mail): bool => $mail['to'] === 'owner@example.test'));
    self::assertCount(1, $owner, 'Un solo correo al propietario.');
    self::assertStringContainsString('Listo, ya no se promociona.', $owner[0]['html']);
    foreach ($this->mails as $mail) if (is_array($mail['to'])) self::assertStringNotContainsString('Respuesta a su solicitud', $mail['html']);
  }

  public function testSoldOrRentedSaysWithWhichAgencyIfKnown(): void
  {
    $this->db->pdo()->exec('ALTER TABLE wp_jet_cct_despublicaciones ADD COLUMN inmobiliaria_competencia TEXT');
    $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS wp_jet_cct_inmobiliarias (_ID INTEGER PRIMARY KEY AUTOINCREMENT, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, inmobiliaria TEXT)');
    $this->db->insert('wp_jet_cct_inmobiliarias', ['inmobiliaria'=>'Nueva Raíz']);
    $catalog = (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmobiliarias');
    $options = $this->service()->options();
    self::assertContains('Nueva Raíz', $options['inmobiliarias']);
    self::assertSame(['Arrendado','Vendido'], $options['estados_inmobiliaria']);

    $this->service()->unpublish('900', ['estado'=>'Vendido','motivo'=>'El propietario lo retiró','inmobiliaria'=>['nueva raiz']]);
    self::assertSame('Nueva Raíz', $this->db->getVar("SELECT inmobiliaria_competencia FROM wp_jet_cct_despublicaciones WHERE id_inmueble='900'"), 'Con el nombre del catálogo, sin repetirla.');
    self::assertSame($catalog, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmobiliarias'));
    self::assertStringContainsString('Inmobiliaria: Nueva Raíz.', (string) $this->db->getVar("SELECT observacion FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble='900' ORDER BY _ID DESC"));
    $staff = array_values(array_filter($this->mails, static fn(array $mail): bool => is_array($mail['to'])));
    self::assertStringContainsString('Inmobiliaria: <b>Nueva Raíz</b>', $staff[0]['html'], 'Va en el aviso interno.');
    $owner = array_values(array_filter($this->mails, static fn(array $mail): bool => $mail['to'] === 'owner@example.test'));
    self::assertStringNotContainsString('Nueva Raíz', $owner[0]['html'], 'No en el del propietario.');

    // Opcional, y solo si se arrendó o se vendió: en Desistido no se guarda.
    $this->db->update('wp_jet_cct_inmuebles', ['estado'=>'Publico'], ['codigo'=>'900']);
    $this->service()->unpublish('900', ['estado'=>'Desistido','motivo'=>'El propietario lo retiró','inmobiliaria'=>'Casa Llave']);
    self::assertSame('', $this->db->getVar("SELECT inmobiliaria_competencia FROM wp_jet_cct_despublicaciones WHERE estado='Desistido'"));
    self::assertSame($catalog, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inmobiliarias'), 'No se agrega al catálogo.');
    $this->db->update('wp_jet_cct_inmuebles', ['estado'=>'Publico'], ['codigo'=>'900']);
    $this->service()->unpublish('900', ['estado'=>'Arrendado','motivo'=>'Arrendado por SuCasa']);
    self::assertSame('', $this->db->getVar("SELECT inmobiliaria_competencia FROM wp_jet_cct_despublicaciones WHERE estado='Arrendado'"), 'Sin decirla también se despublica.');
  }

  public function testRejectsInvalidDataAndDraftProperties(): void
  {
    foreach ([['estado'=>'Publico','motivo'=>'Arrendado por SuCasa'], ['estado'=>'Vendido','motivo'=>'Inventado']] as $input) {
      try { $this->service()->unpublish('900', $input); self::fail('Se aceptó ' . json_encode($input)); } catch (\InvalidArgumentException $exception) {}
    }
    self::assertSame('Publico', $this->meta('estado'));
    $this->db->update('wp_jet_cct_inmuebles', ['estado'=>'En borrador'], ['codigo'=>'900']);
    $this->expectException(\InvalidArgumentException::class);
    $this->service()->property('900');
  }

  public function testNeedsThePermissionAndThenWorksOnAnyProperty(): void
  {
    $_SESSION['scm_user_cargo'] = '9';
    try { $this->service()->property('900'); self::fail('Sin permiso se despublicó.'); } catch (CommercialSignAccessDenied $exception) {}
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion'=>'control_servicios_comerciales_config','valor'=>json_encode(['commercial_permissions'=>['9'=>['views'=>['inmuebles'],'actions'=>['inmueble_despublicar']]]])]);
    self::assertSame('900', (string) $this->service()->property('900')['codigo'], 'Con el permiso, sus inmuebles sí.');
    $this->db->update('wp_jet_cct_inmuebles', ['id_funcionario'=>'202'], ['codigo'=>'900']);
    self::assertSame('900', (string) $this->service()->property('900')['codigo'], 'Con el permiso, también los de otro consultor/a.');
  }

  public function testDesistedBusinessDraftsCanBeUnpublished(): void
  {
    $this->db->pdo()->exec('CREATE TABLE wp_jet_cct_estudios_aseguradoras (_ID INTEGER PRIMARY KEY, id_inmueble TEXT, estado TEXT, estado_contrato TEXT, razon_desistido TEXT, cct_modified TEXT)');
    $this->db->update('wp_jet_cct_inmuebles', ['estado'=>'En borrador'], ['codigo'=>'900']);
    try { $this->service()->property('900'); self::fail('Un borrador cualquiera no se despublica.'); } catch (\InvalidArgumentException $exception) {}
    // Un estudio desistido antes de aprobarse no cuenta: ese inmueble no cambió.
    $this->db->insert('wp_jet_cct_estudios_aseguradoras', ['_ID'=>4,'id_inmueble'=>'900','estado'=>'Desistido','razon_desistido'=>'El cliente no siguió']);
    try { $this->service()->property('900'); self::fail('Sin negocio desistido no se despublica.'); } catch (\InvalidArgumentException $exception) {}

    $this->db->insert('wp_jet_cct_estudios_aseguradoras', ['_ID'=>5,'id_inmueble'=>'900','estado'=>'Aprobado','estado_contrato'=>'Desistido','razon_desistido'=>'El arrendatario se retiró']);
    self::assertTrue((new \SCM\Commercial\CommercialPropertiesRepository($this->db))->isDesistedDraft('900'));
    $result = $this->service()->unpublish('900', ['estado'=>'Arrendado','motivo'=>'El propietario lo retiró','informacion'=>'Lo arrendó por su cuenta.']);
    self::assertSame('Arrendado', $result['estado']);
    self::assertSame('Arrendado', $this->db->getVar("SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo='900'"));
    self::assertFalse((new \SCM\Commercial\CommercialPropertiesRepository($this->db))->isDesistedDraft('900'), 'Despublicado, sale de Negocio desistido.');
  }

  public function testCardShowsTheButtonOnDesistedBusinessDrafts(): void
  {
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    $policy = new CommercialAccessPolicy($settings, $this->db, ['11']);
    $desisted = CommercialDashboardView::renderPropertyCards([['_ID'=>1,'codigo'=>'900','estado'=>'En borrador','tipo_inmueble'=>'Casa','id_funcionario'=>'101','negocio_desistido_estudio'=>5,'negocio_desistido_motivo'=>'Se retiró']], $policy, 'negocio_desistido');
    self::assertStringContainsString('data-commercial-property-unpublish="900"', $desisted);
    self::assertStringContainsString('Sacarlo de Negocio desistido', $desisted);
    self::assertTrue(CommercialPropertyUnpublishService::canUnpublishState('Publico', static fn(): bool => false));
    self::assertFalse(CommercialPropertyUnpublishService::canUnpublishState('Arrendado', static fn(): bool => true), 'Solo públicos o borradores.');
  }

  public function testCardShowsTheButtonOnlyForPublicProperties(): void
  {
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    $policy = new CommercialAccessPolicy($settings, $this->db, ['11']);
    $public = CommercialDashboardView::renderPropertyCards([['_ID'=>1,'codigo'=>'900','estado'=>'Publico','id_funcionario'=>'101']], $policy);
    self::assertStringContainsString('data-commercial-property-unpublish="900"', $public);
    $draft = CommercialDashboardView::renderPropertyCards([['_ID'=>1,'codigo'=>'900','estado'=>'En borrador','id_funcionario'=>'101']], $policy);
    self::assertStringNotContainsString('data-commercial-property-unpublish', $draft);
  }
}
