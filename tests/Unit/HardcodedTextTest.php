<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Tests\Support\HardcodedText;
use PHPUnit\Framework\TestCase;

/**
 * Nobody writes text for the user in Spanish inside the code (PHP, Twig, JavaScript): it goes in translations/*.es.yaml. The scanner
 * (HardcodedText) looks for it; what it finds must be in tests/Support/hardcoded-text-exceptions.php, each with its reason, and an
 * exception that matches nothing any more fails too, so the list only ever shrinks.
 */
final class HardcodedTextTest extends TestCase
{
    private const string HOW = <<<'TXT'

        What to do with each text above:
          - it is something a user reads: move it to translations/<domain>.es.yaml and use the key (see skills/i18n.md);
          - it is not (a fixture, a value the code compares, a format that comes from outside): add it to tests/Support/hardcoded-text-exceptions.php with the reason.
        TXT;

    public function testNoSpanishTextIsWrittenInTheCodeOutsideTheExceptions(): void
    {
        $root       = \dirname(__DIR__, 2);
        $exceptions = require $root . '/tests/Support/hardcoded-text-exceptions.php';
        /** @var array{paths: array<string, string>, texts: list<array{string, string, string}>} $exceptions */
        $usedPaths = [];
        $usedTexts = [];
        $new       = [];

        foreach (HardcodedText::scan($root) as $finding) {
            foreach ($exceptions['paths'] as $prefix => $reason) {
                if (str_starts_with($finding['file'], $prefix)) {
                    $usedPaths[$prefix] = true;
                    continue 2;
                }
            }
            foreach ($exceptions['texts'] as $i => [$file, $needle]) {
                if ($finding['file'] === $file && str_contains($finding['text'], $needle)) {
                    $usedTexts[$i] = true;
                    continue 2;
                }
            }
            $new[] = \sprintf('  %s:%d  «%s»', $finding['file'], $finding['line'], mb_strimwidth($finding['text'], 0, 100, '…'));
        }

        self::assertSame([], $new, "Spanish text written in the code:\n" . implode("\n", $new) . self::HOW);

        $stale = [];
        foreach (array_keys($exceptions['paths']) as $prefix) {
            if (!isset($usedPaths[$prefix])) {
                $stale[] = $prefix;
            }
        }
        foreach ($exceptions['texts'] as $i => [$file, $needle]) {
            if (!isset($usedTexts[$i])) {
                $stale[] = "$file: «$needle»";
            }
        }
        self::assertSame([], $stale, "Exceptions that match nothing any more (remove them from tests/Support/hardcoded-text-exceptions.php):\n  " . implode("\n  ", $stale));
    }

    public function testTheScannerSeesTheSpanishOfEachKindOfFile(): void
    {
        $dir = sys_get_temp_dir() . '/atica-hardcoded-' . bin2hex(random_bytes(4));
        foreach (['src', 'templates', 'assets'] as $sub) {
            mkdir("$dir/$sub", 0o777, true);
        }
        file_put_contents("$dir/src/A.php", "<?php\n// Un comentario con acentos: está permitido\n\$a = ['ok', '/ruta/de-la-pagina', 'Tienes que revisar los datos', \"Mensaje con {\$x} de aviso para la persona\"];\n\$b = 'user.not_found';\n");
        file_put_contents("$dir/templates/a.html.twig", "{# Comentario con acentos #}\n<p>Guardar los cambios del documento</p>\n<button title=\"Cerrar ventana\">{{ 'ui.close'|trans }}</button>\n<input placeholder=\"{{ 'x'|trans }}\">\n<script>var x = 'Mensaje con acentos: ñ';</script>\n{{ 'Sin traducir: ¿seguro?' }}\n");
        file_put_contents("$dir/assets/a.js", "// comentario con acentos: á\nconst re = /[áéí]+/;\nconst a = 'Texto para el usuario';\nconst b = `Hola \${name}, bienvenido a la página`;\nconst c = 'dataset-key';\n");

        $texts = array_map(static fn (array $f): string => $f['file'] . ' ' . $f['text'], HardcodedText::scan($dir));

        self::assertContains('src/A.php Tienes que revisar los datos', $texts);
        self::assertContains('src/A.php Mensaje con % de aviso para la persona', $texts);
        self::assertContains('templates/a.html.twig Guardar los cambios del documento', $texts);
        self::assertContains('templates/a.html.twig Cerrar ventana', $texts);
        self::assertContains('templates/a.html.twig Sin traducir: ¿seguro?', $texts);
        self::assertContains('assets/a.js Texto para el usuario', $texts);
        self::assertContains('assets/a.js Hola , bienvenido a la página', $texts);
        self::assertCount(7, $texts, 'comments, routes, keys, regular expressions and the script of a template are not text: ' . implode(' | ', $texts));

        foreach (['src/A.php', 'templates/a.html.twig', 'assets/a.js'] as $file) {
            unlink("$dir/$file");
        }
        foreach (['src', 'templates', 'assets'] as $sub) {
            rmdir("$dir/$sub");
        }
        rmdir($dir);
    }
}
