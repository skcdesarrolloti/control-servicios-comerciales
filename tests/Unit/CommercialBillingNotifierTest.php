<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SCM\Commercial\CommercialInternalNotifications;
use SCM\Commercial\Reports\CommercialBillingNotifier;
use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\StaffPanelLink;

/** Aviso de cuenta de cobro creada: cada tipo de reporte con sus marcados, su pestaña y su enlace a la cuenta. */
final class CommercialBillingNotifierTest extends TestCase
{
  private Database $db;
  /** @var list<array{to:list<string>|string,subject:string,html:string,options:array<string,mixed>}> */
  private array $sent = [];
  /** @var list<array{phone:string,template:string,components:list<array<string,mixed>>}> */
  private array $whatsapps = [];

  protected function setUp(): void
  {
    if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.test/public');
    if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'secreto-de-prueba');
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, activo TEXT)');
    $pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY, cct_status TEXT, cct_author_id INTEGER, cct_created TEXT, cct_modified TEXT, funcion TEXT, valor TEXT, departamento TEXT)');
    $this->db = new Database($pdo);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '700', 'nombre' => 'Ana Consultora', 'correo' => 'ana@x.test', 'celular' => '3009998877', 'activo' => 'Si']);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '900', 'nombre' => 'Gerencia Comercial', 'correo' => 'gerencia@x.test', 'celular' => '3001112233', 'activo' => 'Si']);
    $this->db->insert('wp_jet_cct_funcionarios', ['id_empleado' => '950', 'nombre' => 'Contabilidad', 'correo' => 'conta@x.test', 'celular' => '3004445566', 'activo' => 'Si']);
    $this->db->insert('wp_jet_cct_confi_sistema', ['funcion' => 'control_servicios_comerciales_config', 'valor' => (string) json_encode(['settings' => [CommercialInternalNotifications::SETTING => [
      'cuenta_cobro_comercial' => ['900', '950', '700'],
      'cuenta_cobro_avisos' => ['950'],
    ]]])]);
  }

  private function notifier(): CommercialBillingNotifier
  {
    return new CommercialBillingNotifier($this->db, new Settings($this->db, true, 'control_servicios_comerciales_config'), function ($to, string $subject, string $html, array $options): void {
      $this->sent[] = ['to' => $to, 'subject' => $subject, 'html' => $html, 'options' => $options];
    }, function (string $phone, string $template, array $components): void {
      $this->whatsapps[] = ['phone' => $phone, 'template' => $template, 'components' => $components];
    });
  }

  /** @return array<string,mixed> */
  private static function account(int $id, string $number): array
  {
    return ['id' => $id, 'numero' => $number, 'id_empleado' => '700', 'funcionario' => 'Ana Consultora', 'total' => 185000, 'cantidad' => 3, 'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-10', 'fuera_plazo' => true];
  }

  public function testEachReportTypeHasItsOwnEventInInternalNotifications(): void
  {
    self::assertContains(CommercialBillingNotifier::EVENT_COMMERCIAL, CommercialInternalNotifications::events());
    self::assertContains(CommercialBillingNotifier::EVENT_SIGNS, CommercialInternalNotifications::events());
    self::assertSame(['correo', 'whatsapp'], CommercialInternalNotifications::offered(CommercialBillingNotifier::EVENT_COMMERCIAL));
    self::assertSame(['correo', 'whatsapp'], CommercialInternalNotifications::offered(CommercialBillingNotifier::EVENT_SIGNS));
  }

  public function testCommercialAccountReachesItsMarkedPeopleButNotItsAuthor(): void
  {
    self::assertSame(2, $this->notifier()->created(CommercialBillingNotifier::EVENT_COMMERCIAL, self::account(41, 'CCO-0041')));
    self::assertCount(1, $this->sent, 'Un solo correo con los marcados en copia.');
    self::assertSame(['conta@x.test', 'gerencia@x.test'], $this->sent[0]['to']);
    self::assertStringContainsString('CCO-0041', $this->sent[0]['subject']);
    self::assertStringContainsString('fuera de plazo', $this->sent[0]['html']);
    self::assertStringContainsString('https://panel.test/public/index.php?tab=cuentas_cobro&amp;rc_cuenta=41', $this->sent[0]['html']);
    self::assertSame('ana@x.test', $this->sent[0]['options']['payload']['reply_to']);

    self::assertSame(['+573004445566', '+573001112233'], array_column($this->whatsapps, 'phone'), 'Ana no recibe el WhatsApp de su propia cuenta.');
    $first = $this->whatsapps[0];
    self::assertSame(CommercialBillingNotifier::TEMPLATE, $first['template']);
    $values = array_map(static fn(array $parameter): string => $parameter['text'], $first['components'][0]['parameters']);
    self::assertSame(['Contabilidad', 'Reportes comerciales', 'CCO-0041', '$185.000 (fuera de plazo)', '3 reportes', '01/12/2026 a 10/12/2026'], array_slice($values, 0, 6));
    self::assertStringStartsWith('Ana Consultora', $values[6]);
    $link = StaffPanelLink::verify($first['components'][1]['parameters'][0]['text']);
    self::assertSame(['destination' => StaffPanelLink::BILLING_COMMERCIAL, 'employee' => '950', 'record' => 41], $link);
  }

  public function testSignAccountGoesOnlyToItsOwnMarkedPeopleAndTab(): void
  {
    $this->notifier()->created(CommercialBillingNotifier::EVENT_SIGNS, ['fuera_plazo' => false] + self::account(7, 'CCO-AV-0007'));
    self::assertSame(['conta@x.test'], $this->sent[0]['to']);
    self::assertStringContainsString('index.php?tab=reportes_avisos&amp;rc_estado=cuentas_avisos&amp;rc_cuenta=7', $this->sent[0]['html']);
    self::assertSame(['+573004445566'], array_column($this->whatsapps, 'phone'));
    self::assertSame('Reportes de avisos', $this->whatsapps[0]['components'][0]['parameters'][1]['text']);
    self::assertSame(['destination' => StaffPanelLink::BILLING_SIGNS, 'employee' => '950', 'record' => 7], StaffPanelLink::verify($this->whatsapps[0]['components'][1]['parameters'][0]['text']));
  }

  public function testNothingIsSentWhenNobodyIsMarkedOrTheChannelIsOff(): void
  {
    $settings = new Settings($this->db, false, 'control_servicios_comerciales_config');
    (new CommercialInternalNotifications($this->db, $settings))->save(['cuenta_cobro_avisos' => ['950']], ['cuenta_cobro_avisos' => ['correo' => true, 'whatsapp' => false]]);
    self::assertSame(0, $this->notifier()->created(CommercialBillingNotifier::EVENT_COMMERCIAL, self::account(1, 'CCO-0001')));
    $this->notifier()->created(CommercialBillingNotifier::EVENT_SIGNS, self::account(2, 'CCO-AV-0002'));
    self::assertSame([], $this->whatsapps);
    self::assertCount(1, $this->sent);
  }
}
