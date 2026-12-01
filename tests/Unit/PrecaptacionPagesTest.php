<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Core\Csrf;
use SCM\Core\Settings;
use SCM\Precaptacion\Module;
use SCM\Precaptacion\PageView;
use SCM\Precaptacion\Repository;
use SCM\Views\CommercialDashboardView;
use Tests\Fixtures\PrecaptacionDatabase;

require_once dirname(__DIR__) . '/Fixtures/PrecaptacionDatabase.php';

/** Precaptación como Avisos en fachada: Añadir precaptación, Precaptaciones y Mis precaptaciones son páginas propias. */
final class PrecaptacionPagesTest extends TestCase
{
  private $db;
  private array $previousSession;

  protected function setUp(): void
  {
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://example.test');
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in'=>true,'scm_user_id'=>1,'scm_employee_id'=>'101','scm_user_cargo'=>'9','scm_user'=>'Funcionario de prueba'];
    $this->db = PrecaptacionDatabase::create();
  }

  protected function tearDown(): void
  {
    $_SESSION = $this->previousSession;
    try { Module::rollback(); } catch (\Error $error) {}
    // LegacyPanel imprime sus estilos y scripts una vez por petición: cada prueba es una petición nueva.
    if (class_exists(\SCM\Precaptacion\LegacyPanel::class, false)) {
      (new \ReflectionProperty(\SCM\Precaptacion\LegacyPanel::class, 'assets_printed'))->setValue(null, false);
    }
  }

  /** @param array<string,mixed> $cargo Permisos del cargo 9 (consultor). */
  private function boot(array $cargo = []): CommercialAccessPolicy
  {
    if ($cargo !== []) {
      $row = $this->db->getRow("SELECT valor FROM wp_jet_cct_confi_sistema WHERE funcion = 'control_servicios_config'");
      $config = json_decode((string) $row['valor'], true);
      $config['commercial_permissions']['9'] = $cargo + $config['commercial_permissions']['9'];
      $this->db->update('wp_jet_cct_confi_sistema', ['valor' => json_encode($config, JSON_THROW_ON_ERROR)], ['funcion' => 'control_servicios_config']);
    }
    Module::init($this->db, new Settings($this->db), new Csrf('fixture-secret'), []);
    return Module::policy();
  }

  public function testPrecaptacionHasItsThreePagesAsSubviews(): void
  {
    self::assertSame(['registrar' => 'Añadir precaptación', 'listado' => 'Precaptaciones', 'mias' => 'Mis precaptaciones'], CommercialAccessPolicy::SUBVIEWS['precaptacion']);
    self::assertArrayHasKey('precaptacion', CommercialAccessPolicy::SCOPED_VIEWS, 'El listado sigue con su alcance por cargo.');
  }

  public function testEachCargoOpensItsOwnDefaultPageAndOldLinksKeepWorking(): void
  {
    $policy = $this->boot();
    self::assertSame('mias', PageView::resolve($policy, []), 'Quien no ve al equipo abre sus precaptaciones.');
    self::assertSame('registrar', PageView::resolve($policy, ['abrir' => 'registrar']), '?abrir=registrar abre el formulario.');
    self::assertSame('listado', PageView::resolve($policy, ['vista' => 'listado']));

    $_SESSION['scm_user_cargo'] = '13';
    $admin = $this->boot();
    self::assertSame('listado', PageView::resolve($admin, []), 'Quien ve todo el equipo abre el listado.');
    self::assertSame('mias', PageView::resolve($admin, ['portafolio' => '1']), '?portafolio=1 (Mi portafolio) era Mis precaptaciones.');
    self::assertSame('mias', $admin->resolveNavigation('precaptacion', ['subtab' => 'mias'])['subtab']);
  }

  public function testDeniedSubviewsCannotBeOpenedNorUsedFromTheApi(): void
  {
    $policy = $this->boot(['subviews' => ['precaptacion' => ['mias']]]);
    self::assertTrue($policy->canView('precaptacion'));
    self::assertFalse($policy->canSubview('precaptacion', 'registrar'));
    self::assertFalse(Module::subviewAllows('precaptacion_create', []), 'Sin Añadir precaptación no registra.');
    self::assertFalse(Module::subviewAllows('precaptacion_catalog_create', []));
    self::assertFalse(Module::subviewAllows('precaptaciones_filtrar', ['mode' => 'control']), 'El listado del equipo pide Precaptaciones.');
    self::assertFalse(Module::subviewAllows('precaptaciones_exportar', ['mode' => 'control']));
    self::assertTrue(Module::subviewAllows('precaptaciones_filtrar', ['mode' => 'mis']));
    self::assertTrue(Module::subviewAllows('precaptaciones_actualizar', ['mode' => 'mis']));
    $this->expectExceptionObject(new \RuntimeException('No tienes permiso para entrar a esta subpestaña.'));
    PageView::resolve($policy, ['vista' => 'registrar']);
  }

  public function testWithoutAnyPageTheTabIsHidden(): void
  {
    $policy = $this->boot(['subviews' => ['precaptacion' => []]]);
    self::assertFalse($policy->canView('precaptacion'));
    self::assertFalse(Module::subviewAllows('precaptaciones_filtrar', ['mode' => 'mis']));
  }

