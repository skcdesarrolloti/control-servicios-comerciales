<?php

declare(strict_types=1);

namespace SCM\Tests\Unit;

use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/**
 * Una función `static fn` o `static function` no puede usar $this: PHP no avisa al revisar el archivo y falla al llamarla
 * («Error interno»). Así falló Presupuesto y resultado al elegir un funcionario.
 */
final class StaticClosuresTest extends TestCase
{
  public function testNoStaticFunctionUsesThis(): void
  {
    $parser = (new ParserFactory())->createForNewestSupportedVersion();
    $finder = new NodeFinder();
    $wrong = [];
    $files = 0;
    foreach (['src', 'public', 'bin'] as $folder) {
      foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/' . $folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') continue;
        $code = (string) file_get_contents($file->getPathname());
        // Sin las dos cosas no hay nada que buscar: así la prueba tarda poco.
        if (preg_match('/\bstatic\s+(fn|function)\s*&?\s*\(/', $code) !== 1 || !str_contains($code, '$this')) continue;
        $files++;
        foreach ($finder->find($parser->parse($code) ?? [], static fn($node): bool => ($node instanceof ArrowFunction || $node instanceof Closure) && $node->static) as $closure) {
          foreach ($finder->find([$closure], static fn($node): bool => $node instanceof Variable && $node->name === 'this') as $use) $wrong[] = $file->getFilename() . ':' . $use->getLine();
        }
      }
    }
    self::assertGreaterThan(20, $files);
    self::assertSame([], $wrong);
  }
}
