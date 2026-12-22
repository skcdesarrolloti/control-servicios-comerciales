<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialAccessPolicy;
use SCM\Commercial\CommercialPurchaseOffers;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Views\CommercialTicketModalView;
use Tests\Fixtures\CommercialStudiesDatabase;

/** Ofertas de compra en la tarea de venta: cada paso queda y no cambia el inmueble ni cierra la tarea. */
final class CommercialPurchaseOffersTest extends TestCase
{
  private Database $db;
  /** @var array<string,mixed> */
  private array $previousSession;
  private int $now;

  protected function setUp(): void
  {
    require_once dirname(__DIR__, 2) . '/src/Core/Helpers.php';
    require_once dirname(__DIR__) . '/Fixtures/CommercialStudiesDatabase.php';
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    $this->previousSession = $_SESSION ?? [];
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 303, 'scm_employee_id' => '303', 'scm_user_cargo' => '13', 'scm_user' => 'Coordinación'];
    $this->db = CommercialStudiesDatabase::create();
    $this->db->update('wp_jet_cct_tickets', ['id_inmueble' => '9004'], ['_ID' => 702]);
    $this->db->insert('wp_jet_cct_cotizacion_inmuebles', ['id_ticket' => '702', 'inmuebles' => serialize(['9001'])]);
    $this->now = (int) strtotime('2026-12-22 10:00:00');
  }

  protected function tearDown(): void { $_SESSION = $this->previousSession; }

  /** @return array<string,mixed> */
  private function task(int $id = 702): array
  {
    return (array) $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$id]);
  }

  /** @param array<string,mixed> $input */
  private function save(array $input, int $task = 702): string
  {
    return (new CommercialPurchaseOffers($this->db, new Settings($this->db)))->save($this->task($task), $input + ['fecha' => '2026-12-22'], '101', $this->now);
  }

  public function testAnOfferIsFollowedUntilItEnds(): void
  {
    $offers = new CommercialPurchaseOffers($this->db, new Settings($this->db));
    $before = $this->db->getRow("SELECT estado, precio_venta FROM wp_jet_cct_inmuebles WHERE codigo = '9001'");
    self::assertSame('Oferta de compra por el inmueble #9001: presentada por $ 320.000.000 el 20/12/2026. Paga con: Crédito hipotecario. Sujeta a crédito',
      $this->save(['paso' => 'presentada', 'codigo' => '9001', 'valor' => '$ 320.000.000', 'forma_pago' => 'Crédito hipotecario', 'fecha' => '2026-12-20', 'detalle' => 'Sujeta a crédito']));
    $id = $offers->view($this->task())['ofertas'][0]['id'];
    $this->save(['paso' => 'contraoferta', 'oferta' => $id, 'valor' => '335000000']);
    $this->save(['paso' => 'aceptada', 'oferta' => $id, 'valor' => '330000000']);
    $offer = $offers->view($this->task())['ofertas'][0];
    self::assertSame(['9001', 330000000, 'Aceptada', true, 3], [$offer['codigo'], $offer['valor'], $offer['estado'], $offer['abierta'], count($offer['pasos'])]);
    // Una aceptada todavía se puede caer; una retirada ya terminó.
    $this->save(['paso' => 'retirada', 'oferta' => $id, 'detalle' => 'No le aprobaron el crédito']);
    self::assertFalse($offers->view($this->task())['ofertas'][0]['abierta']);
    try { $this->save(['paso' => 'aceptada', 'oferta' => $id, 'valor' => '330000000']); self::fail('Ya terminó.'); }
    catch (\InvalidArgumentException $exception) { self::assertStringContainsString('ya terminó', $exception->getMessage()); }
    $rows = $this->db->getResults('SELECT fecha FROM wp_scm_purchase_offers ORDER BY id');
    self::assertCount(4, $rows);
    self::assertSame(['00:00', '10:00'], [date('H:i', (int) $rows[0]['fecha']), date('H:i', (int) $rows[1]['fecha'])], 'Otro día no tiene hora.');
    self::assertSame($before, $this->db->getRow("SELECT estado, precio_venta FROM wp_jet_cct_inmuebles WHERE codigo = '9001'"), 'El inmueble no cambia.');
    self::assertNotSame('Cerrado', $this->task()['estado'] ?? '');
  }

  public function testItRejectsWhatDoesNotMakeSense(): void
  {
    $new = ['paso' => 'presentada', 'codigo' => '9001', 'valor' => '320000000'];
    foreach ([[['codigo' => '9003'], 'uno de los cotizados'], [['valor' => '320'], 'valor completo'], [['fecha' => '2026-12-23'], 'futura'], [['fecha' => ''], 'fecha'], [['paso' => 'otro'], 'qué pasó'], [['paso' => 'aceptada', 'oferta' => 99], 'Elige la oferta'], [['forma_pago' => 'Fiado'], 'forma de pago']] as [$bad, $message]) {
      try { $this->save($bad + $new); self::fail($message); }
      catch (\InvalidArgumentException $exception) { self::assertStringContainsString($message, $exception->getMessage()); }
    }
    $this->save($new);
    $id = (int) $this->db->getVar('SELECT id_oferta FROM wp_scm_purchase_offers');
    foreach ([[['paso' => 'rechazada'], 'por qué'], [['paso' => 'contraoferta', 'valor' => '330000000', 'fecha' => '2026-12-21'], 'anterior']] as [$bad, $message]) {
      try { $this->save($bad + ['oferta' => $id]); self::fail($message); }
      catch (\InvalidArgumentException $exception) { self::assertStringContainsString($message, $exception->getMessage()); }
    }
    self::assertSame(1, (int) $this->db->getVar('SELECT COUNT(*) FROM wp_scm_purchase_offers'));
    $this->expectExceptionMessage('tareas de venta abiertas');
    $this->save($new, 700);
  }

  public function testItIsInTrialAndCheckedInTheServer(): void
  {
    self::assertContains(CommercialPurchaseOffers::ACTION, CommercialAccessPolicy::OPT_IN_ACTIONS);
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controller/CommercialApiController.php');
    self::assertMatchesRegularExpression('/function offersTask.*?verify\(.*?CommercialPurchaseOffers::ACTION.*?authorizeTicketScope\(/s', $source);
    $settings = new Settings($this->db);
    $view = fn(int $task): string => CommercialTicketModalView::render(['ticket' => $this->task($task), 'timeline' => []], new CommercialAccessPolicy($settings, $this->db, ['13']), []);
    self::assertStringContainsString('data-commercial-purchase-offers="702"', $view(702));
    self::assertStringNotContainsString('data-commercial-purchase-offers', $view(700));
    $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 101, 'scm_employee_id' => '101', 'scm_user_cargo' => '9', 'scm_user' => 'Consultora'];
    self::assertStringNotContainsString('data-commercial-purchase-offers', $view(702));
  }
}