  public function testTheFormIsItsOwnPageWithoutTheList(): void
  {
    $this->boot();
    $html = PageView::render('registrar', new Repository($this->db));
    self::assertStringContainsString('data-precap-view="registrar"', $html);
    self::assertStringContainsString('>Añadir precaptación</h1>', $html);
    self::assertStringContainsString('<section id="precap-create"', $html);
    self::assertStringNotContainsString('<dialog id="precap-create"', $html, 'El formulario ya no es un popup sobre el listado.');
    self::assertStringNotContainsString('data-precaptaciones-panel', $html);
    self::assertStringContainsString('bg-primary/10 text-primary', $html, 'Encabezado como Inmuebles.');
    self::assertStringContainsString('1 a tu cargo', $html, 'Cuenta solo las de la persona.');
    // Al guardar: aviso con Mis precaptaciones y Registrar otra, en lugar de mandar al listado completo.
    self::assertStringContainsString('data-precap-success role="status" hidden', $html);
    self::assertStringContainsString('index.php?tab=precaptacion&amp;subtab=mias', $html);
    self::assertStringContainsString('data-precap-again', $html);
  }

  public function testTheFormPageExplainsWhenTheCargoCannotRegister(): void
  {
    $this->boot(['actions' => ['precaptacion_editar']]);
    $html = PageView::render('registrar', new Repository($this->db));
    self::assertStringNotContainsString('id="precap-create-form"', $html);
    self::assertStringContainsString('Tu cargo no puede registrar precaptaciones.', $html);
  }

  public function testMyPrecaptacionesAreOnlyTheEmployeesOwnAlsoForAdministrators(): void
  {
    $_SESSION['scm_user_cargo'] = '13';
    $this->boot();
    $mine = PageView::render('mias', new Repository($this->db));
    self::assertStringContainsString('data-precap-view="mias"', $mine);
    self::assertStringContainsString('Contacto de prueba', $mine);
    self::assertStringNotContainsString('Registro de otro funcionario', $mine);
    self::assertStringContainsString('data-mode="mis"', $mine);

    $team = PageView::render('listado', new Repository($this->db));
    self::assertStringContainsString('data-precap-view="listado"', $team);
    self::assertStringContainsString('Registro de otro funcionario', $team);
    self::assertStringContainsString('>Precaptaciones</h1>', $team);
    self::assertStringContainsString('2 precaptaciones', $team, 'Píldora de conteo del encabezado.');
    self::assertStringContainsString('<span>Por llamar</span><span class="precap-pill-count">2</span>', $team, 'Estados como píldoras con su conteo.');
    self::assertStringNotContainsString('precap-register', $team, 'Los listados no llevan el botón Añadir: se registra desde el menú.');
    self::assertStringNotContainsString('data-precap-open="precap-create"', $team);

    $_SESSION['scm_employee_id'] = '';
    $this->boot();
    self::assertStringNotContainsString('Contacto de prueba', PageView::render('mias', new Repository($this->db)), 'Si no se sabe quién es, no ve nada.');
  }

  public function testTheTeamListFallsBackToTheirOwnForCargosWithoutTeamScope(): void
  {
    $this->boot();
    $html = PageView::render('listado', new Repository($this->db));
    self::assertStringContainsString('data-precap-view="mias"', $html);
    self::assertStringNotContainsString('Registro de otro funcionario', $html);
  }

  public function testHomeFiltersReachTheList(): void
  {
    $this->boot();
    $html = PageView::render('mias', new Repository($this->db), ['precaptaciones_estado_contacto' => 'cerrada']);
    self::assertStringContainsString('No hay precaptaciones para los filtros seleccionados.', $html);
    self::assertStringContainsString('class="precap-empty"', $html, 'Vacío en tarjeta con ícono.');
    self::assertStringContainsString('data-precap-contact-filter="cerrada" class="is-active"', $html);
  }

  public function testMenuEntriesOpenEachPage(): void
  {
    $_SESSION['scm_user_cargo'] = '13';
    $policy = $this->boot();
    $html = CommercialDashboardView::renderTabs(array_keys(CommercialAccessPolicy::VIEWS), 'inicio', [], [], 'http://x', [], $policy);
    $decoded = html_entity_decode($html);
    self::assertStringContainsString('tab=precaptacion&subtab=registrar', $decoded);
    self::assertStringContainsString('tab=precaptacion&subtab=listado', $decoded);
    self::assertStringContainsString('tab=precaptacion&subtab=mias', $decoded);
    self::assertStringNotContainsString('tab=precaptacion&abrir=registrar', $decoded);
    self::assertStringNotContainsString('Una oportunidad encontrada en campo', $html, 'Sin descripción en el menú: ocupaba mucho espacio.');

    $_SESSION['scm_user_cargo'] = '9';
    $consultant = $this->boot();
    $html = html_entity_decode(CommercialDashboardView::renderTabs(['inicio', 'precaptacion'], 'inicio', [], [], 'http://x', [], $consultant));
    self::assertStringContainsString('tab=precaptacion&subtab=registrar', $html);
    self::assertStringContainsString('tab=precaptacion&subtab=mias', $html);
    self::assertStringNotContainsString('tab=precaptacion&subtab=listado', $html, 'Sin alcance de equipo no ve el listado del equipo.');
  }

  public function testThePanelLoadsTheRequestedPage(): void
  {
    $html = CommercialDashboardView::renderPrecaptacion('http://x', ['subtab' => 'registrar', 'precaptaciones_agenda' => 'hoy', 'otro' => 'x']);
    self::assertStringContainsString('precaptaciones.php?vista=registrar&amp;precaptaciones_agenda=hoy', $html);
    self::assertStringContainsString('title="Añadir precaptación"', $html);
    self::assertStringNotContainsString('otro=', $html);
  }
}
