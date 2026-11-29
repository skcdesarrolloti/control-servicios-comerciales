<?php

declare(strict_types=1);

namespace SCM\Commercial;

use SCM\Support\HtmlPdfRenderer;

/**
 * PDF de los "Términos y condiciones de publicación, comercialización y administración inmobiliaria" que recibe el
 * propietario al publicarse su inmueble (WhatsApp con el PDF como documento y adjunto en el correo). El texto es el de
 * https://sucasainmobiliaria.com.co/terminos-y-condiciones-de-publicacioncomercializacion-y-administracion-inmobiliaria/
 * (versión 4.0): si cambia la página, se cambia aquí (VERSION, UPDATED y SECTIONS). Se genera con Chromium
 * (HtmlPdfRenderer) en hojas carta con el membrete de fondo en cada hoja, se guarda en storage/uploads/terminos y se
 * vuelve a generar solo si cambia este archivo o su hoja de estilos. Meta lo descarga de public/terminos-promocion.php.
 */
final class PromotionTermsPdf
{
  public const VERSION = '4.0';
  public const UPDATED = '27 de noviembre de 2026';
  public const FILENAME = 'terminos-y-condiciones-skc-sucasa-inmobiliaria.pdf';
  public const PAGE_URL = 'https://sucasainmobiliaria.com.co/terminos-y-condiciones-de-publicacioncomercializacion-y-administracion-inmobiliaria/';

  private string $directory;
  /** @var callable(string,string,array<string,mixed>):?string */
  private $renderer;

  /** @param (callable(string,string,array<string,mixed>):?string)|null $renderer Por defecto, HtmlPdfRenderer::render. */
  public function __construct(string $directory, ?callable $renderer = null)
  {
    $this->directory = rtrim($directory, '/\\');
    $this->renderer = $renderer ?? [HtmlPdfRenderer::class, 'render'];
  }

  public static function fromRuntime(): ?self
  {
    return defined('SCM_UPLOAD_PATH') ? new self((string) SCM_UPLOAD_PATH . '/terminos') : null;
  }

  /** Dirección pública del PDF (Meta la descarga para el WhatsApp); sin SCM_BASE_URL, la página de la web. */
  public static function url(): string
  {
    return defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') . '/terminos-promocion.php' : self::PAGE_URL;
  }

  public function path(): string
  {
    return $this->directory . '/terminos-promocion.pdf';
  }

