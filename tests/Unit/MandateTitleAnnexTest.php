<?php

declare(strict_types=1);

namespace SCM\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SCM\Commercial\Mandates\MandateContractText;
use SCM\Commercial\Mandates\MandateSignature;
use SCM\Commercial\Mandates\MandateTemplateEditor;
use SCM\Commercial\Mandates\MandateTitleAnnex;

final class MandateTitleAnnexTest extends TestCase
{
  private const TEMPLATE = "# **ANEXO 2**
| **Clasificacion del inmueble** | {{clasificacion}} |

{{anexo_titularidad}}

Por la presente reconozco que he leído y comprendido las condiciones del contrato.";

  /** @return array<string,string> */
  private static function post(string $first, string $second = ''): array
  {
    return [
      'tipo_contrato' => 'Por defecto', 'cantidad_propietarios' => $second === '' ? '1' : '2',
      'nombre_1' => 'Lilia Granados', 'tipo_documento_1' => 'C.C.', 'documento_1' => '21235713', 'calidad_1' => $first,
      'nombre_2' => 'Pedro Nuevo', 'tipo_documento_2' => 'C.C.', 'documento_2' => '1047', 'calidad_2' => $second,
    ];
  }

  public function testOnlyOwnersThatAreNotFullOwnersGetTheAnnex(): void
  {
    self::assertSame('', MandateTitleAnnex::markdown(self::post('Propietario pleno')));
    self::assertSame('', MandateTitleAnnex::markdown(self::post('Propietario')), 'La calidad anterior «Propietario» es propietario pleno.');
    self::assertSame('', MandateTitleAnnex::markdown(self::post('')), 'Sin calidad (mandatos anteriores) no se agrega.');
    self::assertFalse(MandateTitleAnnex::applies(self::post('Propietario pleno', 'Propietario pleno')));

    $markdown = MandateTitleAnnex::markdown(self::post('Propietario pleno', 'Poseedor'));
    self::assertStringStartsWith('# **ANEXO 3**', $markdown);
    self::assertStringContainsString('| Pedro Nuevo | C.C. 1047 | Poseedor |', $markdown);
    self::assertStringNotContainsString('Lilia Granados', $markdown, 'Solo se nombra a quien no es propietario pleno.');
    self::assertStringContainsString('Mantener indemne a SOLUCIONES COMERCIALES Y CONSTRUCTIVAS S.A.S.', $markdown);
    self::assertStringEndsWith('por lo que asume plena responsabilidad.', $markdown);
  }

  public function testTheAnnexGoesToESignaturesAndToTheContractText(): void
  {
    $signature = new MandateSignature('token', true, static fn(): array => []);
    $post = self::post('Nudo propietario') + ['nombre_funcionario' => 'Ana', 'correo_funcionario' => 'ana@example.test', 'celular_1' => '3001234567', 'indicativo_1' => '57'];
    $fields = array_column($signature->contract($post, 7, null)['placeholder_fields'], 'replace_with_markdown', 'placeholder_key');
    self::assertStringContainsString('DECLARACIÓN SOBRE LA TITULARIDAD', $fields['anexo_titularidad']);
    $full = array_column($signature->contract(['calidad_1' => 'Propietario pleno'] + $post, 7, null)['placeholder_fields'], 'replace_with_markdown', 'placeholder_key');
    self::assertSame('', $full['anexo_titularidad'], 'Con propietarios plenos el bloque va vacío.');

    $html = MandateContractText::render(self::TEMPLATE, [], ['anexo_titularidad' => $fields['anexo_titularidad']]);
    self::assertStringContainsString('<h3><strong>ANEXO 3</strong></h3>', $html);
    self::assertStringContainsString('<td class="pm-contract-key">Lilia Granados</td><td>C.C. 21235713</td><td>Nudo propietario</td>', $html);
    self::assertStringNotContainsString('ANEXO 3', MandateContractText::render(self::TEMPLATE, [], ['anexo_titularidad' => '']));
    self::assertStringContainsString('ANEXO 3', MandateTemplateEditor::preview('Por defecto', self::TEMPLATE), 'La vista previa del editor muestra el anexo.');
    self::assertContains('anexo_titularidad', MandateTemplateEditor::knownFields());
  }

  public function testTheAnnexIsReplacedInAContractAlreadySent(): void
  {
    $content = str_replace('{{anexo_titularidad}}', '', self::TEMPLATE);
    $annex = MandateTitleAnnex::markdown(self::post('Usufructuario'));
    $edit = MandateSignature::tableEdit(self::TEMPLATE, $content, 'anexo_titularidad', $annex);
    self::assertSame('| **Clasificacion del inmueble** | {{clasificacion}} |', $edit['find_markdown'] ?? '', 'Sin anexo escrito: se agrega después de la línea anterior.');
    $sent = str_replace('{{anexo_titularidad}}', $annex, self::TEMPLATE);
    self::assertSame(['find_markdown' => $annex, 'replace_with_markdown' => ''], MandateSignature::tableEdit(self::TEMPLATE, $sent, 'anexo_titularidad', ''), 'Si ya no aplica, se quita.');
  }

  public function testTheBundledTemplatesHaveTheAnnexBeforeTheAcceptance(): void
  {
    foreach (MandateContractText::FILES as $file) {
      $text = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/mandatos/' . $file);
      self::assertSame(1, substr_count($text, '{{anexo_titularidad}}'), $file);
      self::assertLessThan(strpos($text, 'Por la presente reconozco'), strpos($text, '{{anexo_titularidad}}'), $file);
    }
  }
}
