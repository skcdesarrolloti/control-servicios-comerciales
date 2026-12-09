<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Editor de imágenes (SuCasa Studio): borrador mágico con IA en el navegador y mejora automática. */
final class CommercialImageEditorTest extends TestCase
{
  private function file(string $path): string
  {
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
  }

  public function testDashboardLoadsTheAiEraserBeforeTheEditorWithVersionedWorkers(): void
  {
    $view = $this->file('src/Views/CommercialDashboardView.php');
    $eraser = strpos($view, "/assets/js/commercial-ai-eraser.js");
    $tools = strpos($view, "/assets/js/commercial-editor-tools.js");
    self::assertNotFalse($eraser);
    self::assertNotFalse($tools);
    self::assertLessThan($tools, $eraser, 'El borrador se carga antes del editor.');
    self::assertStringContainsString("hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-ai-eraser-worker.js')", $view);
    self::assertStringContainsString("hash_file('sha256', SCM_PUBLIC_PATH . '/assets/js/commercial-image-worker.js')", $view);
    self::assertStringContainsString('commercial-ai-eraser-worker.js?v=', $this->file('public/assets/js/commercial-ai-eraser.js'));
    self::assertStringContainsString('commercial-image-worker.js?v=', $this->file('public/assets/js/commercial-editor-tools.js'));
  }

  public function testRetouchPanelErasesLocallyWithAiAndNoLongerOffersClipdrop(): void
  {
    $tools = $this->file('public/assets/js/commercial-editor-tools.js');
    self::assertStringContainsString('data-studio="ai-erase"', $tools);
    self::assertStringContainsString('window.SCMAiEraser.erase(', $tools);
    self::assertStringContainsString('SCMLoader', $tools, 'La descarga y el borrado muestran el loader de la marca.');
    self::assertStringContainsString('No la uses para ocultar humedades, grietas ni daños del inmueble.', $tools);
    self::assertStringNotContainsString('commercial_image_cleanup', $tools);
    self::assertStringNotContainsString('Clipdrop', $tools);
  }

  public function testWorkerPinsModelAndRuntimeCachesTheModelAndFallsBackToWasm(): void
  {
    $worker = $this->file('public/assets/js/commercial-ai-eraser-worker.js');
    self::assertMatchesRegularExpression('#huggingface\.co/Carve/LaMa-ONNX/resolve/[0-9a-f]{40}/lama_fp32\.onnx#', $worker, 'Modelo fijado a una versión.');
    self::assertMatchesRegularExpression('#onnxruntime-web@\d+\.\d+\.\d+/dist/#', $worker, 'Motor fijado a una versión.');
    self::assertStringContainsString('caches.open(', $worker);
    self::assertStringContainsString('["webgpu", "wasm"]', $worker);
    self::assertStringContainsString('["wasm"]', $worker);
  }

  public function testEnhanceLensAndStraightenAreRecomputedFromTheSameStartingPhoto(): void
  {
    $worker = $this->file('public/assets/js/commercial-image-worker.js');
    self::assertStringContainsString('if (job.action === "develop")', $worker);
    self::assertStringContainsString('function enhance(pixels, width, height)', $worker);
    self::assertStringContainsString('function geometry(pixels, width, height, lens, angle)', $worker);
    self::assertStringNotContainsString('job.action === "enhance"', $worker, 'La mejora ya no se aplica sobre la foto ya mejorada.');
    $tools = $this->file('public/assets/js/commercial-editor-tools.js');
    self::assertStringContainsString('tool("geometry","Corregir"', $tools);
    foreach (['data-studio-lens', 'data-studio-angle', 'data-studio-strength', 'data-studio="enhance-off"', 'data-studio="geometry-reset"', 'cpm-studio-grid'] as $control) {
      self::assertStringContainsString($control, $tools);
    }
    self::assertStringContainsString('develop.source', $tools);
  }
}