  /** Ruta del PDF al día (lo genera si falta o cambió el texto o el diseño); null si Chromium no respondió. */
  public function ensure(): ?string
  {
    $path = $this->path();
    if (is_file($path) && filesize($path) > 0 && @file_get_contents($path . '.huella') === self::fingerprint()) return $path;
    $bytes = ($this->renderer)(self::html(), 'Términos y condiciones · SKC SuCasa Inmobiliaria', [
      'stylesheets' => [self::stylesheet()], 'external_fonts' => true, 'body_class' => 'td-page', 'wrapper_class' => 'td-root', 'container_class' => 'td-main',
    ]);
    if (!is_string($bytes) || !str_starts_with($bytes, '%PDF-')) return is_file($path) && filesize($path) > 0 ? $path : null;
    if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) return null;
    $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($temporary, $bytes, LOCK_EX) === false || !rename($temporary, $path)) {
      @unlink($temporary);
      return null;
    }
    file_put_contents($path . '.huella', self::fingerprint(), LOCK_EX);
    return $path;
  }

  public static function fingerprint(): string
  {
    return hash('sha256', (string) @hash_file('sha256', __FILE__) . '|' . (string) @hash_file('sha256', self::stylesheet()));
  }

  private static function stylesheet(): string
  {
    return dirname(__DIR__, 2) . '/public/assets/css/terms-document.css';
  }

  /**
   * Partes y secciones del documento. Cada sección: título y párrafos; opcionalmente 'cards' (título => texto),
   * 'table' (filas) y 'sub' (subsecciones numeradas con su texto).
   * @return list<array{part:string,title:string,sections:list<array<string,mixed>>}>
   */
  public static function sections(): array
  {
    return [
      ['part'=>'Parte I', 'title'=>'Publicación, cobros y tarifas', 'sections'=>[
        ['title'=>'Nuestro compromiso con usted', 'text'=>['Desde nuestra constitución en 2013, trabajamos para brindar soluciones inmobiliarias integrales, combinando experiencia, talento humano, tecnología y gestión comercial, administrativa y contractual. Nuestro propósito no se limita a encontrar un arrendatario o comprador: buscamos acompañar al propietario en cada etapa de su inversión, procurando la conservación de su patrimonio y el cumplimiento de las obligaciones pactadas.'],
          'highlight'=>['$0', 'Publicación y promoción sin costo', 'Sin anticipos, mensualidades, comisiones de publicación ni cargos por permanencia durante la promoción comercial.']],
        ['title'=>'Publicación y promoción sin costo', 'text'=>[
          'La inmobiliaria asume los costos de la etapa comercial: captación y registro, orientación sobre el precio, publicación en la página web, portales inmobiliarios especializados y canales habilitados, difusión digital, asignación de consultor/a, atención y seguimiento de interesados, coordinación de visitas, actualización de información y acompañamiento en negociaciones.',
          'La publicación se realiza con autorización del propietario y conforme a las reglas de cada canal. No implica una garantía de plazo, posición, alcance o resultado comercial.']],
        ['title'=>'¿Cuándo comienzan los cobros?', 'text'=>[
          'En arrendamiento, los honorarios de administración comienzan a causarse una vez formalizado el contrato de arrendamiento y realizada la entrega efectiva del inmueble al arrendatario. La garantía inmobiliaria se aplica conforme al inicio y condiciones de la cobertura contratada. En venta, la comisión se causa y paga según el cierre y las condiciones del acuerdo de intermediación.',
          'La sola captación, publicación o promoción no genera cobros al propietario.']],
        ['title'=>'Tarifas y transparencia comercial', 'table'=>[
          ['Concepto', 'Tarifa general', 'Aplicación'],
          ['Captación, publicación y promoción', 'Gratis', 'Durante la etapa comercial'],
          ['Administración inmobiliaria', '10% + IVA', '11,90% del canon con IVA del 19%'],
          ['Seguro inmobiliario', '2,45%', 'Tasa de referencia; según garantía contratada'],
          ['Intermediación en venta', '3% + IVA', '3,57% del valor de venta con IVA del 19%'],
        ], 'after'=>['Las condiciones particulares, base de liquidación, impuestos y coberturas aplicables se establecen en los respectivos acuerdos y anexos contractuales.']],
      ]],
      ['part'=>'Parte II', 'title'=>'Inversión comercial y alcance digital', 'sections'=>[
        ['title'=>'Su inmueble en una red de portales especializados', 'text'=>['En SKC | SuCasa Inmobiliaria invertimos en canales de difusión, herramientas tecnológicas y gestión comercial para que su propiedad tenga más oportunidades de ser encontrada por personas que buscan arrendar o comprar. Esta inversión forma parte de nuestra estrategia comercial y no genera cobros al propietario durante la publicación y promoción.'],
          'cards'=>[
            'Proppit'=>'Amplía la distribución a su red de portales y buscadores inmobiliarios, según el plan contratado.',
            'Fincaraíz'=>'Acerca la oferta a usuarios que buscan inmuebles en Colombia, con alternativas de posicionamiento destacado.',
            'Ciencuadras'=>'Facilita la exposición ante una audiencia inmobiliaria y permite reforzar la visibilidad mediante destacados y ascensos.',
            'Web de SuCasa y canales propios'=>'Conectan a los interesados con nuestro catálogo, consultores y canales de atención institucional.',
          ],
          'sub'=>[
            ['Publicaciones destacadas y mayor visibilidad', 'Según la estrategia comercial, la disponibilidad de cupos y los planes vigentes, asignamos publicaciones destacadas, ascensos o herramientas de posicionamiento para reforzar la exposición de inmuebles seleccionados. Buscamos mejorar su presencia frente a otras ofertas y aumentar las oportunidades de recibir consultas relevantes.'],
            ['Leads de calidad y seguimiento comercial', 'Un lead es un contacto que manifiesta interés en un inmueble. Nuestro objetivo es captar leads de mayor calidad, priorizando la afinidad con el presupuesto, ubicación, características y modalidad de negocio solicitada. El equipo comercial atiende, registra y califica los contactos, coordina visitas y acompaña la negociación. La calificación comercial no reemplaza el estudio documental, financiero o de asegurabilidad correspondiente.'],
            ['¿Qué gana usted como propietario?', ''],
          ],
          'sub_cards'=>[
            'Mayor alcance'=>'Exposición en varios canales sin depender de una sola publicación.',
            'Mejor posicionamiento'=>'Oportunidad de resaltar el inmueble mediante herramientas de promoción.',
            'Interesados más afines'=>'Atención y filtrado comercial para enfocar las visitas y negociaciones.',
            'Ahorro de tiempo e inversión'=>'La inmobiliaria asume la gestión y los costos de promoción, sin anticipos del propietario.',
          ],
          'after'=>['Los canales, formatos y destacados se asignan según disponibilidad, políticas de cada plataforma y estrategia comercial. No se garantiza presencia simultánea en todos los portales, una posición fija, número o calidad específica de contactos, ni un plazo de cierre.']],
      ]],
      ['part'=>'Parte III', 'title'=>'El valor de nuestra gestión', 'sections'=>[
        ['title'=>'¿Qué incluye la administración inmobiliaria?', 'text'=>['Los honorarios remuneran una gestión integral, permanente y documentada. No son un cobro por publicar su inmueble.'],
          'cards'=>[
            'Gestión comercial'=>'Promoción, atención de interesados, visitas, negociación y acompañamiento en el proceso de colocación del inmueble.',
            'Gestión documental y contractual'=>'Verificación de documentos, coordinación del estudio de arrendatarios, elaboración y formalización contractual, inventarios, actas de entrega, renovaciones, prórrogas y preavisos.',
            'Cartera y recaudo'=>'Seguimiento de pagos, avisos de cobro, requerimientos por mora, conciliación de cartera y control de obligaciones económicas pendientes.',
            'Gestión financiera y contable'=>'Liquidación de cánones, deducciones autorizadas, rendición mensual de cuentas, transferencias al propietario según los plazos pactados y expedición de certificaciones correspondientes.',
            'Servicios públicos'=>'Verificación de información disponible sobre facturas, saldos y novedades de agua, energía, gas y demás servicios; requerimientos al arrendatario y seguimiento de obligaciones.',
            'Revisiones preventivas'=>'Coordinación de visitas para identificar novedades en el estado y conservación del inmueble y prevenir el agravamiento de daños, según las condiciones de acceso.',
            'Gestión correctiva y mantenimiento'=>'Recepción de reportes, coordinación de visitas y diagnósticos, cotizaciones, seguimiento de reparaciones y registro de actuaciones. Los costos técnicos se asignan según ley y contrato.',
            'Equipos y electrodomésticos'=>'Seguimiento de las obligaciones de mantenimiento preventivo y solicitud de certificados cuando corresponda, según inventario y contrato.',
            'Reajustes del canon'=>'Control de fechas de incremento, verificación del reajuste aplicable, actualización de valores y comunicaciones, conforme a las reglas de vivienda urbana o a los acuerdos para otros usos.',
            'Propiedad horizontal'=>'Seguimiento a cuotas de administración, incrementos, retroactivos y demás obligaciones de copropiedad, según lo pactado.',
            'Garantías e incumplimientos'=>'Tramitación de garantías, seguimiento de reclamaciones, requerimientos y coordinación de actuaciones jurídicas o restitución según el mandato y las coberturas contratadas.',
            'Entrega y restitución'=>'Coordinación de revisiones, comparación con inventario inicial, identificación de novedades, seguimiento a obligaciones pendientes y gestión de la restitución.',
          ]],
        ['title'=>'Tecnología al servicio de su patrimonio', 'text'=>['Contamos con sistemas de gestión comercial, registro de solicitudes, seguimiento de inmuebles y publicaciones, comunicaciones digitales, gestión documental, firma electrónica y portal de propietarios. Estas herramientas respaldan a nuestro equipo y facilitan la trazabilidad, organización y transparencia de la gestión.']],
      ]],
      ['part'=>'Parte IV', 'title'=>'Condiciones y responsabilidades', 'sections'=>[
        ['title'=>'Seguro y garantías inmobiliarias', 'text'=>['La garantía inmobiliaria es independiente de los honorarios de administración. La tasa general de referencia es del 2,45%. Según lo contratado, podrá comprender cánones, servicios públicos, cuotas de administración, cláusula penal u otras coberturas expresas. Cada amparo se sujeta a su vigencia, límites, requisitos y exclusiones. La inmobiliaria tramita y acompaña las reclamaciones conforme al mandato; no todos los daños ni riesgos están automáticamente cubiertos.']],
        ['title'=>'Comisión por venta de inmuebles', 'text'=>['La tarifa general es del 3% del valor de venta más IVA. Remunera la promoción, atención de compradores, visitas, presentación de ofertas, acompañamiento en negociación, revisión documental inicial y coordinación del cierre. La causación y el pago se rigen por el acuerdo correspondiente. Para venta al arrendatario del inmueble administrado, el mandato prevé el pago al firmar la promesa de compraventa.']],
        ['title'=>'Responsabilidades del propietario', 'text'=>['El propietario debe acreditar su facultad para disponer del inmueble, proporcionar información y documentación veraz y actualizada, informar restricciones, daños y novedades, facilitar visitas acordadas y cumplir las obligaciones de conservación, reparación y demás compromisos a su cargo. Debe informar cambios de precio, disponibilidad o intención de retiro.']],
        ['title'=>'Alcance de los honorarios y gastos de terceros', 'text'=>['Los honorarios remuneran la gestión inmobiliaria, no constituyen un fondo para reparaciones, materiales, repuestos, mano de obra, impuestos, servicios públicos, cuotas de copropiedad, gastos notariales, judiciales o de terceros. Estos conceptos se asignan conforme a la ley, autorizaciones y contrato, sin perjuicio de las actuaciones urgentes permitidas.']],
        ['title'=>'Vigencia y disponibilidad de las publicaciones', 'text'=>['Las publicaciones pueden actualizarse, suspenderse o retirarse por solicitud del propietario, inconsistencias de información, cambios de disponibilidad o condiciones que impidan continuar la promoción. El retiro no extingue obligaciones de contratos previamente celebrados.']],
        ['title'=>'Tratamiento de datos y comunicaciones', 'text'=>['Los datos se tratan conforme a la política de protección de datos de la empresa y la legislación aplicable. La información del inmueble podrá difundirse con autorización para su comercialización. Las comunicaciones se realizan mediante canales institucionales, correo, WhatsApp y plataformas habilitadas, según las condiciones aplicables.']],
        ['title'=>'Alcance contractual', 'text'=>['Este documento informa las tarifas generales y el modelo de servicio. No sustituye ni modifica unilateralmente el contrato de mandato, los acuerdos de intermediación o las condiciones particulares de los seguros. La recepción de un correo o mensaje no constituye por sí sola aceptación de nuevas obligaciones.']],
      ]],
    ];
  }

  public static function html(): string
  {
    $paper = dirname(__DIR__, 2) . '/resources/assets/membrete-sucasa.jpg';
    $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $cards = static function (array $items, string $class = 'td-cards') use ($e): string {
      $out = '<div class="' . $class . '">';
      foreach ($items as $title => $text) $out .= '<div class="td-card"><strong>' . $e((string) $title) . '</strong><span>' . $e((string) $text) . '</span></div>';
      return $out . '</div>';
    };
    $html = '<article class="td">'
      . (is_readable($paper) ? '<style>html{background:#fff url(data:image/jpeg;base64,' . base64_encode((string) file_get_contents($paper)) . ') repeat-y 0 0/215.9mm 279.4mm}</style>' : '')
      . '<header class="td-head"><p class="td-eyebrow">Información para propietarios</p>'
      . '<h1>Términos y condiciones de publicación, comercialización y administración inmobiliaria</h1>'
      . '<dl class="td-facts"><div><dt>Razón social</dt><dd>Soluciones Comerciales y Constructivas S.A.S.</dd></div><div><dt>NIT</dt><dd>900.623.242-4</dd></div>'
      . '<div><dt>Domicilio</dt><dd>Cartagena de Indias, Colombia</dd></div><div><dt>Versión</dt><dd>' . $e(self::VERSION) . ' · ' . $e(self::UPDATED) . '</dd></div></dl></header>';
    $number = 0;
    foreach (self::sections() as $part) {
      $html .= '<p class="td-part"><span>' . $e($part['part']) . '</span> ' . $e($part['title']) . '</p>';
      foreach ($part['sections'] as $section) {
        $number++;
        $html .= '<section class="td-section"><h2><span>' . sprintf('%02d', $number) . '</span>' . $e((string) $section['title']) . '</h2>';
        foreach ((array) ($section['text'] ?? []) as $text) $html .= '<p>' . $e((string) $text) . '</p>';
        if (isset($section['highlight'])) {
          [$big, $title, $text] = $section['highlight'];
          $html .= '<div class="td-highlight"><b>' . $e($big) . '</b><div><strong>' . $e($title) . '</strong><span>' . $e($text) . '</span></div></div>';
        }
        if (isset($section['table'])) {
          $rows = $section['table'];
          $head = array_shift($rows);
          $html .= '<table class="td-table"><thead><tr>' . implode('', array_map(static fn(string $cell): string => '<th>' . $e($cell) . '</th>', $head)) . '</tr></thead><tbody>';
          foreach ($rows as $row) $html .= '<tr>' . implode('', array_map(static fn(string $cell): string => '<td>' . $e($cell) . '</td>', $row)) . '</tr>';
          $html .= '</tbody></table>';
        }
        if (isset($section['cards'])) $html .= $cards($section['cards']);
        foreach ((array) ($section['sub'] ?? []) as $i => [$title, $text]) {
          $html .= '<h3><span>' . $number . '.' . ($i + 1) . '</span>' . $e($title) . '</h3>' . ($text !== '' ? '<p>' . $e($text) . '</p>' : '');
        }
        if (isset($section['sub_cards'])) $html .= $cards($section['sub_cards'], 'td-cards td-cards-soft');
        foreach ((array) ($section['after'] ?? []) as $text) $html .= '<p class="td-note">' . $e((string) $text) . '</p>';
        $html .= '</section>';
      }
    }
    return $html . '<footer class="td-foot"><p>Publicamos sin costo. Trabajamos por resultados. Administramos con responsabilidad.</p>'
      . '<p><b>Construimos confianza, protegemos su patrimonio.</b></p>'
      . '<p class="td-small">SKC SuCasa Inmobiliaria · Soluciones Comerciales y Constructivas S.A.S. · NIT 900.623.242-4 · sucasainmobiliaria.com.co</p></footer></article>';
  }
}
